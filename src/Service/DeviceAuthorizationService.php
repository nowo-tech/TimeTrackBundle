<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Service;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\RetryableException;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientAccountChecker;
use Nowo\TimeTrackBundle\Client\ClientApiAuditor;
use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesProviderInterface;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesResolver;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityResolver;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Client\IdentityScopePolicy;
use Nowo\TimeTrackBundle\Client\OrphanedCredentialRevokerInterface;
use Nowo\TimeTrackBundle\Client\SignInMethods;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Dto\DeviceCodeGrant;
use Nowo\TimeTrackBundle\Dto\DevicePollResult;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\DeviceAuthorizationStatus;
use Nowo\TimeTrackBundle\Enum\DeviceFamilyExchange;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationNotPendingException;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationRefusedException;
use Nowo\TimeTrackBundle\Exception\DeviceCodeAttemptsExceededException;
use Nowo\TimeTrackBundle\Exception\DeviceConfirmationsChangedException;
use Nowo\TimeTrackBundle\Exception\DeviceFlowCapacityExceededException;
use Nowo\TimeTrackBundle\Integration\PassThroughUserReferenceResolver;
use Nowo\TimeTrackBundle\Port\Internal\ClientCredentialIssuerInterface;
use Nowo\TimeTrackBundle\Port\Internal\UserReferenceResolverInterface;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Repository\ClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DeviceAuthorizationRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DeviceClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmDeviceAuthorizationRepository;
use Nowo\TimeTrackBundle\Repository\ExpiredDeviceAuthorizationRepositoryInterface;
use Nowo\TimeTrackBundle\Support\ClientName;
use Nowo\TimeTrackBundle\Support\IpPrefix;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\ValueObject\Uuid;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\User\UserInterface;
use Throwable;

use function array_fill_keys;
use function array_filter;
use function array_map;
use function array_values;
use function base64_encode;
use function count;
use function hash;
use function in_array;
use function is_array;
use function is_string;
use function max;
use function preg_replace;
use function random_bytes;
use function random_int;
use function reset;
use function rtrim;
use function sort;
use function strlen;
use function strtoupper;
use function strtr;
use function substr;
use function usleep;

use const SORT_STRING;

/**
 * Device flow (contract v0.2 §2, RFC 8628 shape): issues device / user codes, lets the signed-in user look up, approve
 * or deny a request (host page or the bundle's optional default page), and exchanges an approved device code for a
 * session token once.
 *
 * - Device code: 32 random bytes (base64url); user code: 8 characters from a 20-letter alphabet without vowels
 *   (shown `XXXX-XXXX`). Only SHA-256 hashes are stored.
 * - Lookups by user code are limited per user (`lookup_limit` per `lookup_window_seconds`).
 * - Approval asks the host for a credential ({@see ClientCredentialIssuerInterface}), so the device shows in the host's
 *   credential list and is revoked like the others.
 * - CSRF: forms that approve or deny use {@see self::csrfTokenId()} (bound to the action and the request id).
 * - Since 2.2.0 (Beacon Desktop BD-2) a request names one scope family ({@see DeviceScopeFamily}; `time` by default) and
 *   carries a device key: new, or the key of a token the device already holds (the app chains "Connect chat" after its
 *   time sign-in, Q-BD-6), so the host can list one row per device with one revocable badge per family (Q-BD-19).
 */
final readonly class DeviceAuthorizationService
{
    private UserReferenceResolverInterface $userReferences;

    /** Base-20 alphabet without vowels (no words, no 0/O 1/I confusion). */
    public const USER_CODE_ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    public const USER_CODE_LENGTH = 8;

    public const CLIENT_NAME_MAX_LENGTH = ClientName::MAX_LENGTH;

    /** Since 2.7.0 (audit ZFZ-L4): audit reason of a credential revoked because its token was never fetched. */
    public const EXPIRED_UNCLAIMED = 'device_code_expired';

    /**
     * Since 2.13.0 (audit ZOD-L1): audit reason of a request refused because the device that linked it has no live
     * session left. The caller is told what an expired request answers.
     */
    public const DEVICE_ENDED = 'device_session_ended';

    /** Since 2.7.1 (audit ZGC-L2): expired approved requests revoked and removed per batch of {@see self::purgeExpired()}. */
    public const PURGE_BATCH_SIZE = 500;

    /** Since 2.8.0 (audit ZGG-L1): most batches one {@see self::purgeExpired()} runs, whatever the store answers. */
    public const PURGE_MAX_BATCHES = 1000;

    /**
     * Since 2.13.0: attempts in all of {@see self::poll()} outside the caller's transaction (one replay of a transient
     * failure, in a fresh transaction).
     */
    public const POLL_ATTEMPTS = 2;

    /** Retry-After (seconds) when the global cap of unexpired requests is reached. */
    public const CAPACITY_RETRY_AFTER = 60;

    private ClockInterface $clock;

    /** Since 2.16.0: the host's scope visibility, fail closed. */
    private ClientScopeVisibilityResolver $scopeVisibility;

    /** Since 2.18.0: the rules of the `identity:read` scope (off by default). */
    private IdentityScopePolicy $identityScopes;

    /** Since 2.19.0 (Beacon #160): the allowed sign-in methods (`client_api.sign_in_methods`). */
    private SignInMethods $signInMethods;

    /**
     * @param int $codeTtlSeconds Lifetime of a request (`expiresIn`)
     * @param int $intervalSeconds Minimum polling interval (`interval`; faster polls get `slow_down`)
     * @param int $lookupLimit User code lookups per user per window
     * @param int $lookupWindowSeconds Window of the lookup limit
     * @param int $maxPendingPerPrefix Requests created per client IPv4 /24 or IPv6 /64 within the code TTL (0 = off)
     * @param int $maxPending Unexpired requests in total (0 = off)
     * @param ClientAccountChecker|null $accountChecker Since 1.29: refuses the exchange of a refused account (`access_denied`)
     * @param DeviceScopeFamilyRegistry $families Since 2.2.0: the registered families, re-checked at approval and exchange (audit ZBV-L1)
     * @param ClientCapabilitiesResolver|null $capabilities Since 2.4.0: whether the user may be granted the family, asked at approval and exchange (null = always)
     * @param ClientTokenRepositoryInterface|null $tokens Since 2.13.0 (audit ZOD-L1): the token store, asked whether the device that linked a request still has a session when it implements {@see DeviceClientTokenRepositoryInterface} (otherwise not checked)
     * @param ClientScopeVisibilityInterface|null $scopeVisibility Since 2.16.0: which requested scopes the person may hold, asked by the approval page and again by {@see self::approve()} under the lock (null = every scope)
     * @param IdentityScopePolicy|null $identityScopes Since 2.18.0 (Beacon #797): the `identity:read` grant of a `desktop` client (null = off)
     * @param SignInMethods|null $signInMethods Since 2.19.0 (Beacon #160): the allowed sign-in methods (null = {@see SignInMethods::DEFAULTS})
     */
    public function __construct(
        private DeviceAuthorizationRepositoryInterface $repository,
        private ClientCredentialIssuerInterface $credentialIssuer,
        private ClientAuthService $authService,
        private ClientApiAuditor $auditor,
        private ClientApiRateLimiter $rateLimiter,
        private int $codeTtlSeconds = 600,
        private int $intervalSeconds = 5,
        private int $lookupLimit = 10,
        private int $lookupWindowSeconds = 900,
        ?ClockInterface $clock = null,
        private int $maxPendingPerPrefix = 20,
        private int $maxPending = 10000,
        ?UserReferenceResolverInterface $userReferences = null,
        private ?ClientAccountChecker $accountChecker = null,
        private DeviceScopeFamilyRegistry $families = new DeviceScopeFamilyRegistry(),
        private LoggerInterface $logger = new NullLogger(),
        private ?ClientCapabilitiesResolver $capabilities = null,
        private ?ClientTokenRepositoryInterface $tokens = null,
        ?ClientScopeVisibilityInterface $scopeVisibility = null,
        ?IdentityScopePolicy $identityScopes = null,
        ?SignInMethods $signInMethods = null,
    ) {
        $this->signInMethods   = $signInMethods ?? new SignInMethods();
        $this->identityScopes  = $identityScopes ?? new IdentityScopePolicy();
        $this->scopeVisibility = new ClientScopeVisibilityResolver($scopeVisibility, $this->logger);
        $this->clock           = $clock ?? new NativeClock();
        $this->userReferences  = $userReferences ?? new PassThroughUserReferenceResolver();
    }

    /**
     * Creates a pending request. Bounded per client IP prefix and in total, so an unauthenticated client cannot fill
     * the table by rotating addresses. With the global cap on, expired rows are purged before counting.
     *
     * @param string $clientName Name the client sent (control characters removed, trimmed, capped at 100 characters)
     * @param list<ClientScope>|null $scopes Requested scopes (null = the default scopes; parse device input with {@see ClientScope::fromRequested()})
     * @param string|null $clientIp Device IP (its /24 or /64 is counted and shown on the approval page)
     *
     * @throws DeviceFlowCapacityExceededException When a cap is reached
     */
    public function start(ClientType $clientType, string $clientName, ?array $scopes = null, ?string $clientIp = null): DeviceCodeGrant
    {
        return $this->startFamily($clientType, $clientName, new DeviceScopeRequest(DeviceScopeFamily::TIME, ClientScope::values(ClientScope::normalize($scopes))), $clientIp);
    }

    /**
     * Since 2.2.0: creates a pending request for one scope family ({@see self::start()} for the `time` family).
     *
     * @param DeviceScopeRequest $scopes Family and scopes, parsed by {@see DeviceScopeFamilyRegistry::resolve()}
     * @param string|null $deviceKey Device key of a token the device proved it holds (null = a new device key)
     * @param string|null $linkOwnerId User id of that token: only this user may approve the request (audit ZBV-M1)
     *
     * @throws DeviceFlowCapacityExceededException When a cap is reached
     */
    public function startFamily(ClientType $clientType, string $clientName, DeviceScopeRequest $scopes, ?string $clientIp = null, ?string $deviceKey = null, ?string $linkOwnerId = null): DeviceCodeGrant
    {
        return $this->startFamilies($clientType, $clientName, [$scopes], $clientIp, $deviceKey, $linkOwnerId);
    }

    /**
     * Since 2.7.0 (Beacon Desktop Q-BD-6 option B): creates one pending request offering several scope families; one
     * approval mints one token per ticked family, each fetched once with `device/token {deviceCode, scopeFamily}`. The
     * first family is the request's own (`scopeFamily`, the default of `device/token`). Same caps as one family.
     *
     * @param non-empty-list<DeviceScopeRequest> $families Families and scopes, parsed by {@see DeviceScopeFamilyRegistry::resolveMany()} (no family twice)
     * @param string|null $deviceKey Device key of a token the device proved it holds (null = a new device key)
     * @param string|null $linkOwnerId User id of that token: only this user may approve the request (audit ZBV-M1)
     *
     * @throws DeviceFlowCapacityExceededException When a cap is reached
     */
    public function startFamilies(ClientType $clientType, string $clientName, array $families, ?string $clientIp = null, ?string $deviceKey = null, ?string $linkOwnerId = null): DeviceCodeGrant
    {
        $ttl      = max(60, $this->codeTtlSeconds);
        $ipPrefix = IpPrefix::of($clientIp);
        $this->checkCapacity($ipPrefix, $ttl);

        $deviceCode = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $userCode   = $this->newUserCode();
        $now        = $this->clock->now();
        $primary    = $families[0];

        $authorization = new DeviceAuthorization(
            self::hash($deviceCode),
            self::hash($userCode),
            $clientType,
            $this->cleanClientName($clientName, $clientType),
            $primary->scopes,
            // @igor-ignore - Request-scoped value or I/O delegate (response, clock value, repository call); no worker state.
            $now->add(new DateInterval('PT' . $ttl . 'S')),
            $now,
            $ipPrefix,
            $primary->family,
            $deviceKey ?? Uuid::generate()->toString(),
            $deviceKey !== null ? $linkOwnerId : null,
        );
        $authorization->offerFamilies($families);
        $this->repository->save($authorization);

        return new DeviceCodeGrant($deviceCode, self::formatUserCode($userCode), $ttl, max(1, $this->intervalSeconds));
    }

    /**
     * Since 2.7.0: the families the user may be granted ({@see ClientCapabilitiesProviderInterface}, asked with
     * {@see ClientCapabilitiesProviderInterface::ANY_CONTEXT}; all of them without a provider), in the order given.
     *
     * Since 2.18.0 (Beacon #797), with `client_api.identity_scope.enabled` and a `desktop` client, the `time` family is
     * also grantable to a person who may not track time when they may hold `identity:read`
     * ({@see self::visibleScopesOf()} then gives `["identity:read"]`). Without `$clientType` it is not (deny by default).
     *
     * @param list<DeviceScopeRequest> $families
     * @param ClientType|null $clientType Since 2.18.0: the client asking (null = unknown: no identity grant)
     *
     * @return list<DeviceScopeRequest>
     */
    public function grantableFamilies(array $families, object $user, ?ClientType $clientType = null): array
    {
        return array_values(array_filter($families, fn (DeviceScopeRequest $family): bool => $this->canGrant($user, $family->family, $clientType)));
    }

    /**
     * Since 2.7.0: the offered families of a request the user may approve now: still registered with every scope, and
     * grantable to the user. An approval page shows one checkbox per family returned (empty: nothing to approve).
     *
     * Since 2.16.0 each family holds only the scopes the person may hold ({@see self::visibleScopesOf()}), and a family
     * with none left is not returned. Show these scopes, not the request's: {@see self::approve()} grants no other.
     *
     * @return list<DeviceScopeRequest>
     */
    public function approvableFamilies(DeviceAuthorization $authorization, object $user): array
    {
        $approvable = [];
        foreach ($authorization->getOfferedFamilies() as $family) {
            if ($this->grantRefusal($user, $family, $authorization->getClientType()) !== null) {
                continue;
            }
            $visible = $this->visibleScopesOf($user, $family, $authorization->getClientType());
            if ($visible !== []) {
                $approvable[] = new DeviceScopeRequest($family->family, $visible);
            }
        }

        return $approvable;
    }

    /**
     * Since 2.16.0 (Beacon 2026-12-23): the scopes of a family request the person may hold
     * ({@see ClientScopeVisibilityInterface}), in the order asked; never a scope the request does not ask for. Fail
     * closed: a failing host check, or a user without an id, hides every scope (the failure is logged without the
     * person).
     *
     * Since 2.18.0 (Beacon #797) the `time` family follows {@see IdentityScopePolicy::grantScopes()}: its time-data
     * scopes when the person may track time and holds one; otherwise, with `client_api.identity_scope.enabled` and a
     * `desktop` client, `["identity:read"]` alone (also when the request did not ask for it); else nothing.
     * `identity:read` is never listed next to a time-data scope, and never without `$clientType`.
     *
     * @param ClientType|null $clientType Since 2.18.0: the client of the request (null = unknown: no identity scope)
     *
     * @return list<string>
     */
    public function visibleScopesOf(object $user, DeviceScopeRequest $family, ?ClientType $clientType = null): array
    {
        $visible = $this->scopeVisibility->visibleScopes($user, $family->family, $family->scopes);
        if ($family->family !== DeviceScopeFamily::TIME) {
            return $visible;
        }

        return $this->identityScopes->grantScopes($user, $clientType, $visible, $this->tracksTime($user));
    }

    /**
     * Since 2.13.0 (audit ZOD-M1): whether the person must confirm the family itself before {@see self::approve()} grants
     * it: its device token exchange is denied ({@see DeviceScopeFamily::$exchange}). An approval page shows such a family
     * as its own unticked box, also when it is the only one requested.
     */
    public function needsConfirmation(string $family): bool
    {
        return $this->families->get($family)?->exchange === DeviceFamilyExchange::Denied;
    }

    /**
     * Since 2.14.0 (audit ZOD-v-L1): the families of the request that need the person's confirmation now
     * ({@see self::needsConfirmation()}), sorted. An approval page keeps the list it was built with and passes it back
     * to {@see self::approve()} as `$shownConfirmations`.
     *
     * @return list<string>
     */
    public function confirmationsOf(DeviceAuthorization $authorization): array
    {
        $keys = [];
        foreach ($authorization->getOfferedFamilies() as $family) {
            if ($this->needsConfirmation($family->family)) {
                $keys[] = $family->family;
            }
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Since 2.13.0: which of the families an approval page shows ({@see self::approvableFamilies()}) it ticks beforehand:
     * all but those whose device token exchange is denied ({@see DeviceScopeFamily::$exchange}), which the person ticks
     * themself. A host's own approval page asks the same.
     *
     * @param list<DeviceScopeRequest> $families
     *
     * @return list<string> Family keys, in the order given
     */
    public function preselectedFamilies(array $families): array
    {
        return array_values(array_filter(array_map(static fn (DeviceScopeRequest $family): string => $family->family, $families), fn (string $family): bool => !$this->needsConfirmation($family)));
    }

    /**
     * Since 2.9.0: why a family request may not be granted to the user now (null = it may): the rules of the approval
     * ({@see self::approvableFamilies()}) — {@see DeviceAuthorizationRefusedException::FAMILY_UNAVAILABLE} when the family
     * or one of its scopes is no longer registered, {@see DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED} when the
     * host's capabilities provider refuses the family to the user (asked with
     * {@see ClientCapabilitiesProviderInterface::ANY_CONTEXT}). The device token exchange asks the same.
     *
     * @param ClientType|null $clientType Since 2.18.0: the client of the request, for the identity grant ({@see self::grantableFamilies()})
     */
    public function grantRefusal(object $user, DeviceScopeRequest $family, ?ClientType $clientType = null): ?string
    {
        return match (true) {
            !$this->isRequestAvailable($family)                   => DeviceAuthorizationRefusedException::FAMILY_UNAVAILABLE,
            !$this->canGrant($user, $family->family, $clientType) => DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED,
            default                                               => null,
        };
    }

    /**
     * Pending request of a user code typed by the signed-in user (null when unknown, expired or already decided).
     *
     * @throws DeviceCodeAttemptsExceededException When the user used up the lookup budget
     */
    public function findPending(string $userCode, UserInterface $user): ?DeviceAuthorization
    {
        $retry = $this->rateLimiter->hit('device_lookup', UserIdResolver::getId($user), $this->lookupLimit, $this->lookupWindowSeconds);
        if ($retry > 0) {
            throw new DeviceCodeAttemptsExceededException($retry);
        }

        $normalized = self::normalizeUserCode($userCode);
        if (strlen($normalized) !== self::USER_CODE_LENGTH) {
            return null;
        }

        return $this->repository->findPendingByUserCodeHash(self::hash($normalized));
    }

    /**
     * Pending request by id (the approve / deny forms post it; check the CSRF token first).
     */
    public function findPendingById(string $id): ?DeviceAuthorization
    {
        return $id === '' ? null : $this->repository->findPendingById($id);
    }

    /**
     * Approves a pending request: the host issues a credential, the device may exchange its code once.
     *
     * Since 1.27.0 (Beacon spec 239) the request is locked and read again first (the bundle's Doctrine store): a second
     * approval (a double submit, another tab) or an approval racing a denial or the expiry finds it no longer pending
     * and issues nothing. Up to 1.26 each approval issued a credential, and the later one overwrote the earlier one's
     * id, so a credential stayed issued with no device ever receiving it.
     *
     * Since 2.7.0 (Q-BD-6 option B) a request may offer several families: `$families` names the ticked ones (deny by
     * default: null = the request's own family only, so a host page that does not show the other families never grants
     * them). Each ticked family that is still registered and grantable gets its own host credential under the same
     * device key, audited `device_approved` with its family; every other offered family is denied (audited
     * `device_denied`). A single-family request behaves as before.
     *
     * Since 2.13.0 (audit ZOD-M1) a family whose device token exchange is denied ({@see self::needsConfirmation()}) is
     * granted only when `$confirmed` names it too, whatever `$families` says: without it the family is left out, like one
     * that was not ticked ({@see DeviceAuthorizationRefusedException::NOT_CONFIRMED}); the others are granted. Put in
     * `$confirmed` only what the person ticked or answered for that very family — never the list of families they may use
     * or the list the device asked for.
     *
     * Since 2.16.0 (Beacon 2026-12-23), under the same lock, each family keeps only the scopes the person may hold
     * ({@see self::visibleScopesOf()}, {@see ClientScopeVisibilityInterface}): the request is saved with those scopes, the
     * host credential and the token get no other. A family with no visible scope left (or whose check failed) is refused
     * with {@see DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED}, like one the person may not use. With
     * `$shownScopes` (audit ZPK-2) only scopes that were shown **and** are still visible are granted, so a scope the host
     * allowed after the page was shown is never granted without the person seeing it.
     *
     * Since 2.14.0 (audit ZOD-v-L1), with `$shownConfirmations`, the families that needed a confirmation when the page was
     * shown are compared, under the request's lock, with those that need one now; when they differ nothing is decided and
     * {@see DeviceConfirmationsChangedException} is thrown, so a box ticked beforehand never confirms a family that became
     * `denied`, and a page without a box never approves a family that needed one.
     *
     * Since 2.13.0 (audit ZOD-L1) a request whose linked device has no live session left is refused like an expired one;
     * since 2.14.0 it is removed at once, and the link to another user's token is refused first. Since 2.14.0 that
     * refusal ({@see DeviceAuthorizationRefusedException::LINK_MISMATCH}) saves nothing: the request stays pending for
     * its owner (it was denied up to 2.13.0); it is still audited `device_denied` per offered family.
     *
     * @param list<string>|null $families Since 2.7.0: the ticked family keys (null = the request's own family)
     * @param list<string> $confirmed Since 2.13.0: the families of denied exchange the person explicitly confirmed (default: none)
     * @param list<string>|null $shownConfirmations Since 2.14.0: {@see self::confirmationsOf()} as the page that asked showed it (null = not checked)
     * @param array<string, list<string>>|null $shownScopes Since 2.16.0 (audit ZPK-2): the scopes the page showed per family ({@see self::approvableFamilies()} when it was built); only those still visible are granted (null = not checked: every visible scope)
     * @param string|null $signInMethod Since 2.19.0 (Beacon #160): how the person signed in, one of `client_api.sign_in_methods` ({@see SignInMethods}); every session the request issues records it (null = `device_code`: the person typed the device's code, the kit's own flow). A host that approves a request it started for a person who signed in directly passes its own value (Beacon: `browser` or `password`)
     *
     * @throws InvalidArgumentException Since 2.19.0: `$signInMethod` is not one of `client_api.sign_in_methods` (checked first: nothing decided, nothing audited)
     * @throws DeviceAuthorizationNotPendingException When the request was decided, exchanged or expired meanwhile, or its device is gone (nothing issued)
     * @throws DeviceConfirmationsChangedException Since 2.14.0: `$shownConfirmations` differs from the families to confirm now (nothing decided: show the request again)
     * @throws DeviceAuthorizationRefusedException Since 2.2.0: the device linked another user's token (since 2.14.0 the request stays pending), or no ticked family may be granted (request denied, nothing issued)
     *
     * @return string The credential id the host issued (the first one when several families were approved)
     */
    public function approve(DeviceAuthorization $authorization, UserInterface $user, ?string $clientIp = null, ?array $families = null, array $confirmed = [], ?array $shownConfirmations = null, ?array $shownScopes = null, ?string $signInMethod = null): string
    {
        // Since 2.19.0 (Beacon #160): checked before the request is read, so an unknown value decides nothing.
        $method = $this->signInMethods->assertAllowed($signInMethod ?? SignInMethods::DEVICE_CODE);
        if ($shownConfirmations !== null) {
            sort($shownConfirmations, SORT_STRING);
        }
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        [$current, $outcome] = $this->decide($authorization, function (DeviceAuthorization $current) use ($user, $families, $confirmed, $shownConfirmations, $shownScopes, $method): array {
            $ticked  = $families ?? [$current->getScopeFamily()];
            $refusal = null;
            $minted  = [];
            $scopes  = [];
            $denied  = [];
            if ($current->getLinkOwnerId() !== null && $current->getLinkOwnerId() !== UserIdResolver::getId($user)) {
                // Since 2.2.0 (audit ZBV-M1): the device linked another user's token. Since 2.14.0 (audit ZOD-v-I5) asked
                // before the device: whether another person's device still has a session is not this person's to learn.
                // Since 2.14.0 (audit ZPF-I6) nothing is saved: the request stays pending for its owner (up to 2.13.0 it was
                // denied, so another signed-in person with the code could end the owner's sign-in). Audited as before.
                $refusal = DeviceAuthorizationRefusedException::LINK_MISMATCH;

                return ['refused' => $refusal, 'unchanged' => true, 'denied' => array_fill_keys(array_map(static fn (DeviceScopeRequest $offered): string => $offered->family, $current->getOfferedFamilies()), $refusal)];
            }
            if (!$this->isLinkedDeviceAlive($current)) {
                // Since 2.14.0 (audit ZOD-v-I5): removed at once (a pending request holds no credential), so it is not left
                // pending until the device polls or it expires, and a second Approve is audited no more.
                // @igor-ignore - Request-scoped value or I/O delegate (response, clock value, repository call); no worker state.
                $this->repository->remove($current);

                return ['ended' => true, 'removed' => true, 'denied' => array_fill_keys(array_map(static fn (DeviceScopeRequest $offered): string => $offered->family, $current->getOfferedFamilies()), self::DEVICE_ENDED)];
            }
            if ($shownConfirmations !== null && $shownConfirmations !== $this->confirmationsOf($current)) {
                // Since 2.14.0 (audits ZOD-v-L1, ZPF-I1): compared under the request's lock, with the setting the approval
                // reads; nothing is decided or saved.
                return ['changed' => true, 'unchanged' => true, 'denied' => []];
            }
            foreach ($current->getOfferedFamilies() as $offered) {
                // Since 2.2.0 (audit ZBV-L1) / 2.4.0 (spec 262): refused under the lock when no longer registered or grantable.
                // Since 2.9.0 the registry and grant rules are those of grantRefusal() (the device token exchange too).
                $reason = !in_array($offered->family, $ticked, true) ? DeviceAuthorizationRefusedException::NOTHING_SELECTED : $this->grantRefusal($user, $offered, $current->getClientType());
                // Since 2.16.0 (Beacon 2026-12-23): only the scopes the person may hold, asked again under the lock; a
                // family with none left is refused like one the person may not use. A forged form never adds a scope.
                $visible = $reason === null ? $this->visibleScopesOf($user, $offered, $current->getClientType()) : [];
                if ($shownScopes !== null) {
                    // Since 2.16.0 (audit ZPK-2): never a scope the page did not show, though it became visible since.
                    $shown   = $shownScopes[$offered->family] ?? [];
                    $visible = array_values(array_filter($visible, static fn (string $scope): bool => in_array($scope, $shown, true)));
                }
                if ($reason === null && $visible === []) {
                    $reason = DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED;
                }
                // Since 2.13.0 (audit ZOD-M1): asked last, so the person's own refusals keep their reason.
                if ($reason === null && $this->needsConfirmation($offered->family) && !in_array($offered->family, $confirmed, true)) {
                    $reason = DeviceAuthorizationRefusedException::NOT_CONFIRMED;
                }
                if ($reason !== null) {
                    $denied[$offered->family] = $reason;

                    continue;
                }
                $minted[$offered->family] = '';
                $scopes[$offered->family] = $visible;
            }
            if ($minted === []) {
                $refusal = $current->isMultiFamily() ? $this->overallRefusal($denied) : (string) reset($denied);
            }

            if ($refusal !== null) {
                $current->deny($this->userReferences->reference($user));
                // Since 2.7.0 (audit ZFZ-I1): one `device_denied` per offered family.
                $all = [];
                foreach ($current->getOfferedFamilies() as $offered) {
                    $all[$offered->family] = $denied[$offered->family] ?? $refusal;
                }

                return ['refused' => $refusal, 'denied' => $all];
            }
            // Since 2.2.0: the family-aware issuer gets the family, its scopes and the device key (a request created
            // before 2.2 gets a new device key now).
            $deviceKey = $current->getDeviceKey() ?? Uuid::generate()->toString();
            foreach ($scopes as $family => $visible) {
                // Since 2.16.0: the request keeps only the granted scopes, so the token holds no hidden one. Since 2.18.0
                // (Beacon #797) an identity grant keeps `identity:read` alone, in place of the time scopes asked.
                if ($family === DeviceScopeFamily::TIME && $visible === [IdentityScopePolicy::SCOPE]) {
                    $current->narrowToIdentity($family, IdentityScopePolicy::SCOPE);
                } else {
                    $current->narrowScopes($family, $visible);
                }
            }
            foreach ($current->getOfferedFamilies() as $offered) {
                if (isset($minted[$offered->family])) {
                    $minted[$offered->family] = $this->credentialIssuer->issueForFamily($user, new DeviceCredentialRequest(
                        TimeTrackUserRefs::fromUser($user),
                        $current->getClientType(),
                        // Since 2.14.0 (audit ZOD-v-I2): a name stored by an older version is cleaned like a new one.
                        $this->cleanClientName($current->getClientName(), $current->getClientType()),
                        $offered->family,
                        $offered->scopes,
                        $deviceKey,
                    ));
                }
            }
            /* @var non-empty-array<string, string> $minted */
            if ($current->isMultiFamily()) {
                $current->approveFamilies($this->userReferences->reference($user), $minted, $deviceKey, $method);
            } else {
                $current->approve($this->userReferences->reference($user), reset($minted), $deviceKey, $method);
            }

            return ['credentials' => $minted, 'denied' => $denied];
        });
        foreach ($outcome['denied'] as $family => $reason) {
            $this->auditor->record(ClientApiAuditAction::DeviceDenied, $user, null, $current->getClientType(), $clientIp, $reason, $family);
        }
        if (isset($outcome['ended'])) {
            throw new DeviceAuthorizationNotPendingException();
        }
        if (isset($outcome['changed'])) {
            throw new DeviceConfirmationsChangedException();
        }
        if (isset($outcome['refused'])) {
            throw new DeviceAuthorizationRefusedException($outcome['refused']);
        }
        $credentials = $outcome['credentials'];
        foreach ($credentials as $family => $credentialId) {
            $this->auditor->record(ClientApiAuditAction::DeviceApproved, $user, $credentialId, $current->getClientType(), $clientIp, null, $family);
        }

        return reset($credentials);
    }

    /**
     * Since 2.2.0 (audit ZBV-L1): whether the request's scope family and every one of its scopes are still registered
     * (always true for `time`). A request that fails it is never approved or exchanged, and the default page does not
     * show it. Since 2.7.0, for a multi-family request: any offered family.
     */
    public function isFamilyAvailable(DeviceAuthorization $authorization): bool
    {
        foreach ($authorization->getOfferedFamilies() as $family) {
            if ($this->isRequestAvailable($family)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Since 2.4.0 (Beacon spec 262 block B): whether the host lets the user use the request's scope family
     * ({@see ClientCapabilitiesProviderInterface}, asked with {@see ClientCapabilitiesProviderInterface::ANY_CONTEXT}; always true without a provider). A request
     * that fails it is never approved or exchanged, and the default page does not show it: host approval pages should
     * check it before showing a request (the approval refuses it anyway). Since 2.7.0, for a multi-family request: any
     * offered family ({@see self::approvableFamilies()} lists them).
     */
    public function isGrantableTo(DeviceAuthorization $authorization, object $user): bool
    {
        foreach ($authorization->getOfferedFamilies() as $family) {
            if ($this->canGrant($user, $family->family, $authorization->getClientType())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Since 2.4.0: denies a request whose family the user may not be granted ({@see self::isGrantableTo()}), audited with
     * the reason {@see DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED}, so the device stops polling
     * (`access_denied`). A request decided or expired meanwhile, or (since 2.14.0) linked to another user's token, is left
     * as it is (returns false).
     */
    public function denyNotGranted(DeviceAuthorization $authorization, UserInterface $user, ?string $clientIp = null): bool
    {
        try {
            $this->deny($authorization, $user, $clientIp, DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED);
        } catch (DeviceAuthorizationNotPendingException|DeviceAuthorizationRefusedException) {
            // Since 2.14.0 also another user's linked request, which stays pending for its owner.
            return false;
        }

        return true;
    }

    /**
     * Denies a pending request. Since 1.27.0 under the request's lock, like {@see self::approve()}.
     *
     * @param string|null $reason Since 2.4.0: audit reason (e.g. {@see DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED}; null = the user's choice)
     *
     * Since 2.14.0 (audit ZPF-I6) a request that a device linked with a token of another user is not this user's to deny:
     * {@see DeviceAuthorizationRefusedException::LINK_MISMATCH}, and the request stays pending for its owner.
     *
     * @throws DeviceAuthorizationNotPendingException When the request was decided, exchanged or expired meanwhile (nothing changed)
     * @throws DeviceAuthorizationRefusedException Since 2.14.0: the device linked another user's token (nothing changed)
     */
    public function deny(DeviceAuthorization $authorization, UserInterface $user, ?string $clientIp = null, ?string $reason = null): void
    {
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        [$current, $outcome] = $this->decide($authorization, function (DeviceAuthorization $current) use ($user): ?array {
            if ($current->getLinkOwnerId() !== null && $current->getLinkOwnerId() !== UserIdResolver::getId($user)) {
                return ['unchanged' => true];
            }
            $current->deny($this->userReferences->reference($user));

            return null;
        });
        if ($outcome !== null) {
            throw new DeviceAuthorizationRefusedException(DeviceAuthorizationRefusedException::LINK_MISMATCH);
        }
        // Since 2.7.0 (audit ZFZ-I1): one `device_denied` per offered family.
        foreach ($current->getOfferedFamilies() as $offered) {
            $this->auditor->record(ClientApiAuditAction::DeviceDenied, $user, null, $current->getClientType(), $clientIp, $reason, $offered->family);
        }
    }

    /**
     * Since 1.27.0: one decision on the request as read under its row lock (stores with the bundle's Doctrine store; as
     * given otherwise), refused unless still pending and unexpired; the audit runs after the commit.
     *
     * @template T
     *
     * @param callable(DeviceAuthorization): T $decision
     *
     * @throws DeviceAuthorizationNotPendingException
     *
     * @return array{0: DeviceAuthorization, 1: T}
     */
    private function decide(DeviceAuthorization $authorization, callable $decision): array
    {
        $repository = $this->repository;
        $unit       = function () use ($repository, $authorization, $decision): array {
            $current = $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->lockById($authorization->getId()) : $authorization;
            if (!$current instanceof DeviceAuthorization || $current->getStatus() !== DeviceAuthorizationStatus::Pending || $current->isExpired($this->clock->now())) {
                throw new DeviceAuthorizationNotPendingException();
            }
            $result = $decision($current);
            // Since 2.14.0: a decision that removed the request (its device ended), or decided nothing, saves nothing.
            if (!is_array($result) || (!isset($result['removed']) && !isset($result['unchanged']))) {
                $repository->save($current);
            }

            return [$current, $result];
        };

        return $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->runner()->run($unit) : $unit();
    }

    /**
     * Token exchange of the device (`POST device/token`).
     *
     * Since 2.7.0 `$scopeFamily` names the family whose token the device fetches (null = the request's own family, the
     * `scopeFamily` of `device/code`). A family the request does not offer, or that was not ticked, answers
     * `access_denied` for that family only; a family whose token was already fetched answers `expired_token` (no
     * replay). A multi-family request goes once every family was answered, or at its expiry.
     *
     * Since 2.13.0, with the bundle's Doctrine store and no transaction open on its connection, a transient failure
     * (deadlock, lock wait timeout, MariaDB error 1020) is replayed once from the start, in a fresh transaction: the
     * request and the linked device's sessions are read again. On MariaDB 11.6.2+ with `innodb_snapshot_isolation=ON`
     * (the 11.8 LTS default), the lock on the device's session that a poll waits for while the device is being revoked
     * fails with error 1020 once the revocation commits, where MySQL and PostgreSQL read the row as committed; the
     * replay finds the device ended and answers `expired_token`, as they do. Nothing of a failed attempt is committed.
     * Inside the caller's transaction, or after the second failure, the failure reaches the caller.
     *
     * @throws TransientStorageFailure When the storage failed transiently (the failed unit committed nothing): poll again
     */
    public function poll(string $deviceCode, ?string $clientIp = null, ?string $scopeFamily = null): DevicePollResult
    {
        $repository = $this->repository;
        $outermost  = $repository instanceof DoctrineOrmDeviceAuthorizationRepository && !$repository->runner()->isTransactionActive();
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->pollOnce($deviceCode, $clientIp, $scopeFamily);
            } catch (TransientStorageFailure $failure) {
                if (!$outermost || $attempt >= self::POLL_ATTEMPTS) {
                    throw $failure;
                }
                usleep(random_int(1_000, 20_000)); // Full jitter, so two racing polls do not meet again.
            }
        }
    }

    /**
     * One attempt of {@see self::poll()}.
     */
    private function pollOnce(string $deviceCode, ?string $clientIp, ?string $scopeFamily): DevicePollResult
    {
        $authorization = $deviceCode === '' ? null : $this->repository->findByDeviceCodeHash(self::hash($deviceCode));
        $now           = $this->clock->now();
        if (!$authorization instanceof DeviceAuthorization || $authorization->getStatus() === DeviceAuthorizationStatus::Consumed) {
            return DevicePollResult::error(DevicePollResult::EXPIRED);
        }

        if ($authorization->isExpired($now)) {
            // Since 2.7.0 (audit ZFZ-L4): credentials minted for tokens never fetched are revoked, best effort. Since
            // 2.7.1 (audit ZGC-L1) from the request as read again under its row lock, after the removal commits.
            $this->expire($authorization, $clientIp);

            return DevicePollResult::error(DevicePollResult::EXPIRED);
        }
        // Since 2.13.0 (audit ZOD-L1): a request does not outlive the device that linked it. Same answer as an expired
        // one; its credentials are revoked and the request goes.
        if (!$this->isLinkedDeviceAlive($authorization)) {
            $this->expire($authorization, $clientIp, true);

            return DevicePollResult::error(DevicePollResult::EXPIRED);
        }

        $family = $scopeFamily ?? $authorization->getScopeFamily();
        if ($authorization->isMultiFamily()) {
            return $this->pollFamily($authorization, $family, $clientIp);
        }
        if ($family !== $authorization->getScopeFamily()) {
            // Since 2.7.0: a family the single-family request does not name; the request is left as it is.
            return DevicePollResult::error(DevicePollResult::DENIED);
        }

        return match ($authorization->getStatus()) {
            DeviceAuthorizationStatus::Denied   => $this->consumeDenied($authorization),
            DeviceAuthorizationStatus::Approved => $this->exchange($authorization, $clientIp),
            default                             => $this->pending($authorization),
        };
    }

    /**
     * Since 2.7.0 (audit ZFZ-L4): deletes the expired requests and returns how many were deleted. Before that, the host
     * credentials minted for an approved request (or family) whose token was never fetched are revoked, best effort
     * ({@see OrphanedCredentialRevokerInterface}; audited `device_denied` with reason `device_code_expired`). Needs a store
     * implementing {@see ExpiredDeviceAuthorizationRepositoryInterface} (the bundle's); otherwise it only purges.
     *
     * Since 2.7.1 (audits ZGC-L1, ZGC-L2, ZGC-I2) each expired approved request is locked and read again (the bundle's
     * Doctrine store), removed, committed, and only then are its unfetched credentials revoked: a token fetched or an
     * approval committed meanwhile is seen, never revoked twice nor left unrevoked. The approved requests go in batches
     * of `$batchSize` until none is left (up to 2.7.0 only the first 500 were revoked and every expired row was deleted);
     * the bundle's store reads ids only and its final `DELETE` keeps approved rows.
     *
     * Since 2.8.0 (audit ZGG-L1) a request is handled once per run (a custom store whose `remove()` defers or soft-deletes
     * may return it again: such a batch ends the run), and at most {@see self::PURGE_MAX_BATCHES} batches run.
     *
     * Revoke after commit (audit ZGG-I1): the credentials are revoked once the removal committed, so a crash between the
     * two leaves a minted credential unrevoked with no retry; the host's minter should also expire credentials that never
     * issued a token. A failing audit or revoke of one credential is logged and the others are still revoked.
     *
     * @param int $batchSize Since 2.7.1: approved requests read per batch (at least 1)
     */
    public function purgeExpired(int $batchSize = self::PURGE_BATCH_SIZE): int
    {
        return $this->purge($batchSize, false);
    }

    /**
     * {@see self::purgeExpired()}; with `$skipBusy` (the capacity check of an unauthenticated `device/code`, audit ZGG-I4)
     * a request another transaction holds (a transient storage failure: lock wait, deadlock — through the runner, or since
     * audit ZGZ-I4 as a raw DBAL {@see RetryableException} of the store's bulk `DELETE`) is skipped and left to a later
     * purge instead of failing the caller.
     */
    private function purge(int $batchSize, bool $skipBusy): int
    {
        $batchSize  = max(1, $batchSize);
        $repository = $this->repository;
        $removed    = 0;
        if ($repository instanceof ExpiredDeviceAuthorizationRepositoryInterface) {
            $seen    = [];
            $batches = 0;
            do {
                $batch = $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->findExpiredApprovedIds($batchSize) : $repository->findExpiredApproved($batchSize);
                $done  = 0;
                $fresh = 0;
                foreach ($batch as $expired) {
                    $id = $expired instanceof DeviceAuthorization ? $expired->getId() : $expired;
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    ++$fresh;
                    $done += $this->expireQuietly($expired, $skipBusy) ? 1 : 0;
                }
                $removed += $done;
                // A full batch is followed by the next one; a batch that removed nothing, or only returned requests this run
                // already handled, ends it (no endless loop on a store that does not delete, or defers it).
            } while (count($batch) >= $batchSize && $fresh > 0 && $done > 0 && ++$batches < self::PURGE_MAX_BATCHES);
        }
        try {
            return $removed + $repository->purgeExpired();
        } catch (TransientStorageFailure|RetryableException $failure) {
            if (!$skipBusy) {
                throw $failure;
            }
            $this->logger->warning('TimeTrack left expired device requests to a later purge (busy).', ['bundle' => 'time_track', 'action' => 'device_purge_busy']);

            return $removed;
        }
    }

    /**
     * {@see self::expire()}, skipping (false) a request another transaction holds when `$skipBusy`.
     */
    private function expireQuietly(DeviceAuthorization|string $request, bool $skipBusy): bool
    {
        try {
            return $this->expire($request, null);
        } catch (TransientStorageFailure|RetryableException $failure) {
            if (!$skipBusy) {
                throw $failure;
            }
            $this->logger->warning('TimeTrack left an expired device request to a later purge (busy).', ['bundle' => 'time_track', 'action' => 'device_purge_busy']);

            return false;
        }
    }

    /**
     * CSRF token id of the approve / deny form of a request (`nowo_time_track_device/<action>/<id>`).
     *
     * @param string $action `approve` or `deny`
     */
    public function csrfTokenId(string $action, DeviceAuthorization $authorization): string
    {
        return 'nowo_time_track_device/' . $action . '/' . $authorization->getId();
    }

    /**
     * Upper-case letters and digits of a typed user code (dashes and spaces removed).
     */
    public static function normalizeUserCode(string $userCode): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($userCode));
    }

    /**
     * `XXXX-XXXX` display form of a normalised user code.
     */
    public static function formatUserCode(string $userCode): string
    {
        return substr($userCode, 0, 4) . '-' . substr($userCode, 4);
    }

    /**
     * SHA-256 of a code.
     */
    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }

    /**
     * Since 2.7.1 (audit ZGC-L1): removes an expired request as read again under its row lock (the bundle's Doctrine
     * store; as given otherwise), then, after the commit, revokes the credentials minted for the tokens it never handed
     * out. Whoever locks the row first wins: an exchange that issued a family before shows it `issued` (not revoked); an
     * exchange after finds the row gone (`expired_token`). False when the request is gone or not expired.
     *
     * @param DeviceAuthorization|string $request The request, or its id (the bundle's store)
     * @param bool $ended Since 2.13.0 (audit ZOD-L1): the device that linked the request is gone: removed before its expiry
     */
    private function expire(DeviceAuthorization|string $request, ?string $clientIp, bool $ended = false): bool
    {
        $repository = $this->repository;
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        $unit = function () use ($repository, $request, $ended): ?array {
            $current = $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->lockById($request instanceof DeviceAuthorization ? $request->getId() : $request) : $request;

            return $current instanceof DeviceAuthorization && ($ended || $current->isExpired($this->clock->now())) ? $this->takeExpired($repository, $current) : null;
        };
        /** @var array{user: object|null, clientType: ClientType, credentials: array<string, string>}|null $taken */
        $taken = $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->runner()->run($unit) : $unit();
        if ($taken === null) {
            return false;
        }
        $this->revokeTaken($taken, $clientIp, $ended ? self::DEVICE_ENDED : self::EXPIRED_UNCLAIMED);

        return true;
    }

    /**
     * Since 2.7.1 (audit ZGC-L1): inside the request's lock, what to revoke once the unit commits (the unfetched
     * credentials, from the row as read under the lock), and the request removed.
     *
     * @return array{user: object|null, clientType: ClientType, credentials: array<string, string>}
     */
    private function takeExpired(DeviceAuthorizationRepositoryInterface $repository, DeviceAuthorization $current): array
    {
        $taken = ['user' => $current->getUser(), 'clientType' => $current->getClientType(), 'credentials' => $current->getUnclaimedCredentials()];
        // @igor-ignore - Request-scoped value or I/O delegate (response, clock value, repository call); no worker state.
        $repository->remove($current);

        return $taken;
    }

    /**
     * Since 2.7.1: revokes, after the commit, what {@see self::takeExpired()} took (audited `device_denied` with reason
     * `device_code_expired`, best effort).
     *
     * @param array{user: object|null, clientType: ClientType, credentials: array<string, string>} $taken
     * @param string $reason Since 2.13.0: {@see self::EXPIRED_UNCLAIMED} or {@see self::DEVICE_ENDED}
     */
    private function revokeTaken(array $taken, ?string $clientIp, string $reason = self::EXPIRED_UNCLAIMED): void
    {
        foreach ($taken['credentials'] as $family => $credentialId) {
            // Since 2.8.0 (audit ZGG-I1): one failing audit (or revoke) does not leave the other credentials unrevoked.
            try {
                $this->revokeRefused($taken['user'], $credentialId, $taken['clientType'], $family, $clientIp, $reason);
            } catch (Throwable $exception) {
                $this->logger->warning('TimeTrack could not audit or revoke the credential of an expired device request; revoke it in the host.', [
                    'bundle'    => 'time_track',
                    'action'    => 'device_credential_orphaned',
                    'reason'    => $reason,
                    'family'    => $family,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    /**
     * Since 2.7.0: whether a family and every one of its scopes are still registered (always true for `time`).
     */
    private function isRequestAvailable(DeviceScopeRequest $request): bool
    {
        if ($request->family === DeviceScopeFamily::TIME) {
            return true;
        }
        $family = $this->families->get($request->family);
        if (!$family instanceof DeviceScopeFamily) {
            return false;
        }
        foreach ($request->scopes as $scope) {
            if (!$family->has($scope)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the family may be granted to the person: the host's capabilities provider, or since 2.18.0 (Beacon #797) for
     * the `time` family the identity grant of a `desktop` client ({@see IdentityScopePolicy::isGrantable()}).
     */
    private function canGrant(object $user, string $family, ?ClientType $clientType = null): bool
    {
        if (!$this->capabilities instanceof ClientCapabilitiesResolver || $this->capabilities->canGrant($user, $family)) {
            return true;
        }

        return $family === DeviceScopeFamily::TIME && $this->identityScopes->isGrantable($user, $clientType);
    }

    /**
     * Since 2.18.0: whether the person may use time tracking (the capabilities provider; always without one).
     */
    private function tracksTime(object $user): bool
    {
        return !$this->capabilities instanceof ClientCapabilitiesResolver || $this->capabilities->canGrant($user, DeviceScopeFamily::TIME);
    }

    /**
     * Since 2.7.0: the reason a multi-family approval minted nothing: the user ticked nothing, else the first refusal.
     *
     * @param array<string, string> $denied Family => reason
     */
    private function overallRefusal(array $denied): string
    {
        foreach ($denied as $reason) {
            if ($reason !== DeviceAuthorizationRefusedException::NOTHING_SELECTED) {
                return $reason;
            }
        }

        return DeviceAuthorizationRefusedException::NOTHING_SELECTED;
    }

    /**
     * Since 2.7.0: the token exchange of one family of a multi-family request. The family's state is read and moved
     * under the request's row lock (the bundle's Doctrine store), so two parallel polls of one family mint one token.
     * Since 2.7.1 (audit ZGC-L1) the expiry is checked again under that lock too.
     */
    private function pollFamily(DeviceAuthorization $authorization, string $family, ?string $clientIp): DevicePollResult
    {
        if ($authorization->getFamilyState($family) === null) {
            return DevicePollResult::error(DevicePollResult::DENIED);
        }
        if ($authorization->getStatus() === DeviceAuthorizationStatus::Pending) {
            return $this->pending($authorization);
        }

        $repository = $this->repository;
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        $unit = function () use ($repository, $authorization, $family): array {
            $current = $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->lockById($authorization->getId()) : $authorization;
            if ($current instanceof DeviceAuthorization && $current->isExpired($this->clock->now())) {
                // Since 2.7.1 (audit ZGC-L1): expired since the unlocked read: no token; the unfetched credentials are
                // revoked after the commit, as at the expiry.
                return [null, DevicePollResult::EXPIRED, $this->takeExpired($repository, $current)];
            }
            // Gone meanwhile (expired and purged, or every family answered), or this family's token already fetched.
            $state = $current instanceof DeviceAuthorization ? $current->getFamilyState($family) : DeviceAuthorization::FAMILY_ISSUED;
            if (!$current instanceof DeviceAuthorization || $state === DeviceAuthorization::FAMILY_ISSUED) {
                return [null, DevicePollResult::EXPIRED, null];
            }
            if ($state !== DeviceAuthorization::FAMILY_APPROVED) {
                if ($state === DeviceAuthorization::FAMILY_DENIED) {
                    $this->answerFamily($repository, $current, $family, DeviceAuthorization::FAMILY_CLOSED);
                }

                return [null, DevicePollResult::DENIED, null];
            }
            $refusal = $this->familyRefusal($current, $family);
            // Since 2.16.0 (audit ZPK-3): the scopes the person may hold now, asked again under the lock at the fetch; a
            // role lost since the approval narrows the token, none left refuses the family (its credential revoked).
            $visible = $refusal === null ? $this->fetchableScopes($current, $family) : [];
            if ($refusal === null && $visible === []) {
                $refusal = DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED;
            }
            if ($refusal === null && !$this->lockLinkedDevice($current)) {
                // Since 2.13.0 (audit ZOD-L1): the device that linked the request signed out or was revoked meanwhile.
                return [null, DevicePollResult::EXPIRED, $this->takeExpired($repository, $current), self::DEVICE_ENDED];
            }
            $this->answerFamily($repository, $current, $family, $refusal === null ? DeviceAuthorization::FAMILY_ISSUED : DeviceAuthorization::FAMILY_CLOSED);

            // Since 2.13.0 the token is issued inside the unit, while the linked device's session is locked.
            return [$current, $refusal, null, $refusal === null ? $this->issueApproved($current, $family, $visible) : null];
        };
        /** @var array{0: DeviceAuthorization|null, 1: string|null, 2: array{user: object|null, clientType: ClientType, credentials: array<string, string>}|null, 3?: array{token: string, expiresAt: string, scopes: list<string>, scopeFamily: string}|string|null} $outcome */
        $outcome                 = $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->runner()->run($unit) : $unit();
        [$current, $why, $taken] = $outcome;
        $last                    = $outcome[3] ?? null;
        if ($taken !== null) {
            $this->revokeTaken($taken, $clientIp, is_string($last) ? $last : self::EXPIRED_UNCLAIMED);
        }
        if (!$current instanceof DeviceAuthorization) {
            return DevicePollResult::error((string) $why);
        }
        if (!is_array($last)) {
            $this->revokeRefused($current->getUser(), $current->getFamilyCredentialId($family), $current->getClientType(), $family, $clientIp, (string) $why);

            return DevicePollResult::error(DevicePollResult::DENIED);
        }
        $this->auditor->record(ClientApiAuditAction::TokenIssued, $current->getUser(), $current->getFamilyCredentialId($family), $current->getClientType(), $clientIp, null, $family);

        return DevicePollResult::issued($last);
    }

    /**
     * The token of an approved family of a multi-family request ({@see self::familyRefusal()} let it through).
     *
     * @param list<string> $scopes Since 2.16.0: the approved scopes still visible ({@see self::fetchableScopes()})
     *
     * @return array{token: string, expiresAt: string, scopes: list<string>, scopeFamily: string}
     */
    private function issueApproved(DeviceAuthorization $current, string $family, array $scopes): array
    {
        /** @var UserInterface $user checked by familyRefusal() (a security user) */
        $user = $current->getUser();

        return $this->authService->issueFamilyToken($user, $current->getClientType(), $current->getFamilyCredentialId($family), $family, $scopes, $current->getDeviceKey(), $this->cleanClientName($current->getClientName(), $current->getClientType()), signInMethod: $current->getSignInMethod());
    }

    /**
     * Since 2.16.0 (audit ZPK-3): the approved scopes of a family the request's user may still hold
     * ({@see self::visibleScopesOf()}), asked when the device fetches the token (empty: none, or no user).
     *
     * @return list<string>
     */
    private function fetchableScopes(DeviceAuthorization $authorization, string $family): array
    {
        $user    = $authorization->getUser();
        $offered = array_values(array_filter($authorization->getOfferedFamilies(), static fn (DeviceScopeRequest $request): bool => $request->family === $family))[0] ?? null;

        return $user === null || !$offered instanceof DeviceScopeRequest ? [] : $this->visibleScopesOf($user, $offered, $authorization->getClientType());
    }

    /**
     * Since 2.7.0: why an approved family of a multi-family request gets no token now (null = it may), with the checks
     * of the single-family exchange: account inactive, family unregistered, family no longer grantable.
     */
    private function familyRefusal(DeviceAuthorization $authorization, string $family): ?string
    {
        $user    = $authorization->getUser();
        $request = null;
        foreach ($authorization->getOfferedFamilies() as $offered) {
            if ($offered->family === $family) {
                $request = $offered;
            }
        }

        return match (true) {
            !$user instanceof UserInterface                                                                      => 'account_inactive',
            $this->accountChecker instanceof ClientAccountChecker && !$this->accountChecker->isUserActive($user) => 'account_inactive',
            !$request instanceof DeviceScopeRequest || !$this->isRequestAvailable($request)                      => DeviceAuthorizationRefusedException::FAMILY_UNAVAILABLE,
            !$this->canGrant($user, $family, $authorization->getClientType())                                    => DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED,
            default                                                                                              => null,
        };
    }

    /**
     * Since 2.7.0: records the answer given to the device for one family, under the request's lock; the request goes
     * once every offered family was answered.
     */
    private function answerFamily(DeviceAuthorizationRepositoryInterface $repository, DeviceAuthorization $authorization, string $family, string $state): void
    {
        $authorization->markFamily($family, $state);
        if ($authorization->allFamiliesAnswered()) {
            // @igor-ignore - Request-scoped value or I/O delegate (response, clock value, repository call); no worker state.
            $repository->remove($authorization);

            return;
        }
        $repository->save($authorization);
    }

    private function cleanClientName(string $clientName, ClientType $clientType): string
    {
        // Since 2.13.0 (audit ZOD-L3): invisible and direction characters go too. Since 2.14.0 also on the way to the host's
        // minter and the token row, for a request stored before.
        return ClientName::clean($clientName, $clientType);
    }

    /**
     * Since 2.13.0 (audit ZOD-L1): whether the device that linked the request still holds a live session (a desktop
     * update credential is none). True for a request no device linked (a new device, a host's browser sign-in) and for a
     * token store that cannot list a device's sessions. A plain read: {@see self::lockLinkedDevice()} decides.
     */
    private function isLinkedDeviceAlive(DeviceAuthorization $authorization): bool
    {
        $store = $this->tokens;
        if ($authorization->getLinkOwnerId() === null || !$store instanceof DeviceClientTokenRepositoryInterface) {
            return true;
        }
        $now = $this->clock->now();
        foreach ($this->linkedSessions($store, $authorization) as $session) {
            if (!$session->expiresAt instanceof DateTimeImmutable || $session->expiresAt > $now) {
                return true;
            }
        }

        return false;
    }

    /**
     * Since 2.13.0 (audit ZOD-L1): {@see self::isLinkedDeviceAlive()} with one live session of the device locked until
     * the caller's transaction ends, the `time` session first: the row a revocation of the device locks first. So a
     * revocation waits for the token about to be issued and then ends it too, or came first and no token is issued.
     * On MariaDB 11.6.2+ (`innodb_snapshot_isolation=ON`) a lock that waited for a revocation fails with error 1020
     * instead (the plain read before it opened the read view): {@see self::poll()} replays the poll in a fresh one.
     */
    private function lockLinkedDevice(DeviceAuthorization $authorization): bool
    {
        $store = $this->tokens;
        if ($authorization->getLinkOwnerId() === null || !$store instanceof DeviceClientTokenRepositoryInterface) {
            return true;
        }

        // @igor-ignore - the closure runs once inside this call, it is not stored.
        return $store->inTransaction(function () use ($store, $authorization): bool {
            foreach ($this->linkedSessions($store, $authorization) as $session) {
                if ($store->lockById($session->id) instanceof ClientToken) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * The sessions of the device that linked the request, `time` first, without its desktop update credential.
     *
     * @return list<ClientSessionRecord>
     */
    private function linkedSessions(DeviceClientTokenRepositoryInterface $store, DeviceAuthorization $authorization): array
    {
        $time  = [];
        $other = [];
        foreach ($store->findDeviceSessions((string) $authorization->getLinkOwnerId(), (string) $authorization->getDeviceKey()) as $session) {
            if ($session->scopeFamily === DeviceScopeFamily::TIME) {
                $time[] = $session;
            } elseif ($session->scopeFamily !== DesktopUpdateCredentials::FAMILY) {
                $other[] = $session;
            }
        }

        return [...$time, ...$other];
    }

    private function checkCapacity(?string $ipPrefix, int $ttl): void
    {
        $retry = $this->rateLimiter->hit('device_prefix', $ipPrefix ?? 'none', $this->maxPendingPerPrefix, $ttl);
        if ($retry > 0) {
            throw new DeviceFlowCapacityExceededException($retry);
        }

        if ($this->maxPending <= 0) {
            return;
        }

        // Expired rows are useless (polling one answers expired_token like an unknown code): drop them first. Since 2.8.0
        // (audit ZGG-I4) a row another request holds is left to a later purge (no 409 / 503 for this unrelated caller).
        $this->purge(self::PURGE_BATCH_SIZE, true);
        if ($this->repository->countUnexpired() >= $this->maxPending) {
            throw new DeviceFlowCapacityExceededException(self::CAPACITY_RETRY_AFTER);
        }
    }

    private function newUserCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::USER_CODE_LENGTH; ++$i) {
            $code .= self::USER_CODE_ALPHABET[random_int(0, strlen(self::USER_CODE_ALPHABET) - 1)];
        }

        return $code;
    }

    private function pending(DeviceAuthorization $authorization): DevicePollResult
    {
        $now        = $this->clock->now();
        $lastPolled = $authorization->getLastPolledAt();
        $tooFast    = $lastPolled instanceof DateTimeImmutable && ($now->getTimestamp() - $lastPolled->getTimestamp()) < max(1, $this->intervalSeconds);
        $authorization->polled($now);
        $this->repository->save($authorization);

        return DevicePollResult::error($tooFast ? DevicePollResult::SLOW_DOWN : DevicePollResult::PENDING);
    }

    private function consumeDenied(DeviceAuthorization $authorization): DevicePollResult
    {
        // @igor-ignore - Request-scoped value or I/O delegate (response, clock value, repository call); no worker state.
        $this->repository->remove($authorization);

        return DevicePollResult::error(DevicePollResult::DENIED);
    }

    /**
     * Since 2.2.1 (audit ZBV-v-I2): refuses the exchange of an approved request (the request is removed first), audits it
     * as `device_denied` with the credential minted at approval and the reason, then asks the minter, best effort, to
     * revoke that credential ({@see OrphanedCredentialRevokerInterface}). A failing revoke is logged; the device is denied.
     *
     * Since 2.8.0 (audit ZGG-I2) the request is removed as read again under its row lock (the bundle's Doctrine store): of
     * two polls refused at once only the one that removed it audits and revokes, once.
     */
    private function refuseExchange(DeviceAuthorization $authorization, ?object $user, ?string $clientIp, string $reason): DevicePollResult
    {
        $repository = $this->repository;
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        $unit = static function () use ($repository, $authorization): ?DeviceAuthorization {
            $current = $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->lockById($authorization->getId()) : $authorization;
            if (!$current instanceof DeviceAuthorization || $current->getStatus() !== DeviceAuthorizationStatus::Approved) {
                return null;
            }
            // @igor-ignore - Request-scoped value or I/O delegate (response, clock value, repository call); no worker state.
            $repository->remove($current);

            return $current;
        };
        $taken = $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->runner()->run($unit) : $unit();
        if ($taken instanceof DeviceAuthorization) {
            $this->revokeRefused($user, $taken->getCredentialId(), $taken->getClientType(), $taken->getScopeFamily(), $clientIp, $reason);
        }

        return DevicePollResult::error(DevicePollResult::DENIED);
    }

    /**
     * Audits a refused exchange as `device_denied` with the credential minted at approval and the reason, then asks the
     * minter, best effort, to revoke that credential ({@see OrphanedCredentialRevokerInterface}); a failing revoke is
     * logged.
     */
    private function revokeRefused(?object $user, ?string $credentialId, ClientType $clientType, string $family, ?string $clientIp, string $reason): void
    {
        $this->auditor->record(ClientApiAuditAction::DeviceDenied, $user, $credentialId, $clientType, $clientIp, $reason, $family);
        if ($credentialId === null || !$this->credentialIssuer instanceof OrphanedCredentialRevokerInterface) {
            return;
        }
        try {
            $this->credentialIssuer->revokeOrphanedCredential($credentialId, $family);
        } catch (Throwable $exception) {
            $this->logger->warning('TimeTrack could not revoke the credential of a refused device exchange; revoke it in the host.', [
                'bundle'    => 'time_track',
                'action'    => 'device_credential_orphaned',
                'reason'    => $reason,
                'family'    => $family,
                'exception' => $exception::class,
            ]);
        }
    }

    private function exchange(DeviceAuthorization $authorization, ?string $clientIp): DevicePollResult
    {
        $user = $authorization->getUser();
        // Since 1.29 (audit SO-L1): an account disabled, locked or expired after the approval gets no token.
        if ($user instanceof UserInterface && $this->accountChecker instanceof ClientAccountChecker && !$this->accountChecker->isUserActive($user)) {
            return $this->refuseExchange($authorization, $user, $clientIp, 'account_inactive');
        }
        // Since 2.2.0 (audit ZBV-L1): a family unregistered after the approval gets no token.
        if (!$this->isFamilyAvailable($authorization)) {
            return $this->refuseExchange($authorization, $user, $clientIp, DeviceAuthorizationRefusedException::FAMILY_UNAVAILABLE);
        }
        // Since 2.4.0 (Beacon spec 262): a module the user lost after the approval gets no token.
        if ($user instanceof UserInterface && !$this->isGrantableTo($authorization, $user)) {
            return $this->refuseExchange($authorization, $user, $clientIp, DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED);
        }
        if (!$user instanceof UserInterface) {
            return DevicePollResult::error(DevicePollResult::EXPIRED);
        }
        // Since 2.16.0 (audit ZPK-3): the scopes the person may hold now, asked again at the fetch with the other grant
        // checks; a role lost since the approval narrows the token, none left refuses it (its credential revoked).
        $scopes = $this->fetchableScopes($authorization, $authorization->getScopeFamily());
        if ($scopes === []) {
            return $this->refuseExchange($authorization, $user, $clientIp, DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED);
        }
        $repository = $this->repository;
        // Since 2.13.0 (audit ZOD-L1) one unit (the bundle's Doctrine store): the request consumed, the linked device's
        // session locked, the token issued. A failure leaves the request approved, so the device's next poll can succeed.
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        $unit = function () use ($repository, $authorization, $user, $scopes): array {
            $unclaimed = $authorization->getUnclaimedCredentials();
            if (!$repository->markConsumed($authorization)) {
                return [null, null];
            }
            if (!$this->lockLinkedDevice($authorization)) {
                return [null, ['credentials' => $unclaimed] + $this->takeExpired($repository, $authorization)];
            }
            $token = $this->authService->issueFamilyToken(
                $user,
                $authorization->getClientType(),
                $authorization->getCredentialId(),
                $authorization->getScopeFamily(),
                $scopes,
                $authorization->getDeviceKey(),
                $this->cleanClientName($authorization->getClientName(), $authorization->getClientType()),
                // Since 2.19.0 (Beacon #160): the sign-in method recorded at approval.
                signInMethod: $authorization->getSignInMethod(),
            );
            // @igor-ignore - Request-scoped value or I/O delegate (response, clock value, repository call); no worker state.
            $repository->remove($authorization);

            return [$token, null];
        };
        /** @var array{0: array{token: string, expiresAt: string, scopes: list<string>, scopeFamily: string}|null, 1: array{user: object|null, clientType: ClientType, credentials: array<string, string>}|null} $outcome */
        $outcome         = $repository instanceof DoctrineOrmDeviceAuthorizationRepository ? $repository->runner()->run($unit) : $unit();
        [$token, $taken] = $outcome;
        if ($token === null) {
            if ($taken !== null) {
                $this->revokeTaken($taken, $clientIp, self::DEVICE_ENDED);
            } else {
                // Since 2.8.0 (audit ZGG-I3): it expired meanwhile: removed and its credentials revoked now, not at a later
                // purge (a no-op when another request consumed or removed it).
                $this->expire($authorization, $clientIp);
            }

            return DevicePollResult::error(DevicePollResult::EXPIRED);
        }
        $this->auditor->record(ClientApiAuditAction::TokenIssued, $user, $authorization->getCredentialId(), $authorization->getClientType(), $clientIp, null, $authorization->getScopeFamily());

        return DevicePollResult::issued($token);
    }
}
