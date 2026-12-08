## Scope

The intro reminder's second button is renamed from «نمیام» to **«لغو کلاس آشنایی»**, and the duplicate
URL button is dropped, so the student sees one unambiguous action.

What changes:

- `deployment/notifications/whatsapp-templates.json`: `delnavazan_intro_reminder_v5_fa` replaces v4.
  The body loses the «اگر در این جلسه شرکت نمیکنید …» sentence (the single button now says what it
  does) and carries exactly one button: `{"type":"QUICK_REPLY","text":"لغو کلاس آشنایی"}`.
  `delnavazan_intro_reminder_v4_fa` joins `whatsapp-retired-templates.json`; v3 is already listed.
- `TelnyxTemplateRegistry` maps `booking.intro_reminder.student` to v5 with the unchanged order
  `name, instrument, teacher, when, timezone, portal_url`. The catalogue's fa WhatsApp copy stays
  byte-identical to the manifest body after placeholder renaming, as
  `telnyx-integration-contract.php` requires.
- `WhatsAppAbsenceReplyService`: the normalisation is extracted into `normalise()` and the new
  `isIntroCancellationReply()` matches `لغو کلاس`. A reply carrying that phrase skips the enrolled
  lesson lookup entirely and goes straight to the introduction branch, so the phrase can never record
  a Term class absence. `isAbsenceReply()` deliberately still returns false for it.
- `notification-template-readiness-contract.php`: the confirmation keeps its single URL button; the
  reminder must now carry exactly one `QUICK_REPLY` labelled «لغو کلاس آشنایی» and no URL, and the
  copy must name that button.
- `confirmed-intro-cancellation-contract.php` and `telnyx-webhook-intake-unit.php` assert the phrase
  is recognised and that it bypasses the lesson path.
- Inventory regenerated (57 events, 228 routes, 456 templates, 0 missing, 0 invalid).

What deliberately does not change:

- The confirmation template keeps the reviewed `https://delnavazan.com/intro-cancel/` URL button, and
  the email/website copy keeps the `wa.me` cancellation link.
- No delivery outcome, no auto-settlement, no allocation change; the cancellation still runs through
  `IntroLessonLifecycleService::cancelFromVerifiedReply()` with the verified Student binding.
- No workflow or `AGENTS.md` change; the manifest validator's `QUICK_REPLY` support landed in #995.

## Session

`opencode/intro-absence-button-20261208`

## Checks

Native PHP 8.3.35, `tools/ci/check.sh doctor` OK; Docker is unavailable on this host, so the runtime
suites are CI-only.

- `tools/ci/check.sh lint` → 1782 tracked files, whitespace clean.
- `php tools/notifications/inventory.php` → 57 events / 228 routes / 456 templates, all present.
- Green: `telnyx-integration-contract`, `notification-template-readiness-contract`,
  `notification-management-contract`, `notification-copy-integrity-contract`,
  `confirmed-intro-cancellation-contract`, `telnyx-webhook-intake-unit`,
  `operator-refusal-coverage-contract` (1199 codes), `bash deployment/notifications/whatsapp-template-create-contract.sh`,
  `bash deployment/notifications/whatsapp-template-prune-contract.sh`.

## Self-review record

Reviewed at `e225c127ee2cbac459e7d13c267ba3d2601a90ce`:

- One button only, no duplicate label, no URL on the quick reply; provider limits respected (text is
  18 characters, well under the 25-character button limit).
- The phrase routing is verified to bypass the enrolled-lesson branch, so a Term student replying with
  it cannot create an absence claim.
- The catalogue copy and the manifest body are verified identical after renumbering, which is the
  invariant `telnyx-integration-contract` enforces.
- Cancellation behaviour is untouched; only the phrase that triggers it changed.

Deliberately not verified: no live WhatsApp send or tap, because production is read-only for sessions
and Telnyx credentials are unavailable; v5 does not exist at the provider until the create workflow is
dispatched.

## Release order (important)

`70bd14bb` (#995) maps the reminder to `delnavazan_intro_reminder_v4_fa`, which was never created at
the provider, so **it was deliberately not deployed**: doing so would break intro WhatsApp reminders
while the live template is still v3. Production continues to serve `f80d6456`, whose mapping matches
the live template. This PR replaces that mapping with v5, and the intended order is:

1. merge this PR,
2. dispatch `create-whatsapp-templates.yml` (dry_run, then apply with `CREATE_WA_TEMPLATES`) to create v5,
3. deploy the merged SHA,
4. dispatch `prune-whatsapp-templates.yml` (`PRUNE_WA_TEMPLATES`) to retire v3.

## Risk and rollback

Low. Until step 2 the platform still targets a template the provider lacks only in code that is not
deployed. After step 2 and 3 the reminder carries one button. Rollback: revert the merge; the provider
template can be left in place or pruned.

## Production impact

Deploy needed after merge, in the order above. No migration, no option write. The owner still needs to
provision `dzn_absence_reply_system_user_id` for the reply to actually record anything.
