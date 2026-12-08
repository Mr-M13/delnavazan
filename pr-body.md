## Scope

Publishes the **admin new-intro alert** and the **Student enrolment follow-up** as Utility WhatsApp
templates, because the two current provider rows are held as **MARKETING** and
`TelnyxTemplateAuthority` deliberately refuses any non-Utility row for a transactional event
(“Business-initiated sending will not start”, “Missing or unapproved template”).

What changes:

- **Admin alert** → new provider template `delnavazan_admin_new_intro_v5_fa` (`UTILITY`), variables
  `learner_name, instrument, requested_time, queue_url`. Body is the reviewed transactional copy and
  carries no extra identifiers:
  `درخواست کلاس آشنایی جدید — هنرجو {{1}}، ساز {{2}}، زمان {{3}}.  {{4}} — دلنوازان`
- **Enrolment follow-up** → new provider template `delnavazan_enrolment_followup_v2_fa` (`UTILITY`),
  variables `name, teacher, course, survey_url`. Body keeps the reviewed wording; the teacher is
  named before the course because Meta positional parameters must follow the declared order.
  Exactly four paragraph breaks, so the conversational limit holds.
- Both locales of the catalogue WhatsApp copy are updated to match the manifest byte-for-byte, and the
  English admin copy now uses the same four placeholders as the Persian one.
- `delnavazan_admin_new_intro_v4_fa` and `delnavazan_enrolment_followup_fa` are added to
  `deployment/notifications/whatsapp-retired-templates.json` so the prune workflow can retire them
  once the replacements are approved. The retired list is de-duplicated by `(name, language)`.
- Inventory regenerated.

What deliberately does not change:

- Event variable declarations, email copy and website copy are untouched; only the manifest's own
  variable list shrinks (allowed: a manifest list may be a subset), so no other channel loses content.
- No workflow or `AGENTS.md` change; no delivery outcome, settlement or allocation change.

## Session

`opencode/whatsapp-utility-20261208`

## Checks

Environment: **native PHP 8.3.35**, Docker unavailable (runtime suites are CI-only).

- `php platform/tests/telnyx-integration-contract.php` → passed (manifest ↔ catalogue byte equality,
  fa/en placeholder parity, positional order).
- `php platform/tests/notification-template-readiness-contract.php` → passed.
- `php platform/tests/notification-management-contract.php` → passed.
- `php platform/tests/notification-copy-integrity-contract.php` → passed.
- `bash deployment/notifications/whatsapp-template-create-contract.sh` → PASS.
- `bash deployment/notifications/whatsapp-template-prune-contract.sh` → PASS.
- `php tools/notifications/inventory.php` → 57 events, 228 routes, 456 templates, 456 present,
  0 missing, 0 invalid.
- `tools/ci/check.sh lint` → 1782 tracked files, whitespace clean.

## Self-review record

Reviewed at `d48a76218cf1aee3c8d4e6610bb1453acd8cfbb5`:

- Exactly the six expected files changed; no stray untracked file in the worktree.
- Both new bodies use every declared manifest variable once, in order, with no named placeholder and
  no leading/trailing parameter.
- Persian and English WhatsApp copies carry the same placeholder set per event.
- The old names remain resolvable only through the retired list; nothing references them from the
  registry.
- Email and website copy were not touched, so no Student or administrator loses information on those
  channels.

Deliberately not verified: Meta's verdict on the two new templates (they do not exist at the provider
until the create workflow runs), and no live send was attempted because production is read-only for
sessions.

## Risk and rollback

Low: the change is inert until the provider templates exist and are approved; the current rows stay in
place and are only pruned afterwards. Rollback is a revert of the merge, which restores the previous
mapping without any data repair.

## Production impact

Code deploy needed after merge; no migration. Release order matters: **create the two templates at the
provider first**, confirm they are approved, then deploy so the authority can map them.
