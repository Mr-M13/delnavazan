#!/usr/bin/env bash
# Disposable WordPress/MariaDB regression for the Phase 5 Class/Term diagnostics.
# Synthetic local data only; it never contacts a provider, payment or mail service.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
dzn_wp_env DZN_RECORD_DIAGNOSTICS_RUNTIME=authority -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/record-diagnostics-runtime.php" --user=1
echo 'Record diagnostics runtime: PASS'
