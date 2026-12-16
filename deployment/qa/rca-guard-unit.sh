#!/usr/bin/env bash
# Static contract for the RCA safeguard workflows. It proves that the trusted
# default-branch classifier is used, PR authors cannot supply an override, and
# the five required checks keep their full RCA-3 path.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
gate="$ROOT/.github/workflows/pr-runtime-gate.yml"
auto_merge="$ROOT/.github/workflows/rca-auto-merge.yml"
guard="$ROOT/.github/workflows/rca-guard.yml"
auto_deploy="$ROOT/.github/workflows/rca-auto-deploy.yml"
verify="$ROOT/deployment/qa/rca-auto-deploy-verify.sh"
regression="$ROOT/.github/workflows/scheduled-regression.yml"
need() { grep -Fq -- "$2" "$1" || { echo "FAIL $1 missing: $2" >&2; exit 1; }; }
for f in "$gate" "$auto_merge" "$auto_deploy" "$verify" "$regression" "$guard" "$ROOT/deployment/qa/rca-classifier.sh" "$ROOT/deployment/qa/rca-fast-checks.sh"; do
  [[ -f "$f" ]] || { echo "FAIL missing $f" >&2; exit 1; }
done

need "$gate" 'workflow_call:'
need "$gate" 'full_regression:'
need "$gate" 'base_sha:'
need "$gate" 'DISPATCH_BASE_SHA'
need "$gate" 'git rev-list --first-parent "$head"'
need "$gate" 'base_out=""'
need "$gate" 'echo "base=$base_out" >> "$GITHUB_OUTPUT"'
need "$gate" 'grep -Fqx "$base"'
need "$gate" 'refs/heads/main'
need "$gate" 'trusted-rca-classifier.sh'
need "$gate" 'git cat-file -e "$BASE_SHA:deployment/qa/rca-classifier.sh"'
need "$gate" 'RCA_CLASSIFIER_UNAVAILABLE'
need "$gate" "if: needs.risk-classification.outputs.rca != '3'"
need "$gate" "if: needs.risk-classification.outputs.rca == '3'"
need "$gate" 'rca-fast-checks.sh'
# Five required context names must still exist verbatim.
for name in 'PHP source contracts' 'Stripe runtime E2E' 'Post-intro runtime lifecycle' 'OAuth scope MariaDB regression' 'Booking stress runtime and fairness'; do
  need "$gate" "name: $name"
done
# No agent/PR-controlled override input may exist in the PR gate.
if grep -Eiq 'inputs\.(risk|rca|force_rca|override)' "$gate"; then
  echo 'FAIL PR gate must not expose an override input' >&2; exit 1
fi
# Required jobs must not be skipped by job-level if; their lightweight path is
# an explicit step so required checks always complete successfully on RCA-2.
for job in source-contracts stripe-runtime-e2e post-intro-runtime oauth-scope-database-regression booking-stress-runtime; do
  if awk -v j="  $job:" '$0==j{found=1;next} found && /^  [a-zA-Z0-9_-]+:/{exit} found && /^    if:/{print; exit}' "$gate" | grep -q .; then
    echo "FAIL required job $job must not be skipped at job level" >&2; exit 1
  fi
done

need "$auto_merge" "workflow_run:"
need "$guard" 'pull_request_target:'
need "$guard" 'ref: ${{ github.event.pull_request.base.sha }}'
need "$auto_merge" 'head_repository.full_name == github.repository'
need "$auto_merge" 'RCA=RCA-2'
need "$auto_merge" 'gh pr merge'
need "$auto_merge" 'scheduled-regression.yml'
need "$auto_merge" 'required_status_checks'
need "$auto_deploy" 'workflow_run:'
need "$auto_deploy" 'head_branch == '"'"'main'"'"''
need "$auto_deploy" "event == 'workflow_dispatch'"
need "$verify" 'git rev-list --first-parent "$SHA"'
need "$verify" 'deployed_sha='
need "$verify" 'bash deployment/qa/rca-classifier.sh "$deployed_sha" "$SHA"'
need "$auto_merge" 'bash deployment/qa/rca-auto-deploy-verify.sh'
need "$auto_deploy" 'bash deployment/qa/rca-auto-deploy-verify.sh'
need "$verify" 'validated-commit-gate.sh'
need "$verify" 'RCA=RCA-2'
need "$verify" 'deploy-production.yml'
need "$verify" 'in_progress'
need "$verify" 'queued'
need "$regression" 'schedule:'
need "$regression" 'full_regression: true'
need "$regression" 'scheduled-regression-report'
need "$regression" 'gh issue create'
echo 'PASS RCA safeguard workflow contract'
