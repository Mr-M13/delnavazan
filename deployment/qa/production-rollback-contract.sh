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
