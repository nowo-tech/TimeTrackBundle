# Feature Specification: Sliding client sessions and multi-family device approval (TimeTrack 2.7.0)

**Feature Branch**: `feat/2.7.0-client-sessions`  
**Created**: 2026-12-01  
**Status**: Implemented (2.7.0, unreleased)  
**Input**: owner-approved the desktop client request of 2026-12-01: (1) a desktop session should stay signed in while it is
used instead of expiring after `token_ttl`; (2) one device approval should mint several scope families (Q-BD-6 option B)
instead of one device flow per family. The host application added: a revoked credential and a disabled account never slide; the
multi-family approval keeps the approval page's re-authentication; families are filtered by
`ClientCapabilitiesResolver::canGrant` for the approving person.

**Related docs**: [`docs/CLIENT-API.md`](../../docs/CLIENT-API.md#changes-in-27-sliding-sessions-and-several-families),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/SECURITY.md`](../../docs/SECURITY.md),
[`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md), [`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-270)

## Contract

### 1. Sliding expiry (opt-in; owner decision 2026-12-01 after audit ZFZ: off by default)

- Config `clients.session_sliding` (bool, default `false` = the 2.6 fixed expiry, exactly), `clients.session_idle_ttl`
  (seconds, default 2 592 000 = 30 days) and `clients.session_absolute_ttl` (default 7 776 000 = 90 days), both 60 s to
  10 years. No combination fails the build: idle above the cap is used as the cap. Served at runtime by
  `ClientApiSettingsProviderInterface` (`ClientApiSettings::$sessionSliding`, `$sessionIdleTtlSeconds`,
  `$sessionAbsoluteTtlSeconds`; REQ-RUNTIME-004, not env-only); provider values are clamped.
- One switch, not "idle null = off": the switch states the intent, keeps both windows typed ints with stable defaults,
  and lets a provider toggle it without inventing a sentinel value.
- `ClientAuthService::touchIfStale()` refreshes the last-used time only (returns whether it did);
  `ClientApiGuard::run()` calls `ClientAuthService::slideExpiry()` on its success tail (after account, credential, rate
  limit, family, scope, context and module checks) when the touch happened. The slide is one conditional update
  `WHERE id = ? AND expires_at > now AND expires_at < new` to `min(now + idle, createdAt + absolute)`.
- With sliding on, the initial expiry is min(`token_ttl`, absolute); `token_ttl` is clamped to 10 years.
- `createdAt` is the mint time (immutable, `getIssuedAt()`): no new column.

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
- At expiry (`device/token` on the expired code, the capacity purge, the purge command) the credentials of approved
  families (or an approved single request) never exchanged are revoked best effort through
  `OrphanedCredentialRevokerInterface` (audit ZFZ-L4).
- Denials are audited once per offered family; a family no longer approvable when the form is posted re-shows the page.

## Tests

`tests/Unit/Service/ClientSessionSlidingTest.php` (off by default, window, cap, never shorten, refused requests, touch-only resolve, initial cap, 10-year clamp, no slide between touches / without the
port / expired / revoked / revoked credential / disabled account, clamping), `tests/Functional/DeviceFamiliesSchemaTest.php`
(reference SQL on every platform, demo migration, UPGRADING, conditional update on the real platform),
`tests/Functional/DeviceFamiliesClientApiTest.php` (end to end, untick, nothing ticked / deny, capabilities at approval
and exchange, link token, malformed input, single-family BC, storage), unit tests of the registry, entity and service.
