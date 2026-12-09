# WhatsApp template sheet (Meta Cloud API)

Operator runbook for Delnavazan business-initiated WhatsApp templates. All sample data is synthetic;
no real student, teacher or payment data appears in this sheet or in the manifest it references.

## Source of truth

The machine-readable contract is `deployment/notifications/meta-whatsapp-templates.json`: exactly 20
templates covering the ten allowlisted events in `fa-IR` and `en`. Every entry records its event,
audience, Meta category, reviewed name, positional `variable_order`, synthetic samples and review
state. The code registry is `MetaWhatsAppTemplateRegistry`; a template is never sent just because it
exists locally.

The allowlist is closed. Payment, refund, reschedule, cancellation, enrolment-activation and every
Teacher event are not eligible for WhatsApp. Teacher notices are SMS-only through SMS.ir.

| Event key | Template (fa / en) | Audience |
|---|---|---|
| `booking.confirmed.student` | `dzn_intro_confirmed_v1` | Student |
| `booking.intro_reminder.student` | `dzn_intro_reminder_24h_v1` | Student |
| `post_intro.invitation.student` | `dzn_intro_completed_next_step_v1` | Student |
| `post_intro.survey.student` | `dzn_intro_waiting_conversion_v1` | Student |
| `lesson.reminder.student` | `dzn_class_reminder_v1` | Student |
| `renewal.reminder_14d.student` | `dzn_term_renewal_14_days_v1` | Student |
| `renewal.reminder_7d.student` | `dzn_term_renewal_7_days_v1` | Student |
| `renewal.reminder_due.student` | `dzn_term_renewal_today_v1` | Student |
| `renewal.term_lapsed.student` | `dzn_term_expired_v1` | Student |
| `booking.submitted.admin` | `dzn_admin_new_intro_v1` | Administrator |

Locales use Meta language codes `fa` and `en`; the same reviewed name is submitted once per language.
All ten templates are Utility. The confirmation carries no button; only the 24-hour reminder carries the
single static Quick Reply `لغو کلاس آشنایی` / `Cancel intro lesson`. Meta approval is external
evidence and is never assumed.

## Creation path (audited workflow)

1. The owner adds `META_ACCESS_TOKEN` and `META_WABA_ID` as GitHub **environment secrets**.
2. Run `.github/workflows/create-meta-whatsapp-templates.yml` from `main` with the exact current
   `main` SHA and the `CREATE_WA_TEMPLATES` confirm token. The default mode is `dry_run`; review the
   plan, then run with `mode=apply`.
3. The workflow lists existing templates and creates only missing reviewed names with ~2s pacing.
   It cannot update, delete, send a message, deploy or migrate.
4. Wait for each template to reach `APPROVED` in the Meta WhatsApp Business Account.
5. In **Integrations → WhatsApp → “Refresh approved Meta templates”**, run discovery. It records the
   provider status, category and body parameter count; it maps an event only when all three match the
   reviewed contract.

Do not add credentials to the repository; the workflow reads them only from environment secrets.
Template deletion is deliberately not automated. Remove a retired template only through the reviewed
operator process after its replacement is approved.

## What the notification editor shows

Open **Notifications → Templates → WhatsApp** for one event. The provider panel is read-only:

- **Linked template** — the reviewed Meta name and language. When nothing is usable it says
  **Not linked** and names the template the event expects.
- **Provider status** — the refreshed `APPROVED` / `PENDING` / `REJECTED` state, category, parameter
  count and last verification time.
- **Provider body** — Meta does not return the approved body through discovery, so the panel states
  that the body has not been captured. The reviewed local copy remains the editable representation.
- **Refresh provider templates** — re-runs read-only Meta discovery and returns to the same event. It
  never sends a message and never changes a published local version.
- **Mapping status** — only a refreshed, approved, category- and parameter-matching template can claim
  the event. A contract mismatch or a pending/rejected template cannot be overridden by an
  administrator.

If delivery is refused, correct the template in the Meta WABA, wait for approval, then refresh. Never
substitute SMS, email or a different WhatsApp template automatically.
