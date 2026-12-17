# DZN-ORP-001 — Entry-Point Register (Phase 1 working annex)
**Status:** Phase 1 IN PROGRESS — automated extraction from `origin/main` `9d878785` (2026-12-17); not yet the complete verified Phase 1 gate inventory. Purpose, auth, inputs/outputs, side effects, dependencies, error handling and tests are to be completed per entry point in Phase 1.
Validation of this working extraction: 39 direct `register_rest_route` calls across 17 files; **admin-post extraction is partial, not exhaustive** — the table below resolves literal hooks plus three known dynamic groups (cashbook 5, Configuration Centre 9, Research Name Suggestion 2) for **127 working resolved action names**, while source scan shows additional dynamic `admin_post_ . CONST` registrations in other controllers/portals that are not yet resolved; 42 `wp_schedule_event`/`wp_schedule_single_event` calls; 5 WP-CLI command roots; no `add_shortcode`/`register_block_type` occurrences found in `platform/src` or `theme` candidate scan. Do not treat these counts as a proven exhaustive total. No secrets/credentials or live command output are recorded here.

## 1. REST routes (`delnavazan-platform/v1` unless noted)
| Controller / source | Endpoint(s) / registration | Auth/method notes / verification |
|---|---|---|
| `Integrations/Configuration/ConfigurationRestController.php` | `/configuration/catalogue` GET; `/configuration/values` GET; `/configuration/validate` POST; `/configuration/draft` POST; `/configuration/publish` POST; `/configuration/history` GET; `/configuration/restore` POST; `/configuration/pricing` POST; `/configuration/notification` POST | Permission callbacks verified in source: VIEW for catalogue/values/history; MANAGE for validate/draft; PUBLISH for publish/restore/pricing/notification. Inputs/idempotency/side effects/tests still to map. |
| `Portals/StudentCheckoutController.php` | `/student/checkout`; `/student/checkout-status`; `/student/commercial-checkout`; `/student/intro-checkout`; `/student/intro-checkout-status` | Methods/auth callbacks not yet verified in this extraction. |
| `Portals/PortalPublicActionController.php` | `/portal/join` GET; `/portal/absence` GET; `/portal/absence/confirm` POST | All three register `permission_callback => __return_true` in source; handlers must enforce their own token/state controls — Phase 1/3 security mapping required. |
| `Core/Application/Recording/RecordingServiceRestController.php` | `/recordings/playback` POST; `/recording-service/pull` POST; `/recording-service/callback` POST; `/recording-service/health` POST; `/recording-service/deletion-authorisation` POST | **Not all provider webhooks.** `/recordings/playback` requires logged-in user + REST nonce + rate limit; `/recording-service/*` are signed recorder-service operations verified with keyed envelope/signature (pull is command-claim polling, callback/health/deletion-authorisation are signed service calls). Source-verified trust boundary; detailed auth matrix still Phase 1/3. |
| `Admin/Controller/PaymentExecutionController.php` | `/admin/payment-execution/checkout-reconcile`; `/admin/payment-execution/intro-payment-reconcile` | Admin auth/capability/idempotency to verify. |
| `Integrations/GoogleWorkspace/MeetRecorderController.php` | `/meet/recorder/next` GET; `/meet/recorder/result` POST | **Not provider webhooks.** Operator-owned recording companion: bearer-token authorization (`MeetRecorderQueue::token`, fail-closed when unconfigured), fixed-bucket rate limit 120/min; next polls pending classroom join, result submits joined/left/failed outcome. Source-verified. |
| `Integrations/Payment/Stripe/StripeWebhookController.php` | `/payment-provider-events/(?P<provider>[a-z0-9_]{1,32})` and same with `/(?P<account>[A-Za-z0-9_-]{1,32})` | Stripe provider webhook endpoints; signature/replay checks to verify in source/Phase 3. |
| `Integrations/WhatsAppGroups/MetaGroupsWebhookController.php` | `/provider-events/meta-groups` | Meta group lifecycle webhook; signature verification to confirm. |
| `Integrations/Notifications/MetaWhatsAppWebhookController.php` | `/provider-events/meta` | Meta WhatsApp webhook endpoint; signature/replay to confirm. |
| `Integrations/LiveKit/LiveKitWebhookController.php` | `/livekit/webhook` | LiveKit webhook; auth/signature to verify. |
| `Integrations/LiveKit/LiveKitTokenRestController.php` | `/livekit/session` | Session token endpoint auth to verify. |
| `Integrations/LiveKit/LiveKitAdministratorClassroomController.php` | `/admin/classroom/meet-link` | Admin classroom meet-link endpoint auth to verify. |
| `Public/CommercialPromotionRestController.php` | `/commercial/promotion/validate`; `/commercial/promotion/apply` | Public promotion validation/apply; auth, rate, side effects to verify. |
| `Public/BookingAvailabilityPreviewRestController.php` | `/booking-availability/preview` | Registered POST with public permission callback in source; handler validation/rate controls to verify. |
| `Public/BookingOptionsRestController.php` | `/booking-options` | Registered GET with public permission callback in source; inputs/rate controls to verify. |
| `Public/BookingDayAvailabilityRestController.php` | `/booking-availability/day` | Auth/method to verify. |
| `Public/BookingRequestRestController.php` | `/booking-requests` | Public booking intake; auth/validation/idempotency/rate to verify. |


## 2. Admin-post / portal / integration actions
Working table of resolved action names (literal registrations plus three dynamic groups: cashbook 5, Configuration Centre 9, Research Name Suggestion 2). **Partial, not exhaustive** — additional dynamic `admin_post_ . CONST` registrations elsewhere remain unresolved.

| Source file | Registered hooks |
|---|---|
| `Admin/Controller/AcademyClassOperationsController.php` | `admin_post_dzn_academy_mark_attended`, `admin_post_dzn_academy_reschedule_class` |
| `Admin/Controller/FinanceAdminController.php` | `admin_post_dzn_finance_export`, `admin_post_dzn_finance_ledger_import`, `admin_post_dzn_finance_ledger_import_confirm`, `admin_post_dzn_finance_ledger_import_template`, `admin_post_dzn_finance_manual_payment`, `admin_post_dzn_finance_promotion`, `admin_post_dzn_finance_receipts_report`, `admin_post_dzn_finance_refund`, `admin_post_dzn_finance_refund_release`, `admin_post_dzn_finance_refund_review`, `admin_post_dzn_finance_settings`, `admin_post_dzn_finance_statement`, `admin_post_dzn_finance_statement_batch`, `admin_post_dzn_finance_statement_email`, `admin_post_dzn_finance_statement_export`, `admin_post_dzn_finance_statement_schedule`, `admin_post_dzn_finance_statement_staff_summary`, `admin_post_dzn_finance_statement_workflow` |
| `Admin/Controller/FinancePayabilityController.php` | `admin_post_dzn_finance_payability` |
| `Admin/Controller/FinanceStatementController.php` | `admin_post_dzn_teacher_statement_download`, `admin_post_dzn_teacher_statement_email`, `admin_post_nopriv_dzn_teacher_statement_download` |
| `Admin/Controller/IntegrationControlPlaneController.php` | `admin_post_dzn_chatgpt_ads_save`, `admin_post_dzn_chatgpt_ads_test`, `admin_post_dzn_integration_settings_save`, `admin_post_dzn_integration_settings_test`, `admin_post_dzn_meta_pixel_save`, `admin_post_dzn_meta_pixel_test`, `admin_post_dzn_meta_whatsapp_template_refresh`, `admin_post_dzn_stripe_live_activation`, `admin_post_dzn_stripe_live_connection`, `admin_post_dzn_stripe_live_settings_save`, `admin_post_dzn_stripe_live_webhook_events`, `admin_post_dzn_stripe_live_webhook_verify`, `admin_post_dzn_stripe_test_activation`, `admin_post_dzn_stripe_test_connection`, `admin_post_dzn_stripe_test_settings_save` |
| `Admin/Controller/NotificationManagementController.php` | `admin_post_dzn_notification_approve_draft`, `admin_post_dzn_notification_channel_toggle_ajax`, `admin_post_dzn_notification_copy_discard`, `admin_post_dzn_notification_copy_publish`, `admin_post_dzn_notification_copy_restore`, `admin_post_dzn_notification_copy_restore_default`, `admin_post_dzn_notification_copy_save_draft`, `admin_post_dzn_notification_disable_blocked_mobile`, `admin_post_dzn_notification_enable_ready_mobile`, `admin_post_dzn_notification_event_channel_toggle`, `admin_post_dzn_notification_event_toggle`, `admin_post_dzn_notification_inbox_prune`, `admin_post_dzn_notification_provider_refresh`, `admin_post_dzn_notification_recover_leases`, `admin_post_dzn_notification_revoke_approval`, `admin_post_dzn_notification_test`, `admin_post_dzn_notification_test_retry`, `admin_post_dzn_notification_test_save` |
| `Admin/Controller/NotificationRuleAdminController.php` | `admin_post_dzn_rule_cutover`, `admin_post_dzn_rule_dry_run`, `admin_post_dzn_rule_rollback`, `admin_post_dzn_rule_save`, `admin_post_dzn_rule_seed`, `admin_post_dzn_rule_state`, `admin_post_dzn_rule_test` |
| `Admin/Controller/OperationalCashbookController.php` | `admin_post_dzn_cashbook_convert`, `admin_post_dzn_cashbook_reconcile`, `admin_post_dzn_cashbook_record`, `admin_post_dzn_cashbook_reverse`, `admin_post_dzn_cashbook_reverse_transfer` |
| `Admin/Controller/ConfigurationCentreController.php` | `admin_post_dzn_configuration_save_draft`, `admin_post_dzn_configuration_publish_draft`, `admin_post_dzn_configuration_discard_draft`, `admin_post_dzn_configuration_restore`, `admin_post_dzn_configuration_notification_draft`, `admin_post_dzn_configuration_notification_preview`, `admin_post_dzn_configuration_notification_publish`, `admin_post_dzn_configuration_pricing_preview`, `admin_post_dzn_configuration_pricing_publish` |
| `Admin/Controller/PortalCapabilityController.php` | `admin_post_dzn_portal_capability_command` |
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
| `Portals/PortalCalendarExportController.php` | `admin_post_dzn_portal_calendar_export`, `admin_post_nopriv_dzn_portal_calendar_export` |
| `Portals/PortalNotificationController.php` | `admin_post_dzn_portal_notification_read`, `admin_post_dzn_portal_notification_read_all` |
| `Portals/StudentAccountClaimController.php` | `admin_post_dzn_student_account_claim`, `admin_post_nopriv_dzn_student_account_claim` |
| `Portals/StudentProfileController.php` | `admin_post_dzn_student_profile_update` |
| `Portals/StudentReceiptController.php` | `admin_post_dzn_student_receipt` |
| `Portals/TeacherAvailabilitySelfServiceController.php` | `admin_post_dzn_teacher_accepting`, `admin_post_dzn_teacher_availability_copy_all`, `admin_post_dzn_teacher_availability_instrument_empty`, `admin_post_dzn_teacher_availability_range_remove`, `admin_post_dzn_teacher_availability_retire`, `admin_post_dzn_teacher_availability_rule`, `admin_post_dzn_teacher_availability_schedule`, `admin_post_dzn_teacher_day_off`, `admin_post_dzn_teacher_day_off_remove`, `admin_post_dzn_teacher_instruments` |
| `Portals/TeacherBookingResponseController.php` | `admin_post_dzn_teacher_booking_response` |
| `Portals/TeacherInvitationController.php` | `admin_post_dzn_teacher_invitation_claim`, `admin_post_nopriv_dzn_teacher_invitation_claim` |
| `Portals/TeacherOnboardingController.php` | `admin_post_dzn_teacher_onboarding_availability_profile`, `admin_post_dzn_teacher_onboarding_availability_rule`, `admin_post_dzn_teacher_onboarding_copy_day`, `admin_post_dzn_teacher_onboarding_profile`, `admin_post_dzn_teacher_onboarding_submit` |
| `Public/ResearchNameSuggestionController.php` | `admin_post_dzn_research_name`, `admin_post_nopriv_dzn_research_name` |

**Table total:** counted distinct action names printed in this table = **127** across **31** controller source files. This is not a proven complete total: additional dynamic admin-post registrations (e.g. DiagnosticsController, PoliciesController, DelegatedAccessController, AcademyTabController, GodModeController, PeopleDirectoryController, several portal controllers) are not yet resolved into hook names. Every handler requires auth/capability, nonce, input validation, side effects, error handling and tests mapped in Phase 1.


## 3. WP-CLI command roots and observed subcommands
| Root command | Source | Subcommand methods observed | Verification |
|---|---|---|---|
| `wp dzn-config` | ``Admin/Cli/ConfigurationCommand.php`` | catalogue, get, validate, publish, draft, history, restore, pricing, notification | Five-root registrations from `WP_CLI::add_command`; arguments/capability/idempotency/output to map in Phase 1; docs/AGENTS describe config authority. |
| `wp dzn-meet` | ``Admin/Cli/MeetMigrationCommand.php`` | status, provision_attendance_actor, migrate, repair, retry_booking, booking_recovery, worker, replace_teacher, approve_cohost_exception, retry_classroom, attendance_cutover, reconcile, participant_accounts, map_account, legacy_grants, rollback | **Authorisation is subcommand-specific and not uniformly enforced by the operator helper:** `requireOperator()` guards changing commands, but `status()` does not call it and reads health state including organizer email. Full command-by-command capability/output classification pending; no live output recorded. |
| `wp dzn-legal` | ``Admin/Cli/LegalPagesCommand.php`` | provision, status | Legal page provisioning command; capability/side effects to map. |
| `wp dzn-direct-term` | ``Admin/Cli/DirectTermCommand.php`` | provision_actor, status | Direct-term actor provisioning; side effects/audit to map. |
| `wp dzn-post-intro` | ``Admin/Cli/PostIntroRecoveryCommand.php`` | inspect, recover | Recovery command; capability/side effects to map. |


## 4. Scheduled/background worker hooks (source extraction)
Extracted 37 hook constants. Live release diagnostic (run 49982477241) confirmed a subset scheduled on production: `dzn_google_meet_classroom_worker` (`dzn_five_minutes`), `dzn_post_intro_activation_dispatch`, `dzn_lesson_reschedule_dispatch`, `dzn_lesson_completion_automation_dispatch`, `dzn_google_calendar_projection_dispatch`; full production scheduled-hook parity and worker heartbeat/recovery remain Phase 1/3/7 work.

| Source | Class | Constant | Hook |
|---|---|---|---|
| `Core/Application/AdminIntroWhatsAppNotifier.php` | `AdminIntroWhatsAppNotifier` | `HOOK` | `dzn_admin_intro_whatsapp` |
| `Core/Application/AttendanceEscalationWorker.php` | `AttendanceEscalationWorker` | `CRON_HOOK` | `dzn_attendance_escalation` |
| `Core/Application/BookingCoordinationNotificationService.php` | `BookingCoordinationNotificationService` | `HOOK` | `dzn_booking_coordination_notification` |
| `Core/Application/ConsentLifecycleWorker.php` | `ConsentLifecycleWorker` | `CRON_HOOK` | `dzn_consent_processing` |
| `Core/Application/Finance/FinanceNotificationService.php` | `FinanceNotificationService` | `HOOK` | `dzn_finance_notification_dispatch` |
| `Core/Application/Finance/Statements/TeacherStatementScheduleService.php` | `TeacherStatementScheduleService` | `HOOK` | `dzn_monthly_statement_draft` |
| `Core/Application/FinanceOutboxIntentDispositionService.php` | `FinanceOutboxIntentDispositionService` | `HOOK` | `dzn_finance_outbox_intent_disposition` |
| `Core/Application/LessonLifecycleNotificationService.php` | `LessonLifecycleNotificationService` | `DISPATCH_HOOK` | `dzn_lesson_lifecycle_notification` |
| `Core/Application/PortalNotificationRecorder.php` | `PortalNotificationRecorder` | `RETENTION_HOOK` | `dzn_portal_notification_retention` |
| `Core/Application/Recording/RecordingReconciliationWorker.php` | `RecordingReconciliationWorker` | `HOOK` | `dzn_recording_reconcile` |
| `Core/Application/RenewalAutomationNotificationService.php` | `RenewalAutomationNotificationService` | `DISPATCH_HOOK` | `dzn_renewal_automation_notification` |
| `Core/Application/TeacherInvitationDeliveryWorker.php` | `TeacherInvitationDeliveryWorker` | `HOOK` | `dzn_teacher_invitation_delivery_dispatch` |
| `Integrations/BookingAllocationNotificationWorker.php` | `BookingAllocationNotificationWorker` | `HOOK` | `dzn_booking_allocation_notification_dispatch` |
| `Integrations/BookingAllocationWorker.php` | `BookingAllocationWorker` | `HOOK` | `dzn_booking_allocation_dispatch` |
| `Integrations/BookingCalendarProjectionWorker.php` | `BookingCalendarProjectionWorker` | `HOOK` | `dzn_booking_calendar_projection_dispatch` |
| `Integrations/BookingCancellationRetractionWorker.php` | `BookingCancellationRetractionWorker` | `HOOK` | `dzn_booking_cancellation_retraction_dispatch` |
| `Integrations/BookingNoMatchWhatsAppWorker.php` | `BookingNoMatchWhatsAppWorker` | `HOOK` | `dzn_booking_no_match_dispatch` |
| `Integrations/BookingStudentNotificationWorker.php` | `BookingStudentNotificationWorker` | `HOOK` | `dzn_booking_student_notification_dispatch` |
| `Integrations/ChatGptAdsConversionWorker.php` | `ChatGptAdsConversionWorker` | `HOOK` | `dzn_chatgpt_ads_conversions` |
| `Integrations/DirectTermActivationWorker.php` | `DirectTermActivationWorker` | `HOOK` | `dzn_direct_term_activation_dispatch` |
| `Integrations/GoogleCalendarProjectionWorker.php` | `GoogleCalendarProjectionWorker` | `HOOK` | `dzn_google_calendar_projection_dispatch` |
| `Integrations/GoogleWorkspace/GoogleWorkspaceWorker.php` | `GoogleWorkspaceWorker` | `HOOK` | `dzn_google_meet_classroom_worker` |
| `Integrations/IntroCompletionDeadlineWorker.php` | `IntroCompletionDeadlineWorker` | `HOOK` | `dzn_intro_completion_deadline` |
| `Integrations/IntroPaymentExpiryWorker.php` | `IntroPaymentExpiryWorker` | `HOOK` | `dzn_intro_payment_expiry_dispatch` |
| `Integrations/IntroReminderWorker.php` | `IntroReminderWorker` | `HOOK` | `dzn_intro_reminder_dispatch` |
| `Integrations/LessonCompletionAutomationWorker.php` | `LessonCompletionAutomationWorker` | `HOOK` | `dzn_lesson_completion_automation_dispatch` |
| `Integrations/LessonReminderWorker.php` | `LessonReminderWorker` | `HOOK` | `dzn_lesson_reminder_dispatch` |
| `Integrations/LessonRescheduleWorker.php` | `LessonRescheduleWorker` | `HOOK` | `dzn_lesson_reschedule_dispatch` |
| `Integrations/LiveKit/LiveKitAttendanceReconciliationWorker.php` | `LiveKitAttendanceReconciliationWorker` | `HOOK` | `dzn_livekit_attendance_reconcile` |
| `Integrations/Notifications/NotificationWorkerBootstrap.php` | `NotificationWorkerBootstrap` | `HOOK` | `dzn_notification_dispatch` |
| `Integrations/Notifications/Rules/NotificationRuleDispatchWorker.php` | `NotificationRuleDispatchWorker` | `HOOK` | `dzn_notification_rule_dispatch` |
| `Integrations/PostIntroActivationWorker.php` | `PostIntroActivationWorker` | `HOOK` | `dzn_post_intro_activation_dispatch` |
| `Integrations/PostIntroSurveyWorker.php` | `PostIntroSurveyWorker` | `HOOK` | `dzn_post_intro_survey_dispatch` |
| `Integrations/RenewalAutomationWorker.php` | `RenewalAutomationWorker` | `HOOK` | `dzn_renewal_automation_dispatch` |
| `Integrations/RenewalReminderWorker.php` | `RenewalReminderWorker` | `HOOK` | `dzn_renewal_reminder_dispatch` |
| `Integrations/TeacherStatementEmailWorker.php` | `TeacherStatementEmailWorker` | `HOOK` | `dzn_teacher_statement_email_dispatch` |
| `Integrations/WhatsAppGroups/WhatsAppBookingGroupWorker.php` | `WhatsAppBookingGroupWorker` | `HOOK` | `dzn_whatsapp_booking_group_dispatch` |


## 5. Webhooks and background/corrective workflow inventory
- Provider webhook ingress: Stripe payment-provider events; Meta WhatsApp `/provider-events/meta`; Meta groups `/provider-events/meta-groups`; LiveKit `/livekit/webhook`. Separate trust boundaries (not provider webhooks): signed recorder-service operations (`/recording-service/{pull,callback,health,deletion-authorisation}`) and bearer-authenticated operator companion polling/result (`/meet/recorder/{next,result}`).
- Guarded corrective workflows inventoried in `02-PLATFORM-INVENTORY.md` §4 and `AGENTS.md` §2; workflow existence does not grant session authorisation.
- No `add_shortcode`/`register_block_type` calls found in candidate scan; confirm no other rendering entry points are missed before closing Phase 1.


## 6. Phase 1 follow-up gaps for this annex
- For every REST route, admin-post action, WP-CLI subcommand and worker: purpose, authentication/authorisation, inputs/outputs, side effects, dependencies, error handling, retry/recovery, tests and authoritative owner.
- Confirm production scheduled hook list, cron/host/Pi/gateway units (deferred A-11 evidence) via approved read-only diagnostics/operator reports.
- Verify dependency map in `03-ARCHITECTURE-MAP.md` and document legacy/duplicate usage evidence; do not delete code automatically.
- Independent reviewer verifies completeness before Phase 1 gate can pass.
