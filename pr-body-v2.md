## Scope

Meta holds the enrolment follow-up template as **MARKETING**, and `TelnyxTemplateAuthority` refuses any provider row whose category is not `UTILITY`, so that notice can never be sent. The copy also asked the Student to pay, which is the purchase prompt Meta classifies as marketing.

This rewrites the follow-up as a status notice with no payment wording, in the wording the owner reviewed:

```
درود {{name}} عزیز،

ثبت‌نام شما در دوره «{{course}}» با استاد {{teacher}} هنوز تکمیل نشده است.
برای نهایی‌کردن ثبت‌نام، لطفا به حساب کاربری خود مراجعه کنید.

پس از تکمیل ثبت نام، جلسات آموزشی شما به‌صورت خودکار در حساب کاربری‌تان ایجاد می‌شوند.
اگر پرسشی دارید یا به راهنمایی نیاز دارید، خوشحال می‌شویم با ما در تماس باشید.

{{survey_url}}

با مهر،
تیم دلنوازان
```

- Variables stay four, in sentence order: `name, course, teacher, survey_url`; `TelnyxTemplateRegistry` order follows so provider parameters line up with the body.
- The English body mirrors the same sentences and holds exactly four paragraph breaks, matching the readiness rule.
- Template name stays `delnavazan_enrolment_followup_v2_fa` — it was never created at the provider (the earlier attempt was refused with a transient `503`), so no third version is needed.

What does not change: the admin alert (`delnavazan_admin_new_intro_v5_fa`, already created as UTILITY), the event variable declarations, the email and website copy, and every other template.

## Checks

Native PHP 8.3.35:

- `telegram`-free statement: `tools/ci/check.sh lint` → `OK php -l 1782 tracked files; whitespace clean`.
- `platform/tests/telnyx-integration-contract.php` → passed.
- `platform/tests/notification-template-readiness-contract.php` → passed.
- `platform/tests/notification-management-contract.php` → passed.
- `platform/tests/notification-copy-integrity-contract.php` → passed.
- `bash deployment/notifications/whatsapp-template-create-contract.sh` and `...-prune-contract.sh` → PASS.
- `php tools/notifications/inventory.php` → 57 events, 228 routes, 456 templates, 456 present, 0 missing, 0 invalid.

## Self-review

Reviewed at `204c8507`: the wording is exactly the owner’s; the four placeholders appear once each in order; the manifest body and the catalogue fa copy are byte-identical after renumbering; the English copy carries the same placeholder set; the registry order matches the body order; no other event copy was touched; no workflow or `AGENTS.md` change.

Not verified: Meta’s verdict. The category is Meta’s judgement, and this submission only removes the purchase prompt — if it is still rated marketing, the durable answer is a marketing opt-in, not another reword.

## Production impact

Deploy after merge, then create the template at the provider before the code that references it is live; until it exists the authority keeps refusing the row and the message is not sent.
