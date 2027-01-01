#!/usr/bin/env bash
# Remote-only safety helpers sourced by guarded production mutation wrappers.
# This file is not a command and must never be executed directly.
if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  printf 'FAIL  production-mutation-guard.sh is a sourced helper, not a command\n' >&2
  exit 64
fi

readonly DZN_MUTATION_ATTESTATION_SHA256='b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102'

dzn_mutation_fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }

# Read a literal string define from a PHP file without executing it. Loading the platform plugin
# merely to read its build identity can run plugins_loaded and invoke Migrator::maybe_upgrade()
# before the mutation's pre-checks and backup point exist.
dzn_mutation_string_define(){
  local file="$1" name="$2"
  php -r '
    function dzn_mut_id_string($lit){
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
      $nameDec=dzn_mut_id_string($tokens[$j][1]);
      if(!isset($nameDec["ok"])) return null;
      $j=$skip($j+1);
      if(($tokens[$j]??null)!==",") return null;
      $j=$skip($j+1);
      if(!is_array($tokens[$j]??null)||$tokens[$j][0]!==T_CONSTANT_ENCAPSED_STRING) return null;
      $valDec=dzn_mut_id_string($tokens[$j][1]);
      if(!isset($valDec["ok"])) return null;
      $j=$skip($j+1);
      if(($tokens[$j]??null)!==")") return null;
      $j=$skip($j+1);
      if(($tokens[$j]??null)!==";") return null;
      return array($nameDec["value"],$valDec["value"],$j+1);
    };
    $valid=0; $valueOut=null; $conflict=false; $i=0;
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
        $g=dzn_mut_id_string($tokens[$j][1]);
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
          $dec=dzn_mut_id_string($tok[1]);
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

# Verify the live deployed plugin build matches the exact current-main SHA and that the deployed
# plugin schema matches the database schema option. Plugin code is never loaded here; schema
# mismatch refuses instead of letting plugin bootstrap trigger a migration before backup.
dzn_mutation_verify_build(){
  local root="$1" sha="$2" plugin build plugin_schema db_schema plugin_active schema_rc=0 active_rc=0
  [[ "$sha" =~ ^[0-9a-f]{40}$ ]] || dzn_mutation_fail 'invalid source SHA'
  [[ -f "$root/wp-load.php" && -f "$root/wp-config.php" ]] || dzn_mutation_fail 'expected WordPress root is unavailable'
  command -v wp >/dev/null || dzn_mutation_fail 'WP-CLI is required'
  command -v php >/dev/null || dzn_mutation_fail 'PHP CLI is required'
  plugin="$root/wp-content/plugins/delnavazan-platform/delnavazan-platform.php"
  [[ -f "$plugin" ]] || dzn_mutation_fail 'deployed Platform plugin bootstrap is unavailable'
  build="$(dzn_mutation_string_define "$plugin" DZN_PLATFORM_BUILD_ID || true)"
  [[ "$build" =~ ^main-[0-9a-f]{12}$ ]] || dzn_mutation_fail 'deployed build identity is unreadable'
  [[ "$build" == "main-${sha:0:12}" ]] || dzn_mutation_fail "deployed build identity ($build) does not match main-${sha:0:12}"
  plugin_schema="$(dzn_mutation_string_define "$plugin" DZN_PLATFORM_SCHEMA_VERSION || true)"
  [[ "$plugin_schema" =~ ^[0-9]+$ ]] || dzn_mutation_fail 'deployed Platform schema constant is unreadable'
  db_schema="$(wp --path="$root" --skip-plugins --skip-themes eval 'echo (string) get_option("dzn_platform_schema_version", "");' 2>/dev/null)" || schema_rc=$?
  [[ "$schema_rc" == 0 ]] || dzn_mutation_fail 'database schema read failed'
  [[ "$db_schema" =~ ^[0-9]+$ ]] || dzn_mutation_fail 'database schema option is unavailable'
  [[ "$db_schema" == "$plugin_schema" ]] || dzn_mutation_fail "database schema ($db_schema) does not match deployed plugin schema ($plugin_schema); refusing to trigger migration"
  plugin_active="$(wp --path="$root" --skip-plugins --skip-themes eval 'echo in_array("delnavazan-platform/delnavazan-platform.php", (array) get_option("active_plugins", array()), true) ? "1" : "0";' 2>/dev/null)" || active_rc=$?
  [[ "$active_rc" == 0 ]] || dzn_mutation_fail 'plugin activation state read failed'
  [[ "$plugin_active" == '1' ]] || dzn_mutation_fail 'Platform plugin is not active'
}

# Require the protected workflow attestation token; only its SHA-256 is compared.
dzn_mutation_verify_attestation(){
  local attestation="$1" digest
  [[ -n "$attestation" && "$attestation" != 'none' ]] || dzn_mutation_fail 'protected mutation attestation token is required'
  command -v sha256sum >/dev/null || dzn_mutation_fail 'sha256sum is required for attestation verification'
  digest="$(printf '%s' "$attestation" | sha256sum | awk '{print $1}')"
  [[ "$digest" == "$DZN_MUTATION_ATTESTATION_SHA256" ]] || dzn_mutation_fail 'protected mutation attestation token is invalid'
}

export_database(){
  local root="$1" target="$2" dump='' db_name db_user db_pass db_host host port socket rest args
  rm -f "$target"
  if wp --path="$root" --skip-plugins --skip-themes db export "$target" --add-drop-table >/dev/null 2>&1 && [[ -s "$target" ]]; then
    printf 'DB_EXPORT=wp-cli\n' >&2
    return 0
  fi
  if command -v mariadb-dump >/dev/null 2>&1; then dump='mariadb-dump'
  elif command -v mysqldump >/dev/null 2>&1; then dump='mysqldump'
  fi
  [[ -n "$dump" ]] || dzn_mutation_fail 'database export failed and neither mariadb-dump nor mysqldump is installed'
  db_name="$(wp --path="$root" --skip-plugins --skip-themes config get DB_NAME)" || dzn_mutation_fail 'database name is unavailable'
  db_user="$(wp --path="$root" --skip-plugins --skip-themes config get DB_USER)" || dzn_mutation_fail 'database user is unavailable'
  db_pass="$(wp --path="$root" --skip-plugins --skip-themes config get DB_PASSWORD)" || dzn_mutation_fail 'database password is unavailable'
  db_host="$(wp --path="$root" --skip-plugins --skip-themes config get DB_HOST)" || dzn_mutation_fail 'database host is unavailable'
  [[ -n "$db_name" && -n "$db_user" ]] || dzn_mutation_fail 'database credentials are incomplete'
  host="$db_host"; port=''; socket=''
  if [[ "$db_host" == *:* ]]; then
    host="${db_host%%:*}"; rest="${db_host#*:}"
    if [[ "$rest" =~ ^[0-9]+$ ]]; then port="$rest"; else socket="$rest"; fi
  fi
  if [[ -z "$socket" && "$host" == 'localhost' ]]; then
    socket="$(php -r 'echo ini_get("mysqli.default_socket");' 2>/dev/null || true)"
  fi
  args=(--add-drop-table --single-transaction --quick --default-character-set=utf8mb4)
  [[ -n "$host" && "$host" != 'localhost' ]] && args+=(--host="$host")
  [[ -n "$port" ]] && args+=(--port="$port")
  [[ -n "$socket" ]] && args+=(--socket="$socket")
  MYSQL_PWD="$db_pass" "$dump" "${args[@]}" --user="$db_user" "$db_name" > "$target" || dzn_mutation_fail 'direct database export failed'
  [[ -s "$target" ]] || dzn_mutation_fail 'direct database export is empty'
  printf 'DB_EXPORT=direct-fallback\n' >&2
}

# Take one verified full database rollback point before the wrapper mutates state.
dzn_mutation_export_database(){
  local root="$1" backup_dir="$2" label="$3" stamp raw backup backup_sha bytes
  [[ "$label" =~ ^[a-z0-9-]{1,48}$ ]] || dzn_mutation_fail 'invalid backup label'
  [[ -n "$backup_dir" && "$backup_dir" == "$HOME/"* ]] || dzn_mutation_fail 'invalid backup directory'
  mkdir -p "$backup_dir"
  chmod 700 "$backup_dir"
  stamp="$(date -u +%Y%m%dT%H%M%SZ)"
  raw="$backup_dir/pre-$label-$stamp.sql"
  backup="$raw.gz"
  [[ ! -e "$raw" && ! -e "$backup" ]] || dzn_mutation_fail 'refusing to overwrite an existing backup'
  export_database "$root" "$raw"
  [[ -s "$raw" ]] || dzn_mutation_fail 'database export is empty'
  gzip -9 "$raw"
  gzip -t "$backup" || dzn_mutation_fail 'database export failed gzip integrity'
  backup_sha="$(sha256sum "$backup" | awk '{print $1}')"
  printf '%s  %s\n' "$backup_sha" "$backup" > "$backup.sha256"
  chmod 600 "$backup" "$backup.sha256"
  bytes="$(wc -c < "$backup" | tr -d ' ')"
  (( bytes > 65536 )) || dzn_mutation_fail "database export is implausibly small ($bytes bytes); stop and inspect"
  printf 'MUTATION_BACKUP ok file=%s sha256=%s bytes=%s\n' "$(basename "$backup")" "$backup_sha" "$bytes" >&2
}
