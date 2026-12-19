<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use LogicException;
use Nowo\TimeTrackBundle\Client\AllowAllUpdateCredentialState;
use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientCredentialStateInterface;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentialIssuerInterface;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Client\UpdateCredentialStateInterface;
use Nowo\TimeTrackBundle\Dto\ClientUpdaterAccess;
use Nowo\TimeTrackBundle\Dto\IssuedUpdateCredential;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientSessionRevocation;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Query\ClientSessionView;
use Nowo\TimeTrackBundle\Query\ConnectedClientDevicesQueryInterface;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryClientTokenRepository;
use Nowo\TimeTrackBundle\Tests\Support\PlainDeviceClientTokenStore;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Nowo\TimeTrackBundle\Tests\Support\SwitchableUserChecker;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function abs;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function get_object_vars;
use function hash;
use function json_encode;
use function strlen;

/**
 * Since 2.12.0: the per-device desktop update credential. A desktop sign-in (`POST login`, `POST device/token`) returns
 * it once next to the session token (never tied to the sign-in's host credential); it opens the host's updater route ({@see ClientApiGuard::authenticateUpdater()})
 * and nothing else (every other endpoint 401); it survives sign-out; it ends with the device, the account, revoke-all,
 * the device list and its own revoke route; each sign-in rotates it; both rate limits apply. Device token exchange on
 * (the device cascade); {@see DesktopUpdateCredentialOffTest} covers the feature off and the revoker without it.
 */
final class DesktopUpdateCredentialClientApiTest extends FunctionalTestCase
{
    private const IP = '203.0.113.7';

    /** @var list<ClientApiEvent> */
    private array $events = [];

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'device_flow'       => ['enabled' => true, 'exchange' => ['enabled' => true], 'scope_families' => ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations']]]],
                'credential_issuer' => ExchangeCredentialMinter::class,
                'update_credential' => ['enabled' => true, 'max_per_user' => 2, 'ttl' => 86_400, 'rate_limit' => ['per_credential' => 4, 'per_ip' => 8, 'window_seconds' => 3600]],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeRateLimitClock();
        $minter = self::getContainer()->get(ExchangeCredentialMinter::class);
        self::assertInstanceOf(ExchangeCredentialMinter::class, $minter);
        $minter->reset();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(TimeTrackEvents::CLIENT_API, function (ClientApiEvent $event): void {
            $this->events[] = $event;
        });
    }

    public function testADesktopSignInReturnsItOnceAndStoresOnlyItsHash(): void
    {
        $body               = $this->signIn();
        [$session, $update] = [$this->string($body, 'token'), $this->updateCredential($body)];

        self::assertStringStartsWith(DesktopUpdateCredentials::PREFIX, $update['token']);
        self::assertSame(47, strlen($update['token']));
        self::assertSame(['token', 'expiresAt', 'scopes', 'scopeFamily', 'update_credential', 'update_credential_expires_at'], array_keys($body));
        $expires = new DateTimeImmutable($update['expiresAt']);
        self::assertLessThan(120, abs($expires->getTimestamp() - (new DateTimeImmutable('+1 day'))->getTimestamp()), 'the configured ttl');

        $row     = $this->row(DesktopUpdateCredentials::FAMILY);
        $timeRow = $this->row('time');
        self::assertSame(hash('sha256', $update['token']), $row->getTokenHash(), 'only the hash is stored');
        self::assertSame($timeRow->getId(), $row->getDeviceKey(), 'a password login stands for its own device');
        self::assertSame(ClientType::Desktop, $row->getClientType());
        self::assertSame([], $row->getScopeValues());
        self::assertSame($timeRow->getCredentialId(), $row->getCredentialId());
        self::assertNotSame($session, $update['token']);

        $issued = $this->audits(ClientApiAuditAction::TokenIssued);
        self::assertSame(['time', DesktopUpdateCredentials::FAMILY], array_map(static fn (ClientApiEvent $e): ?string => $e->scopeFamily, $issued));
        foreach ($this->events as $event) {
            $json = (string) json_encode($event->toArray());
            self::assertStringNotContainsString($update['token'], $json, 'never the credential in the audit');
            self::assertStringNotContainsString($row->getTokenHash(), $json, 'never its hash either');
        }
    }

    public function testOtherClientsGetNone(): void
    {
        $body = $this->api('POST', '/api/time-track/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'extension']);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertArrayNotHasKey('update_credential', $body);
        self::assertSame(0, $this->rows(DesktopUpdateCredentials::FAMILY));
    }

    public function testItOpensTheUpdaterRouteOnlyAndReturnsNoPersonalData(): void
    {
        $update = $this->updateCredential($this->signIn())['token'];

        $access = $this->updater($update);
        self::assertInstanceOf(ClientUpdaterAccess::class, $access);
        self::assertTrue($access->isUpdateCredential());
        self::assertSame(ClientType::Desktop, $access->clientType);
        self::assertSame(['via' => ClientUpdaterAccess::VIA_UPDATE_CREDENTIAL, 'clientType' => ClientType::Desktop], get_object_vars($access), 'no personal data');
        self::assertNotNull($this->row(DesktopUpdateCredentials::FAMILY)->getLastUsedAt(), 'the device list shows when it was used');

        foreach ([
            ['GET', '/api/time-track/me'],
            ['GET', '/api/time-track/v1/me'],
            ['GET', '/api/time-track/v1/me/capabilities'],
            ['GET', '/api/time-track/v1/timer'],
            ['GET', '/api/time-track/v1/tasks'],
            ['GET', '/api/time-track/v1/entries'],
            ['POST', '/api/time-track/v1/timer/start'],
            ['POST', '/api/time-track/v1/device/exchange'],
            ['POST', '/api/time-track/v1/device/code'],
        ] as [$method, $uri]) {
            $body = $this->api($method, $uri, $method === 'POST' ? ['taskId' => 'task-1', 'clientType' => 'desktop'] : null, $update);
            self::assertResponseStatusCodeSame(401, $method . ' ' . $uri);
            self::assertSame('invalid_token', $body['error'] ?? null, $method . ' ' . $uri);
        }

        $this->api('POST', '/api/time-track/v1/logout', null, $update);
        self::assertResponseStatusCodeSame(204);
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($update), 'a sign-out with it revokes nothing');
    }

    public function testASessionTokenStillOpensTheUpdaterRoute(): void
    {
        $session = $this->string($this->signIn(), 'token');

        $access = $this->updater($session);
        self::assertInstanceOf(ClientUpdaterAccess::class, $access);
        self::assertSame(['via' => ClientUpdaterAccess::VIA_SESSION, 'clientType' => ClientType::Desktop], get_object_vars($access));
        self::assertFalse($access->isUpdateCredential());

        $this->assertUnauthorized($this->updater(null));
        $this->assertUnauthorized($this->updater('not-a-token'));
        $this->assertUnauthorized($this->updater(DesktopUpdateCredentials::PREFIX . 'unknown'));
    }

    public function testSignOutKeepsItAndEndsTheSessionOnly(): void
    {
        $body               = $this->signIn();
        [$session, $update] = [$this->string($body, 'token'), $this->updateCredential($body)['token']];

        $this->api('POST', '/api/time-track/v1/logout', null, $session);
        self::assertResponseStatusCodeSame(204);
        $this->api('GET', '/api/time-track/v1/me', null, $session);
        self::assertResponseStatusCodeSame(401);
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($update), 'signed out, still updating');

        // The device list still shows the device by its update credential, which the person may remove.
        $devices = $this->devices()->devicesOf((string) $this->user->getId());
        self::assertCount(1, $devices);
        self::assertSame([DesktopUpdateCredentials::FAMILY], $devices[0]->scopeFamilies);
        $view = $devices[0]->sessionsOf(DesktopUpdateCredentials::FAMILY)[0];
        self::assertNotNull($view->lastUsedAt);
        self::assertSame(ClientSessionRevocation::Revoked, $this->revoker()->revokeById($view->id, $this->user));
        $this->assertUnauthorized($this->updater($update));
        self::assertSame([], $this->devices()->devicesOf((string) $this->user->getId()));
    }

    public function testEachSignInRotatesThePresentedCredential(): void
    {
        $first  = $this->updateCredential($this->signIn())['token'];
        $second = $this->updateCredential($this->signIn(['update_credential' => $first]))['token'];

        $this->assertUnauthorized($this->updater($first));
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($second));
        self::assertSame(1, $this->rows(DesktopUpdateCredentials::FAMILY));
        self::assertSame([DesktopUpdateCredentials::REASON_ROTATED], array_map(static fn (ClientApiEvent $e): ?string => $e->reason, $this->audits(ClientApiAuditAction::TokenRevoked)));

        // Someone else's credential presented at a sign-in is left alone; a session token or junk is ignored.
        $this->createUser('other@example.com');
        $this->signIn(['update_credential' => $second], 'other@example.com');
        $this->signIn(['update_credential' => 'junk']);
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($second));
        self::assertSame(3, $this->rows(DesktopUpdateCredentials::FAMILY));
    }

    public function testTheDeviceFlowIssuesItAndRotatesItOnTheSameDevice(): void
    {
        $first = $this->deviceSignIn();
        self::assertSame('time', $first['scopeFamily'] ?? null);
        $firstUpdate = $this->updateCredential($first)['token'];
        $timeRow     = $this->row('time');
        self::assertSame($timeRow->getDeviceKey(), $this->row(DesktopUpdateCredentials::FAMILY)->getDeviceKey());
        self::assertSame('Laptop', $this->row(DesktopUpdateCredentials::FAMILY)->getClientName());

        // The device signs in again on the same device key (its Bearer token links the request): the old one is rotated
        // without the client presenting it.
        $second = $this->deviceSignIn($this->string($first, 'token'));
        $this->assertUnauthorized($this->updater($firstUpdate));
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($this->updateCredential($second)['token']));
        self::assertSame(1, $this->rows(DesktopUpdateCredentials::FAMILY));

        // The family exchange of a signed-in device is no sign-in: no field, nothing rotated (the client keeps its own).
        $exchange = $this->api('POST', '/api/time-track/v1/device/exchange', ['families' => ['chat']], $this->string($second, 'token'));
        self::assertResponseIsSuccessful();
        self::assertIsArray($exchange);
        self::assertArrayNotHasKey(DesktopUpdateCredentials::FIELD, $exchange);
        self::assertSame(1, $this->rows(DesktopUpdateCredentials::FAMILY));
    }

    public function testRevokingTheDevicesTimeSessionEndsIt(): void
    {
        $body   = $this->deviceSignIn();
        $update = $this->updateCredential($body)['token'];

        self::assertSame(ClientSessionRevocation::Revoked, $this->revoker()->revokeById($this->row('time')->getId(), $this->user));
        $this->assertUnauthorized($this->updater($update));
        self::assertSame(0, $this->rows(DesktopUpdateCredentials::FAMILY));
        $minter = self::getContainer()->get(ExchangeCredentialMinter::class);
        self::assertInstanceOf(ExchangeCredentialMinter::class, $minter);
        self::assertSame([], $minter->revoked, 'the time session\'s credential stays the host\'s to revoke');
        self::assertContains(DeviceSessionCascade::REASON_REVOKED, array_map(static fn (ClientApiEvent $e): ?string => $e->reason, $this->audits(ClientApiAuditAction::TokenRevoked)));
    }

    public function testSignOutWithTheOrphanRevokerKeepsItAndRevokesTheHostCredentialAsIfItWereNotThere(): void
    {
        $device = $this->deviceSignIn();
        $update = $this->updateCredential($device)['token'];
        $this->api('POST', '/api/time-track/v1/device/exchange', ['families' => ['chat']], $this->string($device, 'token'));
        self::assertResponseIsSuccessful();
        $chat   = (string) $this->row('chat')->getCredentialId();
        $tokens = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $tokens);
        self::assertSame(1, $tokens->countByCredentialId((string) $this->row('time')->getCredentialId()), 'the update row is no token using it');

        $this->api('POST', '/api/time-track/v1/logout', null, $this->string($device, 'token'));
        self::assertResponseStatusCodeSame(204);
        $minter = self::getContainer()->get(ExchangeCredentialMinter::class);
        self::assertInstanceOf(ExchangeCredentialMinter::class, $minter);
        self::assertSame([[$chat, 'chat']], $minter->revoked, 'the orphaned host credential is revoked as before');
        self::assertSame(0, $this->rows('time') + $this->rows('chat'));
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($update), 'signed out, still updating');
    }

    public function testAHostCredentialDroppedOrInactiveKeepsIt(): void
    {
        $body   = $this->signIn();
        $update = $this->updateCredential($body)['token'];
        $guard  = ServiceCopy::with($this->guard(), ['credentialState' => new class implements ClientCredentialStateInterface {
            public function isActive(ClientToken $token): bool
            {
                return false;
            }
        }]);

        $this->assertUnauthorized($guard->authenticateUpdater($this->updaterRequest($this->string($body, 'token'))), 'the session token is refused');
        self::assertInstanceOf(ClientUpdaterAccess::class, $guard->authenticateUpdater($this->updaterRequest($update)), 'the update credential is not');
    }

    public function testRevokingTheDevicesCredentialEndsIt(): void
    {
        $update     = $this->updateCredential($this->deviceSignIn())['token'];
        $credential = (string) $this->row('time')->getCredentialId();
        self::assertNotSame('', $credential);

        $this->revoker()->revokeByCredential($credential);
        $this->assertUnauthorized($this->updater($update));
        self::assertSame(0, $this->rows(DesktopUpdateCredentials::FAMILY));
    }

    public function testAPersonHoldsAtMostMaxPerUserAndTheOldestIsEvicted(): void
    {
        $first = $this->updateCredential($this->signIn())['token'];
        $this->issuedAt($first, '2026-01-01 00:00:00');
        $second = $this->updateCredential($this->signIn())['token'];
        $this->issuedAt($second, '2026-01-02 00:00:00');
        $this->createUser('other@example.com');
        $other = $this->updateCredential($this->signIn([], 'other@example.com'))['token'];
        $this->issuedAt($other, '2025-01-01 00:00:00');
        $third = $this->updateCredential($this->signIn())['token'];

        $this->assertUnauthorized($this->updater($first), 'the oldest beyond max_per_user');
        foreach ([$second, $third, $other] as $kept) {
            $passed = $this->updater($kept);
            self::assertInstanceOf(ClientUpdaterAccess::class, $passed);
        }
        self::assertSame(3, $this->rows(DesktopUpdateCredentials::FAMILY), 'per person');
        self::assertContains(DesktopUpdateCredentials::REASON_EVICTED, array_map(static fn (ClientApiEvent $e): ?string => $e->reason, $this->audits(ClientApiAuditAction::TokenRevoked)));

        $tokens = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $tokens);
        self::assertCount(2, $tokens->findUpdateCredentials((string) $this->user->getId()));
        self::assertSame([], $tokens->findUpdateCredentials(''));
        self::assertSame([], $tokens->findUpdateCredentials(' ' . $this->user->getId()), 'exact ids only');

        // A client that presents its credential rotates it instead: nothing else is evicted.
        $fourth = $this->updateCredential($this->signIn(['update_credential' => $third]))['token'];
        $passed = $this->updater($second);
        self::assertInstanceOf(ClientUpdaterAccess::class, $passed);
        $passed = $this->updater($fourth);
        self::assertInstanceOf(ClientUpdaterAccess::class, $passed);
    }

    public function testAHostOwnedDesktopSignInIssuesAndRotatesItThroughTheIssuer(): void
    {
        $issuer = self::getContainer()->get(DesktopUpdateCredentialIssuerInterface::class);
        self::assertInstanceOf(DesktopUpdateCredentialIssuerInterface::class, $issuer);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);

        // The host's own sign-in route issues the desktop's time session through the bundle, then asks the issuer.
        $first = $issuer->issueForSession($auth->issueToken($this->user, ClientType::Desktop, 'host-app-password-1')['token'], null, self::IP);
        self::assertInstanceOf(IssuedUpdateCredential::class, $first);
        self::assertStringStartsWith(DesktopUpdateCredentials::PREFIX, $first->credential);
        $answer = $first->addTo(['families' => ['time' => ['token' => 'x']]]);
        self::assertSame(['families', DesktopUpdateCredentials::FIELD, DesktopUpdateCredentials::FIELD . '_expires_at'], array_keys($answer));
        self::assertSame($first->expiresAt, $answer[DesktopUpdateCredentials::FIELD . '_expires_at']);
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($first->credential));

        // The next host sign-in presents it: rotated, as on the bundle's own routes.
        $second = $issuer->issueForSession($auth->issueToken($this->user, ClientType::Desktop, 'host-app-password-2')['token'], $first->credential);
        self::assertInstanceOf(IssuedUpdateCredential::class, $second);
        $this->assertUnauthorized($this->updater($first->credential));
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($second->credential));
        self::assertSame(1, $this->rows(DesktopUpdateCredentials::FAMILY));

        // Not a desktop, not a time session, not a session at all: nothing.
        self::assertNull($issuer->issueForSession($auth->issueToken($this->user, ClientType::Extension)['token'], $second->credential));
        self::assertNull($issuer->issueForSession($auth->issueFamilyToken($this->user, ClientType::Desktop, 'host-chat', 'chat', ['chat:read'])['token'], $second->credential));
        self::assertNull($issuer->issueForSession('unknown', $second->credential));
        self::assertNull($issuer->issueForSession($second->credential, null), 'an update credential is no session');
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($second->credential), 'nothing rotated');
    }

    public function testTheIssuerRefusesAnAccountTheUserCheckerRefuses(): void
    {
        $issuer = self::getContainer()->get(DesktopUpdateCredentialIssuerInterface::class);
        self::assertInstanceOf(DesktopUpdateCredentialIssuerInterface::class, $issuer);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token = $auth->issueToken($this->user, ClientType::Desktop, 'host-app-password')['token'];

        foreach ([false, true] as $active) {
            $active ? $this->checker()->allow('person@example.com') : $this->checker()->refuse('person@example.com', 'post');
            $issued = $issuer->issueForSession($token, null);
            self::assertSame($active, $issued instanceof IssuedUpdateCredential);
            self::assertSame($active ? 1 : 0, $this->rows(DesktopUpdateCredentials::FAMILY));
        }
    }

    public function testAFailureInsideTheCallersTransactionIsRethrown(): void
    {
        $body     = $this->signIn();
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $failing           = new PlainDeviceClientTokenStore($doctrine);
        $failing->failUnit = true;
        $connection        = $this->bundleEntityManager()->getConnection();
        $connection->beginTransaction();

        try {
            ServiceCopy::with($this->service(), ['tokens' => $failing])->issueFor($this->string($body, 'token'), null, self::IP);
            self::fail('rethrown, so the caller rolls back');
        } catch (TransientStorageFailure) {
            self::assertTrue($connection->isTransactionActive());
        } finally {
            $connection->rollBack(); // @phpstan-ignore frankenphp.worker.noRollbackAfterNestedBegin (the test plays the host's own transaction)
        }
    }

    public function testAFailedIssueAnswersTheSignInWithoutIt(): void
    {
        $body     = $this->signIn();
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $failing           = new PlainDeviceClientTokenStore($doctrine);
        $failing->failUnit = true;

        self::assertNull(ServiceCopy::with($this->service(), ['tokens' => $failing])->issueFor($this->string($body, 'token'), null, self::IP));
        self::assertSame(1, $this->rows(DesktopUpdateCredentials::FAMILY), 'nothing changed');
    }

    public function testRevokeAllEndsIt(): void
    {
        $update = $this->updateCredential($this->signIn())['token'];

        self::assertSame(2, $this->revoker()->revokeAllForUser((string) $this->user->getId()));
        $this->assertUnauthorized($this->updater($update));
    }

    public function testADisabledOrExpiredAccountIsRefusedAndTheCredentialDropped(): void
    {
        foreach (['pre', 'post'] as $phase) {
            $update = $this->updateCredential($this->signIn())['token'];
            $this->checker()->refuse('person@example.com', $phase);
            $this->assertUnauthorized($this->updater($update));
            $this->checker()->allow('person@example.com');
            $this->assertUnauthorized($this->updater($update), 'the refused credential was deleted');
        }
        self::assertContains('account_inactive', array_map(static fn (ClientApiEvent $e): ?string => $e->reason, $this->audits(ClientApiAuditAction::RequestDenied)));
    }

    public function testADeletedAccountTakesItsCredentialWithIt(): void
    {
        $update = $this->updateCredential($this->signIn())['token'];
        $conn   = $this->entityManager()->getConnection();
        if ($conn->getDatabasePlatform() instanceof SQLitePlatform) {
            $conn->executeStatement('PRAGMA foreign_keys = ON');
        }
        $conn->executeStatement('DELETE FROM app_user WHERE id = ?', [$this->user->getId()]);
        $this->clearEntityManagers();

        $this->assertUnauthorized($this->updater($update));
        self::assertSame(0, $this->rows(DesktopUpdateCredentials::FAMILY));
    }

    public function testTheHostCredentialStateIsNeverAsked(): void
    {
        $update   = $this->updateCredential($this->signIn())['token'];
        $inactive = ServiceCopy::with($this->guard(), ['credentialState' => new class implements ClientCredentialStateInterface {
            public function isActive(ClientToken $token): bool
            {
                throw new LogicException('not for the update credential');
            }
        }]);

        self::assertInstanceOf(ClientUpdaterAccess::class, $inactive->authenticateUpdater($this->updaterRequest($update)));
    }

    public function testTheDefaultUpdateCredentialStateAllows(): void
    {
        self::assertInstanceOf(AllowAllUpdateCredentialState::class, self::getContainer()->get(UpdateCredentialStateInterface::class));
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($this->updateCredential($this->signIn())['token']));
    }

    public function testTheUpdateCredentialStateIsAskedOnEveryRequestAndCanRefuse(): void
    {
        $update = $this->updateCredential($this->signIn())['token'];
        $row    = $this->row(DesktopUpdateCredentials::FAMILY);
        $state  = new class implements UpdateCredentialStateInterface {
            /** @var list<ClientSessionView> */
            public array $asked = [];

            public bool $active = true;

            public function isActive(ClientSessionView $credential): bool
            {
                $this->asked[] = $credential;

                return $this->active;
            }
        };
        $guard = ServiceCopy::with($this->guard(), ['updateCredentialState' => $state]);

        foreach ([1, 2] as $request) {
            $passed = $guard->authenticateUpdater($this->updaterRequest($update));
            self::assertInstanceOf(ClientUpdaterAccess::class, $passed, 'request ' . $request);
        }
        self::assertCount(2, $state->asked, 'every request');
        $view = $state->asked[0];
        self::assertSame([$row->getId(), (string) $this->user->getId(), ClientType::Desktop, $row->getCredentialId(), [], DesktopUpdateCredentials::FAMILY, $row->getDeviceKey()], [$view->id, $view->ownerId, $view->clientType, $view->credentialId, $view->scopes, $view->scopeFamily, $view->deviceKey]);
        self::assertStringNotContainsString($row->getTokenHash(), (string) json_encode(get_object_vars($view)), 'never its hash');

        $state->active = false;
        $this->assertUnauthorized($guard->authenticateUpdater($this->updaterRequest($update)));
        self::assertContains('credential_inactive', array_map(static fn (ClientApiEvent $e): ?string => $e->reason, $this->audits(ClientApiAuditAction::RequestDenied)));
        foreach ($this->events as $event) {
            self::assertStringNotContainsString($update, (string) json_encode($event->toArray()));
        }
        self::assertSame(1, $this->rows(DesktopUpdateCredentials::FAMILY), 'refused, not deleted: the host decides');

        // A session token at the updater route never asks it.
        $state->asked = [];
        self::assertInstanceOf(ClientUpdaterAccess::class, $guard->authenticateUpdater($this->updaterRequest($this->string($this->signIn(), 'token'))));
        self::assertSame([], $state->asked);
    }

    public function testAnExpiredCredentialIsRefused(): void
    {
        $update = $this->updateCredential($this->signIn())['token'];
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_client_tokens SET expires_at = ? WHERE scope_family = ?', ['2020-01-01 00:00:00', DesktopUpdateCredentials::FAMILY]);
        $this->clearEntityManagers();

        $this->assertUnauthorized($this->updater($update));
    }

    public function testTheCredentialAndTheIpAreRateLimited(): void
    {
        $update = $this->updateCredential($this->signIn())['token'];
        for ($i = 0; $i < 4; ++$i) {
            $passed = $this->updater($update);
            self::assertInstanceOf(ClientUpdaterAccess::class, $passed);
        }
        $limited = $this->updater($update);
        self::assertInstanceOf(Response::class, $limited);
        self::assertSame(429, $limited->getStatusCode());
        self::assertSame('3599', $limited->headers->get('Retry-After'));
        self::assertStringContainsString('rate_limited', (string) $limited->getContent());

        // Another credential, same IP: the IP bucket (8 per window) ends it after 3 more; another IP still passes.
        $other = $this->updateCredential($this->signIn())['token'];
        for ($i = 0; $i < 3; ++$i) {
            $passed = $this->updater($other);
            self::assertInstanceOf(ClientUpdaterAccess::class, $passed);
        }
        $byIp = $this->updater($other);
        self::assertInstanceOf(Response::class, $byIp);
        self::assertSame(429, $byIp->getStatusCode());
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($other, '198.51.100.9'));
        self::assertInstanceOf(ClientUpdaterAccess::class, $this->updater($this->string($this->signIn(), 'token')), 'a session token is not in the update credential buckets');
    }

    public function testTheClientRevokesItsOwnCredential(): void
    {
        $body               = $this->signIn();
        [$session, $update] = [$this->string($body, 'token'), $this->updateCredential($body)['token']];

        $this->api('OPTIONS', '/api/time-track/v1/updates/desktop/credential/revoke');
        self::assertResponseStatusCodeSame(204);
        $this->api('POST', '/api/time-track/v1/updates/desktop/credential/revoke', null, $session);
        self::assertResponseStatusCodeSame(204);
        $this->api('GET', '/api/time-track/v1/me', null, $session);
        self::assertResponseIsSuccessful('a session token is never revoked there');
        $this->api('POST', '/api/time-track/v1/updates/desktop/credential/revoke');
        self::assertResponseStatusCodeSame(204);

        $this->api('POST', '/api/time-track/updates/desktop/credential/revoke', null, $update);
        self::assertResponseStatusCodeSame(204);
        $this->assertUnauthorized($this->updater($update));
        $this->api('POST', '/api/time-track/v1/updates/desktop/credential/revoke', null, $update);
        self::assertResponseStatusCodeSame(204, 'idempotent');
        self::assertSame([DesktopUpdateCredentials::REASON_SELF], array_map(static fn (ClientApiEvent $e): ?string => $e->reason, $this->audits(ClientApiAuditAction::TokenRevoked)));
    }

    public function testNoCredentialIsMintedForASessionRevokedFirst(): void
    {
        $body    = $this->signIn();
        $service = $this->service();
        self::assertNull($service->issueFor('unknown-session', null, self::IP));

        // The session was read, then revoked before the unit locked its row: nothing is minted, nothing rotated.
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $plain          = new PlainDeviceClientTokenStore($doctrine);
        $plain->rowGone = true;
        self::assertNull(ServiceCopy::with($service, ['tokens' => $plain])->issueFor($this->string($body, 'token'), null, self::IP));
        self::assertSame(1, $this->rows(DesktopUpdateCredentials::FAMILY));
    }

    public function testAStoreWithoutTheLockingReadRotatesToo(): void
    {
        $body     = $this->signIn();
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $plain   = new PlainDeviceClientTokenStore($doctrine);
        $service = ServiceCopy::with($this->service(), ['tokens' => $plain]);

        self::assertNotNull($service->issueFor($this->string($body, 'token'), null, self::IP));
        self::assertSame(1, $plain->plainReads);
        self::assertSame(1, $this->rows(DesktopUpdateCredentials::FAMILY), 'the device\'s previous one was rotated');
        self::assertSame(1, $service->revokeForDevice((string) $this->user->getId(), $this->row('time')->getId(), self::IP));
        self::assertSame(0, $service->revokeForDevice((string) $this->user->getId(), $this->row('time')->getId(), self::IP));
    }

    public function testAStoreWithoutTheDeviceCapabilityCannotIssue(): void
    {
        $body    = $this->signIn();
        $service = ServiceCopy::with($this->service(), ['tokens' => new InMemoryClientTokenRepository()]);
        self::assertNull($service->issueFor($this->string($body, 'token'), null, self::IP), 'unknown to that store');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('desktop update credentials need it');
        $service->revokeForDevice('1', 'device', null);
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array<mixed>
     */
    private function signIn(array $extra = [], string $username = 'person@example.com'): array
    {
        $body = $this->api('POST', '/api/time-track/v1/login', ['username' => $username, 'password' => 'secret', 'clientType' => 'desktop'] + $extra);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);

        return $body;
    }

    /**
     * A device-flow sign-in of a desktop, approved by the person (with a Bearer token: on that token's device).
     *
     * @return array<mixed>
     */
    private function deviceSignIn(?string $linked = null): array
    {
        $grant = $this->api('POST', '/api/time-track/v1/device/code', ['clientType' => 'desktop', 'clientName' => 'Laptop'], $linked);
        self::assertResponseIsSuccessful();
        $service = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $service);
        $pending = $service->findPending($this->string((array) $grant, 'userCode'), $this->user);
        self::assertNotNull($pending);
        $service->approve($pending, $this->user);

        $body = $this->api('POST', '/api/time-track/v1/device/token', ['deviceCode' => $this->string((array) $grant, 'deviceCode')]);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);

        return $body;
    }

    private function updater(?string $bearer, string $ip = self::IP): ClientUpdaterAccess|Response
    {
        return $this->guard()->authenticateUpdater($this->updaterRequest($bearer, $ip));
    }

    private function updaterRequest(?string $bearer, string $ip = self::IP): Request
    {
        $server = ['REMOTE_ADDR' => $ip];
        if ($bearer !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
        }

        return Request::create('/api/time-track/updates/desktop/linux/x86_64/1.0.0', 'GET', [], [], [], $server);
    }

    private function guard(): ClientApiGuard
    {
        $guard = self::getContainer()->get(ClientApiGuard::class);
        self::assertInstanceOf(ClientApiGuard::class, $guard);

        return $guard;
    }

    private function assertUnauthorized(ClientUpdaterAccess|Response $answer, string $message = ''): void
    {
        self::assertInstanceOf(Response::class, $answer, $message);
        self::assertSame(401, $answer->getStatusCode(), $message);
        self::assertSame('Bearer error="invalid_token"', $answer->headers->get('WWW-Authenticate'));
    }

    /**
     * @param array<mixed> $body
     *
     * @return array{token: string, expiresAt: string}
     */
    private function updateCredential(array $body): array
    {
        $token   = $body['update_credential'] ?? null;
        $expires = $body['update_credential_expires_at'] ?? null;
        self::assertIsString($token, 'a top-level opaque string');
        self::assertIsString($expires);

        return ['token' => $token, 'expiresAt' => $expires];
    }

    /**
     * @param array<mixed> $body
     */
    private function string(array $body, string $key): string
    {
        $value = $body[$key] ?? null;
        self::assertIsString($value);

        return $value;
    }

    private function row(string $family): ClientToken
    {
        $this->clearEntityManagers();
        $row = $this->bundleEntityManager()->getRepository(ClientToken::class)->findOneBy(['scopeFamily' => $family], ['createdAt' => 'DESC']);
        self::assertInstanceOf(ClientToken::class, $row);

        return $row;
    }

    private function issuedAt(string $plain, string $createdAt): void
    {
        $this->entityManager()->getConnection()->executeStatement('UPDATE time_track_client_tokens SET created_at = ? WHERE token_hash = ?', [$createdAt, hash('sha256', $plain)]);
        $this->clearEntityManagers();
    }

    private function rows(string $family): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_client_tokens WHERE scope_family = ?', [$family]);
    }

    /**
     * @return list<ClientApiEvent>
     */
    private function audits(ClientApiAuditAction $action): array
    {
        return array_values(array_filter($this->events, static fn (ClientApiEvent $e): bool => $e->action === $action));
    }

    private function service(): DesktopUpdateCredentials
    {
        $service = self::getContainer()->get(DesktopUpdateCredentials::class);
        self::assertInstanceOf(DesktopUpdateCredentials::class, $service);

        return $service;
    }

    private function revoker(): ClientTokenRevoker
    {
        $revoker = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);

        return $revoker;
    }

    private function devices(): ConnectedClientDevicesQueryInterface
    {
        $devices = self::getContainer()->get(ConnectedClientDevicesQueryInterface::class);
        self::assertInstanceOf(ConnectedClientDevicesQueryInterface::class, $devices);

        return $devices;
    }

    private function checker(): SwitchableUserChecker
    {
        $checker = self::getContainer()->get(SwitchableUserChecker::class);
        self::assertInstanceOf(SwitchableUserChecker::class, $checker);

        return $checker;
    }
}
