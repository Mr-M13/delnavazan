## Scope

Meta refuses to create a **Utility** version of the enrolment follow-up: submitting the payment-free copy returned error 100 / subcode 2388025, “Message template category is invalid”, with `is_transient: false`. The same content was already approved as **Marketing**. The owner has decided this is a service reminder about an enrolment the Student already started, so a Marketing row may be used for this one event — without collecting a separate marketing opt-in.

What changes:

- `TelnyxTemplateAuthority` gains a named allowlist, `MARKETING_EVENTS = array('post_intro.survey.student')`. The mapping gate now accepts a `MARKETING` provider row only for those events and keeps requiring `UTILITY` for every other event; the original “not a Utility template” refusal reason is retained for everything else. Nothing else in the gate loosened — event key, audience, language, variable order and declared-variable checks are unchanged.
- `deployment/notifications/whatsapp-template-plan.py` accepts a per-template category from the closed set `UTILITY`/`MARKETING` and posts that value, while the reviewed default line `REQUIRED_CATEGORY = "UTILITY"` stays exactly as the create contract requires.
- The manifest declares `MARKETING` for the single reviewed entry `delnavazan_enrolment_followup_v2_fa`, whose body is the owner-approved payment-free copy with variables `name, course, teacher, survey_url`, byte-matched in the Persian and English catalogue copy.
- `telnyx-integration-contract.php` now expects `MARKETING` for `post_intro.survey.student` and `UTILITY` for every other template — tighter than the old blanket check, not looser.
- `notification-management-contract.php` pins the new policy precisely: the exact `$utility`/`$marketingAllowed` expressions, the one-event allowlist and the retained refusal reason.
- `telnyx-template-authority-unit.php` proves both directions: a Marketing row for the named event maps, and a Marketing row for any other event still fails with `contract_mismatch`.

What deliberately does not change: no other event may use a marketing template, no consent or opt-in flow is added, no delivery outcome or settlement rule changes, and no workflow or AGENTS.md file is edited.

## Session

`opencode/marketing-followup-authority-20261208`

## Checks

Native PHP 8.3.35 (`tools/ci/check.sh doctor` OK; Docker unavailable on this host, so the runtime suites are CI-only).

- `notification-management-contract` → passed
- `notification-template-readiness-contract` → passed
- `notification-copy-integrity-contract` → passed
- `telnyx-integration-contract` → passed
- `telnyx-template-authority-unit` → passed
- `bash deployment/notifications/whatsapp-template-create-contract.sh` → PASS
- `bash deployment/notifications/whatsapp-template-prune-contract.sh` → PASS
- `php tools/notifications/inventory.php` → 57 events, 228 routes, 456 templates, 456 present, 0 missing, 0 invalid
- `tools/ci/check.sh lint` → `OK php -l 1784 tracked files; whitespace clean`

## Self-review record

Reviewed at `7479b05c523a5fdd3c15968e746f8a4992136256`:

- The relaxation is scoped by an exact string comparison against a one-element allowlist; there is no prefix or wildcard match, so a new event cannot inherit it.
- Every pre-existing condition on the mapping gate is untouched, including the variable-order and declared-variable checks, so a marketing row cannot smuggle a mismatched contract.
- The refusal path still returns `contract_mismatch` with the “not a Utility template” reason for every other event, and the unit test asserts that.
- The tooling change only widens the accepted category set; the reviewed default constant stays intact for the create contract.
- The contract assertion was tightened rather than deleted: it now pins the allowlist, both expressions and the refusal reason.

Deliberately not verified: no live send was made (production is read-only for sessions and the template must be created and approved first); the Marketing verdict on the new submission is Meta's to give.

## Risk and rollback

Moderate and contained: the only behavioural change is that one named event may map a marketing provider row. Risk is a marketing-classified message being filtered by WhatsApp, which the owner has accepted for this service reminder. Rollback is a revert; the mapping simply returns to `contract_mismatch`.

## Production impact

Deploy needed after merge. Release order: merge → create `delnavazan_enrolment_followup_v2_fa` as MARKETING via the protected template workflow → confirm Meta approval → deploy the merge SHA.
