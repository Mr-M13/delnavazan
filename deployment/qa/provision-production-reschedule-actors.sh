#!/usr/bin/env bash
# Operator-only, audited least-privilege provisioning/rebinding of the reschedule, replacement and
# calendar system actors. Creates dedicated subscriber service users and rebinds the three actor
# options; never modifies, demotes or deletes existing accounts.
set -Eeuo pipefail

readonly HOST="cp119.hosting-cloud.net"
readonly ROOT_REL="domains/delnavazan.com/public_html"
readonly SHA_RE='^[0-9a-f]{40}$'
readonly PHP_FILE="$(cd "$(dirname "$BASH_SOURCE")" && pwd)/provision-production-reschedule-actors.php"
readonly GUARD_FILE="$(cd "$(dirname "$BASH_SOURCE")" && pwd)/production-mutation-guard.sh"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
[[ $# == 2 && "$1" =~ $SHA_RE && "$2" == 'PROVISION_RESCHEDULE_ACTORS' ]] || fail 'usage: provision-production-reschedule-actors.sh <full-current-main-sha> PROVISION_RESCHEDULE_ACTORS'
: "${PRODUCTION_SSH_USER:?Set the protected production SSH user}"
: "${DZN_MUTATION_ATTESTATION:?Set the protected workflow attestation token; direct provisioning is refused}"
[[ "$PRODUCTION_SSH_USER" =~ ^[A-Za-z0-9._-]+$ ]] || fail 'SSH username contains unsupported characters'
[[ -f "$PHP_FILE" ]] || fail 'reschedule actor provisioning PHP payload is missing'
[[ -f "$GUARD_FILE" ]] || fail 'mutation guard is missing'

code="$(tail -n +2 "$PHP_FILE" | base64 | tr -d '\n')"
[[ -n "$code" ]] || fail 'reschedule actor provisioning payload is empty'
guard_b64="$(base64 < "$GUARD_FILE" | tr -d '\n')"
[[ -n "$guard_b64" ]] || fail 'mutation guard transport is empty'
attestation_b64="$(printf '%s' "$DZN_MUTATION_ATTESTATION" | base64 | tr -d '\n')"
[[ -n "$attestation_b64" ]] || fail 'protected mutation attestation transport is empty'
remote_command="bash -c 'set -Eeuo pipefail; IFS= read -r attestation_b64; source /dev/stdin' bash '$ROOT_REL' '$guard_b64' '$code' '$1'"

{
  printf '%s\n' "$attestation_b64"
  cat <<'REMOTE'
set -Eeuo pipefail
root_rel="$1"
guard_b64="$2"
code="$3"
sha="$4"
[[ "$root_rel" == domains/delnavazan.com/public_html ]] || { echo 'FAIL invalid provisioning target' >&2; exit 1; }
root="$HOME/$root_rel"
attestation="$(printf '%s' "$attestation_b64" | base64 -d)"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
printf '%s' "$guard_b64" | base64 -d > "$tmp/guard.sh"
source "$tmp/guard.sh"
dzn_mutation_verify_attestation "$attestation"
dzn_mutation_verify_build "$root" "$sha"
dzn_mutation_export_database "$root" "$HOME/backups/reschedule-actors-provision" 'reschedule-actors-provision'
set +e
state="$(wp --path="$root" eval "eval(base64_decode('$code'));")"
status=$?
set -e
normalized="$(printf '%s' "$state" | php -r '
$raw=stream_get_contents(STDIN);
try{$d=json_decode($raw,true,512,JSON_THROW_ON_ERROR);}catch(Throwable$e){exit(1);}
if(!is_array($d)||array_is_list($d)||!isset($d["status"])||!is_string($d["status"]))exit(1);
echo json_encode($d,JSON_UNESCAPED_SLASHES);
' 2>/dev/null)" || normalized=''
if [[ -z "$normalized" ]]; then
  normalized='{"status":"refused","reason":"invalid_payload_output"}'
  status=1
fi
printf 'RESCHEDULE_ACTORS_PROVISION=%s\n' "$normalized"
exit "$status"
REMOTE
} | ssh -T "${PRODUCTION_SSH_USER}@${HOST}" "$remote_command"
