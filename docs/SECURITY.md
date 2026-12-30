# Security

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model](#threat-model)
- [Client API](#client-api)
- [Desktop update credential (2.12)](#desktop-update-credential-212)
- [Device token exchange (2.9)](#device-token-exchange-29)
  - [Families the exchange may not give (2.13)](#families-the-exchange-may-not-give-213)
- [Voiding imported time (2.9)](#voiding-imported-time-29)
- [Season in GET me (2.17)](#season-in-get-me-217)
- [Scopes a person may hold (2.16)](#scopes-a-person-may-hold-216)
- [Session windows per family (2.15)](#session-windows-per-family-215)
- [Sliding sessions and multi-family approval (2.7)](#sliding-sessions-and-multi-family-approval-27)
- [Client capabilities (2.4)](#client-capabilities-24)
- [Scope families and tenant context (2.2)](#scope-families-and-tenant-context-22)
- [Reports](#reports)
- [Imported entries (1.11)](#imported-entries-111)
- [Timesheets, balance and lock (1.13)](#timesheets-balance-and-lock-113)
- [Task effort on the client API (1.13)](#task-effort-on-the-client-api-113)
- [Calendar suggestions and meetings (1.14)](#calendar-suggestions-and-meetings-114)
- [Entries with no user (1.15)](#entries-with-no-user-115)
- [Moving imported time between owners (1.16)](#moving-imported-time-between-owners-116)
- [Task time follows a board move (Unreleased)](#task-time-follows-a-board-move-unreleased)
- [Identifier columns and look-alike ids (1.23.0, audit OA)](#identifier-columns-and-look-alike-ids-1230-audit-oa)
- [Activity monitoring (1.26)](#activity-monitoring-126)
- [Secrets & cryptography](#secrets--cryptography)
- [Logging](#logging)
- [Dependency and updates](#dependency-and-updates)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)
- [Reporting](#reporting)

## Scope

TimeTrackBundle provides time tracking UI, team reports, and a Bearer-token client API for browser extensions.

## Attack surface

| Surface | Description |
| ------- | ----------- |
| Manage UI | Authenticated timer page (POST start / stop) and reports list (`from`, `to`, `page` query parameters) behind `TimeTrackAccessCheckerInterface` + `security.access_roles` |
| Client API | Stateless Bearer API of the extension and desktop app (session tokens issued from host credentials, scopes), device flow (`device/code`, `device/token`) and the optional device verification page |
| Configuration | CORS origins, token TTL, table prefix |

## Threat model

| Threat | Mitigation |
| ------ | ---------- |
| Token theft | Tokens stored hashed (SHA-256); HTTPS in production |
| Brute force login | Rate limit per IP + username (`cache.app`); unknown usernames still run a password hash check (no timing oracle) |
| IDOR on entries | `TimeEntryAccessCheckEvent` and team context provider |
| CORS abuse | Exact origins only (`client_api.allowed_origins`); origins from `ClientApiSettingsProviderInterface` that are not an exact `scheme://host[:port]` (`*`, wildcards, paths) are ignored in every environment |
| CSRF on manage UI | Manage POST start/stop require Symfony CSRF token `nowo_time_track_manage` |
| Unauthenticated manage UI | Keep `security.allow_unauthenticated: false` in production; demo-only bypass wires AllowAll checker |

## Client API

Threat model of the client API (1.9 contract v0.2, 1.10 contract v0.3):

| Threat | Mitigation |
| ------ | ---------- |
| Stolen session token | SHA-256 at rest; short TTL (`clients.token_ttl`); since 2.7.0, only when the host turns on `clients.session_sliding` (off by default), the expiry slides while used, capped at `clients.session_absolute_ttl` after issue, and only for a request that passed every check; since 2.15.0 a family may set a shorter idle window and cap, also applied to its tokens issued earlier; never logged nor put in audit events; per-request user checker on the token's user (since 1.29, `client_api.user_checker`, on by default: disabled, locked or expired account → `401` and the token is deleted; also before login and device exchange; refuses nothing with Symfony's default `InMemoryUserChecker`, which the build logs, `required: true` fails it); per-request `ClientCredentialStateInterface` (revoked credential, disabled user, sign out everywhere after `issuedAt` → `401`); `ClientTokenRevoker::revokeByCredential()` on credential deletion (since 2.9.0, with the device token exchange on, it ends every family token of the device of a revoked time credential); `ClientTokenRevoker::revokeById()` (1.34.0) for one session (owner or admin roles, unknown and foreign ids answer alike); logout |
| Second hidden token list | Tokens are not listed to users; the host credential list is the only one (device approval creates a host credential through `ClientCredentialMinterInterface`) |
| Over-privileged client | Fixed scopes per token (`timer:read`, `timer:write`, `tasks:read`, `entries:read`), checked per endpoint (`403 insufficient_scope`); no write access to entries. Scopes fail closed: only an absent list grants every scope; an empty list or an unknown / misspelled / future scope is refused (`400 invalid_scope` on `device/code`, `InvalidArgumentException` from `ClientAuthResult::success()`), and a stored list is never widened (tokens issued before 1.9, without stored scopes, keep every scope) |
| IDOR on tasks | `TaskAccessPolicyInterface::mayTrack()` per `timer/start` / `timer/switch`, deny by default; missing and foreign task → same `403 task_forbidden` |
| IDOR on entries / export | Own entries only (`entries`, `export`); the deprecated `userId` goes through `TeamAccessGuard` |
| Brute force (login, user code, device code) | Failed-login throttle per IP + username, per IP and per username (any IP, `clients.login_rate_limit.max_attempts_per_username`); per-IP limit on every route and a stricter one on `device/*`; user-code lookups limited per user; 20^8 user codes, 256-bit device codes, 10-minute lifetime |
| Device code phishing / replay | Approval only by the signed-in user on the host page after reviewing client name, type, scopes, request time and the requesting network (/24 or /64); `clientName` / `clientType` are the device's own unauthenticated claims, never a trust signal; CSRF bound to action + request id; device code single use (atomic `approved → consumed`), hashed at rest; denied / expired requests removed |
| CSRF / session riding on the API | Bearer only, no cookies, no session started (kernel test incl. `401` / `429`); no `Access-Control-Allow-Credentials` |
| CORS abuse | Exact origins only; the 1.x `*`, any-extension and Tauri webview opt-ins are removed in 2.0 (they fail the container build) |
| Address rotation (IPv6) | Every per-IP limit (API, device, login) keys an IPv6 client by its /64 (`IpPrefix::rateLimitKey()`), IPv4 per address; keep a reverse-proxy limit in front for hard guarantees |
| Device request flood | `device/code` capped per IPv4 /24 or IPv6 /64 within the code lifetime (`client_api.device_flow.max_pending_per_prefix`, 20) and in total (`max_pending`, 10 000; expired rows purged first) → `429 rate_limited` + `Retry-After` |
| Clickjacking of the approval page | Every answer of the default verification page sends `X-Frame-Options: DENY`, `Content-Security-Policy: frame-ancestors 'none'` and `Cache-Control: no-store`; a host page built on `DeviceAuthorizationService` must send the same ([USAGE](USAGE.md#host-integration-client-api-19)) |
| Flooding / DoS | Per-token and per-IP fixed-window limits on a shared pool (`client_api.rate_limit.cache_pool`, Redis recommended); bounded lists (`tasks` ≤ 50, `entries` ≤ 100, export ≤ 10 000 rows, `entries` / `export` / reports periods ≤ 366 days); since 1.13 the working-time routes are bounded too (see [Timesheets, balance and lock](#timesheets-balance-and-lock-113)) |
| Custom entry stores (EF-I6) | Without `LatestTimeEntryRepositoryInterface` the overlap check reads the backdate window plus one day; an older entry that ends inside the window is missed (documented in UPGRADING) |
| Monitoring creep | Activity monitoring is opt-in (1.26, [below](#activity-monitoring-126)): nothing is collected without a host policy source, a policy for the worker, a recorded DPIA and the worker's acknowledgement. Outside it no server-side activity signal: `heartbeat` ignores `isIdle`; free `metadata` rejected unless `client_api.allow_metadata`; idle handling is the user's decision (`timer/discard-idle`); the 1.10 idle-check settings (`GET me`) only configure the client prompt, and the server still receives only the decision, never an activity counter |
| Time inflation by backdating (1.10) | Instants normalised to the server zone first (EF-M1); `startedAt` clamped to `client_api.backdate.max_seconds` (≤ 24 h), never before the user's latest entry, never after now; `endedAt` only shortens time; every clamp is reported to the client, logged without data (`timer_start_clamped`, `timer_stop_clamped`) and exposed to the host on `TimerStartEvent::getStartTime()` / `TimerStopEvent::getEndTime()` |
| IDOR / oracle on idle reassign (1.10) | `taskId` checked with `TaskAccessPolicyInterface::mayTrack()` before any write; a missing and a foreign task get a byte-identical `403 task_forbidden`; only the token user's own timer is touched; `IdleResolvedEvent` for host audit |
| Open redirect via task URLs (1.10) | `url` published only when https, without credentials, spaces or control characters (Unicode included), on `client_api.task_url.origin` (else the request origin); never logged; clients re-check the origin. Without `task_url.origin` the request origin follows the caller's `Host` header (EF-I1): it only affects the caller's own response, but set `task_url.origin` or `framework.trusted_hosts` |
| Shifted timestamps (EF-M1, fixed in 1.9.2 / 1.10.0) | Client date-times are converted to the server's default time zone before they are compared or stored (Doctrine stores wall time without an offset); offsets outside -12:00..+14:00 are refused; durations are checked after reload in a functional Doctrine test |
| Audit flooding / privacy | `ClientApiEvent` with user id, credential id, client type and IP truncated to /24 (IPv4) or /64 (IPv6); denials throttled per credential (or IP prefix) and reason; PSR-3 records carry action, client and reason only |
| CSV injection in exports | Cells whose first visible character (after spaces and invisible format characters such as U+200B / U+FEFF) is `= + - @` or a full-width `＝ ＋ － ＠`, or that start with tab / CR, are prefixed with `'` (EF2-I3) |
| Note spoofing and injection (1.10.2) | One sanitiser for every note: bidi controls, U+200B / U+FEFF removed, control characters folded, 500 code points (EF2-I2, EF2-I4). Notes are never logged (length only) and never rendered by the bundle; `IdleResolvedEvent::getNote()` is raw user text that host listeners must escape (EF2-I5). Racing keeps may lose a note (EF2-I1, own data only, documented) |
| Malicious download links | The downloads partial keeps absolute http(s) URLs only, renders plain anchors, no inline script / style |

Operations: purge expired tokens and device requests with `php bin/console nowo:time-track:client-tokens:purge`.

**Residual risks (accepted trade-offs, Low)**

- **Per-username login lockout.** Anyone who knows a username can spend its budget
  (`clients.login_rate_limit.max_attempts_per_username`, default 5 × `max_attempts` = 50 failures per 15 min, any IP)
  and lock that user out of `POST login` for up to `interval_seconds`. Usernames are NFKC-normalised (with ext-intl),
  trimmed and lower-cased, so Unicode variants share the counter. Existing tokens, the device flow and the web login
  are not affected. Tune it with `max_attempts_per_username` / `interval_seconds`, or disable the client-login throttle
  with `clients.login_rate_limit.enabled: false` (then rely on a proxy limit).
- **Global device cap.** About 500 IPv6 /64s (20 requests each) can fill `client_api.device_flow.max_pending` (10 000)
  for one `code_ttl`; this blocks new device sign-ins only (`device/code` → `429`), not `login` nor existing tokens.
  Raise `max_pending`, lower `max_pending_per_prefix` or `code_ttl`, or set `max_pending: 0` and rely on the per-prefix
  cap and a proxy limit.
- IPv4-mapped IPv6 client addresses (`::ffff:a.b.c.d`) are keyed and shown as their IPv4 address.
- **Leave (1.22, spec 204; GDPR art. 9).** `GET workday.leave` comes from `ClientUserLeaveProviderInterface` as a
  `ClientUserLeave` value object that has no field for a reason, comment, attachment or health detail; medical leave is
  `ClientUserLeave::absent()` (no type at all, the client sees the translated *Absent*). A `typed()` label is the host's
  responsibility: it reaches and is stored on the user's devices, so it must be a public type name. Labels of `leave`
  days in `daysOff` are always dropped. Only the token user's own leave is ever asked for (the port receives the
  token user's id, there is no user parameter), it is never cached by the bundle nor kept in the idempotency store,
  and the leave warnings log the reason only (no user id, date, label or exception message). `GET workday` answers
  carry `Cache-Control: no-store, private` and `Vary: Authorization`. The bundle's reminder suppression fails open when
  the provider throws: the host register must suppress reminders on leave days itself (FR-025).

## Desktop update credential (2.12)

Opt-in (`client_api.update_credential.enabled`). A per-device secret that lets a signed-out desktop app reach the host's
updater route, and nothing else.

- **Deny by default.** The plain value starts with `ttu_` and its row has the reserved scope family `desktop_update`;
  `ClientAuthService::findToken()` refuses both before any other check, so every guard method except
  `ClientApiGuard::authenticateUpdater()` answers `401 invalid_token`, `POST logout` revokes nothing and `device/code`
  refuses it as a device link. No host may register the `desktop_update` family (build failure).
- **At rest and in transit of logs.** SHA-256 only, as every client token; shown once in the sign-in answer. Logs carry
  the action and counts; audit events carry the user id, credential id, client type, IP prefix, family and device key,
  never the credential or its hash; the per-credential rate-limit key is the row id.
- **Lifetime.** `ttl` from issue (default 180 days, no sliding); every sign-in of the device rotates it (the device's
  previous one and the one presented in the body); revoked with the device (`revokeById()` / `revokeSession()` of its
  time session, `revokeByCredential()`), `revokeAllForUser()`, the account (user checker on every use, foreign key on
  user deletion), from the device list, or by the app (`POST updates/desktop/credential/revoke`). A sign-out keeps it by design:
  a stolen one opens the updater route only (a public-equivalent answer) until one of those happens or it expires.
- **Abuse.** Per-credential and per-IP limits (`rate_limit.per_credential`, `rate_limit.per_ip`), on top of the client
  API's per-IP limit. A person holds at most `max_per_user` (default 5): an issue beyond it deletes their oldest, so a
  client that signs in again without presenting its credential cannot pile up valid ones. The `update_ip` bucket is
  shared by every client behind one IPv4 address or IPv6 /64 (as every per-IP limit): junk `ttu_` values from one NAT
  can fill it for the others (`429` with `Retry-After`; their credentials stay valid). The self-revoke route does one
  more `DELETE` for a valid value than for an unknown one; telling them apart needs the 256-bit secret, so it is no
  oracle (audit ZNE-I3).
- **Host state.** The account checker runs on every use; `ClientCredentialStateInterface` does **not** (the row never
  counts as a token using the host credential, and the device cascade's orphan check runs as if it did not exist). The
  host's optional `UpdateCredentialStateInterface` (`client_api.update_credential.state`) is asked on every use instead
  (false → `401`), given the row without its hash; its default allows. Residual: hosts that disable people or revoke access **only** through `ClientCredentialStateInterface` must implement
  `UpdateCredentialStateInterface`, or call `revokeByCredential()` / `revokeAllForUser()`, otherwise update credentials
  keep working up to their ttl.
- **Device removal is reliable.** The time session and the device's update credentials end in one unit (session row
  locked, then the device's rows; with or without the device cascade), so a failure commits nothing and an issue racing
  the revocation finds the session gone and mints nothing. Device removal deletes them with the feature off too.
  Since 2.12.1 (audit ZNE-v2-I1) `revokeByCredential()` without the device cascade deletes the credential's tokens in
  one unit that locks its time session rows first, so an update credential an issue committed while the revocation
  waited is deleted too (a single `DELETE` left it on PostgreSQL READ COMMITTED).
- **Issue failures.** A storage conflict of the issue commits nothing and is logged by exception class only; the sign-in
  is answered without the field (it already succeeded); inside the caller's open transaction it is rethrown so the
  rollback is not hidden. The host issuer runs the account checker too. Session tokens never start with `ttu_` (re-drawn).
- **Concurrency (REQ-RUNTIME-003).** The issue is one unit: session row locked first (a session revoked meanwhile gets no
  credential), then the device's rows (the cascade's order), the previous credentials deleted, the new one inserted. A
  deadlock or lock wait timeout is a retry-safe `TransientStorageFailure` with nothing committed.
- **Residual.** The guard's answer (`ClientUpdaterAccess`) has no user: an updater answer that depends on the person
  (a per-tenant channel) cannot be served with an update credential.

## Device token exchange (2.9)

`POST device/exchange` (opt-in, `client_api.device_flow.exchange.enabled`) mints **family credentials from the time
token** without an approval page, so it is held to the device-flow rules of 2.7.x:

- **Who.** Only a `time` token that passes every check of the time API (account, credential, per-token and per-IP rate
  limit, module): a family token is refused (`403 insufficient_scope`), and only the client types of
  `exchange.client_types` (default `desktop`; `web` cannot be configured) exchange (`403 exchange_forbidden`). Each
  family is granted by the approval page's rules for **the token's owner** at the time of the call
  (`DeviceAuthorizationService::grantRefusal()`: registered family and scopes, `ClientCapabilitiesResolver::canGrant()`
  with `ANY_CONTEXT`); deny by default: unknown families and scopes are dropped, `time` is never exchanged, a failing
  provider refuses (`not_allowed`). The optional `ClientCapabilityRefusalReasonInterface` only says **why** a family was
  refused; it is asked after `canUse()` said no and can never grant. **Configure `client_api.capabilities.provider`
  (strongly recommended)**: without one, every registered family is granted to every person who holds a time token, as
  on the approval page but with no person approving; the container build writes that to its compiler log (audit
  ZHK-I1).
- **Lock, re-check, single use.** The time token's row is locked (`SELECT … FOR UPDATE`) and read again: a token revoked
  or expired since the guard (its expiry checked again under the lock, its hash compared in constant time) mints
  nothing (`401`). Under that lock a replay claim is taken for `replay_window_seconds` (default 5): a second exchange of
  the token in the window answers `409 exchange_in_progress` and mints nothing, so two parallel calls never both mint.
- **Rate limit.** `rate_limit` exchanges (default 10) per token per `rate_limit_window_seconds` (default 3600), on top of
  the per-token and per-IP limits of every route (`429` + `Retry-After`). A malformed body (400) costs nothing.
- **Errors.** Only a malformed body is `400 invalid_request`, with the bundle's own message (audit ZHK-L2). Any other
  failure — a host minter's exception included, whatever its class — goes to the house error handling (`500`, or `409`
  `CONFLICT_001` with `Retry-After` for a transient storage failure) and is never echoed to the client.
- **Expiry.** A minted token never expires after the time token it was exchanged for (capped at issue; audit ZHK-I2).
  With `clients.session_sliding` each token then slides on its own use, capped at `session_absolute_ttl`.
- **Rotation, no plaintext kept.** Every exchange deletes the device's previous token of each family it mints and asks
  the host to revoke that credential once no token uses it; tokens are stored as SHA-256 only and handed out once, in a
  `Cache-Control: no-store` answer. Credentials minted by a call that then failed (a host or storage error) are revoked,
  best effort, before the error is answered, so no orphan credential is left behind.
- **Device lifetime.** With the exchange on, the device's sign-out (`POST logout` with its time token), the revocation
  of its time session (`revokeById()` / `revokeSession()`, owner or admin) and — audit ZHK-M1 — the revocation of the
  credential behind its time token (`revokeByCredential()`, the host's answer to a stolen token or a deleted app
  password) end **every** session of that device (same owner, same device key), the family tokens minted with their own
  credentials included. One transaction (audit ZHK-L1): the time token's row is locked first (`SELECT … FOR UPDATE`,
  expired rows included), then the device's sessions and the time session are deleted; an exchange in flight holds the
  same lock, so the cascade waits for it and ends the tokens it committed, and an exchange that comes after finds the
  time token gone (`401`). A failure deletes nothing (retry). A family token's own expiry, the account check,
  credential state and "sign out everywhere" apply to each token as before.
  Since 2.10.0 (audit ZHP-L1) the device's sessions are read with a device-scoped locking read (`SELECT … FOR UPDATE`
  of that device's rows only, through the index `time_track_client_tokens_device_idx`), which, on InnoDB (MySQL / MariaDB
  REPEATABLE READ, MariaDB `innodb_snapshot_isolation=OFF`) and on PostgreSQL READ COMMITTED, sees the latest committed
  rows whatever the caller's snapshot: `revokeById()` / `revokeSession()` / `revokeByCredential()` called inside a host
  transaction that has already read (MySQL / MariaDB REPEATABLE READ) also end the family tokens an exchange committed.
  In 2.10.0 that held for `revokeByCredential()` only for a time session that existed in the host's snapshot: it found
  the credential's time sessions with a plain read, so a time session issued from the credential after that snapshot
  was missed — its time token was still deleted, but its device's family tokens stayed valid until they expired or were
  revoked (audit ZHS-1, same owner). Since 2.10.1 `revokeByCredential()` finds them with a credential-scoped locking read
  (`SELECT … FOR UPDATE` on `credential_id` through `time_track_client_tokens_credential_idx`), so that device ends
  too. Create the device index before deploying 2.10.0 (UPGRADING): without it the cascade is just as complete but locks
  more rows (lock waits and deadlocks, each retry-safe). A custom token store without
  `LockingDeviceClientTokenRepositoryInterface` (2.10.0) or `LockingCredentialClientTokenRepositoryInterface` (2.10.1)
  keeps the plain read concerned: call the revoker outside your own transaction with such a store.
  Two residuals of the locking read (audit ZHT-1): in a PostgreSQL REPEATABLE READ / SERIALIZABLE host transaction
  `FOR UPDATE` cannot see rows committed after the snapshot, so a later-issued time session may be missed (the gap
  that existed before 2.10.1 there); on MariaDB 11.6.2+ with `innodb_snapshot_isolation=ON` the locking read fails with
  error 1020, surfaced as `TransientStorageFailure` (fail-closed: retry the whole transaction). `revokeByCredential()`
  is not one unit (audit ZHT-2): revoke the host credential first (see the CONCURRENCY residual risks).
- **Audit and logs.** `token_issued` (reason `device_exchange`), `device_denied` (the refusal reason) and `token_revoked`
  (reason `exchange_rotated`, `device_logout` or `device_revoked`) carry ids only: user, credential, client type, IP
  prefix, family and the device key (a random UUID, never a secret). The log line has counts only. Never a token, a
  hash, a scope label or a name.
- **Residual.** The replay claim lives in the rate-limit cache pool (`client_api.rate_limit.cache_pool`): use a pool
  shared by every web server (Redis, the database), as for the rate limits. A host credential minted by a call whose
  revocation then also fails stays in the host's list (logged, `device_credential_orphaned`): the host's minter should
  also expire credentials no token uses.

### Families the exchange may not give (2.13)

**Threat.** Whoever holds a stolen `time` token gets, by one call of the exchange, a token of every family its owner may
use, with every scope, and the owner approves nothing. That is acceptable for modules as sensitive as time tracking, not
for one that opens stored secrets. The capabilities provider cannot help: it answers for the person, on the approval page
too.

**Control.** `exchange: denied` (or `limited` with `exchange_scopes`) on the family, in the configuration or in
`DeviceScopeFamily`. **Set `denied` on every family that opens secrets.** The default stays `allowed`, so an upgrade
protects nothing by itself. Every way to a token of such a family:

| Way | With `denied` | With `limited` |
| --- | --- | --- |
| `POST device/exchange` (and `DeviceFamilyExchangeService::exchange()`) | refused `approval_required`, nothing minted, nothing rotated | the named scopes only; more is cut down; none left: `approval_required` |
| `POST device/code` + approval + `POST device/token` | the person ticks that very family in its own box, never ticked beforehand, also when it is the only one | the person approves the family; every scope |
| Your own code calling `DeviceAuthorizationService::approve()` | left out unless `$confirmed` names the family; nothing else left: refused `scope_family_not_confirmed` | the person approves the family; every scope |
| `device/code` with a Bearer link token (a family added to a device) | the same approval, by the link token's owner only; the link gives nothing by itself | the same |
| `POST login` | `time` tokens only, always | the same |
| A token of another family, a desktop update credential | cannot exchange (`403` / `401`) | the same |
| Renewal by use (`clients.session_sliding`) | the same token, never more scopes, up to `session_absolute_ttl` | the same |
| Your own code calling `ClientAuthService::issueFamilyToken()` | not covered: ask the person first | not covered |

- **Issued tokens.** The setting is a rule for new tokens: a token issued before keeps working and is still renewed by
  use. When you turn it on for a family that the exchange already gave, deploy the setting on every server first, then
  revoke those sessions: a server with the old setting would give new ones. An exchange that was waiting for its lock
  obeys the setting it reads under the lock. A device request approved while the family was still `allowed` gives its
  token when the device fetches it, also after the change: wait for the request lifetime (`device_flow.code_ttl`) after
  the deployment before you revoke, or revoke again once it has passed.
- **The page obeys the setting of now (2.14.0).** The approve form carries the families it showed as needing a
  confirmation; when the setting changed since the page was shown, the request is shown again as it is now and nothing is
  decided. A box ticked beforehand (the family was `allowed`) never confirms a family that is `denied` by then, and an
  Approve without the box never grants a family that needed one. `approve()` compares the list again under the request's
  lock, with the setting it grants by. A page shown before 2.14.0 has no such list: it is shown again when a family of the
  request needs a confirmation now (so a page shown while a family was `denied`, sent after the upgrade and after the
  family became `allowed`, still approves it: the person saw it and pressed Approve). Host pages pass the list to
  `approve()` themselves ([USAGE](USAGE.md#your-own-approval-code)).
- **Only the owner decides a linked request (2.14.0).** A request that a device linked with a token can be approved or
  denied only by that token's owner; another signed-in person who has the code gets `device_link_mismatch`, and their
  approval or denial changes nothing (up to 2.13.0 either denied the request).
- **The confirmation is the host's word.** `approve()` cannot see what the person did: whoever fills `$confirmed` answers
  for it. Fill it with what the person ticked or answered for that family, never with the families they may use or the
  ones the app asked for ([USAGE](USAGE.md#your-own-approval-code)).
- **A request ends with its device.** A request started with a Bearer link token can be approved and fetched only while
  that device has a live session (a desktop update credential is none). So a thief who linked a request with a stolen
  token loses it when the person revokes the device, approved or not; the credentials created for it are revoked and
  audited `device_session_ended`. The device gets `expired_token` and the person sees the text of an expired request:
  neither learns more. A request that no device linked has nothing to check. Not checked with a token store that does not
  implement `DeviceClientTokenRepositoryInterface`; a store that leaves `ClientSessionRecord::$expiresAt` null counts an
  expired session as live until it is deleted. Any live session of the device counts, also of another family. Since
  2.14.0 an Approve that finds the device ended removes the request at once (it holds no credential yet), and the link to
  another person's token is checked before the device, so nobody learns whether another person's device is still signed
  in. Ending a device with two `time` sessions also ends the token that a fetch through the other one was writing
  (2.14.0, PostgreSQL: the cascade reads the device's sessions again until none is new; the same for its desktop update
  credentials). "Sign out everywhere" (`revokeAllForUser()`) likewise ends a token being written at that moment (2.14.0;
  up to 2.13.0 on PostgreSQL such a token could stay valid). On MySQL and MariaDB these calls can instead fail with
  `TransientStorageFailure` (nothing deleted): retry.
- **The name is a claim.** `clientName` is chosen by whoever starts the request. Control, format (direction, zero width),
  private-use and unassigned characters and line separators are removed when it is stored and again when it is shown, so
  requests stored before 2.13 are covered; the page puts it in quotes as what the app calls itself, and turns quotation
  marks inside it into apostrophes. Since 2.14.0 the characters that render blank (Hangul and Braille fillers, the
  combining grapheme joiner, variation selectors) go too, more double-quote look-alikes become an apostrophe, several
  apostrophes in a row become one, the length cap leaves no space at the end, the name is in Unicode form C with at most
  two combining marks per character and single spaces, and a name stored by an older version is
  cleaned before it reaches your minter and the token row. Names of sessions issued before stay as stored. It can still be
  a lie in plain words: the page also shows the network and the time.
- **No downgrade.** An exchange never revokes the device's token of a refused family, nor one that holds more than a
  limited family's exchange gives. A custom token store whose `findDeviceSessions()` leaves
  `ClientSessionRecord::$scopes` null cannot tell: there a limited family rotates every token of the device, as before. A
  stolen `time` token can so end an approved token of a limited family, never gain its scopes; a denied family is not
  affected.
- **What the answer tells.** `approval_required` is given only after the person's own refusals, so it says that the family
  is registered and the person may use it: what the grant itself told before, and what `GET me/capabilities` lists for
  the same token (that route for the request's tenant context, the exchange for any of them, as before).
- **Fails closed.** A scope the family does not have, an empty list or a list without `limited` never means "everything":
  the container build fails (a provider's family throws). A family gone between the checks is `unknown_family`.
- **Audit.** `device_denied` with reason `approval_required`, the family and the device key; many of them for one device
  are worth an alert.
- **Residual.** The approval is as strong as the person's web session: a thief who also holds that session can approve.
  Put a re-authentication in front of the approval page for such families. A stolen `time` token can still start a device
  request linked to the device, so the page may ask the person about a request they did not start: hence the unticked box
  and a page that does not call the device a known one.

## Voiding imported time (2.9)

`imports.voidable` (off by default) lets a manager **void** imported time (ClickUp, Jira, …) instead of deleting it
(owner rule: tracked time is never deleted). The row stays, listed and exported with who, when and why, and counts in
no total; only an explicit restore makes it count again.

- **One entry** (`TimeEntryVoidService::void()` / `unvoid()`): a new access-check action `void_imported` (change kind
  `void` / `unvoid`), **denied by default** for everyone, admins and the owner included; the host grants it through
  `TimeEntryAccessCheckEvent` / `TimeEntryIdAccessCheckEvent`, and a listener never widens an entry without a task across
  tenants. The entry is locked and read again (same owner or person, still imported, not anonymised); the period lock
  applies (`409`, `period_locked` for an ownerless entry). Reason at most 255 characters. Edit, resume and correction of
  an imported entry stay refused.
- **In bulk** (`ImportedTimeEntryVoidService`): every imported entry of one external source (exact match), optionally
  of one task, owner or person, and of one tenant scope (`ImportedTimeEntryCriteria::$scopeKey`, byte for byte; an entry
  without a scope never matches a scoped criteria). **Denied by default** (audit ZHK-L3): each call dispatches
  `ImportedTimeEntriesVoidAccessCheckEvent` (`nowo_time_track.time_entries.imported_void_access_check`: the actor, the
  criteria, the direction) before anything is read and is refused `TimeEntryVoidRefusedException::FORBIDDEN`, with
  nothing written, unless a host listener grants it after its own check (manager of that board / person, in that
  tenant — narrow the criteria with `scopeKey`). No grant is asked per entry; the service skips (counts) anonymised
  entries, entries of a locked or submitted period and entries already in the target state. Batches of at most 500, each one transaction with the rows locked and read again. The resume cursor is
  signed (HMAC-SHA256 with `kernel.secret`) and bound to the criteria (its scope key included), the direction and the
  actor: a cursor of another call, actor or scope is refused, so it cannot be used to reach entries the host did not
  authorise; the access check runs again for every batch.
- **Imports keep the void.** The writer never clears `voidedAt` / `voidedBy` / `voidReason`; a removal upstream keeps a
  voided row (a void committed between the removal's read and its `DELETE` wins).
- **Events** (`TimeEntryVoidedEvent`, `TimeEntryUnvoidedEvent`, `ImportedTimeEntriesVoidedEvent`) carry ids, counts and
  the reason the manager typed (the host should store its length, not the text, if it audits off-site); never a
  description, a task title or a person's name.

## Season in GET me (2.17)

- **Off by default.** Without `client_api.season.provider` nothing changes. With it, `GET me` carries a seasonal scene
  and greetings from the host's `Client\ClientUserSeasonSourceInterface`. Nothing about the season is returned before
  sign-in: `GET me` needs a valid time token and every check of the client API (account, credential state, context,
  module, rate limit) runs before the source is asked; no other route exposes it.
- **No third-party tracking.** Image URLs are published only as absolute https on the client API origin
  (`client_api.task_url.origin`, else the request origin) or on an exact origin of `client_api.season.allowed_origins`
  (default none). `http:`, `data:`, `javascript:`, protocol-relative `//host`, other hosts and ports, userinfo,
  fragments and `..` segments (also percent-encoded) are refused, so a host mistake cannot make every client fetch an
  image from a third party (privacy) or break the clients' CSP `img-src`. A refused scene drops the whole season; a
  refused ornament is sent as `null`. Same origin rule as the task URLs of `ClientTaskPresenter`. Clients may restrict
  origins further (the desktop client: the host application origin only).
- **Plain text.** The greetings and `scene.alt` are cleaned of control, bidi and zero-width characters (the `daysOff`
  label rules) and capped (120 / 150 characters, 480 / 600 bytes); nothing is HTML-escaped (the value is JSON) and the
  clients render them as text only. An SVG ornament is rendered with `<img>` only, never inline. `greeting` may hold the
  first word of the person's display name (as `displayName` already does); `greeting_anonymous` never does, for the
  lock screen (and may be `""` since 2.17.1). Clients keep both in memory only.
- **Asset URL origin.** Without `client_api.task_url.origin`, relative asset URLs, and absolute ones accepted as
  same-origin, follow the request Host; set `task_url.origin` or `framework.trusted_hosts`.
- **Never fails the response.** A source that throws omits the key; the warning carries the exception class only
  (its message may hold host data). Drops are logged with a reason and no value (no URL, key or text).
- **Bounded.** `validUntil` at most 31 days ahead (a longer one is dropped, not clamped), so a forgotten season expires
  on the clients. The source is asked at most once per successful `GET me` and the bundle's checks are constant-time.
- **Worker mode.** The presenter and the value objects are immutable and keep nothing between calls; the request origin
  is read per call. The host source must keep no per-user state in its properties.

## Scopes a person may hold (2.16)

- **Host hook.** Since 2.16.0 `Client\ClientScopeVisibilityInterface::visibleScopes(string $userId, array
  $requestedScopes): array` says which of the scopes a device request asks for the person may hold (e.g. `chat:support`
  for support agents only). The default, `AllowAllClientScopeVisibility`, shows every scope (as up to 2.15); a host
  aliases the interface to its own service.
- **Shown and granted alike.** The approval page shows only the visible scopes, and `approve()` asks the hook again
  under the request's row lock, after re-reading the request, and keeps only those scopes in the request before it is
  saved: the host credential (`DeviceCredentialRequest::$scopes`) and the token the device fetches hold no hidden scope.
  The approve form carries the scopes the page showed per family (hidden field `shown_scopes`, in the CSRF-protected
  form; not signed: an edited value can only narrow); under the lock only scopes that were shown **and** are still
  visible are granted, so a scope the host allows after the page was shown is never granted unseen (audit ZPK-2). A forged value can only narrow (it is
  intersected with what is visible now); a request that asks for a hidden scope gets the rest, or nothing. Host pages
  pass `$shownScopes` to `approve()` (null = every visible scope).
- **Nothing visible.** A family with no visible scope left is refused like a family the person may not use
  (`scope_family_not_granted`, audited `device_denied` per family): the page shows "not granted" and denies the
  request; `approve()` throws `DeviceAuthorizationRefusedException`. No 500. A database failure of the hook is not
  this case: it follows the house storage-failure handling (409 `unavailable` for a transient one, else 500), and
  nothing is issued.
- **Fail closed.** A hook that throws hides every requested scope of that family: nothing of it is granted. A warning
  is logged with the action `scope_visibility_failed`, the family and the exception class, never the person, the
  message or a scope list. A return value that is not an array (a `TypeError`) counts as a throw. A **database**
  failure (`Doctrine\DBAL\Exception`, `TransientStorageFailure`) is not "hidden": it is rethrown, so the locked unit
  it may run in rolls back (or is replayed) instead of going on after a failed statement (audit ZPK-1). The hook
  must be read-only: no writes and no locking reads (`FOR UPDATE` / `FOR SHARE`). A user without an id sees nothing. Values the hook returns that the request did not ask for
  are ignored (the hook can never add a scope).
- **At the token fetch.** When the device fetches an approved token (`device/token`), the hook is asked again, with the
  other grant checks (inside the poll unit under the request's lock for a request of several families; just before the
  consuming unit for one family, like the capabilities check): a role lost between Approve and the fetch narrows the
  token, and nothing visible refuses it (`access_denied`, audited `scope_family_not_granted`, its credential revoked)
  (audit ZPK-3).
- **Every path that issues scopes.** The device token exchange asks the hook too, under the time token's row lock with
  the other exchange rules (after `exchange: limited` / `exchange_scopes`): each family keeps only the visible scopes,
  and a family with none left (or whose check failed) is refused `not_allowed` and mints nothing. Rotation follows the
  2.13 rules: only when the exchange gives the family a token is the device's previous token of the family replaced
  (one that holds a now-hidden scope then gives way to the narrower one); when the family is refused (every scope
  hidden, or a failing check), and in a `limited` family for a device token holding more than `exchange_scopes`, the
  device's tokens are kept with their scopes (see **Issued tokens**). `POST login` grants only the visible `time`
  scopes (after removing `monitoring:write`); none left, or a failing check, answers `403 module_forbidden` and issues
  no token (`request_denied`, reason `module_forbidden`, audited). So a hidden scope is never issued on any bundle
  route. A host route that calls `ClientAuthService::issueFamilyToken()` itself must ask the hook itself.
- **Issued tokens.** A token keeps its scopes when the person loses the role later (accepted by the owner,
  2026-12-24); revoke it (`ClientTokenRevoker`) if the role change must take effect at once.
- **Worker mode.** Nothing is kept between calls; the hook must be read-only and keep no request, user or tenant state.

## Session windows per family (2.15)

- **Shorter windows for a sensitive family.** Since 2.15.0 a family may set its own idle window and cap
  (`scope_families.<key>.session_idle_ttl`, `session_absolute_ttl`; e.g. `vault`: 7 days unused, 30 days after
  approval). They only shorten: the shorter of the family value and the `clients.*` value is used, so a mistake in a
  family window never lengthens a token. Unset, nothing changes.
- **Applied everywhere a token is accepted.** At issue (device flow and device token exchange), on each slide (the
  same conditional update, only forward) and on each request: `ClientAuthService::findToken()` refuses a token past
  its family's cap, or unused for longer than its family's idle window, with the same `401 invalid_token` as an
  unknown or expired token (no oracle). The check is computed from the row on each request; nothing is kept between
  requests (worker mode).
- **Per device, not per token (exchange).** With `device_flow.exchange` on and the family's `exchange` not `denied`, a
  device can get a new token of the family from its `time` token. Such a token inherits the start of the device's
  session of the family (`origin_issued_at`: the latest start among the device's live tokens of the family; without
  any, the start of the `time` token) and the device's last use of the family. The cap counts from that start and the
  idle window from that last use, so the exchange never starts the windows again. Past them the exchange answers
  `approval_required` for the family, mints nothing and keeps the device's tokens of the family, so a second exchange
  answers the same. Only an approval (device flow) starts a new session of the family. Residual: once the device
  holds no token of the family (purged, signed out or revoked), an exchange starts a new idle window (never a new cap, which still counts
  from the `time` token's start). For a limit that only an approval resets, set the family's `exchange: denied`.
- **Only accepted requests count as use.** The last-used time is written only for a request that passed every check
  (account, credential, rate limit, family, scope, context, module): a client that keeps calling with a refused token
  (`403 module_forbidden`, `insufficient_scope`, `429`) never keeps a family's idle window open.
- **Tokens issued earlier.** A window set or shortened later applies at once to the family's existing tokens: they are
  refused once past it, without a migration or a revocation. Their stored expiry is not rewritten (no write on read),
  so session lists and `purgeExpired()` still use it; revoke them if the list must show the change at once. Rows from
  before 2.15 carry no start: their own issue time counts.
- **Idle time.** The last use is refreshed at most every 5 minutes, so the idle window is counted from up to
  5 minutes earlier (a token is refused early, never late). A family idle window is therefore at least 600 s: a
  shorter one would end tokens in active use between two refreshes. A token never used counts from its issue time.
- **Registry failures fail closed.** A provider that throws while a token of its family is checked refuses the token
  (`401 invalid_token`, logged once at error level with the family and the exception class, never the token or the
  person); the expiry does not slide. A token of `time` never asks the registry.
- **Not affected.** The `time` family and the desktop update credential keep their own lifetimes; a family that is no
  longer registered keeps its stored expiry (its requests are refused for the family anyway).

## Sliding sessions and multi-family approval (2.7)

- **Sliding expiry (opt-in, `clients.session_sliding`, off by default).** When on, a used token's expiry moves to
  min(now + `session_idle_ttl`, issued + `session_absolute_ttl`) at most once per 5-minute last-used refresh, and only
  at the very end of the guard, for a request that passed the account check (user checker), the credential check
  (`ClientCredentialStateInterface`), the per-token rate limit, the family, scope, context and module checks: a disabled
  account, a revoked credential or a refused request never extends its token, even while its row still exists. The
  public `ClientAuthService::resolveToken()` / `resolveUser()` refresh the last-used time only and never slide. One
  conditional `UPDATE … WHERE expires_at > now AND expires_at < new` never revives an expired token, never touches a
  deleted (revoked) one and never moves an expiry backwards or past the cap. The cap counts from the immutable issue
  time, and with sliding on the initial expiry is capped too, so a stolen token is usable at most
  `session_absolute_ttl` after sign-in; revoking the credential or "sign out everywhere" still ends it at once. All
  lifetimes are bounded to 10 years (no date overflow); provider values are clamped, an idle window above the cap
  fails closed to the cap. Keep the servers on NTP and in one time zone.
- **Several families, deny by default.** `device/code` drops unknown families and scopes (it never widens a request);
  with a link token it drops the families its owner may not use. At approval each offered family is approved only when
  ticked by the person, still registered and granted by `ClientCapabilitiesResolver::canGrant` for **the approving
  person**, re-checked under the request's row lock; a host page that calls `approve()` without `$families` approves
  only the request's own family, so it can never grant a family the person was not shown (since 2.13 not even that one
  when it needs a [confirmation](#families-the-exchange-may-not-give-213)). At each family's exchange
  the account, the registration and the capability are checked again (refusal: `access_denied` for that family, its
  credential revoked best effort, audited `device_denied`). Each family gets its own host credential, revocable on its
  own, and its token is handed out once (no replay). The approval page, CSRF, framing headers, user-code lookup limit
  and per-IP limits are those of the single-family flow; a host's re-authentication (2FA) in front of its approval page
  applies unchanged. A family that may no longer be approved when the form is posted (the list changed, or a forged
  value) shows the request again; nothing is decided. Every refusal and denial is audited once per offered family. Host
  credentials minted for a family (or a single request) whose token was never fetched are revoked, best effort, when
  the request expires (`device/token` on the expired code, the capacity purge of `device/code`,
  `nowo:time-track:client-tokens:purge`; audited `device_denied`, reason `device_code_expired`). Since 2.7.1 (audits
  ZGC-L1, ZGC-L2) each expired request is locked and read again before its credentials are revoked (after the commit),
  every expired approval is revoked (in batches, not the first 500 only), no token is handed out after the expiry, and
  a token fetched just before is never revoked.

## Client capabilities (2.4)

Since 2.4.0 (host application spec 262 block B), with `client_api.capabilities.provider`:

- **Grant only what the person may use.** The device flow asks the provider before granting a family (the approval
  page, `DeviceAuthorizationService::approve()` under the request lock, and again at the exchange); a refused family is
  never shown, never minted and the request is denied (`device_denied`, reason `scope_family_not_granted`). `POST login`
  grants `time` only to a person who may use it (`403 module_forbidden`, audited as `request_denied`).
- **Checked on every request.** Every client API request of a family token (time routes, `ClientFamilyTokenAuthenticator`)
  asks the provider last, with the request's context: refused answers `403 module_forbidden` (audited). The token is not
  revoked, so a temporary loss does not sign the device out; to cut a device off for good, revoke its session.
- **Fail closed.** A provider exception counts as "may not use" (logged without personal data). The provider must be
  read-only and keep no per-request state (FrankenPHP worker mode).
- **No oracle.** `module_forbidden` names only the token's own family. `GET me/capabilities` answers about the token's
  own person only; it skips the module check (so a device can learn it lost a module) but keeps every other check.
- **What stays the host's job.** Per-scope rules inside a module (read-only members, per-conversation or per-board
  access) are enforced by the host and the owning bundle on every call; a family API with its own guard must answer a
  lost permission as `403 module_forbidden`, not `401`.

## Scope families and tenant context (2.2)

Since 2.2.0 (the desktop client BD-2, the host application constraints R3, R4, R7):

- **One family per token, deny by default.** A token carries one scope family. The time API guard refuses every token
  whose family is not `time` (`403 insufficient_scope`, audited as `request_denied` with reason `scope_family`), including
  on the routes that need no scope (`GET me`); `ClientFamilyTokenAuthenticator` refuses every token whose family is not
  the API's (a `time` token never opens the chat API). An unregistered family or scope is refused at `device/code`
  (`400 invalid_scope`), a request never mixes families, and a family other than `time` has no default scopes. A family
  removed from the registry stops its tokens at their next use (the authenticator only serves registered families),
  and a pending or approved request of such a family (or with a scope no longer in it) is refused at approval and at
  the exchange, under the lock, and never shown on the default page (audit ZBV-L1). Registering the family again revives
  its unexpired tokens: revoke them first if that is not wanted.
  The family is compared in PHP (`===`), never in a SQL `WHERE`, so no collation can widen it.
- **No new way to get a token.** Family tokens are issued only through the device flow, after the signed-in user's
  approval on a page that names the family (one family per approval); the password `login` always issues `time`
  tokens. Since 2.9 the opt-in [device token exchange](#device-token-exchange-29) issues them without that page, except
  for the families that [limit or deny it](#families-the-exchange-may-not-give-213) (2.13). The time API's `logout` revokes `time` tokens only; a family API revokes its own through
  `ClientFamilyTokenAuthenticator::revoke()`.
- **Same checks for every family.** The family authenticator runs the time API's checks in the same order (per-IP and
  per-token limits, account status through the user checker, the host credential state on every request) before the
  family, the scope and the context; every refusal is audited with the family (`ClientApiEvent::$scopeFamily`).
- **Device key linking.** `device/code` may carry the Bearer token of the same device so the new family token joins its
  device row. The presented token must pass the full token checks (`401 invalid_token` otherwise), and the request
  stores the **owner** of that token (`link_owner_id`): only that user may approve it. Another user's approval is
  refused under the request lock (up to 2.13.0 the request was denied; since 2.14.0 it stays pending for its owner),
  nothing is minted and the refusal is audited
  (`device_denied`, reason `device_link_mismatch`; audit ZBV-M1, unreleased code). So a device key only ever groups
  the sessions of the user who owns it.
- **Credential minting.** A credential minter that does not know families can never mint a non-`time` credential (the
  approval fails and nothing is issued); the default opaque issuer mints `time` credentials only, and the build fails
  when a family other than `time` is registered without a `ClientFamilyCredentialMinterInterface` (audit ZBV-I1).
  Since 2.2.1 (audit ZBV-v-I2), an exchange refused after the approval (account disabled, family unregistered) is
  audited as `device_denied` with the credential id, and a minter implementing `OrphanedCredentialRevokerInterface` is
  asked to revoke that credential, best effort, after the refusal is saved. Erasure also deletes the requests linked
  to the erased user's token (`link_owner_id`, audit ZBV-v-I1).
- **Tenant context.** The context header is checked by the host `ClientContextPolicyInterface` on **every** request
  (no cache): unknown, revoked and non-existent contexts all answer the same `403 context_forbidden`; a malformed value
  (over 128 characters, non-visible ASCII) never reaches the policy; a policy exception fails closed (logged with the
  exception class only). The policy is read-only by contract: the bundle never writes the user's stored web context.
- **Worker mode.** Families and contexts are resolved per call; nothing about a request, user, token, family or tenant
  is kept in a service (`ScopeFamilyWorkerModeTest`: two people, two contexts, two families and a revocation in one
  kernel; flat memory over 1,000 steps).
- **Rollback.** The 2.2.0 `*-down.sql` scripts delete the tokens and the device requests of other families first: 2.1
  has no family check and would accept them as time tokens on the routes that need no scope (audit ZBV-L2).
- **Context and idempotency.** The allowed context key is part of the idempotency body hash, so a key reused under
  another context is a mismatch, never a replay of the other context's answer (audit ZBV-L3); answers carry
  `Vary: <context header>` when a policy is on (audit ZBV-I4).

## Reports

- Managers access team data via `TeamDirectoryInterface`
- `TimeEntryAccessCheckEvent` for custom ACL
- Bounded list (REQ-PERF-001): the reports page shows `reports.page_size` entries per page (default 50, max 500),
  paged in the database by `DoctrineOrmTimeEntryRepository`; out-of-range `page` values are clamped to the existing
  pages; the period is capped at 366 days

## Imported entries (1.11)

| Threat | Control |
| --- | --- |
| Imported time edited into worked (payroll) time | Read-only by source; `canEditEntry()` is false before any listener runs; no timer events; excluded from the backdate overlap clamp; `isLive()` / `findLiveByUserAndPeriod()` for host registers |
| One tenant's import overwrites another's entry, or time moves silently between users | The writer refuses an owner change (`ImportedEntryOwnerMismatchException`); the external source carries the host scope; removals match the source exactly, never by prefix |
| Duplicates on re-sync | Unique `(external_source, external_id)`; unchanged rows are not written; two rows for one identity in a batch are refused. A unique violation from a concurrent run rolls the whole flush back (nothing half-written); the batch is then re-read once (the raced row becomes an update, new rows are created with their owners re-attached, the owner check still applies). It fails closed instead, rethrowing the unique violation for the host to retry the slice, when no `ManagerRegistry` is wired (the entity manager stays closed) or the call runs inside a host transaction |
| Malformed input from the source tool | Ids pattern-checked; title and description must be valid UTF-8; controls and bidi overrides stripped (title on one line, ≤ 255); descriptions kept in full (no cap; bounded only by what the host's HTTP client accepts); since 1.12 start year ≥ 1970 and end ≤ now + 1 day |
| Task title leaked to an owner without access | Imported entries of a task the owner cannot track show the translated *Task not visible* in the API, export (JSON / CSV) and reports. The stored `taskTitleSnapshot` is never masked: host template overrides (including a surgical `nowo_ui_list_row` override) must use `hidden_task_entry_ids`, and host lists and exports must call `TimerService::hiddenTaskEntryIds()` and `toArray(false, …)`. Since 1.12 the description of a masked entry is hidden too. Masking follows what the entry owner may track, not the viewer |
| Imported-entry reads bypass a host store or decorator | Since 1.12 the imported-entry store (`ImportedTimeEntryStoreInterface`, 2.0) resolves to the configured `TimeEntryRepositoryInterface` service and fails closed (`LogicException`) when it does not implement the interface |
| Time lost when tasks or boards are deleted | `time_track_entries` has no foreign key to tasks or boards: entries keep their `task_id` and snapshots and simply stop being linked. The bundle never calls `remove*()` itself |
| Deleting imported time without authority | Single deletion needs a `delete_imported` grant (default deny); bulk removals are host calls after its own check; never a side effect of deleting tasks or boards. Since 2.9.0 the bulk void needs a grant of `ImportedTimeEntriesVoidAccessCheckEvent` (default deny, once per call) |
| Personal data in logs | The writer logs counts and the scope kind only, never descriptions, titles or ids of people |
| Bulk removal of a deleted user's locked time | Since 1.15 `isRowBlocked()` follows the deleted user's id in `person_ref`; a row with no identity is kept while timesheets are on |

## Timesheets, balance and lock (1.13)

| Threat | Control |
| --- | --- |
| An approved period changed afterwards (listener, admin, import, host shortcut) | `PeriodLockGuard` on every bundle write path (timer start / switch / idle, import writer outcome `locked`, imported removals, ledger); `canEditEntry()` / `canDeleteImportedEntry()` re-check the lock **after** the listener; null-scope entries are checked against every scope; only an audited reopen with a reason unlocks. Host code that writes entries must call the guard (UPGRADING) |
| Self-approval | Refused for everybody, `security.admin_roles` included; `allow_self_approval` cannot be enabled |
| Approving something else than what was submitted | Entries hash at submit, recomputed at approve (`stale`); the submitted period is soft-locked for the owner; optimistic `version` + unique `(timesheet_id, seq)` make concurrent decisions fail (`conflict`) |
| Cross-tenant leaks (approver in A, member in B) | Every decision goes through `TimesheetAccessGuard`: scope must be one of the actor's scopes, approvers per scope from the host provider, admin roles see nothing unless `admin_roles_view` or approver; others' timesheets answer `not_found` exactly like non-existent ids; the approval queue lists `reviewableUserIds()` of a scope of the approver only |
| Look-alike scope keys (`acme` / `Acme` / `àcme` / `acme `), REQ-SEC-006 | Since 1.24.1 the `scope_key` columns use a binary NO PAD collation on MySQL / MariaDB, every store re-checks the scope key with `===` before `LIMIT`, and keys with edge spaces, other blanks, control, format or invisible characters or invalid UTF-8 are refused before any write (UPGRADING "To 1.24.1" has the detection queries and the `ALTER`) |
| Audit tampering | Timesheet events and ledger lines are append-only (no update / delete in the repositories, only the retention purge), SHA-256 chained over canonical JSON; `timesheets:verify` names the first broken link; hosts may add triggers |
| Approvers seeing more than needed | Totals per task; task titles masked when the approver cannot see the task; notes only with `approver_sees_notes`; no activity, idle or device data in timesheets |
| Personal data in logs / events | Ids, codes and counts only; comments and reasons never in events or logs (a `hasComment` flag) |
| Task time presented as the legal register | `legalRecord: false` / `source: task_time` on every balance payload and component unless the host source is its register |
| Workday replay / forged times | `Idempotency-Key` required (24 h replay, `idempotency_mismatch` for another body), `occurredAt` not in the future and at most 72 h old; the register logic stays in the host |
| Old tokens gaining new powers | `workday:*`, `balance:read`, `timesheet:*` are never granted by default (a token without stored scopes keeps the pre-1.13 set) |
| Unbounded balance computation (DoS, audit GB-M1) | The request range is not the only bound: the running balance is computed from `working_time.balance.start_date` (or the last locked timesheet) to the end of the range. `WorkingTimeBalanceService::report()` refuses dates outside 2000-01-01 – 2099-12-31 and ranges ending more than 366 days after today, and never computes a span longer than 3660 days (ten provider calls; null + a `balance_span_exceeded` warning instead). `GET balance` additionally caps the range at 92 days; `GET timesheets?period=` accepts keys in the window up to the next period only (404 otherwise). Hosts with an old `start_date` lock timesheets (their snapshots restart the running balance) or move `start_date` forward |
| Rows created by reads (audit GB-L1) | `GET me` never writes; `GET timesheets` / `TimesheetService::view()` create the owner's row lazily only for the current and the previous period, any other period is an unstored draft (`id: null`). Rows are otherwise created by submit and auto-lock |
| Imported-entry masking bypassed (audit GB-M2) | `GET timesheets` and the week-grid component mask imported entries whose task the owner can no longer see (title and description, `taskVisible: false`), as `GET entries` / `GET export` do since 1.11 — for the owner too |
| Cross-site posts of approver actions (audit GB-L2) | `TimesheetFormHandler` checks the posted `_token` itself with the CSRF token manager (`nowo_time_track_timesheet` / `nowo_time_track_ledger`), whatever the host's `framework.form.csrf_protection` says; without a token manager (`symfony/security-csrf` + `framework.csrf_protection`) every post is refused. Owner actions act only on the actor's own period |
| Components rendering data the host should not show (audit GB-I2) | The week grid and the ledger table check `canView()` for the viewer (`not_found` otherwise) and the ledger table drops lines of another owner or scope. Still, obtain timesheets through `TimesheetService::find()` / `view()` and lines through `BalanceLedger::linesOf()` |
| Ledger write flooding (contract §11.4, audit GB-L6) | **No web rate limit in 1.13**: ledger writes come from authenticated approvers through host routes and are audited and chained. Hosts **must** put a per-actor `RateLimiter` on their ledger (and decision) routes |
| Ledger chain forks and retention (audit GB-L3, GB-L4) | Unique `(owner_ref, scope_key, prev_hash)`: a concurrent append is refused (`conflict`) instead of forking the chain. Since 1.16.2 that holds for a new chain's first line too: it stores a marker in `prev_hash`, because NULL does not collide. A chain that already has two starts from before 1.16.2 keeps them, `verify` keeps reporting it, and it cannot be repaired by hand because the hashes cover the rows; both lines are counted, and new lines go on from the newest. Since 1.17.1 (audit HT-L2, verified in Appendix IE) `verify` also follows the links from each start of such a chain and adds the lines not linked to the alarm (`the chain has N starts, and K line(s) are not linked to them`); before, it checked only each line's hash there. The bundle no longer writes NULL there, so a chain with two NULL first lines is from before 1.16.2 or a hand edit: list them after upgrading (UPGRADING) as your baseline. A retention purge removing the starts clears the alarm. The head is the line no other line follows, so a same-millisecond pair or a clock behind no longer sticks a chain, and a chain already stuck goes on after the upgrade. The purge deletes only a chain-order prefix and marks the first line kept (`purged_before`), so `verify` keeps working after a purge; since 1.17.1 (audit HT-L1) that order follows the links, not the `created_at` sort, so a line written on a clock behind is never cut out of the middle. Not covered in 1.13: the chain has no stored head, so deleting the **newest** lines by hand is not detected — use DB triggers (UPGRADING) or keep the `BalanceLedgerLineAddedEvent` ids in an external log |
| Scope back-fill changing approved periods (audit GB-L5) | `entries:backfill-scope` leaves entries of locked or submitted periods without a scope and reports them |
| Personal-data access (art. 15 / 20, contract §12.4, audit GB-L6) | `TimesheetPersonalDataExporter::export($ownerRef)` returns the person's timesheets with their audit trail and their ledger lines (no other person's id); hosts add it to their personal-data export next to the entries |
| Workday idempotency under concurrency (audit GB-I4) | The key check is check-then-act: two simultaneous posts with one key can both reach the provider, which receives the key and must deduplicate on it |

## Task effort on the client API (1.13)

`GET tasks` and the timer payloads carry `estimateSeconds`, `loggedSeconds` and `remainingSeconds` (owner decision
2026-11-05, audit GB-M3):

- `loggedSeconds` is the caller's **own** closed time on the task (live and imported entries).
- Only users who can **manage** the task see the total of **every** user. The bundle cannot know who manages a task, so
  this is denied by default (admin roles included): the host grants it per user and task by listening to
  `nowo_time_track.task_effort.access_check` (`TaskEffortAccessCheckEvent::grant()`; `TeamAccessGuard::canSeeTaskEffortTotal()`).
- A total over several people can still reveal one person's effort when only one other person tracked the task, which
  is why it is limited to managers. A provider that fills `TaskReference::$loggedSeconds` itself must apply the same rule
  (the value is shown as given, labelled by that rule).
- `loggedSecondsScope` (`own` / `all`) tells clients which of the two the figure is.

## Calendar suggestions and meetings (1.14)

| Threat | Control |
| --- | --- |
| Reading more of a calendar than needed | Primary calendar only, `[now − lookback_days, now]`; Google `fields` / Graph `$select` masks with no description, location, organiser, attendee identity or conference data; least-privilege scopes (`calendar.events.readonly`, `Calendars.ReadBasic`) |
| Storing event data | Events live only in memory during a sync (`CalendarEventView`: redacted debug output, serialization throws). A suggestion keeps the task, the time range and keyed HMAC references (`event_ref`, `series_ref`; per-user key derived from the kernel secret) — never a title, attendee, location, link, calendar name or provider id. Unmatched events are only counted |
| Tokens leaking | No token in the bundle: the host returns a `CalendarCredential` per sync (`#[SensitiveParameter]`; since 1.19 the token sits in a `SensitiveValue`, redacted in JSON, casts, `var_export()`, dumps and VarDumper — before 1.19 VarDumper and casts showed it (LZ-D1); not serializable); `credential_ref` is an opaque host id and never leaves the API |
| Hostile or compromised provider responses | GET only, constant base URIs (Graph next links only under the same base), no redirects, 10 s timeout, 2 MB per page, `max_pages`; errors stored as codes (`last_error_code`), never provider messages |
| Rate limits / provider abuse | A 429 waits once for a short `Retry-After` (≤ 5 s), then the sync stops with `rate_limited` until the next interval |
| Night-time processing (LOPDGDD art. 88) | The scheduled sync reads a calendar only inside its owner's working hours; unknown hours are never inside |
| Other people seeing calendar data | Connections, rules and suggestions are owner-only services; no approver, manager or admin path exists |
| Regex denial of service in user rules | Rules are literal substrings (`mb_stripos`), at most 120 characters and `max_rules_per_user` per scope; control and format characters refused |
| Meeting reader (1.19) reading more than the suggestions | `CalendarReaderInterface::meetings()` is called only by the host's own meeting sync (spec 210); the suggestions sync keeps the narrow masks above. The meeting views (attendee e-mails, description, location, join links) live in memory only (redacted debug output, serialization throws); the host keeps its minimal fields. Graph reads the body only with `calendar.microsoft_scope: Calendars.Read` |
| OAuth helpers (1.19) | PKCE `S256` only; state from `CalendarOAuthState` (≥ 32 unreserved characters, constant-time `matches()`, one use; LZ-I1); `https` redirect URIs (`http` only on loopback, no user info, no fragment; LZ-I5); token calls are `POST`s to constant URLs, 10 s, no redirects, 64 KB; tokens, verifier and meeting personal data behind methods, redacted in `json_encode()`, casts, `var_export()`, `var_dump()` / `print_r()`, Symfony VarDumper and the profiler's dump panel (LZ-D1; not the HTTP Client panel, ML-L1), Serializer and Monolog (LZ-L1), not serializable; client secrets passed as `%env()%` and kept out of the `nowo_time_track.calendar` parameter; errors are codes, never provider messages |
| Runtime OAuth apps (1.20) | `calendar.oauth.app_provider` read on every call, never memoised (REQ-RUNTIME-002); the client secret lives in `CalendarOAuthApp` and is read only through `revealClientSecret()` (redacted in `__toString()`, debug output, VarDumper and the profiler's dump panel, `json_encode()`, `serialize()`, `var_export()`, an `(array)` cast, Serializer, Monolog; unserialize throws; deliberate reflection on the internal wrapper, or a cast of that wrapper, still reads it — ML-I1); fail closed on a null / incomplete app or a provider exception (`not_configured`, no token call sent, the provider's message dropped, a warning with the provider name and exception class only — ML-I3); Google revoke needs no app and always runs (ML-L2); Microsoft tenants match `/^(?!\.{1,2}$)[A-Za-z0-9.-]{1,64}$/D`, else `common` (ML-I2); with a provider no static secret is compiled into the container; stored tokens never deleted by the bundle |
| Profiler (ML-L1, since 1.19.0) | **Never enable the Symfony profiler where real OAuth secrets or tokens are used.** In debug, the profiler's HTTP Client panel (`TraceableHttpClient` / `HttpClientDataCollector`) stores every token request body in plain text — `client_secret`, `code`, `code_verifier`, `refresh_token` — and the readers' Bearer headers; the value-object redaction does not reach it. Since 1.20 `calendar.http_client` can point the readers and token calls at a client the profiler does not trace |
| Leaving data behind | Revoke calls the host `revoke()` (token and grant) first, then deletes the connection, its suggestions and the user's rules in that scope; account deletion cascades; suggestions expire `suggestion_ttl_days` after the event |
| Titles in logs, events or exceptions | Logs and events carry ids, codes and counts only (marker-string tests over rows, logs and events) |
| Suggestions for events that are gone (audit GG-L3) | After a complete read of the window, pending suggestions of that connection whose event was not seen again (moved, cancelled, declined, key removed) are deleted; accepted and dismissed rows stay (the DELETE carries `status = pending`, so a row a concurrent accept decided is kept, delta GG-D-5). A read cut at `max_pages` deletes nothing |
| Sync starvation and batch aborts (audit GG-L5) | Due order is "never attempted, then least recently attempted"; a failure records `last_attempt_at` and backs off (2 × interval, doubling, at most a day; a reconnect clears it); outside-hours rows do not use the run limit; any exception of the host, the store or a listener is a per-connection `internal_error` (logged by class), so neither the batch nor `refresh=1` fails. Only connections of enabled providers are due; one whose provider was removed from `calendar.providers` is recorded as `not_syncable` with the same backoff, and a row met twice in one run is skipped (delta GG-D-1) |
| Hostile titles against the host key extractor (audit GG-I4) | Titles are cut to 1024 characters before `TaskKeyLookupInterface::extractKeys()` and rule matching; hosts MUST use linear-time matching (no backtracking regex) |
| Erasure and secret rotation (audit GG-I8) | `CalendarConnectionService::revokeAllFor($user)` revokes every connection (host token and grant first) in one call; call it before deleting an account (the database cascade alone does not reach the host). Rotating `kernel.secret` changes every `event_ref`: dismissed events are suggested once more |
| Duplicate or overlapping entries from concurrent requests (audit GG-L1) | `POST entries` and every accepted occurrence run the period lock check, the overlap check and the insert in one transaction holding the user's row lock (`SELECT … FOR UPDATE`, `UserSerialisedTimeEntryRepositoryInterface`; SQLite serialises writers). The `Idempotency-Key` is re-read and its answer stored under that lock, so a concurrent request with the same key replays; accept and dismiss re-read the suggestion under the lock, so it is decided once. A host replacement of the entry store without that capability keeps the race. A user the manager does not manage is locked by id (warning when no row can be locked, delta GG-D-2); the 201 answer is stored after the commit (delta GG-D-3) |
| Half-applied accepts (audit GG-L2) | One transaction per occurrence covers the entry and the accepted status; `TIME_ENTRY_CREATED` and `CALENDAR_SUGGESTION_DECIDED` are dispatched after the commit (a throwing listener of either is logged by class and does not undo anything or fail the request, delta GG-D-4); any exception of an occurrence is its own `internal_error` outcome and the others go on |
| Task ids of tasks the user cannot track (audit GG-L4) | `resolve-keys` leaves such keys out exactly like unknown keys (no task id, no title) |
| Client caches (audit GG-I1) | Calendar, suggestion and `POST entries` answers carry `Cache-Control: no-store, private` |
| Rate limiter properties (audit GG-I2) | Fixed windows on the shared PSR-6 pool: up to twice the limit across a window edge, increments not atomic (a few hits may be lost under concurrency), counted per token (a user with several tokens gets each limit per token); accept, dismiss and revoke have only the global per-token limit. Put a reverse-proxy limit in front where hard guarantees matter |
| `source: calendar` provenance (audit GG-I3) | `POST entries` accepts `source: calendar` from the desktop's local mode without a stored suggestion: it states the client's claim, not evidence of a real event. Only entries created by an accepted suggestion are backed by the bundle's own sync |
| Long on-demand refreshes (audit GG-I7) | `refresh=1` (once per 5 minutes per token) syncs inline: at most `max_pages` pages × 20 s plus one ≤ 5 s wait per connection. Keep `max_pages` low (default 10) or let the scheduled command do the work |
| Meetings API: reading someone else's calendar | No user parameter exists; unknown query parameters are refused (400 `unknown_parameter`); the provider receives the authenticated user only; `meetings:read` needs an explicit grant |
| Meetings API: personal data leaving through the client API | Field whitelist (JSON schema with `additionalProperties: false`); private events cleared even when the host leaks them; internal attendees `{id, name}` only, ≤ 50, never the caller; external attendees as a count; task links only for trackable tasks; titles cleaned and cut |
| Meetings API: hostile join links | `MeetingLinkDetector`: https, no user information, port 443 only, no whitespace / control / quote / angle-bracket / backslash characters, ASCII host on the allow-list (Teams, Meet, Zoom, Jitsi, Webex), ≤ 2048 characters; ChatKit 1.19 vectors plus look-alikes in tests |
| Meetings API: caches and logs | `Cache-Control: no-store`, `Pragma: no-cache`, `Vary: Authorization`, `nosniff`, no validators on every answer; nothing stored or cached by the bundle; the access log has status, count, dropped and duration only (join links often carry passcodes); provider exceptions answer 503 without their message and are logged by class |
| Meetings API: feature probing (audit GG-I5) | With the feature off (or no provider) the route answers 404 before authentication, so an anonymous caller can tell whether meetings are on for the instance; it learns nothing about any user. Kept on purpose (contract §22.2: off = 404) |
| Meetings API: polling abuse | 6 / min and 60 / h per token on top of the global limits; 429 with an integer `Retry-After`; clients respect `refreshAfterSeconds` |

## Entries with no user (1.15)

Audit status: Appendix HA (2026-11-06, PR #73): first audit at `39c0b06` Fail / High; re-verified at `38f5230`: **Pass (conditional) / Medium**. The only open Medium was accepted by the owner on 2026-11-06: a running timer is lost on any delete that runs no bundle code (bulk DQL, raw SQL, a database cascade from a parent table, code deleting `ActiveTimer` rows); hosts call `release()` or `stopForUserDeletion()` first. Tracked time already closed is kept on every delete path.

| Threat | Control |
| --- | --- |
| Tracked time lost when a user is deleted | `user_id` is `ON DELETE SET NULL`; `removeForUser()` is documented as re-association only |
| A rollback destroys tracked time or identities | Each down script refuses and changes nothing while an entry has no user, with the native clients' default options: one transaction on PostgreSQL, one atomic `ALTER` and forced strict mode on MySQL / MariaDB, `.bail on` and a transaction on SQLite. Proved by `.scripts/check-rollback-clients.sh` in CI. **Residual:** a non-CLI SQLite runner that carries on after an error can still lose data; the file says it must stop |
| One tenant's manager reads another tenant's former people | Nobody lists ownerless entries by default. `includeOwnerless($scopeKeys)` is set by a host listener and filters by `scope_key`; only `null` lists every scope, and an entry with no scope needs `null`. The client API never lists them. **Residual:** on a case-insensitive MySQL collation, scopes differing only by case match each other in this filter; keep tenant keys distinct regardless of case |
| One tenant takes another's former person through a crafted external id | A plain user row never takes an ownerless entry. A claim must name the stored reference and have exactly the stored scope, so a claim with a scope is refused on a row with none; a person row must match the reference, and the scope when the row has one. All compared case-sensitively in PHP |
| A sync rewrites a deleted user's hours | Entries of a deleted user or with no identity are frozen: `Unchanged`, nothing written. Only a claim by that same id reaches them, with the old and the new period checked |
| A re-created user with a reused id takes the old entries | A plain row is a mismatch; bringing them back needs an explicit claim |
| Task title leaked through an ownerless row | `hiddenTaskEntryIds($entries, $viewer)` asks about the viewer; without a viewer the row is masked. Host lists must pass the viewer |
| Stored XSS or a formula through an imported name | The name is cleaned to one line, controls, bidi overrides and every other format character stripped, cut to 255; Twig autoescapes it. Hosts printing `getPersonName()` must escape it, and a host writing a CSV from `export()` must use `TimeEntryCsv::cell()` |
| A contact detail stored as a name | A name holding an `@` is dropped, so also `Ana <ana@example.com>`, `mailto:…` and lists of addresses. A contact detail written without one is not recognised |
| A re-sync re-identifies an erased person | `anonymised_at` freezes the row and the hashed external id still finds it: every upsert is `Unchanged`, whoever it names. Exception: after an explicit manager removal of the row nothing remembers it, so a re-sync creates it again, with the name |
| Identity forged through a person reference | `user:` is reserved, whatever the case, and refused from hosts' `ImportedTimeEntryPerson`; the reference is never serialised by `toArray()` |
| Personal data kept after a plain delete | By default a delete keeps name, description and note, with no expiry of their own: the owner's rule keeps the hours, and it does not require keeping the person. The host chooses `retention.anonymise_on_user_delete` or calls `anonymiseUser()`, and sets a term with `anonymiseOwnerlessEndedBefore()` (GDPR art. 5(1)(e), to be confirmed by counsel) |
| "Anonymised" overstating the result | `anonymise*` clears name, reference, description, note and task title, and hashes the external id. **It is pseudonymisation unless the host has assessed it** (recital 26): task id, board, scope and exact times stay, because totals and tenant isolation need them, and in a small team they can single someone out; so do `billable`, `source`, `external_source` (which can hold a directory id) and `created_at`, and timesheets keep `owner_ref` and task totals (`totals.byTask`), which can re-link task time to an id. Whoever holds the remote id can recompute the hash, and whoever can enumerate a small id space can reverse it (the hash is unsalted: a 6-digit id took 0.36 s in the audit); resolving the id to a person still needs the remote system. **Accepted by the owner on 2026-11-06: `external_id` keeps this hash, a pseudonym, with no HMAC.** Do not anonymise entries a host uses as its legal working-time register within the legal term |
| Erasure holes | `anonymiseUser()` stops the running timer first, so a later delete cannot bring the person back, and it covers entries already released. **After a bulk DQL or raw SQL delete with no `release()`, no later erasure or export can find one person's rows**: only `anonymiseUnidentified()` reaches them, all together |
| Personal data with no export path | `FormerPersonTimeEntries::export($ref)` for a person with no account or a released user |
| Time in progress lost with the user | `remove($user)` stops the timer first through the normal stop. **Residual, by decision:** a bulk DQL `DELETE` of users, raw SQL, a database cascade from a parent table, or host code deleting `ActiveTimer` rows such as an eraser, loses it, with no row, event or log left, and with no cap on how long that timer ran. Such hosts must call `release()` or `stopForUserDeletion()` first. A timer started between `remove()` and the flush is lost too. A `SET NULL` on the timers table could keep the row, but a foreign key runs no code, so nothing could close it at the deletion: there would be only a sweep ending it at the last heartbeat, with no name or exact end, and every reader of `ActiveTimer::getUser()` would have to accept null. **Accepted by the owner on 2026-11-06: no `SET NULL` on the timers table; this residual stays documented and the DDL stays as it is** |
| `remove($user)` commits the host's pending work when a timer runs | **Residual, by decision:** `TIMER_STOP` needs a live user and its listeners flush (TaskBoard's task total), so it cannot wait for the host's flush. Inside a host transaction the stop and the delete roll back together; without one a failed delete leaves a stopped, marked entry and no time is lost |
| A failed delete changes a living user's rows | The name snapshot and `anonymise_on_user_delete` are written only after the flush's commit, in `postFlush`, so a delete that fails changes nothing on those rows. Loaded entries change inside the flush's transaction. **Residuals:** if the process dies between the commit and `postFlush`, or an entry is written for the user during their delete, rows stay with no name or reference, and only `anonymiseUnidentified()` reaches them, all together; with `anonymise_on_user_delete`, run it on a schedule, because nothing signals that this happened. A host `postFlush` listener that flushes, ordered before the bundle, has the same effect. A `remove($user)` from inside an `onFlush` listener, with nothing else to flush, can settle a living user's rows: do not remove a user inside a flush. Time is kept in all of these. |
| A locked period blocks an account deletion, or a late entry goes unseen | The stop is never refused, as for any stop; `TIMESHEET_LATE_ENTRY` tells the approver and the entry stays locked by the deleted user's timesheets, found by `owner_ref` |
| Ownerless time removed with no trace or inside a locked period | Removal is an explicit manager call: the single path needs a `delete_imported` grant, bulk calls need the host's check; locked rows are kept, and a refusal fires the event too. `TimeEntriesRemovedEvent` carries count, kept, seconds, people and actor, and the log counts and whether an actor was given. **Residual:** the bundle has no audit table, so hosts must store the event; `$actorId` stays optional for compatibility |
| `closed_by` forged | `start()` drops the reserved key |
| Malicious `privacy.url` opened by a client | `ClientPrivacyNormalizer` parses it and sends null unless it is absolute `http(s)` with a real host, no credentials, blanks, controls or backslashes; the warning carries no value |
| A host's entry store breaks every delete | The service fails only when used; the listener does nothing without the capability |

## Moving imported time between owners (1.16)

Audit status: Appendix HM (2026-11-07, PR #74): first audit at `30c00f9` Pass (conditional) / Medium; fixes re-verified at `6848136`: **Pass (good) / Low**, no open Critical, High or Medium. Residuals (Low): on MySQL 8 a sync into the moved source, or one next to it in sort order, can wait for the whole move or fail with a deadlock, with no time lost and the next run repeating it, so run big moves outside sync windows; on SQLite without foreign keys, `anonymise_on_user_delete` does not reach rows that were not loaded. A move refreshes managed `Timesheet` entities, so flush pending changes to them first.

Since then, Appendix HQ (2026-11-07, PR #75): **Pass (good) / Low** at `1fe4dd1`, no open Critical, High or Medium. 1.16.1 fixes the SQLite residual and reduces the MySQL one. Residuals (Low), all without time lost: on MySQL and MariaDB a sync's insert can occasionally still wait for the rest of a move (8 of 49 rounds here, up to 6 s for 10000 rows, no error), and creating a timesheet can wait for a move, also for an owner whose reference sorts next to the moved people, so keep running big moves outside busy hours. Since then, Appendix HT (2026-11-07, PR #76): **Pass (good) / Low** at `ad1de5c`, no open Critical, High or Medium. 1.16.2 fixes the two ledger defects present since 1.13: a chain stuck on `conflict` while `verify` says intact, and two concurrent first lines. Residuals (Low): a chain that already has two starts keeps that alarm, and while it does, `verify` does not check the links of that chain, only each line's hash; and a purge cutting through two lines whose chain order and sort order differ, which is rare, can make `verify` report lines as not linked, with nothing else lost. Both residuals are fixed in 1.17.1 (Appendix IE, Pass (good) / Info): `verify` follows the links from each start of such a chain and reports lines that are not linked next to the starts (HT-L2), and the purge takes its prefix in chain order (HT-L1).

| Threat | Control |
| --- | --- |
| Re-associating time deletes it | Moves only update the owner columns; there is no delete statement on that path |
| A move changes a closed period | A row in a locked or submitted period of its owner, or of the new user, stays and is counted, also for a deleted user's timesheets by `owner_ref` |
| A move or a claim crosses tenants | The row's scope must be exactly the target's, null included, compared in PHP; the scope is never rewritten, except by the two guarded 2.11.0 re-scopes, on claim and on release (next rows). With a scope provider it must also be among `scopesFor()` of the new user, so this is only as strong as that method. **With no provider the host vouches for the scope it passes,** and a null scope moves when none is passed: such a row has no tenant. A deleted user's reference only goes back to that id. Source, ids and references compare case-sensitively in PHP |
| A claim re-scope (2.11.0, provider mode) moves time out of the board's tenant | Only an entry with no owner, the claim's exact person reference, not a deleted user's, whose stored scope is not null and equals the claim's `scopeKey` byte for byte (PHP `===`, no collation). The target is **wherever the provider puts the claimant** for that task — a real tenant, or a personal fallback key for a claimant outside the board's tenant — and is accepted only when usable, among `scopesFor()` of the claimant and in the claim's `allowedTargetScopes` (null or empty: never; audit ZHZ-M1, fail closed). When the provider's lookup knows the stored scope as a real scope, it must also be among the claimant's `scopesFor()` (the 2.10 HM-M1 rule). **Host responsibility:** the claim's `scopeKey` authorises moving what is stored under it; claim or map only for users entitled to that board's tenant, and allow only targets they are entitled to. The bulk statement also requires no owner, the reference and the old scope; the entry is locked and judged again under the claimant's owner lock; the target period lock applies. Off with `imports.claim_rescope: false`, in `scope_mode: single`, without a provider and for writers built by hand |
| A release re-scope (2.11.0, provider mode, `moveToPerson()`) moves time into another tenant or leaves it listable by the former user | Only rows owned by exactly the `from` user (the store's locked read, owner compared again in PHP; never anonymised, never a deleted user's), whose stored scope is usable, equals byte for byte the provider's `scopeKeyForTask()` for that user and task and is among that user's `scopesFor()`. The target is the person's `scopeKey`: not null, usable, different, and **refused when the provider's lookup knows it as a scope** (no lookup: no release re-scope), so a release only returns to a bare import key, never into another real tenant. **Host responsibility:** pass the board's import key the person was imported under. The bulk statement also requires that owner, no person reference and the old scope; the former user's period lock is read in the stored scope and the guard's person-row rule in the target scope. These two guarded transitions are the only ones that rewrite a scope |
| A crafted id list moves other rows | Ids must be strings of the id pattern, so a cast such as `12` matching `12abc` or a trailing NUL cannot reach the database |
| A move misses a period locked meanwhile | The guard reads timesheets under a shared lock inside the move's transaction, so on MySQL and MariaDB such a lock is seen or waits for the move. A custom timesheet store without `LockingGuardTimesheetRepositoryInterface` reads as usual |
| A half-done move | One transaction. The ids are read with no lock, then the rows are locked by primary key and their source and owner checked again, so what is locked is what changes and `secondsMoved` is exact. Only those rows are locked: since 1.16.1 a sync elsewhere normally does not wait, and on MySQL or MariaDB rarely waits for the rest of the move (audit HQ-L1). |
| Settling overwrites a move | After a user's delete, settling touches only rows with no owner and no reference, or still with that user |
| Who moved it is unknown | `TimeEntriesMovedEvent` carries owners, counts and actor, and the log counts and whether an actor was given. **Residual:** `$actorId` is optional and the bundle has no audit table, so hosts store the event. The host authorises every call |
| A soft-erased user gets a person back | The bundle cannot know it; the host must not call a move for such an account |
| `skipMismatches` hides a refusal | Opt-in; each skipped row has its own outcome and a count, and the log gets a warning with the count. The default still refuses the batch |
| A host listener cancels or misdirects settling | `postFlush` priority 1000 (HA-L18), and settling only if the user row is gone (HA-L19). A host listener with a higher priority that flushes can still cancel it, and `remove()` inside a flush stays unsupported |

## Task time follows a board move (Unreleased)

Audit status: Appendix ID (2026-11-08, PR #77) at `c9de79c`: Medium (docs) / Low; fixes for ID-M1, ID-L1, ID-L2 and ID-I1 and the owner decision of 2026-11-08 since then. Audit ID (2026-11-08): Pass (good) / Info at `41e0ef2`.

| Threat | Control |
| --- | --- |
| A move deletes or creates time | One bulk `UPDATE` of `board_id_snapshot` and `scope_key` by primary key (timers: `board_id_snapshot` only); there is no insert or delete on this path. Tests compare every other column before and after, and count and total per user |
| A move rewrites what a closed period billed | With timesheets on, on a move into another scope, an entry whose period is locked, approved or submitted, in its current scope or in the target scope, is kept and reported. Within one scope it follows in `board_id_snapshot` only, which neither `entries_hash` nor `totals` covers (owner decision 2026-11-08; a test compares hash and totals before and after). The timesheet `entries_hash`, `totals` and the audit and ledger hash chains are never touched, so `verify` stays intact. Timesheets are read under a shared lock inside the batch's transaction, as for owner moves: on MySQL and MariaDB a lock **committed** before or during the batch is seen or waits. A submit still in flight (its snapshot built before the move, the period not yet submitted) is not seen: its stored hash then includes a moved entry, and `approve()` recomputes the hash and refuses it as `stale`, so the owner withdraws and submits again (audit ID-I1) |
| A move rewrites anonymised or unattributable rows | Anonymised entries are kept always; entries with no user and no reference are kept while timesheets are on (the guard's rule) |
| Time moves into a tenant it should not reach | **The host vouches for the target board and scope:** the service checks neither against the actor nor against the scope provider. A wrong target shows the entries' hours, task titles, descriptions and notes in the other tenant's reports, exports and bills. It must only be called for a move TaskBoard has authorised and committed. No route, no controller |
| A stale or replayed call pulls the time back (audit ID-M1) | The last call wins. With `fromBoardId` only entries and timers on the board the move left change; entries on a third board are kept as `on_another_board`. USAGE resolves the target from the task's current board at handling time. **Residual:** without `fromBoardId`, or with a host that takes the target from an old payload, a replay still moves the time. Two moves of one task handled at the same time can leave the time on the wrong board (audit ID-I2): USAGE asks hosts to re-dispatch every move after a delay or to handle moves of one task one at a time |
| A crafted task id list moves other rows | Ids must be non-empty strings of at most 36 bytes, bound as parameters; the locked rows' task id is compared again in PHP, case-sensitively |
| A half-done move | Each batch is one transaction; a failure rolls that batch back and leaves the rest with the old snapshot, with no time lost. The same call finishes it; already-moved rows are counted, not written |
| A stale managed entity writes the old board back | Loaded entries and timers of the batch are detached after the update |
| A timer stopped during a move leaves its entry behind (audit ID-L2) | The time is safe (count and totals per user unchanged) but counts in the source until another call. **Residual, host side:** USAGE asks for a delayed second call, or a check of new entries against the task's board |
| The audit record is lost (audit ID-L1) | `TaskTimeMovedEvent` fires after each committed batch, also for entries already at the target, so a retry reports what an earlier call committed and a failed batch does not hide earlier ones. A throwing listener is logged; the move finishes and the call then throws `TaskTimeMoveEventException` with the full result. The bundle has no audit table, so hosts store the event. `alreadyAtTarget`, `kept` and `secondsKept` repeat in every call's event, so summing them across calls counts twice (audit ID-I3) |

Residuals (author's view, for the auditor): kept entries keep counting in the source tenant until the period is reopened and the call repeated (owner decision 1); a batch holds row locks on up to 500 entries until its commit; with a listener that throws, other listeners of that one event dispatch do not run until the next call.

## Identifier columns and look-alike ids (1.23.0, audit OA)

- **`user_mapping: id`**: the user id columns and the person reference columns (`owner_ref`, `person_ref`,
  `actor_ref`, `submitted_by_ref`, `decided_by_ref`) use a NO PAD binary collation on MySQL (`utf8mb4_0900_bin`) and
  MariaDB (`utf8mb4_nopad_bin`); MySQL older than 8.0 gets `utf8mb4_bin` and SQL Server `Latin1_General_100_BIN2`, both
  of which ignore trailing spaces. Ids with a leading or trailing blank or a control, format, separator or invisible
  character are refused before any write or release, a row created concurrently must match byte for byte, and the
  timesheet, calendar, entry and timer stores re-check the owner id (or owner reference) in PHP. `ABC`, `àbc` or `abc `
  never reach `abc`'s rows.
- **Relation mapping (default, known limit since 1.13, Low)**: `owner_ref` (timesheets, ledger) and `person_ref`
  (entries) use the database's default collation. On MySQL / MariaDB with a case- or accent-insensitive default, a
  lookup by owner reference compares loosely. The values are user ids written by the bundle itself from your users'
  `getId()`, so a look-alike needs two of your users whose ids differ only by case, accent or trailing blanks; integer
  and UUID ids cannot collide. If your ids can, use `user_mapping: id` or give those columns a binary collation in your
  migration. No advisory: no default installation is affected.

## Activity monitoring (1.26)

Opt-in (spec 199): the organisation enables it only with a recorded DPIA and the worker sees the notice first; no
scoring. Since 1.41: never window titles (D4), project aggregates for third parties unless billing evidence (D9), and
nothing during breaks or after clock-out (D11). The bundle checks; the host stores ([USAGE](USAGE.md#activity-monitoring-ports-126)).

| Threat | Control |
|--------|---------|
| Collection without a basis | Off without `client_api.monitoring.policy_source` (every route 404); `kind_off` without a policy, while `enabled` is false or `lockedUntilChecklist`, or for a kind the policy does not list; `not_acknowledged` until the worker acknowledged the current version (or an earlier one when the current one does not widen collection); the acknowledgement proves the exact notice text (`notice_mismatch` otherwise) |
| Collection outside working time | SC-002 at intent time: the worker's **own** running timer, or one of their recorded timer entries, covered `takenAt` (manual, calendar and imported entries are refused); the working calendar (spec 198 schedule, days off, leave) through the existing port; since 1.41 (D11) the workday register: a break, before clock-in or after clock-out is `on_break` (an unreadable segment covers nothing; activity slots over their whole span; night shifts through the day before), and a day the host cannot give (no `WorkdayHistorySourceInterface`) is `workday_unknown` (fail closed); at most `maxBufferAgeHours` (≤ 24 h) old and 120 s in the future |
| Window titles and project names (1.41, D4) | Never accepted: no field takes them, title fields of activity items are ignored before anything is stored or logged by the bundle, the policy has no title switch and `GET me` no `windowTitles` key (2.0; 1.41 froze both to false). A host HTTP body logger must exclude the monitoring routes |
| Per-person detail for managers (1.41, D9) | `teamView` defaults to `project_aggregates`; `per_person` only for an organisation policy whose purpose is `billing_evidence` with a recorded opt-in date (constructor check). `MonitoringTeamViewGuard::authorizePersonDetail()` refuses unless the opt-in date has come (`opt_in_pending`), the worker acknowledged a `per_person` version (≥ `perPersonSinceVersion`, whatever `acknowledgementRequired` says) after it (`not_acknowledged`) and a listener will record the view (`no_audit`: no dispatcher **or no listener**); it dispatches the view record **before** returning, and a throwing listener stops the view. The grant's `visibleSince` (later of opt-in and acknowledgement) bounds the evidence the host may show (purpose limitation, audit ZBB-M2). The worker's own view needs the same user class **and** id (audit ZBB-M1). The worker sees `purpose` and `teamView` on `GET me`. The bundle does not check `view_team` or the project scope: the host does, first |
| Someone else's upload | The URL is signed (HMAC-SHA256, key derived per call, `hash_equals`) over the upload id, the **SHA-256 of the Bearer token** that asked for it, the declared hash, size, MIME and expiry; the PUT needs the same token, the same user's intent row and the current expiry; one request only (conditional `pending → uploading`), 120 s; a failed upload burns the URL and a replay signs one that expires later, so a dead URL never becomes valid again |
| Too many screenshots | One per worker and slot, **whatever the entry id** (intents keyed on (user, slot), the host store unique on (user, slot)); slots must be on the UTC grid of the policy (`slotMinutes × 60`), so shifting a slot by a second is refused (audit PM-M1, PM-M2); `screenshotsPer10Min` is 1 in v1; the policy's `maxLongSidePx` caps the size at intent and at PUT |
| Malicious files | Streamed to a temporary file (deleted in `finally`): `Content-Length` = declared ≤ 1.5 MiB, body size = declared, SHA-256 = declared, MIME from the magic bytes (WebP / JPEG only, the header and the declared type are never trusted), header dimensions = declared ≤ 3840 px. The bundle reads the header only and never decodes pixels; the host re-encodes with a pixel limit before storing or showing (documented) |
| Leaks through logs and events | Logs carry the action, the status and the duration; `ClientApiEvent` carries the action and a refusal code (throttled per credential and reason). Never an image, a hash, an upload id, a signature, an app or a window name. App names are redacted again (e-mail addresses, runs of 4+ digits) and excluded apps dropped before they reach the host |
| Flooding | Per token and 10 minutes: 6 intents, 6 uploads, 30 activity batches (configurable), on top of the client API limits; ≤ 200 activity items per batch; intent rows purged after 24 h |
| Replays | `Idempotency-Key` per user: intents in the intent table (unique per user and key hash, same body or `422 idempotency_mismatch`), acknowledgements and activity in the rate-limit pool for 24 h |
| Worker mode | No per-request state in any service; image bytes only in local variables of the PUT; tested with two users taking turns in one kernel without the services resetter |

The PUT re-checks the policy, the acknowledgement, the timer (SC-002), the schedule and the age before reading a byte,
so a timer discarded during the URL's 120 s gets nothing stored. With `client_api.monitoring.upload_base_url` the signed
URL never follows the request's `Host` header or scheme, and the desktop refuses a URL off its pinned API origin. A host
that cannot accept an image throws `MonitoringEvidenceRejectedException` (`422 evidence_rejected`, never retried).
Discarded time (idle `discard` `[from, now)`, idle `split` `[from, to)`, idle `reassign` + `then: stop` `[to, now)`, a
stop at a past end from the client API or host code `[end, now)`) emits
`MonitoringSpanDiscardedEvent` so the host deletes its evidence; a throwing host listener is caught and logged, never a
500 for a committed discard. `upload_base_url` may be an env placeholder; it is checked when a URL is signed and fails
closed (503). App passwords never grant
`monitoring:write`. Excluded apps are matched on the name as sent, before the redaction; the `app` seconds of a slot
never exceed the slot.

Residual: the slot check (`hasScreenshot` + live intents) is not atomic across two concurrent intents with different
keys for the same slot, and the per-slot activity sum is not atomic across two concurrent batches; the host store keeps
one screenshot per worker and slot (unique key) and its own per-slot sum. Hosts should run a reconcile job deleting
evidence outside every recorded entry and running timer (safety net for a lost span event). The activity budget needs a rate-limit pool
shared across nodes (Redis). `ClientScope::all()` includes
`monitoring:write`: a host that grants `all()` would grant it too.

## Secrets & cryptography

- **Client Bearer tokens:** 32 random bytes (`random_bytes`), base64url; only the SHA-256 hash is stored
  (`{prefix}_client_tokens.token_hash`), so a database dump does not reveal usable tokens. The plain token is returned
  once by `POST /api/time-track/login` and never stored, logged or rendered.
- **Passwords:** checked by the host password hasher (`security.user_password_hasher`) or the host
  `ClientAuthenticatorInterface`; unknown usernames still run a dummy hash check (no timing oracle).
- **Rate-limit keys:** IP and username are hashed (SHA-256) before they become cache keys.
- **No secrets in the package:** no API keys, no default credentials outside the demo (`demo/symfony8/.env.example`
  holds local-only placeholder values; `.env` / `.env.dev` are gitignored). Never commit a real `APP_SECRET`.

## Logging

Time entries are personal data (GDPR / LOPDGDD: who worked on what and for how long), so the bundle logs **operations,
not people**. Services receive a PSR-3 logger (Monolog channel `time_track` when MonologBundle is installed; no logging
otherwise):

| Record | Level | Context |
| --- | --- | --- |
| `TimeTrack timer started.` / `TimeTrack timer stopped.` | info | `bundle`, `action`, `client` (web / extension / desktop) |
| `TimeTrack timer start rejected: concurrent start.` | warning | same |
| `TimeTrack client login succeeded.` / `TimeTrack client token revoked.` | info | same |
| `TimeTrack client login failed.` | notice | same |
| `TimeTrack client login throttled.` | warning | same |
| `TimeTrack expired client token purge started / finished / failed.` | info / error | `bundle`, `action`, `purged` count, `exception_class` on failure |

Never logged: user ids, usernames, e-mails, passwords, tokens (plain or hashed), client IPs, task ids and titles, board
ids, durations, timer metadata, request bodies. Hosts that need an audit trail of time entries should listen to
`nowo_time_track.timer.start` / `nowo_time_track.timer.stop` and store it under their own retention policy.

## Dependency and updates

- `composer audit` runs in CI on every push / PR (job *Composer audit*) and is part of the release checklist below;
  a known advisory blocks the release.
- Dependabot (`.github/dependabot.yml`) opens grouped updates for Composer and GitHub Actions weekly; security
  updates are merged and released as a patch as soon as CI is green.
- Supported versions and private reporting: [`.github/SECURITY.md`](../.github/SECURITY.md).

## Release security checklist (12.4.1)

Before tagging a release, confirm:

| Item | Notes |
| ---- | ----- |
| **SECURITY.md** | Current and linked from README |
| **`.gitignore` / `.env`** | No secrets committed |
| **Input / output** | Validation on API payloads; Twig auto-escape |
| **Dependencies** | `composer audit` run |
| **Logging** | No raw tokens in logs |
| **Permissions** | Firewall + roles on manage routes; CORS restricted in prod |
| **Limits** | Rate limits on client login; token purge documented |
| **CSRF** | Manage UI mutations use CSRF tokens |
| **AI security audit (REQ-SEC-004)** | Latest independent audits (monorepo `BUNDLES_SECURITY_ANALYSIS.md`): Appendix OA (2026-11-12, 1.23.0: OA-M1 and OA-M2 Medium fixed, re-verification PASS on MySQL 8.0 and MariaDB 10.11, residual OA-R1 Low fixed in 1.23.1), Appendix NP (2026-11-12, 1.22.1, Pass), Appendix NG (2026-11-12, 1.22.0, NG-1..NG-5 fixed before release). 1.24.0 adds the public `TimeTrackUserRefFactory`, with no new route or I/O and no separate audit appendix. Earlier: Appendix HA (2026-11-06) Pass (conditional) / Medium with the owner-accepted residual above; Appendix IE (1.17.1) Pass (good) / Info |

Record confirmation in the release PR or tag notes.

## Reporting

Report vulnerabilities privately to **hectorfranco@nowo.tech**. Do not open public GitHub issues for security-sensitive bugs.

Operational checklist for integrators:

- [ ] `clients.cors_allowed_origins` restricted in production
- [ ] HTTPS only
- [ ] Cron for token purge
- [ ] Wire TaskBoardBundle ACL in `task_provider`
