#!/usr/bin/env bash
# Guarded SMS error 114 report, verification and recovery command. Never run directly by a session.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
payload="$root/deployment/qa/sms-provider-error-114-recovery.php"
guard="$root/deployment/qa/production-mutation-guard.sh"
host="cp119.hosting-cloud.net"
root_rel="domains/delnavazan.com/public_html"
usage="usage: sms-provider-error-114-recovery.sh <report|test|recover> <commit_sha> [confirm] [fingerprint]"
[[ -f "$payload" && -f "$guard" ]] || { echo "Missing recovery payload or shared mutation guard" >&2; exit 1; }
mode="${1:-}"; commit_sha="${2:-}"; confirm="${3:-}"; fingerprint="${4:-}"
[[ "$mode" =~ ^(report|test|recover)$ ]] || { echo "$usage" >&2; exit 1; }
[[ "$commit_sha" =~ ^[0-9a-f]{40}$ ]] || { echo "commit_sha must be a 40-character SHA" >&2; exit 1; }
attestation="none"
if [[ "$mode" == "recover" ]]; then
  [[ "$confirm" == "RECOVER_SMS_ERROR_114" ]] || { echo "confirm token mismatch" >&2; exit 1; }
  [[ "$fingerprint" =~ ^[0-9a-f]{64}$ ]] || { echo "fingerprint required" >&2; exit 1; }
  : "${DZN_MUTATION_ATTESTATION:?Set the protected workflow attestation token; direct recovery is refused}"
  attestation="$DZN_MUTATION_ATTESTATION"
elif [[ "$mode" == "test" ]]; then
  [[ "$confirm" == "RECOVER_SMS_ERROR_114" ]] || { echo "confirm token mismatch" >&2; exit 1; }
  : "${DZN_MUTATION_ATTESTATION:?Set the protected workflow attestation token; direct test is refused}"
  attestation="$DZN_MUTATION_ATTESTATION"
fi
: "${PRODUCTION_SSH_USER:?production SSH user required}"
PRODUCTION_SSH_PRIVATE_KEY_FILE="${PRODUCTION_SSH_PRIVATE_KEY_FILE:-$HOME/.ssh/production_key}"
PRODUCTION_KNOWN_HOSTS_FILE="${PRODUCTION_KNOWN_HOSTS_FILE:-$HOME/.ssh/known_hosts}"
payload_b64="$(base64 < "$payload" | tr -d '\n')"
guard_b64="$(base64 < "$guard" | tr -d '\n')"
ssh_opts=(-F /dev/null -i "$PRODUCTION_SSH_PRIVATE_KEY_FILE" -o UserKnownHostsFile="$PRODUCTION_KNOWN_HOSTS_FILE" -o StrictHostKeyChecking=yes -o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=3 -o IdentitiesOnly=yes)
encode_arg() { printf 'Q%s' "$(printf '%s' "$1" | base64 | tr -d '\n')"; }
ssh "${ssh_opts[@]}" "$PRODUCTION_SSH_USER@$host" bash -s -- "dzn-sms114" "$(encode_arg "$root_rel")" "$(encode_arg "$mode")" "$(encode_arg "$commit_sha")" "$(encode_arg "$confirm")" "$(encode_arg "$fingerprint")" "$(encode_arg "$attestation")" "$(encode_arg "$payload_b64")" "$(encode_arg "$guard_b64")" <<'REMOTE'
set -Eeuo pipefail
decode_arg() { printf '%s' "${1#Q}" | base64 -d; }
root_rel="$(decode_arg "$1")"; mode="$(decode_arg "$2")"; sha="$(decode_arg "$3")"; confirm="$(decode_arg "$4")"; fingerprint="$(decode_arg "$5")"; attestation="$(decode_arg "$6")"; payload_b64="$(decode_arg "$7")"; guard_b64="$(decode_arg "$8")"
root="/home/$USER/$root_rel"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
printf '%s' "$guard_b64" | base64 -d > "$tmp/production-mutation-guard.sh"
# shellcheck source=/dev/null
source "$tmp/production-mutation-guard.sh"
dzn_mutation_verify_build "$root" "$sha"
if [[ "$mode" != "report" ]]; then
  dzn_mutation_verify_attestation "$attestation"
fi
printf '%s' "$payload_b64" | base64 -d > "$tmp/sms-provider-error-114-recovery.php"
backup_sha="none"
if [[ "$mode" == "recover" ]]; then
  dzn_mutation_export_database "$root" "$HOME/backups/sms-error-114" "sms114-recovery"
  latest="$(ls -1t "$HOME/backups/sms-error-114"/pre-sms114-recovery-*.sql.gz | head -n 1)"
  backup_sha="$(sha256sum "$latest" | awk '{print $1}')"
  [[ "$backup_sha" =~ ^[0-9a-f]{64}$ ]] || dzn_mutation_fail 'verified backup checksum unavailable'
fi
DZN_MUTATION_ATTESTATION="$attestation" wp --path="$root" eval-file "$tmp/sms-provider-error-114-recovery.php" "$mode" "$confirm" "$fingerprint" "$backup_sha"
REMOTE
