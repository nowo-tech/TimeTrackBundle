<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryRemoval;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryScope;

/**
 * Since 1.23.0: framework-free twin of the 1.x `FilteredImportedTimeEntryRepositoryInterface` (REQ-ARCH-001 rule 3): bulk
 * removal of imported entries that keeps the rows a filter protects (the period lock). Required for bulk removals while
 * timesheets are on.
 */
interface FilteredImportedTimeEntryStoreInterface extends ImportedTimeEntryStoreInterface
{
    /**
     * Like {@see ImportedTimeEntryStoreInterface::removeImported()}, but a row for which `$keep` returns true is not
     * deleted (nor counted). `userId` is null for an ownerless entry, and the row has its `personRef`.
     *
     * Since 2.9.0 (TT-VOID-IMPORTED) the row also carries `voided` (whether the entry is voided): with `imports.voidable` on,
     * the writer keeps voided rows, so a store that leaves it out deletes them. A store should also delete a row read not
     * voided only while it is still not voided (a void committed meanwhile wins), as the Doctrine store does.
     *
     * @param callable(array{id: string, userId: string|null, personRef: string|null, scopeKey: string|null, startedAt: DateTimeImmutable, voided?: bool}): bool $keep
     */
    public function removeImportedWhere(ImportedTimeEntryScope $scope, callable $keep, int $batchSize = 500): ImportedTimeEntryRemoval;
}
