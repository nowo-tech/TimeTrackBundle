<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;

/**
 * Since 2.5.0: the append-only store of entry revisions (corrections, voids, unvoids). Rows are added and read, never
 * changed or removed; only personal-data erasure clears their actor.
 */
interface TimeEntryRevisionRepositoryInterface
{
    /**
     * Persists a new row (flushed by the surrounding unit, with the entry).
     */
    public function append(TimeEntryRevision $revision): void;

    /**
     * The highest `seq` of the entry's revisions (0 when it has none). Read inside the owner's unit.
     */
    public function lastSeq(string $entryId): int;

    /**
     * The entry's revisions in timeline order.
     *
     * @return list<TimeEntryRevision>
     */
    public function forEntry(string $entryId): array;
}
