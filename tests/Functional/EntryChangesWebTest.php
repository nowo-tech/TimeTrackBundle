<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Functional;

use DateTimeImmutable;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entry\TimeEntryCorrection;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperationsInterface;
use Nowo\TimeTrackBundle\Enum\EntryChangeChannel;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Query\TimeEntryQueryInterface;
use Nowo\TimeTrackBundle\Service\TimeEntryVoidService;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TimeTrackBundle\Tests\Stub\StubTimesheetApproverProvider;
use Nowo\TimeTrackBundle\Tests\Support\FixedScopeProvider;
use Nowo\TimeTrackBundle\Timesheet\TimesheetService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;

/**
 * Since 2.5.0: the web views mark corrected and voided entries — reports page and week grid badges (also for the
 * approver, with a notice), voided time in no total — and the history page shows the timeline to whoever may see the
 * entry or its timesheet (404 for anyone else).
 */
final class EntryChangesWebTest extends FunctionalTestCase
{
    private AppUser $approver;

    protected static function timeTrackConfig(): array
    {
        return [
            'timesheets' => ['enabled' => true, 'scope_provider' => FixedScopeProvider::class, 'approver_provider' => StubTimesheetApproverProvider::class],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->approver = $this->createUser('boss@example.com');
        $scopes         = self::getContainer()->get(FixedScopeProvider::class);
        self::assertInstanceOf(FixedScopeProvider::class, $scopes);
        $scopes->memberships = [(string) $this->user->getId() => ['org-a'], (string) $this->approver->getId() => ['org-a']];
        $approvers           = self::getContainer()->get(StubTimesheetApproverProvider::class);
        self::assertInstanceOf(StubTimesheetApproverProvider::class, $approvers);
        $approvers->approvers = ['org-a' => [(string) $this->approver->getId() => [(string) $this->user->getId()]]];
    }

    public function testReportsGridAndHistoryShowTheChanges(): void
    {
        $sheets = self::getContainer()->get(TimesheetService::class);
        self::assertInstanceOf(TimesheetService::class, $sheets);
        $week    = $sheets->period($this->user, 'org-a', 'previous');
        $monday  = $week->startsAt('UTC');
        $fixed   = $this->entry($monday->modify('+8 hours'), 3600);
        $dropped = $this->entry($monday->modify('+10 hours'), 1200);
        $this->correct($fixed, 'Corrected note');
        $voids = self::getContainer()->get(TimeEntryVoidService::class);
        self::assertInstanceOf(TimeEntryVoidService::class, $voids);
        $voids->void($this->managedUser(), $this->bundleEntry($dropped->getId()), EntryChangeChannel::Web, 'mistake');
        $this->clearEntityManagers();

        // Reports page: both stay listed, with their badges and a history link.
        $this->client->loginUser($this->managedUser(), 'main');
        $page = $this->client->request('GET', '/tools/time-track/reports?from=' . $week->start . '&to=' . $week->end)->html();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('data-testid="time-track-entry-voided"', $page);
        self::assertStringContainsString('data-testid="time-track-entry-corrected"', $page);
        self::assertStringContainsString('/tools/time-track/entry-history?entry=' . $dropped->getId(), $page);

        // History page: the owner reads the timeline, a stranger gets 404.
        $history = $this->client->request('GET', '/tools/time-track/entry-history?entry=' . $fixed->getId())->html();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('data-testid="time-track-entry-history"', $history);
        self::assertStringContainsString('data-field="note"', $history);
        self::assertStringContainsString('Corrected note', $history);
        $this->client->request('GET', '/tools/time-track/entry-history?entry=' . $dropped->getId());
        self::assertStringContainsString('mistake', (string) $this->client->getResponse()->getContent());
        $untouched = $this->entry($monday->modify('+12 hours'), 600);
        $this->client->request('GET', '/tools/time-track/entry-history?entry=' . $untouched->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This entry was never changed.', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/tools/time-track/entry-history?entry=unknown');
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($this->createUser('stranger@example.com'), 'main');
        $this->client->request('GET', '/tools/time-track/entry-history?entry=' . $fixed->getId());
        self::assertResponseStatusCodeSame(404, 'no existence oracle');

        // The approver reads it through the timesheet access; without approver_sees_notes the texts are lengths only.
        $this->client->loginUser($this->approverUser(), 'main');
        $this->client->request('GET', '/tools/time-track/entry-history?entry=' . $fixed->getId());
        self::assertResponseIsSuccessful();
        $approverPage = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Corrected note', $approverPage);
        self::assertStringContainsString('(text of 14 characters)', $approverPage);
        self::assertStringContainsString('data-texts="0"', $approverPage);
        // Audit ZEL-TT-L1: a task the approver cannot track shows no title.
        $secret = $this->entry($monday->modify('+14 hours'), 600, 'task-secret', 'Secret project');
        $this->correct($secret, 'Secret note');
        $this->client->request('GET', '/tools/time-track/entry-history?entry=' . $secret->getId());
        self::assertResponseIsSuccessful();
        $masked = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Secret project', $masked);
        self::assertStringNotContainsString('Secret note', $masked);
        self::assertStringContainsString('Task not visible', $masked);
        // An entry without a task: its description is a text, so the header says "No task" to the approver.
        $free = $this->entry($monday->modify('+15 hours'), 600, null, '');
        $this->client->request('GET', '/tools/time-track/entry-history?entry=' . $free->getId());
        self::assertStringContainsString('No task', (string) $this->client->getResponse()->getContent());

        // Week grid: badges and the notice for the approver; voided time is in no total.
        $submitted = $sheets->submit($this->managedUser(), 'org-a', $week);
        $grid      = $this->render(['timesheet' => $submitted, 'viewer' => $this->approverUser(), 'options' => ['history_url' => '/history']]);
        self::assertStringContainsString('data-testid="time-track-week-changed"', $grid);
        self::assertStringContainsString('2 corrected and 1 voided entries', $grid);
        self::assertStringContainsString('href="/history?entry=' . $dropped->getId() . '"', $grid);
        self::assertStringContainsString('data-testid="time-track-entry-voided"', $grid);
        self::assertMatchesRegularExpression('/data-testid="time-track-week-total".*?1:30<\/td>\s*<\/tr>/s', $grid, 'the week total leaves the voided 20 minutes out (1 h + three entries of 10 min)');
        $plain = $this->render(['timesheet' => $submitted, 'viewer' => $this->approverUser()]);
        self::assertStringNotContainsString('time-track-entry-history-link', $plain, 'no link without history_url');
    }

    private function correct(TimeEntry $entry, string $note): void
    {
        $operations = self::getContainer()->get(TimeEntryOperationsInterface::class);
        self::assertInstanceOf(TimeEntryOperationsInterface::class, $operations);
        $query = self::getContainer()->get(TimeEntryQueryInterface::class);
        self::assertInstanceOf(TimeEntryQueryInterface::class, $query);
        $operations->correct((string) $this->user->getId(), $entry->getId(), ($query->find($entry->getId()) ?? self::fail())->version(), (new TimeEntryCorrection())->withNote($note)->by(EntryChangeChannel::Web));
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(array $props): string
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack = self::getContainer()->get('request_stack');
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push($request);
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return $twig->createTemplate('{{ nowo_time_track_component(name, props) }}')->render(['name' => 'TimesheetWeekGrid', 'props' => $props]);
    }

    private function entry(DateTimeImmutable $start, int $seconds, ?string $taskId = 'task-1', string $title = 'Task'): TimeEntry
    {
        $entry = (new TimeEntry($this->managedUser(), $taskId, $title, null, $start, $start->modify('+' . $seconds . ' seconds'), $seconds, TimeEntrySource::Web))->assignScopeKey('org-a');
        if ($taskId === null) {
            $entry->describe('Customer ACME');
        }
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();

        return $entry;
    }

    private function bundleEntry(string $id): TimeEntry
    {
        $entry = $this->bundleEntityManager()->find(TimeEntry::class, $id);
        self::assertInstanceOf(TimeEntry::class, $entry);

        return $entry;
    }

    private function managedUser(): AppUser
    {
        $user = $this->entityManager()->find(AppUser::class, $this->user->getId());
        self::assertInstanceOf(AppUser::class, $user);

        return $user;
    }

    private function approverUser(): AppUser
    {
        $user = $this->entityManager()->find(AppUser::class, $this->approver->getId());
        self::assertInstanceOf(AppUser::class, $user);

        return $user;
    }
}
