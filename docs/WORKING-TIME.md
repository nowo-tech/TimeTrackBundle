# Working time, hours balance and timesheets (1.13)

> **Not legal advice.** This page explains what the bundle computes and stores. Whether a host meets the Spanish
> working-time record (art. 34.9 ET, RD-ley 8/2019), the overtime rules (art. 35 ET) or GDPR / LOPDGDD is decided with
> the host's legal counsel, collective agreement (*convenio*) and worker representatives.

## Table of contents

- [What 1.13 adds](#what-113-adds)
- [One legal register](#one-legal-register)
- [Tenant scopes](#tenant-scopes)
- [Hours balance](#hours-balance)
- [Overtime](#overtime)
- [Balance ledger](#balance-ledger)
- [Timesheets](#timesheets)
- [Periods per scope](#periods-per-scope)
- [Period lock](#period-lock)
- [Audit chains](#audit-chains)
- [Components (no template overrides)](#components-no-template-overrides)
- [Commands](#commands)
- [Retention and erasure](#retention-and-erasure)
- [Host checklist](#host-checklist)

## What 1.13 adds

| Feature | Switch | Default |
| --- | --- | --- |
| Hours balance, overtime, ledger, `GET balance` | `working_time.enabled` | off |
| Timesheets (submit / approve / lock), `GET timesheets` | `timesheets.enabled` | off |
| Workday client API (R-GDPR §8) | `client_api.workday_provider` | none |
| Monitoring `on_break` refusal (1.41, D11; earlier days need `Workday\WorkdayHistorySourceInterface`, else `workday_unknown`) | `client_api.workday_provider` + `client_api.monitoring` | none |
| `GET me` `links.workingTime` (your working-time page, spec 198) | `client_api.links_working_time_route` (1.19) | none |
| `GET workday` `leave`, `GET me` `features.leave` / `links.leave` (spec 204) | `client_api.leave_provider`, `client_api.links_leave_route` (1.22) | none |
| Calendar suggestions, `POST entries` | 1.14 | — |
| Budget versus actual | planned (1.22 or its own minor, with TaskBoard) | — |

The new tables are always mapped (one migration for everybody, see [UPGRADING](UPGRADING.md#to-1130)); they stay empty
until a feature is enabled.

## One legal register

When the host has a working-time register (host application spec 198), it is the only legal record. The bundle reads it through
`WorkingTime\WorkedTimeRecordInterface` (`isLegalRecord(): true`) and never writes it. Without one, the default
`TaskTimeWorkedTimeSource` sums **live task time** of the scope (imports excluded, overlapping timers merged): every
balance payload and component then carries `legalRecord: false` / `source: task_time`, and UIs MUST show *"Task time, not
a working-time record"* (the components do). Task time alone does not record the start and end of the working day.

## Tenant scopes

Every entry, timesheet and ledger line carries a host `scope_key` (the host application `org-<uuid>`) from
`Timesheet\TimesheetScopePolicyInterface` (`timesheets.scope_provider`, or `scope_mode: single` = one scope `''`).
A user in two organisations has two timesheets per week. Approvers come from
`Timesheet\TimesheetApproverPolicyInterface` **per scope**; nothing crosses scopes, and a scope is never taken from a
request without checking `scopesFor($user)` contains it. Entries written before 1.13 get their scope from
`nowo:time-track:entries:backfill-scope`; entries the provider cannot place belong to no timesheet (*unassigned*).

## Hours balance

```
expected(d)  ← WorkingCalendarSourceInterface   (schedule − holidays − leave)
worked(d)    ← WorkedTimeRecordInterface          (register, or live task time)
diff(d)      = worked(d) − expected(d)             closed days only (before today in the user's zone)
balance(t)   = Σ diff(d) + Σ ledger seconds (opening, adjustment, overtime_paid, their reversals)
```

- Calendar: `WorkingTime\WorkingCalendarSourceInterface::daysFor()` returns one `CalendarDay` per local date
  (`working`, `rest`, `holiday`, `vacation`, `leave`, `absence`, `compensatory`, `none`; kinds only, never causes;
  `label` for public holidays only). The default `DerivedWorkingCalendar` derives it from the 1.12 working hours and days
  off. Every day is validated and fails closed to `none` (warning log with the reason only).
- `WorkingTimeBalanceService::report($user, $scope, $from, $to)` (≤ 366 days; the client API allows 92) returns a
  `BalanceReport`: days, ISO weeks, totals, `balanceSeconds`, ledger lines, `source`, `legalRecord`, policy, annual
  overtime counter. Today and later days are shown with partial worked time and the `open_day` flag but never counted.
- The running balance continues from the **last locked timesheet** (its approved snapshot's `balanceSeconds`), else
  from `working_time.balance.start_date`, else from 366 days before the end of the range. Set a start date for a running
  balance across years when periods are not approved.
- Bounds: dates between 2000-01-01 and 2099-12-31, the end at most 366 days after today (`InvalidArgumentException`,
  400 on the API), and at most 3660 days computed from the running-balance start to the end of the range: beyond that the
  report is null and `balance_span_exceeded` is logged. Approving (locking) periods keeps the span short.

## Overtime

`OvertimePolicyInterface` (host, per *convenio*) or the default `ConfigOvertimePolicy`:

| Rule | Config | Default |
| --- | --- | --- |
| Daily | `overtime.daily_mode`: `expected` (above the day's expected time), `ordinary_max` (above the agreement's cap or `ordinary_max_seconds`, 9 h), `none` (flexible hours: weekly rule only) | `expected` |
| Weekly | `overtime.weekly_mode`: `expected` or `legal_max` (`weekly_max_seconds`, 40 h), minus the daily part | `expected` |
| Annual | ratified − compensated within 4 months (FIFO), flags `overtime_cap_near` (80 %) / `overtime_cap_exceeded` (100 % of `annual_cap_seconds`, 80 h) | — |
| Flags | `long_day` (> 12 h), `rest_short` (< 12 h since the previous day), `break_missing` (register sources: > 6 h with < 15 min break) | informational |

The bundle flags and totals; it never pays, converts or blocks work. The policy id and version (the default's version
changes with every configured value) are stored in approved snapshots.

## Balance ledger

`WorkingTime\BalanceLedger::add($actor, $owner, $scope, LedgerKind, $seconds, $effectiveDate, $reason, $reversesId)`:
append-only lines chained per owner and scope. `opening` (once unless reversed), `adjustment`, `overtime_paid`
(negative), `overtime_compensated` (positive; the host application writes it when compensatory leave is approved) and `reversal`
(the opposite of the reversed line) are for approvers of the owner in that scope — never the owner. Reasons are required
for opening, adjustment, overtime paid and reversal (≤ 500 characters). `overtime_ratified` is written only by the
approval (`working_time.overtime.ratify_on_approval`) and reversed by a reopen. Lines whose effective date is in a locked
period are refused. Errors: `LedgerRefusedException::errorCode()` (`forbidden`, `reason_required`, `invalid_seconds`,
`invalid_date`, `opening_exists`, `not_found`, `already_reversed`, `not_reversible`, `ratify_only`, `invalid_request`,
`conflict` — another line was appended to the same chain at the same time; retry). The bundle does not rate-limit
ledger writes in 1.13: put a per-actor `RateLimiter` on your ledger route.

## Timesheets

`Timesheet\TimesheetService` (one per user, scope and ISO week — or month with `timesheets.period: month`; since 2.8.0
per scope, see [Periods per scope](#periods-per-scope)):

```
open ─submit (owner)─▶ submitted ─approve (approver)─▶ approved [locked]
 ▲ ◀──withdraw (owner)──┘   └─reject (approver, comment)─▶ rejected ─submit─▶ submitted
 └──── reopen (approver / reopen_roles, reason) ◀── approved / auto-locked
open ─auto-lock (system)─▶ open [locked: auto]
```

- Submit: owner only (no submit on behalf); refused with `timer_running` (a timer of that scope started in the period),
  `not_started`, `not_ended` (`submit_requires_period_end: true`). Stores the snapshot and the entries hash.
- Approve: an approver of the owner in the scope; **nobody approves their own timesheet, admin roles included**. The
  entries hash is recomputed: a change since submit answers `stale`; two simultaneous decisions: one wins, the other gets
  `conflict`. Approving hard-locks the period.
- Reject: comment of 10–1000 characters, shown to the owner until the next submit. Approvers never edit entries.
- Withdraw (owner, a submitted period): since 2.8.0 with a reason of 10–1000 characters (`timesheets.withdraw_reason`:
  `none` never asks nor keeps one; `optional`, the default, keeps one when given; `required` refuses a withdraw without
  one with `reason_required`, 422). The reason is the comment of the `withdrawn` audit row (approvers see it in the
  history, the personal-data export carries it) and `TimesheetWithdrawnEvent::getComment()`.
- Reopen: approver or `timesheets.reopen_roles` holder, reason required; keeps every audit row and reverses the ratified
  overtime.
- Other users' timesheets answer `not_found`, exactly like a non-existent one (no existence oracle).
- Rows: the owner's row is created on the first view of the current or previous period, on submit and on auto-lock;
  viewing any other period answers an unstored open draft (`Timesheet::isDraft()`, `id: null` on the API) and
  `TimesheetService::peek()` (used by `GET me`) never writes. `period()` accepts keys up to the next period.
- A timer whose task has no scope (the scope provider returns null) does not block the submit of a period; its stop
  later becomes a late entry (`TIMESHEET_LATE_ENTRY`). Scope providers should place every trackable task.
- Events (ids only, after commit): `TIMESHEET_SUBMITTED`, `…_WITHDRAWN`, `…_APPROVED`, `…_REJECTED`, `…_REOPENED`,
  `…_AUTO_LOCKED` (`TimesheetTransitionEvent`), deny-only `TIMESHEET_ACCESS_CHECK` (fired on every non-owner view, for
  the "who viewed whose timesheet" audit), `TIMESHEET_LATE_ENTRY`, `PERIOD_LOCK_REFUSED`, `BALANCE_LEDGER_LINE_ADDED`.

### Periods per scope

Since 2.8.0 (host application spec 273, TT-1) a scope may carry its own periods: `TimesheetScope::$periods` maps the local date
from which a kind applies to that kind, ascending. Empty (the default) keeps `timesheets.period` from any date.

```php
new TimesheetScope('org-' . $uuid, $name, 'Europe/Madrid', [
    '2026-01-05' => TimesheetPeriodKind::Week,   // the first period of the scope: nothing exists before it
    '2026-06-01' => TimesheetPeriodKind::Month,  // a change: a date that starts a period of both kinds
]);
TimesheetScope::nextChangeDate('2026-03-15');    // '2026-06-01': the next date a change may use
```

- Rules (constructor, `InvalidArgumentException`): every key is a `Y-m-d` date in 2000–2099 that starts a period of its
  kind (a Monday for `week`, the 1st for `month`); keys ascend; a change of kind falls on a date that also starts a
  period of the previous kind, so the last period of the previous kind ends the day before (no overlap, no gap); at most
  120 entries.
- `TimesheetService::period()`, `view()`, `peek()`, `submit()`, `withdraw()`, `autoLock()` and
  `nowo:time-track:timesheets:auto-lock` use the kind in force on the period's start (`periodKindOn()`). A key of the
  other kind, a period before the first one of the scope, and `current` / `previous` before it answer `not_found`. Both
  key shapes are read (`Period::fromAnyKey()`). `periodOn($user, $scopeKey, $date)` gives the period of a date.
- The scope is found by key through the scope policy's optional `Timesheet\TimesheetScopeLookupInterface::scope()`,
  else among the acting user's own scopes (`scopesOf()`). **Implement the lookup when scopes carry periods**, so an
  approver or the auto-lock command sees the same periods as the owner. `periodKind()` stays (deprecated) as the
  default of a scope without its own periods.
- Stored timesheets keep their own kind; the period lock reads the period of each row, so changing the kind later needs
  no migration. Only future change dates should be added: a change before an existing timesheet leaves that timesheet
  as it is (still locking its dates) but no longer reachable by key.

## Period lock

`Timesheet\PeriodLockGuard::assertWritable($user, ?$scopeKey, $instant, WriteKind)` refuses time in a locked
(`PeriodLockedException`, 409 `period_locked` + `lockedThrough`) or submitted (`PeriodSubmittedException`, 409
`period_submitted`) period. A null scope is checked against every scope of the user. Enforced on every bundle write
path: timer start (backdated or now), switch (before the running timer stops), idle discard / split / reassign, the
import writer (outcome `locked`, never written), imported-entry removals, `TeamAccessGuard::canEditEntry()` /
`canDeleteImportedEntry()` (after the listener: a grant is ignored), the ledger. A stop is always allowed; an entry
written into a period locked while its timer ran fires `TIMESHEET_LATE_ENTRY`. Retention purges and account erasure
(`FormerPersonTimeEntries::anonymiseUser()`, which changes no time, since 1.15) are never blocked; since 1.15
`ImportedTimeEntryWriter::removeForUser()` (re-association) is. **Host code that writes entries must call the guard.**

**Entries without an owner.** A deleted user's entry stays locked by their timesheets (found by `owner_ref`, since 1.15);
a former person has none. An entry with **no owner and no person reference** (an import of nobody, or one whose
reference was erased) cannot be tied to anybody's timesheet. Since 2.8.0 (host application spec 273, TT-6) it is read-only only
where a timesheet can exist:

| Entry scope | Scope policy | Ownerless entry |
| --- | --- | --- |
| null | any | read-only (fail closed: it could be in any scope) |
| a key | does not implement `Timesheet\TimesheetScopeActivityInterface` | read-only (as up to 2.7) |
| a key | `hasTimesheets($scopeKey)` true, or it throws | read-only |
| a key | `hasTimesheets($scopeKey)` false, and a submitted or locked timesheet of anybody in that scope covers the entry | read-only (a scope that turned timesheets off keeps its approved periods intact) |
| a key | `hasTimesheets($scopeKey)` false, and no such timesheet (or a store without `ScopeGuardTimesheetRepositoryInterface`: read-only) | writable (imports may align it, removals may delete it) |

The rule applies to `isEntryWritable()`, `isRowBlocked()`, `isMoveBlocked()`, `blockedEntryIds()` (the `locked` flag of
the client API and the CSV) and therefore to the import writer's updates, moves and removals.

## Audit chains

Each timesheet transition appends one row to `time_track_timesheet_events` (`seq` 1, 2, …; `hash = sha256(prev_hash ‖
canonical_json(row))`; the timesheet keeps the head hash). Ledger lines are chained per owner and scope. The repositories
have no update or delete method (only the retention purge deletes). `nowo:time-track:timesheets:verify` recomputes every
chain and names the first broken link. A unique `(owner_ref, scope_key, prev_hash)` index stops concurrent appends from
forking a ledger chain, at its first line too since 1.16.2. After a retention purge a ledger chain restarts at the first line kept (marked `purged_before`;
not hashed), so `verify` keeps passing; a chain with its oldest lines deleted by hand, or with two starts, is reported.
The ledger has no stored head: the newest lines deleted by hand are not detected. Hosts MAY add database triggers that refuse `UPDATE` / `DELETE` on both tables for
every user but the purge user; the bundle does not create them.

## Components (no template overrides)

Hosts compose their pages (*My timesheet*, *Approvals*, *Balance*) from configurable components; the bundle's
templates are never overridden:

```twig
{{ nowo_time_track_component('TimeTrack:TimesheetWeekGrid', {timesheet: timesheet, viewer: app.user, options: {
    action_urls: {submit: path('app_timesheet_action', {action: 'submit'}), approve: path('app_timesheet_action', {action: 'approve'}), reject: path('app_timesheet_action', {action: 'reject'}), reopen: path('app_timesheet_action', {action: 'reopen'})},
    density: 'compact', show_expected: true, labels: {task: 'my_app.timesheet.task'},
}}) }}
{{ nowo_time_track_component('TimeTrack:BalanceCard', {report: report, options: {range: 'month', show_overtime: true}}) }}
{{ nowo_time_track_component('TimeTrack:LedgerTable', {lines: lines, viewer: app.user, owner_id: ownerId, scope_key: scope, options: {dialog_urls: {add_adjustment: path('app_ledger_add'), reversal: path('app_ledger_reverse')}}}) }}
```

| Component | Service | Options |
| --- | --- | --- |
| `TimeTrack:TimesheetWeekGrid` | `Ui\TimesheetViewBuilder::weekGrid()` | `labels`, `actions` (submit, withdraw, approve, reject, reopen), `action_urls`, `dialog_urls` (1.39: reject, reopen, approve), `density` (`comfortable` / `compact`), `show_expected`, `show_diff`, `read_only` |
| `TimeTrack:BalanceCard` | `::balanceCard()` | `labels`, `range` (week / month / year / custom), `show_overtime`, `legal_badge` |
| `TimeTrack:LedgerTable` | `::ledgerTable()` | `labels`, `columns`, `actions` (add_adjustment, reversal), `action_urls`, `dialog_urls` (1.39: add_adjustment, reversal), `density` |

An action appears only when the guard allows it for the viewer **and** the host gave its URL. Since 1.39.0 reject,
reopen, adjustment and reversal load on demand: with `dialog_urls` each is a link to a host page (GET + POST, handed to
`Ui\TimesheetDialogResponder`) whose form is fetched into one remote UiKit dialog when it opens (fragment for
`X-Nowo-Dialog: 1`, the full page without JavaScript; 422 in place, 409 on a conflict, 204 + `X-Nowo-Redirect` once
saved). Since 2.0 `dialog_urls` is required for them: `action_urls` of a dialog action without its `dialog_urls` entry fails the render with a `LogicException` (the 1.x inline dialogs, deprecated in 1.39, are removed). Approvers see task titles masked when they cannot see the task, and notes only with
`timesheets.approver_sees_notes: true`; imported entries of a task the owner can no longer see are masked for everybody,
the owner included. The grid and the ledger table refuse (`TimesheetException('not_found')`) a viewer who may not see the
owner's data in that scope, and the ledger table drops lines of another owner or scope — still, load the data through
`TimesheetService::find()` / `view()` and `BalanceLedger::linesOf()`. In the host controller behind each URL:

```php
$timesheet = $formHandler->handleDecision($request, $this->getUser(), $action); // Timesheet\TimesheetFormHandler
$line      = $formHandler->handleLedger($request, $this->getUser(), $owner, $scopeKey);
```

The handler checks the form and the CSRF token itself (ids `nowo_time_track_timesheet` / `nowo_time_track_ledger`;
every post is refused without a CSRF token manager, whatever `framework.form.csrf_protection` says) and runs the action
through the service, which applies the guard; owner actions use the posted `scope` + `period` of the actor's own period; catch `TimesheetException` / `LedgerRefusedException` and show the translated
`timesheet.error.<code>` (every ledger refusal code has a message too).

## Commands

| Command | When |
| --- | --- |
| `nowo:time-track:entries:backfill-scope [--batch=500] [--dry-run]` | once after enabling timesheets or working time (entries of locked or submitted periods are left without a scope and counted) |
| `nowo:time-track:timesheets:auto-lock [--lookback-days=62]` | daily, with `timesheets.auto_lock_after_days` |
| `nowo:time-track:timesheets:purge [--batch=500]` | daily or monthly (retention) |
| `nowo:time-track:timesheets:verify [--scope=] [--user=]` | on demand / monitoring |

## Retention and erasure

Timesheets, their audit rows and ledger lines are kept `timesheets.retention_years` (4–10, default 4) after the end of
the period's month, then deleted by `timesheets:purge` — the only delete path. The purge removes, per ledger chain, the
chain-order prefix of lines effective before the cut-off (a line is never removed from the middle of a chain) and keeps
a timesheet as long as a kept ledger line points to it. On account erasure the owner FK becomes
`NULL` (`ON DELETE SET NULL`) and `owner_ref` / `actor_ref` keep the identity until the retention ends (art. 17.3.b
GDPR). Entries follow the host's entry retention; the lock never blocks it.

Personal-data export (art. 15 / 20): `Timesheet\TimesheetPersonalDataExporter::export($ownerRef)` returns
`{timesheets: [{id, scopeKey, period, status, lockedAt, lockReason, submittedAt, decidedAt, decisionComment, totals,
createdAt, events: [{action, fromStatus, toStatus, actorRole, client, occurredAt, comment}]}], ledger: [line…]}` — by
`owner_ref`, across scopes, without other people's ids. Add it to your exporter next to the time entries.

## Host checklist

1. Run the migration and `entries:backfill-scope`.
2. Implement the scope and approver providers (the host application: `org-<uuid>`, `working_time.manage_team`, fallback
   `time_track.timesheet.approve`), and optionally the calendar, worked-time source (register), overtime policy and
   workday provider.
3. Wire the components into your pages and the form handler into your controllers; permissions are yours (deny by
   default, 404 for others' resources). Keep CSRF on (the handler checks the token itself) and rate-limit the ledger and
   decision routes per actor. Grant `nowo_time_track.task_effort.access_check` to users who manage a task.
4. Add `TimesheetPersonalDataExporter` to your personal-data export.
5. Schedule `auto-lock` (if used), `purge`; audit from the events; notify only inside the recipient's working hours.
6. Update the worker notice, RAT and DPIA (timesheets: purpose, who approves, what approvers see, retention; balance:
   source and whether it is the legal register).
