#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
deploy="$ROOT/deployment/production-deploy.sh"
workflow="$ROOT/.github/workflows/deploy-production.yml"
install_workflow="$ROOT/.github/workflows/install-production-host-tooling.yml"
risk_classifier="$ROOT/deployment/qa/deployment-risk-classifier.sh"
risk_classifier_unit="$ROOT/deployment/qa/deployment-risk-classifier-unit.sh"
validated_gate="$ROOT/deployment/qa/validated-commit-gate.sh"
smoke="$ROOT/deployment/qa/production-smoke.sh"
smoke_lib="$ROOT/deployment/qa/production-smoke-lib.sh"
smoke_decision="$ROOT/deployment/qa/production-smoke-decision.sh"
smoke_decision_unit="$ROOT/deployment/qa/production-smoke-decision-unit.sh"
smoke_retry_unit="$ROOT/deployment/qa/production-smoke-retry-unit.sh"
static_diagnostic="$ROOT/deployment/qa/production-static-serving-diagnostic.sh"
static_diagnostic_contract="$ROOT/deployment/qa/production-static-serving-diagnostic-contract.sh"
theme_assets="$ROOT/theme/assets/css"
theme_enqueue="$ROOT/theme/inc/assets.php"
booking_enqueue="$ROOT/theme/inc/booking.php"
need(){ grep -Fq -- "$2" "$1" || { echo "FAIL $1 missing required production boundary: $2" >&2; exit 1; }; }
need "$deploy" '[[ $1 == production ]]'
need "$deploy" "domains/delnavazan.com/public_html"
need "$deploy" 'git fetch --no-tags origin main'
need "$deploy" '[[ "$2" == "$main_sha" ]]'
need "$deploy" 'PLATFORM_PATHS=('
need "$deploy" 'platform/assets'
need "$deploy" 'THEME_PATHS=('
need "$deploy" 'FORBIDDEN_PACKAGE_PATHS=('
need "$deploy" 'git archive "$2" "${PLATFORM_PATHS[@]}"'
need "$deploy" 'git archive "$2" "${THEME_PATHS[@]}"'
need "$deploy" 'Platform package contains forbidden path'
need "$deploy" 'Production package contains forbidden development artifact'
need "$deploy" 'staged package contains forbidden path'
need "$deploy" 'theme package is missing required assets/css/$asset'
need "$deploy" 'expected_theme_css_sha'
need "$deploy" 'expected_booking_css_sha'
need "$deploy" 'installed_theme_css_sha'
need "$deploy" 'installed_booking_css_sha'
need "$deploy" 'assets/js/$asset'
need "$deploy" 'expected_navigation_js_sha'
need "$deploy" 'expected_booking_js_sha'
need "$deploy" 'installed_navigation_js_sha'
need "$deploy" 'installed_booking_js_sha'
need "$deploy" 'sha256sum'
need "$deploy" "php -l >/dev/null"
need "$deploy" 'staged_plugin="$staged/wp-content/plugins/delnavazan-platform"'
need "$deploy" 'atomic installation'
need "$deploy" 'trap on_exit EXIT'
need "$deploy" 'deployment_mutation_started=1'
need "$deploy" 'mv "$plugin" "$plugin_previous"'
need "$deploy" 'mv "$staged_plugin" "$plugin"'
need "$deploy" 'chmod 755 "$root/wp-content" "$root/wp-content/plugins" "$root/wp-content/themes" "$plugin" "$theme"'
need "$deploy" 'find "$plugin" "$theme" -type d -exec chmod 755 {} +'
need "$deploy" 'find "$plugin" "$theme" -type f -exec chmod 644 {} +'
need "$deploy" 'public application directory is not web-traversable'
if grep -Fq 'tar -xzf "$upload" -C "$root"' "$deploy"; then
  echo 'FAIL production deploy must not extract an uploaded package directly into the live tree' >&2
  exit 1
fi
committed_line="$(grep -nF 'deployment_committed=1' "$deploy" | tail -1 | cut -d: -f1)"
cleanup_line="$(grep -nF 'rm -rf "$plugin_previous" "$theme_previous"' "$deploy" | tail -1 | cut -d: -f1)"
[[ -n "$committed_line" && -n "$cleanup_line" && "$cleanup_line" -gt "$committed_line" ]] || { echo 'FAIL production deploy must retain previous app directories until post-deploy verification commits' >&2; exit 1; }
need "$deploy" 'db export'
need "$deploy" 'Migrator::maybe_upgrade()'
need "$deploy" 'main-${2:0:12}'
need "$deploy" 'production URL/indexability preflight failed'
need "$workflow" 'environment: production'
need "$workflow" 'refs/heads/main'
need "$workflow" 'actions: read'
need "$workflow" 'validated-commit-gate.sh'
need "$workflow" 'Verify previously validated commit'
need "$workflow" 'deployment/production-deploy.sh "$TARGET" "$COMMIT_SHA"'
need "$workflow" 'DZN_CUTOVER_OFFSITE_BACKUP:'
need "$deploy" 'dzn-upload-cutover-backup.sh'
need "$deploy" '[[ -x "$cutover_uploader" ]]'
need "$deploy" "DZN_CUTOVER_BACKUP_REMOTE='rclone-crypt:delnavazan-rollback-points/cutover'"
need "$deploy" 'encrypted pre-deployment cutover backup upload failed; no production change was made'
need "$deploy" 'bash "$cutover_uploader" "$backup" ||'
need "$ROOT/docs/BACKUP-ROLLBACK-RUNBOOK.md" 'status=degraded mode=report'
need "$ROOT/docs/BACKUP-ROLLBACK-RUNBOOK.md" 'deploy may proceed'
need "$install_workflow" 'deployment/qa/upload-cutover-backup.sh:dzn-upload-cutover-backup.sh'
cutover_line="$(grep -nF 'bash "$cutover_uploader" "$backup"' "$deploy" | head -1 | cut -d: -f1)"
mutation_line="$(grep -nF 'deployment_mutation_started=1' "$deploy" | tail -1 | cut -d: -f1)"
[[ -n "$cutover_line" && -n "$mutation_line" && "$cutover_line" -lt "$mutation_line" ]] || { echo 'FAIL encrypted cutover backup upload must complete before production mutation starts' >&2; exit 1; }
need "$workflow" 'deployment/qa/production-smoke.sh https://delnavazan.com'
need "$workflow" 'PRODUCTION_KNOWN_HOSTS'
need "$workflow" 'runs-on: ubuntu-slim'
need "$workflow" 'needs: source-gate'
need "$workflow" 'needs: deploy'
need "$workflow" 'needs: [deploy, verify]'
need "$workflow" 'needs: [source-gate, deploy, verify, recover]'
need "$workflow" 'production-deploy-stage-'
need "$workflow" 'production-verify-stage-'
need "$workflow" 'production-rollback-stage-'
need "$workflow" 'production-deployment-${{ inputs.commit_sha }}'
need "$workflow" 'handoff_status'
need "$workflow" 'stage_upload_outcome'
need "$workflow" 'release_upload_outcome'
need "$workflow" 'verify_upload_outcome'
need "$workflow" 'backup_path_sha256'
need "$workflow" 'EXPECTED_BACKUP_SHA256'
need "$workflow" 'hashlib.sha256'
if grep -Fq 'steps.deploy.outputs.backup }}' "$workflow"; then
  echo 'FAIL workflow must not export the secret-derived backup path as a job output' >&2
  exit 1
fi
need "$workflow" 'id: upload_deploy_stage'
need "$workflow" 'id: upload_release_package'
need "$workflow" 'id: upload_verify_stage'
need "$workflow" 'id: upload_final_record'
need "$workflow" 'id: verify_record'
need "$workflow" 'Verify assembled machine-readable deployment record'
need "$workflow" 'needs.verify.result != '\''success'\'''
need "$workflow" "if: always() && needs.verify.outputs.maintenance != 'yes'"
need "$workflow" 'if: always()'
[[ "$(grep -Fc "if: always() && steps.outcome.outputs.release_ok != 'true'" "$workflow")" -ge 2 ]] || { echo 'FAIL finalize notification and fail-release must both use always() and release_ok' >&2; exit 1; }
need "$smoke" 'https://delnavazan.com'
need "$smoke" '/enrol/'
need "$smoke" 'check_legal'
need "$smoke" '/privacy-policy/'
need "$smoke" '/terms-and-conditions/'
need "$smoke" '/cancellation-and-refunds/'
need "$smoke" '/recording-and-ai-policy/'
need "$smoke" '/cookie-policy/'
need "$smoke" 'booking-options'
need "$smoke" 'ENROL_BODY="$(mktemp)"'
need "$smoke" 'cp "$SMOKE_BODY" "$ENROL_BODY"'
need "$smoke" '"$ENROL_BODY"'
need "$smoke" 'smoke_cleanup_all'
need "$smoke" 'check_css_asset theme'
need "$smoke" 'check_css_asset booking'
need "$smoke" 'text/css'
need "$smoke" "check_theme_asset '/wp-content/themes/delnavazan-theme/style.css'"
need "$smoke" "check_theme_asset '/wp-content/themes/delnavazan-theme/assets/js/navigation.js'"
need "$smoke" "check_theme_asset '/wp-content/themes/delnavazan-theme/assets/js/booking.js'"
need "$smoke" 'noindex'
need "$smoke" 'check_forbidden'
need "$smoke" '/tests/synthetic-dataset.php'
need "$smoke" '/docs/CHANGELOG.md'
need "$smoke" '/runtime/.env.example'
need "$smoke" '/README.md'
need "$smoke" '/integration-conflict-resolution-manifest.md'
need "$smoke" '/booking/?instrument=setar'
need "$smoke" 'expected 302 to /enrol/?instrument=setar'
need "$smoke" 'production-smoke-lib.sh'
need "$smoke" 'SMOKE_MAX_ATTEMPTS'
need "$smoke" 'SMOKE_RETRY_DELAYS_STRING'
need "$smoke" '--confirm'
need "$smoke_lib" 'cf-mitigated'
need "$smoke_lib" 'transient_cloudflare_'
need "$smoke_lib" 'permanent_http_403'
need "$smoke_lib" 'transient_curl_'
need "$smoke_decision" 'confirmation'
need "$workflow" 'id: smoke'
need "$workflow" 'continue-on-error: true'
need "$workflow" 'id: confirmation'
need "$workflow" 'production-smoke-decision.sh'
need "$workflow" 'Activate maintenance after confirmed failure'
need "$workflow" 'Fail closed when the smoke decision is unavailable'
if grep -Fq "if: failure() && steps.smoke.outcome == 'failure'" "$workflow"; then
  echo 'FAIL production workflow must confirm a smoke failure before enabling maintenance' >&2
  exit 1
fi
if grep -Fq 'expected 301 to /enrol/' "$smoke"; then
  echo 'FAIL production smoke still expects the retired permanent booking redirect' >&2
  exit 1
fi
for asset in theme.css booking.css; do
  [[ -s "$theme_assets/$asset" ]] || { echo "FAIL required theme CSS source missing: theme/assets/css/$asset" >&2; exit 1; }
done
for asset in navigation.js booking.js; do
  [[ -s "$ROOT/theme/assets/js/$asset" ]] || { echo "FAIL required theme JavaScript source missing: theme/assets/js/$asset" >&2; exit 1; }
done
need "$theme_enqueue" "get_theme_file_uri( 'assets/css/theme.css' )"
need "$booking_enqueue" "get_theme_file_uri( 'assets/css/booking.css' )"
bash -n "$static_diagnostic"
bash "$static_diagnostic_contract"
bash -n "$smoke_lib" "$smoke_decision" "$smoke_retry_unit" "$smoke_decision_unit"
bash -n "$risk_classifier" "$risk_classifier_unit" "$validated_gate"
bash "$smoke_retry_unit"
bash "$smoke_decision_unit"
if grep -Fq 'staging.delnavazan.com' "$deploy" "$workflow" "$smoke"; then
  echo 'FAIL staging host referenced in production deployment tooling' >&2
  exit 1
fi
if grep -Fq '162.255.118.68' "$deploy" "$workflow" "$smoke"; then
  echo 'FAIL retired origin referenced in production deployment tooling' >&2
  exit 1
fi
echo 'PASS production deployment source contract'

grep -Fq 'wp --path="$root" --skip-plugins --skip-themes maintenance-mode activate' "$deploy" || fail 'maintenance activation must survive an incompatible rolled-back plugin by skipping application code'
