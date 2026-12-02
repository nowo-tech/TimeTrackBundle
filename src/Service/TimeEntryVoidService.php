<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\TimeTrackBundle\Access\ExactTimeEntryLookup;
use Nowo\TimeTrackBundle\Entity\ActiveTimer;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Enum\EntryChangeChannel;
use Nowo\TimeTrackBundle\Enum\EntryRevisionKind;
use Nowo\TimeTrackBundle\Enum\TimeEntryChangeKind;
use Nowo\TimeTrackBundle\Enum\WriteKind;
use Nowo\TimeTrackBundle\Event\TimeEntryUnvoidedEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryVoidedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\PeriodWriteRefusedException;
use Nowo\TimeTrackBundle\Exception\TimeEntryVoidRefusedException;
use Nowo\TimeTrackBundle\Integration\ServiceAccountPolicyInterface;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Repository\ActiveTimerRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\ImportedTimeEntryVoidStoreInterface;
use Nowo\TimeTrackBundle\Repository\LockingFindableTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRevisionRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\UserSerialisedTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Revision\EntryChangeSet;
use Nowo\TimeTrackBundle\Support\EntryOverlap;
use Nowo\TimeTrackBundle\Support\NoteSanitizer;
use Nowo\TimeTrackBundle\Support\StorageTime;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function is_string;
use function mb_strlen;

/**
 * Since 2.5.0 (desktop client request UXA-20, "Discard" of a too-short timer entry; owner rule: tracked time is never
 * deleted): voids and unvoids a live entry. A voided entry stays in the data, in lists and in exports (with its state),
 * and is excluded from every total; unvoiding makes it count again. Each change is marked on the entry (`voided_at`,
 * `voided_by`, `void_reason`), stored as an immutable revision row (`time_track_entry_revisions`, the same timeline as
 * corrections) and dispatched as {@see TimeEntryVoidedEvent} / {@see TimeEntryUnvoidedEvent}.
 *
 * The rules are those of every other write of an existing entry: an imported entry is refused (`read_only`), an
 * anonymised or ownerless one too (`anonymised`), the edit grant ({@see TeamAccessGuard::isEditGranted()}) may refuse it
 * (`forbidden`), then the period lock ({@see WriteKind::Edit}) refuses an entry of a locked, approved or submitted
 * period with {@see PeriodWriteRefusedException} (409): a void never re-opens an approval. Unvoiding checks the overlap
 * with the owner's other counting entries and running timer again (`overlap`; not for a service account). On the owner
 * path the id of the caller's running timer is `timer_running` (stop it first, then void the entry the stop returned).
 *
 * Concurrency (REQ-RUNTIME-003): one unit under the owner's write lock; the entry re-read with a row lock and checked
 * again, the period lock and the overlap read under a shared lock. A lock wait is {@see TransientStorageFailure} with
 * nothing written (409 + `CONFLICT_001` + `Retry-After` on a bundle route); the entity manager is never cleared, reset
 * or closed. Events after the unit; a listener that throws is logged and undoes nothing. Stateless (FrankenPHP worker
 * mode, kernel reset false): the correlation id is asked of its provider on every call, never kept.
 */
final readonly class TimeEntryVoidService
{
    private ClockInterface $clock;

    private LoggerInterface $logger;

    /**
     * Receives the stores, the access guard, the period lock, the dispatcher and the correlation id provider.
     */
    public function __construct(
        private TimeEntryRepositoryInterface $entries,
        private ActiveTimerRepositoryInterface $timers,
        private TimeEntryRevisionRepositoryInterface $revisions,
        private TeamAccessGuard $accessGuard,
        private ?PeriodLockGuard $periodLockGuard = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?CorrelationIdProviderInterface $correlation = null,
        private ?ServiceAccountPolicyInterface $serviceAccounts = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
        private bool $importsVoidable = false,
    ) {
        $this->clock  = $clock ?? new NativeClock();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * The client API path: voids one of the owner's **own** entries. Another user's entry and an unknown id are the same
     * `not_found`; the id of the owner's running timer is `timer_running`.
     *
     * @throws TimeEntryVoidRefusedException
     * @throws PeriodWriteRefusedException When the entry's period is locked, approved or submitted
     */
    public function voidOwn(UserInterface $owner, string $entryId, EntryChangeChannel $channel, ?string $reason = null): TimeEntry
    {
        return $this->change($owner, $this->own($owner, $entryId), true, $channel, $reason);
    }

    /**
     * The client API path of {@see self::unvoid()}: one of the owner's own entries.
     *
     * @throws TimeEntryVoidRefusedException
     * @throws PeriodWriteRefusedException When the entry's period is locked, approved or submitted
     */
    public function unvoidOwn(UserInterface $owner, string $entryId, EntryChangeChannel $channel, ?string $reason = null): TimeEntry
    {
        return $this->change($owner, $this->own($owner, $entryId), false, $channel, $reason);
    }

    /**
     * Voids the entry as the actor (its owner, a manager with `security.manager_can_edit_entries`, an admin role, or
     * whoever an `edit` access-check listener grants).
     *
     * @throws TimeEntryVoidRefusedException
     * @throws PeriodWriteRefusedException When the entry's period is locked, approved or submitted
     */
    public function void(UserInterface $actor, TimeEntry $entry, EntryChangeChannel $channel = EntryChangeChannel::Web, ?string $reason = null): TimeEntry
    {
        return $this->change($actor, $entry, true, $channel, $reason);
    }

    /**
     * Makes a voided entry count again, as the actor (same grant as {@see self::void()}).
     *
     * @throws TimeEntryVoidRefusedException
     * @throws PeriodWriteRefusedException When the entry's period is locked, approved or submitted
     */
    public function unvoid(UserInterface $actor, TimeEntry $entry, EntryChangeChannel $channel = EntryChangeChannel::Web, ?string $reason = null): TimeEntry
    {
        return $this->change($actor, $entry, false, $channel, $reason);
    }

    /**
     * The cleaned reason (blank = none).
     */
    public static function cleanReason(?string $reason): ?string
    {
        return $reason === null ? null : NoteSanitizer::cleanAndCut($reason);
    }

    /**
     * Whether a reason is acceptable: null, or at most {@see TimeEntryRevision::REASON_MAX_LENGTH} characters after
     * cleaning.
     */
    public static function isValidReason(mixed $reason): bool
    {
        return $reason === null || (is_string($reason) && mb_strlen(NoteSanitizer::clean($reason)) <= TimeEntryRevision::REASON_MAX_LENGTH);
    }

    /**
     * The owner's own entry with this exact id.
     *
     * @throws TimeEntryVoidRefusedException `not_found` or `timer_running`
     */
    private function own(UserInterface $owner, string $entryId): TimeEntry
    {
        $ownerId = UserIdResolver::getId($owner);
        $entry   = ExactTimeEntryLookup::find($this->entries, $entryId);
        if ($entry instanceof TimeEntry && $entry->getUserId() === $ownerId) {
            return $entry;
        }
        // A running timer has no entry yet: tell its owner how to discard it, never anyone else.
        $timer = $this->timers->findByUserId($ownerId);
        if ($timer instanceof ActiveTimer && $timer->getId() === $entryId) {
            throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::TIMER_RUNNING);
        }

        throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::NOT_FOUND);
    }

    /**
     * @throws InvalidArgumentException When the reason is longer than 255 characters
     * @throws TimeEntryVoidRefusedException
     * @throws PeriodWriteRefusedException
     */
    private function change(UserInterface $actor, TimeEntry $entry, bool $void, EntryChangeChannel $channel, ?string $reason): TimeEntry
    {
        if (!self::isValidReason($reason)) {
            throw new InvalidArgumentException('A void reason is at most 255 characters.');
        }
        $imported = $entry->isReadOnly();
        if ($imported && !$this->importsVoidable) {
            throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::READ_ONLY);
        }
        $owner     = $entry->getUser();
        $personRef = $imported && $owner === null ? $entry->getPersonRef() : null;
        // Since 2.9.0 an ownerless imported entry of a person (not anonymised) may be voided too.
        if ($entry->isAnonymised() || (!$owner instanceof UserInterface && $personRef === null)) {
            throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::ANONYMISED);
        }
        // Since 2.6.0 the `edit` check says which change it guards; since 2.9.0 an imported entry asks `void_imported`.
        $granted = $imported
            ? $this->accessGuard->canVoidImportedEntry($actor, $entry, $void)
            : $this->accessGuard->isEditGranted($actor, $entry, $void ? TimeEntryChangeKind::Void : TimeEntryChangeKind::Unvoid);
        if (!$granted) {
            $this->logger->info('TimeTrack entry void refused.', ['bundle' => 'time_track', 'action' => $void ? 'entry_void' : 'entry_unvoid', 'reason' => TimeEntryVoidRefusedException::FORBIDDEN, 'imported' => $imported]);

            throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::FORBIDDEN);
        }
        $store = $this->entries;
        if (!$store instanceof LockingFindableTimeEntryRepositoryInterface || (!$owner instanceof UserInterface && !$store instanceof ImportedTimeEntryVoidStoreInterface)) {
            throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::NOT_FOUND);
        }

        $ownerId       = $owner instanceof UserInterface ? UserIdResolver::getId($owner) : null;
        $actorId       = UserIdResolver::getId($actor);
        $entryId       = $entry->getId();
        $reason        = self::cleanReason($reason);
        $now           = StorageTime::normalize($this->clock->now());
        $correlationId = $this->correlation?->current()?->value;
        // @igor-ignore - Request-scoped closure passed to a per-request call; nothing is stored on the service.
        $operation = function () use ($store, $owner, $ownerId, $personRef, $imported, $actorId, $entryId, $void, $channel, $reason, $now, $correlationId): TimeEntry {
            $current = $this->reread($store, $entryId, $ownerId, $personRef, $imported);
            if ($void === $current->isVoided()) {
                throw new TimeEntryVoidRefusedException($void ? TimeEntryVoidRefusedException::ALREADY_VOIDED : TimeEntryVoidRefusedException::NOT_VOIDED);
            }
            if ($owner instanceof UserInterface) {
                $this->periodLockGuard?->assertWritable($owner, $current->getScopeKey(), $current->getStartedAt(), WriteKind::Edit, true);
            } elseif ($this->periodLockGuard?->isEntryWritable($current) === false) {
                // Since 2.9.0: an ownerless imported entry is judged as the writer judges it (no owner to name in a 409).
                throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::PERIOD_LOCKED);
            }
            // An imported entry never counts for overlaps (only live entries do), so unvoiding one checks none.
            if (!$void && !$imported && !($this->serviceAccounts?->isServiceAccount(TimeTrackUserRefs::fromUser($owner)) ?? false) && EntryOverlap::exists($this->entries, $this->timers, (string) $ownerId, $current->getStartedAt(), $current->getEndedAt(), $entryId)) {
                throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::OVERLAP);
            }
            $void ? $current->void($now, $actorId, $reason, $imported) : $current->unvoid();
            // @igor-ignore - I/O delegate (a row persisted in the store, flushed by this unit); no worker state.
            $this->revisions->append(new TimeEntryRevision($current, $this->revisions->lastSeq($entryId) + 1, $void ? EntryRevisionKind::Voided : EntryRevisionKind::Unvoided, EntryChangeSet::voided($void), $actorId, $channel, $now, $reason, $correlationId));
            $this->entries->save($current);

            return $current;
        };
        try {
            // An ownerless entry reaches this line only with a store implementing ImportedTimeEntryVoidStoreInterface.
            $current = $owner instanceof UserInterface
                ? ($store instanceof UserSerialisedTimeEntryRepositoryInterface ? $store->inUserTransaction($owner, $operation) : $operation())
                : ($store instanceof ImportedTimeEntryVoidStoreInterface ? $store->inEntryTransaction($operation) : $operation());
        } catch (UniqueConstraintViolationException $race) {
            // Audit ZEL-TT-I2: two writers took the same revision `seq` (a store without the owner's serialisation):
            // nothing was written, the request may be retried (409 + CONFLICT_001 + Retry-After).
            throw TransientStorageFailure::fromPrevious($race, 1);
        }

        try {
            $event = $void ? TimeEntryVoidedEvent::class : TimeEntryUnvoidedEvent::class;
            $this->eventDispatcher?->dispatch(
                new $event($entryId, $ownerId ?? '', $actorId, EntryChangeSet::voided($void), $channel->value, $reason, $correlationId, $now, $current->getStartedAt(), $current->getEndedAt(), $current->getDurationSeconds(), $current->taskIdOrNull(), $personRef, $current->getExternalSource()),
                $void ? TimeTrackEvents::TIME_ENTRY_VOIDED : TimeTrackEvents::TIME_ENTRY_UNVOIDED,
            );
        } catch (Throwable $exception) {
            $this->logger->warning('TimeTrack entry void listener failed.', ['bundle' => 'time_track', 'action' => $void ? 'entry_void' : 'entry_unvoid', 'exception' => $exception::class]);
        }
        $this->logger->info($void ? 'TimeTrack entry voided.' : 'TimeTrack entry unvoided.', ['bundle' => 'time_track', 'action' => $void ? 'entry_void' : 'entry_unvoid', 'channel' => $channel->value, 'imported' => $imported]);

        return $current;
    }

    /**
     * The entry as the store has it now, under a row lock, checked again: still there, not anonymised and the same owner
     * (an anonymised entry has no owner; since 2.9.0 an ownerless imported entry keeps its person).
     *
     * @throws TimeEntryVoidRefusedException
     */
    private function reread(LockingFindableTimeEntryRepositoryInterface $store, string $entryId, ?string $ownerId, ?string $personRef, bool $imported): TimeEntry
    {
        $current = $store->findForUpdate($entryId);
        if (!$current instanceof TimeEntry || $current->getUserId() !== $ownerId || ($ownerId === null && $current->getPersonRef() !== $personRef)) {
            throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::NOT_FOUND);
        }
        if ($current->isReadOnly() !== $imported) {
            throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::READ_ONLY);
        }
        if ($current->isAnonymised()) {
            throw new TimeEntryVoidRefusedException(TimeEntryVoidRefusedException::ANONYMISED);
        }

        return $current;
    }
}
