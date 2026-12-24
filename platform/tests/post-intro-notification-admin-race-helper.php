<?php
/**
 * Child-process helper for the disposable post-intro notification administration race proof.
 *
 * Never a standalone test and never runs in production. The parent runtime starts it with
 * DZN_NOTIF_ADMIN_RACE=authority and DZN_WP_ROOT pointing at the disposable WordPress install.
 * It opens its own database connection through wp-load.php, then either invokes the real
 * PostIntroNotificationAdministrationService (resend/reminder) or holds the preparation row lock
 * and commits a Student decision so the parent can prove READ COMMITTED eligibility visibility.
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
if (!in_array($action, array('resend', 'reminder', 'hold_decision'), true) || $requestId < 1 || ($action !== 'hold_decision' && $key === '')) {
    fwrite(STDERR, "Post-intro notification race helper received incomplete context.\n");
    exit(1);
}
if ($barrier !== '') {
    $deadline = microtime(true) + 20.0;
    while (!is_file($barrier) && microtime(true) < $deadline) usleep(20000);
}
if ($action === 'hold_decision') {
    $locked = (string) getenv('DZN_RACE_LOCKED');
    $repository = new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository();
    $repository->begin();
    try {
        $preparation = $repository->preparationByBooking($requestId, true);
        if (!$preparation) throw new \RuntimeException('preparation_missing');
        if ($locked !== '') file_put_contents($locked, 'locked');
        usleep(1200000);
        global $wpdb;
        $updated = $wpdb->update(
            $wpdb->prefix . 'dzn_post_intro_preparations',
            array('student_action_at' => gmdate('Y-m-d H:i:s')),
            array('id' => (int) $preparation->id)
        );
        if ($updated !== 1) throw new \RuntimeException('decision_update_failed');
        $repository->commit();
        echo json_encode(array('state' => 'decision_committed'));
    } catch (\Throwable $error) {
        $repository->rollback();
        echo json_encode(array('error' => $error->getMessage()));
    }
    exit(0);
}
try {
    $service = new \Delnavazan\Platform\Core\Application\PostIntroNotificationAdministrationService();
    $result = $action === 'resend'
        ? $service->resendPaymentLink($requestId, $key)
        : $service->sendReminder($requestId, $key);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (\Throwable $error) {
    echo json_encode(array('error' => $error->getMessage()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
