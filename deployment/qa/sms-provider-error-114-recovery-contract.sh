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
must_contain "$payload" "dzn_sms114_report" "read-only report"
must_contain "$payload" "dzn_sms114_test" "provider test"
must_contain "$payload" "dzn_sms114_recover" "guarded recovery"
must_contain "$payload" "hash_equals" "constant-time checks"
must_contain "$payload" "fingerprint_mismatch" "report fingerprint binding"
must_contain "$payload" "START TRANSACTION" "transactional recovery"
must_contain "$payload" "ROLLBACK" "rollback on failure"
must_contain "$payload" "FOR UPDATE" "locked candidate reread"
must_contain "$payload" "previous_error=" "actual failure audit"
must_contain "$payload" "post_state_verification_failed" "post-update verification"
must_contain "$payload" "'route'" "test route reporting"
must_contain "$payload" "duplicate_prevented" "duplicate prevention proof"
must_contain "$payload" "original_failure_preserved_in_audit" "failure audit preservation"
must_contain "$payload" "booking_request_obsolete_do_not_resend" "obsolete booking skip"
must_contain "$payload" "historical_or_obsolete_booking_notification_do_not_resend" "historical notice skip"
must_contain "$payload" "provider_acceptance_only" "acceptance versus delivery distinction"
must_contain "$payload" "dzn_sms114_is_ambiguous_code" "shared ambiguity predicate"
must_contain "$payload" "NotificationHandoffAmbiguity::isCode" "shared ambiguity class delegation"
must_contain "$payload" "dzn_sms114_is_exact_student_114" "exact student 114 evidence"
must_contain "$payload" "ambiguous_handoff_do_not_requeue" "ambiguous report skip"
must_contain "$payload" "ambiguous_handoff_blocked" "locked revalidation ambiguity skip"
must_contain "$payload" "insufficient_114_refusal_evidence" "missing 114 evidence skip"
must_contain "$payload" "sms_provider_error_114.recovery_requeued" "audit event"
must_contain "$payload" "wp_set_current_user(" "administrator principal"
must_not_regex "$payload" "DELETE[[:space:]]+FROM" "row deletion"
must_not_regex "$payload" "TRUNCATE[[:space:]]+TABLE" "table truncation"
must_not_regex "$payload" "DROP[[:space:]]+TABLE" "table drop"
must_not_regex "$payload" "INSERT[[:space:]]+INTO" "direct SQL insert"
must_contain "$wrapper" "RECOVER_SMS_ERROR_114" "wrapper confirm token"
must_contain "$wrapper" 'DZN_MUTATION_ATTESTATION:?' "workflow attestation requirement"
must_contain "$wrapper" "production-mutation-guard.sh" "shared production mutation guard"
must_contain "$wrapper" 'dzn_mutation_verify_build "$root" "$sha"' "deployed build binding"
must_contain "$wrapper" 'dzn_mutation_verify_attestation "$attestation"' "attestation guard verification"
must_contain "$wrapper" 'dzn_mutation_export_database "$root" "$HOME/backups/sms-error-114"' "persistent verified database export"
must_contain "$wrapper" "sha256sum" "backup checksum"
must_contain "$wrapper" "StrictHostKeyChecking=yes" "pinned SSH"
if grep -Fq 'option get dzn_platform_build_id' "$wrapper"; then echo 'Wrapper must use the shared deployed-build guard, not a nonexistent option.' >&2; exit 1; fi
must_contain "$wrapper" "StrictHostKeyChecking=yes" "pinned SSH"
must_contain "$workflow" "workflow_dispatch:" "manual trigger"
must_contain "$workflow" "environment: production" "protected environment"
must_contain "$workflow" "RECOVER_SMS_ERROR_114" "confirm token"
must_contain "$workflow" "PURGE_ATTESTATION_TOKEN" "protected attestation secret"
must_contain "$workflow" 'DZN_MUTATION_ATTESTATION: ${{ secrets.PURGE_ATTESTATION_TOKEN }}' "attestation environment wiring"
must_contain "$workflow" '.results["booking.new.teacher"].route == "template_endpoint"' "template route assertion"
must_contain "$workflow" "sms-provider-error-114-recovery-contract.sh" "source contract gate"
must_contain "$workflow" "delnavazan-production-deploy" "deployment serialization"
must_contain "$workflow" 'main_sha="$(git rev-parse origin/main)"' "current main source identity"
must_contain "$workflow" 'if [[ "$MODE" == "report" ]]; then' "read-only report source branch"
must_contain "$workflow" 'test "$SOURCE_SHA" = "$main_sha"' "mutating source exact current main"
must_contain "$workflow" 'test "$SOURCE_SHA" = "$GITHUB_SHA"' "mutating source exact dispatched main"
must_contain "$workflow" 'git merge-base --is-ancestor "$COMMIT_SHA" "$main_sha"' "deployed build ancestor binding"
if grep -Fq 'git merge-base --is-ancestor "$SOURCE_SHA" origin/main' "$workflow"; then echo 'Mutating workflow must not accept a historical source ancestor.' >&2; exit 1; fi
must_contain "$payload" "dzn_sms114_is_exact_student_114" "exact student 114 evidence"
must_contain "$payload" "dzn_sms114_is_exact_rule_114" "exact rule 114 evidence"
must_contain "$payload" "lookalike_114_evidence_refused" "lookalike 114 refusal"
must_contain "$payload" "legacy_unverified_114_evidence_refused" "legacy unverified 114 refusal"
must_contain "$payload" "requeued_after_verified_sms_114_refusal" "verified recovery marker"
must_contain "$payload" "legacy_recovery_marker_requires_review" "legacy marker review refusal"
must_contain "$payload" "dzn_sms114_attempt_proves_non_acceptance" "positive prior-attempt non-acceptance proof"
must_contain "$payload" "prior_attempt_non_acceptance_unproven" "prior attempt non-acceptance refusal"
must_contain "$payload" "handed_off_evidence_present_do_not_requeue" "student acceptance evidence refusal"
must_contain "$payload" "candidate_scan_failed" "structured candidate scan read failure"
must_contain "$payload" "candidate_scan_incomplete" "structured incomplete candidate scan"
must_contain "$payload" "recovery_locked_read_failed" "locking read failure aborts batch"
must_contain "$payload" "dzn_sms114_safe_error_label" "allowlisted public diagnostic labels"
must_contain "$payload" "dzn_sms114_safe_event_key" "registered event or redacted output label"
must_contain "$payload" "dzn_sms114_safe_notification_kind" "registered notification kind or redacted label"
must_contain "$payload" "dzn_sms114_safe_channels" "registered channel or redacted label"
must_contain "$payload" "expected_detail" "expected audit detail retained internally for exact verification"
must_contain "$payload" "post_audit_verification_read_failed" "audit verification read failure aborts before commit"
must_contain "$payload" "post_audit_count_verification_failed" "audit count mismatch aborts before commit"
must_contain "$payload" "post_audit_evidence_verification_failed" "audit evidence mismatch aborts before commit"
must_contain "$payload" "prior_attempt_non_acceptance_unproven" "prior attempt proof"
must_contain "$payload" "multi_channel_rule_delivery_do_not_replay" "no multi-channel replay"
must_contain "$payload" "dzn_sms114_rule_attempts" "complete attempt history read"
must_contain "$payload" "FOR UPDATE" "locked attempt history read"
must_contain "$payload" "expired_since_report" "locked expiry revalidation"
must_contain "$payload" "evidence_changed_since_report" "locked evidence binding"
must_contain "$payload" "acceptance_history_do_not_requeue" "newer acceptance refusal"
must_contain "$payload" "dzn_sms114_parameter_contract" "corrected parameter contract binding"
must_contain "$payload" "dzn_sms114_attempt_history_digest" "attempt history fingerprint binding"
must_contain "$workflow" ".provider_acceptance_only == true" "acceptance assertion"
must_contain "$workflow" ".post_verification.duplicate_prevented == true" "duplicate assertion"
must_contain "$pr_gate" "sms-provider-error-114-recovery-contract.sh" "PR gate wiring"
must_contain "$pr_gate" "sms-provider-error-114-recovery-unit.php" "recovery behavioural unit gate wiring"
must_contain "$pr_gate" "run-sms-114-recovery-runtime.sh" "recovery two-connection runtime gate wiring"
must_contain "$agents" "sms-provider-error-114-recovery.sh" "AGENTS synchronization"
# Offline SSH argument-mapping regression: the wrapper must pass exactly eight non-empty
# Q+base64 operands after `bash -s --`, with no dummy operand shifting $1..$8.
tmp_args="$(mktemp -d)"
trap 'rm -rf "$tmp_args"' EXIT
cat > "$tmp_args/ssh" <<'SHIM'
#!/usr/bin/env bash
printf '%s\n' "$@" > "$SMS114_SSH_CAPTURE"
cat >/dev/null || true
exit 0
SHIM
chmod +x "$tmp_args/ssh"
sha_fixture="0123456789abcdef0123456789abcdef01234567"
PATH="$tmp_args:$PATH" PRODUCTION_SSH_USER=fixture PRODUCTION_SSH_PRIVATE_KEY_FILE=/dev/null PRODUCTION_KNOWN_HOSTS_FILE=/dev/null SMS114_SSH_CAPTURE="$tmp_args/capture-empty"   bash "$wrapper" report "$sha_fixture" >/dev/null
PATH="$tmp_args:$PATH" PRODUCTION_SSH_USER=fixture PRODUCTION_SSH_PRIVATE_KEY_FILE=/dev/null PRODUCTION_KNOWN_HOSTS_FILE=/dev/null SMS114_SSH_CAPTURE="$tmp_args/capture-space"   bash "$wrapper" report "$sha_fixture" "a b" "c d" >/dev/null
python3 - "$tmp_args/capture-empty" "$tmp_args/capture-space" "$sha_fixture" <<'PYCHECK'
import base64, sys
path, spaced, sha = sys.argv[1:4]
def after_dashdash(file):
    lines = open(file, encoding="utf-8").read().splitlines()
    return lines[lines.index("--") + 1:]
def decode(token):
    assert token.startswith("Q") and len(token) >= 1, "missing Q prefix"
    return base64.b64decode(token[1:] + "==="[:(-len(token[1:])) % 4]).decode("utf-8")
args = after_dashdash(path)
assert len(args) == 8, f"expected 8 ssh operands, got {len(args)}"
assert all(a.startswith("Q") for a in args), "every ssh operand must be Q+base64 and non-empty"
decoded = [decode(a) for a in args]
assert decoded[0] == "domains/delnavazan.com/public_html", decoded[0]
assert decoded[1] == "report" and decoded[2] == sha and decoded[3] == "" and decoded[4] == "" and decoded[5] == "none", decoded[:6]
assert decoded[6].startswith("PD9waHA"), "payload operand missing"
assert decoded[7].startswith("IyEvdXNyL2Jpbi"), "guard operand missing"
space_decoded = [decode(a) for a in after_dashdash(spaced)]
assert space_decoded[3] == "a b" and space_decoded[4] == "c d", "empty/spaced args must round-trip"
print("SMS 114 SSH operand mapping OK")
PYCHECK

if grep -Eq '^  (push|pull_request|schedule):' "$workflow"; then echo 'SMS recovery workflow must be workflow_dispatch only.' >&2; exit 1; fi
if grep -Eq 'environment:[[:space:]]*$' "$workflow"; then echo 'SMS recovery workflow must name production inline.' >&2; exit 1; fi
if grep -REn --include='sms-provider-error-114-recovery.php' --include='sms-provider-error-114-recovery.sh' --include='recover-sms-provider-error-114.yml' '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}' "$root/deployment" "$root/.github/workflows" >/dev/null; then echo 'SMS recovery tool must not contain raw email addresses.' >&2; exit 1; fi
echo 'SMS provider error 114 recovery contract passed'
