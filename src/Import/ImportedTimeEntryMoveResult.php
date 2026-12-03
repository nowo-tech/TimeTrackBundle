<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Import;

/**
 * Since 1.16: what a move of imported entries between owners did. A move never deletes time.
 */
final readonly class ImportedTimeEntryMoveResult
{
    /**
     * @param int $moved entries now with the new owner
     * @param int $keptLocked entries that stayed: their period is locked or submitted, for the current owner or the new user
     * @param int $refusedScope entries that stayed: their scope is not exactly the target's, the rule of {@see ImportedTimeEntryClaim}
     * @param int $secondsMoved tracked seconds of the moved entries
     * @param int $rescoped Since 2.11.0 (TT-CLAIM-RESCOPE): of the moved entries, those whose scope changed: from the claim's
     *                      (the host's import scope) to the scope provider's key for the new user (`moveToUser()`), or from the
     *                      provider's key for the former user to the person's scope (`moveToPerson()`)
     * @param list<array{from: string, to: string, count: int}> $rescopedScopes Since 2.11.0: the scope changes, previous scope
     *                                                                          first, with the entries changed (per read batch)
     */
    public function __construct(
        public int $moved = 0,
        public int $keptLocked = 0,
        public int $refusedScope = 0,
        public int $secondsMoved = 0,
        public int $rescoped = 0,
        public array $rescopedScopes = [],
    ) {
    }

    /**
     * Both results added up (one move reads in batches).
     */
    public function merge(self $other): self
    {
        return new self($this->moved + $other->moved, $this->keptLocked + $other->keptLocked, $this->refusedScope + $other->refusedScope, $this->secondsMoved + $other->secondsMoved, $this->rescoped + $other->rescoped, [...$this->rescopedScopes, ...$other->rescopedScopes]);
    }
}
