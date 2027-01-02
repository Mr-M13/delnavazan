#!/usr/bin/env bash
# Source contract for the read-only production release diagnostic.
set -Eeuo pipefail
root="$(cd "$(dirname "$BASH_SOURCE")/../.." && pwd)"
script="$root/deployment/qa/production-release-diagnostic.sh"
payload="$root/deployment/qa/production-release-diagnostic.php"
workflow="$root/.github/workflows/diagnose-production-release.yml"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
for file in "$script" "$payload" "$workflow"; do [[ -f "$file" ]] || fail "missing $file"; done
bash -n "$script" || fail 'diagnostic script shell syntax'
php -l "$payload" >/dev/null || fail 'diagnostic PHP syntax'
grep -Fq 'set -Eeuo pipefail' "$script" || fail 'diagnostic script must fail closed'
grep -Fq 'SHA_RE' "$script" || fail 'diagnostic script must require a full SHA'
grep -Fq 'run_diagnostic_ssh(){' "$script" || fail 'diagnostic script must name its read-only SSH invocation'
grep -Fq 'max_attempts=2' "$script" || fail 'diagnostic script must bound retry attempts to two'
grep -Fq 'Connection timed out|Operation timed out|Connection refused|No route to host' "$script" || fail 'diagnostic script must retry only recognised pre-connect failures'
grep -Fq 'retrying once after a short delay' "$script" || fail 'diagnostic script must disclose its single retry'
grep -Fq 'preconnect == 1 && attempt < max_attempts' "$script" || fail 'diagnostic script must gate retry on pre-connect failure and attempt bound'
if grep -Fq 'retry' "$workflow"; then fail 'diagnostic workflow must not add a blind SSH retry wrapper'; fi
# Bounded SSH connection handling is required on every production SSH workflow; no
# workflow may disable host-key checking or weaken authentication while setting it.
for production_workflow in "$root"/.github/workflows/*.yml; do
  if grep -Fq 'Host cp119.hosting-cloud.net' "$production_workflow"; then
    grep -Fq 'ConnectTimeout 20' "$production_workflow" || fail "missing ConnectTimeout 20 in $production_workflow"
    grep -Fq 'ServerAliveInterval 15' "$production_workflow" || fail "missing ServerAliveInterval 15 in $production_workflow"
    grep -Fq 'ServerAliveCountMax 3' "$production_workflow" || fail "missing ServerAliveCountMax 3 in $production_workflow"
    grep -Fq 'StrictHostKeyChecking yes' "$production_workflow" || fail "host-key checking weakened in $production_workflow"
    grep -Fq 'BatchMode yes' "$production_workflow" || fail "BatchMode missing in $production_workflow"
  fi
done
deploy_workflow="$root/.github/workflows/deploy-production.yml"
grep -Fq 'ConnectTimeout 20' "$deploy_workflow" || fail 'deploy workflow missing bounded SSH connect timeout'
if grep -Eq 'for attempt|while.*attempt' "$deploy_workflow"; then fail 'deploy workflow must not retry the mutating deployment script blindly'; fi
grep -Fq 'base64' "$script" || fail 'diagnostic payload transport missing'
grep -Fq 'eval(base64_decode' "$script" || fail 'diagnostic payload evaluation missing'
grep -Fq 'wp --path="$root" --skip-plugins --skip-themes "$cron_guard" eval' "$script" || fail 'diagnostic must use isolated WP-CLI eval (skip plugins and themes) with the WP-Cron guard'
grep -Fq -- "--exec=WP_CLI::add_wp_hook('pre_get_scheduled_event'" "$script" || fail 'diagnostic must short-circuit scheduled-event reads before WordPress loads'
grep -Fq -- "WP_CLI::add_wp_hook('pre_get_ready_cron_jobs'" "$script" || fail 'diagnostic must short-circuit ready-cron-job reads before WordPress loads'
grep -Fq -- "WP_CLI::add_wp_hook('muplugins_loaded'" "$script" || fail 'diagnostic must remove process-local WP-Cron hooks before WordPress loads'
for core_cron_hook in wp_cron wp_schedule_update_checks wp_schedule_delete_old_privacy_export_files wp_schedule_personal_data_cleanup_requests; do
  grep -Fq "'$core_cron_hook'" "$script" || fail "diagnostic must suppress core WP-Cron-related init hook: $core_cron_hook"
done
grep -Fq "remove_action('shutdown', '_wp_cron')" "$script" || fail 'diagnostic must suppress core WP-Cron shutdown callback'
grep -Fq 'RUNTIME_PROBE=' "$script" || fail 'diagnostic must emit sanitized runtime probe evidence'
grep -Fq 'BEGIN_BACKUP_PROBE' "$script" || fail 'diagnostic must define sanitized backup recovery probe'
grep -Fq 'BACKUP_PROBE=' "$script" || fail 'diagnostic must emit sanitized backup recovery probe evidence'
for backup_probe_needle in 'canonical_tooling' 'cron' 'backup_remote_canonical_target_configured' 'gdrive_remote_type_drive' 'gdrive_remote_custom_client_configured' 'crypt_remote_filename_encryption_standard' 'quota_total_bytes' 'quota_other_bytes' 'canonical_remote_latest_listing' 'canonical_remote_manifest' 'canonical_remote_latest_point' 'local_backup_points' 'latest_manifest' 'backup_log' 'cron_log' 'fail_categories' 'production_cutover_backup' 'prune_script_present' 'prune_script_sha256' 'softaculous_backups' 'updraftplus_local_directories' 'host_storage' 'remote_query_authority' 'health_script' 'cutover_script' 'backup_point_full_line_count' 'backup_point_db_line_count' 'backup_health_line_count' 'backup_point_db_schedule_expected' 'backup_health_schedule_expected' 'database_remote' 'cutover_remote' 'health_log'; do
  grep -Fq "$backup_probe_needle" "$script" || fail "backup recovery probe missing $backup_probe_needle"
done
grep -Fq 'config_summary' "$script" || fail 'backup recovery probe must parse rclone config metadata locally without printing it'
grep -Fq 'binary_on_path' "$script" || fail 'backup recovery probe must report rclone path resolution'
grep -Fq 'remote_query_authority' "$script" || fail 'backup recovery probe must declare the approved metadata-query authority'
grep -Fq 'about gdrive: --json' "$script" || fail 'backup recovery probe must query Google Drive quota under approved metadata authority'
grep -Fq "lsf --dirs-only --max-depth 1 'rclone-crypt:delnavazan-rollback-points'" "$script" || fail 'backup recovery probe must list encrypted canonical point metadata'
grep -Fq 'lsjson --files-only --max-depth 1' "$script" || fail 'backup recovery probe must verify remote point file inventory metadata'
grep -Fq 'cat "$bp_remote_target/manifest.json"' "$script" || fail 'backup recovery probe must parse remote manifest allowlisted metadata'
grep -Fq "size 'rclone-crypt:delnavazan-rollback-points' --json" "$script" || fail 'backup recovery probe must query remote size metadata against the fixed canonical target'
for forbidden_remote_query in 'listremotes' 'config show' 'rclone copy' 'rclone sync' 'rclone move' 'rclone delete' 'rclone deletefile' 'rclone rmdirs' 'rclone moveto' 'rclone copyto' 'rclone purge' 'rclone config create' 'rclone config delete' 'rclone config reconnect' 'rclone config update' 'rclone config password' 'rclone config edit'; do
  if grep -Fq -- "$forbidden_remote_query" "$script"; then fail "backup recovery probe must not run config-show or mutating rclone command: $forbidden_remote_query"; fi
done
grep -Fq "'backup_recovery'" "$payload" || fail 'diagnostic payload missing read-only backup recovery audit section'
for backup_payload_needle in 'updraftplus' 'option_presence' 'google_drive_selected' 'google_drive_folder_set' 'google_drive_auth_material_present' 'encryption_configured' 'remote_inventory_status' 'not_queried_without_provider_token' 'withheld_by_sanitization' 'backup_set_count' 'latest_backup_status' 'remote_service_backup_count' 'licence_key_present' 'expires_utc'; do
  grep -Fq "'$backup_payload_needle'" "$payload" || fail "backup recovery payload missing $backup_payload_needle"
done
grep -Fq 'cli_php_version' "$script" || fail 'runtime probe missing CLI PHP version'
grep -Fq 'web_handler_process_names' "$script" || fail 'runtime probe missing web handler process field'
grep -Fq 'cron_wp_cli_lines' "$script" || fail 'runtime probe missing cron worker evidence'
grep -Fq 'cron_wp_cron_lines' "$script" || fail 'runtime probe missing cron wp-cron evidence'
grep -Fq 'ps -eo comm=' "$script" || fail 'runtime probe must inspect process names via ps -eo comm='
grep -Fq 'crontab -l' "$script" || fail 'runtime probe must read crontab with -l only'
for forbidden_crontab in 'crontab -r' 'crontab -e' 'crontab -i' 'crontab -u'; do
  if grep -Fq "$forbidden_crontab" "$script" "$payload"; then fail "runtime probe must never modify crontab: $forbidden_crontab"; fi
done
for forbidden_ps in 'ps -eo args=' 'ps -eo command' 'ps -o args=' 'ps -o command' 'ps aux' 'ps -ef'; do
  if grep -Fq "$forbidden_ps" "$script" "$payload"; then fail "runtime probe must use process names only, never raw arguments: $forbidden_ps"; fi
done
for needle in 'schema' 'build' 'plugin_active' 'completed_052' 'activation_jobs' 'failed_jobs' 'latest_jobs' 'preparation_states' 'attendance_cases' 'payability' 'instalment_policy' 'stripe' 'cron_hooks' 'admin_lesson_screen' 'replacement_actor' 'reschedule_actor' 'calendar_actor' 'projection_worker_ready' 'google_oauth_configured' 'replacement_workflow' 'proposals_by_kind_state' 'recent_calendar_projections' 'join_reference_present' 'portal_join_ready' 'recent_meeting_projections' 'recent_calendar_jobs' 'failed_calendar_detail' 'dzn_lesson_reschedule_dispatch' 'dzn_google_calendar_projection_dispatch' 'meet_operational' 'DZN_MEET_CLASSROOM_ENABLED' 'DZN_MEET_AUTO_RECONCILE' 'classroom_enabled' 'auto_reconcile' 'worker' 'hook_registered' 'occurrences' 'recurrence' 'next_run_utc' 'cron_disabled' 'health' 'organizer_oauth' 'code_probe' 'upcoming_probe' 'configured_actionable' 'disabled_guard_current' 'credential_expiration' 'identity_state' 'credential_state' 'recording_configuration' 'active_classrooms_by_recording_state' 'upcoming_window' 'upcoming_breakdown' 'upcoming_reference_probe' 'recent_events' 'provider_control_verified' 'lessons' 'booking_confirmation' 'booking_recovery' 'classroom_exists' 'classroom_state' 'cohost_state' 'active_schedule_version_match' 'reference_present' 'join_ready' 'failure_code' 'attempt_count' 'dzn_google_meet_classroom_worker' 'notification_operational' 'rule_engine' 'cutover_option_present' 'cutover_map' 'cutover_enabled_count' 'cutover_enabled_events' 'rule_definition_states' 'rule_version_states' 'rule_event_states' 'rule_events_pending_older_15m' 'rule_events_pending_older_60m' 'rule_delivery_states' 'rule_deliveries_due' 'rule_deliveries_overdue_15m' 'rule_deliveries_retry_due' 'rule_deliveries_retry_next_hour' 'rule_suppressed_deliveries' 'rule_attempt_outcomes' 'rule_log_codes_24h' 'canonical_queue' 'notification_states' 'notification_pending_older_15m' 'notification_pending_older_60m' 'outbox_by_status' 'outbox_pending_older_15m' 'outbox_pending_older_60m' 'attempt_outcomes' 'attempts_leased_older_15m' 'attempt_expired_leases' 'deliveries' 'deliveries_unapplied' 'deliveries_observed_24h' 'suppression_states' 'suppressed_notifications' 'provider_message_states' 'provider_webhook_outcomes' 'provider_webhook_replays' 'worker_health' 'schedule_status' 'overdue' 'health_attention' 'provider_readiness' 'whatsapp_send_ready' 'whatsapp_webhook_ready' 'sms_ir_verified' 'notification_runtime_configured' 'runtime_compatibility' 'wp_cli_php_version' 'wp_cli_sapi' 'wp_cron_disabled' 'htaccess_present_and_readable' 'htaccess_php_handler_tokens' 'web_php_version_status' 'worker_runtime_status' 'migration_readiness' 'teacher_role_integrity' 'active_teacher_principal_count' 'teacher_role_present_count' 'teacher_role_missing_count' 'role_state_counts' 'role_audit_event_counts' 'role_change_origin_audit_scope' 'native_wordpress_role_edit_audit' 'rollback_compatibility' 'intro_obligation_mapping_count' 'pre_1390_code_compatible' 'automatic_rollback_guard' 'refuses_previous_release_without_intro_obligation_support_when_rows_exist' 'schema_option' 'completed_marker_count' 'completed_093_teacher_principal_role_backfill' 'completed_099_booking_waiting_list' 'completed_099_post_intro_recovery_diagnostics' 'completed_101_configuration_centre' 'completed_103_notification_rule_engine' 'migration_lock_present' 'teacher_principal_projection_mismatch_count' 'teacher_principal_role_backfill_expected_count' 'teacher_principal_role_backfill_missing_role_count' 'financial_operational' 'refund_chargeback_evidence' 'unmatched_evidence_count' 'deferred_evidence_count' 'rejected_evidence_count' 'reversed_evidence_count' 'reconciliation_pending_exception_count' 'legacy_unmarked_accepted_chargeback_count' 'open_commercial_exceptions' 'open_finance_exceptions' 'reconciliation_command_states' 'reconciliation_cursor_option_present' 'reconciliation_cursor_keys' 'attendance_actors' 'provider_evidence_configured' 'settlement_configured' 'pending_settlements_count' 'isolated_bootstrap' 'plugin_bootstrap_executed' 'runtime_hooks_status' 'read_status' 'reconciliation_cursor_value_valid' 'actor_probe_status' 'pending_settlements_read' 'notification_runtime_status' 'schema_status' 'schema_option_status' 'credential_read_status' 'configuration_presence' 'configured_status' 'google_oauth_status' 'cron_read_status' 'schedule_read_status' 'organizer_read_status' 'wp_cron_execution_suppressed' 'cron_recurrence_sanitized' 'cron_diagnostics' 'valid_event_count' 'malformed_event_count' 'malformed_categories' 'invalid_root' 'invalid_timestamp' 'invalid_event_bucket' 'invalid_hook_name' 'invalid_event_shape' 'invalid_schedule' 'other_hook_count' 'custom_recurrence_count' 'details_withheld'; do
  grep -Fq "'$needle'" "$payload" || fail "diagnostic payload missing $needle"
done
for bcp_needle in 'business_continuity_impact' 'read_only' 'windows' 'now_utc' 'plus_7_days_utc' 'plus_14_days_utc' 'plus_30_days_utc' 'students' 'total_active' 'active_with_country_code_ir' 'active_with_timezone_asia_tehran' 'active_with_portal_principal' 'active_with_upcoming_canonical_lessons_7d' 'active_by_country_code' 'active_by_country_code_truncated' 'active_by_timezone' 'active_by_timezone_truncated' 'teachers' 'active_with_availability_profile' 'active_with_upcoming_canonical_lessons_30d' 'availability_timezone_counts' 'availability_timezone_counts_truncated' 'upcoming_canonical_lessons_by_teacher' 'upcoming_canonical_lessons_by_teacher_truncated' 'upcoming_legacy_lessons_by_teacher' 'upcoming_legacy_lessons_by_teacher_truncated' 'upcoming_intro_confirmations_by_teacher' 'upcoming_intro_confirmations_by_teacher_truncated' 'scheduled_classes' 'canonical_7d' 'canonical_14d' 'canonical_30d' 'legacy_7d' 'legacy_14d' 'legacy_30d' 'introductory_7d' 'introductory_14d' 'introductory_30d' 'confirmed' 'awaiting_payment' 'pending_projection' 'awaiting_conference' 'retryable' 'active_intro_confirmation_states' 'intro_booking_confirmation_states' 'intro_booking_request_states' 'open_intro_requests' 'expiry_and_deadline_processes' 'open_intro_requests_retention_due_7d' 'booking_allocation_offers' 'booking_allocation_offers_30d' 'commercial_offers_by_state' 'commercial_offers_issued_expiring_7d' 'commercial_offers_issued_past_expiry' 'continuation_reservations_by_state' 'active_continuation_reservations_expiring_7d' 'active_continuation_reservations_past_expiry' 'intro_payment_obligations_by_state' 'pending_intro_payment_obligations_past_due' 'pending_intro_payment_obligations_due_7d' 'intro_checkout_sessions_by_state' 'commercial_entitlements_by_state' 'outstanding_payments_and_renewals' 'unsettled_obligations_by_currency' 'recurring_enrolments_by_state' 'renewal_cycles_by_state' 'active_renewal_cycles_charge_and_guarantee_windows' 'notification_and_automation_queues' 'booking_request_student_notifications_by_state' 'booking_allocation_notifications_by_state' 'lesson_reschedule_notifications_by_state' 'notification_rule_events_by_state' 'notification_rule_deliveries_by_state' 'platform_outbox_by_status' 'portal_notifications_total'; do
  grep -Fq "'$bcp_needle'" "$payload" || fail "diagnostic payload missing business continuity impact field $bcp_needle"
done
grep -Fq "\$activeIntroStates = array('confirmed', 'awaiting_payment', 'pending_projection', 'awaiting_conference', 'retryable');" "$payload" || fail 'diagnostic payload must cover every active introductory confirmation state'
for emergency_needle in 'emergency_continuity' 'dzn_bcp_001_suspension' 'option_present' 'policy_class_available' 'corrupt' 'fail_closed' 'suspension' 'active_suspension_id' 'latest_grace_until_utc' 'deadlines_deferred' 'notifications_paused' 'intake_paused' 'history' 'history_truncated' 'audit' 'event_counts' 'events_truncated' 'upcoming_protection' 'window_ends_at_utc' 'canonical_lessons' 'legacy_lessons' 'intro_confirmations' 'protected_fail_closed' 'teacher_exempt' 'outside_suspension' 'counts_complete' 'waiting_list' 'entries_by_state' 'entries_total' 'requests_in_waiting_list_state' 'automation_guards' 'guard_markers_present' 'all_guard_markers_present' 'missing_marker_files' 'unrelated_control_surfaces' 'backup_recovery_section_read_only' 'financial_operational_section_read_only' 'operational_verification_section_read_only' 'notification_rule_cutover_enabled_count' 'attendance_pending_settlements_count' 'pre_activation_reconciliation' 'exposure_start_utc' 'activation_started_at_utc' 'safe_corrective_actions' 'canonical_presumed_completed_lessons' 'legacy_completed_lessons' 'intro_outcomes' 'attendance_cases' 'commercial_offer_deadlines' 'continuation_reservation_deadlines' 'finance_snapshots' 'recommended_safe_action' 'review_and_reorganize_intro_without_second_payment' 'reassess_attendance_under_canonical_authority' 'restore_schedule_via_reschedule_authority' 'review_schedule_outcome_under_canonical_authority' 'reopen_payment_window_via_resume_enrolment' 'review_payment_outcome_under_canonical_authority' 'preserve_teacher_remuneration' 'automatic_completion'; do
  grep -Fq "'$emergency_needle'" "$payload" || fail "diagnostic payload missing emergency continuity field $emergency_needle"
done
for needle in 'operational_verification' 'finance_exception_verification' 'finance_operator_authority' 'finance_capable_accounts' 'target_account' 'attendance_delivery_verification' 'direct_term_verification' 'student_payment_verification' 'open_exception_rows' 'candidate_missing_snapshot_lessons' 'open_exception_contexts' 'remuneration_evidence' 'snapshot_evidence' 'related_batch_runs' 'completed_lessons_missing_snapshot' 'past_ended_authorised_without_case' 'settled_cases_with_completion_snapshot_payability' 'promotion_redemptions' 'payment_execution_commands' 'direct_term_activation_jobs'; do
  grep -Fq "'$needle'" "$payload" || fail "diagnostic payload missing operational verification field $needle"
done
for needle in 'teacher_availability_integrity' 'attendance_review_presentation' 'active_rules_without_instrument' 'active_editor_loadable_rules' 'active_skipped_by_editor_rules' 'active_end_not_after_start_rules' 'active_unaligned_rules' 'active_weekday_invalid_rules' 'active_timezone_mismatch_rules' 'active_invalid_timezone_rules' 'active_rules_without_profile' 'active_overlap_pairs' 'active_adjacent_pairs' 'active_teacher_instrument_scopes' 'active_teachers_with_only_skipped_rules' 'inactive_editor_skipped_rules' 'identity_reliable_count' 'identity_unreliable_count' 'identity_issue_counts' 'category_counts' 'class_type_counts' 'teacher_presence_status_counts' 'student_presence_status_counts' 'rule_summary_status_counts' 'absence_request_claims_count' 'support_html_present' 'support_html_present_count' 'support_controller_available' 'support_shortcut_evaluation' 'requires_authenticated_administrator' 'technical_details_present'; do
  grep -Fq "'$needle'" "$payload" || fail "diagnostic payload missing integrity probe field $needle"
done
grep -Fq 'student_reference:' "$workflow" || fail 'diagnostic workflow must expose optional student_reference input'
grep -Fq 'DZN_DIAGNOSTIC_STUDENT_REFERENCE' "$workflow" || fail 'diagnostic workflow must pass the optional student reference through the validated environment variable'
grep -Fq 'DZN_DIAGNOSTIC_STUDENT_REFERENCE' "$script" || fail 'diagnostic script must validate/pass the optional student reference environment variable'
grep -Fq 'DZN_DIAGNOSTIC_STUDENT_REFERENCE' "$payload" || fail 'diagnostic payload must read the optional student reference environment variable'
grep -Fq '^DZN-STU-[0-9]{6}$' "$script" || fail 'diagnostic script must strictly validate the optional student reference format'
grep -Fq 'operator_user_id:' "$workflow" || fail 'diagnostic workflow must expose optional operator_user_id input'
grep -Fq 'DZN_DIAGNOSTIC_OPERATOR_USER_ID' "$workflow" || fail 'diagnostic workflow must pass the optional operator user id through the validated environment variable'
grep -Fq 'DZN_DIAGNOSTIC_OPERATOR_USER_ID' "$script" || fail 'diagnostic script must validate/pass the optional operator user id environment variable'
grep -Fq 'DZN_DIAGNOSTIC_OPERATOR_USER_ID' "$payload" || fail 'diagnostic payload must read the optional operator user id environment variable'
grep -Fq '^[1-9][0-9]{0,11}$' "$script" || fail 'diagnostic script must strictly validate the optional operator user id format'
grep -Fq 'exposure_start_utc:' "$workflow" || fail 'diagnostic workflow must expose optional exposure_start_utc input'
grep -Fq 'DZN_DIAGNOSTIC_EXPOSURE_START_UTC' "$workflow" || fail 'diagnostic workflow must pass the optional exposure start through the validated environment variable'
grep -Fq 'DZN_DIAGNOSTIC_EXPOSURE_START_UTC' "$script" || fail 'diagnostic script must validate/pass the optional exposure start environment variable'
grep -Fq 'DZN_DIAGNOSTIC_EXPOSURE_START_UTC' "$payload" || fail 'diagnostic payload must read the optional exposure start environment variable'
grep -Fq 'DZN_DIAGNOSTIC_EXPOSURE_START_UTC must be UTC YYYY-MM-DDTHH:MM:SSZ' "$script" || fail 'diagnostic script must strictly validate the optional exposure start format'
grep -Fq '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$' "$script" || fail 'diagnostic exposure start must use a shell-safe space-free UTC format'
for forbidden in 'option update' 'option delete' 'db query' 'cron event run' 'cache flush' 'plugin activate' 'plugin deactivate' 'theme activate' 'post delete' 'user create' 'maintenance-mode activate' 'maintenance-mode deactivate' 'wp_insert' 'wp_update' 'wp_delete' 'wp_schedule_event' 'wp_clear_scheduled_hook' 'wp_unschedule_event' 'ensureForLesson' 'ensureForBooking' 'retryClassroom' 'approveCoHostException' 'wp_remote_' 'wp_salt(' 'has_action(' '->verified(' '->sendReady(' '->webhookReady(' '->open(' '_get_cron_array(' '->health(' 'rclone copy' 'rclone sync' 'rclone move' 'rclone delete' 'rclone purge' 'rclone mkdir' 'rclone rmdir' 'rclone config create' 'rclone config delete' 'rclone config reconnect' 'rclone touch' 'rclone backend'; do
  if grep -Fq -- "$forbidden" "$script" "$payload"; then fail "diagnostic must remain read-only: $forbidden"; fi
done
runtime_script="$root/platform/runtime/bin/run-release-diagnostic-runtime.sh"
workflow_gate="$root/.github/workflows/pr-runtime-gate.yml"
[[ -x "$runtime_script" ]] || fail 'release diagnostic runtime exercise missing or not executable'
bash -n "$runtime_script" || fail 'release diagnostic runtime exercise shell syntax'
grep -Fq -- '--skip-plugins --skip-themes' "$runtime_script" || fail 'release diagnostic runtime exercise must skip plugins and themes'
grep -Fq -- "--exec=WP_CLI::add_wp_hook('pre_get_scheduled_event'" "$runtime_script" || fail 'release diagnostic runtime exercise must short-circuit scheduled-event reads'
grep -Fq -- "WP_CLI::add_wp_hook('pre_get_ready_cron_jobs'" "$runtime_script" || fail 'release diagnostic runtime exercise must short-circuit ready-cron-job reads'
grep -Fq -- "WP_CLI::add_wp_hook('muplugins_loaded'" "$runtime_script" || fail 'release diagnostic runtime exercise must install the WP-Cron guard'
for core_cron_hook in wp_cron wp_schedule_update_checks wp_schedule_delete_old_privacy_export_files wp_schedule_personal_data_cleanup_requests; do
  grep -Fq "'$core_cron_hook'" "$runtime_script" || fail "release diagnostic runtime guard missing core cron hook: $core_cron_hook"
done
for runtime_case in 'hardening_fixture' 'snapshot_after_salt_delete' 'hide_plugin_root' 'user_lookup_failed' 'reconciliation_command_states' 'malformed schema' 'legacy_versionless' 'booking_recovery' 'release_diagnostic_cron_secret_marker' 'prepare_prior_plugin' 'use_prior_plugin' 'restore_candidate_plugin' 'legacyInconsistentWithOrganizerHealth' 'malformed_cron_fixture' 'third_party_cron_fixture' 'third_party_custom_interval' 'release_diagnostic_unknown_recurrence_marker' 'booking_recovery_isolated_read_unavailable' 'student_verification_fixture' 'backup_recovery_fixture' 'backup_recovery' 'runtime-secret-updraft-passphrase' 'DZN-STU-000035' 'availability_fixture' 'availability_rule_fixture' 'review_case_fixture' 'review-case-fixture' 'teacher_availability_integrity' 'attendance_review_presentation' 'finance_recovery_fixture' 'finance_recovery' 'finance_operator_authority' 'open_exception_contexts' 'DZN_DIAGNOSTIC_OPERATOR_USER_ID' 'bcp_fixture' 'bcp_cleanup' 'bcp_suspension' 'emergency_continuity' 'DZN_DIAGNOSTIC_EXPOSURE_START_UTC'; do
  grep -Fq "$runtime_case" "$runtime_script" "$root/platform/tests/production-release-diagnostic-runtime.php" || fail "release diagnostic runtime exercise missing case: $runtime_case"
done
grep -Fq 'DZN_DIAGNOSTIC_CODE_COUNT' "$script" || fail 'diagnostic script must use chunked payload environment values'
grep -Fq 'DZN_DIAGNOSTIC_CODE_COUNT' "$runtime_script" || fail 'runtime diagnostic exercise must use chunked payload environment values'
grep -Fq 'REMOTE_HEAD' "$script" || fail 'diagnostic script must stream the remote script instead of passing the payload as an argument'
grep -Fq 'run-release-diagnostic-runtime.sh' "$workflow_gate" || fail 'release diagnostic runtime exercise must run in the required runtime check'
php "$root/deployment/qa/production-release-diagnostic-unit.php" || fail 'diagnostic output unit failed'

# Behavioral test for the sanitized shell RUNTIME_PROBE: deterministic stubs cover
# process-name filtering, absolute-path WP-CLI cron lines, secrets in cron, >20
# handler names, and unavailable/no crontab output. Never touches real crontab.
probe_dir="$(mktemp -d)"
trap 'rm -rf "$probe_dir"' EXIT
mkdir -p "$probe_dir/bin"
cat > "$probe_dir/bin/php" <<'STUB'
#!/usr/bin/env bash
printf '8.2.12\n'
STUB
cat > "$probe_dir/bin/ps" <<'STUB'
#!/usr/bin/env bash
if [[ "${PROBE_TEST_MODE:-normal}" == 'many' ]]; then
  for i in $(seq 1 25); do printf 'lsphp%s\n' "$i"; done
else
  printf '%s\n' 'lsphp81' 'php-fpm83' 'php<script>' 'evil;rm -rf /' 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
fi
STUB
cat > "$probe_dir/bin/crontab" <<'STUB'
#!/usr/bin/env bash
if [[ "${PROBE_TEST_MODE:-normal}" == 'no-crontab' ]]; then
  printf 'no crontab for user\n' >&2
  exit 1
fi
[[ "${1:-}" == '-l' ]] || { printf 'unexpected crontab operation\n' >&2; exit 2; }
printf '%s\n' '# comment wp' '*/5 * * * * /usr/local/bin/wp --path=/home/user/public_html cron event run --due-now' '*/2 * * * * /usr/bin/php /home/user/public_html/wp-cron.php' 'SECRET_TOKEN=secretcronvalue'
STUB
chmod 755 "$probe_dir/bin/php" "$probe_dir/bin/ps" "$probe_dir/bin/crontab"
{
  printf 'set -Eeuo pipefail\n'
  sed -n '/^# BEGIN_RUNTIME_PROBE$/,/^# END_RUNTIME_PROBE$/p' "$script"
} > "$probe_dir/probe.sh"
for mode in normal many no-crontab; do
  out="$probe_dir/output-$mode.txt"
  env PATH="$probe_dir/bin:$PATH" PROBE_TEST_MODE="$mode" bash "$probe_dir/probe.sh" > "$out"
  grep -Eq 'secretcronvalue|/home/user|evil;rm|php<script>|unexpected crontab' "$out" && fail "runtime probe leaked raw/unsafe text in mode $mode"
  probe_json="$(sed -n 's/^RUNTIME_PROBE=//p' "$out")"
  [[ -n "$probe_json" ]] || fail "runtime probe emitted no JSON in mode $mode"
  MODE="$mode" PROBE_JSON="$probe_json" php -r '
    $d = json_decode((string) getenv("PROBE_JSON"), true);
    if (!is_array($d)) exit(11);
    if (($d["cli_php_version"] ?? "") !== "8.2.12") exit(12);
    $names = $d["web_handler_process_names"] ?? null;
    if (!is_array($names) || count($names) > 20) exit(13);
    foreach ($names as $name) { if (!is_string($name) || preg_match("/^[a-z0-9._-]{1,64}$/", $name) !== 1) exit(14); }
    $mode = (string) getenv("MODE");
    if ($mode === "normal") {
      if (!in_array("lsphp81", $names, true) || !in_array("php-fpm83", $names, true)) exit(15);
      if (($d["crontab_command_available"] ?? null) !== true || ($d["crontab_list_succeeded"] ?? null) !== true) exit(16);
      if (($d["cron_noncomment_lines"] ?? -1) !== 3 || ($d["cron_wp_cli_lines"] ?? -1) !== 1 || ($d["cron_wp_cron_lines"] ?? -1) !== 1) exit(17);
    } elseif ($mode === "many") {
      if (count($names) !== 20) exit(18);
    } elseif ($mode === "no-crontab") {
      if (($d["crontab_command_available"] ?? null) !== true || ($d["crontab_list_succeeded"] ?? null) !== false) exit(19);
      if (($d["cron_wp_cli_lines"] ?? -1) !== 0 || ($d["cron_wp_cron_lines"] ?? -1) !== 0) exit(20);
    }
  ' || fail "runtime probe behavioral assertion failed in mode $mode"
done

# Behavioral test for the sanitized shell BACKUP_PROBE: metadata, allowlisted statuses and
# numeric counts only. Stubs cover rclone/cron output containing secrets and unrelated names;
# the fixture never touches real remotes, cron, backups or production data.
backup_home="$probe_dir/backup-home"
backup_bin="$probe_dir/backup-bin"
backup_root="$backup_home/domains/delnavazan.com/public_html"
backup_points="$backup_home/backups/delnavazan-rollback-points/points"
backup_point="$backup_points/20261230T145901Z"
backup_cutover="$backup_home/backups/delnavazan-production-cutover/20261230T145901Z-1137900-b509dbf155e5"
mkdir -p "$backup_home/bin" "$backup_home/.config/rclone" "$backup_home/backups/delnavazan-rollback-points" \
  "$backup_point" "$backup_cutover" "$backup_home/softaculous_backups" \
  "$backup_root/wp-content/updraft" "$backup_root/wp-content/uploads/updraft" \
  "$backup_root/wp-content/uploads/updraftplus" "$backup_bin"
chmod 700 "$backup_home/backups/delnavazan-rollback-points"
printf '#!/usr/bin/env bash\n' > "$backup_home/bin/dzn-backup-point.sh"
printf '#!/usr/bin/env bash\n' > "$backup_home/bin/dzn-restore-point.sh"
printf '#!/usr/bin/env bash\n' > "$backup_home/bin/dzn-backup-health.sh"
printf '#!/usr/bin/env bash\n' > "$backup_home/bin/dzn-upload-cutover-backup.sh"
chmod 700 "$backup_home/bin/dzn-backup-point.sh" "$backup_home/bin/dzn-restore-point.sh" "$backup_home/bin/dzn-backup-health.sh" "$backup_home/bin/dzn-upload-cutover-backup.sh"
cat > "$backup_home/.config/rclone/rclone.conf" <<'INI'
[gdrive]
type = drive
client_id = secret-client-id.apps.googleusercontent.com
token = {"refresh_token":"secret-token"}
[unrelated]
type = drive
token = super-secret-token
[rclone-crypt]
type = crypt
remote = gdrive:delnavazan-rollback
filename_encryption = standard
directory_name_encryption = true
password_obscured = secret-crypt-value
INI
chmod 600 "$backup_home/.config/rclone/rclone.conf"
for backup_file in database.sql.gz public_html.tar.gz database.sql.gz.sha256 public_html.tar.gz.sha256; do
  printf 'synthetic\n' > "$backup_point/$backup_file"
done
cat > "$backup_point/manifest.json" <<'JSON'
{"tool":"deployment/qa/backup-point.sh","format":1,"point":"20261230T145901Z","created_utc":"2026-12-30T15:00:00Z","environment":"production","build_id":"main-b509dbf155e5","schema_version":"66","retention_keep":2,"wordpress_root":"/home/user/secret/path","database":{"file":"database.sql.gz","sha256":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","bytes":1234},"files":{"file":"public_html.tar.gz","sha256":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","bytes":5678}}
JSON
printf 'OFFSITE=skipped\n2026-12-30T15:00:00Z point=20261230T145901Z build=main-111111111111 schema=66 db_sha=aaa files_sha=bbb keep=2 offsite=skipped\n' \
  > "$backup_home/backups/delnavazan-rollback-points/backup-point.log"
cat > "$backup_home/backups/delnavazan-rollback-points/cron.log" <<'LOG'
ROLLBACK_POINT=ok
OFFSITE=skipped
FAIL  WP-CLI is required on the production host secret-wp-cli-fail
FAIL  refusing: wp_get_environment_type() is 'staging', not 'production'
FAIL  refusing: deployed build identity 'bad' is not main-<12 hex>; deploy the current production build first secret-build-fail
FAIL  refusing: dzn_platform_schema_version is 'bad', not a numeric schema version
FAIL  refusing: deployed Platform schema constant is unreadable; cannot take a restorable point
FAIL  direct database export failed secret-db-fail
FAIL  file archive is missing a regular Delnavazan theme static probe asset secret-theme-fail
FAIL  rollback point 20261230T145901Z is valid locally but the off-site copy failed secret-offsite-fail
FAIL  could not publish the rollback point secret-workspace-fail
FAIL  backup root is unavailable: /secret/root/path secret-root-fail
FAIL  DZN_BACKUP_ROOT must be an absolute path secret-root-config-fail
FAIL  unexpected failure secret-other-fail
LOG
printf 'BACKUP_HEALTH={"read_only":true,"status":"ok","checked_at":"2026-12-31T06:00:00Z","alerts":[],"full":{"remote_complete_count":2,"remote_incomplete_count":0},"database":{"remote_complete_count":3,"remote_incomplete_count":1},"storage":{"quota_status":"ok","free_bytes":11106127360},"secret_extra":"secret-health-marker"}\n' > "$backup_home/backups/delnavazan-rollback-points/health.log"
printf 'select 1;\n' > "$backup_cutover/database.sql"
printf '{}\n' > "$backup_cutover/deployment.json"
printf '#!/usr/bin/env bash\n' > "$backup_home/backups/delnavazan-production-cutover/prune-production-backups.sh"
printf 'prune report synthetic\n' > "$backup_home/backups/delnavazan-production-cutover/prune.log"
printf 'synthetic\n' > "$backup_home/softaculous_backups/secret-backup-file"
printf 'synthetic\n' > "$backup_root/wp-content/updraft/backup.zip"
printf 'synthetic\n' > "$backup_root/wp-content/uploads/updraftplus/temp.bin"
cat > "$backup_bin/rclone" <<'STUB'
#!/usr/bin/env bash
case "${1:-}" in
  version) printf 'rclone v1.76.0\n' ;;
  about) printf '{"total":16106127360,"used":5000000000,"free":11106127360,"trashed":250000000,"other":100000000}\n' ;;
  lsf)
    dirs=0; path=''
    while [[ $# -gt 0 ]]; do
      case "$1" in
        --dirs-only) dirs=1; shift ;;
        --max-depth|--contimeout|--timeout) shift 2 ;;
        --ask-pass*) shift ;;
        *) path="$1"; shift ;;
      esac
    done
    if (( dirs == 1 )); then
      case "$path" in
        */db) printf '20261231T060000Z/\n20261230T060000Z/\n20261231T050000Z/\nsecret-unrelated-db/\n' ;;
        */cutover) printf '20261231T060000Z-1234-0000000000000000000000000000000000000000/\n20261230T060000Z-1234-0000000000000000000000000000000000000000/\nsecret-unrelated-cutover/\n' ;;
        *) printf '20261230T145901Z/\n20261229T030700Z/\nsecret-unrelated-directory/\n' ;;
      esac
    else
      case "$path" in
        */db/20261231T060000Z) printf 'manifest.json\ndatabase.sql.gz\ndatabase.sql.gz.sha256\n' ;;
        */cutover/20261231T060000Z-1234-0000000000000000000000000000000000000000) printf 'manifest.json\ndatabase.sql\napplication-files.tar.gz\nbefore.json\ndeployment.json\n' ;;
        *) exit 98 ;;
      esac
    fi ;;
  lsjson)
    printf '[{"Path":"manifest.json","Size":111,"IsDir":false},{"Path":"database.sql.gz","Size":1234,"IsDir":false},{"Path":"public_html.tar.gz","Size":5678,"IsDir":false},{"Path":"database.sql.gz.sha256","Size":80,"IsDir":false},{"Path":"public_html.tar.gz.sha256","Size":81,"IsDir":false},{"Path":"secret-extra.txt","Size":999,"IsDir":false}]\n' ;;
  cat)
    case "${2:-}" in
      *'/manifest.json') printf '{"tool":"deployment/qa/backup-point.sh","format":1,"point":"20261230T145901Z","created_utc":"2026-12-30T15:00:00Z","environment":"production","build_id":"main-b509dbf155e5","schema_version":"66","retention_keep":2,"wordpress_root":"/home/user/secret/path","database":{"file":"database.sql.gz","sha256":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","bytes":1234},"files":{"file":"public_html.tar.gz","sha256":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","bytes":5678}}' ;;
      *) exit 1 ;;
    esac ;;
  size) printf '{"count":5,"bytes":900000}\n' ;;
  *)
    if [[ -n "${RCLONE_STUB_EXTRA_LOG:-}" ]]; then printf 'unexpected-rclone-command\n' >> "$RCLONE_STUB_EXTRA_LOG"; fi
    exit 99 ;;
esac
STUB
cat > "$backup_bin/crontab" <<'STUB'
#!/usr/bin/env bash
[[ "${1:-}" == '-l' ]] || exit 2
printf '%s\n' '# secret cron comment' \
  '7 3 * * * /bin/bash "$HOME/bin/dzn-backup-point.sh" >> "$HOME/backups/delnavazan-rollback-points/cron.log" 2>&1' \
  '23 * * * * /bin/bash "$HOME/bin/dzn-backup-point.sh" --database-only >> "$HOME/backups/delnavazan-rollback-points/database-cron.log" 2>&1' \
  '47 * * * * /bin/bash "$HOME/bin/dzn-backup-health.sh" >> "$HOME/backups/delnavazan-rollback-points/health.log" 2>&1' \
  '17 3 * * * /bin/bash "$HOME/bin/prune-production-backups.sh"' \
  'DZN_BACKUP_REMOTE=rclone-crypt:delnavazan-rollback-points' \
  'SECRET_TOKEN=secret-cron-value'
STUB
chmod 755 "$backup_bin/rclone" "$backup_bin/crontab"
{
  printf 'set -Eeuo pipefail\nHOME=%q\nroot=%q\n' "$backup_home" "$backup_root"
  sed -n '/^# BEGIN_BACKUP_PROBE$/,/^# END_BACKUP_PROBE$/p' "$script"
} > "$probe_dir/backup-probe.sh"
env HOME="$backup_home" root="$backup_root" PATH="$backup_bin:$PATH" \
  RCLONE_STUB_EXTRA_LOG="$probe_dir/rclone-extra-called" \
  bash "$probe_dir/backup-probe.sh" > "$probe_dir/backup-probe.txt"
[[ ! -e "$probe_dir/rclone-extra-called" ]] || fail 'backup probe invoked an rclone command outside the approved metadata-query allowlist'
for backup_secret in 'super-secret-token' 'secret-crypt-value' 'secret-client-id' \
  'secret-unrelated-directory' 'secret-extra.txt' 'secret-backup-file' 'secret-cron-value' \
  'secret-wp-cli-fail' 'secret-build-fail' 'secret-db-fail' 'secret-theme-fail' 'secret-offsite-fail' 'secret-workspace-fail' 'secret-root-fail' 'secret-root-config-fail' 'secret-other-fail' \
  'secret-token' '/home/user/secret/path' 'SECRET_TOKEN' 'secret-health-marker' 'secret-unrelated-db' 'secret-unrelated-cutover'; do
  if grep -Fq -- "$backup_secret" "$probe_dir/backup-probe.txt"; then
    fail "backup probe leaked secret/raw path/name: $backup_secret"
  fi
done
sed -n 's/^BACKUP_PROBE=//p' "$probe_dir/backup-probe.txt" > "$probe_dir/backup-probe.json"
[[ -s "$probe_dir/backup-probe.json" ]] || fail 'backup probe emitted no JSON evidence'
php -r '
  $d = json_decode((string) file_get_contents($argv[1]), true);
  if (!is_array($d)) { fwrite(STDERR, "backup probe JSON invalid\n"); exit(1); }
  $ok = static function ($condition, $message): void { if (!$condition) { fwrite(STDERR, $message . "\n"); exit(1); } };
  $ok(($d["read_only"] ?? false) === true, "backup probe must be read-only");
  $tooling = $d["canonical_tooling"] ?? array();
  $ok(($tooling["backup_script"]["present"] ?? false) === true && ($tooling["backup_script"]["mode_700"] ?? false) === true, "backup script metadata wrong");
  $ok(preg_match("/^[0-9a-f]{64}$/", (string) ($tooling["backup_script"]["sha256"] ?? "")) === 1, "backup script sha missing");
  $ok(($tooling["restore_script"]["present"] ?? false) === true && ($tooling["restore_script"]["mode_700"] ?? false) === true, "restore script metadata wrong");
  foreach (array("health_script", "cutover_script") as $scriptKey) {
    $ok(($tooling[$scriptKey]["present"] ?? false) === true && ($tooling[$scriptKey]["mode_700"] ?? false) === true, $scriptKey . " metadata wrong");
    $ok(preg_match("/^[0-9a-f]{64}$/", (string) ($tooling[$scriptKey]["sha256"] ?? "")) === 1, $scriptKey . " sha missing");
  }
  $cron = $d["cron"] ?? array();
  $ok(($cron["backup_point_line_count"] ?? 0) === 2 && ($cron["backup_point_full_line_count"] ?? 0) === 1 && ($cron["backup_point_db_line_count"] ?? 0) === 1 && ($cron["backup_health_line_count"] ?? 0) === 1, "backup cron counts wrong");
  $ok(($cron["backup_point_schedule_expected"] ?? false) === true && ($cron["backup_point_db_schedule_expected"] ?? false) === true && ($cron["backup_health_schedule_expected"] ?? false) === true, "backup cron schedules wrong");
  $ok(($cron["prune_production_backups_line_count"] ?? 0) === 1 && ($cron["backup_remote_env_line_count"] ?? 0) === 1 && ($cron["backup_remote_canonical_target_configured"] ?? false) === true, "cron remote evidence wrong");
  $dbRemote = $d["database_remote"] ?? array();
  $ok(($dbRemote["list_status"] ?? "") === "ok" && ($dbRemote["point_count"] ?? 0) === 3 && ($dbRemote["latest_point"] ?? "") === "20261231T060000Z" && ($dbRemote["latest_files_status"] ?? "") === "ok" && ($dbRemote["latest_files_ok"] ?? false) === true, "database remote inventory wrong");
  $cutRemote = $d["cutover_remote"] ?? array();
  $ok(($cutRemote["list_status"] ?? "") === "ok" && ($cutRemote["point_count"] ?? 0) === 2 && ($cutRemote["latest_point"] ?? "") === "20261231T060000Z-1234-0000000000000000000000000000000000000000" && ($cutRemote["latest_files_status"] ?? "") === "ok" && ($cutRemote["latest_files_ok"] ?? false) === true, "cutover remote inventory wrong");
  $healthLog = $d["health_log"] ?? array();
  $ok(($healthLog["present"] ?? false) === true && is_int($healthLog["bytes"] ?? null) && ($healthLog["bytes"] ?? 0) > 0, "health log metadata wrong");
  $summary = $healthLog["summary"] ?? array();
  $ok(($summary["parse_status"] ?? "") === "ok" && ($summary["status"] ?? "") === "ok" && ($summary["checked_at"] ?? "") === "2026-12-31T06:00:00Z" && ($summary["alerts"] ?? array("x")) === array(), "health log summary status wrong");
  $ok(($summary["full_remote_complete_count"] ?? -1) === 2 && ($summary["database_remote_complete_count"] ?? -1) === 3 && ($summary["full_remote_incomplete_count"] ?? -1) === 0 && ($summary["database_remote_incomplete_count"] ?? -1) === 1 && ($summary["quota_status"] ?? "") === "ok" && ($summary["quota_free_bytes"] ?? 0) === 11106127360, "health log summary counts wrong");
  $rclone = $d["rclone"] ?? array();
  $ok(($rclone["binary_available"] ?? false) === true && ($rclone["binary_on_path"] ?? false) === true && ($rclone["binary_in_home_bin"] ?? true) === false && ($rclone["version"] ?? "") === "v1.76.0", "rclone version/path evidence wrong");
  $ok(($rclone["config_present"] ?? false) === true && ($rclone["config_mode_600"] ?? false) === true, "rclone config evidence wrong");
  $config = $rclone["config_summary"] ?? array();
  $ok(($config["parse_status"] ?? "") === "parsed", "rclone config parse status wrong");
  $ok(($config["gdrive_remote_present"] ?? false) === true && ($config["gdrive_remote_type_drive"] ?? false) === true && ($config["gdrive_remote_custom_client_configured"] ?? false) === true && ($config["gdrive_remote_token_present"] ?? false) === true, "gdrive remote metadata wrong");
  $ok(($config["crypt_remote_present"] ?? false) === true && ($config["crypt_remote_type_crypt"] ?? false) === true && ($config["crypt_remote_filename_encryption_standard"] ?? false) === true && ($config["crypt_remote_directory_encryption"] ?? false) === true && ($config["crypt_remote_references_gdrive"] ?? false) === true, "crypt remote metadata wrong");
  $isNullKey = static function (array $array, string $key): bool { return array_key_exists($key, $array) && $array[$key] === null; };
  $ok(($d["remote_query_authority"] ?? "") === "administrator_approved_2026-12-31_metadata_queries_with_oauth_refresh", "remote query authority wrong");
  $ok(($rclone["quota_status"] ?? "") === "ok" && ($rclone["quota_total_bytes"] ?? 0) === 16106127360 && ($rclone["quota_used_bytes"] ?? 0) === 5000000000 && ($rclone["quota_free_bytes"] ?? 0) === 11106127360 && ($rclone["quota_trashed_bytes"] ?? -1) === 250000000 && ($rclone["quota_other_bytes"] ?? -1) === 100000000, "quota evidence wrong");
  $ok(($rclone["canonical_remote_list_status"] ?? "") === "ok" && ($rclone["canonical_remote_point_count"] ?? 0) === 2 && ($rclone["canonical_remote_latest_point"] ?? "") === "20261230T145901Z", "canonical remote inventory wrong");
  $ok(($rclone["canonical_remote_recent_points"] ?? array()) === array("20261229T030700Z", "20261230T145901Z"), "canonical recent list wrong");
  $ok(($rclone["canonical_remote_latest_files_status"] ?? "") === "ok", "canonical latest files status wrong");
  $listing = $rclone["canonical_remote_latest_listing"] ?? array();
  $ok(($listing["parse_status"] ?? "") === "ok" && ($listing["total_bytes"] ?? 0) === 7184, "canonical listing summary wrong");
  foreach (array("manifest.json", "database.sql.gz", "public_html.tar.gz", "database.sql.gz.sha256", "public_html.tar.gz.sha256") as $file) {
    $ok(($listing["files"][$file] ?? false) === true, "canonical latest file missing: " . $file);
  }
  $ok(($listing["file_bytes"]["manifest.json"] ?? 0) === 111 && ($listing["file_bytes"]["database.sql.gz"] ?? 0) === 1234 && ($listing["file_bytes"]["public_html.tar.gz"] ?? 0) === 5678, "canonical listing file sizes wrong");
  $remoteManifest = $rclone["canonical_remote_manifest"] ?? array();
  $ok(($remoteManifest["status"] ?? "") === "ok" && ($remoteManifest["point_matches_directory"] ?? false) === true && ($remoteManifest["build_id"] ?? "") === "main-b509dbf155e5" && ($remoteManifest["schema_version"] ?? "") === "66" && ($remoteManifest["database_bytes"] ?? 0) === 1234 && ($remoteManifest["files_bytes"] ?? 0) === 5678, "remote manifest allowlist wrong");
  $ok(($rclone["canonical_remote_size_status"] ?? "") === "ok" && ($rclone["canonical_remote_object_count"] ?? 0) === 5 && ($rclone["canonical_remote_bytes"] ?? 0) === 900000, "canonical remote size wrong");
  $local = $d["local_backup_points"] ?? array();
  $ok(($local["root_present"] ?? false) === true && ($local["root_mode_700"] ?? false) === true && ($local["points_dir_present"] ?? false) === true, "local root evidence wrong");
  $ok(($local["point_count"] ?? 0) === 1 && ($local["latest_point"] ?? "") === "20261230T145901Z" && ($local["recent_points"] ?? array()) === array("20261230T145901Z"), "local point inventory wrong");
  $manifest = $local["latest_manifest"] ?? array();
  $ok(($manifest["status"] ?? "") === "ok" && ($manifest["point"] ?? "") === "20261230T145901Z" && ($manifest["build_id"] ?? "") === "main-b509dbf155e5" && ($manifest["schema_version"] ?? "") === "66" && ($manifest["retention_keep"] ?? 0) === 2, "manifest allowlist wrong");
  $ok(($manifest["database_bytes"] ?? 0) === 1234 && ($manifest["files_bytes"] ?? 0) === 5678, "manifest sizes wrong");
  $presence = $manifest["files_present"] ?? array();
  $ok(count($presence) === 5 && !in_array(false, $presence, true), "manifest file presence wrong");
  $logs = array("backup_log" => $d["backup_log"] ?? array(), "cron_log" => $d["cron_log"] ?? array());
  $ok(($logs["backup_log"]["present"] ?? false) === true && ($logs["backup_log"]["offsite_skipped_count"] ?? 0) === 1 && ($logs["backup_log"]["last_offsite_status"] ?? "") === "skipped" && ($logs["backup_log"]["last_entry_timestamp"] ?? "") === "2026-12-30T15:00:00Z", "backup log evidence wrong");
  $ok(($logs["cron_log"]["present"] ?? false) === true && ($logs["cron_log"]["rollback_point_ok_count"] ?? 0) === 1 && ($logs["cron_log"]["offsite_skipped_count"] ?? 0) === 1 && ($logs["cron_log"]["fail_count"] ?? 0) === 12, "cron log evidence wrong");
  $categories = $logs["cron_log"]["fail_categories"] ?? array();
  $ok(($categories["wp_cli_or_tools_missing"] ?? 0) === 1 && ($categories["root_or_build_identity"] ?? -1) === 4 && ($categories["database_export"] ?? 0) === 1 && ($categories["file_archive_integrity"] ?? 0) === 1 && ($categories["offsite_copy_failure"] ?? 0) === 1 && ($categories["lock_or_workspace"] ?? 0) === 1 && ($categories["backup_root_config"] ?? -1) === 2 && ($categories["other"] ?? 0) === 1, "failure category classification wrong");
  $ok(array_sum($categories) === 12, "failure category sum wrong");
  $cutover = $d["production_cutover_backup"] ?? array();
  $ok(($cutover["directory_present"] ?? false) === true && ($cutover["complete_preflight_count"] ?? 0) === 1 && ($cutover["latest_complete_preflight"] ?? "") === "20261230T145901Z-1137900-b509dbf155e5", "cutover evidence wrong");
  $ok(($cutover["prune_script_present"] ?? false) === true && preg_match("/^[0-9a-f]{64}$/", (string) ($cutover["prune_script_sha256"] ?? "")) === 1 && ($cutover["prune_script_bytes"] ?? 0) > 0, "prune script metadata wrong");
  $ok(($cutover["prune_log_present"] ?? false) === true && ($cutover["prune_log_bytes"] ?? 0) > 0, "prune log metadata wrong");
  $soft = $d["softaculous_backups"] ?? array();
  $ok(($soft["directory_present"] ?? false) === true && ($soft["entry_count"] ?? 0) === 1, "softaculous evidence wrong");
  $upd = $d["updraftplus_local_directories"] ?? array();
  $ok(($upd["wp_content_updraft"]["present"] ?? false) === true && ($upd["wp_content_updraft"]["entry_count"] ?? 0) === 1, "updraft local dir evidence wrong");
  $ok(($upd["uploads_updraft"]["present"] ?? false) === true && ($upd["uploads_updraftplus"]["present"] ?? false) === true, "updraft upload dirs evidence wrong");
  $host = $d["host_storage"] ?? array();
  $ok(is_int($host["disk_available_bytes"] ?? null) && is_int($host["wordpress_tree_bytes"] ?? null) && is_int($host["backups_directory_bytes"] ?? null), "host storage evidence wrong");
' "$probe_dir/backup-probe.json" || fail 'backup probe behavioral assertions failed'

# Behavioral retry tests for the read-only diagnostic: only a pre-connect failure may retry
# once, a successful retry emits one clean payload, auth failures never retry, and final
# failures emit no partial payload.
mkdir -p "$probe_dir/ssh-bin"
cat > "$probe_dir/ssh-bin/ssh" <<'STUB'
#!/usr/bin/env bash
set -u
cat >/dev/null || true
log="${SSH_STUB_LOG:?}"
printf 'call\n' >> "$log"
printf '%s\n' "$*" >> "${log}.args"
mode="${SSH_STUB_MODE:-ok}"
count="$(wc -l < "$log" | tr -d ' ')"
if [[ "$mode" == 'connect-once' && "$count" == '1' ]]; then
  printf 'ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out\n' >&2
  exit 255
fi
if [[ "$mode" == 'connect-always' ]]; then
  printf 'ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out\n' >&2
  exit 255
fi
if [[ "$mode" == 'auth-fail' ]]; then
  printf 'Permission denied (publickey).\n' >&2
  exit 255
fi
if [[ "$mode" == 'partial-then-fail' ]]; then
  printf 'MAINTENANCE_MODE=inactive\n'
  printf 'ssh: connect to host cp119.hosting-cloud.net port 22: Connection reset by peer\n' >&2
  exit 255
fi
printf 'MAINTENANCE_MODE=inactive\nRELEASE_DIAGNOSTIC={}\n'
STUB
cat > "$probe_dir/ssh-bin/sleep" <<'STUB'
#!/usr/bin/env bash
exit 0
STUB
chmod 755 "$probe_dir/ssh-bin/ssh" "$probe_dir/ssh-bin/sleep"
diagnostic_test_sha="aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
run_diagnostic_stub(){
  local mode="$1" out_prefix="$2"
  : > "$probe_dir/ssh-$mode.log"
  local rc=0
  env PATH="$probe_dir/ssh-bin:$PATH" PRODUCTION_SSH_USER=stuboperator \
    SSH_STUB_LOG="$probe_dir/ssh-$mode.log" SSH_STUB_MODE="$mode" \
    bash "$script" "$diagnostic_test_sha" > "$out_prefix.out" 2> "$out_prefix.err" || rc=$?
  return "$rc"
}
if ! run_diagnostic_stub connect-once "$probe_dir/retry-once"; then
  fail "diagnostic did not recover from one pre-connect timeout: $(cat "$probe_dir/retry-once.err")"
fi
[[ "$(wc -l < "$probe_dir/ssh-connect-once.log" | tr -d ' ')" == '2' ]] || fail 'pre-connect retry must make exactly two SSH attempts'
[[ "$(grep -c '^RELEASE_DIAGNOSTIC={}$' "$probe_dir/retry-once.out")" == '1' ]] || fail 'retried diagnostic must emit exactly one payload'
grep -Fq 'retrying once' "$probe_dir/retry-once.err" || fail 'retried diagnostic must disclose the retry on stderr'

# Optional arguments must survive the SSH command boundary even when student_reference is empty.
for arg_case in 'operator' 'student' 'exposure'; do
  args_log="$probe_dir/ssh-args-$arg_case.log.args"
  : > "$args_log"
  if [[ "$arg_case" == 'operator' ]]; then
    arg_env=('DZN_DIAGNOSTIC_OPERATOR_USER_ID=77')
    expected_args='bash -s -- domains/delnavazan.com/public_html - 77 -'
  elif [[ "$arg_case" == 'student' ]]; then
    arg_env=('DZN_DIAGNOSTIC_STUDENT_REFERENCE=DZN-STU-000035')
    expected_args='bash -s -- domains/delnavazan.com/public_html DZN-STU-000035 - -'
  else
    arg_env=('DZN_DIAGNOSTIC_EXPOSURE_START_UTC=2027-01-01T00:00:00Z')
    expected_args='bash -s -- domains/delnavazan.com/public_html - - 2027-01-01T00:00:00Z'
  fi
  if ! env PATH="$probe_dir/ssh-bin:$PATH" PRODUCTION_SSH_USER=stuboperator \
    SSH_STUB_LOG="$probe_dir/ssh-args-$arg_case.log" SSH_STUB_MODE=ok \
    "${arg_env[@]}" bash "$script" "$diagnostic_test_sha" > "$probe_dir/args-$arg_case.out" 2> "$probe_dir/args-$arg_case.err"; then
    fail "diagnostic $arg_case-only dispatch failed: $(cat "$probe_dir/args-$arg_case.err")"
  fi
  grep -Fq -- "$expected_args" "$args_log" || fail "diagnostic $arg_case-only SSH arguments missing sentinel preservation: $(cat "$args_log")"
done
grep -Fq '[[ "$student_reference" == "-" ]] && student_reference=""' "$script" || fail 'remote diagnostic must translate the empty student-reference sentinel'
grep -Fq '[[ "$operator_user_id" == "-" ]] && operator_user_id=""' "$script" || fail 'remote diagnostic must translate the empty operator-user-id sentinel'
grep -Fq '[[ "$exposure_start_utc" == "-" ]] && exposure_start_utc=""' "$script" || fail 'remote diagnostic must translate the empty exposure-start sentinel'

if run_diagnostic_stub connect-always "$probe_dir/retry-always"; then
  fail 'diagnostic succeeded despite repeated pre-connect failures'
fi
[[ "$(wc -l < "$probe_dir/ssh-connect-always.log" | tr -d ' ')" == '2' ]] || fail 'persistent pre-connect failures must stop at exactly two attempts'
[[ ! -s "$probe_dir/retry-always.out" ]] || fail 'final diagnostic failure must not emit a partial payload'
grep -Fq 'failed after 2 attempt(s)' "$probe_dir/retry-always.err" || fail 'persistent failure must report the bounded attempt count'

if run_diagnostic_stub auth-fail "$probe_dir/auth-fail"; then
  fail 'diagnostic succeeded despite an SSH authentication failure'
fi
[[ "$(wc -l < "$probe_dir/ssh-auth-fail.log" | tr -d ' ')" == '1' ]] || fail 'authentication failures must not be retried'
grep -Fq 'Permission denied' "$probe_dir/auth-fail.err" || fail 'authentication failure detail must remain visible'

if run_diagnostic_stub partial-then-fail "$probe_dir/partial-then-fail"; then
  fail 'diagnostic succeeded despite a failed connection after partial output'
fi
[[ "$(wc -l < "$probe_dir/ssh-partial-then-fail.log" | tr -d ' ')" == '2' ]] || fail 'connection reset before completion may retry once'
[[ ! -s "$probe_dir/partial-then-fail.out" ]] || fail 'failed diagnostic attempt must not leak partial output'
invalid_ref_rc=0
PRODUCTION_SSH_USER=stuboperator DZN_DIAGNOSTIC_STUDENT_REFERENCE='DZN-STU-35;evil' \
  bash "$script" "$diagnostic_test_sha" > "$probe_dir/invalid-ref.out" 2> "$probe_dir/invalid-ref.err" || invalid_ref_rc=$?
[[ "$invalid_ref_rc" != '0' ]] || fail 'diagnostic accepted a malformed optional student reference'
[[ ! -s "$probe_dir/invalid-ref.out" ]] || fail 'malformed student reference must fail before any diagnostic output'
grep -Fq 'DZN_DIAGNOSTIC_STUDENT_REFERENCE' "$probe_dir/invalid-ref.err" || fail 'malformed student reference failure must name the validated environment variable'
invalid_operator_rc=0
PRODUCTION_SSH_USER=stuboperator DZN_DIAGNOSTIC_OPERATOR_USER_ID='7;evil' \
  bash "$script" "$diagnostic_test_sha" > "$probe_dir/invalid-operator.out" 2> "$probe_dir/invalid-operator.err" || invalid_operator_rc=$?
[[ "$invalid_operator_rc" != '0' ]] || fail 'diagnostic accepted a malformed optional operator user id'
[[ ! -s "$probe_dir/invalid-operator.out" ]] || fail 'malformed operator user id must fail before any diagnostic output'
grep -Fq 'DZN_DIAGNOSTIC_OPERATOR_USER_ID' "$probe_dir/invalid-operator.err" || fail 'malformed operator user id failure must name the validated environment variable'
zero_operator_rc=0
PRODUCTION_SSH_USER=stuboperator DZN_DIAGNOSTIC_OPERATOR_USER_ID='0' \
  bash "$script" "$diagnostic_test_sha" > "$probe_dir/zero-operator.out" 2> "$probe_dir/zero-operator.err" || zero_operator_rc=$?
[[ "$zero_operator_rc" != '0' ]] || fail 'diagnostic accepted zero as an operator user id'
[[ ! -s "$probe_dir/zero-operator.out" ]] || fail 'zero operator user id must fail before any diagnostic output'
invalid_exposure_rc=0
PRODUCTION_SSH_USER=stuboperator DZN_DIAGNOSTIC_EXPOSURE_START_UTC='2027-01-01T00:00:00Z;evil' \
  bash "$script" "$diagnostic_test_sha" > "$probe_dir/invalid-exposure.out" 2> "$probe_dir/invalid-exposure.err" || invalid_exposure_rc=$?
[[ "$invalid_exposure_rc" != '0' ]] || fail 'diagnostic accepted a malformed exposure start'
[[ ! -s "$probe_dir/invalid-exposure.out" ]] || fail 'malformed exposure start must fail before any diagnostic output'
grep -Fq 'DZN_DIAGNOSTIC_EXPOSURE_START_UTC' "$probe_dir/invalid-exposure.err" || fail 'malformed exposure start failure must name the validated environment variable'
space_exposure_rc=0
PRODUCTION_SSH_USER=stuboperator DZN_DIAGNOSTIC_EXPOSURE_START_UTC='2027-01-01 00:00:00' \
  bash "$script" "$diagnostic_test_sha" > "$probe_dir/space-exposure.out" 2> "$probe_dir/space-exposure.err" || space_exposure_rc=$?
[[ "$space_exposure_rc" != '0' ]] || fail 'diagnostic accepted a space-containing exposure start that cannot survive the SSH command boundary'
[[ ! -s "$probe_dir/space-exposure.out" ]] || fail 'space-containing exposure start must fail before any diagnostic output'
rm -rf "$probe_dir"
trap - EXIT
grep -Fq 'workflow_dispatch' "$workflow" || fail 'diagnostic workflow must be manual'
grep -Fq 'environment: production' "$workflow" || fail 'diagnostic workflow must use the production environment'
grep -Fq 'refs/heads/main' "$workflow" || fail 'diagnostic workflow must require main'
grep -Fq 'production-release-diagnostic.sh' "$workflow" || fail 'diagnostic workflow must run the script'
echo 'production release diagnostic contract: PASS'
