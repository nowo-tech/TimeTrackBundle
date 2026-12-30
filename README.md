# TimeTrack Bundle

[![CI](https://github.com/nowo-tech/TimeTrackBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/TimeTrackBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/time-track-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/time-track-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/time-track-bundle.svg)](https://packagist.org/packages/nowo-tech/time-track-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%2B%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/TimeTrackBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/TimeTrackBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Give it a **star** on [GitHub](https://github.com/nowo-tech/TimeTrackBundle) so more developers can find it.

Symfony bundle for **personal and team time tracking**: one active timer per user, task references via `TaskBoardBundle`, browser extension API, and Tauri desktop agent API.

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**, also with the kernel kept alive and not reset between requests
(`FRANKENPHP_RESET_KERNEL=false`): see [FRANKENPHP-WORKER-AUDIT.md](docs/FRANKENPHP-WORKER-AUDIT.md). It works out of the box in a
standard Symfony project, and a DDD / hexagonal host can use it opt-in ([USAGE.md](docs/USAGE.md#using-it-from-a-ddd--hexagonal-application)).

## Features

- Web UI at `/tools/time-track` (timer + paginated reports)
- Stateless client API for the browser extension and the desktop app (`Bearer` session tokens linked to host credentials, scopes, per-request credential and task checks, device flow with scope families for other bundles' client APIs (2.2), explicit tenant context header, rate limits, audit events) — [reference](docs/CLIENT-API.md)
- Single active timer per user (409 on conflict)
- Teams and managers v1 via `TeamDirectoryInterface`
- Task integration via `TaskDirectoryInterface` (designed for `nowo-tech/task-board-bundle`)
- Symfony events for timer start/stop and entry ACL
- **Ops:** `nowo:time-track:client-tokens:purge` for expired browser/desktop tokens
- **Working time and timesheets (1.13, opt-in)**: hours balance and overtime from a host working calendar and worked
  time (register or task time, labelled), an append-only balance ledger, weekly timesheets with submit / approve /
  reject and an audited reopen, a hard period lock on every write path, SHA-256 chained audit trails, tenant scopes,
  the workday / balance / timesheet client API and configurable Twig components ([WORKING-TIME.md](docs/WORKING-TIME.md)).
- **Calendar suggestions, manual entries and meetings (1.14, opt-in)**: read-only Google / Microsoft 365 adapters of the
  primary calendar (host-held tokens, minimal fields), task-key matching and literal user rules, dailies grouped per
  week, suggestions accepted into `calendar` entries (lock and overlap aware), `POST entries`, `resolve-keys` for the
  desktop's local mode, and `GET me/meetings` over a host meeting read model with strict privacy filters
  ([CLIENT-API](docs/CLIENT-API.md#changes-in-114-calendar-suggestions-manual-entries), [MEETINGS.md](docs/MEETINGS.md)).
- **Billable entries (1.21)**: an audited `billable` setter under the edit and period-lock rules, a host default for
  new entries and `PATCH entries/{id}` on the client API ([USAGE](docs/USAGE.md#billable-entries-121)).
- **Activity monitoring (1.26, opt-in)**: off unless your organisation enables it with a recorded DPIA and the worker
  sees the notice first; blurred screenshots, app time and an activity level only while the worker's own timer runs,
  every refusal checked before any byte is accepted, signed one-shot uploads, framework-free ports for the policy and
  the storage ([USAGE](docs/USAGE.md#activity-monitoring-ports-126), [CLIENT-API](docs/CLIENT-API.md#changes-in-126-activity-monitoring-spec-199)).
  Since 1.41: never window titles, project aggregates for managers unless billing evidence (every per-person view
  recorded), nothing during breaks or after clock-out ([CLIENT-API](docs/CLIENT-API.md#changes-in-141-monitoring-privacy-decisions-d4-d9-d11)).
- **Time subjects and activity types (2.1)**: time on a customer or the organisation, alone or next to a task, with an
  optional activity type; framework-free provider ports (`canLog`, batched `describe`, `search`), masking on every read
  surface, bounded totals, a read-only back-fill check and client API v0.4
  ([USAGE](docs/USAGE.md#time-subjects-and-activity-types-21-host-application-spec-256), [UPGRADING](docs/UPGRADING.md#to-210)).
- **Seasonal scene and greetings (2.17, opt-in)**: `GET me.season` from a host `ClientUserSeasonSourceInterface`
  (background image, plain-text greetings, optional ornament, `valid_until` at most 31 days ahead), images only from
  the client API origin or an allow-list, a response that never fails because of it
  ([USAGE](docs/USAGE.md#seasonal-scene-and-greetings-217), [CLIENT-API](docs/CLIENT-API.md#changes-in-217-season-in-get-me)).

## Installation

```bash
composer require nowo-tech/time-track-bundle
```

```yaml
# config/packages/nowo_time_track.yaml
nowo_time_track:
    user_class: App\Entity\User
    clients:
        enabled: true
```

See [Installation](docs/INSTALLATION.md).

## Demo

Integrated demo with **TaskBoardBundle** (kanban + timer):

```bash
make -C demo up-symfony8
# Timer UI: http://localhost:8024/tools/time-track
# Demo started at: http://localhost:8024
```

- Timer UI: `/tools/time-track`
- Task board: `/tools/task-board`
- Login: `demo@example.com` / `demo`

<table>
  <tr>
    <td width="50%">
      <img src="docs/images/demo/timer.webp" alt="Timer page in the demo: navigation (Board / Timer / Reports), Timer started flash, page header with the running task and its start time, Running status badge and Stop button, table of trackable tasks with their board, Symfony web debug toolbar" />
    </td>
    <td width="50%">
      <img src="docs/images/demo/reports.webp" alt="Reports page in the demo: page header with the report period, table of time entries (task, start time, duration in minutes, source badge), Symfony web debug toolbar" />
    </td>
  </tr>
  <tr>
    <td width="50%">
      <img src="docs/images/demo/device.webp" alt="Default device verification page (client API 1.9): page header Connect a device with Approve and Deny buttons, request card with device name, client, permissions (scopes) and expiry, Symfony web debug toolbar" />
    </td>
    <td width="50%"></td>
  </tr>
</table>

End-to-end tests (Playwright, REQ-DEMO-013) and the screenshots:

```bash
make -C demo/symfony8 test-e2e           # timer page, start / stop, reports
make -C demo/symfony8 demo-screenshots   # refreshes docs/images/demo/*.webp
```

With TaskBoard only, configure `nowo_time_track.task_provider: nowo_task_board.task_provider` — see [TaskBoard integration](docs/TASK-BOARD-INTEGRATION.md).

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)
- [Roadmap](docs/ROADMAP.md)

### Additional documentation

- [High load](docs/HIGH-LOAD.md) (since 1.27: transaction runner, 409 + Retry-After, races, lock order)
- [Templates (UiKit page contract)](docs/TEMPLATES.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md) (includes worker mode)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [Client API reference](docs/CLIENT-API.md)
- [Working time, balance and timesheets](docs/WORKING-TIME.md)
- [Meetings API (host guide)](docs/MEETINGS.md)
- [Browser extension](docs/BROWSER-EXTENSION.md) — [nowo-tech/time-track-extension](https://github.com/nowo-tech/time-track-extension)
- [Desktop agent (Tauri)](docs/DESKTOP-AGENT.md) — [nowo-tech/time-track-desktop](https://github.com/nowo-tech/time-track-desktop)
- [TaskBoard integration](docs/TASK-BOARD-INTEGRATION.md)

## Tests and coverage

```bash
make test
make test-coverage
make release-check
```

- **PHP:** 100% lines — controllers, Doctrine repositories and listeners included (functional tests on in-memory SQLite, `tests/Functional/`); only pure interfaces are excluded (`phpunit.xml.dist`)
- **TS/JS:** N/A (the clients live in their own repositories)
- **Python:** N/A

## License

MIT — see [LICENSE](LICENSE).
