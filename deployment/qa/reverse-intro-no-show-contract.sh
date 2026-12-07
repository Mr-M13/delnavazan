#!/usr/bin/env bash
# Offline source contract for the mistaken no-show reversal tool.
#
# It proves the surface stays narrow without touching a database and without a
# WordPress install: the tool reuses the shipped service, requires a verified
# export and a fingerprint, writes exactly one audit event, and is reachable
# only from the protected, manual workflow.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
payload="$root/deployment/qa/reverse-intro-no-show.php"
wrapper="$root/deployment/qa/reverse-intro-no-show.sh"
workflow="$root/.github/workflows/reverse-intro-no-show.yml"
agents="$root/AGENTS.md"
pr_gate="$root/.github/workflows/pr-runtime-gate.yml"
service="$root/platform/src/Core/Application/IntroNoShowReversalService.php"

for file in "$payload" "$wrapper" "$workflow" "$agents" "$pr_gate" "$service"; do
  [[ -f "$file" ]] || { echo "Missing no-show reversal control: $file" >&2; exit 1; }
done

php -l "$payload" >/dev/null
bash -n "$wrapper"
bash -n "$0"

must_contain() {
  local file="$1" needle="$2" message="$3"
  grep -Fq -- "$needle" "$file" || { echo "Missing $message: $needle" >&2; exit 1; }
}

must_not_contain_regex() {
  local file="$1" pattern="$2" message="$3"
  if grep -Eqi -- "$pattern" "$file"; then
    echo "Forbidden $message in $(basename "$file"): $pattern" >&2
    exit 1
  fi
}

# --- payload -----------------------------------------------------------------
must_contain "$payload" "REVERSE_INTRO_NO_SHOW" "confirm token"
must_contain "$payload" "b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102" "workflow attestation digest"
must_contain "$payload" "IntroNoShowReversalService" "shipped reversal service reuse"
must_contain "$payload" "->assess(" "read-only applicability assessment"
must_contain "$payload" "->reverse(" "the reversal itself"
must_contain "$payload" "hash_equals" "constant-time token comparison"
must_contain "$payload" "fingerprint_mismatch" "pre-state fingerprint binding"
must_contain "$payload" "workflow_attestation_invalid" "workflow attestation"
must_contain "$payload" "database_export_checksum_mismatch" "database export checksum"
must_contain "$payload" "audit_recorded" "audit-event proof"
must_contain "$payload" "'delivered'" "post-state outcome proof"
must_contain "$payload" "user_can( \$id, 'dzn_manage_booking_request_coordination' )" "coordination capability proof"
must_contain "$payload" "user_can( \$id, 'dzn_manage_post_intro_automation' )" "post-intro capability proof"
must_contain "$payload" "wp_set_current_user( \$dzn_rin_actor )" "real administrator principal"
must_contain "$payload" "'preparation_error'" "post-commit preparation disclosure"
must_contain "$payload" "requestIdForReference" "reference lookup"
must_contain "$payload" "function dzn_rin_diagnosis" "read-only refusal diagnosis"
must_contain "$payload" "'guards'" "refusal guard breakdown"
must_contain "$payload" "'downstream'" "downstream reference inventory"
must_contain "$payload" "'audit'" "recent audit trail"
must_contain "$payload" "getReflectionConstant( 'DOWNSTREAM' )" "single downstream column source"
must_contain "$payload" "'continuation' => \$continuation" "continuation slot diagnosis"
must_contain "$payload" 'nextWeeklyWallClock' "production weekly-slot rule"
must_contain "$payload" 'instrumentIdForCourse' "ongoing-course instrument binding"

# The tool corrects an outcome; it never invents rows or privileges.
must_not_contain_regex "$payload" "DELETE[[:space:]]+FROM" "row deletion"
must_not_contain_regex "$payload" "TRUNCATE[[:space:]]+TABLE" "table truncation"
must_not_contain_regex "$payload" "DROP[[:space:]]+TABLE" "table drop"
must_not_contain_regex "$payload" "add_cap|set_role|wp_insert_user" "privilege or identity creation"
must_not_contain_regex "$payload" "INSERT[[:space:]]+INTO" "direct row insertion"

# --- wrapper -----------------------------------------------------------------
must_contain "$wrapper" "REVERSE_INTRO_NO_SHOW" "wrapper confirm token"
must_contain "$wrapper" "sha256sum" "backup checksum"
must_contain "$wrapper" "db export" "full database export"
must_contain "$wrapper" "mariadb-dump" "hardened-host export fallback"
must_contain "$wrapper" "MYSQL_PWD" "credential-safe dump invocation"
must_contain "$wrapper" "gzip -t" "backup gzip integrity"
must_contain "$wrapper" 'main-${sha:0:12}' "deployed build identity binding"
must_contain "$wrapper" "DZN_REVERSAL_ATTESTATION" "workflow attestation"
must_contain "$wrapper" "REQ-[0-9A-Z]{26}" "request reference validation"
must_contain "$wrapper" "base64 -d" "free-text note transport"
must_contain "$wrapper" "PRODUCTION_SSH_USER" "protected SSH identity"

# --- workflow ----------------------------------------------------------------
must_contain "$workflow" "workflow_dispatch:" "manual-only trigger"
must_contain "$workflow" "environment: production" "protected production environment"
must_contain "$workflow" "request_reference" "request reference input"
must_contain "$workflow" "note" "operator note input"
must_contain "$workflow" "REVERSE_INTRO_NO_SHOW" "confirm token"
must_contain "$workflow" "PURGE_ATTESTATION_TOKEN" "protected attestation secret"
must_contain "$workflow" "reverse-intro-no-show-contract.sh" "source contract gate"
must_contain "$workflow" "delnavazan-production-deploy" "deployment serialization"
must_contain "$workflow" "source_sha" "reviewed source SHA"
must_contain "$workflow" "commit_sha" "deployed build SHA"
must_contain "$workflow" '.post_verification.outcome == "delivered"' "outcome proof assertion"
must_contain "$workflow" ".post_verification.audit_recorded == true" "audit proof assertion"
must_contain "$workflow" '.post_verification.confirmation_state == "confirmed"' "restored confirmation proof assertion"
must_contain "$workflow" '.post_verification.request_resolution == "teacher_confirmed"' "restored request proof assertion"

# --- wiring and documentation ------------------------------------------------
must_contain "$pr_gate" "reverse-intro-no-show-contract.sh" "PR gate wiring"
must_contain "$agents" "reverse-intro-no-show.sh" "AGENTS contract synchronization"

if grep -Eq '^  (push|pull_request|schedule):' "$workflow"; then
  echo 'The no-show reversal workflow must be workflow_dispatch only.' >&2
  exit 1
fi

if grep -Eq 'environment:[[:space:]]*$' "$workflow"; then
  echo 'The no-show reversal workflow must name the production environment inline.' >&2
  exit 1
fi

# No raw personal identifier or live reference may be committed in the tool.
if grep -REn --include='reverse-intro-no-show.php' --include='reverse-intro-no-show.sh' --include='reverse-intro-no-show.yml' \
  '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}|REQ-01[0-9A-Z]{24}' "$root/deployment" "$root/.github/workflows" >/dev/null; then
  echo 'The no-show reversal tool must not contain a raw email or a live request reference.' >&2
  exit 1
fi

echo "Intro no-show reversal contract passed"
