# Feature Specification: What the device token exchange may give of a scope family (TimeTrack 2.13.0)

**Feature Branch**: `feat/device-family-exchange-policy`  
**Created**: 2026-12-21  
**Status**: Implemented (2.13.0, unreleased)  
**Input**: Audit finding 2026-12-21: `POST device/exchange` turns a `time` token into a token of any other family with
every scope and no approval by the person. A host application is about to register a family that opens stored passwords.

**Related docs**: [`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#device-flow-scope-families-and-tenant-context-22),
[`docs/USAGE.md`](../../docs/USAGE.md#what-the-token-exchange-may-give-213),
[`docs/CLIENT-API.md`](../../docs/CLIENT-API.md#changes-in-213-families-that-need-an-approval),
[`docs/SECURITY.md`](../../docs/SECURITY.md#families-the-exchange-may-not-give-213),
[`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-2130)  
**Code inventory (traceability)**: [`code-inventory.md`](code-inventory.md)

## Gap (2.12)

- The exchange (spec 013) grants a family by the approval page's rules, but no person approves: a stolen time session
  opens every family its owner may use. The only control is the capabilities provider, which also decides the approval
  page, so a host cannot say "this family, but only after an approval".

## User Scenarios & Testing

### User Story 1 — A family that always needs an approval (P1)

A host sets `exchange: denied` on `vault`. **Acceptance**: `device/exchange` answers `{family: "vault", refused:
"approval_required"}` and mints nothing, whatever scopes are asked; the client starts the device flow and the approved
token works.

### User Story 2 — Some scopes without an approval (P2)

A host sets `exchange: limited` and `exchange_scopes: ['notes:read']`. **Acceptance**: the exchange gives `notes:read`
only; a request for `notes:write` alone is refused `approval_required`; a token with `notes:write` that the person
approved survives the device's exchanges.

### User Story 3 — Nothing changes by default (P1)

**Acceptance**: with neither option set, and with a provider written for 2.12, every answer is the one of 2.12 (the
existing tests pass unchanged).

## Contract (all additive; defaults keep 2.12 behaviour)

### FR-DP-001 The setting

- `client_api.device_flow.scope_families.<key>.exchange`: `allowed` (default) | `limited` | `denied`; `exchange_scopes`:
  a non-empty list of the family's scopes, with `limited` only.
- For a host's `DeviceScopeFamilyProviderInterface` (unchanged): two optional arguments of `DeviceScopeFamily`,
  `$exchange` (`Enum\DeviceFamilyExchange`) and `$exchangeScopes`; `exchangeableScopes()` answers what may be given.
- A mistake never means "everything": an unknown scope, an empty list, a list without `limited` or `limited` without a
  list fails the container build (configuration) or throws `InvalidArgumentException` on construction (provider). A later
  configuration file replaces the list, it does not add to it, and cannot remove it: turning `limited` into `denied` in a
  later file fails the build (ZOD-I3, documented).

### FR-DP-002 The exchange

- Asked per family after the existing refusals (`unknown_family`, `feature_off`, `not_allowed`), so
  `approval_required` only tells that the person could be granted the family, which the approval page tells too.
- Limited: the asked scopes (all when none are named) are cut down to the named ones, as unknown scopes already are; none
  left = `approval_required`. The answer's `scopes` and the credential request hold what was given.
- `200` for the call, as for every refused family; audited `device_denied`, reason `approval_required`, with the family
  and the device key.
- Rotation: a refused family is left alone. In a limited family, a session of the device that holds a scope the exchange
  cannot give is kept; the others rotate as before (so exchanged tokens never pile up).

### FR-DP-003 Every other way to a token

- `device/code` + approval + `device/token` is the only other source of a family token: the person approves each family,
  and confirms a `denied` one by itself (FR-DP-006). A Bearer link token groups devices, it approves nothing.
- `POST login` issues `time` only; a family token and an update credential exchange nothing.
- An issued token keeps working and slides on use (`clients.session_sliding`); changing the setting revokes nothing.

### FR-DP-004 Approval page

- A family with `denied` is offered but not ticked beforehand (default page; `preselectedFamilies()` for a host's own
  page). `limited` and `allowed` families are ticked as before.
- Audit ZOD-M1: a request for one `denied` family has its own unticked box too, whatever scopes it asks, and an intro
  that names the family, the kind of client, the network and the time. Approve with nothing ticked denies the request with
  a clear text. A family withdrawn while the page was open answers `not_granted`, not an error page.

### FR-DP-005 Worker mode and concurrency (REQ-RUNTIME-002, REQ-RUNTIME-003)

- The setting is read from the registry on each call; nothing is kept in a service. It is a rule on the request, asked
  before the lock and again under it (audit ZOD-L2), so two parallel calls cannot combine into more than each may get and
  a call that waited obeys the setting of now. The rotation filter runs under the time token's row lock of 2.9; an approval
  committed meanwhile is either not seen or kept.

### FR-DP-006 Explicit confirmation (audit ZOD-M1)

- `approve(DeviceAuthorization $authorization, UserInterface $user, ?string $clientIp = null, ?array $families = null,
  array $confirmed = []): string`. A `denied` family that `$confirmed` does not name is left out, whatever `$families`
  says; nothing left: `DeviceAuthorizationRefusedException` with `NOT_CONFIRMED` (`scope_family_not_confirmed`). The
  person's own refusals come first. `$confirmed` adds nothing that `$families` leaves out.
- `needsConfirmation(string $family): bool` tells a host's page.

### FR-DP-007 A request ends with the device that linked it (audit ZOD-L1)

- `approve()` and `poll()` refuse a linked request whose device has no live session: `DeviceAuthorizationNotPendingException`
  and `expired_token`, as for an expired request. The poll removes the request and revokes its credentials; audited
  `device_session_ended`. A desktop update credential is no session.
- The poll locks a live session of the device, the `time` one first, in the transaction that issues the token, so a
  revocation either comes first (no token) or ends the new token.
- Not checked: a request no device linked, a token store without `DeviceClientTokenRepositoryInterface`.

### FR-DP-008 The requester's name (audit ZOD-L3)

- `\p{C}`, U+2028 and U+2029 are removed from `clientName` when stored and when shown; nothing left: the kind of client,
  as for an empty name. Every approval page shows it in quotes as what the app calls itself, in every shipped locale;
  quotation marks inside it are shown as apostrophes.

## Success criteria

- SC-1: no call of `device/exchange` returns, or makes the host mint, a scope outside `exchangeableScopes()`.
- SC-2: the existing test suite passes without a change.
- SC-3: a family from the configuration and one from a provider answer alike.
- SC-4: no call of `approve()` grants a `denied` family that `$confirmed` does not name.
- SC-5: after a device's sessions ended, no request it linked gives a token, also when both happen at once.
