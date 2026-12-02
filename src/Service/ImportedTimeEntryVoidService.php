<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Service;

use InvalidArgumentException;
use LogicException;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Enum\EntryChangeChannel;
use Nowo\TimeTrackBundle\Enum\EntryRevisionKind;
use Nowo\TimeTrackBundle\Event\ImportedTimeEntriesVoidAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\ImportedTimeEntriesVoidedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\TimeEntryVoidRefusedException;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryCriteria;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryVoidResult;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Repository\ImportedTimeEntryVoidStoreInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRevisionRepositoryInterface;
use Nowo\TimeTrackBundle\Revision\EntryChangeSet;
use Nowo\TimeTrackBundle\Support\StorageTime;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function base64_decode;
use function base64_encode;
use function count;
use function explode;
use function hash_equals;
use function hash_hmac;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function rtrim;
use function strlen;
use function strtr;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.9.0 (TT-VOID-IMPORTED, `imports.voidable`): voids or unvoids every imported entry of a criteria
 * ({@see ImportedTimeEntryCriteria}: one external source, optionally one task, one owner or one person) in batches. Nothing
 * is deleted: a voided entry stays listed and exported, with who, when and why, and counts in no total.
 *
 * **Denied by default** (audit ZHK-L3): each call first dispatches {@see ImportedTimeEntriesVoidAccessCheckEvent}
 * (`nowo_time_track.time_entries.imported_void_access_check`: the actor, the criteria, the direction) and is refused with
 * {@see TimeEntryVoidRefusedException::FORBIDDEN} (nothing read, nothing written) unless a host listener grants it (e.g.
 * "manager of this task / board / person in this tenant"). Narrow the criteria to the actor's tenant with its `scopeKey`.
 * No grant is asked per entry, unlike {@see TimeEntryVoidService::void()} (the `void_imported` access check). Then it
 * refuses only what no actor may change: anonymised entries (and ownerless ones without a person), entries of a locked or
 * submitted period, and entries already in the target state — all skipped and counted, never an error.
 *
 * Batches: one call handles one batch of at most `$batchSize` entries read by keyset (entry id), in one transaction of the
 * store ({@see ImportedTimeEntryVoidStoreInterface}): the rows are locked and checked again before they change, every
 * change gets a revision row, and one {@see ImportedTimeEntriesVoidedEvent} with the counts is dispatched after the commit.
 * The result carries a signed cursor of the next batch (HMAC-SHA256 with the bundle's secret, bound to the criteria, the
 * direction and the actor): pass it back to resume, until it is null. A tampered cursor, or one issued for another
 * criteria, direction or actor, is refused. A lock wait or deadlock is {@see TransientStorageFailure} with nothing of the
 * batch written (retry the same cursor).
 *
 * Stateless (FrankenPHP worker mode, kernel reset false): the cursor is the only state, and the client holds it.
 */
final readonly class ImportedTimeEntryVoidService
{
    /** The default entries of one batch. */
    public const DEFAULT_BATCH = 100;

    /** The most entries of one batch. */
    public const MAX_BATCH = 500;

    /** The longest cursor accepted. */
    public const MAX_CURSOR_LENGTH = 512;

    private ClockInterface $clock;

    private LoggerInterface $logger;

    /**
     * @param string $secret The signing secret of the cursors (the kernel secret)
     * @param bool $enabled `imports.voidable` (false = every call is refused)
     */
    public function __construct(
        private TimeEntryRepositoryInterface $entries,
        private TimeEntryRevisionRepositoryInterface $revisions,
        #[SensitiveParameter]
        private string $secret,
        private bool $enabled = false,
        private ?PeriodLockGuard $periodLockGuard = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?CorrelationIdProviderInterface $correlation = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->clock  = $clock ?? new NativeClock();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Voids the next batch of the criteria's imported entries.
     *
     * @param string $reason Required (1 to 255 characters after cleaning)
     * @param int $batchSize Entries of this batch (1 to {@see self::MAX_BATCH})
     * @param string|null $cursor The `nextCursor` of the previous batch (null = the first batch)
     * @param EntryChangeChannel $channel Where the change came from (stored on the revision rows)
     *
     * @throws LogicException When `imports.voidable` is off, the store cannot do it or no secret is configured
     * @throws TimeEntryVoidRefusedException `forbidden` when no listener of {@see ImportedTimeEntriesVoidAccessCheckEvent} granted the call
     * @throws InvalidArgumentException When the reason is blank or too long, or the cursor is not valid for this call
     * @throws TransientStorageFailure When the storage failed transiently (nothing of the batch written; retry)
     */
    public function voidImported(UserInterface $actor, ImportedTimeEntryCriteria $criteria, string $reason, int $batchSize = self::DEFAULT_BATCH, ?string $cursor = null, EntryChangeChannel $channel = EntryChangeChannel::Web): ImportedTimeEntryVoidResult
    {
        return $this->run($actor, $criteria, $reason, $batchSize, $cursor, true, $channel);
    }

    /**
     * Unvoids (makes count again) the next batch of the criteria's voided imported entries; same rules as
     * {@see self::voidImported()} (the reason goes on the revision rows and the event).
     *
     * @throws LogicException When `imports.voidable` is off, the store cannot do it or no secret is configured
     * @throws TimeEntryVoidRefusedException `forbidden` when no listener of {@see ImportedTimeEntriesVoidAccessCheckEvent} granted the call
     * @throws InvalidArgumentException When the reason is blank or too long, or the cursor is not valid for this call
     * @throws TransientStorageFailure When the storage failed transiently (nothing of the batch written; retry)
     */
    public function unvoidImported(UserInterface $actor, ImportedTimeEntryCriteria $criteria, string $reason, int $batchSize = self::DEFAULT_BATCH, ?string $cursor = null, EntryChangeChannel $channel = EntryChangeChannel::Web): ImportedTimeEntryVoidResult
    {
        return $this->run($actor, $criteria, $reason, $batchSize, $cursor, false, $channel);
    }

    private function run(UserInterface $actor, ImportedTimeEntryCriteria $criteria, string $reason, int $batchSize, ?string $cursor, bool $void, EntryChangeChannel $channel): ImportedTimeEntryVoidResult
    {
        if (!$this->enabled) {
            throw new LogicException('TimeTrack: voiding imported entries is off (nowo_time_track.imports.voidable: false).');
        }
        $store = $this->entries;
        if (!$store instanceof ImportedTimeEntryVoidStoreInterface) {
            throw new LogicException('TimeTrack: voiding imported entries in bulk requires a store implementing ' . ImportedTimeEntryVoidStoreInterface::class . '.');
        }
        if ($this->secret === '') {
            throw new LogicException('TimeTrack: voiding imported entries in bulk needs a secret to sign its cursors (kernel.secret).');
        }
        $clean = TimeEntryVoidService::cleanReason($reason);
        if ($clean === null || !TimeEntryVoidService::isValidReason($reason)) {
            throw new InvalidArgumentException('A void reason is required, at most 255 characters.');
        }
        $actorId = UserIdResolver::getId($actor);
        // Audit ZHK-L3: deny by default, once per call, before anything is read.
        $check = new ImportedTimeEntriesVoidAccessCheckEvent(TimeTrackUserRefs::fromUser($actor), $actorId, $criteria, $void ? ImportedTimeEntriesVoidAccessCheckEvent::DIRECTION_VOID : ImportedTimeEntriesVoidAccessCheckEvent::DIRECTION_UNVOID);
        $this->eventDispatcher?->dispatch($check, TimeTrackEvents::IMPORTED_TIME_ENTRIES_VOID_ACCESS_CHECK);
        if (!$check->isGranted()) {
            $this->logger->info('TimeTrack bulk imported entries void refused.', ['bundle' => 'time_track', 'action' => $void ? 'imported_void' : 'imported_unvoid', 'scope' => $criteria->kind(), 'reason' => TimeEntryVoidRefusedException::FORBIDDEN]);

            throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::FORBIDDEN);
        }
        $afterId   = $cursor === null ? '' : $this->afterIdOf($cursor, $criteria, $void, $actorId);
        $batchSize = min(self::MAX_BATCH, max(1, $batchSize));
        $now       = StorageTime::normalize($this->clock->now());
        $corrId    = $this->correlation?->current()?->value;

        // @igor-ignore - Request-scoped closure passed to a per-request call; nothing is stored on the service.
        $unit = function () use ($store, $criteria, $afterId, $batchSize, $void, $actorId, $clean, $now, $channel, $corrId): array {
            $batch   = $store->lockImportedBatch($criteria, $afterId, $batchSize);
            $changed = 0;
            $skipped = 0;
            $seconds = [];
            foreach ($batch['entries'] as $entry) {
                if (!$this->isChangeable($entry, $void)) {
                    ++$skipped;
                    continue;
                }
                $void ? $entry->void($now, $actorId, $clean, true) : $entry->unvoid();
                // @igor-ignore - I/O delegate (a row persisted in the store, flushed by this unit); no worker state.
                $this->revisions->append(new TimeEntryRevision($entry, $this->revisions->lastSeq($entry->getId()) + 1, $void ? EntryRevisionKind::Voided : EntryRevisionKind::Unvoided, EntryChangeSet::voided($void), $actorId, $channel, $now, $clean, $corrId));
                $this->entries->save($entry);
                $task           = $entry->getTaskId();
                $seconds[$task] = ($seconds[$task] ?? 0) + $entry->getDurationSeconds();
                ++$changed;
            }

            return [$changed, $skipped, $seconds, $batch['lastId'], $batch['read']];
        };
        /** @var array{0: int, 1: int, 2: array<string, int>, 3: string|null, 4: int} $outcome */
        $outcome                                       = $store->inEntryTransaction($unit);
        [$changed, $skipped, $seconds, $lastId, $read] = $outcome;
        $next                                          = $read >= $batchSize && $lastId !== null ? $this->sign($lastId, $criteria, $void, $actorId) : null;

        if ($changed > 0) {
            try {
                $this->eventDispatcher?->dispatch(
                    new ImportedTimeEntriesVoidedEvent($criteria->externalSource, $criteria->kind(), $criteria->taskId, $criteria->ownerId, $criteria->personRef, $changed, $skipped, $seconds, $actorId, $clean, !$void, $corrId, $now),
                    $void ? TimeTrackEvents::TIME_ENTRIES_IMPORTED_VOIDED : TimeTrackEvents::TIME_ENTRIES_IMPORTED_UNVOIDED,
                );
            } catch (Throwable $exception) {
                $this->logger->warning('TimeTrack imported entries void listener failed.', ['bundle' => 'time_track', 'action' => $void ? 'imported_void' : 'imported_unvoid', 'exception' => $exception::class]);
            }
        }
        $this->logger->info($void ? 'TimeTrack imported entries voided.' : 'TimeTrack imported entries unvoided.', ['bundle' => 'time_track', 'action' => $void ? 'imported_void' : 'imported_unvoid', 'scope' => $criteria->kind(), 'count' => $changed, 'skipped' => $skipped, 'more' => $next !== null]);

        return new ImportedTimeEntryVoidResult($changed, $skipped, $next, !$void);
    }

    /**
     * Whether a locked entry may change: not anonymised, with an owner or a person, not already in the target state, and
     * (with timesheets on) not in a locked or submitted period.
     */
    private function isChangeable(TimeEntry $entry, bool $void): bool
    {
        if ($entry->isAnonymised() || ($entry->getUser() === null && $entry->getPersonRef() === null) || $entry->isVoided() === $void) {
            return false;
        }

        return !$this->periodLockGuard instanceof PeriodLockGuard || $this->periodLockGuard->isEntryWritable($entry);
    }

    /**
     * `<payload>.<mac>`, both base64url: the payload is `{"a": <last id read>}`, the MAC binds it to the criteria, the
     * direction and the actor.
     */
    private function sign(string $lastId, ImportedTimeEntryCriteria $criteria, bool $void, string $actorId): string
    {
        $payload = $this->base64Url(json_encode(['a' => $lastId], JSON_THROW_ON_ERROR));

        return $payload . '.' . $this->base64Url($this->mac($payload, $criteria, $void, $actorId));
    }

    /**
     * The last id read by the batch the cursor came from.
     *
     * @throws InvalidArgumentException When the cursor is malformed, tampered or issued for another call
     */
    private function afterIdOf(string $cursor, ImportedTimeEntryCriteria $criteria, bool $void, string $actorId): string
    {
        $parts = strlen($cursor) <= self::MAX_CURSOR_LENGTH ? explode('.', $cursor) : [];
        if (count($parts) !== 2 || !hash_equals($this->base64Url($this->mac($parts[0], $criteria, $void, $actorId)), $parts[1])) {
            throw new InvalidArgumentException('The cursor is not valid for this criteria.');
        }
        /** @var mixed $decoded */
        $decoded = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        $afterId = is_array($decoded) ? ($decoded['a'] ?? null) : null;
        if (!is_string($afterId) || $afterId === '') {
            throw new InvalidArgumentException('The cursor is not valid for this criteria.');
        }

        return $afterId;
    }

    private function mac(string $payload, ImportedTimeEntryCriteria $criteria, bool $void, string $actorId): string
    {
        return hash_hmac('sha256', "nowo_time_track/imported_void/v1\0" . ($void ? 'void' : 'unvoid') . "\0" . $actorId . "\0" . $criteria->fingerprint() . "\0" . $payload, $this->secret, true);
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
