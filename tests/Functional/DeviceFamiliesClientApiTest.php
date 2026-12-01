<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Query\ConnectedClientDevicesQueryInterface;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingFamilyCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientContextPolicy;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_fill;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function in_array;

/**
 * Since 2.7.0 (Beacon Desktop Q-BD-6 option B): one device approval mints several scope families — `families` on
 * `device/code`, one checkbox per family on the approval page (deny by default: only the ticked families), one token per
 * family fetched once with `device/token {deviceCode, scopeFamily}`, each a separate credential under one device key,
 * families filtered by the capabilities provider for the approving person, audit per family.
 */
final class DeviceFamiliesClientApiTest extends FunctionalTestCase
{
    /** @var list<ClientApiEvent> */
    private array $events = [];

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'device_flow' => [
                    'enabled'        => true,
                    'scope_families' => [
                        'chat'  => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations', 'chat:write' => 'Send messages']],
                        'tasks' => ['label' => 'Tasks', 'scopes' => ['tasks:board' => 'Read your boards']],
                    ],
                ],
                'context'           => ['policy' => StubClientContextPolicy::class, 'header' => 'X-Beacon-Context'],
                'credential_issuer' => RecordingFamilyCredentialMinter::class,
                'capabilities'      => ['provider' => StubClientCapabilitiesProvider::class],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider()->reset();
        $this->provider()->allowed = ['time', 'chat', 'tasks'];
        $this->minter()->requests  = [];

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(TimeTrackEvents::CLIENT_API, function (ClientApiEvent $event): void {
            $this->events[] = $event;
        });
    }

    public function testOneApprovalMintsOneTokenPerFamilyEachFetchedOnce(): void
    {
        $grant = $this->code([
            ['family' => 'time'],
            ['family' => 'chat', 'scopes' => ['chat:write', 'chat:read', 'chat:delete']],
            ['family' => 'mail', 'scopes' => ['mail:read']],
            ['family' => 'tasks', 'scopes' => ['tasks:none']],
        ]);
        self::assertSame('time', $grant['scopeFamily'] ?? null);
        self::assertSame(['time', 'chat'], array_map(static fn (array $f): mixed => $f['family'], $this->families($grant)), 'unknown families and families left without scopes are dropped');
        self::assertSame(['chat:read', 'chat:write'], $this->families($grant)[1]['scopes'] ?? null, 'unknown scopes dropped, registry order');

        self::assertSame('authorization_pending', $this->token($grant, 'chat')['error'] ?? null);

        $form = $this->approveForm($this->openApproval($this->string($grant, 'userCode')));
        self::assertSelectorTextContains('[data-testid="time-track-device-families"]', 'Chat (Read your conversations, Send messages)');
        self::assertSelectorExists('[data-testid="time-track-device-deny"]');
        self::assertSame(['time', 'chat'], $form->getPhpValues()['families'] ?? null, 'every family ticked');
        $this->client->submit($form);
        self::assertSelectorExists('[data-testid="time-track-device-result"]');

        $time = $this->token($grant, null);
        self::assertSame('time', $time['scopeFamily'] ?? null);
        $chat = $this->token($grant, 'chat');
        self::assertSame('chat', $chat['scopeFamily'] ?? null);
        self::assertSame(['chat:read', 'chat:write'], $chat['scopes'] ?? null);
        self::assertSame(['token', 'expiresAt', 'scopes', 'scopeFamily'], array_keys($chat), 'today\'s response shape');

        // No replay: each family's token is fetched once, then the request is gone.
        self::assertSame('expired_token', $this->token($grant, 'chat')['error'] ?? null);
        self::assertSame('expired_token', $this->token($grant, 'time')['error'] ?? null);

        $requests = $this->minter()->requests;
        self::assertSame(['time', 'chat'], array_map(static fn (DeviceCredentialRequest $r): string => $r->scopeFamily, $requests));
        self::assertCount(1, array_unique(array_map(static fn (DeviceCredentialRequest $r): string => $r->deviceKey, $requests)), 'one device key');
        $devices = $this->devices()->devicesOf((string) $this->user->getId());
        self::assertCount(1, $devices);
        self::assertSame(['time', 'chat'], $devices[0]->scopeFamilies);
        self::assertNotSame($devices[0]->sessionsOf('time')[0]->credentialId, $devices[0]->sessionsOf('chat')[0]->credentialId, 'separate revocable credentials');

        $this->api('GET', '/api/time-track/v1/me', null, $this->string($time, 'token'));
        self::assertResponseIsSuccessful();
        self::assertSame([[ClientApiAuditAction::DeviceApproved, 'time'], [ClientApiAuditAction::DeviceApproved, 'chat'], [ClientApiAuditAction::TokenIssued, 'time'], [ClientApiAuditAction::TokenIssued, 'chat']], $this->audit([ClientApiAuditAction::DeviceApproved, ClientApiAuditAction::TokenIssued]));
    }

    public function testAnUntickedFamilyIsDeniedForThatFamilyOnly(): void
    {
        $grant = $this->code([['family' => 'time'], ['family' => 'chat', 'scopes' => ['chat:read']], ['family' => 'tasks', 'scopes' => ['tasks:board']]]);
        $form  = $this->approveForm($this->openApproval($this->string($grant, 'userCode')));
        $this->post($form, ['chat']);
        self::assertSelectorTextContains('body', 'The device is connected');

        self::assertSame('access_denied', $this->token($grant, 'time')['error'] ?? null);
        self::assertSame('access_denied', $this->token($grant, 'time')['error'] ?? null, 'told again until the request goes');
        self::assertSame('access_denied', $this->token($grant, 'voice')['error'] ?? null, 'a family never offered');
        self::assertSame('chat', $this->token($grant, 'chat')['scopeFamily'] ?? null);
        self::assertSame('access_denied', $this->token($grant, 'tasks')['error'] ?? null);
        self::assertSame('expired_token', $this->token($grant, 'chat')['error'] ?? null, 'every family answered: the request is gone');

        self::assertSame(['chat'], array_map(static fn (DeviceCredentialRequest $r): string => $r->scopeFamily, $this->minter()->requests));
        self::assertSame([[ClientApiAuditAction::DeviceDenied, 'time'], [ClientApiAuditAction::DeviceDenied, 'tasks'], [ClientApiAuditAction::DeviceApproved, 'chat']], $this->audit([ClientApiAuditAction::DeviceDenied, ClientApiAuditAction::DeviceApproved]));
    }

    public function testNothingTickedOrDenyDeniesEveryFamily(): void
    {
        $grant = $this->code([['family' => 'time'], ['family' => 'chat', 'scopes' => ['chat:read']]]);
        $this->post($this->approveForm($this->openApproval($this->string($grant, 'userCode'))), []);
        self::assertSelectorTextContains('body', 'The request was denied.');
        self::assertSame('access_denied', $this->token($grant, 'chat')['error'] ?? null);
        self::assertSame('access_denied', $this->token($grant, null)['error'] ?? null);
        self::assertSame('expired_token', $this->token($grant, null)['error'] ?? null);

        $other   = $this->code([['family' => 'time'], ['family' => 'chat', 'scopes' => ['chat:read']]]);
        $crawler = $this->openApproval($this->string($other, 'userCode'));
        $this->client->submit($crawler->filter('[data-testid="time-track-device-deny"]')->form());
        self::assertSame('access_denied', $this->token($other, 'chat')['error'] ?? null);
        self::assertSame([], $this->minter()->requests);
    }

    /** Beacon requirement: the families are filtered for the approving person at approval and at exchange. */
    public function testFamiliesTheApproverMayNotUseAreNeverShownNorMinted(): void
    {
        $this->provider()->allowed = ['time', 'tasks'];
        $grant                     = $this->code([['family' => 'time'], ['family' => 'chat', 'scopes' => ['chat:read']], ['family' => 'tasks', 'scopes' => ['tasks:board']]]);
        self::assertCount(3, $this->families($grant), 'no link token: the person is unknown at device/code');

        $form = $this->approveForm($this->openApproval($this->string($grant, 'userCode')));
        self::assertSame(['time', 'tasks'], $form->getPhpValues()['families'] ?? null);
        self::assertSelectorTextNotContains('[data-testid="time-track-device-families"]', 'Chat');

        // Audit ZFZ-I5: a family the person may not use (forged, or the list changed) shows the request again; nothing decided.
        $values             = $form->getPhpValues();
        $values['families'] = ['time', 'chat'];
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="time-track-device-families"]');
        self::assertSame([], $this->minter()->requests);

        // A bad CSRF token is still refused.
        $values             = $form->getPhpValues();
        $values['_token']   = 'not-the-token';
        $values['families'] = ['time'];
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseStatusCodeSame(403);

        $this->post($this->approveForm($this->openApproval($this->string($grant, 'userCode'))), ['time', 'tasks']);
        self::assertSame(['time', 'tasks'], array_map(static fn (DeviceCredentialRequest $r): string => $r->scopeFamily, $this->minter()->requests));
        self::assertSame('access_denied', $this->token($grant, 'chat')['error'] ?? null);

        // The module is lost after the approval: that family's exchange is refused and audited, the other one works.
        $this->provider()->allowed = ['time'];
        self::assertSame('access_denied', $this->token($grant, 'tasks')['error'] ?? null);
        self::assertSame('time', $this->token($grant, 'time')['scopeFamily'] ?? null);
        $denied = array_values(array_filter($this->events, static fn (ClientApiEvent $e): bool => $e->action === ClientApiAuditAction::DeviceDenied && $e->scopeFamily === 'tasks'));
        self::assertSame('scope_family_not_granted', $denied[0]->reason ?? null);
        self::assertNotNull($denied[0]->credentialId ?? null);
    }

    public function testTheApproverWithNoApprovableFamilyGetsNotGranted(): void
    {
        $this->provider()->allowed = ['time'];
        $grant                     = $this->code([['family' => 'chat', 'scopes' => ['chat:read']], ['family' => 'tasks', 'scopes' => ['tasks:board']]]);
        $this->openApproval($this->string($grant, 'userCode'));
        self::assertSelectorTextContains('body', 'Your account cannot use this part of the app');
        self::assertSame('access_denied', $this->token($grant, 'chat')['error'] ?? null);
    }

    public function testALinkTokenDropsTheFamiliesItsOwnerMayNotUse(): void
    {
        $time                      = $this->login();
        $this->provider()->allowed = ['time', 'tasks'];
        $grant                     = $this->code([['family' => 'chat', 'scopes' => ['chat:read']], ['family' => 'tasks', 'scopes' => ['tasks:board']]], $time);
        self::assertSame([['family' => 'tasks', 'scopes' => ['tasks:board']]], $this->families($grant));
        self::assertSame('tasks', $grant['scopeFamily'] ?? null);

        $body = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'families' => [['family' => 'chat', 'scopes' => ['chat:read']]]], $time);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_scope', $body['error'] ?? null);
    }

    public function testMalformedFamiliesAreRefused(): void
    {
        $tooMany = array_fill(0, 17, ['family' => 'time']);
        foreach ([
            [[], 'invalid_scope'],
            ['chat', 'invalid_scope'],
            [['chat' => ['scopes' => ['chat:read']]], 'invalid_scope'],
            [[['scopes' => ['chat:read']]], 'invalid_scope'],
            [[['family' => 'Chat!']], 'invalid_scope'],
            [[['family' => 'chat', 'scopes' => 'chat:read']], 'invalid_scope'],
            [[['family' => 'chat', 'scopes' => ['chat:read']], ['family' => 'chat', 'scopes' => ['chat:write']]], 'invalid_scope'],
            [[['family' => 'mail', 'scopes' => ['mail:read']], ['family' => 'chat']], 'invalid_scope'],
            [$tooMany, 'invalid_scope'],
        ] as [$families, $error]) {
            $body = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'families' => $families]);
            self::assertResponseStatusCodeSame(400);
            self::assertSame($error, $body['error'] ?? null);
        }
        $body = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'family' => 'time', 'families' => [['family' => 'time']]]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_request', $body['error'] ?? null);
    }

    /** BC: a single-family request answers `families` with one entry and refuses another family's fetch only. */
    public function testASingleFamilyRequestIsUnchanged(): void
    {
        $grant = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Laptop']);
        self::assertResponseIsSuccessful();
        self::assertSame('time', $grant['scopeFamily'] ?? null);
        self::assertCount(1, $this->families($grant));
        $single = $this->code([['family' => 'chat', 'scopes' => ['chat:read']]]);
        self::assertSame('chat', $single['scopeFamily'] ?? null);

        $crawler = $this->openApproval($this->string($grant, 'userCode'));
        self::assertSelectorExists('[data-testid="time-track-device-confirm"]');
        $this->client->submit($crawler->filter('[data-testid="time-track-device-approve"]')->form());

        self::assertSame('access_denied', $this->token($grant, 'chat')['error'] ?? null);
        self::assertSame('time', $this->token($grant, 'time')['scopeFamily'] ?? null);
        self::assertSame('expired_token', $this->token($grant, null)['error'] ?? null);
    }

    public function testTheOfferedFamiliesAreStoredOnOneRow(): void
    {
        $grant = $this->code([['family' => 'time'], ['family' => 'chat', 'scopes' => ['chat:read']]]);
        $rows  = $this->entityManager()->getRepository(DeviceAuthorization::class)->findAll();
        self::assertCount(1, $rows);
        self::assertTrue($rows[0]->isMultiFamily());
        self::assertSame(DeviceAuthorization::FAMILY_PENDING, $rows[0]->getFamilyState('chat'));
        self::assertNull($rows[0]->getFamilyCredentialId('chat'));
        self::assertNull($rows[0]->getFamilyState('voice'));
        self::assertNull($rows[0]->getFamilyCredentialId('voice'));
        self::assertCount(2, $this->families($grant));
    }

    /**
     * @param list<array<string, mixed>> $families
     *
     * @return array<mixed>
     */
    private function code(array $families, ?string $linkToken = null): array
    {
        $grant = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Beacon Desktop', 'families' => $families], $linkToken);
        self::assertResponseIsSuccessful();
        self::assertIsArray($grant);

        return $grant;
    }

    /**
     * @param array<mixed> $grant
     *
     * @return array<mixed>
     */
    private function token(array $grant, ?string $family): array
    {
        $body = $this->api('POST', '/api/time-track/v1/device/token', ['deviceCode' => $this->string($grant, 'deviceCode')] + ($family !== null ? ['scopeFamily' => $family] : []));
        self::assertIsArray($body);

        return $body;
    }

    /**
     * @param array<mixed> $grant
     *
     * @return list<array<mixed>>
     */
    private function families(array $grant): array
    {
        self::assertIsList($grant['families'] ?? null);

        return $grant['families'];
    }

    /**
     * @param list<ClientApiAuditAction> $actions
     *
     * @return list<array{ClientApiAuditAction, string|null}>
     */
    private function audit(array $actions): array
    {
        $seen = [];
        foreach ($this->events as $event) {
            if (in_array($event->action, $actions, true)) {
                $seen[] = [$event->action, $event->scopeFamily];
            }
        }

        return $seen;
    }

    private function approveForm(Crawler $crawler): Form
    {
        return $crawler->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no families form');
    }

    /**
     * @param list<string> $families
     */
    private function post(Form $form, array $families): void
    {
        $values = $form->getPhpValues();
        unset($values['families']);
        if ($families !== []) {
            $values['families'] = $families;
        }
        $this->client->request('POST', $form->getUri(), $values);
    }

    private function openApproval(string $userCode): Crawler
    {
        $this->client->loginUser($this->user, 'main');
        $crawler = $this->client->request('GET', '/tools/time-track/device?code=' . $userCode);

        return $this->client->submit($crawler->filter('form')->form());
    }

    /**
     * @param array<mixed>|null $body
     */
    private function string(?array $body, string $key): string
    {
        self::assertIsString($body[$key] ?? null, $key);

        return $body[$key];
    }

    private function provider(): StubClientCapabilitiesProvider
    {
        $provider = self::getContainer()->get(StubClientCapabilitiesProvider::class);
        self::assertInstanceOf(StubClientCapabilitiesProvider::class, $provider);

        return $provider;
    }

    private function minter(): RecordingFamilyCredentialMinter
    {
        $minter = self::getContainer()->get(RecordingFamilyCredentialMinter::class);
        self::assertInstanceOf(RecordingFamilyCredentialMinter::class, $minter);

        return $minter;
    }

    private function devices(): ConnectedClientDevicesQueryInterface
    {
        $devices = self::getContainer()->get(ConnectedClientDevicesQueryInterface::class);
        self::assertInstanceOf(ConnectedClientDevicesQueryInterface::class, $devices);

        return $devices;
    }
}
