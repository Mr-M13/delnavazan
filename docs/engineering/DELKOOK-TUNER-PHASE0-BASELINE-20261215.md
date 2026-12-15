# DelKook tuner — Phase 0 discovery and technical baseline

Status: **Phase 0 discovery complete; implementation not started; public rollout disabled.**
Point-in-time record for 2026-12-15. This document is not approval to publish the tuner.

- Branch: `tuner/setar-phase0-baseline-20261215`
- Baseline: `origin/main` `46d87813752e52e012350b8441eb2786183f21d4` (2026-12-15)
- Session: `ses_d8892cc9bffeQ2pxjHMx7W70Ki`
- Worktree: `/Users/hamed/Projects/delnavazan-wt/tuner-phase0-20261215`
- Scope of this PR: documentation plus one offline plan-proof script. No production code,
  route, asset, migration, workflow, or production state changes.

The attached product requirements document was not present in the workspace or conversation.
The execution brief and its embedded product contract are the requirements source for this
baseline.

## 1. Verified environment and repository baseline

| Item | Verified value |
| --- | --- |
| Repository | `https://github.com/Mr-M13/delnavazan.git` |
| Base commit | `46d87813752e52e012350b8441eb2786183f21d4` |
| Host checks | PHP 8.3.35 CLI, Node v24.10.0, git 2.54.0; `tools/ci/check.sh doctor` OK |
| PHP extensions | `curl`, `mbstring`, `pdo_sqlite`, `sqlite3`, `json`, `openssl` |
| Tracked PHP files | 1859 |
| Docker | Not available on this host; runtime suites remain CI-only |
| Package/build system | None. No `composer.json`, `package.json`, bundler or compiled-asset pipeline |
| Primary worktree | Another session's branch with uncommitted work; untouched |

The repository rules in `AGENTS.md` v3.0 were read and acknowledged. The working branch is
isolated in a separate worktree. The canonical PHP version is 8.3; assets are committed as-is.

## 2. Verified integration points

### 2.1 Virtual routes and response headers

Verified in `theme/inc/routes.php`:

- `dzn_theme_route()` resolves virtual paths from an explicit route list: `booking`, `login`,
  `dashboard`, `student-portal`, `teacher-portal`, `teacher-invitation`,
  `student-account-claim`, `admin-operations`, `recording-and-research`, `music-classroom`;
  `/enrol` aliases to `booking`. There is no `/tuner/` route today.
- `dzn_theme_virtual_route_document_title` only maps `booking` and
  `recording-and-research`; `dzn_theme_virtual_route_canonical` only emits canonicals for
  `booking` → `/enrol/` and `recording-and-research` → self. A public tuner route in Phase 3
  needs its own title/canonical mapping and updated SEO contract/unit expectations.
- `dzn_theme_render_virtual_route()` runs on `template_redirect` priority 1. Protected routes
  get `nocache_headers()` plus `dzn_theme_send_protected_response_headers()`:
  `X-Robots-Tag: noindex,nofollow`, `Cache-Control: no-store, private, max-age=0`,
  `Pragma: no-cache`, `Referrer-Policy: same-origin`, `X-Frame-Options: SAMEORIGIN`,
  `Content-Security-Policy: frame-ancestors 'self'`. Public virtual routes currently receive
  `nocache_headers()` only.
- `dzn_theme_route_assets()` enqueues route-specific CSS/JS on `wp_enqueue_scripts` priority 21
  using `get_theme_file_path()`/`get_theme_file_uri()` and `filemtime()` versions. No tuner
  assets exist.
- `platform/tests/seo-virtual-route-canonical-contract.php` asserts the protected-route array,
  the single canonical emission and the indexable allowlist. Any Phase 3 public `/tuner/`
  addition must update route tests and keep the protected-route contract intact.
- No protected route should be added for a public student-facing tuner. Phase 5 teacher/student
  integration stays inside existing protected portal routes.

### 2.2 Theme asset and dependency precedent

- `theme/inc/assets.php` enqueues global theme assets; route/feature assets follow the same
  no-build pattern. `theme/functions.php` includes the route and theme integration files.
- Existing vendored dependency precedent: `theme/assets/js/vendor/livekit-client.umd.min.js`
  with `livekit-client.LICENSE` (Apache 2.0). Static same-origin vendor files and license files
  are committed directly.
- `theme/assets/images/` already contains instrument artwork (including Setar webp images) and
  the Vazirmatn font with `OFL.txt`.
- No pitch-detection JS exists in the repository today.

### 2.3 PWA cache boundaries

Verified in `platform/src/Pwa/PwaShell.php`, `platform/assets/pwa/service-worker.js`,
`theme/inc/pwa.php` and `platform/tests/pwa-shell-contract.php` / `pwa-shell-unit.php`:

- The service worker is served at `/sw.js`, scope `/`, version derived from platform/build/PWA
  settings/theme CSS. Install does not call `skipWaiting()`; activation removes old
  `dzn-pwa-*` caches and claims clients; an explicit `SKIP_WAITING` message is supported.
- Fetch handling only touches same-origin GET requests outside `PRIVATE_PREFIXES`
  (`/wp-admin/`, `/wp-login.php/`, `/wp-json/`, `/admin-post.php/`, `/admin-ajax.php/`,
  `/login/`, `/dashboard/`, `/student-portal/`, `/teacher-portal/`, `/teacher-invitation/`,
  `/student-account-claim/`, `/admin-operations/`, `/music-classroom/`).
- Navigations are network-only (`networkFirst` always fetches first; the branded offline HTML
  fallback is returned on failure and never stored).
- Public cacheable assets (`css|js|mjs|png|jpe?g|webp|avif|gif|svg|ico|woff2?|ttf|otf`) under
  `/wp-content/themes/`, `/wp-content/plugins/`, `/wp-content/mu-plugins/` or
  `/wp-includes/` are cache-first, and only stored after a successful basic same-origin
  response without `no-store`/`private` cache control. Uploads are never cached. JSON/REST is
  network-only.
- Contract tests enforce the private list, no upload caching, no-store check, no JSON cache,
  no install `skipWaiting`, offline fallback, cache version rotation and deployment packaging
  of `platform/assets`.

Consequence for the tuner:

- Public tuner JS/CSS/SVG/font assets under `theme/assets/` are automatically eligible for the
  existing cache-first public-asset rule. No service-worker change is required to cache those
  assets, and no audio, captured frames, measurement history or tuner JSON may be persisted in
  a shared cache.
- A loaded public session can survive temporary network loss using already-loaded assets and
  in-memory read-only preset data. Offline reopening of a cold tab remains an existing PWA
  fallback decision and is not added in the first release.
- Curated preset data must be delivered in a way that does not enter a shared cache with
  private/account data. Phase 2/3 will use a validated public-safe projection; Phase 5 private
  assignments must stay out of browser/worker persistent caches and use `no-store, private`
  headers.

### 2.4 Deployment packaging

Verified in `deployment/production-deploy.sh`:

- Production packages `platform/delnavazan-platform.php`, `platform/uninstall.php`,
  `platform/src`, `platform/content`, `platform/assets`, and the explicit theme roots
  including `theme/inc`, `theme/template-parts`, `theme/patterns`, `theme/page-templates` and
  `theme/assets`.
- Forbidden paths include tests, docs, runtime, `README.md`, `.gitignore`, `.DS_Store` and
  integration conflict manifests; forbidden suffixes include `*.md`, `*.sh`, `*.sql`, `*.zip`,
  `*.tar.gz`, `.env*` and `.gitignore`. License text files are allowed (the existing LiveKit
  license ships).
- Existing required theme assets (`theme.css`, `booking.css`, `navigation.js`, `booking.js`)
  are SHA-256 verified; new assets ship as part of `theme/assets` without a build step.
- Docs under `docs/` are not deployed. Provenance notes therefore stay in `docs/` and license
  files stay beside vendored source in `theme/assets/js/vendor/`.
- No CSP/Permissions-Policy microphone header configuration was found in the repository
  besides protected-route `frame-ancestors 'self'`. Host-level `.htaccess`/nginx configuration
  is not in the repository; production headers must be read-only inspected by an operator
  before any microphone rollout on the production host. Production is HTTPS
  (`https://delnavazan.com`), a secure context requirement for microphone capture.

### 2.5 Identity, catalogue and portal boundaries

Verified in `platform/src/Core/Application/CatalogueService.php`,
`platform/src/Core/Infrastructure/Repository/InstrumentRepository.php`,
`platform/src/Core/Infrastructure/Repository/CourseRepository.php`,
`platform/src/Portals/PortalPrincipalResolver.php`,
`theme/inc/platform-bridge.php`, `theme/inc/portal.php` and `theme/inc/teacher-portal.php`:

- Canonical catalogue records are the `dzn_instruments` and `dzn_courses` tables/repositories,
  managed through the Catalogue workspace with `dzn_manage_courses` and related capabilities.
  There is no variant, tuning unit, mode, preset or revision model today.
- WordPress users are authentication identities only. Student and teacher canonical principals
  come from active `dzn_student_principal_links` (active slot) and `dzn_teacher_principal_links`
  (active, not revoked); `PortalPrincipalResolver` requires exactly one resolved principal and
  fails closed on missing/ambiguous/archived principals. Student/teacher portal view models are
  injected through `dzn_theme_student_portal_view_model` and
  `dzn_theme_teacher_portal_view_model` filters from `theme/inc/platform-bridge.php`.
- Teacher course eligibility/catalogue reads use platform services
  (for example `TeachingEligibilityService::ownCourseCatalogue()`), not theme queries.
- No parallel identity model is needed for the tuner. A tuner instrument identity may optionally
  link to a canonical `dzn_instruments` record by stable reference/slug, while the tuner keeps
  its own explicit variant identity. Phase 5 must reuse resolved canonical principals,
  enrolment/course/instrument relationships and object-scoped authorization.

### 2.6 Feature flags

Existing flag precedents use constants/environment/WordPress options with conservative defaults,
for example `GoogleWorkspaceFeatureFlags` (`DZN_MEET_CLASSROOM_ENABLED`,
`DZN_MEET_AUTO_RECONCILE`, `DZN_MEET_CALENDAR_ATTENDEES`) and recording feature flags.
There is no tuner route flag today.

Proposed tuner flags (implementation in Phase 2/3, default **off**):

- pilot/internal route flag, e.g. `DZN_TUNER_PILOT_ENABLED` (constant → environment → option →
  false), gating route registration, navigation links and route assets.
- public release flag, e.g. `DZN_TUNER_PUBLIC_ENABLED`, default false; public route and all
  assets/data remain unavailable when off. Rollout order is flag disabled release → controlled
  enablement → disable first on problems. Exact names will be finalized in the Phase 2 PR.

### 2.7 Analytics, consent and privacy

Verified in `platform/src/Integrations/MetaPixel.php`,
`platform/content/legal/cookie-policy.html` and `theme/inc/legal.php`:

- Meta Pixel is the only existing browser analytics integration found. It is disabled by
  default, requires an administrator-configured pixel ID, renders only for logged-out visitors
  on public production hosts, excludes admin/REST/feeds/previews, and respects the opt-out
  cookie `dzn_marketing_consent=denied` plus the `dzn_meta_pixel_consent_granted` filter.
- The cookie policy notes no analytics provider/consent-management banner is active by default
  and that if Meta Pixel is enabled an opt-out must be published. There is no first-party event
  pipeline or consent banner found.
- No tuner analytics may send audio, per-frame readings, account identifiers or private
  assignment details. If the later public phase emits the allowed events (`tuner_started`,
  `reference_played`, `tuning_completed`), routing must go through the existing consent-gated
  integration only and remain allowlisted and public-safe. No new analytics vendor is planned.
- Captured audio is processed locally in the browser and never uploaded, recorded to storage
  or persisted per-frame. Preset fixtures and synthetic test data stay out of production
  public responses until teacher-approved.

## 3. Detector dependency comparison and selection

Checked via `npm view` and pinned tarball inspection on 2026-12-15. Nothing was installed into
the repository (there is no package manager build step).

| Candidate | Version | Declared license | Package weight | Dependencies | Assessment |
| --- | --- | --- | --- | --- | --- |
| **Pitchy** | 4.1.0 | MIT | 33,090 B unpacked, 5 files | `fft.js ^4.0.4` | Pure ES module, McLeod Pitch Method, returns Hz + clarity `[pitch, clarity]`; small, maintained through 2024; verified in Node with synthetic sine. **Selected with self-hosted fft.js.** |
| **fft.js** | 4.0.4 | MIT (package/README; no LICENSE file in tarball) | 22,390 B unpacked, 7 files | none | Small deterministic FFT dependency of Pitchy. Self-host `lib/fft.js` plus extracted MIT notice. |
| Pitchfinder | 2.3.4 | GNU v3 (package metadata) | 228,607 B unpacked, 26 files | internal algorithms | Larger; GPLv3 redistribution obligation requires explicit license-compatibility confirmation before shipping; not selected for MVP. |
| Tone.js | 15.1.22 | MIT | ~5.4 MB unpacked, 886 files | `tslib ^2.3.1`, `standardized-audio-context ^25.3.70` | Far too heavy for reference-tone playback; browser-native Web Audio oscillators suffice and are tested first. |
| pitch-detection | 1.0.0 | MIT | 58,048 B unpacked, 15 files | `fourier-transform ^2.2.0` | Smaller but less established for the required adapter/benchmark; Pitchy's Hz+clarity API and small graph fit better. |

Pinned provenance for selected sources (SHA-512 of npm tarballs, base64 integrity and hex):

- Pitchy 4.1.0: `https://registry.npmjs.org/pitchy/-/pitchy-4.1.0.tgz`,
  integrity `sha512-E8nQ8svBroGSMcc3qu2KvLHIuRYAIfrSkqDKWhjgj3WizseqWQXjQ+Q5t4g1CU73R5Euk+DAinyNFDK+KZw7zA==`,
  shasum `d67e8ef14512db7d2d0ab8ab51b8a7f6d3dc712b`,
  SHA-512 hex `13c9d0f2cbc1ae819231c737aaed8abcb1c8b9160021fad292a0ca5a18e08f75a2cec7aa5905e343e439b78835094ef747912e93e0c08a7c8d1432be299c3bcc`.
- fft.js 4.0.4: `https://registry.npmjs.org/fft.js/-/fft.js-4.0.4.tgz`,
  integrity `sha512-f9c00hphOgeQTlDyavwTtu6RiK8AIFjD6+jvXkNkpeQ7rirK3uFWVpalkoS4LAwbdX7mfZ8aoBfFVQX1Re/8aw==`,
  shasum `ffed83a397e58039141c804c1dbe1910dced8e6e`,
  SHA-512 hex `7fd734d21a613a07904e50f26afc13b6ee9188af002058c3ebe8ef5e4364a5e43bae2acadee1565696a59284b82c0c1b757ee67d9f1aa017c55505f545effc6b`.

Self-hosting decision for Phase 1/2 (preserves no-build same-origin model):

- Vendor pinned Pitchy `index.js` and fft.js `lib/fft.js` under
  `theme/assets/js/vendor/pitchy/` (committed static files).
- Minimal deterministic ESM adaptation, recorded in provenance notes: replace Pitchy's
  `import FFT from "fft.js";` with `import FFT from "./fft.js";`, and replace fft.js's
  `module.exports = FFT;` with `export default FFT;`. No other source edits. Both files remain
  readable, pinned static assets; no bundler or CDN.
- Ship `LICENSE-pitchy.txt` (upstream MIT) and `LICENSE-fft.js.txt` (MIT license text extracted
  from the fft.js package README because its tarball has no standalone LICENSE; package.json
  declares MIT). Record exact upstream tarball hashes, source URLs and rewritten-file hashes in
  a `docs/engineering/` provenance note; never place `.md` inside deployed theme assets.
- Node v24.10.0 proof loaded the ESM graph successfully from the pinned files: 4096-sample
  48 kHz sine at 440 Hz → `{hz: 439.999..., clarity: 1}`; 220 Hz sine → `219.9997..., clarity: 1`.
- Reference tones use browser Web Audio oscillators with a short gain envelope; Tone.js is not
  used. Browser support and autoplay/resume behavior remain to be tested on the real device
  matrix in Phase 1.

## 4. Product and data contract captured for implementation

### 4.1 Student flow and controls

First release flow: ساز ← دستگاه یا آواز ← کوک ← سیم ← کوک کردن. Setar is preselected while it
is the only instrument. Musical mode (دستگاه یا آواز) and preset (کوک) are separate controls.
Only supported modes with approved presets for the selected variant are shown; unsupported
combinations fail closed. If a selected preset becomes incompatible after a variant/mode
change, clear it and require an explicit new selection. Every selectable preset shows all four
target notes before listening starts.

The MVP source file will be a small versioned curated catalogue supporting the Setar variant
(and an extensible schema for the seven Dastgahs, five Avaz branches and future classifications).
At most one real approved preset may exist initially; a synthetic fixture preset is used only
in automated tests to demonstrate a mode with multiple presets, clearly labelled as fixture
data and never exposed publicly. Managed-library administration is Phase 4.

Presentation requirements to carry into Phase 2/3/5:

- Responsive teacher-verified Setar SVG with a labelled viewing perspective; physical
  orientation fixed inside the RTL layout.
- Stable tuning-unit IDs with one-to-one four-string/four-peg mapping for the variant. Each
  string, peg and list button selects the same unit and synchronizes highlight, target note and
  status. Touch regions do not overlap; large labelled keyboard-operable list buttons are
  available. Status uses text/icon in addition to color.
- Persian RTL copy with advanced numeric output isolated. Fixed-do note names: دو، ر، می،
  فا، سل، لا، سی; write out دیز، بمل، کرن، سری، بکار when applicable.
- Main screen: note, reference-tone button, explicit start/stop listening, live microphone
  status, plain Persian guidance, progress (for example «۲ از ۴ سیم کوک شده»), recheck action.
  Draft copy for teacher review: «سیم انتخاب‌شده را به‌تنهایی به صدا درآورید» and
  «سیم و گوشی مشخص‌شده را بررسی کنید».
- Optional read-only advanced view (`نمای پیشرفته`) shows target/measured Hz, octave and cents
  without restarting audio.
- Launch guidance: pitch direction plus prompt to verify highlighted string and peg; no
  mechanical tension/turn instructions in the pilot. The UI must never claim to identify the
  string or infer peg rotation direction from sound.
- Deferred from first release: custom tunings, calibration controls, chromatic mode, account
  persistence, teacher assignment.

### 4.2 Mode, preset, revision and unit contract

- Separate mode ID, preset ID and immutable revision ID. Owner, visibility, approval and
  publication metadata live outside numeric calculation; only validated, approved, available
  revisions are exposed. Drafts/synthetic fixtures stay away from public assets/responses.
- One instrument identity optionally linked to canonical catalogue where appropriate, plus an
  explicit variant ID and stable tuning-unit IDs. A future unit may represent a string, course,
  bridge position, register or lever; each selectable unit has its own target in a preset
  revision. For Setar, exactly four units map one-to-one to four strings/pegs.
- Store base note, octave, accidental, signed offset where applicable, reference pitch or
  explicit target Hz, tolerance and reviewed instructions. A4 = 440 Hz is default subject to
  preset policy.
- One arithmetic authority (shared by meter, reference playback and completion):
  - Normalize natural note + octave to MIDI-style semitone index with A4 = 69:
    `index = 12 * (octave + 1) + naturalSemitone` where C=0, D=2, E=4, F=5, G=7, A=9, B=11.
  - Apply one signed adjustment from the natural note. Conventional sharp = +100 cents,
    flat = -100 cents, natural = 0 when no explicit offset is given. An explicit offset replaces
    the conventional default (never added twice). Koron/Sori require a teacher-confirmed
    offset unless an explicit target Hz is supplied; never infer a universal microtonal
    correction from an accidental label.
  - `targetHz = A4 * 2^((semitoneIndex - 69 + offsetCents / 100) / 12)`. Explicit `target_hz`
    wins when supplied and must still be finite and positive.
  - `deltaCents = 1200 * log2(detectedHz / targetHz)`; measured pitch is never collapsed into
    target octave for diagnostic reporting.
  - Validate complete one-target-per-unit coverage, unique unit/peg IDs, instrument/mode
    compatibility, finite positive values, approved frequency ranges and allowed tolerances
    before exposing a revision. Fail closed on invalid or unavailable revisions.
- Runnable Phase 0 proof: `platform/tests/tuner-phase0-proof.php` executes the reference
  arithmetic/formula sign/octave/precedence/displayed-note checks and fail-closed revision
  validation without WordPress, network or production. Its fixture expectations are the seed
  for shared server/browser fixtures in Phase 1/2.

### 4.3 Audio, state and guidance contract

The implementation will keep separate modules/boundaries: capture controller, detector adapter,
tuning logic, reference playback and presentation.

- Capture controller owns start/stop, target revision and idempotent teardown; cancels
  callbacks, stops every track, disconnects nodes and disposes resources. Microphone is requested
  only on explicit start (`شروع شنیدن`), over HTTPS, after an appropriate user gesture resumes
  audio. Handle denied permission, missing/busy device, pending permission, interrupted/muted
  tracks, suspended context and unavailable audio separately. Reference playback works without
  microphone permission.
- Guard late permission resolution with a session token; any stream returned to a stale
  session is stopped immediately.
- Keep stop/teardown on route exit, page hide and app backgrounding in first release; the user
  restarts explicitly. Never connect microphone input to speaker output.
- Detector adapter consumes a reusable time-domain buffer and actual `AudioContext.sampleRate`,
  returns Hz and clarity, and uses native `AnalyserNode` with a measured window/cadence;
  AudioWorklet only if profiling demonstrates a need. Establish signal-level checks separately
  (signal quality, range validity, pitch stability, octave/harmonic checks) before directional
  status/completion. Reject weak, clipped, unstable, mixed, implausible or ambiguous frames.
  Detect broad octave-jump diagnostics where possible; never claim exact string identity.
- Tag frames with active target revision; discard stale callbacks after string/target changes.
  Target changes and reference-tone playback suppress pitch feedback/completion for a measured
  settling period, clear prior evidence and require a fresh pluck. Repeated playback and rapid
  target changes stop prior tone output cleanly.
- Track transient listening state (idle, listening, unreliable/re-pluck, below target, above
  target, within tolerance, paused) separately from session progress. Progress is per unit and
  resolved preset revision (not started, tuned, recheck). Completion requires consecutive
  accepted evidence across a configurable elapsed window; reset pending windows on silence,
  stale frames, reference tone, interruption, ambiguity or target change. Never carry evidence
  across strings. Reset progress on instrument/preset revision/calibration change; display-view
  change preserves progress; recheck-all marks every unit for fresh evidence.
- Direction is accepted measured pitch lower/higher than target. Reference tone is a quiet
  short local oscillator with gain envelope. Performance defaults to validate in Phase 1:
  ±5 cents tolerance, 400–600 ms stable evidence, feedback within 2 s on a clean in-range pluck;
  replace with measured teacher-approved defaults after evidence.
- Announce meaningful status transitions to assistive technology at a controlled rate.

## 5. Implementation map and phase PR boundaries

All proposed paths below are **not created in Phase 0** except the proof script. Each phase is
its own PR, built from current `origin/main`, keeping one concern per PR.

### Phase 0 — baseline (this PR)

- Added: `docs/engineering/DELKOOK-TUNER-PHASE0-BASELINE-20261215.md`,
  `platform/tests/tuner-phase0-proof.php`.
- No production code, no migration, no workflow change, no production deployment.
- Exit: baseline and plan proof reviewed; next phase allowed to start synthetic/offline work.

### Phase 1 — local audio proof (next)

- Disposable, off-production proof harness plus detector adapter and tuning math fixtures.
  Candidate files (names finalized in Phase 1):
  - `platform/tests/tuner/` or `platform/tests/` proof harness (excluded from production
    packaging by existing deployment rules).
  - `theme/assets/js/tuner/tuning-math.js` (pure, single-authority arithmetic; later shipped in
    Phase 2) and matching PHP validation service in `platform/src/Tuner/` if needed for
    server-side revision projection.
  - Shared fixture data (JSON/PHP arrays) covering target Hz, cents sign, octave boundaries,
    explicit Hz precedence, accidental rules and revision validation; run from both PHP and
    direct Node tests (pattern: `node platform/tests/academy-timezone-unit.js`).
  - Vendored `theme/assets/js/vendor/pitchy/{index.js,fft.js,LICENSE-*.txt}` with provenance
    note in `docs/engineering/`.
  - Disposable audio/browser harness for reference-tone playback, microphone lifecycle states,
    teardown, stale permission and stale-frame handling, and measured metrics (window duration,
    sample rate, cadence, CPU/frame cost, bias/absolute cent error on accepted frames, time to
    first reading, time to confirmation, valid detection rate, octave errors, false completions,
    incorrect direction feedback). Evaluate synthetic plus real Setar labelled samples when
    available; no production surface.
- Exit criteria: reproducible results support the adapter and any blocked real-sample/device
  cases have documented safe UX. Zero erroneous completion/direction feedback on defined
  detectably ambiguous safety cases; zero mechanical turn prompts.

### Phase 2 — Setar pilot (flag off default)

- Shared tuner view/engine and feature-scoped assets on an internal/staging route; no public
  `/tuner/` indexing yet. Versioned validated read-only catalogue with one Setar variant,
  teacher-approved revisions, four strings/pegs, responsive teacher-verified SVG, mode/preset
  selectors, mic lifecycle, reference tone, progress/recheck, keyboard operation and Persian
  guidance. Preset data read via public-safe projection; no migration unless discovery finds a
  required existing-catalogue link (currently none).
- Proposed files: `theme/inc/tuner.php`, `theme/template-parts/tuner/*`,
  `theme/assets/js/tuner/*`, `theme/assets/css/tuner.css`, Setar SVG under theme assets,
  `platform/src/Tuner/*` validation/read service, additive tests/fixtures. Route/nav/asset gating
  by default-off pilot flag; no public exposure when off. No persistence of captured audio or
  per-frame readings.
- Exit: four strings/pegs approved with reviewed revision IDs, safety/lifecycle tests pass,
  beginners complete/recheck on the device matrix.

### Phase 3 — public release

- Canonical public route `/tuner/` following existing routing/SEO/trailing-slash/collision
  checks, title/canonical mapping and tests; public-safe projection only of published approved
  public revisions; pilot/unpublished routes excluded from indexing. Reuse existing PWA/cache
  policy; verify temporary network loss in an already-loaded public session and existing offline
  reload fallback. Public/student share renderer+engine. Analytics only through existing
  consent-gated integration with public-safe allowlisted events and no audio/per-frame/account
  data. Instrument landing page only if useful educational content with clear canonical
  ownership.
- Exit: browser matrix/accessibility/musical/privacy/rollback evidence in the release record;
  unrelated pages load no tuner assets; booking/auth/portal/PWA smoke pass; flag-off and
  stale-cache behavior verified; deploy flag disabled first, enable only by authorized control,
  disable flag first on problems; verify route/public cache invalidation path.

### Phase 4 — managed tuning library

- Compare existing catalogue/metadata vs dedicated immutable revision tables using revision
  immutability, query visibility, migration and concurrency criteria. Validated edits,
  duplicate/draft/review/approve/publish-unpublish/archive; separate visibility/workflow state;
  preserve historical revisions, audit changes, atomic publication with revision checks and
  deterministic retries; curate presets through verified import/cutover without two sources.
  Tests: migration from DB without tuner tables, repeated migrations/seeds, write conflicts,
  legacy readability, capability boundaries, rejected publication; additive schema with
  disabled-flag rollback; destructive downgrade separate.

### Phase 5 — teacher/student portal integration

- Reuse canonical principal resolver and existing enrolment/course/instrument relationships;
  explicit course choice when multiple eligible; assign to immutable preset revision; teacher
  may assign permitted reviewed revision for their eligible enrolment and manage authorized
  drafts; applicable musical approval before teacher-private becomes student-facing; only
  publishing authority publishes public; ordinary edits/archiving/unpublishing preserve pinned
  assignment history and documented visibility policy; explicit revocation path and unavailable
  state; show «کوک پیشنهادی استاد شما» first when valid; existing last-used preference where
  appropriate; private/no-store headers; private data out of worker/browser persistent caches;
  recheck authorization by object and current relationship per request; tested actor/scope/
  logged-out/cross-account isolation and rollback by disabling integration while retaining
  history. Implemented through existing portal view-model filters/services, not parallel
  identities.

### Phase 6 — additional instruments and Practice Studio

- One variant at a time after Setar is stable. Simple string layouts first, then string-pair/
  course layouts before Tar/Oud; Santur/Qanun course/register/bridge/lever display separately;
  reuse detector/target contract/tests. Voice/wind/metronome separate scope.

## 6. Proposed test entry points

Phase 0 verification (run in the isolated worktree on host PHP 8.3 / Node 24):

```sh
tools/ci/check.sh doctor
php platform/tests/tuner-phase0-proof.php
php -l platform/tests/tuner-phase0-proof.php
tools/ci/check.sh lint
git diff --check
```

Later phases must run the checks that apply to the diff, at minimum:

- `tools/ci/check.sh doctor`, `tools/ci/check.sh lint`, `git diff --check`.
- Relevant contracts/units, including `pwa-shell-contract.php`, `pwa-shell-unit.php`,
  `seo-virtual-route-canonical-contract.php`, `seo-virtual-route-canonical-unit.php`,
  `seo-legacy-redirects-contract.php`, `permission-registry-unit.php`,
  `delegated-access-unit.php` when touched, and new tuner PHP contracts/units.
- Direct Node tests for JS: `node platform/tests/<tuner-unit>.js` (Committed JS unit pattern
  already used by `.github/workflows/pr-runtime-gate.yml` for
  `node platform/tests/academy-timezone-unit.js`).
- Runtime suites only in CI/GitHub Actions (Docker is unavailable on this host); the PR runtime
  gate is authoritative and pending/skipped checks never count as passing.
- Any new CI check must be added to the required gate and synced with `AGENTS.md` in the same
  commit, per repository contract synchronization rules.

## 7. Ownership, blockers and acceptance status

### Required human/owner input (currently blocked; do not substitute synthetic evidence for real
claims)

| Area | Needed evidence / decision | Owner role | Status |
| --- | --- | --- | --- |
| Musical data | Setar four-string/peg physical mapping, approved illustration perspective, reviewed target notes/octave/accidentals/offsets, tolerances, reference pitch, allowed ranges, Persian labels and draft copy | Setar teacher (musical authority) + Academy owner sign-off | **BLOCKED — unassigned / not supplied** |
| Real recordings | Consented, labelled real Setar audio for all four strings; ground truth from a calibrated tuner or independent measurement; provenance/consent record; repeatable sample counts and pass criteria defined before scoring | Academy owner/operations for consent + recording operator/teacher | **BLOCKED — no real recordings supplied** |
| Device/browser evidence | Actual iPhone Safari, installed iPhone PWA, Android Chrome and installed PWA, desktop Chrome/Safari/Firefox/Edge; permission refusal/unavailable/background/screen-lock/interruption/Bluetooth-route/reference-overlap/navigation/network-loss scenarios | QA/device owner with physical devices | **BLOCKED — not available in this environment** |
| Production host headers & staging | Read-only check of host CSP/Permissions-Policy/microphone headers and an isolated staging route for pilot browser tests | Release owner / operator with production read access | **BLOCKED — no production access by session** |

### Phase 0 acceptance item status

| Item | Status | Evidence |
| --- | --- | --- |
| Verified baseline SHA/branch/worktree isolation | **verified** | AGENTS.md v3.0, origin/main `46d87813752e52e012350b8441eb2786183f21d4`, clean worktree; primary dirty tree untouched |
| Route/asset/component/service conventions and flags | **verified** | `theme/inc/routes.php`, `theme/inc/assets.php`, `platform/src/Pwa/PwaShell.php`, `GoogleWorkspaceFeatureFlags`, `RecordingFeatureFlags` references |
| Privacy/analytics/consent and microphone header boundaries | **verified** | `MetaPixel.php`, cookie-policy, protected-route headers, no host header config in repo; host check remains blocked |
| PWA cache boundaries | **verified** | `service-worker.js`, `PwaShell.php`, `pwa-shell-contract.php`/`pwa-shell-unit.php` |
| Canonical actor/course/instrument relationships | **verified** | `CatalogueService`, catalogue repositories, `PortalPrincipalResolver`, portal bridge filters |
| Detector dependency comparison and self-hosting plan | **verified** | `npm view` metadata, pinned tarball hashes, Node ESM proof with Pitchy 4.1.0 + fft.js 4.0.4 |
| Reproducible off-production plan proof | **verified** | `php platform/tests/tuner-phase0-proof.php` passes; arithmetic/formula/validation checks |
| Local audio proof with real Setar recordings, ground truth and browser metrics | **blocked** | Requires recordings/device environment; Phase 1 synthetic/offline work is the next eligible step |
| Teacher-approved illustration/perspective/string-peg mapping and public copy | **blocked** | Requires Setar teacher review; fixtures only for automated tests |
| Mobile/accessibility/real-device evidence | **blocked** | Requires physical device matrix; not available on host |
| Production deployment | **not applicable** | Docs/test-only PR; no production dispatch; public rollout remains disabled |

## 8. Decision and rollback

- **Next eligible phase:** Phase 1 local audio proof harness and detector adapter using pinned
  self-hosted Pitchy/fft.js, synthetic labelled fixtures and offline tests. Real Setar
  recordings, teacher-approved data/artwork and device matrix remain explicitly blocked and must
  not be represented as verified until owner evidence exists.
- **Public rollout:** disabled. No production surface, route, asset, setting or migration is
  changed by this phase. No production deployment is dispatched for this docs/test-only PR.
- **Rollback:** revert this PR; it adds only documentation and an unshipped proof script.
- **Merge controls:** self-review recorded in the PR body at the exact head SHA; required checks
  must be green on a strict up-to-date head. Advisory external review is welcome but not a
  substitute for the recorded self-review.
