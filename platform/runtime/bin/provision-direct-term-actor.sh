#!/usr/bin/env bash
# Controlled bootstrap/repair for the direct-Term automation identity.
# Synthetic/local runtime only. The principal is created by an explicit administrator
# (user 1) through the actor's provisioning entry point, never by ordinary runtime code.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"

dzn_wp_env DZN_DIRECT_TERM_ACTOR_BOOTSTRAP=1 -- eval 'Delnavazan\Platform\Core\Application\DirectTermSystemActor::provision();'
echo 'Direct-term automation identity: PASS'
