<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Controller\TimeTrackCalendarApiController;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Event\TimeEntryCorrectedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Stub\StubCorrelationIdProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use const DATE_ATOM;

/**
 * Since 2.5.0: a configured `correlation_id_provider` puts the request's id on the revision rows and the events; the
 * corrections share the PATCH budget (120 per hour per token).
 */
final class EntryRevisionCorrelationTest extends FunctionalTestCase
{
    protected static function timeTrackConfig(): array
    {
        return ['correlation_id_provider' => StubCorrelationIdProvider::class, 'client_api' => ['rate_limit' => ['per_token' => 0]]];
    }

    public function testTheCorrelationIdOfTheRequestIsKeptAndCorrectionsShareThePatchBudget(): void
    {
        $this->freezeRateLimitClock();
        $provider = self::getContainer()->get(StubCorrelationIdProvider::class);
        self::assertInstanceOf(StubCorrelationIdProvider::class, $provider);
        $provider->current = 'trace-0af7651916cd43dd';
        /** @var list<TimeEntryCorrectedEvent> $events */
        $events     = [];
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(TimeTrackEvents::TIME_ENTRY_CORRECTED, static function (TimeEntryCorrectedEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);
        $start = (new DateTimeImmutable('today -1 day'))->setTime(9, 0);
        $entry = new TimeEntry($user, 'task-1', 'Task', null, $start, $start->modify('+30 minutes'), 1800, TimeEntrySource::Desktop);
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);
        $token = (string) $auth->issueToken($user, ClientType::Desktop, null, [ClientScope::EntriesWrite, ClientScope::EntriesRead])['token'];

        $list    = $this->api('GET', '/api/time-track/entries', null, $token);
        $version = (string) ($list['entries'][0]['version'] ?? '');
        $fixed   = $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $version, 'endedAt' => $start->modify('+10 minutes')->format(DATE_ATOM)], $token);
        self::assertResponseIsSuccessful();
        $history = $this->api('GET', '/api/time-track/entries/' . $entry->getId() . '/revisions', null, $token);
        self::assertSame('trace-0af7651916cd43dd', $history['revisions'][0]['correlationId'] ?? null);
        self::assertSame('trace-0af7651916cd43dd', $events[0]->correlationId ?? null);
        $this->clearEntityManagers();
        $stored = $this->bundleEntityManager()->find(TimeEntry::class, $entry->getId());
        self::assertInstanceOf(TimeEntry::class, $stored);
        self::assertSame([(string) $this->user->getId(), 1], [$stored->getCorrectedBy(), $stored->getCorrectionCount()]);

        // 120 PATCH calls per hour per token: the stale-version answers count too.
        for ($i = 1; $i < TimeTrackCalendarApiController::ENTRIES_PER_HOUR; ++$i) {
            $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => $version, 'note' => 'x'], $token);
        }
        $limited = $this->api('PATCH', '/api/time-track/entries/' . $entry->getId(), ['version' => (string) ($fixed['entry']['version'] ?? ''), 'note' => 'x'], $token);
        self::assertResponseStatusCodeSame(429);
        self::assertSame('rate_limited', $limited['error'] ?? null);
    }
}
