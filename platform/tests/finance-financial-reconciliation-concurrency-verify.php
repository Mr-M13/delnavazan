<?php
/** Assert the database after real concurrent settlement/refund and refund/chargeback races. */
if (getenv('DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST') !== 'verify' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Financial reconciliation concurrency verify refused.\n"); exit(1);
}
use Delnavazan\Platform\Core\Application\Finance\ManualRefundService;
global $wpdb; $p = $wpdb->prefix . 'dzn_';
function dzn_recon_race_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$fixture = get_option('dzn_financial_reconciliation_concurrency_fixture');
dzn_recon_race_assert(is_array($fixture), 'Financial reconciliation concurrency fixture required');
$dir = (string)getenv('DZN_RECON_RESULT_DIR');
$read = static function (string $name) use ($dir): array {
    $file = $dir . '/' . $name . '.json';
    dzn_recon_race_assert(is_file($file), 'Missing worker result: ' . $name);
    $data = json_decode((string)file_get_contents($file), true);
    dzn_recon_race_assert(is_array($data), 'Malformed worker result: ' . $name);
    return $data;
};
$settlement = $read('settlement');
$refund = $read('refund-first');
$exposureRefund = $read('exposure-refund');
$exposureChargeback = $read('exposure-chargeback');
foreach (array('settlement' => $settlement, 'refund-first' => $refund, 'exposure-refund' => $exposureRefund, 'exposure-chargeback' => $exposureChargeback) as $name => $result) {
    dzn_recon_race_assert(!empty($result['ok']), 'Worker failed: ' . $name . ' ' . (string)($result['error'] ?? ''));
}
dzn_recon_race_assert(($settlement['result']['processing_state'] ?? '') === 'accepted', 'The settlement worker must settle the obligation');
dzn_recon_race_assert(in_array((string)($refund['result']['processing_state'] ?? ''), array('accepted', 'deferred'), true), 'The concurrent refund must be accepted or durably deferred before settlement');

$settleObligation = (int)$fixture['settle_obligation_id'];
$settlements = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $settleObligation));
$refundEvidence = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund' ORDER BY id", $settleObligation)) ?: array();
dzn_recon_race_assert($settlements === 1, 'Concurrent settlement/refund must leave exactly one canonical settlement');
dzn_recon_race_assert(count($refundEvidence) === 1 && (string)$refundEvidence[0]->processing_state === 'accepted', 'Concurrent settlement/refund must leave exactly one accepted refund evidence row');
dzn_recon_race_assert((string)$refundEvidence[0]->reason_code === '', 'The accepted concurrent refund must not carry a deferred/rejected reason');
$balance = (new ManualRefundService())->refundBalance($settleObligation);
dzn_recon_race_assert((int)$balance['refunded_minor'] === (int)$fixture['refund_amount_minor'] && (int)$balance['remaining_minor'] === (int)$fixture['settled_amount_minor'] - (int)$fixture['refund_amount_minor'] && (int)$balance['over_refund_minor'] === 0, 'Concurrent settlement/refund must consume exactly one refund amount with no over-exposure');

$exposureObligation = (int)$fixture['exposure_obligation_id'];
$exposureRows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind IN ('refund','chargeback') ORDER BY id", $exposureObligation)) ?: array();
$accepted = array_values(array_filter($exposureRows, static fn($row): bool => (string)$row->processing_state === 'accepted'));
$overRows = array_values(array_filter($exposureRows, static fn($row): bool => (string)$row->processing_state === 'accepted' && in_array((string)$row->reason_code, array('refund_exceeds_settlement','chargeback_exceeds_settlement'), true)));
dzn_recon_race_assert(count($exposureRows) === 2 && count($accepted) === 2 && count($overRows) === 1, 'Concurrent verified over-exposure must retain both provider facts, with one flagged as over-exposure rather than authorizing a positive remainder');
dzn_recon_race_assert((int)$overRows[0]->amount_minor === (int)$fixture['exposure_amount_minor'], 'The over-exposure fact must carry its exact amount');
$exposureBalance = (new ManualRefundService())->refundBalance($exposureObligation);
dzn_recon_race_assert((int)$exposureBalance['consumed_minor'] === 2 * (int)$fixture['exposure_amount_minor'] && (int)$exposureBalance['remaining_minor'] === 0 && (int)$exposureBalance['over_refund_minor'] === 2 * (int)$fixture['exposure_amount_minor'] - (int)$fixture['settled_amount_minor'], 'Concurrent refund/chargeback over-exposure must be fully visible and leave zero available balance');
$manualRefusal = '';
try { (new ManualRefundService())->record(array('offer_uid' => (string)$fixture['exposure_offer_uid'], 'obligation_sequence' => 1, 'amount' => '1.00', 'evidence_reference' => 'RECON-RACE-MANUAL', 'refunded_on' => gmdate('Y-m-d')), 'recon-race-manual-' . bin2hex(random_bytes(4))); }
catch (\Throwable $error) { $manualRefusal = $error->getMessage(); }
dzn_recon_race_assert($manualRefusal === 'manual_refund_over_refund_detected', 'Over-exposure must block further manual refunds, got: ' . $manualRefusal);
echo "Financial reconciliation concurrency: PASS\n";
