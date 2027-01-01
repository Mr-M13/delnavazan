<?php
/**
 * Disposable lock helper for the lesson replacement/reschedule runtime proof.
 *
 * Holds one FOR UPDATE transaction (a reschedule proposal row or a Teacher scheduling root)
 * while reporting explicit transaction/lock/update/commit outcomes so the parent can prove that
 * a Student decision either waited on the row lock or waited on the canonical Teacher root
 * across the effective expiry deadline. Never used in production.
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
$kind = (string) (getenv('DZN_RACE_LOCK_KIND') ?: 'proposal');
$locked = (string) getenv('DZN_RACE_LOCKED');
$release = (string) getenv('DZN_RACE_RELEASE');
if ($locked === '' || $release === '') {
    fwrite(STDERR, "Lesson replacement lock helper received incomplete context.\n");
    exit(1);
}
global $wpdb;
$startedAt = microtime(true);
$started = $wpdb->query('START TRANSACTION');
if ($started === false) {
    echo json_encode(array('ok' => false, 'started_ok' => false, 'lock_ok' => false, 'commit_ok' => false, 'error' => 'transaction_start_failed', 'db_error' => $wpdb->last_error));
    exit(1);
}
$startedOk = true;
$updateOk = null;
$expiresAt = null;
$lockOk = false;
if ($kind === 'proposal') {
    $uid = (string) getenv('DZN_RACE_PROPOSAL_UID');
    if ($uid === '') {
        $wpdb->query('ROLLBACK');
        echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => false, 'commit_ok' => false, 'error' => 'proposal_uid_missing'));
        exit(1);
    }
    $table = $wpdb->prefix . 'dzn_lesson_reschedule_proposals';
    $row = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE uid=%s FOR UPDATE", $uid));
    if (!$row) {
        $dbError = $wpdb->last_error;
        $wpdb->query('ROLLBACK');
        echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => false, 'update_ok' => null, 'commit_ok' => false, 'error' => 'proposal_missing', 'db_error' => $dbError));
        exit(1);
    }
    $lockOk = true;
    $expiresSeconds = (int) getenv('DZN_RACE_SET_EXPIRES_SECONDS');
    if ($expiresSeconds > 0) {
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $expiresSeconds);
        $updated = $wpdb->query($wpdb->prepare("UPDATE {$table} SET expires_at=%s WHERE id=%d", $expiresAt, (int) $row->id));
        if ($updated === false) {
            $dbError = $wpdb->last_error;
            $wpdb->query('ROLLBACK');
            echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => true, 'update_ok' => false, 'commit_ok' => false, 'error' => 'expires_update_failed', 'db_error' => $dbError));
            exit(1);
        }
        $updateOk = true;
    }
} elseif ($kind === 'teacher_root') {
    $teacherId = (int) getenv('DZN_RACE_TEACHER_ID');
    if ($teacherId < 1) {
        $wpdb->query('ROLLBACK');
        echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => false, 'commit_ok' => false, 'error' => 'teacher_id_missing'));
        exit(1);
    }
    $table = $wpdb->prefix . 'dzn_teacher_schedule_roots';
    $row = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE teacher_id=%d FOR UPDATE", $teacherId));
    if (!$row) {
        $dbError = $wpdb->last_error;
        $wpdb->query('ROLLBACK');
        echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => false, 'commit_ok' => false, 'error' => 'teacher_root_missing', 'db_error' => $dbError));
        exit(1);
    }
    $lockOk = true;
} else {
    $wpdb->query('ROLLBACK');
    echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => false, 'commit_ok' => false, 'error' => 'lock_kind_invalid'));
    exit(1);
}
$lockedAt = microtime(true);
$marker = json_encode(array(
    'pid' => getmypid(), 'kind' => $kind, 'started_ok' => true, 'lock_ok' => true,
    'update_ok' => $updateOk, 'expires_at' => $expiresAt, 'locked_at' => $lockedAt,
));
$markerTemp = $locked . '.tmp';
if (@file_put_contents($markerTemp, $marker) === false || !@rename($markerTemp, $locked)) {
    @unlink($markerTemp);
    $wpdb->query('ROLLBACK');
    echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => $lockOk, 'update_ok' => $updateOk, 'commit_ok' => false, 'error' => 'marker_write_failed'));
    exit(1);
}
$deadline = microtime(true) + 25.0;
while (!is_file($release) && microtime(true) < $deadline) usleep(10000);
$timedOut = !is_file($release);
$releasedAt = microtime(true);
$committed = $wpdb->query('COMMIT');
$commitOk = $committed !== false;
$dbError = $wpdb->last_error;
if (!$commitOk) $wpdb->query('ROLLBACK');
echo json_encode(array(
    'ok' => $commitOk && $startedOk && $lockOk && $updateOk !== false,
    'started_ok' => $startedOk, 'lock_ok' => $lockOk, 'update_ok' => $updateOk, 'commit_ok' => $commitOk,
    'timed_out' => $timedOut, 'locked_at' => $lockedAt, 'started_at' => $startedAt,
    'released_at' => $releasedAt, 'expires_at' => $expiresAt, 'db_error' => $dbError,
));
exit($commitOk ? 0 : 1);
