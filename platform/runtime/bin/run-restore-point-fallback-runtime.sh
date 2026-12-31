#!/usr/bin/env bash
# Disposable WordPress/MariaDB proof for the restore-point database fallback.
#
# Production host WP-CLI cannot run database export/import on the hardened CLI
# (proc_open is disabled) while its other commands work. This runtime drives the
# real restore-point.sh fallback functions against a real MariaDB 11.4 database
# with real mariadb-dump and mariadb client binaries, through a WP-CLI wrapper
# that fails db export/import exactly as production does and returns the
# disposable stack's WordPress database settings for config get.
#
# Synthetic local data only; no provider, production or external contact.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"
# A distinct disposable credential makes the leak checks meaningful (the stack
# is rebuilt from an empty database directory below, so this is its real user
# password for the test).
export DZN_DB_PASSWORD='restore-fallback-secret'

"$bin/run-fresh-install.sh"

restore_sh="$DZN_PLUGIN_SOURCE/deployment/qa/restore-point.sh"
[[ -f "$restore_sh" ]] || { echo 'restore-point.sh is missing in the candidate worktree.' >&2; exit 1; }

work="$DZN_RUNTIME_STATE_DIR/restore-fallback"
dzn_assert_runtime_paths
dzn_assert_disposable_path "$work"
dzn_assert_not_symlink "$work"
if [[ -e "$work" ]]; then dzn_remove_disposable_path "$work"; fi
mkdir -p "$work/bin" "$work/wordpress" "$work/backups/points"
work_real="$(dzn_canonicalize_path "$work")"
[[ "$work_real" == "$work" ]] || { echo 'restore fallback work directory is not canonical.' >&2; exit 1; }

runtime_dir="$DZN_RUNTIME_DIR"
project="$DZN_COMPOSE_PROJECT"
db_password="$DZN_DB_PASSWORD"
db_name="$DZN_DB_NAME"
db_user="$DZN_DB_USER"

cat > "$work/bin/wp" <<STUB
#!/usr/bin/env bash
set -u
cmd=""
for a in "\$@"; do
  case "\$a" in
    --path=*|--skip-plugins|--skip-themes|--add-drop-table) continue;;
  esac
  cmd="\$cmd \$a"
done
cmd="\${cmd# }"
printf 'wp %s\n' "\$cmd" >> "$work/wp.log"
case "\$cmd" in
  'config get DB_NAME') printf '%s' '$db_name' ;;
  'config get DB_USER') printf '%s' '$db_user' ;;
  'config get DB_PASSWORD') printf '%s' '$db_password' ;;
  'config get DB_HOST') printf '%s' 'db:3306' ;;
  'db export '*|'db import -')
    printf 'Error: proc_open() is disabled; WP-CLI database commands are unavailable\n' >&2
    exit 1 ;;
  *)
    printf 'unexpected wp command: %s\n' "\$cmd" >&2
    exit 1 ;;
esac
STUB
cat > "$work/bin/mariadb-dump" <<STUB
#!/usr/bin/env bash
set -Eeuo pipefail
printf 'mariadb-dump %s\n' "\$*" >> "$work/client.log"
[[ "\${MYSQL_PWD:-}" == '$db_password' ]] || { echo 'bad MYSQL_PWD for direct dump' >&2; exit 3; }
if [[ "\$*" == *'$db_password'* ]]; then echo 'password leaked into dump argv' >&2; exit 4; fi
args=()
for a in "\$@"; do
  case "\$a" in
    --host=db) args+=("--host=127.0.0.1");;
    *) args+=("\$a");;
  esac
done
exec docker compose --project-directory '$runtime_dir' --project-name '$project' -f '$runtime_dir/compose.yaml' exec -T -e MYSQL_PWD db mariadb-dump "\${args[@]}"
STUB
cat > "$work/bin/mariadb" <<STUB
#!/usr/bin/env bash
set -Eeuo pipefail
printf 'mariadb %s\n' "\$*" >> "$work/client.log"
[[ "\${MYSQL_PWD:-}" == '$db_password' ]] || { echo 'bad MYSQL_PWD for direct import' >&2; exit 3; }
if [[ "\$*" == *'$db_password'* ]]; then echo 'password leaked into import argv' >&2; exit 4; fi
args=()
for a in "\$@"; do
  case "\$a" in
    --host=db) args+=("--host=127.0.0.1");;
    *) args+=("\$a");;
  esac
done
exec docker compose --project-directory '$runtime_dir' --project-name '$project' -f '$runtime_dir/compose.yaml' exec -T -e MYSQL_PWD db mariadb "\${args[@]}"
STUB
chmod +x "$work/bin/wp" "$work/bin/mariadb-dump" "$work/bin/mariadb"
: > "$work/wp.log"
: > "$work/client.log"

# Seed a probe table in the real disposable WordPress database. Two rows,
# including a non-ASCII value, prove the utf8mb4 dump/import round trip.
dzn_wp eval 'global $wpdb; $wpdb->query("DROP TABLE IF EXISTS wp_dzn_restore_probe"); $wpdb->query("CREATE TABLE wp_dzn_restore_probe (id INT PRIMARY KEY, marker VARCHAR(128) NOT NULL) DEFAULT CHARSET=utf8mb4"); $wpdb->insert("wp_dzn_restore_probe", array("id" => 1, "marker" => "restore-point-state")); $wpdb->insert("wp_dzn_restore_probe", array("id" => 2, "marker" => "state-حالت"));'

# Source the real restore-point.sh without running main(), with the wrapper
# WP-CLI and real client wrappers first on PATH.
export DZN_BACKUP_WP_ROOT="$work/wordpress"
export DZN_BACKUP_ROOT="$work/backups"
export DZN_STAMP='20261227T000000Z'
export PATH="$work/bin:$PATH"
# shellcheck disable=SC1090
source "$restore_sh"

# Establish the same production-equivalent persistent maintenance barrier that
# restore_database() enforces; this disposable fixture does not run main().
write_persistent_maintenance_marker "$DZN_BACKUP_WP_ROOT" \
  || { echo 'could not establish the persistent maintenance barrier in the scratch fixture.' >&2; exit 1; }
restore_maintenance_barrier_exact "$DZN_BACKUP_WP_ROOT" \
  || { echo 'persistent maintenance barrier verification failed in the scratch fixture.' >&2; exit 1; }

take_pre_restore_export > "$work/pre-restore.out"
grep -Fq 'DB_EXPORT=direct-fallback' "$work/pre-restore.out" \
  || { echo 'pre-restore export did not use the direct dump fallback.' >&2; cat "$work/pre-restore.out" >&2; exit 1; }
grep -Fq 'wp db export ' "$work/wp.log" \
  || { echo 'pre-restore export did not attempt WP-CLI db export first.' >&2; exit 1; }
grep -Fq 'mariadb-dump --no-defaults --protocol=TCP --add-drop-table --single-transaction --quick --default-character-set=utf8mb4 --host=db --port=3306 --user=wordpress wordpress' "$work/client.log" \
  || { echo 'pre-restore export did not invoke the real mariadb-dump client with the WP database settings.' >&2; exit 1; }
grep -Fq 'config get DB_PASSWORD' "$work/wp.log" \
  || { echo 'pre-restore export did not read WordPress database settings.' >&2; exit 1; }

pre_file="$work/backups/pre-restore/$DZN_STAMP.sql.gz"
[[ -s "$pre_file" && -s "$pre_file.sha256" ]] || { echo 'pre-restore safety copy or sidecar missing.' >&2; exit 1; }
gzip -t "$pre_file"
pre_sha="$(sha256sum "$pre_file" | awk '{print $1}')"
[[ "$(awk '{print $1}' "$pre_file.sha256")" == "$pre_sha" ]] || { echo 'pre-restore sidecar mismatch.' >&2; exit 1; }
gzip -dc "$pre_file" > "$work/pre-restore.sql"
grep -Fq 'CREATE TABLE `wp_dzn_restore_probe`' "$work/pre-restore.sql" \
  || { echo 'pre-restore dump is missing the probe table.' >&2; exit 1; }
grep -Fq 'restore-point-state' "$work/pre-restore.sql" && grep -Fq 'state-حالت' "$work/pre-restore.sql" \
  || { echo 'pre-restore dump is missing probe rows or utf8mb4 data.' >&2; exit 1; }
if grep -Fq "$db_password" "$work/wp.log" "$work/client.log" "$work/pre-restore.out" "$work/pre-restore.sql"; then
  echo 'database password leaked into logs, stdout or dump.' >&2
  exit 1
fi

# Now drift the live database and restore the pre-restore state through the
# direct import fallback. The WP-CLI wrapper fails db import just like the
# production host; the real mariadb client must import the exact point bytes.
dzn_wp eval 'global $wpdb; $wpdb->update("wp_dzn_restore_probe", array("marker" => "live-drifted-state"), array("id" => 1)); $wpdb->query("DELETE FROM wp_dzn_restore_probe WHERE id = 2");'
dzn_wp eval 'global $wpdb; echo (string) $wpdb->get_var("SELECT COUNT(*) FROM wp_dzn_restore_probe");' | grep -Fxq '1' \
  || { echo 'fixture drift did not apply.' >&2; exit 1; }

cp "$pre_file" "$work/point.sql.gz"
restore_database "$work/point.sql.gz" > "$work/import.out"
grep -Fq 'DB_IMPORT=direct-fallback' "$work/import.out" \
  || { echo 'database restore did not use the direct import fallback.' >&2; cat "$work/import.out" >&2; exit 1; }
grep -Fq 'db import -' "$work/wp.log" \
  || { echo 'database restore did not attempt WP-CLI db import first.' >&2; exit 1; }
grep -Fq 'mariadb --no-defaults --protocol=TCP --default-character-set=utf8mb4 --host=db --port=3306 --user=wordpress wordpress' "$work/client.log" \
  || { echo 'database restore did not invoke the real mariadb client with the WP database settings.' >&2; exit 1; }

restored_rows="$(dzn_wp eval 'global $wpdb; echo (string) $wpdb->get_var("SELECT COUNT(*) FROM wp_dzn_restore_probe");')"
[[ "$restored_rows" == '2' ]] || { echo "restored probe row count is $restored_rows, expected 2." >&2; exit 1; }
restored_one="$(dzn_wp eval 'global $wpdb; echo (string) $wpdb->get_var("SELECT marker FROM wp_dzn_restore_probe WHERE id = 1");')"
restored_two="$(dzn_wp eval 'global $wpdb; echo (string) $wpdb->get_var("SELECT marker FROM wp_dzn_restore_probe WHERE id = 2");')"
[[ "$restored_one" == 'restore-point-state' && "$restored_two" == 'state-حالت' ]] \
  || { echo 'restored probe rows do not match the point state.' >&2; exit 1; }
schema="$(dzn_wp option get dzn_platform_schema_version)"
[[ "$schema" =~ ^[0-9]+$ ]] || { echo 'restored database schema option is unreadable.' >&2; exit 1; }
if grep -Fq "$db_password" "$work/wp.log" "$work/client.log" "$work/import.out"; then
  echo 'database password leaked during direct import.' >&2
  exit 1
fi

# Database-only restore keeps live application code, so schema compatibility is
# non-overridable. Prove the real gate refuses older/newer/unreadable schemas.
gate_rc=0; database_only_schema_gate 66 66 || gate_rc=$?
[[ "$gate_rc" == '0' ]] || { echo "equal database-only schema gate failed: rc=$gate_rc" >&2; exit 1; }
gate_rc=0; database_only_schema_gate 65 66 || gate_rc=$?
[[ "$gate_rc" == '11' ]] || { echo "older database-only schema gate did not refuse: rc=$gate_rc" >&2; exit 1; }
gate_rc=0; database_only_schema_gate 67 66 || gate_rc=$?
[[ "$gate_rc" == '12' ]] || { echo "newer database-only schema gate did not refuse: rc=$gate_rc" >&2; exit 1; }
gate_rc=0; database_only_schema_gate 66 '' || gate_rc=$?
[[ "$gate_rc" == '10' ]] || { echo "unreadable database-only schema gate did not refuse: rc=$gate_rc" >&2; exit 1; }

echo 'Restore-point database fallback runtime: PASS (real MariaDB 11.4 direct dump/import; simulated proc_open-disabled WP-CLI; schema gate refuses mismatches)'
