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

use const DATE_ATOM;
use const PHP_INT_MAX;

/**
 * Since 2.7.0: sliding client-token expiry, off by default (owner decision after audit ZFZ). When on, a request that
 * passed every guard check and refreshed the last-used time moves the expiry to min(now + idle, issued + absolute),
 * only forward; never for an expired, revoked, disabled-account, revoked-credential or otherwise refused token.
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

    public function testSlidingIsOffByDefault(): void
    {
        $plain = 'sliding-off-probe';
        $token = $this->token('-1 day', '+1 hour', $plain);
        $off   = new ConfigClientApiSettingsProvider();

        self::assertFalse($off->getSettings()->sessionSliding);
        self::assertNull($this->guard(new AlwaysActiveClientCredentialState(), null, $off)->check($plain, '203.0.113.5', 'time')->error);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $token->getExpiresAt(), '2.6: fixed expiry');
        self::assertEquals(new DateTimeImmutable(self::NOW), $token->getLastUsedAt());
        self::assertFalse($this->service($off)->slideExpiry($token));

        $issued = $this->service($off, 7200)->issueToken(new TestUser('7', 'slide@example.com'), ClientType::Desktop);
        self::assertSame((new DateTimeImmutable(self::NOW . ' +2 hours'))->format(DATE_ATOM), $issued['expiresAt'], 'token_ttl unchanged when off');
    }

    public function testAnAcceptedRequestSlidesTheExpiryToTheIdleWindow(): void
    {
        $plain = 'sliding-active-probe';
        $token = $this->token('-1 day', '+1 hour', $plain);

        self::assertNull($this->guard(new AlwaysActiveClientCredentialState())->check($plain, '203.0.113.5', 'time')->error);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +30 days'), $token->getExpiresAt());
    }

    public function testTheAbsoluteCapWins(): void
    {
        $token = $this->token('-80 days', '+1 hour');

        self::assertTrue($this->service()->slideExpiry($token));

        self::assertEquals(new DateTimeImmutable(self::NOW . ' -80 days +90 days'), $token->getExpiresAt());
    }

    public function testTheExpiryIsNeverShortenedNorMovedPastTheCap(): void
    {
        $later = $this->token('-1 day', '+60 days');
        self::assertFalse($this->service()->slideExpiry($later));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +60 days'), $later->getExpiresAt());

        $capped = $this->token('-100 days', '+1 hour');
        self::assertFalse($this->service()->slideExpiry($capped));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $capped->getExpiresAt(), 'past the absolute cap nothing slides');
    }

    /** Audit ZFZ-L3: the touch alone (resolveToken(), resolveUser()) never slides. */
    public function testTheTouchAloneNeverSlides(): void
    {
        $plain = 'sliding-resolve-probe';
        $token = $this->token('-1 day', '+1 hour', $plain);
        $auth  = $this->service();

        self::assertSame($token, $auth->resolveToken($plain));
        self::assertNotNull($auth->resolveUser($plain));
        self::assertEquals(new DateTimeImmutable(self::NOW), $token->getLastUsedAt());
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $token->getExpiresAt());
        self::assertFalse($auth->touchIfStale($token), 'within 5 minutes');
    }

    public function testNoSlideBetweenTouchesNorWithoutTheSettingsPort(): void
    {
        $plain  = 'sliding-recent-probe';
        $recent = $this->token('-1 day', '+1 hour', $plain);
        $recent->touch(new DateTimeImmutable(self::NOW . ' -60 seconds'));
        self::assertNull($this->guard(new AlwaysActiveClientCredentialState())->check($plain, '203.0.113.5', 'time')->error);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $recent->getExpiresAt());

        $fixed = $this->token('-1 day', '+1 hour');
        self::assertFalse((new ClientAuthService($this->createStub(ClientAuthenticatorInterface::class), $this->tokens, 3600, null, $this->clock))->slideExpiry($fixed));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $fixed->getExpiresAt(), 'a hand-built service without the port keeps the fixed expiry');
    }

    public function testAnExpiredOrRevokedTokenNeverSlides(): void
    {
        $expired = $this->token('-1 day', '-1 second');
        self::assertFalse($this->service()->slideExpiry($expired));
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -1 second'), $expired->getExpiresAt());

        $revoked = $this->token('-1 day', '+1 hour');
        $this->tokens->remove($revoked);
        self::assertFalse($this->service()->slideExpiry($revoked), 'a deleted row is not updated');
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

    /** Audit ZFZ-L2: a request refused after the touch (family, scope, rate limit) never slides. */
    public function testARefusedRequestNeverSlides(): void
    {
        $plain = 'sliding-family-probe';
        $token = $this->token('-1 day', '+1 hour', $plain);
        self::assertSame('insufficient_scope', $this->guard(new AlwaysActiveClientCredentialState())->check($plain, '203.0.113.5', 'chat')->error);
        self::assertNull($token->getLastUsedAt(), 'since 2.15.0 (audit ZPH-2) a refused request does not touch the last use either');
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $token->getExpiresAt());

        $scoped = $this->token('-1 day', '+1 hour', 'sliding-scope-probe');
        self::assertSame('insufficient_scope', $this->guard(new AlwaysActiveClientCredentialState())->check('sliding-scope-probe', '203.0.113.5', 'time', 'chat:read')->error);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $scoped->getExpiresAt());

        $limited = $this->token('-1 day', '+1 hour', 'sliding-limit-probe');
        $guard   = $this->guard(new AlwaysActiveClientCredentialState(), null, new ConfigClientApiSettingsProvider(perTokenLimit: 1, sessionSliding: true));
        $limited->touch(new DateTimeImmutable(self::NOW . ' -60 seconds'));
        self::assertNull($guard->check('sliding-limit-probe', '203.0.113.5', 'time')->error, 'uses the only request of the window');
        $limited->touch(new DateTimeImmutable(self::NOW . ' -1 hour'));
        self::assertSame('rate_limited', $guard->check('sliding-limit-probe', '203.0.113.5', 'time')->error);
        self::assertEquals(new DateTimeImmutable(self::NOW . ' -1 hour'), $limited->getLastUsedAt());
        self::assertEquals(new DateTimeImmutable(self::NOW . ' +1 hour'), $limited->getExpiresAt());
    }

    /** Audit ZFZ-L1 / L5: with sliding on, the initial expiry never exceeds the cap; any token_ttl stays within 10 years. */
    public function testTheInitialExpiryIsCappedWhenOn(): void
    {
        $on   = new ConfigClientApiSettingsProvider(sessionAbsoluteTtlSeconds: 3600, sessionSliding: true);
        $user = new TestUser('7', 'slide@example.com');

        self::assertSame((new DateTimeImmutable(self::NOW . ' +1 hour'))->format(DATE_ATOM), $this->service($on, 86_400)->issueToken($user, ClientType::Desktop)['expiresAt']);
        self::assertSame((new DateTimeImmutable(self::NOW . ' +315360000 seconds'))->format(DATE_ATOM), $this->service(new ConfigClientApiSettingsProvider(), PHP_INT_MAX)->issueToken($user, ClientType::Desktop)['expiresAt']);
    }

    public function testTheSettingsAreClampedAndTheIdleWindowFitsTheCap(): void
    {
        $settings = new ClientApiSettings(sessionIdleTtlSeconds: 100 * 86_400, sessionAbsoluteTtlSeconds: 90 * 86_400);
        self::assertSame(90 * 86_400, $settings->sessionIdleTtlSeconds);
        self::assertSame(90 * 86_400, $settings->sessionAbsoluteTtlSeconds);

        $onlyCap = new ClientApiSettings(sessionAbsoluteTtlSeconds: 43_200, sessionSliding: true);
        self::assertSame(43_200, $onlyCap->sessionIdleTtlSeconds, 'only the cap set: the idle window is the cap');

        $tiny = new ClientApiSettings(sessionIdleTtlSeconds: -5, sessionAbsoluteTtlSeconds: 0);
        self::assertSame(60, $tiny->sessionIdleTtlSeconds);
        self::assertSame(60, $tiny->sessionAbsoluteTtlSeconds);

        $huge = new ClientApiSettings(sessionIdleTtlSeconds: PHP_INT_MAX, sessionAbsoluteTtlSeconds: PHP_INT_MAX);
        self::assertSame(ClientApiSettings::SESSION_TTL_MAX, $huge->sessionAbsoluteTtlSeconds);
        self::assertSame(ClientApiSettings::SESSION_TTL_MAX, $huge->sessionIdleTtlSeconds);

        $defaults = (new ConfigClientApiSettingsProvider())->getSettings();
        self::assertSame(30 * 86_400, $defaults->sessionIdleTtlSeconds);
        self::assertSame(90 * 86_400, $defaults->sessionAbsoluteTtlSeconds);
        self::assertFalse($defaults->sessionSliding);
    }

    private function service(?ConfigClientApiSettingsProvider $settings = null, int $ttl = 3600): ClientAuthService
    {
        return new ClientAuthService($this->createStub(ClientAuthenticatorInterface::class), $this->tokens, $ttl, null, $this->clock, settingsProvider: $settings ?? $this->on());
    }

    private function guard(ClientCredentialStateInterface $state, ?ClientAccountChecker $checker = null, ?ConfigClientApiSettingsProvider $settings = null): ClientApiGuard
    {
        $settings ??= $this->on();
        $limiter = new ClientApiRateLimiter(new ArrayAdapter(), $this->clock);

        return new ClientApiGuard($this->service($settings), new ClientResponseFactory([], 'prod', false, $settings), $limiter, $settings, $state, new ClientApiAuditor(new EventDispatcher(), $limiter, 60, $this->clock), $checker);
    }

    private function on(): ConfigClientApiSettingsProvider
    {
        return new ConfigClientApiSettingsProvider(sessionSliding: true);
    }

    private function token(string $issued, string $expires, string $plain = 'sliding-probe'): ClientToken
    {
        $user  = new TestUser('7', 'slide@example.com');
        $token = new ClientToken(ClientAuthService::hashToken($plain), new DateTimeImmutable(self::NOW . ' ' . $expires), $user, ClientType::Desktop, new DateTimeImmutable(self::NOW . ' ' . $issued));
        $this->tokens->save($token);

        return $token;
    }
}
