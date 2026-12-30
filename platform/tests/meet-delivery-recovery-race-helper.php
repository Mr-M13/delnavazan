<?php
/**
 * Disposable child-process helper for the completion-only recovery race proof.
 *
 * Never a standalone test and never runs in production. The parent Meet attendance runtime pauses
 * a settlement actor at `dzn_phase_2a2p_before_settlement_convergence` or
 * `dzn_phase_2a2p_before_settlement_acknowledgement`, starts this helper on a second database
 * connection so it supersedes the already-recorded delivered outcome (with `review_required`, a
 * delivered successor, or a delivered successor plus completion), then lets the recovery or
 * settlement acknowledgement continue.
 */
if (getenv('DZN_DELIVERY_RECOVERY_RACE') !== 'worker'
    || getenv('DZN_WP_ROOT') === ''
    || getenv('DZN_DELIVERY_RACE_LESSON') === ''
    || getenv('DZN_DELIVERY_RACE_OUTCOME') === '') {
    fwrite(STDERR, "Meet delivery recovery race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if (!is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Meet delivery recovery race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Meet delivery recovery race helper is disposable-runtime only.\n");
    exit(1);
}
try {
    global $wpdb;
    $connectionId = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    $database = (string) $wpdb->get_var('SELECT DATABASE()');
    $userId = (int) getenv('DZN_DELIVERY_RACE_USER');
    if ($userId > 0) wp_set_current_user($userId);
    $lessonId = (int) getenv('DZN_DELIVERY_RACE_LESSON');
    $expectedOutcomeId = (int) getenv('DZN_DELIVERY_RACE_OUTCOME');
    $label = (string) getenv('DZN_DELIVERY_RACE_LABEL');
    $mode = (string) (getenv('DZN_DELIVERY_RACE_MODE') ?: 'review_required');
    $service = new \Delnavazan\Platform\Core\Application\CanonicalLessonDeliveryService();
    if ($mode === 'complete_replace_delivered') {
        $corrected = $service->correct(
            $lessonId,
            $expectedOutcomeId,
            array(
                'outcome_code' => 'delivered',
                'reason_code' => 'concurrent_completion_recovery_delivered_replacement',
                'evidence_channel' => 'authenticated_platform',
                'evidence_reference' => 'delivery-recovery-race-delivered-' . $label,
                'evidence_at' => gmdate('Y-m-d H:i:s'),
            ),
            'delivery-recovery-race-delivered-' . $label
        );
        $completed = (new \Delnavazan\Platform\Core\Application\CanonicalLessonAuthorityService())->complete(
            $lessonId,
            'authorised',
            array(
                'evidence_channel' => 'authenticated_platform',
                'evidence_reference' => 'delivery-recovery-race-complete-' . $label,
                'evidence_at' => gmdate('Y-m-d H:i:s'),
            ),
            'delivery-recovery-race-complete-' . $label
        );
        echo json_encode(array(
            'ok' => true,
            'connection_id' => $connectionId,
            'database' => $database,
            'outcome_id' => (int) ($corrected['outcome_id'] ?? 0),
            'operation' => $mode,
            'completion' => $completed,
        ));
    } elseif ($mode === 'replace_delivered') {
        $corrected = $service->correct(
            $lessonId,
            $expectedOutcomeId,
            array(
                'outcome_code' => 'delivered',
                'reason_code' => 'concurrent_acknowledgement_delivered_replacement',
                'evidence_channel' => 'authenticated_platform',
                'evidence_reference' => 'delivery-recovery-race-acknowledgement-' . $label,
                'evidence_at' => gmdate('Y-m-d H:i:s'),
            ),
            'delivery-recovery-race-acknowledgement-' . $label
        );
        echo json_encode(array(
            'ok' => true,
            'connection_id' => $connectionId,
            'database' => $database,
            'outcome_id' => (int) ($corrected['outcome_id'] ?? 0),
            'operation' => $mode,
        ));
    } else {
        $result = $service->correct(
            $lessonId,
            $expectedOutcomeId,
            array(
                'outcome_code' => 'review_required',
                'reason_code' => 'concurrent_completion_recovery_race',
                'evidence_channel' => 'authenticated_platform',
                'evidence_reference' => 'delivery-recovery-race-' . $label,
                'evidence_at' => gmdate('Y-m-d H:i:s'),
            ),
            'delivery-recovery-race-' . $label
        );
        echo json_encode(array(
            'ok' => true,
            'connection_id' => $connectionId,
            'database' => $database,
            'outcome_id' => (int) ($result['outcome_id'] ?? 0),
            'operation' => (string) ($result['operation'] ?? ''),
        ));
    }
} catch (Throwable $error) {
    echo json_encode(array('ok' => false, 'class' => get_class($error), 'error' => trim($error->getMessage())));
}
