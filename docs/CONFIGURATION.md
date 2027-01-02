# Configuration

All options under `nowo_time_track` in `config/packages/nowo_time_track.yaml`.

## Table of contents

- [Required](#required)
- [Integration](#integration)
- [Routes (REQ-SF-004)](#routes-req-sf-004)
- [Reports (REQ-PERF-001)](#reports-req-perf-001)
- [Web UI and templates (REQ-UI-001 / REQ-UI-003)](#web-ui-and-templates-req-ui-001--req-ui-003)
  - [Removed `templates.*` keys (2.0)](#removed-templates-keys-20)
- [FormKit profile (REQ-TWIG-005)](#formkit-profile-req-twig-005)
- [Clients (extension + desktop)](#clients-extension--desktop)
  - [Session runtime settings (2.7.0, REQ-RUNTIME-004)](#session-runtime-settings-270-req-runtime-004)
- [Client API 1.9](#client-api-19)
- [Device-flow scope families and tenant context (2.2)](#device-flow-scope-families-and-tenant-context-22)
  - [Session windows of a family (2.15)](#session-windows-of-a-family-215)
- [Client capabilities (2.4)](#client-capabilities-24)
- [Desktop identity scope (2.18)](#desktop-identity-scope-218)
- [Sign-in methods (2.19)](#sign-in-methods-219)
- [Season in GET me (2.17)](#season-in-get-me-217)
- [Client API 1.10](#client-api-110)
- [Client API 1.29](#client-api-129)
- [Client distribution](#client-distribution)
- [Imported entries and retention (1.11)](#imported-entries-and-retention-111)
- [Working time and timesheets (1.13)](#working-time-and-timesheets-113)
- [Calendar suggestions (1.14)](#calendar-suggestions-114)
- [Meetings API (1.14)](#meetings-api-114)
- [Activity monitoring (1.26)](#activity-monitoring-126)
- [Security](#security)

## Required

| Option | Description |
|--------|-------------|
| `user_class` | FQCN of User entity (`UserInterface` + `getId()`) |
| `accepted_user_classes` | Since 1.19 (JV-T3), default `[]`. Other concrete security user classes (wrappers / DTOs of a hexagonal host) whose `getId()` is a `user_class` id; interfaces such as `UserInterface` are refused at compile time, since they would accept every user again (audit LZ-I3). Only these are converted to the `user_class` entity, and only when a row has the id; any other security user that is not a `user_class` instance is refused (`AccessDeniedException`). Unknown class names are refused at compile time too |

## Integration

| Option | Default | Description |
|--------|---------|-------------|
| `task_provider` | `StubTaskProvider` | `TaskDirectoryInterface` service id |
| `team_context_provider` | `NullTeamContextProvider` | `TeamDirectoryInterface` service id |
| `table_prefix` | `time_track_` | DB table prefix |
| `service_account_policy` | `null` | Since 1.25.0 (host application spec 234): service id implementing `Integration\ServiceAccountPolicyInterface` (`isServiceAccount(TimeTrackUserRef $account): bool`). Null: `NoServiceAccountPolicy`, everyone is a person (the 1.24 behaviour). Aliasing the interface to your service works too. A service account's entries may overlap and are marked `service_account`; see [USAGE](USAGE.md#timer-for-token-principals-and-service-accounts-125) |
| `user_mapping` | `relation` | Since 1.23.0 (REQ-ARCH-001 rule 2). `relation`: the bundle rows reference `user_class` through Doctrine relations (foreign keys to your users table), the 1.22 behaviour. `id`: they reference a bundle-owned row per user (`<table_prefix>host_users`: your user's id, at most 128 characters, and class), so `user_class` need not be a Doctrine entity of the bundle's entity manager. Ids compare byte for byte: NO PAD binary collation (`utf8mb4_0900_bin` on MySQL 8, `utf8mb4_nopad_bin` on MariaDB) on the id and person reference columns, PHP re-checks, and ids with leading or trailing blanks or invisible characters are refused. See [UPGRADING](UPGRADING.md#user-reference-by-id-user_mapping-id) |
| `database.mapping_type` | `attribute` | Since 1.23.0 (REQ-ARCH-001 rule 2): `xml` maps the bundle entities from the shipped XML (`src/Resources/config/doctrine`, plus `doctrine-host-users` with `user_mapping: id`), the same mapping as the attributes (checked by `XmlMappingParityTest`) |
| `database.entity_manager` | `default` | Doctrine entity manager the bundle tables are mapped on and written through |
| `database.private_entity_manager` | (removed) | **Removed in 2.0 (REQ-ARCH-001 rule 6): the private entity manager is the only mode.** The bundle writes and reads its rows through a **private** entity manager created on the connection and mapping of `database.entity_manager`, so it never flushes, clears or closes that manager (yours). Same tables and connection: a transaction you open includes the bundle's rows (savepoints). Dropped and recreated at every request, Messenger message and outermost console command, and when a failed write closed it; with doctrine/dbal 4 also after a rollback undid its rows. `true` is accepted as a deprecated no-op (removed in 3.0); `false` fails the container build. See [UPGRADING](UPGRADING.md#private-manager-only) |

## Routes (REQ-SF-004)

The routes are opt-in: the host imports them once (the Flex recipe writes `config/routes/nowo_time_track.yaml`):

```yaml
nowo_time_track:
    resource: .
    type: nowo_time_track
```

| Option | Default | Description |
|--------|---------|-------------|
| `route_prefix` | `''` | Prepended to every path below |
| `routes.index.path` / `.name` | `/tools/time-track` / `nowo_time_track_index` | Timer page (GET, POST) |
| `routes.reports.path` / `.name` | `/tools/time-track/reports` / `nowo_time_track_reports` | Reports page (GET) |
| `routes.device_verify.path` / `.name` | `/tools/time-track/device` / `nowo_time_track_device_verify` | Default device verification page (GET, POST; only when `client_api.device_flow.enabled` and `default_page`; session-authenticated, keep it behind the host firewall) |
| `clients.routes.<action>.path` / `.name` | `/api/time-track/...` / `nowo_time_track_api_<action>` | Client API (`login`, `logout`, `me`, `tasks`, `timer`, `timer_start`, `timer_stop`, `timer_switch`, `timer_discard_idle`, `entries`, `export`; `device_code`, `device_token` only with the device flow; only when `clients.enabled`) |
| `client_api.prefix` | `/api` | Since 1.29: host API prefix of the **v1** client routes, `<route_prefix><prefix>/time-track/v1/<suffix>` named `nowo_time_track_api_v1_<key>` (one per client route above; the `clients.routes.*` options configure the unversioned routes only, which stay as permanent aliases). See [CLIENT-API](CLIENT-API.md#paths-and-versions-129) |
| `client_api.routes.include` | `[]` | Since 1.30: client route keys the route import publishes (unversioned paths and v1 twins alike); `[]` = every client route. A route that is not listed does not exist (404 from the router). Unknown keys, and a list that leaves out a route another listed route needs (e.g. `login` without `logout`), fail the container build. See [CLIENT-API](CLIENT-API.md#publishing-only-some-routes-client_apiroutesinclude-130) |

**Attribute routes and the route loader (since 1.28).** The routes are declared with `#[Route]` attributes on the
controllers (`src/Controller/*`: methods, requirements, `_controller`, and the default path and name of each key
above). `Nowo\TimeTrackBundle\Routing\TimeTrackRouteLoader` (type `nowo_time_track`, the import above, unchanged)
reads those attributes and applies the configuration:

- the configured **name** and **path** of every route (`routes.*`, `clients.routes.*`; the defaults equal the
  attribute values);
- `route_prefix`, prepended to every path **as is** (no slash normalisation: `/tenant/` + `/tools/time-track` gives
  `/tenant//tools/time-track`, as in 1.27);
- the feature switches: client API routes only with `clients.enabled`, `device_code` / `device_token` only with
  `client_api.device_flow.enabled`, `device_verify` only with the device flow and `default_page`.

Every route keeps the 1.27 name, path, methods, requirements (every client API route carries the five placeholder
requirements of `TimeTrackRouteLoader::REQUIREMENTS`), defaults, options, host, scheme, condition and order, with the
default configuration and with custom prefixes, paths and names: `tests/Integration/Routing/RouteCollectionFixtureTest.php`
compares the collection with the fixture dumped from 1.27 (`tests/Fixtures/Routing/route-collections.json`).

The controllers are services with constructor injection and no `#[AsController]`, registered explicitly
(`controller.service_arguments`, plus `container.service_subscriber` for the two `AbstractController` pages) and
**not autoconfigured**, so on Symfony >= 7.3 the host's default `routing.controllers` import never loads them; the
routes exist only where the host imports `type: nowo_time_track` (REQ-SF-004 rule 7,
`tests/Unit/Routing/HostRoutingControllersTest.php`). No YAML/XML route files ship with the bundle, and access is
enforced by `TimeTrackAccessCheckerInterface` (REQ-UI-002). Do not import `src/Controller/` with `type: attribute`:
that skips `route_prefix`, the configured names and paths and the feature switches.

**Versioned client API (since 1.29, REQ-API-001).** After the 1.28 routes (unchanged), the loader adds the v1 twin of
every client route: same controller, methods, requirements and defaults, path
`<route_prefix><client_api.prefix>/time-track/v1/<suffix>`. The import type `nowo_time_track_api` loads the client
routes only (both versions), for hosts that route the API apart from the pages:

```yaml
nowo_time_track_api:
    resource: .
    type: nowo_time_track_api
```

Container parameters for firewall patterns: `%nowo_time_track.client_api.prefix%` and
`%nowo_time_track.client_api.v1_path_prefix%` (default `/api/time-track/v1`).

Hosts may also route single controller actions themselves (e.g. only the client API under their own firewall):

```yaml
nowo_time_track_api_login:
    path: /api/time-track/login
    controller: Nowo\TimeTrackBundle\Controller\TimeTrackClientApiController::login
    methods: [POST, OPTIONS]
nowo_time_track_api_v1_login:
    path: /api/time-track/v1/login
    controller: Nowo\TimeTrackBundle\Controller\TimeTrackClientApiController::login
    methods: [POST, OPTIONS]
```

Hand-written routes must keep serving the unversioned paths (installed clients) and should add the v1 ones; the
`nowo_time_track_api` import does both.

## Reports (REQ-PERF-001)

| Option | Default | Description |
|--------|---------|-------------|
| `reports.page_size` | `50` | Entries per page of the reports list (1–500). The page is read from the `page` query parameter; out-of-range pages show the nearest existing page. The default repository pages in the database (`PaginatedTimeEntryRepositoryInterface`); a custom `TimeEntryRepositoryInterface` without it is sliced in memory. Literal value only: the value of an environment variable is not taken into account |

The template receives the `page` view model (UiKit `ListPage` with a `Pagination`), plus, for 1.x overrides, `entries`
(the entries of the page), `entry_page` (`Nowo\TimeTrackBundle\Dto\TimeEntryPage`: `page`, `perPage`, `total`,
`totalPages()`, `hasPrevious()`, `hasNext()`) and `from` / `to`.

## Web UI and templates (REQ-UI-001 / REQ-UI-003)

Since 1.8 the timer and reports pages extend the UiKit list scaffold (`@NowoUiKit/page/list.html.twig`) and render
inside a UiKit layout; classes come from the UiKit theme slots (`nowo_ui_kit.css_framework`, `nowo_ui_kit.theme`).
The page contract is in [TEMPLATES](TEMPLATES.md).

| Option | Default | Description |
|--------|---------|-------------|
| `web_ui.layout_template` | `null` | Layout of the pages. `null` = `nowo_ui_kit.layouts.admin` (set that once for every UiKit page of the host). A layout that renders the UiKit canonical blocks (`nowo_ui_page_header`, `nowo_ui_flashes`, `nowo_ui_content`, …) is used as is; since 2.0 a layout without `nowo_ui_page_header` (a 1.x layout: `title`, `stylesheets`, `body`, `javascripts`) fails the page with a `LogicException` (the 1.x bridge is removed). |
| `web_ui.templates.index` | `@NowoTimeTrackBundle/time_track/index.html.twig` | Timer page template (a host template extending `@!NowoTimeTrackBundle/time_track/index.html.twig`) |
| `web_ui.templates.reports` | `@NowoTimeTrackBundle/time_track/reports.html.twig` | Reports page template |

```yaml
nowo_ui_kit:
    css_framework: bootstrap5
    layouts:
        admin: 'layouts/admin.html.twig'   # one-file bridge onto the project shell (see below)

nowo_time_track:
    user_class: App\Entity\User
    # web_ui:
    #     layout_template: null           # null = nowo_ui_kit.layouts.admin
```

One-file bridge onto the project shell (the UiKit `_bridge.html.twig` prints the canonical blocks):

```twig
{# templates/layouts/admin.html.twig #}
{% extends 'base.html.twig' %}
{% use '@NowoUiKit/layout/_bridge.html.twig' %}
{% block title %}{{ block('nowo_ui_bridge_title') }}{% endblock %}
{% block stylesheets %}{{ parent() }}{{ block('nowo_ui_bridge_assets') }}{% endblock %}
{% block body %}{{ block('nowo_ui_bridge_body') }}{% endblock %}
{% block javascripts %}{{ parent() }}{{ block('nowo_ui_bridge_end') }}{% endblock %}
```

### Removed `templates.*` keys (2.0)

The 1.x `templates.*` keys (deprecated since 1.8) are removed in 2.0, with the Twig globals they fed
(`nowo_time_track_layout`, `nowo_time_track_css_framework`) and the templates `@NowoTimeTrackBundle/layout.html.twig`
and `_legacy_layout.html.twig`. Any `templates` key fails the container build:

| Removed key | Use instead |
|-------------|-------------|
| `templates.layout` | `web_ui.layout_template` |
| `templates.css_framework` | `nowo_ui_kit.css_framework` (unset: the bundle seeds `tabler` / `tabler-icons`) |
| `templates.index` / `templates.reports` | `web_ui.templates.index` / `.reports` |

## FormKit profile (REQ-TWIG-005)

The manage UI start / stop actions are a Symfony Form Type built with FormKit (`TimerActionType`,
`#[FormKitConfig('time_track')]`), rendered with `form_start` / `form_widget` / `form_end` — never raw `<form>` /
`<input>` (keep it that way in overrides). Its field options come from the FormKit profile
`nowo_form_kit.profiles.time_track`, which the bundle prepends when FormKitBundle is registered:

```yaml
nowo_form_kit:
    profiles:
        time_track:
            alias: time_track
            translation_domain: NowoTimeTrackBundle
            auto_placeholder: false
            auto_help: false
```

Define `profiles.time_track` in your own `nowo_form_kit` config to theme the bundle forms; the bundle then does not
prepend its default. The stock profile adds no classes.

## Clients (extension + desktop)

| Option | Default | Description |
|--------|---------|-------------|
| `clients.enabled` | `false` | Enable REST API routes. Literal value only: `%env(...)%` is refused |
| `clients.token_ttl` | `86400` | Bearer token lifetime (seconds; values above 10 years are used as 10 years). With `session_sliding` on: the initial expiry, capped at `session_absolute_ttl`. Literal value only: the value of an environment variable is not taken into account |
| `clients.session_sliding` | `false` | Since 2.7.0: sliding expiry, **off by default** (2.6 behaviour: a token expires `token_ttl` after sign-in). When `true`, a request that passed every check refreshes the token's last use (every 5 min at most) and moves its expiry to min(now + `session_idle_ttl`, issued + `session_absolute_ttl`); never shorter, never past the cap, never for an expired / revoked token, a disabled account or an inactive credential. Runtime setting (see below) |
| `clients.session_idle_ttl` | `2592000` | Since 2.7.0: idle window of the sliding expiry (seconds, 60 to 315360000 = 10 years; only with `session_sliding`). A value above `session_absolute_ttl` is used as `session_absolute_ttl` (no build error). Runtime setting (see below) |
| `clients.session_absolute_ttl` | `7776000` | Since 2.7.0: absolute cap after the issue time (seconds, 60 to 315360000; only with `session_sliding`). Runtime setting (see below). Since 2.15.0 a family may set shorter windows ([Session windows of a family](#session-windows-of-a-family-215)) |
| `clients.idle_threshold_seconds` | `300` | Desktop idle threshold. Literal value only: the value of an environment variable is not taken into account |
| `clients.cors_allowed_origins` | `[]` | Exact CORS origins, merged with `client_api.allowed_origins`. `*` fails the container build since 2.0 (deprecated since 1.9). No `Access-Control-Allow-Credentials` is sent (Bearer auth) |
| `clients.cors_allow_any_extension_origin` | (removed) | **Removed in 2.0** (deprecated since 1.9): `true` fails the container build, `false` is a deprecated no-op (removed in 3.0). List the exact origins in `client_api.allowed_origins` |
| `clients.login_rate_limit.enabled` | `true` | Throttle failed `POST` logins. Literal value: an environment variable counts as `true` |
| `clients.login_rate_limit.cache_pool` | `cache.app` | PSR-6 pool shared by all workers (no atomic increment: put a proxy/firewall limit in front for hard guarantees) |
| `clients.login_rate_limit.max_attempts` | `10` | Failed logins per IP + username within the interval |
| `clients.login_rate_limit.max_attempts_per_ip` | `null` | Failed logins per IP (any username) within the interval; `null` = 5 × `max_attempts`. Not cleared by a successful login |
| `clients.login_rate_limit.max_attempts_per_username` | `null` | Failed logins per username (any IP) within the interval; `null` = 5 × `max_attempts`. Cleared by a successful login (1.9). Usernames are NFKC-normalised (ext-intl), trimmed, lower-cased. Anyone can spend a user's budget and lock them out of client login for `interval_seconds` (tokens and web login unaffected): raise it, or set `enabled: false` and use a proxy limit. IPv6 clients count per /64 in every bucket (IPv4-mapped addresses as IPv4) |
| `clients.login_rate_limit.interval_seconds` | `900` | Window (min. 60) |

The four numbers of `login_rate_limit` accept `%env(int:NAME)%`, read at run time. A budget below 1 in the variable throws an
`InvalidArgumentException` when the limiter is created (`enabled: false` is the way to turn the limit off).

### Session runtime settings (2.7.0, REQ-RUNTIME-004)

Served on every request by `ClientApiSettingsProviderInterface` (a DB-backed provider can switch sliding on or off at runtime) (default: these config values; a host aliases
`client_api.settings_provider` to a DB-backed provider). The bundle clamps what a provider returns.

| Key | Type | Default | Secret | Env-only |
|-----|------|---------|--------|----------|
| `clients.session_sliding` → `ClientApiSettings::$sessionSliding` | bool | `false` | no | no |
| `clients.session_idle_ttl` → `ClientApiSettings::$sessionIdleTtlSeconds` | int (seconds, 60..absolute) | `2592000` | no | no |
| `clients.session_absolute_ttl` → `ClientApiSettings::$sessionAbsoluteTtlSeconds` | int (seconds, 60..315360000) | `7776000` | no | no |

Expiry times compare the database clock values written by PHP: keep the application servers on NTP and in one time zone
(or UTC) so the 5-minute touch, the idle window and the cap mean the same on every node.

- **Not retroactive** (audit ZGC-I5). A change of these settings, at runtime or in a deploy, acts on each token's next
  slide only: an expiry already written is never shortened (sliding turned off, or a lower idle window or cap, leaves
  tokens that already slid as they are until that expiry; revoke them, or "sign out everywhere", to end them now), and
  turning sliding on extends a token only when it is next used.
- **Effective minimum idle window: 300 s** (audit ZGC-I6). With sliding on, a used token is refreshed at most every
  5 minutes, so a `session_idle_ttl` below 300 s can let a token in steady use expire between two refreshes. The value
  is accepted as given (60 s minimum, not clamped to 300): use 300 s or more.

## Client API 1.9

Contract v0.2 ([CLIENT-API](CLIENT-API.md)). Every service id below is optional; `null` keeps the bundle default.

| Option | Default | Description |
|--------|---------|-------------|
| `client_api.allowed_origins` | `[]` | Exact CORS origins (`chrome-extension://<id>`, `moz-extension://<uuid>`, `extension://<id>`); a value with `*` is rejected |
| `client_api.allow_tauri_webview_origins` | (removed) | **Removed in 2.0**: the Tauri webview origins of the 1.x desktop agent (`tauri://localhost`, `http(s)://tauri.localhost`) are never allowed. `true` fails the container build, `false` is a deprecated no-op (removed in 3.0). The 1.9+ desktop app sends no Origin |
| `client_api.allow_metadata` | `false` | Accept free `metadata` on `timer/start` (otherwise `400 metadata_not_allowed`; clients send `source` + `note`) |
| `client_api.settings_provider` | `null` | `ClientApiSettingsProviderInterface` (origins + rate limits read per request, e.g. from DB settings; since 2.7.0 also `sessionIdleTtlSeconds` / `sessionAbsoluteTtlSeconds`, clamped by the bundle: idle above the cap becomes the cap) |
| `client_api.credential_state` | `null` | `ClientCredentialStateInterface`, checked on every request (default: always active) |
| `client_api.credential_issuer` | `null` | `ClientCredentialMinterInterface`, called on device approval (default: opaque `device:<uuid>`) |
| `client_api.task_access_checker` | `null` | `TaskAccessPolicyInterface` for `timer/start` / `timer/switch` (default: the task provider decides) |
| `client_api.profile_provider` | `null` | `ClientUserProfileSourceInterface` (`displayName`, `workingHours` of `GET me`; since 1.11 also `locale` when it implements `ClientUserLocaleSourceInterface`; since 1.12 also `daysOff` when it implements `ClientUserDaysOffSourceInterface`). `workingHours` may use the `slots` or the 1.9 `days` shape: `GET me` always sends `slots`; a malformed value fails closed as `{timezone, slots: []}` (no notifications limited to working hours) with a warning log, `null` only when the provider returns `null` ([CLIENT-API](CLIENT-API.md#working-hours-normalised-since-112)). Days-off labels reach the user's devices and are stored there: public holiday names only, `null` for vacations, never a leave reason. Cache `getDaysOff()` if it calls a calendar service (it runs on every `GET me`) |
| `client_api.leave_provider` | `null` | Since 1.22 (spec 204): `ClientUserLeaveProviderInterface` (`getCurrentLeave(string $userId, DateTimeImmutable $day): ?ClientUserLeave`). Adds `leave` to `GET workday`, `features.leave` and `links.leave` to `GET me`, and lets `daysOff` carry `leave` days; without it none of these is sent. Return `ClientUserLeave::absent()` for medical leave ([CLIENT-API](CLIENT-API.md#changes-in-122-leave-spec-204)) |
| `client_api.links_leave_route` | `null` | Since 1.22: host route name of the Leave page (`GET me` `links.leave`, sent only with a `leave_provider` and only while `features.workday` is true; https URLs only, else `null`) |
| `client_api.balance_provider` | `null` | Since 2.8.0 (TT-4): service id implementing `Client\ClientBalanceSourceInterface` (`isAvailable(TimeTrackUserRef, string $contextKey)`, `report(TimeTrackUserRef, string $contextKey, string $from, string $to): ?BalanceReport`). `GET balance` and `features.balance` then ask the host in the request's context (`''` without a context policy) and never the bundle's working-time balance; `balanceSeconds` may be null ([CLIENT-API](CLIENT-API.md#changes-in-28-timesheets-in-the-requests-context-host-balance-contract-102)) |
| `client_api.rate_limit.cache_pool` | `cache.app` | PSR-6 pool of the API counters, shared by all workers (Redis in production) |
| `client_api.rate_limit.per_token` | `60` | Requests per token per window (`0` = off) |
| `client_api.rate_limit.per_ip` | `300` | Requests per client IP per window, every API route (`0` = off) |
| `client_api.rate_limit.device_per_ip` | `30` | Requests per client IP per window on `device/code`, `device/token` (IPv6 per /64, like every per-IP limit) |
| `client_api.rate_limit.window_seconds` | `60` | Window |
| `client_api.audit.denial_interval_seconds` | `60` | At most one `request_denied` audit event per credential (or IP /24 /64) and reason per interval |
| `client_api.device_flow.enabled` | `false` | Route `device/code`, `device/token` and (2.9.0) `device/exchange` (opt-in). Literal value only: `%env(...)%` is refused |
| `client_api.device_flow.default_page` | `true` | Also route the bundle verification page (`routes.device_verify`) |
| `client_api.device_flow.verification_uri` | `null` | Absolute `https://` URL of the host page (required when `default_page` is false; `http://localhost` allowed) |
| `client_api.device_flow.code_ttl` | `600` | Lifetime of a device request (60–3600 s) |
| `client_api.device_flow.interval` | `5` | Polling interval; faster polls get `slow_down` |
| `client_api.device_flow.lookup_limit` / `lookup_window_seconds` | `10` / `900` | User-code lookups per signed-in user per window |
| `client_api.device_flow.max_pending_per_prefix` | `20` | Device requests created per client IPv4 /24 or IPv6 /64 within `code_ttl`; above it `device/code` answers `429` (0 = off) |
| `client_api.device_flow.max_pending` | `10000` | Pending, not expired device requests in total; expired rows are purged first, then `device/code` answers `429` (0 = off). About 500 IPv6 /64s can fill it for one `code_ttl`, blocking new device sign-ins only (not login or existing tokens): raise it, lower `max_pending_per_prefix` / `code_ttl`, or set 0 |

```yaml
nowo_time_track:
    clients:
        enabled: true
        authenticator: App\TimeTrack\Client\AppPasswordAuthenticator
    client_api:
        allowed_origins: ['chrome-extension://abcdefghijklmnopabcdefghijklmnop', 'moz-extension://00000000-0000-0000-0000-000000000000']
        credential_state: App\TimeTrack\Client\AppPasswordCredentialState
        credential_issuer: App\TimeTrack\Client\AppPasswordDeviceIssuer
        task_access_checker: App\TimeTrack\Security\ProjectTaskAccess
        rate_limit: { cache_pool: cache.redis }
        device_flow:
            enabled: true
            default_page: false
            verification_uri: 'https://beacon.example/account/security/time-apps/connect'
```

## Device-flow scope families and tenant context (2.2)

Since 2.2.0 (the desktop client BD-2). Both are off by default: with nothing configured the device flow issues `time`
tokens only and the context header is ignored, exactly as in 2.1.

| Key | Default | Description |
|---|---|---|
| `client_api.device_flow.exchange.enabled` | `false` | Since 2.9.0: route answer of `POST device/exchange` (a `time` token mints the tokens of other families on the same device, no approval page); also makes a device's sign-out, time-session revocation or time-credential revocation (`revokeByCredential()`) end every family of the device. Off: `404`. **Set `client_api.capabilities.provider` with it (strongly recommended)**: without one every registered family is granted to every person with a time token. The build logs that warning only to the container compiler log (`var/cache/<env>/*Compiler.log`), never at runtime: check it after enabling the exchange. Literal value only: the value of an environment variable is not taken into account |
| `client_api.device_flow.exchange.client_types` | `[desktop]` | Client types whose time token may exchange (`desktop`, `extension`); others answer `403 exchange_forbidden` |
| `client_api.device_flow.exchange.rate_limit` / `rate_limit_window_seconds` | `10` / `3600` | Exchanges per time token per window (1–1000 / 60–86400 s); above it `429` |
| `client_api.device_flow.exchange.replay_window_seconds` | `5` | A second exchange of the same token within it answers `409 exchange_in_progress` (1–300 s). Keep `client_api.rate_limit.cache_pool` shared by every web server |
| `client_api.update_credential.enabled` | `false` | Since 2.12.0: a desktop sign-in (`POST login`, `POST device/token` of a desktop's `time` token) also returns a per-device update credential (`update_credential`), accepted only by `ClientApiGuard::authenticateUpdater()` (your desktop updater route); every other route answers `401` to it. Off: none is issued and `POST updates/desktop/credential/revoke` answers `404` |
| `client_api.update_credential.state` | `null` | Service id implementing `Client\UpdateCredentialStateInterface`, asked on every updater request with an update credential after the user checker (`false` = `401 invalid_token`); it gets the row without its hash. Null: allowed until expiry or revocation. `client_api.credential_state` is never asked for an update credential: a host that disables people or revokes access only there must set this (or call `revokeByCredential()` / `revokeAllForUser()`), otherwise update credentials keep working up to their ttl |
| `client_api.update_credential.max_per_user` | `5` | Most update credentials one person holds (at least 1); an issue beyond it deletes the oldest (`401` for them). Clients should present the one they hold at sign-in |
| `client_api.update_credential.ttl` | `15552000` | Lifetime in seconds from issue (180 days; 3600 s to 2 years); every sign-in of the device rotates it |
| `client_api.update_credential.rate_limit.per_credential` / `per_ip` / `window_seconds` | `30` / `600` / `3600` | Updater checks per update credential and per client IP (IPv6: per /64) with update credentials, per window (60–86400 s; 0 = off); above it `429` with `Retry-After`. On top of `client_api.rate_limit.per_ip` |
| `client_api.device_flow.scope_families` | `{}` | Extra scope families: `<key>: { label: <name>, scopes: { '<resource>:<action>': <label> } }`. Key: `[a-z][a-z0-9_]{0,31}`; scope: `<resource>:<action>` in lower case. `time` and the time scopes are TimeTrack's own and refused; a scope belongs to one family. Services implementing `DeviceScopeFamilyProviderInterface` (autoconfigured, tag `nowo_time_track.device_scope_family_provider`) add more |
| `client_api.device_flow.scope_families.<key>.exchange` | unset (`allowed`) | Since 2.13.0: what `POST device/exchange` may give of the family from a `time` token, with no approval by the person. `allowed`: every scope; `limited`: only `exchange_scopes`; `denied`: nothing (refused `approval_required`), and the person confirms the family itself: its own unticked box on the approval page, the `$confirmed` argument of `approve()` for a host's own code. The device flow, where the person approves, still gives every scope. For a family of your own provider: the arguments `$exchange` and `$exchangeScopes` of `DeviceScopeFamily` ([USAGE](USAGE.md#what-the-token-exchange-may-give-213)) |
| `client_api.device_flow.scope_families.<key>.exchange_scopes` | unset | Since 2.13.0: the scopes of the family the exchange may give, a non-empty list; with `exchange: limited` only. The container build fails on a scope the family does not have, an empty list, a list without `limited` and `limited` without a list. A later configuration file replaces the list but cannot remove it (`[]` and `null` fail too): to turn a `limited` family into a `denied` one, change the file that sets `exchange_scopes` |
| `client_api.context.policy` | `null` | Service id implementing `ClientContextPolicyInterface`: turns the explicit tenant context on (asked on every request; it must never change the user's stored web context) |
| `client_api.context.header` | `X-Client-Context` | Name of the context header (the host application: `X-App-Context`). Letters, digits and dashes; standard headers (`Authorization`, `Cookie`, …) are refused. Added to the CORS `Access-Control-Allow-Headers` when a policy is set |
| `client_api.context.required` | `false` | `true`: a request without the header answers `400 context_required`; `false`: no header means no context |

The credential minter (`client_api.credential_issuer`) must implement `ClientFamilyCredentialMinterInterface` as soon as
a family other than `time` is registered (configured or through a provider service): otherwise the container build
fails (the default opaque issuer mints `time` credentials only). A minter whose class cannot be known at build time is
checked at approval instead (approving fails and issues nothing).

```yaml
nowo_time_track:
    client_api:
        credential_issuer: App\TimeTrack\Client\AppPasswordDeviceIssuer   # implements ClientFamilyCredentialMinterInterface
        device_flow:
            enabled: true
            scope_families:
                chat:
                    label: Chat
                    scopes:
                        'chat:read': 'Read your conversations'
                        'chat:write': 'Send messages'
                vault:
                    label: Vault
                    scopes:
                        'vault:read': 'List your items'
                        'vault:reveal': 'Reveal a password'
                    exchange: denied          # since 2.13.0: every device needs an approval
                notes:
                    label: Notes
                    scopes:
                        'notes:read': 'Read your notes'
                        'notes:write': 'Edit your notes'
                    exchange: limited         # since 2.13.0: without an approval, only these scopes
                    exchange_scopes: ['notes:read']
        context:
            policy: App\TimeTrack\Client\OrganizationContextPolicy
            header: X-App-Context
```

Container parameter: `%nowo_time_track.client_api.context.header%` (the header name, for hosts that read it elsewhere).

### Session windows of a family (2.15)

Since 2.15.0 a family of `client_api.device_flow.scope_families` may set its own session windows. Both keys are unset
by default: the family's tokens then use the `clients.*` windows, as up to 2.14. The `time` family always uses the
`clients.*` windows. A provider (`DeviceScopeFamilyProviderInterface`) sets the same windows with the
`sessionIdleTtl` / `sessionAbsoluteTtl` arguments of `DeviceScopeFamily`.

| Key | Default | Description |
|---|---|---|
| `client_api.device_flow.scope_families.<key>.session_idle_ttl` | unset | Idle window of the family's tokens (seconds, 600 to 315360000: the last use is refreshed at most every 5 minutes, so a shorter window would end tokens in active use). Used when shorter than `clients.session_idle_ttl`. It also bounds the expiry at issue. With `clients.session_sliding` off the token never slides, so it expires at the latest this long after its issue |
| `client_api.device_flow.scope_families.<key>.session_absolute_ttl` | unset | Cap of the family's tokens after their issue time (seconds, 60 to 315360000), with `clients.session_sliding` on or off. Used when shorter than `clients.session_absolute_ttl` (sliding) and `clients.token_ttl` |

A family window only shortens a token: it is never used when the `clients.*` value is shorter. It applies at issue
(device flow, device token exchange), on each slide, and on each request: a token is refused (`401 invalid_token`) once
it is past the family's cap after its issue time, or unused for longer than the family's idle window. This also
covers tokens issued before the window was set or shortened: no revocation is needed. The stored expiry of such a token
is not rewritten, so session lists show it until the token is purged.

With the device token exchange (`device_flow.exchange`) allowed for the family, the windows hold for the device: a
token the exchange mints inherits the start of the device's session of the family and its last use (column
`origin_issued_at`, [UPGRADING](UPGRADING.md#schema-2150)). Past the windows the exchange answers `approval_required`
for the family and the device needs an approval. Set `exchange: denied` when only an approval may give the family.

```yaml
nowo_time_track:
    clients:
        token_ttl: 2592000
        session_sliding: true
        session_idle_ttl: 2592000      # 30 days: time, chat and every family without its own window
        session_absolute_ttl: 7776000  # 90 days
    client_api:
        device_flow:
            scope_families:
                vault:
                    label: Vault
                    scopes:
                        'vault:read': 'List your items'
                        'vault:reveal': 'Open a value'
                    exchange: denied
                    session_idle_ttl: 604800       # 7 days unused
                    session_absolute_ttl: 2592000  # 30 days after approval
```

## Client capabilities (2.4)

Since 2.4.0 (host application spec 262 block B). Off by default: every registered scope family is granted and usable, as in 2.3.

| Key | Default | Description |
|---|---|---|
| `client_api.capabilities.provider` | `null` | Service id implementing `ClientCapabilitiesProviderInterface`: asked before a family is granted (device flow approval and exchange, `POST login` for `time`), on every client API request of a family token (`403 module_forbidden`) and by `GET me/capabilities` |
| `client_api.capabilities.notifications_provider` | `null` | Since 2.5.1: service id implementing `ClientNotificationCapabilitiesProviderInterface`: the `notifications` fields of `GET me/capabilities` (preview maximum per usable module, [CLIENT-API](CLIENT-API.md#changes-in-251-notification-preview-maximums)). Unset: no `notifications` key |

```yaml
nowo_time_track:
    client_api:
        capabilities:
            provider: App\TimeTrack\Client\WebPermissionCapabilities
            notifications_provider: App\TimeTrack\Client\PreviewMaximums   # since 2.5.1
```

## Desktop identity scope (2.18)

Since 2.18.0 (host application #797). Off by default: `identity:read` is never granted, listed or accepted, and the
scopes of every request are the token's stored ones (the 2.17 behaviour). Two answers change also with the option off:
a password login that would grant no scope gets no token, and a desktop token whose list holds no time-data scope gets
the identity-only `GET me` ([CHANGELOG](CHANGELOG.md) "Changed (also with the option off)"). Host side:
[USAGE](USAGE.md#identity-only-desktop-tokens-218); wire format: [CLIENT-API](CLIENT-API.md#changes-in-218-identity-scope-and-effective-scopes).

| Key | Default | Description |
|---|---|---|
| `client_api.identity_scope.enabled` | `false` | A literal `true` / `false`. On: a `desktop` client whose person may not track time (or holds none of the time scopes asked) gets a `time` token with `identity:read` alone, where your `ClientScopeVisibilityInterface` lets the person hold it; the scopes of each request of a `time` token are *approved ∩ `ClientEffectiveScopesInterface`* (identity alone when no time-data scope is left); `GET me` / `me/capabilities` answer those scopes. Never for the browser extension or a password login |

```yaml
nowo_time_track:
    client_api:
        identity_scope:
            enabled: true   # after the clients that hide Time on 403 insufficient_scope are out
```

The port is an alias, not an option: `Nowo\TimeTrackBundle\Client\ClientEffectiveScopesInterface` (default
`AllowAllClientEffectiveScopes`, every approved scope).

## Sign-in methods (2.19)

Since 2.19.0 (host application #160). Every client session records how it was started (column `sign_in_method` of
`time_track_client_tokens`; the device request keeps the approver's in `time_track_device_codes` and copies it to the
sessions it issues). The bundle records `app_password` (`POST login`) and `device_code` (the device flow); the device
token exchange and the desktop update credential copy the value of the session they come from. A host that approves a
request for a person who signed in another way passes its own value to `DeviceAuthorizationService::approve()` (last
argument `$signInMethod`). Sessions stored before 2.19.0 have none and are listed and exported as `unknown`. Host side:
[USAGE](USAGE.md#sign-in-method-of-a-session-219).

| Key | Default | Description |
|---|---|---|
| `client_api.sign_in_methods` | `[app_password, device_code, browser, password]` | The values a session may record. Each: lowercase letters, digits and underscores, starting with a letter, 32 characters at most. Must list `app_password` and `device_code` (the bundle records them itself); `unknown` is reserved. A value passed to `approve()` or `ClientAuthService::issueToken()` that is not listed throws `InvalidArgumentException` (nothing decided or issued). Literal values only (no `%env()%`). Setting the key replaces the default; lists from several configuration files (for example `packages/` and `packages/prod/`) are appended, so an environment file can add a value but not remove one |

```yaml
nowo_time_track:
    client_api:
        sign_in_methods: [app_password, device_code, browser, password, sso]   # add your own value, e.g. a single sign-on
```

A value you add needs its own label (`sign_in_method.<value>` in the `NowoTimeTrackBundle` domain); the bundle translates
the four defaults and `unknown` in its 7 locales. Removing a value later does not break a device that holds it: the
device token exchange and the update credential keep the stored value.

## Season in GET me (2.17)

Since 2.17.0 (host application spec 324). Off by default: `GET me` is exactly the 2.16 body (no `season` key, no
`features.season`). Host side: [USAGE](USAGE.md#seasonal-scene-and-greetings-217); wire format:
[CLIENT-API](CLIENT-API.md#changes-in-217-season-in-get-me).

| Key | Default | Description |
|---|---|---|
| `client_api.season.provider` | `null` | Service id implementing `Client\ClientUserSeasonSourceInterface` (`seasonFor(TimeTrackUserRef $user, string $locale, ?string $context): ?ClientSeason`), asked once per successful `GET me`. The container build fails when the service does not implement it. Set: `features.season: true`, and `season` while the host returns a valid one |
| `client_api.season.allowed_origins` | `[]` | Exact origins `https://host[:port]` the season images may also come from, besides the client API origin (`client_api.task_url.origin`, else the request origin). Anything else (`http:`, a path, a trailing slash, credentials, a wildcard) fails the build. Clients may restrict origins further (the desktop client loads images from the host application origin only, so the host application keeps this empty) |

```yaml
nowo_time_track:
    client_api:
        task_url:
            origin: '%beacon.app_url%'            # relative season image paths are sent absolute on this origin
        season:
            provider: App\TimeTrack\Client\SeasonSource
            allowed_origins: []                   # e.g. ['https://cdn.example.com'] (exact origins only)
```

## Client API 1.10

Contract v0.3 ([CLIENT-API](CLIENT-API.md)). All values except `task_url.origin` can also come from a
`ClientApiSettingsProviderInterface` (per instance); they are clamped into the ranges below.

| Option | Default | Description |
|--------|---------|-------------|
| `client_api.backdate.max_seconds` | `86400` | How far back `startedAt` on `timer/start` may go (0–86400; hosts may only lower the 24 h default). `0` turns client-supplied `startedAt` / `endedAt` off (`reason: disabled`) |
| `client_api.backdate.clock_skew_seconds` | `120` | Future tolerance of `startedAt` / `endedAt` read as "now" (0–900); beyond it the value is clamped with `reason: future` |
| `client_api.idle.allow_reassign` | `true` | Accept `timer/discard-idle` action `reassign` (`false`: `400 invalid_request`, `features.idle_reassign: false`) |
| `client_api.idle_check.enabled` | `true` | Clients ask the user about idle time (`features.idle_check`) |
| `client_api.idle_check.threshold_minutes` | `10` | Idle minutes before the client asks (5–60) |
| `client_api.idle_check.answer_timeout_minutes` | `5` | Minutes the idle prompt waits for an answer (1–30) |
| `client_api.idle_check.user_can_disable` | `false` | Whether users may turn the idle check off in the client (`limits.idle_check.user_can_disable`, 1.10.1); a provider can decide per user |
| `client_api.idle_check.provider` | `null` | Service implementing `IdleCheckSettingsPolicyInterface` (per-user settings; `null` from it = the values above; its values are clamped; an exception falls back to the values above) |
| `client_api.task_url.origin` | `null` | Expected origin of task URLs (exact `https://host[:port]`); `null` = the request origin |

The server only ever receives the user's idle **decision** (`timer/discard-idle`); no activity signal, idle counter or
input count is sent to it or stored.

Behind a reverse proxy, derive the task URL origin from your public URL instead of the request host (the host application pattern):

```yaml
nowo_time_track:
    client_api:
        task_url:
            origin: '%beacon.app_url%'   # e.g. https://beacon.example.com: bare origin, no path, no trailing slash
        backdate: { max_seconds: 43200 }
        idle_check: { threshold_minutes: 15, provider: App\TimeTrack\OrganisationIdleCheck }
```

## Client API 1.29

| Option | Default | Description |
|--------|---------|-------------|
| `client_api.prefix` | `/api` | Host API prefix of the v1 routes (`<route_prefix><prefix>/time-track/v1/…`); empty or a path starting with `/` and not ending with `/` ([Routes](#routes-req-sf-004)) |
| `client_api.user_checker.enabled` | `true` | Run the Symfony user checker (`checkPreAuth()` + `checkPostAuth()`) for the user of every Bearer token use; a refused account gets `401 invalid_token`. `user_checker: false` is the shorthand to turn it off |
| `client_api.user_checker.service` | `null` | Explicit `UserCheckerInterface` service id (wins over `firewall`); `user_checker: 'app.checker'` is the shorthand |
| `client_api.user_checker.firewall` | `null` | Firewall whose checker runs (`security.user_checker.<firewall>`, including chained checkers such as UserKit's). `null`: the firewall named `main`, else the first firewall with security; none: the `UserCheckerInterface` alias, or no check. An unknown firewall fails the container build |
| `client_api.user_checker.revoke_tokens` | `true` | Delete the refused token (the host application `ActiveAccountClientTokens` behaviour); `false` keeps it, so it works again once the account is re-enabled |
| `client_api.user_checker.required` | `false` | Fail the container build when the resolved checker refuses nobody: none found, Symfony's default `security.user_checker` (`InMemoryUserChecker`, which ignores entity users), or an empty `ChainUserChecker`. `false`: the build logs it and `%nowo_time_track.client_api.user_checker.effective%` is false. Literal value only: the value of an environment variable is not taken into account |

The check also runs before a token is issued (password login: `401 invalid_credentials`; device exchange: `400
access_denied`). Check `bin/console debug:container security.user_checker.main`: with Symfony's default checker the
account check refuses nobody (the build logs it; `required: true` makes it fail).

The checker receives the token's user as the bundle stores it (your `user_class` entity, refreshed from the database on
every request); a DDD host whose firewall user is a wrapper (`accepted_user_classes`) should point `service` at a checker
that accepts the entity. It runs after the token lookup and before `client_api.credential_state`, so a host decorator
such as the host application's `ActiveAccountClientTokens` is no longer needed. Worker mode: the check keeps no state between requests.

```yaml
nowo_time_track:
    client_api:
        prefix: /api                    # → /api/time-track/v1/…
        user_checker:
            firewall: main              # or service: App\Security\AccountChecker
            revoke_tokens: true
            required: true              # fail the build if the checker refuses nobody
        # user_checker: false           # 1.28 behaviour (no account check on token use)
```

## Client distribution

Download links rendered by `@NowoTimeTrackBundle/client_distribution/_downloads.html.twig`. Only absolute http(s)
URLs are kept.

| Option | Default | Description |
|--------|---------|-------------|
| `client_distribution.provider` | `null` | `ClientDistributionProviderInterface` service (default: the links below) |
| `client_distribution.extension.chrome` / `.edge` / `.firefox` | `null` | Store links |
| `client_distribution.desktop.windows` / `.macos` / `.linux` | `null` | Installer links (e.g. GitHub Releases of the public desktop repo) |
| `client_distribution.desktop.latest_version` | `null` | Shown next to the desktop links |
| `client_distribution.desktop.update_manifest_url` | `null` | Tauri `latest.json` (exposed on `ClientDistribution`, not rendered) |
| `client_distribution.min_supported_version.provider` | `null` | `ClientMinSupportedVersionProviderInterface` service (default: the versions below) — 1.9.1 |
| `client_distribution.min_supported_version.extension` / `.desktop` / `.web` | `null` | Oldest supported client version per type, sent by `GET me` as `minSupportedVersion` (key absent when `null`). Must be semver 2.0.0 (`1.4.0`, `2.0.0-rc.1`; no `v` prefix) — 1.9.1 |

## Imported entries and retention (1.11)

```yaml
nowo_time_track:
  imports:
    max_entry_seconds: 2678400   # longest single imported entry (31 days); 3600–31622400
    voidable: false              # since 2.9.0: true = managers may void / restore imported entries (USAGE "Voiding imported time")
    claim_rescope: true          # since 2.11.0: provider mode only; false = claims never re-scope (the 2.10 rule). USAGE "Re-scope on claim and on release"
  retention:
    include_imported: false      # imported entries stay out of retention purges
    anonymise_on_user_delete: false   # since 1.15: true = a user removed through the entity manager leaves the hours, not the person
    former_person_listener: true      # since 1.19: false = no listener on your entity manager; call FormerPersonTimeEntries yourself
```

- Imported entries are written by `Import\ImportedTimeEntryWriter` (host code). Their description is kept **in full**
  (unbounded text column, no length cap).
- Since 1.15 `client_api.profile_provider` also gives the name kept on a deleted user's entries (`getDisplayName()`),
  and, when it implements `ClientUserPrivacySourceInterface`, the `privacy` block of `GET me`.
- `retention.include_imported` feeds `Retention\TimeEntryRetentionPolicy`; the bundle ships no purge yet, so a host
  purge must apply `excludedSources()`.
- `imports.voidable` takes a literal value: `%env(...)%` is refused.

## Working time and timesheets (1.13)

Everything is off by default; see [WORKING-TIME.md](WORKING-TIME.md) for the model. `working_time.enabled`, `timesheets.enabled`
and `timesheets.audit_blocked_edits` take a literal value: `%env(...)%` is refused.

```yaml
nowo_time_track:
  working_time:
    enabled: false
    calendar_provider: ~            # WorkingCalendarSourceInterface service id (null = DerivedWorkingCalendar)
    worked_time_source: ~           # WorkedTimeRecordInterface (null = TaskTimeWorkedTimeSource, legalRecord false)
    overtime_policy: ~              # OvertimePolicyInterface (null = ConfigOvertimePolicy)
    balance:
      start_date: ~                 # Y-m-d; null = after the last locked period, else the last 366 days
    overtime:
      daily_mode: expected          # expected | ordinary_max | none
      ordinary_max_seconds: 32400   # 9 h, art. 34.3 ET
      weekly_mode: expected         # expected | legal_max
      weekly_max_seconds: 144000    # 40 h
      annual_cap_seconds: 288000    # 80 h, art. 35.2 ET (0 = no cap flags)
      ratify_on_approval: true
  timesheets:
    enabled: false
    scope_mode: provider            # provider | single
    scope_provider: ~               # TimesheetScopePolicyInterface (required with scope_mode: provider)
    approver_provider: ~            # TimesheetApproverPolicyInterface (required when enabled)
    period: week                    # week | month; since 2.8.0 the default of a scope without TimesheetScope::$periods
    withdraw_reason: optional       # since 2.8.0: none | optional | required (owner's reason when withdrawing)
    default_timezone: 'UTC'
    submit_requires_period_end: false
    auto_lock_after_days: ~         # null = off
    allow_self_approval: false      # fixed false in 1.13
    admin_roles_view: false
    reopen_roles: []
    approver_sees_notes: false
    audit_blocked_edits: false
    retention_years: 4              # 4-10
  client_api:
    workday_provider: ~             # Workday\WorkdaySourceInterface (R-GDPR §8); null = no workday API
    links_working_time_route: ~     # since 1.19 (spec 198): host route of the working-time page, GET me links.workingTime
    leave_provider: ~               # since 1.22 (spec 204): Client\ClientUserLeaveProviderInterface; GET workday leave
    links_leave_route: ~            # since 1.22 (spec 204): host route of the Leave page, GET me links.leave (with leave_provider)
    balance_provider: ~             # since 2.8.0: Client\ClientBalanceSourceInterface; GET balance from the host in the request's context
```

- Refused at compile time: `timesheets.enabled` without `approver_provider`, `scope_mode: provider` without
  `scope_provider`, `allow_self_approval: true`, an unknown `default_timezone`, `retention_years` outside 4–10, a bad
  `balance.start_date`.
- With `working_time.enabled` and no scope provider, everybody is in one scope `''` (like `scope_mode: single`).
- Period zone: the scope's `TimesheetScope::$timezone`, else the user's working-hours zone, else `default_timezone`.
- Client routes (`clients.routes.*`): `workday`, `workday_action` (`/api/time-track/workday/{action}`), `balance`,
  `timesheets`, `timesheet_submit`, `timesheet_withdraw` (`/api/time-track/timesheets/{periodKey}/submit|withdraw`);
  they answer 404 while their feature is off.
- Public services for hosts: `PeriodLockGuard`, `TimesheetService`, `TimesheetFormHandler`, `TimesheetAccessGuard`,
  `WorkingTimeBalanceService`, `BalanceLedger`, `Ui\TimesheetViewBuilder`.

## Calendar suggestions (1.14)

Off by default; see [USAGE.md](USAGE.md#calendar-suggestions-114) for the flow and [SECURITY.md](SECURITY.md#calendar-suggestions-and-meetings-114) for what is read and stored.

```yaml
nowo_time_track:
  calendar:
    enabled: false
    credential_provider: ~          # CalendarCredentialSourceInterface (host tokens; required for server mode)
    task_key_resolver: ~            # TaskKeyLookupInterface (host task keys; required when enabled)
    providers: [google, microsoft]
    modes: [server]                 # server | local
    lookback_days: 14               # 1-14; events must have ended
    suggestion_ttl_days: 14         # kept after the event ends (1-31)
    sync_interval_minutes: 60       # 5-1440, between two scheduled syncs of one connection
    max_event_seconds: 28800        # longer events are ignored
    max_rules_per_user: 20          # per scope (0-100)
    max_pages: 10                   # provider pages per sync (1-50)
    microsoft_scope: Calendars.ReadBasic   # since 1.19: or Calendars.Read (the meeting reader also reads the body)
    microsoft_extra_scopes: []      # since 2.3: allow-list of extra Graph scopes, e.g. [OnlineMeetings.ReadWrite]
    http_client: http_client        # since 1.20: HTTP client service of the readers and token calls
    oauth:                          # since 1.19: optional OAuth helpers; empty = not configured
      app_provider: ~               # since 1.20: CalendarOAuthAppProviderInterface service id (apps read at runtime)
      google:    { client_id: '', client_secret: '' }
      microsoft: { client_id: '', client_secret: '', tenant: common }
```

- Since 1.19 the readers (`GoogleCalendarEventSource`, `MicrosoftCalendarEventSource`, both
  `CalendarReaderInterface`) and the OAuth helpers (`GoogleCalendarOAuthClient`, `MicrosoftCalendarOAuthClient`) are
  registered whatever `enabled` says, for a host meeting sync ([MEETINGS.md](MEETINGS.md#reading-the-calendars-in-your-sync)).
  Pass the OAuth secrets as `%env()%`; they are not copied into the `nowo_time_track.calendar` parameter.
- Since 1.20 `oauth.app_provider` names a service implementing `Calendar\CalendarOAuthAppProviderInterface`: the OAuth
  apps (client id, secret, Microsoft tenant) are then read from it **on every call** (consent URL, code exchange,
  refresh, revoke, `isConfigured()`), for example from a store encrypted in your database and edited in an admin page
  ([USAGE.md](USAGE.md#calendar-oauth-apps-at-runtime-120)). With it, the static `google` / `microsoft` client id and
  secret are ignored and not compiled into the container; `microsoft.tenant` stays the default for an app returned
  without a tenant. A null answer, an empty client id or secret, or an exception from the provider means "not
  configured": the provider is hidden and its token calls fail with `not_configured` (Google `revoke()` still works:
  it needs no client credentials). A provider exception is logged as a warning with the provider name and exception
  class only. Unset (default), the static
  values apply exactly as in 1.19. A blank service id is refused at compile time.
- Since 1.20 `http_client` (default: the framework `http_client`, optional) names the HTTP client of the calendar
  readers and the OAuth token calls. In debug the profiler's HTTP Client panel records token request bodies in plain
  text (`client_secret`, `code`, `code_verifier`, `refresh_token`; audit ML-L1): where the profiler is on and real
  secrets are used, point this at a client the profiler does not trace. A custom id must exist.
- Since 2.3 `microsoft_extra_scopes` (default `[]`: the 2.2 requests, nothing changes) is the allow-list of extra
  delegated Graph scopes the Microsoft OAuth helper may request with **incremental consent**, for example
  `[OnlineMeetings.ReadWrite]` to create Teams meetings host-side (host application spec 260). Each entry is a Graph scope name
  (`OnlineMeetings.ReadWrite`, `User.Read`: dotted PascalCase, no `https://graph.microsoft.com/` prefix, no OpenID
  scope, no `.default`), at most 10, distinct (case-insensitive) and not the calendar scope; anything else is refused
  at compile time. Listing a scope asks nobody for it: the host asks when it needs it
  (`authorizationUrl(..., [$scope])`), and refreshes ask only for the scopes the person granted
  ([MEETINGS.md](MEETINGS.md#extra-microsoft-scopes-23)).
- Since 1.20 `Calendar\CalendarOAuthClients` (`isConfigured(CalendarProvider)`, `configuredProviders()`,
  `client(CalendarProvider)`) answers provider discovery for your Integrations page, connect buttons and refresh job.

- Refused at compile time: `enabled` without `task_key_resolver`, `server` in `modes` without `credential_provider`,
  unknown providers or modes, values outside the ranges above.
- Without `timesheets.scope_provider` everybody is in one scope `''` (like `scope_mode: single`).
- Server mode needs `symfony/http-client` (the framework `http_client`); without it a sync fails with `no_http_client`.
- Public services for hosts: `Calendar\CalendarConnectionService`, `Calendar\CalendarRuleService`,
  `Calendar\CalendarSyncService`, `Calendar\CalendarSuggestionService`, `Service\ManualEntryService`.

```yaml
nowo_time_track:
  entries:
    allow_without_task: false       # 1.36: timers and entries with neither task nor subject (USAGE "Entries without a task")
    require_allocation: false       # 2.1: refuse interactive stops / manual entries with neither task nor subject (409 allocation_required); a UX gate: system stops store unallocated entries and dispatch TimeEntryUnallocatedEvent
    require_activity_type: false    # 2.1: refuse them without an activity type (only with an ActivityTypeProviderInterface; needs v0.4 clients, UPGRADING "To 2.1.0")
    subjects:                       # 2.1 (host application spec 256): providers implement Subject\TimeSubjectProviderInterface (autoconfigured)
      scope_subject:
        enabled: false              # built-in "the tenant itself" provider over the timesheet scope port
        type: organisation
      search:
        max_per_minute: 60          # client API GET subjects/search per token
  manual_entries:                   # POST entries (sources manual / calendar), Q-O7
    enabled: false
    max_age_days: 31                # oldest start accepted (1-366); accepted suggestions use calendar.lookback_days
```

- Client routes (`clients.routes.*`): `calendar_connections`, `calendar_connection_revoke`
  (`/api/time-track/calendar/connections/{id}`, DELETE), `suggestions`, `suggestions_accept`, `suggestions_dismiss`,
  `suggestions_resolve_keys`, `entries_create` (`POST /api/time-track/entries`); they answer 404 while their feature is
  off. Since 1.21 also `entries_update` (`PATCH /api/time-track/entries/{id}`, name
  `nowo_time_track_api_entries_update`: the `billable` flag of an own entry; always on with the client API; since 2.5.0
  also the correction of an own entry), and since 2.5.0 `entries_void`, `entries_unvoid`
  (`POST /api/time-track/entries/{id}/void` / `unvoid`) and `entries_revisions` (`GET /api/time-track/entries/{id}/revisions`),
  always on with the client API.
- Since 2.5.0: `client_api.corrections.enabled` (default `true`): client corrections of own entries (`PATCH
  entries/{id}` without `billable`); `false` answers `404` on that branch. Not tied to `manual_entries.enabled`.
- Since 2.5.0: `correlation_id_provider` (service id of a `Nowo\CorrelationContract\CorrelationIdProviderInterface`;
  null = the service registered under that interface, else none): the correlation id stored on entry revisions. The
  manage route `routes.entry_history` (default `/tools/time-track/entry-history`, `nowo_time_track_entry_history`) and its
  template `web_ui.templates.entry_history`.

## Meetings API (1.14)

Off by default; host guide in [MEETINGS.md](MEETINGS.md).

```yaml
nowo_time_track:
  meetings:
    enabled: false
    provider: ~                      # MeetingSourceInterface service id (required when enabled)
    max_range_days: 14               # 1..14
    max_past_days: 1                 # 0..7
    default_limit: 100               # 1..200
    refresh_after_seconds: 300       # 60..3600, poll-gap hint to the clients
    rate_limit: { per_hour: 60, per_minute: 6 }
    jitsi_hosts: []                  # extra self-hosted Jitsi hosts (lowercase host names)
    links_calendars_route: ~         # host route of the Calendars page (GET me links.calendars, https only)
```

- Client route `clients.routes.me_meetings` (`/api/time-track/me/meetings`, name `nowo_time_track_client_me_meetings`).
- Refused at compile time: `enabled` without `provider`, values outside the ranges, a Jitsi host that is not a host name.

## Activity monitoring (1.26)

Off by default (spec 199, client contract in [CLIENT-API](CLIENT-API.md#changes-in-126-activity-monitoring-spec-199),
ports in [USAGE](USAGE.md#activity-monitoring-ports-126)). Monitoring is **opt-in**: an organisation enables it only with
a recorded DPIA, and the worker sees the notice before anything is collected. Without `policy_source` nothing changes:
`GET me` has `features.monitoring: false` and no `monitoring` key, and every monitoring route answers 404.

```yaml
nowo_time_track:
  client_api:
    monitoring:
      policy_source: ~             # Monitoring\MonitoringPolicySourceInterface service id (null = off)
      evidence_store: ~            # Monitoring\MonitoringEvidenceStoreInterface service id (required with policy_source)
      acknowledgement_store: ~     # Monitoring\MonitoringAcknowledgementStoreInterface (null = the bundle table)
      signer: ~                    # Monitoring\MonitoringUploadSignerInterface (null = HMAC-SHA256, derived key)
      signing_key: ~               # secret of the default signer (null = kernel.secret), e.g. "%env(TIME_TRACK_MONITORING_KEY)%"
      upload_base_url: ~           # exact "https://host[:port]" (one trailing "/" ok) or "%env(DEFAULT_URI)%" (null = the request's scheme and host)
      rate_limit:                  # per token and 10-minute window, 0 = off, on top of client_api.rate_limit
        intents_per_10_min: 6      # POST screenshots/intent (screenshots/discarded and DELETE screenshots/{id} count apart, same limit)
        uploads_per_10_min: 6      # PUT uploads/{uploadId}
        activity_per_10_min: 30    # POST activity
```

- Refused at compile time: `policy_source` without `evidence_store`; a literal `upload_base_url` that is not an exact
  `https://host[:port]` origin (one trailing `/` allowed). An env placeholder is checked at runtime instead: a resolved
  value with a path, query, fragment, credentials or another scheme makes every intent answer `503
  monitoring_unavailable` (nothing is signed) and logs a warning without the value.
- `upload_base_url` (recommended): the signed upload URLs start with it instead of the request's scheme and host, so a
  forged `Host` header or a TLS proxy without `trusted_proxies` can never turn them into `http://` or another host. The
  path still comes from the `monitoring_upload` route.
- `acknowledgement_store` and `signer` may also be set by aliasing the interface in your services (DDD hosts).
- The default signer never uses the secret as the key: it derives one per call (HMAC of a fixed purpose string). Changing
  `signing_key` (or `kernel.secret`) only invalidates the upload URLs of the last 120 seconds. For a rotation with
  current + previous keys, alias `MonitoringUploadSignerInterface` to your own signer.
- Parameter `nowo_time_track.client_api.monitoring.enabled` (bool) tells whether both ports are configured.
- Client routes (`clients.routes.*`, change path or name like the others): `monitoring_acknowledge` (`POST
  /api/time-track/monitoring/acknowledge`), `monitoring_screenshot_intent` (`POST …/monitoring/screenshots/intent`),
  `monitoring_upload` (`PUT …/monitoring/uploads/{uploadId}`; the signed URLs are generated from this route, absolute,
  so set `framework.trusted_hosts` / your proxy so the generated host is the public one), `monitoring_screenshot_discarded`
  (`POST …/monitoring/screenshots/discarded`), `monitoring_screenshot_delete` (`DELETE …/monitoring/screenshots/{screenshotId}`)
  and `monitoring_activity` (`POST …/monitoring/activity`); names `nowo_time_track_api_monitoring_*`.
- Fixed by the contract (not configurable): URL lifetime 120 s, clock skew ± 120 s, images ≤ 1 572 864 bytes (1.5 MiB),
  `image/webp` or `image/jpeg`, ≤ 3840 px a side, ≤ 200 activity items per batch.
- Tables (always mapped, empty while off): `<prefix>_monitoring_acknowledgements`, `<prefix>_monitoring_upload_intents`
  (see [UPGRADING](UPGRADING.md#to-1260)). `nowo:time-track:client-tokens:purge` also deletes upload intents older than
  24 h.

## Security

| Option | Default | Description |
|--------|---------|-------------|
| `security.access_checker` | `null` | Custom `TimeTrackAccessCheckerInterface` service id |
| `security.access_roles` | `[ROLE_USER]` | Open manage UI (hosts may set `ROLE_ADMIN` for admin-only) |
| `security.allow_unauthenticated` | `false` | DEV/DEMO only — wires AllowAll checker; production MUST keep `false`. Configuration file only, literal `true` or `false`, or a `%parameter%` that holds one: it chooses the access checker while the container is built, so `%env(bool:NAME)%` is refused, also when `access_checker` is set. Use `when@dev` or `config/packages/dev/` to set it per environment |
| `security.admin_roles` | `[ROLE_ADMIN]` | Full report access via `TeamAccessGuard` |
| `security.manager_can_view_entries` | `true` | Managers see team entries. Accepts `%env(bool:NAME)%`, read at run time |
| `security.manager_can_edit_entries` | (removed) | **Removed in 2.0** (deprecated since 1.5): team managers may edit in `TeamAccessGuard::canEditEntry()` (host code; the bundle ships no entry edit route). Refuse them in a `nowo_time_track.time_entry.access_check` listener. `false` fails the container build, `true` is a deprecated no-op (removed in 3.0) |

Manage UI requires `symfony/security-bundle` when `allow_unauthenticated` is `false` (compile-time `LogicException` otherwise).

```yaml
# config/packages/security.yaml (example)
security:
    access_control:
        - { path: ^/tools/time-track, roles: ROLE_USER }
```

See [BROWSER-EXTENSION.md](BROWSER-EXTENSION.md) and [DESKTOP-AGENT.md](DESKTOP-AGENT.md) for client setup.
