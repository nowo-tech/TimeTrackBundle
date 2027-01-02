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
                'context'          => ['policy' => StubClientContextPolicy::class, 'header' => 'X-Beacon-Context'],
                'season'           => ['provider' => StubClientSeasonSource::class],
                'capabilities'     => ['provider' => StubClientCapabilitiesProvider::class],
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
        foreach (['privacy', 'contexts', 'context', 'season', 'monitoring'] as $key) {
            self::assertArrayNotHasKey($key, $me, $key);
        }
        self::assertSame(['backdate'], array_keys((array) ($me['limits'] ?? [])), 'no idle_check');
        self::assertFalse($me['features']['season'] ?? null);
        self::assertFalse($me['features']['leave'] ?? null);
        self::assertFalse($me['features']['workday'] ?? null);
        self::assertSame(['calendars' => null, 'workingTime' => null, 'leave' => null], $me['links'] ?? null);

        self::assertSame([], $this->service(FullProfile::class)->asked, 'no time-data question to the host');
        self::assertSame([], $this->service(StubClientSeasonSource::class)->asked);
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
