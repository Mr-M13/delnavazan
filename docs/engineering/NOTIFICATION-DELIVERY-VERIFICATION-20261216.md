# Notification delivery verification — 2026-12-16

## Scope

This change verifies and improves existing Student, Teacher and Admin notification handling without changing business authorities, payment flows, lesson scheduling or recipient ownership.

## Changes

### Catalogue and finance exception

- Removed the `booking.payment_unreconciled.admin` (**Intro Payment Captured After Closure**) event from `NotificationCatalogue` and removed its portal-inbox alert call from `IntroPaymentService`.
- Preserved internal financial exception detection: every rejected introductory payment event continues to call `recordRejectedProviderEvent()`, which records a fingerprinted `intro_payment_unreconciled` operational exception through `ExceptionService` on both first settlement and replay.
- Regenerated `platform/docs/NOTIFICATION-TEMPLATE-INVENTORY.{json,md}`. The catalogue now contains 27 events.

### Recipient grouping

- The Notifications workspace now groups the catalogue into **Student**, **Teacher** and **Admin** sections, while preserving category, recipient, channel and status filters.
- The `TASKS`/`taskKey` catalogue taxonomy remains intact for operationally meaningful task metadata and contracts.

### Production-routed external channel tests

- Added a **Test external channels** panel in Notifications with Email, SMS and WhatsApp buttons and configurable test destinations.
- Defaults: test email `hamed.moqadasi@yahoo.com`, test phone `+61481122452`.
- Email and SMS use the configured production `NotificationProviderBindings` transport ports:
  - Email: `WordPressEmailTransport` → `NotificationProviderBindings::sendEmail` → `DelnavazanEmailRenderer::send`.
  - SMS: `SmsTransport` → `SmsIrAdapter::send`.
  - WhatsApp: `MetaWhatsAppAdapter::sendEventOnce` with the reviewed Meta event template and template mapping authority.
- Copy is resolved through `NotificationCopyResolver` using catalogue preview variables; no direct `sendTest()` adapter method or direct `wp_mail()` call is used by the test panel.
- Attempts are recorded in bounded option history (`dzn_notification_test_history_v1`, 25 rows) with `handed_off`, `uncertain` or `failed` status, safe failure reason/message, provider evidence flags, timestamp and `retry_of`.
- Retry creates a new attempt with a fresh idempotency key and the recorded destination. A successful hand-off is explicitly not described as mailbox or device delivery confirmation; confirmed delivery still requires provider/mailbox evidence.

### Email deliverability and spam placement

- `WordPressMailSettings::transportConfigured()` now reports email ready in both host-mail and SMTP modes, so the production email binding is registered when WordPress mail is ready.
- `DelnavazanEmailRenderer::sendRendered()` adds standard transactional headers:
  - `Reply-To: admin@delnavazan.com`
  - `Auto-Submitted: auto-generated`
  - `X-Auto-Response-Suppress: All`
- The renderer keeps its HTML shell, inline styling and plain-text `AltBody` alternative.
- The Notifications test panel shows the configured From address and transport mode plus explicit SPF, DKIM and DMARC alignment guidance. Operators must verify mailbox placement (inbox vs Spam) and DNS authentication records on the sending domain; application code cannot guarantee inbox placement.

### Delivery status, failure reporting and retry

- Test attempts distinguish hand-off, uncertain provider outcome and failure, with safe messages shown in the panel.
- Existing shared delivery status vocabulary remains unchanged: queued/handed off are separate from provider-confirmed delivery, and exact retry remains bound to one notification attempt.
- Contracts cover configuration persistence, default destinations, production provider composition (no test-only sender), deliverability headers, controlled failure reporting, retry linking, removed catalogue event and preserved internal finance exception.

## Verification

All checks were run on native PHP 8.3 with the repository CI extensions. See the pull request for the exact check commands, head SHA and environment evidence.

## Verification note

- Existing Student, Teacher and Admin catalogue events were audited (27 events after removal): 17 Student, 7 Teacher and 3 Admin. Production sender paths, channel policy, provider bindings, delivery status vocabulary, failure reporting and exact retry contracts are covered by the notification source-contract and unit suites.
- Live mailbox and provider delivery cannot be proven from repository code or native tests alone. After deployment, an operator must use the Notifications test panel and existing delivery diagnostics to confirm provider hand-off, inspect mailbox/Spam placement and rely on provider delivery evidence before declaring a live channel verified.
- The pre-existing legacy Integrations connectivity tests remain separate and are not used by the new Notifications workspace test panel.
