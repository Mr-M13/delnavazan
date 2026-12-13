#!/usr/bin/env bash
# Disposable WordPress/MariaDB regression for the Academy atomic rebook.
# Synthetic local data only; it never contacts a provider, payment or mail service.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"
logs="$DZN_RUNTIME_STATE_DIR/rebook-logs"
dzn_assert_disposable_path "$logs"
dzn_remove_disposable_path "$logs"
mkdir -p "$logs"
trap 'dzn_remove_disposable_path "$logs"' EXIT

"$bin/run-fresh-install.sh"
plugin_root="$(dzn_plugin_source_from_worktree "$DZN_PLUGIN_WORKTREE")"
dzn_wp_env DZN_ACADEMY_REBOOK_RUNTIME=authority DZN_REBOOK_COMPLETED=1 -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1

fixture_container='/var/www/html/wp-content/uploads/dzn-rebook-concurrency.json'
fixture_host="$DZN_WP_DIR/wp-content/uploads/dzn-rebook-concurrency.json"
dzn_wp_env DZN_REBOOK_STAGE=concurrency_setup "DZN_REBOOK_CONCURRENCY_FILE=$fixture_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1
[ -f "$fixture_host" ] || { echo 'Academy rebook runtime: concurrency fixture missing'; exit 1; }

dzn_wp_env DZN_REBOOK_STAGE=concurrency_worker DZN_REBOOK_WORKER=1 "DZN_REBOOK_CONCURRENCY_FILE=$fixture_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/worker-1.out" 2>&1 &
worker_one=$!
dzn_wp_env DZN_REBOOK_STAGE=concurrency_worker DZN_REBOOK_WORKER=2 "DZN_REBOOK_CONCURRENCY_FILE=$fixture_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/worker-2.out" 2>&1 &
worker_two=$!
wait "$worker_one" || true
wait "$worker_two" || true

one="$(sed -n 's/^REBOOK_RESULT //p' "$logs/worker-1.out" | tail -1)"
two="$(sed -n 's/^REBOOK_RESULT //p' "$logs/worker-2.out" | tail -1)"
[ -n "$one" ] && [ -n "$two" ] || { echo 'Academy rebook runtime: concurrent worker result missing'; cat "$logs/worker-1.out" "$logs/worker-2.out"; exit 1; }
php -r '
$a = json_decode((string) ($argv[1] ?? ""), true);
$b = json_decode((string) ($argv[2] ?? ""), true);
if (!is_array($a) || !is_array($b)) { fwrite(STDERR, "concurrent result is not JSON\n"); exit(1); }
$successA = (int) ($a["request_id"] ?? 0) > 0;
$successB = (int) ($b["request_id"] ?? 0) > 0;
if ($successA && $successB && (int) $a["request_id"] !== (int) $b["request_id"]) { fwrite(STDERR, "concurrent rebooks created two replacements\n"); exit(1); }
if (!$successA && !$successB) { fwrite(STDERR, "both concurrent rebooks were refused\n"); exit(1); }
' "$one" "$two"

dzn_wp_env DZN_REBOOK_STAGE=concurrency_verify "DZN_REBOOK_CONCURRENCY_FILE=$fixture_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1

independent_container='/var/www/html/wp-content/uploads/dzn-rebook-independent.json'
independent_host="$DZN_WP_DIR/wp-content/uploads/dzn-rebook-independent.json"
dzn_wp_env DZN_REBOOK_STAGE=independent_setup "DZN_REBOOK_INDEPENDENT_FILE=$independent_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1
[ -f "$independent_host" ] || { echo 'Academy rebook runtime: independent fixture missing'; exit 1; }

dzn_wp_env DZN_REBOOK_STAGE=independent_worker DZN_REBOOK_CONTENDER=1 "DZN_REBOOK_INDEPENDENT_FILE=$independent_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/independent-1.out" 2>&1 &
independent_one=$!
dzn_wp_env DZN_REBOOK_STAGE=independent_worker DZN_REBOOK_CONTENDER=2 "DZN_REBOOK_INDEPENDENT_FILE=$independent_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/independent-2.out" 2>&1 &
independent_two=$!
wait "$independent_one" || true
wait "$independent_two" || true
one="$(sed -n 's/^REBOOK_INDEPENDENT_RESULT //p' "$logs/independent-1.out" | tail -1)"
two="$(sed -n 's/^REBOOK_INDEPENDENT_RESULT //p' "$logs/independent-2.out" | tail -1)"
[ -n "$one" ] && [ -n "$two" ] || { echo 'Academy rebook runtime: independent worker result missing'; cat "$logs/independent-1.out" "$logs/independent-2.out"; exit 1; }
php -r '
$a = json_decode((string) ($argv[1] ?? ""), true);
$b = json_decode((string) ($argv[2] ?? ""), true);
if (!is_array($a) || !is_array($b)) { fwrite(STDERR, "independent result is not JSON\n"); exit(1); }
$successA = (int) ($a["request_id"] ?? 0) > 0;
$successB = (int) ($b["request_id"] ?? 0) > 0;
if (!$successA && !$successB) { fwrite(STDERR, "both independent contenders were refused\n"); exit(1); }
' "$one" "$two"
dzn_wp_env DZN_REBOOK_STAGE=independent_verify "DZN_REBOOK_INDEPENDENT_FILE=$independent_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1
echo 'Academy rebook runtime: PASS'
