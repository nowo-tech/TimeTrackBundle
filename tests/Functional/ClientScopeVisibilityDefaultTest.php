<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\AllowAllClientScopeVisibility;
use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;

use function array_map;
use function is_array;

/**
 * Since 2.16.0: without a host alias the scope visibility port is the allow-all default, and the approval, the device
 * token exchange and `POST login` give every scope, as in 2.15. Runs on SQLite and, with
 * `TIME_TRACK_TEST_DATABASE_URL`, on MySQL, MariaDB and PostgreSQL.
 */
final class ClientScopeVisibilityDefaultTest extends FunctionalTestCase
{
    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'device_flow' => [
                    'enabled'        => true,
                    'exchange'       => ['enabled' => true],
                    'scope_families' => ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations', 'chat:support' => 'Answer support tickets']]],
                ],
                'credential_issuer' => ExchangeCredentialMinter::class,
            ],
        ];
    }

    public function testEveryScopeIsGivenAsIn215(): void
    {
        self::assertInstanceOf(AllowAllClientScopeVisibility::class, self::getContainer()->get(ClientScopeVisibilityInterface::class));

        $login = $this->api('POST', '/api/time-track/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop']);
        self::assertResponseIsSuccessful();
        self::assertContains('timer:write', $login['scopes'] ?? []);
        self::assertIsString($login['token'] ?? null);

        $body = $this->api('POST', '/api/time-track/v1/device/exchange', ['families' => ['chat']], $login['token']);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        $answers = is_array($body['families'] ?? null) ? $body['families'] : [];
        self::assertSame([['chat', ['chat:read', 'chat:support']]], array_map(static fn (mixed $answer): array => is_array($answer) ? [$answer['family'] ?? null, $answer['scopes'] ?? null] : [], $answers));

        $grant = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Laptop', 'family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]);
        self::assertIsArray($grant);
        self::assertIsString($grant['userCode'] ?? null);
        $this->client->loginUser($this->user, 'main');
        $page = $this->client->submit($this->client->request('GET', '/tools/time-track/device?code=' . $grant['userCode'])->filter('form')->form());
        self::assertStringContainsString('Answer support tickets', $page->filter('body')->text());
        $this->client->submit($page->filter('[data-testid="time-track-device-approve"]')->closest('form')?->form() ?? self::fail('no approve form'));
        $token = $this->api('POST', '/api/time-track/v1/device/token', ['deviceCode' => $grant['deviceCode'] ?? null]);
        self::assertSame(['chat:read', 'chat:support'], $token['scopes'] ?? null);
    }
}
