<?php
/**
 * Disposable child-process helper for the settled-case reread boundary.
 *
 * Never a standalone test and never runs in production. It settles a pending case through the
 * canonical settlement actor and then supersedes the winning delivered outcome with either
 * review_required (dispute) or a successor delivered outcome (correct), simulating a concurrent
 * settlement + later delivery decision committed between the parent's initial state read and its
 * fresh settled-case recheck.
 */
if (getenv('DZN_SETTLEMENT_SUPERSEDE') !== 'worker'
    || !in_array(getenv('DZN_SETTLEMENT_SUPERSEDE_MODE'), array('review', 'delivered'), true)
    || getenv('DZN_WP_ROOT') === ''
    || getenv('DZN_SETTLEMENT_SUPERSEDE_CASE') === ''
    || getenv('DZN_SETTLEMENT_SUPERSEDE_LESSON') === ''
    || getenv('DZN_SETTLEMENT_SUPERSEDE_KEY') === '') {
    fwrite(STDERR, "Meet settlement supersede helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if (!is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Meet settlement supersede helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Meet settlement supersede helper is disposable-runtime only.\n");
    exit(1);
}
try {
    global $wpdb;
    $connectionId = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    $database = (string) $wpdb->get_var('SELECT DATABASE()');
    $mode = (string) getenv('DZN_SETTLEMENT_SUPERSEDE_MODE');
    $caseId = (int) getenv('DZN_SETTLEMENT_SUPERSEDE_CASE');
    $lessonId = (int) getenv('DZN_SETTLEMENT_SUPERSEDE_LESSON');
    $key = (string) getenv('DZN_SETTLEMENT_SUPERSEDE_KEY');
    $settled = \Delnavazan\Platform\Core\Application\CanonicalAttendanceSettlementSystemActor::run(
        fn() => (new \Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService())->settlePending($caseId)
    );
    if ((string) ($settled['state'] ?? '') !== 'settled') {
        throw new RuntimeException('settle_pending_did_not_converge');
    }
    $winningOutcomeId = (int) ($settled['settlement']['outcome_id'] ?? 0);
    if ($winningOutcomeId < 1) {
        throw new RuntimeException('winning_outcome_missing');
    }
    wp_set_current_user(1);
    $delivery = new \Delnavazan\Platform\Core\Application\CanonicalLessonDeliveryService();
    if ($mode === 'review') {
        $superseded = $delivery->dispute($lessonId, array(
            'reason_code' => 'synthetic_concurrent_superseding_review',
            'evidence_channel' => 'authenticated_platform',
            'evidence_reference' => 'settlement-supersede-review-' . $key,
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'settlement-supersede-review-' . $key);
        $operation = 'dispute_completion';
    } else {
        $superseded = $delivery->correct($lessonId, $winningOutcomeId, array(
            'outcome_code' => 'delivered',
            'reason_code' => 'synthetic_concurrent_superseding_delivered',
            'evidence_channel' => 'authenticated_platform',
            'evidence_reference' => 'settlement-supersede-delivered-' . $key,
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'settlement-supersede-delivered-' . $key);
        $operation = 'correct_outcome';
    }
    echo json_encode(array(
        'ok' => true,
        'connection_id' => $connectionId,
        'database' => $database,
        'mode' => $mode,
        'operation' => $operation,
        'winning_outcome_id' => $winningOutcomeId,
        'successor_outcome_id' => (int) ($superseded['outcome_id'] ?? 0),
        'case_state' => (string) ($settled['state'] ?? ''),
    ));
} catch (Throwable $error) {
    echo json_encode(array('ok' => false, 'class' => get_class($error), 'error' => trim($error->getMessage())));
}
