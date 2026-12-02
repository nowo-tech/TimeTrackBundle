<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryCriteria;
use Nowo\TimeTrackBundle\Service\ImportedTimeEntryVoidService;
use Nowo\TimeTrackBundle\Service\TimeEntryVoidService;
use Nowo\TransactionContract\TransientStorageFailure;

/**
 * Since 2.9.0 (TT-VOID-IMPORTED): optional store capability that voiding imported entries needs — a unit of work that
 * is not one user's (an ownerless imported entry, a batch of {@see ImportedTimeEntryVoidService}) and the imported
 * entries of a criteria read by keyset and locked. Required by {@see TimeEntryVoidService} for an ownerless imported
 * entry and by {@see ImportedTimeEntryVoidService}; the Doctrine store implements it.
 */
interface ImportedTimeEntryVoidStoreInterface extends LockingFindableTimeEntryRepositoryInterface
{
    /**
     * Runs the operation in one transaction: committed when it returns, rolled back (and rethrown) when it throws. A lock
     * wait or deadlock surfaces as {@see TransientStorageFailure} with nothing committed.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function inEntryTransaction(callable $operation): mixed;

    /**
     * Inside the caller's transaction: the imported entries of the criteria whose id is after `$afterId`, at most
     * `$limit` ids read in id order, each locked (`SELECT … FOR UPDATE`) and checked again against the criteria byte for
     * byte once locked. `lastId` is the last id read (null when none was read) and `read` how many ids were read: fewer
     * than `$limit` means the criteria has no more entries.
     *
     * @return array{entries: list<TimeEntry>, lastId: string|null, read: int}
     */
    public function lockImportedBatch(ImportedTimeEntryCriteria $criteria, string $afterId, int $limit): array;
}
