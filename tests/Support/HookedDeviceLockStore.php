<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Support;

use Closure;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Repository\ClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Repository\LockingDeviceClientTokenRepositoryInterface;

use function count;

/**
 * Since 2.14.0 (audit ZOD-v-L2): a token store with the device-scoped locking read whose first locking read returns what
 * it read and then runs a hook (a token committed by another request after that read's snapshot, as on PostgreSQL READ
 * COMMITTED). It records the sessions each locking read returned and delegates everything to the Doctrine store.
 */
final class HookedDeviceLockStore implements ClientTokenRepositoryInterface, LockingDeviceClientTokenRepositoryInterface
{
    /** Runs once, after the first locking read of a device. */
    public ?Closure $afterFirstLock = null;

    /** @var list<int> How many sessions each locking read of a device returned. */
    public array $lockedReads = [];

    public function __construct(private readonly DoctrineOrmClientTokenRepository $inner)
    {
    }

    public function save(ClientToken $token): void
    {
        $this->inner->save($token);
    }

    public function remove(ClientToken $token): void
    {
        $this->inner->remove($token);
    }

    public function findValidByTokenHash(string $tokenHash): ?ClientToken
    {
        return $this->inner->findValidByTokenHash($tokenHash);
    }

    public function purgeExpired(): int
    {
        return $this->inner->purgeExpired();
    }

    public function inTransaction(callable $unit): mixed
    {
        return $this->inner->inTransaction($unit);
    }

    public function lockById(string $tokenId): ?ClientToken
    {
        return $this->inner->lockById($tokenId);
    }

    public function lockRowById(string $tokenId): bool
    {
        return $this->inner->lockRowById($tokenId);
    }

    public function findSessionsByCredentialId(string $credentialId): array
    {
        return $this->inner->findSessionsByCredentialId($credentialId);
    }

    public function findDeviceSessions(string $ownerId, string $deviceKey): array
    {
        return $this->inner->findDeviceSessions($ownerId, $deviceKey);
    }

    public function lockDeviceSessions(string $ownerId, string $deviceKey): array
    {
        $sessions             = $this->inner->lockDeviceSessions($ownerId, $deviceKey);
        $this->lockedReads[]  = count($sessions);
        $hook                 = $this->afterFirstLock;
        $this->afterFirstLock = null;
        if ($hook instanceof Closure) {
            $hook();
        }

        return $sessions;
    }

    public function removeByIds(array $tokenIds): int
    {
        return $this->inner->removeByIds($tokenIds);
    }

    public function countByCredentialId(string $credentialId): int
    {
        return $this->inner->countByCredentialId($credentialId);
    }
}
