#!/usr/bin/env bash
# Disposable WordPress/MariaDB regression for the Academy dashboard snapshot SQL.
# Synthetic local data only; it never contacts a provider, payment or mail service.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
dzn_wp_env DZN_ACADEMY_SNAPSHOT_RUNTIME=authority -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/academy-snapshot-runtime.php" --user=1
echo 'Academy snapshot runtime: PASS'
