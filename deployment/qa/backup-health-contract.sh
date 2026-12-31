#!/usr/bin/env bash
# Offline contract for the read-only backup health monitor.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
health="$ROOT/deployment/qa/backup-health.sh"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
pass(){ printf 'PASS  %s\n' "$1"; }
sha256_of(){ if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | awk '{print $1}'; else shasum -a 256 "$1" | awk '{print $1}'; fi; }
snapshot_tree(){
  local base="$1" entry
  find "$base" -print | LC_ALL=C sort | while IFS= read -r entry; do
    if [[ -f "$entry" && ! -L "$entry" ]]; then
      printf 'F %s %s\n' "$entry" "$(sha256_of "$entry")"
    elif [[ -d "$entry" && ! -L "$entry" ]]; then
      printf 'D %s\n' "$entry"
    else
      printf 'O %s\n' "$entry"
    fi
  done
}
[[ -x "$health" ]] || fail 'backup-health.sh is missing or not executable'
bash -n "$health" || fail 'backup-health.sh shell syntax'
grep -Fq "BACKUP_HEALTH=" "$health" || fail 'health report JSON marker missing'
for forbidden in 'crontab -r' 'crontab -e' 'crontab -i' 'rclone copy ' 'rclone copyto ' 'rclone sync ' 'rclone move ' 'rclone delete ' 'rclone deletefile ' 'rclone mkdir ' 'rclone rmdirs ' 'rclone purge ' 'rclone cleanup ' 'rclone dedupe ' 'rclone touch ' 'rclone config create' 'rclone config delete' 'rclone config update' 'wp ' 'mysql ' 'mariadb '; do
  if grep -Fq -- "$forbidden" "$health"; then fail "health monitor must remain read-only: $forbidden"; fi
done
pass 'health monitor is present, read-only and has no mutation commands'
for needle in DZN_BACKUP_ROOT DZN_BACKUP_REMOTE DZN_HEALTH_FULL_MAX_AGE_HOURS DZN_HEALTH_DB_MAX_AGE_HOURS DZN_HEALTH_MIN_FREE_BYTES DZN_HEALTH_MIN_FULL_POINTS DZN_HEALTH_MIN_DB_POINTS DZN_HEALTH_QUOTA_REMOTE DZN_RCLONE_BIN DZN_HEALTH_NOW; do
  grep -Fq -- "$needle" "$health" || fail "health monitor missing documented config variable: $needle"
done
grep -Fq 'existing rclone.conf' "$health" || fail 'health monitor missing rclone OAuth token metadata caveat'
pass 'health monitor documents all thresholds, quota override and rclone token-refresh caveat'

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
home="$tmp/home"
root="$home/backups/delnavazan-rollback-points"
remote="$tmp/remote"
mkdir -p "$root/points" "$root/db-points" "$remote/test-remote" "$tmp/bin"
cat > "$tmp/bin/rclone" <<'STUB'
#!/usr/bin/env bash
set -Eeuo pipefail
root="${RCLONE_STUB_ROOT:?}"
cmd="${1:-}"; shift || true
map_path(){ printf '%s' "$root/${1#*:}"; }
case "$cmd" in
  about) printf '{"total":16106127360,"used":4000000000,"free":12106127360,"trashed":0,"other":0}\n' ;;
  lsf)
    dirs=0; path=''
    while [[ $# -gt 0 ]]; do
      case "$1" in
        --dirs-only) dirs=1; shift ;;
        --max-depth|--contimeout|--timeout) shift 2 ;;
        --ask-pass*) shift ;;
        *) path="$1"; shift ;;
      esac
    done
    target="$(map_path "$path")"
    [[ -d "$target" ]] || exit 3
    if (( dirs == 1 )); then
      find "$target" -mindepth 1 -maxdepth 1 -type d -exec basename {} \; | sort
    else
      find "$target" -mindepth 1 -maxdepth 1 -type f -exec basename {} \; | sort
    fi
    ;;
  *) exit 99 ;;
esac
STUB
chmod 755 "$tmp/bin/rclone"
make_full_point(){
  local stamp="$1"
  mkdir -p "$remote/test-remote/$stamp"
  for f in manifest.json database.sql.gz database.sql.gz.sha256 public_html.tar.gz public_html.tar.gz.sha256; do
    printf 'synthetic\n' > "$remote/test-remote/$stamp/$f"
  done
}
make_db_point(){
  local stamp="$1"
  mkdir -p "$remote/test-remote/db/$stamp"
  for f in manifest.json database.sql.gz database.sql.gz.sha256; do
    printf 'synthetic\n' > "$remote/test-remote/db/$stamp/$f"
  done
}
now="$(php -r 'echo strtotime("2026-12-31 06:00:00 UTC");')"
healthy_full="2026-12-31T05:30:00Z"
healthy_db="2026-12-31T05:20:00Z"
printf '%s point=20261231T053000Z kind=full build=main-aaaaaaaaaaaa schema=66 db_sha=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa files_sha=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb local_fallback_keep=2 offsite=ok duration_ms=1234 db_bytes=100 files_bytes=200\n' "$healthy_full" > "$root/backup-point.log"
printf '%s point=20261231T052000Z kind=database build=main-aaaaaaaaaaaa schema=66 db_sha=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa files_sha=not_applicable local_fallback_keep=2 offsite=ok duration_ms=500 db_bytes=100 files_bytes=0\n' "$healthy_db" > "$root/database-point.log"
printf 'ROLLBACK_POINT=ok\nOFFSITE=ok\n' > "$root/cron.log"
printf 'ROLLBACK_POINT=ok\nOFFSITE=ok\n' > "$root/database-cron.log"
make_full_point 20261230T030700Z
make_full_point 20261231T030700Z
make_db_point 20261231T042300Z
make_db_point 20261231T052300Z

run_health(){
  local out="$1"
  HOME="$home" DZN_BACKUP_ROOT="$root" DZN_BACKUP_REMOTE='rclone-crypt:test-remote' \
    DZN_RCLONE_BIN="$tmp/bin/rclone" RCLONE_STUB_ROOT="$remote" \
    DZN_HEALTH_NOW="$now" DZN_HEALTH_FULL_MAX_AGE_HOURS=26 DZN_HEALTH_DB_MAX_AGE_HOURS=2 \
    DZN_HEALTH_MIN_FREE_BYTES=5368709120 DZN_HEALTH_MIN_FULL_POINTS=2 DZN_HEALTH_MIN_DB_POINTS=2 \
    PATH="${HEALTH_PATH_PREFIX:-}$PATH" bash "$health" > "$out" 2>&1
}
{ snapshot_tree "$home"; snapshot_tree "$remote"; } > "$tmp/trees-before.snap"
if ! run_health "$tmp/healthy.out"; then
  fail "healthy fixture reported alerts: $(cat "$tmp/healthy.out")"
fi
{ snapshot_tree "$home"; snapshot_tree "$remote"; } > "$tmp/trees-after.snap"
[[ "$(cat "$tmp/trees-before.snap")" == "$(cat "$tmp/trees-after.snap")" ]] || fail 'healthy health run modified host or remote fixture trees'
pass 'healthy health run leaves host and remote fixture trees byte-identical including directory entries'
sed -n 's/^BACKUP_HEALTH=//p' "$tmp/healthy.out" > "$tmp/healthy.json"
[[ -s "$tmp/healthy.json" ]] || fail 'healthy health output missing JSON'
php -r '
  $d=json_decode((string)file_get_contents($argv[1]),true);
  if(!is_array($d)) exit(1);
  if(($d["read_only"]??false)!==true || ($d["status"]??"")!=="ok" || ($d["alerts"]??array("x"))!==array()) exit(2);
  if(($d["full"]["remote_complete_count"]??0)!==2 || ($d["database"]["remote_complete_count"]??0)!==2) exit(3);
  if(($d["storage"]["free_bytes"]??0)!==12106127360) exit(4);
' "$tmp/healthy.json" || fail 'healthy health report values wrong'
pass 'healthy fixture reports healthy remote inventories, quota and ages'

# Age parsing failure must fail closed with explicit alerts, not status ok.
fail_php="$tmp/fail-php"
mkdir -p "$fail_php"
printf '%s\n' '#!/usr/bin/env bash' 'exit 1' > "$fail_php/php"
chmod 755 "$fail_php/php"
rc=0
HEALTH_PATH_PREFIX="$fail_php:" run_health "$tmp/agefail.out" || rc=$?
unset HEALTH_PATH_PREFIX
[[ "$rc" != 0 ]] || fail 'age parsing failure exited healthy'
sed -n 's/^BACKUP_HEALTH=//p' "$tmp/agefail.out" > "$tmp/agefail.json"
php -r '
  $d=json_decode((string)file_get_contents($argv[1]),true);
  if(!is_array($d)) exit(1);
  if(($d["status"]??"")!=="alert") exit(2);
  $a=$d["alerts"]??array();
  foreach(array("full_age_unavailable","database_age_unavailable","full_remote_age_unavailable","database_remote_age_unavailable") as $needle){
    if(!in_array($needle,$a,true)) exit(3);
  }
' "$tmp/agefail.json" || fail "age parsing failure alerts missing: $(cat "$tmp/agefail.out")"
pass 'age parsing failure produces explicit age-unavailable alerts and nonzero exit'

# Alert fixture: stale full, failed DB checksum mismatch, local point, incomplete remote dir, small quota, insufficient points.
rm -rf "$remote/test-remote"
mkdir -p "$root/points/20261231T040000Z"
remote_old_full='2026-12-20T05:30:00Z'
remote_old_db='2026-12-20T05:00:00Z'
printf '%s point=20261220T053000Z kind=full build=main-aaaaaaaaaaaa schema=66 db_sha=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa files_sha=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb local_fallback_keep=2 offsite=ok duration_ms=10 db_bytes=1 files_bytes=1\n' "$remote_old_full" > "$root/backup-point.log"
printf '%s point=20261220T050000Z kind=database build=main-aaaaaaaaaaaa schema=66 db_sha=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa files_sha=not_applicable local_fallback_keep=2 offsite=failed duration_ms=10 db_bytes=1 files_bytes=0\n' "$remote_old_db" > "$root/database-point.log"
printf 'OFFSITE=failed (remote checksum mismatch for database.sql.gz) secret-checksum-marker\nPOINT=/home/delnavaz/backups/delnavazan-rollback-points/db-points/20261220T050000Z\nRETENTION kept=2 pruned=0 limit=2\nOFFSITE=failed\nFAIL  rollback point is valid locally but the off-site copy failed secret-cron-marker\n' > "$root/database-cron.log"
make_full_point 20261220T053000Z
make_db_point 20261220T050000Z
mkdir -p "$remote/test-remote/20261231T050000Z" "$remote/test-remote/db/20261231T050000Z"
printf 'partial\n' > "$remote/test-remote/20261231T050000Z/manifest.json"
printf 'partial\n' > "$remote/test-remote/db/20261231T050000Z/database.sql.gz"
# small quota fixture
cat > "$tmp/bin/rclone" <<'STUB'
#!/usr/bin/env bash
set -Eeuo pipefail
root="${RCLONE_STUB_ROOT:?}"
cmd="${1:-}"; shift || true
map_path(){ printf '%s' "$root/${1#*:}"; }
case "$cmd" in
  about) printf '{"total":16106127360,"used":16000000000,"free":106127360,"trashed":0,"other":0}\n' ;;
  lsf)
    dirs=0; path=''
    while [[ $# -gt 0 ]]; do
      case "$1" in --dirs-only) dirs=1; shift ;; --max-depth|--contimeout|--timeout) shift 2 ;; --ask-pass*) shift ;; *) path="$1"; shift ;; esac
    done
    target="$(map_path "$path")"; [[ -d "$target" ]] || exit 3
    if (( dirs == 1 )); then find "$target" -mindepth 1 -maxdepth 1 -type d -exec basename {} \; | sort; else find "$target" -mindepth 1 -maxdepth 1 -type f -exec basename {} \; | sort; fi ;;
  *) exit 99 ;;
esac
STUB
chmod 755 "$tmp/bin/rclone"
rc=0
run_health "$tmp/alert.out" || rc=$?
[[ "$rc" != 0 ]] || fail 'alert fixture unexpectedly exited healthy'
sed -n 's/^BACKUP_HEALTH=//p' "$tmp/alert.out" > "$tmp/alert.json"
for secret in 'secret-checksum-marker' 'secret-cron-marker'; do
  if grep -Fq "$secret" "$tmp/alert.out"; then fail "health monitor leaked raw log marker: $secret"; fi
done
php -r '
  $d=json_decode((string)file_get_contents($argv[1]),true);
  if(!is_array($d)) exit(1);
  if(($d["status"]??"")!=="alert") exit(2);
  $a=$d["alerts"]??array();
  foreach(array("full_backup_expired","database_backup_checksum_mismatch","local_full_points_present","incomplete_uploads_detected","insufficient_storage","insufficient_recovery_points","full_remote_point_expired","database_remote_point_expired") as $needle){
    if(!in_array($needle,$a,true)) exit(3);
  }
  if(($d["database"]["last_failure_reason"]??"")!=="checksum_mismatch") exit(4);
  if(($d["full"]["remote_incomplete_count"]??0)!==1 || ($d["database"]["remote_incomplete_count"]??0)!==1) exit(5);
' "$tmp/alert.json" || fail 'alert fixture report wrong: '"$(cat "$tmp/alert.out")"
pass 'alert fixture detects expiry, checksum mismatch, local fallback, incomplete uploads, storage and point-count deficits'

# Specific failure reasons remain classified even when the real script emits
# the plain OFFSITE=failed stdout summary line after the stderr reason line.
reason_cases='remote payload incomplete: database.sql.gz/database.sql.gz|incomplete_upload
manifest upload of 20261220T050000Z|manifest_upload_failed
rclone is not installed|rclone_missing
remote point already exists: 20261220T050000Z|remote_point_exists
cannot verify remote point absence: lsf exit 5|remote_absence_check_failed
local sha256 unavailable for database.sql.gz|local_hash_unavailable
retention plan unavailable; refusing unsafe prune|retention_plan_unavailable'
while IFS='|' read -r reason_line expected_reason; do
  [[ -n "$reason_line" ]] || continue
  printf 'OFFSITE=failed (%s)\nPOINT=/tmp/point\nRETENTION kept=2 pruned=0 limit=2\nOFFSITE=failed\nFAIL  rollback point is valid locally but the off-site copy failed\n' "$reason_line" > "$root/database-cron.log"
  rc=0
  run_health "$tmp/reason.out" || rc=$?
  [[ "$rc" != 0 ]] || fail "failure reason $expected_reason exited healthy"
  sed -n 's/^BACKUP_HEALTH=//p' "$tmp/reason.out" > "$tmp/reason.json"
  php -r '
    $d=json_decode((string)file_get_contents($argv[1]),true);
    $want=$argv[2];
    if(!is_array($d)) exit(1);
    if(($d["database"]["last_failure_reason"]??"")!==$want) exit(2);
    if(!in_array("database_backup_".$want,$d["alerts"]??array(),true)) exit(3);
  ' "$tmp/reason.json" "$expected_reason" || fail "failure reason classification wrong for $expected_reason: $(cat "$tmp/reason.out")"
done <<< "$reason_cases"
pass 'failure classification selects the specific reason line over the trailing plain OFFSITE=failed summary'

# Missing remote configuration is itself an alert.
rc=0
HOME="$home" DZN_BACKUP_ROOT="$root" DZN_BACKUP_REMOTE='' DZN_RCLONE_BIN="$tmp/bin/rclone" RCLONE_STUB_ROOT="$remote" \
  DZN_HEALTH_NOW="$now" bash "$health" > "$tmp/noremote.out" 2>&1 || rc=$?
[[ "$rc" != 0 ]] || fail 'missing remote configuration did not alert'
grep -Fq '"remote_not_configured"' "$tmp/noremote.out" || fail 'missing remote alert code absent'
pass 'missing remote configuration alerts explicitly'

printf 'PASS backup health contract\n'
