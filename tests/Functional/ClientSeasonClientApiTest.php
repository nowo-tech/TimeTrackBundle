<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Tests\Stub\StubClientContextPolicy;
use Nowo\TimeTrackBundle\Tests\Stub\StubClientSeasonSource;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Nowo\TimeTrackBundle\Tests\Support\JsonSchemaSubset;
use Nowo\TimeTrackBundle\Tests\Support\RecordingLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

use function array_column;
use function assert;
use function dirname;
use function file_get_contents;
use function is_array;
use function json_decode;
use function json_encode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.17.0 (Beacon spec 324): `GET me.season` through the kernel with `client_api.season.provider`. The v1 and the
 * legacy path answer the same season, valid against `docs/schemas/season.v1.json`, with `features.season`; the source is
 * asked once per `GET me` with the request's context; a failing source answers 200 without the key and one warning with
 * the exception class only; and in FrankenPHP worker mode (kernel kept, no services resetter) two people taking turns
 * each get their own season only.
 */
final class ClientSeasonClientApiTest extends FunctionalTestCase
{
    /** An https request origin (relative season URLs are sent absolute on it). */
    private const HTTPS = ['HTTPS' => 'on', 'HTTP_HOST' => 'beacon.test'];

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        // Not debug, as a production worker.
        return new FunctionalKernel(self::timeTrackConfig(), false, false, false);
    }

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => [
                'season'     => ['provider' => StubClientSeasonSource::class],
                'context'    => ['policy' => StubClientContextPolicy::class, 'header' => 'X-Beacon-Context'],
                'rate_limit' => ['per_token' => 0, 'per_ip' => 0],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->source()->reset();
        $policy = self::getContainer()->get(StubClientContextPolicy::class);
        self::assertInstanceOf(StubClientContextPolicy::class, $policy);
        $policy->reset();
        $this->logger()->records = [];
    }

    public function testTheV1AndLegacyPathsAnswerTheSeasonOfTheSchema(): void
    {
        $token = $this->login();
        /** @var array<string, mixed> $schema */
        $schema = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/docs/schemas/season.v1.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach (['/api/time-track/v1/me', '/api/time-track/me'] as $path) {
            $body = $this->api('GET', $path, null, $token, ['HTTP_ACCEPT_LANGUAGE' => 'es'] + self::HTTPS);
            self::assertResponseIsSuccessful();
            self::assertSame('no-cache, private', $this->client->getResponse()->headers->get('Cache-Control'), 'me headers unchanged');
            self::assertTrue($body['features']['season'] ?? null, $path);
            self::assertIsArray($body['season'] ?? null, $path);
            self::assertSame([], JsonSchemaSubset::validate($body['season'], $schema), $path . ': the payload matches the published schema');
            self::assertSame('Hello person (es)', $body['season']['greeting'] ?? null);
            self::assertSame('Hello (es)', $body['season']['greeting_anonymous'] ?? null);
            self::assertSame('https://beacon.test/api/time-track/v1/season/assets/0123abcd.webp', $body['season']['scene']['url'] ?? null, 'relative URLs are sent absolute');
            self::assertSame('https://beacon.test/api/time-track/v1/season/assets/4567ef01.svg', $body['season']['ornament']['url'] ?? null);
        }
        self::assertSame([['person@example.com', 'es', null], ['person@example.com', 'es', null]], $this->source()->asked, 'once per GET me; no context header = null');
    }

    public function testTheSeasonIsServedWithAnEmptyAnonymousGreeting(): void
    {
        $this->source()->noAnonymous = true;
        $token                       = $this->login();
        /** @var array<string, mixed> $schema */
        $schema = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/docs/schemas/season.v1.json'), true, 512, JSON_THROW_ON_ERROR);

        $body = $this->api('GET', '/api/time-track/v1/me', null, $token, ['HTTP_ACCEPT_LANGUAGE' => 'es'] + self::HTTPS);

        self::assertResponseIsSuccessful();
        self::assertIsArray($body['season'] ?? null, 'the season is not lost');
        self::assertArrayHasKey('greeting_anonymous', $body['season']);
        self::assertSame('', $body['season']['greeting_anonymous']);
        self::assertSame('Hello person (es)', $body['season']['greeting'] ?? null);
        self::assertSame([], JsonSchemaSubset::validate($body['season'], $schema));
    }

    public function testTheContextIsTheRequestsMeContext(): void
    {
        $token = $this->login();
        // No Accept-Language (the browser kit sends `en-us` by default): the default locale.
        $body = $this->api('GET', '/api/time-track/v1/me', null, $token, ['HTTP_X_BEACON_CONTEXT' => 'org:acme', 'HTTP_ACCEPT_LANGUAGE' => ''] + self::HTTPS);

        self::assertResponseIsSuccessful();
        self::assertSame('org:acme', $body['context'] ?? null);
        self::assertSame([['person@example.com', 'en', 'org:acme']], $this->source()->asked);
        self::assertIsArray($body['season'] ?? null);

        // A plain http request origin (absolute URI: the browser kit resolves a relative one against the last request):
        // the season is dropped (clients always get https), the response still 200.
        $body = $this->api('GET', 'http://localhost/api/time-track/v1/me', null, $token, ['HTTPS' => 'off']);
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('season', $body ?? []);
    }

    public function testAFailingSourceAnswers200WithoutTheKey(): void
    {
        $token                = $this->login();
        $this->source()->fail = true;
        $this->client->request('GET', '/api/time-track/v1/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] + self::HTTPS);

        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $body    = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertArrayNotHasKey('season', $body);
        self::assertTrue($body['features']['season'] ?? null);
        self::assertStringNotContainsString(StubClientSeasonSource::SECRET, $content);

        $warnings = [];
        foreach ($this->logger()->records as $record) {
            if (($record['context']['action'] ?? null) === 'client_season') {
                $warnings[] = [$record['level'], $record['context']];
            }
        }
        self::assertSame([['warning', ['bundle' => 'time_track', 'action' => 'client_season', 'exception' => 'RuntimeException']]], $warnings, 'one warning, the exception class only');
    }

    public function testNotAskedOnErrorAnswersOrOtherRoutes(): void
    {
        $token = $this->login();
        $this->client->request('OPTIONS', '/api/time-track/v1/me', [], [], ['HTTP_ORIGIN' => 'chrome-extension://unknown', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']);
        $this->api('GET', '/api/time-track/v1/me', null, 'not-a-token');
        self::assertResponseStatusCodeSame(401);
        $this->api('GET', '/api/time-track/v1/me', null, $token, ['HTTP_X_BEACON_CONTEXT' => 'org:other']);
        self::assertResponseStatusCodeSame(403);
        $this->api('GET', '/api/time-track/v1/me/capabilities', null, $token);
        $this->api('GET', '/api/time-track/v1/timer', null, $token);
        $this->api('GET', '/api/time-track/v1/tasks', null, $token);

        self::assertSame([], $this->source()->asked);
    }

    public function testWorkerModeTwoPeopleTakingTurnsGetTheirOwnSeason(): void
    {
        $this->createUser('other@example.com');
        $tokens = ['person' => $this->login(), 'other' => $this->login('other@example.com')];

        for ($round = 0; $round < 20; ++$round) {
            $mine   = $this->call($tokens['person'], 'es');
            $theirs = $this->call($tokens['other'], 'de');

            self::assertSame('Hello person (es)', $mine['season']['greeting'] ?? null, sprintf('round %d', $round));
            self::assertSame('Hello other (de)', $theirs['season']['greeting'] ?? null, sprintf('round %d', $round));
            self::assertStringNotContainsString('person', json_encode($theirs['season'] ?? null, JSON_THROW_ON_ERROR), sprintf('round %d: nothing of the first person', $round));
        }
        self::assertCount(40, $this->source()->asked);
        self::assertSame(['person@example.com', 'other@example.com'], array_column([$this->source()->asked[0], $this->source()->asked[1]], 0));
    }

    private function source(): StubClientSeasonSource
    {
        $source = self::getContainer()->get(StubClientSeasonSource::class);
        self::assertInstanceOf(StubClientSeasonSource::class, $source);

        return $source;
    }

    private function logger(): RecordingLogger
    {
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }

    /**
     * One GET me straight through the container's `http_kernel` (no services resetter), 200 expected; the JSON body.
     *
     * @return array<mixed>
     */
    private function call(string $token, string $locale): array
    {
        $kernel = self::getContainer()->get('http_kernel');
        assert($kernel instanceof HttpKernelInterface && $kernel instanceof TerminableInterface);
        $request  = Request::create('https://beacon.test/api/time-track/v1/me', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT_LANGUAGE' => $locale, 'REMOTE_ADDR' => '203.0.113.7']);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue(is_array($body));

        return $body;
    }
}
