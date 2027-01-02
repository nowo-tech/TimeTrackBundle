<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Service;

use DateInterval;
use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientAccountChecker;
use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientApiSettings;
use Nowo\TimeTrackBundle\Client\ClientApiSettingsProviderInterface;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Client\ClientAuthResult;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesProviderInterface;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesResolver;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityResolver;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\SignInMethods;
use Nowo\TimeTrackBundle\Doctrine\ManagedEntityRefresher;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Integration\PassThroughUserReferenceResolver;
use Nowo\TimeTrackBundle\Port\Internal\UserReferenceResolverInterface;
use Nowo\TimeTrackBundle\Repository\ClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\SlidingClientTokenRepositoryInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\User\UserInterface;
use Throwable;

use function base64_encode;
use function hash;
use function min;
use function random_bytes;
use function rtrim;
use function strtr;

use const DATE_ATOM;

/**
 * Bearer tokens of the browser extension and the desktop app: login (issues a token, stored hashed), token
 * resolution and logout.
 *
 * Logging (REQ-OBS-001): login success / failure and logout with the client type only — never the username, the
 * password, the token (plain or hashed) or the client IP.
 *
 * Since 2.15.0 (Beacon spec 318, K2) a scope family other than `time` may set its own session windows
 * ({@see DeviceScopeFamily::$sessionIdleTtl}, {@see DeviceScopeFamily::$sessionAbsoluteTtl}), read from the family
 * registry on each call (nothing kept between requests, worker mode). They only shorten: at issue, on each slide and on
 * each read of a session token, which is refused once past them, also when it was issued before they were set.
 */
final readonly class ClientAuthService
{
    private UserReferenceResolverInterface $userReferences;

    private const LAST_USED_TOUCH_INTERVAL_SECONDS = 300;

    private ClockInterface $clock;

    private LoggerInterface $logger;

    /** Since 2.16.0: the host's scope visibility, fail closed. */
    private ClientScopeVisibilityResolver $scopeVisibility;

    /** Since 2.19.0: the allowed sign-in methods (`client_api.sign_in_methods`). */
    private SignInMethods $signInMethods;

    /**
     * @param ClientAuthenticatorInterface $authenticator Checks the client credentials
     * @param ClientTokenRepositoryInterface $tokenRepository Stores the hashed tokens
     * @param int $tokenTtlSeconds Lifetime of an issued token
     * @param ManagerRegistry|null $managerRegistry Refreshes the token user in worker mode
     * @param ClockInterface|null $clock Time source (defaults to the system clock)
     * @param LoggerInterface|null $logger Operational log (defaults to no logging)
     * @param ClientAccountChecker|null $accountChecker Since 1.29: refuses the login of a refused account (no check when null)
     * @param ClientApiSettingsProviderInterface|null $settingsProvider Since 2.7.0: the sliding-expiry switch and windows, read on every use (null = fixed expiry, as up to 2.6)
     * @param ClientScopeVisibilityInterface|null $scopeVisibility Since 2.16.0: the time scopes a password login may grant the person (null = every scope)
     * @param DeviceScopeFamilyRegistry|null $families Since 2.15.0: the families whose own session windows apply to their tokens (null = the `clients.*` windows for every family, as up to 2.14)
     * @param SignInMethods|null $signInMethods Since 2.19.0 (Beacon #160): the allowed sign-in methods (null = {@see SignInMethods::DEFAULTS})
     */
    public function __construct(
        private ClientAuthenticatorInterface $authenticator,
        private ClientTokenRepositoryInterface $tokenRepository,
        private int $tokenTtlSeconds,
        private ?ManagerRegistry $managerRegistry = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
        ?UserReferenceResolverInterface $userReferences = null,
        private ?ClientAccountChecker $accountChecker = null,
        private ?ClientCapabilitiesResolver $capabilities = null,
        private ?ClientApiSettingsProviderInterface $settingsProvider = null,
        private ?DeviceScopeFamilyRegistry $families = null,
        ?ClientScopeVisibilityInterface $scopeVisibility = null,
        ?SignInMethods $signInMethods = null,
    ) {
        $this->signInMethods   = $signInMethods ?? new SignInMethods();
        $this->clock           = $clock ?? new NativeClock();
        $this->logger          = $logger ?? new NullLogger();
        $this->scopeVisibility = new ClientScopeVisibilityResolver($scopeVisibility, $this->logger);
        $this->userReferences  = $userReferences ?? new PassThroughUserReferenceResolver();
    }

    /**
     * Checks the credentials and issues a Bearer token.
     *
     * @param string $username Login name (never logged)
     * @param string $password Plain password (never logged)
     * @param ClientType $clientType Client asking for the token
     *
     * Since 2.4.0 (audit ZDB-I2) the host's capabilities provider is asked too, as by `POST login`: a person who may not
     * use time tracking gets no token (null, like bad credentials; `POST login` answers `403 module_forbidden` instead).
     * Since 2.19.0 the session records the sign-in method `app_password` ({@see SignInMethods::APP_PASSWORD}).
     *
     * @return array{token: string, expiresAt: string, scopes: list<string>, scopeFamily: string}|null The plain token, its expiry and scopes (since 2.2.0 and its scope family, `time`), or null on bad credentials (since 2.4.0 also when the person may not use time tracking)
     */
    public function login(string $username, string $password, ClientType $clientType): ?array
    {
        $result = $this->authenticate($username, $password, $clientType);
        if (!$result instanceof ClientAuthResult || !$this->mayGrantTime($result->requireUser())) {
            return null;
        }
        $scopes = $this->passwordScopes($result->requireUser(), $result);

        return $scopes === null ? null : $this->issueToken($result->requireUser(), $clientType, $result->getCredentialId(), $scopes, SignInMethods::APP_PASSWORD);
    }

    /**
     * Since 2.16.0 (Beacon 2026-12-23): the time scopes a password login grants the person: the authenticator's scopes
     * without `monitoring:write` (1.26), cut down to those the person may hold
     * ({@see ClientScopeVisibilityInterface}, fail closed). Null when the host hid every one of them (no token: `POST
     * login` answers `403 module_forbidden`). Since 2.18.0 `identity:read` is never granted here, and an authenticator
     * whose scopes are only ones a password login drops gets no token either (null; before 2.18.0 an empty token).
     *
     * @return list<ClientScope>|null
     */
    public function passwordScopes(UserInterface $user, ClientAuthResult $result): ?array
    {
        $scopes = ClientScope::grantableByPassword($result->getScopes());
        $values = ClientScope::values($scopes);
        // Since 2.18.0 (Beacon #797, audit ZWB-6): a password login never issues an identity token, nor an empty token
        // (an empty `desktop` token would count as an identity token once the identity scope is on).
        if ($values === []) {
            return null;
        }
        $visible = $this->scopeVisibility->visibleScopes($user, DeviceScopeFamily::TIME, $values);
        if ($visible === []) {
            return null;
        }

        return ClientScope::normalize($visible);
    }

    /**
     * Since 2.4.0 (Beacon spec 262): whether a password login may grant the `time` family to the user (the host's
     * capabilities provider, asked with {@see ClientCapabilitiesProviderInterface::ANY_CONTEXT}; true without one).
     */
    public function mayGrantTime(UserInterface $user): bool
    {
        return $this->capabilities?->isEnforced() !== true || $this->capabilities->canGrant($user, DeviceScopeFamily::TIME);
    }

    /**
     * Checks the credentials through the host authenticator (logs success / failure without personal data).
     *
     * @return ClientAuthResult|null The successful result, or null on bad credentials
     */
    public function authenticate(string $username, string $password, ClientType $clientType): ?ClientAuthResult
    {
        $result = $this->authenticator->authenticate($username, $password);
        // Since 1.29 (audit SO-L1): a disabled, locked or expired account gets no token (same answer as bad credentials).
        if (!$result instanceof ClientAuthResult || !$result->isSuccess() || !$this->accountActive($result)) {
            $this->logger->notice('TimeTrack client login failed.', $this->context('client_login', $clientType));

            return null;
        }

        $this->logger->info('TimeTrack client login succeeded.', $this->context('client_login', $clientType));

        return $result;
    }

    /**
     * Resolves the user of a valid (not expired) Bearer token and refreshes its last-used time every 5 minutes.
     *
     * @param string $plainToken Token sent by the client
     *
     * @return UserInterface|null The token user, or null for an unknown or expired token
     */
    public function resolveUser(string $plainToken): ?UserInterface
    {
        $user = $this->resolveToken($plainToken)?->getUser();

        return $user instanceof UserInterface ? $user : null;
    }

    /**
     * Resolves a valid (not expired) Bearer token whose owner is a security user (refreshed in worker mode) and
     * refreshes its last-used time every 5 minutes.
     *
     * @param string $plainToken Token sent by the client
     *
     * @return ClientToken|null The token, or null for an unknown or expired token
     */
    public function resolveToken(string $plainToken): ?ClientToken
    {
        $entity = $this->findToken($plainToken);
        if ($entity instanceof ClientToken) {
            $this->touchIfStale($entity);
        }

        return $entity;
    }

    /**
     * Since 1.29: like {@see self::resolveToken()} without the last-used update, so the API guard can run the account
     * check first (audit SO-I1) and then call {@see self::touchIfStale()}.
     *
     * @param string $plainToken Token sent by the client
     *
     * @return ClientToken|null The token (user refreshed in worker mode), or null for an unknown or expired token
     */
    public function findToken(string $plainToken): ?ClientToken
    {
        // Since 2.12.0 (deny by default): a desktop update credential is never a session token, whatever the route.
        if (DesktopUpdateCredentials::isUpdateCredential($plainToken)) {
            return null;
        }

        return $this->findByHash($plainToken, false);
    }

    /**
     * Since 2.12.0: the valid (not expired) desktop update credential ({@see DesktopUpdateCredentials}) the client
     * presented, its owner a security user (refreshed in worker mode); null for anything else — a session token
     * included. Only {@see ClientApiGuard::authenticateUpdater()} asks for it. Writes nothing.
     */
    public function findUpdateCredential(string $plainToken): ?ClientToken
    {
        return DesktopUpdateCredentials::isUpdateCredential($plainToken) ? $this->findByHash($plainToken, true) : null;
    }

    /**
     * The valid token with the plain value's hash whose family is (or, for a session token, is not) the update
     * credential's, its owner a security user (refreshed in worker mode).
     */
    private function findByHash(string $plainToken, bool $updateCredential): ?ClientToken
    {
        $entity = $this->tokenRepository->findValidByTokenHash(self::hashToken($plainToken));
        if (!$entity instanceof ClientToken || ($entity->getScopeFamily() === DesktopUpdateCredentials::FAMILY) !== $updateCredential) {
            return null;
        }
        // Since 2.15.0 (K2): past its family's own windows a token is expired, also one issued before they were set.
        if (!$updateCredential && $this->expiredByFamily($entity)) {
            return null;
        }

        $user = $entity->getUser();
        if (!$user instanceof UserInterface) {
            return null;
        }

        ManagedEntityRefresher::refresh($this->managerRegistry, $user);

        return $entity;
    }

    /**
     * Revokes a Bearer token (no-op for an unknown or expired token).
     *
     * @param string $plainToken Token sent by the client
     * @param string|null $scopeFamily Since 2.2.0: revoke only a token of this scope family (null = any family); the time
     *                                 API's `logout` passes `time`, so a token of another family is left alone there
     *
     * @return ClientToken|null The revoked token (detached), or null when nothing was revoked
     */
    public function logout(string $plainToken, ?string $scopeFamily = null): ?ClientToken
    {
        $entity = $this->tokenRepository->findValidByTokenHash(self::hashToken($plainToken));
        // Since 2.12.0: a desktop update credential is never revoked by a sign-out (see DesktopUpdateCredentials::revokePresented()).
        if (!$entity instanceof ClientToken || $entity->getScopeFamily() === DesktopUpdateCredentials::FAMILY || ($scopeFamily !== null && $entity->getScopeFamily() !== $scopeFamily)) {
            return null;
        }

        // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
        $this->tokenRepository->remove($entity);
        $this->logger->info('TimeTrack client token revoked.', $this->context('client_logout', $entity->getClientType()));

        return $entity;
    }

    /**
     * Issues a `time` session token linked to a host credential (login and device flow).
     *
     * @param UserInterface $user Token owner
     * @param ClientType $clientType Client holding the token
     * @param string|null $credentialId Host credential the token comes from
     * @param list<ClientScope>|null $scopes Granted scopes (null = the default scopes; an empty list grants none)
     * @param string|null $signInMethod Since 2.19.0 (Beacon #160): how the session was started ({@see SignInMethods}; null = not recorded, listed as `unknown`)
     *
     * @throws InvalidArgumentException Since 2.19.0: `$signInMethod` is not one of `client_api.sign_in_methods` (nothing issued)
     *
     * @return array{token: string, expiresAt: string, scopes: list<string>, scopeFamily: string}
     */
    public function issueToken(UserInterface $user, ClientType $clientType, ?string $credentialId = null, ?array $scopes = null, ?string $signInMethod = null): array
    {
        return $this->issueFamilyToken($user, $clientType, $credentialId, DeviceScopeFamily::TIME, ClientScope::values(ClientScope::normalize($scopes)), signInMethod: $signInMethod === null ? null : $this->signInMethods->assertAllowed($signInMethod));
    }

    /**
     * Since 2.2.0 (Beacon Desktop BD-2): issues a session token of one scope family (device flow). The family and its
     * scopes were checked against the registered families by the caller.
     *
     * @param UserInterface $user Token owner
     * @param ClientType $clientType Client holding the token
     * @param string|null $credentialId Host credential the token comes from
     * @param string $scopeFamily Scope family of the token
     * @param list<string> $scopes Granted scope values of that family (an empty list grants none)
     * @param string|null $deviceKey Device key that groups the device's tokens
     * @param string|null $clientName Name the device gave
     * @param DateTimeImmutable|null $notAfter Since 2.9.0 (audit ZHK-I2): the latest expiry of the token (the device token
     *                                         exchange passes the time token's own expiry; null = the full TTL)
     *
     * Since 2.15.0 the expiry is also capped at the family's own idle window and cap, when it sets them.
     * @param DateTimeImmutable|null $originIssuedAt Since 2.15.0 (audit ZPH-1): when the device's session of the family
     *                                               began (the exchange passes {@see self::exchangeLineage()}; null = now):
     *                                               the family's cap counts from it
     * @param DateTimeImmutable|null $lastUsedAt Since 2.15.0 (audit ZPH-1): the device's last use of the family (null = now):
     *                                           the family's idle window counts from it
     * @param string|null $signInMethod Since 2.19.0 (Beacon #160): how the session was started ({@see SignInMethods}; null =
     *                                  not recorded, listed as `unknown`). Stored as given when well-formed: the kit passes
     *                                  a value checked against `client_api.sign_in_methods` when the session began
     *                                  ({@see self::issueToken()}, {@see DeviceAuthorizationService::approve()}) or the one
     *                                  the device's session already holds (poll, device token exchange, update credential),
     *                                  so a value removed from the list later never breaks a device that holds it
     *
     * @throws InvalidArgumentException Since 2.19.0: `$signInMethod` is not well-formed ({@see SignInMethods::PATTERN}; nothing issued)
     *
     * @return array{token: string, expiresAt: string, scopes: list<string>, scopeFamily: string}
     */
    public function issueFamilyToken(UserInterface $user, ClientType $clientType, ?string $credentialId, string $scopeFamily, array $scopes, ?string $deviceKey = null, ?string $clientName = null, ?DateTimeImmutable $notAfter = null, ?DateTimeImmutable $originIssuedAt = null, ?DateTimeImmutable $lastUsedAt = null, ?string $signInMethod = null): array
    {
        if ($signInMethod !== null) {
            SignInMethods::assertWellFormed($signInMethod);
        }
        $plainToken = $this->generatePlainToken();
        $now        = $this->clock->now();
        // @igor-ignore - DateTimeImmutable::add() returns a new instance; the clock value is not mutated.
        $expiresAt = $now->add(new DateInterval('PT' . $this->initialTtl($scopeFamily) . 'S'));
        if ($notAfter instanceof DateTimeImmutable && $notAfter < $expiresAt) {
            $expiresAt = $notAfter;
        }
        $origin   = $originIssuedAt instanceof DateTimeImmutable && $originIssuedAt < $now ? $originIssuedAt : $now;
        $lastUsed = $lastUsedAt instanceof DateTimeImmutable && $lastUsedAt < $now ? $lastUsedAt : null;
        $family   = $this->windowedFamily($scopeFamily);
        if ($family instanceof DeviceScopeFamily) {
            $windowEnd = $this->windowEnd($family, $origin, $lastUsed ?? $now);
            $expiresAt = $windowEnd instanceof DateTimeImmutable && $windowEnd < $expiresAt ? $windowEnd : $expiresAt;
        }
        $token = new ClientToken(
            self::hashToken($plainToken),
            $expiresAt,
            $this->userReferences->reference($user),
            $clientType,
            $now,
            $credentialId,
            $scopes,
            $scopeFamily,
            $deviceKey,
            $clientName,
            $family instanceof DeviceScopeFamily ? $origin : null,
            $family instanceof DeviceScopeFamily ? $lastUsed : null,
            $signInMethod,
        );
        $this->tokenRepository->save($token);

        return [
            'token'       => $plainToken,
            'expiresAt'   => $expiresAt->format(DATE_ATOM),
            'scopes'      => $token->getScopeValues(),
            'scopeFamily' => $scopeFamily,
        ];
    }

    /**
     * SHA-256 of a plain token: the only form stored in the database.
     *
     * @param string $plainToken Token sent by the client
     *
     * @return string Hex digest
     */
    public static function hashToken(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    private function generatePlainToken(): string
    {
        // Audit ZNE-I2 (2.12.0): never the desktop update credential's prefix, which findToken() refuses.
        do {
            $plain = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        } while (DesktopUpdateCredentials::isUpdateCredential($plain));

        return $plain;
    }

    /**
     * Since 1.29 (public): refreshes the last-used time of a token every 5 minutes.
     *
     * Since 2.7.0 it returns whether it refreshed it. It never moves the expiry (audit ZFZ-L3: {@see self::resolveToken()}
     * and {@see self::resolveUser()} run no account or credential check); the API guard slides the expiry with
     * {@see self::slideExpiry()} only once a request passed every check (audit ZFZ-L2).
     *
     * @return bool Whether the last-used time was refreshed (false within 5 minutes of the previous refresh)
     */
    public function touchIfStale(ClientToken $entity): bool
    {
        $lastUsed = $entity->getLastUsedAt();
        $now      = $this->clock->now();

        if ($lastUsed instanceof DateTimeImmutable && ($now->getTimestamp() - $lastUsed->getTimestamp()) < self::LAST_USED_TOUCH_INTERVAL_SECONDS) {
            return false;
        }

        $entity->touch($now);
        $this->tokenRepository->save($entity);

        return true;
    }

    /**
     * Since 2.7.0: slides the expiry of a token that just passed every check of a request (call it when
     * {@see self::touchIfStale()} refreshed the token, so at most every 5 minutes), when `clients.session_sliding` is on
     * (read from the settings port on each call; off by default). The expiry moves to min(now +
     * `session_idle_ttl`, issued + `session_absolute_ttl`) through one conditional update
     * ({@see SlidingClientTokenRepositoryInterface}): never shortened, never past the absolute cap, never for an expired
     * or revoked (deleted) token. Nothing is kept between requests (worker mode).
     *
     * @return bool Whether the expiry moved
     */
    public function slideExpiry(ClientToken $entity): bool
    {
        $settings = $this->settingsProvider?->getSettings();
        if ($settings?->sessionSliding !== true || !$this->tokenRepository instanceof SlidingClientTokenRepositoryInterface) {
            return false;
        }
        $now = $this->clock->now();
        try {
            $expiresAt = $this->slidingExpiryOf($entity, $now, $settings);
        } catch (Throwable $failure) {
            // Since 2.15.0 (audit ZPH-5): a failing family registry never slides (fail closed), logged without the token.
            $this->logger->error('TimeTrack client token not renewed: the scope family registry failed.', ['bundle' => 'time_track', 'action' => 'client_token_slide', 'family' => $entity->getScopeFamily(), 'exception' => $failure::class]);

            return false;
        }
        if ($expiresAt <= $now || $expiresAt <= $entity->getExpiresAt()) {
            return false;
        }

        return $this->tokenRepository->slideExpiry($entity->getId(), $now, $expiresAt);
    }

    /**
     * Since 2.7.0: the expiry a token used at `$now` slides to (min of the idle window and the absolute cap).
     *
     * Since 2.15.0 the windows of the token's family apply when shorter.
     */
    public function slidingExpiryOf(ClientToken $entity, DateTimeImmutable $now, ClientApiSettings $settings): DateTimeImmutable
    {
        $family      = $this->windowedFamily($entity->getScopeFamily());
        $idleSeconds = min($settings->sessionIdleTtlSeconds, $family->sessionIdleTtl ?? $settings->sessionIdleTtlSeconds);
        $capSeconds  = min($settings->sessionAbsoluteTtlSeconds, $family->sessionAbsoluteTtl ?? $settings->sessionAbsoluteTtlSeconds);
        // @igor-ignore - DateTimeImmutable::add() returns a new instance; the clock value is not mutated.
        $idle = $now->add(new DateInterval('PT' . $idleSeconds . 'S'));
        // @igor-ignore - DateTimeImmutable::add() returns a new instance; the entity value is not mutated.
        $absolute = $entity->getIssuedAt()->add(new DateInterval('PT' . $capSeconds . 'S'));
        // Since 2.15.0 (audit ZPH-1): the family's cap counts from the start of the device's session of the family.
        if ($family?->sessionAbsoluteTtl !== null) {
            // @igor-ignore - DateTimeImmutable::add() returns a new instance; the entity value is not mutated.
            $origin   = $entity->getSessionOriginAt()->add(new DateInterval('PT' . $family->sessionAbsoluteTtl . 'S'));
            $absolute = $origin < $absolute ? $origin : $absolute;
        }

        return $idle < $absolute ? $idle : $absolute;
    }

    /**
     * Since 2.15.0 (audit ZPH-1): what a token of a family minted by the device token exchange inherits, so the family's
     * windows hold for the device and not for each minted token: the start of the device's session of the family (the
     * latest start among its live tokens of the family; without any, the time token's own start) and the device's last
     * use of the family (the latest last use among them; without any, none).
     *
     * Null when the exchange may not give the family now: the device's tokens of the family are all past the family's
     * windows, or the inherited start is past the family's cap. The device then needs an approval. A family without
     * windows inherits nothing (as up to 2.14). Sessions whose issue time a store did not read are not counted.
     *
     * @param iterable<ClientSessionRecord> $sessions The device's sessions, as read before the rotation
     *
     * @return array{originIssuedAt: DateTimeImmutable|null, lastUsedAt: DateTimeImmutable|null}|null
     */
    public function exchangeLineage(string $scopeFamily, ClientToken $timeToken, iterable $sessions): ?array
    {
        $family = $this->windowedFamily($scopeFamily);
        if (!$family instanceof DeviceScopeFamily) {
            return ['originIssuedAt' => null, 'lastUsedAt' => null];
        }
        $now      = $this->clock->now();
        $known    = false;
        $origin   = null;
        $lastUsed = null;
        foreach ($sessions as $session) {
            if ($session->scopeFamily !== $scopeFamily || !$session->issuedAt instanceof DateTimeImmutable) {
                continue;
            }
            $known         = true;
            $sessionOrigin = $session->originIssuedAt instanceof DateTimeImmutable && $session->originIssuedAt < $session->issuedAt ? $session->originIssuedAt : $session->issuedAt;
            $sessionUse    = $session->lastUsedAt ?? $session->issuedAt;
            $end           = $this->windowEnd($family, $sessionOrigin, $sessionUse);
            if ($session->expiresAt instanceof DateTimeImmutable && (!$end instanceof DateTimeImmutable || $session->expiresAt < $end)) {
                $end = $session->expiresAt;
            }
            if ($end instanceof DateTimeImmutable && $end <= $now) {
                continue;
            }
            $origin   = !$origin instanceof DateTimeImmutable || $sessionOrigin > $origin ? $sessionOrigin : $origin;
            $lastUsed = !$lastUsed instanceof DateTimeImmutable || $sessionUse > $lastUsed ? $sessionUse : $lastUsed;
        }
        if (!$origin instanceof DateTimeImmutable) {
            if ($known) {
                return null;
            }
            $origin = $timeToken->getSessionOriginAt();
        }
        $end = $this->windowEnd($family, $origin, $lastUsed ?? $now);

        return $end instanceof DateTimeImmutable && $end <= $now ? null : ['originIssuedAt' => $origin, 'lastUsedAt' => $lastUsed];
    }

    /**
     * Since 2.15.0: the earlier of the start plus the family's cap and the last use plus its idle window (null = neither set).
     */
    private function windowEnd(DeviceScopeFamily $family, DateTimeImmutable $origin, DateTimeImmutable $lastUsed): ?DateTimeImmutable
    {
        $end = null;
        if ($family->sessionAbsoluteTtl !== null) {
            // @igor-ignore - DateTimeImmutable::add() returns a new instance; the argument is not mutated.
            $end = $origin->add(new DateInterval('PT' . $family->sessionAbsoluteTtl . 'S'));
        }
        if ($family->sessionIdleTtl !== null) {
            // @igor-ignore - DateTimeImmutable::add() returns a new instance; the argument is not mutated.
            $idle = $lastUsed->add(new DateInterval('PT' . $family->sessionIdleTtl . 'S'));
            $end  = !$end instanceof DateTimeImmutable || $idle < $end ? $idle : $end;
        }

        return $end;
    }

    /**
     * Since 2.15.0 (K2): when the token stops being accepted: its stored expiry, or earlier when its family sets its own
     * windows — the start of the device's session of the family plus the family's cap (audit ZPH-1: the start a token
     * minted by the exchange inherits; the issue time for any other token and for rows from before 2.15), and the last
     * use (the issue time when never used) plus the family's idle window. Never later than the stored expiry, so a family
     * window never lengthens a token. Tokens of the `time` family, of an unregistered family or of a family without its
     * own windows: the stored expiry (as up to 2.14).
     */
    public function effectiveExpiryOf(ClientToken $entity): DateTimeImmutable
    {
        $expiresAt = $entity->getExpiresAt();
        $family    = $this->windowedFamily($entity->getScopeFamily());
        $end       = $family instanceof DeviceScopeFamily ? $this->windowEnd($family, $entity->getSessionOriginAt(), $entity->getLastUsedAt() ?? $entity->getIssuedAt()) : null;

        return $end instanceof DateTimeImmutable && $end < $expiresAt ? $end : $expiresAt;
    }

    /**
     * Since 2.15.0: whether a session token is past its family's windows. Audit ZPH-5: when the family registry fails (a
     * provider throws), the token is refused like an expired one (fail closed, the same `401 invalid_token`, no oracle)
     * and the failure is logged once, without the token or the person.
     */
    private function expiredByFamily(ClientToken $entity): bool
    {
        try {
            return $this->effectiveExpiryOf($entity) <= $this->clock->now();
        } catch (Throwable $failure) {
            $this->logger->error('TimeTrack client token refused: the scope family registry failed.', ['bundle' => 'time_track', 'action' => 'client_token_family', 'family' => $entity->getScopeFamily(), 'exception' => $failure::class]);

            return true;
        }
    }

    /**
     * Lifetime of a new token: `token_ttl` (1 s to 10 years, audit ZFZ-L5), capped at `session_absolute_ttl` when sliding
     * is on (audit ZFZ-L1). Since 2.15.0 also capped at the family's own idle window and cap, sliding on or off.
     */
    private function initialTtl(string $scopeFamily): int
    {
        $ttl      = min(ClientApiSettings::SESSION_TTL_MAX, max(1, $this->tokenTtlSeconds));
        $settings = $this->settingsProvider?->getSettings();
        if ($settings?->sessionSliding === true) {
            $ttl = min($ttl, $settings->sessionAbsoluteTtlSeconds);
        }
        $family = $this->windowedFamily($scopeFamily);

        return min($ttl, $family->sessionIdleTtl ?? $ttl, $family->sessionAbsoluteTtl ?? $ttl);
    }

    /**
     * Since 2.15.0: the registered family of this key when it sets its own session windows; null for `time`, the
     * desktop update credential, an unregistered family or one without windows (the registry is not asked for `time`).
     */
    private function windowedFamily(string $key): ?DeviceScopeFamily
    {
        if (!$this->families instanceof DeviceScopeFamilyRegistry || $key === DeviceScopeFamily::TIME || $key === DesktopUpdateCredentials::FAMILY) {
            return null;
        }
        $family = $this->families->get($key);

        return $family?->hasSessionWindows() === true ? $family : null;
    }

    private function accountActive(ClientAuthResult $result): bool
    {
        // 1.33.0: not the deprecated getUser() (it triggers a notice).
        $user = $result->isSuccess() ? $result->requireUser() : null;

        return !$this->accountChecker instanceof ClientAccountChecker || !$user instanceof UserInterface || $this->accountChecker->isUserActive($user);
    }

    /**
     * Log context without personal data (REQ-OBS-001).
     *
     * @return array{bundle: string, action: string, client: string}
     */
    private function context(string $action, ClientType $clientType): array
    {
        return ['bundle' => 'time_track', 'action' => $action, 'client' => $clientType->value];
    }
}
