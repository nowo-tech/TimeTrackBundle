<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Enum\EntryChangeChannel;
use Nowo\TimeTrackBundle\Enum\TimeEntryChangeKind;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Event\ImportedTimeEntriesVoidAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\ImportedTimeEntriesVoidedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryIdAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryUnvoidedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryVoidedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\TimeEntryVoidRefusedException;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryCriteria;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryPerson;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryScope;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryVoidResult;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter;
use Nowo\TimeTrackBundle\Import\InvalidImportedTimeEntryException;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimeEntryRepository;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRevisionRepositoryInterface;
use Nowo\TimeTrackBundle\Service\ImportedTimeEntryVoidService;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Service\TimeEntryVoidService;
use Nowo\TimeTrackBundle\Tests\Support\HookClock;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimeEntryRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimesheetRepository;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_map;
use function array_values;
use function base64_encode;
use function count;
use function crc32;
use function implode;
use function rtrim;
use function str_repeat;
use function strtr;

/**
 * Since 2.9.0 (TT-VOID-IMPORTED, Beacon spec 208 T017, `imports.voidable`): a manager voids (and restores) imported time
 * instead of deleting it — one entry (`TimeEntryVoidService`, the host's `void_imported` grant, denied by default) or
 * every imported entry of a source / task / owner / person in resumable batches (`ImportedTimeEntryVoidService`); the
 * next import keeps the void and a removal upstream keeps a voided row; refused for anonymised entries and while the
 * option is off. Runs on SQLite and, in the functional and "Load readiness" CI jobs, on MySQL, MariaDB and PostgreSQL.
 */
final class ImportedVoidTest extends FunctionalTestCase
{
    private const SOURCE = 'clickup:dir-1';

    /** @var list<object|null> */
    private array $events = [];

    private bool $grant = true;

    /** Audit ZHK-L3: the host's answer to the bulk access check (null = no listener answers). */
    private ?bool $bulkGrant = true;

    /** @var list<ImportedTimeEntriesVoidAccessCheckEvent> */
    private array $bulkChecks = [];

    protected static function timeTrackConfig(): array
    {
        return ['imports' => ['voidable' => true]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->events     = [];
        $this->grant      = true;
        $this->bulkGrant  = true;
        $this->bulkChecks = [];
        $dispatcher       = $this->dispatcher();
        $dispatcher->addListener(TimeTrackEvents::IMPORTED_TIME_ENTRIES_VOID_ACCESS_CHECK, function (ImportedTimeEntriesVoidAccessCheckEvent $event): void {
            $this->bulkChecks[] = $event;
            if ($this->bulkGrant === true) {
                $event->grant();
            } elseif ($this->bulkGrant === false) {
                $event->deny();
            }
        });
        $dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, function (TimeEntryAccessCheckEvent $event): void {
            if ($event->getAction() === 'void_imported') {
                $this->events[] = $event->getChange();
                $this->grant ? $event->grant() : $event->deny();
            }
        });
        foreach ([TimeTrackEvents::TIME_ENTRY_VOIDED, TimeTrackEvents::TIME_ENTRY_UNVOIDED, TimeTrackEvents::TIME_ENTRIES_IMPORTED_VOIDED, TimeTrackEvents::TIME_ENTRIES_IMPORTED_UNVOIDED] as $name) {
            $dispatcher->addListener($name, function (object $event): void {
                $this->events[] = $event;
            });
        }
    }

    public function testAManagerVoidsAndRestoresOneImportedEntry(): void
    {
        $entry = $this->import('e-1');
        $voids = $this->voids();

        $voided = $voids->void($this->user, $entry, EntryChangeChannel::Web, 'Duplicate of the Jira log');
        self::assertTrue($voided->isVoided());
        self::assertTrue($voided->isReadOnly(), 'still read-only for every other change');
        self::assertSame('Duplicate of the Jira log', $voided->getVoidReason());
        self::assertSame((string) $this->user->getId(), $voided->getVoidedBy());
        self::assertSame(TimeEntryChangeKind::Void, $this->events[0]);
        $event = $this->events[1];
        self::assertInstanceOf(TimeEntryVoidedEvent::class, $event);
        self::assertSame(self::SOURCE, $event->externalSource);
        self::assertNull($event->personRef);
        self::assertSame((string) $this->user->getId(), $event->ownerId);

        try {
            $voids->void($this->user, $this->reload('e-1'), EntryChangeChannel::Web, 'again');
            self::fail('expected already_voided');
        } catch (TimeEntryVoidRefusedException $refused) {
            self::assertSame(TimeEntryVoidRefusedException::ALREADY_VOIDED, $refused->errorCode);
        }

        $restored = $voids->unvoid($this->user, $this->reload('e-1'), EntryChangeChannel::Web, 'Not a duplicate');
        self::assertFalse($restored->isVoided());
        self::assertInstanceOf(TimeEntryUnvoidedEvent::class, $this->events[4] ?? null);
        self::assertSame(['voided', 'unvoided'], array_map(static fn (TimeEntryRevision $r): string => $r->getKind()->value, $this->revisions()->forEntry($entry->getId())));
    }

    public function testTheGrantIsDeniedByDefaultAndAskedForImportedEntriesOnly(): void
    {
        $entry       = $this->import('e-1');
        $this->grant = false;
        $this->assertRefused(TimeEntryVoidRefusedException::FORBIDDEN, fn (): TimeEntry => $this->voids()->void($this->user, $entry, EntryChangeChannel::Web, 'x'));

        $denyAll = static function (TimeEntryIdAccessCheckEvent $event): void {
            if ($event->getAction() === 'void_imported') {
                $event->deny();
            }
        };
        $this->grant = true;
        $this->dispatcher()->addListener(TimeTrackEvents::TIME_ENTRY_ID_ACCESS_CHECK, $denyAll);
        $this->assertRefused(TimeEntryVoidRefusedException::FORBIDDEN, fn (): TimeEntry => $this->voids()->void($this->user, $entry, EntryChangeChannel::Web, 'x'));
        $this->dispatcher()->removeListener(TimeTrackEvents::TIME_ENTRY_ID_ACCESS_CHECK, $denyAll);
        self::assertFalse($this->reload('e-1')->isVoided());
    }

    public function testRefusedWhileTheOptionIsOffAndForAnonymisedEntries(): void
    {
        $entry = $this->import('e-1');
        $off   = ServiceCopy::with($this->voids(), ['importsVoidable' => false]);
        $this->assertRefused(TimeEntryVoidRefusedException::READ_ONLY, fn () => $off->void($this->user, $entry, EntryChangeChannel::Web, 'x'));
        try {
            $entry->void(new DateTimeImmutable(), 'x', 'x');
            self::fail('the entity refuses an imported entry unless allowed');
        } catch (LogicException) {
        }

        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_entries SET user_id = NULL, person_ref = NULL, anonymised_at = ? WHERE id = ?', ['2026-11-01 10:00:00', $entry->getId()]);
        $this->clearEntityManagers();
        $this->assertRefused(TimeEntryVoidRefusedException::ANONYMISED, fn (): TimeEntry => $this->voids()->void($this->user, $this->reload('e-1'), EntryChangeChannel::Web, 'x'));

        $this->expectException(LogicException::class);
        ServiceCopy::with($this->bulk(), ['enabled' => false])->voidImported($this->user, new ImportedTimeEntryCriteria(self::SOURCE), 'x');
    }

    public function testAPersonsOwnerlessEntryIsVoidedAndALockedPeriodIsRefused(): void
    {
        $this->writer()->upsertForPerson(new ImportedTimeEntryPerson('person-7', 'Ana'), $this->data('p-1'));
        $entry  = $this->reload('p-1');
        $voided = $this->voids()->void($this->user, $entry, EntryChangeChannel::Web, 'Not ours');
        self::assertTrue($voided->isVoided());
        $event = $this->events[1] ?? null;
        self::assertInstanceOf(TimeEntryVoidedEvent::class, $event);
        self::assertSame('', $event->ownerId);
        self::assertSame('person-7', $event->personRef);
        $this->voids()->unvoid($this->user, $this->reload('p-1'), EntryChangeChannel::Web, 'Ours after all');

        // A former user's entry (`user:<id>`, judged by that user's timesheets): this store cannot find them, so it fails closed.
        $this->writer()->upsertForPerson(new ImportedTimeEntryPerson('person-8', 'Former'), $this->data('p-2'));
        $this->entityManager()->getConnection()->executeStatement("UPDATE time_track_entries SET person_ref = 'user:42' WHERE external_id = 'p-2'");
        $this->clearEntityManagers();
        $locked = ServiceCopy::with($this->voids(), ['periodLockGuard' => new PeriodLockGuard(new InMemoryTimesheetRepository())]);
        $this->assertRefused(TimeEntryVoidRefusedException::PERIOD_LOCKED, fn () => $locked->void($this->user, $this->reload('p-2'), EntryChangeChannel::Web, 'x'));
        self::assertFalse($this->reload('p-2')->isVoided());
    }

    public function testAnEntryChangedMeanwhileIsNotFound(): void
    {
        $entry = $this->import('e-1');
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_entries SET user_id = ? WHERE id = ?', [$this->createUser('other@example.com')->getId(), $entry->getId()]);
        $this->assertRefused(TimeEntryVoidRefusedException::NOT_FOUND, fn (): TimeEntry => $this->voids()->void($this->user, $entry, EntryChangeChannel::Web, 'x'));
    }

    public function testTheNextImportKeepsTheVoidAndARemovalKeepsAVoidedRow(): void
    {
        $this->import('e-1');
        $this->import('e-2');
        $this->voids()->void($this->user, $this->reload('e-1'), EntryChangeChannel::Web, 'Duplicate');

        $result = $this->writer()->upsertMany([[$this->user, $this->data('e-1', seconds: 1800)], [$this->user, $this->data('e-2', seconds: 1800)]]);
        self::assertSame(2, $result->updated);
        $this->clearEntityManagers();
        $kept = $this->reload('e-1');
        self::assertSame(1800, $kept->getDurationSeconds(), 'the import still updates the row');
        self::assertTrue($kept->isVoided(), 'and never clears the void');
        self::assertSame('Duplicate', $kept->getVoidReason());

        self::assertSame(1, $this->writer()->removeForSource(self::SOURCE), 'removed upstream: only the live row goes');
        $this->clearEntityManagers();
        self::assertTrue($this->reload('e-1')->isVoided(), 'a voided row stays, voided');
        self::assertSame(0, $this->writer()->remove(self::SOURCE, 'e-1'));

        $off = ServiceCopy::with($this->writer(), ['keepVoided' => false]);
        self::assertSame(1, $off->remove(self::SOURCE, 'e-1'), 'option off: removals delete as up to 2.8');
    }

    public function testAVoidCommittedBetweenTheReadAndTheDeleteOfARemovalWins(): void
    {
        $this->import('e-1');
        $this->import('e-2');
        $connection = $this->entityManager()->getConnection();
        $store      = $this->store();

        // The removal reads both rows as not voided; a void of e-1 commits before its DELETE runs.
        $removal = $store->removeImportedWhere(ImportedTimeEntryScope::source(self::SOURCE), static function (array $row) use ($connection): bool {
            if (($row['voided'] ?? null) === false && $row['id'] !== '') {
                $connection->executeStatement("UPDATE time_track_entries SET voided_at = ?, voided_by = 'other' WHERE external_id = 'e-1'", ['2026-11-01 10:00:00']);
            }

            return false;
        });
        self::assertSame(1, $removal->count);
        self::assertSame(1, $removal->kept, 'the row voided meanwhile is kept, and counted as kept');
        $this->clearEntityManagers();
        self::assertTrue($this->reload('e-1')->isVoided());
        self::assertNull($store->findByExternal(self::SOURCE, 'e-2'));
    }

    public function testTheBulkFormVoidsInResumableBatchesAndRestores(): void
    {
        $other = $this->createUser('other@example.com');
        for ($i = 1; $i <= 5; ++$i) {
            $this->import('e-' . $i, $i <= 3 ? 'task-1' : 'task-2');
        }
        $this->writer()->upsert($other, $this->data('o-1', 'task-9'));
        $this->writer()->upsertForPerson(new ImportedTimeEntryPerson('person-7'), $this->data('p-1', 'task-9'));
        $this->writer()->upsert($this->user, $this->data('x-1', source: 'jira:site-1'));
        $this->voids()->void($this->user, $this->reload('e-2'), EntryChangeChannel::Web, 'Earlier');
        $bulk     = $this->bulk();
        $criteria = new ImportedTimeEntryCriteria(self::SOURCE, 'task-1');

        // Three entries of task-1 (one already voided), two per batch, in id order: two batches, then nothing left.
        $first = $bulk->voidImported($this->user, $criteria, 'Wrong board', 2);
        self::assertFalse($first->isDone());
        $second = $bulk->voidImported($this->user, $criteria, 'Wrong board', 2, $first->nextCursor);
        self::assertTrue($second->isDone(), 'fewer entries than the batch: the criteria is done');
        self::assertSame([2, 1], [$first->changed + $second->changed, $first->skipped + $second->skipped], 'e-1 and e-3 voided, e-2 already voided');
        self::assertSame(3, $first->changed + $first->skipped + $second->changed + $second->skipped);

        $this->clearEntityManagers();
        self::assertSame([true, true, true, false, false], array_map(fn (int $i): bool => $this->reload('e-' . $i)->isVoided(), [1, 2, 3, 4, 5]));
        self::assertSame('Earlier', $this->reload('e-2')->getVoidReason(), 'an entry already voided keeps its own reason');
        self::assertFalse($this->reload('o-1')->isVoided());
        self::assertFalse($this->reload('x-1', 'jira:site-1')->isVoided());

        $events = array_values(array_filter($this->events, static fn (mixed $e): bool => $e instanceof ImportedTimeEntriesVoidedEvent));
        self::assertGreaterThanOrEqual(1, count($events), 'one event per batch that changed entries');
        self::assertSame(['task', 'task-1', 'Wrong board', false, (string) $this->user->getId()], [$events[0]->criteriaKind, $events[0]->taskId, $events[0]->reason, $events[0]->unvoided, $events[0]->actorId]);
        self::assertSame(['task-1' => 3600 * $events[0]->count], $events[0]->secondsByTask);

        // Owner and person criteria; then a restore of everything of the source.
        self::assertSame(1, $bulk->voidImported($this->user, new ImportedTimeEntryCriteria(self::SOURCE, ownerId: (string) $other->getId()), 'Other', 50)->changed);
        self::assertSame(1, $bulk->voidImported($this->user, new ImportedTimeEntryCriteria(self::SOURCE, personRef: 'person-7'), 'Person', 50)->changed);
        $restore = $bulk->unvoidImported($this->user, new ImportedTimeEntryCriteria(self::SOURCE), 'Restore', 500);
        self::assertTrue($restore->isDone());
        self::assertTrue($restore->unvoided);
        self::assertSame([5, 2], [$restore->changed, $restore->skipped]);
        $this->clearEntityManagers();
        self::assertFalse($this->reload('e-2')->isVoided());
        self::assertSame('voided,unvoided', implode(',', array_map(static fn (TimeEntryRevision $r): string => $r->getKind()->value, $this->revisions()->forEntry($this->reload('e-1')->getId()))));
    }

    public function testTheBulkCursorIsBoundToTheCallAndTheReasonIsRequired(): void
    {
        for ($i = 1; $i <= 3; ++$i) {
            $this->import('e-' . $i);
        }
        $bulk     = $this->bulk();
        $criteria = new ImportedTimeEntryCriteria(self::SOURCE);
        $cursor   = (string) $bulk->voidImported($this->user, $criteria, 'r', 1)->nextCursor;

        foreach ([
            fn (): ImportedTimeEntryVoidResult => $bulk->voidImported($this->user, new ImportedTimeEntryCriteria(self::SOURCE, 'task-1'), 'r', 1, $cursor),
            fn (): ImportedTimeEntryVoidResult => $bulk->unvoidImported($this->user, $criteria, 'r', 1, $cursor),
            fn (): ImportedTimeEntryVoidResult => $bulk->voidImported($this->createUser('other@example.com'), $criteria, 'r', 1, $cursor),
            fn (): ImportedTimeEntryVoidResult => $bulk->voidImported($this->user, $criteria, 'r', 1, $cursor . 'x'),
            fn (): ImportedTimeEntryVoidResult => $bulk->voidImported($this->user, $criteria, 'r', 1, 'abc'),
            fn (): ImportedTimeEntryVoidResult => $bulk->voidImported($this->user, $criteria, 'r', 1, str_repeat('a', 600)),
            fn (): ImportedTimeEntryVoidResult => $bulk->voidImported($this->user, $criteria, '   ', 1),
            fn (): ImportedTimeEntryVoidResult => $bulk->voidImported($this->user, $criteria, str_repeat('a', 256), 1),
        ] as $i => $call) {
            try {
                $call();
                self::fail('expected a refusal #' . $i);
            } catch (InvalidArgumentException) {
            }
        }
        self::assertSame(1, $bulk->voidImported($this->user, $criteria, 'r', 1, $cursor)->changed, 'the right cursor resumes');
        self::assertTrue($bulk->voidImported($this->user, new ImportedTimeEntryCriteria('jira:none'), 'r')->isDone(), 'a criteria without entries is done at once');
    }

    public function testTheCriteriaIsValidated(): void
    {
        foreach ([['ClickUp'], [self::SOURCE, 'task 1'], [self::SOURCE, null, ''], [self::SOURCE, null, ' 7'], [self::SOURCE, null, null, 'a b'], [self::SOURCE, null, '7', 'p']] as $i => $args) {
            try {
                new ImportedTimeEntryCriteria(...$args);
                self::fail('expected a refusal #' . $i);
            } catch (InvalidImportedTimeEntryException) {
            }
        }
        self::assertSame('source', (new ImportedTimeEntryCriteria(self::SOURCE))->kind());
        self::assertSame('owner', (new ImportedTimeEntryCriteria(self::SOURCE, 'task-1', '7'))->kind());
        self::assertTrue((new ImportedTimeEntryCriteria(self::SOURCE, personRef: 'p'))->matches(self::SOURCE, 't', null, 'p'));
        self::assertFalse((new ImportedTimeEntryCriteria(self::SOURCE, personRef: 'p'))->matches(self::SOURCE, 't', '7', 'p'));
    }

    public function testAnEntryAnonymisedWhileTheVoidWaitsIsRefused(): void
    {
        $entry      = $this->import('e-1');
        $connection = $this->entityManager()->getConnection();
        $clock      = new HookClock(new NativeClock());
        $clock->arm([1 => static fn (): int => (int) $connection->executeStatement('UPDATE time_track_entries SET anonymised_at = ? WHERE id = ?', ['2026-11-01 10:00:00', $entry->getId()])]);
        $voids = ServiceCopy::with($this->voids(), ['clock' => $clock]);

        $this->assertRefused(TimeEntryVoidRefusedException::ANONYMISED, fn () => $voids->void($this->user, $entry, EntryChangeChannel::Web, 'x'));
    }

    public function testTheImportedGrantIsNeverAskedForALiveEntry(): void
    {
        $start = new DateTimeImmutable('2026-01-02 09:00:00');
        $live  = new TimeEntry($this->user, 'task-1', 'Task', null, $start, $start->modify('+1 hour'), 3600, TimeEntrySource::Web);
        $guard = self::getContainer()->get(TeamAccessGuard::class);
        self::assertInstanceOf(TeamAccessGuard::class, $guard);
        self::assertFalse($guard->canVoidImportedEntry($this->user, $live));
        self::assertSame([], $this->events, 'no void_imported check was dispatched');
    }

    public function testTheBulkFormRefusesWithoutAStoreOrASecretAndSkipsLockedPeriods(): void
    {
        $this->import('e-1');
        $this->writer()->upsertForPerson(new ImportedTimeEntryPerson('person-8'), $this->data('p-1'));
        $this->entityManager()->getConnection()->executeStatement("UPDATE time_track_entries SET person_ref = 'user:42' WHERE external_id = 'p-1'");
        $this->clearEntityManagers();
        $criteria = new ImportedTimeEntryCriteria(self::SOURCE);

        foreach ([['entries' => new InMemoryTimeEntryRepository()], ['secret' => '']] as $replace) {
            try {
                ServiceCopy::with($this->bulk(), $replace)->voidImported($this->user, $criteria, 'x');
                self::fail('expected a LogicException');
            } catch (LogicException) {
            }
        }

        $this->dispatcher()->addListener(TimeTrackEvents::TIME_ENTRIES_IMPORTED_VOIDED, static function (): never {
            throw new RuntimeException('audit store down');
        });
        $locked = ServiceCopy::with($this->bulk(), ['periodLockGuard' => new PeriodLockGuard(new InMemoryTimesheetRepository())]);
        $result = $locked->voidImported($this->user, $criteria, 'x');
        self::assertSame([1, 1], [$result->changed, $result->skipped], 'the former user\'s entry fails closed: skipped; a failing listener is logged');
        $this->clearEntityManagers();
        self::assertTrue($this->reload('e-1')->isVoided());
        self::assertFalse($this->reload('p-1')->isVoided());
    }

    public function testACursorSignedOverAnInvalidPayloadIsRefused(): void
    {
        $bulk     = $this->bulk();
        $criteria = new ImportedTimeEntryCriteria(self::SOURCE);
        $actorId  = (string) $this->user->getId();
        $mac      = Closure::bind(fn (string $payload): string => $this->mac($payload, $criteria, true, $actorId), $bulk, ImportedTimeEntryVoidService::class);
        foreach (['{"a":5}', '{"a":""}', '[]', 'x'] as $json) {
            $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
            try {
                $bulk->voidImported($this->user, $criteria, 'r', 1, $payload . '.' . rtrim(strtr(base64_encode($mac($payload)), '+/', '-_'), '='));
                self::fail('expected a refusal of ' . $json);
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testARemovalWithTheOptionOffDeletesAVoidedRowItRead(): void
    {
        $this->import('e-1');
        $this->voids()->void($this->user, $this->reload('e-1'), EntryChangeChannel::Web, 'x');
        $removal = $this->store()->removeImportedWhere(ImportedTimeEntryScope::source(self::SOURCE), static fn (array $row): bool => false);
        self::assertSame([1, 0], [$removal->count, $removal->kept]);
    }

    /**
     * Audit ZHK-L3: the bulk form is denied by default — one access check per call (the actor, the criteria, the
     * direction), before anything is read; without a grant (no listener, a listener that denies, no dispatcher) it is
     * refused `forbidden` with nothing written.
     */
    public function testTheBulkFormIsDeniedByDefault(): void
    {
        $this->import('e-1');
        $criteria = new ImportedTimeEntryCriteria(self::SOURCE);

        foreach ([null, false] as $answer) {
            $this->bulkGrant = $answer;
            $this->assertRefused(TimeEntryVoidRefusedException::FORBIDDEN, fn (): ImportedTimeEntryVoidResult => $this->bulk()->voidImported($this->user, $criteria, 'x'));
        }
        $this->bulkGrant = true;
        $this->assertRefused(TimeEntryVoidRefusedException::FORBIDDEN, fn () => ServiceCopy::with($this->bulk(), ['eventDispatcher' => null])->voidImported($this->user, $criteria, 'x'));
        $this->clearEntityManagers();
        self::assertFalse($this->reload('e-1')->isVoided());

        self::assertSame(1, $this->bulk()->voidImported($this->user, $criteria, 'x')->changed);
        self::assertSame(1, $this->bulk()->unvoidImported($this->user, $criteria, 'y')->changed);
        self::assertSame([ImportedTimeEntriesVoidAccessCheckEvent::DIRECTION_VOID, ImportedTimeEntriesVoidAccessCheckEvent::DIRECTION_VOID, ImportedTimeEntriesVoidAccessCheckEvent::DIRECTION_VOID, ImportedTimeEntriesVoidAccessCheckEvent::DIRECTION_UNVOID], array_map(static fn (ImportedTimeEntriesVoidAccessCheckEvent $e): string => $e->direction, $this->bulkChecks), 'one check per call');
        $check = $this->bulkChecks[0];
        self::assertSame($criteria, $check->criteria);
        self::assertSame((string) $this->user->getId(), $check->actorId);
        self::assertSame((string) $this->user->getId(), $check->actorRef->id);
        self::assertFalse($check->isGranted(), 'no listener answered the first call');
    }

    /**
     * Audit ZHK-L3: a criteria narrowed to one tenant scope voids only that scope's entries (never an entry without a
     * scope), and its cursors are bound to the scope.
     */
    public function testTheBulkFormNarrowsToOneTenantScope(): void
    {
        for ($i = 1; $i <= 4; ++$i) {
            $this->import('e-' . $i);
        }
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement("UPDATE time_track_entries SET scope_key = 'org-a' WHERE external_id IN ('e-1', 'e-2')");
        $connection->executeStatement("UPDATE time_track_entries SET scope_key = 'org-b' WHERE external_id = 'e-3'");
        $this->clearEntityManagers();
        $scoped = new ImportedTimeEntryCriteria(self::SOURCE, scopeKey: 'org-a');

        $first = $this->bulk()->voidImported($this->user, $scoped, 'Wrong tenant', 1);
        self::assertNotNull($first->nextCursor);
        try {
            $this->bulk()->voidImported($this->user, new ImportedTimeEntryCriteria(self::SOURCE), 'Wrong tenant', 1, $first->nextCursor);
            self::fail('a scoped cursor never resumes an unscoped criteria');
        } catch (InvalidArgumentException) {
        }
        $second = $this->bulk()->voidImported($this->user, $scoped, 'Wrong tenant', 1, $first->nextCursor);
        self::assertSame(2, $first->changed + $second->changed);
        $this->clearEntityManagers();
        self::assertSame([true, true, false, false], array_map(fn (int $i): bool => $this->reload('e-' . $i)->isVoided(), [1, 2, 3, 4]));

        self::assertFalse($scoped->matches(self::SOURCE, 't', '7', null), 'an entry without a scope never matches');
        self::assertFalse($scoped->matches(self::SOURCE, 't', '7', null, 'org-b'));
        self::assertTrue($scoped->matches(self::SOURCE, 't', '7', null, 'org-a'));
        self::assertNotSame((new ImportedTimeEntryCriteria(self::SOURCE))->fingerprint(), $scoped->fingerprint());
        $this->expectException(InvalidImportedTimeEntryException::class);
        new ImportedTimeEntryCriteria(self::SOURCE, scopeKey: ' org-a');
    }

    /**
     * @param callable(): mixed $call
     */
    private function assertRefused(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('expected ' . $code);
        } catch (TimeEntryVoidRefusedException $refused) {
            self::assertSame($code, $refused->errorCode);
        }
    }

    private function import(string $id, string $task = 'task-1'): TimeEntry
    {
        $this->writer()->upsert($this->user, $this->data($id, $task));

        return $this->reload($id);
    }

    private function reload(string $id, string $source = self::SOURCE): TimeEntry
    {
        return $this->store()->findByExternal($source, $id) ?? self::fail('no entry ' . $id);
    }

    private function data(string $id, string $task = 'task-1', int $seconds = 3600, string $source = self::SOURCE): ImportedTimeEntryData
    {
        $start = new DateTimeImmutable('2026-01-01 10:00:00');
        $start = $start->modify('+' . (crc32($id) % 1000) . ' minutes');

        return new ImportedTimeEntryData($source, $id, $task, 'Task', 'board-1', $start, $start->modify('+1 hour'), $seconds, true, 'Imported');
    }

    private function store(): DoctrineOrmTimeEntryRepository
    {
        $store = self::getContainer()->get(TimeEntryRepositoryInterface::class);
        self::assertInstanceOf(DoctrineOrmTimeEntryRepository::class, $store);

        return $store;
    }

    private function writer(): ImportedTimeEntryWriter
    {
        return new ImportedTimeEntryWriter($this->store(), $this->dispatcher(), keepVoided: true);
    }

    private function voids(): TimeEntryVoidService
    {
        $voids = self::getContainer()->get(TimeEntryVoidService::class);
        self::assertInstanceOf(TimeEntryVoidService::class, $voids);

        return $voids;
    }

    private function bulk(): ImportedTimeEntryVoidService
    {
        $bulk = self::getContainer()->get(ImportedTimeEntryVoidService::class);
        self::assertInstanceOf(ImportedTimeEntryVoidService::class, $bulk);

        return $bulk;
    }

    private function revisions(): TimeEntryRevisionRepositoryInterface
    {
        $revisions = self::getContainer()->get(TimeEntryRevisionRepositoryInterface::class);
        self::assertInstanceOf(TimeEntryRevisionRepositoryInterface::class, $revisions);

        return $revisions;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }
}
