#!/usr/bin/env bash
# Read-only production release diagnostic. It never mutates production state.
set -Eeuo pipefail

readonly HOST="cp119.hosting-cloud.net"
readonly ROOT_REL="domains/delnavazan.com/public_html"
readonly SHA_RE='^[0-9a-f]{40}$'
readonly PHP_FILE="$(cd "$(dirname "$BASH_SOURCE")" && pwd)/production-release-diagnostic.php"
student_reference="${DZN_DIAGNOSTIC_STUDENT_REFERENCE:-}"
operator_user_id="${DZN_DIAGNOSTIC_OPERATOR_USER_ID:-}"
exposure_start_utc="${DZN_DIAGNOSTIC_EXPOSURE_START_UTC:-}"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
[[ $# == 1 && "$1" =~ $SHA_RE ]] || fail 'usage: production-release-diagnostic.sh <full-current-main-sha>'
[[ -z "$student_reference" || "$student_reference" =~ ^DZN-STU-[0-9]{6}$ ]] || fail 'DZN_DIAGNOSTIC_STUDENT_REFERENCE must be DZN-STU- followed by six digits'
[[ -z "$operator_user_id" || "$operator_user_id" =~ ^[1-9][0-9]{0,11}$ ]] || fail 'DZN_DIAGNOSTIC_OPERATOR_USER_ID must be a positive numeric WordPress user id'
[[ -z "$exposure_start_utc" || "$exposure_start_utc" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}[[:space:]][0-9]{2}:[0-9]{2}:[0-9]{2}$ ]] || fail 'DZN_DIAGNOSTIC_EXPOSURE_START_UTC must be UTC YYYY-MM-DD HH:MM:SS'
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
operator_user_id="${3:-}"
exposure_start_utc="${4:-}"
[[ "$student_reference" == "-" ]] && student_reference=""
[[ "$operator_user_id" == "-" ]] && operator_user_id=""
[[ "$exposure_start_utc" == "-" ]] && exposure_start_utc=""
[[ -z "$student_reference" || "$student_reference" =~ ^DZN-STU-[0-9]{6}$ ]] || { echo 'FAIL invalid student reference' >&2; exit 1; }
[[ -z "$operator_user_id" || "$operator_user_id" =~ ^[1-9][0-9]{0,11}$ ]] || { echo 'FAIL invalid operator user id' >&2; exit 1; }
[[ -z "$exposure_start_utc" || "$exposure_start_utc" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}[[:space:]][0-9]{2}:[0-9]{2}:[0-9]{2}$ ]] || { echo 'FAIL invalid exposure start' >&2; exit 1; }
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
state="$(DZN_DIAGNOSTIC_STUDENT_REFERENCE="$student_reference" DZN_DIAGNOSTIC_OPERATOR_USER_ID="$operator_user_id" DZN_DIAGNOSTIC_EXPOSURE_START_UTC="$exposure_start_utc" wp --path="$root" --skip-plugins --skip-themes "$cron_guard" eval "$eval_code")"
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

# BEGIN_BACKUP_PROBE
# Sanitized read-only backup/DR audit probe: metadata, allowlisted statuses and numeric
# counts only. Never emits secrets, tokens, option values, file contents, raw cron lines or
# paths; never mutates files, rclone remotes, cron, backups or WordPress.
backup_probe_root="${root:-$HOME/domains/delnavazan.com/public_html}"
backup_probe_home="$HOME"
backup_probe_file_meta() {
  local file="$1" mode="$2"
  BP_FILE_PRESENT=false; BP_FILE_MODE_OK=false; BP_FILE_BYTES=null; BP_FILE_SHA=null
  if [[ -f "$file" && ! -L "$file" ]]; then
    BP_FILE_PRESENT=true
    if find "$file" -maxdepth 0 -perm "$mode" -print 2>/dev/null | grep . >/dev/null; then BP_FILE_MODE_OK=true; fi
    local bytes; bytes="$(wc -c < "$file" 2>/dev/null | tr -d '[:space:]' || true)"
    if [[ "$bytes" =~ ^[0-9]+$ ]]; then BP_FILE_BYTES="$bytes"; fi
    local hash=""
    if command -v sha256sum >/dev/null 2>&1; then
      hash="$(sha256sum "$file" 2>/dev/null | awk 'NR==1{print $1}' || true)"
    elif command -v shasum >/dev/null 2>&1; then
      hash="$(shasum -a 256 "$file" 2>/dev/null | awk 'NR==1{print $1}' || true)"
    fi
    if [[ "$hash" =~ ^[0-9a-f]{64}$ ]]; then BP_FILE_SHA="\"${hash}\""; fi
  fi
}
backup_probe_dir_meta() {
  local dir="$1"
  BP_DIR_PRESENT=false; BP_DIR_ENTRIES=0; BP_DIR_BYTES=0
  if [[ -d "$dir" && ! -L "$dir" ]]; then
    BP_DIR_PRESENT=true
    local entries; entries="$(find "$dir" -mindepth 1 -maxdepth 1 2>/dev/null | wc -l | tr -d '[:space:]' || true)"
    if [[ "$entries" =~ ^[0-9]+$ ]]; then BP_DIR_ENTRIES="$entries"; fi
    local kb; kb="$(du -sk "$dir" 2>/dev/null | awk 'NR==1{print $1}' || true)"
    if [[ "$kb" =~ ^[0-9]+$ ]]; then BP_DIR_BYTES="$((kb * 1024))"; fi
  fi
}
backup_probe_file_du_bytes() {
  local path="$1"
  if [[ -e "$path" && ! -L "$path" ]]; then
    local kb; kb="$(du -sk "$path" 2>/dev/null | awk 'NR==1{print $1}' || true)"
    if [[ "$kb" =~ ^[0-9]+$ ]]; then printf '%s' "$((kb * 1024))"; return 0; fi
  fi
  printf '%s' null
}
backup_probe_log_count() {
  local file="$1" pattern="$2" count=0
  if [[ -f "$file" && -r "$file" ]]; then
    count="$(grep -Fc -- "$pattern" "$file" 2>/dev/null || true)"
  fi
  [[ "$count" =~ ^[0-9]+$ ]] || count=0
  printf '%s' "$count"
}

backup_probe_file_meta "$backup_probe_home/bin/dzn-backup-point.sh" 700
bp_backup_script_present=$BP_FILE_PRESENT
bp_backup_script_mode=$BP_FILE_MODE_OK
bp_backup_script_bytes=$BP_FILE_BYTES
bp_backup_script_sha=$BP_FILE_SHA
backup_probe_file_meta "$backup_probe_home/bin/dzn-restore-point.sh" 700
bp_restore_script_present=$BP_FILE_PRESENT
bp_restore_script_mode=$BP_FILE_MODE_OK
bp_restore_script_bytes=$BP_FILE_BYTES
bp_restore_script_sha=$BP_FILE_SHA
backup_probe_file_meta "$backup_probe_home/bin/dzn-backup-health.sh" 700
bp_health_script_present=$BP_FILE_PRESENT
bp_health_script_mode=$BP_FILE_MODE_OK
bp_health_script_bytes=$BP_FILE_BYTES
bp_health_script_sha=$BP_FILE_SHA
backup_probe_file_meta "$backup_probe_home/bin/dzn-upload-cutover-backup.sh" 700
bp_cutover_script_present=$BP_FILE_PRESENT
bp_cutover_script_mode=$BP_FILE_MODE_OK
bp_cutover_script_bytes=$BP_FILE_BYTES
bp_cutover_script_sha=$BP_FILE_SHA

bp_crontab_available=false
bp_crontab_ok=false
bp_cron_text=""
if command -v crontab >/dev/null 2>&1; then
  bp_crontab_available=true
  if crontab -l >/dev/null 2>&1; then
    bp_crontab_ok=true
    bp_cron_text="$(crontab -l 2>/dev/null | grep -Ev '^[[:space:]]*($|#)' || true)"
  fi
fi
bp_cron_count_text() {
  local count
  count="$(printf '%s\n' "$bp_cron_text" | grep -Fc -- "$1" || true)"
  [[ "$count" =~ ^[0-9]+$ ]] || count=0
  printf '%s' "$count"
}
bp_cron_backup_lines="$(bp_cron_count_text 'dzn-backup-point.sh')"
bp_cron_full_lines="$(bp_cron_count_text 'dzn-backup-point.sh" >> "$HOME/backups/delnavazan-rollback-points/cron.log"')"
bp_cron_db_lines="$(bp_cron_count_text 'dzn-backup-point.sh" --database-only')"
bp_cron_health_lines="$(bp_cron_count_text 'dzn-backup-health.sh')"
bp_cron_prune_lines="$(bp_cron_count_text 'prune-production-backups.sh')"
bp_cron_remote_env_lines="$(printf '%s\n' "$bp_cron_text" | grep -Ec '^[[:space:]]*(export[[:space:]]+)?DZN_BACKUP_REMOTE=' || true)"
[[ "$bp_cron_remote_env_lines" =~ ^[0-9]+$ ]] || bp_cron_remote_env_lines=0
bp_cron_schedule_expected=false
if printf '%s\n' "$bp_cron_text" | grep -Fx -- '7 3 * * * /bin/bash "$HOME/bin/dzn-backup-point.sh" >> "$HOME/backups/delnavazan-rollback-points/cron.log" 2>&1' >/dev/null; then
  bp_cron_schedule_expected=true
fi
bp_cron_db_schedule_expected=false
if printf '%s\n' "$bp_cron_text" | grep -Fx -- '23 * * * * /bin/bash "$HOME/bin/dzn-backup-point.sh" --database-only >> "$HOME/backups/delnavazan-rollback-points/database-cron.log" 2>&1' >/dev/null; then
  bp_cron_db_schedule_expected=true
fi
bp_cron_health_schedule_expected=false
if printf '%s\n' "$bp_cron_text" | grep -Fx -- '47 * * * * /bin/bash "$HOME/bin/dzn-backup-health.sh" >> "$HOME/backups/delnavazan-rollback-points/health.log" 2>&1' >/dev/null; then
  bp_cron_health_schedule_expected=true
fi
bp_cron_remote_canonical=false
if printf '%s\n' "$bp_cron_text" | grep -E '^[[:space:]]*(export[[:space:]]+)?DZN_BACKUP_REMOTE=rclone-crypt:delnavazan-rollback-points[[:space:]]*$' >/dev/null; then
  bp_cron_remote_canonical=true
fi

bp_rclone_available=false
bp_rclone_on_path=false
bp_rclone_home_bin=false
bp_rclone_bin=""
bp_rclone_version_json=null
bp_rclone_config_present=false
bp_rclone_config_mode=false
bp_rclone_config_bytes=null
bp_rclone_config_summary='{"parse_status":"unavailable"}'
bp_quota_status=unavailable
bp_quota_total=null; bp_quota_used=null; bp_quota_free=null; bp_quota_trashed=null; bp_quota_other=null
bp_canonical_list_status=unavailable
bp_remote_point_count=null
bp_remote_latest_point=null
bp_remote_recent_json='[]'
bp_remote_files_status=not_applicable
bp_remote_listing_json='{"parse_status":"not_applicable","files":{},"file_bytes":{},"total_bytes":null}'
bp_remote_manifest_json='{"status":"not_queried"}'
bp_canonical_size_status=unavailable
bp_canonical_object_count=null; bp_canonical_bytes=null
if command -v rclone >/dev/null 2>&1; then
  bp_rclone_on_path=true
  bp_rclone_bin="$(command -v rclone)"
fi
if [[ -x "$backup_probe_home/bin/rclone" ]]; then
  bp_rclone_home_bin=true
  if [[ -z "$bp_rclone_bin" ]]; then bp_rclone_bin="$backup_probe_home/bin/rclone"; fi
fi
if [[ -n "$bp_rclone_bin" ]]; then
  bp_rclone_available=true
  version="$("$bp_rclone_bin" version --config /dev/null --ask-password=false 2>/dev/null | awk 'NR==1{print $2}' || true)"
  if [[ "$version" =~ ^v[0-9][0-9A-Za-z._-]{0,31}$ ]]; then bp_rclone_version_json="\"${version}\""; fi
fi
backup_probe_file_meta "$backup_probe_home/.config/rclone/rclone.conf" 600
bp_rclone_config_present=$BP_FILE_PRESENT
bp_rclone_config_mode=$BP_FILE_MODE_OK
bp_rclone_config_bytes=$BP_FILE_BYTES
if [[ "$bp_rclone_config_present" == true ]]; then
  if command -v php >/dev/null 2>&1; then
    bp_rclone_config_summary="$(php -r '
      $file = (string) ($argv[1] ?? "");
      $out = array(
        "parse_status" => "unrecognized_or_encrypted",
        "gdrive_remote_present" => false,
        "gdrive_remote_type_drive" => false,
        "gdrive_remote_custom_client_configured" => false,
        "gdrive_remote_token_present" => false,
        "crypt_remote_present" => false,
        "crypt_remote_type_crypt" => false,
        "crypt_remote_filename_encryption_standard" => false,
        "crypt_remote_directory_encryption" => false,
        "crypt_remote_references_gdrive" => false,
      );
      if (is_file($file) && !is_link($file) && is_readable($file)) {
        $fh = @fopen($file, "rb");
        if (is_resource($fh)) {
          $section = null;
          $sawSection = false;
          while (($line = fgets($fh)) !== false) {
            $line = trim($line);
            if ($line === "" || $line[0] === ";" || $line[0] === "#") continue;
            if (preg_match("/^\[([^\]]{1,64})\]$/", $line, $match) === 1) {
              $section = strtolower(trim($match[1]));
              $sawSection = true;
              if ($section === "gdrive") $out["gdrive_remote_present"] = true;
              if ($section === "rclone-crypt") $out["crypt_remote_present"] = true;
              continue;
            }
            if ($section === null) continue;
            $equal = strpos($line, "=");
            if ($equal === false) continue;
            $key = strtolower(trim(substr($line, 0, $equal)));
            $value = trim(substr($line, $equal + 1));
            if (preg_match("/^[a-z0-9_-]{1,64}$/", $key) !== 1) continue;
            if ($section === "gdrive") {
              if ($key === "type" && strtolower($value) === "drive") $out["gdrive_remote_type_drive"] = true;
              if ($key === "client_id" && $value !== "") $out["gdrive_remote_custom_client_configured"] = true;
              if ($key === "token" && $value !== "") $out["gdrive_remote_token_present"] = true;
            } elseif ($section === "rclone-crypt") {
              if ($key === "type" && strtolower($value) === "crypt") $out["crypt_remote_type_crypt"] = true;
              if ($key === "filename_encryption" && strtolower($value) === "standard") $out["crypt_remote_filename_encryption_standard"] = true;
              if ($key === "directory_name_encryption" && strtolower($value) === "true") $out["crypt_remote_directory_encryption"] = true;
              if ($key === "remote" && strpos($value, "gdrive:") === 0) $out["crypt_remote_references_gdrive"] = true;
            }
          }
          fclose($fh);
          if ($sawSection) $out["parse_status"] = "parsed";
        }
      }
      echo json_encode($out, JSON_UNESCAPED_SLASHES);
    ' "$backup_probe_home/.config/rclone/rclone.conf" 2>/dev/null || true)"
  else
    bp_rclone_config_summary='{"parse_status":"php_unavailable"}'
  fi
  if ! [[ "$bp_rclone_config_summary" =~ ^\{.*\}$ ]] || [[ "$bp_rclone_config_summary" == *$'\n'* ]]; then
    bp_rclone_config_summary='{"parse_status":"unavailable"}'
  fi
fi
bp_remote_db_list_status=not_queried; bp_remote_db_point_count=0; bp_remote_db_latest_point=null; bp_remote_db_latest_files_status=not_queried; bp_remote_db_latest_files_ok=false
bp_remote_cutover_list_status=not_queried; bp_remote_cutover_point_count=0; bp_remote_cutover_latest_point=null; bp_remote_cutover_latest_files_status=not_queried; bp_remote_cutover_latest_files_ok=false
if [[ -n "$bp_rclone_bin" ]]; then
  if [[ "$bp_rclone_config_present" != true ]] || ! grep -Fq '"gdrive_remote_present":true' <<< "$bp_rclone_config_summary"; then
    bp_quota_status=not_configured
  else
    bp_about_raw=""
    if bp_about_raw="$("$bp_rclone_bin" about gdrive: --json --contimeout 10s --timeout 20s --ask-password=false 2>/dev/null)"; then
      bp_quota_status=ok
      bp_quota_json_num() {
        printf '%s' "$bp_about_raw" | grep -Eo "\"$1\"[[:space:]]*:[[:space:]]*[0-9]+" | head -1 | grep -Eo '[0-9]+$' || true
      }
      qt="$(bp_quota_json_num total)"; [[ "$qt" =~ ^[0-9]+$ ]] && bp_quota_total="$qt"
      qu="$(bp_quota_json_num used)"; [[ "$qu" =~ ^[0-9]+$ ]] && bp_quota_used="$qu"
      qf="$(bp_quota_json_num free)"; [[ "$qf" =~ ^[0-9]+$ ]] && bp_quota_free="$qf"
      qtr="$(bp_quota_json_num trashed)"; [[ "$qtr" =~ ^[0-9]+$ ]] && bp_quota_trashed="$qtr"
      qo="$(bp_quota_json_num other)"; [[ "$qo" =~ ^[0-9]+$ ]] && bp_quota_other="$qo"
    fi
  fi
  if [[ "$bp_rclone_config_present" != true ]] || ! grep -Fq '"crypt_remote_present":true' <<< "$bp_rclone_config_summary"; then
    bp_canonical_list_status=not_configured
  else
    bp_lsf_raw=""
    if bp_lsf_raw="$("$bp_rclone_bin" lsf --dirs-only --max-depth 1 'rclone-crypt:delnavazan-rollback-points' --contimeout 10s --timeout 30s --ask-password=false 2>/dev/null)"; then
      bp_canonical_list_status=ok
      bp_points_listing=""
      while IFS= read -r bp_entry; do
        bp_entry="${bp_entry%/}"
        if [[ "$bp_entry" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then bp_points_listing="${bp_points_listing}${bp_entry}"$'\n'; fi
      done <<< "$bp_lsf_raw"
      bp_points_sorted="$(printf '%s' "$bp_points_listing" | LC_ALL=C sort || true)"
      bp_remote_point_count="$(printf '%s\n' "$bp_points_sorted" | grep -c . || true)"
      [[ "$bp_remote_point_count" =~ ^[0-9]+$ ]] || bp_remote_point_count=0
      bp_remote_latest="$(printf '%s\n' "$bp_points_sorted" | grep . | tail -1 || true)"
      if [[ "$bp_remote_latest" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then
        bp_remote_latest_point="\"${bp_remote_latest}\""
        bp_remote_recent=''
        for bp_entry in $(printf '%s\n' "$bp_points_sorted" | grep . | tail -10 || true); do
          if [[ -n "$bp_remote_recent" ]]; then bp_remote_recent="${bp_remote_recent},"; fi
          bp_remote_recent="${bp_remote_recent}\"${bp_entry}\""
        done
        bp_remote_recent_json="[${bp_remote_recent}]"
        bp_remote_target="rclone-crypt:delnavazan-rollback-points/${bp_remote_latest}"
        bp_lsjson_raw=""
        if bp_lsjson_raw="$("$bp_rclone_bin" lsjson --files-only --max-depth 1 "$bp_remote_target" --contimeout 10s --timeout 30s --ask-password=false 2>/dev/null)"; then
          bp_remote_files_status=ok
          bp_remote_listing_json="$(printf '%s' "$bp_lsjson_raw" | php -r '
            $rows = json_decode(stream_get_contents(STDIN), true);
            $expected = array("manifest.json", "database.sql.gz", "public_html.tar.gz", "database.sql.gz.sha256", "public_html.tar.gz.sha256");
            $present = array(); $sizes = array();
            foreach ($expected as $name) { $present[$name] = false; $sizes[$name] = null; }
            if (!is_array($rows)) {
              echo json_encode(array("parse_status" => "invalid_json", "files" => $present, "file_bytes" => $sizes, "total_bytes" => null), JSON_UNESCAPED_SLASHES);
              exit(0);
            }
            $total = 0;
            foreach ($rows as $row) {
              if (!is_array($row)) continue;
              $name = (string) ($row["Path"] ?? "");
              if (!array_key_exists($name, $present)) continue;
              $present[$name] = true;
              $size = $row["Size"] ?? null;
              if (is_int($size) && $size >= 0) { $sizes[$name] = $size; $total += $size; }
            }
            echo json_encode(array("parse_status" => "ok", "files" => $present, "file_bytes" => $sizes, "total_bytes" => $total), JSON_UNESCAPED_SLASHES);
          ' 2>/dev/null || true)"
          if ! [[ "$bp_remote_listing_json" =~ ^\{.*\}$ ]] || [[ "$bp_remote_listing_json" == *$'\n'* ]]; then
            bp_remote_files_status=parse_failed
            bp_remote_listing_json='{"parse_status":"unavailable","files":{},"file_bytes":{},"total_bytes":null}'
          elif ! grep -Fq '"parse_status":"ok"' <<< "$bp_remote_listing_json"; then
            bp_remote_files_status=parse_failed
          fi
        else
          bp_remote_files_status=unavailable
        fi
        bp_manifest_raw=""
        if bp_manifest_raw="$("$bp_rclone_bin" cat "$bp_remote_target/manifest.json" --contimeout 10s --timeout 20s --ask-password=false 2>/dev/null)"; then
          bp_remote_manifest_json="$(printf '%s' "$bp_manifest_raw" | php -r '
            $latest = (string) ($argv[1] ?? "");
            $m = json_decode(stream_get_contents(STDIN), true);
            $out = array("status" => "invalid_json");
            if (is_array($m)) {
              $safe = static function ($v, $p) { return (is_string($v) && preg_match($p, $v) === 1) ? $v : null; };
              $uint = static function ($v) { return (is_int($v) && $v >= 0) ? $v : null; };
              $db = is_array($m["database"] ?? null) ? $m["database"] : array();
              $files = is_array($m["files"] ?? null) ? $m["files"] : array();
              $point = $safe($m["point"] ?? null, "/^[0-9]{8}T[0-9]{6}Z\z/D");
              $out = array(
                "status" => "ok",
                "point" => $point,
                "point_matches_directory" => ($point !== null && $latest !== "" && $point === $latest),
                "created_utc" => $safe($m["created_utc"] ?? null, "/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D"),
                "build_id" => $safe($m["build_id"] ?? null, "/^main-[0-9a-f]{12}\z/D"),
                "schema_version" => $safe($m["schema_version"] ?? null, "/^[0-9]{1,6}\z/D"),
                "retention_keep" => $uint($m["retention_keep"] ?? null),
                "environment" => $safe($m["environment"] ?? null, "/^(production|staging|local)\z/D"),
                "database_bytes" => $uint($db["bytes"] ?? null),
                "database_sha256" => $safe($db["sha256"] ?? null, "/^[0-9a-f]{64}\z/D"),
                "files_bytes" => $uint($files["bytes"] ?? null),
                "files_sha256" => $safe($files["sha256"] ?? null, "/^[0-9a-f]{64}\z/D"),
              );
            }
            echo json_encode($out, JSON_UNESCAPED_SLASHES);
          ' "$bp_remote_latest" 2>/dev/null || true)"
          if ! [[ "$bp_remote_manifest_json" =~ ^\{.*\}$ ]] || [[ "$bp_remote_manifest_json" == *$'\n'* ]]; then
            bp_remote_manifest_json='{"status":"unavailable"}'
          fi
        else
          bp_remote_manifest_json='{"status":"unavailable"}'
        fi
      fi
    fi
    bp_db_remote_latest=''
    if bp_db_lsf_raw="$("$bp_rclone_bin" lsf --dirs-only --max-depth 1 'rclone-crypt:delnavazan-rollback-points/db' --contimeout 10s --timeout 30s --ask-password=false 2>/dev/null)"; then
      bp_remote_db_list_status=ok
      bp_db_listing=""
      while IFS= read -r bp_entry; do
        bp_entry="${bp_entry%/}"
        if [[ "$bp_entry" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then bp_db_listing="${bp_db_listing}${bp_entry}"$'\n'; fi
      done <<< "$bp_db_lsf_raw"
      bp_db_sorted="$(printf '%s' "$bp_db_listing" | LC_ALL=C sort || true)"
      bp_remote_db_point_count="$(printf '%s\n' "$bp_db_sorted" | grep -c . || true)"
      [[ "$bp_remote_db_point_count" =~ ^[0-9]+$ ]] || bp_remote_db_point_count=0
      bp_db_remote_latest="$(printf '%s\n' "$bp_db_sorted" | grep . | tail -1 || true)"
      if [[ "$bp_db_remote_latest" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then
        bp_remote_db_latest_point="\"${bp_db_remote_latest}\""
        if bp_db_files="$("$bp_rclone_bin" lsf --max-depth 1 "rclone-crypt:delnavazan-rollback-points/db/${bp_db_remote_latest}" --contimeout 10s --timeout 30s --ask-password=false 2>/dev/null)"; then
          bp_remote_db_latest_files_status=ok
          if printf '%s\n' "$bp_db_files" | grep -Fxq manifest.json && printf '%s\n' "$bp_db_files" | grep -Fxq database.sql.gz && printf '%s\n' "$bp_db_files" | grep -Fxq database.sql.gz.sha256; then
            bp_remote_db_latest_files_ok=true
          fi
        else
          bp_remote_db_latest_files_status=unavailable
        fi
      fi
    else
      bp_remote_db_list_status=unavailable
    fi
    bp_cutover_remote_latest=''
    if bp_cut_lsf_raw="$("$bp_rclone_bin" lsf --dirs-only --max-depth 1 'rclone-crypt:delnavazan-rollback-points/cutover' --contimeout 10s --timeout 30s --ask-password=false 2>/dev/null)"; then
      bp_remote_cutover_list_status=ok
      bp_cut_listing=""
      while IFS= read -r bp_entry; do
        bp_entry="${bp_entry%/}"
        if [[ "$bp_entry" =~ ^[0-9]{8}T[0-9]{6}Z-[0-9]+-[0-9a-f]{40}$ ]]; then bp_cut_listing="${bp_cut_listing}${bp_entry}"$'\n'; fi
      done <<< "$bp_cut_lsf_raw"
      bp_cut_sorted="$(printf '%s' "$bp_cut_listing" | LC_ALL=C sort || true)"
      bp_remote_cutover_point_count="$(printf '%s\n' "$bp_cut_sorted" | grep -c . || true)"
      [[ "$bp_remote_cutover_point_count" =~ ^[0-9]+$ ]] || bp_remote_cutover_point_count=0
      bp_cutover_remote_latest="$(printf '%s\n' "$bp_cut_sorted" | grep . | tail -1 || true)"
      if [[ "$bp_cutover_remote_latest" =~ ^[0-9]{8}T[0-9]{6}Z-[0-9]+-[0-9a-f]{40}$ ]]; then
        bp_remote_cutover_latest_point="\"${bp_cutover_remote_latest}\""
        if bp_cut_files="$("$bp_rclone_bin" lsf --max-depth 1 "rclone-crypt:delnavazan-rollback-points/cutover/${bp_cutover_remote_latest}" --contimeout 10s --timeout 30s --ask-password=false 2>/dev/null)"; then
          bp_remote_cutover_latest_files_status=ok
          if printf '%s\n' "$bp_cut_files" | grep -Fxq manifest.json && printf '%s\n' "$bp_cut_files" | grep -Fxq database.sql && printf '%s\n' "$bp_cut_files" | grep -Fxq application-files.tar.gz && printf '%s\n' "$bp_cut_files" | grep -Fxq before.json && printf '%s\n' "$bp_cut_files" | grep -Fxq deployment.json; then
            bp_remote_cutover_latest_files_ok=true
          fi
        else
          bp_remote_cutover_latest_files_status=unavailable
        fi
      fi
    else
      bp_remote_cutover_list_status=unavailable
    fi
    bp_size_raw=""
    if bp_size_raw="$("$bp_rclone_bin" size 'rclone-crypt:delnavazan-rollback-points' --json --contimeout 10s --timeout 30s --ask-password=false 2>/dev/null)"; then
      bp_canonical_size_status=ok
      bp_size_num() {
        printf '%s' "$bp_size_raw" | grep -Eo "\"$1\"[[:space:]]*:[[:space:]]*[0-9]+" | head -1 | grep -Eo '[0-9]+$' || true
      }
      size_count="$(bp_size_num count)"; [[ "$size_count" =~ ^[0-9]+$ ]] && bp_canonical_object_count="$size_count"
      size_bytes="$(bp_size_num bytes)"; [[ "$size_bytes" =~ ^[0-9]+$ ]] && bp_canonical_bytes="$size_bytes"
    fi
  fi
fi

backup_probe_dir_meta "$backup_probe_home/backups/delnavazan-rollback-points"
bp_backup_root_present=$BP_DIR_PRESENT
bp_backup_root_mode=false
if [[ "$bp_backup_root_present" == true ]]; then
  if find "$backup_probe_home/backups/delnavazan-rollback-points" -maxdepth 0 -perm 700 -print 2>/dev/null | grep . >/dev/null; then bp_backup_root_mode=true; fi
fi
backup_probe_dir_meta "$backup_probe_home/backups/delnavazan-rollback-points/points"
bp_points_dir_present=$BP_DIR_PRESENT
bp_local_points_bytes=$BP_DIR_BYTES
bp_local_points_count=0
bp_local_latest_json=null
bp_local_recent_json='[]'
bp_local_point_names=""
if [[ "$bp_points_dir_present" == true ]]; then
  for bp_point_dir in "$backup_probe_home/backups/delnavazan-rollback-points/points"/*; do
    [[ -d "$bp_point_dir" ]] || continue
    bp_point_name="${bp_point_dir##*/}"
    if [[ "$bp_point_name" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then bp_local_point_names="${bp_local_point_names}${bp_point_name}"$'\n'; fi
  done
fi
bp_local_sorted="$(printf '%s' "$bp_local_point_names" | LC_ALL=C sort || true)"
bp_local_points_count="$(printf '%s\n' "$bp_local_sorted" | grep -c . || true)"
[[ "$bp_local_points_count" =~ ^[0-9]+$ ]] || bp_local_points_count=0
bp_local_latest="$(printf '%s\n' "$bp_local_sorted" | grep . | tail -1 || true)"
if [[ "$bp_local_latest" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then
  bp_local_latest_json="\"${bp_local_latest}\""
  bp_local_recent=''
  for bp_point_name in $(printf '%s\n' "$bp_local_sorted" | grep . | tail -10 || true); do
    if [[ -n "$bp_local_recent" ]]; then bp_local_recent="${bp_local_recent},"; fi
    bp_local_recent="${bp_local_recent}\"${bp_point_name}\""
  done
  bp_local_recent_json="[${bp_local_recent}]"
fi
bp_manifest_json='{"status":"no_local_point"}'
if [[ "$bp_local_latest_json" != null ]] && command -v php >/dev/null 2>&1; then
  bp_manifest_json="$(php -r '
    $dir = (string) ($argv[1] ?? "");
    $file = $dir . "/manifest.json";
    $out = array("status" => "absent");
    if (is_file($file) && !is_link($file)) {
      $raw = @file_get_contents($file);
      $m = is_string($raw) ? json_decode($raw, true) : null;
      if (is_array($m)) {
        $safe = static function ($v, $p) { return (is_string($v) && preg_match($p, $v) === 1) ? $v : null; };
        $uint = static function ($v) { return (is_int($v) && $v >= 0) ? $v : null; };
        $expected = array("manifest.json", "database.sql.gz", "public_html.tar.gz", "database.sql.gz.sha256", "public_html.tar.gz.sha256");
        $presence = array();
        foreach ($expected as $f) { $path = $dir . "/" . $f; $presence[$f] = is_file($path) && !is_link($path) && is_readable($path); }
        $db = is_array($m["database"] ?? null) ? $m["database"] : array();
        $files = is_array($m["files"] ?? null) ? $m["files"] : array();
        $out = array(
          "status" => "ok",
          "point" => $safe($m["point"] ?? null, "/^[0-9]{8}T[0-9]{6}Z\z/D"),
          "created_utc" => $safe($m["created_utc"] ?? null, "/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D"),
          "build_id" => $safe($m["build_id"] ?? null, "/^main-[0-9a-f]{12}\z/D"),
          "schema_version" => $safe($m["schema_version"] ?? null, "/^[0-9]{1,6}\z/D"),
          "retention_keep" => $uint($m["retention_keep"] ?? null),
          "environment" => $safe($m["environment"] ?? null, "/^(production|staging|local)\z/D"),
          "database_bytes" => $uint($db["bytes"] ?? null),
          "database_sha256" => $safe($db["sha256"] ?? null, "/^[0-9a-f]{64}\z/D"),
          "files_bytes" => $uint($files["bytes"] ?? null),
          "files_sha256" => $safe($files["sha256"] ?? null, "/^[0-9a-f]{64}\z/D"),
          "files_present" => $presence,
        );
      } else {
        $out = array("status" => "invalid_json");
      }
    }
    echo json_encode($out, JSON_UNESCAPED_SLASHES);
  ' "$backup_probe_home/backups/delnavazan-rollback-points/points/$bp_local_latest" 2>/dev/null || true)"
  if ! [[ "$bp_manifest_json" =~ ^\{.*\}$ ]] || [[ "$bp_manifest_json" == *$'\n'* ]]; then
    bp_manifest_json='{"status":"unavailable"}'
  fi
fi

bp_backup_log="$backup_probe_home/backups/delnavazan-rollback-points/backup-point.log"
bp_backup_log_present=false
if [[ -f "$bp_backup_log" && ! -L "$bp_backup_log" ]]; then bp_backup_log_present=true; fi
bp_backup_log_rollback="$(backup_probe_log_count "$bp_backup_log" 'ROLLBACK_POINT=ok')"
bp_backup_log_skip="$(backup_probe_log_count "$bp_backup_log" 'OFFSITE=skipped')"
bp_backup_log_ok="$(backup_probe_log_count "$bp_backup_log" 'OFFSITE=ok')"
bp_backup_log_failed="$(backup_probe_log_count "$bp_backup_log" 'OFFSITE=failed')"
bp_backup_log_last_ts=null
bp_backup_log_last_offsite=null
if [[ "$bp_backup_log_present" == true ]]; then
  bp_ts="$(grep -Eo '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z' "$bp_backup_log" 2>/dev/null | tail -1 || true)"
  if [[ "$bp_ts" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]]; then bp_backup_log_last_ts="\"${bp_ts}\""; fi
  bp_offsite="$(grep -Eo 'offsite=(ok|skipped|failed)' "$bp_backup_log" 2>/dev/null | tail -1 | sed 's/^offsite=//' || true)"
  if [[ "$bp_offsite" =~ ^(ok|skipped|failed)$ ]]; then bp_backup_log_last_offsite="\"${bp_offsite}\""; fi
fi
bp_cron_log="$backup_probe_home/backups/delnavazan-rollback-points/cron.log"
bp_cron_log_present=false
if [[ -f "$bp_cron_log" && ! -L "$bp_cron_log" ]]; then bp_cron_log_present=true; fi
bp_cron_log_rollback="$(backup_probe_log_count "$bp_cron_log" 'ROLLBACK_POINT=ok')"
bp_cron_log_skip="$(backup_probe_log_count "$bp_cron_log" 'OFFSITE=skipped')"
bp_cron_log_ok="$(backup_probe_log_count "$bp_cron_log" 'OFFSITE=ok')"
bp_cron_log_failed="$(backup_probe_log_count "$bp_cron_log" 'OFFSITE=failed')"
bp_cron_log_warn="$(backup_probe_log_count "$bp_cron_log" 'WARN')"
bp_cron_log_fail="$(backup_probe_log_count "$bp_cron_log" 'FAIL')"
bp_cron_log_fail_categories='{"wp_cli_or_tools_missing":0,"root_or_build_identity":0,"database_export":0,"file_archive_integrity":0,"offsite_copy_failure":0,"lock_or_workspace":0,"backup_root_config":0,"other":0}'
if [[ "$bp_cron_log_present" == true ]] && command -v php >/dev/null 2>&1; then
  bp_cron_log_fail_categories="$(php -r '
    $path = (string) ($argv[1] ?? "");
    $cats = array(
      "wp_cli_or_tools_missing" => 0,
      "root_or_build_identity" => 0,
      "database_export" => 0,
      "file_archive_integrity" => 0,
      "offsite_copy_failure" => 0,
      "lock_or_workspace" => 0,
      "backup_root_config" => 0,
      "other" => 0,
    );
    $fh = @fopen($path, "rb");
    if (is_resource($fh)) {
      while (($line = fgets($fh)) !== false) {
        if (strpos($line, "FAIL") === false) continue;
        if (preg_match("/WP-CLI is required|gzip is required|tar is required|no SHA-256 tool is available/", $line) === 1) $cats["wp_cli_or_tools_missing"]++;
        elseif (preg_match("/expected WordPress root is unavailable|captured platform identity|captured plugin build|captured plugin schema|wp_get_environment_type\(\)|deployed build identity|dzn_platform_schema_version|deployed Platform schema constant/", $line) === 1) $cats["root_or_build_identity"]++;
        elseif (preg_match("/database |direct database |database credentials|database host|database name|database password|database socket|database transport|database user/", $line) === 1) $cats["database_export"]++;
        elseif (preg_match("/file archive|theme static probe|archive is missing|checksum sidecar|SHA-256 mismatch|gzip integrity/", $line) === 1) $cats["file_archive_integrity"]++;
        elseif (preg_match("/off-site copy failed|OFFSITE=failed|upload of|manifest upload|remote point is incomplete|remote payload incomplete|remote checksum mismatch|remote point already exists|rclone is not installed|retention plan unavailable|local sha256 unavailable/", $line) === 1) $cats["offsite_copy_failure"]++;
        elseif (preg_match("/cannot open the run lock|could not create the rollback-point workspace|could not derive a UTC point name|could not publish the rollback point/", $line) === 1) $cats["lock_or_workspace"]++;
        elseif (preg_match("/DZN_BACKUP_ROOT must|backup root is unavailable/", $line) === 1) $cats["backup_root_config"]++;
        else $cats["other"]++;
      }
      fclose($fh);
    }
    echo json_encode($cats, JSON_UNESCAPED_SLASHES);
  ' "$bp_cron_log" 2>/dev/null || true)"
  if ! [[ "$bp_cron_log_fail_categories" =~ ^\{.*\}$ ]] || [[ "$bp_cron_log_fail_categories" == *$'\n'* ]]; then
    bp_cron_log_fail_categories='{"wp_cli_or_tools_missing":0,"root_or_build_identity":0,"database_export":0,"file_archive_integrity":0,"offsite_copy_failure":0,"lock_or_workspace":0,"backup_root_config":0,"other":0}'
  fi
fi

backup_probe_dir_meta "$backup_probe_home/backups/delnavazan-production-cutover"
bp_cutover_present=$BP_DIR_PRESENT
bp_cutover_entries=$BP_DIR_ENTRIES
bp_cutover_bytes=$BP_DIR_BYTES
bp_cutover_complete=0
bp_cutover_latest=null
if [[ "$bp_cutover_present" == true ]]; then
  bp_cutover_names=""
  for bp_cut_dir in "$backup_probe_home/backups/delnavazan-production-cutover"/*; do
    [[ -d "$bp_cut_dir" ]] || continue
    bp_cut_name="${bp_cut_dir##*/}"
    if ! [[ "$bp_cut_name" =~ ^[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9._-]{1,80}$ ]]; then continue; fi
    if [[ -s "$bp_cut_dir/database.sql" ]] && { [[ -f "$bp_cut_dir/deployment.json" ]] || [[ -f "$bp_cut_dir/before.json" ]]; }; then
      bp_cutover_complete=$((bp_cutover_complete + 1))
      bp_cutover_names="${bp_cutover_names}${bp_cut_name}"$'\n'
    fi
  done
  bp_cut_latest="$(printf '%s' "$bp_cutover_names" | LC_ALL=C sort | grep . | tail -1 || true)"
  if [[ "$bp_cut_latest" =~ ^[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9._-]{1,80}$ ]]; then bp_cutover_latest="\"${bp_cut_latest}\""; fi
fi
bp_prune_script="$backup_probe_home/backups/delnavazan-production-cutover/prune-production-backups.sh"
bp_prune_script_present=false; bp_prune_script_bytes=null; bp_prune_script_sha=null
if [[ -f "$bp_prune_script" && ! -L "$bp_prune_script" ]]; then
  bp_prune_script_present=true
  bp_prune_bytes="$(wc -c < "$bp_prune_script" 2>/dev/null | tr -d '[:space:]' || true)"
  if [[ "$bp_prune_bytes" =~ ^[0-9]+$ ]]; then bp_prune_script_bytes="$bp_prune_bytes"; fi
  bp_prune_hash=""
  if command -v sha256sum >/dev/null 2>&1; then
    bp_prune_hash="$(sha256sum "$bp_prune_script" 2>/dev/null | awk 'NR==1{print $1}' || true)"
  elif command -v shasum >/dev/null 2>&1; then
    bp_prune_hash="$(shasum -a 256 "$bp_prune_script" 2>/dev/null | awk 'NR==1{print $1}' || true)"
  fi
  if [[ "$bp_prune_hash" =~ ^[0-9a-f]{64}$ ]]; then bp_prune_script_sha="\"${bp_prune_hash}\""; fi
fi
bp_prune_log="$backup_probe_home/backups/delnavazan-production-cutover/prune.log"
bp_prune_log_present=false; bp_prune_log_bytes=null
if [[ -f "$bp_prune_log" && ! -L "$bp_prune_log" ]]; then
  bp_prune_log_present=true
  bp_prune_log_size="$(wc -c < "$bp_prune_log" 2>/dev/null | tr -d '[:space:]' || true)"
  if [[ "$bp_prune_log_size" =~ ^[0-9]+$ ]]; then bp_prune_log_bytes="$bp_prune_log_size"; fi
fi
backup_probe_dir_meta "$backup_probe_home/softaculous_backups"
bp_soft_present=$BP_DIR_PRESENT
bp_soft_entries=$BP_DIR_ENTRIES
bp_soft_bytes=$BP_DIR_BYTES

backup_probe_dir_meta "$backup_probe_root/wp-content/updraft"
bp_updraft_wp_present=$BP_DIR_PRESENT; bp_updraft_wp_entries=$BP_DIR_ENTRIES; bp_updraft_wp_bytes=$BP_DIR_BYTES
backup_probe_dir_meta "$backup_probe_root/wp-content/uploads/updraft"
bp_updraft_uploads_present=$BP_DIR_PRESENT; bp_updraft_uploads_entries=$BP_DIR_ENTRIES; bp_updraft_uploads_bytes=$BP_DIR_BYTES
backup_probe_dir_meta "$backup_probe_root/wp-content/uploads/updraftplus"
bp_updraft_uploadsplus_present=$BP_DIR_PRESENT; bp_updraft_uploadsplus_entries=$BP_DIR_ENTRIES; bp_updraft_uploadsplus_bytes=$BP_DIR_BYTES

bp_disk_total=null; bp_disk_used=null; bp_disk_avail=null
bp_df="$(df -Pk "$backup_probe_home" 2>/dev/null | awk 'NR==2{print $2" "$3" "$4}' || true)"
read -r bp_df_total bp_df_used bp_df_avail <<< "$bp_df" || true
if [[ "${bp_df_total:-}" =~ ^[0-9]+$ ]] && [[ "${bp_df_used:-}" =~ ^[0-9]+$ ]] && [[ "${bp_df_avail:-}" =~ ^[0-9]+$ ]]; then
  bp_disk_total="$((bp_df_total * 1024))"
  bp_disk_used="$((bp_df_used * 1024))"
  bp_disk_avail="$((bp_df_avail * 1024))"
fi
bp_wp_tree_bytes="$(backup_probe_file_du_bytes "$backup_probe_root")"
bp_backups_dir_bytes="$(backup_probe_file_du_bytes "$backup_probe_home/backups")"

bp_health_log_present=false; bp_health_log_bytes=null
bp_health_log_summary='{"parse_status":"missing"}'
bp_health_log_file="$backup_probe_home/backups/delnavazan-rollback-points/health.log"
if [[ -f "$bp_health_log_file" && ! -L "$bp_health_log_file" ]]; then
  bp_health_log_present=true
  bp_health_log_bytes_raw="$(wc -c < "$bp_health_log_file" 2>/dev/null | tr -d '[:space:]' || true)"
  if [[ "$bp_health_log_bytes_raw" =~ ^[0-9]+$ ]]; then bp_health_log_bytes="$bp_health_log_bytes_raw"; fi
  if command -v php >/dev/null 2>&1; then
    bp_health_log_summary="$(php -r '
      $file = (string) ($argv[1] ?? "");
      $lines = @file($file, FILE_IGNORE_NEW_LINES);
      $line = "";
      if (is_array($lines)) {
        for ($i = count($lines) - 1; $i >= 0; $i--) {
          if (strpos($lines[$i], "BACKUP_HEALTH=") === 0) { $line = $lines[$i]; break; }
        }
      }
      if ($line === "") { echo json_encode(array("parse_status" => "missing"), JSON_UNESCAPED_SLASHES); exit(0); }
      $d = json_decode(substr($line, strlen("BACKUP_HEALTH=")), true);
      if (!is_array($d)) { echo json_encode(array("parse_status" => "invalid"), JSON_UNESCAPED_SLASHES); exit(0); }
      $alerts = array();
      if (is_array($d["alerts"] ?? null)) {
        foreach ($d["alerts"] as $a) {
          if (is_string($a) && preg_match("/^[a-z0-9_]{1,64}\z/D", $a) === 1) $alerts[] = $a;
        }
      }
      sort($alerts);
      $status = in_array($d["status"] ?? "", array("ok", "alert"), true) ? $d["status"] : "invalid";
      $checked = (is_string($d["checked_at"] ?? null) && preg_match("/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D", $d["checked_at"]) === 1) ? $d["checked_at"] : null;
      $full = is_array($d["full"] ?? null) ? $d["full"] : array();
      $db = is_array($d["database"] ?? null) ? $d["database"] : array();
      $storage = is_array($d["storage"] ?? null) ? $d["storage"] : array();
      $int = static function ($v) { return (is_int($v) && $v >= 0) ? $v : null; };
      $quota = in_array($storage["quota_status"] ?? "", array("ok", "unavailable", "not_configured"), true) ? $storage["quota_status"] : "unavailable";
      echo json_encode(array(
        "parse_status" => "ok",
        "status" => $status,
        "checked_at" => $checked,
        "alerts" => $alerts,
        "full_remote_complete_count" => $int($full["remote_complete_count"] ?? null),
        "database_remote_complete_count" => $int($db["remote_complete_count"] ?? null),
        "full_remote_incomplete_count" => $int($full["remote_incomplete_count"] ?? null),
        "database_remote_incomplete_count" => $int($db["remote_incomplete_count"] ?? null),
        "quota_status" => $quota,
        "quota_free_bytes" => $int($storage["free_bytes"] ?? null),
      ), JSON_UNESCAPED_SLASHES);
    ' "$bp_health_log_file" 2>/dev/null || true)"
    if ! [[ "$bp_health_log_summary" =~ ^\{.*\}$ ]] || [[ "$bp_health_log_summary" == *$'\n'* ]]; then
      bp_health_log_summary='{"parse_status":"unavailable"}'
    fi
  else
    bp_health_log_summary='{"parse_status":"php_unavailable"}'
  fi
fi

bp_bool() { if [[ "$1" == true ]]; then printf true; else printf false; fi; }
printf 'BACKUP_PROBE={"read_only":true,"remote_query_authority":"administrator_approved_2026-12-31_metadata_queries_with_oauth_refresh","canonical_tooling":{"backup_script":{"present":%s,"mode_700":%s,"bytes":%s,"sha256":%s},"restore_script":{"present":%s,"mode_700":%s,"bytes":%s,"sha256":%s},"health_script":{"present":%s,"mode_700":%s,"bytes":%s,"sha256":%s},"cutover_script":{"present":%s,"mode_700":%s,"bytes":%s,"sha256":%s}},"cron":{"crontab_command_available":%s,"crontab_list_succeeded":%s,"backup_point_line_count":%s,"backup_point_full_line_count":%s,"backup_point_db_line_count":%s,"backup_health_line_count":%s,"backup_point_schedule_expected":%s,"backup_point_db_schedule_expected":%s,"backup_health_schedule_expected":%s,"prune_production_backups_line_count":%s,"backup_remote_env_line_count":%s,"backup_remote_canonical_target_configured":%s},"database_remote":{"list_status":"%s","point_count":%s,"latest_point":%s,"latest_files_status":"%s","latest_files_ok":%s},"cutover_remote":{"list_status":"%s","point_count":%s,"latest_point":%s,"latest_files_status":"%s","latest_files_ok":%s},"health_log":{"present":%s,"bytes":%s,"summary":%s},"rclone":{"binary_available":%s,"binary_on_path":%s,"binary_in_home_bin":%s,"version":%s,"config_present":%s,"config_mode_600":%s,"config_bytes":%s,"config_summary":%s,"quota_status":"%s","quota_total_bytes":%s,"quota_used_bytes":%s,"quota_free_bytes":%s,"quota_trashed_bytes":%s,"quota_other_bytes":%s,"canonical_remote_list_status":"%s","canonical_remote_point_count":%s,"canonical_remote_latest_point":%s,"canonical_remote_recent_points":%s,"canonical_remote_latest_files_status":"%s","canonical_remote_latest_listing":%s,"canonical_remote_manifest":%s,"canonical_remote_size_status":"%s","canonical_remote_object_count":%s,"canonical_remote_bytes":%s},"local_backup_points":{"root_present":%s,"root_mode_700":%s,"points_dir_present":%s,"point_count":%s,"recent_points":%s,"latest_point":%s,"points_bytes":%s,"latest_manifest":%s},"backup_log":{"present":%s,"rollback_point_ok_count":%s,"offsite_skipped_count":%s,"offsite_ok_count":%s,"offsite_failed_count":%s,"last_entry_timestamp":%s,"last_offsite_status":%s},"cron_log":{"present":%s,"rollback_point_ok_count":%s,"offsite_skipped_count":%s,"offsite_ok_count":%s,"offsite_failed_count":%s,"warn_count":%s,"fail_count":%s,"fail_categories":%s},"production_cutover_backup":{"directory_present":%s,"entry_count":%s,"complete_preflight_count":%s,"latest_complete_preflight":%s,"bytes":%s,"prune_script_present":%s,"prune_script_bytes":%s,"prune_script_sha256":%s,"prune_log_present":%s,"prune_log_bytes":%s},"softaculous_backups":{"directory_present":%s,"entry_count":%s,"bytes":%s},"updraftplus_local_directories":{"wp_content_updraft":{"present":%s,"entry_count":%s,"bytes":%s},"uploads_updraft":{"present":%s,"entry_count":%s,"bytes":%s},"uploads_updraftplus":{"present":%s,"entry_count":%s,"bytes":%s}},"host_storage":{"disk_total_bytes":%s,"disk_used_bytes":%s,"disk_available_bytes":%s,"wordpress_tree_bytes":%s,"backups_directory_bytes":%s}}\n' \
  "$(bp_bool "$bp_backup_script_present")" "$(bp_bool "$bp_backup_script_mode")" "${bp_backup_script_bytes}" "${bp_backup_script_sha}" \
  "$(bp_bool "$bp_restore_script_present")" "$(bp_bool "$bp_restore_script_mode")" "${bp_restore_script_bytes}" "${bp_restore_script_sha}" \
  "$(bp_bool "$bp_health_script_present")" "$(bp_bool "$bp_health_script_mode")" "${bp_health_script_bytes}" "${bp_health_script_sha}" \
  "$(bp_bool "$bp_cutover_script_present")" "$(bp_bool "$bp_cutover_script_mode")" "${bp_cutover_script_bytes}" "${bp_cutover_script_sha}" \
  "$(bp_bool "$bp_crontab_available")" "$(bp_bool "$bp_crontab_ok")" "$bp_cron_backup_lines" "$bp_cron_full_lines" "$bp_cron_db_lines" "$bp_cron_health_lines" "$(bp_bool "$bp_cron_schedule_expected")" "$(bp_bool "$bp_cron_db_schedule_expected")" "$(bp_bool "$bp_cron_health_schedule_expected")" "$bp_cron_prune_lines" "$bp_cron_remote_env_lines" "$(bp_bool "$bp_cron_remote_canonical")" \
  "$bp_remote_db_list_status" "$bp_remote_db_point_count" "$bp_remote_db_latest_point" "$bp_remote_db_latest_files_status" "$(bp_bool "$bp_remote_db_latest_files_ok")" \
  "$bp_remote_cutover_list_status" "$bp_remote_cutover_point_count" "$bp_remote_cutover_latest_point" "$bp_remote_cutover_latest_files_status" "$(bp_bool "$bp_remote_cutover_latest_files_ok")" \
  "$(bp_bool "$bp_health_log_present")" "$bp_health_log_bytes" "$bp_health_log_summary" \
  "$(bp_bool "$bp_rclone_available")" "$(bp_bool "$bp_rclone_on_path")" "$(bp_bool "$bp_rclone_home_bin")" "$bp_rclone_version_json" "$(bp_bool "$bp_rclone_config_present")" "$(bp_bool "$bp_rclone_config_mode")" "$bp_rclone_config_bytes" "$bp_rclone_config_summary" \
  "$bp_quota_status" "$bp_quota_total" "$bp_quota_used" "$bp_quota_free" "$bp_quota_trashed" "$bp_quota_other" \
  "$bp_canonical_list_status" "$bp_remote_point_count" "$bp_remote_latest_point" "$bp_remote_recent_json" "$bp_remote_files_status" "$bp_remote_listing_json" "$bp_remote_manifest_json" \
  "$bp_canonical_size_status" "$bp_canonical_object_count" "$bp_canonical_bytes" \
  "$(bp_bool "$bp_backup_root_present")" "$(bp_bool "$bp_backup_root_mode")" "$(bp_bool "$bp_points_dir_present")" "$bp_local_points_count" "$bp_local_recent_json" "$bp_local_latest_json" "$bp_local_points_bytes" "$bp_manifest_json" \
  "$(bp_bool "$bp_backup_log_present")" "$bp_backup_log_rollback" "$bp_backup_log_skip" "$bp_backup_log_ok" "$bp_backup_log_failed" "$bp_backup_log_last_ts" "$bp_backup_log_last_offsite" \
  "$(bp_bool "$bp_cron_log_present")" "$bp_cron_log_rollback" "$bp_cron_log_skip" "$bp_cron_log_ok" "$bp_cron_log_failed" "$bp_cron_log_warn" "$bp_cron_log_fail" "$bp_cron_log_fail_categories" \
  "$(bp_bool "$bp_cutover_present")" "$bp_cutover_entries" "$bp_cutover_complete" "$bp_cutover_latest" "$bp_cutover_bytes" "$(bp_bool "$bp_prune_script_present")" "$bp_prune_script_bytes" "$bp_prune_script_sha" "$(bp_bool "$bp_prune_log_present")" "$bp_prune_log_bytes" \
  "$(bp_bool "$bp_soft_present")" "$bp_soft_entries" "$bp_soft_bytes" \
  "$(bp_bool "$bp_updraft_wp_present")" "$bp_updraft_wp_entries" "$bp_updraft_wp_bytes" \
  "$(bp_bool "$bp_updraft_uploads_present")" "$bp_updraft_uploads_entries" "$bp_updraft_uploads_bytes" \
  "$(bp_bool "$bp_updraft_uploadsplus_present")" "$bp_updraft_uploadsplus_entries" "$bp_updraft_uploadsplus_bytes" \
  "$bp_disk_total" "$bp_disk_used" "$bp_disk_avail" "$bp_wp_tree_bytes" "$bp_backups_dir_bytes"
# END_BACKUP_PROBE
REMOTE_TAIL
} | ssh -T "${PRODUCTION_SSH_USER}@${HOST}" bash -s -- "$ROOT_REL" "${student_reference:--}" "${operator_user_id:--}" "${exposure_start_utc:--}"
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
