# DelKook Tuner — Phase 2 Setar Pilot Record

- **Status:** implementation complete behind a **default-off** feature flag; public rollout remains disabled. This is an internal pilot surface with synthetic fixtures only until teacher-approved musical data, illustration and copy are reviewed.
- **Session:** `ses_d8892cc9bffeQ2pxjHMx7W70Ki`
- **Branch:** `tuner/setar-pilot-phase2-20261215`
- **Baseline:** merged Phase 1 `3f6b02e8` on `origin/main`
- **Date:** 2026-12-15

## Scope

This change adds the feature-flagged Setar pilot route and accessible Persian RTL presentation on top of the Phase 1 audio engine. It does **not** add a database migration, REST endpoint, navigation entry, production flag enablement, or public rollout.

Delivered:

- `platform/src/Tuner/TunerFeatureFlags.php`: default-off pilot flag (`DZN_TUNER_PILOT_ENABLED` constant, environment, or exact option `dzn_tuner_pilot_enabled = "1"`), with a secret-free source report.
- `platform/src/Tuner/TunerCatalogue.php`: validated read-only teacher-approved catalogue source at `platform/content/tuner/setar-approved.json` (absent by design until approved). Missing, malformed, unreviewed or incomplete data fails closed to an unavailable state. Validates schema, teacher review metadata, one four-string Setar variant with a preselect flag, fixed/reviewed illustration perspective, reviewed copy (rejects mechanical peg instructions), unique mode/preset/revision IDs, stable 1:1 string-to-peg mapping across every preset, teacher-approved bounds/tolerances and resolved frequencies through `TuningMath::validatePresetRevision`. Produces only a public-safe projection without reviewer identities.
- `theme/inc/tuner.php` + `theme/inc/routes.php` + `theme/functions.php`: `/tuner/` is only a route when the pilot flag is on; route-scoped CSS and module script assets enqueue only on that route; pilot responses send `X-Robots-Tag: noindex, nofollow`, `Cache-Control: no-store, private, max-age=0`, `Referrer-Policy: same-origin`, `X-Frame-Options: SAMEORIGIN`, CSP `frame-ancestors 'self'`; the pilot has no canonical and does not touch the existing protected route list or canonical ownership. Existing routes and canonical tests remain unchanged.
- `theme/template-parts/tuner/pilot.php`: unavailable fail-closed state with no microphone/audio controls, or the approved pilot view with:
  - Setar preselected (only instrument), separate **دستگاه یا آواز** (mode) and **کوک** (preset) selectors;
  - all four target notes shown before listening, fixed-do Persian labels including written `دیز، بمل، کرن، سری، بکار`;
  - responsive fixed-orientation SVG stage isolated with `dir="ltr"` inside the RTL page, four non-overlapping string/peg regions mapped 1:1 via stable `data-unit-id` / `data-peg-id`, and four large keyboard-operable list buttons selecting the same units;
  - main selected string note, reference-tone button, clear start/stop listening control, distinct live microphone statuses, draft teacher-review guidance (`سیم انتخاب‌شده را به‌تنهایی به صدا درآورید` and `سیم و گوشی مشخص‌شده را بررسی کنید`), Persian progress (`۰ از ۴ سیم کوک شده`), `بازبینی همهٔ سیم‌ها`, and a hidden read-only advanced panel with LTR-isolated target/measured Hz, octave and cents;
  - polite live region for meaningful announcements at a controlled rate.
- `theme/assets/js/tuner/pilot-model.js`: pure browser model validating the projection, sharing fixed-do labels and server/browser frequency agreement, separating mode from preset, clearing an incompatible preset so a fresh explicit preset selection is required, and enforcing the stable variant map.
- `theme/assets/js/tuner-pilot.js`: module entry driving the existing Phase 1 `TuningSession`, `CaptureController`, `ReferenceTonePlayer`, `analyzeSignal`, `analyzeSpectralPeaks`, and self-hosted Pitchy adapter. It keeps capture/detector/tuning/reference/presentation boundaries, stops capture on preset revision changes, stops overlapping reference playback on target/mode changes, resets pending evidence through the session, announces controlled transitions, syncs all selectors/highlights/statuses, preserves valid progress across unit changes and recheck, and stops audio on `pagehide`/background. Reference tone works without microphone permission.
- `theme/assets/css/tuner-pilot.css`: RTL layout using theme tokens, fixed-orientation stage, visible keyboard focus, large touch regions, and text+colour status cues.
- Synthetic fixtures only:
  - `platform/tests/fixtures/tuner-setar-pilot-draft.json` — explicitly synthetic developer fixture (two modes, two presets in one mode, four mapped units, koron/sori/sharp labels) for automated tests; never loaded automatically and excluded from production packaging.
  - `platform/tests/fixtures/tuner-setar-pilot-projection.json` — server-generated public-safe projection fixture; Node tests assert parity with server resolution.
- Tests:
  - `platform/tests/tuner/pilot-model.test.mjs`,
  - updated `platform/tests/tuner/tuning-math.test.mjs` with Persian fixed-do/accidental cases,
  - `platform/tests/tuner-feature-flags-unit.php`,
  - `platform/tests/tuner-catalogue-unit.php`,
  - `platform/tests/tuner-pilot-unit.php`,
  - `platform/tests/tuner-pilot-contract.php`.

No production deploy is required or dispatched for this pilot-only PR; production continues serving its existing main build with the flag absent/off.

## Flag operation and rollback

- Default is off. With the flag absent/off: `/tuner/` is not a route (normal 404), no tuner CSS/JS is enqueued, no navigation link exists, and the template is not reachable. There is no database table or option created by this change.
- For an internal staged test only, set `DZN_TUNER_PILOT_ENABLED=1` (or environment `DZN_TUNER_PILOT_ENABLED=1`, or application option `dzn_tuner_pilot_enabled` exact string `"1"`). Do not enable on the public production host until the teacher-approved catalogue/illustration/copy and Phase 2 exit evidence are complete.
- Rollback: set the flag off/remove the option; route, assets and nav disappear immediately with no schema/data cleanup. If necessary, revert the Phase 2 commit.

## Validation (synthetic only; host environment)

All checks are offline and synthetic. Real Setar recordings, teacher-approved musical preset data/artwork/copy, and real-device testing remain blocked and are not claimed.

- `node --test --test-timeout=15000 platform/tests/tuner/*.test.mjs` — 62 tests pass (Phase 1 modules + pilot model + Persian labels).
- `node platform/tests/tuner/phase1-benchmark.mjs` — synthetic benchmark passes at 48 kHz and 44.1 kHz (unchanged from Phase 1).
- `php platform/tests/tuner-tuning-math-unit.php` — OK (shared math + fixed-do labels).
- `php platform/tests/tuner-feature-flags-unit.php` — OK (default off/source/option exact-1).
- `php platform/tests/tuner-catalogue-unit.php` — OK (validation, fail-closed, projection parity, stable mapping).
- `php platform/tests/tuner-pilot-unit.php` — OK (flag gating, assets gating, title/canonical, rendered approved/unavailable states, Persian copy, no mechanical instructions).
- `php platform/tests/tuner-pilot-contract.php` — OK.
- `tools/ci/check.sh doctor`, `tools/ci/check.sh lint`, `git diff --check` — see PR record for exact head results.
- Existing targeted contracts/units (`pwa-shell-*`, `seo-virtual-route-canonical-*`) — run in CI and recorded on the PR.

## Blocked evidence and owners

| Item | Status | Owner |
|---|---|---|
| Teacher-approved Setar musical data (approved modes/presets/revisions, actual strings-to-pegs mapping, approved tolerances/ranges, reference pitch policy) | **Blocked** — only synthetic fixture exists; production approved file absent by design | Setar teacher + Academy musical owner |
| Teacher-verified Setar SVG perspective/string-to-peg illustration | **Blocked** — draft generic four-string SVG only; requires approved artwork/review metadata before enabling | Setar teacher + design owner |
| Teacher-reviewed Persian guidance copy (draft copy implemented; teacher sign-off required) | **Blocked** — draft copy recorded in fixture/theme for review | Setar teacher + Academy content owner |
| Consented real Setar recordings for all four strings + calibrated ground-truth tuner measurements | **Blocked** — no real audio used or claimed; Phase 1 synthetic only | Academy operations + teacher |
| Real device matrix (iPhone Safari, installed iPhone PWA, Android Chrome/PWA, desktop matrix; permission denial/backgrounding/interruption/Bluetooth/network loss) | **Blocked** — not run in this host environment (no Docker/device access) | QA/device owner |
| Internal staging flag enablement and beginner usability session | **Blocked** — requires staging access and above approvals | Release owner/operator + Academy owner |

## Phase 2 exit assessment

- Flag-off route/asset isolation: **verified locally** by unit/contract tests.
- Four physical strings/pegs approved by teacher: **blocked** (synthetic only).
- Safety/lifecycle tests: **verified locally** via automated Phase 1 module tests + pilot unit/contract; real-device verification remains blocked.
- Beginners complete/recheck with approved copy: **blocked** pending approved catalogue/illustration/copy and staging pilot.
- Public rollout: **not started and disabled**; Phase 3 remains gated on Phase 2 exit evidence.
