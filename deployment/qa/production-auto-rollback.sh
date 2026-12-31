#!/usr/bin/env bash
# Guarded automatic application-file rollback after a confirmed post-deploy
# smoke failure. This script NEVER restores a database and refuses to run when
# the database schema or completed migrations changed, when the deployment
# record does not prove an unchanged database, or when the live build is not
# the failed deployment. It restores only the previous application directories
# from the deployment's verified preflight backup under maintenance mode, then
# verifies the restored build and flushes WordPress caches.
set -Eeuo pipefail
readonly PRODUCTION_HOST="cp119.hosting-cloud.net"
readonly PRODUCTION_ROOT="domains/delnavazan.com/public_html"
readonly SHA_RE='^[0-9a-f]{40}$'

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
[[ $# == 2 ]] || fail 'usage: production-auto-rollback.sh <deployed-main-sha> <backup-dir>'
[[ "$1" =~ $SHA_RE ]] || fail 'source must be one full Git commit SHA'
[[ "$2" =~ ^/[A-Za-z0-9._/-]+$ ]] || fail 'backup directory must be an absolute safe path'
: "${PRODUCTION_SSH_USER:?Set the restricted DirectAdmin production SSH user}"
[[ "$PRODUCTION_SSH_USER" =~ ^[A-Za-z0-9._-]+$ ]] || fail 'SSH username contains unsupported characters'

ssh_target="${PRODUCTION_SSH_USER}@${PRODUCTION_HOST}"
ssh -T "$ssh_target" bash -s -- "$1" "$2" "$PRODUCTION_ROOT" <<'REMOTE'
set -Eeuo pipefail
sha="$1"; backup="$2"; root_rel="$3"
[[ "$sha" =~ ^[0-9a-f]{40}$ && "$root_rel" == 'domains/delnavazan.com/public_html' ]] || { echo 'FAIL invalid rollback identity' >&2; exit 1; }
[[ "$backup" == /* && "$backup" =~ ^/[A-Za-z0-9._/-]+$ ]] || { echo 'FAIL invalid backup path' >&2; exit 1; }
root="$HOME/$root_rel"; plugin="$root/wp-content/plugins/delnavazan-platform"; theme="$root/wp-content/themes/delnavazan-theme"
backup_root="$(dirname "$backup")"
root_real="$(realpath -m "$root")"; backup_real="$(realpath -m "$backup")"
[[ "$backup_real" != "$root_real" && "$backup_real" != "$root_real"/* ]] || { echo 'FAIL backup path resolves inside public_html' >&2; exit 1; }
[[ -f "$root/wp-load.php" && -f "$plugin/delnavazan-platform.php" && -f "$theme/style.css" ]] || { echo 'FAIL production WordPress/plugin/theme missing' >&2; exit 1; }
[[ -d "$backup" && -s "$backup/application-files.tar.gz" && -s "$backup/before.json" && -s "$backup/deployment.json" ]] || { echo 'FAIL deployment backup is incomplete; refusing automatic rollback' >&2; exit 1; }
command -v wp >/dev/null && command -v tar >/dev/null && command -v realpath >/dev/null || { echo 'FAIL WP-CLI, tar, and realpath are required' >&2; exit 1; }

# Acquire the host lock before reading any live build/database marker, and keep it
# until cleanup, so a concurrent deployment cannot change the deployment while the
# rollback is validating or staging files.
lock="$backup_root/.deployment.lock"
lock_owner_token="$$-${RANDOM}-$(date +%s)"
if ! mkdir -m 700 "$lock" 2>/dev/null; then
  echo 'FAIL another deployment/rollback holds the host lock; refusing automatic rollback' >&2
  exit 1
fi
lock_owner="$lock/owner"
if ! printf '%s\n' "$lock_owner_token" > "$lock_owner"; then
  rm -f "$lock_owner" 2>/dev/null || true
  rmdir "$lock" 2>/dev/null || true
  echo 'FAIL could not record rollback lock ownership' >&2
  exit 1
fi
# Shared host mutation lock: same sibling-of-production-root path used by
# production-deploy.sh and restore-point.sh, covering mutation + maintenance.
mutation_lock="$(dirname "$root_real")/.dzn-production-mutation.lock"
mutation_lock_token="$$-${RANDOM}-$(date +%s)"
mutation_lock_owner="$mutation_lock/owner"
release_lock(){
  if [[ -n "${mutation_lock:-}" && -f "${mutation_lock_owner:-}" && "$(cat "$mutation_lock_owner" 2>/dev/null)" == "${mutation_lock_token:-}" ]]; then
    rm -f "$mutation_lock_owner" 2>/dev/null || true
    rmdir "$mutation_lock" 2>/dev/null || true
  fi
  if [[ -f "$lock_owner" && "$(cat "$lock_owner" 2>/dev/null)" == "$lock_owner_token" ]]; then
    rm -f "$lock_owner" 2>/dev/null || true
    rmdir "$lock" 2>/dev/null || true
  else
    echo 'WARN rollback lock ownership changed; preserving the current lock' >&2
  fi
}
if ! mkdir -m 700 "$mutation_lock" 2>/dev/null; then
  release_lock >/dev/null 2>&1 || true
  echo "FAIL another production deployment, rollback or restore holds the shared host mutation lock: $mutation_lock" >&2
  exit 1
fi
if ! printf '%s\n' "$mutation_lock_token" > "$mutation_lock_owner" 2>/dev/null || ! chmod 600 "$mutation_lock_owner" 2>/dev/null; then
  rm -f "$mutation_lock_owner" 2>/dev/null || true
  rmdir "$mutation_lock" 2>/dev/null || true
  release_lock >/dev/null 2>&1 || true
  echo 'FAIL could not record shared mutation lock ownership' >&2
  exit 1
fi
restore_recovery_marker="$(dirname "$root_real")/.dzn-restore-recovery-required"
assert_no_restore_recovery_hold(){
  local marker="$1" action="${2:-deployment}"
  if [[ -e "$marker" || -L "$marker" ]]; then
    echo "FAIL restore recovery hold is present at $marker; a failed restore may have left the database modified. Operator must verify production and remove the hold before $action." >&2
    return 1
  fi
  return 0
}
stage="$HOME/.dzn-auto-rollback-${sha}-$$"
plugin_failed="${plugin}.dzn-rollback-failed-$$"
theme_failed="${theme}.dzn-rollback-failed-$$"
mutation=0
committed=0
cleanup(){
  local rc=$?
  trap - EXIT
  if [[ "$mutation" == 1 && "$committed" == 0 ]]; then
    if [[ -e "$plugin_failed" ]]; then rm -rf "$plugin" 2>/dev/null || true; mv "$plugin_failed" "$plugin" 2>/dev/null || true; fi
    if [[ -e "$theme_failed" ]]; then rm -rf "$theme" 2>/dev/null || true; mv "$theme_failed" "$theme" 2>/dev/null || true; fi
    echo 'Automatic rollback attempt failed; maintenance mode remains active and the failed deployment files were left in place.' >&2
  fi
  rm -rf "$stage" 2>/dev/null || true
  release_lock
  exit "$rc"
}
trap cleanup EXIT
assert_no_restore_recovery_hold "$restore_recovery_marker" automatic rollback || exit 1

previous_build="$(php -r '$j=json_decode(file_get_contents($argv[1]),true); echo (string)($j["build"]??"");' "$backup/before.json")"
[[ "$previous_build" =~ ^main-[0-9a-f]{12}$ ]] || { echo 'FAIL previous build identity is unavailable in before.json' >&2; exit 1; }
if ! php -r '$j=json_decode(file_get_contents($argv[1]),true); exit((($j["status"]??"")==="deployed" && ($j["sha"]??"")===$argv[2] && ($j["db_compatibility"]??"")==="unchanged")?0:1);' "$backup/deployment.json" "$sha"; then
  echo 'FAIL deployment record does not prove an unchanged-database committed deployment; refusing automatic app rollback' >&2
  exit 1
fi
deployed_build="main-${sha:0:12}"
previous_release_reads_intro_obligation_mappings(){
  local rule_path="$1/src/Core/Application/PaymentExecution/PaymentExecutionRule.php"
  [[ -f "$rule_path" ]] && grep -Fq "'intro_obligation'" "$rule_path"
}
intro_obligation_mapping_count(){
  local count
  count="$(wp --path="$root" --skip-plugins --skip-themes eval "global \$wpdb; \$wpdb->suppress_errors(true); \$wpdb->last_error=''; \$v=\$wpdb->get_var(\"SELECT COUNT(*) FROM {\$wpdb->prefix}dzn_payment_provider_objects WHERE canonical_kind='intro_obligation'\"); if(\$wpdb->last_error!==''||\$v===null||!preg_match('/^[0-9]+\$/D',(string)\$v)){echo 'read_failed';}else{echo (string)(int)\$v;}")" || return 1
  [[ "$count" =~ ^[0-9]+$ ]] || return 1
  printf '%s' "$count"
}
check_live_failed_deployment(){
  local live_plugin live_build
  live_plugin="$(cat "$plugin/delnavazan-platform.php")"
  live_build="$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" <<<"$live_plugin")"
  [[ "$live_build" == "$deployed_build" ]] || { echo "FAIL live build ($live_build) is not the failed deployment ($deployed_build); refusing rollback" >&2; return 1; }
}
check_live_database_unchanged(){
  local live_db
  live_db="$(wp --path="$root" --skip-plugins --skip-themes eval 'echo json_encode(["schema" => (string) get_option("dzn_platform_schema_version", "not-installed"), "migrations" => array_values((array) get_option("dzn_platform_completed_migrations", []))]);')"
  php -r '$b=json_decode(file_get_contents($argv[1]),true); $l=json_decode($argv[2],true); $same=(($b["schema"]??"")===($l["schema"]??"")) && (($b["migrations"]??[])===($l["migrations"]??[])); exit($same?0:1);' "$backup/before.json" "$live_db" || { echo 'FAIL database schema/migrations changed since pre-deploy snapshot; automatic app rollback refused (operator restore required)' >&2; return 1; }
}
check_live_failed_deployment || exit 1
# Re-prove database compatibility at rollback time: schema and the complete
# completed-migrations list must equal the pre-deploy snapshot.
check_live_database_unchanged || exit 1

install -d -m 700 "$stage"
install -d -m 700 "$stage/wp-content"
# The preflight backup archive stores paths relative to wp-content
# (plugins/delnavazan-platform and themes/delnavazan-theme), so stage it under
# wp-content; extracting directly into $stage made the path check below fail
# after every deployment failure and blocked automatic rollback.
tar -C "$stage/wp-content" -xzf "$backup/application-files.tar.gz" plugins/delnavazan-platform themes/delnavazan-theme
staged_plugin="$stage/wp-content/plugins/delnavazan-platform"
staged_theme="$stage/wp-content/themes/delnavazan-theme"
[[ -f "$staged_plugin/delnavazan-platform.php" && -f "$staged_theme/style.css" ]] || { echo 'FAIL backup archive is missing previous application files' >&2; exit 1; }
staged_build="$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" "$staged_plugin/delnavazan-platform.php")"
[[ "$staged_build" == "$previous_build" ]] || { echo 'FAIL backup build identity does not match before.json previous build' >&2; exit 1; }
if ! find "$staged_plugin" "$staged_theme" -type f -name '*.php' -print0 | xargs -0 -n 1 php -l >/dev/null; then
  echo 'FAIL previous backup application contains PHP syntax errors; refusing rollback' >&2
  exit 1
fi
# Revalidate the live build and database markers after staging, immediately before
# any live mutation. The lock excludes compliant deployments, but this second check
# also catches an out-of-band or non-locking change made while staging ran.
check_live_failed_deployment || exit 1
check_live_database_unchanged || exit 1

if wp --path="$root" --skip-plugins --skip-themes maintenance-mode is-active >/dev/null 2>&1; then
  :
else
  wp --path="$root" --skip-plugins --skip-themes maintenance-mode activate >/dev/null
fi

# Pre-#1390 releases reject `intro_obligation` provider object mappings as corrupt.
# If the previous release cannot read them and the live database already contains
# any, automatic code rollback is unsafe: refuse (leaving maintenance mode active)
# and require a forward-fix instead.
if ! previous_release_reads_intro_obligation_mappings "$staged_plugin"; then
  intro_mapping_count="$(intro_obligation_mapping_count)" || intro_mapping_count='unknown'
  if [[ "$intro_mapping_count" != 0 ]]; then
    echo "FAIL previous release cannot read $intro_mapping_count intro_obligation provider mapping row(s); automatic code rollback refused; forward-fix required (maintenance mode remains active)" >&2
    exit 1
  fi
fi

mutation=1
if ! mv "$plugin" "$plugin_failed" || ! mv "$staged_plugin" "$plugin" || ! mv "$theme" "$theme_failed" || ! mv "$staged_theme" "$theme"; then
  echo 'FAIL atomic previous-release swap failed during automatic rollback' >&2
  exit 1
fi
chmod 755 "$root/wp-content" "$root/wp-content/plugins" "$root/wp-content/themes" "$plugin" "$theme"
find "$plugin" "$theme" -type d -exec chmod 755 {} +
find "$plugin" "$theme" -type f -exec chmod 644 {} +
restored_build="$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" "$plugin/delnavazan-platform.php")"
if [[ "$restored_build" != "$previous_build" ]]; then
  echo 'FAIL restored application build verification failed' >&2
  exit 1
fi
wp --path="$root" --skip-plugins --skip-themes cache flush >/dev/null 2>&1 || echo 'WARN WordPress cache flush failed after rollback' >&2
committed=1
rm -rf "$plugin_failed" "$theme_failed" 2>/dev/null || echo 'WARN could not remove failed rollback directories' >&2
history_record="$(printf '{"recorded_at":"%s","sha":"%s","build":"%s","status":"auto_rolled_back","restored_build":"%s","backup":"%s"}' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$sha" "$deployed_build" "$previous_build" "$backup")"
printf '%s\n' "$history_record" >> "$backup_root/deployment-history.jsonl"
chmod 600 "$backup_root/deployment-history.jsonl" 2>/dev/null || true
wp --path="$root" --skip-plugins --skip-themes maintenance-mode deactivate >/dev/null
trap - EXIT
release_lock
rm -rf "$stage" 2>/dev/null || true
printf '{"status":"auto_rolled_back","sha":"%s","restored_build":"%s","backup":"%s","database_restore":"not_performed_database_unchanged","maintenance_mode":"deactivated"}\n' "$sha" "$previous_build" "$backup"
REMOTE
