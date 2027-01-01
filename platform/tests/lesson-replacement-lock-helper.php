<?php
/**
 * Disposable lock helper for the lesson replacement/reschedule runtime proof.
 *
 * Holds one FOR UPDATE transaction (a reschedule proposal row, a Teacher scheduling root or a
 * Student scheduling root that performs a concurrent canonical release) while reporting explicit
 * transaction/lock/update/action/commit outcomes so the parent can prove that a Student decision
 * waited on the intended lock across the effective deadline or concurrent schedule change.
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
$kind = (string) (getenv('DZN_RACE_LOCK_KIND') ?: 'proposal');
$locked = (string) getenv('DZN_RACE_LOCKED');
$release = (string) getenv('DZN_RACE_RELEASE');
if ($locked === '' || ($kind !== 'student_rejection' && $release === '')) {
    fwrite(STDERR, "Lesson replacement lock helper received incomplete context.\n");
    exit(1);
}
global $wpdb;
if ($kind === 'student_rejection') {
    $studentId = (int) getenv('DZN_RACE_STUDENT_ID');
    $studentUserId = (int) getenv('DZN_RACE_ACTOR_USER_ID');
    $proposalUid = (string) getenv('DZN_RACE_PROPOSAL_UID');
    $decisionKey = (string) getenv('DZN_RACE_DECISION_KEY');
    if ($studentId < 1 || $studentUserId < 1 || $proposalUid === '' || $decisionKey === '') {
        echo json_encode(array('ok' => false, 'started_ok' => false, 'kind' => 'student_rejection', 'reached_lock_boundary' => false, 'error' => 'student_rejection_context_missing'));
        exit(1);
    }
    wp_set_current_user($studentUserId);
    $reached = false;
    $reachedAt = null;
    $lockBoundaryHook = static function () use (&$reached, &$reachedAt, $locked): void {
        if ($reached) return;
        $reached = true;
        $reachedAt = microtime(true);
        $payload = json_encode(array('pid' => getmypid(), 'kind' => 'student_rejection', 'hook' => 'dzn_reschedule_before_student_root_lock', 'reached_lock_boundary' => true, 'reached_at' => $reachedAt));
        $tmp = $locked . '.tmp';
        if (@file_put_contents($tmp, $payload) !== false) @rename($tmp, $locked);
    };
    add_action('dzn_reschedule_before_student_root_lock', $lockBoundaryHook, 10, 3);
    $startedAt = microtime(true);
    $error = null;
    $state = null;
    $result = null;
    try {
        $result = (new \Delnavazan\Platform\Core\Application\LessonRescheduleService())->decideForStudent($studentId, $proposalUid, 'reject', $decisionKey);
        $state = (string) ($result['state'] ?? '');
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
    $endedAt = microtime(true);
    remove_action('dzn_reschedule_before_student_root_lock', $lockBoundaryHook, 10);
    echo json_encode(array(
        'ok' => $reached,
        'started_ok' => true,
        'kind' => 'student_rejection',
        'reached_lock_boundary' => $reached,
        'reached_at' => $reachedAt,
        'started_at' => $startedAt,
        'ended_at' => $endedAt,
        'error' => $error,
        'state' => $state,
        'db_error' => $wpdb->last_error,
    ));
    exit($reached ? 0 : 1);
}
if ($kind === 'student_root_release') {
    $actorId = (int) getenv('DZN_RACE_ACTOR_USER_ID');
    if ($actorId < 1) $actorId = (int) get_option('dzn_reschedule_system_user_id', 0);
    if ($actorId > 0) wp_set_current_user($actorId);
}
$startedAt = microtime(true);
$started = $wpdb->query('START TRANSACTION');
if ($started === false) {
    echo json_encode(array('ok' => false, 'started_ok' => false, 'lock_ok' => false, 'commit_ok' => false, 'error' => 'transaction_start_failed', 'db_error' => $wpdb->last_error));
    exit(1);
}
$startedOk = true;
$updateOk = null;
$actionOk = null;
$actionError = null;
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
} elseif ($kind === 'student_root_release') {
    $studentId = (int) getenv('DZN_RACE_STUDENT_ID');
    $lessonId = (int) getenv('DZN_RACE_LESSON_ID');
    $versionId = (int) getenv('DZN_RACE_VERSION_ID');
    if ($studentId < 1 || $lessonId < 1 || $versionId < 1 || (int) get_current_user_id() < 1) {
        $wpdb->query('ROLLBACK');
        echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => false, 'commit_ok' => false, 'error' => 'student_release_context_missing'));
        exit(1);
    }
    $table = $wpdb->prefix . 'dzn_student_schedule_roots';
    $now = gmdate('Y-m-d H:i:s');
    $actorId = (int) get_current_user_id();
    $rootInsert = $wpdb->query($wpdb->prepare("INSERT INTO {$table}(student_id,created_at,created_by) VALUES(%d,%s,%d) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)", $studentId, $now, $actorId));
    if ($rootInsert === false) {
        $dbError = $wpdb->last_error;
        $wpdb->query('ROLLBACK');
        echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => false, 'commit_ok' => false, 'error' => 'student_root_insert_failed', 'db_error' => $dbError));
        exit(1);
    }
    $rootId = (int) $wpdb->insert_id;
    if ($rootId < 1) $rootId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE student_id=%d LIMIT 1", $studentId));
    $row = $rootId > 0 ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d FOR UPDATE", $rootId)) : null;
    if (!$row) {
        $dbError = $wpdb->last_error;
        $wpdb->query('ROLLBACK');
        echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => false, 'commit_ok' => false, 'error' => 'student_root_lock_failed', 'db_error' => $dbError));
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
$releaseObservedAt = microtime(true);
if ($kind === 'student_root_release' && !$timedOut) {
    try {
        $service = new \Delnavazan\Platform\Core\Application\CanonicalLessonScheduleService();
        $result = $service->releaseWithinTransaction($lessonId, array(
            'expected_schedule_version_id' => $versionId,
            'reason_code' => 'reschedule_runtime_concurrent_release',
            'evidence_channel' => 'staff_record',
            'evidence_reference' => 'reschedule-runtime-concurrent-release:' . $lessonId,
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'reschedule-runtime-concurrent-release-' . $lessonId);
        $actionOk = !empty($result['released']);
        if (!$actionOk) $actionError = 'release_not_confirmed';
    } catch (\Throwable $e) {
        $actionOk = false;
        $actionError = get_class($e) . ': ' . $e->getMessage();
    }
    if ($actionOk !== true) {
        $wpdb->query('ROLLBACK');
        echo json_encode(array('ok' => false, 'started_ok' => true, 'lock_ok' => $lockOk, 'update_ok' => $updateOk, 'action_ok' => false, 'action_error' => $actionError, 'commit_ok' => false, 'timed_out' => $timedOut, 'locked_at' => $lockedAt));
        exit(1);
    }
}
$commitStartedAt = microtime(true);
$committed = $wpdb->query('COMMIT');
$commitCompletedAt = microtime(true);
$commitOk = $committed !== false;
$dbError = $wpdb->last_error;
if (!$commitOk) $wpdb->query('ROLLBACK');
echo json_encode(array(
    'ok' => $commitOk && $startedOk && $lockOk && $updateOk !== false && ($kind !== 'student_root_release' || $actionOk === true),
    'started_ok' => $startedOk, 'lock_ok' => $lockOk, 'update_ok' => $updateOk, 'action_ok' => $actionOk,
    'action_error' => $actionError, 'commit_ok' => $commitOk,
    'timed_out' => $timedOut, 'locked_at' => $lockedAt, 'started_at' => $startedAt,
    'release_observed_at' => $releaseObservedAt, 'commit_started_at' => $commitStartedAt,
    'commit_completed_at' => $commitCompletedAt, 'released_at' => $commitCompletedAt,
    'expires_at' => $expiresAt, 'db_error' => $dbError,
));
exit($commitOk ? 0 : 1);
