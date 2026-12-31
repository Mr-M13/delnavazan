#!/usr/bin/env bash
# Offline contract for the read-only backup health monitor.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
health="$ROOT/deployment/qa/backup-health.sh"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
pass(){ printf 'PASS  %s\n' "$1"; }
[[ -x "$health" ]] || fail 'backup-health.sh is missing or not executable'
bash -n "$health" || fail 'backup-health.sh shell syntax'
grep -Fq "BACKUP_HEALTH=" "$health" || fail 'health report JSON marker missing'
for forbidden in 'crontab -r' 'crontab -e' 'crontab -i' 'rclone copy ' 'rclone sync ' 'rclone move ' 'rclone delete ' 'rclone purge ' 'rclone config create' 'rclone config delete' 'rclone config update' 'wp ' 'mysql ' 'mariadb '; do
  if grep -Fq -- "$forbidden" "$health"; then fail "health monitor must remain read-only: $forbidden"; fi
done
pass 'health monitor is present, read-only and has no mutation commands'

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
    bash "$health" > "$out" 2>&1
}
if ! run_health "$tmp/healthy.out"; then
  fail "healthy fixture reported alerts: $(cat "$tmp/healthy.out")"
fi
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

# Alert fixture: stale full, failed DB checksum mismatch, local point, incomplete remote dir, small quota, insufficient points.
rm -rf "$remote/test-remote"
mkdir -p "$root/points/20261231T040000Z"
remote_old_full='2026-12-20T05:30:00Z'
remote_old_db='2026-12-20T05:00:00Z'
printf '%s point=20261220T053000Z kind=full build=main-aaaaaaaaaaaa schema=66 db_sha=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa files_sha=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb local_fallback_keep=2 offsite=ok duration_ms=10 db_bytes=1 files_bytes=1\n' "$remote_old_full" > "$root/backup-point.log"
printf '%s point=20261220T050000Z kind=database build=main-aaaaaaaaaaaa schema=66 db_sha=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa files_sha=not_applicable local_fallback_keep=2 offsite=failed duration_ms=10 db_bytes=1 files_bytes=0\n' "$remote_old_db" > "$root/database-point.log"
printf 'OFFSITE=failed (remote checksum mismatch for database.sql.gz) secret-checksum-marker\nFAIL  rollback point is valid locally but the off-site copy failed secret-cron-marker\n' > "$root/database-cron.log"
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

# Missing remote configuration is itself an alert.
rc=0
HOME="$home" DZN_BACKUP_ROOT="$root" DZN_BACKUP_REMOTE='' DZN_RCLONE_BIN="$tmp/bin/rclone" RCLONE_STUB_ROOT="$remote" \
  DZN_HEALTH_NOW="$now" bash "$health" > "$tmp/noremote.out" 2>&1 || rc=$?
[[ "$rc" != 0 ]] || fail 'missing remote configuration did not alert'
grep -Fq '"remote_not_configured"' "$tmp/noremote.out" || fail 'missing remote alert code absent'
pass 'missing remote configuration alerts explicitly'

printf 'PASS backup health contract\n'
