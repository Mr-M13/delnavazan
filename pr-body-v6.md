## Scope

Meta rejected the redesigned intro reminder with **`INCORRECT_CATEGORY`**. A reminder about a
*free* introductory class is a marketing message in Meta's classification, not a utility message, so
the approved template set can never accept it while it is submitted as `UTILITY`.

This change makes the template category a per-template property and resubmits the reminder
correctly:

- `deployment/notifications/whatsapp-template-plan.py`: `REQUIRED_CATEGORY` stays `"UTILITY"` as the
  default, and a new `ALLOWED_CATEGORIES = ("UTILITY", "MARKETING")` is the closed set the manifest
  may name. Validation reads `template["category"]` (defaulting to the existing constant) and the
  create payload sends that category instead of a hard-coded one. Nothing else about creation
  changes: still list → skip existing → create only missing, still 409-as-skip, still no update or
  delete verb.
- `deployment/notifications/whatsapp-templates.json`: the intro reminder becomes
  `delnavazan_intro_reminder_v6_fa` with `"category": "MARKETING"`. Its body, variables, samples and
  its single `QUICK_REPLY` «لغو کلاس آشنایی» are **unchanged** from the reviewed v5 submission.
- `deployment/notifications/whatsapp-retired-templates.json`: `delnavazan_intro_reminder_v5_fa` is
  added to the retired list (rejected by Meta as `INCORRECT_CATEGORY`), so the prune workflow owns it.
- `platform/src/Integrations/Notifications/TelnyxTemplateRegistry.php`: the event maps to v6.
- `platform/tests/telnyx-integration-contract.php`: the blanket “every template is UTILITY” check is
  replaced by a per-event expectation — `booking.intro_reminder.student` must be `MARKETING`, every
  other reviewed template must still be `UTILITY`. This is tighter, not looser: a new marketing
  template for any other event fails the contract.
- `platform/tests/notification-template-readiness-contract.php` and
  `platform/docs/NOTIFICATION-TEMPLATE-INVENTORY.{json,md}` follow the v6 name.

What deliberately does not change:

- No workflow and no `AGENTS.md` edit (the tooling and the already-gated contracts changed, not the
  release surface).
- No copy change: the reminder still names the student, the instrument, the Teacher, the time in the
  student's timezone and the account, and still offers the one cancellation quick reply.
- No delivery outcome, no settlement, no allocation change: a «لغو کلاس آشنایی» reply only cancels
  the confirmed introduction through the reviewed cancellation authority, exactly as merged in #996.

## Session

`opencode/intro-absence-button-20261208`

## Checks

Environment: **native PHP 8.3.35**, `tools/ci/check.sh doctor` OK; Docker is unavailable on this host,
so runtime suites were not run locally and the PR runtime gate is the authority.

- `tools/ci/check.sh lint` → `OK php -l 1782 tracked files; whitespace clean (worktree, index, committed)`.
- `python3 -m py_compile deployment/notifications/whatsapp-template-plan.py` → OK.
- `bash deployment/notifications/whatsapp-template-create-contract.sh` → PASS.
- `bash deployment/notifications/whatsapp-template-prune-contract.sh` → PASS.
- `php platform/tests/telnyx-integration-contract.php` → passed.
- `php platform/tests/notification-template-readiness-contract.php` → passed.
- `php platform/tests/notification-management-contract.php` → passed.
- `php platform/tests/operator-refusal-coverage-contract.php` → OK (1199 codes, 323 explained, 876 baselined).
- `php tools/notifications/inventory.php` → 57 events, 228 routes, 456 templates, 456 present,
  0 missing, 0 invalid.

## Self-review record

Reviewed at head `cd3437a83b5bd3fc23b7325f2f7f2e2af1818ddb` (diff read in full):

- Verified the category is only widened for templates that explicitly name `MARKETING`; an unknown or
  misspelled category is still refused before any provider call, and the default remains `UTILITY`.
- Verified the create payload sends the validated value, so the manifest and the provider submission
  cannot diverge.
- Verified the contract now fails a `MARKETING` template for any event other than the intro reminder,
  and still fails the reminder if it regresses to `UTILITY`.
- Verified the body, variables, samples and button are byte-identical to the v5 submission that was
  rejected *only* for category, so this resubmission does not smuggle in a content change.
- Verified v5 is retired rather than deleted, so the prune workflow owns the cleanup and nothing is
  silently orphaned.

Deliberately not verified: no provider call was made from this host (creation happens only through the
protected workflow), and Meta's approval of v6 cannot be predicted — it must be confirmed after the
apply run.

## Risk and rollback

Low. The tooling change is additive and closed-set; the only template whose category changes is the
one Meta has already told us is misclassified. If v6 is rejected again, revert this merge and the
reminder stays on the previous mapping; email and portal reminders are unaffected either way.

Rollback: revert the merge, re-point the registry at the previous template name, and leave v6 in the
retired list for prune.

## Production impact

Code change in the plugin and the deployment tooling: production needs a dispatch after merge. No
migration. Release order: merge → create v6 through `create-whatsapp-templates.yml` (`apply`) →
confirm Meta approval → deploy the merged SHA → prune the rejected versions.
