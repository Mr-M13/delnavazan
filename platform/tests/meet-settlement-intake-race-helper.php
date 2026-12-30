<?php
/**
 * Disposable child-process helper for the provider-intake / settlement-acknowledgement lock-order proof.
 *
 * Never a standalone test and never runs in production. The parent pauses settlement
 * acknowledgement inside `dzn_phase_2a2p_before_settlement_acknowledgement`, starts this helper
 * on a second database connection to run an exact provider-evidence replay on the same occurrence,
 * waits until the helper holds the identity root + Lesson/schedule locks (its occurrence-locked
 * barrier), then lets the parent attempt acknowledgement while the helper is still holding those
 * locks. The helper is released shortly afterwards so it proceeds to the attendance case lock; a
 * case-first acknowledgement order deadlocks here, while the shared root -> Lesson/schedule -> case
 * order converges both transactions without duplicate decisions or commands.
 */
if (getenv('DZN_SETTLEMENT_INTAKE_RACE') !== 'worker'
    || getenv('DZN_WP_ROOT') === ''
    || getenv('DZN_SETTLEMENT_INTAKE_LESSON') === ''
    || getenv('DZN_SETTLEMENT_INTAKE_VERSION') === ''
    || getenv('DZN_SETTLEMENT_INTAKE_INPUT') === ''
    || getenv('DZN_SETTLEMENT_INTAKE_KEY') === ''
    || getenv('DZN_SETTLEMENT_INTAKE_BARRIER') === ''
    || getenv('DZN_SETTLEMENT_INTAKE_RELEASE') === '') {
    fwrite(STDERR, "Meet settlement intake race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if (!is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Meet settlement intake race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Meet settlement intake race helper is disposable-runtime only.\n");
    exit(1);
}
try {
    global $wpdb;
    $connectionId = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    $database = (string) $wpdb->get_var('SELECT DATABASE()');
    $lessonId = (int) getenv('DZN_SETTLEMENT_INTAKE_LESSON');
    $versionId = (int) getenv('DZN_SETTLEMENT_INTAKE_VERSION');
    $key = (string) getenv('DZN_SETTLEMENT_INTAKE_KEY');
    $inputPath = (string) getenv('DZN_SETTLEMENT_INTAKE_INPUT');
    $barrier = (string) getenv('DZN_SETTLEMENT_INTAKE_BARRIER');
    $release = (string) getenv('DZN_SETTLEMENT_INTAKE_RELEASE');
    $input = json_decode((string) file_get_contents($inputPath), true);
    if (!is_array($input)) {
        throw new RuntimeException('intake_race_input_invalid');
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
    $result = \Delnavazan\Platform\Core\Application\ProviderEvidenceSystemActor::run(
        fn() => (new \Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService())->ingestProviderEvidence($lessonId, $versionId, $input, $key)
    );
    echo json_encode(array(
        'ok' => true,
        'connection_id' => $connectionId,
        'database' => $database,
        'occurrence_locked' => $occurrenceLocked,
        'idempotent' => !empty($result['idempotent']),
        'state' => (string) ($result['state'] ?? ''),
        'case_id' => (int) ($result['case_id'] ?? 0),
    ));
} catch (Throwable $error) {
    echo json_encode(array('ok' => false, 'class' => get_class($error), 'error' => trim($error->getMessage())));
}
