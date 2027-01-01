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
  python3 - "$1" <<'PY'
import json, sys
try:
    data = json.load(open(sys.argv[1], encoding='utf-8'))
except Exception:
    raise SystemExit(1)
ok = (
    data.get('stage') == 'killed'
    and data.get('kill_success') is True
    and data.get('target_query_matched') is True
    and isinstance(data.get('users_inserted'), int) and data['users_inserted'] >= 3
    and isinstance(data.get('markers_written'), int) and data['markers_written'] >= 3
    and data.get('returned_after_injection') is False
)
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
if not (data.get('target_query_matched') is True and isinstance(data.get('users_inserted'), int) and data['users_inserted'] >= 3 and isinstance(data.get('markers_written'), int) and data['markers_written'] >= 3 and data.get('returned_after_injection') is True and data.get('kill_success') is False):
    raise SystemExit('connection-loss negative injection did not reach the expected boundary: ' + json.dumps(data))
if data.get('stage') not in ('skipped', 'injection_failed'):
    raise SystemExit('connection-loss negative marker had unexpected stage: ' + json.dumps(data))
PYNEG
}
run_attempt() {
  local injection="$1"
  rm -f "$marker"
  local rc=0
  dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=connection_loss_attempt \
    DZN_RESCHEDULE_ACTOR_CONNECTION_LOSS_INJECTION="$injection" \
    -- eval-file "$helper" --user=1 >/dev/null 2>&1 || rc=$?
  if [ "$rc" -eq 0 ]; then
    echo "connection-loss attempt ($injection) unexpectedly exited zero" >&2
    exit 1
  fi
  [ -f "$marker" ] || { echo "connection-loss attempt ($injection) did not emit marker evidence" >&2; exit 1; }
}
# Skipped and unsuccessful injections must be rejected by the strict marker validator.
for negative in skip fail; do
  run_attempt "$negative"
  marker_negative_evidence "$marker" "$negative"
  if marker_valid "$marker"; then
    echo "strict connection-loss validator accepted negative injection: $negative" >&2
    exit 1
  fi
done
# Real termination: second connection kills the provisioning session after all provisional users
# and markers are written; the process must fail, marker must prove the boundary/kill, and no
# partial rows/bindings may survive. A clean retry then converges.
run_attempt kill
marker_valid "$marker" || { cat "$marker" >&2; echo 'connection-loss kill marker invalid' >&2; exit 1; }
dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=connection_loss_verify \
  -- eval-file "$helper" --user=1
# Full real WordPress/MariaDB fixture (also proves a clean retry converges after the killed session).
dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=authority \
  -- eval-file "$helper" --user=1
echo 'Reschedule actor provisioning runtime: PASS'
