<?php
/**
 * Child-process helper for the disposable Teacher role lock two-connection proof.
 *
 * Never a standalone test and never runs in production. The parent runtime starts it with
 * DZN_TEACHER_ROLE_RACE=authority and DZN_WP_ROOT pointing at the disposable WordPress install.
 * It opens its own WordPress/database connection, waits on a barrier file, then performs the
 * requested real lifecycle operation so the parent can race a relink against revocation/deletion.
 */
if (getenv('DZN_TEACHER_ROLE_RACE') !== 'authority') {
    fwrite(STDERR, "Teacher role race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Teacher role race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Teacher role race helper is disposable-runtime only.\n");
    exit(1);
}

$actor = max(1, (int) getenv('DZN_RACE_ACTOR'));
$action = (string) getenv('DZN_RACE_ACTION');
$teacherId = (int) getenv('DZN_RACE_TEACHER');
$userId = (int) getenv('DZN_RACE_USER');
$barrier = (string) getenv('DZN_RACE_START');
if (!in_array($action, array('offboard', 'reset'), true) || $teacherId < 1) {
    fwrite(STDERR, "Teacher role race helper received incomplete context.\n");
    exit(1);
}
if ($barrier !== '') {
    $deadline = microtime(true) + 20.0;
    while (!is_file($barrier) && microtime(true) < $deadline) usleep(20000);
}
wp_set_current_user($actor);
try {
    if ($action === 'offboard') {
        (new \Delnavazan\Platform\Core\Application\PrincipalInvitationService())->offboard($teacherId, 'runtime_role_race');
    } else {
        (new \Delnavazan\Platform\Core\Application\TeacherOnboardingLifecycleService())->resetOnboarding($teacherId, 'runtime_role_race');
    }
    echo json_encode(array('ok' => true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (\Throwable $error) {
    echo json_encode(array('ok' => false, 'error' => $error->getMessage()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
exit(0);
