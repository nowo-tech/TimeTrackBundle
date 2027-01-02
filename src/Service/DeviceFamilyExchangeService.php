<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Service;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientApiAuditor;
use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesResolver;
use Nowo\TimeTrackBundle\Client\ClientCapabilityRefusalReasonInterface;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Client\OrphanedCredentialRevokerInterface;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\DeviceFamilyExchange;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationRefusedException;
use Nowo\TimeTrackBundle\Exception\DeviceExchangeRefusedException;
use Nowo\TimeTrackBundle\Port\Internal\ClientCredentialIssuerInterface;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\User\UserInterface;
use Throwable;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function hash_equals;
use function in_array;
use function is_array;
use function is_string;

/**
 * Since 2.9.0 (Beacon Desktop, CLIENTS request 2026-12-02): the **device token exchange** (`POST device/exchange`). A
 * device signed in to time tracking asks, with its `time` token, for the tokens of other scope families (e.g. `chat`,
 * `tasks`) without a second approval page. Each family the person may be granted **now** (the rules of the approval page:
 * still registered, scopes registered, the host's capabilities provider asked with `ANY_CONTEXT`) gets a new host
 * credential ({@see ClientCredentialIssuerInterface::issueForFamily()}, the device's key) and a new session token (the
 * same sliding expiry policy as every client token); every other family is listed as refused, never an error for the
 * whole call.
 *
 * Security (the house device-flow rules of 2.7.x):
 * - only a valid `time` token of an allowed client type (`client_api.device_flow.exchange.client_types`; the caller ran
 *   every API check first: account, credential, rate limit, module);
 * - the time token's row is locked (`SELECT … FOR UPDATE`) and read again, its expiry checked again under the lock: a
 *   token revoked or expired meanwhile mints nothing (401);
 * - one exchange at a time per token: a second call within `replay_window_seconds` answers 409 `exchange_in_progress`
 *   (the claim is taken under the row lock, so two parallel calls never both mint);
 * - `rate_limit` exchanges per token per `rate_limit_window_seconds` (429);
 * - a minted token never expires after the time token it was exchanged for (at issue; audit ZHK-I2);
 * - every exchange **rotates**: the device's previous session of each granted family is deleted (audited
 *   `token_revoked`, reason `exchange_rotated`) and its credential revoked, best effort, when no token uses it any more
 *   ({@see OrphanedCredentialRevokerInterface}); tokens are stored hashed only, never kept recoverable;
 * - credentials minted by a unit that then failed are revoked, best effort (no orphan left behind);
 * - audit with ids only: `token_issued` (reason `device_exchange`, the family, the device key) per minted token,
 *   `device_denied` (the refusal reason) per refused family. Nothing secret is logged.
 *
 * Since 2.13.0 a family may limit what the exchange gives ({@see DeviceScopeFamily::$exchange}), so that a stolen `time`
 * token never becomes a token the person did not approve:
 * - denied: refused {@see self::APPROVAL_REQUIRED}; the device's token of the family, if any, is left alone;
 * - limited: only {@see DeviceScopeFamily::$exchangeScopes}, whatever was asked (the other asked scopes are dropped, as
 *   an unknown scope is; none left = {@see self::APPROVAL_REQUIRED}); a token of the device that holds more than those
 *   scopes (an approval gave it, or an exchange before the limit was set) is not rotated.
 * The rule is asked last, after the person's own refusals, so it only tells what the person could be granted anyway.
 *
 * Since 2.16.0 the host's {@see ClientScopeVisibilityInterface} is asked too, under the
 * time token's row lock: a family keeps only the scopes the person may hold; none left (or a failing check) is refused
 * {@see self::NOT_ALLOWED}. Rotation follows the rules above: only a family the exchange gives a token rotates (a device
 * token holding a now-hidden scope then gives way to the narrower one); a refused family keeps the device's tokens.
 *
 * Stateless (FrankenPHP worker mode, kernel reset false): every read goes to the store or the cache pool.
 */
final readonly class DeviceFamilyExchangeService
{
    /** Audit reason of the tokens minted by an exchange. */
    public const AUDIT_REASON = 'device_exchange';

    /** Refusal of a family that is not registered (or `time`, or none of its asked scopes is registered). */
    public const UNKNOWN_FAMILY = 'unknown_family';

    /** Refusal of a family the person may not use. */
    public const NOT_ALLOWED = ClientCapabilityRefusalReasonInterface::NOT_ALLOWED;

    /** Refusal of a family switched off where the person works. */
    public const FEATURE_OFF = ClientCapabilityRefusalReasonInterface::FEATURE_OFF;

    /**
     * Since 2.13.0: refusal of a family (or of every scope asked of it) the person may be granted, but only by approving
     * this device in the browser (`device/code`): its {@see DeviceScopeFamily::$exchange} is denied or limited.
     */
    public const APPROVAL_REQUIRED = 'approval_required';

    /** Most families one exchange may name. */
    public const MAX_FAMILIES = DeviceScopeFamilyRegistry::MAX_FAMILIES;

    /** Rate-limit bucket of the exchanges of one token. */
    private const BUCKET = 'device_exchange';

    /** Replay-guard bucket of one token. */
    private const REPLAY_BUCKET = 'device_exchange_replay';

    private LoggerInterface $logger;

    /**
     * @param list<string> $clientTypes Client types whose time token may exchange (`desktop`, `extension`)
     * @param int $rateLimit Exchanges per token per window
     * @param int $rateLimitWindowSeconds Window of the rate limit
     * @param int $replayWindowSeconds A second exchange of the same token within this many seconds is refused (409)
     */
    public function __construct(
        private DeviceAuthorizationService $devices,
        private ClientCredentialIssuerInterface $credentialIssuer,
        private ClientAuthService $authService,
        private DeviceSessionCascade $cascade,
        private ClientApiAuditor $auditor,
        private ClientApiRateLimiter $rateLimiter,
        private DeviceScopeFamilyRegistry $families,
        private ?ClientCapabilitiesResolver $capabilities = null,
        private array $clientTypes = ['desktop'],
        private int $rateLimit = 10,
        private int $rateLimitWindowSeconds = 3600,
        private int $replayWindowSeconds = 5,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Exchanges the time token for the tokens of the requested families.
     *
     * @param ClientToken $timeToken The `time` token that authenticated the request (every API check passed)
     * @param UserInterface $user Its owner
     * @param mixed $requested The `families` value: a list of 1..{@see self::MAX_FAMILIES} family keys, or objects
     *                         `{family, scopes?}` (no `scopes` = every scope of the family)
     *
     * @throws InvalidArgumentException When `$requested` is malformed (400; nothing minted, nothing counted)
     * @throws DeviceExchangeRefusedException When the whole call is refused (403, 409, 429, 401; nothing minted)
     * @throws TransientStorageFailure When the storage failed transiently: nothing committed, retry after the window
     *
     * @return list<array{family: string, accessToken: string, expiresAt: string, scopes: list<string>}|array{family: string, refused: string}> One answer per requested family, in the order asked
     */
    public function exchange(ClientToken $timeToken, UserInterface $user, mixed $requested, ?string $clientIp): array
    {
        $asked = $this->parse($requested);
        if ($timeToken->getScopeFamily() !== DeviceScopeFamily::TIME || !in_array($timeToken->getClientType()->value, $this->clientTypes, true)) {
            $this->auditor->denied(DeviceExchangeRefusedException::FORBIDDEN, $timeToken, $clientIp);

            throw new DeviceExchangeRefusedException(DeviceExchangeRefusedException::FORBIDDEN);
        }
        $retry = $this->rateLimiter->hit(self::BUCKET, $timeToken->getId(), $this->rateLimit, $this->rateLimitWindowSeconds);
        if ($retry > 0) {
            $this->auditor->denied(DeviceExchangeRefusedException::RATE_LIMITED, $timeToken, $clientIp);

            throw new DeviceExchangeRefusedException(DeviceExchangeRefusedException::RATE_LIMITED, $retry);
        }

        $ownerId = UserIdResolver::getId($user);
        $granted = [];
        $refused = [];
        foreach ($asked as $family => $request) {
            $reason = $request instanceof DeviceScopeRequest ? $this->refusal($user, $request) : self::UNKNOWN_FAMILY;
            if ($reason !== null || !$request instanceof DeviceScopeRequest) {
                $refused[$family] = $reason;

                continue;
            }
            $granted[$family] = $request;
        }
        // Since 2.13.0: only what each family lets an exchange give, without an approval by the person.
        ['granted' => $granted, 'refused' => $withheld] = $this->exchangeable($granted);
        $refused += $withheld;

        $minted  = [];
        $outcome = $granted === [] ? ['rotated' => [], 'tokens' => [], 'refused' => [], 'deviceKey' => $timeToken->getDeviceKey() ?? $timeToken->getId()] : $this->mint($timeToken, $user, $ownerId, $granted, $minted);
        $refused += $outcome['refused'];

        if ($outcome['rotated'] !== []) {
            $this->cascade->ended($outcome['rotated'], $outcome['deviceKey'], $clientIp, DeviceSessionCascade::REASON_ROTATED);
        }
        $answers = [];
        foreach ($asked as $family => $request) {
            if (isset($outcome['tokens'][$family])) {
                [$credentialId, $token] = $outcome['tokens'][$family];
                $this->audit(fn () => $this->auditor->record(ClientApiAuditAction::TokenIssued, $user, $credentialId, $timeToken->getClientType(), $clientIp, self::AUDIT_REASON, $family, $outcome['deviceKey']));
                $answers[] = ['family' => $family, 'accessToken' => $token['token'], 'expiresAt' => $token['expiresAt'], 'scopes' => $token['scopes']];

                continue;
            }
            $reason = $refused[$family] ?? self::UNKNOWN_FAMILY;
            $this->audit(fn () => $this->auditor->record(ClientApiAuditAction::DeviceDenied, $user, null, $timeToken->getClientType(), $clientIp, $reason, $family, $outcome['deviceKey']));
            $answers[] = ['family' => $family, 'refused' => $reason];
        }
        $this->logger->info('TimeTrack device token exchange.', ['bundle' => 'time_track', 'action' => 'client_device_exchange', 'client' => $timeToken->getClientType()->value, 'minted' => count($outcome['tokens']), 'refused' => count($answers) - count($outcome['tokens']), 'rotated' => count($outcome['rotated'])]);

        return $answers;
    }

    /**
     * The asked families, by key, in the order asked: a {@see DeviceScopeRequest} for a registered family (other than
     * `time`) with at least one registered scope asked, null otherwise (refused `unknown_family`).
     *
     * @throws InvalidArgumentException When the value is not a list of 1..{@see self::MAX_FAMILIES} family keys or
     *                                  `{family, scopes?}` objects, or names a family twice
     *
     * @return array<string, DeviceScopeRequest|null>
     */
    public function parse(mixed $requested): array
    {
        if (!is_array($requested) || !array_is_list($requested) || $requested === [] || count($requested) > self::MAX_FAMILIES) {
            throw new InvalidArgumentException('families must be a list of 1 to ' . self::MAX_FAMILIES . ' scope families.');
        }
        $asked = [];
        foreach ($requested as $entry) {
            $key    = is_array($entry) ? ($entry['family'] ?? null) : $entry;
            $scopes = is_array($entry) ? ($entry['scopes'] ?? null) : null;
            if (!is_string($key) || !DeviceScopeFamily::isKey($key) || ($scopes !== null && (!is_array($scopes) || !array_is_list($scopes)))) {
                throw new InvalidArgumentException('Each families entry is a family key, or an object with a family key and an optional scopes list.');
            }
            if (array_key_exists($key, $asked)) {
                throw new InvalidArgumentException('A scope family is named twice.');
            }
            $family = $key === DeviceScopeFamily::TIME ? null : $this->families->get($key);
            if (!$family instanceof DeviceScopeFamily) {
                $asked[$key] = null;

                continue;
            }
            $values      = $scopes === null ? $family->scopeValues() : array_values(array_filter($family->scopeValues(), static fn (string $value): bool => in_array($value, $scopes, true)));
            $asked[$key] = $values === [] ? null : new DeviceScopeRequest($key, $values);
        }

        return $asked;
    }

    /**
     * Why the person may not be granted the family now (null = they may): the approval page's rules.
     */
    private function refusal(UserInterface $user, DeviceScopeRequest $request): ?string
    {
        return match ($this->devices->grantRefusal($user, $request)) {
            null                                                    => null,
            DeviceAuthorizationRefusedException::FAMILY_UNAVAILABLE => self::UNKNOWN_FAMILY,
            default                                                 => $this->capabilities instanceof ClientCapabilitiesResolver ? $this->capabilities->refusalReason($user, $request->family) : self::NOT_ALLOWED,
        };
    }

    /**
     * Since 2.13.0: the requests cut down to what their family lets an exchange give now ({@see DeviceScopeFamily::$exchange}),
     * read from the registry on every call.
     *
     * @param array<string, DeviceScopeRequest> $requests
     *
     * @return array{granted: array<string, DeviceScopeRequest>, limits: array<string, list<string>>, refused: array<string, string>} `limits`: the scopes an exchange may give, by granted family with a limited exchange
     */
    private function exchangeable(array $requests): array
    {
        $registered = $this->families->all();
        $result     = ['granted' => [], 'limits' => [], 'refused' => []];
        foreach ($requests as $key => $request) {
            $family = $registered[$key] ?? null;
            if (!$family instanceof DeviceScopeFamily) {
                $result['refused'][$key] = self::UNKNOWN_FAMILY;

                continue;
            }
            $scopes = array_values(array_intersect($request->scopes, $family->exchangeableScopes()));
            if ($scopes === []) {
                $result['refused'][$key] = self::APPROVAL_REQUIRED;

                continue;
            }
            $result['granted'][$key] = new DeviceScopeRequest($key, $scopes);
            if ($family->exchange === DeviceFamilyExchange::Limited) {
                $result['limits'][$key] = $family->exchangeableScopes();
            }
        }

        return $result;
    }

    /**
     * Under the time token's row lock: the replay claim, the rotation of the device's sessions of the granted families,
     * one credential and one token per granted family. Credentials minted by a unit that then failed are revoked, best
     * effort, before the failure is rethrown.
     *
     * Since 2.13.0 (audit ZOD-L2) what each family lets an exchange give is read again under the lock: an exchange that
     * waited there while a host changed the setting and revoked the device's tokens gives nothing the new one forbids.
     *
     * @param array<string, DeviceScopeRequest> $asked
     * @param list<array{0: string, 1: string}> $minted Filled with `[credential id, family]` as credentials are minted
     *
     * @return array{rotated: list<ClientSessionRecord>, tokens: array<string, array{0: string, 1: array{token: string, expiresAt: string, scopes: list<string>, scopeFamily: string}}>, refused: array<string, string>, deviceKey: string}
     */
    private function mint(ClientToken $timeToken, UserInterface $user, string $ownerId, array $asked, array &$minted): array
    {
        $store   = $this->cascade->store();
        $tokenId = $timeToken->getId();
        $hash    = $timeToken->getTokenHash();
        // @igor-ignore - the closure runs once inside this call, it is not stored.
        $unit = function () use ($store, $tokenId, $hash, $user, $ownerId, $asked, &$minted): array {
            $locked = $store->lockById($tokenId);
            if (!$locked instanceof ClientToken || !hash_equals($hash, $locked->getTokenHash()) || $locked->getScopeFamily() !== DeviceScopeFamily::TIME) {
                throw new DeviceExchangeRefusedException(DeviceExchangeRefusedException::INVALID_TOKEN);
            }
            $retry = $this->rateLimiter->claim(self::REPLAY_BUCKET, $tokenId, $this->replayWindowSeconds);
            if ($retry > 0) {
                throw new DeviceExchangeRefusedException(DeviceExchangeRefusedException::IN_PROGRESS, $retry);
            }
            // Before any plain read of this transaction, so nothing older than the lock is seen.
            ['granted' => $granted, 'limits' => $limits, 'refused' => $refused] = $this->exchangeable($asked);
            // Since 2.16.0 (Beacon 2026-12-23): only the scopes the person may hold (the host's ClientScopeVisibilityInterface,
            // fail closed), asked under the lock with the rest of the rules; a family with none left is refused not_allowed.
            foreach ($granted as $family => $request) {
                $visible = $this->devices->visibleScopesOf($user, $request);
                if ($visible === []) {
                    unset($granted[$family]);
                    $refused[$family] = self::NOT_ALLOWED;

                    continue;
                }
                $granted[$family] = new DeviceScopeRequest($family, $visible);
            }
            $deviceKey = $locked->getDeviceKey() ?? $locked->getId();
            $rotated   = [];
            $sessions  = $store->findDeviceSessions($ownerId, $deviceKey);
            // Since 2.15.0 (audit ZPH-1): a family with its own windows inherits the device's session of the family, read
            // before the rotation; past those windows the exchange gives nothing (an approval is needed) and the device's
            // tokens of the family are kept, so a second exchange cannot start the windows again.
            $lineage = [];
            foreach (array_keys($granted) as $family) {
                $inherited = $this->authService->exchangeLineage($family, $locked, $sessions);
                if ($inherited === null) {
                    unset($granted[$family]);
                    $refused[$family] = self::APPROVAL_REQUIRED;

                    continue;
                }
                $lineage[$family] = $inherited;
            }
            foreach ($sessions as $session) {
                if ($session->id === $tokenId || !isset($granted[$session->scopeFamily])) {
                    continue;
                }
                // Since 2.13.0: a token with more than a limited family's exchange may give is never replaced by a
                // narrower one (a store that does not read the scopes rotates it, as up to 2.12).
                if (isset($limits[$session->scopeFamily]) && array_diff($session->scopes ?? [], $limits[$session->scopeFamily]) !== []) {
                    continue;
                }
                $rotated[] = $session;
            }
            if ($rotated !== []) {
                // @igor-ignore - Request-scoped I/O delegate (repository call); no worker state.
                $store->removeByIds(array_map(static fn (ClientSessionRecord $session): string => $session->id, $rotated));
            }
            $clientType = $locked->getClientType();
            $clientName = $locked->getClientName() ?? $clientType->value;
            // Audit ZHK-I2: a minted token never outlives the time token it was exchanged for (at issue). Since 2.19.0 (Beacon
            // #160) it records the time token's sign-in method: the device's session began that way.
            $notAfter = $locked->getExpiresAt();
            $tokens   = [];
            foreach ($granted as $family => $request) {
                $credentialId = $this->credentialIssuer->issueForFamily($user, new DeviceCredentialRequest(TimeTrackUserRefs::fromUser($user), $clientType, $clientName, $family, $request->scopes, $deviceKey));
                $minted[]     = [$credentialId, $family];
                // @igor-ignore - Request-scoped value or I/O delegate (repository call); no worker state.
                $tokens[$family] = [$credentialId, $this->authService->issueFamilyToken($user, $clientType, $credentialId, $family, $request->scopes, $deviceKey, $clientName, $notAfter, $lineage[$family]['originIssuedAt'] ?? null, $lineage[$family]['lastUsedAt'] ?? null, $locked->getSignInMethod())];
            }

            return ['rotated' => $rotated, 'tokens' => $tokens, 'refused' => $refused, 'deviceKey' => $deviceKey];
        };

        try {
            /* @var array{rotated: list<ClientSessionRecord>, tokens: array<string, array{0: string, 1: array{token: string, expiresAt: string, scopes: list<string>, scopeFamily: string}}>, refused: array<string, string>, deviceKey: string} */
            return $store->inTransaction($unit);
        } catch (Throwable $failure) {
            $this->revokeMinted($minted);

            throw $failure;
        }
    }

    /**
     * Runs one audit after the commit: a failing audit listener is logged and never loses the minted tokens (the device
     * would get an error for tokens that are already valid, and its retry would hit the replay window).
     *
     * @param callable(): void $record
     */
    private function audit(callable $record): void
    {
        try {
            $record();
        } catch (Throwable $exception) {
            $this->logger->warning('TimeTrack device token exchange audit listener failed.', ['bundle' => 'time_track', 'action' => 'client_device_exchange', 'exception' => $exception::class]);
        }
    }

    /**
     * Best effort: the credentials a failed unit minted (no token of them was committed).
     *
     * @param list<array{0: string, 1: string}> $minted
     */
    private function revokeMinted(array $minted): void
    {
        $issuer = $this->credentialIssuer;
        if ($minted === [] || !$issuer instanceof OrphanedCredentialRevokerInterface) {
            return;
        }
        foreach ($minted as [$credentialId, $family]) {
            try {
                $issuer->revokeOrphanedCredential($credentialId, $family);
            } catch (Throwable $exception) {
                $this->logger->warning('TimeTrack could not revoke the credential of a failed device token exchange; revoke it in the host.', [
                    'bundle'    => 'time_track',
                    'action'    => 'device_credential_orphaned',
                    'reason'    => self::AUDIT_REASON,
                    'family'    => $family,
                    'exception' => $exception::class,
                ]);
            }
        }
    }
}
