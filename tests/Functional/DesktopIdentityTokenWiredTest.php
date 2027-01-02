<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Fixtures\IdentityScope\Host\FullProfile;
use Nowo\TimeTrackBundle\Tests\Fixtures\IdentityScope\Host\RoleDirectory;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientCapabilitiesProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientContextPolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientSeasonSource;
use Nowo\TimeTrackBundle\Tests\Stub\StubLeaveProvider;
use Nowo\TimeTrackBundle\Tests\Stub\StubWorkdayProvider;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Symfony\Component\HttpKernel\KernelInterface;

use function array_column;
use function array_key_exists;
use function array_keys;

/**
 * Since 2.18.0 (audits ZWB-v-1, ZWB-v-2, ZWB-v-6): with a host that wires every optional part of `GET me` — working
 * hours, days off with leave, privacy, a context policy, a season source, the workday and leave providers — an
 * identity-only desktop token gets none of them and the host providers are not asked, while a member token still gets
 * them all. A `time` token whose effective list holds no time-data scope passes no "any valid token" check.
 */
final class DesktopIdentityTokenWiredTest extends FunctionalTestCase
{
    /** An https request origin (the season is sent on https only). */
    private const HTTPS = ['HTTPS' => 'on', 'HTTP_HOST' => 'beacon.test'];

    /** A member desktop's scopes. */
    private const MEMBER = [ClientScope::TimerRead, ClientScope::TimerWrite, ClientScope::TasksRead, ClientScope::EntriesRead, ClientScope::WorkdayRead];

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
                'identity_scope'   => ['enabled' => true],
                'rate_limit'       => ['per_token' => 0, 'per_ip' => 0],
                'profile_provider' => FullProfile::class,
                'workday_provider' => StubWorkdayProvider::class,
                'leave_provider'   => StubLeaveProvider::class,
                // Since 2.18.1: the links that follow `workday:read`.
                'links_working_time_route' => 'nowo_time_track_index',
                'links_leave_route'        => 'nowo_time_track_index',
                'context'                  => ['policy' => StubClientContextPolicy::class, 'header' => 'X-Beacon-Context'],
                'season'                   => ['provider' => StubClientSeasonSource::class],
                'capabilities'             => ['provider' => StubClientCapabilitiesProvider::class],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->service(RoleDirectory::class)->reset();
        $this->service(StubClientCapabilitiesProvider::class)->reset();
        $this->service(StubClientContextPolicy::class)->reset();
        $this->service(StubClientSeasonSource::class)->reset();
        $this->service(FullProfile::class)->reset();
    }

    public function testAMemberGetsEveryWiredPart(): void
    {
        $me = $this->api('GET', '/api/time-track/v1/me', null, $this->token(self::MEMBER), self::HTTPS);
        self::assertResponseIsSuccessful();

        self::assertSame('UTC', $me['workingHours']['timezone'] ?? null);
        self::assertContains('leave', array_column((array) ($me['daysOff'] ?? []), 'kind'), 'the leave day');
        self::assertSame('3', $me['privacy']['version'] ?? null);
        self::assertNotEmpty($me['contexts'] ?? null);
        self::assertArrayHasKey('context', $me);
        self::assertIsArray($me['season'] ?? null);
        self::assertTrue($me['features']['season'] ?? null);
        self::assertArrayHasKey('leave', $me['features'] ?? []);
        self::assertArrayHasKey('idle_check', $me['limits'] ?? []);
        self::assertSame(['workingHours', 'daysOff', 'privacy'], $this->service(FullProfile::class)->asked);
        self::assertCount(1, $this->service(StubClientSeasonSource::class)->asked);
    }

    public function testAnIdentityOnlyTokenGetsNoneOfThemAndNoProviderIsAsked(): void
    {
        $me = $this->api('GET', '/api/time-track/v1/me', null, $this->token([ClientScope::IdentityRead]), self::HTTPS);
        self::assertResponseIsSuccessful();

        self::assertSame(['identity:read'], $me['scopes'] ?? null);
        self::assertSame('person@example.com', $me['identifier'] ?? null);
        self::assertSame('Ana Person', $me['displayName'] ?? null);
        self::assertArrayHasKey('locale', $me);
        foreach (['workingHours', 'daysOff', 'timesheet', 'meetings'] as $key) {
            self::assertArrayHasKey($key, $me);
            self::assertNull($me[$key], $key);
        }
        foreach (['privacy', 'season', 'monitoring'] as $key) {
            self::assertArrayNotHasKey($key, $me, $key);
        }
        // Since 2.18.1 (Beacon #797 AC-6, contract §5.4): the person's own contexts and the current one.
        self::assertSame([['key' => 'personal', 'label' => 'Personal'], ['key' => 'org:acme', 'label' => 'Acme']], $me['contexts'] ?? null);
        self::assertTrue(array_key_exists('context', $me) && $me['context'] === null, 'context: null without the header');
        self::assertSame(['backdate'], array_keys((array) ($me['limits'] ?? [])), 'no idle_check');
        self::assertFalse($me['features']['season'] ?? null);
        self::assertFalse($me['features']['leave'] ?? null);
        self::assertFalse($me['features']['workday'] ?? null);
        self::assertSame(['calendars' => null, 'workingTime' => null, 'leave' => null], $me['links'] ?? null);

        self::assertSame([], $this->service(FullProfile::class)->asked, 'no time-data question to the host');
        self::assertSame([], $this->service(StubClientSeasonSource::class)->asked);
    }

    /**
     * Since 2.18.1 (Beacon #797 AC-6): an identity-only token's contexts are the person's own memberships, from the same
     * policy as the full body, and `context` is the one the request named (checked by the guard like any request).
     */
    public function testAnIdentityOnlyTokenGetsThePersonsOwnContexts(): void
    {
        $token = $this->token([ClientScope::IdentityRead]);
        $me    = $this->api('GET', '/api/time-track/v1/me', null, $token, self::HTTPS + ['HTTP_X_BEACON_CONTEXT' => 'org:acme']);
        self::assertResponseIsSuccessful();
        self::assertSame('org:acme', $me['context'] ?? null);
        self::assertSame(['personal', 'org:acme'], array_column((array) ($me['contexts'] ?? []), 'key'));
        foreach ((array) $me['contexts'] as $context) {
            self::assertSame(['key', 'label'], array_keys((array) $context), 'a key and a label, nothing else');
        }

        // Another person's membership is not listed, and a context the person may not use is refused.
        $this->service(StubClientContextPolicy::class)->members = [];
        $me                                                     = $this->api('GET', '/api/time-track/v1/me', null, $token, self::HTTPS);
        self::assertSame([['key' => 'personal', 'label' => 'Personal']], $me['contexts'] ?? null);
        self::assertSame('context_forbidden', $this->api('GET', '/api/time-track/v1/me', null, $token, self::HTTPS + ['HTTP_X_BEACON_CONTEXT' => 'org:acme'])['error'] ?? null);

        self::assertSame([], $this->service(FullProfile::class)->asked, 'still no time-data question to the host');
    }

    /**
     * Since 2.18.1 (Beacon #797 AC-6): a desktop token from an older sign-in (no `workday:read`, no `timer:write`) keeps
     * the host's true features — Desktop's cue to offer "Approve again" — while the routes still refuse it and the time
     * data of the body still follows its scopes.
     */
    public function testAnOldSignInTokenKeepsTheHostsFeaturesButNotTheRoutes(): void
    {
        $token = $this->token([ClientScope::TimerRead, ClientScope::TasksRead, ClientScope::EntriesRead]);
        $me    = $this->api('GET', '/api/time-track/v1/me', null, $token, self::HTTPS);
        self::assertResponseIsSuccessful();
        self::assertSame(['timer:read', 'tasks:read', 'entries:read'], $me['scopes'] ?? null);
        foreach (['workday', 'leave', 'start_backdate', 'stop_backdate', 'idle_reassign', 'idle_check', 'season'] as $feature) {
            self::assertTrue($me['features'][$feature] ?? null, $feature);
        }
        self::assertSame(['calendars' => null, 'workingTime' => null, 'leave' => null], $me['links'] ?? null, 'the working-time and leave links need workday:read');
        self::assertArrayHasKey('idle_check', $me['limits'] ?? []);

        $this->api('GET', '/api/time-track/v1/workday', null, $token, self::HTTPS);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Bearer error="insufficient_scope", scope="workday:read"', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        self::assertSame('insufficient_scope', $this->api('POST', '/api/time-track/v1/timer/start', ['taskId' => 'task-1', 'clientType' => 'desktop'], $token, self::HTTPS)['error'] ?? null);

        // The full scopes: the same features, and now the link.
        $full = $this->api('GET', '/api/time-track/v1/me', null, $this->token(self::MEMBER), self::HTTPS);
        self::assertSame($me['features'], $full['features'] ?? null, 'features do not depend on the scopes');
        self::assertIsString($full['links']['workingTime'] ?? null);
        self::assertIsString($full['links']['leave'] ?? null);
    }

    /** Audit ZWB-v-2: an effective list without a time-data scope passes no "any valid token" check. */
    public function testATokenLeftWithoutATimeDataScopePassesNoAnyTokenCheck(): void
    {
        $guard  = $this->service(ClientApiGuard::class);
        $stored = $this->token([]);
        self::assertSame('insufficient_scope', $guard->check($stored, '127.0.0.1', 'time')->error, 'a token stored with [] while the option is on');

        $extension = $this->token([ClientScope::TimerRead], ClientType::Extension);
        self::assertNull($guard->check($extension, '127.0.0.1', 'time')->error);
        $this->service(RoleDirectory::class)->dropped = ['timer:read'];
        self::assertSame('insufficient_scope', $guard->check($extension, '127.0.0.1', 'time')->error, 'narrowed to nothing by the port');
    }

    /**
     * @param list<ClientScope> $scopes
     */
    private function token(array $scopes, ClientType $clientType = ClientType::Desktop): string
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);

        return (string) $this->service(ClientAuthService::class)->issueToken($user, $clientType, null, $scopes)['token'];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
