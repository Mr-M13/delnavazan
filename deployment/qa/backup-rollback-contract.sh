#!/usr/bin/env bash
# Source contract for the production rollback-point tooling.
#
# Static, hermetic and offline: it never contacts production, never runs real
# WP-CLI, curl or rclone, and needs only bash, gzip, tar, awk, grep, php and
# coreutils. It asserts the fail-closed boundaries, exercises the retention
# function and prune to two points on a temporary directory, and drives
# deployment/qa/restore-point.sh end to end against a stubbed wp-cli and curl so
# the maintenance ordering, the database-before-files order and the refusal
# paths are proven, not just grepped.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
backup_sh="$ROOT/deployment/qa/backup-point.sh"
restore_sh="$ROOT/deployment/qa/restore-point.sh"
runbook="$ROOT/docs/BACKUP-ROLLBACK-RUNBOOK.md"
workflow="$ROOT/.github/workflows/pr-runtime-gate.yml"
agents="$ROOT/AGENTS.md"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
need(){ grep -Fq -- "$2" "$1" || fail "$(basename "$1") is missing required boundary: $2"; }
forbid(){ if grep -Fq -- "$2" "$1"; then fail "$(basename "$1") must not contain: $2"; fi; }
forbid_re(){ if grep -Eqi -- "$2" "$1"; then fail "$(basename "$1") must not contain: $2"; fi; }
pass(){ printf 'PASS  %s\n' "$1"; }

sha256_of(){
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$1" | awk '{print $1}'
  else
    shasum -a 256 "$1" | awk '{print $1}'
  fi
}

write_plugin_identity(){
  local file="$1" build="${2:-main-aaaaaaaaaaaa}" schema="${3:-77}"
  mkdir -p "$(dirname "$file")"
  printf '%s\n' '<?php' "defined( 'ABSPATH' ) || exit;" "define( 'DZN_PLATFORM_SCHEMA_VERSION', '$schema' );" "define( 'DZN_PLATFORM_BUILD_ID', '$build' );" > "$file"
}

write_contract_config(){
  local file="$1" first_line="$2" db_name="$3" db_host="${4:-db.example:3307}"
  mkdir -p "$(dirname "$file")"
  printf '%s\n' "$first_line" "define( 'DB_NAME', '$db_name' );" "define( 'DB_USER', 'wp_user' );" "define( 'DB_PASSWORD', 'super-secret-pass' );" "define( 'DB_HOST', '$db_host' );" "define( 'DB_CHARSET', 'utf8mb4' );" "define( 'AUTH_KEY', 'test-auth-key' );" "\$table_prefix = 'wp_';" "require_once ABSPATH . 'wp-settings.php';" > "$file"
}

reseal_point(){
  local dir="$1"
  php -r '
    $dir=(string)($argv[1]??"");
    $mp=$dir."/manifest.json";
    $m=json_decode((string)file_get_contents($mp),true);
    if(!is_array($m)){fwrite(STDERR,"bad manifest\n");exit(2);}
    foreach(array("database"=>"database.sql.gz","files"=>"public_html.tar.gz") as $key=>$file){
      $path=$dir."/".$file;
      $sha=hash_file("sha256",$path);
      $bytes=filesize($path);
      $m[$key]["sha256"]=$sha;
      $m[$key]["bytes"]=$bytes;
      file_put_contents($dir."/".$file.".sha256",$sha."  ".$file."\n");
    }
    file_put_contents($mp,json_encode($m,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
  ' "$dir"
}

mutate_point_archive(){
  local dir="$1" mode="$2" work="$tmp/point-edit-$$-$RANDOM"
  mkdir -p "$work"
  tar -xzf "$dir/public_html.tar.gz" -C "$work"
  if [[ "$mode" == 'symlink-config' ]]; then
    rm -f "$work/public_html/wp-config.php"
    ln -s /etc/passwd "$work/public_html/wp-config.php"
  elif [[ "$mode" == 'build-mismatch' ]]; then
    write_plugin_identity "$work/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-bbbbbbbbbbbb' '77'
  elif [[ "$mode" == 'nonliteral-build' ]]; then
    printf '%s\n' '<?php' "define( 'DZN_PLATFORM_SCHEMA_VERSION', '77' );" "define( 'DZN_PLATFORM_BUILD_ID', 'main-aaaaaaaaaaaa' . '.evil' );" > "$work/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
  elif [[ "$mode" == 'inactive-build' ]]; then
    printf '%s\n' '<?php' "define( 'DZN_PLATFORM_SCHEMA_VERSION', '77' );" 'if ( false ) {' "  define( 'DZN_PLATFORM_BUILD_ID', 'main-aaaaaaaaaaaa' );" '}' > "$work/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
  elif [[ "$mode" == 'inactive-after-statement-build' ]]; then
    printf '%s\n' '<?php' "define( 'DZN_PLATFORM_SCHEMA_VERSION', '77' );" 'if ( false ) {' "  echo 'inactive';" "  define( 'DZN_PLATFORM_BUILD_ID', 'main-aaaaaaaaaaaa' );" '}' > "$work/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
  elif [[ "$mode" == 'early-return-build' ]]; then
    printf '%s\n' '<?php' 'return;' "define( 'DZN_PLATFORM_SCHEMA_VERSION', '77' );" "define( 'DZN_PLATFORM_BUILD_ID', 'main-aaaaaaaaaaaa' );" > "$work/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
  elif [[ "$mode" == 'mixed-build' ]]; then
    printf '%s\n' '<?php' "define( 'DZN_PLATFORM_SCHEMA_VERSION', '77' );" "define( 'DZN_PLATFORM_BUILD_ID', \$dynamic_build );" "define( 'DZN_PLATFORM_BUILD_ID', 'main-aaaaaaaaaaaa' );" > "$work/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
  fi
  tar -C "$work" -czf "$dir/public_html.tar.gz" public_html
  rm -rf "$work"
  reseal_point "$dir"
}

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

# ---------------------------------------------------------------- syntax ----
bash -n "$backup_sh" || fail 'backup-point.sh is not valid bash'
bash -n "$restore_sh" || fail 'restore-point.sh is not valid bash'
for file in "$backup_sh" "$restore_sh"; do
  [[ "$(head -n 1 "$file")" == '#!/usr/bin/env bash' ]] || fail "$(basename "$file") must use the env bash shebang"
done
pass 'both scripts parse as bash'

# ------------------------------------------------------- fail-closed shape --
need "$backup_sh" 'DZN_BACKUP_KEEP=2'
need "$backup_sh" '--skip-plugins --skip-themes db export'
need "$backup_sh" '--add-drop-table'
need "$backup_sh" 'mariadb-dump'
need "$backup_sh" 'mysqldump'
need "$backup_sh" 'MYSQL_PWD'
need "$backup_sh" 'direct-fallback'
need "$backup_sh" 'gzip -t'
need "$backup_sh" 'tar -tvzf'
need "$backup_sh" 'FILES_TAR_WARN=changed-during-read'
need "$backup_sh" 'tar_rc >= 2'
# The production host has no /dev/fd, so process substitution would fail there.
for host_script in "$backup_sh" "$restore_sh"; do
  if grep -q '<(' "$host_script"; then
    fail "process substitution is not portable to the production host: $host_script"
  fi
done
need "$backup_sh" 'sha256sum'
need "$backup_sh" 'wp-content/cache'
need "$backup_sh" "not 'production'"
need "$backup_sh" 'DZN_PLATFORM_BUILD_ID'
need "$backup_sh" 'dzn_platform_schema_version'
need "$backup_sh" 'dzn_prune_points'
need "$backup_sh" 'DZN_BACKUP_REMOTE'
need "$backup_sh" '"$rclone_bin" copy'
need "$backup_sh" '"$rclone_bin" purge'
need "$backup_sh" '--database-only'
need "$backup_sh" 'DZN_BACKUP_PRUNE_ENABLED'
need "$backup_sh" 'REMOTE_VERIFIED=ok'
need "$backup_sh" 'dzn_select_retention'
need "$backup_sh" 'dzn_remote_complete_names'
need "$backup_sh" 'dzn_prune_database_points'
need "$backup_sh" 'copyto'
need "$backup_sh" 'format": 2'
need "$backup_sh" 'daily7_weekly4_monthly3'
need "$backup_sh" 'hourly24_daily7'

prune_sh="$ROOT/deployment/qa/prune-production-backups.sh"
deploy_sh="$ROOT/deployment/production-deploy.sh"
bash -n "$prune_sh" || fail 'prune-production-backups.sh is not valid bash'
bash -n "$deploy_sh" || fail 'production-deploy.sh is not valid bash'
need "$prune_sh" 'KEEP=1'
need "$prune_sh" 'head -n "$KEEP"'
need "$prune_sh" 'rm -rf -- "$dir"'
forbid "$prune_sh" 'head -n 14'
forbid "$prune_sh" 'week_count'
need "$deploy_sh" 'prune_deploy_backups'
need "$deploy_sh" 'local keep=1'
need "$deploy_sh" '[[ -s "$dir/database.sql" ]] || continue'
need "$deploy_sh" 'rm -rf -- "$dir"'
need "$backup_sh" 'rm -rf "$point"'
need "$backup_sh" 'LOCAL_POINT=removed'
need "$backup_sh" 'dzn_prune_points "$DZN_BACKUP_ROOT/points" 0'
need "$backup_sh" 'POINT=%s/%s'
need "$deploy_sh" 'direct dump fallback'
if grep -q '<(' "$deploy_sh"; then fail 'process substitution is not portable to the production host: production-deploy.sh'; fi
pass 'host backup retention is bounded and the direct dump fallback is present'
need "$backup_sh" 'OFFSITE=skipped'
need "$backup_sh" 'chmod 700'
need "$backup_sh" 'chmod 600'
forbid "$backup_sh" 'wp db reset'
forbid "$backup_sh" 'DROP DATABASE'
forbid "$backup_sh" 'TRUNCATE'

need "$restore_sh" "CONFIRM_VALUE='RESTORE'"
need "$restore_sh" '--confirm'
need "$restore_sh" 'maintenance-mode activate'
need "$restore_sh" 'maintenance-mode deactivate'
need "$restore_sh" 'maintenance_barrier_ok'
need "$restore_sh" 'restore_maintenance_barrier_exact'
need "$restore_sh" 'db import -'
need "$restore_sh" 'mariadb-dump'
need "$restore_sh" 'mysqldump'
need "$restore_sh" "client='mariadb'"
need "$restore_sh" "client='mysql'"
need "$restore_sh" 'MYSQL_PWD'
need "$restore_sh" 'DB_EXPORT=direct-fallback'
need "$restore_sh" 'DB_IMPORT=direct-fallback'
need "$restore_sh" 'gzip -t'
need "$restore_sh" 'sha256sum'
need "$restore_sh" 'dzn_platform_schema_version'
need "$restore_sh" '--no-defaults'
need "$restore_sh" '--protocol="$DZN_DB_PROTOCOL"'
need "$backup_sh" '--no-defaults'
need "$backup_sh" '--protocol="$protocol"'
need "$restore_sh" 'OLDER than the deployed code schema'
need "$restore_sh" '--force'
need "$restore_sh" '--config-override'
need "$restore_sh" 'requires --allow-alt-root'
need "$restore_sh" 'may not replace the canonical production wp-config.php'
need "$restore_sh" '--config-override must be an absolute path'
need "$restore_sh" 'isolated config override is missing or unreadable'
need "$restore_sh" 'may not read from the canonical production tree'
need "$restore_sh" 'requires an explicit DZN_RESTORE_SMOKE_URL'
need "$restore_sh" 'must be an http(s) loopback URL'
need "$restore_sh" 'requires --config-override pointing at the isolated wp-config.php'
need "$restore_sh" 'isolated config override database target does not match the live root wp-config.php'
need "$restore_sh" 'remote database targets are refused for drills'
need "$restore_sh" 'another restore is already running'
need "$restore_sh" 'application-file archive member $member must be a regular file'
need "$restore_sh" 'application-file archive platform build'
need "$restore_sh" '--exclude="$base/wp-config.php"'
need "$backup_sh" 'tar "${tar_args[@]}" || tar_rc=$?'
need "$backup_sh" 'DZN_PLATFORM_SCHEMA_VERSION'
need "$restore_sh" 'CONFIG_OVERRIDE=staged'
need "$restore_sh" 'rm -f -- "$stage/$base/wp-config.php"'
need "$restore_sh" 'isolated config override is not valid PHP'
need "$restore_sh" '-L "$file"'
need "$restore_sh" 'pre-restore'
need "$restore_sh" 'tar -C "$stage" -xzf'
need "$restore_sh" 'RESTORE=ok'
# Database restore must precede the file swap: the file swap is the only step
# that can lose the previous tree, so a failed import must never reach it.
stage_line="$(grep -nF 'stage_files "$point_dir/$FILES_FILE"' "$restore_sh" | head -1 | cut -d: -f1)"
db_line="$(grep -nF 'restore_database "$point_dir/$DB_FILE"' "$restore_sh" | head -1 | cut -d: -f1)"
swap_line="$(grep -nF '  swap_files' "$restore_sh" | head -1 | cut -d: -f1)"
[[ -n "$stage_line" && -n "$db_line" && -n "$swap_line" ]] || fail 'restore order is not discoverable'
(( stage_line < db_line )) || fail 'file staging/validation must run before the database import'
(( db_line < swap_line )) || fail 'database restore must run before the live file swap'
forbid "$restore_sh" 'wp db reset'
forbid "$restore_sh" 'DROP DATABASE'
forbid "$restore_sh" 'TRUNCATE'
forbid "$restore_sh" 'Authorization:'
forbid "$restore_sh" 'curl -u'
pass 'fail-closed boundaries, pre-import staging and database-before-live-swap order are present'

# ------------------------------------------------------------ secret scan --
for file in "$backup_sh" "$restore_sh"; do
  forbid_re "$file" '(password|passwd|api[_-]?key|secret)[[:space:]]*[:=][[:space:]]*[^[:space:]]'
  forbid_re "$file" 'BEGIN (RSA|OPENSSH|EC) PRIVATE KEY'
  forbid_re "$file" 'AKIA[0-9A-Z]{16}'
  forbid_re "$file" 'rclone\.conf'
  forbid "$file" 'PRODUCTION_SSH_PRIVATE_KEY'
done
pass 'no credentials, keys or rclone configuration are hardcoded'

# ------------------------------------------------------- documentation sync --
[[ -f "$runbook" ]] || fail 'docs/BACKUP-ROLLBACK-RUNBOOK.md is missing'
need "$runbook" 'DZN_BACKUP_REMOTE'
need "$runbook" 'crypt'
need "$runbook" 'rclone'
need "$runbook" '--confirm RESTORE'
need "$runbook" 'DZN_BACKUP_KEEP'
need "$runbook" 'drill'
need "$runbook" 'Non-goals'
need "$workflow" 'bash deployment/qa/backup-rollback-contract.sh'
need "$workflow" 'platform/runtime/bin/run-restore-point-fallback-runtime.sh'
need "$agents" 'deployment/qa/backup-rollback-contract.sh'
need "$agents" 'platform/runtime/bin/run-restore-point-fallback-runtime.sh'
runtime_fallback="$ROOT/platform/runtime/bin/run-restore-point-fallback-runtime.sh"
[[ -f "$runtime_fallback" ]] || fail 'the real-MariaDB restore fallback runtime script is missing'
need "$runtime_fallback" 'mariadb-dump --no-defaults --protocol=TCP'
need "$runtime_fallback" 'mariadb --no-defaults --protocol=TCP'
need "$runtime_fallback" 'write_persistent_maintenance_marker'
need "$runtime_fallback" 'restore_maintenance_barrier_exact'
readme="$ROOT/deployment/README.md"
need "$readme" 'newest **1** complete deploy preflight directory'
need "$readme" 'remove every older complete preflight directory **whole**'
need "$readme" 'DZN_BACKUP_KEEP=2'
forbid "$readme" 'four newest full backups'
forbid "$readme" 'delete only `application-files.tar.gz`'
need "$runbook" 'embeds the same keep=1'
need "$runbook" '--database-only'
need "$runbook" 'DZN_BACKUP_PRUNE_ENABLED'
need "$runbook" 'per UTC date for 7'
need "$runbook" 'newest 24 complete database points'
need "$runbook" 'manifest is uploaded last'
pass 'runbook, README, PR gate wiring and AGENTS.md agree on the tooling'

# --------------------------------------------------------- retention unit ---
points="$tmp/retention"
for stamp in 20260101T000000Z 20260102T000000Z 20260103T000000Z 20260104T000000Z 20260105T000000Z; do
  mkdir -p "$points/$stamp"
  : > "$points/$stamp/manifest.json"
  : > "$points/$stamp/database.sql.gz"
  : > "$points/$stamp/public_html.tar.gz"
done
mkdir -p "$points/not-a-point"
: > "$points/not-a-point/manifest.json"
# Newer than every complete point and still being written: it must not evict one.
mkdir -p "$points/20260106T000000Z"
: > "$points/20260106T000000Z/database.sql.gz"
( . "$backup_sh"; dzn_prune_points "$points" 2 ) > "$tmp/retention.out"
grep -q 'RETENTION kept=2 pruned=3 limit=2' "$tmp/retention.out" || fail 'retention did not report keeping exactly two points'
[[ -d "$points/20260105T000000Z" && -d "$points/20260104T000000Z" ]] || fail 'retention did not keep the two newest complete points'
[[ ! -d "$points/20260103T000000Z" && ! -d "$points/20260102T000000Z" && ! -d "$points/20260101T000000Z" ]] || fail 'retention did not delete older points'
[[ -d "$points/not-a-point" ]] || fail 'retention deleted a directory that is not a rollback point'
[[ -d "$points/20260106T000000Z" ]] || fail 'retention deleted a half-written point newer than the oldest kept point'
pass 'retention keeps exactly the newest two complete points'

# ------------------------------------------------------------- stubs -------
stub="$tmp/stub"
mkdir -p "$stub"
cat > "$stub/wp" <<'STUB'
#!/usr/bin/env bash
set -u
log="${DZN_STUB_LOG:?}"
state="${DZN_STUB_STATE:?}"
deployed_schema="${DZN_STUB_DEPLOYED_SCHEMA:-77}"
db_schema="${DZN_STUB_DB_SCHEMA:-77}"
build="${DZN_STUB_BUILD:-main-aaaaaaaaaaaa}"
env_type="${DZN_STUB_ENV:-production}"
cmd=""
path=""
for a in "$@"; do
  case "$a" in
    --path=*) path="${a#--path=}"; continue;;
    --skip-plugins|--skip-themes|--add-drop-table) continue;;
  esac
  cmd="$cmd $a"
done
cmd="${cmd# }"
if [[ "$cmd" == maintenance-mode* ]]; then
  printf 'wp %s path=%s\n' "$cmd" "$path" >> "$log"
else
  printf 'wp %s\n' "$cmd" >> "$log"
fi
if [[ "$cmd" == config\ get\ * && "${DZN_STUB_DROP_MAINTENANCE_DURING_FALLBACK_DISCOVERY:-0}" == '1' && -f "$state/fallback_discovery_pending" && -n "$path" ]]; then
  rm -f "$path/.maintenance"
fi
case "$cmd" in
  'maintenance-mode is-active')
    if [[ -n "$path" && -f "$path/.maintenance" ]]; then exit 0
    elif [[ -z "$path" && -f "$state/active" ]]; then exit 0
    else exit 1; fi ;;
  'maintenance-mode activate')
    if [[ "${DZN_STUB_FAIL_STAGE_ACTIVATE:-0}" == '1' && "$path" == *'/.dzn-restore-'* ]]; then
      printf 'stub wp: configured staged maintenance activation failure\n' >&2
      exit 1
    fi
    if [[ "${DZN_STUB_FAIL_REACTIVATE:-0}" == '1' && -f "$state/deactivated" ]]; then
      printf 'stub wp: configured maintenance reactivation failure\n' >&2
      exit 1
    fi
    : > "$state/active"
    if [[ "${DZN_STUB_ACTIVATE_NO_MARKER:-0}" != '1' ]]; then
      if [[ -n "$path" ]]; then
        if [[ "${DZN_STUB_ACTIVATE_OLD_MARKER:-0}" == '1' ]]; then
          printf '<?php $upgrading = 1000000000;\n' > "$path/.maintenance"
        else
          printf '<?php $upgrading = %s;\n' "$(date +%s)" > "$path/.maintenance"
        fi
      fi
    fi
    printf 'Maintenance mode activated.\n'; exit 0 ;;
  'maintenance-mode deactivate')
    rm -f "$state/active"
    if [[ -n "$path" ]]; then rm -f "$path/.maintenance"; fi
    : > "$state/deactivated"
    printf 'Maintenance mode deactivated.\n'; exit 0 ;;
  'core is-installed') exit 0 ;;
  'cache flush') printf 'Success: The cache was flushed.\n'; exit 0 ;;
  'config get DB_NAME') printf '%s' "${DZN_STUB_DB_NAME:-wptest_db}"; exit 0 ;;
  'config get DB_USER') printf '%s' "${DZN_STUB_DB_USER:-wp_user}"; exit 0 ;;
  'config get DB_PASSWORD') printf '%s' "${DZN_STUB_DB_PASSWORD:-super-secret-pass}"; exit 0 ;;
  'config get DB_HOST') printf '%s' "${DZN_STUB_DB_HOST:-db.example:3307}"; exit 0 ;;
  'db export '*)
    if [[ "${DZN_STUB_FAIL_DB_EXPORT:-0}" == '1' ]]; then
      printf 'Error: proc_open is disabled for WP-CLI db export\n' >&2
      exit 1
    fi
    out="${cmd#db export }"
    printf -- '-- stub dump\n' > "$out"
    printf 'CREATE TABLE dzn_stub (id int);\n' >> "$out"
    # Incompressible filler so the compressed export exercises the size floor.
    head -c 8192 /dev/urandom | base64 >> "$out"
    if [[ "${DZN_STUB_DROP_MAINTENANCE_AFTER_EXPORT:-0}" == '1' && -n "$path" ]]; then
      rm -f "$path/.maintenance"
    fi
    exit 0 ;;
  'db import '*)
    if [[ "${DZN_STUB_DROP_MAINTENANCE_DURING_FALLBACK_DISCOVERY:-0}" == '1' ]]; then
      : > "$state/fallback_discovery_pending"
    fi
    if [[ "${DZN_STUB_DROP_MAINTENANCE_BEFORE_IMPORT:-0}" == '1' && -n "$path" ]]; then
      rm -f "$path/.maintenance"
    fi
    if [[ "${DZN_STUB_VERIFY_PERSISTENT_MAINTENANCE:-0}" == '1' ]]; then
      if [[ -z "$path" || ! -f "$path/.maintenance" ]]; then
        printf 'stub wp: maintenance marker missing during database import\n' >&2
        exit 7
      fi
      upg="$(sed -n 's/.*upgrading *= *\([^;[:space:]]*\).*/\1/p' "$path/.maintenance" | head -1)"
      if [[ "$upg" != 'PHP_INT_MAX' ]]; then
        printf 'stub wp: maintenance barrier is not operator-cleared persistent during database import (upgrading=%s)\n' "${upg:-unparsed}" >&2
        exit 8
      fi
    fi
    bytes="$(wc -c | tr -d ' ')"
    printf 'STUB_DB_IMPORTED bytes=%s\n' "$bytes" >> "$log"
    if [[ "${DZN_STUB_FAIL_IMPORT:-0}" == '1' ]]; then
      printf 'Error: stub database import failure\n' >&2
      exit 1
    fi
    printf 'Success: Import completed.\n'
    exit 0 ;;
  eval\ *)
    code="${cmd#eval }"
    case "$code" in
      *wp_get_environment_type*) printf '%s' "$env_type" ;;
      *DZN_PLATFORM_BUILD_ID*) printf '%s' "$build" ;;
      *DZN_PLATFORM_SCHEMA_VERSION*) printf '%s' "$deployed_schema" ;;
      *dzn_platform_schema_version*) printf '%s' "$db_schema" ;;
      *) printf '' ;;
    esac
    exit 0 ;;
  *)
    printf 'stub wp: unhandled command: %s\n' "$cmd" >&2
    exit 0 ;;
esac
STUB
cat > "$stub/curl" <<'STUB'
#!/usr/bin/env bash
set -u
url=""
for a in "$@"; do
  case "$a" in
    http://*|https://*) url="$a" ;;
  esac
done
printf 'curl %s\n' "$url" >> "${DZN_STUB_LOG:?}"
if [[ "$url" == */wp-content/themes/* ]]; then
  printf '%s' "${DZN_STUB_HTTP_STATIC:-200}"
else
  printf '%s' "${DZN_STUB_HTTP_HOME:-200}"
fi
exit 0
STUB
cat > "$stub/sleep" <<'STUB'
#!/usr/bin/env bash
exit 0
STUB
cat > "$stub/mariadb-dump" <<'STUB'
#!/usr/bin/env bash
set -Eeuo pipefail
log="${DZN_DUMP_LOG:?}"
printf 'ARGS=%s\n' "$*" >> "$log"
if [[ "${MYSQL_PWD:-}" != "${DZN_EXPECT_PASSWORD:?}" ]]; then
  printf 'stub mariadb-dump: MYSQL_PWD does not match the WordPress credential\n' >&2
  exit 3
fi
if [[ "$*" == *"${DZN_EXPECT_PASSWORD}"* ]]; then
  printf 'stub mariadb-dump: password appeared in argv\n' >&2
  exit 4
fi
if [[ "${DZN_DUMP_FAIL:-0}" == '1' ]]; then
  printf 'stub mariadb-dump: configured failure\n' >&2
  exit 5
fi
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
{
  printf -- '-- STUB_MARIADB_DUMP_MARKER\n-- Dump completed on 2026-12-27\n'
  printf 'DROP TABLE IF EXISTS wp_posts;\nCREATE TABLE wp_posts (id bigint unsigned NOT NULL,post_title text NOT NULL,PRIMARY KEY (id));\n'
  for i in $(seq 1 20000); do
    printf 'INSERT INTO wp_posts VALUES (%d,"synthetic-row-%d");\n' "$i" "$i"
  done
} > "$tmp"
printf 'DUMP_SHA=%s BYTES=%s\n' "$(sha256sum "$tmp" | awk '{print $1}')" "$(wc -c < "$tmp" | tr -d ' ')" >> "$log"
cat "$tmp"
STUB
cat > "$stub/mariadb" <<'STUB'
#!/usr/bin/env bash
set -Eeuo pipefail
log="${DZN_IMPORT_LOG:?}"
printf 'ARGS=%s\n' "$*" >> "$log"
if [[ "${MYSQL_PWD:-}" != "${DZN_EXPECT_PASSWORD:?}" ]]; then
  printf 'stub mariadb: MYSQL_PWD does not match the WordPress credential\n' >&2
  exit 3
fi
if [[ "$*" == *"${DZN_EXPECT_PASSWORD}"* ]]; then
  printf 'stub mariadb: password appeared in argv\n' >&2
  exit 4
fi
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
cat > "$tmp"
if [[ "${DZN_STUB_VERIFY_PERSISTENT_MAINTENANCE:-0}" == '1' ]]; then
  root="${DZN_STUB_LIVE_ROOT:-}"
  if [[ -z "$root" || ! -f "$root/.maintenance" ]]; then
    printf 'stub mariadb: maintenance marker missing during direct database import\n' >&2
    exit 7
  fi
  upg="$(sed -n 's/.*upgrading *= *\([^;[:space:]]*\).*/\1/p' "$root/.maintenance" | head -1)"
  if [[ "$upg" != 'PHP_INT_MAX' ]]; then
    printf 'stub mariadb: maintenance barrier is not operator-cleared persistent during direct database import (upgrading=%s)\n' "${upg:-unparsed}" >&2
    exit 8
  fi
fi
printf 'IMPORT_SHA=%s BYTES=%s\n' "$(sha256sum "$tmp" | awk '{print $1}')" "$(wc -c < "$tmp" | tr -d ' ')" >> "$log"
if [[ "${DZN_IMPORT_FAIL:-0}" == '1' ]]; then
  printf 'stub mariadb: configured import failure\n' >&2
  exit 6
fi
exit 0
STUB
cat > "$stub/rclone" <<'STUB'
#!/usr/bin/env bash
set -Eeuo pipefail
root="${RCLONE_STUB_ROOT:?}"
cmd="${1:-}"; shift || true
map_path(){ printf '%s' "$root/${1#*:}"; }
case "$cmd" in
  lsf)
    dirs=0; path=''
    while [[ $# -gt 0 ]]; do
      case "$1" in
        --dirs-only) dirs=1; shift ;;
        --max-depth|--contimeout|--timeout) shift 2 ;;
        --ask-pass*|--*) shift ;;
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
  copy)
    src="$1"; shift; dest="$1"; shift
    exclude_manifest=0
    while [[ $# -gt 0 ]]; do
      case "$1" in
        --exclude) [[ "${2:-}" == 'manifest.json' ]] && exclude_manifest=1; shift 2 ;;
        --ask-pass*|--contimeout|--timeout|--*) shift ;;
        *) shift ;;
      esac
    done
    target="$(map_path "$dest")"
    mkdir -p "$target"
    for file in "$src"/*; do
      name="$(basename "$file")"
      if (( exclude_manifest == 1 )) && [[ "$name" == 'manifest.json' ]]; then continue; fi
      cp "$file" "$target/$name"
    done
    ;;
  copyto)
    src="$1"; dest="$2"
    target="$(map_path "$dest")"
    mkdir -p "$(dirname "$target")"
    cp "$src" "$target"
    ;;
  cat)
    target="$(map_path "$1")"
    if [[ "${RCLONE_STUB_CORRUPT_FILE:-}" == "$(basename "$target")" ]]; then
      printf 'corrupted'
    else
      cat "$target"
    fi
    ;;
  purge)
    target="$(map_path "$1")"
    rm -rf -- "$target"
    ;;
  deletefile)
    target="$(map_path "$1")"
    rm -f -- "$target"
    ;;
  *)
    if [[ -n "${RCLONE_STUB_UNEXPECTED_LOG:-}" ]]; then printf 'unexpected:%s\n' "$cmd" >> "$RCLONE_STUB_UNEXPECTED_LOG"; fi
    exit 99
    ;;
esac
STUB
chmod +x "$stub/wp" "$stub/curl" "$stub/sleep" "$stub/mariadb-dump" "$stub/mariadb" "$stub/rclone"

fixture="$tmp/fixture"
mkdir -p "$fixture/public_html/wp-content/plugins/delnavazan-platform" \
  "$fixture/public_html/wp-content/themes/delnavazan-theme/assets/css" \
  "$fixture/public_html/wp-content/cache"
write_contract_config "$fixture/public_html/wp-config.php" '<?php // contract fixture' 'wptest_db'
printf '<?php // contract fixture\n' > "$fixture/public_html/wp-load.php"
write_plugin_identity "$fixture/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
printf '/* contract fixture */\n' > "$fixture/public_html/wp-content/themes/delnavazan-theme/assets/css/theme.css"
printf 'cache-from-the-live-tree\n' > "$fixture/public_html/wp-content/cache/stale.txt"

# make_point <dir> <stamp> <build> <schema> <marker>
make_point(){
  local dir="$1" stamp="$2" build="$3" schema="$4" marker="$5"
  local sql="$tmp/point.sql" db_sha files_sha db_bytes files_bytes
  mkdir -p "$dir"
  {
    printf -- '-- stub rollback point %s\n' "$stamp"
    printf 'CREATE TABLE dzn_stub (id int);\n'
    head -c 8192 /dev/urandom | base64
  } > "$sql"
  gzip -9 -c "$sql" > "$dir/database.sql.gz"
  printf 'RESTORED_MARKER=%s\n' "$marker" > "$fixture/public_html/rollback-marker.txt"
  tar -C "$fixture" -czf "$dir/public_html.tar.gz" public_html
  db_sha="$(sha256_of "$dir/database.sql.gz")"
  db_bytes="$(wc -c < "$dir/database.sql.gz" | tr -d ' ')"
  files_sha="$(sha256_of "$dir/public_html.tar.gz")"
  files_bytes="$(wc -c < "$dir/public_html.tar.gz" | tr -d ' ')"
  printf '%s  database.sql.gz\n' "$db_sha" > "$dir/database.sql.gz.sha256"
  printf '%s  public_html.tar.gz\n' "$files_sha" > "$dir/public_html.tar.gz.sha256"
  cat > "$dir/manifest.json" <<JSON
{
  "tool": "deployment/qa/backup-point.sh",
  "format": 1,
  "point": "$stamp",
  "created_utc": "2026-01-01T00:00:00Z",
  "environment": "production",
  "build_id": "$build",
  "schema_version": "$schema",
  "retention_keep": 2,
  "wordpress_root": "public_html",
  "database": {"file": "database.sql.gz", "sha256": "$db_sha", "bytes": $db_bytes},
  "files": {"file": "public_html.tar.gz", "sha256": "$files_sha", "bytes": $files_bytes, "excluded": ["public_html/wp-content/cache"]},
  "restore_tool": "deployment/qa/restore-point.sh"
}
JSON
}

# fresh_home <name>: a home with one live WordPress tree and a point root.
fresh_home(){
  local name="$1"
  local home="$tmp/$name"
  mkdir -p "$home/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform" \
    "$home/domains/delnavazan.com/public_html/wp-content/themes/delnavazan-theme/assets/css" \
    "$home/backups/points" "$home/stub-state"
  write_contract_config "$home/domains/delnavazan.com/public_html/wp-config.php" '<?php // live fixture' 'wptest_db'
  printf '<?php // live fixture\n' > "$home/domains/delnavazan.com/public_html/wp-load.php"
  write_plugin_identity "$home/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" "${STUB_BUILD:-main-aaaaaaaaaaaa}" "${STUB_DEPLOYED_SCHEMA:-77}"
  printf '/* live fixture */\n' > "$home/domains/delnavazan.com/public_html/wp-content/themes/delnavazan-theme/assets/css/theme.css"
  printf 'LIVE_MARKER=before-restore\n' > "$home/domains/delnavazan.com/public_html/live-marker.txt"
  : > "$home/stub.log"
  make_point "$home/backups/points/20260101T000000Z" 20260101T000000Z main-aaaaaaaaaaaa 77 restored-old
  printf '%s' "$home"
}

stub_env(){
  local home="$1"
  printf 'HOME=%s PATH=%s DZN_BACKUP_ROOT=%s DZN_STUB_LOG=%s DZN_STUB_STATE=%s DZN_STUB_BUILD=%s DZN_STUB_DEPLOYED_SCHEMA=%s DZN_STUB_DB_SCHEMA=%s DZN_STUB_ENV=%s DZN_STUB_DB_NAME=%s DZN_STUB_DB_USER=%s DZN_STUB_DB_PASSWORD=%s DZN_STUB_DB_HOST=%s DZN_EXPECT_PASSWORD=%s DZN_DUMP_LOG=%s DZN_IMPORT_LOG=%s' \
    "$home" "${STUB_PATH_PREFIX:-}$stub:$PATH" "$home/backups" "$home/stub.log" "$home/stub-state" \
    "${STUB_BUILD:-main-aaaaaaaaaaaa}" "${STUB_DEPLOYED_SCHEMA:-77}" "${STUB_DB_SCHEMA:-77}" "${STUB_ENV:-production}" \
    "${STUB_DB_NAME:-wptest_db}" "${STUB_DB_USER:-wp_user}" "${STUB_DB_PASSWORD:-super-secret-pass}" "${STUB_DB_HOST:-db.example:3307}" \
    "${STUB_DB_PASSWORD:-super-secret-pass}" "$home/mariadb-dump.log" "$home/mariadb-import.log"
}

run_restore(){
  local home="$1"; shift
  # shellcheck disable=SC2046
  env $(stub_env "$home") \
    DZN_BACKUP_WP_ROOT="${STUB_WP_ROOT:-$home/domains/delnavazan.com/public_html}" \
    DZN_STUB_HTTP_STATIC="${STUB_HTTP_STATIC:-200}" \
    DZN_STUB_HTTP_HOME="${STUB_HTTP_HOME:-200}" \
    DZN_STUB_FAIL_DB_EXPORT="${STUB_FAIL_DB_EXPORT:-0}" \
    DZN_STUB_FAIL_IMPORT="${STUB_FAIL_IMPORT:-0}" \
    DZN_DUMP_FAIL="${STUB_DUMP_FAIL:-0}" \
    DZN_IMPORT_FAIL="${STUB_IMPORT_FAIL:-0}" \
    DZN_RESTORE_SMOKE_URL="${STUB_RESTORE_SMOKE_URL:-}" \
    WP_ENVIRONMENT_TYPE="${STUB_WP_ENV_TYPE:-production}" \
    DZN_STUB_FAIL_STAGE_ACTIVATE="${STUB_FAIL_STAGE_ACTIVATE:-0}" \
    DZN_STUB_FAIL_REACTIVATE="${STUB_FAIL_REACTIVATE:-0}" \
    DZN_STUB_ACTIVATE_NO_MARKER="${STUB_ACTIVATE_NO_MARKER:-0}" \
    DZN_STUB_ACTIVATE_OLD_MARKER="${STUB_ACTIVATE_OLD_MARKER:-0}" \
    DZN_STUB_VERIFY_PERSISTENT_MAINTENANCE="${STUB_VERIFY_PERSISTENT_MAINTENANCE:-0}" \
    DZN_STUB_DROP_MAINTENANCE_BEFORE_IMPORT="${STUB_DROP_MAINTENANCE_BEFORE_IMPORT:-0}" \
    DZN_STUB_DROP_MAINTENANCE_AFTER_EXPORT="${STUB_DROP_MAINTENANCE_AFTER_EXPORT:-0}" \
    DZN_STUB_DROP_MAINTENANCE_DURING_FALLBACK_DISCOVERY="${STUB_DROP_MAINTENANCE_DURING_FALLBACK_DISCOVERY:-0}" \
    DZN_STUB_LIVE_ROOT="${STUB_WP_ROOT:-$home/domains/delnavazan.com/public_html}" \
    DZN_BACKUP_ROOT="${STUB_BACKUP_ROOT:-$home/backups}" \
    bash "$restore_sh" "$@"
}

expect_refusal(){
  local label="$1" needle="$2"; shift 2
  local home out
  home="$(fresh_home "refuse-$label")"
  if out="$(run_restore "$home" "$@" 2>&1)"; then
    fail "restore should have refused: $label"
  fi
  case "$out" in
    *"$needle"*) : ;;
    *) fail "restore refusal $label did not mention '$needle'; got: $out" ;;
  esac
  if grep -q 'db import' "$home/stub.log"; then
    fail "restore refusal $label reached the database import"
  fi
  if [[ -f "$home/mariadb-import.log" ]] && grep -q '^ARGS=' "$home/mariadb-import.log"; then
    fail "restore refusal $label reached the direct database import fallback"
  fi
  if grep -q 'maintenance-mode activate' "$home/stub.log"; then
    fail "restore refusal $label opened a maintenance window"
  fi
  pass "restore refuses $label"
}

# --------------------------------------------------------- backup run ------
bhome="$tmp/backup-home"
mkdir -p "$bhome/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform" \
  "$bhome/domains/delnavazan.com/public_html/wp-content/themes/delnavazan-theme/assets/css" \
  "$bhome/domains/delnavazan.com/public_html/wp-content/cache" "$bhome/stub-state"
write_contract_config "$bhome/domains/delnavazan.com/public_html/wp-config.php" '<?php // live fixture' 'wptest_db'
printf '<?php // live fixture\n' > "$bhome/domains/delnavazan.com/public_html/wp-load.php"
write_plugin_identity "$bhome/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" "${STUB_BUILD:-main-aaaaaaaaaaaa}" "${STUB_DEPLOYED_SCHEMA:-77}"
printf '/* live fixture */\n' > "$bhome/domains/delnavazan.com/public_html/wp-content/themes/delnavazan-theme/assets/css/theme.css"
printf 'must-never-be-archived\n' > "$bhome/domains/delnavazan.com/public_html/wp-content/cache/stale.txt"
: > "$bhome/stub.log"

run_backup(){
  local home="$1"
  env HOME="$home" PATH="${STUB_PATH_PREFIX:-}$stub:$PATH" DZN_BACKUP_ROOT="$home/backups" \
    DZN_STUB_LOG="$home/stub.log" DZN_STUB_STATE="$home/stub-state" \
    DZN_STUB_BUILD="${STUB_BUILD:-main-aaaaaaaaaaaa}" \
    DZN_STUB_DEPLOYED_SCHEMA="${STUB_DEPLOYED_SCHEMA:-77}" \
    DZN_STUB_DB_SCHEMA="${STUB_DB_SCHEMA:-77}" \
    DZN_STUB_ENV="${STUB_ENV:-production}" \
    bash "$backup_sh"
}

if ! backup_out="$(run_backup "$bhome" 2>&1)"; then
  fail "backup-point.sh failed on a stubbed production host: $backup_out"
fi
case "$backup_out" in
  *'ROLLBACK_POINT=ok'*) : ;;
  *) fail "backup run did not report ROLLBACK_POINT=ok: $backup_out" ;;
esac
case "$backup_out" in
  *'OFFSITE=skipped'*) : ;;
  *) fail "an unset DZN_BACKUP_REMOTE must be a documented skip: $backup_out" ;;
esac
backup_point="$(printf '%s\n' "$backup_out" | sed -n 's/^POINT=//p' | head -1)"
[[ -d "$backup_point" ]] || fail 'backup run did not create a rollback point'
[[ -s "$backup_point/manifest.json" ]] || fail 'backup point has no manifest'
grep -Fq '"build_id": "main-aaaaaaaaaaaa"' "$backup_point/manifest.json" || fail 'manifest does not record the build identity'
grep -Fq '"schema_version": "77"' "$backup_point/manifest.json" || fail 'manifest does not record the schema version'
grep -Fq '"point":' "$backup_point/manifest.json" || fail 'manifest does not record the point'
[[ "$(stat -c '%a' "$backup_point" 2>/dev/null || stat -f '%Lp' "$backup_point")" == '700' ]] || fail 'rollback point directory must be 0700'
if tar -tzf "$backup_point/public_html.tar.gz" | grep -q 'wp-content/cache'; then
  fail 'file archive must exclude wp-content/cache'
fi
db_sha="$(sha256_of "$backup_point/database.sql.gz")"
grep -Fq "$db_sha" "$backup_point/database.sql.gz.sha256" || fail 'database sidecar does not match the archive'
files_sha="$(sha256_of "$backup_point/public_html.tar.gz")"
grep -Fq "$files_sha" "$backup_point/public_html.tar.gz.sha256" || fail 'file sidecar does not match the archive'
gzip -t "$backup_point/database.sql.gz" || fail 'database archive is not valid gzip'
tar -tzf "$backup_point/public_html.tar.gz" >/dev/null || fail 'file archive is not a valid tar'
pass 'backup takes a verified point and documents the off-site skip'

# ------------------------------------------------ direct dump fallback ------
fbhome="$tmp/backup-fallback-home"
mkdir -p "$fbhome/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform" \
  "$fbhome/domains/delnavazan.com/public_html/wp-content/themes/delnavazan-theme/assets/css" \
  "$fbhome/stub-state"
write_contract_config "$fbhome/domains/delnavazan.com/public_html/wp-config.php" '<?php // live fixture' 'wptest_db'
printf '<?php // live fixture\n' > "$fbhome/domains/delnavazan.com/public_html/wp-load.php"
write_plugin_identity "$fbhome/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
printf '/* live fixture */\n' > "$fbhome/domains/delnavazan.com/public_html/wp-content/themes/delnavazan-theme/assets/css/theme.css"
: > "$fbhome/stub.log"
fb_dump_log="$fbhome/mariadb-dump.log"
: > "$fb_dump_log"
if ! fb_out="$(env HOME="$fbhome" PATH="$stub:$PATH" DZN_BACKUP_ROOT="$fbhome/backups" \
  DZN_STUB_LOG="$fbhome/stub.log" DZN_STUB_STATE="$fbhome/stub-state" \
  DZN_STUB_BUILD='main-aaaaaaaaaaaa' DZN_STUB_DEPLOYED_SCHEMA=77 DZN_STUB_DB_SCHEMA=77 \
  DZN_STUB_ENV=production DZN_STUB_FAIL_DB_EXPORT=1 \
  DZN_STUB_DB_NAME=wptest_db DZN_STUB_DB_USER=wp_user DZN_STUB_DB_PASSWORD=super-secret-pass \
  DZN_STUB_DB_HOST='db.example:3307' DZN_DUMP_LOG="$fb_dump_log" DZN_EXPECT_PASSWORD='super-secret-pass' \
  bash "$backup_sh" 2>&1)"; then
  fail "backup-point.sh direct dump fallback failed: $fb_out"
fi
case "$fb_out" in
  *'DB_EXPORT=direct-fallback'*'ROLLBACK_POINT=ok'*|*'ROLLBACK_POINT=ok'*'DB_EXPORT=direct-fallback'*) : ;;
  *) fail "direct dump fallback did not report the expected markers: $fb_out" ;;
esac
grep -q 'wp db export ' "$fbhome/stub.log" || fail 'fallback test did not attempt WP-CLI db export first'
case "$(cat "$fb_dump_log")" in
  *'--no-defaults --protocol=TCP --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 --host=db.example --port=3307 --user=wp_user wptest_db'*) : ;;
  *) fail "mariadb-dump did not receive the expected safe arguments: $(cat "$fb_dump_log")" ;;
esac
if grep -Fq 'super-secret-pass' "$fb_dump_log"; then
  fail 'database password leaked into the dump log/argv'
fi
if grep -Eq 'super-secret-pass' "$fbhome/stub.log"; then
  fail 'database password leaked into the WP-CLI stub log'
fi
fb_point="$(printf '%s\n' "$fb_out" | sed -n 's/^POINT=//p' | head -1)"
[[ -d "$fb_point" ]] || fail 'direct dump fallback did not create a rollback point'
fb_sha="$(sha256_of "$fb_point/database.sql.gz")"
grep -Fq "$fb_sha" "$fb_point/database.sql.gz.sha256" || fail 'direct dump fallback sidecar does not match archive'
grep -Fq "\"sha256\": \"$fb_sha\"" "$fb_point/manifest.json" || fail 'direct dump fallback manifest does not bind the archive hash'
gzip -t "$fb_point/database.sql.gz" || fail 'direct dump fallback archive is invalid gzip'
gzip -dc "$fb_point/database.sql.gz" > "$tmp/fallback.sql"
fb_expected_sha="$(sed -n 's/^DUMP_SHA=\([0-9a-f]*\) BYTES=.*$/\1/p' "$fb_dump_log" | head -1)"
fb_expected_bytes="$(sed -n 's/^DUMP_SHA=[0-9a-f]* BYTES=\([0-9]*\)$/\1/p' "$fb_dump_log" | head -1)"
[[ -n "$fb_expected_sha" && -n "$fb_expected_bytes" ]] || fail 'mariadb-dump stub did not record source hash/bytes'
[[ "$(sha256_of "$tmp/fallback.sql")" == "$fb_expected_sha" && "$(wc -c < "$tmp/fallback.sql" | tr -d ' ')" == "$fb_expected_bytes" ]] \
  || fail 'fallback archive does not reproduce the exact direct dump bytes'
head -n 3 "$tmp/fallback.sql" | grep -Fq 'STUB_MARIADB_DUMP_MARKER' || fail 'fallback archive is missing the dump marker'
grep -Fq 'CREATE TABLE wp_posts' "$tmp/fallback.sql" || fail 'fallback archive is missing CREATE TABLE statements'
grep -Fq 'INSERT INTO wp_posts VALUES (20000,"synthetic-row-20000");' "$tmp/fallback.sql" || fail 'fallback archive is truncated'
pass 'direct dump fallback preserves exact bytes, safe argv/MYSQL_PWD, manifest and sidecar'

# The fallback point is accepted and consumed by restore-point.sh.
fb_restore_home="$(fresh_home 'fallback-restore')"
rm -rf "$fb_restore_home/backups/points/20260101T000000Z"
mkdir -p "$fb_restore_home/backups/points"
fb_stamp="$(basename "$fb_point")"
cp -R "$fb_point" "$fb_restore_home/backups/points/$fb_stamp"
if ! fb_restore_out="$(run_restore "$fb_restore_home" --point "$fb_stamp" --confirm RESTORE 2>&1)"; then
  fail "restore-point.sh rejected the direct dump fallback point: $fb_restore_out"
fi
case "$fb_restore_out" in
  *'RESTORE=ok'*) : ;;
  *) fail "restore-point.sh did not report RESTORE=ok for the fallback point: $fb_restore_out" ;;
esac
grep -Fq "STUB_DB_IMPORTED bytes=$fb_expected_bytes" "$fb_restore_home/stub.log" \
  || fail 'restore-point.sh did not import the exact fallback dump bytes'
pass 'restore-point.sh accepts and consumes the direct dump fallback archive'

# The deploy preflight's own direct dump fallback is exercised with the same stubs.
deploy_root="$tmp/deploy-fallback-root/domains/delnavazan.com/public_html"
mkdir -p "$deploy_root" "$tmp/deploy-fallback-state"
: > "$tmp/deploy-fallback-state/state"
: > "$tmp/deploy-wp.log"
: > "$tmp/deploy-dump.log"
deploy_target="$tmp/deploy-fallback.sql"
{
  printf 'set -Eeuo pipefail\n'
  awk '/^export_database\(\)\{/{f=1} f{print} f&&/^}$/{exit}' "$deploy_sh"
} > "$tmp/deploy-export.sh"
[[ -s "$tmp/deploy-export.sh" ]] || fail 'could not extract production-deploy.sh export_database helper'
if ! env root="$deploy_root" PATH="$stub:$PATH" DZN_STUB_LOG="$tmp/deploy-wp.log" DZN_STUB_STATE="$tmp/deploy-fallback-state" \
  DZN_STUB_FAIL_DB_EXPORT=1 DZN_STUB_DB_NAME=wptest_db DZN_STUB_DB_USER=wp_user \
  DZN_STUB_DB_PASSWORD=super-secret-pass DZN_STUB_DB_HOST='db.example:3307' \
  DZN_DUMP_LOG="$tmp/deploy-dump.log" DZN_EXPECT_PASSWORD='super-secret-pass' \
  bash -c 'source "$1"; export_database "$2"' _ "$tmp/deploy-export.sh" "$deploy_target" > "$tmp/deploy-export.out" 2>&1; then
  fail "production-deploy.sh export_database fallback failed: $(cat "$tmp/deploy-export.out")"
fi
grep -Fq 'WP-CLI db export was unavailable; the preflight backup used the direct dump fallback.' "$tmp/deploy-export.out" \
  || fail 'deploy fallback did not emit the documented fallback notice'
[[ -s "$deploy_target" ]] || fail 'deploy fallback did not write the dump'
grep -Fq "DUMP_SHA=$(sha256_of "$deploy_target") BYTES=$(wc -c < "$deploy_target" | tr -d ' ')" "$tmp/deploy-dump.log" \
  || fail 'deploy fallback output does not match the exact direct dump bytes'
grep -Fq -- '--add-drop-table --single-transaction --quick --default-character-set=utf8mb4 --host=db.example --port=3307 --user=wp_user wptest_db' "$tmp/deploy-dump.log" \
  || fail 'deploy fallback dump arguments are wrong'
if grep -Fq 'super-secret-pass' "$tmp/deploy-dump.log" "$tmp/deploy-wp.log"; then
  fail 'deploy fallback leaked the database password into argv/logs'
fi
pass 'production-deploy.sh direct dump fallback preserves exact bytes and safe credentials'

# Second and third runs prove retention keeps the newest two.
sleep 1
run_backup "$bhome" >/dev/null 2>&1 || fail 'second backup run failed'
sleep 1
run_backup "$bhome" >/dev/null 2>&1 || fail 'third backup run failed'
point_count="$(cd "$bhome/backups/points" && ls -1 | grep -Ec '^[0-9]{8}T[0-9]{6}Z$')"
[[ "$point_count" == '2' ]] || fail "retention must keep exactly two points, found $point_count"
pass 'repeated backup runs keep exactly two points'

# Backup refusal paths through the stub.
refuse_backup(){
  local label="$1" needle="$2"
  local home out
  home="$tmp/backup-refuse-$label"
  mkdir -p "$home/stub-state"
  cp -R "$bhome/domains" "$home/domains"
  write_plugin_identity "$home/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" "${STUB_BUILD:-main-aaaaaaaaaaaa}" "${STUB_DEPLOYED_SCHEMA:-77}"
  : > "$home/stub.log"
  if out="$(run_backup "$home" 2>&1)"; then
    fail "backup should have refused: $label"
  fi
  case "$out" in
    *"$needle"*) : ;;
    *) fail "backup refusal $label did not mention '$needle'; got: $out" ;;
  esac
  if [[ -d "$home/backups/points" ]] && [[ -n "$(ls -A "$home/backups/points" 2>/dev/null)" ]]; then
    fail "backup refusal $label still left a rollback point behind"
  fi
  pass "backup refuses $label"
}
( STUB_ENV=local
  refuse_backup 'non-production-environment' "not 'production'" )
( STUB_BUILD=dev
  refuse_backup 'no-deployed-build' 'deployed build identity' )
( STUB_DB_SCHEMA=not-a-schema
  refuse_backup 'no-schema-version' 'dzn_platform_schema_version' )

# tar exit status >= 2 must fail the backup as a tar failure, not be lost.
real_tar="$(command -v tar)"
tar_fail_bin="$tmp/tar-fail-bin"
mkdir -p "$tar_fail_bin"
cat > "$tar_fail_bin/tar" <<STUB
#!/usr/bin/env bash
for arg in "\$@"; do
  if [[ "\$arg" == '-czf' ]]; then exit 2; fi
done
exec "$real_tar" "\$@"
STUB
chmod +x "$tar_fail_bin/tar"
tar_fail_home="$tmp/backup-tar-fail"
mkdir -p "$tar_fail_home/stub-state"
cp -R "$bhome/domains" "$tar_fail_home/domains"
: > "$tar_fail_home/stub.log"
if tar_fail_out="$(STUB_PATH_PREFIX="$tar_fail_bin:" run_backup "$tar_fail_home" 2>&1)"; then
  fail 'backup accepted a tar exit status >= 2'
fi
case "$tar_fail_out" in
  *'file archive failed (tar exit 2)'*) : ;;
  *) fail "backup did not report the tar exit status: $tar_fail_out" ;;
esac
if [[ -d "$tar_fail_home/backups/points" ]] && [[ -n "$(ls -A "$tar_fail_home/backups/points" 2>/dev/null)" ]]; then
  fail 'tar failure left a rollback point behind'
fi
pass 'backup fails on tar exit status >= 2 and cleans the partial point'

# -------------------------------------------------------- restore refusals --
expect_refusal 'missing-confirm-token' 'requires the exact token --confirm RESTORE' \
  --point 20260101T000000Z
expect_refusal 'wrong-confirm-token' 'requires the exact token --confirm RESTORE' \
  --point 20260101T000000Z --confirm restore
expect_refusal 'missing-point' 'rollback point is missing' \
  --point 20200101T000000Z --confirm RESTORE

# A root that is not the canonical production path is refused unless the
# operator explicitly asks for a drill copy.
alt_home="$(fresh_home 'alt-root')"
mkdir -p "$alt_home/elsewhere/public_html"
printf '<?php // alt fixture\n' > "$alt_home/elsewhere/public_html/wp-config.php"
printf '<?php // alt fixture\n' > "$alt_home/elsewhere/public_html/wp-load.php"
alt_rc=0
( STUB_WP_ROOT="$alt_home/elsewhere/public_html"
  run_restore "$alt_home" --point 20260101T000000Z --confirm RESTORE > "$tmp/alt-root.out" 2>&1 ) || alt_rc=$?
if (( alt_rc == 0 )); then
  fail 'restore accepted a non-canonical root without --allow-alt-root'
fi
grep -Fq 'is not the canonical production root' "$tmp/alt-root.out" \
  || fail "non-canonical root refusal did not name the guard: $(cat "$tmp/alt-root.out")"
if grep -q 'db import' "$alt_home/stub.log"; then
  fail 'non-canonical root refusal reached the database import'
fi
pass 'restore refuses a non-canonical root without --allow-alt-root'

# A corrupt archive must abort before anything is touched.
corrupt_home="$(fresh_home 'corrupt')"
printf 'X' >> "$corrupt_home/backups/points/20260101T000000Z/database.sql.gz"
if corrupt_out="$(run_restore "$corrupt_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore accepted a corrupt database archive'
fi
case "$corrupt_out" in
  *'SHA-256 mismatch'*|*'size does not match'*) : ;;
  *) fail "corrupt archive refusal did not mention the checksum: $corrupt_out" ;;
esac
grep -Fq 'LIVE_MARKER=before-restore' "$corrupt_home/domains/delnavazan.com/public_html/live-marker.txt" \
  || fail 'corrupt archive refusal modified the live tree'
if grep -q 'db import' "$corrupt_home/stub.log"; then
  fail 'corrupt archive refusal reached the database import'
fi
[[ ! -f "$corrupt_home/stub-state/active" ]] || fail 'corrupt archive refusal enabled maintenance mode'
pass 'restore refuses a corrupt archive before touching the site'

# A rollback point older than the deployed code schema must refuse unless forced.
( STUB_DEPLOYED_SCHEMA=78
  expect_refusal 'older-schema' 'OLDER than the deployed code schema' \
    --point 20260101T000000Z --confirm RESTORE )

# ---------------------------------------------------------- restore dry run --
dry_home="$(fresh_home 'dry-run')"
if ! dry_out="$(run_restore "$dry_home" --point 20260101T000000Z --dry-run --confirm RESTORE 2>&1)"; then
  fail "restore --dry-run failed on a valid point: $dry_out"
fi
case "$dry_out" in
  *'DRY_RUN=ok'*) : ;;
  *) fail 'restore --dry-run did not report DRY_RUN=ok' ;;
esac
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$dry_home/stub.log"; then
  fail 'restore --dry-run mutated state'
fi
grep -Fq 'LIVE_MARKER=before-restore' "$dry_home/domains/delnavazan.com/public_html/live-marker.txt" \
  || fail 'restore --dry-run modified the live tree'
pass 'restore --dry-run verifies without mutating anything'

# --------------------------------------------------------- restore success --
ok_home="$(fresh_home 'happy')"
if ! ok_out="$(run_restore "$ok_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "restore failed on a valid point: $ok_out"
fi
case "$ok_out" in
  *'RESTORE=ok'*) : ;;
  *) fail "restore did not report RESTORE=ok: $ok_out" ;;
esac
grep -Fq 'RESTORED_MARKER=restored-old' "$ok_home/domains/delnavazan.com/public_html/rollback-marker.txt" \
  || fail 'restore did not replace the live application files'
[[ ! -f "$ok_home/domains/delnavazan.com/public_html/live-marker.txt" ]] \
  || fail 'restore left a file that exists only in the newer live tree'
compgen -G "$ok_home/domains/delnavazan.com/public_html.dzn-pre-restore-*" >/dev/null \
  || fail 'restore did not keep the previous tree for the operator'
[[ -s "$ok_home/backups/pre-restore/20260101T000000Z.sql.gz" || -n "$(ls -1 "$ok_home/backups/pre-restore" 2>/dev/null)" ]] \
  || fail 'restore did not take a pre-restore database export'
[[ ! -f "$ok_home/stub-state/active" ]] || fail 'restore left maintenance mode enabled after a healthy smoke'
[[ ! -f "$ok_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'restore left a maintenance marker in the restored tree after a healthy smoke'
grep -q 'maintenance-mode activate path=.*/\.dzn-restore-' "$ok_home/stub.log" || fail 'restore did not activate maintenance in the restored staging tree before the swap'
grep -q 'STUB_DB_IMPORTED' "$ok_home/stub.log" || fail 'restore never imported the database'

order(){
  grep -n "$1" "$ok_home/stub.log" | head -1 | cut -d: -f1
}
maintenance_line="$(order 'maintenance-mode activate')"
export_line="$(order 'wp db export')"
import_line="$(order 'db import')"
flush_line="$(order 'cache flush')"
deactivate_line="$(order 'maintenance-mode deactivate')"
home_smoke_line="$(grep -n 'curl https://delnavazan.com/$' "$ok_home/stub.log" | head -1 | cut -d: -f1)"
for name in maintenance_line export_line import_line flush_line deactivate_line home_smoke_line; do
  eval "value=\$$name"
  [[ -n "${value:-}" ]] || fail "restore log is missing the $name step"
done
(( maintenance_line < export_line )) || fail 'maintenance must be active before the pre-restore export'
(( export_line < import_line )) || fail 'the pre-restore export must precede the database import'
(( import_line < flush_line )) || fail 'the cache flush must follow the database and file restore'
(( flush_line < deactivate_line )) || fail 'maintenance must stay active until the restore is verified'
(( deactivate_line < home_smoke_line )) || fail 'the homepage smoke must run after maintenance is deactivated'
pass 'restore orders verification, maintenance, database-before-files, flush, deactivate and smoke'
# Explicit point pinning: with a newer complete point present, dry-run and restore must both stay
# on the explicitly approved older point selected by --point.
pin_home="$(fresh_home 'point-pinning')"
make_point "$pin_home/backups/points/20260102T000000Z" 20260102T000000Z main-aaaaaaaaaaaa 77 newer-point-marker
if ! pin_dry="$(run_restore "$pin_home" --point 20260101T000000Z --dry-run --confirm RESTORE 2>&1)"; then
  fail "point-pinned dry-run failed: $pin_dry"
fi
case "$pin_dry" in *'DRY_RUN=ok point=20260101T000000Z'*) : ;; *) fail "point-pinned dry-run did not report the explicit point: $pin_dry" ;; esac
if ! pin_ok="$(run_restore "$pin_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "point-pinned restore failed: $pin_ok"
fi
case "$pin_ok" in *'RESTORE=ok point=20260101T000000Z'*) : ;; *) fail "point-pinned restore did not report the explicit point: $pin_ok" ;; esac
grep -Fq 'RESTORED_MARKER=restored-old' "$pin_home/domains/delnavazan.com/public_html/rollback-marker.txt" || fail 'point-pinned restore used the newer point instead of the approved explicit point'
pass 'explicit --point keeps dry-run and restore pinned to the approved point when a newer complete point exists'


# ----------------------------------------------- restore fails closed on smoke --
smoke_home="$(fresh_home 'smoke-fail')"
smoke_rc=0
( STUB_HTTP_HOME=500
  run_restore "$smoke_home" --point 20260101T000000Z --confirm RESTORE > "$tmp/smoke-fail.out" 2>&1 ) || smoke_rc=$?
if (( smoke_rc == 0 )); then
  fail 'restore accepted a failing homepage smoke'
fi
smoke_out="$(cat "$tmp/smoke-fail.out")"
case "$smoke_out" in
  *'maintenance mode re-activated'*|*'maintenance mode remains active'*) : ;;
  *) fail "smoke failure did not leave production closed: $smoke_out" ;;
esac
[[ -f "$smoke_home/stub-state/active" ]] || fail 'smoke failure must re-activate maintenance mode'
[[ -f "$smoke_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'smoke failure must leave the restored tree in maintenance mode'
grep -Fq 'PHP_INT_MAX' "$smoke_home/domains/delnavazan.com/public_html/.maintenance" || fail 'smoke failure maintenance barrier is not the non-expiring operator-cleared marker'
pass 'restore re-activates maintenance and fails closed on a failed smoke'

# --------------------------------------------- import failure keeps the files --
import_home="$(fresh_home 'import-fail')"
import_before="$(sha256_of "$import_home/domains/delnavazan.com/public_html/live-marker.txt")"
import_rc=0
( STUB_FAIL_IMPORT=1 STUB_IMPORT_FAIL=1
  run_restore "$import_home" --point 20260101T000000Z --confirm RESTORE > "$tmp/import-fail.out" 2>&1 ) || import_rc=$?
if (( import_rc == 0 )); then
  fail 'restore accepted a failing database import'
fi
import_out="$(cat "$tmp/import-fail.out")"
case "$import_out" in
  *'database import failed'*) : ;;
  *) fail "import failure did not name the database import: $import_out" ;;
esac
[[ "$(sha256_of "$import_home/domains/delnavazan.com/public_html/live-marker.txt")" == "$import_before" ]] \
  || fail 'a failed database import must leave the application files untouched'
[[ -f "$import_home/stub-state/active" ]] || fail 'a failed database import must leave maintenance mode active'
grep -q '^ARGS=' "$import_home/mariadb-import.log" || fail 'a WP-CLI import failure must attempt the direct import fallback'
pass 'a failed database import leaves the application files and maintenance untouched'

# ------------------------------------ restore direct dump/import fallback ---
# WP-CLI db export unavailable (production host condition): the pre-restore
# safety copy must fall back to the direct client dump with safe credentials.
export_fb_home="$(fresh_home 'restore-export-fallback')"
if ! export_fb_out="$(STUB_FAIL_DB_EXPORT=1 run_restore "$export_fb_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "restore failed when only WP-CLI db export was unavailable: $export_fb_out"
fi
case "$export_fb_out" in
  *'RESTORE=ok'*) : ;;
  *) fail "restore did not report RESTORE=ok with export fallback: $export_fb_out" ;;
esac
grep -Fq 'DB_EXPORT=direct-fallback' <<<"$export_fb_out" || fail 'restore export fallback did not report its marker'
grep -Fq 'wp db export ' "$export_fb_home/stub.log" || fail 'restore export fallback did not attempt WP-CLI db export first'
grep -Fq 'config get DB_PASSWORD' "$export_fb_home/stub.log" || fail 'restore export fallback did not read the WordPress database config'
grep -Fq -- '--no-defaults --protocol=TCP --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 --host=db.example --port=3307 --user=wp_user wptest_db' "$export_fb_home/mariadb-dump.log" \
  || fail "restore export fallback arguments are wrong: $(cat "$export_fb_home/mariadb-dump.log")"
if grep -Fq 'super-secret-pass' "$export_fb_home/mariadb-dump.log" "$export_fb_home/stub.log" || grep -Fq 'super-secret-pass' <<<"$export_fb_out"; then
  fail 'restore export fallback leaked the database password'
fi
pre_file="$(find "$export_fb_home/backups/pre-restore" -maxdepth 1 -type f -name '*.sql.gz' -print -quit 2>/dev/null || true)"
[[ -n "$pre_file" && -s "$pre_file" ]] || fail 'restore export fallback did not write the pre-restore safety copy'
gzip -t "$pre_file" || fail 'restore export fallback pre-restore copy is invalid gzip'
pre_sha="$(sha256_of "$pre_file")"
pre_sidecar_sha="$(awk '{print $1}' "$pre_file.sha256")"
[[ "$pre_sha" == "$pre_sidecar_sha" ]] || fail 'restore export fallback sidecar does not match the pre-restore copy'
gzip -dc "$pre_file" > "$tmp/pre-restore-fallback.sql"
fb_dump_sha="$(sed -n 's/^DUMP_SHA=\([0-9a-f]*\) BYTES=.*$/\1/p' "$export_fb_home/mariadb-dump.log" | head -1)"
fb_dump_bytes="$(sed -n 's/^DUMP_SHA=[0-9a-f]* BYTES=\([0-9]*\)$/\1/p' "$export_fb_home/mariadb-dump.log" | head -1)"
[[ "$(sha256_of "$tmp/pre-restore-fallback.sql")" == "$fb_dump_sha" && "$(wc -c < "$tmp/pre-restore-fallback.sql" | tr -d ' ')" == "$fb_dump_bytes" ]] \
  || fail 'pre-restore fallback archive does not reproduce the exact direct dump bytes'
grep -Fq 'STUB_MARIADB_DUMP_MARKER' "$tmp/pre-restore-fallback.sql" || fail 'pre-restore fallback archive is missing the dump marker'
grep -Fq 'CREATE TABLE wp_posts' "$tmp/pre-restore-fallback.sql" && grep -Fq 'synthetic-row-20000' "$tmp/pre-restore-fallback.sql" \
  || fail 'pre-restore fallback archive is incomplete or truncated'
pass 'restore pre-restore export falls back to direct dump with exact bytes and safe credentials'

# WP-CLI db import unavailable: the verified point must import through the
# direct client fallback and complete the same verified restore.
import_fb_home="$(fresh_home 'restore-import-fallback')"
if ! import_fb_out="$(STUB_FAIL_IMPORT=1 run_restore "$import_fb_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "restore failed when only WP-CLI db import was unavailable: $import_fb_out"
fi
case "$import_fb_out" in
  *'DB_IMPORT=direct-fallback'*'RESTORE=ok'*|*'RESTORE=ok'*'DB_IMPORT=direct-fallback'*) : ;;
  *) fail "restore import fallback did not report the expected markers: $import_fb_out" ;;
esac
grep -Fq 'wp db import -' "$import_fb_home/stub.log" || fail 'restore import fallback did not attempt WP-CLI db import first'
grep -Fq 'wp db export ' "$import_fb_home/stub.log" || fail 'restore import fallback bypassed the WP-CLI pre-restore export'
grep -Fq -- '--no-defaults --protocol=TCP --default-character-set=utf8mb4 --host=db.example --port=3307 --user=wp_user wptest_db' "$import_fb_home/mariadb-import.log" \
  || fail "restore import fallback arguments are wrong: $(cat "$import_fb_home/mariadb-import.log")"
if grep -Fq 'super-secret-pass' "$import_fb_home/mariadb-import.log" "$import_fb_home/stub.log" || grep -Fq 'super-secret-pass' <<<"$import_fb_out"; then
  fail 'restore import fallback leaked the database password'
fi
[[ "$(grep -c '^ARGS=' "$import_fb_home/mariadb-import.log")" == '1' ]] || fail 'restore import fallback invoked the direct client more than once'
gzip -dc "$import_fb_home/backups/points/20260101T000000Z/database.sql.gz" > "$tmp/point-import.sql"
expected_import_sha="$(sha256_of "$tmp/point-import.sql")"
expected_import_bytes="$(wc -c < "$tmp/point-import.sql" | tr -d ' ')"
grep -Fq "IMPORT_SHA=$expected_import_sha BYTES=$expected_import_bytes" "$import_fb_home/mariadb-import.log" \
  || fail 'restore import fallback did not pass the exact decompressed point database bytes'
grep -Fq 'RESTORED_MARKER=restored-old' "$import_fb_home/domains/delnavazan.com/public_html/rollback-marker.txt" \
  || fail 'restore import fallback did not complete the application file restore'
[[ ! -f "$import_fb_home/stub-state/active" ]] || fail 'restore import fallback left maintenance mode enabled after a healthy smoke'
pass 'restore database import falls back to the direct client with exact bytes and safe credentials'

# Total pre-restore export failure must stop before touching the database or
# files, leave maintenance active and leave no partial archive behind.
export_fail_home="$(fresh_home 'restore-export-fallback-fail')"
export_fail_before="$(sha256_of "$export_fail_home/domains/delnavazan.com/public_html/live-marker.txt")"
export_fail_rc=0
( STUB_FAIL_DB_EXPORT=1 STUB_DUMP_FAIL=1
  run_restore "$export_fail_home" --point 20260101T000000Z --confirm RESTORE > "$tmp/export-fallback-fail.out" 2>&1 ) || export_fail_rc=$?
if (( export_fail_rc == 0 )); then
  fail 'restore accepted an unavailable pre-restore export fallback'
fi
grep -Fq 'pre-restore database export failed' "$tmp/export-fallback-fail.out" \
  || fail "pre-restore export failure did not name the export: $(cat "$tmp/export-fallback-fail.out")"
if grep -q 'db import' "$export_fail_home/stub.log" || { [[ -f "$export_fail_home/mariadb-import.log" ]] && grep -q '^ARGS=' "$export_fail_home/mariadb-import.log"; }; then
  fail 'a failed pre-restore export must stop before the database import'
fi
[[ "$(sha256_of "$export_fail_home/domains/delnavazan.com/public_html/live-marker.txt")" == "$export_fail_before" ]] \
  || fail 'a failed pre-restore export must leave the application files untouched'
[[ -f "$export_fail_home/stub-state/active" ]] || fail 'a failed pre-restore export must leave maintenance mode active'
if find "$export_fail_home/backups/pre-restore" -maxdepth 1 -type f -print -quit 2>/dev/null | grep -q .; then
  fail 'a failed pre-restore export left a partial archive behind'
fi
if grep -Fq 'super-secret-pass' "$export_fail_home/mariadb-dump.log" "$export_fail_home/stub.log" "$tmp/export-fallback-fail.out"; then
  fail 'failed pre-restore export leaked the database password'
fi
pass 'restore fails closed when both pre-restore export paths fail'

# ----------------------------------------- isolated config override (drill) --
# The restored archive contains production wp-config credentials/salts. A drill
# on a non-canonical root may stage an isolated config instead, but it can never
# touch the canonical production wp-config.php and never mutates on refusal.
override_file="$tmp/isolated-wp-config.php"
write_contract_config "$override_file" '<?php' 'isolated_drill' '127.0.0.1:3307'
chmod 600 "$override_file"

expect_refusal 'override-without-alt-root' 'requires --allow-alt-root' \
  --point 20260101T000000Z --confirm RESTORE --config-override "$override_file"

allow_home="$(fresh_home 'override-canonical')"
if out="$(run_restore "$allow_home" --point 20260101T000000Z --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  fail 'restore allowed a config override on the canonical production root'
fi
case "$out" in
  *'may not replace the canonical production wp-config.php'*) : ;;
  *) fail "canonical-root config override refusal did not name the guard: $out" ;;
esac
grep -Fq '<?php // live fixture' "$allow_home/domains/delnavazan.com/public_html/wp-config.php" \
  || fail 'canonical-root config override refusal modified the live wp-config.php'
if grep -qE 'maintenance-mode activate|db import' "$allow_home/stub.log"; then
  fail 'canonical-root config override refusal mutated state'
fi

alt_override_home="$(fresh_home 'override-alt')"
mkdir -p "$alt_override_home/elsewhere/public_html"
write_contract_config "$alt_override_home/elsewhere/public_html/wp-config.php" '<?php // alt fixture' 'isolated_drill' '127.0.0.1:3307'
printf '<?php // alt fixture\n' > "$alt_override_home/elsewhere/public_html/wp-load.php"
write_plugin_identity "$alt_override_home/elsewhere/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'

expect_override_refusal(){
  local label="$1" needle="$2" override_arg="$3"
  local out line
  if out="$(STUB_WP_ROOT="$alt_override_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
    run_restore "$alt_override_home" --point 20260101T000000Z --confirm RESTORE --allow-alt-root --config-override "$override_arg" 2>&1)"; then
    fail "restore accepted config override refusal case: $label"
  fi
  case "$out" in
    *"$needle"*) : ;;
    *) fail "config override refusal $label did not mention '$needle': $out" ;;
  esac
  if grep -qE 'maintenance-mode activate|db import' "$alt_override_home/stub.log"; then
    fail "config override refusal $label mutated state"
  fi
  grep -Fq '<?php // alt fixture' "$alt_override_home/elsewhere/public_html/wp-config.php" \
    || fail "config override refusal $label modified the live wp-config.php"
}

expect_override_refusal 'relative-path' '--config-override must be an absolute path' 'relative-wp-config.php'
symlink_override="$tmp/override-link.php"
ln -s "$override_file" "$symlink_override"
expect_override_refusal 'symlink' 'isolated config override is missing or unreadable' "$symlink_override"
expect_override_refusal 'missing-file' 'isolated config override is missing or unreadable' "$tmp/does-not-exist.php"
unreadable_override="$tmp/unreadable-wp-config.php"
printf '%s\n' '<?php // unreadable override' > "$unreadable_override"
chmod 000 "$unreadable_override"
if [[ ! -r "$unreadable_override" ]]; then
  expect_override_refusal 'unreadable-file' 'isolated config override is missing or unreadable' "$unreadable_override"
fi
chmod 600 "$unreadable_override"
bad_override="$tmp/bad-wp-config.php"
printf '%s\n' '<?php this is not valid php' > "$bad_override"
expect_override_refusal 'invalid-php' 'isolated config override is not valid PHP' "$bad_override"
prod_config_source="$alt_override_home/domains/delnavazan.com/public_html/wp-config.php"
expect_override_refusal 'production-source' 'may not read from the canonical production tree' "$prod_config_source"

# Non-canonical drills require an explicit non-production smoke URL.
if out="$(STUB_WP_ROOT="$alt_override_home/elsewhere/public_html" \
  run_restore "$alt_override_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  fail 'isolated drill without explicit DZN_RESTORE_SMOKE_URL was accepted'
fi
case "$out" in
  *'requires an explicit DZN_RESTORE_SMOKE_URL'*) : ;;
  *) fail "missing isolated smoke URL refusal did not name the guard: $out" ;;
esac
for bad_smoke_url in 'https://delnavazan.com' 'https://DELNAVAZAN.COM:443' 'http://127.0.0.1:8080/path' 'http://user@127.0.0.1:8080' 'http://127.0.0.1.evil.test'; do
  if out="$(STUB_WP_ROOT="$alt_override_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL="$bad_smoke_url" \
    run_restore "$alt_override_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
    fail "isolated drill accepted an unsafe smoke URL: $bad_smoke_url"
  fi
  case "$out" in
    *'must be an http(s) loopback URL'*) : ;;
    *) fail "unsafe smoke URL refusal did not name the loopback guard: $bad_smoke_url / $out" ;;
  esac
done
# Explicit uppercase loopback is accepted.
if ! out="$(STUB_WP_ROOT="$alt_override_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='HTTP://LOCALHOST:8080' \
  run_restore "$alt_override_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  fail "valid loopback smoke URL with uppercase host was refused: $out"
fi
case "$out" in *'DRY_RUN=ok'*) : ;; *) fail 'valid loopback dry-run did not complete' ;; esac
pass 'non-canonical drills require an explicit loopback non-production DZN_RESTORE_SMOKE_URL'

# Non-canonical drill requires --config-override even with a local-looking config.
no_override_home="$(fresh_home 'drill-no-override')"
mkdir -p "$no_override_home/elsewhere/public_html"
write_contract_config "$no_override_home/elsewhere/public_html/wp-config.php" '<?php // alt fixture' 'isolated_drill' '127.0.0.1:3307'
printf '<?php // alt fixture\n' > "$no_override_home/elsewhere/public_html/wp-load.php"
if out="$(STUB_WP_ROOT="$no_override_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$no_override_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root 2>&1)"; then
  fail 'non-canonical drill without --config-override was accepted'
fi
case "$out" in
  *'requires --config-override pointing at the isolated wp-config.php'*) : ;;
  *) fail "missing drill override refusal did not name the guard: $out" ;;
esac
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$no_override_home/stub.log"; then
  fail 'missing drill override refusal mutated state'
fi

# A drill override whose DB target does not match the live alt-root config must
# fail before maintenance, pre-restore export or import, even on a dry run.
mismatch_home="$(fresh_home 'override-db-mismatch')"
mkdir -p "$mismatch_home/elsewhere/public_html"
write_contract_config "$mismatch_home/elsewhere/public_html/wp-config.php" '<?php // alt fixture' 'production_like' '127.0.0.1:3307'
printf '<?php // alt fixture\n' > "$mismatch_home/elsewhere/public_html/wp-load.php"
write_plugin_identity "$mismatch_home/elsewhere/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
if out="$(STUB_WP_ROOT="$mismatch_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$mismatch_home" --point 20260101T000000Z --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  fail 'restore accepted a config override whose DB target differs from the live root config'
fi
case "$out" in
  *'isolated config override database target does not match the live root wp-config.php'*) : ;;
  *) fail "database-target mismatch refusal did not name the guard: $out" ;;
esac
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$mismatch_home/stub.log"; then
  fail 'database-target mismatch refusal mutated state'
fi
pass 'restore refuses a drill override whose DB target differs from the live root config'

# Non-local DB transport in a drill must be refused before any mutation.
nonlocal_home="$(fresh_home 'drill-nonlocal-db')"
mkdir -p "$nonlocal_home/elsewhere/public_html"
write_contract_config "$nonlocal_home/elsewhere/public_html/wp-config.php" '<?php // alt fixture' 'isolated_drill' 'db.example:3307'
printf '<?php // alt fixture\n' > "$nonlocal_home/elsewhere/public_html/wp-load.php"
write_plugin_identity "$nonlocal_home/elsewhere/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
nonlocal_override="$tmp/isolated-nonlocal.php"
write_contract_config "$nonlocal_override" '<?php' 'isolated_drill' 'db.example:3307'
chmod 600 "$nonlocal_override"
if out="$(STUB_WP_ROOT="$nonlocal_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$nonlocal_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$nonlocal_override" 2>&1)"; then
  fail 'drill accepted a remote database host'
fi
case "$out" in
  *'must use a local transport'*) : ;;
  *) fail "non-local database refusal did not name the guard: $out" ;;
esac
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$nonlocal_home/stub.log"; then
  fail 'non-local database refusal mutated state'
fi
pass 'drill refuses a non-local database transport before any WordPress bootstrap or mutation'

# Ambiguous/conditional/duplicate DB config is refused; commented-out declarations are ignored.
ambiguous_override="$tmp/ambiguous-wp-config.php"
printf '%s\n' '<?php' 'if ( true ) {' "define( 'DB_NAME', 'isolated_drill' );" '}' "define( 'DB_USER', 'wp_user' );" "define( 'DB_PASSWORD', 'super-secret-pass' );" "define( 'DB_HOST', '127.0.0.1:3307' );" > "$ambiguous_override"
chmod 600 "$ambiguous_override"
if out="$(STUB_WP_ROOT="$alt_override_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$alt_override_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$ambiguous_override" 2>&1)"; then
  fail 'drill accepted an ambiguous conditional DB config'
fi
case "$out" in
  *'narrow literal define form'*) : ;;
  *) fail "ambiguous config refusal did not name the narrow parser: $out" ;;
esac
commented_override="$tmp/commented-wp-config.php"
printf '%s\n' '<?php' "// define( 'DB_NAME', 'production_database' );" "define( 'DB_NAME', 'isolated_drill' );" "define( 'DB_USER', 'wp_user' );" "define( 'DB_PASSWORD', 'super-secret-pass' );" "define( 'DB_HOST', '127.0.0.1:3307' );" > "$commented_override"
chmod 600 "$commented_override"
if ! out="$(STUB_WP_ROOT="$alt_override_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$alt_override_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$commented_override" 2>&1)"; then
  fail "commented-out declaration should be ignored by the narrow parser: $out"
fi
pass 'drill rejects ambiguous conditional DB config while ignoring comments'

# --dry-run validates the archive root basename and required members before any mutation.
wrong_home="$(fresh_home 'wrong-root-basename')"
mkdir -p "$wrong_home/elsewhere/wordpress"
write_contract_config "$wrong_home/elsewhere/wordpress/wp-config.php" '<?php // alt fixture' 'isolated_drill' '127.0.0.1:3307'
printf '<?php // alt fixture\n' > "$wrong_home/elsewhere/wordpress/wp-load.php"
write_plugin_identity "$wrong_home/elsewhere/wordpress/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
if out="$(STUB_WP_ROOT="$wrong_home/elsewhere/wordpress" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$wrong_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  fail 'restore --dry-run accepted a root basename that does not match the archive layout'
fi
case "$out" in
  *'does not contain expected root member wordpress/wp-config.php'*) : ;;
  *) fail "archive root-basename refusal did not name the expected member: $out" ;;
esac
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$wrong_home/stub.log"; then
  fail 'archive layout refusal mutated state'
fi
pass 'restore --dry-run verifies archive root layout and members before mutation'

# Invalid required archive members and archive/metadata build mismatches fail before mutation.
bad_member_home="$(fresh_home 'bad-archive-member')"
mutate_point_archive "$bad_member_home/backups/points/20260101T000000Z" 'symlink-config'
if out="$(run_restore "$bad_member_home" --point 20260101T000000Z --dry-run --confirm RESTORE 2>&1)"; then
  fail 'restore accepted an archive whose wp-config member is a symlink'
fi
case "$out" in
  *'does not contain expected root member public_html/wp-config.php'*|*'must be a regular file'*) : ;;
  *) fail "symlink archive member refusal did not name the member/type problem: $out" ;;
esac
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$bad_member_home/stub.log"; then
  fail 'symlink archive member refusal mutated state'
fi
bad_build_home="$(fresh_home 'bad-archive-build')"
mutate_point_archive "$bad_build_home/backups/points/20260101T000000Z" 'build-mismatch'
if out="$(run_restore "$bad_build_home" --point 20260101T000000Z --dry-run --confirm RESTORE 2>&1)"; then
  fail 'restore accepted an archive whose plugin build does not match the manifest'
fi
case "$out" in
  *'application-file archive platform build'*) : ;;
  *) fail "archive build mismatch refusal did not name the identity check: $out" ;;
esac
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$bad_build_home/stub.log"; then
  fail 'archive build mismatch refusal mutated state'
fi
pass 'restore refuses invalid required archive members and archive/manifest build mismatches before mutation'

: > "$alt_override_home/stub.log"
if out="$(STUB_WP_ROOT="$alt_override_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$alt_override_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  case "$out" in
    *'DRY_RUN config_override=planned'*) : ;;
    *) fail "dry-run override did not report the planned marker: $out" ;;
  esac
else
  fail "restore dry-run with a valid isolated config override failed: $out"
fi
if grep -qE '^wp ' "$alt_override_home/stub.log"; then
  fail 'drill dry-run invoked WP-CLI before returning'
fi
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$alt_override_home/stub.log"; then
  fail 'restore dry-run with config override mutated state'
fi

if ! alt_override_out="$(STUB_WP_ROOT="$alt_override_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$alt_override_home" --point 20260101T000000Z --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  fail "restore with a valid isolated config override failed: $alt_override_out"
fi
case "$alt_override_out" in
  *'CONFIG_OVERRIDE=staged'*'RESTORE=ok'*|*'RESTORE=ok'*'CONFIG_OVERRIDE=staged'*) : ;;
  *) fail "config override restore did not report the expected markers: $alt_override_out" ;;
esac
[[ "$(cat "$alt_override_home/elsewhere/public_html/wp-config.php")" == "$(cat "$override_file")" ]] \
  || fail 'restore did not stage the isolated config override as wp-config.php'
[[ "$(stat -c '%a' "$alt_override_home/elsewhere/public_html/wp-config.php" 2>/dev/null || stat -f '%Lp' "$alt_override_home/elsewhere/public_html/wp-config.php")" == '600' ]] \
  || fail 'restored isolated wp-config.php must be mode 0600'
if grep -Fq '<?php // contract fixture' "$alt_override_home/elsewhere/public_html/wp-config.php"; then
  fail 'restore left the archive wp-config.php in the restored tree despite the override'
fi
if grep -Fq 'isolated_drill' "$alt_override_home/stub.log"; then
  fail 'config override content leaked into the command log'
fi
pass 'isolated config override requires --allow-alt-root, is refused on production and stages isolated wp-config.php in drills'

# Competing restore lock refuses before any mutation and preserves the existing lock.
lock_home="$(fresh_home 'restore-lock')"
lock_path="$lock_home/domains/delnavazan.com/.dzn-restore-public_html.lock"
mkdir -m 700 "$lock_path"
printf 'other-owner\n' > "$lock_path/owner"
if out="$(run_restore "$lock_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore ignored an existing restore lock'
fi
case "$out" in
  *'another restore is already running for this target root'*) : ;;
  *) fail "restore lock refusal did not name the lock: $out" ;;
esac
[[ -f "$lock_path/owner" && "$(cat "$lock_path/owner")" == 'other-owner' ]] || fail 'restore lock refusal removed or modified another run lock'
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$lock_home/stub.log"; then
  fail 'restore lock refusal mutated state'
fi
# Same target site with a different backup root must still collide on the site lock.
mkdir -p "$lock_home/backups-alt/points"
cp -R "$lock_home/backups/points/20260101T000000Z" "$lock_home/backups-alt/points/"
if out="$(STUB_BACKUP_ROOT="$lock_home/backups-alt" run_restore "$lock_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore with a different backup root ignored the site restore lock'
fi
case "$out" in
  *'another restore is already running for this target root'*) : ;;
  *) fail "different-backup-root lock refusal did not name the lock: $out" ;;
esac
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$lock_home/stub.log"; then
  fail 'different-backup-root lock refusal mutated state'
fi
pass 'restore serializes by target site across different backup roots and preserves the lock'

# Pre-existing stage directory is refused before mutation and never deleted.
real_date="$(command -v date)"
date_bin="$tmp/date-stub"
mkdir -p "$date_bin"
cat > "$date_bin/date" <<STUB
#!/usr/bin/env bash
if [[ "\$*" == '-u +%Y%m%dT%H%M%SZ' ]]; then printf '20260101T000000Z'; exit 0; fi
exec "$real_date" "\$@"
STUB
chmod +x "$date_bin/date"
stage_home="$(fresh_home 'preexisting-stage')"
stage_dir="$stage_home/domains/delnavazan.com/.dzn-restore-20260101T000000Z"
mkdir -p "$stage_dir"
printf 'other-run-data\n' > "$stage_dir/sentinel.txt"
if out="$(STUB_PATH_PREFIX="$date_bin:" run_restore "$stage_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore ignored a pre-existing staging directory'
fi
case "$out" in
  *'restore staging path already exists'*) : ;;
  *) fail "pre-existing stage refusal did not name the path: $out" ;;
esac
[[ -f "$stage_dir/sentinel.txt" && "$(cat "$stage_dir/sentinel.txt")" == 'other-run-data' ]] || fail 'pre-existing stage refusal deleted or modified another run directory'
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$stage_home/stub.log"; then
  fail 'pre-existing stage refusal mutated state'
fi
pass 'restore refuses a pre-existing staging directory without deleting it'

# Staged maintenance activation failure leaves the live tree untouched.
stage_fail_home="$(fresh_home 'stage-activation-fail')"
stage_fail_before="$(sha256_of "$stage_fail_home/domains/delnavazan.com/public_html/live-marker.txt")"
if out="$(STUB_FAIL_STAGE_ACTIVATE=1 run_restore "$stage_fail_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore continued when staged maintenance activation failed'
fi
case "$out" in
  *'maintenance mode in the restored staging tree'*) : ;;
  *) fail "staged maintenance failure did not name the guard: $out" ;;
esac
[[ "$(sha256_of "$stage_fail_home/domains/delnavazan.com/public_html/live-marker.txt")" == "$stage_fail_before" ]] || fail 'staged maintenance failure changed the live tree'
[[ -f "$stage_fail_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'staged maintenance failure left the live tree without maintenance mode'
if grep -qE 'db import|db export' "$stage_fail_home/stub.log"; then
  fail 'staged maintenance failure occurred after database mutation'
fi
pass 'restore stops when staged maintenance activation fails and leaves live files untouched'

# Maintenance reactivation report must be honest when activation fails.
react_fail_home="$(fresh_home 'reactivation-fail')"
if out="$(STUB_HTTP_HOME=500 STUB_FAIL_REACTIVATE=1 run_restore "$react_fail_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore succeeded when homepage smoke and reactivation both failed'
fi
case "$out" in
  *'maintenance reactivation FAILED'*|*'could not be re-activated'*) : ;;
  *) fail "reactivation failure did not report honest failure: $out" ;;
esac
pass 'restore reports maintenance reactivation failure honestly'

# Interrupted swap recovers the original live tree and removes the private stage.
mv_bin="$tmp/mv-fail-bin"
mkdir -p "$mv_bin"
real_mv="$(command -v mv)"
swap_fail_home="$(fresh_home 'swap-fail')"
cat > "$mv_bin/mv" <<STUB
#!/usr/bin/env bash
pos=()
for arg in "\$@"; do
  if [[ "\$arg" == "--" || "\$arg" == -* ]]; then continue; fi
  pos+=("\$arg")
done
if (( \${#pos[@]} >= 2 )) && [[ "\${pos[\${#pos[@]}-1]}" == */public_html && "\${pos[\${#pos[@]}-2]}" == *'/.dzn-restore-'* ]]; then
  printf 'stub mv: configured interrupted swap\n' >&2
  exit 1
fi
exec "$real_mv" "\$@"
STUB
chmod +x "$mv_bin/mv"
if out="$(STUB_PATH_PREFIX="$mv_bin:" run_restore "$swap_fail_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore succeeded despite interrupted tree swap'
fi
case "$out" in
  *'could not move the restored tree into place'*) : ;;
  *) fail "interrupted swap did not name the failure: $out" ;;
esac
[[ -f "$swap_fail_home/domains/delnavazan.com/public_html/live-marker.txt" ]] || fail 'interrupted swap did not recover the previous live tree'
compgen -G "$swap_fail_home/domains/delnavazan.com/.dzn-restore-*" >/dev/null && fail 'interrupted swap left a staging directory behind'
compgen -G "$swap_fail_home/domains/delnavazan.com/public_html.dzn-pre-restore-*" >/dev/null && fail 'interrupted swap left a duplicate previous tree after recovery'
[[ -f "$swap_fail_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'interrupted swap left the live tree without maintenance mode'
pass 'interrupted swap recovers the live tree, removes private staging and leaves maintenance active'

# Backup refuses a tree missing the Delnavazan theme asset restore now requires.
theme_fail_home="$(fresh_home 'backup-theme-missing')"
rm -rf "$theme_fail_home/backups/points/20260101T000000Z"
rm -f "$theme_fail_home/domains/delnavazan.com/public_html/wp-content/themes/delnavazan-theme/assets/css/theme.css"
if out="$(run_backup "$theme_fail_home" 2>&1)"; then
  fail 'backup accepted a tree missing the theme static asset'
fi
case "$out" in
  *'missing a regular Delnavazan theme static probe asset'*) : ;;
  *) fail "backup theme missing refusal did not name the guard: $out" ;;
esac
if [[ -d "$theme_fail_home/backups/points" ]] && [[ -n "$(ls -A "$theme_fail_home/backups/points" 2>/dev/null)" ]]; then
  fail 'backup theme missing refusal left a point behind'
fi
pass 'backup refuses a tree missing the required theme static asset'

# Real-format config with allowlisted constants, table prefix and standard require_once passes; disallowed routing constants fail.
disallowed_override="$tmp/disallowed-wp-config.php"
cp "$override_file" "$disallowed_override"
printf '%s\n' "define( 'WP_CONTENT_DIR', '/tmp/evil-content' );" >> "$disallowed_override"
chmod 600 "$disallowed_override"
if out="$(STUB_WP_ROOT="$alt_override_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$alt_override_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$disallowed_override" 2>&1)"; then
  fail 'drill accepted a disallowed WP_CONTENT_DIR routing constant'
fi
case "$out" in
  *'narrow literal define form'*) : ;;
  *) fail "disallowed routing constant refusal did not name the parser guard: $out" ;;
esac
pass 'drill accepts real-format allowlisted config and rejects disallowed routing constants'

# Live root wp-config.php symlink is refused before any mutation; linked target stays untouched.
linked_home="$(fresh_home 'linked-live-config')"
linked_target="$tmp/linked-target-config.php"
cp "$linked_home/domains/delnavazan.com/public_html/wp-config.php" "$linked_target"
linked_before="$(sha256_of "$linked_target")"
rm -f "$linked_home/domains/delnavazan.com/public_html/wp-config.php"
ln -s "$linked_target" "$linked_home/domains/delnavazan.com/public_html/wp-config.php"
if out="$(run_restore "$linked_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore accepted a symlinked live wp-config.php'
fi
case "$out" in
  *'wp-config.php is a symlink'*|*'not a regular file inside the root'*) : ;;
  *) fail "symlinked live config refusal did not name the guard: $out" ;;
esac
[[ "$(sha256_of "$linked_target")" == "$linked_before" ]] || fail 'symlinked live config refusal modified the linked target'
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$linked_home/stub.log"; then
  fail 'symlinked live config refusal mutated state'
fi
pass 'restore refuses a symlinked live wp-config.php without modifying the linked target'

# A failed drill after config binding restores the original live config; failed config recovery preserves recovery material.
drill_fail_home="$(fresh_home 'drill-import-fail')"
mkdir -p "$drill_fail_home/elsewhere/public_html"
write_contract_config "$drill_fail_home/elsewhere/public_html/wp-config.php" '<?php // alt fixture' 'isolated_drill' '127.0.0.1:3307'
printf '<?php // alt fixture\n' > "$drill_fail_home/elsewhere/public_html/wp-load.php"
write_plugin_identity "$drill_fail_home/elsewhere/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
drill_orig_config_sha="$(sha256_of "$drill_fail_home/elsewhere/public_html/wp-config.php")"
if out="$(STUB_WP_ROOT="$drill_fail_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' STUB_FAIL_IMPORT=1 STUB_IMPORT_FAIL=1 \
  run_restore "$drill_fail_home" --point 20260101T000000Z --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  fail 'drill import-failure test unexpectedly succeeded'
fi
[[ "$(sha256_of "$drill_fail_home/elsewhere/public_html/wp-config.php")" == "$drill_orig_config_sha" ]] || fail 'failed drill did not restore the original live wp-config.php'
compgen -G "$drill_fail_home/backups/.restore-live-config-*" >/dev/null && fail 'failed drill left a live-config recovery copy after successful restoration'
compgen -G "$drill_fail_home/elsewhere/.dzn-restore-public_html.lock" >/dev/null && fail 'failed drill did not release its restore lock'
pass 'failed drill restores the original live config and releases its lock'

real_cp="$(command -v cp)"
cp_fail_bin="$tmp/cp-fail-bin"
mkdir -p "$cp_fail_bin"
cat > "$cp_fail_bin/cp" <<STUB
#!/usr/bin/env bash
args=("\$@")
last="\${args[\${#args[@]}-1]}"
prev="\${args[\${#args[@]}-2]:-}"
if [[ "\$prev" == *'/.restore-live-config-'* ]]; then
  printf 'stub cp: configured config recovery failure\n' >&2
  exit 1
fi
exec "$real_cp" "\$@"
STUB
chmod +x "$cp_fail_bin/cp"
recover_fail_home="$(fresh_home 'drill-config-recovery-fail')"
mkdir -p "$recover_fail_home/elsewhere/public_html"
write_contract_config "$recover_fail_home/elsewhere/public_html/wp-config.php" '<?php // alt fixture' 'isolated_drill' '127.0.0.1:3307'
printf '<?php // alt fixture\n' > "$recover_fail_home/elsewhere/public_html/wp-load.php"
write_plugin_identity "$recover_fail_home/elsewhere/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
if out="$(STUB_WP_ROOT="$recover_fail_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' STUB_FAIL_IMPORT=1 STUB_IMPORT_FAIL=1 STUB_PATH_PREFIX="$cp_fail_bin:" \
  run_restore "$recover_fail_home" --point 20260101T000000Z --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  fail 'drill config-recovery failure test unexpectedly succeeded'
fi
case "$out" in
  *'original live wp-config.php could not be restored'*'preserved at '*'.restore-live-config-'*) : ;;
  *) fail "failed config recovery did not preserve and report recovery material: $out" ;;
esac
compgen -G "$recover_fail_home/backups/.restore-live-config-*" >/dev/null || fail 'failed config recovery deleted the preserved original config'
[[ -d "$recover_fail_home/elsewhere/.dzn-restore-public_html.lock" ]] || fail 'failed config recovery released the target lock'
rm -rf "$recover_fail_home/elsewhere/.dzn-restore-public_html.lock"
pass 'failed config recovery preserves original config and target lock for the operator'

# Source override replacement after validation but before lock/binding is refused by the captured hash.
mutable_override="$tmp/mutable-wp-config.php"
cp "$override_file" "$mutable_override"
chmod 600 "$mutable_override"
real_date2="$(command -v date)"
mutate_date_bin="$tmp/date-mutate-bin"
mkdir -p "$mutate_date_bin"
cat > "$mutate_date_bin/date" <<STUB
#!/usr/bin/env bash
if [[ "\$*" == '-u +%Y%m%dT%H%M%SZ' && -n "\${DZN_MUTATE_OVERRIDE_TARGET:-}" ]]; then
  printf '%s\n' '<?php' "define( 'DB_NAME', 'different_after_validation' );" "define( 'DB_USER', 'wp_user' );" "define( 'DB_PASSWORD', 'super-secret-pass' );" "define( 'DB_HOST', '127.0.0.1:3307' );" > "\$DZN_MUTATE_OVERRIDE_TARGET"
fi
exec "$real_date2" "\$@"
STUB
chmod +x "$mutate_date_bin/date"
mutation_home="$(fresh_home 'override-post-validation-change')"
mkdir -p "$mutation_home/elsewhere/public_html"
write_contract_config "$mutation_home/elsewhere/public_html/wp-config.php" '<?php // alt fixture' 'isolated_drill' '127.0.0.1:3307'
printf '<?php // alt fixture\n' > "$mutation_home/elsewhere/public_html/wp-load.php"
write_plugin_identity "$mutation_home/elsewhere/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
mutation_orig_sha="$(sha256_of "$mutation_home/elsewhere/public_html/wp-config.php")"
if out="$(STUB_WP_ROOT="$mutation_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' STUB_PATH_PREFIX="$mutate_date_bin:" DZN_MUTATE_OVERRIDE_TARGET="$mutable_override" \
  run_restore "$mutation_home" --point 20260101T000000Z --confirm RESTORE --allow-alt-root --config-override "$mutable_override" 2>&1)"; then
  fail 'drill accepted a config override replaced after initial validation'
fi
case "$out" in
  *'isolated config override changed after validation'*) : ;;
  *) fail "post-validation override change was not refused by hash binding: $out" ;;
esac
[[ "$(sha256_of "$mutation_home/elsewhere/public_html/wp-config.php")" == "$mutation_orig_sha" ]] || fail 'post-validation override change modified the live config'
if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$mutation_home/stub.log"; then
  fail 'post-validation override change refused after mutation'
fi
pass 'drill binds validated override bytes and rejects post-validation source replacement before mutation'

# Bare Unix-socket transport is passed only via --socket and never treated as a hostname.
socket_home="$(fresh_home 'socket-transport')"
printf '%s\n' '[client]' 'host=127.0.0.1' 'protocol=TCP' 'port=9' > "$socket_home/.my.cnf"
if ! out="$(STUB_FAIL_DB_EXPORT=1 STUB_DB_HOST='localhost:/tmp/isolated-mysql.sock' run_restore "$socket_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "restore export fallback with localhost socket host failed: $out"
fi
grep -Fq -- '--no-defaults --protocol=SOCKET --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 --socket=/tmp/isolated-mysql.sock --user=wp_user wptest_db' "$socket_home/mariadb-dump.log" || fail "socket dump arguments were wrong: $(cat "$socket_home/mariadb-dump.log")"
if grep -Fq -- '--host=' "$socket_home/mariadb-dump.log"; then
  fail 'localhost socket transport passed an ambiguous --host argument'
fi
# Bare socket path is not accepted as a WordPress DB_HOST value in drills.
bare_socket_home="$(fresh_home 'drill-bare-socket')"
mkdir -p "$bare_socket_home/elsewhere/public_html"
write_contract_config "$bare_socket_home/elsewhere/public_html/wp-config.php" '<?php // alt fixture' 'isolated_drill' '/tmp/isolated-mysql.sock'
printf '<?php // alt fixture\n' > "$bare_socket_home/elsewhere/public_html/wp-load.php"
write_plugin_identity "$bare_socket_home/elsewhere/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
bare_socket_override="$tmp/bare-socket-wp-config.php"
write_contract_config "$bare_socket_override" '<?php' 'isolated_drill' '/tmp/isolated-mysql.sock'
chmod 600 "$bare_socket_override"
if out="$(STUB_WP_ROOT="$bare_socket_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$bare_socket_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$bare_socket_override" 2>&1)"; then
  fail 'drill accepted a bare socket path as DB_HOST'
fi
case "$out" in *'must use a local transport'*) : ;; *) fail "bare socket DB_HOST refusal did not name transport guard: $out" ;; esac
pass 'direct database transport parser treats localhost:/socket as socket, rejects bare socket DB_HOST and selects no ambiguous host'

# Authoritative barrier is written and verified by restore even if WP-CLI activation leaves no marker.
no_marker_home="$(fresh_home 'activate-no-marker')"
if ! out="$(STUB_ACTIVATE_NO_MARKER=1 run_restore "$no_marker_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "restore did not write its authoritative maintenance barrier: $out"
fi
case "$out" in *'RESTORE=ok'*) : ;; *) fail 'authoritative barrier restore did not complete' ;; esac
[[ ! -e "$no_marker_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'authoritative barrier restore left maintenance marker after success'
pass 'restore writes an authoritative verified maintenance barrier independently of WP-CLI marker output'

# Direct client transport parser handles IPv6 bracket host and port.
ipv6_home="$(fresh_home 'ipv6-transport')"
if ! out="$(STUB_FAIL_DB_EXPORT=1 STUB_DB_HOST='[::1]:3307' run_restore "$ipv6_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "restore export fallback with IPv6 local host failed: $out"
fi
grep -Fq -- '--no-defaults --protocol=TCP --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 --host=::1 --port=3307 --user=wp_user wptest_db' "$ipv6_home/mariadb-dump.log" || fail "IPv6 direct dump arguments were wrong: $(cat "$ipv6_home/mariadb-dump.log")"
pass 'direct database transport parser selects explicit TCP for bracketed IPv6 host with port'

# Backup detects a code change between identity read and archive capture.
drift_home="$(fresh_home 'backup-capture-drift')"
rm -rf "$drift_home/backups/points/20260101T000000Z"
drift_plugin="$drift_home/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
real_tar2="$(command -v tar)"
drift_bin="$tmp/tar-drift-bin"
mkdir -p "$drift_bin"
cat > "$drift_bin/tar" <<STUB
#!/usr/bin/env bash
write_plugin_identity() {
  local file="\$1" build="\$2" schema="\$3"
  printf '%s\n' '<?php' "define( 'DZN_PLATFORM_SCHEMA_VERSION', '\$schema' );" "define( 'DZN_PLATFORM_BUILD_ID', '\$build' );" > "\$file"
}
if [[ " \$* " == *'-czf'* && " \$* " == *'public_html'* ]]; then
  write_plugin_identity "$drift_plugin" 'main-bbbbbbbbbbbb' '77'
fi
exec "$real_tar2" "\$@"
STUB
chmod +x "$drift_bin/tar"
if out="$(STUB_PATH_PREFIX="$drift_bin:" run_backup "$drift_home" 2>&1)"; then
  fail 'backup accepted archive bytes whose captured build drifted from the recorded build'
fi
case "$out" in
  *'captured plugin build'*) : ;;
  *) fail "capture drift refusal did not name the captured identity: $out" ;;
esac
if [[ -d "$drift_home/backups/points" ]] && [[ -n "$(ls -A "$drift_home/backups/points" 2>/dev/null)" ]]; then
  fail 'capture drift refusal left a point behind'
fi
pass 'backup verifies captured archive plugin identity against the recorded manifest identity'

# Inactive/conditional and mixed nonliteral+literal identity declarations are rejected.
for identity_case in inactive-build inactive-after-statement-build early-return-build mixed-build; do
  case_home="$(fresh_home "identity-$identity_case")"
  mutate_point_archive "$case_home/backups/points/20260101T000000Z" "$identity_case"
  if out="$(run_restore "$case_home" --point 20260101T000000Z --dry-run --confirm RESTORE 2>&1)"; then
    fail "restore accepted $identity_case plugin identity declaration"
  fi
  case "$out" in
    *'application-file archive platform build'*) : ;;
    *) fail "$identity_case identity refusal did not name the archive identity check: $out" ;;
  esac
  if grep -qE 'maintenance-mode (activate|deactivate)|db import|db export' "$case_home/stub.log"; then
    fail "$identity_case identity refusal mutated state"
  fi
done
pass 'restore rejects inactive/conditional, early-return and mixed nonliteral/literal identity declarations before mutation'

# Nonliteral/concatenated plugin identity must be rejected by strict parser during restore preflight.
nonliteral_home="$(fresh_home 'nonliteral-identity')"
mutate_point_archive "$nonliteral_home/backups/points/20260101T000000Z" 'nonliteral-build'
if out="$(run_restore "$nonliteral_home" --point 20260101T000000Z --dry-run --confirm RESTORE 2>&1)"; then
  fail 'restore accepted a concatenated nonliteral plugin build identity'
fi
case "$out" in
  *'application-file archive platform build'*) : ;;
  *) fail "nonliteral identity refusal did not name the archive identity check: $out" ;;
esac
pass 'restore rejects nonliteral concatenated plugin identity declarations before mutation'

# Stale pre-existing maintenance marker is treated as inactive and refreshed by restore.
stale_home="$(fresh_home 'stale-maintenance')"
printf '<?php $upgrading = 1000000000;\n' > "$stale_home/domains/delnavazan.com/public_html/.maintenance"
if ! out="$(run_restore "$stale_home" --point 20260101T000000Z --dry-run --confirm RESTORE 2>&1)"; then
  fail "dry-run with stale maintenance marker failed: $out"
fi
case "$out" in *'MAINTENANCE=inactive'*) : ;; *) fail "stale maintenance marker was reported active: $out" ;; esac
[[ -f "$stale_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'dry-run removed stale maintenance marker'
if ! out="$(STUB_ACTIVATE_OLD_MARKER=1 run_restore "$stale_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "restore failed to refresh stale/old maintenance barrier: $out"
fi
[[ ! -e "$stale_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'restore left maintenance marker after successful refresh'
pass 'restore treats stale maintenance marker as inactive and writes the operator-cleared non-expiring barrier'

# Failed swap followed by failed move-back preserves original config and target lock.
mv_fail_both="$tmp/mv-fail-both"
mkdir -p "$mv_fail_both"
real_mv2="$(command -v mv)"
double_fail_home="$(fresh_home 'swap-moveback-fail')"
cat > "$mv_fail_both/mv" <<STUB
#!/usr/bin/env bash
pos=()
for arg in "\$@"; do
  if [[ "\$arg" == "--" || "\$arg" == -* ]]; then continue; fi
  pos+=("\$arg")
done
if (( \${#pos[@]} >= 2 )) && [[ "\${pos[\${#pos[@]}-1]}" == */public_html ]]; then
  src="\${pos[\${#pos[@]}-2]}"
  if [[ "\$src" == *'/.dzn-restore-'* || "\$src" == *'.dzn-pre-restore-'* ]]; then
    printf 'stub mv: configured swap/move-back failure\n' >&2
    exit 1
  fi
fi
exec "$real_mv2" "\$@"
STUB
chmod +x "$mv_fail_both/mv"
mkdir -p "$double_fail_home/elsewhere/public_html"
write_contract_config "$double_fail_home/elsewhere/public_html/wp-config.php" '<?php // alt fixture' 'isolated_drill' '127.0.0.1:3307'
printf '<?php // alt fixture\n' > "$double_fail_home/elsewhere/public_html/wp-load.php"
write_plugin_identity "$double_fail_home/elsewhere/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
if out="$(STUB_WP_ROOT="$double_fail_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' STUB_PATH_PREFIX="$mv_fail_both:" \
  run_restore "$double_fail_home" --point 20260101T000000Z --confirm RESTORE --allow-alt-root --config-override "$override_file" 2>&1)"; then
  fail 'double failure swap/move-back test unexpectedly succeeded'
fi
case "$out" in *'previous live tree could not be restored'*'preserved at '*|*'original live wp-config.php could not be restored because the live tree is unavailable'*) : ;; *) fail "double failure did not preserve/report recovery material: $out" ;; esac
compgen -G "$double_fail_home/backups/.restore-live-config-*" >/dev/null || fail 'double failure discarded original live config backup'
[[ -d "$double_fail_home/elsewhere/.dzn-restore-public_html.lock" ]] || fail 'double failure released target lock'
rm -rf "$double_fail_home/elsewhere/.dzn-restore-public_html.lock"
pass 'failed tree move-back preserves original config and target lock and reports operator recovery state'

# Escaped credential decoding distinguishes PHP single-quoted semantics (no false parity).
escape_live_home="$(fresh_home 'escaped-credentials')"
mkdir -p "$escape_live_home/elsewhere/public_html"
printf '%s\n' '<?php // alt fixture' "define( 'DB_NAME', 'isolated_drill' );" "define( 'DB_USER', 'wp_user' );" "define( 'DB_PASSWORD', 'super\\secret' );" "define( 'DB_HOST', '127.0.0.1:3307' );" "\$table_prefix = 'wp_';" "require_once ABSPATH . 'wp-settings.php';" > "$escape_live_home/elsewhere/public_html/wp-config.php"
printf '<?php // alt fixture\n' > "$escape_live_home/elsewhere/public_html/wp-load.php"
write_plugin_identity "$escape_live_home/elsewhere/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '77'
escape_override="$tmp/escaped-override.php"
printf '%s\n' '<?php' "define( 'DB_NAME', 'isolated_drill' );" "define( 'DB_USER', 'wp_user' );" "define( 'DB_PASSWORD', 'supersecret' );" "define( 'DB_HOST', '127.0.0.1:3307' );" "\$table_prefix = 'wp_';" "require_once ABSPATH . 'wp-settings.php';" > "$escape_override"
chmod 600 "$escape_override"
if out="$(STUB_WP_ROOT="$escape_live_home/elsewhere/public_html" STUB_RESTORE_SMOKE_URL='http://127.0.0.1:8080' \
  run_restore "$escape_live_home" --point 20260101T000000Z --dry-run --confirm RESTORE --allow-alt-root --config-override "$escape_override" 2>&1)"; then
  fail 'drill equated distinct single-quoted escaped credentials'
fi
case "$out" in *'database target does not match'*) : ;; *) fail "escaped credential mismatch did not name parity: $out" ;; esac
pass 'restore uses exact PHP single-quoted decoding for credential parity'

# Operator-cleared non-expiring maintenance barrier remains active during database import on both primary and fallback paths.
persist_home="$(fresh_home 'persistent-maintenance-import')"
if ! out="$(STUB_VERIFY_PERSISTENT_MAINTENANCE=1 run_restore "$persist_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "operator-cleared maintenance barrier was not active during database import: $out"
fi
case "$out" in *'RESTORE=ok'*) : ;; *) fail 'persistent maintenance restore did not complete' ;; esac
[[ ! -e "$persist_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'persistent maintenance restore left marker after success'
persist_fb_home="$(fresh_home 'persistent-maintenance-fallback')"
if ! out="$(STUB_VERIFY_PERSISTENT_MAINTENANCE=1 STUB_FAIL_IMPORT=1 run_restore "$persist_fb_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail "operator-cleared maintenance barrier did not survive direct import fallback: $out"
fi
case "$out" in *'RESTORE=ok'*'DB_IMPORT=direct-fallback'*|*'DB_IMPORT=direct-fallback'*'RESTORE=ok'*) : ;; *) fail "persistent maintenance fallback restore did not complete: $out" ;; esac
[[ ! -e "$persist_fb_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'persistent maintenance fallback restore left marker after success'
pass 'operator-cleared non-expiring root maintenance barrier stays active through primary and fallback database import and is removed on success'

# Barrier removed after the safety export: the restore script itself must refuse before either import client starts.
lost_pre_home="$(fresh_home 'barrier-lost-before-import')"
if out="$(STUB_DROP_MAINTENANCE_AFTER_EXPORT=1 run_restore "$lost_pre_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore started an import after the maintenance barrier was removed post-export'
fi
case "$out" in *'maintenance barrier is missing or was replaced before the primary database import'*'no import client was started'*) : ;; *) fail "pre-import barrier loss was not refused by the script: $out" ;; esac
if grep -q 'db import' "$lost_pre_home/stub.log"; then
  fail 'pre-import barrier loss still started the WP-CLI import client'
fi
if [[ -e "$lost_pre_home/mariadb-import.log" && -s "$lost_pre_home/mariadb-import.log" ]]; then
  fail 'pre-import barrier loss still started the direct import client'
fi
[[ -f "$lost_pre_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'pre-import barrier loss did not restore maintenance'
grep -Fq 'PHP_INT_MAX' "$lost_pre_home/domains/delnavazan.com/public_html/.maintenance" || fail 'pre-import barrier loss did not restore the persistent maintenance barrier'
pass 'script refuses both import paths when the maintenance barrier is lost after the safety export and restores persistent maintenance'

# Primary client removes the barrier and fails; the fallback client is capable but must not start.
lost_primary_home="$(fresh_home 'barrier-lost-during-primary-import')"
if out="$(STUB_FAIL_IMPORT=1 STUB_DROP_MAINTENANCE_BEFORE_IMPORT=1 run_restore "$lost_primary_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore retried through direct fallback after the primary import lost the maintenance barrier'
fi
case "$out" in *'maintenance barrier is missing or was replaced after the WP-CLI import attempt'*'direct fallback import was not started'*'database state may be partial'*) : ;; *) fail "post-primary barrier loss was not refused/reported correctly: $out" ;; esac
grep -q 'db import' "$lost_primary_home/stub.log" || fail 'post-primary barrier loss test did not attempt the primary import first'
if [[ -e "$lost_primary_home/mariadb-import.log" && -s "$lost_primary_home/mariadb-import.log" ]]; then
  fail 'post-primary barrier loss still invoked the capable direct fallback client'
fi
[[ -f "$lost_primary_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'post-primary barrier loss did not restore maintenance'
grep -Fq 'PHP_INT_MAX' "$lost_primary_home/domains/delnavazan.com/public_html/.maintenance" || fail 'post-primary barrier loss did not restore the persistent maintenance barrier'
pass 'script blocks direct fallback after barrier loss during a failed primary import and reports partial-database risk'

# Barrier lost during fallback connection discovery: the final boundary check must prevent client launch.
fallback_lost_home="$(fresh_home 'barrier-lost-during-fallback-discovery')"
if out="$(STUB_FAIL_IMPORT=1 STUB_DROP_MAINTENANCE_DURING_FALLBACK_DISCOVERY=1 run_restore "$fallback_lost_home" --point 20260101T000000Z --confirm RESTORE 2>&1)"; then
  fail 'restore launched direct fallback after barrier loss during connection discovery'
fi
case "$out" in *'during direct fallback connection discovery'*'direct import client was not started'*'database state may be partial'*) : ;; *) fail "fallback discovery barrier loss was not refused with partial-state warning: $out" ;; esac
grep -q 'db import' "$fallback_lost_home/stub.log" || fail 'fallback discovery barrier loss test did not attempt primary import'
grep -q 'config get DB_HOST' "$fallback_lost_home/stub.log" || fail 'fallback connection discovery did not run before the final barrier check'
if [[ -e "$fallback_lost_home/mariadb-import.log" && -s "$fallback_lost_home/mariadb-import.log" ]]; then
  fail 'direct import client started after barrier loss during connection discovery'
fi
[[ -f "$fallback_lost_home/domains/delnavazan.com/public_html/.maintenance" ]] || fail 'fallback discovery barrier loss did not restore maintenance'
grep -Fq 'PHP_INT_MAX' "$fallback_lost_home/domains/delnavazan.com/public_html/.maintenance" || fail 'fallback discovery barrier loss did not restore the persistent maintenance barrier'
pass 'script stops direct import when barrier is lost during fallback connection discovery and restores persistent maintenance'

# Force accepts the schema mismatch but still restores.
force_home="$(fresh_home 'force')"
write_plugin_identity "$force_home/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" 'main-aaaaaaaaaaaa' '78'
force_rc=0
( run_restore "$force_home" --point 20260101T000000Z --force --confirm RESTORE > "$tmp/force.out" 2>&1 ) || force_rc=$?
if (( force_rc != 0 )); then
  fail "restore --force did not accept the schema mismatch: $(cat "$tmp/force.out")"
fi
force_out="$(cat "$tmp/force.out")"
case "$force_out" in
  *'RESTORE=ok'*) : ;;
  *) fail 'restore --force did not complete' ;;
esac
pass 'restore --force accepts an older schema and still verifies the restore'

# ------------------------------------------ new schedule, DB-only, remote verification and retention ---
# Retention selection unit: full tiers reuse eligible daily points; DB keeps hourly 24 + daily 7.
retention_names="$(printf '%s\n' 20260101T030000Z 20260102T030000Z 20260103T030000Z 20260104T030000Z 20260105T030000Z 20260106T030000Z 20260107T030000Z 20260108T030000Z 20260112T030000Z 20260119T030000Z 20260126T030000Z 20260202T030000Z 20260209T030000Z 20260302T030000Z 20260401T030000Z)"
selected_full="$(bash -c 'set -Eeuo pipefail; source "$1"; printf "%s" "$2" | dzn_select_retention full' _ "$backup_sh" "$retention_names")"
for must_keep in 20260401T030000Z 20260302T030000Z 20260209T030000Z 20260119T030000Z 20260112T030000Z; do
  printf '%s\n' "$selected_full" | grep -Fxq -- "$must_keep" || fail "full retention omitted required tier point $must_keep"
done
printf '%s\n' "$selected_full" | grep -Fxq -- 20260101T030000Z && fail 'full retention kept an expired old point outside tiers'
db_names="$(printf '%s\n' 20260101T000000Z 20260101T010000Z 20260101T020000Z 20260102T000000Z 20260103T000000Z 20260104T000000Z 20260105T000000Z 20260106T000000Z 20260107T000000Z 20260108T000000Z)"
selected_db="$(bash -c 'set -Eeuo pipefail; source "$1"; printf "%s" "$2" | dzn_select_retention database' _ "$backup_sh" "$db_names")"
for must_keep in 20260108T000000Z 20260107T000000Z 20260106T000000Z 20260105T000000Z 20260104T000000Z 20260103T000000Z 20260102T000000Z 20260101T020000Z; do
  printf '%s\n' "$selected_db" | grep -Fxq -- "$must_keep" || fail "database retention omitted required point $must_keep"
done
pass 'retention selection implements full daily/weekly/monthly and database hourly/daily reuse tiers'

make_schedule_home(){
  local home="$1"
  mkdir -p "$home/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform" \
    "$home/domains/delnavazan.com/public_html/wp-content/themes/delnavazan-theme/assets/css" "$home/stub-state"
  write_contract_config "$home/domains/delnavazan.com/public_html/wp-config.php" '<?php // live fixture' 'wptest_db'
  printf '<?php // live fixture\n' > "$home/domains/delnavazan.com/public_html/wp-load.php"
  write_plugin_identity "$home/domains/delnavazan.com/public_html/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" "${STUB_BUILD:-main-aaaaaaaaaaaa}" "${STUB_DEPLOYED_SCHEMA:-77}"
  printf '/* live fixture */\n' > "$home/domains/delnavazan.com/public_html/wp-content/themes/delnavazan-theme/assets/css/theme.css"
  : > "$home/stub.log"
}
run_backup_extra(){
  local home="$1"; shift
  local remote="${1:-}"; shift || true
  local prune="${1:-0}"; shift || true
  env HOME="$home" PATH="$stub:$PATH" DZN_BACKUP_ROOT="$home/backups" DZN_BACKUP_REMOTE="$remote" \
    DZN_BACKUP_PRUNE_ENABLED="$prune" RCLONE_STUB_ROOT="${RCLONE_STUB_ROOT:-}" \
    RCLONE_STUB_CORRUPT_FILE="${RCLONE_STUB_CORRUPT_FILE:-}" \
    RCLONE_STUB_UNEXPECTED_LOG="${RCLONE_STUB_UNEXPECTED_LOG:-}" \
    DZN_STUB_LOG="$home/stub.log" DZN_STUB_STATE="$home/stub-state" \
    DZN_STUB_BUILD="${STUB_BUILD:-main-aaaaaaaaaaaa}" DZN_STUB_DEPLOYED_SCHEMA="${STUB_DEPLOYED_SCHEMA:-77}" \
    DZN_STUB_DB_SCHEMA="${STUB_DB_SCHEMA:-77}" DZN_STUB_ENV="${STUB_ENV:-production}" \
    bash "$backup_sh" "$@"
}

# Database-only local fallback keeps format 2 DB points and no file archive.
db_local_home="$tmp/schedule-db-local"
make_schedule_home "$db_local_home"
if ! db_local_out="$(run_backup_extra "$db_local_home" '' 0 --database-only 2>&1)"; then
  fail "database-only local backup failed: $db_local_out"
fi
case "$db_local_out" in *'POINT_KIND=database'*'ROLLBACK_POINT=ok'*) : ;; *) fail "database-only backup markers missing: $db_local_out" ;; esac
db_local_point="$(printf '%s\n' "$db_local_out" | sed -n 's/^LOCAL_POINT=//p' | head -1)"
[[ -f "$db_local_point/manifest.json" && -f "$db_local_point/database.sql.gz" && -f "$db_local_point/database.sql.gz.sha256" ]] || fail 'database-only point files missing'
[[ ! -e "$db_local_point/public_html.tar.gz" ]] || fail 'database-only point unexpectedly contains a file archive'
grep -Fq '"format": 2' "$db_local_point/manifest.json" || fail 'database-only manifest format not 2'
grep -Fq '"point_kind": "database"' "$db_local_point/manifest.json" || fail 'database-only manifest point kind missing'
grep -Fq '"duration_ms":' "$db_local_point/manifest.json" || fail 'database-only manifest duration missing'
pass 'database-only local point uses format 2, carries duration and has no file archive'

# Remote full push: approved verified upload removes local point and reports report-only retention.
remote_root="$tmp/rclone-remote"
mkdir -p "$remote_root"
remote_home="$tmp/schedule-remote-full"
make_schedule_home "$remote_home"
if ! remote_out="$(RCLONE_STUB_ROOT="$remote_root" run_backup_extra "$remote_home" 'rclone-crypt:test-remote' 0 2>&1)"; then
  fail "remote full backup failed: $remote_out"
fi
case "$remote_out" in *'REMOTE_VERIFIED=ok'*'mode=report'*'OFFSITE=ok'*'ROLLBACK_POINT=ok'*) : ;; *) fail "remote full backup markers missing: $remote_out" ;; esac
remote_stamp="$(printf '%s\n' "$remote_out" | sed -n 's/^LOCAL_POINT=.*\/\([0-9]\{8\}T[0-9]\{6\}Z\)$/\1/p' | head -1)"
[[ -n "$remote_stamp" ]] || fail 'remote full backup did not report local point stamp'
remote_point="$remote_root/test-remote/$remote_stamp"
for file in manifest.json database.sql.gz database.sql.gz.sha256 public_html.tar.gz public_html.tar.gz.sha256; do
  [[ -s "$remote_point/$file" ]] || fail "remote point missing expected file: $file"
done
local_count="$(cd "$remote_home/backups/points" && ls -1 2>/dev/null | grep -Ec '^[0-9]{8}T[0-9]{6}Z$' || true)"
[[ "$local_count" == '0' ]] || fail "verified remote push must remove local point, found $local_count"
pass 'remote full upload verifies all five files, removes local point and keeps report-only retention'

# Remote checksum mismatch fails closed and keeps the local point.
corrupt_home="$tmp/schedule-remote-corrupt"
make_schedule_home "$corrupt_home"
if RCLONE_STUB_ROOT="$tmp/rclone-corrupt" RCLONE_STUB_CORRUPT_FILE='database.sql.gz' run_backup_extra "$corrupt_home" 'rclone-crypt:test-remote' 0 >"$tmp/corrupt.out" 2>&1; then
  fail 'remote upload accepted a remote checksum mismatch'
fi
grep -Fq 'remote checksum mismatch' "$tmp/corrupt.out" || fail 'remote checksum mismatch failure reason missing'
corrupt_count="$(cd "$corrupt_home/backups/points" && ls -1 2>/dev/null | grep -Ec '^[0-9]{8}T[0-9]{6}Z$' || true)"
[[ "$corrupt_count" == '1' ]] || fail 'remote checksum mismatch must keep the local fallback point'
corrupt_remote_point="$(find "$tmp/rclone-corrupt/test-remote" -mindepth 1 -maxdepth 1 -type d 2>/dev/null | head -1 || true)"
[[ -n "$corrupt_remote_point" && ! -e "$corrupt_remote_point/manifest.json" ]] || fail 'failed payload verification must not upload the completion manifest'
pass 'remote checksum mismatch fails closed and retains local point'

# Remote DB upload uses db/ prefix and db-points local cleanup.
db_remote_home="$tmp/schedule-remote-db"
make_schedule_home "$db_remote_home"
if ! db_remote_out="$(RCLONE_STUB_ROOT="$tmp/rclone-db-remote" run_backup_extra "$db_remote_home" 'rclone-crypt:test-remote' 0 --database-only 2>&1)"; then
  fail "remote database-only backup failed: $db_remote_out"
fi
db_stamp="$(printf '%s\n' "$db_remote_out" | sed -n 's/^LOCAL_POINT=.*\/\([0-9]\{8\}T[0-9]\{6\}Z\)$/\1/p' | head -1)"
[[ -n "$db_stamp" && -s "$tmp/rclone-db-remote/test-remote/db/$db_stamp/manifest.json" && -s "$tmp/rclone-db-remote/test-remote/db/$db_stamp/database.sql.gz" ]] || fail 'remote database point missing under db/ prefix'
[[ ! -e "$tmp/rclone-db-remote/test-remote/db/$db_stamp/public_html.tar.gz" ]] || fail 'remote database point unexpectedly contains file archive'
pass 'remote database-only upload uses db/ prefix with verified files'

# Retention report preserves all remote points; enforcement prunes only complete planned points and preserves incomplete dirs.
retention_remote="$tmp/rclone-retention-remote"
mkdir -p "$retention_remote/test-remote"
cp -R "$remote_point" "$retention_remote/test-remote/$remote_stamp"
for stamp in 20260101T030000Z 20260102T030000Z 20260103T030000Z 20260104T030000Z 20260105T030000Z 20260106T030000Z 20260107T030000Z 20260108T030000Z 20260109T030000Z; do
  cp -R "$remote_point" "$retention_remote/test-remote/$stamp"
done
mkdir -p "$retention_remote/test-remote/20260110T030000Z"
cp "$remote_point/manifest.json" "$retention_remote/test-remote/20260110T030000Z/manifest.json"
retention_home="$tmp/schedule-retention"
make_schedule_home "$retention_home"
sleep 1
if ! report_out="$(RCLONE_STUB_ROOT="$retention_remote" run_backup_extra "$retention_home" 'rclone-crypt:test-remote' 0 2>&1)"; then fail "report-only remote retention run failed: $report_out"; fi
case "$report_out" in *'mode=report'*'pruned=0'*) : ;; *) fail 'report-only retention mode did not report zero pruned' ;; esac
report_complete=0
for d in "$retention_remote/test-remote"/[0-9]*; do [[ -s "$d/public_html.tar.gz" ]] && report_complete=$((report_complete + 1)); done
[[ "$report_complete" -ge 10 ]] || fail "report-only mode deleted remote complete points ($report_complete remain)"
[[ -d "$retention_remote/test-remote/20260110T030000Z" ]] || fail 'report-only mode removed incomplete remote dir'
enforce_home="$tmp/schedule-retention-enforce"
make_schedule_home "$enforce_home"
sleep 1
if ! enforce_out="$(RCLONE_STUB_ROOT="$retention_remote" run_backup_extra "$enforce_home" 'rclone-crypt:test-remote' 1 2>&1)"; then fail "enforced remote retention run failed: $enforce_out"; fi
case "$enforce_out" in *'mode=enforce'*'pruned='*) : ;; *) fail 'enforced retention did not report mode' ;; esac
[[ -d "$retention_remote/test-remote/20260110T030000Z" ]] || fail 'enforced retention deleted incomplete remote dir'
enforce_complete=0
for d in "$retention_remote/test-remote"/[0-9]*; do [[ -s "$d/public_html.tar.gz" ]] && enforce_complete=$((enforce_complete + 1)); done
[[ "$enforce_complete" -ge 2 && "$enforce_complete" -lt "$report_complete" ]] || fail "enforced retention kept unexpected count: $enforce_complete (report had $report_complete)"
[[ -d "$retention_remote/test-remote/$(printf '%s\n' "$enforce_out" | sed -n 's/^LOCAL_POINT=.*\/\([0-9]\{8\}T[0-9]\{6\}Z\)$/\1/p' | head -1)" ]] || fail 'enforced retention removed the newly uploaded point'
pass 'remote retention defaults to report-only and enforcement prunes only complete planned points'

printf 'PASS production backup and rollback source contract\n'
