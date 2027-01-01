#!/usr/bin/env bash
# Offline source contract for the operator-only reschedule/replacement/calendar actor provisioning workflow.
set -Eeuo pipefail
root="$(cd "$(dirname "$BASH_SOURCE")/../.." && pwd)"
script="$root/deployment/qa/provision-production-reschedule-actors.sh"
payload="$root/deployment/qa/provision-production-reschedule-actors.php"
workflow="$root/.github/workflows/provision-production-reschedule-actors.yml"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
unit="$root/deployment/qa/provision-production-reschedule-actors-unit.php"
for file in "$script" "$payload" "$workflow" "$unit"; do [[ -f "$file" ]] || fail "missing $file"; done
php -l "$unit" >/dev/null || fail 'reschedule actor provisioning unit PHP syntax'
bash -n "$script" || fail 'reschedule actor provisioning shell syntax'
php -l "$payload" >/dev/null || fail 'reschedule actor provisioning PHP syntax'
grep -Fq 'PROVISION_RESCHEDULE_ACTORS' "$script" || fail 'reschedule actor provisioning requires explicit confirmation'
grep -Fq 'SHA_RE' "$script" || fail 'reschedule actor provisioning requires an exact main SHA'
for needle in 'DZN_MUTATION_ATTESTATION' 'production-mutation-guard.sh' 'dzn_mutation_verify_build' 'dzn_mutation_verify_attestation' 'dzn_mutation_export_database'; do
  grep -Fq "$needle" "$script" || fail "reschedule actor provisioning script missing mutation guard boundary $needle"
done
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
  'already_provisioned' 'verification_failed' 'refused' 'guard_rules_valid' 'actors_distinct'; do
  grep -Fq "$needle" "$payload" || fail "reschedule actor provisioning payload missing $needle"
done
for forbidden in 'user delete' 'delete_user' 'wp_delete_user' 'wp_update_user' 'set_role' 'remove_cap' 'option delete' 'db query' 'maintenance-mode' 'plugin activate' 'plugin deactivate' 'wp_delete'; do
  if grep -Fq "$forbidden" "$script" "$payload"; then fail "reschedule actor provisioning must stay narrow: $forbidden"; fi
done
if grep -Eq 'echo .*user_login|echo .*user_email|json_encode\(.*user_login|json_encode\(.*user_email' "$payload"; then
  fail 'reschedule actor provisioning must not print user logins or emails'
fi
grep -Fq 'workflow_dispatch' "$workflow" || fail 'reschedule actor provisioning workflow must be manual'
grep -Fq 'environment: production' "$workflow" || fail 'reschedule actor provisioning workflow must use the production environment'
grep -Fq 'refs/heads/main' "$workflow" || fail 'reschedule actor provisioning workflow must require main'
grep -Fq 'PROVISION_RESCHEDULE_ACTORS' "$workflow" || fail 'reschedule actor provisioning workflow must require confirmation'
grep -Fq 'group: delnavazan-production-deploy' "$workflow" || fail 'reschedule actor provisioning workflow must serialize with production deployment'
grep -Fq 'provision-production-reschedule-actors-unit.php' "$workflow" || fail 'reschedule actor provisioning workflow must run the offline behavioral unit'
echo 'reschedule actor provisioning contract: PASS'
