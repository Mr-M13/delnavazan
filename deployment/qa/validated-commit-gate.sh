#!/usr/bin/env bash
set -Eeuo pipefail

fail(){ printf 'FAIL %s\n' "$1" >&2; exit 1; }
[[ $# == 1 ]] || fail 'usage: validated-commit-gate.sh <full-commit-sha>'
sha="$1"
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || fail 'commit must be one full 40-character SHA'
: "${GH_TOKEN:?GH_TOKEN is required}"
: "${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is required}"

# Query the canonical workflow endpoint and require exact provenance: the
# canonical gate workflow path, a main-branch run for the exact head SHA
# completed and successful. Post-merge validation may arrive as a push event
# or as a workflow_dispatch (used when a trusted workflow merged with
# GITHUB_TOKEN, whose pushes do not trigger push workflows). This gate proves
# the canonical main full-gate success for the exact SHA; the auto-deploy path
# separately verifies the classification artifact base, the last successful
# production deployment baseline and first-parent ancestry before dispatch.
# Matching only a display name, another event, a PR head or a stale branch is
# spoofable and rejected.
runs_json="$(gh api --paginate --slurp "repos/$GITHUB_REPOSITORY/actions/workflows/pr-runtime-gate.yml/runs?head_sha=$sha&per_page=100")" \
  || fail "workflow runs API unavailable for $sha"
run="$(jq -r --arg sha "$sha" '
  [.[].workflow_runs[]
  | select(.path == ".github/workflows/pr-runtime-gate.yml"
      and .name == "PR runtime gate"
      and (.event == "push" or .event == "workflow_dispatch")
      and .head_branch == "main"
      and .head_sha == $sha
      and .status == "completed"
      and .conclusion == "success")]
  | sort_by(.updated_at) | reverse | .[0]
  | if . == null then empty else [.id,.run_number,.updated_at] | @tsv end
' <<<"$runs_json")"
[[ -n "$run" ]] || fail "no successful main PR runtime gate run exists for $sha"
read -r run_id run_number run_updated <<<"$run"
printf 'PASS validated commit %s via main PR runtime gate run %s (updated %s)\n' "$sha" "$run_number" "$run_updated"
