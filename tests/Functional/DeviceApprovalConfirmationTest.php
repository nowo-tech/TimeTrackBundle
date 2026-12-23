<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Dto\DeviceCodeGrant;
use Nowo\TimeTrackBundle\Dto\DevicePollResult;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\DeviceAuthorizationStatus;
use Nowo\TimeTrackBundle\Enum\DeviceFamilyExchange;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationNotPendingException;
use Nowo\TimeTrackBundle\Exception\DeviceAuthorizationRefusedException;
use Nowo\TimeTrackBundle\Exception\DeviceConfirmationsChangedException;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use Nowo\TimeTrackBundle\Tests\Fixtures\DeviceExchange\ChangingFamilies\ChangingScopeFamilies;
use Nowo\TimeTrackBundle\Tests\Fixtures\DeviceExchange\ChangingFamilies\HookCapabilities;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Nowo\TimeTrackBundle\Tests\Support\HookClock;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryClientTokenRepository;
use Nowo\TimeTrackBundle\Tests\Support\RecordingCredentialClientTokenStore;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;

use function array_fill;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function str_ends_with;

/**
 * Since 2.13.0 (audit ZOD): a family of denied exchange is granted only when the person confirmed that very family
 * (ZOD-M1); a request does not outlive the device that linked it (ZOD-L1); an exchange that waited for its lock obeys the
 * setting of now (ZOD-L2); the approval page shows the requester's name as a claim (ZOD-L3). Runs on SQLite and, with
 * `TIME_TRACK_TEST_DATABASE_URL`, on MySQL, MariaDB and PostgreSQL.
 */
final class DeviceApprovalConfirmationTest extends FunctionalTestCase
{
    /** @var list<string> */
    private array $audit = [];

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new FunctionalKernel(self::timeTrackConfig(), serviceFixture: 'DeviceExchange/ChangingFamilies');
    }

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'device_flow'       => ['enabled' => true, 'exchange' => ['enabled' => true]],
                'credential_issuer' => ExchangeCredentialMinter::class,
                'capabilities'      => ['provider' => HookCapabilities::class],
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
            if ($event->action === ClientApiAuditAction::DeviceDenied) {
                $this->audit[] = $event->scopeFamily . ':' . $event->credentialId . ':' . $event->reason;
            }
        });
    }

    /**
     * ZOD-M1: a request for the vault alone, linked to the person's own device, has a box nobody ticked for them.
     *
     * @param list<string> $scopes
     */
    #[DataProvider('vaultScopes')]
    public function testADeniedFamilyAloneHasItsOwnUntickedBox(array $scopes, string $box): void
    {
        $time  = $this->login();
        $grant = $this->code(['family' => 'vault', 'scopes' => $scopes], $time);
        $page  = $this->openApproval($grant);
        self::assertSelectorCount(1, 'input[name="families[]"]');
        self::assertSelectorNotExists('input[name="families[]"][checked]');
        self::assertSelectorTextContains('[data-testid="time-track-device-families"]', $box);
        $text = $page->filter('body')->text();
        self::assertMatchesRegularExpression('/An app that calls itself "Laptop" \(Desktop app, network 127\.0\.0\.0\/24\) asked on \d{4}-\d\d-\d\d \d\d:\d\d for access to: Vault\./', $text);

        $this->client->submit($page->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no form'));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="time-track-device-result"]');
        self::assertSelectorTextContains('body', 'Nothing was ticked, so nothing was connected.');
        self::assertSame('access_denied', $this->token($grant)['error'] ?? null);
        self::assertSame([], $this->minter()->requests);
        self::assertSame(['vault::' . DeviceAuthorizationRefusedException::NOTHING_SELECTED], $this->audit);

        // Ticked by the person: granted.
        $grant = $this->code(['family' => 'vault', 'scopes' => $scopes], $time);
        $this->submitTicked($this->openApproval($grant));
        self::assertSelectorTextContains('body', 'The device is connected');
        self::assertSame($scopes, $this->token($grant)['scopes'] ?? null);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function vaultScopes(): iterable
    {
        yield 'every scope' => [['vault:read', 'vault:reveal'], 'Vault (List your items, Reveal a value)'];
        yield 'one scope' => [['vault:read'], 'Vault (List your items)'];
    }

    /** ZOD-M1: code of a host that names the family, or passes no list, without the person's confirmation. */
    public function testAHostCallerCannotGrantADeniedFamilyWithoutTheConfirmation(): void
    {
        foreach ([null, ['vault'], ['time', 'chat', 'vault', 'files']] as $families) {
            [$grant, $request] = $this->started(['vault']);
            try {
                $this->devices()->approve($request, $this->user, null, $families);
                self::fail('granted');
            } catch (DeviceAuthorizationRefusedException $refused) {
                self::assertSame(DeviceAuthorizationRefusedException::NOT_CONFIRMED, $refused->reason);
            }
            self::assertSame('access_denied', $this->devices()->poll($grant->deviceCode)->error);
        }
        self::assertSame([], $this->minter()->requests);

        // The others are granted; the unconfirmed one is left out, and audited.
        $this->audit       = [];
        [$grant, $request] = $this->started(['chat', 'vault']);
        $this->devices()->approve($request, $this->user, null, ['chat', 'vault']);
        self::assertSame(['vault::' . DeviceAuthorizationRefusedException::NOT_CONFIRMED], $this->audit);
        self::assertSame('access_denied', $this->devices()->poll($grant->deviceCode, null, 'vault')->error);
        self::assertSame(['chat:read'], $this->devices()->poll($grant->deviceCode, null, 'chat')->token['scopes'] ?? null);

        // Confirming adds nothing the list left out, and only a denied family needs it.
        [$grant, $request] = $this->started(['chat', 'vault']);
        $this->devices()->approve($request, $this->user, null, ['chat'], ['vault']);
        self::assertSame('access_denied', $this->devices()->poll($grant->deviceCode, null, 'vault')->error);
        self::assertTrue($this->devices()->needsConfirmation('vault'));
        self::assertFalse($this->devices()->needsConfirmation('chat'));
        self::assertFalse($this->devices()->needsConfirmation('nope'));

        // Confirmed: granted, alone (with no list) and among others.
        [$grant, $request] = $this->started(['vault']);
        $this->devices()->approve($request, $this->user, null, null, ['vault']);
        self::assertSame('vault', $this->devices()->poll($grant->deviceCode)->token['scopeFamily'] ?? null);
        [$grant, $request] = $this->started(['chat', 'vault']);
        $this->devices()->approve($request, $this->user, null, ['chat', 'vault'], ['vault']);
        self::assertSame('vault', $this->devices()->poll($grant->deviceCode, null, 'vault')->token['scopeFamily'] ?? null);
    }

    /** The person lost the family, or the family became one to confirm, between the page and the click: a clear answer. */
    public function testWhatChangedSinceThePageWasShownIsToldClearly(): void
    {
        $page                  = $this->openApproval($this->code(['family' => 'vault', 'scopes' => ['vault:read']]));
        $this->hook()->refused = 'vault';
        $this->submitTicked($page);
        self::assertSelectorTextContains('body', 'Your account cannot use this part of the app');
        $this->hook()->refused = null;

        $this->families()->vault = DeviceFamilyExchange::Allowed;
        $page                    = $this->openApproval($this->code(['family' => 'vault', 'scopes' => ['vault:read']]));
        self::assertSelectorNotExists('input[name="families[]"]');
        // The host answers while the approval is being decided, and the setting changes at that moment.
        $this->hook()->once = function (): void {
            $this->families()->vault = DeviceFamilyExchange::Denied;
        };
        $this->client->submit($page->filter('[data-testid="time-track-device-approve"]')->form());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Nothing was ticked');
        self::assertSame([], $this->minter()->requests);
    }

    /**
     * ZOD-v-L1 (2.14.0) (a): several families, the vault `allowed` (or `limited`) when the page was shown, so its box was
     * ticked beforehand; the host sets `denied`; the person sends the page untouched. Nothing is decided: the page is shown
     * again, the vault's box unticked, and sending that one connects chat only.
     */
    #[DataProvider('shownAs')]
    public function testABoxTickedBeforeTheFamilyBecameDeniedConfirmsNothing(DeviceFamilyExchange $shown): void
    {
        $this->families()->vault = $shown;
        $grant                   = $this->code(['families' => [['family' => 'chat', 'scopes' => ['chat:read']], ['family' => 'vault', 'scopes' => ['vault:read']]]]);
        $page                    = $this->openApproval($grant);
        self::assertSelectorCount(2, 'input[name="families[]"][checked]');
        self::assertSame('', $page->filter('input[type="hidden"][name="confirmations"]')->attr('value') ?? '');

        $this->families()->vault = DeviceFamilyExchange::Denied;
        $again                   = $this->client->submit($page->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no form'));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="time-track-device-families"]');
        self::assertSelectorCount(1, 'input[name="families[]"][checked]');
        self::assertSelectorNotExists('input[name="families[]"][value="vault"][checked]');
        self::assertSame('vault', $again->filter('input[name="confirmations"]')->attr('value'));
        self::assertSame([], $this->minter()->requests, 'nothing decided');
        self::assertSame([], $this->audit);

        $this->client->submit($again->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no form'));
        self::assertSelectorTextContains('body', 'The device is connected');
        self::assertSame(['chat:read'], $this->token($grant)['scopes'] ?? null);
        self::assertSame(['vault::' . DeviceAuthorizationRefusedException::NOTHING_SELECTED], $this->audit);
    }

    /**
     * @return iterable<string, array{DeviceFamilyExchange}>
     */
    public static function shownAs(): iterable
    {
        yield 'allowed' => [DeviceFamilyExchange::Allowed];
        yield 'limited' => [DeviceFamilyExchange::Limited];
    }

    /**
     * ZOD-v-L1 (2.14.0) (b): one family, `denied` when the page was shown, so it had its own box; the host sets `allowed`;
     * the person approves with the box left empty. Nothing is decided: the page of now has no box, and its Approve connects.
     */
    public function testAnEmptyBoxOfAFamilyThatNoLongerNeedsOneApprovesNothing(): void
    {
        $grant = $this->code(['family' => 'vault', 'scopes' => ['vault:read']]);
        $page  = $this->openApproval($grant);
        self::assertSame('vault', $page->filter('input[name="confirmations"]')->attr('value'));

        $this->families()->vault = DeviceFamilyExchange::Allowed;
        $again                   = $this->client->submit($page->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no form'));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="time-track-device-confirm"]');
        self::assertSelectorNotExists('input[name="families[]"]');
        self::assertSame([], $this->minter()->requests, 'nothing decided');
        self::assertSame([], $this->audit);
        self::assertSame('authorization_pending', $this->token($grant)['error'] ?? null);

        $this->client->submit($again->filter('[data-testid="time-track-device-approve"]')->form());
        self::assertSelectorTextContains('body', 'The device is connected');
        self::assertSame(['vault:read'], $this->token($grant)['scopes'] ?? null);
    }

    /**
     * ZOD-v-L1 (2.14.0): a form without the list (a page shown before 2.14.0) is shown again when a family needs a
     * confirmation now, and decides as before when none does; a list that differs is shown again, one that is not text
     * is a forged form (403).
     */
    public function testAFormWithoutTheListOrWithAForgedOne(): void
    {
        foreach ([[DeviceFamilyExchange::Denied, null, 200], [DeviceFamilyExchange::Allowed, 'vault', 200], [DeviceFamilyExchange::Allowed, ['x'], 403]] as [$now, $list, $status]) {
            $this->families()->vault = DeviceFamilyExchange::Allowed;
            $grant                   = $this->code(['families' => [['family' => 'chat', 'scopes' => ['chat:read']], ['family' => 'vault', 'scopes' => ['vault:read']]]]);
            $form                    = ($this->openApproval($grant)->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no form'));
            $values                  = $form->getPhpValues();
            unset($values['confirmations']);
            if ($list !== null) {
                $values['confirmations'] = $list;
            }
            $this->families()->vault = $now;
            $this->client->request('POST', $form->getUri(), $values);
            self::assertResponseStatusCodeSame($status, 'shown again, or refused as a forged form');
            if ($status === 200) {
                self::assertSelectorExists('[data-testid="time-track-device-families"]');
            }
            self::assertSame([], $this->minter()->requests, 'nothing decided');
        }

        // No family to confirm, no list: as in 2.13.0.
        $this->families()->vault = DeviceFamilyExchange::Allowed;
        $grant                   = $this->code(['families' => [['family' => 'chat', 'scopes' => ['chat:read']], ['family' => 'vault', 'scopes' => ['vault:read']]]]);
        $form                    = ($this->openApproval($grant)->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no form'));
        $values                  = $form->getPhpValues();
        unset($values['confirmations']);
        $this->client->request('POST', $form->getUri(), $values);
        self::assertSelectorTextContains('body', 'The device is connected');
        self::assertSame(['vault:read'], $this->api('POST', '/api/time-track/v1/device/token', ['deviceCode' => $grant['deviceCode'] ?? null, 'scopeFamily' => 'vault'])['scopes'] ?? null);
    }

    /**
     * ZPF-I1 (2.14.0): approve() compares the families the page showed as needing a confirmation under the request's
     * lock; a difference decides nothing and leaves the request pending. In any order; null compares nothing.
     */
    public function testApproveComparesTheShownConfirmationsUnderTheLock(): void
    {
        [$grant, $request] = $this->started(['chat', 'vault']);
        self::assertSame(['vault'], $this->devices()->confirmationsOf($request));
        foreach ([[], ['chat', 'vault'], ['vault', 'vault']] as $shown) {
            try {
                $this->devices()->approve($request, $this->user, null, ['chat', 'vault'], ['vault'], $shown);
                self::fail('decided');
            } catch (DeviceConfirmationsChangedException) {
            }
        }
        self::assertSame([], $this->minter()->requests);
        self::assertSame([], $this->audit);
        self::assertSame('authorization_pending', $this->devices()->poll($grant->deviceCode, null, 'chat')->error);

        $this->families()->vault = DeviceFamilyExchange::Allowed;
        self::assertSame([], $this->devices()->confirmationsOf($request));
        $this->families()->vault = DeviceFamilyExchange::Denied;
        $this->devices()->approve($request, $this->user, null, ['vault', 'chat'], ['vault'], ['vault']);
        self::assertSame('vault', $this->devices()->poll($grant->deviceCode, null, 'vault')->token['scopeFamily'] ?? null);
    }

    /** ZPF-I1 (2.14.0): the setting changes after the page's own check, before the lock: the page is shown again. */
    public function testTheSettingChangingAfterThePagesCheckIsCaughtUnderTheLock(): void
    {
        $grant                   = $this->code(['families' => [['family' => 'chat', 'scopes' => ['chat:read']], ['family' => 'vault', 'scopes' => ['vault:read']]]]);
        $this->families()->vault = DeviceFamilyExchange::Allowed;
        $page                    = $this->openApproval($grant);
        // The first read of the families inside the request's unit: the page's own check is behind.
        $connection               = $this->bundleEntityManager()->getConnection();
        $this->families()->onRead = function () use ($connection): void {
            if ($connection->isTransactionActive()) {
                $this->families()->vault  = DeviceFamilyExchange::Denied;
                $this->families()->onRead = null;
            }
        };
        $this->client->submit($page->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no form'));
        $this->families()->onRead = null;
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="time-track-device-families"]');
        self::assertSelectorNotExists('input[name="families[]"][value="vault"][checked]');
        self::assertSame([], $this->minter()->requests, 'nothing decided');
    }

    /** ZPF-I6 (2.14.0): another person can neither deny nor approve a request linked to someone else's device; it stays for its owner. */
    public function testAnotherPersonCannotDenyALinkedRequest(): void
    {
        $this->login();
        [$grant, $request] = $this->started(['chat'], $this->linkOf('time'));
        $other             = $this->createUser('other@example.com');
        foreach ([null, DeviceAuthorizationRefusedException::NOTHING_SELECTED] as $reason) {
            try {
                $this->devices()->deny($request, $other, null, $reason);
                self::fail('denied');
            } catch (DeviceAuthorizationRefusedException $refused) {
                self::assertSame(DeviceAuthorizationRefusedException::LINK_MISMATCH, $refused->reason);
            }
        }
        self::assertFalse($this->devices()->denyNotGranted($request, $other));
        self::assertSame([], $this->audit);
        self::assertSame('authorization_pending', $this->devices()->poll($grant->deviceCode)->error);

        // Nor approve it: refused and audited as before, but the request is not denied (up to 2.13.0 it was).
        try {
            $this->devices()->approve($request, $other, null, ['chat']);
            self::fail('approved');
        } catch (DeviceAuthorizationRefusedException $refused) {
            self::assertSame(DeviceAuthorizationRefusedException::LINK_MISMATCH, $refused->reason);
        }
        self::assertSame(['chat::' . DeviceAuthorizationRefusedException::LINK_MISMATCH], $this->audit);
        self::assertSame([], $this->minter()->requests);
        $this->clearEntityManagers();
        self::assertSame(DeviceAuthorizationStatus::Pending, $this->request($grant)->getStatus(), 'still pending for its owner');

        $this->devices()->deny($this->request($grant), $this->user);
        self::assertSame('access_denied', $this->devices()->poll($grant->deviceCode)->error);
    }

    /**
     * ZOD-v-I5 (2.14.0): an Approve that finds the device ended removes the request, so a second Approve is not audited
     * again; the link to another person's token is refused before the device is looked at.
     */
    public function testAnApprovalOfARequestWhoseDeviceEndedRemovesIt(): void
    {
        $this->login();
        [$grant, $request] = $this->started(['vault'], $this->linkOf('time'));
        $this->revokeDevice();
        $this->audit = [];
        try {
            $this->devices()->approve($request, $this->user, null, null, ['vault']);
            self::fail('approved');
        } catch (DeviceAuthorizationNotPendingException) {
        }
        self::assertSame(['vault::' . DeviceAuthorizationService::DEVICE_ENDED], $this->audit);
        self::assertSame(0, $this->requests(), 'removed at once');
        try {
            $this->devices()->approve($request, $this->user, null, null, ['vault']);
            self::fail('approved');
        } catch (DeviceAuthorizationNotPendingException) {
        }
        self::assertSame(['vault::' . DeviceAuthorizationService::DEVICE_ENDED], $this->audit, 'audited once');
        self::assertSame('expired_token', $this->devices()->poll($grant->deviceCode)->error);

        // Another person, on a request linked to a device that ended: the link is refused first.
        $this->login();
        [, $request] = $this->started(['vault'], $this->linkOf('time'));
        $this->revokeDevice();
        $this->audit = [];
        try {
            $this->devices()->approve($request, $this->createUser('other@example.com'), null, null, ['vault']);
            self::fail('approved');
        } catch (DeviceAuthorizationRefusedException $refused) {
            self::assertSame(DeviceAuthorizationRefusedException::LINK_MISMATCH, $refused->reason);
        }
        self::assertSame(['vault::' . DeviceAuthorizationRefusedException::LINK_MISMATCH], $this->audit);
    }

    /** ZOD-v-I2 (2.14.0): a name stored by an older version reaches the minter and the token row cleaned. */
    public function testAStoredNameIsCleanedBeforeTheMinterAndTheTokenRow(): void
    {
        foreach ([['vault'], ['chat', 'vault']] as $families) {
            [$grant] = $this->started($families);
            $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_device_codes SET client_name = ?', ["Lap\u{202E}top\u{3164}\u{2800} "]);
            $this->clearEntityManagers();
            $this->minter()->reset();
            $this->devices()->approve($this->request($grant), $this->user, null, $families, ['vault']);
            self::assertSame(array_fill(0, count($families), 'Laptop'), array_map(static fn (DeviceCredentialRequest $asked): string => $asked->clientName, $this->minter()->requests));
            self::assertSame('vault', $this->devices()->poll($grant->deviceCode, null, 'vault')->token['scopeFamily'] ?? null);
            self::assertSame('Laptop', $this->tokens('vault')[0]->getClientName());
            $this->entityManager()->getConnection()->executeStatement('DELETE FROM time_track_client_tokens');
        }
    }

    /** ZOD-L1: the person revoked the device; the request it had linked can be neither approved nor fetched. */
    public function testARequestDoesNotOutliveTheDeviceThatLinkedIt(): void
    {
        $time    = $this->login();
        $pending = $this->code(['family' => 'vault', 'scopes' => ['vault:read']], $time);
        $page    = $this->openApproval($pending);
        $this->revokeDevice();
        $this->submitTicked($page);
        self::assertSelectorTextContains('body', 'This request expired or was already decided.');
        self::assertSame([], $this->minter()->requests);
        self::assertSame(['vault::' . DeviceAuthorizationService::DEVICE_ENDED], $this->audit);
        self::assertSame('expired_token', $this->token($pending)['error'] ?? null, 'as an expired request');
        self::assertSame(0, $this->requests());

        // Approved first, revoked before the device fetched its token.
        foreach ([['vault'], ['chat', 'vault']] as $families) {
            $this->audit = [];
            $this->login();
            [$grant, $request] = $this->started($families, $this->linkOf('time'));
            $this->devices()->approve($request, $this->user, null, $families, ['vault']);
            $this->minter()->revoked = [];
            $this->revokeDevice();
            self::assertSame('expired_token', $this->devices()->poll($grant->deviceCode, null, 'vault')->error);
            self::assertSame($families, array_map(static fn (array $revoked): string => $revoked[1], $this->minter()->revoked), 'the credentials minted for it are revoked');
            self::assertCount(count($families), array_filter($this->audit, static fn (string $line): bool => str_ends_with($line, ':' . DeviceAuthorizationService::DEVICE_ENDED)));
            self::assertSame([], $this->tokens('vault'));
            self::assertSame(0, $this->requests());
        }
    }

    /**
     * ZOD-L1: the revocation commits after the poll's first check: the session is read again, locked, before the token.
     *
     * @param non-empty-list<string> $families
     */
    #[DataProvider('oneOrMore')]
    public function testADeviceRevokedDuringThePollGetsNoToken(array $families): void
    {
        $this->login();
        [$grant, $request] = $this->started($families, $this->linkOf('time'));
        $this->devices()->approve($request, $this->user, null, $families, ['vault']);
        $this->bundleEntityManager()->clear();
        $this->hook()->once = function (): void {
            $this->entityManager()->getConnection()->executeStatement('DELETE FROM time_track_client_tokens');
        };
        self::assertSame('expired_token', $this->devices()->poll($grant->deviceCode, null, 'vault')->error);
        self::assertSame([], $this->tokens('vault'));
        self::assertSame($families, array_map(static fn (array $revoked): string => $revoked[1], $this->minter()->revoked));
        self::assertSame(0, $this->requests());
        self::assertSame('expired_token', $this->devices()->poll($grant->deviceCode, null, 'vault')->error);
    }

    /**
     * @return iterable<string, array{non-empty-list<string>}>
     */
    public static function oneOrMore(): iterable
    {
        yield 'one family' => [['vault']];
        yield 'several families' => [['chat', 'vault']];
    }

    /**
     * 2.13.0 (MariaDB 11.6.2+, `innodb_snapshot_isolation=ON`: the session's lock that waited for a revocation fails with
     * error 1020): a transient failure of the poll is replayed once, in a fresh transaction, outside the caller's
     * transaction only; a failed attempt commits nothing, so the request stays approved.
     *
     * @param non-empty-list<string> $families
     */
    #[DataProvider('oneOrMore')]
    public function testATransientPollFailureIsReplayedOnceOutsideTheCallersTransaction(array $families): void
    {
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $store   = new RecordingCredentialClientTokenStore($doctrine);
        $devices = ServiceCopy::with($this->devices(), ['tokens' => $store]);
        $this->login();
        $link = $this->linkOf('time');

        // Fails once: the replay issues the token.
        [$grant, $request] = $this->started($families, $link);
        $devices->approve($request, $this->user, null, $families, ['vault']);
        [$store->calls, $store->failUnits] = [[], 1];
        self::assertSame('vault', $devices->poll($grant->deviceCode, null, 'vault')->token['scopeFamily'] ?? null);
        self::assertSame(['inTransaction', 'inTransaction'], $store->calls);
        self::assertCount(1, $this->tokens('vault'));

        // Fails on both attempts: the failure reaches the caller, the request stays approved for the next poll.
        $connection        = $this->bundleEntityManager()->getConnection();
        [$grant, $request] = $this->started($families, $link);
        $devices->approve($request, $this->user, null, $families, ['vault']);
        [$store->calls, $store->failUnits] = [[], 5];
        $this->assertTransient(static fn (): DevicePollResult => $devices->poll($grant->deviceCode, null, 'vault'));
        self::assertCount(DeviceAuthorizationService::POLL_ATTEMPTS, $store->calls);
        self::assertCount(1, $this->tokens('vault'), 'nothing committed');

        // Inside the caller's transaction: rethrown at once, nothing replayed.
        [$store->calls, $store->failUnits] = [[], 1];
        $connection->beginTransaction();
        try {
            $this->assertTransient(static fn (): DevicePollResult => $devices->poll($grant->deviceCode, null, 'vault'));
        } finally {
            $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the host's transaction)
        }
        self::assertSame(['inTransaction'], $store->calls);
        $this->clearEntityManagers();
        self::assertSame('vault', $devices->poll($grant->deviceCode, null, 'vault')->token['scopeFamily'] ?? null, 'the device polls again');
        self::assertCount(2, $this->tokens('vault'));
    }

    /**
     * @param callable(): DevicePollResult $poll
     */
    private function assertTransient(callable $poll): void
    {
        try {
            $poll();
            self::fail('a transient failure');
        } catch (TransientStorageFailure) {
        }
    }

    /** ZOD-L1: an expired session and the update credential are no live session; another family's session is one. */
    public function testWhichSessionKeepsTheRequestAlive(): void
    {
        $connection = $this->entityManager()->getConnection();
        $this->login();
        $link = $this->linkOf('time');
        foreach ([
            ['UPDATE time_track_client_tokens SET expires_at = ?', (new DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')],
            ['UPDATE time_track_client_tokens SET scope_family = ?', DesktopUpdateCredentials::FAMILY],
        ] as [$sql, $value]) {
            [$grant, $request] = $this->started(['vault'], $link);
            $connection->executeStatement($sql, [$value]);
            $this->clearEntityManagers();
            try {
                $this->devices()->approve($this->request($grant), $this->user, null, null, ['vault']);
                self::fail('approved');
            } catch (DeviceAuthorizationNotPendingException) {
                self::assertSame('expired_token', $this->devices()->poll($grant->deviceCode)->error);
            }
            // A token store that cannot list a device's sessions is not asked: as up to 2.12.
            [, $request] = $this->started(['vault'], $link);
            ServiceCopy::with($this->devices(), ['tokens' => new InMemoryClientTokenRepository()])->approve($request, $this->user, null, null, ['vault']);
            $connection->executeStatement('UPDATE time_track_client_tokens SET expires_at = ?', [(new DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s')]);
        }

        $connection->executeStatement('UPDATE time_track_client_tokens SET scope_family = ?', ['chat']);
        $this->clearEntityManagers();
        [$grant, $request] = $this->started(['vault'], $link);
        $this->devices()->approve($request, $this->user, null, null, ['vault']);
        self::assertSame('vault', $this->devices()->poll($grant->deviceCode)->token['scopeFamily'] ?? null);
    }

    /** ZOD-L1: a first sign-in, and a host's browser sign-in that names its own device key, have no session to ask for. */
    public function testADeviceThatNeverHadASessionStillConnects(): void
    {
        foreach ([null, 'browser-sign-in'] as $deviceKey) {
            foreach ([['chat'], ['time', 'chat']] as $families) {
                $grant = $this->devices()->startFamilies(ClientType::Desktop, 'Laptop', $this->asked($families), null, $deviceKey);
                $this->devices()->approve($this->request($grant), $this->user, null, $families);
                foreach ($families as $family) {
                    self::assertSame($family, $this->devices()->poll($grant->deviceCode, null, $family)->token['scopeFamily'] ?? null);
                }
            }
        }
    }

    /** ZOD-L2: the exchange waited for the time token's lock; meanwhile the host changed the setting. */
    public function testTheExchangeObeysTheSettingReadUnderItsLock(): void
    {
        /** @var CacheItemPoolInterface $pool */
        $pool  = self::getContainer()->get('cache.time_track_test');
        $time  = new MockClock('2026-12-21 10:00:01 UTC');
        $clock = new HookClock($time);
        self::getContainer()->set(ClientApiRateLimiter::class, new ClientApiRateLimiter($pool, $clock));
        $this->login();
        $exchange = self::getContainer()->get(DeviceFamilyExchangeService::class);
        self::assertInstanceOf(DeviceFamilyExchangeService::class, $exchange);

        foreach ([
            [DeviceFamilyExchange::Denied, ['family' => 'vault', 'refused' => 'approval_required'], []],
            [DeviceFamilyExchange::Limited, null, [['vault:read']]],
        ] as [$setting, $refused, $scopes]) {
            $this->families()->vault = DeviceFamilyExchange::Allowed;
            // The service reads the time twice: the rate limit before the lock, the replay claim under it.
            $locked = false;
            $clock->arm([2 => function () use ($setting, &$locked): void {
                $locked                  = $this->bundleEntityManager()->getConnection()->isTransactionActive();
                $this->families()->vault = $setting;
            }]);
            $answers = $exchange->exchange($this->tokens('time')[0], $this->user, ['vault', 'chat'], null);
            self::assertTrue($locked, 'the setting changed inside the unit');
            if ($refused !== null) {
                self::assertSame($refused, $answers[0]);
            }
            self::assertArrayHasKey('accessToken', $answers[1]);
            self::assertSame($scopes, array_map(static fn (ClientToken $row): array => $row->getScopeValues(), $this->tokens('vault')));
            $time->sleep(6);
        }
    }

    /** ZOD-L3: the name is stored without what hides or reorders text, and shown in quotes it cannot end. */
    public function testTheRequestersNameIsShownAsItsOwnClaim(): void
    {
        $name = "Laptop\u{202E}\u{2028}\" (your computer, already approved). \u{200B}Press Approve";
        foreach ([['family' => 'vault', 'scopes' => ['vault:read']], ['family' => 'chat', 'scopes' => ['chat:read']], [], ['families' => [['family' => 'time'], ['family' => 'chat', 'scopes' => ['chat:read']]]]] as $asked) {
            $grant = $this->code($asked, null, $name);
            self::assertSame('Laptop " (your computer, already approved). Press Approve', $this->requestOf($grant)->getClientName());
            self::assertStringContainsString('An app that calls itself "Laptop \' (your computer, already approved). Press Approve" ', $this->openApproval($grant)->filter('body')->text());
        }
        self::assertSame('desktop', $this->requestOf($this->code([], null, "\u{200B}\u{202E}"))->getClientName());
    }

    /**
     * @param array<string, mixed> $asked
     *
     * @return array<mixed>
     */
    private function code(array $asked, ?string $linkToken = null, string $name = 'Laptop'): array
    {
        $grant = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => $name] + $asked, $linkToken);
        self::assertResponseIsSuccessful();
        self::assertIsArray($grant);

        return $grant;
    }

    /**
     * @param array<mixed> $grant
     *
     * @return array<mixed>
     */
    private function token(array $grant): array
    {
        return $this->api('POST', '/api/time-track/v1/device/token', ['deviceCode' => $grant['deviceCode'] ?? null]) ?? [];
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

    private function submitTicked(Crawler $page): void
    {
        $form = $page->filter('input[name="families[]"]')->closest('form')?->form() ?? self::fail('no families form');
        $this->client->request('POST', $form->getUri(), ['families' => ['vault']] + $form->getPhpValues());
        self::assertResponseIsSuccessful();
    }

    /**
     * @param non-empty-list<string> $families
     *
     * @return array{0: DeviceCodeGrant, 1: DeviceAuthorization}
     */
    private function started(array $families, ?string $linkedDevice = null): array
    {
        $grant = $this->devices()->startFamilies(ClientType::Desktop, 'Laptop', $this->asked($families), null, $linkedDevice, $linkedDevice === null ? null : (string) $this->user->getId());

        return [$grant, $this->request($grant)];
    }

    /**
     * @param non-empty-list<string> $families
     *
     * @return non-empty-list<DeviceScopeRequest>
     */
    private function asked(array $families): array
    {
        return array_map(static fn (string $family): DeviceScopeRequest => new DeviceScopeRequest($family, [['time' => 'timer:read', 'chat' => 'chat:read', 'vault' => 'vault:read'][$family] ?? '']), $families);
    }

    private function request(DeviceCodeGrant $grant): DeviceAuthorization
    {
        return $this->requestOf(['deviceCode' => $grant->deviceCode]);
    }

    /**
     * @param array<mixed> $grant
     */
    private function requestOf(array $grant): DeviceAuthorization
    {
        self::assertIsString($grant['deviceCode'] ?? null);
        $request = $this->bundleEntityManager()->getRepository(DeviceAuthorization::class)->findOneBy(['deviceCodeHash' => DeviceAuthorizationService::hash($grant['deviceCode'])]);
        self::assertInstanceOf(DeviceAuthorization::class, $request);

        return $request;
    }

    private function requests(): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_device_codes');
    }

    /**
     * @return list<ClientToken>
     */
    private function tokens(string $family): array
    {
        $this->clearEntityManagers();

        return array_values($this->bundleEntityManager()->getRepository(ClientToken::class)->findBy(['scopeFamily' => $family]));
    }

    private function linkOf(string $family): string
    {
        $token = $this->tokens($family)[0] ?? self::fail('no session');

        return $token->getDeviceKey() ?? $token->getId();
    }

    /** The person ends the device in their account page: its time session, and with it every other one. */
    private function revokeDevice(): void
    {
        $revoker = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);
        self::assertTrue($revoker->revokeById($this->tokens('time')[0]->getId(), $this->user)->isRevoked());
        $this->clearEntityManagers();
    }

    private function devices(): DeviceAuthorizationService
    {
        $devices = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);

        return $devices;
    }

    private function families(): ChangingScopeFamilies
    {
        $families = self::getContainer()->get(ChangingScopeFamilies::class);
        self::assertInstanceOf(ChangingScopeFamilies::class, $families);

        return $families;
    }

    private function hook(): HookCapabilities
    {
        $hook = self::getContainer()->get(HookCapabilities::class);
        self::assertInstanceOf(HookCapabilities::class, $hook);

        return $hook;
    }

    private function minter(): ExchangeCredentialMinter
    {
        $minter = self::getContainer()->get(ExchangeCredentialMinter::class);
        self::assertInstanceOf(ExchangeCredentialMinter::class, $minter);

        return $minter;
    }
}
