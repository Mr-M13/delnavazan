<?php
/** One real database-backed settlement/refund or refund/chargeback race process. */
if (getenv('DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST') !== 'worker' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Financial reconciliation concurrency worker refused.\n"); exit(1);
}
use Delnavazan\Platform\Core\Application\CommercialPaymentService;
global $wpdb;
$fixture = get_option('dzn_financial_reconciliation_concurrency_fixture');
if (!is_array($fixture)) throw new RuntimeException('Financial reconciliation concurrency fixture required');
$start = (string)getenv('DZN_RECON_START_FILE');
$limit = microtime(true) + 30;
while ($start !== '' && !file_exists($start)) {
    if (microtime(true) > $limit) throw new RuntimeException('Financial reconciliation concurrency start barrier timed out');
    usleep(50000);
}
wp_set_current_user(1);
$scenario = (string)getenv('DZN_RECON_SCENARIO');
$role = (string)getenv('DZN_RECON_ROLE');
$suffix = (string)getenv('DZN_RECON_SUFFIX');
$out = array();
try {
    $payments = new CommercialPaymentService();
    if ($scenario === 'settlement_refund' && $role === 'settlement') {
        $result = $payments->ingest(array(
            'provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'recon-race-settle-success',
            'evidence_kind' => 'success', 'amount_minor' => (string)$fixture['settled_amount_minor'], 'currency' => (string)$fixture['currency'],
            'obligation_reference' => (string)$fixture['settle_offer_uid'] . ':1',
            'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'provider_evidence',
            'evidence_reference' => 'recon-race-settle-evidence', 'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'recon-race-settle-command-' . $suffix);
    } elseif ($scenario === 'settlement_refund' && $role === 'refund') {
        $result = $payments->ingest(array(
            'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_reference' => 're_' . $suffix,
            'evidence_kind' => 'refund', 'amount_minor' => (string)$fixture['refund_amount_minor'], 'currency' => (string)$fixture['currency'],
            'obligation_reference' => (string)$fixture['settle_offer_uid'] . ':1',
            'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'provider_evidence',
            'evidence_reference' => 'recon-race-refund-evidence-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'recon-race-refund-command-' . $suffix);
    } elseif ($scenario === 'refund_chargeback' && $role === 'refund') {
        $result = $payments->ingest(array(
            'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_reference' => 're_' . $suffix,
            'evidence_kind' => 'refund', 'amount_minor' => (string)$fixture['exposure_amount_minor'], 'currency' => (string)$fixture['currency'],
            'obligation_reference' => (string)$fixture['exposure_offer_uid'] . ':1',
            'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'provider_evidence',
            'evidence_reference' => 'recon-race-exposure-refund-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'recon-race-exposure-refund-command-' . $suffix);
    } elseif ($scenario === 'refund_chargeback' && $role === 'chargeback') {
        $result = $payments->ingest(array(
            'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_reference' => 'dp_' . $suffix,
            'evidence_kind' => 'chargeback', 'amount_minor' => (string)$fixture['exposure_amount_minor'], 'currency' => (string)$fixture['currency'],
            'obligation_reference' => (string)$fixture['exposure_offer_uid'] . ':1',
            'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'provider_evidence',
            'evidence_reference' => 'recon-race-exposure-chargeback-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'recon-race-exposure-chargeback-command-' . $suffix);
    } else {
        throw new RuntimeException('Unknown financial reconciliation concurrency role');
    }
    $out = array('ok' => true, 'scenario' => $scenario, 'role' => $role, 'result' => array_intersect_key($result, array_flip(array('processing_state', 'reason_code', 'evidence_id', 'evidence_kind', 'amount_minor', 'remaining_minor', 'rejected', 'deferred', 'idempotent'))));
} catch (\Throwable $error) {
    $out = array('ok' => false, 'scenario' => $scenario, 'role' => $role, 'error' => $error->getMessage());
}
$file = (string)getenv('DZN_RECON_RESULT_FILE');
if ($file === '') throw new RuntimeException('Financial reconciliation result file required');
file_put_contents($file, json_encode($out, JSON_UNESCAPED_SLASHES));
echo json_encode($out, JSON_UNESCAPED_SLASHES) . "\n";
