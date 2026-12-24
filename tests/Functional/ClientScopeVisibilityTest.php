<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface;
use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\DeviceAuthorizationStatus;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationRefusedException;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Fixtures\DeviceExchange\ScopeVisibility\HookScopeVisibility;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;

use function array_diff;
use function array_diff_key;
use function array_map;
use function array_values;
use function in_array;
use function is_array;
use function str_contains;

/**
 * Since 2.16.0 (Beacon 2026-12-23): the host's {@see ClientScopeVisibilityInterface} (an alias of the application) decides
 * which scopes the device approval shows and grants. Runs on SQLite and, with `TIME_TRACK_TEST_DATABASE_URL`, on MySQL,
 * MariaDB and PostgreSQL (the approval re-reads the request under its row lock).
 */
final class ClientScopeVisibilityTest extends FunctionalTestCase
{
    /** @var list<string> */
    private array $audit = [];

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new FunctionalKernel(self::timeTrackConfig(), serviceFixture: 'DeviceExchange/ScopeVisibility');
    }

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'device_flow'       => ['enabled' => true, 'exchange' => ['enabled' => true]],
                'credential_issuer' => ExchangeCredentialMinter::class,
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->minter()->reset();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(TimeTrackEvents::CLIENT_API, function (ClientApiEvent $event): void {
            if (in_array($event->action, [ClientApiAuditAction::DeviceDenied, ClientApiAuditAction::DeviceApproved], true)) {
                $this->audit[] = $event->action->value . ':' . $event->scopeFamily . ':' . $event->reason;
            }
        });
    }

    public function testTheHostAliasReplacesTheDefault(): void
    {
        self::assertInstanceOf(HookScopeVisibility::class, self::getContainer()->get(ClientScopeVisibilityInterface::class));
    }

    public function testThePageHidesTheScopeAndTheApprovalDoesNotGrantIt(): void
    {
        $grant = $this->code(['family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]);
        $page  = $this->openApproval($grant);
        self::assertSelectorExists('[data-testid="time-track-device-confirm"]');
        $text = $page->filter('body')->text();
        self::assertStringContainsString('Read your conversations', $text);
        self::assertStringNotContainsString('Answer support tickets', $text);

        $this->client->submit($page->filter('[data-testid="time-track-device-approve"]')->closest('form')?->form() ?? self::fail('no approve form'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'The device is connected');
        self::assertSame(['chat:read'], $this->token($grant, 'chat')['scopes'] ?? null);
        self::assertSame([['chat:read']], array_map(static fn (DeviceCredentialRequest $request): array => $request->scopes, $this->minter()->requests));

        // A support agent sees and gets it.
        $this->hook()->supportAgents = [(string) $this->user->getId()];
        $grant                       = $this->code(['family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]);
        self::assertStringContainsString('Answer support tickets', $this->openApproval($grant)->filter('body')->text());
    }

    public function testAnApprovalWithAForgedHiddenScopeDoesNotGrantIt(): void
    {
        // The host's own page (or a forged post) approves a request whose hidden scope the page never showed.
        $support = $this->started([new DeviceScopeRequest('chat', ['chat:support'])]);
        try {
            $this->devices()->approve($support, $this->user, null, ['chat']);
            self::fail('refused');
        } catch (DeviceAuthorizationRefusedException $refused) {
            self::assertSame(DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED, $refused->reason);
        }
        $this->clearEntityManagers();
        self::assertSame(DeviceAuthorizationStatus::Denied, $this->reload($support)->getStatus());

        $mixed = $this->started([new DeviceScopeRequest('time', ['timer:read']), new DeviceScopeRequest('chat', ['chat:read', 'chat:support'])]);
        $this->devices()->approve($mixed, $this->user, null, ['time', 'chat']);
        $this->clearEntityManagers();
        self::assertSame([['time', ['timer:read']], ['chat', ['chat:read']]], array_map(static fn (DeviceScopeRequest $family): array => [$family->family, $family->scopes], $this->reload($mixed)->getOfferedFamilies()), 'stored under the lock without the hidden scope');
        self::assertSame([['time', ['timer:read']], ['chat', ['chat:read']]], array_map(static fn (DeviceCredentialRequest $request): array => [$request->scopeFamily, $request->scopes], $this->minter()->requests));
        self::assertSame(['device_denied:chat:scope_family_not_granted', 'device_approved:time:', 'device_approved:chat:'], $this->audit);
    }

    public function testAFailingHookGrantsNothing(): void
    {
        $this->hook()->fail = true;
        $grant              = $this->code(['family' => 'chat', 'scopes' => ['chat:read']]);
        $this->openApproval($grant);
        self::assertSelectorExists('[data-testid="time-track-device-result"]');
        self::assertSame('access_denied', $this->token($grant, 'chat')['error'] ?? null);

        $direct = $this->started([new DeviceScopeRequest('time', ['timer:read'])]);
        try {
            $this->devices()->approve($direct, $this->user);
            self::fail('refused');
        } catch (DeviceAuthorizationRefusedException $refused) {
            self::assertSame(DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED, $refused->reason);
        }
        self::assertSame([], $this->minter()->requests);
        self::assertSame(['device_denied:chat:scope_family_not_granted', 'device_denied:time:scope_family_not_granted'], $this->audit);
    }

    /** A page shown again (here: a stale confirmations field) when nothing is visible any more answers "not granted". */
    public function testAPageShownAgainWithNothingVisibleAnswersNotGranted(): void
    {
        $grant = $this->code(['family' => 'chat', 'scopes' => ['chat:read']]);
        $page  = $this->openApproval($grant);
        $form  = $page->filter('[data-testid="time-track-device-approve"]')->closest('form')?->form() ?? self::fail('no approve form');

        $this->hook()->fail = true;
        $this->client->request('POST', $form->getUri(), ['confirmations' => 'chat'] + $form->getPhpValues());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="time-track-device-result"]');
        self::assertSelectorNotExists('[data-testid="time-track-device-confirm"]');
        self::assertSame([], $this->minter()->requests);
        self::assertSame([], $this->audit, 'nothing decided');
    }

    /** Since 2.16.0 (owner 2026-12-24): the device token exchange gives no hidden scope either. */
    public function testTheExchangeIssuesNoHiddenScope(): void
    {
        self::assertSame([['family' => 'chat', 'scopes' => ['chat:read']]], $this->exchanged($this->login(), ['chat']));
        self::assertSame([['chat', ['chat:read']]], array_map(static fn (DeviceCredentialRequest $request): array => [$request->scopeFamily, $request->scopes], $this->minter()->requests));

        // Asked by name too: the hidden scope alone is refused like a family the person may not use.
        self::assertSame([['family' => 'chat', 'refused' => 'not_allowed']], $this->exchanged($this->login(), [['family' => 'chat', 'scopes' => ['chat:support']]]));

        $this->hook()->supportAgents = [(string) $this->user->getId()];
        self::assertSame([['family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]], $this->exchanged($this->login(), ['chat']));
    }

    /** Since 2.16.0: POST login grants only the time scopes the person may hold. */
    public function testLoginIssuesNoHiddenScope(): void
    {
        $all = $this->loginBody();
        self::assertIsArray($all['scopes'] ?? null);
        self::assertContains('timer:write', $all['scopes']);

        $this->hook()->hidden = ['timer:write'];
        $narrowed             = $this->loginBody();
        self::assertSame(array_values(array_diff($all['scopes'], ['timer:write'])), $narrowed['scopes'] ?? null);
        self::assertIsString($narrowed['token'] ?? null);
        self::assertNotContains('timer:write', $this->api('GET', '/api/time-track/v1/me', null, $narrowed['token'])['scopes'] ?? ['timer:write']);
    }

    /** Since 2.16.0: a failing hook makes the exchange and the login issue nothing (fail closed), never a 500. */
    public function testAFailingHookMakesTheExchangeAndTheLoginIssueNothing(): void
    {
        $time               = $this->login();
        $this->hook()->fail = true;
        self::assertSame([['family' => 'chat', 'refused' => 'not_allowed']], $this->exchanged($time, ['chat']));
        self::assertSame([], $this->minter()->requests);
        self::assertSame(['device_denied:chat:not_allowed'], $this->audit);

        $body = $this->api('POST', '/api/time-track/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('module_forbidden', $body['error'] ?? null);
        self::assertArrayNotHasKey('token', $body ?? []);
    }

    /** Audit ZPK-2: a scope the host allows after the page was shown is not granted by that page's Approve. */
    public function testAScopeAllowedAfterThePageWasShownIsNotGranted(): void
    {
        $grant = $this->code(['family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]);
        $page  = $this->openApproval($grant);
        self::assertStringNotContainsString('Answer support tickets', $page->filter('body')->text());

        $this->hook()->supportAgents = [(string) $this->user->getId()];
        $this->client->submit($page->filter('[data-testid="time-track-device-approve"]')->closest('form')?->form() ?? self::fail('no approve form'));
        self::assertSelectorTextContains('body', 'The device is connected');
        self::assertSame(['chat:read'], $this->token($grant, 'chat')['scopes'] ?? null);
        self::assertSame([['chat:read']], array_map(static fn (DeviceCredentialRequest $request): array => $request->scopes, $this->minter()->requests));
    }

    /** ZPK-2: a form without the field (a page shown before 2.16.0) grants what is visible; an unreadable value grants nothing. */
    public function testAFormWithoutOrWithABrokenShownScopesField(): void
    {
        $grant = $this->code(['family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]);
        $form  = $this->openApproval($grant)->filter('[data-testid="time-track-device-approve"]')->closest('form')?->form() ?? self::fail('no approve form');
        self::assertSame('{"chat":["chat:read"]}', $form->getPhpValues()['shown_scopes'] ?? null);
        $values = $form->getPhpValues();
        unset($values['shown_scopes']);
        $this->client->request('POST', $form->getUri(), $values);
        self::assertSelectorTextContains('body', 'The device is connected');
        self::assertSame(['chat:read'], $this->token($grant, 'chat')['scopes'] ?? null);

        $grant = $this->code(['family' => 'chat', 'scopes' => ['chat:read']]);
        $form  = $this->openApproval($grant)->filter('[data-testid="time-track-device-approve"]')->closest('form')?->form() ?? self::fail('no approve form');
        $this->client->request('POST', $form->getUri(), ['shown_scopes' => '{"chat": "chat:read", "1": ["x"]'] + $form->getPhpValues());
        self::assertSelectorExists('[data-testid="time-track-device-result"]');
        self::assertSame('access_denied', $this->token($grant, 'chat')['error'] ?? null);
    }

    /** Audit ZPK-v-1: the page asks once, so the hidden field holds exactly the scopes it displays. */
    public function testThePageShowsAndCarriesTheSameAnswerWhenTheHookChangesItsMind(): void
    {
        $this->hook()->flip = true;
        $grant              = $this->code(['family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]);
        $page               = $this->openApproval($grant);
        $form               = $page->filter('[data-testid="time-track-device-approve"]')->closest('form')?->form() ?? self::fail('no approve form');
        $shown              = $form->getPhpValues()['shown_scopes'] ?? null;
        $displayed          = str_contains($page->filter('body')->text(), 'Answer support tickets');
        self::assertSame($displayed ? '{"chat":["chat:read","chat:support"]}' : '{"chat":["chat:read"]}', $shown);

        $this->hook()->flip          = false;
        $this->hook()->supportAgents = [(string) $this->user->getId()];
        $this->client->submit($form);
        self::assertSelectorTextContains('body', 'The device is connected');
        self::assertSame($displayed ? ['chat:read', 'chat:support'] : ['chat:read'], $this->token($grant, 'chat')['scopes'] ?? null);
    }

    /** Audit ZPK-3: the role is lost between Approve and the device's fetch. */
    public function testARoleLostBeforeTheFetchNarrowsOrRefusesTheToken(): void
    {
        $this->hook()->supportAgents = [(string) $this->user->getId()];
        $grant                       = $this->code(['family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]);
        $this->approveOnPage($grant);
        $this->hook()->supportAgents = [];
        self::assertSame(['chat:read'], $this->token($grant, 'chat')['scopes'] ?? null);

        $grant                       = $this->code(['family' => 'chat', 'scopes' => ['chat:support']]);
        $this->hook()->supportAgents = [(string) $this->user->getId()];
        $this->approveOnPage($grant);
        $this->hook()->supportAgents = [];
        self::assertSame('access_denied', $this->token($grant, 'chat')['error'] ?? null);
        self::assertContains(['xcred-2', 'chat'], $this->minter()->revoked, 'its credential is revoked');
        self::assertContains('device_denied:chat:scope_family_not_granted', $this->audit);
    }

    /** ZPK-6: the exchange rotates a device token that holds a now-hidden scope into the narrower one. */
    public function testTheExchangeRotatesAHiddenScopeAway(): void
    {
        $time                        = $this->login();
        $this->hook()->supportAgents = [(string) $this->user->getId()];
        $grant                       = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Laptop', 'family' => 'chat', 'scopes' => ['chat:read', 'chat:support']], $time);
        self::assertIsArray($grant);
        $this->approveOnPage($grant);
        self::assertSame(['chat:read', 'chat:support'], $this->token($grant, 'chat')['scopes'] ?? null);
        self::assertSame([['chat:read', 'chat:support']], $this->chatSessions());

        $this->hook()->supportAgents = [];
        self::assertSame([['family' => 'chat', 'scopes' => ['chat:read']]], $this->exchanged($time, ['chat']));
        self::assertSame([['chat:read']], $this->chatSessions(), 'the old token is gone, the new one is narrower');
    }

    /** ZPK-6: nothing is kept between two exchanges; each asks the hook of now. */
    public function testNothingIsMemoisedBetweenExchanges(): void
    {
        $this->hook()->supportAgents = [(string) $this->user->getId()];
        self::assertSame([['family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]], $this->exchanged($this->login(), ['chat']));
        $this->hook()->supportAgents = [];
        self::assertSame([['family' => 'chat', 'scopes' => ['chat:read']]], $this->exchanged($this->login(), ['chat']));
        $this->hook()->supportAgents = [(string) $this->user->getId()];
        self::assertSame([['family' => 'chat', 'scopes' => ['chat:read', 'chat:support']]], $this->exchanged($this->login(), ['chat']));
    }

    /**
     * @param array<mixed> $grant
     */
    private function approveOnPage(array $grant): void
    {
        $page = $this->openApproval($grant);
        $this->client->submit($page->filter('[data-testid="time-track-device-approve"]')->closest('form')?->form() ?? self::fail('no approve form'));
        self::assertSelectorTextContains('body', 'The device is connected');
    }

    /**
     * @return list<list<string>>
     */
    private function chatSessions(): array
    {
        $this->clearEntityManagers();

        return array_values(array_map(static fn (ClientToken $token): array => $token->getScopeValues(), $this->bundleEntityManager()->getRepository(ClientToken::class)->findBy(['scopeFamily' => 'chat'])));
    }

    /**
     * @param list<mixed> $families
     *
     * @return list<array<string, mixed>>
     */
    private function exchanged(string $time, array $families): array
    {
        $body = $this->api('POST', '/api/time-track/v1/device/exchange', ['families' => $families], $time);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertIsList($body['families'] ?? null);

        return array_map(static fn (mixed $answer): array => is_array($answer) ? array_diff_key($answer, ['accessToken' => true, 'expiresAt' => true]) : [], $body['families']);
    }

    /**
     * @return array<mixed>
     */
    private function loginBody(): array
    {
        $body = $this->api('POST', '/api/time-track/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop']);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);

        return $body;
    }

    /**
     * @param array<string, mixed> $asked
     *
     * @return array<mixed>
     */
    private function code(array $asked): array
    {
        $grant = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Laptop'] + $asked);
        self::assertResponseIsSuccessful();
        self::assertIsArray($grant);

        return $grant;
    }

    /**
     * @param array<mixed> $grant
     *
     * @return array<mixed>
     */
    private function token(array $grant, string $family): array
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

    /**
     * @param non-empty-list<DeviceScopeRequest> $families
     */
    private function started(array $families): DeviceAuthorization
    {
        $grant   = $this->devices()->startFamilies(ClientType::Desktop, 'Laptop', $families);
        $request = $this->bundleEntityManager()->getRepository(DeviceAuthorization::class)->findOneBy(['deviceCodeHash' => DeviceAuthorizationService::hash($grant->deviceCode)]);
        self::assertInstanceOf(DeviceAuthorization::class, $request);

        return $request;
    }

    private function reload(DeviceAuthorization $request): DeviceAuthorization
    {
        $found = $this->bundleEntityManager()->find(DeviceAuthorization::class, $request->getId());
        self::assertInstanceOf(DeviceAuthorization::class, $found);

        return $found;
    }

    private function devices(): DeviceAuthorizationService
    {
        $devices = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);

        return $devices;
    }

    private function hook(): HookScopeVisibility
    {
        $hook = self::getContainer()->get(HookScopeVisibility::class);
        self::assertInstanceOf(HookScopeVisibility::class, $hook);

        return $hook;
    }

    private function minter(): ExchangeCredentialMinter
    {
        $minter = self::getContainer()->get(ExchangeCredentialMinter::class);
        self::assertInstanceOf(ExchangeCredentialMinter::class, $minter);

        return $minter;
    }
}
