<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Subject\ContextualActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Tests\Fixtures\ActivityTypeContext\Contextual\PersonActivityTypeProvider;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

use function array_column;
use function array_filter;
use function array_values;
use function assert;
use function is_array;
use function json_decode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.18.0 (Beacon #810): a host {@see ContextualActivityTypeProviderInterface} gets the person of the request — the
 * token's person on the client API (Bearer, no security token set), the signed-in person on the web — so a Desktop
 * token sees the same activity types as the same person's web session, `GET activity-types` and the `activityTypeKey`
 * check of `timer/allocate` agree, and `entries.require_activity_type` can be met from the Desktop.
 */
final class ActivityTypeContextClientApiTest extends FunctionalTestCase
{
    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new FunctionalKernel(self::timeTrackConfig(), serviceFixture: 'ActivityTypeContext/Contextual');
    }

    protected static function timeTrackConfig(): array
    {
        return [
            'client_api' => ['rate_limit' => ['per_token' => 0]],
            'entries'    => ['require_activity_type' => true],
        ];
    }

    /**
     * The first request a process handles drops a session cookie set by loginUser() before it: one throw-away request.
     */
    public static function setUpBeforeClass(): void
    {
        self::createClient()->request('GET', '/tools/time-track');
        self::ensureKernelShutdown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider()->reset();
    }

    public function testTheHostAliasIsTheSlot(): void
    {
        self::assertInstanceOf(PersonActivityTypeProvider::class, self::getContainer()->get(ContextualActivityTypeProviderInterface::class));
    }

    public function testABearerTokenSeesTheSameTypesAsTheWebSessionOfThePerson(): void
    {
        $this->provider()->members = [(string) $this->user->getId()];

        // Desktop's default scopes (timer:read, timer:write, tasks:read, entries:read).
        $api = $this->api('GET', '/api/time-track/activity-types', null, $this->login());
        self::assertResponseIsSuccessful();
        self::assertSame(['scopeKey' => null, 'activityTypes' => [['key' => 'dev', 'label' => 'Development', 'group' => null], ['key' => 'support', 'label' => 'Support', 'group' => null]]], $api);
        self::assertSame([(string) $this->user->getId(), '', ''], $this->provider()->asked[0] ?? null, 'asked with the token\'s person');

        // The same person's web session: the Stop form of the timer page offers the same keys.
        $this->client->loginUser($this->user, 'main');
        $crawler = $this->client->request('GET', '/tools/time-track');
        $this->client->submit($crawler->selectButton('Start')->first()->form());
        $page = $this->client->followRedirect();
        self::assertSame(['dev', 'support'], array_values(array_filter($page->filter('select[name="activity_type"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value')))));
        self::assertSame(array_column($api['activityTypes'], 'key'), ['dev', 'support']);
    }

    public function testAnotherPersonsTokenSeesNoneOfThem(): void
    {
        $this->provider()->members = [(string) $this->user->getId()];
        $this->createUser('other@example.com');

        $body = $this->api('GET', '/api/time-track/activity-types', null, $this->login('other@example.com'));
        self::assertResponseIsSuccessful();
        self::assertSame([], $body['activityTypes'] ?? null);
    }

    public function testTimerAllocateChecksTheKeyForTheTokensPerson(): void
    {
        $this->provider()->members = [(string) $this->user->getId()];
        $token                     = $this->login();
        $this->api('POST', '/api/time-track/timer/start', ['taskId' => 'task-1'], $token);
        self::assertResponseIsSuccessful();

        $body = $this->api('POST', '/api/time-track/timer/allocate', ['activityTypeKey' => 'support'], $token);
        self::assertResponseIsSuccessful();
        self::assertSame('support', $body['timer']['activityType']['key'] ?? null);
        self::assertSame('activity_type_inactive', $this->api('POST', '/api/time-track/timer/allocate', ['activityTypeKey' => 'legacy'], $token)['error'] ?? null);

        // The same key for a person who does not see it: refused, as on the web.
        $this->createUser('other@example.com');
        $other = $this->login('other@example.com');
        $this->api('POST', '/api/time-track/timer/start', ['taskId' => 'task-1'], $other);
        self::assertResponseIsSuccessful();
        $refused = $this->api('POST', '/api/time-track/timer/allocate', ['activityTypeKey' => 'support'], $other);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('activity_type_unknown', $refused['error'] ?? null);
    }

    public function testAnInteractiveStopWithTheRequiredTypeWorksFromTheDesktop(): void
    {
        $this->provider()->members = [(string) $this->user->getId()];
        $token                     = $this->login();
        $this->api('POST', '/api/time-track/timer/start', ['taskId' => 'task-1'], $token);
        self::assertSame('activity_type_required', $this->api('POST', '/api/time-track/timer/stop', [], $token)['error'] ?? null);

        $this->api('POST', '/api/time-track/timer/stop', ['activityTypeKey' => 'dev'], $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['dev'], $this->bundleEntityManager()->getConnection()->fetchFirstColumn('SELECT activity_type_key FROM time_track_entries'));
    }

    /**
     * FrankenPHP worker mode (kernel kept, no services reset): two people take turns on one container and each gets the
     * answer for themselves only; the provider is asked once per request.
     */
    public function testWorkerModeTwoPeopleTakingTurnsGetTheirOwnTypes(): void
    {
        $this->provider()->members = [(string) $this->user->getId()];
        $this->createUser('other@example.com');
        $tokens = ['member' => $this->login(), 'other' => $this->login('other@example.com')];
        $kernel = self::getContainer()->get('http_kernel');
        assert($kernel instanceof HttpKernelInterface && $kernel instanceof TerminableInterface);

        for ($round = 0; $round < 10; ++$round) {
            foreach (['member' => ['dev', 'support'], 'other' => []] as $who => $expected) {
                $request  = Request::create('https://beacon.test/api/time-track/activity-types', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokens[$who], 'REMOTE_ADDR' => '203.0.113.7']);
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
                $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertTrue(is_array($body) && is_array($body['activityTypes'] ?? null));
                self::assertSame($expected, array_column($body['activityTypes'], 'key'), sprintf('round %d, %s', $round, $who));
            }
        }
        self::assertCount(20, $this->provider()->asked);
    }

    private function provider(): PersonActivityTypeProvider
    {
        $provider = self::getContainer()->get(PersonActivityTypeProvider::class);
        self::assertInstanceOf(PersonActivityTypeProvider::class, $provider);

        return $provider;
    }
}
