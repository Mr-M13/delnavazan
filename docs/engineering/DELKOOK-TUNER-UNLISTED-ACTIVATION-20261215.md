# DelKook tuner — unlisted Setar pilot activation follow-up (2026-12-15)

Status: follow-up to merged PR #1130. Branch `tuner/unlisted-activation-20261215`,
baseline `origin/main` `f200d91572c76ec64722e9f8836bf2e21512d37f`.
Session: `ses_d8892cc9bffeQ2pxjHMx7W70Ki`.

Scope: fresh-onset edge fix, approved-catalogue loading/regression coverage, and
honest activation readiness for the unlisted `/tuner/` route. **No production deploy or
flag write was performed, and no live URL is claimed.**

## 1. Fresh-pluck edge case fixed

Before this change `_acceptFreshOnset()` accepted any first observed session frame via
`firstObservation`. If the learner changed strings or pressed Recheck before parsing had
observed its first frame, a steady tone already sounding at that moment became the first
observed frame and counted toward completion.

`theme/assets/js/tuner/tuning-session.js` now allows the first-observation shortcut only
for the initial `start` listening reason. After `selectUnit`, `recheckUnit`, `recheckAll`,
revision replacement or reference playback, a steady first valid frame only establishes
the RMS baseline; evidence starts only after a quiet-to-valid transition (silent/weak
frame followed by valid frame) or a later RMS rise meeting the onset ratio/delta. It never
bypasses the transition requirement.

Regressions in `platform/tests/tuner/tuning-session.test.mjs`:

- change strings before the first audio frame: steady tone rejected as
  `fresh_onset_required`, then quiet gap followed by fresh pluck completes;
- Recheck all before the first audio frame: steady tone rejected, then quiet gap plus
  fresh pluck completes;
- Recheck selected unit before the first audio frame: same requirement;
- existing continuous in-range listening after initial start still completes, and
  sparse-gap / bounds / stability checks remain intact.

The synthetic benchmark now explicitly models the quiet-to-valid lead-in before a fresh
pluck, so its continuous clean/directional/negative/safety/limitation checks continue to
measure the same scenarios without bypassing the new onset rule.

## 2. Approved catalogue path and loading tests

The production-approved source path is
`platform/content/tuner/setar-approved.php` (server-only PHP wrapper returning the
approved array; `.htaccess` denies direct web access). The deployment packaging in
`deployment/production-deploy.sh` includes `platform/content`, so a committed approved
file survives deployment instead of relying on copying a file into the live plugin
directory. Loading fails closed (unavailable state, no audio controls) for missing,
invalid or unapproved data, caches one validated snapshot per request, and emits only the
public-safe allowlisted projection without reviewer identity or fixture provenance.

Test changes:

- Replaced the old assertion that required the production-approved file to be absent.
- Added a test-only server-only PHP wrapper fixture
  `platform/tests/fixtures/tuner-setar-pilot-approved.php` (excluded from deployment)
  proving valid approved data loads and projects four strings/pegs, targets and Persian
  note labels without private review metadata.
- Verified missing, invalid JSON and unapproved (`status: draft`) sources return null.
- Theme loader/rendering tests confirm valid approved data renders the working controls,
  while missing, invalid and unapproved data render the unavailable state with no listen,
  reference or SVG string controls and no microphone request.
- Contract asserts `platform/content` remains in the deployment package.

### Approval still missing — activation inputs required

No real Setar teacher approval exists in the repository or task brief, so no fabricated
`platform/content/tuner/setar-approved.php` is shipped. The route still intentionally
shows the unavailable state even with the pilot flag enabled. To activate the unlisted
test page, the Setar teacher / Academy musical owner must supply and approve a document
with:

1. **Approval record:** `reviewed_by` name, `reviewed_at` date, and explicit
   `teacher_approved`, `copy_reviewed`, `illustration_reviewed` true confirmations.
2. **Instrument/variant:** stable IDs, Persian names (e.g. «سه‌تار»، «سه‌تار چهارسیم»),
   preselected true, four physical strings.
3. **Physical mapping and illustration:** final string order and 1:1 unit-to-peg mapping
   (current draft order: سیم چهارم/سوم/دوم/اول ↔ گوشی ۴/۳/۲/۱) and the teacher-reviewed
   viewing perspective for the matching string-to-peg illustration. The current SVG
   layout is a generic draft and is not teacher-verified artwork.
4. **Mode and preset metadata:** at least one mode ID/name and one preset ID/name/revision
   ID (for example a single minimal mode/preset rather than the synthetic multi-preset
   fixture).
5. **Per-string musical targets:** approved base note, octave, accidental or explicit
   `offset_cents`/`target_hz` for each of the four strings; for Koron/Sori an explicit
   teacher-confirmed offset unless explicit target Hz is given; A4 reference pitch policy
   (default 440 Hz unless the approved preset sets otherwise).
6. **Tolerance and measurement bounds:** approved `allowed_tolerances_cents`, per-unit
   `tolerance_cents`, revision `approved_min_hz`/`approved_max_hz`, and optional tighter
   per-string `min_hz`/`max_hz` bounds.
7. **Persian labels and copy:** approved `display_label` for each string, and confirmation
   of the draft copy «سیم انتخاب‌شده را به‌تنهایی به صدا درآورید» and «سیم و گوشی
   مشخص‌شده را بررسی کنید» (or replacements without mechanical instructions).

The proposed draft values in the synthetic fixture (C4/G3/D4/A4, 5 cent tolerance,
100–1000 Hz bounds) are **not** teacher-approved evidence and must not be treated as an
approval.

## 3. Deployment and flag path (operator step required after approval)

No production deploy was dispatched by this PR. After the approved catalogue file is
merged to `main` (and the PR head is green):

1. Dispatch the canonical Deploy production workflow from `main` with the full current
   `origin/main` SHA; verify the successful run, deployment record, build identity and
   production smoke before claiming production serves that SHA.
2. Enable the existing flag as an owner/operator action. The only supported controls are
   constant `DZN_TUNER_PILOT_ENABLED` or application option `dzn_tuner_pilot_enabled`
   exact string `"1"`; there is no audited session workflow for a production option write.
   An operator can run the WordPress option update on the host, or define the constant in
   `wp-config.php`. This session cannot perform that production write.
3. Open `https://delnavazan.com/tuner/` signed out in a fresh browser and verify noindex,
   no-store/private headers, no navigation entry, microphone request only on Start,
   reference playback, fresh-pluck feedback and microphone release on Stop/page exit.
   Those live checks remain pending until the operator steps above are completed.
4. Disable with the flag (remove the constant or set the option to `0`/delete it); the
   route and route-scoped assets disappear with no data migration.

## Checks (host native PHP 8.3 / Node 24; no Docker)

- `tools/ci/check.sh doctor` — OK; PHP 8.3.35, expected extensions present, Docker
  unavailable.
- `tools/ci/check.sh lint` — OK (tracked PHP lint + whitespace clean; exact count in PR).
- `git diff --check` — clean.
- `node --test --test-timeout=15000 platform/tests/tuner/*.test.mjs` — 87 pass, 0 fail.
- `node platform/tests/tuner/phase1-benchmark.mjs` — PASSED true (synthetic only).
- `php platform/tests/tuner-tuning-math-unit.php` — OK.
- `php platform/tests/tuner-feature-flags-unit.php` — OK.
- `php platform/tests/tuner-catalogue-unit.php` — OK.
- `php platform/tests/tuner-pilot-unit.php` — OK.
- `php platform/tests/tuner-pilot-contract.php` — OK.
- `php platform/tests/tuner-phase1-contract.php` — OK.
- `php platform/tests/pwa-shell-contract.php` / `pwa-shell-unit.php` — passed.
- `php platform/tests/seo-virtual-route-canonical-contract.php` / `-unit.php` — passed.
- PR runtime gate — recorded on the exact PR head in the PR.

## Blocked evidence / remaining limitations

- Real teacher-approved Setar catalogue, illustration perspective and copy: **blocked**
  (inputs listed above; owner: Setar teacher + Academy owner).
- Real consented four-string recordings, ground-truth tuner comparison and teacher
  confirmation of tuning tolerance/windows: **blocked** (synthetic benchmark only;
  owner: Academy operations + Setar teacher).
- Live signed-out HTTPS browser verification, microphone permission/stop/page-exit
  verification and physical device matrix: **blocked** until authorized deploy plus
  approved catalogue and flag enablement; real iPhone Safari/installed PWA, Android
  Chrome and desktop device runs remain unverified.
- Public launch/Phase 3 routing, indexing, analytics and offline public-session evidence:
  **not started**, remains disabled.

## Addendum — 2026-12-15 owner pilot activation

The Academy owner authorized a working unlisted version without waiting for precise
string-to-peg mapping or final frequency-band verification. `platform/content/tuner/setar-approved.php`
now ships the «شور ـ دو، سل، دو، دو» preset with numbered string choices («سیم ۱»–«سیم ۴»),
provisional illustrative peg highlights and explicit server-only owner-pilot approval
metadata (stripped from browser payload; `teacher_verification_pending` remains true).
Strings 3 and 4 stay separately selectable C3 units. The flag remains default off and is
enabled by the owner/operator on the host after the canonical deployment.
