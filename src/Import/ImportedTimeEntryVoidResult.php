<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Import;

use Nowo\TimeTrackBundle\Service\ImportedTimeEntryVoidService;

/**
 * Since 2.9.0 (TT-VOID-IMPORTED): what one batch of a bulk void or unvoid ({@see ImportedTimeEntryVoidService}) did.
 * Value object.
 */
final readonly class ImportedTimeEntryVoidResult
{
    /**
     * @param int $changed Entries voided (or unvoided) by this batch
     * @param int $skipped Entries of this batch left as they were: already voided (or not voided), anonymised or of a
     *                     locked or submitted period
     * @param string|null $nextCursor The signed cursor of the next batch (null = the criteria has no more entries)
     * @param bool $unvoided Whether the batch unvoided (false = voided)
     */
    public function __construct(
        public int $changed,
        public int $skipped,
        public ?string $nextCursor,
        public bool $unvoided = false,
    ) {
    }

    /**
     * Whether the whole criteria was handled (no next batch).
     */
    public function isDone(): bool
    {
        return $this->nextCursor === null;
    }
}
