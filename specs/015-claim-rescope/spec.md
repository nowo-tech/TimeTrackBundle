# Feature Specification: Re-scope claimed imported person rows (TimeTrack 2.11.0)

**Feature Branch**: `feat/2.11.0-claim-rescope`  
**Created**: 2026-12-03  
**Status**: Implemented (2.11.0, unreleased)  
**Input**: Beacon request TT-CLAIM-RESCOPE (2026-12-03, needed for Beacon v1.201): with `timesheets.scope_provider` set,
mapping a provider person to a user no longer hands over their imported hours; repro in Beacon
`tests/Functional/TimeTrack/ImportedTaskTimeTest.php`.

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#entries-with-no-user-115), [`docs/SECURITY.md`](../../docs/SECURITY.md),
[`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-2110)

## Gap (2.10)

- A person with no account is imported with `ImportedTimeEntryPerson($ref, $name, $tenant)`: the entry has no owner and
  the host's tenant scope (Beacon: the board's tenant key).
- Once mapped, the host sends `ImportedTimeEntryClaim($user, $ref, $tenant)`. With a scope provider the writer computes
  the claimant's scope as `scopeKeyForTask()` (Beacon: `org-<uuid>` / `user-<id>`), which differs from `$tenant`, so
  `transition()` refused the claim (`Mismatch`), and `move()` refused the row (`$row['scopeKey'] !== $scope`).

## Contract (additive; no BC break)

### FR-CR-001 The rule

A claim re-scopes an entry when, all compared with PHP `===` (byte for byte, never a collation; REQ-SEC-006):

1. re-scoping is on: the bundle wires `ImportedTimeEntryWriter::$rescopeClaimedPeople = true` only with
   `timesheets.scope_mode: provider` and a `scope_provider` id, and the store implements
   `ImportedTimeEntryRescopingOwnerRepositoryInterface` and `UserSerialisedTimeEntryRepositoryInterface`;
2. the entry has no owner, holds exactly the claim's person reference, and is not a deleted user's (`user:<id>`);
3. the stored scope is not null and equals the claim's `scopeKey` — the scope the host itself stored the person's rows
   under at import (same tenant / board) and vouches for again in the claim;
4. the target is the provider's `scopeKeyForTask($claimant, $task, $board)`: not null, usable (`ScopeKeys::isUsable()`),
   different from the stored one, and among `scopesFor($claimant)` (audit HM-M1, on the target).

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
- `moveBetweenUsers()` and `moveToPerson()` never re-scope: their rows have an owner.

### FR-CR-004 Concurrency and worker mode

- Lock order unchanged: owner rows (id order) first, then entries (id order); a move locks entries only.
- No state between calls (REQ-RUNTIME-003); the writer stays `readonly`.

## Open question for the host (Beacon)

- Unmapping (`moveToPerson()`) and remapping (`moveBetweenUsers()`) of rows that a claim re-scoped keep the 2.10 rule:
  the row is in the provider's key, not the board's tenant key, so `moveToPerson($user, new ImportedTimeEntryPerson($ref,
  $name, $tenant))` refuses it, and `moveBetweenUsers()` moves it only when the provider gives the new user the same key.
  A reverse re-scope (user → person) is not part of this feature.
