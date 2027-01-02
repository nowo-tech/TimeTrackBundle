<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientApiPrincipal;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Fixtures\IdentityScope\Host\RoleDirectory;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientContextPolicy;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

use function array_column;
use function array_key_exists;

/**
 * Since 2.18.0 (Beacon #797, AC-5): `client_api.identity_scope.enabled` is false by default, and then members see no
 * change from 2.17 — even with a host that implements both ports: `identity:read` is not a scope of the `time` family, a
 * viewer gets no time token, members keep their lists and the per-request effective scopes port is never asked. Two
 * answers change also with the option off (audit ZWB-v-3, CHANGELOG "Changed"): a password login that would grant no
 * scope gets no token, and a desktop token whose list holds no time-data scope gets the identity-only `GET me`.
 */
final class DesktopIdentityTokenOffTest extends FunctionalTestCase
{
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
                'device_flow'       => ['enabled' => true],
                'credential_issuer' => ExchangeCredentialMinter::class,
                'capabilities'      => ['provider' => StubClientCapabilitiesProvider::class],
                // Since 2.18.1: the identity-only body keeps no contexts while the option is off (the 2.18.0 body).
                'context' => ['policy' => StubClientContextPolicy::class],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory()->reset();
        $this->capabilities()->reset();
    }

    public function testAViewerGetsNoTimeToken(): void
    {
        $this->directory()->viewers    = [(string) $this->user->getId()];
        $this->capabilities()->allowed = ['chat'];
        $grant                         = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Laptop', 'family' => 'time', 'scopes' => ['timer:read']]);
        self::assertResponseIsSuccessful();
        self::assertIsArray($grant);
        self::assertIsString($grant['userCode'] ?? null);
        $this->client->loginUser($this->user, 'main');
        $crawler = $this->client->request('GET', '/tools/time-track/device?code=' . $grant['userCode']);
        $this->client->submit($crawler->filter('form')->form());
        self::assertSelectorNotExists('[data-testid="time-track-device-confirm"]');
        self::assertSame('access_denied', $this->api('POST', '/api/time-track/v1/device/token', ['deviceCode' => $grant['deviceCode'] ?? null])['error'] ?? null);
    }

    public function testTheScopeCannotBeAskedForAndMembersAreUnchanged(): void
    {
        $body = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Laptop', 'family' => 'time', 'scopes' => ['identity:read']]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_scope', $body['error'] ?? null);

        $token        = $this->login();
        $capabilities = $this->api('GET', '/api/time-track/v1/me/capabilities', null, $token);
        self::assertSame(['timer:read', 'timer:write', 'tasks:read', 'entries:read'], $capabilities['scopes'] ?? null);
        self::assertNotContains('identity:read', $capabilities['grantableScopes']['time'] ?? ['identity:read']);
        $me = $this->api('GET', '/api/time-track/v1/me', null, $token);
        self::assertSame(['timer:read', 'timer:write', 'tasks:read', 'entries:read'], $me['scopes'] ?? null);
        self::assertSame(['personal', 'org:acme'], array_column((array) ($me['contexts'] ?? []), 'key'), 'a member keeps the contexts');

        // A member who loses the module keeps 2.17's answer, and the port is never asked.
        $this->directory()->viewers    = [(string) $this->user->getId()];
        $this->capabilities()->allowed = ['chat'];
        self::assertSame('module_forbidden', $this->api('GET', '/api/time-track/v1/timer', null, $token)['error'] ?? null);
        self::assertSame('module_forbidden', $this->api('GET', '/api/time-track/v1/me', null, $token)['error'] ?? null);
        self::assertSame([], $this->directory()->effectiveAsked);
    }

    /**
     * Audit ZWB-3 / ZWB-4: an identity token issued while the option was on stays fail-closed once it is turned off —
     * `me` keeps the identity-only answer, the data routes and "any valid token" refuse it.
     */
    public function testAnIdentityTokenIssuedBeforeTheOptionWasTurnedOffStaysIdentityOnly(): void
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token = (string) $auth->issueToken($user, ClientType::Desktop, null, [ClientScope::IdentityRead])['token'];

        $me = $this->api('GET', '/api/time-track/v1/me', null, $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['identity:read'], $me['scopes'] ?? null);
        self::assertIsArray($me['features'] ?? null);
        foreach (['start_backdate', 'workday', 'timesheets', 'balance', 'calendar_suggestions', 'manual_entries', 'meetings', 'task_effort'] as $feature) {
            self::assertFalse($me['features'][$feature] ?? null, $feature);
        }
        foreach (['workingHours', 'daysOff', 'timesheet', 'meetings'] as $key) {
            self::assertTrue(array_key_exists($key, $me) && $me[$key] === null, $key . ': null');
        }
        self::assertSame(['calendars' => null, 'workingTime' => null], $me['links'] ?? null);
        self::assertArrayNotHasKey('idle_check', (array) ($me['limits'] ?? []));
        self::assertArrayNotHasKey('contexts', $me, 'off: the 2.18.0 identity-only body');
        self::assertArrayNotHasKey('context', $me);

        self::assertSame('insufficient_scope', $this->api('GET', '/api/time-track/v1/timer', null, $token)['error'] ?? null);
        $guard = self::getContainer()->get(ClientApiGuard::class);
        self::assertInstanceOf(ClientApiGuard::class, $guard);
        self::assertSame('insufficient_scope', $guard->check($token, '127.0.0.1', 'time')->error);
        $refused = $guard->authenticate(Request::create('/host-route', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]));
        self::assertNotInstanceOf(ClientApiPrincipal::class, $refused);
        self::assertSame(403, $refused->getStatusCode());
    }

    /**
     * Audit ZWB-v-2 / ZWB-v-3: a desktop token stored with no scope (a 2.16–2.17 password login) keeps passing "any
     * valid token" with the option off, as in 2.17, but its `GET me` is the identity-only body (changed also off).
     */
    public function testAnEmptyStoredTokenKeepsTheAnyTokenCheckButGetsTheIdentityOnlyMe(): void
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token = (string) $auth->issueToken($user, ClientType::Desktop, null, [])['token'];

        $guard = self::getContainer()->get(ClientApiGuard::class);
        self::assertInstanceOf(ClientApiGuard::class, $guard);
        self::assertNull($guard->check($token, '127.0.0.1', 'time')->error);

        $me = $this->api('GET', '/api/time-track/v1/me', null, $token);
        self::assertResponseIsSuccessful();
        self::assertSame([], $me['scopes'] ?? null);
        self::assertTrue(array_key_exists('workingHours', $me) && $me['workingHours'] === null);
        self::assertArrayNotHasKey('idle_check', (array) ($me['limits'] ?? []));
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
}
