#!/usr/bin/env bash
# Read-only production release diagnostic. It never mutates production state.
set -Eeuo pipefail

readonly HOST="cp119.hosting-cloud.net"
readonly ROOT_REL="domains/delnavazan.com/public_html"
readonly SHA_RE='^[0-9a-f]{40}$'
readonly PHP_FILE="$(cd "$(dirname "$BASH_SOURCE")" && pwd)/production-release-diagnostic.php"
student_reference="${DZN_DIAGNOSTIC_STUDENT_REFERENCE:-}"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
[[ $# == 1 && "$1" =~ $SHA_RE ]] || fail 'usage: production-release-diagnostic.sh <full-current-main-sha>'
[[ -z "$student_reference" || "$student_reference" =~ ^DZN-STU-[0-9]{6}$ ]] || fail 'DZN_DIAGNOSTIC_STUDENT_REFERENCE must be DZN-STU- followed by six digits'
: "${PRODUCTION_SSH_USER:?Set the protected production SSH user}"
[[ "$PRODUCTION_SSH_USER" =~ ^[A-Za-z0-9._-]+$ ]] || fail 'SSH username contains unsupported characters'
[[ -f "$PHP_FILE" ]] || fail 'diagnostic PHP payload is missing'

# Strip the opening tag; the remaining code is evaluated by WP-CLI on the production host.
code="$(tail -n +2 "$PHP_FILE" | base64 | tr -d '\n')"
[[ -n "$code" ]] || fail 'diagnostic PHP payload is empty'

# Read-only SSH invocation. A bounded retry is applied by the caller only for
# pre-connect transport failures (never authentication, host-key or remote
# script failures), because this payload is strictly read-only.
run_diagnostic_ssh(){
{
cat <<'REMOTE_HEAD'
set -Eeuo pipefail
root_rel="$1"
student_reference="${2:-}"
[[ -z "$student_reference" || "$student_reference" =~ ^DZN-STU-[0-9]{6}$ ]] || { echo 'FAIL invalid student reference' >&2; exit 1; }
[[ "$root_rel" == domains/delnavazan.com/public_html ]] || { echo 'FAIL invalid diagnostic target' >&2; exit 1; }
root="$HOME/$root_rel"
[[ -f "$root/wp-load.php" ]] || { echo 'FAIL expected WordPress root is unavailable' >&2; exit 1; }
command -v wp >/dev/null || { echo 'FAIL WP-CLI is required' >&2; exit 1; }

# WP-Cron is a core init hook and its shutdown callback can upgrade a versionless legacy cron
# option. Remove that process-local hook before WordPress loads without changing DISABLE_WP_CRON.
cron_guard="--exec=WP_CLI::add_wp_hook('pre_get_scheduled_event', static function (\$pre) { return \$pre !== null ? \$pre : (object) array('hook' => 'dzn_diagnostic_suppressed', 'timestamp' => PHP_INT_MAX, 'schedule' => false, 'args' => array()); }, 10, 1); WP_CLI::add_wp_hook('pre_get_ready_cron_jobs', static function (\$pre) { return \$pre !== null ? \$pre : array(); }, 10, 1); WP_CLI::add_wp_hook('muplugins_loaded', static function () { foreach (array('wp_cron', 'wp_schedule_update_checks', 'wp_schedule_delete_old_privacy_export_files', 'wp_schedule_personal_data_cleanup_requests') as \$callback) { remove_action('init', \$callback); } remove_action('shutdown', '_wp_cron'); });"
maintenance="inactive"
if wp --path="$root" --skip-plugins --skip-themes "$cron_guard" maintenance-mode is-active >/dev/null 2>&1; then
  maintenance="active"
fi
printf 'MAINTENANCE_MODE=%s\n' "$maintenance"
REMOTE_HEAD
printf "code='%s'\n" "$code"
cat <<'REMOTE_TAIL'
chunk_size=48000
code_count=$(( (${#code} + chunk_size - 1) / chunk_size ))
idx=1
offset=0
while (( offset < ${#code} )); do
  export "DZN_DIAGNOSTIC_CODE_${idx}=${code:offset:chunk_size}"
  offset=$((offset + chunk_size))
  idx=$((idx + 1))
done
export DZN_DIAGNOSTIC_CODE_COUNT="$code_count"
eval_code='eval(base64_decode(implode("", array_map(static fn($i) => getenv("DZN_DIAGNOSTIC_CODE_" . $i), range(1, (int) getenv("DZN_DIAGNOSTIC_CODE_COUNT"))))));'
state="$(DZN_DIAGNOSTIC_STUDENT_REFERENCE="$student_reference" wp --path="$root" --skip-plugins --skip-themes "$cron_guard" eval "$eval_code")"
printf 'RELEASE_DIAGNOSTIC=%s\n' "$state"

# BEGIN_RUNTIME_PROBE
# Sanitized runtime compatibility probe: read-only process names, CLI version and
# non-secret crontab counts only; never raw process arguments, cron lines or secrets.
runtime_php_bin="$(basename "$(command -v php 2>/dev/null || true)" 2>/dev/null || true)"
[[ "$runtime_php_bin" =~ ^[A-Za-z0-9._-]{1,64}$ ]] || runtime_php_bin="other"
runtime_php_version="$(php -r 'echo PHP_VERSION;' 2>/dev/null || true)"
[[ "$runtime_php_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || runtime_php_version="unknown"
handler_list="$(ps -eo comm= 2>/dev/null | awk '{print $1}' | grep -Eio '(lsphp|php-fpm|php-cgi|php)[0-9.]*' | tr '[:upper:]' '[:lower:]' | sort -u | head -20 || true)"
handler_json="["
handler_sep=""
while IFS= read -r handler_name; do
  [[ -n "$handler_name" ]] || continue
  [[ "$handler_name" =~ ^[a-z0-9._-]{1,64}$ ]] || continue
  handler_json="${handler_json}${handler_sep}\"${handler_name}\""
  handler_sep=","
done <<< "$handler_list"
handler_json="${handler_json}]"
crontab_command_available=false
crontab_list_succeeded=false
cron_noncomment_lines=0
cron_wp_cli_lines=0
cron_wp_cron_lines=0
if command -v crontab >/dev/null 2>&1; then
  crontab_command_available=true
  if crontab -l >/dev/null 2>&1; then
    crontab_list_succeeded=true
    cron_noncomment="$(crontab -l 2>/dev/null | grep -Ev '^[[:space:]]*($|#)' || true)"
    cron_noncomment_lines="$(printf '%s\n' "$cron_noncomment" | grep -c . || true)"
    cron_wp_cli_lines="$(printf '%s\n' "$cron_noncomment" | grep -Eic '(^|[/[:space:]])(wp|wp-cli)([[:space:]]|$)|wp-cli\.phar' || true)"
    cron_wp_cron_lines="$(printf '%s\n' "$cron_noncomment" | grep -Eic 'wp-cron\.php' || true)"
  fi
fi
[[ "$cron_noncomment_lines" =~ ^[0-9]+$ ]] || cron_noncomment_lines=0
[[ "$cron_wp_cli_lines" =~ ^[0-9]+$ ]] || cron_wp_cli_lines=0
[[ "$cron_wp_cron_lines" =~ ^[0-9]+$ ]] || cron_wp_cron_lines=0
printf 'RUNTIME_PROBE={"cli_php_bin":"%s","cli_php_version":"%s","web_handler_process_names":%s,"crontab_command_available":%s,"crontab_list_succeeded":%s,"cron_noncomment_lines":%s,"cron_wp_cli_lines":%s,"cron_wp_cron_lines":%s}\n' \
  "$runtime_php_bin" "$runtime_php_version" "$handler_json" "$crontab_command_available" "$crontab_list_succeeded" "$cron_noncomment_lines" "$cron_wp_cli_lines" "$cron_wp_cron_lines"
# END_RUNTIME_PROBE
REMOTE_TAIL
} | ssh -T "${PRODUCTION_SSH_USER}@${HOST}" bash -s -- "$ROOT_REL" "$student_reference"
}

attempt=1
max_attempts=2
while true; do
  stdout_file="$(mktemp)" || fail 'could not create diagnostic output buffer'
  stderr_file="$(mktemp)" || { rm -f "$stdout_file"; fail 'could not create diagnostic error buffer'; }
  status=0
  run_diagnostic_ssh >"$stdout_file" 2>"$stderr_file" || status=$?
  if (( status == 0 )); then
    cat "$stdout_file"
    rm -f "$stdout_file" "$stderr_file"
    break
  fi
  preconnect=0
  if grep -Eqi 'Connection timed out|Operation timed out|Connection refused|No route to host|Network is unreachable|Connection reset|kex_exchange_identification|Temporary failure in name resolution' "$stderr_file"; then
    preconnect=1
  fi
  if (( preconnect == 1 && attempt < max_attempts )); then
    printf 'WARN  read-only diagnostic SSH pre-connect failure (attempt %d/%d); retrying once after a short delay\n' "$attempt" "$max_attempts" >&2
    rm -f "$stdout_file" "$stderr_file"
    attempt=$((attempt + 1))
    sleep 5
    continue
  fi
  cat "$stderr_file" >&2
  rm -f "$stdout_file" "$stderr_file"
  fail "read-only production diagnostic SSH failed after $attempt attempt(s) (exit $status)"
done
