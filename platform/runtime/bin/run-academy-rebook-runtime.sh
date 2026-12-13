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
dzn_wp_env DZN_REBOOK_STAGE=checkout_provider_regression -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1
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

live_container='/var/www/html/wp-content/uploads/dzn-rebook-live-independent.json'
live_host="$DZN_WP_DIR/wp-content/uploads/dzn-rebook-live-independent.json"
dzn_wp_env DZN_REBOOK_STAGE=live_independent_setup "DZN_REBOOK_LIVE_INDEPENDENT_FILE=$live_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1
[ -f "$live_host" ] || { echo 'Academy rebook runtime: live independent fixture missing'; exit 1; }
dzn_wp_env DZN_REBOOK_STAGE=live_independent_worker DZN_REBOOK_CONTENDER=1 "DZN_REBOOK_LIVE_INDEPENDENT_FILE=$live_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/live-independent-1.out" 2>&1 &
live_one=$!
dzn_wp_env DZN_REBOOK_STAGE=live_independent_worker DZN_REBOOK_CONTENDER=2 "DZN_REBOOK_LIVE_INDEPENDENT_FILE=$live_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/live-independent-2.out" 2>&1 &
live_two=$!
wait "$live_one" || true
wait "$live_two" || true
one="$(sed -n 's/^REBOOK_LIVE_INDEPENDENT_RESULT //p' "$logs/live-independent-1.out" | tail -1)"
two="$(sed -n 's/^REBOOK_LIVE_INDEPENDENT_RESULT //p' "$logs/live-independent-2.out" | tail -1)"
[ -n "$one" ] && [ -n "$two" ] || { echo 'Academy rebook runtime: live independent worker result missing'; cat "$logs/live-independent-1.out" "$logs/live-independent-2.out"; exit 1; }
if ! dzn_wp_env DZN_REBOOK_STAGE=live_independent_verify "DZN_REBOOK_LIVE_INDEPENDENT_FILE=$live_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1; then
    cat "$logs/live-independent-1.out" "$logs/live-independent-2.out"
    exit 1
fi

cancel_container='/var/www/html/wp-content/uploads/dzn-rebook-cancel-race.json'
cancel_host="$DZN_WP_DIR/wp-content/uploads/dzn-rebook-cancel-race.json"
dzn_wp_env DZN_REBOOK_STAGE=rebook_cancel_setup "DZN_REBOOK_CANCEL_FILE=$cancel_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1
[ -f "$cancel_host" ] || { echo 'Academy rebook runtime: rebook-versus-cancellation fixture missing'; exit 1; }
dzn_wp_env DZN_REBOOK_STAGE=rebook_cancel_cancellation "DZN_REBOOK_CANCEL_FILE=$cancel_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/rebook-cancel-cancellation.out" 2>&1 &
cancel_pid=$!
cancel_held=''
for _ in $(seq 1 300); do
    if [ -f "$cancel_host.cancel-held" ]; then cancel_held='1'; break; fi
    sleep 0.05
done
if [ -z "$cancel_held" ]; then
    echo 'Academy rebook runtime: cancellation never reached the Teacher root'
    cat "$logs/rebook-cancel-cancellation.out" 2>/dev/null || true
    wait "$cancel_pid" || true
    exit 1
fi
dzn_wp_env DZN_REBOOK_STAGE=rebook_cancel_rebook "DZN_REBOOK_CANCEL_FILE=$cancel_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/rebook-cancel-rebook.out" 2>&1 &
cancel_rebook_pid=$!
wait "$cancel_pid" || true
wait "$cancel_rebook_pid" || true
one="$(sed -n 's/^REBOOK_CANCEL_RESULT //p' "$logs/rebook-cancel-cancellation.out" | tail -1)"
two="$(sed -n 's/^REBOOK_CANCEL_RESULT //p' "$logs/rebook-cancel-rebook.out" | tail -1)"
[ -n "$one" ] && [ -n "$two" ] || { echo 'Academy rebook runtime: rebook-versus-cancellation result missing'; cat "$logs/rebook-cancel-cancellation.out" "$logs/rebook-cancel-rebook.out"; exit 1; }
php -r '
$a = json_decode((string) ($argv[1] ?? ""), true);
if (!is_array($a) || ($a["actor"] ?? "") !== "cancellation" || ($a["state"] ?? "") !== "cancelled") { fwrite(STDERR, "cancellation did not commit the expected outcome\n"); exit(1); }
' "$one"
dzn_wp_env DZN_REBOOK_STAGE=rebook_cancel_verify "DZN_REBOOK_CANCEL_FILE=$cancel_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1

same_cancel_container='/var/www/html/wp-content/uploads/dzn-rebook-same-cancel.json'
same_cancel_host="$DZN_WP_DIR/wp-content/uploads/dzn-rebook-same-cancel.json"
dzn_wp_env DZN_REBOOK_STAGE=same_cancel_setup "DZN_REBOOK_SAME_CANCEL_FILE=$same_cancel_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1
[ -f "$same_cancel_host" ] || { echo 'Academy rebook runtime: same-original cancellation fixture missing'; exit 1; }
dzn_wp_env DZN_REBOOK_STAGE=same_cancel_cancellation "DZN_REBOOK_SAME_CANCEL_FILE=$same_cancel_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/same-cancel-cancellation.out" 2>&1 &
same_cancel_pid=$!
same_cancel_held=''
for _ in $(seq 1 300); do
    if [ -f "$same_cancel_host.cancel-held" ]; then same_cancel_held='1'; break; fi
    sleep 0.05
done
if [ -z "$same_cancel_held" ]; then
    echo 'Academy rebook runtime: same-original cancellation never reached its roots'
    cat "$logs/same-cancel-cancellation.out" 2>/dev/null || true
    wait "$same_cancel_pid" || true
    exit 1
fi
dzn_wp_env DZN_REBOOK_STAGE=same_cancel_rebook "DZN_REBOOK_SAME_CANCEL_FILE=$same_cancel_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/same-cancel-rebook.out" 2>&1 &
same_rebook_pid=$!
wait "$same_cancel_pid" || true
wait "$same_rebook_pid" || true
one="$(sed -n 's/^REBOOK_SAME_CANCEL_RESULT //p' "$logs/same-cancel-cancellation.out" | tail -1)"
two="$(sed -n 's/^REBOOK_SAME_CANCEL_RESULT //p' "$logs/same-cancel-rebook.out" | tail -1)"
[ -n "$one" ] && [ -n "$two" ] || { echo 'Academy rebook runtime: same-original cancellation result missing'; cat "$logs/same-cancel-cancellation.out" "$logs/same-cancel-rebook.out"; exit 1; }
php -r '
$a = json_decode((string) ($argv[1] ?? ""), true);
$b = json_decode((string) ($argv[2] ?? ""), true);
if (!is_array($a) || ($a["actor"] ?? "") !== "cancellation" || ($a["state"] ?? "") !== "cancelled") { fwrite(STDERR, "same-original cancellation did not commit
"); exit(1); }
if (!is_array($b) || ($b["actor"] ?? "") !== "rebook" || (int) ($b["request_id"] ?? 0) > 0 || ($b["refused"] ?? "") !== "intro_rebook_not_eligible") { fwrite(STDERR, "same-original rebook did not refuse as expected
"); exit(1); }
' "$one" "$two"
dzn_wp_env DZN_REBOOK_STAGE=same_cancel_verify "DZN_REBOOK_SAME_CANCEL_FILE=$same_cancel_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1

payment_container='/var/www/html/wp-content/uploads/dzn-rebook-payment-race.json'
payment_host="$DZN_WP_DIR/wp-content/uploads/dzn-rebook-payment-race.json"
dzn_wp_env DZN_REBOOK_STAGE=payment_race_setup "DZN_REBOOK_PAYMENT_RACE_FILE=$payment_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1
[ -f "$payment_host" ] || { echo 'Academy rebook runtime: payment race fixture missing'; exit 1; }
dzn_wp_env DZN_REBOOK_STAGE=payment_race_rebook "DZN_REBOOK_PAYMENT_RACE_FILE=$payment_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/payment-race-rebook.out" 2>&1 &
race_rebook=$!
dzn_wp_env DZN_REBOOK_STAGE=payment_race_payment "DZN_REBOOK_PAYMENT_RACE_FILE=$payment_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1 >"$logs/payment-race-payment.out" 2>&1 &
race_payment=$!
wait "$race_rebook" || true
wait "$race_payment" || true
one="$(sed -n 's/^REBOOK_PAYMENT_RACE_RESULT //p' "$logs/payment-race-rebook.out" | tail -1)"
two="$(sed -n 's/^REBOOK_PAYMENT_RACE_RESULT //p' "$logs/payment-race-payment.out" | tail -1)"
[ -n "$one" ] && [ -n "$two" ] || { echo 'Academy rebook runtime: payment race result missing'; cat "$logs/payment-race-rebook.out" "$logs/payment-race-payment.out"; exit 1; }
dzn_wp_env DZN_REBOOK_STAGE=payment_race_verify "DZN_REBOOK_PAYMENT_RACE_FILE=$payment_container" -- eval-file "$plugin_root/tests/academy-rebook-runtime.php" --user=1
echo 'Academy rebook runtime: PASS'
