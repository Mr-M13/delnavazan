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
  mkdir -m 700 "$deployment_lock"; printf '%s\n' 'token-a' > "$deployment_lock_owner"
  release_deployment_lock
  [[ ! -e "$deployment_lock" ]] || exit 11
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
  mkdir -m 700 "$lock"; printf '%s\n' 'token-r' > "$lock_owner"
  release_lock
  [[ ! -e "$lock" ]] || exit 14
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
need "$workflow" 'if: always() && steps.decision.outputs.maintenance == '\''yes'\'''
need "$workflow" '--skip-plugins --skip-themes'
need "$workflow" 'production-auto-rollback.log'
need "$workflow" 'rollback_script_failed_or_invalid_record'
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
