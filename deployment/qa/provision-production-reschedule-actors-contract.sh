#!/usr/bin/env bash
# Offline source contract for the operator-only reschedule/replacement/calendar actor provisioning workflow.
set -Eeuo pipefail
root="$(cd "$(dirname "$BASH_SOURCE")/../.." && pwd)"
script="$root/deployment/qa/provision-production-reschedule-actors.sh"
payload="$root/deployment/qa/provision-production-reschedule-actors.php"
workflow="$root/.github/workflows/provision-production-reschedule-actors.yml"
unit="$root/deployment/qa/provision-production-reschedule-actors-unit.php"
evidence="$root/deployment/qa/provision-production-reschedule-actors-evidence.sh"
evidence_php="$root/deployment/qa/provision-production-reschedule-actors-evidence.php"
guard_unit="$root/deployment/qa/production-mutation-guard-unit.sh"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
for file in "$script" "$payload" "$workflow" "$unit" "$evidence" "$evidence_php" "$guard_unit"; do [[ -f "$file" ]] || fail "missing $file"; done
bash -n "$script" || fail 'reschedule actor provisioning shell syntax'
bash -n "$evidence" || fail 'reschedule actor evidence filter shell syntax'
bash -n "$guard_unit" || fail 'production mutation guard unit shell syntax'
php -l "$payload" >/dev/null || fail 'reschedule actor provisioning PHP syntax'
php -l "$unit" >/dev/null || fail 'reschedule actor provisioning unit PHP syntax'
php -l "$evidence_php" >/dev/null || fail 'reschedule actor provisioning evidence PHP syntax'
grep -Fq 'PROVISION_RESCHEDULE_ACTORS' "$script" || fail 'reschedule actor provisioning requires explicit confirmation'
grep -Fq 'SHA_RE' "$script" || fail 'reschedule actor provisioning requires an exact main SHA'
grep -Fq 'set -Eeuo pipefail' "$script" || fail 'reschedule actor provisioning must fail closed'
for needle in 'DZN_MUTATION_ATTESTATION' 'production-mutation-guard.sh' 'dzn_mutation_verify_build' 'dzn_mutation_verify_attestation' 'dzn_mutation_export_database'; do
  grep -Fq "$needle" "$script" || fail "reschedule actor provisioning script missing mutation guard boundary $needle"
done
att_line="$(grep -n '^dzn_mutation_verify_attestation "\$attestation"$' "$script" | head -1 | cut -d: -f1)"
build_line="$(grep -n '^dzn_mutation_verify_build "\$root" "\$sha"$' "$script" | head -1 | cut -d: -f1)"
export_line="$(grep -n '^dzn_mutation_export_database "\$root"' "$script" | head -1 | cut -d: -f1)"
eval_line="$(grep -n 'wp --path="\$root" eval' "$script" | head -1 | cut -d: -f1)"
[[ -n "$att_line" && -n "$build_line" && -n "$export_line" && -n "$eval_line" ]] || fail 'reschedule actor provisioning mutation sequence is incomplete'
(( att_line < build_line && build_line < export_line && export_line < eval_line )) || fail 'reschedule actor provisioning must verify attestation, then build/schema, then export backup, then run payload'
grep -Fq 'DZN_MUTATION_ATTESTATION: ${{ secrets.PURGE_ATTESTATION_TOKEN }}' "$workflow" || fail 'reschedule actor provisioning workflow must bind the protected mutation attestation secret'
grep -Fq '+refs/heads/main:refs/remotes/origin/main' "$workflow" || fail 'reschedule actor provisioning workflow must fetch the exact current main ref'
grep -Fq 'git rev-parse HEAD' "$workflow" || fail 'reschedule actor provisioning workflow must verify checked-out HEAD'
grep -Fq 'git rev-parse origin/main' "$workflow" || fail 'reschedule actor provisioning workflow must verify fetched origin/main'
grep -Fq 'base64' "$script" || fail 'reschedule actor provisioning payload transport missing'
grep -Fq 'eval(base64_decode' "$script" || fail 'reschedule actor provisioning payload evaluation missing'
grep -Fq 'RESCHEDULE_ACTORS_PROVISION=' "$script" || fail 'reschedule actor provisioning must emit sanitized JSON evidence even on refusal'
grep -Fq 'exit "$status"' "$script" || fail 'reschedule actor provisioning must propagate payload failure status'
for needle in \
  'dzn_reschedule_system_user_id' 'dzn_replacement_system_user_id' 'dzn_reschedule_calendar_system_user_id' \
  'dzn-reschedule-actor' 'dzn-replacement-actor' 'dzn-calendar-actor' \
  'dzn-reschedule-actor@dzn.invalid' 'dzn-replacement-actor@dzn.invalid' 'dzn-calendar-actor@dzn.invalid' \
  'dzn_manage_canonical_lesson_schedules' 'dzn_manage_canonical_lessons' 'dzn_manage_provider_integrations' \
  'manage_options' 'wp_insert_user' 'update_option' 'update_user_meta' 'dzn_service_actor' \
  'fixedBaselineCaps' 'level_0' "cap === 'subscriber'" 'subscriber_role_capability_drift' \
  'GET_LOCK' 'START TRANSACTION' 'COMMIT' 'ROLLBACK' 'wp_cache_flush' 'dedicated_actor_user_unusable' \
  'already_provisioned' 'verification_failed' 'refused' 'guard_rules_valid' 'actors_distinct' \
  'CONNECTION_ID' 'IS_USED_LOCK' 'reconnect_retries' 'information_schema.TABLES' 'InnoDB' \
  'transactional_storage_unavailable' 'database_connection_changed' 'commit_outcome_uncertain' \
  'rollback_outcome_uncertain' 'actor_guard_unavailable' 'actor_guard_verification_failed' \
  'wp_using_ext_object_cache' 'persistent_object_cache_unsupported'; do
  grep -Fq "$needle" "$payload" || fail "reschedule actor provisioning payload missing $needle"
done
for needle in 'RESCHEDULE_ACTORS_PROVISION=' 'PROVISION_EXIT_STATUS=' 'invalid_payload_output' 'json_decode' 'EVIDENCE_ERROR'; do
  grep -Fq "$needle" "$script" "$workflow" "$evidence_php" || fail "reschedule actor provisioning evidence missing $needle"
done
for needle in 'TRANSPORT_FAILURE=' 'confirmed_pre_connect' 'ambiguous_transport_failure'; do
  grep -Fq "$needle" "$evidence_php" || fail "reschedule actor provisioning transport classification missing $needle"
done
for forbidden in 'user delete' 'delete_user' 'wp_delete_user' 'wp_update_user' 'set_role' 'remove_cap' 'option delete' 'db query' 'maintenance-mode' 'plugin activate' 'plugin deactivate' 'wp_delete'; do
  if grep -Fq "$forbidden" "$script" "$payload"; then fail "reschedule actor provisioning must stay narrow: $forbidden"; fi
done
if grep -Eq 'echo .*user_login|echo .*user_email|json_encode\(.*user_login|json_encode\(.*user_email' "$payload"; then
  fail 'reschedule actor provisioning must not print user logins or emails'
fi
if grep -Fq 'hashFiles' "$workflow"; then fail 'reschedule actor provisioning evidence upload must not use hashFiles on runner.temp'; fi
for needle in 'reschedule-actors-provision-evidence.txt' 'if: always()' 'if-no-files-found: error' \
  'provision-production-reschedule-actors-evidence.sh' 'provision-production-reschedule-actors-evidence.php' 'php -l deployment/qa/provision-production-reschedule-actors-evidence.php' 'reschedule actor provisioning runtime' ; do
  if [[ "$needle" == 'reschedule actor provisioning runtime' ]]; then
    grep -Fq "$needle" "$root/.github/workflows/pr-runtime-gate.yml" || fail 'PR runtime gate must run the reschedule actor provisioning runtime'
  else
    grep -Fq "$needle" "$workflow" || fail "reschedule actor provisioning workflow missing $needle"
  fi
done
grep -Fq 'provision-production-reschedule-actors-unit.php' "$workflow" || fail 'reschedule actor provisioning workflow must run the offline behavioral unit'
grep -Fq 'production-mutation-guard-unit.sh' "$workflow" || fail 'reschedule actor provisioning workflow must run the guard unit'
grep -Fq 'workflow_dispatch' "$workflow" || fail 'reschedule actor provisioning workflow must be manual'
grep -Fq 'environment: production' "$workflow" || fail 'reschedule actor provisioning workflow must use the production environment'
grep -Fq 'refs/heads/main' "$workflow" || fail 'reschedule actor provisioning workflow must require main'
grep -Fq 'PROVISION_RESCHEDULE_ACTORS' "$workflow" || fail 'reschedule actor provisioning workflow must require confirmation'
grep -Fq 'group: delnavazan-production-deploy' "$workflow" || fail 'reschedule actor provisioning workflow must serialize with production deployment'
# The retired legacy replacement-actor workflow must not remain as a competing mutating path.
for retired in \
  "$root/.github/workflows/provision-production-replacement-actor.yml" \
  "$root/deployment/qa/provision-production-replacement-actor.sh" \
  "$root/deployment/qa/provision-production-replacement-actor.php" \
  "$root/deployment/qa/provision-production-replacement-actor-contract.sh"; do
  [[ ! -e "$retired" ]] || fail "legacy replacement-actor provisioning entry point still exists: $retired"
done
# Evidence validator checks: success requires closed outcome + validated backup proof; failures map to fixed codes.
success='{"status":"provisioned","reschedule_configured":true,"reschedule_valid":true,"replacement_configured":true,"replacement_valid":true,"calendar_configured":true,"calendar_valid":true,"actors_distinct":true,"guard_rules_valid":true,"changed":true}'
backup="MUTATION_BACKUP ok file=pre-x.sql.gz sha256=$(printf 'a%.0s' {1..64}) bytes=70000"
out="$(printf '%s\n' "RESCHEDULE_ACTORS_PROVISION=$success" "$backup" 'SECRET_TOKEN=do-not-upload' | bash "$evidence" 0)" || fail 'valid success evidence must validate'
printf '%s\n' "$out" | grep -Fq 'RESCHEDULE_ACTORS_PROVISION=' || fail 'evidence validator dropped outcome'
printf '%s\n' "$out" | grep -Fq "MUTATION_BACKUP ok sha256=$(printf 'a%.0s' {1..64}) bytes=70000" || fail 'evidence validator dropped sanitized backup proof'
if printf '%s\n' "$out" | grep -Fq 'do-not-upload' || printf '%s\n' "$out" | grep -Fq 'pre-x.sql.gz'; then fail 'evidence validator leaked raw/unlisted output'; fi
if printf '%s\n' 'MUTATION_BACKUP ok file=pre-x.sql.gz sha256=abc bytes=70000' | bash "$evidence" 0 >/dev/null 2>&1; then fail 'missing outcome must fail evidence validation'; fi
if printf '%s\n' "RESCHEDULE_ACTORS_PROVISION=$success" | bash "$evidence" 0 >/dev/null 2>&1; then fail 'missing backup proof must fail evidence validation'; fi
refusal_out="$(printf '%s\n' 'RESCHEDULE_ACTORS_PROVISION={"status":"refused","reason":"provisioning_lock_unavailable"}' | bash "$evidence" 1)" || fail 'valid refusal evidence must validate'
printf '%s\n' "$refusal_out" | grep -Fq 'PROVISION_EXIT_STATUS=1' || fail 'evidence validator dropped refusal status'
guard_out="$(printf '%s\n' 'FAIL  malicious do-not-upload' | bash "$evidence" 1)" || fail 'guard refusal evidence must validate'
printf '%s\n' "$guard_out" | grep -Fq 'GUARD_REFUSAL=other_failure' || fail 'guard refusal was not mapped to fixed code'
if printf '%s\n' "$guard_out" | grep -Fq 'do-not-upload'; then fail 'guard refusal leaked raw text'; fi
if printf '%s\n' 'unexpected secret do-not-upload' | bash "$evidence" 1 >/dev/null 2>&1; then fail 'missing failure evidence must fail validation'; fi
preconnect_out="$(printf '%s\n' 'ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out' | bash "$evidence" 255)" || fail 'confirmed pre-connect timeout must validate as closed transport evidence'
printf '%s\n' "$preconnect_out" | grep -Fq 'TRANSPORT_FAILURE=confirmed_pre_connect' || fail 'confirmed pre-connect classification missing'
if printf '%s\n' "$preconnect_out" | grep -Fq 'Connection timed out'; then fail 'confirmed pre-connect classification leaked raw SSH text'; fi
if printf '%s\n' "$preconnect_out" | grep -Fq 'EVIDENCE_ERROR='; then fail 'confirmed pre-connect classification must not emit an evidence error'; fi
if ambiguous_out="$(printf '%s\n' 'kex_exchange_identification: read: Connection reset by peer' | bash "$evidence" 255)"; then fail 'ambiguous transport failure must not validate'; fi
printf '%s\n' "$ambiguous_out" | grep -Fq 'TRANSPORT_FAILURE=ambiguous_transport_failure' || fail 'ambiguous transport classification missing'
printf '%s\n' "$ambiguous_out" | grep -Fq 'EVIDENCE_ERROR=missing_failure_evidence' || fail 'ambiguous transport failure must remain missing/invalid failure evidence'
if printf '%s\n' "$ambiguous_out" | grep -Fq 'Connection reset'; then fail 'ambiguous transport classification leaked raw SSH text'; fi
if mixed_out="$(printf '%s\n' 'ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out' 'remote-secret do-not-upload' | bash "$evidence" 255)"; then fail 'mixed/unclassified transport output must not be confirmed pre-connect'; fi
printf '%s\n' "$mixed_out" | grep -Fq 'TRANSPORT_FAILURE=ambiguous_transport_failure' || fail 'mixed transport output must classify as ambiguous'
if printf '%s\n' "$mixed_out" | grep -Fq 'do-not-upload'; then fail 'mixed transport classification leaked raw output'; fi
# Synthetic attestation transport test: token stays out of SSH argv/logs/artifacts and is sent on stdin.
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/bin"
cat > "$tmp/bin/ssh" <<'STUB'
#!/usr/bin/env bash
printf '%s\n' "$@" > "$DZN_TEST_SSH_ARGS"
cat > "$DZN_TEST_SSH_STDIN"
exit 0
STUB
chmod 700 "$tmp/bin/ssh"
synthetic='SYNTHETIC-ATTESTATION-TOKEN-DO-NOT-USE'
sha='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'
DZN_TEST_SSH_ARGS="$tmp/args" DZN_TEST_SSH_STDIN="$tmp/stdin" PATH="$tmp/bin:$PATH" \
  PRODUCTION_SSH_USER=tester DZN_MUTATION_ATTESTATION="$synthetic" \
  bash "$script" "$sha" PROVISION_RESCHEDULE_ACTORS >"$tmp/out" 2>"$tmp/err" || fail 'synthetic wrapper transport failed'
if grep -Fq "$synthetic" "$tmp/args" "$tmp/out" "$tmp/err"; then fail 'attestation token leaked into SSH argv/logs'; fi
synthetic_b64="$(printf '%s' "$synthetic" | base64 | tr -d '\n')"
[[ "$(head -n 1 "$tmp/stdin")" == "$synthetic_b64" ]] || fail 'attestation token not transported on SSH stdin'
if grep -Fq "$synthetic_b64" "$tmp/args" "$tmp/out" "$tmp/err"; then fail 'encoded attestation leaked into SSH argv/logs'; fi
grep -Fq 'source /dev/stdin' "$tmp/args" || fail 'SSH stdin bootstrap missing'
# Runtime proof runner must contain strict positive/negative connection-loss marker checks.
runtime="$root/platform/runtime/bin/run-reschedule-actor-provisioning-runtime.sh"
runtime_php="$root/platform/tests/reschedule-actor-provisioning-runtime.php"
for needle in 'marker_valid' 'marker_negative_evidence' 'DZN_RESCHEDULE_ACTOR_CONNECTION_LOSS_INJECTION' 'connection_loss_verify' 'authority' 'unreached' 'rollback_outcome_uncertain' 'forged_success'; do
  if [[ "$needle" == 'DZN_RESCHEDULE_ACTOR_CONNECTION_LOSS_INJECTION' || "$needle" == 'connection_loss_verify' || "$needle" == 'authority' ]]; then
    grep -Fq "$needle" "$runtime" || fail "runtime runner missing $needle"
  else
    grep -Fq "$needle" "$runtime" || fail "runtime runner missing $needle"
  fi
done
grep -Fq 'DZN_RESCHEDULE_ACTOR_CONNECTION_LOSS_INJECTION' "$runtime_php" || fail 'runtime fixture missing injection mode'
echo 'reschedule actor provisioning contract: PASS'
