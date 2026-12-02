<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\TimeTrackBundle\Doctrine\DoctrineUserReferenceResolver;
use Nowo\TimeTrackBundle\Doctrine\OwnedRows;
use Nowo\TimeTrackBundle\Doctrine\OwnerIdColumn;
use Nowo\TimeTrackBundle\Doctrine\RecoveringFlusher;
use Nowo\TimeTrackBundle\Doctrine\TimeTrackSavepoint;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Transaction\TimeTrackTransactionRunner;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

use function is_array;
use function is_int;
use function is_scalar;
use function is_string;

/**
 * Doctrine ORM store of the hashed client tokens.
 */
final readonly class DoctrineOrmClientTokenRepository implements ClientTokenRepositoryInterface, CredentialClientTokenRepositoryInterface, ClientSessionRepositoryInterface, UserClientTokenRepositoryInterface, SlidingClientTokenRepositoryInterface, DeviceClientTokenRepositoryInterface
{
    /**
     * Receives the entity manager, the registry (worker-mode recovery) and the clock.
     */
    private ClockInterface $clock;

    /**
     * @param EntityManagerInterface $entityManager Entity manager of the configured connection
     * @param ManagerRegistry|null $managerRegistry Resets a closed entity manager after a failed flush (worker mode)
     * @param ClockInterface|null $clock Time source of the expiry checks (defaults to the system clock)
     * @param object|null $hostFlushProbe @deprecated since 2.0, ignored (the 1.33 host-flush probe of the removed shared manager); removed in 3.0
     * @param TimeTrackTransactionRunner|null $runner 1.34.0: the bundle's transaction runner of {@see self::removeSessionById()} (null = one on this manager)
     */
    // @phpstan-ignore constructor.unusedParameter
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ?ManagerRegistry $managerRegistry = null,
        ?ClockInterface $clock = null,
        ?object $hostFlushProbe = null,
        private ?TimeTrackTransactionRunner $runner = null,
    ) {
        $this->clock = $clock ?? new NativeClock();
    }

    /**
     * Persists and flushes a token.
     */
    public function save(ClientToken $token): void
    {
        $this->entityManager->persist($token);
        RecoveringFlusher::flush($this->entityManager, $this->managerRegistry);
    }

    /**
     * Removes and flushes a token.
     */
    public function remove(ClientToken $token): void
    {
        $this->entityManager->remove($token);
        RecoveringFlusher::flush($this->entityManager, $this->managerRegistry);
    }

    /**
     * Token with this hash, unless expired.
     */
    public function findValidByTokenHash(string $tokenHash): ?ClientToken
    {
        /** @var ClientToken|null $token */
        $token = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(ClientToken::class, 't')
            ->where('t.tokenHash = :hash')
            ->setParameter('hash', $tokenHash)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$token instanceof ClientToken || $token->isExpired($this->clock->now())) {
            return null;
        }

        return $token;
    }

    /**
     * Since 2.7.0: conditional DQL update of the expiry (row exists, not expired at `$now`, expiry before the new one);
     * true when this call moved it. Atomic on every platform: parallel requests never move it backwards.
     */
    public function slideExpiry(string $tokenId, DateTimeImmutable $now, DateTimeImmutable $expiresAt): bool
    {
        return TimeTrackSavepoint::execute($this->entityManager->createQueryBuilder()
            ->update(ClientToken::class, 't')
            ->set('t.expiresAt', ':expires')
            ->where('t.id = :id')
            ->andWhere('t.expiresAt > :now')
            ->andWhere('t.expiresAt < :expires')
            ->setParameter('expires', $expiresAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $tokenId)
            ->getQuery(), $this->entityManager) === 1;
    }

    /**
     * Deletes the expired tokens in one DQL statement and returns how many were deleted.
     */
    public function purgeExpired(): int
    {
        return TimeTrackSavepoint::execute($this->entityManager->createQueryBuilder()
            ->delete(ClientToken::class, 't')
            ->where('t.expiresAt <= :now')
            ->setParameter('now', $this->clock->now())
            ->getQuery(), $this->entityManager);
    }

    /**
     * Deletes the tokens of a credential in one DQL statement and returns how many were deleted.
     */
    public function removeByCredentialId(string $credentialId): int
    {
        return TimeTrackSavepoint::execute($this->entityManager->createQueryBuilder()
            ->delete(ClientToken::class, 't')
            ->where('t.credentialId = :credential')
            ->setParameter('credential', $credentialId)
            ->getQuery(), $this->entityManager);
    }

    /**
     * Since 1.35.0: deletes every token of the user through the bundle's runner (no entity manager is flushed) and returns
     * how many were deleted. The tokens are read and locked by owner, checked again byte for byte in PHP and deleted by
     * id (audit YI L1: a case-insensitive collation of a host's string ids never reaches a look-alike's sessions). An id
     * with a leading or trailing blank or an invisible character deletes nothing.
     *
     * @throws TransientStorageFailure When the storage failed transiently (deadlock, lock wait timeout)
     */
    public function removeByUserId(string $userId): int
    {
        if ($userId === '' || !DoctrineUserReferenceResolver::isExactId($userId)) {
            return 0;
        }
        $runner = $this->runner ?? new TimeTrackTransactionRunner($this->entityManager, $this->managerRegistry);

        return (int) $runner->runStatements(fn (): int => OwnedRows::delete($this->entityManager, ClientToken::class, OwnedRows::ids($this->entityManager, ClientToken::class, $userId, true)));
    }

    /**
     * Since 1.34.0: the session with exactly this id, read as scalars (no entity enters the manager). A row whose id
     * differs from the one asked for (a case-insensitive collation) is not that session.
     */
    public function findSessionById(string $sessionId): ?ClientSessionRecord
    {
        $row = $this->entityManager->createQueryBuilder()
            ->select('t.id AS id', 'IDENTITY(t.user) AS ownerId', 't.credentialId AS credentialId', 't.clientType AS clientType', 't.scopeFamily AS scopeFamily', 't.deviceKey AS deviceKey')
            ->from(ClientToken::class, 't')
            ->where('t.id = :id')
            ->setParameter('id', $sessionId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        if (!is_array($row) || $row['id'] !== $sessionId || !is_scalar($row['ownerId'])) {
            return null;
        }
        $clientType   = $row['clientType'];
        $credentialId = $row['credentialId'];

        return new ClientSessionRecord(
            $sessionId,
            (string) $row['ownerId'],
            is_scalar($credentialId) ? (string) $credentialId : null,
            $clientType instanceof ClientType ? $clientType : ClientType::from(is_scalar($clientType) ? (string) $clientType : ''),
            is_string($row['scopeFamily'] ?? null) ? $row['scopeFamily'] : 'time',
            is_string($row['deviceKey'] ?? null) ? $row['deviceKey'] : null,
        );
    }

    /**
     * Since 1.34.0: deletes the session with this id in one DQL statement and returns how many rows were deleted. The
     * statement runs through the bundle's runner ({@see TimeTrackTransactionRunner::runStatements()}: no entity manager is
     * flushed), so a lock conflict surfaces as {@see TransientStorageFailure} with nothing committed on every platform.
     *
     * @throws TransientStorageFailure When the storage failed transiently (deadlock, lock wait timeout)
     */
    public function removeSessionById(string $sessionId): int
    {
        $query = $this->entityManager->createQueryBuilder()
            ->delete(ClientToken::class, 't')
            ->where('t.id = :id')
            ->setParameter('id', $sessionId)
            ->getQuery();
        $runner = $this->runner ?? new TimeTrackTransactionRunner($this->entityManager, $this->managerRegistry);

        return (int) $runner->runStatements(fn (): mixed => TimeTrackSavepoint::execute($query, $this->entityManager));
    }

    /**
     * Since 2.9.0: runs the unit through the bundle's runner (one transaction; a savepoint inside an open one).
     */
    public function inTransaction(callable $unit): mixed
    {
        return ($this->runner ?? new TimeTrackTransactionRunner($this->entityManager, $this->managerRegistry))->run($unit);
    }

    /**
     * Since 2.9.0: the token locked (`SELECT … FOR UPDATE`) and read again (a managed instance is refreshed in place);
     * null when it is gone, expired, or its stored id differs from the one asked for (a case-insensitive collation).
     */
    public function lockById(string $tokenId): ?ClientToken
    {
        /** @var ClientToken|null $token */
        $token = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(ClientToken::class, 't')
            ->where('t.id = :id')
            ->setParameter('id', $tokenId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $token instanceof ClientToken && $token->getId() === $tokenId && !$token->isExpired($this->clock->now()) ? $token : null;
    }

    /**
     * Since 2.9.0: the sessions of one device of one owner, read as scalars (no entity enters the manager), the owner and
     * the device key compared byte for byte in PHP.
     */
    public function findDeviceSessions(string $ownerId, string $deviceKey): array
    {
        return $this->deviceSessions($ownerId, $deviceKey, false);
    }

    /**
     * Since 2.9.0 (audit ZHP-L1): {@see self::findDeviceSessions()} as a locking read (`SELECT … FOR UPDATE`, in id
     * order, narrowed by owner in SQL so only that owner's rows are locked), which sees the latest committed rows even
     * inside a host transaction that already holds an older REPEATABLE READ snapshot.
     */
    public function lockDeviceSessions(string $ownerId, string $deviceKey): array
    {
        return $this->deviceSessions($ownerId, $deviceKey, true);
    }

    /**
     * Since 2.9.0 (audit ZHK-L1): a plain `SELECT … FOR UPDATE` of the row's id (expired rows included, unlike
     * {@see self::lockById()}; no entity enters the manager), the stored id compared byte for byte.
     */
    public function lockRowById(string $tokenId): bool
    {
        if ($tokenId === '') {
            return false;
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('t.id AS id')
            ->from(ClientToken::class, 't')
            ->where('t.id = :id')
            ->setParameter('id', $tokenId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult();
        foreach ($rows as $row) {
            if (($row['id'] ?? null) === $tokenId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Since 2.9.0 (audit ZHK-M1): the sessions of a credential, read as scalars (no entity enters the manager), the
     * credential compared byte for byte in PHP.
     */
    public function findSessionsByCredentialId(string $credentialId): array
    {
        if ($credentialId === '') {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('t.id AS id', 'IDENTITY(t.user) AS ownerId', 't.credentialId AS credentialId', 't.clientType AS clientType', 't.scopeFamily AS scopeFamily', 't.deviceKey AS deviceKey')
            ->from(ClientToken::class, 't')
            ->where('t.credentialId = :credential')
            ->setParameter('credential', $credentialId)
            ->orderBy('t.id', 'ASC')
            ->getQuery()
            ->getArrayResult();
        $sessions = [];
        foreach ($rows as $row) {
            $owner = $row['ownerId'] ?? null;
            $id    = $row['id'] ?? null;
            if (is_string($id) && (is_string($owner) || is_int($owner)) && ($row['credentialId'] ?? null) === $credentialId) {
                $sessions[] = $this->sessionRecord($id, (string) $owner, $row);
            }
        }

        return $sessions;
    }

    /**
     * Since 2.9.0: deletes the tokens with these ids (DQL statements by chunk).
     */
    public function removeByIds(array $tokenIds): int
    {
        return OwnedRows::delete($this->entityManager, ClientToken::class, $tokenIds);
    }

    /**
     * Since 2.9.0: how many tokens were issued from the credential (expired ones included).
     */
    public function countByCredentialId(string $credentialId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(t.id)')
            ->from(ClientToken::class, 't')
            ->where('t.credentialId = :credential')
            ->setParameter('credential', $credentialId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The sessions of one device of one owner (expired ones included), read as scalars and never with a token hash; the
     * owner is matched in SQL (a value the owner column cannot store matches nothing) and again byte for byte in PHP, as
     * is the device key.
     *
     * @param bool $lock Lock the rows read (`FOR UPDATE`, in id order); needs a transaction
     *
     * @return list<ClientSessionRecord>
     */
    private function deviceSessions(string $ownerId, string $deviceKey, bool $lock): array
    {
        if ($ownerId === '' || $deviceKey === '' || !DoctrineUserReferenceResolver::isExactId($ownerId) || !OwnerIdColumn::accepts($this->entityManager, ClientToken::class, $ownerId)) {
            return [];
        }
        $query = $this->entityManager->createQueryBuilder()
            ->select('t.id AS id', 'IDENTITY(t.user) AS ownerId', 't.credentialId AS credentialId', 't.clientType AS clientType', 't.scopeFamily AS scopeFamily', 't.deviceKey AS deviceKey')
            ->from(ClientToken::class, 't')
            ->where('IDENTITY(t.user) = :owner')
            ->andWhere('t.deviceKey = :key OR t.id = :key')
            ->setParameter('owner', $ownerId)
            ->setParameter('key', $deviceKey)
            ->orderBy('t.id', 'ASC')
            ->getQuery();
        /** @var list<array<string, mixed>> $rows */
        $rows     = ($lock ? $query->setLockMode(LockMode::PESSIMISTIC_WRITE) : $query)->getArrayResult();
        $sessions = [];
        foreach ($rows as $row) {
            $owner = $row['ownerId'] ?? null;
            $id    = $row['id'] ?? null;
            // Only a case-folding collation (MySQL / MariaDB suites) returns a look-alike owner or device key here.
            if (!is_string($id) || !is_string($owner) && !is_int($owner) || (string) $owner !== $ownerId || ($row['deviceKey'] !== $deviceKey && $id !== $deviceKey)) {
                continue; // @codeCoverageIgnore
            }
            $sessions[] = $this->sessionRecord($id, $ownerId, $row);
        }

        return $sessions;
    }

    /**
     * @param array<string, mixed> $row A scalar row of {@see self::findDeviceSessions()} / {@see self::findSessionsByCredentialId()}
     */
    private function sessionRecord(string $id, string $ownerId, array $row): ClientSessionRecord
    {
        $clientType   = $row['clientType'] ?? null;
        $credentialId = $row['credentialId'] ?? null;

        return new ClientSessionRecord(
            $id,
            $ownerId,
            is_scalar($credentialId) ? (string) $credentialId : null,
            $clientType instanceof ClientType ? $clientType : ClientType::from(is_scalar($clientType) ? (string) $clientType : ''),
            is_string($row['scopeFamily'] ?? null) ? $row['scopeFamily'] : 'time',
            is_string($row['deviceKey'] ?? null) ? $row['deviceKey'] : null,
        );
    }
}
