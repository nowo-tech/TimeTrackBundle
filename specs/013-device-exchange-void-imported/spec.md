# Feature Specification: Device token exchange and voiding imported time (TimeTrack 2.9.0)

**Feature Branch**: `feat/2.9.0-device-exchange-void-imported`  
**Created**: 2026-12-02  
**Status**: Implemented (2.9.0, unreleased)  
**Input**: CLIENTS request 2026-12-02 "device token exchange for the desktop client families" (owner decision 02/12,
idempotency agreed with CLIENTS the same day); host application spec 208 FR-017 / T017 "TT-VOID-IMPORTED" (owner rule "tracked time
is never deleted", D-20261126-10).

**Related docs**: [`docs/CLIENT-API.md`](../../docs/CLIENT-API.md#changes-in-29-device-token-exchange),
[`docs/SECURITY.md`](../../docs/SECURITY.md#device-token-exchange-29),
[`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md), [`docs/USAGE.md`](../../docs/USAGE.md#voiding-imported-time-29),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-290)

## Gaps (2.8.1)

- A desktop signed in to time tracking needed one approval page per extra family (`chat`, `tasks`): no way to obtain
  the tokens of families the person may already use from the time token.
- A device's sign-out ended its time session only; its family tokens stayed valid.
- Imported entries (ClickUp, Jira) could only be deleted, against the owner's rule; `TimeEntry::void()` and
  `TimeEntryVoidService` refused them (`read_only`), and a removal upstream deleted the row.

## Contract (all additive; defaults keep 2.8.1 behaviour)

### FR-DX-001 Device token exchange

- `POST device/exchange` (+ v1, route key `device_exchange`), `client_api.device_flow.exchange` (`enabled` false,
  `client_types` `[desktop]`, `rate_limit` 10, `rate_limit_window_seconds` 3600, `replay_window_seconds` 5); off = 404.
- Authenticated like every time route (`ClientApiGuard::authenticate()`); only a `time` token of an allowed client type
  (else 403 `insufficient_scope` / `exchange_forbidden`).
- Body `{families: [key | {family, scopes?}]}`, 1–16, no duplicate (400 `invalid_request`); no `scopes` = every scope of
  the family, unknown scopes dropped.
- Per family: the approval page's rules (`DeviceAuthorizationService::grantRefusal()`), refused as `unknown_family`
  (also `time`), `feature_off` (`ClientCapabilityRefusalReasonInterface`) or `not_allowed`; never an error for the call.
- `200 {families: [{family, accessToken, expiresAt, scopes} | {family, refused}]}`, `Cache-Control: no-store, private`.
- Only a malformed body is 400 (audit ZHK-L2); any other failure goes to the house error handling (500, or 409
  `CONFLICT_001`), never echoed.
- A minted token's expiry is capped at the time token's (audit ZHK-I2). Without `client_api.capabilities.provider`
  every registered family is granted: the build logs it, a provider is strongly recommended (audit ZHK-I1).

### FR-DX-002 Security of the exchange

- The time token's row locked and read again (expiry, hash): revoked or expired meanwhile = 401, nothing minted.
- Replay claim under the lock for `replay_window_seconds` (409 `exchange_in_progress`, `Retry-After`); per-token rate
  limit (429); a malformed body costs nothing.
- Every exchange rotates: the device's previous token of each minted family deleted (`token_revoked`,
  `exchange_rotated`), its credential revoked once unused (`OrphanedCredentialRevokerInterface`); tokens hashed only.
- Credentials minted by a failed call revoked, best effort, before the error is rethrown.
- Audit with ids only: `token_issued` (`device_exchange`, family, credential, `deviceKey`), `device_denied` per refused
  family; logs with counts only.

### FR-DX-003 Device cascade

- With the exchange on, `POST logout` with a time token, `ClientTokenRevoker::revokeById()` / `revokeSession()` of a
  time session and (audit ZHK-M1) `revokeByCredential()` of a credential behind time sessions end every other session of
  the device (same owner, same device key) and then the time session (`DeviceSessionCascade`, reasons `device_logout` /
  `device_revoked`).
- One unit (audit ZHK-L1): the time token's row locked first (`DeviceClientTokenRepositoryInterface::lockRowById()`, a
  plain `SELECT … FOR UPDATE`, expired rows included), then the device's sessions read and deleted, the time session
  last; it serialises with an exchange in flight (the cascade sees the tokens that exchange committed).

### FR-VI-001 Void one imported entry

- `imports.voidable` (false). `TimeEntryVoidService::void()` / `unvoid()` accept an imported entry: access action
  `void_imported` (denied by default; change kind `void` / `unvoid`), row locked and read again, period lock (409;
  `period_locked` for an ownerless entry), reason ≤ 255, revision row, `TimeEntryVoidedEvent` / `TimeEntryUnvoidedEvent`
  with `externalSource` and `personRef`. Anonymised entries refused; edit / resume / correction stay refused.

### FR-VI-002 Void in bulk

- `ImportedTimeEntryVoidService::voidImported()` / `unvoidImported()` (`ImportedTimeEntryCriteria`: one source, optional
  task, owner or person), batches of 1–500 in one unit each, rows locked in id order and read again, skipped and counted
  when anonymised, period-locked or already in the target state; HMAC-signed cursor bound to the criteria, direction and
  actor; one `ImportedTimeEntriesVoidedEvent` per batch that changed entries.
- Denied by default (audit ZHK-L3): `ImportedTimeEntriesVoidAccessCheckEvent` (actor, criteria, direction) once per
  call, before anything is read; no grant = `TimeEntryVoidRefusedException::FORBIDDEN`. Optional tenant filter
  `ImportedTimeEntryCriteria::$scopeKey`, bound into `fingerprint()` (and so into the cursor). Bulk vs a concurrent
  timesheet submission: residual risk (CONCURRENCY.md, audit ZHK-I4).

### FR-VI-003 Imports keep the void

- `ImportedTimeEntryWriter` never clears the void columns; with `imports.voidable` on the `remove*()` methods keep voided
  rows (counted as kept), and a row voided between the removal's read and its `DELETE` is kept.

## Success criteria

- SC-1: one exchange of a time token mints one token per granted family; a parallel second call mints nothing (MySQL,
  MariaDB, PostgreSQL, two processes).
- SC-2: the device's sign-out (or the revocation of its time session or time credential) leaves no family token of that
  device valid, also while an exchange of that time token is in flight; another device of the person is untouched.
- SC-3: two processes voiding the same imported entries void each exactly once (one revision each).
- SC-4: the next import keeps a void; option off = 2.8.1 behaviour.
