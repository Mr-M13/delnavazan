<?php
/**
 * Disposable two-connection helper for the SMS error 114 recovery runtime regression.
 * Never runs in production; the parent runtime test supplies authority mode, a fresh
 * WordPress root and the reviewed recovery payload path from the mounted workspace.
 */
$mode = (string) getenv('DZN_SMS114_CHILD');
if (!in_array($mode, array('recover', 'mutate_lock'), true)) {
    fwrite(STDERR, "SMS 114 recovery helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
$payload = (string) getenv('DZN_SMS114_RECOVERY_PAYLOAD');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php') || $payload === '' || !is_file($payload)) {
    fwrite(STDERR, "SMS 114 recovery helper requires WordPress and the recovery payload.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "SMS 114 recovery helper is disposable-runtime only.\n");
    exit(1);
}
if (!defined('ABSPATH')) define('ABSPATH', rtrim($root, '/') . '/');
if (!defined('DZN_SMS114_LIBRARY_ONLY')) define('DZN_SMS114_LIBRARY_ONLY', true);
require_once $payload;

wp_set_current_user(1);
$resultFile = (string) getenv('DZN_SMS114_RESULT_FILE');
$readyFile = (string) getenv('DZN_SMS114_READY_FILE');

if ($mode === 'recover') {
    $fingerprint = (string) getenv('DZN_SMS114_FINGERPRINT');
    $backup = (string) getenv('DZN_SMS114_BACKUP');
    if ($fingerprint === '' || $backup === '' || $resultFile === '' || $readyFile === '') {
        fwrite(STDERR, "SMS 114 recovery helper received incomplete context.\n");
        exit(1);
    }
    file_put_contents($readyFile, 'ready');
    $started = microtime(true);
    try {
        $result = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'runtime-attestation', $fingerprint, $backup);
    } catch (Throwable $error) {
        $result = array('ok' => false, 'error' => $error->getMessage());
    }
    $result['elapsed'] = microtime(true) - $started;
    file_put_contents($resultFile, (string) wp_json_encode($result));
    exit(0);
}

// mutate_lock: hold the target row lock, mutate the authoritative evidence in the
// open transaction, signal readiness, keep the lock briefly while the parent starts
// recovery, then commit so the parent's locking reread must observe the change.
$table = (string) getenv('DZN_SMS114_LOCK_TABLE');
$id = (int) getenv('DZN_SMS114_LOCK_ID');
$mutation = (string) getenv('DZN_SMS114_MUTATION');
$allowedMutations = $table === 'rule' ? array('expiry', 'attempt_newer', 'hold') : array('student_ambiguous');
if (!in_array($table, array('rule', 'student'), true) || $id < 1 || !in_array($mutation, $allowedMutations, true) || $readyFile === '') {
    fwrite(STDERR, "SMS 114 mutation helper received incomplete context.\n");
    exit(1);
}
global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$now = gmdate('Y-m-d H:i:s');
$wpdb->query('START TRANSACTION');
try {
    if ($table === 'rule') {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}notification_rule_deliveries WHERE id=%d FOR UPDATE", $id), ARRAY_A);
        if (!is_array($row)) throw new RuntimeException('rule_delivery_missing');
        if ($mutation === 'expiry') {
            $updated = $wpdb->update($p . 'notification_rule_deliveries', array(
                'expires_at' => gmdate('Y-m-d H:i:s', time() - 60),
                'updated_at' => $now,
            ), array('id' => $id));
            if ($updated !== 1) throw new RuntimeException('expiry_mutation_failed');
        } elseif ($mutation === 'attempt_newer') {
            $attempt = $wpdb->insert($p . 'notification_rule_attempts', array(
                'delivery_id' => $id,
                'attempt_sequence' => (int) $row['attempt_count'] + 1,
                'channel' => 'sms',
                'state' => 'handed_off',
                'outcome_code' => null,
                'attempted_at' => $now,
                'finished_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            if ($attempt !== 1) throw new RuntimeException('attempt_mutation_failed');
        } elseif ($mutation !== 'hold') {
            throw new RuntimeException('unsupported_rule_mutation');
        }
    } else {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_student_notifications WHERE id=%d FOR UPDATE", $id), ARRAY_A);
        if (!is_array($row)) throw new RuntimeException('student_notification_missing');
        if ($mutation !== 'student_ambiguous') throw new RuntimeException('unsupported_student_mutation');
        $updated = $wpdb->update($p . 'booking_request_student_notifications', array(
            'last_error_code' => 'mobile_unknown_sms',
            'updated_at' => $now,
        ), array('id' => $id));
        if ($updated !== 1) throw new RuntimeException('student_ambiguity_mutation_failed');
    }
    file_put_contents($readyFile, 'ready');
    $holdUs = (int) getenv('DZN_SMS114_HOLD_US');
    if ($holdUs < 500000 || $holdUs > 10000000) $holdUs = 2000000;
    usleep($holdUs);
    $wpdb->query('COMMIT');
} catch (Throwable $error) {
    $wpdb->query('ROLLBACK');
    file_put_contents($readyFile, 'error:' . $error->getMessage());
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
exit(0);
