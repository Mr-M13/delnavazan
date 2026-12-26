#!/usr/bin/env bash
# Actual database-backed concurrency proof for administrator manual refunds.
set -euo pipefail
bin="$(cd "$(dirname "$BASH_SOURCE")" && pwd)"
source "$bin/common.sh"

dzn_require_cached_images
"$bin/run-fresh-install.sh"
dzn_candidate
DZN_PLUGIN_SOURCE="$DZN_PLUGIN_WORKTREE/platform"
export DZN_PLUGIN_SOURCE
dzn_assert_runtime_paths

dzn_wp_env DZN_PHASE_2A2J_RUNTIME_TEST=fixture -- eval-file "$DZN_PLUGIN_SOURCE/tests/phase-2a2j-fixture.php" --user=1
dzn_wp_env DZN_FINANCE_REFUND_CONCURRENCY_TEST=setup -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-refund-concurrency-setup.php" --user=1

dzn_wp_env DZN_FINANCE_REFUND_CONCURRENCY_TEST=prepare -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-refund-concurrency-prepare.php" --user=1
same_key="refund-same-$(date +%s)-$$"
same_evidence="CONC-SAME-$(date +%s)-$$"

dzn_wp_env \
  DZN_FINANCE_REFUND_CONCURRENCY_TEST=worker \
  DZN_REFUND_SCENARIO=same \
  DZN_REFUND_KEY="$same_key" \
  DZN_REFUND_AMOUNT=60.00 \
  DZN_REFUND_EVIDENCE="$same_evidence" \
  DZN_REFUND_START_FILE=/var/www/html/refund-results/start \
  DZN_REFUND_RESULT_FILE=/var/www/html/refund-results/same-a.json \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-refund-concurrency-worker.php" --user=1 >/tmp/dzn-refund-same-a.log 2>&1 &
pid_a=$!
dzn_wp_env \
  DZN_FINANCE_REFUND_CONCURRENCY_TEST=worker \
  DZN_REFUND_SCENARIO=same \
  DZN_REFUND_KEY="$same_key" \
  DZN_REFUND_AMOUNT=60.00 \
  DZN_REFUND_EVIDENCE="$same_evidence" \
  DZN_REFUND_START_FILE=/var/www/html/refund-results/start \
  DZN_REFUND_RESULT_FILE=/var/www/html/refund-results/same-b.json \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-refund-concurrency-worker.php" --user=1 >/tmp/dzn-refund-same-b.log 2>&1 &
pid_b=$!

dzn_wp_env \
  DZN_FINANCE_REFUND_CONCURRENCY_TEST=worker \
  DZN_REFUND_SCENARIO=diff \
  DZN_REFUND_KEY="refund-diff-a-$same_key" \
  DZN_REFUND_AMOUNT=80.00 \
  DZN_REFUND_EVIDENCE="CONC-DIFF-A-$same_key" \
  DZN_REFUND_START_FILE=/var/www/html/refund-results/start \
  DZN_REFUND_RESULT_FILE=/var/www/html/refund-results/diff-a.json \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-refund-concurrency-worker.php" --user=1 >/tmp/dzn-refund-diff-a.log 2>&1 &
pid_c=$!
dzn_wp_env \
  DZN_FINANCE_REFUND_CONCURRENCY_TEST=worker \
  DZN_REFUND_SCENARIO=diff \
  DZN_REFUND_KEY="refund-diff-b-$same_key" \
  DZN_REFUND_AMOUNT=80.00 \
  DZN_REFUND_EVIDENCE="CONC-DIFF-B-$same_key" \
  DZN_REFUND_START_FILE=/var/www/html/refund-results/start \
  DZN_REFUND_RESULT_FILE=/var/www/html/refund-results/diff-b.json \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-refund-concurrency-worker.php" --user=1 >/tmp/dzn-refund-diff-b.log 2>&1 &
pid_d=$!

# Release all four workers from the same container-side barrier. The host runner may not own the
# bind-mounted WordPress directory, so the barrier and results are created inside the container.
dzn_wp_env DZN_FINANCE_REFUND_CONCURRENCY_TEST=start -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-refund-concurrency-start.php" --user=1
set +e
wait "$pid_a"; rc_a=$?
wait "$pid_b"; rc_b=$?
wait "$pid_c"; rc_c=$?
wait "$pid_d"; rc_d=$?
set -e
(( rc_a == 0 && rc_b == 0 && rc_c == 0 && rc_d == 0 )) || { echo "Refund worker exited non-zero: $rc_a/$rc_b/$rc_c/$rc_d" >&2; exit 1; }

dzn_wp_env \
  DZN_FINANCE_REFUND_CONCURRENCY_TEST=verify \
  DZN_REFUND_SAME_KEY="$same_key" \
  DZN_REFUND_SAME_EVIDENCE="$same_evidence" \
  DZN_REFUND_RESULT_DIR=/var/www/html/refund-results \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-refund-concurrency-verify.php" --user=1

# Concurrent settlement/refund and refund/chargeback financial reconciliation races.
dzn_wp_env DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=setup -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-setup.php" --user=1
dzn_wp_env DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=prepare -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-prepare.php" --user=1
race_suffix="recon-$(date +%s)-$$"
dzn_wp_env \
  DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=worker \
  DZN_RECON_SCENARIO=settlement_refund DZN_RECON_ROLE=settlement DZN_RECON_SUFFIX="$race_suffix-settle" \
  DZN_RECON_START_FILE=/var/www/html/refund-results/recon-start \
  DZN_RECON_RESULT_FILE=/var/www/html/refund-results/settlement.json \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-worker.php" --user=1 >/tmp/dzn-recon-settlement.log 2>&1 &
pid_s=$!
dzn_wp_env \
  DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=worker \
  DZN_RECON_SCENARIO=settlement_refund DZN_RECON_ROLE=refund DZN_RECON_SUFFIX="$race_suffix-refund" \
  DZN_RECON_START_FILE=/var/www/html/refund-results/recon-start \
  DZN_RECON_RESULT_FILE=/var/www/html/refund-results/refund-first.json \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-worker.php" --user=1 >/tmp/dzn-recon-refund.log 2>&1 &
pid_r=$!
dzn_wp_env DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=start -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-start.php" --user=1
set +e
wait "$pid_s"; rc_s=$?
wait "$pid_r"; rc_r=$?
set -e
(( rc_s == 0 && rc_r == 0 )) || { echo "Settlement/refund race workers exited non-zero: $rc_s/$rc_r" >&2; exit 1; }

dzn_wp_env DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=prepare -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-prepare.php" --user=1
dzn_wp_env \
  DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=worker \
  DZN_RECON_SCENARIO=refund_chargeback DZN_RECON_ROLE=refund DZN_RECON_SUFFIX="$race_suffix-exposure-refund" \
  DZN_RECON_START_FILE=/var/www/html/refund-results/recon-start \
  DZN_RECON_RESULT_FILE=/var/www/html/refund-results/exposure-refund.json \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-worker.php" --user=1 >/tmp/dzn-recon-exposure-refund.log 2>&1 &
pid_er=$!
dzn_wp_env \
  DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=worker \
  DZN_RECON_SCENARIO=refund_chargeback DZN_RECON_ROLE=chargeback DZN_RECON_SUFFIX="$race_suffix-exposure-chargeback" \
  DZN_RECON_START_FILE=/var/www/html/refund-results/recon-start \
  DZN_RECON_RESULT_FILE=/var/www/html/refund-results/exposure-chargeback.json \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-worker.php" --user=1 >/tmp/dzn-recon-exposure-chargeback.log 2>&1 &
pid_ec=$!
dzn_wp_env DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=start -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-start.php" --user=1
set +e
wait "$pid_er"; rc_er=$?
wait "$pid_ec"; rc_ec=$?
set -e
(( rc_er == 0 && rc_ec == 0 )) || { echo "Refund/chargeback race workers exited non-zero: $rc_er/$rc_ec" >&2; exit 1; }

dzn_wp_env \
  DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST=verify \
  DZN_RECON_RESULT_DIR=/var/www/html/refund-results \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/finance-financial-reconciliation-concurrency-verify.php" --user=1

# Real-schema Q-8 corrective workflow: sanitized triage, explicit mapping proposal, secondary
# independent approval through PaymentProviderObjectService::link, hook reconciliation and
# recoverable approval audit failure.
dzn_wp_env DZN_FINANCIAL_EVIDENCE_CORRECTION_TEST=runtime \
  -- eval-file "$DZN_PLUGIN_SOURCE/tests/financial-evidence-correction-runtime.php" --user=1

echo 'Finance refund concurrency: PASS'
