#!/usr/bin/env bash
# Trusted default-branch verification and canonical dispatch for an RCA-2
# merged main commit. Called only from trusted default-branch workflows after a
# successful main PR runtime gate (push or post-merge workflow_dispatch) and
# never from PR code. It verifies the triggering run and artifact, requires the
# last successfully deployed production commit as baseline, independently
# reclassifies the complete deployed-baseline..head range as RCA-2, enforces
# scheduled-regression health and the validated-commit gate, refuses concurrent
# deployments, and dispatches the canonical deploy-production workflow.
set -Eeuo pipefail
: "${GH_TOKEN:?GH_TOKEN is required}"
: "${REPO:?REPO is required}"
: "${SHA:?SHA is required}"
: "${RUN_ID:?RUN_ID is required}"
: "${RUN_ATTEMPT:?RUN_ATTEMPT is required}"
: "${RUN_URL:?RUN_URL is required}"

[[ "$SHA" =~ ^[0-9a-f]{40}$ ]] || { echo 'Auto-deploy requires a full 40-character SHA.'; exit 1; }
# Verify provenance of the triggering push run via the API: exact
# workflow path, push event on main, exact SHA, successful and
# completed. A name-only match is spoofable.
run_json="$(gh api "repos/$REPO/actions/runs/$RUN_ID")" || { echo 'Triggering workflow run unavailable; fail closed.'; exit 1; }
if ! jq -e --arg repo "$REPO" --arg sha "$SHA" --arg run_id "$RUN_ID" '
  .id == ($run_id|tonumber) and
  .name == "PR runtime gate" and
  .path == ".github/workflows/pr-runtime-gate.yml" and
  (.event == "push" or .event == "workflow_dispatch") and
  .head_branch == "main" and
  .status == "completed" and
  .conclusion == "success" and
  .head_sha == $sha and
  .head_repository.full_name == $repo
' <<<"$run_json" >/dev/null; then
  echo 'Triggering workflow run provenance verification failed; refusing auto-deploy.'
  exit 1
fi
git fetch --no-tags origin main
current_main="$(git rev-parse origin/main)"
if [[ "$current_main" != "$SHA" ]]; then
  echo "origin/main is $current_main, not the validated $SHA; a newer push will be evaluated separately. Not dispatching."
  exit 0
fi
git cat-file -e "$SHA^{commit}" 2>/dev/null || { echo 'Validated commit unavailable locally; fail closed.'; exit 1; }
# Consume the trusted main-branch classification artifact (full
# base..head range from a push or trusted post-merge dispatch),
# never a single merge parent. Validate its exact head and base
# provenance before independent reclassification.
artifact_name="rca-classification-${RUN_ID}-${RUN_ATTEMPT}"
rm -rf "$RUNNER_TEMP/rca-classification"
gh run download "$RUN_ID" --repo "$REPO" --name "$artifact_name" --dir "$RUNNER_TEMP/rca-classification" || {
  echo "Trusted RCA classification artifact $artifact_name unavailable; refusing auto-deploy."
  exit 1
}
report_json="$RUNNER_TEMP/rca-classification/rca-classification.json"
[[ -f "$report_json" ]] || { echo 'RCA classification artifact is missing rca-classification.json; refuse.'; exit 1; }
if ! jq -e --arg sha "$SHA" '
  .rca == "RCA-2" and
  .level == 2 and
  .head == $sha and
  (.base | type == "string" and test("^[0-9a-f]{40}$")) and
  (.justification | type == "string" and length > 0)
' "$report_json" >/dev/null; then
  echo 'Classification artifact does not prove RCA-2 for the exact pushed head SHA; no automatic dispatch.'
  exit 0
fi
artifact_base="$(jq -r '.base' "$report_json")"
git cat-file -e "$artifact_base^{commit}" 2>/dev/null || { echo 'Artifact base commit unavailable locally; fail closed.'; exit 1; }
if ! git merge-base --is-ancestor "$artifact_base" "$SHA"; then
  echo 'Classification artifact base is not an ancestor of the pushed SHA; fail closed.'
  exit 1
fi
if [[ "$artifact_base" == "$SHA" ]]; then
  echo 'Classification artifact base equals head; fail closed.'
  exit 1
fi
git rev-list --first-parent "$SHA" > "$RUNNER_TEMP/auto-deploy-first-parent.txt"
if ! grep -Fqx "$artifact_base" "$RUNNER_TEMP/auto-deploy-first-parent.txt"; then
  echo 'Classification artifact base is not on the first-parent main history of the pushed SHA; fail closed.'
  exit 1
fi
# Establish the last successfully deployed production baseline. A
# new RCA-2 merge must never auto-deploy an earlier unvalidated or
# failed-deployment main commit that happens to sit before its merge
# base. Latest deployment attempt must be a successful canonical
# deploy-production run; API errors fail closed.
deploy_history="$(gh api "repos/$REPO/actions/workflows/deploy-production.yml/runs?branch=main&status=completed&per_page=20")" || { echo 'Deployment history API unavailable; fail closed.'; exit 1; }
if ! jq -e '
  (.workflow_runs | type == "array") and
  ([.workflow_runs[]
    | select(.path == ".github/workflows/deploy-production.yml"
        and .event == "workflow_dispatch"
        and .head_branch == "main"
        and .status == "completed")]
   | sort_by(.created_at) | reverse | .[0]) as $latest
  | ($latest != null) and ($latest.conclusion == "success") and
    ($latest.head_sha | type == "string" and test("^[0-9a-f]{40}$"))
' >/dev/null <<<"$deploy_history"; then
  echo 'Latest canonical production deployment is not a successful main workflow_dispatch run with a known SHA; refusing auto-deploy.'
  exit 1
fi
deployed_sha="$(jq -r '[.workflow_runs[]
  | select(.path == ".github/workflows/deploy-production.yml"
      and .event == "workflow_dispatch"
      and .head_branch == "main"
      and .status == "completed")]
  | sort_by(.created_at) | reverse | .[0].head_sha' <<<"$deploy_history")"
if [[ "$deployed_sha" == "$SHA" ]]; then
  echo "main $SHA is already the latest successfully deployed production commit; no automatic re-dispatch."
  exit 0
fi
git cat-file -e "$deployed_sha^{commit}" 2>/dev/null || { echo 'Last deployed commit unavailable locally; fail closed.'; exit 1; }
if ! grep -Fqx "$deployed_sha" "$RUNNER_TEMP/auto-deploy-first-parent.txt"; then
  echo 'Last successfully deployed commit is not on the first-parent main history of this SHA; fail closed.'
  exit 1
fi
if ! git merge-base --is-ancestor "$deployed_sha" "$artifact_base"; then
  echo 'Classification artifact base predates the last successful production deployment; fail closed.'
  exit 1
fi
# Independently re-classify the complete range since the last
# successfully deployed production commit, not just the latest
# merge. Any unvalidated RCA-3 change in between blocks fast-track.
classifier_out="$(bash deployment/qa/rca-classifier.sh "$deployed_sha" "$SHA" 2>&1)" || {
  echo 'Trusted classifier failed; refusing auto-deploy (fail closed).'
  exit 1
}
printf '%s\n' "$classifier_out"
if [[ "$(grep -c '^RCA=' <<<"$classifier_out" || true)" != 1 ]]; then
  echo 'Classifier emitted an ambiguous RCA result; refusing auto-deploy.'
  exit 1
fi
rca="$(sed -n 's/^RCA=//p' <<<"$classifier_out")"
if [[ "$rca" != RCA-2 ]]; then
  echo "Deployed-baseline range classification is ${rca:-unknown} (RCA=RCA-2 is required for auto-deploy); no automatic dispatch."
  exit 0
fi
# Block while the latest completed scheduled regression on main is
# not successful; API errors fail closed.
reg_json="$(gh api "repos/$REPO/actions/workflows/scheduled-regression.yml/runs?branch=main&status=completed&per_page=1")" || { echo 'Scheduled regression API unavailable; fail closed.'; exit 1; }
if ! jq -e -s 'length == 1 and (.[0] | type == "object") and (.[0].workflow_runs | type == "array") and ((.[0].workflow_runs | length) == 0 or (.[0].workflow_runs[0] | type == "object"))' >/dev/null <<<"$reg_json"; then
  echo 'Scheduled regression run list is malformed or missing workflow_runs array; fail closed.'
  exit 1
fi
reg_count="$(jq -r '.workflow_runs | length' <<<"$reg_json")"
if [[ "$reg_count" != 0 ]]; then
  reg_path="$(jq -r '.workflow_runs[0].path // ""' <<<"$reg_json")"
  reg_branch="$(jq -r '.workflow_runs[0].head_branch // ""' <<<"$reg_json")"
  regression_conclusion="$(jq -r '.workflow_runs[0].conclusion // ""' <<<"$reg_json")"
  if [[ "$reg_path" != ".github/workflows/scheduled-regression.yml" || "$reg_branch" != main ]]; then
    echo 'Scheduled regression run metadata mismatch; fail closed.'
    exit 1
  fi
  if [[ -z "$regression_conclusion" || "$regression_conclusion" != success ]]; then
    echo "Latest completed scheduled comprehensive regression is ${regression_conclusion:-unknown}; blocking auto-deploy."
    exit 0
  fi
fi
bash deployment/qa/validated-commit-gate.sh "$SHA"
# Never dispatch a second production deployment while one is queued
# or running. The deploy workflow also has a non-cancelling
# concurrency group as a second layer.
deploy_runs="$(gh api "repos/$REPO/actions/workflows/deploy-production.yml/runs?per_page=30")" || { echo 'Deployment runs API unavailable; fail closed.'; exit 1; }
active="$(jq -r '.workflow_runs[] | select(.status == "queued" or .status == "in_progress") | .id' <<<"$deploy_runs" | head -n1)"
if [[ -n "$active" ]]; then
  echo "A production deployment is already queued or running (run $active); not dispatching another."
  exit 0
fi
gh workflow run deploy-production.yml --repo "$REPO" --ref main -f target=production -f commit_sha="$SHA"
{
  echo '## RCA auto-deploy dispatched'
  echo ''
  echo "- Commit: \`$SHA\` (current origin/main)"
  echo "- Classification: RCA-2 (trusted artifact + trusted classifier over last deployed \`$deployed_sha\`..\`$SHA\`)"
  echo "- Validated gate: passed"
  echo "- Prior queued/running production deployment: none"
  echo "- Gate run: $RUN_URL"
} >> "$GITHUB_STEP_SUMMARY"
