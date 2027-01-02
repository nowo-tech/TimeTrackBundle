<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use Nowo\TimeTrackBundle\Subject\ActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Subject\ContextualActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Tests\Fixtures\ActivityTypeContext\SessionOnly\SessionActivityTypeProvider;
use Nowo\TimeTrackBundle\Tests\Support\FunctionalKernel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\KernelInterface;

use function array_filter;
use function array_values;

/**
 * Since 2.18.0 (Beacon #810, the Desktop report "GET activity-types is empty over Bearer"): a host that keeps the 2.1
 * {@see ActivityTypeProviderInterface} is still asked, without the person (fallback). A provider that reads the person
 * from the security token — as Beacon's did — sees one on the web and none on the client API, where the bundle checks
 * the Bearer token itself and sets no security token: the same person gets the types on the web and an empty list from
 * the Desktop. The fix is the host's: implement {@see ContextualActivityTypeProviderInterface}
 * ({@see ActivityTypeContextClientApiTest}).
 */
final class ActivityTypeLegacyProviderClientApiTest extends FunctionalTestCase
{
    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new FunctionalKernel(self::timeTrackConfig(), serviceFixture: 'ActivityTypeContext/SessionOnly');
    }

    protected static function timeTrackConfig(): array
    {
        return ['entries' => ['require_activity_type' => true]];
    }

    /**
     * The first request a process handles drops a session cookie set by loginUser() before it: one throw-away request.
     */
    public static function setUpBeforeClass(): void
    {
        self::createClient()->request('GET', '/tools/time-track');
        self::ensureKernelShutdown();
    }

    public function testTheLegacyProviderIsAskedWithoutThePerson(): void
    {
        self::assertInstanceOf(SessionActivityTypeProvider::class, self::getContainer()->get(ActivityTypeProviderInterface::class));

        // Client API: no security token, so the session-reading provider answers none.
        $body = $this->api('GET', '/api/time-track/activity-types', null, $this->login());
        self::assertResponseIsSuccessful();
        self::assertSame([], $body['activityTypes'] ?? null);

        // Web: the firewall set the person, so the same provider answers.
        $this->client->loginUser($this->user, 'main');
        $crawler = $this->client->request('GET', '/tools/time-track');
        $this->client->submit($crawler->selectButton('Start')->first()->form());
        $page = $this->client->followRedirect();
        self::assertSame(['dev', 'support'], array_values(array_filter($page->filter('select[name="activity_type"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value')))));
    }
}
