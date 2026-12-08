## Scope

The introduction reminder WhatsApp template can now be answered with one tap, and that tap cancels
the confirmed introduction instead of only reaching a human on WhatsApp.

What changes:

- **Template `delnavazan_intro_reminder_v4_fa`** (replaces `v3`): same body and the same
  «لغو کلاس آشنایی» URL button, plus one sentence and one `QUICK_REPLY` button «نمیام». An approved
  Meta button is immutable, so the reminder needed a new version; `v3` is listed in
  `deployment/notifications/whatsapp-retired-templates.json` for the reviewed prune workflow.
- **Registry and catalogue** move to `v4` with the unchanged variable order
  `name, instrument, teacher, when, timezone, portal_url`, so the delivered message still names the
  Student, the instrument and the Teacher. The catalogue's WhatsApp copy is byte-identical to the
  manifest body, as `telnyx-integration-contract` requires.
- **Inbound reply**: when a recognised absence reply has no enrolled lesson to attach to (the
  introduction case), `WhatsAppAbsenceReplyService` now looks for exactly one confirmed introduction
  for that Student inside the same −6h/+26h horizon, narrows several candidates to the one whose
  `intro_reminder` was actually queued, and cancels it through `IntroLessonLifecycleService` —
  which queues the reviewed Student and Teacher cancellation notices and the Google Calendar/Meet
  retraction. Nothing is inferred about attendance or payment.
- **Verified identity, not a session**: `IntroLessonLifecycleService::cancelFromVerifiedReply()`
  takes the Student id proven by the contact projection and binds it to
  `booking_requests.student_id`; another owner is refused, and the audit attribution is
  `student_reply`, so the record never claims a portal session or an administrator acted.
- **Refusals are explicit**: a started introduction is *not* auto-closed — a no-show is an
  administrator attestation — and an unclear match is refused (`whatsapp_absence_intro_ambiguous`)
  rather than guessed. Both are visible outcomes on the webhook row.
- **Template manifest validator** now accepts a `QUICK_REPLY` button (fixed text, ≤25 characters,
  no placeholder) beside a static URL button, so the offline contract can describe what Meta
  actually approved.

What deliberately does not change:

- No new delivery outcome, no auto-settlement, no replacement-allocation change.
- No outbound free-form WhatsApp message is ever sent; the quick reply only produces the inbound
  text the Student's own WhatsApp sends.
- No `.github/workflows/**` or `AGENTS.md` change: only already-gated test files were extended.

## Session

`opencode/intro-absence-button-20261208`

## Checks

Environment: **native PHP 8.3.35**, `tools/ci/check.sh doctor` OK. Docker is unavailable on this
host, so the runtime suites were not run locally; the PR runtime gate is the authority.

- `tools/ci/check.sh lint` → `OK php -l 1782 tracked files; whitespace clean (worktree, index, committed)`.
- `python3 -m py_compile deployment/notifications/whatsapp-template-plan.py` → OK.
- `php tools/notifications/inventory.php` → 57 events, 228 routes, 456 templates, 456 present,
  0 missing, 0 invalid.
- Green: `telnyx-integration-contract`, `telnyx-webhook-intake-unit`, `telnyx-template-discovery-unit`,
  `telnyx-template-authority-unit`, `telnyx-whatsapp-test-template-unit`,
  `notification-template-readiness-contract`, `notification-management-contract`,
  `notification-management-unit`, `notification-copy-integrity-contract`,
  `notification-preview-unit`, `notification-admin-language-contract`,
  `confirmed-intro-cancellation-contract`, `operator-refusal-coverage-contract`
  (`OK (1199 codes, 323 explained, 876 baselined)`), `missed-lesson-replacement-contract`,
  `student-schedule-payments-contract`, `booking-intro-portal-contract`,
  `lesson-lifecycle-notification-unit`.
- `bash deployment/notifications/whatsapp-template-create-contract.sh` → PASS;
  `bash deployment/notifications/whatsapp-template-prune-contract.sh` → PASS;
  `bash deployment/qa/publish-articles-contract.sh` → PASS.
- The create contract caught a real gap: the offline validator refused any button that was not a
  URL, which would have blocked the reviewed manifest. It now validates quick replies explicitly
  instead of being loosened.

## Self-review record

Reviewed at head `741471c034b19aeefdf6ee137238ca2e7c828633` (diff read in full):

- **Authority**: the reply path cannot cancel a booking it does not own — the verified Student id is
  compared with `booking_requests.student_id`, and the refusal is an `InvalidArgumentException`, not
  a silent success. It runs inside the existing owner-provisioned `AttendanceReplySystemActor`, so
  an unprovisioned environment records nothing.
- **Determinism**: candidates are narrowed by the reminder row that was actually queued; if that
  still leaves zero or several, the reply is refused. A started introduction is refused rather than
  closed, because only an administrator may attest a no-show.
- **Truthfulness**: the audit attribution is `student_reply`; the cancellation is the reviewed one,
  so notices say the introduction was cancelled and no attendance or payment conclusion is drawn.
- **Reversibility**: the same reviewed cancellation, so the existing reversal path applies; the
  template change is a new provider version with `v3` still available until the prune is dispatched.
- **Contract coverage**: the gated readiness contract now proves the reminder carries exactly the two
  reviewed buttons and that the copy names the button the Student is asked to press; the gated
  cancellation contract proves the verified-sender entry point and its binding.

Deliberately not verified: no live WhatsApp message was sent and no quick reply was tapped, because
production is read-only for sessions and Telnyx credentials are not available on this host; the v4
template does not exist at the provider until the owner dispatches the create workflow. The cancel
path was reviewed as source and covered by the source contract, not executed against a booking.

## Risk and rollback

Low. Until `delnavazan_intro_reminder_v4_fa` is created and the platform is refreshed, reminders keep
using `v3` and nothing changes for Students. Once v4 is live, a reply can only cancel the Student's
own confirmed future introduction, and any ambiguity is refused with a visible outcome.

Rollback: revert the merge; the provider template can stay (an unreferenced template sends nothing)
or be pruned, and no data repair is required.

## Production impact

Code and template-manifest change: a production dispatch is needed after merge (canonical Deploy
production workflow from `main` with the exact merge SHA). No migration is added.

Owner follow-up after the deploy, in this order:

1. dispatch `create-whatsapp-templates.yml` (`dry_run`, then `apply`, `CREATE_WA_TEMPLATES`) to create
   `delnavazan_intro_reminder_v4_fa`;
2. Integrations → WhatsApp → “Refresh approved templates” so the platform maps the approved version;
3. dispatch `prune-whatsapp-templates.yml` (`PRUNE_WA_TEMPLATES`) to retire `v3`;
4. for the reply to record anything, `dzn_absence_reply_system_user_id` must be provisioned (Phase 3).
