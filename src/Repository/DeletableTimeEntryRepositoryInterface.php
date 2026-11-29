<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Service\TimeEntryDeletionService;

/**
 * Since 2.5.0: optional store capability of {@see TimeEntryDeletionService} — delete one live entry by id inside the
 * owner's unit ({@see UserSerialisedTimeEntryRepositoryInterface}), after the entry was re-read with a row lock
 * ({@see LockingFindableTimeEntryRepositoryInterface}). The Doctrine store implements it; a store without it cannot
 * delete entries (the service answers `not_found`).
 */
interface DeletableTimeEntryRepositoryInterface extends LockingFindableTimeEntryRepositoryInterface, UserSerialisedTimeEntryRepositoryInterface
{
    /**
     * Deletes the live (not imported) entry with exactly this id, inside the caller's unit; true when a row was deleted.
     * Imported entries are never deleted here.
     */
    public function deleteLive(string $id): bool;
}
