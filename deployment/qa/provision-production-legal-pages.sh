#!/usr/bin/env bash
# Guarded one-shot: create/refresh the five legal-policy pages as drafts.
# This script never publishes a policy and never overwrites a published page.
set -Eeuo pipefail

readonly HOST="cp119.hosting-cloud.net"
readonly ROOT_REL="domains/delnavazan.com/public_html"
readonly SHA_RE='^[0-9a-f]{40}$'
readonly CONFIRM_VALUE='PROVISION_LEGAL_DRAFTS'
readonly PHP_FILE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/provision-production-legal-pages.php"
readonly GUARD_FILE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/production-mutation-guard.sh"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
[[ $# == 2 && "$1" =~ $SHA_RE && "$2" == "$CONFIRM_VALUE" ]] || fail "usage: provision-production-legal-pages.sh <full-current-main-sha> $CONFIRM_VALUE"
: "${PRODUCTION_SSH_USER:?Set the protected production SSH user}"
: "${DZN_MUTATION_ATTESTATION:?Set the protected workflow attestation token; direct provisioning is refused}"
[[ "$PRODUCTION_SSH_USER" =~ ^[A-Za-z0-9._-]+$ ]] || fail 'SSH username contains unsupported characters'
[[ -f "$PHP_FILE" ]] || fail 'provisioning PHP payload is missing'
[[ -f "$GUARD_FILE" ]] || fail 'mutation guard is missing'

code="$(tail -n +2 "$PHP_FILE" | base64 | tr -d '\n')"
[[ -n "$code" ]] || fail 'provisioning PHP payload is empty'
guard_b64="$(base64 < "$GUARD_FILE" | tr -d '\n')"
[[ -n "$guard_b64" ]] || fail 'mutation guard transport is empty'

ssh -T "${PRODUCTION_SSH_USER}@${HOST}" bash -s -- "$ROOT_REL" "$guard_b64" "$code" "$1" "$DZN_MUTATION_ATTESTATION" <<'REMOTE'
set -Eeuo pipefail
root_rel="$1"
guard_b64="$2"
code="$3"
sha="$4"
attestation="$5"
[[ "$root_rel" == domains/delnavazan.com/public_html ]] || { echo 'FAIL invalid provisioning target' >&2; exit 1; }
root="$HOME/$root_rel"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
printf '%s' "$guard_b64" | base64 -d > "$tmp/guard.sh"
source "$tmp/guard.sh"
dzn_mutation_verify_build "$root" "$sha"
dzn_mutation_verify_attestation "$attestation"
dzn_mutation_export_database "$root" "$HOME/backups/legal-draft-provision" 'legal-draft-provision'
wp --path="$root" eval "eval(base64_decode('$code'));"
REMOTE
