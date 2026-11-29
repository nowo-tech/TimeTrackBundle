<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Service;

use Nowo\TimeTrackBundle\Access\ExactTimeEntryLookup;
use Nowo\TimeTrackBundle\Entity\ActiveTimer;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\WriteKind;
use Nowo\TimeTrackBundle\Event\TimeEntryDeletedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\PeriodWriteRefusedException;
use Nowo\TimeTrackBundle\Exception\TimeEntryDeletionRefusedException;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Repository\ActiveTimerRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DeletableTimeEntryRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TimeEntryRepositoryInterface;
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

/**
 * Since 2.5.0 (desktop client request UXA-20, "Discard" of a too-short timer entry): deletes one live entry — the authorised,
 * audited path the client API (`DELETE entries/{id}`) and host code use instead of deleting the row.
 *
 * The rules are the ones of every other write of an existing entry ({@see TimeEntryBillableService}, the entry
 * correction): an imported entry is refused (`read_only`), an anonymised or ownerless one too (`anonymised`), then the
 * grant ({@see TeamAccessGuard::isDeleteGranted()}: the edit grant, then the `delete` access-check event) may refuse it
 * (`forbidden`), then the period lock ({@see PeriodLockGuard}, {@see WriteKind::Delete}) refuses an entry of a locked,
 * approved or submitted period with {@see PeriodWriteRefusedException} (409); no role or listener overrides the lock.
 * A running timer is not an entry: its id is refused with `timer_running` on the owner path (stop it first, then delete
 * the entry the stop returned).
 *
 * Concurrency (REQ-RUNTIME-003): one unit of the bundle's runner under the owner's write lock; inside it the entry is
 * re-read with a row lock and checked again (it may have been deleted, anonymised, replaced by an import or moved to
 * another owner meanwhile), then the period lock is read under a shared lock and the row is deleted. A lock wait surfaces
 * as {@see TransientStorageFailure} with nothing committed (409 + `CONFLICT_001` + `Retry-After` on a bundle route). The
 * entity manager is never cleared, reset or closed. {@see TimeEntryDeletedEvent} is dispatched after the unit; a listener
 * that throws is logged and does not undo the deletion. Logs carry the action only (REQ-OBS-001). Stateless: nothing is
 * kept between calls (FrankenPHP worker mode, kernel reset false).
 */
final readonly class TimeEntryDeletionService
{
    private ClockInterface $clock;

    private LoggerInterface $logger;

    /**
     * Receives the stores, the access guard, the period lock and the dispatcher of the audit event.
     */
    public function __construct(
        private TimeEntryRepositoryInterface $entries,
        private ActiveTimerRepositoryInterface $timers,
        private TeamAccessGuard $accessGuard,
        private ?PeriodLockGuard $periodLockGuard = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->clock  = $clock ?? new NativeClock();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * The client API path: deletes one of the owner's **own** entries. Another user's entry and an unknown id are the same
     * `not_found` (no existence oracle); the id of the owner's running timer is `timer_running`.
     *
     * @param string $via `api` or `host` (recorded on the audit event)
     *
     * @throws TimeEntryDeletionRefusedException `not_found`, `timer_running`, `read_only`, `anonymised` or `forbidden`
     * @throws PeriodWriteRefusedException When the entry's period is locked, approved or submitted
     * @throws TransientStorageFailure When the storage failed transiently (lock wait, deadlock): nothing was deleted, retry
     */
    public function deleteOwn(UserInterface $owner, string $entryId, string $via = 'api'): void
    {
        $ownerId = UserIdResolver::getId($owner);
        $entry   = ExactTimeEntryLookup::find($this->entries, $entryId);
        if (!$entry instanceof TimeEntry || $entry->getUserId() !== $ownerId) {
            // A running timer has no entry yet: tell its owner how to discard it, never anyone else.
            $timer = $this->timers->findByUserId($ownerId);
            if ($timer instanceof ActiveTimer && $timer->getId() === $entryId) {
                throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::TIMER_RUNNING);
            }

            throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::NOT_FOUND);
        }

        $this->delete($owner, $entry, $via);
    }

    /**
     * Deletes the entry as the actor (its owner, or whoever the grant lets delete it: a manager with
     * `security.manager_can_edit_entries`, an admin role, a granting `delete` listener).
     *
     * @param string $via `api` or `host` (recorded on the audit event)
     *
     * @throws TimeEntryDeletionRefusedException `not_found` (gone meanwhile, or a store that cannot delete), `read_only`,
     *                                           `anonymised` or `forbidden`
     * @throws PeriodWriteRefusedException When the entry's period is locked, approved or submitted
     * @throws TransientStorageFailure When the storage failed transiently: nothing was deleted, retry
     */
    public function delete(UserInterface $actor, TimeEntry $entry, string $via = 'host'): void
    {
        if ($entry->isReadOnly()) {
            throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::READ_ONLY);
        }
        $owner = $entry->getUser();
        if ($entry->isAnonymised() || !$owner instanceof UserInterface) {
            throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::ANONYMISED);
        }
        if (!$this->accessGuard->isDeleteGranted($actor, $entry)) {
            $this->logger->info('TimeTrack entry deletion refused.', ['bundle' => 'time_track', 'action' => 'entry_delete', 'reason' => TimeEntryDeletionRefusedException::FORBIDDEN]);

            throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::FORBIDDEN);
        }
        $store = $this->entries;
        if (!$store instanceof DeletableTimeEntryRepositoryInterface) {
            throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::NOT_FOUND);
        }

        $ownerId = UserIdResolver::getId($owner);
        $entryId = $entry->getId();
        // @igor-ignore - Request-scoped closure passed to a per-request call; nothing is stored on the service.
        $deleted = $store->inUserTransaction($owner, function () use ($store, $owner, $ownerId, $entryId): TimeEntry {
            $current = $this->reread($store, $entryId, $ownerId);
            $this->periodLockGuard?->assertWritable($owner, $current->getScopeKey(), $current->getStartedAt(), WriteKind::Delete, true);
            // A store that found no row to delete (the row is locked by this unit, so only another store's own rules).
            if (!$store->deleteLive($entryId)) {
                throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::NOT_FOUND);
            }

            return $current;
        });

        try {
            $this->eventDispatcher?->dispatch(new TimeEntryDeletedEvent(
                TimeTrackUserRefs::fromUser($owner),
                $entryId,
                $ownerId,
                UserIdResolver::getId($actor),
                $deleted->taskIdOrNull(),
                $deleted->getScopeKey(),
                $deleted->getStartedAt(),
                $deleted->getEndedAt(),
                $deleted->getDurationSeconds(),
                $deleted->getSource()->value,
                StorageTime::normalize($this->clock->now()),
                $via,
            ), TimeTrackEvents::TIME_ENTRY_DELETED);
        } catch (Throwable $exception) {
            $this->logger->warning('TimeTrack entry-deleted listener failed.', ['bundle' => 'time_track', 'action' => 'entry_delete', 'exception' => $exception::class]);
        }
        $this->logger->info('TimeTrack entry deleted.', ['bundle' => 'time_track', 'action' => 'entry_delete', 'via' => $via]);
    }

    /**
     * The entry as the store has it now, under a row lock, checked again: still there, still live, still the owner's.
     *
     * @throws TimeEntryDeletionRefusedException
     */
    private function reread(DeletableTimeEntryRepositoryInterface $store, string $entryId, string $ownerId): TimeEntry
    {
        $current = $store->findForUpdate($entryId);
        if (!$current instanceof TimeEntry) {
            throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::NOT_FOUND);
        }
        if ($current->isReadOnly()) {
            throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::READ_ONLY);
        }
        if ($current->isAnonymised() || $current->getUserId() === null) {
            throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::ANONYMISED);
        }
        if ($current->getUserId() !== $ownerId) {
            throw new TimeEntryDeletionRefusedException(TimeEntryDeletionRefusedException::NOT_FOUND);
        }

        return $current;
    }
}
