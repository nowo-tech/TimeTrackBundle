<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter;

/**
 * Since 2.11.0 (TT-CLAIM-RESCOPE): optional store capability for {@see ImportedTimeEntryWriter}
 * to re-scope a person's entry a claim (upsert or `moveToUser()`) hands to a user. Without it a claim keeps the rule of
 * 2.10 (a scope that differs is a mismatch / refused). The Doctrine store implements it.
 */
interface ImportedTimeEntryRescopingOwnerRepositoryInterface extends ImportedTimeEntryOwnerRepositoryInterface
{
    /**
     * The entry with this id read again with a write lock (`SELECT … FOR UPDATE`) inside the caller's transaction, the
     * managed copy refreshed from that read; null (and no managed copy kept) when it is gone.
     */
    public function findForClaim(string $id): ?TimeEntry;

    /**
     * Gives these entries of a person with no user to the user and moves them from `$fromScopeKey` to `$toScopeKey`; returns
     * the entries changed. The caller holds them from {@see self::findForOwnerMove()} (locked, compared byte for byte); the
     * statement also requires no owner, the person reference and the old scope, so it never changes another row. The person
     * is cleared as in {@see self::applyOwnerMove()}. Loaded entries are detached.
     *
     * @param list<string> $entryIds
     */
    public function applyOwnerClaimRescoped(array $entryIds, string $fromPersonRef, object $toUser, string $fromScopeKey, string $toScopeKey): int;

    /**
     * The reverse of {@see self::applyOwnerClaimRescoped()}: gives these entries of the user to a person with no account and
     * moves them from `$fromScopeKey` (the scope provider's key for that user) to `$toScopeKey` (the person's scope, which the
     * caller vouches for); returns the entries changed. The caller holds them from {@see self::findForOwnerMove()}; the
     * statement also requires that owner, no person reference and the old scope. Loaded entries are detached.
     *
     * @param list<string> $entryIds
     */
    public function applyOwnerReleaseRescoped(array $entryIds, string $fromUserId, string $toPersonRef, ?string $toPersonName, string $fromScopeKey, string $toScopeKey): int;
}
