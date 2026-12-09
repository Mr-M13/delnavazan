#!/usr/bin/env bash
# Offline source contract for the ENR11 course-repair command.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
payload="$root/deployment/qa/enr11-repair.php"
wrapper="$root/deployment/qa/enr11-repair.sh"
workflow="$root/.github/workflows/enr11-course-repair.yml"
agents="$root/AGENTS.md"
pr_gate="$root/.github/workflows/pr-runtime-gate.yml"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }

for file in "$payload" "$wrapper" "$workflow" "$agents" "$pr_gate"; do
  [[ -f "$file" ]] || fail "missing $file"
done

php -l "$payload" >/dev/null || fail 'the payload does not parse'
bash -n "$wrapper" || fail 'the wrapper does not parse'
bash -n "$0" || fail 'this contract does not parse'

must_contain(){
  local file="$1" needle="$2" message="$3"
  grep -Fq -- "$needle" "$file" || fail "$message"
}

must_not_contain_regex(){
  local file="$1" pattern="$2" message="$3"
  if grep -Eqi -- "$pattern" "$file"; then fail "$message"; fi
}

# The command is pinned to exactly one preparation and one Course change.
for needle in \
  "ENR11_PREPARATION_UID = '01M91W32C8G59SVZPXDH8813MT'" \
  'ENR11_ARRANGEMENT_ID = 13' \
  'ENR11_ENROLMENT_ID = 11' \
  'ENR11_FROM_COURSE = 31' \
  'ENR11_TO_COURSE = 32' \
  "ENR11_CONFIRM = 'REPAIR_ENR11_COURSE'" \
  "ENR11_IDEMPOTENCY = 'enr11-course-repair-v1'" \
  'AdministratorCourseRepairService' \
  'hash_equals' \
  "hash_file('sha256'" \
  '65536' \
  'post_verification' \
  'arrangement_course_is_target' \
  'enrolment_course_is_target' \
  'preparation_arrangement_linked' \
  'preparation_enrolment_linked' \
  'no_offer' \
  'no_terms' \
  'no_lessons' \
  'audit_recorded' \
  'dzn_platform_audit_events' \
  'repair_performed'; do
  must_contain "$payload" "$needle" "the payload is missing: $needle"
done

# The payload must fail closed on every guard and must never delete data.
for needle in \
  'arrangement_matches_enrolment_course' \
  "\$state['offer_id'] === 0" \
  "\$state['term_count'] === 0" \
  "\$state['lesson_count'] === 0" \
  "prepared" \
  "checkout_pending" \
  "'standard'" \
  "'introductory'" \
  'source_instrument_id' \
  'standard_instrument_id'; do
  must_contain "$payload" "$needle" "the payload is missing guard: $needle"
done

# The preparation may not yet carry the arrangement/enrolment links, so the payload must
# resolve them through the accepted family and cross-check the pinned targets.
for needle in \
  'proposal_family_id = %d' \
  'accepted_service_arrangement_id = %d' \
  'arrangement_ambiguous' \
  'enrolment_ambiguous' \
  'target_mismatch' \
  '$arrangementId !== ENR11_ARRANGEMENT_ID' \
  '$enrolmentId !== ENR11_ENROLMENT_ID'; do
  must_contain "$payload" "$needle" "the payload is missing target resolution: $needle"
done

must_not_contain_regex "$payload" 'DELETE[[:space:]]+FROM' 'the payload must not delete rows'
must_not_contain_regex "$payload" 'TRUNCATE[[:space:]]+TABLE' 'the payload must not truncate tables'
must_not_contain_regex "$payload" 'DROP[[:space:]]+TABLE' 'the payload must not drop tables'

# The wrapper must require the attestation, take a verified backup and use the
# protected SSH path.
for needle in \
  'DZN_ENR11_ATTESTATION' \
  'REPAIR_ENR11_COURSE' \
  'PRODUCTION_SSH_USER' \
  'sha256sum' \
  'wp --path="$root" --skip-plugins --skip-themes db export' \
  'mariadb-dump' \
  'mysqldump' \
  'MYSQL_PWD' \
  'config get DB_NAME' \
  'gzip -t' \
  'main-${sha:0:12}' \
  'pre-enr11-repair-' \
  'backups/enr11-course-repair' \
  '65536'; do
  must_contain "$wrapper" "$needle" "the wrapper is missing: $needle"
done

# The workflow must be dispatch-only, protected and bound to the exact SHA.
for needle in \
  'workflow_dispatch' \
  'source_sha' \
  'commit_sha' \
  'preparation_uid' \
  'REPAIR_ENR11_COURSE' \
  'PURGE_ATTESTATION_TOKEN' \
  'environment: production' \
  'concurrency' \
  'enr11-repair-contract.sh' \
  'enr11-repair.sh' \
  'merge-base --is-ancestor' \
  'post_verification'; do
  must_contain "$workflow" "$needle" "the workflow is missing: $needle"
done

must_not_contain_regex "$workflow" '^  (push|pull_request|schedule):' 'the workflow must be workflow_dispatch-only'
must_not_contain_regex "$workflow" '^    environment:[[:space:]]*$' 'the workflow must name the production environment'

# The PR gate must run this contract, and AGENTS.md must document the command.
must_contain "$pr_gate" 'enr11-repair-contract.sh' 'the PR gate does not run the ENR11 contract'
must_contain "$agents" 'enr11-repair.sh' 'AGENTS.md does not document the ENR11 command'
must_contain "$agents" 'REPAIR_ENR11_COURSE' 'AGENTS.md does not document the ENR11 confirm token'

# No fixture may contain a real email address.
for file in "$payload" "$wrapper" "$workflow"; do
  must_not_contain_regex "$file" '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}' "a real email address is present in $file"
done

printf 'OK  ENR11 course-repair source contract\n'
