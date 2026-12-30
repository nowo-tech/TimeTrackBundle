# Feature Specification: Re-scope claimed imported person rows (TimeTrack 2.11.0)

**Feature Branch**: `feat/2.11.0-claim-rescope`  
**Created**: 2026-12-03  
**Status**: Implemented (2.11.0, unreleased; FR-CR-005 per the host application D1)  
**Input**: host application request TT-CLAIM-RESCOPE (2026-12-03, needed for the host application v1.201): with `timesheets.scope_provider` set,
mapping a provider person to a user no longer hands over their imported hours; repro in the host application
`tests/Functional/TimeTrack/ImportedTaskTimeTest.php`.

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#entries-with-no-user-115), [`docs/SECURITY.md`](../../docs/SECURITY.md),
[`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-2110)

## Gap (2.10)

- A person with no account is imported with `ImportedTimeEntryPerson($ref, $name, $tenant)`: the entry has no owner and
  the host's tenant scope (the host application: the board's tenant key).
- Once mapped, the host sends `ImportedTimeEntryClaim($user, $ref, $tenant)`. With a scope provider the writer computes
  the claimant's scope as `scopeKeyForTask()` (the host application: `org-<uuid>` / `user-<id>`), which differs from `$tenant`, so
  `transition()` refused the claim (`Mismatch`), and `move()` refused the row (`$row['scopeKey'] !== $scope`).

## Contract (additive; no BC break)

### FR-CR-001 The rule

A claim re-scopes an entry when, all compared with PHP `===` (byte for byte, never a collation; REQ-SEC-006):

1. re-scoping is on: the bundle wires `ImportedTimeEntryWriter::$rescopeClaimedPeople = true` only with
   `timesheets.scope_mode: provider`, a `scope_provider` id and `imports.claim_rescope: true` (default), and the store implements
   `ImportedTimeEntryRescopingOwnerRepositoryInterface` and `UserSerialisedTimeEntryRepositoryInterface`;
2. the entry has no owner, holds exactly the claim's person reference, and is not a deleted user's (`user:<id>`);
3. the stored scope is not null and equals the claim's `scopeKey` — the scope the host itself stored the person's rows
   under at import (same tenant / board) and vouches for again in the claim;
4. the target is the provider's `scopeKeyForTask($claimant, $task, $board)`: not null, usable (`ScopeKeys::isUsable()`),
   different from the stored one, and among `scopesFor($claimant)` (audit HM-M1, on the target);
5. (audit ZHZ-M1, the host application D4, fail closed) the target is in the host's allowed targets: `moveToUser()`'s
   `$allowedTargetScopes`, else `ImportedTimeEntryClaim::$allowedTargetScopes`; null or empty = never. The provider may
   key a claimant outside the board's tenant to a personal fallback: only the host knows which targets are allowed;
6. (audit ZHZ-M1) when the provider's lookup (`TimesheetScopeLookupInterface`) knows the stored scope as a real scope,
   it is also among `scopesFor($claimant)` (the 2.10 rule). A bare import key, unknown to the lookup, relies on rule 3.

Host contract: the claim's `scopeKey` authorises moving what is stored under it; the host claims or maps only for users
entitled to that board's tenant and allows only the targets they are entitled to (the host application: `org-<uuid>` for active
members with project access; a personal project's `user-<claimant>` for project members only; otherwise none).

Why the target is the provider's: `planAndSave()` and `move()` use the claim's scope only when the provider answers
null, and then it equals the stored scope (rule 3), so the re-scope branch is reached only with a provider answer.

Every other entry keeps the 2.10 rule (`Mismatch` / `refusedScope`): another user's, another stored scope (case and
space variants included), no scope on the entry or the claim, another reference, a deleted user's, a target outside the
claimant's tenants, an unusable key.

### FR-CR-002 Upsert path

- `transition()` answers `rescope` when FR-CR-001 holds. `lockRescopes()` then locks those entries
  (`findForClaim()`: `SELECT … FOR UPDATE` with the refresh hint, null when gone) in id order inside the owners' unit
  and judges them again on what the lock read: a competing claim, move or removal committed in between is seen
  (`Mismatch`, a plain claim, frozen, or — gone — created for the claimant).
- With re-scoping on, a batch containing a claim runs under the claimants' owner locks also with timesheets off.
- Period lock: the stored entry in its stored scope (`isEntryLocked()`), the claimant in the target scope
  (`isLocked($user, $scopeKey)`): locked or submitted → `Locked`, nothing changed.
- `TimeEntryImportedEvent::getPreviousScopeKey()`: the import scope when the claim re-scoped the entry, else null.

### FR-CR-003 `moveToUser()` path

- A person's row (`$fromUserId` null) to a user, FR-CR-001 per row; `isMoveLocked()` reads the source in its stored
  scope and the new user in the target scope; re-scoped rows are written by
  `applyOwnerClaimRescoped($ids, $ref, $user, $fromScope, $toScope)` per target scope (the statement also requires no
  owner, the reference and the old scope). `ImportedTimeEntryMoveResult::$rescoped` (included in `moved`),
  `TimeEntriesMovedEvent::getRescopedCount()`, log context `rescoped`.
- `moveBetweenUsers()` never re-scopes; `moveToPerson()` only by FR-CR-005.

### FR-CR-004 Concurrency and worker mode

- Lock order unchanged: owner rows (id order) first, then entries (id order); a move locks entries only.
- No state between calls (REQ-RUNTIME-003); the writer stays `readonly`.

### FR-CR-005 Release re-scope on `moveToPerson()` (the host application decision D1, 2026-12-03)

Symmetric to FR-CR-001, so an unmapped person's rows are not left listable under the former user's key (an ownerless
row's scope is who may list it). A row moves from its stored scope to the person's when all hold (PHP `===`):

1. re-scoping is on (same wiring and store capability as FR-CR-001);
2. the row is owned by exactly `$from` (the store's locked read, the owner compared again in PHP);
3. the stored scope is not null, usable, equals the provider's `scopeKeyForTask($from, $task, $board)` and is among
   `scopesFor($from)` (audit ZHZ);
4. the target is the `ImportedTimeEntryPerson::$scopeKey` the host passes: not null, usable, different from the stored
   one, and unknown to the provider's lookup (`scope($target) === null`; without the lookup, no release re-scope), so a
   release only returns to a bare import key, never into another real tenant. **The host vouches that it is that
   board's import key**, as for any person row it imports (SECURITY).

- Locks: the move's transaction and its primary-key row locks (`FOR UPDATE`, owner checked again), as every move.
- Period lock: the former user in the stored scope; in the target scope the guard's rule for the person's row it
  becomes (a person has no timesheet, so it never keeps the row) (`keptLocked`).
- Write: `applyOwnerReleaseRescoped($ids, $fromUserId, $ref, $name, $fromScope, $toScope)`, guarded by that owner, no
  person reference and the old scope. Counted in `moved` and `rescoped`, listed in `rescopedScopes`.
- Everything else keeps the 2.10 rule (`refusedScope`).

### FR-CR-006 Only two transitions rewrite a scope

FR-CR-001/002/003 (claim) and FR-CR-005 (release). Every other path still leaves `scope_key` as it is (upsert of a
user's or person's row in its own scope, `moveBetweenUsers()`, removals, voids).

## Decisions (the host application, 2026-12-03)

- D1: the reverse re-scope (FR-CR-005), in 2.11.0.
- D2: a deleted user's (`user:<id>`) row is never re-scoped.
- D3: a row gone between the read and the lock is created for the claimant (period lock on the target scope); the host
  stops sending rows for erased people (audit ZHZ-I1).
- D4: (i) fail closed — `allowedTargetScopes` on the claim and on `moveToUser()`, null or empty = no re-scope.

## Audit ZHZ (pre-tag, on c5ca8ff) folded in

- ZHZ-M1: rules 5 and 6 of FR-CR-001; SECURITY no longer claims "no cross-tenant path".
- ZHZ-L1: `imports.claim_rescope` (default true, false = 2.10); UPGRADING states the claim `scopeKey`'s authorization meaning.
- ZHZ-L2: `rescopedScopes` (previous, new, count) on the move result and event, both directions.
- ZHZ-L3: CONCURRENCY residual (upsert claim vs `moveToUser()` deadlock pair; the move replays, the upsert answers 409).
- ZHZ-I1: USAGE / UPGRADING: stop sending rows for erased people.
