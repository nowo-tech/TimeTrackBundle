<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Client\DeviceCredentialRequest;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceSessionCascade;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientSessionRevocation;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Exception\DeviceExchangeRefusedException;
use Nowo\TimeTrackBundle\Repository\DoctrineOrmClientTokenRepository;
use Nowo\TimeTrackBundle\Repository\LockingCredentialClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Repository\LockingDeviceClientTokenRepositoryInterface;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Nowo\TimeTrackBundle\Tests\Stub\ReasonedClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Nowo\TimeTrackBundle\Tests\Support\HookClock;
use Nowo\TimeTrackBundle\Tests\Support\HookedDeviceLockStore;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryClientTokenRepository;
use Nowo\TimeTrackBundle\Tests\Support\PlainDeviceClientTokenStore;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_fill;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function in_array;
use function sort;
use function str_repeat;

use const SORT_STRING;

/**
 * Since 2.9.0 (Beacon Desktop, CLIENTS request 2026-12-02): `POST device/exchange` trades a desktop's `time` token for
 * the tokens of other scope families on the same device — one credential and one token per family the person may be
 * granted now, the others listed as refused; 401 / 403 / 409 / 429 for the whole call; every exchange rotates; the
 * device's sign-out or revocation ends every family. Runs on SQLite and, in the functional and "Load readiness" CI
 * jobs, on MySQL, MariaDB and PostgreSQL.
 */
final class DeviceExchangeClientApiTest extends FunctionalTestCase
{
    private const URI = '/api/time-track/v1/device/exchange';

    /** @var list<ClientApiEvent> */
    private array $events = [];

    private MockClock $clock;

    private HookClock $hook;

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'device_flow' => [
                    'enabled'        => true,
                    'exchange'       => ['enabled' => true, 'rate_limit' => 4, 'replay_window_seconds' => 5],
                    'scope_families' => [
                        'chat'  => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations', 'chat:write' => 'Send messages']],
                        'tasks' => ['label' => 'Tasks', 'scopes' => ['tasks:board' => 'Read your boards']],
                        'mail'  => ['label' => 'Mail', 'scopes' => ['mail:read' => 'Read your mail']],
                        'wiki'  => ['label' => 'Wiki', 'scopes' => ['wiki:read' => 'Read the wiki']],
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
        $this->minter()->reset();
        /** @var CacheItemPoolInterface $pool */
        $pool        = self::getContainer()->get('cache.time_track_test');
        $this->clock = new MockClock('2026-12-02 10:00:01 UTC');
        $this->hook  = new HookClock($this->clock);
        self::getContainer()->set(ClientApiRateLimiter::class, new ClientApiRateLimiter($pool, $this->hook));

        $this->dispatcher()->addListener(TimeTrackEvents::CLIENT_API, function (ClientApiEvent $event): void {
            $this->events[] = $event;
        });
    }

    public function testMintsOneTokenPerGrantedFamilyAndListsTheOthersAsRefused(): void
    {
        $this->provider()->featureOff = ['mail'];
        $time                         = $this->login();
        $body                         = $this->exchange($time, ['chat', ['family' => 'tasks'], 'mail', 'wiki', 'voice', 'time', ['family' => 'chat2', 'scopes' => ['chat:read']]]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $families = $this->families($body);
        self::assertSame(['chat', 'tasks', 'mail', 'wiki', 'voice', 'time', 'chat2'], array_map(static fn (array $f): mixed => $f['family'], $families), 'one answer per family, in the order asked');
        self::assertSame(['family', 'accessToken', 'expiresAt', 'scopes'], array_keys($families[0]));
        self::assertSame(['chat:read', 'chat:write'], $families[0]['scopes'], 'no scopes asked: every scope of the family');
        self::assertSame(['tasks:board'], $families[1]['scopes']);
        self::assertSame(['family' => 'mail', 'refused' => 'feature_off'], $families[2]);
        self::assertSame(['family' => 'wiki', 'refused' => 'not_allowed'], $families[3]);
        self::assertSame(['family' => 'voice', 'refused' => 'unknown_family'], $families[4]);
        self::assertSame(['family' => 'time', 'refused' => 'unknown_family'], $families[5], 'the time family is never exchanged');
        self::assertSame(['family' => 'chat2', 'refused' => 'unknown_family'], $families[6]);

        // Each minted token opens its own family only, on the time token's device.
        $chat = $this->string($families[0], 'accessToken');
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $chat);
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/time-track/v1/me', null, $chat);
        self::assertResponseStatusCodeSame(403, 'a chat token never opens the time API');

        $timeToken = $this->tokenRow('time');
        $requests  = $this->minter()->requests;
        self::assertSame(['chat', 'tasks'], array_map(static fn (DeviceCredentialRequest $r): string => $r->scopeFamily, $requests));
        self::assertSame([$timeToken->getId(), $timeToken->getId()], array_map(static fn (DeviceCredentialRequest $r): string => $r->deviceKey, $requests), 'a login token without a device key stands for its device');
        self::assertSame('desktop', $requests[0]->clientName, 'the time token has no client name: its client type');
        self::assertSame(['xcred-1', 'xcred-2'], [$this->tokenRow('chat')->getCredentialId(), $this->tokenRow('tasks')->getCredentialId()]);
        self::assertSame($timeToken->getId(), $this->tokenRow('chat')->getDeviceKey());

        $issued = $this->audit(ClientApiAuditAction::TokenIssued);
        self::assertSame([['chat', 'xcred-1', 'device_exchange', $timeToken->getId()], ['tasks', 'xcred-2', 'device_exchange', $timeToken->getId()]], $issued, 'one audit per minted credential: who, device, family, via exchange');
        self::assertSame([['mail', null, 'feature_off', $timeToken->getId()], ['wiki', null, 'not_allowed', $timeToken->getId()], ['voice', null, 'unknown_family', $timeToken->getId()], ['time', null, 'unknown_family', $timeToken->getId()], ['chat2', null, 'unknown_family', $timeToken->getId()]], $this->audit(ClientApiAuditAction::DeviceDenied));
        foreach ($this->events as $event) {
            self::assertStringNotContainsString($chat, (string) json_encode($event->toArray()), 'never a token in the audit');
        }
    }

    public function testAskedScopesAreNarrowedToTheFamilysOwn(): void
    {
        $families = $this->families($this->exchange($this->login(), [['family' => 'chat', 'scopes' => ['chat:write', 'tasks:board', 'chat:nope']], ['family' => 'tasks', 'scopes' => ['chat:read']]]));
        self::assertSame(['chat:write'], $families[0]['scopes'] ?? null);
        self::assertSame(['family' => 'tasks', 'refused' => 'unknown_family'], $families[1], 'none of the asked scopes is the family\'s');
    }

    public function testAnUnknownOrFailingRefusalReasonIsNotAllowed(): void
    {
        $this->provider()->allowed = ['time'];
        $this->provider()->reason  = 'something_else';
        $families                  = $this->families($this->exchange($time = $this->login(), ['chat']));
        self::assertSame(['family' => 'chat', 'refused' => 'not_allowed'], $families[0]);

        $this->clock->sleep(6);
        $this->provider()->failReason = true;
        $families                     = $this->families($this->exchange($time, ['chat']));
        self::assertSame(['family' => 'chat', 'refused' => 'not_allowed'], $families[0], 'a failing provider never grants');
        self::assertSame([], $this->minter()->requests);
    }

    public function testEveryExchangeRotatesAndAReplayWithinTheWindowIs409(): void
    {
        $time  = $this->login();
        $first = $this->families($this->exchange($time, ['chat', 'tasks']));

        $again = $this->exchange($time, ['chat']);
        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Retry-After', '5');
        self::assertSame('exchange_in_progress', $again['error'] ?? null);
        self::assertCount(2, $this->minter()->requests, 'nothing minted by the replay');

        $this->clock->sleep(4);
        $this->exchange($time, ['chat']);
        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Retry-After', '1', 'the window runs from the exchange that minted');

        $this->clock->sleep(1);
        $second = $this->families($this->exchange($time, ['chat']));
        self::assertResponseIsSuccessful();
        self::assertNotSame($first[0]['accessToken'] ?? null, $second[0]['accessToken'] ?? null);
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($first[0], 'accessToken'));
        self::assertResponseStatusCodeSame(401, 'the previous chat token was revoked');
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($first[1], 'accessToken'));
        self::assertResponseIsSuccessful('a family not asked again is left alone');
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($second[0], 'accessToken'));
        self::assertResponseIsSuccessful();

        self::assertSame([['xcred-1', 'chat']], $this->minter()->revoked, 'the rotated credential no token uses any more is revoked');
        self::assertSame([['chat', 'xcred-1', DeviceSessionCascade::REASON_ROTATED, $this->tokenRow('time')->getId()]], $this->audit(ClientApiAuditAction::TokenRevoked));
        self::assertSame(3, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'), 'time, tasks and the new chat token');
    }

    public function testTheExchangesOfOneTokenAreRateLimited(): void
    {
        $time = $this->login();
        for ($i = 0; $i < 4; ++$i) {
            $this->exchange($time, ['chat']);
            self::assertResponseIsSuccessful();
            $this->clock->sleep(5);
        }
        $body = $this->exchange($time, ['chat']);
        self::assertResponseStatusCodeSame(429);
        self::assertSame('rate_limited', $body['error'] ?? null);
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));
        self::assertCount(4, $this->minter()->requests);

        $this->exchange($this->login(), ['chat']);
        self::assertResponseIsSuccessful('per token: another token of the person is not limited');
    }

    public function testOnlyAnAllowedClientTypesTimeTokenMayExchange(): void
    {
        $body = $this->exchange($this->login(clientType: 'extension'), ['chat']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('exchange_forbidden', $body['error'] ?? null);

        $chat = $this->string($this->families($this->exchange($this->login(), ['chat']))[0], 'accessToken');
        $body = $this->exchange($chat, ['tasks']);
        self::assertResponseStatusCodeSame(403, 'a family token never exchanges');
        self::assertSame('insufficient_scope', $body['error'] ?? null);

        $body = $this->exchange('not-a-token', ['chat']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('invalid_token', $body['error'] ?? null);
        $this->api('POST', self::URI, ['families' => ['chat']]);
        self::assertResponseStatusCodeSame(401);
        self::assertCount(1, $this->minter()->requests);
    }

    public function testAMalformedBodyIs400AndCostsNothing(): void
    {
        $time = $this->login();
        foreach ([null, 'chat', [], ['chat', 'chat'], ['Chat'], [['scopes' => ['chat:read']]], [['family' => 'chat', 'scopes' => 'chat:read']], [['family' => 'chat', 'scopes' => ['a' => 'chat:read']]], array_fill(0, 17, 'chat'), ['x' => 'chat'], [7]] as $families) {
            $body = $this->api('POST', self::URI, $families === null ? [] : ['families' => $families], $time);
            self::assertResponseStatusCodeSame(400, (string) json_encode($families));
            self::assertSame('invalid_request', $body['error'] ?? null);
        }
        $this->client->request('POST', self::URI, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $time, 'CONTENT_TYPE' => 'application/json'], str_repeat('{', 3));
        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->minter()->requests);

        $this->exchange($time, ['chat']);
        self::assertResponseIsSuccessful('no malformed call used the replay window or the rate limit');
    }

    public function testPreflightAnswers204(): void
    {
        $this->client->request('OPTIONS', self::URI);
        self::assertResponseStatusCodeSame(204);
    }

    public function testTheDevicesSignOutEndsEveryFamily(): void
    {
        $time     = $this->login();
        $other    = $this->login();
        $families = $this->families($this->exchange($time, ['chat', 'tasks']));
        $foreign  = $this->families($this->exchange($other, ['chat']));

        $this->api('POST', '/api/time-track/v1/logout', null, $time);
        self::assertResponseStatusCodeSame(204);
        foreach ([$families[0], $families[1]] as $family) {
            $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($family, 'accessToken'));
            self::assertResponseStatusCodeSame(401, 'every family of the device ends with its sign-out');
        }
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($foreign[0], 'accessToken'));
        self::assertResponseIsSuccessful('another device of the person is left alone');
        $this->api('GET', '/api/time-track/v1/me', null, $other);
        self::assertResponseIsSuccessful();

        self::assertEqualsCanonicalizing([['xcred-1', 'chat'], ['xcred-2', 'tasks']], $this->minter()->revoked, 'in session id order');
        $revoked = $this->audit(ClientApiAuditAction::TokenRevoked);
        self::assertEqualsCanonicalizing(['chat', 'tasks'], [$revoked[0][0] ?? null, $revoked[1][0] ?? null]);
        self::assertSame('time', $revoked[2][0] ?? null, 'the time session ends last');
        self::assertSame([DeviceSessionCascade::REASON_LOGOUT, DeviceSessionCascade::REASON_LOGOUT, null], array_map(static fn (array $row): ?string => $row[2], $revoked));

        $this->api('POST', '/api/time-track/v1/logout', null, $this->string($foreign[0], 'accessToken'));
        self::assertResponseStatusCodeSame(204, 'a family token presented to the time logout is left alone');
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($foreign[0], 'accessToken'));
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/time-track/v1/logout');
        self::assertResponseStatusCodeSame(204);
    }

    public function testRevokingTheDevicesTimeSessionEndsEveryFamily(): void
    {
        $time     = $this->login();
        $families = $this->families($this->exchange($time, ['chat']));
        $revoker  = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);
        $timeId = $this->tokenRow('time')->getId();
        $chatId = $this->tokenRow('chat')->getId();

        self::assertSame(ClientSessionRevocation::NotFound, $revoker->revokeById($timeId, $this->createUser('other@example.com')), 'someone else\'s device: nothing ends');
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($families[0], 'accessToken'));
        self::assertResponseIsSuccessful();

        self::assertSame(ClientSessionRevocation::Revoked, $revoker->revokeById($chatId, $this->user), 'a family session ends alone');
        $this->api('GET', '/api/time-track/v1/me', null, $time);
        self::assertResponseIsSuccessful();

        $families = $this->families($this->exchange($this->login(), ['chat']));
        // The second device's time session: the device key of its chat token (two sign-ins may share a created_at second).
        $timeId = (string) $this->tokenRow('chat')->getDeviceKey();
        self::assertSame(ClientSessionRevocation::Revoked, $revoker->revokeById($timeId, $this->user));
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($families[0], 'accessToken'));
        self::assertResponseStatusCodeSame(401);
        self::assertSame(DeviceSessionCascade::REASON_REVOKED, $this->audit(ClientApiAuditAction::TokenRevoked)[0][2] ?? null);
    }

    public function testATokenRevokedBeforeTheLockMintsNothing(): void
    {
        $this->login();
        $token = $this->tokenRow('time');
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM time_track_client_tokens');

        try {
            $this->service()->exchange($token, $this->user, ['chat'], null);
            self::fail('expected a refusal');
        } catch (DeviceExchangeRefusedException $refused) {
            self::assertSame(DeviceExchangeRefusedException::INVALID_TOKEN, $refused->error);
        }
        self::assertSame([], $this->minter()->requests);
    }

    public function testAFailedMintRevokesWhatItMintedAndCommitsNothing(): void
    {
        $this->login();
        $token                      = $this->tokenRow('time');
        $this->minter()->failFamily = 'tasks';

        try {
            $this->service()->exchange($token, $this->user, ['chat', 'tasks'], null);
            self::fail('expected the minter failure');
        } catch (RuntimeException $failure) {
            self::assertSame('host store down', $failure->getMessage());
        }
        self::assertSame([['xcred-1', 'chat']], $this->minter()->revoked, 'the credential minted before the failure is revoked');
        $this->clearEntityManagers();
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'), 'no family token committed');
        self::assertSame([], $this->audit(ClientApiAuditAction::TokenIssued));
    }

    public function testATokenRevokedWhileTheExchangeRunsIs401(): void
    {
        $time       = $this->login();
        $connection = $this->entityManager()->getConnection();
        // The guard's per-IP and per-token limits, then the exchange's own limit: the token is revoked right before the lock.
        $this->hook->arm([3 => static fn (): int => (int) $connection->executeStatement('DELETE FROM time_track_client_tokens')]);

        $body = $this->exchange($time, ['chat']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('invalid_token', $body['error'] ?? null);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer error="invalid_token"');
        self::assertSame([], $this->minter()->requests);
    }

    public function testAFamilyNoLongerRegisteredOrWithoutAProviderIsRefused(): void
    {
        $this->login();
        $token   = $this->tokenRow('time');
        $devices = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);

        $unregistered = ServiceCopy::with($this->service(), ['devices' => ServiceCopy::with($devices, ['families' => new DeviceScopeFamilyRegistry()])]);
        self::assertSame([['family' => 'chat', 'refused' => 'unknown_family']], $unregistered->exchange($token, $this->user, ['chat'], null));

        $this->provider()->allowed = ['time'];
        $this->clock->sleep(6);
        $plain = ServiceCopy::with($this->service(), ['capabilities' => null]);
        self::assertSame([['family' => 'chat', 'refused' => 'not_allowed']], $plain->exchange($token, $this->user, ['chat'], null), 'no reason provider: not allowed');
    }

    public function testAFailingRevocationOfAFailedMintIsLoggedAndTheFailureRethrown(): void
    {
        $this->login();
        $this->minter()->failFamily = 'tasks';
        $this->minter()->failRevoke = true;

        $this->expectExceptionMessage('host store down');
        $this->service()->exchange($this->tokenRow('time'), $this->user, ['chat', 'tasks'], null);
    }

    public function testAFailingAuditListenerNeverLosesTheMintedTokens(): void
    {
        $this->dispatcher()->addListener(TimeTrackEvents::CLIENT_API, static function (ClientApiEvent $event): void {
            if (in_array($event->action, [ClientApiAuditAction::TokenIssued, ClientApiAuditAction::DeviceDenied, ClientApiAuditAction::TokenRevoked], true) && $event->deviceKey !== null) {
                throw new RuntimeException('audit store down');
            }
        });
        $time     = $this->login();
        $families = $this->families($this->exchange($time, ['chat', 'voice']));
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($families[0], 'accessToken'));
        self::assertResponseIsSuccessful();

        $this->api('POST', '/api/time-track/v1/logout', null, $time);
        self::assertResponseStatusCodeSame(204);
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($families[0], 'accessToken'));
        self::assertResponseStatusCodeSame(401, 'the device still signs out');
    }

    public function testASignOutWithNoOtherSessionEndsOnlyItself(): void
    {
        $time = $this->login();
        $this->api('POST', '/api/time-track/v1/logout', null, $time);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'));
        self::assertSame([], $this->minter()->revoked);
    }

    public function testTheCascadeReleasesOnlyCredentialsNoTokenUses(): void
    {
        $cascade = self::getContainer()->get(DeviceSessionCascade::class);
        self::assertInstanceOf(DeviceSessionCascade::class, $cascade);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $auth->issueFamilyToken($this->user, ClientType::Desktop, 'still-used', 'chat', ['chat:read'], 'device-1');

        $cascade->ended([
            new ClientSessionRecord('a', (string) $this->user->getId(), 'time-cred', ClientType::Desktop, 'time'),
            new ClientSessionRecord('b', (string) $this->user->getId(), null, ClientType::Desktop, 'chat'),
            new ClientSessionRecord('c', (string) $this->user->getId(), 'still-used', ClientType::Desktop, 'chat'),
            new ClientSessionRecord('d', (string) $this->user->getId(), 'gone', ClientType::Desktop, 'chat'),
            new ClientSessionRecord('e', (string) $this->user->getId(), 'gone', ClientType::Desktop, 'tasks'),
        ], 'device-1', null, DeviceSessionCascade::REASON_LOGOUT);
        self::assertSame([['gone', 'chat']], $this->minter()->revoked, 'never the time credential, a credential a token still uses, or one twice');

        $this->minter()->failRevoke = true;
        $cascade->ended([new ClientSessionRecord('f', (string) $this->user->getId(), 'other', ClientType::Desktop, 'chat')], 'device-1', null, DeviceSessionCascade::REASON_LOGOUT);
        ServiceCopy::with($cascade, ['credentialIssuer' => null])->ended([new ClientSessionRecord('g', (string) $this->user->getId(), 'other', ClientType::Desktop, 'chat')], 'device-1', null, DeviceSessionCascade::REASON_LOGOUT);
        self::assertSame([['gone', 'chat']], $this->minter()->revoked, 'a failing or missing revoker is logged, never thrown');

        $this->expectException(LogicException::class);
        ServiceCopy::with($cascade, ['tokens' => new InMemoryClientTokenRepository()])->store();
    }

    public function testTheDeviceSessionsAreTheOwnersOnly(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $other = $this->createUser('other@example.com');
        $auth->issueFamilyToken($this->user, ClientType::Desktop, 'mine', 'chat', ['chat:read'], 'device-1');
        $auth->issueFamilyToken($other, ClientType::Desktop, 'theirs', 'chat', ['chat:read'], 'device-1');
        $store = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $store);

        $sessions = $store->findDeviceSessions((string) $this->user->getId(), 'device-1');
        self::assertSame(['mine'], array_map(static fn (ClientSessionRecord $s): ?string => $s->credentialId, $sessions));
        self::assertSame('device-1', $sessions[0]->deviceKey);
        self::assertSame([], $store->findDeviceSessions('', 'device-1'));
        self::assertSame([], $store->findDeviceSessions(' ' . $this->user->getId(), 'device-1'), 'a look-alike id finds nothing');
        self::assertSame([], $store->findDeviceSessions((string) $this->user->getId(), ''));
        self::assertSame(1, $store->countByCredentialId('mine'));
    }

    /**
     * Audit ZHP-L1 (2.10.0): the cascade's locking read of a device returns exactly what the plain read returns — the
     * owner's tokens of that device key, and the token whose id is the key (issued without a device key) — once each, in
     * id order, never another owner's, never for a look-alike or an id the owner column cannot hold.
     */
    public function testTheLockingDeviceReadIsTheOwnersDeviceOnly(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $other = $this->createUser('other@example.com');
        $auth->issueToken($this->user, ClientType::Desktop, 'time-cred');
        $timeId = $this->tokenRow('time')->getId();
        $auth->issueFamilyToken($this->user, ClientType::Desktop, 'chat-cred', 'chat', ['chat:read'], $timeId);
        $auth->issueFamilyToken($this->user, ClientType::Desktop, 'tasks-cred', 'tasks', ['tasks:board'], $timeId);
        $auth->issueFamilyToken($this->user, ClientType::Desktop, 'elsewhere', 'chat', ['chat:read'], 'device-2');
        $auth->issueFamilyToken($other, ClientType::Desktop, 'theirs', 'chat', ['chat:read'], $timeId);
        $store = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $store);
        $owner = (string) $this->user->getId();

        $locked = $store->inTransaction(static fn (): array => $store->lockDeviceSessions($owner, $timeId));
        self::assertEquals($store->findDeviceSessions($owner, $timeId), $locked, 'the same sessions as the plain read');
        self::assertEqualsCanonicalizing(['time-cred', 'chat-cred', 'tasks-cred'], array_map(static fn (ClientSessionRecord $s): ?string => $s->credentialId, $locked));
        $ids    = array_map(static fn (ClientSessionRecord $s): string => $s->id, $locked);
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $ids, 'in id order, each once');
        self::assertSame(['elsewhere'], array_map(static fn (ClientSessionRecord $s): ?string => $s->credentialId, $store->inTransaction(static fn (): array => $store->lockDeviceSessions($owner, 'device-2'))));
        self::assertSame([], $store->lockDeviceSessions('', $timeId));
        self::assertSame([], $store->lockDeviceSessions($owner, ''));
        self::assertSame([], $store->lockDeviceSessions(' ' . $owner, $timeId), 'a look-alike id locks nothing');
        self::assertSame([], $store->lockDeviceSessions('nobody', $timeId), 'an id the integer owner column cannot hold locks nothing');
    }

    /**
     * Audit ZHP-L1 (2.10.0): a custom store without {@see LockingDeviceClientTokenRepositoryInterface}
     * still ends the whole device, through the plain 2.9.0 read.
     */
    public function testACustomStoreWithoutTheLockingReadStillEndsTheDevice(): void
    {
        $time = $this->login();
        $this->exchange($time, ['chat', 'tasks']);
        $timeId  = $this->tokenRow('time')->getId();
        $cascade = self::getContainer()->get(DeviceSessionCascade::class);
        self::assertInstanceOf(DeviceSessionCascade::class, $cascade);
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $plain = new PlainDeviceClientTokenStore($doctrine);

        self::assertTrue(ServiceCopy::with($cascade, ['tokens' => $plain])->endDevice((string) $this->user->getId(), $timeId, $timeId, null, DeviceSessionCascade::REASON_LOGOUT));
        self::assertSame(1, $plain->plainReads);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'));
    }

    /**
     * Audit ZPF-L1 (2.14.0): "sign out everywhere" reads the person's tokens again until none is left, and gives up as
     * transient, with nothing deleted, when tokens keep appearing (a trigger plays the writers); outside a transaction of
     * the caller each attempt is replayed in a fresh one. SQLite only (the trigger's syntax).
     */
    public function testSigningOutEverywhereReadsAgainAndGivesUpAsTransient(): void
    {
        if (FunctionalKernel::databaseUrl() !== 'sqlite:///:memory:') {
            self::markTestSkipped('The trigger is written for SQLite.');
        }
        $time = $this->login();
        $this->exchange($time, ['chat']);
        $connection = $this->bundleEntityManager()->getConnection();
        $revoker    = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);
        /** @var list<string> $columns */
        $columns = $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('time_track_client_tokens')");
        $values  = array_map(static fn (string $column): string => in_array($column, ['id', 'token_hash'], true) ? 'OLD.' . $column . " || 'x'" : 'OLD.' . $column, $columns);
        $connection->executeStatement('CREATE TRIGGER tt_reappear AFTER DELETE ON time_track_client_tokens BEGIN INSERT INTO time_track_client_tokens (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . '); END');
        try {
            $revoker->revokeAllForUser((string) $this->user->getId());
            self::fail('no transient failure');
        } catch (TransientStorageFailure) {
        } finally {
            $connection->executeStatement('DROP TRIGGER tt_reappear');
        }
        self::assertSame(2, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'), 'nothing deleted');

        // Without the trigger: everything goes, in one call.
        self::assertSame(2, $revoker->revokeAllForUser((string) $this->user->getId()));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'));
    }

    /**
     * Audit ZOD-v-L2 (2.14.0): a token of the device that the first locking read did not return (committed after that
     * read's snapshot, PostgreSQL READ COMMITTED) is found by the next read and ended too; the reads stop at the first
     * one with nothing new.
     */
    public function testTheCascadeReadsTheDeviceAgainUntilNothingIsNew(): void
    {
        $time = $this->login();
        $this->exchange($time, ['chat']);
        $timeId  = $this->tokenRow('time')->getId();
        $cascade = self::getContainer()->get(DeviceSessionCascade::class);
        self::assertInstanceOf(DeviceSessionCascade::class, $cascade);
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $store                 = new HookedDeviceLockStore($doctrine);
        $store->afterFirstLock = function () use ($auth, $timeId): void {
            $auth->issueFamilyToken($this->user, ClientType::Desktop, 'tasks-late', 'tasks', ['tasks:board'], $timeId);
        };
        $this->events = [];

        self::assertTrue(ServiceCopy::with($cascade, ['tokens' => $store])->endDevice((string) $this->user->getId(), $timeId, $timeId, null, DeviceSessionCascade::REASON_REVOKED));
        self::assertSame([2, 2, 1], $store->lockedReads, 'time and chat, then time and the late token, then the time session only');
        $ended = array_values(array_filter($this->events, static fn (ClientApiEvent $event): bool => $event->action === ClientApiAuditAction::TokenRevoked));
        self::assertSame(['chat', 'tasks'], array_map(static fn (ClientApiEvent $event): ?string => $event->scopeFamily, $ended));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'));
    }

    /**
     * Audit ZHK-M1: deleting the credential behind a device's time token (`revokeByCredential()`) ends every family token
     * the device holds — they were minted with their own credentials — and leaves the person's other device alone.
     */
    public function testRevokingTheTimeCredentialEndsEveryFamilyOfTheDevice(): void
    {
        $time = $this->login();
        $this->entityManager()->getConnection()->executeStatement("UPDATE time_track_client_tokens SET credential_id = 'app-cred-1' WHERE scope_family = 'time'");
        $other    = $this->login();
        $families = $this->families($this->exchange($time, ['chat', 'tasks']));
        $foreign  = $this->families($this->exchange($other, ['chat']));
        $revoker  = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);

        self::assertSame(1, $revoker->revokeByCredential('app-cred-1', $this->user), 'the credential\'s own tokens');
        foreach ([$families[0], $families[1]] as $family) {
            $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($family, 'accessToken'));
            self::assertResponseStatusCodeSame(401, 'every family of the device ends with its time credential');
        }
        $this->api('GET', '/api/time-track/v1/me', null, $time);
        self::assertResponseStatusCodeSame(401);
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($foreign[0], 'accessToken'));
        self::assertResponseIsSuccessful('another device of the person is left alone');
        $this->api('GET', '/api/time-track/v1/me', null, $other);
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing([['xcred-1', 'chat'], ['xcred-2', 'tasks']], $this->minter()->revoked, 'their orphaned credentials are released');
        self::assertSame([DeviceSessionCascade::REASON_REVOKED, DeviceSessionCascade::REASON_REVOKED], array_map(static fn (array $row): ?string => $row[2], $this->audit(ClientApiAuditAction::TokenRevoked)));

        // A family credential ends its own token only (no cascade from a family session).
        self::assertSame(1, $revoker->revokeByCredential('xcred-3'));
        $this->api('GET', '/api/time-track/v1/me', null, $other);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $revoker->revokeByCredential('app-cred-1'), 'idempotent');
    }

    /**
     * Audit ZHK-L1: the sign-out's unit (the time token locked first, then the device's sessions and the time session
     * deleted) runs while an exchange is in flight, right before the exchange takes its lock: the exchange answers 401 and
     * mints nothing, and no token of the device survives. (Across connections the lock makes the cascade wait for an
     * exchange that holds it; `LoadReadinessDatabaseTest` proves that order on MySQL, MariaDB and PostgreSQL.).
     */
    public function testASignOutWhileAnExchangeIsInFlightLeavesNoTokenOfTheDevice(): void
    {
        $time     = $this->login();
        $families = $this->families($this->exchange($time, ['chat']));
        $timeId   = $this->tokenRow('time')->getId();
        $cascade  = self::getContainer()->get(DeviceSessionCascade::class);
        self::assertInstanceOf(DeviceSessionCascade::class, $cascade);
        $this->clock->sleep(6);
        $ended = null;
        $this->hook->arm([3 => function () use ($cascade, $timeId, &$ended): void {
            $ended = $cascade->endDevice((string) $this->user->getId(), $timeId, $timeId, null, DeviceSessionCascade::REASON_LOGOUT);
        }]);

        $body = $this->exchange($time, ['tasks']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('invalid_token', $body['error'] ?? null);
        self::assertTrue($ended, 'the cascade deleted the time session in its unit');
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($families[0], 'accessToken'));
        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'), 'no token of the device left');
        self::assertCount(1, $this->minter()->requests, 'the second exchange minted nothing');
        self::assertFalse($cascade->endDevice((string) $this->user->getId(), $timeId, $timeId, null, DeviceSessionCascade::REASON_LOGOUT), 'gone already');
    }

    /**
     * Audit ZHK-L1: the device cascade locks the time token's row with a plain `SELECT … FOR UPDATE` (expired rows
     * included), and finds the sessions of a credential byte for byte.
     */
    public function testTheStoreLocksARowAndFindsTheSessionsOfACredential(): void
    {
        $this->login();
        $store = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $store);
        $id = $this->tokenRow('time')->getId();
        $this->entityManager()->getConnection()->executeStatement("UPDATE time_track_client_tokens SET credential_id = 'cred-a', expires_at = ? WHERE id = ?", [new DateTimeImmutable('2020-01-01 00:00:00'), $id], [Types::DATETIME_IMMUTABLE]);

        self::assertTrue($store->inTransaction(static fn (): bool => $store->lockRowById($id)), 'an expired row is locked too');
        self::assertFalse($store->inTransaction(static fn (): bool => $store->lockRowById('missing')));
        self::assertFalse($store->lockRowById(''));
        $sessions = $store->findSessionsByCredentialId('cred-a');
        self::assertSame([[$id, (string) $this->user->getId(), 'time', null]], array_map(static fn (ClientSessionRecord $s): array => [$s->id, $s->ownerId, $s->scopeFamily, $s->deviceKey], $sessions));
        self::assertSame([], $store->findSessionsByCredentialId(''));
        self::assertSame([], $store->findSessionsByCredentialId('cred-b'));
    }

    /**
     * Audit ZHS-1 (2.10.1): the locking read of a credential's sessions returns exactly what the plain read returns — the
     * credential's tokens (expired ones included), byte for byte, once each, in id order — and nothing for an empty,
     * unknown or look-alike credential.
     */
    public function testTheLockingCredentialReadIsTheCredentialsSessionsOnly(): void
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $other = $this->createUser('other@example.com');
        $auth->issueToken($this->user, ClientType::Desktop, 'cred-a');
        $auth->issueToken($this->user, ClientType::Desktop, 'cred-a');
        $auth->issueToken($other, ClientType::Desktop, 'cred-a');
        $auth->issueFamilyToken($this->user, ClientType::Desktop, 'cred-chat', 'chat', ['chat:read'], 'device-1');
        $auth->issueToken($this->user, ClientType::Desktop, 'CRED-A');
        $this->entityManager()->getConnection()->executeStatement("UPDATE time_track_client_tokens SET expires_at = ? WHERE credential_id = 'cred-a' AND user_id = ?", [new DateTimeImmutable('2020-01-01 00:00:00'), $other->getId()], [Types::DATETIME_IMMUTABLE]);
        $store = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $store);

        $locked = $store->inTransaction(static fn (): array => $store->lockSessionsByCredentialId('cred-a'));
        self::assertEquals($store->findSessionsByCredentialId('cred-a'), $locked, 'the same sessions as the plain read');
        self::assertCount(3, $locked, 'every token of the credential, an expired one included, whoever owns it');
        $ids    = array_map(static fn (ClientSessionRecord $s): string => $s->id, $locked);
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $ids, 'in id order, each once');
        self::assertSame(['cred-chat'], array_map(static fn (ClientSessionRecord $s): ?string => $s->credentialId, $store->inTransaction(static fn (): array => $store->lockSessionsByCredentialId('cred-chat'))));
        self::assertSame([], $store->lockSessionsByCredentialId(''));
        self::assertSame([], $store->inTransaction(static fn (): array => $store->lockSessionsByCredentialId('cred-b')));
        self::assertSame([], $store->inTransaction(static fn (): array => $store->lockSessionsByCredentialId('cred-a ')), 'a look-alike credential locks nothing');
    }

    /**
     * Audit ZHS-1 (2.10.1): with a custom store without {@see LockingCredentialClientTokenRepositoryInterface},
     * `revokeByCredential()` keeps the plain read of the credential's sessions and still ends the whole device.
     */
    public function testRevokingACredentialWithACustomStoreWithoutTheLockingReadStillEndsTheDevice(): void
    {
        $time = $this->login();
        $this->entityManager()->getConnection()->executeStatement("UPDATE time_track_client_tokens SET credential_id = 'app-cred-plain' WHERE scope_family = 'time'");
        $families = $this->families($this->exchange($time, ['chat', 'tasks']));
        $revoker  = self::getContainer()->get(ClientTokenRevoker::class);
        self::assertInstanceOf(ClientTokenRevoker::class, $revoker);
        $cascade = self::getContainer()->get(DeviceSessionCascade::class);
        self::assertInstanceOf(DeviceSessionCascade::class, $cascade);
        $doctrine = self::getContainer()->get(DoctrineOrmClientTokenRepository::class);
        self::assertInstanceOf(DoctrineOrmClientTokenRepository::class, $doctrine);
        $plain = new PlainDeviceClientTokenStore($doctrine);

        self::assertSame(1, ServiceCopy::with($revoker, ['deviceCascade' => ServiceCopy::with($cascade, ['tokens' => $plain])])->revokeByCredential('app-cred-plain', $this->user));
        self::assertSame(1, $plain->plainCredentialReads, 'the plain read of the credential\'s sessions');
        self::assertSame(1, $plain->plainReads, 'and of the device\'s');
        foreach ($families as $family) {
            $this->api('GET', '/api/time-track/v1/me/capabilities', null, $this->string($family, 'accessToken'));
            self::assertResponseStatusCodeSame(401);
        }
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'));
    }

    /**
     * Audit ZHK-L2: only a malformed body is 400; a host minter's InvalidArgumentException is not a validation error — it
     * propagates to the house error handling (a 500 in production, never a 400 echoing its message), and what the call
     * minted is revoked.
     */
    public function testAHostMintersInvalidArgumentIsNotA400(): void
    {
        $time                        = $this->login();
        $this->minter()->failFamily  = 'tasks';
        $this->minter()->failInvalid = true;
        $this->client->catchExceptions(false);

        try {
            $this->exchange($time, ['chat', 'tasks']);
            self::fail('expected the host failure to propagate');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('host detail: shard 7 rejected the label', $failure->getMessage());
        }
        self::assertSame([['xcred-1', 'chat']], $this->minter()->revoked);
        $this->clearEntityManagers();
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM time_track_client_tokens'), 'no family token committed');
    }

    /**
     * Audit ZHK-I2: a minted token never expires after the time token it was exchanged for.
     */
    public function testAMintedTokenNeverOutlivesTheTimeToken(): void
    {
        $time   = $this->login();
        $expiry = new DateTimeImmutable('+10 minutes');
        $this->entityManager()->getConnection()->executeStatement("UPDATE time_track_client_tokens SET expires_at = ? WHERE scope_family = 'time'", [$expiry], [Types::DATETIME_IMMUTABLE]);

        $families = $this->families($this->exchange($time, ['chat']));
        self::assertSame($this->tokenRow('time')->getExpiresAt()->getTimestamp(), (new DateTimeImmutable($this->string($families[0], 'expiresAt')))->getTimestamp());
        self::assertSame($this->tokenRow('time')->getExpiresAt()->getTimestamp(), $this->tokenRow('chat')->getExpiresAt()->getTimestamp());
    }

    /**
     * @param list<mixed> $families
     *
     * @return array<mixed>|null
     */
    private function exchange(string $token, array $families): ?array
    {
        return $this->api('POST', self::URI, ['families' => $families], $token);
    }

    /**
     * @param array<mixed>|null $body
     *
     * @return list<array<string, mixed>>
     */
    private function families(?array $body): array
    {
        self::assertIsArray($body);
        self::assertIsList($body['families'] ?? null, (string) json_encode($body));

        return $body['families'];
    }

    /**
     * @return list<array{0: string|null, 1: string|null, 2: string|null, 3: string|null}> family, credential, reason, device key
     */
    private function audit(ClientApiAuditAction $action): array
    {
        $seen = [];
        foreach ($this->events as $event) {
            // The login's own `token_issued` (no reason, no device key) is not the exchange's.
            if ($event->action === $action && ($event->reason !== null || $action === ClientApiAuditAction::TokenRevoked) && !in_array($event->reason, ['invalid_token', 'scope_family'], true)) {
                $seen[] = [$event->scopeFamily, $event->credentialId, $event->reason, $event->deviceKey];
            }
        }

        return $seen;
    }

    private function tokenRow(string $family): ClientToken
    {
        return $this->tokenRows($family)[0] ?? self::fail('no ' . $family . ' token');
    }

    /**
     * @return list<ClientToken>
     */
    private function tokenRows(string $family): array
    {
        $this->clearEntityManagers();
        $rows = $this->bundleEntityManager()->getRepository(ClientToken::class)->findBy(['scopeFamily' => $family], ['createdAt' => 'ASC']);

        return array_values($rows);
    }

    private function countRows(string $sql): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne($sql);
    }

    /**
     * @param array<mixed> $body
     */
    private function string(array $body, string $key): string
    {
        self::assertIsString($body[$key] ?? null, $key);

        return $body[$key];
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    private function service(): DeviceFamilyExchangeService
    {
        $service = self::getContainer()->get(DeviceFamilyExchangeService::class);
        self::assertInstanceOf(DeviceFamilyExchangeService::class, $service);
        self::assertInstanceOf(ClientAuthService::class, self::getContainer()->get(ClientAuthService::class));

        return $service;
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
