<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Controller;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\DependencyInjection\Configuration;
use Nowo\TimeTrackBundle\Dto\TaskListQuery;
use Nowo\TimeTrackBundle\Entity\ActiveTimer;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Exception\ActiveTimerConflictException;
use Nowo\TimeTrackBundle\Exception\TimeAllocationException;
use Nowo\TimeTrackBundle\Exception\TimeAllocationRequiredException;
use Nowo\TimeTrackBundle\Form\TimerActionType;
use Nowo\TimeTrackBundle\Port\Internal\TaskAccessCheckerInterface;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Security\TimeTrackAccessCheckerInterface;
use Nowo\TimeTrackBundle\Service\TimeEntryHistory;
use Nowo\TimeTrackBundle\Service\TimerService;
use Nowo\TimeTrackBundle\Subject\AllocationLabeler;
use Nowo\TimeTrackBundle\Subject\TimeAllocationPatch;
use Nowo\TimeTrackBundle\Support\QueryPeriodResolver;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\Ui\TimeTrackPages;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_map;
use function is_string;

/**
 * Manage UI: timer page (start / stop, CSRF-protected forms), the reports list and (since 2.5.0) the history of an entry.
 */
final class TimeTrackManageController extends AbstractController
{
    /** Default page size of the reports list (`nowo_time_track.reports.page_size`, REQ-PERF-001). */
    public const DEFAULT_REPORTS_PAGE_SIZE = 50;

    /**
     * @param TimerService $timerService Timer use cases
     * @param TimeTrackAccessCheckerInterface $accessChecker Access contract of the manage UI (REQ-UI-002)
     * @param array<string, string> $templates Page templates (`web_ui.templates.index`, `web_ui.templates.reports`)
     * @param bool $allowUnauthenticated Demo-only bypass of the access checker
     * @param TranslatorInterface|null $translator Translates the flash messages
     * @param int $reportsPageSize Entries per reports page
     * @param ClockInterface|null $clock Reference time of the default report period
     * @param TimeTrackPages|null $pages View models of the pages (REQ-UI-003)
     * @param AllocationLabeler|null $allocations Since 2.1.0: subject and activity type labels of the reports (null = no column)
     * @param TimeEntryHistory|null $history Since 2.5.0: the history page of an entry (null = the page answers 404)
     * @param string|null $historyRoute Since 2.5.0: the route name of that page (the reports link to it; null = no link)
     */
    public function __construct(
        private readonly TimerService $timerService,
        private readonly TimeTrackAccessCheckerInterface $accessChecker,
        private readonly array $templates,
        private readonly bool $allowUnauthenticated = false,
        private readonly ?TranslatorInterface $translator = null,
        private readonly int $reportsPageSize = self::DEFAULT_REPORTS_PAGE_SIZE,
        private readonly ?ClockInterface $clock = null,
        private readonly ?TimeTrackPages $pages = null,
        private readonly ?AllocationLabeler $allocations = null,
        private readonly ?TimeEntryHistory $history = null,
        private readonly ?string $historyRoute = null,
        // Since 2.5.0 (audit ZEL-TT-L1): the masks of the history page, as in the week grid.
        private readonly ?TaskAccessCheckerInterface $taskAccess = null,
        private readonly bool $approverSeesNotes = false,
    ) {
    }

    /**
     * Timer page: active timer, trackable tasks and the start / stop forms; POST runs the action and redirects.
     */
    #[Route('/tools/time-track', name: 'nowo_time_track_index', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $this->denyUnlessGrantedAccess();

        $user   = $this->getUser();
        $active = $user instanceof UserInterface ? $this->timerService->getActive($user) : null;
        $tasks  = $user instanceof UserInterface ? $this->timerService->listTasks($user, new TaskListQuery(limit: 20)) : [];

        // Since 2.1.0 (audit ZBQ-L4): with an effective entries.require_activity_type the Stop form asks for the type.
        $activityTypes = $user instanceof UserInterface && $active instanceof ActiveTimer ? $this->stopActivityTypes($user, $active) : [];

        if ($request->isMethod('POST') && $user instanceof UserInterface) {
            if ($activityTypes === []) {
                // A Stop form loaded while the timer had no activity type may post one after the timer stopped or got
                // a type (no choice now): ignored, as a stale 2.0 Stop form was (the CSRF token is still checked).
                $request->request->remove('activity_type');
            }
            $form = $this->createTimerActionForm([], '', $activityTypes);
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                // Audit ZBQ-L4: a valid token with a key the Stop form does not offer (retired since the page loaded) is
                // a refused activity type, not a forged form (only the token is a form-level error).
                if ($form->isSubmitted() && $form->getErrors()->count() === 0) {
                    $this->addFlash('danger', $this->trans('flash.activity_type_refused'));

                    return $this->redirectToRoute('nowo_time_track_index');
                }

                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            /** @var array{action?: string|null, task_id?: string|null, activity_type?: string|null} $data */
            $data   = $form->getData();
            $action = (string) ($data['action'] ?? '');
            $taskId = (string) ($data['task_id'] ?? '');

            if ($action === 'start' && $taskId !== '') {
                try {
                    $this->timerService->start($user, $taskId, ClientType::Web);
                    $this->addFlash('success', $this->trans('flash.timer_started'));
                } catch (ActiveTimerConflictException) {
                    $this->addFlash('warning', $this->trans('flash.timer_already_active'));
                } catch (InvalidArgumentException $e) {
                    $this->addFlash('danger', $e->getMessage());
                }
            }

            if ($action === 'stop') {
                try {
                    // Since 2.1.0: an interactive stop (refused under entries.require_allocation when the time has
                    // neither task nor subject: the timer keeps running).
                    $activity = $data['activity_type'] ?? null;
                    $patch    = is_string($activity) && $activity !== '' ? TimeAllocationPatch::keep()->withActivityType($activity) : null;
                    if ($this->timerService->stop($user, allocation: $patch, interactive: true) instanceof TimeEntry) {
                        $this->addFlash('success', $this->trans('flash.timer_stopped'));
                    } else {
                        $this->addFlash('warning', $this->trans('flash.no_active_timer'));
                    }
                } catch (TimeAllocationRequiredException $e) {
                    $this->addFlash('warning', $this->trans('flash.' . $e->errorCode));
                } catch (TimeAllocationException) {
                    $this->addFlash('danger', $this->trans('flash.activity_type_refused'));
                }
            }

            return $this->redirectToRoute('nowo_time_track_index');
        }

        /** @var array<string, FormView> $startForms */
        $startForms = [];
        foreach ($tasks as $task) {
            $startForms[$task->id] = $this->createTimerActionForm(['action' => 'start', 'task_id' => $task->id], 'start_' . $task->id)->createView();
        }

        $stopForm = $this->createTimerActionForm(['action' => 'stop'], 'stop', $activityTypes)->createView();
        $pages    = $this->pages ?? new TimeTrackPages();

        return $this->render($this->templates['index'], [
            'page'         => $pages->timerPage($tasks, $active, $stopForm, $startForms),
            'active_timer' => $active,
            'tasks'        => $tasks,
            'stop_form'    => $stopForm,
            'start_forms'  => $startForms,
        ]);
    }

    /**
     * Reports page: one page of the time entries of the period (`from`, `to`, `page`).
     */
    #[Route('/tools/time-track/reports', name: 'nowo_time_track_reports', methods: ['GET'])]
    public function reports(Request $request): Response
    {
        $this->denyUnlessGrantedAccess();

        $user = $this->getUser();
        if (!$user instanceof UserInterface) {
            return $this->redirectToRoute('nowo_time_track_index');
        }

        $period = QueryPeriodResolver::resolve($request->query->getString('from'), $request->query->getString('to'), $this->clock?->now());
        $from   = $period['from'];
        $to     = $period['to'];

        $entryPage = $this->timerService->listEntriesPage($user, $from, $to, (int) $request->query->getString('page', '1'), $this->reportsPageSize);

        $pages = $this->pages ?? new TimeTrackPages();
        $query = array_filter(['from' => $request->query->getString('from'), 'to' => $request->query->getString('to')], static fn (string $v): bool => $v !== '');
        // Since 2.1.0 (Beacon spec 256): subjects and activity types, labelled once per page with the viewer as actor; a
        // subject the viewer may not read shows as hidden. The column only appears while a provider is configured.
        $allocationColumn = $this->allocations instanceof AllocationLabeler && $this->allocations->isEnabled();
        $labels           = $allocationColumn ? $this->allocations->label(TimeTrackUserRefs::fromUser($user), array_map(static fn (TimeEntry $entry): array => [$entry->getScopeKey(), $entry->subject(), $entry->getActivityTypeKey()], $entryPage->entries), $request->getLocale()) : null;

        return $this->render($this->templates['reports'], [
            'page'              => $pages->reportsPage($entryPage, $from, $to, $request->attributes->getString('_route') ?: null, $query, $allocationColumn),
            'allocation_labels' => $labels,
            'entries'           => $entryPage->entries,
            'entry_page'        => $entryPage,
            // Since 1.11: imported entries whose task the owner cannot see (entry id => true); the template masks them.
            // Since 1.15 an ownerless entry is judged by what the viewer may track.
            'hidden_task_entry_ids' => $this->timerService->hiddenTaskEntryIds($entryPage->entries, $user),
            'from'                  => $from,
            'to'                    => $to,
            // Since 2.5.0: corrected / voided entries link to their history page.
            'history_route' => $this->history instanceof TimeEntryHistory ? $this->historyRoute : null,
        ]);
    }

    /**
     * Since 2.5.0: the history of one entry (`?entry=<id>`) — its corrections, voids and unvoids in order, for whoever
     * may see the entry or its timesheet ({@see TimeEntryHistory}); 404 otherwise (no existence oracle).
     */
    #[Route('/tools/time-track/entry-history', name: 'nowo_time_track_entry_history', methods: ['GET'])]
    public function history(Request $request): Response
    {
        $this->denyUnlessGrantedAccess();

        $user    = $this->getUser();
        $history = $user instanceof UserInterface ? $this->history?->forViewer($user, $request->query->getString('entry')) : null;
        if ($history === null) {
            throw $this->createNotFoundException('No such entry.');
        }
        $pages = $this->pages ?? new TimeTrackPages();
        $entry = $history['entry'];
        // Audit ZEL-TT-L1: the masks of the week grid and the reports page. An imported or ownerless entry the viewer may
        // not see the task of, or (for anyone but the owner) a task the viewer cannot track, shows no title; texts are
        // shown to the owner, and to others only with timesheets.approver_sees_notes and an unmasked task.
        $owner  = $entry->getUserId() === UserIdResolver::getId($user);
        $masked = isset($this->timerService->hiddenTaskEntryIds([$entry], $user)[$entry->getId()]) || (!$owner && $entry->hasTask() && $this->taskAccess?->canTrack($user, $entry->getTaskId()) === false);
        $texts  = !$masked && ($owner || $this->approverSeesNotes);

        return $this->render($this->templates['entry_history'] ?? Configuration::DEFAULT_ENTRY_HISTORY_TEMPLATE, [
            'page'  => $pages->historyPage($entry, $history['revisions'], $masked, $texts),
            'entry' => $entry,
            'texts' => $texts,
        ]);
    }

    /**
     * Flat-named form (`_token`, `action`, `task_id`) so the posted contract is unchanged (REQ-TWIG-005).
     *
     * @param array{action?: string, task_id?: string} $data
     * @param array<string, string> $activityTypes Since 2.1.0: label => key of the Stop form's activity type choice
     *
     * @return FormInterface<mixed>
     */
    private function createTimerActionForm(array $data, string $idSuffix = '', array $activityTypes = []): FormInterface
    {
        /** @var FormFactoryInterface $factory */
        $factory = $this->container->get('form.factory');

        return $factory->createNamed('', TimerActionType::class, $data, ['id_suffix' => $idSuffix, 'activity_types' => $activityTypes]);
    }

    /**
     * Since 2.1.0 (audit ZBQ-L4): the active activity types (label => key) the Stop form offers, only while an effective
     * `entries.require_activity_type` would otherwise refuse the stop (the running timer has none).
     *
     * @return array<string, string>
     */
    private function stopActivityTypes(UserInterface $user, ActiveTimer $timer): array
    {
        $guard = $this->timerService->allocationGuard();
        if (!$guard->requiresActivityType() || $timer->getActivityTypeKey() !== null) {
            return [];
        }
        $choices = [];
        foreach ($guard->activityTypes()->listForPerson($user, $this->timerService->scopeKeyOfTimer($user, $timer))->active() as $type) {
            $choices[$type->label . ' (' . $type->key . ')'] = $type->key;
        }

        return $choices;
    }

    private function trans(string $key): string
    {
        return $this->translator instanceof TranslatorInterface ? $this->translator->trans($key, [], 'NowoTimeTrackBundle') : $key;
    }

    private function denyUnlessGrantedAccess(): void
    {
        if ($this->allowUnauthenticated) {
            return;
        }

        if (!$this->accessChecker->canAccess($this->getUser())) {
            throw new AccessDeniedException('Access to TimeTrack manage UI is denied.');
        }
    }
}
