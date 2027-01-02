# Client API reference (1.29, contract v0.3.1 + timetrack-next v1.1 + §TT-MON; 2.2 contract v0.5)

API of the browser extension ([nowo-tech/time-track-extension](https://github.com/nowo-tech/time-track-extension))
and the desktop app ([nowo-tech/time-track-desktop](https://github.com/nowo-tech/time-track-desktop)). Enabled with
`clients.enabled: true`; the device flow additionally with `client_api.device_flow.enabled: true`. Paths below are the
defaults (`clients.routes.*`, `route_prefix`). Host wiring: [USAGE](USAGE.md#host-integration-client-api-19); options:
[CONFIGURATION](CONFIGURATION.md#client-api-19); threat model: [SECURITY](SECURITY.md#client-api).

## Table of contents

- [Paths and versions (1.29)](#paths-and-versions-129)
  - [Publishing only some routes (`client_api.routes.include`, 1.30)](#publishing-only-some-routes-client_apiroutesinclude-130)
  - [Route table](#route-table)
  - [Alias policy](#alias-policy)
  - [Hosts must check](#hosts-must-check)
- [Account check on every token use (1.29)](#account-check-on-every-token-use-129)
- [Changes in 2.18 (identity scope and effective scopes)](#changes-in-218-identity-scope-and-effective-scopes)
  - [The `identity:read` scope](#the-identityread-scope)
  - [Effective scopes on every request](#effective-scopes-on-every-request)
  - [Client checklist (2.18)](#client-checklist-218)
- [Changes in 2.17 (season in GET me)](#changes-in-217-season-in-get-me)
  - [GET me: `season`](#get-me-season)
  - [Client checklist (2.17)](#client-checklist-217)
- [Changes in 2.13 (families that need an approval)](#changes-in-213-families-that-need-an-approval)
- [Changes in 2.12 (desktop update credential)](#changes-in-212-desktop-update-credential)
  - [Issuance and rotation](#issuance-and-rotation)
  - [Use: the updater route only](#use-the-updater-route-only)
  - [POST updates/desktop/credential/revoke](#post-updatesdesktopcredentialrevoke)
  - [Revocation and the device list](#revocation-and-the-device-list)
  - [Host wiring (2.12)](#host-wiring-212)
- [Changes in 2.9 (device token exchange)](#changes-in-29-device-token-exchange)
  - [POST device/exchange](#post-deviceexchange)
  - [Rotation, sign-out and revocation](#rotation-sign-out-and-revocation)
  - [Client checklist (2.9)](#client-checklist-29)
- [Changes in 2.8 (timesheets in the request's context, host balance, contract §10.2)](#changes-in-28-timesheets-in-the-requests-context-host-balance-contract-102)
- [Changes in 2.7 (sliding sessions and several families)](#changes-in-27-sliding-sessions-and-several-families)
  - [Sliding session expiry](#sliding-session-expiry)
  - [Several families in one approval](#several-families-in-one-approval)
- [Changes in 2.5.1 (notification preview maximums)](#changes-in-251-notification-preview-maximums)
- [Changes in 2.5 (correct, void and history)](#changes-in-25-correct-void-and-history)
  - [Entry fields (2.5)](#entry-fields-25)
  - [PATCH entries/{id}: correction (2.5)](#patch-entriesid-correction-25)
  - [POST entries/{id}/void and unvoid](#post-entriesidvoid-and-unvoid)
  - [GET entries/{id}/revisions](#get-entriesidrevisions)
  - [Voided entries and sums (2.5)](#voided-entries-and-sums-25)
  - [Answers to client questions (2.5)](#answers-to-client-questions-25)
- [Changes in 2.4 (capabilities, host application spec 262)](#changes-in-24-capabilities-host-application-spec-262)
  - [GET me/capabilities](#get-mecapabilities)
  - [403 semantics: module revoked vs signed out](#403-semantics-module-revoked-vs-signed-out)
  - [Grants](#grants)
  - [What the host provider is asked (audit ZDB-L1)](#what-the-host-provider-is-asked-audit-zdb-l1)
- [Changes in 2.2 (scope families, contract v0.5)](#changes-in-22-scope-families-contract-v05)
- [Changes in 2.1 (subjects and activity types, spec 256)](#changes-in-21-subjects-and-activity-types-spec-256)
- [Changes in 2.0](#changes-in-20)
- [Changes in 1.41 (monitoring privacy decisions D4, D9, D11)](#changes-in-141-monitoring-privacy-decisions-d4-d9-d11)
- [Changes in 1.26 (activity monitoring, spec 199)](#changes-in-126-activity-monitoring-spec-199)
  - [GET me: `monitoring`](#get-me-monitoring)
  - [POST monitoring/acknowledge](#post-monitoringacknowledge)
  - [Screenshot upload (two steps)](#screenshot-upload-two-steps)
  - [POST monitoring/screenshots/discarded](#post-monitoringscreenshotsdiscarded)
  - [DELETE monitoring/screenshots/{id}](#delete-monitoringscreenshotsid)
  - [POST monitoring/activity](#post-monitoringactivity)
  - [Client checklist](#client-checklist)
- [Changes in 1.22 (leave, spec 204)](#changes-in-122-leave-spec-204)
- [Changes in 1.21 (billable)](#changes-in-121-billable)
  - [PATCH entries/{id} (1.21)](#patch-entriesid-121)
- [Changes in 1.19 (links.workingTime)](#changes-in-119-linksworkingtime)
- [Changes in 1.14 (calendar suggestions, manual entries)](#changes-in-114-calendar-suggestions-manual-entries)
  - [GET me/meetings (1.14)](#get-memeetings-114)
- [Changes in 1.13 (working time, timesheets, task effort)](#changes-in-113-working-time-timesheets-task-effort)
  - [Workday (R-GDPR §8)](#workday-r-gdpr-8)
  - [Balance](#balance)
  - [Timesheets](#timesheets)
- [Notes](#notes)
- [Changes in 1.11 (imported entries)](#changes-in-111-imported-entries)
- [Changes in v0.3.1 (1.10.1)](#changes-in-v031-1101)
- [Changes since v0.2 (1.10)](#changes-since-v02-110)
- [Conventions](#conventions)
- [Credential model](#credential-model)
- [Scopes](#scopes)
- [Errors](#errors)
- [Endpoints](#endpoints)
  - [POST login](#post-login)
  - [POST updates/desktop/credential/revoke (2.12)](#post-updatesdesktopcredentialrevoke-212)
  - [POST logout](#post-logout)
  - [GET me](#get-me)
  - [GET tasks](#get-tasks)
  - [GET timer](#get-timer)
  - [POST timer/start](#post-timerstart)
  - [POST timer/stop](#post-timerstop)
  - [POST timer/switch](#post-timerswitch)
  - [POST timer/discard-idle](#post-timerdiscard-idle)
  - [POST heartbeat (removed in 2.0)](#post-heartbeat-removed-in-20)
  - [GET entries](#get-entries)
  - [GET export](#get-export)
  - [POST device/code](#post-devicecode)
  - [POST device/token](#post-devicetoken)
- [Device verification page](#device-verification-page)
- [Task details](#task-details)
- [Client-supplied times](#client-supplied-times)
- [Idle check](#idle-check)

## Paths and versions (1.29)

Since 1.29 (REQ-API-001, house rule `<prefix>/<segment>/v<N>`) every client API route is served at two paths:

- **v1 (canonical):** `<route_prefix><client_api.prefix>/time-track/v1/<suffix>`, default `/api/time-track/v1/…`, route
  name `nowo_time_track_api_v1_<key>`. The suffix is the default path after `/api/time-track` (for example `timer/start`).
  The per-route `clients.routes.*.path` / `.name` options do not move it; `client_api.prefix` (default `/api`) and
  `route_prefix` do. The container parameter `%nowo_time_track.client_api.v1_path_prefix%` holds the full prefix
  (default `/api/time-track/v1`).
- **Unversioned (legacy):** the 1.28 paths and names (`clients.routes.*`, default `/api/time-track/<suffix>`,
  `nowo_time_track_api_<key>`), unchanged.

Both routes of a pair have the same controller, methods, requirements and defaults: the same authentication, scopes,
rate limits (the buckets are keyed by token and client IP, never by path), CORS answers and response bodies. A token
issued on one path works on the other. Every section below names the unversioned path; prepend `v1/` after
`/api/time-track/` for the canonical one. The time-track-desktop and time-track-extension releases keep calling the
unversioned paths for now.

### Publishing only some routes (`client_api.routes.include`, 1.30)

By default the route import (`nowo_time_track` or `nowo_time_track_api`) publishes every client route. A host that offers
only part of the API (for example the host application, which has no balance, calendar, entry create/edit, suggestions or timesheets)
lists the route **keys** it wants (the first column of the route table below):

```yaml
nowo_time_track:
    client_api:
        routes:
            include: [login, logout, me, tasks, timer, timer_start, timer_stop, timer_switch, entries]
```

The list applies to the unversioned paths and to the v1 twins alike. A route that is not listed **does not exist**: it
has no route name and the router answers 404, whatever the feature switches say. Empty (default) = all routes, as in
1.29. An unknown key fails the container build. The device flow routes (`device_code`, `device_token`) are listed the
same way and still need `client_api.device_flow.enabled`. A host that hand-imports routes keeps doing so; the option
only narrows the import.

**Routes that depend on each other (audit SR-TT-L1/L2).** A list that leaves out a route another listed route needs fails
the container build with a `LogicException` naming the missing key:

| Listed | Also required |
|--------|---------------|
| `login`, `device_token` | `logout` (a client must be able to revoke the token it was given) |
| `monitoring_upload`, `monitoring_screenshot_intent` | `monitoring_screenshot_delete`, `monitoring_acknowledge` |
| `calendar_connections` | `calendar_connection_revoke` |
| `timer_start`, `timer_switch` | `timer_stop` (a running timer must be stoppable) |
| `monitoring_activity` | `monitoring_acknowledge` |
| `timesheet_submit` | `timesheet_withdraw` (a submitted timesheet can be withdrawn) |
| `entries_create` | `entries` (the CORS preflight of `POST entries` is answered by the GET route) |
| `entries_void` | `entries_unvoid` (since 2.5: a voided entry can always be unvoided) |

### Route table

`debug:router` of the functional kernel (client API and device flow on, default configuration):

| Key | Methods | Unversioned path (permanent alias) and name | v1 path and name |
|---|---|---|---|
| `login` | POST, OPTIONS | `/api/time-track/login` `nowo_time_track_api_login` | `/api/time-track/v1/login` `nowo_time_track_api_v1_login` |
| `logout` | POST, OPTIONS | `/api/time-track/logout` `nowo_time_track_api_logout` | `/api/time-track/v1/logout` `nowo_time_track_api_v1_logout` |
| `me` | GET, OPTIONS | `/api/time-track/me` `nowo_time_track_api_me` | `/api/time-track/v1/me` `nowo_time_track_api_v1_me` |
| `tasks` | GET, OPTIONS | `/api/time-track/tasks` `nowo_time_track_api_tasks` | `/api/time-track/v1/tasks` `nowo_time_track_api_v1_tasks` |
| `timer` | GET, OPTIONS | `/api/time-track/timer` `nowo_time_track_api_timer` | `/api/time-track/v1/timer` `nowo_time_track_api_v1_timer` |
| `timer_start` | POST, OPTIONS | `/api/time-track/timer/start` `nowo_time_track_api_timer_start` | `/api/time-track/v1/timer/start` `nowo_time_track_api_v1_timer_start` |
| `timer_stop` | POST, OPTIONS | `/api/time-track/timer/stop` `nowo_time_track_api_timer_stop` | `/api/time-track/v1/timer/stop` `nowo_time_track_api_v1_timer_stop` |
| `entries` | GET, OPTIONS | `/api/time-track/entries` `nowo_time_track_api_entries` | `/api/time-track/v1/entries` `nowo_time_track_api_v1_entries` |
| `timer_switch` | POST, OPTIONS | `/api/time-track/timer/switch` `nowo_time_track_api_timer_switch` | `/api/time-track/v1/timer/switch` `nowo_time_track_api_v1_timer_switch` |
| `timer_discard_idle` | POST, OPTIONS | `/api/time-track/timer/discard-idle` `nowo_time_track_api_timer_discard_idle` | `/api/time-track/v1/timer/discard-idle` `nowo_time_track_api_v1_timer_discard_idle` |
| `export` | GET, OPTIONS | `/api/time-track/export` `nowo_time_track_api_export` | `/api/time-track/v1/export` `nowo_time_track_api_v1_export` |
| `workday` | GET, OPTIONS | `/api/time-track/workday` `nowo_time_track_api_workday` | `/api/time-track/v1/workday` `nowo_time_track_api_v1_workday` |
| `workday_action` | POST, OPTIONS | `/api/time-track/workday/{action}` `nowo_time_track_api_workday_action` | `/api/time-track/v1/workday/{action}` `nowo_time_track_api_v1_workday_action` |
| `balance` | GET, OPTIONS | `/api/time-track/balance` `nowo_time_track_api_balance` | `/api/time-track/v1/balance` `nowo_time_track_api_v1_balance` |
| `timesheets` | GET, OPTIONS | `/api/time-track/timesheets` `nowo_time_track_api_timesheets` | `/api/time-track/v1/timesheets` `nowo_time_track_api_v1_timesheets` |
| `timesheet_submit` | POST, OPTIONS | `/api/time-track/timesheets/{periodKey}/submit` `nowo_time_track_api_timesheet_submit` | `/api/time-track/v1/timesheets/{periodKey}/submit` `nowo_time_track_api_v1_timesheet_submit` |
| `timesheet_withdraw` | POST, OPTIONS | `/api/time-track/timesheets/{periodKey}/withdraw` `nowo_time_track_api_timesheet_withdraw` | `/api/time-track/v1/timesheets/{periodKey}/withdraw` `nowo_time_track_api_v1_timesheet_withdraw` |
| `calendar_connections` | GET, OPTIONS | `/api/time-track/calendar/connections` `nowo_time_track_api_calendar_connections` | `/api/time-track/v1/calendar/connections` `nowo_time_track_api_v1_calendar_connections` |
| `calendar_connection_revoke` | DELETE, OPTIONS | `/api/time-track/calendar/connections/{id}` `nowo_time_track_api_calendar_connection_revoke` | `/api/time-track/v1/calendar/connections/{id}` `nowo_time_track_api_v1_calendar_connection_revoke` |
| `suggestions` | GET, OPTIONS | `/api/time-track/suggestions` `nowo_time_track_api_suggestions` | `/api/time-track/v1/suggestions` `nowo_time_track_api_v1_suggestions` |
| `suggestions_accept` | POST, OPTIONS | `/api/time-track/suggestions/accept` `nowo_time_track_api_suggestions_accept` | `/api/time-track/v1/suggestions/accept` `nowo_time_track_api_v1_suggestions_accept` |
| `suggestions_dismiss` | POST, OPTIONS | `/api/time-track/suggestions/dismiss` `nowo_time_track_api_suggestions_dismiss` | `/api/time-track/v1/suggestions/dismiss` `nowo_time_track_api_v1_suggestions_dismiss` |
| `suggestions_resolve_keys` | POST, OPTIONS | `/api/time-track/suggestions/resolve-keys` `nowo_time_track_api_suggestions_resolve_keys` | `/api/time-track/v1/suggestions/resolve-keys` `nowo_time_track_api_v1_suggestions_resolve_keys` |
| `entries_create` | POST | `/api/time-track/entries` `nowo_time_track_api_entries_create` | `/api/time-track/v1/entries` `nowo_time_track_api_v1_entries_create` |
| `entries_update` | PATCH, OPTIONS | `/api/time-track/entries/{id}` `nowo_time_track_api_entries_update` | `/api/time-track/v1/entries/{id}` `nowo_time_track_api_v1_entries_update` |
| `me_meetings` | GET, OPTIONS | `/api/time-track/me/meetings` `nowo_time_track_client_me_meetings` | `/api/time-track/v1/me/meetings` `nowo_time_track_api_v1_me_meetings` |
| `monitoring_acknowledge` | POST, OPTIONS | `/api/time-track/monitoring/acknowledge` `nowo_time_track_api_monitoring_acknowledge` | `/api/time-track/v1/monitoring/acknowledge` `nowo_time_track_api_v1_monitoring_acknowledge` |
| `monitoring_screenshot_intent` | POST, OPTIONS | `/api/time-track/monitoring/screenshots/intent` `nowo_time_track_api_monitoring_screenshot_intent` | `/api/time-track/v1/monitoring/screenshots/intent` `nowo_time_track_api_v1_monitoring_screenshot_intent` |
| `monitoring_upload` | PUT, OPTIONS | `/api/time-track/monitoring/uploads/{uploadId}` `nowo_time_track_api_monitoring_upload` | `/api/time-track/v1/monitoring/uploads/{uploadId}` `nowo_time_track_api_v1_monitoring_upload` |
| `monitoring_screenshot_discarded` | POST, OPTIONS | `/api/time-track/monitoring/screenshots/discarded` `nowo_time_track_api_monitoring_screenshot_discarded` | `/api/time-track/v1/monitoring/screenshots/discarded` `nowo_time_track_api_v1_monitoring_screenshot_discarded` |
| `monitoring_screenshot_delete` | DELETE, OPTIONS | `/api/time-track/monitoring/screenshots/{screenshotId}` `nowo_time_track_api_monitoring_screenshot_delete` | `/api/time-track/v1/monitoring/screenshots/{screenshotId}` `nowo_time_track_api_v1_monitoring_screenshot_delete` |
| `monitoring_activity` | POST, OPTIONS | `/api/time-track/monitoring/activity` `nowo_time_track_api_monitoring_activity` | `/api/time-track/v1/monitoring/activity` `nowo_time_track_api_v1_monitoring_activity` |
| `me_capabilities` | GET, OPTIONS | `/api/time-track/me/capabilities` `nowo_time_track_api_me_capabilities` | `/api/time-track/v1/me/capabilities` `nowo_time_track_api_v1_me_capabilities` |
| `entries_void` | POST, OPTIONS | `/api/time-track/entries/{id}/void` `nowo_time_track_api_entries_void` | `/api/time-track/v1/entries/{id}/void` `nowo_time_track_api_v1_entries_void` |
| `entries_unvoid` | POST, OPTIONS | `/api/time-track/entries/{id}/unvoid` `nowo_time_track_api_entries_unvoid` | `/api/time-track/v1/entries/{id}/unvoid` `nowo_time_track_api_v1_entries_unvoid` |
| `entries_revisions` | GET, OPTIONS | `/api/time-track/entries/{id}/revisions` `nowo_time_track_api_entries_revisions` | `/api/time-track/v1/entries/{id}/revisions` `nowo_time_track_api_v1_entries_revisions` |
| `device_code` | POST, OPTIONS | `/api/time-track/device/code` `nowo_time_track_api_device_code` | `/api/time-track/v1/device/code` `nowo_time_track_api_v1_device_code` |
| `device_token` | POST, OPTIONS | `/api/time-track/device/token` `nowo_time_track_api_device_token` | `/api/time-track/v1/device/token` `nowo_time_track_api_v1_device_token` |
| `device_exchange` (2.9) | POST, OPTIONS | `/api/time-track/device/exchange` `nowo_time_track_api_device_exchange` | `/api/time-track/v1/device/exchange` `nowo_time_track_api_v1_device_exchange` |
| `update_credential_revoke` (2.12) | POST, OPTIONS | `/api/time-track/updates/desktop/credential/revoke` `nowo_time_track_api_update_credential_revoke` | `/api/time-track/v1/updates/desktop/credential/revoke` `nowo_time_track_api_v1_update_credential_revoke` |

`entries_create` has no `OPTIONS`: the `entries` route of the same path answers the preflight (both versions).

### Alias policy

The unversioned paths are **permanent** aliases: installed desktop and extension clients call them, so they are never
deprecated for removal (owner decision 2026-11-17, rule D-20261110-04 for installed clients). Keep your
`clients.routes.*` names if your code generates URLs from them. New clients should call the v1 paths.

Hosts that import the routes get both versions. A host that routes only the API can import
`type: nowo_time_track_api` (both versions of every client route, no manage page, no device verification page). A
`clients.routes.*` name or path equal to a v1 route's name or path (with a common method) fails the container build.

### Hosts must check

The bundle's Bearer check, account check, scopes, rate limits and CORS answers apply to both versions, whatever the
host firewall. Host rules written for the unversioned paths do not follow the v1 paths on their own:

- the **firewall** `pattern` of the stateless API firewall: `^/api/time-track/` covers both versions; a pattern that
  excludes v1 or lists exact paths sends v1 to another firewall. A firewall with `ROLE_USER` in `access_control` then
  fails closed (its own `401`), never open;
- **`access_control`**: IP allow-lists, `requires_channel`, roles on these paths;
- reverse **proxy / WAF / CORS / logging** rules (rate limits, CORS added at the proxy, `Authorization` redaction);
- **custom legacy paths** (`clients.routes.*.path`): v1 stays under `%nowo_time_track.client_api.v1_path_prefix%`
  (default `/api/time-track/v1`); add `^%nowo_time_track.client_api.v1_path_prefix%/` to those rules.

## Account check on every token use (1.29)

Every Bearer token use runs the Symfony user checker (`checkPreAuth()` then `checkPostAuth()`) for the token's user
(`client_api.user_checker`, on by default). The same check runs before a token is issued: a refused account gets
`401 invalid_credentials` at `login` and `400 access_denied` at `device/token` (the approval is consumed). It refuses
only what the checker refuses: with Symfony's default firewall checker (`InMemoryUserChecker`) nobody is refused, the
build logs it and `%nowo_time_track.client_api.user_checker.effective%` is false (`required: true` fails the build). A disabled, locked or expired account (any `AuthenticationException`,
such as `DisabledException`, `LockedException`, `AccountExpiredException`, `CredentialsExpiredException`) gets the usual
`401 invalid_token` with `WWW-Authenticate: Bearer error="invalid_token"`, audited as `request_denied` with reason
`account_inactive`. The token is deleted by default (`revoke_tokens: true`): once the account is re-enabled the client
signs in again. With `revoke_tokens: false` the token works again as soon as the account is re-enabled. The check runs
after the token lookup and before the last-used update, `ClientCredentialStateInterface`, the rate limit and the scope
check. Options:
[CONFIGURATION](CONFIGURATION.md#client-api-129).

## Changes in 2.18 (identity scope and effective scopes)

Host application #797. Only while the host sets `client_api.identity_scope.enabled: true`; otherwise every answer is
the 2.17 one.

### The `identity:read` scope

- A scope of the `time` family, for `desktop` clients only. A desktop whose person may not track time gets a `time`
  token with `"scopes": ["identity:read"]` from `device/token` (and the host's own sign-in routes), also when it asked
  for the time scopes: there is no need to ask for it. Members get their time scopes, with `identity:read` implied and
  not listed. The browser extension and `POST login` never get it.
- The identity routes take that token: `GET me`, `GET me/capabilities`, `POST device/exchange`, `POST device/code` with
  the token as Bearer, `POST logout`, the host's updater route. Every other route answers:

```
HTTP/1.1 403 Forbidden
WWW-Authenticate: Bearer error="insufficient_scope", scope="timer:read"

{"error": "insufficient_scope", "message": "The token lacks the \"timer:read\" scope."}
```

  never `401` (keep the session) and never `module_forbidden` (the scope is checked before the module).

### Effective scopes on every request

- The scopes of a request are those approved **and** still allowed now. A member who loses time tracking drops to
  `["identity:read"]` on the next request, with the same token; back to member, the approved list is whole again. A
  viewer who becomes a member keeps `["identity:read"]` until they approve again: `GET me/capabilities` then answers
  `modules.time: true` with a token lacking `timer:read` — offer *Approve again* (`device/code` with the time token as
  Bearer).
- `GET me.scopes` and `GET me/capabilities.scopes` are the effective list, never empty for a time token of a desktop.
- `GET me.features` of a desktop token that holds a time-data scope is the 2.17 answer (since 2.18.1): what the host
  offers the person, whatever the token's scopes. It grants nothing: every route checks its own scope. Compare a true
  feature with a missing scope (`workday` ↔ `workday:read`, `balance` ↔ `balance:read`, `timesheets` ↔
  `timesheet:read`, `meetings` ↔ `meetings:read`, `monitoring` ↔ `monitoring:write`, `manual_entries` ↔
  `entries:write`, `calendar_suggestions` ↔ `suggestions:read`, `start_backdate` / `stop_backdate` / `idle_reassign` /
  `idle_check` ↔ `timer:write`) to offer *Approve again*. The time data of the body follows the effective list:
  `timesheet` is `null` without `timesheet:read`, `meetings` and `links.calendars` without `meetings:read`,
  `links.workingTime` / `links.leave` without `workday:read`, and there is no `monitoring` key without
  `monitoring:write`. (2.18.0 also trimmed `features` for these tokens.)
- With no time-data scope (identity-only), every time feature is false, also `task_effort`, `activityTypes`,
  `requireAllocation` and `requireActivityType`, and `subjects` is `[]`; `timesheet` and `meetings` are `null`, there
  is no `monitoring` key, `links.calendars`, `links.workingTime` (and `links.leave`) are `null`. Such an identity-only
  answer carries only what the consent names: `userId`, `identifier`, `displayName`, `locale`, `scopes`, plus
  `minSupportedVersion`, `features` and `limits.backdate`, and (since 2.18.1, with a context policy) `contexts` and
  `context`: the person's own contexts and the one the request named, as in the full body. `workingHours` and
  `daysOff` are `null`, `features.season` is false, and there is no `privacy`, `limits.idle_check` or `season` key. A
  desktop token whose list holds no time-data scope gets this answer even after the host turned the option off (then
  without `contexts` / `context`). The browser extension's `GET me` is never scoped: its whole body is the 2.17 one even
  when the host narrows its effective scopes (its time-data routes still check them).
- `GET me/capabilities`: `modules.time` keeps meaning "may track time"; `grantableScopes.time` (present only while it
  is true) lists `identity:read` among the time scopes; `links` is unchanged.

### Client checklist (2.18)

- Treat `403 insufficient_scope` on a time route as "hide Time", never as a sign-out.
- Read `GET me.scopes` (not the sign-in answer) to decide what to show: it can change without a new sign-in.
- A `200` of `device/token` for the `time` family may carry `["identity:read"]` alone: store it like any time token.

## Changes in 2.17 (season in GET me)

Additive (host application spec 324); contract v0.5 is kept. Only with a host `client_api.season.provider`
([USAGE](USAGE.md#seasonal-scene-and-greetings-217)): without one `GET me` is byte for byte the 2.16 body. With one,
`GET me` sends `features.season: true` (the server supports the key) and, while the host has a valid season, the key
`season`. No other route, field, header or status changes; nothing about the season is returned before sign-in.

### GET me: `season`

```json
"features": {"…": true, "season": true},
"season": {
  "key": "winter",
  "scene": {"url": "https://beacon.example.com/api/time-track/v1/season/assets/9f2c….webp", "width": 1920, "height": 1080, "alt": "Snow on the hills"},
  "greeting": "Good morning, Ana",
  "greeting_anonymous": "Good morning",
  "ornament": {"key": "snowflake", "url": "https://beacon.example.com/api/time-track/v1/season/assets/41ab….svg"},
  "valid_until": "2027-01-07T00:00:00+00:00"
}
```

Schema: [`schemas/season.v1.json`](schemas/season.v1.json).

- **Presence:** `season` is present only while the host has a valid season; it is never `null`. A failing host, a
  `valid_until` in the past or more than 31 days ahead, or a scene image the server may not publish all leave the key
  out (the response is still `200`).
- **`key`** and **`ornament.key`** are OPEN lists (`^[a-z0-9]+(?:-[a-z0-9]+)*$`, 1–40 characters; e.g. `winter`,
  `autumn`, `halloween`, `snowflake`, `leaf`, `pumpkin`). A key you do not know: still show the scene and the greetings,
  never fail. A new `key` means a new season.
- **`greeting`** may hold the first word of the person's display name; **`greeting_anonymous`** is the same greeting
  without it (lock screen). Both are plain text of at most 120 characters (grapheme clusters, at most 480 bytes),
  cleaned of control and invisible characters; `greeting` is never empty. Since 2.17.1 `greeting_anonymous` may be
  `""` (the key is always present): on a day with a personal greeting only (e.g. a birthday outside any season) there is
  no anonymous one, so treat `""` as "no anonymous greeting" (show none, or your own default; never fall back to `greeting` on the lock screen) and still show the
  season. Render both as text only and keep them in memory only.
- **`scene.alt`** is plain text of at most 150 characters, or `""` for a decorative image (render as text only).
  `width` / `height` are 1–4096 pixels.
- **URLs** are always absolute https, on the client API origin or one of the host's `client_api.season.allowed_origins`
  (the host may send root-relative paths; the server makes them absolute). Images are immutable (hashed names). An
  ornament may be SVG: render it only with `<img>`, never inline. **`ornament`** is `null` when there is none or its URL
  may not be published (the season is kept). A client may load images from fewer origins than the server allows
  (the desktop client: only the host application origin, under `/api/time-track/v1/season/assets/`); it then still shows the greetings.
- **`valid_until`** is RFC 3339 with an offset, always UTC (`+00:00`), at most 31 days ahead.
- **Headers** of `GET me` are unchanged (`Cache-Control: no-cache, private`).

### Client checklist (2.17)

- Show the season while `now < valid_until`; at `valid_until` hide it and fetch `GET me` again after a 0–300 s random
  jitter.
- Remove the season when a `GET me` has no `season` key.
- Treat a missing `features.season` as `false` (an older server or no host source).
- Ignore unknown keys inside `season` and unknown key values.

## Changes in 2.13 (families that need an approval)

Additive. A host application may say, per scope family, how much `POST device/exchange` gives without an approval by the
person: every scope (the default), some scopes or nothing. No route, field or status changes; there is one new value of
`refused`.

```json
{"families": [
  {"family": "vault", "refused": "approval_required"},
  {"family": "notes", "accessToken": "…", "expiresAt": "2026-12-28T10:00:00+00:00", "scopes": ["notes:read"]}
]}
```

- **`approval_required`**: the person may use this family, but this device needs their approval for it, or for the
  scopes asked. Offer "Approve this device for Vault in the browser" and start the device flow: `POST device/code` with
  `family` and `scopes` (or `families`) and the device's `time` token as Bearer link, then poll `device/token`. Asking the
  exchange again gives the same answer: do not retry it. Since 2.15.0 the same answer also comes for a family whose
  own session windows (idle time, cap) this device has used up: a new approval starts them again.
- The other reasons come first and mean what they did: a person who may not use the family gets `not_allowed` or
  `feature_off`, a family the host does not register `unknown_family`. An approval would not help there.
- **Fewer scopes than asked:** when only some scopes are given without an approval, the others are left out of the
  answer, as unknown scopes are. Read `scopes`; for the rest, use the device flow.
- **Keep the approved token.** A token the person approved keeps working, and is renewed by use as before, when the
  exchange refuses its family. When the exchange gives fewer scopes than that token holds, it does not revoke it either:
  do not replace it with the narrower one, and do not ask the exchange for that family while it is valid.
- **Approval page:** a family that the exchange never gives is offered but not ticked beforehand, also when it is the only
  one you asked for. Expect `access_denied` for it when the person leaves it unticked. Tell the person in your app that they
  must tick it.
- **A request ends with its device.** `device/token` answers `expired_token` for a request started with a Bearer link token
  once that device has no valid session left (signed out, revoked, expired), also when the person had approved it. Do not
  sign out while you wait for an approval. A request without a link token is not affected.
- **`clientName`** is shown to the person in quotes, as what your app calls itself. Control, invisible and direction
  characters are removed; send a plain name of at most 100 characters.
- A client written for 2.9–2.12 hides the module on any `refused` value, which stays a safe answer to the new one. Treat a
  value you do not know the same way.

## Changes in 2.12 (desktop update credential)

Additive. Off by default: a host turns it on with `client_api.update_credential.enabled: true`. Off, nothing is issued,
`POST updates/desktop/credential/revoke` answers `404 {error: "not_found"}`, and a `ttu_` value is `401` everywhere. A 2.11
client changes nothing (it ignores the new key).

A desktop app must keep updating itself while it is signed out. Instead of a public updater, each desktop device holds
an **update credential**: a secret that opens the host's desktop updater route and nothing else.

### Issuance and rotation

- A desktop sign-in returns it **once**, next to the session token: `POST login` with `clientType: "desktop"`, and `POST
  device/token` when the token fetched is a desktop's `time` token. Other client types and families get none.

```json
{"token": "…", "expiresAt": "…", "scopes": ["…"], "scopeFamily": "time",
 "update_credential": "ttu_<43 base64url characters>", "update_credential_expires_at": "2027-06-17T10:00:00+00:00"}
```

- Host-owned desktop sign-in routes (the host's own code + PKCE exchange or in-app sign-in form) return it too when the
  host calls the issuer (see Host wiring); send `update_credential` in their request body as well.
- An answer **without** `update_credential` (feature off, another client type, another family, a session revoked while
  the sign-in ran) revoked nothing: keep the credential you hold. `POST device/exchange` answers never carry it: the
  exchange is not a sign-in, and rotating there would race the credential the device just stored from its sign-in.

- Format: `ttu_` followed by 43 base64url characters (32 random bytes), 47 characters in all; treat it as opaque. Only its
  SHA-256 is stored, like every client token. Lifetime: `client_api.update_credential.ttl` from issue (default 180 days);
  it does not slide.
- **Every sign-in rotates it.** Send the credential you hold in the sign-in body (`"update_credential": "ttu_…"` next to
  `username` / `password`, or next to `deviceCode`): it is revoked when it is the same person's (whatever device of that
  person it was issued to: a person may rotate another of their own devices' credentials this way). The device's previous
  credential (same device key: a device-flow sign-in linked with `Authorization: Bearer` on `device/code`) is revoked too.
  Keep the new one, forget the old one. **Always present the one you hold**: a person holds at most
  `client_api.update_credential.max_per_user` (default 5) and a sign-in beyond it evicts their oldest (which then answers
  `401`; forget it).
- No credential is issued for a session revoked while the sign-in ran, nor when the issue hits a storage conflict (the
  sign-in still answers its token, without the field: keep the one you hold).

### Use: the updater route only

- Send it as `Authorization: Bearer ttu_…` on the host's desktop updater route (for example `GET
  /api/time-track/updates/desktop/{target}/{arch}/{current_version}`, with the route's own query such as
  `?bundle_type=`). The host answers as it does for a signed-in app (same `200` / `204` bodies): the update answer does
  not depend on who asks, so a minimum-supported-version policy is the client's choice when signed out.
- **Every other route answers `401 invalid_token`** to it (time API, family APIs, `me/capabilities`, `device/code`,
  `device/exchange`); `POST logout` answers `204` and revokes nothing. Never send it anywhere else.
- A signed-in app may keep using its session token on the updater route (any family, as before).
- Errors on the updater route: `401 invalid_token` (`WWW-Authenticate: Bearer error="invalid_token"`): unknown,
  expired, revoked (also evicted beyond `max_per_user`), a refused account or refused by the host's
  `UpdateCredentialStateInterface` → **forget the credential** and wait for the next
  sign-in; `429 rate_limited` with `Retry-After` (seconds): more than `rate_limit.per_credential` checks of the credential
  (default 30) or `rate_limit.per_ip` checks with update credentials from the IP (IPv6: the /64; default 600) per
  `rate_limit.window_seconds` (default 3600), or the client API's per-IP limit → retry after `Retry-After` (always
  delta-seconds, an integer; never an HTTP date), keep the credential. No `403` for an update credential (no scope, context or module check).

### POST updates/desktop/credential/revoke

```http
POST /api/time-track/updates/desktop/credential/revoke
Authorization: Bearer ttu_…
```

No body. Also routed as `/api/time-track/v1/updates/desktop/credential/revoke`.

The app revokes its own credential (the person removed the account from the app, or the app is uninstalled). Always
`204` (also for an unknown, expired or already revoked value, a session token or no header: nothing is revealed); `404`
with the feature off; `429` with the per-IP limit of the client API.

### Revocation and the device list

- **Sign-out** (`POST logout`) ends the session token only; the update credential survives, with the device token
  exchange on too.
- It ends with **the device**: the host revokes the device's `time` session (`ClientTokenRevoker::revokeById()` /
  `revokeSession()`) or the credential behind it (`revokeByCredential()`); with **every session of the person**
  (`revokeAllForUser()`); with **the account** (a disabled, locked or expired account is refused on use and, with
  `client_api.user_checker.revoke_tokens`, deleted; a deleted user's rows are deleted by the foreign key); and **on its
  own**.
- It does not follow the state of the sign-in's host credential: `ClientCredentialStateInterface` is never asked for it,
  and it never counts as a token using that credential (the device cascade's orphan check runs as if it did not exist).
  It does share the session's credential id: a host that calls `revokeByCredential()` on the time credential ends it too,
  so hosts should **not** do that at sign-out.
  The host may refuse it on any request through `UpdateCredentialStateInterface` (see Host wiring).
- The device list (`ConnectedClientDevicesQueryInterface::devicesOf()`) shows it as the `desktop_update` family of the
  device (its session: `createdAt`, `lastUsedAt`, `expiresAt`, never the secret); a signed-out device is listed by it
  alone. Revoking that session id (`revokeById()`) ends it.
- Audit: `token_issued` and `token_revoked` with family `desktop_update` (reasons `update_credential_rotated`,
  `update_credential_self`, `device_revoked`), ids only.

### Host wiring (2.12)

```php
public function __invoke(Request $request): Response
{
    $access = $this->guard->authenticateUpdater($request); // Nowo\TimeTrackBundle\Client\ClientApiGuard
    if ($access instanceof Response) {
        return $access; // 401 / 429 (and the 403 of authenticateAnyFamily() for a session token)
    }
    // $access->via: 'session' | 'update_credential'; $access->clientType. No user: the same answer for everyone.
    return $this->updates->answer(/* target, arch, current version */);
}
```

Host-owned desktop sign-in routes (they issue the desktop's `time` session token through the bundle) must add the
credential to their answer:

```php
$time   = $this->auth->issueToken($user, ClientType::Desktop, $credentialId); // Nowo\TimeTrackBundle\Service\ClientAuthService
$issued = $this->updateCredentials->issueForSession( // Nowo\TimeTrackBundle\Client\DesktopUpdateCredentialIssuerInterface
    $time['token'],
    is_string($body['update_credential'] ?? null) ? $body['update_credential'] : null, // the one the client holds
    $request->getClientIp(),
);
$payload = ['families' => $families];
$payload = $issued?->addTo($payload) ?? $payload; // + update_credential, update_credential_expires_at
```

Same rotation (the device's previous one and the presented one), `max_per_user` eviction and lock order as the bundle's
`POST login` / `POST device/token`. Null: the feature is off, the token is not a desktop `time` session, the user
checker refuses the account, or the issue failed on a storage conflict (logged; answer without the fields). Pass only
the plain token this sign-in just issued, and call it after your own transaction committed (inside an open transaction
a storage failure is rethrown, so your rollback is not hidden).

Optional host check: `client_api.update_credential.state`, a service implementing
`Nowo\TimeTrackBundle\Client\UpdateCredentialStateInterface::isActive(ClientSessionView $credential): bool`, asked on
every updater request with an update credential, after the user checker (the row without its hash: `id`, `ownerId`,
`credentialId`, `deviceKey`, `clientName`, `createdAt`, `lastUsedAt`, `expiresAt`). `false` → `401 invalid_token`.
Typically "the user is active and the device was not removed". Stateless (worker mode); never log its argument.
Default: allowed. A host that disables people or revokes access only through `ClientCredentialStateInterface` must
implement it, or call `revokeByCredential()` / `revokeAllForUser()`, otherwise update credentials keep working up to
their ttl. A minimal implementation reuses the people check of your credential state (the class and the lookup are
yours):

```php
use Nowo\TimeTrackBundle\Client\UpdateCredentialStateInterface;
use Nowo\TimeTrackBundle\Query\ClientSessionView;

final readonly class HostUpdateCredentialState implements UpdateCredentialStateInterface
{
    public function __construct(private HostPeople $people) // your own read of the person's state
    {
    }

    public function isActive(ClientSessionView $credential): bool
    {
        // The same rule your ClientCredentialStateInterface applies to people (disabled, left the account, ...).
        return $this->people->isActive($credential->ownerId);
    }
}
```

`revokeByCredential()` of the sign-in's credential always ends the update credential too (it shares that credential
id). A host that drops a per-device credential when the device **signs out** should drop it in its own store, not
through `revokeByCredential()`, or the update credential will not survive the sign-out.

Options: [CONFIGURATION](CONFIGURATION.md#client-api-19) (`client_api.update_credential.*`). Threat model:
[SECURITY](SECURITY.md#desktop-update-credential-212).

## Changes in 2.9 (device token exchange)

Additive (CLIENTS request 2026-12-02, the desktop client). Off by default: a host turns it on with
`client_api.device_flow.exchange.enabled: true` (device flow on). Off, `POST device/exchange` answers
`404 {error: "not_found"}` and nothing else changes. A 2.8 client changes nothing.

### POST device/exchange

A device signed in to time tracking (a `time` token of an allowed client type, `desktop` by default) gets the tokens of
other scope families (for example `chat`, `tasks`) without a second approval page.

```http
POST /api/time-track/v1/device/exchange
Authorization: Bearer <time token>
Content-Type: application/json

{"families": ["chat", {"family": "tasks", "scopes": ["task-board:read", "task-board:write"]}]}
```

- `families`: a list of 1 to 16 entries, each a family key or `{family, scopes?}`; a family at most once. Without
  `scopes` the family gets **every** scope it registers (a family has no narrower default); with `scopes`, the scopes the
  family does not register are dropped.
- For each family the person may be granted **now** (the approval page's rules: the family and its scopes registered,
  the host's capabilities provider asked with `ANY_CONTEXT`), the host mints a new credential
  (`ClientFamilyCredentialMinterInterface::mintForFamily()`, the time token's device key, client type and name) and the
  bundle a new token with the same sliding-expiry policy as every client token (`clients.session_*`).
- Every other family is listed as refused; **a refused family is never an error for the whole call**:
  - `unknown_family`: not registered, `time` (never exchanged), or none of the asked scopes is the family's;
  - `feature_off`: switched off where the person works (only when the host's provider also implements
    `ClientCapabilityRefusalReasonInterface` and says so);
  - `not_allowed`: anything else the provider refuses (role, permission, membership; a failing provider too);
  - `approval_required` (2.13): the person may use it, but only by approving this device
    ([Changes in 2.13](#changes-in-213-families-that-need-an-approval)); since 2.15.0 also when the device has used up
    the family's own session windows.

`200`, `Cache-Control: no-store, private`, one answer per asked family, in the order asked:

```json
{"families": [
  {"family": "chat", "accessToken": "…", "expiresAt": "2026-12-09T10:00:00+00:00", "scopes": ["chat:read", "chat:write"]},
  {"family": "tasks", "refused": "feature_off"}
]}
```

| Status | `error` | When |
| --- | --- | --- |
| 400 | `invalid_request` | `families` missing or not a list of 1–16 keys / `{family, scopes?}`, a family twice, `scopes` not a list |
| 401 | `invalid_token` | no, unknown, expired or revoked token, a refused account or inactive credential (as on every route); also a token revoked or expired while the exchange waited for its row |
| 403 | `insufficient_scope` | a token of another family (only a `time` token exchanges) |
| 403 | `exchange_forbidden` | the token's client type is not in `client_api.device_flow.exchange.client_types` (default `[desktop]`) |
| 403 | `module_forbidden` | the person may no longer use time tracking (as on every time route) |
| 404 | `not_found` | the exchange is off (fall back to the approval page) |
| 409 | `exchange_in_progress` | another exchange of the same token ran within `replay_window_seconds` (default 5); `Retry-After` |
| 429 | `rate_limited` | more than `rate_limit` exchanges (default 10) of the token per `rate_limit_window_seconds` (default 3600), or the per-token / per-IP limit of every route; `Retry-After` |

A 400 costs nothing (no replay window, no rate-limit hit); only a malformed body is a 400. A storage conflict answers
`409 {code: "CONFLICT_001"}` with `Retry-After` and nothing minted; any other server failure (a host error included) is
a `5xx` with nothing minted — retry after the replay window. A minted token never expires after the time token it was
exchanged for (`expiresAt` ≤ the time token's expiry).

### Rotation, sign-out and revocation

- **Every exchange rotates** (agreed with CLIENTS 2026-12-02): the device's previous token of each family it mints is
  deleted (audited `token_revoked`, reason `exchange_rotated`) and, when no token uses its credential any more, the host
  is asked to revoke that credential (`OrphanedCredentialRevokerInterface`, best effort). Tokens stay hashed only; the
  server never keeps a copy it could answer again, so a repeated call never returns the same tokens. A family not asked
  again is left alone.
- **Replay guard:** a second exchange of the same token within `replay_window_seconds` answers `409
  exchange_in_progress` and mints nothing (the first one's tokens are the valid ones). The claim is taken under the time
  token's row lock: two parallel calls never both mint.
- **Sign-out:** with the exchange on, `POST logout` with the device's `time` token ends **every** session of the device
  (the tokens of every family, minted by the exchange or the device flow), audited `token_revoked` with reason
  `device_logout` and the device key; their credentials are revoked as above. Another device of the person is left
  alone. A family token presented to the time `logout` is still left alone (2.2 rule).
- **Revocation:** `ClientTokenRevoker::revokeById()` / `revokeSession()` of a device's `time` session, and
  `revokeByCredential()` of the credential behind it (a deleted app password), end its other sessions too (reason
  `device_revoked`) together with the time session. Revoking a family session ends that session only.
- **Racing an exchange:** the sign-out and the revocations lock the time token's row first, as the exchange does: one
  that arrives while an exchange runs waits for it and ends the tokens it minted; an exchange that arrives after them
  answers `401`. No token of the device survives its sign-out.
- **Audit (ids only):** one `token_issued` per minted token (reason `device_exchange`, the family, the credential id
  and, new in 2.9, `deviceKey` on `ClientApiEvent`), one `device_denied` per refused family (the refusal reason). Never a
  token, a scope label or a name.

### Client checklist (2.9)

- Call it after sign-in and when the app gains focus with a family missing; **single-flight** it and keep the last
  `200` (a second call within the window is `409`: keep what you have, retry after `Retry-After` only if you lost it).
- On `404`, fall back to the device flow approval page (`device/code` with `families`) once.
- Store each family's `accessToken` with its `expiresAt`; replace the family's previous token (it was revoked).
- `401` → sign in again. `refused` → hide that module (`feature_off`: "switched off by your organisation";
  `approval_required`, 2.13: offer the approval in the browser).

## Changes in 2.8 (timesheets in the request's context, host balance, contract §10.2)

Additive (host application spec 273, D-20261201-24 / -25). A 2.7 client changes nothing; every new key may be ignored.

- **Period kind per scope (TT-1).** `GET timesheets` `period.kind` and `GET me.timesheet` (new key `periodKind`) are the
  kind in force in the scope on the period's start (`week` or `month`); a host may change it from a given date. `period=`
  accepts both key shapes (`2026-W45`, `2026-11`); a key of the kind not in force on its start, or one before the
  scope's first period, answers 404. Before a scope's first period `GET me.timesheet` is null.
- **Withdraw reason (TT-2).** `GET timesheets` adds `withdrawReason: "none" | "optional" | "required"` (the host's
  `timesheets.withdraw_reason`). `POST timesheets/{periodKey}/withdraw` takes `{scope?, reason?}`: a reason of 10–1000
  characters (control characters become spaces, edges are trimmed); 422 `{error: "reason_required"}` when one is required
  and missing, or when one is given out of range; 400 `invalid_request` for a reason that is not a string. With `none`
  a reason is ignored (never stored). The reason is the `comment` of the `withdrawn` event.
- **Timesheets follow the request's context (TT-3).** With a context policy (`client_api.context.policy`) and a host
  scope policy that maps contexts to scopes (`TimesheetContextScopeInterface`), `GET timesheets`, `submit`, `withdraw`
  and `GET me.timesheet` / `features.timesheets` use the scope of the request's context (the context header, else the
  user's default context, the first of `GET me.contexts`), never the user's first scope. A `?scope=` / body `scope` that
  is not that scope answers 404; a context the host maps to no scope answers 404 (and `features.timesheets: false`).
  Without both, the 2.7 rule stays (`?scope=` or the user's first scope).
- **Host balance (TT-4).** With `client_api.balance_provider`, `GET balance` and `GET me.features.balance` come from the
  host's register in the request's context (`''` without a context policy); `?scope=` is ignored; the default range is the
  current ISO week; `from`/`to` must be dates in 2000–2099, `from` ≤ `to`, at most 92 days (400 otherwise, also for a
  range the host refuses); 404 when the host has no balance for the user in that context or no report. The body is the
  2.7 report with `scope: null`, `context: "<key>"`, and **`balanceSeconds: null` = the host shows no running balance**
  (show the period totals only); `ledger` may be `[]` and `overtime` `{}`/`[]` (no annual counter). A host source that
  fails to say whether a balance exists counts as none (`features.balance: false`, `GET balance` 404).
- **The bundle's balance in the context.** Without `balance_provider`, but with a context policy and a scope policy that
  maps contexts, `GET balance` uses the context's scope like `features.balance` (a `?scope=` that is not it: 404).
- **Preflight of `POST entries`.** Checked: `nowo_time_track_api_entries_create` stays `POST` only; its `OPTIONS` is
  answered (204) by `GET entries` (`nowo_time_track_api_entries`, `GET|OPTIONS`, same path), because no two routes
  may share a method and path (audit SO P4). A host whose browser client creates entries routes both.

## Changes in 2.7 (sliding sessions and several families)

Additive (the desktop client request, Q-BD-6 option B). A 2.6 client changes nothing.

### Sliding session expiry

- **Off by default:** a host turns it on with `clients.session_sliding: true` (the host application does). Off, nothing changes: a
  token expires `clients.token_ttl` after sign-in.
- On: a token's `expiresAt` (as answered by `login` / `device/token`) is its **initial** expiry (`token_ttl`, at most
  `session_absolute_ttl`). A request that passes every check (account, credential, rate limit, family, scope, context,
  module) and refreshes the token's last use (at most every 5 minutes) also moves the expiry to
  `min(now + clients.session_idle_ttl, issued + clients.session_absolute_ttl)` (defaults 30 days / 90 days). A token
  used at least once per idle window stays valid until the absolute cap, then the client signs in again.
- Never for a token that expired, was revoked, whose account is disabled or whose credential is inactive (those answer
  `401 invalid_token` as before), nor for a refused request. Clients should treat `401 invalid_token` as "sign in
  again", whatever expiry they saw.

### Several families in one approval

`POST device/code`:

```json
{
  "clientType": "desktop",
  "clientName": "Desktop client",
  "families": [
    {"family": "time", "scopes": ["timer:read", "timer:write"]},
    {"family": "chat", "scopes": ["chat:read", "chat:write"]}
  ]
}
```

- `families`: 1–16 entries, each family once. `scopes` may be omitted for `time` only (its default scopes). Do not send
  `family` / `scopes` with it (`400 invalid_request`).
- Unknown families, unknown scopes and families left without scopes are **dropped** (a newer client against an older
  host still connects what the host knows). With a Bearer link token (see 2.2), the families its owner may not be
  granted are dropped too. Nothing left (or a malformed entry): `400 invalid_scope`.
- The answer adds `families` (always; one entry for a request without `families`): the families offered, in the order
  asked. `scopeFamily` is the first one.

```json
{
  "deviceCode": "…", "userCode": "BCDF-GHJK", "expiresIn": 600, "interval": 5,
  "scopeFamily": "time",
  "families": [{"family": "time", "scopes": ["timer:read", "timer:write"]}, {"family": "chat", "scopes": ["chat:read", "chat:write"]}],
  "verificationUri": "https://…", "verificationUriComplete": "https://…?code=BCDF-GHJK"
}
```

The approval page shows one checkbox per offered family the person may use (the host's capabilities provider decides),
all ticked (since 2.13 not those the token exchange never gives, which have a box also when requested alone); only the
ticked ones are approved. Nothing ticked, or Deny, denies every family.

`POST device/token {deviceCode, scopeFamily?}` — `scopeFamily` defaults to the request's first family:

| Answer | When |
|--------|------|
| `400 authorization_pending` / `slow_down` | not decided yet (one polling interval for the whole request) |
| `200 {token, expiresAt, scopes, scopeFamily}` | the family was ticked: once per family, each a separate revocable credential under one device |
| `400 expired_token` | unknown or expired code, that family's token was already fetched (no replay) or, since 2.13, the device that linked the request has no valid session left |
| `400 access_denied` | that family was not ticked, was never offered, the whole request was denied, or it was refused at exchange (account disabled, module lost, family unregistered) — for that family only |

Suggested flow: poll the first family until it answers; then fetch each other offered family once. A scope upgrade
(more families or scopes later) is a new `device/code` with the device's Bearer token and `families`: same flow, same
device row.

## Changes in 2.5.1 (notification preview maximums)

Additive (host application spec 267 C-1). `GET me/capabilities` ([2.4](#get-mecapabilities)) gains a `notifications` object when
the host sets `client_api.capabilities.notifications_provider` (a `ClientNotificationCapabilitiesProviderInterface`).
Every other field is unchanged; without a provider the response has no `notifications` key (2.5.0 shape).

```json
{"userId": "42", "scopeFamily": "chat", "scopes": ["chat:read"], "context": "org:7f9c…",
 "modules": {"time": true, "chat": true, "tasks": true},
 "grantableScopes": {"time": ["time:read"], "chat": ["chat:read"], "tasks": ["task-board:read"]},
 "notifications": {"chatPreviewMax": "sender", "tasksPreviewMax": "sender"}}
```

- `notifications.chatPreviewMax` / `notifications.tasksPreviewMax`: `"none"` | `"sender"` | `"text"` (ordered
  `none` < `sender` < `text`) — the most a notification preview of that module may show for the person **in the
  context of this request** (the response's `context`). `"text"` = no maximum.
- A key is **absent when its module is not usable** (`modules.chat` / `modules.tasks` false); `notifications` is then
  `{}` when neither is usable. A client that does not read `notifications` (or gets a response without it) keeps
  working: treat an absent `tasksPreviewMax` as `"none"` and an absent `chatPreviewMax` as the device's own choice.
- Resolved on every request, never cached by the bundle (send the context header and refresh after a context switch).
- Informative only (grey out the levels the person cannot pick): the preview endpoints of each module clamp to the
  same maximum on the server.
- A host answer that is missing a usable module, an unknown value or a provider failure is reported as `"none"` (fail
  closed).

JSON Schema: [`schemas/capabilities.v1.json`](schemas/capabilities.v1.json) (`notifications` optional).

## Changes in 2.5 (correct, void and history)

Additive (no new path segment; new routes and entry fields; old clients ignore them). Request UXA-20: the client API
**never deletes tracked time**. A desktop client corrects its own entries and voids the ones it discards (a voided entry
is kept, listed and exported with its state, and counts in no total; it can be unvoided). Every correction, void and
unvoid is marked on the entry and stored as an immutable revision, readable by whoever may see the entry.

Discard of a too-short timer entry: `POST timer/stop` (the answer carries `entry.id`), then
`POST entries/{entry.id}/void` with an optional `reason`.

### Entry fields (2.5)

Every entry object (`GET entries`, `GET export` JSON, the `entry` of `timer/stop`, `timer/switch`, `POST entries`,
`PATCH entries/{id}`, `void`, `unvoid`) has these keys, always present:

| Key | Type | Meaning |
| --- | --- | --- |
| `voided` | bool | the entry is voided: listed, counts in no total |
| `voidedAt` | RFC 3339 or null | when it was voided |
| `voidReason` | string or null | the reason given when it was voided |
| `corrected` | bool | the entry was corrected at least once |
| `correctedAt` | RFC 3339 or null | when it was last corrected |
| `correctionCount` | int | how many corrections it had |
| `version` | string (64 hex) | the optimistic-concurrency version to pass to a correction (on the entries of `GET entries`, the stop / switch / write answers; not on `GET export`) |

The CSV export appends `voided`, `voided_at`, `void_reason`, `corrected`, `correction_count`, `corrected_at`.

### PATCH entries/{id}: correction (2.5)

Scope **`entries:write`**. A body without `billable` is a correction of one of the caller's own live entries (a body with
`billable` alone keeps the 1.21 behaviour). Not tied to `manual_entries.enabled`; a host turns it off with
`client_api.corrections.enabled: false` (the correction answers `404`). The host's `edit` access check applies, as for
`billable` and `void`.

```json
{"version": "<entry.version>", "startedAt": "2026-11-29T09:00:00+01:00", "endedAt": "2026-11-29T09:20:00+01:00", "note": "Review", "description": null, "reason": "forgot to stop"}
```

All keys but `version` are optional: `startedAt`, `endedAt` (RFC 3339; the duration becomes the new span), `note`,
`description` (plain text, at most 500 characters; null or blank clears it), `subject` / `activityTypeKey` (as in
[2.1](#changes-in-21-subjects-and-activity-types-spec-256)), `reason` (see below). Any other key is `400`.

| Answer | When |
| --- | --- |
| `200 {"entry": {...}}` | corrected (`corrected: true`, `correctionCount` + 1, a new `version`), or nothing changed (same entry, no revision) |
| `400 invalid_request` | another key, no or malformed `version`, a time that is not RFC 3339, a note or description over 500 characters, a reason over 255 |
| `403 insufficient_scope` / `module_forbidden` | the usual guard |
| `403 forbidden` | the host's `edit` access check refused it |
| `404 not_found` | no such entry, another user's (they look alike), the id of the running timer, or corrections are off (`client_api.corrections.enabled: false`) |
| `409 conflict` | the entry changed since you read `version`: read it again |
| `409 voided` | the entry is voided: unvoid it first |
| `409 read_only` | an imported entry |
| `409 overlap` | the new span overlaps another counting entry or the running timer |
| `409 period_locked` (+ `lockedThrough`) / `period_submitted` | the old or the new start is in a locked, approved or submitted period: a correction never re-opens an approval |
| `422 invalid_range`, `entry_too_long`, `entry_in_future`, `entry_too_old`, `invalid_duration`, `metadata_too_large` | the new values (`entry_too_old`: a changed start older than the host's correction window, by default `manual_entries.max_age_days`, or — since 2.6.0 — any change of the times, duration, subject or activity type of an entry that is itself older than that window; a note or description fix is never refused for its age; since 2.6.0 the host may set its own window) |
| `409 unavailable` + `code: CONFLICT_001` + `Retry-After` | a lock wait: nothing was written, retry |
| `429 rate_limited` + `Retry-After` | more than 120 `PATCH` calls per hour per token (billable and corrections share it) |

### POST entries/{id}/void and unvoid

Scope **`entries:write`**. Body `{}` or `{"reason": "..."}`. Own live entries only. One budget for both routes: 120 per
hour per token.

| Answer | When |
| --- | --- |
| `200 {"entry": {...}}` | voided (`voided: true`) / unvoided (`voided: false`) |
| `400 invalid_request` | another key, or a reason that is not a string or is over 255 characters |
| `403 insufficient_scope` / `module_forbidden` | the usual guard |
| `403 forbidden` | the host's `edit` access check refused it |
| `404 not_found` | no such entry, or another user's (they look alike) |
| `409 timer_running` | the id is the caller's **running timer**: stop it first, then void the entry the stop returned |
| `409 already_voided` / `not_voided` | void of a voided entry / unvoid of a counting one |
| `409 overlap` | unvoid only: the entry would overlap another counting entry or the running timer |
| `409 read_only` | an imported entry |
| `409 period_locked` (+ `lockedThrough`) / `period_submitted` | the entry's period is locked, approved or submitted |
| `409 unavailable` + `code: CONFLICT_001` + `Retry-After` | a lock wait: nothing was written, retry |
| `429 rate_limited` + `Retry-After` | over the budget |

Every answer carries `Cache-Control: no-store, private`. The host gets `TimeEntryVoidedEvent` / `TimeEntryUnvoidedEvent`;
with activity monitoring the evidence of a voided entry's span is discarded, and no new evidence is accepted for it.

### GET entries/{id}/revisions

Scope **`entries:read`**. The history of one of the token user's **own** entries, oldest first (another user's entry is
`404`, whatever the host grants; the web history page serves managers and approvers):

```json
{"revisions": [
  {"seq": 1, "kind": "corrected", "changes": {"endedAt": {"from": "2026-11-29T08:20:30Z", "to": "2026-11-29T08:20:00Z"}}, "actorId": "42", "actorErased": false, "channel": "desktop", "reason": "forgot to stop", "correlationId": null, "occurredAt": "2026-11-29T09:31:02+00:00"},
  {"seq": 2, "kind": "voided", "changes": {"voided": {"from": false, "to": true}}, "actorId": "42", "actorErased": false, "channel": "desktop", "reason": "discarded: shorter than 60 s", "correlationId": null, "occurredAt": "2026-11-29T09:32:10+00:00"}
]}
```

`kind`: `corrected`, `voided`, `unvoided`. `changes` lists only the fields that changed: `startedAt`, `endedAt` (UTC),
`durationSeconds`, `note`, `description` (a text over 500 characters is given as `{"length": N}`; after a personal-data
erasure or an anonymisation of the entry, `{"erased": true}`, and `reason` is null), `subject`
(`type:id`), `activityTypeKey`, `taskId`, `voided`. `channel`: `desktop` or `extension` (a token of that client type),
`api` (any other client), `web`, `mcp`, `cli` (host paths), `system`. `actorId` is null and `actorErased` true once the
actor's personal data was erased. `404 not_found` for an unknown entry or one the user may not see.

### Voided entries and sums (2.5)

`GET entries` and `GET export` list voided entries (`voided: true`) so a client can show them. **A client that adds up
entries itself (a "today" total, a week view) must skip `voided` entries**; the server's own totals (timesheets, balance,
task effort) already leave them out. Hosts summing the read port's `list()` / `TimeEntryRecord`, or keeping running
totals from `TimerStopEvent` / `TimeEntryCreatedEvent`, must honour `isVoided()` / `TimeEntryVoidedEvent` /
`TimeEntryUnvoidedEvent` the same way.

### Answers to client questions (2.5)

1. **A token without `entries:write`** gets, on `void`, `unvoid` and a correction `PATCH`, before the body is read:
   `403` with `{"error": "insufficient_scope", "message": "The token lacks the \"entries:write\" scope."}` and
   `WWW-Authenticate: Bearer error="insufficient_scope", scope="entries:write"`. `GET entries/{id}/revisions` needs
   `entries:read` the same way. Ask the user to approve the device again with the scope.
2. **`reason`**: optional, a JSON string or null. It is cleaned like a note (bidirectional controls, zero-width spaces
   and byte-order marks removed; each run of control characters, CR / LF / tab included, becomes one space; leading and
   trailing white space trimmed); at most **255 characters after cleaning** (else `400 invalid_request`); blank = none.
   It is stored on the revision (and, for a void, as `voidReason` on the entry) and shown to everyone who may see the
   entry's history: the owner, managers and approvers with access (on the web page), admins, and the host's audit log
   through the events. A personal-data erasure or an anonymisation of the entry clears it.
   A fixed text such as `discarded: shorter than 30 s` is fine; keep personal data out of it.
3. **`POST timer/stop` always returns an entry with an id** when it answers `200`: there is no minimum duration and no
   rounding (the duration is the span in seconds, 0 included). The only answers without an entry are `404
   no_active_timer` (no timer running, or a concurrent stop from another device won) and the usual errors; then there is
   nothing to void.

## Changes in 2.4 (capabilities, host application spec 262)

Additive (host application spec 262 block B: the desktop shows only the modules the person can use on the web). One **module** is
one scope family: `time`, and the host's families (the host application: `chat`, `tasks`). Nothing changes for a v0.5 client until
the host sets `client_api.capabilities.provider`.

### GET me/capabilities

```http
GET /api/time-track/v1/me/capabilities
Authorization: Bearer <token of any registered family>
X-App-Context: org:<uuid>            (optional; the host's context header)
```

```json
{"userId": "42", "scopeFamily": "chat", "scopes": ["chat:read", "chat:write"], "context": "org:7f9c…",
 "modules": {"time": false, "chat": true, "tasks": true},
 "grantableScopes": {"chat": ["chat:read", "chat:write"], "tasks": ["task-board:read", "task-board:write"]}}
```

- **Any family's token** (time, chat, tasks, …) of the person; also the unversioned `/api/time-track/me/capabilities`.
  The token's own module may be `false`: this route never answers `module_forbidden`.
- `scopeFamily` / `scopes`: the calling token's family and granted scopes. `context`: the context the modules were
  evaluated in — the one the request named, or without a header the host's default context (the first of the context
  policy's list, which the host must make the context it serves a header-less request in); null without a context
  policy. With several families the header is checked against the context policy for each family; a context a family
  refuses makes that module `false`.
- `modules`: `time`, `chat` and `tasks` are **always present** (false while the host has not registered the family),
  plus any other registered family. `true` = the person may use it now in this context.
- `grantableScopes`: for each usable family, the scope values a device may ask for in the device flow (an object, `{}`
  when none). The `time` list includes the explicit-grant scopes (`monitoring:write` only through the device flow).
- `Cache-Control: no-store, private`; with a context policy, `Vary: <context header>`.
- Errors: `401 invalid_token`, `403 context_forbidden`, `400 context_required`, `403 insufficient_scope` (a token of a
  family that is no longer registered), `429 rate_limited`.
- Without a provider: every registered family is `true` (2.3 behaviour).

JSON Schema: [`schemas/capabilities.v1.json`](schemas/capabilities.v1.json).

### 403 semantics: module revoked vs signed out

| Answer | Meaning | Client |
|---|---|---|
| `401 invalid_token` (+ `WWW-Authenticate: Bearer error="invalid_token"`) | The token is dead (expired, revoked, account or credential inactive) | Sign that family out; pair again |
| `403 module_forbidden` `{"error", "message", "module": "<family>"}` | The person may no longer use the module (now, in this context). The token stays valid | Refresh `GET me/capabilities`, hide the module and its cached data; do **not** sign out. The token works again if the permission comes back |
| `403 insufficient_scope` (+ `WWW-Authenticate: … scope="…"`) | The token lacks the route's scope, or is of another family | Refresh the capabilities; pair the family again with the scopes it needs |
| `403 context_forbidden` | The context header names a context the person may not use | Refresh `me.contexts` (or the family's) and pick another |
| `403 task_forbidden`, `subject_forbidden`, … | One resource, not the module | Show the error; the module stays |

`module_forbidden` is answered by every route of the time API (also `GET me`) and by every family API that
authenticates through `ClientFamilyTokenAuthenticator` (`ClientFamilyAuthentication::status()` 403, `body()` gives
`module`). A family API with its own guard should answer the same shape (the host application: ChatKit, TaskBoard).

### Grants

- **Device flow**: the host is asked before a family is granted. A refused family is not shown on the approval page
  (the default page says the account cannot use it and denies the request: `device/token` answers `access_denied`);
  the approval and the exchange check again. Start a device flow only for a module that `me/capabilities` reports
  `true` (when the device already holds a token).
- **`POST login`** (app passwords, `time` family): `403 module_forbidden` (`module: time`) when the person may not use
  time tracking; a wrong password still answers `401 invalid_credentials`.
- **Every request** of a family token is checked again (`403 module_forbidden`), in the context the request runs in:
  the one it names, or without a header the host's default context (never "any context"). A request without a header
  can therefore be refused while the same request naming another context is allowed. Scope rules inside a module stay
  the host's and the owning bundle's.

### What the host provider is asked (audit ZDB-L1)

| Call | `$context` passed to `ClientCapabilitiesProviderInterface::canUse()` | Meaning |
|---|---|---|
| Device approval (page and `approve()`), device exchange, `POST login`, `ClientAuthService::login()` | `ClientCapabilitiesProviderInterface::ANY_CONTEXT` (`''`) | May the person use the module in at least one context? |
| A client API request (time routes, `ClientFamilyTokenAuthenticator`), `GET me/capabilities` — with a context policy | The context the request named, or the policy's default (first of `contextsOf()`); no default (empty list or policy failure): refused without asking | May the person use it **in that context**? |
| The same, without a context policy | `null` | May the person use it? |

## Changes in 2.2 (scope families, contract v0.5)

Additive (the desktop client BD-2). A v0.4 client changes nothing: no `family` means `time`.

- `POST device/code` `{clientType, clientName, scopes?, family?}`:
  - `family`: a registered scope family (`time`, or a host family such as `chat`). Omitted: derived from `scopes`, else
    `time`. The scopes of a family other than `time` must be listed. Mixing families, an unknown family or scope, or a
    `family` that does not own the scopes: `400 invalid_scope`.
  - Optional `Authorization: Bearer <token>` of a token the device already holds (any family): the new token joins that
    device (same device key, one "connected app" row with one badge per family). Not valid: `401 invalid_token`.
  - The answer adds `scopeFamily`.
- `POST device/token` and `POST login` answers add `scopeFamily` (`login` is always `time`).
- Only a `time` token opens the routes of this API: a token of another family gets `403 insufficient_scope` on every
  route, `GET me` included. `POST logout` revokes a `time` token only (204 either way).
- Tenant context (only when the host sets `client_api.context.policy`): send the context header (the host application:
  `X-App-Context: personal` or `org:<uuid>`) on every request. A context you may not use (unknown, revoked, malformed)
  answers `403 context_forbidden`; with `client_api.context.required`, no header answers `400 context_required`.
  `GET me` then adds `contexts` (`[{key, label}]`, the default first) and `context` (the key this request named, or
  null). Without a policy the header is ignored and the keys are absent.
  The context is part of the `Idempotency-Key` check: the same key and body under another context answer the key
  mismatch error, never the other context's stored answer. Answers carry `Vary: <context header>`.
- A `device/code` linked with a Bearer token can only be approved by that token's owner; another user's approval
  denies the request (`device/token` answers `access_denied`). A request whose family is no longer registered is denied
  too.
- Other families' APIs (e.g. `/api/chat/v1`) are served by their own bundles; their token comes from this device flow
  with `family` set, and they answer the same error codes.

## Changes in 2.1 (subjects and activity types, spec 256)

Contract **v0.4**, additive, on the unversioned and the `/v1` paths. No new client scope: existing desktop and extension
tokens keep working. With no subject or activity type provider the host behaves as 2.0 (empty `features`, subjects
refused).

**Shapes.** A subject reference is `{"type": "customer", "id": "42"}` (`type` `^[a-z][a-z0-9_]{0,31}$`, `id` 1–64 bytes,
compared byte for byte). An activity type key matches `^[a-z0-9][a-z0-9_.-]{0,63}$`. Every entry and timer the API
returns has:

- `subject`: `{type, id, label, url}` when you may read it; `{type, hidden: true, label: "Subject not visible"}` (no
  `id`) when you may not; `null` without one. Labels are plain text; `url` follows the task URL rule.
- `activityType`: `{key, label}` or `null`.

**GET me** `features` gains `subjects` (`[{type, label, allowsTask}]`), `activityTypes` (bool), `requireAllocation`
(bool) and `requireActivityType` (bool).

| Endpoint | Scope | Change |
|---|---|---|
| `POST timer/start` | `timer:write` | `taskId`, `subject`, or both when the type `allowsTask`; neither only when the host allows unallocated time (otherwise `400 invalid_request`); `activityTypeKey?`; `scopeKey?` (time without a task; one of yours, default the current one) |
| `POST timer/switch` | `timer:write` | the same allocation body for the next timer, checked before anything stops |
| `POST timer/stop` | `timer:write` | optional `subject` (`null` clears it), `activityTypeKey`; `409 allocation_required` (or `activity_type_required`) with `{timer}` when the host requires an allocation the time lacks: nothing is written, the timer keeps running; stop again with the `endedAt` your dialog showed |
| `POST timer/allocate` (new) | `timer:write` | `{subject?, activityTypeKey?}` on the running timer (task or not; `subject: null` clears it); `200 {timer}`, `404 no_active_timer`; concurrent changes: last write wins |
| `POST timer/discard-idle` | `timer:write` | the `reassign` target may be a `subject` (with or without `taskId`) and an `activityTypeKey` |
| `POST entries` | `entries:write` | `taskId` or `subject` (or both), `activityTypeKey?`, `scopeKey?` for a subject alone; the `Idempotency-Key` body hash covers them |
| `GET subjects/search?type=&q=&limit=&scopeKey=` (new) | `tasks:read` | `{subjects: [{type, id, label, hint, url}]}`; `limit` 1–50 (default 20), `q` ≤ 100 characters; rate-limited per token (`429 rate_limited` with `Retry-After`); results are a hint, every write checks again |
| `GET activity-types?scopeKey=` (new) | `tasks:read` | `{scopeKey, activityTypes: [{key, label, group}]}` (active types of one of your scopes) |
| `GET entries`, `GET timer`, `GET export` | as before | `subject` and `activityType` (above); the CSV appends `subject_type`, `subject_id`, `subject_label`, `activity_type_key`, `activity_type_label` |

**Order of checks and errors.** Malformed values: `400 invalid_request` before the host is asked. With a task, task
access first (`403 task_forbidden`), then the subject: `403 subject_forbidden` (unknown type, unknown id or no access —
one answer), `422 allocation_conflict` (a subject next to a task whose type does not allow tasks),
`422 activity_type_unknown` / `activity_type_inactive` / `activity_type_required`, `409 allocation_required`. A
`scopeKey` that is not yours on `subjects/search` or `activity-types` is `400 invalid_request`.

**Audit.** A write that sets a subject records `subject_allocated` with the subject type as reason (never the id).

## Changes in 2.0

Only what 1.x announced; no route of the 1.9+ clients changes, and the installed-client aliases (unversioned paths) stay.

- `POST heartbeat` (and `/v1/heartbeat`) is gone (`404`); the 1.9+ clients never call it
  ([details](#post-heartbeat-removed-in-20)).
- `GET entries` ignores `userId`: the caller's own entries only.
- `GET me.monitoring` has no `windowTitles` key (always `false` since 1.41; read a missing key as `false`).
- CORS: exact origins only. `"*"` and "any extension origin" are refused when the container is built, and the Tauri
  webview origins (`tauri://localhost`, `http(s)://tauri.localhost`) are no longer allowed (the desktop app sends no
  `Origin` through the Tauri HTTP plugin).

## Changes in 1.41 (monitoring privacy decisions D4, D9, D11)

Contract §TT-MON v1.1, additive, on the unversioned and the `/v1` paths (no new route, no new scope). Owner decisions of
the 2026-11-24 TimeTrack Desktop monitoring study:

- **D4 — window titles and project names are never sent.** `GET me.monitoring.windowTitles` is always `false`
  (deprecated; **removed in 2.0**: the key is absent, read a missing key as `false`). No route accepts a title: `windowTitle`, `title` or `project` fields of an activity
  item and a top-level `windowTitles` are ignored (the bundle never stores, returns or logs them). Clients may read titles **locally**
  (in memory) for task suggestions only, and send `titles=0` in `X-TimeTrack-Capabilities`. The `app` `name` is the
  application's name (`Code`, `Excel`), never the window title or the file or project open in it.
- **D9 — team view.** `GET me.monitoring` gains `purpose` (`billing_evidence`, `project_costing`, `self_analytics`, or
  `null` when the organisation did not declare one) and `teamView`: `project_aggregates` (the default: managers see
  totals per project, never your slots) or `per_person` (only for billing evidence; every view of your detail is
  recorded and shown to you). Show both in the *What is collected now* panel. A change to `per_person` comes as a new
  `policyVersion` that requires an acknowledgement.
- **D11 — breaks and clock-out.** With the host's workday register (`GET me features.workday: true`), stop collecting
  while `GET workday` says `on_break`, `idle` (not clocked in) or `closed` (clocked out), even if the task timer keeps
  running. The server refuses what slips through with `422 monitoring_refused {reason: "on_break"}` at intent time and
  at the `PUT`, and drops activity items of such slots (`dropped`); a slot must lie inside the clocked work over its
  whole span. `workday_unknown`: the host cannot read the register for that day (buffered item of an earlier day on a
  host without register history). Delete buffered items refused with either reason; do not retry them.

```json
"monitoring": {
  …,
  "windowTitles": false,
  "purpose": "billing_evidence",
  "teamView": "per_person"
}
```

## Changes in 1.26 (activity monitoring, spec 199)

Additive, opt-in (contract §TT-MON, timetrack-next §24). **Off unless the host configures it** (`client_api.monitoring`)
**and** the organisation enables it with a recorded DPIA; the worker sees the notice first. Without it `GET me` is byte
for byte the 1.25 body (`features.monitoring: false`, no `monitoring` key) and every route below answers `404
not_found`.

What may be collected (v1): **screenshots** (one random instant per slot, blurred on the device unless the policy allows
full resolution), the frontmost **app** name and its seconds, and an **activity** level (0–100, from the idle seconds the
client already polls). Websites / domains are not part of 1.26 (they come with a later extension release). **Never**:
keystrokes, clipboard, webcam, microphone content, location, files, anything outside the worker's own running timer,
scores. Collection follows the timer: pausing or stopping the timer stops it; there is no separate pause switch.

All write routes need the scope **`monitoring:write`** (never a default; ask for it in the device flow when `GET me`
has a `monitoring` block; a password login — app password — never grants it, whatever the host authenticator returns). Every answer carries `Cache-Control: no-store, private`, `Pragma: no-cache`, `Vary:
Authorization` and `X-Content-Type-Options: nosniff`. Clients send `X-TimeTrack-Capabilities:
screenshots=1;apps=1;titles=0` on every request (the bundle does not read it; the host may; since 1.41 `titles` is
always `0`: titles are never sent).

### GET me: `monitoring`

Present, and `features.monitoring: true`, only when the host has a policy for this worker. No key = collect nothing.

```json
"features": {…, "monitoring": true},
"monitoring": {
  "enabled": true,
  "scope": "organization",
  "policyVersion": 7,
  "lockedUntilChecklist": false,
  "dpia": {"reference": "DPIA-2026-003", "recordedAt": "2026-11-20", "noticeUrl": "https://beacon.example/monitoring-notice/7"},
  "acknowledgement": {"required": true, "acknowledgedVersion": 6, "acknowledgedAt": "2026-11-18T09:12:00Z"},
  "kinds": ["screenshots", "apps", "activity"],
  "capture": {"screenshotsPer10Min": 1, "slotMinutes": 10, "reviewWindowMinutes": 10},
  "screenshots": {"enabled": true, "blur": "medium", "fullResolution": false, "maxLongSidePx": 1920},
  "excludedApps": ["vaultapp", "diaryapp"],
  "retentionDays": 30,
  "upload": {"maxBufferedScreenshots": 36, "maxBufferAgeHours": 24},
  "purpose": "project_costing",
  "teamView": "project_aggregates"
}
```

- `windowTitles`: always `false` in 1.41 (D4), removed in 2.0 (no key; window titles are never collected). `purpose` and `teamView`: since 1.41 (D9, see
  [above](#changes-in-141-monitoring-privacy-decisions-d4-d9-d11)).

- `capture.screenshotsPer10Min` is always `1` in 1.26 (`0` only without the `screenshots` kind): the server keeps one
  screenshot per worker and slot, and the rate limits are sized for it.
- `enabled` is always `false` while `lockedUntilChecklist` is true (the organisation is still completing its
  checklist): show "Monitoring is being prepared by your organisation; nothing is collected".
- `scope`: `organization` or `personal` (self-analytics, "only you can see this").
- `dpia` holds an id and a date only; `noticeUrl` is the https notice of this version on the same host.
- `acknowledgement.required`: the worker never acknowledged a version, or this version widens collection and is not the
  one they acknowledged last. Narrowing versions bump `policyVersion` with `required: false`.
- `blur`: `none` (only with `fullResolution: true`), `low`, `medium`, `high` (downscale to ≤ 1280 px, then Gaussian σ =
  6 / 10 / 16 px). `screenshots.enabled` is `kinds` containing `screenshots` while `enabled`.
- Refetch `GET me` every 5 minutes while monitoring applies, on wake, on `409 policy_changed` and on `422 kind_off`.

### POST monitoring/acknowledge

`POST /api/time-track/monitoring/acknowledge`, header `Idempotency-Key` (1–64 visible characters, required; 24 h
replay of the same body, `422 idempotency_mismatch` for another body). Show the notice **in the app** (fetched from
`noticeUrl`, rendered as sanitised text) before any collection, then:

```json
POST /api/time-track/monitoring/acknowledge
Idempotency-Key: 6f1c2a9e-ack-7
{"policyVersion": 7, "noticeSha256": "3b5d…(64 hex)", "shownAt": "2026-11-20T08:59:41Z"}
```

| Answer | When |
| --- | --- |
| `204` | stored as `(user, policyVersion, acknowledgedAt = server time, clientType, noticeSha256)`; acknowledging a version twice keeps the first record |
| `400 invalid_request {field}` | missing key, or `policyVersion` (integer ≥ 1), `noticeSha256` (64 hex) or `shownAt` (RFC 3339) invalid |
| `409 policy_changed {policyVersion}` | not the current version (`policyVersion: null` when no policy applies any more): refetch `GET me` and show the new notice |
| `422 notice_mismatch` | `noticeSha256` is not the SHA-256 of the notice text the host rendered for that version (a stale cache) |
| `503 monitoring_unavailable` | a host port failed (`Retry-After: 60`) |

`204`, `409` and `422` are replayed for the same key and body. The host's web page acknowledges into the same store, so
the desktop does not ask twice.

### Screenshot upload (two steps)

**1. `POST /api/time-track/monitoring/screenshots/intent`**, `Idempotency-Key` = a UUID v4 the client generates at
capture time and keeps with the buffered item.

```json
POST /api/time-track/monitoring/screenshots/intent
Idempotency-Key: 0b8f6a1e-3c1d-4f7e-9a51-2a8f4b6c7d90
{"entryId": "1f0c…", "slot": "2026-11-20T09:10:00Z", "takenAt": "2026-11-20T09:13:27Z", "policyVersion": 7,
 "blurred": true, "mime": "image/webp", "bytes": 182344, "width": 1280, "height": 720, "sha256": "9c0e…(64 hex)"}
```

- `entryId`: the id of the worker's **running timer** (`GET timer` → `timer.id`) while it runs. After the timer stopped
  (a buffered item), send the id of the entry it became (`timer/stop` / `timer/switch` → `entry.id`): the timer id no
  longer exists then. Manual, calendar and imported entries never had a running timer and are refused.
- `slot`: the start of the slot, **on the UTC grid of the policy**: its Unix time is divisible by `slotMinutes × 60`
  (with `slotMinutes: 10`, `…:00:00Z`, `…:10:00Z`, … — the same rule on `screenshots/discarded` and `activity`).
  `takenAt` must lie in `[slot, slot + slotMinutes)`. `policyVersion`: the version the capture was taken under.
  `sha256`: lowercase hex of the exact bytes you will upload. `width` / `height`: at most the policy's
  `screenshots.maxLongSidePx` on the long side (and never above 3840).
- One screenshot per worker and slot, **whatever the entry id**: a slot uploaded under the timer id cannot be uploaded
  again under the entry id it became.

Every refusal check runs **here, before any byte is sent**, in this order:

| Answer | When |
| --- | --- |
| `400 invalid_request {field}` | missing key; `entryId`, `slot`, `takenAt` (RFC 3339, not more than 120 s in the future), `policyVersion`, `blurred`, `bytes` (≥ 1), `width` / `height` (1–3840), `sha256` invalid; `slot` off the policy grid or `takenAt` outside its slot (`field: slot`); `blurred: false` while the current version does not allow full resolution (`field: blurred`) |
| `422 upload_mismatch {field: "dimensions"}` | the long side is above the policy's `maxLongSidePx` (drop or re-encode the capture) |
| `413 too_large` | `bytes` above 1 572 864 (1.5 MiB) |
| `415 unsupported_media_type` | `mime` other than `image/webp` / `image/jpeg` |
| `409 policy_changed {policyVersion}` | `policyVersion` newer than the server's, or an unblurred capture of an older version the current one no longer allows unblurred: refetch and drop what the policy no longer allows |
| `422 monitoring_refused {reason}` | `kind_off` (no policy, `enabled: false`, locked, or screenshots not enabled), `not_acknowledged` (the current version needs an acknowledgement), `outside_timer` (the worker's own timer did not run on `entryId` at `takenAt`), `outside_hours` (outside the working calendar: the spec 198 schedule, a day off or leave; only when the host gives a schedule), `on_break` (since 1.41: the workday register shows a break, or no clocked `work` segment — before clock-in, after clock-out — at `takenAt`; only with a register), `workday_unknown` (since 1.41: the register is on but its day cannot be read), `too_old` (`takenAt` older than `maxBufferAgeHours`) |
| `409 duplicate` | the slot already has a screenshot (or a discard marker), or another live upload of yours holds it, whatever its entry id |
| `422 evidence_rejected` | replay of an intent whose upload the host refused for good: do not retry, delete the local copy |
| `429 rate_limited` | 6 intents per 10 minutes per token (`Retry-After`, `retryAfter`) |
| `503 monitoring_unavailable` | a host port failed (`Retry-After: 60`) |

`201`:

```json
{"uploadId": "c3a9d0e2-6b7f-4d1a-9e8c-5f2b1a0d4e6f",
 "url": "https://beacon.example/api/time-track/monitoring/uploads/c3a9d0e2-6b7f-4d1a-9e8c-5f2b1a0d4e6f?exp=1794641721&sig=10760cac…",
 "method": "PUT", "headers": {"Content-Type": "image/webp"}, "expiresAt": "2026-11-20T09:15:21Z"}
```

A replay with the same key and body answers `200` with the same body while the URL is valid, a body with a **new** URL
(that expires later) once it expired or an upload through it failed, or `200 {"id": "…", "status": "stored"}` once
stored: retrying after a lost answer is always safe. Refusals are not replayed: a key refused with `not_acknowledged`
succeeds once the worker acknowledged. Another body with the same key: `422 idempotency_mismatch`.

**2. `PUT <url>`** with the raw bytes, the same Bearer token (the URL is bound to it) and the declared `Content-Type`.
The URL is valid for **120 s and one request**. **Only PUT to a URL whose origin (scheme, host and port) is the pinned
API base you called** — compare scheme and host case-insensitively (lowercase both; a default `:443` equals no port); refuse any other URL (defence in depth: the host should set `client_api.monitoring.upload_base_url`
so the URL never follows a request's `Host` header). Before reading the body the bundle re-checks everything it checked
at intent time against the current policy and timer: `409 policy_changed`, `422 monitoring_refused` (`kind_off`,
`not_acknowledged`, `outside_timer` — e.g. the timer was discarded meanwhile —, `outside_hours`, `on_break`, `workday_unknown`, `too_old`) and `422
upload_mismatch {field: "dimensions"}` (the policy's `maxLongSidePx`). Then it enforces every cap while streaming the
body to a temporary file:

| Answer | When |
| --- | --- |
| `201 {"id": "…"}` | stored by the host (the id is used by `DELETE`) |
| `403 invalid_signature` | unknown, expired, already used, tampered, or another user's / another token's URL: ask for the intent again (same key) |
| `413 too_large` | `Content-Length` (or the body) above 1.5 MiB |
| `415 unsupported_media_type` | `Content-Type` not the declared type; the bytes are not WebP or JPEG (magic bytes); the image header cannot be read |
| `422 upload_mismatch {field}` | `bytes` (`Content-Length` missing or not the declared size, or the body shorter / longer), `sha256`, `mime` (the magic bytes are the other accepted type), `dimensions` (the header's width / height are not the declared ones) |
| `409 duplicate` | the slot got a screenshot meanwhile |
| `422 evidence_rejected` | the host refused the image for good (e.g. it cannot decode it): do not retry, delete the local copy |
| `429 rate_limited` | 6 uploads per 10 minutes per token |
| `503 monitoring_unavailable` | the host store failed (temporary; retry later) |

After any failure the URL is dead; a replay of the intent signs a new one (except after `evidence_rejected`). Delete
the local copy after a 2xx. The `201` always carries the id once the host stored the image, even if the bundle could not
record it on the intent; a later replay of that intent then answers `409 duplicate`, so keep the id from the `201`.

### POST monitoring/screenshots/discarded

The worker discarded the capture in the local review window; nothing is uploaded and the host marks the slot
*unverified*.

```json
POST /api/time-track/monitoring/screenshots/discarded
{"entryId": "1f0c…", "slot": "2026-11-20T09:10:00Z", "reason": "worker"}
```

`204`; `400 invalid_request {field}` (`entryId`, `slot` — RFC 3339, not in the future, on the policy grid — or `reason`
other than `worker`); `422 monitoring_refused` `kind_off` / `outside_timer` (the slot does not overlap the worker's own
timer on `entryId`) / `too_old`; `422 evidence_rejected`; `429` (6 per 10 minutes per token); `503`.

### DELETE monitoring/screenshots/{id}

Discard an uploaded screenshot of your own (soft delete, purged within 24 h by the host). Works whatever the policy says
now — but only while the host has monitoring configured: once it is switched off every route, this one included, answers
`404`, and the worker discards through the host's web page (the host application Q6). `204`; `404 not_found` (unknown or not yours);
`429` (6 per 10 minutes per token); `503`.

### POST monitoring/activity

Activity aggregates of slots, header `Idempotency-Key` (required; 24 h replay of the `202`; `422 idempotency_mismatch`).

```json
POST /api/time-track/monitoring/activity
Idempotency-Key: 5d2e…
{"items": [
  {"entryId": "1f0c…", "slot": "2026-11-20T09:10:00Z", "kind": "app", "name": "Code", "seconds": 412},
  {"entryId": "1f0c…", "slot": "2026-11-20T09:10:00Z", "kind": "level", "seconds": 600, "level": 72}
]}
```

- 1–200 items. `app`: `name` (1–120 characters, e-mail addresses and digit runs redacted by the client; the bundle
  redacts again: `[email]`, runs of 4+ digits → `[digits]`), `seconds` 0–600, no `level`. `level`: `level` 0–100,
  `seconds` 0–600, no `name`.
- `202 {"accepted": 2, "dropped": 0, "droppedSeconds": 0}`. Items whose slot does not overlap the worker's own timer on
  `entryId`, lies outside the working calendar or (since 1.41) inside a register break or outside the clocked workday,
  is older than `maxBufferAgeHours`, or names an excluded app (matched on
  the name as sent, before the redaction) are **dropped** (counted, never stored); the rest goes to the host.
- The `app` seconds of one worker and slot never exceed `slotMinutes × 60`, counting earlier batches: an item that does
  not fit is cut to what is left, one that finds nothing left is dropped; `droppedSeconds` is the app time removed.
- `400 invalid_request {field: "items"}` (also a slot off the policy grid); `422 evidence_rejected`; `422 monitoring_refused` `kind_off` (no policy, not enabled, or an item's kind
  — `apps` for `app`, `activity` for `level` — is off: refetch and delete those items) / `not_acknowledged`; `429` (30
  per 10 minutes per token); `503`.

### Client checklist

- Collect only while the worker's own timer runs (server view), not idle, screen not locked, inside the schedule, not
  on a register break and not clocked out (1.41), policy `enabled`, kind enabled, version acknowledged. Never send
  window titles or project names (1.41). Skip a slot (not "unverified") when an excluded app or a private window
  is in front.
- Indicator whenever monitoring applies (tray state, *What is collected now* panel with the notice link, who sees it and
  retention). No alarm states.
- Buffer: ≤ `maxBufferedScreenshots` (36) and ≤ 50 MB, delete items older than `maxBufferAgeHours` (24 h) unsent;
  encrypted at rest; retry with backoff ×2 up to 30 minutes honouring `Retry-After`. Delete the buffer on sign-out,
  account switch, policy off and *Clear local data*.
- Giving up tracked time deletes its evidence on the host: idle `discard` (from the idle start), idle `split` (the idle
  span), idle `reassign` with `then: stop` (from `to`) and a `timer/stop` with an `endedAt` before now (from `endedAt`). Delete the local buffered items of that span
  too.
- Narrowing (or `enabled: false`) applies at once; widening waits for the acknowledgement (the server refuses every
  upload with `not_acknowledged` until then).

## Changes in 1.22 (leave, spec 204)

Additive, in the current contract version (no new path segment, no new scope; old clients ignore it). host application spec 204
FR-029: the clients show *On leave until …* and send no timer or clock reminders on leave days. Requests, approvals,
balances, the team calendar, iCal feeds and notifications stay on the web.

**Only with a host leave provider** (`client_api.leave_provider`). Without it no key below is sent and every body is
byte for byte the 1.21 one. With it the keys are **always present**, so a client can tell "not on leave" (`null`) from
"this server does not report leave" (no key).

- **`GET workday`** gains **`leave`**: `{"type": "<public label>", "until": "YYYY-MM-DD"}`, or `null` when the user is
  not on leave on the workday's `date`. `until` is the last day of the leave (inclusive, local date in the workday
  `timezone`). `type` is plain text of at most 80 grapheme clusters, cleaned like the `daysOff` labels; for medical /
  sick leave, for any type the host keeps private, and for a label that is empty or not valid UTF-8 it is the bundle's
  **`Absent`**, in the user's language (`de` *Abwesend*, `es` / `pt` *Ausente*, `fr` *Absent*, `it` *Assente*, `nl`
  *Afwezig*). While `leave` is not null, **`reminder` is `null`** whatever the register says (FR-029). Since the audit
  NG fixes every `GET workday` answer (with or without a leave provider) carries `Cache-Control: no-store, private` and
  `Vary: Authorization`.
- **`POST workday/{action}`** answers (and the `state` of a 409) **do not** carry `leave`: they are stored for the 24 h
  `Idempotency-Key` replay, and leave data is never kept there. Clients keep the `leave` of their last `GET workday`.
- **`GET me`** gains **`features.leave`** (true while the server reports leave **and** `features.workday` is true, i.e.
  `GET workday` answers) and **`links.leave`**: the absolute https URL of the host's Leave page
  (`client_api.links_leave_route`), sent only while `features.workday` is true (like `links.workingTime`), else `null`
  (also with no route, or not https).
- **`daysOff`** accepts a third kind, **`leave`** (an approved leave day of any type), **only with the leave
  provider**; without it a `leave` entry is dropped as an unknown kind, exactly as in 1.21. Its `label` is **always
  `null`**: a label the host sends is dropped (and logged as `leave label dropped`, without the label). Clients treat
  `leave` like `vacation` (no schedule reminders) and any unknown kind as a day off as well.
- **Errors**: a leave provider that throws, a leave that ended before the workday date and a workday `date` that is not
  a real date give `leave: null` (the workday API keeps answering) and a `warning` log with the reason only (no user
  id, date, label or exception message).

```json
GET /api/time-track/workday
{"status": "idle", "date": "2026-08-03", "timezone": "Europe/Madrid", "segments": [], "workedSeconds": 0,
 "breakSeconds": 0, "flags": [], "reminder": null, "allowedActions": ["clock-in"],
 "leave": {"type": "Vacaciones", "until": "2026-08-14"}}

GET /api/time-track/workday (medical leave, user locale es)
{"status": "idle", …, "reminder": null, "allowedActions": ["clock-in"], "leave": {"type": "Ausente", "until": "2026-11-07"}}

GET /api/time-track/me
"features": {…, "meetings": false, "leave": true, "monitoring": false},
"links": {"calendars": null, "workingTime": "https://beacon.example/working-time", "leave": "https://beacon.example/leave"},
"daysOff": [{"date": "2026-12-08", "kind": "holiday", "label": "Inmaculada Concepción"},
            {"date": "2026-12-09", "kind": "leave", "label": null}]
```

**Privacy.** The bundle receives only `ClientUserLeave` (a public type or none, and the end date): there is no field for
a reason, a comment, an attachment or a health detail, so none can reach a client. Medical leave is
`ClientUserLeave::absent()`, which has no type at all. Everything sent here is stored on the user's devices.

## Changes in 1.21 (billable)

Additive, in the current contract version (no new path segment, no new scope; old clients ignore it). The host application decision
D-20261111-12. The TimeTrack Extension and TimeTrack Desktop pick the field up in their own releases.

- **Read**: every entry object (`GET entries`, `GET export`, the `entry` of `timer/stop`, `timer/switch`, `POST
  entries`) has had **`billable`** (`true`, `false` or `null` = unset) since 1.11. New live entries now take the host's
  default (`TimeEntryBillableDefaultProviderInterface`) when the client sends none; without one it stays `null`.
- **Create**: `POST entries` accepts an optional **`billable`** (`true` / `false`; absent or `null` = the host default).
  Any other type answers `400 invalid_request`; an explicit value the host's `edit_billable` check refuses answers
  `403 billable_forbidden`. It is part of the body the `Idempotency-Key` replay compares.
- **Change**: `PATCH entries/{id}` (below).
- **CORS**: `Access-Control-Allow-Methods` now lists `PATCH`.

### PATCH entries/{id} (1.21)

Scope **`entries:write`**. Changes the `billable` flag of one of the caller's **own** entries. Body exactly
`{"billable": true | false | null}`; a body with `billable` and another key is refused. Since 2.5 a body without
`billable` is a correction ([PATCH entries/{id}: correction (2.5)](#patch-entriesid-correction-25)). No `Idempotency-Key`: the request is idempotent.

| Answer | When |
| --- | --- |
| `200 {"entry": {...}}` | changed, or already that value (the entry object, `locked: false`) |
| `400 invalid_request` | no `billable`, not a boolean or null, or another field |
| `403 insufficient_scope` | the token lacks `entries:write` |
| `403 forbidden` | the host's `edit` or `edit_billable` access check refused it |
| `404 not_found` | no such entry, or another user's (they look alike); every request while `manual_entries.enabled` is false |
| `409 read_only` | an imported entry |
| `409 anonymised` | an anonymised or ownerless entry |
| `409 period_locked` (+ `lockedThrough`) / `period_submitted` | the entry's period is locked (approved) or waiting for approval |
| `429 rate_limited` | more than 120 changes per hour per token |

Every answer carries `Cache-Control: no-store, private`. Each real change is audited by the host
(`TimeEntryBillableChangedEvent`, `via: api`).

```http
PATCH /api/time-track/entries/0f9d…-…
Authorization: Bearer …
Content-Type: application/json

{"billable": true}
```

## Changes in 1.19 (links.workingTime)

Additive (spec 198). `GET me` `links` gains **`workingTime`**: the absolute https URL of the host's working-time page
(`client_api.links_working_time_route`), sent only while `features.workday` is true, else null. Clients open it in the
browser for what stays on the web: corrections (for the `flags` of the workday), exports and the month view.

```json
"links": {"calendars": null, "workingTime": "https://beacon.example/working-time"}
```

The workday API itself is unchanged since 1.13 and matches spec 198 FR-008, FR-011 and FR-013: `allowedActions` drives
the buttons (route segments `clock-in`, `break-start`, `break-end`, `clock-out`), `reminder` is already filtered to the
working hours by the host, `flags` are shown with the `workingTime` link, `Idempotency-Key` is required on every action
(24 h replay, 422 `idempotency_mismatch`) and an offline `occurredAt` is accepted up to 72 h old (2 min of clock skew
into the future). The bundle passes the client type (`desktop` / `extension`) to the provider, which stores the source.

## Changes in 1.14 (calendar suggestions, manual entries)

Additive; with `calendar` and `manual_entries` off (the default) every new route answers `404 not_found`.

- **Scopes** `entries:write`, `suggestions:read`, `suggestions:write` — never part of the default grant (like the 1.13
  ones): ask for them explicitly (device flow `scopes`); old tokens answer `403 insufficient_scope`.
- **`GET me`**: `features.calendar_suggestions` (calendar suggestions on and the user has a tenant scope) and
  `features.manual_entries` (`POST entries` on).
- **CORS**: `Access-Control-Allow-Methods` now lists `DELETE` (calendar connection revoke).
- No route ever returns an event title, description, attendee, location or provider id: suggestions carry the task id,
  the time range and opaque ids only. Get task titles through `GET tasks` or `resolve-keys`.

| Method and path | Scope | Body / query | Answers |
| --- | --- | --- | --- |
| `GET /api/time-track/calendar/connections` | `suggestions:read` | `scope?` | 200 `{scopeKey, connections: [{id, provider, mode, status, scopeKey, lastSyncAt, lastErrorCode, consentVersion, consentedAt}], connectUrls: {google, microsoft}}` (host https links or null); 404 |
| `DELETE /api/time-track/calendar/connections/{id}` | `suggestions:write` | — | 204 (the host revokes the token and the grant; the connection, its suggestions and the user's rules in that scope are deleted); 404 for unknown or other users' ids |
| `GET /api/time-track/suggestions` | `suggestions:read` | `scope?`, `from?`, `to?` (RFC 3339; default and earliest: `calendar.lookback_days` back; latest: now), `refresh?` (`1`: sync now, at most once per 5 minutes per token, else 429) | 200 `{scopeKey, from, to, groups: [item], singles: [item], ignored}`; item `{groupKey, taskId, occurrences: [{id, startsAt, endsAt, seconds}], totalSeconds}`; `ignored` = events of the refresh that matched nothing (null without `refresh`); 400 bad dates |
| `POST /api/time-track/suggestions/accept` | `suggestions:write` **and** `entries:write` | `{ids: [1-100 ids] \| groupKey, taskId?, note?}` | 200 `{outcomes: [{id, entryId}\|{id, error}]}` with `error` `period_locked`, `period_submitted`, `overlap`, `not_trackable`, `entry_too_old`, `not_found` (unknown, another user's or already decided); one `calendar` entry per occurrence, partial success allowed |
| `POST /api/time-track/suggestions/dismiss` | `suggestions:write` | `{ids \| groupKey}` | 200 `{dismissed: [ids]}` (dismissed suggestions are not suggested again until they expire) |
| `POST /api/time-track/suggestions/resolve-keys` | `suggestions:read` | `{scopeKey?, keys: [1-50 strings of 1-32 characters]}` | 200 `{matches: {key: {taskId, title, boardId, trackable: true}}}` (keys of unknown tasks and of tasks the user cannot track are left out alike); 60 / min per token; 400; 404 |
| `POST /api/time-track/entries` | `entries:write` | header `Idempotency-Key` (1–64 visible characters, required); `{taskId, startedAt, endedAt, source: manual\|calendar, note?, billable?}` (`billable` since 1.21) (RFC 3339 with offset) | 201 `{entry}` (`metadata.origin` = source); 400 `invalid_request`; 403 `task_forbidden`; 409 `period_locked` (+ `lockedThrough`), `period_submitted`, `overlap` (a live entry or the running timer); 422 `invalid_range` (end ≤ start), `entry_too_long` (> 24 h), `entry_in_future`, `entry_too_old` (> `manual_entries.max_age_days`), `idempotency_mismatch`; 120 / h per token; 404 when `manual_entries.enabled` is false |

The same `Idempotency-Key` and body get the same answer for 24 h (201, 409 and 422 are replayed), also for two requests
sent at once. CORS preflights allow the `Idempotency-Key` header. Every answer of these routes carries `Cache-Control:
no-store, private`. `source: calendar` on `POST entries` is the client's claim (local mode), not evidence of an event.

### GET me/meetings (1.14)

`GET /api/time-track/me/meetings?from=&to=&tz=&limit=` (scope **`meetings:read`**, explicit grant only): the caller's
own meetings overlapping `[from, to)`, minimal fields (contract §22, host guide [MEETINGS.md](MEETINGS.md), JSON schema
[`schemas/meetings.v1.json`](schemas/meetings.v1.json)). There is no user parameter.

| Parameter | Format | Default | Rules |
| --- | --- | --- | --- |
| `from` | RFC 3339 with `Z` or an offset (seconds optional, ≤ 6 fraction digits; encode `+` as `%2B`) | now (to the minute) | ≥ now − `meetings.max_past_days` (1) |
| `to` | same | `from` + 24 h | after `from`; ≤ `meetings.max_range_days` (14) after it; ≤ now + 14 days |
| `tz` | IANA zone | the working-hours zone, else UTC | shapes all-day `date` and bounds only |
| `limit` | 1–200 | 100 | more meetings → `truncated: true` |

200 `{from, to, tz, generatedAt, sync: {status: connected|not_connected|needs_reconnect|syncing, lastSyncAt,
refreshAfterSeconds}, truncated, meetings: [{id, start, end, timeZone, allDay, date, busy, private, title, joinUrl,
joinProvider: teams|meet|zoom|jitsi|webex|null, organizerIsMe, attendees: [{id, name}], externalCount, taskLinks:
[{taskId, key}], updatedAt}]}`. Times are UTC `Z`. Private meetings come with `title: null`, no attendees, no task links
and `externalCount: null`, but keep `joinUrl`. Errors: 400 `invalid_datetime` / `invalid_timezone` / `invalid_range` /
`invalid_limit` / `unknown_parameter` with `{field}` (the value is never echoed); 401; 403 `insufficient_scope`; 404
`not_found` (feature off, no provider, organization disabled calendars); 429 `rate_limited` (6 / min, 60 / h per token;
integer `Retry-After` header and `retryAfter` in the body); 503 `meetings_unavailable` (`Retry-After: 60`). Every answer:
`Cache-Control: no-store, private`, `Pragma: no-cache`, `Vary: Authorization`, `X-Content-Type-Options: nosniff`, no
validators. Clients MUST wait `sync.refreshAfterSeconds` between polls.

`GET me` gains `features.meetings`, `meetings: {status, refreshAfterSeconds}` (null when off) and `links: {calendars}` (the
host's https *Calendars* page for the *Connect* button, or null).

*Track the meeting* (Q-B22): `POST timer/switch` (and `timer/start`) accept `metadata: {"origin": "meeting"}` even when
free metadata is off; it is kept on the timer and its entry. Any other metadata on `timer/switch` is `400
metadata_not_allowed`.

## Changes in 1.13 (working time, timesheets, task effort)

Additive; with the features off every existing route answers as in 1.12 apart from the new keys.

- **Scopes** `workday:read`, `workday:write`, `balance:read`, `timesheet:read`, `timesheet:write`. They are never part of
  the default grant: a token without stored scopes (issued before 1.9), a login whose authenticator names none and a
  device request without `scopes` keep `timer:read`, `timer:write`, `tasks:read`, `entries:read`. Ask for the new ones
  explicitly (device flow `scopes`, or `ClientAuthResult::success($user, $credentialId, $scopes)`); without them the
  routes answer `403 insufficient_scope`.
- **`GET me`**: `features.workday` (real: a workday provider and a register for the user), `features.timesheets`,
  `features.balance`, `features.calendar_suggestions` / `features.manual_entries` (false until 1.14),
  `features.task_effort` (true); `timesheet`: `{scopeKey, periodKey, status, lockedThrough}` of the current scope and
  period, or null. `monitoring` stays reserved (false) until 1.26 (see [Changes in 1.26](#changes-in-126-activity-monitoring-spec-199)).
- **Entries / export**: each entry gains `scopeKey` (null = unassigned) and `locked` (its period is locked or submitted:
  no bundle path may change it — skip it for *Resume*); the CSV gains the columns `scope_key` and `locked` (`yes` / `no`).
- **Timer routes** (`timer/start`, `timer/switch`, `timer/discard-idle`): `409 {error: "period_locked", lockedThrough}`
  and `409 {error: "period_submitted"}` (only with timesheets on). `timer/stop` is never refused.
- **Task effort** on every task of `GET tasks` and on the timer of `GET timer`, `timer/start`, `timer/switch`:
  `estimateSeconds` (TaskBoard estimate × 60, from the task provider's `TaskReference::$estimateSeconds`),
  `loggedSeconds` (the user's **own** closed time on the task; the total of **every** user only for users the host lets
  manage the task — `nowo_time_track.task_effort.access_check`, denied by default; the provider may give its own
  `TaskReference::$loggedSeconds`), `loggedSecondsScope` (`"own"`: `loggedSeconds` is the user's own time; `"all"`:
  every user's time — label it accordingly; null when `loggedSeconds` is null) and `remainingSeconds`
  (`max(0, estimate − logged)`); each null when unknown.

### Workday (R-GDPR §8)

| Method and path | Scope | Answers |
| --- | --- | --- |
| `GET /api/time-track/workday` | `workday:read` | 200 `{status: idle\|working\|on_break\|closed, date, timezone, segments[{type, start, end, source}], workedSeconds, breakSeconds, flags[], reminder, allowedActions[]}` (+ `leave: {type, until}\|null` since 1.22 with a leave provider, see [Changes in 1.22](#changes-in-122-leave-spec-204)); 404 when the register is off for the user |
| `POST /api/time-track/workday/{clock-in\|break-start\|break-end\|clock-out}` | `workday:write` | body `{occurredAt?}` (ISO 8601 with offset; not in the future, ≤ 72 h old), header `Idempotency-Key` (required, 1–64 visible characters). 200 state; 400 `invalid_request` (no key); 403 `forbidden`; 404 off; 409 `{error: "invalid_transition", state}`; 422 `invalid_occurred_at`, `idempotency_mismatch` (same key, other body) |

The same key and body from the same user get the same answer (200 or 409) for 24 h without reaching the register again.

### Balance

`GET /api/time-track/balance?from=Y-m-d&to=Y-m-d&scope=` (`balance:read`; default range: the current period; ≤ 92 days)
→ 200 `{scope: {key, label}, from, to, timezone, source: register|task_time, legalRecord, policy: {id, version},
days[{date, kind, label, expectedSeconds, workedSeconds, diffSeconds, overtimeSeconds, flags[]}], weeks[], totals,
balanceSeconds, ledger[], overtime: {year, ratifiedSeconds, compensatedSeconds, countedSeconds, capSeconds, flags[]}}`.
400 bad range; 404 when working time is off, the scope is not the user's or the host has no calendar for them. Show
*"Task time, not a working-time record"* whenever `legalRecord` is false.

### Timesheets

| Method and path | Scope | Answers |
| --- | --- | --- |
| `GET /api/time-track/timesheets?period=current\|previous\|2026-W45&scope=` | `timesheet:read` | 200 `{id, scope, period: {key, kind, start, end, timezone}, status, locked, lockedThrough, lockReason, decisionComment, totals, entries[], unassigned[], events[{action, fromStatus, toStatus, actorRole, client, occurredAt, comment}], allowedActions[]}`; 404 |
| `POST /api/time-track/timesheets/{periodKey}/submit` | `timesheet:write` | body `{scope?}`; 200 timesheet; 409 `timer_running`, `not_started`, `not_ended`, `invalid_transition`, `conflict`; 404 |
| `POST /api/time-track/timesheets/{periodKey}/withdraw` | `timesheet:write` | body `{scope?, reason?}` (since 2.8.0); 200; 409 `invalid_transition`; 422 `reason_required` (2.8.0); 404 |

Approve, reject, reopen and the ledger are web only. Other users' timesheets are never reachable through the client API.

## Notes

Since 1.10.2 every client note (`timer/start`, `timer/stop`, `timer/switch`, `timer/discard-idle` `keep` and
`reassign`, and a string `metadata.note` when free metadata is allowed) goes through one sanitiser and one merge rule:

- **Cleaning:** bidirectional controls (U+202A–U+202E, U+2066–U+2069, and since 1.10.3 the marks U+061C, U+200E and
  U+200F), U+200B and U+FEFF are removed; each run of
  control characters (CR, LF, tab, C0, DEL, C1) becomes one space; leading / trailing white space and zero-width
  joiners are trimmed (joiners inside the text are kept). A note that is empty after cleaning counts as no note.
- **Cap:** 500 code points everywhere. `keep` answers `400` above it; the other endpoints cut the note.
- **Merge:** the timer collects the start note and every `keep` note; `timer/stop` / `timer/switch` append their note.
  Notes are joined with a newline and the result is cut at 500 code points, earlier text first. So once a timer's note
  has reached 500 code points, later `keep` and stop / switch notes are **dropped** (the call still succeeds; the
  earlier text wins). Clients that want the user to see this can compare the returned `metadata.note`.
- **Follow-ups:** idle `split` and reassign `then: continue` start the follow-up timer **without** the note (it stays
  on the entry up to the idle start). A reassign note goes on the reassigned entry only.
- Notes are plain user text: clients render them as text; hosts escape them.

## Changes in 1.11 (imported entries)

- `GET entries` and `GET export`: an entry may have `source: "import"` (time imported from another tool). New keys on
  every entry: `billable` (bool or null), `description` (string or null, full text), `readOnly` (true for imported
  entries) and `taskVisible` (false when the owner cannot see the task; `taskTitle` is then the translated
  *Task not visible*, in the user's `locale`). The CSV export appends `billable`, `description`, `imported`.
- `GET me` has `locale`: the user's preferred locale (`es`, `pt_BR`, `zh-Hant-TW`, …) or `null` when the host does
  not know it. Clients may use it for their UI language instead of the system language.
- Clients render `import` as *Imported*, never offer to edit it, and **skip `readOnly` entries for *Resume* and the
  recent / quick tasks**.
- `GET entries` (own entries, without `userId`) and `GET export` **always include** the user's imported entries: they
  are the user's copy of their own data (GDPR art. 15 / 20), so a host listener calling
  `TimeEntryListQueryEvent::setIncludeImported(false)` does not remove them there (it does on the team `userId`
  path).

## Changes in v0.3.1 (1.10.1)

Additive. A 1.10.1 server is recognised by `features.idle_keep_note`.

| Where | Change |
|---|---|
| `POST timer/discard-idle` `keep` | Optional `note`, added to the running timer's note (it ends up on the entry at stop) |
| `GET me` | `features.idle_keep_note: true`; `limits.idle_check.user_can_disable` (bool) |

## Changes since v0.2 (1.10)

All additive: a 1.9 client keeps working unchanged; a 1.10 client detects a 1.9 server by the missing `features` key on
`GET me`.

| Where | Change |
|---|---|
| `GET me` | `features` (object of booleans) and `limits` |
| `GET tasks` | `projectId`, `projectTitle`, `url` on every task |
| Every `timer` object | `boardTitle`, `projectId`, `projectTitle`, `url` (resolved live) |
| `POST timer/start` | Optional `startedAt`; response `startedAtResult` |
| `POST timer/stop` | Optional `endedAt`; response `endedAtResult` |
| `POST timer/discard-idle` | Action `reassign` (`taskId`, `then`, `note`, `source`); response key `reassigned` |

## Conventions

- JSON bodies (`Content-Type: application/json`), `Authorization: Bearer <token>` on every endpoint except `login`,
  `device/code` and `device/token`.
- **Stateless**: no session is read or started (also on `401` / `429`); no cookies. Works behind a `security: false`
  firewall.
- **CORS**: `Access-Control-Allow-Origin` only for exact origins in `client_api.allowed_origins` /
  `clients.cors_allowed_origins` (e.g. `chrome-extension://<id>`, `moz-extension://<uuid>`, `extension://<id>`); never
  `Access-Control-Allow-Credentials`. The desktop app (Tauri HTTP plugin) sends no `Origin`. Every route answers
  `OPTIONS` with `204`.
- **Rate limits**: per client IP on every route (`client_api.rate_limit.per_ip`, default 300/min), per token
  (`per_token`, 60/min), per IP on `device/*` (`device_per_ip`, 30/min); failed logins per IP + username and per IP
  (`clients.login_rate_limit`). Over the limit: `429 rate_limited` + `Retry-After`.
- Dates are RFC 3339 (`2026-11-02T09:30:00+01:00`, `Z` / `z` and milliseconds accepted where noted). Since 1.9.2 the offset
  must lie between `-12:00` and `+14:00` and the value is converted to the server time zone before it is compared or
  stored; since 1.10 surrounding whitespace is refused and idle spans are compared on whole seconds.

## Credential model

| Layer | Owner | What | Lifetime |
|---|---|---|---|
| Credential | Host (the host application: app password) | Created, named, listed and revoked by the user in the host | Until revoked |
| Session token | Bundle (`ClientToken`) | Bearer the client holds, issued from a credential (`credentialId`, `scopes`, `issuedAt`); never listed on its own | `clients.token_ttl` |

Every authenticated request runs the user checker on the token's user (since 1.29, `client_api.user_checker`) and asks
the host `ClientCredentialStateInterface::isActive($token)`; deleting a credential calls
`ClientTokenRevoker::revokeByCredential()`.

## Scopes

`timer:read`, `timer:write`, `tasks:read`, `entries:read`, and since 1.13 `workday:read`, `workday:write`,
`balance:read`, `timesheet:read`, `timesheet:write`. A login grants what the authenticator returns
(`ClientAuthResult::success($user, $credentialId, $scopes)`, default the first four); a device grants what it asked for
and the user approved. Tokens issued before 1.9 carry the first four. The 1.13 scopes and, since 1.14, `entries:write`,
`suggestions:read`, `suggestions:write` and `meetings:read`, and since 1.26 `monitoring:write`, always need an explicit
grant. Since 2.5 `entries:write` also allows corrections, `void` and `unvoid` of own entries, and `entries:read` the
history (`GET entries/{id}/revisions`).

## Errors

`{"error": "<code>", "message": "<English text>"}`. Since 1.31 a lock-conflict answer (`unavailable`) has a third key,
`"code": "CONFLICT_001" | "CONFLICT_002"` (additive; see [CONCURRENCY](CONCURRENCY.md#conflict-codes)).

| Status | `error` | When |
|---|---|---|
| 400 | `invalid_request` | Missing / malformed field |
| 400 | `metadata_not_allowed` | Free `metadata` on `timer/start` while `client_api.allow_metadata` is false |
| 400 | `authorization_pending`, `slow_down`, `expired_token`, `access_denied` | `device/token` states (`access_denied` also, since 1.29, for an account the user checker refuses at the exchange) |
| 401 | `invalid_credentials` | `login` with wrong credentials, or (since 1.29) an account refused by the user checker |
| 401 | `invalid_token` | Missing, unknown, expired, revoked token, inactive credential or (since 1.29) an account refused by the user checker (`WWW-Authenticate: Bearer error="invalid_token"`) |
| 403 | `insufficient_scope` | Token lacks the endpoint scope |
| 403 | `module_forbidden` (+ `module`) | Since 2.4: the person may no longer use the token's module (host capabilities provider); keep the token, refresh `GET me/capabilities` |
| 403 | `task_forbidden` | Task missing **or** not trackable by the user (same answer, no existence oracle), on `timer/start`, `timer/switch` and `timer/discard-idle` `reassign` |
| 404 | `no_active_timer` | `timer/stop`, `timer/discard-idle` without a running timer |
| 409 | `period_locked` (+ `lockedThrough`), `period_submitted` | Since 1.13: a timer write into a locked or submitted timesheet period |
| 409 | `overlap` | Since 1.14: `POST entries` / an accepted suggestion overlaps a live entry or the running timer |
| 422 | `invalid_range`, `entry_too_long`, `entry_in_future`, `entry_too_old`, `idempotency_mismatch` | Since 1.14: `POST entries` times (and `Idempotency-Key` reuse) |
| 409 | `unavailable` + `code: CONFLICT_001` | Since 1.30 (was 503): a transient storage failure (deadlock, lock wait timeout) with `Retry-After` (seconds): retry the same request. `nowo_transaction_doctrine.conflict_response.status: 503` keeps 503 |
| 409 | `unavailable` + `code: CONFLICT_002` (no `Retry-After`) | Since 1.30 (the `code` since 1.31): the failed write may have been partly saved (`ConcurrencyConflict` with `committed: true`); the message asks to reload. Never retry it blindly |
| 500 | — | Since 1.31 a unique-key violation is no longer answered `409 conflict`; the bundle resolves its own "only one" races (`timer_running`, `duplicate`, …) |
| 409 | `timer_running` | `timer/start` while a timer runs; `timer/discard-idle` `split` / `reassign` when a concurrent start took the slot first (1.9.1); since 2.5 `void` / `unvoid` with the id of the caller's running timer |
| 429 | `rate_limited` | Rate limit hit (`Retry-After` seconds) |
| 503 | `meetings_unavailable` | Since 1.14: the host meeting provider failed (`Retry-After: 60`) |
| 400 / 403 / 409 / 413 / 415 / 422 / 503 | `invalid_request`, `invalid_signature`, `policy_changed`, `duplicate`, `too_large`, `unsupported_media_type`, `notice_mismatch`, `monitoring_refused` (+ `reason`), `upload_mismatch` (+ `field`), `evidence_rejected`, `monitoring_unavailable` | Since 1.26: the monitoring routes ([Changes in 1.26](#changes-in-126-activity-monitoring-spec-199)) |

## Endpoints

### POST login

```http
POST /api/time-track/login
{"username": "person@example.com", "password": "<app password>", "clientType": "extension"}
```

`200 {"token": "<43 chars>", "expiresAt": "2026-11-03T09:30:00+00:00", "scopes": ["timer:read", "timer:write", "tasks:read", "entries:read"]}`
— `400`, `401 invalid_credentials`, `429`.
Since 2.12, with `client_api.update_credential.enabled`, a `desktop` sign-in also gets `update_credential` and `update_credential_expires_at` (see
[Changes in 2.12](#changes-in-212-desktop-update-credential)); the body may carry the `update_credential` the app holds.

### POST updates/desktop/credential/revoke (2.12)

See [POST updates/desktop/credential/revoke](#post-updatesdesktopcredentialrevoke).

### POST logout

Revokes the presented token. Always `204`. Since 2.12 a desktop update credential is never revoked here.

### GET me

Scope: any. `200 {"userId": "42", "identifier": "person@example.com", "displayName": null, "scopes": [...], "workingHours": null, "locale": null, "daysOff": null, ...}`
(`displayName` / `workingHours` from `ClientUserProfileSourceInterface`; clients suppress reminders outside the
working hours and on days off — the API never pushes). Since 1.12 `workingHours` is always in the `slots` shape and
`daysOff` lists holidays and vacations: see [Working hours](#working-hours-normalised-since-112) and
[Days off](#days-off-since-112).

Since 1.9.1 the body also carries `"minSupportedVersion": "1.4.0"` — the oldest version of the **calling token's**
client type (`extension`, `desktop` or `web`) the host still supports, from `ClientMinSupportedVersionProviderInterface`.
The key is **absent** when the host sets none for that type. A client older than this value should ask the user to
update (it may keep working read-only); compare it as semver.

Since 1.10 the body also carries:

```json
"features": {"task_details": true, "start_backdate": true, "stop_backdate": true, "idle_reassign": true,
             "idle_keep_note": true, "idle_check": true, "workday": false, "monitoring": false},
"limits": {"backdate": {"max_seconds": 86400, "clock_skew_seconds": 120},
           "idle_check": {"threshold_minutes": 10, "answer_timeout_minutes": 5, "user_can_disable": false}}
```

`idle_keep_note` and `limits.idle_check.user_can_disable` are 1.10.1 additions. `user_can_disable` tells the client
whether it may offer the user a switch to turn the idle check off (organisation policy: `false`; personal accounts may
get `true` from the host's `IdleCheckSettingsPolicyInterface`).

`workday` and `monitoring` are **reserved** and always `false` in 1.10 (`workday` real since 1.13, `monitoring` since 1.26). Clients treat a missing or unknown key as
`false` and ignore keys they do not know. `limits.idle_check` is the token user's setting (host provider, else the
instance settings) and is present even when `features.idle_check` is false.

Since 1.11 the body also carries `"locale": "es"` (always present, string or `null`): the user's preferred locale, from
the profile provider when it also implements `ClientUserLocaleSourceInterface`, else the user's own `getLocale()`
when the user class has one. Values that are not a locale (`^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8}){0,3}$`) are sent as
`null`. The masked title of imported entries is translated into this locale's language when the bundle ships it
(`de`, `en`, `es`, `fr`, `it`, `nl`, `pt`; since 1.12), else into the host's default locale. Since 1.12 a user
`getLocale()` that needs arguments is ignored. A masked entry (`taskVisible: false`) has `description: null` (and an
empty CSV `description` cell) since 1.12.

Since 2.17, only with a host `client_api.season.provider`, the body also carries `features.season: true` and, while the
host has a valid season, `season: {key, scene: {url, width, height, alt}, greeting, greeting_anonymous, ornament:
{key, url} | null, valid_until}` (absent otherwise, never `null`): see [Changes in 2.17](#changes-in-217-season-in-get-me).

Since 1.15 the body has `privacy` when the host's profile provider also implements `ClientUserPrivacySourceInterface`, and
no such key otherwise: an object (usually `url`, `version`, `controllerName`, `dpoContact`, `noticeSummary`) or `null`. It is
in the language of `Accept-Language` (best match among the host's enabled locales), else the user's own. A `url` that is not
absolute `http(s)` is sent as `null`, so clients can open any `url` they get.

#### Working hours (normalised since 1.12)

`workingHours` is `null` only when the provider returns `null` (unknown: TimeTrack Desktop then notifies at any time),
otherwise always this shape:

```json
"workingHours": {"timezone": "Europe/Madrid",
                 "slots": [{"day": 1, "from": "09:00", "to": "14:00"}, {"day": 1, "from": "15:00", "to": "18:00"}]}
```

`day` is the ISO weekday (1 = Monday … 7 = Sunday); `from` (inclusive) and `to` (exclusive) are `HH:MM` local time in
`timezone` (an IANA identifier, or `null` = the client's local time). A weekday without slots is not a working day.
Slots are sorted by day, then start.

`ClientUserProfileSourceInterface::workingHoursOf()` may return either shape; the bundle normalises it:

| Provider returns | `GET me` sends |
|------------------|----------------|
| `{timezone, slots: [{day: 1-7, from, to}]}` | the same, sorted |
| `{timezone, days: {mon: [["09:00","17:00"]], ...}}` (the 1.9 documented shape; keys `mon`…`sun` or `monday`…`sunday`, any case; a range is `[from, to]` or `{from, to}`) | `slots` |
| both keys | `slots` wins, `days` is ignored |
| an overnight range, e.g. Fri `22:00`–`06:00` | split at midnight: `{day: 5, from: "22:00", to: "23:59"}`, `{day: 6, from: "00:00", to: "06:00"}` (Sunday wraps to Monday; `to: "00:00"` = until midnight) |
| overlapping or touching ranges of one day | merged into one slot |
| `to: "24:00"` | `"23:59"` (clients only parse `00:00`–`23:59`) |
| anything else: no `slots` / `days`, unknown or non-canonical time zone (`europe/madrid`), day not an int 1-7 (`"1"`) or unknown day key, time not `H:MM`/`HH:MM` (`" 9:00"`, `09:00:00`), `from` = `to` (`00:00`–`00:00` is not "all day"), more than 100 ranges | **fail closed**: `{timezone: <the given zone when valid, else null>, slots: []}` — never inside working hours, so the clients send no notifications limited to working hours — and a `warning` log (`reason`, no user data) |

Before 1.12 the provider value was passed through unchanged, so a host returning the documented `days` shape sent a
value TimeTrack Desktop 0.4 could not read (0.5.0 reads both shapes).

#### Days off (since 1.12)

```json
"daysOff": [{"date": "2026-12-08", "kind": "holiday", "label": "Inmaculada Concepción"},
            {"date": "2026-12-28", "kind": "vacation", "label": null}]
```

Always present: a list, or `null` when unknown (no provider, the provider returns `null`, or its value is not a list).
TimeTrack Desktop 0.5.0+ (unreleased; desktop PRs #14 / #15) reads it, merges it with the user's local days off and
sends no schedule reminders on those days; the browser extension ignores it.

- `date`: `YYYY-MM-DD` local date in the working-hours `timezone` (the server's PHP time zone when there is none).
- `kind`: `holiday`, `vacation` or (since 1.22, only with `client_api.leave_provider`) `leave`; the label of a `leave`
  day is always `null`.
- `label`: plain text or `null`, at most 80 characters (grapheme clusters). It is JSON, not HTML: the server escapes
  nothing and the clients render it as text.
- Range: today → today + 60 days in that time zone; entries outside it are dropped, one entry per date (the first the
  provider lists), sorted by date.

Source: the profile provider when it also implements `ClientUserDaysOffSourceInterface::daysOffOf(TimeTrackUserRef $user,
DateTimeImmutable $from, DateTimeImmutable $to): ?array` (`$from` = start of today, `$to` = end of today + 60, both in
that time zone). Validation, entry by entry:

- The value must be a list (else `null`); only its first 400 entries are read.
- An entry without a real `YYYY-MM-DD` `date` or with a `kind` other than `holiday` / `vacation` (/ `leave` with the
  leave provider; any case: `Holiday` is accepted) is **dropped alone**; the other entries are still sent. A `leave`
  label is dropped (logged).
- `label`: control characters (line breaks, tabs, DEL, C1) become one space; bidi controls, zero-width characters,
  BOM and soft hyphens are removed (ZWJ is kept for emoji); Unicode blanks (NBSP included) are trimmed; empty = `null`;
  cut to 80 grapheme clusters. A label that is not a string or not valid UTF-8 becomes `null` (the day off is kept).
- Dropped entries and cleaned labels are logged once per request as a `warning` (counts and reasons, no dates, labels
  or user data).

The provider runs on every `GET me` (each client polls it): if it reads a calendar service, cache the result (for
example per user and day).

**Privacy.** Labels reach the user's devices and are stored there (the desktop keeps them for its reminders). Send
public holiday names only (`"Inmaculada Concepción"`), `null` for vacations, and never a leave reason (illness, family
or any personal detail) in a label. Since 1.22, with a leave provider, send approved leave as kind `leave` (its label
is never sent). Since 1.22 labels (and the `GET workday.leave` type) also lose every Unicode format character except
ZWJ (tag characters included), line / paragraph separators (made spaces) and the invisible fillers U+3164, U+115F,
U+034F, U+FFF9–FFFB, and are cut to 320 bytes after the 80-cluster cut (at a cluster boundary with ext-intl, else at a
UTF-8 boundary). A label left empty is `null`.

### GET tasks

Scope `tasks:read`. `?search=&limit=1..50&offset=` → `200 {"tasks": [{"id", "title", "boardId", "boardTitle",
"projectId", "projectTitle", "url"}]}` (the last three since 1.10, always present, nullable; see [Task details](#task-details)).

### GET timer

Scope `timer:read`. `200 {"timer": {"id", "taskId", "taskTitle", "boardId", "startedAt", "lastHeartbeatAt", "clientType", "metadata",
"boardTitle", "projectId", "projectTitle", "url"}}` or `204`. The last four (since 1.10) are on every `timer` object
of every endpoint.

### POST timer/start

Scope `timer:write`. `{"taskId": "task-1", "note": "optional, ≤500 chars", "source": "extension|desktop|web"}` →
`201 {"timer": {...}}`. Per request `TaskAccessPolicyInterface::mayTrack()` → `403 task_forbidden`; `409
timer_running`; `source` defaults to the 1.x `clientType` field, else the token's client. The note is stored as
`metadata.note`.

Since 1.10, optional `"startedAt": "2026-11-04T08:47:13.250Z"` (RFC 3339; milliseconds dropped) starts the timer in the
past, e.g. when a client replays a start made offline. The value is clamped, never refused (a malformed value is
`400 invalid_request`), and the response adds `"startedAtResult": {"requested", "applied", "clamped", "reason"}` (only
when `startedAt` was sent). See [Client-supplied times](#client-supplied-times).

### POST timer/stop

Scope `timer:write`. `{"note": "optional"}` → `200 {"entry": {"id", "taskId", "taskTitle", "boardId", "startedAt",
"endedAt", "durationSeconds", "source", "metadata"}}` or `404 no_active_timer`.

Since 1.10, optional `"endedAt"` (RFC 3339) stops the timer earlier, e.g. when a client replays a stop made offline;
the response adds `"endedAtResult"` (only when `endedAt` was sent). See [Client-supplied times](#client-supplied-times).

### POST timer/switch

Scope `timer:write`. `{"taskId": "task-2", "note": "for the stopped entry", "source": "desktop"}` → `201 {"entry":
{...}|null, "timer": {...}}`. The new task is checked **before** the running timer is stopped, so `403 task_forbidden`
leaves it running.

### POST timer/discard-idle

Scope `timer:write`. The user's decision after the client detected idle time locally (the server never receives an
activity signal):

```json
{"from": "2026-11-02T10:00:00Z", "to": "2026-11-02T10:25:00.000Z", "action": "split"}
```

| `action` | Effect | Response `200` |
|---|---|---|
| `keep` | Nothing changes; since 1.10.1 an optional `note` is added to the running timer's note | `{"entry": null, "timer": {...}}` |
| `discard` | Entry from the timer start to `from`; timer stopped | `{"entry": {...}, "timer": null}` |
| `split` | Entry to `from`; a new timer on the same task from `to` | `{"entry": {...}, "timer": {...}}` |
| `reassign` (1.10) | Entry to `from` (omitted when `from` is the timer start); entry on `taskId` for `[from, to]`; then `then` | `{"entry": {...}\|null, "reassigned": {...}, "timer": {...}\|null}` |

`from` ≥ timer start, `to` > `from`, `to` ≤ now, else `400`. No timer → `404`. Since 1.10 every response carries
`reassigned` (`null` except for `reassign`).

`keep` `note` (1.10.1): optional plain text, cleaned like every note (see [Notes](#notes)); a blank note is ignored; a
value that is not a string or is longer than 500 code points (after cleaning) answers `400 invalid_request` ("note
must be plain text of at most 500 characters."). The note is appended to the running timer's `metadata.note` and
ends up on the entry at stop. The note is passed to `IdleResolvedEvent::getNote()` (raw user text: escape it); logs
carry its length only (`note_length`).

`reassign` fields: `taskId` (required), `then` = `continue` (default: a new timer on the original task from `to`) |
`switch` (a new timer on `taskId` from `to`) | `stop` (no timer), optional `note` (≤ 500 chars, stored on the
reassigned entry) and `source` (as on `timer/start`). Checks, in order, nothing written before the last:
`400` when reassign is disabled (`client_api.idle.allow_reassign`), `taskId` is blank, or `then` / `source` is
invalid → `403 task_forbidden` when `TaskAccessPolicyInterface::mayTrack()` refuses (identical answer for a missing
and a foreign task) → `404` without a timer → `400` when `taskId` is the running task → `400` for a span outside the
timer → `404` when a concurrent stop won → `409` when a concurrent start took the follow-up slot (entries kept). Both
entries are written in one unit of work and each dispatches `nowo_time_track.timer.stop`.

### POST heartbeat (removed in 2.0)

Deprecated since 1.9 and removed in 2.0: the route no longer exists (`404`), and naming it in
`client_api.routes.include` fails the container build. Clients answer idle time with `timer/discard-idle`.

### GET entries

Scope `entries:read`. Own entries, newest first: `?from=&to=&limit=1..100&offset=` → `200 {"entries": [...], "limit",
"offset"}`. `from` / `to`: RFC 3339 or `Y-m-d`, default the last 7 days, span capped at 366 days. Since 2.0 the
1.x `userId` parameter (deprecated since 1.9) is ignored: the caller's own entries only.
Each entry carries `billable` (`true`, `false`, `null`); change it with [PATCH entries/{id}](#patch-entriesid-121) (1.21).

### GET export

Scope `entries:read`. Own data export (RGPD art. 15 / 20): `?from=&to=&format=json|csv` → download
(`Content-Disposition: attachment; filename="time-entries-YYYYMMDD-YYYYMMDD.<format>"`, `Cache-Control: no-store`),
at most 10 000 rows. CSV columns `id,taskId,taskTitle,boardId,startedAt,endedAt,durationSeconds,source,note`; cells
starting with `= + - @` are prefixed with `'`.

### POST device/code

Device flow, step 1 (no Bearer):

```http
POST /api/time-track/device/code
{"clientType": "desktop", "clientName": "Work laptop", "scopes": ["timer:read", "timer:write", "tasks:read"]}
```

```json
{"deviceCode": "<43 chars, secret>", "userCode": "BCDF-GHJK", "expiresIn": 600, "interval": 5,
 "verificationUri": "https://host.example/account/time-apps/connect",
 "verificationUriComplete": "https://host.example/account/time-apps/connect?code=BCDF-GHJK"}
```

`clientType`: `desktop` (default) or `extension`. The user code is 8 letters from `BCDFGHJKLMNPQRSTVWXZ`. Show it and
open the verification URI in the browser.

### POST device/token

Poll every `interval` seconds with `{"deviceCode": "..."}`:

- `400 authorization_pending` — not decided yet; `400 slow_down` — polled faster than `interval`;
- `400 access_denied` — the user denied (then the request is gone); `400 expired_token` — expired, unknown or already
  exchanged;
- `200 {"token", "expiresAt", "scopes"}` — once; the token is linked to the credential the host issued.

## Device verification page

`DeviceAuthorizationService` holds the logic (lookup by user code, approve, deny, CSRF token ids
`nowo_time_track_device/<approve|deny>/<request id>`). The optional default page (`routes.device_verify`,
`/tools/time-track/device`, `client_api.device_flow.default_page: true`) renders the UiKit form and show scaffolds:
enter the code → client name, type, scopes, expiry → Approve / Deny. Hosts with their own page (the host application: Account →
Security → Time tracking apps, with 2FA re-auth) set `default_page: false` and `verification_uri`.

## Task details

Since 1.10 the task provider may fill `projectId`, `projectTitle` and `url` on `TaskReference`. The API publishes:

- `projectId`: trimmed, 1–64 chars, else `null`; `projectTitle`: trimmed, cut to 255 chars, blank → `null`;
- `url`: only an absolute `https://` URL, ≤ 2048 chars, without whitespace, control characters or credentials, whose
  origin equals `client_api.task_url.origin` (else the request origin, so set `trusted_proxies` behind a proxy). Any
  other value is published as `null` (logged at debug level as `task_url_dropped`, never with the URL). Clients check
  the origin again before opening it.

On `timer` objects the details are resolved **live** with `TaskDirectoryInterface::findTaskFor()` for the token user:
a task that was deleted or is no longer visible gives `null` details (the stored `taskTitle` snapshot stays), and a
provider error gives `null` details with a `200`.

## Client-supplied times

`startedAt` (`timer/start`) and `endedAt` (`timer/stop`) are clamped and reported, never refused:

| Field | Bound | `reason` when moved |
|---|---|---|
| both | later than now + `client_api.backdate.clock_skew_seconds` (default 120) → now; up to the allowance → now, not reported | `future` |
| `startedAt` | before the end of the user's latest entry → that end (no overlap) | `overlap` |
| `startedAt` | older than `client_api.backdate.max_seconds` (default and maximum 24 h) → the limit | `max_backdate` |
| `endedAt` | before the timer start → the timer start (a 0-second entry) | `before_start` |
| both | `max_seconds: 0` → now | `disabled` |

`{"requested": "…", "applied": "…", "clamped": true, "reason": "overlap"}`. An earlier stop only shortens the
recorded time, so `endedAt` has no `max_backdate` bound. The overlap check covers this bundle's entries only.

## Idle check

The clients detect idle time locally and ask the user what to do with it, using `features.idle_check` and
`limits.idle_check` of `GET me` (organisation settings: `client_api.idle_check.*` or the host's
`IdleCheckSettingsPolicyInterface`). **The server only ever receives the user's decision** through
`POST timer/discard-idle` (`keep`, `discard`, `split`, `reassign`). No activity signal, idle counter, input count or
screen data is sent to the server or stored by it (the 1.x `heartbeat`, removed in 2.0, ignored `isIdle`).
