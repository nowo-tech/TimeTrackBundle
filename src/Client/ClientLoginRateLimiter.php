<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use InvalidArgumentException;
use Normalizer;
use Nowo\TimeTrackBundle\Support\IpPrefix;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

use function class_exists;
use function hash;
use function is_array;
use function is_string;
use function iterator_to_array;
use function max;
use function mb_strtolower;
use function sprintf;
use function trim;

/**
 * Failed client-login throttle with three buckets: IP + username (`max_attempts`), IP only
 * (`max_attempts_per_ip`, default 5 × max_attempts) so an IP that rotates usernames is blocked, and
 * username only (`max_attempts_per_username`, default 5 × max_attempts) so a client that rotates
 * addresses cannot guess one account's password without bound. IPv6 addresses count by their /64
 * ({@see IpPrefix::rateLimitKey()}).
 *
 * Counters live in a PSR-6 pool, which has no atomic increment: concurrent failures may lose
 * an increment. Both buckets are read in one getItems() call and committed together to keep
 * the window small; put a reverse-proxy / firewall rate limit in front for hard guarantees.
 */
final readonly class ClientLoginRateLimiter
{
    private const CACHE_PREFIX = 'nowo_time_track_client_login_';

    private const IP_CACHE_PREFIX = 'nowo_time_track_client_login_ip_';

    private const USERNAME_CACHE_PREFIX = 'nowo_time_track_client_login_user_';

    private int $maxAttemptsPerIp;

    private int $maxAttemptsPerUsername;

    /**
     * Configures the cache pool, the attempt budgets and the window.
     *
     * @throws InvalidArgumentException When the limit is on and a budget is below 1: a value read from an environment
     *                                  variable is not checked while the container is built
     */
    public function __construct(
        private CacheItemPoolInterface $cache,
        private int $maxAttempts,
        private int $intervalSeconds,
        private bool $enabled,
        ?int $maxAttemptsPerIp = null,
        ?int $maxAttemptsPerUsername = null,
    ) {
        if ($enabled) {
            foreach (['max_attempts' => $maxAttempts, 'max_attempts_per_ip' => $maxAttemptsPerIp, 'max_attempts_per_username' => $maxAttemptsPerUsername] as $key => $value) {
                if ($value !== null && $value < 1) {
                    throw new InvalidArgumentException(sprintf('nowo_time_track.clients.login_rate_limit.%s must be 1 or more, %d given. To turn the limit off, set login_rate_limit.enabled: false.', $key, $value));
                }
            }
        }

        $this->maxAttemptsPerIp       = $maxAttemptsPerIp ?? 5 * $maxAttempts;
        $this->maxAttemptsPerUsername = $maxAttemptsPerUsername ?? 5 * $maxAttempts;
    }

    /**
     * Whether the IP + username pair, the IP alone or the username alone has used up its failed-login budget.
     */
    public function isLimited(string $clientIp, string $username): bool
    {
        if (!$this->enabled) {
            return false;
        }

        $items = $this->items($clientIp, $username);

        return $this->count($items[0]) >= $this->maxAttempts
            || $this->count($items[1]) >= $this->maxAttemptsPerIp
            || $this->count($items[2]) >= $this->maxAttemptsPerUsername;
    }

    /**
     * Counts a failed login in the three buckets.
     */
    public function registerFailedAttempt(string $clientIp, string $username): void
    {
        if (!$this->enabled) {
            return;
        }

        foreach ($this->items($clientIp, $username) as $item) {
            $item->set(['count' => $this->count($item) + 1]);
            $item->expiresAfter(max(60, $this->intervalSeconds));
            $this->cache->saveDeferred($item);
        }
        $this->cache->commit();
    }

    /**
     * Clears the IP + username and username buckets after a successful login. The IP-only bucket is
     * kept so a valid account cannot be used to reset the per-IP budget; it expires after the interval.
     */
    public function reset(string $clientIp, string $username): void
    {
        if (!$this->enabled) {
            return;
        }

        $this->cache->deleteItems([$this->cacheKey($clientIp, $username), $this->usernameKey($username)]);
    }

    /**
     * @return array{0: CacheItemInterface, 1: CacheItemInterface, 2: CacheItemInterface} [IP + username, IP only, username only]
     */
    private function items(string $clientIp, string $username): array
    {
        $pairKey = $this->cacheKey($clientIp, $username);
        $ipKey   = self::IP_CACHE_PREFIX . hash('sha256', IpPrefix::rateLimitKey($clientIp));
        $userKey = $this->usernameKey($username);
        $items   = iterator_to_array($this->cache->getItems([$pairKey, $ipKey, $userKey]));

        return [$items[$pairKey], $items[$ipKey], $items[$userKey]];
    }

    private function count(CacheItemInterface $item): int
    {
        if (!$item->isHit()) {
            return 0;
        }

        $data = $item->get();

        return is_array($data) ? (int) ($data['count'] ?? 0) : 0;
    }

    private function cacheKey(string $clientIp, string $username): string
    {
        return self::CACHE_PREFIX . hash('sha256', IpPrefix::rateLimitKey($clientIp) . '|' . $this->normalizeUsername($username));
    }

    private function usernameKey(string $username): string
    {
        return self::USERNAME_CACHE_PREFIX . hash('sha256', $this->normalizeUsername($username));
    }

    /**
     * Counter form of a username: NFKC when ext-intl is available (fullwidth letters fold to ASCII, NBSP to a space),
     * then trimmed and lower-cased; without ext-intl, or for invalid UTF-8, the raw username is trimmed and lower-cased.
     */
    private function normalizeUsername(string $username): string
    {
        $normalized = class_exists(Normalizer::class) ? Normalizer::normalize($username, Normalizer::FORM_KC) : false;

        return mb_strtolower(trim(is_string($normalized) ? $normalized : $username));
    }
}
