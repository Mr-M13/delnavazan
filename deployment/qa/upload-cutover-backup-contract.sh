#!/usr/bin/env bash
# Offline contract for the encrypted pre-deployment cutover backup upload.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
script="$ROOT/deployment/qa/upload-cutover-backup.sh"
fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
pass(){ printf 'PASS  %s\n' "$1"; }
[[ -x "$script" ]] || fail 'upload-cutover-backup.sh missing or not executable'
bash -n "$script" || fail 'upload-cutover-backup.sh syntax'
for needle in 'rclone-crypt:' 'CUTOVER_VERIFIED=ok' 'CUTOVER_OFFSITE=ok' 'CUTOVER_RETENTION' 'status=degraded' 'DZN_BACKUP_PRUNE_ENABLED' 'manifest.json'; do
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
if [[ -n "${RCLONE_STUB_LOG:-}" ]]; then printf '%s\n' "${1:-}" >> "$RCLONE_STUB_LOG"; fi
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
    if [[ "${RCLONE_STUB_FAIL_LSF_EXIT:-}" =~ ^[0-9]+$ ]]; then exit "$RCLONE_STUB_FAIL_LSF_EXIT"; fi
    if (( dirs == 1 )) && [[ "${RCLONE_STUB_FAIL_DIRS_LIST:-0}" == '1' ]]; then exit 5; fi
    if (( dirs == 1 )) && [[ "${RCLONE_STUB_EMPTY_DIRS_LIST:-0}" == '1' ]]; then exit 0; fi
    target="$(map_path "$path")"
    [[ -d "$target" ]] || exit 3
    if (( dirs == 0 )) && [[ -n "${RCLONE_STUB_FAIL_POINT_LIST:-}" && "$(basename "$target")" == "$RCLONE_STUB_FAIL_POINT_LIST" ]]; then exit 5; fi
    if (( dirs == 1 )); then
      find "$target" -mindepth 1 -maxdepth 1 -type d -exec basename {} \; | sort | awk -v dup="${RCLONE_STUB_DUPLICATE_DIRS:-0}" -v dupname="${RCLONE_STUB_DUPLICATE_DIR_NAME:-}" -v omit="${RCLONE_STUB_OMIT_DIRS_NAME:-}" '{ if (omit != "" && $0 == omit) next; print; if (dup=="1" || (dupname != "" && $0 == dupname)) print }'
    else
      files="$(find "$target" -mindepth 1 -maxdepth 1 -type f -exec basename {} \; | sort)"
      if [[ -f "$target/manifest.json" && -n "${RCLONE_STUB_LSF_MANIFEST_COUNT_FILE:-}" && -n "${RCLONE_STUB_LSF_MANIFEST_COUNT_NAME:-}" && "$(basename "$target")" == "$RCLONE_STUB_LSF_MANIFEST_COUNT_NAME" ]]; then
        c=0
        [[ -f "$RCLONE_STUB_LSF_MANIFEST_COUNT_FILE" ]] && c="$(cat "$RCLONE_STUB_LSF_MANIFEST_COUNT_FILE")"
        c=$((c + 1))
        printf '%s\n' "$c" > "$RCLONE_STUB_LSF_MANIFEST_COUNT_FILE"
        if (( c >= 2 )) && [[ "${RCLONE_STUB_FAIL_LSF_ON_RETENTION:-0}" == '1' ]]; then exit 5; fi
        if [[ -n "${RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_GE:-}" && -n "${RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_FROM:-}" && "$c" -ge "$RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_FROM" ]]; then
          files="$(printf '%s\n' "$files" | grep -Fvx -- "$RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_GE" || true)"
        fi
      fi
      if [[ -n "${RCLONE_STUB_DUPLICATE_MANIFEST_FOR:-}" && "$(basename "$target")" == "$RCLONE_STUB_DUPLICATE_MANIFEST_FOR" && -f "$target/manifest.json" ]]; then
        files="$(printf '%s\n%s\n' "$files" "manifest.json")"
      fi
      if [[ -n "$files" ]]; then printf '%s\n' "$files"; fi
      if [[ "${RCLONE_STUB_FAIL_LSF_AFTER_OUTPUT:-0}" == '1' ]]; then exit 5; fi
      if [[ "${RCLONE_STUB_FAIL_LSF_WITH_MANIFEST:-0}" == '1' && -f "$target/manifest.json" ]]; then exit 5; fi
    fi ;;
  copyto)
    src="$1"; dest="$2"; target="$(map_path "$dest")"; mkdir -p "$(dirname "$target")"; cp "$src" "$target" ;;
  cat)
    target="$(map_path "$1")"
    if [[ -n "${RCLONE_STUB_CAT_EXIT_AFTER_FILE:-}" && "$(basename "$target")" == "$RCLONE_STUB_CAT_EXIT_AFTER_FILE" ]]; then
      cat "$target"
      exit 5
    fi
    if [[ "${RCLONE_STUB_CORRUPT_FILE:-}" == "$(basename "$target")" ]]; then printf 'corrupted'; else cat "$target"; fi ;;
  purge)
    target="$(map_path "$1")"; rm -rf -- "$target" ;;
  deletefile)
    target="$(map_path "$1")"
    if [[ "${RCLONE_STUB_FAIL_DELETE_MANIFEST:-0}" == '1' && "$(basename "$target")" == 'manifest.json' ]]; then exit 5; fi
    rm -f -- "$target" ;;
  *) exit 99 ;;
esac
STUB
chmod 755 "$tmp/bin/rclone"
run_upload(){
  local dir="$1" remote_target="${2:-rclone-crypt:test-remote/cutover}" prune="${3:-0}"
  HOME="$home" DZN_BACKUP_ROOT="$backup_root" DZN_CUTOVER_BACKUP_REMOTE="$remote_target" \
    DZN_RCLONE_BIN="$tmp/bin/rclone" RCLONE_STUB_ROOT="${RCLONE_STUB_ROOT:-$remote}" DZN_BACKUP_PRUNE_ENABLED="$prune" \
    RCLONE_STUB_CORRUPT_FILE="${RCLONE_STUB_CORRUPT_FILE:-}" \
    RCLONE_STUB_FAIL_LSF_AFTER_OUTPUT="${RCLONE_STUB_FAIL_LSF_AFTER_OUTPUT:-}" \
    RCLONE_STUB_FAIL_LSF_WITH_MANIFEST="${RCLONE_STUB_FAIL_LSF_WITH_MANIFEST:-}" \
    RCLONE_STUB_OMIT_DIRS_NAME="${RCLONE_STUB_OMIT_DIRS_NAME:-}" \
    RCLONE_STUB_DUPLICATE_DIR_NAME="${RCLONE_STUB_DUPLICATE_DIR_NAME:-}" \
    RCLONE_STUB_FAIL_LSF_ON_RETENTION="${RCLONE_STUB_FAIL_LSF_ON_RETENTION:-}" \
    RCLONE_STUB_DUPLICATE_MANIFEST_FOR="${RCLONE_STUB_DUPLICATE_MANIFEST_FOR:-}" \
    RCLONE_STUB_LSF_MANIFEST_COUNT_FILE="${RCLONE_STUB_LSF_MANIFEST_COUNT_FILE:-}" \
    RCLONE_STUB_LSF_MANIFEST_COUNT_NAME="${RCLONE_STUB_LSF_MANIFEST_COUNT_NAME:-}" \
    RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_GE="${RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_GE:-}" \
    RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_FROM="${RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_FROM:-}" \
    RCLONE_STUB_FAIL_DELETE_MANIFEST="${RCLONE_STUB_FAIL_DELETE_MANIFEST:-}" \
    RCLONE_STUB_CAT_EXIT_AFTER_FILE="${RCLONE_STUB_CAT_EXIT_AFTER_FILE:-}" \
    RCLONE_STUB_LOG="${RCLONE_STUB_LOG:-}" \
    RCLONE_STUB_FAIL_LSF_EXIT="${RCLONE_STUB_FAIL_LSF_EXIT:-}" \
    RCLONE_STUB_FAIL_DIRS_LIST="${RCLONE_STUB_FAIL_DIRS_LIST:-}" \
    RCLONE_STUB_FAIL_POINT_LIST="${RCLONE_STUB_FAIL_POINT_LIST:-}" \
    RCLONE_STUB_DUPLICATE_DIRS="${RCLONE_STUB_DUPLICATE_DIRS:-}" \
    RCLONE_STUB_EMPTY_DIRS_LIST="${RCLONE_STUB_EMPTY_DIRS_LIST:-}" bash "$script" "$dir"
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

# existing remote point and non-3 listing errors fail closed before any copy
overwrite_log="$tmp/overwrite.log"
: > "$overwrite_log"
rc=0
out="$(RCLONE_STUB_LOG="$overwrite_log" run_upload "$backup" 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover uploader overwrote an existing remote point'
grep -Fq 'remote cutover point already exists' <<< "$out" || fail 'cutover existing-point refusal missing'
if grep -Eq '^(copyto|purge|deletefile)$' "$overwrite_log"; then fail "cutover existing-point refusal invoked mutation: $(cat "$overwrite_log")"; fi
lsf_log="$tmp/lsf-error.log"
: > "$lsf_log"
rc=0
out="$(RCLONE_STUB_LOG="$lsf_log" RCLONE_STUB_FAIL_LSF_EXIT=5 run_upload "$backup" 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover uploader treated failed listing as absent target'
grep -Fq 'cannot verify remote cutover point absence: lsf exit 5' <<< "$out" || fail "cutover failed-listing refusal missing: $out"
if grep -Eq '^(copyto|purge|deletefile)$' "$lsf_log"; then fail "cutover failed-listing refusal invoked mutation: $(cat "$lsf_log")"; fi
[[ -s "$remote/test-remote/cutover/$backup_name/manifest.json" ]] || fail 'cutover pre-check altered existing remote point'
pass 'cutover upload refuses existing remote points and fails closed on non-3 listing errors without copying'

# enforcement retention plan failures fail closed without purge
unsafe_list_remote="$tmp/unsafe-list-remote"
unsafe_name="20261231T060020Z-1234-${sha_payload}"
mkdir -p "$backup_root/$unsafe_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$unsafe_name/"
unsafe_log="$tmp/unsafe-list.log"
: > "$unsafe_log"
rc=0
out="$(RCLONE_STUB_ROOT="$unsafe_list_remote" RCLONE_STUB_LOG="$unsafe_log" RCLONE_STUB_FAIL_DIRS_LIST=1 run_upload "$backup_root/$unsafe_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted failed retention inventory'
grep -Fq 'cannot list remote cutover points for retention' <<< "$out" || fail "cutover failed enforcement retention inventory refusal missing: $out"
if grep -Eq '^(purge|deletefile)$' "$unsafe_log"; then fail 'cutover failed enforcement retention inventory invoked destructive command'; fi
unsafe_empty_remote="$tmp/unsafe-empty-remote"
unsafe_empty_name="20261231T060021Z-1234-${sha_payload}"
mkdir -p "$backup_root/$unsafe_empty_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$unsafe_empty_name/"
unsafe_empty_log="$tmp/unsafe-empty.log"
: > "$unsafe_empty_log"
rc=0
out="$(RCLONE_STUB_ROOT="$unsafe_empty_remote" RCLONE_STUB_LOG="$unsafe_empty_log" RCLONE_STUB_EMPTY_DIRS_LIST=1 run_upload "$backup_root/$unsafe_empty_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted an empty retention plan'
grep -Fq 'current cutover point verification failed: point is missing from remote retention inventory' <<< "$out" || fail "cutover empty enforcement retention inventory current-point refusal missing: $out"
if grep -Fxq 'purge' "$unsafe_empty_log"; then fail 'cutover empty enforcement retention plan invoked purge'; fi
if grep -Fxq 'deletefile' "$unsafe_empty_log"; then fail 'cutover empty enforcement retention plan deleted ambiguous/missing current manifest'; fi
grep -Fq 'not removing completion manifest' <<< "$out" || fail "cutover empty enforcement retention failure missing ambiguous cleanup warning: $out"
grep -Fq 'operator verification required' <<< "$out" || fail "cutover empty enforcement retention failure missing operator verification warning: $out"
[[ -e "$unsafe_empty_remote/test-remote/cutover/$unsafe_empty_name/manifest.json" ]] || fail 'cutover empty enforcement retention failure removed current manifest without proven identity'
pass 'cutover enforcement retention plan failures fail closed without purging'

# retention report preserves existing remote points; enforce keeps newest 2 complete and never incomplete
ret_remote="$tmp/retention-remote"
mkdir -p "$ret_remote/test-remote/cutover"
for stamp in 20260101T030000Z 20260102T030000Z 20260103T030000Z; do
  name="$stamp-1234-${sha_payload}"
  cp -R "$remote/test-remote/cutover/$backup_name" "$ret_remote/test-remote/cutover/$name"
  php -r '$p=$argv[1]; $n=$argv[2]; $m=json_decode((string)file_get_contents($p),true); $m["backup_name"]=$n; file_put_contents($p,json_encode($m,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$ret_remote/test-remote/cutover/$name/manifest.json" "$name"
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
grep -Fq 'CUTOVER_RETENTION kind=cutover complete=4 kept=2 planned_prune=2 pruned=0 mode=report' <<< "$out" || fail "cutover report retention counts wrong: $out"
for planned_stamp in 20260102T030000Z 20260101T030000Z; do
  grep -Fq "CUTOVER_PLANNED_REMOTE_PRUNE ${planned_stamp}-1234-${sha_payload}" <<< "$out" || fail "cutover report did not name planned prune $planned_stamp: $out"
done
report_complete=0
for d in "$ret_remote/test-remote/cutover"/[0-9]*; do [[ -s "$d/manifest.json" ]] && report_complete=$((report_complete + 1)); done
[[ "$report_complete" == '4' && -d "$ret_remote/test-remote/cutover/$incomplete_name" ]] || fail "cutover report mode removed remote point or incomplete dir (complete=$report_complete out=$out)"
enforce_name="20261231T060011Z-1234-${sha_payload}"
mkdir -p "$backup_root/$enforce_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$enforce_name/"
if ! out="$(RCLONE_STUB_ROOT="$ret_remote" run_upload "$backup_root/$enforce_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)"; then
  fail "cutover enforce retention run failed: $out"
fi
grep -Fq 'CUTOVER_RETENTION kind=cutover complete=5 kept=2 planned_prune=3 pruned=3 mode=enforce' <<< "$out" || fail "cutover enforce retention counts wrong: $out"
enforce_complete=0
for d in "$ret_remote/test-remote/cutover"/[0-9]*; do [[ -s "$d/manifest.json" ]] && enforce_complete=$((enforce_complete + 1)); done
[[ "$enforce_complete" == '2' ]] || fail "cutover enforce retention kept $enforce_complete complete points, expected 2"
[[ -s "$ret_remote/test-remote/cutover/$enforce_name/manifest.json" && -s "$ret_remote/test-remote/cutover/$new_name/manifest.json" ]] || fail 'cutover enforce retention did not keep newest two'
for pruned_stamp in 20260103T030000Z 20260102T030000Z 20260101T030000Z; do
  [[ ! -e "$ret_remote/test-remote/cutover/${pruned_stamp}-1234-${sha_payload}" ]] || fail "cutover enforce retention failed to prune $pruned_stamp"
done
[[ -d "$ret_remote/test-remote/cutover/$incomplete_name" ]] || fail 'cutover enforce retention deleted incomplete remote directory'
pass 'cutover retention defaults report-only; enforcement keeps newest two complete and preserves incomplete'

# Corrupt retained cutover points and partial listings refuse unsafe purge.
new_cutover_source(){
  local src_name="$1" dst="$2"
  cp -R "$remote/test-remote/cutover/$backup_name" "$dst"
  php -r '$p=$argv[1]; $n=$argv[2]; $m=json_decode((string)file_get_contents($p),true); $m["backup_name"]=$n; file_put_contents($p,json_encode($m,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$dst/manifest.json" "$src_name"
}
seed_two_cutover_points(){
  local root="$1"
  mkdir -p "$root/test-remote/cutover"
  for stamp in 20260101T030000Z 20260102T030000Z; do
    name="$stamp-1234-${sha_payload}"
    new_cutover_source "$name" "$root/test-remote/cutover/$name"
  done
}
# A verified new point is reported OK in report-only mode even when an older
# retained point is corrupt, with no purge; enforcement still fails closed.
report_degraded_root="$tmp/cutover-report-degraded"
seed_two_cutover_points "$report_degraded_root"
printf 'not-json\n' > "$report_degraded_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}/manifest.json"
report_degraded_log="$tmp/cutover-report-degraded.log"; : > "$report_degraded_log"
report_degraded_name="20261231T060039Z-1234-${sha_payload}"
mkdir -p "$backup_root/$report_degraded_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$report_degraded_name/"
out="$(RCLONE_STUB_ROOT="$report_degraded_root" RCLONE_STUB_LOG="$report_degraded_log" run_upload "$backup_root/$report_degraded_name" 'rclone-crypt:test-remote/cutover' 0 2>&1)" || fail "cutover report degraded run failed: $out"
grep -Fq 'CUTOVER_VERIFIED=ok' <<< "$out" || fail 'report degraded run did not verify the new point'
grep -Fq 'status=degraded mode=report' <<< "$out" || fail "report degraded retention marker missing: $out"
grep -Fq "CUTOVER_OFFSITE=ok point=$report_degraded_name" <<< "$out" || fail "report degraded run did not report verified offsite ok: $out"
if grep -Fxq 'purge' "$report_degraded_log"; then fail 'report degraded retention invoked purge'; fi
[[ -s "$report_degraded_root/test-remote/cutover/$report_degraded_name/manifest.json" ]] || fail 'report degraded run did not preserve the verified new point'
[[ -d "$report_degraded_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$report_degraded_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'report degraded run removed an existing retained point'
report_enforce_name="20261231T060040Z-1234-${sha_payload}"
mkdir -p "$backup_root/$report_enforce_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$report_enforce_name/"
rc=0
out="$(RCLONE_STUB_ROOT="$report_degraded_root" RCLONE_STUB_LOG="$report_degraded_log" run_upload "$backup_root/$report_enforce_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted a corrupt older retained point'
grep -Fq 'invalid manifest' <<< "$out" || fail "enforcement corrupt older point reason missing: $out"
if grep -Fxq 'purge' "$report_degraded_log"; then fail 'enforcement corrupt older point invoked purge'; fi
[[ -d "$report_degraded_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$report_degraded_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'enforcement corrupt older point refusal removed an existing point'
pass 'verified new cutover point reports degraded retention without deploy block in report mode while enforcement stays fail-closed'

verified_bad_payload="$tmp/cutover-corrupt-payload"
seed_two_cutover_points "$verified_bad_payload"
printf 'bitrot\n' >> "$verified_bad_payload/test-remote/cutover/20260101T030000Z-1234-${sha_payload}/database.sql"
bad_payload_log="$tmp/cutover-corrupt-payload.log"
: > "$bad_payload_log"
bad_payload_name="20261231T060030Z-1234-${sha_payload}"
mkdir -p "$backup_root/$bad_payload_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$bad_payload_name/"
rc=0
out="$(RCLONE_STUB_ROOT="$verified_bad_payload" RCLONE_STUB_LOG="$bad_payload_log" run_upload "$backup_root/$bad_payload_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted a corrupt retained payload'
grep -Fq 'payload checksum mismatch' <<< "$out" || fail "cutover corrupt retained payload reason missing: $out"
grep -Fq 'refusing unsafe prune' <<< "$out" || fail "cutover corrupt retained payload did not refuse prune: $out"
if grep -Fxq 'purge' "$bad_payload_log"; then fail 'cutover corrupt retained payload still invoked purge'; fi
[[ -d "$verified_bad_payload/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$verified_bad_payload/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'cutover corrupt retained payload refusal deleted an existing point'
verified_bad_manifest="$tmp/cutover-corrupt-manifest"
seed_two_cutover_points "$verified_bad_manifest"
printf 'not-json\n' > "$verified_bad_manifest/test-remote/cutover/20260101T030000Z-1234-${sha_payload}/manifest.json"
bad_manifest_log="$tmp/cutover-corrupt-manifest.log"
: > "$bad_manifest_log"
bad_manifest_name="20261231T060031Z-1234-${sha_payload}"
mkdir -p "$backup_root/$bad_manifest_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$bad_manifest_name/"
rc=0
out="$(RCLONE_STUB_ROOT="$verified_bad_manifest" RCLONE_STUB_LOG="$bad_manifest_log" run_upload "$backup_root/$bad_manifest_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted a corrupt retained manifest'
grep -Fq 'invalid manifest' <<< "$out" || fail "cutover corrupt retained manifest reason missing: $out"
if grep -Fxq 'purge' "$bad_manifest_log"; then fail 'cutover corrupt retained manifest still invoked purge'; fi
[[ -d "$verified_bad_manifest/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$verified_bad_manifest/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'cutover corrupt manifest refusal deleted an existing point'
verified_partial="$tmp/cutover-partial-list"
seed_two_cutover_points "$verified_partial"
partial_log="$tmp/cutover-partial-list.log"
: > "$partial_log"
partial_name="20261231T060032Z-1234-${sha_payload}"
mkdir -p "$backup_root/$partial_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$partial_name/"
rc=0
out="$(RCLONE_STUB_ROOT="$verified_partial" RCLONE_STUB_LOG="$partial_log" RCLONE_STUB_FAIL_POINT_LIST="20260101T030000Z-1234-${sha_payload}" run_upload "$backup_root/$partial_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted a partial retention listing'
grep -Fq 'cannot list remote cutover point for retention' <<< "$out" || fail "cutover partial listing reason missing: $out"
if grep -Fxq 'purge' "$partial_log"; then fail 'cutover partial listing still invoked purge'; fi
[[ -d "$verified_partial/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$verified_partial/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'cutover partial listing refusal deleted an existing point'
pass 'cutover retention refuses corrupt retained points and partial listings without unsafe purge'

# Manifest-bearing damaged cutover point and duplicate directory listing fail closed/keep distinct points.
cutover_damaged_root="$tmp/cutover-damaged"
seed_two_cutover_points "$cutover_damaged_root"
rm -f "$cutover_damaged_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}/before.json"
cutover_damaged_log="$tmp/cutover-damaged.log"; : > "$cutover_damaged_log"
cutover_damaged_name="20261231T060033Z-1234-${sha_payload}"
mkdir -p "$backup_root/$cutover_damaged_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$cutover_damaged_name/"
rc=0
out="$(RCLONE_STUB_ROOT="$cutover_damaged_root" RCLONE_STUB_LOG="$cutover_damaged_log" run_upload "$backup_root/$cutover_damaged_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted a manifest-bearing point with missing payload'
grep -Fq 'manifest-bearing point with missing required files' <<< "$out" || fail "cutover damaged manifest-bearing point reason missing: $out"
if grep -Fxq 'purge' "$cutover_damaged_log"; then fail 'cutover damaged manifest-bearing point still invoked purge'; fi
[[ -d "$cutover_damaged_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$cutover_damaged_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'cutover damaged point refusal deleted an existing point'

cutover_dup_root="$tmp/cutover-duplicate-dirs"
seed_two_cutover_points "$cutover_dup_root"
cutover_dup_log="$tmp/cutover-duplicate-dirs.log"; : > "$cutover_dup_log"
cutover_dup_name="20261231T060034Z-1234-${sha_payload}"
mkdir -p "$backup_root/$cutover_dup_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$cutover_dup_name/"
rc=0
out="$(RCLONE_STUB_ROOT="$cutover_dup_root" RCLONE_STUB_LOG="$cutover_dup_log" RCLONE_STUB_DUPLICATE_DIRS=1 run_upload "$backup_root/$cutover_dup_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted ambiguous duplicate remote point names'
grep -Fq 'ambiguous duplicate point names' <<< "$out" || fail "cutover duplicate listing refusal reason missing: $out"
if grep -Fxq 'purge' "$cutover_dup_log"; then fail 'cutover duplicate listing still invoked purge'; fi
[[ -d "$cutover_dup_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$cutover_dup_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'cutover duplicate listing refusal deleted an existing point'
pass 'cutover retention refuses damaged manifest-bearing points and ambiguous duplicate listings'

# Failed duplicate detection and partial keep output refuse destructive retention.
cutover_fake_uniq="$tmp/cutover-fake-uniq"
mkdir -p "$cutover_fake_uniq"
printf '%s\n' '#!/usr/bin/env bash' 'exit 1' > "$cutover_fake_uniq/uniq"
chmod 755 "$cutover_fake_uniq/uniq"
cutover_uniq_root="$tmp/cutover-uniq-fail"
seed_two_cutover_points "$cutover_uniq_root"
cutover_uniq_log="$tmp/cutover-uniq-fail.log"; : > "$cutover_uniq_log"
cutover_uniq_name="20261231T060035Z-1234-${sha_payload}"
mkdir -p "$backup_root/$cutover_uniq_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$cutover_uniq_name/"
rc=0
out="$(PATH="$cutover_fake_uniq:$PATH" RCLONE_STUB_ROOT="$cutover_uniq_root" RCLONE_STUB_LOG="$cutover_uniq_log" run_upload "$backup_root/$cutover_uniq_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted a failed duplicate-name detection'
grep -Fq 'duplicate-name check failed' <<< "$out" || fail "cutover duplicate-name check failure reason missing: $out"
grep -Fq 'refusing unsafe prune' <<< "$out" || fail "cutover duplicate-name check failure did not refuse prune: $out"
if grep -Fxq 'purge' "$cutover_uniq_log"; then fail 'cutover failed duplicate-name detection still invoked purge'; fi
[[ -d "$cutover_uniq_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$cutover_uniq_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'cutover failed duplicate-name detection deleted an existing point'

REAL_AWK="$(command -v awk)"
[[ -n "$REAL_AWK" ]] || fail 'awk is required for cutover contract'
for keep_mode in one_exit1 one_exit0; do
  fake_keep_dir="$tmp/cutover-fake-keep-$keep_mode"
  mkdir -p "$fake_keep_dir"
  cat > "$fake_keep_dir/awk" <<'AWKSTUB'
#!/usr/bin/env bash
if [[ "$*" == *'-v keep='* ]]; then
  printf '%s\n' "${FAKE_KEEP_LINE:?}"
  if [[ "${FAKE_KEEP_MODE:-}" == 'one_exit1' ]]; then exit 1; fi
  exit 0
fi
exec "$REAL_AWK" "$@"
AWKSTUB
  chmod 755 "$fake_keep_dir/awk"
  cutover_partial_root="$tmp/cutover-partial-$keep_mode"
  seed_two_cutover_points "$cutover_partial_root"
  cutover_partial_log="$tmp/cutover-partial-$keep_mode.log"; : > "$cutover_partial_log"
  cutover_partial_name="20261231T060036Z-1234-${sha_payload}"
  mkdir -p "$backup_root/$cutover_partial_name"
  cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$cutover_partial_name/"
  rc=0
  out="$(PATH="$fake_keep_dir:$PATH" REAL_AWK="$REAL_AWK" FAKE_KEEP_MODE="$keep_mode" FAKE_KEEP_LINE="20260102T030000Z-1234-${sha_payload}" RCLONE_STUB_ROOT="$cutover_partial_root" RCLONE_STUB_LOG="$cutover_partial_log" run_upload "$backup_root/$cutover_partial_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
  [[ "$rc" != 0 ]] || fail "cutover enforcer accepted a partial keep plan ($keep_mode)"
  grep -Eq 'cutover retention plan (unavailable|below two-point minimum); refusing unsafe prune' <<< "$out" || fail "cutover partial keep refusal missing ($keep_mode): $out"
  if grep -Fxq 'purge' "$cutover_partial_log"; then fail "cutover partial keep plan still invoked purge ($keep_mode)"; fi
  [[ -d "$cutover_partial_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$cutover_partial_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "cutover partial keep refusal deleted an existing point ($keep_mode)"
done
pass 'cutover retention refuses failed duplicate detection and partial keep plans without purge'

# Failed keep-membership check after keep validation refuses before any purge.
REAL_GREP="$(command -v grep)"
[[ -n "$REAL_GREP" ]] || fail 'grep is required for cutover contract'
cutover_fake_grep="$tmp/cutover-fake-grep"
mkdir -p "$cutover_fake_grep"
cat > "$cutover_fake_grep/grep" <<'GREPSTUB'
#!/usr/bin/env bash
if [[ -n "${DZN_STUB_FAIL_GREP_PATTERN:-}" && "$*" == *"$DZN_STUB_FAIL_GREP_PATTERN"* ]]; then
  count=0
  if [[ -n "${DZN_STUB_GREP_COUNT_FILE:-}" && -f "$DZN_STUB_GREP_COUNT_FILE" ]]; then count="$("$REAL_GREP" -c . "$DZN_STUB_GREP_COUNT_FILE" 2>/dev/null || true)"; fi
  count=$((count + 1))
  if [[ -n "${DZN_STUB_GREP_COUNT_FILE:-}" ]]; then printf 'x\n' >> "$DZN_STUB_GREP_COUNT_FILE"; fi
  if (( count >= 2 )); then exit 2; fi
fi
exec "$REAL_GREP" "$@"
GREPSTUB
chmod 755 "$cutover_fake_grep/grep"
cutover_membership_root="$tmp/cutover-membership-fail"
seed_two_cutover_points "$cutover_membership_root"
cutover_membership_log="$tmp/cutover-membership-fail.log"; : > "$cutover_membership_log"
cutover_membership_count="$tmp/cutover-membership-grep.count"; : > "$cutover_membership_count"
cutover_membership_name="20261231T060037Z-1234-${sha_payload}"
mkdir -p "$backup_root/$cutover_membership_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$cutover_membership_name/"
rc=0
out="$(PATH="$cutover_fake_grep:$PATH" REAL_GREP="$REAL_GREP" DZN_STUB_FAIL_GREP_PATTERN="20260102T030000Z-1234-${sha_payload}" DZN_STUB_GREP_COUNT_FILE="$cutover_membership_count" RCLONE_STUB_ROOT="$cutover_membership_root" RCLONE_STUB_LOG="$cutover_membership_log" run_upload "$backup_root/$cutover_membership_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'cutover enforcer accepted a failed keep-membership check'
grep -Fq 'keep-membership check failed; refusing unsafe prune' <<< "$out" || fail "cutover keep-membership failure reason missing: $out"
if grep -Fxq 'purge' "$cutover_membership_log"; then fail 'cutover keep-membership failure still invoked purge'; fi
[[ -d "$cutover_membership_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$cutover_membership_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'cutover keep-membership failure deleted an existing point'

# Post-verification retention command failures must be mode-routed: report mode
# emits degraded status and exits zero without purge; enforcement refuses with zero purge.
REAL_SORT="$(command -v sort)"
[[ -n "$REAL_SORT" ]] || fail 'sort is required for cutover contract'
make_cutover_backup_dir(){
  local n="$1"
  mkdir -p "$backup_root/$n"
  cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$n/"
}

fake_sort_dir="$tmp/cutover-fake-sort"
mkdir -p "$fake_sort_dir"
cat > "$fake_sort_dir/sort" <<'SORTSTUB'
#!/usr/bin/env bash
if [[ " $* " == *" -r "* ]]; then exit 2; fi
exec "$REAL_SORT" "$@"
SORTSTUB
chmod 755 "$fake_sort_dir/sort"
sort_fail_root="$tmp/cutover-sort-fail"
seed_two_cutover_points "$sort_fail_root"
sort_report_log="$tmp/cutover-sort-report.log"; : > "$sort_report_log"
sort_report_name="20261231T060050Z-1234-${sha_payload}"
make_cutover_backup_dir "$sort_report_name"
out="$(PATH="$fake_sort_dir:$PATH" REAL_SORT="$REAL_SORT" RCLONE_STUB_ROOT="$sort_fail_root" RCLONE_STUB_LOG="$sort_report_log" run_upload "$backup_root/$sort_report_name" 'rclone-crypt:test-remote/cutover' 0 2>&1)" || fail "sort-failure report mode failed to degrade cleanly: $out"
grep -Fq 'status=degraded mode=report' <<< "$out" || fail "sort-failure report mode missing degraded marker: $out"
grep -Fq "CUTOVER_OFFSITE=ok point=$sort_report_name" <<< "$out" || fail "sort-failure report mode did not report verified offsite ok: $out"
if grep -Fxq 'purge' "$sort_report_log"; then fail 'sort-failure report mode invoked purge'; fi
[[ -s "$sort_fail_root/test-remote/cutover/$sort_report_name/manifest.json" ]] || fail 'sort-failure report mode removed the verified new point'
[[ -d "$sort_fail_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$sort_fail_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'sort-failure report mode removed existing points'
sort_enforce_log="$tmp/cutover-sort-enforce.log"; : > "$sort_enforce_log"
sort_enforce_name="20261231T060051Z-1234-${sha_payload}"
make_cutover_backup_dir "$sort_enforce_name"
rc=0
out="$(PATH="$fake_sort_dir:$PATH" REAL_SORT="$REAL_SORT" RCLONE_STUB_ROOT="$sort_fail_root" RCLONE_STUB_LOG="$sort_enforce_log" run_upload "$backup_root/$sort_enforce_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'sort-failure enforcement unexpectedly succeeded'
grep -Fq 'inventory sort failed' <<< "$out" || fail "sort-failure enforcement reason missing: $out"
if grep -Fxq 'purge' "$sort_enforce_log"; then fail 'sort-failure enforcement invoked purge'; fi
[[ -d "$sort_fail_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$sort_fail_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'sort-failure enforcement removed existing points'

fake_awk_dir="$tmp/cutover-fake-awk-count"
mkdir -p "$fake_awk_dir"
cat > "$fake_awk_dir/awk" <<'AWKCOUNTSTUB'
#!/usr/bin/env bash
if [[ "$*" == *'END{print n+0}'* ]]; then exit 2; fi
exec "$REAL_AWK" "$@"
AWKCOUNTSTUB
chmod 755 "$fake_awk_dir/awk"
count_fail_root="$tmp/cutover-count-fail"
seed_two_cutover_points "$count_fail_root"
count_report_log="$tmp/cutover-count-report.log"; : > "$count_report_log"
count_report_name="20261231T060052Z-1234-${sha_payload}"
make_cutover_backup_dir "$count_report_name"
out="$(PATH="$fake_awk_dir:$PATH" REAL_AWK="$REAL_AWK" RCLONE_STUB_ROOT="$count_fail_root" RCLONE_STUB_LOG="$count_report_log" run_upload "$backup_root/$count_report_name" 'rclone-crypt:test-remote/cutover' 0 2>&1)" || fail "count-failure report mode failed to degrade cleanly: $out"
grep -Fq 'status=degraded mode=report' <<< "$out" || fail "count-failure report mode missing degraded marker: $out"
if grep -Fxq 'purge' "$count_report_log"; then fail 'count-failure report mode invoked purge'; fi
count_enforce_log="$tmp/cutover-count-enforce.log"; : > "$count_enforce_log"
count_enforce_name="20261231T060053Z-1234-${sha_payload}"
make_cutover_backup_dir "$count_enforce_name"
rc=0
out="$(PATH="$fake_awk_dir:$PATH" REAL_AWK="$REAL_AWK" RCLONE_STUB_ROOT="$count_fail_root" RCLONE_STUB_LOG="$count_enforce_log" run_upload "$backup_root/$count_enforce_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'count-failure enforcement unexpectedly succeeded'
grep -Fq 'count failed' <<< "$out" || fail "count-failure enforcement reason missing: $out"
if grep -Fxq 'purge' "$count_enforce_log"; then fail 'count-failure enforcement invoked purge'; fi

fake_grep_dir="$tmp/cutover-fake-grep-presence"
mkdir -p "$fake_grep_dir"
cat > "$fake_grep_dir/grep" <<'GREPPRESENCESTUB'
#!/usr/bin/env bash
if [[ " $* " == *" -Fxq "* ]]; then
  last="${@: -1}"
  state="${DZN_STUB_GREP_STATE:?}.$(printf '%s' "$last" | tr -c 'A-Za-z0-9._-' '_')"
  count=0
  [[ -f "$state" ]] && count="$(cat "$state")"
  count=$((count + 1))
  printf '%s\n' "$count" > "$state"
  if [[ "$last" == 'manifest.json' && "$count" -ge "${DZN_STUB_MANIFEST_ERROR_FROM:-999}" ]]; then exit 2; fi
  if [[ "$last" == 'before.json' && "$count" -ge "${DZN_STUB_BEFORE_MISS_FROM:-999}" ]]; then exit 1; fi
fi
exec "$REAL_GREP" "$@"
GREPPRESENCESTUB
chmod 755 "$fake_grep_dir/grep"
grep_fail_root="$tmp/cutover-grep-presence-fail"
seed_two_cutover_points "$grep_fail_root"
grep_state_dir="$tmp/cutover-grep-state"; mkdir -p "$grep_state_dir"
grep_report_state="$grep_state_dir/report"; rm -f "$grep_report_state".*
grep_report_log="$tmp/cutover-grep-report.log"; : > "$grep_report_log"
grep_report_name="20261231T060054Z-1234-${sha_payload}"
make_cutover_backup_dir "$grep_report_name"
out="$(PATH="$fake_grep_dir:$PATH" REAL_GREP="$REAL_GREP" DZN_STUB_GREP_STATE="$grep_report_state" DZN_STUB_MANIFEST_ERROR_FROM=4 RCLONE_STUB_ROOT="$grep_fail_root" RCLONE_STUB_LOG="$grep_report_log" run_upload "$backup_root/$grep_report_name" 'rclone-crypt:test-remote/cutover' 0 2>&1)" || fail "grep-error report mode failed to degrade cleanly: $out"
grep -Fq 'status=degraded mode=report' <<< "$out" || fail "grep-error report mode missing degraded marker: $out"
grep -Fq 'file-presence check failed' <<< "$out" || fail "grep-error report mode missing file-presence reason: $out"
if grep -Fxq 'purge' "$grep_report_log"; then fail 'grep-error report mode invoked purge'; fi
grep_enforce_state="$grep_state_dir/enforce"; rm -f "$grep_enforce_state".*
grep_enforce_log="$tmp/cutover-grep-enforce.log"; : > "$grep_enforce_log"
grep_enforce_name="20261231T060055Z-1234-${sha_payload}"
make_cutover_backup_dir "$grep_enforce_name"
rc=0
out="$(PATH="$fake_grep_dir:$PATH" REAL_GREP="$REAL_GREP" DZN_STUB_GREP_STATE="$grep_enforce_state" DZN_STUB_MANIFEST_ERROR_FROM=4 DZN_STUB_BEFORE_MISS_FROM=4 RCLONE_STUB_ROOT="$grep_fail_root" RCLONE_STUB_LOG="$grep_enforce_log" run_upload "$backup_root/$grep_enforce_name" 'rclone-crypt:test-remote/cutover' 1 2>&1)" || rc=$?
[[ "$rc" != 0 ]] || fail 'grep manifest-presence error enforcement unexpectedly succeeded'
grep -Fq 'manifest-presence check failed' <<< "$out" || fail "grep manifest-presence error enforcement reason missing: $out"
if grep -Fxq 'purge' "$grep_enforce_log"; then fail 'grep manifest-presence error enforcement invoked purge'; fi
[[ -d "$grep_fail_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$grep_fail_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail 'grep presence-error refusal removed existing points'
pass 'post-verification sort/count/file-presence failures degrade report mode without purge and refuse enforcement'

# New-point verification must require successful remote commands as well as
# matching output; report mode may degrade only historical retention faults.
verify_seq=0
for verify_case in listing payload_read manifest_read; do
  for verify_mode in 0 1; do
    verify_seq=$((verify_seq + 1))
    verify_time="$(printf '0610%02d' "$verify_seq")"
    verify_root="$tmp/cutover-verify-$verify_case-$verify_mode"
    seed_two_cutover_points "$verify_root"
    verify_log="$tmp/cutover-verify-$verify_case-$verify_mode.log"; : > "$verify_log"
    verify_name="20261231T${verify_time}Z-1234-${sha_payload}"
    make_cutover_backup_dir "$verify_name"
    rc=0
    case "$verify_case" in
      listing) out="$(RCLONE_STUB_FAIL_LSF_AFTER_OUTPUT=1 RCLONE_STUB_ROOT="$verify_root" RCLONE_STUB_LOG="$verify_log" run_upload "$backup_root/$verify_name" 'rclone-crypt:test-remote/cutover' "$verify_mode" 2>&1)" || rc=$? ;;
      payload_read) out="$(RCLONE_STUB_CAT_EXIT_AFTER_FILE=database.sql RCLONE_STUB_ROOT="$verify_root" RCLONE_STUB_LOG="$verify_log" run_upload "$backup_root/$verify_name" 'rclone-crypt:test-remote/cutover' "$verify_mode" 2>&1)" || rc=$? ;;
      manifest_read) out="$(RCLONE_STUB_CAT_EXIT_AFTER_FILE=manifest.json RCLONE_STUB_ROOT="$verify_root" RCLONE_STUB_LOG="$verify_log" run_upload "$backup_root/$verify_name" 'rclone-crypt:test-remote/cutover' "$verify_mode" 2>&1)" || rc=$? ;;
    esac
    [[ "$rc" != 0 ]] || fail "new-point $verify_case failure was accepted in mode $verify_mode"
    if grep -Fq 'CUTOVER_VERIFIED=ok' <<< "$out"; then fail "new-point $verify_case failure emitted verified marker in mode $verify_mode: $out"; fi
    if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail "new-point $verify_case failure emitted ok marker in mode $verify_mode: $out"; fi
    case "$verify_case" in
      listing) grep -Fq 'remote cutover payload listing failed' <<< "$out" || fail "new-point listing failure reason missing: $out" ;;
      payload_read) grep -Fq 'remote checksum read failed for database.sql' <<< "$out" || fail "new-point payload read failure reason missing: $out" ;;
      manifest_read) grep -Fq 'remote manifest checksum read failed' <<< "$out" || fail "new-point manifest read failure reason missing: $out" ;;
    esac
    if grep -Fxq 'purge' "$verify_log"; then fail "new-point $verify_case failure invoked purge in mode $verify_mode"; fi
    [[ ! -e "$verify_root/test-remote/cutover/$verify_name/manifest.json" ]] || fail "new-point $verify_case failure left an unverified manifest in mode $verify_mode"
    [[ -d "$verify_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$verify_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "new-point $verify_case failure removed existing points in mode $verify_mode"
  done
done
pass 'new-point listing/readback command failures fail before verified/ok markers and never purge in either mode'

# A failed first post-publication listing has not proven manifest uniqueness:
# preserve it, fail hard, emit operator warning, never delete/purge (both modes).
manifest_seq=0
for manifest_mode in 0 1; do
  manifest_seq=$((manifest_seq + 1))
  manifest_time="$(printf '0620%02d' "$manifest_seq")"
  manifest_root="$tmp/cutover-postmanifest-$manifest_mode"
  seed_two_cutover_points "$manifest_root"
  manifest_log="$tmp/cutover-postmanifest-$manifest_mode.log"; : > "$manifest_log"
  manifest_name="20261231T${manifest_time}Z-1234-${sha_payload}"
  make_cutover_backup_dir "$manifest_name"
  rc=0
  out="$(RCLONE_STUB_FAIL_LSF_WITH_MANIFEST=1 RCLONE_STUB_ROOT="$manifest_root" RCLONE_STUB_LOG="$manifest_log" run_upload "$backup_root/$manifest_name" 'rclone-crypt:test-remote/cutover' "$manifest_mode" 2>&1)" || rc=$?
  [[ "$rc" != 0 ]] || fail "post-manifest listing failure accepted in mode $manifest_mode"
  if grep -Fq 'CUTOVER_VERIFIED=ok' <<< "$out"; then fail "post-manifest listing failure emitted verified marker in mode $manifest_mode"; fi
  if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail "post-manifest listing failure emitted ok marker in mode $manifest_mode"; fi
  grep -Fq 'remote cutover point listing failed' <<< "$out" || fail "post-manifest listing failure reason missing in mode $manifest_mode: $out"
  grep -Fq 'not removing completion manifest' <<< "$out" || fail "post-manifest listing failure missing preservation warning in mode $manifest_mode: $out"
  grep -Fq 'operator verification required' <<< "$out" || fail "post-manifest listing failure missing operator warning in mode $manifest_mode: $out"
  if grep -Fxq 'deletefile' "$manifest_log"; then fail "post-manifest listing failure invoked deletefile in mode $manifest_mode"; fi
  if grep -Fxq 'purge' "$manifest_log"; then fail "post-manifest listing failure invoked purge in mode $manifest_mode"; fi
  [[ -e "$manifest_root/test-remote/cutover/$manifest_name/manifest.json" ]] || fail "post-manifest listing failure removed manifest without uniqueness proof in mode $manifest_mode"
  [[ -d "$manifest_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$manifest_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "post-manifest listing failure removed historical points in mode $manifest_mode"
done

# Cleanup failure after successful uniqueness proof is reported explicitly while
# still failing upload, attempting deletefile but never purging (both modes).
for cleanup_mode in 0 1; do
  manifest_seq=$((manifest_seq + 1))
  cleanup_time="$(printf '0621%02d' "$manifest_seq")"
  cleanup_root="$tmp/cutover-manifest-cleanup-failure-$cleanup_mode"
  seed_two_cutover_points "$cleanup_root"
  cleanup_log="$tmp/cutover-manifest-cleanup-failure-$cleanup_mode.log"; : > "$cleanup_log"
  cleanup_name="20261231T${cleanup_time}Z-1234-${sha_payload}"
  make_cutover_backup_dir "$cleanup_name"
  rc=0
  out="$(RCLONE_STUB_CAT_EXIT_AFTER_FILE=manifest.json RCLONE_STUB_FAIL_DELETE_MANIFEST=1 RCLONE_STUB_ROOT="$cleanup_root" RCLONE_STUB_LOG="$cleanup_log" run_upload "$backup_root/$cleanup_name" 'rclone-crypt:test-remote/cutover' "$cleanup_mode" 2>&1)" || rc=$?
  [[ "$rc" != 0 ]] || fail "uniqueness-proven cleanup failure accepted in mode $cleanup_mode"
  if grep -Fq 'CUTOVER_VERIFIED=ok' <<< "$out"; then fail "cleanup-failure run emitted verified marker in mode $cleanup_mode"; fi
  if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail "cleanup-failure run emitted ok marker in mode $cleanup_mode"; fi
  grep -Fq 'remote manifest checksum read failed' <<< "$out" || fail "cleanup-failure readback reason missing in mode $cleanup_mode: $out"
  grep -Fq 'could not remove unverified completion manifest' <<< "$out" || fail "post-manifest cleanup failure warning missing in mode $cleanup_mode: $out"
  grep -Fxq 'deletefile' "$cleanup_log" || fail "cleanup-failure run did not attempt deletefile after uniqueness proof in mode $cleanup_mode"
  if grep -Fxq 'purge' "$cleanup_log"; then fail "cleanup-failure run invoked purge in mode $cleanup_mode"; fi
  [[ -e "$cleanup_root/test-remote/cutover/$cleanup_name/manifest.json" ]] || fail "cleanup-failure fixture did not preserve manifest after failed delete in mode $cleanup_mode"
  [[ -d "$cleanup_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$cleanup_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "cleanup-failure run removed historical points in mode $cleanup_mode"
done

# A current-point defect discovered during retention after initial verification
# must fail closed in both modes, clean up its manifest, and never purge.
for retention_mode in 0 1; do
  manifest_seq=$((manifest_seq + 1))
  retention_time="$(printf '0622%02d' "$manifest_seq")"
  retention_root="$tmp/cutover-current-retention-$retention_mode"
  seed_two_cutover_points "$retention_root"
  retention_log="$tmp/cutover-current-retention-$retention_mode.log"; : > "$retention_log"
  retention_name="20261231T${retention_time}Z-1234-${sha_payload}"
  make_cutover_backup_dir "$retention_name"
  retention_count="$tmp/cutover-current-retention-$retention_mode.count"; rm -f "$retention_count"
  rc=0
  out="$(RCLONE_STUB_ROOT="$retention_root" RCLONE_STUB_LOG="$retention_log" RCLONE_STUB_LSF_MANIFEST_COUNT_FILE="$retention_count" RCLONE_STUB_LSF_MANIFEST_COUNT_NAME="$retention_name" RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_GE=before.json RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_FROM=2 run_upload "$backup_root/$retention_name" 'rclone-crypt:test-remote/cutover' "$retention_mode" 2>&1)" || rc=$?
  [[ "$rc" != 0 ]] || fail "current-point retention defect accepted in mode $retention_mode"
  if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail "current-point retention defect emitted ok marker in mode $retention_mode"; fi
  grep -Fq 'current cutover point verification failed' <<< "$out" || fail "current-point retention defect reason missing in mode $retention_mode: $out"
  if grep -Fxq 'purge' "$retention_log"; then fail "current-point retention defect invoked purge in mode $retention_mode"; fi
  [[ ! -e "$retention_root/test-remote/cutover/$retention_name/manifest.json" ]] || fail "current-point retention defect left the manifest behind in mode $retention_mode"
  [[ -d "$retention_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$retention_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "current-point retention defect removed historical points in mode $retention_mode"
done
pass 'post-manifest listing failures clean current manifest/report cleanup failure and current-point retention defects fail closed in both modes'

# A corrupt historical point must not short-circuit current-point checks:
# missing-current and damaged-current cases fail closed in both modes.
for current_issue in missing damaged; do
  for issue_mode in 0 1; do
    manifest_seq=$((manifest_seq + 1))
    issue_time="$(printf '0630%02d' "$manifest_seq")"
    issue_root="$tmp/cutover-current-issue-$current_issue-$issue_mode"
    seed_two_cutover_points "$issue_root"
    printf 'not-json\n' > "$issue_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}/manifest.json"
    issue_log="$tmp/cutover-current-issue-$current_issue-$issue_mode.log"; : > "$issue_log"
    issue_name="20261231T${issue_time}Z-1234-${sha_payload}"
    make_cutover_backup_dir "$issue_name"
    issue_count="$tmp/cutover-current-issue-$current_issue-$issue_mode.count"; rm -f "$issue_count"
    rc=0
    if [[ "$current_issue" == 'missing' ]]; then
      out="$(RCLONE_STUB_ROOT="$issue_root" RCLONE_STUB_LOG="$issue_log" RCLONE_STUB_OMIT_DIRS_NAME="$issue_name" run_upload "$backup_root/$issue_name" 'rclone-crypt:test-remote/cutover' "$issue_mode" 2>&1)" || rc=$?
      expected_reason='point is missing from remote retention inventory'
    else
      out="$(RCLONE_STUB_ROOT="$issue_root" RCLONE_STUB_LOG="$issue_log" RCLONE_STUB_LSF_MANIFEST_COUNT_FILE="$issue_count" RCLONE_STUB_LSF_MANIFEST_COUNT_NAME="$issue_name" RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_GE=before.json RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_FROM=2 run_upload "$backup_root/$issue_name" 'rclone-crypt:test-remote/cutover' "$issue_mode" 2>&1)" || rc=$?
      expected_reason='current cutover point verification failed'
    fi
    [[ "$rc" != 0 ]] || fail "corrupt-historical $current_issue current point accepted in mode $issue_mode"
    if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail "corrupt-historical $current_issue emitted ok marker in mode $issue_mode"; fi
    grep -Fq "$expected_reason" <<< "$out" || fail "corrupt-historical $current_issue reason missing in mode $issue_mode: $out"
    if grep -Fxq 'purge' "$issue_log"; then fail "corrupt-historical $current_issue invoked purge in mode $issue_mode"; fi
    [[ -d "$issue_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$issue_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "corrupt-historical $current_issue removed historical points in mode $issue_mode"
  done
done

# Ambiguous current point/manifest paths must hard fail without attempting
# deletefile on an ambiguous path or purging, reporting operator verification.
for ambiguity_case in duplicate_dir duplicate_manifest; do
  for ambiguity_mode in 0 1; do
    manifest_seq=$((manifest_seq + 1))
    ambiguity_time="$(printf '0640%02d' "$manifest_seq")"
    ambiguity_root="$tmp/cutover-ambiguity-$ambiguity_case-$ambiguity_mode"
    seed_two_cutover_points "$ambiguity_root"
    ambiguity_log="$tmp/cutover-ambiguity-$ambiguity_case-$ambiguity_mode.log"; : > "$ambiguity_log"
    ambiguity_name="20261231T${ambiguity_time}Z-1234-${sha_payload}"
    make_cutover_backup_dir "$ambiguity_name"
    rc=0
    if [[ "$ambiguity_case" == 'duplicate_dir' ]]; then
      out="$(RCLONE_STUB_ROOT="$ambiguity_root" RCLONE_STUB_LOG="$ambiguity_log" RCLONE_STUB_DUPLICATE_DIRS=1 run_upload "$backup_root/$ambiguity_name" 'rclone-crypt:test-remote/cutover' "$ambiguity_mode" 2>&1)" || rc=$?
    else
      out="$(RCLONE_STUB_ROOT="$ambiguity_root" RCLONE_STUB_LOG="$ambiguity_log" RCLONE_STUB_DUPLICATE_MANIFEST_FOR="$ambiguity_name" run_upload "$backup_root/$ambiguity_name" 'rclone-crypt:test-remote/cutover' "$ambiguity_mode" 2>&1)" || rc=$?
    fi
    [[ "$rc" != 0 ]] || fail "ambiguous $ambiguity_case accepted in mode $ambiguity_mode"
    if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail "ambiguous $ambiguity_case emitted ok marker in mode $ambiguity_mode"; fi
    if [[ "$ambiguity_case" == 'duplicate_dir' ]]; then
      grep -Fq 'current cutover point verification failed' <<< "$out" || fail "ambiguous $ambiguity_case reason missing in mode $ambiguity_mode: $out"
    else
      grep -Fq 'listing is ambiguous or unexpected' <<< "$out" || fail "ambiguous $ambiguity_case reason missing in mode $ambiguity_mode: $out"
    fi
    grep -Fq 'operator verification required' <<< "$out" || fail "ambiguous $ambiguity_case operator verification warning missing in mode $ambiguity_mode: $out"
    if grep -Fxq 'deletefile' "$ambiguity_log"; then fail "ambiguous $ambiguity_case invoked deletefile in mode $ambiguity_mode"; fi
    if grep -Fxq 'purge' "$ambiguity_log"; then fail "ambiguous $ambiguity_case invoked purge in mode $ambiguity_mode"; fi
    [[ -e "$ambiguity_root/test-remote/cutover/$ambiguity_name/manifest.json" ]] || fail "ambiguous $ambiguity_case manifest unexpectedly removed in mode $ambiguity_mode"
    [[ -d "$ambiguity_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$ambiguity_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "ambiguous $ambiguity_case removed historical points in mode $ambiguity_mode"
  done
done
pass 'corrupt historical faults cannot short-circuit current-point checks; ambiguous current paths refuse deletefile/purge with operator warning'

# Missing current manifest during retention must fail before any corrupt or
# duplicate historical point can return degraded success; preserve manifest and
# require operator verification (both modes).
for hist_issue in corrupt duplicate; do
  for missing_manifest_mode in 0 1; do
    manifest_seq=$((manifest_seq + 1))
    missing_time="$(printf '0650%02d' "$manifest_seq")"
    missing_root="$tmp/cutover-missing-manifest-$hist_issue-$missing_manifest_mode"
    seed_two_cutover_points "$missing_root"
    missing_env=()
    if [[ "$hist_issue" == 'corrupt' ]]; then
      printf 'not-json\n' > "$missing_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}/manifest.json"
    else
      missing_env=(RCLONE_STUB_DUPLICATE_DIR_NAME="20260101T030000Z-1234-${sha_payload}")
    fi
    missing_log="$tmp/cutover-missing-manifest-$hist_issue-$missing_manifest_mode.log"; : > "$missing_log"
    missing_name="20261231T${missing_time}Z-1234-${sha_payload}"
    make_cutover_backup_dir "$missing_name"
    missing_count="$tmp/cutover-missing-manifest-$hist_issue-$missing_manifest_mode.count"; rm -f "$missing_count"
    rc=0
    if [[ "$hist_issue" == 'corrupt' ]]; then
      out="$(RCLONE_STUB_ROOT="$missing_root" RCLONE_STUB_LOG="$missing_log" RCLONE_STUB_LSF_MANIFEST_COUNT_FILE="$missing_count" RCLONE_STUB_LSF_MANIFEST_COUNT_NAME="$missing_name" RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_GE=manifest.json RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_FROM=2 run_upload "$backup_root/$missing_name" 'rclone-crypt:test-remote/cutover' "$missing_manifest_mode" 2>&1)" || rc=$?
    else
      out="$(RCLONE_STUB_ROOT="$missing_root" RCLONE_STUB_LOG="$missing_log" RCLONE_STUB_LSF_MANIFEST_COUNT_FILE="$missing_count" RCLONE_STUB_LSF_MANIFEST_COUNT_NAME="$missing_name" RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_GE=manifest.json RCLONE_STUB_OMIT_FILE_ON_MANIFEST_LIST_FROM=2 RCLONE_STUB_DUPLICATE_DIR_NAME="20260101T030000Z-1234-${sha_payload}" run_upload "$backup_root/$missing_name" 'rclone-crypt:test-remote/cutover' "$missing_manifest_mode" 2>&1)" || rc=$?
    fi
    [[ "$rc" != 0 ]] || fail "missing current manifest with $hist_issue historical point accepted in mode $missing_manifest_mode"
    if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail "missing current manifest with $hist_issue historical emitted ok marker in mode $missing_manifest_mode"; fi
    grep -Fq 'current cutover point verification failed' <<< "$out" || fail "missing current manifest with $hist_issue historical reason missing in mode $missing_manifest_mode: $out"
    grep -Fq 'operator verification required' <<< "$out" || fail "missing current manifest with $hist_issue historical operator warning missing in mode $missing_manifest_mode: $out"
    if grep -Fxq 'deletefile' "$missing_log"; then fail "missing current manifest with $hist_issue historical invoked deletefile in mode $missing_manifest_mode"; fi
    if grep -Fxq 'purge' "$missing_log"; then fail "missing current manifest with $hist_issue historical invoked purge in mode $missing_manifest_mode"; fi
    [[ -e "$missing_root/test-remote/cutover/$missing_name/manifest.json" ]] || fail "missing current manifest fixture manifest unexpectedly removed in mode $missing_manifest_mode"
    [[ -d "$missing_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$missing_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "missing current manifest fixture removed historical points in mode $missing_manifest_mode"
  done
done

# Duplicate manifest entries in the first post-publication listing followed by a
# failed readback must not trigger deletefile or purge (both modes).
for dup_manifest_mode in 0 1; do
  manifest_seq=$((manifest_seq + 1))
  dup_time="$(printf '0660%02d' "$manifest_seq")"
  dup_root="$tmp/cutover-dup-manifest-read-$dup_manifest_mode"
  seed_two_cutover_points "$dup_root"
  dup_log="$tmp/cutover-dup-manifest-read-$dup_manifest_mode.log"; : > "$dup_log"
  dup_name="20261231T${dup_time}Z-1234-${sha_payload}"
  make_cutover_backup_dir "$dup_name"
  rc=0
  out="$(RCLONE_STUB_ROOT="$dup_root" RCLONE_STUB_LOG="$dup_log" RCLONE_STUB_DUPLICATE_MANIFEST_FOR="$dup_name" RCLONE_STUB_CAT_EXIT_AFTER_FILE=manifest.json run_upload "$backup_root/$dup_name" 'rclone-crypt:test-remote/cutover' "$dup_manifest_mode" 2>&1)" || rc=$?
  [[ "$rc" != 0 ]] || fail "duplicate post-publication manifest accepted in mode $dup_manifest_mode"
  if grep -Fq 'CUTOVER_VERIFIED=ok' <<< "$out"; then fail "duplicate post-publication manifest emitted verified marker in mode $dup_manifest_mode"; fi
  if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail "duplicate post-publication manifest emitted ok marker in mode $dup_manifest_mode"; fi
  grep -Fq 'ambiguous or unexpected' <<< "$out" || fail "duplicate post-publication manifest reason missing in mode $dup_manifest_mode: $out"
  grep -Fq 'operator verification required' <<< "$out" || fail "duplicate post-publication manifest operator warning missing in mode $dup_manifest_mode: $out"
  if grep -Fxq 'deletefile' "$dup_log"; then fail "duplicate post-publication manifest invoked deletefile in mode $dup_manifest_mode"; fi
  if grep -Fxq 'purge' "$dup_log"; then fail "duplicate post-publication manifest invoked purge in mode $dup_manifest_mode"; fi
  [[ -e "$dup_root/test-remote/cutover/$dup_name/manifest.json" ]] || fail "duplicate post-publication manifest unexpectedly removed in mode $dup_manifest_mode"
  [[ -d "$dup_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$dup_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "duplicate post-publication manifest removed historical points in mode $dup_manifest_mode"
done

# A failed current-point listing or failed duplicate-file uniqueness check during
# retention must hard fail without deletefile/purge and report operator verification.
REAL_UNIQ="$(command -v uniq)"
[[ -n "$REAL_UNIQ" ]] || fail 'uniq is required for cutover contract'
fake_uniq_dir="$tmp/cutover-fake-uniq-filecheck"
mkdir -p "$fake_uniq_dir"
cat > "$fake_uniq_dir/uniq" <<'UNIQSTUB'
#!/usr/bin/env bash
tmpin="$(mktemp)"
cat > "$tmpin"
lines="$(wc -l < "$tmpin" | tr -d ' ')"
if (( lines >= 5 )); then rm -f "$tmpin"; exit 2; fi
"$REAL_UNIQ" "$@" < "$tmpin"
rc=$?
rm -f "$tmpin"
exit "$rc"
UNIQSTUB
chmod 755 "$fake_uniq_dir/uniq"
for ret_fault in listing uniqueness; do
  for ret_fault_mode in 0 1; do
    manifest_seq=$((manifest_seq + 1))
    fault_time="$(printf '0670%02d' "$manifest_seq")"
    fault_root="$tmp/cutover-retention-fault-$ret_fault-$ret_fault_mode"
    seed_two_cutover_points "$fault_root"
    fault_log="$tmp/cutover-retention-fault-$ret_fault-$ret_fault_mode.log"; : > "$fault_log"
    fault_name="20261231T${fault_time}Z-1234-${sha_payload}"
    make_cutover_backup_dir "$fault_name"
    fault_count="$tmp/cutover-retention-fault-$ret_fault-$ret_fault_mode.count"; rm -f "$fault_count"
    rc=0
    if [[ "$ret_fault" == 'listing' ]]; then
      out="$(RCLONE_STUB_ROOT="$fault_root" RCLONE_STUB_LOG="$fault_log" RCLONE_STUB_LSF_MANIFEST_COUNT_FILE="$fault_count" RCLONE_STUB_LSF_MANIFEST_COUNT_NAME="$fault_name" RCLONE_STUB_FAIL_LSF_ON_RETENTION=1 run_upload "$backup_root/$fault_name" 'rclone-crypt:test-remote/cutover' "$ret_fault_mode" 2>&1)" || rc=$?
      expected_fault_reason='cannot list remote cutover point for retention'
    else
      out="$(PATH="$fake_uniq_dir:$PATH" REAL_UNIQ="$REAL_UNIQ" RCLONE_STUB_ROOT="$fault_root" RCLONE_STUB_LOG="$fault_log" run_upload "$backup_root/$fault_name" 'rclone-crypt:test-remote/cutover' "$ret_fault_mode" 2>&1)" || rc=$?
      expected_fault_reason='duplicate-file check failed'
    fi
    [[ "$rc" != 0 ]] || fail "retention $ret_fault failure accepted in mode $ret_fault_mode"
    if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail "retention $ret_fault failure emitted ok marker in mode $ret_fault_mode"; fi
    grep -Fq "$expected_fault_reason" <<< "$out" || fail "retention $ret_fault failure reason missing in mode $ret_fault_mode: $out"
    grep -Fq 'operator verification required' <<< "$out" || fail "retention $ret_fault failure operator warning missing in mode $ret_fault_mode: $out"
    if grep -Fxq 'deletefile' "$fault_log"; then fail "retention $ret_fault failure invoked deletefile in mode $ret_fault_mode"; fi
    if grep -Fxq 'purge' "$fault_log"; then fail "retention $ret_fault failure invoked purge in mode $ret_fault_mode"; fi
    [[ -e "$fault_root/test-remote/cutover/$fault_name/manifest.json" ]] || fail "retention $ret_fault failure unexpectedly removed manifest in mode $ret_fault_mode"
    [[ -d "$fault_root/test-remote/cutover/20260101T030000Z-1234-${sha_payload}" && -d "$fault_root/test-remote/cutover/20260102T030000Z-1234-${sha_payload}" ]] || fail "retention $ret_fault failure removed historical points in mode $ret_fault_mode"
  done
done
pass 'missing current manifest cannot be masked by historical faults; duplicate manifest listing and failed current listing/uniqueness refuse deletefile/purge with operator warning'

# A timestamp-ordering anomaly that would exclude the current verified point
# from the keep set must refuse enforcement without purge and in report mode
# preserve the new point without proposing its deletion.
future_seq=0
for future_mode in 0 1; do
  future_seq=$((future_seq + 1))
  future_root="$tmp/cutover-future-ordering-$future_mode"
  mkdir -p "$future_root/test-remote/cutover"
  for future_stamp in 20270101T030000Z 20270102T030000Z; do
    future_name_saved="${future_stamp}-1234-${sha_payload}"
    new_cutover_source "$future_name_saved" "$future_root/test-remote/cutover/$future_name_saved"
  done
  future_log="$tmp/cutover-future-ordering-$future_mode.log"; : > "$future_log"
  future_new_time="$(printf '0700%02d' "$future_seq")"
  future_new_name="20261231T${future_new_time}Z-1234-${sha_payload}"
  make_cutover_backup_dir "$future_new_name"
  rc=0
  out="$(RCLONE_STUB_ROOT="$future_root" RCLONE_STUB_LOG="$future_log" run_upload "$backup_root/$future_new_name" 'rclone-crypt:test-remote/cutover' "$future_mode" 2>&1)" || rc=$?
  if [[ "$future_mode" == '1' ]]; then
    [[ "$rc" != 0 ]] || fail 'future-ordering enforcement accepted exclusion of current verified point'
    if grep -Fq 'CUTOVER_OFFSITE=ok' <<< "$out"; then fail 'future-ordering enforcement emitted offsite success for excluded current point'; fi
    grep -Fq 'excludes the current verified point' <<< "$out" || fail "future-ordering enforcement ordering-anomaly reason missing: $out"
  else
    [[ "$rc" == 0 ]] || fail "future-ordering report mode did not degrade cleanly: $out"
    grep -Fq 'status=degraded mode=report' <<< "$out" || fail "future-ordering report mode missing degraded marker: $out"
    grep -Fq 'excludes the current verified point' <<< "$out" || fail "future-ordering report mode ordering-anomaly reason missing: $out"
    if grep -Fq "CUTOVER_PLANNED_REMOTE_PRUNE $future_new_name" <<< "$out"; then fail 'future-ordering report mode proposed deleting current verified point'; fi
  fi
  if grep -Fxq 'purge' "$future_log"; then fail "future-ordering mode $future_mode invoked purge"; fi
  [[ -s "$future_root/test-remote/cutover/$future_new_name/manifest.json" ]] || fail "future-ordering mode $future_mode removed or damaged current point"
  [[ -d "$future_root/test-remote/cutover/20270101T030000Z-1234-${sha_payload}" && -d "$future_root/test-remote/cutover/20270102T030000Z-1234-${sha_payload}" ]] || fail "future-ordering mode $future_mode removed future points"
done
pass 'timestamp-ordering anomaly excluding current verified point refuses enforcement without purge and preserves it in report mode'

# A valid inventory larger than typical pipe buffering must succeed in report mode
# without SIGPIPE and keep exactly the newest two distinct points.
large_root="$tmp/cutover-large-report"
large_remote="$large_root/test-remote/cutover"
mkdir -p "$large_remote"
large_template="$remote/test-remote/cutover/$backup_name"
large_digits="$(printf '%0187d' 0)"
for i in $(seq 0 259); do
  large_id="$(printf '%03d' "$i")$large_digits"
  large_stamp_name="20260101T000000Z-${large_id}-${sha_payload}"
  large_dir="$large_remote/$large_stamp_name"
  mkdir -p "$large_dir"
  cp "$large_template/database.sql" "$large_template/application-files.tar.gz" "$large_template/before.json" "$large_template/deployment.json" "$large_dir/"
  sed 's/"backup_name": "[^"]*"/"backup_name": "'"$large_stamp_name"'"/' "$large_template/manifest.json" > "$large_dir/manifest.json"
done
large_new_name="20261231T060038Z-1234-${sha_payload}"
mkdir -p "$backup_root/$large_new_name"
cp "$backup"/database.sql "$backup"/application-files.tar.gz "$backup"/before.json "$backup"/deployment.json "$backup_root/$large_new_name/"
large_log="$tmp/cutover-large-report.log"; : > "$large_log"
if ! out="$(RCLONE_STUB_ROOT="$large_root" RCLONE_STUB_LOG="$large_log" run_upload "$backup_root/$large_new_name" 'rclone-crypt:test-remote/cutover' 0 2>&1)"; then
  fail "cutover large report inventory failed: $out"
fi
grep -Fq 'CUTOVER_RETENTION kind=cutover complete=261 kept=2 planned_prune=259 pruned=0 mode=report' <<< "$out" || fail "cutover large report retention counts wrong: $out"
latest_large_seed="20260101T000000Z-$(printf '%03d' 259)$large_digits-${sha_payload}"
if grep -Fq "CUTOVER_PLANNED_REMOTE_PRUNE $latest_large_seed" <<< "$out" || grep -Fq "CUTOVER_PLANNED_REMOTE_PRUNE $large_new_name" <<< "$out"; then fail 'cutover large report planned to prune a newest-two point'; fi
if grep -Fxq 'purge' "$large_log"; then fail 'cutover large report mode invoked purge'; fi
large_count="$(find "$large_remote" -mindepth 1 -maxdepth 1 -type d | wc -l | tr -d ' ')"
[[ "$large_count" == '261' ]] || fail "cutover large report mode removed remote directories (count=$large_count)"
pass 'cutover retention succeeds on large report inventory and refuses failed keep-membership checks before purge'

printf 'PASS cutover offsite upload contract\n'
