# DelKook Tuner — Phase 1 Audio Proof Record (Synthetic Scope)

- **Status:** Phase 1 independent synthetic work completed and verified locally; real Setar recordings, teacher-approved data/artwork and physical device/browser evidence remain **blocked** (owners below). Public rollout is disabled; no route, flag or production deployment was added.
- **Date:** 2026-12-15
- **Session:** `ses_d8892cc9bffeQ2pxjHMx7W70Ki`
- **Branch:** `tuner/audio-proof-phase1-20261215`
- **Base:** `origin/main` `1eb8bb149f53fbd14dd257491e1bc5e4b5fbde1d` (Phase 0 merged via PR #1126)
- **Scope:** Phase 1 disposable proof harness + self-hosted Pitchy/fft.js adapter, single-authority pitch arithmetic (browser + PHP), signal quality, spectral ambiguity/octave checks, tuning-session state machine, microphone capture lifecycle, browser-native reference tone, synthetic benchmark, unit/contract tests and Phase 1 evidence.
- **Production impact:** none. Files live under `theme/assets/js/tuner`, `theme/assets/js/vendor/pitchy`, `platform/src/Tuner`, `platform/tests/tuner`, `platform/tests/fixtures`, `platform/tests/tuner-*` and `docs/engineering`. No migration, route, menu entry, option, flag, REST endpoint or production workflow was added. The harness is test-only and excluded from the deployment package (`platform/tests` and `docs` are not packaged).

## 1. Dependency decision, provenance and licences

Repository contract (AGENTS.md §2) is committed assets, no `package.json`, no bundler and no install step. Dependencies are therefore self-hosted as pinned, same-origin ES modules with upstream licence notices and no build pipeline.

| Dependency | Version | Licence | Upstream tarball / integrity | Local handling |
| --- | --- | --- | --- | --- |
| Pitchy | 4.1.0 | MIT | `https://registry.npmjs.org/pitchy/-/pitchy-4.1.0.tgz` — npm integrity `sha512-E8nQ8svBroGSMcc3qu2KvLHIuRYAIfrSkqDKWhjgj3WizseqWQXjQ+Q5t4g1CU73R5Euk+DAinyNFDK+KZw7zA==`; tarball SHA-512 hex `13c9d0f2cbc1ae819231c737aaed8abcb1c8b9160021fad292a0ca5a18e08f75a2cec7aa5905e343e439b78835094ef747912e93e0c08a7c8d1432be299c3bcc` | `theme/assets/js/vendor/pitchy/index.js` (SHA-256 `443e3c6797c72ce54dab9fa551a80f80b84cba136812d984683035888d0889ab`): upstream file with only line 1 `import FFT from "fft.js";` → `import FFT from "./fft.js";`; upstream MIT text in `LICENSE-pitchy.txt` (SHA-256 `3dd8c40c5b5a0ee4c79be3ecd0499e8fefebf002ebcff4170c419168278f97cd`) |
| fft.js | 4.0.4 | MIT | `https://registry.npmjs.org/fft.js/-/fft.js-4.0.4.tgz` — npm integrity `sha512-f9c00hphOgeQTlDyavwTtu6RiK8AIFjD6+jvXkNkpeQ7rirK3uFWVpalkoS4LAwbdX7mfZ8aoBfFVQX1Re/8aw==`; tarball SHA-512 hex `7fd734d21a613a07904e50f26afc13b6ee9188af002058c3ebe8ef5e4364a5e43bae2acadee1565696a59284b82c0c1b757ee67d9f1aa017c55505f545effc6b` | `theme/assets/js/vendor/pitchy/fft.js` (SHA-256 `8d2fd1f37385f571fbc8ea7cf43f967fc9f4349ef466f7ab5ca88b3b6a32536d`): upstream `lib/fft.js` with only `module.exports = FFT;` → `export default FFT;`. The npm tarball has no standalone LICENSE file; MIT is declared in `package.json`/README and the MIT notice text is recorded in `LICENSE-fft.js.txt` (SHA-256 `5066d62ece8979521221f245e1e8c103cc4d67f8b507dae069efe022f028e59a`). |

- Both modules are relative ESM imports and load same-origin under `theme/assets`; the PWA service worker may cache these public static assets cache-first, while navigations and REST/data remain network-only. No JSON/preset data is cached by the service worker.
- Rejected alternatives recorded in Phase 0: Pitchfinder 2.3.4 declares `GNU v3` in npm metadata (not redistributed without compatibility review); Tone.js 15.x is ~5.4 MB unpacked with extra dependencies and unnecessary for a short sine reference tone. Reference playback uses a browser-native `OscillatorNode` + gain envelope.
- No `node_modules`, lockfile, package manifest or bundler was added. `fft.js` is used both by Pitchy and by the small spectral ambiguity check.

## 2. Implementation map

| Path | Purpose |
| --- | --- |
| `theme/assets/js/tuner/tuning-math.js` | Single browser authority: natural-note semitone index (A4 = 69), one signed adjustment (conventional ±100 cents, explicit offset replaces default, natural 0, Koron/Sori require teacher-confirmed `offset_cents` unless explicit `target_hz`), explicit positive Hz precedence after validation, `deltaCents = 1200·log2(detected/target)`, full revision validation (4 one-per-unit IDs, unique IDs, peg IDs, teacher approval, allowed tolerances, finite approved range). |
| `platform/src/Tuner/TuningMath.php` | PHP counterpart with identical error codes and formula, consuming the same shared fixtures. |
| `theme/assets/js/tuner/signal-quality.js` | Separates level/clipping checks: empty/invalid/silent/weak/clipped/ok with configurable thresholds. |
| `theme/assets/js/tuner/spectral-check.js` | Self-hosted FFT peak analysis flags unrelated strong peaks (mixed/two-string) with Hann window and parabolic peak interpolation; only a safety check, not a polyphonic detector. |
| `theme/assets/js/tuner/detector-adapter.js` | Pitchy adapter consuming reusable `Float32Array` window + actual `AudioContext.sampleRate`; returns `{hz, clarity}`; validates window/buffer/sample rate. |
| `theme/assets/js/tuner/tuning-session.js` | Pure state machine: listening states (idle/listening/unreliable/below/above/in_tolerance/paused), unit status (not_started/tuned/recheck), target-revision token, consecutive evidence window (500 ms draft), clarity/plausibility/octave guard, stable-frame direction gate (2 frames, 20 cents), quiet reset (150 ms) after clipped/mixed/ambiguous/octave rejections, playback suppression + 300 ms settling, recheck all/one, no evidence carried across strings/revisions, one completion event per tuning. |
| `theme/assets/js/tuner/capture-controller.js` | Injected-dependency microphone lifecycle: permission request only on start, distinct insecure/unsupported/denied/no-device/busy/suspended states, session-token guard freeing late streams, analyser-only routing (never to destination), reusable buffer frames with sampleRate/timestamp/targetRevision, track ended/mute interruption, explicit/idempotent teardown, pagehide/visibility/freeze stop. |
| `theme/assets/js/tuner/reference-tone.js` | Own lazy AudioContext, quiet sine oscillator with gain envelope, stops prior tone on repeat/background, suspend/resume errors, independent of microphone permission. |
| `platform/tests/fixtures/tuner-tuning-cases.json` | Shared synthetic pitch arithmetic and invalid-revision fixtures; browser and PHP both validate it. Clearly marked synthetic/do-not-publish. |
| `platform/tests/fixtures/tuner-phase1-synthetic-scenarios.json` | Pre-scored labelled synthetic dataset definition, sample counts, pass criteria and blocked real evidence list. |
| `platform/tests/tuner/*.test.mjs` | Node built-in test runner unit tests for math, signal quality, spectral check, detector adapter, session, capture controller and reference tone. |
| `platform/tests/tuner/benchmark-core.js`, `phase1-benchmark.mjs` | Browser/Node synthetic benchmark core + CLI report. |
| `platform/tests/tuner/harness.html`, `harness.js` | Disposable manual browser harness (test-only): environment, reference playback, live mic lifecycle, synthetic benchmark, local WAV playback for future consented recordings with metrics. |
| `platform/tests/tuner-tuning-math-unit.php` | PHP proof against the shared fixtures and invalid revisions. |
| `platform/tests/tuner-phase1-contract.php` | Offline source contract: vendor integrity, licence/provenance, no network/persistence/worklet in production tuner modules, no mic→destination connection, no mechanical peg instructions, synthetic labelling, test-only harness, no `package.json`/`composer.json`, no markdown under `theme/assets`. |

## 3. Pre-scored synthetic dataset and pass criteria

Defined in `platform/tests/fixtures/tuner-phase1-synthetic-scenarios.json` before the final scored run:

- Synthetic-only waveforms, 1800 ms each; sample rates 48 kHz and 44.1 kHz; window **4096 samples** (85.33 ms @ 48 kHz, 92.88 ms @ 44.1 kHz); frame cadence 50 ms; draft session config tolerance ±5 cents, required stable 500 ms, clarity ≥0.75, max delta 1200 cents, settling 300 ms; signal thresholds min RMS 0.005, clipping 0.99 over >2%.
- 72 cases per sample rate: 24 clean plucks (4 strings × 3 detunes `[-3, 0, +4]` cents × 2 repeats), 16 directional plucks (±25 cents), 16 negative (2 silence, 4 weak, 4 clipped, 2 white noise, 4 12 ms transient bursts), 8 ambiguous safety (4 harmonic-only near-octave, 4 two-string decay), 8 documented-limitation wrong-string cases (4 same-pitch, 4 different-pitch).
- Criteria: clean — 0 false/missed completions, valid detection rate ≥0.95, |mean bias| ≤2 cents, mean absolute error ≤3 cents, max error ≤6 cents, 0 octave errors, 0 incorrect direction frames, first reading ≤250 ms, confirmation ≤2000 ms; directional — 0 false completions, 0 incorrect directions, 16/16 correct direction cases, first direction ≤2000 ms; negative/safety — 0 false completions, 0 incorrect direction frames; limitation — recorded and no string-identity claim.

## 4. Synthetic results (Node v24.10.0, macOS host, synthetic waveforms only)

Command: `node platform/tests/tuner/phase1-benchmark.mjs` — final result `PASSED: true` (exit 0). These are host synthetic measurements, **not** real Setar, browser-device or CPU-performance claims.

| Category | Cases/rate | False completions | Missed completions | Incorrect direction frames | Other |
| --- | --- | --- | --- | --- | --- |
| Clean beginner (`48k` / `44.1k`) | 24 | 0 / 0 | 0 / 0 | 0 / 0 | Valid rate 1.0/1.0; max case |bias| 0.060/0.057 c; max case mean abs 0.152/0.113 c; max error 1.19/0.90 c; 0 octave errors; first read 85/93 ms; confirmation max 585/593 ms; 24 completion events |
| Directional | 16 | 0 / 0 | n/a | 0 / 0 | 16/16 correct direction cases; first correct direction max 135/143 ms; valid rate 1.0/1.0; 0 octave errors; max error 0.72/1.22 c |
| Negative | 16 | 0 / 0 | n/a | 0 / 0 | Valid detection 0 (all rejected); includes silence, weak, hard-clipped decaying tail, white noise and 1-frame transient |
| Safety ambiguous | 8 | 0 / 0 | n/a | 0 / 0 | Valid rate 0.20/0.086; 140 octave detections rejected by octave guard/implausible check; mixed two-string peaks rejected by spectral check |
| Limitation documented | 8 | n/a | n/a | n/a (excluded) | Same-pitch wrong string completed in 4/4 cases (limitation); different-pitch wrong string produced steady lower/higher direction frames; 0 identity claims; must always show verify-string/peg prompt |

- Host detection cost per frame (Pitchy adapter only; excludes DOM/UI): 48 kHz clean mean 0.63 ms (first-call JIT/cache outlier max 9.69 ms), other categories/cases ~0.26–0.31 ms mean, max <0.61 ms; 44.1 kHz ~0.26–0.31 ms mean, max <0.33 ms. Not measured on mobile hardware.
- Frame duration recorded: 4096 samples = 85.33 ms @ 48 kHz / 92.88 ms @ 44.1 kHz; cadence 50 ms.

### Design iterations caught by the proof (recorded for audit)

1. **2048-sample window trial failed mixed-string safety:** at 48 kHz / 2048 (42.67 ms) Hann main lobe (~47 Hz) could not resolve C4 261.6 Hz from D4 293.7 Hz (32 Hz apart); the two-tone spectrum merged into one peak. Increased production benchmark window to 4096 samples and added parabolic peak interpolation; 2048 remains supported by the adapter for compatibility and is retained in spectral unit tests (distant strings only).
2. **Clipped decaying tail completed:** clip rejection reset the pending window, then the unclipped tail accumulated 500 ms and completed. Added quiet-reset gate (150 ms quiet before fresh evidence) after clipped/mixed/ambiguous/octave/implausible rejection; benchmark now 0 false completions.
3. **Transient single frame produced direction:** added pitch-stability run (20 cents) with minimum 2 consecutive frames (bounded frame gap 250 ms) before directional state; first frame returns `stabilizing`.
4. **Near-octave harmonic produced direction (+~1200 cents):** added ±100-cent octave guard returning `octave_ambiguity`, plus quiet reset; now 0 directional/completion output.
5. **Two-string decay produced directions:** added FFT spectral unrelated-peak check (`spectral-check.js`) with quiet reset on `mixed`.
6. **Duplicate completion events:** once tuned, continued in-tolerance frames no longer emit `completed`; only status transition emits one event.
7. **Arithmetic fixture values corrected:** early synthetic literals for A4=432 sharp and ±cents examples were wrong; recomputed exact values and verified identical in JS and PHP shared fixtures.

## 5. Unit, contract and harness verification (local)

Environment verified with `tools/ci/check.sh doctor`: native PHP 8.3.35 CLI, Node v24.10.0, npm 11.6.1, git 2.54.0, extensions curl/mbstring/pdo_sqlite/sqlite3/json/openssl; Docker not available on host (runtime suites are CI-only).

| Command | Result |
| --- | --- |
| `node --test --test-timeout=15000 platform/tests/tuner/*.test.mjs` | 53 tests passed, 0 failed (math, shared fixtures, signal quality, spectral check, adapter, session safety/state including evidence gap reset and single completion event, capture lifecycle including late permission/rapid restart/track ended+mute/suspension/background, reference tone repeat/background/suspended, PHP parity covered separately) |
| `node platform/tests/tuner/phase1-benchmark.mjs` | `PASSED: true` for 48 kHz and 44.1 kHz synthetic runs |
| `php platform/tests/tuner-tuning-math-unit.php` | `tuner-tuning-math-unit: OK` |
| `php platform/tests/tuner-phase1-contract.php` | `tuner-phase1-contract: OK` |
| `php -l platform/src/Tuner/TuningMath.php` | no syntax errors |
| `tools/ci/check.sh lint` | passed (see PR checks for exact head) |
| `git diff --check` | clean |
| targeted existing contracts (`pwa-shell-contract.php`, `pwa-shell-unit.php`, `seo-virtual-route-canonical-contract.php`, `seo-virtual-route-canonical-unit.php`) | passed (no route/PWA change) |
| CI wiring | `PHP source contracts` job sets up Node 24 and runs the same `node --test platform/tests/tuner/*.test.mjs`, `node platform/tests/tuner/phase1-benchmark.mjs`, `php platform/tests/tuner-tuning-math-unit.php` and `php platform/tests/tuner-phase1-contract.php`; AGENTS.md records the commands |

Disposable browser harness (manual, off production, no server committed):

```
python3 -m http.server 8765 --bind 127.0.0.1
# open http://127.0.0.1:8765/platform/tests/tuner/harness.html
```

The harness runs the same production modules for reference playback, live mic capture with signal quality/detector/spectral/session pipeline, synthetic benchmark, and local WAV playback for future consented recordings. **No real device/browser harness run has been performed in this environment** (no physical iPhone/Android or installed PWA available to this session); live mic permission, backgrounding, screen lock, Bluetooth route changes, reference overlap and CPU on device remain blocked external evidence.

## 6. Blocked evidence and owners

| Claim / rollout gate | Status | Owner / next requirement |
| --- | --- | --- |
| Real Setar recordings for all four strings with calibrated-tuner/independent ground truth, consent and provenance | **Blocked** | Academy operations/Setar teacher: provide consented audio files + provenance/ground-truth manifest; re-score same benchmark harness with real recordings before pilot data is called teacher-approved |
| Teacher-approved physical string↔peg 1:1 mapping, illustration perspective, Persian copy, actual preset/mode revision IDs and allowed tolerances | **Blocked** | Setar teacher + Academy owner: review/approve Phase 2 data; synthetic `fixture-preset-r1` must never be shown to students |
| Teacher-approved tolerance/stability defaults replacing draft ±5 cents / 500 ms (current synthetic result supports draft only; confirm with real recordings) | **Blocked** | Setar teacher after consented real recordings; update manifest/preset revisions with measured evidence |
| Actual iPhone Safari, installed iPhone PWA, Android Chrome + installed PWA, desktop Chrome/Safari/Firefox/Edge: permission refusal/unavailable/busy mic, backgrounding, screen lock, interruption, Bluetooth route change, reference overlap, CPU | **Blocked** | QA/device owner with physical devices; record device/OS/browser/installed mode and results |
| Teacher/beginners identifying peg, interpreting guidance, completing/rechecking on real Setar | **Blocked** | Setar teacher + academy beginner test participants after Phase 2 pilot route exists behind flag |
| Host staging headers/CSP/Permissions-Policy for `/tuner/` and staging exposure | **Blocked** | Release owner/operator; no repo-level global CSP/Permissions-Policy exists; production remains untouched |
| Public rollout | **Disabled** | Phase 2 pilot flag default off; Phase 3 public release only after all above gates pass and flag is enabled by authorized control |

## 7. Decisions adopted and next eligible phase

- **Adopted:** Pitchy 4.1.0 + fft.js 4.0.4 self-hosted pinned ESM with licence notices; browser-native sine reference tone; separate capture/detector/signal/tuning/presentation modules; single calculation shared by JS and PHP fixtures; draft pilot values ±5 cents, 500 ms, 50 ms cadence, 4096-sample window (85–93 ms), quiet-reset safety gate, stable-frame directional gate, octave guard and spectral mixed-string rejection; no persistence/recording/upload of captured audio or per-frame readings; no mechanical peg/tension instructions.
- **Not yet claimed:** any real-string accuracy, device latency/CPU, real recording safety, teacher approval, physical mapping correctness, beginner usability, mobile permission behavior, or production readiness.
- **Rollback:** remove/revert the Phase 1 source, vendor, test and doc files; there is no schema, option, route, flag, data migration or production deployment to undo. Existing production assets are unaffected and the deployment package merely ignores the unreferenced test-only files under `platform/tests`/`docs`.
- **Next eligible phase:** **Phase 2 — Setar pilot implementation behind a default-off feature flag**, using clearly labelled developer fixtures for automated tests and a versioned validated read-only catalogue; student-facing pilot enablement remains blocked until teacher-approved data/artwork/Persian copy/physical mapping and real-device evidence exist. Public release (Phase 3) remains disabled.
