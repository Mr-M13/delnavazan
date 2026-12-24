#!/usr/bin/env bash
set -Eeuo pipefail
root="$(cd "$(dirname "$BASH_SOURCE")/../.." && pwd)"
script="$root/deployment/qa/production-calendar-job-recovery.sh"
payload="$root/deployment/qa/production-calendar-job-recovery.php"
workflow="$root/.github/workflows/recover-production-calendar-job.yml"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
for file in "$script" "$payload" "$workflow"; do [[ -f "$file" ]] || fail "missing $file"; done
bash -n "$script" || fail 'recovery script shell syntax'
php -l "$payload" >/dev/null || fail 'recovery PHP syntax'
grep -Fq 'RECOVER' "$script" || fail 'recovery requires explicit confirmation'
grep -Fq 'SHA_RE' "$script" || fail 'recovery requires an exact main SHA'
for needle in 'DZN_MUTATION_ATTESTATION' 'production-mutation-guard.sh' 'dzn_mutation_verify_build' 'dzn_mutation_verify_attestation' 'dzn_mutation_export_database'; do
  grep -Fq "$needle" "$script" || fail "recovery script missing mutation guard boundary $needle"
done
grep -Fq 'DZN_MUTATION_ATTESTATION: ${{ secrets.PURGE_ATTESTATION_TOKEN }}' "$workflow" || fail 'recovery workflow must bind the protected mutation attestation secret'
grep -Fq 'DZN_CALENDAR_JOB_ID' "$script" "$payload" || fail 'recovery must bind one job id'
for needle in 'job_not_failed' 'proposal_not_accepted' 'target_schedule_not_current' 'requeue_conflict' 'dispatchJob' 'GoogleCalendarProjectionWorker' 'meeting_join_present' 'do_action(\Delnavazan\Platform\Integrations\GoogleCalendarProjectionWorker::HOOK)' 'projection_worker_hook_unavailable'; do
  grep -Fq "$needle" "$payload" || fail "recovery payload missing $needle"
done
if grep -Fq 'GoogleCalendarProjectionWorker::run()' "$payload"; then fail 'recovery must invoke the instrumented worker hook'; fi
for forbidden in 'user create' 'user delete' 'option delete' 'db query' 'wp_insert' 'wp_update' 'wp_delete' 'maintenance-mode' 'plugin activate' 'plugin deactivate'; do
  if grep -Fq "$forbidden" "$script" "$payload"; then fail "recovery must stay narrow: $forbidden"; fi
done
grep -Fq 'workflow_dispatch' "$workflow" || fail 'recovery workflow must be manual'
grep -Fq 'environment: production' "$workflow" || fail 'recovery workflow must use production environment'
grep -Fq 'refs/heads/main' "$workflow" || fail 'recovery workflow must require main'
grep -Fq 'RECOVER' "$workflow" || fail 'recovery workflow must require confirmation'
if grep -Fq 'dispatch_error_hint' "$payload"; then fail 'recovery must not emit character-filtered free-text hints'; fi
if grep -Fq '| tee' "$workflow"; then fail 'recovery workflow must not tee output to Actions logs'; fi
grep -Fq '> "$RUNNER_TEMP/calendar-job-recovery.txt"' "$workflow" || fail 'recovery workflow must write artifact-only output'
grep -Fq 'retention-days: 7' "$workflow" || fail 'recovery artifact must set explicit short retention'
echo 'calendar job recovery contract: PASS'
