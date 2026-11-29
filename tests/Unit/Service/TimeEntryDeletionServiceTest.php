<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Service;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Entity\ActiveTimer;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Enum\TimesheetLockReason;
use Nowo\TimeTrackBundle\Enum\WriteKind;
use Nowo\TimeTrackBundle\Event\TimeEntryAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryDeletedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\PeriodLockedException;
use Nowo\TimeTrackBundle\Exception\PeriodSubmittedException;
use Nowo\TimeTrackBundle\Exception\TimeEntryDeletionRefusedException;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Service\TimeEntryDeletionService;
use Nowo\TimeTrackBundle\Tests\Stub\StubTeamContextProvider;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\DeletableInMemoryTimeEntryRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryActiveTimerRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimeEntryRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimesheetRepository;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use Nowo\TimeTrackBundle\Tests\Support\TimesheetFixtures;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_column;
use function array_map;
use function strtoupper;

/**
 * Since 2.5.0 (UXA-20): the audited deletion of a live entry — who may delete it, the running timer, the period lock,
 * the re-check under the lock and the audit event.
 */
final class TimeEntryDeletionServiceTest extends TestCase
{
    private TestUser $owner;

    private DeletableInMemoryTimeEntryRepository $entries;

    private InMemoryActiveTimerRepository $timers;

    private InMemoryTimesheetRepository $timesheets;

    private EventDispatcher $dispatcher;

    /** @var list<TimeEntryDeletedEvent> */
    private array $audit = [];

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->owner      = new TestUser('7', 'ana@example.com');
        $this->entries    = new DeletableInMemoryTimeEntryRepository();
        $this->timers     = new InMemoryActiveTimerRepository();
        $this->timesheets = new InMemoryTimesheetRepository();
        $this->dispatcher = new EventDispatcher();
        $this->logger     = new RecordingLogger();
        $this->audit      = [];
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_DELETED, function (TimeEntryDeletedEvent $event): void {
            $this->audit[] = $event;
        });
    }

    public function testTheOwnerDeletesAnEntryAndTheDeletionIsAudited(): void
    {
        $entry = $this->entry('2026-11-10 09:00:00Z');

        $this->service()->deleteOwn($this->owner, $entry->getId());

        self::assertSame([$entry->getId()], $this->entries->deleted);
        self::assertNull($this->entries->findById($entry->getId()));
        self::assertSame(1, $this->entries->transactions);
        self::assertCount(1, $this->audit);
        $event = $this->audit[0];
        self::assertSame([$entry->getId(), '7', '7', 'task-1', 'org-a', '2026-11-10 09:00', '2026-11-10 10:00', 3600, 'desktop', '2026-11-12', 'api'], [$event->entryId, $event->ownerId, $event->actorId, $event->taskId, $event->scopeKey, $event->startedAt->format('Y-m-d H:i'), $event->endedAt->format('Y-m-d H:i'), $event->durationSeconds, $event->source, $event->occurredAt->format('Y-m-d'), $event->via]);
        self::assertSame('7', $event->userRef()->id);
        self::assertSame(['entry_delete'], array_column(array_column($this->logger->records, 'context'), 'action'));
        self::assertNotContains('7', $this->logger->contextValues(), 'REQ-OBS-001: no user ids in logs');
    }

    public function testAnotherUsersEntryAndUnknownIdsLookAlike(): void
    {
        $entry    = $this->entry('2026-11-10 09:00:00Z');
        $stranger = new TestUser('8', 'bob@example.com');

        $this->expectRefusal(TimeEntryDeletionRefusedException::NOT_FOUND, fn () => $this->service()->deleteOwn($stranger, $entry->getId()));
        $this->expectRefusal(TimeEntryDeletionRefusedException::NOT_FOUND, fn () => $this->service()->deleteOwn($this->owner, 'missing'));
        $this->expectRefusal(TimeEntryDeletionRefusedException::NOT_FOUND, fn () => $this->service()->deleteOwn($this->owner, strtoupper($entry->getId())));
        self::assertSame([], $this->entries->deleted);
        self::assertSame([], $this->audit);
    }

    public function testTheRunningTimerIsRefusedForItsOwnerOnly(): void
    {
        $timer = new ActiveTimer($this->owner, 'task-1', 'T', null, ClientType::Desktop);
        $this->timers->save($timer);

        $this->expectRefusal(TimeEntryDeletionRefusedException::TIMER_RUNNING, fn () => $this->service()->deleteOwn($this->owner, $timer->getId()));
        $this->expectRefusal(TimeEntryDeletionRefusedException::NOT_FOUND, fn () => $this->service()->deleteOwn(new TestUser('8', 'bob@example.com'), $timer->getId()));
        self::assertSame($timer, $this->timers->findByUserId('7'), 'the timer keeps running');
    }

    public function testImportedAnonymisedOwnerlessAndRefusedEntriesAreKept(): void
    {
        $imported = TimeEntry::imported($this->owner, new ImportedTimeEntryData('import:1', 'e-1', 'task-1', 'T', null, new DateTimeImmutable('2026-11-10 09:00:00Z'), new DateTimeImmutable('2026-11-10 10:00:00Z'), 3600, true));
        $this->entries->save($imported);
        $this->expectRefusal(TimeEntryDeletionRefusedException::READ_ONLY, fn () => $this->service()->deleteOwn($this->owner, $imported->getId()));

        $anonymised = $this->entry('2026-11-10 11:00:00Z');
        $anonymised->anonymiseInPlace(new DateTimeImmutable());
        $this->expectRefusal(TimeEntryDeletionRefusedException::ANONYMISED, fn () => $this->service()->delete($this->owner, $anonymised));

        $ownerless = new TimeEntry(null, 'task-1', 'T', null, new DateTimeImmutable('2026-11-10 09:00:00Z'), new DateTimeImmutable('2026-11-10 10:00:00Z'), 3600, TimeEntrySource::Web);
        $this->expectRefusal(TimeEntryDeletionRefusedException::ANONYMISED, fn () => $this->service()->delete($this->owner, $ownerless));

        $entry = $this->entry('2026-11-10 13:00:00Z');
        $this->expectRefusal(TimeEntryDeletionRefusedException::FORBIDDEN, fn () => $this->service()->delete(new TestUser('8', 'bob@example.com'), $entry));
        self::assertContains('TimeTrack entry deletion refused.', $this->logger->messages());
        self::assertSame([], $this->entries->deleted);
        self::assertSame([404, 403, 409, 409, 409], array_map(static fn (string $code): int => (new TimeEntryDeletionRefusedException($code))->httpStatus(), [TimeEntryDeletionRefusedException::NOT_FOUND, TimeEntryDeletionRefusedException::FORBIDDEN, TimeEntryDeletionRefusedException::TIMER_RUNNING, TimeEntryDeletionRefusedException::READ_ONLY, TimeEntryDeletionRefusedException::ANONYMISED]));
    }

    public function testTheDeleteActionDecidesOnItsOwnAndAManagerMayDeleteThroughTheHostPath(): void
    {
        $entry = $this->entry('2026-11-10 09:00:00Z');
        $deny  = static function (TimeEntryAccessCheckEvent $event): void {
            if ($event->getAction() === TeamAccessGuard::ACTION_DELETE) {
                $event->deny();
            }
        };
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, $deny);
        $this->expectRefusal(TimeEntryDeletionRefusedException::FORBIDDEN, fn () => $this->service()->deleteOwn($this->owner, $entry->getId()));
        $this->dispatcher->removeListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, $deny);

        $manager = new TestUser('8', 'bob@example.com');
        $this->service(manager: true)->delete($manager, $entry);
        self::assertSame([['7', '8', 'host']], array_map(static fn (TimeEntryDeletedEvent $event): array => [$event->ownerId, $event->actorId, $event->via], $this->audit));
        self::assertFalse($this->guard()->isDeleteGranted($this->owner, TimeEntry::imported($this->owner, new ImportedTimeEntryData('import:1', 'e-8', 'task-1', 'T', null, $entry->getStartedAt(), $entry->getEndedAt(), 3600))));
    }

    public function testLockedApprovedAndSubmittedPeriodsAreRefusedWhateverTheRole(): void
    {
        $this->timesheets->save(TimesheetFixtures::locked($this->owner, 'org-a', '2026-W45'));
        $this->timesheets->save(TimesheetFixtures::submitted($this->owner, 'org-a', '2026-W44'));
        $this->timesheets->save(TimesheetFixtures::locked($this->owner, 'org-a', '2026-W43', 'UTC', TimesheetLockReason::Approved));
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, static function (TimeEntryAccessCheckEvent $event): void {
            $event->grant();
        });
        $locked    = $this->entry('2026-11-03 09:00:00Z');
        $submitted = $this->entry('2026-10-27 09:00:00Z');
        $approved  = $this->entry('2026-10-20 09:00:00Z');

        foreach ([$locked, $approved] as $entry) {
            try {
                $this->service()->deleteOwn($this->owner, $entry->getId());
                self::fail('locked');
            } catch (PeriodLockedException $exception) {
                self::assertSame(WriteKind::Delete, $exception->getWriteKind());
            }
        }
        try {
            $this->service()->delete(new TestUser('1', 'admin@example.com', ['ROLE_ADMIN']), $submitted);
            self::fail('submitted');
        } catch (PeriodSubmittedException) {
        }
        self::assertSame([], $this->entries->deleted);
        self::assertSame([], $this->audit);
    }

    public function testTheEntryIsCheckedAgainUnderTheLock(): void
    {
        $cases = [
            TimeEntryDeletionRefusedException::ANONYMISED => static function (TimeEntry $entry): TimeEntry {
                $entry->anonymiseInPlace(new DateTimeImmutable());

                return $entry;
            },
            TimeEntryDeletionRefusedException::READ_ONLY => fn (TimeEntry $entry): TimeEntry => TimeEntry::imported($this->owner, new ImportedTimeEntryData('import:1', 'e-9', 'task-1', 'T', null, $entry->getStartedAt(), $entry->getEndedAt(), 3600)),
            TimeEntryDeletionRefusedException::NOT_FOUND => static fn (TimeEntry $entry): TimeEntry => new TimeEntry(new TestUser('9', 'zoe@example.com'), 'task-1', 'T', null, $entry->getStartedAt(), $entry->getEndedAt(), 3600, TimeEntrySource::Web),
        ];
        foreach ($cases as $code => $meanwhile) {
            $entry                    = $this->entry('2026-11-10 09:00:00Z');
            $this->entries->meanwhile = $meanwhile;
            $this->expectRefusal($code, fn () => $this->service()->delete($this->owner, $entry));
        }
        $entry                    = $this->entry('2026-11-10 09:00:00Z');
        $this->entries->meanwhile = static fn (): ?TimeEntry => null;
        $this->expectRefusal(TimeEntryDeletionRefusedException::NOT_FOUND, fn () => $this->service()->delete($this->owner, $entry));
        $this->entries->meanwhile      = null;
        $this->entries->deletesNothing = true;
        $this->expectRefusal(TimeEntryDeletionRefusedException::NOT_FOUND, fn () => $this->service()->delete($this->owner, $entry));
        self::assertSame([], $this->entries->deleted);
        self::assertSame([], $this->audit);
    }

    public function testAStoreThatCannotDeleteAnswersNotFound(): void
    {
        $plain = new InMemoryTimeEntryRepository();
        $entry = new TimeEntry($this->owner, 'task-1', 'T', null, new DateTimeImmutable('2026-11-10 09:00:00Z'), new DateTimeImmutable('2026-11-10 10:00:00Z'), 3600, TimeEntrySource::Web);
        $plain->save($entry);
        $service = new TimeEntryDeletionService($plain, $this->timers, $this->guard());

        $this->expectRefusal(TimeEntryDeletionRefusedException::NOT_FOUND, static fn () => $service->deleteOwn(new TestUser('7', 'ana@example.com'), $entry->getId()));
        $this->expectRefusal(TimeEntryDeletionRefusedException::NOT_FOUND, fn () => $service->delete($this->owner, $entry));
    }

    public function testWithoutADispatcherALockGuardOrALoggerItStillDeletes(): void
    {
        $entry = $this->entry('2026-11-10 09:00:00Z');
        (new TimeEntryDeletionService($this->entries, $this->timers, $this->guard()))->delete($this->owner, $entry);

        self::assertSame([$entry->getId()], $this->entries->deleted);
    }

    public function testAFailingAuditListenerIsLoggedAndDoesNotUndoTheDeletion(): void
    {
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_DELETED, static function (): never {
            throw new RuntimeException('listener down');
        });
        $entry = $this->entry('2026-11-10 09:00:00Z');
        $this->service()->delete($this->owner, $entry);

        self::assertSame([$entry->getId()], $this->entries->deleted);
        self::assertContains('TimeTrack entry-deleted listener failed.', $this->logger->messages());
        self::assertNotContains('listener down', $this->logger->contextValues());
    }

    private function entry(string $start): TimeEntry
    {
        $from  = new DateTimeImmutable($start);
        $entry = (new TimeEntry($this->owner, 'task-1', 'T', null, $from, $from->modify('+1 hour'), 3600, TimeEntrySource::Desktop))->assignScopeKey('org-a');
        $this->entries->save($entry);

        return $entry;
    }

    private function guard(bool $manager = false): TeamAccessGuard
    {
        return new TeamAccessGuard(new StubTeamContextProvider([], $manager), $this->dispatcher, ['ROLE_ADMIN'], true, true, null, new PeriodLockGuard($this->timesheets));
    }

    private function service(bool $manager = false): TimeEntryDeletionService
    {
        return new TimeEntryDeletionService($this->entries, $this->timers, $this->guard($manager), new PeriodLockGuard($this->timesheets), $this->dispatcher, new MockClock('2026-11-12 10:00:00'), $this->logger);
    }

    private function expectRefusal(string $code, callable $operation): void
    {
        try {
            $operation();
            self::fail('expected ' . $code);
        } catch (TimeEntryDeletionRefusedException $exception) {
            self::assertSame($code, $exception->errorCode);
        }
    }
}
