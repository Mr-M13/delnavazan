#!/usr/bin/env bash
# Read-only post-intro enrolment diagnosis.
#
# Prints the recorded post-intro recovery surface for one Enrolment (ENR
# reference) or one booking request (numeric id). It never writes, never takes
# a backup and never requires a confirm token. Only the workflow-dispatch-only
# diagnose-post-intro-enrolment.yml may run it.
set -Eeuo pipefail

readonly HOST="cp119.hosting-cloud.net"
readonly ROOT_REL="domains/delnavazan.com/public_html"
readonly SHA_RE='^[0-9a-f]{40}$'
readonly ENR_RE='^(ENR-?[0-9]{6}|none)$'
readonly REQ_ID_RE='^([0-9]+|none)$'
readonly JOB_ID_RE='^([1-9][0-9]*|none)$'
readonly QA_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }

usage() {
  cat >&2 <<EOF
usage:
  bash deployment/qa/diagnose-post-intro-enrolment.sh <full-current-main-sha> <enrolment-reference-or-none> <request-id-or-none> <activation-job-id-or-none>
EOF
  exit 64
}

[[ $# == 4 ]] || usage
sha="$1"; enrolment_ref="$2"; request_id="$3"; job_id="$4"

[[ -f "$QA_DIR/diagnose-post-intro-enrolment.php" ]] || fail 'diagnostic payload is missing'
[[ "$sha" =~ $SHA_RE ]] || fail 'first argument must be the full 40-character current main SHA'
[[ "$enrolment_ref" =~ $ENR_RE ]] || fail 'enrolment reference must look like ENR000018 or none'
[[ "$request_id" =~ $REQ_ID_RE ]] || fail 'request id must be numeric or none'
[[ "$job_id" =~ $JOB_ID_RE ]] || fail 'activation job id must be numeric or none'
[[ "$enrolment_ref" != 'none' || "$request_id" != 'none' || "$job_id" != 'none' ]] || fail 'provide an enrolment reference, a request id or an activation job id'
: "${PRODUCTION_SSH_USER:?Set the protected production SSH user}"
[[ "$PRODUCTION_SSH_USER" =~ ^[A-Za-z0-9._-]+$ ]] || fail 'SSH username contains unsupported characters'

bundle="$(tar -czf - -C "$QA_DIR" diagnose-post-intro-enrolment.php | base64 | tr -d '\n')"
[[ -n "$bundle" ]] || fail 'payload bundle is empty'

ssh -T "${PRODUCTION_SSH_USER}@${HOST}" bash -s -- \
  "$ROOT_REL" "$bundle" "$sha" "$enrolment_ref" "$request_id" "$job_id" <<'REMOTE'
set -Eeuo pipefail
root_rel="$1"; bundle="$2"; sha="$3"; enrolment_ref="$4"; request_id="$5"; job_id="$6"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }

[[ "$root_rel" == domains/delnavazan.com/public_html ]] || fail 'invalid diagnostic target'
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || fail 'invalid source SHA'
root="$HOME/$root_rel"
[[ -f "$root/wp-load.php" && -f "$root/wp-config.php" ]] || fail 'expected WordPress root is unavailable'
command -v wp >/dev/null || fail 'WP-CLI is required'

build="$(wp --path="$root" eval 'echo defined("DZN_PLATFORM_BUILD_ID") ? DZN_PLATFORM_BUILD_ID : "";')"
[[ "$build" == "main-${sha:0:12}" ]] || fail "deployed build identity ($build) does not match main-${sha:0:12}"

tmp="$(mktemp -d)"
cleanup(){ rm -rf "$tmp"; }
trap cleanup EXIT
printf '%s' "$bundle" | base64 -d | tar -xzf - -C "$tmp"
[[ -f "$tmp/diagnose-post-intro-enrolment.php" ]] || fail 'payload extraction failed'

wp --path="$root" eval-file "$tmp/diagnose-post-intro-enrolment.php" "$enrolment_ref" "$request_id" "$job_id"
REMOTE
