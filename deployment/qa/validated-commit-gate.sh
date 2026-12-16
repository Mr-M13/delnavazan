#!/usr/bin/env bash
set -Eeuo pipefail

fail(){ printf 'FAIL %s\n' "$1" >&2; exit 1; }
[[ $# == 1 ]] || fail 'usage: validated-commit-gate.sh <full-commit-sha>'
sha="$1"
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || fail 'commit must be one full 40-character SHA'
: "${GH_TOKEN:?GH_TOKEN is required}"
: "${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is required}"

# Query the canonical workflow endpoint and require exact provenance: the
# push-gate workflow path, push event on main, exact head SHA, completed and
# successful. Matching only a workflow display name or any event is spoofable
# and could accept a pull_request run for a fork/stale branch.
runs_json="$(gh api --paginate --slurp "repos/$GITHUB_REPOSITORY/actions/workflows/pr-runtime-gate.yml/runs?head_sha=$sha&per_page=100")" \
  || fail "workflow runs API unavailable for $sha"
run="$(jq -r --arg sha "$sha" '
  [.[].workflow_runs[]
  | select(.path == ".github/workflows/pr-runtime-gate.yml"
      and .name == "PR runtime gate"
      and .event == "push"
      and .head_branch == "main"
      and .head_sha == $sha
      and .status == "completed"
      and .conclusion == "success")]
  | sort_by(.updated_at) | reverse | .[0]
  | if . == null then empty else [.id,.run_number,.updated_at] | @tsv end
' <<<"$runs_json")"
[[ -n "$run" ]] || fail "no successful main push PR runtime gate run exists for $sha"
read -r run_id run_number run_updated <<<"$run"
printf 'PASS validated commit %s via main push PR runtime gate run %s (updated %s)\n' "$sha" "$run_number" "$run_updated"
