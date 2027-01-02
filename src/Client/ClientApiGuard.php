<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use Nowo\TimeTrackBundle\Dto\ClientUpdaterAccess;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Support\IpPrefix;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;

use function in_array;
use function is_string;
use function sprintf;
use function str_starts_with;
use function substr;
use function trim;

/**
 * Stateless request checks of the client API (contract v0.2 §3/§4/§6), in this order: per-IP rate limit, Bearer
 * token, account status of the token user (since 1.29, {@see ClientAccountChecker}, `client_api.user_checker`),
 * per-request credential state ({@see ClientCredentialStateInterface}), per-token rate limit, scope family (since
 * 2.2.0: only a `time` token opens the time API), scope, tenant context (since 2.2.0, {@see ClientContextResolver}).
 * Never reads or writes the session. Every refusal is audited ({@see ClientApiAuditor::denied()}).
 *
 * Since 2.2.0 the same checks serve the other families' APIs through {@see self::check()} (used by
 * {@see ClientFamilyTokenAuthenticator}).
 *
 * Since 2.4.0 (Beacon spec 262 block B), with a host {@see ClientCapabilitiesProviderInterface}, a last check asks
 * whether the person may still use the token's module (scope family) in the request's context: refused, the request
 * answers `403 module_forbidden` (`module` = the family) and the token stays valid.
 *
 * Since 2.18.0 (Beacon #797), with `client_api.identity_scope.enabled`, the scope check of a `time` token reads its
 * **effective** scopes ({@see IdentityScopePolicy::effectiveScopes()}: approved ∩ allowed now, or `identity:read`
 * alone), still before the module check, so a token without the route's scope answers `403 insufficient_scope`, never
 * `module_forbidden`. The identity routes ({@see self::authenticateIdentity()}) skip the module check for a token whose
 * effective list is `["identity:read"]`.
 */
final readonly class ClientApiGuard
{
    private ClientContextResolver $contexts;

    private ClientCapabilitiesResolver $capabilities;

    private UpdateCredentialStateInterface $updateCredentialState;

    private IdentityScopePolicy $identityScopes;

    /**
     * Receives the collaborators of the checks.
     *
     * @param ClientContextResolver|null $contexts Since 2.2.0: the tenant context check (null = off)
     * @param ClientCapabilitiesResolver|null $capabilities Since 2.4.0: the module check (null = off, every family usable)
     * @param DesktopUpdateCredentials|null $updateCredentials Since 2.12.0: the desktop update credentials of {@see self::authenticateUpdater()} (null = refused)
     * @param UpdateCredentialStateInterface|null $updateCredentialState Since 2.12.0: the host check of an update credential (null = {@see AllowAllUpdateCredentialState})
     * @param IdentityScopePolicy|null $identityScopes Since 2.18.0: the effective scopes and the identity scope (null = off)
     */
    public function __construct(
        private ClientAuthService $authService,
        private ClientResponseFactory $responseFactory,
        private ClientApiRateLimiter $rateLimiter,
        private ClientApiSettingsProviderInterface $settingsProvider,
        private ClientCredentialStateInterface $credentialState,
        private ClientApiAuditor $auditor,
        private ?ClientAccountChecker $accountChecker = null,
        ?ClientContextResolver $contexts = null,
        ?ClientCapabilitiesResolver $capabilities = null,
        private ?DesktopUpdateCredentials $updateCredentials = null,
        ?UpdateCredentialStateInterface $updateCredentialState = null,
        ?IdentityScopePolicy $identityScopes = null,
    ) {
        $this->identityScopes        = $identityScopes ?? new IdentityScopePolicy();
        $this->contexts              = $contexts ?? new ClientContextResolver();
        $this->capabilities          = $capabilities ?? new ClientCapabilitiesResolver();
        $this->updateCredentialState = $updateCredentialState ?? new AllowAllUpdateCredentialState();
    }

    /**
     * Per-IP rate limit of an unauthenticated route (`device` = the stricter device-flow bucket); null when allowed.
     * IPv6 clients are keyed by their /64 ({@see IpPrefix::rateLimitKey()}).
     */
    public function limitIp(Request $request, bool $device = false): ?Response
    {
        $retry = $this->hitIp($request->getClientIp(), $device);

        return $retry > 0 ? $this->tooManyRequests($request, $retry, null) : null;
    }

    /**
     * Authenticates the request and checks the scope; returns the principal or the error response. Since 2.2.0 a token of
     * another scope family is refused (`403 insufficient_scope`), and with a context policy the context header is checked
     * and the allowed key set as the {@see CurrentClientContext::ATTRIBUTE} request attribute.
     *
     * @param ClientScope|null $scope Required scope (null = any valid `time` token; since 2.18.0 one whose effective list holds a time-data scope, else `403 insufficient_scope`)
     */
    public function authenticate(Request $request, ?ClientScope $scope = null): ClientApiPrincipal|Response
    {
        $check = $this->check(
            self::bearerToken($request),
            $request->getClientIp(),
            DeviceScopeFamily::TIME,
            $scope?->value,
            $this->contextHeader($request),
        );

        return $this->principalOrError($request, $check);
    }

    /**
     * Since 2.18.0 (Beacon #797): authenticates a request of an **identity route** of the time API (`GET me`, `POST
     * device/exchange`): the checks of {@see self::authenticate()} without a required scope, except that the module check
     * is skipped for a `time` token whose effective list is `["identity:read"]` (only while
     * `client_api.identity_scope.enabled` is true). Every other token keeps the module check, as before.
     */
    public function authenticateIdentity(Request $request): ClientApiPrincipal|Response
    {
        $check = $this->run(self::bearerToken($request), $request->getClientIp(), DeviceScopeFamily::TIME, null, $this->contextHeader($request), true, true);

        return $this->principalOrError($request, $check);
    }

    /**
     * Since 2.4.0: authenticates a token of **any** registered scope family, without the module check (`GET
     * me/capabilities`: a device whose module was revoked must still learn what it may use). The other checks are those of
     * {@see self::authenticate()}; a token of a family that is no longer registered answers `403 insufficient_scope`.
     */
    public function authenticateAnyFamily(Request $request): ClientApiPrincipal|Response
    {
        $check = $this->run(self::bearerToken($request), $request->getClientIp(), null, null, $this->contextHeader($request), false);

        return $this->principalOrError($request, $check);
    }

    /**
     * The principal of a passed check (the context set as the {@see CurrentClientContext::ATTRIBUTE} request attribute),
     * or the error response.
     */
    private function principalOrError(Request $request, ClientTokenCheck $check): ClientApiPrincipal|Response
    {
        if ($check->token instanceof ClientToken && $check->user instanceof UserInterface) {
            $request->attributes->set(CurrentClientContext::ATTRIBUTE, $check->contextKey);

            return new ClientApiPrincipal($check->user, $check->token, $check->contextKey, $check->scopes);
        }

        return $this->errorResponse($request, $check);
    }

    /**
     * Since 2.12.0: authenticates the host's **desktop updater route** (and only that route): either a session token of
     * any registered scope family, with exactly the checks of {@see self::authenticateAnyFamily()}, or a desktop update
     * credential ({@see DesktopUpdateCredentials}, Bearer value `ttu_…`) while the desktop is signed out.
     *
     * The update credential's checks, in this order: the per-IP limit of the client API, the per-IP limit of update
     * credentials (`client_api.update_credential.rate_limit.per_ip`), the credential (valid, not expired, its family the
     * reserved one), the account (user checker, as for any token), the host's {@see UpdateCredentialStateInterface}
     * (`client_api.update_credential.state`; never {@see ClientCredentialStateInterface}: the credential does not depend on
     * the host credential of its sign-in), the per-credential limit (`rate_limit.per_credential`). No scope, context or module check: an update answer is the same
     * for everyone. With the feature off, an update credential is `401 invalid_token`.
     *
     * The answer carries no personal data ({@see ClientUpdaterAccess}); refusals are those of the other guard methods
     * (`401 invalid_token`, `429 rate_limited` with `Retry-After`, and for a session token the `403` of
     * {@see self::authenticateAnyFamily()}), audited without the credential or its hash.
     */
    public function authenticateUpdater(Request $request): ClientUpdaterAccess|Response
    {
        $plain = self::bearerToken($request);
        if ($plain === null || !DesktopUpdateCredentials::isUpdateCredential($plain)) {
            $principal = $this->authenticateAnyFamily($request);

            return $principal instanceof ClientApiPrincipal ? new ClientUpdaterAccess(ClientUpdaterAccess::VIA_SESSION, $principal->token->getClientType()) : $principal;
        }

        $check = $this->checkUpdateCredential($plain, $request->getClientIp());

        return $check->token instanceof ClientToken && $check->user instanceof UserInterface ? new ClientUpdaterAccess(ClientUpdaterAccess::VIA_UPDATE_CREDENTIAL, $check->token->getClientType()) : $this->errorResponse($request, $check);
    }

    /**
     * Since 2.12.0: the checks of an update credential on the updater route (see {@see self::authenticateUpdater()}).
     */
    private function checkUpdateCredential(string $plain, ?string $clientIp): ClientTokenCheck
    {
        $credentials = $this->updateCredentials;
        $enabled     = $credentials instanceof DesktopUpdateCredentials && $credentials->isEnabled();
        $retry       = $this->hitIp($clientIp, false);
        if ($retry === 0 && $enabled) {
            $retry = $this->rateLimiter->hit('update_ip', IpPrefix::rateLimitKey($clientIp), $credentials->perIpLimit(), $credentials->windowSeconds());
        }
        if ($retry > 0) {
            $this->auditor->denied('rate_limited', null, $clientIp, DesktopUpdateCredentials::FAMILY);

            return ClientTokenCheck::refused('rate_limited', $retry);
        }

        $token = $enabled ? $this->authService->findUpdateCredential($plain) : null;
        if (!$token instanceof ClientToken || !$credentials instanceof DesktopUpdateCredentials) {
            $this->auditor->denied('invalid_token', null, $clientIp, DesktopUpdateCredentials::FAMILY);

            return ClientTokenCheck::refused('invalid_token');
        }
        /** @var UserInterface $user checked by ClientAuthService::findUpdateCredential() */
        $user = $token->getUser();
        if ($this->accountChecker instanceof ClientAccountChecker && !$this->accountChecker->isActive($token, $user)) {
            $this->auditor->denied('account_inactive', $token, $clientIp);

            return ClientTokenCheck::refused('invalid_token');
        }
        if (!$this->updateCredentialState->isActive(DesktopUpdateCredentials::viewOf($token))) {
            $this->auditor->denied('credential_inactive', $token, $clientIp);

            return ClientTokenCheck::refused('invalid_token');
        }
        // Keyed by the row id (never the hash): the limiter's cache keys are no oracle of the credential.
        $retry = $this->rateLimiter->hit('update_credential', $token->getId(), $credentials->perCredentialLimit(), $credentials->windowSeconds());
        if ($retry > 0) {
            $this->auditor->denied('rate_limited', $token, $clientIp);

            return ClientTokenCheck::refused('rate_limited', $retry, null, $token);
        }
        $this->authService->touchIfStale($token);

        return ClientTokenCheck::passed($token, $user, null);
    }

    /**
     * Since 2.2.0: the checks of {@see self::authenticate()} for any scope family, without HTTP types. A refusal is
     * audited with the family; nothing is written but the token's last-used time.
     *
     * @param string|null $plainToken Bearer token (null when absent)
     * @param string $scopeFamily The family of the API (a token of another family is refused)
     * @param string|null $scope Required scope value of that family (null = any)
     * @param string|null $requestedContext Context header value (null when absent)
     *
     * @internal
     */
    public function check(?string $plainToken, ?string $clientIp, string $scopeFamily, ?string $scope = null, ?string $requestedContext = null): ClientTokenCheck
    {
        return $this->run($plainToken, $clientIp, $scopeFamily, $scope, $requestedContext, true);
    }

    /**
     * Since 2.4.0: the token checks; `$scopeFamily` null accepts a token of any registered family, `$moduleCheck` asks the
     * capabilities provider last. Since 2.18.0 `$identityRoute` skips it for an identity-only `time` token.
     */
    private function run(?string $plainToken, ?string $clientIp, ?string $scopeFamily, ?string $scope, ?string $requestedContext, bool $moduleCheck, bool $identityRoute = false): ClientTokenCheck
    {
        $retry = $this->hitIp($clientIp, false);
        if ($retry > 0) {
            $this->auditor->denied('rate_limited', null, $clientIp, $scopeFamily);

            return ClientTokenCheck::refused('rate_limited', $retry);
        }

        $token = $plainToken !== null ? $this->authService->findToken($plainToken) : null;
        if (!$token instanceof ClientToken) {
            if ($plainToken !== null) {
                $this->auditor->denied('invalid_token', null, $clientIp, $scopeFamily);
            }

            return ClientTokenCheck::refused('invalid_token');
        }

        /** @var UserInterface $user checked by ClientAuthService::findToken() */
        $user = $token->getUser();

        if ($this->accountChecker instanceof ClientAccountChecker && !$this->accountChecker->isActive($token, $user)) {
            $this->auditor->denied('account_inactive', $token, $clientIp);

            return ClientTokenCheck::refused('invalid_token');
        }

        if (!$this->credentialState->isActive($token)) {
            $this->auditor->denied('credential_inactive', $token, $clientIp);

            return ClientTokenCheck::refused('invalid_token');
        }

        $settings = $this->settingsProvider->getSettings();
        $retry    = $this->rateLimiter->hit('token', $token->getTokenHash(), $settings->perTokenLimit, $settings->windowSeconds);
        if ($retry > 0) {
            $this->auditor->denied('rate_limited', $token, $clientIp);

            return ClientTokenCheck::refused('rate_limited', $retry, null, $token);
        }

        // Since 2.4.0: `me/capabilities` takes a token of any family that is still registered.
        if ($scopeFamily === null) {
            $scopeFamily = $token->getScopeFamily();
            if (!$this->capabilities->isRegistered($scopeFamily)) {
                $this->auditor->denied('scope_family', $token, $clientIp);

                return ClientTokenCheck::refused('insufficient_scope', 0, $scopeFamily, $token);
            }
        }

        // Since 2.2.0 (Beacon Desktop R3): a token opens the API of its own scope family only.
        if ($token->getScopeFamily() !== $scopeFamily) {
            $this->auditor->denied('scope_family', $token, $clientIp);

            return ClientTokenCheck::refused('insufficient_scope', 0, $scope ?? $scopeFamily, $token);
        }

        // Since 2.18.0 (Beacon #797, C-6): the effective scopes of this request (the stored ones while the identity scope
        // is off, or for another family), checked before the context and the module.
        $effective = $this->identityScopes->effectiveScopes($token, $user);
        if ($scope !== null && !in_array($scope, $effective, true)) {
            $this->auditor->denied('insufficient_scope', $token, $clientIp);

            return ClientTokenCheck::refused('insufficient_scope', 0, $scope, $token);
        }
        // Since 2.18.0 (audits ZWB-4, ZWB-v-2): "any valid token" ({@see self::authenticate()} and {@see self::check()}
        // without a scope) means a `time` token whose effective list holds a time-data scope, even with the identity
        // scope turned off after issuance; only the identity routes and `me/capabilities` take another. One exception
        // keeps 2.17: a token stored with no scope while the option is off.
        if ($scope === null && $moduleCheck && !$identityRoute && $token->isTimeFamily() && !ClientScope::holdsDataValue($effective)
            && ($this->identityScopes->isEnabled() || $token->getScopeValues() !== [])) {
            $this->auditor->denied('insufficient_scope', $token, $clientIp);

            return ClientTokenCheck::refused('insufficient_scope', 0, $scopeFamily, $token);
        }

        [$contextKey, $contextError] = $this->contexts->resolve($user, $requestedContext, $scopeFamily);
        if ($contextError !== null) {
            $this->auditor->denied($contextError, $token, $clientIp);

            return ClientTokenCheck::refused($contextError, 0, null, $token);
        }

        // Since 2.4.0 (Beacon spec 262): the person may still use the module, in this context (the token stays valid).
        // Since 2.18.0 (Beacon #797): an identity route takes an identity-only token without the module check.
        $moduleCheck = $moduleCheck && (!$identityRoute || !$this->identityScopes->isIdentityOnly($effective));
        if ($moduleCheck && $this->capabilities->isEnforced() && !$this->capabilities->canUseInRequest($user, $scopeFamily, $contextKey)) {
            $this->auditor->denied(ClientCapabilitiesResolver::MODULE_FORBIDDEN, $token, $clientIp);

            return ClientTokenCheck::refused(ClientCapabilitiesResolver::MODULE_FORBIDDEN, 0, $scopeFamily, $token);
        }

        // Since 1.29 (audit SO-I1) the last-used time is written only for an active account (since 2.7.0 also an active
        // credential); since 2.15.0 (audit ZPH-2) only for a request that passed every check, so refused requests never
        // keep a family's idle window open. Since 2.7.0 (audit ZFZ-L2) the expiry slides on the same condition, at most
        // once per last-used refresh.
        if ($this->authService->touchIfStale($token)) {
            $this->authService->slideExpiry($token);
        }

        return ClientTokenCheck::passed($token, $user, $contextKey, $effective);
    }

    /**
     * Since 2.2.0 (Beacon Desktop, Q-BD-6 / Q-BD-19): the device key and the owner's user id of a token a device presents
     * on `device/code` to join the new family's token to the same device row — the token must pass the same checks as on
     * any API request (valid, account active, credential active), whatever its family. Null (audited) otherwise. The
     * owner is stored on the request: only that user may approve it (audit ZBV-M1).
     *
     * @return array{deviceKey: string, ownerId: string, user: UserInterface}|null Since 2.7.0 also the token owner (`user`)
     */
    public function deviceLinkOf(string $plainToken, ?string $clientIp): ?array
    {
        $token = $this->authService->findToken($plainToken);
        if (!$token instanceof ClientToken) {
            $this->auditor->denied('invalid_token', null, $clientIp);

            return null;
        }
        /** @var UserInterface $user checked by ClientAuthService::findToken() */
        $user = $token->getUser();
        if ($this->accountChecker instanceof ClientAccountChecker && !$this->accountChecker->isActive($token, $user)) {
            $this->auditor->denied('account_inactive', $token, $clientIp);

            return null;
        }
        if (!$this->credentialState->isActive($token)) {
            $this->auditor->denied('credential_inactive', $token, $clientIp);

            return null;
        }

        return ['deviceKey' => $token->getDeviceKey() ?? $token->getId(), 'ownerId' => UserIdResolver::getId($user), 'user' => $user];
    }

    /**
     * Plain Bearer token of the request (null when absent or blank).
     */
    public static function bearerToken(Request $request): ?string
    {
        return self::bearerFromHeader((string) $request->headers->get('Authorization', ''));
    }

    /**
     * Since 2.2.0: plain Bearer token of an `Authorization` header value (null when absent or blank).
     */
    public static function bearerFromHeader(?string $header): ?string
    {
        if ($header === null || !str_starts_with($header, 'Bearer ')) {
            return null;
        }

        $token = trim(substr($header, 7));

        return $token !== '' ? $token : null;
    }

    /**
     * Since 2.2.0: the value of the configured context header (null when absent).
     */
    public function contextHeader(Request $request): ?string
    {
        $value = $request->headers->get($this->contexts->headerName());

        return is_string($value) ? $value : null;
    }

    private function hitIp(?string $clientIp, bool $device): int
    {
        $settings = $this->settingsProvider->getSettings();
        $ip       = IpPrefix::rateLimitKey($clientIp);

        return $device
            ? $this->rateLimiter->hit('device_ip', $ip, $settings->deviceIpLimit, $settings->windowSeconds)
            : $this->rateLimiter->hit('ip', $ip, $settings->perIpLimit, $settings->windowSeconds);
    }

    private function errorResponse(Request $request, ClientTokenCheck $check): JsonResponse
    {
        return match ($check->error) {
            'rate_limited' => $this->responseFactory->error('rate_limited', 'Too many requests. Try again later.', Response::HTTP_TOO_MANY_REQUESTS, $request, [
                'Retry-After' => (string) $check->retryAfter,
            ]),
            'insufficient_scope' => $this->responseFactory->error('insufficient_scope', sprintf('The token lacks the "%s" scope.', (string) $check->requiredScope), Response::HTTP_FORBIDDEN, $request, [
                'WWW-Authenticate' => sprintf('Bearer error="insufficient_scope", scope="%s"', (string) $check->requiredScope),
            ]),
            ClientContextResolver::FORBIDDEN             => $this->responseFactory->error(ClientContextResolver::FORBIDDEN, 'The context is unknown or not available to you.', Response::HTTP_FORBIDDEN, $request),
            ClientCapabilitiesResolver::MODULE_FORBIDDEN => $this->moduleForbidden($request, (string) $check->requiredScope),
            ClientContextResolver::REQUIRED              => $this->responseFactory->error(ClientContextResolver::REQUIRED, sprintf('Name the context in the %s header.', $this->contexts->headerName()), Response::HTTP_BAD_REQUEST, $request),
            default                                      => $this->responseFactory->error('invalid_token', 'Missing, invalid, expired or revoked token.', Response::HTTP_UNAUTHORIZED, $request, [
                'WWW-Authenticate' => 'Bearer error="invalid_token"',
            ]),
        };
    }

    /**
     * Since 2.4.0: the answer to a request of a module (scope family) the person may no longer use: `403
     * module_forbidden` with the family as `module` (refresh `GET me/capabilities`, keep the token).
     */
    public function moduleForbidden(Request $request, string $scopeFamily, string $message = 'You may not use this module now. Refresh the capabilities; the token is still valid.'): JsonResponse
    {
        return $this->responseFactory->error(ClientCapabilitiesResolver::MODULE_FORBIDDEN, $message, Response::HTTP_FORBIDDEN, $request, [], ['module' => $scopeFamily]);
    }

    private function tooManyRequests(Request $request, int $retryAfter, ?ClientToken $token): JsonResponse
    {
        $this->auditor->denied('rate_limited', $token, $request->getClientIp());

        return $this->responseFactory->error('rate_limited', 'Too many requests. Try again later.', Response::HTTP_TOO_MANY_REQUESTS, $request, [
            'Retry-After' => (string) $retryAfter,
        ]);
    }
}
