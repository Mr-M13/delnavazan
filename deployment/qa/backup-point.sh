#!/usr/bin/env bash
# Take one production rollback point: a verified database export, a verified
# archive of the live WordPress tree, and a manifest that binds both to the
# deployed build identity and the database schema version.
#
# Durable copies live on the encrypted rclone remote, not on the host. Set
# DZN_BACKUP_REMOTE to upload each point (payload files verified by remote
# SHA-256, manifest uploaded last); after a verified push the local point is
# removed. Remote retention is tiered (full: daily 7 / weekly 4 / monthly 3;
# database: hourly 24 / daily 7) and report-only by default; set
# DZN_BACKUP_PRUNE_ENABLED=1 only after remote completion and retention safety
# have been demonstrated. The local fallback keeps the newest DZN_BACKUP_KEEP (2)
# points when no remote is configured or a push fails (OFFSITE=skipped).
#
# Runs on the production host as the restricted DirectAdmin account, from host
# cron or piped over SSH:
#   ssh "$PRODUCTION_SSH_USER@cp119.hosting-cloud.net" 'bash -s' < deployment/qa/backup-point.sh
#
# Fail-closed: it refuses outside a production WordPress environment, without
# WP-CLI, without a deployed main-<12 SHA> build identity, and whenever either
# archive fails gzip/tar/SHA-256 verification. A failed run leaves no point.
#
# Off-site copy: payload files are uploaded and verified against their local
# SHA-256 on the encrypted remote before manifest.json is uploaded last as the
# completion marker. Only after that verification is the local point removed.
# Report-only retention emits the planned tier result without deleting anything;
# exact DZN_BACKUP_PRUNE_ENABLED=1 enables safe tier pruning of complete remote
# points (minimum two complete points; incomplete points are never pruned). A
# configured-but-failing push is reported as OFFSITE=failed, keeps the local
# point, and exits non-zero, because a silent off-site gap defeats the copy.
#
# The archives contain wp-config.php and therefore live database credentials and
# salts. The backup root is created 0700 and every file 0600; never place it
# under public_html and never point DZN_BACKUP_REMOTE at an unencrypted remote.
#
# Environment (values only, never secrets):
#   DZN_BACKUP_ROOT     local rollback-point root
#                       (default $HOME/backups/delnavazan-rollback-points)
#   DZN_BACKUP_REMOTE   optional rclone target directory (default unset)
#   DZN_BACKUP_WP_ROOT  WordPress root for a rehearsal copy
#                       (default $HOME/domains/delnavazan.com/public_html)
#   DZN_BACKUP_PRUNE_ENABLED
#                       set to exact 1 to enable remote tier pruning; default 0
#                       keeps all remote points (report-only retention plan)
#   DZN_RCLONE_BIN      optional explicit rclone binary path
#
# Arguments:
#   --database-only     create a database-only point (format 2) under
#                       db-points and the canonical remote db/ prefix; the
#                       default remains a full-site format 1 point
#   -h, --help          show usage
set -Eeuo pipefail

readonly ROOT_REL='domains/delnavazan.com/public_html'
readonly DZN_BACKUP_KEEP=2
readonly POINT_RE='^[0-9]{8}T[0-9]{6}Z$'
readonly BUILD_RE='^main-[0-9a-f]{12}$'
readonly SCHEMA_RE='^[0-9]{1,6}$'
readonly SHA_RE='^[0-9a-f]{64}$'
readonly DB_SANITY_BYTES=1024
readonly DZN_BACKUP_PRUNE_DEFAULT='0'

DZN_ROOT="${DZN_BACKUP_WP_ROOT:-$HOME/$ROOT_REL}"
DZN_BACKUP_ROOT="${DZN_BACKUP_ROOT:-$HOME/backups/delnavazan-rollback-points}"
DZN_BACKUP_REMOTE="${DZN_BACKUP_REMOTE:-}"
DZN_BACKUP_PRUNE_ENABLED="${DZN_BACKUP_PRUNE_ENABLED:-$DZN_BACKUP_PRUNE_DEFAULT}"
RCLONE_NO_ASK='--ask-pass'
RCLONE_NO_ASK="${RCLONE_NO_ASK}word=false"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
warn(){ printf 'WARN  %s\n' "$1" >&2; }

usage(){
  cat >&2 <<'EOF'
usage: bash deployment/qa/backup-point.sh [--database-only]

Takes one verified rollback point on the production host.
  --database-only   create a database-only point (format 2)
Configuration is environment-only; see the file header.
EOF
  exit 64
}

sha256_of(){
  local file="$1"
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$file" | awk '{print $1}'
  elif command -v shasum >/dev/null 2>&1; then
    shasum -a 256 "$file" | awk '{print $1}'
  else
    return 1
  fi
}

file_bytes(){ wc -c < "$1" | tr -d ' '; }

dzn_canonical(){
  ( cd "$1" 2>/dev/null && pwd -P ) || printf '%s' "$1"
}

# Read a literal string define from a PHP file without executing it. Loading the
# platform plugin merely to read its build identity can run plugins_loaded and
# invoke Migrator::maybe_upgrade() before the backup point exists.
php_string_define(){
  local file="$1" name="$2"
  php -r '
    function dzn_id_string($lit){
      if(!is_string($lit)||strlen($lit)<2) return array("error"=>"bad");
      $q=$lit[0]; $end=$lit[strlen($lit)-1];
      if(($q!==chr(39)&&$q!=="\"")||$end!==$q) return array("error"=>"bad");
      $body=substr($lit,1,-1); $out=""; $len=strlen($body);
      for($i=0;$i<$len;$i++){
        $c=$body[$i];
        if($c!=="\\"){ $out.=$c; continue; }
        if($i+1>=$len) return array("error"=>"bad");
        $n=$body[++$i];
        if($q===chr(39)){
          if($n==="\\"||$n===chr(39)){$out.=$n;} else {$out.="\\".$n;}
          continue;
        }
        if($n==="n")$out.="\n";
        elseif($n==="r")$out.="\r";
        elseif($n==="t")$out.="\t";
        elseif($n==="v")$out.="\v";
        elseif($n==="e")$out.="\x1b";
        elseif($n==="f")$out.="\f";
        elseif($n==="\\")$out.="\\";
        elseif($n==="\"")$out.="\"";
        elseif($n==="\$")$out.="\$";
        else return array("error"=>"unsupported_escape");
      }
      return array("ok"=>true,"value"=>$out);
    }
    $file=(string)($argv[1]??""); $name=(string)($argv[2]??"");
    $src=is_file($file)?@file_get_contents($file):false;
    if(!is_string($src)){exit(2);}
    $tokens=token_get_all($src); $n=count($tokens);
    $skip=function($j) use($tokens,$n){
      while($j<$n&&is_array($tokens[$j])&&in_array($tokens[$j][0],array(T_WHITESPACE,T_COMMENT,T_DOC_COMMENT),true)){$j++;}
      return $j;
    };
    $parseDefine=function($i) use($tokens,$n,$skip){
      $j=$skip($i+1);
      if(($tokens[$j]??null)!=="(") return null;
      $j=$skip($j+1);
      if(!is_array($tokens[$j]??null)||$tokens[$j][0]!==T_CONSTANT_ENCAPSED_STRING) return null;
      $nameDec=dzn_id_string($tokens[$j][1]);
      if(!isset($nameDec["ok"])) return null;
      $j=$skip($j+1);
      if(($tokens[$j]??null)!==",") return null;
      $j=$skip($j+1);
      if(!is_array($tokens[$j]??null)||$tokens[$j][0]!==T_CONSTANT_ENCAPSED_STRING) return null;
      $valDec=dzn_id_string($tokens[$j][1]);
      if(!isset($valDec["ok"])) return null;
      $j=$skip($j+1);
      if(($tokens[$j]??null)!==")") return null;
      $j=$skip($j+1);
      if(($tokens[$j]??null)!==";") return null;
      return array($nameDec["value"],$valDec["value"],$j+1);
    };
    $valid=0; $valueOut=null; $conflict=false; $i=0;
    // The package identity must appear in the canonical top-level bootstrap
    // header: only the ABSPATH guard and complete literal define statements may
    // precede it. This rejects early return/exit or any other unreachable header.
    while($i<$n){
      $i=$skip($i);
      if($i>=$n) break;
      $tok=$tokens[$i];
      if(is_array($tok)&&$tok[0]===T_OPEN_TAG){$i++; continue;}
      if(!is_array($tok)||$tok[0]!==T_STRING){$conflict=true; break;}
      $word=strtolower($tok[1]);
      if($word==="defined"){
        $j=$skip($i+1);
        if(($tokens[$j]??null)!=="("){$conflict=true;break;}
        $j=$skip($j+1);
        if(!is_array($tokens[$j]??null)||$tokens[$j][0]!==T_CONSTANT_ENCAPSED_STRING){$conflict=true;break;}
        $g=dzn_id_string($tokens[$j][1]);
        if(!isset($g["ok"])||$g["value"]!=="ABSPATH"){$conflict=true;break;}
        $j=$skip($j+1);
        if(($tokens[$j]??null)!==")"){$conflict=true;break;}
        $j=$skip($j+1);
        $op=$tokens[$j]??null;
        if(!(is_array($op)&&in_array($op[0],array(T_BOOLEAN_OR,T_LOGICAL_OR),true))){$conflict=true;break;}
        $j=$skip($j+1);
        $ex=$tokens[$j]??null;
        if(!(is_array($ex)&&$ex[0]===T_EXIT)){$conflict=true;break;}
        $j=$skip($j+1);
        if(($tokens[$j]??null)!==";"){$conflict=true;break;}
        $i=$j+1; continue;
      }
      if($word==="define"){
        $parsed=$parseDefine($i);
        if($parsed===null){$conflict=true;break;}
        if($parsed[0]===$name){$valid++;$valueOut=$parsed[1];$i=$parsed[2];break;}
        $i=$parsed[2]; continue;
      }
      $conflict=true; break;
    }
    if($valid!==1){$conflict=true;}
    if(!$conflict){
      for(;$i<$n;$i++){
        $tok=$tokens[$i];
        if(!is_array($tok)||in_array($tok[0],array(T_WHITESPACE,T_COMMENT,T_DOC_COMMENT),true)) continue;
        if($tok[0]===T_CONSTANT_ENCAPSED_STRING){
          $dec=dzn_id_string($tok[1]);
          if(isset($dec["ok"])&&$dec["value"]===$name){$conflict=true;break;}
        }
        if($tok[0]===T_STRING&&strtolower($tok[1])==="define"){
          $parsed=$parseDefine($i);
          if($parsed!==null && $parsed[0]===$name){$conflict=true;break;}
        }
      }
    }
    if(!$conflict&&$valid===1){echo $valueOut;exit(0);}
    exit(4);
  ' "$file" "$name" 2>/dev/null
}

# Print the path of $1 relative to $2 when $1 is inside $2, else nothing.
dzn_under(){
  local child="$1" parent="${2%/}"
  if [[ "$child" == "$parent"/* ]]; then
    printf '%s' "${child#"$parent"/}"
  fi
}

write_sidecar(){
  local dir="$1" name="$2" sha="$3"
  printf '%s  %s\n' "$sha" "$name" > "$dir/$name.sha256"
  chmod 600 "$dir/$name.sha256"
}

verify_archive(){
  local dir="$1" name="$2"
  local target="$dir/$name" sidecar="$dir/$name.sha256"
  local expected='' recorded='' actual
  [[ -s "$target" ]] || fail "archive is missing or empty: $name"
  [[ -s "$sidecar" ]] || fail "checksum sidecar is missing: $name.sha256"
  read -r expected recorded _ < "$sidecar" || true
  [[ "$recorded" == "$name" ]] || fail "checksum sidecar does not name $name"
  [[ "$expected" =~ $SHA_RE ]] || fail "checksum sidecar is malformed: $name.sha256"
  actual="$(sha256_of "$target")" || fail 'no SHA-256 tool is available'
  [[ "$actual" == "$expected" ]] || fail "SHA-256 mismatch for $name"
  gzip -t "$target" || fail "gzip integrity failed for $name"
  printf '%s' "$actual"
}

# Keep exactly the newest $2 complete points under $1. A directory is only a
# complete point when the manifest and both archives exist, so a point that is
# still being written can never evict a verified one.
dzn_prune_points(){
  local points="$1" keep="$2"
  local tmp name kept=0 pruned=0 kept_oldest=''
  [[ -d "$points" ]] || return 0
  [[ "$keep" =~ ^[0-9]+$ ]] || return 1
  tmp="$(mktemp -d)" || return 1
  : > "$tmp/all"
  : > "$tmp/complete"
  : > "$tmp/keep"
  if ! ( cd "$points" && ls -1 ) > "$tmp/list"; then rm -rf "$tmp"; return 1; fi
  while IFS= read -r name; do
    [[ -n "$name" ]] || continue
    [[ -d "$points/$name" ]] || continue
    [[ "$name" =~ $POINT_RE ]] || continue
    printf '%s\n' "$name" >> "$tmp/all"
    if [[ -f "$points/$name/manifest.json" && -f "$points/$name/database.sql.gz" && -f "$points/$name/public_html.tar.gz" ]]; then
      printf '%s\n' "$name" >> "$tmp/complete"
    fi
  done < "$tmp/list"
  LC_ALL=C sort -r -o "$tmp/all" "$tmp/all"
  LC_ALL=C sort -r -o "$tmp/complete" "$tmp/complete"
  if (( keep == 0 )); then
    : > "$tmp/keep"
  else
    head -n "$keep" "$tmp/complete" > "$tmp/keep"
  fi
  kept="$(wc -l < "$tmp/keep" | tr -d ' ')"
  if [[ -s "$tmp/keep" ]]; then kept_oldest="$(tail -n 1 "$tmp/keep")"; fi
  while IFS= read -r name; do
    [[ -n "$name" ]] || continue
    if grep -qxF -- "$name" "$tmp/keep"; then continue; fi
    if ! grep -qxF -- "$name" "$tmp/complete"; then
      # Never delete a half-written point that is newer than the oldest kept one.
      if [[ -n "$kept_oldest" && "$name" > "$kept_oldest" ]]; then
        warn "incomplete rollback point left in place for inspection: $name"
        continue
      fi
    fi
    rm -rf -- "$points/$name" || return 1
    printf 'PRUNED %s\n' "$name"
    pruned=$((pruned + 1))
  done < "$tmp/all"
  rm -rf "$tmp"
  printf 'RETENTION kept=%s pruned=%s limit=%s\n' "$kept" "$pruned" "$keep"
}

sha256_of_stdin(){
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum | awk '{print $1}'
  elif command -v shasum >/dev/null 2>&1; then
    shasum -a 256 | awk '{print $1}'
  else
    return 1
  fi
}

now_ms(){
  local ms=''
  ms="$(date +%s%3N 2>/dev/null || true)"
  if [[ "$ms" =~ ^[0-9]+$ ]]; then
    printf '%s' "$ms"
  else
    printf '%s000' "$(date +%s)"
  fi
}

resolve_rclone_bin(){
  local bin="${DZN_RCLONE_BIN:-}"
  if [[ -z "$bin" ]] && command -v rclone >/dev/null 2>&1; then
    bin="$(command -v rclone)"
  fi
  if [[ -z "$bin" && -x "$HOME/bin/rclone" ]]; then
    bin="$HOME/bin/rclone"
  fi
  [[ -n "$bin" && -x "$bin" ]] || return 1
  printf '%s' "$bin"
}

dzn_prune_database_points(){
  local points="$1" keep="$2"
  local tmp name kept=0 pruned=0 kept_oldest=''
  [[ -d "$points" ]] || return 0
  [[ "$keep" =~ ^[0-9]+$ ]] || return 1
  tmp="$(mktemp -d)" || return 1
  : > "$tmp/all"
  : > "$tmp/complete"
  : > "$tmp/keep"
  if ! ( cd "$points" && ls -1 ) > "$tmp/list"; then rm -rf "$tmp"; return 1; fi
  while IFS= read -r name; do
    [[ -n "$name" ]] || continue
    [[ -d "$points/$name" ]] || continue
    [[ "$name" =~ $POINT_RE ]] || continue
    printf '%s\n' "$name" >> "$tmp/all"
    if [[ -f "$points/$name/manifest.json" && -f "$points/$name/database.sql.gz" && -f "$points/$name/database.sql.gz.sha256" ]]; then
      printf '%s\n' "$name" >> "$tmp/complete"
    fi
  done < "$tmp/list"
  LC_ALL=C sort -r -o "$tmp/all" "$tmp/all"
  LC_ALL=C sort -r -o "$tmp/complete" "$tmp/complete"
  if (( keep == 0 )); then
    : > "$tmp/keep"
  else
    head -n "$keep" "$tmp/complete" > "$tmp/keep"
  fi
  kept="$(wc -l < "$tmp/keep" | tr -d ' ')"
  if [[ -s "$tmp/keep" ]]; then kept_oldest="$(tail -n 1 "$tmp/keep")"; fi
  while IFS= read -r name; do
    [[ -n "$name" ]] || continue
    if grep -qxF -- "$name" "$tmp/keep"; then continue; fi
    if ! grep -qxF -- "$name" "$tmp/complete"; then
      if [[ -n "$kept_oldest" && "$name" > "$kept_oldest" ]]; then
        warn "incomplete database point left in place for inspection: $name"
        continue
      fi
    fi
    rm -rf -- "$points/$name" || return 1
    printf 'PRUNED %s\n' "$name"
    pruned=$((pruned + 1))
  done < "$tmp/all"
  rm -rf "$tmp"
  printf 'RETENTION kept=%s pruned=%s limit=%s\n' "$kept" "$pruned" "$keep"
}

# Verify one remote point's manifest, sidecar files and (when requested) the
# actual remote payload SHA-256 values. Returns non-zero on any read, parse or
# integrity failure so retention can refuse an incomplete or corrupt inventory.
dzn_remote_verify_point(){
  local rclone_bin="$1" remote_base="$2" name="$3" kind="$4" verify_payload="${5:-0}"
  local point="$remote_base/$name" tmp file expected remote_sha
  local -a payloads
  tmp="$(mktemp -d)" || return 1
  if [[ "$kind" == 'database' ]]; then
    payloads=(database.sql.gz)
  else
    payloads=(database.sql.gz public_html.tar.gz)
  fi
  if ! "$rclone_bin" cat "$point/manifest.json" "$RCLONE_NO_ASK" --contimeout 15s --timeout 60s > "$tmp/manifest.json" 2>/dev/null; then
    warn "remote retention inventory cannot read manifest: $name"
    rm -rf "$tmp"
    return 1
  fi
  for file in "${payloads[@]}"; do
    if ! "$rclone_bin" cat "$point/$file.sha256" "$RCLONE_NO_ASK" --contimeout 15s --timeout 60s > "$tmp/$file.sha256" 2>/dev/null; then
      warn "remote retention inventory cannot read sidecar: $name/$file.sha256"
      rm -rf "$tmp"
      return 1
    fi
  done
  if ! php -r '
    $kind = (string) ($argv[1] ?? "");
    $name = (string) ($argv[2] ?? "");
    $dir = (string) ($argv[3] ?? "");
    $fail = static function ($code) { fwrite(STDERR, $code . "\n"); exit(2); };
    $raw = @file_get_contents($dir . "/manifest.json");
    $m = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($m)) $fail("manifest_json");
    if (($m["tool"] ?? "") !== "deployment/qa/backup-point.sh") $fail("manifest_tool");
    if (($m["point"] ?? "") !== $name) $fail("manifest_point");
    if (!preg_match("/^main-[0-9a-f]{12}\\z/D", (string) ($m["build_id"] ?? ""))) $fail("manifest_build");
    if (!preg_match("/^[0-9]{1,6}\\z/D", (string) ($m["schema_version"] ?? ""))) $fail("manifest_schema");
    if (($m["environment"] ?? "") !== "production") $fail("manifest_environment");
    if ($kind === "database") {
      if (($m["format"] ?? null) !== 2 || ($m["point_kind"] ?? "") !== "database") $fail("manifest_kind");
      $payloads = array("database.sql.gz" => "database");
    } else {
      // Legacy format-1 full points predate point_kind; accept its absence while
      // still rejecting an explicitly wrong kind.
      if (($m["format"] ?? null) !== 1) $fail("manifest_kind");
      $pk = $m["point_kind"] ?? null;
      if ($pk !== null && $pk !== "full") $fail("manifest_kind");
      $payloads = array("database.sql.gz" => "database", "public_html.tar.gz" => "files");
    }
    $expected = array();
    foreach ($payloads as $file => $key) {
      $sec = $m[$key] ?? null;
      if (!is_array($sec) || ($sec["file"] ?? "") !== $file) $fail("manifest_" . $key);
      $sha = $sec["sha256"] ?? "";
      $bytes = $sec["bytes"] ?? null;
      if (!is_string($sha) || preg_match("/^[0-9a-f]{64}\\z/D", $sha) !== 1) $fail("manifest_" . $key . "_sha");
      if (!is_int($bytes) && !(is_string($bytes) && preg_match("/^[0-9]+\\z/D", $bytes) === 1)) $fail("manifest_" . $key . "_bytes");
      if ((int) $bytes <= 0) $fail("manifest_" . $key . "_bytes_zero");
      $sc = @file_get_contents($dir . "/" . $file . ".sha256");
      if (!is_string($sc)) $fail("sidecar_" . $key);
      if (trim($sc) !== $sha . "  " . $file) $fail("sidecar_" . $key . "_mismatch");
      $expected[] = $file . "\t" . $sha;
    }
    if (@file_put_contents($dir . "/expected.tsv", implode("\n", $expected) . "\n") === false) $fail("expected_write");
    exit(0);
  ' "$kind" "$name" "$tmp" 2>/dev/null; then
    warn "remote retention inventory found an invalid manifest or sidecar: $name"
    rm -rf "$tmp"
    return 1
  fi
  if [[ "$verify_payload" == '1' ]]; then
    while IFS=$'\t' read -r file expected; do
      [[ -n "$file" && -n "$expected" ]] || continue
      if ! remote_sha="$(set -o pipefail; "$rclone_bin" cat "$point/$file" "$RCLONE_NO_ASK" --contimeout 15s --timeout 300s 2>/dev/null | sha256_of_stdin)"; then
        warn "remote retention inventory cannot read payload: $name/$file"
        rm -rf "$tmp"
        return 1
      fi
      if [[ "$remote_sha" != "$expected" ]]; then
        warn "remote retention inventory found a payload checksum mismatch: $name/$file"
        rm -rf "$tmp"
        return 1
      fi
    done < "$tmp/expected.tsv"
  fi
  rm -rf "$tmp"
  return 0
}

# Return the verified remote recovery-point names, one per line, newest first.
# A point is included only when every required file is present and its manifest
# and sidecars validate. Payload SHA-256 is re-proved for every point when
# verify_payload=1 (destructive retention). Any listing/read/integrity failure
# returns non-zero so the caller refuses an incomplete inventory.
dzn_remote_complete_names(){
  local rclone_bin="$1" remote_base="$2" kind="$3" verify_payload="${4:-0}"
  local dirs name listing missing file complete=''
  local -a required
  if [[ "$kind" == 'database' ]]; then
    required=(manifest.json database.sql.gz database.sql.gz.sha256)
  else
    required=(manifest.json database.sql.gz database.sql.gz.sha256 public_html.tar.gz public_html.tar.gz.sha256)
  fi
  if ! dirs="$("$rclone_bin" lsf --dirs-only --max-depth 1 "$remote_base" --contimeout 15s --timeout 60s "$RCLONE_NO_ASK" 2>/dev/null)"; then
    warn "remote retention inventory cannot list remote point directories"
    return 1
  fi
  # A name-only listing cannot distinguish duplicate output for one object from
  # two same-name remote objects. Reject ambiguous duplicate names instead of
  # collapsing them, so verification and purge can never address different objects.
  if ! dirs="$(printf '%s\n' "$dirs" | sed 's:/$::')"; then
    warn 'remote retention inventory could not normalize point directory names'
    return 1
  fi
  local duplicates
  if ! duplicates="$(printf '%s\n' "$dirs" | LC_ALL=C sort | uniq -d)"; then
    warn 'remote retention inventory duplicate-name check failed'
    return 1
  fi
  if [[ -n "$duplicates" ]]; then
    warn 'remote retention inventory found ambiguous duplicate point directory names'
    return 1
  fi
  while IFS= read -r name; do
    name="${name%/}"
    [[ "$name" =~ $POINT_RE ]] || continue
    if ! listing="$("$rclone_bin" lsf --max-depth 1 "$remote_base/$name" --contimeout 15s --timeout 60s "$RCLONE_NO_ASK" 2>/dev/null)"; then
      warn "remote retention inventory cannot list point: $name"
      return 1
    fi
    local file_duplicates
    if ! file_duplicates="$(printf '%s\n' "$listing" | LC_ALL=C sort | uniq -d)"; then
      warn "remote retention inventory duplicate-file check failed: $name"
      return 1
    fi
    if [[ -n "$file_duplicates" ]]; then
      warn "remote retention inventory found ambiguous duplicate files in point: $name"
      return 1
    fi
    missing=0
    for file in "${required[@]}"; do
      if ! grep -Fxq -- "$file" <<< "$listing"; then
        missing=1
        break
      fi
    done
    if (( missing == 1 )); then
      # manifest.json is uploaded last, so its presence without every payload/
      # sidecar is a damaged completed point, not an ordinary unfinished upload.
      if grep -Fxq -- 'manifest.json' <<< "$listing"; then
        warn "remote retention inventory found a manifest-bearing point with missing required files: $name"
        return 1
      fi
      continue
    fi
    if ! dzn_remote_verify_point "$rclone_bin" "$remote_base" "$name" "$kind" "$verify_payload"; then
      return 1
    fi
    complete="${complete}${name}"$'\n'
  done <<< "$dirs"
  printf '%s' "$complete" | LC_ALL=C sort -r
}

# Emit the retention-kept point names for the given complete names on stdin.
dzn_select_retention(){
  local kind="$1"
  php -r '
    $kind = (string) ($argv[1] ?? "full");
    $raw = stream_get_contents(STDIN);
    $names = preg_split("/\r?\n/", trim((string) $raw));
    $names = array_values(array_filter($names ?: array(), static function ($n) {
      return is_string($n) && preg_match("/^[0-9]{8}T[0-9]{6}Z\z/D", $n) === 1;
    }));
    usort($names, static function ($a, $b) { return strcmp($b, $a); });
    $total = count($names);
    if ($total === 0) { exit(0); }
    $keep = array();
    if ($total <= 2) {
      foreach ($names as $name) $keep[$name] = true;
    } elseif ($kind === "database") {
      foreach (array_slice($names, 0, 24) as $name) $keep[$name] = true;
      $days = array();
      foreach ($names as $name) {
        $day = substr($name, 0, 8);
        if (!isset($days[$day])) {
          $days[$day] = true;
          $keep[$name] = true;
          if (count($days) >= 7) break;
        }
      }
    } else {
      $days = array();
      foreach ($names as $name) {
        $day = substr($name, 0, 8);
        if (!isset($days[$day])) {
          $days[$day] = true;
          $keep[$name] = true;
          if (count($days) >= 7) break;
        }
      }
      $weeks = array();
      $utc = new DateTimeZone("UTC");
      foreach ($names as $name) {
        $dt = DateTimeImmutable::createFromFormat("Ymd His", substr($name, 0, 8) . " " . substr($name, 9, 6), $utc);
        if (!($dt instanceof DateTimeImmutable)) continue;
        $week = $dt->format("o-W");
        if (!isset($weeks[$week])) {
          $weeks[$week] = true;
          $keep[$name] = true;
          if (count($weeks) >= 4) break;
        }
      }
      $months = array();
      foreach ($names as $name) {
        $month = substr($name, 0, 6);
        if (!isset($months[$month])) {
          $months[$month] = true;
          $keep[$name] = true;
          if (count($months) >= 3) break;
        }
      }
      foreach (array_slice($names, 0, 2) as $name) $keep[$name] = true;
    }
    $kept = array_keys($keep);
    rsort($kept, SORT_STRING);
    foreach ($kept as $name) echo $name, "\n";
  ' "$kind"
}

# Return the remote base directory for the point kind.
dzn_remote_base(){
  local remote_root="${DZN_BACKUP_REMOTE%/}" kind="$1"
  if [[ "$kind" == 'database' ]]; then
    printf '%s/db' "$remote_root"
  else
    printf '%s' "$remote_root"
  fi
}

push_offsite(){
  local point="$1" name="$2" kind="${3:-full}"
  local remote_base target rclone_bin listing file local_sha remote_sha
  local complete keep complete_count keep_count prune_count=0 entry pruned=0
  if [[ -z "$DZN_BACKUP_REMOTE" ]]; then
    printf 'OFFSITE=skipped (DZN_BACKUP_REMOTE unset; the newest two local points remain the fallback)\n'
    return 0
  fi
  rclone_bin="$(resolve_rclone_bin)" || { printf 'OFFSITE=failed (rclone is not installed)\n' >&2; return 1; }
  remote_base="$(dzn_remote_base "$kind")"
  target="$remote_base/$name"
  local -a required
  if [[ "$kind" == 'database' ]]; then
    required=(manifest.json database.sql.gz database.sql.gz.sha256)
  else
    required=(manifest.json database.sql.gz database.sql.gz.sha256 public_html.tar.gz public_html.tar.gz.sha256)
  fi
  local ls_rc=0
  if listing="$("$rclone_bin" lsf --max-depth 1 "$target" --contimeout 15s --timeout 60s "$RCLONE_NO_ASK" 2>/dev/null)"; then
    ls_rc=0
  else
    ls_rc=$?
  fi
  if (( ls_rc == 0 )); then
    if [[ -n "$listing" ]]; then
      printf 'OFFSITE=failed (remote point already exists: %s)\n' "$name" >&2
      return 1
    fi
  elif (( ls_rc != 3 )); then
    printf 'OFFSITE=failed (cannot verify remote point absence: lsf exit %s)\n' "$ls_rc" >&2
    return 1
  fi
  if ! "$rclone_bin" copy "$point" "$target" --exclude 'manifest.json' "$RCLONE_NO_ASK" --contimeout 15s --timeout 300s >/dev/null 2>&1; then
    printf 'OFFSITE=failed (upload of %s)\n' "$name" >&2
    return 1
  fi
  listing="$("$rclone_bin" lsf --max-depth 1 "$target" --contimeout 15s --timeout 60s "$RCLONE_NO_ASK" 2>/dev/null || true)"
  for file in "${required[@]}"; do
    [[ "$file" == 'manifest.json' ]] && continue
    if ! printf '%s\n' "$listing" | grep -Fxq -- "$file"; then
      printf 'OFFSITE=failed (remote payload incomplete: %s/%s)\n' "$name" "$file" >&2
      return 1
    fi
  done
  for file in "${required[@]}"; do
    [[ "$file" == 'manifest.json' ]] && continue
    local_sha="$(sha256_of "$point/$file")" || { printf 'OFFSITE=failed (local sha256 unavailable for %s)\n' "$file" >&2; return 1; }
    remote_sha="$("$rclone_bin" cat "$target/$file" "$RCLONE_NO_ASK" --contimeout 15s --timeout 300s 2>/dev/null | sha256_of_stdin || true)"
    if ! [[ "$remote_sha" =~ $SHA_RE ]] || [[ "$remote_sha" != "$local_sha" ]]; then
      printf 'OFFSITE=failed (remote checksum mismatch for %s)\n' "$file" >&2
      return 1
    fi
  done
  if ! "$rclone_bin" copyto "$point/manifest.json" "$target/manifest.json" "$RCLONE_NO_ASK" --contimeout 15s --timeout 60s >/dev/null 2>&1; then
    printf 'OFFSITE=failed (manifest upload of %s)\n' "$name" >&2
    return 1
  fi
  listing="$("$rclone_bin" lsf --max-depth 1 "$target" --contimeout 15s --timeout 60s "$RCLONE_NO_ASK" 2>/dev/null || true)"
  for file in "${required[@]}"; do
    if ! printf '%s\n' "$listing" | grep -Fxq -- "$file"; then
      printf 'OFFSITE=failed (remote point is incomplete: %s/%s)\n' "$name" "$file" >&2
      return 1
    fi
  done
  local_sha="$(sha256_of "$point/manifest.json")" || { printf 'OFFSITE=failed (local sha256 unavailable for manifest.json)\n' >&2; return 1; }
  remote_sha="$("$rclone_bin" cat "$target/manifest.json" "$RCLONE_NO_ASK" --contimeout 15s --timeout 60s 2>/dev/null | sha256_of_stdin || true)"
  if ! [[ "$remote_sha" =~ $SHA_RE ]] || [[ "$remote_sha" != "$local_sha" ]]; then
    "$rclone_bin" deletefile "$target/manifest.json" "$RCLONE_NO_ASK" --contimeout 15s --timeout 60s >/dev/null 2>&1 || true
    printf 'OFFSITE=failed (remote checksum mismatch for manifest.json)\n' >&2
    return 1
  fi
  printf 'REMOTE_VERIFIED=ok point=%s files=%s\n' "$name" "${#required[@]}"

  local verify_payload=0 inventory_rc=0
  if [[ "$DZN_BACKUP_PRUNE_ENABLED" == '1' ]]; then verify_payload=1; fi
  if ! complete="$(dzn_remote_complete_names "$rclone_bin" "$remote_base" "$kind" "$verify_payload")"; then
    inventory_rc=1
  fi
  if (( inventory_rc == 1 )); then
    printf 'OFFSITE=failed (retention plan unavailable; refusing unsafe prune)\n' >&2
    return 1
  fi
  if [[ -n "$complete" ]]; then
    if ! keep="$(printf '%s' "$complete" | dzn_select_retention "$kind")"; then
      printf 'OFFSITE=failed (retention plan unavailable; refusing unsafe prune)\n' >&2
      return 1
    fi
  else
    keep=''
  fi
  complete_count="$(awk 'NF{n++} END{print n+0}' <<< "$complete")"
  keep_count="$(awk 'NF{n++} END{print n+0}' <<< "$keep")"
  [[ "$complete_count" =~ ^[0-9]+$ ]] || complete_count=0
  [[ "$keep_count" =~ ^[0-9]+$ ]] || keep_count=0
  if (( complete_count == 0 || keep_count == 0 )); then
    printf 'OFFSITE=failed (retention plan unavailable; refusing unsafe prune)\n' >&2
    return 1
  fi
  if (( complete_count >= 2 && keep_count < 2 )); then
    printf 'OFFSITE=failed (retention plan below two-point minimum; refusing unsafe prune)\n' >&2
    return 1
  fi
  if ! keep_unique="$(printf '%s\n' "$keep" | LC_ALL=C sort -u)"; then
    printf 'OFFSITE=failed (retention plan unavailable; refusing unsafe prune)\n' >&2
    return 1
  fi
  keep_unique_count="$(awk 'NF{n++} END{print n+0}' <<< "$keep_unique")"
  if (( keep_unique_count != keep_count )); then
    printf 'OFFSITE=failed (retention plan contains duplicates; refusing unsafe prune)\n' >&2
    return 1
  fi
  while IFS= read -r entry; do
    [[ -n "$entry" ]] || continue
    if ! grep -Fxq -- "$entry" <<< "$complete"; then
      printf 'OFFSITE=failed (retention plan names an unverified point; refusing unsafe prune)\n' >&2
      return 1
    fi
  done <<< "$keep"
  # Compute and validate the complete purge candidate set before any deletion.
  # A membership-check error (grep exit 2/other), unlike clean no-match exit 1,
  # must refuse instead of treating a kept point as removable.
  purge_candidates=''
  while IFS= read -r entry; do
    [[ -n "$entry" ]] || continue
    grep_rc=0
    grep -Fxq -- "$entry" <<< "$keep" || grep_rc=$?
    if (( grep_rc == 0 )); then continue; fi
    if (( grep_rc != 1 )); then
      printf 'OFFSITE=failed (retention keep-membership check failed; refusing unsafe prune)\n' >&2
      return 1
    fi
    purge_candidates="${purge_candidates}${entry}"$'\n'
  done <<< "$complete"
  while IFS= read -r entry; do
    [[ -n "$entry" ]] || continue
    prune_count=$((prune_count + 1))
    if [[ "$DZN_BACKUP_PRUNE_ENABLED" == '1' ]]; then
      if "$rclone_bin" purge "$remote_base/$entry" "$RCLONE_NO_ASK" --contimeout 15s --timeout 120s >/dev/null 2>&1; then
        printf 'PRUNED-REMOTE %s\n' "$entry"
        pruned=$((pruned + 1))
      else
        warn "could not prune remote point: $entry"
      fi
    else
      printf 'PLANNED_REMOTE_PRUNE kind=%s point=%s\n' "$kind" "$entry"
    fi
  done <<< "$purge_candidates"
  if [[ "$DZN_BACKUP_PRUNE_ENABLED" == '1' ]]; then
    printf 'RETENTION kind=%s complete=%s kept=%s planned_prune=%s pruned=%s mode=enforce\n' "$kind" "$complete_count" "$keep_count" "$prune_count" "$pruned"
  else
    printf 'RETENTION kind=%s complete=%s kept=%s planned_prune=%s pruned=0 mode=report\n' "$kind" "$complete_count" "$keep_count" "$prune_count"
  fi
  printf 'OFFSITE=ok (remote=%s kept=%s pruned=%s)\n' "$remote_base" "$keep_count" "$pruned"
  return 0
}
main(){
  local arg env_type build schema plugin_identity plugin_schema stamp created point base parent excluded rel_backup member_types required theme_probe_ok static_rel captured_identity captured_build captured_schema
  local db_sha files_sha db_bytes files_bytes offsite='skipped' tar_args=()
  local database_only=0 point_kind='full' points_dir log_file log_path
  local started_utc started_ms completed_utc end_ms duration_ms

  for arg in "$@"; do
    case "$arg" in
      -h|--help) usage ;;
      --database-only) database_only=1 ;;
      *) fail "unknown argument: $arg (use --help)" ;;
    esac
  done
  if (( database_only == 1 )); then point_kind='database'; fi

  command -v wp >/dev/null 2>&1 || fail 'WP-CLI is required on the production host'
  command -v gzip >/dev/null 2>&1 || fail 'gzip is required'
  command -v tar >/dev/null 2>&1 || fail 'tar is required'
  [[ -d "$DZN_ROOT" ]] || fail 'expected WordPress root is unavailable'
  DZN_ROOT="$(cd "$DZN_ROOT" && pwd -P)"
  [[ -f "$DZN_ROOT/wp-load.php" && -f "$DZN_ROOT/wp-config.php" ]] || fail 'expected WordPress root is unavailable'
  if [[ "$DZN_ROOT" != "$(dzn_canonical "$HOME/$ROOT_REL")" ]]; then
    warn "taking a point for a non-canonical root: $DZN_ROOT"
  fi

  [[ "$DZN_BACKUP_ROOT" == /* ]] || fail 'DZN_BACKUP_ROOT must be an absolute path'
  [[ "$DZN_BACKUP_ROOT" != '/' ]] || fail 'DZN_BACKUP_ROOT must not be the filesystem root'
  if [[ "$point_kind" == 'database' ]]; then
    points_dir="$DZN_BACKUP_ROOT/db-points"
    log_file="$DZN_BACKUP_ROOT/database-point.log"
  else
    points_dir="$DZN_BACKUP_ROOT/points"
    log_file="$DZN_BACKUP_ROOT/backup-point.log"
  fi
  mkdir -p "$points_dir" 2>/dev/null || true
  [[ -d "$points_dir" ]] || fail "backup root is unavailable: $DZN_BACKUP_ROOT"
  chmod 700 "$DZN_BACKUP_ROOT" "$points_dir" 2>/dev/null || true
  exec 9>"$DZN_BACKUP_ROOT/.backup-point.lock" || fail 'cannot open the run lock'
  if command -v flock >/dev/null 2>&1; then
    flock -n 9 || { printf 'SKIP  another rollback-point run holds the lock\n'; exit 0; }
  fi
  started_utc="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  started_ms="$(now_ms)"

  env_type="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes eval 'echo function_exists("wp_get_environment_type") ? wp_get_environment_type() : "unknown";')"
  [[ "$env_type" == 'production' ]] || fail "refusing: wp_get_environment_type() is '$env_type', not 'production'"

  plugin_identity="$DZN_ROOT/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
  build="$(php_string_define "$plugin_identity" DZN_PLATFORM_BUILD_ID || true)"
  [[ "$build" =~ $BUILD_RE ]] || fail "refusing: deployed build identity '$build' is not main-<12 hex>; deploy the current production build first"

  schema="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes eval 'echo (string) get_option("dzn_platform_schema_version", "");')"
  [[ "$schema" =~ $SCHEMA_RE ]] || fail "refusing: dzn_platform_schema_version is '$schema', not a numeric schema version"
  plugin_schema="$(php_string_define "$plugin_identity" DZN_PLATFORM_SCHEMA_VERSION || true)"
  [[ "$plugin_schema" =~ $SCHEMA_RE ]] || fail "refusing: deployed Platform schema constant is unreadable; cannot take a restorable point"
  [[ "$plugin_schema" == "$schema" ]] || fail "refusing: deployed Platform schema constant '$plugin_schema' does not match dzn_platform_schema_version '$schema'"

  stamp="$(date -u +%Y%m%dT%H%M%SZ)"
  [[ "$stamp" =~ $POINT_RE ]] || fail 'could not derive a UTC point name'
  DZN_WORK="$points_dir/.work-$stamp-$$"
  point="$points_dir/$stamp"
  [[ ! -e "$point" ]] || fail "refusing to overwrite the existing rollback point $stamp"
  umask 077
  mkdir -p "$DZN_WORK" || fail 'could not create the rollback-point workspace'

  cleanup(){
    local rc=$?
    trap - EXIT
    if [[ -n "${DZN_WORK:-}" && -d "$DZN_WORK" ]]; then rm -rf "$DZN_WORK"; fi
    exit "$rc"
  }
  trap cleanup EXIT

  # WP-CLI's db export uses Symfony Process, which needs proc_open(). A hardened
  # PHP CLI can disable it while WP-CLI's other commands still work. Keep the
  # WP-CLI path first, then dump directly with the credentials WordPress already
  # stores; the password travels only through MYSQL_PWD, never argv or logs.
  export_database(){
    local target="$1"
    rm -f "$target"
    if wp --path="$DZN_ROOT" --skip-plugins --skip-themes db export "$target" --add-drop-table >/dev/null 2>&1 && [[ -s "$target" ]]; then
      return 0
    fi
    local dump=''
    if command -v mariadb-dump >/dev/null 2>&1; then dump='mariadb-dump'
    elif command -v mysqldump >/dev/null 2>&1; then dump='mysqldump'
    fi
    [[ -n "$dump" ]] || fail 'database export failed and neither mariadb-dump nor mysqldump is installed'
    local db_name db_user db_pass db_host host port socket rest protocol
    db_name="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes config get DB_NAME)" || fail 'database name is unavailable'
    db_user="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes config get DB_USER)" || fail 'database user is unavailable'
    db_pass="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes config get DB_PASSWORD)" || fail 'database password is unavailable'
    db_host="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes config get DB_HOST)" || fail 'database host is unavailable'
    [[ -n "$db_name" && -n "$db_user" ]] || fail 'database credentials are incomplete'
    host="$db_host"; port=''; socket=''; rest=''; protocol=''
    case "$db_host" in
      localhost)
        host='localhost'; protocol='SOCKET' ;;
      localhost:/*)
        host=''; socket="${db_host#localhost:}"; protocol='SOCKET' ;;
      localhost:*)
        rest="${db_host#localhost:}"
        [[ "$rest" =~ ^[0-9]+$ ]] || fail 'database host is malformed'
        host='localhost'; port="$rest"; protocol='TCP' ;;
      127.0.0.1)
        host='127.0.0.1'; protocol='TCP' ;;
      127.0.0.1:*)
        rest="${db_host#127.0.0.1:}"
        [[ "$rest" =~ ^[0-9]+$ ]] || fail 'database host is malformed'
        host='127.0.0.1'; port="$rest"; protocol='TCP' ;;
      \[::1\])
        host='::1'; protocol='TCP' ;;
      \[::1\]:*)
        rest="${db_host#\[::1\]:}"
        [[ "$rest" =~ ^[0-9]+$ ]] || fail 'database host is malformed'
        host='::1'; port="$rest"; protocol='TCP' ;;
      /*)
        fail 'database host is malformed' ;;
      *:*)
        host="${db_host%%:*}"; rest="${db_host#*:}"
        [[ "$rest" =~ ^[0-9]+$ ]] || fail 'database host is malformed'
        port="$rest"; protocol='TCP' ;;
      *)
        host="$db_host"; protocol='TCP' ;;
    esac
    if [[ -z "$socket" && "$host" == 'localhost' ]]; then
      socket="$(php -r 'echo ini_get("mysqli.default_socket");' 2>/dev/null || true)"
    fi
    [[ -n "$protocol" ]] || fail 'database transport protocol is unknown'
    if [[ "$protocol" == 'SOCKET' && -z "$socket" ]]; then fail 'database socket path is unavailable'; fi
    local args=(--no-defaults --protocol="$protocol" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4)
    [[ -n "$host" && "$host" != 'localhost' ]] && args+=(--host="$host")
    [[ -n "$port" ]] && args+=(--port="$port")
    [[ -n "$socket" ]] && args+=(--socket="$socket")
    MYSQL_PWD="$db_pass" "$dump" "${args[@]}" --user="$db_user" "$db_name" > "$target" || fail 'direct database export failed'
    [[ -s "$target" ]] || fail 'direct database export is empty'
    printf 'DB_EXPORT=direct-fallback\n'
  }
  export_database "$DZN_WORK/database.sql"
  [[ -s "$DZN_WORK/database.sql" ]] || fail 'database export is empty'
  gzip -9 "$DZN_WORK/database.sql" || fail 'database export could not be compressed'
  rm -f "$DZN_WORK/database.sql"
  gzip -t "$DZN_WORK/database.sql.gz" || fail 'database export failed gzip integrity'
  db_sha="$(sha256_of "$DZN_WORK/database.sql.gz")" || fail 'no SHA-256 tool is available'
  write_sidecar "$DZN_WORK" 'database.sql.gz' "$db_sha"
  db_sha="$(verify_archive "$DZN_WORK" 'database.sql.gz')" || fail 'database export failed verification'
  db_bytes="$(file_bytes "$DZN_WORK/database.sql.gz")"
  if (( db_bytes < DB_SANITY_BYTES )); then
    fail "database export is implausibly small ($db_bytes bytes); stop and inspect"
  fi
  if ! gzip -dc "$DZN_WORK/database.sql.gz" | grep -c 'CREATE TABLE' >/dev/null; then
    fail 'database export contains no CREATE TABLE statement'
  fi

  if [[ "$point_kind" == 'full' ]]; then
    base="$(basename "$DZN_ROOT")"
    parent="$(dirname "$DZN_ROOT")"
    tar_args=(-C "$parent" -czf "$DZN_WORK/public_html.tar.gz" "--exclude=$base/wp-content/cache")
    rel_backup="$(dzn_under "$DZN_BACKUP_ROOT" "$DZN_ROOT")"
    excluded="\"$base/wp-content/cache\""
    if [[ -n "$rel_backup" ]]; then
      tar_args+=("--exclude=$base/$rel_backup")
      excluded="$excluded,\"$base/$rel_backup\""
    fi
    tar_args+=("$base")
    tar_rc=0
    tar "${tar_args[@]}" || tar_rc=$?
    # A live WordPress site always has writers inside wp-content (cron, uploads,
    # sessions), so tar routinely exits 1 with "file changed as we read it".
    # That archive is internally consistent and usable for restore, and the
    # gzip/SHA-256/listing verification below re-proves it; exit 1 is therefore
    # accepted and recorded, while exit codes >= 2 are real failures.
    if (( tar_rc >= 2 )); then
      fail "file archive failed (tar exit $tar_rc)"
    fi
    if (( tar_rc == 1 )); then
      printf 'FILES_TAR_WARN=changed-during-read\n' >&2
    fi
    gzip -t "$DZN_WORK/public_html.tar.gz" || fail 'file archive failed gzip integrity'
    files_sha="$(sha256_of "$DZN_WORK/public_html.tar.gz")" || fail 'no SHA-256 tool is available'
    write_sidecar "$DZN_WORK" 'public_html.tar.gz' "$files_sha"
    files_sha="$(verify_archive "$DZN_WORK" 'public_html.tar.gz')" || fail 'file archive failed verification'
    files_bytes="$(file_bytes "$DZN_WORK/public_html.tar.gz")"
    tar -tvzf "$DZN_WORK/public_html.tar.gz" > "$DZN_WORK/files.list" || fail 'file archive failed to list'
    for required in "$base/wp-config.php" "$base/wp-load.php" "$base/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"; do
      member_types="$(awk -v member="$required" 'NF { if ($NF == member) print substr($0,1,1) }' "$DZN_WORK/files.list")"
      if [[ -z "$member_types" ]]; then
        fail "file archive is missing $required"
      fi
      if [[ "$member_types" != '-' ]]; then
        fail "file archive member $required must be a regular file"
      fi
    done
    theme_probe_ok=0
    for static_rel in assets/css/theme.css style.css; do
      required="$base/wp-content/themes/delnavazan-theme/$static_rel"
      member_types="$(awk -v member="$required" 'NF { if ($NF == member) print substr($0,1,1) }' "$DZN_WORK/files.list")"
      if [[ "$member_types" == '-' ]]; then
        theme_probe_ok=1
        break
      fi
    done
    rm -f "$DZN_WORK/files.list"
    (( theme_probe_ok == 1 )) || fail 'file archive is missing a regular Delnavazan theme static probe asset'
    captured_identity="$DZN_WORK/captured-identity.php"
    tar -xOzf "$DZN_WORK/public_html.tar.gz" "$base/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" > "$captured_identity" 2>/dev/null || fail 'captured platform identity file could not be read from the archive'
    captured_build="$(php_string_define "$captured_identity" DZN_PLATFORM_BUILD_ID || true)"
    captured_schema="$(php_string_define "$captured_identity" DZN_PLATFORM_SCHEMA_VERSION || true)"
    rm -f "$captured_identity"
    [[ "$captured_build" == "$build" ]] || fail "captured plugin build '$captured_build' does not match recorded build '$build'; capture raced with a code change"
    [[ "$captured_schema" == "$schema" ]] || fail "captured plugin schema '$captured_schema' does not match recorded schema '$schema'; capture raced with a code change"
  else
    files_sha='not_applicable'
    files_bytes=0
  fi

  completed_utc="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  end_ms="$(now_ms)"
  duration_ms=$((end_ms - started_ms))
  (( duration_ms >= 0 )) || duration_ms=0
  if [[ "$point_kind" == 'database' ]]; then
    cat > "$DZN_WORK/manifest.json" <<JSON
{
  "tool": "deployment/qa/backup-point.sh",
  "format": 2,
  "point_kind": "database",
  "point": "$stamp",
  "created_utc": "$completed_utc",
  "started_utc": "$started_utc",
  "completed_utc": "$completed_utc",
  "duration_ms": $duration_ms,
  "environment": "production",
  "build_id": "$build",
  "schema_version": "$schema",
  "local_fallback_keep": $DZN_BACKUP_KEEP,
  "retention_policy": "hourly24_daily7",
  "database": {"file": "database.sql.gz", "sha256": "$db_sha", "bytes": $db_bytes},
  "restore_tool": "deployment/qa/restore-point.sh --database-only"
}
JSON
    chmod 600 "$DZN_WORK/manifest.json" "$DZN_WORK/database.sql.gz" "$DZN_WORK/database.sql.gz.sha256"
  else
    cat > "$DZN_WORK/manifest.json" <<JSON
{
  "tool": "deployment/qa/backup-point.sh",
  "format": 1,
  "point_kind": "full",
  "point": "$stamp",
  "created_utc": "$completed_utc",
  "started_utc": "$started_utc",
  "completed_utc": "$completed_utc",
  "duration_ms": $duration_ms,
  "environment": "production",
  "build_id": "$build",
  "schema_version": "$schema",
  "local_fallback_keep": $DZN_BACKUP_KEEP,
  "retention_policy": "daily7_weekly4_monthly3",
  "wordpress_root": "$base",
  "database": {"file": "database.sql.gz", "sha256": "$db_sha", "bytes": $db_bytes},
  "files": {"file": "public_html.tar.gz", "sha256": "$files_sha", "bytes": $files_bytes, "excluded": [$excluded]},
  "restore_tool": "deployment/qa/restore-point.sh"
}
JSON
    chmod 600 "$DZN_WORK/manifest.json" "$DZN_WORK/database.sql.gz" "$DZN_WORK/public_html.tar.gz" \
      "$DZN_WORK/database.sql.gz.sha256" "$DZN_WORK/public_html.tar.gz.sha256"
  fi
  mv "$DZN_WORK" "$point" || fail 'could not publish the rollback point'
  chmod 700 "$point"

  printf 'LOCAL_POINT=%s\n' "$point"
  printf 'POINT_KIND=%s\n' "$point_kind"
  printf 'BUILD=%s\n' "$build"
  printf 'SCHEMA=%s\n' "$schema"
  printf 'DB_SHA256=%s\n' "$db_sha"
  if [[ "$point_kind" == 'database' ]]; then
    printf 'FILES_SHA256=not_applicable\n'
    printf 'KB=%s/0\n' "$((db_bytes / 1024))"
    printf 'DB_BYTES=%s\n' "$db_bytes"
  else
    printf 'FILES_SHA256=%s\n' "$files_sha"
    printf 'KB=%s/%s\n' "$((db_bytes / 1024))" "$((files_bytes / 1024))"
    printf 'DB_BYTES=%s\n' "$db_bytes"
    printf 'FILES_BYTES=%s\n' "$files_bytes"
  fi
  printf 'DURATION_MS=%s\n' "$duration_ms"

  # The local point exists only until the remote copy is verified. With a
  # configured remote, the host keeps no rollback points; without one, the
  # newest two local points remain as the only fallback.
  if push_offsite "$point" "$stamp" "$point_kind"; then
    if [[ -n "$DZN_BACKUP_REMOTE" ]]; then offsite='ok'; fi
  else
    offsite='failed'
  fi
  if [[ "$offsite" == 'ok' ]]; then
    if rm -rf "$point"; then
      printf 'LOCAL_POINT=removed\n'
    else
      warn "cannot remove the local point $point; the off-site copy is verified"
    fi
    if [[ "$point_kind" == 'database' ]]; then
      dzn_prune_database_points "$points_dir" 0 || warn 'local database retention pass failed; inspect the points directory'
    else
      dzn_prune_points "$DZN_BACKUP_ROOT/points" 0 || warn 'local retention pass failed; inspect the points directory'
    fi
    printf 'POINT=%s/%s\n' "$(dzn_remote_base "$point_kind")" "$stamp"
  else
    if [[ "$point_kind" == 'database' ]]; then
      dzn_prune_database_points "$points_dir" "$DZN_BACKUP_KEEP" || warn 'local database retention pass failed; inspect the points directory'
    else
      dzn_prune_points "$DZN_BACKUP_ROOT/points" "$DZN_BACKUP_KEEP" || warn 'local retention pass failed; inspect the points directory'
    fi
    printf 'POINT=%s\n' "$point"
  fi
  printf 'OFFSITE=%s\n' "$offsite" | tee -a "$log_file"
  printf '%s point=%s kind=%s build=%s schema=%s db_sha=%s files_sha=%s local_fallback_keep=%s offsite=%s duration_ms=%s db_bytes=%s files_bytes=%s\n' \
    "$completed_utc" "$stamp" "$point_kind" "$build" "$schema" "$db_sha" "$files_sha" "$DZN_BACKUP_KEEP" "$offsite" "$duration_ms" "$db_bytes" "$files_bytes" \
    >> "$log_file"

  [[ "$offsite" != 'failed' ]] || fail "rollback point $stamp is valid locally but the off-site copy failed"
  printf 'ROLLBACK_POINT=ok\n'
}

if [[ "${BASH_SOURCE[0]:-}" == "$0" || -z "${BASH_SOURCE[0]:-}" ]]; then
  main "$@"
fi
