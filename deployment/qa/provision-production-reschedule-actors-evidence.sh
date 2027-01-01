#!/usr/bin/env bash
# Validate and sanitize combined provisioning stdout/stderr onto a closed evidence schema.
set -Eeuo pipefail
here="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"
exec php "$here/provision-production-reschedule-actors-evidence.php" "$@"
