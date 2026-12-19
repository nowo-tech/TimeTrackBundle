<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use DateInterval;
use LogicException;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Repository\ClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DeviceClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\LockingDeviceClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;

use function array_keys;
use function array_map;
use function base64_encode;
use function count;
use function max;
use function min;
use function random_bytes;
use function rtrim;
use function str_starts_with;
use function strtr;

use const DATE_ATOM;

/**
 * Since 2.12.0: the per-device **desktop update credential** — a long-lived secret that opens one thing only, the host's
 * desktop updater route ({@see ClientApiGuard::authenticateUpdater()}), so a desktop app keeps updating itself while it
 * is signed out. Opt-in (`client_api.update_credential.enabled`).
 *
 * - **Issued** next to the `time` session token of a desktop sign-in (`POST login`, `POST device/token`), returned once
 *   (top-level `update_credential`, a string, and `update_credential_expires_at`); only its SHA-256 is stored, as a client token row of the reserved scope
 *   family {@see self::FAMILY} (same device key, credential and client name as the session). Each sign-in **rotates**:
 *   the device's previous update credential, and the one the client presents in the sign-in body, are deleted in the
 *   same unit.
 * - **Deny by default**: the plain value starts with {@see self::PREFIX} and its row has the reserved family, and
 *   {@see ClientAuthService::findToken()} refuses both, so every other client API endpoint answers `401 invalid_token`.
 * - **Survives sign-out** (`POST logout` ends the session only); **revoked** with the device (the device's `time`
 *   session revoked through {@see ClientTokenRevoker}, its credential revoked), with every session of the person
 *   (`revokeAllForUser()`), with the account (user checker on use, user deleted: the row cascades), on its own from the
 *   device list (its session id) or by the client itself ({@see self::revokePresented()}).
 *
 * Concurrency (REQ-RUNTIME-003): the issue is one unit of the store that locks the session row first (no credential is
 * minted for a session revoked meanwhile), then the device's rows (the device cascade's order), deletes the previous
 * credentials and inserts the new one; a deadlock or lock wait timeout surfaces as {@see TransientStorageFailure} with
 * nothing committed. Stateless (FrankenPHP worker mode, kernel reset false): nothing is kept between requests.
 *
 * Logging (REQ-OBS-001): the action and counts only — never the credential, its hash, a user or an IP.
 */
final readonly class DesktopUpdateCredentials
{
    /** The reserved scope family of the update credential rows (no host may register it). */
    public const FAMILY = 'desktop_update';

    /** The top-level field of the sign-in answer (and of the sign-in body: the credential the client holds); `<field>_expires_at` carries its expiry. */
    public const FIELD = 'update_credential';

    /** The prefix of every plain update credential (`ttu_` + 43 base64url characters, 47 in all). */
    public const PREFIX = 'ttu_';

    /** Default lifetime: 180 days. */
    public const TTL_DEFAULT = 15_552_000;

    /** Shortest lifetime accepted (1 hour). */
    public const TTL_MIN = 3600;

    /** Longest lifetime accepted (2 years). */
    public const TTL_MAX = 63_072_000;

    /** Audit reason of a credential replaced by a new sign-in of the device. */
    public const REASON_ROTATED = 'update_credential_rotated';

    /** Audit reason of a credential the client revoked itself. */
    public const REASON_SELF = 'update_credential_self';

    /** Audit reason of a credential revoked with its device. */
    public const REASON_DEVICE = 'device_revoked';

    private ClockInterface $clock;

    private LoggerInterface $logger;

    /**
     * @param ClientTokenRepositoryInterface $tokens The token store (the issue and the device revocation need {@see DeviceClientTokenRepositoryInterface})
     * @param bool $enabled `client_api.update_credential.enabled`
     * @param int $ttlSeconds `client_api.update_credential.ttl` (clamped to {@see self::TTL_MIN}..{@see self::TTL_MAX})
     * @param int $perCredentialLimit `client_api.update_credential.rate_limit.per_credential` (0 = off)
     * @param int $perIpLimit `client_api.update_credential.rate_limit.per_ip` (0 = off)
     * @param int $windowSeconds `client_api.update_credential.rate_limit.window_seconds`
     */
    public function __construct(
        private ClientTokenRepositoryInterface $tokens,
        private ClientApiAuditor $auditor,
        private bool $enabled = false,
        private int $ttlSeconds = self::TTL_DEFAULT,
        private int $perCredentialLimit = 30,
        private int $perIpLimit = 600,
        private int $windowSeconds = 3600,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->clock  = $clock ?? new NativeClock();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Whether update credentials are issued and accepted (`client_api.update_credential.enabled`).
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Whether a presented Bearer value has the update credential's shape (prefix only; says nothing about its validity).
     */
    public static function isUpdateCredential(string $plain): bool
    {
        return str_starts_with($plain, self::PREFIX);
    }

    /**
     * Requests per update credential per window (0 = off).
     */
    public function perCredentialLimit(): int
    {
        return $this->perCredentialLimit;
    }

    /**
     * Requests with an update credential per client IP (IPv6: per /64) per window (0 = off).
     */
    public function perIpLimit(): int
    {
        return $this->perIpLimit;
    }

    /**
     * The rate limit window in seconds.
     */
    public function windowSeconds(): int
    {
        return max(1, $this->windowSeconds);
    }

    /**
     * Issues the update credential of the device of a desktop `time` session that was just issued, rotating the
     * device's previous one (and the one the client presented). Null when the feature is off, the session is not a
     * desktop `time` session, or the session was revoked before the unit locked it.
     *
     * @param string $plainSessionToken The session token just issued (its row must exist)
     * @param string|null $presented The update credential the client holds, from the sign-in body (deleted when it is the same person's)
     *
     * @throws LogicException When the token store does not implement {@see DeviceClientTokenRepositoryInterface}
     * @throws TransientStorageFailure When the storage failed transiently: nothing was committed, sign in again
     *
     * @return array{token: string, expiresAt: string}|null The plain credential (shown once) and its expiry
     */
    public function issueFor(string $plainSessionToken, ?string $presented, ?string $clientIp): ?array
    {
        if (!$this->enabled) {
            return null;
        }
        $session = $this->tokens->findValidByTokenHash(ClientAuthService::hashToken($plainSessionToken));
        if (!$session instanceof ClientToken || !$session->isTimeFamily() || $session->getClientType() !== ClientType::Desktop) {
            return null;
        }
        $store     = $this->store();
        $tokens    = $this->tokens;
        $ownerId   = (string) UserIdResolver::idOf($session->getUser());
        $deviceKey = $session->getDeviceKey() ?? $session->getId();
        $sessionId = $session->getId();
        $plain     = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now       = $this->clock->now();
        // @igor-ignore - DateTimeImmutable::add() returns a new instance; the clock value is not mutated.
        $expiresAt     = $now->add(new DateInterval('PT' . min(self::TTL_MAX, max(self::TTL_MIN, $this->ttlSeconds)) . 'S'));
        $presentedHash = $presented !== null && self::isUpdateCredential($presented) ? ClientAuthService::hashToken($presented) : null;
        $credential    = new ClientToken(ClientAuthService::hashToken($plain), $expiresAt, $session->getUser(), ClientType::Desktop, $now, $session->getCredentialId(), [], self::FAMILY, $deviceKey, $session->getClientName());

        // @igor-ignore - the closure runs once inside this call, it is not stored.
        $unit = static function () use ($store, $tokens, $sessionId, $ownerId, $deviceKey, $presentedHash, $credential): ?array {
            if (!$store->lockRowById($sessionId)) {
                return null;
            }
            $stale = [];
            foreach (self::familyRows($store, $ownerId, $deviceKey) as $row) {
                $stale[$row->id] = $row;
            }
            $held = $presentedHash !== null ? $tokens->findValidByTokenHash($presentedHash) : null;
            if ($held instanceof ClientToken && $held->getScopeFamily() === self::FAMILY && UserIdResolver::idOf($held->getUser()) === $ownerId) {
                $stale[$held->getId()] = new ClientSessionRecord($held->getId(), $ownerId, $held->getCredentialId(), $held->getClientType(), self::FAMILY, $held->getDeviceKey());
            }
            if ($stale !== []) {
                // @igor-ignore - Request-scoped I/O delegate (repository call); no worker state.
                $store->removeByIds(array_keys($stale));
            }
            $tokens->save($credential);

            return $stale;
        };
        /** @var array<string, ClientSessionRecord>|null $rotated */
        $rotated = $store->inTransaction($unit);
        if ($rotated === null) {
            return null;
        }
        foreach ($rotated as $row) {
            $this->auditor->recordForUserId(ClientApiAuditAction::TokenRevoked, $ownerId, $row->credentialId, $row->clientType, $clientIp, self::REASON_ROTATED, self::FAMILY, $row->deviceKey);
        }
        $this->auditor->recordForUserId(ClientApiAuditAction::TokenIssued, $ownerId, $session->getCredentialId(), ClientType::Desktop, $clientIp, null, self::FAMILY, $deviceKey);
        $this->logger->info('TimeTrack desktop update credential issued.', ['bundle' => 'time_track', 'action' => 'update_credential_issue', 'rotated' => count($rotated)]);

        return ['token' => $plain, 'expiresAt' => $expiresAt->format(DATE_ATOM)];
    }

    /**
     * Deletes the update credentials of one device of one owner (the device was removed: its `time` session or its
     * credential revoked) and returns how many were deleted (0 with the feature off). One unit that locks the device's
     * rows first.
     *
     * @throws LogicException When the token store does not implement {@see DeviceClientTokenRepositoryInterface}
     * @throws TransientStorageFailure When the storage failed transiently: nothing was committed, retry
     */
    public function revokeForDevice(string $ownerId, string $deviceKey, ?string $clientIp, string $reason = self::REASON_DEVICE): int
    {
        if (!$this->enabled) {
            // Off: none is issued, and one issued before is refused everywhere (it expires or is purged).
            return 0;
        }
        $store = $this->store();
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        $unit = static function () use ($store, $ownerId, $deviceKey): array {
            $rows = self::familyRows($store, $ownerId, $deviceKey);
            if ($rows !== []) {
                // @igor-ignore - Request-scoped I/O delegate (repository call); no worker state.
                $store->removeByIds(array_map(static fn (ClientSessionRecord $row): string => $row->id, $rows));
            }

            return $rows;
        };
        /** @var list<ClientSessionRecord> $rows */
        $rows = $store->inTransaction($unit);
        foreach ($rows as $row) {
            $this->auditor->recordForUserId(ClientApiAuditAction::TokenRevoked, $ownerId, $row->credentialId, $row->clientType, $clientIp, $reason, self::FAMILY, $row->deviceKey);
        }
        if ($rows !== []) {
            $this->logger->info('TimeTrack desktop update credentials of a device revoked.', ['bundle' => 'time_track', 'action' => 'update_credential_revoke', 'reason' => $reason, 'count' => count($rows)]);
        }

        return count($rows);
    }

    /**
     * The client revokes the update credential it presents (`POST updates/desktop/credential/revoke`, e.g. the person removed
     * the account from the app). True when this call deleted it; false for anything else (unknown, expired, another
     * shape, feature off), with nothing written.
     */
    public function revokePresented(string $plain, ?string $clientIp): bool
    {
        if (!$this->enabled || !self::isUpdateCredential($plain)) {
            return false;
        }
        $token = $this->tokens->findValidByTokenHash(ClientAuthService::hashToken($plain));
        if (!$token instanceof ClientToken || $token->getScopeFamily() !== self::FAMILY) {
            return false;
        }
        // @igor-ignore - Request-scoped I/O delegate (repository call); no worker state.
        $this->tokens->remove($token);
        $this->auditor->record(ClientApiAuditAction::TokenRevoked, $token->getUser(), $token->getCredentialId(), $token->getClientType(), $clientIp, self::REASON_SELF, self::FAMILY, $token->getDeviceKey());
        $this->logger->info('TimeTrack desktop update credential revoked by its client.', ['bundle' => 'time_track', 'action' => 'update_credential_revoke', 'reason' => self::REASON_SELF]);

        return true;
    }

    /**
     * The token store as {@see DeviceClientTokenRepositoryInterface}.
     *
     * @throws LogicException When the configured store does not implement it
     */
    private function store(): DeviceClientTokenRepositoryInterface
    {
        if (!$this->tokens instanceof DeviceClientTokenRepositoryInterface) {
            throw new LogicException('The TimeTrack token store does not implement ' . DeviceClientTokenRepositoryInterface::class . ': desktop update credentials need it.');
        }

        return $this->tokens;
    }

    /**
     * The update credential rows of one device of one owner, read with a write lock when the store can.
     *
     * @return list<ClientSessionRecord>
     */
    private static function familyRows(DeviceClientTokenRepositoryInterface $store, string $ownerId, string $deviceKey): array
    {
        $device = $store instanceof LockingDeviceClientTokenRepositoryInterface ? $store->lockDeviceSessions($ownerId, $deviceKey) : $store->findDeviceSessions($ownerId, $deviceKey);
        $rows   = [];
        foreach ($device as $row) {
            if ($row->scopeFamily === self::FAMILY) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
