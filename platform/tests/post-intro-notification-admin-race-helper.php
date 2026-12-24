<?php
/**
 * Child-process helper for the disposable post-intro notification administration race proof.
 *
 * Never a standalone test and never runs in production. The parent runtime starts it with
 * DZN_NOTIF_ADMIN_RACE=authority and DZN_WP_ROOT pointing at the disposable WordPress install.
 * It opens its own database connection through wp-load.php, then either invokes the real
 * PostIntroNotificationAdministrationService (resend/reminder) or holds the preparation row lock
 * while committing a Student decision or verified purchase for the parent's blocking service call.
 */
if (getenv('DZN_NOTIF_ADMIN_RACE') !== 'authority') {
    fwrite(STDERR, "Post-intro notification race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Post-intro notification race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Post-intro notification race helper is disposable-runtime only.\n");
    exit(1);
}

wp_set_current_user(max(1, (int) getenv('DZN_RACE_ACTOR')));
$action = (string) getenv('DZN_RACE_ACTION');
$requestId = (int) getenv('DZN_RACE_REQUEST');
$key = (string) getenv('DZN_RACE_KEY');
$barrier = (string) getenv('DZN_RACE_START');
$writerActions = array('hold_decision', 'hold_payment');
if (!in_array($action, array_merge(array('resend', 'reminder'), $writerActions), true) || $requestId < 1 || (!in_array($action, $writerActions, true) && $key === '')) {
    fwrite(STDERR, "Post-intro notification race helper received incomplete context.\n");
    exit(1);
}
if ($barrier !== '') {
    $deadline = microtime(true) + 20.0;
    while (!is_file($barrier) && microtime(true) < $deadline) usleep(20000);
}
if (in_array($action, $writerActions, true)) {
    $locked = (string) getenv('DZN_RACE_LOCKED');
    global $wpdb;
    $repository = new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository();
    $repository->begin();
    try {
        $preparation = $repository->preparationByBooking($requestId, true);
        if (!$preparation) throw new \RuntimeException('preparation_missing');
        if ($locked !== '') file_put_contents($locked, 'locked');
        usleep(1200000);
        $now = gmdate('Y-m-d H:i:s');
        if ($action === 'hold_decision') {
            $updated = $wpdb->update(
                $wpdb->prefix . 'dzn_post_intro_preparations',
                array('student_action_at' => $now),
                array('id' => (int) $preparation->id)
            );
            if ($updated !== 1) throw new \RuntimeException('decision_update_failed');
            $repository->commit();
            echo json_encode(array('state' => 'decision_committed'));
        } else {
            $offerId = (int) ($preparation->offer_id ?? 0);
            if ($offerId < 1) throw new \RuntimeException('offer_missing');
            $offer = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}dzn_commercial_offers WHERE id=%d LIMIT 1", $offerId));
            if (!$offer) throw new \RuntimeException('offer_missing');
            $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_commercial_purchases WHERE offer_id=%d LIMIT 1", $offerId));
            if ($existing > 0) throw new \RuntimeException('purchase_exists');
            $inserted = $wpdb->insert($wpdb->prefix . 'dzn_commercial_purchases', array(
                'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
                'reference_code' => null,
                'offer_id' => $offerId,
                'beneficiary_student_id' => (int) $offer->beneficiary_student_id,
                'product_id' => (int) $offer->product_id,
                'currency' => (string) $offer->currency,
                'amount_minor' => (int) $offer->amount_due_minor,
                'plan_kind' => (string) $offer->plan_kind,
                'state' => 'active',
                'reconciliation_state' => 'reconciled',
                'accepted_at' => $now,
                'first_evidence_id' => 0,
                'purchase_version' => 1,
                'created_at' => $now,
                'created_by' => max(1, (int) getenv('DZN_RACE_ACTOR')),
                'updated_at' => $now,
                'updated_by' => max(1, (int) getenv('DZN_RACE_ACTOR')),
            ));
            if ($inserted !== 1) throw new \RuntimeException('purchase_insert_failed');
            $repository->commit();
            echo json_encode(array('state' => 'payment_committed'));
        }
    } catch (\Throwable $error) {
        $repository->rollback();
        echo json_encode(array('error' => $error->getMessage()));
    }
    exit(0);
}
$previousErrors = null;
if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'suppress_errors')) {
    $previousErrors = $wpdb->suppress_errors(true);
}
try {
    $service = new \Delnavazan\Platform\Core\Application\PostIntroNotificationAdministrationService();
    $result = $action === 'resend'
        ? $service->resendPaymentLink($requestId, $key)
        : $service->sendReminder($requestId, $key);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (\Throwable $error) {
    echo json_encode(array('error' => $error->getMessage()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} finally {
    if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'suppress_errors')) {
        $wpdb->suppress_errors($previousErrors);
    }
}
