# Feature Specification: Sign-in method of client sessions (TimeTrack 2.19.0)

**Feature Branch**: `feat/2.19.0-sign-in-method`  
**Created**: 2027-01-02  
**Status**: Implemented (2.19.0, unreleased)  
**Input**: host application #160 (option A, agreed with the host application): the desktop app's sessions say how
the person signed in (app password, device code, browser, password).

**Related docs**: [`docs/USAGE.md`](../../docs/USAGE.md#sign-in-method-of-a-session-219),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#sign-in-methods-219),
[`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-2190)  
**Code inventory (traceability)**: [`code-inventory.md`](code-inventory.md)

## User Scenarios & Testing

### User Story 1 — A person sees how each device signed in (P1)

**Acceptance**: the host's device list shows, per device or session, "Application password", "Device code",
"Browser" or "Password" (translated), and "Unknown" for a session stored before 2.19.0.

### User Story 2 — The host records its own sign-in (P1)

**Acceptance**: a host that starts and approves a request for a person who signed in directly passes `browser` or
`password` to `DeviceAuthorizationService::approve()`; every session the request issues records it. An unknown value
throws `InvalidArgumentException` and decides nothing.

### User Story 3 — Nothing breaks for existing callers and rows (P1)

**Acceptance**: every existing call of `approve()`, `issueToken()`, `issueFamilyToken()` and the view constructors works
unchanged; rows stored before 2.19.0 keep NULL and read `unknown`.

## Requirements

- **FR-SIM-001 Column**: nullable `sign_in_method` `VARCHAR(32)` on `time_track_client_tokens` and
  `time_track_device_codes`; reference SQL in `docs/sql/2.19.0` for MySQL, MariaDB, PostgreSQL and SQLite equals the
  schema tool's tables (DBAL 3 and 4).
- **FR-SIM-002 Allowed values**: `client_api.sign_in_methods` (default `app_password, device_code, browser,
  password`); each value `^[a-z][a-z0-9_]{0,31}$`; must list `app_password` and `device_code`; `unknown` reserved.
- **FR-SIM-003 Kit values**: `POST login` and `ClientAuthService::login()` record `app_password`; the device flow
  records `device_code` (the default of `approve()`).
- **FR-SIM-004 Host value**: `approve(..., ?string $signInMethod = null)` checks the value against the list before the
  request is read; an unknown one throws `InvalidArgumentException` (nothing decided, issued or audited). The value is
  stored on the request and copied to every session it issues (single and multi-family).
- **FR-SIM-005 Inheritance**: the device token exchange and the desktop update credential copy the value of the
  session they come from; `issueFamilyToken()` checks only the form, so a value removed from the list later never
  breaks a device that holds it.
- **FR-SIM-006 Listing and export**: `ClientSessionView`, `DeviceSignInView` and `ConnectedDeviceView` expose the value
  and `signInMethodLabel()` (`unknown` for null); the personal data export adds `signInMethod` to `clientSessions` and
  `deviceSignIns`; labels `sign_in_method.*` in the 7 locales.
- **FR-SIM-007 Worker safety**: `SignInMethods` is immutable and built from the configuration; the value travels as an
  argument and on the rows, never in service state.
