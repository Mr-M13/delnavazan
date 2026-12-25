#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for ORP-DATA-001 migration readiness, recovery and lock races.
# Synthetic local data only; no provider, payment or production contact.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
dzn_wp_env DZN_MIGRATOR_READINESS_RUNTIME=authority -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/migrator-readiness-runtime.php" --user=1

race_dir="$DZN_RUNTIME_STATE_DIR/migrator-lock-races"
mkdir -p "$race_dir"
rm -f "$race_dir"/*
lock_worker() {
  dzn_wp_env DZN_MIGRATOR_READINESS_RUNTIME=authority DZN_MIGRATOR_READINESS_LOCK_MODE="$1" \
    -- --skip-plugins=delnavazan-platform eval-file "$DZN_PLUGIN_SOURCE/platform/tests/migrator-readiness-lock-worker.php" --user=1
}
assert_two_process_race() {
  python3 - "$1" "$2" <<'PY'
import json, sys
results = []
for path in sys.argv[1:3]:
    text = open(path, encoding='utf-8', errors='replace').read()
    lines = [line.strip() for line in text.splitlines() if line.strip().startswith('{') and line.strip().endswith('}')]
    if not lines:
        raise SystemExit(f'no JSON output in {path}: {text[-500:]}')
    results.append(json.loads(lines[-1]))
migrated = [r for r in results if r.get('result') == 'migrated']
failed = [r for r in results if r.get('result') == 'failed' and 'Migration lock unavailable; schema upgrade did not complete' in str(r.get('error', ''))]
if len(migrated) != 1 or len(failed) != 1:
    raise SystemExit(f'expected exactly one migration winner and one bounded lock failure: {results}')
print(f"lock_race_results=winner:{migrated[0].get('elapsed')}s loser:{failed[0].get('elapsed')}s")
PY
}

for scenario in race stale; do
  if [ "$scenario" = race ]; then
    lock_worker prepare-race > "$race_dir/$scenario-prepare.out"
  else
    lock_worker prepare-stale > "$race_dir/$scenario-prepare.out"
  fi
  lock_worker "worker-$scenario" > "$race_dir/$scenario-worker-1.out" 2>&1 & p1=$!
  lock_worker "worker-$scenario" > "$race_dir/$scenario-worker-2.out" 2>&1 & p2=$!
  if ! wait "$p1"; then cat "$race_dir/$scenario-worker-1.out" >&2; exit 1; fi
  if ! wait "$p2"; then cat "$race_dir/$scenario-worker-2.out" >&2; exit 1; fi
  assert_two_process_race "$race_dir/$scenario-worker-1.out" "$race_dir/$scenario-worker-2.out"
  lock_worker verify-race
done

lock_worker prepare-stale > "$race_dir/unremovable-prepare.out"
if ! lock_worker worker-unremovable > "$race_dir/unremovable-worker.out" 2>&1; then
  cat "$race_dir/unremovable-worker.out" >&2
  exit 1
fi
python3 - "$race_dir/unremovable-worker.out" <<'PY'
import json, sys
text = open(sys.argv[1], encoding='utf-8', errors='replace').read()
lines = [line.strip() for line in text.splitlines() if line.strip().startswith('{') and line.strip().endswith('}')]
if not lines:
    raise SystemExit(f'no JSON output in worker: {text[-500:]}')
result = json.loads(lines[-1])
if result.get('result') != 'failed' or 'Migration lock unavailable; schema upgrade did not complete' not in str(result.get('error', '')):
    raise SystemExit(f'expected bounded lock failure: {result}')
elapsed = float(result.get('elapsed', 0))
if elapsed < 4.0 or elapsed > 20.0:
    raise SystemExit(f'unremovable stale lock wait was not bounded as expected: {elapsed}s')
print(f"unremovable_stale_lock_failure=pass elapsed={elapsed}s")
PY
lock_worker verify-unremovable
echo 'Migrator readiness runtime: PASS'
