# Concurrency

How TimeTrackBundle stays correct when the same data is written at the same time (nowo-tech REQ-RUNTIME-003): the
write paths, the conflict answer and its codes, the host options and the residual risks. The mechanics (the bundle's
runner, the lock order, what happens to your entity manager, the races fixed in each release) are in
[HIGH-LOAD](HIGH-LOAD.md).

## Table of contents

- [Write paths](#write-paths)
- [Conflict codes](#conflict-codes)
- [What is not a conflict](#what-is-not-a-conflict)
- [Host options](#host-options)
- [Workers and entity managers](#workers-and-entity-managers)
- [Tests and CI](#tests-and-ci)
- [Residual risks](#residual-risks)

## Write paths

Every transaction below is a unit of the bundle's runner (`nowo_time_track.transaction_runner`, built on
nowo-tech/transaction-doctrine ^1.6): one attempt for an HTTP write, replayed up to three attempts in all (outermost
transaction only) for background batches. "Owner lock" is `SELECT … FOR UPDATE` on the account's user row, always the
first lock of a unit ([One lock order](HIGH-LOAD.md#one-lock-order)).

| Path | Transaction | Concurrency control | Conflict answer |
| --- | --- | --- | --- |
| Timer start, stop, switch, discard, note (web, desktop, extension, `HostTimerApi`; since 1.36.0 also without a task) | One unit under the owner lock (stop and note also lock the timer row) | Owner lock; the running-timer slot re-checked under it; unique `user_id` plus savepoint insert as the last resort | 409 + `CONFLICT_001` + `Retry-After`. A lost start is the domain answer `timer_running` (`ActiveTimerConflictException`, 409, its own error key) |
| Manual entries, entry edit and delete, `POST entries` with `Idempotency-Key` | One unit under the owner lock; the idempotent answer is stored inside it | Owner lock; stored 201 replayed only when its entry is committed | 409 + `CONFLICT_001`; a retry with the key replays the stored answer |
| Timesheet first view, submit, withdraw, approve, reject, reopen, lock, auto-lock | One unit under the owner lock, then the timesheet row lock, read again | Owner lock, row lock, entries hashed only after both; unique period row plus catch | 409 + `CONFLICT_001`; a decision another request committed meanwhile is the domain answer `invalid_transition` |
| `edit_blocked` audit row of a refused write (`timesheets.audit_blocked_edits`) | Its own unit (a savepoint inside the caller's), since 1.31.0 | Timesheet row lock, last row and head read again under it, at most one row per timesheet per minute | The caller's own refusal (`period_locked` / `period_submitted`) stays the answer; a lock wait is 409 + `CONFLICT_001` |
| Balance ledger lines (working time) | One unit under the owner lock | Owner lock; the chain head read under it; unique (owner, scope, previous hash) plus catch | 409 + `CONFLICT_001`; a chain fork the unique key refused is the domain refusal `conflict` |
| Imports (`ImportedTimeEntryWriter::upsertMany()` and `upsert*()`) | One unit under the write lock of every owner of the batch, in id order, when `timesheets` is on (since 1.31.0); a single unit otherwise | Owner locks; stored rows and period locks read under them; new rows in savepoints; unique external identity, the batch read again once | 409 + `CONFLICT_001`. Rows of a person with no account take no owner lock (see [Residual risks](#residual-risks)) |
| Imported entry moves between owners and people (`moveTo*()`, `moveBetweenUsers()`) | One transaction for the whole move, replayed after a lock conflict; entries locked by primary key in id order | Ordered row locks; period locks read with `FOR SHARE` | 409 + `CONFLICT_001` (the whole move rolled back) |
| Claim and release re-scope (2.11.0, provider mode: `upsert*()` with a claim, `moveToUser()`, `moveToPerson()`) | Upsert: the claimants' owner locks (also with timesheets off), then each re-scoped entry `SELECT … FOR UPDATE` in id order and judged again; move: the move's transaction and its row locks | Owner rows first, then entries (the documented order; a move locks entries only); the period lock read in the target scope (a release: the former user's lock in both scopes); the bulk updates also require the old owner (none, or the user), the reference and the old scope | A competing claim, move or removal committed before the lock is seen (`Mismatch`, or created when gone). **MariaDB 11.6.2+ with `innodb_snapshot_isolation=ON` (the 11.8 LTS default):** the plan's plain read fixes the unit's read view, so the entry's `FOR UPDATE` meets the competing change committed since and fails with error 1020; since 2.12.2 (audit ZNJ-v-I4) outside a host transaction the whole batch is replayed (up to 3 attempts in all, `ImportedTimeEntryWriter::TRANSIENT_ATTEMPTS`, jittered pause, a fresh read view each time), which gives the outcome above; inside the host's transaction the failure is rethrown (nothing of the batch committed). Every `upsert*()` batch is replayed the same way after any transient failure. A lock wait: 409 + `CONFLICT_001` once the attempts are used up |
| Task time moves (`TaskTimeMover::moveTasks()`) | One unit per batch of entries (and one statement for the timers of a chunk), replayed after a lock conflict | Entries locked by primary key in id order; moves are idempotent | 409 + `CONFLICT_001` when nothing was moved yet; **`CONFLICT_002`** (a committed `ConcurrencyConflict`) when an earlier batch is saved: run the move again to finish |
| Device flow (approve, deny), screenshot intents, acknowledgements | One unit; the request row (or the owner lock) is locked and read again | Row lock; unique key plus savepoint insert (the first record is kept) | 409 + `CONFLICT_001`; a second intent for one slot is the domain answer `duplicate` (409, its own key) |
| Device flow grant check (2.4.0, client capabilities) | The units above: the approval asks the host's capabilities provider **inside** the request's row lock and, refused, denies the request in the same unit (nothing minted); the exchange asks again before `markConsumed`, and a refusal consumes the request and hands the credential minted at approval to `OrphanedCredentialRevokerInterface` (the 2.2.1 path) | Row lock on approval; single-use exchange. A permission lost between the page and the submit, or between the approval and the exchange, issues no token (audit ZDB-L2) | 409 + `CONFLICT_001` on a lock wait; the refusals are the domain answers (`device.not_granted` page, `access_denied` at `device/token`) |
| Device flow of a scope family (2.2.0: `device/code` with a family and a device key, approval, exchange) | The same units as above: the family, scopes and device key are written with the request row and copied to the token in the single-use exchange (`markConsumed`) | Row lock on approval (a second approval issues no second credential); the exchange stays single use; tokens of one device in different families are independent rows (no shared row, so no lost update between them) | 409 + `CONFLICT_001` as above |
| Calendar suggestions accepted as entries (`entries` with `Idempotency-Key` too) | One transaction per occurrence under the owner lock; the suggestion is read again, the entry and the accepted status commit together | Owner lock; a concurrent accept or dismiss wins | 409 + `CONFLICT_001`; the loser's outcome is `not_found` |
| Personal-data erasure (`TimeTrackPersonalDataInterface::erase()`, 1.35.0) | One statement-only unit (a savepoint inside the host's transaction): the running-timer check, the deletes and the entry pass commit together; no entity manager is flushed | The deletes read and lock the owner's rows (`FOR UPDATE`, id order), check the owner byte for byte and delete by id in batches; the free-text pass locks the owner's entries by primary key in id order, batch by batch, and writes only rows still owned and not anonymised; since 2.2.1 the device requests linked to the user's token (`link_owner_id`) are read, locked and deleted the same way; the anonymise pass reuses the former-person statements and takes no row lock (rows read unlocked, then one `UPDATE` by id per row: a concurrent change to such a row is overwritten by the anonymisation, which is the intended outcome); idempotent | `TransientStorageFailure` with nothing committed (409 + `CONFLICT_001` on a bundle route): replay. A running timer is the domain refusal `timer_running`; a timer started by another request after the check is not seen, so a host blocks the account (or signs it out) before it erases |
| Sign out everywhere (`ClientTokenRevoker::revokeAllForUser()`, 1.35.0) | One statement-only unit; since 2.14.0 replayed up to 3 times in all outside the caller's transaction (`TimeTrackTransactionRunner::runRetrying()`) | The user's tokens read and locked by owner (`FOR UPDATE`), checked byte for byte, deleted by id; idempotent. Since 2.14.0 the locking read and the deletion are repeated until the read returns nothing: on PostgreSQL READ COMMITTED the read that waited for a row (a session locked by a poll that writes a new token) returned the rows of its own snapshot, so up to 2.13.0 that new token stayed valid. At most `DoctrineOrmClientTokenRepository::REMOVE_PASSES` passes, then a transient failure | `TransientStorageFailure`, nothing committed; retry |
| Desktop update credential issue and device revocation (2.12.0, `DesktopUpdateCredentials`) | One unit of the token store (a savepoint inside the host's transaction) | Issue: the new session's row locked first (`SELECT … FOR UPDATE`; a session revoked meanwhile gets no credential), then the device's rows (`lockDeviceSessions()`, the device cascade's order), the device's previous credentials and the presented one deleted by id, the person's oldest beyond `max_per_user` (a plain read, deleted by id: two concurrent sign-ins of two devices may briefly leave one more) deleted, the new one inserted. Same lock order as the device cascade (time row, then device rows). Device revocation without the device cascade (`DesktopUpdateCredentials::endSession()`, audits ZNE-L3 / ZNE-v-L1): one unit, the time session row locked, then the device's rows, the update credentials and the session deleted, so an issue racing it finds the session gone. A device cascade that locks the device after the issue committed sees and deletes the new credential | Issue: nothing committed, the sign-in answered without the field (audit ZNE-I1; the next sign-in issues one). Inside the caller's open transaction the failure is rethrown (ZNE-v-I2). Device revocation: `TransientStorageFailure` with nothing committed (409 + `CONFLICT_001` on a bundle route), retry: the time session is still there |
| Credential revocation (`ClientTokenRevoker::revokeByCredential()`, the credential's own tokens; 2.12.1, audit ZNE-v2-I1) | One unit of the token store when it implements `LockingCredentialClientTokenRepositoryInterface` (a savepoint inside the host's transaction) | The credential's `time` session rows locked first (`lockRowById()`, in id order: the lock a desktop update credential issue holds, the order of `issueFor()` / `endSession()` / the device cascade), then `DELETE … WHERE credential_id = ?`, then the credential's rows read again with a locking read and deleted by id. An issue holding a session row lock: the revocation waits, then its delete (a new statement: on PostgreSQL READ COMMITTED a new snapshot, on InnoDB a current read) sees the update credential it committed; the read again covers a session committed between the first read and the delete (PostgreSQL re-checks only the rows of a statement's snapshot). The revocation first: the issue finds the session gone and mints nothing (up to 2.12.0 a single `DELETE` left that credential on PostgreSQL and could deadlock on InnoDB). A store without the capability keeps the single statement. **MariaDB 11.6.2+ with `innodb_snapshot_isolation=ON` (the 11.8 LTS default):** the unit's first plain read fixes its read view, so after waiting for an issue the delete meets the update credential committed since and fails with error 1020; outside the caller's transaction the unit is replayed (up to 3 attempts in all, jittered backoff, a fresh read view each time; audit ZNJ-L1), inside it the failure is rethrown (as ZHT-1 (b)). The plain read is not a locking read on purpose: a locking read of the credential would lock its update rows before the session row and invert the issue's order. Two retry-safe deadlocks remain, both covered by the replay: two time sessions of one credential on one device key (the revocation holds the lower id and waits on the other, the issue holds its session and waits on the lower id through the device read; audit ZNJ-I1, only with a host issuer that reuses one credential id for device-flow sign-ins of one device), and two revocations of one credential when a new time session with a lower id commits between their reads (audit ZNJ-I2). With the device cascade on, this unit also runs after the cascade (the rows are gone or already locked: redundant, harmless; audit ZNJ-I3) | `TransientStorageFailure`, nothing committed: replayed first outside the caller's transaction; otherwise retry |
| Entry void / unvoid (`TimeEntryVoidService`, client API `POST entries/{id}/void` / `unvoid`, 2.5.0) | One unit under the owner lock (a savepoint inside the host's transaction) | Owner lock, then the entry read again `FOR UPDATE` and checked again (owner byte for byte, live); the void state compared under the lock (a second void is `already_voided`); the period lock and, on unvoid, the overlap read under a shared lock; the mark and the revision row (next `seq` read under the lock, unique `(entry_id, seq)`) written together | 409 + `CONFLICT_001` + `Retry-After` on a lock wait, nothing written |
| Entry correction by id (`TimeEntryOperationsInterface::correct()`, 1.40.0; since 2.5.0 the corrected mark and the revision row in the same unit) | One unit under the owner lock (a savepoint inside the host's transaction) | Owner lock, then the entry read again `FOR UPDATE` and compared byte for byte (owner, id) and with the caller's version (`TimeEntryRecord::version()`: optimistic check); period lock of the old and the new start and the overlap check read under the locks (since 1.40.1 with a shared lock, see [Residual risks](#residual-risks)) | A changed version is the domain answer `conflict` (409, nothing written: read again); a lock wait is `TransientStorageFailure` / 409 + `CONFLICT_001` |
| Manual entry by owner id (`TimeEntryOperationsInterface::createManual()`, 1.40.0) | The unit of manual entries (owner lock); with `user_mapping: id` the host-user row of a new owner is inserted first (savepoint, a concurrent insert of the same row tolerated) | As manual entries | As manual entries |
| Client session by ids (`ClientSessionRevokerInterface::revokeSession()`, 1.40.0) | One statement | The `DELETE` by id: of two concurrent calls one revokes, the other answers `NotFound`; idempotent | `TransientStorageFailure`, nothing committed |
| Retention purge, console commands | Statement-only units in batches | Idempotent batches | Console error: run it again |
| Sliding client-token expiry (2.7.0, opt-in `clients.session_sliding`; every 5-minute touch of an accepted request) | One conditional statement, no transaction of its own | `UPDATE … SET expires_at = :new WHERE id = ? AND expires_at > :now AND expires_at < :new`: parallel requests never move it backwards, an expired or deleted (revoked) token is never touched; nothing is kept between requests (worker mode) | None: a lost race leaves the later expiry |
| Multi-family device approval and per-family exchange (2.7.0) | One unit under the request's row lock (`SELECT … FOR UPDATE`), read again | Approval refused unless still pending; each family's state (`approved` → `issued` / `closed`) moves under the lock, so two parallel polls of one family mint one token; since 2.7.1 the expiry is checked again under the lock (an expired family mints nothing) | The loser of a race answers `expired_token` (family already fetched) or the request's current state |
| Token of a request that a device linked (2.13.0, audit ZOD-L1; `device/token`, one or several families) | One unit: the request's row (locked, or consumed by its conditional update), then one live session of the linking device (`SELECT … FOR UPDATE` by id, its `time` session first), then the new token. Until 2.12 the token was inserted after the unit | The device cascade locks the same `time` row first and never locks a request, so the order request → session cannot deadlock with it. A revocation before the lock leaves no session: nothing is issued, the request goes and its credentials are revoked. A revocation behind it waits, then sees and ends the new token. `approve()` checks the device with a plain read only, since the token is decided here. **Residual:** with two `time` sessions of one device (see ZHS-3 below) only one is locked; the other one keeps the device alive, and a revocation through the other one does not wait at its first lock. It waits in its device-scoped read, at the session the poll locked. On PostgreSQL READ COMMITTED that read returns the rows of its own snapshot, without the token the poll committed meanwhile: up to 2.13.0 the device ended and that token stayed valid Since 2.14.0 the cascade reads and deletes again until no new session turns up, so it ends that token too. On MySQL / MariaDB the same race can end the revocation with a deadlock instead (`TransientStorageFailure`, nothing deleted, retry). On MariaDB 11.6.2+ (`innodb_snapshot_isolation=ON`) the session's lock that waited for a revocation fails with error 1020 (the plain read of the device's sessions opened the read view); outside the caller's transaction the poll is replayed once from the start in a fresh transaction, which finds the device ended | `expired_token`; a lock wait or deadlock: replayed once outside the caller's transaction (`POLL_ATTEMPTS`), then `409` + `CONFLICT_001`, nothing committed, the request stays approved and the next poll can succeed |
| Expiry of a device request (2.7.1, audits ZGC-L1, ZGC-L2: `device/token` after the expiry, `purgeExpired()` from `device/code` and the purge command) | One unit per expired request: locked (`SELECT … FOR UPDATE`) and read again, removed, committed; the credentials it still holds (approved, never fetched) are revoked **after** the commit. The purge reads the ids of the expired approved requests (scalars, in batches of 500 until none is left), then one unit each; its final `DELETE` keeps approved rows. The single-family exchange's `markConsumed()` is conditional on `expires_at > :now` | Row lock, whoever locks first wins: an exchange before leaves the family `issued` (not revoked) or the request `consumed`; an exchange after finds the row gone (`expired_token`); an approval that commits while the `DELETE` waits is re-checked by the database and kept for the next purge; a second expiry of the same request finds it gone (one revocation, one audit) | `expired_token` for the device; a lock wait in the purge is 409 + `CONFLICT_001` on `device/code` (nothing committed for that request) |
| Device token exchange (2.9.0, `POST device/exchange`) | One unit under the time token's row lock (`SELECT … FOR UPDATE`), read again (expiry, hash); inside it the replay claim, the deletion of the device's previous family tokens and the new credential + token per family | One exchange per token per `replay_window_seconds`: the claim is taken under the row lock, so of two parallel calls one mints and the other answers `409 exchange_in_progress`; rotation deletes by id only rows of the same owner and device key. The rotation's read of the device's sessions stays a plain read (2.10.0 decision): every exchange of the same time session holds that time token's row lock first, so no other exchange of that time session inserts into the device meanwhile, and a locking read there would take gap locks the exchange's own inserts then wait on (two exchanges of two devices could deadlock); a token it misses (a caller's older snapshot) is not rotated but still belongs to the device and ends with it. **Residual (audit ZHS-3):** two time sessions linked to one device (a second sign-in with the same device key) lock different time rows, so their exchanges do not serialise and each may keep its own token of a family (one owner, one device; both end with the device's cascade). **What a family lets the exchange give (2.13.0)** is read from the registry and applied to the request before the lock and again under it, right after the replay claim (audit ZOD-L2: a call that waited obeys the setting of now), so parallel calls never add up to more scopes than one may get; in a limited family the rotation skips, under the same lock, the sessions that hold more than the exchange gives (an approved token committed meanwhile is either not read or skipped) | A lock wait / deadlock: `409` + `CONFLICT_001`, nothing committed, credentials minted inside the failed unit revoked best effort; retry after the window |
| Device cascade (2.9.0, sign-out / revocation of a device's time session, or `revokeByCredential()` of its time credential, with the exchange on) | One unit (audit ZHK-L1): the time token's row locked first (`SELECT … FOR UPDATE` by id, expired rows included); since 2.10.0 (audit ZHP-L1) the device's sessions are then read with a **device-scoped locking read** (`device_key = ? AND user_id = ?` through the index `time_track_client_tokens_device_idx`, in id order, plus the token whose id is the device key by primary key; scalars only, owner and device key compared again byte for byte) and deleted by id, the time session last; since 2.14.0 the locking read and the deletion are repeated until the read returns no new session (a store without locking reads is read once; at most `DeviceSessionCascade::MAX_PASSES` passes, then a transient failure). The same repeated read ends a device's desktop update credentials (`DesktopUpdateCredentials::revokeForDevice()` / `endSession()`) | The same row lock as the exchange: a cascade waits for an exchange in flight and then sees the tokens it committed; an exchange behind the cascade finds the time token gone (401). On InnoDB (MySQL / MariaDB REPEATABLE READ, MariaDB `innodb_snapshot_isolation=OFF`) and on PostgreSQL READ COMMITTED the locking read sees the latest committed rows whatever the caller's snapshot (see [Residual risks](#residual-risks) for PostgreSQL REPEATABLE READ / SERIALIZABLE and MariaDB snapshot isolation), so `revokeById()` / `revokeSession()` / `revokeByCredential()` called inside a host transaction that has already read (MySQL / MariaDB REPEATABLE READ) still end the family tokens an exchange committed (2.9.0: a plain read from the host's snapshot could miss them). `revokeByCredential()` finds the credential's time sessions first: since 2.10.1 (audit ZHS-1) with a **credential-scoped locking read** (`credential_id = ?` through `time_track_client_tokens_credential_idx`, in id order, scalars only, in its own unit), so a time session issued after the host's snapshot is found and its device ended too (2.10.0: a plain read missed it, its family tokens survived; the time token itself was still deleted). Only that device's rows are locked, so two cascades of two devices of one owner never wait on each other. Lock order: the time row, then the device's rows (for `revokeByCredential()`: the credential's rows — its time rows — then, per time session, that time row again and its device's rows). A second revocation finds nothing. A host transaction rolled back after the cascade (audit ZHP-I2) brings the token rows back, but the cascade already asked the host to revoke their non-time credentials, so those tokens answer `401` (the credential state check) | A lock wait / deadlock: `TransientStorageFailure` (409 + `CONFLICT_001` through the controller), nothing deleted; the sign-out or revocation may be retried |
| Void / restore of imported entries (2.9.0, `imports.voidable`; one entry or in bulk) | One entry: the owner's lock (`inUserTransaction`) or, ownerless, one unit of the runner, the row `FOR UPDATE` and read again. Bulk: one unit per batch, ids read by keyset (no lock), then the rows locked by primary key in id order and read again | The target state and the criteria are checked again on the locked row: of two parallel voids one changes the entry (one revision), the other counts it as already voided; locks in id order (no deadlock between two batches) | A lock wait: `TransientStorageFailure`, nothing of the batch written; retry with the same cursor |
| Import removal vs a void (2.9.0) | The removal deletes a row it read not voided only `WHERE voided_at IS NULL` | A void committed between the read and the `DELETE` wins: the row stays, counted as kept | None |

**Subjects and activity types (2.1.0, host application spec 256).** No new lock: the timer writes keep the order owner → timer →
entries, and the host providers (`canLog`, `describe`, activity types) are asked **before** the owner's lock, so a slow
provider never holds the bundle's rows.

| Race | Outcome |
| --- | --- |
| Double stop (two devices, task or task + subject) | Only the call that deletes the timer row records the entry (`removeIfPresent`); the loser gets `404 no_active_timer`. With different subjects the winner's allocation is stored; the loser re-reads the entry and may `correct()` it with its version |
| Stop without allocation vs stop with a subject (`require_allocation`) | The refusal is decided inside the unit on the re-read timer and thrown before the delete commits: the unit rolls back, the timer stays for the other call. Whichever unit locks first wins; neither loses time |
| Stop vs `timer/allocate` | Both take the owner lock. Allocate first: the stop's re-read timer carries the subject. Stop first: allocate finds no timer (`404`); the client corrects the entry by version |
| Allocate on a task timer vs switch | Allocate first: the switch's stop records the subject on the old entry. Switch first: the allocation is checked again for the new timer and lands on it (the running one) (`AllocationRaceTest`) |
| Allocate vs allocate | Serialised by the owner lock; last write wins (a running timer has no version); one `TimerAllocatedEvent` each (`AllocationRaceTest`) |
| Task access revoked while a task + subject timer runs | The stop records the entry (time is never lost); a write that changes the subject (stop patch, allocate) checks the task access again first (`task_forbidden`) |
| Correct vs correct on the allocation | `expectedVersion` checked under the row lock; the version covers subject and activity type: the second gets `conflict`, never an overwrite |
| Correct vs the host back-fill `UPDATE` | The back-fill changes the version: the correction gets `conflict`; the back-fill only touches rows without a subject, so re-running it is safe |
| Permission revoked / activity type retired between check and write | Accepted window (as for tasks): the write lands; the next write that changes the subject checks again |
| Lock wait / deadlock | `TransientStorageFailure` / `CONFLICT_001`, nothing committed |

Side effects (timer, entry, timesheet, ledger and import events, a revocation) run after the bundle's unit: after the
commit when the bundle opened the transaction, before the host's commit when the host opened it.

**Writes by id and the host's transaction (1.40.0).** The id-based writes (`correct()`, `createManual()`,
`revokeSession()`) and the personal-data erasure (`erase()`, 1.35.0) never open a connection or manager of their own:
they run on the bundle's manager (private or shared), which shares the connection of `database.entity_manager`. Without
an open transaction each is its own unit and is committed when the call returns. Inside a transaction the host opened on
that connection each is a savepoint of it: **the GDPR paths (art. 16 correction, art. 17 erasure) join the host
transaction**, so the host's own revision, audit or erasure-log rows commit or roll back together with the bundle's
change; a rollback of the host undoes the bundle's write (with the private manager its identity map is replaced, DBAL 4
at once, DBAL 3 at the next boundary). A lock conflict inside the host's transaction rolls back to the bundle's savepoint
and surfaces as `TransientStorageFailure`; the host rolls back and retries its whole unit. The read
ports of 1.35.0 (`Query\*`) take no lock and write nothing. The entry access port of 1.37.0 (`Access\TimeEntryAccessInterface`)
takes no lock and writes nothing either: a grant holds as of the check only (time of check). The bundle's write services
do not rely on it: under the owner's lock they re-read the entry and check again its owner, its state (imported,
anonymised) and the period lock (e.g. `TimeEntryBillableService::change()` re-reads the entry `FOR UPDATE`).

## Conflict codes

Since **1.31.0**, with nowo-tech/transaction-doctrine ^1.5 (request-level detection since the next release, ^1.6). A lock conflict (deadlock, lock wait timeout,
serialization failure, a lost savepoint after an implicit commit) that reaches the kernel on a bundle route is answered
by `StorageFailureSubscriber`, and by transaction-doctrine's responder on any route where the exception is a
`ConcurrencyConflict`; the bundle's `StorageFailureConflictFormatter` gives the client API its usual body.

Request-level detection (transaction-doctrine ^1.6): the code comes from `ConflictCode::forRequest($request, $failure)`, so
a commit made earlier in the same request by the host or another bundle (the request's `CommitMark`, taken at
`kernel.request` when the host's `nowo_transaction_doctrine.commit_detection` is on) also answers `CONFLICT_002`, with
no `Retry-After`; with no mark the failure alone decides, as before.

| Code | When | Status | `Retry-After` | Client should |
| --- | --- | --- | --- | --- |
| `CONFLICT_001` | A lock conflict and nothing of the request was committed | 409 | the runner's hint, else the policy's (1 s) | Retry |
| `CONFLICT_002` | The conflict came after part of the request was committed (a `ConcurrencyConflict` with `committed: true`, or a lost savepoint with no deadlock behind it) | 409 | none | Read again, do not repeat blindly |

Client API body (`/api/time-track/v1/…`, and the unversioned aliases), additive: the existing `error` and `message`
keys are unchanged and `code` is new.

```json
{ "error": "unavailable", "message": "The service is temporarily unavailable. Retry later.", "code": "CONFLICT_001" }
```

`CONFLICT_002` answers `"message": "Part of your change may have been saved. Reload before trying again."`. The
manage UI and the device verification page get an `HttpException` with the same status and `Retry-After` (none for
`CONFLICT_002`) plus the header `X-Conflict-Code`, rendered by your error page.

Code that calls the bundle directly receives `Nowo\TransactionContract\TransientStorageFailure` (a
`ConcurrencyConflict` after a replayed batch); `Nowo\TransactionDoctrine\ConflictCode::forFailure($failure)` gives the
code (`forRequest($request, $failure)` also sees a commit made earlier in the request).

## What is not a conflict

Unique-constraint violations and lost connections are never `CONFLICT_*` and, since 1.31.0, the bundle's kernel
subscriber no longer maps them to 409 (1.27.0 to 1.30.0 answered a unique violation anywhere in the chain as
`{"error": "conflict"}`, 409). Where an "only one" rule can be raced, the bundle resolves it where it happens:

- **Resolved with the winner's row:** the running timer, the timesheet's period row, the host user row, imported entries
  (the batch is read again once), acknowledgements, upload intents.
- **Domain answers with their own error key** (never `CONFLICT_*`): `ActiveTimerConflictException` (`timer_running`),
  `TimesheetException('conflict')` for a first view or transition that lost an optimistic or unique race on a store
  without the owner lock, `LedgerRefusedException('conflict')` for a ledger chain fork, `duplicate` for a second
  screenshot intent, since 1.40.0 `TimeEntryCorrectionException('conflict')` for a correction whose version is stale. They are expected results of a lost "only one" race, answered 409 by the client API with those
  keys; retrying gives the answer the winner made.
- **Anything else** (a unique violation your listeners or hosts cause, a lost connection, a constraint) is a real error:
  it reaches your error handling and answers 500.

## Host options

| Option | Default | Effect |
| --- | --- | --- |
| `nowo_transaction_doctrine.conflict_response.status` | `409` | `409` or `503`. 503 keeps the 1.29 answer for every bundle that reads the shared policy, TimeTrack included; the codes stay. |
| `nowo_transaction_doctrine.conflict_response.retry_after` | `1` | Seconds in `Retry-After` when the runner gives no hint. |
| `nowo_transaction_doctrine.controller_routes` | none | Listing TimeTrack routes makes the library's responder answer them (the bundle's formatter keeps the client API body, plus `code`). |
| `nowo_time_track.timesheets.audit_blocked_edits` | `false` | `edit_blocked` rows, written under the timesheet lock since 1.31.0. |
| `doctrine.dbal.use_savepoints: true` | — | Required with DBAL 3. |
| `innodb_lock_wait_timeout` / `lock_timeout` | server | 5–10 s for web workers. |

The bundle's writes always go through `nowo_time_track.transaction_runner`, never through a runner your application binds
to `TransactionRunnerInterface`.

## Workers and entity managers

- FrankenPHP worker mode with the kernel not reset between requests: the runner, the subscriber, the formatter and the
  stores are stateless; nothing of a request survives in a service ([HIGH-LOAD, Workers](HIGH-LOAD.md#workers)).
- Standard and DDD hosts: both are tested; with `user_mapping: id` the owner lock is on the bundle's host-user row.
- Private entity manager (the only mode since 2.0): the bundle reads and writes through its own manager; a failed unit
  replaces only that one. Your entity manager is never flushed, cleared, closed or reset by the bundle.

## Tests and CI

- **Load readiness** (required check, `Load readiness (…)`): MySQL 8.4, MariaDB 11.4 and PostgreSQL 16, each with
  doctrine/dbal 4 and 3, passwordless services, `--fail-on-skipped`. `tests/Database`: a lock wait answers 409 +
  `Retry-After` + `CONFLICT_001`; an import holds the owner's lock while it plans and writes; two processes adding
  ledger lines and starting timers. The race replays and the runner tests run on the same servers, with the shared and
  the private entity manager.
- **Functional suite** on MariaDB 10.6 and 11.4, MySQL 8.0 and 8.4, PostgreSQL 16 and SQLite.
- Conflict mapping: `tests/Unit/EventSubscriber/StorageFailureSubscriberTest.php` (001 with `Retry-After`, 002 without,
  the lost savepoint, 503 opt-in, a unique violation left alone), `StorageFailureConflictFormatterTest.php`,
  `tests/Unit/TaskMove/TaskTimeMoverTest.php` (002 after a saved batch).
- Writes by id (1.40.0): `tests/Database/LoadReadinessDatabaseTest.php` (two processes correcting one entry by
  read-version-write: no lost update; a correction behind the owner's lock: `CONFLICT_001`, nothing committed;
  sessions revoked by ids once), `tests/Functional/EntryOperations*Test.php` (the host's transaction rolled back and
  committed, both user mappings, private and shared manager).
- Races: `tests/Functional/ConcurrencyWaveTest.php` (QO-L3 import under the owner locks, QO-L4 audit row under the
  timesheet lock), `LoadReadiness*Test.php`, `MonitoringLoadReadinessTest.php`, `ImportedEntriesTest.php`.
- Claim re-scope (2.11.0): `tests/Functional/ImportedClaimRescopeTest.php` (functional jobs: SQLite, MySQL 8.0 / 8.4, MariaDB, PostgreSQL) plays claim vs claim, claim vs move, claim
  vs removal and claim vs period lock between the plan's read and the entry's lock (another connection on MySQL,
  MariaDB and PostgreSQL), and probes the entry's row lock while the claim is judged again and while a release decides. Since
  2.12.2 it also runs in the load-readiness cells (MariaDB 11.8 included: the claim races replay after error 1020), and
  `ImportedEntriesTest.php` plays the replay outside a host transaction only.
- Device-request expiry (2.7.1, audits ZGC-I7 / ZFZ-I6): `tests/Functional/DeviceExpiryRaceTest.php` plays every
  order deterministically (a clock hook commits the concurrent write behind the bundle's manager: a family fetched, an
  approval, the expiry, a second expiry; the purge in batches), and `tests/Database/LoadReadinessDatabaseTest.php` runs
  a purge in another process while an approval of an expired request holds its row lock (MySQL, MariaDB, PostgreSQL).
  Two processes exchanging families of one request at once are not run cross-process: the exchange and the expiry share
  the one row lock replayed above, and a worker would need a signed-in host user and a family minter shared across
  processes, which the worker kernel does not have.

- Device token exchange and imported voids (2.9.0): `tests/Database/LoadReadinessDatabaseTest.php` runs two processes
  exchanging one time token at once (one mints, the other `exchange_in_progress`), an exchange behind the token's row
  lock (`CONFLICT_001`, nothing minted; the retry mints) and two processes voiding the same imported entries in bulk
  (each voided once, one revision each), and (audit ZHK-L1) a sign-out while another process's exchange holds the time
  token's lock (the cascade waits, then ends the token that exchange minted), on MySQL 8.4, MariaDB 11.4 and PostgreSQL
  16;
  `tests/Functional/DeviceExchangeClientApiTest.php` (rotation, replay window, a token revoked before the lock, a failed
  mint) and `tests/Functional/ImportedVoidTest.php` (a void committed between a removal's read and its delete) run on
  every database of the functional jobs.

## Residual risks

- **Imports of people with no account.** A row naming a person (`ImportedTimeEntryPerson`) has no user row to lock; the
  guard's ownerless rule reads the period lock without one, so a lock of that scope committed at that moment can still
  be overtaken by one import. Imports of users and claims are covered since 1.31.0.
- **Claim re-scope vs `moveToUser()` (2.11.0, audit ZHZ-L3).** An upsert with a re-scoping claim holds the claimant's
  user row (`FOR UPDATE`) before it locks the entry; a concurrent `moveToUser()` of the same person to that user holds
  the entry and then needs a shared lock on the user row (the foreign-key check of its update). The pair can deadlock:
  the database detects it and rolls one back. The move replays (`runRetrying()`); the upsert does not retry (one
  attempt): `TransientStorageFailure` / `409` + `CONFLICT_001`, nothing of the batch written, retry the slice. The same
  pair existed in 2.10 for any claim (the claim's flush updated the entry under the user lock).
- **Imports with timesheets off.** The owner locks are taken only with `timesheets.enabled` (nothing to check
  otherwise); two imports of one source still serialise on the unique external identity.
- **A transaction of yours around a bundle call.** Inside a REPEATABLE READ transaction that already read data, the read
  view predates the bundle's locks (a transition may hash without an entry committed just before its lock; the approval
  then answers `stale`). Call the bundle outside your own transaction, or use READ COMMITTED.
  - **Writes by id (1.40, audit ZAN-1).** `TimeEntryOperationsInterface::correct()` / `createManual()` (and every manual
    entry) read their overlap check and their period lock **under a shared lock** since 1.40.1 (`LOCK IN SHARE MODE` on
    MySQL and MariaDB, `FOR SHARE` on PostgreSQL, through Doctrine's `PESSIMISTIC_READ`; nothing on SQLite), with the
    rows refreshed in the manager. On MySQL and MariaDB a locking read sees the latest committed rows whatever your
    snapshot, so an entry or a period lock another request committed after your transaction's first read is seen
    (`overlap`, `period_locked`). The version check reads the row `FOR UPDATE` and was never affected.
  - **What remains:** on PostgreSQL with REPEATABLE READ or SERIALIZABLE (not the default) a row inserted after your
    snapshot stays invisible even to a locking read, and a row changed since fails with a serialization error
    (`TransientStorageFailure`, retry). Keep PostgreSQL at READ COMMITTED (its default) for a unit that wraps these
    calls, or call them outside your transaction. The shared locks are held until your transaction ends: keep it short.
- **The device index (2.10.0, audit ZHP-L1).** The device cascade's locking read relies on the index
  `time_track_client_tokens_device_idx` (`device_key`, `user_id`; `docs/sql/2.10.0`, UPGRADING "To 2.10.0"). Without it
  the result is the same, but more rows are locked while a device ends — on MySQL every token of the owner (the plan
  falls back to the `user_id` foreign-key index), on MariaDB the whole table (a full primary-key scan): two cascades of
  two devices of one owner (MariaDB: of any two people) can then deadlock — `TransientStorageFailure`, nothing deleted, retry. Create the
  index before you deploy 2.10.0. PostgreSQL locks the returned rows only, with or without it.
- **Two time sessions of one device (2.10.0).** A device that holds two time tokens with the same device key (a second
  sign-in linked to the first) can deadlock when both are revoked at the same moment: each cascade locks its own time row
  first, then the other's among the device's rows. One is rolled back (`TransientStorageFailure`, nothing deleted) and
  its retry finds the device ended. Likewise (audit ZHS-4) the cascade of one of them racing an exchange of the other
  can deadlock: the exchange holds its time row and deletes or inserts the device's family rows, the cascade holds its
  own time row and locks the device's rows (the other time row among them). One is rolled back — the cascade with
  `TransientStorageFailure`, the exchange with `409` + `CONFLICT_001` — nothing of it committed, and a retry is safe.
  This was already the case in 2.9.0 (its cascade took the same two row locks), it is not a regression.
- **Two time sessions of one device each keep a family token (2.10.0, audit ZHS-3).** The exchange serialises on its
  own time row only, so exchanges of two linked time sessions of one device (same owner, same device key) do not
  rotate each other's family tokens: the device may hold two tokens of one family at once. Both belong to the same
  owner and device and end with the device's cascade (sign-out or revocation of either time session).
- **The credential lock of `revokeByCredential()` (2.10.1, audit ZHS-1).** The credential's time sessions are read with
  `SELECT … FOR UPDATE` on `credential_id` (through `time_track_client_tokens_credential_idx`, in id order) in a unit of
  its own before each device is ended, so the lock order stays the cascade's: time rows first, then the device's rows.
  Outside your transaction the unit commits at once and releases the locks; inside your transaction (a savepoint) they
  are held until you commit — keep that transaction short. On MySQL / MariaDB REPEATABLE READ the lookup also takes
  next-key (gap) locks on the credential index around that credential, so a token issued meanwhile whose credential id
  sorts next to it (a new sign-in from that credential, or a family credential an exchange mints) waits for them. Two
  deadlock pairs remain, both retry-safe and rare: (1) an exchange of one of the credential's time sessions holds that
  time row while it inserts a family token whose credential id falls in such a gap, and the revocation, holding the gap,
  waits for the time row — one is rolled back (`TransientStorageFailure` / `409` + `CONFLICT_001`, nothing of it
  committed); (2) two linked time sessions of one device revoked at the same moment through their two credentials, or
  through one credential and one `revokeById()`, as in "Two time sessions of one device" above. PostgreSQL locks the
  returned rows only (no gap locks): only pair (2) applies there. A custom store without
  `LockingCredentialClientTokenRepositoryInterface` keeps the plain read (no new lock, and the 2.10.0 snapshot residual).
- **Scope of the locking read in the device cascade and `revokeByCredential()` (audit ZHT-1).** "Sees the latest
  committed rows" holds on InnoDB REPEATABLE READ (MySQL, MariaDB with `innodb_snapshot_isolation=OFF`) and on
  PostgreSQL READ COMMITTED. (a) In a PostgreSQL REPEATABLE READ / SERIALIZABLE host transaction `FOR UPDATE` cannot
  see rows committed after the snapshot, so a time session issued later may be missed (the same gap as before 2.10.1
  there). (b) On MariaDB 11.6.2+ with `innodb_snapshot_isolation=ON` the locking read fails with error 1020, surfaced as
  `TransientStorageFailure` (fail-closed: retry the whole transaction).
- **Older host snapshot on MariaDB 11.6.2+ (audit ZNJ-v-I3).** ZHT-1 (b) is not specific to the token store: with
  `innodb_snapshot_isolation=ON` any locking or shared-lock re-check that runs inside a host transaction whose read view
  is older than a row another connection committed fails with error 1020, surfaced as `TransientStorageFailure`. That
  includes the entry correction's overlap and period-lock checks under a shared lock (ZAN-1). It fails closed: nothing
  of the unit is committed and the host's transaction is ended. Retry the whole transaction; outside a host
  transaction the bundle's own replays cover the credential revocation (2.12.1) and imports (2.12.2).
- **`revokeByCredential()` is not one unit (audit ZHT-2).** A sign-in plus an exchange committing between the
  credential lookup and `removeByCredentialId()` can leave family tokens (outside a host transaction, or on
  PostgreSQL). Revoke the host credential first, so the credential state check refuses those tokens meanwhile. The
  credential's own tokens, desktop update credentials included, are one unit since 2.12.1 (audit ZNE-v2-I1, see the
  table); a sign-in from the credential that starts after that unit committed is a new session (revoke the host
  credential first). In a PostgreSQL REPEATABLE READ / SERIALIZABLE host transaction the delete keeps the snapshot of
  that transaction (ZHT-1 (a)).
- **Bulk void of imported entries vs a timesheet submission (2.9.0, audit ZHK-I4).** A bulk batch checks the period
  lock of each locked row (`PeriodLockGuard::isEntryWritable()`) without taking the owner's write lock or the timesheet
  lock that the single-entry path takes (`inUserTransaction`). A timesheet submitted or locked at the same moment as a
  batch can therefore end with one imported row voided after its snapshot was taken (the snapshot then counts time that
  is now voided). The import writer's removal path (`isRowBlocked`) has the same rule. Run bulk voids before periods are
  submitted, or reopen and resubmit the period.
- **Replayed batches inside your transaction.** A transient failure inside a transaction of yours is not replayed:
  clear or reset your manager and retry your whole transaction.
- **`CONFLICT_002` is conservative** for task moves: it is given whenever an earlier batch moved rows, even when
  running the move again is harmless (it is idempotent).
- **Linked device requests in the erasure (2.2.1, audits ZCC-I2 to ZCC-I4; follow-ups for 2.3).**
  - `link_owner_id` has no index yet (a schema change, so not in a patch). On InnoDB the erasure's
    `WHERE link_owner_id = ? … FOR UPDATE` walks the primary key and next-key-locks the scanned rows of
    `time_track_device_codes` until your erasure transaction commits; approvals, polls and new `device/code` requests
    wait meanwhile (or end in 409 `CONFLICT_001`). The table is small (expired rows are purged, `max_pending` bounds
    it). PostgreSQL locks only the matched rows. 2.3 adds the index.
  - Two concurrent polls of one approved request whose exchange is refused both remove it, both audit `device_denied`
    and both call `revokeOrphanedCredential()` (idempotent by contract). The revoke runs after the flush: under an
    outer transaction of yours that later rolls back, the credential is revoked while the request survives, and a
    later exchange is refused by the credential state check (fail closed).
  - On PostgreSQL a `device/code` call that presented the user's token before the erasure deleted it can insert a
    linked request after the erasure's read; it lives until its TTL and nobody can approve it (fail closed). Block or
    sign out the account before you erase it, as for the running timer.
- **Topology.** Galera / Percona XtraDB Cluster reports a certification failure as a deadlock (1213): transient, 409.
  PgBouncer in transaction pooling is fine (no session lock).
