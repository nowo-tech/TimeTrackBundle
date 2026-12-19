<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Support;

use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Repository\ClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DeviceClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Repository\LockingCredentialClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\LockingDeviceClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TransactionStateClientTokenRepositoryInterface;
use Nowo\TransactionContract\TransientStorageFailure;

/**
 * Since 2.10.0: a custom token store with the 2.9.0 device capability only (no
 * {@see LockingDeviceClientTokenRepositoryInterface}, and since 2.10.1 no
 * {@see LockingCredentialClientTokenRepositoryInterface}); it records how often the device's and the credential's
 * sessions were read plainly and delegates everything to the Doctrine store.
 */
final class PlainDeviceClientTokenStore implements ClientTokenRepositoryInterface, DeviceClientTokenRepositoryInterface, TransactionStateClientTokenRepositoryInterface
{
    public int $plainReads = 0;

    /** Since 2.10.1: plain reads of a credential's sessions. */
    public int $plainCredentialReads = 0;

    /** Since 2.12.0: the row lock finds nothing (the row was deleted between the read and the lock). */
    public bool $rowGone = false;

    /** Since 2.12.0: every unit fails transiently (a deadlock). */
    public bool $failUnit = false;

    /** Since 2.12.0: a stale read, returned for every hash lookup (the row may be gone). */
    public ?ClientToken $stale = null;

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
        return $this->stale ?? $this->inner->findValidByTokenHash($tokenHash);
    }

    public function purgeExpired(): int
    {
        return $this->inner->purgeExpired();
    }

    public function inTransaction(callable $unit): mixed
    {
        if ($this->failUnit) {
            throw new TransientStorageFailure(1);
        }

        return $this->inner->inTransaction($unit);
    }

    public function lockById(string $tokenId): ?ClientToken
    {
        return $this->inner->lockById($tokenId);
    }

    public function lockRowById(string $tokenId): bool
    {
        return !$this->rowGone && $this->inner->lockRowById($tokenId);
    }

    public function findSessionsByCredentialId(string $credentialId): array
    {
        ++$this->plainCredentialReads;

        return $this->inner->findSessionsByCredentialId($credentialId);
    }

    public function findDeviceSessions(string $ownerId, string $deviceKey): array
    {
        ++$this->plainReads;

        return $this->inner->findDeviceSessions($ownerId, $deviceKey);
    }

    public function removeByIds(array $tokenIds): int
    {
        return $this->inner->removeByIds($tokenIds);
    }

    public function isTransactionActive(): bool
    {
        return $this->inner->isTransactionActive();
    }

    public function countByCredentialId(string $credentialId): int
    {
        return $this->inner->countByCredentialId($credentialId);
    }
}
