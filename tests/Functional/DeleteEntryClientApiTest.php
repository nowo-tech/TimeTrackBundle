<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Controller\TimeTrackCalendarApiController;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Enum\TimesheetLockReason;
use Nowo\TimeTrackBundle\Event\TimeEntryAccessCheckEvent;
use Nowo\TimeTrackBundle\Event\TimeEntryDeletedEvent;
use Nowo\TimeTrackBundle\Event\TimeTrackEvents;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryData;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Service\TimeEntryDeletionService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedScopeProvider;
use Nowo\TimeTrackBundle\Tests\Support\ServiceCopy;
use Nowo\TimeTrackBundle\Tests\Support\TimesheetFixtures;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_column;
use function array_map;
use function array_values;
use function strtoupper;

/**
 * Since 2.5.0 (desktop client request UXA-20, "Discard" of a too-short timer entry): `DELETE entries/{id}` deletes one of the
 * caller's own live entries — 204, or 404 for an unknown id and another user's entry alike, 409 for the running timer, an
 * imported entry and a locked, approved or submitted period, 403 without `entries:write` or when the host denies it,
 * 429 past 120 per hour. Not tied to `manual_entries.enabled` (off here): timer entries are deleted too.
 */
final class DeleteEntryClientApiTest extends FunctionalTestCase
{
    /** @var list<TimeEntryDeletedEvent> */
    private array $audit = [];

    protected static function timeTrackConfig(): array
    {
        return [
            'timesheets' => ['enabled' => true, 'scope_provider' => FixedScopeProvider::class, 'approver_provider' => StubTimesheetApproverProvider::class],
            'client_api' => ['rate_limit' => ['per_token' => 0]],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $scopes = self::getContainer()->get(FixedScopeProvider::class);
        self::assertInstanceOf(FixedScopeProvider::class, $scopes);
        $scopes->memberships = [(string) $this->user->getId() => ['org-a']];
        $this->audit         = [];
        $this->dispatcher()->addListener(TimeTrackEvents::TIME_ENTRY_DELETED, function (TimeEntryDeletedEvent $event): void {
            $this->audit[] = $event;
        });
    }

    public function testTheOwnerDiscardsAStoppedTimerEntry(): void
    {
        $timer = $this->token(ClientScope::TimerWrite, ClientScope::EntriesRead);
        $this->api('POST', '/api/time-track/timer/start', ['taskId' => 'task-1'], $timer);
        self::assertResponseStatusCodeSame(201);
        $stopped = $this->api('POST', '/api/time-track/timer/stop', [], $timer);
        $id      = (string) ($stopped['entry']['id'] ?? '');
        self::assertNotSame('', $id);

        $token  = $this->token(ClientScope::EntriesWrite);
        $answer = $this->api('DELETE', '/api/time-track/entries/' . $id, null, $token);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($answer);
        self::assertSame('no-store, private', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entries'));
        self::assertSame([], $this->api('GET', '/api/time-track/entries', null, $timer)['entries'] ?? null);
        self::assertCount(1, $this->audit);
        $owner = (string) $this->user->getId();
        self::assertSame([$id, $owner, $owner, 'task-1', 'desktop', 'api'], [$this->audit[0]->entryId, $this->audit[0]->ownerId, $this->audit[0]->actorId, $this->audit[0]->taskId, $this->audit[0]->source, $this->audit[0]->via]);

        $this->api('DELETE', '/api/time-track/entries/' . $id, null, $token);
        self::assertResponseStatusCodeSame(404, 'a second delete finds nothing');
        self::assertCount(1, $this->audit);

        // The v1 path is the same route; the preflight answers 204 with DELETE allowed.
        $v1 = $this->entry(3);
        $this->api('DELETE', '/api/time-track/v1/entries/' . $v1->getId(), null, $token);
        self::assertResponseStatusCodeSame(204);
        $this->api('OPTIONS', '/api/time-track/entries/' . $id, null, null, ['HTTP_ORIGIN' => 'chrome-extension://functional']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('GET, POST, PATCH, DELETE, OPTIONS', $this->client->getResponse()->headers->get('Access-Control-Allow-Methods'));
    }

    public function testAnotherUsersEntryAndUnknownIdsAnswer404(): void
    {
        $entry = $this->entry(2);
        $other = $this->createUser('other@example.com');

        $body = $this->api('DELETE', '/api/time-track/entries/' . $entry->getId(), null, $this->tokenFor($other, ClientScope::EntriesWrite));
        self::assertResponseStatusCodeSame(404, 'another user\'s entry looks like an unknown one');
        self::assertSame('not_found', $body['error'] ?? null);
        $this->api('DELETE', '/api/time-track/entries/unknown-id', null, $this->token(ClientScope::EntriesWrite));
        self::assertResponseStatusCodeSame(404);
        $this->api('DELETE', '/api/time-track/entries/' . strtoupper($entry->getId()), null, $this->token(ClientScope::EntriesWrite));
        self::assertResponseStatusCodeSame(404, 'a look-alike id looks like an unknown one');
        self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entries'));
        self::assertSame([], $this->audit);
    }

    public function testLockedApprovedAndSubmittedPeriodsAreRefused(): void
    {
        $token = $this->token(ClientScope::EntriesWrite);
        $cases = [
            [10, TimesheetFixtures::locked(...), TimesheetLockReason::Manual, 'period_locked'],
            [17, TimesheetFixtures::locked(...), TimesheetLockReason::Approved, 'period_locked'],
            [24, TimesheetFixtures::submitted(...), null, 'period_submitted'],
        ];
        foreach ($cases as [$daysAgo, $fixture, $reason, $code]) {
            $entry = $this->entry($daysAgo);
            $week  = $entry->getStartedAt()->format('o-\WW');
            $this->entityManager()->persist($reason === null ? $fixture($this->managedUser(), 'org-a', $week) : $fixture($this->managedUser(), 'org-a', $week, 'UTC', $reason));
            $this->entityManager()->flush();

            $answer = $this->api('DELETE', '/api/time-track/entries/' . $entry->getId(), null, $token);
            self::assertResponseStatusCodeSame(409, $code);
            self::assertSame($code, $answer['error'] ?? null);
            self::assertSame($code === 'period_locked', isset($answer['lockedThrough']));
        }
        self::assertSame(3, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entries'));
        self::assertSame([], $this->audit);
    }

    public function testTheRunningTimerIsRefusedWithTimerRunning(): void
    {
        $timer = $this->api('POST', '/api/time-track/timer/start', ['taskId' => 'task-1'], $this->token(ClientScope::TimerWrite));
        $id    = (string) ($timer['timer']['id'] ?? '');

        $answer = $this->api('DELETE', '/api/time-track/entries/' . $id, null, $this->token(ClientScope::EntriesWrite));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('timer_running', $answer['error'] ?? null);
        $this->api('DELETE', '/api/time-track/entries/' . $id, null, $this->tokenFor($this->createUser('other@example.com'), ClientScope::EntriesWrite));
        self::assertResponseStatusCodeSame(404, 'another user\'s timer is not told apart');
        self::assertSame($id, $this->api('GET', '/api/time-track/timer', null, $this->token(ClientScope::TimerRead))['timer']['id'] ?? null, 'the timer keeps running');
        self::assertSame([], $this->audit);
    }

    public function testScopesImportsAndHostDenials(): void
    {
        $entry = $this->entry(2);

        $read = $this->api('DELETE', '/api/time-track/entries/' . $entry->getId(), null, $this->token(ClientScope::EntriesRead, ClientScope::TimerWrite));
        self::assertResponseStatusCodeSame(403);
        self::assertSame('insufficient_scope', $read['error'] ?? null);
        $this->api('DELETE', '/api/time-track/entries/' . $entry->getId());
        self::assertResponseStatusCodeSame(401);

        $start    = new DateTimeImmutable('today -3 days 09:00');
        $imported = TimeEntry::imported($this->managedUser(), new ImportedTimeEntryData('import:1', 'e-1', 'task-1', 'T', null, $start, $start->modify('+1 hour'), 3600, true));
        $this->entityManager()->persist($imported);
        $this->entityManager()->flush();
        $token = $this->token(ClientScope::EntriesWrite);
        self::assertSame('read_only', $this->api('DELETE', '/api/time-track/entries/' . $imported->getId(), null, $token)['error'] ?? null);
        self::assertResponseStatusCodeSame(409);

        foreach ([TeamAccessGuard::ACTION_EDIT, TeamAccessGuard::ACTION_DELETE] as $action) {
            $deny = static function (TimeEntryAccessCheckEvent $event) use ($action): void {
                if ($event->getAction() === $action) {
                    $event->deny();
                }
            };
            $this->dispatcher()->addListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, $deny);
            self::assertSame('forbidden', $this->api('DELETE', '/api/time-track/entries/' . $entry->getId(), null, $token)['error'] ?? null);
            self::assertResponseStatusCodeSame(403, $action);
            $this->dispatcher()->removeListener(TimeTrackEvents::TIME_ENTRY_ACCESS_CHECK, $deny);
        }
        self::assertSame(2, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entries'));
        self::assertSame([], $this->audit);
    }

    public function testDeletesAreLimitedTo120PerHourPerToken(): void
    {
        $token = $this->token(ClientScope::EntriesWrite);
        for ($i = 0; $i < TimeTrackCalendarApiController::ENTRIES_DELETE_PER_HOUR; ++$i) {
            $this->api('DELETE', '/api/time-track/entries/probe-' . $i, null, $token);
            self::assertResponseStatusCodeSame(404);
        }
        $entry  = $this->entry(2);
        $answer = $this->api('DELETE', '/api/time-track/v1/entries/' . $entry->getId(), null, $token);
        self::assertResponseStatusCodeSame(429, 'the unversioned and the v1 path share the budget');
        self::assertSame('rate_limited', $answer['error'] ?? null);
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM time_track_entries'));

        $this->api('DELETE', '/api/time-track/entries/' . $entry->getId(), null, $this->token(ClientScope::EntriesWrite));
        self::assertResponseStatusCodeSame(204, 'another token has its own budget');
    }

    public function testTheServiceIsPublicForHostsAndTheRouteAnswers404WithoutIt(): void
    {
        $service = self::getContainer()->get(TimeEntryDeletionService::class);
        self::assertInstanceOf(TimeEntryDeletionService::class, $service);
        $entry = $this->entry(2);
        $service->delete($this->managedUser(), $entry);
        self::assertSame(['host'], array_values(array_map(static fn (TimeEntryDeletedEvent $e): string => $e->via, $this->audit)));
        self::assertNull($this->bundleEntityManager()->find(TimeEntry::class, $entry->getId()));

        $controller = self::getContainer()->get(TimeTrackCalendarApiController::class);
        self::assertInstanceOf(TimeTrackCalendarApiController::class, $controller);
        $without = ServiceCopy::with($controller, ['deletion' => null]);
        $request = Request::create('/api/time-track/entries/x', 'DELETE', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token(ClientScope::EntriesWrite)]);
        self::assertSame(404, $without->deleteEntry($request, 'x')->getStatusCode());
    }

    public function testTheRouteIsAnEntriesRouteAndNotTiedToManualEntries(): void
    {
        $entry = $this->entry(1, TimeEntrySource::Web);
        $this->api('DELETE', '/api/time-track/entries/' . $entry->getId(), null, $this->token(ClientScope::EntriesWrite));
        self::assertResponseStatusCodeSame(204, 'manual_entries.enabled is false here');
        self::assertSame(['web'], array_column(array_map(static fn (TimeEntryDeletedEvent $e): array => ['source' => $e->source], $this->audit), 'source'));
    }

    private function entry(int $daysAgo, TimeEntrySource $source = TimeEntrySource::Desktop): TimeEntry
    {
        $start = (new DateTimeImmutable('today -' . $daysAgo . ' days'))->setTime(9, 0);
        $entry = (new TimeEntry($this->managedUser(), 'task-1', 'Task', null, $start, $start->modify('+30 seconds'), 30, $source))->assignScopeKey('org-a');
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();

        return $entry;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    private function token(ClientScope ...$scopes): string
    {
        return $this->tokenFor($this->managedUser(), ...$scopes);
    }

    private function managedUser(): AppUser
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);

        return $user;
    }

    private function tokenFor(UserInterface $user, ClientScope ...$scopes): string
    {
        $auth = self::getContainer()->get(ClientAuthService::class);
        self::assertInstanceOf(ClientAuthService::class, $auth);

        return (string) $auth->issueToken($user, ClientType::Desktop, null, array_values($scopes))['token'];
    }
}
