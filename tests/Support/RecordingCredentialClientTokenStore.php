<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Support;

use Closure;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Repository\ClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\CredentialClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Repository\LockingCredentialClientTokenRepositoryInterface;

use function count;

/**
 * Since 2.12.1 (audit ZNE-v2-I1): a token store with the credential's locking read that records the order of the calls
 * a credential revocation makes and delegates everything to the Doctrine store. `$afterDelete` runs right after the
 * credential's `DELETE` (it plays a row another unit committed after that statement's snapshot).
 */
final class RecordingCredentialClientTokenStore implements ClientTokenRepositoryInterface, CredentialClientTokenRepositoryInterface, LockingCredentialClientTokenRepositoryInterface
{
    /** @var list<string> */
    public array $calls = [];

    public ?Closure $afterDelete = null;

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

    public function removeByCredentialId(string $credentialId): int
    {
        $this->calls[] = 'removeByCredentialId';
        $removed       = $this->inner->removeByCredentialId($credentialId);
        if ($this->afterDelete instanceof Closure) {
            ($this->afterDelete)();
        }

        return $removed;
    }

    public function inTransaction(callable $unit): mixed
    {
        $this->calls[] = 'inTransaction';

        return $this->inner->inTransaction($unit);
    }

    public function lockById(string $tokenId): ?ClientToken
    {
        return $this->inner->lockById($tokenId);
    }

    public function lockRowById(string $tokenId): bool
    {
        $this->calls[] = 'lockRowById:' . $tokenId;

        return $this->inner->lockRowById($tokenId);
    }

    public function findSessionsByCredentialId(string $credentialId): array
    {
        $this->calls[] = 'findSessionsByCredentialId';

        return $this->inner->findSessionsByCredentialId($credentialId);
    }

    public function lockSessionsByCredentialId(string $credentialId): array
    {
        $this->calls[] = 'lockSessionsByCredentialId';

        return $this->inner->lockSessionsByCredentialId($credentialId);
    }

    public function findDeviceSessions(string $ownerId, string $deviceKey): array
    {
        return $this->inner->findDeviceSessions($ownerId, $deviceKey);
    }

    public function removeByIds(array $tokenIds): int
    {
        $this->calls[] = 'removeByIds:' . count($tokenIds);

        return $this->inner->removeByIds($tokenIds);
    }

    public function countByCredentialId(string $credentialId): int
    {
        return $this->inner->countByCredentialId($credentialId);
    }
}
