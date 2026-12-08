#!/usr/bin/env bash
# ENR11 course repair: report first, then execute with a verified database export.
#
# The command is deliberately pinned to one preparation and one Course change. It
# cannot target another Student, arrangement, enrolment or Course.
set -Eeuo pipefail

HOST='cp119.hosting-cloud.net'
ROOT_REL='domains/delnavazan.com/public_html'
SHA_RE='^[0-9a-f]{40}$'
HASH_RE='^[0-9a-f]{64}$'
PREP_RE='^[A-Za-z0-9]{20,40}$'
CONFIRM_VALUE='REPAIR_ENR11_COURSE'
QA_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }

usage(){
  cat >&2 <<'USAGE'
Usage:
  enr11-repair.sh report  <commit_sha> <preparation_uid>
  enr11-repair.sh execute <commit_sha> <preparation_uid> <report_fingerprint> REPAIR_ENR11_COURSE

report  prints the pre-state and its 64-hex fingerprint. It writes nothing.
execute requires the exact fingerprint from a fresh report, the confirm token and
DZN_ENR11_ATTESTATION. It exports the full database first, then repairs Course 31
to Course 32 on the pinned ENR11 arrangement and enrolment, and verifies the result.
USAGE
  exit 2
}

[[ $# -ge 1 ]] || usage
mode="$1"
shift

case "$mode" in
  report)
    [[ $# -eq 2 ]] || usage
    sha="$1"
    prep_uid="$2"
    fingerprint='none'
    confirm='none'
    attestation='none'
    ;;
  execute)
    [[ $# -eq 4 ]] || usage
    sha="$1"
    prep_uid="$2"
    fingerprint="$3"
    confirm="$4"
    : "${DZN_ENR11_ATTESTATION:?Set the protected workflow attestation token; direct execute is refused}"
    attestation="$DZN_ENR11_ATTESTATION"
    [[ "$fingerprint" =~ $HASH_RE ]] || fail 'the report fingerprint must be 64 lowercase hex characters'
    [[ "$confirm" == "$CONFIRM_VALUE" ]] || fail "confirm must be exactly $CONFIRM_VALUE"
    ;;
  *)
    usage
    ;;
esac

[[ "$sha" =~ $SHA_RE ]] || fail 'commit_sha must be a full 40-character lowercase SHA'
[[ "$prep_uid" =~ $PREP_RE ]] || fail 'preparation_uid is not a valid preparation UID'
: "${PRODUCTION_SSH_USER:?Set PRODUCTION_SSH_USER}"
[[ "$PRODUCTION_SSH_USER" =~ ^[A-Za-z0-9._-]+$ ]] || fail 'PRODUCTION_SSH_USER is not a valid remote user'
[[ -f "$QA_DIR/enr11-repair.php" ]] || fail 'enr11-repair.php is missing beside this wrapper'

bundle="$(tar -czf - -C "$QA_DIR" enr11-repair.php | base64 | tr -d '\n')"

ssh -T "${PRODUCTION_SSH_USER}@${HOST}" bash -s -- \
  "$ROOT_REL" "$bundle" "$mode" "$sha" "$prep_uid" "$confirm" "$fingerprint" "$attestation" <<'REMOTE'
set -Eeuo pipefail

root_rel="$1"
bundle="$2"
mode="$3"
sha="$4"
prep_uid="$5"
confirm="$6"
fingerprint="$7"
attestation="$8"

SHA_RE='^[0-9a-f]{40}$'
HASH_RE='^[0-9a-f]{64}$'
PREP_RE='^[A-Za-z0-9]{20,40}$'
CONFIRM_VALUE='REPAIR_ENR11_COURSE'

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }

[[ "$root_rel" == 'domains/delnavazan.com/public_html' ]] || fail 'unexpected root path'
[[ "$sha" =~ $SHA_RE ]] || fail 'commit SHA is malformed'
[[ "$prep_uid" =~ $PREP_RE ]] || fail 'preparation UID is malformed'
case "$mode" in report|execute) ;; *) fail 'mode must be report or execute' ;; esac
if [[ "$mode" == 'execute' ]]; then
  [[ "$confirm" == "$CONFIRM_VALUE" ]] || fail 'confirm token mismatch'
  [[ "$fingerprint" =~ $HASH_RE ]] || fail 'fingerprint is malformed'
  [[ -n "$attestation" ]] || fail 'attestation is required for execute'
fi

root="$HOME/$root_rel"
[[ -f "$root/wp-load.php" ]] || fail "WordPress is not at $root"
[[ -f "$root/wp-config.php" ]] || fail "wp-config.php is not at $root"
command -v wp >/dev/null 2>&1 || fail 'the wp CLI is not available on the host'

build="$(wp --path="$root" eval 'echo defined("DZN_PLATFORM_BUILD_ID") ? DZN_PLATFORM_BUILD_ID : "";')"
[[ "$build" == "main-${sha:0:12}" ]] || fail "deployed build is $build, expected main-${sha:0:12}"

tmp="$(mktemp -d)"
cleanup(){ rm -rf "$tmp"; }
trap cleanup EXIT
printf '%s' "$bundle" | base64 -d | tar -xzf - -C "$tmp"
[[ -f "$tmp/enr11-repair.php" ]] || fail 'the payload was not unpacked'

export_database(){
  local target="$1"
  local db_name db_user db_pass db_host host port socket

  if wp --path="$root" --skip-plugins --skip-themes db export "$target" --add-drop-table >/dev/null 2>&1 && [[ -s "$target" ]]; then
    return 0
  fi

  db_name="$(wp --path="$root" config get DB_NAME)"
  db_user="$(wp --path="$root" config get DB_USER)"
  db_pass="$(wp --path="$root" config get DB_PASSWORD)"
  db_host="$(wp --path="$root" config get DB_HOST)"
  host="$db_host"
  port=''
  socket=''
  if [[ "$db_host" == /* ]]; then
    socket="$db_host"
    host='localhost'
  elif [[ "$db_host" == *:* ]]; then
    host="${db_host%%:*}"
    port="${db_host##*:}"
  fi

  if [[ -n "$socket" ]]; then
    MYSQL_PWD="$db_pass" mariadb-dump --socket="$socket" --user="$db_user" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 "$db_name" > "$target" 2>/dev/null \
      || MYSQL_PWD="$db_pass" mysqldump --socket="$socket" --user="$db_user" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 "$db_name" > "$target" 2>/dev/null \
      || fail 'database export failed'
  elif [[ -n "$port" ]]; then
    MYSQL_PWD="$db_pass" mariadb-dump --host="$host" --port="$port" --user="$db_user" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 "$db_name" > "$target" 2>/dev/null \
      || MYSQL_PWD="$db_pass" mysqldump --host="$host" --port="$port" --user="$db_user" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 "$db_name" > "$target" 2>/dev/null \
      || fail 'database export failed'
  else
    MYSQL_PWD="$db_pass" mariadb-dump --host="$host" --user="$db_user" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 "$db_name" > "$target" 2>/dev/null \
      || MYSQL_PWD="$db_pass" mysqldump --host="$host" --user="$db_user" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 "$db_name" > "$target" 2>/dev/null \
      || fail 'database export failed'
  fi
  [[ -s "$target" ]] || fail 'database export is empty'
}

if [[ "$mode" == 'report' ]]; then
  wp --path="$root" eval-file "$tmp/enr11-repair.php" report "$prep_uid" none none none none none 1
  exit $?
fi

backup_dir="$HOME/backups/enr11-course-repair"
mkdir -p "$backup_dir"
chmod 700 "$backup_dir"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"
raw="$backup_dir/pre-enr11-repair-$stamp.sql"
backup="$raw.gz"
[[ -e "$raw" || -e "$backup" ]] && fail "refusing to overwrite $backup"
export_database "$raw"
gzip -9 "$raw"
gzip -t "$backup"
backup_sha="$(sha256sum "$backup" | awk '{print $1}')"
printf '%s  %s\n' "$backup_sha" "$backup" > "$backup.sha256"
chmod 600 "$backup" "$backup.sha256"
bytes="$(wc -c < "$backup")"
(( bytes > 65536 )) || fail 'database export is too small to be a full backup'
printf 'BACKUP ok %s %s bytes\n' "$backup" "$bytes"

wp --path="$root" eval-file "$tmp/enr11-repair.php" execute "$prep_uid" "$confirm" "$fingerprint" "$backup" "$backup_sha" "$attestation" 1
REMOTE
