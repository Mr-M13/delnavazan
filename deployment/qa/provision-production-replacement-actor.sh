#!/usr/bin/env bash
# One-time, audited provisioning of the replacement issuer from the existing reschedule actor.
set -Eeuo pipefail

readonly HOST="cp119.hosting-cloud.net"
readonly ROOT_REL="domains/delnavazan.com/public_html"
readonly SHA_RE='^[0-9a-f]{40}$'
readonly PHP_FILE="$(cd "$(dirname "$BASH_SOURCE")" && pwd)/provision-production-replacement-actor.php"
readonly GUARD_FILE="$(cd "$(dirname "$BASH_SOURCE")" && pwd)/production-mutation-guard.sh"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
[[ $# == 2 && "$1" =~ $SHA_RE && "$2" == 'PROVISION' ]] || fail 'usage: provision-production-replacement-actor.sh <full-current-main-sha> PROVISION'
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
dzn_mutation_export_database "$root" "$HOME/backups/replacement-actor-provision" 'replacement-actor-provision'
state="$(wp --path="$root" eval "eval(base64_decode('$code'));")"
printf 'REPLACEMENT_ACTOR_PROVISION=%s\n' "$state"
REMOTE
