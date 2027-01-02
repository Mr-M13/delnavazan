#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for the read-only production release diagnostic.
# Synthetic local data only; no provider, production or external contact.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"

helper="$DZN_PLUGIN_SOURCE/platform/tests/production-release-diagnostic-runtime.php"
payload="$DZN_PLUGIN_SOURCE/deployment/qa/production-release-diagnostic.php"
[[ -f "$helper" && -f "$payload" ]] || { echo 'Release diagnostic runtime sources are missing.' >&2; exit 1; }
state_dir="$DZN_RUNTIME_STATE_DIR/release-diagnostic"
mkdir -p "$state_dir"
# Match the production runner: remove core WP-Cron hooks for this process before load so a
# versionless legacy cron option is never upgraded by WordPress bootstrap/shutdown.
cron_guard="--exec=WP_CLI::add_wp_hook('pre_get_scheduled_event', static function (\$pre) { return \$pre !== null ? \$pre : (object) array('hook' => 'dzn_diagnostic_suppressed', 'timestamp' => PHP_INT_MAX, 'schedule' => false, 'args' => array()); }, 10, 1); WP_CLI::add_wp_hook('pre_get_ready_cron_jobs', static function (\$pre) { return \$pre !== null ? \$pre : array(); }, 10, 1); WP_CLI::add_wp_hook('muplugins_loaded', static function () { foreach (array('wp_cron', 'wp_schedule_update_checks', 'wp_schedule_delete_old_privacy_export_files', 'wp_schedule_personal_data_cleanup_requests') as \$callback) { remove_action('init', \$callback); } remove_action('shutdown', '_wp_cron'); });"

helper_run() {
  local mode="$1" output="$2" review_table="${3:-}"
  if [[ -n "$review_table" ]]; then
    dzn_wp_env DZN_RELEASE_DIAGNOSTIC_RUNTIME="$mode" DZN_RELEASE_DIAGNOSTIC_REVIEW_TABLE="$review_table" -- --skip-plugins --skip-themes "$cron_guard" eval-file "$helper" > "$output"
  else
    dzn_wp_env DZN_RELEASE_DIAGNOSTIC_RUNTIME="$mode" -- --skip-plugins --skip-themes "$cron_guard" eval-file "$helper" > "$output"
  fi
}

warmup() {
  dzn_wp_env -- --skip-plugins --skip-themes "$cron_guard" eval 'echo "warmup\n";' >/dev/null
}

code="$(tail -n +2 "$payload" | base64 | tr -d '\n')"
[[ -n "$code" ]] || { echo 'Release diagnostic payload is empty.' >&2; exit 1; }

run_diagnostic() {
  local label="$1" student_reference="${2:-}" operator_user_id="${3:-}" exposure_start_utc="${4:-}"
  local out="$state_dir/$label.json"
  local err="$state_dir/$label.err"
  local chunk_size=48000
  local code_count=$(( (${#code} + chunk_size - 1) / chunk_size ))
  local idx=1 offset=0
  local -a diag_env=()
  while (( offset < ${#code} )); do
    diag_env+=("DZN_DIAGNOSTIC_CODE_${idx}=${code:offset:chunk_size}")
    offset=$((offset + chunk_size))
    idx=$((idx + 1))
  done
  diag_env+=("DZN_DIAGNOSTIC_CODE_COUNT=$code_count")
  if [[ -n "$student_reference" ]]; then
    diag_env+=("DZN_DIAGNOSTIC_STUDENT_REFERENCE=$student_reference")
  fi
  if [[ -n "$operator_user_id" ]]; then
    diag_env+=("DZN_DIAGNOSTIC_OPERATOR_USER_ID=$operator_user_id")
  fi
  if [[ -n "$exposure_start_utc" ]]; then
    diag_env+=("DZN_DIAGNOSTIC_EXPOSURE_START_UTC=$exposure_start_utc")
  fi
  if ! dzn_wp_env "${diag_env[@]}" -- --skip-plugins --skip-themes "$cron_guard" eval 'eval(base64_decode(implode("", array_map(static fn($i) => getenv("DZN_DIAGNOSTIC_CODE_" . $i), range(1, (int) getenv("DZN_DIAGNOSTIC_CODE_COUNT"))))));' >"$out" 2>"$err"; then
    cat "$out" "$err" >&2
    echo "Release diagnostic $label failed." >&2
    exit 1
  fi
  if [[ -s "$err" ]]; then
    cat "$err" >&2
    echo "Release diagnostic $label wrote stderr." >&2
    exit 1
  fi
  if grep -Eiq 'WordPress database error|database error|Table .*doesn.t exist|SELECT ' "$out" "$err"; then
    cat "$out" "$err" >&2
    echo "Release diagnostic $label emitted raw database error text." >&2
    exit 1
  fi
  python3 - "$out" "$label" <<'PY'
import json, sys
raw = open(sys.argv[1], encoding='utf-8').read()
try:
    data = json.loads(raw)
except Exception as exc:
    raise SystemExit(f'{sys.argv[2]}: diagnostic output is not single JSON: {exc}: {raw[:400]}')
if not isinstance(data, dict):
    raise SystemExit(f'{sys.argv[2]}: diagnostic output must be a JSON object')
PY
}

assert_snapshot_equal() {
  local before="$1" after="$2" label="$3"
  python3 - "$before" "$after" "$label" <<'PY'
import json, sys
before = json.load(open(sys.argv[1], encoding='utf-8'))
after = json.load(open(sys.argv[2], encoding='utf-8'))
if before != after:
    changed = sorted(k for k in set(before) | set(after) if before.get(k) != after.get(k))
    raise SystemExit(f'{sys.argv[3]}: diagnostic changed database state: {changed}')
PY
}

run_scenario() {
  local label="$1"
  local before="$state_dir/$label.before.json"
  local after="$state_dir/$label.after.json"
  warmup
  helper_run snapshot "$before"
  run_diagnostic "$label"
  helper_run snapshot "$after"
  assert_snapshot_equal "$before" "$after" "$label"
}

helper_run setup "$state_dir/setup.json"
run_scenario stale_unconfigured
helper_run provision_actors "$state_dir/provision-actors.json"
run_scenario actors_configured
helper_run tamper_settlement_actor "$state_dir/tamper-settlement-actor.json"
run_scenario actors_invalid

# Hardening fixture: malformed schema, deferred command, failed WordPress role lookup,
# valid-shaped encrypted settings and active Meet reference with fallback salts removed
# immediately before the diagnostic snapshot.
warmup
helper_run hardening_fixture "$state_dir/hardening-fixture.json"
helper_run snapshot_after_salt_delete "$state_dir/hardening.before.json"
run_diagnostic hardening
helper_run snapshot "$state_dir/hardening.after.json"
assert_snapshot_equal "$state_dir/hardening.before.json" "$state_dir/hardening.after.json" hardening

# Prior-plugin compatibility: swap to a plugin copy without the isolated booking method.
helper_run prepare_prior_plugin "$state_dir/prepare-prior-plugin.json"
helper_run use_prior_plugin "$state_dir/use-prior-plugin.json"
helper_run snapshot "$state_dir/prior_plugin.before.json"
run_diagnostic prior_plugin
helper_run snapshot "$state_dir/prior_plugin.after.json"
assert_snapshot_equal "$state_dir/prior_plugin.before.json" "$state_dir/prior_plugin.after.json" prior_plugin
helper_run restore_candidate_plugin "$state_dir/restore-candidate-plugin.json"

# Valid third-party hooks and custom recurrences must remain structurally readable and must
# never force a fail-closed malformed status or leak their raw names; genuine malformed data
# below must still fail closed with sanitized category counts.
helper_run third_party_cron_fixture "$state_dir/third-party-cron-fixture.json"
helper_run snapshot "$state_dir/third_party_cron.before.json"
run_diagnostic third_party_cron
helper_run snapshot "$state_dir/third_party_cron.after.json"
assert_snapshot_equal "$state_dir/third_party_cron.before.json" "$state_dir/third_party_cron.after.json" third_party_cron

helper_run malformed_cron_fixture "$state_dir/malformed-cron-fixture.json"
helper_run snapshot "$state_dir/malformed_cron.before.json"
run_diagnostic malformed_cron
helper_run snapshot "$state_dir/malformed_cron.after.json"
assert_snapshot_equal "$state_dir/malformed_cron.before.json" "$state_dir/malformed_cron.after.json" malformed_cron

# Synthetic UpdraftPlus options/history fixture: proves sanitized read-only backup audit output
# on real WordPress options and confirms the diagnostic leaves the stored settings unchanged.
helper_run backup_recovery_fixture "$state_dir/backup-recovery-fixture.json"
helper_run snapshot "$state_dir/backup-recovery.before.json"
run_diagnostic backup_recovery
helper_run snapshot "$state_dir/backup-recovery.after.json"
assert_snapshot_equal "$state_dir/backup-recovery.before.json" "$state_dir/backup-recovery.after.json" backup_recovery

# Synthetic emergency-suspension fixture: proves the read-only diagnostic reports the
# activated suspension, audit event, wait-list preservation and protection surfaces without writing.
helper_run bcp_fixture "$state_dir/bcp-fixture.json"
helper_run snapshot "$state_dir/bcp_suspension.before.json"
run_diagnostic bcp_suspension "" "" "2027-01-01T00:00:00Z"
helper_run snapshot "$state_dir/bcp_suspension.after.json"
assert_snapshot_equal "$state_dir/bcp_suspension.before.json" "$state_dir/bcp_suspension.after.json" bcp_suspension
helper_run bcp_cleanup "$state_dir/bcp-cleanup.json"

# Optional student payment/entitlement verification fixture. Runs before break_reads so every
# new SELECT shape is parsed/executed against the real disposable schema and the snapshot proof
# confirms the diagnostic performs no writes.
helper_run student_verification_fixture "$state_dir/student-verification-fixture.json"
helper_run snapshot "$state_dir/student_verification.before.json"
run_diagnostic student_verification DZN-STU-000035
helper_run snapshot "$state_dir/student_verification.after.json"
assert_snapshot_equal "$state_dir/student_verification.before.json" "$state_dir/student_verification.after.json" student_verification

# Synthetic finance recovery exception + operator authority fixture: proves the enriched
# exception context/rate evidence and sanitized finance-operator audit execute read-only on
# real WordPress users and MariaDB rows, without exposing names, logins or email addresses.
helper_run finance_recovery_fixture "$state_dir/finance-recovery-fixture.json"
finance_operator_user_id="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["operator_user_id"])' "$state_dir/finance-recovery-fixture.json")"
helper_run snapshot "$state_dir/finance_recovery.before.json"
run_diagnostic finance_recovery "" "$finance_operator_user_id"
helper_run snapshot "$state_dir/finance_recovery.after.json"
assert_snapshot_equal "$state_dir/finance_recovery.before.json" "$state_dir/finance_recovery.after.json" finance_recovery

# Synthetic teacher-availability rule shapes and synthetic canonical attendance cases: proves
# sanitized aggregate-only diagnostic fields (no identifiers/values/names) and zero writes.
helper_run review_case_fixture "$state_dir/review-case-fixture.json"
helper_run availability_fixture "$state_dir/availability-fixture.json"
helper_run snapshot "$state_dir/availability.before.json"
run_diagnostic availability_rule_fixture
helper_run snapshot "$state_dir/availability.after.json"
assert_snapshot_equal "$state_dir/availability.before.json" "$state_dir/availability.after.json" availability_rule_fixture

# Independently fail each dependent attendance review read while the case rows and
# other tables remain readable: the diagnostic must report degraded, still expose
# only sanitized unavailable rows and leave the database byte-identical.
for review_table in canonical_attendance_evidence canonical_attendance_decisions canonical_attendance_case_anomalies; do
  review_label="review_dependency_${review_table#canonical_attendance_}"
  helper_run hide_review_table "$state_dir/$review_label.hide.json" "$review_table"
  run_scenario "$review_label"
  helper_run restore_review_table "$state_dir/$review_label.restore.json" "$review_table"
done

helper_run break_reads "$state_dir/break-reads.json"
run_scenario failed_reads

# Missing plugin root must still report hook observability unavailable.
warmup
helper_run hide_plugin_root "$state_dir/hide-plugin-root.json"
helper_run snapshot "$state_dir/missing_plugin_root.before.json"
run_diagnostic missing_plugin_root
helper_run snapshot "$state_dir/missing_plugin_root.after.json"
assert_snapshot_equal "$state_dir/missing_plugin_root.before.json" "$state_dir/missing_plugin_root.after.json" missing_plugin_root

python3 - "$state_dir" <<'PY'
import base64, json, os, sys
base = sys.argv[1]

def load(label):
    with open(os.path.join(base, label + '.json'), encoding='utf-8') as fh:
        return json.load(fh)

def check(ok, message):
    if not ok:
        raise SystemExit('Release diagnostic runtime assertion failed: ' + message)

def isolated_checks(data, label, expected_schema='58', expected_plugin_root=True):
    if expected_schema is None:
        check('schema' in data and data.get('schema') is None, label + ': malformed schema must be null')
        check(data.get('schema_status') == 'invalid', label + ': malformed schema status must be invalid')
    else:
        check(data.get('schema') == expected_schema, label + ': schema option must remain stale 58')
        check(data.get('schema_status') == 'valid', label + ': schema option status must be valid')
    bootstrap = data.get('isolated_bootstrap') or {}
    check(bootstrap.get('read_only') is True, label + ': isolated bootstrap must be read-only')
    if expected_plugin_root:
        check(bootstrap.get('plugin_root_found') is True, label + ': plugin root must be found')
        check(bootstrap.get('plugin_bootstrap_file_read') is True, label + ': bootstrap header must be read')
    else:
        check(bootstrap.get('plugin_root_found') is False, label + ': plugin root must be absent')
        check(bootstrap.get('plugin_bootstrap_file_read') is False, label + ': bootstrap header must not be read')
    check(bootstrap.get('plugin_bootstrap_executed') is False, label + ': plugin bootstrap must not execute')
    check(bootstrap.get('runtime_hooks_observed') is False, label + ': runtime hooks must be unavailable')
    check(bootstrap.get('runtime_hooks_status') == 'unavailable_isolated_bootstrap', label + ': isolated bootstrap status')
    check(bootstrap.get('wp_cron_execution_suppressed') is True, label + ': WP-Cron execution suppression must be declared')
    check(data.get('plugin_active') is True, label + ': active_plugins option must remain visible')
    meet = data.get('meet_operational') or {}
    check(meet.get('worker', {}).get('hook_registered') is None, label + ': meet hook must be null')
    check(meet.get('worker', {}).get('hook_registration_status') == 'unavailable_isolated_bootstrap', label + ': meet hook status')
    notification = data.get('notification_operational') or {}
    for key in ('dispatch', 'rule_dispatch'):
        worker = notification.get('worker_health', {}).get(key) or {}
        check(worker.get('hook_registered') is None, label + ': notification ' + key + ' hook must be null')
        check(worker.get('hook_registration_status') == 'unavailable_isolated_bootstrap', label + ': notification ' + key + ' hook status')
    readiness = notification.get('provider_readiness') or {}
    check(readiness.get('status') == 'partial_isolated_bootstrap', label + ': provider readiness status')
    check('notification_runtime_configured' in readiness and readiness.get('notification_runtime_configured') is None, label + ': notification runtime must be null')
    check(readiness.get('notification_runtime_status') == 'unavailable_isolated_bootstrap', label + ': notification runtime status')

stale = load('stale_unconfigured')
isolated_checks(stale, 'stale_unconfigured')
stale_emergency = stale.get('emergency_continuity') or {}
check(stale_emergency.get('read_only') is True and stale_emergency.get('active') is False and stale_emergency.get('corrupt') is False and stale_emergency.get('suspension') is None, 'stale_unconfigured: absent suspension must report inactive, not corrupt')
check((stale_emergency.get('pre_activation_reconciliation') or {}).get('window_status') == 'suspension_not_active', 'stale_unconfigured: reconciliation status')

bcp_diag = load('bcp_suspension')
bcp_fixture = load('bcp-fixture')
bcp_emergency = bcp_diag.get('emergency_continuity') or {}
check(bcp_emergency.get('read_only') is True and bcp_emergency.get('active') is True and bcp_emergency.get('intake_paused') is True and bcp_emergency.get('deadlines_deferred') is True and bcp_emergency.get('notifications_paused') is True, 'bcp_suspension: active suspension booleans wrong')
check((bcp_emergency.get('suspension') or {}).get('id') == 'BCP-20270102T120000Z-abcdef12' and (bcp_emergency.get('suspension') or {}).get('started_at_utc') == bcp_fixture.get('activation_started_at_utc'), 'bcp_suspension: activation timestamp/identity wrong')
check((bcp_emergency.get('audit') or {}).get('read_status') == 'ok' and len((bcp_emergency.get('audit') or {}).get('events') or []) >= 1, 'bcp_suspension: audit event missing')
for protection_key in ('canonical_lessons', 'legacy_lessons', 'intro_confirmations'):
    check(((bcp_emergency.get('upcoming_protection') or {}).get(protection_key) or {}).get('read_status') == 'ok', 'bcp_suspension: protection read status wrong: ' + protection_key)
check((bcp_emergency.get('waiting_list') or {}).get('read_status') == 'ok', 'bcp_suspension: waiting-list read status wrong')
guards = bcp_emergency.get('automation_guards') or {}
check(guards.get('checked') is True and guards.get('all_guard_markers_present') is True and int(guards.get('files_checked') or 0) >= 10, 'bcp_suspension: deployed automation guard probes missing')
reconciliation = bcp_emergency.get('pre_activation_reconciliation') or {}
check(reconciliation.get('window_status') == 'ready' and reconciliation.get('exposure_start_utc') == bcp_fixture.get('exposure_start_utc') and reconciliation.get('activation_started_at_utc') == bcp_fixture.get('activation_started_at_utc'), 'bcp_suspension: reconciliation window wrong')
for fact_key, fact in (reconciliation.get('facts') or {}).items():
    check(fact.get('read_status') == 'ok', 'bcp_suspension: reconciliation fact read status wrong: ' + fact_key)
intro_fact = (reconciliation.get('facts') or {}).get('intro_outcomes') or {}
intro_items = intro_fact.get('items') or []
check(intro_fact.get('total') == 2 and intro_fact.get('automatic_total') == 1 and len(intro_items) == 2, 'bcp_suspension: intro outcome reconciliation counts wrong')
intro_by_source = {row.get('source'): row for row in intro_items}
check(intro_by_source.get('automatic_completion', {}).get('recommended_safe_action') == 'review_and_reorganize_intro_without_second_payment', 'bcp_suspension: automatic completion action wrong')
check(intro_by_source.get('teacher_portal', {}).get('recommended_safe_action') == 'reassess_attendance_under_canonical_authority', 'bcp_suspension: manual intro outcome action wrong')
migration = stale.get('migration_readiness') or {}
check(migration.get('schema_option') == '58', 'stale_unconfigured: schema_option')
check(migration.get('completed_marker_count') == 1, 'stale_unconfigured: marker count')
check(migration.get('completed_093_teacher_principal_role_backfill') is False, 'stale_unconfigured: 093 marker false')
check(migration.get('migration_lock_present') is True, 'stale_unconfigured: empty lock row must report present')
check(migration.get('read_status') == {'role_backfill': 'ok', 'projection': 'ok', 'migration_lock_option': 'ok'}, 'stale_unconfigured: migration read status')
financial = stale.get('financial_operational') or {}
check(financial.get('reconciliation_cursor_option_present') is True, 'stale_unconfigured: empty cursor row must report present')
check(financial.get('reconciliation_cursor_value_valid') is True, 'stale_unconfigured: empty cursor array must be valid')
check(financial.get('reconciliation_cursor_keys') == [], 'stale_unconfigured: empty cursor keys')
check(financial.get('read_status', {}).get('reconciliation_cursor_option') == 'ok', 'stale_unconfigured: cursor read status')
check(financial.get('read_status', {}).get('evidence') == 'ok', 'stale_unconfigured: evidence read status')
actors = (stale.get('meet_operational') or {}).get('attendance_actors') or {}
check(actors.get('provider_evidence_configured') is False, 'stale_unconfigured: provider actor must be unconfigured')
check(actors.get('settlement_configured') is False, 'stale_unconfigured: settlement actor must be unconfigured')
check(actors.get('actor_probe_status') == 'observed_structural_check', 'stale_unconfigured: actor probe status')
check(actors.get('pending_settlements_read') == 'ok' and isinstance(actors.get('pending_settlements_count'), int), 'stale_unconfigured: pending settlements read')

configured = load('actors_configured')
isolated_checks(configured, 'actors_configured')
actors = (configured.get('meet_operational') or {}).get('attendance_actors') or {}
check(actors.get('provider_evidence_configured') is True, 'actors_configured: provider actor must be configured')
check(actors.get('settlement_configured') is True, 'actors_configured: settlement actor must be configured')
check(actors.get('pending_settlements_read') == 'ok', 'actors_configured: pending settlements read')

invalid = load('actors_invalid')
isolated_checks(invalid, 'actors_invalid')
actors = (invalid.get('meet_operational') or {}).get('attendance_actors') or {}
check(actors.get('provider_evidence_configured') is True, 'actors_invalid: provider actor stays configured')
check(actors.get('settlement_configured') is False, 'actors_invalid: tampered settlement actor must fail closed')

hardening = load('hardening')
isolated_checks(hardening, 'hardening', expected_schema=None)
hardening_raw = open(os.path.join(base, 'hardening.json'), encoding='utf-8').read()
for forbidden_text in (
    '66-malformed', '<script>', 'v1:', 'runtime-google-client-identifier', 'runtime-sms-sender',
    'runtime-whatsapp-phone', 'runtime-teacher-email', 'organizer@example.invalid',
    'runtime-synthetic-calendar', 'release_diagnostic_cron_secret_marker', 'should_not_emit',
    base64.b64encode(b'n' * 24).decode(), base64.b64encode(b'c' * 64).decode(),
):
    check(forbidden_text not in hardening_raw, 'hardening: raw secret/malformed/schema text leaked: ' + forbidden_text[:24])
check(hardening.get('cron_read_status') == 'legacy_versionless' and hardening.get('cron_hooks') == [], 'hardening: legacy cron must not be upgraded or parsed as supported')
migration = hardening.get('migration_readiness') or {}
check(migration.get('schema_option') is None and migration.get('schema_option_status') == 'invalid', 'hardening: migration schema invalid')
check(migration.get('teacher_principal_role_backfill_expected_count') == 1, 'hardening: role expected count')
check(migration.get('teacher_principal_role_backfill_missing_role_count') is None, 'hardening: role missing count must be null')
check(migration.get('read_status', {}).get('role_backfill') == 'user_lookup_failed', 'hardening: role lookup status')
check(migration.get('read_status', {}).get('projection') == 'ok', 'hardening: projection read status')
check(migration.get('migration_lock_present') is True, 'hardening: empty lock row remains present')
financial = hardening.get('financial_operational') or {}
command_map = {}
for row in financial.get('reconciliation_command_states') or []:
    command_map[(row.get('operation') or '') + '|' + (row.get('result_state') or '')] = row.get('total')
check(command_map.get('reconcile_financial_evidence|deferred') == 1, 'hardening: deferred command must stay canonical')
check('reconcile_financial_evidence|other' not in command_map, 'hardening: deferred command must not be other')
check(financial.get('read_status', {}).get('reconciliation_commands') == 'ok', 'hardening: command read status')
notification = hardening.get('notification_operational') or {}
readiness = notification.get('provider_readiness') or {}
check(readiness.get('status') == 'partial_isolated_bootstrap', 'hardening: readiness status')
check(readiness.get('credential_read_status') == 'unavailable_isolated_bootstrap', 'hardening: credential read status')
for field in ('whatsapp_send_ready', 'whatsapp_webhook_ready', 'sms_ir_verified', 'notification_runtime_configured'):
    check(field in readiness and readiness.get(field) is None, 'hardening: decrypt-dependent readiness must be null: ' + field)
presence = readiness.get('configuration_presence') or {}
for field in (
    'integration_settings_option_present', 'sms_ir_credential_present', 'sms_ir_sender_present',
    'sms_ir_test_success_recorded', 'whatsapp_phone_identifier_present', 'whatsapp_credential_present',
    'whatsapp_signing_credential_present', 'whatsapp_webhook_verification_present',
    'google_application_identifier_present', 'google_application_credential_present',
):
    check(presence.get(field) is True, 'hardening: presence-only read false: ' + field)
meet = hardening.get('meet_operational') or {}
worker = meet.get('worker') or {}
check(worker.get('schedule_read_status') == 'legacy_versionless' and 'scheduled' in worker and worker.get('scheduled') is None and 'occurrences' in worker and worker.get('occurrences') is None and worker.get('recurrence') is None and worker.get('next_run_utc') is None, 'hardening: legacy cron worker evidence must be unavailable')
for worker_name in ('dispatch', 'rule_dispatch'):
    nworker = (notification.get('worker_health') or {}).get(worker_name) or {}
    check(nworker.get('schedule_read_status') == 'legacy_versionless' and 'scheduled' in nworker and nworker.get('scheduled') is None and nworker.get('schedule_status') == 'unavailable', 'hardening: legacy cron notification worker evidence must be unavailable: ' + worker_name)
booking_recovery = meet.get('booking_recovery') or {}
check(booking_recovery.get('available') is True and booking_recovery.get('organizer_read_status') == 'unavailable_isolated_bootstrap', 'hardening: booking recovery organizer health must be unavailable without decrypting')
recovery_rows = booking_recovery.get('rows') or []
check(len(recovery_rows) == 1, 'hardening: inconsistent booking confirmation must be assessed')
recovery_row = recovery_rows[0]
check(recovery_row.get('organizer_state') == 'unavailable' and recovery_row.get('organizer_scope_match') is False, 'hardening: booking recovery organizer projection must be unavailable')
check(recovery_row.get('administrator_retry_eligible') is True and recovery_row.get('recommended_action') == 'retry_booking_projection', 'hardening: booking recovery classification must remain accurate')
organizer = meet.get('organizer_oauth') or {}
check(organizer.get('configured') is None and organizer.get('configured_status') == 'unavailable_isolated_bootstrap', 'hardening: organizer configured unavailable')
check((organizer.get('configuration_presence') or {}).get('application_identifier_present') is True, 'hardening: organizer identifier presence')
check((organizer.get('configuration_presence') or {}).get('application_credential_present') is True, 'hardening: organizer credential presence')
check(hardening.get('google_oauth_configured') is None and hardening.get('google_oauth_status') == 'unavailable_isolated_bootstrap', 'hardening: google oauth unavailable')
reference_probe = (meet.get('recording_configuration') or {}).get('upcoming_reference_probe') or []
reference_total = sum(int(row.get('total') or 0) for row in reference_probe if row.get('reference_profile') == 'vault_open_unavailable_isolated_bootstrap')
check(reference_total == 1, 'hardening: active reference must be reported unavailable without decryption')
check(all(row.get('reference_profile') != 'open_ok_app_origin_with_named_space' for row in reference_probe), 'hardening: reference was opened')

prior = load('prior_plugin')
isolated_checks(prior, 'prior_plugin', expected_schema=None)
prior_meet = prior.get('meet_operational') or {}
prior_recovery = prior_meet.get('booking_recovery') or {}
check(prior_recovery.get('available') is False and prior_recovery.get('error') == 'booking_recovery_isolated_read_unavailable', 'prior_plugin: booking recovery must fail closed when isolated method is absent')
check(prior_recovery.get('organizer_read_status') == 'unavailable_isolated_bootstrap' and prior_recovery.get('rows') == [], 'prior_plugin: booking recovery must not run or call organizer health')
check(prior.get('cron_read_status') == 'legacy_versionless', 'prior_plugin: legacy cron must remain unparsed/unchanged')
prior_raw = open(os.path.join(base, 'prior_plugin.json'), encoding='utf-8').read()
for forbidden_text in ('v1:', 'runtime-google-client-identifier', 'runtime-sms-sender', 'runtime-whatsapp-phone', '66-malformed', 'release_diagnostic_cron_secret_marker'):
    check(forbidden_text not in prior_raw, 'prior_plugin: raw secret/malformed/cron text leaked: ' + forbidden_text[:24])

third_party_cron = load('third_party_cron')
isolated_checks(third_party_cron, 'third_party_cron', expected_schema=None)
check(third_party_cron.get('cron_read_status') == 'ok', 'third_party_cron: valid third-party hook/custom recurrence must not be classified malformed')
check(third_party_cron.get('cron_recurrence_sanitized') is True, 'third_party_cron: custom recurrence must be sanitized as other')
tp_diag = third_party_cron.get('cron_diagnostics') or {}
check(tp_diag.get('details_withheld') is True, 'third_party_cron: diagnostics must withhold details')
check(tp_diag.get('malformed_event_count') == 0 and int(tp_diag.get('valid_event_count') or 0) >= 2, 'third_party_cron: valid events must count with zero malformed entries')
check(int(tp_diag.get('other_hook_count') or 0) >= 1 and int(tp_diag.get('custom_recurrence_count') or 0) >= 1, 'third_party_cron: third-party hook and custom recurrence counts missing')
check('ThirdParty/Plugin:Hook@v2' not in open(os.path.join(base, 'third_party_cron.json'), encoding='utf-8').read() and 'third_party_custom_interval' not in open(os.path.join(base, 'third_party_cron.json'), encoding='utf-8').read(), 'third_party_cron: raw third-party hook/recurrence text leaked')
tp_meet = third_party_cron.get('meet_operational') or {}
tp_worker = tp_meet.get('worker') or {}
check(tp_worker.get('schedule_read_status') == 'ok' and tp_worker.get('scheduled') is True and tp_worker.get('recurrence') == 'dzn_five_minutes' and tp_worker.get('occurrences') == 1, 'third_party_cron: tracked worker schedule must remain readable')
tp_rule_worker = (third_party_cron.get('notification_operational') or {}).get('worker_health', {}).get('rule_dispatch') or {}
check(tp_rule_worker.get('recurrence') == 'other', 'third_party_cron: custom recurrence on tracked notification worker must map to other')

malformed = load('malformed_cron')
isolated_checks(malformed, 'malformed_cron', expected_schema=None)
check(malformed.get('cron_read_status') == 'malformed' and malformed.get('cron_hooks') == [], 'malformed_cron: malformed supported-version cron must fail closed')
check(malformed.get('cron_recurrence_sanitized') is True, 'malformed_cron: unknown recurrence must be flagged sanitized before fail-closed clear')
malformed_diag = malformed.get('cron_diagnostics') or {}
malformed_categories = malformed_diag.get('malformed_categories') or {}
check(malformed_diag.get('details_withheld') is True and int(malformed_diag.get('malformed_event_count') or 0) >= 3, 'malformed_cron: structural failure categories must be counted')
check(int(malformed_categories.get('invalid_timestamp') or 0) >= 3, 'malformed_cron: invalid timestamp buckets must be classified')
check(int(malformed_categories.get('invalid_event_bucket') or 0) >= 1 and int(malformed_categories.get('invalid_hook_name') or 0) >= 1 and int(malformed_categories.get('invalid_event_shape') or 0) >= 1 and int(malformed_categories.get('invalid_schedule') or 0) >= 1, 'malformed_cron: every structural failure category must be classified')
malformed_meet = malformed.get('meet_operational') or {}
malformed_worker = malformed_meet.get('worker') or {}
check(malformed_worker.get('schedule_read_status') == 'malformed' and 'scheduled' in malformed_worker and malformed_worker.get('scheduled') is None and 'occurrences' in malformed_worker and malformed_worker.get('occurrences') is None and malformed_worker.get('recurrence') is None and malformed_worker.get('next_run_utc') is None, 'malformed_cron: worker must not fabricate scheduling/next-run')
malformed_notification = malformed.get('notification_operational') or {}
for worker_name in ('dispatch', 'rule_dispatch'):
    nworker = (malformed_notification.get('worker_health') or {}).get(worker_name) or {}
    check(nworker.get('schedule_read_status') == 'malformed' and 'scheduled' in nworker and nworker.get('scheduled') is None and nworker.get('schedule_status') == 'unavailable', 'malformed_cron: notification worker must be unavailable: ' + worker_name)
malformed_raw = open(os.path.join(base, 'malformed_cron.json'), encoding='utf-8').read()
check('release_diagnostic_unknown_recurrence_marker' not in malformed_raw, 'malformed_cron: unknown recurrence text leaked')
for secret_marker in ('release_diagnostic_invalid_bucket_marker', 'release_diagnostic_control_hook_marker', 'release_diagnostic_shape_hook_marker', 'release_diagnostic_schedule_hook_marker', 'not-an-event-list'):
    check(secret_marker not in malformed_raw, 'malformed_cron: malformed stored value leaked: ' + secret_marker)
check('1970-01-01 00:00:00' not in malformed_raw, 'malformed_cron: fabricated epoch next run leaked')

backup_diag = load('backup_recovery')
isolated_checks(backup_diag, 'backup_recovery', expected_schema=None)
backup_section = backup_diag.get('backup_recovery') or {}
check(backup_section.get('read_only') is True, 'backup_recovery: audit section must be read-only')
updraft = backup_section.get('updraftplus') or {}
check(updraft.get('installed') is False and updraft.get('active') is False and updraft.get('component_count') == 0, 'backup_recovery: no UpdraftPlus plugin files are seeded in the fixture')
check((updraft.get('option_presence') or {}).get('main_settings') is True and (updraft.get('option_presence') or {}).get('backup_history') is True and (updraft.get('option_presence') or {}).get('addons_options') is True and (updraft.get('option_presence') or {}).get('last_backup') is True, 'backup_recovery: option presence missing')
check((updraft.get('schedule') or {}).get('files_frequency') == 'weekly' and (updraft.get('schedule') or {}).get('database_frequency') == 'daily', 'backup_recovery: schedule sanitization wrong')
check((updraft.get('schedule') or {}).get('retain_files') == 2 and (updraft.get('schedule') or {}).get('retain_database') == 4, 'backup_recovery: retention sanitization wrong')
check((updraft.get('remote') or {}).get('google_drive_selected') is True and (updraft.get('remote') or {}).get('google_drive_folder_set') is True and (updraft.get('remote') or {}).get('google_drive_auth_material_present') is True and (updraft.get('remote') or {}).get('encryption_configured') is True, 'backup_recovery: remote/encryption sanitization wrong')
check((updraft.get('history') or {}).get('backup_set_count') == 1 and (updraft.get('history') or {}).get('latest_backup_status') == 'finished' and (updraft.get('history') or {}).get('latest_backup_db_bytes') == 4321 and (updraft.get('history') or {}).get('latest_backup_files_bytes') == 8765, 'backup_recovery: history sanitization wrong')
check((updraft.get('licence') or {}).get('licence_key_present') is True and (updraft.get('licence') or {}).get('email_present') is True and (updraft.get('licence') or {}).get('status') == 'active' and (updraft.get('licence') or {}).get('expires_utc') == '2030-01-01 00:00:00', 'backup_recovery: licence sanitization wrong')
backup_raw = open(os.path.join(base, 'backup_recovery.json'), encoding='utf-8').read()
for forbidden_text in (
    'runtime-secret-updraft-passphrase', 'runtime-secret-gdrive-folder', 'runtime-secret-gdrive-token',
    'runtime-secret-history-nonce', 'runtime-secret-licence@example.invalid', 'runtime-secret-licence-key',
    'runtime-secret-last-backup-value',
):
    check(forbidden_text not in backup_raw, 'backup_recovery: raw UpdraftPlus secret leaked: ' + forbidden_text[:32])
stale_backup = (stale.get('backup_recovery') or {}).get('updraftplus') or {}
check(stale_backup.get('installed') is False and (stale_backup.get('schedule') or {}).get('files_frequency') is None, 'stale_unconfigured: absent UpdraftPlus must report empty audit defaults')

student_diag = load('student_verification')
student_fixture = load('student-verification-fixture')
operational = student_diag.get('operational_verification') or {}
check(operational.get('read_only') is True, 'student_verification: operational section must be read-only')
finance_ver = operational.get('finance_exception_verification') or {}
attendance_ver = operational.get('attendance_delivery_verification') or {}
student_ver = operational.get('student_payment_verification') or {}
direct_term_ver = operational.get('direct_term_verification') or {}
for section_name, section in (('finance', finance_ver), ('attendance', attendance_ver)):
    for key, value in (section.get('read_status') or {}).items():
        check(value == 'ok', 'student_verification: ' + section_name + ' read must be ok: ' + key)
check(direct_term_ver.get('read_only') is True and (direct_term_ver.get('read_status') or {}).get('jobs') == 'ok', 'student_verification: direct-term read status')
direct_jobs = direct_term_ver.get('activation_jobs') or []
check(len(direct_jobs) == 1 and direct_jobs[0].get('state') == 'failed' and direct_jobs[0].get('last_error_code') == 'direct_term_automation_unconfigured', 'student_verification: direct-term activation job evidence wrong')
candidate_rows = finance_ver.get('candidate_missing_snapshot_lessons') or []
check(len(candidate_rows) == 1 and candidate_rows[0].get('read_status') == 'ok' and candidate_rows[0].get('all_finalised_read_status') == 'ok', 'student_verification: candidate missing-snapshot query read status')
check(len(candidate_rows[0].get('exception_ids') or []) == 1, 'student_verification: candidate exception linkage missing')
legacy_lesson_id = int(student_fixture.get('legacy_lesson_id') or 0)
for candidate_key in ('lessons', 'all_finalised_missing_snapshot_lessons'):
    legacy_matches = [row for row in (candidate_rows[0].get(candidate_key) or []) if int(row.get('lesson_id') or 0) == legacy_lesson_id]
    check(legacy_lesson_id > 0 and len(legacy_matches) == 1 and legacy_matches[0].get('record_model') == 'legacy_phase1' and legacy_matches[0].get('legacy_status') == 'completed' and legacy_matches[0].get('schedule_version_id'), 'student_verification: legacy finalised candidate Lesson missing from query: ' + candidate_key)
check(student_ver.get('requested') is True and student_ver.get('found') is True, 'student_verification: requested synthetic Student must be found')
check(int((student_ver.get('student') or {}).get('student_id') or 0) > 0, 'student_verification: Student id missing')
for key, value in (student_ver.get('read_status') or {}).items():
    check(value == 'ok', 'student_verification: student read must be ok: ' + key)
check(len(student_ver.get('enrolments') or []) == 1, 'student_verification: synthetic Enrolment must be present')
check(len(student_ver.get('commercial_offers') or []) == 1, 'student_verification: synthetic Offer must be present')
check((student_ver.get('summary') or {}).get('enrolment_count') == 1 and (student_ver.get('summary') or {}).get('offer_count') == 1, 'student_verification: summary counts wrong')

recovery_diag = load('finance_recovery')
recovery_fixture = load('finance-recovery-fixture')
recovery_operational = recovery_diag.get('operational_verification') or {}
recovery_finance = recovery_operational.get('finance_exception_verification') or {}
check((recovery_finance.get('read_status') or {}).get('open_exception_contexts') == 'ok', 'finance_recovery: open exception contexts read must be ok')
recovery_contexts = recovery_finance.get('open_exception_contexts') or []
recovery_context = next((item for item in recovery_contexts if int(item.get('exception_id') or 0) == int(recovery_fixture.get('exception_id') or 0)), None)
check(recovery_context is not None, 'finance_recovery: lesson-scoped exception context missing')
check(recovery_context.get('lesson_id') == int(recovery_fixture.get('lesson_id') or 0) and recovery_context.get('lesson_reference') == 'DZN-LSN-000774' and recovery_context.get('student_reference') == 'DZN-STU-000774' and recovery_context.get('teacher_reference') == 'DZN-TCH-000774' and recovery_context.get('course_reference') == 'DZN-CRS-000774', 'finance_recovery: lesson/student/teacher/course references wrong')
remuneration = recovery_context.get('remuneration_evidence') or {}
check(remuneration.get('read_status') == 'ok' and remuneration.get('covering_count') == 3 and remuneration.get('covering_truncated') is False and remuneration.get('rate_resolution_status') == 'resolved' and remuneration.get('rate_missing_for_occurrence') is False, 'finance_recovery: rate evidence resolution wrong')
resolution = remuneration.get('canonical_resolution') or {}
check(resolution.get('resolved') is True and resolution.get('winning_specificity') == 'teacher_course' and resolution.get('rate_id') == int(recovery_fixture.get('course_rate_id') or 0) and resolution.get('scope_kind') == 'teacher_course' and resolution.get('amount_minor') == 2000000 and resolution.get('currency') == 'TOM' and resolution.get('eligible_count') == 1 and resolution.get('withdrawn_count') == 1, 'finance_recovery: canonical rate precedence/resolution wrong')
rate_rows = remuneration.get('covering_records') or []
rate_by_id = {int(row.get('rate_id') or 0): row for row in rate_rows}
check(len(rate_rows) == 3 and int(recovery_fixture.get('rate_id') or 0) in rate_by_id and int(recovery_fixture.get('withdrawn_rate_id') or 0) in rate_by_id and int(recovery_fixture.get('course_rate_id') or 0) in rate_by_id, 'finance_recovery: covering rate records missing')
check(rate_by_id.get(int(recovery_fixture.get('rate_id') or 0), {}).get('amount_minor') == 1234500 and rate_by_id.get(int(recovery_fixture.get('withdrawn_rate_id') or 0), {}).get('status') == 'withdrawn' and rate_by_id.get(int(recovery_fixture.get('course_rate_id') or 0), {}).get('reference_code') == 'DZN-RATE-000775' and all(row.get('effective_for_occurrence') is True for row in rate_rows), 'finance_recovery: rate record fields wrong')
snapshot_evidence = recovery_context.get('snapshot_evidence') or {}
check(snapshot_evidence.get('snapshot_read_status') == 'ok' and snapshot_evidence.get('snapshot_present') is False and snapshot_evidence.get('capture_command_read_status') == 'ok', 'finance_recovery: snapshot evidence wrong')
operator_authority = recovery_operational.get('finance_operator_authority') or {}
check(operator_authority.get('read_only') is True and operator_authority.get('requested_user_id') == int(recovery_fixture.get('operator_user_id') or 0), 'finance_recovery: operator authority request wrong')
check((operator_authority.get('read_status') or {}).get('users') == 'ok' and (operator_authority.get('read_status') or {}).get('user_lookup') == 'ok' and operator_authority.get('users_truncated') is False and operator_authority.get('candidate_limit') == 1000, 'finance_recovery: operator authority read/truncation status wrong')
target_account = operator_authority.get('target_account') or {}
target_caps = target_account.get('capabilities') or {}
check(target_account.get('user_id') == int(recovery_fixture.get('operator_user_id') or 0) and target_account.get('statement_disbursement_ready') is True and target_account.get('broad_payment_execution') is True and target_account.get('has_manage_options') is False, 'finance_recovery: target account capabilities wrong')
check(target_caps.get('dzn_manage_finance_statements') is True and target_caps.get('dzn_manage_teacher_statement_disbursements') is True and target_caps.get('dzn_manage_payment_execution') is True and target_caps.get('dzn_manage_teacher_rates') is True and 'subscriber' in (target_account.get('roles') or []), 'finance_recovery: target capability map wrong')
staff_access = target_account.get('staff_access') or {}
check(staff_access.get('read_status') == 'ok' and 'teacher_statement_disbursement' in (staff_access.get('enabled_sensitive') or []) and 'payment_execution' in (staff_access.get('enabled_sensitive') or []), 'finance_recovery: staff access projection wrong')
delegated = target_account.get('delegated_assignment') or {}
check(delegated.get('read_status') == 'ok' and 'finance.statements.disburse' in (delegated.get('effective_finance_permissions') or []), 'finance_recovery: delegated effective finance permissions wrong')
recovery_raw = open(os.path.join(base, 'finance_recovery.json'), encoding='utf-8').read()
recovery_secret_markers = list(recovery_fixture.get('secret_markers') or []) + ['runtime-secret-student@example.invalid', 'runtime-secret-teacher@example.invalid']
for secret_marker in recovery_secret_markers:
    check(secret_marker not in recovery_raw, 'finance_recovery: sensitive name/login/email leaked: ' + str(secret_marker))

review_fixture = load('review-case-fixture')
availability_diag = load('availability_rule_fixture')
availability = availability_diag.get('teacher_availability_integrity') or {}
availability_status = availability.get('read_status') or {}
check(availability.get('read_only') is True and availability_status.get('rules') == 'ok' and availability_status.get('profiles') == 'ok' and availability_status.get('instrument_states') == 'ok', 'availability: aggregate probe must be readable and read-only')
for key, expected in {
    'rules_total': 9, 'active_rules': 8, 'active_rules_without_instrument': 1, 'active_editor_loadable_rules': 7,
    'active_skipped_by_editor_rules': 1, 'active_end_not_after_start_rules': 1, 'active_unaligned_rules': 1,
    'active_weekday_invalid_rules': 0, 'active_timezone_mismatch_rules': 1, 'active_invalid_timezone_rules': 0,
    'active_rules_without_profile': 0, 'active_overlap_pairs': 1, 'active_adjacent_pairs': 1,
    'active_teacher_instrument_scopes': 2, 'active_teachers': 1, 'active_teachers_with_only_skipped_rules': 0,
    'inactive_editor_skipped_rules': 1, 'instrument_states_total': 1,
}.items():
    check(availability.get(key) == expected, 'availability: expected ' + key + '=' + str(expected) + ' got ' + str(availability.get(key)))
check(availability.get('rules_by_status') == {'active': 8, 'inactive': 1} and availability.get('rules_by_state') == {'blocked': 1, 'preferred': 8} and availability.get('instrument_states_by_status') == {'configured': 1}, 'availability: grouped status/state counts wrong')
check(availability.get('profiles_by_status') == {'active': 1}, 'availability: profile status count wrong')
availability_section_raw = json.dumps(availability)
for forbidden_text in ('424242', '09:00:00', '10:00:00', 'Asia/Tehran', 'Synthetic Release Diagnostic Teacher'):
    check(forbidden_text not in availability_section_raw, 'availability: raw identifier/value leaked: ' + forbidden_text)
review_diag = availability_diag.get('attendance_review_presentation') or {}
check(review_diag.get('read_only') is True and review_diag.get('service_loaded') is True and review_diag.get('read_status') == 'ok', 'attendance_review_presentation: read service must execute read-only')
check(review_diag.get('support_controller_available') is True and review_diag.get('support_shortcut_evaluation') == 'requires_authenticated_administrator', 'attendance_review_presentation: Support View evaluation must declare authenticated-admin requirement')
check(isinstance(review_diag.get('timezone'), str) and review_diag.get('timezone') != '', 'attendance_review_presentation: Academy timezone missing')
check(review_diag.get('queue_count') == 2 and review_diag.get('identity_reliable_count') == 1 and review_diag.get('identity_unreliable_count') == 1, 'attendance_review_presentation: queue identity counts wrong')
check(review_diag.get('identity_issue_counts') == {'schedule_version_relationship_missing': 1}, 'attendance_review_presentation: identity issue counts wrong')
check(review_diag.get('category_counts') == {'student_absence_request': 1, 'teacher_non_delivery': 1}, 'attendance_review_presentation: category counts wrong')
check(review_diag.get('class_type_counts') == {'regular': 2}, 'attendance_review_presentation: class_type counts wrong')
check(review_diag.get('teacher_presence_status_counts') == {'unavailable': 2} and review_diag.get('student_presence_status_counts') == {'unavailable': 2}, 'attendance_review_presentation: presence status counts wrong')
check(review_diag.get('rule_summary_status_counts') == {'presence': 2}, 'attendance_review_presentation: rule summary status counts wrong')
check(review_diag.get('absence_request_claims_count') == 1 and review_diag.get('support_html_present_count') == 0, 'attendance_review_presentation: absence/Support View counts wrong')
cases = review_diag.get('cases') or []
check(len(cases) == 2, 'attendance_review_presentation: expected two synthetic cases')
by_case_id = {int(case.get('case_id') or 0): case for case in cases}
case_a = by_case_id.get(int(review_fixture.get('case_a_id') or 0)) or {}
case_b = by_case_id.get(int(review_fixture.get('case_b_id') or 0)) or {}
check(case_a.get('identity_reliable') is True and case_a.get('identity_status') == 'verified' and case_a.get('identity_issues') == [], 'attendance_review_presentation: case A identity wrong')
check(case_a.get('class_type') == 'regular' and case_a.get('category') == 'student_absence_request' and case_a.get('categories') == ['student_absence_request'], 'attendance_review_presentation: case A classification wrong')
check(case_a.get('teacher_presence_status') == 'unavailable' and case_a.get('student_presence_status') == 'unavailable' and case_a.get('rule_status') == 'presence' and case_a.get('scheduled_time_available') is True and case_a.get('absence_request_count') == 1 and case_a.get('claim_count') == 1 and case_a.get('support_html_present') is False and case_a.get('technical_details_present') is True, 'attendance_review_presentation: case A fields wrong')
check(case_b.get('identity_reliable') is False and case_b.get('identity_status') == 'unverified' and case_b.get('identity_issues') == ['schedule_version_relationship_missing'], 'attendance_review_presentation: case B identity wrong')
check(case_b.get('class_type') == 'regular' and case_b.get('category') == 'teacher_non_delivery' and case_b.get('categories') == ['teacher_non_delivery'] and case_b.get('scheduled_time_available') is False and case_b.get('absence_request_count') == 0 and case_b.get('claim_count') == 1 and case_b.get('technical_details_present') is True, 'attendance_review_presentation: case B fields wrong')
review_section_raw = json.dumps(review_diag)
for forbidden_text in ('Synthetic Review Student Secret', 'Synthetic Review Teacher Secret', 'DZN-STU-RD999999', 'DZN-TCH-RD999999', 'DZN-ENR-RD999999', 'DZN-TRM-RDTERM', 'RD-LESSON-1', '2031-01-02', '2031-01-03', '2030-12-30', '2030-12-31', 'student_advance_absence', 'teacher_delivery_issue'):
    check(forbidden_text not in review_section_raw, 'attendance_review_presentation: private value leaked: ' + forbidden_text)

for dependency in ('evidence', 'decisions', 'case_anomalies'):
    degraded = load('review_dependency_' + dependency)
    degraded_review = degraded.get('attendance_review_presentation') or {}
    check(degraded_review.get('read_only') is True and degraded_review.get('service_loaded') is True, 'review_dependency_' + dependency + ': service must run read-only')
    check(degraded_review.get('read_status') == 'degraded', 'review_dependency_' + dependency + ': read_status must be degraded, not ok/read_failed')
    check(degraded_review.get('queue_count') == 2, 'review_dependency_' + dependency + ': case rows must remain readable while dependent reads degrade')
    check(degraded_review.get('identity_reliable_count') == 0 and degraded_review.get('identity_unreliable_count') == 2, 'review_dependency_' + dependency + ': degraded rows must not claim reliable identity')
    check(degraded_review.get('identity_issue_counts') == {'review_row_unreadable': 2}, 'review_dependency_' + dependency + ': degraded rows must carry the unavailable issue')
    degraded_cases = degraded_review.get('cases') or []
    check(len(degraded_cases) == 2 and all(item.get('identity_status') == 'unavailable' and item.get('technical_details_present') is False for item in degraded_cases), 'review_dependency_' + dependency + ': degraded cases must fail closed as unavailable')
    degraded_raw = json.dumps(degraded_review)
    for forbidden_text in ('Synthetic Review Student Secret', 'Synthetic Review Teacher Secret', 'DZN-STU-RD999999', 'DZN-TCH-RD999999', 'DZN-ENR-RD999999', 'DZN-TRM-RDTERM', 'RD-LESSON-1', '2031-01-02', '2031-01-03', '2030-12-30', '2030-12-31', 'student_advance_absence', 'teacher_delivery_issue'):
        check(forbidden_text not in degraded_raw, 'review_dependency_' + dependency + ': private value leaked: ' + forbidden_text)

failed = load('failed_reads')
isolated_checks(failed, 'failed_reads', expected_schema=None)
migration = failed.get('migration_readiness') or {}
check(migration.get('teacher_principal_projection_mismatch_count') is None, 'failed_reads: projection count null')
check(migration.get('teacher_principal_role_backfill_expected_count') is None, 'failed_reads: role expected count null')
check(migration.get('teacher_principal_role_backfill_missing_role_count') is None, 'failed_reads: role missing count null')
check(migration.get('read_status', {}).get('role_backfill') == 'read_failed', 'failed_reads: role read status')
check(migration.get('read_status', {}).get('projection') == 'read_failed', 'failed_reads: projection read status')
check(migration.get('migration_lock_present') is True, 'failed_reads: options table remains readable')
financial = failed.get('financial_operational') or {}
for field in (
    'refund_chargeback_evidence', 'open_commercial_exceptions', 'open_finance_exceptions', 'reconciliation_command_states',
    'unmatched_evidence_count', 'deferred_evidence_count', 'rejected_evidence_count', 'reversed_evidence_count',
    'reconciliation_pending_exception_count', 'legacy_unmarked_accepted_chargeback_count',
):
    check(field in financial and financial[field] is None, 'failed_reads: ' + field + ' must be null')
check(financial.get('read_status') == {
    'evidence': 'read_failed', 'commercial_exceptions': 'read_failed', 'finance_exceptions': 'read_failed',
    'reconciliation_commands': 'read_failed', 'reconciliation_cursor_option': 'ok',
}, 'failed_reads: finance read status')
check(financial.get('reconciliation_cursor_option_present') is True, 'failed_reads: cursor option still readable')
actors = (failed.get('meet_operational') or {}).get('attendance_actors') or {}
check(actors.get('pending_settlements_count') is None, 'failed_reads: pending settlements count null')
check(actors.get('pending_settlements_read') == 'read_failed', 'failed_reads: pending settlements read_failed')
check(failed.get('attendance_cases') is None, 'failed_reads: grouped attendance_cases null')
failed_review = failed.get('attendance_review_presentation') or {}
check(failed_review.get('read_only') is True and failed_review.get('read_status') == 'read_failed' and failed_review.get('cases') is None, 'failed_reads: attendance review presentation must fail closed without leaking rows')
failed_availability = failed.get('teacher_availability_integrity') or {}
check(failed_availability.get('read_only') is True and (failed_availability.get('read_status') or {}).get('rules') == 'read_failed' and failed_availability.get('rules_total') is None and failed_availability.get('active_rules_without_profile') is None and failed_availability.get('active_timezone_mismatch_rules') is None, 'failed_reads: availability rules must fail closed with profile-dependent metrics null')
missing_root = load('missing_plugin_root')
isolated_checks(missing_root, 'missing_plugin_root', expected_schema=None, expected_plugin_root=False)
bootstrap = missing_root.get('isolated_bootstrap') or {}
check(bootstrap.get('plugin_root_found') is False and bootstrap.get('plugin_bootstrap_file_read') is False, 'missing_plugin_root: plugin root must be absent')
check(bootstrap.get('plugin_bootstrap_executed') is False, 'missing_plugin_root: bootstrap not executed')
meet = missing_root.get('meet_operational') or {}
check((meet.get('worker') or {}).get('hook_registered') is None, 'missing_plugin_root: meet hook still null')
actors = meet.get('attendance_actors') or {}
check(actors.get('provider_evidence_configured') is None and actors.get('settlement_configured') is None, 'missing_plugin_root: unavailable actor classes null')
check(actors.get('actor_probe_status') == 'unavailable_plugin_class_unavailable', 'missing_plugin_root: actor probe unavailable')
print('Release diagnostic runtime assertions: PASS')
PY

echo 'Release diagnostic runtime: PASS'
