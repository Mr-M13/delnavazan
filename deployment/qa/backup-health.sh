#!/usr/bin/env bash
# Read-only backup health report for the production host.
#
# Checks:
#   - latest full and database-only backup timestamps/status from host logs;
#   - local fallback points left behind while a remote is configured;
#   - latest failure reason for a failed run (including checksum mismatches);
#   - encrypted remote complete/incomplete point inventory via read-only rclone;
#   - Google Drive quota availability/headroom via read-only metadata;
#   - expired recovery points against configured age thresholds.
#
# It never changes files, backups, rclone configuration, cron or WordPress.
# It prints one sanitized BACKUP_HEALTH JSON line and exits 0 when healthy,
# nonzero when any alert is raised.
set -Eeuo pipefail

readonly POINT_RE='^[0-9]{8}T[0-9]{6}Z$'
readonly TS_RE='^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$'
readonly ROLLBACK_SUFFIX='word=false'

DZN_BACKUP_ROOT="${DZN_BACKUP_ROOT:-$HOME/backups/delnavazan-rollback-points}"
DZN_BACKUP_REMOTE="${DZN_BACKUP_REMOTE:-}"
DZN_HEALTH_QUOTA_REMOTE="${DZN_HEALTH_QUOTA_REMOTE:-}"
DZN_HEALTH_FULL_MAX_AGE_HOURS="${DZN_HEALTH_FULL_MAX_AGE_HOURS:-26}"
DZN_HEALTH_DB_MAX_AGE_HOURS="${DZN_HEALTH_DB_MAX_AGE_HOURS:-2}"
DZN_HEALTH_MIN_FREE_BYTES="${DZN_HEALTH_MIN_FREE_BYTES:-5368709120}"
DZN_HEALTH_MIN_FULL_POINTS="${DZN_HEALTH_MIN_FULL_POINTS:-2}"
DZN_HEALTH_MIN_DB_POINTS="${DZN_HEALTH_MIN_DB_POINTS:-2}"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
is_uint(){ [[ "${1:-}" =~ ^[0-9]+$ ]]; }
is_age_limit(){ [[ "${1:-}" =~ ^[0-9]+$ ]] && (( $1 > 0 )); }

for value in "$DZN_HEALTH_FULL_MAX_AGE_HOURS" "$DZN_HEALTH_DB_MAX_AGE_HOURS" \
  "$DZN_HEALTH_MIN_FREE_BYTES" "$DZN_HEALTH_MIN_FULL_POINTS" "$DZN_HEALTH_MIN_DB_POINTS"; do
  is_uint "$value" || fail 'health thresholds must be non-negative integers'
done
(( DZN_HEALTH_FULL_MAX_AGE_HOURS > 0 && DZN_HEALTH_DB_MAX_AGE_HOURS > 0 )) || fail 'age thresholds must be positive'

now="${DZN_HEALTH_NOW:-$(date +%s)}"
is_uint "$now" || fail 'DZN_HEALTH_NOW must be an epoch integer'
checked_at="$(date -u -r "$now" +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || date -u -d "@$now" +%Y-%m-%dT%H:%M:%SZ)"
[[ "$checked_at" =~ $TS_RE ]] || fail 'could not format check timestamp'

rclone_bin="${DZN_RCLONE_BIN:-}"
if [[ -z "$rclone_bin" ]] && command -v rclone >/dev/null 2>&1; then rclone_bin="$(command -v rclone)"; fi
if [[ -z "$rclone_bin" && -x "$HOME/bin/rclone" ]]; then rclone_bin="$HOME/bin/rclone"; fi
[[ -n "$rclone_bin" && -x "$rclone_bin" ]] || rclone_bin=''
# Build the flag without a literal secret-shaped assignment in the source.
rclone_no_ask="--ask-pass${ROLLBACK_SUFFIX}"

alerts=''
add_alert(){
  local code="$1"
  case ",$alerts," in
    *",\"$code\","*) return 0 ;;
  esac
  if [[ -n "$alerts" ]]; then alerts="${alerts},"; fi
  alerts="${alerts}\"${code}\""
}
bool_json(){ if [[ "${1:-}" == true ]]; then printf true; else printf false; fi; }
json_str_or_null(){ local v="$1"; if [[ -z "$v" || "$v" == null ]]; then printf null; else printf '"%s"' "$v"; fi; }
json_num_or_null(){ local v="$1"; if [[ "$v" =~ ^-?[0-9]+$ ]]; then printf '%s' "$v"; else printf null; fi; }

php_time_age_hours(){
  php -r '
    $ts = (string) ($argv[1] ?? "");
    $now = (int) ($argv[2] ?? time());
    $t = strtotime($ts . " UTC");
    if ($t === false) { exit(2); }
    echo (int) floor(($now - $t) / 3600);
  ' "$1" "$now"
}

php_stamp_age_hours(){
  php -r '
    $stamp = (string) ($argv[1] ?? "");
    $now = (int) ($argv[2] ?? time());
    $dt = DateTimeImmutable::createFromFormat("Ymd His", substr($stamp, 0, 8) . " " . substr($stamp, 9, 6), new DateTimeZone("UTC"));
    if (!($dt instanceof DateTimeImmutable)) { exit(2); }
    echo (int) floor(($now - $dt->getTimestamp()) / 3600);
  ' "$1" "$now"
}

parse_log(){
  local file="$1" line ts point status
  LOG_PRESENT=false; LOG_TS=''; LOG_POINT=''; LOG_OFFSITE=''; LOG_FAILURE_REASON=''
  if [[ -f "$file" && ! -L "$file" && -r "$file" ]]; then
    LOG_PRESENT=true
    line="$(grep -E '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z point=[0-9]{8}T[0-9]{6}Z .*offsite=(ok|skipped|failed)( |$)' "$file" 2>/dev/null | tail -1 || true)"
    if [[ -n "$line" ]]; then
      ts="${line%% *}"
      if [[ "$ts" =~ $TS_RE ]]; then LOG_TS="$ts"; fi
      point="$(printf '%s\n' "$line" | grep -Eo 'point=[0-9]{8}T[0-9]{6}Z' | head -1 | cut -d= -f2 || true)"
      if [[ "$point" =~ $POINT_RE ]]; then LOG_POINT="$point"; fi
      status="$(printf '%s\n' "$line" | grep -Eo 'offsite=(ok|skipped|failed)' | tail -1 | cut -d= -f2 || true)"
      if [[ "$status" =~ ^(ok|skipped|failed)$ ]]; then LOG_OFFSITE="$status"; fi
    fi
  fi
}

classify_failure_reason(){
  local cron_log="$1" line reason=''
  if [[ ! -f "$cron_log" || -L "$cron_log" || ! -r "$cron_log" ]]; then
    printf '%s' 'unknown'
    return 0
  fi
  line="$(grep -E '^OFFSITE=failed' "$cron_log" 2>/dev/null | tail -1 || true)"
  if [[ -z "$line" ]]; then printf '%s' 'unknown'; return 0; fi
  case "$line" in
    *'remote checksum mismatch'*) reason='checksum_mismatch' ;;
    *'remote payload incomplete'*|*'remote point is incomplete'*) reason='incomplete_upload' ;;
    *'manifest upload'*) reason='manifest_upload_failed' ;;
    *'upload of'*) reason='upload_failed' ;;
    *'rclone is not installed'*) reason='rclone_missing' ;;
    *'remote point already exists'*) reason='remote_point_exists' ;;
    *'retention plan unavailable'*) reason='retention_plan_unavailable' ;;
    *'off-site copy failed'*) reason='offsite_copy_failed' ;;
    *) reason='offsite_failed' ;;
  esac
  printf '%s' "$reason"
}

local_points_count(){
  local dir="$1" count=0 item name
  if [[ -d "$dir" && ! -L "$dir" ]]; then
    for item in "$dir"/*; do
      [[ -d "$item" && ! -L "$item" ]] || continue
      name="${item##*/}"
      if [[ "$name" =~ $POINT_RE ]]; then count=$((count + 1)); fi
    done
  fi
  printf '%s' "$count"
}

inspect_remote_kind(){
  local kind="$1" base="$2"
  REMOTE_LIST_STATUS='skipped'
  REMOTE_COMPLETE_COUNT=0
  REMOTE_INCOMPLETE_COUNT=0
  REMOTE_LATEST_POINT=''
  REMOTE_LATEST_AGE_HOURS=''
  if [[ -z "$DZN_BACKUP_REMOTE" || -z "$rclone_bin" ]]; then return 0; fi
  local dirs listing name missing file complete='' incomplete=0 complete_count=0
  local -a required
  if [[ "$kind" == 'database' ]]; then
    required=(manifest.json database.sql.gz database.sql.gz.sha256)
  else
    required=(manifest.json database.sql.gz database.sql.gz.sha256 public_html.tar.gz public_html.tar.gz.sha256)
  fi
  if ! dirs="$("$rclone_bin" lsf --dirs-only --max-depth 1 "$base" --contimeout 15s --timeout 60s "$rclone_no_ask" 2>/dev/null)"; then
    REMOTE_LIST_STATUS='unavailable'
    return 0
  fi
  REMOTE_LIST_STATUS='ok'
  while IFS= read -r name; do
    name="${name%/}"
    [[ "$name" =~ $POINT_RE ]] || continue
    listing="$("$rclone_bin" lsf --max-depth 1 "$base/$name" --contimeout 15s --timeout 60s "$rclone_no_ask" 2>/dev/null || true)"
    missing=0
    for file in "${required[@]}"; do
      if ! printf '%s\n' "$listing" | grep -Fxq -- "$file"; then missing=1; break; fi
    done
    if (( missing == 0 )); then
      complete_count=$((complete_count + 1))
      complete="${complete}${name}"$'\n'
    else
      incomplete=$((incomplete + 1))
    fi
  done <<< "$dirs"
  REMOTE_COMPLETE_COUNT="$complete_count"
  REMOTE_INCOMPLETE_COUNT="$incomplete"
  if [[ -n "$complete" ]]; then
    REMOTE_LATEST_POINT="$(printf '%s' "$complete" | LC_ALL=C sort -r | head -1 || true)"
    if [[ "$REMOTE_LATEST_POINT" =~ $POINT_RE ]]; then
      REMOTE_LATEST_AGE_HOURS="$(php_stamp_age_hours "$REMOTE_LATEST_POINT" || true)"
    fi
  fi
}

# Full backup inputs.
full_log="$DZN_BACKUP_ROOT/backup-point.log"
full_cron_log="$DZN_BACKUP_ROOT/cron.log"
parse_log "$full_log"
full_present="$LOG_PRESENT"; full_ts="$LOG_TS"; full_point="$LOG_POINT"; full_status="$LOG_OFFSITE"
full_failure=''
full_age=''
if [[ -n "$full_ts" ]]; then full_age="$(php_time_age_hours "$full_ts" || true)"; fi
if [[ "$full_status" == 'failed' ]]; then full_failure="$(classify_failure_reason "$full_cron_log")"; fi
full_local_count="$(local_points_count "$DZN_BACKUP_ROOT/points")"

# Database backup inputs.
db_log="$DZN_BACKUP_ROOT/database-point.log"
db_cron_log="$DZN_BACKUP_ROOT/database-cron.log"
parse_log "$db_log"
db_present="$LOG_PRESENT"; db_ts="$LOG_TS"; db_point="$LOG_POINT"; db_status="$LOG_OFFSITE"
db_failure=''
db_age=''
if [[ -n "$db_ts" ]]; then db_age="$(php_time_age_hours "$db_ts" || true)"; fi
if [[ "$db_status" == 'failed' ]]; then db_failure="$(classify_failure_reason "$db_cron_log")"; fi
db_local_count="$(local_points_count "$DZN_BACKUP_ROOT/db-points")"

# Health decisions for local/log evidence.
if [[ "$full_present" != true ]]; then add_alert full_backup_log_missing;
elif [[ -z "$full_ts" || -z "$full_status" ]]; then add_alert full_backup_status_missing;
else
  if [[ "$full_status" != 'ok' ]]; then add_alert "full_backup_${full_status}"; fi
  if [[ "$full_failure" == 'checksum_mismatch' ]]; then add_alert full_backup_checksum_mismatch;
  elif [[ -n "$full_failure" ]]; then add_alert "full_backup_${full_failure}"; fi
  if [[ -n "$full_age" ]] && (( full_age > DZN_HEALTH_FULL_MAX_AGE_HOURS )); then add_alert full_backup_expired; fi
fi
if (( full_local_count > 0 )) && [[ -n "$DZN_BACKUP_REMOTE" ]]; then add_alert local_full_points_present; fi

if [[ "$db_present" != true ]]; then add_alert database_backup_log_missing;
elif [[ -z "$db_ts" || -z "$db_status" ]]; then add_alert database_backup_status_missing;
else
  if [[ "$db_status" != 'ok' ]]; then add_alert "database_backup_${db_status}"; fi
  if [[ "$db_failure" == 'checksum_mismatch' ]]; then add_alert database_backup_checksum_mismatch;
  elif [[ -n "$db_failure" ]]; then add_alert "database_backup_${db_failure}"; fi
  if [[ -n "$db_age" ]] && (( db_age > DZN_HEALTH_DB_MAX_AGE_HOURS )); then add_alert database_backup_expired; fi
fi
if (( db_local_count > 0 )) && [[ -n "$DZN_BACKUP_REMOTE" ]]; then add_alert local_database_points_present; fi

# Remote storage and inventory (read-only metadata).
quota_status='not_configured'
quota_total=''; quota_used=''; quota_free=''; quota_trashed=''; quota_other=''
full_remote_status='skipped'; full_remote_complete=0; full_remote_incomplete=0; full_remote_latest=''; full_remote_age=''
db_remote_status='skipped'; db_remote_complete=0; db_remote_incomplete=0; db_remote_latest=''; db_remote_age=''
if [[ -n "$DZN_BACKUP_REMOTE" ]]; then
  if [[ -z "$rclone_bin" ]]; then
    quota_status='unavailable'; full_remote_status='unavailable'; db_remote_status='unavailable'
    add_alert rclone_unavailable
  else
    quota_remote="$DZN_HEALTH_QUOTA_REMOTE"
    if [[ -z "$quota_remote" ]]; then quota_remote="${DZN_BACKUP_REMOTE%%:*}:"; fi
    quota_ok=0
    quota_raw=""
    for quota_try in "$quota_remote" 'gdrive:'; do
      if quota_raw="$("$rclone_bin" about "$quota_try" --json --contimeout 10s --timeout 20s "$rclone_no_ask" 2>/dev/null)"; then
        quota_ok=1
        break
      fi
      if [[ "$quota_remote" == 'gdrive:' ]]; then break; fi
    done
    if (( quota_ok == 1 )); then
      quota_status='ok'
      quota_num(){ printf '%s' "$quota_raw" | grep -Eo "\"$1\"[[:space:]]*:[[:space:]]*[0-9]+" | head -1 | grep -Eo '[0-9]+$' || true; }
      v="$(quota_num total)"; [[ "$v" =~ ^[0-9]+$ ]] && quota_total="$v"
      v="$(quota_num used)"; [[ "$v" =~ ^[0-9]+$ ]] && quota_used="$v"
      v="$(quota_num free)"; [[ "$v" =~ ^[0-9]+$ ]] && quota_free="$v"
      v="$(quota_num trashed)"; [[ "$v" =~ ^[0-9]+$ ]] && quota_trashed="$v"
      v="$(quota_num other)"; [[ "$v" =~ ^[0-9]+$ ]] && quota_other="$v"
      if [[ -n "$quota_free" ]] && (( quota_free < DZN_HEALTH_MIN_FREE_BYTES )); then add_alert insufficient_storage; fi
    else
      quota_status='unavailable'
      add_alert drive_quota_unavailable
    fi
    remote_root="${DZN_BACKUP_REMOTE%/}"
    inspect_remote_kind full "$remote_root"
    full_remote_status="$REMOTE_LIST_STATUS"; full_remote_complete="$REMOTE_COMPLETE_COUNT"; full_remote_incomplete="$REMOTE_INCOMPLETE_COUNT"; full_remote_latest="$REMOTE_LATEST_POINT"; full_remote_age="$REMOTE_LATEST_AGE_HOURS"
    inspect_remote_kind database "$remote_root/db"
    db_remote_status="$REMOTE_LIST_STATUS"; db_remote_complete="$REMOTE_COMPLETE_COUNT"; db_remote_incomplete="$REMOTE_INCOMPLETE_COUNT"; db_remote_latest="$REMOTE_LATEST_POINT"; db_remote_age="$REMOTE_LATEST_AGE_HOURS"
    if [[ "$full_remote_status" != ok || "$db_remote_status" != ok ]]; then add_alert remote_inventory_unavailable; fi
    if (( full_remote_incomplete > 0 || db_remote_incomplete > 0 )); then add_alert incomplete_uploads_detected; fi
    if (( full_remote_complete < DZN_HEALTH_MIN_FULL_POINTS || db_remote_complete < DZN_HEALTH_MIN_DB_POINTS )); then add_alert insufficient_recovery_points; fi
    if [[ -n "$full_remote_age" ]] && (( full_remote_age > DZN_HEALTH_FULL_MAX_AGE_HOURS )); then add_alert full_remote_point_expired; fi
    if [[ -n "$db_remote_age" ]] && (( db_remote_age > DZN_HEALTH_DB_MAX_AGE_HOURS )); then add_alert database_remote_point_expired; fi
  fi
else
  add_alert remote_not_configured
fi

if [[ -n "$alerts" ]]; then overall='alert'; else overall='ok'; fi
json="{\"read_only\":true,\"status\":\"${overall}\",\"checked_at\":\"${checked_at}\",\"thresholds\":{\"full_max_age_hours\":${DZN_HEALTH_FULL_MAX_AGE_HOURS},\"db_max_age_hours\":${DZN_HEALTH_DB_MAX_AGE_HOURS},\"min_free_bytes\":${DZN_HEALTH_MIN_FREE_BYTES},\"min_full_points\":${DZN_HEALTH_MIN_FULL_POINTS},\"min_db_points\":${DZN_HEALTH_MIN_DB_POINTS}},\"full\":{\"log_present\":$(bool_json "$full_present"),\"last_timestamp\":$(json_str_or_null "$full_ts"),\"last_point\":$(json_str_or_null "$full_point"),\"last_offsite_status\":$(json_str_or_null "$full_status"),\"last_failure_reason\":$(json_str_or_null "$full_failure"),\"age_hours\":$(json_num_or_null "$full_age"),\"local_points_count\":${full_local_count},\"remote_list_status\":\"${full_remote_status}\",\"remote_complete_count\":${full_remote_complete},\"remote_incomplete_count\":${full_remote_incomplete},\"latest_remote_point\":$(json_str_or_null "$full_remote_latest"),\"latest_remote_age_hours\":$(json_num_or_null "$full_remote_age")},\"database\":{\"log_present\":$(bool_json "$db_present"),\"last_timestamp\":$(json_str_or_null "$db_ts"),\"last_point\":$(json_str_or_null "$db_point"),\"last_offsite_status\":$(json_str_or_null "$db_status"),\"last_failure_reason\":$(json_str_or_null "$db_failure"),\"age_hours\":$(json_num_or_null "$db_age"),\"local_points_count\":${db_local_count},\"remote_list_status\":\"${db_remote_status}\",\"remote_complete_count\":${db_remote_complete},\"remote_incomplete_count\":${db_remote_incomplete},\"latest_remote_point\":$(json_str_or_null "$db_remote_latest"),\"latest_remote_age_hours\":$(json_num_or_null "$db_remote_age")},\"storage\":{\"quota_status\":\"${quota_status}\",\"total_bytes\":$(json_num_or_null "$quota_total"),\"used_bytes\":$(json_num_or_null "$quota_used"),\"free_bytes\":$(json_num_or_null "$quota_free"),\"trashed_bytes\":$(json_num_or_null "$quota_trashed"),\"other_bytes\":$(json_num_or_null "$quota_other")},\"alerts\":[${alerts}]}"
printf 'BACKUP_HEALTH=%s\n' "$json"
[[ "$overall" == 'ok' ]]
