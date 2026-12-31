#!/usr/bin/env bash
# Offline contract for restoring verified format 2 database-only points.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
restore="$ROOT/deployment/qa/restore-point.sh"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
pass(){ printf 'PASS  %s\n' "$1"; }
sha256_of(){
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | awk '{print $1}';
  elif command -v shasum >/dev/null 2>&1; then shasum -a 256 "$1" | awk '{print $1}';
  else return 1; fi
}
REAL_DATE="$(command -v date)"
[[ -n "$REAL_DATE" ]] || fail 'date tool missing for contract'
[[ -f "$restore" ]] || fail 'restore-point.sh missing'
bash -n "$restore" || fail 'restore-point.sh syntax'
for needle in '--database-only' 'read_database_manifest' 'format 2' 'mode=database-only' 'database-only restore' 'BUILD=live'; do
  grep -Fq -- "$needle" "$restore" || fail "restore-point missing database-only boundary: $needle"
done
pass 'restore-point declares database-only manifest verification and restore markers'

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
home="$tmp/home"
root="$home/domains/delnavazan.com/public_html"
backup="$home/backups"
state="$tmp/state"
bin="$tmp/bin"
mkdir -p "$root/wp-content/plugins/delnavazan-platform" \
  "$root/wp-content/themes/delnavazan-theme/assets/css" "$backup/db-points" "$backup/points" "$state" "$bin"
write_plugin_identity(){
  local build="${1:-main-b509dbf155e5}" schema="${2:-66}"
  printf '%s\n' '<?php' "define('DZN_PLATFORM_SCHEMA_VERSION', '$schema');" "define('DZN_PLATFORM_BUILD_ID', '$build');" \
    > "$root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
}
write_point(){
  local stamp="$1" build="${2:-main-b509dbf155e5}" schema="${3:-66}"
  local dir="$backup/db-points/$stamp" sha bytes
  mkdir -p "$dir"
  {
    printf '%s\n' "-- synthetic database point $stamp"
    for i in $(seq 1 60); do printf 'CREATE TABLE wp_dbtest_%s (id int);\n' "$i"; done
    head -c 4096 /dev/urandom | base64
  } > "$tmp/db-src.sql"
  gzip -9 -c "$tmp/db-src.sql" > "$dir/database.sql.gz"
  sha="$(sha256_of "$dir/database.sql.gz")"
  bytes="$(wc -c < "$dir/database.sql.gz" | tr -d ' ')"
  printf '%s  database.sql.gz\n' "$sha" > "$dir/database.sql.gz.sha256"
  cat > "$dir/manifest.json" <<JSON
{"tool":"deployment/qa/backup-point.sh","format":2,"point_kind":"database","point":"$stamp","created_utc":"2026-12-31T05:23:00Z","started_utc":"2026-12-31T05:23:00Z","completed_utc":"2026-12-31T05:23:01Z","duration_ms":900,"environment":"production","build_id":"$build","schema_version":"$schema","local_fallback_keep":2,"retention_policy":"hourly24_daily7","database":{"file":"database.sql.gz","sha256":"$sha","bytes":$bytes},"restore_tool":"deployment/qa/restore-point.sh --database-only"}
JSON
  printf 'live-before\n' > "$root/live-marker.txt"
}
setup_home(){
  rm -rf "$root" "$backup"
  rm -f "$(dirname "$root")/.dzn-restore-recovery-required"
  mkdir -p "$root/wp-content/plugins/delnavazan-platform" \
    "$root/wp-content/themes/delnavazan-theme/assets/css" "$backup/db-points" "$backup/points" "$state"
  printf '%s\n' '<?php' "define('DB_NAME', 'wptest');" "define('DB_USER', 'wp');" "define('DB_PASSWORD', 'pw');" "define('DB_HOST', 'localhost');" > "$root/wp-config.php"
  printf '%s\n' '<?php' > "$root/wp-load.php"
  write_plugin_identity
  printf '/* theme */\n' > "$root/wp-content/themes/delnavazan-theme/assets/css/theme.css"
  printf 'keep-live-files\n' > "$root/live-marker.txt"
  : > "$state/log"
}
cat > "$bin/wp" <<'STUB'
#!/usr/bin/env bash
set -u
log="${DZN_STUB_LOG:?}"
root=''; args=()
for a in "$@"; do
  case "$a" in --path=*) root="${a#--path=}";; *) args+=("$a");; esac
done
cmd="${args[*]:-}"
printf 'wp %s\n' "$cmd" >> "$log"
case "$cmd" in
  '--skip-plugins --skip-themes maintenance-mode is-active') [[ -f "$root/.maintenance" ]] && exit 0 || exit 1 ;;
  '--skip-plugins --skip-themes maintenance-mode activate')
    printf '%s\n' '<?php $upgrading = PHP_INT_MAX; // DZN-RESTORE-BARRIER' > "$root/.maintenance"; printf 'Maintenance mode activated.\n'; exit 0 ;;
  '--skip-plugins --skip-themes maintenance-mode deactivate') rm -f "$root/.maintenance"; printf 'Maintenance mode deactivated.\n'; exit 0 ;;
  '--skip-plugins --skip-themes cache flush') printf 'Success\n'; exit 0 ;;
  '--skip-plugins --skip-themes core is-installed') exit 0 ;;
  '--skip-plugins --skip-themes db export '*)
    target="${args[4]:-}"
    [[ -n "$target" ]] || exit 8
    { printf '-- pre-restore export\n'; for i in $(seq 1 80); do printf 'CREATE TABLE wp_pre_%s (id int);\n' "$i"; done; head -c 4096 /dev/urandom | base64; } > "$target"
    exit 0 ;;
  '--skip-plugins --skip-themes db import -')
    bytes="$(wc -c | tr -d ' ')"; printf 'IMPORTED bytes=%s\n' "$bytes" >> "$log"
    if [[ "${DZN_STUB_FAIL_IMPORT:-0}" == '1' ]]; then printf 'stub wp: configured import failure\n' >&2; exit 5; fi
    if [[ "${DZN_STUB_POST_IMPORT_IDENTITY_CHANGED:-0}" == '1' ]]; then
      printf '%s\n' '<?php' "define('DZN_PLATFORM_SCHEMA_VERSION', '67');" "define('DZN_PLATFORM_BUILD_ID', 'main-b11111111111');" > "$root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
    fi
    printf 'Success: Import completed.\n'; exit 0 ;;
  --skip-plugins\ --skip-themes\ eval\ *)
    code="${cmd#*eval }"
    case "$code" in
      *wp_get_environment_type*) printf 'production' ;;
      *DZN_PLATFORM_BUILD_ID*) printf '%s' "$DZN_STUB_BUILD" ;;
      *DZN_PLATFORM_SCHEMA_VERSION*) printf '%s' "$DZN_STUB_SCHEMA" ;;
      *dzn_platform_schema_version*) printf '%s' "$DZN_STUB_SCHEMA" ;;
      *) printf '' ;;
    esac; exit 0 ;;
  *) printf 'stub wp: unhandled command: %s\n' "$cmd" >&2; exit 9 ;;
esac
STUB
cat > "$bin/curl" <<'STUB'
#!/usr/bin/env bash
printf '200'
STUB
chmod 755 "$bin/wp" "$bin/curl"
cat > "$bin/date" <<STUB
#!/usr/bin/env bash
if [[ "\${DZN_STUB_RACE_SCHEMA_CHANGED:-0}" == '1' && -n "\${DZN_STUB_RACE_LOCK:-}" && -d "\$DZN_STUB_RACE_LOCK" && ! -e "\${DZN_STUB_RACE_DONE:-/dev/null}" ]]; then
  printf '%s\n' '<?php' "define('DZN_PLATFORM_SCHEMA_VERSION', '67');" "define('DZN_PLATFORM_BUILD_ID', 'main-b509dbf155e5');" > "\${DZN_STUB_RACE_PLUGIN:?}"
  : > "\${DZN_STUB_RACE_DONE:?}"
fi
exec "$REAL_DATE" "\$@"
STUB
chmod 755 "$bin/date"

run_restore(){
  local test_root="${DZN_TEST_WP_ROOT:-$root}"
  env HOME="$home" DZN_BACKUP_ROOT="$backup" DZN_BACKUP_WP_ROOT="$test_root" \
    DZN_STUB_LOG="$state/log" DZN_STUB_BUILD="${DZN_STUB_BUILD:-main-b509dbf155e5}" \
    DZN_STUB_SCHEMA="${DZN_STUB_SCHEMA:-66}" DZN_RESTORE_SMOKE_URL="http://127.0.0.1:18080" \
    DZN_STUB_FAIL_IMPORT="${DZN_STUB_FAIL_IMPORT:-0}" \
    DZN_STUB_POST_IMPORT_IDENTITY_CHANGED="${DZN_STUB_POST_IMPORT_IDENTITY_CHANGED:-0}" \
    DZN_STUB_RACE_SCHEMA_CHANGED="${DZN_STUB_RACE_SCHEMA_CHANGED:-0}" \
    DZN_STUB_RACE_PLUGIN="$test_root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" \
    DZN_STUB_RACE_LOCK="$(dirname "$test_root")/.dzn-restore-$(basename "$test_root").lock" \
    DZN_STUB_RACE_DONE="$tmp/race-done" \
    WP_ENVIRONMENT_TYPE=production PATH="$bin:$PATH" bash "$restore" "$@"
}

setup_home
write_point 20261231T052300Z
# dry-run performs no mutation
: > "$state/log"
out="$(run_restore --database-only --point 20261231T052300Z --dry-run --confirm RESTORE 2>&1)" || fail "database-only dry-run failed: $out"
grep -Fq 'VERIFY=ok mode=database-only' <<< "$out" || fail 'database-only dry-run verification marker missing'
grep -Fq 'application files unchanged' <<< "$out" || fail 'database-only dry-run plan missing unchanged files note'
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'database-only dry-run mutated state'
[[ "$(cat "$root/live-marker.txt")" == 'live-before' ]] || fail 'database-only dry-run changed live files'
pass 'database-only dry-run verifies the format 2 point without mutation'

# real restore imports the database, leaves live application files untouched and clears a stale hold
printf 'restore_failed_at=old point=old\n' > "$(dirname "$root")/.dzn-restore-recovery-required"
out="$(run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || fail "database-only restore failed: $out"
grep -Fq 'RESTORE=ok mode=database-only point=20261231T052300Z' <<< "$out" || fail 'database-only restore marker missing'
grep -Fq 'FILES=unchanged' <<< "$out" || fail 'database-only restore did not report unchanged files'
grep -qE 'maintenance-mode activate' "$state/log" || fail 'database-only restore did not activate maintenance first'
grep -qE 'db import' "$state/log" || fail 'database-only restore did not import database'
[[ "$(cat "$root/live-marker.txt")" == 'live-before' ]] || fail 'database-only restore changed live files'
[[ ! -e "$root/.maintenance" ]] || fail 'database-only restore left maintenance marker after success'
[[ ! -e "$(dirname "$root")/.dzn-restore-recovery-required" ]] || fail 'verified restore did not clear stale restore recovery hold'
[[ -s "$backup/restore.log" ]] || fail 'database-only restore did not append restore.log'
grep -Fq 'restore=ok mode=database-only' "$backup/restore.log" || fail 'restore.log missing mode=database-only success marker'
if find "$(dirname "$root")" -maxdepth 1 -name '.dzn-restore-*' -print -quit 2>/dev/null | grep -q .; then fail 'database-only restore created file staging directory'; fi
pass 'database-only restore imports database, preserves files and clears maintenance'

# build mismatch refuses before mutation unless --force
setup_home
write_point 20261231T052300Z
write_plugin_identity 'main-111111111111' '66'
: > "$state/log"
rc=0
out="$(run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only restore accepted live build mismatch'
grep -Fq 'does not match database rollback point build' <<< "$out" || fail 'build mismatch refusal missing'
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'build mismatch refusal mutated state'
pass 'database-only restore refuses a live build mismatch before mutation'

# database-only schema mismatch is non-overridable even with --force: older point
setup_home
write_point 20261231T052300Z main-b509dbf155e5 65
write_plugin_identity 'main-b509dbf155e5' '66'
: > "$state/log"
rc=0
out="$(run_restore --database-only --point 20261231T052300Z --force --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only --force accepted an older-schema point'
grep -Fq 'cannot reopen deployed code schema 66 against OLDER rollback point schema 65' <<< "$out" || fail "older-schema --force refusal missing: $out"
grep -Fq -- '--force does not override database-only schema compatibility' <<< "$out" || fail 'older-schema refusal did not state --force cannot override'
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'older-schema --force refusal mutated state'
[[ ! -e "$root/.maintenance" ]] || fail 'older-schema --force refusal activated maintenance'
[[ ! -e "$backup/restore.log" ]] || fail 'older-schema --force refusal appended restore log'
[[ "$(cat "$root/live-marker.txt")" == 'live-before' ]] || fail 'older-schema --force refusal changed live files'
pass 'database-only restore refuses an older schema point even with --force before mutation'

# database-only schema mismatch is non-overridable even with --force: newer point
setup_home
write_point 20261231T052300Z main-b509dbf155e5 67
write_plugin_identity 'main-b509dbf155e5' '66'
: > "$state/log"
rc=0
out="$(run_restore --database-only --point 20261231T052300Z --force --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only --force accepted a newer-schema point'
grep -Fq 'cannot reopen deployed code schema 66 against NEWER rollback point schema 67' <<< "$out" || fail "newer-schema --force refusal missing: $out"
grep -Fq -- '--force does not override database-only schema compatibility' <<< "$out" || fail 'newer-schema refusal did not state --force cannot override'
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'newer-schema --force refusal mutated state'
[[ ! -e "$root/.maintenance" ]] || fail 'newer-schema --force refusal activated maintenance'
[[ ! -e "$backup/restore.log" ]] || fail 'newer-schema --force refusal appended restore log'
pass 'database-only restore refuses a newer schema point even with --force before mutation'

# unreadable deployed schema is also non-overridable for database-only restore
setup_home
write_point 20261231T052300Z
printf '%s\n' '<?php' "define('DZN_PLATFORM_BUILD_ID', 'main-b509dbf155e5');" > "$root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
: > "$state/log"
rc=0
out="$(run_restore --database-only --point 20261231T052300Z --force --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only --force accepted an unreadable deployed schema'
grep -Fq 'schema constant is unreadable' <<< "$out" || fail "unreadable-schema --force refusal missing: $out"
grep -Fq -- '--force does not override schema compatibility' <<< "$out" || fail 'unreadable-schema refusal did not state --force cannot override'
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'unreadable-schema --force refusal mutated state'
[[ ! -e "$root/.maintenance" ]] || fail 'unreadable-schema --force refusal activated maintenance'
pass 'database-only restore refuses an unreadable deployed schema even with --force before mutation'

# schema change between preflight and restore lock acquisition refuses before mutation
setup_home
write_point 20261231T052300Z
rm -f "$tmp/race-done"; : > "$state/log"
rc=0
out="$(DZN_STUB_RACE_SCHEMA_CHANGED=1 run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only restore accepted schema change between preflight and lock acquisition'
grep -Fq 'cannot reopen deployed code schema 67 against OLDER rollback point schema 66' <<< "$out" || fail "locked schema-change refusal missing: $out"
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'locked schema-change refusal mutated state'
[[ ! -e "$root/.maintenance" ]] || fail 'locked schema-change refusal activated maintenance'
[[ ! -e "$backup/restore.log" ]] || fail 'locked schema-change refusal appended restore log'
[[ "$(cat "$root/live-marker.txt")" == 'live-before' ]] || fail 'locked schema-change refusal changed live files'
if find "$(dirname "$root")" -maxdepth 1 -name '.dzn-restore-*.lock' -print -quit 2>/dev/null | grep -q .; then fail 'locked schema-change refusal left restore lock'; fi
pass 'database-only restore refuses schema change between preflight and lock acquisition before mutation'

# schema change during import refuses before reopening and keeps maintenance active
setup_home
write_point 20261231T052300Z
: > "$state/log"
rc=0
out="$(DZN_STUB_POST_IMPORT_IDENTITY_CHANGED=1 run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only restore reopened after live schema changed during import'
grep -Fq 'cannot reopen deployed code schema 67 against OLDER rollback point schema 66' <<< "$out" || fail "post-import schema-change refusal missing: $out"
grep -qE 'maintenance-mode activate' "$state/log" || fail 'post-import schema-change test did not activate maintenance first'
grep -qE 'db import' "$state/log" || fail 'post-import schema-change test did not import database'
! grep -qE 'maintenance-mode deactivate' "$state/log" || fail 'post-import schema-change refusal deactivated maintenance'
[[ -f "$root/.maintenance" ]] || fail 'post-import schema-change refusal did not leave maintenance active'
[[ -f "$(dirname "$root")/.dzn-restore-recovery-required" ]] || fail 'post-import schema-change refusal did not write restore recovery hold'
grep -Fq 'restore_failed_at=' "$(dirname "$root")/.dzn-restore-recovery-required" || fail 'restore recovery hold missing failure marker'
[[ ! -e "$backup/restore.log" ]] || fail 'post-import schema-change refusal appended restore log'
pass 'database-only restore refuses schema change during import before reopening and keeps maintenance active'

# held shared host mutation lock (deployment/rollback/restore) refuses before mutation
setup_home
write_point 20261231T052300Z
shared_lock="$(dirname "$root")/.dzn-production-mutation.lock"
mkdir -p "$shared_lock"; printf '%s\n' 'deploy-owner' > "$shared_lock/owner"
: > "$state/log"
rc=0
out="$(run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only restore ignored a held shared mutation lock'
grep -Fq 'shared host mutation lock' <<< "$out" || fail "shared mutation lock refusal missing: $out"
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'shared mutation lock refusal mutated state'
[[ ! -e "$root/.maintenance" ]] || fail 'shared mutation lock refusal activated maintenance'
[[ ! -e "$backup/restore.log" ]] || fail 'shared mutation lock refusal appended restore log'
[[ "$(cat "$root/live-marker.txt")" == 'live-before' ]] || fail 'shared mutation lock refusal changed live files'
[[ -f "$shared_lock/owner" && "$(cat "$shared_lock/owner")" == 'deploy-owner' ]] || fail 'shared mutation lock refusal modified foreign lock'
if find "$(dirname "$root")" -maxdepth 1 -name '.dzn-restore-*.lock' -print -quit 2>/dev/null | grep -q .; then fail 'shared mutation lock refusal left restore lock'; fi
rm -f "$shared_lock/owner"; rmdir "$shared_lock"
pass 'database-only restore refuses a held shared mutation lock before mutation'

# corrupt sidecar refuses before mutation
setup_home
write_point 20261231T052300Z
printf '%064d  database.sql.gz\n' 0 > "$backup/db-points/20261231T052300Z/database.sql.gz.sha256"
: > "$state/log"
rc=0
out="$(run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only restore accepted corrupt sidecar'
grep -Fq 'disagrees with the manifest' <<< "$out" || fail 'corrupt sidecar refusal missing'
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'corrupt sidecar refusal mutated state'
pass 'database-only restore refuses sidecar corruption before mutation'

# default full-point restore does not select db-points
setup_home
write_point 20261231T052300Z
rc=0
out="$(run_restore --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'default full restore accepted a database-only point'
pass 'default full-point selection does not consume database-only points'

# latest database-only dry-run selects the newest complete db point
setup_home
write_point 20261231T052300Z
write_point 20261231T052400Z
out="$(run_restore --database-only --dry-run --confirm RESTORE 2>&1)" || fail "database-only latest dry-run failed: $out"
grep -Fq 'VERIFY=ok mode=database-only point=20261231T052400Z' <<< "$out" || fail 'database-only latest selection did not choose newest complete db point'
pass 'database-only latest selection chooses the newest complete database point'

# wrong point kind is refused before mutation
setup_home
write_point 20261231T052300Z
php -r '$p=$argv[1]; $m=json_decode(file_get_contents($p),true); $m["point_kind"]="full"; file_put_contents($p,json_encode($m));' "$backup/db-points/20261231T052300Z/manifest.json"
: > "$state/log"
rc=0
out="$(run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only restore accepted a full point kind'
grep -Fq 'manifest_kind_mismatch' <<< "$out" || fail "database-only point kind refusal missing reason: $out"
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'database-only point kind refusal mutated state'
pass 'database-only restore refuses a format 1/full point kind before mutation'

# failed database import leaves maintenance active and live files untouched
setup_home
write_point 20261231T052300Z
: > "$state/log"
rc=0
out="$(DZN_STUB_FAIL_IMPORT=1 run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only restore accepted a failed database import'
grep -Fq 'database import failed' <<< "$out" || fail "database-only import failure reason missing: $out"
[[ "$(cat "$root/live-marker.txt")" == 'live-before' ]] || fail 'failed database-only restore changed live files'
[[ -f "$root/.maintenance" ]] || fail 'failed database-only restore did not leave maintenance active'
grep -Fq 'PHP_INT_MAX' "$root/.maintenance" || fail 'failed database-only restore did not restore persistent maintenance barrier'
[[ -f "$(dirname "$root")/.dzn-restore-recovery-required" ]] || fail 'failed database-only restore did not write restore recovery hold'
grep -Fq 'restore_failed_at=' "$(dirname "$root")/.dzn-restore-recovery-required" || fail 'failed restore recovery hold missing failure marker'
grep -Fq 'point=20261231T052300Z' "$(dirname "$root")/.dzn-restore-recovery-required" || fail 'failed restore recovery hold missing point identity'
if [[ -e "$backup/restore.log" ]] && grep -Fq 'restore=ok' "$backup/restore.log"; then fail 'failed database-only restore appended a success log'; fi
pass 'failed database-only import keeps maintenance active, writes recovery hold and leaves live files untouched'

# --force accepts a live build mismatch for database-only restore, imports the
# database, and proves the unchanged live tree still reports the deployed build.
setup_home
write_point 20261231T052300Z
write_plugin_identity 'main-111111111111' '66'
out="$(run_restore --database-only --point 20261231T052300Z --force --confirm RESTORE 2>&1)" || fail "database-only --force build mismatch failed: $out"
grep -Fq 'RESTORE=ok mode=database-only point=20261231T052300Z' <<< "$out" || fail 'database-only --force restore did not succeed'
grep -Fq 'FILES=unchanged' <<< "$out" || fail 'database-only --force restore did not preserve files'
grep -Fq 'BUILD=live main-111111111111 (forced database point build main-b509dbf155e5 mismatch accepted; application files unchanged)' <<< "$out" || fail 'database-only --force live build marker missing or misleading'
[[ "$(cat "$root/live-marker.txt")" == 'live-before' ]] || fail 'database-only --force restore changed live marker'
grep -Fq "define('DZN_PLATFORM_BUILD_ID', 'main-111111111111')" "$root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" || fail 'database-only --force restore changed live plugin build identity'
[[ ! -e "$root/.maintenance" ]] || fail 'database-only --force restore left maintenance marker'
grep -Fq 'restore=ok mode=database-only' "$backup/restore.log" || fail 'database-only --force restore missing success log'
pass 'database-only --force build mismatch succeeds, verifies live build unchanged and leaves files untouched'

# Isolated drill: database-only with --allow-alt-root/--config-override leaves
# the live wp-config.php and other application files byte-unchanged.
setup_home
write_point 20261231T052300Z
alt_home="$tmp/drill-home"
alt_root="$alt_home/site/public_html"
alt_override="$alt_home/isolated-wp-config.php"
rm -rf "$alt_home"
mkdir -p "$alt_root/wp-content/plugins/delnavazan-platform" "$alt_root/wp-content/themes/delnavazan-theme/assets/css" "$alt_home/site"
cat > "$alt_root/wp-config.php" <<'PHP'
<?php
define('DB_NAME', 'wptest');
define('DB_USER', 'wp');
define('DB_PASSWORD', 'pw');
define('DB_HOST', 'localhost');
define('AUTH_KEY', 'isolated-auth-key');
define('WP_HOME', 'http://127.0.0.1:18080');
define('WP_SITEURL', 'http://127.0.0.1:18080');
define('WP_ENVIRONMENT_TYPE', 'production');
require_once ABSPATH . 'wp-settings.php';
PHP
cp "$alt_root/wp-config.php" "$alt_override"
chmod 600 "$alt_root/wp-config.php" "$alt_override"
printf '%s\n' '<?php' > "$alt_root/wp-load.php"
printf '%s\n' '<?php' "define('DZN_PLATFORM_SCHEMA_VERSION', '66');" "define('DZN_PLATFORM_BUILD_ID', 'main-b509dbf155e5');" > "$alt_root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
printf '/* theme */\n' > "$alt_root/wp-content/themes/delnavazan-theme/assets/css/theme.css"
printf 'drill-live-before\n' > "$alt_root/live-marker.txt"
config_sha_before="$(sha256_of "$alt_root/wp-config.php")"
out="$(DZN_TEST_WP_ROOT="$alt_root" run_restore --database-only --allow-alt-root --config-override "$alt_override" --point 20261231T052300Z --confirm RESTORE 2>&1)" || fail "database-only isolated drill failed: $out"
grep -Fq 'RESTORE=ok mode=database-only point=20261231T052300Z' <<< "$out" || fail 'database-only isolated drill did not succeed'
grep -Fq 'FILES=unchanged' <<< "$out" || fail 'database-only isolated drill did not report unchanged files'
[[ "$(sha256_of "$alt_root/wp-config.php")" == "$config_sha_before" ]] || fail 'database-only isolated drill replaced live wp-config.php'
[[ "$(cat "$alt_root/live-marker.txt")" == 'drill-live-before' ]] || fail 'database-only isolated drill changed live files'
if find "$alt_home/site" -maxdepth 1 -name '.dzn-restore-*' -print -quit 2>/dev/null | grep -q .; then fail 'database-only isolated drill created staging directory'; fi
[[ ! -e "$alt_root/.maintenance" ]] || fail 'database-only isolated drill left maintenance marker'
pass 'database-only isolated drill leaves live wp-config and application files byte-unchanged with no staging dir'

# Isolated sibling drills sharing the production parent must use unique
# target-specific recovery holds (fixed-length digest of canonical root) and
# atomic non-following publication, so they never create/clear/modify the
# production hold or each other's hold.
prod_hold="$(dirname "$root")/.dzn-restore-recovery-required"
make_sibling_drill(){
  local r="$1" ov="$2"
  rm -rf "$r"
  mkdir -p "$r/wp-content/plugins/delnavazan-platform" "$r/wp-content/themes/delnavazan-theme/assets/css"
  cp "$alt_override" "$r/wp-config.php"
  cp "$alt_override" "$ov"
  chmod 600 "$r/wp-config.php" "$ov"
  printf '%s\n' '<?php' > "$r/wp-load.php"
  printf '%s\n' '<?php' "define('DZN_PLATFORM_SCHEMA_VERSION', '66');" "define('DZN_PLATFORM_BUILD_ID', 'main-b509dbf155e5');" > "$r/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
  printf '/* theme */\n' > "$r/wp-content/themes/delnavazan-theme/assets/css/theme.css"
  printf 'sibling-drill-before\n' > "$r/live-marker.txt"
}
drill_hold_for(){
  local real digest
  real="$(cd "$1" && pwd -P)"
  digest="$(php -r 'echo hash("sha256", $argv[1]);' "$real")"
  printf '%s/.dzn-restore-recovery-required-%s\n' "$(dirname "$real")" "$digest"
}
sibling_root="$home/domains/delnavazan.com/public_html-drill"
sibling_override="$tmp/sibling-isolated-wp-config.php"
make_sibling_drill "$sibling_root" "$sibling_override"
sibling_hold="$(drill_hold_for "$sibling_root")"
rm -f "$sibling_hold"
printf 'production-hold-sentinel\n' > "$prod_hold"
out="$(DZN_TEST_WP_ROOT="$sibling_root" run_restore --database-only --allow-alt-root --config-override "$sibling_override" --point 20261231T052300Z --confirm RESTORE 2>&1)" || fail "successful sibling drill failed: $out"
grep -Fq 'RESTORE=ok mode=database-only' <<< "$out" || fail 'successful sibling drill missing restore marker'
[[ "$(cat "$prod_hold")" == 'production-hold-sentinel' ]] || fail 'successful sibling drill modified or cleared the production restore recovery hold'
[[ ! -e "$sibling_hold" && ! -L "$sibling_hold" ]] || fail 'successful sibling drill left its own recovery hold behind'
[[ ! -e "$root/.maintenance" ]] || fail 'successful sibling drill altered production maintenance state'
: > "$state/log"
rc=0
out="$(DZN_TEST_WP_ROOT="$sibling_root" DZN_STUB_FAIL_IMPORT=1 run_restore --database-only --allow-alt-root --config-override "$sibling_override" --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'failed-import sibling drill unexpectedly succeeded'
[[ "$(cat "$prod_hold")" == 'production-hold-sentinel' ]] || fail 'failed sibling drill modified the production restore recovery hold'
[[ -f "$sibling_hold" && ! -L "$sibling_hold" ]] || fail 'failed sibling drill did not write its own regular target-specific recovery hold'
grep -Fq 'point=20261231T052300Z' "$sibling_hold" || fail 'failed sibling drill recovery hold missing point identity'
[[ -f "$sibling_root/.maintenance" ]] || fail 'failed sibling drill did not keep its own maintenance active'
[[ ! -e "$root/.maintenance" ]] || fail 'failed sibling drill activated maintenance on production root'

# Colliding sanitized basenames must not collide after digest keying: one
# drill's successful restore cannot clear another drill's hold.
collide_a="$home/domains/delnavazan.com/public_html-drill@one"
collide_b="$home/domains/delnavazan.com/public_html-drill_one"
collide_a_override="$tmp/collide-a-wp-config.php"
collide_b_override="$tmp/collide-b-wp-config.php"
make_sibling_drill "$collide_a" "$collide_a_override"
make_sibling_drill "$collide_b" "$collide_b_override"
collide_a_hold="$(drill_hold_for "$collide_a")"
collide_b_hold="$(drill_hold_for "$collide_b")"
[[ "$collide_a_hold" != "$collide_b_hold" ]] || fail 'distinct sibling drill roots share a recovery hold path'
rm -f "$collide_a_hold" "$collide_b_hold"
printf 'drill-b-hold-sentinel\n' > "$collide_b_hold"
out="$(DZN_TEST_WP_ROOT="$collide_a" run_restore --database-only --allow-alt-root --config-override "$collide_a_override" --point 20261231T052300Z --confirm RESTORE 2>&1)" || fail "successful colliding-name drill A failed: $out"
grep -Fq 'RESTORE=ok mode=database-only' <<< "$out" || fail 'successful colliding-name drill A missing restore marker'
[[ "$(cat "$collide_b_hold")" == 'drill-b-hold-sentinel' ]] || fail 'drill A cleared or modified drill B recovery hold'
[[ "$(cat "$prod_hold")" == 'production-hold-sentinel' ]] || fail 'drill A modified production restore recovery hold'
[[ ! -e "$collide_a_hold" && ! -L "$collide_a_hold" ]] || fail 'drill A left its own recovery hold behind'
: > "$state/log"
rc=0
out="$(DZN_TEST_WP_ROOT="$collide_a" DZN_STUB_FAIL_IMPORT=1 run_restore --database-only --allow-alt-root --config-override "$collide_a_override" --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'failed colliding-name drill A unexpectedly succeeded'
[[ "$(cat "$collide_b_hold")" == 'drill-b-hold-sentinel' ]] || fail 'failed drill A modified drill B recovery hold'
[[ "$(cat "$prod_hold")" == 'production-hold-sentinel' ]] || fail 'failed drill A modified production restore recovery hold'
grep -Fq 'restore_failed_at=' "$collide_a_hold" || fail 'failed colliding-name drill A missing own hold'

# A linked drill marker must be atomically replaced (not followed) on failure,
# and unlinked without touching its production target on success.
rm -f "$collide_a_hold"
ln -s "$prod_hold" "$collide_a_hold"
: > "$state/log"
rc=0
out="$(DZN_TEST_WP_ROOT="$collide_a" DZN_STUB_FAIL_IMPORT=1 run_restore --database-only --allow-alt-root --config-override "$collide_a_override" --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'linked-marker failed drill unexpectedly succeeded'
[[ "$(cat "$prod_hold")" == 'production-hold-sentinel' ]] || fail 'linked drill marker followed symlink into production hold on failure'
[[ -f "$collide_a_hold" && ! -L "$collide_a_hold" ]] || fail 'linked drill marker was not atomically replaced with a regular hold'
grep -Fq 'restore_failed_at=' "$collide_a_hold" || fail 'linked marker drill hold missing failure marker'
rm -f "$collide_a_hold"
ln -s "$prod_hold" "$collide_a_hold"
out="$(DZN_TEST_WP_ROOT="$collide_a" run_restore --database-only --allow-alt-root --config-override "$collide_a_override" --point 20261231T052300Z --confirm RESTORE 2>&1)" || fail "linked-marker successful drill failed: $out"
[[ "$(cat "$prod_hold")" == 'production-hold-sentinel' ]] || fail 'linked drill marker followed symlink into production hold on success clear'
[[ ! -e "$collide_a_hold" && ! -L "$collide_a_hold" ]] || fail 'successful linked-marker drill left the symlink/hold behind'
rm -f "$prod_hold" "$sibling_hold" "$collide_a_hold" "$collide_b_hold"
pass 'sibling drills use unique digest-held target recovery holds, replace links atomically and never alter the production hold'

# Config target mismatch is still refused before any mutation.
printf 'drill-live-before\n' > "$alt_root/live-marker.txt"
sed "s/define('DB_NAME', 'wptest')/define('DB_NAME', 'otherdb')/" "$alt_override" > "$alt_home/mismatch-wp-config.php"
chmod 600 "$alt_home/mismatch-wp-config.php"
: > "$state/log"
rc=0
out="$(DZN_TEST_WP_ROOT="$alt_root" run_restore --database-only --allow-alt-root --config-override "$alt_home/mismatch-wp-config.php" --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only isolated drill accepted config target mismatch'
grep -Fq 'isolated config override database target does not match the live root wp-config.php' <<< "$out" || fail "database-only drill config mismatch refusal missing: $out"
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'database-only drill config mismatch refusal mutated state'
pass 'database-only isolated drill refuses config target mismatch before mutation'

# Format-1 or malformed manifests inside db-points/ are refused before mutation.
setup_home
write_point 20261231T052300Z
php -r '$p=$argv[1]; $m=json_decode(file_get_contents($p),true); $m["format"]=1; file_put_contents($p,json_encode($m));' "$backup/db-points/20261231T052300Z/manifest.json"
: > "$state/log"
rc=0
out="$(run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only restore accepted a format 1 manifest in db-points'
grep -Fq 'unsupported database rollback-point manifest format: 1' <<< "$out" || fail "database-only format 1 manifest refusal missing: $out"
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'database-only format 1 manifest refusal mutated state'
setup_home
write_point 20261231T052300Z
php -r '$p=$argv[1]; $m=json_decode(file_get_contents($p),true); unset($m["database"]["file"]); file_put_contents($p,json_encode($m));' "$backup/db-points/20261231T052300Z/manifest.json"
: > "$state/log"
rc=0
out="$(run_restore --database-only --point 20261231T052300Z --confirm RESTORE 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'database-only restore accepted a manifest missing database.file'
grep -Fq 'manifest_missing_database_file' <<< "$out" || fail "database-only malformed manifest refusal missing: $out"
! grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$state/log" || fail 'database-only malformed manifest refusal mutated state'
pass 'database-only restore refuses format 1 and malformed manifests before mutation'

printf 'PASS restore database point contract\n'
