<?php
/**
 * Disposable child-process helper for the ORP-REM-045 read-only CLI key-material proof.
 *
 * Loads a fresh WordPress process and invokes the read-only lessonless-evidence report through the
 * same FinanceReconciliationService entry point as the WP-CLI command. Never a standalone test and
 * never runs in production.
 */

use Delnavazan\Platform\Core\Application\Finance\FinanceReconciliationService;

if (getenv('DZN_CM_KEYLESS_ACTION') !== 'lessonless_report' || getenv('DZN_WP_ROOT') === '') {
    fwrite(STDERR, "Finance CM keyless helper refused.\n");
    exit(1);
}
$root = rtrim((string) getenv('DZN_WP_ROOT'), '/');
if (!is_file($root . '/wp-load.php')) {
    fwrite(STDERR, "Finance CM keyless helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require $root . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Finance CM keyless helper is disposable-runtime only.\n");
    exit(1);
}
wp_set_current_user(1);
$exceptionId = (int) getenv('DZN_CM_KEYLESS_EXCEPTION');
$batchRunId = (int) getenv('DZN_CM_KEYLESS_BATCH_RUN');
$secret = get_site_option('secret_key');
$secretUsable = is_string($secret) && trim($secret) !== '' && $secret !== '0';
try {
    $evidence = (new FinanceReconciliationService())->lessonlessEvidence($exceptionId, $batchRunId, gmdate('Y-m-d H:i:s'));
    echo json_encode(array(
        'ok' => true,
        'result' => 'accepted',
        'digest' => (string) $evidence['evidence_digest'],
        'secret_key_present' => is_string($secret) && $secret !== '',
        'secret_key_usable' => $secretUsable,
    ));
} catch (\InvalidArgumentException $error) {
    echo json_encode(array(
        'ok' => true,
        'result' => 'refused',
        'message' => trim($error->getMessage()),
        'secret_key_present' => is_string($secret) && $secret !== '',
        'secret_key_usable' => $secretUsable,
    ));
} catch (\Throwable $error) {
    echo json_encode(array('ok' => false, 'error' => get_class($error) . ': ' . $error->getMessage()));
    exit(1);
}
