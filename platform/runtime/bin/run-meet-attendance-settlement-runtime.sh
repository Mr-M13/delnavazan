#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for ORP-CLS-001 standard Meet attendance settlement handoff.
# Synthetic local data only; no provider, mail or external network is contacted.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
"$bin/provision-post-intro-actor.sh"
dzn_wp_env DZN_PHASE_2A2J_RUNTIME_TEST=fixture DZN_PHASE_2A2J_SOURCE_COUNT=26 -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/phase-2a2j-fixture.php" --user=1
dzn_wp_env DZN_MEET_ATTENDANCE_SETTLEMENT_RUNTIME=authority -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/meet-attendance-settlement-runtime.php" --user=1
echo 'Meet attendance settlement runtime: PASS'
