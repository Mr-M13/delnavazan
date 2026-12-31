#!/usr/bin/env bash
# Offline contract for the encrypted pre-deployment cutover backup upload.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
script="$ROOT/deployment/qa/upload-cutover-backup.sh"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
pass(){ printf 'PASS  %s\n' "$1"; }
[[ -x "$script" ]] || fail 'upload-cutover-backup.sh missing or not executable'
bash -n "$script" || fail 'upload-cutover-backup.sh syntax'
for needle in 'rclone-crypt:' 'CUTOVER_VERIFIED=ok' 'CUTOVER_OFFSITE=ok' 'CUTOVER_RETENTION' 'DZN_BACKUP_PRUNE_ENABLED' 'manifest.json'; do
  grep -Fq -- "$needle" "$script" || fail "upload validator missing boundary: $needle"
done
for forbidden in 'rm -rf "$backup"' 'rm -rf -- "$backup"' 'rclone sync' 'rclone move' 'rclone config'; do
  if grep -Fq -- "$forbidden" "$script"; then fail "cutover uploader must preserve local backups and avoid unapproved mutation: $forbidden"; fi
done
pass 'uploader is crypt-only, manifest-last verified and local-backup preserving'

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
home="$tmp/home"
backup_root="$home/backups/delnavazan-production-cutover"
remote="$tmp/remote"
mkdir -p "$backup_root" "$remote" "$tmp/bin"
sha_payload="$(printf '%040d' 0)"
backup_name="20261231T060000Z-1234-${sha_payload}"
backup="$backup_root/$backup_name"
mkdir -p "$backup"
printf 'CREATE TABLE wp_options (id int);\n' > "$backup/database.sql"
printf 'synthetic archive\n' > "$backup/application-files.tar.gz"
printf '{"version":"1","build":"main-aaaaaaaaaaaa","schema":"66"}\n' > "$backup/before.json"
printf '{"target":"https://delnavazan.com","sha":"%s","platform_version":"1","platform_build":"main-aaaaaaaaaaaa","expected_schema":"66","status":"preflight_complete"}\n' "$sha_payload" > "$backup/deployment.json"
cat > "$tmp/bin/rclone" <<'STUB'
#!/usr/bin/env bash
set -Eeuo pipefail
root="${RCLONE_STUB_ROOT:?}"
cmd="${1:-}"; shift || true
map_path(){ printf '%s' "$root/${1#*:}"; }
case "$cmd" in
  lsf)
    dirs=0; path=''
    while [[ $# -gt 0 ]]; do
      case "$1" in
        --dirs-only) dirs=1; shift ;;
        --max-depth|--contimeout|--timeout) shift 2 ;;
        --ask-pass*) shift ;;
        *) path="$1"; shift ;;
      esac
    done
    target="$(map_path "$path")"
    [[ -d "$target" ]] || exit 3
    if (( dirs == 1 )); then
      find "$target" -mindepth 1 -maxdepth 1 -type d -exec basename {} \; | sort
    else
      find "$target" -mindepth 1 -maxdepth 1 -type f -exec basename {} \; | sort
    fi ;;
  copyto)
    src="$1"; dest="$2"; target="$(map_path "$dest")"; mkdir -p "$(dirname "$target")"; cp "$src" "$target" ;;
  cat)
    target="$(map_path "$1")"
    if [[ "${RCLONE_STUB_CORRUPT_FILE:-}" == "$(basename "$target")" ]]; then printf 'corrupted'; else cat "$target"; fi ;;
  purge)
    target="$(map_path "$1")"; rm -rf -- "$target" ;;
  deletefile)
    target="$(map_path "$1")"; rm -f -- "$target" ;;
  *) exit 99 ;;
esac
STUB
chmod 755 "$tmp/bin/rclone"
run_upload(){
  local dir="$1" remote_target="${2:-rclone-crypt:test-remote/cutover}" prune="${3:-0}"
  HOME="$home" DZN_BACKUP_ROOT="$backup_root" DZN_CUTOVER_BACKUP_REMOTE="$remote_target" \
    DZN_RCLONE_BIN="$tmp/bin/rclone" RCLONE_STUB_ROOT="${RCLONE_STUB_ROOT:-$remote}" DZN_BACKUP_PRUNE_ENABLED="$prune" \
    RCLONE_STUB_CORRUPT_FILE="${RCLONE_STUB_CORRUPT_FILE:-}" bash "$script" "$dir"
}

out="$(run_upload "$backup")" || fail "cutover upload failed: $out"
grep -Fq 'CUTOVER_VERIFIED=ok' <<< "$out" || fail 'cutover verified marker missing'
grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out" || fail 'cutover ok marker missing'
grep -Fq 'mode=report' <<< "$out" || fail 'cutover retention must default to report mode'
for file in database.sql application-files.tar.gz before.json deployment.json manifest.json; do
  [[ -s "$remote/test-remote/cutover/$backup_name/$file" ]] || fail "remote cutover missing file: $file"
done
grep -Fq '"point_kind": "cutover"' "$remote/test-remote/cutover/$backup_name/manifest.json" || fail 'cutover manifest kind wrong'
[[ -s "$backup/database.sql" && -s "$backup/deployment.json" ]] || fail 'cutover uploader removed local backup files'
pass 'cutover upload verifies payload hashes, uploads manifest last and preserves local backup'

# corrupt payload fails before manifest upload and keeps local files
corrupt_name="20261231T060001Z-1234-${sha_payload}"
mkdir -p "$backup_root/$corrupt_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$corrupt_name/"
rc=0
RCLONE_STUB_CORRUPT_FILE='database.sql' out="$(run_upload "$backup_root/$corrupt_name" 2>&1)" || rc=$?
unset RCLONE_STUB_CORRUPT_FILE
[[ "$rc" != 0 ]] || fail 'cutover uploader accepted remote checksum mismatch'
grep -Fq 'remote checksum mismatch for database.sql' <<< "$out" || fail 'cutover mismatch reason missing'
[[ ! -e "$remote/test-remote/cutover/$corrupt_name/manifest.json" ]] || fail 'cutover uploader uploaded manifest after failed payload verification'
[[ -s "$backup_root/$corrupt_name/database.sql" ]] || fail 'cutover mismatch deleted local backup'
pass 'cutover checksum mismatch fails before manifest completion and preserves local backup'

# unencrypted remote refused
rc=0
out="$(run_upload "$backup" 'gdrive:test-remote/cutover' 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover uploader accepted an unencrypted remote target'
grep -Fq 'encrypted rclone-crypt target' <<< "$out" || fail 'cutover unencrypted target refusal missing'
pass 'cutover uploader refuses non-crypt remote destinations'

# retention report preserves existing remote points; enforce keeps newest 2 complete and never incomplete
ret_remote="$tmp/retention-remote"
mkdir -p "$ret_remote/test-remote/cutover"
for stamp in 20260101T030000Z 20260102T030000Z 20260103T030000Z; do
  name="$stamp-1234-${sha_payload}"
  cp -R "$remote/test-remote/cutover/$backup_name" "$ret_remote/test-remote/cutover/$name"
done
incomplete_name="20260104T030000Z-1234-${sha_payload}"
mkdir -p "$ret_remote/test-remote/cutover/$incomplete_name"
printf 'partial\n' > "$ret_remote/test-remote/cutover/$incomplete_name/database.sql"
new_name="20261231T060010Z-1234-${sha_payload}"
mkdir -p "$backup_root/$new_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$new_name/"
if ! out="$(RCLONE_STUB_ROOT="$ret_remote" run_upload "$backup_root/$new_name" 'rclone-crypt:test-remote/cutover' 0 2>&1)"; then
  fail "cutover report retention run failed: $out"
fi
report_complete=0
for d in "$ret_remote/test-remote/cutover"/[0-9]*; do [[ -s "$d/manifest.json" ]] && report_complete=$((report_complete + 1)); done
[[ "$report_complete" -ge 4 && -d "$ret_remote/test-remote/cutover/$incomplete_name" ]] || fail "cutover report mode removed remote point or incomplete dir (complete=$report_complete out=$out)"
enforce_name="20261231T060011Z-1234-${sha_payload}"
mkdir -p "$backup_root/$enforce_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$enforce_name/"
if ! out="$(RCLONE_STUB_ROOT="$ret_remote" run_upload "$backup_root/$enforce_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)"; then
  fail "cutover enforce retention run failed: $out"
fi
grep -Fq 'mode=enforce' <<< "$out" || fail 'cutover enforce mode missing'
enforce_complete=0
for d in "$ret_remote/test-remote/cutover"/[0-9]*; do [[ -s "$d/manifest.json" ]] && enforce_complete=$((enforce_complete + 1)); done
[[ "$enforce_complete" == '2' ]] || fail "cutover enforce retention kept $enforce_complete complete points, expected 2"
[[ -s "$ret_remote/test-remote/cutover/$enforce_name/manifest.json" && -s "$ret_remote/test-remote/cutover/$new_name/manifest.json" ]] || fail 'cutover enforce retention did not keep newest two'
[[ -d "$ret_remote/test-remote/cutover/$incomplete_name" ]] || fail 'cutover enforce retention deleted incomplete remote directory'
pass 'cutover retention defaults report-only; enforcement keeps newest two complete and preserves incomplete'

printf 'PASS cutover offsite upload contract\n'
