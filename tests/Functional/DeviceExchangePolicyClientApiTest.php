<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyProviderInterface;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\ReasonedClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Nowo\TimeTrackBundle\Tests\Support\HookClock;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function date;
use function time;

/**
 * Since 2.13.0: what the device token exchange may give of one scope family (`exchange`: allowed, limited, denied), for
 * families from the configuration (`tasks`, `notes`, `vault`) and from a host's own provider (`chat`, `wiki`, `files`).
 * A time token never becomes a token the person did not approve; the approval page still gives every family.
 */
final class DeviceExchangePolicyClientApiTest extends FunctionalTestCase
{
    /** @var list<ClientApiEvent> */
    private array $events = [];

    private MockClock $clock;

    private HookClock $hook;

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new FunctionalKernel(self::timeTrackConfig(), serviceFixture: 'DeviceExchange/HostFamilies');
    }

    protected static function timeTrackConfig(): array
    {
        return [
            'clients'    => ['session_sliding' => true],
            'client_api' => [
                'device_flow' => [
                    'enabled'        => true,
                    'exchange'       => ['enabled' => true, 'rate_limit' => 100],
                    'scope_families' => [
                        'tasks' => ['label' => 'Tasks', 'scopes' => ['tasks:board' => 'Read your boards'], 'exchange' => 'allowed'],
                        'notes' => ['label' => 'Notes', 'scopes' => ['notes:read' => 'Read your notes', 'notes:list' => 'List your notes', 'notes:write' => 'Edit your notes'], 'exchange' => 'limited', 'exchange_scopes' => ['notes:list', 'notes:read']],
                        'vault' => ['label' => 'Vault', 'scopes' => ['vault:read' => 'List your items', 'vault:reveal' => 'Reveal a value'], 'exchange' => 'denied'],
                    ],
                ],
                'credential_issuer' => ExchangeCredentialMinter::class,
                'capabilities'      => ['provider' => ReasonedClientCapabilitiesProvider::class],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider()->reset();
        $this->provider()->allowed = ['time', 'chat', 'tasks', 'notes', 'vault', 'wiki', 'files'];
        $this->minter()->reset();
        /** @var CacheItemPoolInterface $pool */
        $pool        = self::getContainer()->get('cache.time_track_test');
        $this->clock = new MockClock('2026-12-21 10:00:01 UTC');
        $this->hook  = new HookClock($this->clock);
        self::getContainer()->set(ClientApiRateLimiter::class, new ClientApiRateLimiter($pool, $this->hook));

        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(TimeTrackEvents::CLIENT_API, function (ClientApiEvent $event): void {
            $this->events[] = $event;
        });
    }

    public function testADeniedFamilyIsRefusedAndNothingIsMinted(): void
    {
        $time    = $this->login();
        $answers = $this->exchange($time, ['vault', ['family' => 'vault_x'], ['family' => 'files', 'scopes' => ['files:read']]]);
        self::assertSame([
            ['family' => 'vault', 'refused' => 'approval_required'],
            ['family' => 'vault_x', 'refused' => 'unknown_family'],
            ['family' => 'files', 'refused' => 'approval_required'],
        ], $answers);
        self::assertSame([], $this->minter()->requests);
        self::assertSame([], $this->tokenRows('vault'));

        // Asking for its scopes by name changes nothing, and the families around it are answered as before.
        $answers = $this->exchange($time, ['chat', ['family' => 'vault', 'scopes' => ['vault:read']], 'tasks']);
        self::assertSame(['chat:read', 'chat:write'], $answers[0]['scopes'] ?? null);
        self::assertSame(['family' => 'vault', 'refused' => 'approval_required'], $answers[1]);
        self::assertSame(['tasks:board'], $answers[2]['scopes'] ?? null);
        self::assertSame(['chat', 'tasks'], array_map(static fn (DeviceCredentialRequest $r): string => $r->scopeFamily, $this->minter()->requests));

        // Audited per family with ids and names only; the log line too.
        $deviceKey = $this->tokenRows('time')[0]->getId();
        self::assertSame([['vault', null, $deviceKey], ['files', null, $deviceKey], ['vault', null, $deviceKey]], $this->refusals('approval_required'));
        self::assertContains('approval_required', $this->logger()->contextValues());
        self::assertNotContains($time, $this->logger()->contextValues());
    }

    /** The reason tells no more than the approval page would: the person's own refusals come first. */
    public function testAPersonWhoMayNotUseTheFamilyIsAnsweredAsBefore(): void
    {
        $this->provider()->allowed    = ['time', 'chat'];
        $this->provider()->featureOff = ['notes', 'files'];
        self::assertSame([
            ['family' => 'vault', 'refused' => 'not_allowed'],
            ['family' => 'files', 'refused' => 'feature_off'],
            ['family' => 'notes', 'refused' => 'feature_off'],
            ['family' => 'vault_x', 'refused' => 'unknown_family'],
        ], $this->exchange($this->login(), ['vault', 'files', 'notes', 'vault_x']));
        self::assertSame([], $this->refusals('approval_required'));
    }

    public function testALimitedFamilyGivesTheNamedScopesOnly(): void
    {
        $time    = $this->login();
        $answers = $this->exchange($time, ['notes', 'wiki']);
        self::assertSame(['notes:read', 'notes:list'], $answers[0]['scopes'] ?? null, 'declaration order');
        self::assertSame(['wiki:read'], $answers[1]['scopes'] ?? null);
        self::assertSame([['notes:read', 'notes:list'], ['wiki:read']], array_map(static fn (DeviceCredentialRequest $r): array => $r->scopes, $this->minter()->requests), 'the host mints for these scopes');
        self::assertSame(['notes:read', 'notes:list'], $this->tokenRows('notes')[0]->getScopeValues());

        // More is cut down, as an unknown scope is; nothing left = an approval is needed; no known scope = as before.
        $this->clock->sleep(6);
        $answers = $this->exchange($time, [['family' => 'notes', 'scopes' => ['notes:write', 'notes:read', 'notes:nope']], ['family' => 'wiki', 'scopes' => ['wiki:write']]]);
        self::assertSame(['notes:read'], $answers[0]['scopes'] ?? null);
        self::assertSame(['family' => 'wiki', 'refused' => 'approval_required'], $answers[1]);
        self::assertCount(1, $this->tokenRows('notes'), 'the previous exchanged token was rotated');
        self::assertCount(1, $this->tokenRows('wiki'), 'a refused family is left alone');
        $this->clock->sleep(6);
        self::assertSame([['family' => 'notes', 'refused' => 'unknown_family']], $this->exchange($time, [['family' => 'notes', 'scopes' => ['vault:read']]]));
    }

    /** The person's approval gives what the exchange does not, and an exchange never takes it away. */
    public function testAnApprovedTokenOfTheFamilyIsKeptAndRenewed(): void
    {
        $time  = $this->login();
        $grant = $this->code([['family' => 'vault', 'scopes' => ['vault:read', 'vault:reveal']], ['family' => 'notes', 'scopes' => ['notes:read', 'notes:write']], ['family' => 'tasks', 'scopes' => ['tasks:board']]], $time);
        self::assertSame('authorization_pending', $this->token($grant, 'vault')['error'] ?? null, 'linking the device mints nothing by itself');
        $this->post($this->approveForm($grant), ['vault', 'notes', 'tasks']);
        $vault = $this->string($this->token($grant, 'vault'), 'token');
        $notes = $this->string($this->token($grant, 'notes'), 'token');
        $tasks = $this->string($this->token($grant, 'tasks'), 'token');
        self::assertSame(['vault:read', 'vault:reveal'], $this->tokenRows('vault')[0]->getScopeValues());

        $answers = $this->exchange($time, ['vault', 'notes', 'tasks']);
        self::assertSame(['family' => 'vault', 'refused' => 'approval_required'], $answers[0]);
        self::assertSame(['notes:read', 'notes:list'], $answers[1]['scopes'] ?? null);
        $this->assertUsable($vault, 'the exchange never touches a denied family');
        $this->assertUsable($notes, 'a token with more than the exchange gives is not replaced');
        self::assertCount(2, $this->tokenRows('notes'));
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $tasks);
        self::assertResponseStatusCodeSame(401, 'an allowed family rotates as before');

        // The next exchange rotates the narrow token only: they never pile up.
        $this->clock->sleep(6);
        $this->exchange($time, ['notes']);
        $this->assertUsable($notes);
        self::assertCount(2, $this->tokenRows('notes'));
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($answers[1], 'accessToken'));
        self::assertResponseStatusCodeSame(401);

        // The issued token still renews by use (sliding expiry).
        $soon = date('Y-m-d H:i:s', time() + 3600);
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_client_tokens SET expires_at = ?, last_used_at = NULL WHERE id = ?', [$soon, $this->tokenRows('vault')[0]->getId()]);
        $this->clearEntityManagers();
        $this->assertUsable($vault);
        self::assertGreaterThan(time() + 7200, $this->tokenRows('vault')[0]->getExpiresAt()->getTimestamp());
    }

    public function testTheOtherWaysToATokenNeedTheApproval(): void
    {
        $time  = $this->login();
        $grant = $this->code([['family' => 'tasks', 'scopes' => ['tasks:board']], ['family' => 'vault', 'scopes' => ['vault:read']]], $time);
        $form  = $this->approveForm($grant);
        self::assertSame(['tasks'], $form->getPhpValues()['families'] ?? null, 'the denied family is offered, not ticked');
        self::assertSelectorTextContains('[data-testid="time-track-device-families"]', 'Vault (List your items)');
        $this->client->submit($form);
        self::assertSame('access_denied', $this->token($grant, 'vault')['error'] ?? null, 'submitted as shown: not approved');
        $tasks = $this->string($this->token($grant, 'tasks'), 'token');
        self::assertSame([], $this->tokenRows('vault'));

        // Another family's token exchanges nothing; a password login is always the time family.
        $this->api('POST', '/api/time-track/v1/device/exchange', ['families' => ['vault']], $tasks);
        self::assertResponseStatusCodeSame(403);
        $body = $this->api('POST', '/api/time-track/v1/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop', 'family' => 'vault', 'families' => ['vault'], 'scopes' => ['vault:read']]);
        self::assertResponseIsSuccessful();
        self::assertNotContains('vault:read', $body['scopes'] ?? []);
        self::assertSame([], $this->tokenRows('vault'));
    }

    public function testOnlyDeniedFamiliesAreNotTickedBeforehand(): void
    {
        $grant = $this->code([
            ['family' => 'time'],
            ['family' => 'vault', 'scopes' => ['vault:read']],
            ['family' => 'chat', 'scopes' => ['chat:read']],
            ['family' => 'files', 'scopes' => ['files:read']],
            ['family' => 'notes', 'scopes' => ['notes:write']],
            ['family' => 'wiki', 'scopes' => ['wiki:read']],
        ]);
        self::assertSame(['time', 'chat', 'notes', 'wiki'], array_values((array) ($this->approveForm($grant)->getPhpValues()['families'] ?? [])));
        self::assertSelectorCount(6, 'input[name="families[]"]');
    }

    /** Nothing of a call stays in the services: people with different rights take turns on one kernel, not reset. */
    public function testPeopleTakeTurnsInOneKernelWithoutReset(): void
    {
        $this->createUser('other@example.com');
        $mine   = $this->login();
        $theirs = $this->login('other@example.com');
        for ($i = 0; $i < 3; ++$i) {
            $this->provider()->allowed = ['time', 'notes', 'vault'];
            $answers                   = $this->exchange($mine, ['vault', 'notes']);
            self::assertSame(['family' => 'vault', 'refused' => 'approval_required'], $answers[0]);
            self::assertSame(['notes:read', 'notes:list'], $answers[1]['scopes'] ?? null);

            $this->provider()->allowed = ['time', 'chat'];
            $answers                   = $this->exchange($theirs, ['vault', 'notes', 'chat']);
            self::assertSame(['not_allowed', 'not_allowed'], [$answers[0]['refused'] ?? null, $answers[1]['refused'] ?? null]);
            self::assertSame(['chat:read', 'chat:write'], $answers[2]['scopes'] ?? null);
            $this->clock->sleep(6);
        }
        self::assertCount(1, $this->tokenRows('notes'));
        self::assertCount(1, $this->tokenRows('chat'));
        self::assertSame([], $this->tokenRows('vault'));
    }

    /** An approved token handed out while an exchange of the same device runs is kept, and a denied family stays refused. */
    public function testAnApprovedTokenIssuedWhileAnExchangeRunsIsKept(): void
    {
        $this->login();
        $deviceKey = $this->tokenRows('time')[0]->getId();
        $auth      = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $approved = null;
        $inner    = null;
        $locked   = false;
        // The service reads the time twice: the rate limit before the lock, the replay claim under it.
        $this->hook->arm([2 => function () use ($auth, $deviceKey, &$approved, &$inner, &$locked): void {
            $locked   = $this->bundleEntityManager()->getConnection()->isTransactionActive();
            $approved = $auth->issueFamilyToken($this->user, ClientType::Desktop, 'approved-cred', 'notes', ['notes:read', 'notes:write'], $deviceKey)['token'];
            $inner    = $this->service()->exchange($this->tokenRows('time')[0], $this->user, ['vault'], null);
        }]);
        $answers = $this->service()->exchange($this->tokenRows('time')[0], $this->user, ['notes', 'vault'], null);
        self::assertTrue($locked, 'the approval came inside the unit');
        self::assertSame([['family' => 'vault', 'refused' => 'approval_required']], $inner, 'the second request');
        self::assertSame(['notes:read', 'notes:list'], $answers[0]['scopes'] ?? null);
        self::assertSame(['family' => 'vault', 'refused' => 'approval_required'], $answers[1]);
        self::assertIsString($approved);
        $this->assertUsable($approved);
        self::assertSame([], $this->tokenRows('vault'));
    }

    /** A store that does not read the scopes of a session keeps the 2.12 rotation; a family gone meanwhile is unknown. */
    public function testTheFailClosedEdges(): void
    {
        $time = $this->login();
        $this->exchange($time, ['notes']);
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_client_tokens SET scopes = NULL WHERE scope_family = ?', ['notes']);
        $this->clock->sleep(6);
        $this->exchange($time, ['notes']);
        self::assertCount(1, $this->tokenRows('notes'));
        self::assertCount(1, array_filter($this->events, static fn (ClientApiEvent $e): bool => $e->reason === DeviceSessionCascade::REASON_ROTATED));

        $vanishing = new class implements DeviceScopeFamilyProviderInterface {
            private int $calls = 0;

            public function scopeFamilies(): iterable
            {
                return ++$this->calls === 1 ? [new DeviceScopeFamily('notes', 'Notes', ['notes:read' => 'Read your notes'])] : [];
            }
        };
        $service = ServiceCopy::with($this->service(), ['families' => new DeviceScopeFamilyRegistry([$vanishing])]);
        self::assertSame([['family' => 'notes', 'refused' => 'unknown_family']], $service->exchange($this->tokenRows('time')[0], $this->user, ['notes'], null));
    }

    /**
     * @param list<mixed> $families
     *
     * @return list<array<string, mixed>>
     */
    private function exchange(string $token, array $families): array
    {
        $body = $this->api('POST', '/api/time-track/v1/device/exchange', ['families' => $families], $token);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertIsList($body['families'] ?? null);

        return $body['families'];
    }

    private function assertUsable(string $token, string $message = ''): void
    {
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $token);
        self::assertResponseIsSuccessful($message);
    }

    /**
     * @return list<array{string|null, string|null, string|null}> family, credential, device key
     */
    private function refusals(string $reason): array
    {
        $refused = array_filter($this->events, static fn (ClientApiEvent $e): bool => $e->action === ClientApiAuditAction::DeviceDenied && $e->reason === $reason);

        return array_map(static fn (ClientApiEvent $e): array => [$e->scopeFamily, $e->credentialId, $e->deviceKey], array_values($refused));
    }

    /**
     * @return list<ClientToken>
     */
    private function tokenRows(string $family): array
    {
        $this->clearEntityManagers();

        return array_values($this->bundleEntityManager()->getRepository(ClientToken::class)->findBy(['scopeFamily' => $family], ['createdAt' => 'ASC']));
    }

    /**
     * @param list<array<string, mixed>> $families
     *
     * @return array<mixed>
     */
    private function code(array $families, ?string $linkToken = null): array
    {
        $grant = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Laptop', 'families' => $families], $linkToken);
        self::assertResponseIsSuccessful();
        self::assertIsArray($grant);
        self::assertCount(count($families), $grant['families'] ?? []);

        return $grant;
    }

    /**
     * @param array<mixed> $grant
     *
     * @return array<mixed>
     */
    private function token(array $grant, string $family): array
    {
        return $this->api('POST', '/api/time-track/v1/device/token', ['deviceCode' => $this->string($grant, 'deviceCode'), 'scopeFamily' => $family]) ?? [];
    }

    /**
     * @param array<mixed> $grant
     */
    private function approveForm(array $grant): Form
    {
        $this->client->loginUser($this->user, 'main');
        $crawler = $this->client->request('GET', '/tools/time-track/device?code=' . $this->string($grant, 'userCode'));
        $page    = $this->client->submit($crawler->filter('form')->form());

        return $page->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no families form');
    }

    /**
     * @param list<string> $families
     */
    private function post(Form $form, array $families): void
    {
        $this->client->request('POST', $form->getUri(), ['families' => $families] + $form->getPhpValues());
        self::assertSelectorTextContains('body', 'The device is connected');
    }

    /**
     * @param array<mixed> $body
     */
    private function string(array $body, string $key): string
    {
        self::assertIsString($body[$key] ?? null, $key);

        return $body[$key];
    }

    private function service(): DeviceFamilyExchangeService
    {
        $service = self::getContainer()->get(DeviceFamilyExchangeService::class);
        self::assertInstanceOf(DeviceFamilyExchangeService::class, $service);

        return $service;
    }

    private function logger(): RecordingLogger
    {
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }

    private function provider(): ReasonedClientCapabilitiesProvider
    {
        $provider = self::getContainer()->get(ReasonedClientCapabilitiesProvider::class);
        self::assertInstanceOf(ReasonedClientCapabilitiesProvider::class, $provider);

        return $provider;
    }

    private function minter(): ExchangeCredentialMinter
    {
        $minter = self::getContainer()->get(ExchangeCredentialMinter::class);
        self::assertInstanceOf(ExchangeCredentialMinter::class, $minter);

        return $minter;
    }
}
