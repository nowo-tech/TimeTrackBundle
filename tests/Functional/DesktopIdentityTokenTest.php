<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientEffectiveScopesInterface;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Fixtures\IdentityScope\Host\RoleDirectory;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RouterInterface;

use function array_diff_key;
use function array_key_exists;
use function array_map;
use function in_array;
use function is_array;
use function json_decode;
use function preg_replace_callback;
use function sprintf;
use function str_replace;
use function str_starts_with;

/**
 * Since 2.18.0 (Beacon #797, desktop identity token contract): with `client_api.identity_scope.enabled`, a desktop whose
 * person may not track time (a viewer) gets a `time` token with `identity:read` alone. It opens the identity routes
 * (`GET me`, `GET me/capabilities`, `POST device/exchange`, `POST device/code` with a Bearer, `POST logout`) and every
 * time-data route answers `403 insufficient_scope` — the scope is checked before the module. The scopes of each request
 * are *approved ∩ allowed now* ({@see ClientEffectiveScopesInterface}), so a member who loses time tracking drops to
 * identity on the next request and a viewer who gains it keeps identity until they approve again. Members get exactly
 * what they got before; a password login and the browser extension never get the scope.
 */
final class DesktopIdentityTokenTest extends FunctionalTestCase
{
    /** The time scopes Beacon Desktop asks for. */
    private const DESKTOP_TIME_SCOPES = ['timer:read', 'timer:write', 'tasks:read', 'entries:read'];

    /** The identity routes and the routes without a token (paths after `/api/time-track/`, `v1/` stripped). */
    private const NOT_DATA_ROUTES = ['login', 'logout', 'me', 'me/capabilities', 'device/code', 'device/token', 'device/exchange', 'updates/desktop/credential/revoke'];

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new FunctionalKernel(self::timeTrackConfig(), serviceFixture: 'IdentityScope/Host');
    }

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'identity_scope' => ['enabled' => true],
                'rate_limit'     => ['per_token' => 0],
                'device_flow'    => [
                    'enabled'        => true,
                    'exchange'       => ['enabled' => true],
                    'scope_families' => ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations']]],
                ],
                'credential_issuer' => ExchangeCredentialMinter::class,
                'capabilities'      => ['provider' => StubClientCapabilitiesProvider::class],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory()->reset();
        $this->capabilities()->reset();
        $this->minter()->reset();
    }

    public function testTheHostServiceIsBehindTheEffectiveScopesPort(): void
    {
        self::assertInstanceOf(RoleDirectory::class, self::getContainer()->get(ClientEffectiveScopesInterface::class));
    }

    public function testAViewerGetsAnIdentityTokenThatOpensTheIdentityRoutesOnly(): void
    {
        $this->becomeViewer();
        $time = $this->desktopSignIn();
        self::assertSame(['identity:read'], $time['scopes']);
        self::assertSame(['chat:read'], $this->chat['scopes'] ?? null, 'the other families are unchanged');
        $token = $time['token'];

        $me = $this->api('GET', '/api/time-track/v1/me', null, $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['identity:read'], $me['scopes'] ?? null);
        self::assertSame((string) $this->user->getId(), $me['userId'] ?? null);
        self::assertIsArray($me['features'] ?? null);
        foreach (['start_backdate', 'stop_backdate', 'idle_reassign', 'idle_check', 'workday', 'timesheets', 'balance', 'calendar_suggestions', 'manual_entries', 'meetings', 'monitoring', 'task_effort', 'activityTypes', 'requireAllocation', 'requireActivityType'] as $feature) {
            self::assertFalse($me['features'][$feature] ?? null, $feature);
        }
        self::assertTrue($me['features']['task_details'] ?? null);
        self::assertSame([], $me['features']['subjects'] ?? null);
        self::assertTrue(array_key_exists('timesheet', $me) && $me['timesheet'] === null, 'timesheet: null');
        self::assertTrue(array_key_exists('meetings', $me) && $me['meetings'] === null, 'meetings: null');
        self::assertArrayNotHasKey('monitoring', $me);
        self::assertSame(['calendars' => null, 'workingTime' => null], $me['links'] ?? null);
        // Audit ZWB-2: only what the consent names (who you are: name, e-mail, language) and the client metadata.
        self::assertTrue(array_key_exists('workingHours', $me) && $me['workingHours'] === null, 'workingHours: null');
        self::assertTrue(array_key_exists('daysOff', $me) && $me['daysOff'] === null, 'daysOff: null');
        self::assertSame('person@example.com', $me['identifier'] ?? null);
        self::assertArrayHasKey('locale', $me);
        foreach (['privacy', 'contexts', 'context', 'season'] as $key) {
            self::assertArrayNotHasKey($key, $me, $key);
        }
        self::assertIsArray($me['limits'] ?? null);
        self::assertArrayNotHasKey('idle_check', $me['limits']);
        self::assertArrayHasKey('backdate', $me['limits']);

        $capabilities = $this->api('GET', '/api/time-track/v1/me/capabilities', null, $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['identity:read'], $capabilities['scopes'] ?? null);
        self::assertSame(['time' => false, 'chat' => true, 'tasks' => false], $capabilities['modules'] ?? null);
        self::assertSame(['chat' => ['chat:read']], $capabilities['grantableScopes'] ?? null);

        $exchanged = $this->api('POST', '/api/time-track/v1/device/exchange', ['families' => ['chat']], $token);
        self::assertResponseIsSuccessful();
        self::assertSame([['family' => 'chat', 'scopes' => ['chat:read']]], array_map(static fn (mixed $family): array => is_array($family) ? array_diff_key($family, ['accessToken' => true, 'expiresAt' => true]) : [], (array) ($exchanged['families'] ?? [])));

        $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Laptop', 'families' => [['family' => 'chat', 'scopes' => ['chat:read']]]], $token);
        self::assertResponseIsSuccessful();

        $this->api('POST', '/api/time-track/v1/logout', null, $token);
        self::assertResponseStatusCodeSame(204);
        $this->api('GET', '/api/time-track/v1/me', null, $token);
        self::assertResponseStatusCodeSame(401);
    }

    public function testEveryTimeDataRouteRefusesTheIdentityTokenWithInsufficientScope(): void
    {
        $this->becomeViewer();
        $token   = $this->desktopSignIn()['token'];
        $checked = 0;
        $refused = [];
        foreach ($this->dataRoutes() as [$method, $path]) {
            $this->client->request($method, $path, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'], '{}');
            $body = json_decode((string) $this->client->getResponse()->getContent(), true);
            if ($this->client->getResponse()->getStatusCode() === 404) {
                // A feature the host left off (or a placeholder the route's requirements refuse) answers 404 before any
                // token check, to everybody: nothing the token opens.
                $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
                self::assertResponseStatusCodeSame(404, $method . ' ' . $path . ' without a token');

                continue;
            }
            self::assertResponseStatusCodeSame(403, $method . ' ' . $path);
            self::assertSame('insufficient_scope', is_array($body) ? ($body['error'] ?? null) : null, $method . ' ' . $path);
            self::assertMatchesRegularExpression('/^Bearer error="insufficient_scope", scope="[a-z]+:[a-z]+"$/', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'), $method . ' ' . $path);
            ++$checked;
            $refused[] = $method . ' ' . str_replace(['/api/time-track/v1/', '/api/time-track/'], '', $path);
        }
        self::assertGreaterThan(20, $checked, 'the walk found the data routes');
        foreach (['GET timer', 'POST timer/start', 'POST timer/stop', 'GET tasks', 'GET entries', 'GET activity-types'] as $core) {
            self::assertContains($core, $refused, 'the core time routes are walked: ' . $core);
        }
        $this->api('GET', '/api/time-track/v1/timer', null, $token);
        self::assertSame('Bearer error="insufficient_scope", scope="timer:read"', $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testAMemberGetsExactlyWhatTheyGotBefore(): void
    {
        $time = $this->desktopSignIn();
        self::assertSame(self::DESKTOP_TIME_SCOPES, $time['scopes'], 'identity:read is implied, not listed');
        $me = $this->api('GET', '/api/time-track/v1/me', null, $time['token']);
        self::assertSame(self::DESKTOP_TIME_SCOPES, $me['scopes'] ?? null);
        self::assertArrayHasKey('idle_check', (array) ($me['limits'] ?? []), 'audit ZWB-2: a member keeps the idle limits');
        self::assertTrue($me['features']['start_backdate'] ?? null);
        $this->api('GET', '/api/time-track/v1/timer', null, $time['token']);
        self::assertResponseIsSuccessful();

        $capabilities = $this->api('GET', '/api/time-track/v1/me/capabilities', null, $time['token']);
        self::assertSame(self::DESKTOP_TIME_SCOPES, $capabilities['scopes'] ?? null);
        self::assertContains('identity:read', $capabilities['grantableScopes']['time'] ?? [], 'a value of the family');
        self::assertSame([(string) $this->user->getId(), 'desktop', self::DESKTOP_TIME_SCOPES], $this->directory()->effectiveAsked[0] ?? null, 'asked on every request');
    }

    /** C-6 / §6.1: a member who loses time tracking drops to identity on the next request; the scope comes before the module. */
    public function testAMemberWhoBecomesAViewerDropsToIdentityWithoutANewSignIn(): void
    {
        $token = $this->desktopSignIn()['token'];
        $this->becomeViewer();

        $body = $this->api('GET', '/api/time-track/v1/timer', null, $token);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('insufficient_scope', $body['error'] ?? null, 'never module_forbidden');
        self::assertSame(['identity:read'], $this->api('GET', '/api/time-track/v1/me', null, $token)['scopes'] ?? null);
        self::assertResponseIsSuccessful();

        // Back to member: the approved list is whole again (no new approval).
        $this->directory()->viewers    = [];
        $this->capabilities()->allowed = ['time', 'chat'];
        self::assertSame(self::DESKTOP_TIME_SCOPES, $this->api('GET', '/api/time-track/v1/me', null, $token)['scopes'] ?? null);
    }

    /** §6.2: a viewer who becomes a member keeps identity only until they approve again. */
    public function testAViewerWhoBecomesAMemberKeepsIdentityOnly(): void
    {
        $this->becomeViewer();
        $token                         = $this->desktopSignIn()['token'];
        $this->directory()->viewers    = [];
        $this->capabilities()->allowed = ['time', 'chat'];

        self::assertSame('insufficient_scope', $this->api('GET', '/api/time-track/v1/timer', null, $token)['error'] ?? null);
        $capabilities = $this->api('GET', '/api/time-track/v1/me/capabilities', null, $token);
        self::assertSame(['identity:read'], $capabilities['scopes'] ?? null);
        self::assertTrue($capabilities['modules']['time'] ?? null, 'the signal to offer Approve again');

        self::assertSame(self::DESKTOP_TIME_SCOPES, $this->desktopSignIn()['scopes'], 'a new approval gives the member list');
    }

    /** The module check still applies to a token that keeps time-data scopes (members unchanged). */
    public function testAMemberTokenWithoutTheModuleStillAnswersModuleForbidden(): void
    {
        $token                         = $this->desktopSignIn()['token'];
        $this->capabilities()->allowed = ['chat'];
        foreach (['/api/time-track/v1/timer', '/api/time-track/v1/me'] as $path) {
            self::assertSame('module_forbidden', $this->api('GET', $path, null, $token)['error'] ?? null, $path);
        }
    }

    /** Audit ZWB-1: the second scope of `suggestions/accept` is read from the effective list, not the stored one. */
    public function testANarrowedTokenCannotAcceptSuggestionsWithoutEntriesWrite(): void
    {
        $token = $this->storedDesktopToken([ClientScope::SuggestionsWrite, ClientScope::EntriesWrite]);

        // Both scopes effective: past the scope checks (the calendar is off in this kernel).
        $this->api('POST', '/api/time-track/v1/suggestions/accept', ['ids' => ['x']], $token);
        self::assertResponseStatusCodeSame(404);

        $this->directory()->dropped = ['entries:write'];
        $body                       = $this->api('POST', '/api/time-track/v1/suggestions/accept', ['ids' => ['x']], $token);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('insufficient_scope', $body['error'] ?? null);
        self::assertSame('Bearer error="insufficient_scope", scope="entries:write"', $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    /** Audit ZWB-4: "any valid token" (a host route calling authenticate() without a scope) never takes an identity token. */
    public function testAHostRouteWithoutAScopeRefusesAnIdentityToken(): void
    {
        $member = $this->guard()->authenticate($this->bearer($this->desktopSignIn()['token']));
        self::assertNotInstanceOf(Response::class, $member, 'a member token passes');

        $this->becomeViewer();
        $token   = $this->desktopSignIn()['token'];
        $refused = $this->guard()->authenticate($this->bearer($token));
        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame('insufficient_scope', json_decode((string) $refused->getContent(), true)['error'] ?? null);
        self::assertSame('insufficient_scope', $this->guard()->check($token, '127.0.0.1', 'time')->error);
        self::assertNotInstanceOf(Response::class, $this->guard()->authenticateIdentity($this->bearer($token)), 'the identity routes still take it');
    }

    public function testAFailingEffectiveCheckFailsClosedToIdentity(): void
    {
        $token                            = $this->desktopSignIn()['token'];
        $this->directory()->failEffective = true;
        self::assertSame('insufficient_scope', $this->api('GET', '/api/time-track/v1/timer', null, $token)['error'] ?? null);
        self::assertSame(['identity:read'], $this->api('GET', '/api/time-track/v1/me', null, $token)['scopes'] ?? null);
    }

    public function testNoIdentityTokenWhenTheHostHidesTheScope(): void
    {
        $this->becomeViewer();
        $this->directory()->identityVisible = false;
        $grant                              = $this->deviceCode(['clientType' => 'desktop', 'clientName' => 'Laptop', 'family' => 'time', 'scopes' => self::DESKTOP_TIME_SCOPES]);
        self::assertSelectorNotExists('[data-testid="time-track-device-confirm"]', $this->openApproval($grant)->filter('body')->text());
        self::assertSame('access_denied', $this->deviceToken($grant, 'time')['error'] ?? null);
    }

    /** A desktop asking for the time family alone: the page names the identity scope, the token holds it alone. */
    public function testASingleFamilyDesktopRequestOfAViewerShowsAndGrantsTheIdentityScope(): void
    {
        $this->becomeViewer();
        $grant = $this->deviceCode(['clientType' => 'desktop', 'clientName' => 'Laptop', 'family' => 'time', 'scopes' => self::DESKTOP_TIME_SCOPES]);
        $page  = $this->openApproval($grant);
        self::assertStringContainsString('Know who you are (name, e-mail, language, organisations)', $page->filter('body')->text());
        self::assertStringNotContainsString('timer:write', $page->filter('[data-testid="time-track-device-confirm"]')->text());
        $this->approve($page);
        self::assertSame(['identity:read'], $this->deviceToken($grant, 'time')['scopes'] ?? null);
    }

    public function testTheBrowserExtensionNeverGetsTheScope(): void
    {
        $this->becomeViewer();
        $grant = $this->deviceCode(['clientType' => 'extension', 'clientName' => 'Browser', 'family' => 'time', 'scopes' => self::DESKTOP_TIME_SCOPES]);
        $this->openApproval($grant);
        self::assertSame('access_denied', $this->deviceToken($grant, 'time')['error'] ?? null);

        // Even asked by name, and for a member.
        $this->directory()->viewers    = [];
        $this->capabilities()->allowed = ['time', 'chat'];
        $grant                         = $this->deviceCode(['clientType' => 'extension', 'clientName' => 'Browser', 'family' => 'time', 'scopes' => ['identity:read', 'timer:read']]);
        $this->approve($this->openApproval($grant));
        self::assertSame(['timer:read'], $this->deviceToken($grant, 'time')['scopes'] ?? null);
    }

    public function testALoginNeverIssuesAnIdentityToken(): void
    {
        $this->becomeViewer();
        self::assertSame('module_forbidden', $this->api('POST', '/api/time-track/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop'])['error'] ?? null);
        self::assertResponseStatusCodeSame(403);

        $this->directory()->viewers    = [];
        $this->capabilities()->allowed = ['time', 'chat'];
        $body                          = $this->api('POST', '/api/time-track/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop']);
        self::assertResponseIsSuccessful();
        self::assertNotContains('identity:read', (array) ($body['scopes'] ?? []));
    }

    public function testATokenWithOnlyTheIdentityScopeNeverOpensADataRouteOfAnExtension(): void
    {
        // Stored by hand (no path issues it): an extension token is never identity-only, so it opens nothing.
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token = (string) $auth->issueToken($user, ClientType::Extension, null, [ClientScope::IdentityRead])['token'];

        self::assertSame('insufficient_scope', $this->api('GET', '/api/time-track/v1/timer', null, $token)['error'] ?? null);
        self::assertSame([], $this->api('GET', '/api/time-track/v1/me', null, $token)['scopes'] ?? null);
        $this->becomeViewer();
        self::assertSame('module_forbidden', $this->api('GET', '/api/time-track/v1/me', null, $token)['error'] ?? null, 'no identity route without the module');
    }

    /** @var array<mixed>|null The chat token of the last {@see self::desktopSignIn()}. */
    private ?array $chat = null;

    /**
     * Beacon Desktop's sign-in: one device request for `time` and `chat`, approved on the page, both tokens fetched.
     *
     * @return array{token: string, scopes: list<string>}
     */
    private function desktopSignIn(): array
    {
        $grant = $this->deviceCode(['clientType' => 'desktop', 'clientName' => 'Laptop', 'families' => [['family' => 'time', 'scopes' => self::DESKTOP_TIME_SCOPES], ['family' => 'chat', 'scopes' => ['chat:read']]]]);
        $this->approve($this->openApproval($grant));
        $time = $this->deviceToken($grant, 'time');
        self::assertIsString($time['token'] ?? null, (string) ($time['error'] ?? ''));
        self::assertIsList($time['scopes'] ?? null);
        $this->chat = $this->deviceToken($grant, 'chat');
        /** @var list<string> $scopes */
        $scopes = $time['scopes'];

        return ['token' => $time['token'], 'scopes' => $scopes];
    }

    /**
     * The time-data routes the router publishes (unversioned and v1), with a placeholder for each path parameter.
     *
     * @return list<array{string, string}>
     */
    private function dataRoutes(): array
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $routes = [];
        foreach ($router->getRouteCollection() as $route) {
            $path = $route->getPath();
            if (!str_starts_with($path, '/api/time-track/')) {
                continue;
            }
            $key = str_replace(['/api/time-track/v1/', '/api/time-track/'], '', $path);
            if (in_array($key, self::NOT_DATA_ROUTES, true)) {
                continue;
            }
            foreach ($route->getMethods() as $method) {
                if ($method !== 'OPTIONS') {
                    $routes[] = [$method, (string) preg_replace_callback('/\{([a-zA-Z]+)\}/', static fn (array $match): string => match ($match[1]) {
                        'periodKey' => '2026-W01',
                        'action'    => 'clock-in',
                        default     => 'x',
                    }, $path)];
                }
            }
        }

        return $routes;
    }

    /**
     * A desktop `time` token stored by hand with these scopes.
     *
     * @param list<ClientScope> $scopes
     */
    private function storedDesktopToken(array $scopes): string
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);

        return (string) $auth->issueToken($user, ClientType::Desktop, null, $scopes)['token'];
    }

    private function bearer(string $token): Request
    {
        return Request::create('/api/time-track/v1/host-route', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'REMOTE_ADDR' => '127.0.0.1']);
    }

    private function guard(): ClientApiGuard
    {
        $guard = self::getContainer()->get(ClientApiGuard::class);
        self::assertInstanceOf(ClientApiGuard::class, $guard);

        return $guard;
    }

    private function becomeViewer(): void
    {
        $this->directory()->viewers    = [(string) $this->user->getId()];
        $this->capabilities()->allowed = ['chat'];
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<mixed>
     */
    private function deviceCode(array $request): array
    {
        $grant = $this->api('POST', '/api/time-track/v1/device/code', $request);
        self::assertResponseIsSuccessful();
        self::assertIsArray($grant);

        return $grant;
    }

    /**
     * @param array<mixed> $grant
     *
     * @return array<mixed>
     */
    private function deviceToken(array $grant, string $family): array
    {
        return $this->api('POST', '/api/time-track/v1/device/token', ['deviceCode' => $grant['deviceCode'] ?? null, 'scopeFamily' => $family]) ?? [];
    }

    /**
     * @param array<mixed> $grant
     */
    private function openApproval(array $grant): Crawler
    {
        self::assertIsString($grant['userCode'] ?? null);
        $this->client->loginUser($this->user, 'main');
        $crawler = $this->client->request('GET', '/tools/time-track/device?code=' . $grant['userCode']);

        return $this->client->submit($crawler->filter('form')->form());
    }

    private function approve(Crawler $page): void
    {
        // One family: the approve button; several: the families form (every family ticked).
        $button = $page->filter('[data-testid="time-track-device-approve"], input[name="families[]"]');
        self::assertGreaterThan(0, $button->count(), sprintf('no approve form: %s', $page->filter('body')->text()));
        $this->client->submit($button->closest('form')?->form() ?? self::fail('no approve form'));
        self::assertSelectorTextContains('body', 'The device is connected');
    }

    private function directory(): RoleDirectory
    {
        $directory = self::getContainer()->get(RoleDirectory::class);
        self::assertInstanceOf(RoleDirectory::class, $directory);

        return $directory;
    }

    private function capabilities(): StubClientCapabilitiesProvider
    {
        $provider = self::getContainer()->get(StubClientCapabilitiesProvider::class);
        self::assertInstanceOf(StubClientCapabilitiesProvider::class, $provider);

        return $provider;
    }

    private function minter(): ExchangeCredentialMinter
    {
        $minter = self::getContainer()->get(ExchangeCredentialMinter::class);
        self::assertInstanceOf(ExchangeCredentialMinter::class, $minter);

        return $minter;
    }
}
