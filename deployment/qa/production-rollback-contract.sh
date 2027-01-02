#!/usr/bin/env bash
# Source contract for reliable production deployment, guarded automatic app
# rollback, lock/caching/history/artifact retention, and failure notification.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
deploy="$ROOT/deployment/production-deploy.sh"
rollback="$ROOT/deployment/qa/production-auto-rollback.sh"
decision="$ROOT/deployment/qa/production-rollback-decision.sh"
workflow="$ROOT/.github/workflows/deploy-production.yml"
fail(){ echo "FAIL $1" >&2; exit 1; }
need(){ grep -Fq -- "$2" "$1" || fail "$(basename "$1") missing required boundary: $2"; }
forbid(){ if grep -Fq -- "$2" "$1"; then fail "$(basename "$1") must not contain: $2"; fi; }

for f in "$deploy" "$rollback" "$decision" "$workflow"; do
  [[ -f "$f" ]] || fail "missing $f"
done
bash -n "$deploy" || fail 'production-deploy.sh syntax'
bash -n "$rollback" || fail 'production-auto-rollback.sh syntax'
bash -n "$decision" || fail 'production-rollback-decision.sh syntax'
php "$ROOT/deployment/qa/production-rollback-decision-unit.php" || fail 'rollback decision unit'

# Reliable deployment controls.
need "$deploy" 'deployment_lock="$backup_root/.deployment.lock"'
need "$deploy" 'if ! mkdir -m 700 "$deployment_lock" 2>/dev/null'
need "$deploy" 'another production deployment holds the host lock'
need "$deploy" 'deployment_lock_token='
need "$deploy" 'deployment_lock_owner="$deployment_lock/owner"'
need "$deploy" 'release_deployment_lock(){'
need "$deploy" 'trap release_deployment_lock EXIT'
need "$deploy" '.dzn-production-mutation.lock'
need "$deploy" 'another production deployment, rollback or restore holds the shared host mutation lock'
need "$rollback" '.dzn-production-mutation.lock'
need "$rollback" 'another production deployment, rollback or restore holds the shared host mutation lock'
need "$ROOT/deployment/qa/restore-point.sh" '.dzn-production-mutation.lock'
need "$ROOT/deployment/qa/restore-point.sh" 'another production deployment, rollback or restore holds the shared host mutation lock'
for f in "$deploy" "$rollback"; do
  need "$f" 'restore_recovery_marker="$(dirname "$root_real")/.dzn-restore-recovery-required"'
  need "$f" 'assert_no_restore_recovery_hold(){'
  need "$f" 'restore recovery hold is present'
  need "$f" 'assert_no_restore_recovery_hold "$restore_recovery_marker"'
done
need "$ROOT/deployment/qa/restore-point.sh" '.dzn-restore-recovery-required'
need "$ROOT/deployment/qa/restore-point.sh" 'restore recovery hold written at'
need "$ROOT/deployment/qa/restore-point.sh" 'DZN_DATABASE_RESTORE_STARTED=1'
need "$ROOT/deployment/qa/restore-point.sh" 'restore_failed_at='
deploy_mutation_mkdir_line="$(grep -nF 'if ! mkdir -m 700 "$mutation_lock"' "$deploy" | head -1 | cut -d: -f1)"
deploy_prune_line="$(grep -nF 'prune_deploy_backups ||' "$deploy" | head -1 | cut -d: -f1)"
deploy_maint_line="$(grep -nF "maintenance-mode activate" "$deploy" | head -1 | cut -d: -f1)"
[[ -n "$deploy_mutation_mkdir_line" && -n "$deploy_prune_line" && -n "$deploy_maint_line" && "$deploy_mutation_mkdir_line" -lt "$deploy_prune_line" && "$deploy_prune_line" -lt "$deploy_maint_line" ]] || fail 'deploy must acquire shared mutation lock before backup work and maintenance activation'
need "$deploy" 'capture_live_baseline(){'
need "$deploy" 'live production baseline could not be re-captured under the shared mutation lock'
deploy_capture2_line="$(grep -nF 'capture_live_baseline || {' "$deploy" | head -1 | cut -d: -f1)"
deploy_backup_before_line="$(grep -nF 'before="$(php -r' "$deploy" | head -1 | cut -d: -f1)"
deploy_hold_line="$(grep -nF 'assert_no_restore_recovery_hold "$restore_recovery_marker" deployment' "$deploy" | head -1 | cut -d: -f1)"
[[ -n "$deploy_hold_line" && -n "$deploy_capture2_line" && -n "$deploy_backup_before_line" && "$deploy_mutation_mkdir_line" -lt "$deploy_hold_line" && "$deploy_hold_line" -lt "$deploy_capture2_line" && "$deploy_capture2_line" -lt "$deploy_prune_line" && "$deploy_capture2_line" -lt "$deploy_backup_before_line" ]] || fail 'deploy must refuse a restore recovery hold and recapture live baseline under the shared mutation lock before backup/prune/before.json'
rollback_mutation_mkdir_line="$(grep -nF 'if ! mkdir -m 700 "$mutation_lock"' "$rollback" | head -1 | cut -d: -f1)"
rollback_stage_line="$(grep -nF 'tar -C "$stage/wp-content"' "$rollback" | head -1 | cut -d: -f1)"
rollback_hold_line="$(grep -nF 'assert_no_restore_recovery_hold "$restore_recovery_marker" automatic rollback' "$rollback" | head -1 | cut -d: -f1)"
[[ -n "$rollback_mutation_mkdir_line" && -n "$rollback_hold_line" && -n "$rollback_stage_line" && "$rollback_mutation_mkdir_line" -lt "$rollback_hold_line" && "$rollback_hold_line" -lt "$rollback_stage_line" ]] || fail 'rollback must refuse a restore recovery hold under the shared mutation lock before staging/live work'
[[ -n "$deploy_hold_line" && "$deploy_mutation_mkdir_line" -lt "$deploy_hold_line" ]] || fail 'deploy must refuse a restore recovery hold under the shared mutation lock'
restore_flag_line="$(grep -nF 'DZN_DATABASE_RESTORE_STARTED=1' "$ROOT/deployment/qa/restore-point.sh" | head -1 | cut -d: -f1)"
restore_import_line2="$(grep -nF 'if ! restore_database "$point_dir/$DB_FILE"' "$ROOT/deployment/qa/restore-point.sh" | head -1 | cut -d: -f1)"
[[ -n "$restore_flag_line" && -n "$restore_import_line2" && "$restore_flag_line" -lt "$restore_import_line2" ]] || fail 'restore must mark database mutation-start before import so failures write the durable recovery hold'
restore_script="$ROOT/deployment/qa/restore-point.sh"
restore_mutation_mkdir_line="$(grep -nF 'if ! mkdir -m 700 "$mutation_lock"' "$restore_script" | head -1 | cut -d: -f1)"
restore_maint_line="$(grep -nF 'could not enable, refresh and verify maintenance mode' "$restore_script" | head -1 | cut -d: -f1)"
restore_import_line="$(grep -nF 'restore_database "$point_dir/$DB_FILE"' "$restore_script" | head -1 | cut -d: -f1)"
[[ -n "$restore_mutation_mkdir_line" && -n "$restore_maint_line" && -n "$restore_import_line" && "$restore_mutation_mkdir_line" -lt "$restore_maint_line" && "$restore_mutation_mkdir_line" -lt "$restore_import_line" ]] || fail 'restore must acquire shared mutation lock before maintenance/queries/import'
need "$deploy" 'trap on_exit EXIT'
need "$deploy" 'dzn_platform_completed_migrations'
need "$deploy" 'db_compatibility'
need "$deploy" 'echo $unchanged ? "unchanged" : "migrated"'
need "$deploy" 'cache flush'
need "$deploy" 'deployment-history.jsonl'
need "$deploy" 'previous_release_backup'
need "$deploy" 'DZN_RELEASE_ARTIFACT_DIR'
need "$deploy" 'delnavazan-release-$2.tar.gz'
need "$deploy" 'release-manifest.json'
need "$deploy" 'local keep=1'
need "$deploy" 'prune_deploy_backups'
need "$deploy" 'tar -C "$root/wp-content" -czf "$backup/application-files.tar.gz" plugins/delnavazan-platform themes/delnavazan-theme'
# Existing safety invariants remain: atomic moves, maintenance, rollback trap,
# preflight DB export, and identity verification before commit.
for text in 'backup/database.sql' 'Migrator::maybe_upgrade()' 'deployment_committed=1' 'main-${2:0:12}' 'trap on_exit EXIT' 'restore_files'; do
  need "$deploy" "$text"
done

# Guarded rollback must never restore a database, never migrate, and must
# refuse when database compatibility is not proven unchanged.
need "$rollback" 'db_compatibility'
need "$rollback" '"unchanged"'
need "$rollback" 'dzn_platform_completed_migrations'
need "$rollback" 'schema/migrations changed since pre-deploy snapshot'
need "$rollback" '.deployment.lock'
need "$rollback" 'maintenance-mode activate'
need "$rollback" 'maintenance-mode deactivate'
need "$rollback" 'cache flush'
need "$rollback" 'application-files.tar.gz'
need "$rollback" 'install -d -m 700 "$stage/wp-content"'
need "$rollback" 'tar -C "$stage/wp-content" -xzf "$backup/application-files.tar.gz" plugins/delnavazan-platform themes/delnavazan-theme'
forbid "$rollback" 'tar -C "$stage" -xzf "$backup/application-files.tar.gz"'
need "$rollback" 'staged_plugin="$stage/wp-content/plugins/delnavazan-platform"'
need "$rollback" 'staged_theme="$stage/wp-content/themes/delnavazan-theme"'
need "$rollback" 'auto_rolled_back'
need "$rollback" 'database_restore":"not_performed_database_unchanged"'
for forbidden in 'db import' 'wp db' 'Migrator' 'migrate' 'database.sql'; do
  forbid "$rollback" "$forbidden"
done
forbid "$rollback" 'DROP DATABASE'
forbid "$rollback" 'TRUNCATE'
# Previous release swap is guarded: backup is verified before live mutation and
# failed live directories are restored if the swap does not complete.
need "$rollback" 'plugin_failed'
need "$rollback" 'staged_build'
need "$rollback" 'restored_build'
need "$rollback" 'trap cleanup EXIT'
# Intro-obligation mapping rollback guard: pre-#1390 releases treat
# `intro_obligation` provider object mappings as corrupt, so automatic code
# rollback must refuse when rows exist (or the count cannot be read).
for f in "$deploy" "$rollback"; do
  need "$f" 'previous_release_reads_intro_obligation_mappings(){'
  need "$f" 'intro_obligation_mapping_count(){'
  need "$f" "dzn_payment_provider_objects WHERE canonical_kind='intro_obligation'"
  need "$f" 'forward-fix required'
  need "$f" 'suppress_errors(true)'
  need "$f" 'last_error'
  need "$f" 'read_failed'
done
need "$rollback" 'previous_release_reads_intro_obligation_mappings "$staged_plugin"'
need "$deploy" 'previous_release_reads_intro_obligation_mappings "$plugin_previous"'
rollback_intro_line="$(grep -nF 'previous_release_reads_intro_obligation_mappings "$staged_plugin"' "$rollback" | head -1 | cut -d: -f1)"
rollback_maint_line="$(grep -nF 'maintenance-mode activate' "$rollback" | head -1 | cut -d: -f1)"
rollback_mutation_line="$(grep -nF 'mutation=1' "$rollback" | head -1 | cut -d: -f1)"
[[ -n "$rollback_intro_line" && -n "$rollback_maint_line" && -n "$rollback_mutation_line" && "$rollback_maint_line" -lt "$rollback_intro_line" && "$rollback_intro_line" -lt "$rollback_mutation_line" ]] || fail 'auto-rollback must activate maintenance before the intro_obligation mapping compatibility guard and only then allow mutation'
need "$deploy" 'staged new-release files completed in place'
need "$deploy" 'staged new-release files and upload preserved for manual recovery'
need "$deploy" 'Recovery sources preserved for manual forward-fix'
need "$deploy" 'forward_failed'
deploy_intro_line="$(grep -nF 'previous_release_reads_intro_obligation_mappings "$plugin_previous"' "$deploy" | head -1 | cut -d: -f1)"
deploy_restore_call_line="$(grep -nF 'if ! restore_files; then' "$deploy" | head -1 | cut -d: -f1)"
[[ -n "$deploy_intro_line" && -n "$deploy_restore_call_line" && "$deploy_intro_line" -lt "$deploy_restore_call_line" ]] || fail 'deploy failure restore must check intro_obligation mapping compatibility before restoring previous files'
need "$rollback" 'lock_owner_token='
need "$rollback" 'lock_owner="$lock/owner"'
need "$rollback" 'release_lock(){'
need "$rollback" 'if [[ -f "$lock_owner" && "$(cat "$lock_owner" 2>/dev/null)" == "$lock_owner_token" ]]'
need "$deploy" 'if [[ -f "$deployment_lock_owner" && "$(cat "$deployment_lock_owner" 2>/dev/null)" == "$deployment_lock_token" ]]'
# Lock ownership: both paths record a per-run owner token, remove the lock only when
# the owner file still matches, keep the lock through maintenance deactivation, and
# disarm the EXIT trap before the final rollback release_lock call.
rollback_deactivate_line="$(grep -nF 'maintenance-mode deactivate' "$rollback" | tail -1 | cut -d: -f1)"
rollback_disarm_line="$(grep -nF 'trap - EXIT' "$rollback" | tail -1 | cut -d: -f1)"
rollback_release_line="$(grep -nF 'release_lock' "$rollback" | tail -1 | cut -d: -f1)"
[[ -n "$rollback_deactivate_line" && -n "$rollback_disarm_line" && -n "$rollback_release_line" && "$rollback_deactivate_line" -lt "$rollback_disarm_line" && "$rollback_disarm_line" -lt "$rollback_release_line" ]] || fail 'rollback must deactivate maintenance and disarm the EXIT trap before its final ownership-checked lock release'
# Deploy's EXIT trap owns lock removal after the committed path; no separate pre-exit rmdir.
if awk '/deployment_committed=1/{committed=1} committed && /rmdir "\$deployment_lock"/{found=1} /cat "\$backup\/deployment.json"/{committed=0} END{exit found?0:1}' "$deploy"; then
  fail 'production deploy must not remove the host lock before EXIT-trap cleanup owns it'
fi
# Both trap handlers must use the ownership-checked release helper, never a direct rmdir.
deploy_on_exit_body="$(awk '/^on_exit\(\)\{/{f=1} f{print} f&&/^}/{exit}' "$deploy")"
[[ -n "$deploy_on_exit_body" ]] || fail 'production deploy on_exit function not found'
grep -Fq 'release_deployment_lock' <<<"$deploy_on_exit_body" || fail 'production deploy on_exit must call release_deployment_lock'
if grep -Fq 'rmdir "$deployment_lock"' <<<"$deploy_on_exit_body"; then fail 'production deploy on_exit must not remove the lock directly'; fi
rollback_cleanup_body="$(awk '/^cleanup\(\)\{/{f=1} f{print} f&&/^}/{exit}' "$rollback")"
[[ -n "$rollback_cleanup_body" ]] || fail 'production rollback cleanup function not found'
grep -Fq 'release_lock' <<<"$rollback_cleanup_body" || fail 'production rollback cleanup must call release_lock'
if grep -Fq 'rmdir "$lock"' <<<"$rollback_cleanup_body"; then fail 'production rollback cleanup must not remove the lock directly'; fi
# Token generation must happen before lock acquisition so a command-substitution failure cannot leak a lock.
deploy_token_line="$(grep -nF 'deployment_lock_token=' "$deploy" | head -1 | cut -d: -f1)"
deploy_mkdir_line="$(grep -nF 'if ! mkdir -m 700 "$deployment_lock"' "$deploy" | head -1 | cut -d: -f1)"
[[ -n "$deploy_token_line" && -n "$deploy_mkdir_line" && "$deploy_token_line" -lt "$deploy_mkdir_line" ]] || fail 'deploy lock token must be prepared before mkdir'
rollback_token_line="$(grep -nF 'lock_owner_token=' "$rollback" | head -1 | cut -d: -f1)"
rollback_mkdir_line="$(grep -nF 'if ! mkdir -m 700 "$lock"' "$rollback" | head -1 | cut -d: -f1)"
[[ -n "$rollback_token_line" && -n "$rollback_mkdir_line" && "$rollback_token_line" -lt "$rollback_mkdir_line" ]] || fail 'rollback lock token must be prepared before mkdir'
need "$deploy" 'rm -f "$deployment_lock_owner" 2>/dev/null || true'
need "$rollback" 'rm -f "$lock_owner" 2>/dev/null || true'
need "$ROOT/docs/BACKUP-ROLLBACK-RUNBOOK.md" '.deployment.lock/owner'
runbook="$(cat "$ROOT/docs/BACKUP-ROLLBACK-RUNBOOK.md")"
grep -Fq 'first acquires' <<<"$runbook" && grep -Fq 'revalidates the live build and database snapshot again immediately before maintenance' <<<"$runbook" || fail 'rollback runbook must describe lock-before-validation and pre-swap revalidation order'
# Deploy baseline recapture: a completed restore between preflight capture and
# the shared-lock recapture must produce fresh persisted build/schema baseline.
baseline_dir="$(mktemp -d)"
trap 'rm -rf "$baseline_dir"' EXIT
baseline_fn="$(awk '/^capture_live_baseline\(\)\{/{f=1} f{print} f&&/^}$/{exit}' "$deploy")"
[[ -n "$baseline_fn" ]] || fail 'capture_live_baseline function missing from production-deploy.sh'
mkdir -p "$baseline_dir/bin" "$baseline_dir/root/wp-content/plugins/delnavazan-platform" "$baseline_dir/root/wp-content/themes/delnavazan-theme"
cat > "$baseline_dir/bin/wp" <<'FAKEWP'
#!/usr/bin/env bash
args="$*"
if [[ "$args" == *'core is-installed'* ]]; then exit 0; fi
if [[ "$args" == *'get_option("home")'* ]]; then
  printf '%s\n' '{"home":"https://delnavazan.com","siteurl":"https://delnavazan.com","blog_public":"1"}'
  exit 0
fi
if [[ "$args" == *'dzn_platform_schema_version'* ]]; then
  if [[ "${DZN_TEST_BASELINE_MODE:-pre}" == 'post' ]]; then
    printf '%s\n' '{"schema":"67","migrations":["001_initial_core_schema","067_restored"],"plugin_active":true,"stylesheet":"delnavazan-theme"}'
  else
    printf '%s\n' '{"schema":"66","migrations":["001_initial_core_schema"],"plugin_active":true,"stylesheet":"delnavazan-theme"}'
  fi
  exit 0
fi
exit 1
FAKEWP
chmod 755 "$baseline_dir/bin/wp"
(
  set -Eeuo pipefail
  root="$baseline_dir/root"
  plugin="$root/wp-content/plugins/delnavazan-platform"
  theme="$root/wp-content/themes/delnavazan-theme"
  export PATH="$baseline_dir/bin:$PATH"
  eval "$baseline_fn"
  printf '%s\n' '<?php' "define( 'DZN_PLATFORM_VERSION', '4.1.0' );" "define( 'DZN_PLATFORM_BUILD_ID', 'main-111111111111' );" > "$plugin/delnavazan-platform.php"
  DZN_TEST_BASELINE_MODE=pre capture_live_baseline
  [[ "$before" == *'"schema":"66"'* && "$live_build" == 'main-111111111111' ]] || exit 31
  # Simulate a completed operator restore between preflight and lock acquisition.
  printf '%s\n' '<?php' "define( 'DZN_PLATFORM_VERSION', '4.2.0' );" "define( 'DZN_PLATFORM_BUILD_ID', 'main-aaaaaaaaaaaa' );" > "$plugin/delnavazan-platform.php"
  DZN_TEST_BASELINE_MODE=post capture_live_baseline
  [[ "$before" == *'"schema":"67"'* && "$before" == *'067_restored'* && "$live_build" == 'main-aaaaaaaaaaaa' && "$live_version" == '4.2.0' ]] || exit 32
  printf '%s\n' "$before" > "$baseline_dir/before.json"
) || fail 'deploy baseline recapture test failed'
grep -Fq '"schema":"67"' "$baseline_dir/before.json" || fail 'persisted deploy before.json did not match re-captured restored database schema'
grep -Fq '067_restored' "$baseline_dir/before.json" || fail 'persisted deploy before.json did not include re-captured migrations'
rm -rf "$baseline_dir"; trap - EXIT

# Offline behavioral check of the actual extracted release functions.
lock_test_dir="$(mktemp -d)"
trap 'rm -rf "$lock_test_dir"' EXIT
deploy_release_fn="$(awk '/^release_deployment_lock\(\)\{/{f=1} f{print} f&&/^}/{exit}' "$deploy")"
rollback_release_fn="$(awk '/^release_lock\(\)\{/{f=1} f{print} f&&/^}/{exit}' "$rollback")"
[[ -n "$deploy_release_fn" && -n "$rollback_release_fn" ]] || fail 'lock release helpers missing for behavioral check'
(
  set -Eeuo pipefail
  deployment_lock="$lock_test_dir/deploy.lock"
  deployment_lock_owner="$deployment_lock/owner"
  deployment_lock_token="token-a"
  eval "$deploy_release_fn"
  mutation_lock="$lock_test_dir/shared.lock"; mutation_lock_owner="$mutation_lock/owner"; mutation_lock_token="shared-a"
  mkdir -m 700 "$deployment_lock"; printf '%s\n' 'token-a' > "$deployment_lock_owner"
  mkdir -m 700 "$mutation_lock"; printf '%s\n' 'shared-a' > "$mutation_lock_owner"
  release_deployment_lock
  [[ ! -e "$deployment_lock" && ! -e "$mutation_lock" ]] || exit 11
  mkdir -m 700 "$deployment_lock"
  release_deployment_lock >/dev/null 2>&1
  [[ -d "$deployment_lock" ]] || exit 12
  rmdir "$deployment_lock"
  mkdir -m 700 "$deployment_lock"; printf '%s\n' 'token-b' > "$deployment_lock_owner"
  release_deployment_lock >/dev/null 2>&1
  [[ -f "$deployment_lock_owner" && "$(cat "$deployment_lock_owner")" == 'token-b' ]] || exit 13
  rm -f "$deployment_lock_owner"; rmdir "$deployment_lock"
  lock="$lock_test_dir/rollback.lock"
  lock_owner="$lock/owner"
  lock_owner_token="token-r"
  eval "$rollback_release_fn"
  mutation_lock="$lock_test_dir/shared-rollback.lock"; mutation_lock_owner="$mutation_lock/owner"; mutation_lock_token="shared-r"
  mkdir -m 700 "$lock"; printf '%s\n' 'token-r' > "$lock_owner"
  mkdir -m 700 "$mutation_lock"; printf '%s\n' 'shared-r' > "$mutation_lock_owner"
  release_lock
  [[ ! -e "$lock" && ! -e "$mutation_lock" ]] || exit 14
  mkdir -m 700 "$lock"
  release_lock >/dev/null 2>&1
  [[ -d "$lock" ]] || exit 15
  rmdir "$lock"
  mkdir -m 700 "$lock"; printf '%s\n' 'token-other' > "$lock_owner"
  release_lock >/dev/null 2>&1
  [[ -f "$lock_owner" && "$(cat "$lock_owner")" == 'token-other' ]] || exit 16
  rm -f "$lock_owner"; rmdir "$lock"
) || fail 'lock ownership release behavior check failed'
rm -rf "$lock_test_dir"; trap - EXIT

# Restore recovery hold gate behavior for both deploy and rollback (regular file/symlink fail closed).
hold_test_dir="$(mktemp -d)"
trap 'rm -rf "$hold_test_dir"' EXIT
for script in "$deploy" "$rollback"; do
  gate_fn="$(awk '/^assert_no_restore_recovery_hold\(\)\{/{f=1} f{print} f&&/^}$/{exit}' "$script")"
  [[ -n "$gate_fn" ]] || fail "missing assert_no_restore_recovery_hold in $(basename "$script")"
  (
    set -Eeuo pipefail
    eval "$gate_fn"
    marker="$hold_test_dir/marker-$(basename "$script")"
    assert_no_restore_recovery_hold "$marker" deployment
    printf 'restore_failed_at=test\n' > "$marker"
    if assert_no_restore_recovery_hold "$marker" deployment > "$hold_test_dir/gate.out" 2>&1; then exit 41; fi
    grep -Fq 'restore recovery hold is present' "$hold_test_dir/gate.out" || exit 42
    rm -f "$marker"
    ln -s "$hold_test_dir/missing-target" "$marker"
    if assert_no_restore_recovery_hold "$marker" deployment > "$hold_test_dir/gate.out" 2>&1; then exit 43; fi
    grep -Fq 'restore recovery hold is present' "$hold_test_dir/gate.out" || exit 44
    rm -f "$marker"
  ) || fail "restore recovery hold gate behavior failed in $(basename "$script")"
done
rm -rf "$hold_test_dir"; trap - EXIT

# Offline extraction regression: the preflight archive is rooted at wp-content
# (plugins/... and themes/...), and rollback must stage it under wp-content so
# the copied build/style paths exist before any live swap. This reproduces the
# 2026-12-25 failure where extracting into $stage made every rollback refuse.
extract_test_dir="$(mktemp -d)"
trap 'rm -rf "$extract_test_dir"' EXIT
mkdir -p "$extract_test_dir/src/wp-content/plugins/delnavazan-platform" \
  "$extract_test_dir/src/wp-content/themes/delnavazan-theme" \
  "$extract_test_dir/backup" "$extract_test_dir/stage/wp-content"
printf '%s\n' "<?php define( 'DZN_PLATFORM_BUILD_ID', 'main-aaaaaaaaaaaa' );" \
  > "$extract_test_dir/src/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
printf '%s\n' '/* Theme */' > "$extract_test_dir/src/wp-content/themes/delnavazan-theme/style.css"
tar -C "$extract_test_dir/src/wp-content" -czf "$extract_test_dir/backup/application-files.tar.gz" \
  plugins/delnavazan-platform themes/delnavazan-theme
tar -C "$extract_test_dir/stage/wp-content" -xzf "$extract_test_dir/backup/application-files.tar.gz" \
  plugins/delnavazan-platform themes/delnavazan-theme
[[ -f "$extract_test_dir/stage/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" ]] \
  || fail 'rollback extraction regression: staged plugin entrypoint missing under wp-content'
[[ -f "$extract_test_dir/stage/wp-content/themes/delnavazan-theme/style.css" ]] \
  || fail 'rollback extraction regression: staged theme style missing under wp-content'
[[ ! -e "$extract_test_dir/stage/plugins" && ! -e "$extract_test_dir/stage/themes" ]] \
  || fail 'rollback extraction regression: archive must not extract outside wp-content'
rm -rf "$extract_test_dir"; trap - EXIT


# Lock-before-validation and pre-swap revalidation regression. A fake ssh runs the
# actual remote script locally against a disposable production-shaped tree and a
# fake wp that injects a concurrent DB/build change between the first validation
# and the file swap.
lock_line="$(grep -nF 'if ! mkdir -m 700 "$lock"' "$rollback" | head -1 | cut -d: -f1)"
first_live_build_line="$(grep -nF 'check_live_failed_deployment || exit 1' "$rollback" | head -1 | cut -d: -f1)"
first_live_db_line="$(grep -nF 'check_live_database_unchanged || exit 1' "$rollback" | head -1 | cut -d: -f1)"
[[ -n "$lock_line" && -n "$first_live_build_line" && -n "$first_live_db_line" && "$lock_line" -lt "$first_live_build_line" && "$lock_line" -lt "$first_live_db_line" ]] || fail 'rollback must acquire the host lock before reading live build/database markers'
staged_line="$(grep -nF 'staged_build=' "$rollback" | head -1 | cut -d: -f1)"
recheck_build_line="$(grep -nF 'check_live_failed_deployment || exit 1' "$rollback" | tail -1 | cut -d: -f1)"
recheck_db_line="$(grep -nF 'check_live_database_unchanged || exit 1' "$rollback" | tail -1 | cut -d: -f1)"
maintenance_line="$(grep -nF 'maintenance-mode activate' "$rollback" | head -1 | cut -d: -f1)"
[[ -n "$staged_line" && -n "$recheck_build_line" && -n "$recheck_db_line" && -n "$maintenance_line" && "$staged_line" -lt "$recheck_build_line" && "$staged_line" -lt "$recheck_db_line" && "$recheck_build_line" -lt "$maintenance_line" && "$recheck_db_line" -lt "$maintenance_line" ]] || fail 'rollback must revalidate live build and database markers after staging and before maintenance/swap'

race_dir="$(mktemp -d)"
trap 'rm -rf "$race_dir"' EXIT
race_sha='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
race_build="main-${race_sha:0:12}"
race_previous='main-bbbbbbbbbbbb'
race_home="$race_dir/home"
race_root="$race_home/domains/delnavazan.com/public_html"
race_plugin="$race_root/wp-content/plugins/delnavazan-platform"
race_theme="$race_root/wp-content/themes/delnavazan-theme"
race_backup_root="$race_home/backups"
race_backup="$race_backup_root/20261226T000000Z-1-$race_sha"
race_prev="$race_dir/prev"
mkdir -p "$race_dir/bin" "$race_plugin" "$race_theme" "$race_backup" \
  "$race_prev/wp-content/plugins/delnavazan-platform" "$race_prev/wp-content/themes/delnavazan-theme"
printf '%s\n' '<?php // WordPress bootstrap' > "$race_root/wp-load.php"
printf '%s\n' "<?php define( 'DZN_PLATFORM_BUILD_ID', '$race_build' );" > "$race_plugin/delnavazan-platform.php"
printf '%s\n' '/* Theme */' > "$race_theme/style.css"
printf '%s\n' "<?php define( 'DZN_PLATFORM_BUILD_ID', '$race_previous' );" > "$race_prev/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
mkdir -p "$race_prev/wp-content/plugins/delnavazan-platform/src/Core/Application/PaymentExecution"
printf '%s\n' "<?php final class PaymentExecutionRule { public const CANONICAL_KINDS=array('obligation','intro_obligation'); }" > "$race_prev/wp-content/plugins/delnavazan-platform/src/Core/Application/PaymentExecution/PaymentExecutionRule.php"
printf '%s\n' '/* Theme */' > "$race_prev/wp-content/themes/delnavazan-theme/style.css"
tar -C "$race_prev/wp-content" -czf "$race_backup/application-files.tar.gz" plugins/delnavazan-platform themes/delnavazan-theme
printf '%s\n' '{"schema":"66","migrations":["001_initial_core_schema"],"build":"main-bbbbbbbbbbbb"}' > "$race_backup/before.json"
printf '%s\n' "{\"sha\":\"$race_sha\",\"build\":\"$race_build\",\"status\":\"deployed\",\"db_compatibility\":\"unchanged\"}" > "$race_backup/deployment.json"
cat > "$race_dir/bin/ssh" <<'FAKESSH'
#!/usr/bin/env bash
shift 2
exec "$@"
FAKESSH
cat > "$race_dir/bin/realpath" <<'FAKEREAL'
#!/usr/bin/env bash
p="${@: -1}"
printf '%s/%s\n' "$(cd "$(dirname "$p")" 2>/dev/null && pwd -P)" "$(basename "$p")"
FAKEREAL
cat > "$race_dir/bin/wp" <<'FAKEWP'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$DZN_TEST_WP_LOG"
args="$*"
if [[ "$args" == *" eval "* && "$args" == *'payment_provider_objects'* ]]; then
  case "${DZN_TEST_INTRO_MODE:-none}" in
    rows) printf '%s\n' '3'; exit 0;;
    fail) exit 1;;
    invalid) printf '%s\n' 'not-a-count'; exit 0;;
    *) printf '%s\n' '0'; exit 0;;
  esac
fi
if [[ "$args" == *" eval "* ]]; then
  count=0
  [[ -f "$DZN_TEST_WP_COUNT" ]] && count="$(cat "$DZN_TEST_WP_COUNT")"
  count=$((count + 1))
  printf '%s' "$count" > "$DZN_TEST_WP_COUNT"
  if [[ "${DZN_TEST_WP_MODE:-match}" == 'race_db' && "$count" -eq 2 ]]; then
    printf '%s\n' '{"schema":"67","migrations":["001_initial_core_schema","067_concurrent"]}'
  elif [[ "${DZN_TEST_WP_MODE:-match}" == 'race_build' && "$count" -eq 1 && -n "${DZN_TEST_PLUGIN_FILE:-}" ]]; then
    printf '%s\n' "<?php define( 'DZN_PLATFORM_BUILD_ID', 'main-cccccccccccc' );" > "$DZN_TEST_PLUGIN_FILE"
    printf '%s\n' '{"schema":"66","migrations":["001_initial_core_schema"]}'
  else
    printf '%s\n' '{"schema":"66","migrations":["001_initial_core_schema"]}'
  fi
  exit 0
fi
if [[ "$args" == *'maintenance-mode is-active'* ]]; then
  [[ -n "${DZN_TEST_MAINT_FILE:-}" && -f "$DZN_TEST_MAINT_FILE" ]] && exit 0
  exit 1
fi
if [[ "$args" == *'maintenance-mode activate'* ]]; then
  [[ -n "${DZN_TEST_MAINT_FILE:-}" ]] && { mkdir -p "$(dirname "$DZN_TEST_MAINT_FILE")" 2>/dev/null || true; : > "$DZN_TEST_MAINT_FILE"; }
  exit 0
fi
if [[ "$args" == *'maintenance-mode deactivate'* ]]; then
  [[ -n "${DZN_TEST_MAINT_FILE:-}" ]] && rm -f "$DZN_TEST_MAINT_FILE"
  exit 0
fi
exit 0
FAKEWP
chmod 755 "$race_dir/bin/ssh" "$race_dir/bin/realpath" "$race_dir/bin/wp"
race_log="$race_dir/wp.log"
race_count="$race_dir/wp.count"

# 1. A held lock refuses before any live DB marker read.
mkdir -m 700 "$race_backup_root/.deployment.lock"
printf '%s\n' 'other-deployment' > "$race_backup_root/.deployment.lock/owner"
if env HOME="$race_home" PATH="$race_dir/bin:$PATH" PRODUCTION_SSH_USER='dzn-test' \
  DZN_TEST_WP_LOG="$race_log" DZN_TEST_WP_COUNT="$race_count" DZN_TEST_WP_MODE='match' \
  bash "$rollback" "$race_sha" "$race_backup" > "$race_dir/lock.out" 2>&1; then
  fail 'rollback must refuse when the host lock is held'
fi
grep -Fq 'another deployment/rollback holds the host lock' "$race_dir/lock.out" || fail 'held-lock refusal message missing'
[[ ! -e "$race_log" ]] || fail 'held-lock refusal must happen before any live build/database marker read'
[[ -f "$race_backup_root/.deployment.lock/owner" ]] || fail 'held lock must be preserved'
rm -f "$race_backup_root/.deployment.lock/owner"; rmdir "$race_backup_root/.deployment.lock"

# 1b. A held shared host mutation lock refuses rollback before any wp/live read or mutation.
mkdir -p "$race_home/domains/delnavazan.com/.dzn-production-mutation.lock"
printf '%s\n' 'other-shared-owner' > "$race_home/domains/delnavazan.com/.dzn-production-mutation.lock/owner"
rm -f "$race_log" "$race_count" "$race_dir/lock.out"
if env HOME="$race_home" PATH="$race_dir/bin:$PATH" PRODUCTION_SSH_USER='dzn-test' \
  DZN_TEST_WP_LOG="$race_log" DZN_TEST_WP_COUNT="$race_count" DZN_TEST_WP_MODE='match' \
  bash "$rollback" "$race_sha" "$race_backup" > "$race_dir/shared_lock.out" 2>&1; then
  fail 'rollback must refuse when the shared host mutation lock is held'
fi
grep -Fq 'shared host mutation lock' "$race_dir/shared_lock.out" || fail 'shared mutation lock refusal message missing for rollback'
[[ ! -e "$race_log" ]] || fail 'shared mutation lock refusal must happen before any wp/live marker read'
[[ ! -e "$race_backup_root/.deployment.lock" ]] || fail 'shared mutation lock refusal must release the rollback deployment lock'
[[ -f "$race_home/domains/delnavazan.com/.dzn-production-mutation.lock/owner" && "$(cat "$race_home/domains/delnavazan.com/.dzn-production-mutation.lock/owner")" == 'other-shared-owner' ]] || fail 'shared mutation lock refusal modified the foreign lock'
rm -f "$race_home/domains/delnavazan.com/.dzn-production-mutation.lock/owner"; rmdir "$race_home/domains/delnavazan.com/.dzn-production-mutation.lock"

# 1c. A durable restore recovery hold blocks rollback before any live read/mutation
# and leaves pre-existing maintenance and the hold untouched (sequence after a
# failed restore that may have partially changed the database).
restore_hold="$race_home/domains/delnavazan.com/.dzn-restore-recovery-required"
printf 'restore_failed_at=2026-12-31T15:00:00Z point=20261231T052300Z\n' > "$restore_hold"
mkdir -p "$race_home/stub-state"; printf 'active\n' > "$race_home/stub-state/active"
rm -f "$race_log" "$race_count" "$race_dir/restore_hold.out"
if env HOME="$race_home" PATH="$race_dir/bin:$PATH" PRODUCTION_SSH_USER='dzn-test' \
  DZN_TEST_WP_LOG="$race_log" DZN_TEST_WP_COUNT="$race_count" DZN_TEST_WP_MODE='match' DZN_TEST_MAINT_FILE="$race_home/stub-state/active" \
  bash "$rollback" "$race_sha" "$race_backup" > "$race_dir/restore_hold.out" 2>&1; then
  fail 'rollback must refuse when a restore recovery hold is present'
fi
grep -Fq 'restore recovery hold is present' "$race_dir/restore_hold.out" || fail 'restore recovery hold refusal message missing for rollback'
[[ ! -e "$race_log" ]] || fail 'restore recovery hold refusal must happen before any wp/live marker read'
[[ -f "$restore_hold" ]] || fail 'restore recovery hold refusal must preserve the hold'
[[ -f "$race_home/stub-state/active" ]] || fail 'restore recovery hold refusal must not clear maintenance state'
[[ ! -e "$race_backup_root/.deployment.lock" ]] || fail 'restore recovery hold refusal must release the rollback deployment lock'
[[ ! -e "$race_home/domains/delnavazan.com/.dzn-production-mutation.lock" ]] || fail 'restore recovery hold refusal must release the shared mutation lock'
rm -f "$restore_hold" "$race_home/stub-state/active"

# 2. A DB migration committed after the first check is caught by the pre-swap revalidation.
if env HOME="$race_home" PATH="$race_dir/bin:$PATH" PRODUCTION_SSH_USER='dzn-test' \
  DZN_TEST_WP_LOG="$race_log" DZN_TEST_WP_COUNT="$race_count" DZN_TEST_WP_MODE='race_db' \
  bash "$rollback" "$race_sha" "$race_backup" > "$race_dir/race_db.out" 2>&1; then
  fail 'rollback must refuse when the database changes between validation and swap'
fi
grep -Fq 'database schema/migrations changed since pre-deploy snapshot' "$race_dir/race_db.out" || fail 'pre-swap database revalidation failure message missing'
[[ "$(grep -c ' eval ' "$race_log")" == 2 ]] || fail 'rollback must run the live database check twice (before staging and before swap)'
if grep -Fq 'maintenance-mode activate' "$race_log"; then fail 'pre-swap revalidation failure must not activate maintenance mode'; fi
[[ ! -e "$race_backup_root/.deployment.lock" ]] || fail 'race failure must release the host lock'
[[ "$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" "$race_plugin/delnavazan-platform.php")" == "$race_build" ]] || fail 'race failure must leave the live failed-deployment files untouched'
[[ ! -e "$race_backup_root/deployment-history.jsonl" ]] || fail 'race failure must not append a rollback history record'
[[ ! -e "$race_dir"/home/.dzn-auto-rollback-* ]] || fail 'race failure must remove the staging directory'

# 3. A live build changed while staging ran is caught by the pre-swap build revalidation.
rm -f "$race_log" "$race_count"
if env HOME="$race_home" PATH="$race_dir/bin:$PATH" PRODUCTION_SSH_USER='dzn-test' \
  DZN_TEST_WP_LOG="$race_log" DZN_TEST_WP_COUNT="$race_count" DZN_TEST_WP_MODE='race_build' \
  DZN_TEST_PLUGIN_FILE="$race_plugin/delnavazan-platform.php" \
  bash "$rollback" "$race_sha" "$race_backup" > "$race_dir/race_build.out" 2>&1; then
  fail 'rollback must refuse when the live build changes while staging runs'
fi
grep -Fq 'is not the failed deployment' "$race_dir/race_build.out" || fail 'pre-swap build revalidation failure message missing'
if grep -Fq 'maintenance-mode activate' "$race_log"; then fail 'pre-swap build revalidation failure must not activate maintenance mode'; fi
[[ ! -e "$race_backup_root/.deployment.lock" ]] || fail 'build-race failure must release the host lock'
[[ ! -e "$race_backup_root/deployment-history.jsonl" ]] || fail 'build-race failure must not append a rollback history record'
[[ "$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" "$race_plugin/delnavazan-platform.php")" == 'main-cccccccccccc' ]] || fail 'build-race failure must not swap or overwrite the concurrently changed live files'
[[ ! -e "$race_dir"/home/.dzn-auto-rollback-* ]] || fail 'build-race failure must remove the staging directory'

# 4. A previous release without intro_obligation support refuses rollback when
#    the live database already contains mapping rows (code revert alone unsafe).
printf '%s\n' "<?php define( 'DZN_PLATFORM_BUILD_ID', '$race_build' );" > "$race_plugin/delnavazan-platform.php"
race_prev_old="$race_dir/prev-old"
race_backup_old="$race_backup_root/20261226T000000Z-2-$race_sha"
mkdir -p "$race_prev_old/wp-content/plugins/delnavazan-platform/src/Core/Application/PaymentExecution" \
  "$race_prev_old/wp-content/themes/delnavazan-theme" "$race_backup_old"
printf '%s\n' "<?php define( 'DZN_PLATFORM_BUILD_ID', '$race_previous' );" > "$race_prev_old/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
printf '%s\n' "<?php final class PaymentExecutionRule { public const CANONICAL_KINDS=array('obligation'); }" > "$race_prev_old/wp-content/plugins/delnavazan-platform/src/Core/Application/PaymentExecution/PaymentExecutionRule.php"
printf '%s\n' '/* Theme */' > "$race_prev_old/wp-content/themes/delnavazan-theme/style.css"
tar -C "$race_prev_old/wp-content" -czf "$race_backup_old/application-files.tar.gz" plugins/delnavazan-platform themes/delnavazan-theme
cp "$race_backup/before.json" "$race_backup_old/before.json"
cp "$race_backup/deployment.json" "$race_backup_old/deployment.json"
rm -f "$race_log" "$race_count" "$race_home/stub-state/active"
if env HOME="$race_home" PATH="$race_dir/bin:$PATH" PRODUCTION_SSH_USER='dzn-test' \
  DZN_TEST_WP_LOG="$race_log" DZN_TEST_WP_COUNT="$race_count" DZN_TEST_WP_MODE='match' DZN_TEST_INTRO_MODE='rows' DZN_TEST_MAINT_FILE="$race_home/stub-state/active" \
  bash "$rollback" "$race_sha" "$race_backup_old" > "$race_dir/intro_rows.out" 2>&1; then
  fail 'rollback must refuse when previous release cannot read existing intro_obligation mappings'
fi
grep -Fq 'previous release cannot read 3 intro_obligation provider mapping row(s); automatic code rollback refused; forward-fix required' "$race_dir/intro_rows.out" || fail 'intro mapping rollback refusal message missing'
grep -Fq 'maintenance-mode activate' "$race_log" || fail 'intro mapping refusal must ensure maintenance mode is activated'
[[ -f "$race_home/stub-state/active" ]] || fail 'intro mapping refusal must leave maintenance mode active'
[[ "$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" "$race_plugin/delnavazan-platform.php")" == "$race_build" ]] || fail 'intro mapping refusal must leave live failed deployment files untouched'
[[ ! -e "$race_backup_root/deployment-history.jsonl" ]] || fail 'intro mapping refusal must not append rollback history'
[[ ! -e "$race_backup_root/.deployment.lock" ]] || fail 'intro mapping refusal must release the host lock'
[[ ! -e "$race_dir"/home/.dzn-auto-rollback-* ]] || fail 'intro mapping refusal must remove the staging directory'

# 5. Unknown/unreadable mapping count fails closed for a pre-support previous release.
rm -f "$race_log" "$race_count" "$race_home/stub-state/active"
if env HOME="$race_home" PATH="$race_dir/bin:$PATH" PRODUCTION_SSH_USER='dzn-test' \
  DZN_TEST_WP_LOG="$race_log" DZN_TEST_WP_COUNT="$race_count" DZN_TEST_WP_MODE='match' DZN_TEST_INTRO_MODE='fail' DZN_TEST_MAINT_FILE="$race_home/stub-state/active" \
  bash "$rollback" "$race_sha" "$race_backup_old" > "$race_dir/intro_fail.out" 2>&1; then
  fail 'rollback must fail closed when intro mapping count cannot be read'
fi
grep -Fq 'previous release cannot read unknown intro_obligation provider mapping row(s); automatic code rollback refused; forward-fix required' "$race_dir/intro_fail.out" || fail 'intro mapping unreadable refusal message missing'
[[ -f "$race_home/stub-state/active" ]] || fail 'intro mapping unreadable refusal must leave maintenance mode active'
[[ "$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" "$race_plugin/delnavazan-platform.php")" == "$race_build" ]] || fail 'intro mapping unreadable refusal must leave live files untouched'
[[ ! -e "$race_backup_root/.deployment.lock" ]] || fail 'intro mapping unreadable refusal must release the host lock'

# 5b. Invalid/non-numeric mapping count also fails closed and leaves maintenance active.
rm -f "$race_log" "$race_count" "$race_home/stub-state/active"
if env HOME="$race_home" PATH="$race_dir/bin:$PATH" PRODUCTION_SSH_USER='dzn-test' \
  DZN_TEST_WP_LOG="$race_log" DZN_TEST_WP_COUNT="$race_count" DZN_TEST_WP_MODE='match' DZN_TEST_INTRO_MODE='invalid' DZN_TEST_MAINT_FILE="$race_home/stub-state/active" \
  bash "$rollback" "$race_sha" "$race_backup_old" > "$race_dir/intro_invalid.out" 2>&1; then
  fail 'rollback must fail closed when intro mapping count is non-numeric'
fi
grep -Fq 'previous release cannot read unknown intro_obligation provider mapping row(s); automatic code rollback refused; forward-fix required' "$race_dir/intro_invalid.out" || fail 'intro mapping invalid-count refusal message missing'
[[ -f "$race_home/stub-state/active" ]] || fail 'intro mapping invalid-count refusal must leave maintenance mode active'
[[ "$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" "$race_plugin/delnavazan-platform.php")" == "$race_build" ]] || fail 'intro mapping invalid-count refusal must leave live files untouched'

# 5c. Old release with zero intro_obligation rows still rolls back normally.
rm -f "$race_log" "$race_count" "$race_home/stub-state/active"
if ! env HOME="$race_home" PATH="$race_dir/bin:$PATH" PRODUCTION_SSH_USER='dzn-test' \
  DZN_TEST_WP_LOG="$race_log" DZN_TEST_WP_COUNT="$race_count" DZN_TEST_WP_MODE='match' DZN_TEST_INTRO_MODE='none' DZN_TEST_MAINT_FILE="$race_home/stub-state/active" \
  bash "$rollback" "$race_sha" "$race_backup_old" > "$race_dir/intro_zero.out" 2>&1; then
  fail "rollback with old previous release and zero intro mappings should proceed: $(cat "$race_dir/intro_zero.out")"
fi
[[ "$(sed -n "s/.*DZN_PLATFORM_BUILD_ID', '\([^']*\)'.*/\1/p" "$race_plugin/delnavazan-platform.php")" == "$race_previous" ]] || fail 'zero-mapping rollback did not restore the previous release build'
[[ ! -f "$race_home/stub-state/active" ]] || fail 'successful rollback must deactivate maintenance mode'
[[ -f "$race_backup_root/deployment-history.jsonl" ]] || fail 'successful rollback must append rollback history'
[[ ! -e "$race_backup_root/.deployment.lock" ]] || fail 'successful rollback must release the host lock'

# 6. The extracted compatibility helpers behave correctly for old/new releases and counts.
helper_dir="$race_dir/helpers"
mkdir -p "$helper_dir/bin" "$helper_dir/new/src/Core/Application/PaymentExecution" "$helper_dir/old/src/Core/Application/PaymentExecution" "$helper_dir/missing"
printf '%s\n' "'intro_obligation'" > "$helper_dir/new/src/Core/Application/PaymentExecution/PaymentExecutionRule.php"
printf '%s\n' "'obligation'" > "$helper_dir/old/src/Core/Application/PaymentExecution/PaymentExecutionRule.php"
cat > "$helper_dir/bin/wp" <<'FAKEWP2'
#!/usr/bin/env bash
[[ "${WP_STUB_MODE:-ok}" == 'ok' ]] && { printf '%s' "${WP_STUB_COUNT:-0}"; exit 0; }
[[ "${WP_STUB_MODE:-ok}" == 'invalid' ]] && { printf 'oops'; exit 0; }
[[ "${WP_STUB_MODE:-ok}" == 'sentinel' ]] && { printf 'read_failed'; exit 0; }
exit 1
FAKEWP2
chmod 755 "$helper_dir/bin/wp"
for script in "$deploy" "$rollback"; do
  extract_fn(){ awk -v fn="$2" '$0 ~ "^" fn "\\(\\)\\{" {f=1} f{print} f&&/^}$/ {exit}' "$1"; }
  { extract_fn "$script" previous_release_reads_intro_obligation_mappings; extract_fn "$script" intro_obligation_mapping_count; } > "$helper_dir/functions.sh"
  [[ -s "$helper_dir/functions.sh" ]] || fail "missing extractable intro mapping helpers in $(basename "$script")"
  (
    set -Eeuo pipefail
    root="$helper_dir/root"
    eval "$(cat "$helper_dir/functions.sh")"
    export PATH="$helper_dir/bin:$PATH"
    previous_release_reads_intro_obligation_mappings "$helper_dir/new" || exit 21
    if previous_release_reads_intro_obligation_mappings "$helper_dir/old"; then exit 22; fi
    if previous_release_reads_intro_obligation_mappings "$helper_dir/missing"; then exit 23; fi
    WP_STUB_MODE=ok WP_STUB_COUNT=0 intro_obligation_mapping_count | grep -qx '0' || exit 24
    WP_STUB_MODE=ok WP_STUB_COUNT=3 intro_obligation_mapping_count | grep -qx '3' || exit 25
    if WP_STUB_MODE=fail intro_obligation_mapping_count >/dev/null 2>&1; then exit 26; fi
    if WP_STUB_MODE=invalid intro_obligation_mapping_count >/dev/null 2>&1; then exit 27; fi
    if WP_STUB_MODE=sentinel intro_obligation_mapping_count >/dev/null 2>&1; then exit 28; fi
  ) || fail "intro mapping compatibility helper behavior failed in $(basename "$script")"
done

# 7. Behavioral test of production-deploy.sh on_exit refusal/completion semantics.
trap_dir="$race_dir/deploy-trap"
mkdir -p "$trap_dir"
extract_deploy_fn(){ awk -v fn="$2" '$0 ~ "^" fn "\\(\\)\\{" {f=1} f{print} f&&/^}$/ {exit}' "$1"; }
{
  extract_deploy_fn "$deploy" previous_release_reads_intro_obligation_mappings
  extract_deploy_fn "$deploy" intro_obligation_mapping_count
  extract_deploy_fn "$deploy" restore_files
  extract_deploy_fn "$deploy" release_deployment_lock
  extract_deploy_fn "$deploy" on_exit
} > "$trap_dir/functions.sh"
[[ -s "$trap_dir/functions.sh" ]] || fail 'could not extract production-deploy.sh on_exit functions'
run_deploy_trap_case(){
  local name="$1" supports="$2" count_mode="$3" plugin_live_state="$4" theme_live_state="$5" drop_staged_plugin="${6:-no}"
  local case_dir="$trap_dir/$name"
  local root="$case_dir/root"
  local plugin="$case_dir/root/wp-content/plugins/delnavazan-platform"
  local theme="$case_dir/root/wp-content/themes/delnavazan-theme"
  local staged="$case_dir/staged"
  local staged_plugin="$case_dir/staged/wp-content/plugins/delnavazan-platform"
  local staged_theme="$case_dir/staged/wp-content/themes/delnavazan-theme"
  local plugin_previous="${plugin}.dzn-previous-test"
  local theme_previous="${theme}.dzn-previous-test"
  local backup="$case_dir/backup"
  local upload="$case_dir/upload.tar.gz"
  local lock="$case_dir/lock"
  local lock_owner="$lock/owner"
  local token='token-test'
  mkdir -p "$plugin" "$theme" "$staged_plugin/src/Core/Application/PaymentExecution" "$staged_theme" "$backup" "$lock"
  printf '%s\n' "<?php define( 'DZN_PLATFORM_BUILD_ID', 'main-newnewnewnew' );" > "$staged_plugin/delnavazan-platform.php"
  printf '%s\n' '/* new theme */' > "$staged_theme/style.css"
  printf '%s\n' 'old backup archive' > "$backup/application-files.tar.gz"
  printf '%s\n' 'upload' > "$upload"
  printf '%s\n' 'token-test' > "$lock_owner"
  if [[ "$plugin_live_state" == 'missing' ]]; then
    rm -rf "$plugin"
  else
    mkdir -p "$plugin"
  fi
  mkdir -p "$plugin_previous/src/Core/Application/PaymentExecution"
  printf '%s\n' "<?php define( 'DZN_PLATFORM_BUILD_ID', 'main-oldoldoldol' );" > "$plugin_previous/delnavazan-platform.php"
  if [[ "$supports" == 'yes' ]]; then
    printf '%s\n' "'intro_obligation'" > "$plugin_previous/src/Core/Application/PaymentExecution/PaymentExecutionRule.php"
  else
    printf '%s\n' "'obligation'" > "$plugin_previous/src/Core/Application/PaymentExecution/PaymentExecutionRule.php"
  fi
  if [[ "$theme_live_state" == 'missing' ]]; then
    rm -rf "$theme"
  else
    mkdir -p "$theme"
    printf '%s\n' '/* live theme */' > "$theme/style.css"
  fi
  mkdir -p "$theme_previous"
  printf '%s\n' '/* old theme */' > "$theme_previous/style.css"
  if [[ "$drop_staged_plugin" == 'yes' ]]; then rm -rf "$staged_plugin"; fi
  local out="$case_dir/out.txt"
  set +e
  (
    export wp_log="$case_dir/wp.log"
    export count_mode
    root="$root"; plugin="$plugin"; theme="$theme"; staged="$staged"; staged_plugin="$staged_plugin"; staged_theme="$staged_theme"
    plugin_previous="$plugin_previous"; theme_previous="$theme_previous"; backup="$backup"; upload="$upload"
    deployment_lock="$lock"; deployment_lock_owner="$lock_owner"; deployment_lock_token="$token"
    deployment_mutation_started=1; deployment_committed=0
    wp(){
      printf '%s\n' "$*" >> "$wp_log"
      if [[ "$*" == *payment_provider_objects* ]]; then
        case "$count_mode" in rows) printf '3';; fail|sentinel) printf 'read_failed';; invalid) printf 'bad';; zero) printf '0';; esac
      fi
      return 0
    }
    eval "$(cat "$trap_dir/functions.sh")"
    false
    on_exit
  ) > "$out" 2>&1
  local rc=$?
  set -e
  printf '%s\n' "$rc" > "$case_dir/rc"
}
# 7a. old release + rows + partial swap (plugin live missing): refuse, install staged new plugin, keep maintenance, lock released, upload/staging cleaned
run_deploy_trap_case 'rows' 'no' 'rows' 'missing' 'present'
[[ "$(cat "$trap_dir/rows/rc")" == 1 ]] || fail 'deploy on_exit refusal must preserve non-zero exit code'
out="$(cat "$trap_dir/rows/out.txt")"
case "$out" in *'previous release cannot read 3 intro_obligation provider mapping row(s); automatic application rollback refused; forward-fix required'*) : ;; *) fail "deploy on_exit refusal message missing: $out";; esac
case "$out" in *'staged new-release files completed in place'*) : ;; *) fail "deploy on_exit refusal did not report staged forward completion: $out";; esac
[[ -f "$trap_dir/rows/root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" && -f "$trap_dir/rows/root/wp-content/themes/delnavazan-theme/style.css" ]] || fail 'deploy on_exit refusal must leave complete live plugin/theme paths for forward-fix'
grep -Fq "main-newnewnewnew" "$trap_dir/rows/root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" || fail 'deploy on_exit refusal must install staged new plugin into missing live path'
[[ ! -e "$trap_dir/rows/lock" && ! -e "$trap_dir/rows/staged" && ! -e "$trap_dir/rows/upload.tar.gz" ]] || fail 'deploy on_exit refusal must release lock and clean staging/upload'
# 7b. old release + unreadable count + both live dirs missing: fail closed and complete both staged new dirs
run_deploy_trap_case 'fail' 'no' 'fail' 'missing' 'missing'
[[ "$(cat "$trap_dir/fail/rc")" == 1 ]] || fail 'deploy on_exit fail-closed refusal must preserve non-zero exit code'
out="$(cat "$trap_dir/fail/out.txt")"
case "$out" in *'previous release cannot read unknown intro_obligation provider mapping row(s)'*) : ;; *) fail "deploy on_exit fail-closed message missing: $out";; esac
[[ -f "$trap_dir/fail/root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" && -f "$trap_dir/fail/root/wp-content/themes/delnavazan-theme/style.css" ]] || fail 'deploy on_exit fail-closed refusal must install both staged new plugin/theme paths'
[[ ! -e "$trap_dir/fail/lock" && ! -e "$trap_dir/fail/staged" && ! -e "$trap_dir/fail/upload.tar.gz" ]] || fail 'deploy on_exit fail-closed refusal must release lock and clean staging/upload'
# 7c. old release + zero rows: restore previous files normally
run_deploy_trap_case 'zero' 'no' 'zero' 'missing' 'present'
[[ "$(cat "$trap_dir/zero/rc")" == 1 ]] || fail 'deploy on_exit supported rollback must preserve non-zero exit code'
grep -Fq 'Application files restored after failed deployment' "$trap_dir/zero/out.txt" || fail 'deploy on_exit compatible zero-count path must restore previous files'
grep -Fq 'main-oldoldoldol' "$trap_dir/zero/root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" || fail 'deploy on_exit zero-count path did not restore previous plugin'
grep -Fq '/* old theme */' "$trap_dir/zero/root/wp-content/themes/delnavazan-theme/style.css" || fail 'deploy on_exit zero-count path did not restore previous theme'
[[ ! -e "$trap_dir/zero/lock" && ! -e "$trap_dir/zero/staged" && ! -e "$trap_dir/zero/upload.tar.gz" ]] || fail 'deploy on_exit zero-count path must release lock and clean staging/upload'
# 7d. previous release supports intro_obligation (regardless of rows): restore previous files without querying count
run_deploy_trap_case 'supported' 'yes' 'rows' 'missing' 'present'
[[ "$(cat "$trap_dir/supported/rc")" == 1 ]] || fail 'deploy on_exit supported previous release must preserve non-zero exit code'
grep -Fq 'Application files restored after failed deployment' "$trap_dir/supported/out.txt" || fail 'deploy on_exit compatible previous release must restore previous files'
grep -Fq 'main-oldoldoldol' "$trap_dir/supported/root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" || fail 'deploy on_exit supported previous release did not restore previous plugin'
if [[ -f "$trap_dir/supported/wp.log" ]] && grep -Fq 'payment_provider_objects' "$trap_dir/supported/wp.log"; then fail 'deploy on_exit compatible previous release must not query intro mapping count'; fi
[[ ! -e "$trap_dir/supported/lock" && ! -e "$trap_dir/supported/staged" && ! -e "$trap_dir/supported/upload.tar.gz" ]] || fail 'deploy on_exit supported previous release must release lock and clean staging/upload'
# 7e. refusal with live plugin missing and staged plugin unavailable: fail honest, preserve staged/upload recovery sources
run_deploy_trap_case 'forward-fail' 'no' 'rows' 'missing' 'present' 'yes'
[[ "$(cat "$trap_dir/forward-fail/rc")" == 1 ]] || fail 'deploy on_exit forward-failure path must preserve non-zero exit code'
out="$(cat "$trap_dir/forward-fail/out.txt")"
case "$out" in *'staged new-release files could not be completed in place; staged new-release files and upload preserved for manual recovery'*) : ;; *) fail "deploy on_exit forward-failure message missing: $out";; esac
case "$out" in *'Recovery sources preserved for manual forward-fix'*) : ;; *) fail "deploy on_exit forward-failure did not report preserved recovery sources: $out";; esac
[[ -d "$trap_dir/forward-fail/staged" && -f "$trap_dir/forward-fail/upload.tar.gz" ]] || fail 'deploy on_exit forward-failure must preserve staged/upload recovery sources'
[[ ! -e "$trap_dir/forward-fail/lock" ]] || fail 'deploy on_exit forward-failure must release lock'
rm -rf "$race_dir"; trap - EXIT

# Workflow wires the guarded rollback only after a confirmed smoke failure and
# preserves readable deployment/rollback records; failure creates a notification.
need "$workflow" 'environment: production'
need "$workflow" 'refs/heads/main'
need "$workflow" 'issues: write'
need "$workflow" 'deployment/production-deploy.sh "$TARGET" "$COMMIT_SHA"'
need "$workflow" 'production-rollback-decision.sh'
need "$workflow" 'production-auto-rollback.sh'
need "$workflow" 'Attempt guarded automatic application rollback'
need "$workflow" 'Notify maintainers of deployment failure'
need "$workflow" 'gh issue create'
need "$workflow" 'production-release-'
need "$workflow" 'auto-rollback.json'
need "$workflow" 'DZN_RELEASE_ARTIFACT_DIR'
need "$workflow" 'production-smoke-decision.sh'
need "$workflow" 'deployment_script_failed_or_no_record'
need "$workflow" 'if: always() && needs.verify.outputs.maintenance == '\''yes'\'''
need "$workflow" '--skip-plugins --skip-themes'
need "$workflow" 'production-auto-rollback.log'
need "$workflow" 'rollback_script_failed_or_invalid_record'
# Split deploy workflow: verification/recovery stay separate from transport, with
# exact-revision jobs, unconditional artifact handoff and fail-closed decisions.
need "$workflow" 'needs: source-gate'
need "$workflow" 'needs: deploy'
need "$workflow" 'needs: [deploy, verify]'
need "$workflow" 'needs: [source-gate, deploy, verify, recover]'
need "$workflow" 'needs.verify.outputs.maintenance'
need "$workflow" "needs.verify.result != 'success'"
need "$workflow" "needs.verify.outputs.decision_outcome != 'success'"
need "$workflow" "if: always() && needs.verify.outputs.maintenance != 'yes'"
need "$workflow" "if: always() && (needs.verify.outputs.maintenance == 'yes' || needs.verify.result != 'success' || needs.verify.outputs.decision_outcome != 'success')"
need "$workflow" "steps.validate.outcome == 'success' && steps.configure_ssh.outcome == 'success' && steps.download_record.outcome == 'success'"
need "$workflow" 'id: download_record'
need "$workflow" 'DEPLOY_RECORD_DIGEST'
need "$workflow" 'backup_record="$(find deploy-stage'
need "$workflow" 'bash deployment/qa/production-auto-rollback.sh "$COMMIT_SHA" "$BACKUP_PATH"'
if grep -Fq 'BACKUP_PATH: ${{' "$workflow"; then
  echo 'FAIL rollback must derive the backup path from the verified deploy-stage artifact, not a secret-derived job output' >&2
  exit 1
fi
need "$workflow" 'production-deploy-stage-'
need "$workflow" 'production-verify-stage-'
need "$workflow" 'production-rollback-stage-'
need "$workflow" 'production-deployment-${{ inputs.commit_sha }}'
need "$workflow" 'handoff_status'
need "$workflow" 'release_ok'
[[ "$(grep -Fc "if: always() && needs.verify.outputs.maintenance == 'yes'" "$workflow")" -ge 2 ]] || fail 'maintenance activation and guarded rollback must both run with always() after the verified maintenance decision'
# Deployment record artifact must upload unconditionally even when deploy
# failed before emitting a record, so failure diagnostics are never lost.
if grep -Fq "hashFiles('production-deployment.json')" "$workflow"; then
  echo 'FAIL deployment record artifact must not be conditionally skipped on failure' >&2
  exit 1
fi
# No direct database restore or migration command in the deploy workflow.
for forbidden in 'db import' 'restore-point.sh' 'DROP DATABASE'; do
  forbid "$workflow" "$forbidden"
done
echo 'PASS production reload/rollback reliability contract'
