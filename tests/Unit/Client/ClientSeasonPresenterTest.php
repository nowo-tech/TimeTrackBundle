<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Client;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Client\ClientSeason;
use Nowo\TimeTrackBundle\Client\ClientSeasonOrnament;
use Nowo\TimeTrackBundle\Client\ClientSeasonPresenter;
use Nowo\TimeTrackBundle\Client\ClientSeasonScene;
use Nowo\TimeTrackBundle\Client\ClientUserSeasonSourceInterface;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientSeasonSource;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use TypeError;

use function array_column;
use function array_map;
use function implode;
use function sprintf;
use function str_repeat;

/**
 * Since 2.17.0 (Beacon spec 324): what {@see ClientSeasonPresenter} sends for a season. URLs: root-relative paths are
 * sent absolute on the client API origin; absolute https URLs only on that origin or an allow-listed one (host case and
 * port 443 ignored); everything else refused. Horizon: past or now omitted (debug), up to 31 days kept, beyond dropped
 * (warning). A refused scene drops the season, a refused ornament only the ornament. A failing source omits the key and
 * logs the exception class only. No log record carries a URL, key or text. The clock is fixed at 2026-12-26 10:00 UTC.
 */
final class ClientSeasonPresenterTest extends TestCase
{
    private const NOW = '2026-12-26 10:00:00 UTC';

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testTheWireShapeWithRelativeUrlsMadeAbsolute(): void
    {
        $season = new ClientSeason(
            'winter',
            new ClientSeasonScene('/api/time-track/v1/season/assets/ab12.webp', 1920, 1080, ''),
            'Hello Ana',
            'Hello',
            new DateTimeImmutable('2027-01-06 00:00:00+01:00'),
            new ClientSeasonOrnament('snowflake', '/api/time-track/v1/season/assets/cd34.svg?v=2'),
        );

        self::assertSame([
            'key'   => 'winter',
            'scene' => [
                'url'    => 'https://beacon.test/api/time-track/v1/season/assets/ab12.webp',
                'width'  => 1920,
                'height' => 1080,
                'alt'    => '',
            ],
            'greeting'           => 'Hello Ana',
            'greeting_anonymous' => 'Hello',
            'ornament'           => ['key' => 'snowflake', 'url' => 'https://beacon.test/api/time-track/v1/season/assets/cd34.svg?v=2'],
            'valid_until'        => '2027-01-05T23:00:00+00:00',
        ], $this->presenter()->present($season, $this->request()));
        self::assertSame([], $this->logger->records);
    }

    public function testAnEmptyAnonymousGreetingIsServedAsAnEmptyString(): void
    {
        $season = new ClientSeason('winter', new ClientSeasonScene('https://beacon.test/s.webp', 1920, 1080, ''), 'Hello Ana', '', new DateTimeImmutable('2027-01-06 00:00:00+01:00'));

        $body = $this->presenter()->present($season, $this->request());

        self::assertIsArray($body);
        self::assertArrayHasKey('greeting_anonymous', $body);
        self::assertSame('', $body['greeting_anonymous']);
        self::assertSame('Hello Ana', $body['greeting']);
    }

    public function testRelativeUrlsUseTheTaskUrlOriginBeforeTheRequestOrigin(): void
    {
        $body = $this->presenter(origin: 'https://App.Example.com:443')->present($this->season('/s.webp', '/o.svg'), $this->request('http://internal:8080'));

        self::assertSame('https://app.example.com/s.webp', $body['scene']['url'] ?? null, 'behind a proxy: the configured public origin');
        self::assertSame('https://app.example.com/o.svg', $body['ornament']['url'] ?? null);
    }

    public function testARelativeUrlOnAnHttpRequestOriginWithoutTaskUrlOriginIsRefused(): void
    {
        self::assertNull($this->presenter()->present($this->season('/s.webp'), $this->request('http://beacon.test')));
        self::assertSame([['warning', 'scene_url_origin']], $this->reasons(), 'clients always get absolute https');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function acceptedAbsoluteUrls(): iterable
    {
        yield 'same origin' => ['https://beacon.test/s.webp', 'https://beacon.test/s.webp'];
        yield 'host case' => ['https://BEACON.test/s.webp', 'https://BEACON.test/s.webp'];
        yield 'explicit 443' => ['https://beacon.test:443/s.webp', 'https://beacon.test:443/s.webp'];
        yield 'scheme case' => ['HTTPS://beacon.test/s.webp', 'HTTPS://beacon.test/s.webp'];
        yield 'allow-listed' => ['https://cdn.example.com/s.webp?h=1', 'https://cdn.example.com/s.webp?h=1'];
        yield 'allow-listed with port' => ['https://assets.example.com:8443/s.webp', 'https://assets.example.com:8443/s.webp'];
    }

    #[DataProvider('acceptedAbsoluteUrls')]
    public function testAbsoluteHttpsUrlsOnTheOriginOrAnAllowListedOne(string $url, string $sent): void
    {
        $body = $this->presenter(allowed: ['https://CDN.example.com', 'https://assets.example.com:8443'])->present($this->season($url), $this->request());

        self::assertSame($sent, $body['scene']['url'] ?? null);
        self::assertSame([], $this->logger->records);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedUrls(): iterable
    {
        yield 'http' => ['http://beacon.test/s.webp', 'scheme'];
        yield 'data' => ['data:image/png;base64,iVBORw0KGgo=', 'scheme'];
        yield 'javascript' => ['javascript:alert(1)', 'scheme'];
        yield 'protocol-relative' => ['//beacon.test/s.webp', 'syntax'];
        yield 'other host' => ['https://tracker.example.net/s.webp', 'origin'];
        yield 'sub-domain' => ['https://evil.beacon.test/s.webp', 'origin'];
        yield 'allow-listed host, other port' => ['https://assets.example.com/s.webp', 'origin'];
        yield 'same host, other port' => ['https://beacon.test:8443/s.webp', 'origin'];
        yield 'userinfo' => ['https://user:pass@beacon.test/s.webp', 'userinfo'];
        yield 'userinfo, no password' => ['https://user@beacon.test/s.webp', 'userinfo'];
        yield 'absolute fragment' => ['https://beacon.test/s.webp#x', 'fragment'];
        yield 'relative fragment' => ['/s.webp#x', 'fragment'];
        yield 'dot segment' => ['/a/../s.webp', 'dot_segment'];
        yield 'leading dot segment' => ['/../s.webp', 'dot_segment'];
        yield 'trailing dot segment' => ['/a/..', 'dot_segment'];
        yield 'encoded dot segment' => ['/a/%2e%2E/s.webp', 'dot_segment'];
        yield 'encoded backslash' => ['/a/%5c..%5cs.webp', 'dot_segment'];
        yield 'no scheme' => ['s.webp', 'syntax'];
        yield 'https without host' => ['https:/s.webp', 'syntax'];
    }

    #[DataProvider('refusedUrls')]
    public function testEverythingElseIsRefusedAndTheWholeSeasonDropped(string $url, string $reason): void
    {
        self::assertNull($this->presenter(allowed: ['https://assets.example.com:8443'])->present($this->season($url), $this->request()));
        self::assertSame([['warning', 'scene_url_' . $reason]], $this->reasons());
        $this->assertNoValueLogged($url);
    }

    public function testARefusedOrnamentUrlKeepsTheSeason(): void
    {
        $body = $this->presenter()->present($this->season('/s.webp', 'https://tracker.example.net/o.svg'), $this->request());

        self::assertSame('https://beacon.test/s.webp', $body['scene']['url'] ?? null);
        self::assertNotNull($body);
        self::assertArrayHasKey('ornament', $body);
        self::assertNull($body['ornament'], 'ornament: null, the season is kept');
        self::assertSame([['warning', 'ornament_url_origin']], $this->reasons());
        $this->assertNoValueLogged('tracker.example.net');
    }

    public function testARelativeUrlTooLongOnceAbsoluteIsRefused(): void
    {
        $url = '/' . str_repeat('a', 2047);
        self::assertNull($this->presenter()->present($this->season($url), $this->request()));
        self::assertSame([['warning', 'scene_url_length']], $this->reasons());
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function horizon(): iterable
    {
        yield 'past' => ['2026-12-26 09:59:59 UTC', 'expired'];
        yield 'now' => [self::NOW, 'expired'];
        yield 'one second ahead' => ['2026-12-26 10:00:01 UTC', null];
        yield 'exactly 31 days' => ['2027-01-26 10:00:00 UTC', null];
        yield 'exactly 31 days, other offset' => ['2027-01-26 11:00:00+01:00', null];
        yield '31 days and one second' => ['2027-01-26 10:00:01 UTC', 'horizon'];
        yield 'a year' => ['2027-12-26 10:00:00 UTC', 'horizon'];
    }

    #[DataProvider('horizon')]
    public function testTheHorizon(string $validUntil, ?string $reason): void
    {
        $body = $this->presenter()->present($this->season('/s.webp', null, $validUntil), $this->request());

        if ($reason === null) {
            self::assertNotNull($body);
            self::assertSame([], $this->logger->records);

            return;
        }
        self::assertNull($body);
        self::assertSame([[$reason === 'expired' ? 'debug' : 'warning', $reason]], $this->reasons(), 'past = debug only; beyond the horizon = dropped with a warning, never clamped');
    }

    public function testAnUnknownKeyPassesThroughUnchanged(): void
    {
        $season = new ClientSeason('aurora-borealis', new ClientSeasonScene('/s.webp', 10, 10, 'Lights'), 'Hi', 'Hi', new DateTimeImmutable('2027-01-01 UTC'), new ClientSeasonOrnament('northern-light', '/o.svg'));
        $body   = $this->presenter()->present($season, $this->request());

        self::assertSame('aurora-borealis', $body['key'] ?? null, 'keys are an OPEN list: shape only, never an enum');
        self::assertSame('northern-light', $body['ornament']['key'] ?? null);

        // Spec 327: autumn / halloween with leaf / pumpkin need no bundle change.
        foreach (['autumn' => 'leaf', 'halloween' => 'pumpkin'] as $key => $ornament) {
            $body = $this->presenter()->present(new ClientSeason($key, new ClientSeasonScene('/s.webp', 10, 10), 'Hi', 'Hi', new DateTimeImmutable('2027-01-01 UTC'), new ClientSeasonOrnament($ornament, '/o.svg')), $this->request());
            self::assertSame([$key, $ornament], [$body['key'] ?? null, $body['ornament']['key'] ?? null]);
        }
    }

    public function testAThrowingSourceOmitsTheKeyAndLogsTheExceptionClassOnly(): void
    {
        $source       = new StubClientSeasonSource();
        $source->fail = true;

        self::assertNull($this->presenter($source)->seasonFor(new TestUser('7', 'ana@example.com'), 'es', 'org:acme', $this->request()));
        self::assertCount(1, $this->logger->records, 'one warning');
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame(['bundle' => 'time_track', 'action' => 'client_season', 'exception' => RuntimeException::class], $this->logger->records[0]['context']);
        $this->assertNoValueLogged(StubClientSeasonSource::SECRET);
        $this->assertNoValueLogged('ana@example.com');
        self::assertSame([['ana@example.com', 'es', 'org:acme']], $source->asked, 'asked once, with the locale and the context');
    }

    public function testAValueObjectThatThrowsInsideTheSourceIsAFailureToo(): void
    {
        $source = new class implements ClientUserSeasonSourceInterface {
            public function seasonFor(TimeTrackUserRef $user, string $locale, ?string $context): ClientSeason
            {
                return new ClientSeason('Bad Key', new ClientSeasonScene('/s.webp', 1, 1), 'Hi', 'Hi', new DateTimeImmutable('2027-01-01 UTC'));
            }
        };

        self::assertNull($this->presenter($source)->seasonFor(new TestUser('7', 'ana@example.com'), 'en', null, $this->request()));
        self::assertSame([['warning', 'InvalidArgumentException']], array_map(static fn (array $r): array => [$r['level'], $r['context']['exception'] ?? null], $this->logger->records));
    }

    public function testErrorsAreCaughtToo(): void
    {
        $source = new class implements ClientUserSeasonSourceInterface {
            public function seasonFor(TimeTrackUserRef $user, string $locale, ?string $context): ?ClientSeason
            {
                throw new TypeError('host bug');
            }
        };

        self::assertNull($this->presenter($source)->seasonFor(new TestUser('7', 'ana@example.com'), 'en', null, $this->request()));
        self::assertSame(TypeError::class, $this->logger->records[0]['context']['exception'] ?? null);
    }

    public function testNoSourceOrANullAnswerSendsNothing(): void
    {
        $off = $this->presenter(null);
        self::assertFalse($off->isEnabled());
        self::assertNull($off->seasonFor(new TestUser('7', 'ana@example.com'), 'en', null, $this->request()));

        $source       = new StubClientSeasonSource();
        $source->none = true;
        $on           = $this->presenter($source);
        self::assertTrue($on->isEnabled());
        self::assertNull($on->seasonFor(new TestUser('7', 'ana@example.com'), 'en', null, $this->request()));
        self::assertSame([], $this->logger->records, 'no season is not an error');
    }

    public function testWorkerModeOneInstanceServesEveryRequestAndUserOnItsOwn(): void
    {
        // FrankenPHP worker mode, kernel reset false: one presenter for every request, nothing kept between calls.
        $source             = new StubClientSeasonSource();
        $source->validUntil = '2027-01-02 10:00:00 UTC';
        $presenter          = $this->presenter($source);

        for ($round = 0; $round < 20; ++$round) {
            $ana = $presenter->seasonFor(new TestUser('1', 'ana@example.com'), 'es', null, $this->request('https://one.example.com'));
            $bob = $presenter->seasonFor(new TestUser('2', 'bob@example.com'), 'de', 'org:acme', $this->request('https://two.example.com'));

            self::assertSame(['Hello ana (es)', 'Hello (es)'], [$ana['greeting'] ?? null, $ana['greeting_anonymous'] ?? null], sprintf('round %d', $round));
            self::assertSame(['Hello bob (de)', 'Hello (de)'], [$bob['greeting'] ?? null, $bob['greeting_anonymous'] ?? null], sprintf('round %d', $round));
            self::assertSame('https://one.example.com/api/time-track/v1/season/assets/0123abcd.webp', $ana['scene']['url'] ?? null, 'the request origin is read per call');
            self::assertSame('https://two.example.com/api/time-track/v1/season/assets/0123abcd.webp', $bob['scene']['url'] ?? null);
        }
        self::assertCount(40, $source->asked, 'asked once per call, nothing cached by the bundle');
        self::assertSame(['ana@example.com', 'bob@example.com'], array_column([$source->asked[0], $source->asked[1]], 0));
    }

    public function testLogRecordsNeverCarryAValue(): void
    {
        $presenter = $this->presenter();
        $presenter->present($this->season('https://tracker.example.net/s.webp'), $this->request());
        $presenter->present($this->season('/s.webp', 'http://beacon.test/o.svg'), $this->request());
        $presenter->present($this->season('/s.webp', null, '2028-01-01 UTC'), $this->request());

        self::assertSame([['warning', 'scene_url_origin'], ['warning', 'ornament_url_scheme'], ['warning', 'horizon']], $this->reasons());
        foreach (['tracker', 'beacon.test', 'winter', 'Hello', 'Snow', '2028'] as $value) {
            $this->assertNoValueLogged($value);
        }
    }

    /**
     * @param list<string> $allowed
     */
    private function presenter(?ClientUserSeasonSourceInterface $source = null, ?string $origin = null, array $allowed = []): ClientSeasonPresenter
    {
        return new ClientSeasonPresenter($source, $origin, $allowed, new MockClock(self::NOW), $this->logger);
    }

    private function request(string $origin = 'https://beacon.test'): Request
    {
        return Request::create($origin . '/api/time-track/v1/me');
    }

    private function season(string $sceneUrl, ?string $ornamentUrl = null, string $validUntil = '2027-01-01 00:00:00 UTC'): ClientSeason
    {
        return new ClientSeason('winter', new ClientSeasonScene($sceneUrl, 1920, 1080, 'Snow'), 'Hello Ana', 'Hello', new DateTimeImmutable($validUntil), $ornamentUrl !== null ? new ClientSeasonOrnament('snowflake', $ornamentUrl) : null);
    }

    /**
     * @return list<array{string, mixed}>
     */
    private function reasons(): array
    {
        return array_map(static fn (array $record): array => [$record['level'], $record['context']['reason'] ?? null], $this->logger->records);
    }

    private function assertNoValueLogged(string $value): void
    {
        $logged = implode("\n", [...$this->logger->messages(), ...$this->logger->contextValues()]);
        self::assertStringNotContainsString($value, $logged);
    }
}
