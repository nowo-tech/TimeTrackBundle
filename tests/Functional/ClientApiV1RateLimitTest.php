<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\MockClock;

/**
 * Since 1.29 (REQ-API-001): the unversioned and the v1 paths share the rate limit buckets (per token and per IP are
 * keyed by token and client IP, never by path), so switching path never resets a limit.
 *
 * Since 2.5.1: the limiter runs on a frozen clock in the middle of a window. It is a fixed-window counter, so on the real
 * clock a slow run crossing a window boundary between the 3rd and the 4th request started a new window (expected
 * behaviour, a flaky test).
 */
final class ClientApiV1RateLimitTest extends FunctionalTestCase
{
    protected static function timeTrackConfig(): array
    {
        return ['client_api' => ['rate_limit' => ['per_token' => 3, 'cache_pool' => 'cache.time_track_test']]];
    }

    public function testThePerTokenBucketIsSharedByBothPaths(): void
    {
        /** @var CacheItemPoolInterface $pool */
        $pool = self::getContainer()->get('cache.time_track_test');
        self::getContainer()->set(ClientApiRateLimiter::class, new ClientApiRateLimiter($pool, new MockClock('2026-11-02 10:00:30')));
        $token = $this->login();

        $this->api('GET', '/api/time-track/me', null, $token);
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/time-track/v1/me', null, $token);
        self::assertResponseIsSuccessful();
        $this->api('GET', '/api/time-track/timer', null, $token);
        self::assertResponseIsSuccessful();

        $body = $this->api('GET', '/api/time-track/v1/timer', null, $token);
        self::assertResponseStatusCodeSame(429);
        self::assertSame('rate_limited', $body['error'] ?? null);
        self::assertSame('30', $this->client->getResponse()->headers->get('Retry-After'), 'the frozen clock is 30 s into its window');
        $this->api('GET', '/api/time-track/me', null, $token);
        self::assertResponseStatusCodeSame(429);
    }
}
