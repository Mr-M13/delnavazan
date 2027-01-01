#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for ORP-SEC-013 least-privilege reschedule actor provisioning.
# Synthetic local data only; no provider, production or external contact.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=authority \
  -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/reschedule-actor-provisioning-runtime.php" --user=1
echo 'Reschedule actor provisioning runtime: PASS'
