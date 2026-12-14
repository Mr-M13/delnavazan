#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for direct (no-intro) Term renewal.
# Synthetic local data only; no live Stripe or Google provider call is made.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"

"$bin/run-fresh-install.sh"
"$bin/provision-direct-term-actor.sh"
dzn_wp_env DZN_DIRECT_TERM_RUNTIME_TEST=fixture -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/direct-term-renewal-fixture.php" --user=1
dzn_wp_env DZN_DIRECT_TERM_RUNTIME_TEST=authority -- eval-file "$DZN_PLUGIN_SOURCE/platform/tests/direct-term-renewal-runtime.php" --user=1
echo 'Direct-term runtime: PASS'
