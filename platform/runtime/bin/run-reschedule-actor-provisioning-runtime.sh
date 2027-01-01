#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for ORP-SEC-013 least-privilege reschedule actor provisioning.
# Synthetic local data only; no provider, production or external contact.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
helper="$DZN_PLUGIN_SOURCE/platform/tests/reschedule-actor-provisioning-runtime.php"
marker="$DZN_WP_DIR/.dzn-reschedule-connection-loss-marker.json"
marker_valid() {
  python3 - "$1" "$2" <<'PY'
import json, sys
try:
    data = json.load(open(sys.argv[1], encoding='utf-8'))
    attempt_rc = int(sys.argv[2])
except Exception:
    raise SystemExit(1)
base_ok = (
    data.get('stage') == 'killed'
    and data.get('kill_success') is True
    and data.get('target_query_matched') is True
    and isinstance(data.get('users_inserted'), int) and data['users_inserted'] >= 3
    and isinstance(data.get('markers_written'), int) and data['markers_written'] >= 3
)
if not base_ok:
    raise SystemExit(1)
returned = data.get('returned_after_injection')
allowed_refusals = {
    'rollback_outcome_uncertain', 'commit_outcome_uncertain',
    'database_connection_changed', 'database_connection_unavailable',
}
if returned is False:
    # Explicit terminal-exit path: marker proves the kill and the process exited nonzero.
    ok = attempt_rc != 0
elif returned is True:
    # Explicit controlled-refusal path: only the expected connection-loss refusal is accepted;
    # success or any other status/reason is rejected even when the kill marker exists.
    ok = data.get('result_status') == 'refused' and data.get('result_reason') in allowed_refusals
else:
    ok = False
raise SystemExit(0 if ok else 1)
PY
}
marker_negative_evidence() {
  python3 - "$1" "$2" <<'PYNEG'
import json, sys
try:
    data = json.load(open(sys.argv[1], encoding='utf-8'))
except Exception as e:
    raise SystemExit('connection-loss negative marker missing/unreadable: ' + str(e))
if sys.argv[2] == 'unreached':
    if not (data.get('stage') == 'never_reached' and data.get('target_query_matched') is False and data.get('returned_after_injection') is True and data.get('kill_success') is False and data.get('result_status') == 'provisioned'):
        raise SystemExit('connection-loss unreached injection had unexpected marker: ' + json.dumps(data))
else:
    if not (data.get('target_query_matched') is True and isinstance(data.get('users_inserted'), int) and data['users_inserted'] >= 3 and isinstance(data.get('markers_written'), int) and data['markers_written'] >= 3 and data.get('returned_after_injection') is True and data.get('kill_success') is False):
        raise SystemExit('connection-loss negative injection did not reach the expected boundary: ' + json.dumps(data))
    if data.get('stage') not in ('skipped', 'injection_failed'):
        raise SystemExit('connection-loss negative marker had unexpected stage: ' + json.dumps(data))
PYNEG
}
attempt_rc=0
run_attempt() {
  local injection="$1"
  # The container runs as root and clears the marker itself; the host runner only reads it.
  attempt_rc=0
  dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=connection_loss_attempt \
    DZN_RESCHEDULE_ACTOR_CONNECTION_LOSS_INJECTION="$injection" \
    -- eval-file "$helper" --user=1 >/dev/null 2>&1 || attempt_rc=$?
  if [ "$attempt_rc" -eq 0 ]; then
    echo "connection-loss attempt ($injection) unexpectedly exited zero" >&2
    exit 1
  fi
  [ -f "$marker" ] || { echo "connection-loss attempt ($injection) did not emit marker evidence" >&2; exit 1; }
}
# Validator self-checks: forged success after a kill marker must be rejected even with kill proof;
# controlled connection-loss refusal is accepted; terminal exit requires a nonzero status. The
# forged files live in host temp storage because the bind-mounted WordPress directory is owned by
# the container user and is read-only to the host runner.
forged_success="$(mktemp)"
forged_terminal="$(mktemp)"
trap 'rm -f "$forged_success" "$forged_terminal"' EXIT
cat > "$forged_success" <<'JSON'
{"stage":"killed","kill_success":true,"target_query_matched":true,"users_inserted":3,"markers_written":3,"returned_after_injection":true,"result_status":"provisioned","result_reason":null}
JSON
if marker_valid "$forged_success" 2; then echo 'strict validator accepted successful provisioning after kill' >&2; exit 1; fi
cat > "$forged_success" <<'JSON'
{"stage":"killed","kill_success":true,"target_query_matched":true,"users_inserted":3,"markers_written":3,"returned_after_injection":true,"result_status":"refused","result_reason":"rollback_outcome_uncertain"}
JSON
marker_valid "$forged_success" 2 || { echo 'strict validator rejected controlled connection-loss refusal' >&2; exit 1; }
cat > "$forged_terminal" <<'JSON'
{"stage":"killed","kill_success":true,"target_query_matched":true,"users_inserted":3,"markers_written":3,"returned_after_injection":false}
JSON
if marker_valid "$forged_terminal" 0; then echo 'strict validator accepted terminal marker with zero exit' >&2; exit 1; fi
marker_valid "$forged_terminal" 1 || { echo 'strict validator rejected terminal marker with nonzero exit' >&2; exit 1; }
# Skipped, failed and unreached injections must be rejected by the strict marker validator.
for negative in skip fail unreached; do
  run_attempt "$negative"
  marker_negative_evidence "$marker" "$negative"
  if marker_valid "$marker" "$attempt_rc"; then
    echo "strict connection-loss validator accepted negative injection: $negative" >&2
    exit 1
  fi
done
# Real termination: second connection kills the provisioning session after all provisional users
# and markers are written; either a terminal nonzero exit or the explicit controlled
# connection-loss refusal is accepted, any success is rejected, and no partial rows/bindings may
# survive. A clean retry then converges.
run_attempt kill
marker_valid "$marker" "$attempt_rc" || { cat "$marker" >&2; echo 'connection-loss kill marker invalid' >&2; exit 1; }
dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=connection_loss_verify \
  -- eval-file "$helper" --user=1
# Full real WordPress/MariaDB fixture (also proves a clean retry converges after the killed session).
dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=authority \
  -- eval-file "$helper" --user=1
echo 'Reschedule actor provisioning runtime: PASS'
