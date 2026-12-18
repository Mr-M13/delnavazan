# DZN-ORP-001 — Admin-Post Evidence: Policy and Consent Administration Slice (Phase 1 working annex)

**Status:** Phase 1 IN PROGRESS — source-verified working evidence for eight admin-post actions in `PoliciesController` from source baseline `14586b5d` (2026-12-19), added on branch `audit/orp-phase1-adminpost-policies-20261219`. This is not a complete admin-post inventory, gate submission or live request/runtime result.

**Purpose.** Map one high-risk policy/consent administration controller: hook registration, capability and nonce gates, input sanitisation, output/redirect/error behaviour, delegated writes, audit/idempotency ownership, rendering surfaces, tests executed vs referenced and open runtime verification. The broader admin-post register remains `02a-ENTRY-POINT-REGISTER.md` §2; earlier detailed slices are `02k-ADMINPOST-EVIDENCE-FINANCE.md` (four finance controllers) and `02l-ADMINPOST-EVIDENCE-AUTHORITY.md` (four authority/privacy controllers).

## 1. Registration and entry point

**Source:** `platform/src/Admin/Controller/PoliciesController.php` (614 lines), registered at `platform/delnavazan-platform.php:111`.
**Menu slug:** `dzn-policies`; **read capability:** `ConsentOperationsReadService::CAPABILITY`; **view capability:** `ConsentOperationsReadService::VIEW_CAPABILITY`.

`register()` hooks the admin-post actions listed below. Seven of the eight actions are implemented through `command()`; the other four policy-save actions have dedicated methods:

| Admin-post action | Handler | Primary guard |
|---|---|---|
| `dzn_policies_commercial_update` (`ACTION_COMMERCIAL_POLICY`) | `saveCommercialPolicy()` | POST, `dzn_manage_commercial_policies`, nonce |
| `dzn_policies_quiet_hours` (`ACTION_QUIET_HOURS`) | `saveQuietHours()` | POST, `dzn_manage_teacher_availability`, nonce |
| `dzn_policies_academy_clock` (`ACTION_ACADEMY_CLOCK`) | `saveAcademyClock()` | POST, `dzn_manage_teacher_availability`, nonce |
| `dzn_policies_sms_routing` (`ACTION_SMS_ROUTING`) | `saveSmsRouting()` | POST, `ConsentOperationsReadService::CAPABILITY`, nonce |
| `dzn_consent_retry_job` (`ACTION_RETRY`) | `command()` | POST, `ConsentOperationsReadService::CAPABILITY`, nonce |
| `dzn_consent_reevaluate` (`ACTION_REEVALUATE`) | `command()` | POST, `ConsentOperationsReadService::CAPABILITY`, nonce |
| `dzn_consent_run_worker` (`ACTION_WORKER`) | `command()` | POST, `ConsentOperationsReadService::CAPABILITY`, nonce |
| `dzn_consent_export_evidence` (`ACTION_EXPORT`) | `command()` | POST, `ConsentOperationsReadService::CAPABILITY` + nonce + `MlDatasetEligibilityService::EXPORT_CAPABILITY` or `manage_options`, JSON response |

## 2. Write handlers

### 2.1 `command()` — retry, reevaluate, worker and evidence export

`command()` rejects non-POST requests with 405 `Method not allowed.`, requires `ConsentOperationsReadService::CAPABILITY` (403 `Forbidden`), reads the sanitised `action`, and calls `check_admin_referer($action)`. It dispatches:

- **Retry:** `job_id` ($_POST absint) → `(new ConsentLifecycleWorker())->retry($jobId, get_current_user_id())`; redirects with `dzn_consent=job_retried` or `job_not_retryable`.
- **Reevaluate:** `dataset_key` sanitised key, defaulting to `persian_music_research` when empty → `(new ConsentWithdrawalService())->reevaluateDataset($key, get_current_user_id())`; redirects with `dzn_consent=reevaluation_queued`.
- **Run worker:** synchronously calls `(new ConsentLifecycleWorker())->run(20)` in the admin request and reports `worker_<completed>_completed_<failed>_failed`.
- **Evidence export:** additionally requires `MlDatasetEligibilityService::EXPORT_CAPABILITY` or `manage_options` (otherwise `consent_export_capability_required`); sanitises subject type/id, calls `ConsentOperationsReadService->evidence($type, $id, 500)`, sends nocache JSON (`Content-Type: application/json; charset=utf-8`, attachment filename `delnavazan-consent-evidence-<type>-<id>.json`) with schema `delnavazan-consent-evidence-v1`, generated UTC time, subject and decisions, then exits.
- **Errors:** `Throwable` message is reduced to `[a-z0-9_]{3,80}` when safe else `consent_action_failed`; redirect to the policies page with `dzn_consent=<status>`.

### 2.2 Policy save handlers

- **`saveCommercialPolicy()`:** POST + `dzn_manage_commercial_policies` + nonce. Reads a policy key from an allowlist (`INTRO_BOOKING_HORIZON` weeks, `MANUAL_RENEWAL_SLOT_GUARANTEE_WEEKS` weeks, `AUTOMATIC_RENEWAL_CHARGE_LEAD_TIME` duration, `PAYMENT_RECOVERY_POLICY` policy reference, `INSTALMENT_DUE_DATE_POLICY` weeks), sanitises the value, and calls `CommercialPolicyService->set()` with `policy_value`, `value_type`, reason `settings_policy_update`, authenticated-platform evidence reference and an idempotency key `settings-policies-<key>-<uuid>`. Unknown keys `wp_die` 400. Catches errors and redirects with a status/error message; return anchor restricted to `policy-cards` or `booking-horizon`.
- **`saveQuietHours()`:** POST + `dzn_manage_teacher_availability` + nonce. Sanitises enabled checkbox, start/end times, timezone basis (`teacher_local`/`academy`) and student-advisory flag, updates `BookingAvailabilityPolicy`, catches invalid input, redirects with `dzn_quiet_hours=saved|invalid` plus safe anchor.
- **`saveAcademyClock()`:** POST + `dzn_manage_teacher_availability` + nonce. Sanitises `academy_timezone` into `BookingAvailabilityPolicy::update()`, resets `AcademyClock`, redirects with `dzn_academy_clock=saved|invalid` plus safe anchor.
- **`saveSmsRouting()`:** POST + `ConsentOperationsReadService::CAPABILITY` + nonce. Sanitises `sms_routing[iran|international]` choices (`sms_ir`/`off`), calls `SmsProviderRoutingPolicy::save()`, `wp_die` 400 on invalid selection, redirects with `dzn_sms_routing=saved`.

## 3. Rendering and surfaces (read-only and forms)

`render()` requires read or view capability (else 403) and loads `ConsentOperationsReadService` counts/status flash values. It renders escaped sections: `policyCards()` (operational/scheduling/terms/attendance/financial/cancellation/consent cards), `smsRoutingCard()` (form only with capability, else note), `commercialCard()`/`bookingHorizonCard()` (current value/version/audience and capability-gated forms), `academyClockCard()` (current/recorded timezone, fallback warning, capability-gated IANA selector), `quietHoursCard()` (advisory-only copy, timezone basis, capability-gated form), `legalPages()` (provisioner status and manage_options-gated draft create/refresh form; never publishes/overwrites published pages), `consentManagement()` (counts, filters, pending/withdrawn/exception/guardian registers), `policyLibrary()` (purpose/version tables and manage_options publish form posting `dzn_recording_notice_command`; no direct write in this controller), `evidenceInspector()` (subject evidence read and export form when export capability), `jobs()` (job list, capability-gated run worker and retry forms), and link helpers.

All forms use `wp_nonce_field` for their action; policy writes, consent commands and navigation output are escaped with WordPress helpers (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post` where preview markup is allowed). The controller delegates policy versions, consent decisions, provider routing and export data to their services; audit/idempotency claims listed above are service-owned unless explicitly noted. No environment gate exists in the controller.

## 4. Tests executed and open verification

Executed locally on native PHP 8.3.35 for this docs increment (all exit 0): `consent-lifecycle-contract.php` (`Consent lifecycle contract passed`), `quiet-hours-advisory-contract.php` (`quiet-hours-advisory-contract: OK`), `booking-public-window-contract.php` (`Booking public window contract passed`), `instalment-deadline-policy-contract.php` (`instalment-deadline-policy-contract: OK`), `settings-redesign-contract.php` (`Settings redesign contract passed`), `finance-clarity-redesign-contract.php` (`finance-clarity-redesign-contract: OK`), `admin-navigation-teacher-finance-contract.php` (`Consolidated admin navigation and Teacher finance contract passed`); `tools/ci/check.sh lint` OK (`php -l 1951 tracked files; whitespace clean`); `git diff --check` clean. These are source/unit-level checks; no live WordPress admin request, DB transaction, consent/service/worker execution, provider routing/save, commercial policy versioning, evidence export or audit/idempotency runtime was executed.

Open verification: actual WordPress capability hooks/filters and nonce lifecycles, service validation guarantees, synchronous worker run timeout/HTTP request effects, consent retry/reevaluation database transactions and audit writes, commercial/quiet-hours/clock/SMS policy persistence and version history, JSON export headers/content under real requests, escaped rendering with hostile values, and cross-controller capability/menu registration. No new runtime defect is claimed from source inspection.

## 5. Ownership and coverage limits

- Policy save ownership: `CommercialPolicyService` (commercial/horizon), `BookingAvailabilityPolicy` + `AcademyClock` (quiet hours/clock), `SmsProviderRoutingPolicy` (SMS routing); `ConsentLifecycleWorker`/`ConsentWithdrawalService`/`ConsentOperationsReadService` (consent commands/evidence); `LegalPageProvisioner` (legal drafts), `NotificationTemplateLibrary`/`RecordingNotice` surfaces (policy library).
- This annex covers eight hooks in one controller; the wider `02a` §2 register contains 192 resolved admin-post/admin-post_nopriv action names across 61 files, and the remaining handlers, ownership/call-graph links and full dependency map remain Phase 1/3 work. All 37 worker hooks are separately mapped across `02d`–`02j`; finance and authority admin-post slices are in `02k` and `02l`.
