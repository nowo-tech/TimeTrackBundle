<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Tests\Fixtures\IdentityScope\Host\RoleDirectory;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Since 2.18.0 (Beacon #797, AC-5): `client_api.identity_scope.enabled` is false by default, and then nothing changes
 * from 2.17 — even with a host that implements both ports: `identity:read` is not a scope of the `time` family, a viewer
 * gets no time token, members keep their lists and the per-request effective scopes port is never asked.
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
        self::assertSame(['timer:read', 'timer:write', 'tasks:read', 'entries:read'], $this->api('GET', '/api/time-track/v1/me', null, $token)['scopes'] ?? null);

        // A member who loses the module keeps 2.17's answer, and the port is never asked.
        $this->directory()->viewers    = [(string) $this->user->getId()];
        $this->capabilities()->allowed = ['chat'];
        self::assertSame('module_forbidden', $this->api('GET', '/api/time-track/v1/timer', null, $token)['error'] ?? null);
        self::assertSame('module_forbidden', $this->api('GET', '/api/time-track/v1/me', null, $token)['error'] ?? null);
        self::assertSame([], $this->directory()->effectiveAsked);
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
