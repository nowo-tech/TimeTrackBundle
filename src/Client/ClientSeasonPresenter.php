<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use DateInterval;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;
use Throwable;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function in_array;
use function is_string;
use function parse_url;
use function preg_match;
use function rawurldecode;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

use const DATE_ATOM;

/**
 * Since 2.17.0 (Beacon spec 324): asks the host {@see ClientUserSeasonSourceInterface} for `GET me.season` and turns its
 * answer into the wire shape, or into nothing. The response never fails because of the season:
 *
 * - the source throws (a value object of a bad value included): no key, one warning with the exception class only;
 * - `validUntil` is past or now: no key (debug);
 * - `validUntil` is more than {@see self::HORIZON_DAYS} days ahead: no key, warning `horizon`;
 * - the scene URL may not be published: no key, warning `scene_url_<reason>`;
 * - the ornament URL may not be published: `ornament: null`, the season is kept, warning `ornament_url_<reason>`.
 *
 * A URL may be published when it is a root-relative path (one leading `/`, no `..` segment, no fragment), sent absolute
 * on `client_api.task_url.origin` (else the request origin, which must be https), or an absolute https URL with no
 * userinfo or fragment on that same origin or on one of `client_api.season.allowed_origins` (host case and the default
 * port 443 ignored). Everything else (`http:`, `data:`, `javascript:`, `//host`, other hosts) is refused. No log record
 * carries a URL, a key or a text.
 *
 * Constant-time checks only (no DB, cache or HTTP). Stateless: the request origin is read per call (FrankenPHP worker
 * mode, kernel reset false).
 *
 * @internal
 */
final readonly class ClientSeasonPresenter
{
    /** Furthest `validUntil` accepted, in days from now (a later one drops the season instead of being clamped). */
    public const HORIZON_DAYS = 31;

    private ClockInterface $clock;

    private LoggerInterface $logger;

    private ?string $origin;

    /** @var list<string> */
    private array $allowedOrigins;

    /**
     * @param ClientUserSeasonSourceInterface|null $source `client_api.season.provider` (null = off: no `season` key, no `features.season`)
     * @param string|null $taskUrlOrigin `client_api.task_url.origin`: exact `https://host[:port]` (null = the request origin)
     * @param list<string> $allowedOrigins `client_api.season.allowed_origins`: exact `https://host[:port]` origins
     */
    public function __construct(
        private ?ClientUserSeasonSourceInterface $source = null,
        ?string $taskUrlOrigin = null,
        array $allowedOrigins = [],
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->origin         = $taskUrlOrigin !== null ? ClientTaskPresenter::origin($taskUrlOrigin) : null;
        $this->allowedOrigins = array_values(array_unique(array_filter(array_map(ClientTaskPresenter::origin(...), $allowedOrigins), is_string(...))));
        $this->clock          = $clock ?? new NativeClock();
        $this->logger         = $logger ?? new NullLogger();
    }

    /**
     * Whether a source is configured (`GET me.features.season`: the server supports the key).
     */
    public function isEnabled(): bool
    {
        return $this->source instanceof ClientUserSeasonSourceInterface;
    }

    /**
     * Asks the source once and returns the wire shape of its season, or null (no key).
     *
     * @param string $locale never empty ({@see ClientUserSeasonSourceInterface::seasonFor()})
     *
     * @return array{key: string, scene: array{url: string, width: int, height: int, alt: string}, greeting: string, greeting_anonymous: string, ornament: array{key: string, url: string}|null, valid_until: string}|null
     */
    public function seasonFor(UserInterface $user, string $locale, ?string $context, Request $request): ?array
    {
        if (!$this->source instanceof ClientUserSeasonSourceInterface) {
            return null;
        }
        try {
            $season = $this->source->seasonFor(TimeTrackUserRefs::fromUser($user), $locale, $context);
        } catch (Throwable $e) {
            // The message may hold host data: the class only.
            $this->logger->warning('TimeTrack client season source failed.', ['bundle' => 'time_track', 'action' => 'client_season', 'exception' => $e::class]);

            return null;
        }

        return $season instanceof ClientSeason ? $this->present($season, $request) : null;
    }

    /**
     * The wire shape of a season for this request, or null when it must not be sent (see the class description).
     *
     * @return array{key: string, scene: array{url: string, width: int, height: int, alt: string}, greeting: string, greeting_anonymous: string, ornament: array{key: string, url: string}|null, valid_until: string}|null
     */
    public function present(ClientSeason $season, Request $request): ?array
    {
        $now = $this->clock->now();
        if ($season->validUntil <= $now) {
            $this->logger->debug('TimeTrack client season expired; not sent.', ['bundle' => 'time_track', 'action' => 'client_season', 'reason' => 'expired']);

            return null;
        }
        // validUntil is UTC, so the day arithmetic happens in UTC whatever the clock's zone.
        if ($season->validUntil->sub(new DateInterval(sprintf('P%dD', self::HORIZON_DAYS))) > $now) {
            return $this->dropped('horizon');
        }

        $expected = $this->origin ?? ClientTaskPresenter::origin($request->getSchemeAndHttpHost());
        $problem  = $this->urlProblem($season->scene->url, $expected);
        if ($problem !== null) {
            return $this->dropped('scene_url_' . $problem);
        }

        $ornament = null;
        if ($season->ornament instanceof ClientSeasonOrnament) {
            $problem = $this->urlProblem($season->ornament->url, $expected);
            if ($problem !== null) {
                $this->logger->warning('TimeTrack client season ornament dropped.', ['bundle' => 'time_track', 'action' => 'client_season', 'reason' => 'ornament_url_' . $problem]);
            } else {
                $ornament = ['key' => $season->ornament->key, 'url' => $this->absolute($season->ornament->url, $expected)];
            }
        }

        return [
            'key'   => $season->key,
            'scene' => [
                'url'    => $this->absolute($season->scene->url, $expected),
                'width'  => $season->scene->width,
                'height' => $season->scene->height,
                'alt'    => $season->scene->alt,
            ],
            'greeting'           => $season->greeting,
            'greeting_anonymous' => $season->greetingAnonymous,
            'ornament'           => $ornament,
            'valid_until'        => $season->validUntil->format(DATE_ATOM),
        ];
    }

    private function dropped(string $reason): null
    {
        $this->logger->warning('TimeTrack client season dropped.', ['bundle' => 'time_track', 'action' => 'client_season', 'reason' => $reason]);

        return null;
    }

    /**
     * Whether the URL is root-relative (one leading `/`).
     */
    private static function isRelative(string $url): bool
    {
        return str_starts_with($url, '/') && !str_starts_with($url, '//');
    }

    /**
     * The URL clients get: a root-relative path made absolute on the expected origin; an absolute URL as given. Call it
     * only after {@see self::urlProblem()} answered null.
     */
    private function absolute(string $url, ?string $expected): string
    {
        return self::isRelative($url) ? $expected . $url : $url;
    }

    /**
     * Why the URL may not be published (`length`, `syntax`, `scheme`, `userinfo`, `fragment`, `dot_segment`, `origin`),
     * or null when it may.
     *
     * @param string|null $expected the client API origin (`client_api.task_url.origin`, else the request origin; null
     *                              when that is not an https origin)
     */
    private function urlProblem(string $url, ?string $expected): ?string
    {
        if (self::isRelative($url)) {
            if (str_contains($url, '#')) {
                return 'fragment';
            }
            // The path is everything before the query; `..` as a segment, also percent-encoded (%2e%2e), or an encoded
            // backslash is refused.
            $query   = strpos($url, '?');
            $decoded = rawurldecode($query === false ? $url : substr($url, 0, $query));
            if (str_contains($decoded, '\\') || preg_match('~(?:^|/)\.\.(?:/|$)~', $decoded) === 1) {
                return 'dot_segment';
            }
            if ($expected === null) {
                return 'origin';
            }

            return strlen($expected . $url) > ClientSeasonRules::URL_MAX_BYTES ? 'length' : null;
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'])) {
            return 'syntax';
        }
        if (strtolower($parts['scheme']) !== 'https') {
            return 'scheme';
        }
        if (!isset($parts['host']) || $parts['host'] === '') {
            return 'syntax';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'userinfo';
        }
        if (isset($parts['fragment'])) {
            return 'fragment';
        }
        $origin = ClientTaskPresenter::origin($url);

        return $origin !== null && ($origin === $expected || in_array($origin, $this->allowedOrigins, true)) ? null : 'origin';
    }
}
