#!/usr/bin/env bash
# Offline source contract for the stray-canonical-lesson removal tool.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
payload="$root/deployment/qa/remove-stray-canonical-lessons.php"
wrapper="$root/deployment/qa/remove-stray-canonical-lessons.sh"
workflow="$root/.github/workflows/remove-stray-canonical-lessons.yml"
agents="$root/AGENTS.md"
pr_gate="$root/.github/workflows/pr-runtime-gate.yml"

for file in "$payload" "$wrapper" "$workflow" "$agents" "$pr_gate"; do
  [[ -f "$file" ]] || { echo "Missing stray-lesson control: $file" >&2; exit 1; }
done

php -l "$payload" >/dev/null
bash -n "$wrapper"
bash -n "$0"

must_contain() {
  local file="$1" needle="$2" message="$3"
  grep -Fq -- "$needle" "$file" || { echo "Missing $message: $needle" >&2; exit 1; }
}

must_contain "$payload" "REMOVE_STRAY_LESSONS" "confirm token"
must_contain "$payload" "b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102" "workflow attestation digest"
must_contain "$payload" "canonical_term_lesson_v1" "canonical lesson record model"
must_contain "$payload" "canonical_enrolment_term_v1" "canonical term record model"
must_contain "$payload" "canonical_lesson_schedule_versions" "canonical schedule version table"
must_contain "$payload" "canonical_lesson_lifecycle_events" "lifecycle event table"
must_contain "$payload" "canonical_lesson_commands" "command table"
must_contain "$payload" "result_lesson_id" "command result column"
must_contain "$payload" "START TRANSACTION" "transactional removal"
must_contain "$payload" "COMMIT" "transaction commit"
must_contain "$payload" "ROLLBACK" "transaction rollback"
must_contain "$payload" "hash_file" "backup checksum verification"
must_contain "$payload" "post_intro.stray_lessons_removed" "audit event type"
must_contain "$payload" "stray_lessons_remaining" "post-removal verification"
must_contain "$payload" "retained_lessons_intact" "scheduled-lesson preservation proof"
must_contain "$payload" "term_intact" "term preservation proof"
must_contain "$payload" "dzn_stray_decision" "pure pre-flight decision function"

must_contain "$wrapper" "REMOVE_STRAY_LESSONS" "wrapper confirm token"
must_contain "$wrapper" "sha256sum" "backup checksum"
must_contain "$wrapper" "db export" "full database export"
must_contain "$wrapper" "mariadb-dump" "hardened-host export fallback"
must_contain "$wrapper" "MYSQL_PWD" "credential-safe dump invocation"
must_contain "$wrapper" "gzip -t" "backup gzip integrity"
must_contain "$wrapper" "main-\${sha:0:12}" "deployed build identity binding"
must_contain "$wrapper" "DZN_REMOVE_STRAY_ATTESTATION" "workflow attestation"

must_contain "$workflow" "workflow_dispatch:" "manual-only trigger"
must_contain "$workflow" "environment: production" "protected production environment"
must_contain "$workflow" "term_reference" "term-reference input"
must_contain "$workflow" "REMOVE_STRAY_LESSONS" "confirm token"
must_contain "$workflow" "PURGE_ATTESTATION_TOKEN" "protected attestation secret"
must_contain "$workflow" "remove-stray-canonical-lessons-contract.sh" "source contract gate"
must_contain "$workflow" "delnavazan-production-deploy" "deployment serialization"
must_contain "$workflow" "source_sha" "reviewed source SHA"
must_contain "$workflow" "commit_sha" "deployed build SHA"

must_contain "$pr_gate" "remove-stray-canonical-lessons-contract.sh" "PR gate wiring"
must_contain "$agents" "remove-stray-canonical-lessons.sh" "AGENTS contract synchronization"

# The workflow must be manual-only and must have exactly one environment gate.
if grep -Eq '^  (push|pull_request|schedule):' "$workflow"; then
  echo 'The stray-lesson removal workflow must be workflow_dispatch only.' >&2
  exit 1
fi

echo "Stray-canonical-lesson removal contract passed"
