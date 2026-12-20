<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Import;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use LogicException;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Enum\WriteKind;
use Nowo\TimeTrackBundle\Event\TimeEntriesMovedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntriesRemovedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryImportedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\PeriodLockedException;
use Nowo\TimeTrackBundle\Exception\PeriodSubmittedException;
use Nowo\TimeTrackBundle\Exception\PeriodWriteRefusedException;
use Nowo\TimeTrackBundle\Integration\PassThroughUserReferenceResolver;
use Nowo\TimeTrackBundle\Port\Internal\ImportedTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Port\Internal\TimesheetScopeProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\UserReferenceResolverInterface;
use Nowo\TimeTrackBundle\Port\Ports;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmTimeEntryRepository;
use Nowo\TimeTrackBundle\Repository\FilteredImportedTimeEntryStoreInterface;
use Nowo\TimeTrackBundle\Repository\ImportedTimeEntryOwnerRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\ImportedTimeEntryRescopingOwnerRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\ImportedTimeEntryStoreInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\UserSerialisedTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Retention\FormerPersonTimeEntries;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TimeTrackBundle\Timesheet\ScopeKeys;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScope;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScopeLookupInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_chunk;
use function array_map;
use function array_reverse;
use function array_values;
use function count;
use function in_array;
use function is_string;
use function ksort;
use function mb_check_encoding;
use function mb_substr;
use function preg_match;
use function random_int;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strtolower;
use function uksort;
use function usleep;
use function usort;

use const SORT_STRING;

/**
 * Since 1.11: writes imported time entries ({@see TimeEntrySource::Import}), idempotently by
 * (externalSource, externalId). It never starts or stops a timer and never fires timer events; it never moves an entry
 * to another owner by an upsert (since 1.16 use {@see self::moveToPerson()} and its siblings, which delete nothing). The host authorises every call (who may import or delete).
 *
 * Since 1.15 a row may name a person with no user account instead of a user ({@see ImportedTimeEntryPerson}): the entry
 * has no owner and shows under the person's name. A user takes it only through an explicit
 * {@see ImportedTimeEntryClaim}. An entry of a deleted user, one with no identity and an anonymised one are frozen for a
 * sync (`Unchanged`), so nobody rewrites those hours and a re-sync cannot bring a name back.
 *
 * Since 1.13 (timesheets on): every written entry gets the tenant scope of its task, and a row whose entry is (or
 * would move) into a locked or submitted period is skipped with {@see ImportedTimeEntryOutcome::Locked} (contract
 * Q-O13); removals never delete an entry of such a period ({@see self::remove()} refuses, the bulk removals skip it).
 *
 * Owner rule (2026-11-05, widened 2026-11-06): deleting tasks, boards or users never deletes tracked time. `remove*()` are
 * for an explicit manager action on imported time, ownerless entries included (the owner's ruling: "never deleted" means
 * never as a side effect), and `removeForUser()` is for re-association only. Each respects the period lock as stated
 * on it and is recorded by {@see TimeEntriesRemovedEvent} (count, seconds, owners, people, actor) and a log line of counts;
 * the bundle keeps no audit table of its own, so the host stores the event.
 *
 * Since 2.11.0 (TT-CLAIM-RESCOPE, `timesheets.scope_mode: provider` with a `scope_provider`): a claim of a person's
 * entry ({@see ImportedTimeEntryClaim} in an upsert, or {@see self::moveToUser()}) re-scopes it to the provider's key
 * for the claimant when the entry has no owner, holds that exact person reference, is not a deleted user's, and its
 * stored scope equals, byte for byte, the claim's `scopeKey`: the scope the host gave the person at import and vouches
 * for again in the claim, and the target is in the claim's `allowedTargetScopes` (fail closed; audit ZHZ-M1). Every other
 * entry keeps the rule of {@see self::transition()} (Mismatch / refused).
 * The reverse (Beacon D1): {@see self::moveToPerson()} moves a row of exactly `$from` whose stored scope is the provider's key
 * for that user and task to the person's scope the host passes. The scope is rewritten only by these two guarded transitions.
 */
final readonly class ImportedTimeEntryWriter
{
    private UserReferenceResolverInterface $userReferences;

    public const SOURCE_PATTERN = '/^[a-z0-9_]{1,24}:[A-Za-z0-9._-]{1,39}$/D';

    public const ID_PATTERN = '/^[A-Za-z0-9._:#-]{1,128}$/D';

    public const TASK_ID_PATTERN = '/^[A-Za-z0-9._-]{1,36}$/D';

    /** Default longest single imported entry: 31 days. */
    public const DEFAULT_MAX_ENTRY_SECONDS = 2_678_400;

    /** Longest stored task title snapshot, in code points (the column length). */
    public const MAX_TITLE_LENGTH = 255;

    /** The most rows one {@see self::upsertMany()} call takes. */
    public const MAX_BATCH = 500;

    /** Since 2.12.2 (audit ZNJ-v-I4): attempts of {@see self::upsertMany()} after a transient storage failure, the first one included. */
    public const TRANSIENT_ATTEMPTS = 3;

    /** Since 1.12: earliest year of an imported start (no epoch-0 or pre-1970 dates from a broken source). */
    public const MIN_YEAR = 1970;

    /** Since 1.12: how far after now an imported entry may end (clock skew and time zones of the source). */
    public const MAX_FUTURE_SECONDS = 86_400;

    /** Tolerance between the duration and the span start → end (the source rounds). */
    private const SPAN_TOLERANCE_SECONDS = 60;

    private const TRANSITION_KEEP     = 'keep';
    private const TRANSITION_CLAIM    = 'claim';
    private const TRANSITION_FROZEN   = 'frozen';
    private const TRANSITION_MISMATCH = 'mismatch';

    /** Since 2.11.0 (TT-CLAIM-RESCOPE): a claim that also moves the entry from the host's import scope to the provider's. */
    private const TRANSITION_RESCOPE = 'rescope';

    /** Since 1.16: rows one read of a move handles. */
    private const MOVE_BATCH = 500;

    private ImportedTimeEntryStoreInterface $repository;

    /**
     * Creates the object.
     *
     * @param bool $keepVoided Since 2.9.0 (TT-VOID-IMPORTED): `imports.voidable` — the `remove*()` methods keep voided
     *                         entries (a provider entry removed upstream stays voided; nothing voided is ever deleted)
     * @param bool $rescopeClaimedPeople Since 2.11.0 (TT-CLAIM-RESCOPE): set by the bundle with `timesheets.scope_mode:
     *                                   provider` and a `scope_provider` (never with `single`, nor without a provider): a
     *                                   claim re-scopes a person's entry stored under the claim's own scope to the provider's
     *                                   key for the claimant (see the class description). Off: the rule of 2.10
     */
    public function __construct(
        TimeEntryRepositoryInterface $repository,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private int $maxEntrySeconds = self::DEFAULT_MAX_ENTRY_SECONDS,
        private LoggerInterface $logger = new NullLogger(),
        private ?ClockInterface $clock = null,
        private ?PeriodLockGuard $periodLockGuard = null,
        private ?TimesheetScopeProviderInterface $scopeProvider = null,
        ?UserReferenceResolverInterface $userReferences = null,
        private bool $keepVoided = false,
        private bool $rescopeClaimedPeople = false,
    ) {
        if (!$repository instanceof ImportedTimeEntryStoreInterface) {
            throw new LogicException('Imported time entries require a repository implementing ImportedTimeEntryStoreInterface.');
        }
        $this->repository     = $repository;
        $this->userReferences = $userReferences ?? new PassThroughUserReferenceResolver();
    }

    /**
     * Creates or updates the entry of the external identity; an unchanged entry is not written and fires nothing.
     *
     * @throws InvalidImportedTimeEntryException when the data breaks a rule (nothing written)
     * @throws ImportedEntryOwnerMismatchException when the entry exists for another user (nothing written)
     * @throws TransientStorageFailure when the storage failed transiently ({@see self::upsertMany()}: replayed first outside a host transaction)
     */
    public function upsert(ImportedTimeEntryClaim|UserInterface $user, ImportedTimeEntryData $data): ImportedTimeEntryResult
    {
        return $this->upsertMany([[$user, $data]])->results[0];
    }

    /**
     * Since 1.15: creates or updates the entry of a person with no user account (entry source `import`, no owner).
     *
     * @throws InvalidImportedTimeEntryException when the data or the person break a rule (nothing written)
     * @throws ImportedEntryOwnerMismatchException when the entry exists for a user or for another person (nothing written)
     * @throws TransientStorageFailure when the storage failed transiently ({@see self::upsertMany()}: replayed first outside a host transaction)
     */
    public function upsertForPerson(ImportedTimeEntryPerson $person, ImportedTimeEntryData $data): ImportedTimeEntryResult
    {
        return $this->upsertMany([[$person, $data]])->results[0];
    }

    /**
     * Upserts up to {@see self::MAX_BATCH} rows with one flush. Every row is validated (and the owners checked) before
     * anything is written: one bad row refuses the whole batch, and so do two rows for one external identity
     * (`rows` / `duplicate`). When a concurrent run inserts one of the identities first (unique violation on flush,
     * nothing written), the whole batch is read again once when the store allows it
     * ({@see ImportedTimeEntryRepositoryInterface::canRetryAfterFailedSave()}: the Doctrine store needs a
     * `ManagerRegistry` and no open host transaction): that row becomes an update and the new rows are created with
     * their owners re-attached. Otherwise the unique violation is rethrown and the host retries the slice.
     *
     * Since 1.15 a row may name a person instead of a user ({@see self::upsertForPerson()}), or claim for a user
     * ({@see ImportedTimeEntryClaim}).
     *
     * Since 1.16 `$skipMismatches` makes a row naming another owner a per-row outcome ({@see ImportedTimeEntryOutcome::Mismatch},
     * nothing written for it) instead of refusing the whole batch with {@see ImportedEntryOwnerMismatchException}.
     *
     * Since 2.12.2 (audit ZNJ-v-I4): when the store allows it before the first attempt (no host transaction open), a
     * {@see TransientStorageFailure} (deadlock, lock wait timeout, MariaDB 11.6.2+ error 1020 with
     * `innodb_snapshot_isolation=ON`) replays the whole batch, up to {@see self::TRANSIENT_ATTEMPTS} attempts in all,
     * after a short jittered pause. Each attempt is one transaction that plans the batch again from a fresh read view, so
     * a claim that lost a race to a concurrent claim, move or removal gets the outcome of the row as it is now. Inside the
     * host's transaction the failure is rethrown at once (nothing of the batch committed). A lock wait timeout is replayed
     * too: the call can wait up to three times the server's lock wait timeout.
     *
     * @param list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: ImportedTimeEntryData}> $rows
     *
     * @throws InvalidImportedTimeEntryException when a row or the batch breaks a rule (nothing written)
     * @throws ImportedEntryOwnerMismatchException when an entry exists for another owner and `$skipMismatches` is off (nothing written)
     * @throws UniqueConstraintViolationException when a concurrent run inserted one of the identities and the store refused a retry (nothing written)
     * @throws TransientStorageFailure When the storage failed transiently on the last attempt, or once inside the host's
     *                                 transaction: nothing of the batch was committed, retry
     */
    public function upsertMany(array $rows, bool $skipMismatches = false): ImportedTimeEntryBatchResult
    {
        if (count($rows) > self::MAX_BATCH) {
            throw new InvalidImportedTimeEntryException('rows', 'max_batch');
        }
        $valid = [];
        $keys  = [];
        foreach ($rows as [$owner, $data]) {
            $owner = $owner instanceof ImportedTimeEntryPerson ? $this->validatePerson($owner) : $owner;
            $data  = $this->validate($data);
            $key   = $data->externalSource . "\0" . $data->externalId;
            if (isset($keys[$key])) {
                // Two rows for one external identity would insert it twice (unique violation): the host must send one.
                throw new InvalidImportedTimeEntryException('rows', 'duplicate');
            }
            $keys[$key] = true;
            $valid[]    = [$owner, $data];
        }

        // Since 2.12.2 (audit ZNJ-v-I4): outside a host transaction a transient storage failure replays the whole batch,
        // up to TRANSIENT_ATTEMPTS attempts in all, each in a fresh transaction (a fresh read view). Inside the host's
        // transaction it is rethrown at once: the storage may have rolled back the host's work too. Decided once, before
        // the first attempt: a failed attempt of the writer's own transaction leaves none open.
        $outermost = $this->repository->canRetryAfterFailedSave();
        // Audit ZNO-L1: only the storage unit is replayed; the events and log lines go out once, after the loop, so a
        // listener's failure is never mistaken for the batch's own (and never replays a committed batch).
        for ($attempt = 1;; ++$attempt) {
            try {
                $written = $this->writeOnce($valid, $skipMismatches);

                break;
            } catch (TransientStorageFailure $failure) {
                if (!$outermost || $attempt >= self::TRANSIENT_ATTEMPTS || !$this->repository->canRetryAfterFailedSave()) {
                    throw $failure;
                }
                usleep(random_int(1_000, 20_000 * $attempt)); // Full jitter, so two racing importers do not meet again.
                $valid = $this->reattached($valid);
            }
        }

        return $this->publish(...$written);
    }

    /**
     * One attempt of {@see self::upsertMany()}: the batch, read again once after a unique violation when the store allows it.
     *
     * @param list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: ImportedTimeEntryData}> $valid validated rows
     *
     * @return array{0: list<ImportedTimeEntryResult>, 1: list<TimeEntryImportedEvent>, 2: array{created: int, updated: int, unchanged: int, locked: int, mismatched: int}, 3: list<TimeEntry>}
     */
    private function writeOnce(array $valid, bool $skipMismatches): array
    {
        try {
            return $this->write($valid, $skipMismatches);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent run inserted one of these identities between our read and our flush. Nothing was written
            // (the flush rolled back). Without a usable store (no registry reset it, or a host transaction is still
            // open) fail closed: the host retries the slice. Otherwise read again, once: the raced identity is an
            // update (or unchanged) now, with the owner check applied to the stored row, and the new rows reference
            // owners re-attached to the reset store.
            if (!$this->repository->canRetryAfterFailedSave()) {
                throw $exception;
            }

            return $this->write($this->reattached($valid), $skipMismatches);
        }
    }

    /**
     * The rows with their users re-attached to the store (a failed unit may have replaced its entity manager). Since
     * 1.23.0 a store implementing only ImportedTimeEntryStoreInterface keeps the owners as they are.
     *
     * @param list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: ImportedTimeEntryData}> $rows
     *
     * @return list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: ImportedTimeEntryData}>
     */
    private function reattached(array $rows): array
    {
        $store = $this->repository instanceof ImportedTimeEntryRepositoryInterface ? $this->repository : null;
        $retry = [];
        foreach ($rows as [$owner, $data]) {
            $retry[] = [match (true) {
                !$store instanceof ImportedTimeEntryRepositoryInterface => $owner,
                $owner instanceof UserInterface                         => $store->attachUser($owner),
                $owner instanceof ImportedTimeEntryClaim                => new ImportedTimeEntryClaim($store->attachUser($owner->user), $owner->personRef, $owner->scopeKey, $owner->allowedTargetScopes),
                default                                                 => $owner,
            }, $data];
        }

        return $retry;
    }

    /**
     * The batch's storage unit only (no event, no log line: {@see self::publish()} runs once the unit committed).
     *
     * @param list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: ImportedTimeEntryData}> $rows validated rows
     *
     * @return array{0: list<ImportedTimeEntryResult>, 1: list<TimeEntryImportedEvent>, 2: array{created: int, updated: int, unchanged: int, locked: int, mismatched: int}, 3: list<TimeEntry>}
     */
    private function write(array $rows, bool $skipMismatches): array
    {
        if ($this->repository instanceof DoctrineOrmTimeEntryRepository) {
            // Since 1.27.0 (audit QO-M1): the application's pending work first, on its own, never inside the batch's unit.
            $this->repository->flushPending();
        }

        // Since 1.31.0 (audit QO-L3): the plan (existing rows, period locks) and the write run under the owners' write
        // locks, so a submit, approval or lock of the same owner cannot commit between the lock check and the write.
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        return $this->underOwnerLocks($rows, fn (): array => $this->planAndSave($rows, $skipMismatches));
    }

    /**
     * After the batch committed: its events and log lines, once, then the result. A listener's exception reaches the
     * caller as it is (the batch stays committed; it is never replayed).
     *
     * @param list<ImportedTimeEntryResult> $results
     * @param list<TimeEntryImportedEvent> $events
     * @param array{created: int, updated: int, unchanged: int, locked: int, mismatched: int} $counts
     * @param list<TimeEntry> $write
     */
    private function publish(array $results, array $events, array $counts, array $write): ImportedTimeEntryBatchResult
    {
        foreach ($events as $event) {
            $this->eventDispatcher?->dispatch($event, TimeTrackEvents::TIME_ENTRY_IMPORTED);
        }
        if ($write !== []) {
            $this->logger->info('TimeTrack imported entries written.', ['bundle' => 'nowo_time_track', 'created' => $counts['created'], 'updated' => $counts['updated'], 'unchanged' => $counts['unchanged'], 'locked' => $counts['locked'], 'mismatched' => $counts['mismatched']]);
        }
        if ($counts['mismatched'] > 0) {
            // Audit HM-L5: a skipped row is a refusal; counts only, never ids.
            $this->logger->warning('TimeTrack imported entries skipped: another owner holds them.', ['bundle' => 'nowo_time_track', 'mismatched' => $counts['mismatched']]);
        }

        return new ImportedTimeEntryBatchResult($results, $counts['created'], $counts['updated'], $counts['unchanged'], $counts['locked'], $counts['mismatched']);
    }

    /**
     * Since 1.31.0 (audit QO-L3): runs the batch holding the write lock of every user it names, in id order (the
     * documented lock order: the owner's row first), when the period locks are on and the store serialises users
     * ({@see UserSerialisedTimeEntryRepositoryInterface}); as it is otherwise. Rows of a person with no account have no
     * user row to lock: the guard's ownerless rule reads them without a lock (HIGH-LOAD "Known issues").
     *
     * Since 2.11.0 (TT-CLAIM-RESCOPE) a batch with a claim also runs under these locks with the period locks off when a
     * claim may re-scope ({@see self::canRescope()}): the re-scoped entries are then locked in this same unit.
     *
     * @template T
     *
     * @param list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: ImportedTimeEntryData}> $rows
     * @param callable(): T $unit
     *
     * @return T
     */
    private function underOwnerLocks(array $rows, callable $unit): mixed
    {
        $store = $this->repository;
        if (!$store instanceof UserSerialisedTimeEntryRepositoryInterface || ($this->periodLockGuard?->isEnabled() !== true && !$this->hasRescopableClaim($rows))) {
            return $unit();
        }
        $users = [];
        foreach ($rows as [$owner]) {
            $user = $this->userOf($owner);
            if ($user instanceof UserInterface) {
                $users[UserIdResolver::getId($user)] = $user;
            }
        }
        // Compared as strings (a numeric id key would otherwise sort as a number): the same order for every importer.
        uksort($users, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));
        $run = $unit;
        foreach (array_reverse($users) as $user) {
            $inner = $run;
            // @igor-ignore - Closure chained for this call only and dropped after it (no state kept).
            $run = static fn (): mixed => $store->inUserTransaction($user, $inner);
        }

        return $run();
    }

    /**
     * Since 2.11.0: whether a row of the batch is a claim this writer may re-scope.
     *
     * @param list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: ImportedTimeEntryData}> $rows
     */
    private function hasRescopableClaim(array $rows): bool
    {
        if (!$this->canRescope()) {
            return false;
        }
        foreach ($rows as [$owner]) {
            if ($owner instanceof ImportedTimeEntryClaim) {
                return true;
            }
        }

        return false;
    }

    /**
     * Since 2.11.0 (TT-CLAIM-RESCOPE): re-scoping is on (bundle wiring with a scope provider) and the store can take the
     * owner's lock and lock an entry by id in that unit; otherwise a claim keeps the rule of 2.10.
     */
    private function canRescope(): bool
    {
        return $this->rescopeClaimedPeople
            && $this->scopeProvider instanceof TimesheetScopeProviderInterface
            && $this->repository instanceof UserSerialisedTimeEntryRepositoryInterface
            && $this->repository instanceof ImportedTimeEntryRescopingOwnerRepositoryInterface;
    }

    /**
     * Plans the batch against the stored rows and the period locks, then saves what changes.
     *
     * @param list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: ImportedTimeEntryData}> $rows validated rows
     *
     * @return array{0: list<ImportedTimeEntryResult>, 1: list<TimeEntryImportedEvent>, 2: array{created: int, updated: int, unchanged: int, locked: int, mismatched: int}, 3: list<TimeEntry>}
     */
    private function planAndSave(array $rows, bool $skipMismatches): array
    {
        $plan = [];
        foreach ($rows as [$owner, $data]) {
            $user     = $this->userOf($owner);
            $scopeKey = $user instanceof UserInterface ? ($this->scopeProvider?->scopeKeyForTask($user, $data->taskId, $data->boardId) ?? ($owner instanceof ImportedTimeEntryClaim ? $owner->scopeKey : null)) : null;
            if ($scopeKey !== null && !ScopeKeys::isUsable($scopeKey)) {
                // Since 1.24.1 (REQ-SEC-006): a scope key a look-alike could stand for is refused before anything is written.
                throw new InvalidImportedTimeEntryException('scopeKey', 'pattern');
            }
            $existing = $this->repository->findByExternal($data->externalSource, $data->externalId)
                ?? $this->repository->findByExternal($data->externalSource, TimeEntry::anonymisedExternalId($data->externalSource, $data->externalId));
            try {
                $transition = $existing instanceof TimeEntry ? $this->transition($existing, $owner, $user, $scopeKey, $data->externalId) : null;
            } catch (ImportedEntryOwnerMismatchException $exception) {
                if (!$skipMismatches) {
                    throw $exception;
                }
                $transition = self::TRANSITION_MISMATCH;
            }
            $plan[] = [$owner, $user, $scopeKey, $data, $existing, $transition];
        }
        $plan = $this->lockRescopes($plan, $skipMismatches);

        $results = [];
        $write   = [];
        $events  = [];
        $counts  = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'locked' => 0, 'mismatched' => 0];
        foreach ($plan as [$owner, $user, $scopeKey, $data, $existing, $transition]) {
            if (!$existing instanceof TimeEntry) {
                $entry = $owner instanceof ImportedTimeEntryPerson ? TimeEntry::importedForPerson($owner, $data) : TimeEntry::imported($user instanceof UserInterface ? $this->userReferences->reference($user) : $user, $data)->assignScopeKey($scopeKey);
                if ($user instanceof UserInterface && $this->isLocked($user, $scopeKey, $data->startedAt)) {
                    $results[] = new ImportedTimeEntryResult($entry, ImportedTimeEntryOutcome::Locked);
                    ++$counts['locked'];
                    continue;
                }
                $write[]   = $entry;
                $results[] = new ImportedTimeEntryResult($entry, ImportedTimeEntryOutcome::Created);
                $events[]  = new TimeEntryImportedEvent($entry, ImportedTimeEntryOutcome::Created);
                ++$counts['created'];
                continue;
            }
            if ($transition === self::TRANSITION_MISMATCH) {
                $results[] = new ImportedTimeEntryResult($existing, ImportedTimeEntryOutcome::Mismatch);
                ++$counts['mismatched'];
                continue;
            }
            $previousSeconds = $existing->getDurationSeconds();
            $previousTask    = $existing->getTaskId();
            $previousScope   = $existing->getScopeKey();
            $claimed         = $transition === self::TRANSITION_CLAIM || $transition === self::TRANSITION_RESCOPE;
            $renamed         = $owner instanceof ImportedTimeEntryPerson && $transition === self::TRANSITION_KEEP && $existing->getPersonName() !== $owner->name;
            if ($transition === self::TRANSITION_FROZEN || (!$existing->differsFromImport($data) && !$claimed && !$renamed)) {
                $results[] = new ImportedTimeEntryResult($existing, ImportedTimeEntryOutcome::Unchanged);
                ++$counts['unchanged'];
                continue;
            }
            // The stored entry may not leave a locked period, and the new data may not enter one. Since 2.11.0 a re-scoped
            // claim reads the stored entry in its stored scope and the claimant in the target scope (`$scopeKey`).
            if ($this->isEntryLocked($existing, $data) || ($user instanceof UserInterface && $this->isLocked($user, $scopeKey, $data->startedAt))) {
                $results[] = new ImportedTimeEntryResult($existing, ImportedTimeEntryOutcome::Locked);
                ++$counts['locked'];
                continue;
            }
            $existing->applyImport($data);
            if ($owner instanceof ImportedTimeEntryPerson) {
                $existing->applyPersonName($owner->name);
            } elseif ($claimed && $user instanceof UserInterface) {
                $existing->claimFor($this->userReferences->reference($user));
            }
            if ($scopeKey !== null || ($user instanceof UserInterface && $this->scopeProvider instanceof TimesheetScopeProviderInterface)) {
                $existing->assignScopeKey($scopeKey);
            }
            $write[]   = $existing;
            $results[] = new ImportedTimeEntryResult($existing, ImportedTimeEntryOutcome::Updated);
            $events[]  = new TimeEntryImportedEvent($existing, ImportedTimeEntryOutcome::Updated, $previousSeconds, $previousTask !== $existing->getTaskId() ? $previousTask : null, $transition === self::TRANSITION_RESCOPE ? $previousScope : null);
            ++$counts['updated'];
        }

        if ($write !== []) {
            // @igor-ignore - I/O delegate (repository / writer call); no worker state.
            $this->repository->saveAll($write);
        }

        return [$results, $events, $counts, $write];
    }

    /**
     * Since 2.11.0 (TT-CLAIM-RESCOPE): the entries a claim would re-scope, locked (`SELECT … FOR UPDATE`) in id order inside
     * the owners' unit (owner rows first, then these entries: the documented order) and judged again on what the lock read.
     * A concurrent claim, move or removal committed between the plan's read and the lock is seen: the entry then follows
     * {@see self::transition()} as it is now (Mismatch for another owner, a plain claim, frozen), or, gone, is created.
     *
     * @param list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: UserInterface|null, 2: string|null, 3: ImportedTimeEntryData, 4: TimeEntry|null, 5: string|null}> $plan
     *
     * @return list<array{0: ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface, 1: UserInterface|null, 2: string|null, 3: ImportedTimeEntryData, 4: TimeEntry|null, 5: string|null}>
     */
    private function lockRescopes(array $plan, bool $skipMismatches): array
    {
        $rescopes = [];
        foreach ($plan as $index => $step) {
            if ($step[5] === self::TRANSITION_RESCOPE && $step[4] instanceof TimeEntry) {
                $rescopes[] = [$index, $step[4]->getId()];
            }
        }
        if ($rescopes === []) {
            return $plan;
        }
        // Compared as strings, as the owner locks: every importer locks these entries in the same order.
        usort($rescopes, static fn (array $a, array $b): int => strcmp($a[1], $b[1]));
        $store = $this->repository;
        foreach ($rescopes as [$index, $id]) {
            [$owner, $user, $scopeKey, $data] = $plan[$index];
            // canRescope() held when transition() answered RESCOPE: the store locks entries.
            // @igor-ignore - I/O delegate (repository call); no worker state.
            $locked = $store instanceof ImportedTimeEntryRescopingOwnerRepositoryInterface ? $store->findForClaim($id) : null;
            try {
                $transition = $locked instanceof TimeEntry ? $this->transition($locked, $owner, $user, $scopeKey, $data->externalId) : null;
            } catch (ImportedEntryOwnerMismatchException $exception) {
                if (!$skipMismatches) {
                    throw $exception;
                }
                $transition = self::TRANSITION_MISMATCH;
            }
            $plan[$index] = [$owner, $user, $scopeKey, $data, $locked, $transition];
        }

        return array_values($plan);
    }

    /**
     * Since 1.15: whether the stored entry's period, or the period it would move to, refuses the write: through the refusal
     * path while it has a user, by the guard's ownerless rule otherwise.
     */
    private function isEntryLocked(TimeEntry $entry, ImportedTimeEntryData $data): bool
    {
        $owner = $entry->getUser();
        if ($owner instanceof UserInterface) {
            return $this->isLocked($owner, $entry->getScopeKey(), $entry->getStartedAt());
        }
        if (!$this->periodLockGuard instanceof PeriodLockGuard || !$this->periodLockGuard->isEnabled()) {
            return false;
        }

        return !$this->periodLockGuard->isEntryWritable($entry)
            || $this->periodLockGuard->isRowBlocked(null, $entry->getPersonRef(), $entry->getScopeKey(), $data->startedAt);
    }

    private function userOf(ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface $owner): ?UserInterface
    {
        return match (true) {
            $owner instanceof UserInterface          => $owner,
            $owner instanceof ImportedTimeEntryClaim => $owner->user,
            default                                  => null,
        };
    }

    /**
     * Since 1.13: whether the period lock refuses a write of the user's time at `$instant` (the refusal event fires).
     */
    private function isLocked(UserInterface $user, ?string $scopeKey, DateTimeImmutable $instant): bool
    {
        return $this->periodLockGuard?->refusal($user, $scopeKey, $instant, WriteKind::Import) instanceof PeriodWriteRefusedException;
    }

    /**
     * Removes one imported entry; returns the count (0 or 1).
     *
     * @throws PeriodLockedException When the entry is in a locked period (since 1.13)
     * @throws PeriodSubmittedException When the entry is in a submitted period (since 1.13)
     *
     * Since 1.15 an ownerless entry the guard protects is kept and the count is 0.
     */
    public function remove(string $externalSource, string $externalId, ?string $actorId = null): int
    {
        $this->checkSource($externalSource);
        if ($this->periodLockGuard?->isEnabled() === true) {
            $entry = $this->repository->findByExternal($externalSource, $externalId);
            $owner = $entry?->getUser();
            if ($entry instanceof TimeEntry && $owner instanceof UserInterface) {
                $this->periodLockGuard->assertWritable($owner, $entry->getScopeKey(), $entry->getStartedAt(), WriteKind::Delete);
            }
        }

        return $this->removeScope(ImportedTimeEntryScope::entry($externalSource, $externalId), $actorId);
    }

    /**
     * Removes every imported entry of the source owned by the user: an explicit manager action. To re-associate time, since 1.16
     * use {@see self::moveToPerson()} and its siblings, which delete nothing. Never for
     * a deleted or erased account: tracked time is not lost, so use
     * {@see FormerPersonTimeEntries} (`release()`, `anonymiseUser()`), or the `ON DELETE SET
     * NULL`. Since 1.15 it respects the period lock like the other removals (1.13 and 1.14 skipped it for erasure).
     */
    public function removeForUser(string $externalSource, UserInterface $user, ?string $actorId = null): int
    {
        return $this->removeScope(ImportedTimeEntryScope::user($this->checkSource($externalSource), UserIdResolver::getId($user)), $actorId);
    }

    /**
     * Removes the imported entries of the source tracked on these tasks: an explicit manager action on imported time
     * only. Never call it from a task deletion (deleting tasks keeps all tracked time). Since 1.13 entries of locked or
     * submitted periods are kept (not counted). Since 1.15 `$actorId` goes on {@see TimeEntriesRemovedEvent}, the record
     * of the removal.
     *
     * @param list<string> $taskIds
     */
    public function removeForTasks(string $externalSource, array $taskIds, ?string $actorId = null): int
    {
        return $this->removeScope(ImportedTimeEntryScope::tasks($this->checkSource($externalSource), $taskIds), $actorId);
    }

    /**
     * Removes the imported entries of the source whose board snapshot is this board: an explicit manager action on
     * imported time only. Never call it from a board deletion (deleting boards keeps all tracked time). Since 1.13
     * entries of locked or submitted periods are kept (not counted).
     */
    public function removeForBoard(string $externalSource, string $boardId, ?string $actorId = null): int
    {
        return $this->removeScope(ImportedTimeEntryScope::board($this->checkSource($externalSource), $boardId), $actorId);
    }

    /** Removes every imported entry of exactly this source (never a prefix match); since 1.13 locked periods are kept. */
    public function removeForSource(string $externalSource, ?string $actorId = null): int
    {
        return $this->removeScope(ImportedTimeEntryScope::source($this->checkSource($externalSource)), $actorId);
    }

    /**
     * Since 1.16: moves the source's imported entries from a user to a person, who holds them with no owner. Never deletes
     * time: seconds, times, task and external id stay. One transaction, nested into the caller's when there is one; bulk
     * statements, no flush, and loaded rows of the move are detached. The host authorises the call.
     *
     * A row in a locked or submitted period of the user stays ({@see ImportedTimeEntryMoveResult::$keptLocked}). A row whose scope
     * is not exactly the person's stays ({@see ImportedTimeEntryMoveResult::$refusedScope}): the scope is not rewritten, except (since 2.11.0, provider mode) a row in exactly the scope provider's key for `$from` and the task, which moves to the person's scope ({@see self::isReleaseRescopable()}). A row
     * that stays will mismatch a later person row: use `upsertMany($rows, skipMismatches: true)`.
     *
     * @param list<string>|null $externalIds only these entries, when given
     *
     * @throws InvalidImportedTimeEntryException when the source or the person break a rule (nothing written)
     */
    public function moveToPerson(string $externalSource, UserInterface $from, ImportedTimeEntryPerson $to, ?array $externalIds = null, ?string $actorId = null): ImportedTimeEntryMoveResult
    {
        return $this->move($externalSource, $from, null, null, $this->validatePerson($to), $to->scopeKey, $externalIds, $actorId);
    }

    /**
     * Since 1.16: moves the source's imported entries of the claim's person to its user, the same way as {@see self::moveToPerson()}.
     * The claim's rules apply per row: a row whose scope is not exactly the target's (the scope provider's for that task, else
     * the claim's), or with a provider is not among `scopesFor()` of the new owner, is refused and stays, and a deleted user's reference only goes back to that same id. A row in a locked or
     * submitted period, of the deleted user or of the new owner, stays.
     *
     * Since 2.11.0 (TT-CLAIM-RESCOPE, provider mode) a person's row in exactly the claim's scope moves to the provider's key
     * for the new user ({@see self::isRescopable()}; the period lock read in that key; {@see ImportedTimeEntryMoveResult::$rescoped}).
     *
     * @param list<string>|null $externalIds only these entries, when given
     * @param list<string>|null $allowedTargetScopes since 2.11.0 (Beacon D4): the scopes a re-scope may move a row into (byte for byte);
     *                                               null = the claim's {@see ImportedTimeEntryClaim::$allowedTargetScopes}; null or empty there too = no re-scope
     *
     * @throws InvalidImportedTimeEntryException when the source breaks a rule (nothing written)
     */
    public function moveToUser(string $externalSource, ImportedTimeEntryClaim $to, ?array $externalIds = null, ?string $actorId = null, ?array $allowedTargetScopes = null): ImportedTimeEntryMoveResult
    {
        return $this->move($externalSource, null, $to->personRef, $to->user, null, $to->scopeKey, $externalIds, $actorId, $allowedTargetScopes ?? $to->allowedTargetScopes);
    }

    /**
     * Since 1.16: moves the source's imported entries from one user to another, the same way as {@see self::moveToUser()}.
     *
     * @param string|null $scopeKey the new owner's scope, used when `timesheets.scope_provider` gives none
     * @param list<string>|null $externalIds only these entries, when given
     *
     * @throws InvalidImportedTimeEntryException when the source breaks a rule (nothing written)
     */
    public function moveBetweenUsers(string $externalSource, UserInterface $from, UserInterface $to, ?string $scopeKey = null, ?array $externalIds = null, ?string $actorId = null): ImportedTimeEntryMoveResult
    {
        return $this->move($externalSource, $from, null, $to, null, $scopeKey, $externalIds, $actorId);
    }

    /**
     * The data the writer stores: patterns, timestamps (since 1.12: start year ≥ {@see self::MIN_YEAR}, end at most
     * {@see self::MAX_FUTURE_SECONDS} after now), span and duration checked, valid UTF-8 required, title cleaned to one line
     * and cut to 255, description cleaned (kept in full, never truncated).
     *
     * @throws InvalidImportedTimeEntryException
     */
    public function validate(ImportedTimeEntryData $data): ImportedTimeEntryData
    {
        $this->checkSource($data->externalSource);
        if (preg_match(self::ID_PATTERN, $data->externalId) !== 1) {
            throw new InvalidImportedTimeEntryException('externalId', 'pattern');
        }
        if (preg_match(self::TASK_ID_PATTERN, $data->taskId) !== 1) {
            throw new InvalidImportedTimeEntryException('taskId', 'pattern');
        }
        if ($data->boardId !== null && preg_match(self::TASK_ID_PATTERN, $data->boardId) !== 1) {
            throw new InvalidImportedTimeEntryException('boardId', 'pattern');
        }
        // Since 1.12 (FJ-I6): a plausibility window, so one absurd timestamp (epoch 0, year 0001 or 9999, far future)
        // is refused with a field and rule instead of failing the whole batch at the database.
        if ((int) $data->startedAt->format('Y') < self::MIN_YEAR) {
            throw new InvalidImportedTimeEntryException('startedAt', 'too_old');
        }
        if ($data->endedAt->getTimestamp() > ($this->clock?->now() ?? new DateTimeImmutable())->getTimestamp() + self::MAX_FUTURE_SECONDS) {
            throw new InvalidImportedTimeEntryException('endedAt', 'future');
        }
        $span = $data->endedAt->getTimestamp() - $data->startedAt->getTimestamp();
        if ($span < 0) {
            throw new InvalidImportedTimeEntryException('endedAt', 'before_start');
        }
        if ($data->durationSeconds <= 0) {
            throw new InvalidImportedTimeEntryException('durationSeconds', 'not_positive');
        }
        if ($data->durationSeconds > $span + self::SPAN_TOLERANCE_SECONDS) {
            throw new InvalidImportedTimeEntryException('durationSeconds', 'longer_than_span');
        }
        if ($data->durationSeconds > $this->maxEntrySeconds || $span > $this->maxEntrySeconds) {
            throw new InvalidImportedTimeEntryException('durationSeconds', 'max_entry_seconds');
        }
        if (!mb_check_encoding($data->taskTitle, 'UTF-8')) {
            throw new InvalidImportedTimeEntryException('taskTitle', 'encoding');
        }
        if ($data->description !== null && !mb_check_encoding($data->description, 'UTF-8')) {
            throw new InvalidImportedTimeEntryException('description', 'encoding');
        }
        $title = ImportedDescriptionSanitizer::oneLine($data->taskTitle);

        return new ImportedTimeEntryData(
            $data->externalSource,
            $data->externalId,
            $data->taskId,
            mb_substr($title === '' ? $data->taskId : $title, 0, self::MAX_TITLE_LENGTH),
            $data->boardId,
            $data->startedAt,
            $data->endedAt,
            $data->durationSeconds,
            $data->billable,
            ImportedDescriptionSanitizer::clean($data->description),
        );
    }

    /**
     * @param list<string>|null $externalIds
     * @param list<string>|null $allowedTargetScopes since 2.11.0: where a claim may re-scope a person's row (null or empty: nowhere)
     */
    private function move(string $externalSource, ?UserInterface $fromUser, ?string $fromRef, ?UserInterface $toUser, ?ImportedTimeEntryPerson $toPerson, ?string $toScope, ?array $externalIds, ?string $actorId, ?array $allowedTargetScopes = null): ImportedTimeEntryMoveResult
    {
        $this->checkSource($externalSource);
        foreach ($externalIds ?? [] as $externalId) {
            if (!is_string($externalId) || preg_match(self::ID_PATTERN, $externalId) !== 1) {
                throw new InvalidImportedTimeEntryException('externalIds', 'pattern');
            }
        }
        if ($toScope !== null && !ScopeKeys::isUsable($toScope)) {
            // Since 1.24.1 (REQ-SEC-006).
            throw new InvalidImportedTimeEntryException('scopeKey', 'pattern');
        }
        if (!$this->repository instanceof ImportedTimeEntryOwnerRepositoryInterface) {
            throw new LogicException('Moving imported entries requires a repository implementing ImportedTimeEntryOwnerRepositoryInterface.');
        }
        $store      = $this->repository;
        $fromUserId = $fromUser instanceof UserInterface ? UserIdResolver::getId($fromUser) : null;
        $toUserId   = $toUser instanceof UserInterface ? UserIdResolver::getId($toUser) : null;
        if ($fromUserId !== null && $fromUserId === $toUserId) {
            return new ImportedTimeEntryMoveResult();
        }
        $formerUser = TimeEntry::formerUserIdOf($fromRef);
        $refuseAll  = $formerUser !== null && $formerUser !== $toUserId;
        $chunks     = $externalIds === null ? [null] : array_chunk($externalIds, self::MOVE_BATCH);
        $tenants    = $toUser instanceof UserInterface ? $this->tenantsOf($toUser) : null;

        // @igor-ignore - I/O delegate (repository / writer call); no worker state.
        $result = $store->inOwnerMoveTransaction(function () use ($store, $externalSource, $fromUser, $fromUserId, $fromRef, $toUser, $toUserId, $toPerson, $toScope, $chunks, $refuseAll, $tenants, $allowedTargetScopes): ImportedTimeEntryMoveResult {
            $total = new ImportedTimeEntryMoveResult();
            foreach ($chunks as $chunk) {
                $after = '';
                // Until a read finds nothing: a locking read that waited can return fewer rows than its limit.
                do {
                    $rows     = $store->findForOwnerMove($externalSource, $fromUserId, $fromRef, $chunk, $after, self::MOVE_BATCH);
                    $move     = [];
                    $rescoped = [];
                    $seconds  = 0;
                    $kept     = 0;
                    $refused  = 0;
                    foreach ($rows as $row) {
                        $after = $row['id'];
                        // A MySQL collation may fold case, and a cast may match more: everything named is compared here too.
                        if ($row['externalSource'] !== $externalSource || ($chunk !== null && !in_array($row['externalId'], $chunk, true)) || ($fromRef !== null && $row['personRef'] !== $fromRef)) {
                            // @codeCoverageIgnoreStart
                            continue;
                            // @codeCoverageIgnoreEnd
                        }
                        $scope = $toPerson instanceof ImportedTimeEntryPerson ? $toScope : ($toUser instanceof UserInterface ? $this->scopeProvider?->scopeKeyForTask($toUser, $row['taskId'], $row['boardId']) : null) ?? $toScope;
                        // Since 2.11.0 (TT-CLAIM-RESCOPE): a person's row (no owner: $fromUserId null, the claim's
                        // $fromRef) in exactly the claim's scope goes to the provider's key for the new user.
                        $rescope = $row['scopeKey'] !== $scope && $toUser instanceof UserInterface && $fromUserId === null
                            && $this->isRescopable($toUser, TimeEntry::formerUserIdOf($fromRef), $row['scopeKey'], $toScope, $scope, $allowedTargetScopes);
                        // Since 2.11.0 (TT-CLAIM-RESCOPE, Beacon D1): the reverse. A row of exactly $fromUser (the store's
                        // locked read, owner compared again) in the provider's key for that user and task goes to the
                        // person's scope the host passes (and vouches for).
                        $release = !$rescope && $row['scopeKey'] !== $scope && $toPerson instanceof ImportedTimeEntryPerson && $fromUser instanceof UserInterface
                            && $this->isReleaseRescopable($fromUser, $row['taskId'], $row['boardId'], $row['scopeKey'], $scope);
                        $target = $rescope || $release ? $scope : $row['scopeKey'];
                        if ($refuseAll || $target !== $scope || ($tenants !== null && !in_array($target, $tenants, true))) {
                            ++$refused;
                            continue;
                        }
                        if ($this->isMoveLocked($fromUserId, $fromRef, $toUserId, $row['scopeKey'], $target, $row['startedAt'])
                            // A released row: also the guard's rule for the person's row it becomes, in the target scope.
                            || ($release && $this->isPersonRowLocked($toPerson, $target, $row['startedAt']))) {
                            ++$kept;
                            continue;
                        }
                        if ($rescope || $release) {
                            // Grouped by old and new scope; a string key (a numeric scope key would become an int key).
                            $key                     = "\0" . $row['scopeKey'] . "\0" . $target;
                            $rescoped[$key]['from']  = (string) $row['scopeKey'];
                            $rescoped[$key]['to']    = (string) $target;
                            $rescoped[$key]['ids'][] = $row['id'];
                        } else {
                            $move[] = $row['id'];
                        }
                        $seconds += (int) $row['seconds'];
                    }
                    $moved  = $move === [] ? 0 : $store->applyOwnerMove($move, $fromUserId, $fromRef, $toUser, $toPerson?->ref, $toPerson?->name);
                    $count  = 0;
                    $scopes = [];
                    ksort($rescoped, SORT_STRING);
                    foreach ($rescoped as $group) {
                        // Only reached through $rescope (a person's row to a user) or $release (a user's row to a person),
                        // with a store that re-scopes (canRescope()).
                        if (!$store instanceof ImportedTimeEntryRescopingOwnerRepositoryInterface) {
                            continue; // @codeCoverageIgnore
                        }
                        if ($fromRef !== null && $toUser instanceof UserInterface) {
                            $changed = $store->applyOwnerClaimRescoped($group['ids'], $fromRef, $toUser, $group['from'], $group['to']);
                            $count += $changed;
                            $scopes[] = ['from' => $group['from'], 'to' => $group['to'], 'count' => $changed];
                        } elseif ($fromUserId !== null && $toPerson instanceof ImportedTimeEntryPerson) {
                            $changed = $store->applyOwnerReleaseRescoped($group['ids'], $fromUserId, $toPerson->ref, $toPerson->name, $group['from'], $group['to']);
                            $count += $changed;
                            $scopes[] = ['from' => $group['from'], 'to' => $group['to'], 'count' => $changed];
                        }
                    }
                    $total = $total->merge(new ImportedTimeEntryMoveResult($moved + $count, $kept, $refused, $seconds, $count, $scopes));
                } while ($rows !== []);
            }

            return $total;
        });

        if ($result->moved > 0 || $result->keptLocked > 0 || $result->refusedScope > 0) {
            $this->eventDispatcher?->dispatch(new TimeEntriesMovedEvent($externalSource, $fromUserId, $fromRef, $toUserId, $toPerson?->ref, $result, $actorId), TimeTrackEvents::TIME_ENTRIES_MOVED);
            $this->logger->info('TimeTrack imported entries moved.', ['bundle' => 'nowo_time_track', 'moved' => $result->moved, 'rescoped' => $result->rescoped, 'kept' => $result->keptLocked, 'refused' => $result->refusedScope, 'has_actor' => $actorId !== null]);
        }

        return $result;
    }

    /**
     * Since 2.11.0 (TT-CLAIM-RESCOPE, Beacon D1): whether `moveToPerson()` may move a row of `$fromUser` from its stored
     * scope to `$targetScope`, the person's scope the host passes. Every comparison is PHP `===` (byte for byte):
     *
     * - re-scoping is on ({@see self::canRescope()}, the same wiring and store capability as a claim);
     * - the stored scope is not null, usable, and equals the provider's `scopeKeyForTask()` for that user and the row's task
     *   (the key the bundle itself gives that user's entry, e.g. after a claim re-scoped it);
     *   and is one of that user's `scopesFor()` (audit ZHZ);
     * - `$targetScope` is not null, usable and differs from the stored one, and the provider's lookup
     *   ({@see TimesheetScopeLookupInterface}, required: without it no release re-scope) does not know it as a scope: a release
     *   only goes back to a bare import key (the board's tenant key the host imported the person under), never into another
     *   real tenant. The host vouches that the key is that board's import key, as for the scope of any person row it imports.
     */
    private function isReleaseRescopable(UserInterface $fromUser, string $taskId, ?string $boardId, ?string $storedScope, ?string $targetScope): bool
    {
        $lookup = Ports::scopeLookup($this->scopeProvider);
        if (!$this->canRescope() || !$lookup instanceof TimesheetScopeLookupInterface || $storedScope === null || $targetScope === null
            || $targetScope === $storedScope || !ScopeKeys::isUsable($storedScope) || !ScopeKeys::isUsable($targetScope)) {
            return false;
        }

        return $this->scopeProvider?->scopeKeyForTask($fromUser, $taskId, $boardId) === $storedScope
            && in_array($storedScope, $this->tenantsOf($fromUser) ?? [], true)
            && !$lookup->scope($targetScope) instanceof TimesheetScope;
    }

    /**
     * Since 2.11.0: the guard's period-lock rule for the person's row a release creates, in `$scopeKey` (a person has no
     * timesheet of their own, so only a deleted user's reference — never a person target — or an unidentified row is
     * blocked by it).
     */
    private function isPersonRowLocked(?ImportedTimeEntryPerson $person, ?string $scopeKey, DateTimeImmutable $startedAt): bool
    {
        $guard = $this->periodLockGuard;

        return $person instanceof ImportedTimeEntryPerson && $guard instanceof PeriodLockGuard && $guard->isEnabled()
            && $guard->isRowBlocked(null, $person->ref, $scopeKey, $startedAt);
    }

    /**
     * Since 1.16 (audit HM-M1): the tenants a user belongs to, by the scope provider; null without one, when the host vouches
     * for the scope it passes. A provider's task answer says where the task is, not whether this user is there.
     *
     * @return list<string>|null
     */
    private function tenantsOf(UserInterface $user): ?array
    {
        return $this->scopeProvider instanceof TimesheetScopeProviderInterface
            ? array_map(static fn (TimesheetScope $scope): string => $scope->key, $this->scopeProvider->scopesFor($user))
            : null;
    }

    /**
     * Since 1.16: whether the period lock keeps a row where it is, for its current owner in its stored scope or for the new
     * user in the scope it lands in (since 2.11.0 the provider's key when the row is re-scoped, else the same scope).
     */
    private function isMoveLocked(?string $fromUserId, ?string $fromRef, ?string $toUserId, ?string $scopeKey, ?string $targetScope, DateTimeImmutable $startedAt): bool
    {
        $guard = $this->periodLockGuard;
        if (!$guard instanceof PeriodLockGuard || !$guard->isEnabled()) {
            return false;
        }

        return $guard->isMoveBlocked($fromUserId, $fromRef, $scopeKey, $startedAt)
            || ($toUserId !== null && $guard->isMoveBlocked($toUserId, null, $targetScope, $startedAt));
    }

    private function removeScope(ImportedTimeEntryScope $scope, ?string $actorId): int
    {
        $guard  = $this->periodLockGuard?->isEnabled() === true ? $this->periodLockGuard : null;
        $voided = $this->keepVoided;
        if ($guard instanceof PeriodLockGuard || $voided) {
            if (!$this->repository instanceof FilteredImportedTimeEntryStoreInterface) {
                throw new LogicException('With timesheets or imports.voidable on, removing imported entries requires a repository implementing FilteredImportedTimeEntryStoreInterface.');
            }
            // Since 2.9.0 (TT-VOID-IMPORTED): with imports.voidable on, a voided entry is kept (counted as kept).
            // @igor-ignore - I/O delegate (repository / writer call); no worker state.
            $removal = $this->repository->removeImportedWhere(
                $scope,
                static fn (array $row): bool => ($voided && ($row['voided'] ?? false) === true)
                    || ($guard instanceof PeriodLockGuard && $guard->isRowBlocked($row['userId'], $row['personRef'], $row['scopeKey'], $row['startedAt'])),
            );
        } else {
            // @igor-ignore - I/O delegate (repository / writer call); no worker state.
            $removal = $this->repository->removeImported($scope);
        }
        if ($removal->count > 0 || $removal->kept > 0) {
            $this->eventDispatcher?->dispatch(new TimeEntriesRemovedEvent($scope->externalSource, $scope->kind, $removal, $actorId), TimeTrackEvents::TIME_ENTRIES_REMOVED);
            $this->logger->info('TimeTrack imported entries removed.', ['bundle' => 'nowo_time_track', 'scope' => $scope->kind, 'count' => $removal->count, 'kept' => $removal->kept, 'has_actor' => $actorId !== null]);
        }

        return $removal->count;
    }

    /**
     * What an upsert may do to a stored entry, compared case-sensitively in PHP (a MySQL collation may not be). An entry
     * with a user only takes that user. An ownerless entry takes its own person, or a claim naming its reference in exactly its
     * scope (no scope on the row means no scope on the claim, so a claim cannot cross tenants). An entry of a deleted user, or with no identity, or anonymised, is frozen for a sync: `Unchanged`, so one row
     * does not stop a batch and nobody can rewrite those hours. Since 2.11.0 a claim whose scope differs only because the
     * provider keys the claimant elsewhere is a re-scope ({@see self::isRescopable()}).
     *
     * @throws ImportedEntryOwnerMismatchException
     */
    private function transition(TimeEntry $entry, ImportedTimeEntryClaim|ImportedTimeEntryPerson|UserInterface $owner, ?UserInterface $user, ?string $scopeKey, string $externalId): string
    {
        if ($entry->isAnonymised()) {
            return self::TRANSITION_FROZEN;
        }
        $current = $entry->getUser();
        if ($current !== null) {
            if ($current instanceof UserInterface && $user instanceof UserInterface && UserIdResolver::getId($current) === UserIdResolver::getId($user)) {
                return self::TRANSITION_KEEP;
            }

            throw new ImportedEntryOwnerMismatchException($externalId);
        }
        $personRef = $entry->getPersonRef();
        if ($personRef === null) {
            return self::TRANSITION_FROZEN;
        }
        $storedScope = $entry->getScopeKey();
        $formerUser  = $entry->getFormerUserId();
        if ($owner instanceof ImportedTimeEntryPerson) {
            if ($formerUser !== null) {
                return self::TRANSITION_FROZEN;
            }
            if ($personRef !== $owner->ref || ($storedScope !== null && $storedScope !== $owner->scopeKey)) {
                throw new ImportedEntryOwnerMismatchException($externalId);
            }

            return self::TRANSITION_KEEP;
        }
        if (!$owner instanceof ImportedTimeEntryClaim || $owner->personRef !== $personRef
            || ($formerUser !== null && $formerUser !== UserIdResolver::getId($owner->user))) {
            throw new ImportedEntryOwnerMismatchException($externalId);
        }
        $rescope = $storedScope !== $scopeKey;
        if ($rescope && !$this->isRescopable($owner->user, $formerUser, $storedScope, $owner->scopeKey, $scopeKey, $owner->allowedTargetScopes)) {
            throw new ImportedEntryOwnerMismatchException($externalId);
        }

        // Audit HM-M1: the provider's task answer says where the task is, not whether this user is there. Since 2.11.0 a
        // re-scoped entry lands in the provider's key ($scopeKey), so that key must be one of the claimant's tenants.
        $tenants = $this->tenantsOf($owner->user);
        if ($tenants !== null && !in_array($rescope ? $scopeKey : $storedScope, $tenants, true)) {
            throw new ImportedEntryOwnerMismatchException($externalId);
        }

        return $rescope ? self::TRANSITION_RESCOPE : self::TRANSITION_CLAIM;
    }

    /**
     * Since 2.11.0 (TT-CLAIM-RESCOPE): whether a claim may move an ownerless person's entry from its stored scope to
     * `$targetScope`. Every comparison is PHP `===` (byte for byte, never a collation):
     *
     * - re-scoping is on ({@see self::canRescope()}: bundle wiring with a scope provider, a store that locks);
     * - the entry is a person's, not a deleted user's (`$formerUser` null);
     * - the stored scope is not null and equals `$vouchedScope`, the scope the host itself gives in the claim
     *   ({@see ImportedTimeEntryClaim::$scopeKey}) — the scope it stored the person's rows under at import, for the same
     *   board's tenant. An entry with no scope, or another tenant's, never qualifies;
     * - `$targetScope` is not null, usable, and differs from the stored one. With the provider on it is the provider's
     *   answer for the claimant and the task (the claim's scope is used only when the provider has none, and then it equals
     *   the stored scope, so this method is never reached). The caller checks it is one of the claimant's tenants;
     * - (audit ZHZ-M1, Beacon D4, fail closed) `$targetScope` is in `$allowedTargetScopes`, the scopes the host allows for this
     *   claimant (null or empty: never). The provider may key a claimant outside the board's tenant elsewhere (a personal
     *   fallback): only the host knows which targets that board's hours may go to;
     * - (audit ZHZ-M1) when the provider's lookup knows the stored scope as a real scope, the 2.10 rule also holds: it is one
     *   of the claimant's `scopesFor()`. A bare import key (unknown to the lookup) relies on the claim's vouching.
     *
     * @param list<string>|null $allowedTargetScopes
     */
    private function isRescopable(UserInterface $claimant, ?string $formerUser, ?string $storedScope, ?string $vouchedScope, ?string $targetScope, ?array $allowedTargetScopes): bool
    {
        if (!$this->canRescope() || $formerUser !== null || $storedScope === null || $storedScope !== $vouchedScope
            || $targetScope === null || $targetScope === $storedScope || !ScopeKeys::isUsable($targetScope)
            || $allowedTargetScopes === null || !in_array($targetScope, $allowedTargetScopes, true)) {
            return false;
        }

        return !Ports::scopeLookup($this->scopeProvider)?->scope($storedScope) instanceof TimesheetScope
            || in_array($storedScope, $this->tenantsOf($claimant) ?? [], true);
    }

    /**
     * Since 1.15: the person as stored: reference pattern, name on one line and cut to 255 (blank = none).
     *
     * @throws InvalidImportedTimeEntryException
     */
    private function validatePerson(ImportedTimeEntryPerson $person): ImportedTimeEntryPerson
    {
        if (preg_match(ImportedTimeEntryPerson::REF_PATTERN, $person->ref) !== 1 || str_starts_with(strtolower($person->ref), TimeEntry::USER_REF_PREFIX)) {
            throw new InvalidImportedTimeEntryException('person.ref', 'pattern');
        }
        if ($person->name !== null && !mb_check_encoding($person->name, 'UTF-8')) {
            throw new InvalidImportedTimeEntryException('person.name', 'encoding');
        }
        if ($person->scopeKey !== null && strlen($person->scopeKey) > ImportedTimeEntryPerson::MAX_SCOPE_KEY_LENGTH) {
            throw new InvalidImportedTimeEntryException('person.scopeKey', 'length');
        }
        if ($person->scopeKey !== null && !ScopeKeys::isUsable($person->scopeKey)) {
            // Since 1.24.1 (REQ-SEC-006): no edge space, other blank, control, format or invisible character.
            throw new InvalidImportedTimeEntryException('person.scopeKey', 'pattern');
        }

        return new ImportedTimeEntryPerson($person->ref, ImportedTimeEntryPerson::cleanName($person->name), $person->scopeKey);
    }

    private function checkSource(string $externalSource): string
    {
        if (preg_match(self::SOURCE_PATTERN, $externalSource) !== 1) {
            throw new InvalidImportedTimeEntryException('externalSource', 'pattern');
        }

        return $externalSource;
    }
}
