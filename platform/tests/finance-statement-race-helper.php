<?php
/**
 * Child-process helper for the FIN-014 two-connection statement payment race proof.
 *
 * Never a standalone test and never used in production. The parent disposable WordPress runtime
 * starts it with DZN_STATEMENT_RACE_ACTION=payment, DZN_WP_ROOT pointing at the disposable install,
 * the statement id, idempotency key and amount, plus a barrier file. Each child opens its own
 * database connection through wp-load.php and calls the real locked payment authority.
 */
if (getenv('DZN_STATEMENT_RACE_ACTION') !== 'payment') { fwrite(STDERR, "Statement race helper refused.\n"); exit(1); }
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) { fwrite(STDERR, "Statement race helper requires DZN_WP_ROOT.\n"); exit(1); }
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) { fwrite(STDERR, "Statement race helper is disposable-runtime only.\n"); exit(1); }

use Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementPaymentService;

$statementId = (int) getenv('DZN_STATEMENT_RACE_STATEMENT');
$key = (string) getenv('DZN_STATEMENT_RACE_KEY');
$amount = (int) getenv('DZN_STATEMENT_RACE_AMOUNT');
$barrier = (string) getenv('DZN_STATEMENT_RACE_BARRIER');
$paidAt = (string) getenv('DZN_STATEMENT_RACE_PAID_AT');
if ($paidAt === '') $paidAt = gmdate('Y-m-d H:i:s');
if ($statementId < 1 || $key === '' || $amount < 1 || $barrier === '') { fwrite(STDERR, "Statement race helper received incomplete context.\n"); exit(1); }
wp_set_current_user(1);
$deadline = microtime(true) + 20.0;
while (!is_file($barrier) && microtime(true) < $deadline) usleep(20000);
if (!is_file($barrier)) { echo json_encode(array('ok' => false, 'error' => 'barrier_timeout')); exit(0); }
try {
    $result = (new TeacherStatementPaymentService())->record($statementId, array(
        'paid_at' => $paidAt,
        'amount_minor' => $amount,
        'currency' => 'TOM',
        'method_code' => 'manual_bank_transfer',
        'evidence_channel' => 'authenticated_platform',
        'evidence_reference' => 'statement-race-' . $key,
        'reason' => 'operator_decision',
    ), $key);
    echo json_encode(array(
        'ok' => true,
        'state' => (string) ($result['state'] ?? ''),
        'idempotent' => !empty($result['idempotent']),
        'event_id' => (int) ($result['event_id'] ?? 0),
        'outstanding_minor' => (int) ($result['outstanding_minor'] ?? -1),
        'amount_minor' => (int) ($result['amount_minor'] ?? 0),
    ));
} catch (Throwable $error) {
    echo json_encode(array('ok' => false, 'error' => $error->getMessage()));
}
exit(0);
