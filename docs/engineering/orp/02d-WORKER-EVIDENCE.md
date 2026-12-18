# DZN-ORP-001 — Worker Hook Evidence: Notification, Projection and WhatsApp Dispatch Slice (Phase 1 working annex)

**Status:** Phase 1 IN PROGRESS — source-verified working evidence for five scheduled/background worker hooks from source baseline `8e33ba40` (2026-12-18), added on branch `audit/orp-phase1-workers-20261218`. This is not a complete worker inventory, gate submission or live scheduler/runtime result.

**Purpose.** Record registration and schedule definitions, effective guards and execution principal, triggers/inputs, delegated calls and side effects, retries/failure actions, WorkerHealthService registration, tests executed vs referenced and open runtime verification for the first worker slice. The broader worker register remains `02a-ENTRY-POINT-REGISTER.md` §4 (37 distinct hooks).

## 1. Registration and common scheduling observations

These five workers are registered directly in `platform/delnavazan-platform.php:141–142,155–156,176`:
- `NotificationWorkerBootstrap::register` (`:141`) — hook `dzn_notification_dispatch`.
- `NotificationRuleDispatchWorker::register` (`:142`) — hook `dzn_notification_rule_dispatch`.
- `BookingCalendarProjectionWorker::register` (`:155`) — hook `dzn_booking_calendar_projection_dispatch`.
- `WhatsAppBookingGroupWorker::register` (`:156`) — hook `dzn_whatsapp_booking_group_dispatch`.
- `GoogleCalendarProjectionWorker::register` (`:176`) — hook `dzn_google_calendar_projection_dispatch`.

Cron-schedule definitions are registered by the workers themselves rather than one central platform table. Observed definitions:
- `NotificationWorkerBootstrap` adds `five_minutes` via `??=` (300s, "Every five minutes").
- `NotificationRuleDispatchWorker`, `BookingCalendarProjectionWorker` and `WhatsAppBookingGroupWorker` add `dzn_two_minutes` via `??=` (120s).
- `GoogleCalendarProjectionWorker` assigns `dzn_five_minutes` = 300s directly (not `??=`), so definition order can affect the value if another worker/plugin already defines that slug; recorded as a source observation for runtime schedule verification, not a reproduced defect.
- Recurring events are scheduled lazily when `wp_next_scheduled(...)` is empty; `NotificationWorkerBootstrap` only schedules after `eligible()` is true, while the other four call scheduling without an environment/configured gate in `register`/`ensureScheduled`.
- `WhatsAppBookingGroupWorker` additionally schedules a one-shot event (`time()+5s`, hook args `array($id)`) from its booking-confirmed listener and has a recurring `dzn_two_minutes` sweep; both paths feed the same `run()` method.

## 2. Per-worker mapping

### 2.1 `NotificationWorkerBootstrap` — `dzn_notification_dispatch` (`five_minutes`, 300s)

**Source:** `platform/src/Integrations/Notifications/NotificationWorkerBootstrap.php:9–30`, registered at `platform/delnavazan-platform.php:141`.

**Registration/gate:** `register()` adds `cron_schedules` filter, adds action `dzn_notification_dispatch` → `run()`, and schedules first event at `time()+60` only when `eligible()` is true and no event is scheduled. `eligible()` requires the WordPress environment to be `staging` or `production` and `NotificationRuntimeFactory::configured()` to be true. `run()` rechecks `eligible()`; it obtains a worker via `NotificationRuntimeFactory::worker()` and returns silently when that returns null; otherwise calls `$worker->runOnce()`.

**Configured runtime dependency:** `NotificationRuntimeFactory::configured()` requires non-empty array copy definitions (filter `dzn_notification_copy_definitions`), non-empty array transport bindings (filter `dzn_notification_transport_bindings`), and at least one binding whose `configured` flag is truthy and whose `port` is an instance of `NotificationTransportPort`. `worker()` returns null when not configured; otherwise it builds recipient read model, recipient resolver, `NotificationChannelPolicy::allows` policy, composite transport with `NotificationTransportRouter`/`ConfiguredNotificationCopy`, and returns `NotificationDispatchWorker(NotificationDispatchService(...))` for `runOnce()`.

**Delegated effects / health:** `runOnce()` executes durable notification outbox/delivery work through the configured dispatch service and transport; this worker contains no direct provider call. WorkerHealthService entry `notifications.dispatch` has interval 300, hook `NotificationWorkerBootstrap::HOOK`, optional `true`, enabled callback `notificationDispatchEnabled`, disabled reason `Notification dispatch is scheduled only in configured staging/production.`, pending callback `pendingNotifications` (counts `notifications` outbox rows with `state` in `scheduled`, `queued`, `retryable`, date field `scheduled_for`) and empty failure actions. `notificationDispatchEnabled()` returns false outside staging/production, or when `NotificationRuntimeFactory::configured()` is false.

**Tests / limits:** source contracts executed locally (see §3). No live scheduler, staging/production environment toggle, transport dispatch, provider handoff or outbox concurrency was executed locally.

### 2.2 `NotificationRuleDispatchWorker` — `dzn_notification_rule_dispatch` (`dzn_two_minutes`, 120s)

**Source:** `platform/src/Integrations/Notifications/Rules/NotificationRuleDispatchWorker.php:14–52`, registered at `platform/delnavazan-platform.php:142`.

**Registration/gate:** `register()` adds `dzn_two_minutes` (120s) if absent, schedules `wp_schedule_event(time()+120, 'dzn_two_minutes', HOOK)` when not already scheduled, and adds the hook action to `new self()->runOnce()`. The worker itself has no environment or `configured()` early-return gate. `run()` delegates to `runOnce()`. `runOnce()` wraps `NotificationSystemActor::run()` around `NotificationRuleEngine::processPendingEvents(50)` followed by `NotificationRuleEngine::dispatchDue(25)`.

**Execution principal:** `NotificationSystemActor::run()` reads option `dzn_notification_dispatch_user_id`; missing/non-positive throws `RuntimeException('notification_system_actor_unconfigured')`; a non-WP user or user lacking capability `dzn_operate_notification_dispatch` throws `RuntimeException('notification_system_actor_invalid')`; the actor switches the current WordPress user for the callback and restores the previous user in `finally`. There is no reentrancy guard in this actor; exceptions are not caught by the worker. No fallback principal or automatic provisioning is in this worker.

**Delegated effects / health:** `NotificationRuleEngine::processPendingEvents()` and `dispatchDue()` perform pending rule-event processing and due rule dispatch; ownership of rule matching, outbox persistence and notification dispatch remains with the engine/runtime dependencies. WorkerHealthService entry `notifications.rule_dispatch` declares hook `NotificationRuleDispatchWorker::HOOK`, interval 120, pending `null`, failure actions `[]`.

**Tests / limits:** notification-rule-engine contract/unit, runtime-factory, system-actor and dispatch contracts executed locally (see §3). No live cron execution, actor configuration check, concurrency or transport delivery was executed locally.

### 2.3 `BookingCalendarProjectionWorker` — `dzn_booking_calendar_projection_dispatch` (`dzn_two_minutes`, 120s)

**Source:** `platform/src/Integrations/BookingCalendarProjectionWorker.php:8–48`, registered at `platform/delnavazan-platform.php:155`.

**Registration/gate:** adds `dzn_two_minutes` (120s) if absent, hook `dzn_booking_calendar_projection_dispatch` → `run()`, and `init` → `ensureScheduled()`, which schedules the next event in 60 seconds when absent. `run()` returns early when: `GoogleWorkspaceClassroomService` class exists and `GoogleWorkspaceClassroomService::enabled()` is false; or the class exists and `configured()` is false; or central Google Meet is not configured and either `GoogleOAuthController::configured()` is false or `ProviderProjectionWorkerContext::principalId()` is less than 1. If central Google Meet is configured, the work closure runs directly; otherwise the validated `ProviderProjectionWorkerContext()->run($work)` switches to the configured provider projection worker principal and restores the prior user.

**Provider projection principal:** `ProviderProjectionWorkerContext` reads option `dzn_platform_provider_projection_worker_principal`. Principal id must be positive, map to an existing non-deleted WordPress user (`user_status === 0`), include `ProviderIntegrationService::DISPATCH_CAPABILITY` in `allcaps`, and exclude `manage_options` and the provider manage/revoke/ingest/connect capabilities. `run()` guards reentrancy (`provider_worker_context_reentrant`), throws `provider_worker_principal_required` when principal is missing/invalid, sets and verifies the effective user and capability, and restores the previous user in `finally`.

**Work performed:** under the effective context the closure queries `BookingTeacherResponseRepository::retryableConfirmations(10)` and calls `BookingCalendarProjectionService::dispatch(id)` for each, then `rescheduleRetryConfirmations(10)` and calls `BookingCalendarProjectionService::retryReschedule(id)`. Per-row `Throwable` is caught and emits action `dzn_booking_calendar_projection_failed` with id and exception class, then processing continues with remaining rows. Successful projection operations can write booking confirmation/delivery/calendar state and emit confirmation hooks through their delegated service, consistent with the booking/projection evidence in `02b-ENTRY-POINT-EVIDENCE.md`; per-run batch work is not wrapped in a single outer transaction.

**Delegated effects / health:** WorkerHealthService entry `booking.calendar_projection` interval 120, pending `null`, failure action `['dzn_booking_calendar_projection_failed']`; no `optional` flag observed for this entry.

**Tests / limits:** booking-calendar-projection unit and central unit executed locally (see §3). No live cron, provider/Calendar call, principal configuration, outbox concurrency or retry outcome was executed locally.

### 2.4 `GoogleCalendarProjectionWorker` — `dzn_google_calendar_projection_dispatch` (`dzn_five_minutes`, 300s)

**Source:** `platform/src/Integrations/GoogleCalendarProjectionWorker.php:6–26`, registered at `platform/delnavazan-platform.php:176`.

**Registration/gate:** `register()` sets `dzn_five_minutes` = 300s (direct assignment), adds hook `dzn_google_calendar_projection_dispatch` → `run()`, and adds `init` → `ensureScheduled()`, which schedules in 60 seconds when no event is scheduled. `run()` returns early unless `GoogleOAuthController::configured()` is true and `ProviderProjectionWorkerContext::principalId()` is positive. It runs work inside `ProviderProjectionWorkerContext()->run()` using the same principal validation/restoral rules as §2.3. No environment-type early return is in the worker itself.

**Work performed:** queries `ProviderIntegrationRepository->pendingCalendarMappings(10)` and calls `GoogleCalendarProjectionService::dispatch(mapping id, 'google-calendar-worker:<id>:<mapping_version>')` for each mapping. A per-mapping `Throwable` is caught and emits `dzn_google_calendar_projection_dispatch_failed` with mapping id and exception class; remaining mappings continue. No outer batch transaction was observed.

**Delegated effects / health:** WorkerHealthService entry `google.calendar_projection` interval 300, pending `null`, failure action `['dzn_google_calendar_projection_dispatch_failed']`.

**Tests / limits:** google-calendar projection tests not executed in this slice; existing references include booking-calendar-projection contracts and WorkerHealth tests. No live Google Calendar/provider call, OAuth config, principal configuration or cron scheduling was executed locally.

### 2.5 `WhatsAppBookingGroupWorker` — `dzn_whatsapp_booking_group_dispatch` (`dzn_two_minutes`, 120s + one-shot)

**Source:** `platform/src/Integrations/WhatsAppGroups/WhatsAppBookingGroupWorker.php:10–48`, registered at `platform/delnavazan-platform.php:156`.

**Registration/triggers:** adds `dzn_two_minutes` (120s) if absent; hooks `dzn_booking_confirmed` → `onConfirmed(deliveryId, confirmationId)` (priority 10, 2 args), `dzn_whatsapp_booking_group_dispatch` → `run(id)` (priority 10, 1 arg), and `init` → `ensureScheduled()` for the recurring sweep. `onConfirmed()` calls `WhatsAppBookingGroupService::enqueue(deliveryId, confirmationId)`; if the result has positive `id`, it calls `schedule(id)`; exceptions emit `dzn_whatsapp_booking_group_failed` with confirmation id and exception class. `schedule(id)` returns for invalid id or absent `wp_schedule_single_event`, avoids duplicate args-specific events via `wp_next_scheduled(HOOK, array($id))`, and schedules one-shot `time()+5s` with `array($id)` (return value not checked in inspected method). `ensureScheduled()` schedules a recurring `dzn_two_minutes` event in `time()+120s` when none exists.

**Run:** `run(int $id = 0)` lists `repository->byId($id)` when `$id > 0` (filtered to non-empty rows) or `repository->due(10)` for recurring runs, then calls `WhatsAppBookingGroupService::process((int) $row->id)` for each row. Per-row `Throwable` is caught and emits `dzn_whatsapp_booking_group_failed` with row id and exception class; processing continues. Enqueue is local ledger/scheduling followed later by process; provider/Meta work is delegated to the service and occurs through that service path, not in the listener directly.

**Delegated effects / health:** WorkerHealthService entry `whatsapp.booking_groups` interval 120, pending `null`, failure action `['dzn_whatsapp_booking_group_failed']`.

**Tests / limits:** WhatsApp booking group contract/unit executed locally (see §3). No live WP-Cron/one-shot scheduling, Meta provider call, concurrency or duplicate-schedule test was executed locally.

## 3. Tests executed and open verification

Executed locally on native PHP 8.3.35 for this docs increment (all exit 0): `notification-worker-bootstrap-contract.php`, `notification-dispatch-worker-contract.php`, `notification-rule-engine-contract.php`, `notification-rule-engine-unit.php` (`checks=59 failures=0`), `notification-system-actor-contract.php`, `notification-runtime-factory-contract.php`, `booking-calendar-projection-unit.php`, `booking-calendar-projection-central-unit.php`, `whatsapp-booking-groups-contract.php`, `whatsapp-booking-groups-unit.php`, `worker-health-contract.php` and `worker-health-unit.php`. These are source/unit-level checks; no live WP-Cron dispatch, staging/production environment selection, provider transport, Google API, WordPress DB/audit race or production schedule parity was executed.

Related references not executed locally include `booking-notification-independence-contract.php/runtime`, `booking-notification-receipt-contract.php`, `booking-notification-recovery-contract.php/runtime`, `booking-notification-retention-contract.php`, `notification-handoff-reconciliation-contract.php`, `notification-dispatch-worker-outcome-contract.php`, `google-meet-worker-schedule-unit.php`, and relevant disposable runtime suites; these are service/runtime references, not proven CLI/cron results.

Open verification: actual WP-Cron registration/order and duplicate schedule slug behavior (notably direct `dzn_five_minutes` assignment), live schedule/heartbeat/failure-action alignment with WorkerHealthService, missing/invalid notification-system actor and provider projection principal behavior, plugin bootstrap cold/warm paths, per-run batch partial completion and order, retries/duplicate dispatch under overlapping cron ticks, provider/calendar/WhatsApp outcomes and persistence, event-action listener behavior after commit, production scheduled-hook parity, and dependency/call-graph completeness. No new runtime defect is claimed from source inspection.

## 4. Ownership and coverage limits

- Notification worker ownership: `NotificationWorkerBootstrap` → `NotificationRuntimeFactory` → `NotificationDispatchWorker`/`NotificationDispatchService` → transport composite/router/copy/resolver/policy; `NotificationRuleDispatchWorker` → `NotificationSystemActor` → `NotificationRuleEngine` → rule outbox/delivery dependencies.
- Projection ownership: `BookingCalendarProjectionWorker` → `ProviderProjectionWorkerContext` (when not central) → `BookingTeacherResponseRepository`/`BookingCalendarProjectionService`; `GoogleCalendarProjectionWorker` → `ProviderProjectionWorkerContext` → `ProviderIntegrationRepository`/`GoogleCalendarProjectionService` → Google OAuth/Calendar provider services.
- WhatsApp ownership: `WhatsAppBookingGroupWorker` → `WhatsAppBookingGroupService`/`WhatsAppBookingGroupRepository` (provider client/Meta group work delegated).
- These entries cover five of 37 hooks in `02a-ENTRY-POINT-REGISTER.md` §4; the remaining worker hooks, production-side scheduling evidence, cross-worker duplicate scheduling and full call-graph/dependency ownership remain Phase 1/3 work.
