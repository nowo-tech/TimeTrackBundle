# Feature Specification: Desktop identity scope and activity types per person (TimeTrack 2.18.0)

**Feature Branch**: `feat/2.18.0`  
**Created**: 2027-01-01  
**Status**: Implemented (2.18.0, unreleased)  
**Input**: host application #797 (D-20270101-26, desktop identity token contract §9.1) and host application #810
(GET activity-types empty over a Bearer token).

**Related docs**: [`docs/CLIENT-API.md`](../../docs/CLIENT-API.md#changes-in-218-identity-scope-and-effective-scopes),
[`docs/USAGE.md`](../../docs/USAGE.md#identity-only-desktop-tokens-218),
[`docs/USAGE.md`](../../docs/USAGE.md#activity-types-per-person-218),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#desktop-identity-scope-218),
[`docs/UPGRADING.md`](../../docs/UPGRADING.md#unreleased)  
**Code inventory (traceability)**: [`code-inventory.md`](code-inventory.md)

## User Scenarios & Testing

### User Story 1 — A person who may not track time signs in to the desktop app (P1)

**Acceptance**: with `client_api.identity_scope.enabled: true`, a desktop whose person the capabilities provider
refuses `time` gets a `time` token with `["identity:read"]` alone; `GET me`, `GET me/capabilities` and `POST
device/exchange` answer 200; every time-data route answers `403 insufficient_scope`.

### User Story 2 — Nothing changes for members or while off (P1)

**Acceptance**: members get the scopes they got in 2.17; with the option off (default) `identity:read` cannot be
requested, granted or listed and the host's effective-scopes port is never asked.

### User Story 3 — Roles change without a new sign-in (P1)

**Acceptance**: a member who loses time tracking drops to identity on the next request with the same token; a viewer
who becomes a member keeps identity until they approve again.

### User Story 4 — The desktop lists the activity types of its person (P1)

**Acceptance**: with a contextual provider, a Bearer token sees the same types as the same person's web session, and
`timer/allocate` / an interactive stop accept a type of that person only.

## Contract

- **FR-ID-001 Scope**: `ClientScope::IdentityRead` (`identity:read`): never a default, never granted by password
  login, desktop clients only, a scope of the `time` family only while `client_api.identity_scope.enabled` is true
  (default false, a literal boolean).
- **FR-ID-002 Grant**: device flow approval, fetch and exchange grant `["identity:read"]` alone to a desktop whose
  person may not use `time` (or holds none of the time scopes asked) when the host's `ClientScopeVisibilityInterface`
  shows `identity:read`; members keep their list with `identity:read` implied. No client type known = no identity grant.
- **FR-ID-003 Effective scopes**: `ClientEffectiveScopesInterface::effectiveScopes(userId, clientType, approved)` on
  every request of a `time` token while on; effective = approved ∩ answer; no time-data scope left → `["identity:read"]`
  for a desktop, `[]` otherwise; a failing port fails closed (identity only, warning with the exception class).
- **FR-ID-004 Guard order**: the route's scope is checked against the effective list before the context and the module
  check (`403 insufficient_scope`); the module check is skipped only on identity routes (`GET me`, `POST
  device/exchange`) for an identity-only token.
- **FR-ID-005 Answers**: `GET me.scopes` / `GET me/capabilities.scopes` are the effective list; desktop `me.features`
  follow the scopes; `grantableScopes.time` lists `identity:read` while on; `links` kept.
- **FR-ID-006 Login**: a password login never leaves a token holding `identity:read` alone (`403 module_forbidden`),
  nor an empty token; a token stored with `[]` never becomes an identity token (audit ZWB-6).
- **Audit ZWB (2.18.0, before release)**: secondary scope checks read the effective list (ZWB-1); an identity-only
  `GET me` answers only the consented identity fields and client metadata (ZWB-2), also for a stored identity token
  once the option is off (ZWB-3); "any valid token" refuses identity-only tokens (ZWB-4); the approval pages name an
  identity-only time choice by the identity label (ZWB-5). Delta check ZWB-v: "any valid token" needs a time-data
  scope in the effective list, except a `[]` token stored while off (ZWB-v-2); the identity-only `GET me` asks no host
  provider (ZWB-v-6); the two answers that change also with the option off are listed as "Changed" (ZWB-v-3).
- **FR-AT-001 Contextual provider**: `ContextualActivityTypeProviderInterface::activityTypesFor(string $scopeKey,
  TimeSubjectContext $context)` takes the activity types slot when aliased; the person is the Bearer token's, the
  signed-in one, or the owner of the time.
- **FR-AT-002 Fallback and deny**: a 2.1 `ActivityTypeProviderInterface` alone is asked as before; a contextual
  provider is not asked without a person and no type is accepted.
- **FR-AT-003 Worker safety**: the person travels as an argument; no context service, no state between requests.
