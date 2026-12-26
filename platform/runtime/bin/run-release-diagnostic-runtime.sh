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

helper_run() {
  local mode="$1" output="$2"
  dzn_wp_env DZN_RELEASE_DIAGNOSTIC_RUNTIME="$mode" -- --skip-plugins --skip-themes eval-file "$helper" > "$output"
}

warmup() {
  dzn_wp_env -- --skip-plugins --skip-themes eval 'echo "warmup\n";' >/dev/null
}

code="$(tail -n +2 "$payload" | base64 | tr -d '\n')"
[[ -n "$code" ]] || { echo 'Release diagnostic payload is empty.' >&2; exit 1; }

run_diagnostic() {
  local label="$1"
  local out="$state_dir/$label.json"
  local err="$state_dir/$label.err"
  if ! dzn_wp_env -- --skip-plugins --skip-themes eval "eval(base64_decode('$code'));" >"$out" 2>"$err"; then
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

run_scenario() {
  local label="$1"
  local before="$state_dir/$label.before.json"
  local after="$state_dir/$label.after.json"
  warmup
  helper_run snapshot "$before"
  run_diagnostic "$label"
  helper_run snapshot "$after"
  python3 - "$before" "$after" "$label" <<'PY'
import json, sys
before = json.load(open(sys.argv[1], encoding='utf-8'))
after = json.load(open(sys.argv[2], encoding='utf-8'))
if before != after:
    changed = sorted(k for k in set(before) | set(after) if before.get(k) != after.get(k))
    raise SystemExit(f'{sys.argv[3]}: diagnostic changed database state: {changed}')
PY
}

helper_run setup "$state_dir/setup.json"
run_scenario stale_unconfigured
helper_run provision_actors "$state_dir/provision-actors.json"
run_scenario actors_configured
helper_run tamper_settlement_actor "$state_dir/tamper-settlement-actor.json"
run_scenario actors_invalid
helper_run break_reads "$state_dir/break-reads.json"
run_scenario failed_reads

python3 - "$state_dir" <<'PY'
import json, os, sys
base = sys.argv[1]

def load(label):
    with open(os.path.join(base, label + '.json'), encoding='utf-8') as fh:
        return json.load(fh)

def check(ok, message):
    if not ok:
        raise SystemExit('Release diagnostic runtime assertion failed: ' + message)

def isolated_checks(data, label):
    check(data.get('schema') == '58', label + ': schema option must remain stale 58')
    bootstrap = data.get('isolated_bootstrap') or {}
    check(bootstrap.get('read_only') is True, label + ': isolated bootstrap must be read-only')
    check(bootstrap.get('plugin_root_found') is True, label + ': plugin root must be found')
    check(bootstrap.get('plugin_bootstrap_file_read') is True, label + ': bootstrap header must be read')
    check(bootstrap.get('plugin_bootstrap_executed') is False, label + ': plugin bootstrap must not execute')
    check(bootstrap.get('runtime_hooks_observed') is False, label + ': runtime hooks must be unavailable')
    check(bootstrap.get('runtime_hooks_status') == 'unavailable_isolated_bootstrap', label + ': isolated bootstrap status')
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

failed = load('failed_reads')
isolated_checks(failed, 'failed_reads')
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
print('Release diagnostic runtime assertions: PASS')
PY

echo 'Release diagnostic runtime: PASS'
