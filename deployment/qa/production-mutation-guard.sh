#!/usr/bin/env bash
# Remote-only safety helpers sourced by guarded production mutation wrappers.
# This file is not a command and must never be executed directly.
if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  printf 'FAIL  production-mutation-guard.sh is a sourced helper, not a command\n' >&2
  exit 64
fi

readonly DZN_MUTATION_ATTESTATION_SHA256='b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102'

dzn_mutation_fail(){ printf 'FAIL  %s\n' "$1" >&2; exit 1; }

# Verify the live deployed plugin build matches the exact current-main SHA.
# The plugin bootstrap defines DZN_PLATFORM_BUILD_ID.
dzn_mutation_verify_build(){
  local root="$1" sha="$2" build
  [[ "$sha" =~ ^[0-9a-f]{40}$ ]] || dzn_mutation_fail 'invalid source SHA'
  [[ -f "$root/wp-load.php" && -f "$root/wp-config.php" ]] || dzn_mutation_fail 'expected WordPress root is unavailable'
  command -v wp >/dev/null || dzn_mutation_fail 'WP-CLI is required'
  build="$(wp --path="$root" eval 'echo defined("DZN_PLATFORM_BUILD_ID") ? DZN_PLATFORM_BUILD_ID : "";')"
  [[ "$build" == "main-${sha:0:12}" ]] || dzn_mutation_fail "deployed build identity ($build) does not match main-${sha:0:12}"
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
