<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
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

use function array_filter;
use function array_values;
use function is_array;
use function is_int;
use function is_scalar;
use function is_string;
use function ksort;

use const SORT_STRING;

/**
 * Doctrine ORM store of the hashed client tokens.
 */
final readonly class DoctrineOrmClientTokenRepository implements ClientTokenRepositoryInterface, CredentialClientTokenRepositoryInterface, ClientSessionRepositoryInterface, UserClientTokenRepositoryInterface, SlidingClientTokenRepositoryInterface, LockingDeviceClientTokenRepositoryInterface, LockingCredentialClientTokenRepositoryInterface, UpdateCredentialClientTokenRepositoryInterface, TransactionStateClientTokenRepositoryInterface
{
    /** Since 2.14.0: how many passes of {@see self::removeByUserId()} may delete tokens before the unit fails as transient. */
    public const REMOVE_PASSES = 10;

    /** Since 2.10.0: the scalar columns of a session read (never the token hash). */
    private const SESSION_COLUMNS = ['t.id AS id', 'IDENTITY(t.user) AS ownerId', 't.credentialId AS credentialId', 't.clientType AS clientType', 't.scopeFamily AS scopeFamily', 't.deviceKey AS deviceKey', 't.scopes AS scopes', 't.expiresAt AS expiresAt', 't.createdAt AS issuedAt', 't.lastUsedAt AS lastUsedAt', 't.originIssuedAt AS originIssuedAt'];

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
     * Since 2.14.0 (audit ZPF-L1) the locking read and the deletion are repeated until a read returns nothing: on
     * PostgreSQL READ COMMITTED a locking read that waited for a row (a session locked by a request that writes a new
     * token of the user) returns the rows of its own snapshot, without the token committed meanwhile; the next statement
     * sees it. After {@see self::REMOVE_PASSES} passes that still found tokens the unit fails as transient.
     * Outside a transaction of the caller a transient failure is replayed, up to
     * {@see TimeTrackTransactionRunner::RETRY_ATTEMPTS} attempts in all, each in a fresh transaction.
     *
     * @throws TransientStorageFailure When the storage failed transiently on the last attempt, or once inside the
     *                                 caller's transaction (deadlock, lock wait timeout): nothing was deleted, retry
     */
    public function removeByUserId(string $userId): int
    {
        if ($userId === '' || !DoctrineUserReferenceResolver::isExactId($userId)) {
            return 0;
        }
        $runner = $this->runner ?? new TimeTrackTransactionRunner($this->entityManager, $this->managerRegistry);

        return (int) $runner->runRetrying(function () use ($userId): int {
            $deleted = 0;
            for ($pass = 1;; ++$pass) {
                $ids = OwnedRows::ids($this->entityManager, ClientToken::class, $userId, true);
                if ($ids === []) {
                    return $deleted;
                }
                if ($pass > self::REMOVE_PASSES) {
                    throw new TransientStorageFailure();
                }
                $deleted += OwnedRows::delete($this->entityManager, ClientToken::class, $ids);
            }
        }, TimeTrackTransactionRunner::RETRY_ATTEMPTS, true);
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
        if ($ownerId === '' || $deviceKey === '' || !DoctrineUserReferenceResolver::isExactId($ownerId)) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select(...self::SESSION_COLUMNS)
            ->from(ClientToken::class, 't')
            ->where('t.deviceKey = :key OR t.id = :key')
            ->setParameter('key', $deviceKey)
            ->orderBy('t.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return $this->deviceSessions($rows, $ownerId, $deviceKey);
    }

    /**
     * Since 2.10.0 (audit ZHP-L1): {@see self::findDeviceSessions()} as locking reads (`SELECT … FOR UPDATE`) that lock
     * the device's rows only. Two equality lookups, each on an index, so the plan never widens to every token of the
     * owner (2.9.0 pre-tag: a lock on every row of the owner deadlocked two cascades of two devices of one owner):
     *
     * 1. `device_key = :key AND user_id = :owner`, in id order, through `time_track_client_tokens_device_idx`
     *    (`device_key`, `user_id`);
     * 2. `id = :key AND user_id = :owner` by primary key (the token issued without a device key whose id is the key).
     *
     * Scalars only, never the hash; owner and device key compared again byte for byte in PHP. Without the index (a host
     * that has not run the 2.10.0 schema change) the result is the same, but statement 1 may lock more rows than the
     * device's (more lock waits and deadlocks, each a retry-safe {@see TransientStorageFailure}).
     */
    public function lockDeviceSessions(string $ownerId, string $deviceKey): array
    {
        if ($ownerId === '' || $deviceKey === '' || !DoctrineUserReferenceResolver::isExactId($ownerId) || !OwnerIdColumn::accepts($this->entityManager, ClientToken::class, $ownerId)) {
            return [];
        }
        $rows = [];
        foreach (['t.deviceKey = :key', 't.id = :key'] as $match) {
            /** @var list<array<string, mixed>> $locked */
            $locked = $this->entityManager->createQueryBuilder()
                ->select(...self::SESSION_COLUMNS)
                ->from(ClientToken::class, 't')
                ->where($match)
                ->andWhere('IDENTITY(t.user) = :owner')
                ->setParameter('key', $deviceKey)
                ->setParameter('owner', $ownerId)
                ->orderBy('t.id', 'ASC')
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getArrayResult();
            foreach ($locked as $row) {
                $rows[is_scalar($row['id'] ?? null) ? (string) $row['id'] : ''] = $row;
            }
        }
        ksort($rows, SORT_STRING);

        return $this->deviceSessions(array_values($rows), $ownerId, $deviceKey);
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
        return $this->credentialSessions($credentialId, false);
    }

    /**
     * Since 2.10.1 (audit ZHS-1): {@see self::findSessionsByCredentialId()} as a locking read (`SELECT … FOR UPDATE`):
     * one equality lookup on `credential_id` through `time_track_client_tokens_credential_idx`, in id order (on InnoDB the
     * secondary index carries the primary key, so the rows are locked in that order without a sort), scalars only, never the hash; the
     * credential compared again byte for byte in PHP. Not bound to an owner: a credential is the host's id of one
     * secret, and the plain read is not owner-bound either.
     */
    public function lockSessionsByCredentialId(string $credentialId): array
    {
        return $this->credentialSessions($credentialId, true);
    }

    /**
     * Since 2.9.0: deletes the tokens with these ids (DQL statements by chunk).
     */
    public function removeByIds(array $tokenIds): int
    {
        return OwnedRows::delete($this->entityManager, ClientToken::class, $tokenIds);
    }

    /**
     * Since 2.9.0: how many tokens were issued from the credential (expired ones included). Since 2.12.0 a desktop update
     * credential row is not counted: it never keeps a host credential in use.
     */
    public function countByCredentialId(string $credentialId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(t.id)')
            ->from(ClientToken::class, 't')
            ->where('t.credentialId = :credential')
            ->andWhere('t.scopeFamily <> :update')
            ->setParameter('credential', $credentialId)
            ->setParameter('update', DesktopUpdateCredentials::FAMILY)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Since 2.12.0 (audit ZNE-v-I2): whether a transaction is open on the manager's connection.
     */
    public function isTransactionActive(): bool
    {
        return $this->entityManager->getConnection()->isTransactionActive();
    }

    /**
     * Since 2.12.0 (audit ZNE-L1): the person's desktop update credential rows, newest first (a plain read of scalars,
     * the owner compared byte for byte).
     */
    public function findUpdateCredentials(string $ownerId): array
    {
        if ($ownerId === '' || !DoctrineUserReferenceResolver::isExactId($ownerId) || !OwnerIdColumn::accepts($this->entityManager, ClientToken::class, $ownerId)) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select(...self::SESSION_COLUMNS)
            ->from(ClientToken::class, 't')
            ->where('IDENTITY(t.user) = :owner')
            ->andWhere('t.scopeFamily = :update')
            ->setParameter('owner', $ownerId)
            ->setParameter('update', DesktopUpdateCredentials::FAMILY)
            ->orderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->getQuery()
            ->getArrayResult();
        $sessions = [];
        foreach ($rows as $row) {
            $owner = $row['ownerId'] ?? null;
            $id    = $row['id'] ?? null;
            if (is_string($id) && (is_string($owner) || is_int($owner)) && (string) $owner === $ownerId) {
                $sessions[] = $this->sessionRecord($id, $ownerId, $row);
            }
        }

        return $sessions;
    }

    /**
     * The sessions of exactly this credential (byte for byte: a case-insensitive collation may return look-alikes), read
     * plainly or with a write lock.
     *
     * @return list<ClientSessionRecord>
     */
    private function credentialSessions(string $credentialId, bool $lock): array
    {
        if ($credentialId === '') {
            return [];
        }
        $query = $this->entityManager->createQueryBuilder()
            ->select(...self::SESSION_COLUMNS)
            ->from(ClientToken::class, 't')
            ->where('t.credentialId = :credential')
            ->setParameter('credential', $credentialId)
            ->orderBy('t.id', 'ASC')
            ->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }
        /** @var list<array<string, mixed>> $rows */
        $rows     = $query->getArrayResult();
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
     * The rows of exactly this owner and device (byte for byte: a case-insensitive collation may return look-alikes).
     *
     * @param list<array<string, mixed>> $rows Scalar rows of {@see self::SESSION_COLUMNS}
     *
     * @return list<ClientSessionRecord>
     */
    private function deviceSessions(array $rows, string $ownerId, string $deviceKey): array
    {
        $sessions = [];
        foreach ($rows as $row) {
            $owner = $row['ownerId'] ?? null;
            $id    = $row['id'] ?? null;
            if (!is_string($id) || !is_string($owner) && !is_int($owner) || (string) $owner !== $ownerId || ($row['deviceKey'] !== $deviceKey && $id !== $deviceKey)) {
                continue;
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
            is_array($row['scopes'] ?? null) ? array_values(array_filter($row['scopes'], is_string(...))) : null,
            ($row['expiresAt'] ?? null) instanceof DateTimeImmutable ? $row['expiresAt'] : null,
            ($row['issuedAt'] ?? null) instanceof DateTimeImmutable ? $row['issuedAt'] : null,
            ($row['lastUsedAt'] ?? null) instanceof DateTimeImmutable ? $row['lastUsedAt'] : null,
            ($row['originIssuedAt'] ?? null) instanceof DateTimeImmutable ? $row['originIssuedAt'] : null,
        );
    }
}
