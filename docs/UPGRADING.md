# Upgrading

## Table of contents

- [Unreleased](#unreleased)
- [To 2.19.0](#to-2190)
  - [Schema (2.19.0)](#schema-2190)
  - [What changes (2.19.0)](#what-changes-2190)
- [To 2.18.1](#to-2181)
- [To 2.18.0](#to-2180)
  - [Activity types per person](#activity-types-per-person)
  - [Desktop identity scope](#desktop-identity-scope)
- [To 2.17.2](#to-2172)
- [To 2.17.1](#to-2171)
- [To 2.17.0](#to-2170)
- [To 2.16.0](#to-2160)
- [To 2.15.0](#to-2150)
  - [Schema (2.15.0)](#schema-2150)
  - [What changes (2.15.0)](#what-changes-2150)
- [To 2.14.0](#to-2140)
- [To 2.13.0](#to-2130)
- [To 2.12.2](#to-2122)
- [To 2.12.1](#to-2121)
- [To 2.12.0](#to-2120)
- [To 2.11.0](#to-2110)
- [To 2.10.2](#to-2102)
- [To 2.10.1](#to-2101)
- [To 2.10.0](#to-2100)
  - [Schema (2.10.0)](#schema-2100)
  - [What changes (2.10.0)](#what-changes-2100)
- [To 2.9.0](#to-290)
- [To 2.8.0](#to-280)
- [To 2.7.1](#to-271)
- [To 2.7.0](#to-270)
  - [Schema (2.7.0)](#schema-270)
  - [Sliding session expiry](#sliding-session-expiry)
  - [Several families in one approval](#several-families-in-one-approval)
- [To 2.6.0](#to-260)
- [To 2.5.1](#to-251)
- [To 2.5.0](#to-250)
  - [Schema](#schema)
  - [What changes](#what-changes)
- [To 2.4.0](#to-240)
- [To 2.3.0](#to-230)
- [To 2.2.1](#to-221)
- [To 2.2.0](#to-220)
  - [Schema](#schema-1)
  - [Nothing to do for time clients](#nothing-to-do-for-time-clients)
  - [Register a family (hosts)](#register-a-family-hosts)
- [To 2.1.0](#to-210)
  - [Schema](#schema-2)
  - [Column contract](#column-contract)
  - [Register providers](#register-providers)
  - [Back-fill existing entries](#back-fill-existing-entries)
  - [Clients and hosts](#clients-and-hosts)
- [To 2.0.0](#to-200)
  - [Before you upgrade](#before-you-upgrade)
  - [What changes](#what-changes-1)
  - [Removed](#removed)
  - [Composer](#composer)
  - [Private manager only](#private-manager-only)
  - [Host checklist](#host-checklist)
  - [1.x support](#1x-support)
- [To 1.41.0](#to-1410)
  - [Window titles are never collected (D4)](#window-titles-are-never-collected-d4)
  - [Team views: project aggregates unless billing evidence (D9)](#team-views-project-aggregates-unless-billing-evidence-d9)
  - [Breaks and clock-out stop collection (D11)](#breaks-and-clock-out-stop-collection-d11)
- [To 1.40.1](#to-1401)
- [To 1.40.0](#to-1400)
  - [Stop writing TimeTrack rows with your entity manager](#stop-writing-timetrack-rows-with-your-entity-manager)
- [To 1.39.0](#to-1390)
  - [Dialogs of the timesheet components load on demand](#dialogs-of-the-timesheet-components-load-on-demand)
- [To 1.38.0](#to-1380)
  - [The bundle declares its own identity / access-key columns (REQ-SEC-006)](#the-bundle-declares-its-own-identity--access-key-columns-req-sec-006)
- [To 1.37.0](#to-1370)
- [To 1.36.0](#to-1360)
- [To 1.35.0](#to-1350)
- [To 1.34.0](#to-1340)
- [To 1.33.0](#to-1330)
- [To 1.33.0](#to-1330-1)
  - [The private entity manager notice](#the-private-entity-manager-notice)
  - [Reading the host-flush probe as a migration list](#reading-the-host-flush-probe-as-a-migration-list)
  - [Other notices of what 2.0 removes](#other-notices-of-what-20-removes)
- [To 1.32.1](#to-1321)
- [To 1.32.0](#to-1320)
- [To 1.31.0](#to-1310)
- [To 1.30.0](#to-1300)
- [To 1.29.0](#to-1290)
- [To 1.28.0](#to-1280)
- [To 1.27.0](#to-1270)
- [To 1.26.0](#to-1260)
- [To 1.25.0](#to-1250)
- [To 1.24.2](#to-1242)
- [To 1.24.1](#to-1241)
- [To 1.24.0](#to-1240)
- [To 1.23.1](#to-1231)
- [To 1.23.0](#to-1230)
  - [Framework-free host ports (optional until 2.0)](#framework-free-host-ports-optional-until-20)
  - [Event accessors](#event-accessors)
  - [Private entity manager (`database.private_entity_manager`)](#private-entity-manager-databaseprivate_entity_manager)
  - [XML mapping (`database.mapping_type`)](#xml-mapping-databasemapping_type)
  - [User reference by id (`user_mapping: id`)](#user-reference-by-id-user_mapping-id)
  - [Coming in 2.0](#coming-in-20)
- [To 1.22.1](#to-1221)
- [To 1.22.0](#to-1220)
- [To 1.21.0](#to-1210)
- [To 1.20.0](#to-1200)
  - [To 1.20.0](#to-1200-1)
- [To 1.19.1](#to-1191)
- [To 1.19.0](#to-1190)
  - [Behaviour change: wrapper security users need `accepted_user_classes` (JV-T3)](#behaviour-change-wrapper-security-users-need-accepted_user_classes-jv-t3)
  - [Calendar readers for your meeting sync (host application spec 210)](#calendar-readers-for-your-meeting-sync-host-application-spec-210)
  - [Other additions](#other-additions)
- [To 1.18.0](#to-1180)
- [To 1.17.1](#to-1171)
- [To 1.17.0](#to-1170)
- [To 1.16.2](#to-1162)
- [To 1.16.1](#to-1161)
- [To 1.16.0](#to-1160)
- [To 1.15.0](#to-1150)
- [To 1.14.0](#to-1140)
- [To 1.13.0](#to-1130)
- [To 1.12.0](#to-1120)
- [To 1.11.0](#to-1110)
- [To 1.10.3](#to-1103)
- [To 1.10.2](#to-1102)
- [To 1.10.1](#to-1101)
- [To 1.10.0](#to-1100)
- [To 1.9.2](#to-192)
- [To 1.9.1](#to-191)
- [To 1.9.0](#to-190)
  - [To 1.9.0](#to-190-1)
- [To 1.8.0](#to-180)
- [To 1.7.0](#to-170)
- [To 1.6.0](#to-160)
- [To 1.5.2](#to-152)
- [From 1.5.0 to 1.5.1](#from-150-to-151)
- [From 1.4.0 to 1.5.0](#from-140-to-150)
- [From 1.3.7 to 1.4.0](#from-137-to-140)
- [From 1.3.6 to 1.3.7](#from-136-to-137)
- [From 1.3.5 to 1.3.6](#from-135-to-136)
- [From 1.3.4 to 1.3.5](#from-134-to-135)
- [From 1.3.2 to 1.3.3](#from-132-to-133)
- [1.2.0 (2026-08-03)](#120-2026-08-03)
  - [Install / update](#install--update)
  - [Behaviour change (manage roles)](#behaviour-change-manage-roles)
  - [New optional config](#new-optional-config)
  - [Breaking changes](#breaking-changes)
- [1.1.0 (2026-07-30)](#110-2026-07-30)
  - [Layout integration (REQ-UI-001)](#layout-integration-req-ui-001)
  - [CSS framework (REQ-UI-001)](#css-framework-req-ui-001)
- [1.0.x patch releases](#10x-patch-releases)
  - [1.0.6 (2026-07-29)](#106-2026-07-29)
  - [1.0.5 (2026-07-16)](#105-2026-07-16)
  - [1.0.4 (2026-07-13)](#104-2026-07-13)
  - [1.0.3 (2026-07-08)](#103-2026-07-08)
  - [1.0.2 (2026-07-07)](#102-2026-07-07)
  - [1.0.1 (2026-07-06)](#101-2026-07-06)
- [1.0.0 (2026-07-06)](#100-2026-07-06)
  - [Requirements](#requirements)
  - [Installation checklist](#installation-checklist)
  - [Client apps (repository only)](#client-apps-repository-only)
- [To 1.3.5](#to-135)
- [To 1.3.4](#to-134)
- [To 1.3.2](#to-132)
- [To 1.3.1](#to-131)
- [To 1.3.0](#to-130)
  - [Twig Extra Bundle (REQ-TWIG-004)](#twig-extra-bundle-req-twig-004)
  - [Twig-CS-Fixer (maintainers)](#twig-cs-fixer-maintainers)

## Unreleased

## To 2.19.0

From **2.18.1** (or 2.18.0). Two nullable columns; nothing else changes until a host passes its own sign-in method.

```bash
composer update nowo-tech/time-track-bundle
```

### Schema (2.19.0)

Apply the reference scripts of `docs/sql/2.19.0` **before you deploy 2.19.0** (default table prefix; adapt it if you
changed `table_prefix`): the 2.19 code reads and writes the columns on every client token and device request. They add
one nullable column, `sign_in_method` (`VARCHAR(32)`), to `time_track_client_tokens` (how the session was started) and
to `time_track_device_codes` (how the person who approved the request signed in; copied to every session it issues).
Existing rows keep NULL: they are listed and exported as `unknown`. No row is rewritten. A Doctrine Migrations host can
copy `demo/symfony8/migrations/Version20270102000000.php` (MySQL). To roll back, deploy 2.18 first, then run the down
script.

On a busy database (optional): `ALGORITHM=INSTANT` still takes a short metadata lock, so one long transaction on the
table blocks the `ALTER` and every query queued behind it. Run the scripts with `SET SESSION lock_wait_timeout = 5;`
(MySQL / MariaDB) or `SET lock_timeout = '5s';` (PostgreSQL, which holds the lock on both tables until `COMMIT`) and
retry when it times out. Where MySQL refuses `INSTANT` (a `ROW_FORMAT=COMPRESSED` table, or 64 instant changes
already), use `ALGORITHM=INPLACE, LOCK=NONE` instead.

MySQL 8.4 (`mysql-up.sql`):

```sql
-- TimeTrackBundle 2.19.0, MySQL 8.4, default table prefix. How a client session was started (Beacon #160): one nullable column on the client tokens and one on the device requests. Existing rows keep NULL (listed and exported as unknown). No row is rewritten.
ALTER TABLE time_track_client_tokens ADD sign_in_method VARCHAR(32) DEFAULT NULL, ALGORITHM=INSTANT;
ALTER TABLE time_track_device_codes ADD sign_in_method VARCHAR(32) DEFAULT NULL, ALGORITHM=INSTANT;
```

Rollback (`mysql-down.sql`):

```sql
-- TimeTrackBundle 2.19.0 rollback to 2.18, MySQL 8.4. Drops how a client session was started (2.19 code needs the columns: roll the code back first).
ALTER TABLE time_track_client_tokens DROP sign_in_method;
ALTER TABLE time_track_device_codes DROP sign_in_method;
```

MariaDB 10.6+ / 11.4 (`mariadb-up.sql`):

```sql
-- TimeTrackBundle 2.19.0, MariaDB 10.6+ / 11.4, default table prefix. How a client session was started (Beacon #160): one nullable column on the client tokens and one on the device requests. Existing rows keep NULL (listed and exported as unknown). No row is rewritten.
ALTER TABLE time_track_client_tokens ADD sign_in_method VARCHAR(32) DEFAULT NULL, ALGORITHM=INSTANT;
ALTER TABLE time_track_device_codes ADD sign_in_method VARCHAR(32) DEFAULT NULL, ALGORITHM=INSTANT;
```

Rollback (`mariadb-down.sql`):

```sql
-- TimeTrackBundle 2.19.0 rollback to 2.18, MariaDB 10.6+ / 11.4. Drops how a client session was started (2.19 code needs the columns: roll the code back first).
ALTER TABLE time_track_client_tokens DROP sign_in_method;
ALTER TABLE time_track_device_codes DROP sign_in_method;
```

PostgreSQL 16 / 17 (`postgresql-up.sql`):

```sql
-- TimeTrackBundle 2.19.0, PostgreSQL 16 / 17 (default table prefix). How a client session was started (Beacon #160): one nullable column on the client tokens and one on the device requests. Existing rows keep NULL (listed and exported as unknown). No row is rewritten. Adding a nullable column is metadata-only. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_client_tokens ADD sign_in_method VARCHAR(32) DEFAULT NULL;
ALTER TABLE time_track_device_codes ADD sign_in_method VARCHAR(32) DEFAULT NULL;
COMMIT;
```

Rollback (`postgresql-down.sql`):

```sql
-- TimeTrackBundle 2.19.0 rollback to 2.18, PostgreSQL 16 / 17. Drops how a client session was started (2.19 code needs the columns: roll the code back first). Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_client_tokens DROP COLUMN sign_in_method;
ALTER TABLE time_track_device_codes DROP COLUMN sign_in_method;
COMMIT;
```

SQLite 3.35+ (`sqlite-up.sql`):

```sql
-- TimeTrackBundle 2.19.0, SQLite 3.35+ (default table prefix). How a client session was started (Beacon #160): one nullable column on the client tokens and one on the device requests. Existing rows keep NULL (listed and exported as unknown). No row is rewritten. ADD COLUMN needs no table rebuild. Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_client_tokens ADD COLUMN sign_in_method VARCHAR(32) DEFAULT NULL;
ALTER TABLE time_track_device_codes ADD COLUMN sign_in_method VARCHAR(32) DEFAULT NULL;
COMMIT;
```

Rollback (`sqlite-down.sql`):

```sql
-- TimeTrackBundle 2.19.0 rollback to 2.18, SQLite 3.35+. Drops how a client session was started (2.19 code needs the columns: roll the code back first). Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_client_tokens DROP COLUMN sign_in_method;
ALTER TABLE time_track_device_codes DROP COLUMN sign_in_method;
COMMIT;
```

### What changes (2.19.0)

- **New, optional:** `client_api.sign_in_methods` (default `[app_password, device_code, browser, password]`): the values
  a session may record. It must list `app_password` and `device_code`; `unknown` is reserved. See
  [CONFIGURATION](CONFIGURATION.md#sign-in-methods-219).
- The bundle records `app_password` for `POST login` (and `ClientAuthService::login()`) and `device_code` for the device
  flow. The device token exchange and the desktop update credential copy the value of the session they come from.
- **New, optional, backwards compatible:** `DeviceAuthorizationService::approve()` takes a last argument
  `?string $signInMethod = null` (null = `device_code`). A host that starts and approves a request for a person who signed
  in directly passes its own value (Beacon's `DesktopSessionIssuer::issue()`: `browser` or `password`). A value not in
  `client_api.sign_in_methods` throws `InvalidArgumentException` before the request is read: nothing is decided, nothing
  is audited. `ClientAuthService::issueToken()` takes the same optional last argument (checked the same way);
  `issueFamilyToken()` takes it too and checks only its form, so a device keeps a value removed from the list later.
- `ClientSessionView::$signInMethod`, `DeviceSignInView::$signInMethod` (null for older rows) and their
  `signInMethodLabel()` (`unknown` for null), `ConnectedDeviceView::signInMethodLabel()`, `ClientToken::getSignInMethod()`
  and `DeviceAuthorization::getSignInMethod()`. The personal data export adds `signInMethod` to each `clientSessions` and
  `deviceSignIns` item (`unknown` for older rows). Labels: `SignInMethods::translationKeyOf()` (`sign_in_method.*`, domain
  `NowoTimeTrackBundle`, 7 locales); a host value needs its own key.
- A host that overrides `ClientAccessQueryInterface` or builds `ClientSessionView` / `DeviceSignInView` itself still
  compiles: the new constructor arguments are optional and last.
- **Custom stores:** a host with its own `ClientAccessQueryInterface`, `ClientTokenRepositoryInterface` or
  `DeviceAuthorizationRepositoryInterface` store (one that does not go through the bundle's Doctrine mapping) must
  persist and return `getSignInMethod()` (the `signInMethod:` constructor argument of `ClientToken`, the
  `sign_in_method` column of the device request) and pass `signInMethod:` to the views. Otherwise every session is
  listed as `unknown`, and the value the poll, the device token exchange and the update credential copy is lost.

## To 2.18.1

From **2.18.0**:

```bash
composer update nowo-tech/time-track-bundle
```

No database schema change, no configuration change. With `client_api.identity_scope.enabled: false` (the default)
nothing changes. With it on, two answers of `GET me` for desktop tokens change (Beacon #797 AC-6). They replace rules 4
and 8 of [To 2.18.0](#desktop-identity-scope):

4. **`GET me.features` is trimmed only for identity-only tokens** (a desktop token whose effective list holds no
   time-data scope). A token that holds a time-data scope gets the 2.17 `features`, the host's answer whatever the
   token's scopes, so a client can compare a true feature with a missing scope and offer *Approve again* (a token from
   an older sign-in lacks `monitoring:write`, `balance:read`, `meetings:read`, `workday:*` or `timesheet:*`).
   `features` is information only: each route still checks its own scope and answers `403 insufficient_scope`, and
   the time data of the body still follows the effective list: `timesheet` needs `timesheet:read`, `meetings` and
   `links.calendars` need `meetings:read`, `links.workingTime` and `links.leave` need `workday:read`, and the
   `monitoring` block needs `monitoring:write`.
8. **The identity-only `GET me` also carries `contexts` and `context`** while the option is on and you configure a
   `client_api.context.policy`. They come from the same policy as the full body: your
   `ClientContextPolicyInterface::contextsOf()` for the token's person (their own memberships, as `{key, label}`) and
   the context the request named (checked as on every request). The rest of the rule is unchanged: who you are (id,
   e-mail, name, language), `minSupportedVersion`, `features` with every time feature false, `limits.backdate`,
   `workingHours` and `daysOff` null, and no `privacy`, `limits.idle_check` or `season`. No provider of time data is
   asked. A token of rule 5 (option turned off) keeps the 2.18.0 body, without `contexts` or `context`.

Keep `contextsOf()` to the person's own contexts: an identity-only token now reads it too.

## To 2.18.0

From **2.17.2**:

```bash
composer update nowo-tech/time-track-bundle
```

From **2.17.2**. No database schema change. Nothing changes until you set `client_api.identity_scope.enabled: true` or
alias `ContextualActivityTypeProviderInterface`, **except two answers that change also with the option off**
([CHANGELOG](CHANGELOG.md) "Changed (2.18.0, also with the option off)", audit ZWB-v-3):

- `POST login` with an authenticator that grants only `monitoring:write` (or `identity:read`) answers `403
  module_forbidden` and issues no token; 2.16.0–2.17.2 issued a token with `[]` scopes (rule 10 below).
- `GET me` of a desktop token whose list holds no time-data scope (such a `[]` token stored before the upgrade) is the
  identity-only body (rule 8 below).

```bash
composer update nowo-tech/time-track-bundle
```

### Activity types per person

**Implement `Subject\ContextualActivityTypeProviderInterface` before you turn `entries.require_activity_type` on for
Bearer clients** (the desktop app, the browser extension). The client API checks the Bearer token itself and sets no
security token, so a 2.1 `ActivityTypeProviderInterface` that reads the person from `Security`, the token storage, the
session or the request stack finds none there: `GET activity-types` answers `[]`, every `activityTypeKey` is
`activity_type_unknown`, and with `require_activity_type` an interactive stop can never succeed from a client.

```php
use Nowo\TimeTrackBundle\Subject\ActivityTypeList;
use Nowo\TimeTrackBundle\Subject\ContextualActivityTypeProviderInterface;
use Nowo\TimeTrackBundle\Subject\TimeSubjectContext;

final readonly class OrganizationActivityTypes implements ContextualActivityTypeProviderInterface
{
    public function activityTypesFor(string $scopeKey, TimeSubjectContext $context): ActivityTypeList
    {
        $user = $context->actor->user(); // your user (null when only an id is known: look it up by $context->actor->id)
        // … the types of that person's organization
    }
}
```

```yaml
services:
    Nowo\TimeTrackBundle\Subject\ContextualActivityTypeProviderInterface: '@App\TimeTrack\OrganizationActivityTypes'
```

- The person is the token's on the client API, the signed-in one on the web, the owner of the time on writes. A call
  without a person gets no type. Keep the 2.1 alias or drop it: the contextual one wins when both are set.
- One class may implement both interfaces with `activityTypesFor(string $scopeKey, ?TimeSubjectContext $context = null)`.
- Host code that calls `AllocationGuard::activityType()` or `ActivityTypeCatalog::listFor()` itself (both internal)
  passes the owner (`$owner`) or a `TimeSubjectContext`, or calls `listForPerson()`.

### Desktop identity scope

Opt-in (`client_api.identity_scope.enabled`, default `false`). Before you turn it on:

1. Let the person hold `identity:read` in your `ClientScopeVisibilityInterface` (an active account, your own instance
   switch): the bundle grants it only where your visibility says so.
2. Alias `Client\ClientEffectiveScopesInterface` to a service that answers, on every request of a time token, which of
   the approved scopes the person may still hold (the web's checks, read-only, cheap). Without one every approved scope
   stays effective (2.17) and a member who loses time tracking gets `403 module_forbidden`, not identity.
3. Ship clients that treat `403 insufficient_scope` on a time-data route as "hide Time", not as a sign-out; `GET
   me/capabilities` with `modules.time: true` and a token lacking `timer:read` means "approve again".

What changes with it on: a viewer's desktop gets `["identity:read"]` in the `time` family; `GET me` / `me/capabilities`
answer the effective `scopes`; for desktop tokens `GET me.features` follow the scopes (from 2.18.1 only for identity-only
tokens; see [To 2.18.1](#to-2181)); `grantableScopes.time` lists `identity:read`. Members' lists and the browser extension are unchanged. Turning it off again revokes nothing, but an
identity-only token stays identity-only until it expires (rule 5).

**Fail-closed rules** (where the contract leaves a choice open, the bundle grants less):

1. `identity:read` is granted only when the client is known to be `desktop`: `grantableFamilies()`,
   `grantRefusal()` and `visibleScopesOf()` called without a `ClientType` never grant it.
2. With the default `AllowAllClientScopeVisibility` the scope counts as visible: hide it in your own
   `ClientScopeVisibilityInterface` wherever your instance switch is off.
3. A failing `ClientEffectiveScopesInterface` leaves the request no time-data scope: a desktop token keeps
   `["identity:read"]`, an extension token `[]`.
4. `GET me.features` follow the scopes for desktop tokens only. (Since 2.18.1: for identity-only desktop tokens only; see [To 2.18.1](#to-2181).)
5. Turning the option off revokes nothing, and an identity-only token stays identity-only until it expires: every
   time-data route answers `403 insufficient_scope`. `GET me` answers `403 module_forbidden` while your capabilities
   provider refuses the module, and otherwise the identity-only body. A desktop token whose list holds no time-data
   scope always gets the identity-only body, with the option on or off (audit ZWB-3).
6. A member who lost time tracking between Approve and the token fetch gets an identity-only token.
7. A viewer who becomes a member keeps `["identity:read"]` until they approve again: the port can only narrow the
   approved scopes, never widen them.
8. An identity-only `GET me` answers only what the consent names (who you are: id, e-mail, name, language) and the
   client metadata: `minSupportedVersion`, `features` and `limits.backdate`. In `features` every time feature is false
   and `subjects` is empty; `task_details` and `idle_keep_note` stay true, because they describe the server, not the
   person. `workingHours` and `daysOff` are null, and there is no `privacy`, `limits.idle_check`, `contexts`, `context`
   or `season` (audit ZWB-2). None of your providers is asked for time data (audit ZWB-v-6). (Since 2.18.1 it keeps
   `contexts` and `context` while the option is on; see [To 2.18.1](#to-2181).)
9. `ClientApiGuard::authenticate($request)` and `check()` called without a scope ("any valid time token") refuse a
   `time` token whose effective list holds no time-data scope with `403 insufficient_scope`, with the option on or off
   (audits ZWB-4, ZWB-v-2). That covers an identity-only token and a token your `ClientEffectiveScopesInterface`
   narrowed to nothing. The one exception is a token stored with `[]` while the option is off, which keeps the 2.17
   answer. Only the identity routes
   (`GET me`, `POST device/exchange`), `GET me/capabilities`, `POST device/code` with a Bearer and `POST logout` take
   one. **Host routes that call `authenticate($request)` with no scope:** pass the scope they need, or expect the 403.
10. `POST login` never issues an empty token. An authenticator whose scopes are only ones a password login drops
    (`monitoring:write`, `identity:read`) now gets `403 module_forbidden` and no token. Before 2.18.0 it got a token
    with `[]`, which would count as an identity token once the option is on (audit ZWB-6). A token stored with `[]` before the upgrade never becomes an
    identity token.

Also note:

- The browser extension's `GET me` is not scoped: not only `features` but the whole body (working hours, days off,
  privacy, timesheet, meetings, links, contexts, season) is the 2.17 one, even when your
  `ClientEffectiveScopesInterface` narrows the token. Only desktop tokens are scoped (rule 4). The extension's
  time-data routes still check the effective scopes, and an extension token never holds `identity:read` (audits
  ZWB-8, ZWB-v-4).
- `identity:read` is a reserved value of the `time` family, with the option on or off. A host scope family or an
  authenticator cannot use it for anything else: `POST device/code` refuses it while the option is off
  (`invalid_scope`), and a password login drops it (audit ZWB-9).

Code that builds the services itself: `ClientApiGuard`, `DeviceAuthorizationService` and
`TimeTrackClientApiController` take an optional last argument `IdentityScopePolicy $identityScopes`;
`DeviceScopeFamilyRegistry` an optional `bool $identityScope`; `CheckAllocationCommand` an optional `string
$userClass`. `ClientScope::all()` has one more case (`identity:read`): code that lists it for people should skip it while
the option is off.

## To 2.17.2

From **2.17.1**:

```bash
composer update nowo-tech/time-track-bundle
```

From **2.17.1**. No database schema change. Nothing to do when `security.allow_unauthenticated`,
`security.manager_can_view_entries`, `clients.login_rate_limit.*` and the switches of the last table are unset, literals or a
`%parameter%` that holds a literal.

**`security.allow_unauthenticated` as an environment variable** (`%env(bool:NAME)%`), directly or through a parameter: the
build now stops with `"nowo_time_track.security.allow_unauthenticated" must be a literal true or false`. The option counted as
`true` whatever the variable said, also when `security.access_checker` was set: the timer, history, timesheet, report and
device approval pages did not ask your roles or your checker. Remove it, or write the value in the environment that needs it:

```yaml
when@dev:
    nowo_time_track:
        security:
            allow_unauthenticated: true # local demos only
```

**Users without the right role get 403 from these pages from now on, and visitors are sent to the login page:** access
follows `security.access_checker` or `security.access_roles` (default `[ROLE_USER]`). Clear and warm up the cache of each
environment before you deploy.

**These options now follow the variable.** It must exist in every environment: if it does not, the service that uses it fails
with `Environment variable not found` (error 500).

| Key | Until now, with an environment variable | From now on |
| --- | --- | --- |
| `security.manager_can_view_entries` | `true` | The value of the variable. With `false` managers no longer see the entries of their team. Text that is not a boolean counts as `false` |
| `clients.login_rate_limit.max_attempts` | `0`: failed client logins were not limited | The value of the variable: **clients get `429 rate_limited` after that number of failed logins** |
| `clients.login_rate_limit.max_attempts_per_ip`, `max_attempts_per_username` | `0`: that budget was not applied | The value of the variable |
| `clients.login_rate_limit.interval_seconds` | `0`: a window of 60 seconds | The value of the variable, 60 seconds or more |

The range check of the configuration does not see the value of a variable. A budget of 0 or a negative number throws an
`InvalidArgumentException` that names the key; a value that is not a number, or a missing variable, also throws. **Every route of
the client API then answers 500 until you correct it** (login, `me`, tasks, timer, entries and export), not only the login:
check the value before you deploy. To turn the limit off, write `clients.login_rate_limit.enabled: false`.

**These switches also stop the build when they are an environment variable:** write `true` or `false`, per environment if you
need it.

| Key | Until now, with an environment variable |
| --- | --- |
| `clients.enabled` | The build stopped, or it counted as `true`: the client API was on also with the variable at `0`. If you meant to turn it off, write `false` |
| `timesheets.enabled`, `timesheets.audit_blocked_edits`, `working_time.enabled`, `imports.voidable` | The services were registered whatever the variable said, and only some of them followed it at run time |
| `client_api.device_flow.enabled` | The build stopped with a `TypeError` |

## To 2.17.1

From **2.17.0**. No database schema or configuration change. `ClientSeason::$greetingAnonymous` may now be `''` and the season
JSON then carries `"greeting_anonymous": ""` (the key stays present; `docs/schemas/season.v1.json` is `minLength: 0`).
Clients must treat `""` as "no anonymous greeting" instead of rejecting the season.

## To 2.17.0

From **2.16.0**. No schema change; nothing changes until you set `client_api.season.provider`.

- **New host port** `Nowo\TimeTrackBundle\Client\ClientUserSeasonSourceInterface::seasonFor(TimeTrackUserRef $user,
  string $locale, ?string $context): ?ClientSeason` and the options `client_api.season.provider` (null) and
  `client_api.season.allowed_origins` (`[]`). See USAGE, [Seasonal scene and greetings](USAGE.md#seasonal-scene-and-greetings-217).
- With a provider, `GET me` gains `features.season: true` and, while you return a valid season, `season`
  ([CLIENT-API](CLIENT-API.md#changes-in-217-season-in-get-me)). Without one the body is unchanged.
- The service must implement the port: anything else fails the container build. Its value objects throw on a bad value;
  `GET me` then still answers 200 without the key (one warning with the exception class).
- Send image paths root-relative (`/api/…/season/assets/<hash>.webp`): they are sent absolute on
  `client_api.task_url.origin` (set it behind a proxy, else the request origin is used and must be https). Absolute
  URLs on another origin need that exact origin in `client_api.season.allowed_origins`.
- Keep the source cheap and stateless (in-memory rules or one PSR-6 cache entry, no per-user query, no per-user state in
  properties: FrankenPHP worker mode).
- `TimeTrackClientApiController` takes two optional constructor arguments at the end, `$season` and `$defaultLocale`
  (only relevant if you build it yourself).

## To 2.16.0

From **2.15.0**. No schema change, no configuration key; nothing changes until you alias the new port.

- **New host port** `Nowo\TimeTrackBundle\Client\ClientScopeVisibilityInterface::visibleScopes(string $userId, array
  $requestedScopes): array`: which of the scopes a device request asks for the person may hold. The default,
  `AllowAllClientScopeVisibility`, keeps every scope (2.15 behaviour). To use yours, alias the interface in your
  services (see USAGE, [Scopes a person may hold](USAGE.md#scopes-a-person-may-hold-216)).
- With your service: the bundle's approval page lists only the visible scopes, and `DeviceAuthorizationService::approve()`
  grants only them (asked again under the request's lock). A family with no visible scope, or whose check throws, is
  refused with `scope_family_not_granted`, as a family the capabilities provider refuses.
- With your service the **device token exchange** gives each family only the visible scopes (none left:
  `refused: not_allowed` for that family), and **`POST login`** only the visible `time` scopes (none left:
  `403 module_forbidden`, no token). `ClientAuthService::login()` returns null in that case.
- `DeviceAuthorizationService::approve()` takes an optional seventh argument, `$shownScopes` (family => scopes your
  page showed): only those still visible are granted. The bundle's form carries them in the hidden field
  `shown_scopes`; a form posted from a page shown before the upgrade has none (every visible scope, as shown then).
- `device/token` asks the hook again at the fetch (a role lost since Approve narrows or refuses the token).
- The hook must be read-only (no writes, no locking reads); a `Doctrine\DBAL\Exception` it throws is rethrown.
- **Your own approval page**: show the scopes of `approvableFamilies()` (each family now holds only the visible scopes,
  and a family with none is left out), not the request's; or ask `visibleScopesOf($user, $family)`.
- `TimeTrackPages::deviceConfirmPage()` takes an optional fourth argument, the scopes to show (null = every requested
  scope, as before).

## To 2.15.0

From **2.14.0**. One nullable column; nothing else changes until a family sets one of the new keys.

### Schema (2.15.0)

Apply the reference scripts of `docs/sql/2.15.0` **before you deploy 2.15.0** (default table prefix; adapt it if you
changed `table_prefix`): the 2.15 code reads the column on every token. They add one nullable column,
`origin_issued_at`, to `time_track_client_tokens`: the start of the device's session of a family, carried by the tokens
the device token exchange mints for a family with its own windows. Existing rows keep NULL (their issue time counts); no
row is rewritten. A Doctrine Migrations host can copy `demo/symfony8/migrations/Version20261223000000.php` (MySQL). To
roll back, deploy 2.14 first, then run the down script.

MySQL 8.4 (`mysql-up.sql`):

```sql
-- TimeTrackBundle 2.15.0, MySQL 8.4, default table prefix. Session windows per scope family (host application spec 318, audit ZPH-1): one nullable column on the client tokens with the start of the device's session of the family, carried by the tokens the device token exchange mints. Existing rows keep NULL (their issue time counts). No row is rewritten.
ALTER TABLE time_track_client_tokens ADD origin_issued_at DATETIME DEFAULT NULL, ALGORITHM=INSTANT;
```

Rollback (`mysql-down.sql`):

```sql
-- TimeTrackBundle 2.15.0 rollback to 2.14, MySQL 8.4. Drops the carried start: a token minted by an exchange then counts its family's cap from its own issue time (2.15 code needs the column: roll the code back first).
ALTER TABLE time_track_client_tokens DROP origin_issued_at;
```

MariaDB 10.6+ / 11.4 (`mariadb-up.sql`):

```sql
-- TimeTrackBundle 2.15.0, MariaDB 10.6+ / 11.4, default table prefix. Session windows per scope family (host application spec 318, audit ZPH-1): one nullable column on the client tokens with the start of the device's session of the family, carried by the tokens the device token exchange mints. Existing rows keep NULL (their issue time counts). No row is rewritten.
ALTER TABLE time_track_client_tokens ADD origin_issued_at DATETIME DEFAULT NULL, ALGORITHM=INSTANT;
```

Rollback (`mariadb-down.sql`):

```sql
-- TimeTrackBundle 2.15.0 rollback to 2.14, MariaDB 10.6+ / 11.4. Drops the carried start: a token minted by an exchange then counts its family's cap from its own issue time (2.15 code needs the column: roll the code back first).
ALTER TABLE time_track_client_tokens DROP origin_issued_at;
```

PostgreSQL 16 (`postgresql-up.sql`):

```sql
-- TimeTrackBundle 2.15.0, PostgreSQL 16 (default table prefix). Session windows per scope family (host application spec 318, audit ZPH-1): one nullable column on the client tokens with the start of the device's session of the family, carried by the tokens the device token exchange mints. Existing rows keep NULL (their issue time counts). No row is rewritten. Adding a nullable column is metadata-only. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_client_tokens ADD origin_issued_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
COMMIT;
```

Rollback (`postgresql-down.sql`):

```sql
-- TimeTrackBundle 2.15.0 rollback to 2.14, PostgreSQL 16. Drops the carried start: a token minted by an exchange then counts its family's cap from its own issue time (2.15 code needs the column: roll the code back first). Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_client_tokens DROP COLUMN origin_issued_at;
COMMIT;
```

SQLite 3.35+ (`sqlite-up.sql`):

```sql
-- TimeTrackBundle 2.15.0, SQLite 3.35+ (default table prefix). Session windows per scope family (host application spec 318, audit ZPH-1): one nullable column on the client tokens with the start of the device's session of the family, carried by the tokens the device token exchange mints. Existing rows keep NULL (their issue time counts). No row is rewritten. ADD COLUMN needs no table rebuild. Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_client_tokens ADD COLUMN origin_issued_at DATETIME DEFAULT NULL;
COMMIT;
```

Rollback (`sqlite-down.sql`):

```sql
-- TimeTrackBundle 2.15.0 rollback to 2.14, SQLite 3.35+. Drops the carried start: a token minted by an exchange then counts its family's cap from its own issue time (2.15 code needs the column: roll the code back first). Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_client_tokens DROP COLUMN origin_issued_at;
COMMIT;
```

### What changes (2.15.0)

- **New, optional:** `client_api.device_flow.scope_families.<key>.session_idle_ttl` (600 s to 315360000 s) and
  `session_absolute_ttl` (60 s to 315360000 s), and the matching optional arguments `sessionIdleTtl` /
  `sessionAbsoluteTtl` of `DeviceScopeFamily` for providers. They only shorten the `clients.*` windows for that family
  ([CONFIGURATION](CONFIGURATION.md#session-windows-of-a-family-215)).
- **Per device, also through the exchange:** a token the device token exchange mints for such a family inherits the
  start of the device's session of the family and the device's last use of it. Past the family's windows the exchange
  answers `approval_required` for the family and keeps the device's tokens of it; the device needs an approval.
- **Existing tokens:** once a family sets a window, its tokens already issued are refused when they are past it (cap
  counted from the issue time, or from the carried start; idle time from the last use). Expect those devices to sign in
  again; no revocation is needed. Their stored expiry is not rewritten. Rows from before 2.15 have no carried start:
  their own issue time counts, and their next exchange carries the time token's start, which is never later.
- **Last use:** since 2.15.0 the client API writes a token's last-used time only for a request that passed every check
  (account, credential, rate limit, family, scope, context, module). A refused request (`401`, `403`, `429`) no longer
  moves it. Session lists therefore show the last accepted request.
- **Family registry failures:** a provider that throws while a token of its family is checked now refuses the token
  (`401 invalid_token`, logged once at error level) instead of failing the request. Keep providers cheap and free of I/O
  that can fail.
- **API:** `ClientAuthService` gains an optional last constructor argument (`$families`, the family registry; wired by
  the bundle), `effectiveExpiryOf()`, `exchangeLineage()`, and two optional last arguments of `issueFamilyToken()`
  (`$originIssuedAt`, `$lastUsedAt`). `ClientToken` gains `getOriginIssuedAt()` / `getSessionOriginAt()` and two
  optional last constructor arguments; `ClientSessionRecord` gains `issuedAt`, `lastUsedAt` and `originIssuedAt`
  (null when a custom store does not read them: such sessions are not counted, and the exchange falls back to the time
  token's start). A hand-built `ClientAuthService` without the registry keeps the 2.14 windows.
- **Docs:** the Vault scope in the examples is `vault:read` (2.14.0 already changed USAGE and CONFIGURATION; the test
  fixtures follow now).

## To 2.14.0

From **2.13.0** (no schema change, no configuration change). `DeviceAuthorizationService::approve()` gains an optional
sixth argument, `confirmationsOf()` and `DeviceConfirmationsChangedException` are new; nothing else of the public API
changed.

- **The bundle's approval page** carries a new hidden field, `confirmations`: the families it showed as needing a
  confirmation. When that list differs from the one of now (the exchange setting of a family changed while the page was
  open), the request is shown again and nothing is decided. A page shown before the upgrade, sent after it, is shown again
  when a family of the request needs a confirmation. If you override the page's templates, keep printing the whole form.
- **Your own approval page** (`default_page: false`): do the same. Put `confirmationsOf()` (sorted, joined with commas)
  in the form, pass it back as the sixth argument of `approve()` and show the request again on
  `DeviceConfirmationsChangedException` (nothing was decided). Never fill `$confirmed` from a box that you ticked
  beforehand ([USAGE](USAGE.md#your-own-approval-code)).
- **`deny()` and `approve()` on a request linked to another user's token** throw `DeviceAuthorizationRefusedException`
  (`device_link_mismatch`) and leave the request pending for its owner: nothing is saved. Up to 2.13.0 both denied it,
  and the device got `access_denied`; now it keeps getting `authorization_pending` until its owner decides or it expires.
  `approve()` still audits `device_denied` with that reason per offered family; `deny()` audits nothing.
  `denyNotGranted()` returns false there.
- **`approve()` on a request whose device ended** removes the request at once (it threw
  `DeviceAuthorizationNotPendingException` and left the request pending until the device polled or it expired). A request
  linked to another user's token is refused with `device_link_mismatch` before the device is checked.
- **Names of apps** lose more characters that render blank, and are cleaned before they reach your
  credential minter (`DeviceCredentialRequest::$clientName`) and the token row, also for requests stored before.
- **Ending a device**, and ending its desktop update credentials, may read the device's sessions more than once inside
  its unit (PostgreSQL: so it also ends a token committed meanwhile through another `time` session of the device). A
  custom token store's `lockDeviceSessions()` is called until it returns no new session; after 10 passes that still
  found new ones the call fails with `TransientStorageFailure` (nothing deleted, retry).
- **"Sign out everywhere"** (`ClientTokenRevoker::revokeAllForUser()`) on the bundle's Doctrine store reads and deletes
  the person's tokens again until none is left, and replays a transient failure up to three times when no transaction of
  yours is open. Inside your transaction the failure reaches you at once: retry.
- **Names of apps** are also put in Unicode normalisation form C, keep at most two combining marks per character, and
  every run of spaces becomes one space.

## To 2.13.0

From **2.12.2** (no schema change). With no family set to `limited` or `denied` the exchange and the approvals answer as in
2.12.2, with three differences for everyone: a request ends with the device that linked it, the approval page quotes the
name of the app, and the token of an approved request is saved inside the request's transaction.

- **Decide per family (recommended with the device token exchange on).** `POST device/exchange` gives a `time` token's
  holder every family its owner may use, with every scope and no approval. For a family that opens stored secrets, set
  `exchange: denied` (or `limited` with `exchange_scopes`) in `client_api.device_flow.scope_families.<key>`, or pass
  `DeviceFamilyExchange::Denied` as the fourth argument of `DeviceScopeFamily` in your provider
  ([USAGE](USAGE.md#what-the-token-exchange-may-give-213)). The upgrade alone protects nothing.
- **Before you set it on a family already in use:** clients get `refused: "approval_required"` and must send the person
  to the approval page; older clients hide the module. Tokens the exchange gave before stay valid and are renewed by use:
  revoke those sessions if you do not want that. **In this order:** deploy the setting on every server and restart every
  worker first, then revoke the sessions. A server that still runs the old setting would give a new token after your
  revocation.
- **Every place of yours that calls `DeviceAuthorizationService::approve()`** (an approval page, an in-app sign-in): a
  `denied` family is granted only when the new fifth argument `$confirmed` names it. Without it the family is left out,
  and when nothing else is approved `approve()` throws `DeviceAuthorizationRefusedException` with the new reason
  `scope_family_not_confirmed`. Pass only what the person ticked or answered for that very family, never the list of
  families they may use ([USAGE, with an example](USAGE.md#your-own-approval-code)). With no `denied` family nothing
  changes.
- **Your own approval page** (`default_page: false`): show a box per family, also for a single family when
  `needsConfirmation()` is true for it, and tick only `preselectedFamilies()` of the families you show.
- **The bundle's approval page** shows a request for one `denied` family with an unticked box (new texts
  `device.confirm_intro_tick`, `device.nothing_ticked`). Approve with nothing ticked denies the request and says so.
- **The name of the app** is shown in quotes, as what the app calls itself; invisible and direction characters are removed
  from it. If you override `device.confirm_intro`, `device.confirm_intro_family` or `device.confirm_intro_families`, put
  `%client%` in quotes too.
- **A request linked to a device ends with that device** (since 2.9 it did not): when the device has no live session left,
  because it signed out, was revoked or expired, its pending or approved requests answer `expired_token`, `approve()`
  throws `DeviceAuthorizationNotPendingException` and credentials already created are revoked. A request that no device
  linked is not affected.
- **Polls (`POST device/token`, `DeviceAuthorizationService::poll()`)** replay a transient failure once (a deadlock, a lock
  wait timeout, MariaDB 11.6.2+ error 1020 with `innodb_snapshot_isolation=ON`) when no transaction is open on the bundle's
  connection, so one poll can wait up to twice your server's lock wait timeout. Inside your transaction the failure
  reaches you at once. On MariaDB 11.8 a poll that waited for a revocation of its device now answers `expired_token`
  instead of failing.
- **Your own sign-in routes** that call `ClientAuthService::issueFamilyToken()` are not covered by the setting.
- **The token is saved inside the request's transaction** (until 2.12 after it): `poll()` consumes the request, locks a
  session of the linked device and calls `ClientAuthService::issueFamilyToken()` in one unit of the bundle's Doctrine
  connection. A custom token store that writes outside that connection (another connection, another database, a remote
  service) is not part of the unit: when the commit fails it keeps a token that no device received (revoke it, or make the
  store join the transaction), and its own `lockById()` lock may end before the token is saved.
- **Custom token stores:** fill the new optional `ClientSessionRecord::$scopes` and `$expiresAt` in
  `findDeviceSessions()`. Without the scopes, an exchange of a `limited` family also replaces a token with more scopes that
  the person approved. Without the expiry, a session that expired and is still stored counts as live. A store that does not
  implement `DeviceClientTokenRepositoryInterface` is not asked about the linked device.
- **Configuration in several files:** a later file cannot turn `limited` into `denied`, because `exchange_scopes` of the
  earlier file stays; the container build fails. Change the earlier file.
- `DeviceScopeFamilyProviderInterface`, `DeviceClientTokenRepositoryInterface` and every other public interface are
  unchanged.

## To 2.12.2

From **2.12.1** (a patch: no schema change, nothing to configure).

- **Imports.** Outside your transaction `ImportedTimeEntryWriter::upsertMany()` / `upsert()` / `upsertForPerson()` now
  replay a batch that failed transiently (a deadlock, a lock wait timeout, MariaDB 11.6.2+ error 1020 with
  `innodb_snapshot_isolation=ON`) up to 3 attempts in all before `TransientStorageFailure` reaches you (audit ZNJ-v-I4);
  inside your transaction it reaches you at once (retry your whole transaction). A lock wait timeout is replayed too, so
  one call can wait up to 3 times your server's lock wait timeout (`innodb_lock_wait_timeout`, 50 s by default; the
  bundle sets none). An importer that already retries `TransientStorageFailure` keeps working; it simply sees it less.
  Your `time_entry.imported` listeners run once, after the batch committed: an exception they throw reaches the
  caller and the batch is not replayed (audit ZNO-L1), so do not count on the writer to retry a listener's own write.
- **Custom token stores (audit ZNJ-v-I1).** If your store implements `LockingCredentialClientTokenRepositoryInterface`,
  also implement `TransactionStateClientTokenRepositoryInterface` (`isTransactionActive()`) to keep the 2.12.1 replay of
  `revokeByCredential()`: without it the removal unit is no longer replayed (it might be inside your transaction), and a
  transient failure reaches you at once. The same applies to the revocation's replay of a lock wait timeout (audit
  ZNJ-v-I2): up to 3 times the server's lock wait timeout per call.

## To 2.12.1

From **2.12.0** (a patch: no schema change, no API change, nothing to configure).

- `ClientTokenRevoker::revokeByCredential()` without the device cascade now deletes the credential's tokens in one unit
  of the token store that locks the credential's time session rows first (audit ZNE-v2-I1), so a desktop update
  credential issued while the revocation waited is deleted too. Inside your own transaction it is a savepoint and its
  row locks are kept until you commit or roll back, as for the other revocations. Outside your transaction a transient
  failure of that unit (a deadlock, MariaDB 11.6.2+ error 1020 with `innodb_snapshot_isolation=ON`) is replayed up to
  3 attempts in all before `TransientStorageFailure` reaches you; inside it, it reaches you at once (retry your whole
  transaction).
- **Custom token stores.** A store that implements `LockingCredentialClientTokenRepositoryInterface` gets the new unit
  (it calls `findSessionsByCredentialId()`, `lockRowById()`, `removeByCredentialId()`, `lockSessionsByCredentialId()`
  and `removeByIds()` inside `inTransaction()`); a store without it keeps the single `removeByCredentialId()` call.

## To 2.12.0

From **2.11.x** (a minor: no schema change, no BC break). Nothing changes until you set
`client_api.update_credential.enabled: true`.

- **What it is.** A per-device desktop update credential, returned once next to the session token of a desktop sign-in
  (`POST login` with `clientType: desktop`, `POST device/token` of a desktop's `time` token) as
  top-level `update_credential` (an opaque string) and `update_credential_expires_at`. It opens your desktop updater route only, so a signed-out desktop app keeps
  updating. Stored as a SHA-256 in `time_track_client_tokens` (scope family `desktop_update`): no migration.
- **Host-owned desktop sign-in routes must call the issuer.** If your desktop signs in through your own controllers
  (for example a browser code + PKCE exchange or an in-app sign-in form that issues the desktop's `time` session token
  through the bundle), call `Client\DesktopUpdateCredentialIssuerInterface::issueForSession($plainTimeToken,
  $presented, $clientIp)` (a public service) right after issuing that token, with `$presented` = the request body's
  `update_credential`, and add the result with `IssuedUpdateCredential::addTo($payload)` (top-level `update_credential`
  and `update_credential_expires_at`). Same rotation, `max_per_user` eviction and lock order as `POST login` /
  `POST device/token`. It answers null (send the answer without the fields) when the feature is off, the token is not a
  desktop `time` session, the user checker refuses the account, or the issue failed on a storage conflict. Pass **only
  the plain token you just issued** for that sign-in, and call it **after your own transaction committed**: inside an
  open transaction a storage failure is rethrown instead (so your rollback is not hidden). Without this call such
  sign-ins return no update credential.
- **Do not call `revokeByCredential()` on the time credential at sign-out**: it ends the device's update credential too
  (the row shares the session's credential id). A sign-out through `POST logout` or the device cascade keeps it.
- **Custom token stores:** `DeviceClientTokenRepositoryInterface::countByCredentialId()` must not count rows of the
  `desktop_update` scope family (the device cascade's orphan check relies on it). Optional new capabilities:
  `UpdateCredentialClientTokenRepositoryInterface` (`findUpdateCredentials()`, for `max_per_user`) and
  `TransactionStateClientTokenRepositoryInterface` (`isTransactionActive()`); the Doctrine store has both.
- **Wire your updater route** with `ClientApiGuard::authenticateUpdater($request)` instead of
  `authenticateAnyFamily()`: it returns `Dto\ClientUpdaterAccess` (`via`: `session` or `update_credential`,
  `clientType`) or the error response to return as is (`401 invalid_token`, `429 rate_limited` with `Retry-After`, and
  for a session token the `403` answers of `authenticateAnyFamily()`). It carries no user: answer the update for
  everyone alike. Every other client API route answers `401` to an update credential.
- **Options:** `client_api.update_credential.ttl` (default 15552000 s = 180 days, 3600 s to 2 years),
  `rate_limit.per_credential` (30), `rate_limit.per_ip` (600) and `rate_limit.window_seconds` (3600), on top of
  `client_api.rate_limit.per_ip`. Keep `client_api.rate_limit.cache_pool` shared by every web server.
- **Revocation is already wired** through what you call today: `ClientTokenRevoker::revokeById()` /
  `revokeSession()` of the device's `time` session (removing the device, also with the feature off), `revokeByCredential()`
  (it shares the session's credential id), `revokeAllForUser()`, the user checker and the user row's foreign key. Your device list
  (`ConnectedClientDevicesQueryInterface::devicesOf()`) shows it as the `desktop_update` family; revoke it with
  `revokeById()` of its session id. A sign-out never revokes it.
- **Not tied to your host credential's state.** `ClientCredentialStateInterface` is **not** asked for an update
  credential, and its row never counts as "a token using" the host credential: the device cascade's orphan check
  (`OrphanedCredentialRevokerInterface`) on a sign-out runs exactly as if it did not exist, so a per-family app password
  removed once no token uses it, or a host credential you mark inactive, leaves the update credential valid.
  `revokeByCredential()` / `revokeAllForUser()` / device removal still end it.
- **New optional port `Client\UpdateCredentialStateInterface::isActive(ClientSessionView $credential): bool`**
  (`client_api.update_credential.state`, a service id), asked on every updater request with an update credential, after
  the user checker (which still applies); `false` answers `401 invalid_token` (audited `request_denied`, reason
  `credential_inactive`). It gets the row without its hash (`id`, `ownerId`, `credentialId`, `deviceKey`, `clientName`,
  `createdAt`, `lastUsedAt`, `expiresAt`); a typical answer is "the user is active and the device was not removed". Keep it
  stateless (worker mode) and never log its argument. Default (`AllowAllUpdateCredentialState`): allowed until expiry
  or revocation. **Important:** hosts that disable people or revoke access **only** through `ClientCredentialStateInterface` must implement
  `UpdateCredentialStateInterface`, or call `revokeByCredential()` / `revokeAllForUser()`, otherwise update credentials
  keep working up to their ttl.
- **`client_api.update_credential.max_per_user`** (default 5, at least 1): the most update credentials one person holds;
  an issue beyond it deletes the oldest in the same unit (audited `token_revoked`, reason `update_credential_evicted`).
  Clients should always present the credential they hold at sign-in, so their own is rotated instead.
- **A failed issue no longer fails the sign-in**: a storage failure of the issue is logged (exception class only) and the
  sign-in is answered without the field.
- **New route** `update_credential_revoke` (`POST /api/time-track/v1/updates/desktop/credential/revoke` and the unversioned
  alias): the app revokes its own credential. A host with `client_api.routes.include` adds it to the list.
- **Custom token stores** need `Repository\DeviceClientTokenRepositoryInterface` (the bundle's Doctrine store has it)
  to issue update credentials; without it a desktop sign-in with the feature on fails with a `LogicException`.
- **Reserved family:** a scope family named `desktop_update` (host provider or `client_api.device_flow.scope_families`)
  now fails the build.

## To 2.11.0

From **2.10.x** (a minor: no schema change, no BC break). Nothing changes until you pass allowed targets in your claims.

- **Provider mode only (`timesheets.scope_mode: provider` with a `scope_provider`, `imports.claim_rescope: true` by
  default).** A claim (`ImportedTimeEntryClaim` in `upsert*()`, or `moveToUser()`) may now take a person's entry
  stored under the claim's own `scopeKey` and re-scope it to your provider's `scopeKeyForTask()` for the claimant, when
  that key is among its `scopesFor()` **and** in the claim's new `allowedTargetScopes` (null or empty = never: the 2.10
  `Mismatch`). Such claims were a `Mismatch` / `refusedScope` before.
- **The claim's `scopeKey` now carries authorization meaning (audit ZHZ-L1).** It says "the entries stored under this
  scope may move to this user": pass exactly the scope you stored the person's rows under at import (the board's tenant
  key), and only for a user entitled to that board's tenant. Pass in `allowedTargetScopes` only the scopes that user is
  entitled to for that board (the host application: `org-<uuid>` for active members with project access; a personal project's
  `user-<claimant>` for project members only; otherwise none). A claimant outside the tenant may be keyed by your
  provider to a personal fallback: leave it out of the list and the hours stay in the tenant.
- **Unmapping (same mode):** `moveToPerson($from, new ImportedTimeEntryPerson($ref, $name, $tenantKey))` also takes the
  rows of `$from` in your provider's key for that user and task (among its `scopesFor()`) and writes `$tenantKey` back.
  You vouch that `$tenantKey` is that board's import key; a key your provider's `TimesheetScopeLookupInterface` knows
  as a scope is refused, and without that lookup no release re-scopes. `moveBetweenUsers()` is unchanged.
- **Erased people:** stop sending rows for a person you erased; a row removed between the import's read and its lock
  is created again for the claimant (audit ZHZ-I1).
- **Audit:** `TimeEntryImportedEvent::getPreviousScopeKey()`; `TimeEntriesMovedEvent::getRescopedCount()` /
  `getRescopedScopes()` (previous scope, new scope, count). Store them with the rest of the event.
- **Locks:** with re-scoping on, a batch with a claim runs under the claimants' owner locks also with timesheets off,
  and each re-scoped entry is locked (`FOR UPDATE`) in that unit (CONCURRENCY: a rare deadlock with a concurrent
  `moveToUser()`, rolled back and retryable).
- **Off switch:** `imports.claim_rescope: false` keeps the 2.10 rule. **Custom stores:** implement
  `Repository\ImportedTimeEntryRescopingOwnerRepositoryInterface` to get the re-scope. `scope_mode: single`, no
  provider, or an `ImportedTimeEntryWriter` you build yourself (`$rescopeClaimedPeople`, default false): no change.

## To 2.10.2

From **2.10.1** (a documentation-only patch: no schema change, no code change, no action needed).

## To 2.10.1

From **2.10.0** (a patch: no schema change, no code change needed).

- **`revokeByCredential()` inside your transaction (audit ZHS-1).** The credential's time sessions are now found with
  a locking read (`SELECT … FOR UPDATE` on `credential_id`, through the existing `time_track_client_tokens_credential_idx`),
  so a time session issued from the credential after your transaction's first read (MySQL / MariaDB REPEATABLE READ)
  is found and its device's family tokens end too. The lookup runs in a unit of its own: outside your transaction its
  locks are released at once; inside it they are held until you commit — keep that transaction short.
- **Custom token stores.** Implement the new optional `Repository\LockingCredentialClientTokenRepositoryInterface::lockSessionsByCredentialId()`
  (the sessions of one credential, `SELECT … FOR UPDATE`, that credential's rows only, in id order, never a token
  hash) to get the same guarantee; a store without it keeps the plain `findSessionsByCredentialId()` read (call the
  revoker outside your own transaction then). `LockingDeviceClientTokenRepositoryInterface` is unchanged, so a store
  written for 2.10.0 needs no change.

## To 2.10.0

From **2.9.x** (a minor: one additive index, no code change needed).

### Schema (2.10.0)

The device cascade (sign-out or revocation of a device's time session with the exchange on) now reads the device's
sessions with a device-scoped locking read (audit ZHP-L1). It relies on one new index of the client tokens on
`(device_key, user_id)`. **Create it before you deploy 2.10.0.** Without it the bundle stays correct (the same tokens
end), but more rows are locked while a device ends — on MySQL every token of the owner, on MariaDB the whole table (a
full primary-key scan; audit ZHS-2) — so two devices of one person (MariaDB: of any two people) ended at the same
moment can deadlock (`TransientStorageFailure`, `409` + `CONFLICT_001`, nothing deleted, retry). PostgreSQL locks
only the returned rows either way. No column is added and no row is rewritten.

Apply the reference scripts of `docs/sql/2.10.0` (default table prefix: with `table_prefix` replace
`time_track_client_tokens` by your prefixed table name; the index name may stay). The demo migration
`demo/symfony8/migrations/Version20261202000000.php` carries the MySQL statements.

MySQL 8.4 (`mysql-up.sql`, online: no lock on reads or writes while it builds):

```sql
-- TimeTrackBundle 2.10.0, MySQL 8.4, default table prefix. Device-scoped locking read of the device cascade (audit ZHP-L1): one secondary index on the device key and the owner of every client token, so that revoking one device locks only that device's rows. Additive: no column, no row rewritten; run it before deploying 2.10.0 (without it the bundle stays correct, only more contended). Built online (INPLACE, no lock on reads or writes).
CREATE INDEX time_track_client_tokens_device_idx ON time_track_client_tokens (device_key, user_id) ALGORITHM=INPLACE LOCK=NONE;
```

MariaDB 10.6+ / 11.4 (`mariadb-up.sql`):

```sql
-- TimeTrackBundle 2.10.0, MariaDB 10.6+ / 11.4, default table prefix. Device-scoped locking read of the device cascade (audit ZHP-L1): one secondary index on the device key and the owner of every client token, so that revoking one device locks only that device's rows. Additive: no column, no row rewritten; run it before deploying 2.10.0 (without it the bundle stays correct, only more contended). Built online (INPLACE, no lock on reads or writes).
CREATE INDEX time_track_client_tokens_device_idx ON time_track_client_tokens (device_key, user_id) ALGORITHM=INPLACE LOCK=NONE;
```

PostgreSQL 16 (`postgresql-up.sql`, built `CONCURRENTLY` outside a transaction; a Doctrine Migrations host that wants
one transaction drops `CONCURRENTLY` and accepts the write lock of the build):

```sql
-- TimeTrackBundle 2.10.0, PostgreSQL 16 (default table prefix). Device-scoped locking read of the device cascade (audit ZHP-L1): one secondary index on the device key and the owner of every client token, so that revoking one device locks only that device's rows. Additive: no column, no row rewritten; run it before deploying 2.10.0 (without it the bundle stays correct, only more contended). The index is built CONCURRENTLY, outside a transaction (a Doctrine Migrations host that wants one transaction drops CONCURRENTLY and accepts the write lock of the build). Run with psql.
\set ON_ERROR_STOP on
CREATE INDEX CONCURRENTLY time_track_client_tokens_device_idx ON time_track_client_tokens (device_key, user_id);
```

SQLite 3.35+ (`sqlite-up.sql`):

```sql
-- TimeTrackBundle 2.10.0, SQLite 3.35+ (default table prefix). Device-scoped locking read of the device cascade (audit ZHP-L1): one secondary index on the device key and the owner of every client token, so that revoking one device locks only that device's rows. Additive: no column, no row rewritten; run it before deploying 2.10.0 (without it the bundle stays correct, only more contended). Run with the sqlite3 CLI.
.bail on
CREATE INDEX time_track_client_tokens_device_idx ON time_track_client_tokens (device_key, user_id);
```

Rollback to 2.9 (`*-down.sql`) drops the index only (no data):

```sql
-- TimeTrackBundle 2.10.0 rollback to 2.9, MySQL 8.4. Drops the device index only (no data): the device cascade stays correct and locks more rows than the device's.
DROP INDEX time_track_client_tokens_device_idx ON time_track_client_tokens;
```

```sql
-- TimeTrackBundle 2.10.0 rollback to 2.9, MariaDB 10.6+ / 11.4. Drops the device index only (no data): the device cascade stays correct and locks more rows than the device's.
DROP INDEX time_track_client_tokens_device_idx ON time_track_client_tokens;
```

```sql
-- TimeTrackBundle 2.10.0 rollback to 2.9, PostgreSQL 16. Drops the device index only (no data): the device cascade stays correct and locks more rows than the device's. Run with psql.
\set ON_ERROR_STOP on
DROP INDEX CONCURRENTLY IF EXISTS time_track_client_tokens_device_idx;
```

```sql
-- TimeTrackBundle 2.10.0 rollback to 2.9, SQLite 3.35+. Drops the device index only (no data): the device cascade stays correct and locks more rows than the device's. Run with the sqlite3 CLI.
.bail on
DROP INDEX time_track_client_tokens_device_idx;
```

`doctrine:schema:update --dump-sql` (or `doctrine:migrations:diff`) shows the same `CREATE INDEX` on a host that builds
its schema from the mapping.

### What changes (2.10.0)

- **Revocations inside your transaction.** `revokeById()` / `revokeSession()` / `revokeByCredential()` of a time session
  may now be called inside a transaction of yours that has already read: the cascade's locking read still sees the
  family tokens an exchange committed since (2.9.0 documented this as a residual: call the revoker outside your
  transaction). The locks are held until your transaction ends: keep it short. For `revokeByCredential()` this holds
  in 2.10.0 only for the time sessions that existed in your snapshot; 2.10.1 extends it to a time session issued from
  the credential since (audit ZHS-1, see [To 2.10.1](#to-2101)).
- **Custom token stores.** Implement `Repository\LockingDeviceClientTokenRepositoryInterface::lockDeviceSessions()`
  (the sessions of one device, `SELECT … FOR UPDATE`, that device's rows only, never a token hash) to get the same
  guarantee; a store with only `DeviceClientTokenRepositoryInterface` keeps the 2.9.0 plain read.

## To 2.9.0

From **2.8.x** (a minor: no schema change, nothing to do unless you opt in).

- **Device token exchange (opt-in).** Set `client_api.device_flow.exchange.enabled: true` (the device flow on, a
  family-aware `credential_issuer`). Make the minter also implement `OrphanedCredentialRevokerInterface` so rotated and
  orphaned credentials are revoked in your list, and use a `client_api.rate_limit.cache_pool` shared by every web server
  (the replay guard lives there). To tell "switched off" from "not allowed", implement
  `Client\ClientCapabilityRefusalReasonInterface` on your capabilities provider (optional). Publishing a subset of the
  client routes (`client_api.routes.include`)? Add `device_exchange` (it needs `logout`). **Configure
  `client_api.capabilities.provider` too (strongly recommended):** without one every registered family is granted to
  every person who holds a time token, with no approval page; the container build writes that to its compiler log.
- **Device sign-out with the exchange on.** `POST logout` with a time token, `revokeById()` / `revokeSession()` of a
  time session and `revokeByCredential()` of a credential behind time sessions now end the device's other family
  sessions too, in one unit that locks the time token first. Off, nothing changes. A minted family token never expires
  after its time token. Only a malformed exchange body is `400`; any other failure goes to your error handling.
- **Custom token stores.** The exchange and the cascade need `Repository\DeviceClientTokenRepositoryInterface` (the
  Doctrine store implements it: `lockById()`, `lockRowById()`, `findDeviceSessions()`, `findSessionsByCredentialId()`,
  `removeByIds()`, `countByCredentialId()`, `inTransaction()`); without it they throw `LogicException`.
- **Void imported time (opt-in).** Set `imports.voidable: true` and grant the `void_imported` access-check action to
  your managers (denied by default). The bulk `ImportedTimeEntryVoidService` is **denied by default** too: grant
  `ImportedTimeEntriesVoidAccessCheckEvent` (`TimeTrackEvents::IMPORTED_TIME_ENTRIES_VOID_ACCESS_CHECK`; the actor, the
  criteria, the direction; asked once per call) after your own check, and narrow the criteria to the tenant with
  `ImportedTimeEntryCriteria`'s `scopeKey`; without a grant every call is refused `forbidden`. With it on,
  `remove*()` keeps voided entries: a custom `FilteredImportedTimeEntryStoreInterface` should fill the row's `voided`
  key (a store that leaves it out deletes voided rows) and delete a row only while it is still not voided.
- **Event listeners.** `TimeEntryVoidedEvent` / `TimeEntryUnvoidedEvent` may now concern an imported entry
  (`externalSource` set); for an ownerless one `ownerId` is `''` and `personRef` is set. `ClientApiEvent::toArray()`
  adds `deviceKey` only on the exchange's and the cascade's events.

## To 2.8.0

From **2.7.1** (a minor: no schema change, nothing to do unless you opt in).

- **Periods per scope (opt-in).** Return scopes with `periods` (4th `TimesheetScope` argument) from your scope policy and
  implement `Timesheet\TimesheetScopeLookupInterface::scope($key)` so approvers and the auto-lock command see the same
  periods. Add only future change dates (`TimesheetScope::nextChangeDate()`); an invalid map throws when the scope is
  built. `TimesheetService::periodKind()` is deprecated: use `periodOn()` / `period()`.
- **Withdraw reason.** `timesheets.withdraw_reason` defaults to `optional`: a withdraw without a reason works as before;
  the inline week-grid withdraw button is unchanged. Set `required` to demand one (pass `options.dialog_urls.withdraw` so
  the owner gets the dialog; the inline button then carries the field). Listeners of `TIMESHEET_WITHDRAWN` now receive a
  `TimesheetWithdrawnEvent` (a `TimesheetTransitionEvent`); `TimesheetTransitionEvent` is no longer final — do not extend
  it yourself. **`TimesheetWithdrawnEvent::getComment()` is the owner's free text** (personal data, unlike the other
  transition events, which carry ids only): show it to the approvers, but do not serialise it into queues or logs, and
  keep it out of notifications that leave your app.
- **Ownerless entries (opt-in).** Implement `Timesheet\TimesheetScopeActivityInterface::hasTimesheets($key)` on your scope
  policy to let imports align or remove entries with no owner and no person reference in scopes without timesheets.
  Without it nothing changes. Hand-built `PeriodLockGuard`s take the scope provider as an optional 5th argument.
- **Client API context (opt-in).** With `client_api.context.policy`, implement
  `Timesheet\TimesheetContextScopeInterface::scopeForContext()` so the timesheet routes follow the context header.
- **Host balance (opt-in).** `client_api.balance_provider: <service id>` implementing `Client\ClientBalanceSourceInterface`.
  Code reading `BalanceReport::$balanceSeconds` must accept null for such reports (the bundle's own are never null).
- **Custom device-request stores:** the purge now stops on a batch of requests it already handled; a `remove()` that
  only marks rows should make `findExpiredApproved()` skip them. A `markConsumed()` that answers false makes the
  exchange expire the request at once (it must not be exchangeable then).

## To 2.7.1

From **2.7.0** (a patch: no schema change, no code change needed).

- **Custom device-request stores:** `DeviceAuthorizationService::purgeExpired()` now removes the expired approved
  requests itself (each read again, removed, then its unfetched credentials revoked) in batches of
  `DeviceAuthorizationService::PURGE_BATCH_SIZE` (500) until none is left, and only then calls the store's
  `purgeExpired()`. The bundle's Doctrine store keeps approved rows in that final `DELETE`, and its `markConsumed()`
  answers false once the request expired; a store of your own should do the same (an expired approved request is then
  revoked at the next purge or poll instead of exchanged). Calling the bundle store's `purgeExpired()` directly no
  longer deletes approved rows: purge through the service (the `nowo:time-track:client-tokens:purge` command does).
- **Sliding expiry settings are not retroactive.** Switching `clients.session_sliding` on or off, or changing
  `session_idle_ttl` / `session_absolute_ttl`, at runtime (settings provider) or in a deploy acts on the next slide of
  each token: an expiry already written is never shortened (a lower cap, or sliding turned off, does not end tokens
  that already slid past it; revoke them, or "sign out everywhere", to end them now) and turning sliding on does not
  extend tokens until they are next used.
- **Effective idle window with sliding on: at least 300 s.** A used token is refreshed at most every 5 minutes, so a
  `session_idle_ttl` below 300 s can let a token in steady use expire between two refreshes. Use 300 s or more (the
  value is not clamped).

## To 2.7.0

From **2.6.x** (a minor: one schema change, no code change needed). TimeTrack 2.7.0 can keep client sessions alive while
they are used (sliding expiry, **off by default**) and lets one device approval mint several scope families (the host application
Desktop Q-BD-6 option B).

### Schema (2.7.0)

Apply the reference scripts of `docs/sql/2.7.0` (default table prefix; adapt it if you changed `table_prefix`). They add
one nullable JSON column, `families`, to `time_track_device_codes`; no row is rewritten and every existing request stays
a single-family request. The sliding expiry needs no column: its absolute cap counts from the existing `created_at`
(the issue time). A Doctrine Migrations host can copy `demo/symfony8/migrations/Version20261201000000.php` (MySQL).

MySQL 8.4 (`mysql-up.sql`):

```sql
-- TimeTrackBundle 2.7.0, MySQL 8.4, default table prefix. Multi-family device approval (desktop client Q-BD-6 option B): one nullable JSON column on the device requests that lists the families one approval offers, each with its state and the credential the host minted. Existing rows keep NULL (a single-family request, unchanged). No row is rewritten. The sliding client-token expiry needs no column: it caps at created_at (the issue time).
ALTER TABLE time_track_device_codes ADD families JSON DEFAULT NULL, ALGORITHM=INSTANT;
```

Rollback (`mysql-down.sql`):

```sql
-- TimeTrackBundle 2.7.0 rollback to 2.6, MySQL 8.4. Drops the offered families: a pending multi-family request becomes a request for its first family only (2.6 behaviour); a request whose other families were approved but not fetched loses them (the device signs in again for them).
ALTER TABLE time_track_device_codes DROP families;
```

MariaDB 10.6+ / 11.4 (`mariadb-up.sql`):

```sql
-- TimeTrackBundle 2.7.0, MariaDB 10.6+ / 11.4, default table prefix. Multi-family device approval (desktop client Q-BD-6 option B): one nullable JSON column on the device requests that lists the families one approval offers, each with its state and the credential the host minted. Existing rows keep NULL (a single-family request, unchanged). No row is rewritten. The sliding client-token expiry needs no column: it caps at created_at (the issue time).
ALTER TABLE time_track_device_codes ADD families JSON DEFAULT NULL, ALGORITHM=INSTANT;
```

PostgreSQL 16 (`postgresql-up.sql`):

```sql
-- TimeTrackBundle 2.7.0, PostgreSQL 16 (default table prefix). Multi-family device approval (desktop client Q-BD-6 option B): one nullable JSON column on the device requests that lists the families one approval offers, each with its state and the credential the host minted. Existing rows keep NULL (a single-family request, unchanged). No row is rewritten. The sliding client-token expiry needs no column: it caps at created_at (the issue time). Adding a nullable column is metadata-only. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_device_codes ADD families JSON DEFAULT NULL;
COMMIT;
```

SQLite 3.35+ (`sqlite-up.sql`):

```sql
-- TimeTrackBundle 2.7.0, SQLite 3.35+ (default table prefix). Multi-family device approval (desktop client Q-BD-6 option B): one nullable JSON column on the device requests that lists the families one approval offers, each with its state and the credential the host minted. Existing rows keep NULL (a single-family request, unchanged). No row is rewritten. The sliding client-token expiry needs no column: it caps at created_at (the issue time). ADD COLUMN needs no table rebuild. Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_device_codes ADD COLUMN families CLOB DEFAULT NULL;
COMMIT;
```

### Sliding session expiry

- **Off by default: nothing changes** unless you set `clients.session_sliding: true`. A token expires
  `clients.token_ttl` after sign-in, used or not, exactly as in 2.6, whatever `session_idle_ttl` /
  `session_absolute_ttl` say.
- **The host application (and any host that wants it) opts in explicitly:**

  ```yaml
  nowo_time_track:
      clients:
          session_sliding: true
          # session_idle_ttl: 2592000     # 30 days (default)
          # session_absolute_ttl: 7776000 # 90 days (default)
  ```

  A request that passes every check (account, credential, rate limit, family, scope, context, module) and refreshes
  the token's last use (at most every 5 minutes) moves its expiry to min(now + `session_idle_ttl`, issued +
  `session_absolute_ttl`). A token used at least once per idle window stays signed in up to the absolute cap.
- **With sliding on, `clients.token_ttl` is the initial expiry only** (capped at `session_absolute_ttl`): the lifetime
  of a token that is never used after sign-in. Hosts that raised it to keep people signed in (for example the host application's
  `token_ttl: 43200`) can drop it. A `token_ttl` above the idle window is never shortened by the slide.
- No combination of the three keys fails the build: an idle window above the cap is used as the cap (so setting only
  `session_absolute_ttl` works). Both are 60 s to 10 years; `token_ttl` above 10 years is used as 10 years.
- The switch and the windows are runtime settings: hosts with `client_api.settings_provider` serve them through
  `ClientApiSettings` (`sessionSliding`, `sessionIdleTtlSeconds`, `sessionAbsoluteTtlSeconds`, new trailing
  constructor arguments) and can switch sliding on or off without a deploy; values out of range are clamped.
- `ClientAuthService::touchIfStale()` now returns whether it refreshed the last-used time and never moves the expiry;
  the guard calls the new `slideExpiry()` at the end of an accepted request. `resolveToken()` / `resolveUser()` never
  slide.
- The slide never revives an expired token, never touches a revoked (deleted) token, a disabled account or an inactive
  credential, never moves an expiry backwards and never past the cap. It is one conditional `UPDATE`, safe under
  parallel requests and in worker mode. Keep the servers on NTP and in one time zone.

### Several families in one approval

- **Nothing to do for existing clients:** `device/code` without `families` and `device/token` without `scopeFamily`
  behave as in 2.6. The `device/code` answer gains a `families` list (one entry for a single-family request).
- **Hosts with their own approval page (the host application):** `DeviceAuthorizationService::approve()` takes a new optional
  `$families` argument (the ticked family keys). Without it only the request's own family is approved, so a page that
  does not know about families never grants one the person did not see. To support several families: list
  `approvableFamilies($request, $user)` (already filtered by the capabilities provider), show one checkbox per family,
  pass the ticked keys, and call `deny()` when nothing is ticked. Keep your page's re-authentication (2FA) step as is:
  the multi-family approval goes through the same page and service call.
- `ClientApiGuard::deviceLinkOf()` also returns the token owner (`user`).
- A credential minter is now asked once per ticked family in one approval (same device key); each family's credential
  is revocable on its own. A minter implementing `OrphanedCredentialRevokerInterface` is now also asked to revoke the
  credential of a family (or single request) whose token was never fetched when the request expires (reason
  `device_code_expired`); `nowo:time-track:client-tokens:purge` does the same before purging.
- Denials are audited once per offered family (`device_denied` with the family), also for a whole-request deny.

## To 2.6.0

From **2.5.x** (a minor: no schema change, no code change needed).

- **Optional, hosts with their own correction window:** in your `nowo_time_track.time_entry.access_check` (or
  `id_access_check`) listener, read `getChange()` (`TimeEntryChangeKind::Correct`, `Billable`, `Void`, `Unvoid`; null =
  generic) to answer corrections apart from billable changes and voids, and call `setMaxAgeDays($days)` on a granted
  `Correct` check to have client corrections follow your window instead of `manual_entries.max_age_days`
  ([USAGE](USAGE.md#the-change-an-edit-check-guards-26)). Read the window per call; keep nothing on the listener. A
  listener that ignores the kind keeps the 2.5 behaviour. Your own `TimeEntryOperationsInterface::correct()` calls keep
  their explicit `TimeEntryCorrection::$maxAgeDays`, which still wins.
- **Optional, hosts with their own retention or anonymisation of entries:** replace any copy of the revision-text
  erasure (reading `time_track_entry_revisions`, erasing note / description values, clearing reasons, actors, `voided_by`
  / `corrected_by`) with `Retention\TimeEntryRevisionTextsEraserInterface` (`erase()`, `eraseOwnedBy()`,
  `eraseReasonsBy()`, `eraseActor()`; [USAGE](USAGE.md#erasing-revision-texts-from-your-own-retention-26)).
- **Behaviour change (audit ZER-TT-L1):** a correction that changes the times, the duration or the allocation of an
  entry whose current start is older than the allowed age is now `entry_too_old` (2.5 checked only a new start). Text-only
  fixes (note, description, other metadata) are unaffected. If your own code corrects older entries on purpose (e.g. an
  administrator's tool), pass `TimeEntryCorrection::$maxAgeDays` explicitly.
- The access-check events carry the change kind, not the channel: a window you widen applies to every client token
  and every path asking the check. A window out of 0–3650 is clamped.
- Code that builds `TimeEntryAccessCheckEvent` or `TimeEntryIdAccessCheckEvent` itself (tests) is unaffected: the new
  constructor arguments are optional and trailing.

## To 2.5.1

From **2.5.0** (a patch: no schema change, no code change needed).

- **Optional, hosts with Desktop notifications:** implement `ClientNotificationCapabilitiesProviderInterface` and set
  `client_api.capabilities.notifications_provider` to add `notifications: {chatPreviewMax, tasksPreviewMax}` to
  `GET me/capabilities` ([CLIENT-API](CLIENT-API.md#changes-in-251-notification-preview-maximums)). Answer per usable
  module `none` / `sender` / `text`, or `null` for no maximum; keep it to one read per request and keep no request data
  in the service. Your preview endpoints must still clamp to the same maximum. Without it nothing changes.
- **Erasure:** the reasons a person wrote on revisions of other people's entries are now cleared with them (audit
  ZEL-v-I1). A host that reads `TimeTrackErasureResult` positionally gets one more trailing argument
  (`revisionReasonsErased`, default 0).

## To 2.5.0

From **2.4.x** (a minor: one schema change, no code change needed). TimeTrack 2.5.0 marks corrected and voided entries,
keeps an immutable history of every change, and lets clients correct and void their own entries (request UXA-20; the
client API never deletes tracked time).

> **New client write capability, on by default.** Any token with `entries:write` can now correct the start, end, note,
> description and allocation of its user's own live entries (`PATCH entries/{id}` without `billable`), **even with
> `manual_entries.enabled: false`**. Every correction is marked, recorded as a revision, shown to approvers, refused in
> locked / approved / submitted periods and subject to your `edit` access check. To keep 2.4 behaviour set
> `client_api.corrections.enabled: false` (the correction answers `404`), or deny the `edit` action in your access-check
> listener for the entries you protect.

### Schema

Apply the reference scripts of `docs/sql/2.5.0` (default table prefix; adapt it if you changed `table_prefix`). They add
six columns to the entries (nullable, or a count defaulting to 0) and create the append-only revisions table; no row is
rewritten. A Doctrine Migrations host can copy `demo/symfony8/migrations/Version20261129000000.php` (MySQL).

MySQL 8.4 (`mysql-up.sql`):

```sql
-- TimeTrackBundle 2.5.0, MySQL 8.4, default table prefix. Void and correction marks of entries (desktop request UXA-20; tracked time is never deleted): six columns on the entries (nullable, or a count defaulting to 0; no row is rewritten) and the append-only revisions table (one row per correction, void or unvoid; the rows go only with their entry). Each statement is one atomic change.
ALTER TABLE time_track_entries ADD voided_at DATETIME DEFAULT NULL, ADD voided_by VARCHAR(191) DEFAULT NULL, ADD void_reason VARCHAR(255) DEFAULT NULL, ADD corrected_at DATETIME DEFAULT NULL, ADD corrected_by VARCHAR(191) DEFAULT NULL, ADD correction_count INT DEFAULT 0 NOT NULL, ALGORITHM=INSTANT;
CREATE TABLE time_track_entry_revisions (id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, actor_erased TINYINT DEFAULT 0 NOT NULL, seq INT NOT NULL, kind VARCHAR(16) NOT NULL, changes JSON NOT NULL, actor_ref VARCHAR(64) DEFAULT NULL, channel VARCHAR(16) NOT NULL, reason VARCHAR(255) DEFAULT NULL, correlation_id VARCHAR(64) DEFAULT NULL, entry_id VARCHAR(36) NOT NULL, INDEX idx_time_track_entry_revisions_actor (actor_ref), UNIQUE INDEX uniq_time_track_entry_revisions_seq (entry_id, seq), INDEX IDX_F6D814CBA364942 (entry_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE time_track_entry_revisions ADD CONSTRAINT FK_F6D814CBA364942 FOREIGN KEY (entry_id) REFERENCES time_track_entries (id) ON DELETE CASCADE;
```

MariaDB 10.6+ / 11.4 (`mariadb-up.sql`):

```sql
-- TimeTrackBundle 2.5.0, MariaDB 10.6+ / 11.4, default table prefix. Void and correction marks of entries (desktop request UXA-20; tracked time is never deleted): six columns on the entries (nullable, or a count defaulting to 0; no row is rewritten) and the append-only revisions table (one row per correction, void or unvoid; the rows go only with their entry). Each statement is one atomic change.
ALTER TABLE time_track_entries ADD voided_at DATETIME DEFAULT NULL, ADD voided_by VARCHAR(191) DEFAULT NULL, ADD void_reason VARCHAR(255) DEFAULT NULL, ADD corrected_at DATETIME DEFAULT NULL, ADD corrected_by VARCHAR(191) DEFAULT NULL, ADD correction_count INT DEFAULT 0 NOT NULL, ALGORITHM=INSTANT;
CREATE TABLE time_track_entry_revisions (id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, actor_erased TINYINT DEFAULT 0 NOT NULL, seq INT NOT NULL, kind VARCHAR(16) NOT NULL, changes JSON NOT NULL, actor_ref VARCHAR(64) DEFAULT NULL, channel VARCHAR(16) NOT NULL, reason VARCHAR(255) DEFAULT NULL, correlation_id VARCHAR(64) DEFAULT NULL, entry_id VARCHAR(36) NOT NULL, INDEX idx_time_track_entry_revisions_actor (actor_ref), UNIQUE INDEX uniq_time_track_entry_revisions_seq (entry_id, seq), INDEX IDX_F6D814CBA364942 (entry_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE time_track_entry_revisions ADD CONSTRAINT FK_F6D814CBA364942 FOREIGN KEY (entry_id) REFERENCES time_track_entries (id) ON DELETE CASCADE;
```

PostgreSQL 16 (`postgresql-up.sql`):

```sql
-- TimeTrackBundle 2.5.0, PostgreSQL 16 (default table prefix). Void and correction marks of entries (desktop request UXA-20; tracked time is never deleted): six columns on the entries (nullable, or a count defaulting to 0; no row is rewritten) and the append-only revisions table (one row per correction, void or unvoid; the rows go only with their entry). Adding a nullable column, or one with a constant default, is metadata-only. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_entries ADD voided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
ALTER TABLE time_track_entries ADD voided_by VARCHAR(191) DEFAULT NULL;
ALTER TABLE time_track_entries ADD void_reason VARCHAR(255) DEFAULT NULL;
ALTER TABLE time_track_entries ADD corrected_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
ALTER TABLE time_track_entries ADD corrected_by VARCHAR(191) DEFAULT NULL;
ALTER TABLE time_track_entries ADD correction_count INT DEFAULT 0 NOT NULL;
CREATE TABLE time_track_entry_revisions (id VARCHAR(36) NOT NULL, occurred_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, actor_erased BOOLEAN DEFAULT false NOT NULL, seq INT NOT NULL, kind VARCHAR(16) NOT NULL, changes JSON NOT NULL, actor_ref VARCHAR(64) DEFAULT NULL, channel VARCHAR(16) NOT NULL, reason VARCHAR(255) DEFAULT NULL, correlation_id VARCHAR(64) DEFAULT NULL, entry_id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
CREATE INDEX idx_time_track_entry_revisions_actor ON time_track_entry_revisions (actor_ref);
CREATE UNIQUE INDEX uniq_time_track_entry_revisions_seq ON time_track_entry_revisions (entry_id, seq);
CREATE INDEX IDX_F6D814CBA364942 ON time_track_entry_revisions (entry_id);
ALTER TABLE time_track_entry_revisions ADD CONSTRAINT FK_F6D814CBA364942 FOREIGN KEY (entry_id) REFERENCES time_track_entries (id) ON DELETE CASCADE NOT DEFERRABLE;
COMMIT;
```

SQLite 3.35+ (`sqlite-up.sql`):

```sql
-- TimeTrackBundle 2.5.0, SQLite 3.35+ (default table prefix). Void and correction marks of entries (desktop request UXA-20; tracked time is never deleted): six columns on the entries (nullable, or a count defaulting to 0; no row is rewritten) and the append-only revisions table (one row per correction, void or unvoid; the rows go only with their entry). ADD COLUMN needs no table rebuild; one column per statement; the foreign key is declared inline. Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_entries ADD COLUMN voided_at DATETIME DEFAULT NULL;
ALTER TABLE time_track_entries ADD COLUMN voided_by VARCHAR(191) DEFAULT NULL;
ALTER TABLE time_track_entries ADD COLUMN void_reason VARCHAR(255) DEFAULT NULL;
ALTER TABLE time_track_entries ADD COLUMN corrected_at DATETIME DEFAULT NULL;
ALTER TABLE time_track_entries ADD COLUMN corrected_by VARCHAR(191) DEFAULT NULL;
ALTER TABLE time_track_entries ADD COLUMN correction_count INTEGER DEFAULT 0 NOT NULL;
CREATE TABLE time_track_entry_revisions (id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, actor_erased BOOLEAN DEFAULT 0 NOT NULL, seq INTEGER NOT NULL, kind VARCHAR(16) NOT NULL, changes CLOB NOT NULL, actor_ref VARCHAR(64) DEFAULT NULL, channel VARCHAR(16) NOT NULL, reason VARCHAR(255) DEFAULT NULL, correlation_id VARCHAR(64) DEFAULT NULL, entry_id VARCHAR(36) NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_F6D814CBA364942 FOREIGN KEY (entry_id) REFERENCES time_track_entries (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE INDEX idx_time_track_entry_revisions_actor ON time_track_entry_revisions (actor_ref);
CREATE UNIQUE INDEX uniq_time_track_entry_revisions_seq ON time_track_entry_revisions (entry_id, seq);
CREATE INDEX IDX_F6D814CBA364942 ON time_track_entry_revisions (entry_id);
COMMIT;
```

Rollback to 2.4 (`*-down.sql`) drops the revisions and the marks, and every voided entry counts again: export the
revisions first if you may come back. MySQL:

```sql
-- TimeTrackBundle 2.5.0 rollback to 2.4, MySQL 8.4. Rolling back drops the revisions (the history of every correction, void and unvoid) and the marks, and makes every voided entry count again: export the revisions first if you may come back.
DROP TABLE time_track_entry_revisions;
ALTER TABLE time_track_entries DROP voided_at, DROP voided_by, DROP void_reason, DROP corrected_at, DROP corrected_by, DROP correction_count;
```

With `user_mapping: id`, `time_track_entry_revisions.actor_ref` is an exact key (REQ-SEC-006, like the other person
reference columns): the bundle's schema tool gives it the binary NO PAD collation on MySQL / MariaDB, and
`nowo:migrations:check-key-collations` checks it. With the scripts above add that collation yourself in that mode.

### What changes

- **Totals.** A voided entry stays in the data, in lists (`GET entries`, the reports page, the read port's `list()`),
  in exports (CSV columns `voided`, `voided_at`, `void_reason`, `corrected`, `correction_count`, `corrected_at`, appended
  at the end; JSON keys on every entry) and in the timesheet, but adds nothing to any sum: the timesheet totals, the
  week grid, worked time and the balance, task effort, `TimeEntryQueryInterface::totalSeconds()` / `totals()`. The
  overlap check and the backdate clamp ignore it. `count()` still counts it (it is listed).
- **Timesheet hash.** The row of a voided entry gets one more element, so a void changes the hash; rows of entries that
  were never voided are unchanged, and earlier hashes stay valid. Voids and corrections are refused in locked, approved
  or submitted periods, so they never change an approved hash.
- **Correction marks.** `TimeEntryOperationsInterface::correct()` now marks the entry (`corrected_at`, `corrected_by`,
  `correction_count`) and writes a revision row in the same unit. Pass who and where with
  `TimeEntryCorrection::by(EntryChangeChannel::Web | Mcp | Cli | …, $actorId, $reason)` (default: channel `web`, the
  owner as actor). A voided entry cannot be corrected (`TimeEntryCorrectionException::VOIDED`, 409): unvoid it first.
  `TimeEntryCorrection` also takes a description now (`withDescription()`).
- **Events.** `TimeEntryCorrectedEvent` carries the ChangeSet (`{field: {from, to}}`), the actor, the channel, the
  reason and the correlation id (new trailing properties). New `TimeEntryVoidedEvent` /
  `TimeEntryUnvoidedEvent` (`nowo_time_track.time_entry.voided` / `.unvoided`). With activity monitoring, a void also
  dispatches `MonitoringSpanDiscardedEvent` with the new reason `entry_voided`: delete that span's evidence as for the
  other reasons.
- **Correlation id.** The bundle now requires `nowo-tech/correlation-contract` (^0.1). The id stored on each revision is
  `current()` of the service set in `correlation_id_provider`, else of your service registered under
  `Nowo\CorrelationContract\CorrelationIdProviderInterface`, else none.
- **Personal data.** `erase()` keeps the revisions: it clears who made them (`actor_ref` null, `actor_erased` true) and
  the `voided_by` / `corrected_by` marks, and in both modes erases the texts the revisions of the person's entries copied
  (`note` / `description` values become `{"erased": true}`, `reason` and the entry's `void_reason` NULL); the
  anonymisation of entries (also by retention) does the same. Counts: `revisionActorsErased`, `revisionTextsErased`.
  `export()` has a new `entryRevisions` section: the history of the person's own entries (also changes others made) and
  the person's changes to others' entries with texts as lengths. See [USAGE.md](USAGE.md#corrected-and-voided-entries-25).
- **Sums of your own.** If you add up `TimeEntryQueryInterface::list()`, `GET entries` or the timer / entry events
  yourself, skip voided entries (`isVoided()`, `voided`, `TimeEntryVoidedEvent`).
- **Web UI.** New manage route `entry_history` (`/tools/time-track/entry-history?entry=<id>`, name
  `nowo_time_track_entry_history`, template `web_ui.templates.entry_history`): the history of an entry for whoever may
  see it or its timesheet. The reports page and the week grid show "Corrected" / "Voided" badges; pass the history URL to
  the week grid with the new option `history_url` to link them. Keep the new route behind your firewall like the others.
- **Client API.** New routes `entries_void`, `entries_unvoid`, `entries_revisions` (own entries only); `PATCH entries/{id}` also
  corrects. A host with `client_api.routes.include` adds the keys it offers (`entries_void` needs `entries_unvoid`). See
  [CLIENT-API.md](CLIENT-API.md#changes-in-25-correct-void-and-history).
- **Clients.** Discard of a too-short timer entry: `POST timer/stop`, then `POST entries/{id}/void`. Request
  `entries:write` (void, unvoid, correction) and `entries:read` (history) in the device flow.

## To 2.4.0

From **2.3.x** (a minor: no schema change, nothing required).

- **Nothing changes by default.** Without `client_api.capabilities.provider` every registered scope family is granted
  and usable, as in 2.3. The new route `me_capabilities` (`GET /api/time-track/v1/me/capabilities` and the unversioned
  alias) is published with the others; a host with `client_api.routes.include` adds `me_capabilities` to its list.
- **Hosts that want permission parity (host application spec 262).** Implement `ClientCapabilitiesProviderInterface::canUse()`
  from the same checks as the web (time tracking, Messages, Tasks), answer `false` for a family you do not know, keep it
  read-only and cheap (it runs on every client API request), and set `client_api.capabilities.provider`. Then:
  - your own approval page should call `DeviceAuthorizationService::isGrantableTo($request, $user)` before showing a
    request and show "not available" otherwise (the approval refuses it anyway with
    `DeviceAuthorizationRefusedException::FAMILY_NOT_GRANTED`; deny it with
    `denyNotGranted($request, $user, $ip)` so the device stops polling);
  - `canUse()` gets `ClientCapabilitiesProviderInterface::ANY_CONTEXT` (`''`) at grant time (device approval and
    exchange, logins): answer "in at least one context". On a request it gets the context the request runs in (the
    header's, or your policy's default when there is no header) or `null` without a context policy: answer for that
    context only;
  - **hosts with a context policy and `client_api.context.required: false`** (audit ZDB-v-1): the **first** entry of
    `ClientContextPolicyInterface::contextsOf()` must now be the context you serve a request without the header in
    (for the host application: the remembered organisation, `OrganizationContext::current()`, not `personal` unless that is where a
    header-less request runs). The capabilities provider is asked for that context on such requests; if your first
    entry is another context, a person refused in the real context passes the module check. If you cannot list it
    first, set `client_api.context.required: true` once your clients send the header;
  - **host adapters of family APIs** (the host application's ChatKit and TaskBoard principal adapters, audit ZDB-I3): when you map a
    `ClientFamilyAuthentication` refusal yourself, use its `status()` (403 for `module_forbidden`), `headers()` and
    `body()` (adds `module`) — answer `{"error": $auth->error, "message": …} + $auth->body()`. Never map an unknown
    code to `401`: a `401` signs the device out. A family API with its own guard must answer a lost permission as
    `403 {"error": "module_forbidden", "module": "<family>"}` the same way;
  - the scope checks inside each module on every call stay yours (and the owning bundle's);
  - `ClientAuthService::login()` (if you call it) now returns null for a person who may not use time tracking.
- **Clients** (the desktop client 0.12): read `GET me/capabilities` after pairing, on start, on resume and after any `403`;
  hide a module whose `modules.<family>` is false; treat `403 module_forbidden` as "module revoked" (refresh the
  capabilities, keep the token) and only `401 invalid_token` as "signed out". See
  [CLIENT-API.md](CLIENT-API.md#changes-in-24-capabilities-host-application-spec-262).

## To 2.3.0

From **2.2.x** (a minor: no schema change, nothing required).

- **Nothing changes by default.** With `calendar.microsoft_extra_scopes: []` (the default) every Microsoft OAuth
  request is the 2.2 one, and every existing call keeps its signature (the new arguments are optional, trailing).
- **Extra Microsoft scopes (optional, e.g. Teams meetings).** List them under `calendar.microsoft_extra_scopes`, add
  the same delegated permissions to your Entra ID app registration, then:
  1. ask at first use: `authorizationUrl($redirectUri, $state, $challenge, ['OnlineMeetings.ReadWrite'])`, and pass the
     same list to `exchangeCode()`;
  2. store `CalendarTokens::grantedScopes()` beside the tokens (a nullable list column; rows from before 2.3 have
     none: they hold the calendar scopes only);
  3. pass the stored list to `refresh($refreshToken, $grantedScopes)` and store the new tokens **and** scopes;
  4. get a token for your Graph call with `accessTokenForScope($refreshToken, $scope, $grantedScopes)` and store the
     rotated refresh token.
  See [MEETINGS.md](MEETINGS.md#extra-microsoft-scopes-23).
- **Do not append scopes to a refresh by hand**: an unconsented scope makes Entra ID refuse the refresh (AADSTS65001)
  and the calendar sync stops.
- If you implement `CalendarCredentialSourceInterface`, you may pass the stored scopes as the second argument of
  `new CalendarCredential($token, $grantedScopes)`; optional.

## To 2.2.1

From **2.2.0** (a patch: no schema change, nothing required).

- **Erasure.** `erase()` now also deletes the pending device requests linked to the erased user's token
  (`link_owner_id`, audit ZBV-v-I1); `TimeTrackErasureResult::$deviceSignIns` counts them. `export()` has a new
  section `linkedDeviceSignIns` (audit ZCC-I1): if your export renderer lists the sections it knows, add it.
- **Orphaned credentials (optional, audit ZBV-v-I2).** When a device exchange is refused after the approval (account
  disabled, scope family unregistered), the credential your minter created at approval is never used. The bundle now
  audits it (`device_denied`, `credentialId` set, reason `account_inactive` or `scope_family_unavailable`). To have it
  revoked automatically, let your minter also implement `OrphanedCredentialRevokerInterface`:

```php
use Nowo\TimeTrackBundle\Client\ClientFamilyCredentialMinterInterface;
use Nowo\TimeTrackBundle\Client\OrphanedCredentialRevokerInterface;

final class AppCredentialMinter implements ClientFamilyCredentialMinterInterface, OrphanedCredentialRevokerInterface
{
    // mintForDevice() / mintForFamily() as before ...

    public function revokeOrphanedCredential(string $credentialId, string $scopeFamily): void
    {
        // Idempotent, stateless; must not throw for an unknown or already revoked id.
        $this->credentials->revoke($credentialId);
    }
}
```

  Without it, revoke such credentials from the `device_denied` audit events (non-null `credentialId`) or leave them:
  no token is ever issued for them.

## To 2.2.0

From **2.1.0** (a minor: no code change needed). TimeTrack 2.2.0 adds device-flow **scope families** for the desktop client
(phase BD-2, design `time-track-desktop` `docs/design/BEACON_DESKTOP.md` §4): the device flow can issue tokens for
another bundle's client API (e.g. ChatKit's chat API), one token per family, each revocable on its own, deny by
default. Installed time clients (contract v0.4) keep working unchanged: a request that names no family is a `time`
request, every existing token is a `time` token, and only `time` tokens open the time API.

### Schema

Apply the reference scripts of `docs/sql/2.2.0` (default table prefix; adapt it if you changed `table_prefix`). They add
the scope family (`time` for every existing row), the device key and the device name to the client session tokens and
the device requests; no row is rewritten.

MySQL 8.4 (`mysql-up.sql`):

```sql
-- TimeTrackBundle 2.2.0, MySQL 8.4, default table prefix. Device-flow scope families (desktop client BD-2): the scope family of every client session token and device request (existing rows become "time"), the device key that groups a device's tokens, the name the device gave, and the owner of the token a device request was linked with (only that user may approve it). The family is compared in PHP only, never in SQL. No row is rewritten. Each statement is one atomic change.
ALTER TABLE time_track_client_tokens ADD scope_family VARCHAR(32) DEFAULT 'time' NOT NULL, ADD device_key VARCHAR(36) DEFAULT NULL, ADD client_name VARCHAR(100) DEFAULT NULL, ALGORITHM=INSTANT;
ALTER TABLE time_track_device_codes ADD scope_family VARCHAR(32) DEFAULT 'time' NOT NULL, ADD device_key VARCHAR(36) DEFAULT NULL, ADD link_owner_id VARCHAR(191) DEFAULT NULL, ALGORITHM=INSTANT;
```

MariaDB 10.6+ / 11.4 (`mariadb-up.sql`):

```sql
-- TimeTrackBundle 2.2.0, MariaDB 10.6+ / 11.4, default table prefix. Device-flow scope families (desktop client BD-2): the scope family of every client session token and device request (existing rows become "time"), the device key that groups a device's tokens, the name the device gave, and the owner of the token a device request was linked with (only that user may approve it). The family is compared in PHP only, never in SQL. No row is rewritten. Each statement is one atomic change.
ALTER TABLE time_track_client_tokens ADD scope_family VARCHAR(32) DEFAULT 'time' NOT NULL, ADD device_key VARCHAR(36) DEFAULT NULL, ADD client_name VARCHAR(100) DEFAULT NULL, ALGORITHM=INSTANT;
ALTER TABLE time_track_device_codes ADD scope_family VARCHAR(32) DEFAULT 'time' NOT NULL, ADD device_key VARCHAR(36) DEFAULT NULL, ADD link_owner_id VARCHAR(191) DEFAULT NULL, ALGORITHM=INSTANT;
```

PostgreSQL 16 (`postgresql-up.sql`):

```sql
-- TimeTrackBundle 2.2.0, PostgreSQL 16 (default table prefix). Device-flow scope families (desktop client BD-2): a column with a constant default is metadata-only (no table rewrite); existing rows read "time". The family is compared in PHP only, never in SQL. Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_client_tokens ADD scope_family VARCHAR(32) DEFAULT 'time' NOT NULL;
ALTER TABLE time_track_client_tokens ADD device_key VARCHAR(36) DEFAULT NULL;
ALTER TABLE time_track_client_tokens ADD client_name VARCHAR(100) DEFAULT NULL;
ALTER TABLE time_track_device_codes ADD scope_family VARCHAR(32) DEFAULT 'time' NOT NULL;
ALTER TABLE time_track_device_codes ADD device_key VARCHAR(36) DEFAULT NULL;
ALTER TABLE time_track_device_codes ADD link_owner_id VARCHAR(191) DEFAULT NULL;
COMMIT;
```

SQLite 3.35+ (`sqlite-up.sql`):

```sql
-- TimeTrackBundle 2.2.0, SQLite 3.35+ (default table prefix). Device-flow scope families (desktop client BD-2): ADD COLUMN with a constant default needs no table rebuild; one column per statement; existing rows read "time". Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_client_tokens ADD COLUMN scope_family VARCHAR(32) DEFAULT 'time' NOT NULL;
ALTER TABLE time_track_client_tokens ADD COLUMN device_key VARCHAR(36) DEFAULT NULL;
ALTER TABLE time_track_client_tokens ADD COLUMN client_name VARCHAR(100) DEFAULT NULL;
ALTER TABLE time_track_device_codes ADD COLUMN scope_family VARCHAR(32) DEFAULT 'time' NOT NULL;
ALTER TABLE time_track_device_codes ADD COLUMN device_key VARCHAR(36) DEFAULT NULL;
ALTER TABLE time_track_device_codes ADD COLUMN link_owner_id VARCHAR(191) DEFAULT NULL;
COMMIT;
```

Rollback to 2.1 (`*-down.sql`) first deletes the tokens and the device requests of every family other than `time`
(2.1 knows no families and would accept them as time tokens on the routes that need no scope). MySQL:

```sql
-- TimeTrackBundle 2.2.0 rollback to 2.1, MySQL 8.4. The first statements revoke every token and drop every device request of a family other than "time": 2.1 knows no families and would accept them as time tokens on the routes that need no scope (GET me, logout).
DELETE FROM time_track_client_tokens WHERE scope_family <> 'time';
DELETE FROM time_track_device_codes WHERE scope_family <> 'time';
ALTER TABLE time_track_device_codes DROP scope_family, DROP device_key, DROP link_owner_id;
ALTER TABLE time_track_client_tokens DROP scope_family, DROP device_key, DROP client_name;
```

The family is compared in PHP only (never in a `WHERE`), so the new columns are not exact keys and need no collation.

### Nothing to do for time clients

- `POST device/code` without `family` and without `scopes` is the `time` default, as before; the answers gain a
  `scopeFamily` key (`device/code`, `device/token` and `login`).
- `POST logout` of the time API now revokes only a `time` token (a token of another family answers 204 and stays valid;
  revoke it through its own API).
- A credential minter that implements only `ClientCredentialMinterInterface` keeps working for the `time` family.

### Register a family (hosts)

1. Register the family: `client_api.device_flow.scope_families` (key, label, scopes with labels) or a service that
   implements `DeviceScopeFamilyProviderInterface` (autoconfigured). The `time` key and the time scopes are refused.
2. Make the credential minter family-aware: implement `ClientFamilyCredentialMinterInterface::mintForFamily()` so the
   credential stores the family and the device key (one "connected app" row per device with one badge per family).
   The build fails when a family other than `time` is registered without one (the default opaque issuer mints `time`
   credentials only).
3. If you render your own approval page: skip requests for which `DeviceAuthorizationService::isFamilyAvailable()` is
   false, and catch `DeviceAuthorizationRefusedException` from `approve()` (a request linked to another user's token, or
   whose family is gone; it is already denied and nothing was minted).
4. Authenticate the other bundle's API with `ClientFamilyTokenAuthenticator` (for ChatKit: implement its
   `ChatClientPrincipalResolverInterface` over it) and add that API's path to your stateless API firewall.
5. Optional, explicit tenant context: set `client_api.context.policy` (a `ClientContextPolicyInterface`) and
   `client_api.context.header` (the host application: `X-App-Context`). The policy is asked on every request and must never change
   the user's stored web context.

See [USAGE](USAGE.md#device-flow-scope-families-22-the-desktop-client) and [CONFIGURATION](CONFIGURATION.md).

## To 2.1.0

From **2.0.0** (a minor: no code change needed). TimeTrack 2.1.0 adds time **subjects** and **activity types** (the host application
spec 256, design [docs/design/TIME_SUBJECT_ACTIVITY.md](design/TIME_SUBJECT_ACTIVITY.md)). Until you register a
provider nothing changes: the new columns stay NULL, `GET me` reports empty features and a request that names a subject
is refused like an unknown type.

### Schema

Apply the reference scripts of `docs/sql/2.1.0` (default table prefix; adapt it if you changed `table_prefix`). They
add three nullable columns to the entries and running timers and two indexes; no row is rewritten.

MySQL 8.4 (`mysql-up.sql`):

```sql
-- TimeTrackBundle 2.1.0, MySQL 8.4 (on MySQL before 8.0.17 replace utf8mb4_0900_bin with utf8mb4_bin), default table prefix. Subject and activity type (host application spec 256): three nullable exact-key columns on entries and running timers, and two tenant-leading indexes. No row is rewritten. Each statement is one atomic change.
ALTER TABLE time_track_entries ADD subject_type VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL, ADD subject_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL, ADD activity_type_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL, ALGORITHM=INSTANT;
ALTER TABLE time_track_active_timers ADD subject_type VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL, ADD subject_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL, ADD activity_type_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL, ALGORITHM=INSTANT;
CREATE INDEX idx_time_track_entries_scope_subject ON time_track_entries (scope_key, subject_type, subject_id, started_at) ALGORITHM=INPLACE LOCK=NONE;
CREATE INDEX idx_time_track_entries_scope_activity ON time_track_entries (scope_key, activity_type_key, started_at) ALGORITHM=INPLACE LOCK=NONE;
```

MariaDB 10.6+ / 11.4 (`mariadb-up.sql`, never the folding default `utf8mb4_uca1400_ai_ci`):

```sql
-- TimeTrackBundle 2.1.0, MariaDB 10.6+ / 11.4 (never the folding default utf8mb4_uca1400_ai_ci), default table prefix. Subject and activity type (host application spec 256): three nullable exact-key columns on entries and running timers, and two tenant-leading indexes. No row is rewritten. Each statement is one atomic change.
ALTER TABLE time_track_entries ADD subject_type VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL, ADD subject_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL, ADD activity_type_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL, ALGORITHM=INSTANT;
ALTER TABLE time_track_active_timers ADD subject_type VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL, ADD subject_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL, ADD activity_type_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL, ALGORITHM=INSTANT;
CREATE INDEX idx_time_track_entries_scope_subject ON time_track_entries (scope_key, subject_type, subject_id, started_at) ALGORITHM=INPLACE LOCK=NONE;
CREATE INDEX idx_time_track_entries_scope_activity ON time_track_entries (scope_key, activity_type_key, started_at) ALGORITHM=INPLACE LOCK=NONE;
```

PostgreSQL 16 (`postgresql-up.sql`, the indexes are built `CONCURRENTLY` outside the transaction; a Doctrine Migrations
host that wants one transaction drops `CONCURRENTLY`):

```sql
-- TimeTrackBundle 2.1.0, PostgreSQL 16 (default table prefix). Subject and activity type (host application spec 256). Adding a nullable column without a default is metadata-only; the default deterministic collation compares exactly. The indexes are built CONCURRENTLY, outside the transaction (a Doctrine Migrations host that wants one transaction drops CONCURRENTLY and accepts the write lock of the build). Run with psql.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_entries ADD subject_type VARCHAR(32) DEFAULT NULL;
ALTER TABLE time_track_entries ADD subject_id VARCHAR(64) DEFAULT NULL;
ALTER TABLE time_track_entries ADD activity_type_key VARCHAR(64) DEFAULT NULL;
ALTER TABLE time_track_active_timers ADD subject_type VARCHAR(32) DEFAULT NULL;
ALTER TABLE time_track_active_timers ADD subject_id VARCHAR(64) DEFAULT NULL;
ALTER TABLE time_track_active_timers ADD activity_type_key VARCHAR(64) DEFAULT NULL;
COMMIT;
CREATE INDEX CONCURRENTLY idx_time_track_entries_scope_subject ON time_track_entries (scope_key, subject_type, subject_id, started_at);
CREATE INDEX CONCURRENTLY idx_time_track_entries_scope_activity ON time_track_entries (scope_key, activity_type_key, started_at);
```

SQLite 3.35+ (`sqlite-up.sql`):

```sql
-- TimeTrackBundle 2.1.0, SQLite 3.35+ (default table prefix). Subject and activity type (host application spec 256): ADD COLUMN of a nullable column needs no table rebuild; one column per statement. SQLite compares = with BINARY by default, which is exact. Run with the sqlite3 CLI.
.bail on
BEGIN;
ALTER TABLE time_track_entries ADD COLUMN subject_type VARCHAR(32) DEFAULT NULL;
ALTER TABLE time_track_entries ADD COLUMN subject_id VARCHAR(64) DEFAULT NULL;
ALTER TABLE time_track_entries ADD COLUMN activity_type_key VARCHAR(64) DEFAULT NULL;
ALTER TABLE time_track_active_timers ADD COLUMN subject_type VARCHAR(32) DEFAULT NULL;
ALTER TABLE time_track_active_timers ADD COLUMN subject_id VARCHAR(64) DEFAULT NULL;
ALTER TABLE time_track_active_timers ADD COLUMN activity_type_key VARCHAR(64) DEFAULT NULL;
CREATE INDEX idx_time_track_entries_scope_subject ON time_track_entries (scope_key, subject_type, subject_id, started_at);
CREATE INDEX idx_time_track_entries_scope_activity ON time_track_entries (scope_key, activity_type_key, started_at);
COMMIT;
```

Rollback to 2.0 (`*-down.sql`) drops the allocation of every entry, never its time: export it first if you may come
back. MySQL:

```sql
-- TimeTrackBundle 2.1.0 rollback to 2.0, MySQL 8.4 (on MySQL before 8.0.17 replace utf8mb4_0900_bin with utf8mb4_bin). Drops the allocation of every entry (never its time): export it first if you may come back.
DROP INDEX idx_time_track_entries_scope_activity ON time_track_entries;
DROP INDEX idx_time_track_entries_scope_subject ON time_track_entries;
ALTER TABLE time_track_active_timers DROP subject_type, DROP subject_id, DROP activity_type_key;
ALTER TABLE time_track_entries DROP subject_type, DROP subject_id, DROP activity_type_key;
```

The three columns are exact keys (REQ-SEC-006): `nowo:migrations:check-key-collations` checks them; with the bundle's
schema tool or the scripts above they already have the binary NO PAD collation on MySQL / MariaDB.

### Column contract

| Column | Tables | Type | Rule |
|---|---|---|---|
| `subject_type` | `time_track_entries`, `time_track_active_timers` | `VARCHAR(32)` NULL | `^[a-z][a-z0-9_]{0,31}$`; NULL iff `subject_id` is NULL |
| `subject_id` | both | `VARCHAR(64)` NULL | 1–64 bytes, no edge blank, no control / format / invisible character; NULL iff `subject_type` is NULL; next to a `task_id` only for a type whose provider `allowsTask()` |
| `activity_type_key` | both | `VARCHAR(64)` NULL | `^[a-z0-9][a-z0-9_.-]{0,63}$`; a key of the row's scope |

No CHECK constraint and no foreign key: the bundle enforces the contract on every write, and
`nowo:time-track:entries:check-allocation` reports rows written by hand that break it.

### Register providers

Implement `Nowo\TimeTrackBundle\Subject\TimeSubjectProviderInterface` once per subject type; autoconfiguration tags it
(`nowo_time_track.time_subject_provider`; without autoconfiguration add that tag). Two providers for one type fail the
build. For activity types, alias `Nowo\TimeTrackBundle\Subject\ActivityTypeProviderInterface` to your service. Both take
bundle value objects only, so a DDD host keeps the adapter in its infrastructure layer. Deny by default: an unknown id
and an id the actor may not use get the same answer; keep nothing between calls (worker mode).

```yaml
nowo_time_track:
  entries:
    require_allocation: true      # interactive stops / manual entries need a task or a subject
    require_activity_type: false
    subjects:
      scope_subject: { enabled: false, type: organisation }   # built-in "the tenant itself"
      search: { max_per_minute: 60 }
```

`require_allocation: true` with `allow_without_task: true` and no subject provider fails the build (a timer without a
task could never be allocated).

**Client versions.** `require_activity_type: true` (and `require_allocation: true` for timers without a task that your
own code starts) needs clients that speak contract v0.4: a desktop app or browser extension older than v0.4 never sends
`activityTypeKey` or `subject` and gets `409` on every stop of such a timer (its time keeps running until a system
stop). Turn these options on only after your users run v0.4 clients, and give your own UI an allocate step
(`HostTimerApi::allocate()` or `HostTimerApi::stop(…, $patch)`). The bundle's web timer page asks for the activity type
on Stop; it cannot pick a subject.

**`require_allocation` is a UX gate, not an invariant.** Stops the bundle triggers (switch, start-replacing, idle
discard / split / reassign, user deletion) store the entry unallocated and dispatch `TimeEntryUnallocatedEvent`
(`nowo_time_track.time_entry.unallocated`): listen to it (and list `AllocationFilter::Unallocated`) to ask the person to
allocate the time; `check-allocation` lists such rows too.

**Task moves across tenants.** `TaskTimeMover` keeps the subject of a task + subject entry (design §7.2: re-allocating
after a task move is your call). The subject was checked in the old tenant; in the new one it is shown masked unless
your provider allows it there, so no label leaks. Clear or re-allocate it with `correct()` after such a move if you
need it in the new tenant.

### Back-fill existing entries

The mapping of existing time to subjects is your data (Q-TS-22): write it in your own DBAL migration, constrained by the
column contract, and only on rows without a subject so it is idempotent. MySQL / MariaDB:

```sql
-- Task-less entries that were customer calls; crm_call_log maps entry ids to customers.
UPDATE time_track_entries e
  JOIN crm_call_log m ON m.time_entry_id = e.id
   SET e.subject_type = 'customer', e.subject_id = m.customer_id, e.activity_type_key = 'support_call'
 WHERE e.task_id IS NULL AND e.subject_type IS NULL AND e.anonymised_at IS NULL;

-- Customer time on tasks ('customer' must be a type whose provider allowsTask()).
UPDATE time_track_entries e
  JOIN host_task_customer m ON m.task_id = e.task_id
   SET e.subject_type = 'customer', e.subject_id = m.customer_id
 WHERE e.task_id IS NOT NULL AND e.subject_type IS NULL AND e.anonymised_at IS NULL;
```

PostgreSQL and SQLite 3.33+ use `UPDATE … FROM`:

```sql
UPDATE time_track_entries AS e
   SET subject_type = 'customer', subject_id = m.customer_id
  FROM host_task_customer AS m
 WHERE m.task_id = e.task_id AND e.task_id IS NOT NULL AND e.subject_type IS NULL AND e.anonymised_at IS NULL;
```

On a large table run it per tenant (`AND e.scope_key = ?`) or in id ranges. Then run
`bin/console nowo:time-track:entries:check-allocation [--scope=…] [--fix-report]` (read-only; non-zero exit on
findings; it also counts the back-filled entries that sit in locked or submitted periods — allowed, Q-TS-15, the
timesheet hash does not cover the allocation). The version token of a back-filled entry changes, so an edit form opened
before the migration gets `conflict` instead of overwriting.

### Clients and hosts

- Client API v0.4 is additive ([CLIENT-API](CLIENT-API.md#changes-in-21-subjects-and-activity-types-spec-256)): every
  returned entry and timer gains `subject` and `activityType` (null when none); no new client scope, existing tokens
  keep working.
- CSV export: five columns are appended at the end; the earlier ones keep their order.
- `TimeEntryQueryInterface` applies no access rule (unchanged): label subjects you show with
  `TimeSubjectLabelResolver` and show the ones it does not label as hidden.
- Correction results list `subject` and `activity_type_key` after the four 2.0 fields.
- `TimerService::startAt()` returns `task: null` for a timer without a task, as before; its `$taskId` argument also
  takes a `TimeAllocation`.

## To 2.0.0

From **1.41.0** (a major version: widen your constraint):

```bash
composer require nowo-tech/time-track-bundle:^2.0 -W
```

2.0 contains only changes that 1.x announced through deprecation notices: an application that runs the last 1.x
minor without deprecation notices from this bundle upgrades without code changes. After 2.0.0 is released, the 1.x
line receives security fixes for 6 months: fixes rated Moderate and above are backported to the last 1.x minor;
Low ones are fixed in 2.x only.

No schema change, no new requirement: the same PHP, Symfony, Doctrine and database ranges as 1.41.0.

### Before you upgrade

On 1.41.0 (the last 1.x minor), run your test suite and a deploy cycle of production traffic with the deprecation log on, and clear every
notice of `nowo-tech/time-track-bundle`:

1. **The private entity manager notice** (container build, 1.33.0):

   > nowo_time_track.database.private_entity_manager is false (the 1.x default): every TimeTrack write flushes your
   > entity manager "default", including what your application left pending in it. 2.0 removes the option: ...

   Set `nowo_time_track: { database: { private_entity_manager: true } }` on 1.41 once the host-flush probe below
   reports nothing; the notice and the probe are then gone.
2. **The host-flush probe** (per request, 1.33.0; see [Reading the host-flush probe as a migration list](#reading-the-host-flush-probe-as-a-migration-list)):
   every "Your pending changes to App\X were flushed by NowoTimeTrackBundle; 2.0 no longer does.", every "Your
   application inserted / updated / deleted Nowo\TimeTrackBundle\Entity\... rows with its own entity manager" and
   every "Your application ... rows that point at a Nowo\TimeTrackBundle\Entity\... instance" line is one item to
   migrate. Each one is a change that 2.0 silently no longer stores.
3. **Port interfaces** (container build, 1.33.0): "The service "app.x" (App\X) implements the deprecated ..., which
   2.0 removes: implement ... instead". See [Removed](#removed) for the twin of each interface.
4. **Event and result members** (when called, 1.33.0): "...::getUser() is deprecated since 1.23.0 and 2.0 removes it:
   read userRef() instead (or the 1.18 getUserId())." (and `getViewer()`).
5. **`RecoveringFlusher::resetIfClosed()`** (when called, 1.33.0): drop the call.
6. **Client API** (1.33.0): "A client called "POST /api/time-track/heartbeat" ..." and "... "GET
   /api/time-track/entries" with "userId" ..." (per request: update the client), and, with the client API on,
   ""*" in clients.cors_allowed_origins" and "client_api.allow_tauri_webview_origins is true (the 1.x default)"
   (container build: set `client_api.allow_tauri_webview_origins: false` and list exact origins).
7. **Templates** (when rendered): "the template "@NowoTimeTrackBundle/layout.html.twig" ... is deprecated since 1.8"
   (1.33.0), "The TimeTrack layout "..." does not render the UiKit canonical blocks" (1.8) and "Rendering the "..."
   dialog form of the TimeTrack ... inline (options.action_urls without options.dialog_urls...)" (1.39.0).
8. **Configuration** (container build): the `templates.*` keys (1.8), `clients.cors_allow_any_extension_origin` (1.9)
   and `security.manager_can_edit_entries` (1.5).
9. **Monitoring policy** (when built, 1.41.0): "The "windowTitles" argument of ...MonitoringPolicy is ignored ...":
   stop passing `windowTitles` to `MonitoringPolicy` (also `windowTitles: false`, which 1.41 accepts silently and 2.0
   refuses as an unknown named parameter), and stop reading `$policy->windowTitles`.

### What changes

| Setting | 1.x | 2.0 |
|---|---|---|
| `database.private_entity_manager` | `false` (unset): TimeTrack wrote through your manager | removed: the private manager is the only mode. Unset or `true` (a deprecated no-op, removed in 3.0) is fine; `false` fails the container build |
| `client_api.allow_tauri_webview_origins` | `true` (unset): `tauri://localhost`, `http(s)://tauri.localhost` allowed | removed: those origins are never allowed. Unset or `false` (a deprecated no-op) is fine; `true` fails the build. `ClientApiSettings::$allowTauriWebviewOrigins` is ignored (default `false`) |
| `clients.cors_allow_any_extension_origin` | `false` | removed: unset or `false` (a deprecated no-op) is fine; `true` fails the build |
| `"*"` in `clients.cors_allowed_origins` | any origin outside prod | fails the build: list exact origins (`client_api.allowed_origins`) |
| `security.manager_can_edit_entries` | `true` | removed: managers may edit (`TeamAccessGuard::canEditEntry()`); refuse them in a `nowo_time_track.time_entry.access_check` listener. `true` is a deprecated no-op; `false` fails the build |
| `GET entries?userId=` | another team member's entries (team guard) | `userId` is ignored: the caller's own entries |
| `POST heartbeat` | the running timer, `Deprecation: true` | removed (404). `clients.routes.heartbeat` or `heartbeat` in `client_api.routes.include` fail the build |
| `templates.layout`, `templates.css_framework`, `templates.index`, `templates.reports` | fed `web_ui.*` and seeded UiKit | removed: any `templates` key fails the build. Use `web_ui.layout_template`, `web_ui.templates.index` / `.reports` and `nowo_ui_kit.css_framework`. Without `nowo_ui_kit.css_framework` / `icon_set` the bundle still seeds `tabler` / `tabler-icons` |
| `web_ui.layout_template` without the UiKit page header block | wrapped in `_legacy_layout.html.twig` | the page fails with a `LogicException` naming the layout: render the canonical blocks (`nowo_ui_page_header`, `nowo_ui_content`, ...) or unset it and set `nowo_ui_kit.layouts.admin` |
| `TimeTrack:LedgerTable` / `TimeTrack:TimesheetWeekGrid` with `action_urls` of a dialog action and no `dialog_urls` | inline dialog forms | the render fails with a `LogicException`: pass `options.dialog_urls` (pages served by `TimesheetDialogResponder`, see [To 1.39.0](#to-1390)) |

### Removed

| Removed | Deprecated since | Use instead |
|---|---|---|
| `Integration\TaskProviderInterface` / `BatchTaskProviderInterface` | 1.23.0 | `Integration\TaskDirectoryInterface` / `BatchTaskDirectoryInterface` (`task_provider`) |
| `Integration\TeamContextProviderInterface` | 1.23.0 | `Integration\TeamDirectoryInterface` (`team_context_provider`) |
| `Integration\UserReferenceResolverInterface` (alias) | 1.23.0 | alias `Integration\UserReferenceProviderInterface` to your service |
| `Timesheet\TimesheetScopeProviderInterface` | 1.23.0 | `Timesheet\TimesheetScopePolicyInterface` (`timesheets.scope_provider`) |
| `Timesheet\TimesheetApproverProviderInterface` | 1.23.0 | `Timesheet\TimesheetApproverPolicyInterface` (`timesheets.approver_provider`) |
| `Calendar\TaskKeyResolverInterface` | 1.23.0 | `Calendar\TaskKeyLookupInterface` (`calendar.task_key_resolver`) |
| `Calendar\CalendarCredentialProviderInterface` | 1.23.0 | `Calendar\CalendarCredentialSourceInterface` (`calendar.credential_provider`) |
| `Meeting\MeetingProviderInterface` | 1.23.0 | `Meeting\MeetingSourceInterface` (`meetings.provider`) |
| `Workday\WorkdayProviderInterface` | 1.23.0 | `Workday\WorkdaySourceInterface` (`client_api.workday_provider`) |
| `Client\IdleCheckSettingsProviderInterface` | 1.23.0 | `Client\IdleCheckSettingsPolicyInterface` (`client_api.idle_check.provider`) |
| `Client\ClientCredentialIssuerInterface` | 1.23.0 | `Client\ClientCredentialMinterInterface` (`client_api.credential_issuer`) |
| `Security\TaskAccessCheckerInterface` | 1.23.0 | `Security\TaskAccessPolicyInterface` (`client_api.task_access_checker`) |
| `Client\ClientUserProfileProviderInterface` and the extras `ClientUserLocaleProviderInterface`, `ClientUserDaysOffProviderInterface`, `ClientUserPrivacyProviderInterface` | 1.23.0 | `Client\ClientUserProfileSourceInterface` and `ClientUserLocaleSourceInterface`, `ClientUserDaysOffSourceInterface`, `ClientUserPrivacySourceInterface` on the same service (`client_api.profile_provider`) |
| `WorkingTime\WorkingCalendarProviderInterface` | 1.23.0 | `WorkingTime\WorkingCalendarSourceInterface` (`working_time.calendar_provider`) |
| `WorkingTime\WorkedTimeSourceInterface` | 1.23.0 | `WorkingTime\WorkedTimeRecordInterface` (`working_time.worked_time_source`) |
| `Repository\ImportedTimeEntryRepositoryInterface`, `FilteredImportedTimeEntryRepositoryInterface` (and the service of the first id, `ImportedTimeEntryRepositoryResolver::resolve()`) | 1.23.0 | `Repository\ImportedTimeEntryStoreInterface`, `FilteredImportedTimeEntryStoreInterface` (`resolveStore()`) on your `TimeEntryRepositoryInterface` service. A store on the twins is never asked to re-attach the user after a failed save |
| `Repository\EntryOwnersRepositoryInterface` | 1.23.0 | `Repository\EntryOwnerRefsRepositoryInterface` |
| `getUser()` of `TimerStartEvent`, `TimerStopEvent`, `IdleResolvedEvent`, `TimeEntryAccessCheckEvent`, `TaskEffortAccessCheckEvent`; `getViewer()` of `TimesheetAccessCheckEvent`, `TimeEntryListQueryEvent`; `ClientAuthResult::getUser()` | 1.23.0 | `userRef()` / `viewerRef()` (the object through `->user()`), or `getUserId()` / `getViewerId()` |
| `RecoveringFlusher::resetIfClosed()` | 1.27.0 | nothing (drop the call) |
| `POST /api/time-track/heartbeat` (and `/v1/heartbeat`), `clients.routes.heartbeat` | 1.9 | `timer/discard-idle` (the 1.9+ clients never call it) |
| `templates.*`, the parameters `nowo_time_track.templates`, `nowo_time_track.templates.layout`, `nowo_time_track.templates.css_framework`, the Twig globals `nowo_time_track_layout`, `nowo_time_track_css_framework` with the constants `TimeTrackTwigExtension::GLOBAL_LAYOUT` / `GLOBAL_CSS_FRAMEWORK` (`TimeTrackTwigExtension` no longer implements `GlobalsInterface`; reading a constant is an "Undefined constant" error), `Configuration::LEGACY_LAYOUT`, `TimeTrackPages::LEGACY_LAYOUT_BRIDGE` | 1.8 | `web_ui.layout_template`, `web_ui.templates.*`, `nowo_ui_kit.css_framework`, `nowo_ui_layout.admin` |
| `@NowoTimeTrackBundle/layout.html.twig`, `@NowoTimeTrackBundle/_legacy_layout.html.twig` | 1.8 | extend `nowo_ui_layout.admin` (or your layout) and fill the UiKit blocks |
| The inline dialog forms of `TimeTrack:LedgerTable` / `TimeTrack:TimesheetWeekGrid` | 1.39.0 | `options.dialog_urls` |
| The client prototypes `desktop/` and `extension/` of this repository (not part of the PHP package API) | (2.0, audit ZBH-L1) | the clients [time-track-desktop](https://github.com/nowo-tech/time-track-desktop) and [time-track-extension](https://github.com/nowo-tech/time-track-extension) |
| The 1.33 host-flush probe (`Doctrine\TimeTrackHostFlushProbe`, internal) and its notices | (2.0) | nothing: the private manager never flushes your manager |
| `MonitoringPolicy` `windowTitles` (constructor argument and property), the `windowTitles` key of `GET me.monitoring` | 1.41.0 | nothing: window titles are never collected (D4); clients read a missing key as `false` |

**Host port interfaces.** A service of yours that still uses a removed interface fails the container build with a
message that names the service, the interface and its twin, whatever the way it is wired: configured (`task_provider:
App\X`), aliased or decorated under the removed id (`#[AsAlias]`, `#[AsDecorator]`, also with `onInvalid: IGNORE`), or
an autodiscovered class that implements it (which Symfony would otherwise drop silently, leaving TimeTrack on its
default: the stub task provider, the single scope, the task provider as access check). There is no replacement hook
for a decorator of a removed id: decorate the service you configured, or implement the twin. Ports are asked with
`ValueObject\TimeTrackUserRef` (class, id, identifier, roles; your object through `user()`): compare users with
`isSameUserAs()`, and build references with `Port\TimeTrackUserRefFactory`. The bundle's own defaults implement
internal interfaces (`Nowo\TimeTrackBundle\Port\Internal\*`): they are not ports, and a class of yours on one of them
is refused like any other class that does not implement the twin. Code that injected a port by its 1.x id (for example
`Nowo\TimeTrackBundle\Timesheet\TimesheetScopeProviderInterface`) injects the twin id instead
(`Timesheet\TimesheetScopePolicyInterface`): the configured service is registered, public, under it, and TimeTrack
itself asks the port through that id, so a decorator of it (`#[AsDecorator(TimesheetScopePolicyInterface::class)]`)
applies to TimeTrack and to every bundle that injects the id alike. If your application defines the twin id itself, it
must end at the service configured for the port (the same one): pointing it at another service fails the container
build (TimeTrack and the other bundles would ask different services). The twin id is **not** registered by TimeTrack
when your application defined it (then your definition is used, as said), and when the configured service's class
cannot be known before compilation (a factory or a synthetic service): define the twin id yourself in that case. The
batch task directory (`BatchTaskDirectoryInterface`) gets the twin id too, but TimeTrack asks it directly (a decorator
of `TaskDirectoryInterface` is not applied to TimeTrack's batch calls).

**Constructor arguments kept, ignored** (deprecated, removed in 3.0): `$hostFlushProbe` of `TimeTrackTransactionRunner`
and of the Doctrine stores, the third argument of `RecoveringFlusher::flush()`, `$logger` of
`TimeTrackTransactionRunner`, `$kernelEnvironment` / `$allowAnyExtensionOrigin` of `ClientResponseFactory`,
`$allowTauriWebviewOrigins` of `ClientApiSettings` / `ConfigClientApiSettingsProvider`, `$teamAccessGuard` /
`$idleThresholdSeconds` of `TimeTrackClientApiController`, `$layoutTemplate` / `$cssFramework` of
`TimeTrackTwigExtension`. `TimeTrackPages::layoutContext()` returns `[]`; `Configuration::CSS_FRAMEWORKS` and
`ClientResponseFactory::TAURI_WEBVIEW_ORIGINS` stay as deprecated constants.

### Composer

Nothing moves: the same `require` as 1.41 (`nowo-tech/transaction-doctrine` `^1.9.1` stays, the probe is simply no
longer used).

### Private manager only

TimeTrack reads and writes its rows (entries, timers, timesheets and their events, ledger lines, client tokens, device
codes, calendar and monitoring rows) only through its private entity manager (`TimeTrackEntityManager`), created on
the connection, mapping and listeners of `database.entity_manager` (your `default` manager unless you changed it). The
tables, the connection and the mapping do not move; your transaction around a TimeTrack call still includes its rows
(savepoints). TimeTrack never flushes, clears, closes, resets or detaches your manager, and the private manager is
dropped at every request, Messenger message and console command boundary (FrankenPHP worker mode with kernel reset off
included). What breaks:

- **Your pending changes are no longer flushed by TimeTrack.** A change of yours that was only stored because a
  TimeTrack write flushed your manager is no longer stored: typically in a listener of a TimeTrack event, in a port of
  yours, or in code that changes an entity and then calls a TimeTrack service. Flush your manager yourself. These are
  exactly the "flushed by NowoTimeTrackBundle" lines of the 1.33 probe.
- **The reverse, which the probe cannot see: TimeTrack rows are not saved by your flush.** A TimeTrack row you loaded
  through a TimeTrack service or repository belongs to the private manager: change it, then flush **your** manager,
  and nothing is written (the private manager drops it at the boundary, with a warning that lists the entity classes).
  Change TimeTrack rows through TimeTrack's services (`TimesheetService`, `TimerService`, `BalanceLedger`,
  `TimeEntryBillableService`, `ClientTokenRevoker`, ...; see the table in [To 1.33.0](#reading-the-host-flush-probe-as-a-migration-list)),
  or through its repositories with rows loaded through them, or through `Nowo\TimeTrackBundle\Doctrine\TimeTrackEntityManager`
  and flush that one. **Erasure and retention:** after `TimeTrackPersonalDataInterface::erase()` (or a retention purge)
  drop the copies of TimeTrack rows your own manager holds (`detach()` them, or end the unit of work): a later flush of
  yours that changed a field on such a copy would write it back onto the anonymised row (GDPR art. 17). TimeTrack no
  longer detaches them for you.
- **Runners and stores you build by hand** get `Nowo\TimeTrackBundle\Doctrine\TimeTrackEntityManager` and
  `TimeTrackManagerRegistry`, never your manager: a `TimeTrackTransactionRunner` (or a TimeTrack Doctrine store) built
  with another manager refuses each unit of work with a `LogicException`. The `nowo_time_track.transaction_runner`
  service and the stores of the container are already wired this way.
- **A port of yours that only changed a managed TimeTrack row** (a custom time entry store, a decorator of a TimeTrack
  repository) must commit its own change: TimeTrack no longer flushes the manager it shares with you.
- **TimeTrack rows your manager loaded are refused by TimeTrack's stores.** Handing an entry, timer or timesheet that
  your manager loaded (`$em->find()`, a route `EntityValueResolver`, a query of yours) to `TimeEntryRepositoryInterface::save()`
  or another TimeTrack write fails with a `LogicException` ("was loaded by another entity manager") instead of
  inserting it a second time. Pass ids to TimeTrack's services, or load the row through TimeTrack.
- **Your rows that point at a TimeTrack row reference it by id.** `new TimerAutoStop($user, $entityManager->getReference(TimeEntry::class, $entry->getId()), ...)`:
  the instance a TimeTrack service returned is unknown to your manager, which would try to insert it. An instance your
  manager loaded itself stays valid.
- **Your users stay yours.** TimeTrack writes its rows with its own reference to the same user row (`getUser()` of a
  TimeTrack row is that reference: compare users by id, `getUserId()`). A user you persisted but did not flush yet
  fails the TimeTrack call with a `LogicException` ("flush your ... first") and nothing is written.
- `$yourManager->getRepository(TimeEntry::class)` still works on your manager (reads). Rows you write with SQL or your
  manager are seen by TimeTrack from the next request, message or command on.
- With doctrine/dbal 3 the rollback middleware is not registered: after a rollback the private manager is only
  replaced at the next boundary. Your SQL filters are mirrored on the private manager with their parameters only.

### Host checklist

Search your application for each item; every hit is a change to make on 1.41 (where it works and notices tell you) or
in the 2.0 bump.

| Search your code / config for | Change |
|---|---|
| `persist(new TimeEntry(` / `ActiveTimer` / `ClientToken` / `Timesheet` ... with your manager, `remove($token)` of a TimeTrack row | the TimeTrack operation: `TimeEntryOperationsInterface::createManual()` / `correct()`, `ManualEntryService::create()`, `ClientTokenRevoker::revokeSession()` / `revokeAllForUser()` / `revokeByCredential()`, `TimeTrackPersonalDataInterface::erase()` |
| A TimeTrack row loaded with your manager (`$em->getRepository(TimeEntry::class)->find…`, a route value resolver) handed to a TimeTrack service (`TimeEntryBillableService::change()`, a store `save()`) | pass the id (`TimeEntryBillableService::changeById()`, the `…ById` / id-based operations) or load it through TimeTrack (`TimeEntryBillableService::find()`) |
| An entity of yours with a Doctrine relation to a TimeTrack row, filled with an instance a TimeTrack service returned | `$em->getReference(TimeEntry::class, $id)`, or store the id in a plain column |
| A Doctrine `onFlush` / `postFlush` listener of yours that reacts to TimeTrack rows | it now runs on TimeTrack's private manager flush (same connection, mapping and listeners): it must not rely on your manager's unit of work there |
| `database.private_entity_manager` | drop the line (`false` fails the build; `true` is a no-op) and the deprecation-log allowance for its 1.33 notice |
| `heartbeat` in `client_api.routes.include`, `clients.routes.heartbeat` | remove it |
| `client_api.allow_tauri_webview_origins`, `clients.cors_allow_any_extension_origin`, `"*"` in `clients.cors_allowed_origins` | remove (`false` is a deprecated no-op until 3.0; `true` / `"*"` fail the build) |
| `templates:` under `nowo_time_track`, `security.manager_can_edit_entries` | remove (see [What changes](#what-changes-1)) |
| The 22 removed interfaces ([Removed](#removed)) in `implements`, `#[AsAlias]`, `#[AsDecorator]`, constructor types | the 1.23 twin |
| `->getUser()` / `->getViewer()` on TimeTrack events and `ClientAuthResult` | `userRef()` / `viewerRef()` (or `getUserId()` / `getViewerId()`) |
| `windowTitles` (`new MonitoringPolicy(…, windowTitles: …)`, `$policy->windowTitles`, a client reading `GET me.monitoring.windowTitles`) | drop it; a missing key means `false` |
| `ClientApiSettings` built by hand with `$allowTauriWebviewOrigins` | still accepted and ignored (deprecated, removed in 3.0): pass `false` or use named arguments without it |
| `RecoveringFlusher::resetIfClosed()`, `@NowoTimeTrackBundle/layout.html.twig`, `TimeTrack:LedgerTable` / `TimeTrack:TimesheetWeekGrid` without `dialog_urls` | see [Removed](#removed) |

### 1.x support

The 1.x line (from 1.40) receives security fixes for 6 months after 2.0.0: Moderate and higher are backported to the
last 1.x minor; Low ones are fixed in 2.x only (upgrade to get them).

## To 1.41.0

From **1.40.1**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.41.0** (minor). From **1.40.x**: `composer update nowo-tech/time-track-bundle`. No configuration, schema or
migration change. Only hosts with activity monitoring (`client_api.monitoring`) have anything to do; the owner decisions
D4, D9 and D11 of the 2026-11-24 monitoring study apply.

### Window titles are never collected (D4)

- `GET me.monitoring.windowTitles` is always `false` and the bundle never accepts, stores or returns a window title or a
  project name. Stop passing `windowTitles` to `MonitoringPolicy` (a `true` value is ignored and triggers a deprecation
  notice; 2.0 removes the argument, the property and the `GET me` key).
- Remove any "window titles" switch from your policy screen and your notice text, and drop title columns from your
  evidence store if you had prepared one. If your policy versions bumped `acknowledgementRequired` for titles, nothing
  changes: narrowing never needs a new acknowledgement.

### Team views: project aggregates unless billing evidence (D9)

- Pass the written purpose of the policy (`purpose: 'billing_evidence' | 'project_costing' | 'self_analytics'`) to
  `MonitoringPolicy`. Without `teamView` the policy is `project_aggregates`: your team views show totals per project
  only, never one person's slots, app shares, levels or thumbnails.
- Per-person detail is an explicit opt-in of the organisation: `purpose: 'billing_evidence'`, `teamView: 'per_person'`
  and `perPersonDetailRecordedAt: 'Y-m-d'` (the date the organisation recorded it; keep who and why in your policy
  audit). Any other combination throws `InvalidArgumentException` (a host bug). Switching a policy to `per_person`
  widens what third parties see: set `acknowledgementRequired: true` for that version so workers acknowledge it, and
  pass `perPersonSinceVersion` (the first `per_person` version; default the current one) on later versions. The guard
  always requires an acknowledgement of a version ≥ `perPersonSinceVersion`, whatever `acknowledgementRequired` says.
- Switching a policy to `per_person` changes the monitoring criteria: update the DPIA and inform the workers'
  representatives (ET art. 64.5, LOPDGDD art. 87.3) before the opt-in date, besides the workers' acknowledgement.
- Before showing one worker's detail to anyone but that worker, call
  `MonitoringTeamViewGuard::authorizePersonDetail($viewerRef, $workerRef)` (after your own `view_team` and project
  checks). It throws `MonitoringTeamDetailDeniedException` (show aggregates instead) or dispatches
  `nowo_time_track.monitoring.person_detail_viewed` and returns a `MonitoringPersonDetailGrant`.
  - Register a **synchronous** listener that stores the event as the view record (flush it) and shows it on the
    worker's timeline. Without a listener the guard refuses (`no_audit`); a listener that throws stops the view.
  - Show only evidence collected at or after `$grant->visibleSince` (the later of the opt-in day, 00:00 UTC, and the
    worker's last acknowledgement): filter your query with `collected_at >= :visibleSince` or `$grant->covers($at)`.
    Older evidence stays in the project aggregates.
  - The guard refuses `opt_in_pending` while `perPersonDetailRecordedAt` is in the future and `not_acknowledged`
    until the worker acknowledged the policy after the opt-in.
  - The viewer is the worker only when the user class **and** the id match.
  - `MonitoringTeamViewGuard::granularity($policy)` is the maximum granularity a policy allows (for list pages); the
    guard decides each detail view.

```php
try {
    $grant = $guard->authorizePersonDetail(TimeTrackUserRefs::fromUser($manager), $workerRef);
    return $this->renderPersonDetail($workerRef, $this->evidence->forWorkerSince($workerRef, $grant->visibleSince));
} catch (MonitoringTeamDetailDeniedException) {
    return $this->renderProjectAggregates($project);
}
```

### Breaks and clock-out stop collection (D11)

- With `client_api.workday_provider` configured, evidence taken during a register break, before clock-in or after
  clock-out is refused with `422 monitoring_refused {reason: "on_break"}` (activity items are dropped). Clients should
  stop collecting while `GET workday` says `on_break`, `idle` or `closed`; the server refusal is the backstop.
- Implement `Workday\WorkdayHistorySourceInterface::dayFor($user, $date)` on your workday provider: without it,
  buffered items of another day than today are refused with `workday_unknown` (fail closed). Return the same
  `WorkdayState` shape as `todayFor()` (a day without clock-ins is an `idle` state with no segments, never null: while
  `todayFor()` says the register is on, `dayFor()` null for the evidence's date is refused with `workday_unknown`):
  `segments` of `type` `work` / `break` with RFC 3339 `start` / `end` (`end: null`
  for an open segment). The day before is consulted too, so a night shift's segment covers the next morning.
- Activity slots must lie inside the schedule and inside one clocked `work` stretch over the whole span the timer
  covers; a slot that runs into a break or past the clock-out is dropped.
- Only monitoring evidence is refused; timers and time entries are not affected. Workers who never clock in get all
  their evidence refused while the register is on for them.
- A host whose register keeps no `work` segments (e.g. a status only) will see every item refused with `on_break`:
  return the segments, or return `null` for users whose register is off.

## To 1.40.1

From **1.40.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.40.1** (patch). From **1.40.0**: `composer update nowo-tech/time-track-bundle`. No configuration, schema or
migration change. Check these only if you use the 1.40 writes by id or the free-text erasure:

- **Corrections moving the start far back** are refused beyond `manual_entries.max_age_days` (`entry_too_old`); pass
  `new TimeEntryCorrection(…, maxAgeDays: N)` (0 to 3650) when your own window is wider.
- **Large metadata:** a correction that grows an entry past 32 keys or 16 KB answers `metadata_too_large`; a
  `ManualTimeEntryDraft` with more, or with null / nested / non-finite / invalid UTF-8 values, a reserved key or an age
  out of 0..3650, throws `InvalidArgumentException` when built.
- **`erase($userId, TimeEntryErasure::FreeText)`** now also clears string metadata values other than `closed_by`,
  `origin` and `provider`. Keep host flags as booleans or numbers if they must survive it.
- **`revokeSession()`** answers `NotFound` for a reference whose class is not `user_class` or an accepted class.
- **Transactions:** the overlap and period-lock reads take shared locks until your transaction ends; on PostgreSQL keep
  READ COMMITTED for a transaction around these calls.

## To 1.40.0

From **1.39.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.40.0** (minor). From **1.39.0**: `composer update nowo-tech/time-track-bundle`. No configuration, schema or
migration change; nothing to do unless you write TimeTrack rows yourself.

### Stop writing TimeTrack rows with your entity manager

New public ports write by ids through the bundle's own manager ([USAGE, Writes by id](USAGE.md#writes-by-id-140)). Move
these host writes to them, then turn on the private entity manager (`database.private_entity_manager: true`, the only
mode in 2.0):

| Your code today | 1.40 |
|---|---|
| `$em->remove($clientToken); $em->flush();` (sign out one device) | `ClientSessionRevokerInterface::revokeSession($sessionId, $userId)` |
| DQL `DELETE` of a user's `ClientToken` rows | `ClientSessionRevokerInterface::revokeAllForUser($userId)` |
| DBAL `UPDATE time_track_entries …` (correct start, end, duration, metadata) | `TimeEntryOperationsInterface::correct($userId, $entryId, $record->version(), $correction)` |
| `$em->persist(new TimeEntry(…)); $em->flush();` | `TimeEntryOperationsInterface::createManual($userId, new ManualTimeEntryDraft(…))` |
| `$em->getRepository(TimeEntry::class)->find…()` | `TimeEntryQueryInterface::find($entryId)` (1.35) or `TimeEntryAccessInterface::viewableEntry()` (1.37) |

- A correction needs the version of the entry you read (`TimeEntryRecord::version()`): carry it through your form, or
  read the entry right before the call. A changed entry is refused with `conflict` instead of being overwritten.
- Keep your own checks (correction window, reason, notifications) before the call; the bundle adds the owner scope,
  the period lock (old and new start), the overlap check and the value checks.
- Called inside your transaction, the write is a savepoint of it (same connection): your own revision or audit rows and
  the bundle's change commit together. Events are dispatched before your commit (see USAGE).
- An entity of yours that maps a relation to `TimeEntry` (e.g. an auto-stop notice) should keep the entry id (a string
  column) and read the entry through `TimeEntryQueryInterface::find()`.
- `ClientTokenRevoker` takes a new optional constructor argument `$userClass` (last position); hosts that build it
  themselves need no change.

## To 1.39.0

From **1.38.0**:

```bash
composer update nowo-tech/time-track-bundle
```

### Dialogs of the timesheet components load on demand

Nothing breaks: a host that passes only `action_urls` keeps the 1.37 markup, with a deprecation notice when an inline
dialog form is rendered (the ledger adjustment and reversal, the week grid's reject and reopen). To load the dialogs
on demand (no form and no dialog body per row), give each dialog a host route that serves it, GET and POST, and pass
its URL as `dialog_urls`:

```php
#[Route('/team/{id}/ledger/reverse', name: 'app_ledger_reverse', methods: ['GET', 'POST'])]
public function reverse(Request $request, string $id, TimesheetDialogResponder $dialogs): Response
{
    // Your own lookup and permission check of the owner, as for the ledger page itself.
    return $dialogs->ledger($request, $this->getUser(), $owner, $scopeKey, $this->generateUrl('app_ledger', ['id' => $id]), $request->query->getString('line'), ['layout' => 'base.html.twig']);
}
```

```twig
{{ nowo_time_track_component('TimeTrack:LedgerTable', {lines: lines, viewer: app.user, owner_id: ownerId, scope_key: scope, options: {
    dialog_urls: {add_adjustment: path('app_ledger_adjust', {id: id}), reversal: path('app_ledger_reverse', {id: id})},
}}) }}
```

`decision($request, $actor, 'reject', $request->query->getString('timesheet'), $successUrl)` serves the week grid's
reject / reopen (`dialog_urls.reject`, `dialog_urls.reopen`). The responder applies the action's own access decision,
answers the fragment for `X-Nowo-Dialog: 1` and the full page otherwise, `422` in place, `409` on a conflict and
`204` + `X-Nowo-Redirect` once saved. The page needs UiKit's `js/nowo-ui-dialog.js` (loaded by the UiKit document);
without JavaScript the links open the full page. `action_urls` for those actions is no longer needed. Template
overrides: none; a host that themed `components/_action.html.twig` for these dialogs should theme
`components/dialog_form.html.twig` instead.

## To 1.38.0

From **1.37.0**:

```bash
composer update nowo-tech/time-track-bundle
```

### The bundle declares its own identity / access-key columns (REQ-SEC-006)

Nothing to do: the declaration is discovered by autoconfiguration, and a host that does not install
`nowo-tech/migrations-kit-bundle` is unaffected.

What you can **remove**: if you excused this bundle's scope or reference columns by hand so the uniform collation gate
would pass, those entries are now redundant — a declared exact-key column is exempt from the uniform gate by
construction, and `nowo:migrations:check-key-collations` checks it under its real owner
(`nowo-tech/time-track-bundle`) instead of yours. Delete them:

```diff
 nowo_migrations_kit:
     collation_check:
         ignore_columns:
-            'time_track_timesheets.scope_key': 'TimeTrack tenant scope'
-            'time_track_balance_ledger.scope_key': 'TimeTrack tenant scope'
-            'time_track_calendar_connections.scope_key': 'TimeTrack tenant scope'
-            'time_track_calendar_rules.scope_key': 'TimeTrack tenant scope'
-            'time_track_entries.scope_key': 'TimeTrack tenant scope'
-            'time_track_active_timers.scope_key': 'TimeTrack tenant scope'
```

The person reference columns (`owner_ref`, `submitted_by_ref`, `decided_by_ref`, `actor_ref`, `person_ref`) go the
same way, and so do tables under your own `table_prefix`: the declaration builds every name from that prefix itself.
Keeping an entry is not an error, but it outlives the declaration and goes on excusing a column nothing checks any
more, so drop it.

If the gate now *fails* on one of these columns, it is telling the truth: that table predates 1.24.1 (or 1.23.0 for
the reference columns), or it was restored from a dump, and it still carries the host's folding default. Run the
`ALTER` the check prints.

With `user_mapping: id` the host users `id` and the `user_id` of the bundle's tables that reference it are declared too
(since 1.38.0; `time_track_monitoring_*` excluded): hosts in id mode can drop their `ignore_columns` entries for
`<prefix>_host_users.id` and for those `user_id` columns.

With `user_mapping: relation` the reference columns are reported as **skipped** with that setting, never as a
failure: that DDL belongs to `user_mapping: id`.

## To 1.37.0

From **1.36.0**:

```bash
composer update nowo-tech/time-track-bundle
```

From **1.36.0**: no change is required.

- Optional (DDD hosts, private entity manager): replace your own ownership checks by entry id (`findOneBy(['id' => …,
  'user' => …])`, DQL over `TimeEntry`) with `Nowo\TimeTrackBundle\Access\TimeEntryAccessInterface`
  (`canViewEntry()`, `canEditEntry()`, `viewableEntry()`); see USAGE "Entry access by id (1.37)".
- Listeners of `nowo_time_track.time_entry.access_check` may now be asked about action `view`: through the new port,
  and when `TimeEntryBillableService::changeById()` refuses (it then asks whether the actor may see the entry). Give
  every listener a default branch for actions it does not know, and a listener that grants only `edit` should also
  decide `view` (otherwise the actor it grants `edit` gets `not_found` from `changeById()` refusals). Prefer the ids-only
  `nowo_time_track.time_entry.id_access_check` (`TimeEntryIdAccessCheckEvent`) for new listeners: it carries no entity
  and no user object.
- Deprecated object ports and `TimeEntryAccessCheckEvent` listeners may receive an internal `UserInterface` that
  carries only an id and role names. Resolve it by `getId()` only (never by identifier or login) and answer `[]` /
  `false` for a class you do not know. Build role-carrying references from current data at check time.
- `TimeEntryBillableService::changeById()` answers `not_found` (instead of `read_only` / `anonymised` / `forbidden`) when
  the actor may not see the entry; a look-alike entry id is unknown.

## To 1.36.0

From **1.35.0**:

```bash
composer update nowo-tech/time-track-bundle
```

From **1.35.0**:

```bash
composer update nowo-tech/time-track-bundle
```

**Schema migration required (every host)**, even with the new option off: `task_id` becomes nullable on
`time_track_entries` and `time_track_active_timers`, and the running timers get `description` and `scope_key`. No row
is rewritten. Run `doctrine:migrations:diff`, or apply the reference SQL of your platform in `docs/sql/1.36.0/`
(replace `users` with your user table on SQLite, and the foreign key name if yours differs; the demo ships the MySQL one
as `demo/symfony8/migrations/Version20261121000000.php`). On a large MySQL table the `ALTER` rebuilds the table: plan
the window. The rollback refuses while a running timer or an entry has no task: it never deletes tracked time.
The new `time_track_active_timers.scope_key` gets the exact (binary, NO PAD) collation of the other `scope_key` columns
(as in 1.24.1): `utf8mb4_0900_bin` in the MySQL script; use `utf8mb4_nopad_bin` on MariaDB and `utf8mb4_bin` on MySQL
before 8.0.17.

<details><summary>MySQL 8 / MariaDB 10.6+ (docs/sql/1.36.0/mysql-up.sql)</summary>

```sql
-- TimeTrackBundle 1.36.0, MySQL 8 / MariaDB 10.6+ (default table prefix). Entries and running timers without a task (entries.allow_without_task): task_id becomes nullable, and running timers get description and scope_key. No row is rewritten. Each statement is one atomic change.
ALTER TABLE time_track_active_timers ADD description LONGTEXT DEFAULT NULL, ADD scope_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NULL DEFAULT NULL, CHANGE task_id task_id VARCHAR(36) DEFAULT NULL;
ALTER TABLE time_track_entries CHANGE task_id task_id VARCHAR(36) DEFAULT NULL;
```

Rollback (`mysql-down.sql`):

```sql
-- Rollback to 1.35 (MySQL 8 / MariaDB 10.6+). While an entry has no task the first ALTER is refused and changes nothing, and while a running timer has none the second one is (the entries then are back to 1.35, which is safe; apply the up script again to resume): a rollback never deletes tracked time. Decide about those rows first (stop the timers, give the entries a task). Strict mode is forced because without it NOT NULL would turn a missing task into ''. The free text of running timers without a task goes with the description column.
SET @time_track_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_ALL_TABLES');
ALTER TABLE time_track_entries CHANGE task_id task_id VARCHAR(36) NOT NULL;
ALTER TABLE time_track_active_timers DROP description, DROP scope_key, CHANGE task_id task_id VARCHAR(36) NOT NULL;
SET SESSION sql_mode = @time_track_sql_mode;
```

</details>

<details><summary>PostgreSQL 13+ (docs/sql/1.36.0/postgresql-up.sql)</summary>

```sql
-- TimeTrackBundle 1.36.0, PostgreSQL 13+ (default table prefix). Entries and running timers without a task (entries.allow_without_task): task_id becomes nullable, and running timers get description and scope_key. No row is rewritten. One transaction. A runner other than psql skips the backslash line and stops at the first error.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_active_timers ADD description TEXT DEFAULT NULL;
ALTER TABLE time_track_active_timers ADD scope_key VARCHAR(64) DEFAULT NULL;
ALTER TABLE time_track_active_timers ALTER task_id DROP NOT NULL;
ALTER TABLE time_track_entries ALTER task_id DROP NOT NULL;
COMMIT;
```

Rollback (`postgresql-down.sql`):

```sql
-- Rollback to 1.35 (PostgreSQL 13+). One transaction: while a running timer or an entry has no task SET NOT NULL fails and nothing changes, a rollback never deletes tracked time. Decide about those rows first (stop the timers, give the entries a task). The free text of running timers without a task goes with the description column. A runner other than psql skips the backslash line and stops at the first error.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_active_timers ALTER task_id SET NOT NULL;
ALTER TABLE time_track_active_timers DROP description;
ALTER TABLE time_track_active_timers DROP scope_key;
ALTER TABLE time_track_entries ALTER task_id SET NOT NULL;
COMMIT;
```

</details>

<details><summary>SQLite 3.35+ (docs/sql/1.36.0/sqlite-up.sql)</summary>

```sql
-- TimeTrackBundle 1.36.0, SQLite 3.35+ (default table prefix; replace `users` with your user table). Entries and running timers without a task (entries.allow_without_task): task_id becomes nullable, and running timers get description and scope_key. SQLite cannot change a column: both tables are rebuilt, with foreign keys off so the rebuild touches no other table. No row is rewritten. Run it with the sqlite3 CLI, outside a transaction; any other runner skips the dot line and stops at the first error.
.bail on
PRAGMA foreign_keys = OFF;
BEGIN;
CREATE TABLE time_track_active_timers_new (id VARCHAR(36) NOT NULL, started_at DATETIME NOT NULL, last_heartbeat_at DATETIME NOT NULL, description CLOB DEFAULT NULL, scope_key VARCHAR(64) DEFAULT NULL, task_id VARCHAR(36) DEFAULT NULL, task_title_snapshot VARCHAR(255) NOT NULL, board_id_snapshot VARCHAR(36) DEFAULT NULL, client_type VARCHAR(16) NOT NULL, metadata CLOB DEFAULT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_243D7466A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
INSERT INTO time_track_active_timers_new (id, started_at, last_heartbeat_at, task_id, task_title_snapshot, board_id_snapshot, client_type, metadata, user_id) SELECT id, started_at, last_heartbeat_at, task_id, task_title_snapshot, board_id_snapshot, client_type, metadata, user_id FROM time_track_active_timers;
DROP TABLE time_track_active_timers;
ALTER TABLE time_track_active_timers_new RENAME TO time_track_active_timers;
CREATE UNIQUE INDEX time_track_active_timers_user_unique ON time_track_active_timers (user_id);
CREATE TABLE time_track_entries_new (id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, external_source VARCHAR(64) DEFAULT NULL, external_id VARCHAR(128) DEFAULT NULL, billable BOOLEAN DEFAULT NULL, description CLOB DEFAULT NULL, scope_key VARCHAR(64) DEFAULT NULL, person_name_snapshot VARCHAR(255) DEFAULT NULL, person_ref VARCHAR(69) DEFAULT NULL, anonymised_at DATETIME DEFAULT NULL, channel VARCHAR(16) DEFAULT NULL, service_account BOOLEAN DEFAULT 0 NOT NULL, task_id VARCHAR(36) DEFAULT NULL, task_title_snapshot VARCHAR(255) NOT NULL, board_id_snapshot VARCHAR(36) DEFAULT NULL, started_at DATETIME NOT NULL, ended_at DATETIME NOT NULL, duration_seconds INTEGER NOT NULL, source VARCHAR(16) NOT NULL, metadata CLOB DEFAULT NULL, user_id INTEGER DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_7CB77957A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);
INSERT INTO time_track_entries_new (id, created_at, external_source, external_id, billable, description, scope_key, person_name_snapshot, person_ref, anonymised_at, channel, service_account, task_id, task_title_snapshot, board_id_snapshot, started_at, ended_at, duration_seconds, source, metadata, user_id) SELECT id, created_at, external_source, external_id, billable, description, scope_key, person_name_snapshot, person_ref, anonymised_at, channel, service_account, task_id, task_title_snapshot, board_id_snapshot, started_at, ended_at, duration_seconds, source, metadata, user_id FROM time_track_entries;
DROP TABLE time_track_entries;
ALTER TABLE time_track_entries_new RENAME TO time_track_entries;
CREATE INDEX time_track_entries_user_idx ON time_track_entries (user_id);
CREATE INDEX time_track_entries_task_idx ON time_track_entries (task_id);
CREATE INDEX time_track_entries_started_idx ON time_track_entries (started_at);
CREATE INDEX time_track_entries_ended_idx ON time_track_entries (ended_at, id);
CREATE INDEX idx_time_track_entries_source ON time_track_entries (source);
CREATE INDEX idx_time_track_entries_user_scope_started ON time_track_entries (user_id, scope_key, started_at);
CREATE INDEX idx_time_track_entries_person_ref ON time_track_entries (person_ref);
CREATE INDEX idx_time_track_entries_origin ON time_track_entries (service_account, channel, started_at);
CREATE UNIQUE INDEX uniq_time_track_entries_external ON time_track_entries (external_source, external_id);
COMMIT;
PRAGMA foreign_keys = ON;
```

Rollback (`sqlite-down.sql`):

```sql
-- Rollback to 1.35 (SQLite 3.35+). While a running timer or an entry has no task the INSERT fails and the transaction ends with nothing changed: a rollback never deletes tracked time. Decide about those rows first (stop the timers, give the entries a task). The free text of running timers without a task goes with the description column.
.bail on
PRAGMA foreign_keys = OFF;
BEGIN;
CREATE TABLE time_track_active_timers_old (id VARCHAR(36) NOT NULL, started_at DATETIME NOT NULL, last_heartbeat_at DATETIME NOT NULL, task_id VARCHAR(36) NOT NULL, task_title_snapshot VARCHAR(255) NOT NULL, board_id_snapshot VARCHAR(36) DEFAULT NULL, client_type VARCHAR(16) NOT NULL, metadata CLOB DEFAULT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_243D7466A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
INSERT INTO time_track_active_timers_old (id, started_at, last_heartbeat_at, task_id, task_title_snapshot, board_id_snapshot, client_type, metadata, user_id) SELECT id, started_at, last_heartbeat_at, task_id, task_title_snapshot, board_id_snapshot, client_type, metadata, user_id FROM time_track_active_timers;
DROP TABLE time_track_active_timers;
ALTER TABLE time_track_active_timers_old RENAME TO time_track_active_timers;
CREATE UNIQUE INDEX time_track_active_timers_user_unique ON time_track_active_timers (user_id);
CREATE TABLE time_track_entries_old (id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, external_source VARCHAR(64) DEFAULT NULL, external_id VARCHAR(128) DEFAULT NULL, billable BOOLEAN DEFAULT NULL, description CLOB DEFAULT NULL, scope_key VARCHAR(64) DEFAULT NULL, person_name_snapshot VARCHAR(255) DEFAULT NULL, person_ref VARCHAR(69) DEFAULT NULL, anonymised_at DATETIME DEFAULT NULL, channel VARCHAR(16) DEFAULT NULL, service_account BOOLEAN DEFAULT 0 NOT NULL, task_id VARCHAR(36) NOT NULL, task_title_snapshot VARCHAR(255) NOT NULL, board_id_snapshot VARCHAR(36) DEFAULT NULL, started_at DATETIME NOT NULL, ended_at DATETIME NOT NULL, duration_seconds INTEGER NOT NULL, source VARCHAR(16) NOT NULL, metadata CLOB DEFAULT NULL, user_id INTEGER DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_7CB77957A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);
INSERT INTO time_track_entries_old (id, created_at, external_source, external_id, billable, description, scope_key, person_name_snapshot, person_ref, anonymised_at, channel, service_account, task_id, task_title_snapshot, board_id_snapshot, started_at, ended_at, duration_seconds, source, metadata, user_id) SELECT id, created_at, external_source, external_id, billable, description, scope_key, person_name_snapshot, person_ref, anonymised_at, channel, service_account, task_id, task_title_snapshot, board_id_snapshot, started_at, ended_at, duration_seconds, source, metadata, user_id FROM time_track_entries;
DROP TABLE time_track_entries;
ALTER TABLE time_track_entries_old RENAME TO time_track_entries;
CREATE INDEX time_track_entries_user_idx ON time_track_entries (user_id);
CREATE INDEX time_track_entries_task_idx ON time_track_entries (task_id);
CREATE INDEX time_track_entries_started_idx ON time_track_entries (started_at);
CREATE INDEX time_track_entries_ended_idx ON time_track_entries (ended_at, id);
CREATE INDEX idx_time_track_entries_source ON time_track_entries (source);
CREATE INDEX idx_time_track_entries_user_scope_started ON time_track_entries (user_id, scope_key, started_at);
CREATE INDEX idx_time_track_entries_person_ref ON time_track_entries (person_ref);
CREATE INDEX idx_time_track_entries_origin ON time_track_entries (service_account, channel, started_at);
CREATE UNIQUE INDEX uniq_time_track_entries_external ON time_track_entries (external_source, external_id);
COMMIT;
PRAGMA foreign_keys = ON;
```

</details>

Nothing else to change: with `entries.allow_without_task: false` (the default) every timer and entry needs a task, as in
1.35. To track time without a task (host application spec 250):

```yaml
nowo_time_track:
  entries:
    allow_without_task: true
```

- Start such timers with `HostTimerApi::startWithoutTask()` or `TimerService::startAt($user, null, …, description:,
  scopeKey:)`, and create such entries with `ManualEntryService::create($user, null, …, description:, scopeKey:)`. Keep
  the returned ids on your side (e.g. a CRM link table): the bundle stores no CRM data.
- A listener of `nowo_time_track.timer.start` is not called for these timers: listen to
  `nowo_time_track.timer.start_without_task` (`TimerStartedWithoutTaskEvent`). Listeners of `timer.stop`,
  `time_entry.created` and `time_entry.access_check` are called for them: check `getTaskId() === null` (or
  `getEntryView()->withoutTask`) before you look a task up. `getTaskId()` on the entity and the views stays a string and
  is `''` for them.
- Multi-tenant hosts (a `timesheets.scope_provider`): anyone but the owner reaches these entries only within their own
  tenant scopes, in listings and in edits, whether the option is on or off: switching it off later refuses new such
  entries and never opens the stored ones across scopes. One without a scope stays its owner's only.
- A host that replaces the entry store and lists other users' entries implements
  `Repository\TasklessScopedTimeEntryRepositoryInterface` to page them in the database; otherwise the listing is
  filtered in memory.
- Host templates that override `reports.html.twig` or the timesheet week grid: show `reports.no_task` when
  `row.hasTask` is false (reports) or `row.withoutTask` is true (week grid).

## To 1.35.0

From **1.34.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Nothing to change: every addition is optional and backwards compatible.

- A host that writes DQL over `TimeEntry`, `ActiveTimer`, `ClientToken`, `DeviceAuthorization` or the monitoring
  entities can move to the read ports (`Query\TimeEntryQueryInterface`, `RunningTimerQueryInterface`,
  `ClientAccessQueryInterface`) and the personal-data port (`PersonalData\TimeTrackPersonalDataInterface`). See USAGE
  "Read ports and personal data (1.35)".
- An erasure flow that deletes `ActiveTimer` rows should stop the timer first and then call `erase()`: the port refuses
  while a timer runs, so the time in progress is saved.
- A host that replaces the client token store and wants `ClientTokenRevoker::revokeAllForUser()` implements
  `Repository\UserClientTokenRepositoryInterface` on it (otherwise that one method throws `LogicException`).

## To 1.34.0

From **1.33.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Nothing to change. New: **`ClientTokenRevoker::revokeById(ClientSessionId|string $sessionId, UserInterface $actor): ClientSessionRevocation`**
ends one client session (one desktop or extension login) by its id — see [USAGE](USAGE.md#host-integration-client-api-19).
If your application deleted `time_track_client_tokens` rows itself (with its own entity manager, or SQL), call it
instead: the 1.33 host-flush probe now names it for a `ClientToken` delete.

- Authorised for the session owner and `security.admin_roles`; a listener of
  `nowo_time_track.client_session.access_check` (`ClientSessionAccessCheckEvent`, action `revoke`) can grant or deny.
- A session the actor may not revoke answers `ClientSessionRevocation::NotFound`, the same as an unknown or already
  revoked id: map it to `404`.
- A store that decorates `ClientTokenRepositoryInterface` keeps working; `revokeById()` uses the new
  `ClientSessionRepositoryInterface` (the Doctrine store implements it). A custom `CredentialClientTokenRepositoryInterface`
  without it makes `revokeById()` throw a `LogicException` (`revokeByCredential()` is unchanged).
- New audit action `session_revoked` on `nowo_time_track.client_api`: an audit store that switches on the action
  values should accept it.
- Called inside a transaction your application opened, `revokeById()` returns `Revoked` and dispatches
  `session_revoked` before your commit: a rollback brings the session back, the audit record stays. Call it after
  your commit when that matters.
- `ValueObject\Uuid::fromString()` (and so `ClientSessionId`) no longer accepts a UUID followed by a newline.

## To 1.33.0

From **1.32.1**:

```bash
composer update nowo-tech/time-track-bundle
```

## To 1.33.0

From **1.32.1**:

```bash
composer update nowo-tech/time-track-bundle nowo-tech/transaction-doctrine
```

Requires `nowo-tech/transaction-doctrine` `^1.9.1`. No schema change and no behaviour change: every notice below is an
`E_USER_DEPRECATED` (`trigger_deprecation()`), collected by your deprecation log or the profiler, and host mode writes
exactly what it wrote in 1.32. Nothing is needed to keep working; the notices list what 2.0 changes for you.
The private_entity_manager, CORS `*` and Tauri notices are raised when the container is built (cache warmup / the
container deprecations log), not per request.

### The private entity manager notice

With `nowo_time_track.database.private_entity_manager` unset or `false` every container build reports:

> Since nowo-tech/time-track-bundle 1.33: nowo_time_track.database.private_entity_manager is false (the 1.x default):
> every TimeTrack write flushes your entity manager "default", including what your application left pending in it.
> 2.0 removes the option: the private entity manager becomes the only mode, and TimeTrack writes never flush, clear or
> close your manager. Opt in now with "nowo_time_track: { database: { private_entity_manager: true } }" once the
> host-flush probe notices ("flushed by NowoTimeTrackBundle", "with its own entity manager", "point at a
> Nowo\TimeTrackBundle") are gone; see UPGRADING "To 1.33.0".

To opt in now (the 2.0 behaviour, available since 1.23.0):

```yaml
nowo_time_track:
    database:
        private_entity_manager: true
```

Read [Private entity manager](#private-entity-manager-databaseprivate_entity_manager) first, and turn it on once the
probe below reports nothing for a full deploy cycle of your test suite and production traffic. With it on, the notice
and the probe are gone (the probe is not even registered).

### Reading the host-flush probe as a migration list

While the shared manager is on, the bundle reports three kinds of notices, each at most once per class (and kind of
write) per request, Messenger message or console command; a FrankenPHP worker with kernel reset off reports every
request afresh. The probe only reads Doctrine's unit of work: it never flushes, clears, closes, resets or detaches
anything, and a deprecation handler that throws never fails a write.

1. **Your changes that a TimeTrack write flushed** (nowo-tech/transaction-doctrine's shared probe, right before each
   TimeTrack flush of your manager: timers, entries, tokens, device codes, timesheets, ledger lines, calendar rows):

   > Your pending changes to App\Entity\Invoice were flushed by NowoTimeTrackBundle; 2.0 no longer does.

   Your code left `App\Entity\Invoice` changes pending and relied (knowingly or not) on a TimeTrack call to write
   them. In 2.0 they stay pending and are lost at the end of the request unless you flush them. Fix: call
   `$entityManager->flush()` yourself where you change them (before or after the TimeTrack call). A row of yours
   persisted inside a TimeTrack event listener is reported the same way.

2. **TimeTrack rows your own manager wrote** (a flush TimeTrack did not run that inserts, updates or deletes them):

   > Since nowo-tech/time-track-bundle 1.33: Your application inserted Nowo\TimeTrackBundle\Entity\TimeEntry rows with
   > its own entity manager, outside a TimeTrack write. In 2.0 TimeTrack reads and writes its rows only through its
   > private entity manager, and the instances its services return are not in yours: create entries with
   > Nowo\TimeTrackBundle\Service\ManualEntryService::create() (or
   > Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter::upsert() for rows of an external source) (then set
   > "nowo_time_track.database.private_entity_manager: true").

   In 2.0 a change you make to an entry, timer or token that a TimeTrack service returned is no longer written by your
   flush (the instance belongs to TimeTrack's manager): it is silently lost. The notice names the class, the kind of
   write and, where the bundle has one, what to use instead:

   | Class and write | Use instead |
   |---|---|
   | `TimeEntry` insert | `ManualEntryService::create()`; `ImportedTimeEntryWriter::upsert()` for rows of an external source |
   | `TimeEntry` update | `TimeEntryBillableService::changeById()` (billable flag); `TimeEntryRepositoryInterface::save()` with an entry loaded through TimeTrack |
   | `TimeEntry` delete | `ImportedTimeEntryDeleter::delete()` / `ImportedTimeEntryWriter::remove()`; `FormerPersonTimeEntries::release()` for a person |
   | `ActiveTimer` insert / update / delete | `TimerService` (`start()`, `switchTo()`, `keepAlive()`, `resolveIdle()`, `stop()`) |
   | `ClientToken` delete | `ClientTokenRevoker::revokeById()` for one session (since 1.34.0); `ClientTokenRevoker::revokeByCredential()` for every session of a credential |
   | `DeviceAuthorization` update | `DeviceAuthorizationService` (`approve()`, `deny()`) |
   | `Timesheet` update, `TimesheetEvent` insert | `TimesheetService` (`submit()`, `withdraw()`, `approve()`, `reject()`, `reopen()`) |
   | `BalanceLedgerLine` insert | `BalanceLedger::add()` |
   | `CalendarConnection`, `CalendarRule`, `CalendarSuggestion` | `CalendarConnectionService`, `CalendarRuleService`, `CalendarSuggestionService` |
   | anything else | no operation yet: write through TimeTrack's services and repositories with rows loaded through them, and pass ids, not your instances |

   A flush that deletes one of your users (`user_class`) is not inspected for TimeTrack row updates: the bundle settles
   that user's loaded entries in it itself.

3. **Your rows that point at a TimeTrack instance** (the same flush inserts an entity of yours, or changes one of its
   to-one associations, that references a TimeTrack row):

   > Since nowo-tech/time-track-bundle 1.33: Your application inserted App\Entity\TimerAutoStop rows that point at a
   > Nowo\TimeTrackBundle\Entity\TimeEntry instance ("entry"). In 2.0 the Nowo\TimeTrackBundle\Entity\TimeEntry
   > instances TimeTrack's services return belong to its private entity manager, which yours does not know (it would
   > try to insert them): reference the row by id with your manager instead
   > ("getReference(Nowo\TimeTrackBundle\Entity\TimeEntry::class, $id)"), then set
   > "nowo_time_track.database.private_entity_manager: true".

   Fix: `new TimerAutoStop($user, $entityManager->getReference(TimeEntry::class, $entry->getId()), …)`. An instance you
   loaded with your own manager stays valid in 2.0; the notice cannot tell the two apart, so check where it comes from.

Collect the notices from your deprecation log (`var/log/*.log` with the `php` channel, the profiler's "Deprecations"
tab, or your test suite's deprecation report) and treat each distinct message as one item to migrate. When none is
left, turn the private manager on.

### Other notices of what 2.0 removes

- **Port interfaces:** a service of yours that implements one of the deprecated port interfaces is reported once per
  container build ("The service "app.x" (App\X) implements the deprecated ..., which 2.0 removes: implement ...
  instead and keep it configured as ..."); see [Framework-free host ports](#framework-free-host-ports-optional-until-20).
  A profile provider on a deprecated extra (locale, days off, privacy) and a custom time entry store on
  `ImportedTimeEntryRepositoryInterface` / `FilteredImportedTimeEntryRepositoryInterface` /
  `EntryOwnersRepositoryInterface` are reported too. A service built by a factory is reported when it is created.
- **Event and result members:** `getUser()` / `getViewer()` of `TimerStartEvent`, `TimerStopEvent`,
  `IdleResolvedEvent`, `TimeEntryAccessCheckEvent`, `TaskEffortAccessCheckEvent`, `TimesheetAccessCheckEvent`,
  `TimeEntryListQueryEvent`, and `ClientAuthResult::getUser()`, report a notice when called; read `userRef()` /
  `viewerRef()` (or `getUserId()` / `getViewerId()`).
- **`RecoveringFlusher::resetIfClosed()`** reports a notice: drop the call.
- **Client API:** each `POST heartbeat` and each `GET entries` with `userId` reports a notice (update the client; the
  1.9+ extension and desktop agent no longer send either). With the client API on, `"*"` in
  `clients.cors_allowed_origins` and `client_api.allow_tauri_webview_origins` unset or `true` report one notice per
  container build; set `client_api.allow_tauri_webview_origins: false` and list exact origins in
  `client_api.allowed_origins`.
- **Templates:** a template that extends `@NowoTimeTrackBundle/layout.html.twig` (`{% extends nowo_time_track_layout %}`
  with the 1.x default) reports a Twig deprecation; extend `nowo_ui_layout.admin` or your own layout.

## To 1.32.1

From **1.32.0**:

```bash
composer update nowo-tech/time-track-bundle
```

## To 1.32.0

From **1.31.0**:

```bash
composer update nowo-tech/time-track-bundle
```

## To 1.31.0

From **1.30.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Minor release (planned 1.31.0), REQ-RUNTIME-003. Raise `nowo-tech/transaction-doctrine` to `^1.5` (the bundle requires it).

- **Conflict codes (additive).** A lock-conflict answer of the client API now has a third key,
  `{"error": "unavailable", "message": "…", "code": "CONFLICT_001" | "CONFLICT_002"}`. `error`, `message`, the status
  and `Retry-After` are unchanged: `CONFLICT_001` (nothing committed) retries after `Retry-After`; `CONFLICT_002` (part
  committed, no `Retry-After`) must read again before repeating. The HTML pages' `HttpException` has the header
  `X-Conflict-Code`. A client that ignores unknown keys needs no change.
- **A unique violation is not a 409 any more.** Up to 1.30.0 `StorageFailureSubscriber` answered any
  `UniqueConstraintViolationException` in the chain as `{"error": "conflict"}` (409). It no longer touches it: the
  bundle resolves its own "only one" races (running timer, period row, imports, acknowledgements, upload intents) or
  answers a domain result with its own key (`timer_running`, `invalid_transition`, `duplicate`, the timesheet and ledger
  `conflict`). A violation caused by your code or your listeners reaches your error handling (500). If you relied on the
  409, catch the exception where you cause it, or add your own `kernel.exception` listener for your routes.
- **503 stays available.** `nowo_transaction_doctrine.conflict_response.status: 503` still switches every conflict
  answer back to 503 (the codes stay).
- **Imports take owner locks with timesheets on.** An import of users now holds each owner's write lock (in id order)
  while it plans and writes, so it waits for a submit or approval of the same owner (and the other way round); a long
  import batch of one owner holds that owner's other writes for its duration (keep batches small, at most 500 rows).
- No schema change.

## To 1.30.0

From **1.29.0**:

```bash
composer update nowo-tech/time-track-bundle
```

From **1.29.0**:

```bash
composer update nowo-tech/time-track-bundle nowo-tech/transaction-doctrine
```

**409 (was 503).** A transient storage failure on a TimeTrack route (deadlock, lock wait timeout, `TransientStorageFailure`)
now answers **409 Conflict + `Retry-After`**, the status of the shared `ConflictResponsePolicy` of
nowo-tech/transaction-doctrine 1.3 (required `^1.3`). JSON field names, CORS headers and the unique-key 409
(`{"error": "conflict"}`) are unchanged. `nowo_transaction_doctrine.conflict_response.status: 503` keeps the old status:

```yaml
# config/packages/nowo_transaction_doctrine.yaml
nowo_transaction_doctrine:
    conflict_response:
        status: 503   # 409 (default) or 503
        retry_after: 1
```

- **Hosts that never register `Nowo\TransactionDoctrine\Symfony\NowoTransactionDoctrineBundle` move to 409 too** (the
  bundle falls back to `new ConflictResponsePolicy()`: 409, 1 s). The only way back to 503 is to register that bundle in
  `config/bundles.php` and set `conflict_response.status: 503`.
- Clients that retry on 503 + `Retry-After` must also retry on 409 + `Retry-After`.
- A write that already committed part of its work (`ConcurrencyConflict` with `committed: true`, commit detection of
  the transaction-doctrine bundle) is answered with the same status but **without** `Retry-After`, as a reload prompt
  (`message`: "Part of your change may have been saved. Reload before trying again."): never retry it blindly.
- HTML pages (manage UI, device verification) now throw `HttpException(409|503)` with the storage error as previous,
  instead of `ServiceUnavailableHttpException`; match on the status, not the class, in a custom error page.
- Optional `client_api.routes.include` (default `[]` = all routes): publish only the listed client routes, on both the unversioned and the v1 paths. Nothing changes unless you set it. A list that leaves out a route another listed route needs (`login` without `logout`, and so on; see [CLIENT-API](CLIENT-API.md#publishing-only-some-routes-client_apiroutesinclude-130)) fails the container build.
- New `StorageFailureConflictFormatter` (tag `nowo_transaction_doctrine.conflict_response_formatter`): if you list
  TimeTrack routes in `nowo_transaction_doctrine.controller_routes`, the responder's answer for them now uses the client
  API's shape (`{"error": "unavailable", "message": …}`, CORS) instead of `{"error": "concurrency_conflict"}`.

## To 1.29.0

From **1.28.0**:

```bash
composer update nowo-tech/time-track-bundle
```

From **1.28.0**:

```bash
composer update nowo-tech/time-track-bundle
```

**Versioned client API (REQ-API-001).** Every client API route is now also served under `/api/time-track/v1/…`
(named `nowo_time_track_api_v1_<key>`). Your unversioned paths and route names (`clients.routes.*`) are unchanged and
stay as **permanent** aliases, because installed desktop and extension clients call them; keep generating URLs from the
names you use. Notes:

- The v1 path is `<route_prefix><client_api.prefix>/time-track/v1/<suffix>`; `client_api.prefix` defaults to `/api`.
  The per-route `clients.routes.*.path` options move only the unversioned routes.
- A `clients.routes.*` name or path that equals a v1 route's name or path (with a common method) now fails the
  container build.
- If you route the API by hand (the host application `config/routes.yaml`), keep those routes and add the v1 ones, or replace them
  with the import `type: nowo_time_track_api` (both versions of every client route, no manage pages).
- Do not move the clients yet: time-track-desktop and time-track-extension keep calling the unversioned paths.

**Hosts must check** every rule that names the API paths, because the v1 paths are new URLs. The bundle's own Bearer
check, scopes, rate limits and CORS apply to v1 unchanged; your host rules may not:

- the **firewall** `pattern` of your stateless API firewall. `^/api/time-track/` covers both versions; a pattern that
  excludes v1 (`^/api/time-track/(?!v1)`) or lists exact paths sends v1 to another firewall. With `ROLE_USER` in
  `access_control` that fails closed (v1 answers the firewall's `401`, the clients see an error), never open;
- **`access_control`** entries for these paths: IP allow-lists, `requires_channel: https`, roles;
- reverse **proxy / WAF** rules: rate limits, CORS headers added at the proxy, body size limits, logging and
  log redaction of the `Authorization` header;
- **custom legacy paths** (`clients.routes.*.path`): the v1 routes do not follow them, they live under
  `%nowo_time_track.client_api.v1_path_prefix%` (default `/api/time-track/v1`). Write such rules as
  `^%nowo_time_track.client_api.v1_path_prefix%/` next to your legacy pattern.

**Secure default: `client_api.user_checker` (the host application C5).** Every Bearer token use, every password login and every
device-token exchange now runs the user checker of your firewall (`security.user_checker.main`, else the first firewall
with security) with `checkPreAuth()` and `checkPostAuth()`. A refused account gets `401 invalid_token` on token use
(and the token is deleted, so the client signs in again after the account is re-enabled), `401 invalid_credentials` at
login and `400 access_denied` at the device exchange.

**It only refuses what your checker refuses.** Symfony's default firewall checker (`security.user_checker`,
`InMemoryUserChecker`) refuses **nobody** except in-memory users: if your `main` firewall has no `user_checker`, the
account check is on but does nothing. The container build then logs `nowo_time_track.client_api.user_checker is on but
refuses nobody` (`var/cache/<env>/*Compiler.log`) and `%nowo_time_track.client_api.user_checker.effective%` is false.
Check what you get:

```bash
bin/console debug:container security.user_checker.main     # must be YOUR checker, not InMemoryUserChecker
bin/console debug:container --parameter=nowo_time_track.client_api.user_checker.effective
```

and set `client_api.user_checker.required: true` to make the build fail instead. A host that already decorates
`ClientTokenRepositoryInterface` to drop tokens of inactive accounts (the host application `ActiveAccountClientTokens`) must keep
that decorator until `debug:container` shows that `security.user_checker.main` (or the `service` you configure here) is
its own checker and `effective` is true; only then is the decorator redundant.

If your checker refuses users that should keep using the client API, point the bundle at another checker, keep the
tokens, or turn it off:

```yaml
nowo_time_track:
    client_api:
        user_checker: false                     # 1.28 behaviour: no account check
        # user_checker: App\Security\ApiUserChecker   # another checker service
        # user_checker: { firewall: api }          # the checker of another firewall
        # user_checker: { revoke_tokens: false }   # refuse, but keep the token for when the account is re-enabled
        # user_checker: { required: true }         # fail the build when the checker refuses nobody
```

The checker receives the token's user as stored by the bundle (your `user_class` entity, refreshed from the database).
A DDD host whose checker only handles its firewall wrapper class (`accepted_user_classes`) gets a silent pass: point
`service` at a checker that understands the entity.

## To 1.28.0

From **1.27.0**:

```bash
composer update nowo-tech/time-track-bundle
```

**Attribute routes (REQ-SF-004), no action needed.** The routes moved from PHP code in
`TimeTrackRouteLoader` to `#[Route]` attributes on the controllers. Keep your import as it is:

```yaml
# config/routes/nowo_time_track.yaml (unchanged)
nowo_time_track:
    resource: .
    type: nowo_time_track
```

The loader still applies `route_prefix`, `routes.*`, `clients.routes.*` and the feature switches, and the route
collection is the 1.27 one (names, paths, methods, requirements, defaults, order). Notes:

- Do **not** replace the import with `resource: '@TimeTrackBundle/src/Controller/'` / `type: attribute` (or
  `routing.controllers`): the attributes hold the default paths and names only, so that skips `route_prefix`, your
  configured names and paths and the feature switches (the client API and device flow routes would always exist).
- The controller services are no longer autoconfigured. If you decorate or extend a bundle controller and relied on
  autoconfiguration of that bundle definition, tag your own service explicitly.
- Routes you declare yourself for single controller actions (`controller: Nowo\TimeTrackBundle\Controller\...::action`)
  keep working: `_controller` values are unchanged.

## To 1.27.0

From **1.26.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Load readiness (host application spec 239), no configuration change. Read [HIGH-LOAD.md](HIGH-LOAD.md).

- **New dependencies**: nowo-tech/transaction-contract `^1.0`, nowo-tech/transaction-doctrine `^1.1`; doctrine/dbal is now
  a direct requirement, `^3.8.2 || ^4` (what ORM 3 already allowed). On DBAL 3 enable `use_savepoints: true` so a bundle
  failure inside your own transaction rolls back to its savepoint only.
- **Your entity manager is never reset in the middle of a request** (default, shared mode). Up to 1.26 a failed TimeTrack
  flush (a lost timer start, a raced import, a ledger conflict) reset your manager through the registry: every entity you
  had loaded was detached and its later changes were silently not written. Now a failed unit detaches only the TimeTrack
  rows it touched; a failed flush leaves the manager closed until the end of the request (your next flush throws
  `EntityManagerClosed`), and the bundle replaces it at the next request / message / command boundary. If your code
  catches a TimeTrack exception and goes on writing in the same request, check `isOpen()` first. With
  `database.private_entity_manager: true` nothing of this concerns your manager (recommended under load). When a flush
  inside a failed TimeTrack unit had written rows of yours (a host port or listener persisted them during the unit), the
  manager is closed too, since the rollback undid them (audit QO-M1). Long console commands (`nowo:time-track:timesheets:auto-lock`,
  `nowo:time-track:calendar:sync`) stop at the next write after such a failure; run them with the private manager to go on.
- **Idempotency of `POST entries`**: a stored `201` is replayed for the whole 24 h as before (also after the entry was
  deleted); it is stored inside the transaction as pending and confirmed after the commit.
- **503 / 409 on the bundle's routes**: a deadlock or lock wait timeout answers `503` with `Retry-After` (it was a 500),
  a unique conflict `409`. Your clients already retry a 503 (desktop agent, extension); your own controllers that call
  bundle services receive `Nowo\TransactionContract\TransientStorageFailure`. Inside a transaction of yours, retry the
  whole transaction after clearing or resetting your entity manager (a MySQL deadlock rolls back all of it, also the
  pending work the bundle flushed before its unit).
- **Lock order**: timer stops, notes, timesheet transitions and first views, ledger lines and screenshot intents now take
  the account's user row lock (`SELECT … FOR UPDATE` on your users table, or on `<prefix>_host_users` with
  `user_mapping: id`) before their own rows, as starts and manual entries already did. A transaction of yours that locks
  a user row and then calls a bundle writer keeps working (same order); one that locks a TimeTrack row first and then the
  user row may now deadlock: lock the user first.
- **Timesheet decisions**: a decision on a timesheet another request decided meanwhile answers `invalid_transition` (the
  row is re-read under its lock), where it could answer `conflict` before.
- **Device approval**: `DeviceAuthorizationService::approve()` / `deny()` throw `DeviceAuthorizationNotPendingException`
  when the request was decided, exchanged or expired meanwhile (the bundle's page shows "expired"); nothing is issued.
- **Rows written through DBAL**: a new running timer, a period's timesheet row, acknowledgements, upload intents and
  imported entries are inserted through DBAL in a savepoint (then managed), so Doctrine's `prePersist` / `postPersist` /
  `onFlush` no longer see those inserts. If a listener of yours relied on them, listen to the bundle's events
  (`TIMER_START`, `TIME_ENTRY_IMPORTED`, `TIMESHEET_*`) instead.
- `ConditionalActiveTimerRepositoryInterface::removeIfPresent()`: a store may pass the timer read under its lock to
  `$onRemoved` (the bundle's does); a store that passes nothing keeps working.
- `RecoveringFlusher::resetIfClosed()` is deprecated and does nothing (removed in 2.0).
- No schema change: the identifier columns keep the binary NO PAD collations of 1.24.1.

## To 1.26.0

From **1.25.0**:

```bash
composer update nowo-tech/time-track-bundle
```

<!-- Release checklist: the chore(release) commit renames this heading to `## To 1.26.0` and adds its TOC entry;
     CONFIGURATION links to `UPGRADING.md#to-1260` until then. -->

Target **1.26.0** (minor), from **1.25.0**: `composer update nowo-tech/time-track-bundle`.

**Nothing changes until you configure monitoring.** Without `client_api.monitoring.policy_source` every default and
every answer is the 1.25 one: `GET me` keeps `features.monitoring: false` and has no `monitoring` key, and the new
monitoring routes answer 404. The new scope `monitoring:write` is never part of the default grant.

**Schema migration required (every host).** Two new tables, always mapped (like the 1.14 calendar tables) and empty
while monitoring is off: `time_track_monitoring_acknowledgements` (the default acknowledgement store) and
`time_track_monitoring_upload_intents` (one-shot upload URLs; never the image). No existing table changes and no row is
written. Run `doctrine:migrations:diff`, or apply the reference SQL of your platform in `docs/sql/1.26.0/` (replace
`users` and `INT` with your user table and primary-key type); the demo ships the MySQL one as
`demo/symfony8/migrations/Version20261114000000.php`. Rollback: the `*-down.sql` files drop both tables (keep a copy of
the acknowledgements first if your organisation needs them as evidence).

<details><summary>MySQL 8 / MariaDB 10.6+ (docs/sql/1.26.0/mysql-up.sql)</summary>

```sql
CREATE TABLE time_track_monitoring_acknowledgements (id VARCHAR(36) NOT NULL, acknowledged_at DATETIME NOT NULL, policy_version INT NOT NULL, client_type VARCHAR(16) NOT NULL, notice_sha256 CHAR(64) NOT NULL, user_id INT NOT NULL, UNIQUE INDEX uniq_time_track_monitoring_ack_version (user_id, policy_version), INDEX IDX_18089BE9A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
CREATE TABLE time_track_monitoring_upload_intents (id VARCHAR(36) NOT NULL, status VARCHAR(16) NOT NULL, signed_until DATETIME DEFAULT NULL, screenshot_id VARCHAR(64) DEFAULT NULL, slot DATETIME NOT NULL, taken_at DATETIME NOT NULL, created_at DATETIME NOT NULL, idempotency_hash CHAR(64) NOT NULL, body_hash CHAR(64) NOT NULL, entry_id VARCHAR(36) NOT NULL, policy_version INT NOT NULL, blurred TINYINT(1) NOT NULL, mime VARCHAR(16) NOT NULL, bytes INT NOT NULL, width INT NOT NULL, height INT NOT NULL, sha256 CHAR(64) NOT NULL, user_id INT NOT NULL, INDEX idx_time_track_monitoring_intent_slot (user_id, slot), INDEX idx_time_track_monitoring_intent_created (created_at), UNIQUE INDEX uniq_time_track_monitoring_intent_key (user_id, idempotency_hash), INDEX IDX_59FDD04DA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
ALTER TABLE time_track_monitoring_acknowledgements ADD CONSTRAINT FK_18089BE9A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
ALTER TABLE time_track_monitoring_upload_intents ADD CONSTRAINT FK_59FDD04DA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
```

</details>

<details><summary>PostgreSQL 13+ (docs/sql/1.26.0/postgresql-up.sql)</summary>

```sql
CREATE TABLE time_track_monitoring_acknowledgements (id VARCHAR(36) NOT NULL, acknowledged_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, policy_version INT NOT NULL, client_type VARCHAR(16) NOT NULL, notice_sha256 CHAR(64) NOT NULL, user_id INT NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX uniq_time_track_monitoring_ack_version ON time_track_monitoring_acknowledgements (user_id, policy_version);
CREATE INDEX IDX_18089BE9A76ED395 ON time_track_monitoring_acknowledgements (user_id);
CREATE TABLE time_track_monitoring_upload_intents (id VARCHAR(36) NOT NULL, status VARCHAR(16) NOT NULL, signed_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, screenshot_id VARCHAR(64) DEFAULT NULL, slot TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, taken_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, idempotency_hash CHAR(64) NOT NULL, body_hash CHAR(64) NOT NULL, entry_id VARCHAR(36) NOT NULL, policy_version INT NOT NULL, blurred BOOLEAN NOT NULL, mime VARCHAR(16) NOT NULL, bytes INT NOT NULL, width INT NOT NULL, height INT NOT NULL, sha256 CHAR(64) NOT NULL, user_id INT NOT NULL, PRIMARY KEY (id));
CREATE INDEX idx_time_track_monitoring_intent_slot ON time_track_monitoring_upload_intents (user_id, slot);
CREATE INDEX idx_time_track_monitoring_intent_created ON time_track_monitoring_upload_intents (created_at);
CREATE UNIQUE INDEX uniq_time_track_monitoring_intent_key ON time_track_monitoring_upload_intents (user_id, idempotency_hash);
CREATE INDEX IDX_59FDD04DA76ED395 ON time_track_monitoring_upload_intents (user_id);
ALTER TABLE time_track_monitoring_acknowledgements ADD CONSTRAINT FK_18089BE9A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE time_track_monitoring_upload_intents ADD CONSTRAINT FK_59FDD04DA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE;
```

</details>

<details><summary>SQLite 3.35+ (docs/sql/1.26.0/sqlite-up.sql)</summary>

```sql
CREATE TABLE time_track_monitoring_acknowledgements (id VARCHAR(36) NOT NULL, acknowledged_at DATETIME NOT NULL, policy_version INTEGER NOT NULL, client_type VARCHAR(16) NOT NULL, notice_sha256 CHAR(64) NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_18089BE9A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE UNIQUE INDEX uniq_time_track_monitoring_ack_version ON time_track_monitoring_acknowledgements (user_id, policy_version);
CREATE INDEX IDX_18089BE9A76ED395 ON time_track_monitoring_acknowledgements (user_id);
CREATE TABLE time_track_monitoring_upload_intents (id VARCHAR(36) NOT NULL, status VARCHAR(16) NOT NULL, signed_until DATETIME DEFAULT NULL, screenshot_id VARCHAR(64) DEFAULT NULL, slot DATETIME NOT NULL, taken_at DATETIME NOT NULL, created_at DATETIME NOT NULL, idempotency_hash CHAR(64) NOT NULL, body_hash CHAR(64) NOT NULL, entry_id VARCHAR(36) NOT NULL, policy_version INTEGER NOT NULL, blurred BOOLEAN NOT NULL, mime VARCHAR(16) NOT NULL, bytes INTEGER NOT NULL, width INTEGER NOT NULL, height INTEGER NOT NULL, sha256 CHAR(64) NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_59FDD04DA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE INDEX idx_time_track_monitoring_intent_slot ON time_track_monitoring_upload_intents (user_id, slot);
CREATE INDEX idx_time_track_monitoring_intent_created ON time_track_monitoring_upload_intents (created_at);
CREATE UNIQUE INDEX uniq_time_track_monitoring_intent_key ON time_track_monitoring_upload_intents (user_id, idempotency_hash);
CREATE INDEX IDX_59FDD04DA76ED395 ON time_track_monitoring_upload_intents (user_id);
```

</details>

To turn monitoring on (only once your organisation has recorded its DPIA and its notice; see
[USAGE](USAGE.md#activity-monitoring-ports-126) and [CONFIGURATION](CONFIGURATION.md#activity-monitoring-126)):

- Implement `Monitoring\MonitoringPolicySourceInterface` and `Monitoring\MonitoringEvidenceStoreInterface` and set
  `client_api.monitoring.policy_source` / `evidence_store`. Acknowledgements go to the bundle's table unless you alias
  `MonitoringAcknowledgementStoreInterface` (DDD hosts); your web acknowledgement page must write to the same store.
- Let the device flow ask for `monitoring:write` (existing desktop tokens need one re-consent).
- The signed upload URLs are absolute, generated from the `monitoring_upload` route: make sure the generated host is
  the public one (`framework.trusted_hosts`, `trusted_proxies`). The default signer uses `kernel.secret` unless you set
  `client_api.monitoring.signing_key`.
- Re-encode the screenshots with a pixel limit in your evidence store: the bundle checks the header only.
- Set `client_api.monitoring.upload_base_url` to your public `https://` origin (recommended), e.g.
  `'%env(DEFAULT_URI)%'`. The activity budget uses `client_api.rate_limit.cache_pool`: share it across nodes (Redis).
- Keep your evidence store unique on **(user, slot)**, whatever the entry id; throw
  `Monitoring\MonitoringEvidenceRejectedException` to refuse evidence for good (`422 evidence_rejected`); listen to
  `TimeTrackEvents::MONITORING_SPAN_DISCARDED` (asynchronously, through Messenger) to delete the evidence of discarded
  idle time and backdated stops.
- `ClientScope::all()` now includes `monitoring:write`: if you grant `all()` anywhere (an authenticator, a device-flow
  allow-list), you would grant monitoring too. Grant explicit lists. A password login never grants it anyway.
- **Additive output** for hosts that consume `ClientApiEvent`: three new actions (`monitoring_acknowledged`,
  `monitoring_uploaded`, `monitoring_refused`). `ClientApiAuditAction` gained three cases: an exhaustive `match` over it
  needs them. `ClientScope` gained `MonitoringWrite` (`ClientScope::all()` has 14 cases).
- If you construct `TimeTrackClientApiController` or `PurgeExpiredClientTokensCommand` by hand: both take new optional
  trailing arguments. `TimeTrackClientApiController::RESERVED_FEATURES` is now empty.

## To 1.25.0

From **1.24.2**:

```bash
composer update nowo-tech/time-track-bundle
```

<!-- Release checklist (audit PA-5): the chore(release) commit renames this heading to `## To 1.25.0` and adds its TOC
     entry; USAGE already links to `UPGRADING.md#to-1250`, which only resolves once that rename happened. -->

Target **1.25.0** (minor), from **1.24.2**: `composer update nowo-tech/time-track-bundle`.

**Schema migration required (every host).** `time_track_entries` gets `channel` (`VARCHAR(16)`, null) and
`service_account` (boolean, not null, default false), and the index `idx_time_track_entries_origin` on
`(service_account, channel, started_at)`. Run `doctrine:migrations:diff`, or apply the reference SQL of your platform in
`docs/sql/1.25.0/` (the demo ships the MySQL one as `demo/symfony8/migrations/Version20261113000000.php`). No row is
rewritten: existing entries are people's entries with no channel. On MySQL 8 the column additions are instant; the index
is built online.

```sql
-- MySQL 8 / MariaDB
ALTER TABLE time_track_entries ADD channel VARCHAR(16) DEFAULT NULL, ADD service_account TINYINT(1) DEFAULT 0 NOT NULL;
CREATE INDEX idx_time_track_entries_origin ON time_track_entries (service_account, channel, started_at);
```

Nothing else to change: without a policy everyone is a person and every rule is the 1.24 one. To use the new parts
(see [USAGE](USAGE.md#timer-for-token-principals-and-service-accounts-125)):

- **Timer for an API token or MCP session**: call `Timer\HostTimerApi` from your own controller, with the account as
  `TimeTrackUserRefFactory::fromUser($user)` and a channel label (`api`, `mcp`). A start while the account's timer runs
  now stops that timer and reports it; the client API still answers 409 there, as before.
- **Agents**: implement `Integration\ServiceAccountPolicyInterface` and set `service_account_policy` (or alias the
  interface). Their entries may overlap and are marked `service_account`.
- **Reports**: tell agents' time from people's time with `TimeEntry::isServiceAccount()` / `channel()` (DQL fields
  `serviceAccount`, `channel`) or `OriginFilteredTimeEntryRepositoryInterface`; do not parse the metadata.
- **Additive output**: the client API entry shape and the JSON export gain `channel` and `serviceAccount`, the CSV
  export gains the columns `channel` and `service_account` at the end, and the personal-data export rows gain `channel`
  and `serviceAccount`. A consumer that requires an exact set of keys or columns must accept them.
- **Timer metadata**: the key `channel` is reserved; a client-supplied value is dropped at start, like `closed_by`.
  `closed_by` is now also dropped from the metadata of `ManualEntryService::create()`; a timer replaced by a
  `HostTimerApi` start gets `closed_by: replaced` (`TimeEntry::closedBy()`).
- **Your access checker decides the host timer too**: `HostTimerApi::start()` asks `client_api.task_access_checker` (or
  its 1.23 twin `TaskAccessPolicyInterface`) before the task provider, as `POST timer/start` does. If your checker is
  stricter than your provider, a token principal now gets `TaskNotTrackableException` where 1.25.0's first draft would
  have started the timer.
- If you construct `TimerService` or `ManualEntryService` by hand, they take an optional trailing `$serviceAccounts`
  argument.
- Coming in 2.0: a dedicated entry source for `HostTimerApi` entries (they are `web` in 1.x).

## To 1.24.2

From **1.24.1**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.24.2** (patch), from **1.24.1**: `composer update nowo-tech/time-track-bundle`. No configuration, schema or
API change, and nothing to do.

- If your tenant scope keys are **numeric** (`42`, `100`), re-run `nowo:time-track:entries:backfill-scope` on
  PostgreSQL: before 1.24.2 the command could fail there, because such a key reached the query as an integer.

## To 1.24.1

Target **1.24.1** (patch), from **1.24.0**: `composer update nowo-tech/time-track-bundle`. Security fix (REQ-SEC-006,
audit OA-R2 / F4): tenant scope keys are matched byte for byte. Before, on the default MySQL / MariaDB collations the
approver of scope `acme` could see and act on `Acme` (or `àcme`, `acme `) timesheets of a person who works in both.
Only hosts whose scope keys differ by case, accent or trailing space are affected. API unchanged.

**What changes**

- With every `user_mapping`, the `scope_key` columns of `time_track_timesheets`, `time_track_balance_ledger`,
  `time_track_calendar_connections`, `time_track_calendar_rules` and `time_track_entries` get a binary NO PAD
  collation: `utf8mb4_0900_bin` on MySQL ≥ 8.0.17, `utf8mb4_nopad_bin` on MariaDB, and `utf8mb4_bin` (PAD SPACE) on
  older MySQL. PostgreSQL and SQLite already compare exactly; no change there.
- The timesheet, ledger, calendar and entry stores re-check the scope key of every row with `===`, and the exact match
  happens before `LIMIT` (approval queue, latest locked timesheet, ledger head, verify ids, ownerless entry pages), so
  they never return another scope's row, also before you run the `ALTER` (which is still required, see 2.).
- Scope keys with a leading or trailing space, another blank (NBSP, ideographic space…), a control, format,
  private-use, unassigned or invisible character (ZWSP, BOM, bidi marks) or invalid UTF-8 are never stored or used:
  - from your scope provider: a scope in `scopesFor()` with such a key is left out, and such a key from
    `scopeKeyForTask()` counts as no scope (the timer stop or the manual entry is still saved, without a scope); both
    log a warning, as `time-track:entries:backfill-scope` does when it leaves such entries without a scope;
  - the entities throw `InvalidArgumentException`, and the import writer throws `InvalidImportedTimeEntryException`
    (`scopeKey` / `person.scopeKey`, rule `pattern`).

  An inner ASCII space stays allowed. Your scope provider must return keys as they are stored, never trimmed.
- `time-track:timesheets:auto-lock` logs a period it cannot lock (e.g. `conflict`), goes on with the others and exits
  with a failure at the end, instead of stopping at the first error.
- REQ-SEC-006 item 8: when the bundle falls back to `utf8mb4_bin` it logs a warning. This happens on MySQL before
  8.0.17 (no `utf8mb4_0900_bin`), and a `doctrine.dbal.server_version` without the patch number (`8`, `8.0`) selects it
  on MySQL 8 too: set the full version (e.g. `8.0.32`,
  `8.4.3`, `10.11.6-MariaDB`) and clear the cache.

**1. Detection: run these queries BEFORE the `ALTER`** (MySQL / MariaDB; adjust the table names to your
`table_prefix`). They compare with `HEX()` and group by the column's own (folding) collation, so they show what the
current collation merges. `TRIM`, `DISTINCT`, `LOWER` or a `*_ci` comparison would fold too.

```sql
-- a) Scope keys that the current collation treats as one: each row is a group of look-alikes (hex of each variant).
SELECT k.scope_key,
       COUNT(DISTINCT HEX(k.scope_key))                   AS variants,
       GROUP_CONCAT(DISTINCT HEX(k.scope_key) SEPARATOR ' ') AS hex_variants
FROM (
    SELECT scope_key FROM time_track_timesheets
    UNION ALL SELECT scope_key FROM time_track_balance_ledger
    UNION ALL SELECT scope_key FROM time_track_calendar_connections
    UNION ALL SELECT scope_key FROM time_track_calendar_rules
    UNION ALL SELECT scope_key FROM time_track_entries WHERE scope_key IS NOT NULL
) k
GROUP BY k.scope_key
HAVING COUNT(DISTINCT HEX(k.scope_key)) > 1;

-- b) Stored keys that 1.24.1 refuses for new writes (edge spaces, control characters, NBSP, ZWSP, BOM, bidi marks).
SELECT 'time_track_timesheets' AS table_name, id, HEX(scope_key) AS hex_key
FROM time_track_timesheets
WHERE CAST(scope_key AS BINARY) <> CAST(TRIM(scope_key) AS BINARY)
   OR HEX(scope_key) REGEXP '^(..)*(0[0-9A-F]|1[0-9A-F]|7F|C2A0|E2808[B-F]|E280A[8-F]|EFBBBF|E38080)';
-- Repeat b) for time_track_balance_ledger, time_track_calendar_connections, time_track_calendar_rules and
-- time_track_entries (add `scope_key IS NOT NULL` there).
```

What to do with the results:

- a) After the `ALTER` each variant is a scope of its own, which is what your scope provider already says. Check that
  every hex variant is a key your provider really returns; a variant it never returns (e.g. a key written with another
  case by an old import) is no longer reachable: update those rows to the right key (by `id`) before or after the
  `ALTER`.
- b) Such rows stay readable only through a lookup with the exact same bytes, which the bundle no longer accepts: fix
  them to the key your provider returns (by `id`), or leave them unreachable.

**2. The `ALTER` is required** (or generate it with `doctrine:migrations:diff` once `server_version` is the full
version). Binary collations distinguish more values than folding ones, so it never fails on a unique key. The stores
re-check in PHP and never return another scope's row, but until you run it the three folding unique keys
(`uniq_time_track_timesheets_period`, `uniq_time_track_balance_ledger_chain`, `uniq_time_track_calendar_connections`)
block look-alike scopes: a person in both `acme` and `Acme` cannot get a timesheet, a ledger chain or a calendar
connection in the second one (`conflict`), and `time-track:timesheets:auto-lock` reports those periods and exits with a
failure.

```sql
-- MySQL >= 8.0.17 (use utf8mb4_nopad_bin on MariaDB, utf8mb4_bin on MySQL 5.7)
ALTER TABLE time_track_timesheets           MODIFY scope_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
ALTER TABLE time_track_balance_ledger       MODIFY scope_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
ALTER TABLE time_track_calendar_connections MODIFY scope_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
ALTER TABLE time_track_calendar_rules       MODIFY scope_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
ALTER TABLE time_track_entries              MODIFY scope_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NULL DEFAULT NULL;
```

Check: `SELECT TABLE_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND
COLUMN_NAME = 'scope_key';` lists the binary collation for the five tables.

## To 1.24.0

Target **1.24.0** (minor), from **1.23.1**: `composer update nowo-tech/time-track-bundle`. No action required: new public
API `Port\TimeTrackUserRefFactory` (see USAGE); no configuration, schema or behaviour change.

## To 1.23.1

Target **1.23.1** (patch), from **1.23.0**: `composer update nowo-tech/time-track-bundle`. No configuration, schema or
API change.

- With `user_mapping: id`, `FormerPersonTimeEntries::anonymiseUser()`, `anonymisePerson()` and `export()` refuse
  (`LogicException`) an id or person reference with a leading or trailing blank or an invisible character, as
  `release()` and every write already did; the ledger reads and the timesheet / ledger personal-data export re-check
  the owner reference in PHP (audit OA-R1). Nothing changes with the default `relation` mapping.
- Role refreshes in worker mode (`ManagedEntityRefresher`) now find the entity manager that actually holds your user,
  also when it lives in a dedicated, non-default entity manager (DoctrineBundle 3.4 can answer the default manager for
  its class).

## To 1.23.0

Target **1.23.0** (minor), from **1.22.1**:

```bash
composer update nowo-tech/time-track-bundle
```

Nothing to change: defaults and existing host services behave exactly as in 1.22.1. 1.23.0 adds the opt-in paths of
REQ-ARCH-001 (DDD / hexagonal hosts: framework-free ports, a private entity manager, XML mappings, a user reference by id) and deprecates the framework-typed members that 2.0 removes. Check one thing: the
build now fails when a configured port service implements neither its interface nor the 1.23 twin (1.22 failed at the
first call with a `TypeError`).

### Framework-free host ports (optional until 2.0)

Every deprecated interface keeps working exactly as in 1.22 until 2.0. To keep Symfony types out of your adapters,
implement the 1.23 twin instead and keep the same option (see the table in the CHANGELOG):

- `task_provider` → `TaskDirectoryInterface` (`BatchTaskDirectoryInterface`), `team_context_provider` →
  `TeamDirectoryInterface`, `client_api.task_access_checker` → `TaskAccessPolicyInterface`,
  `client_api.credential_issuer` → `ClientCredentialMinterInterface`, `client_api.profile_provider` →
  `ClientUserProfileSourceInterface` (+ `ClientUserLocaleSourceInterface`, `ClientUserDaysOffSourceInterface`,
  `ClientUserPrivacySourceInterface` on the same service), `client_api.idle_check.provider` →
  `IdleCheckSettingsPolicyInterface`, `client_api.workday_provider` → `WorkdaySourceInterface`,
  `timesheets.scope_provider` → `TimesheetScopePolicyInterface`, `timesheets.approver_provider` →
  `TimesheetApproverPolicyInterface`, `working_time.calendar_provider` → `WorkingCalendarSourceInterface`,
  `working_time.worked_time_source` → `WorkedTimeRecordInterface`, `meetings.provider` → `MeetingSourceInterface`,
  `calendar.task_key_resolver` → `TaskKeyLookupInterface`, `calendar.credential_provider` →
  `CalendarCredentialSourceInterface`.
- `UserReferenceResolverInterface` (an alias): alias `Nowo\TimeTrackBundle\Integration\UserReferenceProviderInterface`
  to your service instead. Aliasing both interfaces to different services fails the build (keep the 1.23 one).
- A custom time entry store: `ImportedTimeEntryStoreInterface` / `FilteredImportedTimeEntryStoreInterface` are the
  deprecated interfaces without `attachUser()`; a store implementing only them keeps the user objects as they are after
  a failed save. `EntryOwnerRefsRepositoryInterface` replaces `EntryOwnersRepositoryInterface` for the auto-lock.
- Users are `ValueObject\TimeTrackUserRef` (`userClass`, `id`, `identifier`, `roles`, `user()`). The bundle always
  passes a reference that carries your security user (`user()`). A reference you **return** to the bundle where it
  stores the user (`EntryOwnerRefsRepositoryInterface`, `ClientAuthResult::successFor()`,
  `ImportedTimeEntryClaim::ofRef()`) must carry it too (`TimeTrackUserRef::of($user, …)`); one built by id alone is
  refused with a `LogicException`.
- `roles` are the role names the user object reports, without the role hierarchy. Compare users with
  `isSameUserAs()` (class and id), not with `===`: references are built per call.
- Which interface is asked: a service implementing the deprecated interface is asked through it (also when it
  implements the twin too); only-twin services through an internal gate. So when you move to a twin, remove the
  deprecated interface from the class (and any permissive stub implementation of it you kept "for compatibility"):
  as long as the class implements it, the bundle asks that stub, not your twin. Symfony's DebugClassLoader reports, in debug
  mode, each of your classes that implements a deprecated interface.
- If you inspect the container: the services that used a port configured by option only
  (`calendar.credential_provider`, `meetings.provider`, `client_api.workday_provider`, `client_api.idle_check.provider`,
  `timesheets.approver_provider`) now reference the internal alias `nowo_time_track.port.<name>` of your service.

### Event accessors

The deprecated members still work until 2.0. To keep listeners free of Symfony types, read the replacement instead:

| Class | Deprecated | Replacement |
|---|---|---|
| `TimerStartEvent`, `TimerStopEvent`, `IdleResolvedEvent`, `TimeEntryAccessCheckEvent`, `TaskEffortAccessCheckEvent` | `getUser()` | `userRef()` (or the 1.18 `getUserId()`) |
| `TimesheetAccessCheckEvent`, `TimeEntryListQueryEvent` | `getViewer()` | `viewerRef()` (or the 1.18 `getViewerId()`) |
| `Client\ClientAuthResult` | `getUser()` | `userRef()`; build it with `successFor(TimeTrackUserRef …)` |

### Private entity manager (`database.private_entity_manager`)

Nothing changes unless you opt in. With `nowo_time_track.database.private_entity_manager: true`:

- The bundle stops flushing, clearing or closing `database.entity_manager` (your `default` one unless you changed it).
  Your pending changes are stored only when **you** flush. If your code relied on a TimeTrack call (starting a timer,
  saving an entry, approving a timesheet, …) to flush your own pending changes, flush them yourself.
- The tables, connection and mapping do not move; the private manager shares that manager's connection, so a
  transaction you open around a TimeTrack call includes its rows (its statements then run in savepoints) and your
  rollback undoes them.
- TimeTrack rows the bundle returns (entries, timers, timesheets, ledger lines, tokens, calendar rows) belong to the
  private manager: change them through the bundle's services, not with your manager's `persist()` / `remove()` /
  `flush()`. Entities you change in memory but never save through the bundle are dropped at the next boundary and logged
  as a warning (entity classes and counts only). Rows you write yourself with SQL or your manager are seen by the bundle
  from the next request, message or command on (its manager is dropped at every boundary).
- Your user objects stay yours: the bundle writes its rows with its own reference to the same user row.
- `$yourManager->getRepository(TimeEntry::class)` (and the other bundle entities) still works on your manager.
- With doctrine/dbal 3 the rollback middleware is not registered: after a rollback the private manager is only replaced
  at the next boundary.
- Your SQL filters are mirrored on the private manager with their parameters (`SQLFilter::setParameter()` /
  `setParameterList()`) only: a filter that reads other state (a service, a property set on the filter object) must take
  it from its parameters, or it sees its defaults on the private manager.

`private_entity_manager: false` (the default) is deprecated; in 2.0 the private manager is the only mode.

### XML mapping (`database.mapping_type`)

`nowo_time_track.database.mapping_type: xml` (default `attribute`) maps the bundle entities from
`src/Resources/config/doctrine/` instead of their attributes: the same tables, columns and indexes (no migration). A host
that maps them itself can point its own mapping at that directory (`type: xml`, `prefix: Nowo\TimeTrackBundle\Entity`).

### User reference by id (`user_mapping: id`)

Nothing changes by default (`user_mapping: relation`: foreign keys to your users table). To keep the bundle tables free of
references to your users table (DDD hosts, users that are not Doctrine entities of the bundle's entity manager):

```yaml
nowo_time_track:
    user_mapping: id
```

0. This is a schema change for an existing installation: the `user_id` columns become strings (at most 128 characters,
   binary collation on MySQL / MariaDB) referencing the new table `<table_prefix>host_users` (`id`, `user_class`)
   instead of your users table. Generate the migration (`doctrine:migrations:diff`), and fill `host_users` with the ids
   already referenced before adding the foreign keys, e.g.
   `INSERT INTO time_track_host_users (id, user_class) SELECT DISTINCT user_id, 'App\Entity\User' FROM time_track_entries WHERE user_id IS NOT NULL`
   (and the same for the other tables), then convert the columns. New installations need nothing else.
1. Your security user (`user_class` or a class in `accepted_user_classes`) needs a `getId()`; its string form is the
   stored id. The bundle does not look the id up in your users table (there may be none).
2. Deleting a user: call `FormerPersonTimeEntries::release($user)` (or keep the former-person listener for a Doctrine user
   entity): it also deletes the user's row, so its timers, tokens, device codes and calendar rows go and its entries,
   timesheets and ledger lines keep no user, as the foreign keys to your users table did. A user deleted without either
   keeps its row.
3. `TimeEntry::getUser()` and the other entities' `getUser()` return the bundle's `UserRef\Entity\HostUser` (its
   `getId()` is your id, `getUserClass()` your class) instead of your user object; `getUserId()` is unchanged.
4. Ids compare byte for byte (`usera` is not `UserA`, `abc ` is not `abc`): the id columns and the person reference
   columns (`owner_ref`, `person_ref`, `actor_ref`, `submitted_by_ref`, `decided_by_ref`) get a NO PAD binary collation
   (`utf8mb4_0900_bin` on MySQL 8, `utf8mb4_nopad_bin` on MariaDB; `utf8mb4_bin` on older MySQL and
   `Latin1_General_100_BIN2` on SQL Server, which ignore trailing spaces). The user-id and owner-reference reads of
   the entry, timer, timesheet, calendar and (since 1.23.1) ledger and personal-data export stores re-check the values in
   PHP; the bulk erasure statements (`anonymiseUser()`, `anonymisePerson()`) rely on the collation and on point 5.
5. Ids with a leading or trailing blank or a control, format, separator or invisible character are refused
   (`LogicException`) before anything is written, released, anonymised or exported (`anonymiseUser()`,
   `anonymisePerson()` and `export()` since 1.23.1).

### Coming in 2.0

The deprecated port interfaces and members are removed; the private entity manager becomes the only mode.

## To 1.22.1

Target **1.22.1** (patch), from **1.22.0**:

```bash
composer update nowo-tech/time-track-bundle
```

No configuration, schema or API change. `nowo:time-track:timesheets:purge` (and
`TimesheetRetentionRepositoryInterface::purgeBefore()` on the Doctrine store) purges the same rows and returns the same
counts, but no longer flushes or clears the entity manager configured in `database.entity_manager` (default `default`):

- Entities your application has pending on that manager stay pending (they are no longer dropped), and your entities
  stay managed after the purge. Flush them yourself as before.
- Called inside a transaction you opened, the purge runs in a savepoint: your rollback undoes it, your commit keeps it,
  and a failed purge only rolls back its savepoint (your transaction stays usable and the entity manager stays open).
  The savepoint needs DBAL 4, or DBAL 3 with savepoints enabled (`setNestTransactionsWithSavepoints(true)`);
  otherwise a failure marks your transaction rollback-only.
- Managed timesheets, audit rows and ledger lines the purge deleted or marked `purged_before` are detached; load them
  again (`find()`) if you need the fresh state.

## To 1.22.0

Target **1.22.0** (minor), from **1.21.0**:

```bash
composer update nowo-tech/time-track-bundle
```

No migration, no schema change, no new scope. **Nothing to change**: without `client_api.leave_provider` every client
API body is the 1.21 one.

To let the clients show *On leave until …* (host application spec 204 FR-029):

- **Standard host**: write a service implementing `Nowo\TimeTrackBundle\Client\ClientUserLeaveProviderInterface`
  (`getCurrentLeave(string $userId, DateTimeImmutable $day): ?ClientUserLeave`) that reads your leave entity by
  `$userId`, and set it as `client_api.leave_provider`.
- **DDD host**: the same port is an infrastructure adapter over your application's leave query; it takes the id string
  and returns the bundle's `ClientUserLeave` value object, nothing from Symfony or Doctrine.
- In both: return `ClientUserLeave::absent($until)` for medical / sick leave and for any type the devices must not
  show, `ClientUserLeave::typed($publicLabel, $until)` otherwise. Never put a reason, a comment or an attachment in a
  label. `GET workday` must answer, so a `workday_provider` is needed for the `leave` key.
- Optional: `client_api.links_leave_route` (your Leave page, https) for `GET me` `links.leave`.
- **Days off**: with `client_api.leave_provider` set, your `ClientUserDaysOffProviderInterface` may return
  `kind: 'leave'` for approved leave days; the label is always sent as null. Without the leave provider such an entry is
  still dropped, as in 1.21.
- **Reminders**: your workday provider / register must still suppress reminders on leave days itself (spec 204
  FR-025). The bundle's `reminder: null` is a second layer that fails open when the leave provider throws.
- `GET workday` now always sends `Cache-Control: no-store, private` and `Vary: Authorization`.
- If you construct `ClientWorkingTimeContext` by hand, the new arguments are trailing and optional.
- If your clients validate `daysOff[].kind`, accept `leave` (treat it like `vacation`).

## To 1.21.0

From **1.20.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.21.0** (minor), from **1.20.0**:

```bash
composer update nowo-tech/time-track-bundle
```

No migration and no schema change (`time_track_entries.billable` exists since 1.11). **Nothing to change**: without a
provider new entries keep `billable: null` as before, and the new route only answers clients that call it.

- **If you write `billable` yourself** (a DBAL statement, a Doctrine listener that sets it on `prePersist`), replace it:
  - the default for new entries → alias `Nowo\TimeTrackBundle\Integration\TimeEntryBillableDefaultProviderInterface`
    to a service of yours (`defaultFor(string $scopeKey, ?string $taskRef): ?bool`; null = no default);
  - a change → `TimeEntryBillableService::change()` / `changeById()`, which checks the edit grant and the period lock and
    dispatches `TimeEntryBillableChangedEvent` for your audit store.
- **Edit rules** are those of `TeamAccessGuard::canEditEntry()`: a `nowo_time_track.time_entry.access_check` listener
  that answers the `edit` action now also decides who may change `billable`, unless it answers the new `edit_billable`
  action (`TeamAccessGuard::ACTION_EDIT_BILLABLE`), which comes after it and wins. An explicit `billable` on `POST
  entries` asks `edit_billable` too.
- **A store of your own** may implement `FindableTimeEntryRepositoryInterface` (`findById()`): the billable change then
  re-reads the entry inside the owner's transaction and checks it again. Implement the optional
  `LockingFindableTimeEntryRepositoryInterface` (`findForUpdate()`, a `SELECT … FOR UPDATE` re-read) to row-lock it as
  well; without it the entry is only re-read. Nothing breaks if you implement neither.
- **Client API**: `PATCH entries/{id}` exists (`clients.routes.entries_update`, default
  `/api/time-track/entries/{id}`). If a reverse proxy or firewall lists allowed methods, allow `PATCH` on that path.
- If you construct `TimeTrackCalendarApiController` by hand, pass the new `TimeEntryBillableService` argument.

## To 1.20.0

From **1.19.1**:

```bash
composer update nowo-tech/time-track-bundle
```

### To 1.20.0

From **1.19.1**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.20.0** (minor). No migration, no schema change, no client contract change. **Nothing to change** if you keep
the OAuth apps in `calendar.oauth.google` / `.microsoft`: without `calendar.oauth.app_provider` the helpers behave
exactly as in 1.19.1.

To keep the apps in your database instead (encrypted, edited in an admin page, write-only):

1. Implement `Calendar\CalendarOAuthAppProviderInterface` (example with InstanceSettings:
   [USAGE.md](USAGE.md#calendar-oauth-apps-at-runtime-120)) and set `calendar.oauth.app_provider` to its service id.
2. Copy the client ids and secrets from `.env` into the admin page, deploy, check the Integrations page, then remove the
   `.env` values (with a provider they are ignored and no longer compiled into the container).
3. Handle the new `CalendarSyncException::NOT_CONFIGURED` (`not_configured`) where you call `authorizationUrl()`,
   `exchangeCode()` or `refresh()`: the app was removed. Show it on the connection, skip it in your refresh job and keep
   the stored tokens. In a Messenger refresh handler, rethrow it as
   `Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException` so the message is not retried in a
   loop. `revoke()` needs no app (Google revokes by the token alone; Microsoft never revokes).
4. If the Symfony profiler can be on where real secrets are used, set `calendar.http_client` to a client it does not
   trace: its HTTP Client panel records token request bodies, `client_secret` included (audit ML-L1). Better: never
   enable the profiler there.
5. Optional: use `Calendar\CalendarOAuthClients` (`configuredProviders()`, `isConfigured()`) for provider discovery.

Code that builds `GoogleCalendarOAuthClient` / `MicrosoftCalendarOAuthClient` by hand keeps working; both take an
optional `$appProvider` and `$logger` (PSR-3) after the existing ones. Microsoft tenants `.` and `..` now fall back to
`common` (audit ML-I2).

## To 1.19.1

From **1.19.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.19.1** (patch). Nothing to change: if your `Psr\Clock\ClockInterface` points to a clock that is not a
`Symfony\Component\Clock\ClockInterface`, the calendar readers and OAuth helpers now build (1.19.0 failed with a
`TypeError`). Code that builds `CalendarTokenEndpoint` or `CalendarHttpClient` by hand may pass any PSR-20 clock.

## To 1.19.0

From **1.18.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.19.0**, from **1.18.0**:

```bash
composer update nowo-tech/time-track-bundle
```

No migration, no schema change. Clients see one new key (`GET me` `links.workingTime`, null unless you configure it).

### Behaviour change: wrapper security users need `accepted_user_classes` (JV-T3)

Only if your firewall user is **not** your `user_class` entity (the 1.18 wrapper / DTO path). Since 1.19 the default
`DoctrineUserReferenceResolver` converts such a user only when its class is listed, and only when a `user_class` row
has its id; otherwise the call fails with `AccessDeniedException` (403) before anything is written. Before, any
`UserInterface` with a usable `getId()` was turned into an unchecked reference: a user of another provider whose id
matched got entries and tokens of `user_class`#id, and an unknown id was stored wherever the database did not enforce
the foreign keys.

```yaml
nowo_time_track:
  user_class: App\Entity\User
  accepted_user_classes:
    - App\Security\SecurityUser      # your wrapper class (interfaces are refused)
```

Hosts whose firewall user **is** the `user_class` entity (the standard path, the host application) change nothing. Hosts that alias
`UserReferenceResolverInterface` to their own resolver change nothing either. The resolver now loads the user with
`find()` (one primary-key read per write, usually from the identity map) instead of `getReference()`.

### Calendar readers for your meeting sync (host application spec 210)

Optional. If you keep your own Google / Graph readers for meetings, you can replace them with the bundle's (see
[MEETINGS.md](MEETINGS.md#reading-the-calendars-in-your-sync)):

```yaml
nowo_time_track:
  calendar:
    microsoft_scope: Calendars.Read        # default Calendars.ReadBasic: no body, task keys from titles only
    oauth:                                 # optional OAuth helpers; empty = not configured
      google:    { client_id: '%env(CALENDAR_GOOGLE_CLIENT_ID)%', client_secret: '%env(CALENDAR_GOOGLE_CLIENT_SECRET)%' }
      microsoft: { client_id: '%env(CALENDAR_MICROSOFT_CLIENT_ID)%', client_secret: '%env(CALENDAR_MICROSOFT_CLIENT_SECRET)%', tenant: common }
```

The readers are registered even with `calendar.enabled: false`; the suggestions sync still reads nothing then. If you
change `microsoft_scope` to `Calendars.Read`, existing grants lack the scope: bump your consent version so users
reconnect. Google's `calendar.calendarlist.readonly` (calendar list) is new for grants made with only
`calendar.events.readonly`.

### Other additions

- `client_api.links_working_time_route` (null): your working-time page route for `GET me` `links.workingTime`
  (spec 198; sent only while `features.workday` is true and only as an https URL).
- `retention.former_person_listener` (true): set false to keep `FormerPersonSnapshotListener` off your entity manager
  when you delete users through your own flow (then call `FormerPersonTimeEntries::release()` or `anonymiseUser()`
  before the delete).
- Worker mode with `FRANKENPHP_RESET_KERNEL=false`: nothing to do; the bundle clears its only per-flush state itself at
  each request, message and command boundary.

## To 1.18.0

From **1.17.1**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.18.0**, from **1.17.x**:

```bash
composer update nowo-tech/time-track-bundle
```

No action needed, no migration. The services now pass the user through `UserReferenceResolverInterface` before
storing it; with a security user that is the `user_class` entity nothing changes.

- A firewall user that is not the entity (wrapper / DTO) now works when its `getId()` returns the entity id; alias
  `Nowo\TimeTrackBundle\Integration\UserReferenceResolverInterface` to your own service for another mapping.
- Code that builds the services by hand keeps working (they default to `PassThroughUserReferenceResolver`); pass
  `userReferences:` to get the Doctrine behaviour.
- Listeners can switch from `getUser()` / `getEntry()` to `getUserId()`, `getEntryId()` and `getEntryView()`.
- With a separate security wrapper, keep the `user_class` entity implementing `UserInterface` (the former-person
  listener depends on it) and make the wrapper's `getId()` return the entity id in the same string form.

## To 1.17.1

From **1.17.0**:

```bash
composer update nowo-tech/time-track-bundle
```

No schema change, no contract change, nothing to do for most hosts.

- **`verify` on a chain with two starts** (audit HT-L2) now also checks that chain's links. If a line is missing behind the alarm, the message gains `, and K line(s) are not linked to them`. A host that matches the exact text `the chain has 2 starts` keeps matching the start of it. The baseline list of two-start chains from the 1.16.2 notes stays valid.
- **Retention purge** (audit HT-L1): the ledger prefix now follows the chain's links. On a chain where a line was written on a clock behind, the purge stops where the chain reaches the first line effective on or after the cut-off, so it may keep a line the sort order would have taken; it no longer cuts a line out of the middle of the chain.

## To 1.17.0

From **1.16.2**:

```bash
composer update nowo-tech/time-track-bundle
```

**No schema change, nothing to do unless you move tasks between boards.** Target **1.17.0**. Audit status: Audit ID (2026-11-08): Pass (good) / Info at `41e0ef2`.

**New: the time of a moved task follows it.** When a task (with its subtasks) moves to another board, possibly in another tenant, call `TaskTimeMover::moveTasks($taskIds, $targetBoardId, $targetScopeKey)` after the move is committed; USAGE has the listener for TaskBoard's `TASK_BOARD_CHANGED`. Until you call it, entries keep the old `board_id_snapshot` and `scope_key`, which is what every earlier version did.

- **Resolve the target when you handle the message, and pass `fromBoardId`.** The mover trusts its target and the last call wins: a message replayed after a later move would otherwise put the time back on a board the task left. Read the task's current board and its scope at handling time, and pass the event's `sourceBoardId` as `fromBoardId`, so entries on any other board stay (`on_another_board`).
- **Pass the scope your scope provider gives for the target board's tasks.** The bundle does not ask the provider (it needs a user per entry), so the host vouches for it. A wrong scope shows the entries' hours, task titles, descriptions and notes in the other tenant's reports, exports and bills. A null scope takes the entries out of every timesheet: pass it only on hosts without tenant scopes.
- **Read `TaskTimeMoveResult::$kept`.** With timesheets on, on a move into another scope, an entry in a locked, approved or submitted period, in its current scope or in the target one, stays with the old board and scope, and so do anonymised entries. Within one scope such an entry follows in the board only. Those hours keep counting in the source tenant. Nothing is lost and nothing is thrown: tell the manager, and to move them reopen (or withdraw or reject) the period through the audited flow and call again with the same arguments.
- **Safe to retry.** A listener that failed leaves entries with the old snapshot; the same call later finishes it and counts what was already moved in `alreadyAtTarget`.
- **Loaded entries and timers of those tasks are detached:** read them again after the call; a change you had pending on one is not written.
- **Custom stores:** the service needs `TaskTimeMoveRepositoryInterface` on the entry store and `TaskTimerMoveRepositoryInterface` on the timer store, and throws `LogicException` without them. Nothing else changes.
- Store `TASK_TIME_MOVED` (`TaskTimeMovedEvent`) if you keep an audit trail: the bundle has no audit table. It fires once per committed batch, also for entries already at the target, so expect repeats: `alreadyAtTarget`, `kept` and `secondsKept` repeat in every call's event, so a host that sums them across calls counts twice. Two moves of one task handled at the same time can leave the time on the wrong board: re-dispatch every move after a delay, or handle moves of one task one at a time. A listener that throws makes the call throw `TaskTimeMoveEventException` after the move finished; call again to get the event again.
- **A timer stopping during a move** can leave its entry on the old board: re-send the same message a few seconds later, or check new entries against the task's board (USAGE).

## To 1.16.2

From **1.16.1**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.16.2**, from **1.16.1**. **No schema change, no contract change, nothing to do for most hosts.** Audit status: Appendix HT: Pass (good) / Low at `ad1de5c`.

- **A ledger chain stuck on `conflict` goes on by itself after the upgrade**, with no repair: the head is now the line no other line follows. `verify` keeps saying intact.
- **Two concurrent first lines of a new chain:** the second is now refused with `conflict`, like any concurrent append; retry it. A chain that already has two starts keeps them: `verify` keeps reporting "the chain has 2 starts", which is a false alarm if those two lines are both real. It cannot be repaired by hand, because the hashes cover the rows; a retention purge removing them clears it. New lines go on from the newest and both lines count in the balance. **While the alarm stands, `verify` does not check that chain's links**, only each line's hash. Since the bundle no longer writes NULL there, list these chains right after upgrading and keep the list: a chain that joins it later was edited by hand.

  ```sql
  SELECT owner_ref, scope_key, COUNT(*) FROM time_track_balance_ledger WHERE prev_hash IS NULL GROUP BY owner_ref, scope_key HAVING COUNT(*) > 1;
  ```
- **`prev_hash` of a new chain's first line now holds 64 zeros in the database,** not NULL. `getPrevHash()` and the hash treat it as NULL, so exports and `verify` do not change. SQL of your own reading that column should treat both as a first line. **Rolling back to 1.16.1 or older makes `verify` report those first lines as broken**, because older code hashes the column as stored; the balance is not affected, and this repairs it (lift any append-only trigger for it first):

  ```sql
  UPDATE time_track_balance_ledger SET prev_hash = NULL WHERE prev_hash = '0000000000000000000000000000000000000000000000000000000000000000';
  ```

  On PostgreSQL, run `ANALYZE time_track_balance_ledger` after a bulk load of ledger lines: with no statistics, finding a chain's head is very slow on long chains.

## To 1.16.1

From **1.16.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.16.1**, from **1.16.0**. **No schema change, no contract change, nothing to do.** Audit status: Appendix HQ: Pass (good) / Low at `1fe4dd1`.

- A move no longer makes a sync wait on MySQL unless it touches the same rows.
- With `retention.anonymise_on_user_delete`, on SQLite without foreign keys, rows that were not loaded are now anonymised too.
- A move no longer overwrites a change you had pending on a loaded `Timesheet`.

## To 1.16.0

From **1.15.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.16.0**, from **1.15.0**. **No schema change.** Audit status: Appendix HM (2026-11-07): Pass (good) / Low at `6848136`; residuals in `docs/SECURITY.md`.

**New: moving imported time between owners.** `ImportedTimeEntryWriter::moveToPerson()`, `moveToUser()` and `moveBetweenUsers()` move a source's imported entries in one transaction, keeping seconds, times, task and external ids. They never delete time. Stop using remove-then-upsert, or direct SQL, for this.

**What `keptLocked` means when your host shows no period locks.** A row in a locked or submitted timesheet period, of its current owner or of the new user, does not move and counts in `ImportedTimeEntryMoveResult::$keptLocked`. With timesheets off nothing is ever locked and it is always 0. Once timesheets are on it can be above 0 even if your UI shows no locks, for example through `timesheets.auto_lock_after_days`: those hours stay with their current owner, in reports too, and the move still succeeds for the other rows. Nothing is lost and no exception is thrown. Read the count, or `TimeEntriesMovedEvent::getKeptCount()`, and tell the manager whose hours stayed: they move only once the period is open again (reopened if locked or approved, withdrawn or rejected if submitted) and the move is run again.

**`$refusedScope`** counts rows whose `scope_key` is not exactly the target's, a null one included: they stay too, and the scope is never rewritten. Back-fill `scope_key` on existing rows before relying on a move: run the back-fill command, which needs a scope provider and skips ownerless rows. A sync does not fill the scope of a row that has not changed.

**Scope provider: `scopesFor()` must be truthful.** With `timesheets.scope_provider`, a move or a claim to a user also needs the row's scope among `scopesFor($user)`, and it is refused otherwise: a provider that answers `scopeKeyForTask()` from the task alone says where the task is, not whether this user belongs there. **With no scope provider this check does not run:** the row's scope must equal the scope you pass, so the host vouches for it, and a null scope with no scope passed moves across anything, because such a row has no tenant. Authorise the target user yourself.

**Mismatch as a per-row outcome (opt-in).** `upsertMany($rows, skipMismatches: true)` gives a row naming another owner the new outcome `ImportedTimeEntryOutcome::Mismatch`, writes nothing for it and writes the others; `ImportedTimeEntryBatchResult::$mismatched` counts them. The default stays a refusal of the whole batch (`ImportedEntryOwnerMismatchException`, with `$externalId`), and a `match` on the outcome only meets the new case if you pass the flag. Use it when moves can leave rows behind: a kept row mismatches the next sync.

**Custom stores:** the moves need `ImportedTimeEntryOwnerRepositoryInterface`; without it they throw `LogicException`, and nothing else changes. Store `TIME_ENTRIES_MOVED`: the bundle has no audit table.

**`FormerPersonSnapshotListener`:** its `postFlush` tag now has priority 1000, so a host `postFlush` listener that flushes cannot cancel the settling unless it has a higher priority. It settles only if the user row is really gone, so a `remove($user)` inside another listener's `onFlush`, with nothing else to flush, changes nothing on that user's rows. Calling `remove()` inside a flush stays unsupported.

## To 1.15.0

From **1.14.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Target **1.15.0**, from **1.14.0**.

Audit status: Appendix HA (2026-11-06): Pass (conditional) / Medium at `38f5230`. The only open Medium was accepted by the owner on 2026-11-06; residuals in `docs/SECURITY.md`.

**Read this first: a plain user delete no longer erases.** Deleting a user used to delete their tracked time. Now the hours stay (owner rule 2026-11-06: tracked time is not lost, including when a user is deleted), and so, by default, do their name, descriptions and notes, **with no expiry**. If "delete the user" is your erasure flow, you must act: set `retention.anonymise_on_user_delete: true`, or call `FormerPersonTimeEntries::anonymiseUser($user)`, and set a retention term with `anonymiseOwnerlessEndedBefore($cutOff)`. See [host duties](USAGE.md#what-the-host-must-do).

**Schema migration required (every host).** `time_track_entries.user_id` becomes nullable and `ON DELETE SET NULL`, the table gets `person_name_snapshot`, `person_ref` (69 long: `user:` and an `owner_ref` of 64) and `anonymised_at`, and `time_track_timesheets` gets an index on `(owner_ref, period_end)`. Run `doctrine:migrations:diff`, or apply the reference SQL of your platform. Replace `users` and `INT` with your user table and primary-key type, and the foreign-key name if yours differs (Doctrine's default, also the host application's, is `FK_7CB77957A76ED395`; the demo's own was `FK_TIME_TRACK_ENTRIES_USER`). No row is rewritten. The files are in `docs/sql/1.15.0/`, and the demo ships the MySQL one as `demo/symfony8/migrations/Version20261108000000.php`. On a large MySQL table the `ALTER` rebuilds the table: plan the window.

**Rollback.** While an entry has no user, every down script refuses and changes nothing: a rollback never deletes tracked time. Decide about those entries first. This holds with the native clients' default options, as `.scripts/check-rollback-clients.sh` proves in CI on `sqlite3`, `mysql`, `mariadb` and `psql`. Run the SQLite scripts with the `sqlite3` CLI: they rely on `.bail on`. Any other runner must skip the `.` and `\` lines, stop at the first error and roll back: a SQLite runner that carries on after an error loses the rows. `mysql --force` on a refused rollback exits 0 and drops the timesheets index, and a killed MySQL `up` after its first statement leaves no foreign key and needs a hand fix. Run them outside a transaction: on SQLite a surrounding transaction makes `PRAGMA foreign_keys` a no-op.

<details><summary>MySQL 8 / MariaDB 10.6+ (docs/sql/1.15.0/mysql-up.sql)</summary>

```sql
-- TimeTrackBundle 1.15.0, MySQL 8 / MariaDB 10.6+ (default table prefix; replace `users` and INT with your user table and PK type, and FK_7CB77957A76ED395 with the name of your foreign key if it differs). Entries with no user; no row is rewritten. The first statement is one atomic change.
ALTER TABLE time_track_entries DROP FOREIGN KEY FK_7CB77957A76ED395, ADD person_name_snapshot VARCHAR(255) DEFAULT NULL, ADD person_ref VARCHAR(69) DEFAULT NULL, ADD anonymised_at DATETIME DEFAULT NULL, CHANGE user_id user_id INT DEFAULT NULL, ADD INDEX idx_time_track_entries_person_ref (person_ref);
ALTER TABLE time_track_entries ADD CONSTRAINT FK_7CB77957A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL;
CREATE INDEX idx_time_track_timesheets_owner_ref ON time_track_timesheets (owner_ref, period_end);
```

Rollback:

```sql
-- Rollback to 1.14 (MySQL 8 / MariaDB 10.6+). While an entry has no user the first ALTER is refused and changes nothing: a rollback never deletes tracked time. Decide about those entries first. Strict mode is forced because without it NOT NULL would turn their user into 0.
SET @time_track_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_ALL_TABLES');
ALTER TABLE time_track_entries DROP FOREIGN KEY FK_7CB77957A76ED395, DROP INDEX idx_time_track_entries_person_ref, DROP person_name_snapshot, DROP person_ref, DROP anonymised_at, CHANGE user_id user_id INT NOT NULL;
ALTER TABLE time_track_entries ADD CONSTRAINT FK_7CB77957A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
DROP INDEX idx_time_track_timesheets_owner_ref ON time_track_timesheets;
SET SESSION sql_mode = @time_track_sql_mode;
```

</details>

<details><summary>PostgreSQL 13+ (docs/sql/1.15.0/postgresql-up.sql)</summary>

```sql
-- TimeTrackBundle 1.15.0, PostgreSQL 13+ (default table prefix; replace `users` with your user table, and fk_7cb77957a76ed395 with the name of your foreign key if it differs). Entries with no user; no row is rewritten. One transaction. A runner other than psql skips the backslash line and stops at the first error.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_entries DROP CONSTRAINT FK_7CB77957A76ED395;
ALTER TABLE time_track_entries ADD person_name_snapshot VARCHAR(255) DEFAULT NULL;
ALTER TABLE time_track_entries ADD person_ref VARCHAR(69) DEFAULT NULL;
ALTER TABLE time_track_entries ADD anonymised_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
ALTER TABLE time_track_entries ALTER user_id DROP NOT NULL;
CREATE INDEX idx_time_track_entries_person_ref ON time_track_entries (person_ref);
ALTER TABLE time_track_entries ADD CONSTRAINT FK_7CB77957A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE;
CREATE INDEX idx_time_track_timesheets_owner_ref ON time_track_timesheets (owner_ref, period_end);
COMMIT;
```

Rollback:

```sql
-- Rollback to 1.14 (PostgreSQL 13+). One transaction: while an entry has no user SET NOT NULL fails and nothing changes, a rollback never deletes tracked time. Decide about those entries first. A runner other than psql skips the backslash line and stops at the first error.
\set ON_ERROR_STOP on
BEGIN;
ALTER TABLE time_track_entries ALTER user_id SET NOT NULL;
ALTER TABLE time_track_entries DROP CONSTRAINT FK_7CB77957A76ED395;
DROP INDEX idx_time_track_entries_person_ref;
ALTER TABLE time_track_entries DROP person_name_snapshot;
ALTER TABLE time_track_entries DROP person_ref;
ALTER TABLE time_track_entries DROP anonymised_at;
ALTER TABLE time_track_entries ADD CONSTRAINT FK_7CB77957A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE;
DROP INDEX idx_time_track_timesheets_owner_ref;
COMMIT;
```

</details>

<details><summary>SQLite 3.35+ (docs/sql/1.15.0/sqlite-up.sql)</summary>

```sql
-- TimeTrackBundle 1.15.0, SQLite 3.35+ (default table prefix; replace `users` with your user table). SQLite cannot change a column or a foreign key: the table is rebuilt, with foreign keys off so the rebuild touches no other table. Run it with the sqlite3 CLI, outside a transaction; any other runner skips the dot line and stops at the first error.
.bail on
PRAGMA foreign_keys = OFF;
BEGIN;
CREATE TABLE time_track_entries_new (id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, external_source VARCHAR(64) DEFAULT NULL, external_id VARCHAR(128) DEFAULT NULL, billable BOOLEAN DEFAULT NULL, description CLOB DEFAULT NULL, scope_key VARCHAR(64) DEFAULT NULL, person_name_snapshot VARCHAR(255) DEFAULT NULL, person_ref VARCHAR(69) DEFAULT NULL, anonymised_at DATETIME DEFAULT NULL, task_id VARCHAR(36) NOT NULL, task_title_snapshot VARCHAR(255) NOT NULL, board_id_snapshot VARCHAR(36) DEFAULT NULL, started_at DATETIME NOT NULL, ended_at DATETIME NOT NULL, duration_seconds INTEGER NOT NULL, source VARCHAR(16) NOT NULL, metadata CLOB DEFAULT NULL, user_id INTEGER DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_7CB77957A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);
INSERT INTO time_track_entries_new (id, created_at, external_source, external_id, billable, description, scope_key, task_id, task_title_snapshot, board_id_snapshot, started_at, ended_at, duration_seconds, source, metadata, user_id) SELECT id, created_at, external_source, external_id, billable, description, scope_key, task_id, task_title_snapshot, board_id_snapshot, started_at, ended_at, duration_seconds, source, metadata, user_id FROM time_track_entries;
DROP TABLE time_track_entries;
ALTER TABLE time_track_entries_new RENAME TO time_track_entries;
CREATE INDEX time_track_entries_user_idx ON time_track_entries (user_id);
CREATE INDEX time_track_entries_task_idx ON time_track_entries (task_id);
CREATE INDEX time_track_entries_started_idx ON time_track_entries (started_at);
CREATE INDEX time_track_entries_ended_idx ON time_track_entries (ended_at, id);
CREATE INDEX idx_time_track_entries_source ON time_track_entries (source);
CREATE UNIQUE INDEX uniq_time_track_entries_external ON time_track_entries (external_source, external_id);
CREATE INDEX idx_time_track_entries_user_scope_started ON time_track_entries (user_id, scope_key, started_at);
CREATE INDEX idx_time_track_entries_person_ref ON time_track_entries (person_ref);
CREATE INDEX idx_time_track_timesheets_owner_ref ON time_track_timesheets (owner_ref, period_end);
COMMIT;
PRAGMA foreign_keys = ON;
```

Rollback:

```sql
-- Rollback to 1.14 (SQLite 3.35+). While an entry has no user the INSERT fails and the transaction ends with nothing changed: a rollback never deletes tracked time. Decide about those entries first. Run it with the sqlite3 CLI, outside a transaction; any other runner skips the dot line and MUST stop at the first error and roll back.
.bail on
PRAGMA foreign_keys = OFF;
BEGIN;
CREATE TABLE time_track_entries_old (id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, external_source VARCHAR(64) DEFAULT NULL, external_id VARCHAR(128) DEFAULT NULL, billable BOOLEAN DEFAULT NULL, description CLOB DEFAULT NULL, scope_key VARCHAR(64) DEFAULT NULL, task_id VARCHAR(36) NOT NULL, task_title_snapshot VARCHAR(255) NOT NULL, board_id_snapshot VARCHAR(36) DEFAULT NULL, started_at DATETIME NOT NULL, ended_at DATETIME NOT NULL, duration_seconds INTEGER NOT NULL, source VARCHAR(16) NOT NULL, metadata CLOB DEFAULT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_7CB77957A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
INSERT INTO time_track_entries_old (id, created_at, external_source, external_id, billable, description, scope_key, task_id, task_title_snapshot, board_id_snapshot, started_at, ended_at, duration_seconds, source, metadata, user_id) SELECT id, created_at, external_source, external_id, billable, description, scope_key, task_id, task_title_snapshot, board_id_snapshot, started_at, ended_at, duration_seconds, source, metadata, user_id FROM time_track_entries;
DROP TABLE time_track_entries;
ALTER TABLE time_track_entries_old RENAME TO time_track_entries;
CREATE INDEX time_track_entries_user_idx ON time_track_entries (user_id);
CREATE INDEX time_track_entries_task_idx ON time_track_entries (task_id);
CREATE INDEX time_track_entries_started_idx ON time_track_entries (started_at);
CREATE INDEX time_track_entries_ended_idx ON time_track_entries (ended_at, id);
CREATE INDEX idx_time_track_entries_source ON time_track_entries (source);
CREATE UNIQUE INDEX uniq_time_track_entries_external ON time_track_entries (external_source, external_id);
CREATE INDEX idx_time_track_entries_user_scope_started ON time_track_entries (user_id, scope_key, started_at);
DROP INDEX idx_time_track_timesheets_owner_ref;
COMMIT;
PRAGMA foreign_keys = ON;
```

</details>

**Behaviour changes for hosts:**

- **Deleting a user keeps the entries.** A host that relied on the cascade must decide, as above.
- **`TimeEntry::getUser()` may return null.** Check your code that reads `getUser()`, `IDENTITY(e.user)`, `user_id`, or joins the user. An inner join leaves ownerless entries out of a report (their hours disappear from totals by person), a cast like `(int) $row['userId']` adds them to user 0, and SQL `user_id <> :x` does not match `NULL`. Listeners of `TIME_ENTRY_IMPORTED` get ownerless entries too.
- **A running timer is saved when the user is deleted.** `$entityManager->remove($user)` stops it and saves it as a marked entry ending at the deletion time, with no refusal from a locked period. It flushes at `remove()`, your pending work included, because `TIMER_STOP` needs a live user and its listeners flush: wrap the delete in a transaction to make it one unit, and do not call it inside a flush.
- **A bulk DQL or raw SQL delete, or a database cascade from a parent table, must be preceded by `FormerPersonTimeEntries::release($user, $name)`**, which stops the timer and writes the name and reference. Without it the running timer is lost (`time_track_active_timers` stays `ON DELETE CASCADE`), and the entries have no name and no reference, so a later erasure or export cannot find one person's: only `anonymiseUnidentified()` reaches them, all at once. Code that deletes `ActiveTimer` rows itself, such as an eraser, loses the time in progress as well: call `TimerService::stopForUserDeletion($user)` first.
- **`removeForUser()` is for re-association only** (remove, then upsert). Do not call it for a deleted or erased account any more: it deletes time. It now also respects the period lock: it used to skip it for erasure.
- **A plain user row no longer takes an ownerless entry.** See the [table](USAGE.md#entries-with-no-user-115). Send `new ImportedTimeEntryClaim($user, $personRef, $scopeKey)` for a mapped person. The scope must equal the entry's: a claim with a scope is refused on an entry with none. `ImportedEntryOwnerMismatchException::$externalId` says which row stopped a batch. With a scope provider, a row that has no scope cannot be claimed, and a person row cannot give it one: a manager removes it and the next sync re-creates it, provided the remote still holds the entry. Check this before upgrading if you import former people without a scope. A sink must set the same scope on person rows and claims from the start. Host code that updates `user_id` directly must skip rows where it is null.
- **Anonymising also blanks `task_title_snapshot` and hashes `external_id`**, and it keeps only the `closed_by` mark in `metadata`.
- **Manager removal of ownerless imported entries stays allowed**, respecting the period lock. `TimeEntriesRemovedEvent` has `getPersonRefs()` and `getKeptCount()`, and it now also fires for a removal the lock refused. The bundle keeps no audit table: listen to that event to record removals, and pass `$actorId` to the bulk calls.
- **Nothing shows by default.** Ownerless entries are listed only for a viewer a `TIME_ENTRY_LIST_QUERY` listener allows with `includeOwnerless($scopeKeys)`, and never on the client API. A full override of `reports.html.twig` or of `nowo_ui_list_row` must add the name (`row.ownerless`, `row.personName`, `reports.former_person`).
- **Custom stores:** a timesheet store should implement `FormerOwnerTimesheetRepositoryInterface`, or a deleted user's entries count as locked. A `removeImportedWhere()` `$keep` callback gets `personRef`, and `userId` may be null. Implement `FormerPersonTimeEntryRepositoryInterface` to use `FormerPersonTimeEntries`; without it deletes work as usual and the entries stay with no name.
- **SQLite:** with no `PRAGMA foreign_keys = ON` (DBAL's default, add `Doctrine\DBAL\Driver\AbstractSQLiteDriver\Middleware\EnableForeignKeys`), a deleted user's `user_id` dangles: the time stays, but `getUser()` then fails to load.

**Optional:** implement `ClientUserPrivacyProviderInterface` on your `client_api.profile_provider` to send `privacy` on `GET me`. Without it the key stays absent.

## To 1.14.0

From **1.13.0** (contract `timetrack-next` v1.1: calendar suggestions §6, `POST entries` and `resolve-keys` §6.6 / §10.3,
meetings API §22):

```bash
composer update nowo-tech/time-track-bundle
```

**Schema migration required (every host).** 1.14 adds three tables that are always mapped, whatever the configuration
(empty until calendar suggestions are enabled): `time_track_calendar_connections`, `time_track_calendar_suggestions` and
`time_track_calendar_rules`. Run `doctrine:migrations:diff` (the diff is exactly the statements below for the default
prefix) or apply the reference SQL of your platform. Replace `users` and `INT` with your user table and its primary-key
type (the host application: `INT`). On MySQL / MariaDB the new tables must use the collation of your `time_track_entries` table (the
`entry_id` foreign key needs the same one; the reference SQL uses `utf8mb4_unicode_ci`, like the host application and the demo; a
`doctrine:migrations:diff` uses your `doctrine.dbal.default_table_options`). No data is rewritten; the files are also in
`docs/sql/1.14.0/`, and the demo ships the MySQL one as
`demo/symfony8/migrations/Version20261107000000.php`. The meetings API adds no table.

<details><summary>MySQL 8 / MariaDB (docs/sql/1.14.0/mysql-up.sql)</summary>

```sql
-- TimeTrackBundle 1.14.0, MySQL 8 / MariaDB 10.6+ (default table prefix; replace `users` and INT with your user table and PK type, and utf8mb4_unicode_ci with the collation of your time_track_entries table: the entry_id foreign key needs the same one). Calendar suggestions (always mapped); the meetings API adds no table.
CREATE TABLE time_track_calendar_connections (id VARCHAR(36) NOT NULL, status VARCHAR(16) NOT NULL, consented_at DATETIME NOT NULL, last_sync_at DATETIME DEFAULT NULL, last_error_code VARCHAR(32) DEFAULT NULL, last_attempt_at DATETIME DEFAULT NULL, next_attempt_at DATETIME DEFAULT NULL, failure_count INT DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, scope_key VARCHAR(64) NOT NULL, provider VARCHAR(16) NOT NULL, mode VARCHAR(8) NOT NULL, credential_ref VARCHAR(128) DEFAULT NULL, consent_version VARCHAR(16) NOT NULL, user_id INT NOT NULL, INDEX idx_time_track_calendar_connections_due (mode, status, next_attempt_at), UNIQUE INDEX uniq_time_track_calendar_connections (user_id, scope_key, provider), INDEX IDX_12CE44F6A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
CREATE TABLE time_track_calendar_suggestions (id VARCHAR(36) NOT NULL, status VARCHAR(12) NOT NULL, created_at DATETIME NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, event_ref CHAR(64) NOT NULL, series_ref CHAR(64) DEFAULT NULL, group_key VARCHAR(48) DEFAULT NULL, task_id VARCHAR(36) NOT NULL, match_kind VARCHAR(8) NOT NULL, entry_id VARCHAR(36) DEFAULT NULL, connection_id VARCHAR(36) NOT NULL, user_id INT NOT NULL, INDEX idx_time_track_calendar_suggestions_user (user_id, status, starts_at), UNIQUE INDEX uniq_time_track_calendar_suggestions_ref (connection_id, event_ref), INDEX IDX_3C8E3EF7BA364942 (entry_id), INDEX IDX_3C8E3EF7DD03F01 (connection_id), INDEX IDX_3C8E3EF7A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
CREATE TABLE time_track_calendar_rules (id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, scope_key VARCHAR(64) NOT NULL, pattern VARCHAR(120) NOT NULL, task_id VARCHAR(36) NOT NULL, group_matches TINYINT DEFAULT 1 NOT NULL, user_id INT NOT NULL, INDEX idx_time_track_calendar_rules_user (user_id, scope_key), INDEX IDX_84F867CAA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
ALTER TABLE time_track_calendar_connections ADD CONSTRAINT FK_12CE44F6A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
ALTER TABLE time_track_calendar_suggestions ADD CONSTRAINT FK_3C8E3EF7BA364942 FOREIGN KEY (entry_id) REFERENCES time_track_entries (id) ON DELETE SET NULL;
ALTER TABLE time_track_calendar_suggestions ADD CONSTRAINT FK_3C8E3EF7DD03F01 FOREIGN KEY (connection_id) REFERENCES time_track_calendar_connections (id) ON DELETE CASCADE;
ALTER TABLE time_track_calendar_suggestions ADD CONSTRAINT FK_3C8E3EF7A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
ALTER TABLE time_track_calendar_rules ADD CONSTRAINT FK_84F867CAA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
```

Rollback:

```sql
-- Rollback to 1.13 (MySQL / MariaDB): drops the 1.14 calendar tables; 1.13 ignores them otherwise.
ALTER TABLE time_track_calendar_suggestions DROP FOREIGN KEY FK_3C8E3EF7BA364942;
ALTER TABLE time_track_calendar_suggestions DROP FOREIGN KEY FK_3C8E3EF7DD03F01;
ALTER TABLE time_track_calendar_suggestions DROP FOREIGN KEY FK_3C8E3EF7A76ED395;
ALTER TABLE time_track_calendar_rules DROP FOREIGN KEY FK_84F867CAA76ED395;
ALTER TABLE time_track_calendar_connections DROP FOREIGN KEY FK_12CE44F6A76ED395;
DROP TABLE time_track_calendar_suggestions;
DROP TABLE time_track_calendar_rules;
DROP TABLE time_track_calendar_connections;
```

</details>

<details><summary>PostgreSQL 13+ (docs/sql/1.14.0/postgresql-up.sql)</summary>

```sql
-- TimeTrackBundle 1.14.0, PostgreSQL 13+ (default table prefix; replace `users` and INT with your user table and PK type). Calendar suggestions (always mapped); the meetings API adds no table.
CREATE TABLE time_track_calendar_connections (id VARCHAR(36) NOT NULL, status VARCHAR(16) NOT NULL, consented_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, last_sync_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, last_error_code VARCHAR(32) DEFAULT NULL, last_attempt_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, next_attempt_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, failure_count INT DEFAULT 0 NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, scope_key VARCHAR(64) NOT NULL, provider VARCHAR(16) NOT NULL, mode VARCHAR(8) NOT NULL, credential_ref VARCHAR(128) DEFAULT NULL, consent_version VARCHAR(16) NOT NULL, user_id INT NOT NULL, PRIMARY KEY (id));
CREATE INDEX idx_time_track_calendar_connections_due ON time_track_calendar_connections (mode, status, next_attempt_at);
CREATE UNIQUE INDEX uniq_time_track_calendar_connections ON time_track_calendar_connections (user_id, scope_key, provider);
CREATE INDEX IDX_12CE44F6A76ED395 ON time_track_calendar_connections (user_id);
CREATE TABLE time_track_calendar_suggestions (id VARCHAR(36) NOT NULL, status VARCHAR(12) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, starts_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, ends_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, event_ref CHAR(64) NOT NULL, series_ref CHAR(64) DEFAULT NULL, group_key VARCHAR(48) DEFAULT NULL, task_id VARCHAR(36) NOT NULL, match_kind VARCHAR(8) NOT NULL, entry_id VARCHAR(36) DEFAULT NULL, connection_id VARCHAR(36) NOT NULL, user_id INT NOT NULL, PRIMARY KEY (id));
CREATE INDEX idx_time_track_calendar_suggestions_user ON time_track_calendar_suggestions (user_id, status, starts_at);
CREATE UNIQUE INDEX uniq_time_track_calendar_suggestions_ref ON time_track_calendar_suggestions (connection_id, event_ref);
CREATE INDEX IDX_3C8E3EF7BA364942 ON time_track_calendar_suggestions (entry_id);
CREATE INDEX IDX_3C8E3EF7DD03F01 ON time_track_calendar_suggestions (connection_id);
CREATE INDEX IDX_3C8E3EF7A76ED395 ON time_track_calendar_suggestions (user_id);
CREATE TABLE time_track_calendar_rules (id VARCHAR(36) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, scope_key VARCHAR(64) NOT NULL, pattern VARCHAR(120) NOT NULL, task_id VARCHAR(36) NOT NULL, group_matches BOOLEAN DEFAULT true NOT NULL, user_id INT NOT NULL, PRIMARY KEY (id));
CREATE INDEX idx_time_track_calendar_rules_user ON time_track_calendar_rules (user_id, scope_key);
CREATE INDEX IDX_84F867CAA76ED395 ON time_track_calendar_rules (user_id);
ALTER TABLE time_track_calendar_connections ADD CONSTRAINT FK_12CE44F6A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE time_track_calendar_suggestions ADD CONSTRAINT FK_3C8E3EF7BA364942 FOREIGN KEY (entry_id) REFERENCES time_track_entries (id) ON DELETE SET NULL NOT DEFERRABLE;
ALTER TABLE time_track_calendar_suggestions ADD CONSTRAINT FK_3C8E3EF7DD03F01 FOREIGN KEY (connection_id) REFERENCES time_track_calendar_connections (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE time_track_calendar_suggestions ADD CONSTRAINT FK_3C8E3EF7A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE time_track_calendar_rules ADD CONSTRAINT FK_84F867CAA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE;
```

Rollback:

```sql
-- Rollback to 1.13 (PostgreSQL): drops the 1.14 calendar tables; 1.13 ignores them otherwise.
ALTER TABLE time_track_calendar_suggestions DROP CONSTRAINT FK_3C8E3EF7BA364942;
ALTER TABLE time_track_calendar_suggestions DROP CONSTRAINT FK_3C8E3EF7DD03F01;
ALTER TABLE time_track_calendar_suggestions DROP CONSTRAINT FK_3C8E3EF7A76ED395;
ALTER TABLE time_track_calendar_rules DROP CONSTRAINT FK_84F867CAA76ED395;
ALTER TABLE time_track_calendar_connections DROP CONSTRAINT FK_12CE44F6A76ED395;
DROP TABLE time_track_calendar_suggestions;
DROP TABLE time_track_calendar_rules;
DROP TABLE time_track_calendar_connections;
```

</details>

<details><summary>SQLite 3.35+ (docs/sql/1.14.0/sqlite-up.sql)</summary>

```sql
-- TimeTrackBundle 1.14.0, SQLite 3.35+ (default table prefix; replace `users` with your user table). Foreign keys are declared inline. Calendar suggestions (always mapped); the meetings API adds no table.
CREATE TABLE time_track_calendar_connections (id VARCHAR(36) NOT NULL, status VARCHAR(16) NOT NULL, consented_at DATETIME NOT NULL, last_sync_at DATETIME DEFAULT NULL, last_error_code VARCHAR(32) DEFAULT NULL, last_attempt_at DATETIME DEFAULT NULL, next_attempt_at DATETIME DEFAULT NULL, failure_count INTEGER DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, scope_key VARCHAR(64) NOT NULL, provider VARCHAR(16) NOT NULL, mode VARCHAR(8) NOT NULL, credential_ref VARCHAR(128) DEFAULT NULL, consent_version VARCHAR(16) NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_12CE44F6A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE INDEX idx_time_track_calendar_connections_due ON time_track_calendar_connections (mode, status, next_attempt_at);
CREATE UNIQUE INDEX uniq_time_track_calendar_connections ON time_track_calendar_connections (user_id, scope_key, provider);
CREATE INDEX IDX_12CE44F6A76ED395 ON time_track_calendar_connections (user_id);
CREATE TABLE time_track_calendar_suggestions (id VARCHAR(36) NOT NULL, status VARCHAR(12) NOT NULL, created_at DATETIME NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, event_ref CHAR(64) NOT NULL, series_ref CHAR(64) DEFAULT NULL, group_key VARCHAR(48) DEFAULT NULL, task_id VARCHAR(36) NOT NULL, match_kind VARCHAR(8) NOT NULL, entry_id VARCHAR(36) DEFAULT NULL, connection_id VARCHAR(36) NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_3C8E3EF7BA364942 FOREIGN KEY (entry_id) REFERENCES time_track_entries (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3C8E3EF7DD03F01 FOREIGN KEY (connection_id) REFERENCES time_track_calendar_connections (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_3C8E3EF7A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE INDEX idx_time_track_calendar_suggestions_user ON time_track_calendar_suggestions (user_id, status, starts_at);
CREATE UNIQUE INDEX uniq_time_track_calendar_suggestions_ref ON time_track_calendar_suggestions (connection_id, event_ref);
CREATE INDEX IDX_3C8E3EF7BA364942 ON time_track_calendar_suggestions (entry_id);
CREATE INDEX IDX_3C8E3EF7DD03F01 ON time_track_calendar_suggestions (connection_id);
CREATE INDEX IDX_3C8E3EF7A76ED395 ON time_track_calendar_suggestions (user_id);
CREATE TABLE time_track_calendar_rules (id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, scope_key VARCHAR(64) NOT NULL, pattern VARCHAR(120) NOT NULL, task_id VARCHAR(36) NOT NULL, group_matches BOOLEAN DEFAULT 1 NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_84F867CAA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE INDEX idx_time_track_calendar_rules_user ON time_track_calendar_rules (user_id, scope_key);
CREATE INDEX IDX_84F867CAA76ED395 ON time_track_calendar_rules (user_id);
```

Rollback:

```sql
-- Rollback to 1.13 (SQLite 3.35+): drops the 1.14 calendar tables; 1.13 ignores them otherwise.
DROP TABLE time_track_calendar_suggestions;
DROP TABLE time_track_calendar_rules;
DROP TABLE time_track_calendar_connections;
```

</details>

**Calendar suggestions are off by default** (`calendar.enabled: false`). To turn them on, implement and configure:

- `Calendar\TaskKeyResolverInterface` (`calendar.task_key_resolver`, required): which task keys a title carries and the
  tasks they mean in a tenant scope (the host application: `#<first 8 hex of the task UUID>` and task URLs, Q-B8);
- `Calendar\CalendarCredentialProviderInterface` (`calendar.credential_provider`, required for `modes: [server]`): a
  short-lived access token per sync from your encrypted store, `revoke()` (delete the token, revoke the grant) and the
  *Connect* URL of your OAuth flow (Q-B9). The bundle never stores a token;
- record each user's consent with `Calendar\CalendarConnectionService::connect()` after your OAuth flow (and revoke it
  with `revoke()`, which calls your `revoke()` first);
- install `symfony/http-client` (now a `suggest`): the Google / Microsoft adapters use the framework `http_client`
  (without it a sync fails with `no_http_client`);
- schedule `nowo:time-track:calendar:sync` (e.g. every 15 minutes): it syncs due connections only inside their owner's
  working hours (`ClientUserProfileProviderInterface::getWorkingHours()`; unknown hours are never inside) and purges
  expired suggestions.

Your `TaskKeyResolverInterface::extractKeys()` receives titles of at most 1024 characters from anyone who can invite the
user: use linear-time matching (no backtracking regex). On account erasure call
`CalendarConnectionService::revokeAllFor($user)` before deleting the user (the cascade does not call your `revoke()`).
Rotating `kernel.secret` changes the event references: dismissed events are suggested once more.

OAuth scopes (least privilege): Google `https://www.googleapis.com/auth/calendar.events.readonly`, Microsoft
`Calendars.ReadBasic` + `offline_access`. Only the **primary** calendar is read, `calendar.lookback_days` (14) back, and
only events whose title carries a resolvable key or matches a user rule become suggestions; nothing else of an event is
stored (no title, description, attendees, location, link or provider id — only keyed HMAC references). Delete the user's
connections with their account (FK `ON DELETE CASCADE`) and call your own token revoke on account erasure.

**Personal data.** Add `Calendar\CalendarPersonalDataExporter::export($userId)` (connections without the credential
reference, rules, suggestions) to your personal-data export next to the timesheet exporter.

**New events**: `nowo_time_track.calendar.connection_changed` (`CalendarConnectionChangedEvent`),
`nowo_time_track.calendar.sync_finished` (`CalendarSyncFinishedEvent`) and
`nowo_time_track.calendar.suggestion_decided` (`CalendarSuggestionDecidedEvent`): ids, codes, counts and the consent
version only, for your audit rows (`time_track.calendar.*`). `nowo_time_track.time_entry.created`
(`TimeEntryCreatedEvent`) fires for entries created without a timer (`POST entries`, accepted suggestions): update the
TaskBoard bundle to the patch that listens to it so task totals include them.

**Manual entries are off by default** (`manual_entries.enabled: false`). With it on, `POST /api/time-track/entries`
creates `manual` / `calendar` entries (≤ 24 h, not in the future, at most `manual_entries.max_age_days` old, no overlap,
period lock). A host replacement of `TimeEntryRepositoryInterface` may implement
`OverlappingTimeEntryRepositoryInterface` for an exact overlap query; without it the overlap check reads the two days
before the new entry.

**Concurrency.** Entries without a timer and accepted suggestions are written under a per-user row lock
(`SELECT … FOR UPDATE` on your user row, inside a short transaction). A host replacement of `TimeEntryRepositoryInterface`
should implement `UserSerialisedTimeEntryRepositoryInterface` too (without it the overlap check can race). A user the
entity manager does not manage is locked by id through the mapped user class; when no row can be locked a warning is
logged. **Your callbacks that run inside that lock must stay quick and must not write to tables that reference the user
row from another connection:** `TimesheetScopeProviderInterface::scopeKeyForTask()`, `TaskAccessCheckerInterface` /
the task provider's `findForUser()` (before the lock), and listeners of `nowo_time_track.period_lock.refused` (on
PostgreSQL the lock also blocks concurrent inserts that reference the same user). Listeners of
`nowo_time_track.time_entry.created` and `nowo_time_track.calendar.suggestion_decided` run after the commit; their
exceptions are logged and do not undo anything. The `Idempotency-Key` answer of `POST entries` is stored after the
commit.

**Meetings API (spec 210) is off by default** (`meetings.enabled: false`) and adds no table. Implement
`Meeting\MeetingProviderInterface` over your meeting read model and set `meetings.provider` ([MEETINGS.md](MEETINGS.md));
optionally `meetings.links_calendars_route` for `GET me.links.calendars`. Clients need the new **`meetings:read`** scope
(explicit grant: existing desktops re-consent once in the device flow). `GET me` gains `features.meetings`, `meetings`
and `links`.

**Client API (additive).** New scopes `entries:write`, `suggestions:read`, `suggestions:write` are never granted by
default (as for the 1.13 scopes): request them in the device flow. New routes (404 while their feature is off):
`calendar/connections` (GET, and DELETE `/{id}`), `suggestions`, `suggestions/accept`, `suggestions/dismiss`,
`suggestions/resolve-keys` (keys of tasks the user cannot track are left out), `POST entries`, `me/meetings`. CORS
preflights now allow `DELETE` and the `Idempotency-Key` header. `GET me.features.calendar_suggestions` and
`features.manual_entries` become real. `timer/switch` and `timer/start` accept `metadata: {origin: "meeting"}` (*Track
the meeting*); `TimerService::switchTo()` has a new optional `$metadata` argument.

## To 1.13.0

From **1.12.0** (contract `timetrack-next` v1.0):

```bash
composer update nowo-tech/time-track-bundle
```

**Schema migration required (every host).** 1.13 adds one nullable column to `time_track_entries` and three tables
that are always mapped, whatever the configuration (empty until timesheets are enabled): `time_track_timesheets`,
`time_track_timesheet_events` (audit trail) and `time_track_balance_ledger`. Run `doctrine:migrations:diff` (the diff
is exactly the statements below for the default prefix) or apply the reference SQL of your platform. Replace `users`
and `INT` with your user table and its primary-key type (the host application: `INT`). The names `IDX_…` / `FK_…` are the ones
Doctrine derives for the default `time_track_` prefix; with another prefix, let `doctrine:migrations:diff` name them.
No data is rewritten; the files are also in `docs/sql/1.13.0/`, and the demo ships the MySQL one as
`demo/symfony8/migrations/Version20261106000000.php`.

<details><summary>MySQL 8 / MariaDB (docs/sql/1.13.0/mysql-up.sql)</summary>

```sql
-- TimeTrackBundle 1.13.0, MySQL 8 / MariaDB 10.6+ (default table prefix; replace `users` and INT with your user table and PK type).
ALTER TABLE time_track_entries ADD scope_key VARCHAR(64) DEFAULT NULL;
CREATE INDEX idx_time_track_entries_user_scope_started ON time_track_entries (user_id, scope_key, started_at);
CREATE TABLE time_track_timesheets (id VARCHAR(36) NOT NULL, period_kind VARCHAR(8) NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, status VARCHAR(16) NOT NULL, locked_at DATETIME DEFAULT NULL, lock_reason VARCHAR(16) DEFAULT NULL, submitted_at DATETIME DEFAULT NULL, submitted_by_ref VARCHAR(64) DEFAULT NULL, decided_at DATETIME DEFAULT NULL, decided_by_ref VARCHAR(64) DEFAULT NULL, decision_comment VARCHAR(1000) DEFAULT NULL, totals JSON DEFAULT NULL, entries_hash CHAR(64) DEFAULT NULL, head_hash CHAR(64) DEFAULT NULL, version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, owner_ref VARCHAR(64) NOT NULL, scope_key VARCHAR(64) NOT NULL, timezone VARCHAR(64) NOT NULL, user_id INT DEFAULT NULL, INDEX idx_time_track_timesheets_queue (scope_key, status, period_start), INDEX idx_time_track_timesheets_lock (user_id, scope_key, locked_at, period_end), UNIQUE INDEX uniq_time_track_timesheets_period (user_id, scope_key, period_kind, period_start), INDEX IDX_B3267224A76ED395 (user_id), PRIMARY KEY (id));
CREATE TABLE time_track_timesheet_events (id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, hash CHAR(64) NOT NULL, seq INT NOT NULL, action VARCHAR(24) NOT NULL, from_status VARCHAR(16) NOT NULL, to_status VARCHAR(16) NOT NULL, actor_ref VARCHAR(64) DEFAULT NULL, actor_role VARCHAR(16) NOT NULL, client VARCHAR(16) NOT NULL, prev_hash CHAR(64) DEFAULT NULL, comment VARCHAR(1000) DEFAULT NULL, entries_hash CHAR(64) DEFAULT NULL, totals JSON DEFAULT NULL, timesheet_id VARCHAR(36) NOT NULL, UNIQUE INDEX uniq_time_track_timesheet_events_seq (timesheet_id, seq), INDEX IDX_6F44086ABDD46BE (timesheet_id), PRIMARY KEY (id));
CREATE TABLE time_track_balance_ledger (id VARCHAR(36) NOT NULL, effective_date DATE NOT NULL, created_at DATETIME NOT NULL, hash CHAR(64) NOT NULL, purged_before DATE DEFAULT NULL, owner_ref VARCHAR(64) NOT NULL, scope_key VARCHAR(64) NOT NULL, kind VARCHAR(24) NOT NULL, seconds INT NOT NULL, prev_hash CHAR(64) DEFAULT NULL, reason VARCHAR(500) DEFAULT NULL, reverses_id VARCHAR(36) DEFAULT NULL, actor_ref VARCHAR(64) DEFAULT NULL, timesheet_id VARCHAR(36) DEFAULT NULL, user_id INT DEFAULT NULL, INDEX idx_time_track_balance_ledger_user (user_id, scope_key, effective_date), INDEX idx_time_track_balance_ledger_timesheet (timesheet_id), INDEX idx_time_track_balance_ledger_reverses (reverses_id), UNIQUE INDEX uniq_time_track_balance_ledger_chain (owner_ref, scope_key, prev_hash), INDEX IDX_24B61F4DA76ED395 (user_id), PRIMARY KEY (id));
ALTER TABLE time_track_timesheets ADD CONSTRAINT FK_B3267224A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL;
ALTER TABLE time_track_timesheet_events ADD CONSTRAINT FK_6F44086ABDD46BE FOREIGN KEY (timesheet_id) REFERENCES time_track_timesheets (id) ON DELETE CASCADE;
ALTER TABLE time_track_balance_ledger ADD CONSTRAINT FK_24B61F4DABDD46BE FOREIGN KEY (timesheet_id) REFERENCES time_track_timesheets (id) ON DELETE SET NULL;
ALTER TABLE time_track_balance_ledger ADD CONSTRAINT FK_24B61F4DA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL;
```

Rollback:

```sql
-- Rollback to 1.12 (MySQL / MariaDB): drops the 1.13 tables and the entry scope; 1.12 ignores them otherwise.
ALTER TABLE time_track_balance_ledger DROP FOREIGN KEY FK_24B61F4DABDD46BE;
ALTER TABLE time_track_balance_ledger DROP FOREIGN KEY FK_24B61F4DA76ED395;
ALTER TABLE time_track_timesheet_events DROP FOREIGN KEY FK_6F44086ABDD46BE;
ALTER TABLE time_track_timesheets DROP FOREIGN KEY FK_B3267224A76ED395;
DROP TABLE time_track_balance_ledger;
DROP TABLE time_track_timesheet_events;
DROP TABLE time_track_timesheets;
DROP INDEX idx_time_track_entries_user_scope_started ON time_track_entries;
ALTER TABLE time_track_entries DROP scope_key;
```

</details>

<details><summary>PostgreSQL 13+ (docs/sql/1.13.0/postgresql-up.sql)</summary>

```sql
-- TimeTrackBundle 1.13.0, PostgreSQL 13+ (default table prefix; replace `users` and INT with your user table and PK type).
ALTER TABLE time_track_entries ADD scope_key VARCHAR(64) DEFAULT NULL;
CREATE INDEX idx_time_track_entries_user_scope_started ON time_track_entries (user_id, scope_key, started_at);
CREATE TABLE time_track_timesheets (id VARCHAR(36) NOT NULL, period_kind VARCHAR(8) NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, status VARCHAR(16) NOT NULL, locked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, lock_reason VARCHAR(16) DEFAULT NULL, submitted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, submitted_by_ref VARCHAR(64) DEFAULT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, decided_by_ref VARCHAR(64) DEFAULT NULL, decision_comment VARCHAR(1000) DEFAULT NULL, totals JSON DEFAULT NULL, entries_hash CHAR(64) DEFAULT NULL, head_hash CHAR(64) DEFAULT NULL, version INT DEFAULT 1 NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, owner_ref VARCHAR(64) NOT NULL, scope_key VARCHAR(64) NOT NULL, timezone VARCHAR(64) NOT NULL, user_id INT DEFAULT NULL, PRIMARY KEY (id));
CREATE INDEX idx_time_track_timesheets_queue ON time_track_timesheets (scope_key, status, period_start);
CREATE INDEX idx_time_track_timesheets_lock ON time_track_timesheets (user_id, scope_key, locked_at, period_end);
CREATE UNIQUE INDEX uniq_time_track_timesheets_period ON time_track_timesheets (user_id, scope_key, period_kind, period_start);
CREATE INDEX IDX_B3267224A76ED395 ON time_track_timesheets (user_id);
CREATE TABLE time_track_timesheet_events (id VARCHAR(36) NOT NULL, occurred_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, hash CHAR(64) NOT NULL, seq INT NOT NULL, action VARCHAR(24) NOT NULL, from_status VARCHAR(16) NOT NULL, to_status VARCHAR(16) NOT NULL, actor_ref VARCHAR(64) DEFAULT NULL, actor_role VARCHAR(16) NOT NULL, client VARCHAR(16) NOT NULL, prev_hash CHAR(64) DEFAULT NULL, comment VARCHAR(1000) DEFAULT NULL, entries_hash CHAR(64) DEFAULT NULL, totals JSON DEFAULT NULL, timesheet_id VARCHAR(36) NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX uniq_time_track_timesheet_events_seq ON time_track_timesheet_events (timesheet_id, seq);
CREATE INDEX IDX_6F44086ABDD46BE ON time_track_timesheet_events (timesheet_id);
CREATE TABLE time_track_balance_ledger (id VARCHAR(36) NOT NULL, effective_date DATE NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, hash CHAR(64) NOT NULL, purged_before DATE DEFAULT NULL, owner_ref VARCHAR(64) NOT NULL, scope_key VARCHAR(64) NOT NULL, kind VARCHAR(24) NOT NULL, seconds INT NOT NULL, prev_hash CHAR(64) DEFAULT NULL, reason VARCHAR(500) DEFAULT NULL, reverses_id VARCHAR(36) DEFAULT NULL, actor_ref VARCHAR(64) DEFAULT NULL, timesheet_id VARCHAR(36) DEFAULT NULL, user_id INT DEFAULT NULL, PRIMARY KEY (id));
CREATE INDEX idx_time_track_balance_ledger_user ON time_track_balance_ledger (user_id, scope_key, effective_date);
CREATE INDEX idx_time_track_balance_ledger_timesheet ON time_track_balance_ledger (timesheet_id);
CREATE INDEX idx_time_track_balance_ledger_reverses ON time_track_balance_ledger (reverses_id);
CREATE UNIQUE INDEX uniq_time_track_balance_ledger_chain ON time_track_balance_ledger (owner_ref, scope_key, prev_hash);
CREATE INDEX IDX_24B61F4DA76ED395 ON time_track_balance_ledger (user_id);
ALTER TABLE time_track_timesheets ADD CONSTRAINT FK_B3267224A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE;
ALTER TABLE time_track_timesheet_events ADD CONSTRAINT FK_6F44086ABDD46BE FOREIGN KEY (timesheet_id) REFERENCES time_track_timesheets (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE time_track_balance_ledger ADD CONSTRAINT FK_24B61F4DABDD46BE FOREIGN KEY (timesheet_id) REFERENCES time_track_timesheets (id) ON DELETE SET NULL NOT DEFERRABLE;
ALTER TABLE time_track_balance_ledger ADD CONSTRAINT FK_24B61F4DA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE;
```

Rollback:

```sql
-- Rollback to 1.12 (PostgreSQL): drops the 1.13 tables and the entry scope; 1.12 ignores them otherwise.
ALTER TABLE time_track_balance_ledger DROP CONSTRAINT FK_24B61F4DABDD46BE;
ALTER TABLE time_track_balance_ledger DROP CONSTRAINT FK_24B61F4DA76ED395;
ALTER TABLE time_track_timesheet_events DROP CONSTRAINT FK_6F44086ABDD46BE;
ALTER TABLE time_track_timesheets DROP CONSTRAINT FK_B3267224A76ED395;
DROP TABLE time_track_balance_ledger;
DROP TABLE time_track_timesheet_events;
DROP TABLE time_track_timesheets;
DROP INDEX idx_time_track_entries_user_scope_started;
ALTER TABLE time_track_entries DROP scope_key;
```

</details>

<details><summary>SQLite 3.35+ (docs/sql/1.13.0/sqlite-up.sql)</summary>

```sql
-- TimeTrackBundle 1.13.0, SQLite 3.35+ (default table prefix; replace `users` with your user table). Foreign keys are declared inline.
ALTER TABLE time_track_entries ADD COLUMN scope_key VARCHAR(64) DEFAULT NULL;
CREATE INDEX idx_time_track_entries_user_scope_started ON time_track_entries (user_id, scope_key, started_at);
CREATE TABLE time_track_timesheets (id VARCHAR(36) NOT NULL, period_kind VARCHAR(8) NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, status VARCHAR(16) NOT NULL, locked_at DATETIME DEFAULT NULL, lock_reason VARCHAR(16) DEFAULT NULL, submitted_at DATETIME DEFAULT NULL, submitted_by_ref VARCHAR(64) DEFAULT NULL, decided_at DATETIME DEFAULT NULL, decided_by_ref VARCHAR(64) DEFAULT NULL, decision_comment VARCHAR(1000) DEFAULT NULL, totals CLOB DEFAULT NULL, entries_hash CHAR(64) DEFAULT NULL, head_hash CHAR(64) DEFAULT NULL, version INTEGER DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, owner_ref VARCHAR(64) NOT NULL, scope_key VARCHAR(64) NOT NULL, timezone VARCHAR(64) NOT NULL, user_id INTEGER DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_B3267224A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE INDEX idx_time_track_timesheets_queue ON time_track_timesheets (scope_key, status, period_start);
CREATE INDEX idx_time_track_timesheets_lock ON time_track_timesheets (user_id, scope_key, locked_at, period_end);
CREATE UNIQUE INDEX uniq_time_track_timesheets_period ON time_track_timesheets (user_id, scope_key, period_kind, period_start);
CREATE INDEX IDX_B3267224A76ED395 ON time_track_timesheets (user_id);
CREATE TABLE time_track_timesheet_events (id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, hash CHAR(64) NOT NULL, seq INTEGER NOT NULL, "action" VARCHAR(24) NOT NULL, from_status VARCHAR(16) NOT NULL, to_status VARCHAR(16) NOT NULL, actor_ref VARCHAR(64) DEFAULT NULL, actor_role VARCHAR(16) NOT NULL, client VARCHAR(16) NOT NULL, prev_hash CHAR(64) DEFAULT NULL, comment VARCHAR(1000) DEFAULT NULL, entries_hash CHAR(64) DEFAULT NULL, totals CLOB DEFAULT NULL, timesheet_id VARCHAR(36) NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_6F44086ABDD46BE FOREIGN KEY (timesheet_id) REFERENCES time_track_timesheets (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE UNIQUE INDEX uniq_time_track_timesheet_events_seq ON time_track_timesheet_events (timesheet_id, seq);
CREATE INDEX IDX_6F44086ABDD46BE ON time_track_timesheet_events (timesheet_id);
CREATE TABLE time_track_balance_ledger (id VARCHAR(36) NOT NULL, effective_date DATE NOT NULL, created_at DATETIME NOT NULL, hash CHAR(64) NOT NULL, purged_before DATE DEFAULT NULL, owner_ref VARCHAR(64) NOT NULL, scope_key VARCHAR(64) NOT NULL, kind VARCHAR(24) NOT NULL, seconds INTEGER NOT NULL, prev_hash CHAR(64) DEFAULT NULL, reason VARCHAR(500) DEFAULT NULL, reverses_id VARCHAR(36) DEFAULT NULL, actor_ref VARCHAR(64) DEFAULT NULL, timesheet_id VARCHAR(36) DEFAULT NULL, user_id INTEGER DEFAULT NULL, PRIMARY KEY (id), CONSTRAINT FK_24B61F4DABDD46BE FOREIGN KEY (timesheet_id) REFERENCES time_track_timesheets (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_24B61F4DA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE INDEX idx_time_track_balance_ledger_user ON time_track_balance_ledger (user_id, scope_key, effective_date);
CREATE INDEX idx_time_track_balance_ledger_timesheet ON time_track_balance_ledger (timesheet_id);
CREATE INDEX idx_time_track_balance_ledger_reverses ON time_track_balance_ledger (reverses_id);
CREATE UNIQUE INDEX uniq_time_track_balance_ledger_chain ON time_track_balance_ledger (owner_ref, scope_key, prev_hash);
CREATE INDEX IDX_24B61F4DA76ED395 ON time_track_balance_ledger (user_id);
```

Rollback:

```sql
-- Rollback to 1.12 (SQLite 3.35+): drops the 1.13 tables and the entry scope; 1.12 ignores them otherwise.
DROP TABLE time_track_balance_ledger;
DROP TABLE time_track_timesheet_events;
DROP TABLE time_track_timesheets;
DROP INDEX idx_time_track_entries_user_scope_started;
ALTER TABLE time_track_entries DROP COLUMN scope_key;
```

</details>

Rollback in general: drop the three tables and the column; 1.12 ignores them otherwise.

**Optional triggers (append-only audit).** The bundle never updates or deletes audit rows except through the retention
purge. Hosts that want the database to enforce it (spec `198` FR-017 pattern) MAY add triggers that refuse `UPDATE` on
`time_track_timesheet_events` / `time_track_balance_ledger` and `DELETE` for every database user but the one that runs
`nowo:time-track:timesheets:purge`. The bundle does not create them (privileges vary).

**`scope_key` back-fill (with timesheets on).** New entries get the tenant scope of their task at write time. Entries
recorded before 1.13 have none until you run (idempotent, resumable, keyset by id):

```bash
php bin/console nowo:time-track:entries:backfill-scope --dry-run
php bin/console nowo:time-track:entries:backfill-scope --batch=500
```

Entries the scope provider cannot place stay without a scope: they belong to no timesheet and are shown to their owner
only, as *unassigned*.

**Hosts that write entries themselves MUST call the period lock.** With timesheets on, every bundle write path refuses
time in a locked or submitted period (`PeriodLockedException` → 409 `period_locked` with `lockedThrough`,
`PeriodSubmittedException` → 409 `period_submitted`): backdated `timer/start`, `timer/switch`, idle decisions,
`ImportedTimeEntryWriter` (new outcome `locked`, counted in `ImportedTimeEntryBatchResult::$locked`), imported-entry
removals (single `remove()` throws; bulk `removeForTasks()` / `removeForBoard()` / `removeForSource()` keep the locked
entries; `removeForUser()` — account erasure — is not blocked), `TeamAccessGuard::canEditEntry()` /
`canDeleteImportedEntry()` (false whatever a `TimeEntryAccessCheckEvent` listener grants). Code that inserts or edits
`TimeEntry` rows directly must call `PeriodLockGuard::assertWritable($user, $scopeKey, $instant, WriteKind::…)` first.
Retention purges are never blocked. With timesheets off nothing changes and no query is made.

**Client API (additive).** New scopes `workday:read`, `workday:write`, `balance:read`, `timesheet:read`,
`timesheet:write` are never granted by default: a token without stored scopes (issued before 1.9) and a login whose
`ClientAuthResult` names none keep the four pre-1.13 scopes (before 1.13 "no scopes" meant "every scope"; with the new
scopes that would have widened old tokens). Grant them explicitly (device flow `scopes`, or your authenticator). `GET me`
gains `features.timesheets`, `balance`, `calendar_suggestions`, `manual_entries`, `task_effort` and `timesheet`;
`features.workday` is real. Entries gain `scopeKey` and `locked`, the CSV export gains `scope_key` and `locked` columns
(appended), tasks and timers gain `estimateSeconds`, `loggedSeconds`, `remainingSeconds`. Clients that compare whole
payloads must accept the new keys. The host application: wire the new routes (`config/routes.yaml` imports the loader, nothing to do
there) and implement `Workday\WorkdayProviderInterface` for spec 198 (`client_api.workday_provider`).

**Task effort.** Let your task provider fill `TaskReference::$estimateSeconds` (TaskBoard `estimatedMinutes × 60`); the
bundle sums `loggedSeconds` from its entries unless the provider gives `TaskReference::$loggedSeconds`. It is the caller's
own time; the total of every user is shown only to users your listener on `nowo_time_track.task_effort.access_check`
grants (those who can manage the task; denied by default, see SECURITY). Tasks and timers carry `loggedSecondsScope`
(`own` / `all`) so clients can say whose time the figure counts; a provider that fills `loggedSeconds` is labelled by the
same rule. Ledger refusals (`LedgerRefusedException::errorCode()`) now have `timesheet.error.<code>` messages too.

**Timesheet web actions (CSRF).** `TimesheetFormHandler` verifies the CSRF token itself and refuses every post when no
CSRF token manager exists: keep `framework.csrf_protection` enabled (`symfony/security-csrf`). The decision forms now
carry hidden `scope` and `period` fields; owner submit / withdraw act on the actor's own period.

**Rate limits and personal data.** Put a per-actor `RateLimiter` on your ledger (and decision) routes: the bundle does not
limit web ledger writes in 1.13. Add `Timesheet\TimesheetPersonalDataExporter::export($ownerRef)` to your personal-data
export (timesheets, their audit rows and the ledger).

**Balance bounds.** `working_time.balance.start_date` is honoured for at most 3660 days before the end of a range; beyond
that no balance is computed (warning `balance_span_exceeded`) until a locked timesheet or a later start date shortens the
span. `GET timesheets?period=` answers 404 for keys after the next period or outside 2000–2099, and only the current and
previous periods get a stored row when viewed.

**UiKit 2.29.** `nowo-tech/ui-kit-bundle` is now `^2.29` (dialog anatomy of the components). Run
`composer update nowo-tech/ui-kit-bundle` if your lock is older.

**Components instead of overrides.** Build the *My timesheet*, *Approvals* and *Balance* pages from
`nowo_time_track_component()` and post their forms to your routes, handled by `Timesheet\TimesheetFormHandler`
([WORKING-TIME.md](WORKING-TIME.md#components-no-template-overrides)).

**`TimeEntrySource` has two new cases**, `manual` and `calendar` (live, editable; their write paths arrive in 1.14). A
host `match` over the enum without a default arm must add them.

**Bulk removals with timesheets on** need the entry store to implement `FilteredImportedTimeEntryRepositoryInterface`
(the bundle's Doctrine store does). A host replacement of `TimeEntryRepositoryInterface` that only implements
`ImportedTimeEntryRepositoryInterface` makes `removeForTasks()` / `removeForBoard()` / `removeForSource()` throw
`LogicException` (fail closed) while timesheets are on.

## To 1.12.0

From **1.11.0**:

```bash
composer update nowo-tech/time-track-bundle
```

No schema change, no configuration change.

**`GET me.workingHours` is normalised.** If your `ClientUserProfileProviderInterface::getWorkingHours()` returns the
documented 1.9 `days` shape, the clients now receive it as `slots` (before, they could not read it and treated it as
"outside working hours"). The `slots` shape is also accepted and is the recommended one. Check that your value is valid:
an unknown or non-canonical time zone (`europe/madrid`), a string day (`"1"`), a bad time (`" 9:00"`, `09:00:00`),
`from` = `to` (`00:00`–`00:00` does not mean "all day"), more than 100 ranges or a missing `slots` / `days` key is now
sent as `{timezone, slots: []}` (fail closed: never inside working hours, so the clients send no notifications limited
to working hours) and logged as a `warning` with the reason, instead of being passed through. `null` is sent only when
your provider returns `null` (unknown). Overnight ranges are split at
midnight and overlapping ones merged ([CLIENT-API](CLIENT-API.md#working-hours-normalised-since-112)).

**`GET me.daysOff` (new, optional).** Always present, `null` by default. To publish holidays and vacations, let your
profile provider also implement `ClientUserDaysOffProviderInterface`:

```php
public function getDaysOff(UserInterface $user, DateTimeImmutable $from, DateTimeImmutable $to): ?array
{
    // $from = start of today, $to = end of today + 60 days, in the user's working-hours time zone.
    return [
        ['date' => '2026-12-08', 'kind' => 'holiday', 'label' => 'Inmaculada Concepción'],
        ['date' => '2026-12-28', 'kind' => 'vacation'],
    ];
}
```

Dates are local `YYYY-MM-DD` in that time zone; `kind` is `holiday` or `vacation` (any case); `label` is optional plain
text (cleaned of control / bidi / zero-width characters, cut to 80 grapheme clusters; do not HTML-escape it). A
malformed entry is dropped alone and logged as a `warning`; a value that is not a list is sent as `null`. The method runs
on every `GET me`: cache it if it reads a calendar service.

**Privacy.** Labels reach the user's devices and are stored there. Send public holiday names only, `null` for
vacations, and never a leave reason. TimeTrack Desktop 0.5.0+ (unreleased) reads `daysOff`; the extension ignores it. A class implementing
`ClientUserProfileProviderInterface` keeps working unchanged.

**Imported entries (audit follow-ups).**

- `ImportedTimeEntryRepositoryInterface` is now the service `TimeEntryRepositoryInterface` resolves to (your
  replacement or decorator), no longer the raw Doctrine store. If you replace or decorate `TimeEntryRepositoryInterface`
  and read imported entries, implement `ImportedTimeEntryRepositoryInterface` on that service (a decorator delegates
  the methods) — getting the interface otherwise throws `LogicException` — or alias the interface yourself.
- A masked imported entry (`taskVisible: false`) now has `description: null` in the client API and an empty CSV
  `description` cell. Host lists that call `toArray(false, …)` get the same.
- The writer refuses `startedAt` before 1970 (`startedAt` / `too_old`) and `endedAt` more than one day in the future
  (`endedAt` / `future`). Skip or fix such rows before `upsertMany()`.
- After `remove*()` (DQL bulk deletes), entries of the removed rows that your entity manager had loaded are detached.
  Do not keep using `TimeEntry` objects of removed rows.
- The masked title is translated into the user's language only when the bundle ships it (`de`, `en`, `es`, `fr`, `it`,
  `nl`, `pt`); otherwise the translator's default locale is used.
- Optional: let your task provider implement `Integration\BatchTaskProviderInterface::filterTrackable()` so masking
  makes one call per entry owner (large exports).

## To 1.11.0

**Schema (every host).** Additive and nullable; existing rows are unchanged. Doctrine hosts run
`doctrine:migrations:diff`; the diff must be exactly this (table name without your `table_prefix`):

```sql
-- MySQL / MariaDB
ALTER TABLE time_track_entries
  ADD external_source VARCHAR(64) DEFAULT NULL, ADD external_id VARCHAR(128) DEFAULT NULL,
  ADD billable TINYINT(1) DEFAULT NULL, ADD description LONGTEXT DEFAULT NULL;
CREATE UNIQUE INDEX uniq_time_track_entries_external ON time_track_entries (external_source, external_id);
CREATE INDEX idx_time_track_entries_source ON time_track_entries (source);
CREATE INDEX time_track_entries_ended_idx ON time_track_entries (ended_at, id);
-- PostgreSQL: BOOLEAN / TEXT. SQLite: one ADD COLUMN per column, BOOLEAN / CLOB.
```

**`time_track_entries_ended_idx` already exists?** the host application added it in its own migration (`Version20261121090000`)
with the same name and columns, so for the host application the diff has no `CREATE INDEX` for it: keep that migration as it is.
If **your** host created an equivalent index under **another name**, the diff creates a second one. Either drop yours
in the same migration (`DROP INDEX <name> ON time_track_entries;` on MySQL, `DROP INDEX <name>;` on PostgreSQL /
SQLite), or rename it when it already has the columns `(ended_at, id)` (`ALTER TABLE time_track_entries RENAME INDEX
<name> TO time_track_entries_ended_idx` on MySQL 8, `ALTER INDEX <name> RENAME TO time_track_entries_ended_idx` on
PostgreSQL) and remove the `CREATE INDEX` line. A single-column `(ended_at)` index is covered by the new one: drop it.

A reference migration (MySQL) ships in the demo: `demo/symfony8/migrations/Version20261105000000.php`.

**Downgrade.** 1.10 cannot hydrate `source = 'import'` (`TimeEntrySource::from()` throws): delete the imported rows
(`DELETE FROM time_track_entries WHERE source = 'import'`) before going back. The columns and indexes can stay.

**Code.**

- `TimeEntrySource` has a new case `Import`: an exhaustive `match` on it must handle `import`.
- `TimeEntry::toArray()` has more keys (`billable`, `description`, `readOnly`, `taskVisible`); the CSV export has
  three more columns at the end. Positional CSV readers keep working.
- Live-time logic in the host (overlap checks, working-hours registers, correction windows, forgotten-timer stoppers,
  clock-in links) must read **live entries only**: `TimeEntrySource::isLive()` or
  `ImportedTimeEntryRepositoryInterface::findLiveByUserAndPeriod()`, or set
  `TimeEntryListQueryEvent::setIncludeImported(false)`.
- Retention purges (yours, or the bundle's later) must skip `TimeEntryRetentionPolicy::excludedSources()` (imported
  entries are kept as history unless `retention.include_imported: true`).
- **Deleting tasks or boards never deletes tracked time** (owner rule 2026-11-05). `removeForTasks()` /
  `removeForBoard()` / `remove()` are for an **explicit manager action** on imported time only; do not call them from
  a task or board deletion. Account erasure may call `removeForUser()`.
- `GET me` has a new key `locale` (string or null). To fill it, let your `client_api.profile_provider` service also
  implement `Client\ClientUserLocaleProviderInterface`; otherwise the user's `getLocale()` is used when it exists.
- `upsertMany()` refuses a batch with two rows for the same `(externalSource, externalId)` (`rows` / `duplicate`):
  send each identity once per call.
- Concurrent imports: a unique violation is retried once in the writer only with a `ManagerRegistry` and outside any
  host transaction; otherwise `UniqueConstraintViolationException` is rethrown (nothing written) and the host retries
  the slice. Do not call the writer inside your own transaction. A custom `ImportedTimeEntryRepositoryInterface`
  store implements `canRetryAfterFailedSave()` and `attachUser()`.
- **Task titles are masked per surface.** Overrides of `reports.html.twig` (including a surgical
  `nowo_ui_list_row` override) must keep the `hidden_task_entry_ids` check; host lists and exports of entries (e.g.
  *My time*, monthly summaries, inspection exports) must call `TimerService::hiddenTaskEntryIds()` and use
  `toArray(false, $translatedTitle)` / `reports.task_not_visible` for those ids. `taskTitleSnapshot` and `toArray()`
  without arguments return the real title.
- The client API's own `GET entries` and `GET export` always include the user's imported entries (GDPR art. 15 / 20)
  and ignore `setIncludeImported(false)`.
- A custom `TimeEntryRepositoryInterface` store keeps working; only `ImportedTimeEntryWriter` needs
  `ImportedTimeEntryRepositoryInterface` (it throws `LogicException` otherwise).
- Clients (Desktop, Extension): render `source: import` as *Imported*, never offer edit, and skip `readOnly` entries
  for *Resume* and recent tasks.

## To 1.10.3

From **1.10.2**: no schema change, no config change.

```bash
composer update nowo-tech/time-track-bundle
```

- Notes no longer keep U+061C, U+200E or U+200F (EF2-I7).
- Hosts calling `TimerService::start()` / `startAt()` with `['note' => …]` in the metadata get it cleaned like a client
  note; a non-string or blank note is dropped from the metadata (EF2-I9). Other metadata keys are unchanged.
- A timer note at 500 code points does not take later notes (they are dropped, earlier text wins), as documented in
  CLIENT-API (EF2-I8).

## To 1.10.2

From **1.10.1**: no schema change, no config change.

```bash
composer update nowo-tech/time-track-bundle
```

- **Stop and switch notes are merged, not replaced.** An entry's `metadata.note` is now the start note, then every
  idle `keep` note, then the stop / switch note, one per line, cut at 500 code points (earlier text first). Before,
  a stop note replaced the notes collected on the timer. Code that reads `metadata.note` and expected only the stop
  note should split on `\n` or take the last line.
- **Follow-up timers start without a note** (idle `split`, reassign `then: continue`); the note stays on the entry up
  to the idle start.
- **Notes are cleaned**: no bidi controls, no U+200B / U+FEFF, control characters folded to one space, trimmed. Hosts
  calling `TimerService` directly get the same cleaning; `ActiveTimer::appendNote()`'s `$maxLength` is now optional.
- **`IdleResolvedEvent::getNote()` is raw user text** (EF2-I5). It is cleaned but not escaped: escape it for HTML, CSV
  or any other output, and do not write it to logs.
- **Known race (EF2-I1, unchanged).** The keep note is appended with a read-modify-write of the timer row: two keeps
  sent at the same moment for the same timer can lose one note, and a keep that races a stop answers `200` although
  the entry does not get its note. It only affects the user's own annotation; clients send one decision at a time.

## To 1.10.1

From **1.10.0**: no schema change, no BC break.

```bash
composer update nowo-tech/time-track-bundle
```

- `IdleCheckSettings` has a fourth constructor argument, `userCanDisable` (default `false`): an
  `IdleCheckSettingsProviderInterface` written for 1.10.0 keeps working and reports `user_can_disable: false`. Pass
  `true` for users who may turn the idle check off (the host application: personal accounts), or set
  `client_api.idle_check.user_can_disable` for the instance default.
- `timer/discard-idle` `keep` with a `note` now updates the running timer (`metadata.note`). Listeners of
  `nowo_time_track.idle.resolved` can read it with `IdleResolvedEvent::getNote()`; do not log the text.

## To 1.10.0

Client API contract v0.3. From **1.9.2**: no schema change, no config change needed.

```bash
composer update nowo-tech/time-track-bundle
```

- **Task provider (optional).** Fill the new `TaskReference` arguments to show the project and an "open in" link in
  the clients: `new TaskReference($id, $title, $boardId, $boardTitle, projectId: …, projectTitle: …, url: …)`. The
  `url` must be an absolute `https://` URL of the task page on the host's public origin; anything else is published as
  `null`. `TaskProviderInterface` is unchanged.
- **Behind a TLS-terminating proxy.** URLs are compared with the request origin; without `framework.trusted_proxies`
  the request looks like `http://…` and every URL is dropped. Either trust the proxy or set the origin explicitly from
  your public URL parameter: `nowo_time_track.client_api.task_url.origin: '%app.public_url%'` (exact
  `https://host[:port]`, no path, no trailing slash; validated when the container is built).
- **New client API behaviour** (additive): `startedAt` on `timer/start`, `endedAt` on `timer/stop`, `reassign` on
  `timer/discard-idle`, `features` / `limits` on `GET me`. Tune or disable with `client_api.backdate.*`,
  `client_api.idle.allow_reassign` and `client_api.idle_check.*` ([CONFIGURATION](CONFIGURATION.md#client-api-110)).
- **`IdleResolution` has a new case `Reassign`.** A host `match` over it without a `default` arm throws
  `UnhandledMatchError` for reassign decisions; add the case.
- **`TimerService::resolveIdle()`** returns a third key, `reassigned` (`null` except for reassign), and takes optional
  `targetTaskId`, `followUp`, `clientType`, `note` arguments. `start()` / `switchTo()` now throw
  `TaskNotTrackableException` (a subclass of `InvalidArgumentException`, so existing catches still work).
- **Own (non-Doctrine) time entry store:** implement `LatestTimeEntryRepositoryInterface::findLatestEndedAt()` for the
  backdate overlap check in one query. Without it the bundle reads the user's entries of the backdate window plus one
  day through `findByUserAndPeriod()`, so an entry that **started more than one day before the window and ended inside
  it** is missed and a backdated start may overlap it (EF-I6). The Doctrine store implements the interface.
- **Task URL origin and the `Host` header (EF-I1).** With `client_api.task_url.origin` unset, the expected origin is
  the request's, which comes from the caller's `Host` header: a caller sending `Host: evil.test` gets URLs on
  `https://evil.test` published in its own response (never in other users' responses; no shared caching). Set
  `client_api.task_url.origin` (the host application does) or `framework.trusted_hosts`.
- **Client timestamps (1.10).** `startedAt`, `endedAt`, `from` and `to` are parsed strictly: a lower-case `z` is
  accepted, surrounding whitespace is no longer trimmed (`400`), and `from` / `to` are compared on whole seconds.
- **Listeners of `nowo_time_track.timer.stop`** now also receive the entry of a reassigned idle span (the time moved to
  another task), so per-task totals stay right. `IdleResolvedEvent` (`nowo_time_track.idle.resolved`) lets you audit
  idle decisions and `TimerStartEvent::getStartTime()` / `TimerStopEvent::getEndTime()` backdated starts and stops.
- **Overlap scope.** The backdate overlap check covers this bundle's entries only; time logged elsewhere (e.g.
  TaskBoardBundle's manual "Log time") is not considered.

## To 1.9.2

From **1.9.1**: no schema change, no BC break.

```bash
composer update nowo-tech/time-track-bundle
```

- `timer/discard-idle` now refuses `from` / `to` offsets outside `-12:00`..`+14:00` (`400 invalid_request`) and stores
  the instant the client sent (EF-M1). Entries recorded before the update with a non-UTC offset (or by a `Z` client on
  a server whose PHP time zone is not UTC) may be shifted; review them if you need exact history.
- Hosts calling `TimerService` directly should pass date-times in the server time zone (Doctrine stores the wall time
  without its offset).

## To 1.9.1

From **1.9.0**:

```bash
composer update nowo-tech/time-track-bundle
```

From **1.9.0**: no schema change, no BC break.

- `GET me` may now carry `minSupportedVersion`. To send it, set
  `client_distribution.min_supported_version.extension|desktop|web` (semver) or point
  `client_distribution.min_supported_version.provider` at your `ClientMinSupportedVersionProviderInterface` service.
  `ClientDistributionProviderInterface` is unchanged.
- **Own (non-Doctrine) active timer store:** it keeps working, but it **keeps the 1.x stop race** (two concurrent
  `timer/stop` / `timer/switch` calls can record the same entry twice) until it implements
  `ConditionalActiveTimerRepositoryInterface::removeIfPresent()` (conditional delete + the callback in one
  transaction). The bundled Doctrine store already does.
- `TimerService::stop()` / `resolveIdle()` may now return `null` when a concurrent call stopped the timer first
  (`timer/stop` / `timer/discard-idle` then answer `404 no_active_timer`). A `timer/switch` whose stop lost to a
  concurrent stop starts the new task (`201`) without recording a second entry.
- `resolveIdle()` may throw `ActiveTimerConflictException` (API: `409 timer_running`) when a concurrent start took the
  timer slot before a split continued.
- `minSupportedVersion` values from a host provider must be semver; others are omitted from `GET me`.

## To 1.9.0

From **1.8.0**:

```bash
composer update nowo-tech/time-track-bundle
```

### To 1.9.0

From **1.8.0**: `composer update nowo-tech/time-track-bundle`, then the schema migration below. Client API contract
v0.2 ([CLIENT-API](CLIENT-API.md)); no change to the manage pages.

**Schema** (MySQL; reference: `demo/symfony8/migrations/Version20261103000000.php`; use your `table_prefix`). Schema
only — no data migration, safe with `doctrine_migrations.transactional: false`:

```sql
ALTER TABLE time_track_client_tokens ADD credential_id VARCHAR(191) DEFAULT NULL, ADD scopes JSON DEFAULT NULL;
CREATE INDEX time_track_client_tokens_credential_idx ON time_track_client_tokens (credential_id);
CREATE TABLE time_track_device_codes (id VARCHAR(36) NOT NULL, status VARCHAR(16) NOT NULL, credential_id VARCHAR(191) DEFAULT NULL, last_polled_at DATETIME DEFAULT NULL, scopes JSON NOT NULL, device_code_hash VARCHAR(64) NOT NULL, user_code_hash VARCHAR(64) NOT NULL, client_type VARCHAR(16) NOT NULL, client_name VARCHAR(100) NOT NULL, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, ip_prefix VARCHAR(64) DEFAULT NULL, user_id INT DEFAULT NULL, UNIQUE INDEX UNIQ_4978FDD0DCB31CE8 (device_code_hash), INDEX time_track_device_codes_user_code_idx (user_code_hash), INDEX time_track_device_codes_expires_idx (expires_at), INDEX IDX_4978FDD0A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
ALTER TABLE time_track_device_codes ADD CONSTRAINT FK_4978FDD0A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE;
```

Or run `doctrine:migrations:diff` and review. Tokens issued before the upgrade keep working with every scope.

**Kept (BC)**

- `ClientAuthenticatorInterface` and `ClientAuthResult::success($user)`; the new `$credentialId` / `$scopes` arguments
  are optional (none = no credential, all scopes). A `$scopes` list must be non-empty and hold known scopes only
  (`timer:read`, `timer:write`, `tasks:read`, `entries:read`), otherwise `InvalidArgumentException`: pass `null` for
  every scope.
- `ClientTokenRepositoryInterface` is unchanged (host decorators keep compiling); bulk revocation uses the new
  `CredentialClientTokenRepositoryInterface`, implemented by the Doctrine repository.
- Login request, route names and paths; `ClientAuthService::login()` / `resolveUser()`; `TimerService::heartbeat()`.
- Without any `client_api.*` key the host interfaces fall back to 1.x behaviour (credential always active, task check
  through the task provider, opaque device credentials) and the device flow stays off.

**Behaviour changes of the client API (clients, not hosts)**

- Error bodies are `{"error": "<code>", "message": "..."}` (1.x: `{"error": "<message>"}`).
- `timer/start` on a missing or foreign task: `403 task_forbidden` (1.x: `400`). Free `metadata`: `400
  metadata_not_allowed` unless `client_api.allow_metadata: true`; send `source` and `note`.
- `heartbeat` is deprecated (removed in 2.0): `isIdle` is ignored and no longer stored in the timer metadata; use
  `timer/discard-idle`.
- `GET me` adds `displayName`, `scopes`, `workingHours`; `login` adds `scopes`; `GET entries` returns own entries by
  default (`limit` ≤ 100, `offset`) — `userId` still works through the team guard but is deprecated; `GET tasks`
  `limit` ≤ 50 (1.x: 100).
- Per-IP (300/min) and per-token (60/min) rate limits on the shared pool `client_api.rate_limit.cache_pool`
  (default `cache.app`; use Redis in production). Every per-IP limit, including the 1.x client-login throttle, now
  counts an IPv6 client by its /64.
- Client login: new per-username bucket `clients.login_rate_limit.max_attempts_per_username` (default 5 ×
  `max_attempts` = 50 failures per 15 min, any IP); a successful login clears it.
- Device flow: `device/code` answers `400 invalid_scope` for an empty or unknown scope list (omit `scopes` for every
  scope) and `429` above `client_api.device_flow.max_pending_per_prefix` (20 per /24 or /64 within `code_ttl`) or
  `max_pending` (10 000 unexpired requests).
- CORS: exact origins only. The 1.x `tauri://` prefix rule became the exact Tauri webview origins
  (`client_api.allow_tauri_webview_origins`, deprecated, true until 2.0); `clients.cors_allow_any_extension_origin`
  and `*` are deprecated.

**Deprecations (removed in 2.0)**: `POST heartbeat`, `entries?userId=`, `clients.cors_allow_any_extension_origin`,
`*` in `clients.cors_allowed_origins`, `client_api.allow_tauri_webview_origins: true`.

**host-style hosts**: implement `ClientCredentialStateInterface`, `ClientCredentialIssuerInterface` and
`TaskAccessCheckerInterface`; call `ClientTokenRevoker::revokeByCredential()` when an app password is deleted; set
`device_flow.default_page: false` + `verification_uri` for your own page ([USAGE](USAGE.md#host-integration-client-api-19)),
sending `X-Frame-Options: DENY` and `Content-Security-Policy: frame-ancestors 'none'` on it.

## To 1.8.0

From **1.7.0**:

```bash
composer update nowo-tech/time-track-bundle
```

Route names, paths, controllers, form field names / CSRF id and the client API are unchanged. The manage pages now use
the UiKit page contract (REQ-UI-003); hosts that render them should check the points below.

- **Dependency:** `nowo-tech/ui-kit-bundle` `^2.20` (UiKit 1.x is no longer supported).
- **Layout:** the pages render inside `nowo_ui_kit.layouts.admin` (UiKit default: its own admin layout). Point it at
  your layout or at a one-file bridge (see [CONFIGURATION](CONFIGURATION.md#web-ui-and-templates-req-ui-001--req-ui-003)),
  or set `nowo_time_track.web_ui.layout_template`. With the 1.x default (`templates.layout` unset) the bundle demo
  shell (dark nav bar with Board / Timer / Reports links) is gone: add the navigation to your layout.
- **Deprecated config (removed in 2.0):** `templates.layout` → `web_ui.layout_template`; `templates.css_framework` →
  `nowo_ui_kit.css_framework`; `templates.index` / `templates.reports` → `web_ui.templates.index` / `.reports`. The old
  keys keep working in 1.x and trigger a deprecation. A layout set through them that only has the 1.x blocks
  (`title`, `stylesheets`, `body`, `javascripts`, optionally `nowo_ui_content` inside `body`) is wrapped in
  `_legacy_layout.html.twig` (runtime deprecation): the page renders once inside `body`, host CSS / JS keep loading.
- **Template overrides:** a full-file override of `time_track/index.html.twig` / `reports.html.twig` written for 1.x
  keeps rendering: it still receives `active_timer`, `tasks`, `stop_form`, `start_forms` / `entries`, `entry_page`,
  `from`, `to`, and `{% extends nowo_time_track_layout %}` renders inside the UiKit admin layout through the
  `layout.html.twig` shim. New overrides should extend `@!NowoTimeTrackBundle/time_track/<page>.html.twig` and fill
  a data block instead (see [TEMPLATES](TEMPLATES.md)).
- **Markup / CSS hooks:** host CSS or tests targeting the 1.x classes (`.card`, `.flash-success`, `.btn-primary` in
  the bundle pages, `[data-test-layout]`) must move to the UiKit classes / `data-testid="time-track-timer"`,
  `time-track-reports`, `time-track-stop`, `time-track-start-<task id>`.

- **Reports pagination:** the reports page now shows `reports.page_size` entries (default **50**) per page with
  previous / next links; set `nowo_time_track.reports.page_size` (max 500) to change it. A host override of
  `time_track/reports.html.twig` keeps receiving `entries` (now the entries of the current page) and can render
  `entry_page` (`Nowo\TimeTrackBundle\Dto\TimeEntryPage`) for the links.
- **Custom repositories:** a host `TimeEntryRepositoryInterface` implementation keeps working (the page is sliced in
  memory); implement `PaginatedTimeEntryRepositoryInterface` to page in the database.
- **Logging:** records go to the Monolog channel `time_track`; exclude it in your handlers (`channels: ['!time_track']`)
  if you do not want them.
- **Subclasses / manual construction:** the new constructor arguments (clock, logger, reports page size) are optional
  and trailing; code that builds `TimerService`, `ClientAuthService` or the controllers by hand needs no change.

## To 1.7.0

`nowo-tech/form-kit-bundle` (`^2.14`) is now required. Register `Nowo\FormKitBundle\NowoFormKitBundle` in
`config/bundles.php` if Flex did not (the form still renders without it, but the profile is only applied with it).
Templates, field names and ids are unchanged: no override needs an update. To theme the bundle forms, configure
`nowo_form_kit.profiles.time_track` (see [CONFIGURATION](CONFIGURATION.md#formkit-profile-req-twig-005)).

## To 1.6.0

From **1.5.2**:

```bash
composer update nowo-tech/time-track-bundle
```

- **Template override (REQ-TWIG-005):** `time_track/index.html.twig` no longer emits a hand-rolled `<form>` with `_token` / `action` / `task_id` hidden inputs. `TimeTrackManageController::index()` now always passes `stop_form` (FormView) and `start_forms` (FormView per task id). If you override `@NowoTimeTrackBundle/time_track/index.html.twig`, render those with `form_start` / child loop / `form_end` (see [USAGE](USAGE.md)). The posted field names and CSRF id are unchanged, so old overrides keep working, but they should be migrated.
- **Dependency:** the bundle now requires `symfony/form` (`^7.4 || ^8.0`); FrameworkBundle enables `framework.form` automatically when it is installed.

## To 1.5.2

From **1.5.1**:

```bash
composer update nowo-tech/time-track-bundle
```

## From 1.5.0 to 1.5.1

From **1.5.0** — Bridge defaults no longer re-registered by the resource scan

```bash
composer update nowo-tech/time-track-bundle
```

- No breaking changes. No application upgrade steps.

## From 1.4.0 to 1.5.0

From **1.4.0** — security - per-IP login throttle, credential-less CORS with explicit extension origins; full coverage.

```bash
composer update nowo-tech/time-track-bundle
```

- **CORS for browser extensions:** any `chrome-extension://` / `moz-extension://` origin is no longer accepted by default. The bundled Chrome extension calls the API from extension pages with `host_permissions`, which Chrome exempts from CORS, so it keeps working. If another client depends on CORS, add its exact origin (e.g. `chrome-extension://<id>`) to `clients.cors_allowed_origins`, or set `clients.cors_allow_any_extension_origin: true` to restore the previous behaviour.
- `Access-Control-Allow-Credentials` is no longer sent. Clients must authenticate with the `Authorization: Bearer` header (as the bundled clients do), not cookies.
- **Login throttle:** an IP is now also blocked after `max_attempts_per_ip` failed logins across all usernames (default 5 × `max_attempts` = 50 per 15 min). Raise `clients.login_rate_limit.max_attempts_per_ip` for many users behind one NAT.
- `security.manager_can_edit_entries` is deprecated (no bundle route uses it). Remove it from your config; if your own code calls `TeamAccessGuard::canEditEntry()`, move the manager rule to a `nowo_time_track.time_entry.access_check` listener.

## From 1.3.7 to 1.4.0

From **1.3.7** — security - strict report dates, bounded API queries, 409 on concurrent timer start, login timing.

```bash
composer update nowo-tech/time-track-bundle
```

- Report and entries dates must be ATOM or `Y-m-d`; other formats (e.g. "yesterday") fall back to the defaults instead of causing HTTP 500.
- API `limit` above 100 is capped, and date ranges are limited to 366 days.
- A concurrent timer start now returns 409 instead of 500.

## From 1.3.6 to 1.3.7

From **1.3.6** — dependency refresh and repository maintenance.

```bash
composer update nowo-tech/time-track-bundle
```

- No breaking changes. No application upgrade steps.

## From 1.3.5 to 1.3.6

Dependency refresh only. No breaking changes. No application upgrade steps.

```bash
composer update nowo-tech/time-track-bundle
```

## From 1.3.4 to 1.3.5

From **1.3.4** — `access_roles` fail-closed; Doctrine `SortDirection`.

```bash
composer update nowo-tech/time-track-bundle
php bin/console cache:clear
```

- Empty `security.access_roles` denies the manage UI. Set roles / custom checker, or demo-only `allow_unauthenticated`.
- Ensure `doctrine/orm` is `^3.7` (SortDirection).

## From 1.3.2 to 1.3.3

No breaking changes. **No application upgrade steps.**

```bash
composer update nowo-tech/time-track-bundle
```

# Upgrading

This document describes how to upgrade between versions of TimeTrack Bundle.

## 1.2.0 (2026-08-03)

Minor release: REQ-UI-002 manage-UI access checker (`access_roles` / `access_checker` / `allow_unauthenticated`) plus SecurityBundle compile-time guard. Demo no longer path-mounts sibling optional bundles.

### Install / update

```bash
composer require nowo-tech/time-track-bundle:^1.2
php bin/console cache:clear
```

### Behaviour change (manage roles)

| Topic | Before | 1.2.0 |
| --- | --- | --- |
| Default manage gate | `#[IsGranted('ROLE_USER')]` on controller | `TimeTrackAccessCheckerInterface` driven by `security.access_roles` (default `[ROLE_USER]`) |
| Apps without SecurityBundle | Could boot | Boot fails with `LogicException` unless `allow_unauthenticated: true` |

**Demos / trusted local kernels** without SecurityBundle:

```yaml
nowo_time_track:
    security:
        allow_unauthenticated: true   # never in production
```

**Production** (recommended): keep `allow_unauthenticated: false`, ensure SecurityBundle is installed, and grant at least one of `access_roles` (or provide a custom `access_checker`).

### New optional config

```yaml
nowo_time_track:
    security:
        access_roles: [ROLE_USER]
        access_checker: null
        allow_unauthenticated: false
```

### Breaking changes

Apps that load the manage UI without SecurityBundle must either install/configure SecurityBundle or set `allow_unauthenticated: true` for non-production use. Hosts that relied only on firewall `access_control` without matching `access_roles` should align roles.

## 1.1.0 (2026-07-30)

Host layout / CSS stack integration without forking timer pages (REQ-UI-001). Aligned with TaskBoardBundle **1.3.0**.

```bash
composer require nowo-tech/time-track-bundle:^1.1.0
php bin/console cache:clear
```

### Layout integration (REQ-UI-001)

- Timer/report pages now `{% extends nowo_time_track_layout %}` (Twig global from `nowo_time_track.templates.layout`).
- **Hosts:** set `templates.layout` to the project layout (or a one-file bridge). Do not fork `index.html.twig` / `reports.html.twig` only to change chrome.
- Custom Twig overrides that still hard-code `@NowoTimeTrackBundle/layout.html.twig` should switch to the global so config takes effect.
- Styles/scripts blocks on pages call `{{ parent() }}` so host assets remain when using the project layout.

### CSS framework (REQ-UI-001)

- New config `templates.css_framework` (default **`tabler`**) exposed as Twig global `nowo_time_track_css_framework`.
- Accepted values: `bootstrap`, `bootstrap4`, `bootstrap5`, `tabler`, `tailwind`, `foundation`, `custom`, `none`.
- Align with TaskBoardBundle (`templates.css_framework`). Set the same value as your host admin stack; with `custom`, keep Bootstrap/Tabler-compatible class names styled by the host.

```yaml
nowo_time_track:
    templates:
        layout: 'base.html.twig'
        css_framework: tabler   # or bootstrap5 | custom
```

## 1.0.x patch releases

### 1.0.6 (2026-07-29)

- **Security** — Manage UI start/stop POSTs require CSRF token `nowo_time_track_manage`. Update custom Twig overrides of the timer UI to include the token (see demo/`index.html.twig`).
- FrankenPHP banner / demo PHP **8.5**; CI matrix Symfony **7.4 / 8.0 / 8.1** (Symfony **7.0** dropped from CI — package constraints unchanged unless you relied on CI-only coverage).
- Contributors: PHPStan baseline removed; `phpstan-frankenphp` rulesets after `composer install`.

```bash
composer update nowo-tech/time-track-bundle
php bin/console cache:clear
```

### 1.0.5 (2026-07-16)

- **Translations** — New locale files for **de**, **fr**, **it**, **nl**, **pt**. No config changes required; Symfony picks them up when the app locale matches.
- **Repository-only** — Code of Conduct, GitHub CI docs, and git hygiene tooling (REQ-GIT-001). No bundle API, config key, or migration changes.

```bash
composer update nowo-tech/time-track-bundle
```

### 1.0.4 (2026-07-13)

Repository-only: security documentation, coverage reporting script, Cursor rules, and dev lockfile updates. No bundle API, config key, or migration changes for consumers.

```bash
composer update nowo-tech/time-track-bundle
```

### 1.0.3 (2026-07-08)

Repository-only: GitHub Spec Kit scaffolding, baseline specs, and documentation. No bundle API, config key, or migration changes for consumers.

```bash
composer update nowo-tech/time-track-bundle
```

### 1.0.2 (2026-07-07)

Repository-only: demo `reference.php` strict-types alignment. No bundle API, config key, or migration changes.

```bash
composer update nowo-tech/time-track-bundle
```

### 1.0.1 (2026-07-06)

Repository-only: CI Code Style job fix and demo `reference.php` strict-types. No bundle API, config key, or migration changes for consumers.

```bash
composer update nowo-tech/time-track-bundle
```

## 1.0.0 (2026-07-06)

First stable release. No upgrade steps required.

### Requirements

- **PHP** >= 8.2 (Symfony 8.x requires PHP 8.4+).
- **Symfony** ^7.4 || ^8.0.
- **Doctrine ORM** ^2.15 || ^3.0 with `doctrine/doctrine-bundle` ^2.10 || ^3.0.

### Installation checklist

1. Install the package:

   ```bash
   composer require nowo-tech/time-track-bundle
   ```

2. Configure `user_class` and enable clients if you use the extension or desktop agent:

   ```yaml
   # config/packages/nowo_time_track.yaml
   nowo_time_track:
       user_class: App\Entity\User
       clients:
           enabled: true
   ```

3. Run Doctrine migrations (see demo migration `demo/symfony8/migrations/Version20250706120000.php` for reference schema).

4. Add security rules — Bearer auth for `/api/time-track/*`, session auth for `/tools/time-track`:

   ```yaml
   # config/packages/security.yaml
   security:
       access_control:
           - { path: ^/api/time-track, roles: PUBLIC_ACCESS }
           - { path: ^/tools/time-track, roles: ROLE_USER }
   ```

5. **Optional:** wire **TaskBoardBundle** providers — see [TaskBoard integration](TASK-BOARD-INTEGRATION.md).

### Client apps (repository only)

- **Browser extension** — load unpacked from `extension/chrome/`; enable `clients.enabled` and CORS on the host app.
- **Desktop agent** — build from `desktop/` with Tauri 2; default demo API URL is `http://localhost:8024`.

Neither client is part of the Packagist archive (`demo/` and client folders are for development and integration testing).

## To 1.3.5

From **1.3.4** — `access_roles` fail-closed; Doctrine `SortDirection`.

```bash
composer update nowo-tech/time-track-bundle
php bin/console cache:clear
```

- Empty `security.access_roles` denies the manage UI. Set roles / custom checker, or demo-only `allow_unauthenticated`.
- Ensure `doctrine/orm` is `^3.7` (SortDirection).

## To 1.3.4

From **1.3.3** — REQ-CS-008 Igor FrankenPHP worker audit (igor-php require-dev, igor.json, make igor).

```bash
composer update nowo-tech/time-track-bundle
php bin/console cache:clear
```

No breaking changes and no host migration. `TeamAccessGuard` and `ClientAuthService` now reload the user entity (`EntityManager::refresh()`) before role checks, which adds one `SELECT` when an admin-role check runs and one per client API request. Code that instantiates these services or the `DoctrineOrm*Repository` classes manually keeps working: the new `?ManagerRegistry` argument is optional (without it, no refresh or closed-manager reset happens). For `clients.login_rate_limit.cache_pool`, keep using a pool shared by all workers (Redis, filesystem, APCu); an array pool is per worker and unbounded.
- No application upgrade steps for require-dev Igor tooling (REQ-CS-008). Consumers do not pull `igor-php/igor-php` transitively.

## To 1.3.2

No application upgrade steps.

```bash
composer update nowo-tech/time-track-bundle
php bin/console cache:clear
```

## To 1.3.1

No application upgrade steps. **Demos only:** Hot Reload Bundle `^1.4` (FrankenPHP Mercure/`hot_reload`, `dev`/`test`).

```bash
composer update nowo-tech/time-track-bundle
php bin/console cache:clear
```

## To 1.3.0

From **1.2.0** — Adds FormKit and/or UiKit where applicable, Twig Extra (REQ-TWIG-004), and Twig-CS-Fixer. Register TwigExtraBundle, NowoFormKitBundle, and NowoUiKitBundle if Flex did not. See CHANGELOG.

```bash
composer update nowo-tech/time-track-bundle
php bin/console cache:clear
```

### Twig Extra Bundle (REQ-TWIG-004)

Hosts that render this bundle's Twig templates must install:

```bash
composer require twig/extra-bundle twig/string-extra
```

and enable `Twig\Extra\TwigExtraBundle\TwigExtraBundle`. Flex recipes usually register it automatically.

### Twig-CS-Fixer (maintainers)

Package maintainers: `composer twig:lint` / `composer twig:fix` use `.twig-cs-fixer.php` over `src/` (and `templates/` when present).

