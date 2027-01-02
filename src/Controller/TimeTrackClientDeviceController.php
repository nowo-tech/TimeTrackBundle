<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Controller;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientApiPrincipal;
use Nowo\TimeTrackBundle\Client\ClientResponseFactory;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Exception\DeviceExchangeRefusedException;
use Nowo\TimeTrackBundle\Exception\DeviceFlowCapacityExceededException;
use Nowo\TimeTrackBundle\Routing\TimeTrackRouteLoader;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function is_array;
use function is_string;
use function json_decode;
use function rawurlencode;
use function str_contains;

/**
 * Device flow endpoints of the client API (contract v0.2 §2): `POST device/code` and `POST device/token`. Stateless,
 * limited per IP (`client_api.rate_limit.device_per_ip`).
 *
 * Since 2.2.0 (contract v0.5, Beacon Desktop BD-2) `device/code` takes an optional `family` (a registered scope family,
 * default `time`); its scopes must all belong to one family (`400 invalid_scope` otherwise), and an optional Bearer token
 * the device already holds joins the new token to that device. `device/token` answers the token's `scopeFamily` too.
 *
 * Since 2.9.0 `device/exchange` (`client_api.device_flow.exchange.enabled`) trades a `time` token for the tokens of other
 * scope families on the same device ({@see DeviceFamilyExchangeService}).
 */
#[Route(requirements: TimeTrackRouteLoader::REQUIREMENTS)]
final readonly class TimeTrackClientDeviceController
{
    /**
     * @param string|null $verificationUri Absolute URL of the host verification page (`client_api.device_flow.verification_uri`)
     * @param string|null $verificationRoute Route of the default page, used when no URI is configured
     * @param DeviceFamilyExchangeService|null $exchange Since 2.9.0: the device token exchange (null = off: `device/exchange` answers 404)
     * @param DesktopUpdateCredentials|null $updateCredentials Since 2.12.0: the update credential of a desktop's `time` token (null = off)
     */
    public function __construct(
        private DeviceAuthorizationService $deviceService,
        private ClientResponseFactory $responseFactory,
        private ClientApiGuard $guard,
        private UrlGeneratorInterface $urlGenerator,
        private ?string $verificationUri = null,
        private ?string $verificationRoute = null,
        private DeviceScopeFamilyRegistry $families = new DeviceScopeFamilyRegistry(),
        private ?DeviceFamilyExchangeService $exchange = null,
        private ?DesktopUpdateCredentials $updateCredentials = null,
    ) {
    }

    /**
     * POST device/code `{clientType: desktop|extension, clientName, scopes?, family?}`: starts a device authorization.
     * Since 2.2.0 an `Authorization: Bearer <token>` header (optional) names a token the device already holds: the new
     * token joins that device (`401 invalid_token` when that token is not valid).
     *
     * Since 2.7.0 (Q-BD-6 option B) `families: [{family, scopes?}, …]` (instead of `family` / `scopes`) asks for several
     * families in one approval: unknown families and scopes are dropped, and with a Bearer token so are the families its
     * owner may not be granted. The answer lists the families offered (`families`, always present; `scopeFamily` is the
     * first); `400 invalid_scope` when none is left.
     */
    #[Route('/api/time-track/device/code', name: 'nowo_time_track_api_device_code', methods: ['POST', 'OPTIONS'])]
    public function code(Request $request): Response
    {
        $early = $this->preflightOrLimit($request);
        if ($early instanceof Response) {
            return $early;
        }

        /** @var mixed $payload */
        $payload    = json_decode($request->getContent(), true);
        $payload    = is_array($payload) ? $payload : [];
        $clientType = ClientType::tryFrom(is_string($payload['clientType'] ?? null) ? $payload['clientType'] : 'desktop');
        if ($clientType === null || $clientType === ClientType::Web) {
            return $this->responseFactory->error('invalid_request', 'clientType must be desktop or extension.', Response::HTTP_BAD_REQUEST, $request);
        }

        $hasFamilies = isset($payload['families']);
        if ($hasFamilies && (isset($payload['family']) || isset($payload['scopes']))) {
            return $this->responseFactory->error('invalid_request', 'Send either families or family / scopes, not both.', Response::HTTP_BAD_REQUEST, $request);
        }

        try {
            // Since 2.7.0 (Q-BD-6 option B): several families in one approval; unknown families and scopes are dropped.
            $families = $hasFamilies ? $this->families->resolveMany($payload['families']) : [$this->families->resolve($payload['family'] ?? null, $payload['scopes'] ?? null)];
        } catch (InvalidArgumentException) {
            return $this->responseFactory->error('invalid_scope', 'scopes must be a non-empty list of known scopes of one scope family (or omitted for the default time scopes); family must be a registered scope family; families must be a list of {family, scopes} objects naming each family once.', Response::HTTP_BAD_REQUEST, $request);
        }

        $link   = null;
        $linked = ClientApiGuard::bearerToken($request);
        if ($linked !== null) {
            $link = $this->guard->deviceLinkOf($linked, $request->getClientIp());
            if ($link === null) {
                return $this->responseFactory->error('invalid_token', 'The token of this device is invalid, expired or revoked: sign in again.', Response::HTTP_UNAUTHORIZED, $request, [
                    'WWW-Authenticate' => 'Bearer error="invalid_token"',
                ]);
            }
            // Since 2.7.0: the person is known: families they may not be granted are dropped now (asked again at approval).
            if ($hasFamilies) {
                $families = $this->deviceService->grantableFamilies($families, $link['user'], $clientType);
            }
        }
        if ($families === []) {
            return $this->responseFactory->error('invalid_scope', 'None of the requested scope families can be offered.', Response::HTTP_BAD_REQUEST, $request);
        }

        try {
            $grant = $this->deviceService->startFamilies($clientType, is_string($payload['clientName'] ?? null) ? $payload['clientName'] : '', $families, $request->getClientIp(), $link['deviceKey'] ?? null, $link['ownerId'] ?? null);
        } catch (DeviceFlowCapacityExceededException $exception) {
            return $this->responseFactory->error('rate_limited', 'Too many pending device requests. Try again later.', Response::HTTP_TOO_MANY_REQUESTS, $request, [
                'Retry-After' => (string) $exception->retryAfter,
            ]);
        }

        $offered = [];
        foreach ($families as $family) {
            $offered[] = ['family' => $family->family, 'scopes' => $family->scopes];
        }
        $uri = $this->verificationUri();

        return $this->responseFactory->json($grant->toArray() + [
            'scopeFamily'             => $families[0]->family,
            'families'                => $offered,
            'verificationUri'         => $uri,
            'verificationUriComplete' => $uri . (str_contains($uri, '?') ? '&' : '?') . 'code=' . rawurlencode($grant->userCode),
        ], Response::HTTP_OK, $request);
    }

    /**
     * POST device/token `{deviceCode, scopeFamily?}`: `authorization_pending`, `slow_down`, `expired_token`,
     * `access_denied` (400) or `{token, expiresAt, scopes, scopeFamily}` (200, once per family). Since 2.7.0
     * `scopeFamily` names the family whose token is fetched (default: the request's first family). Since 2.12.0, with
     * `client_api.update_credential.enabled`, a desktop's `time` token comes with the top-level string `update_credential`
     * and `update_credential_expires_at` (the body may carry `update_credential`, the one the device holds: it is revoked).
     */
    #[Route('/api/time-track/device/token', name: 'nowo_time_track_api_device_token', methods: ['POST', 'OPTIONS'])]
    public function token(Request $request): Response
    {
        $early = $this->preflightOrLimit($request);
        if ($early instanceof Response) {
            return $early;
        }

        /** @var mixed $payload */
        $payload = json_decode($request->getContent(), true);
        $code    = is_array($payload) && is_string($payload['deviceCode'] ?? null) ? $payload['deviceCode'] : '';
        // Since 2.7.0: the family whose token is fetched (null = the request's own family).
        $family = is_array($payload) && is_string($payload['scopeFamily'] ?? null) ? $payload['scopeFamily'] : null;
        $result = $this->deviceService->poll($code, $request->getClientIp(), $family);

        if ($result->token !== null) {
            $body = $result->token;
            // Since 2.12.0: a desktop's time token comes with the device's update credential (rotated; shown once).
            if (($body['scopeFamily'] ?? DeviceScopeFamily::TIME) === DeviceScopeFamily::TIME) {
                $held   = is_array($payload) && is_string($payload[DesktopUpdateCredentials::FIELD] ?? null) ? $payload[DesktopUpdateCredentials::FIELD] : null;
                $update = $this->updateCredentials?->issueFor($body['token'], $held, $request->getClientIp());
                if ($update !== null) {
                    $body[DesktopUpdateCredentials::FIELD]                 = $update['token'];
                    $body[DesktopUpdateCredentials::FIELD . '_expires_at'] = $update['expiresAt'];
                }
            }

            return $this->responseFactory->json($body, Response::HTTP_OK, $request);
        }

        return $this->responseFactory->error((string) $result->error, 'Device authorization: ' . $result->error . '.', Response::HTTP_BAD_REQUEST, $request);
    }

    /**
     * Since 2.9.0: POST device/exchange `{families: ["chat", {family: "tasks", scopes?: [...]}, …]}` with the device's
     * `time` token (`Authorization: Bearer`). 200 `{families: [{family, accessToken, expiresAt, scopes} | {family, refused}]}`
     * (refused: `not_allowed`, `feature_off`, `unknown_family`, since 2.13.0 `approval_required`); 400 `invalid_request` (malformed body); 401 `invalid_token`;
     * 403 `exchange_forbidden` (client type) or `module_forbidden`; 404 `not_found` (exchange off); 409
     * `exchange_in_progress` and 429 `rate_limited` (both with `Retry-After`). Every exchange rotates the device's tokens
     * of the families it mints. The 200 carries `Cache-Control: no-store, private` and `Pragma: no-cache`.
     */
    #[Route('/api/time-track/device/exchange', name: 'nowo_time_track_api_device_exchange', methods: ['POST', 'OPTIONS'])]
    public function exchange(Request $request): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->responseFactory->empty(Response::HTTP_NO_CONTENT, $request);
        }
        if (!$this->exchange instanceof DeviceFamilyExchangeService) {
            return $this->responseFactory->error('not_found', 'The device token exchange is not enabled: use the device flow.', Response::HTTP_NOT_FOUND, $request);
        }
        // Since 2.18.0 (Beacon #797): an identity route, so an identity-only desktop token may mint its other families.
        $principal = $this->guard->authenticateIdentity($request);
        if (!$principal instanceof ClientApiPrincipal) {
            return $principal;
        }

        /** @var mixed $payload */
        $payload   = json_decode($request->getContent(), true);
        $requested = is_array($payload) ? ($payload['families'] ?? null) : null;
        // Audit ZHK-L2: only a malformed body is 400 (the bundle's own message); any other failure of the exchange — a host
        // minter's InvalidArgumentException included — goes to the house error handling (500, or 409 `CONFLICT_001` for a
        // transient storage failure), never echoed to the client.
        try {
            $this->exchange->parse($requested);
        } catch (InvalidArgumentException $exception) {
            return $this->responseFactory->error('invalid_request', $exception->getMessage(), Response::HTTP_BAD_REQUEST, $request);
        }
        try {
            $families = $this->exchange->exchange($principal->token, $principal->user, $requested, $request->getClientIp());
        } catch (DeviceExchangeRefusedException $exception) {
            return match ($exception->error) {
                DeviceExchangeRefusedException::FORBIDDEN    => $this->responseFactory->error($exception->error, 'This client may not exchange its token: use the device flow.', Response::HTTP_FORBIDDEN, $request),
                DeviceExchangeRefusedException::IN_PROGRESS  => $this->responseFactory->error($exception->error, 'An exchange of this token just ran: keep the tokens it returned.', Response::HTTP_CONFLICT, $request, ['Retry-After' => (string) $exception->retryAfter]),
                DeviceExchangeRefusedException::RATE_LIMITED => $this->responseFactory->error($exception->error, 'Too many exchanges for this token. Try again later.', Response::HTTP_TOO_MANY_REQUESTS, $request, ['Retry-After' => (string) $exception->retryAfter]),
                default                                      => $this->responseFactory->error(DeviceExchangeRefusedException::INVALID_TOKEN, 'The token is invalid, expired or revoked: sign in again.', Response::HTTP_UNAUTHORIZED, $request, ['WWW-Authenticate' => 'Bearer error="invalid_token"']),
            };
        }

        // Fresh credentials: never stored by a cache on the way (RFC 6749 §5.1).
        $response = $this->responseFactory->json(['families' => $families], Response::HTTP_OK, $request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    private function preflightOrLimit(Request $request): ?Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->responseFactory->empty(Response::HTTP_NO_CONTENT, $request);
        }

        return $this->guard->limitIp($request, true);
    }

    private function verificationUri(): string
    {
        if ($this->verificationUri !== null && $this->verificationUri !== '') {
            return $this->verificationUri;
        }

        return $this->urlGenerator->generate((string) $this->verificationRoute, [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
