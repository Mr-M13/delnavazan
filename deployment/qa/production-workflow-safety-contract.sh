#!/usr/bin/env bash
# Offline source contract for ORP-DEP-001 production mutation safety controls.
set -Eeuo pipefail
root="$(cd "$(dirname "$BASH_SOURCE")/../.." && pwd)"
guard="$root/deployment/qa/production-mutation-guard.sh"
doc="$root/docs/engineering/orp/20-PRODUCTION-WORKFLOW-SAFETY-CONTROLS.md"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
need(){ grep -Fq -- "$2" "$1" || fail "$(basename "$1") missing: $2"; }

for file in "$guard" "$doc" \
  "$root/deployment/qa/production-calendar-job-recovery.sh" \
  "$root/deployment/qa/production-calendar-projection-dispatch.sh" \
  "$root/deployment/qa/provision-production-legal-pages.sh" \
  "$root/deployment/qa/provision-production-projection-worker.sh" \
  "$root/deployment/qa/provision-production-reschedule-actors.sh" \
  "$root/deployment/qa/sms-provider-error-114-recovery.sh" \
  "$root/.github/workflows/recover-production-calendar-job.yml" \
  "$root/.github/workflows/dispatch-production-calendar-projections.yml" \
  "$root/.github/workflows/provision-production-legal-pages.yml" \
  "$root/.github/workflows/provision-production-projection-worker.yml" \
  "$root/.github/workflows/provision-production-reschedule-actors.yml" \
  "$root/.github/workflows/publish-articles.yml" \
  "$root/.github/workflows/deactivate-production-maintenance.yml" \
  "$root/.github/workflows/recover-sms-provider-error-114.yml"; do
  [[ -f "$file" ]] || fail "missing $file"
done

bash -n "$guard"
need "$guard" 'production-mutation-guard.sh is a sourced helper'
need "$guard" "readonly DZN_MUTATION_ATTESTATION_SHA256='b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102'"
need "$guard" 'dzn_mutation_string_define()'
need "$guard" 'dzn_mutation_verify_build()'
need "$guard" 'DZN_PLATFORM_BUILD_ID'
need "$guard" 'DZN_PLATFORM_SCHEMA_VERSION'
need "$guard" 'main-${sha:0:12}'
need "$guard" '--skip-plugins --skip-themes eval'
need "$guard" 'refusing to trigger migration'
if grep -Fq 'wp --path="$root" eval' "$guard"; then fail 'mutation guard must not load plugins/themes to read build identity'; fi
need "$guard" 'dzn_mutation_verify_attestation()'
need "$guard" 'sha256sum'
need "$guard" 'dzn_mutation_export_database()'
need "$guard" 'MYSQL_PWD='
need "$guard" 'gzip -t'
need "$guard" '65536'
need "$guard" 'chmod 600'

for script in \
  "$root/deployment/qa/production-calendar-job-recovery.sh" \
  "$root/deployment/qa/production-calendar-projection-dispatch.sh" \
  "$root/deployment/qa/provision-production-legal-pages.sh" \
  "$root/deployment/qa/provision-production-projection-worker.sh" \
  "$root/deployment/qa/provision-production-reschedule-actors.sh" \
  "$root/deployment/qa/sms-provider-error-114-recovery.sh"; do
  bash -n "$script" || fail "shell syntax failed: $script"
  need "$script" 'DZN_MUTATION_ATTESTATION:?'
  need "$script" 'production-mutation-guard.sh'
  need "$script" 'dzn_mutation_verify_build "$root" "$sha"'
  need "$script" 'dzn_mutation_verify_attestation "$attestation"'
  need "$script" 'dzn_mutation_export_database "$root"'
done

for workflow in \
  "$root/.github/workflows/recover-production-calendar-job.yml" \
  "$root/.github/workflows/dispatch-production-calendar-projections.yml" \
  "$root/.github/workflows/provision-production-legal-pages.yml" \
  "$root/.github/workflows/provision-production-projection-worker.yml" \
  "$root/.github/workflows/provision-production-reschedule-actors.yml" \
  "$root/.github/workflows/recover-sms-provider-error-114.yml"; do
  need "$workflow" 'environment: production'
  need "$workflow" 'DZN_MUTATION_ATTESTATION: ${{ secrets.PURGE_ATTESTATION_TOKEN }}'
done

publish="$root/.github/workflows/publish-articles.yml"
need "$publish" 'environment: production'
need "$publish" 'DZN_MUTATION_ATTESTATION: ${{ secrets.PURGE_ATTESTATION_TOKEN }}'
need "$publish" 'deployment/qa/production-mutation-guard.sh'
need "$publish" 'dzn_mutation_verify_build "$root" "$sha"'
need "$publish" 'dzn_mutation_verify_attestation "$attestation"'
need "$publish" 'if [[ "$mode" == '\''publish'\'' ]]; then'
need "$publish" 'dzn_mutation_export_database "$root" "$HOME/backups/publish-articles"'
need "$publish" 'MUTATION_BACKUP skipped dry_run'

maintenance="$root/.github/workflows/deactivate-production-maintenance.yml"
need "$maintenance" 'environment: production'
need "$maintenance" 'workflow_dispatch'
need "$maintenance" 'refs/heads/main'
need "$maintenance" 'DEACTIVATE_MAINTENANCE'
need "$maintenance" 'group: delnavazan-production-deploy'
need "$doc" 'deactivate-production-maintenance.yml'
need "$doc" 'Documented emergency exception'
need "$doc" 'ORP-DEP-001` remains **OPEN**'

need "$doc" 'recover-production-calendar-job.yml'
need "$doc" 'dispatch-production-calendar-projections.yml'
need "$doc" 'provision-production-legal-pages.yml'
need "$doc" 'provision-production-projection-worker.yml'
need "$doc" 'provision-production-reschedule-actors.yml'
need "$doc" 'publish-articles.yml'
for retired in \
  "$root/.github/workflows/provision-production-replacement-actor.yml" \
  "$root/deployment/qa/provision-production-replacement-actor.sh" \
  "$root/deployment/qa/provision-production-replacement-actor.php" \
  "$root/deployment/qa/provision-production-replacement-actor-contract.sh"; do
  [[ ! -e "$retired" ]] || fail "retired replacement-actor provisioning entry point remains: $retired"
done
need "$doc" 'recover-sms-provider-error-114.yml'
need "$doc" 'live GitHub environment/ruleset protection'
echo 'production workflow safety contract: PASS'
