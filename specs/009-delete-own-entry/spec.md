# Feature Specification: Delete an own entry from a client (TimeTrack 2.5.0)

**Feature Branch**: `feat/2.5.0-delete-own-entry`  
**Created**: 2026-11-29  
**Status**: Implemented (2.5.0, unreleased)  
**Input**: Desktop client request UXA-20: "Discard" on a timer entry that is too short must delete the person's own
entry; only entries that are not locked or approved, and only by their owner, with the same rules as the web UI.

**Related docs**: [`docs/CLIENT-API.md`](../../docs/CLIENT-API.md#changes-in-25-delete-an-own-entry),
[`docs/USAGE.md`](../../docs/USAGE.md#deleting-a-live-entry-25), [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md#write-paths),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-250)  
**Code inventory (traceability)**: [`code-inventory.md`](code-inventory.md)

## Gap (2.4.1)

A client could stop a timer, change the `billable` flag of an entry (`PATCH entries/{id}`) or correct it through host
code, but nothing could delete a live entry: a too-short entry a person wanted to discard stayed in their time.

## User scenarios

1. **Discard a too-short timer entry** (P1). The person stops the timer, the client sees the entry is too short and
   offers "Discard"; `DELETE entries/{id}` with the id the stop returned answers `204`, the entry is gone from `GET
   entries`, the host gets `TimeEntryDeletedEvent` (`via: api`) and, with monitoring, the evidence of that span is
   discarded. Tests: `DeleteEntryClientApiTest`, `MonitoringAuditPmTest::testADeletedEntryEmitsItsSpan`.
2. **Someone else's entry** (P1). Another user's entry id, an unknown id and a look-alike id all answer `404
   not_found`: the route never tells whether an entry exists. Tests: `DeleteEntryClientApiTest`.
3. **Locked, approved or submitted period** (P1). The period lock refuses it like every other write of an existing
   entry: `409 period_locked` (+ `lockedThrough`) for a locked or approved period, `409 period_submitted` for one
   waiting for approval. Nothing is deleted, no event. Tests: `DeleteEntryClientApiTest`,
   `TimeEntryDeletionServiceTest`.
4. **Running timer** (P2). The id of the caller's running timer answers `409 timer_running`: a running timer is not an
   entry yet, so the client stops it first and deletes the entry the stop returned. Another user's timer id is `404`.
   Tests: `DeleteEntryClientApiTest`, `TimeEntryDeletionServiceTest`.

## Decisions

- **Running timer: refuse, never stop and delete.** A delete that also stopped the timer would be two writes behind
  one verb, and a second device could be showing that timer. `409 timer_running` with an actionable message keeps the
  verb to one effect; the client already has `timer/stop`, whose answer carries the entry id to delete.
- **Scope `entries:write`** (explicit grant, as `POST entries` and `PATCH entries/{id}`), not `timer:write`: deleting
  any of one's entries is an entries write, and a token that only runs timers cannot delete history.
- **Not tied to `manual_entries.enabled`**: timer entries are deleted too. A host that does not want the route leaves
  `entries_delete` out of `client_api.routes.include`, or denies the `delete` access check.
- **Host veto**: the grant is the edit grant (owner) plus the new `delete` access-check action, so a host can refuse
  deletion alone (for example a host that never lets anyone delete tracked time) without touching edits.

## Edge cases

- Imported entry: `409 read_only`. Anonymised or ownerless entry: never the caller's own, so `404` on the API (the
  host path answers `anonymised`).
- Entry deleted, anonymised, replaced by an import or moved to another owner between the lookup and the owner's lock:
  re-read under a row lock and checked again (`not_found`, `anonymised`, `read_only`).
- Lock wait or deadlock: `409 unavailable` + `CONFLICT_001` + `Retry-After`, nothing deleted (REQ-RUNTIME-003 rule 6);
  the host entity manager is never cleared, reset or closed.
- Rate limit: 120 deletes per hour per token (`429 rate_limited` + `Retry-After`), counted before the lookup so the
  budget also bounds id probing; the unversioned and v1 paths share it.
- Worker mode: the service and the controller keep no per-request state (FrankenPHP, kernel reset false).

## Requirements

- **FR-DEL-001**: `TimeEntryDeletionService` (public service): `deleteOwn(UserInterface $owner, string $entryId, string
  $via = 'api')` (owner path: other users' entries and unknown ids are `not_found`, the owner's running timer
  `timer_running`) and `delete(UserInterface $actor, TimeEntry $entry, string $via = 'host')` (host path), refusing with
  `TimeEntryDeletionRefusedException` (`not_found`, `timer_running`, `read_only`, `anonymised`, `forbidden`) and
  `PeriodWriteRefusedException` (`WriteKind::Delete`).
- **FR-DEL-002**: `TeamAccessGuard::isDeleteGranted()` and action `TeamAccessGuard::ACTION_DELETE` (`delete`): the edit
  grant, then the access-check events may grant or deny deletion alone; never for imported or ownerless entries.
- **FR-DEL-003**: One unit of the bundle's runner under the owner's write lock: row-locked re-read and re-check, period
  lock read under a shared lock, `DeletableTimeEntryRepositoryInterface::deleteLive()` (Doctrine: one DQL `DELETE` in a
  savepoint of the unit, the entity detached), events after the unit.
- **FR-DEL-004**: `TimeEntryDeletedEvent` (`nowo_time_track.time_entry.deleted`, ids and scalars: entry, owner, actor,
  task, scope, times, seconds, source, when, via); with monitoring configured, `MonitoringSpanDiscardListener` turns it
  into `MonitoringSpanDiscardedEvent` (`entry_deleted`, `[startedAt, endedAt)`). A listener that throws is logged.
- **FR-DEL-005**: `DELETE entries/{id}` (+ v1, route key `entries_delete`, `clients.routes.entries_delete`): scope
  `entries:write`, 120 per hour per token, `Cache-Control: no-store, private`, DELETE only (the `entries_update` route answers the preflight; `INCLUDE_DEPENDENCIES` requires it), answers 204 / 401 / 403
  (`insufficient_scope`, `module_forbidden`, `forbidden`) / 404 / 409 (`timer_running`, `read_only`, `period_locked`,
  `period_submitted`, `unavailable` + `CONFLICT_001`) / 429.

## Success criteria

- 100% line coverage, PHPStan, PHP-CS-Fixer, Rector and route fixtures green; the lock-wait test runs on MySQL,
  MariaDB and PostgreSQL in the "Load readiness" job.
- No BC break: new route, service, event, exception and interface; every new constructor argument is optional and
  trailing; no schema change; no new `ClientApiAuditAction` case (hosts that `match` on it keep working).
