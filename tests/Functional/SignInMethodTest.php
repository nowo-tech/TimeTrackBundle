<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Client\SignInMethods;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\DeviceAuthorizationStatus;
use Nowo\TimeTrackBundle\Event\ClientApiEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\PersonalData\TimeTrackPersonalDataInterface;
use Nowo\TimeTrackBundle\Query\ClientAccessQueryInterface;
use Nowo\TimeTrackBundle\Query\ClientSessionView;
use Nowo\TimeTrackBundle\Query\ConnectedClientDevicesQueryInterface;
use Nowo\TimeTrackBundle\Query\ConnectedDeviceView;
use Nowo\TimeTrackBundle\Query\DeviceSignInView;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Stub\ExchangeCredentialMinter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_map;
use function sort;

use const SORT_STRING;

/**
 * Since 2.19.0 (Beacon #160): every client session records how it was started (`sign_in_method`): `app_password` for
 * `POST login`, `device_code` for the device flow, the host's own value for a request it approves for a person who
 * signed in directly; the exchange and the update credential inherit the device's value. Sessions stored before 2.19.0
 * are listed and exported as `unknown`. Runs on SQLite and, with `TIME_TRACK_TEST_DATABASE_URL`, on MySQL, MariaDB and
 * PostgreSQL.
 */
final class SignInMethodTest extends FunctionalTestCase
{
    private string $deviceCode = '';

    /** @var list<string> */
    private array $audit = [];

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'device_flow' => [
                    'enabled'        => true,
                    'exchange'       => ['enabled' => true],
                    'scope_families' => ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations']]],
                ],
                'credential_issuer' => ExchangeCredentialMinter::class,
                'update_credential' => ['enabled' => true],
                'sign_in_methods'   => ['app_password', 'device_code', 'browser', 'password', 'sso'],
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
            $this->audit[] = $event->action->value . ':' . $event->scopeFamily;
        });
    }

    public function testPasswordLoginRecordsAppPasswordAndTheExchangeAndUpdateCredentialInheritIt(): void
    {
        $body = $this->api('POST', '/api/time-track/v1/login', ['username' => 'person@example.com', 'password' => 'secret', 'clientType' => 'desktop']);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertIsString($body['token'] ?? null);
        self::assertIsString($body['update_credential'] ?? null, 'the desktop update credential is issued too');

        $exchange = $this->api('POST', '/api/time-track/v1/device/exchange', ['families' => ['chat']], $body['token']);
        self::assertResponseIsSuccessful();
        self::assertIsArray($exchange);

        self::assertSame(['chat:app_password', 'desktop_update:app_password', 'time:app_password'], $this->storedMethods());
        $sessions = $this->sessions();
        self::assertNotSame([], $sessions);
        foreach ($sessions as $session) {
            self::assertSame(SignInMethods::APP_PASSWORD, $session->signInMethod);
            self::assertSame(SignInMethods::APP_PASSWORD, $session->signInMethodLabel());
        }
    }

    public function testTheServiceLoginRecordsAppPassword(): void
    {
        $result = $this->auth()->login('person@example.com', 'secret', ClientType::Extension);
        self::assertIsArray($result);
        self::assertSame(['time:app_password'], $this->storedMethods());
    }

    public function testTheDeviceFlowRecordsDeviceCodeOnEveryFamily(): void
    {
        $request = $this->started([new DeviceScopeRequest('time', ['timer:read']), new DeviceScopeRequest('chat', ['chat:read'])]);
        $this->devices()->approve($request, $this->user, null, ['time', 'chat']);
        self::assertSame(SignInMethods::DEVICE_CODE, $this->reload($request)->getSignInMethod());

        self::assertSame(['device_code'], $this->devicesListed());
        foreach (['time', 'chat'] as $family) {
            self::assertNotNull($this->devices()->poll($this->deviceCode, null, $family)->token);
        }
        self::assertSame(['chat:device_code', 'time:device_code'], $this->storedMethods());
    }

    public function testTheUpdateCredentialOfADeviceFlowSessionInheritsDeviceCode(): void
    {
        $request = $this->started([new DeviceScopeRequest('time', ['timer:read'])]);
        $this->devices()->approve($request, $this->user);

        $body = $this->api('POST', '/api/time-track/v1/device/token', ['deviceCode' => $this->deviceCode]);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body);
        self::assertIsString($body['update_credential'] ?? null, 'the desktop update credential is issued too');
        self::assertSame(['desktop_update:device_code', 'time:device_code'], $this->storedMethods());
    }

    public function testTheHostPassesItsOwnMethodForASingleFamilyRequest(): void
    {
        $request = $this->started([new DeviceScopeRequest('time', ['timer:read'])]);
        $this->devices()->approve($request, $this->user, null, ['time'], signInMethod: SignInMethods::BROWSER);
        self::assertNotNull($this->devices()->poll($this->deviceCode, null)->token);
        self::assertSame(['time:browser'], $this->storedMethods());

        $second = $this->started([new DeviceScopeRequest('time', ['timer:read']), new DeviceScopeRequest('chat', ['chat:read'])]);
        $this->devices()->approve($second, $this->user, null, ['time', 'chat'], signInMethod: 'sso');
        self::assertNotNull($this->devices()->poll($this->deviceCode, null, 'chat')->token);
        self::assertNotNull($this->devices()->poll($this->deviceCode, null, 'time')->token);
        self::assertSame(['chat:sso', 'time:browser', 'time:sso'], $this->storedMethods(), 'a configured host value, on every family of the request');
    }

    public function testAnUnknownMethodDecidesNothing(): void
    {
        $request     = $this->started([new DeviceScopeRequest('time', ['timer:read'])]);
        $this->audit = [];
        foreach (['magic_link', 'unknown', 'Browser', ''] as $method) {
            try {
                $this->devices()->approve($request, $this->user, signInMethod: $method);
                self::fail('refused: ' . $method);
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString('Unknown sign-in method', $refused->getMessage());
            }
        }
        self::assertSame(DeviceAuthorizationStatus::Pending, $this->reload($request)->getStatus());
        self::assertNull($this->reload($request)->getSignInMethod());
        self::assertSame([], $this->storedMethods());
        self::assertSame([], $this->audit, 'a refused value audits nothing');

        $this->expectException(InvalidArgumentException::class);
        $this->auth()->issueToken($this->user, ClientType::Desktop, null, null, 'magic_link');
    }

    public function testIssueFamilyTokenKeepsAnInheritedValueButRefusesAMalformedOne(): void
    {
        // A value removed from client_api.sign_in_methods since the device signed in is kept (well-formed).
        $this->auth()->issueFamilyToken($this->user, ClientType::Desktop, null, 'time', ['timer:read'], signInMethod: 'retired_method');
        self::assertSame(['time:retired_method'], $this->storedMethods());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Malformed sign-in method');
        $this->auth()->issueFamilyToken($this->user, ClientType::Desktop, null, 'time', ['timer:read'], signInMethod: 'Not Valid');
    }

    public function testOlderSessionsAreListedAndExportedAsUnknown(): void
    {
        $this->auth()->issueToken($this->user, ClientType::Desktop);
        $this->started([new DeviceScopeRequest('time', ['timer:read'])]);

        $sessions = $this->sessions();
        self::assertCount(1, $sessions);
        self::assertNull($sessions[0]->signInMethod);
        self::assertSame('unknown', $sessions[0]->signInMethodLabel());

        $devices = self::getContainer()->get(ConnectedClientDevicesQueryInterface::class);
        self::assertInstanceOf(ConnectedClientDevicesQueryInterface::class, $devices);
        self::assertSame(['unknown'], array_map(static fn (ConnectedDeviceView $device): string => $device->signInMethodLabel(), $devices->devicesOf((string) $this->user->getId())));

        $personalData = self::getContainer()->get(TimeTrackPersonalDataInterface::class);
        self::assertInstanceOf(TimeTrackPersonalDataInterface::class, $personalData);
        $export = $personalData->export((string) $this->user->getId());
        self::assertIsArray($export['clientSessions'][0] ?? null);
        self::assertSame('unknown', $export['clientSessions'][0]['signInMethod'] ?? null);
        self::assertSame([], $export['deviceSignIns'], 'a pending request has no owner yet');

        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorInterface::class, $translator);
        self::assertSame('Unknown', $translator->trans(SignInMethods::translationKeyOf(null), [], 'NowoTimeTrackBundle', 'en'));
        self::assertSame('Desconocido', $translator->trans(SignInMethods::translationKeyOf(null), [], 'NowoTimeTrackBundle', 'es'));
        self::assertSame('Navigateur', $translator->trans(SignInMethods::translationKeyOf('browser'), [], 'NowoTimeTrackBundle', 'fr'));
    }

    public function testTheExportCarriesTheApprovedRequestsMethod(): void
    {
        $request = $this->started([new DeviceScopeRequest('time', ['timer:read'])]);
        $this->devices()->approve($request, $this->user, signInMethod: SignInMethods::PASSWORD);

        $personalData = self::getContainer()->get(TimeTrackPersonalDataInterface::class);
        self::assertInstanceOf(TimeTrackPersonalDataInterface::class, $personalData);
        $export = $personalData->export((string) $this->user->getId());
        self::assertIsArray($export['deviceSignIns'][0] ?? null);
        self::assertSame('password', $export['deviceSignIns'][0]['signInMethod'] ?? null);
    }

    /**
     * @param non-empty-list<DeviceScopeRequest> $families
     */
    private function started(array $families): DeviceAuthorization
    {
        $grant            = $this->devices()->startFamilies(ClientType::Desktop, 'Laptop', $families);
        $this->deviceCode = $grant->deviceCode;
        $request          = $this->bundleEntityManager()->getRepository(DeviceAuthorization::class)->findOneBy(['deviceCodeHash' => DeviceAuthorizationService::hash($grant->deviceCode)]);
        self::assertInstanceOf(DeviceAuthorization::class, $request);

        return $request;
    }

    private function reload(DeviceAuthorization $request): DeviceAuthorization
    {
        $this->clearEntityManagers();
        $found = $this->bundleEntityManager()->find(DeviceAuthorization::class, $request->getId());
        self::assertInstanceOf(DeviceAuthorization::class, $found);

        return $found;
    }

    /**
     * The sign-in method label of each device request the user owns.
     *
     * @return list<string>
     */
    private function devicesListed(): array
    {
        $query = self::getContainer()->get(ClientAccessQueryInterface::class);
        self::assertInstanceOf(ClientAccessQueryInterface::class, $query);

        return array_map(static fn (DeviceSignInView $device): string => $device->signInMethodLabel(), $query->deviceSignInsOf((string) $this->user->getId()));
    }

    /**
     * `family:method` of every stored token, sorted.
     *
     * @return list<string>
     */
    private function storedMethods(): array
    {
        $this->clearEntityManagers();
        $methods = array_map(static fn (ClientToken $token): string => $token->getScopeFamily() . ':' . SignInMethods::labelOf($token->getSignInMethod()), $this->bundleEntityManager()->getRepository(ClientToken::class)->findAll());
        sort($methods, SORT_STRING);

        return $methods;
    }

    /**
     * @return list<ClientSessionView>
     */
    private function sessions(): array
    {
        $query = self::getContainer()->get(ClientAccessQueryInterface::class);
        self::assertInstanceOf(ClientAccessQueryInterface::class, $query);

        return $query->sessionsOf((string) $this->user->getId());
    }

    private function devices(): DeviceAuthorizationService
    {
        $devices = self::getContainer()->get(DeviceAuthorizationService::class);
        self::assertInstanceOf(DeviceAuthorizationService::class, $devices);

        return $devices;
    }

    private function auth(): ClientAuthService
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);

        return $auth;
    }
}
