#!/usr/bin/env bash
# Contract for scheduled comprehensive regression, trusted auto-merge, trusted
# auto-deploy, and the independent pull_request_target guard workflow.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
regression="$ROOT/.github/workflows/scheduled-regression.yml"
auto_merge="$ROOT/.github/workflows/rca-auto-merge.yml"
auto_deploy="$ROOT/.github/workflows/rca-auto-deploy.yml"
guard="$ROOT/.github/workflows/rca-guard.yml"
gate="$ROOT/.github/workflows/pr-runtime-gate.yml"
fail(){ echo "FAIL $1" >&2; exit 1; }
need(){ grep -Fq -- "$2" "$1" || fail "$(basename "$1") missing: $2"; }
for f in "$regression" "$auto_merge" "$auto_deploy" "$guard" "$gate"; do [[ -f "$f" ]] || fail "missing $f"; done

# Scheduled comprehensive regression: low-activity weekly cron, full RCA-3
# mode, durable report artifact, last-successful record, failure issue.
need "$regression" 'schedule:'
need "$regression" "cron: '0 3 * * 1'"
need "$regression" 'workflow_dispatch:'
need "$regression" 'full_regression: true'
need "$regression" 'uses: ./.github/workflows/pr-runtime-gate.yml'
need "$regression" 'issues: write'
need "$regression" 'scheduled-regression-report'
need "$regression" 'gh issue create'
need "$regression" 'gh issue close'
need "$regression" 'RCA_LAST_SUCCESSFUL_REGRESSION'
need "$regression" 'if: needs.comprehensive.result != '\''success'\'''
need "$regression" 'if: needs.comprehensive.result == '\''success'\'''
need "$regression" 'if: always()'
# Full regression must force RCA-3 in the reusable gate, never accept a
# caller-controlled risk downgrade.
need "$gate" 'full_regression:'
need "$gate" 'inputs.full_regression || false'
need "$gate" 'base_sha:'
need "$gate" 'DISPATCH_BASE_SHA'
need "$gate" 'refs/heads/main'
need "$gate" 'git rev-list --first-parent "$head"'
need "$gate" 'base_out=""'
need "$gate" 'echo "base=$base_out" >> "$GITHUB_OUTPUT"'
if grep -Fq 'echo "base=$base" >> "$GITHUB_OUTPUT"' "$gate"; then fail 'gate must not echo unvalidated base_sha into GITHUB_OUTPUT'; fi
need "$gate" 'grep -Fqx "$base"'
need "$gate" 'Scheduled comprehensive regression forces full RCA-3 coverage'
need "$gate" "needs.risk-classification.outputs.rca == '3'"
need "$gate" "needs.risk-classification.outputs.rca != '3'"
need "$regression" 'main-only'
need "$regression" 'refs/heads/main'
need "$regression" 'actions: write'
need "$regression" "if: always() && needs.main-only.result == 'success'"

# Trusted auto-merge: workflow_run on default branch, never checks out PR code,
# reclassifies with default-branch classifier, verifies exact-head required
# checks, blocks on unresolved scheduled regression, merges through normal
# GitHub merge for exact head SHA (never bypasses protections), then dispatches
# canonical post-merge PR runtime gate on main with verified pre-merge base.
need "$auto_merge" 'workflow_run:'
need "$auto_merge" "workflows: [\"PR runtime gate\"]"
need "$auto_merge" "github.event.workflow_run.event == 'pull_request'"
need "$auto_merge" 'head_repository.full_name == github.repository'
need "$auto_merge" 'bash deployment/qa/rca-classifier.sh'
need "$auto_merge" 'required_status_checks'
need "$auto_merge" "'PHP source contracts'"
need "$auto_merge" "'Stripe runtime E2E'"
need "$auto_merge" "'Post-intro runtime lifecycle'"
need "$auto_merge" "'OAuth scope MariaDB regression'"
need "$auto_merge" "'Booking stress runtime and fairness'"
need "$auto_merge" "'RCA trusted guard'"
need "$auto_merge" 'scheduled-regression.yml/runs?branch=main&status=completed'
need "$auto_merge" 'repos/$REPO/actions/runs/$RUN_ID'
need "$auto_merge" '.path == ".github/workflows/pr-runtime-gate.yml"'
need "$auto_merge" '(.app.id // 0)'
need "$auto_merge" '15368'
need "$auto_merge" 'git merge-base "$base_sha" "$head_sha"'
need "$auto_merge" "grep -c '^RCA='"
need "$auto_merge" 'blocking fast-track merge'
need "$auto_merge" 'gh pr merge'
need "$auto_merge" '--merge --match-head-commit'
need "$auto_merge" 'actions: write'
need "$auto_merge" 'gh workflow run pr-runtime-gate.yml'
need "$auto_merge" 'base_sha="$BASE_SHA"'
need "$auto_merge" 'git rev-list --first-parent "$merged_sha"'
need "$auto_merge" 'post-merge validation cannot be bound to the merged commit. Fail closed'
need "$auto_merge" 'gh workflow run pr-runtime-gate.yml'
need "$auto_merge" 'RCA=RCA-2'
if grep -Fq -- '--admin' "$auto_merge"; then fail 'auto-merge must never use administrator bypass'; fi
if grep -Fq -- '--auto' "$auto_merge"; then fail 'auto-merge performs the normal merge directly and dispatches post-merge validation'; fi
if grep -Fq 'awk -F' "$auto_merge"; then fail 'auto-merge must not accept spoofed check app ids via awk fallback'; fi
if grep -Fq 'tail -n1' "$auto_merge"; then fail 'auto-merge must require exactly one RCA= line'; fi
if grep -Eq 'scheduled-regression\.yml/runs[^"`]*\|\| true' "$auto_merge"; then fail 'auto-merge must fail closed on scheduled regression API errors'; fi
if grep -Eiq 'git (checkout|merge|reset) .*pull|bash .*platform/runtime|bash .*pr-' "$auto_merge"; then
  fail 'auto-merge must not execute PR code'
fi

# Trusted auto-deploy: only merged RCA-2 main commits, validated gate, no
# second queued/running deploy, canonical workflow_dispatch only.
need "$auto_deploy" 'workflow_run:'
need "$auto_deploy" "github.event.workflow_run.event == 'push'"
need "$auto_deploy" "github.event.workflow_run.event == 'workflow_dispatch'"
need "$auto_deploy" "head_branch == 'main'"
need "$auto_deploy" 'bash deployment/qa/rca-classifier.sh'
need "$auto_deploy" 'git rev-list --first-parent "$SHA"'
need "$auto_deploy" 'grep -Fqx "$artifact_base"'
need "$auto_deploy" 'validated-commit-gate.sh'
need "$auto_deploy" 'RCA=RCA-2'
need "$auto_deploy" 'in_progress'
need "$auto_deploy" 'queued'
need "$auto_deploy" 'gh workflow run deploy-production.yml'
need "$auto_deploy" 'gh api "repos/$REPO/actions/workflows/deploy-production.yml/runs'
need "$auto_deploy" 'actions: write'
need "$auto_deploy" 'gh run download'
need "$auto_deploy" 'rca-classification-${RUN_ID}-${RUN_ATTEMPT}'
need "$auto_deploy" 'rca-classification.json'
need "$auto_deploy" '.rca == "RCA-2"'
need "$auto_deploy" 'git merge-base --is-ancestor "$artifact_base" "$SHA"'
need "$auto_deploy" 'deployed_sha='
need "$auto_deploy" 'sort_by(.created_at) | reverse | .[0]'
need "$auto_deploy" 'grep -Fqx "$deployed_sha"'
need "$auto_deploy" 'git merge-base --is-ancestor "$deployed_sha" "$artifact_base"'
need "$auto_deploy" 'bash deployment/qa/rca-classifier.sh "$deployed_sha" "$SHA"'
need "$auto_deploy" 'Last successfully deployed commit is not on the first-parent'
need "$auto_deploy" 'Deployment history API unavailable; fail closed.'
need "$auto_deploy" 'scheduled-regression.yml/runs?branch=main&status=completed'
need "$auto_deploy" '.path == ".github/workflows/pr-runtime-gate.yml"'
if grep -Fq 'rev-parse "$SHA^1"' "$auto_deploy" || grep -Fq 'rev-parse "$SHA^"' "$auto_deploy"; then fail 'auto-deploy must not classify only a single merge parent'; fi
if grep -Fq 'tail -n1' "$auto_deploy"; then fail 'auto-deploy must require exactly one RCA= line'; fi
if grep -Eq 'scheduled-regression\.yml/runs[^"`]*\|\| true' "$auto_deploy"; then fail 'auto-deploy must fail closed on scheduled regression API errors'; fi
for forbidden in 'production-deploy.sh' 'PRODUCTION_SSH' 'scp ' 'ssh '; do
  if grep -Fq -- "$forbidden" "$auto_deploy"; then fail "auto-deploy must not bypass canonical deploy workflow: $forbidden"; fi
done

# Trusted guard: pull_request_target checks out only base SHA, never PR head,
# and uses the base-branch classifier; no write permission is granted.
need "$guard" 'pull_request_target:'
need "$guard" 'name: RCA trusted guard'
need "$guard" 'ref: ${{ github.event.pull_request.base.sha }}'
need "$guard" 'deployment/qa/rca-classifier.sh'
need "$guard" 'contents: read'
need "$guard" 'git merge-base'
need "$guard" 'exit 1'
need "$guard" 'Fetched PR head does not match'
if grep -Fq 'persist-credentials: true' "$guard"; then fail 'guard must not persist credentials'; fi
if grep -Eq 'github.event.pull_request.head.sha *$' "$guard"; then fail 'guard must not check out PR head ref'; fi

# Validated commit gate accepts canonical main-branch gate runs only: push or
# verified post-merge workflow_dispatch on main exact SHA success.
validator="$ROOT/deployment/qa/validated-commit-gate.sh"
[[ -f "$validator" ]] || fail 'missing validated-commit-gate.sh'
need "$validator" '(.event == "push" or .event == "workflow_dispatch")'
need "$validator" '.head_branch == "main"'
need "$validator" '.path == ".github/workflows/pr-runtime-gate.yml"'
need "$validator" '.name == "PR runtime gate"'
need "$validator" '.status == "completed"'
need "$validator" '.conclusion == "success"'
if grep -Eq '\.event == "(pull_request|workflow_run|schedule)"' "$validator"; then fail 'validated gate must reject non-main events'; fi
echo 'PASS scheduled regression and trusted auto-merge/deploy contract'
