<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\AlwaysActiveClientCredentialState;
use Nowo\TimeTrackBundle\Client\ClientApiAuditor;
use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Client\ClientResponseFactory;
use Nowo\TimeTrackBundle\Client\ConfigClientApiSettingsProvider;
use Nowo\TimeTrackBundle\Client\ConfigDeviceScopeFamilyProvider;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyProviderInterface;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Dto\ClientSessionRecord;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryClientTokenRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

use const DATE_ATOM;

/**
 * Since 2.15.0 (Beacon spec 318, K2; decision D-20261221-09 §6): a scope family may set its own session windows, idle
 * and cap. They only shorten, apply at issue (sliding on or off), on each slide and on each read — so a token issued
 * before they were set is refused once past them. Families without windows, and `time`, keep the `clients.*` windows.
 */
final class ClientSessionFamilyTtlTest extends TestCase
{
    private const NOW = '2026-12-23 10:00:00';

    private const DAY = 86_400;

    private MockClock $clock;

    private InMemoryClientTokenRepository $tokens;

    protected function setUp(): void
    {
        $this->clock  = new MockClock(self::NOW);
        $this->tokens = new InMemoryClientTokenRepository($this->clock);
    }

    public function testAFamilyWithoutWindowsKeepsTheGlobalOnes(): void
    {
        $service = $this->service($this->sliding(), 30 * self::DAY, ['session_idle_ttl' => null]);

        self::assertSame($this->at('+30 days'), $this->issue($service, 'chat')['expiresAt']);
        self::assertSame($this->at('+30 days'), $this->issue($service, 'vault')['expiresAt'], 'no window set: as up to 2.14');
        self::assertSame($this->at('+30 days'), $this->issue($this->service($this->sliding(), 30 * self::DAY, null), 'vault')['expiresAt'], 'no registry: as up to 2.14');
    }

    public function testTheVaultFamilyIsIssuedForItsIdleWindowAndSlidesWithinItsCap(): void
    {
        $service = $this->service($this->sliding(), 30 * self::DAY);

        self::assertSame($this->at('+7 days'), $this->issue($service, 'vault')['expiresAt']);
        self::assertSame($this->at('+30 days'), $this->issue($service, 'chat')['expiresAt'], 'the other families keep 30 days');
        self::assertSame($this->at('+30 days'), $service->issueToken(new TestUser('7', 'ttl@example.com'), ClientType::Desktop)['expiresAt'], 'time keeps 30 days');

        $used = $this->token('vault', '-10 days', '+1 hour', '-1 hour', 'vault-used-probe');
        self::assertTrue($service->slideExpiry($used));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +7 days'), $used->getExpiresAt());

        $old = $this->token('vault', '-25 days', '+1 hour', '-1 hour', 'vault-old-probe');
        self::assertTrue($service->slideExpiry($old));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -25 days +30 days'), $old->getExpiresAt(), 'never past issued + 30 days');

        $chat = $this->token('chat', '-25 days', '+1 hour', '-1 hour', 'chat-slide-probe');
        self::assertTrue($service->slideExpiry($chat));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +30 days'), $chat->getExpiresAt());
    }

    public function testWithoutSlidingTheFamilyWindowsBoundTheFixedExpiry(): void
    {
        $service = $this->service(new ConfigClientApiSettingsProvider(), 90 * self::DAY);

        self::assertSame($this->at('+7 days'), $this->issue($service, 'vault')['expiresAt']);
        self::assertSame($this->at('+90 days'), $this->issue($service, 'chat')['expiresAt']);
        self::assertSame($this->at('+3 days'), $this->issue($this->service(new ConfigClientApiSettingsProvider(), 3 * self::DAY), 'vault')['expiresAt'], 'token_ttl shorter: token_ttl');

        $capOnly = $this->service(new ConfigClientApiSettingsProvider(), 90 * self::DAY, ['session_absolute_ttl' => 2 * self::DAY]);
        self::assertSame($this->at('+2 days'), $this->issue($capOnly, 'vault')['expiresAt']);
        self::assertSame($this->at('+1 day'), $capOnly->issueFamilyToken(new TestUser('7', 'ttl@example.com'), ClientType::Desktop, null, 'vault', ['vault:read'], notAfter: new DateTimeImmutable(self::NOW . ' +1 day'))['expiresAt'], 'the exchange bound still applies');
    }

    public function testAFamilyWindowNeverLengthens(): void
    {
        $service = $this->service(new ConfigClientApiSettingsProvider(sessionIdleTtlSeconds: self::DAY, sessionAbsoluteTtlSeconds: 2 * self::DAY, sessionSliding: true), 30 * self::DAY, ['session_idle_ttl' => 7 * self::DAY, 'session_absolute_ttl' => 30 * self::DAY]);

        self::assertSame($this->at('+2 days'), $this->issue($service, 'vault')['expiresAt']);
        $token = $this->token('vault', '-1 hour', '+1 hour', '-1 hour');
        self::assertTrue($service->slideExpiry($token));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 day'), $token->getExpiresAt());

        $stored = $this->token('vault', '-1 hour', '+1 hour', null, 'vault-short-probe');
        self::assertEquals($stored->getExpiresAt(), $service->effectiveExpiryOf($stored), 'never later than the stored expiry');
    }

    public function testATokenIssuedBeforeTheWindowsIsRefusedOncePastThem(): void
    {
        $service = $this->service($this->sliding(), 30 * self::DAY);

        $this->token('vault', '-31 days', '+59 days', '-1 hour', 'vault-cap-probe');
        self::assertNull($service->findToken('vault-cap-probe'), 'past issued + 30 days');

        $this->token('vault', '-10 days', '+20 days', '-8 days', 'vault-idle-probe');
        self::assertNull($service->findToken('vault-idle-probe'), 'unused for 8 days');
        self::assertNull($service->resolveUser('vault-idle-probe'));

        $this->token('vault', '-8 days', '+22 days', null, 'vault-never-used-probe');
        self::assertNull($service->findToken('vault-never-used-probe'), 'never used: idle from the issue time');

        $live = $this->token('vault', '-10 days', '+20 days', '-6 days', 'vault-live-probe');
        self::assertSame($live, $service->findToken('vault-live-probe'));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -6 days +7 days'), $service->effectiveExpiryOf($live));

        $chat = $this->token('chat', '-31 days', '+59 days', '-8 days', 'chat-probe');
        self::assertSame($chat, $service->findToken('chat-probe'), 'a family without windows keeps its stored expiry');
        $time = $this->token(DeviceScopeFamily::TIME, '-31 days', '+59 days', '-8 days', 'time-probe');
        self::assertSame($time, $service->findToken('time-probe'));
    }

    public function testTheRegistryIsNotAskedForTimeNorForUpdateCredentials(): void
    {
        $throwing = new class implements DeviceScopeFamilyProviderInterface {
            public function scopeFamilies(): iterable
            {
                throw new RuntimeException('asked');
            }
        };
        $service = new ClientAuthService($this->createStub(ClientAuthenticatorInterface::class), $this->tokens, 3600, null, $this->clock, settingsProvider: $this->sliding(), families: new DeviceScopeFamilyRegistry([$throwing]));

        $time = $this->token(DeviceScopeFamily::TIME, '-1 day', '+1 hour', null, 'time-only-probe');
        self::assertSame($time, $service->findToken('time-only-probe'));
        self::assertEquals($time->getExpiresAt(), $service->effectiveExpiryOf($time));
        $update = $this->token(DesktopUpdateCredentials::FAMILY, '-1 day', '+1 hour', null, 'update-probe');
        self::assertEquals($update->getExpiresAt(), $service->effectiveExpiryOf($update));
        self::assertSame($this->at('+1 hour'), $service->issueToken(new TestUser('7', 'ttl@example.com'), ClientType::Desktop)['expiresAt']);
    }

    public function testAnUnregisteredFamilyKeepsItsStoredExpiry(): void
    {
        $service = $this->service($this->sliding(), 30 * self::DAY);
        $notes   = $this->token('notes', '-31 days', '+1 day', '-8 days', 'notes-probe');

        self::assertEquals($notes->getExpiresAt(), $service->effectiveExpiryOf($notes));
    }

    /** Audit ZPH-1: a token minted by the exchange inherits the device's session of the family. */
    public function testAnExchangedTokenInheritsTheDevicesSession(): void
    {
        $service = $this->service($this->sliding(), 30 * self::DAY);
        $issued  = $service->issueFamilyToken(new TestUser('7', 'ttl@example.com'), ClientType::Desktop, null, 'vault', ['vault:read'], originIssuedAt: new DateTimeImmutable(self::NOW . ' -25 days'), lastUsedAt: new DateTimeImmutable(self::NOW . ' -6 days'));
        self::assertSame($this->at('-6 days +7 days'), $issued['expiresAt'], 'idle from the inherited last use');
        $row = $service->findToken($issued['token']);
        self::assertInstanceOf(ClientToken::class, $row);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -25 days'), $row->getOriginIssuedAt());
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -25 days'), $row->getSessionOriginAt());
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -6 days'), $row->getLastUsedAt());

        $capped = $service->issueFamilyToken(new TestUser('7', 'ttl@example.com'), ClientType::Desktop, null, 'vault', ['vault:read'], originIssuedAt: new DateTimeImmutable(self::NOW . ' -29 days'));
        self::assertSame($this->at('-29 days +30 days'), $capped['expiresAt'], 'the cap counts from the inherited start');

        $chat    = $service->issueFamilyToken(new TestUser('7', 'ttl@example.com'), ClientType::Desktop, null, 'chat', ['chat:read'], originIssuedAt: new DateTimeImmutable(self::NOW . ' -29 days'), lastUsedAt: new DateTimeImmutable(self::NOW . ' -6 days'));
        $chatRow = $service->findToken($chat['token']);
        self::assertInstanceOf(ClientToken::class, $chatRow);
        self::assertNull($chatRow->getOriginIssuedAt(), 'a family without windows carries nothing');
        self::assertNull($chatRow->getLastUsedAt());

        $future = $service->issueFamilyToken(new TestUser('7', 'ttl@example.com'), ClientType::Desktop, null, 'vault', ['vault:read'], originIssuedAt: new DateTimeImmutable(self::NOW . ' +1 day'), lastUsedAt: new DateTimeImmutable(self::NOW . ' +1 day'));
        self::assertSame($this->at('+7 days'), $future['expiresAt'], 'a start or a use in the future counts as now');
    }

    public function testTheCarriedStartBoundsTheSlideAndTheRead(): void
    {
        $service = $this->service($this->sliding(), 30 * self::DAY);
        $token   = new ClientToken(ClientAuthService::hashToken('vault-origin-probe'), new DateTimeImmutable(self::NOW . ' +1 hour'), new TestUser('7', 'ttl@example.com'), ClientType::Desktop, new DateTimeImmutable(self::NOW . ' -1 day'), null, [], 'vault', null, null, new DateTimeImmutable(self::NOW . ' -29 days'), new DateTimeImmutable(self::NOW . ' -1 hour'));
        $this->tokens->save($token);

        self::assertTrue($service->slideExpiry($token));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -29 days +30 days'), $token->getExpiresAt());
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 day'), $service->effectiveExpiryOf($token));

        $this->clock->modify('+1 day');
        self::assertNull($service->findToken('vault-origin-probe'), 'past the cap from the carried start');

        $later = new ClientToken(ClientAuthService::hashToken('origin-later-probe'), new DateTimeImmutable(self::NOW . ' +1 day'), new TestUser('7', 'ttl@example.com'), ClientType::Desktop, new DateTimeImmutable(self::NOW), null, [], 'vault', null, null, new DateTimeImmutable(self::NOW . ' +1 hour'));
        self::assertNull($later->getOriginIssuedAt(), 'a start after the issue time is not kept');
    }

    public function testTheLineageOfAnExchange(): void
    {
        $service = $this->service($this->sliding(), 30 * self::DAY);
        $time    = new ClientToken(ClientAuthService::hashToken('time-origin-probe'), new DateTimeImmutable(self::NOW . ' +1 day'), new TestUser('7', 'ttl@example.com'), ClientType::Desktop, new DateTimeImmutable(self::NOW . ' -20 days'));
        $session = static fn (string $family, ?string $issued, ?string $lastUsed = null, ?string $expires = '+1 day', ?string $origin = null): ClientSessionRecord => new ClientSessionRecord(
            'id-' . $family . $issued . $lastUsed,
            '7',
            null,
            ClientType::Desktop,
            $family,
            'device',
            [],
            $expires === null ? null : new DateTimeImmutable(self::NOW . ' ' . $expires),
            $issued === null ? null : new DateTimeImmutable(self::NOW . ' ' . $issued),
            $lastUsed === null ? null : new DateTimeImmutable(self::NOW . ' ' . $lastUsed),
            $origin === null ? null : new DateTimeImmutable(self::NOW . ' ' . $origin),
        );

        self::assertSame(['originIssuedAt' => null, 'lastUsedAt' => null], $service->exchangeLineage('chat', $time, [$session('chat', '-1 day')]), 'no windows: nothing inherited');
        self::assertEquals(['originIssuedAt' => new DateTimeImmutable(self::NOW . ' -20 days'), 'lastUsedAt' => null], $service->exchangeLineage('vault', $time, [$session('chat', '-1 day'), $session('vault', null)]), 'no known token of the family: the time token\'s start');
        self::assertEquals(
            ['originIssuedAt' => new DateTimeImmutable(self::NOW . ' -5 days'), 'lastUsedAt' => new DateTimeImmutable(self::NOW . ' -1 day')],
            $service->exchangeLineage('vault', $time, [$session('vault', '-10 days', '-2 days', '+1 day', '-15 days'), $session('vault', '-5 days', '-1 day', null)]),
            'the latest start and last use among the live tokens',
        );
        self::assertNull($service->exchangeLineage('vault', $time, [$session('vault', '-10 days', '-8 days')]), 'only a token unused past the idle window');
        self::assertNull($service->exchangeLineage('vault', $time, [$session('vault', '-1 day', '-1 hour', '-1 second')]), 'only a token past its stored expiry');
        self::assertNull($service->exchangeLineage('vault', $time, [$session('vault', '-2 days', '-1 hour', '+1 day', '-31 days')]), 'only a token past the cap from its carried start');

        $old = new ClientToken(ClientAuthService::hashToken('time-old-probe'), new DateTimeImmutable(self::NOW . ' +1 day'), new TestUser('7', 'ttl@example.com'), ClientType::Desktop, new DateTimeImmutable(self::NOW . ' -31 days'));
        self::assertNull($service->exchangeLineage('vault', $old, []), 'a time session older than the cap');
    }

    /** Audit ZPH-2: a refused request never touches the last use, so it never keeps a family's idle window open. */
    public function testARefusedRequestDoesNotExtendTheIdleWindow(): void
    {
        $settings = $this->sliding();
        $service  = $this->service($settings, 30 * self::DAY);
        $limiter  = new ClientApiRateLimiter(new ArrayAdapter(), $this->clock);
        $guard    = new ClientApiGuard($service, new ClientResponseFactory([], 'prod', false, $settings), $limiter, $settings, new AlwaysActiveClientCredentialState(), new ClientApiAuditor(new EventDispatcher(), $limiter, 60, $this->clock));
        $token    = $this->token('vault', '-10 days', '+50 days', '-6 days', 'vault-refused-probe');

        self::assertSame('insufficient_scope', $guard->check('vault-refused-probe', '203.0.113.5', DeviceScopeFamily::TIME)->error, 'another family');
        self::assertSame('insufficient_scope', $guard->check('vault-refused-probe', '203.0.113.5', 'vault', 'vault:reveal')->error, 'a scope it lacks');
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -6 days'), $token->getLastUsedAt());
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +50 days'), $token->getExpiresAt());

        $this->clock->modify('+2 days');
        self::assertSame('invalid_token', $guard->check('vault-refused-probe', '203.0.113.5', 'vault')->error, 'unused for 8 days');
    }

    /** Audit ZPH-2: a request that passes every check touches the last use and slides. */
    public function testAnAcceptedRequestTouchesAndSlides(): void
    {
        $settings = $this->sliding();
        $limiter  = new ClientApiRateLimiter(new ArrayAdapter(), $this->clock);
        $guard    = new ClientApiGuard($this->service($settings, 30 * self::DAY), new ClientResponseFactory([], 'prod', false, $settings), $limiter, $settings, new AlwaysActiveClientCredentialState(), new ClientApiAuditor(new EventDispatcher(), $limiter, 60, $this->clock));
        $token    = $this->token('vault', '-10 days', '+1 day', '-6 days', 'vault-accepted-probe');

        self::assertNull($guard->check('vault-accepted-probe', '203.0.113.5', 'vault')->error);
        self::assertEquals(new DateTimeImmutable(self::NOW), $token->getLastUsedAt());
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +7 days'), $token->getExpiresAt());
    }

    /** Audit ZPH-5: a failing family registry refuses the token like an expired one and logs once; it never slides. */
    public function testAFailingRegistryFailsClosed(): void
    {
        $throwing = new class implements DeviceScopeFamilyProviderInterface {
            public function scopeFamilies(): iterable
            {
                throw new RuntimeException('provider down');
            }
        };
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('error')->with(self::stringContains('scope family registry failed'), self::callback(static fn (array $context): bool => $context['family'] === 'vault' && $context['exception'] === RuntimeException::class && !isset($context['token'])));
        $service = new ClientAuthService($this->createStub(ClientAuthenticatorInterface::class), $this->tokens, 3600, null, $this->clock, $logger, settingsProvider: $this->sliding(), families: new DeviceScopeFamilyRegistry([$throwing]));
        $token   = $this->token('vault', '-1 day', '+1 hour', '-1 hour', 'vault-registry-probe');

        self::assertNull($service->findToken('vault-registry-probe'));
        self::assertFalse($service->slideExpiry($token));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $token->getExpiresAt());
        self::assertNull($service->findToken('unknown-probe'), 'an unknown token never asks the registry');
    }

    /**
     * @param array<string, mixed> $windows
     */
    #[DataProvider('outOfBounds')]
    public function testTheFamilyWindowsAreBounded(array $windows): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DeviceScopeFamily('vault', 'Vault', ['vault:read' => 'List'], sessionIdleTtl: $windows['idle'] ?? null, sessionAbsoluteTtl: $windows['cap'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function outOfBounds(): iterable
    {
        yield 'idle under ten minutes' => [['idle' => 599]];
        yield 'idle too long' => [['idle' => DeviceScopeFamily::SESSION_TTL_MAX + 1]];
        yield 'cap too short' => [['cap' => 59]];
        yield 'cap too long' => [['cap' => DeviceScopeFamily::SESSION_TTL_MAX + 1]];
    }

    public function testHasSessionWindows(): void
    {
        self::assertFalse((new DeviceScopeFamily('vault', 'Vault', ['vault:read' => 'List']))->hasSessionWindows());
        self::assertTrue((new DeviceScopeFamily('vault', 'Vault', ['vault:read' => 'List'], sessionIdleTtl: DeviceScopeFamily::SESSION_IDLE_TTL_MIN))->hasSessionWindows());
        self::assertTrue((new DeviceScopeFamily('vault', 'Vault', ['vault:read' => 'List'], sessionAbsoluteTtl: DeviceScopeFamily::SESSION_TTL_MAX))->hasSessionWindows());
    }

    /**
     * @param array{session_idle_ttl?: int|null, session_absolute_ttl?: int|null}|null $vault The vault family's windows (null = no registry)
     */
    private function service(ConfigClientApiSettingsProvider $settings, int $tokenTtl, ?array $vault = ['session_idle_ttl' => 7 * self::DAY, 'session_absolute_ttl' => 30 * self::DAY]): ClientAuthService
    {
        $registry = $vault === null ? null : new DeviceScopeFamilyRegistry([new ConfigDeviceScopeFamilyProvider([
            'vault' => ['label' => 'Vault', 'scopes' => ['vault:read' => 'List your items', 'vault:reveal' => 'Open a value'], 'exchange' => 'denied'] + $vault,
            'chat'  => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read your conversations']],
        ])]);

        return new ClientAuthService($this->createStub(ClientAuthenticatorInterface::class), $this->tokens, $tokenTtl, null, $this->clock, settingsProvider: $settings, families: $registry);
    }

    private function sliding(): ConfigClientApiSettingsProvider
    {
        return new ConfigClientApiSettingsProvider(sessionIdleTtlSeconds: 30 * self::DAY, sessionAbsoluteTtlSeconds: 90 * self::DAY, sessionSliding: true);
    }

    /**
     * @return array{token: string, expiresAt: string, scopes: list<string>, scopeFamily: string}
     */
    private function issue(ClientAuthService $service, string $family): array
    {
        return $service->issueFamilyToken(new TestUser('7', 'ttl@example.com'), ClientType::Desktop, null, $family, [$family . ':read']);
    }

    private function at(string $offset): string
    {
        return (new DateTimeImmutable(self::NOW . ' ' . $offset))->format(DATE_ATOM);
    }

    private function token(string $family, string $issued, string $expires, ?string $lastUsed, string $plain = 'family-ttl-probe'): ClientToken
    {
        $token = new ClientToken(ClientAuthService::hashToken($plain), new DateTimeImmutable(self::NOW . ' ' . $expires), new TestUser('7', 'ttl@example.com'), ClientType::Desktop, new DateTimeImmutable(self::NOW . ' ' . $issued), null, [], $family);
        if ($lastUsed !== null) {
            $token->touch(new DateTimeImmutable(self::NOW . ' ' . $lastUsed));
        }
        $this->tokens->save($token);

        return $token;
    }
}
