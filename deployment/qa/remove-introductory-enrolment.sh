#!/usr/bin/env bash
#
# Guarded dispatch wrapper for remove-introductory-enrolment.php.
#
# Report mode is read-only: it runs the payload's pre-flight on the production
# host and prints the pre-state fingerprint and every refusal code. Execute
# mode takes a verified full database export on the host, then removes one
# Student's introductory Enrolment and the named closed booking Requests.
#
# Usage:
#   bash deployment/qa/remove-introductory-enrolment.sh report  <full-current-main-sha> <enrolment-reference> <request-references>
#   bash deployment/qa/remove-introductory-enrolment.sh execute <full-current-main-sha> <enrolment-reference> <request-references> <prestate-fingerprint> REMOVE_INTRO_ENROLMENT <note>
#
# A session never runs this wrapper directly: execute mode is dispatched only
# through the protected workflow-dispatch-only
# .github/workflows/remove-introductory-enrolment.yml from main.

set -Eeuo pipefail

HOST='cp119.hosting-cloud.net'
ROOT_REL='domains/delnavazan.com/public_html'
QA_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

SHA_RE='^[0-9a-f]{40}$'
HASH_RE='^[0-9a-f]{64}$'
ENR_RE='^ENR-?[A-Z0-9]{1,32}$'
REQUESTS_RE='^REQ-[0-9A-Z]{26}(,REQ-[0-9A-Z]{26})*$'
CONFIRM_VALUE='REMOVE_INTRO_ENROLMENT'
ATTESTATION_ENV='DZN_REMOVE_INTRO_ATTESTATION'

die() { printf 'remove-introductory-enrolment: %s\n' "$*" >&2; exit 1; }

usage() {
    cat <<EOF
Usage:
  $0 report  <full-current-main-sha> <enrolment-reference> <request-references>
  $0 execute <full-current-main-sha> <enrolment-reference> <request-references> <prestate-fingerprint> REMOVE_INTRO_ENROLMENT <note>

  enrolment-reference   the ENR reference in either display form (ENR000018 or ENR-000018)
  request-references    comma-separated closed introductory REQ references
  prestate-fingerprint  the 64-hex fingerprint printed by the report run
  note                  3-500 characters explaining the removal (execute only)
EOF
}

if [[ $# -lt 1 ]]; then usage; exit 2; fi
mode="$1"; shift

sha=''; enrolment=''; requests=''; fingerprint=''; confirm=''; note=''
case "$mode" in
    report)
        [[ $# -eq 3 ]] || { usage; exit 2; }
        sha="$1"; enrolment="$2"; requests="$3"
        ;;
    execute)
        [[ $# -eq 6 ]] || { usage; exit 2; }
        sha="$1"; enrolment="$2"; requests="$3"; fingerprint="$4"; confirm="$5"; note="$6"
        ;;
    *) usage; exit 2 ;;
esac

[[ "$sha" =~ $SHA_RE ]] || die 'the main SHA must be a full 40-character hex SHA'
[[ "$enrolment" =~ $ENR_RE ]] || die 'the enrolment reference must look like ENR000018 or ENR-000018'
[[ "$requests" =~ $REQUESTS_RE ]] || die 'the request references must be comma-separated REQ references'

if [[ "$mode" == 'execute' ]]; then
    [[ "$fingerprint" =~ $HASH_RE ]] || die 'the prestate fingerprint must be a 64-character hex SHA-256'
    [[ "$confirm" == "$CONFIRM_VALUE" ]] || die 'the confirm token is missing or wrong'
    if [[ "${#note}" -lt 3 || "${#note}" -gt 2000 ]]; then
        die 'the note must be 3 to 500 characters (the payload counts characters)'
    fi
    : "${DZN_REMOVE_INTRO_ATTESTATION:?DZN_REMOVE_INTRO_ATTESTATION is required for execute}"
fi
: "${PRODUCTION_SSH_USER:?PRODUCTION_SSH_USER is required}"

enrolment="$(printf '%s' "$enrolment" | tr '[:lower:]' '[:upper:]')"
requests="$(printf '%s' "$requests" | tr '[:lower:]' '[:upper:]')"

bundle="$(tar -czf - -C "$QA_DIR" remove-introductory-enrolment.php purge-test-data-tables.php | base64 | tr -d '\n')"
note_b64=''
if [[ "$mode" == 'execute' ]]; then
    note_b64="$(printf '%s' "$note" | base64 | tr -d '\n')"
fi
attestation="${DZN_REMOVE_INTRO_ATTESTATION:-}"

ssh -T "$PRODUCTION_SSH_USER@$HOST" bash -s -- "$ROOT_REL" "$mode" "$bundle" "$sha" "$enrolment" "$requests" "${fingerprint:-none}" "${confirm:-none}" "${note_b64:-none}" "${attestation:-none}" <<'REMOTE'
set -Eeuo pipefail

root_rel="$1"; mode="$2"; bundle="$3"; sha="$4"; enrolment="$5"; requests="$6"; fingerprint="$7"; confirm="$8"; note_b64="$9"; attestation="${10}"
[[ "$fingerprint" == 'none' ]] && fingerprint=''
[[ "$confirm" == 'none' ]] && confirm=''
[[ "$note_b64" == 'none' ]] && note_b64=''
[[ "$attestation" == 'none' ]] && attestation=''

SHA_RE='^[0-9a-f]{40}$'
HASH_RE='^[0-9a-f]{64}$'
ENR_RE='^ENR-?[A-Z0-9]{1,32}$'
REQUESTS_RE='^REQ-[0-9A-Z]{26}(,REQ-[0-9A-Z]{26})*$'
CONFIRM_VALUE='REMOVE_INTRO_ENROLMENT'

fail() { printf '{"ok":false,"error":"%s","stage":"remote"}\n' "$1"; exit 1; }

[[ "$root_rel" == 'domains/delnavazan.com/public_html' ]] || fail 'unexpected root_rel'
[[ "$sha" =~ $SHA_RE ]] || fail 'main sha invalid'
[[ "$enrolment" =~ $ENR_RE ]] || fail 'enrolment reference invalid'
[[ "$requests" =~ $REQUESTS_RE ]] || fail 'request references invalid'
[[ "$mode" == 'report' || "$mode" == 'execute' ]] || fail 'mode invalid'

root="$HOME/$root_rel"
[[ -d "$root" ]] || fail 'production root missing'

build_id="$(wp --path="$root" eval 'echo defined("DZN_PLATFORM_BUILD_ID") ? DZN_PLATFORM_BUILD_ID : "";' 2>/dev/null || true)"
expected="main-${sha:0:12}"
[[ "$build_id" == "$expected" ]] || fail 'deployed build does not match the main SHA'

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
printf '%s' "$bundle" | base64 -d | tar -xzf - -C "$tmp" || fail 'bundle extraction failed'
[[ -f "$tmp/remove-introductory-enrolment.php" ]] || fail 'payload missing from bundle'
[[ -f "$tmp/purge-test-data-tables.php" ]] || fail 'plan missing from bundle'

export_database() {
    local root="$1" dir="$2"
    local db_name db_user db_password db_host
    db_name="$(wp --path="$root" config get DB_NAME)"
    db_user="$(wp --path="$root" config get DB_USER)"
    db_password="$(wp --path="$root" config get DB_PASSWORD)"
    db_host="$(wp --path="$root" config get DB_HOST)"
    mkdir -p "$dir"
    chmod 700 "$dir"
    local stamp raw_file gz_file
    stamp="$(date -u +%Y%m%dT%H%M%SZ)"
    raw_file="$dir/remove-introductory-enrolment-pre-$stamp.sql"
    gz_file="$raw_file.gz"
    local dumped=0
    if wp --path="$root" db export "$raw_file" --add-drop-table >/dev/null 2>&1; then
        dumped=1
    fi
    if [[ "$dumped" -eq 0 ]]; then
        local dump_bin='' host_part=''
        if command -v mariadb-dump >/dev/null 2>&1; then dump_bin='mariadb-dump'; elif command -v mysqldump >/dev/null 2>&1; then dump_bin='mysqldump'; else fail 'no database dump tool available'; fi
        if [[ "$db_host" == *':'* ]]; then
            host_part="${db_host%%:*}"
            port_part="${db_host##*:}"
            [[ "$port_part" =~ ^[0-9]+$ ]] || fail 'db host port invalid'
            MYSQL_PWD="$db_password" "$dump_bin" --host="$host_part" --port="$port_part" --user="$db_user" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 "$db_name" > "$raw_file"
        else
            MYSQL_PWD="$db_password" "$dump_bin" --host="$db_host" --user="$db_user" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 "$db_name" > "$raw_file"
        fi
    fi
    gzip -9 "$raw_file" || gzip "$raw_file"
    gzip -t "$gz_file" || fail 'database export verification failed'
    local backup_sha
    backup_sha="$(sha256sum "$gz_file" | awk '{print $1}')"
    printf '%s  %s\n' "$backup_sha" "$(basename "$gz_file")" > "$gz_file.sha256"
    chmod 600 "$gz_file" "$gz_file.sha256"
    [[ "$(stat -c%s "$gz_file")" -gt 65536 ]] || fail 'database export is implausibly small'
    printf '%s' "$gz_file"
}

if [[ "$mode" == 'report' ]]; then
    wp --path="$root" eval-file "$tmp/remove-introductory-enrolment.php" report "$enrolment" "$requests" none none none none none "$tmp/purge-test-data-tables.php" none
    exit 0
fi

[[ "$fingerprint" =~ $HASH_RE ]] || fail 'fingerprint invalid'
[[ "$confirm" == "$CONFIRM_VALUE" ]] || fail 'confirm token invalid'
[[ -n "$attestation" ]] || fail 'attestation missing'

note="$(printf '%s' "$note_b64" | base64 -d)"

backup_dir="$HOME/backups/remove-introductory-enrolment"
backup_path="$(export_database "$root" "$backup_dir")"
backup_sha="$(awk '{print $1}' "$backup_path.sha256")"

wp --path="$root" eval-file "$tmp/remove-introductory-enrolment.php" execute "$enrolment" "$requests" "$confirm" "$fingerprint" "$backup_path" "$backup_sha" "$attestation" "$tmp/purge-test-data-tables.php" "$note"
REMOTE
