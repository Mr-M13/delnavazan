<?php
/**
 * Disposable lock helper for the lesson replacement/reschedule runtime proof.
 *
 * Holds a FOR UPDATE transaction on one reschedule proposal row so the parent can prove that a
 * Student decision acquires the row lock before evaluating the effective expiry deadline.
 * Never used in production.
 */
if (getenv('DZN_LESSON_REPLACEMENT_LOCK') !== 'authority') {
    fwrite(STDERR, "Lesson replacement lock helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Lesson replacement lock helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Lesson replacement lock helper is disposable-runtime only.\n");
    exit(1);
}
$uid = (string) getenv('DZN_RACE_PROPOSAL_UID');
$locked = (string) getenv('DZN_RACE_LOCKED');
$release = (string) getenv('DZN_RACE_RELEASE');
if ($uid === '' || $locked === '' || $release === '') {
    fwrite(STDERR, "Lesson replacement lock helper received incomplete context.\n");
    exit(1);
}
global $wpdb;
$table = $wpdb->prefix . 'dzn_lesson_reschedule_proposals';
$wpdb->query('START TRANSACTION');
$row = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE uid=%s FOR UPDATE", $uid));
if (!$row) {
    $wpdb->query('ROLLBACK');
    echo json_encode(array('ok' => false, 'error' => 'proposal_missing'));
    exit(0);
}
file_put_contents($locked, 'locked');
$deadline = microtime(true) + 25.0;
while (!is_file($release) && microtime(true) < $deadline) usleep(20000);
$wpdb->query('COMMIT');
echo json_encode(array('ok' => true));
exit(0);
