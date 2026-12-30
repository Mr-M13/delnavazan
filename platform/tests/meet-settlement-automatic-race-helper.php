<?php
/**
 * Disposable child-process helper for the two-connection automatic settlement race proofs.
 *
 * Never a standalone test and never runs in production. The child enters settlePending for the
 * exact automatic case, passes the automatic gate, pauses at before_settlement_convergence after
 * signalling the shared barrier, and resumes only when the parent releases it (once after the
 * winner publishes delivery truth before completion, and once after the winner acknowledges).
 */
if (getenv('DZN_SETTLEMENT_AUTOMATIC_RACE') !== 'worker'
    || getenv('DZN_WP_ROOT') === ''
    || getenv('DZN_SETTLEMENT_AUTOMATIC_CASE') === ''
    || getenv('DZN_SETTLEMENT_AUTOMATIC_BARRIER') === ''
    || getenv('DZN_SETTLEMENT_AUTOMATIC_RELEASE') === ''
    || getenv('DZN_SETTLEMENT_AUTOMATIC_DONE') === '') {
    fwrite(STDERR, "Meet settlement automatic race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if (!is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Meet settlement automatic race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Meet settlement automatic race helper is disposable-runtime only.\n");
    exit(1);
}
$done = (string) getenv('DZN_SETTLEMENT_AUTOMATIC_DONE');
try {
    global $wpdb;
    $connectionId = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    $database = (string) $wpdb->get_var('SELECT DATABASE()');
    $caseId = (int) getenv('DZN_SETTLEMENT_AUTOMATIC_CASE');
    $barrier = (string) getenv('DZN_SETTLEMENT_AUTOMATIC_BARRIER');
    $release = (string) getenv('DZN_SETTLEMENT_AUTOMATIC_RELEASE');
    $mode = (string) (getenv('DZN_SETTLEMENT_AUTOMATIC_MODE') ?: 'convergence');
    $completionBarrier = (string) getenv('DZN_SETTLEMENT_AUTOMATIC_COMPLETION_BARRIER');
    $completionRelease = (string) getenv('DZN_SETTLEMENT_AUTOMATIC_COMPLETION_RELEASE');
    $gatePassed = false;
    $completionPaused = false;
    add_action('dzn_phase_2a2p_before_settlement_convergence', function (int $lockedCaseId, int $lessonId) use ($caseId, $barrier, $release, &$gatePassed): void {
        if ($lockedCaseId !== $caseId || $gatePassed) {
            return;
        }
        $gatePassed = true;
        file_put_contents($barrier, (string) getmypid());
        $deadline = microtime(true) + 20.0;
        while (!is_file($release) && microtime(true) < $deadline) {
            usleep(25000);
        }
    }, 10, 2);
    if ($mode === 'completion' && $completionBarrier !== '' && $completionRelease !== '') {
        add_action('dzn_phase_2a2p_before_lesson_completion', function (int $lockedCaseId, int $lessonId, int $outcomeId) use ($caseId, $completionBarrier, $completionRelease, &$completionPaused): void {
            if ($lockedCaseId !== $caseId || $completionPaused) {
                return;
            }
            $completionPaused = true;
            file_put_contents($completionBarrier, (string) getmypid());
            $deadline = microtime(true) + 20.0;
            while (!is_file($completionRelease) && microtime(true) < $deadline) {
                usleep(25000);
            }
        }, 10, 3);
    }
    $result = \Delnavazan\Platform\Core\Application\CanonicalAttendanceSettlementSystemActor::run(
        fn () => (new \Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService())->settlePending($caseId)
    );
    echo json_encode(array(
        'ok' => true,
        'connection_id' => $connectionId,
        'database' => $database,
        'gate_passed' => $gatePassed,
        'completion_paused' => $completionPaused,
        'state' => (string) ($result['state'] ?? ''),
        'requires_review' => !empty($result['requires_review']),
        'already_settled' => !empty($result['already_settled']),
        'decision_id' => $result['decision_id'] ?? null,
        'settlement_outcome_id' => (int) ($result['settlement']['outcome_id'] ?? 0),
    ));
} catch (Throwable $error) {
    echo json_encode(array(
        'ok' => false,
        'class' => get_class($error),
        'error' => trim($error->getMessage()),
    ));
} finally {
    @file_put_contents($done, '1');
}
