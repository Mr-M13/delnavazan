<?php
/**
 * Disposable child-process helper for the Phase-P review-writer / settlement-acknowledgement lock-order proof.
 *
 * Never a standalone test and never runs in production. The helper runs a real administrator
 * reassessment or adjudication on a second database connection, pauses after its durable-case
 * hydration acquires the identity root + Lesson/schedule/assignment locks and before it requests the
 * attendance case row, and lets the parent settlement acknowledgement contend on the same
 * occurrence. A case-first hydration deadlocks here; the shared root -> Lesson/schedule -> case
 * order converges both writers without duplicate settlement decisions or commands.
 */
if (getenv('DZN_SETTLEMENT_REVIEW_RACE') !== 'worker'
    || !in_array(getenv('DZN_SETTLEMENT_REVIEW_MODE'), array('reassess', 'adjudicate'), true)
    || getenv('DZN_WP_ROOT') === ''
    || getenv('DZN_SETTLEMENT_REVIEW_CASE') === ''
    || getenv('DZN_SETTLEMENT_REVIEW_LESSON') === ''
    || getenv('DZN_SETTLEMENT_REVIEW_VERSION') === ''
    || getenv('DZN_SETTLEMENT_REVIEW_EXPECTED') === ''
    || getenv('DZN_SETTLEMENT_REVIEW_KEY') === ''
    || getenv('DZN_SETTLEMENT_REVIEW_USER') === ''
    || getenv('DZN_SETTLEMENT_REVIEW_BARRIER') === ''
    || getenv('DZN_SETTLEMENT_REVIEW_RELEASE') === '') {
    fwrite(STDERR, "Meet settlement review race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if (!is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Meet settlement review race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Meet settlement review race helper is disposable-runtime only.\n");
    exit(1);
}
try {
    global $wpdb;
    $connectionId = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    $database = (string) $wpdb->get_var('SELECT DATABASE()');
    $mode = (string) getenv('DZN_SETTLEMENT_REVIEW_MODE');
    $caseId = (int) getenv('DZN_SETTLEMENT_REVIEW_CASE');
    $lessonId = (int) getenv('DZN_SETTLEMENT_REVIEW_LESSON');
    $versionId = (int) getenv('DZN_SETTLEMENT_REVIEW_VERSION');
    $expected = (int) getenv('DZN_SETTLEMENT_REVIEW_EXPECTED');
    $key = (string) getenv('DZN_SETTLEMENT_REVIEW_KEY');
    $userId = (int) getenv('DZN_SETTLEMENT_REVIEW_USER');
    $barrier = (string) getenv('DZN_SETTLEMENT_REVIEW_BARRIER');
    $release = (string) getenv('DZN_SETTLEMENT_REVIEW_RELEASE');
    if ($userId > 0) {
        wp_set_current_user($userId);
    }
    $occurrenceLocked = false;
    add_action('dzn_phase_2a2p_occurrence_locked', function (int $lockedLesson, int $lockedVersion) use ($lessonId, $versionId, $barrier, $release, &$occurrenceLocked): void {
        if ($occurrenceLocked || $lockedLesson !== $lessonId || $lockedVersion !== $versionId) {
            return;
        }
        $occurrenceLocked = true;
        file_put_contents($barrier, (string) getmypid());
        $deadline = microtime(true) + 20.0;
        while (!is_file($release) && microtime(true) < $deadline) {
            usleep(25000);
        }
    }, 10, 2);
    $intake = new \Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService();
    if ($mode === 'reassess') {
        $result = $intake->reassess($caseId, array('expected_case_version' => $expected), $key);
    } else {
        $result = $intake->adjudicate($caseId, array('adjudication' => 'settle_delivered', 'expected_case_version' => $expected), $key);
    }
    echo json_encode(array(
        'ok' => true,
        'connection_id' => $connectionId,
        'database' => $database,
        'occurrence_locked' => $occurrenceLocked,
        'mode' => $mode,
        'case_id' => $caseId,
        'state' => (string) ($result['state'] ?? ''),
    ));
} catch (Throwable $error) {
    echo json_encode(array('ok' => false, 'class' => get_class($error), 'error' => trim($error->getMessage())));
}
