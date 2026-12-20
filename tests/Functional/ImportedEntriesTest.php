<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use LogicException;
use Nowo\TimeTrackBundle\Bridge\NullTeamContextProvider;
use Nowo\TimeTrackBundle\Bridge\StubTaskProvider;
use Nowo\TimeTrackBundle\Dto\BackdateLimits;
use Nowo\TimeTrackBundle\Dto\ClampedTime;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\IdleResolution;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Event\TimeEntriesRemovedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryImportedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryListQueryEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Import\ImportedEntryOwnerMismatchException;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryDeleter;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryOutcome;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryScope;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter;
use Nowo\TimeTrackBundle\Import\InvalidImportedTimeEntryException;
use Nowo\TimeTrackBundle\Port\Internal\ImportedTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimeEntryRepository;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Service\TimerService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryActiveTimerRepository;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryTimeEntryRepository;
use Nowo\TimeTrackBundle\Tests\Support\RacingImportedTimeEntryRepository;
use Nowo\TimeTrackBundle\Tests\Support\RacingImportedTimeEntryStore;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function array_filter;
use function array_map;
use function array_values;
use function iterator_to_array;
use function ksort;
use function str_repeat;

/**
 * Since 1.11: imported time entries — writer, repository, read-only and delete rules, exclusions and masking against
 * SQLite.
 */
final class ImportedEntriesTest extends FunctionalTestCase
{
    private const SOURCE = 'clickup:dir-1';

    private EventDispatcher $dispatcher;

    /** @var list<object> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dispatcher = new EventDispatcher();
        $this->events     = [];
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_IMPORTED, function (TimeEntryImportedEvent $event): void {
            $this->events[] = $event;
        });
        $this->dispatcher->addListener(TimeTrackEvents::TIME_ENTRIES_REMOVED, function (TimeEntriesRemovedEvent $event): void {
            $this->events[] = $event;
        });
    }

    public function testTheSchemaHasTheExternalIdentityAndTheEndedAtIndex(): void
    {
        $metadata = $this->entityManager()->getClassMetadata(TimeEntry::class);
        self::assertSame(['ended_at', 'id'], $metadata->table['indexes']['time_track_entries_ended_idx']['columns'] ?? null);
        self::assertSame(['source'], $metadata->table['indexes']['idx_time_track_entries_source']['columns'] ?? null);
        self::assertSame(['external_source', 'external_id'], $metadata->table['uniqueConstraints']['uniq_time_track_entries_external']['columns'] ?? null);
        self::assertSame('text', $metadata->getFieldMapping('description')->type);
        self::assertNull($metadata->getFieldMapping('description')->length);
    }

    public function testUpsertCreatesUpdatesAndLeavesUnchangedEntriesAlone(): void
    {
        $writer = $this->writer();
        $long   = str_repeat('Long description. ', 10_000);

        $created = $writer->upsert($this->user, $this->data('e-1', description: $long));
        self::assertSame(ImportedTimeEntryOutcome::Created, $created->outcome);
        $this->clearEntityManagers();

        $stored = $this->repository()->findByExternal(self::SOURCE, 'e-1');
        self::assertInstanceOf(TimeEntry::class, $stored);
        self::assertSame(TimeEntrySource::Import, $stored->getSource());
        self::assertSame(trim($long), $stored->getDescription(), 'the description is kept in full');

        self::assertSame(ImportedTimeEntryOutcome::Unchanged, $writer->upsert($this->user, $this->data('e-1', description: $long))->outcome);
        $updated = $writer->upsert($this->user, $this->data('e-1', seconds: 1800, description: $long));
        self::assertSame(ImportedTimeEntryOutcome::Updated, $updated->outcome);
        self::assertSame(1800, $updated->entry->getDurationSeconds());

        self::assertCount(2, $this->events);
        self::assertInstanceOf(TimeEntryImportedEvent::class, $this->events[1]);
        self::assertSame(3600, $this->events[1]->getPreviousDurationSeconds());
        self::assertNull($this->events[1]->getPreviousTaskId());
    }

    public function testUpsertManyValidatesEverythingFirstAndFlushesOnce(): void
    {
        $writer = $this->writer();
        $result = $writer->upsertMany([[$this->user, $this->data('e-1')], [$this->user, $this->data('e-2', task: 'task-2')]]);
        self::assertSame([2, 0, 0], [$result->created, $result->updated, $result->unchanged]);

        try {
            $writer->upsertMany([[$this->user, $this->data('e-3')], [$this->user, $this->data('bad id!')]]);
            self::fail('expected a refusal');
        } catch (InvalidImportedTimeEntryException $exception) {
            self::assertSame('externalId', $exception->field);
        }
        self::assertNull($this->repository()->findByExternal(self::SOURCE, 'e-3'), 'nothing of a refused batch is written');

        $rows = array_map(fn (int $i): array => [$this->user, $this->data('x-' . $i)], range(1, ImportedTimeEntryWriter::MAX_BATCH + 1));
        $this->expectException(InvalidImportedTimeEntryException::class);
        $writer->upsertMany($rows);
    }

    public function testTheOwnerOfAnImportedEntryNeverChanges(): void
    {
        $writer = $this->writer();
        $writer->upsert($this->user, $this->data('e-1'));
        $other = $this->createUser('other@example.com');

        try {
            $writer->upsert($other, $this->data('e-1', seconds: 60));
            self::fail('expected the owner mismatch');
        } catch (ImportedEntryOwnerMismatchException) {
        }
        self::assertSame(3600, $this->repository()->findByExternal(self::SOURCE, 'e-1')?->getDurationSeconds());

        // Re-association is remove + upsert.
        self::assertSame(1, $writer->removeForUser(self::SOURCE, $this->user));
        self::assertSame(ImportedTimeEntryOutcome::Created, $writer->upsert($other, $this->data('e-1'))->outcome);
    }

    /**
     * @return iterable<string, array{0: ImportedTimeEntryData, 1: string, 2: string}>
     */
    public static function invalidData(): iterable
    {
        $start = new DateTimeImmutable('2026-01-01 10:00:00');
        $end   = new DateTimeImmutable('2026-01-01 11:00:00');
        yield 'source' => [new ImportedTimeEntryData('ClickUp', 'e', 'task-1', 'T', null, $start, $end, 60), 'externalSource', 'pattern'];
        yield 'task' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task 1', 'T', null, $start, $end, 60), 'taskId', 'pattern'];
        yield 'board' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', 'b/1', $start, $end, 60), 'boardId', 'pattern'];
        yield 'end before start' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', null, $end, $start, 60), 'endedAt', 'before_start'];
        yield 'zero' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', null, $start, $end, 0), 'durationSeconds', 'not_positive'];
        yield 'longer than the span' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', null, $start, $end, 3661), 'durationSeconds', 'longer_than_span'];
        yield 'over 31 days' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', null, $start, $start->modify('+32 days'), 3600), 'durationSeconds', 'max_entry_seconds'];
        yield 'title not UTF-8' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', "T\xC3", null, $start, $end, 60), 'taskTitle', 'encoding'];
        yield 'before 1970' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', null, new DateTimeImmutable('1969-12-31 23:00:00'), new DateTimeImmutable('1970-01-01 00:00:00'), 60), 'startedAt', 'too_old'];
        yield 'year 1' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', null, new DateTimeImmutable('0001-01-01 10:00:00'), new DateTimeImmutable('0001-01-01 11:00:00'), 60), 'startedAt', 'too_old'];
        yield 'ends in the future' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', null, new DateTimeImmutable('+2 days'), new DateTimeImmutable('+2 days +1 hour'), 60), 'endedAt', 'future'];
        yield 'year 9999' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', null, new DateTimeImmutable('9999-12-31 10:00:00'), new DateTimeImmutable('9999-12-31 11:00:00'), 60), 'endedAt', 'future'];
        yield 'description not UTF-8' => [new ImportedTimeEntryData(self::SOURCE, 'e', 'task-1', 'T', null, $start, $end, 60, null, "ok\xFF"), 'description', 'encoding'];
    }

    #[DataProvider('invalidData')]
    public function testInvalidDataIsRefused(ImportedTimeEntryData $data, string $field, string $rule): void
    {
        try {
            $this->writer()->validate($data);
            self::fail('expected a refusal');
        } catch (InvalidImportedTimeEntryException $exception) {
            self::assertSame([$field, $rule], [$exception->field, $exception->rule]);
        }
    }

    public function testTheFutureLimitIsOneDayAfterTheClock(): void
    {
        $clock  = new MockClock('2026-06-01 12:00:00');
        $writer = new ImportedTimeEntryWriter($this->repository(), $this->dispatcher, clock: $clock);
        $end    = $clock->now()->modify('+1 day');

        self::assertSame($end, $writer->validate($this->data('e', start: $end->modify('-1 hour'), end: $end))->endedAt);
        $this->expectExceptionObject(new InvalidImportedTimeEntryException('endedAt', 'future'));
        $writer->validate($this->data('e', start: $end->modify('-1 hour'), end: $end->modify('+1 second')));
    }

    public function testExactlyThirtyOneDaysIsAccepted(): void
    {
        $start = new DateTimeImmutable('2026-01-01 00:00:00');
        $data  = $this->writer()->validate($this->data('e', seconds: ImportedTimeEntryWriter::DEFAULT_MAX_ENTRY_SECONDS, start: $start, end: $start->modify('+31 days')));
        self::assertSame(2_678_400, $data->durationSeconds);
    }

    public function testTheTitleIsCleanedToOneLine(): void
    {
        self::assertSame('Fix login page', $this->writer()->validate($this->data('e', title: "\u{202E}Fix\r\nlogin\u{0007}page "))->taskTitle);
        // U+2028 / U+2029 are line breaks too; a run of breaks and the blanks around it is one space (FJ-I5).
        self::assertSame('Fix login page now', $this->writer()->validate($this->data('e', title: "\u{2029}Fix\u{2028}login \n\n\u{2029} page\u{2028}\u{2029}now\u{2028}"))->taskTitle);
    }

    public function testTwoRowsForOneIdentityInABatchAreRefused(): void
    {
        try {
            $this->writer()->upsertMany([[$this->user, $this->data('e-1')], [$this->user, $this->data('e-1', seconds: 60)]]);
            self::fail('expected a refusal');
        } catch (InvalidImportedTimeEntryException $exception) {
            self::assertSame(['rows', 'duplicate'], [$exception->field, $exception->rule]);
        }
        self::assertNull($this->repository()->findByExternal(self::SOURCE, 'e-1'));
        self::assertSame(2, $this->writer()->upsertMany([[$this->user, $this->data('e-1')], [$this->user, $this->data('e-1', source: 'clickup:dir-2')]])->created, 'the same id in another source is another identity');
    }

    public function testAConcurrentInsertIsReadAgainAndBecomesAnUpdate(): void
    {
        $this->writer()->upsert($this->user, $this->data('e-1'));
        $this->events = [];

        $racing = new RacingImportedTimeEntryRepository($this->repository());
        $racing->staleReads(1);
        $result = (new ImportedTimeEntryWriter($racing, $this->dispatcher))->upsert($this->user, $this->data('e-1', seconds: 1800));

        self::assertSame(ImportedTimeEntryOutcome::Updated, $result->outcome);
        self::assertSame(2, $racing->saveAllCalls, 'the unique violation is retried once');
        $this->clearEntityManagers();
        self::assertSame(1800, $this->repository()->findByExternal(self::SOURCE, 'e-1')?->getDurationSeconds());
        self::assertSame(1, $this->repository()->countByUsersAndPeriod([(string) $this->user->getId()], new DateTimeImmutable('2025-12-31'), new DateTimeImmutable('2026-01-02')));
        self::assertCount(1, $this->events);

        // A concurrent insert for another owner is still refused after the re-read.
        $other  = $this->createUser('other@example.com');
        $racing = new RacingImportedTimeEntryRepository($this->repository());
        $racing->staleReads(1);
        $this->expectException(ImportedEntryOwnerMismatchException::class);
        (new ImportedTimeEntryWriter($racing, $this->dispatcher))->upsert($other, $this->data('e-1', seconds: 60));
    }

    public function testAConcurrentInsertIsRetriedThroughAFrameworkFreeStoreToo(): void
    {
        // 1.23.0 (REQ-ARCH-001 rule 3): a store implementing only ImportedTimeEntryStoreInterface is retried the same way.
        $this->writer()->upsert($this->user, $this->data('e-1'));
        $this->events = [];

        $racing = new RacingImportedTimeEntryStore($this->repository());
        $racing->staleReads(1);
        $result = (new ImportedTimeEntryWriter($racing, $this->dispatcher))->upsert($this->user, $this->data('e-1', seconds: 1800));

        self::assertSame(ImportedTimeEntryOutcome::Updated, $result->outcome);
        self::assertSame(2, $racing->saveAllCalls, 'the unique violation is retried once');
        $this->clearEntityManagers();
        self::assertSame(1800, $this->repository()->findByExternal(self::SOURCE, 'e-1')?->getDurationSeconds());
        self::assertCount(1, $this->events);
    }

    public function testAConcurrentInsertInABatchWithNewRowsCreatesThemWithTheOwnerReattached(): void
    {
        $this->writer()->upsert($this->user, $this->data('e-1'));
        $this->events = [];

        $racing = new RacingImportedTimeEntryRepository($this->repository());
        $racing->staleReads(1);
        $result = (new ImportedTimeEntryWriter($racing, $this->dispatcher))->upsertMany([
            [$this->user, $this->data('e-1', seconds: 1800)],
            [$this->user, $this->data('e-2', task: 'task-2')],
            [$this->user, $this->data('e-3', task: 'task-3')],
        ]);

        self::assertSame([1, 2, 0], [$result->updated, $result->created, $result->unchanged]);
        self::assertSame(2, $racing->saveAllCalls, 'the unique violation is retried once');
        self::assertCount(3, $this->events);
        // Since 1.27.0 (Beacon spec 239): the race never resets the manager, so the caller's entities stay managed and a
        // later change of the application is written (1.26 reset the application's manager: this user was detached).
        self::assertTrue($this->entityManager()->contains($this->user), 'the application\'s user stays managed');
        $this->clearEntityManagers();
        self::assertSame(1800, $this->repository()->findByExternal(self::SOURCE, 'e-1')?->getDurationSeconds());
        foreach (['e-2', 'e-3'] as $id) {
            $owner = $this->repository()->findByExternal(self::SOURCE, $id)?->getUser();
            self::assertInstanceOf(AppUser::class, $owner);
            self::assertSame($this->user->getId(), $owner->getId());
        }
    }

    /**
     * Since 1.27.0 (Beacon spec 239): the raced batch leaves the entity manager open (the new rows are written through
     * DBAL in savepoints), so the writer reads it again even without a registry; up to 1.26 the failed flush closed the
     * manager and only a registry reset (of the application's manager, by default) let the writer retry.
     */
    public function testWithoutARegistryTheRaceIsRetriedWithTheManagerOpen(): void
    {
        $this->writer()->upsert($this->user, $this->data('e-1'));

        $racing = new RacingImportedTimeEntryRepository(new DoctrineOrmTimeEntryRepository($this->bundleEntityManager()));
        $racing->staleReads(1);
        $result = (new ImportedTimeEntryWriter($racing))->upsertMany([[$this->user, $this->data('e-1', seconds: 1800)], [$this->user, $this->data('e-2')]]);

        self::assertSame([1, 1], [$result->updated, $result->created]);
        self::assertSame(2, $racing->saveAllCalls, 'the unique violation is retried once');
        self::assertTrue($this->entityManager()->isOpen());
        self::assertTrue($this->entityManager()->contains($this->user), 'the application\'s entities stay managed');
        $this->clearEntityManagers();
        self::assertSame(1800, $this->repository()->findByExternal(self::SOURCE, 'e-1')?->getDurationSeconds());
        self::assertNotNull($this->repository()->findByExternal(self::SOURCE, 'e-2'));
    }

    public function testInsideAHostTransactionTheRaceFailsClosed(): void
    {
        $this->writer()->upsert($this->user, $this->data('e-1'));

        $connection = $this->entityManager()->getConnection();
        $connection->beginTransaction();
        $racing = new RacingImportedTimeEntryRepository($this->repository());
        $racing->staleReads(1);
        try {
            (new ImportedTimeEntryWriter($racing))->upsertMany([[$this->user, $this->data('e-1', seconds: 1800)], [$this->user, $this->data('e-2')]]);
            self::fail('expected the unique violation');
        } catch (UniqueConstraintViolationException) {
            self::assertTrue($connection->isTransactionActive(), 'the host transaction is left to the host');
        } finally {
            $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the host's own transaction)
        }
        self::assertSame(1, $racing->saveAllCalls);
        self::assertTrue($this->repository()->canRetryAfterFailedSave());
        self::assertSame(3600, $this->repository()->findByExternal(self::SOURCE, 'e-1')?->getDurationSeconds());
        self::assertNull($this->repository()->findByExternal(self::SOURCE, 'e-2'));
    }

    /**
     * Since 2.12.2 (audit ZNJ-v-I4): outside a host transaction a transient failure (MariaDB 11.6.2+ error 1020, a
     * deadlock) replays the whole batch, up to three attempts in all; the events go out once, for the attempt that
     * committed.
     */
    public function testATransientFailureReplaysTheBatchOutsideAHostTransaction(): void
    {
        $racing                 = new RacingImportedTimeEntryRepository($this->repository());
        $racing->transientSaves = 1;
        $result                 = (new ImportedTimeEntryWriter($racing, $this->dispatcher))->upsertMany([[$this->user, $this->data('e-1')], [$this->user, $this->data('e-2', task: 'task-2')]]);

        self::assertSame(2, $result->created);
        self::assertSame(2, $racing->saveAllCalls, 'replayed once');
        self::assertCount(2, $this->events, 'one event per row, from the attempt that committed');
        $this->clearEntityManagers();
        foreach (['e-1', 'e-2'] as $id) {
            $owner = $this->repository()->findByExternal(self::SOURCE, $id)?->getUser();
            self::assertInstanceOf(AppUser::class, $owner, 'written with the owner re-attached');
            self::assertSame($this->user->getId(), $owner->getId());
        }

        // Fails on every attempt: the last failure reaches the caller after three attempts, nothing written.
        $racing                 = new RacingImportedTimeEntryRepository($this->repository());
        $racing->transientSaves = 5;
        $this->assertTransientImport(fn (): mixed => (new ImportedTimeEntryWriter($racing))->upsert($this->user, $this->data('e-3')));
        self::assertSame(ImportedTimeEntryWriter::TRANSIENT_ATTEMPTS, $racing->saveAllCalls);
        self::assertNull($this->repository()->findByExternal(self::SOURCE, 'e-3'));

        // A store left unusable by the failure is not replayed.
        $racing                       = new RacingImportedTimeEntryRepository($this->repository());
        $racing->transientSaves       = 1;
        $racing->unusableAfterFailure = true;
        $this->assertTransientImport(fn (): mixed => (new ImportedTimeEntryWriter($racing))->upsert($this->user, $this->data('e-3')));
        self::assertSame(1, $racing->saveAllCalls);
        self::assertNull($this->repository()->findByExternal(self::SOURCE, 'e-3'));
    }

    /**
     * Audit ZNO-L1: the events go out once, after the batch committed. A listener's transient failure reaches the caller
     * as it is: the committed batch is never replayed (which would have answered every row Unchanged).
     */
    public function testAListenersTransientFailureIsNeverReplayed(): void
    {
        $this->writer()->upsert($this->user, $this->data('e-1'));
        $dispatcher = new EventDispatcher();
        $outcomes   = [];
        $dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_IMPORTED, static function (TimeEntryImportedEvent $event) use (&$outcomes): void {
            $outcomes[] = $event->getOutcome();
        }, 10);
        $dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_IMPORTED, static function (TimeEntryImportedEvent $event): void {
            if ($event->getOutcome() === ImportedTimeEntryOutcome::Created) {
                throw new TransientStorageFailure(1); // e.g. the listener's own write lost a deadlock
            }
        });
        $racing = new RacingImportedTimeEntryRepository($this->repository());

        $this->assertTransientImport(fn (): mixed => (new ImportedTimeEntryWriter($racing, $dispatcher))->upsertMany([[$this->user, $this->data('e-1', seconds: 1800)], [$this->user, $this->data('e-2', task: 'task-2')]]));

        self::assertSame(1, $racing->saveAllCalls, 'the committed batch is not replayed');
        self::assertSame([ImportedTimeEntryOutcome::Updated, ImportedTimeEntryOutcome::Created], $outcomes, 'the outcomes of the attempt that committed, once');
        $this->clearEntityManagers();
        self::assertSame(1800, $this->repository()->findByExternal(self::SOURCE, 'e-1')?->getDurationSeconds());
        self::assertNotNull($this->repository()->findByExternal(self::SOURCE, 'e-2'), 'created, and committed');
    }

    public function testInsideAHostTransactionATransientFailureIsRethrownAtOnce(): void
    {
        $connection             = $this->entityManager()->getConnection();
        $racing                 = new RacingImportedTimeEntryRepository($this->repository());
        $racing->transientSaves = 1;
        $connection->beginTransaction();
        try {
            $this->assertTransientImport(fn (): mixed => (new ImportedTimeEntryWriter($racing))->upsert($this->user, $this->data('e-1')));
            self::assertTrue($connection->isTransactionActive(), 'the host transaction is left to the host');
        } finally {
            $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the host's own transaction)
        }
        self::assertSame(1, $racing->saveAllCalls, 'not replayed');
        self::assertNull($this->repository()->findByExternal(self::SOURCE, 'e-1'));
    }

    public function testAttachUserReturnsAManagedUser(): void
    {
        $repository = $this->repository();
        // 2.0: the store holds TimeTrack's private manager: your user becomes that manager's reference to the same row.
        $reference = $repository->attachUser($this->user);
        self::assertNotSame($this->user, $reference);
        self::assertTrue($this->bundleEntityManager()->contains($reference));
        self::assertSame($reference, $repository->attachUser($reference), 'already managed');

        $memory = new InMemoryUser('memory', null);
        self::assertSame($memory, $repository->attachUser($memory), 'not an entity of the store');

        $unsaved = new AppUser('unsaved@example.com', 'secret', ['ROLE_USER']);
        self::assertSame($unsaved, $repository->attachUser($unsaved), 'no identifier yet');

        $this->clearEntityManagers();
        $attached = $repository->attachUser($this->user);
        self::assertNotSame($this->user, $attached);
        self::assertInstanceOf(AppUser::class, $attached);
        self::assertSame($this->user->getId(), $attached->getId());
        self::assertTrue($this->bundleEntityManager()->contains($attached));
    }

    public function testTimersIdleAndSwitchNeverTouchImportedEntries(): void
    {
        $clock  = new MockClock('2026-11-02 10:00:00');
        $memory = new InMemoryTimeEntryRepository();
        $import = TimeEntry::imported($this->user, $this->data('e-1', seconds: 7200, start: new DateTimeImmutable('2026-11-02 09:00:00'), end: new DateTimeImmutable('2026-11-02 11:00:00')));
        $memory->save($import);
        $dispatcher = new EventDispatcher();
        $fired      = [];
        foreach ([TimeTrackEvents::TIME_ENTRY_IMPORTED, TimeTrackEvents::TIME_ENTRIES_REMOVED] as $name) {
            $dispatcher->addListener($name, static function (object $event) use (&$fired): void {
                $fired[] = $event;
            });
        }
        $service = new TimerService(new StubTaskProvider(), new InMemoryActiveTimerRepository(), $memory, $dispatcher, $clock);

        $service->start($this->user, 'task-1', ClientType::Desktop);
        $clock->sleep(1800);
        $service->switchTo($this->user, 'task-2', ClientType::Desktop);
        $clock->sleep(1800);
        $service->resolveIdle($this->user, new DateTimeImmutable('2026-11-02 10:40:00'), new DateTimeImmutable('2026-11-02 10:50:00'), IdleResolution::Discard);
        $service->stop($this->user);

        $entries = $memory->findByUserAndPeriod((string) $this->user->getId(), new DateTimeImmutable('2026-11-02 00:00:00'), new DateTimeImmutable('2026-11-03 00:00:00'));
        $stored  = array_values(array_filter($entries, static fn (TimeEntry $e): bool => $e->isReadOnly()));
        self::assertSame([$import], $stored);
        self::assertSame(7200, $import->getDurationSeconds());
        self::assertSame('2026-11-02 11:00:00', $import->getEndedAt()->format('Y-m-d H:i:s'));
        self::assertCount(2, array_filter($entries, static fn (TimeEntry $e): bool => $e->getSource()->isLive()), 'start → switch → stop wrote two live entries');
        self::assertSame([], $fired);
    }

    public function testValidateFallsBackToTheTaskIdForAnEmptyTitleAndCutsLongTitles(): void
    {
        $writer = $this->writer();
        self::assertSame('task-1', $writer->validate($this->data('e', title: '   '))->taskTitle);
        self::assertSame(255, mb_strlen($writer->validate($this->data('e', title: str_repeat('é', 300)))->taskTitle));
        self::assertNull($writer->validate($this->data('e', description: " \n "))->description);
    }

    public function testRemovalsByEveryScopeReportSecondsPerTask(): void
    {
        $writer = $this->writer();
        $other  = $this->createUser('other@example.com');
        $writer->upsertMany([
            [$this->user, $this->data('e-1')],
            [$this->user, $this->data('e-2', task: 'task-2')],
            [$other, $this->data('e-3', task: 'task-2')],
            [$other, $this->data('e-4', board: 'board-2')],
            [$other, $this->data('e-5', source: 'clickup:dir-2')],
        ]);
        $this->events = [];

        self::assertSame(1, $writer->remove(self::SOURCE, 'e-1', 'actor-1'));
        self::assertSame(0, $writer->remove(self::SOURCE, 'missing'));
        self::assertSame(0, $writer->removeForTasks(self::SOURCE, []));
        self::assertSame(2, $writer->removeForTasks(self::SOURCE, ['task-2']));
        self::assertSame(1, $writer->removeForBoard(self::SOURCE, 'board-2'));
        self::assertSame(0, $writer->removeForSource(self::SOURCE));
        self::assertSame(1, $writer->removeForSource('clickup:dir-2'));

        self::assertCount(4, $this->events);
        $tasks = $this->events[1];
        self::assertInstanceOf(TimeEntriesRemovedEvent::class, $tasks);
        self::assertSame(ImportedTimeEntryScope::TASKS, $tasks->getScope());
        self::assertSame(['task-2' => 7200], $tasks->getSecondsByTask());
        self::assertCount(2, $tasks->getUserIds());
        self::assertSame('actor-1', $this->events[0]->getActorId());

        $this->expectException(InvalidImportedTimeEntryException::class);
        $writer->removeForSource('clickup');
    }

    public function testRemovalWorksInBatchesAndListingBySourceIsKeysetPaged(): void
    {
        $writer = $this->writer();
        $writer->upsertMany(array_map(fn (int $i): array => [$this->user, $this->data('e-' . $i)], range(1, 5)));
        $repository = $this->repository();

        self::assertCount(5, iterator_to_array($repository->findByExternalSource(self::SOURCE, 2), false));
        self::assertSame(5, $repository->removeImported(ImportedTimeEntryScope::source(self::SOURCE), 2)->count);
        self::assertSame(0, $repository->removeImported(ImportedTimeEntryScope::tasks(self::SOURCE, []))->count);
    }

    public function testATaskRemovalOverManyIdsIsChunkedAndDetachesLoadedEntries(): void
    {
        $writer = $this->writer();
        $writer->upsertMany([
            [$this->user, $this->data('e-1', task: 'task-1')],
            [$this->user, $this->data('e-2', task: 'task-1500')],
            [$this->user, $this->data('e-3', task: 'task-2500')],
        ]);
        $repository = $this->repository();
        $loaded     = $repository->findByExternal(self::SOURCE, 'e-2');
        self::assertInstanceOf(TimeEntry::class, $loaded);

        $taskIds = array_map(static fn (int $i): string => 'task-' . $i, range(1, 2 * DoctrineOrmTimeEntryRepository::TASK_IDS_PER_QUERY + 1));
        $removal = $repository->removeImported(ImportedTimeEntryScope::tasks(self::SOURCE, $taskIds));

        self::assertSame(2, $removal->count);
        self::assertSame(['task-1' => 3600, 'task-1500' => 3600], $removal->secondsByTask);
        self::assertFalse($this->entityManager()->contains($loaded));
        self::assertNull($repository->findByExternal(self::SOURCE, 'e-2'));
        self::assertNotNull($repository->findByExternal(self::SOURCE, 'e-3'));
    }

    public function testImportedEntriesNeverClampALiveStartAndAreExcludedFromLiveQueries(): void
    {
        $repository = self::getContainer()->get(TimeEntryRepositoryInterface::class);
        self::assertInstanceOf(DoctrineOrmTimeEntryRepository::class, $repository);
        $live = new TimeEntry($this->user, 'task-1', 'T', null, new DateTimeImmutable('-3 hours'), new DateTimeImmutable('-2 hours'), 3600, TimeEntrySource::Web);
        $repository->save($live);
        $this->writer()->upsert($this->user, $this->data('e-1', start: new DateTimeImmutable('-90 minutes'), end: new DateTimeImmutable('-30 minutes')));
        $userId = (string) $this->user->getId();

        self::assertSame($live->getEndedAt()->getTimestamp(), $repository->findLatestEndedAt($userId)?->getTimestamp());
        self::assertSame([$live->getId()], array_map(static fn (TimeEntry $e): string => $e->getId(), $repository->findLiveByUserAndPeriod($userId, new DateTimeImmutable('-1 day'), new DateTimeImmutable())));
        self::assertSame(1, $repository->countLiveByUsersAndPeriod([$userId], new DateTimeImmutable('-1 day'), new DateTimeImmutable()));
        self::assertSame(0, $repository->countLiveByUsersAndPeriod([], new DateTimeImmutable('-1 day'), new DateTimeImmutable()));
        self::assertSame([], $repository->findLivePageByUsersAndPeriod([], new DateTimeImmutable('-1 day'), new DateTimeImmutable(), 0, 10));
        self::assertCount(1, $repository->findLivePageByUsersAndPeriod([$userId], new DateTimeImmutable('-1 day'), new DateTimeImmutable(), 0, 10));
        self::assertSame(2, $repository->countByUsersAndPeriod([$userId], new DateTimeImmutable('-1 day'), new DateTimeImmutable()));
    }

    public function testListsIncludeImportedEntriesUnlessAListenerExcludesThem(): void
    {
        $repository = $this->repository();
        $repository->save(new TimeEntry($this->user, 'task-1', 'T', null, new DateTimeImmutable('-3 hours'), new DateTimeImmutable('-2 hours'), 3600, TimeEntrySource::Web));
        $this->writer()->upsert($this->user, $this->data('e-1', start: new DateTimeImmutable('-90 minutes'), end: new DateTimeImmutable('-30 minutes')));
        $from = new DateTimeImmutable('-1 day');
        $to   = new DateTimeImmutable();

        $dispatcher = new EventDispatcher();
        $tasks      = new StubTaskProvider();
        $timers     = new InMemoryActiveTimerRepository();
        $service    = new TimerService($tasks, $timers, $repository, $dispatcher);
        self::assertSame(2, $service->listEntriesPage($this->user, $from, $to, 1, 10)->total);

        $dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_LIST_QUERY, static function (TimeEntryListQueryEvent $event): void {
            $event->setIncludeImported(false);
        });
        self::assertSame(1, $service->listEntriesPage($this->user, $from, $to, 1, 10)->total);
        // An id nobody has (numeric: PostgreSQL refuses a non-numeric value for an integer user id).
        self::assertSame(0, $service->listEntriesPage($this->user, $from, $to, 1, 10, '999999')->total);
        self::assertCount(1, $service->listEntries($this->user, $from, $to));

        // A store without the imported-entry interface filters in memory.
        $memory = new InMemoryTimeEntryRepository();
        $memory->save(new TimeEntry($this->user, 'task-1', 'T', null, new DateTimeImmutable('-3 hours'), new DateTimeImmutable('-2 hours'), 3600, TimeEntrySource::Web));
        $memory->save(TimeEntry::imported($this->user, $this->data('e-9', start: new DateTimeImmutable('-90 minutes'), end: new DateTimeImmutable('-30 minutes'))));
        $inMemory = new TimerService($tasks, $timers, $memory, $dispatcher);
        self::assertSame(1, $inMemory->listEntriesPage($this->user, $from, $to, 1, 10)->total);
    }

    public function testHiddenTaskEntryIdsMaskImportedEntriesOfTasksTheOwnerCannotSee(): void
    {
        /** @var TimerService $service */
        $service = self::getContainer()->get(TimerService::class);
        $visible = TimeEntry::imported($this->user, $this->data('e-1'));
        $hidden  = TimeEntry::imported($this->user, $this->data('e-2', task: 'task-9'));
        $again   = TimeEntry::imported($this->user, $this->data('e-3', task: 'task-9'));
        $live    = new TimeEntry($this->user, 'task-9', 'T', null, new DateTimeImmutable('-1 hour'), new DateTimeImmutable(), 3600, TimeEntrySource::Web);
        $orphan  = TimeEntry::imported(new stdClass(), $this->data('e-4'));

        $expected = [$hidden->getId() => true, $again->getId() => true, $orphan->getId() => true];
        $actual   = $service->hiddenTaskEntryIds([$visible, $hidden, $again, $live, $orphan]);
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
    }

    public function testClientApiAndReportsShowImportedEntriesReadOnlyWithMaskedTitles(): void
    {
        $this->writer()->upsertMany([
            [$this->user, $this->data('e-1', title: 'Visible title', start: new DateTimeImmutable('-3 hours'), end: new DateTimeImmutable('-2 hours'))],
            [$this->user, $this->data('e-2', task: 'task-9', title: 'Secret title', start: new DateTimeImmutable('-90 minutes'), end: new DateTimeImmutable('-30 minutes'))],
        ]);
        $token = $this->login();

        $body = $this->api('GET', '/api/time-track/entries', null, $token);
        self::assertIsArray($body);
        $titles = array_column($body['entries'], 'taskTitle');
        self::assertContains('Visible title', $titles);
        self::assertContains(TimeEntry::HIDDEN_TASK_TITLE, $titles);
        self::assertNotContains('Secret title', $titles);
        self::assertTrue($body['entries'][0]['readOnly']);
        self::assertSame('import', $body['entries'][0]['source']);

        $this->client->request('GET', '/api/time-track/export?format=csv', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Secret title', $csv);
        $json = $this->api('GET', '/api/time-track/export?format=json', null, $token);
        self::assertStringNotContainsString('Secret title', (string) json_encode($json));

        $this->client->loginUser($this->user, 'main');
        $this->client->request('GET', '/tools/time-track/reports');
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Visible title', $html);
        self::assertStringContainsString('Task not visible', $html);
        self::assertStringNotContainsString('Secret title', $html);
        self::assertStringContainsString('Imported', $html);
    }

    public function testImportedEntriesAreNeverEditableAndOnlyDeletableWhenAListenerGrantsIt(): void
    {
        $entry = $this->writer()->upsert($this->user, $this->data('e-1'))->entry;
        $live  = new TimeEntry($this->user, 'task-1', 'T', null, new DateTimeImmutable('-1 hour'), new DateTimeImmutable(), 3600, TimeEntrySource::Web);
        $admin = $this->createUser('admin@example.com', ['ROLE_ADMIN']);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, static function (TimeEntryAccessCheckEvent $event): void {
            $event->grant();
        });
        $granting = new TeamAccessGuard(new NullTeamContextProvider(), $dispatcher, ['ROLE_ADMIN'], true, true);
        $denying  = new TeamAccessGuard(new NullTeamContextProvider(), new EventDispatcher(), ['ROLE_ADMIN'], true, true);

        self::assertFalse($granting->canEditEntry($admin, $entry), 'no listener can make an imported entry editable');
        self::assertTrue($granting->canEditEntry($this->user, $live));
        self::assertFalse($denying->canDeleteImportedEntry($this->user, $entry), 'denied by default, even for the owner');
        self::assertFalse($granting->canDeleteImportedEntry($admin, $live), 'live entries are never deleted through this path');
        self::assertTrue($granting->canDeleteImportedEntry($admin, $entry));

        try {
            (new ImportedTimeEntryDeleter($denying, $this->writer()))->delete($admin, $entry);
            self::fail('expected a denial');
        } catch (AccessDeniedException) {
        }
        try {
            (new ImportedTimeEntryDeleter($granting, $this->writer()))->delete($admin, $live);
            self::fail('expected a denial');
        } catch (AccessDeniedException) {
        }
        (new ImportedTimeEntryDeleter($granting, $this->writer()))->delete($admin, $entry);
        self::assertNull($this->repository()->findByExternal(self::SOURCE, 'e-1'));
        $removed = $this->events[1];
        self::assertInstanceOf(TimeEntriesRemovedEvent::class, $removed);
        self::assertSame((string) $admin->getId(), $removed->getActorId());
    }

    public function testABackdatedStartIsNotClampedByAnImportedEntryInAPlainStore(): void
    {
        $memory = new InMemoryTimeEntryRepository();
        $memory->save(TimeEntry::imported($this->user, $this->data('e-1', seconds: 900, start: new DateTimeImmutable('-20 minutes'), end: new DateTimeImmutable('-5 minutes'))));
        $service = new TimerService(new StubTaskProvider(), new InMemoryActiveTimerRepository(), $memory, new EventDispatcher());

        $result = $service->startAt($this->user, 'task-1', ClientType::Desktop, [], new DateTimeImmutable('-30 minutes'), new BackdateLimits(3600));
        self::assertInstanceOf(ClampedTime::class, $result['startTime']);
        self::assertFalse($result['startTime']->clamped);
    }

    public function testTheWriterRequiresAnImportCapableRepository(): void
    {
        $this->expectException(LogicException::class);
        new ImportedTimeEntryWriter(new InMemoryTimeEntryRepository());
    }

    public function testTheContainerWiresTheRepositoryAlias(): void
    {
        self::assertInstanceOf(DoctrineOrmTimeEntryRepository::class, self::getContainer()->get(TimeEntryRepositoryInterface::class));
    }

    private function assertTransientImport(callable $call): void
    {
        try {
            $call();
            self::fail('Expected a transient storage failure.');
        } catch (TransientStorageFailure) {
            $this->addToAssertionCount(1);
        }
    }

    private function writer(): ImportedTimeEntryWriter
    {
        return new ImportedTimeEntryWriter($this->repository(), $this->dispatcher);
    }

    private function repository(): ImportedTimeEntryRepositoryInterface
    {
        $repository = self::getContainer()->get(TimeEntryRepositoryInterface::class);
        self::assertInstanceOf(ImportedTimeEntryRepositoryInterface::class, $repository);

        return $repository;
    }

    private function data(
        string $id,
        string $task = 'task-1',
        int $seconds = 3600,
        ?string $description = 'Imported from ClickUp',
        string $title = 'Implement login API',
        ?string $board = 'board-1',
        string $source = self::SOURCE,
        ?DateTimeImmutable $start = null,
        ?DateTimeImmutable $end = null,
    ): ImportedTimeEntryData {
        $start ??= new DateTimeImmutable('2026-01-01 10:00:00');
        $end ??= $start->modify('+1 hour');

        return new ImportedTimeEntryData($source, $id, $task, $title, $board, $start, $end, $seconds, true, $description);
    }
}
