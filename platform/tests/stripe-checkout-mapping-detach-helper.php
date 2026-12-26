<?php
/**
 * Child-process helper for the Stripe E2E two-connection mapping-detach posting race.
 *
 * Never a standalone test and never runs in production. The parent runtime starts it while paused
 * after intake attribution and before immediate posting; it opens its own WordPress/DB connection,
 * commits the provider-object detach, and writes the completion marker the parent waits for.
 */
if (getenv('DZN_STRIPE_MAPPING_DETACH') !== 'authority') {
    fwrite(STDERR, "Stripe mapping-detach helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Stripe mapping-detach helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Stripe mapping-detach helper is disposable-runtime only.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentProviderObjectService;

$objectId = (int) getenv('DZN_CHILD_OBJECT_ID');
$key = (string) getenv('DZN_CHILD_KEY');
$doneFile = (string) getenv('DZN_CHILD_DONE');
$errorFile = (string) getenv('DZN_CHILD_ERROR');
if ($objectId < 1 || $key === '' || $doneFile === '' || $errorFile === '') {
    fwrite(STDERR, "Stripe mapping-detach helper received incomplete fixture context.\n");
    exit(1);
}
wp_set_current_user(1);
try {
    $result = (new PaymentProviderObjectService())->detach($objectId, array(
        'evidence_channel' => 'staff_record',
        'evidence_reference' => 'stripe-e2e-detach-race-' . $objectId,
        'evidence_at' => gmdate('Y-m-d H:i:s'),
    ), $key);
    if ((string) ($result['state'] ?? '') !== 'detached') {
        throw new RuntimeException('The provider-object detach did not commit');
    }
    file_put_contents($doneFile, 'detached');
} catch (\Throwable $error) {
    file_put_contents($errorFile, get_class($error) . ': ' . $error->getMessage());
    exit(1);
}
exit(0);
