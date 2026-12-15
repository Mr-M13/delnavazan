# DelKook Tuner — Phase 2 pilot review fixes (2026-12-15)

Status: review-fix evidence for the default-off Setar pilot. **Not a public launch.**
Baseline: `origin/main` `701f28f1dc6b463acb185a7f4f5165e0fdcfc924`.
Branch: `tuner/pilot-review-fixes-20261215`.
Session: `ses_d8892cc9bffeQ2pxjHMx7W70Ki`.
Scope: repository code, server-only approved-catalogue loading, regression tests and
documentation. No production write and no public rollout.

## Review findings corrected

| Finding | Correction | Regression evidence |
| --- | --- | --- |
| Spectral check compared the measured tone with the selected target instead of the measured fundamental, falsely flagging clean tones far from target as mixed. | New shared `theme/assets/js/tuner/frame-analyzer.js` performs signal/clipping screen, Pitchy detection/clarity validation, then spectral scoring against the **measured** fundamental. Pilot, benchmark and test-only harness all call this one pipeline. The pilot skips analysis during reference playback and settling. | `frame-analyzer.test.mjs` (clean tone ±100 cents from target is not mixed; two-string rejection; weak/clipped/silent rejected before detector; low clarity and detector errors fail closed). Synthetic benchmark passes at 48 kHz and 44.1 kHz. |
| Completion accepted sparse frames across a 600 ms gap (default gap 750 ms) and did not enforce a minimum accepted frame count, monotonic timestamps, measured-frequency bounds or fresh evidence. | `TuningSession` defaults now align to the 50 ms cadence: `maxEvidenceGapMs: 150`, `minEvidenceFrames: 4`. Repeated and backwards timestamps are rejected; pending evidence resets on gaps, instability, invalid/paused/playback frames and target changes. Approved frequency bounds are checked before direction/completion, with optional tighter per-unit `min_hz`/`max_hz` validated inside the revision's approved range. Out-of-range readings get a neutral Persian re-pluck message. Fresh onset/quiet-to-valid evidence is required after start, unit change, preset/revision change, reference playback and recheck; an ongoing tone cannot advance progress. | `tuning-session.test.mjs` (23 tests), `tuning-math.test.mjs`, `tuner-tuning-math-unit.php`, `pilot-model.test.mjs`; `TunerCatalogue.php` projects unit bounds. |
| Capture teardown during a pending `AudioContext.resume()` left tracks and context alive, and async/context events could affect a newer session. | `CaptureController` records provisional stream/context ownership immediately after permission; `stop`, `pagehide`, `visibilitychange`/freeze and teardown synchronously stop tracks and close the context even while resume is pending. Generation tokens guard late permission, resume and context events. Track `ended`/`muted` and context `suspended`/`interrupted`/`closed` interrupt the session. | `capture-controller.test.mjs` (deferred resume stop/pagehide, context state changes, stale stream cleanup, lifecycle). |
| Backgrounding stopped the reference tone but retained its AudioContext; mic listening intent could be lost during settling. | `ReferenceTonePlayer` closes its context on background/pagehide/freeze and on suspended/interrupted/closed context state, then opens a fresh context on the next user gesture. Stale pending resumes cannot play. The pilot keeps microphone listening intent separate from reference playback/settling so evidence resumes after the settling period; reference remains usable without microphone permission. | `reference-tone.test.mjs` (background close and fresh next play, pagehide during deferred resume, suspended recovery, stale context handler). |
| Catalogue projection forwarded arbitrary target fields, accepted reordered unit→peg presentation across presets, and exposed approved data in a static JSON location. | `TunerCatalogue` copies only an explicit target allowlist, rejects reordered/mismatched unit-to-peg mappings across presets, caches one validated snapshot per request, and defaults to a server-only `platform/content/tuner/setar-approved.php` wrapper (JSON remains supported only for reviewed server-side/test fixtures). `platform/content/tuner/.htaccess` denies direct web access. No approved file is shipped in this PR; absence fails closed with no controls or microphone request. | `tuner-catalogue-unit.php` (default `.php` path, wrapper + cache, extra fields stripped, reordered mapping rejected, projection fixture exact match), `tuner-pilot-unit.php`, `tuner-pilot-contract.php`. |
| Pilot DOM/state drift: stale selected unit, labels/ARIA not refreshed on preset change, controls rebuilt every frame, stale direction/status, completion absent, inconsistent ستار/سه‌تار naming. | `tuner-pilot.js` aligns model, session and capture target token to one selected unit, preserves the selected unit across preset revisions when present, clears progress/labels/direction/advanced metrics when a mode invalidates a preset, updates static labels/ARIA only when their key changes, rebuilds select options only on mode/preset changes, disables controls visibly and semantically, and clears stale direction on stop/recheck/preset. Added a distinct all-tuned Persian completion region cleared by recheck/preset change. Fixed copy consistently uses «سه‌تار» and «کوک‌سنج سه‌تار». | `tuner-pilot-unit.php`, `tuner-pilot-contract.php`, `pilot-model.test.mjs`. |

The pilot remains conservative about signal identity: it never claims to identify the
string from sound, never emits mechanical peg-turn instructions, and continues to ask the
learner to verify the highlighted string and peg. Same-pitch wrong-string frames remain a
recorded limitation rather than an identity claim.

## Commands and local results (host)

Environment: macOS host, PHP 8.3.35 CLI, Node v24.10.0, Docker not available.

- `tools/ci/check.sh doctor` — OK (expected extensions present; Docker not available).
- `tools/ci/check.sh lint` — OK: `php -l` 1889 tracked PHP files and whitespace clean.
- `node --test --test-timeout=15000 platform/tests/tuner/*.test.mjs` — 84 tests pass, 0 fail.
- `node platform/tests/tuner/phase1-benchmark.mjs` — PASSED true (synthetic only; 48 kHz and 44.1 kHz).
- `php platform/tests/tuner-tuning-math-unit.php` — OK.
- `php platform/tests/tuner-feature-flags-unit.php` — OK.
- `php platform/tests/tuner-catalogue-unit.php` — OK.
- `php platform/tests/tuner-pilot-unit.php` — OK.
- `php platform/tests/tuner-pilot-contract.php` — OK.
- `php platform/tests/tuner-phase1-contract.php` — OK.
- `php platform/tests/pwa-shell-contract.php` / `pwa-shell-unit.php` — passed.
- `php platform/tests/seo-virtual-route-canonical-contract.php` / `-unit.php` — passed.

No workflow or `AGENTS.md` change is added in this PR: the existing PR gate already runs
the `platform/tests/tuner/*.test.mjs` glob and the existing tuner PHP units/contracts.
The synthetic benchmark and Node/PHP tests run natively; Docker runtime suites remain
CI-only. CI results at the exact PR head are recorded in the pull request.

## Deliberately not verified / blocked (owner)

| Evidence | State | Owner |
| --- | --- | --- |
| Teacher-approved real Setar catalogue, reviewed illustration perspective and Persian copy | Blocked — no approved `platform/content/tuner/setar-approved.php` exists; synthetic developer fixtures stay in `platform/tests/fixtures` and are never published. | Setar teacher / Academy owner |
| Real four-string Setar recordings against calibrated independent tuner ground truth, measured tolerances and confirmation windows | Blocked — synthetic scenarios only. | Academy operations + Setar teacher with consent |
| Physical iPhone Safari/installed PWA, Android Chrome, desktop matrix, mic denial/interruption/backgrounding/Bluetooth-route changes with a real instrument | Blocked — no device/audio lab evidence. | QA/device owner |
| Unlisted signed-out HTTPS test page enabled by pilot flag | Not deployed by this PR; pilot flag remains default off, route is non-indexable/no-store and unreachable when off. Production URL/build SHA cannot be reported until an authorized merge and release path enables it. | Release owner / operator |
| Public `/tuner/` launch, indexing, analytics events and PWA offline public session validation | Pending Phase 3 gate; not started. | OpenCode + release owner |

## Rollback

- Keep `DZN_TUNER_PILOT_ENABLED` (and option `dzn_tuner_pilot_enabled`) unset/false: no
  `/tuner/` route, no route assets and no navigation entry.
- If enabled for an internal test, disable the flag first; this immediately removes the
  route and its assets without a data migration (no schema change in this PR).
- Code rollback is a normal revert of the merge commit on `main`. No production deployment
  was dispatched for these review fixes.
