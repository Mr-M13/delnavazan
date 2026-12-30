#!/usr/bin/env bash
# Disposable MariaDB/WordPress two-connection proof for protected SMS error 114 recovery.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"
"$bin/run-fresh-install.sh"
plugin_root="$(dzn_plugin_source_from_worktree "$DZN_PLUGIN_WORKTREE")"
candidate_root="$(dirname "$plugin_root")"
payload="$candidate_root/deployment/qa/sms-provider-error-114-recovery.php"
[[ -f "$payload" ]] || { echo 'SMS 114 recovery payload missing from candidate workspace.' >&2; exit 1; }
runtime_payload="$DZN_WP_DIR/sms-provider-error-114-recovery-runtime-payload.php"
cp "$payload" "$runtime_payload"
trap 'rm -f "$runtime_payload"' EXIT
dzn_wp_env DZN_SMS114_RUNTIME=authority DZN_SMS114_RECOVERY_PAYLOAD=/var/www/html/sms-provider-error-114-recovery-runtime-payload.php -- eval-file "$plugin_root/tests/sms-provider-error-114-recovery-runtime.php" --user=1
echo 'SMS provider error 114 recovery runtime: PASS'
