<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Tests\Stub\RecordingFamilyCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientContextPolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientNotificationCapabilitiesProvider;

use function array_keys;

/**
 * Since 2.5.1 (Beacon spec 267 C-1): with `client_api.capabilities.notifications_provider`, `GET me/capabilities` adds
 * `notifications: {chatPreviewMax?, tasksPreviewMax?}` for the request's context, resolved on every request; a key is
 * absent while its module is not usable; every other field is unchanged.
 */
final class ClientNotificationCapabilitiesClientApiTest extends FunctionalTestCase
{
    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'device_flow' => [
                    'enabled'        => true,
                    'scope_families' => [
                        'chat'  => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations']],
                        'tasks' => ['label' => 'Tasks', 'scopes' => ['tasks:board' => 'Read your boards']],
                    ],
                ],
                'context'           => ['policy' => StubClientContextPolicy::class, 'header' => 'X-Beacon-Context'],
                'credential_issuer' => RecordingFamilyCredentialMinter::class,
                'capabilities'      => ['provider' => StubClientCapabilitiesProvider::class, 'notifications_provider' => StubClientNotificationCapabilitiesProvider::class],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->capabilities()->reset();
        $this->notifications()->reset();
        $policy = self::getContainer()->get(StubClientContextPolicy::class);
        self::assertInstanceOf(StubClientContextPolicy::class, $policy);
        $policy->reset();
    }

    public function testTheNotificationFieldsFollowTheUsableModulesAndTheContext(): void
    {
        $token = $this->login();

        // Default context, chat usable, tasks not: only chatPreviewMax; the 2.4 fields unchanged.
        $body = $this->api('GET', '/api/time-track/v1/me/capabilities', null, $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['userId', 'scopeFamily', 'scopes', 'context', 'modules', 'grantableScopes', 'notifications'], array_keys($body ?? []));
        self::assertSame(['time' => true, 'chat' => true, 'tasks' => false], $body['modules'] ?? null);
        self::assertSame(['chatPreviewMax' => 'sender'], $body['notifications'] ?? null);
        self::assertSame([['person@example.com', 'personal', ['chat']]], $this->notifications()->asked);

        // Another context, both modules usable: asked again (nothing cached), the context's own answer.
        $this->capabilities()->allowed    = ['time', 'chat', 'tasks'];
        $this->notifications()->byContext = ['org:acme' => ['chat' => 'none', 'tasks' => 'sender']];
        $body                             = $this->api('GET', '/api/time-track/me/capabilities', null, $token, ['HTTP_X_BEACON_CONTEXT' => 'org:acme']);
        self::assertResponseIsSuccessful();
        self::assertSame(['chatPreviewMax' => 'none', 'tasksPreviewMax' => 'sender'], $body['notifications'] ?? null);
        self::assertSame(['person@example.com', 'org:acme', ['chat', 'tasks']], $this->notifications()->asked[1]);
        $body = $this->api('GET', '/api/time-track/me/capabilities', null, $token);
        self::assertSame(['chatPreviewMax' => 'sender', 'tasksPreviewMax' => 'text'], $body['notifications'] ?? null, 'null = no maximum = text');

        // Neither usable: an empty object, the provider not asked.
        $this->capabilities()->allowed = ['time'];
        $this->client->request('GET', '/api/time-track/v1/me/capabilities', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseIsSuccessful();
        self::assertStringEndsWith(',"notifications":{}}', (string) $this->client->getResponse()->getContent());
        self::assertCount(3, $this->notifications()->asked);

        // A provider failure: none for every usable module (fail closed).
        $this->capabilities()->allowed = ['time', 'chat', 'tasks'];
        $this->notifications()->fail   = true;
        $body                          = $this->api('GET', '/api/time-track/v1/me/capabilities', null, $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['chatPreviewMax' => 'none', 'tasksPreviewMax' => 'none'], $body['notifications'] ?? null);
    }

    private function capabilities(): StubClientCapabilitiesProvider
    {
        $provider = self::getContainer()->get(StubClientCapabilitiesProvider::class);
        self::assertInstanceOf(StubClientCapabilitiesProvider::class, $provider);

        return $provider;
    }

    private function notifications(): StubClientNotificationCapabilitiesProvider
    {
        $provider = self::getContainer()->get(StubClientNotificationCapabilitiesProvider::class);
        self::assertInstanceOf(StubClientNotificationCapabilitiesProvider::class, $provider);

        return $provider;
    }
}
