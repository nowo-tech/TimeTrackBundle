<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\TimeTrackBundle\Controller\TimeTrackClientApiController;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\Timesheet;
use Nowo\TimeTrackBundle\Exception\TimesheetException;
use Nowo\TimeTrackBundle\Port\Internal\ClientUserLocaleProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\ClientUserProfileProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\TimesheetScopeProviderInterface;
use Nowo\TimeTrackBundle\Port\Internal\WorkdayProviderInterface;
use Nowo\TimeTrackBundle\Port\Ports;
use Nowo\TimeTrackBundle\Port\TimeTrackUserRefs;
use Nowo\TimeTrackBundle\Service\TimerService;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\Timesheet\PeriodLockGuard;
use Nowo\TimeTrackBundle\Timesheet\TimesheetAccessGuard;
use Nowo\TimeTrackBundle\Timesheet\TimesheetContextScopeInterface;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScope;
use Nowo\TimeTrackBundle\Timesheet\TimesheetService;
use Nowo\TimeTrackBundle\Workday\WorkdayState;
use Nowo\TimeTrackBundle\WorkingTime\WorkingTimeBalanceService;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use function date_default_timezone_get;
use function in_array;
use function is_string;
use function method_exists;
use function preg_match;
use function preg_replace;
use function str_starts_with;
use function strtolower;

/**
 * Since 1.13: what the client API knows about a user's working time: the `GET me` feature flags (`workday`,
 * `timesheets`, `balance`) and `timesheet` summary, the user's tenant scope for a request (only one of their own
 * scopes; the first is the current one), and the entries no bundle path may change. Since 1.22 (Beacon spec 204
 * FR-029) also the user's current leave (`GET workday.leave`, `GET me` `features.leave` / `links.leave`) from the
 * optional {@see ClientUserLeaveProviderInterface}. Stateless between calls (worker mode, kernel reset false).
 *
 * Since 2.8.0: with a client API context policy and a scope policy implementing {@see TimesheetContextScopeInterface}
 * (TT-3), the timesheet routes use the scope of the request's context ({@see self::requestScope()}); with a host
 * balance source (`client_api.balance_provider`, TT-4) the balance is the host's ({@see self::balanceSource()}).
 */
final readonly class ClientWorkingTimeContext
{
    /** Since 1.22: the *Absent* leave type without a translator or a translation. */
    public const ABSENT = 'Absent';

    /**
     * Receives the working-time services.
     */
    public function __construct(
        private TimesheetService $timesheets,
        private WorkingTimeBalanceService $balance,
        private TimesheetAccessGuard $accessGuard,
        private PeriodLockGuard $lockGuard,
        private ?WorkdayProviderInterface $workdayProvider = null,
        private ?TimerService $timerService = null,
        private ?TranslatorInterface $translator = null,
        private ?ClientUserProfileProviderInterface $profileProvider = null,
        private ?UrlGeneratorInterface $urlGenerator = null,
        private ?string $workingTimeRoute = null,
        private ?ClientUserLeaveProviderInterface $leaveProvider = null,
        private ?string $leaveRoute = null,
        private ?LoggerInterface $logger = null,
        // Since 2.8.0 (TT-3): the context check of the API guard (null = off) and the scope policy (its context map).
        private ?ClientContextResolver $contexts = null,
        private ?TimesheetScopeProviderInterface $scopeProvider = null,
        // Since 2.8.0 (TT-4): `client_api.balance_provider` (null = the bundle's balance service).
        private ?ClientBalanceSourceInterface $balanceSource = null,
    ) {
    }

    /**
     * Since 2.8.0 (TT-4): the host balance source, or null (the bundle's {@see WorkingTimeBalanceService} answers).
     */
    public function balanceSource(): ?ClientBalanceSourceInterface
    {
        return $this->balanceSource;
    }

    /**
     * Since 2.8.0 (TT-4): the request's context when the host balance source has a balance for the user there, else null.
     * A source that throws counts as no balance (audit ZGZ-I1): `GET me` never fails for it, and only the exception class
     * is logged (its message may hold host data).
     */
    public function hostBalanceContext(ClientApiPrincipal $principal): ?string
    {
        $context = $this->requestContext($principal);
        if ($context === null || !$this->balanceSource instanceof ClientBalanceSourceInterface) {
            return null;
        }
        try {
            return $this->balanceSource->isAvailable(TimeTrackUserRefs::fromUser($principal->user), $context) ? $context : null;
        } catch (Throwable $e) {
            $this->logger?->warning('TimeTrack host balance source failed.', ['bundle' => 'time_track', 'action' => 'client_balance', 'exception' => $e::class]);

            return null;
        }
    }

    /**
     * Since 2.8.0 (TT-3, TT-4): the context a client API request runs in: the one its header named and the context policy
     * allowed, else the user's default one (the policy's first, the context a request without the header is served in),
     * else null; `''` without a context policy (a single context).
     */
    public function requestContext(ClientApiPrincipal $principal): ?string
    {
        if (!$this->contexts instanceof ClientContextResolver || !$this->contexts->isEnabled()) {
            return '';
        }
        if ($principal->contextKey !== null) {
            return $principal->contextKey;
        }
        $first = ($this->contexts->contextsOf($principal->user, $principal->token->getScopeFamily()) ?? [])[0]['key'] ?? null;

        return is_string($first) && $first !== '' ? $first : null;
    }

    /**
     * Since 2.8.0 (TT-3): the timesheet scope of a client API request. With a context policy and a scope policy
     * implementing {@see TimesheetContextScopeInterface}: the scope the host maps the request's context to, when it is one
     * of the user's; a requested key that is not that scope, no context, and a policy that fails all give null (404).
     * Otherwise {@see self::scope()} (the requested scope, else the user's first), as up to 2.7.
     */
    public function requestScope(ClientApiPrincipal $principal, ?string $requested): ?TimesheetScope
    {
        $map = Ports::contextScopes($this->scopeProvider);
        if (!$map instanceof TimesheetContextScopeInterface || !$this->contexts instanceof ClientContextResolver || !$this->contexts->isEnabled()) {
            return $this->scope($principal->user, $requested);
        }
        $context = $this->requestContext($principal);
        if ($context === null) {
            return null;
        }
        try {
            $scope = $map->scopeForContext(TimeTrackUserRefs::fromUser($principal->user), $context);
        } catch (Throwable $e) {
            // Fails closed; the message may hold host data, so only the class is logged.
            $this->logger?->warning('TimeTrack timesheet scope of the client context failed.', ['bundle' => 'time_track', 'action' => 'client_context_scope', 'exception' => $e::class]);

            return null;
        }
        if (!$scope instanceof TimesheetScope || !$this->accessGuard->hasScope($principal->user, $scope->key)) {
            return null;
        }

        return $requested === null || $requested === '' || $requested === $scope->key ? $scope : null;
    }

    /**
     * Since 1.19 (spec 198): `GET me.links.workingTime`, the absolute https URL of the host's working-time page
     * (`client_api.links_working_time_route`; corrections and exports stay on the web), or null.
     */
    public function workingTimeLink(): ?string
    {
        return $this->httpsLink($this->workingTimeRoute);
    }

    /**
     * Since 1.22 (spec 204): true when the host reports leave (`client_api.leave_provider`). Without it no `leave` key
     * is sent anywhere, as in 1.21.
     */
    public function reportsLeave(): bool
    {
        return $this->leaveProvider instanceof ClientUserLeaveProviderInterface;
    }

    /**
     * Since 1.22 (spec 204): `GET me.links.leave`, the absolute https URL of the host's Leave page
     * (`client_api.links_leave_route`; requests, approvals and the team calendar stay on the web), or null.
     */
    public function leaveLink(): ?string
    {
        return $this->httpsLink($this->leaveRoute);
    }

    /**
     * Since 1.22 (spec 204 FR-029): `GET workday.leave` — `{type, until}` when the host says the user is on leave on the
     * workday's date, else null. `type` is the cleaned public label of {@see ClientUserLeave::typed()}, or the bundle's
     * *Absent* label in the user's language for {@see ClientUserLeave::absent()} (medical leave) and for a label that
     * is empty or not valid UTF-8. A leave that ended before that date, a provider that throws and a workday date that
     * cannot be read all give null, with a `warning` log without user data.
     *
     * @return array{type: string, until: string}|null
     */
    public function leave(UserInterface $user, WorkdayState $state): ?array
    {
        if (!$this->leaveProvider instanceof ClientUserLeaveProviderInterface) {
            return null;
        }
        $day = $this->day($state);
        if (!$day instanceof DateTimeImmutable) {
            $this->warnLeave('invalid workday date');

            return null;
        }
        try {
            $leave = $this->leaveProvider->getCurrentLeave(UserIdResolver::getId($user), $day);
        } catch (Throwable $e) {
            // The workday API keeps working; the exception message may hold host data, so only its class is logged.
            $this->warnLeave('provider failed', $e::class);

            return null;
        }
        if (!$leave instanceof ClientUserLeave) {
            return null;
        }
        if ($leave->until < $state->date) {
            $this->warnLeave('leave ended before the workday date');

            return null;
        }
        $type = $leave->type !== null && preg_match('//u', $leave->type) === 1 ? ClientDaysOffNormalizer::label($leave->type) : null;

        return ['type' => $type ?? $this->absentLabel($user), 'until' => $leave->until];
    }

    /**
     * The workday provider (null = off).
     */
    public function workdayProvider(): ?WorkdayProviderInterface
    {
        return $this->workdayProvider;
    }

    /**
     * The timesheet service.
     */
    public function timesheets(): TimesheetService
    {
        return $this->timesheets;
    }

    /**
     * The balance service.
     */
    public function balance(): WorkingTimeBalanceService
    {
        return $this->balance;
    }

    /**
     * The user's scope for a request: the requested key when it is one of the user's scopes, else (no request) the
     * current scope; null when there is none.
     */
    public function scope(UserInterface $user, ?string $requested): ?TimesheetScope
    {
        $scopes = $this->accessGuard->scopesOf($user);
        if ($requested === null || $requested === '') {
            return $scopes[0] ?? null;
        }
        foreach ($scopes as $scope) {
            if ($scope->key === $requested) {
                return $scope;
            }
        }

        return null;
    }

    /**
     * `GET me.features` additions.
     *
     * @param ClientApiPrincipal|null $principal Since 2.8.0: the request (its context: TT-3 timesheets, TT-4 host balance)
     *
     * @return array{workday: bool, timesheets: bool, balance: bool}
     */
    public function features(UserInterface $user, ?ClientApiPrincipal $principal = null): array
    {
        $scope = $principal instanceof ClientApiPrincipal ? $this->requestScope($principal, null) : $this->scope($user, null);

        return [
            'workday'    => $this->workdayProvider?->today($user) instanceof WorkdayState,
            'timesheets' => $this->timesheets->isEnabled() && $scope instanceof TimesheetScope,
            'balance'    => $this->hasBalance($user, $scope, $principal),
        ];
    }

    /**
     * Since the GB fixes: ids of the imported entries whose task their owner may not see (title and description
     * masked, as `GET entries` / `GET export` since 1.11).
     *
     * @param list<TimeEntry> $entries
     *
     * @return array<string, true>
     */
    public function hiddenEntryIds(array $entries): array
    {
        return $this->timerService?->hiddenTaskEntryIds($entries) ?? [];
    }

    /**
     * The title of a masked entry (`reports.task_not_visible` in the user's language when the translator knows it).
     */
    public function hiddenTaskTitle(UserInterface $user): string
    {
        if (!$this->translator instanceof TranslatorInterface) {
            return TimeEntry::HIDDEN_TASK_TITLE;
        }
        $title = $this->translator->trans('reports.task_not_visible', [], 'NowoTimeTrackBundle', $this->language($user));

        return $title === '' || $title === 'reports.task_not_visible' ? TimeEntry::HIDDEN_TASK_TITLE : $title;
    }

    /**
     * `GET me.timesheet`: the current period of the current scope, or null. Read only: a missing row is reported as
     * `open` and never created (audit GB-L1). Since 2.8.0 with `periodKind` (the scope's), in the request's context
     * scope with `$principal` (TT-3), and null before the first period of the scope.
     *
     * @param ClientApiPrincipal|null $principal Since 2.8.0: the request (its context)
     *
     * @return array{scopeKey: string, periodKey: string, status: string, lockedThrough: string|null, periodKind: string}|null
     */
    public function timesheetSummary(UserInterface $user, ?ClientApiPrincipal $principal = null): ?array
    {
        $scope = $principal instanceof ClientApiPrincipal ? $this->requestScope($principal, null) : $this->scope($user, null);
        if (!$this->timesheets->isEnabled() || !$scope instanceof TimesheetScope) {
            return null;
        }
        try {
            // The user's own current period in one of their scopes: peek() cannot refuse it, and it never writes.
            $period    = $this->timesheets->period($user, $scope->key, 'current');
            $timesheet = $this->timesheets->peek($user, UserIdResolver::getId($user), $scope->key, $period);
        } catch (TimesheetException) {
            // Since 2.8.0 (TT-1): today is before the first period of the scope.
            return null;
        }

        return ['scopeKey' => $scope->key, 'periodKey' => $period->key, 'status' => $timesheet->getStatus()->value, 'lockedThrough' => self::lockedThrough($timesheet), 'periodKind' => $period->kind->value];
    }

    /**
     * `GET me.features.balance`: the host balance source in the request's context (TT-4), else the bundle's balance in
     * the user's scope.
     */
    private function hasBalance(UserInterface $user, ?TimesheetScope $scope, ?ClientApiPrincipal $principal): bool
    {
        if ($this->balanceSource instanceof ClientBalanceSourceInterface) {
            return $principal instanceof ClientApiPrincipal && $this->hostBalanceContext($principal) !== null;
        }

        return $scope instanceof TimesheetScope && $this->balance->isAvailable($user, $scope->key);
    }

    /**
     * Ids of entries no bundle path may change (`locked` on entries and the CSV).
     *
     * @param list<TimeEntry> $entries
     *
     * @return array<string, true>
     */
    public function blockedEntryIds(array $entries): array
    {
        return $this->lockGuard->blockedEntryIds($entries);
    }

    /**
     * The bundle's *Absent* label (`client_api.leave_absent`) in the user's language when the bundle ships it, else the
     * translator's default locale; English without a translator.
     */
    private function absentLabel(UserInterface $user): string
    {
        if (!$this->translator instanceof TranslatorInterface) {
            return self::ABSENT;
        }
        $label = $this->translator->trans('client_api.leave_absent', [], 'NowoTimeTrackBundle', $this->language($user));

        return $label === '' || $label === 'client_api.leave_absent' ? self::ABSENT : $label;
    }

    /**
     * Start of the workday's date in its time zone (the PHP default one when it is not valid), or null.
     */
    private function day(WorkdayState $state): ?DateTimeImmutable
    {
        try {
            $zone = new DateTimeZone($state->timezone);
        } catch (Throwable) {
            $zone = new DateTimeZone(date_default_timezone_get());
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $state->date, $zone);

        return $day instanceof DateTimeImmutable && $day->format('Y-m-d') === $state->date ? $day : null;
    }

    /**
     * One warning about the leave of a request: the reason only, no user data, no dates, no labels.
     */
    private function warnLeave(string $reason, ?string $exception = null): void
    {
        $this->logger?->warning('TimeTrack client leave from the provider was ignored.', ['bundle' => 'time_track', 'action' => 'client_workday', 'reason' => $reason] + ($exception === null ? [] : ['exception' => $exception]));
    }

    /**
     * Absolute https URL of a host route, or null (no route, no router, an unknown route or a non-https URL).
     */
    private function httpsLink(?string $route): ?string
    {
        if ($route === null || $route === '' || !$this->urlGenerator instanceof UrlGeneratorInterface) {
            return null;
        }
        try {
            $url = $this->urlGenerator->generate($route, [], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (Throwable) {
            return null;
        }

        return str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * Shipped language of the user's locale (profile provider, else an argumentless `getLocale()`), or null.
     */
    private function language(UserInterface $user): ?string
    {
        $provider = Ports::locale($this->profileProvider);
        if ($provider instanceof ClientUserLocaleProviderInterface) {
            $locale = $provider->getLocale($user);
        } else {
            $locale = method_exists($user, 'getLocale') && (new ReflectionMethod($user, 'getLocale'))->getNumberOfRequiredParameters() === 0 ? $user->getLocale() : null;
        }
        if (!is_string($locale)) {
            return null;
        }
        $language = strtolower((string) preg_replace('/[_-].*$/s', '', $locale));

        return in_array($language, TimeTrackClientApiController::TRANSLATION_LOCALES, true) ? $language : null;
    }

    /**
     * Last locked date of a timesheet (null = not locked).
     */
    public static function lockedThrough(Timesheet $timesheet): ?string
    {
        return $timesheet->isLocked() ? $timesheet->getPeriodEnd() : null;
    }
}
