# Feature Specification: Scopes a person may hold in the device approval (TimeTrack 2.16.0)

**Feature Branch**: `feat/client-scope-visibility`  
**Created**: 2026-12-24  
**Status**: Implemented (2.16.0, unreleased)  
**Input**: host application request 2026-12-23: a host hook that controls which scopes the device approval flow shows and grants
(e.g. `chat:support` only for support agents).

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#scopes-a-person-may-hold-216),
[`docs/SECURITY.md`](../../docs/SECURITY.md#scopes-a-person-may-hold-216),
[`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-2160)  
**Code inventory (traceability)**: [`code-inventory.md`](code-inventory.md)

## Gap (2.15)

- The capabilities provider (2.4) decides per **family** (module). Inside a family every requested scope is shown and
  granted: a person who may use `chat` but is no support agent gets `chat:support` when the app asks for it.

## User Scenarios & Testing

### User Story 1 — A scope for some people only (P1)

A host hides `chat:support` from people who are not support agents. **Acceptance**: the approval page lists
`Read your conversations` only; after Approve the host credential and the token hold `chat:read` only. A support agent
sees and gets both.

### User Story 2 — A forged approval (P1)

Code of the host, or a forged post, approves a request whose hidden scope the page never showed. **Acceptance**: the
hidden scope is not granted; a family with nothing visible is refused (`scope_family_not_granted`), the other families
of the request are granted.

### User Story 3 — The hook fails (P1)

**Acceptance**: every requested scope of the family is hidden, nothing of it is granted, the page answers "not granted"
(no 500), and a neutral warning is logged.

### User Story 4 — Nothing changes by default (P1)

**Acceptance**: without an alias every scope is shown and granted; the existing tests pass unchanged.

## Contract

### FR-SV-001 The port

- `Client\ClientScopeVisibilityInterface::visibleScopes(string $userId, array $requestedScopes): array`. `$userId` is the
  bundle's user id type (the string form of `getId()`, as `TimeTrackUserRef::$id` and the `user_id` columns);
  `$requestedScopes` the scope values of one family. Asked on each page render (possibly several times per family:
  code entry, form build, page) and again under the lock at Approve, at the token fetch, at the exchange and at login.
- Default `Client\AllowAllClientScopeVisibility` (every scope), registered and aliased by the extension; the host
  overrides the alias (same wiring as `TimeEntryBillableDefaultProviderInterface`). The default is not even called.

### FR-SV-002 What is shown

- `DeviceAuthorizationService::visibleScopesOf(object $user, DeviceScopeRequest $family): list<string>`: the answer cut
  down to the requested scopes, in the order asked. A user without an id: none.
- `approvableFamilies()` returns each family with its visible scopes only and leaves out a family with none. The default
  page builds both the single-family page (`deviceConfirmPage(..., $visibleScopes)`, the monitoring warning only when
  `monitoring:write` is visible) and the family boxes from it. Nothing visible: the existing "not granted" refusal
  (`denyNotGranted()` when the code is entered; a plain "not granted" answer when the page is shown again).

### FR-SV-003 What is granted

- `approve()` asks again inside `decide()`, i.e. under the request's row lock and after re-reading it
  (`DoctrineOrmDeviceAuthorizationRepository::lockById()`), after the registry / capabilities refusal and before the
  confirmation check of 2.13. Nothing visible: `FAMILY_NOT_GRANTED` for that family. Otherwise
  `DeviceAuthorization::narrowScopes()` keeps only the visible scopes before the host credential is minted and before
  the request is saved; the poll / token issue read the narrowed scopes.
- `narrowScopes()` never adds a scope.

### FR-SV-004 Fail closed

- A `Throwable` from the hook hides every requested scope of the family. Logged once per ask at warning level:
  message `TimeTrack hid the requested scopes: the scope visibility check failed.`, context `bundle`, `action`
  (`scope_visibility_failed`), `family`, `exception` (class) — never the user, the message or the scopes.

### FR-SV-005 Concurrency and worker mode (REQ-RUNTIME-002, REQ-RUNTIME-003)

- The bundle adds no query, insert or lock: the ask runs inside the existing unit (row lock + re-read of 1.27.0); no
  shared read precedes an insert. The hook itself may query (read-only, no locking read; FR-SV-009). Nothing is kept in
  a service between calls.

### FR-SV-006 Device token exchange (owner 2026-12-24)

- Inside `DeviceFamilyExchangeService::mint()`, under the time token's row lock and right after the exchange rules read
  again there (`exchangeable()`), before the device's sessions are read: each granted family is cut down to
  `visibleScopesOf()`; none left = refused `not_allowed` (`NOT_ALLOWED`, the endpoint's not-granted reason, 200 for the
  call). The credential request, the token and the answer hold the narrowed scopes. Rotation follows the 2.13 rules: only
  a family the exchange gives a token rotates (a device token holding a now-hidden scope is then replaced by the narrower
  one); a refused family, or a `limited` family's device token holding more than `exchange_scopes`, is kept. The bundle
  adds no read or insert.

### FR-SV-007 `POST login` (owner 2026-12-24)

- `ClientAuthService::passwordScopes(UserInterface, ClientAuthResult): ?list<ClientScope>`: the authenticator's scopes
  without `monitoring:write`, cut down to the visible ones. Null when a non-empty list became empty (hidden or failing
  hook): `POST login` answers `403 module_forbidden` (audited `request_denied`, reason `module_forbidden`, family
  `time`) and `ClientAuthService::login()` returns null. An authenticator list with nothing a password may give still
  issues its empty token, as in 2.15.

### FR-SV-008 Shared ask

- `Client\ClientScopeVisibilityResolver` holds the fail-closed ask (FR-SV-004) for the three paths; each service builds
  one from the port it is given (no service of its own, no state).

### FR-SV-009 Audit ZPK fixes

- ZPK-1: the resolver rethrows `Doctrine\DBAL\Exception` and `TransientStorageFailure` (the unit rolls back / is
  replayed); every other `Throwable`, a `TypeError` from a wrong return type included, stays fail closed. The hook must
  be read-only: no writes, no locking reads.
- ZPK-2: the approve form carries the shown scopes (`DeviceDecisionType::SHOWN_SCOPES`, JSON family => scopes);
  `approve(..., ?array $shownScopes)` grants only shown ∩ visible under the lock (null = not checked, e.g. a page from
  before 2.16). An unreadable value shows nothing (nothing granted).
- ZPK-3: `device/token` asks again: multi-family inside the poll unit under the request's lock, single family with the
  other grant checks just before the consuming unit; narrower = the token holds the visible scopes, none = refused
  `scope_family_not_granted` (`access_denied`, credential revoked).
- ZPK-v-1: the confirm page asks `approvableFamilies()` once and uses that one answer for both the hidden
  `shown_scopes` value and the scopes it displays, so a hook whose answer changes between calls cannot put an
  undisplayed scope in the form.

### Accepted by the owner (2026-12-24)

- The string user id, the reused `scope_family_not_granted` reason, and issued tokens keeping their scopes when the
  person loses the role later.

## Success criteria

- SC-1: no call of `approve()`, `device/exchange` or `POST login` saves, mints or issues a scope the hook did not return.
- SC-2: the existing test suite passes without a change.
- SC-3: a throwing hook grants nothing and never answers 500.

## Tasks

- [x] T1 Port + default + alias wiring (`ClientScopeVisibilityInterface`, `AllowAllClientScopeVisibility`, extension).
- [x] T2 `visibleScopesOf()`, `approvableFamilies()` narrowed, `approve()` under the lock, `DeviceAuthorization::narrowScopes()`.
- [x] T3 Default page: single-family scopes and boxes from the visible scopes; nothing visible = "not granted".
- [x] T4 Unit tests (`tests/Unit/Client/ClientScopeVisibilityTest.php`).
- [x] T5 Functional tests (`tests/Functional/ClientScopeVisibilityTest.php`, fixture `tests/Fixtures/DeviceExchange/ScopeVisibility`): page hides, forged approve, failing hook; SQLite, MySQL 8.4, PostgreSQL 16.
- [x] T7 Exchange and login (FR-SV-006..008): unit `ClientAuthServiceTest::testLoginGrantsOnlyTheVisibleScopes`; functional `ClientScopeVisibilityTest` (exchange, login, failing hook) and `ClientScopeVisibilityDefaultTest` (allow-all = 2.15); SQLite, MySQL 8.4, PostgreSQL 16.
- [x] T8 Audit ZPK (FR-SV-009): unit tests for a DBAL exception and a wrong return type; functional tests for widening between page and Approve, a hook answer that changes between calls (ZPK-v-1), a role lost before the fetch, exchange rotation and no memo between exchanges; SQLite, MySQL 8.4, PostgreSQL 16.
- [x] T6 Docs: USAGE, SECURITY (+ residual wording nit), UPGRADING "To 2.16.0", CHANGELOG `[Unreleased]`.
