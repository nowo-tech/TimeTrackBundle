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
  configuration file replaces the list, it does not add to it.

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

- `device/code` + approval + `device/token` is the only other source of a family token and is unchanged: the person
  approves each family. A Bearer link token groups devices, it approves nothing.
- `POST login` issues `time` only; a family token and an update credential exchange nothing.
- An issued token keeps working and slides on use (`clients.session_sliding`); changing the setting revokes nothing.

### FR-DP-004 Approval page

- A family with `denied` is offered but not ticked beforehand (default page; `preselectedFamilies()` for a host's own
  page). `limited` and `allowed` families are ticked as before. A request for one family has no box: its page names the
  family and the person presses Approve.

### FR-DP-005 Worker mode and concurrency (REQ-RUNTIME-002, REQ-RUNTIME-003)

- The setting is read from the registry on each call; nothing is kept in a service. It is a rule on the request, asked
  before any lock, so two parallel calls cannot combine into more than each may get. The rotation filter runs under the
  time token's row lock of 2.9; an approval committed meanwhile is either not seen or kept.

## Success criteria

- SC-1: no call of `device/exchange` returns, or makes the host mint, a scope outside `exchangeableScopes()`.
- SC-2: the existing test suite passes without a change.
- SC-3: a family from the configuration and one from a provider answer alike.
