# DelKook Setar pilot preset handoff — «شور ـ دو، سل، دو، دو»

Date: 2026-12-15
Session: `ses_d8892cc9bffeQ2pxjHMx7W70Ki`
Branch: `tuner/setar-shur-preset-20261215`
Status: **preset candidate prepared, pending Setar-teacher verification; not activated**

## Preset definition

- Instrument / variant: `سه‌تار` / `سه‌تار چهارسیم` (`setar` / `setar-four-string`, four strings, preselected)
- Mode: `دستگاه شور` (`dastgah-shur`)
- Preset: **«شور ـ دو، سل، دو، دو»** (`shur-doo-sol-doo-doo`)
- Immutable revision: `shur-doo-sol-doo-doo-r1`
- Reference pitch: **A4 = 440 Hz**, explicit `a4_hz: 440` on every target
- Accidental: natural on all four strings; fixed-do labels written with بکار
- Provisional measurement policy (pending teacher confirmation): tolerance 5 cents per string (`allowed_tolerances_cents: [5]`), approved range 100–1000 Hz, no tighter per-string bounds.

## Targets calculated with existing `TuningMath::targetHz()`

Formula: `Hz = A4 × 2^((semitoneIndex − 69 + offsetCents / 100) / 12)`, with natural offset 0 and A4 = 440 Hz. Rounded display values from the brief are not stored as targets.

| Physical order | Unit ID | Proposed peg ID | Display label | Note | Target definition | Exact resolved target Hz | Display (2 dp) |
|---|---|---|---|---|---|---|---:|---:|
| 1 | `setar-string-1` | `setar-peg-1` | سیم سفید | C4 natural | `C`, octave 4, `natural`, `a4_hz: 440` | `261.6255653005986` | `261.63` |
| 2 | `setar-string-2` | `setar-peg-2` | سیم زرد | G3 natural | `G`, octave 3, `natural`, `a4_hz: 440` | `195.99771799087463` | `196.00` |
| 3 | `setar-string-3` | `setar-peg-3` | سیم مشتاق | C3 natural | `C`, octave 3, `natural`, `a4_hz: 440` | `130.8127826502993` | `130.81` |
| 4 | `setar-string-4` | `setar-peg-4` | سیم بم | C3 natural | `C`, octave 3, `natural`, `a4_hz: 440` | `130.8127826502993` | `130.81` |

Displayed note labels are `دو بکار`, `سل بکار`, `دو بکار`, `دو بکار` (octave remains encoded by the target definition and advanced view).

## Owner confirmation recorded

> **Hamed confirmed on 2026-12-15 that strings 3 (سیم مشتاق) and 4 (سیم بم) are in unison at C3 for this preset.**

This confirmation is recorded in the pending source metadata (`owner_confirmation`) and in this handoff. It is not present in the public browser projection. The two unison strings remain separate tuning units:

- `setar-string-3` and `setar-string-4` have distinct `unit_id` and `peg_id` values, separate SVG string/peg highlights, separate list buttons and separate progress/recheck status.
- Target Hz is identical, so the learner's explicit selection determines which unit is checked. Progress is attributed only to the selected unit; rechecking one does not clear the other. Audio alone is never claimed to identify which same-pitch string was plucked.

## Pending teacher verification before activation

The source file is `platform/content/tuner/setar-shur-doo-sol-doo-doo-pending.php` with `status: pending_teacher_review`. It has:

- `illustration.reviewed: false` and `copy.teacher_reviewed: false`;
- `teacher_review.teacher_approved`, `copy_reviewed`, `illustration_reviewed` all `false` with blank reviewer/date;
- a provisional schematic perspective text and proposed string→peg IDs/order (1–4 top-to-bottom in the schematic). **The physical peg mapping and illustration have not been verified by the Setar teacher.**

The Setar teacher must verify and sign off:

1. The row/order in the illustration matches the actual viewing perspective and physical string order: 1 سیم سفید (C4), 2 سیم زرد (G3), 3 سیم مشتاق (C3), 4 سیم بم (C3), with the two C3 strings visually distinguishable by label/peg position.
2. The 1:1 mapping of each string to its actual peg (proposed `setar-string-1..4` → `setar-peg-1..4`; adjust if the teacher's perspective requires a different order/ID assignment before activation).
3. The fixed orientation and perspective sentence (`illustration.perspective_fa`).
4. The learner copy «سیم انتخاب‌شده را به‌تنهایی به صدا درآورید» and «سیم و گوشی مشخص‌شده را بررسی کنید».
5. The provisional tolerance (5 cents) and frequency bounds (100–1000 Hz), or provide approved replacements.

After verification, promote the source to the existing approved path rather than copying into a live plugin directory:

- set `status` to `teacher_approved`, flip the teacher/illustration/copy review booleans to true, fill the real `reviewed_by` and `reviewed_at`, update any teacher-corrected mapping/illustration/bounds, and save as `platform/content/tuner/setar-approved.php` (server-only, `.htaccess` deny-all, ABSPATH guard).
- Until then `TunerCatalogue` fails closed for the pending source: `/tuner/` renders the unavailable state with no audio controls, no microphone request and no controls when the pilot flag is enabled.

## Route visibility and activation

`/tuner/` remains an unlisted public route: not added to navigation, sitemaps, dashboards, accounts or invitations; noindex/no-store headers; canonical omitted; signed-out access allowed (not in the protected route list). The feature flag stays default off (`DZN_TUNER_PILOT_ENABLED` / option `dzn_tuner_pilot_enabled` exact `"1"`).

After the teacher-approved file is merged to `main`:

1. Dispatch only the canonical `Deploy production` workflow from `main` with the exact full `origin/main` SHA; verify deployment record, build identity, smoke and deployed SHA.
2. Owner/operator enables the existing flag (constant or option); this session cannot perform production writes.
3. Open `https://delnavazan.com/tuner/` signed out in a fresh browser and verify the exact preset, four notes before listening, separate C3 strings/pegs/progress, target Hz (`261.63`, `196.00`, `130.81`, `130.81` display), mic/reference lifecycle, noindex/no-store and absence from navigation.
4. Disable by unsetting the flag first; no migration exists in this change.

## Automated evidence

- `platform/tests/fixtures/tuner-setar-shur-doo-sol-doo-doo-projection.json` is a test-only projection fixture generated from the approved-shape clone; excluded from production data path.
- `tuner-catalogue-unit.php` verifies pending source fails closed, exact Persian name, four separate units/pegs, exact TuningMath values, identical C3 Hz for strings 3/4 with distinct IDs, explicit A4=440, public projection omits Hamed/owner/reviewer/pending metadata, and projection fixture matches server output.
- `tuner/pilot-model.test.mjs` verifies the Shur projection loads through the browser model with four physical labels, exact targets, separate C3 selection and pegs.
- `tuner/tuning-session.test.mjs` verifies strings 3 and 4 are tuned separately by learner selection, each selection changes the target revision token and requires fresh onset, progress/recheck stays per unit, and the other unison string is unaffected.
- `tuner-pilot-unit.php` verifies the pending preset path renders unavailable with no audio controls, while an approved-shape copy renders four distinct note rows/pegs/strings/buttons with the exact labels and display Hz, and browser payload omits owner/reviewer metadata.

Checks run on native macOS host PHP 8.3.35 / Node v24.10.0 (results recorded in PR):

- `tools/ci/check.sh doctor`, `tools/ci/check.sh lint`, `git diff --check`
- `node --test --test-timeout=15000 platform/tests/tuner/*.test.mjs`
- `node platform/tests/tuner/phase1-benchmark.mjs`
- tuner PHP units/contracts plus PWA/SEO contract checks.

## Owner activation update — 2026-12-15 (unlisted pilot version)

After the candidate PR merged, the Academy owner explicitly authorized a working
unlisted pilot version without waiting for precise string-to-peg mapping or final
frequency-band verification:

> «No need for super accurate string to peg mapping as long as they can just choose
> string number one two three four that's it that's all they need they don't need to
> be connected to the peg and the frequency bands will be verified later don't worry
> about it they just give us a version so we can work with it.»

To make the preset usable while preserving the existing fail-closed validator, the
same preset is now shipped at the existing server-only approved path
`platform/content/tuner/setar-approved.php`:

- `owner_pilot_approval` records Hamed (Academy owner) on 2026-12-15, scope
  «unlisted signed-out Setar pilot», and explicitly states teacher verification is deferred.
- `teacher_verification_pending` keeps all four pending flags set (physical
  string-to-peg mapping, illustration perspective, learner copy, tolerance/bounds).
- `teacher_review.reviewed_by` truthfully labels the approval as owner pilot activation
  with teacher verification deferred; it does not claim a Setar teacher reviewed it.
- Display labels are numbered for direct learner selection: «سیم ۱ — سیم سفید»,
  «سیم ۲ — سیم زرد», «سیم ۳ — سیم مشتاق», «سیم ۴ — سیم بم». Strings 3 and 4 remain
  separate selectable C3 units with separate progress; the generic one-to-one peg
  highlight is illustrative only and does not need to match the physical peg order.
- All owner/reviewer/pending metadata is server-only and is stripped from the browser
  projection; the projection schema and frequency calculations are unchanged.
- The active file is deployed with `platform/content` (deploy archive includes
  `platform/content/tuner/setar-approved.php` and its deny-all `.htaccess`), so it
  survives deployment without copying into a live plugin directory.
- The pilot route flag remains default off; an owner/operator still enables
  `DZN_TUNER_PILOT_ENABLED` or option `dzn_tuner_pilot_enabled=1` after deployment.
