#!/usr/bin/env bash
# Offline source contract for the attested continuation-override tool.
#
# It proves the command stays narrow without touching a database: it records
# exactly one override for one confirmation, reuses the shipped authority and
# the shipped preparation retry, takes a verified export first, and is
# manual-only and environment-gated.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
payload="$root/deployment/qa/record-intro-continuation-override.php"
wrapper="$root/deployment/qa/record-intro-continuation-override.sh"
workflow="$root/.github/workflows/record-intro-continuation-override.yml"
service="$root/platform/src/Core/Application/IntroLessonLifecycleService.php"
policy="$root/platform/src/Core/Application/IntroRecurringSlotOverridePolicy.php"
agents="$root/AGENTS.md"
pr_gate="$root/.github/workflows/pr-runtime-gate.yml"

for file in "$payload" "$wrapper" "$workflow" "$service" "$policy" "$agents" "$pr_gate"; do
  [[ -f "$file" ]] || { echo "Missing continuation override control: $file" >&2; exit 1; }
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
must_contain "$payload" "RECORD_INTRO_OVERRIDE" "confirm token"
must_contain "$payload" "b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102" "workflow attestation digest"
must_contain "$payload" "recordAdministratorAgreementOverride" "shipped attested-override authority"
must_contain "$payload" "recurringSlotOverrideForConfirmation" "existing override read"
must_contain "$payload" "IntroRecurringSlotOverridePolicy" "override matching rule"
must_contain "$payload" "requestIdForReference" "request reference resolution"
must_contain "$payload" "notificationForBookingKind" "invitation presence check"
must_contain "$payload" "post_intro_invitation" "invitation kind"
must_contain "$payload" "->retry(" "shipped preparation retry"
must_contain "$payload" "fingerprint_mismatch" "pre-state fingerprint binding"
must_contain "$payload" "workflow_attestation_invalid" "workflow attestation"
must_contain "$payload" "database_export_checksum_mismatch" "backup checksum verification"
must_contain "$payload" "'override_recorded'" "override result"
must_contain "$payload" "'override_matches'" "override proof"
must_contain "$payload" "notification_kind" "invitation dispatch kind"
must_contain "$payload" "handed_off_at" "provider hand-off evidence"
must_contain "$payload" "'note_required'" "note requirement"

# The tool may write one override row through the shipped authority and must
# never delete or create identities.
must_not_contain_regex "$payload" "DELETE[[:space:]]+FROM" "row deletion"
must_not_contain_regex "$payload" "TRUNCATE[[:space:]]+TABLE" "table truncation"
must_not_contain_regex "$payload" "DROP[[:space:]]+TABLE" "table drop"
must_not_contain_regex "$payload" "INSERT[[:space:]]+INTO" "direct row insert"
must_not_contain_regex "$payload" "add_cap|set_role|wp_insert_user" "identity or capability write"

# --- wrapper -----------------------------------------------------------------
must_contain "$wrapper" "RECORD_INTRO_OVERRIDE" "wrapper confirm token"
must_contain "$wrapper" "DZN_OVERRIDE_ATTESTATION" "workflow attestation"
must_contain "$wrapper" "sha256sum" "backup checksum"
must_contain "$wrapper" "db export" "full database export"
must_contain "$wrapper" "mariadb-dump" "hardened-host export fallback"
must_contain "$wrapper" "MYSQL_PWD" "credential-safe dump invocation"
must_contain "$wrapper" "gzip -t" "backup gzip integrity"
must_contain "$wrapper" 'main-${sha:0:12}' "deployed build identity binding"
must_contain "$wrapper" "REQ-[0-9A-Z]{26}" "request reference validation"
must_contain "$wrapper" "base64 -d" "note transport decoding"
must_contain "$wrapper" "note_b64" "note transport encoding"

# --- workflow ----------------------------------------------------------------
must_contain "$workflow" "workflow_dispatch:" "manual-only trigger"
must_contain "$workflow" "environment: production" "protected production environment"
must_contain "$workflow" "source_sha" "reviewed source SHA"
must_contain "$workflow" "commit_sha" "deployed build SHA"
must_contain "$workflow" "request_reference" "request reference input"
must_contain "$workflow" "RECORD_INTRO_OVERRIDE" "confirm token"
must_contain "$workflow" "PURGE_ATTESTATION_TOKEN" "protected attestation secret"
must_contain "$workflow" "record-intro-continuation-override-contract.sh" "source contract gate"
must_contain "$workflow" "delnavazan-production-deploy" "deployment serialization"
must_contain "$workflow" '.override_recorded == true' "override proof assertion"
must_contain "$workflow" '.post_verification.override_matches == true' "override match assertion"

if grep -Eq '^  (push|pull_request|schedule):' "$workflow"; then
  echo 'The continuation override workflow must be workflow_dispatch only.' >&2
  exit 1
fi

if grep -Eq 'environment:[[:space:]]*$' "$workflow"; then
  echo 'The continuation override workflow must name the production environment inline.' >&2
  exit 1
fi

# --- wiring and documentation ------------------------------------------------
must_contain "$pr_gate" "record-intro-continuation-override-contract.sh" "PR gate wiring"
must_contain "$agents" "record-intro-continuation-override.sh" "AGENTS contract synchronization"

# No raw personal identifier may be committed in the new tool.
if grep -REn --include='record-intro-continuation-override.php' --include='record-intro-continuation-override.sh' --include='record-intro-continuation-override.yml' \
  '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}' "$root/deployment" "$root/.github/workflows" >/dev/null; then
  echo 'The continuation override tool must not contain a raw email address.' >&2
  exit 1
fi

echo "Intro continuation override contract passed"
