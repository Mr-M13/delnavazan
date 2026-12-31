#!/usr/bin/env bash
set -Eeuo pipefail

# DirectAdmin SSH must be enabled for the restricted production account before
# this workflow can run. The destination and WordPress paths are fixed here.
readonly PRODUCTION_HOST="cp119.hosting-cloud.net"
readonly PRODUCTION_ROOT="domains/delnavazan.com/public_html"
readonly SHA_RE='^[0-9a-f]{40}$'

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
[[ $# == 2 ]] || fail 'usage: deployment/production-deploy.sh production <full-40-character-main-sha>'
[[ $1 == production ]] || fail 'target must be exactly production'
[[ $2 =~ $SHA_RE ]] || fail 'source must be one full Git commit SHA'
: "${PRODUCTION_SSH_USER:?Set the restricted DirectAdmin production SSH user}"
: "${PRODUCTION_BACKUP_DIR:?Set an absolute private backup directory outside public_html}"
[[ "$PRODUCTION_SSH_USER" =~ ^[A-Za-z0-9._-]+$ ]] || fail 'SSH username contains unsupported characters'
[[ "$PRODUCTION_BACKUP_DIR" =~ ^/[A-Za-z0-9._/-]+$ ]] || fail 'backup directory must be an absolute safe path'

repo="$(git rev-parse --show-toplevel)"
cd "$repo"
git fetch --no-tags origin main
main_sha="$(git rev-parse origin/main)"
[[ "$2" == "$main_sha" ]] || fail "requested SHA is not current origin/main ($main_sha)"
git cat-file -e "$2^{commit}" 2>/dev/null || fail 'requested commit is unavailable locally'
[[ -z "$(git status --porcelain)" ]] || fail 'source checkout must be clean'

plugin_file="$(git show "$2:platform/delnavazan-platform.php")"
schema="$(sed -n "s/.*DZN_PLATFORM_SCHEMA_VERSION', '\([0-9][0-9]*\)'.*/\1/p" <<<"$plugin_file")"
version="$(sed -n "s/.*DZN_PLATFORM_VERSION', '\([^']*\)'.*/\1/p" <<<"$plugin_file")"
declared_build="$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" <<<"$plugin_file")"
build="main-${2:0:12}"
[[ -n "$schema" && -n "$version" && -n "$declared_build" ]] || fail 'Platform schema, version, or build identity is missing'
[[ "$version" =~ ^[0-9A-Za-z._-]+$ && "$build" =~ ^[0-9A-Za-z._-]+$ && "$declared_build" =~ ^[0-9A-Za-z._-]+$ ]] || fail 'Platform version/build identity contains unsupported characters'

readonly -a PLATFORM_PATHS=(
  platform/delnavazan-platform.php
  platform/uninstall.php
  platform/src
  platform/content
  platform/assets
)
readonly -a THEME_PATHS=(
  theme/style.css
  theme/theme.json
  theme/functions.php
  theme/header.php
  theme/footer.php
  theme/index.php
  theme/front-page.php
  theme/page.php
  theme/single.php
  theme/archive.php
  theme/search.php
  theme/searchform.php
  theme/404.php
  theme/comments.php
  theme/inc
  theme/template-parts
  theme/patterns
  theme/page-templates
  theme/assets
)
readonly -a FORBIDDEN_PACKAGE_PATHS=(
  tests
  docs
  runtime
  README.md
  .gitignore
  integration-conflict-resolution-manifest.md
  .DS_Store
)

scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
mkdir -p "$scratch/wp-content/plugins/delnavazan-platform" "$scratch/wp-content/themes/delnavazan-theme"
git archive "$2" "${PLATFORM_PATHS[@]}" | tar -x -C "$scratch/wp-content/plugins/delnavazan-platform" --strip-components=1
git archive "$2" "${THEME_PATHS[@]}" | tar -x -C "$scratch/wp-content/themes/delnavazan-theme" --strip-components=1
[[ -f "$scratch/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" && -f "$scratch/wp-content/plugins/delnavazan-platform/content/legal/recording-and-ai-policy.html" && -f "$scratch/wp-content/plugins/delnavazan-platform/src/Core/Infrastructure/Migration/Migrator.php" && -f "$scratch/wp-content/themes/delnavazan-theme/style.css" && -f "$scratch/wp-content/themes/delnavazan-theme/theme.json" ]] || fail 'Platform/theme package is incomplete'
for forbidden in "${FORBIDDEN_PACKAGE_PATHS[@]}"; do
  [[ ! -e "$scratch/wp-content/plugins/delnavazan-platform/$forbidden" ]] || fail "Platform package contains forbidden path: $forbidden"
  [[ ! -e "$scratch/wp-content/themes/delnavazan-theme/$forbidden" ]] || fail "Theme package contains forbidden path: $forbidden"
done
forbidden_artifact="$(find "$scratch/wp-content/plugins/delnavazan-platform" "$scratch/wp-content/themes/delnavazan-theme" -type f \( -name '*.md' -o -name '*.sh' -o -name '*.sql' -o -name '*.zip' -o -name '*.tar.gz' -o -name '.env*' -o -name '.gitignore' \) -print -quit)"
[[ -z "$forbidden_artifact" ]] || fail "Production package contains forbidden development artifact: $forbidden_artifact"
for asset in theme.css booking.css; do
  [[ -f "$scratch/wp-content/themes/delnavazan-theme/assets/css/$asset" ]] || fail "theme package is missing required assets/css/$asset"
done
for asset in navigation.js booking.js; do
  [[ -f "$scratch/wp-content/themes/delnavazan-theme/assets/js/$asset" ]] || fail "theme package is missing required assets/js/$asset"
done
python3 - "$scratch/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" "$build" <<'PY'
import pathlib, re, sys
path = pathlib.Path(sys.argv[1])
source = path.read_text()
stamped, count = re.subn(r"define\(\s*'DZN_PLATFORM_BUILD_ID',\s*'[^']*'\s*\);", f"define( 'DZN_PLATFORM_BUILD_ID', '{sys.argv[2]}' );", source)
if count != 1:
    raise SystemExit('Expected exactly one Platform build identity to stamp')
path.write_text(stamped)
PY
tar -C "$scratch" -czf "$scratch/deploy.tar.gz" wp-content
archive_sha="$(sha256sum "$scratch/deploy.tar.gz" | awk '{print $1}')"
theme_sha="$(sha256sum "$scratch/wp-content/themes/delnavazan-theme/style.css" | awk '{print $1}')"
theme_css_sha="$(sha256sum "$scratch/wp-content/themes/delnavazan-theme/assets/css/theme.css" | awk '{print $1}')"
booking_css_sha="$(sha256sum "$scratch/wp-content/themes/delnavazan-theme/assets/css/booking.css" | awk '{print $1}')"
navigation_js_sha="$(sha256sum "$scratch/wp-content/themes/delnavazan-theme/assets/js/navigation.js" | awk '{print $1}')"
booking_js_sha="$(sha256sum "$scratch/wp-content/themes/delnavazan-theme/assets/js/booking.js" | awk '{print $1}')"
git fetch --no-tags origin main
[[ "$(git rev-parse origin/main)" == "$2" ]] || fail 'origin/main moved while the deployment package was being prepared'

# Optional immutable release artifact directory (used by the guarded deploy
# workflow): preserve the exact verified bytes, checksum, and manifest so a
# release is reproducible and auditable independently of the host backup.
if [[ -n "${DZN_RELEASE_ARTIFACT_DIR:-}" ]]; then
  [[ "$DZN_RELEASE_ARTIFACT_DIR" =~ ^/[A-Za-z0-9._/-]+$ ]] || fail 'release artifact directory must be an absolute safe path'
  install -d -m 700 "$DZN_RELEASE_ARTIFACT_DIR"
  cp "$scratch/deploy.tar.gz" "$DZN_RELEASE_ARTIFACT_DIR/delnavazan-release-$2.tar.gz"
  printf '%s  delnavazan-release-%s.tar.gz\n' "$archive_sha" "$2" > "$DZN_RELEASE_ARTIFACT_DIR/SHA256SUMS"
  printf '{"sha":"%s","build":"%s","schema":"%s","version":"%s","archive_sha256":"%s","theme_style_sha256":"%s"}\n' "$2" "$build" "$schema" "$version" "$archive_sha" "$theme_sha" > "$DZN_RELEASE_ARTIFACT_DIR/release-manifest.json"
fi

cutover_offsite="${DZN_CUTOVER_OFFSITE_BACKUP:-0}"
[[ "$cutover_offsite" =~ ^(0|1)$ ]] || fail 'DZN_CUTOVER_OFFSITE_BACKUP must be 0 or 1'
readonly ssh_target="${PRODUCTION_SSH_USER}@${PRODUCTION_HOST}"
readonly upload=".dzn-production-deploy-${2}.tar.gz"
scp "$scratch/deploy.tar.gz" "$ssh_target:$upload"
ssh -T "$ssh_target" bash -s -- "$2" "$version" "$build" "$schema" "$PRODUCTION_ROOT" "$PRODUCTION_BACKUP_DIR" "$upload" "$archive_sha" "$declared_build" "$theme_sha" "$theme_css_sha" "$booking_css_sha" "$navigation_js_sha" "$booking_js_sha" "$cutover_offsite" <<'REMOTE'
set -Eeuo pipefail
sha="$1"; version="$2"; build="$3"; expected_schema="$4"; root_rel="$5"; backup_root="$6"; upload="$7"; expected_archive_sha="$8"; declared_build="$9"; expected_theme_sha="${10}"; expected_theme_css_sha="${11}"; expected_booking_css_sha="${12}"; expected_navigation_js_sha="${13}"; expected_booking_js_sha="${14}"; cutover_offsite="${15:-0}"
[[ "$sha" =~ ^[0-9a-f]{40}$ && "$root_rel" == 'domains/delnavazan.com/public_html' && "$expected_archive_sha" =~ ^[0-9a-f]{64}$ && "$expected_theme_sha" =~ ^[0-9a-f]{64}$ && "$expected_theme_css_sha" =~ ^[0-9a-f]{64}$ && "$expected_booking_css_sha" =~ ^[0-9a-f]{64}$ && "$expected_navigation_js_sha" =~ ^[0-9a-f]{64}$ && "$expected_booking_js_sha" =~ ^[0-9a-f]{64}$ ]] || { echo 'FAIL invalid deployment identity or target' >&2; exit 1; }
[[ "$backup_root" == /* && "$backup_root" =~ ^/[A-Za-z0-9._/-]+$ ]] || { echo 'FAIL backup path must be absolute and contain only safe path characters' >&2; exit 1; }
[[ "$cutover_offsite" =~ ^(0|1)$ ]] || { echo 'FAIL invalid cutover off-site backup flag' >&2; exit 1; }
root="$HOME/$root_rel"; plugin="$root/wp-content/plugins/delnavazan-platform"; theme="$root/wp-content/themes/delnavazan-theme"
[[ -f "$root/wp-load.php" && -f "$plugin/delnavazan-platform.php" && -f "$theme/style.css" ]] || { echo 'FAIL production WordPress/plugin/theme preflight failed' >&2; exit 1; }
command -v wp >/dev/null && command -v tar >/dev/null && command -v realpath >/dev/null || { echo 'FAIL WP-CLI, tar, and realpath are required' >&2; exit 1; }

# WP-CLI's `db export` runs mysqldump through Symfony Process, which needs
# proc_open(). Some hardened PHP CLI builds disable it. Keep the WP-CLI path as
# the primary export, then fall back to a direct dump using the credentials
# WordPress already stores. The password travels through MYSQL_PWD, never argv.
export_database(){
  local target="$1"
  rm -f "$target"
  if wp --path="$root" --skip-plugins --skip-themes db export "$target" --add-drop-table >/dev/null 2>&1 && [[ -s "$target" ]]; then
    return 0
  fi
  local dump=''
  if command -v mariadb-dump >/dev/null 2>&1; then dump='mariadb-dump'
  elif command -v mysqldump >/dev/null 2>&1; then dump='mysqldump'
  fi
  [[ -n "$dump" ]] || { echo 'FAIL database export failed and neither mariadb-dump nor mysqldump is installed' >&2; return 1; }
  local db_name db_user db_pass db_host host port socket rest
  db_name="$(wp --path="$root" --skip-plugins --skip-themes config get DB_NAME)" || return 1
  db_user="$(wp --path="$root" --skip-plugins --skip-themes config get DB_USER)" || return 1
  db_pass="$(wp --path="$root" --skip-plugins --skip-themes config get DB_PASSWORD)" || return 1
  db_host="$(wp --path="$root" --skip-plugins --skip-themes config get DB_HOST)" || return 1
  [[ -n "$db_name" && -n "$db_user" ]] || { echo 'FAIL database credentials are incomplete' >&2; return 1; }
  host="$db_host"; port=''; socket=''
  if [[ "$db_host" == *:* ]]; then
    host="${db_host%%:*}"; rest="${db_host#*:}"
    if [[ "$rest" =~ ^[0-9]+$ ]]; then port="$rest"; else socket="$rest"; fi
  fi
  if [[ -z "$socket" && "$host" == 'localhost' ]]; then
    socket="$(php -r 'echo ini_get("mysqli.default_socket");' 2>/dev/null || true)"
  fi
  local args=(--add-drop-table --single-transaction --quick --default-character-set=utf8mb4)
  [[ -n "$host" && "$host" != 'localhost' ]] && args+=(--host="$host")
  [[ -n "$port" ]] && args+=(--port="$port")
  [[ -n "$socket" ]] && args+=(--socket="$socket")
  MYSQL_PWD="$db_pass" "$dump" "${args[@]}" --user="$db_user" "$db_name" > "$target" || { echo 'FAIL direct database export failed' >&2; return 1; }
  [[ -s "$target" ]] || { echo 'FAIL direct database export is empty' >&2; return 1; }
  echo 'WP-CLI db export was unavailable; the preflight backup used the direct dump fallback.' >&2
}

# Keep the host deployment-backup directory bounded. The encrypted rclone
# remote is the durable history; locally, one complete preflight directory
# (database.sql, application-files.tar.gz and manifest) is kept only for the
# immediate rollback of this release. Older complete preflight directories are
# removed whole, including their database dump and manifest; incomplete
# directories are left untouched. This matches prune-production-backups.sh's
# KEEP=1 policy without the standalone script's Softaculous pass.
prune_deploy_backups(){
  local keep=1 count=0 name dir list
  [[ -d "$backup_root" ]] || return 0
  list="$backup_root/.deploy-prune.$$"
  find "$backup_root" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | LC_ALL=C sort -r > "$list"
  while IFS= read -r name; do
    [[ -n "$name" ]] || continue
    dir="$backup_root/$name"
    [[ -s "$dir/database.sql" ]] || continue
    [[ -f "$dir/deployment.json" || -f "$dir/before.json" ]] || continue
    count=$((count + 1))
    if (( count <= keep )); then continue; fi
    if ! rm -rf -- "$dir"; then
      echo "WARN backup retention could not remove $name" >&2
      continue
    fi
    echo "Backup retention removed $name"
  done < "$list"
  rm -f -- "$list"
}
root_real="$(realpath -m "$root")"; backup_real="$(realpath -m "$backup_root")"
[[ "$backup_real" != "$root_real" && "$backup_real" != "$root_real"/* ]] || { echo 'FAIL backup path resolves inside production public_html' >&2; exit 1; }
# Capture the authoritative live build, site identity and database baseline.
# Called before staging for early refusal and AGAIN after the shared mutation
# lock is held so a completed operator restore between preflight and lock
# acquisition is never recorded as a stale pre-restore baseline.
capture_live_baseline(){
  wp --path="$root" --skip-plugins --skip-themes core is-installed >/dev/null || { echo 'FAIL production WordPress core is not installed' >&2; return 1; }
  site_state="$(wp --path="$root" --skip-plugins --skip-themes eval 'echo json_encode(["home" => get_option("home"), "siteurl" => get_option("siteurl"), "blog_public" => (string) get_option("blog_public")]);')" || return 1
  if ! php -r '$s=json_decode($argv[1],true); exit(($s["home"]??"")==="https://delnavazan.com"&&($s["siteurl"]??"")==="https://delnavazan.com"&&($s["blog_public"]??"")==="1"?0:1);' "$site_state"; then
    echo "FAIL production URL/indexability preflight failed: $site_state" >&2
    return 1
  fi
  live_plugin="$(cat "$plugin/delnavazan-platform.php")" || return 1
  live_version="$(sed -n "s/.*DZN_PLATFORM_VERSION', '\([^']*\)'.*/\1/p" <<<"$live_plugin")"
  live_build="$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" <<<"$live_plugin")"
  [[ -n "$live_version" && -n "$live_build" ]] || { echo 'FAIL current Platform identity is unavailable' >&2; return 1; }
  before="$(wp --path="$root" --skip-plugins --skip-themes eval 'echo json_encode(["schema" => (string) get_option("dzn_platform_schema_version", "not-installed"), "migrations" => array_values((array) get_option("dzn_platform_completed_migrations", [])), "plugin_active" => in_array("delnavazan-platform/delnavazan-platform.php", (array) get_option("active_plugins", []), true), "stylesheet" => get_option("stylesheet")]);')" || return 1
  [[ "$(php -r '$s=json_decode($argv[1],true); echo ($s["plugin_active"]??false)?"active":"inactive";' "$before")" == active ]] || { echo 'FAIL Platform plugin is not active' >&2; return 1; }
  [[ "$(php -r '$s=json_decode($argv[1],true); echo $s["stylesheet"]??"";' "$before")" == delnavazan-theme ]] || { echo 'FAIL active theme is not delnavazan-theme' >&2; return 1; }
  return 0
}
capture_live_baseline || exit 1
[[ -f "$upload" && "$(sha256sum "$upload" | awk '{print $1}')" == "$expected_archive_sha" ]] || { echo 'FAIL uploaded package checksum mismatch' >&2; exit 1; }
staged="$HOME/.dzn-production-preflight-${sha}-$$"
install -d -m 700 "$staged"
if ! tar -xzf "$upload" -C "$staged" || ! find "$staged" -type f -name '*.php' -print0 | xargs -0 -n 1 php -l >/dev/null; then
  rm -rf "$staged"
  echo 'FAIL uploaded package does not extract or contains PHP syntax errors on the production runtime' >&2
  exit 1
fi
staged_plugin="$staged/wp-content/plugins/delnavazan-platform"
staged_theme="$staged/wp-content/themes/delnavazan-theme"
[[ -f "$staged_plugin/delnavazan-platform.php" && -f "$staged_plugin/content/legal/recording-and-ai-policy.html" && -f "$staged_plugin/src/Core/Infrastructure/Migration/Migrator.php" && -f "$staged_theme/style.css" && -f "$staged_theme/theme.json" && -f "$staged_theme/assets/css/theme.css" && -f "$staged_theme/assets/css/booking.css" && -f "$staged_theme/assets/js/navigation.js" && -f "$staged_theme/assets/js/booking.js" ]] || { rm -rf "$staged"; echo 'FAIL staged Platform/theme package is missing required files' >&2; exit 1; }
for forbidden in tests docs runtime README.md .gitignore integration-conflict-resolution-manifest.md .DS_Store; do
  [[ ! -e "$staged_plugin/$forbidden" && ! -e "$staged_theme/$forbidden" ]] || { rm -rf "$staged"; echo "FAIL staged package contains forbidden path: $forbidden" >&2; exit 1; }
done
[[ "$(sha256sum "$staged_theme/assets/css/theme.css" | awk '{print $1}')" == "$expected_theme_css_sha" && "$(sha256sum "$staged_theme/assets/css/booking.css" | awk '{print $1}')" == "$expected_booking_css_sha" && "$(sha256sum "$staged_theme/assets/js/navigation.js" | awk '{print $1}')" == "$expected_navigation_js_sha" && "$(sha256sum "$staged_theme/assets/js/booking.js" | awk '{print $1}')" == "$expected_booking_js_sha" ]] || { rm -rf "$staged"; echo 'FAIL staged theme asset checksum mismatch' >&2; exit 1; }
plugin_device="$(stat -c '%d' "$(dirname "$plugin")")"
theme_device="$(stat -c '%d' "$(dirname "$theme")")"
stage_device="$(stat -c '%d' "$staged")"
[[ "$plugin_device" == "$theme_device" && "$plugin_device" == "$stage_device" ]] || { rm -rf "$staged"; echo 'FAIL staged package and live app paths must share a filesystem for atomic installation' >&2; exit 1; }
install -d -m 700 "$backup_root"
# Host-level deployment lock: fail closed rather than allowing two overlapping
# deployments to replace the live directories or write backups concurrently.
deployment_lock="$backup_root/.deployment.lock"
deployment_lock_token="$$-${RANDOM}-$(date +%s)"
if ! mkdir -m 700 "$deployment_lock" 2>/dev/null; then
  echo "FAIL another production deployment holds the host lock: $deployment_lock" >&2
  exit 1
fi
deployment_lock_owner="$deployment_lock/owner"
if ! printf '%s\n' "$deployment_lock_token" > "$deployment_lock_owner"; then
  rm -f "$deployment_lock_owner" 2>/dev/null || true
  rmdir "$deployment_lock" 2>/dev/null || true
  echo 'FAIL could not record deployment lock ownership' >&2
  exit 1
fi
# Shared host mutation lock serializes deployment, automatic rollback and
# operator restore across the entire mutation + maintenance window. It is a
# sibling of the canonical production root so restore-point.sh resolves the
# exact same path without depending on the deployment backup directory.
mutation_lock="$(dirname "$root_real")/.dzn-production-mutation.lock"
mutation_lock_token="$$-${RANDOM}-$(date +%s)"
mutation_lock_owner="$mutation_lock/owner"
release_deployment_lock(){
  if [[ -n "${mutation_lock:-}" && -f "${mutation_lock_owner:-}" && "$(cat "$mutation_lock_owner" 2>/dev/null)" == "${mutation_lock_token:-}" ]]; then
    rm -f "$mutation_lock_owner" 2>/dev/null || true
    rmdir "$mutation_lock" 2>/dev/null || true
  fi
  if [[ -f "$deployment_lock_owner" && "$(cat "$deployment_lock_owner" 2>/dev/null)" == "$deployment_lock_token" ]]; then
    rm -f "$deployment_lock_owner" 2>/dev/null || true
    rmdir "$deployment_lock" 2>/dev/null || true
  else
    echo 'WARN deployment lock ownership changed; preserving the current lock' >&2
  fi
}
trap release_deployment_lock EXIT
if ! mkdir -m 700 "$mutation_lock" 2>/dev/null; then
  echo "FAIL another production deployment, rollback or restore holds the shared host mutation lock: $mutation_lock" >&2
  exit 1
fi
if ! printf '%s\n' "$mutation_lock_token" > "$mutation_lock_owner" 2>/dev/null || ! chmod 600 "$mutation_lock_owner" 2>/dev/null; then
  rm -f "$mutation_lock_owner" 2>/dev/null || true
  rmdir "$mutation_lock" 2>/dev/null || true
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
assert_no_restore_recovery_hold "$restore_recovery_marker" deployment || exit 1
# Bind the baseline to the shared lock: a restore/deploy cannot complete between
# this recapture and the backup/export/swap while the lock is held.
capture_live_baseline || { echo 'FAIL live production baseline could not be re-captured under the shared mutation lock' >&2; exit 1; }
# Free the oldest preflight application archive before creating this run's
# backup, so a nearly-full disk does not turn a routine deploy into a failure.
prune_deploy_backups || echo 'WARN pre-deploy backup retention pass failed; continuing' >&2
stamp="$(date -u +%Y%m%dT%H%M%SZ)-$$"; backup="$backup_root/${stamp}-${sha}"
umask 077; mkdir -m 700 "$backup"
before="$(php -r '$s=json_decode($argv[1],true); $s["version"]=$argv[2]; $s["build"]=$argv[3]; echo json_encode($s, JSON_UNESCAPED_SLASHES);' "$before" "$live_version" "$live_build")"
printf '%s\n' "$before" > "$backup/before.json"
tar -C "$root/wp-content" -czf "$backup/application-files.tar.gz" plugins/delnavazan-platform themes/delnavazan-theme
export_database "$backup/database.sql" || { echo 'FAIL database backup could not be created; no production change was made' >&2; exit 1; }
printf '%s\n' "{\"target\":\"https://delnavazan.com\",\"sha\":\"$sha\",\"platform_version\":\"$version\",\"platform_build\":\"$build\",\"declared_source_build\":\"$declared_build\",\"expected_schema\":\"$expected_schema\",\"archive_sha256\":\"$expected_archive_sha\",\"theme_style_sha256\":\"$expected_theme_sha\",\"backup\":\"$backup\",\"status\":\"preflight_complete\"}" > "$backup/deployment.json"

if [[ "$cutover_offsite" == '1' ]]; then
  cutover_uploader="$HOME/bin/dzn-upload-cutover-backup.sh"
  [[ -x "$cutover_uploader" ]] || { echo 'FAIL encrypted pre-deployment cutover backup uploader is not installed' >&2; exit 1; }
  DZN_BACKUP_ROOT="$backup_root" DZN_CUTOVER_BACKUP_REMOTE='rclone-crypt:delnavazan-rollback-points/cutover' DZN_BACKUP_PRUNE_ENABLED="${DZN_CUTOVER_BACKUP_PRUNE_ENABLED:-0}" bash "$cutover_uploader" "$backup" || { echo 'FAIL encrypted pre-deployment cutover backup upload failed; no production change was made' >&2; exit 1; }
fi

maintenance=0
deployment_mutation_started=0
deployment_committed=0
plugin_previous="${plugin}.dzn-previous-${stamp}"
theme_previous="${theme}.dzn-previous-${stamp}"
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
restore_files(){
  local restore_failed=0
  if [[ -e "$plugin_previous" ]]; then
    rm -rf "$plugin" && mv "$plugin_previous" "$plugin" || restore_failed=1
  fi
  if [[ -e "$theme_previous" ]]; then
    rm -rf "$theme" && mv "$theme_previous" "$theme" || restore_failed=1
  fi
  if [[ ! -d "$plugin" || ! -d "$theme" ]]; then
    install -d "$(dirname "$plugin")" "$(dirname "$theme")"
    tar -C "$root/wp-content" -xzf "$backup/application-files.tar.gz" || restore_failed=1
  fi
  return "$restore_failed"
}
on_exit(){
  local result=$?
  local forward_failed=0
  local forward_completed=0
  trap - EXIT
  trap '' HUP INT TERM
  if [[ "$deployment_mutation_started" == 1 && "$deployment_committed" == 0 ]]; then
    local restore_allowed=1
    local mapping_count=''
    if [[ -e "$plugin_previous" ]] && ! previous_release_reads_intro_obligation_mappings "$plugin_previous"; then
      if ! mapping_count="$(intro_obligation_mapping_count)" || [[ "$mapping_count" != 0 ]]; then
        restore_allowed=0
        echo "FAIL previous release cannot read ${mapping_count:-unknown} intro_obligation provider mapping row(s); automatic application rollback refused; forward-fix required (maintenance mode remains on; file backup: $backup)" >&2
      fi
    fi
    if [[ "$restore_allowed" == 1 ]]; then
      if ! restore_files; then
        echo "FAIL automatic application-file rollback failed; file backup: $backup" >&2
      else
        echo "Application files restored after failed deployment; maintenance mode remains on; file backup: $backup" >&2
      fi
    else
      if [[ ! -d "$plugin" && -d "$staged_plugin" ]]; then
        if rm -rf "$plugin" && mv "$staged_plugin" "$plugin"; then forward_completed=1; else forward_failed=1; fi
      fi
      if [[ ! -d "$theme" && -d "$staged_theme" ]]; then
        if rm -rf "$theme" && mv "$staged_theme" "$theme"; then forward_completed=1; else forward_failed=1; fi
      fi
      if [[ ! -d "$plugin" || ! -d "$theme" ]]; then forward_failed=1; fi
      if [[ "$forward_failed" == 1 ]]; then
        echo "FAIL automatic application rollback refused and staged new-release files could not be completed in place; staged new-release files and upload preserved for manual recovery (staged: $staged; upload: $upload; file backup: $backup)" >&2
      else
        if [[ -d "$plugin" && -d "$theme" ]]; then
          chmod 755 "$root/wp-content" "$root/wp-content/plugins" "$root/wp-content/themes" "$plugin" "$theme" 2>/dev/null || true
        fi
        if [[ "$forward_completed" == 1 ]]; then
          echo "FAIL automatic application rollback refused; staged new-release files completed in place for forward-fix (maintenance mode remains on; file backup: $backup; previous directories preserved beside live paths if any)" >&2
        else
          echo "FAIL automatic application rollback refused; live new-release files present for forward-fix (maintenance mode remains on; file backup: $backup; previous directories preserved beside live paths if any)" >&2
        fi
      fi
    fi
  fi
  if [[ "$forward_failed" == 0 ]]; then
    rm -f "$upload" 2>/dev/null || true
    rm -rf "$staged" || echo 'WARN could not remove staged package directory' >&2
  else
    echo "Recovery sources preserved for manual forward-fix: staged=$staged upload=$upload file_backup=$backup" >&2
  fi
  release_deployment_lock
  exit "$result"
}
trap on_exit EXIT
deployment_mutation_started=1
# A previous failed smoke check can intentionally leave maintenance enabled.
# Preserve that fail-closed state and allow a subsequent verified deployment to recover.
if wp --path="$root" --skip-plugins --skip-themes maintenance-mode is-active >/dev/null 2>&1; then
  echo 'Existing production maintenance mode detected; continuing guarded deployment.'
else
  wp --path="$root" --skip-plugins --skip-themes maintenance-mode activate >/dev/null
fi
maintenance=1
if ! mv "$plugin" "$plugin_previous" || ! mv "$staged_plugin" "$plugin"; then
  echo "FAIL atomic Platform directory replacement failed; file backup: $backup" >&2
  exit 1
fi
if ! mv "$theme" "$theme_previous" || ! mv "$staged_theme" "$theme"; then
  echo "FAIL atomic theme directory replacement failed; file backup: $backup" >&2
  exit 1
fi
rm -f "$upload"

# Public WordPress application paths must remain traversable by the web server.
# The deployment staging area is intentionally private (0700), so normalise
# public directory modes after the atomic moves and before runtime verification.
chmod 755 "$root/wp-content" "$root/wp-content/plugins" "$root/wp-content/themes" "$plugin" "$theme"
find "$plugin" "$theme" -type d -exec chmod 755 {} +
find "$plugin" "$theme" -type f -exec chmod 644 {} +
for public_dir in "$root/wp-content" "$root/wp-content/plugins" "$root/wp-content/themes" "$plugin" "$theme"; do
  [[ "$(stat -c '%a' "$public_dir")" == 755 ]] || { echo "FAIL public application directory is not web-traversable: $public_dir" >&2; exit 1; }
done

# Force WordPress through the Platform's canonical Migrator. This call is
# idempotent and fails the deployment if migration or its verifier throws.
if ! wp --path="$root" eval '\Delnavazan\Platform\Core\Infrastructure\Migration\Migrator::maybe_upgrade();'; then
  printf '%s\n' "{\"status\":\"migration_failed\",\"sha\":\"$sha\",\"backup\":\"$backup\",\"db_compatibility\":\"unknown\",\"database_restore\":\"manual operator decision required\"}" > "$backup/failure.json"
  echo "FAIL migration failed; maintenance mode remains on; application-file rollback will run; DB backup and state: $backup" >&2
  exit 1
fi

after="$(wp --path="$root" eval 'echo json_encode(["schema" => (string) get_option("dzn_platform_schema_version", "not-installed"), "migrations" => array_values((array) get_option("dzn_platform_completed_migrations", [])), "version" => DZN_PLATFORM_VERSION, "build" => DZN_PLATFORM_BUILD_ID, "plugin_active" => in_array("delnavazan-platform/delnavazan-platform.php", (array) get_option("active_plugins", []), true), "stylesheet" => get_option("stylesheet")]);')"
db_compatibility="$(php -r '$b=json_decode($argv[1],true); $a=json_decode($argv[2],true); $unchanged=(($b["schema"]??"")===($a["schema"]??"")) && (($b["migrations"]??[])==($a["migrations"]??[])); echo $unchanged ? "unchanged" : "migrated";' "$before" "$after")"
installed_theme_sha="$(sha256sum "$theme/style.css" | awk '{print $1}')"
installed_theme_css_sha="$(sha256sum "$theme/assets/css/theme.css" | awk '{print $1}')"
installed_booking_css_sha="$(sha256sum "$theme/assets/css/booking.css" | awk '{print $1}')"
installed_navigation_js_sha="$(sha256sum "$theme/assets/js/navigation.js" | awk '{print $1}')"
installed_booking_js_sha="$(sha256sum "$theme/assets/js/booking.js" | awk '{print $1}')"
if ! php -r '$s=json_decode($argv[1],true); exit(($s["schema"]??"")===$argv[2]&&($s["version"]??"")===$argv[3]&&($s["build"]??"")===$argv[4]&&($s["plugin_active"]??false)===true&&($s["stylesheet"]??"")==="delnavazan-theme"?0:1);' "$after" "$expected_schema" "$version" "$build" || [[ "$installed_theme_sha" != "$expected_theme_sha" || "$installed_theme_css_sha" != "$expected_theme_css_sha" || "$installed_booking_css_sha" != "$expected_booking_css_sha" || "$installed_navigation_js_sha" != "$expected_navigation_js_sha" || "$installed_booking_js_sha" != "$expected_booking_js_sha" ]]; then
  printf '%s\n' "{\"status\":\"identity_verification_failed\",\"sha\":\"$sha\",\"before\":$before,\"after\":$after,\"backup\":\"$backup\"}" > "$backup/failure.json"
  echo "FAIL post-deploy identity/schema verification failed; maintenance mode remains on; application-file rollback will run; file backup: $backup" >&2
  exit 1
fi
# Invalidate WordPress caches now that the new build and schema are verified.
wp --path="$root" --skip-plugins --skip-themes cache flush >/dev/null 2>&1 || echo 'WARN WordPress cache flush failed after deploy; versioned build identity still invalidates application caches' >&2
printf '%s\n' "{\"target\":\"https://delnavazan.com\",\"sha\":\"$sha\",\"build\":\"$build\",\"archive_sha256\":\"$expected_archive_sha\",\"theme_style_sha256\":\"$expected_theme_sha\",\"declared_source_build\":\"$declared_build\",\"before\":$before,\"after\":$after,\"backup\":\"$backup\",\"db_compatibility\":\"$db_compatibility\",\"previous_release_backup\":\"$backup/application-files.tar.gz\",\"status\":\"deployed\"}" > "$backup/deployment.json"
deployment_committed=1
# Deployment audit history: append-only JSONL outside public_html. The newest
# complete backup remains the previous release rollback point; the immutable
# release package artifact is retained by the deployment workflow.
history_record="$(printf '{\"recorded_at\":\"%s\",\"sha\":\"%s\",\"build\":\"%s\",\"schema\":\"%s\",\"status\":\"deployed\",\"db_compatibility\":\"%s\",\"backup\":\"%s\"}' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$sha" "$build" "$expected_schema" "$db_compatibility" "$backup")"
printf '%s\n' "$history_record" >> "$backup_root/deployment-history.jsonl"
chmod 600 "$backup_root/deployment-history.jsonl" 2>/dev/null || true
prune_deploy_backups || echo 'WARN post-deploy backup retention pass failed; inspect the backup directory' >&2
wp --path="$root" maintenance-mode deactivate >/dev/null; maintenance=0
rm -rf "$plugin_previous" "$theme_previous" || echo 'WARN prior app directories remain beside the live paths' >&2
# The EXIT trap owns lock removal; do not remove it before the process exits.
cat "$backup/deployment.json"
REMOTE
