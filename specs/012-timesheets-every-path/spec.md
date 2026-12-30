# Feature Specification: Timesheets per scope, withdraw reason, ownerless rule, request context and host balance (TimeTrack 2.8.0)

**Feature Branch**: `feat/2.8.0-timesheets-scope`  
**Created**: 2026-12-01  
**Status**: Implemented (2.8.0, unreleased)  
**Input**: host application spec 273 block B (T001), owner decision D-20261201-25 (timesheets on every write path: TT-1, TT-2,
TT-6) and the the desktop client request D-20261201-24 (TT-3, TT-4); queued follow-ups of audit ZGG (TimeTrack 2.7.1).
TB-1 (*Log time* into TimeTrack) belongs to TaskBoardBundle.

**Related docs**: [`docs/WORKING-TIME.md`](../../docs/WORKING-TIME.md#periods-per-scope),
[`docs/USAGE.md`](../../docs/USAGE.md#working-time-and-timesheets-113),
[`docs/CLIENT-API.md`](../../docs/CLIENT-API.md#changes-in-28-timesheets-in-the-requests-context-host-balance-contract-102),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-280)

## Gaps (2.7.1)

- One period kind for the whole instance (`timesheets.period`); a host application organization chooses week or month, may change
  it and starts its timesheets at a given period.
- `withdraw()` takes no reason; reject and reopen do.
- An entry with no owner and no person reference is read-only in every scope while timesheets are on, also where no
  timesheet can exist.
- The client API took the user's first timesheet scope, not the request's context (`X-App-Context`); the hours
  balance came only from the bundle's calculator.
- ZGG: a custom device store that does not delete could loop the purge; one failing audit could skip revocations; a
  refused exchange was not serialised; an exchange that lost the expiry race left revocation to a later purge; a busy
  row made an unrelated `device/code` fail.

## Contract (all additive; defaults keep 2.7.1 behaviour)

### TT-1 Periods per scope
- `TimesheetScope::$periods` (`'Y-m-d' => TimesheetPeriodKind`, ascending; 4th constructor argument, default `[]`),
  `periodKindOn()`, `hasOwnPeriods()`, `firstPeriodStart()`, `nextChangeDate()`, `startsPeriod()`. Validation in the
  constructor (`InvalidArgumentException`): key a date in 2000–2099 starting a period of its kind; ascending; a change of
  kind on a date that starts a period of both kinds (no overlap, no gap); at most 120 entries.
- Optional `TimesheetScopeLookupInterface::scope(string $scopeKey): ?TimesheetScope` on the scope policy (a separate
  interface: adding a method to `TimesheetScopePolicyInterface` would break hosts); fallback: the acting user's scopes.
- `TimesheetService::scope()`, `periodOn()`, `periodIn()`; `period()`, `view()`, `peek()`, `submit()`, `withdraw()`,
  `autoLock()`, the auto-lock command and the balance default range use the kind in force. `Period::fromAnyKey()`
  reads both shapes (`Period::fromKey()` unchanged); a key whose kind is not in force on its start is `not_found`.
  `periodKind()` deprecated. Stored rows keep their kind.

### TT-2 Withdraw reason
- `withdraw(..., AuditClient $client = Web, ?string $reason = null)`; config `timesheets.withdraw_reason`
  `none | optional (default) | required`; `reason_required` (422) for a missing required reason or one outside
  10–1000 characters. Kept as the `withdrawn` audit comment (history, personal-data export) and
  `TimesheetWithdrawnEvent::getComment()` (subclass of `TimesheetTransitionEvent`, dispatched as `TIMESHEET_WITHDRAWN`).
- Web: `TimesheetFormHandler` / `TimesheetDialogResponder::decision()` accept `withdraw` (owner only,
  `decisionTarget()`); the dialog offers the reason when optional or required; the inline button carries it only when
  required. `TimesheetWeekGrid` `options.dialog_urls.withdraw`.
- API: `POST timesheets/{periodKey}/withdraw` `{scope?, reason?}`; `GET timesheets.withdrawReason`.

### TT-6 Ownerless entries
- Optional `TimesheetScopeActivityInterface::hasTimesheets(string $scopeKey): bool` on the scope policy.
  `PeriodLockGuard::isOwnerlessBlocked()`: blocked when the scope is null, the extra is missing, it answers true or it
  throws. Used by `isRowBlocked()` and so by `isEntryWritable()`, `isMoveBlocked()`, `blockedEntryIds()` and the import
  writer. The guard gets the scope provider as an optional last constructor argument.

### TT-3 Request context
- Optional `TimesheetContextScopeInterface::scopeForContext(TimeTrackUserRef, string $contextKey): ?TimesheetScope`.
  With it and `client_api.context.policy`: timesheet routes and `GET me` use that scope (it must be one of the user's);
  context = header, else the user's default context; mismatching `scope` → 404; failure → 404 (logged, class only).

### TT-4 Host balance
- `client_api.balance_provider` → `Client\ClientBalanceSourceInterface` (`isAvailable()`, `report()`); `GET balance`
  and `features.balance` ask it in the request's context (`''` without a context policy), never the bundle's balance;
  range checks before the host; `BalanceReport::$balanceSeconds` nullable, `overtime` may be empty.
- `nowo_time_track_api_entries_create` stays `POST` only: its preflight is answered by `GET entries` on the same path (no two routes share a method and path, audit SO P4).

### ZGG follow-ups
- L1: purge handles each request once per run and stops at `PURGE_MAX_BATCHES` (1000).
- I1: revoke-after-commit documented; per-credential try/catch around audit + revoke.
- I2: `refuseExchange()` removes the request under its row lock; only the remover audits and revokes.
- I3: an exchange whose `markConsumed()` fails expires the request at once (`expire()`).
- I4: the capacity purge of `device/code` skips a row another transaction holds (`TransientStorageFailure`), an
  explicit `purgeExpired()` still fails.

## Concurrency and worker mode (REQ-RUNTIME-003)
- No new state in services; scope resolution and policies are asked per call.
- Timesheet transitions keep the 1.27 owner lock + row lock; withdraw's reason is validated before the transaction.
- `refuseExchange()` runs in the runner with `SELECT … FOR UPDATE` (lost-savepoint handling is the runner's).

## Tests
- `TimesheetScopePeriodsTest` (validation, week → month at a month start after the last week, keys before the first
  period, lookup, auto-lock per kind, withdraw reason modes, event, export), `OwnerlessEntryLockTest`,
  `OwnerlessScopeImportTest` (real DB), `TimesheetContextClientApiTest`, `HostBalanceWithoutContextClientApiTest`,
  `TimesheetDialogsTest::testTheWeekGridWithdrawDialogTakesAReason`, `TimesheetFormHandlerTest`,
  `DevicePurgeGuardTest`, `DeviceExpiryRaceTest` (I2/I3 races on SQLite, MySQL, MariaDB, PostgreSQL in CI).
