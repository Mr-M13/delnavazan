<?php
/**
 * Disposable two-connection race helper for academy-owed replacement issuance.
 *
 * Boots the isolated WordPress stack from DZN_WP_ROOT, optionally holds the Student scheduling
 * root after it is acquired (worker 1 gate) and calls the canonical replacement service once.
 * Output is one JSON object; never used in production.
 */
if (getenv('DZN_OWED_REPLACEMENT_RACE') !== 'authority') {
    fwrite(STDERR, "Academy obligation replacement race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Academy obligation replacement race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Academy obligation replacement race helper is disposable-runtime only.\n");
    exit(1);
}
$actor = (int) (getenv('DZN_RACE_ACTOR_USER_ID') ?: 1);
if ($actor < 1) $actor = 1;
wp_set_current_user($actor);

$worker = (string) (getenv('DZN_OWED_REPLACEMENT_WORKER') ?: 'w1');
$gate = (string) (getenv('DZN_OWED_REPLACEMENT_GATE') ?: '');
$obligationId = (int) getenv('DZN_OWED_OBLIGATION_ID');
$key = (string) getenv('DZN_OWED_IDEMPOTENCY_KEY');
$input = array(
    'schedule_timezone' => (string) getenv('DZN_OWED_SCHEDULE_TIMEZONE'),
    'local_wall_date' => (string) getenv('DZN_OWED_LOCAL_WALL_DATE'),
    'local_wall_time' => (string) getenv('DZN_OWED_LOCAL_WALL_TIME'),
    'duration_minutes' => (int) (getenv('DZN_OWED_DURATION_MINUTES') ?: 1),
    'evidence_reference' => (string) getenv('DZN_OWED_EVIDENCE_REFERENCE'),
    'evidence_at' => (string) getenv('DZN_OWED_EVIDENCE_AT'),
    'evidence_channel' => 'staff_record',
);
if ($obligationId < 1 || $key === '' || $input['evidence_at'] === '') {
    echo json_encode(array('ok' => false, 'error' => 'race_context_missing', 'worker' => $worker));
    exit(1);
}
$startedAt = microtime(true);
if ($gate !== '' && is_dir($gate)) {
    file_put_contents($gate . '/' . $worker . '.started', json_encode(array('pid' => getmypid(), 'started_at' => $startedAt)));
}
$gateReachedAt = null;
if ($worker === 'w1' && $gate !== '' && is_dir($gate)) {
    $gateHook = static function (int $lockedObligationId, int $studentId) use ($gate, &$gateReachedAt): void {
        if ($gateReachedAt !== null) return;
        $gateReachedAt = microtime(true);
        $locked = $gate . '/w1.locked';
        @file_put_contents($locked . '.tmp', json_encode(array('pid' => getmypid(), 'gate_reached_at' => $gateReachedAt, 'obligation_id' => $lockedObligationId, 'student_id' => $studentId)));
        @rename($locked . '.tmp', $locked);
        for ($i = 0; $i < 3000 && !is_file($gate . '/release'); $i++) usleep(10000);
        if (!is_file($gate . '/release')) throw new RuntimeException('race_gate_timeout');
    };
    add_action('dzn_canonical_owed_replacement_after_student_root_lock', $gateHook, 10, 2);
}
$result = null;
$error = null;
try {
    $result = (new \Delnavazan\Platform\Core\Application\CanonicalAcademyObligationReplacementService())->issue($obligationId, $input, $key);
} catch (\Throwable $exception) {
    $error = array('class' => $exception::class, 'message' => $exception->getMessage());
}
if ($worker === 'w1' && $gate !== '' && is_dir($gate)) remove_all_actions('dzn_canonical_owed_replacement_after_student_root_lock');
$endedAt = microtime(true);
echo json_encode(array(
    'ok' => $error === null,
    'worker' => $worker,
    'result' => $result,
    'error' => $error,
    'started_at' => $startedAt,
    'ended_at' => $endedAt,
    'gate_reached_at' => $gateReachedAt,
));
exit(0);
