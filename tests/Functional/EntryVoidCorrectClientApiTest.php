<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Exception;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Controller\TimeTrackCalendarApiController;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entry\TimeEntryCorrection;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperations;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperationsInterface;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\EntryChangeChannel;
use Nowo\TimeTrackBundle\Enum\TimeEntryChangeKind;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Enum\TimesheetLockReason;
use Nowo\TimeTrackBundle\Event\TimeEntryAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryCorrectedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryIdAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryUnvoidedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryVoidedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\PersonalData\TimeEntryErasure;
use Nowo\TimeTrackBundle\PersonalData\TimeTrackPersonalDataInterface;
use Nowo\TimeTrackBundle\Query\DoctrineTimeTrackQuery;
use Nowo\TimeTrackBundle\Query\TimeEntryCriteria;
use Nowo\TimeTrackBundle\Query\TimeEntryGrouping;
use Nowo\TimeTrackBundle\Query\TimeEntryQueryInterface;
use Nowo\TimeTrackBundle\Query\TimeEntryRecord;
use Nowo\TimeTrackBundle\Query\TimeEntryTotal;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimeEntryRepository;
use Nowo\TimeTrackBundle\Repository\LockingFindableTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TaskEffortRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\UserSerialisedTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Retention\TimeEntryRevisionTextsEraserInterface;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Service\TimeEntryHistory;
use Nowo\TimeTrackBundle\Service\TimeEntryVoidService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedScopeProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedWorkingCalendar;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Nowo\TimeTrackBundle\Tests\Support\TimesheetFixtures;
use Nowo\TimeTrackBundle\Timesheet\TimesheetService;
use Nowo\TimeTrackBundle\WorkingTime\WorkingTimeBalanceService;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function explode;
use function json_decode;
use function json_encode;
use function str_getcsv;
use function str_repeat;
use function strtoupper;

use const DATE_ATOM;

/**
 * Since 2.5.0 (desktop client request UXA-20; the client API never deletes tracked time): correct, void and unvoid an
 * own entry, its history, and voided time left out of every total (runs on SQLite and, in CI, on MySQL, MariaDB and
 * PostgreSQL).
 */
final class EntryVoidCorrectClientApiTest extends FunctionalTestCase
{
    /** @var list<object> */
    private array $events = [];

    protected static function timeTrackConfig(): array
    {
        return [
            'timesheets'   => ['enabled' => true, 'scope_provider' => FixedScopeProvider::class, 'approver_provider' => StubTimesheetApproverProvider::class],
            'working_time' => ['enabled' => true, 'calendar_provider' => FixedWorkingCalendar::class],
            'client_api'   => ['rate_limit' => ['per_token' => 0]],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $scopes = self::getContainer()->get(FixedScopeProvider::class);
        self::assertInstanceOf(FixedScopeProvider::class, $scopes);
        $scopes->memberships = [(string) $this->user->getId() => ['org-a']];
        $this->events        = [];
        foreach ([TimeTrackEvents::TIME_ENTRY_VOIDED, TimeTrackEvents::TIME_ENTRY_UNVOIDED, TimeTrackEvents::TIME_ENTRY_CORRECTED] as $name) {
            $this->dispatcher()->addListener($name, function (object $event): void {
                $this->events[] = $event;
            });
        }
    }

    public function testDiscardAStoppedTimerEntryByVoidingItAndBringItBack(): void
    {
        $timer = $this->token(ClientScope::TimerWrite, ClientScope::EntriesRead, ClientScope::EntriesWrite);
        $this->api('POST', '/api/time-track/timer/start', ['taskId' => 'task-1'], $timer);
        $stopped = $this->api('POST', '/api/time-track/timer/stop', [], $timer);
        self::assertResponseIsSuccessful();
        $id = (string) ($stopped['entry']['id'] ?? '');
        self::assertSame([false, false, 0], [$stopped['entry']['voided'] ?? null, $stopped['entry']['corrected'] ?? null, $stopped['entry']['correctionCount'] ?? null]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) ($stopped['entry']['version'] ?? ''));

        $voided = $this->api('POST', '/api/time-track/entries/' . $id . '/void', ['reason' => "  discarded:\tshorter than 30 s  "], $timer);
        self::assertResponseIsSuccessful();
        self::assertSame('no-store, private', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertIsArray($voided);
        self::assertSame([true, 'discarded: shorter than 30 s'], [$voided['entry']['voided'] ?? null, $voided['entry']['voidReason'] ?? null]);
        self::assertNotNull($voided['entry']['voidedAt'] ?? null);
        self::assertNotSame($stopped['entry']['version'] ?? null, $voided['entry']['version'] ?? null, 'a void changes the version');
        self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entries'), 'tracked time is never deleted');

        $list = $this->api('GET', '/api/time-track/entries', null, $timer);
        self::assertSame([[$id, true]], array_map(static fn (array $e): array => [$e['id'], $e['voided']], $list['entries'] ?? []), 'a voided entry stays listed');
        self::assertSame('already_voided', $this->api('POST', '/api/time-track/v1/entries/' . $id . '/void', [], $timer)['error'] ?? null);
        self::assertResponseStatusCodeSame(409);

        $back = $this->api('POST', '/api/time-track/entries/' . $id . '/unvoid', [], $timer);
        self::assertResponseIsSuccessful();
        self::assertSame([false, null], [$back['entry']['voided'] ?? null, $back['entry']['voidReason'] ?? null]);
        self::assertSame('not_voided', $this->api('POST', '/api/time-track/entries/' . $id . '/unvoid', [], $timer)['error'] ?? null);
        self::assertResponseStatusCodeSame(409);

        $history = $this->api('GET', '/api/time-track/v1/entries/' . $id . '/revisions', null, $timer);
        self::assertResponseIsSuccessful();
        $owner = (string) $this->user->getId();
        self::assertSame([[1, 'voided', ['voided' => ['from' => false, 'to' => true]], $owner, 'desktop', 'discarded: shorter than 30 s'], [2, 'unvoided', ['voided' => ['from' => true, 'to' => false]], $owner, 'desktop', null]], array_map(static fn (array $r): array => [$r['seq'], $r['kind'], $r['changes'], $r['actorId'], $r['channel'], $r['reason']], $history['revisions'] ?? []));

        self::assertSame([TimeEntryVoidedEvent::class, TimeEntryUnvoidedEvent::class], array_map(static fn (object $e): string => $e::class, $this->events));
        $event = $this->events[0];
        self::assertInstanceOf(TimeEntryVoidedEvent::class, $event);
        self::assertSame([$id, $owner, $owner, 'desktop', 'task-1', ['voided' => ['from' => false, 'to' => true]]], [$event->entryId, $event->ownerId, $event->actorId, $event->channel, $event->taskId, $event->changeSet]);
        $this->api('OPTIONS', '/api/time-track/entries/' . $id . '/void', null, null, ['HTTP_ORIGIN' => 'chrome-extension://functional']);
        self::assertResponseStatusCodeSame(204);
    }

    public function testVoidedTimeIsInNoTotal(): void
    {
        $sheets = $this->service(TimesheetService::class, TimesheetService::class);
        $week   = $sheets->period($this->user, 'org-a', 'previous');
        $monday = $week->startsAt('UTC');
        $kept   = $this->entry($monday->modify('+8 hours'), 3600);
        $gone   = $this->entry($monday->modify('+10 hours'), 1800);
        $this->api('POST', '/api/time-track/entries/' . $gone->getId() . '/void', [], $this->token(ClientScope::EntriesWrite));
        self::assertResponseIsSuccessful();
        $this->clearEntityManagers();

        // Timesheet snapshot (submit / approve totals, the week grid's source).
        $snapshot = $sheets->snapshot($sheets->view($this->managedUser(), (string) $this->user->getId(), 'org-a', $week));
        self::assertSame([3600, 2, 1, 1800, 0], [$snapshot->totals['taskSeconds'], $snapshot->totals['entries'], $snapshot->totals['voidedEntries'], $snapshot->totals['voidedSeconds'], $snapshot->totals['correctedEntries']]);
        self::assertSame([['taskId' => 'task-1', 'seconds' => 3600]], $snapshot->totals['byTask']);
        // Worked time and balance.
        $balance = $this->service(WorkingTimeBalanceService::class, WorkingTimeBalanceService::class)->report($this->managedUser(), 'org-a', $week->start, $week->end);
        self::assertSame(3600, $balance?->totals['workedSeconds']);
        // Task effort.
        $effort = $this->service(TimeEntryRepositoryInterface::class, TaskEffortRepositoryInterface::class);
        self::assertSame(['task-1' => 3600], $effort->loggedSecondsByTask(['task-1']));
        // Read port: totals leave it out, count and list keep it.
        $query    = $this->service(TimeEntryQueryInterface::class, DoctrineTimeTrackQuery::class);
        $criteria = new TimeEntryCriteria(ownerIds: [(string) $this->user->getId()], startedFrom: $monday, startedTo: $monday->modify('+7 days'));
        self::assertSame([2, 3600], [$query->count($criteria), $query->totalSeconds($criteria)]);
        self::assertSame([[3600, 1]], array_map(static fn (TimeEntryTotal $t): array => [$t->seconds, $t->entries], $query->totals($criteria, TimeEntryGrouping::Task)->totals));
        self::assertSame([$gone->getId() => true, $kept->getId() => false], array_column(array_map(static fn (TimeEntryRecord $r): array => [$r->entry->id, $r->isVoided()], $query->list($criteria)), 1, 0));
        // Exports show it with its state.
        $this->client->request('GET', '/api/time-track/export?format=csv&from=' . $week->start . '&to=' . $week->end, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token(ClientScope::EntriesRead)]);
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", (string) $this->client->getResponse()->getContent()))));
        self::assertSame(['voided', 'voided_at', 'void_reason', 'corrected', 'correction_count', 'corrected_at'], array_slice($rows[0], -6));
        self::assertSame(['yes', 'no'], [array_slice($rows[1], -6)[0], array_slice($rows[2], -6)[0]]);
        // A voided entry no longer takes its span: another entry may use it, and unvoiding it then overlaps.
        $this->entry($monday->modify('+10 hours'), 1800);
        self::assertSame('overlap', $this->api('POST', '/api/time-track/entries/' . $gone->getId() . '/unvoid', [], $this->token(ClientScope::EntriesWrite))['error'] ?? null);
        self::assertResponseStatusCodeSame(409);
    }

    public function testOtherUsersUnknownIdsRunningTimersImportsAndHostDenials(): void
    {
        $entry      = $this->entry(new DateTimeImmutable('today -2 days 09:00'), 600);
        $token      = $this->token(ClientScope::EntriesWrite, ClientScope::EntriesRead, ClientScope::TimerWrite);
        $other      = $this->createUser('other@example.com');
        $otherToken = $this->tokenFor($other, ClientScope::EntriesWrite, ClientScope::EntriesRead);

        foreach (['/void', '/unvoid', '/revisions'] as $suffix) {
            $method = $suffix === '/revisions' ? 'GET' : 'POST';
            self::assertSame('not_found', $this->api($method, '/api/time-track/entries/' . $entry->getId() . $suffix, $method === 'POST' ? [] : null, $otherToken)['error'] ?? null, $suffix);
            self::assertResponseStatusCodeSame(404, 'another user\'s entry looks like an unknown one');
            $this->api($method, '/api/time-track/entries/unknown-id' . $suffix, $method === 'POST' ? [] : null, $token);
            self::assertResponseStatusCodeSame(404);
            $this->api($method, '/api/time-track/entries/' . strtoupper($entry->getId()) . $suffix, $method === 'POST' ? [] : null, $token);
            self::assertResponseStatusCodeSame(404, 'a look-alike id looks like an unknown one');
        }
        $correction = $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => str_repeat('a', 64), 'note' => 'x'], $otherToken);
        self::assertSame(['not_found', 404], [$correction['error'] ?? null, $this->client->getResponse()->getStatusCode()]);

        $timer   = $this->api('POST', '/api/time-track/timer/start', ['taskId' => 'task-1'], $token);
        $timerId = (string) ($timer['timer']['id'] ?? '');
        self::assertSame('timer_running', $this->api('POST', '/api/time-track/entries/' . $timerId . '/void', [], $token)['error'] ?? null);
        self::assertResponseStatusCodeSame(409);
        $this->api('POST', '/api/time-track/entries/' . $timerId . '/void', [], $otherToken);
        self::assertResponseStatusCodeSame(404, 'another user\'s timer is not told apart');

        $start    = new DateTimeImmutable('today -3 days 09:00');
        $imported = TimeEntry::imported($this->managedUser(), new ImportedTimeEntryData('import:1', 'e-1', 'task-1', 'T', null, $start, $start->modify('+1 hour'), 3600, true));
        $this->entityManager()->persist($imported);
        $this->entityManager()->flush();
        self::assertSame('read_only', $this->api('POST', '/api/time-track/entries/' . $imported->getId() . '/void', [], $token)['error'] ?? null);
        self::assertResponseStatusCodeSame(409);
        $version = $this->versionOf($imported->getId());
        self::assertSame('read_only', $this->api('PATCH', '/api/time-track/entries/' . $imported->getId(), ['version' => $version, 'note' => 'x'], $token)['error'] ?? null);
        self::assertResponseStatusCodeSame(409);

        $deny = static function (TimeEntryAccessCheckEvent $event): void {
            if ($event->getAction() === TeamAccessGuard::ACTION_EDIT) {
                $event->deny();
            }
        };
        $this->dispatcher()->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, $deny);
        self::assertSame('forbidden', $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', [], $token)['error'] ?? null);
        self::assertResponseStatusCodeSame(403);
        // Audit ZEL-TT-M1: the correction honours the same edit denial.
        self::assertSame('forbidden', $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $this->versionOf($entry->getId()), 'note' => 'x'], $token)['error'] ?? null);
        self::assertResponseStatusCodeSame(403);
        $this->dispatcher()->removeListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, $deny);
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entry_revisions'));

        // Audit ZEL-TT-L3: an admin's token never reads another user's history on the client API.
        $admin = $this->tokenFor($this->createUser('root@example.com', ['ROLE_USER', 'ROLE_ADMIN']), ClientScope::EntriesRead);
        $this->api('GET', '/api/time-track/entries/' . $entry->getId() . '/revisions', null, $admin);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->events);
    }

    public function testLockedApprovedAndSubmittedPeriodsRefuseVoidsAndCorrections(): void
    {
        $token = $this->token(ClientScope::EntriesWrite);
        $cases = [
            [10, TimesheetLockReason::Manual, 'period_locked'],
            [17, TimesheetLockReason::Approved, 'period_locked'],
            [24, null, 'period_submitted'],
        ];
        foreach ($cases as [$daysAgo, $reason, $code]) {
            $entry = $this->entry((new DateTimeImmutable('today -' . $daysAgo . ' days'))->setTime(9, 0), 600);
            $week  = $entry->getStartedAt()->format('o-\WW');
            $this->entityManager()->persist($reason === null ? TimesheetFixtures::submitted($this->managedUser(), 'org-a', $week) : TimesheetFixtures::locked($this->managedUser(), 'org-a', $week, 'UTC', $reason));
            $this->entityManager()->flush();

            $void = $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', [], $token);
            self::assertResponseStatusCodeSame(409, $code);
            self::assertSame([$code, $code === 'period_locked'], [$void['error'] ?? null, isset($void['lockedThrough'])]);
            $fix = $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $this->versionOf($entry->getId()), 'note' => 'late fix'], $token);
            self::assertResponseStatusCodeSame(409, $code);
            self::assertSame($code, $fix['error'] ?? null);
        }
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entry_revisions'));
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entries WHERE voided_at IS NOT NULL'));
        self::assertSame([], $this->events);
    }

    public function testCorrectAnOwnEntryWithItsVersionAndReadTheHistory(): void
    {
        $start   = (new DateTimeImmutable('today -1 day'))->setTime(9, 0);
        $entry   = $this->entry($start, 1800);
        $token   = $this->tokenOf($this->managedUser(), ClientType::Extension, ClientScope::EntriesWrite, ClientScope::EntriesRead);
        $read    = $this->api('GET', '/api/time-track/entries', null, $token);
        $version = (string) ($read['entries'][0]['version'] ?? '');

        $fixed = $this->api('PATCH', '/api/time-track/v1/entries/' . $entry->getId(), ['version' => $version, 'endedAt' => $start->modify('+20 minutes')->format(DATE_ATOM), 'note' => 'Review', 'description' => 'Spec review', 'reason' => 'forgot to stop'], $token);
        self::assertResponseIsSuccessful();
        self::assertSame([1200, true, 1, 'Review', 'Spec review'], [$fixed['entry']['durationSeconds'] ?? null, $fixed['entry']['corrected'] ?? null, $fixed['entry']['correctionCount'] ?? null, $fixed['entry']['metadata']['note'] ?? null, $fixed['entry']['description'] ?? null]);
        self::assertIsArray($fixed);
        self::assertNotNull($fixed['entry']['correctedAt'] ?? null);

        $stale = $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $version, 'note' => 'again'], $token);
        self::assertSame(['conflict', 409], [$stale['error'] ?? null, $this->client->getResponse()->getStatusCode()], 'a stale version is never overwritten');
        $same = $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $fixed['entry']['version'], 'note' => 'Review'], $token);
        self::assertSame(1, $same['entry']['correctionCount'] ?? null, 'a correction that changes nothing is not counted');

        $history = $this->api('GET', '/api/time-track/entries/' . $entry->getId() . '/revisions', null, $token);
        self::assertIsArray($history);
        self::assertCount(1, $history['revisions'] ?? []);
        $revision = $history['revisions'][0];
        self::assertSame(['corrected', 'extension', 'forgot to stop'], [$revision['kind'], $revision['channel'], $revision['reason']]);
        self::assertSame(['endedAt', 'durationSeconds', 'note', 'description'], array_keys($revision['changes']));
        self::assertSame(['from' => 1800, 'to' => 1200], $revision['changes']['durationSeconds']);
        self::assertSame(['from' => null, 'to' => 'Spec review'], $revision['changes']['description']);

        $event = $this->events[0] ?? null;
        self::assertInstanceOf(TimeEntryCorrectedEvent::class, $event);
        self::assertSame([(string) $this->user->getId(), 'extension', 'forgot to stop'], [$event->actorId, $event->channel, $event->reason]);
        self::assertSame($revision['changes'], $event->changeSet);

        // A voided entry is unvoided first; a web-client token is the `api` channel.
        $api = $this->tokenOf($this->managedUser(), ClientType::Web, ClientScope::EntriesWrite);
        $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', [], $api);
        self::assertSame('voided', $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $this->versionOf($entry->getId()), 'note' => 'x'], $api)['error'] ?? null);
        self::assertResponseStatusCodeSame(409);
        $last = $this->service(TimeEntryHistory::class, TimeEntryHistory::class)->forViewer($this->managedUser(), $entry->getId());
        self::assertNotNull($last);
        self::assertSame('api', $last['revisions'][1]->getChannel()->value);
    }

    /**
     * Since 2.6.0 (host request): every client write asks the `edit` check with the change it guards, and a listener
     * answering a correction sets the correction window, which replaces `manual_entries.max_age_days` (31) for it.
     */
    public function testTheEditCheckSaysWhichChangeAndAListenerSetsTheCorrectionWindow(): void
    {
        $start = (new DateTimeImmutable('today -40 days'))->setTime(9, 0);
        $entry = $this->entry($start, 600);
        $token = $this->token(ClientScope::EntriesWrite);
        $seen  = [];
        $this->dispatcher()->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, static function (TimeEntryAccessCheckEvent $event) use (&$seen): void {
            $seen[] = ['entity', $event->getChange()?->value];
        });
        $this->dispatcher()->addListener(TimeTrackEvents::TIME_ENTRY_ID_ACCESS_CHECK, static function (TimeEntryIdAccessCheckEvent $event) use (&$seen): void {
            $seen[] = ['ids', $event->getChange()?->value];
        });
        $earlier = fn (int $minutes): array => ['version' => $this->versionOf($entry->getId()), 'startedAt' => $start->modify('-' . $minutes . ' minutes')->format(DATE_ATOM)];

        // A listener that only grants keeps the bundle's default window.
        self::assertSame('entry_too_old', $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), $earlier(10), $token)['error'] ?? null);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([['entity', 'correct'], ['ids', 'correct']], $seen);

        // Audit ZER-TT-L1: an entry older than the window keeps its end too; a text-only fix stays allowed.
        self::assertSame('entry_too_old', $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $this->versionOf($entry->getId()), 'endedAt' => $start->modify('+30 minutes')->format(DATE_ATOM)], $token)['error'] ?? null);
        self::assertResponseStatusCodeSame(422);
        $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $this->versionOf($entry->getId()), 'note' => 'typo fixed', 'description' => 'Spec review'], $token);
        self::assertResponseIsSuccessful();

        // The host's window governs once a listener answers it (looser here)…
        $window = static function (TimeEntryAccessCheckEvent $event): void {
            if ($event->getChange() === TimeEntryChangeKind::Correct) {
                $event->setMaxAgeDays(60);
            }
        };
        $this->dispatcher()->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, $window);
        $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), $earlier(10), $token);
        self::assertResponseIsSuccessful();

        // … or stricter, also from the ids-only event.
        $strict = static function (TimeEntryIdAccessCheckEvent $event): void {
            $event->setMaxAgeDays(7);
        };
        $this->dispatcher()->addListener(TimeTrackEvents::TIME_ENTRY_ID_ACCESS_CHECK, $strict);
        self::assertSame('entry_too_old', $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), $earlier(20), $token)['error'] ?? null);
        $this->dispatcher()->removeListener(TimeTrackEvents::TIME_ENTRY_ID_ACCESS_CHECK, $strict);
        $this->dispatcher()->removeListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, $window);

        /** @var list<array{string, string|null}> $seen */
        $seen = [];
        $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', [], $token);
        $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/unvoid', [], $token);
        self::assertResponseIsSuccessful();
        self::assertSame([['entity', 'void'], ['ids', 'void'], ['entity', 'unvoid'], ['ids', 'unvoid']], $seen);

        // Host code keeps its own window on correct() (no access check there).
        $operations = $this->service(TimeEntryOperationsInterface::class, TimeEntryOperationsInterface::class);
        $operations->correct((string) $this->user->getId(), $entry->getId(), $this->versionOf($entry->getId()), new TimeEntryCorrection(startedAt: $start->modify('-30 minutes'), maxAgeDays: 100));
        self::assertSame([], array_slice($seen, 4));
    }

    /**
     * Since 2.6.0 (host request): the public port runs the bundle's own revision-text erasure for a host that anonymises
     * entries itself — by entry ids, by owner, the reasons a person wrote, and the person as actor — idempotent, and the
     * host's entity manager keeps its entities.
     */
    public function testTheRevisionTextsEraserPort(): void
    {
        $entry      = $this->entry((new DateTimeImmutable('today -1 day'))->setTime(9, 0), 600);
        $second     = $this->entry((new DateTimeImmutable('today -2 days'))->setTime(9, 0), 600);
        $manager    = $this->createUser('manager@example.com', ['ROLE_USER', 'ROLE_ADMIN']);
        $managerId  = (string) $manager->getId();
        $ownerId    = (string) $this->user->getId();
        $operations = $this->service(TimeEntryOperationsInterface::class, TimeEntryOperationsInterface::class);
        $operations->correct($ownerId, $entry->getId(), $this->versionOf($entry->getId()), (new TimeEntryCorrection())->withNote('Call with Dr. Example')->by(EntryChangeChannel::Web, $managerId, 'Ana asked me'));
        $operations->correct($ownerId, $second->getId(), $this->versionOf($second->getId()), (new TimeEntryCorrection())->withNote('Second note')->by(EntryChangeChannel::Web, $ownerId, 'own words'));
        $conn = $this->entityManager()->getConnection();
        $conn->executeStatement('UPDATE time_track_entries SET voided_at = ?, voided_by = ?, void_reason = ? WHERE id = ?', ['2026-11-28 10:00:00', $managerId, 'voided for Ana', $entry->getId()]);
        $eraser = $this->service(TimeEntryRevisionTextsEraserInterface::class, TimeEntryRevisionTextsEraserInterface::class);
        $host   = $this->managedUser();

        self::assertSame(0, $eraser->erase([]));
        self::assertSame(1, $eraser->eraseReasonsBy($managerId));
        self::assertSame([null, null], array_values($conn->fetchAssociative('SELECT r.reason, e.void_reason FROM time_track_entry_revisions r JOIN time_track_entries e ON e.id = r.entry_id WHERE e.id = ?', [$entry->getId()]) ?: []));
        self::assertSame(1, $eraser->eraseActor($managerId));
        self::assertSame([null, null, null], array_values($conn->fetchAssociative('SELECT r.actor_ref, e.voided_by, e.corrected_by FROM time_track_entry_revisions r JOIN time_track_entries e ON e.id = r.entry_id WHERE e.id = ?', [$entry->getId()]) ?: []));
        self::assertSame(0, $eraser->eraseActor($managerId), 'idempotent');

        self::assertSame(1, $eraser->erase([$entry->getId(), 'unknown-id']));
        self::assertStringNotContainsString('Dr. Example', (string) $conn->fetchOne('SELECT changes FROM time_track_entry_revisions WHERE entry_id = ?', [$entry->getId()]));
        self::assertStringContainsString('Second note', (string) $conn->fetchOne('SELECT changes FROM time_track_entry_revisions WHERE entry_id = ?', [$second->getId()]), 'only the entries named');
        self::assertSame(0, $eraser->erase([$entry->getId()]), 'idempotent');

        self::assertSame(0, $eraser->eraseOwnedBy($managerId), 'the manager owns no entry');
        self::assertSame(1, $eraser->eraseOwnedBy($ownerId));
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM time_track_entry_revisions WHERE reason IS NOT NULL'));
        self::assertSame(2, (int) $conn->fetchOne('SELECT COUNT(*) FROM time_track_entry_revisions'), 'the history stays');
        self::assertTrue($this->entityManager()->contains($host), 'the host\'s entity manager is never cleared');

        foreach (['', ' ' . $ownerId, $ownerId . "\u{200B}"] as $bad) {
            foreach (['eraseOwnedBy', 'eraseReasonsBy', 'eraseActor'] as $method) {
                try {
                    $eraser->{$method}($bad);
                    self::fail($method . ' refuses an id that is not exact');
                } catch (InvalidArgumentException) {
                }
            }
        }
    }

    public function testBadBodiesScopesAndBudgets(): void
    {
        $this->freezeRateLimitClock();
        $entry   = $this->entry((new DateTimeImmutable('today -1 day'))->setTime(9, 0), 600);
        $token   = $this->token(ClientScope::EntriesWrite);
        $version = $this->versionOf($entry->getId());
        foreach ([
            ['version' => $version, 'taskId' => 'x'],
            ['note' => 'no version'],
            ['version' => 'nope'],
            ['version' => $version, 'startedAt' => 'yesterday'],
            ['version' => $version, 'note' => str_repeat('n', 501)],
            ['version' => $version, 'reason' => str_repeat('r', 256)],
            ['version' => $version, 'subject' => 'bad'],
            ['version' => $version, 'startedAt' => (new DateTimeImmutable('today -2 days 09:00'))->format(DATE_ATOM), 'note' => str_repeat('n', 10)] + ['durationSeconds' => 0],
        ] as $body) {
            self::assertSame('invalid_request', $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), $body, $token)['error'] ?? null, (string) json_encode($body));
            self::assertResponseStatusCodeSame(400);
        }
        // A body with billable is the billable branch (off here with manual_entries.enabled false, as in 1.21).
        $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $version, 'billable' => true], $token);
        self::assertResponseStatusCodeSame(404);
        // A subject nobody may log on (no provider): the allocation refusal, nothing written.
        $refused = $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $version, 'subject' => ['type' => 'client', 'id' => 'c-1']], $token);
        self::assertSame('subject_forbidden', $refused['error'] ?? null);
        self::assertResponseStatusCodeSame(403);
        foreach ([['why' => 'x'], ['reason' => str_repeat('r', 256)], ['reason' => 7]] as $body) {
            self::assertSame('invalid_request', $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', $body, $token)['error'] ?? null);
            self::assertResponseStatusCodeSame(400);
        }

        // Without entries:write: 403 insufficient_scope with the scope named, before the body is read.
        $read = $this->token(ClientScope::EntriesRead, ClientScope::TimerWrite);
        foreach ([['POST', '/void', []], ['POST', '/unvoid', []], ['PATCH', '', ['version' => $version, 'note' => 'x']]] as [$method, $suffix, $body]) {
            $answer = $this->api($method, '/api/time-track/entries/' . $entry->getId() . $suffix, $body, $read);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(['error' => 'insufficient_scope', 'message' => 'The token lacks the "entries:write" scope.'], $answer);
            self::assertSame('Bearer error="insufficient_scope", scope="entries:write"', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        }
        self::assertSame('insufficient_scope', $this->api('GET', '/api/time-track/entries/' . $entry->getId() . '/revisions', null, $token)['error'] ?? null, 'the history needs entries:read');
        $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void');
        self::assertResponseStatusCodeSame(401);

        // 120 voids and unvoids per hour per token, both paths together.
        for ($i = 0; $i < TimeTrackCalendarApiController::ENTRIES_VOID_PER_HOUR; ++$i) {
            $this->api('POST', '/api/time-track/entries/probe-' . $i . ($i % 2 === 0 ? '/void' : '/unvoid'), [], $token);
        }
        $limited = $this->api('POST', '/api/time-track/v1/entries/' . $entry->getId() . '/void', [], $token);
        self::assertResponseStatusCodeSame(429);
        self::assertSame('rate_limited', $limited['error'] ?? null);
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
        $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', [], $this->token(ClientScope::EntriesWrite));
        self::assertResponseIsSuccessful('another token has its own budget');
    }

    /**
     * @return iterable<string, array{0: TimeEntryErasure}>
     */
    public static function erasureModes(): iterable
    {
        yield 'anonymise' => [TimeEntryErasure::Anonymise];
        yield 'free text' => [TimeEntryErasure::FreeText];
    }

    /**
     * Audit ZEL-TT-M2: both modes clear the entry's note and description, so the copies in its revisions (note /
     * description values become {"erased": true}, reasons NULL) and its void reason go too, in the same unit; the rows,
     * their order and the time stay. Only the actor of a revision is cleared otherwise.
     */
    #[DataProvider('erasureModes')]
    public function testErasureKeepsTheHistoryAndRemovesItsTexts(TimeEntryErasure $mode): void
    {
        $entry = $this->entry((new DateTimeImmutable('today -1 day'))->setTime(9, 0), 600);
        $token = $this->token(ClientScope::EntriesWrite, ClientScope::EntriesRead);
        $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $this->versionOf($entry->getId()), 'note' => 'Call with Dr. Example', 'reason' => 'my words'], $token);
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/time-track/entries/' . $entry->getId() . '/void', ['reason' => 'mistake'], $token);
        $data = $this->service(TimeTrackPersonalDataInterface::class, TimeTrackPersonalDataInterface::class);

        $export = $data->export((string) $this->user->getId());
        self::assertSame([[$entry->getId(), true, 'corrected', 'my words'], [$entry->getId(), true, 'voided', 'mistake']], array_map(static fn (array $r): array => [$r['entryId'], $r['ownEntry'], $r['kind'], $r['reason']], $export['entryRevisions']));

        $result = $data->erase((string) $this->user->getId(), $mode);
        self::assertSame([2, 2], [$result->revisionActorsErased, $result->revisionTextsErased]);
        $conn = $this->entityManager()->getConnection();
        self::assertSame([2, 0, 0], [(int) $conn->fetchOne('SELECT COUNT(*) FROM time_track_entry_revisions'), (int) $conn->fetchOne('SELECT COUNT(*) FROM time_track_entry_revisions WHERE actor_ref IS NOT NULL OR reason IS NOT NULL'), (int) $conn->fetchOne('SELECT COUNT(*) FROM time_track_entries WHERE voided_by IS NOT NULL OR void_reason IS NOT NULL')]);
        self::assertNotNull($conn->fetchOne('SELECT voided_at FROM time_track_entries'), 'the entry stays voided');
        $changes = json_decode((string) $conn->fetchOne('SELECT changes FROM time_track_entry_revisions WHERE seq = 1'), true);
        self::assertEquals(['from' => null, 'to' => ['erased' => true]], $changes['note'] ?? null, 'MySQL may reorder the JSON keys');
        self::assertStringNotContainsString('Dr. Example', (string) json_encode($conn->fetchAllAssociative('SELECT * FROM time_track_entry_revisions')));
    }

    /**
     * Audit ZEL-v-I1 (2.5.1): erasing a person who corrected someone else's entry clears the actor and also the reason
     * they wrote (both modes); the revision, its change set and the owner's note stay.
     */
    #[DataProvider('erasureModes')]
    public function testErasureClearsTheReasonsThePersonWroteOnOthersEntries(TimeEntryErasure $mode): void
    {
        $entry      = $this->entry((new DateTimeImmutable('today -1 day'))->setTime(9, 0), 600);
        $manager    = $this->createUser('manager@example.com', ['ROLE_USER', 'ROLE_ADMIN']);
        $operations = $this->service(TimeEntryOperationsInterface::class, TimeEntryOperationsInterface::class);
        $operations->correct((string) $this->user->getId(), $entry->getId(), $this->versionOf($entry->getId()), (new TimeEntryCorrection())->withNote('Client meeting')->by(EntryChangeChannel::Web, (string) $manager->getId(), 'Ana asked me, see her mail'));
        $operations->correct((string) $this->user->getId(), $entry->getId(), $this->versionOf($entry->getId()), (new TimeEntryCorrection())->withNote('Client meeting 2')->by(EntryChangeChannel::Web, (string) $this->user->getId(), 'my own words'));
        $conn = $this->entityManager()->getConnection();
        $conn->executeStatement('UPDATE time_track_entries SET voided_at = ?, voided_by = ?, void_reason = ?', ['2026-11-28 10:00:00', (string) $manager->getId(), 'voided for Ana']);

        $result = $this->service(TimeTrackPersonalDataInterface::class, TimeTrackPersonalDataInterface::class)->erase((string) $manager->getId(), $mode);

        self::assertSame([1, 0, 1], [$result->revisionActorsErased, $result->revisionTextsErased, $result->revisionReasonsErased]);
        self::assertSame([null, null], array_values($conn->fetchAssociative('SELECT voided_by, void_reason FROM time_track_entries') ?: []), 'the void reason they wrote goes too');
        self::assertSame([[1, null, null], [2, (string) $this->user->getId(), 'my own words']], array_map(static fn (array $r): array => [(int) $r['seq'], $r['actor_ref'] === null ? null : (string) $r['actor_ref'], $r['reason']], $conn->fetchAllAssociative('SELECT seq, actor_ref, reason FROM time_track_entry_revisions ORDER BY seq')));
        self::assertStringContainsString('Client meeting 2', (string) $conn->fetchOne('SELECT metadata FROM time_track_entries'), 'the owner\'s entry is not touched');
        self::assertStringContainsString('Client meeting', (string) $conn->fetchOne('SELECT changes FROM time_track_entry_revisions WHERE seq = 1'), 'the change set stays');
        self::assertSame(0, $this->service(TimeTrackPersonalDataInterface::class, TimeTrackPersonalDataInterface::class)->erase((string) $manager->getId(), $mode)->revisionReasonsErased, 'idempotent');
    }

    /**
     * Audit ZEL-v-I1 (2.5.1): anonymising a person's entries (as an owner, or under a deleted user's reference) also
     * clears the reasons that person wrote on others' entries; a reference that names no user clears none.
     */
    public function testAnonymisingAPersonClearsTheReasonsTheyWroteOnOthersEntries(): void
    {
        $entry      = $this->entry((new DateTimeImmutable('today -1 day'))->setTime(9, 0), 600);
        $manager    = $this->createUser('manager@example.com', ['ROLE_USER', 'ROLE_ADMIN']);
        $operations = $this->service(TimeEntryOperationsInterface::class, TimeEntryOperationsInterface::class);
        $correct    = function (string $reason) use ($operations, $entry, $manager): void {
            $operations->correct((string) $this->user->getId(), $entry->getId(), $this->versionOf($entry->getId()), (new TimeEntryCorrection())->withNote($reason)->by(EntryChangeChannel::Web, (string) $manager->getId(), $reason));
        };
        $conn    = $this->entityManager()->getConnection();
        $reasons = static fn (): array => array_map(static fn (mixed $reason): ?string => $reason === null ? null : (string) $reason, $conn->fetchFirstColumn('SELECT reason FROM time_track_entry_revisions ORDER BY seq'));
        $store   = $this->service(TimeEntryRepositoryInterface::class, DoctrineOrmTimeEntryRepository::class);

        $correct('first');
        $conn->executeStatement('UPDATE time_track_entries SET voided_at = ?, voided_by = ?, void_reason = ?', ['2026-11-28 10:00:00', (string) $manager->getId(), 'voided for Ana']);
        $store->anonymiseOwner((string) $manager->getId(), new DateTimeImmutable());
        self::assertSame([null], $reasons());
        self::assertNull($conn->fetchOne('SELECT void_reason FROM time_track_entries'));
        $conn->executeStatement('UPDATE time_track_entries SET voided_at = NULL, voided_by = NULL');

        $correct('second');
        $store->anonymisePerson('user:', new DateTimeImmutable());
        $store->anonymisePerson('former:' . $manager->getId(), new DateTimeImmutable());
        self::assertSame([null, 'second'], $reasons(), 'no user named');
        $store->anonymisePerson(TimeEntry::USER_REF_PREFIX . $manager->getId(), new DateTimeImmutable());
        self::assertSame([null, null], $reasons());
        self::assertStringContainsString('second', (string) $conn->fetchOne('SELECT metadata FROM time_track_entries'), 'the owner\'s entry is not touched');
    }

    /**
     * Audit ZEL-TT-L4: the art. 15 export lists the history of the user's own entries, also changes others made, and the
     * changes the user made to others' entries with their texts as lengths only.
     */
    public function testTheExportListsTheHistoryOfOwnEntriesAndReducesOthersTexts(): void
    {
        $entry      = $this->entry((new DateTimeImmutable('today -1 day'))->setTime(9, 0), 600);
        $manager    = $this->createUser('manager@example.com', ['ROLE_USER', 'ROLE_ADMIN']);
        $operations = $this->service(TimeEntryOperationsInterface::class, TimeEntryOperationsInterface::class);
        $operations->correct((string) $this->user->getId(), $entry->getId(), $this->versionOf($entry->getId()), (new TimeEntryCorrection())->withNote('Client meeting')->by(EntryChangeChannel::Web, (string) $manager->getId(), 'fixed by manager'));
        $data = $this->service(TimeTrackPersonalDataInterface::class, TimeTrackPersonalDataInterface::class);

        $mine = $data->export((string) $this->user->getId())['entryRevisions'];
        self::assertSame([[true, (string) $manager->getId(), ['from' => null, 'to' => 'Client meeting'], 'fixed by manager']], array_map(static fn (array $r): array => [$r['ownEntry'], $r['actorId'], $r['changes']['note'], $r['reason']], $mine));
        $theirs = $data->export((string) $manager->getId())['entryRevisions'];
        self::assertSame([[false, ['from' => null, 'to' => ['length' => 14]]]], array_map(static fn (array $r): array => [$r['ownEntry'], $r['changes']['note']], $theirs));
    }

    /**
     * Audit ZEL-TT-I2: two writers taking the same revision `seq` (a store without the owner's serialisation) is a
     * transient failure (409 + CONFLICT_001 on a route), never a 500.
     */
    public function testARevisionSeqCollisionIsATransientFailure(): void
    {
        $entry = $this->entry((new DateTimeImmutable('today -1 day'))->setTime(9, 0), 600);
        $real  = $this->service(TimeEntryRepositoryInterface::class, DoctrineOrmTimeEntryRepository::class);
        $store = new class($real) implements TimeEntryRepositoryInterface, LockingFindableTimeEntryRepositoryInterface, UserSerialisedTimeEntryRepositoryInterface {
            public function __construct(private readonly DoctrineOrmTimeEntryRepository $real)
            {
            }

            public function save(TimeEntry $entry): void
            {
                $this->real->save($entry);
            }

            public function findByUserAndPeriod(string $userId, DateTimeImmutable $from, DateTimeImmutable $to): array
            {
                return $this->real->findByUserAndPeriod($userId, $from, $to);
            }

            public function findById(string $id): ?TimeEntry
            {
                return $this->real->findById($id);
            }

            public function findForUpdate(string $id): ?TimeEntry
            {
                return $this->real->findForUpdate($id);
            }

            public function inUserTransaction(object $user, callable $operation): mixed
            {
                throw new UniqueConstraintViolationException(new class('uniq_time_track_entry_revisions_seq') extends Exception implements \Doctrine\DBAL\Driver\Exception {
                    public function getSQLState(): string
                    {
                        return '23000';
                    }
                }, null);
            }
        };
        foreach ([
            fn () => ServiceCopy::with($this->service(TimeEntryOperationsInterface::class, TimeEntryOperations::class), ['entries' => $store])->correct((string) $this->user->getId(), $entry->getId(), $this->versionOf($entry->getId()), (new TimeEntryCorrection())->withNote('x')),
            fn () => ServiceCopy::with($this->service(TimeEntryVoidService::class, TimeEntryVoidService::class), ['entries' => $store])->voidOwn($this->managedUser(), $entry->getId(), EntryChangeChannel::Desktop),
        ] as $write) {
            try {
                $write();
                self::fail('the collision must surface');
            } catch (TransientStorageFailure $failure) {
                self::assertSame(1, $failure->retryAfterSeconds());
                self::assertInstanceOf(UniqueConstraintViolationException::class, $failure->getPrevious());
            }
        }
    }

    public function testTheRoutesAnswer404WithoutTheirServices(): void
    {
        $controller = self::getContainer()->get(TimeTrackCalendarApiController::class);
        self::assertInstanceOf(TimeTrackCalendarApiController::class, $controller);
        $without = ServiceCopy::with($controller, ['voids' => null, 'history' => null, 'operations' => null]);
        $entry   = $this->entry((new DateTimeImmutable('today -1 day'))->setTime(9, 0), 600);
        $token   = $this->token(ClientScope::EntriesWrite, ClientScope::EntriesRead);
        $request = static fn (string $method, string $body = ''): Request => Request::create('/x', $method, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'], content: $body);
        self::assertSame(404, $without->voidEntry($request('POST'), $entry->getId())->getStatusCode());
        self::assertSame(404, $without->entryRevisions($request('GET'), $entry->getId())->getStatusCode());
        self::assertSame(404, $without->updateEntry($request('PATCH', '{"version":"' . $this->versionOf($entry->getId()) . '","note":"x"}'), $entry->getId())->getStatusCode());
    }

    private function versionOf(string $entryId): string
    {
        $record = $this->service(TimeEntryQueryInterface::class, TimeEntryQueryInterface::class)->find($entryId);
        self::assertNotNull($record);

        return $record->version();
    }

    private function entry(DateTimeImmutable $start, int $seconds): TimeEntry
    {
        $entry = (new TimeEntry($this->managedUser(), 'task-1', 'Task', null, $start, $start->modify('+' . $seconds . ' seconds'), $seconds, TimeEntrySource::Desktop))->assignScopeKey('org-a');
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();

        return $entry;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function service(string $id, string $type): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($type, $service);

        return $service;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return $this->service(EventDispatcherInterface::class, EventDispatcherInterface::class);
    }

    private function token(ClientScope ...$scopes): string
    {
        return $this->tokenFor($this->managedUser(), ...$scopes);
    }

    private function managedUser(): AppUser
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);

        return $user;
    }

    private function tokenFor(UserInterface $user, ClientScope ...$scopes): string
    {
        return $this->tokenOf($user, ClientType::Desktop, ...$scopes);
    }

    private function tokenOf(UserInterface $user, ClientType $clientType, ClientScope ...$scopes): string
    {
        $auth = $this->service(ClientAuthService::class, ClientAuthService::class);

        return (string) $auth->issueToken($user, $clientType, null, array_values($scopes))['token'];
    }
}
