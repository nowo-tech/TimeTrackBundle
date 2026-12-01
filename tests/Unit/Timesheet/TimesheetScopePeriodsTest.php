<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Timesheet;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Command\TimesheetsAutoLockCommand;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\Timesheet;
use Nowo\TimeTrackBundle\Entity\TimesheetEvent;
use Nowo\TimeTrackBundle\Enum\AuditClient;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Enum\TimesheetAction;
use Nowo\TimeTrackBundle\Enum\TimesheetPeriodKind;
use Nowo\TimeTrackBundle\Enum\TimesheetStatus;
use Nowo\TimeTrackBundle\Event\TimesheetTransitionEvent;
use Nowo\TimeTrackBundle\Event\TimesheetWithdrawnEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\TimesheetException;
use Nowo\TimeTrackBundle\Port\Internal\EntryOwnersRepositoryInterface;
use Nowo\TimeTrackBundle\Port\Internal\TimesheetScopeProviderInterface;
use Nowo\TimeTrackBundle\Port\TimesheetScopePolicyGate;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimesheetRetentionRepositoryInterface;
use Nowo\TimeTrackBundle\Tests\Stub\PeriodScopePolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\FixedScopeProvider;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryActiveTimerRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryBalanceLedgerRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimeEntryRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimesheetEventRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimesheetRepository;
use Nowo\TimeTrackBundle\Tests\Support\TimesheetFixtures;
use Nowo\TimeTrackBundle\Timesheet\Period;
use Nowo\TimeTrackBundle\Timesheet\TimesheetAccessGuard;
use Nowo\TimeTrackBundle\Timesheet\TimesheetAuditTrail;
use Nowo\TimeTrackBundle\Timesheet\TimesheetPersonalDataExporter;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScope;
use Nowo\TimeTrackBundle\Timesheet\TimesheetService;
use Nowo\TimeTrackBundle\Timesheet\TimesheetSnapshotBuilder;
use Nowo\TimeTrackBundle\Timesheet\TimesheetTimezoneResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function intdiv;
use function json_encode;
use function sprintf;
use function str_repeat;

/**
 * Since 2.8.0 (Beacon spec 273): TT-1 (periods per scope) and TT-2 (withdraw reason) on the timesheet service.
 */
final class TimesheetScopePeriodsTest extends TestCase
{
    private TestUser $owner;

    private TestUser $approver;

    private InMemoryTimesheetRepository $timesheets;

    private InMemoryTimesheetEventRepository $events;

    private PeriodScopePolicy $policy;

    /** @var list<TimesheetTransitionEvent> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $this->owner      = new TestUser('7', 'ana@example.com');
        $this->approver   = new TestUser('9', 'bea@example.com');
        $this->timesheets = new InMemoryTimesheetRepository();
        $this->events     = new InMemoryTimesheetEventRepository();
        $this->policy     = new PeriodScopePolicy(
            ['7' => ['org-a', 'org-b'], '9' => ['org-a']],
            ['org-a' => new TimesheetScope('org-a', 'A', null, ['2026-01-05' => TimesheetPeriodKind::Week, '2026-06-01' => TimesheetPeriodKind::Month])],
        );
    }

    /**
     * @return iterable<string, array{0: array<mixed, mixed>}>
     */
    public static function invalidPeriods(): iterable
    {
        yield 'not a date' => [['2026-13-01' => TimesheetPeriodKind::Month]];
        yield 'not a kind' => [['2026-06-01' => 'month']];
        yield 'integer key' => [[20260601 => TimesheetPeriodKind::Month]];
        yield 'week not on a Monday' => [['2026-06-02' => TimesheetPeriodKind::Week]];
        yield 'month not on the 1st' => [['2026-06-02' => TimesheetPeriodKind::Month]];
        yield 'outside the window' => [['1999-11-01' => TimesheetPeriodKind::Month]];
        yield 'descending' => [['2026-06-01' => TimesheetPeriodKind::Month, '2026-05-01' => TimesheetPeriodKind::Month]];
        yield 'change in the middle of a week' => [['2026-01-05' => TimesheetPeriodKind::Week, '2026-04-01' => TimesheetPeriodKind::Month]];
        yield 'change in the middle of a month' => [['2026-06-01' => TimesheetPeriodKind::Month, '2026-06-08' => TimesheetPeriodKind::Week]];
    }

    /**
     * @param array<mixed, mixed> $periods
     */
    #[DataProvider('invalidPeriods')]
    public function testInvalidPeriodsAreRefused(array $periods): void
    {
        $this->expectException(InvalidArgumentException::class);
        /* @phpstan-ignore argument.type */
        new TimesheetScope('org-a', 'A', null, $periods);
    }

    public function testTooManyPeriodChangesAreRefused(): void
    {
        $periods = [];
        for ($i = 0; $i <= TimesheetScope::MAX_PERIOD_CHANGES; ++$i) {
            $periods[sprintf('%04d-%02d-01', 2001 + intdiv($i, 12), $i % 12 + 1)] = TimesheetPeriodKind::Month;
        }
        $this->expectException(InvalidArgumentException::class);
        new TimesheetScope('org-a', 'A', null, $periods);
    }

    public function testThePeriodKindInForceOnADate(): void
    {
        $scope = new TimesheetScope('org-a', 'A', null, ['2026-01-05' => TimesheetPeriodKind::Week, '2026-06-01' => TimesheetPeriodKind::Month, '2027-02-01' => TimesheetPeriodKind::Week, '2027-03-01' => TimesheetPeriodKind::Week]);

        self::assertTrue($scope->hasOwnPeriods());
        self::assertSame('2026-01-05', $scope->firstPeriodStart());
        self::assertNull($scope->periodKindOn('2026-01-04'));
        self::assertSame(TimesheetPeriodKind::Week, $scope->periodKindOn('2026-01-05'));
        self::assertSame(TimesheetPeriodKind::Week, $scope->periodKindOn('2026-05-31'));
        self::assertSame(TimesheetPeriodKind::Month, $scope->periodKindOn('2026-06-01'));
        self::assertSame(TimesheetPeriodKind::Month, $scope->periodKindOn('2027-01-31'));
        self::assertSame(TimesheetPeriodKind::Week, $scope->periodKindOn('2027-02-01'));

        $plain = new TimesheetScope('org-b', 'B');
        self::assertFalse($plain->hasOwnPeriods());
        self::assertNull($plain->firstPeriodStart());
        self::assertNull($plain->periodKindOn('2026-06-01'));

        self::assertSame('2026-06-01', TimesheetScope::nextChangeDate('2026-03-15'));
        self::assertSame('2026-06-01', TimesheetScope::nextChangeDate('2026-06-01'));
        self::assertSame('2027-02-01', TimesheetScope::nextChangeDate('2026-06-02'));
        self::assertTrue(TimesheetScope::startsPeriod(TimesheetPeriodKind::Week, '2026-06-01'));
        self::assertFalse(TimesheetScope::startsPeriod(TimesheetPeriodKind::Month, '2026-06-02'));

        $this->expectException(InvalidArgumentException::class);
        TimesheetScope::nextChangeDate('2099-12-02');
    }

    public function testEitherKeyShapeIsAPeriod(): void
    {
        self::assertSame(TimesheetPeriodKind::Week, Period::fromAnyKey('2026-W45')->kind);
        self::assertSame(TimesheetPeriodKind::Month, Period::fromAnyKey('2026-11')->kind);
        $this->expectException(InvalidArgumentException::class);
        Period::fromAnyKey('2026-11-05');
    }

    public function testAWeekToMonthChangeAtAMonthStartAfterTheLastWeekEnds(): void
    {
        $service = $this->service('2026-06-10 10:00:00');

        $current  = $service->period($this->owner, 'org-a', 'current');
        $previous = $service->period($this->owner, 'org-a', 'previous');
        self::assertSame(['2026-06', TimesheetPeriodKind::Month, '2026-06-01', '2026-06-30'], [$current->key, $current->kind, $current->start, $current->end]);
        self::assertSame(['2026-W22', TimesheetPeriodKind::Week, '2026-05-25', '2026-05-31'], [$previous->key, $previous->kind, $previous->start, $previous->end]);
        self::assertSame('2026-07', $service->period($this->owner, 'org-a', '2026-07')->key);
        self::assertSame('2026-W10', $service->period($this->owner, 'org-a', '2026-W10')->key);
        // A key whose kind is not in force on its start, before the first period, after the next one or malformed.
        foreach (['2026-W23', '2026-05', '2026-W01', '2025-12', '2026-08', 'bogus'] as $key) {
            $this->expectError('not_found', fn (): Period => $service->period($this->owner, 'org-a', $key));
        }

        // The rows keep their own kind; the current and previous periods are created on the first view.
        $month = $service->view($this->owner, '7', 'org-a', $current);
        $week  = $service->view($this->owner, '7', 'org-a', $previous);
        self::assertFalse($month->isDraft());
        self::assertFalse($week->isDraft());
        self::assertSame(TimesheetPeriodKind::Month, $month->getPeriodKind());
        self::assertSame(TimesheetPeriodKind::Week, $week->getPeriodKind());
        self::assertTrue($service->view($this->owner, '7', 'org-a', $service->period($this->owner, 'org-a', '2026-07'))->isDraft());
        self::assertSame($month, $service->peek($this->approver, '7', 'org-a', $current));

        self::assertSame(TimesheetStatus::Submitted, $service->submit($this->owner, 'org-a', $previous)->getStatus());
        self::assertSame(TimesheetStatus::Open, $service->withdraw($this->owner, 'org-a', $previous)->getStatus());
        self::assertTrue($service->autoLock($this->owner, 'org-a', $previous)?->isLocked());

        // A period object of a kind not in force on its start does not exist in the scope.
        $wrong = Period::fromKey(TimesheetPeriodKind::Week, '2026-W23');
        $this->expectError('not_found', fn (): Timesheet => $service->peek($this->owner, '7', 'org-a', $wrong));
        $this->expectError('not_found', fn (): Timesheet => $service->submit($this->owner, 'org-a', $wrong));
        $this->expectError('not_found', fn (): Timesheet => $service->withdraw($this->owner, 'org-a', $wrong));
        $this->expectError('not_found', fn (): ?Timesheet => $service->autoLock($this->owner, 'org-a', $wrong));

        self::assertSame('2026-W22', $service->periodOn($this->owner, 'org-a', '2026-05-31')?->key);
        self::assertNull($service->periodOn($this->owner, 'org-a', '2026-01-04'));
        // A scope without its own periods keeps timesheets.period (week), from any date.
        self::assertSame('2025-W01', $service->periodOn($this->owner, 'org-b', '2025-01-01')?->key);
        self::assertSame('2026-W24', $service->period($this->owner, 'org-b', 'current')->key);
        $this->expectError('not_found', fn (): Period => $service->period($this->owner, 'org-b', '2026-06'));
    }

    /** Audit ZGZ-I3: a submitted week kept over a later change to months blocks a second timesheet over its dates. */
    public function testNoTimesheetIsCreatedOverASubmittedOneOfTheOtherKind(): void
    {
        $this->timesheets->save(TimesheetFixtures::submitted($this->owner, 'org-a', '2026-W23'));
        $service = $this->service('2026-06-10 10:00:00');

        $this->expectError('invalid_transition', fn (): Timesheet => $service->view($this->owner, '7', 'org-a', $service->period($this->owner, 'org-a', 'current')));
        // The previous week (no overlap) is created as usual.
        self::assertFalse($service->view($this->owner, '7', 'org-a', $service->period($this->owner, 'org-a', 'previous'))->isDraft());
    }

    public function testBeforeTheFirstPeriodOnlyTheFirstPeriodExists(): void
    {
        $service = $this->service('2026-01-01 10:00:00');

        $this->expectError('not_found', fn (): Period => $service->period($this->owner, 'org-a', 'current'));
        $this->expectError('not_found', fn (): Period => $service->period($this->owner, 'org-a', 'previous'));
        $this->expectError('not_found', fn (): Period => $service->period($this->owner, 'org-a', '2026-W03'));
        $first = $service->period($this->owner, 'org-a', '2026-W02');
        self::assertSame('2026-01-05', $first->start);
        // Not the current nor the previous period: a draft, never created.
        self::assertTrue($service->view($this->owner, '7', 'org-a', $first)->isDraft());
        self::assertSame([], $this->timesheets->timesheets);
    }

    public function testTheScopeIsResolvedByKeyThroughTheLookupOnlyWhenItMatches(): void
    {
        $service = $this->service('2026-06-10 10:00:00');
        self::assertSame('A', $service->scope($this->approver, 'org-a')?->label);
        $this->policy->scopes['org-x'] = new TimesheetScope('org-y', 'Y');
        self::assertNull($service->scope($this->owner, 'org-x'));
        self::assertNull($service->scope($this->owner, 'org-b'));

        // Without the lookup extra: the acting user's own scopes.
        $plain = $this->service('2026-06-10 10:00:00', provider: new FixedScopeProvider(['7' => ['org-a']]));
        self::assertSame('org-a', $plain->scope($this->owner, 'org-a')?->key);
        self::assertNull($plain->scope($this->owner, 'org-z'));
        self::assertNull($this->service('2026-06-10 10:00:00', provider: false)->scope($this->owner, 'org-a'));
    }

    public function testAutoLockLocksEachPeriodWithTheKindInForce(): void
    {
        $user    = $this->owner;
        $entries = static fn (): array => array_map(
            static fn (string $at): TimeEntry => (new TimeEntry($user, 'task-1', 'T', null, new DateTimeImmutable($at), new DateTimeImmutable($at . ' +1 hour'), 3600, TimeEntrySource::Web))->assignScopeKey('org-a'),
            ['2025-12-30 09:00:00Z', '2026-05-27 09:00:00Z', '2026-06-15 09:00:00Z'],
        );
        $store = new class($user, $entries) implements TimeEntryRepositoryInterface, EntryOwnersRepositoryInterface {
            public function __construct(private readonly TestUser $user, private readonly Closure $entries)
            {
            }

            public function save(TimeEntry $entry): void
            {
            }

            public function findByUserAndPeriod(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
            {
                return ($this->entries)();
            }

            public function ownersWithEntries(DateTimeImmutable $from, DateTimeImmutable $to): array
            {
                return [['user' => $this->user, 'scopeKey' => 'org-a']];
            }
        };

        $tester = new CommandTester(new TimesheetsAutoLockCommand($this->service('2026-07-20 10:00:00'), $store, new TimesheetTimezoneResolver(), 3, new MockClock('2026-07-20 10:00:00')));

        self::assertSame(0, $tester->execute(['--lookback-days' => '366']));
        self::assertStringContainsString('Locked 2 period(s).', $tester->getDisplay());
        $locked = array_map(static fn (Timesheet $t): array => [$t->getPeriodKind(), $t->getPeriod()->key, $t->isLocked()], array_values($this->timesheets->timesheets));
        self::assertEqualsCanonicalizing([[TimesheetPeriodKind::Week, '2026-W22', true], [TimesheetPeriodKind::Month, '2026-06', true]], $locked);
    }

    public function testAnOptionalWithdrawReasonIsKeptWhenGiven(): void
    {
        $service = $this->service('2026-06-10 10:00:00');
        $week    = $service->period($this->owner, 'org-a', 'previous');
        self::assertSame(TimesheetService::WITHDRAW_REASON_OPTIONAL, $service->withdrawReason());

        $service->submit($this->owner, 'org-a', $week);
        $service->withdraw($this->owner, 'org-a', $week, AuditClient::Web, '   ');
        $service->submit($this->owner, 'org-a', $week);
        $withdrawn = $service->withdraw($this->owner, 'org-a', $week, AuditClient::Desktop, "  I forgot Friday's\u{0007}meeting. ");

        $comments = array_map(static fn (TimesheetEvent $e): ?string => $e->getAction() === TimesheetAction::Withdrawn ? $e->getComment() : 'other', $service->events($withdrawn));
        self::assertSame(['other', null, 'other', "I forgot Friday's meeting."], $comments);
        $withdrawEvents = array_values(array_filter($this->dispatched, static fn (TimesheetTransitionEvent $e): bool => $e instanceof TimesheetWithdrawnEvent));
        self::assertCount(2, $withdrawEvents);
        self::assertNull($withdrawEvents[0]->getComment());
        self::assertFalse($withdrawEvents[0]->hasComment);
        self::assertSame("I forgot Friday's meeting.", $withdrawEvents[1]->getComment());
        self::assertTrue($withdrawEvents[1]->hasComment);

        // The personal-data export carries the reason like the other comments.
        $retention = $this->createStub(TimesheetRetentionRepositoryInterface::class);
        $retention->method('timesheetIds')->willReturn([$withdrawn->getId()]);
        $export = (new TimesheetPersonalDataExporter($this->timesheets, $retention, $this->events, new InMemoryBalanceLedgerRepository()))->export('7');
        self::assertStringContainsString("I forgot Friday's meeting.", (string) json_encode($export));

        // Too short and too long are refused, nothing changes.
        $service->submit($this->owner, 'org-a', $week);
        $this->expectError('reason_required', fn (): Timesheet => $service->withdraw($this->owner, 'org-a', $week, AuditClient::Web, 'too short'));
        $this->expectError('reason_required', fn (): Timesheet => $service->withdraw($this->owner, 'org-a', $week, AuditClient::Web, str_repeat('a', 1001)));
        self::assertSame(422, (new TimesheetException('reason_required'))->httpStatus());
        self::assertSame(TimesheetStatus::Submitted, $service->peek($this->owner, '7', 'org-a', $week)->getStatus());
    }

    public function testARequiredWithdrawReasonRefusesNone(): void
    {
        $service = $this->service('2026-06-10 10:00:00', TimesheetService::WITHDRAW_REASON_REQUIRED);
        $week    = $service->period($this->owner, 'org-a', 'previous');
        $service->submit($this->owner, 'org-a', $week);

        $this->expectError('reason_required', fn (): Timesheet => $service->withdraw($this->owner, 'org-a', $week));
        $this->expectError('reason_required', fn (): Timesheet => $service->withdraw($this->owner, 'org-a', $week, AuditClient::Web, ''));
        // Access first: another person's period is not found whatever the reason.
        $this->expectError('not_found', fn (): Timesheet => $service->withdraw($this->approver, 'org-b', $week));
        self::assertSame(TimesheetStatus::Open, $service->withdraw($this->owner, 'org-a', $week, AuditClient::Web, 'The Tuesday hours are wrong.')->getStatus());
    }

    public function testNoWithdrawReasonIsKeptWithNone(): void
    {
        $service = $this->service('2026-06-10 10:00:00', TimesheetService::WITHDRAW_REASON_NONE);
        $week    = $service->period($this->owner, 'org-a', 'previous');
        $service->submit($this->owner, 'org-a', $week);

        $withdrawn = $service->withdraw($this->owner, 'org-a', $week, AuditClient::Web, 'x');
        $events    = $service->events($withdrawn);
        self::assertNull($events[count($events) - 1]->getComment());
    }

    private function service(string $now, string $withdrawReason = TimesheetService::WITHDRAW_REASON_OPTIONAL, TimesheetScopeProviderInterface|false|null $provider = null): TimesheetService
    {
        $scopes     = $provider === false ? null : ($provider ?? new TimesheetScopePolicyGate($this->policy));
        $guard      = new TimesheetAccessGuard($scopes, new StubTimesheetApproverProvider(['org-a' => ['9' => ['7']]]));
        $dispatcher = new EventDispatcher();
        foreach ([TimeTrackEvents::TIMESHEET_SUBMITTED, TimeTrackEvents::TIMESHEET_WITHDRAWN] as $name) {
            $dispatcher->addListener($name, function (TimesheetTransitionEvent $event): void {
                $this->dispatched[] = $event;
            });
        }

        return new TimesheetService(
            $this->timesheets,
            $this->events,
            new TimesheetAuditTrail($this->events, $this->timesheets),
            $guard,
            new TimesheetSnapshotBuilder(new InMemoryTimeEntryRepository()),
            new TimesheetTimezoneResolver($scopes),
            new InMemoryActiveTimerRepository(),
            null,
            $dispatcher,
            new MockClock($now),
            true,
            TimesheetPeriodKind::Week,
            false,
            true,
            scopeProvider: $scopes,
            withdrawReason: $withdrawReason,
        );
    }

    private function expectError(string $code, callable $action): void
    {
        try {
            $action();
            self::fail('expected ' . $code);
        } catch (TimesheetException $e) {
            self::assertSame($code, $e->errorCode());
        }
    }
}
