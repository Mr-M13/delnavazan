# DZN-ORP-001 — Entry-Point Register (Phase 1 working annex)
**Status:** Phase 1 IN PROGRESS — initial extraction baseline `9d878785`; admin-post register refreshed from `5138bc7e`; REST auth notes refreshed from `291ec0e4` (2026-12-17); detailed public booking REST slice mapped in `02b-ENTRY-POINT-EVIDENCE.md` at `40cd0aa7` (2026-12-18). Not yet the complete verified Phase 1 gate inventory. Purpose, auth, inputs/outputs, side effects, dependencies, error handling and tests are to be completed per entry point in Phase 1.
Validation of this working extraction: 39 direct `register_rest_route` calls across 17 files; **192 resolved admin-post/admin-post_nopriv action names** across 61 source files via direct literals/class-constant/loop resolution; 42 `wp_schedule_event`/`wp_schedule_single_event` calls; 5 WP-CLI command roots; no `add_shortcode`/`register_block_type` occurrences found in `platform/src` or `theme` candidate scan. This remains a working extraction (per-handler auth/side-effects/tests/ownership mapping pending); no secrets/credentials or live command output recorded here.

## 1. REST routes (`delnavazan-platform/v1` unless noted)
| Controller / source | Endpoint(s) / registration | Auth/method notes / verification |
|---|---|---|
| `Integrations/Configuration/ConfigurationRestController.php` | `/configuration/catalogue` GET; `/configuration/values` GET; `/configuration/validate` POST; `/configuration/draft` POST; `/configuration/publish` POST; `/configuration/history` GET; `/configuration/restore` POST; `/configuration/pricing` POST; `/configuration/notification` POST | Permission callbacks verified in source: VIEW for catalogue/values/history; MANAGE for validate/draft; PUBLISH for publish/restore/pricing/notification. Inputs/idempotency/side effects/tests still to map. |
| `Portals/StudentCheckoutController.php` | `/student/checkout` POST; `/student/checkout-status` GET; `/student/commercial-checkout` GET; `/student/intro-checkout` POST; `/student/intro-checkout-status` GET | `permitted`: logged-in user + `x_wp_nonce` verified for `wp_rest`; POST handlers take JSON only (reject files/url/query params in source). Inputs/side effects/tests still to map. |
| `Portals/PortalPublicActionController.php` | `/portal/join` GET; `/portal/absence` GET; `/portal/absence/confirm` POST | Public `permission_callback => __return_true`; handlers enforce public-action option gate, per-surface handle+token capability (`PortalCapabilityService`/`PortalPublicActionService`), fixed surface audit buckets and best-effort fail-open rate limiter (`PortalRateLimiter`). Token/state validation, replay and security review still Phase 1/3. |
| `Core/Application/Recording/RecordingServiceRestController.php` | `/recordings/playback` POST; `/recording-service/pull` POST; `/recording-service/callback` POST; `/recording-service/health` POST; `/recording-service/deletion-authorisation` POST | **Not all provider webhooks.** `/recordings/playback` requires logged-in user + REST nonce + rate limit; `/recording-service/*` are signed recorder-service operations verified with keyed envelope/signature (pull is command-claim polling, callback/health/deletion-authorisation are signed service calls). Source-verified trust boundary; detailed auth matrix still Phase 1/3. |
| `Admin/Controller/PaymentExecutionController.php` | `/admin/payment-execution/checkout-reconcile` POST; `/admin/payment-execution/intro-payment-reconcile` POST | `reconciliationPermitted`: logged-in + capability `dzn_manage_payment_execution` + `x_wp_nonce` `wp_rest`; JSON-only input check; idempotency/side-effects/tests pending. |
| `Integrations/GoogleWorkspace/MeetRecorderController.php` | `/meet/recorder/next` GET; `/meet/recorder/result` POST | **Not provider webhooks.** Operator-owned recording companion: bearer-token authorization (`MeetRecorderQueue::token`, fail-closed when unconfigured), fixed-bucket rate limit 120/min; next polls pending classroom join, result submits joined/left/failed outcome. Source-verified. |
| `Integrations/Payment/Stripe/StripeWebhookController.php` | `/payment-provider-events/(?P<provider>[a-z0-9_]{1,32})` and same with `/(?P<account>[A-Za-z0-9_-]{1,32})` | Both patterns register multiple methods, but only POST proceeds to intake. Controller rejects non-POST, rejects missing `stripe-signature` at boundary with no receipt, applies rate limit, reads raw body, then calls `PaymentEventIntakeService::receive()`; that service resolves the account/mode before signature verification, then durable intake/replay/idempotency handling. Replay/out-of-order proof still Phase 3/4. |
| `Integrations/WhatsAppGroups/MetaGroupsWebhookController.php` | `/provider-events/meta-groups` GET verify + POST event | GET verify-token challenge compare with `hash_equals`; POST verifies `X-Hub-Signature-256` equals `sha256=` + hex HMAC-SHA256 of raw body with app secret via `hash_equals`, rejects 401; event handling/idempotency still Phase 3. |
| `Integrations/Notifications/MetaWhatsAppWebhookController.php` | `/provider-events/meta` GET verify + POST event | GET verify-token challenge compare with `hash_equals`; POST delegates raw body+headers to `MetaWhatsAppWebhookService` (provider signature is entire trust decision), response no-store; replay/idempotency proof pending. |
| `Integrations/LiveKit/LiveKitWebhookController.php` | `/livekit/webhook` POST | Public permission callback; payload verified via `LiveKitWebhookVerifier->verify(authorization, raw, key, secret, time())` using LiveKit API key/secret authorization; event processing/permissions pending Phase 3. |
| `Integrations/LiveKit/LiveKitTokenRestController.php` | `/livekit/session` POST | Registered permission `is_user_logged_in()`; nonce/ownership/token constraints, inputs and side effects still to verify. |
| `Integrations/LiveKit/LiveKitAdministratorClassroomController.php` | `/admin/classroom/meet-link` POST | Registered permission `is_user_logged_in()` + capability `dzn_manage_lessons`; inputs/nonce/side effects still to verify. |
| `Public/CommercialPromotionRestController.php` | `/commercial/promotion/validate` POST; `/commercial/promotion/apply` POST | Authenticated (not public): logged-in user required, `x_wp_nonce` verified for `wp_rest`; 401/403 WP_Error; rate/side effects/idempotency pending. |
| `Public/BookingAvailabilityPreviewRestController.php` | `/booking-availability/preview` POST | Public permission callback `__return_true`; detailed mapping in `02b-ENTRY-POINT-EVIDENCE.md` §2.4: per-IP preview rate bucket 30/600s (fail-open), JSON validation, non-persisting aggregate assessment, 400/429/503 handling. Runtime/abuse verification pending. |
| `Public/BookingOptionsRestController.php` | `/booking-options` GET | Public permission callback `__return_true`; detailed mapping in `02b-ENTRY-POINT-EVIDENCE.md` §2.2: read-only active introductory catalogue projection (`recent(100)` + active/usable filter), no controller rate limiter observed, 503 catch-all. |
| `Public/BookingDayAvailabilityRestController.php` | `/booking-availability/day` POST | Public permission callback `__return_true`; detailed mapping in `02b-ENTRY-POINT-EVIDENCE.md` §2.3: per-IP day rate bucket 30/600s (fail-open), strict allowed inputs, shared assessment with DST/lead-time/horizon omission, non-persisting aggregate labels, 400/429/503 handling. |
| `Public/BookingRequestRestController.php` | `/booking-requests` POST | Public intake guarded by custom double-submit CSRF: `x-dzn-booking-csrf` must match cookie and be HMAC-SHA256 signed with expiry using `wp_salt('dzn_booking_csrf')`; logged-in callers also need `x-wp-nonce` `wp_rest`; required `idempotency-key` header. Detailed mapping in `02b-ENTRY-POINT-EVIDENCE.md` §2.1: account-aware atomic intake, 24h durable idempotency, IP/email rate gates (fail-open), identity adoption/conflict handling, Teacher delivery/allocation side effects, non-blocking optional consent, admin notification/WhatsApp schedule, error mapping and open audit/coordination verification items. |


## 2. Admin-post / portal / integration actions

Automated source resolution (direct literals + class-constant concatenation + loop groups: cashbook 5, Configuration Centre 9, Policies consent 4, Research Name Suggestion 2, etc.) resolved **192 distinct admin-post/admin-post_nopriv action names** across **61 controller/route source files**. This is a working extraction (handler auth/capability/nonce/side-effect/test mapping is still Phase 1 work), not a claim that the Phase 1 gate is complete.

| Source file | Registered hooks |
|---|---|
| `Admin/Controller/AcademyClassOperationsController.php` | `admin_post_dzn_academy_mark_attended`, `admin_post_dzn_academy_reschedule_class` |
| `Admin/Controller/AcademyTabController.php` | `admin_post_dzn_academy_row_action` |
| `Admin/Controller/ConfigurationCentreController.php` | `admin_post_dzn_configuration_discard_draft`, `admin_post_dzn_configuration_notification_draft`, `admin_post_dzn_configuration_notification_preview`, `admin_post_dzn_configuration_notification_publish`, `admin_post_dzn_configuration_pricing_preview`, `admin_post_dzn_configuration_pricing_publish`, `admin_post_dzn_configuration_publish_draft`, `admin_post_dzn_configuration_restore`, `admin_post_dzn_configuration_save_draft` |
| `Admin/Controller/DelegatedAccessController.php` | `admin_post_dzn_delegated_access_assign`, `admin_post_dzn_delegated_access_duplicate_role`, `admin_post_dzn_delegated_access_role_status`, `admin_post_dzn_delegated_access_save_role` |
| `Admin/Controller/DiagnosticsController.php` | `admin_post_dzn_diagnostics_category`, `admin_post_dzn_diagnostics_support_bundle`, `admin_post_dzn_notification_retry_exact` |
| `Admin/Controller/EnrolmentWorkspaceController.php` | `admin_post_dzn_enrolment_workspace` |
| `Admin/Controller/FinanceAdminController.php` | `admin_post_dzn_finance_export`, `admin_post_dzn_finance_ledger_import`, `admin_post_dzn_finance_ledger_import_confirm`, `admin_post_dzn_finance_ledger_import_template`, `admin_post_dzn_finance_manual_payment`, `admin_post_dzn_finance_promotion`, `admin_post_dzn_finance_receipts_report`, `admin_post_dzn_finance_refund`, `admin_post_dzn_finance_refund_release`, `admin_post_dzn_finance_refund_review`, `admin_post_dzn_finance_settings`, `admin_post_dzn_finance_statement`, `admin_post_dzn_finance_statement_batch`, `admin_post_dzn_finance_statement_email`, `admin_post_dzn_finance_statement_export`, `admin_post_dzn_finance_statement_schedule`, `admin_post_dzn_finance_statement_staff_summary`, `admin_post_dzn_finance_statement_workflow` |
| `Admin/Controller/FinancePayabilityController.php` | `admin_post_dzn_finance_payability` |
| `Admin/Controller/FinanceReconciliationController.php` | `admin_post_dzn_finance_exception_resolve`, `admin_post_dzn_finance_snapshot_retry` |
| `Admin/Controller/FinanceStatementController.php` | `admin_post_dzn_teacher_statement_download`, `admin_post_dzn_teacher_statement_email`, `admin_post_nopriv_dzn_teacher_statement_download` |
| `Admin/Controller/GodModeController.php` | `admin_post_dzn_god_mode_action`, `admin_post_dzn_god_mode_export`, `admin_post_dzn_god_mode_join` |
| `Admin/Controller/GodModeTeacherController.php` | `admin_post_dzn_god_mode_teacher_acknowledge`, `admin_post_dzn_god_mode_teacher_attendance`, `admin_post_dzn_god_mode_teacher_cancel`, `admin_post_dzn_god_mode_teacher_join`, `admin_post_dzn_god_mode_teacher_reschedule` |
| `Admin/Controller/IntegrationControlPlaneController.php` | `admin_post_dzn_chatgpt_ads_save`, `admin_post_dzn_chatgpt_ads_test`, `admin_post_dzn_integration_settings_save`, `admin_post_dzn_integration_settings_test`, `admin_post_dzn_meta_pixel_save`, `admin_post_dzn_meta_pixel_test`, `admin_post_dzn_meta_whatsapp_template_refresh`, `admin_post_dzn_stripe_live_activation`, `admin_post_dzn_stripe_live_connection`, `admin_post_dzn_stripe_live_settings_save`, `admin_post_dzn_stripe_live_webhook_events`, `admin_post_dzn_stripe_live_webhook_verify`, `admin_post_dzn_stripe_test_activation`, `admin_post_dzn_stripe_test_connection`, `admin_post_dzn_stripe_test_settings_save` |
| `Admin/Controller/LegalPagesController.php` | `admin_post_dzn_provision_legal_pages` |
| `Admin/Controller/NotificationManagementController.php` | `admin_post_dzn_notification_approve_draft`, `admin_post_dzn_notification_channel_toggle_ajax`, `admin_post_dzn_notification_copy_discard`, `admin_post_dzn_notification_copy_publish`, `admin_post_dzn_notification_copy_restore`, `admin_post_dzn_notification_copy_restore_default`, `admin_post_dzn_notification_copy_save_draft`, `admin_post_dzn_notification_disable_blocked_mobile`, `admin_post_dzn_notification_enable_ready_mobile`, `admin_post_dzn_notification_event_channel_toggle`, `admin_post_dzn_notification_event_toggle`, `admin_post_dzn_notification_inbox_prune`, `admin_post_dzn_notification_provider_refresh`, `admin_post_dzn_notification_recover_leases`, `admin_post_dzn_notification_revoke_approval`, `admin_post_dzn_notification_test`, `admin_post_dzn_notification_test_retry`, `admin_post_dzn_notification_test_save` |
| `Admin/Controller/NotificationRuleAdminController.php` | `admin_post_dzn_rule_cutover`, `admin_post_dzn_rule_dry_run`, `admin_post_dzn_rule_rollback`, `admin_post_dzn_rule_save`, `admin_post_dzn_rule_seed`, `admin_post_dzn_rule_state`, `admin_post_dzn_rule_test` |
| `Admin/Controller/OperationalCashbookController.php` | `admin_post_dzn_cashbook_convert`, `admin_post_dzn_cashbook_reconcile`, `admin_post_dzn_cashbook_record`, `admin_post_dzn_cashbook_reverse`, `admin_post_dzn_cashbook_reverse_transfer` |
| `Admin/Controller/PeopleDirectoryController.php` | `admin_post_dzn_people_directory` |
| `Admin/Controller/PoliciesController.php` | `admin_post_dzn_consent_export_evidence`, `admin_post_dzn_consent_reevaluate`, `admin_post_dzn_consent_retry_job`, `admin_post_dzn_consent_run_worker`, `admin_post_dzn_policies_academy_clock`, `admin_post_dzn_policies_commercial_update`, `admin_post_dzn_policies_quiet_hours`, `admin_post_dzn_policies_sms_routing` |
| `Admin/Controller/PortalCapabilityController.php` | `admin_post_dzn_portal_capability_command` |
| `Admin/Controller/PostIntroAdminController.php` | `admin_post_dzn_post_intro_admin_command` |
| `Admin/Controller/PwaSettingsController.php` | `admin_post_dzn_pwa_settings_reset`, `admin_post_dzn_pwa_settings_save` |
| `Admin/Controller/RecordDiagnosticsController.php` | `admin_post_dzn_record_diagnostics_report`, `admin_post_dzn_record_diagnostics_section` |
| `Admin/Controller/RecordingNoticeAdminController.php` | `admin_post_dzn_recording_notice_command` |
| `Admin/Controller/RecordingOperationsController.php` | `admin_post_dzn_recording_operation` |
| `Admin/Controller/RescheduleReviewController.php` | `admin_post_dzn_admin_reschedule_cancel`, `admin_post_dzn_admin_reschedule_confirm` |
| `Admin/Controller/SupportViewController.php` | `admin_post_dzn_support_view_end`, `admin_post_dzn_support_view_mode`, `admin_post_dzn_support_view_start` |
| `Admin/Controller/TeacherAvailabilityBatchController.php` | `admin_post_dzn_teacher_availability_batch` |
| `Admin/RecordAction/RecordActionController.php` | `admin_post_dzn_record_action` |
| `Integrations/BookingClassJoinController.php` | `admin_post_dzn_student_join_booking_class`, `admin_post_dzn_teacher_join_booking_class` |
| `Integrations/GoogleOAuthController.php` | `admin_post_dzn_google_calendar_sync`, `admin_post_dzn_google_connect`, `admin_post_dzn_google_disconnect`, `admin_post_dzn_google_oauth_callback` |
| `Integrations/GoogleWorkspace/GoogleWorkspaceOAuthController.php` | `admin_post_dzn_meet_connect`, `admin_post_dzn_meet_disconnect`, `admin_post_dzn_meet_oauth_callback`, `admin_post_dzn_meet_revoke` |
| `Integrations/GoogleWorkspace/MeetAdministratorJoinController.php` | `admin_post_dzn_admin_meet_class` |
| `Integrations/GoogleWorkspace/MeetRecordingPlaybackController.php` | `admin_post_dzn_meet_recording_play` |
| `Integrations/LiveKit/LiveKitAdministratorClassroomController.php` | `admin_post_dzn_admin_classroom_meet` |
| `Integrations/LiveKit/LiveKitLaunchController.php` | `admin_post_dzn_admin_livekit_class`, `admin_post_dzn_student_livekit_class`, `admin_post_dzn_teacher_livekit_class` |
| `Integrations/LiveKit/LiveKitMeetFallbackController.php` | `admin_post_dzn_livekit_meet_fallback` |
| `Integrations/StudentClassJoinController.php` | `admin_post_dzn_student_join_class` |
| `Integrations/TeacherClassJoinController.php` | `admin_post_dzn_teacher_join_class` |
| `Portals/IntroLessonLifecycleController.php` | `admin_post_dzn_student_cancel_intro`, `admin_post_dzn_teacher_cancel_intro`, `admin_post_dzn_teacher_reschedule_intro` |
| `Portals/LessonRescheduleController.php` | `admin_post_dzn_student_reschedule_decision`, `admin_post_dzn_teacher_propose_reschedule` |
| `Portals/OwnerFollowupPaymentController.php` | `admin_post_dzn_owner_followup_payment` |
| `Portals/PortalCalendarExportController.php` | `admin_post_dzn_portal_calendar_export`, `admin_post_nopriv_dzn_portal_calendar_export` |
| `Portals/PortalNotificationController.php` | `admin_post_dzn_portal_notification_read`, `admin_post_dzn_portal_notification_read_all` |
| `Portals/PostIntroContinuationController.php` | `admin_post_dzn_post_intro_continue` |
| `Portals/PostIntroSurveyController.php` | `admin_post_dzn_post_intro_survey` |
| `Portals/PostIntroTeacherOutcomeController.php` | `admin_post_dzn_post_intro_outcome` |
| `Portals/RecordingDecisionController.php` | `admin_post_dzn_recording_student_choice`, `admin_post_dzn_recording_teacher_choice`, `admin_post_dzn_recording_teacher_terms`, `admin_post_dzn_student_adult_attestation`, `admin_post_dzn_unified_student_consent`, `admin_post_dzn_unified_student_withdraw`, `admin_post_dzn_unified_teacher_consent` |
| `Portals/StudentAbsenceController.php` | `admin_post_dzn_student_report_absence`, `admin_post_dzn_student_report_lesson_issue` |
| `Portals/StudentAccountClaimController.php` | `admin_post_dzn_student_account_claim`, `admin_post_nopriv_dzn_student_account_claim` |
| `Portals/StudentProfileController.php` | `admin_post_dzn_student_profile_update` |
| `Portals/StudentReceiptController.php` | `admin_post_dzn_student_receipt` |
| `Portals/TeacherAvailabilitySelfServiceController.php` | `admin_post_dzn_teacher_accepting`, `admin_post_dzn_teacher_availability_copy_all`, `admin_post_dzn_teacher_availability_instrument_empty`, `admin_post_dzn_teacher_availability_range_remove`, `admin_post_dzn_teacher_availability_retire`, `admin_post_dzn_teacher_availability_rule`, `admin_post_dzn_teacher_availability_schedule`, `admin_post_dzn_teacher_day_off`, `admin_post_dzn_teacher_day_off_remove`, `admin_post_dzn_teacher_instruments` |
| `Portals/TeacherBookingClaimController.php` | `admin_post_dzn_teacher_booking_claim` |
| `Portals/TeacherBookingResponseController.php` | `admin_post_dzn_teacher_booking_response` |
| `Portals/TeacherClassNoteController.php` | `admin_post_dzn_teacher_save_class_note` |
| `Portals/TeacherDeliveryClaimController.php` | `admin_post_dzn_teacher_report_delivery`, `admin_post_dzn_teacher_report_delivery_issue` |
| `Portals/TeacherInductionController.php` | `admin_post_dzn_teacher_induction_complete` |
| `Portals/TeacherInvitationController.php` | `admin_post_dzn_teacher_invitation_claim`, `admin_post_nopriv_dzn_teacher_invitation_claim` |
| `Portals/TeacherOnboardingController.php` | `admin_post_dzn_teacher_onboarding_availability_profile`, `admin_post_dzn_teacher_onboarding_availability_rule`, `admin_post_dzn_teacher_onboarding_copy_day`, `admin_post_dzn_teacher_onboarding_profile`, `admin_post_dzn_teacher_onboarding_submit` |
| `Public/ResearchNameSuggestionController.php` | `admin_post_dzn_research_name`, `admin_post_nopriv_dzn_research_name` |

**Table total:** 192 distinct action names across 61 source files. Every handler requires auth/capability, nonce, input validation, side effects, error handling and tests mapped in Phase 1.

## 3. WP-CLI command roots and observed subcommands
| Root command | Source | Subcommand methods observed | Verification |
|---|---|---|---|
| `wp dzn-config` | `Admin/Cli/ConfigurationCommand.php` | catalogue, get, validate, publish, draft, history, restore, pricing, notification | CLI capability guards: VIEW catalogue/get/history; MANAGE validate/draft; PUBLISH publish/restore/pricing/notification. Additional delegated checks: pricing requires `dzn_manage_commercial_catalogue` or `manage_options`; notification requires `dzn_manage_notification_templates`. Publish/restore support `--dry-run`, reason, expected-versions/idempotency-key where ConfigurationService implements them (`--expected-versions` applies to direct-value publication only, not forwarded to draft publication or restore); pricing/notification support `--dry-run`, reason and confirm-sensitive, and their `--idempotency-key` is passed to the **audit write, not the mutation** (does not prevent replay). Writes go through ConfigurationService (config), RegionalPricingService (pricing), NotificationTemplateLibrary (notification). Args/tests/output pending. |
| `wp dzn-meet` | `Admin/Cli/MeetMigrationCommand.php` | status, provision_attendance_actor, migrate, repair, retry_booking, booking_recovery, worker, replace_teacher, approve_cohost_exception, retry_classroom, attendance_cutover, reconcile, participant_accounts, map_account, legacy_grants, rollback | **Authorisation is subcommand-specific and not uniformly enforced:** `requireOperator()` uses `MeetCommandPolicy::operatorAllowed`, accepting positive WP user ID with **any of** `manage_options`, `dzn_manage_lessons`, or `dzn_manage_provider_integrations`; downstream commands can impose additional checks. `status()` does NOT call helper and reads health including organizer email. Mutating commands accept dry-run/plan/expected-version/reason/confirmation controls in source (e.g. migrate/worker plan digest, booking_recovery default dry-run + confirmation id/version/reason, approval reasons ≥12 chars); command-by-command side effects/tests and no-live-output handling pending. |
| `wp dzn-legal` | `Admin/Cli/LegalPagesCommand.php` | provision, status | **No explicit capability/operator guard in command layer or inspected provisioner**; relies on privileged WP-CLI/host shell access. `provision` creates or updates the five legal-policy pages as drafts: preserves existing `pending`/`private` states and skips published or trashed pages; no publish option by design; supports `--dry-run`, `--no-adopt-legacy`; `status` read-only. Trust model to verify in Phase 1/3 security review. |
| `wp dzn-direct-term` | `Admin/Cli/DirectTermCommand.php` | provision_actor, status | Both call `requireOperator()` requiring real administrator (`manage_options`); `provision_actor` creates **or repairs** the existing system role/actor with narrow read/capacity/funding/recurring capabilities only; status read-only reports actor configured + worker scheduled. Side-effect/audit/tests pending. |
| `wp dzn-post-intro` | `Admin/Cli/PostIntroRecoveryCommand.php` | inspect, recover | Command layer has no explicit guard; `PostIntroRecoveryService` enforces `dzn_manage_post_intro_automation` for inspect/recover. Extra `dzn_manage_payment_execution` check applies **only when payment is not already verified**; an already-verified recovery can proceed to activation without payment reconciliation. inspect read-only; recover mutates through reconciliation/activation worker. Args/tests/audit pending. |


## 4. Scheduled/background worker hooks (source extraction)
Extracted 37 hook constants. Live release diagnostic (run 49982477241) confirmed a subset scheduled on production: `dzn_google_meet_classroom_worker` (`dzn_five_minutes`), `dzn_post_intro_activation_dispatch`, `dzn_lesson_reschedule_dispatch`, `dzn_lesson_completion_automation_dispatch`, `dzn_google_calendar_projection_dispatch`; full production scheduled-hook parity and worker heartbeat/recovery remain Phase 1/3/7 work.

| Source | Class | Constant | Hook | Schedule/trigger (source extraction) |
|---|---|---|---|---|
| `Core/Application/AdminIntroWhatsAppNotifier.php` | `AdminIntroWhatsAppNotifier` | `HOOK` | `dzn_admin_intro_whatsapp` | source-confirmed one-shot trigger (`wp_schedule_single_event`); not recurring |
| `Core/Application/AttendanceEscalationWorker.php` | `AttendanceEscalationWorker` | `CRON_HOOK` | `dzn_attendance_escalation` | hourly |
| `Core/Application/BookingCoordinationNotificationService.php` | `BookingCoordinationNotificationService` | `HOOK` | `dzn_booking_coordination_notification` | source-confirmed one-shot trigger (`wp_schedule_single_event`); not recurring |
| `Core/Application/ConsentLifecycleWorker.php` | `ConsentLifecycleWorker` | `CRON_HOOK` | `dzn_consent_processing` | hourly |
| `Core/Application/Finance/FinanceNotificationService.php` | `FinanceNotificationService` | `HOOK` | `dzn_finance_notification_dispatch` | hourly recurring + additional one-shot enqueue trigger (`wp_schedule_single_event` in service) |
| `Core/Application/Finance/Statements/TeacherStatementScheduleService.php` | `TeacherStatementScheduleService` | `HOOK` | `dzn_monthly_statement_draft` | daily |
| `Core/Application/FinanceOutboxIntentDispositionService.php` | `FinanceOutboxIntentDispositionService` | `HOOK` | `dzn_finance_outbox_intent_disposition` | hourly |
| `Core/Application/LessonLifecycleNotificationService.php` | `LessonLifecycleNotificationService` | `DISPATCH_HOOK` | `dzn_lesson_lifecycle_notification` | source-confirmed one-shot trigger (`wp_schedule_single_event`); not recurring |
| `Core/Application/PortalNotificationRecorder.php` | `PortalNotificationRecorder` | `RETENTION_HOOK` | `dzn_portal_notification_retention` | daily |
| `Core/Application/Recording/RecordingReconciliationWorker.php` | `RecordingReconciliationWorker` | `HOOK` | `dzn_recording_reconcile` | dzn_five_minutes |
| `Core/Application/RenewalAutomationNotificationService.php` | `RenewalAutomationNotificationService` | `DISPATCH_HOOK` | `dzn_renewal_automation_notification` | source-confirmed one-shot trigger (`wp_schedule_single_event`); not recurring |
| `Core/Application/TeacherInvitationDeliveryWorker.php` | `TeacherInvitationDeliveryWorker` | `HOOK` | `dzn_teacher_invitation_delivery_dispatch` | five_minutes |
| `Integrations/BookingAllocationNotificationWorker.php` | `BookingAllocationNotificationWorker` | `HOOK` | `dzn_booking_allocation_notification_dispatch` | dzn_two_minutes |
| `Integrations/BookingAllocationWorker.php` | `BookingAllocationWorker` | `HOOK` | `dzn_booking_allocation_dispatch` | dzn_two_minutes |
| `Integrations/BookingCalendarProjectionWorker.php` | `BookingCalendarProjectionWorker` | `HOOK` | `dzn_booking_calendar_projection_dispatch` | dzn_two_minutes |
| `Integrations/BookingCancellationRetractionWorker.php` | `BookingCancellationRetractionWorker` | `HOOK` | `dzn_booking_cancellation_retraction_dispatch` | dzn_two_minutes |
| `Integrations/BookingNoMatchWhatsAppWorker.php` | `BookingNoMatchWhatsAppWorker` | `HOOK` | `dzn_booking_no_match_dispatch` | dzn_two_minutes |
| `Integrations/BookingStudentNotificationWorker.php` | `BookingStudentNotificationWorker` | `HOOK` | `dzn_booking_student_notification_dispatch` | dzn_two_minutes |
| `Integrations/ChatGptAdsConversionWorker.php` | `ChatGptAdsConversionWorker` | `HOOK` | `dzn_chatgpt_ads_conversions` | hourly |
| `Integrations/DirectTermActivationWorker.php` | `DirectTermActivationWorker` | `HOOK` | `dzn_direct_term_activation_dispatch` | dzn_two_minutes |
| `Integrations/GoogleCalendarProjectionWorker.php` | `GoogleCalendarProjectionWorker` | `HOOK` | `dzn_google_calendar_projection_dispatch` | dzn_five_minutes |
| `Integrations/GoogleWorkspace/GoogleWorkspaceWorker.php` | `GoogleWorkspaceWorker` | `HOOK` | `dzn_google_meet_classroom_worker` | dzn_five_minutes |
| `Integrations/IntroCompletionDeadlineWorker.php` | `IntroCompletionDeadlineWorker` | `HOOK` | `dzn_intro_completion_deadline` | dzn_five_minutes |
| `Integrations/IntroPaymentExpiryWorker.php` | `IntroPaymentExpiryWorker` | `HOOK` | `dzn_intro_payment_expiry_dispatch` | dzn_two_minutes |
| `Integrations/IntroReminderWorker.php` | `IntroReminderWorker` | `HOOK` | `dzn_intro_reminder_dispatch` | dzn_two_minutes |
| `Integrations/LessonCompletionAutomationWorker.php` | `LessonCompletionAutomationWorker` | `HOOK` | `dzn_lesson_completion_automation_dispatch` | dzn_five_minutes |
| `Integrations/LessonReminderWorker.php` | `LessonReminderWorker` | `HOOK` | `dzn_lesson_reminder_dispatch` | dzn_two_minutes |
| `Integrations/LessonRescheduleWorker.php` | `LessonRescheduleWorker` | `HOOK` | `dzn_lesson_reschedule_dispatch` | dzn_five_minutes |
| `Integrations/LiveKit/LiveKitAttendanceReconciliationWorker.php` | `LiveKitAttendanceReconciliationWorker` | `HOOK` | `dzn_livekit_attendance_reconcile` | dzn_five_minutes |
| `Integrations/Notifications/NotificationWorkerBootstrap.php` | `NotificationWorkerBootstrap` | `HOOK` | `dzn_notification_dispatch` | five_minutes |
| `Integrations/Notifications/Rules/NotificationRuleDispatchWorker.php` | `NotificationRuleDispatchWorker` | `HOOK` | `dzn_notification_rule_dispatch` | dzn_two_minutes |
| `Integrations/PostIntroActivationWorker.php` | `PostIntroActivationWorker` | `HOOK` | `dzn_post_intro_activation_dispatch` | dzn_two_minutes |
| `Integrations/PostIntroSurveyWorker.php` | `PostIntroSurveyWorker` | `HOOK` | `dzn_post_intro_survey_dispatch` | daily |
| `Integrations/RenewalAutomationWorker.php` | `RenewalAutomationWorker` | `HOOK` | `dzn_renewal_automation_dispatch` | dzn_two_minutes |
| `Integrations/RenewalReminderWorker.php` | `RenewalReminderWorker` | `HOOK` | `dzn_renewal_reminder_dispatch` | daily |
| `Integrations/TeacherStatementEmailWorker.php` | `TeacherStatementEmailWorker` | `HOOK` | `dzn_teacher_statement_email_dispatch` | hourly recurring + additional one-shot trigger from `TeacherStatementEmailService` (`wp_schedule_single_event`) |
| `Integrations/WhatsAppGroups/WhatsAppBookingGroupWorker.php` | `WhatsAppBookingGroupWorker` | `HOOK` | `dzn_whatsapp_booking_group_dispatch` | dzn_two_minutes |


**Trigger notes:** 37 distinct hooks: 14 `dzn_two_minutes`, 7 `dzn_five_minutes`, 2 `five_minutes` (custom slug registered by plugin cron_schedules with 300s default, not built into WordPress), 6 `hourly` (2 of which also have additional one-shot enqueue triggers: `dzn_finance_notification_dispatch` and `dzn_teacher_statement_email_dispatch`), 4 `daily`, and 4 source-confirmed one-shot triggers (`AdminIntroWhatsAppNotifier`, `BookingCoordinationNotificationService`, `LessonLifecycleNotificationService`, `RenewalAutomationNotificationService`). Production schedule parity/heartbeats remain Phase 1/3/7.

## 5. Webhooks and background/corrective workflow inventory
- Provider webhook ingress: Stripe payment-provider events; Meta WhatsApp `/provider-events/meta`; Meta groups `/provider-events/meta-groups`; LiveKit `/livekit/webhook`. Separate trust boundaries (not provider webhooks): signed recorder-service operations (`/recording-service/{pull,callback,health,deletion-authorisation}`) and bearer-authenticated operator companion polling/result (`/meet/recorder/{next,result}`).
- Guarded corrective workflows inventoried in `02-PLATFORM-INVENTORY.md` §4 and `AGENTS.md` §2; workflow existence does not grant session authorisation.
- No `add_shortcode`/`register_block_type` calls found in candidate scan; confirm no other rendering entry points are missed before closing Phase 1.


## 6. Phase 1 follow-up gaps for this annex
- For every REST route, admin-post action, WP-CLI subcommand and worker: purpose, authentication/authorisation, inputs/outputs, side effects, dependencies, error handling, retry/recovery, tests and authoritative owner.
- Confirm production scheduled hook list, cron/host/Pi/gateway units (deferred A-11 evidence) via approved read-only diagnostics/operator reports.
- Verify dependency map in `03-ARCHITECTURE-MAP.md` and document legacy/duplicate usage evidence; do not delete code automatically.
- Independent reviewer verifies completeness before Phase 1 gate can pass.
