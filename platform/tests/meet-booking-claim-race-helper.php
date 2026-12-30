<?php
/**
 * Disposable child-process helper for the booking claim mapping-boundary race proof.
 *
 * Never a standalone test and never runs in production. The parent pauses a booking claim
 * binding immediately before its mapping transaction, starts this helper on a second database
 * connection so it commits a confirmation-version change (simulating a reschedule), then lets
 * the parent transaction continue and revalidate the versioned claim.
 */
if (getenv('DZN_BOOKING_CLAIM_RACE') !== 'worker'
    || getenv('DZN_WP_ROOT') === ''
    || getenv('DZN_BOOKING_CLAIM_RACE_CONFIRMATION') === '') {
    fwrite(STDERR, "Meet booking claim race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if (!is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Meet booking claim race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Meet booking claim race helper is disposable-runtime only.\n");
    exit(1);
}
try {
    global $wpdb;
    $connectionId = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    $database = (string) $wpdb->get_var('SELECT DATABASE()');
    $confirmationId = (int) getenv('DZN_BOOKING_CLAIM_RACE_CONFIRMATION');
    $table = $wpdb->prefix . 'dzn_booking_request_confirmations';
    $updated = $wpdb->query($wpdb->prepare(
        "UPDATE {$table} SET version=version+1, updated_at=%s WHERE id=%d",
        gmdate('Y-m-d H:i:s'),
        $confirmationId
    ));
    if ($updated !== 1) {
        throw new RuntimeException('booking_confirmation_version_update_failed');
    }
    $version = (int) $wpdb->get_var($wpdb->prepare("SELECT version FROM {$table} WHERE id=%d", $confirmationId));
    echo json_encode(array(
        'ok' => true,
        'connection_id' => $connectionId,
        'database' => $database,
        'confirmation_id' => $confirmationId,
        'confirmation_version' => $version,
    ));
} catch (Throwable $error) {
    echo json_encode(array('ok' => false, 'class' => get_class($error), 'error' => trim($error->getMessage())));
}
