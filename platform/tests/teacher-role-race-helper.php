<?php
/**
 * Child-process helper for the disposable Teacher role principal-lock proof.
 *
 * Never a standalone test and never runs in production. The parent runtime starts it with
 * DZN_TEACHER_ROLE_LOCK_HOLD=authority and DZN_WP_ROOT pointing at the disposable WordPress
 * install. It opens its own WordPress/database connection, acquires the same MySQL advisory
 * lock used by TeacherRoleAuthority for the requested WordPress user, signals the parent, and
 * holds the lock until the parent's releaser writes the release file.
 */
if (getenv('DZN_TEACHER_ROLE_LOCK_HOLD') !== 'authority') {
    fwrite(STDERR, "Teacher role lock helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Teacher role lock helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Teacher role lock helper is disposable-runtime only.\n");
    exit(1);
}
$userId = (int) getenv('DZN_RACE_USER');
$locked = (string) getenv('DZN_RACE_LOCKED');
$release = (string) getenv('DZN_RACE_RELEASE');
if ($userId < 1 || $locked === '' || $release === '') {
    fwrite(STDERR, "Teacher role lock helper received incomplete context.\n");
    exit(1);
}
global $wpdb;
$name = 'dzn_teacher_role_u_' . $userId;
$acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $name, 5));
if ((string) $acquired !== '1') {
    echo json_encode(array('ok' => false, 'error' => 'lock_not_acquired'));
    exit(0);
}
file_put_contents($locked, 'locked');
$deadline = microtime(true) + 30.0;
while (!is_file($release) && microtime(true) < $deadline) usleep(20000);
$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
echo json_encode(array('ok' => true));
exit(0);
