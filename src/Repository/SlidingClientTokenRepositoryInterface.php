<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use DateTimeImmutable;

/**
 * Since 2.7.0: sliding expiry of a client session token. Kept apart from {@see ClientTokenRepositoryInterface} so host
 * decorators of that interface keep compiling; a store without it keeps the fixed expiry.
 */
interface SlidingClientTokenRepositoryInterface
{
    /**
     * Moves the expiry of the token forward to `$expiresAt` in one conditional statement: only while the row still
     * exists (a revoked token is deleted), has not expired at `$now`, and expires before `$expiresAt` (never shortened,
     * so parallel requests never lose a later expiry). Returns whether the row changed.
     */
    public function slideExpiry(string $tokenId, DateTimeImmutable $now, DateTimeImmutable $expiresAt): bool;
}
