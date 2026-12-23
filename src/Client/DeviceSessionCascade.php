<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use LogicException;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Port\Internal\ClientCredentialIssuerInterface;
use Nowo\TimeTrackBundle\Repository\ClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DeviceClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\LockingDeviceClientTokenRepositoryInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_map;
use function array_values;
use function count;

/**
 * Since 2.9.0 (device token exchange): the sessions of one device end together. When a device signs out (`POST logout`
 * of its time token) or its time session is revoked ({@see ClientTokenRevoker::revokeById()} /
 * {@see ClientTokenRevoker::revokeSession()}, and — audit ZHK-M1 — {@see ClientTokenRevoker::revokeByCredential()} for
 * every time session of the credential), every other session of the device — the tokens of every family it holds,
 * minted by the device flow or the exchange, same owner, same device key — is deleted too, audited `token_revoked` with
 * the reason and the device key, and the host is asked, best effort, to revoke the credential of each **non-time**
 * family session that no token uses any more ({@see OrphanedCredentialRevokerInterface}: those credentials were minted
 * for this device only). The time credential is left to the host as before (it may be an app password the person typed).
 *
 * Since 2.12.0 a sign-out (`REASON_LOGOUT`) keeps the device's desktop update credential ({@see DesktopUpdateCredentials});
 * a revocation (`REASON_REVOKED`) ends it with the device. It is invisible to the orphan check: its credential (the time
 * session's) is never released for it, and it never counts as a token using a credential
 * ({@see DeviceClientTokenRepositoryInterface::countByCredentialId()} skips it), so the check runs as if it did not exist.
 *
 * Wired only with `client_api.device_flow.exchange.enabled` (otherwise a sign-out ends the time session only, as up to
 * 2.8). Stateless (FrankenPHP worker mode, kernel reset false): every read goes to the store.
 */
final readonly class DeviceSessionCascade
{
    /** Audit reason of the sessions ended because the device signed out. */
    public const REASON_LOGOUT = 'device_logout';

    /** Audit reason of the sessions ended because the device's time session was revoked. */
    public const REASON_REVOKED = 'device_revoked';

    /** Audit reason of a family session replaced by a new exchange of that family. */
    public const REASON_ROTATED = 'exchange_rotated';

    /** Since 2.13.1: how many passes of {@see self::sweepDevice()} may delete sessions before the unit fails as transient. */
    public const MAX_PASSES = 10;

    private LoggerInterface $logger;

    /**
     * @param ClientTokenRepositoryInterface $tokens The token store (must implement {@see DeviceClientTokenRepositoryInterface})
     * @param ClientCredentialIssuerInterface|null $credentialIssuer The host minter (asked to revoke orphaned credentials when it implements {@see OrphanedCredentialRevokerInterface})
     */
    public function __construct(
        private ClientTokenRepositoryInterface $tokens,
        private ClientApiAuditor $auditor,
        private ?ClientCredentialIssuerInterface $credentialIssuer = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Ends the device of a `time` session — the time session and every other session of the owner's device — and returns
     * whether this call deleted the time session (false: it was gone already; the device's other sessions are ended
     * anyway). Ends nothing else for an empty device key or an owner with no other session there.
     *
     * One unit of the store (audit ZHK-L1): the time token's row is locked first (`SELECT … FOR UPDATE`, expired rows
     * included), then the device's sessions are read and deleted, the time session last. An exchange of that time token
     * holds the same lock while it mints, so the cascade waits for it and then sees (and deletes) the tokens it committed;
     * an exchange that comes after the cascade finds the time token gone (401). Since 2.10.0 (audit ZHP-L1) the device's
     * sessions are a locking read too ({@see LockingDeviceClientTokenRepositoryInterface::lockDeviceSessions()}: that
     * device's rows only, in id order, after the time row), so inside a host transaction that already read (MySQL /
     * MariaDB REPEATABLE READ) the cascade still sees what the exchange committed; a store without it reads them plainly. The other sessions are audited
     * (`token_revoked`, the reason, the device key) and their orphaned credentials released after the commit; the caller
     * audits the time session.
     *
     * @param string $timeTokenId The id of the device's `time` session (the token that signs out or is revoked)
     * @param string $reason {@see self::REASON_LOGOUT} or {@see self::REASON_REVOKED}
     *
     * @throws TransientStorageFailure When the storage failed transiently (deadlock, lock wait timeout): nothing was deleted, retry
     */
    public function endDevice(string $ownerId, string $deviceKey, string $timeTokenId, ?string $clientIp, string $reason): bool
    {
        $store = $this->store();
        // Since 2.12.0: a sign-out keeps the device's desktop update credential (a revocation ends it with the device).
        $keepUpdate = $reason === self::REASON_LOGOUT;
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        $unit = static function () use ($store, $ownerId, $deviceKey, $timeTokenId, $keepUpdate): array {
            $locked = $store->lockRowById($timeTokenId);
            // Audit ZHP-L1: on InnoDB REPEATABLE READ (MariaDB innodb_snapshot_isolation=OFF) and PostgreSQL READ COMMITTED a
            // locking read sees the latest committed rows whatever the caller's snapshot. Not on PostgreSQL REPEATABLE
            // READ / SERIALIZABLE; MariaDB snapshot isolation ON fails with 1020 -> TransientStorageFailure (audit ZHT-1).
            // Since 2.13.1 (audit ZOD-v-L2): read and deleted again until no new session turns up (sweepDevice()).
            $sessions = self::sweepDevice($store, $ownerId, $deviceKey, static fn (ClientSessionRecord $session): bool => $session->id !== $timeTokenId && (!$keepUpdate || $session->scopeFamily !== DesktopUpdateCredentials::FAMILY));

            // @igor-ignore - Request-scoped I/O delegate (repository call); no worker state.
            $timeEnded = $locked && $store->removeByIds([$timeTokenId]) === 1;

            return [$sessions, $timeEnded];
        };
        /** @var array{0: list<ClientSessionRecord>, 1: bool} $outcome */
        $outcome            = $store->inTransaction($unit);
        [$sessions, $ended] = $outcome;
        if ($sessions !== []) {
            $this->ended($sessions, $deviceKey, $clientIp, $reason);
            $this->logger->info('TimeTrack device sessions ended.', ['bundle' => 'time_track', 'action' => 'client_device_end', 'reason' => $reason, 'count' => count($sessions)]);
        }

        return $ended;
    }

    /**
     * Since 2.13.1 (audits ZOD-v-L2, ZPF-I4, ZPF-I5): inside the caller's unit, deletes the sessions of one device of one
     * owner that `$ends` selects and returns them. With {@see LockingDeviceClientTokenRepositoryInterface} the locking
     * read and the deletion are repeated until a read returns no new session: on PostgreSQL READ COMMITTED a locking read
     * that waited for a row returns the rows of its own snapshot, without a row committed meanwhile; the next statement
     * sees it. After {@see self::MAX_PASSES} passes that still found new sessions the unit fails as transient (nothing is
     * committed, retry). A store without locking reads is read once.
     *
     * @param callable(ClientSessionRecord): bool $ends Whether this session of the device ends
     *
     * @throws TransientStorageFailure When the passes were used up
     *
     * @return list<ClientSessionRecord>
     */
    public static function sweepDevice(DeviceClientTokenRepositoryInterface $store, string $ownerId, string $deviceKey, callable $ends): array
    {
        $locking  = $store instanceof LockingDeviceClientTokenRepositoryInterface;
        $sessions = [];
        for ($pass = 1;; ++$pass) {
            $found = [];
            foreach ($locking ? $store->lockDeviceSessions($ownerId, $deviceKey) : $store->findDeviceSessions($ownerId, $deviceKey) as $session) {
                if (!isset($sessions[$session->id]) && $ends($session)) {
                    $found[$session->id] = $session;
                }
            }
            if ($found === []) {
                return array_values($sessions);
            }
            if ($pass > self::MAX_PASSES) {
                throw new TransientStorageFailure();
            }
            // @igor-ignore - Request-scoped I/O delegate (repository call); no worker state.
            $store->removeByIds(array_map(static fn (ClientSessionRecord $s): string => $s->id, array_values($found)));
            $sessions += $found;
            if (!$locking) {
                return array_values($sessions);
            }
        }
    }

    /**
     * Audits each ended session (`token_revoked`, the reason, its family and the device key) and asks the host, best
     * effort, to revoke the credential of each non-time session no token uses any more. Call it after the deletion
     * committed.
     *
     * @param list<ClientSessionRecord> $sessions The ended sessions
     */
    public function ended(array $sessions, string $deviceKey, ?string $clientIp, string $reason): void
    {
        foreach ($sessions as $session) {
            try {
                $this->auditor->recordForUserId(ClientApiAuditAction::TokenRevoked, $session->ownerId, $session->credentialId, $session->clientType, $clientIp, $reason, $session->scopeFamily, $deviceKey);
            } catch (Throwable $exception) {
                $this->logger->warning('TimeTrack device session audit listener failed.', ['bundle' => 'time_track', 'action' => 'client_device_end', 'reason' => $reason, 'exception' => $exception::class]);
            }
        }
        $this->releaseCredentials($sessions, $reason);
    }

    /**
     * The token store as {@see DeviceClientTokenRepositoryInterface}.
     *
     * @throws LogicException When the configured store does not implement it
     */
    public function store(): DeviceClientTokenRepositoryInterface
    {
        if (!$this->tokens instanceof DeviceClientTokenRepositoryInterface) {
            throw new LogicException('The TimeTrack token store does not implement ' . DeviceClientTokenRepositoryInterface::class . ': the device token exchange and its device cascade need it.');
        }

        return $this->tokens;
    }

    /**
     * @param list<ClientSessionRecord> $sessions
     */
    private function releaseCredentials(array $sessions, string $reason): void
    {
        $issuer = $this->credentialIssuer;
        if (!$issuer instanceof OrphanedCredentialRevokerInterface) {
            return;
        }
        $store = $this->store();
        $done  = [];
        foreach (array_values($sessions) as $session) {
            $credentialId = $session->credentialId;
            // Since 2.12.0: an update credential shares the time session's credential, which stays the host's to revoke.
            if ($session->scopeFamily === DeviceScopeFamily::TIME || $session->scopeFamily === DesktopUpdateCredentials::FAMILY || $credentialId === null || isset($done[$credentialId])) {
                continue;
            }
            $done[$credentialId] = true;
            try {
                if ($store->countByCredentialId($credentialId) === 0) {
                    $issuer->revokeOrphanedCredential($credentialId, $session->scopeFamily);
                }
            } catch (Throwable $exception) {
                $this->logger->warning('TimeTrack could not revoke the credential of an ended device session; revoke it in the host.', [
                    'bundle'    => 'time_track',
                    'action'    => 'device_credential_orphaned',
                    'reason'    => $reason,
                    'family'    => $session->scopeFamily,
                    'exception' => $exception::class,
                ]);
            }
        }
    }
}
