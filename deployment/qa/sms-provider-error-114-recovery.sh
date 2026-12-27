#!/usr/bin/env bash
# Guarded SMS error 114 report, verification and recovery command. Never run directly by a session.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
payload="$root/deployment/qa/sms-provider-error-114-recovery.php"
host="cp119.hosting-cloud.net"
root_rel="domains/delnavazan.com/public_html"
usage="usage: sms-provider-error-114-recovery.sh <report|test|recover> <commit_sha> [confirm] [fingerprint]"
[[ -f "$payload" ]] || { echo "Missing recovery payload" >&2; exit 1; }
mode="${1:-}"; commit_sha="${2:-}"; confirm="${3:-}"; fingerprint="${4:-}"; backup_sha="${5:-}"
[[ "$mode" =~ ^(report|test|recover)$ ]] || { echo "$usage" >&2; exit 1; }
[[ "$commit_sha" =~ ^[0-9a-f]{40}$ ]] || { echo "commit_sha must be a 40-character SHA" >&2; exit 1; }
if [[ "$mode" == "recover" ]]; then
  [[ "$confirm" == "RECOVER_SMS_ERROR_114" ]] || { echo "confirm token mismatch" >&2; exit 1; }
  [[ "$fingerprint" =~ ^[0-9a-f]{64}$ ]] || { echo "fingerprint required" >&2; exit 1; }
  : "${DZN_SMS114_ATTESTATION:?Set the protected workflow attestation token; direct recovery is refused}"
elif [[ "$mode" == "test" ]]; then
  [[ "$confirm" == "RECOVER_SMS_ERROR_114" ]] || { echo "confirm token mismatch" >&2; exit 1; }
  : "${DZN_SMS114_ATTESTATION:?Set the protected workflow attestation token; direct test is refused}"
fi
: "${PRODUCTION_SSH_USER:?production SSH user required}"
PRODUCTION_SSH_PRIVATE_KEY_FILE="${PRODUCTION_SSH_PRIVATE_KEY_FILE:-$HOME/.ssh/production_key}"
PRODUCTION_KNOWN_HOSTS_FILE="${PRODUCTION_KNOWN_HOSTS_FILE:-$HOME/.ssh/known_hosts}"
payload_b64="$(base64 < "$payload" | tr -d '\n')"
attestation="${DZN_SMS114_ATTESTATION:-none}"
ssh_opts=(-F /dev/null -i "$PRODUCTION_SSH_PRIVATE_KEY_FILE" -o UserKnownHostsFile="$PRODUCTION_KNOWN_HOSTS_FILE" -o StrictHostKeyChecking=yes -o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=3 -o IdentitiesOnly=yes)
ssh "${ssh_opts[@]}" "$PRODUCTION_SSH_USER@$host" bash -s -- "$root_rel" "$mode" "$commit_sha" "$confirm" "$fingerprint" "$backup_sha" "$attestation" "$payload_b64" <<'REMOTE'
set -Eeuo pipefail
root_rel="$1"; mode="$2"; sha="$3"; confirm="$4"; fingerprint="$5"; backup_sha="$6"; attestation="$7"; payload_b64="$8"
root="/home/$USER/$root_rel"
[[ -f "$root/wp-load.php" && -f "$root/wp-config.php" ]] || { echo '{"ok":false,"error":"wordpress_root_invalid"}'; exit 1; }
command -v wp >/dev/null || { echo '{"ok":false,"error":"wp_cli_unavailable"}'; exit 1; }
build="$(wp --path="$root" option get dzn_platform_build_id 2>/dev/null || true)"
[[ "$build" == "main-${sha:0:12}" ]] || { echo '{"ok":false,"error":"deployed_build_mismatch"}'; exit 1; }
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
printf '%s' "$payload_b64" | base64 -d > "$tmp/sms-provider-error-114-recovery.php"
backup="none"
if [[ "$mode" == "recover" ]]; then
  backup="$tmp/db.sql.gz"
  if command -v wp >/dev/null; then wp --path="$root" db export - 2>/dev/null | gzip -9 > "$backup" || true; fi
  if [[ ! -s "$backup" ]]; then
    db_name="$(wp --path="$root" config get DB_NAME 2>/dev/null || true)"
    db_user="$(wp --path="$root" config get DB_USER 2>/dev/null || true)"
    db_pass="$(wp --path="$root" config get DB_PASSWORD 2>/dev/null || true)"
    dump="$(command -v mariadb-dump || command -v mysqldump || true)"
    [[ -n "$dump" && -n "$db_name" && -n "$db_user" ]] || { echo '{"ok":false,"error":"database_export_unavailable"}'; exit 1; }
    MYSQL_PWD="$db_pass" "$dump" --single-transaction --quick --default-character-set=utf8mb4 --user="$db_user" "$db_name" 2>/dev/null | gzip -9 > "$backup"
  fi
  gzip -t "$backup" || { echo '{"ok":false,"error":"database_export_corrupt"}'; exit 1; }
  chmod 600 "$backup"
  backup_sha="$(sha256sum "$backup" | awk '{print $1}')"
fi
DZN_SMS114_ATTESTATION="$attestation" wp --path="$root" eval-file "$tmp/sms-provider-error-114-recovery.php" "$mode" "$confirm" "$fingerprint" "$backup_sha"
REMOTE
