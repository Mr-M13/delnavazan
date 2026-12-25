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
grep -Fq 'base64' "$script" || fail 'diagnostic payload transport missing'
grep -Fq 'eval(base64_decode' "$script" || fail 'diagnostic payload evaluation missing'
grep -Fq 'wp --path="$root" --skip-themes eval' "$script" || fail 'diagnostic must use WP-CLI eval'
grep -Fq 'RUNTIME_PROBE=' "$script" || fail 'diagnostic must emit sanitized runtime probe evidence'
grep -Fq 'cli_php_version' "$script" || fail 'runtime probe missing CLI PHP version'
grep -Fq 'cron_wp_cli_lines' "$script" || fail 'runtime probe missing cron worker evidence'
if grep -Fq 'crontab -r' "$script" "$payload"; then fail 'runtime probe must never modify crontab'; fi
if grep -Fq 'ps -eo comm=' "$script" && grep -Fq 'ps -eo args=' "$script"; then fail 'runtime probe must use process names only, never raw arguments'; fi
for needle in 'schema' 'build' 'plugin_active' 'completed_052' 'activation_jobs' 'failed_jobs' 'latest_jobs' 'preparation_states' 'attendance_cases' 'payability' 'instalment_policy' 'stripe' 'cron_hooks' 'admin_lesson_screen' 'replacement_actor' 'reschedule_actor' 'calendar_actor' 'projection_worker_ready' 'google_oauth_configured' 'replacement_workflow' 'proposals_by_kind_state' 'recent_calendar_projections' 'join_reference_present' 'portal_join_ready' 'recent_meeting_projections' 'recent_calendar_jobs' 'failed_calendar_detail' 'dzn_lesson_reschedule_dispatch' 'dzn_google_calendar_projection_dispatch' 'meet_operational' 'DZN_MEET_CLASSROOM_ENABLED' 'DZN_MEET_AUTO_RECONCILE' 'classroom_enabled' 'auto_reconcile' 'worker' 'hook_registered' 'occurrences' 'recurrence' 'next_run_utc' 'cron_disabled' 'health' 'organizer_oauth' 'code_probe' 'upcoming_probe' 'configured_actionable' 'disabled_guard_current' 'credential_expiration' 'identity_state' 'credential_state' 'recording_configuration' 'active_classrooms_by_recording_state' 'upcoming_window' 'upcoming_breakdown' 'upcoming_reference_probe' 'recent_events' 'provider_control_verified' 'lessons' 'booking_confirmation' 'booking_recovery' 'classroom_exists' 'classroom_state' 'cohost_state' 'active_schedule_version_match' 'reference_present' 'join_ready' 'failure_code' 'attempt_count' 'dzn_google_meet_classroom_worker' 'notification_operational' 'rule_engine' 'cutover_option_present' 'cutover_map' 'cutover_enabled_count' 'cutover_enabled_events' 'rule_definition_states' 'rule_version_states' 'rule_event_states' 'rule_events_pending_older_15m' 'rule_events_pending_older_60m' 'rule_delivery_states' 'rule_deliveries_due' 'rule_deliveries_overdue_15m' 'rule_deliveries_retry_due' 'rule_deliveries_retry_next_hour' 'rule_suppressed_deliveries' 'rule_attempt_outcomes' 'rule_log_codes_24h' 'canonical_queue' 'notification_states' 'notification_pending_older_15m' 'notification_pending_older_60m' 'outbox_by_status' 'outbox_pending_older_15m' 'outbox_pending_older_60m' 'attempt_outcomes' 'attempts_leased_older_15m' 'attempt_expired_leases' 'deliveries' 'deliveries_unapplied' 'deliveries_observed_24h' 'suppression_states' 'suppressed_notifications' 'provider_message_states' 'provider_webhook_outcomes' 'provider_webhook_replays' 'worker_health' 'schedule_status' 'overdue' 'health_attention' 'provider_readiness' 'whatsapp_send_ready' 'whatsapp_webhook_ready' 'sms_ir_verified' 'notification_runtime_configured' 'runtime_compatibility' 'wp_cli_php_version' 'wp_cli_sapi' 'wp_cron_disabled' 'htaccess_present_and_readable' 'htaccess_php_handler_tokens' 'web_php_version_status' 'worker_runtime_status'; do
  grep -Fq "'$needle'" "$payload" || fail "diagnostic payload missing $needle"
done
for forbidden in 'option update' 'option delete' 'db query' 'cron event run' 'cache flush' 'plugin activate' 'plugin deactivate' 'theme activate' 'post delete' 'user create' 'maintenance-mode activate' 'maintenance-mode deactivate' 'wp_insert' 'wp_update' 'wp_delete' 'wp_schedule_event' 'wp_clear_scheduled_hook' 'wp_unschedule_event' 'ensureForLesson' 'ensureForBooking' 'retryClassroom' 'approveCoHostException' 'wp_remote_'; do
  if grep -Fq "$forbidden" "$script" "$payload"; then fail "diagnostic must remain read-only: $forbidden"; fi
done
php "$root/deployment/qa/production-release-diagnostic-unit.php" || fail 'diagnostic output unit failed'
grep -Fq 'workflow_dispatch' "$workflow" || fail 'diagnostic workflow must be manual'
grep -Fq 'environment: production' "$workflow" || fail 'diagnostic workflow must use the production environment'
grep -Fq 'refs/heads/main' "$workflow" || fail 'diagnostic workflow must require main'
grep -Fq 'production-release-diagnostic.sh' "$workflow" || fail 'diagnostic workflow must run the script'
echo 'production release diagnostic contract: PASS'
