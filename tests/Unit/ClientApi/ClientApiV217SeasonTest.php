<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\ClientApi;

use Nowo\TimeTrackBundle\Bridge\StubTaskProvider;
use Nowo\TimeTrackBundle\Client\ClientAuthenticatorInterface;
use Nowo\TimeTrackBundle\Client\ClientAuthResult;
use Nowo\TimeTrackBundle\Client\ClientSeasonPresenter;
use Nowo\TimeTrackBundle\Client\ConfigClientApiSettingsProvider;
use Nowo\TimeTrackBundle\Controller\TimeTrackClientApiController;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Port\Internal\ClientUserLocaleProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\ClientUserProfileProviderInterface;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientSeasonSource;
use Nowo\TimeTrackBundle\Tests\Stub\TestUser;
use Nowo\TimeTrackBundle\Tests\Support\ClientApiStack;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_column;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.17.0 (Beacon spec 324): `GET me.season` and `me.features.season`. Without a source the body is byte for byte
 * the 2.16 one; with one the source is asked exactly once per successful `GET me` (never on `OPTIONS`, `401` or another
 * route), in the locale Accept-Language → `me.locale` → `%kernel.default_locale%`, with the request's context; a failing
 * source still answers 200 without the key. The stack clock is fixed at 2026-11-02 10:00:00 UTC.
 */
final class ClientApiV217SeasonTest extends TestCase
{
    private StubClientSeasonSource $source;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->source             = new StubClientSeasonSource();
        $this->source->validUntil = '2026-11-09 10:00:00 UTC';
        $this->logger             = new RecordingLogger();
    }

    public function testWithoutASourceTheBodyIsThe216One(): void
    {
        [$plain, $token]  = $this->controller(null);
        $before           = (string) $plain->me($this->request($token))->getContent();
        [$off, $offToken] = $this->controller(new ClientSeasonPresenter(null));
        $after            = (string) $off->me($this->request($offToken))->getContent();

        self::assertSame($before, $after, 'a presenter without a source changes nothing');
        $body = $this->decode($after);
        self::assertArrayNotHasKey('season', $body);
        self::assertIsArray($body['features'] ?? null);
        self::assertArrayNotHasKey('season', $body['features']);
    }

    public function testWithASourceOnlyTheSeasonKeysAreAdded(): void
    {
        [$plain, $token] = $this->controller(null);
        $before          = $this->decode((string) $plain->me($this->request($token))->getContent());
        [$on, $onToken]  = $this->controller($this->presenter());
        $after           = $this->decode((string) $on->me($this->request($onToken))->getContent());

        self::assertIsArray($after['features'] ?? null);
        self::assertTrue($after['features']['season'] ?? null, 'features.season: the server supports the key');
        self::assertSame([
            'key'   => 'winter',
            'scene' => [
                'url'    => 'https://beacon.test/api/time-track/v1/season/assets/0123abcd.webp',
                'width'  => 1920,
                'height' => 1080,
                'alt'    => 'Snow on the hills',
            ],
            'greeting'           => 'Hello person (en)',
            'greeting_anonymous' => 'Hello (en)',
            'ornament'           => ['key' => 'snowflake', 'url' => 'https://beacon.test/api/time-track/v1/season/assets/4567ef01.svg'],
            'valid_until'        => '2026-11-09T10:00:00+00:00',
        ], $after['season'] ?? null);

        unset($after['season'], $after['features']['season']);
        self::assertSame($before, $after, 'nothing else changes');
    }

    public function testTheSourceIsAskedOncePerSuccessfulMeAndNeverElsewhere(): void
    {
        [$controller, $token] = $this->controller($this->presenter());

        self::assertSame(200, $controller->me($this->request($token))->getStatusCode());
        self::assertCount(1, $this->source->asked, 'exactly once');

        $preflight = Request::create('https://beacon.test/api/time-track/v1/me', 'OPTIONS', [], [], [], ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_ORIGIN' => 'chrome-extension://unit', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']);
        $controller->me($preflight);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $controller->me($this->request('not-a-token'))->getStatusCode());
        self::assertSame(Response::HTTP_UNAUTHORIZED, $controller->me(Request::create('https://beacon.test/api/time-track/v1/me', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.1']))->getStatusCode(), 'no token: nothing before sign-in');
        $controller->capabilities($this->request($token, '/api/time-track/v1/me/capabilities'));
        $controller->tasks($this->request($token, '/api/time-track/v1/tasks'));
        $controller->timer($this->request($token, '/api/time-track/v1/timer'));

        self::assertCount(1, $this->source->asked, 'not on OPTIONS, 401, me/capabilities or another route');
    }

    public function testAFailingSourceStillAnswers200WithoutTheKey(): void
    {
        $this->source->fail   = true;
        [$controller, $token] = $this->controller($this->presenter());
        $response             = $controller->me($this->request($token));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode((string) $response->getContent());
        self::assertArrayNotHasKey('season', $body);
        self::assertTrue($body['features']['season'] ?? null, 'the server still supports the key');
        self::assertSame(['TimeTrack client season source failed.'], $this->logger->messages());
        self::assertStringNotContainsString(StubClientSeasonSource::SECRET, (string) $response->getContent());

        $this->source->fail = false;
        $this->source->none = true;
        self::assertArrayNotHasKey('season', $this->decode((string) $controller->me($this->request($token))->getContent()), 'null: no key, never null');
    }

    public function testTheLocaleOrderAndTheContext(): void
    {
        // Accept-Language first (best match among the enabled locales).
        [$controller, $token] = $this->controller($this->presenter(), 'pt_BR', ['de', 'fr'], 'es');
        $controller->me($this->request($token, '/api/time-track/v1/me', 'fr-CA,fr;q=0.9,de;q=0.5'));
        // Then me.locale.
        $controller->me($this->request($token));
        // Then %kernel.default_locale%.
        [$noLocale, $noLocaleToken] = $this->controller($this->presenter(), null, [], 'es');
        $noLocale->me($this->request($noLocaleToken));
        // Never empty.
        [$blank, $blankToken] = $this->controller($this->presenter(), null, [], '');
        $blank->me($this->request($blankToken));

        self::assertSame(['fr', 'pt_BR', 'es', 'en'], array_column($this->source->asked, 1));
        self::assertSame([null, null, null, null], array_column($this->source->asked, 2), 'no context policy: me.context is null');
    }

    private function presenter(): ClientSeasonPresenter
    {
        return new ClientSeasonPresenter($this->source, null, [], new MockClock('2026-11-02 10:00:00 UTC'), $this->logger);
    }

    /**
     * @param list<string> $enabledLocales
     *
     * @return array{TimeTrackClientApiController, string}
     */
    private function controller(?ClientSeasonPresenter $season, ?string $userLocale = null, array $enabledLocales = [], string $defaultLocale = 'en'): array
    {
        $user          = new TestUser('42', 'person@example.com');
        $authenticator = $this->createStub(ClientAuthenticatorInterface::class);
        $authenticator->method('authenticate')->willReturn(ClientAuthResult::success($user));
        $stack      = new ClientApiStack($authenticator, new StubTaskProvider(), null, null, new ConfigClientApiSettingsProvider(['chrome-extension://unit']));
        $controller = $stack->apiController(profileProvider: $this->profiles($userLocale), enabledLocales: $enabledLocales, season: $season, defaultLocale: $defaultLocale);

        return [$controller, $stack->authService->issueToken($user, ClientType::Desktop)['token']];
    }

    private function profiles(?string $locale): ClientUserProfileProviderInterface
    {
        return new class($locale) implements ClientUserProfileProviderInterface, ClientUserLocaleProviderInterface {
            public function __construct(private readonly ?string $locale)
            {
            }

            public function getDisplayName(UserInterface $user): string
            {
                return 'Person';
            }

            public function getWorkingHours(UserInterface $user): ?array
            {
                return null;
            }

            public function getLocale(UserInterface $user): ?string
            {
                return $this->locale;
            }
        };
    }

    private function request(string $token, string $path = '/api/time-track/v1/me', ?string $acceptLanguage = null): Request
    {
        $request = Request::create('https://beacon.test' . $path, 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.1']);
        $request->headers->set('Authorization', 'Bearer ' . $token);
        // Request::create() sends `Accept-Language: en-us,en;q=0.5` by default: a request without the header drops it.
        if ($acceptLanguage !== null) {
            $request->headers->set('Accept-Language', $acceptLanguage);
        } else {
            $request->headers->remove('Accept-Language');
        }

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $content): array
    {
        /** @var array<string, mixed> $body */
        $body = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }
}
