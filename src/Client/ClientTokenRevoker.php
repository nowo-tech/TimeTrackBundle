<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use LogicException;
use Nowo\TimeTrackBundle\Doctrine\DoctrineUserReferenceResolver;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientSessionRevocation;
use Nowo\TimeTrackBundle\Event\ClientSessionAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Repository\ClientSessionRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\CredentialClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\LockingCredentialClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\TransactionStateClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\UserClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\ValueObject\ClientSessionId;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_intersect;
use function array_map;
use function is_a;
use function is_int;
use function is_string;
use function random_int;
use function usleep;

/**
 * Host entry point to end client sessions (contract v0.2 §1):
 *
 * - {@see self::revokeByCredential()} ends every session of a credential at once (the user deletes an app password /
 *   device);
 * - since 1.34.0, {@see self::revokeById()} ends **one** session by its id ("sign out this device"), authorised for its
 *   owner and `security.admin_roles`, then {@see ClientSessionAccessCheckEvent};
 * - since 1.40.0, {@see self::revokeSession()} does the same with the actor given by id or {@see TimeTrackUserRef}
 *   ({@see ClientSessionRevokerInterface}, no Symfony user object);
 * - since 2.9.0, with the device token exchange on, revoking a device's `time` session ends the device's other sessions
 *   (the tokens of every family it holds) too ({@see DeviceSessionCascade}).
 *
 * - since 2.12.0, a device's desktop update credential ({@see DesktopUpdateCredentials}) ends with the device's `time`
 *   session revoked here, with its credential ({@see self::revokeByCredential()}: it shares the session's credential id)
 *   and with {@see self::revokeAllForUser()}; on its own by its session id; never with a sign-out. Without the device
 *   cascade it ends in one unit with the time session ({@see DesktopUpdateCredentials::endSession()}, audits ZNE-L3 and
 *   ZNE-v-L1), so neither a failure nor an issue racing the revocation leaves a credential behind a session gone.
 *
 * The per-request {@see ClientCredentialStateInterface} check covers everything else for session tokens (disabled user,
 * sign out everywhere, ...); {@see UpdateCredentialStateInterface} for update credentials. Stateless: safe in a FrankenPHP worker with kernel reset off.
 */
final readonly class ClientTokenRevoker implements ClientSessionRevokerInterface
{
    /** Since 2.12.1 (audit ZNJ-L1): attempts in all of the credential removal unit outside the caller's transaction. */
    public const CREDENTIAL_ATTEMPTS = 3;

    private LoggerInterface $logger;

    /**
     * Receives the token store, the auditor and (1.34.0) the session store, the dispatcher of the access check and the
     * admin roles.
     *
     * @param ClientSessionRepositoryInterface|null $sessions Store of {@see self::revokeById()} (null: the token store when it implements it)
     * @param list<string> $adminRoles `security.admin_roles`: may revoke any session (no role hierarchy)
     * @param string $userClass Since 1.40.0: `user_class` (the class of the reference built from a bare actor id)
     * @param list<class-string> $acceptedUserClasses Since 1.40.1: `accepted_user_classes` (with `user_class`, the classes a
     *                                                reference given to {@see self::revokeSession()} may name)
     * @param DeviceSessionCascade|null $deviceCascade Since 2.9.0: with `client_api.device_flow.exchange.enabled`, revoking a
     *                                                 `time` session ends every other session of its device first
     * @param DesktopUpdateCredentials|null $updateCredentials Since 2.12.0: revoking a device's `time` session by its id also
     *                                                         ends the device's desktop update credential (the device was removed)
     */
    public function __construct(
        private CredentialClientTokenRepositoryInterface $tokens,
        private ?ClientApiAuditor $auditor = null,
        private ?ClientSessionRepositoryInterface $sessions = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private array $adminRoles = [],
        ?LoggerInterface $logger = null,
        private string $userClass = '',
        private array $acceptedUserClasses = [],
        private ?DeviceSessionCascade $deviceCascade = null,
        private ?DesktopUpdateCredentials $updateCredentials = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Deletes every session token issued from the credential and returns how many were deleted.
     *
     * Since 2.9.0 (audit ZHK-M1), with the device token exchange on (`client_api.device_flow.exchange.enabled`): each
     * `time` session of the credential ends its whole device first ({@see DeviceSessionCascade::endDevice()}, reason
     * `device_revoked`) — the tokens of every family the device holds (minted by the device flow or the exchange, with
     * their own credentials) end with it and are audited `token_revoked`; the count is still the credential's own tokens.
     *
     * Since 2.10.1 (audit ZHS-1) the credential's sessions are found with a locking read
     * ({@see LockingCredentialClientTokenRepositoryInterface::lockSessionsByCredentialId()}, in its own unit: a savepoint
     * inside the caller's transaction), so a call inside a host transaction that has already read (MySQL / MariaDB
     * REPEATABLE READ) also ends the device of a time session issued after that snapshot; a store without the capability
     * keeps the plain read (call the revoker outside your own transaction with such a store).
     *
     * Since 2.12.1 (audit ZNE-v2-I1) the credential's own tokens are deleted in one unit that locks its `time` session
     * rows first, the lock an issue of a desktop update credential holds, so an update credential committed by an issue
     * racing the revocation is deleted too (on PostgreSQL READ COMMITTED a single `DELETE` missed it); see
     * {@see self::removeCredential()}.
     *
     * @param string $credentialId Host credential id (as passed to ClientAuthResult::success() or returned by the issuer)
     * @param UserInterface|null $user Owner, for the audit event
     *
     * @throws TransientStorageFailure When the credential lookup, the device cascade or the removal of the credential's
     *                                 tokens failed transiently (deadlock, lock wait timeout, MariaDB error 1020 with
     *                                 `innodb_snapshot_isolation=ON`): retry. The removal is replayed first outside your
     *                                 transaction (2.12.1, audit ZNJ-L1); inside it, it is rethrown at once. Devices already
     *                                 ended stay ended; the retry finds the rest
     */
    public function revokeByCredential(string $credentialId, ?UserInterface $user = null): int
    {
        if ($credentialId === '') {
            return 0;
        }

        $count = 0;
        if ($this->deviceCascade instanceof DeviceSessionCascade) {
            $store = $this->deviceCascade->store();
            // Audit ZHS-1 (2.10.1): on InnoDB REPEATABLE READ (MariaDB innodb_snapshot_isolation=OFF) and PostgreSQL READ
            // COMMITTED a locking read sees the latest committed rows whatever the caller's snapshot, so a time session
            // issued after an older host snapshot is found too (not on PostgreSQL REPEATABLE READ / SERIALIZABLE, ZHT-1;
            // MariaDB snapshot isolation ON fails with 1020 -> TransientStorageFailure). Not one unit with the removal
            // below (ZHT-2): a sign-in + exchange committing in between can leave family tokens. Its locks are the credential's rows (its time rows
            // first, as in endDevice()); inside a host transaction they are kept until the host ends it.
            /** @var list<ClientSessionRecord> $sessions */
            $sessions = $store instanceof LockingCredentialClientTokenRepositoryInterface
                ? $store->inTransaction(static fn (): array => $store->lockSessionsByCredentialId($credentialId))
                : $store->findSessionsByCredentialId($credentialId);
            foreach ($sessions as $session) {
                if ($session->scopeFamily === DeviceScopeFamily::TIME && $this->deviceCascade->endDevice($session->ownerId, $session->deviceKey ?? $session->id, $session->id, null, DeviceSessionCascade::REASON_REVOKED)) {
                    ++$count;
                }
            }
        }
        $count += $this->removeCredential($credentialId);
        $this->auditor?->record(ClientApiAuditAction::CredentialRevoked, $user, $credentialId, null, null);

        return $count;
    }

    /**
     * Since 1.34.0: ends one client session (its Bearer token stops authenticating at once) as the actor.
     *
     * Granted for the session owner and for a user with one of `security.admin_roles`; then
     * {@see ClientSessionAccessCheckEvent} (`nowo_time_track.client_session.access_check`, action `revoke`) may grant or
     * deny. Idempotent: an unknown, malformed, expired-and-purged or already revoked id, and a session the actor may not
     * revoke, all answer {@see ClientSessionRevocation::NotFound} with nothing written — a caller learns nothing about a
     * session that is not theirs. A real revocation dispatches the audit event `session_revoked`
     * ({@see ClientApiAuditAction::SessionRevoked}, user = the owner, reason `owner` or `other`); a listener that throws
     * is logged and does not undo it.
     *
     * The write is one `DELETE` statement (nothing is flushed, cleared or reset; no entity is loaded into any manager).
     * Two concurrent calls for one session: one gets `Revoked`, the other `NotFound`. With the Doctrine store a lock
     * conflict (deadlock, lock wait timeout) propagates as `Nowo\TransactionContract\TransientStorageFailure` (Retry-After
     * hint) with nothing committed (REQ-RUNTIME-003 rule 6: `CONFLICT_001`, retry safe); inside the host's open
     * transaction the host's commit or rollback decides, as with any other write of the bundle.
     *
     * @param ClientSessionId|string $sessionId The session id (`ClientToken::getId()`)
     * @param UserInterface $actor The user asking (owner or admin)
     *
     * @throws LogicException when the configured token store cannot look up sessions by id
     * @throws TransientStorageFailure when the storage failed transiently (deadlock, lock wait timeout): nothing was committed, retry
     */
    public function revokeById(ClientSessionId|string $sessionId, UserInterface $actor): ClientSessionRevocation
    {
        return $this->revoke($sessionId, TimeTrackUserRefs::fromUser($actor), UserIdResolver::idOf($actor), $actor->getRoles());
    }

    /**
     * Since 1.40.0: {@see self::revokeById()} with the actor given by id or {@see TimeTrackUserRef}
     * ({@see ClientSessionRevokerInterface::revokeSession()}). A bare id is the owner rule only (no roles); a reference
     * carries its role names for `security.admin_roles` (the user object's, when it carries one); a reference whose user
     * object has another id than the reference is answered `NotFound`.
     *
     * Since 1.40.1 (audit ZAN-5) a reference whose class is neither `user_class` nor one of `accepted_user_classes` (nor a
     * subclass of them; `''` = unknown is accepted) is answered `NotFound`: another principal (an API client, an admin
     * entity) whose id equals a user's id is not that user. A revoker built without `user_class` does not check it.
     *
     * **Roles of a reference without a user object are trusted as given** (`TimeTrackUserRef::ofId(…, $roles)`): build them
     * from the current security user at call time, never from a queued message, a cache or request input.
     *
     * @throws LogicException when the configured token store cannot look up sessions by id
     * @throws TransientStorageFailure when the storage failed transiently (deadlock, lock wait timeout): nothing was committed, retry
     */
    public function revokeSession(ClientSessionId|string $sessionId, TimeTrackUserRef|string|int $actor): ClientSessionRevocation
    {
        if (!$actor instanceof TimeTrackUserRef) {
            $id = is_int($actor) ? (string) $actor : $actor;
            if ($id === '' || !DoctrineUserReferenceResolver::isExactId($id)) {
                return ClientSessionRevocation::NotFound;
            }

            return $this->revoke($sessionId, TimeTrackUserRef::ofId($this->userClass, $id), $id, []);
        }
        $object = $actor->user();
        if ($actor->id === null || !$this->isUserClass($actor->userClass) || ($object !== null && UserIdResolver::idOf($object) !== $actor->id)) {
            return ClientSessionRevocation::NotFound;
        }

        return $this->revoke($sessionId, $actor, $actor->id, $object instanceof UserInterface ? $object->getRoles() : $actor->roles);
    }

    /**
     * Since 1.35.0: ends every client session of a user ("sign out everywhere": every app must sign in again) and returns
     * how many were ended. The host authorises the call, as for {@see self::revokeByCredential()}. One `DELETE` statement
     * (nothing is flushed, cleared or reset); a lock conflict propagates as `TransientStorageFailure` with nothing committed.
     * Since 2.13.1 the bundle's Doctrine store reads and deletes again until no token of the user is left (so a token
     * committed while the call waited is ended too), and replays a transient failure outside the caller's transaction.
     *
     * @param string $userId The user id (as `TimeTrackUserRef::$id`), compared byte for byte
     *
     * @throws LogicException when the configured token store cannot delete a user's sessions
     * @throws TransientStorageFailure when the storage failed transiently: nothing was committed, retry
     */
    public function revokeAllForUser(string $userId): int
    {
        if (!$this->tokens instanceof UserClientTokenRepositoryInterface) {
            throw new LogicException('The TimeTrack token store does not implement ' . UserClientTokenRepositoryInterface::class . ': it cannot revoke every session of a user.');
        }
        // @igor-ignore - Request-scoped value or I/O delegate (repository call); no worker state.
        $count = $this->tokens->removeByUserId($userId);
        if ($count > 0) {
            $this->auditor?->recordForUserId(ClientApiAuditAction::SessionRevoked, $userId, null, null, null, 'all');
        }
        $this->logger->info('TimeTrack client sessions of a user revoked.', ['bundle' => 'time_track', 'action' => 'client_sessions_revoke_all', 'count' => $count]);

        return $count;
    }

    /**
     * @param array<string> $roles The actor's role names (no hierarchy)
     */
    private function revoke(ClientSessionId|string $sessionId, TimeTrackUserRef $actorRef, ?string $actorId, array $roles): ClientSessionRevocation
    {
        $id = is_string($sessionId) ? ClientSessionId::tryFromString($sessionId) : $sessionId;
        if (!$id instanceof ClientSessionId) {
            return ClientSessionRevocation::NotFound;
        }
        $store   = $this->sessionStore();
        $session = $store->findSessionById($id->toString());
        if (!$session instanceof ClientSessionRecord) {
            return ClientSessionRevocation::NotFound;
        }
        $isOwner = $actorId !== null && $actorId === $session->ownerId;
        if (!$this->isGranted($actorRef, $roles, $session, $isOwner)) {
            $this->logger->info('TimeTrack client session revocation refused.', ['bundle' => 'time_track', 'action' => 'client_session_revoke', 'reason' => 'forbidden']);

            return ClientSessionRevocation::NotFound;
        }
        // Since 2.9.0 (device token exchange): the device's other sessions (its family tokens) end with its time session,
        // in one unit that locks the time token first (audit ZHK-L1): a failure deletes nothing and may be retried.
        if ($this->deviceCascade instanceof DeviceSessionCascade && $session->scopeFamily === DeviceScopeFamily::TIME) {
            $removed = $this->deviceCascade->endDevice($session->ownerId, $session->deviceKey ?? $session->id, $session->id, null, DeviceSessionCascade::REASON_REVOKED);
        } else {
            // Since 2.12.0 (audits ZNE-L3, ZNE-v-L1): without the device cascade, a time session and its device's update
            // credentials end in one unit (session row locked first), so an issue racing the revocation mints nothing
            // and a failure commits nothing (retry safe).
            $ended = $session->scopeFamily === DeviceScopeFamily::TIME ? $this->updateCredentials?->endSession($session) : null;
            // @igor-ignore - Request-scoped value or I/O delegate (repository call); no worker state.
            $removed = $ended ?? $store->removeSessionById($session->id) > 0;
        }
        if (!$removed) {
            // A concurrent call revoked it first (or the purge removed it): the same answer as an unknown id.
            return ClientSessionRevocation::NotFound;
        }
        try {
            $this->auditor?->recordForUserId(ClientApiAuditAction::SessionRevoked, $session->ownerId, $session->credentialId, $session->clientType, null, $isOwner ? 'owner' : 'other', $session->scopeFamily);
        } catch (Throwable $exception) {
            $this->logger->warning('TimeTrack client session audit listener failed.', ['bundle' => 'time_track', 'action' => 'client_session_revoke', 'exception' => $exception::class]);
        }
        $this->logger->info('TimeTrack client session revoked.', ['bundle' => 'time_track', 'action' => 'client_session_revoke', 'client' => $session->clientType->value]);

        return ClientSessionRevocation::Revoked;
    }

    /**
     * Since 2.12.1 (audit ZNE-v2-I1): deletes every token of the credential. With a store that implements
     * {@see LockingCredentialClientTokenRepositoryInterface} it is one unit in the issue's lock order: the credential's
     * `time` session rows are locked first (`lockRowById()`, in id order, as {@see DesktopUpdateCredentials::issueFor()}
     * and {@see DesktopUpdateCredentials::endSession()} lock the session row first), then the credential's rows are
     * deleted, then read again with a locking read and whatever another unit committed meanwhile is deleted by id.
     *
     * - An issue that holds a session row lock: the revocation waits for it, and its delete (a new statement: on
     *   PostgreSQL READ COMMITTED a new snapshot, on InnoDB a current read) sees the update credential the issue
     *   committed. The locking read again covers a session committed between the read and the delete, whose issue the
     *   delete waited for (PostgreSQL re-checks only the rows of its statement snapshot).
     * - The revocation holds the row lock first: the issue's `lockRowById()` waits, then finds the session gone and mints
     *   nothing.
     *
     * A failure commits nothing (retry safe). Since 2.12.1 (audit ZNJ-L1), outside a transaction of the caller (since
     * 2.12.2, audit ZNJ-v-I1, only a store that implements {@see TransactionStateClientTokenRepositoryInterface} and has
     * none open; a store without that capability is never replayed, as {@see DesktopUpdateCredentials::issueFor()} treats
     * it) a {@see TransientStorageFailure} replays the unit, up to {@see self::CREDENTIAL_ATTEMPTS} attempts
     * in all. Each attempt opens a fresh read view. That covers MariaDB 11.6.2+ with `innodb_snapshot_isolation=ON` (the
     * 11.8 default): there the delete meets the update credential an issue committed after the unit's first read, and
     * fails with error 1020. It also covers the retry-safe deadlocks of two time sessions of one credential on one device
     * (ZNJ-I1) and of two revocations of one credential (ZNJ-I2). Inside the caller's transaction the failure is
     * rethrown: the storage may have rolled back the caller's work too. A store without the capability keeps the single
     * {@see CredentialClientTokenRepositoryInterface::removeByCredentialId()} statement.
     *
     * @throws TransientStorageFailure When the storage failed transiently on the last attempt, or once inside the
     *                                 caller's transaction (deadlock, lock wait timeout, MariaDB error 1020): nothing was
     *                                 committed, retry
     */
    private function removeCredential(string $credentialId): int
    {
        $store = $this->tokens;
        if (!$store instanceof LockingCredentialClientTokenRepositoryInterface) {
            // @igor-ignore - Request-scoped value or I/O delegate (repository call); no worker state.
            return $store->removeByCredentialId($credentialId);
        }
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        $unit = static function () use ($store, $credentialId): int {
            foreach ($store->findSessionsByCredentialId($credentialId) as $session) {
                if ($session->scopeFamily === DeviceScopeFamily::TIME) {
                    $store->lockRowById($session->id);
                }
            }
            // @igor-ignore - Request-scoped I/O delegate (repository call); no worker state.
            $count = $store->removeByCredentialId($credentialId);
            $left  = array_map(static fn (ClientSessionRecord $row): string => $row->id, $store->lockSessionsByCredentialId($credentialId));
            if ($left !== []) {
                // @igor-ignore - Request-scoped I/O delegate (repository call); no worker state.
                $count += $store->removeByIds($left);
            }

            return $count;
        };

        // Audit ZNJ-L1: outside the caller's transaction a transient failure is replayed (a fresh read view each time).
        // Since 2.12.2 (audit ZNJ-v-I1) only when the store says no transaction is open, as issueFor() decides it.
        $outermost = $store instanceof TransactionStateClientTokenRepositoryInterface && !$store->isTransactionActive();
        for ($attempt = 1;; ++$attempt) {
            try {
                return $store->inTransaction($unit);
            } catch (TransientStorageFailure $failure) {
                if (!$outermost || $attempt >= self::CREDENTIAL_ATTEMPTS) {
                    throw $failure;
                }
                usleep(random_int(1_000, 20_000 * $attempt)); // Full jitter, so two racing callers do not meet again.
            }
        }
    }

    /**
     * Whether a reference's class names a user: unknown (`''`), `user_class`, an accepted class or a subclass of one; any
     * class when this revoker has no `user_class`.
     */
    private function isUserClass(string $class): bool
    {
        if ($class === '' || $this->userClass === '') {
            return true;
        }
        foreach ([$this->userClass, ...$this->acceptedUserClasses] as $accepted) {
            if ($class === $accepted || is_a($class, $accepted, true)) {
                return true;
            }
        }

        return false;
    }

    private function sessionStore(): ClientSessionRepositoryInterface
    {
        if ($this->sessions instanceof ClientSessionRepositoryInterface) {
            return $this->sessions;
        }
        if ($this->tokens instanceof ClientSessionRepositoryInterface) {
            return $this->tokens;
        }

        throw new LogicException('The TimeTrack token store does not implement ' . ClientSessionRepositoryInterface::class . ': it cannot revoke one session by its id.');
    }

    /**
     * @param array<string> $roles
     */
    private function isGranted(TimeTrackUserRef $actorRef, array $roles, ClientSessionRecord $session, bool $isOwner): bool
    {
        $granted = $isOwner || array_intersect($this->adminRoles, $roles) !== [];
        if (!$this->eventDispatcher instanceof EventDispatcherInterface) {
            return $granted;
        }
        $event = new ClientSessionAccessCheckEvent($actorRef, $session->id, $session->ownerId, $session->credentialId, $session->clientType, ClientSessionAccessCheckEvent::ACTION_REVOKE, $granted);
        $this->eventDispatcher->dispatch($event, TimeTrackEvents::CLIENT_SESSION_ACCESS_CHECK);

        return $event->isGranted();
    }
}
