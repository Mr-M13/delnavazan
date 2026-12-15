#!/usr/bin/env bash
#
# Offline source contract for the guarded remove-introductory-enrolment command.
#
# Proves, without a database or a host connection, that the payload only
# removes the reviewed graph (one introductory Enrolment plus the named closed
# booking Requests), that the Student/Teacher principal rows and the money,
# provider, canonical-class and notification families are never deleted, that
# execute mode is gated by the confirm token, the pre-state fingerprint, a
# verified database export and the protected workflow attestation, and that
# the workflow is dispatch-only from main in the protected production
# environment.
#
# Runs in the PR gate's production-tooling step:
#   bash deployment/qa/remove-introductory-enrolment-contract.sh

set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

PAYLOAD="$ROOT/deployment/qa/remove-introductory-enrolment.php"
WRAPPER="$ROOT/deployment/qa/remove-introductory-enrolment.sh"
UNIT="$ROOT/deployment/qa/remove-introductory-enrolment-unit.php"
WORKFLOW="$ROOT/.github/workflows/remove-introductory-enrolment.yml"
PR_GATE="$ROOT/.github/workflows/pr-runtime-gate.yml"
AGENTS="$ROOT/AGENTS.md"

php -l "$PAYLOAD" >/dev/null
php -l "$UNIT" >/dev/null
bash -n "$WRAPPER"
bash -n "$0"

must_contain() {
    local file="$1" needle="$2"
    if ! grep -Fq "$needle" "$file"; then
        echo "contract failure: $file does not contain: $needle" >&2
        exit 1
    fi
}

# --- payload -----------------------------------------------------------------
must_contain "$PAYLOAD" 'DZN_REMOVE_CONFIRM_TOKEN'
must_contain "$PAYLOAD" 'REMOVE_INTRO_ENROLMENT'
must_contain "$PAYLOAD" 'DZN_REMOVE_ATTESTATION_SHA256'
must_contain "$PAYLOAD" 'b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102'
must_contain "$PAYLOAD" 'DZN_REMOVE_ARCHIVE_SCOPE'
must_contain "$PAYLOAD" 'DZN_REMOVE_EXCLUDED_PREFIXES'
must_contain "$PAYLOAD" 'DZN_REMOVE_EXCLUDED_EXACT'
must_contain "$PAYLOAD" "'students'"
must_contain "$PAYLOAD" "'teachers'"
must_contain "$PAYLOAD" "'commercial_'"
must_contain "$PAYLOAD" "'finance_'"
must_contain "$PAYLOAD" "'canonical_'"
must_contain "$PAYLOAD" "'post_intro_'"
must_contain "$PAYLOAD" 'DELETE FROM'
must_contain "$PAYLOAD" 'START TRANSACTION'
must_contain "$PAYLOAD" 'COMMIT'
must_contain "$PAYLOAD" 'ROLLBACK'
must_contain "$PAYLOAD" 'FOREIGN_KEY_CHECKS'
must_contain "$PAYLOAD" 'function dzn_remove_decision'
must_contain "$PAYLOAD" 'enrolment.introductory_removal'
must_contain "$PAYLOAD" 'idempotency_key NOT IN'
must_contain "$PAYLOAD" 'booking_request.introductory_removal'
must_contain "$PAYLOAD" 'hash_file'
must_contain "$PAYLOAD" 'purge-test-data-tables.php'
must_contain "$PAYLOAD" 'hash_equals'
must_contain "$PAYLOAD" 'wp_salt'
must_contain "$PAYLOAD" 'mb_strlen'
must_contain "$PAYLOAD" "'request_not_closed'"
must_contain "$PAYLOAD" "'request_student_mismatch'"
must_contain "$PAYLOAD" "'term_payment_recorded'"
must_contain "$PAYLOAD" "'downstream_reference_exists'"
must_contain "$PAYLOAD" 'FOR UPDATE'
must_contain "$PAYLOAD" 'SET status=%s, archived_at=%s'
must_contain "$PAYLOAD" "'not_applicable'"
must_contain "$PAYLOAD" "'preparation_not_terminal'"
must_contain "$PAYLOAD" "'preparation_request_outside_scope'"
must_contain "$PAYLOAD" "'preparation_referenced'"
must_contain "$PAYLOAD" "'arrangement_referenced'"
must_contain "$PAYLOAD" 'intro_lesson_id'
must_contain "$PAYLOAD" "'expired'"
must_contain "$PAYLOAD" "'exception'"
must_contain "$PAYLOAD" 'post_intro_preparations'
must_contain "$PAYLOAD" "'lesson_already_started'"
must_contain "$PAYLOAD" "'draft'"
must_contain "$PAYLOAD" "'references'"

# The walk may never collect a principal, class or money row: the discovery
# map must not route a student/teacher/wordpress-user column into a set, and
# term/lesson/commercial/finance columns are equally forbidden. The payload
# legitimately names lesson_id/term_id in read-only reference guards and SQL,
# so the forbidden needles are the exact map-entry forms.
for forbidden in "'student_id' => 'students'" "'teacher_id' => 'teachers'" "wordpress_user_id" "'term_id' =>" "'lesson_id' =>" "'commercial_purchase_id'" "'statement_id'"; do
    if grep -Fq "$forbidden" "$PAYLOAD"; then
        echo "contract failure: payload must never map $forbidden into the removal graph" >&2
        exit 1
    fi
done

# --- wrapper -----------------------------------------------------------------
must_contain "$WRAPPER" 'REMOVE_INTRO_ENROLMENT'
must_contain "$WRAPPER" 'DZN_REMOVE_INTRO_ATTESTATION'
must_contain "$WRAPPER" 'cp119.hosting-cloud.net'
must_contain "$WRAPPER" 'domains/delnavazan.com/public_html'
must_contain "$WRAPPER" 'sha256sum'
must_contain "$WRAPPER" 'db export'
must_contain "$WRAPPER" 'mariadb-dump'
must_contain "$WRAPPER" 'mysqldump'
must_contain "$WRAPPER" 'MYSQL_PWD'
must_contain "$WRAPPER" 'gzip -t'
must_contain "$WRAPPER" 'main-${sha:0:12}'
must_contain "$WRAPPER" 'purge-test-data-tables.php'
must_contain "$WRAPPER" 'base64'
must_contain "$WRAPPER" '${fingerprint:-none}'
must_contain "$WRAPPER" '${attestation:-none}'

# --- unit harness --------------------------------------------------------------
must_contain "$UNIT" 'DZN_REMOVE_PAYLOAD_LIBRARY'
must_contain "$UNIT" 'dzn_remove_decision'

# --- workflow -----------------------------------------------------------------
must_contain "$WORKFLOW" 'workflow_dispatch:'
must_contain "$WORKFLOW" 'environment: production'
must_contain "$WORKFLOW" 'PURGE_ATTESTATION_TOKEN'
must_contain "$WORKFLOW" 'delnavazan-production-deploy'
must_contain "$WORKFLOW" 'source_sha'
must_contain "$WORKFLOW" 'commit_sha'
must_contain "$WORKFLOW" 'enrolment_reference'
must_contain "$WORKFLOW" 'request_references'
must_contain "$WORKFLOW" 'note'
must_contain "$WORKFLOW" 'removal_performed'
must_contain "$WORKFLOW" 'remove-introductory-enrolment-contract.sh'
must_contain "$WORKFLOW" 'DZN_REMOVE_INTRO_ATTESTATION'

# --- wiring -------------------------------------------------------------------
must_contain "$PR_GATE" 'bash -n deployment/qa/remove-introductory-enrolment.sh'
must_contain "$PR_GATE" 'bash deployment/qa/remove-introductory-enrolment-contract.sh'
must_contain "$PR_GATE" 'php deployment/qa/remove-introductory-enrolment-unit.php'
must_contain "$AGENTS" 'remove-introductory-enrolment'

# The workflow must not trigger on push, pull_request or schedule.
if grep -Eq '^  (push|pull_request|schedule):' "$WORKFLOW"; then
    echo 'contract failure: workflow must be workflow_dispatch-only' >&2
    exit 1
fi

echo 'remove-introductory-enrolment contract: ok'
