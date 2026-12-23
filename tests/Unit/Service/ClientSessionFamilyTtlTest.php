<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Client\ConfigClientApiSettingsProvider;
use Nowo\TimeTrackBundle\Client\ConfigDeviceScopeFamilyProvider;
use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyProviderInterface;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryClientTokenRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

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
        yield 'idle too short' => [['idle' => 59]];
        yield 'idle too long' => [['idle' => DeviceScopeFamily::SESSION_TTL_MAX + 1]];
        yield 'cap too short' => [['cap' => 0]];
        yield 'cap too long' => [['cap' => DeviceScopeFamily::SESSION_TTL_MAX + 1]];
    }

    public function testHasSessionWindows(): void
    {
        self::assertFalse((new DeviceScopeFamily('vault', 'Vault', ['vault:read' => 'List']))->hasSessionWindows());
        self::assertTrue((new DeviceScopeFamily('vault', 'Vault', ['vault:read' => 'List'], sessionIdleTtl: 60))->hasSessionWindows());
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
