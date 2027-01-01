#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for ORP-SEC-013 least-privilege reschedule actor provisioning.
# Synthetic local data only; no provider, production or external contact.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
helper="$DZN_PLUGIN_SOURCE/platform/tests/reschedule-actor-provisioning-runtime.php"
# Kill the provisioning database session after provisional users are written; the process must
# not reconnect and replay writes outside its transaction, and the session must roll back.
if dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=connection_loss_attempt \
  -- eval-file "$helper" --user=1 >/dev/null 2>&1; then
  echo 'connection-loss provisioning attempt unexpectedly succeeded' >&2
  exit 1
fi
dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=connection_loss_verify \
  -- eval-file "$helper" --user=1
# Full real WordPress/MariaDB fixture (also proves a clean retry converges after the killed session).
dzn_wp_env DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME=authority \
  -- eval-file "$helper" --user=1
echo 'Reschedule actor provisioning runtime: PASS'
