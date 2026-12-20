<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Support;

use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Repository\ClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\CredentialClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\LockingCredentialClientTokenRepositoryInterface;

/**
 * Since 2.12.2 (audit ZNJ-v-I1): a token store with the credential's locking read but without
 * `TransactionStateClientTokenRepositoryInterface` (a custom store written for 2.10.1+). It delegates everything to a
 * {@see RecordingCredentialClientTokenStore}, so its calls and transient failures are recorded there.
 */
final readonly class StatelessCredentialClientTokenStore implements ClientTokenRepositoryInterface, CredentialClientTokenRepositoryInterface, LockingCredentialClientTokenRepositoryInterface
{
    public function __construct(private RecordingCredentialClientTokenStore $inner)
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

    public function removeByCredentialId(string $credentialId): int
    {
        return $this->inner->removeByCredentialId($credentialId);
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

    public function lockSessionsByCredentialId(string $credentialId): array
    {
        return $this->inner->lockSessionsByCredentialId($credentialId);
    }

    public function findDeviceSessions(string $ownerId, string $deviceKey): array
    {
        return $this->inner->findDeviceSessions($ownerId, $deviceKey);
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
