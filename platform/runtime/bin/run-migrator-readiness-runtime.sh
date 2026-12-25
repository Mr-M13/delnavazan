#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for ORP-DATA-001 migration readiness and recovery.
# Synthetic local data only; no provider, payment or production contact.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
dzn_wp_env DZN_MIGRATOR_READINESS_RUNTIME=authority -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/migrator-readiness-runtime.php" --user=1
echo 'Migrator readiness runtime: PASS'
