#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for FIN-014 / ORP-REM-056 statement lifecycle,
# per-event TOM cashbook posting/reversal, rollback/retry and two-connection locking race.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"
plugin_tests="$DZN_PLUGIN_SOURCE/platform/tests"

"$bin/run-fresh-install.sh"
dzn_wp_env DZN_PHASE_2A2J_RUNTIME_TEST=fixture -- eval-file "$plugin_tests/phase-2a2j-fixture.php" --user=1
dzn_wp_env DZN_STATEMENT_LIFECYCLE_RUNTIME_TEST=authority -- eval-file "$plugin_tests/finance-statement-lifecycle-runtime.php" --user=1
echo 'Finance statement lifecycle runtime: PASS'
