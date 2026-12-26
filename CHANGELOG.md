# Changelog

Notable changes to `particle-academy/fancy-heuristics`.

**BREAKING** marks anything that can stop working on upgrade. This package is
pre-1.0, so breaking changes land in MINOR releases — read those entries before
upgrading.

> Entries below **1.0** were reconstructed from git history when this file was
> introduced, so they summarise commit subjects rather than consumer impact.
> Everything from the next release onward is written by hand, in the same commit
> as the change.

---

## [Unreleased]

### Changed

- Tests: the fancy-conformance pin moved from 0.70.0 to 0.71.0 (dev-only). No runtime change; nothing to do.

## [0.9.1] - 2026-12-26

### Changed

- Tests: this package now runs the seven server tables of `fancy-conformance` 0.70.0 (dev-only), 161 rows, the same ones the Python server runs. No runtime change; nothing to do.

### Fixed

- `Heuristics::heatmap()` returns its cells by row, then column. They came back in the order the samples arrived, so the same data could give a different list. Counts and weights are unchanged. **Nothing to do**, unless your code relied on the arrival order.

## [0.9.0] - 2026-12-25

### Security

- **Secrets in page addresses are no longer stored.** Sites put one-time secrets in the path itself, such as `/reset-password/{token}` or `/invites/accept/{token}`, and these were stored with every ping, event and session. Before anything is written, a path part that follows a word like `reset-password`, `invite` or `verify`, that looks random, or that holds an email address becomes `:token`. This happens on the server, so it covers every collector and pixel version already in use.
- A session's referrer is stored as scheme, host and redacted path. The query string, fragment and any user name are dropped; the whole address used to be kept.
  - **What a host must do:** rows stored earlier are not changed by upgrading. Run `php artisan heuristics:redact-paths --dry-run` to see how many hold such parts (it prints counts, dates and the redacted form, never a stored value), then run it without `--dry-run`. Replacing cannot be undone, and database backups keep the old rows. If you find any, treat links that are still valid as exposed.

### Added

- `php artisan heuristics:redact-paths`, with `--dry-run`, `--site`, `--json` and `--force`.
- `heuristics.paths.redact` (`HEURISTICS_REDACT_PATHS`, on by default) and `heuristics.paths.secret_words`.

### Changed

- **BREAKING: a stored path can differ from the address the browser sent.** `/users/550e8400-e29b-41d4-a716-446655440000` is stored as `/users/:token`, so per-page reports group such pages. Plain numbers and ordinary words are unchanged, and a derived `route_pattern` still shows ids as `:id`. `Heuristics::heatmap()` and the `path` filter of `Heuristics::events()` apply the same rule, so passing the real address still works. If you query the tables yourself with a full address, pass it through `FancyHeuristics\Support\PathRedactor` first.
- The path length limit is measured on the redacted path, so a page with a very long token is now counted instead of refused.

## [0.8.1] - 2026-12-24

### Fixed

- Credentialed JSON collector beacons now reach ingestion: allowed origins are reflected with `Access-Control-Allow-Credentials: true` and `Vary: Origin`, on preflight, successful POST and validation/rate-limit responses. The wildcard configuration permits any request Origin without emitting a literal `*`; denied or absent origins receive no CORS headers. Previously `sendBeacon()` could return true while the browser blocked delivery, so its fetch fallback never ran.
  - **What a host must do:** nothing when using the package's CORS middleware. If you disabled it to manage CORS yourself, ensure your one active CORS layer reflects allowed origins, permits credentials and varies by Origin. Do not enable two layers.
- A pixel ping stores its path without the query string or fragment, as events already did. Nothing to do. Pings stored earlier keep the path they were sent; they leave with the pixel retention window (90 days by default).
- `heuristics:prune --dry-run` no longer counts an old pointer sample twice, under both `pointer` and `events`. Its counts now equal what the prune deletes. Nothing to do; the prune itself always deleted the right rows.
- A wire v2 `eventId` longer than `max_key_length` (128), or one that is not a string, is refused by index as `invalid_event_id`. A long one used to be cut to 128 characters, so two ids with the same start counted as one and the second event was lost. The other events in the batch are still stored. Nothing to do unless you make your own ids longer than that; the browser collector's ids are short.
- `POST {prefix}/pixel` refuses (`422`) a `ts` outside the skew limits events already have: a day ahead, 30 days behind, both in `heuristics.limits`. A far-future ping was stored and never pruned. Nothing to do; the pixel sends the current time. `Heuristics::ping()` itself still accepts any time, for imports.
- `POST {prefix}/pixel` refuses (`422`) a site key, style, mode or path longer than it can store, as `/collect` already did. A database that enforces column lengths answered `500`. The path is measured without its query string. Nothing to do.

## [0.8.0] - 2026-11-19

### Changed

- **BREAKING:** Laravel 13 is the minimum; an app on Laravel 12 or older can no longer install this; upgrade Laravel. On Laravel 13, do nothing.
- Requires `laravel/framework` `^13.0`, because `src/` uses `Illuminate\Foundation`, which ships only in the framework. It moved from `require-dev` to `require`.
- CI: re-pin org third-party allowlist to 2614224
- Tests moved to Pest 5; `orchestra/testbench` removed from `require-dev`. The suite boots a hand-built Laravel app (`tests/TestCase.php`) on in-memory SQLite, and console tests read `Artisan::output()` instead of Mockery-backed expectations. `laravel/framework` is now a direct dev dependency, under the integration-framework carve-out (it used to arrive through testbench). No runtime change; nothing to do.

## [0.7.0] - 2026-11-18

**Nothing to do.** Upgrade before or with `@particle-academy/fancy-pixel` 0.5.0,
whose badge says "Powered by Fancy": this release recognises that wordmark and
still recognises "Powered by Fancy UI", so a site verifies whichever pixel it
carries. No API, schema or wire change. Lab-certified by `pixel-badge-v1`, the
first lab test covering this package, which runs the detector on the wordmark a
real browser rendered.

### Added

- **The detector accepts the new badge wordmark, "Powered by Fancy".** `fancy-pixel`
  renders it from its next release. The old "Powered by Fancy UI" still verifies,
  so sites that carry it keep passing; nothing to do. The new form has to end at
  "Fancy", so "Powered by Fancy Feast" is not read as the badge.

### Changed

- Rebranded the display name to Fancy Dev Kit (for SaaSy Agents) in the README, badge and package description. Package names, the npm scope and URLs are unchanged, so nothing to do.
- **Docs:** `AGENTS.md` added: the guide to using this package (install, its entries on the Fancy MCP catalog server, API essentials, traps). `CONTRIBUTING.md` added for the contributor notes, with `CLAUDE.md` as a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.

## [0.6.0] - 2026-11-08

Upgrade order: this server first, then `@particle-academy/fancy-heuristics-js`
0.4, then `@particle-academy/fancy-pixel` 0.4. This server accepts both wire
formats, so nothing breaks while producers catch up. Run `php artisan migrate`.

### Added

- **Wire format v2** on the same `/collect` route. A batch with
  `schemaVersion: 2` is idempotent by `batchId` (a replay returns the first
  result with `replayed: true` and stores nothing) and each event by
  `eventId`. Events carry a `<domain>.<verb>` `name`, the route name and
  pattern, the page title (kept on `ui.view` only), a structured target
  (`component`, `part`, `instance`, `role`, `target_name`) and bounded
  scalar `props`. New columns on `heuristics_events` and a new
  `heuristics_ingest_receipts` table; old columns are untouched.
- **An event-name registry** (`FancyHeuristics\Support\EventNames`). An
  unregistered name is rejected with `unknown_name`; add your own names in
  `heuristics.names`.
- **`php artisan heuristics:backfill-taxonomy`** maps rows stored before this
  release onto the names, using the same mapping as ingest. `--dry-run`
  reports counts, including how many legacy labels look like container text;
  `--site=` limits it to one site; it asks before writing in production. It
  only touches rows with no name, so a second run changes nothing.
- **`Heuristics::eventNames($site, $range)`** and `by_name` in
  `sessionStats()`.
- **`topPages()` rows carry `title` and `route_pattern`** (the most recent
  seen for the path).
- Ingest receipts are pruned by `heuristics:prune` after
  `retention.receipts_days` (7).
- **`php artisan heuristics:prune`** (and `Heuristics::prune()`) enforces
  retention. `retention_days` was advisory until now: nothing deleted
  anything. Defaults: raw events 90 days, pointer samples 14, pixel pings 90,
  sessions 395 (by last activity). `--dry-run` prints the counts and deletes
  nothing. **What you must do:** schedule it daily if you want the windows
  enforced; until you do, nothing is deleted, exactly as before.
- **Ingest limits** under `heuristics.limits`: events per batch (500), key
  length (128), path length (255), legacy label length (120), `meta` keys (16)
  and bytes (2048), coordinate range, scroll percentage 0 to 100, dwell 0 to 1
  hour, and timestamp skew (1 day ahead, 30 days back).
- **`Heuristics::ingest()`** returns accepted and rejected counts plus
  `errors: [{index, code}]`. `collect()` is unchanged.
- **Optional range** on `sessionStats($site, $range)` and
  `heatmap($site, $path, $grid, $range)`. With no range they behave as
  before.
- An index on `heuristics_events (site_key, session_id, occurred_at)`. Run
  `php artisan migrate`.

### Changed

- **BREAKING (report shape): `topElements()` is rebuilt on the activated
  control.** v2 rows group by component, part, instance, role and name. v1
  rows group by target_id and label and are marked `legacy: true`. Clicks
  with no target are no longer dropped (on the showcase that was every
  click). It used `MAX(label)`, the alphabetically largest label, for each
  group; it no longer does. **What you must do:** nothing if you read
  `target_id`, `label` and `clicks`: they are still there, with `target_id`
  now `''` when there is no target. Read `component`, `part`, `instance`,
  `name` and `legacy` to show the new fields.
- **BREAKING (data): agent clicks are stored as kind `agent`, not `click`,**
  with name `agent.tool` (from the relay) or `agent.act`. They no longer
  count in click totals, Elements or heatmaps. **What you must do:** if a
  report of yours counted agent activity through `kind = 'click'`, read
  `name LIKE 'agent.%'` instead. Run `heuristics:backfill-taxonomy` to apply
  the same change to stored rows.
- v1 events now also get a name and a derived route pattern, and a v1 label
  is copied to `props.legacy_label`. It is never used as a target name.
- **The collect response** is now
  `{ ok, replayed, accepted, rejected, errors }`. `ok` and `accepted` keep
  their meaning, so a client that read them needs no change.
- **BREAKING (public endpoint only): events outside the limits are now
  rejected** instead of stored. That covers a path or label over the bound,
  `meta` that is nested or over its caps, impossible numbers, and a `ts` more
  than a day ahead or 30 days behind the server clock. **What you must do:**
  nothing, unless you post historical events through `/collect`. The facade
  (`Heuristics::collect()` / `record()`) does not apply the skew check, so
  server-side imports keep working.
- **Paths are stored without their query string or fragment**, on every
  path. They carried reset tokens and per-visit state. Per-path reports now
  merge `/a?x=1` and `/a?x=2` into `/a`.
- **Legacy labels have their whitespace collapsed** and are cut to 120
  characters.
- **The session rollup is ordered by timestamp, not by position in the
  batch.** A late beacon from an earlier page now moves the landing page back
  and never overwrites the exit page. Counters are incremented in SQL under a
  row lock, and the events and their rollup are written in one transaction,
  so concurrent batches for one session can no longer lose an increment.
- The heatmap streams its samples in pages instead of loading every row.

### Security

- **Pixel IP hashes are now keyed.** They were a bare SHA-256 of the IP,
  which anyone with the table can reverse by hashing every IPv4 address. They
  are now HMAC-SHA256 under `heuristics.ip_hash_key`, which defaults to the
  app key. If no key exists at all, no hash is stored. Hashes written before
  this release cannot be compared with new ones; prune them with
  `heuristics:prune` once they age out.

## [0.5.0] - 2026-10-27

### Security

- **Pixel verification could be pointed at your internal network (SSRF).**
  `PixelVerifier` fetched each registered site's URL with Laravel's HTTP client
  as given: any scheme the client accepted, any address, and redirects followed
  automatically. Whoever registered a site could make your server send GET
  requests to loopback, RFC 1918, link-local addresses including
  `169.254.169.254` cloud metadata, CGNAT, and IPv6 ULA / link-local or
  IPv4-mapped equivalents. They could do it directly, through a hostname that
  resolves there, or through a redirect. Only pass/fail was exposed, so it was
  blind, but it ran twice daily and on demand.

  Fetches now go through `SafePageFetcher`:
  - http/https only;
  - every resolved address must be public;
  - decimal, octal and hex IPv4 spellings are refused;
  - the connection is pinned to the validated address via `CURLOPT_RESOLVE`,
    which closes DNS rebinding;
  - redirects are followed by hand, at most `verify.max_redirects` (default
    3), and each hop is re-checked and re-pinned;
  - the body is capped on the wire at `verify.max_bytes` (default 2 MB).

  **What you must do:** nothing, unless a registered site legitimately lives on
  a private address, for example a staging host on your LAN. Its verification
  now fails with `fetch refused: …`. To allow it, implement
  `FancyHeuristics\Contracts\PageFetcher` with your own policy and set
  `heuristics.verify.fetcher` to that class, or rebind the contract.

### Added

- `FancyHeuristics\Contracts\PageFetcher`, the seam the verifier fetches
  through, plus `heuristics.verify.fetcher` to select an implementation.
- `FancyHeuristics\Contracts\HostResolver`: DNS resolution for the fetcher,
  rebindable for tests or custom resolution.
- `verify.max_redirects` and `verify.max_bytes` config keys
  (`HEURISTICS_VERIFY_MAX_REDIRECTS`, `HEURISTICS_VERIFY_MAX_BYTES`).

### Changed

- `PixelVerifier`'s constructor takes an optional `PageFetcher` as a second
  argument. Existing `new PixelVerifier($detector)` calls keep working and
  resolve the bound fetcher.

## 0.4.0 — 2026-08-07

### Changed

- **BREAKING — PHP 8.2 is no longer supported.** `require.php` moves from `^8.2` to `^8.4`.

  **What you must do:** on PHP 8.4 or newer, nothing. On 8.2, either upgrade PHP first or stay on the previous release — it keeps working and is unaffected by this.

- **BREAKING — Laravel 11 and 12 are no longer supported.** The framework requirement narrows from `^11.0|^12.0|^13.0` to `^13.0`.

  **What you must do:** on Laravel 13, nothing. On 11 or 12, stay on the previous release until you upgrade the framework.

- CI now tests PHP 8.4 with Laravel 13 only, instead of a matrix spanning versions this package no longer claims to support. A matrix that tests what the manifest forbids is worse than none — it reports green for a combination nobody can install.

### Why

These are the kit 0.5 platform floors. The suite was split across PHP 8.2 and 8.3 with the framework spanning 11–13, so no package could rely on anything newer than its weakest sibling. Every PHP package in the kit takes the same floors at once, so a consumer never has to resolve a mix.

Pre-1.0, so this lands in a MINOR. **No API changed, nothing was removed, nothing was renamed** — only what the package requires.


## 0.3.1 — 2026-07-07

### Fixed

- **cors:** make ingestion OPTIONS routes route:cache-safe (0.3.1)

## 0.3.0 — 2026-07-07

### Added

- built-in CORS for the ingestion endpoints (default on)

## 0.2.2 — 2026-06-12

### Changed

- lead positioning with EUO-not-SEO tagline

## 0.2.1 — 2026-06-12

### Fixed

- **query:** Postgres-safe bounce count (boolean has no = 1 operator)

## 0.2.0 — 2026-06-12

### Added

- sessions + GA-parity queries (acquisition/audience/timeseries/realtime)

## 0.1.0 — 2026-06-05

### Added

- **detector:** match the fancy-pixel loader script signature
- initial fancy-heuristics MVP
