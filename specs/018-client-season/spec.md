# Feature Specification: Season in GET me (TimeTrack 2.17.0)

**Feature Branch**: `feat/client-season-2170`  
**Created**: 2026-12-26  
**Status**: Implemented (2.17.0, unreleased)  
**Input**: host application spec 324 (D-20261225-13, -14, -20), host application spec 327 (open keys); contract approved by the owner on
2026-12-26 (Q-SE-1..6 as recommended, Revision 1 and the CLIENTS confirmation included).

**Related docs**: [`docs/CLIENT-API.md`](../../docs/CLIENT-API.md#changes-in-217-season-in-get-me),
[`docs/schemas/season.v1.json`](../../docs/schemas/season.v1.json),
[`docs/USAGE.md`](../../docs/USAGE.md#seasonal-scene-and-greetings-217),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md#season-in-get-me-217),
[`docs/SECURITY.md`](../../docs/SECURITY.md#season-in-get-me-217),
[`docs/UPGRADING.md`](../../docs/UPGRADING.md#to-2170)  
**Code inventory (traceability)**: [`code-inventory.md`](code-inventory.md)

## User Scenarios & Testing

### User Story 1 — The clients decorate their screens for the season (P1)

The host returns a winter season. **Acceptance**: `GET me` carries `features.season: true` and `season` with absolute
https image URLs, both greetings and `valid_until`; the v1 and the legacy path answer the same, valid against the
schema.

### User Story 2 — Nothing changes without a host source (P1)

**Acceptance**: without `client_api.season.provider` the `GET me` body is byte for byte the 2.16 one.

### User Story 3 — The host fails (P1)

**Acceptance**: a throwing source, a bad value, an expired or too distant `valid_until`, or a scene URL that may not be
published never fail `GET me` (200, no key); a bad ornament URL only nulls the ornament. Logs carry reasons or the
exception class, never a value.

### User Story 4 — A new season key (P2)

**Acceptance**: an unknown key (e.g. `halloween`, `aurora-borealis`) passes through unchanged.

## Contract

- **FR-SE-001 Port**: `Client\ClientUserSeasonSourceInterface::seasonFor(TimeTrackUserRef, string $locale, ?string $context): ?ClientSeason`,
  wired by `client_api.season.provider` (null = off); the build fails when the service does not implement it. Locale
  never empty: `Accept-Language` best match → `me.locale` → `%kernel.default_locale%` (`en` when empty). Context = the
  request's `me.context`.
- **FR-SE-002 Value objects** (final readonly, checks in the constructors, `InvalidArgumentException`): `ClientSeason{key,
  scene, greeting, greetingAnonymous, validUntil, ornament?}`, `ClientSeasonScene{url, width, height, alt}`,
  `ClientSeasonOrnament{key, url}`. Keys: open slugs `^[a-z0-9]+(?:-[a-z0-9]+)*$`, 1–40 (shape only). Greetings: plain
  text, `daysOff` label cleaning, 1–120 grapheme clusters and at most 480 bytes, never cut; since 2.17.1 `greetingAnonymous`
  (only) may be `''` (a personal-only day has no anonymous greeting; sent as `""`, key always present). `alt`: `""` or at most 150
  grapheme clusters / 600 bytes. Width / height 1–4096. URLs: 1–2048 bytes, no whitespace, control character or
  backslash. `validUntil` converted to UTC.
- **FR-SE-003 URL rule** (per request): root-relative path (single leading `/`, no `..` segment also percent-encoded, no
  fragment) sent absolute on `client_api.task_url.origin`, else the request origin (https only); absolute https URL
  without userinfo or fragment on that origin or an exact origin of `client_api.season.allowed_origins` (default `[]`;
  host case and port 443 ignored). Everything else refused.
- **FR-SE-004 Horizon**: `validUntil` ≤ now → omitted (debug); > now + 31 days → dropped (warning `horizon`), never clamped.
- **FR-SE-005 Failure policy**: source throws → key omitted, 200, one warning with the exception class only; refused
  scene URL or horizon → season dropped, warning with the reason only; refused ornament URL → `ornament: null`, warning.
- **FR-SE-006 JSON**: `season: {key, scene{url,width,height,alt}, greeting, greeting_anonymous, ornament{key,url}|null,
  valid_until}` (RFC 3339, `+00:00`); present only when valid, never null; `features.season: true` with a source (no key
  without one); headers unchanged.
- **FR-SE-007 Cost and worker safety**: at most one source call per successful `GET me`; never on `OPTIONS`, `401`,
  `403`, `429`, `me/capabilities` or other routes, never before sign-in. Constant-time checks only. Stateless,
  readonly classes; the request origin read per call.
