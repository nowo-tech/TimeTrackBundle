<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Ui;

use DateTimeImmutable;
use LogicException;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamily;
use Nowo\TimeTrackBundle\Client\DeviceScopeFamilyRegistry;
use Nowo\TimeTrackBundle\Client\DeviceScopeRequest;
use Nowo\TimeTrackBundle\Dto\TaskReference;
use Nowo\TimeTrackBundle\Dto\TimeEntryPage;
use Nowo\TimeTrackBundle\Entity\ActiveTimer;
use Nowo\TimeTrackBundle\Entity\DeviceAuthorization;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Support\ClientName;
use Nowo\TimeTrackBundle\TimeTrackBundle;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\DetailSection;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\Label;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\PageStatus;
use Nowo\UiKitBundle\View\Pagination;
use Nowo\UiKitBundle\View\ShowPage;
use Symfony\Component\Form\FormView;
use Twig\Environment;
use Twig\Error\Error as TwigError;

use function array_filter;
use function array_values;
use function implode;
use function in_array;
use function round;
use function sprintf;

/**
 * View models of the manage UI pages (REQ-UI-003) and their layout.
 *
 * Both pages extend the UiKit list scaffold (`@NowoUiKit/page/list.html.twig`): the timer page lists the trackable
 * tasks (row action Start, header action Stop and a "Running" status while a timer runs), the reports page lists the
 * time entries of the period with the UiKit pagination. Labels are `NowoTimeTrackBundle` translation keys.
 *
 * Layout: `web_ui.layout_template` (null = `nowo_ui_kit.layouts.admin`). Since 2.0 a layout that does not render the
 * UiKit canonical blocks (no `nowo_ui_page_header`) fails the page with a `LogicException` (the 1.x bridge
 * `_legacy_layout.html.twig`, deprecated since 1.8, is removed), and so does the removed 1.x default
 * `@NowoTimeTrackBundle/layout.html.twig`.
 */
final readonly class TimeTrackPages
{
    /** Bundle name of the theme exceptions (`nowo_ui_kit.theme.bundles.NowoTimeTrackBundle`). */
    public const BUNDLE = 'NowoTimeTrackBundle';

    /** Since 2.18.0 (audit ZWB-5): English label of an identity-only time choice without a translator (`device.scope_identity_read`; since 2.19.0, audit ZWJ-1, it names the organisations too). */
    public const IDENTITY_LABEL = 'Know who you are (name, e-mail, language, organisations)';

    /** The 1.x default layout `templates.layout` (removed in 2.0, with the key). */
    public const LEGACY_DEFAULT_LAYOUT = '@NowoTimeTrackBundle/layout.html.twig';

    /** UiKit canonical blocks a host layout may render itself. */
    public const CANONICAL_BLOCKS = ['nowo_ui_document_title', 'nowo_ui_head', 'nowo_ui_styles', 'nowo_ui_page_header', 'nowo_ui_flashes', 'nowo_ui_content', 'nowo_ui_modals', 'nowo_ui_scripts'];

    /**
     * @param string|null $layoutTemplate `web_ui.layout_template` (null = UiKit admin layout)
     * @param Environment|null $twig Inspects a configured layout for the canonical blocks
     */
    public function __construct(
        private ?string $layoutTemplate = null,
        private ?Environment $twig = null,
        private ?DeviceScopeFamilyRegistry $families = null,
    ) {
    }

    /**
     * Timer page: trackable tasks with a Start action each (none while a timer runs), Stop in the header.
     *
     * @param list<TaskReference> $tasks Trackable tasks
     * @param ActiveTimer|null $active Running timer of the user
     * @param FormView $stopForm CSRF form of the Stop action
     * @param array<string, FormView> $startForms CSRF form of the Start action per task id
     *
     * @return ListPage The page view model
     */
    public function timerPage(array $tasks, ?ActiveTimer $active, FormView $stopForm, array $startForms): ListPage
    {
        $header = $active instanceof ActiveTimer
            ? new PageHeader(
                self::label('page.timer'),
                // Since 1.36.0: a timer without a task shows its free text, or "without a task".
                $active->hasTask() || ($active->getDescription() ?? '') !== '' ? self::label('timer.running_intro', [
                    '%task%'    => $active->hasTask() ? $active->getTaskTitleSnapshot() : (string) $active->getDescription(),
                    '%started%' => $active->getStartedAt()->format('Y-m-d H:i'),
                ]) : self::label('timer.running_intro_without_task', ['%started%' => $active->getStartedAt()->format('Y-m-d H:i')]),
                [new Action(kind: 'custom', label: self::label('action.stop'), method: 'POST', variant: 'danger', attributes: ['data-testid' => 'time-track-stop'], form: $stopForm)],
                status: new PageStatus(self::label('timer.status_running'), 'success'),
            )
            : new PageHeader(self::label('page.timer'), self::label('timer.none'));

        return new ListPage(
            $header,
            [new Column('title', self::label('tasks.task'), required: true), new Column('boardTitle', self::label('tasks.board'), priority: 2)],
            $tasks,
            rowActions: static fn (TaskReference $task): array => $active instanceof ActiveTimer || !isset($startForms[$task->id]) ? [] : [
                new Action(kind: 'custom', label: self::label('action.start'), method: 'POST', variant: 'primary', attributes: ['data-testid' => 'time-track-start-' . $task->id], form: $startForms[$task->id], display: 'text'),
            ],
            empty: new EmptyState(self::label('tasks.empty')),
            caption: self::label('tasks.title'),
            bundle: self::BUNDLE,
            layout: $this->layout(),
            attributes: ['data-testid' => 'time-track-timer'],
            actionsLabel: self::label('tasks.actions'),
        );
    }

    /**
     * Reports page: the entries of the period, newest first, with the UiKit pagination.
     *
     * @param TimeEntryPage $entries Entries of the current page and totals
     * @param DateTimeImmutable $from Period start
     * @param DateTimeImmutable $to Period end
     * @param string|null $route Route of the pagination links (the current route)
     * @param array<string, mixed> $query Query kept across pages (`from`, `to`)
     * @param bool $allocationColumn Since 2.1.0: the subject / activity type column (a provider is configured)
     *
     * @return ListPage The page view model
     */
    public function reportsPage(TimeEntryPage $entries, DateTimeImmutable $from, DateTimeImmutable $to, ?string $route, array $query = [], bool $allocationColumn = false): ListPage
    {
        return new ListPage(
            new PageHeader(self::label('page.reports'), self::label('reports.period', ['%from%' => $from->format('Y-m-d'), '%to%' => $to->format('Y-m-d')])),
            [
                new Column('taskTitleSnapshot', self::label('reports.task'), required: true),
                // Since 2.1.0 (Beacon spec 256): subject and activity type, only while a provider is configured.
                ...($allocationColumn ? [new Column('subject', self::label('reports.subject'), priority: 2)] : []),
                new Column('startedAt', self::label('reports.started')),
                new Column('durationSeconds', self::label('reports.duration'), align: 'end'),
                new Column('source', self::label('reports.source'), priority: 2),
            ],
            $entries->entries,
            pagination: new Pagination($entries->page, $entries->perPage, $entries->total, $entries->totalPages(), $route, $query),
            empty: new EmptyState(self::label('reports.empty')),
            caption: self::label('page.reports'),
            bundle: self::BUNDLE,
            layout: $this->layout(),
            attributes: ['data-testid' => 'time-track-reports'],
        );
    }

    /**
     * Since 2.5.0: the history of one entry — its corrections, voids and unvoids in timeline order. The header names the
     * entry (task or description, start, duration) and its marks; each row is one revision (`TimeEntryRevision`).
     *
     * @param list<TimeEntryRevision> $revisions
     * @param bool $masked Since audit ZEL-TT-L1: the viewer may not see the task (no title, no description)
     * @param bool $texts Since audit ZEL-TT-L1: the viewer may read the note / description values of the revisions (else lengths)
     */
    public function historyPage(TimeEntry $entry, array $revisions, bool $masked = false, bool $texts = true): ListPage
    {
        $params = ['%started%' => $entry->getStartedAt()->format('Y-m-d H:i'), '%minutes%' => (string) round($entry->getDurationSeconds() / 60, 1)];
        $intro  = match (true) {
            $masked           => self::label('history.intro_masked', $params),
            $entry->hasTask() => self::label('history.intro', ['%task%' => $entry->getTaskTitleSnapshot()] + $params),
            $texts            => self::label('history.intro', ['%task%' => $entry->getDescription() ?? ''] + $params),
            default           => self::label('history.intro_no_task', $params),
        };
        $status = match (true) {
            $entry->isVoided()    => new PageStatus(self::label('entry.voided'), 'warning'),
            $entry->isCorrected() => new PageStatus(self::label('entry.corrected'), 'info'),
            default               => null,
        };

        return new ListPage(
            new PageHeader(self::label('page.history'), $intro, status: $status),
            [
                new Column('seq', self::label('history.seq'), required: true),
                new Column('kind', self::label('history.kind'), required: true),
                new Column('changes', self::label('history.changes')),
                new Column('occurredAt', self::label('history.when')),
                new Column('channel', self::label('history.channel'), priority: 2),
                new Column('actorRef', self::label('history.who'), priority: 2),
                new Column('reason', self::label('history.reason'), priority: 2),
            ],
            $revisions,
            empty: new EmptyState(self::label('history.empty')),
            caption: self::label('page.history'),
            bundle: self::BUNDLE,
            layout: $this->layout(),
            attributes: ['data-testid' => 'time-track-entry-history', 'data-texts' => $texts ? '1' : '0'],
        );
    }

    /**
     * Device verification, step 1: the user code form (FormKit `DeviceUserCodeType`).
     *
     * @param FormView $form Code form view
     */
    public function deviceCodePage(FormView $form): FormPage
    {
        return new FormPage(
            new PageHeader(self::label('page.device'), self::label('device.intro')),
            $form,
            self::label('device.continue'),
            bundle: self::BUNDLE,
            layout: $this->layout(),
            attributes: ['data-testid' => 'time-track-device'],
        );
    }

    /**
     * Device verification, step 2: client name, type and requested scopes with Approve / Deny (CSRF forms).
     *
     * @param DeviceAuthorization $authorization Pending request
     * @param FormView $approveForm CSRF form of Approve
     * @param FormView $denyForm CSRF form of Deny
     * @param list<string>|null $visibleScopes Since 2.16.0: the scopes the person may hold (`DeviceAuthorizationService::approvableFamilies()`; null = every requested scope)
     */
    public function deviceConfirmPage(DeviceAuthorization $authorization, FormView $approveForm, FormView $denyForm, ?array $visibleScopes = null): ShowPage
    {
        $scopes = $visibleScopes === null ? $authorization->getScopeValues() : array_values(array_filter($authorization->getScopeValues(), static fn (string $scope): bool => in_array($scope, $visibleScopes, true)));
        // Since 2.18.0 (Beacon #797): a desktop that may only learn who the person is gets `identity:read` in place of
        // the time scopes it asked for (DeviceAuthorizationService::visibleScopesOf()).
        if ($visibleScopes === [ClientScope::IdentityRead->value]) {
            $scopes = $visibleScopes;
        }

        return new ShowPage(
            new PageHeader(
                self::label('page.device'),
                // Since 2.2.0 (Beacon Desktop BD-2): one family per approval, named in the intro.
                $authorization->getScopeFamily() === DeviceScopeFamily::TIME
                    ? self::label('device.confirm_intro', ['%client%' => $this->claimedName($authorization)])
                    : self::label('device.confirm_intro_family', ['%client%' => $this->claimedName($authorization), '%family%' => $this->families?->labelOf($authorization->getScopeFamily()) ?? $authorization->getScopeFamily()]),
                [
                    new Action(kind: 'custom', label: self::label('device.approve'), method: 'POST', variant: 'primary', attributes: ['data-testid' => 'time-track-device-approve'], form: $approveForm),
                    new Action(kind: 'custom', label: self::label('device.deny'), method: 'POST', variant: 'secondary', attributes: ['data-testid' => 'time-track-device-deny'], form: $denyForm),
                ],
            ),
            [new DetailSection(self::label('device.request'), [
                new DetailItem(self::label('device.client_name'), '"' . $this->claimedName($authorization) . '"'),
                new DetailItem(self::label('device.client_type'), self::label('reports.source_' . $authorization->getClientType()->value)),
                // Audit ZWB-5: a time request cut down to `identity:read` is named by what it grants.
                new DetailItem(self::label('device.family'), $authorization->getScopeFamily() === DeviceScopeFamily::TIME && $scopes === [ClientScope::IdentityRead->value] ? self::label('device.scope_identity_read') : $this->familyLabel($authorization->getScopeFamily())),
                new DetailItem(self::label('device.scopes'), implode(', ', $this->scopeLabels($authorization, $scopes))),
                // Since 1.26 (audit PM-L9): the most sensitive scope is spelled out (since 2.16.0 only when visible).
                ...($authorization->getScopeFamily() === DeviceScopeFamily::TIME && in_array(ClientScope::MonitoringWrite->value, $scopes, true) ? [new DetailItem(self::label('device.scope_monitoring_write'), self::label('device.scope_monitoring_write_help'))] : []),
                // Since 2.18.0 (Beacon #797): the identity scope in plain words.
                ...($authorization->getScopeFamily() === DeviceScopeFamily::TIME && in_array(ClientScope::IdentityRead->value, $scopes, true) ? [new DetailItem(self::label('device.scope_identity_read'), self::label('device.scope_identity_read_help'))] : []),
                new DetailItem(self::label('device.requested_at'), $authorization->getCreatedAt()->format('Y-m-d H:i')),
                new DetailItem(self::label('device.requested_from'), $authorization->getIpPrefix() ?? '—'),
                new DetailItem(self::label('device.expires'), $authorization->getExpiresAt()->format('Y-m-d H:i')),
            ])],
            bundle: self::BUNDLE,
            layout: $this->layout(),
            attributes: ['data-testid' => 'time-track-device-confirm'],
        );
    }

    /**
     * Since 2.7.0 (Q-BD-6 option B): device verification step 2 of a request offering several families: one checkbox per
     * family the user may approve inside the Approve form (all ticked, since 2.13.0 but those whose device token exchange
     * is denied; primary action first), Deny in the header (POST,
     * CSRF bound to action and request id, like {@see self::deviceConfirmPage()}).
     *
     * Since 2.13.0 (audit ZOD-M1) also for a request for one family whose exchange is denied: its own intro names the
     * family, the kind of client and the time of the request.
     *
     * @param FormView $approveForm CSRF form of Approve with the `families` checkboxes
     * @param FormView $denyForm CSRF form of Deny
     * @param string|null $clientType Since 2.13.0: translated kind of client, for the intro of a single family (null = the intro of several)
     */
    public function deviceFamiliesPage(DeviceAuthorization $authorization, FormView $approveForm, FormView $denyForm, ?string $clientType = null): FormPage
    {
        $params = [
            '%client%'  => $this->claimedName($authorization),
            '%network%' => $authorization->getIpPrefix() ?? '—',
            '%expires%' => $authorization->getExpiresAt()->format('Y-m-d H:i'),
        ];
        $single = $clientType !== null && !$authorization->isMultiFamily();
        if ($single) {
            $params += [
                '%type%'      => $clientType,
                '%requested%' => $authorization->getCreatedAt()->format('Y-m-d H:i'),
                '%family%'    => $this->families?->labelOf($authorization->getScopeFamily()) ?? $authorization->getScopeFamily(),
            ];
        }

        return new FormPage(
            new PageHeader(self::label('page.device'), self::label($single ? 'device.confirm_intro_tick' : 'device.confirm_intro_families', $params)),
            $approveForm,
            self::label('device.approve'),
            secondaryActions: [new Action(kind: 'custom', label: self::label('device.deny'), method: 'POST', variant: 'secondary', attributes: ['data-testid' => 'time-track-device-deny'], form: $denyForm)],
            bundle: self::BUNDLE,
            layout: $this->layout(),
            attributes: ['data-testid' => 'time-track-device-families'],
        );
    }

    /**
     * Since 2.13.0 (audit ZOD-L3): the name the app gave itself, safe between the quotation marks the texts put around it.
     */
    private function claimedName(DeviceAuthorization $authorization): string
    {
        return ClientName::quotable($authorization->getClientName(), $authorization->getClientType());
    }

    /**
     * Since 2.7.0: the checkbox labels of the families (label => family key): the family's label and its scopes.
     *
     * @param list<DeviceScopeRequest> $families
     * @param string|null $timeLabel Label of the bundle's own family (null = {@see DeviceScopeFamilyRegistry::TIME_LABEL})
     * @param string|null $identityLabel Since 2.18.0 (audit ZWB-5): label of a time choice whose scopes are `["identity:read"]` alone (null = {@see self::IDENTITY_LABEL})
     *
     * @return array<string, string>
     */
    public function familyChoices(array $families, ?string $timeLabel = null, ?string $identityLabel = null): array
    {
        $choices = [];
        foreach ($families as $request) {
            if ($request->family === DeviceScopeFamily::TIME && $request->scopes === [ClientScope::IdentityRead->value]) {
                $choices[$identityLabel ?? self::IDENTITY_LABEL] = $request->family;

                continue;
            }
            $family = $request->family === DeviceScopeFamily::TIME ? null : $this->families?->get($request->family);
            $labels = [];
            foreach ($request->scopes as $scope) {
                $labels[] = $family instanceof DeviceScopeFamily ? $family->labelOf($scope) : $scope;
            }
            $name                                                 = $request->family === DeviceScopeFamily::TIME ? ($timeLabel ?? DeviceScopeFamilyRegistry::TIME_LABEL) : ($family->label ?? $request->family);
            $choices[$name . ' (' . implode(', ', $labels) . ')'] = $request->family;
        }

        return $choices;
    }

    /**
     * Since 2.2.0: label of a scope family (the bundle's own family translated; another family's registered label, or
     * its key when no registry is given).
     */
    private function familyLabel(string $family): Label|string
    {
        if ($family === DeviceScopeFamily::TIME) {
            return self::label('device.family_time');
        }

        return $this->families instanceof DeviceScopeFamilyRegistry ? $this->families->labelOf($family) : $family;
    }

    /**
     * Since 2.2.0: the requested scopes as shown (time scopes by value, a host family's scopes by their label).
     *
     * @param list<string> $scopes Since 2.16.0: the scopes to show (the visible ones)
     *
     * @return list<string>
     */
    private function scopeLabels(DeviceAuthorization $authorization, array $scopes): array
    {
        $family = $authorization->getScopeFamily() === DeviceScopeFamily::TIME ? null : $this->families?->get($authorization->getScopeFamily());
        $labels = [];
        foreach ($scopes as $scope) {
            $labels[] = $family instanceof DeviceScopeFamily ? $family->labelOf($scope) : $scope;
        }

        return $labels;
    }

    /**
     * Device verification, step 3: outcome (approved, denied or expired).
     *
     * @param string $messageKey Translation key of the outcome
     * @param string $tone UiKit status tone
     */
    public function deviceResultPage(string $messageKey, string $tone): ShowPage
    {
        return new ShowPage(
            new PageHeader(self::label('page.device'), self::label($messageKey), status: new PageStatus(self::label($messageKey . '_status'), $tone)),
            bundle: self::BUNDLE,
            layout: $this->layout(),
            attributes: ['data-testid' => 'time-track-device-result'],
        );
    }

    /**
     * Layout of the pages: null (UiKit admin layout) or the configured layout. Not memoized (no state in the service,
     * worker safe); Twig caches the compiled layout.
     *
     * @throws LogicException when the configured layout is the removed 1.x default or renders no UiKit page header
     */
    public function layout(): ?string
    {
        $layout = $this->layoutTemplate;
        if ($layout === null || $layout === '') {
            return null;
        }
        if ($layout === self::LEGACY_DEFAULT_LAYOUT) {
            throw new LogicException(sprintf('nowo_time_track.web_ui.layout_template is "%s", the 1.x layout that 2.0 removed: unset it (the pages use nowo_ui_kit.layouts.admin) or point it at your layout; see UPGRADING "To 2.0.0".', $layout));
        }

        $blocks = $this->renderedCanonicalBlocks($layout);
        if ($blocks === null || in_array('nowo_ui_page_header', $blocks, true)) {
            return $layout;
        }

        throw new LogicException(sprintf('The TimeTrack layout "%s" does not render the UiKit canonical blocks (nowo_ui_page_header, nowo_ui_content, ...). 2.0 removed the 1.x bridge that wrapped such layouts: render the canonical blocks, or unset nowo_time_track.web_ui.layout_template and set nowo_ui_kit.layouts.admin instead; see UPGRADING "To 2.0.0".', $layout));
    }

    /**
     * Since 2.0 always empty (the 1.x layout bridge is removed).
     *
     * @deprecated since 2.0, always empty; removed in 3.0
     *
     * @return array<string, mixed>
     */
    public function layoutContext(): array
    {
        return [];
    }

    /**
     * Canonical blocks the layout defines (null when it cannot be inspected: no Twig, or a template error).
     *
     * @return list<string>|null
     */
    private function renderedCanonicalBlocks(string $layout): ?array
    {
        if (!$this->twig instanceof Environment) {
            return null;
        }

        try {
            $template = $this->twig->load($layout);
        } catch (TwigError) {
            return null;
        }

        $blocks = [];
        foreach (self::CANONICAL_BLOCKS as $block) {
            if ($template->hasBlock($block)) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /**
     * @param array<string, float|int|string|null> $params
     */
    private static function label(string $key, array $params = []): Label
    {
        return new Label($key, TimeTrackBundle::TRANSLATION_DOMAIN, $params);
    }
}
