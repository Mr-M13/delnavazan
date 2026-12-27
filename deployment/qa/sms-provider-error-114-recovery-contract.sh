#!/usr/bin/env bash
# Offline source contract for the guarded SMS provider error 114 recovery tool.
set -Eeuo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
payload="$root/deployment/qa/sms-provider-error-114-recovery.php"
wrapper="$root/deployment/qa/sms-provider-error-114-recovery.sh"
workflow="$root/.github/workflows/recover-sms-provider-error-114.yml"
agents="$root/AGENTS.md"
pr_gate="$root/.github/workflows/pr-runtime-gate.yml"
for file in "$payload" "$wrapper" "$workflow" "$agents" "$pr_gate"; do [[ -f "$file" ]] || { echo "Missing SMS recovery control: $file" >&2; exit 1; }; done
php -l "$payload" >/dev/null
bash -n "$wrapper"
bash -n "$0"
must_contain(){ grep -Fq -- "$2" "$1" || { echo "Missing $3: $2" >&2; exit 1; }; }
must_not_regex(){ if grep -Eqi -- "$2" "$1"; then echo "Forbidden $3: $2" >&2; exit 1; fi; }
must_contain "$payload" "RECOVER_SMS_ERROR_114" "confirm token"
must_contain "$payload" "b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102" "workflow attestation digest"
must_contain "$payload" "dzn_sms114_report" "read-only report"
must_contain "$payload" "dzn_sms114_test" "provider test"
must_contain "$payload" "dzn_sms114_recover" "guarded recovery"
must_contain "$payload" "hash_equals" "constant-time checks"
must_contain "$payload" "fingerprint_mismatch" "report fingerprint binding"
must_contain "$payload" "workflow_attestation_invalid" "attestation check"
must_contain "$payload" "duplicate_prevented" "duplicate prevention proof"
must_contain "$payload" "original_failure_preserved_in_audit" "failure audit preservation"
must_contain "$payload" "booking_request_obsolete_do_not_resend" "obsolete booking skip"
must_contain "$payload" "historical_or_obsolete_booking_notification_do_not_resend" "historical notice skip"
must_contain "$payload" "provider_acceptance_only" "acceptance versus delivery distinction"
must_contain "$payload" "sms_provider_error_114.recovery_requeued" "audit event"
must_contain "$payload" "wp_set_current_user(" "administrator principal"
must_not_regex "$payload" "DELETE[[:space:]]+FROM" "row deletion"
must_not_regex "$payload" "TRUNCATE[[:space:]]+TABLE" "table truncation"
must_not_regex "$payload" "DROP[[:space:]]+TABLE" "table drop"
must_not_regex "$payload" "INSERT[[:space:]]+INTO" "direct SQL insert"
must_contain "$wrapper" "RECOVER_SMS_ERROR_114" "wrapper confirm token"
must_contain "$wrapper" "sha256sum" "backup checksum"
must_contain "$wrapper" "db export" "full database export"
must_contain "$wrapper" "mariadb-dump" "export fallback"
must_contain "$wrapper" "MYSQL_PWD" "credential-safe dump"
must_contain "$wrapper" "gzip -t" "backup integrity"
must_contain "$wrapper" 'main-${sha:0:12}' "deployed build binding"
must_contain "$wrapper" "DZN_SMS114_ATTESTATION" "workflow attestation"
must_contain "$wrapper" "StrictHostKeyChecking=yes" "pinned SSH"
must_contain "$workflow" "workflow_dispatch:" "manual trigger"
must_contain "$workflow" "environment: production" "protected environment"
must_contain "$workflow" "RECOVER_SMS_ERROR_114" "confirm token"
must_contain "$workflow" "PURGE_ATTESTATION_TOKEN" "protected attestation secret"
must_contain "$workflow" "sms-provider-error-114-recovery-contract.sh" "source contract gate"
must_contain "$workflow" "delnavazan-production-deploy" "deployment serialization"
must_contain "$workflow" ".provider_acceptance_only == true" "acceptance assertion"
must_contain "$workflow" ".post_verification.duplicate_prevented == true" "duplicate assertion"
must_contain "$pr_gate" "sms-provider-error-114-recovery-contract.sh" "PR gate wiring"
must_contain "$agents" "sms-provider-error-114-recovery.sh" "AGENTS synchronization"
if grep -Eq '^  (push|pull_request|schedule):' "$workflow"; then echo 'SMS recovery workflow must be workflow_dispatch only.' >&2; exit 1; fi
if grep -Eq 'environment:[[:space:]]*$' "$workflow"; then echo 'SMS recovery workflow must name production inline.' >&2; exit 1; fi
if grep -REn --include='sms-provider-error-114-recovery.php' --include='sms-provider-error-114-recovery.sh' --include='recover-sms-provider-error-114.yml' '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}' "$root/deployment" "$root/.github/workflows" >/dev/null; then echo 'SMS recovery tool must not contain raw email addresses.' >&2; exit 1; fi
echo 'SMS provider error 114 recovery contract passed'
