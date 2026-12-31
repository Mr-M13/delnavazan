#!/usr/bin/env bash
# One-step production rollback: restore a verified rollback point taken by
# deployment/qa/backup-point.sh.
#
# Runs on the production host as the restricted DirectAdmin account:
#   ssh "$PRODUCTION_SSH_USER@cp119.hosting-cloud.net" 'bash -s' -- --confirm RESTORE \
#     < deployment/qa/restore-point.sh
# or, with the script copied to the host:
#   bash ~/bin/dzn-restore-point.sh --point 20261116T031700Z --confirm RESTORE
#
# Full points (format 1) restore the database and application files; with
# --database-only, a format 2 database-only point restores only the database
# after verifying the live build/schema pairing and leaves application files
# unchanged.
#
# Order of work, and why:
#   1. verify the manifest, checksum sidecar(s), gzip/tar integrity and the
#      schema/build pairing before anything is touched (a corrupt point never opens a
#      maintenance window);
#   2. detect an existing maintenance window and preserve it, otherwise enable
#      one, so no Student/Teacher/provider write lands mid-restore;
#   3. export the CURRENT database as a verified pre-restore safety copy
#      (WP-CLI db export first, then a direct mariadb-dump/mysqldump fallback
#      with the credentials passed only through MYSQL_PWD);
#   4. restore the database FIRST (WP-CLI db import first, then a direct
#      mariadb/mysql client fallback). If the import fails or the restored
#      schema does not match the manifest, the live application files are still
#      the previous ones, so the failure is a database-only failure with a
#      known safety copy;
#   5. only then replace the files, atomically, keeping the previous tree beside
#      the live one for the operator;
#   6. flush caches, prove the restored code identity, run a read-only static
#      HTTP probe (which still answers 200 while maintenance mode is on because
#      the web server serves it without PHP), deactivate maintenance, then run a
#      read-only homepage smoke.
#
# Maintenance mode answers every anonymous PHP request with HTTP 503, so a
# homepage "HTTP 200, no auth" check can only run after maintenance is
# deactivated. If that smoke fails, maintenance is re-activated immediately and
# the run fails closed: the site is never left live on an unverified restore.
#
# Fail-closed: the exact `--confirm RESTORE` token is mandatory, a missing or
# corrupt archive aborts before anything changes, and a database schema mismatch
# is refused before mutation: a full restore may accept it only through the
# explicit --force recovery exception (which replaces code and database together),
# while --database-only keeps the live code and never overrides schema
# compatibility even with --force.
#
# Environment (values only, never secrets):
#   DZN_BACKUP_ROOT         rollback-point root
#                           (default $HOME/backups/delnavazan-rollback-points)
#   DZN_RESTORE_SMOKE_URL   read-only smoke base URL (default https://delnavazan.com;
#                           override only for the documented disposable-stack drill)
#   DZN_BACKUP_WP_ROOT      WordPress root; a non-canonical root also needs
#                           --allow-alt-root and is refused otherwise
set -Eeuo pipefail

readonly ROOT_REL='domains/delnavazan.com/public_html'
readonly DZN_RESTORE_KEEP=2
readonly CONFIRM_VALUE='RESTORE'
readonly POINT_RE='^[0-9]{8}T[0-9]{6}Z$'
readonly BUILD_RE='^main-[0-9a-f]{12}$'
readonly SCHEMA_RE='^[0-9]{1,6}$'
readonly SHA_RE='^[0-9a-f]{64}$'
readonly STATIC_PROBE_FALLBACKS='assets/css/theme.css style.css'
readonly DB_FILE='database.sql.gz'
readonly FILES_FILE='public_html.tar.gz'
readonly MAINTENANCE_BARRIER_LINE='<?php $upgrading = PHP_INT_MAX; // DZN-RESTORE-BARRIER'

DZN_STAGE_DIR=''
DZN_RESTORE_LOCK=''
DZN_RESTORE_LOCK_TOKEN=''
DZN_MUTATION_LOCK=''
DZN_MUTATION_LOCK_TOKEN=''
DZN_STABLE_OVERRIDE=''
DZN_ORIGINAL_LIVE_CONFIG=''
DZN_LIVE_CONFIG_REPLACED=0
DZN_TREE_SWAPPED=0
DZN_MAINTENANCE_MANAGED=0
DZN_STAGE_TREE=''
DZN_VALIDATED_OVERRIDE_SHA=''
DZN_CONFIG_RECOVERY_FAILED=0

DZN_ROOT="${DZN_BACKUP_WP_ROOT:-$HOME/$ROOT_REL}"
DZN_BACKUP_ROOT="${DZN_BACKUP_ROOT:-$HOME/backups/delnavazan-rollback-points}"
DZN_SMOKE_URL="${DZN_RESTORE_SMOKE_URL:-https://delnavazan.com}"
DZN_SMOKE_URL="${DZN_SMOKE_URL%/}"

fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }
warn(){ printf 'WARN  %s\n' "$1" >&2; }

usage(){
  cat >&2 <<'EOF'
usage: bash deployment/qa/restore-point.sh [--database-only] [--point <UTC-point>] [--force]
                                           [--dry-run] [--allow-alt-root]
                                           [--config-override <path>]
                                           --confirm RESTORE

  --database-only      restore a verified format 2 database-only point from
                       db-points/ against the exact matching deployed schema;
                       schema compatibility is not overridable; application files
                       are not replaced
  --point <UTC-point>  rollback point to restore (default: newest complete point)
  --force              for a full restore, accept a database schema that differs
                       from the deployed code (code and database are replaced
                       together); for --database-only only a matching-schema live
                       build-label mismatch may be accepted (never a schema mismatch)
  --dry-run            verify everything and print the plan; change nothing
  --allow-alt-root     permit a non-canonical DZN_BACKUP_WP_ROOT (drill only)
  --config-override    stage this absolute PHP file as the restored wp-config.php
                       instead of the archive copy (isolated drills only; requires
                       --allow-alt-root and a non-canonical root)
  --confirm RESTORE    mandatory exact confirmation token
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

# Read one literal string define from a PHP file without executing it. This keeps
# schema/build identity checks read-only: loading the platform plugin merely to read
# its constants would run plugins_loaded and can invoke Migrator::maybe_upgrade().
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

platform_identity_file(){
  printf '%s/wp-content/plugins/delnavazan-platform/delnavazan-platform.php' "$1"
}

maintenance_barrier_ok(){
  local root="${1:-}" file upgrading now
  [[ -n "$root" && -d "$root" ]] || return 1
  file="$root/.maintenance"
  [[ -f "$file" && ! -L "$file" ]] || return 1
  upgrading="$(php -r '
    $file=(string)($argv[1]??"");
    $src=is_file($file)?@file_get_contents($file):false;
    if(!is_string($src)){exit(2);}
    if(preg_match("/upgrading\\s*=\\s*(PHP_INT_MAX|[0-9]+)\\s*;/",$src,$m)===1){echo $m[1];exit(0);}
    exit(3);
  ' "$file" 2>/dev/null || true)"
  [[ "$upgrading" == 'PHP_INT_MAX' ]] && return 0
  [[ "$upgrading" =~ ^[0-9]+$ ]] || return 1
  now="$(date +%s)"
  # Mirror WordPress wp_is_maintenance_mode(): an older timestamp than 600s is
  # considered inactive. Restore itself writes PHP_INT_MAX (never time-expiring)
  # so the barrier can only be removed by verified deactivation or an operator.
  (( upgrading > now - 600 ))
}

restore_maintenance_barrier_exact(){
  local root="${1:-}" file
  [[ -n "$root" && -d "$root" ]] || return 1
  file="$root/.maintenance"
  [[ -f "$file" && ! -L "$file" ]] || return 1
  [[ "$(cat -- "$file" 2>/dev/null || true)" == "$MAINTENANCE_BARRIER_LINE" ]]
}

write_persistent_maintenance_marker(){
  local root="$1" tmp
  tmp="$root/.maintenance.dzn-$$-$RANDOM"
  if ! printf '%s\n' "$MAINTENANCE_BARRIER_LINE" > "$tmp" || ! chmod 644 "$tmp" || ! mv -f -- "$tmp" "$root/.maintenance"; then
    rm -f -- "$tmp" 2>/dev/null || true
    return 1
  fi
  maintenance_barrier_ok "$root" && restore_maintenance_barrier_exact "$root"
}

activate_maintenance_verified(){
  local root="$1"
  if ! maintenance_barrier_ok "$root"; then
    wp --path="$root" --skip-plugins --skip-themes maintenance-mode activate >/dev/null 2>&1 || return 1
  fi
  if ! write_persistent_maintenance_marker "$root"; then
    return 1
  fi
  maintenance_barrier_ok "$root"
}

install_config_atomic(){
  local src="$1" dest="$2" expected="${3:-}" dir tmp sha
  [[ -f "$src" && ! -L "$src" ]] || return 1
  dir="$(dirname "$dest")"
  tmp="$dir/.wp-config.dzn-restore-$$-$RANDOM"
  if ! cp -- "$src" "$tmp" || ! chmod 600 "$tmp"; then
    rm -f -- "$tmp" 2>/dev/null || true
    return 1
  fi
  sha="$(sha256_of "$tmp" 2>/dev/null || true)"
  if [[ -z "$sha" || ( -n "$expected" && "$sha" != "$expected" ) ]]; then
    rm -f -- "$tmp" 2>/dev/null || true
    return 1
  fi
  if [[ -L "$dest" ]]; then
    rm -f -- "$tmp" 2>/dev/null || true
    return 1
  fi
  if ! mv -f -- "$tmp" "$dest"; then
    rm -f -- "$tmp" 2>/dev/null || true
    return 1
  fi
  [[ -f "$dest" && ! -L "$dest" ]] || return 1
  [[ -z "$expected" || "$(sha256_of "$dest" 2>/dev/null || true)" == "$expected" ]]
}

# Validate a drill smoke URL: only plain http(s) loopback origins are allowed.
validate_drill_smoke_url(){
  local url="$1"
  php -r '
    $url=(string)($argv[1]??"");
    $p=parse_url($url);
    if(!is_array($p)){exit(1);}
    $scheme=strtolower((string)($p["scheme"]??""));
    if(!in_array($scheme,array("http","https"),true)){exit(1);}
    if(isset($p["user"])||isset($p["pass"])||isset($p["query"])||isset($p["fragment"])){exit(1);}
    $host=strtolower(trim((string)($p["host"]??""),"[]"));
    if(!in_array($host,array("127.0.0.1","localhost","::1"),true)){exit(1);}
    if(isset($p["path"])&&$p["path"]!==""&&$p["path"]!=="/"){exit(1);}
    if(isset($p["port"])&&((int)$p["port"]<1||(int)$p["port"]>65535)){exit(1);}
    echo "OK"; exit(0);
  ' "$url" 2>/dev/null
}

# Strict narrow wp-config.php parser/validator for drills: only literal string
# define() statements (plus optional table prefix and the standard wp-settings
# require_once) are accepted, so comments/inactive declarations or alternate DB
# routing cannot influence which database the restore uses. Outputs only fixed
# status tokens, never credential values.
config_override_check(){
  local live="$1" override="$2"
  php -r '
    function dzn_php_string($lit) {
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
    function dzn_parse_config($path) {
      $src=is_file($path)?@file_get_contents($path):false;
      if(!is_string($src)) return array("error"=>"unreadable");
      $tokens=token_get_all($src);
      $skip_ws=function($i) use($tokens) {
        $n=count($tokens);
        while($i<$n){
          $tok=$tokens[$i];
          if(is_array($tok)&&in_array($tok[0],array(T_WHITESPACE,T_COMMENT,T_DOC_COMMENT),true)){$i++;continue;}
          break;
        }
        return $i;
      };
      $text=function($tok){ return is_array($tok)?$tok[1]:$tok; };
      $defines=array(); $i=0; $n=count($tokens); $saw_open=false;
      while($i<$n){
        $tok=$tokens[$i];
        if(is_array($tok)&&$tok[0]===T_OPEN_TAG){$saw_open=true;$i++;continue;}
        if(is_array($tok)&&in_array($tok[0],array(T_WHITESPACE,T_COMMENT,T_DOC_COMMENT),true)){$i++;continue;}
        if(is_array($tok)&&$tok[0]===T_CLOSE_TAG){$i++;continue;}
        if(is_array($tok)&&$tok[0]===T_STRING&&strtolower($tok[1])==="define"){
          $j=$skip_ws($i+1);
          if($text($tokens[$j]??null)!=="(") return array("error"=>"ambiguous");
          $j=$skip_ws($j+1);
          if(!is_array($tokens[$j]??null)||$tokens[$j][0]!==T_CONSTANT_ENCAPSED_STRING) return array("error"=>"ambiguous");
          $decName=dzn_php_string($tokens[$j][1]);
          if(!isset($decName["ok"])) return array("error"=>"ambiguous");
          $name=$decName["value"];
          if($name===""||preg_match("/^[A-Z0-9_]+$/",$name)!==1) return array("error"=>"ambiguous");
          $allowed=array("DB_NAME","DB_USER","DB_PASSWORD","DB_HOST","DB_CHARSET","DB_COLLATE","AUTH_KEY","SECURE_AUTH_KEY","LOGGED_IN_KEY","NONCE_KEY","AUTH_SALT","SECURE_AUTH_SALT","LOGGED_IN_SALT","NONCE_SALT","WP_DEBUG","WP_HOME","WP_SITEURL","WP_ENVIRONMENT_TYPE");
          if(!in_array($name,$allowed,true)) return array("error"=>"disallowed");
          $j=$skip_ws($j+1);
          if($text($tokens[$j]??null)!==",") return array("error"=>"ambiguous");
          $j=$skip_ws($j+1);
          if(!is_array($tokens[$j]??null)||$tokens[$j][0]!==T_CONSTANT_ENCAPSED_STRING) return array("error"=>"ambiguous");
          $decValue=dzn_php_string($tokens[$j][1]);
          if(!isset($decValue["ok"])) return array("error"=>"ambiguous");
          $value=$decValue["value"];
          $j=$skip_ws($j+1);
          if($text($tokens[$j]??null)!==")") return array("error"=>"ambiguous");
          $j=$skip_ws($j+1);
          if($text($tokens[$j]??null)!==";") return array("error"=>"ambiguous");
          if(isset($defines[$name])) return array("error"=>"ambiguous");
          $defines[$name]=$value; $i=$j+1; continue;
        }
        if(is_array($tok)&&$tok[0]===T_REQUIRE_ONCE){
          $j=$skip_ws($i+1); $paren=false;
          if($text($tokens[$j]??null)==="("){$paren=true;$j=$skip_ws($j+1);}
          if(!is_array($tokens[$j]??null)||$tokens[$j][0]!==T_STRING||$tokens[$j][1]!=="ABSPATH") return array("error"=>"ambiguous");
          $j=$skip_ws($j+1);
          if($text($tokens[$j]??null)!==".") return array("error"=>"ambiguous");
          $j=$skip_ws($j+1);
          if(!is_array($tokens[$j]??null)||$tokens[$j][0]!==T_CONSTANT_ENCAPSED_STRING) return array("error"=>"ambiguous");
          $decTarget=dzn_php_string($tokens[$j][1]);
          if(!isset($decTarget["ok"])) return array("error"=>"ambiguous");
          $target=$decTarget["value"];
          if($target!=="wp-settings.php"&&$target!=="/wp-settings.php") return array("error"=>"ambiguous");
          $j=$skip_ws($j+1);
          if($paren){
            if($text($tokens[$j]??null)!==")") return array("error"=>"ambiguous");
            $j=$skip_ws($j+1);
          }
          if($text($tokens[$j]??null)!==";") return array("error"=>"ambiguous");
          $i=$j+1; continue;
        }
        if(is_array($tok)&&$tok[0]===T_VARIABLE){
          if($tok[1]!=="\$table_prefix") return array("error"=>"ambiguous");
          $j=$skip_ws($i+1);
          if($text($tokens[$j]??null)!=="=") return array("error"=>"ambiguous");
          $j=$skip_ws($j+1);
          if(!is_array($tokens[$j]??null)||$tokens[$j][0]!==T_CONSTANT_ENCAPSED_STRING) return array("error"=>"ambiguous");
          $j=$skip_ws($j+1);
          if($text($tokens[$j]??null)!==";") return array("error"=>"ambiguous");
          $i=$j+1; continue;
        }
        return array("error"=>"ambiguous");
      }
      if(!$saw_open) return array("error"=>"ambiguous");
      foreach(array("DB_NAME","DB_USER","DB_PASSWORD","DB_HOST") as $key){
        if(!isset($defines[$key])||$defines[$key]==="") return array("error"=>"missing");
      }
      return array("ok"=>true,"defines"=>$defines);
    }
    function dzn_local_db_host($host) {
      $h=trim($host);
      if($h==="") return false;
      if(strcasecmp($h,"localhost")===0) return true;
      if(preg_match("/^localhost:\/[A-Za-z0-9._\-\/]+$/i",$h)===1) return true;
      if(preg_match("/^(?:127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$/i",$h)===1) return true;
      return false;
    }
    $live=dzn_parse_config($argv[1]); $over=dzn_parse_config($argv[2]);
    if(isset($live["error"])){echo "LIVE_".strtoupper($live["error"]); exit(1);}
    if(isset($over["error"])){echo "OVERRIDE_".strtoupper($over["error"]); exit(1);}
    foreach(array("DB_NAME","DB_USER","DB_PASSWORD","DB_HOST") as $key){
      if($live["defines"][$key]!==$over["defines"][$key]){echo "MISMATCH"; exit(1);}
    }
    if(!dzn_local_db_host($live["defines"]["DB_HOST"])){echo "NONLOCAL_LIVE"; exit(1);}
    if(!dzn_local_db_host($over["defines"]["DB_HOST"])){echo "NONLOCAL_OVERRIDE"; exit(1);}
    echo "OK"; exit(0);
  ' "$live" "$override" 2>/dev/null || true
}

# Print one tab-separated manifest record. Exit 2 with a short reason on any
# structural problem so the shell can fail closed without printing PII.
read_manifest(){
  php -r '
    $file = (string) ($argv[1] ?? "");
    $raw = is_file($file) ? (string) file_get_contents($file) : "";
    $m = "" === $raw ? null : json_decode($raw, true);
    if (!is_array($m)) { fwrite(STDERR, "manifest_unreadable\n"); exit(2); }
    foreach (["format","point","created_utc","build_id","schema_version"] as $key) {
        if (!isset($m[$key]) || !is_scalar($m[$key])) { fwrite(STDERR, "manifest_missing_$key\n"); exit(2); }
    }
    foreach (["database","files"] as $group) {
        if (!isset($m[$group]) || !is_array($m[$group])) { fwrite(STDERR, "manifest_missing_$group\n"); exit(2); }
        foreach (["file","sha256","bytes"] as $key) {
            if (!isset($m[$group][$key]) || !is_scalar($m[$group][$key])) { fwrite(STDERR, "manifest_missing_{$group}_$key\n"); exit(2); }
        }
    }
    printf("%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n",
        $m["format"], $m["point"], $m["created_utc"], $m["build_id"], $m["schema_version"],
        $m["database"]["file"], $m["database"]["sha256"], $m["database"]["bytes"],
        $m["files"]["file"], $m["files"]["sha256"], $m["files"]["bytes"]);
  ' "$1"
}

read_database_manifest(){
  php -r '
    $file = (string) ($argv[1] ?? "");
    $raw = is_file($file) ? (string) file_get_contents($file) : "";
    $m = "" === $raw ? null : json_decode($raw, true);
    if (!is_array($m)) { fwrite(STDERR, "manifest_unreadable\n"); exit(2); }
    foreach (["format","point","point_kind","created_utc","build_id","schema_version"] as $key) {
        if (!isset($m[$key]) || !is_scalar($m[$key])) { fwrite(STDERR, "manifest_missing_$key\n"); exit(2); }
    }
    if (!isset($m["database"]) || !is_array($m["database"])) { fwrite(STDERR, "manifest_missing_database\n"); exit(2); }
    if ((string) $m["point_kind"] !== "database") { fwrite(STDERR, "manifest_kind_mismatch\n"); exit(2); }
    foreach (["file","sha256","bytes"] as $key) {
        if (!isset($m["database"][$key]) || !is_scalar($m["database"][$key])) { fwrite(STDERR, "manifest_missing_database_$key\n"); exit(2); }
    }
    printf("%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n",
        $m["format"], $m["point"], $m["created_utc"], $m["build_id"], $m["schema_version"],
        $m["database"]["file"], $m["database"]["sha256"], $m["database"]["bytes"]);
  ' "$1"
}

require_sha(){
  local file="$1" expected="$2" actual
  actual="$(sha256_of "$file")" || fail 'no SHA-256 tool is available'
  [[ "$actual" == "$expected" ]] || fail "SHA-256 mismatch for $(basename "$file")"
}

verify_sidecar(){
  local dir="$1" name="$2" expected="$3"
  local sidecar="$dir/$name.sha256" recorded='' sidecar_sha=''
  [[ -s "$sidecar" ]] || fail "checksum sidecar is missing: $name.sha256"
  read -r sidecar_sha recorded _ < "$sidecar" || true
  [[ "$recorded" == "$name" ]] || fail "checksum sidecar does not name $name"
  [[ "$sidecar_sha" == "$expected" ]] || fail "checksum sidecar disagrees with the manifest for $name"
}

http_code(){
  local url="$1" code
  code="$(curl -q -sS --max-time 25 --noproxy '*' --proto '=http,https' -o /dev/null -w '%{http_code}' \
    -A 'Mozilla/5.0 (compatible; DznRollbackSmoke/1.0)' \
    -H 'Accept: text/html,application/xhtml+xml' \
    -H 'Cache-Control: no-cache' \
    "$url" 2>/dev/null || true)"
  printf '%s' "$code"
}

smoke_expect_200(){
  local label="$1" url="$2" attempt=1 code=''
  while (( attempt <= 3 )); do
    code="$(http_code "$url")"
    if [[ "$code" == '200' ]]; then
      printf 'SMOKE ok  %s 200\n' "$label"
      return 0
    fi
    attempt=$((attempt + 1))
    if (( attempt <= 3 )); then sleep 2; fi
  done
  printf 'SMOKE fail %s got %s for %s\n' "$label" "${code:-none}" "$url" >&2
  return 1
}

dzn_prune_files(){
  local dir="$1" keep="$2"
  local tmp name n=0
  [[ -d "$dir" ]] || return 0
  [[ "$keep" =~ ^[0-9]+$ ]] || return 1
  tmp="$(mktemp -d)" || return 1
  : > "$tmp/all"
  if ! ( cd "$dir" && ls -1 ) > "$tmp/list"; then rm -rf "$tmp"; return 1; fi
  while IFS= read -r name; do
    [[ -f "$dir/$name" ]] || continue
    [[ "$name" =~ ^[0-9]{8}T[0-9]{6}Z(-[0-9]+)?\.sql\.gz$ ]] || continue
    printf '%s\n' "$name" >> "$tmp/all"
  done < "$tmp/list"
  LC_ALL=C sort -r -o "$tmp/all" "$tmp/all"
  while IFS= read -r name; do
    [[ -n "$name" ]] || continue
    n=$((n + 1))
    if (( n <= keep )); then continue; fi
    rm -f -- "$dir/$name" "$dir/$name.sha256"
  done < "$tmp/all"
  rm -rf "$tmp"
}

# Read the WordPress database connection from wp-config. The password stays in
# a shell variable and is passed to client processes only through MYSQL_PWD,
# never argv or logs. Identical parameter handling to backup-point.sh and the
# deploy preflight so every host path selects the same host/port/socket.
load_database_connection(){
  local db_host rest
  DZN_DB_NAME=''; DZN_DB_USER=''; DZN_DB_PASS=''; DZN_DB_HOST=''; DZN_DB_PORT=''; DZN_DB_SOCKET=''; DZN_DB_PROTOCOL=''
  DZN_DB_NAME="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes config get DB_NAME)" || return 1
  DZN_DB_USER="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes config get DB_USER)" || return 1
  DZN_DB_PASS="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes config get DB_PASSWORD)" || return 1
  DZN_DB_HOST="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes config get DB_HOST)" || return 1
  [[ -n "$DZN_DB_NAME" && -n "$DZN_DB_USER" ]] || return 1
  db_host="$DZN_DB_HOST"; rest=''
  case "$db_host" in
    localhost)
      DZN_DB_HOST='localhost'; DZN_DB_PROTOCOL='SOCKET' ;;
    localhost:/*)
      DZN_DB_HOST=''; DZN_DB_SOCKET="${db_host#localhost:}"; DZN_DB_PROTOCOL='SOCKET' ;;
    localhost:*)
      rest="${db_host#localhost:}"
      if [[ ! "$rest" =~ ^[0-9]+$ ]]; then return 1; fi
      DZN_DB_HOST='localhost'; DZN_DB_PORT="$rest"; DZN_DB_PROTOCOL='TCP' ;;
    127.0.0.1)
      DZN_DB_HOST='127.0.0.1'; DZN_DB_PROTOCOL='TCP' ;;
    127.0.0.1:*)
      rest="${db_host#127.0.0.1:}"
      if [[ ! "$rest" =~ ^[0-9]+$ ]]; then return 1; fi
      DZN_DB_HOST='127.0.0.1'; DZN_DB_PORT="$rest"; DZN_DB_PROTOCOL='TCP' ;;
    \[::1\])
      DZN_DB_HOST='::1'; DZN_DB_PROTOCOL='TCP' ;;
    \[::1\]:*)
      rest="${db_host#\[::1\]:}"
      if [[ ! "$rest" =~ ^[0-9]+$ ]]; then return 1; fi
      DZN_DB_HOST='::1'; DZN_DB_PORT="$rest"; DZN_DB_PROTOCOL='TCP' ;;
    /*)
      return 1 ;;
    *:*)
      DZN_DB_HOST="${db_host%%:*}"; rest="${db_host#*:}"
      if [[ "$rest" =~ ^[0-9]+$ ]]; then DZN_DB_PORT="$rest"; DZN_DB_PROTOCOL='TCP'; else return 1; fi ;;
    *)
      DZN_DB_HOST="$db_host"; DZN_DB_PROTOCOL='TCP' ;;
  esac
  if [[ -z "$DZN_DB_SOCKET" && "$DZN_DB_HOST" == 'localhost' ]]; then
    DZN_DB_SOCKET="$(php -r 'echo ini_get("mysqli.default_socket");' 2>/dev/null || true)"
  fi
  if [[ "$DZN_DB_PROTOCOL" == 'SOCKET' && -z "$DZN_DB_SOCKET" ]]; then return 1; fi
  return 0
}

# Direct dump fallback when WP-CLI's db export is unavailable (for example a
# hardened PHP CLI with proc_open disabled). Returns non-zero without leaving a
# partial file so the caller can fail closed before maintenance opens.
direct_database_export(){
  local target="$1" dump='' args=()
  if command -v mariadb-dump >/dev/null 2>&1; then dump='mariadb-dump'
  elif command -v mysqldump >/dev/null 2>&1; then dump='mysqldump'
  fi
  [[ -n "$dump" ]] || return 1
  load_database_connection || return 1
  [[ -n "$DZN_DB_PROTOCOL" ]] || return 1
  args=(--no-defaults --protocol="$DZN_DB_PROTOCOL" --add-drop-table --single-transaction --quick --default-character-set=utf8mb4)
  if [[ -n "$DZN_DB_HOST" && "$DZN_DB_HOST" != 'localhost' ]]; then args+=(--host="$DZN_DB_HOST"); fi
  if [[ -n "$DZN_DB_PORT" ]]; then args+=(--port="$DZN_DB_PORT"); fi
  if [[ -n "$DZN_DB_SOCKET" ]]; then args+=(--socket="$DZN_DB_SOCKET"); fi
  local rc=0
  MYSQL_PWD="$DZN_DB_PASS" "$dump" "${args[@]}" --user="$DZN_DB_USER" "$DZN_DB_NAME" > "$target" 2>/dev/null || rc=$?
  DZN_DB_PASS=''
  if (( rc != 0 )) || [[ ! -s "$target" ]]; then
    rm -f "$target"
    return 1
  fi
  return 0
}

# Direct import fallback for the same WP-CLI client limitation. The dump was
# produced with --add-drop-table, so re-applying the complete verified dump is
# safe even if WP-CLI failed before changing any table.
direct_database_import(){
  local archive="$1" client='' args=()
  if command -v mariadb >/dev/null 2>&1; then client='mariadb'
  elif command -v mysql >/dev/null 2>&1; then client='mysql'
  fi
  [[ -n "$client" ]] || return 1
  load_database_connection || return 1
  [[ -n "$DZN_DB_PROTOCOL" ]] || return 1
  args=(--no-defaults --protocol="$DZN_DB_PROTOCOL" --default-character-set=utf8mb4)
  if [[ -n "$DZN_DB_HOST" && "$DZN_DB_HOST" != 'localhost' ]]; then args+=(--host="$DZN_DB_HOST"); fi
  if [[ -n "$DZN_DB_PORT" ]]; then args+=(--port="$DZN_DB_PORT"); fi
  if [[ -n "$DZN_DB_SOCKET" ]]; then args+=(--socket="$DZN_DB_SOCKET"); fi
  if ! restore_maintenance_barrier_exact "$DZN_ROOT"; then
    fail 'restore maintenance barrier is missing or was replaced during direct fallback connection discovery; direct import client was not started; database state may be partial and requires operator verification'
  fi
  local rc=0
  gzip -dc "$archive" | MYSQL_PWD="$DZN_DB_PASS" "$client" "${args[@]}" --user="$DZN_DB_USER" "$DZN_DB_NAME" >/dev/null 2>&1 || rc=$?
  DZN_DB_PASS=''
  [[ "$rc" == '0' ]]
}

# Classify database-only schema compatibility: 0 exact match, 10 deployed schema
# unreadable, 11 point older than deployed, 12 point newer than deployed.
# Database-only restore keeps live code, so callers must refuse every non-zero
# result regardless of --force; schema compatibility is never force-overridable.
database_only_schema_gate(){
  local point_schema="$1" deployed_schema="$2"
  [[ "$deployed_schema" =~ ^[0-9]+$ ]] || return 10
  [[ "$point_schema" =~ ^[0-9]+$ ]] || return 10
  if (( 10#$point_schema < 10#$deployed_schema )); then return 11; fi
  if (( 10#$point_schema > 10#$deployed_schema )); then return 12; fi
  return 0
}

# Refuse any database-only schema incompatibility with the exact operator message.
database_only_require_schema(){
  local point_schema="$1" deployed_schema="$2" point="$3" point_build="$4" rc=0
  database_only_schema_gate "$point_schema" "$deployed_schema" || rc=$?
  case "$rc" in
    0) return 0 ;;
    10) fail "refusing: database-only restore cannot proceed because the deployed Platform schema constant is unreadable, so schema compatibility with point $point (schema $point_schema, build $point_build) cannot be proven. --force does not override schema compatibility. Restore the matching application files/build with the full rollback point instead." ;;
    11) fail "refusing: database-only restore cannot reopen deployed code schema $deployed_schema against OLDER rollback point schema $point_schema (point $point, build $point_build). --force does not override database-only schema compatibility; run a full rollback-point restore with the matching build, or a separate guarded operator recovery." ;;
    12) fail "refusing: database-only restore cannot reopen deployed code schema $deployed_schema against NEWER rollback point schema $point_schema (point $point, build $point_build). --force does not override database-only schema compatibility; deploy the matching build and restore the full rollback point, or perform a separate guarded operator recovery." ;;
    *) fail "refusing: database-only schema compatibility check failed unexpectedly (rc=$rc); nothing was restored." ;;
  esac
}

restore_database(){
  local archive="$1"
  if ! restore_maintenance_barrier_exact "$DZN_ROOT"; then
    fail 'restore maintenance barrier is missing or was replaced before the primary database import; no import client was started'
  fi
  if gzip -dc "$archive" | wp --path="$DZN_ROOT" --skip-plugins --skip-themes db import - >/dev/null 2>&1; then
    if ! restore_maintenance_barrier_exact "$DZN_ROOT"; then
      fail 'restore maintenance barrier was removed or replaced during the WP-CLI database import; restore stopped and recovery is restoring maintenance mode; database state may be partial'
    fi
    return 0
  fi
  warn 'WP-CLI db import failed; checking the maintenance barrier before the direct database import fallback'
  if ! restore_maintenance_barrier_exact "$DZN_ROOT"; then
    fail 'restore maintenance barrier is missing or was replaced after the WP-CLI import attempt; direct fallback import was not started; database state may be partial and requires operator verification'
  fi
  if direct_database_import "$archive"; then
    if ! restore_maintenance_barrier_exact "$DZN_ROOT"; then
      fail 'restore maintenance barrier was removed or replaced during the direct database import; restore stopped and recovery is restoring maintenance mode; database state may be partial'
    fi
    printf 'DB_IMPORT=direct-fallback\n'
    return 0
  fi
  return 1
}

take_pre_restore_export(){
  local dir="$DZN_BACKUP_ROOT/pre-restore" name="$DZN_STAMP"
  local target raw sha bytes
  mkdir -p "$dir" 2>/dev/null || fail 'could not create the pre-restore export directory'
  chmod 700 "$dir" 2>/dev/null || true
  if [[ -e "$dir/$name.sql.gz" ]]; then name="$DZN_STAMP-$$"; fi
  target="$dir/$name.sql.gz"
  [[ ! -e "$target" ]] || fail 'refusing to overwrite an existing pre-restore export'
  raw="$dir/$name.sql"
  if wp --path="$DZN_ROOT" --skip-plugins --skip-themes db export "$raw" --add-drop-table >/dev/null 2>&1 && [[ -s "$raw" ]]; then
    :
  else
    rm -f "$raw"
    if ! direct_database_export "$raw"; then
      rm -f "$raw"
      fail 'pre-restore database export failed (WP-CLI db export unavailable and direct dump fallback failed or missing); nothing was restored'
    fi
    printf 'DB_EXPORT=direct-fallback\n'
  fi
  [[ -s "$raw" ]] || fail 'pre-restore database export is empty; nothing was restored'
  gzip -9 "$raw" || fail 'pre-restore database export could not be compressed'
  rm -f "$raw"
  gzip -t "$target" || fail 'pre-restore database export failed gzip integrity; nothing was restored'
  sha="$(sha256_of "$target")" || fail 'no SHA-256 tool is available'
  bytes="$(file_bytes "$target")"
  (( bytes >= 1024 )) || fail "pre-restore database export is implausibly small ($bytes bytes); nothing was restored"
  chmod 600 "$target"
  printf '%s  %s\n' "$sha" "$name.sql.gz" > "$target.sha256"
  chmod 600 "$target.sha256"
  dzn_prune_files "$dir" "$DZN_RESTORE_KEEP" || warn 'pre-restore export retention failed'
  printf 'PRE_RESTORE_EXPORT=%s sha256=%s bytes=%s\n' "$target" "$sha" "$bytes"
}

validate_config_override(){
  local file="$1" resolved prod_root
  if [[ "$file" != /* ]]; then
    printf 'FAIL  %s\n' '--config-override must be an absolute path' >&2
    return 1
  fi
  if [[ ! -f "$file" || ! -r "$file" || -L "$file" ]]; then
    printf 'FAIL  %s\n' 'isolated config override is missing or unreadable' >&2
    return 1
  fi
  resolved="$(php -r 'echo realpath($argv[1]) ?: "";' "$file" 2>/dev/null || true)"
  if [[ -z "$resolved" ]]; then
    printf 'FAIL  %s\n' 'isolated config override is missing or unreadable' >&2
    return 1
  fi
  prod_root="$(dzn_canonical "$HOME/$ROOT_REL")"
  if [[ "$resolved" == "$prod_root" || "$resolved" == "$prod_root"/* ]]; then
    printf 'FAIL  %s\n' 'refusing: --config-override may not read from the canonical production tree' >&2
    return 1
  fi
  if ! php -l "$file" >/dev/null 2>&1; then
    printf 'FAIL  %s\n' 'isolated config override is not valid PHP' >&2
    return 1
  fi
  return 0
}

# A drill override may only be used when the live alt-root wp-config.php and the
# override both use the same narrow literal-define form and the same local database
# destination. Otherwise pre-swap maintenance/export/import could touch a remote or
# production database, or comments/alternate routing could silently change target.
validate_config_override_database(){
  local override="$1" live_config="$DZN_ROOT/wp-config.php" result=''
  result="$(config_override_check "$live_config" "$override")"
  case "$result" in
    OK)
      return 0 ;;
    MISMATCH)
      printf 'FAIL  %s\n' 'isolated config override database target does not match the live root wp-config.php; refusing to enable maintenance, export or restore the database' >&2
      return 1 ;;
    NONLOCAL_LIVE|NONLOCAL_OVERRIDE)
      printf 'FAIL  %s\n' 'isolated drill database host must use a local transport (localhost, 127.0.0.1, ::1, or a Unix socket); remote database targets are refused for drills' >&2
      return 1 ;;
    *)
      printf 'FAIL  %s\n' 'isolated config override and live wp-config.php must both use a narrow literal define form defining DB_NAME, DB_USER, DB_PASSWORD and DB_HOST; ambiguous, commented-only, duplicate or unsupported configuration is refused for drill safety' >&2
      return 1 ;;
  esac
}

stage_files(){
  local archive="$1" config_override="${2:-}" base parent stage prev stage_config_sha=''
  base="$(basename "$DZN_ROOT")"
  parent="$(dirname "$DZN_ROOT")"
  stage="$parent/.dzn-restore-$DZN_STAMP"
  prev="$DZN_ROOT.dzn-pre-restore-$DZN_STAMP"
  [[ ! -e "$stage" ]] || fail "refusing: restore staging path already exists: $stage"
  [[ ! -e "$prev" ]] || fail "refusing: previous-tree path already exists: $prev"
  mkdir -m 700 "$stage" || fail 'could not create the restore staging directory'
  DZN_STAGE_DIR="$stage"
  if [[ -n "$config_override" ]]; then
    if ! tar --exclude="$base/wp-config.php" -C "$stage" -xzf "$archive"; then
      fail 'application-file extraction failed; the live tree is untouched'
    fi
  elif ! tar -C "$stage" -xzf "$archive"; then
    fail 'application-file extraction failed; the live tree is untouched'
  fi
  if [[ ! -f "$stage/$base/wp-load.php" || ( -z "$config_override" && ! -f "$stage/$base/wp-config.php" ) ]]; then
    fail "application-file archive does not contain a complete $base tree"
  fi
  if [[ -n "$config_override" ]]; then
    if [[ ! -f "$config_override" || -L "$config_override" ]]; then
      fail 'isolated config override is not a regular file when staging the restored tree'
    fi
    stage_config_sha="$(sha256_of "$config_override")"
    if [[ -z "${DZN_VALIDATED_OVERRIDE_SHA:-}" || "$stage_config_sha" != "$DZN_VALIDATED_OVERRIDE_SHA" ]]; then
      fail 'isolated config override bytes changed after validation; refusing to stage or import'
    fi
    if ! validate_config_override "$config_override" >/dev/null 2>&1; then
      fail 'isolated config override could not be revalidated; the live tree is untouched'
    fi
    if ! validate_config_override_database "$config_override" >/dev/null 2>&1; then
      fail 'isolated config override database target changed or no longer matches the live root wp-config.php; the live tree is untouched'
    fi
    if ! rm -f -- "$stage/$base/wp-config.php" || ! cp -- "$config_override" "$stage/$base/wp-config.php" || ! chmod 600 "$stage/$base/wp-config.php" || ! php -l "$stage/$base/wp-config.php" >/dev/null 2>&1; then
      fail 'isolated config override could not be staged; the live tree is untouched'
    fi
    if [[ "$(sha256_of "$stage/$base/wp-config.php")" != "$DZN_VALIDATED_OVERRIDE_SHA" ]]; then
      fail 'staged isolated config override bytes do not match the validated revision; refusing to continue'
    fi
    printf 'CONFIG_OVERRIDE=staged file=%s\n' "$(basename "$config_override")"
  fi
  # Activate and verify maintenance in the staged tree before any DB mutation or swap.
  if ! activate_maintenance_verified "$stage/$base"; then
    fail 'could not enable and verify maintenance mode in the restored staging tree; the live tree and database are untouched'
  fi
  DZN_STAGE_TREE="$stage/$base"
  printf 'FILES=staged tree=%s\n' "$DZN_STAGE_TREE"
}

swap_files(){
  local base prev stage
  base="$(basename "$DZN_ROOT")"
  prev="$DZN_ROOT.dzn-pre-restore-$DZN_STAMP"
  stage="$(dirname "$DZN_ROOT")/.dzn-restore-$DZN_STAMP"
  [[ -n "${DZN_STAGE_TREE:-}" && -d "$DZN_STAGE_TREE" ]] || fail 'staged restored tree is unavailable for the file swap'
  [[ ! -e "$prev" ]] || fail "refusing: previous-tree path already exists: $prev"
  activate_maintenance_verified "$DZN_STAGE_TREE" || fail 'could not refresh and verify maintenance mode in the staged tree before the swap'
  DZN_LIVE_TREE_MOVED=1
  if ! mv "$DZN_ROOT" "$prev"; then
    DZN_LIVE_TREE_MOVED=0
    fail 'could not move the live tree aside'
  fi
  if [[ -n "${DZN_ORIGINAL_LIVE_CONFIG:-}" && -f "$DZN_ORIGINAL_LIVE_CONFIG" ]]; then
    if ! install_config_atomic "$DZN_ORIGINAL_LIVE_CONFIG" "$prev/wp-config.php" "$(sha256_of "$DZN_ORIGINAL_LIVE_CONFIG")"; then
      fail 'could not preserve the previous tree configuration beside the restored tree'
    fi
  fi
  if ! mv "$DZN_STAGE_TREE" "$DZN_ROOT"; then
    fail 'could not move the restored tree into place; the previous tree is preserved'
  fi
  DZN_TREE_SWAPPED=1
  DZN_LIVE_TREE_MOVED=0
  rmdir "$stage" 2>/dev/null || true
  DZN_STAGE_DIR=''
  DZN_STAGE_TREE=''
  chmod 755 "$DZN_ROOT" 2>/dev/null || true
  printf 'FILES=restored previous=%s\n' "$prev"
}

main(){
  local point_name='latest' force=0 dry_run=0 allow_alt=0 confirm='' config_override='' database_only=0 point_root=''
  local point_dir='' manifest_line='' file='' name='' static_rel='' base='' prod_root='' archive_listing='' archive_layout_ok=0
  local m_format m_point m_created m_build m_schema m_dbfile m_dbsha m_dbbytes m_filesfile m_filessha m_filesbytes
  local deployed_schema deployed_build build_sha env_type live_build restored_schema db_bytes files_bytes plugin_file='' live_theme_ok=0
  local archive_plugin='' archived_build='' archived_schema='' member='' member_types='' stage_path='' prev_path=''
  local live_config_mode='' stable_override='' live_config_backup='' lock_dir=''

  while (( $# )); do
    case "$1" in
      --point|-point)
        [[ $# -ge 2 ]] || usage
        point_name="$2"; shift 2 ;;
      --database-only) database_only=1; shift ;;
      --force) force=1; shift ;;
      --dry-run) dry_run=1; shift ;;
      --allow-alt-root) allow_alt=1; shift ;;
      --config-override)
        [[ $# -ge 2 ]] || usage
        config_override="$2"; shift 2 ;;
      --confirm)
        [[ $# -ge 2 ]] || usage
        confirm="$2"; shift 2 ;;
      -h|--help) usage ;;
      *) usage ;;
    esac
  done
  [[ "$confirm" == "$CONFIRM_VALUE" ]] || fail "refusing: restore requires the exact token --confirm $CONFIRM_VALUE"

  command -v wp >/dev/null 2>&1 || fail 'WP-CLI is required on the production host'
  command -v gzip >/dev/null 2>&1 || fail 'gzip is required'
  command -v tar >/dev/null 2>&1 || fail 'tar is required'
  command -v curl >/dev/null 2>&1 || fail 'curl is required for the read-only smoke'
  command -v php >/dev/null 2>&1 || fail 'php is required to read the rollback-point manifest'
  [[ -d "$DZN_ROOT" ]] || fail 'expected WordPress root is unavailable'
  DZN_ROOT="$(cd "$DZN_ROOT" && pwd -P)"
  [[ -f "$DZN_ROOT/wp-load.php" && -f "$DZN_ROOT/wp-config.php" && ! -L "$DZN_ROOT/wp-config.php" ]] || fail 'expected WordPress root is unavailable or wp-config.php is a symlink'
  [[ "$(php -r 'echo realpath($argv[1]) ?: "";' "$DZN_ROOT/wp-config.php" 2>/dev/null || true)" == "$DZN_ROOT/wp-config.php" ]] || fail 'expected WordPress root wp-config.php is not a regular file inside the root'
  base="$(basename "$DZN_ROOT")"
  prod_root="$(dzn_canonical "$HOME/$ROOT_REL")"
  if [[ "$DZN_ROOT" != "$prod_root" ]]; then
    (( allow_alt )) || fail "refusing: $DZN_ROOT is not the canonical production root; pass --allow-alt-root for a drill copy"
    warn "restoring a non-canonical root: $DZN_ROOT"
    [[ -n "$config_override" ]] || fail 'refusing: a non-canonical drill requires --config-override pointing at the isolated wp-config.php'
    [[ -n "${DZN_RESTORE_SMOKE_URL:-}" ]] || fail 'refusing: a non-canonical drill requires an explicit DZN_RESTORE_SMOKE_URL (for example http://127.0.0.1:8080); the production default is not allowed for drills'
    [[ "$(validate_drill_smoke_url "$DZN_SMOKE_URL" || true)" == 'OK' ]] || fail 'refusing: non-canonical drill DZN_RESTORE_SMOKE_URL must be an http(s) loopback URL (127.0.0.1, localhost or ::1) without credentials, query, fragment or a non-root path'
  fi
  if [[ -n "$config_override" ]]; then
    (( allow_alt )) || fail 'refusing: --config-override requires --allow-alt-root (isolated drill only)'
    validate_config_override "$config_override" || exit 1
    [[ "$DZN_ROOT" != "$prod_root" ]] || fail 'refusing: --config-override may not replace the canonical production wp-config.php'
    validate_config_override_database "$config_override" || exit 1
    DZN_VALIDATED_OVERRIDE_SHA="$(sha256_of "$config_override")" || exit 1
    [[ -n "$DZN_VALIDATED_OVERRIDE_SHA" ]] || fail 'isolated config override hash could not be derived'
  fi
  [[ "$DZN_BACKUP_ROOT" == /* ]] || fail 'DZN_BACKUP_ROOT must be an absolute path'
  if (( database_only == 1 )); then point_root="$DZN_BACKUP_ROOT/db-points"; else point_root="$DZN_BACKUP_ROOT/points"; fi
  [[ -d "$point_root" ]] || fail "no rollback points under $point_root"

  if [[ "$point_name" == 'latest' ]]; then
    point_list="$(mktemp)" || fail 'temporary file is unavailable'
    if ! ( cd "$point_root" && ls -1 | LC_ALL=C sort -r ) > "$point_list"; then
      rm -f "$point_list"
      fail 'rollback point listing failed'
    fi
    while IFS= read -r name; do
      [[ -n "$name" ]] || continue
      [[ -d "$point_root/$name" ]] || continue
      [[ "$name" =~ $POINT_RE ]] || continue
      if (( database_only == 1 )); then
        if [[ -f "$point_root/$name/manifest.json" && -f "$point_root/$name/$DB_FILE" && -f "$point_root/$name/$DB_FILE.sha256" ]]; then
          point_dir="$point_root/$name"
          break
        fi
      else
        if [[ -f "$point_root/$name/manifest.json" && -f "$point_root/$name/$DB_FILE" && -f "$point_root/$name/$FILES_FILE" ]]; then
          point_dir="$point_root/$name"
          break
        fi
      fi
    done < "$point_list"
    rm -f "$point_list"
    [[ -n "$point_dir" ]] || fail 'no complete rollback point is available'
    point_name="$(basename "$point_dir")"
  else
    [[ "$point_name" =~ $POINT_RE ]] || fail "refusing: '$point_name' is not a UTC rollback-point name"
    point_dir="$point_root/$point_name"
    [[ -d "$point_dir" ]] || fail "rollback point is missing: $point_name"
  fi

  [[ -s "$point_dir/manifest.json" ]] || fail "rollback point manifest is missing: $point_name"
  build_sha=''
  if (( database_only == 1 )); then
    manifest_line="$(read_database_manifest "$point_dir/manifest.json")" \
      || fail "database rollback point manifest is unreadable or incomplete: $point_name"
    IFS=$'\t' read -r m_format m_point m_created m_build m_schema m_dbfile m_dbsha m_dbbytes <<< "$manifest_line"
    [[ "$m_format" == '2' ]] || fail "unsupported database rollback-point manifest format: $m_format"
    [[ "$m_point" == "$point_name" ]] || fail "manifest point '$m_point' does not match directory '$point_name'"
    [[ "$m_build" =~ $BUILD_RE ]] || fail "manifest build identity '$m_build' is not main-<12 hex>"
    [[ "$m_schema" =~ $SCHEMA_RE ]] || fail "manifest schema version '$m_schema' is not numeric"
    [[ "$m_dbfile" == "$DB_FILE" ]] || fail 'manifest database archive name is not the expected rollback-point file'
    [[ "$m_dbsha" =~ $SHA_RE ]] || fail 'manifest database checksum is malformed'
    [[ "$m_dbbytes" =~ ^[0-9]+$ ]] || fail 'manifest database archive size is malformed'
    build_sha="${m_build#main-}"
    [[ -s "$point_dir/$DB_FILE" ]] || fail "rollback point database archive is missing: $DB_FILE"
    verify_sidecar "$point_dir" "$DB_FILE" "$m_dbsha"
    require_sha "$point_dir/$DB_FILE" "$m_dbsha"
    db_bytes="$(file_bytes "$point_dir/$DB_FILE")"
    [[ "$db_bytes" == "$m_dbbytes" ]] || fail 'database archive size does not match the manifest'
    gzip -t "$point_dir/$DB_FILE" || fail 'database archive failed gzip integrity'
    if ! gzip -dc "$point_dir/$DB_FILE" | grep -c 'CREATE TABLE' >/dev/null; then
      fail 'database archive contains no CREATE TABLE statement'
    fi
    printf 'VERIFY=ok mode=database-only point=%s created=%s build=%s schema=%s db_bytes=%s\n' \
      "$point_name" "$m_created" "$m_build" "$m_schema" "$db_bytes"
  else
      manifest_line="$(read_manifest "$point_dir/manifest.json")" \
      || fail "rollback point manifest is unreadable or incomplete: $point_name"
    IFS=$'\t' read -r m_format m_point m_created m_build m_schema m_dbfile m_dbsha m_dbbytes m_filesfile m_filessha m_filesbytes <<< "$manifest_line"
    [[ "$m_format" == '1' ]] || fail "unsupported rollback-point manifest format: $m_format"
    [[ "$m_point" == "$point_name" ]] || fail "manifest point '$m_point' does not match directory '$point_name'"
    [[ "$m_build" =~ $BUILD_RE ]] || fail "manifest build identity '$m_build' is not main-<12 hex>"
    [[ "$m_schema" =~ $SCHEMA_RE ]] || fail "manifest schema version '$m_schema' is not numeric"
    [[ "$m_dbfile" == "$DB_FILE" && "$m_filesfile" == "$FILES_FILE" ]] || fail 'manifest archive names are not the expected rollback-point files'
    [[ "$m_dbsha" =~ $SHA_RE && "$m_filessha" =~ $SHA_RE ]] || fail 'manifest checksums are malformed'
    [[ "$m_dbbytes" =~ ^[0-9]+$ && "$m_filesbytes" =~ ^[0-9]+$ ]] || fail 'manifest archive sizes are malformed'
    build_sha="${m_build#main-}"

    for file in "$DB_FILE" "$FILES_FILE"; do
      [[ -s "$point_dir/$file" ]] || fail "rollback point archive is missing: $file"
    done
    verify_sidecar "$point_dir" "$DB_FILE" "$m_dbsha"
    verify_sidecar "$point_dir" "$FILES_FILE" "$m_filessha"
    require_sha "$point_dir/$DB_FILE" "$m_dbsha"
    require_sha "$point_dir/$FILES_FILE" "$m_filessha"
    db_bytes="$(file_bytes "$point_dir/$DB_FILE")"
    files_bytes="$(file_bytes "$point_dir/$FILES_FILE")"
    [[ "$db_bytes" == "$m_dbbytes" ]] || fail 'database archive size does not match the manifest'
    [[ "$files_bytes" == "$m_filesbytes" ]] || fail 'file archive size does not match the manifest'
    gzip -t "$point_dir/$DB_FILE" || fail 'database archive failed gzip integrity'
    gzip -t "$point_dir/$FILES_FILE" || fail 'file archive failed gzip integrity'
    if ! gzip -dc "$point_dir/$DB_FILE" | grep -c 'CREATE TABLE' >/dev/null; then
      fail 'database archive contains no CREATE TABLE statement'
    fi
    archive_listing="$(mktemp)" || fail 'temporary file is unavailable'
    if ! tar -tvzf "$point_dir/$FILES_FILE" > "$archive_listing"; then
      rm -f "$archive_listing"
      fail 'file archive failed tar integrity'
    fi
    for member in "$base/wp-config.php" "$base/wp-load.php" "$base/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"; do
      member_types="$(awk -v member="$member" 'NF { if ($NF == member) print substr($0,1,1) }' "$archive_listing")"
      if [[ -z "$member_types" ]]; then
        rm -f "$archive_listing"
        fail "application-file archive does not contain expected root member $member for root basename $base; check DZN_BACKUP_WP_ROOT"
      fi
      if [[ "$member_types" != '-' ]]; then
        rm -f "$archive_listing"
        fail "application-file archive member $member must be a regular file"
      fi
    done
    archive_layout_ok=0
    for file in $STATIC_PROBE_FALLBACKS; do
      member="$base/wp-content/themes/delnavazan-theme/$file"
      member_types="$(awk -v member="$member" 'NF { if ($NF == member) print substr($0,1,1) }' "$archive_listing")"
      if [[ "$member_types" == '-' ]]; then
        archive_layout_ok=1
        break
      fi
    done
    rm -f "$archive_listing"
    (( archive_layout_ok == 1 )) || fail "application-file archive is missing a regular Delnavazan theme static probe asset for root basename $base"
    archive_plugin="$(mktemp)" || fail 'temporary file is unavailable'
    if ! tar -xOzf "$point_dir/$FILES_FILE" "$base/wp-content/plugins/delnavazan-platform/delnavazan-platform.php" > "$archive_plugin" 2>/dev/null; then
      rm -f "$archive_plugin"
      fail 'application-file archive platform identity file could not be read'
    fi
    archived_build="$(php_string_define "$archive_plugin" DZN_PLATFORM_BUILD_ID || true)"
    archived_schema="$(php_string_define "$archive_plugin" DZN_PLATFORM_SCHEMA_VERSION || true)"
    rm -f "$archive_plugin"
    [[ "$archived_build" == "$m_build" ]] || fail "application-file archive platform build '$archived_build' does not match manifest build '$m_build'; refusing before any restore mutation"
    [[ "$archived_schema" == "$m_schema" ]] || fail "application-file archive platform schema '$archived_schema' does not match manifest schema '$m_schema'; refusing before any restore mutation"
    printf 'VERIFY=ok point=%s created=%s build=%s schema=%s db_bytes=%s files_bytes=%s\n' \
      "$point_name" "$m_created" "$m_build" "$m_schema" "$db_bytes" "$files_bytes"
  fi
  if [[ "$DZN_ROOT" != "$prod_root" ]]; then
    [[ "${WP_ENVIRONMENT_TYPE:-}" == 'production' ]] || fail "refusing: isolated drill requires WP_ENVIRONMENT_TYPE=production in the exported environment (wp_get_environment_type must be production)"
  else
    env_type="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes eval 'echo function_exists("wp_get_environment_type") ? wp_get_environment_type() : "unknown";')"
    [[ "$env_type" == 'production' ]] || fail "refusing: wp_get_environment_type() is '$env_type', not 'production'"
  fi

  plugin_file="$(platform_identity_file "$DZN_ROOT")"
  deployed_schema="$(php_string_define "$plugin_file" DZN_PLATFORM_SCHEMA_VERSION || true)"
  [[ "$deployed_schema" =~ $SCHEMA_RE ]] || deployed_schema=''
  if (( database_only == 1 )); then
    # Database-only restore keeps the live code. Schema compatibility is not a
    # tunable: --force may only accept a build-label mismatch with the same
    # schema, never reopen code against an older/newer or unreadable schema.
    # A schema mismatch needs the full rollback-point restore (which replaces
    # both code and database) or a separate operator recovery.
    database_only_require_schema "$m_schema" "$deployed_schema" "$point_name" "$m_build"
  else
    if [[ -z "$deployed_schema" ]]; then
      (( force )) || fail "refusing: the deployed Platform schema constant is unreadable, so the rollback point cannot be paired with the live code. Point $point_name was taken from build $m_build (schema $m_schema). Redeploy that build, or pass --force to restore the pair anyway."
      warn 'deployed schema constant is unreadable; continuing because --force was given'
    elif (( 10#$m_schema < 10#$deployed_schema )); then
      (( force )) || fail "refusing: rollback point schema $m_schema is OLDER than the deployed code schema $deployed_schema. Point $point_name was taken from build $m_build; redeploy the main commit whose SHA starts with $build_sha first, or pass --force to accept the older database."
    elif (( 10#$m_schema > 10#$deployed_schema )); then
      (( force )) || fail "refusing: rollback point schema $m_schema is NEWER than the deployed code schema $deployed_schema. Restore the matching build $m_build, or pass --force."
    fi
  fi

  if (( database_only == 1 )); then
    deployed_build="$(php_string_define "$plugin_file" DZN_PLATFORM_BUILD_ID || true)"
    if [[ "$deployed_build" != "$m_build" ]]; then
      (( force )) || fail "refusing: live deployed build '$deployed_build' does not match database rollback point build '$m_build'; restore matching application files first, or pass --force."
      warn "live deployed build '$deployed_build' differs from database point build '$m_build'; continuing because --force was given"
    fi
    live_theme_ok=0
    for file in $STATIC_PROBE_FALLBACKS; do
      if [[ -f "$DZN_ROOT/wp-content/themes/delnavazan-theme/$file" && ! -L "$DZN_ROOT/wp-content/themes/delnavazan-theme/$file" ]]; then live_theme_ok=1; break; fi
    done
    (( live_theme_ok == 1 )) || fail 'live tree is missing a regular Delnavazan theme static probe asset; database-only restore cannot run the static probe'
  fi

  local maintenance_active=0
  if maintenance_barrier_ok "$DZN_ROOT"; then
    maintenance_active=1
    printf 'MAINTENANCE=preexisting (preserved until the restore verifies)\n'
  else
    printf 'MAINTENANCE=inactive (will be enabled for the restore)\n'
  fi

  if (( dry_run )); then
    printf 'DRY_RUN=ok point=%s build=%s schema=%s deployed_schema=%s\n' \
      "$point_name" "$m_build" "$m_schema" "${deployed_schema:-unknown}"
    if [[ -n "$config_override" ]]; then
      printf 'DRY_RUN config_override=planned file=%s\n' "$(basename "$config_override")"
    fi
    if (( database_only == 1 )); then
      printf 'DRY_RUN plan: enable maintenance -> pre-restore database export -> import %s -> cache flush -> static probe -> deactivate maintenance -> homepage smoke (application files unchanged)\n' "$DB_FILE"
    else
      printf 'DRY_RUN plan: enable maintenance -> pre-restore database export -> import %s -> replace files from %s -> cache flush -> static probe -> deactivate maintenance -> homepage smoke\n' "$DB_FILE" "$FILES_FILE"
    fi
    return 0
  fi

  DZN_STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
  DZN_LIVE_TREE_MOVED=0
  DZN_TREE_SWAPPED=0
  DZN_DATABASE_RESTORE_STARTED=0
  if [[ "$DZN_ROOT" == "$prod_root" ]]; then
    restore_recovery_marker="$(dirname "$DZN_ROOT")/.dzn-restore-recovery-required"
  else
    drill_digest="$(php -r 'echo hash("sha256", $argv[1]);' "$DZN_ROOT" 2>/dev/null || true)"
    [[ "$drill_digest" =~ ^[0-9a-f]{64}$ ]] || fail 'could not derive target-specific drill restore recovery hold identity'
    restore_recovery_marker="$(dirname "$DZN_ROOT")/.dzn-restore-recovery-required-${drill_digest}"
  fi
  publish_restore_recovery_hold(){
    local tmp=''
    if [[ -e "$restore_recovery_marker" && ! -L "$restore_recovery_marker" && -d "$restore_recovery_marker" ]]; then return 1; fi
    tmp="$(mktemp "$(dirname "$restore_recovery_marker")/.dzn-restore-recovery-hold.XXXXXXXX")" || return 1
    if ! chmod 600 "$tmp" 2>/dev/null; then rm -f -- "$tmp" 2>/dev/null; return 1; fi
    if ! printf 'restore_failed_at=%s point=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "${point_name:-unknown}" > "$tmp" 2>/dev/null; then
      rm -f -- "$tmp" 2>/dev/null; return 1
    fi
    if ! php -r 'if (!@rename($argv[1], $argv[2])) exit(1);' "$tmp" "$restore_recovery_marker" >/dev/null 2>&1; then
      rm -f -- "$tmp" 2>/dev/null; return 1
    fi
    [[ -f "$restore_recovery_marker" && ! -L "$restore_recovery_marker" && -s "$restore_recovery_marker" ]] || return 1
    return 0
  }
  stage_path="$(dirname "$DZN_ROOT")/.dzn-restore-$DZN_STAMP"
  prev_path="$DZN_ROOT.dzn-pre-restore-$DZN_STAMP"
  [[ ! -e "$stage_path" ]] || fail "refusing: restore staging path already exists: $stage_path"
  [[ ! -e "$prev_path" ]] || fail "refusing: previous-tree path already exists: $prev_path"

  on_exit(){
    local rc=$?
    trap - EXIT
    trap '' HUP INT TERM
    local keep_lock=0 tree_recovery_failed=0 prev='' orig_sha=''
    if [[ -n "${DZN_STAGE_DIR:-}" && -d "$DZN_STAGE_DIR" ]]; then
      rm -rf -- "$DZN_STAGE_DIR" 2>/dev/null || true
    fi
    if (( rc != 0 )); then
      if (( DZN_LIVE_TREE_MOVED == 1 )); then
        prev="$DZN_ROOT.dzn-pre-restore-$DZN_STAMP"
        if [[ -e "$prev" && ! -e "$DZN_ROOT" ]]; then
          if mv "$prev" "$DZN_ROOT" && [[ -d "$DZN_ROOT" ]]; then
            printf 'RECOVERED live tree from %s\n' "$prev" >&2
          else
            tree_recovery_failed=1
            keep_lock=1
            printf 'FAIL  previous live tree could not be restored; preserved at %s — operator must inspect immediately\n' "$prev" >&2
          fi
        else
          tree_recovery_failed=1
          keep_lock=1
          printf 'FAIL  live tree state is unknown after the failed swap; inspect %s and %s\n' "$DZN_ROOT" "$prev" >&2
        fi
      fi
      if (( DZN_LIVE_CONFIG_REPLACED == 1 && DZN_TREE_SWAPPED == 0 )) && [[ -n "${DZN_ORIGINAL_LIVE_CONFIG:-}" && -f "$DZN_ORIGINAL_LIVE_CONFIG" ]]; then
        if (( tree_recovery_failed == 0 )) && [[ -d "$DZN_ROOT" ]]; then
          orig_sha="$(sha256_of "$DZN_ORIGINAL_LIVE_CONFIG" 2>/dev/null || true)"
          if [[ -n "$orig_sha" ]] && install_config_atomic "$DZN_ORIGINAL_LIVE_CONFIG" "$DZN_ROOT/wp-config.php" "$orig_sha"; then
            DZN_LIVE_CONFIG_REPLACED=0
          else
            DZN_CONFIG_RECOVERY_FAILED=1
            keep_lock=1
            printf 'FAIL  original live wp-config.php could not be restored after the failed drill; preserved at %s — operator must inspect immediately\n' "$DZN_ORIGINAL_LIVE_CONFIG" >&2
          fi
        else
          DZN_CONFIG_RECOVERY_FAILED=1
          keep_lock=1
          printf 'FAIL  original live wp-config.php could not be restored because the live tree is unavailable; preserved at %s — operator must inspect immediately\n' "$DZN_ORIGINAL_LIVE_CONFIG" >&2
        fi
      fi
      if (( DZN_MAINTENANCE_MANAGED == 1 )); then
        if (( tree_recovery_failed == 0 )) && restore_maintenance_barrier_exact "$DZN_ROOT"; then
          printf 'FAIL  maintenance mode remains active; production is closed until an operator verifies it\n' >&2
        elif (( tree_recovery_failed == 0 )) && activate_maintenance_verified "$DZN_ROOT"; then
          printf 'FAIL  maintenance mode re-activated and verified after the failed restore\n' >&2
        else
          keep_lock=1
          printf 'FAIL  maintenance mode could not be re-activated and verified after the failed restore; operator must verify production availability immediately\n' >&2
        fi
      fi
      if (( DZN_DATABASE_RESTORE_STARTED == 1 )); then
        if publish_restore_recovery_hold; then
          printf 'FAIL  restore recovery hold written at %s; deployment and automatic rollback will refuse until an operator verifies production and removes the hold\n' "$restore_recovery_marker" >&2
        else
          keep_lock=1
          printf 'FAIL  restore recovery hold could not be written at %s; shared mutation lock preserved until recovery is verified\n' "$restore_recovery_marker" >&2
        fi
      fi
    fi
    if [[ -n "${DZN_STABLE_OVERRIDE:-}" ]]; then rm -f -- "$DZN_STABLE_OVERRIDE" 2>/dev/null || true; fi
    if [[ -n "${DZN_ORIGINAL_LIVE_CONFIG:-}" ]]; then
      if (( DZN_CONFIG_RECOVERY_FAILED == 0 )); then
        rm -f -- "$DZN_ORIGINAL_LIVE_CONFIG" 2>/dev/null || true
      fi
    fi
    if (( keep_lock == 0 )) && [[ -n "${DZN_MUTATION_LOCK:-}" && -f "$DZN_MUTATION_LOCK/owner" ]] && [[ "$(cat "$DZN_MUTATION_LOCK/owner" 2>/dev/null || true)" == "${DZN_MUTATION_LOCK_TOKEN:-}" ]]; then
      rm -rf -- "$DZN_MUTATION_LOCK" 2>/dev/null || true
    elif (( keep_lock == 1 )) && [[ -n "${DZN_MUTATION_LOCK:-}" ]]; then
      printf 'FAIL  shared production mutation lock preserved at %s until recovery is verified\n' "$DZN_MUTATION_LOCK" >&2
    fi
    if (( keep_lock == 0 )) && [[ -n "${DZN_RESTORE_LOCK:-}" && -f "$DZN_RESTORE_LOCK/owner" ]] && [[ "$(cat "$DZN_RESTORE_LOCK/owner" 2>/dev/null || true)" == "${DZN_RESTORE_LOCK_TOKEN:-}" ]]; then
      rm -rf -- "$DZN_RESTORE_LOCK" 2>/dev/null || true
    elif (( keep_lock == 1 )); then
      if [[ -n "${DZN_RESTORE_LOCK:-}" ]]; then
        printf 'FAIL  restore lock preserved at %s until recovery is verified\n' "$DZN_RESTORE_LOCK" >&2
      fi
    fi
    exit "$rc"
  }
  trap on_exit EXIT
  trap 'exit 129' HUP
  trap 'exit 130' INT
  trap 'exit 143' TERM

  lock_dir="$(dirname "$DZN_ROOT")/.dzn-restore-${base}.lock"
  if ! mkdir -m 700 "$lock_dir" 2>/dev/null; then
    fail 'another restore is already running for this target root, or a stale restore lock exists; refusing before changing anything'
  fi
  DZN_RESTORE_LOCK="$lock_dir"
  DZN_RESTORE_LOCK_TOKEN="$$-$(date -u +%s)-$RANDOM"
  if ! printf '%s\n' "$DZN_RESTORE_LOCK_TOKEN" > "$DZN_RESTORE_LOCK/owner" 2>/dev/null || ! chmod 600 "$DZN_RESTORE_LOCK/owner" 2>/dev/null; then
    rmdir "$DZN_RESTORE_LOCK" 2>/dev/null || true
    DZN_RESTORE_LOCK=''
    fail 'could not write the restore lock owner token; refusing before changing anything'
  fi
  # Shared host mutation lock: the same sibling-of-production-root lock used by
  # production-deploy.sh and production-auto-rollback.sh. Both sides hold it
  # across mutation and maintenance so neither can import/swap/clear the other's
  # maintenance state.
  mutation_lock="$(dirname "$DZN_ROOT")/.dzn-production-mutation.lock"
  if ! mkdir -m 700 "$mutation_lock" 2>/dev/null; then
    fail "another production deployment, rollback or restore holds the shared host mutation lock: $mutation_lock"
  fi
  mutation_lock_token="$$-$(date -u +%s)-$RANDOM"
  if ! printf '%s\n' "$mutation_lock_token" > "$mutation_lock/owner" 2>/dev/null || ! chmod 600 "$mutation_lock/owner" 2>/dev/null; then
    rmdir "$mutation_lock" 2>/dev/null || true
    fail 'could not record shared mutation lock ownership; nothing was restored'
  fi
  DZN_MUTATION_LOCK="$mutation_lock"
  DZN_MUTATION_LOCK_TOKEN="$mutation_lock_token"

  # Re-read exact live code identity under the restore lock. A concurrent deploy or
  # full restore may have changed the live code between preflight and lock acquisition;
  # database-only restore must refuse before any mutation in that case.
  if (( database_only == 1 )); then
    locked_plugin="$(platform_identity_file "$DZN_ROOT")"
    locked_schema="$(php_string_define "$locked_plugin" DZN_PLATFORM_SCHEMA_VERSION || true)"
    [[ "$locked_schema" =~ $SCHEMA_RE ]] || locked_schema=''
    locked_build="$(php_string_define "$locked_plugin" DZN_PLATFORM_BUILD_ID || true)"
    database_only_require_schema "$m_schema" "$locked_schema" "$point_name" "$m_build"
    if [[ "$locked_schema" != "$deployed_schema" || "$locked_build" != "$deployed_build" ]]; then
      fail "refusing: live deployed code identity changed between preflight and restore lock acquisition (expected schema ${deployed_schema:-unknown} build ${deployed_build:-unknown}, now schema ${locked_schema:-unknown} build ${locked_build:-unknown}); nothing was restored"
    fi
  fi

  # Database-only restore leaves all application files untouched, including
  # wp-config.php: the live config was already validated to target the same
  # local database. Binding the override is only needed when files may be staged.
  if [[ -n "$config_override" && "$database_only" == '0' ]]; then
    [[ ! -L "$DZN_ROOT/wp-config.php" ]] || fail 'refusing: live root wp-config.php is a symlink and may not be replaced'
    live_config_mode="$(stat -c '%a' "$DZN_ROOT/wp-config.php" 2>/dev/null || stat -f '%Lp' "$DZN_ROOT/wp-config.php" 2>/dev/null || true)"
    stable_override="$(mktemp "$DZN_BACKUP_ROOT/.restore-override-XXXXXXXX")" || fail 'could not create a private copy of the isolated config override'
    if ! cp -- "$config_override" "$stable_override" || ! chmod 600 "$stable_override"; then
      rm -f -- "$stable_override"
      fail 'could not stage a private copy of the isolated config override'
    fi
    DZN_STABLE_OVERRIDE="$stable_override"
    if [[ -z "${DZN_VALIDATED_OVERRIDE_SHA:-}" || "$(sha256_of "$DZN_STABLE_OVERRIDE")" != "$DZN_VALIDATED_OVERRIDE_SHA" ]]; then
      fail 'isolated config override changed after validation; refusing to bind or restore'
    fi
    if ! validate_config_override "$DZN_STABLE_OVERRIDE" >/dev/null 2>&1 || ! validate_config_override_database "$DZN_STABLE_OVERRIDE" >/dev/null 2>&1; then
      fail 'private isolated config override copy failed revalidation against the live root; refusing to bind or restore'
    fi
    live_config_backup="$(mktemp "$DZN_BACKUP_ROOT/.restore-live-config-XXXXXXXX")" || fail 'could not create a private backup of the live drill wp-config.php'
    if ! cp -p -- "$DZN_ROOT/wp-config.php" "$live_config_backup" || ! chmod 600 "$live_config_backup"; then
      rm -f -- "$live_config_backup"
      fail 'could not preserve the live drill wp-config.php before binding the validated override'
    fi
    DZN_ORIGINAL_LIVE_CONFIG="$live_config_backup"
    if [[ -e "$DZN_ROOT/wp-config.php" && -L "$DZN_ROOT/wp-config.php" ]]; then
      fail 'could not atomically bind the validated isolated config override: live wp-config.php is a symlink'
    fi
    DZN_LIVE_CONFIG_REPLACED=1
    if ! install_config_atomic "$DZN_STABLE_OVERRIDE" "$DZN_ROOT/wp-config.php" "$DZN_VALIDATED_OVERRIDE_SHA"; then
      fail 'could not atomically bind the validated isolated config override to the live drill root before database operations'
    fi
  fi

  DZN_MAINTENANCE_MANAGED=1
  activate_maintenance_verified "$DZN_ROOT" || fail 'could not enable, refresh and verify maintenance mode; nothing was restored'
  maintenance_active=1
  maintenance_barrier_ok "$DZN_ROOT" || fail 'maintenance mode barrier is not active before database operations; nothing was restored'
  printf 'MAINTENANCE=active\n'

  if (( database_only == 0 )); then
    stage_files "$point_dir/$FILES_FILE" "${DZN_STABLE_OVERRIDE:-$config_override}"
  fi

  take_pre_restore_export

  DZN_DATABASE_RESTORE_STARTED=1
  if ! restore_database "$point_dir/$DB_FILE"; then
    fail 'database import failed; application files were not replaced and maintenance mode remains active'
  fi
  restored_schema="$(wp --path="$DZN_ROOT" --skip-plugins --skip-themes eval 'echo (string) get_option("dzn_platform_schema_version", "");')"
  [[ "$restored_schema" == "$m_schema" ]] || fail "restored database schema '$restored_schema' does not match the rollback point schema '$m_schema'; application files were not replaced and maintenance mode remains active"
  if ! wp --path="$DZN_ROOT" --skip-plugins --skip-themes core is-installed >/dev/null 2>&1; then
    fail 'restored database is not a readable WordPress installation; application files were not replaced and maintenance mode remains active'
  fi
  printf 'DATABASE=restored schema=%s\n' "$restored_schema"
  if (( database_only == 1 )); then
    maintenance_barrier_ok "$DZN_ROOT" || fail 'maintenance mode was not active after database-only restore; restore stopped'
    activate_maintenance_verified "$DZN_ROOT" || fail 'could not refresh and verify maintenance mode after database-only restore; restore stopped'
    printf 'MAINTENANCE=active (live tree verified; database-only restore)\n'
    printf 'FILES=unchanged\n'
  else
    activate_maintenance_verified "$DZN_ROOT" || fail 'maintenance barrier could not be refreshed before the file swap; restore stopped'
    swap_files
    maintenance_barrier_ok "$DZN_ROOT" || fail 'restored tree was not in maintenance mode after the file swap; restore stopped'
    activate_maintenance_verified "$DZN_ROOT" || fail 'could not refresh and verify maintenance mode in the restored tree; restore stopped'
    printf 'MAINTENANCE=active (restored tree verified)\n'
  fi

  # The probe path comes from the restored tree: a broken deployed tree must not
  # be able to block the recovery that replaces it.
  static_rel=''
  for file in $STATIC_PROBE_FALLBACKS; do
    if [[ -f "$DZN_ROOT/wp-content/themes/delnavazan-theme/$file" && ! -L "$DZN_ROOT/wp-content/themes/delnavazan-theme/$file" ]]; then
      static_rel="/wp-content/themes/delnavazan-theme/$file"
      break
    fi
  done
  [[ -n "$static_rel" ]] || fail 'the restored tree is missing the Delnavazan theme, so the static probe cannot run'

  maintenance_barrier_ok "$DZN_ROOT" || fail 'maintenance mode was not active before build/static verification; restore stopped'
  wp --path="$DZN_ROOT" --skip-plugins --skip-themes cache flush >/dev/null 2>&1 \
    || warn 'cache flush reported a problem; continuing with the verified restore'

  plugin_file="$(platform_identity_file "$DZN_ROOT")"
  live_build="$(php_string_define "$plugin_file" DZN_PLATFORM_BUILD_ID || true)"
  if (( database_only == 1 )); then
    # Re-read exact live code identity after the import and before reopening the site:
    # a concurrent deploy/full restore must not leave the restored database reopened
    # against code that changed during the restore. Failure keeps maintenance active.
    live_schema="$(php_string_define "$plugin_file" DZN_PLATFORM_SCHEMA_VERSION || true)"
    [[ "$live_schema" =~ $SCHEMA_RE ]] || live_schema=''
    database_only_require_schema "$m_schema" "$live_schema" "$point_name" "$m_build"
    if [[ "$live_schema" != "$deployed_schema" || "$live_build" != "$deployed_build" ]]; then
      fail "refusing: live deployed code identity changed during database-only restore (expected schema ${deployed_schema:-unknown} build ${deployed_build:-unknown}, now schema ${live_schema:-unknown} build ${live_build:-unknown}); maintenance mode remains active"
    fi
    if [[ "$deployed_build" == "$m_build" ]]; then
      [[ "$live_build" == "$m_build" ]] || fail "database-only restore changed the live deployed build from '$deployed_build' to '$live_build'; maintenance mode remains active"
      printf 'BUILD=live %s\n' "$live_build"
    else
      [[ "$live_build" == "$deployed_build" ]] || fail "database-only restore changed the live deployed build from '$deployed_build' to '$live_build'; maintenance mode remains active"
      printf 'BUILD=live %s (forced database point build %s mismatch accepted; application files unchanged)\n' "${live_build:-unknown}" "$m_build"
    fi
  else
    [[ "$live_build" == "$m_build" ]] || fail "restored application files report build '$live_build', expected '$m_build'; maintenance mode remains active"
    printf 'BUILD=restored %s\n' "$live_build"
  fi

  smoke_expect_200 'static-asset' "$DZN_SMOKE_URL$static_rel" \
    || fail 'static HTTP probe failed while maintenance mode was active; maintenance stays on and the homepage was never verified'

  if (( database_only == 1 )); then
    # Final identity recheck immediately before reopening the site.
    final_plugin="$(platform_identity_file "$DZN_ROOT")"
    final_schema="$(php_string_define "$final_plugin" DZN_PLATFORM_SCHEMA_VERSION || true)"
    [[ "$final_schema" =~ $SCHEMA_RE ]] || final_schema=''
    final_build="$(php_string_define "$final_plugin" DZN_PLATFORM_BUILD_ID || true)"
    database_only_require_schema "$m_schema" "$final_schema" "$point_name" "$m_build"
    if [[ "$final_schema" != "$deployed_schema" || "$final_build" != "$deployed_build" ]]; then
      fail "refusing: live deployed code identity changed before reopening database-only restore (expected schema ${deployed_schema:-unknown} build ${deployed_build:-unknown}, now schema ${final_schema:-unknown} build ${final_build:-unknown}); maintenance mode remains active"
    fi
  fi
  wp --path="$DZN_ROOT" --skip-plugins --skip-themes maintenance-mode deactivate >/dev/null || fail 'could not deactivate maintenance mode after a verified restore'
  if [[ -e "$DZN_ROOT/.maintenance" || -L "$DZN_ROOT/.maintenance" ]]; then
    fail 'maintenance mode deactivation did not clear the root maintenance marker; restore stopped'
  fi
  maintenance_active=0
  printf 'MAINTENANCE=inactive\n'

  if ! smoke_expect_200 'homepage' "$DZN_SMOKE_URL/"; then
    fail 'post-restore homepage smoke failed; restore stopped'
  fi

  if (( database_only == 1 )); then
    printf 'RESTORE=ok mode=database-only point=%s build=%s schema=%s\n' \
      "$point_name" "$m_build" "$m_schema"
    printf 'NEXT=confirm the site by hand; application files were not replaced\n'
    printf '%s restore=ok mode=database-only point=%s build=%s schema=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$point_name" "$m_build" "$m_schema" \
      >> "$DZN_BACKUP_ROOT/restore.log" 2>/dev/null || true
  else
    printf 'RESTORE=ok point=%s build=%s schema=%s previous_tree=%s\n' \
      "$point_name" "$m_build" "$m_schema" "$DZN_ROOT.dzn-pre-restore-$DZN_STAMP"
    printf 'NEXT=confirm the site by hand, then delete %s when satisfied\n' \
      "$DZN_ROOT.dzn-pre-restore-$DZN_STAMP"
    printf '%s restore=ok point=%s build=%s schema=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$point_name" "$m_build" "$m_schema" \
      >> "$DZN_BACKUP_ROOT/restore.log" 2>/dev/null || true
  fi
  if [[ -e "$restore_recovery_marker" || -L "$restore_recovery_marker" ]]; then
    rm -f -- "$restore_recovery_marker" 2>/dev/null || warn "could not clear restore recovery hold at $restore_recovery_marker; deployment and rollback remain blocked until it is removed"
  fi
}

if [[ "${BASH_SOURCE[0]:-}" == "$0" || -z "${BASH_SOURCE[0]:-}" ]]; then
  main "$@"
fi
