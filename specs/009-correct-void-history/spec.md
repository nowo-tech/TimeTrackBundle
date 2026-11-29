# Feature Specification: Corrected and voided entries with history (TimeTrack 2.5.0)

**Feature Branch**: `feat/2.5.0-delete-own-entry` (reworked: tracked time is never deleted)  
**Created**: 2026-11-29  
**Status**: Implemented (2.5.0, unreleased)  
**Input**: Desktop client request UXA-20 ("Discard" of a too-short timer entry), re-scoped by owner decisions of
2026-11-29: the client API never deletes tracked time, not even the user's own; a client may correct and void its own
entries; "a corrected entry must be marked as corrected and be traceable".

**Related docs**: [`docs/CLIENT-API.md`](../../docs/CLIENT-API.md#changes-in-25-correct-void-and-history),
[`docs/USAGE.md`](../../docs/USAGE.md#corrected-and-voided-entries-25), [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md#write-paths),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-250),
[`docs/sql/2.5.0`](../../docs/sql/2.5.0)  
**Code inventory (traceability)**: [`code-inventory.md`](code-inventory.md)

## Gap (2.4.1)

A client could change only the `billable` flag of an entry; host code could correct an entry by id but nothing marked
it as corrected, and the bundle kept no history (hosts wrote their own revisions from the event). An entry a person
wanted to discard could not be taken out of their time without deleting it.

## User scenarios

1. **Discard a too-short timer entry** (P1). `POST timer/stop`, then `POST entries/{id}/void`: the entry is kept, listed
   and exported as voided, and counts in no total; `unvoid` brings it back. Tests: `EntryVoidCorrectClientApiTest`.
2. **Correct an own entry** (P1). `PATCH entries/{id}` with the entry's `version` and new start, end, note or
   description: the entry is marked corrected (`correctedAt`, `correctionCount`), a stale version is refused. Tests:
   `EntryVoidCorrectClientApiTest`, `EntryOperations*Test`.
3. **Trace every change** (P1). One timeline of revisions (corrected, voided, unvoided) per entry with from → to, who,
   when, channel, reason and correlation id, readable on the client API and in the web UI by whoever may see the entry
   or its timesheet (approvers). Tests: `EntryVoidCorrectClientApiTest`, `EntryChangesWebTest`.
4. **Approver sees changed time** (P1). The week grid and the reports page show "Corrected" / "Voided" badges and a
   notice; the snapshot totals count corrected and voided entries. Tests: `EntryChangesWebTest`.
5. **Locked or approved periods** (P1). Corrections and voids there are refused (`period_locked` / `period_submitted`):
   an approval is never re-opened silently. Tests: `EntryVoidCorrectClientApiTest`.

## Decisions

- **Void, never delete** (owner 2026-11-29). The DELETE route of the first draft was removed.
- **Running timer**: `void` / `unvoid` with the id of the caller's running timer answers `409 timer_running` (stop it
  first); a correction answers `404` (a running timer is not an entry).
- **Channel** by path: client API = the token's client type (`desktop`, `extension`; `api` for any other client); the
  host passes `web`, `mcp`, `cli` (default of `TimeEntryCorrection` and `TimeEntryVoidService` host methods: `web`).
- **Voids and unvoids share the revision timeline** with corrections; a void does not raise `correction_count` (its own
  marks are `voided_at`, `voided_by`, `void_reason`).
- **A voided entry is not corrected** (`409 voided`): unvoid first, so a revision never edits time that does not count.
- **Unvoid re-checks the overlap** (`409 overlap`), because a voided entry no longer takes its span.
- **Erasure** keeps the revisions; it clears the actor and the `voided_by` / `corrected_by` marks and, in both modes
  and in every anonymisation of entries, the texts the revisions copied (`note` / `description` → `{"erased": true}`,
  `reason` and `void_reason` NULL) — audit ZEL-TT-M2.
- **Pre-tag audit ZEL** (2026-11-29): client corrections ask the host's `edit` check (M1); `client_api.corrections.enabled`
  (default true, L2); the history page masks like the week grid (L1); `GET entries/{id}/revisions` own entries only
  (L3); the art. 15 export keyed on the entry owner (L4); a `seq` collision is `CONFLICT_001` (I2).
- **Hash**: the timesheet hash row of a voided entry gets a `"voided"` element; rows of never-voided entries are
  unchanged, so earlier hashes stay valid.

## Edge cases

- Lock wait or deadlock: `409 unavailable` + `CONFLICT_001` + `Retry-After`, nothing written (no mark, no revision).
- Entry deleted, replaced by an import, anonymised or moved to another owner between the lookup and the owner's lock:
  re-read under a row lock (`not_found`, `read_only`).
- A note or description over 500 characters in a change set is given as `{"length": N}`.
- Worker mode: the services keep no state; the correlation id is asked of its provider on every call.

## Requirements

- **FR-CV-001**: Entry columns `voided_at`, `voided_by`, `void_reason`, `corrected_at`, `corrected_by`,
  `correction_count`; table `time_track_entry_revisions` (append-only; `entry_id` `ON DELETE CASCADE`; unique
  `(entry_id, seq)`); reference migrations for MySQL, MariaDB, PostgreSQL, SQLite (up and down) and a demo migration.
- **FR-CV-002**: `TimeEntryVoidService` (public): `voidOwn()`, `unvoidOwn()` (client API), `void()`, `unvoid()`
  (host), refusals `TimeEntryVoidRefusedException`, period lock `WriteKind::Edit`, one unit under the owner's lock.
- **FR-CV-003**: `TimeEntryOperationsInterface::correct()` marks the entry and appends a revision in the same unit;
  `TimeEntryCorrection::withDescription()`, `by()`, `cleanReason()`; `TimeEntryCorrectionException::VOIDED`.
- **FR-CV-004**: Events: `TimeEntryCorrectedEvent` (+ ChangeSet, actor, channel, reason, correlation id),
  `TimeEntryVoidedEvent`, `TimeEntryUnvoidedEvent`; with monitoring, `MonitoringSpanDiscardedEvent` `entry_voided`, and
  no evidence for a voided entry.
- **FR-CV-005**: Totals exclude voided entries: timesheet snapshot, week grid, worked time / balance, task effort, read
  port `totalSeconds()` / `totals()`, overlap check, backdate clamp; lists and exports keep them with their state.
- **FR-CV-006**: Client API: `PATCH entries/{id}` corrections, `POST entries/{id}/void` / `unvoid`, `GET
  entries/{id}/revisions`; entry fields `voided`, `voidedAt`, `voidReason`, `corrected`, `correctedAt`,
  `correctionCount`, `version`.
- **FR-CV-007**: Web UI: badges on the reports page and the week grid (`history_url` option, approver notice) and the
  history page `nowo_time_track_entry_history`; `TimeEntryHistory` for whoever may see the entry or its timesheet.
- **FR-CV-008**: Personal data: erasure clears revision actors (`revisionActorsErased`); export section
  `entryRevisions`.
- **FR-CV-009**: `nowo-tech/correlation-contract` ^0.1, option `correlation_id_provider`.
- **FR-CV-010** (audit ZEL): `client_api.corrections.enabled`; the edit grant on client corrections; revision texts erased
  with the entry's (`Doctrine\RevisionTexts`, `revisionTextsErased`); history masks; own-entry history on the client API.

## Success criteria

- 100% line coverage, PHPStan, PHP-CS-Fixer, Rector, Igor, translations (7 locales), route fixtures; the functional
  suite (totals excluding voided entries) and the lock-wait test run on MySQL, MariaDB and PostgreSQL in CI.
- No BC break: additive columns and table, new optional trailing constructor arguments and event properties, no new
  `ClientApiAuditAction` case.
