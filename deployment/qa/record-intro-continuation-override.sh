#!/usr/bin/env bash
# Record the administrator-attested weekly-slot override for one confirmed
# Introduction whose continuation sits outside the Teacher's published
# availability, then resume the post-intro preparation.
#
#   report  : read-only target + pre-state fingerprint. Changes nothing.
#   execute : takes a verified full database export, requires the exact report
#             fingerprint, records the attested override for the confirmation
#             and retries preparation so the continuation offer can be built.
#
# Only the protected, workflow-dispatch-only record-intro-continuation-override.yml may run
# execute mode.
set -Eeuo pipefail

readonly HOST="cp119.hosting-cloud.net"
readonly ROOT_REL="domains/delnavazan.com/public_html"
readonly SHA_RE='^[0-9a-f]{40}$'
readonly HASH_RE='^[0-9a-f]{64}$'
readonly CONFIRM_VALUE='RECORD_INTRO_OVERRIDE'
readonly REQUEST_RE='^REQ-[0-9A-Z]{26}$'
readonly QA_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }

usage() {
  cat >&2 <<EOF
usage:
  bash deployment/qa/record-intro-continuation-override.sh report  <full-current-main-sha> <request-reference>
  bash deployment/qa/record-intro-continuation-override.sh execute <full-current-main-sha> <request-reference> <prestate-fingerprint> $CONFIRM_VALUE <note>
EOF
  exit 64
}

[[ -f "$QA_DIR/record-intro-continuation-override.php" ]] || fail 'override payload is missing'

case "${1:-}" in
  report)
    [[ $# == 3 ]] || usage
    mode='report'; sha="$2"; request_ref="$3"; fingerprint=''; confirm=''; note=''
    ;;
  execute)
    [[ $# == 6 ]] || usage
    mode='execute'; sha="$2"; request_ref="$3"; fingerprint="$4"; confirm="$5"; note="$6"
    [[ "$fingerprint" =~ $HASH_RE ]] || fail 'pre-state fingerprint must be a 64-character hex digest from report mode'
    [[ "$confirm" == "$CONFIRM_VALUE" ]] || fail "execute requires the exact confirm token $CONFIRM_VALUE"
    [[ ${#note} -ge 3 && ${#note} -le 2000 ]] || fail 'the correction note must be 3 to 500 characters (the payload counts characters)'
    : "${DZN_OVERRIDE_ATTESTATION:?Set the protected workflow attestation token; direct execute is refused}"
    ;;
  *) usage ;;
esac

[[ "$sha" =~ $SHA_RE ]] || fail 'first argument must be the full 40-character current main SHA'
[[ "$request_ref" =~ $REQUEST_RE ]] || fail 'request reference must look like REQ-...'
: "${PRODUCTION_SSH_USER:?Set the protected production SSH user}"
[[ "$PRODUCTION_SSH_USER" =~ ^[A-Za-z0-9._-]+$ ]] || fail 'SSH username contains unsupported characters'

# OpenSSH drops empty trailing arguments, so send explicit placeholders.
[[ -n "$fingerprint" ]] || fingerprint='none'
[[ -n "$confirm" ]] || confirm='none'
# The note is free text; transport it as base64 so the remote shell never
# re-splits or expands it.
note_b64="$(printf '%s' "$note" | base64 | tr -d '\n')"
[[ -n "$note_b64" ]] || note_b64='none'

bundle="$(tar -czf - -C "$QA_DIR" record-intro-continuation-override.php | base64 | tr -d '\n')"
[[ -n "$bundle" ]] || fail 'payload bundle is empty'

attestation="${DZN_OVERRIDE_ATTESTATION:-none}"

ssh -T "${PRODUCTION_SSH_USER}@${HOST}" bash -s -- \
  "$ROOT_REL" "$bundle" "$mode" "$sha" "$request_ref" "$fingerprint" "$confirm" "$attestation" "$note_b64" <<'REMOTE'
set -Eeuo pipefail
root_rel="$1"; bundle="$2"; mode="$3"; sha="$4"; request_ref="$5"; fingerprint="$6"; confirm="$7"; attestation="$8"; note_b64="$9"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }

[[ "$root_rel" == domains/delnavazan.com/public_html ]] || fail 'invalid override target'
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || fail 'invalid source SHA'
[[ "$request_ref" =~ ^REQ-[0-9A-Z]{26}$ ]] || fail 'invalid request reference'
root="$HOME/$root_rel"
[[ -f "$root/wp-load.php" && -f "$root/wp-config.php" ]] || fail 'expected WordPress root is unavailable'
command -v wp >/dev/null || fail 'WP-CLI is required'

build="$(wp --path="$root" eval 'echo defined("DZN_PLATFORM_BUILD_ID") ? DZN_PLATFORM_BUILD_ID : "";')"
[[ "$build" == "main-${sha:0:12}" ]] || fail "deployed build identity ($build) does not match main-${sha:0:12}"

note=''
if [[ "$note_b64" != 'none' ]]; then
  note="$(printf '%s' "$note_b64" | base64 -d)" || fail 'note could not be decoded'
fi

tmp="$(mktemp -d)"
cleanup(){ rm -rf "$tmp"; }
trap cleanup EXIT
printf '%s' "$bundle" | base64 -d | tar -xzf - -C "$tmp"
[[ -f "$tmp/record-intro-continuation-override.php" ]] || fail 'payload extraction failed'

if [[ "$mode" == 'report' ]]; then
  wp --path="$root" eval-file "$tmp/record-intro-continuation-override.php" report "$request_ref" none none none none none none
  exit 0
fi

# WP-CLI's db export uses Symfony Process, which needs proc_open(). A hardened
# PHP CLI can disable it while WP-CLI's other commands still work. Keep the
# WP-CLI path first, then dump directly with the credentials WordPress already
# stores; the password travels only through MYSQL_PWD, never argv or logs.
export_database(){
  local target="$1"
  rm -f "$target"
  if wp --path="$root" --skip-plugins --skip-themes db export "$target" --add-drop-table >/dev/null 2>&1 && [[ -s "$target" ]]; then
    printf 'DB_EXPORT=wp-cli\n' >&2
    return 0
  fi
  local dump=''
  if command -v mariadb-dump >/dev/null 2>&1; then dump='mariadb-dump'
  elif command -v mysqldump >/dev/null 2>&1; then dump='mysqldump'
  fi
  [[ -n "$dump" ]] || fail 'database export failed and neither mariadb-dump nor mysqldump is installed'
  local db_name db_user db_pass db_host host port socket rest
  db_name="$(wp --path="$root" --skip-plugins --skip-themes config get DB_NAME)" || fail 'database name is unavailable'
  db_user="$(wp --path="$root" --skip-plugins --skip-themes config get DB_USER)" || fail 'database user is unavailable'
  db_pass="$(wp --path="$root" --skip-plugins --skip-themes config get DB_PASSWORD)" || fail 'database password is unavailable'
  db_host="$(wp --path="$root" --skip-plugins --skip-themes config get DB_HOST)" || fail 'database host is unavailable'
  [[ -n "$db_name" && -n "$db_user" ]] || fail 'database credentials are incomplete'
  host="$db_host"; port=''; socket=''
  if [[ "$db_host" == *:* ]]; then
    host="${db_host%%:*}"; rest="${db_host#*:}"
    if [[ "$rest" =~ ^[0-9]+$ ]]; then port="$rest"; else socket="$rest"; fi
  fi
  if [[ -z "$socket" && "$host" == 'localhost' ]]; then
    socket="$(php -r 'echo ini_get("mysqli.default_socket");' 2>/dev/null || true)"
  fi
  local args=(--add-drop-table --single-transaction --quick --default-character-set=utf8mb4)
  [[ -n "$host" && "$host" != 'localhost' ]] && args+=(--host="$host")
  [[ -n "$port" ]] && args+=(--port="$port")
  [[ -n "$socket" ]] && args+=(--socket="$socket")
  MYSQL_PWD="$db_pass" "$dump" "${args[@]}" --user="$db_user" "$db_name" > "$target" || fail 'direct database export failed'
  [[ -s "$target" ]] || fail 'direct database export is empty'
  printf 'DB_EXPORT=direct-fallback\n' >&2
}

backup_dir="$HOME/backups/record-intro-continuation-override"
mkdir -p "$backup_dir"
chmod 700 "$backup_dir"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"
raw="$backup_dir/pre-override-$stamp.sql"
[[ ! -e "$raw" && ! -e "$raw.gz" ]] || fail 'refusing to overwrite an existing backup'

export_database "$raw"
[[ -s "$raw" ]] || fail 'database export is empty'
gzip -9 "$raw"
backup="$raw.gz"
gzip -t "$backup" || fail 'database export failed gzip integrity'
backup_sha="$(sha256sum "$backup" | awk '{print $1}')"
printf '%s  %s\n' "$backup_sha" "$backup" > "$backup.sha256"
chmod 600 "$backup" "$backup.sha256"
bytes="$(wc -c < "$backup" | tr -d ' ')"
(( bytes > 65536 )) || fail "database export is implausibly small ($bytes bytes); stop and inspect"
printf 'BACKUP ok  %s  sha256=%s  bytes=%s\n' "$backup" "$backup_sha" "$bytes" >&2

wp --path="$root" eval-file "$tmp/record-intro-continuation-override.php" execute "$request_ref" "$confirm" "$fingerprint" "$backup" "$backup_sha" "$attestation" "$note"
REMOTE
