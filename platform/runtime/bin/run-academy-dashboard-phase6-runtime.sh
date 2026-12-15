#!/usr/bin/env bash
# Disposable WordPress/MariaDB end-to-end regression for the Academy Dashboard Phase 6.
# Synthetic local data only; no provider, mail or payment network is contacted.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
dzn_wp_env DZN_ACADEMY_PHASE6_RUNTIME=authority -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/academy-dashboard-phase6-runtime.php" --user=1
echo 'Academy dashboard Phase 6 runtime: PASS'
