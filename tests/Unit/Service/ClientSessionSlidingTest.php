<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Service;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\AlwaysActiveClientCredentialState;
use Nowo\TimeTrackBundle\Client\ClientAccountChecker;
use Nowo\TimeTrackBundle\Client\ClientApiAuditor;
use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Client\ClientApiSettings;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Client\ClientCredentialStateInterface;
use Nowo\TimeTrackBundle\Client\ClientResponseFactory;
use Nowo\TimeTrackBundle\Client\ConfigClientApiSettingsProvider;
use Nowo\TimeTrackBundle\Entity\ClientToken;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\InMemoryClientTokenRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;

/**
 * Since 2.7.0: sliding client-token expiry. The throttled last-used touch moves the expiry to min(now + idle window,
 * issued + absolute cap), only forward, never for an expired, revoked, disabled-account or revoked-credential token.
 */
final class ClientSessionSlidingTest extends TestCase
{
    private const NOW = '2026-12-01 10:00:00';

    private MockClock $clock;

    private InMemoryClientTokenRepository $tokens;

    protected function setUp(): void
    {
        $this->clock  = new MockClock(self::NOW);
        $this->tokens = new InMemoryClientTokenRepository($this->clock);
    }

    public function testATouchSlidesTheExpiryToTheIdleWindow(): void
    {
        $token = $this->token('-1 day', '+1 hour');

        $this->service()->touchIfStale($token);

        self::assertEquals(new DateTimeImmutable(self::NOW . ' +30 days'), $token->getExpiresAt());
        self::assertEquals(new DateTimeImmutable(self::NOW), $token->getLastUsedAt());
    }

    public function testTheAbsoluteCapWins(): void
    {
        $token = $this->token('-80 days', '+1 hour');

        $this->service()->touchIfStale($token);

        self::assertEquals(new DateTimeImmutable(self::NOW . ' -80 days +90 days'), $token->getExpiresAt());
    }

    public function testTheExpiryIsNeverShortenedNorMovedPastTheCap(): void
    {
        $later = $this->token('-1 day', '+60 days');
        $this->service()->touchIfStale($later);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +60 days'), $later->getExpiresAt(), 'a later expiry (token_ttl above the idle window) is kept');

        $capped = $this->token('-100 days', '+1 hour');
        $this->service()->touchIfStale($capped);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $capped->getExpiresAt(), 'past the absolute cap nothing slides');
    }

    public function testNoSlideBetweenTouchesNorWithoutTheSettingsPort(): void
    {
        $recent = $this->token('-1 day', '+1 hour');
        $recent->touch(new DateTimeImmutable(self::NOW . ' -60 seconds'));
        $this->service()->touchIfStale($recent);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $recent->getExpiresAt());

        $fixed = $this->token('-1 day', '+1 hour');
        (new ClientAuthService($this->createStub(ClientAuthenticatorInterface::class), $this->tokens, 3600, null, $this->clock))->touchIfStale($fixed);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $fixed->getExpiresAt(), 'a hand-built service without the port keeps the fixed expiry (2.6 behaviour)');
    }

    public function testAnExpiredOrRevokedTokenNeverSlides(): void
    {
        $expired = $this->token('-1 day', '-1 second');
        $this->service()->touchIfStale($expired);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -1 second'), $expired->getExpiresAt());

        $revoked = $this->token('-1 day', '+1 hour');
        $this->tokens->remove($revoked);
        self::assertFalse($this->tokens->slideExpiry($revoked->getId(), new DateTimeImmutable(self::NOW), new DateTimeImmutable(self::NOW . ' +1 day')), 'a deleted row is not updated');
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $revoked->getExpiresAt());
    }

    /** Beacon requirement: a revoked credential whose token row still exists never slides. */
    public function testARevokedCredentialNeverSlides(): void
    {
        $plain = 'sliding-credential-probe';
        $token = $this->token('-1 day', '+1 hour', $plain);
        $state = $this->createStub(ClientCredentialStateInterface::class);
        $state->method('isActive')->willReturn(false);

        $check = $this->guard($state)->check($plain, '203.0.113.5', 'time');

        self::assertSame('invalid_token', $check->error);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $token->getExpiresAt());
        self::assertNull($token->getLastUsedAt());
    }

    /** Beacon requirement: a disabled account never slides, even when its token row exists. */
    public function testADisabledAccountNeverSlides(): void
    {
        $plain   = 'sliding-account-probe';
        $token   = $this->token('-1 day', '+1 hour', $plain);
        $checker = $this->createStub(UserCheckerInterface::class);
        $checker->method('checkPreAuth')->willThrowException(new DisabledException());

        $check = $this->guard(new AlwaysActiveClientCredentialState(), new ClientAccountChecker($checker, $this->tokens, false))->check($plain, '203.0.113.5', 'time');

        self::assertSame('invalid_token', $check->error);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $token->getExpiresAt());
    }

    public function testAnActiveRequestThroughTheGuardSlides(): void
    {
        $plain = 'sliding-active-probe';
        $token = $this->token('-1 day', '+1 hour', $plain);

        self::assertNull($this->guard(new AlwaysActiveClientCredentialState())->check($plain, '203.0.113.5', 'time')->error);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +30 days'), $token->getExpiresAt());
    }

    public function testTheSettingsAreClampedAndTheIdleWindowFitsTheCap(): void
    {
        $settings = new ClientApiSettings(sessionIdleTtlSeconds: 100 * 86_400, sessionAbsoluteTtlSeconds: 90 * 86_400);
        self::assertSame(90 * 86_400, $settings->sessionIdleTtlSeconds);
        self::assertSame(90 * 86_400, $settings->sessionAbsoluteTtlSeconds);

        $tiny = new ClientApiSettings(sessionIdleTtlSeconds: -5, sessionAbsoluteTtlSeconds: 0);
        self::assertSame(60, $tiny->sessionIdleTtlSeconds);
        self::assertSame(60, $tiny->sessionAbsoluteTtlSeconds);

        $defaults = (new ConfigClientApiSettingsProvider())->getSettings();
        self::assertSame(30 * 86_400, $defaults->sessionIdleTtlSeconds);
        self::assertSame(90 * 86_400, $defaults->sessionAbsoluteTtlSeconds);
    }

    private function service(): ClientAuthService
    {
        return new ClientAuthService($this->createStub(ClientAuthenticatorInterface::class), $this->tokens, 3600, null, $this->clock, settingsProvider: new ConfigClientApiSettingsProvider());
    }

    private function guard(ClientCredentialStateInterface $state, ?ClientAccountChecker $checker = null): ClientApiGuard
    {
        $settings = new ConfigClientApiSettingsProvider();
        $limiter  = new ClientApiRateLimiter(new ArrayAdapter(), $this->clock);

        return new ClientApiGuard($this->service(), new ClientResponseFactory([], 'prod', false, $settings), $limiter, $settings, $state, new ClientApiAuditor(new EventDispatcher(), $limiter, 60, $this->clock), $checker);
    }

    private function token(string $issued, string $expires, string $plain = 'sliding-probe'): ClientToken
    {
        $user  = new TestUser('7', 'slide@example.com');
        $token = new ClientToken(ClientAuthService::hashToken($plain), new DateTimeImmutable(self::NOW . ' ' . $expires), $user, ClientType::Desktop, new DateTimeImmutable(self::NOW . ' ' . $issued));
        $this->tokens->save($token);

        return $token;
    }
}
