# Feature Specification: Edit check change kinds and a revision-texts erasure port (TimeTrack 2.6.0)

**Feature Branch**: `feat/2.6.0-edit-kinds-texts-port`  
**Created**: 2026-11-29  
**Status**: Implemented (2.6.0, unreleased)  
**Input**: two host requests of 2026-11-29 — (1) the `edit` access check guards a correction, a void, an unvoid and a
billable change alike, so a host cannot apply its own correction window to client corrections without also refusing the
others; (2) the revision-text erasure is internal, so a host with its own retention job repeats it.

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md), [`docs/CLIENT-API.md`](../../docs/CLIENT-API.md),
[`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-260)

## Contract

### 1. Change kind on the `edit` check

- `Nowo\TimeTrackBundle\Enum\TimeEntryChangeKind`: `correct`, `billable`, `void`, `unvoid`.
- `TimeEntryAccessCheckEvent::getChange(): ?TimeEntryChangeKind` and `TimeEntryIdAccessCheckEvent::getChange()` (null =
  a generic edit check, as before).
- `TimeEntryAccessCheckEvent::setMaxAgeDays(int $days)` / `getMaxAgeDays(): ?int` (same on the ids-only event, which
  starts from the first event's value): for `correct`, the oldest new start allowed (0 to 3650 days).
- `TeamAccessGuard::isEditGranted(UserInterface, TimeEntry, ?TimeEntryChangeKind $change = null): bool`,
  `canEditEntry(..., ?TimeEntryChangeKind $change = null)`, and
  `editGrant(UserInterface, TimeEntry, ?TimeEntryChangeKind $change = null): TimeEntryEditGrant` (`granted`,
  `maxAgeDays`).
- Every bundle write path passes its kind: client API `PATCH entries/{id}` correction (`correct`), billable
  (`billable`, also on the `edit_billable` check), `POST entries/{id}/void|unvoid` (`void` / `unvoid`); host services
  `TimeEntryVoidService` (`void` / `unvoid`), `TimeEntryBillableService` and `ManualEntryService::create(billable:)`
  (`billable`).

### Precedence of the correction age (decision)

1. An explicit `TimeEntryCorrection::$maxAgeDays` (host code calling `TimeEntryOperationsInterface::correct()`) wins:
   that call is the host's own decision and runs no access check.
2. Otherwise, on a path that asks the `edit` check with `correct` (the client API), a window a listener set with
   `setMaxAgeDays()` replaces `manual_entries.max_age_days` — looser or stricter.
3. Otherwise `manual_entries.max_age_days` applies (unchanged default). A listener that only grants or denies keeps it.

The age bounds a new start and, since 2.6.0 (pre-tag audit ZER-TT-L1, affected 2.5.0–2.5.1), the entry's current start
whenever the times, the duration or the allocation change; text-only fixes stay allowed. A listener's window out of
range is clamped (ZER-TT-I3). The events carry the kind, not the channel (ZER-TT-I2).

### 2. `TimeEntryRevisionTextsEraserInterface` (public service)

`erase(list<string> $entryIds): int`, `eraseOwnedBy(string $ownerId): int`, `eraseReasonsBy(string $actorRef): int`,
`eraseActor(string $actorRef): int` — counts of revisions changed. One unit of statements on the bundle's manager per
call (savepoint inside the host's open transaction), batches of 500, nothing flushed, no manager cleared / reset /
closed, byte-for-byte matching, idempotent. The bundle's own erasure and anonymisation run the same code.

## Tests

Guard per kind (both events), client API per kind (correct window from a listener, billable, void, unvoid), host
services per kind, eraser (each method, batching, look-alike refs, invalid refs, transaction).
