#!/usr/bin/env bash
# Offline source contract for the read-only post-intro enrolment diagnostic.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
payload="$root/deployment/qa/diagnose-post-intro-enrolment.php"
wrapper="$root/deployment/qa/diagnose-post-intro-enrolment.sh"
workflow="$root/.github/workflows/diagnose-post-intro-enrolment.yml"
agents="$root/AGENTS.md"
pr_gate="$root/.github/workflows/pr-runtime-gate.yml"

for file in "$payload" "$wrapper" "$workflow" "$agents" "$pr_gate"; do
  [[ -f "$file" ]] || { echo "Missing post-intro enrolment diagnostic control: $file" >&2; exit 1; }
done

php -l "$payload" >/dev/null
bash -n "$wrapper"
bash -n "$0"

must_contain() {
  local file="$1" needle="$2" message="$3"
  grep -Fq -- "$needle" "$file" || { echo "Missing $message: $needle" >&2; exit 1; }
}

# --- read-only guarantees -----------------------------------------------------
for forbidden in "->update(" "->insert(" "->delete(" "->replace(" "db export" "\$wpdb->query"; do
  if grep -Fq -- "$forbidden" "$payload"; then
    echo "The diagnostic must never write: found $forbidden" >&2
    exit 1
  fi
done

must_contain "$payload" "'read_only' => true" "read-only declaration"
must_contain "$payload" "WP_CLI" "WP-CLI execution guard"
must_contain "$payload" "wp_set_current_user" "administrator read context"
must_contain "$payload" "\$report['enrolment']" "enrolment section"
must_contain "$payload" "\$report['booking_requests']" "booking request section"
must_contain "$payload" "continuation_reservations" "continuation hold section"
must_contain "$payload" "checkout_sessions" "checkout section"
must_contain "$payload" "activation_jobs" "activation section"
must_contain "$payload" "activation_job" "resolved activation job section"
must_contain "$payload" "failed_activation_jobs" "bounded failed activation job inventory"
must_contain "$payload" "job_id_invalid" "job identifier validation"
must_contain "$payload" "FROM {\$wpdb->prefix}dzn_post_intro_activation_jobs WHERE id=%d" "activation job identifier lookup"
must_contain "$payload" "audit_events" "audit trail section"
must_contain "$payload" "dzn_platform_audit_events" "audit trail source"
must_contain "$payload" "'[redacted]'" "free-text redaction marker"
must_contain "$payload" "dzn_diag_enrol_sensitive_key" "free-text key redaction"
for key in 'note' 'exception_detail' 'conflict_detail' 'last_error_detail' 'feedback_reason' 'summary'; do
  if ! grep -Fq "'$key'" "$payload"; then
    echo "Post-intro diagnostic redaction list must cover $key" >&2
    exit 1
  fi
done
if grep -Fq "status,archived_at,timezone,city,country_code,created_at" "$payload"; then
  echo "Post-intro diagnostic must not select student timezone/city/country" >&2
  exit 1
fi

# Every SQL statement must be a SELECT; the payload may never reach a write path.
if grep -nE '(^|[^A-Za-z_])(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|GRANT|CREATE)[[:space:]]' "$payload"; then
  echo "The diagnostic payload may contain SELECT statements only." >&2
  exit 1
fi

# --- wrapper ------------------------------------------------------------------
must_contain "$wrapper" "eval-file" "WP-CLI eval-file"
must_contain "$wrapper" 'main-${sha:0:12}' "deployed build identity binding"
must_contain "$wrapper" 'ENR-?[0-9]{6}' "enrolment reference validation"
must_contain "$wrapper" 'JOB_ID_RE' "activation job id validation"
must_contain "$wrapper" 'activation job id' "activation job argument validation"

# --- workflow -----------------------------------------------------------------
must_contain "$workflow" "workflow_dispatch:" "manual-only trigger"
must_contain "$workflow" "environment: production" "protected production environment"
must_contain "$workflow" "delnavazan-production-deploy" "deployment serialization"
must_contain "$workflow" "diagnose-post-intro-enrolment-contract.sh" "source contract gate"
must_contain "$workflow" "source_sha" "reviewed source SHA"
must_contain "$workflow" "commit_sha" "deployed build SHA"
must_contain "$workflow" "enrolment_reference" "enrolment reference input"
must_contain "$workflow" "request_id" "request id input"
must_contain "$workflow" "job_id" "activation job id input"

if grep -Eq '^  (push|pull_request|schedule):' "$workflow"; then
  echo 'The diagnostic workflow must be workflow_dispatch only.' >&2
  exit 1
fi

if grep -Eq '^[[:space:]]+confirm:' "$workflow" || grep -Eq 'PURGE_ATTESTATION_TOKEN|REMOVE_INTRO_ENROLMENT|REVERSE_INTRO_NO_SHOW' "$workflow"; then
  echo 'The read-only diagnostic must not carry a confirm token or attestation secret.' >&2
  exit 1
fi
if grep -Fq '| tee' "$workflow"; then
  echo 'The diagnostic workflow must not tee raw payloads to Actions logs.' >&2
  exit 1
fi
must_contain "$workflow" '> "$RUNNER_TEMP/diagnose-post-intro-enrolment.json"' "artifact-only diagnostic output"
must_contain "$workflow" "retention-days: 30" "explicit artifact retention"

# --- wiring and documentation -------------------------------------------------
must_contain "$pr_gate" "diagnose-post-intro-enrolment-contract.sh" "PR gate wiring"
must_contain "$agents" "diagnose-post-intro-enrolment.sh" "AGENTS contract synchronization"

echo "Post-intro enrolment diagnostic contract passed"
