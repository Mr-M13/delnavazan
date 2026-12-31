#!/usr/bin/env bash
# Upload one complete local pre-deployment cutover backup to the encrypted
# rclone-crypt remote and verify its payload hashes before the completion
# manifest is uploaded last.
#
# Retention is report-only by default (DZN_BACKUP_PRUNE_ENABLED=0) and keeps
# the newest 2 complete off-site cutover copies when enabled. Incomplete remote
# copies are never pruned. Existing local backups are never deleted here.
# Report-mode retention inventory/plan faults are surfaced as status=degraded
# after the new point is verified, without blocking deployment or purging;
# enforcement remains fail-closed on any inventory/plan fault.
set -Eeuo pipefail

readonly POINT_RE='^[0-9]{8}T[0-9]{6}Z-[0-9]+-[0-9a-f]{40}$'
readonly TS_RE='^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$'
readonly SHA_RE='^[0-9a-f]{64}$'
readonly KEEP=2
readonly ROLLBACK_SUFFIX='word=false'

fail(){ printf 'CUTOVER_OFFSITE=failed (%s)\n' "$1" >&2; exit 1; }
retention_fail(){
  local reason="$1"
  if [[ "${prune_enabled:-0}" == '1' ]]; then fail "$reason"; fi
  printf 'WARN  cutover retention report degraded: %s\n' "$reason" >&2
  printf 'CUTOVER_RETENTION kind=cutover status=degraded mode=report complete=unknown kept=0 planned_prune=0 pruned=0\n'
  printf 'CUTOVER_OFFSITE=ok point=%s\n' "${name:-unknown}"
  exit 0
}
retention_point_fail(){
  local entry="$1" reason="$2"
  if [[ "$entry" == "$name" ]]; then
    manifest_invalidated=1
    fail "current cutover point verification failed: $reason"
  fi
  retention_fail "$reason"
}

[[ $# == 1 ]] || fail 'usage: upload-cutover-backup.sh <absolute-cutover-backup-directory>'
backup="$1"
[[ "$backup" == /* && "$backup" =~ ^/[A-Za-z0-9._/-]+$ ]] || fail 'backup directory path is unsafe'
backup="${backup%/}"
name="${backup##*/}"
[[ "$name" =~ $POINT_RE ]] || fail 'backup directory name is not a complete cutover preflight name'
backup_root="${DZN_BACKUP_ROOT:-$HOME/backups/delnavazan-production-cutover}"
backup_root="${backup_root%/}"
[[ "$backup_root" == /* ]] || fail 'backup root must be absolute'
[[ "$(dirname "$backup")" == "$backup_root" ]] || fail 'backup directory is outside the expected cutover root'
[[ -d "$backup" && ! -L "$backup" ]] || fail 'backup directory is missing or a symlink'
[[ -d "$backup_root" && ! -L "$backup_root" ]] || fail 'backup root is missing or a symlink'

remote="${DZN_CUTOVER_BACKUP_REMOTE:-}"
if [[ -z "$remote" && -n "${DZN_BACKUP_REMOTE:-}" ]]; then remote="${DZN_BACKUP_REMOTE%/}/cutover"; fi
[[ -n "$remote" ]] || fail 'encrypted cutover remote is not configured'
remote="${remote%/}"
[[ "$remote" =~ ^rclone-crypt:[A-Za-z0-9._/-]+$ ]] || fail 'cutover remote must be an encrypted rclone-crypt target'
[[ "$remote" != *'/../'* && "$remote" != *'/..' && "$remote" != 'rclone-crypt:' ]] || fail 'cutover remote path is unsafe'

prune_enabled="${DZN_BACKUP_PRUNE_ENABLED:-0}"
[[ "$prune_enabled" =~ ^(0|1)$ ]] || fail 'DZN_BACKUP_PRUNE_ENABLED must be 0 or 1'

rclone_bin="${DZN_RCLONE_BIN:-}"
if [[ -z "$rclone_bin" ]] && command -v rclone >/dev/null 2>&1; then rclone_bin="$(command -v rclone)"; fi
if [[ -z "$rclone_bin" && -x "$HOME/bin/rclone" ]]; then rclone_bin="$HOME/bin/rclone"; fi
[[ -n "$rclone_bin" && -x "$rclone_bin" ]] || fail 'rclone is not installed'
rclone_no_ask="--ask-pass${ROLLBACK_SUFFIX}"

sha256_of(){
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | awk '{print $1}';
  elif command -v shasum >/dev/null 2>&1; then shasum -a 256 "$1" | awk '{print $1}';
  else return 1; fi
}
sha256_stdin(){
  if command -v sha256sum >/dev/null 2>&1; then sha256sum | awk '{print $1}';
  elif command -v shasum >/dev/null 2>&1; then shasum -a 256 | awk '{print $1}';
  else return 1; fi
}
file_bytes(){ wc -c < "$1" | tr -d ' '; }

for file in database.sql application-files.tar.gz before.json deployment.json; do
  [[ -f "$backup/$file" && ! -L "$backup/$file" && -s "$backup/$file" ]] || fail "required cutover backup file is missing, empty or a symlink: $file"
done
database_sha="$(sha256_of "$backup/database.sql")" || fail 'sha256 unavailable for database.sql'
files_sha="$(sha256_of "$backup/application-files.tar.gz")" || fail 'sha256 unavailable for application-files.tar.gz'
before_sha="$(sha256_of "$backup/before.json")" || fail 'sha256 unavailable for before.json'
deployment_sha="$(sha256_of "$backup/deployment.json")" || fail 'sha256 unavailable for deployment.json'
database_bytes="$(file_bytes "$backup/database.sql")"
files_bytes="$(file_bytes "$backup/application-files.tar.gz")"
before_bytes="$(file_bytes "$backup/before.json")"
deployment_bytes="$(file_bytes "$backup/deployment.json")"
for value in "$database_bytes" "$files_bytes" "$before_bytes" "$deployment_bytes"; do
  [[ "$value" =~ ^[0-9]+$ ]] || fail 'cutover backup file size is unavailable'
done

stamp="${name%%-*}"
created_utc="$(php -r '
  $stamp = (string) ($argv[1] ?? "");
  $dt = DateTimeImmutable::createFromFormat("Ymd His", substr($stamp, 0, 8) . " " . substr($stamp, 9, 6), new DateTimeZone("UTC"));
  echo ($dt instanceof DateTimeImmutable) ? $dt->format("Y-m-d\TH:i:s\Z") : "";
' "$stamp" 2>/dev/null || true)"
[[ "$created_utc" =~ $TS_RE ]] || fail 'could not derive cutover timestamp'

source_sha="$(php -r '
  $file = (string) ($argv[1] ?? "");
  $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
  $sha = is_array($d) ? (string) ($d["sha"] ?? "") : "";
  echo preg_match("/^[0-9a-f]{40}\z/D", $sha) === 1 ? $sha : ""; exit(0);
' "$backup/deployment.json" 2>/dev/null || true)"
[[ "$source_sha" =~ ^[0-9a-f]{40}$ ]] || source_sha=''
build_id="$(php -r '
  $file = (string) ($argv[1] ?? "");
  $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
  $build = is_array($d) ? (string) ($d["platform_build"] ?? "") : "";
  echo preg_match("/^main-[0-9a-f]{12}\z/D", $build) === 1 ? $build : ""; exit(0);
' "$backup/deployment.json" 2>/dev/null || true)"
[[ "$build_id" =~ ^main-[0-9a-f]{12}$ ]] || build_id=''

tmp="$(mktemp -d)" || fail 'could not create private staging directory'
trap 'rm -rf "$tmp"' EXIT
chmod 700 "$tmp"
cat > "$tmp/manifest.json" <<JSON
{
  "tool": "deployment/qa/upload-cutover-backup.sh",
  "format": 1,
  "point_kind": "cutover",
  "backup_name": "$name",
  "created_utc": "$created_utc",
  "source_sha": "${source_sha:-}",
  "build_id": "${build_id:-}",
  "files": {
    "database.sql": {"sha256": "$database_sha", "bytes": $database_bytes},
    "application-files.tar.gz": {"sha256": "$files_sha", "bytes": $files_bytes},
    "before.json": {"sha256": "$before_sha", "bytes": $before_bytes},
    "deployment.json": {"sha256": "$deployment_sha", "bytes": $deployment_bytes}
  }
}
JSON
manifest_sha="$(sha256_of "$tmp/manifest.json")" || fail 'sha256 unavailable for manifest'
manifest_bytes="$(file_bytes "$tmp/manifest.json")"

target="$remote/$name"
manifest_published=0
manifest_verified=0
manifest_invalidated=0
manifest_cleanup_safe=0
manifest_cleanup_attempted=0
cleanup_cutover_tmp_and_manifest(){
  local rc=$?
  trap - EXIT
  if (( rc != 0 && manifest_published == 1 && manifest_cleanup_attempted == 0 && (manifest_verified == 0 || manifest_invalidated == 1) )); then
    manifest_cleanup_attempted=1
    if (( manifest_cleanup_safe == 0 )); then
      printf 'WARN  not removing completion manifest at %s because the remote manifest path is ambiguous; operator verification required\n' "$target/manifest.json" >&2
    elif ! "$rclone_bin" deletefile "$target/manifest.json" "$rclone_no_ask" --contimeout 15s --timeout 60s >/dev/null 2>&1; then
      printf 'WARN  could not remove unverified completion manifest at %s; remote point is incomplete and must not be trusted\n' "$target/manifest.json" >&2
    fi
  fi
  rm -rf "$tmp"
  exit "$rc"
}
trap cleanup_cutover_tmp_and_manifest EXIT
ls_rc=0
if listing="$("$rclone_bin" lsf --max-depth 1 "$target" --contimeout 15s --timeout 60s "$rclone_no_ask" 2>/dev/null)"; then
  ls_rc=0
else
  ls_rc=$?
fi
if (( ls_rc == 0 )); then
  if [[ -n "$listing" ]]; then fail 'remote cutover point already exists'; fi
elif (( ls_rc != 3 )); then
  fail "cannot verify remote cutover point absence: lsf exit $ls_rc"
fi

required=(database.sql application-files.tar.gz before.json deployment.json)
for file in "${required[@]}"; do
  if ! "$rclone_bin" copyto "$backup/$file" "$target/$file" "$rclone_no_ask" --contimeout 15s --timeout 300s >/dev/null 2>&1; then
    fail "upload of $file failed"
  fi
done
if ! listing="$("$rclone_bin" lsf --max-depth 1 "$target" --contimeout 15s --timeout 60s "$rclone_no_ask" 2>/dev/null)"; then
  fail 'remote cutover payload listing failed'
fi
payload_listing_count=0
while IFS= read -r line; do [[ -n "$line" ]] && payload_listing_count=$((payload_listing_count + 1)); done <<< "$listing"
if [[ "$payload_listing_count" != "4" ]]; then
  fail 'remote cutover payload listing is not the expected unique file set'
fi
for file in "${required[@]}"; do
  grep_rc=0
  grep -Fxq -- "$file" <<< "$listing" || grep_rc=$?
  if (( grep_rc == 1 )); then fail "remote cutover payload incomplete: $file"; fi
  if (( grep_rc != 0 )); then fail "remote cutover payload file-presence check failed: $file"; fi
done
manifest_presence_rc=0
grep -Fxq -- 'manifest.json' <<< "$listing" || manifest_presence_rc=$?
if (( manifest_presence_rc == 0 )); then
  fail 'remote cutover point unexpectedly contains manifest.json before manifest upload'
elif (( manifest_presence_rc != 1 )); then
  fail 'remote cutover payload manifest-presence check failed'
fi
for file in "${required[@]}"; do
  local_sha="$(sha256_of "$backup/$file")" || fail "local sha256 unavailable for $file"
  if ! remote_sha="$(set -o pipefail; "$rclone_bin" cat "$target/$file" "$rclone_no_ask" --contimeout 15s --timeout 300s 2>/dev/null | sha256_stdin)"; then
    fail "remote checksum read failed for $file"
  fi
  if ! [[ "$remote_sha" =~ $SHA_RE ]] || [[ "$remote_sha" != "$local_sha" ]]; then
    fail "remote checksum mismatch for $file"
  fi
done
manifest_published=1
if ! "$rclone_bin" copyto "$tmp/manifest.json" "$target/manifest.json" "$rclone_no_ask" --contimeout 15s --timeout 60s >/dev/null 2>&1; then
  fail 'manifest upload failed'
fi
if ! listing="$("$rclone_bin" lsf --max-depth 1 "$target" --contimeout 15s --timeout 60s "$rclone_no_ask" 2>/dev/null)"; then
  fail 'remote cutover point listing failed'
fi
post_manifest_listing_count=0
while IFS= read -r line; do [[ -n "$line" ]] && post_manifest_listing_count=$((post_manifest_listing_count + 1)); done <<< "$listing"
if [[ "$post_manifest_listing_count" != "5" ]]; then
  manifest_cleanup_safe=0
  fail 'remote cutover point listing is ambiguous or unexpected; operator verification required'
fi
for file in "${required[@]}" manifest.json; do
  grep_rc=0
  grep -Fxq -- "$file" <<< "$listing" || grep_rc=$?
  if (( grep_rc == 0 )); then continue; fi
  manifest_cleanup_safe=0
  if (( grep_rc == 1 )); then fail "remote cutover point incomplete: $file"; fi
  fail "remote cutover point file-presence check failed: $file"
done
# Publication proves uniqueness only after a successful exact 5-file listing
# (4 payload files + exactly one manifest). Until this point cleanup must not
# delete by name.
manifest_cleanup_safe=1
if ! remote_manifest_sha="$(set -o pipefail; "$rclone_bin" cat "$target/manifest.json" "$rclone_no_ask" --contimeout 15s --timeout 60s 2>/dev/null | sha256_stdin)"; then
  fail 'remote manifest checksum read failed'
fi
if ! [[ "$remote_manifest_sha" =~ $SHA_RE ]] || [[ "$remote_manifest_sha" != "$manifest_sha" ]]; then
  fail 'remote checksum mismatch for manifest.json'
fi
manifest_verified=1
printf 'CUTOVER_VERIFIED=ok point=%s files=4 manifest_bytes=%s source_sha=%s\n' "$name" "$manifest_bytes" "${source_sha:-unknown}"

# Verify one remote cutover point's manifest (and, when enforcing destructive
# retention, the actual remote payload SHA-256 values). Returns non-zero on any
# read, parse or integrity failure so retention refuses an incomplete inventory.
cutover_remote_verify_point(){
  local rclone_bin="$1" remote="$2" name="$3" verify_payload="${4:-0}"
  local point="$remote/$name" tmp file expected remote_sha
  local -a payloads=(database.sql application-files.tar.gz before.json deployment.json)
  tmp="$(mktemp -d)" || return 1
  if ! "$rclone_bin" cat "$point/manifest.json" "$rclone_no_ask" --contimeout 15s --timeout 60s > "$tmp/manifest.json" 2>/dev/null; then
    printf 'WARN  remote cutover retention cannot read manifest: %s\n' "$name" >&2
    rm -rf "$tmp"
    return 1
  fi
  if ! php -r '
    $name = (string) ($argv[1] ?? "");
    $dir = (string) ($argv[2] ?? "");
    $fail = static function ($code) { fwrite(STDERR, $code . "\n"); exit(2); };
    $raw = @file_get_contents($dir . "/manifest.json");
    $m = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($m)) $fail("manifest_json");
    if (($m["tool"] ?? "") !== "deployment/qa/upload-cutover-backup.sh") $fail("manifest_tool");
    if (($m["format"] ?? null) !== 1 || ($m["point_kind"] ?? "") !== "cutover") $fail("manifest_kind");
    if (($m["backup_name"] ?? "") !== $name) $fail("manifest_name");
    $files = $m["files"] ?? null;
    if (!is_array($files)) $fail("manifest_files");
    $required = array("database.sql", "application-files.tar.gz", "before.json", "deployment.json");
    $expected = array();
    foreach ($required as $file) {
      $sec = $files[$file] ?? null;
      if (!is_array($sec)) $fail("manifest_file_" . $file);
      $sha = $sec["sha256"] ?? "";
      $bytes = $sec["bytes"] ?? null;
      if (!is_string($sha) || preg_match("/^[0-9a-f]{64}\\z/D", $sha) !== 1) $fail("manifest_sha_" . $file);
      if (!is_int($bytes) && !(is_string($bytes) && preg_match("/^[0-9]+\\z/D", $bytes) === 1)) $fail("manifest_bytes_" . $file);
      if ((int) $bytes <= 0) $fail("manifest_bytes_zero_" . $file);
      $expected[] = $file . "\t" . $sha;
    }
    if (@file_put_contents($dir . "/expected.tsv", implode("\n", $expected) . "\n") === false) $fail("expected_write");
    exit(0);
  ' "$name" "$tmp" 2>/dev/null; then
    printf 'WARN  remote cutover retention found an invalid manifest: %s\n' "$name" >&2
    rm -rf "$tmp"
    return 1
  fi
  if [[ "$verify_payload" == '1' ]]; then
    while IFS=$'\t' read -r file expected; do
      [[ -n "$file" && -n "$expected" ]] || continue
      if ! remote_sha="$(set -o pipefail; "$rclone_bin" cat "$point/$file" "$rclone_no_ask" --contimeout 15s --timeout 300s 2>/dev/null | sha256_stdin)"; then
        printf 'WARN  remote cutover retention cannot read payload: %s/%s\n' "$name" "$file" >&2
        rm -rf "$tmp"
        return 1
      fi
      if [[ "$remote_sha" != "$expected" ]]; then
        printf 'WARN  remote cutover retention found a payload checksum mismatch: %s/%s\n' "$name" "$file" >&2
        rm -rf "$tmp"
        return 1
      fi
    done < "$tmp/expected.tsv"
  fi
  rm -rf "$tmp"
  return 0
}

# Inventory complete remote cutover copies for report/enforce retention.
if ! dirs="$("$rclone_bin" lsf --dirs-only --max-depth 1 "$remote" --contimeout 15s --timeout 60s "$rclone_no_ask" 2>/dev/null)"; then
  retention_fail 'cannot list remote cutover points for retention'
fi
complete=''
verify_payload=0
if [[ "$prune_enabled" == '1' ]]; then verify_payload=1; fi
# A name-only listing cannot distinguish duplicate output for one object from
# two same-name remote objects. Reject ambiguous duplicate names instead of
# collapsing them, so verification and purge can never address different objects.
if ! dirs="$(printf '%s\n' "$dirs" | sed 's:/$::')"; then
  retention_fail 'remote cutover retention could not normalize point directory names; refusing unsafe prune'
fi
if ! dupes="$(printf '%s\n' "$dirs" | LC_ALL=C sort | uniq -d)"; then
  retention_fail 'remote cutover retention duplicate-name check failed; refusing unsafe prune'
fi
current_presence_rc=0
grep -Fxq -- "$name" <<< "$dirs" || current_presence_rc=$?
if (( current_presence_rc == 1 )); then
  manifest_invalidated=1
  manifest_cleanup_safe=0
  fail 'current cutover point verification failed: point is missing from remote retention inventory; operator verification required'
elif (( current_presence_rc != 0 )); then
  manifest_cleanup_safe=0
  fail 'remote cutover retention current-point presence check failed; operator verification required'
fi
historical_duplicate_names=0
if [[ -n "$dupes" ]]; then
  dup_rc=0
  grep -Fxq -- "$name" <<< "$dupes" || dup_rc=$?
  if (( dup_rc == 0 )); then
    manifest_invalidated=1
    manifest_cleanup_safe=0
    fail 'current cutover point verification failed: remote cutover retention inventory has ambiguous duplicate point names; operator verification required'
  elif (( dup_rc != 1 )); then
    fail 'remote cutover retention duplicate-name check failed; refusing unsafe prune'
  fi
  historical_duplicate_names=1
fi
current_point_verified=0
process_retention_entry(){
  local entry="$1" is_current="$2" flist file_dupes grep_rc ok file
  if ! flist="$("$rclone_bin" lsf --max-depth 1 "$remote/$entry" --contimeout 15s --timeout 60s "$rclone_no_ask" 2>/dev/null)"; then
    if (( is_current == 1 )); then
      manifest_invalidated=1
      manifest_cleanup_safe=0
      fail "current cutover point verification failed: cannot list remote cutover point for retention: $entry; operator verification required"
    fi
    retention_fail "cannot list remote cutover point for retention: $entry"
  fi
  if ! file_dupes="$(printf '%s\n' "$flist" | LC_ALL=C sort | uniq -d)"; then
    if (( is_current == 1 )); then
      manifest_invalidated=1
      manifest_cleanup_safe=0
      fail "current cutover point verification failed: remote cutover retention duplicate-file check failed for point: $entry; operator verification required"
    fi
    retention_fail "remote cutover retention duplicate-file check failed for point: $entry; refusing unsafe prune"
  fi
  if [[ -n "$file_dupes" ]]; then
    if (( is_current == 1 )); then
      manifest_invalidated=1
      manifest_cleanup_safe=0
      fail "current cutover point verification failed: remote cutover retention inventory has ambiguous duplicate files for point: $entry; operator verification required"
    fi
    retention_fail "remote cutover retention inventory has ambiguous duplicate files for point: $entry"
  fi
  ok=1
  for file in "${required[@]}" manifest.json; do
    grep_rc=0
    grep -Fxq -- "$file" <<< "$flist" || grep_rc=$?
    if (( grep_rc == 0 )); then continue; fi
    if (( grep_rc == 1 )); then ok=0; break; fi
    if (( is_current == 1 )); then manifest_cleanup_safe=0; fi
    retention_point_fail "$entry" "remote cutover retention file-presence check failed for point: $entry"
  done
  if (( ok == 0 )); then
    if (( is_current == 1 )); then
      manifest_invalidated=1
      grep_rc=0
      grep -Fxq -- 'manifest.json' <<< "$flist" || grep_rc=$?
      if (( grep_rc != 0 )); then manifest_cleanup_safe=0; fi
      fail "current cutover point verification failed: remote cutover retention current point is missing required files or manifest: $entry"
    fi
    grep_rc=0
    grep -Fxq -- 'manifest.json' <<< "$flist" || grep_rc=$?
    if (( grep_rc == 0 )); then
      retention_point_fail "$entry" "remote cutover retention found a manifest-bearing point with missing required files: $entry"
    elif (( grep_rc != 1 )); then
      retention_point_fail "$entry" "remote cutover retention manifest-presence check failed for point: $entry"
    fi
    return 0
  fi
  if ! cutover_remote_verify_point "$rclone_bin" "$remote" "$entry" "$verify_payload"; then
    retention_point_fail "$entry" 'remote cutover retention inventory is incomplete or corrupt; refusing unsafe prune'
  fi
  if [[ "$entry" == "$name" ]]; then current_point_verified=1; fi
  complete="${complete}${entry}"$'\n'
}
# Validate and establish the current run's point before any historical fault can
# return degraded report success.
process_retention_entry "$name" 1
if (( current_point_verified != 1 )); then
  manifest_invalidated=1
  manifest_cleanup_safe=0
  fail 'current cutover point verification failed: point is missing from the verified retention inventory; operator verification required'
fi
if (( historical_duplicate_names == 1 )); then
  retention_fail 'remote cutover retention inventory has ambiguous duplicate point names; refusing unsafe prune'
fi
while IFS= read -r entry; do
  entry="${entry%/}"
  [[ "$entry" =~ $POINT_RE ]] || continue
  [[ "$entry" == "$name" ]] && continue
  process_retention_entry "$entry" 0
done <<< "$dirs"
if (( current_point_verified != 1 )); then
  manifest_invalidated=1
  fail 'current cutover point verification failed: point is missing from the verified retention inventory'
fi
if ! complete="$(printf '%s' "$complete" | LC_ALL=C sort -r)"; then
  retention_fail 'cutover retention inventory sort failed; refusing unsafe prune'
fi
if ! complete_count="$(awk 'NF{n++} END{print n+0}' <<< "$complete")"; then
  retention_fail 'cutover retention complete-point count failed; refusing unsafe prune'
fi
[[ "$complete_count" =~ ^[0-9]+$ ]] || retention_fail 'cutover retention complete-point count invalid; refusing unsafe prune'
if [[ -n "$complete" ]]; then
  # Read the entire sorted inventory in memory without a short-circuiting pipe:
  # a large valid report-mode inventory must never fail on upstream SIGPIPE.
  if ! keep="$(awk -v keep="$KEEP" 'NF { if (++n <= keep) print }' <<< "$complete")"; then
    retention_fail 'cutover retention plan unavailable; refusing unsafe prune'
  fi
else
  keep=''
fi
if ! keep_count="$(awk 'NF{n++} END{print n+0}' <<< "$keep")"; then
  retention_fail 'cutover retention keep-point count failed; refusing unsafe prune'
fi
[[ "$keep_count" =~ ^[0-9]+$ ]] || retention_fail 'cutover retention keep-point count invalid; refusing unsafe prune'
if (( complete_count == 0 || keep_count == 0 )); then
  retention_fail 'cutover retention plan unavailable; refusing unsafe prune'
fi
if (( complete_count >= 2 && keep_count < 2 )); then
  retention_fail 'cutover retention plan below two-point minimum; refusing unsafe prune'
fi
if ! keep_unique="$(printf '%s\n' "$keep" | LC_ALL=C sort -u)"; then
  retention_fail 'cutover retention plan unavailable; refusing unsafe prune'
fi
if ! keep_unique_count="$(awk 'NF{n++} END{print n+0}' <<< "$keep_unique")"; then
  retention_fail 'cutover retention unique keep count failed; refusing unsafe prune'
fi
if (( keep_unique_count != keep_count )); then
  retention_fail 'cutover retention plan contains duplicates; refusing unsafe prune'
fi
while IFS= read -r entry; do
  [[ -n "$entry" ]] || continue
  if ! grep -Fxq -- "$entry" <<< "$complete"; then
    retention_fail 'cutover retention plan names an unverified point; refusing unsafe prune'
  fi
done <<< "$keep"
current_keep_rc=0
grep -Fxq -- "$name" <<< "$keep" || current_keep_rc=$?
if (( current_keep_rc == 1 )); then
  retention_fail 'cutover retention plan excludes the current verified point (ordering anomaly); refusing unsafe prune'
elif (( current_keep_rc != 0 )); then
  retention_fail 'cutover retention current-point membership check failed; refusing unsafe prune'
fi
# Build the full purge candidate set before the first deletion; only clean
# no-match exit 1 means "not kept", any membership-check error refuses.
purge_candidates=''
while IFS= read -r entry; do
  [[ -n "$entry" ]] || continue
  grep_rc=0
  grep -Fxq -- "$entry" <<< "$keep" || grep_rc=$?
  if (( grep_rc == 0 )); then continue; fi
  if (( grep_rc != 1 )); then
    retention_fail 'cutover retention keep-membership check failed; refusing unsafe prune'
  fi
  purge_candidates="${purge_candidates}${entry}"$'\n'
done <<< "$complete"
prune_count=0; pruned=0
while IFS= read -r entry; do
  [[ -n "$entry" ]] || continue
  prune_count=$((prune_count + 1))
  if [[ "$prune_enabled" == '1' ]]; then
    if [[ "$complete_count" -gt 2 ]]; then
      if "$rclone_bin" purge "$remote/$entry" "$rclone_no_ask" --contimeout 15s --timeout 120s >/dev/null 2>&1; then
        printf 'CUTOVER_PRUNED-REMOTE %s\n' "$entry"
        pruned=$((pruned + 1))
      else
        printf 'WARN could not prune remote cutover point: %s\n' "$entry" >&2
      fi
    fi
  else
    printf 'CUTOVER_PLANNED_REMOTE_PRUNE %s\n' "$entry"
  fi
done <<< "$purge_candidates"
if [[ "$prune_enabled" == '1' ]]; then mode='enforce'; else mode='report'; fi
printf 'CUTOVER_RETENTION kind=cutover complete=%s kept=%s planned_prune=%s pruned=%s mode=%s\n' "$complete_count" "$keep_count" "$prune_count" "$pruned" "$mode"
printf 'CUTOVER_OFFSITE=ok point=%s\n' "$name"
