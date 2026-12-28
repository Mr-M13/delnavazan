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
for needle in 'operational_verification' 'finance_exception_verification' 'attendance_delivery_verification' 'direct_term_verification' 'student_payment_verification' 'open_exception_rows' 'candidate_missing_snapshot_lessons' 'completed_lessons_missing_snapshot' 'past_ended_authorised_without_case' 'settled_cases_with_completion_snapshot_payability' 'promotion_redemptions' 'payment_execution_commands' 'direct_term_activation_jobs'; do
  grep -Fq "'$needle'" "$payload" || fail "diagnostic payload missing operational verification field $needle"
done
grep -Fq 'student_reference:' "$workflow" || fail 'diagnostic workflow must expose optional student_reference input'
grep -Fq 'DZN_DIAGNOSTIC_STUDENT_REFERENCE' "$workflow" || fail 'diagnostic workflow must pass the optional student reference through the validated environment variable'
grep -Fq 'DZN_DIAGNOSTIC_STUDENT_REFERENCE' "$script" || fail 'diagnostic script must validate/pass the optional student reference environment variable'
grep -Fq 'DZN_DIAGNOSTIC_STUDENT_REFERENCE' "$payload" || fail 'diagnostic payload must read the optional student reference environment variable'
grep -Fq '^DZN-STU-[0-9]{6}$' "$script" || fail 'diagnostic script must strictly validate the optional student reference format'
for forbidden in 'option update' 'option delete' 'db query' 'cron event run' 'cache flush' 'plugin activate' 'plugin deactivate' 'theme activate' 'post delete' 'user create' 'maintenance-mode activate' 'maintenance-mode deactivate' 'wp_insert' 'wp_update' 'wp_delete' 'wp_schedule_event' 'wp_clear_scheduled_hook' 'wp_unschedule_event' 'ensureForLesson' 'ensureForBooking' 'retryClassroom' 'approveCoHostException' 'wp_remote_' 'wp_salt(' 'has_action(' '->verified(' '->sendReady(' '->webhookReady(' '->open(' '_get_cron_array(' '->health('; do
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
for runtime_case in 'hardening_fixture' 'snapshot_after_salt_delete' 'hide_plugin_root' 'user_lookup_failed' 'reconciliation_command_states' 'malformed schema' 'legacy_versionless' 'booking_recovery' 'release_diagnostic_cron_secret_marker' 'prepare_prior_plugin' 'use_prior_plugin' 'restore_candidate_plugin' 'legacyInconsistentWithOrganizerHealth' 'malformed_cron_fixture' 'third_party_cron_fixture' 'third_party_custom_interval' 'release_diagnostic_unknown_recurrence_marker' 'booking_recovery_isolated_read_unavailable' 'student_verification_fixture' 'DZN-STU-000035'; do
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
rm -rf "$probe_dir"
trap - EXIT
grep -Fq 'workflow_dispatch' "$workflow" || fail 'diagnostic workflow must be manual'
grep -Fq 'environment: production' "$workflow" || fail 'diagnostic workflow must use the production environment'
grep -Fq 'refs/heads/main' "$workflow" || fail 'diagnostic workflow must require main'
grep -Fq 'production-release-diagnostic.sh' "$workflow" || fail 'diagnostic workflow must run the script'
echo 'production release diagnostic contract: PASS'
