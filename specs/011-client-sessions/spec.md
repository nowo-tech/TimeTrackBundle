# Feature Specification: Sliding client sessions and multi-family device approval (TimeTrack 2.7.0)

**Feature Branch**: `feat/2.7.0-client-sessions`  
**Created**: 2026-12-01  
**Status**: Implemented (2.7.0, unreleased)  
**Input**: owner-approved Beacon Desktop request of 2026-12-01: (1) a desktop session should stay signed in while it is
used instead of expiring after `token_ttl`; (2) one device approval should mint several scope families (Q-BD-6 option B)
instead of one device flow per family. Beacon added: a revoked credential and a disabled account never slide; the
multi-family approval keeps the approval page's re-authentication; families are filtered by
`ClientCapabilitiesResolver::canGrant` for the approving person.

**Related docs**: [`docs/CLIENT-API.md`](../../docs/CLIENT-API.md#changes-in-270-sliding-sessions-and-several-families),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/SECURITY.md`](../../docs/SECURITY.md),
[`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-270)

## Contract

### 1. Sliding expiry

- Config `clients.session_idle_ttl` (seconds, default 2 592 000 = 30 days, min 60) and `clients.session_absolute_ttl`
  (default 7 776 000 = 90 days, min 60); idle ≤ absolute or the build fails. Served at runtime by
  `ClientApiSettingsProviderInterface` (`ClientApiSettings::$sessionIdleTtlSeconds`, `$sessionAbsoluteTtlSeconds`;
  REQ-RUNTIME-004, not env-only); values from a provider are clamped (idle above the cap becomes the cap).
- `ClientAuthService::touchIfStale()` (every 5 minutes at most) also slides the expiry to
  `min(now + idle, createdAt + absolute)` through `SlidingClientTokenRepositoryInterface::slideExpiry()`: one conditional
  update `WHERE id = ? AND expires_at > now AND expires_at < new`.
- `createdAt` is the mint time (immutable, `getIssuedAt()`): no new column.
- `ClientApiGuard` touches only after the account check **and** the credential check.
- `clients.token_ttl` = the initial expiry (unchanged meaning).

### 2. Several families in one approval

- `POST device/code` `families: [{family, scopes?}, …]` (1–16 entries, each family once; not with `family` / `scopes`
  → `400 invalid_request`). Unknown family / scope dropped; a family left without scopes dropped (`time` without
  `scopes` = its defaults); with a Bearer link token, families its owner may not be granted are dropped; none left →
  `400 invalid_scope`. Answer: today's fields + `families: [{family, scopes}]` (always), `scopeFamily` = the first.
- One `time_track_device_codes` row; column `families` (JSON, null = single-family) holds per family
  `{family, scopes, state, credentialId}` with state `pending` → `approved` | `denied` → `issued` | `closed`.
- Approval: `DeviceAuthorizationService::approve($request, $user, $ip, ?list<string> $families)`; null = the request's
  own family. Under the row lock each offered family is approved only when ticked, registered and grantable
  (`canGrant` for the approver); one host credential per approved family, same device key. Nothing approvable → the
  request is denied. Audit `device_approved` / `device_denied` per family.
- Default page: one checkbox per `approvableFamilies()` (all ticked), Approve primary and first, Deny in the header,
  CSRF bound to action and request; a forged family fails the form (403).
- `POST device/token {deviceCode, scopeFamily?}`: pending → `authorization_pending` / `slow_down`; ticked family →
  today's token shape once, then `expired_token`; unticked / not offered / refused at exchange (account inactive,
  family unregistered, capability lost — credential revoked best effort) → `access_denied` for that family only. The
  state moves under the row lock; the row goes when every family was answered, or at expiry.

## Tests

`tests/Unit/Service/ClientSessionSlidingTest.php` (window, cap, never shorten, no slide between touches / without the
port / expired / revoked / revoked credential / disabled account, clamping), `tests/Functional/DeviceFamiliesSchemaTest.php`
(reference SQL on every platform, demo migration, UPGRADING, conditional update on the real platform),
`tests/Functional/DeviceFamiliesClientApiTest.php` (end to end, untick, nothing ticked / deny, capabilities at approval
and exchange, link token, malformed input, single-family BC, storage), unit tests of the registry, entity and service.
