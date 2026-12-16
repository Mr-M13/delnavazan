# Notification Rule Engine — Admin-Configurable Notifications

Date: 2026-12-16 · Branch: `notifications/configurable-engine-20261216` · RCA classification: RCA-3
(core notification delivery infrastructure; full PR runtime gate).

## Architecture

The rule engine is a database-driven, event-based notification configuration layer that sits
**beside** the payment-critical S notification engine (`NotificationService` +
`NotificationDispatchService` + `platform_outbox`). The S engine is deliberately untouched: its
8-intent `NotificationRule::INTENTS` matrix is bound to payment/renewal aggregates and must not
change behaviour.

The new engine owns its own delivery aggregate (migration 103, six `dzn_notification_rule_*`
tables) and reuses the existing transport composition end to end:

- **Delivery handoff** goes through `CompositeNotificationTransport`'s channel primitives:
  `PortalNotificationRecorder` (website inbox), `DelnavazanEmailRenderer::send` (email),
  `MetaWhatsAppAdapter::sendBookingNotification` (WhatsApp, durable, scope-disambiguated with
  `rule_engine`), `SmsIrAdapter::sendBookingNotification` (SMS).
- **Copy** renders from the same `NotificationCatalogue` defaults unless a rule version carries
  channel/locale overrides; `NotificationTemplateSanitizer` validates all authoring.
- **Retry** reuses `NotificationRetry::closure` (deterministic backoff + keyed jitter) with a
  per-rule retry policy defaulting to the shared baseline (3 attempts).
- **Suppression** reuses `NotificationSuppressionGuard` (recipient opt-out, fail-closed).
- **Crypto/digests** reuse `NotificationSupport` (HMAC digests, sealed contact envelopes).

## Event registry

`NotificationEventRegistry` declares every event: the 27 catalogue events (already shipped in
`NotificationCatalogue`, `has_copy=true`) plus 12 lifecycle events with no catalogue copy
(`has_copy=false`; booking.request.accepted/declined, booking.waiting_list_retired,
payment.completed/failed, enrolment.activated/created, lesson.scheduled/rescheduled,
attendance.confirmed, term.expired, renewal.charged). Each contract defines the stable key,
label, category, audience, channels, copy variables, typed condition fields, reference fields
(instant-typed, usable for reference-time scheduling) and allowed recipients. The dashboard's
registry viewer renders this contract; the rule builder restricts fields, variables, recipients
and timing options to it.

Events are published only from committed or committing business states: publishers either run
after the aggregate transaction commits (`dzn_intro_reschedule_committed`,
`PostIntroPreparationService` invitation, `PostIntroActivationWorker` activation) or write a
durable outbox row inside the transaction they join
(`dzn_phase_2a2m_after_lesson_transition` cancel, intro cancellation,
`dzn_phase_2a2r1_after_settlement`, `dzn_phase_2a2r2_after_cycle_event_insert` lapse,
`dzn_booking_confirmed`). The outbox row's unique idempotency key makes duplicate publication a
no-op.

## Rules

A rule is a versioned definition: name, category, event key, state (`draft`/`active`/`inactive`),
a typed AND/OR condition tree over the event's condition fields, recipient selection (from the
event's allowed recipients), channel selection (from the event's channels; WhatsApp requires an
approved Meta template mapping), scheduling (immediate, delayed, or reference-time with a signed
offset and recipient-timezone quiet hours), channel/locale copy overrides and a retry policy.
Every edit creates a new immutable version; rollback re-materialises any historical version as a
new version. No PHP, SQL or JavaScript is ever evaluated from configuration.

## Delivery lifecycle

1. A publisher writes an outbox event (pending).
2. The 2-minute `dzn_notification_rule_dispatch` worker processes pending events: conditions are
   evaluated against the event facts, and one durable delivery row per matching rule/recipient is
   created (contact resolved, opted-in checked, scheduling resolved, channels validated).
3. Reconciliation runs for every published event **before** expansion: pending deliveries sharing
   the subject are re-evaluated against merged facts (payments/completions suppress them),
   cancelled when the referenced lesson/booking is cancelled, and recalculated when a reference
   timestamp changes (reschedule).
4. At claim time the engine re-checks cutover, rule state/version, recipient opt-out and expiry,
   then hands off each channel independently through the shared transports.
5. Failures are retried with `NotificationRetry::closure`; exhaustion lands in `failed` with the
   shared reason code. Every step writes `dzn_notification_rule_logs`; the dashboard Logs tab
   renders events, deliveries and logs.

## Migration and cutover

- **Parity seeds:** the "Prepare parity rules" dashboard action creates one `draft` rule per
  catalogue event with the legacy timing (e.g. intro/lesson reminders at start−24h, waiting-list
  notice at requested−3h, renewal reminders at −14/−7/0 days). Drafts never dispatch.
- **Cutover:** per-event, admin-toggled, audited (`dzn_notification_rule_cutover` option +
  `notification_rule_cutover.on/.off` audit events). Legacy producers skip their send when the
  engine owns the event (`engine_cutover`), and several producers publish to the engine instead.
- **Rollback:** flip the cutover flag back; legacy producers resume immediately. Legacy durable
  queue rows were never deleted, so the legacy path is fully intact.

## Dashboard

The Notifications page gains three capability-gated tabs beside the events catalogue (which stays
the default): **Rules** (list, builder, state toggles, dry-run, test delivery, version history +
rollback, per-event cutover panel, parity seeding), **Registry** (event contract viewer) and
**Logs** (events, deliveries, suppression/attempt logs). Write access requires
`dzn_manage_notification_rules` (or `manage_options`); view requires that capability or
`dzn_view_notification_authority`. Test delivery targets only the academy's own administrator
contacts (`admin_email` and the configured `admin_whatsapp_number`) — arbitrary recipients are
not accepted anywhere.

## Automated verification

- `php platform/tests/notification-rule-engine-unit.php` — 59 checks: evaluator/scheduler/registry/
  renderer mathematics plus end-to-end scenarios (unpaid-enrolment delayed follow-up suppressed by
  payment, reschedule recalculation, cancellation invalidation, duplicate-publication no-op,
  disabled-rule no-op, WhatsApp template validation, safe retry, rollback, parity seeds, opt-out
  suppression, admin-only test delivery, cutover gating).
- `php platform/tests/notification-rule-engine-contract.php` — source assertions for the closed
  condition operator set, no dynamic code execution, delivery/attempt states, cutover semantics,
  admin capability and PRG mutation pattern, migration table shape (no FK/CHECK, binary contact
  envelope), WhatsApp provider gates.
- Both are registered in the `PHP source contracts` job of `.github/workflows/pr-runtime-gate.yml`.

## Known limitations

- Website inbox delivery exists only for catalogue events (lifecycle events have no inbox copy).
- WhatsApp and SMS channels depend on provider configuration being verified in Integrations; the
  engine validates template mapping but never calls Meta outside the existing adapter.
- `AttendanceEscalationWorker`, `TeacherStatementEmailService`, `MeetAlertService` and
  `WhatsAppBookingGroupService` send hardcoded or dedicated copy and are out of parity scope; they
  remain on the legacy path.
- The S payment engine is intentionally not migrated; it keeps its own durable queue.
