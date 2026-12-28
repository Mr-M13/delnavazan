<?php
/**
 * Disposable child-process helper for concurrent Meet alert resolution proofs.
 *
 * Never a standalone test and never runs in production. The parent Meet attendance runtime starts two
 * copies with the same classroom/code/barrier so both connections race the atomic alert transition.
 */
if (getenv('DZN_ALERT_RACE_ROLE') === '' || getenv('DZN_WP_ROOT') === '' || getenv('DZN_ALERT_RACE_CLASSROOM') === '' || getenv('DZN_ALERT_RACE_CODE') === '') {
    fwrite(STDERR, "Meet alert race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if (!is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Meet alert race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Meet alert race helper is disposable-runtime only.\n");
    exit(1);
}
$barrier = (string) getenv('DZN_ALERT_RACE_START');
if ($barrier !== '') {
    $deadline = microtime(true) + 20.0;
    while (!is_file($barrier) && microtime(true) < $deadline) usleep(20000);
    if (!is_file($barrier)) throw new RuntimeException('meet_alert_race_barrier_timeout');
}
try {
    $service = new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAlertService();
    $service->resolve((int) getenv('DZN_ALERT_RACE_CLASSROOM'), (string) getenv('DZN_ALERT_RACE_CODE'));
    echo json_encode(array('ok' => true));
} catch (Throwable $error) {
    echo json_encode(array('ok' => false, 'error' => trim($error->getMessage())));
}
