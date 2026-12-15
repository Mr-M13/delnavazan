<?php
/** Disposable render check for the create-only Enrolment page and the Enrolment desk. */
if (getenv('DZN_ENROLMENT_RENDER_RUNTIME_TEST') !== 'local_only' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Enrolment workspace render test refused.\n");
    exit(1);
}
wp_set_current_user(1);
use Delnavazan\Platform\Admin\View\EnrolmentDeskView;
use Delnavazan\Platform\Admin\View\EnrolmentWorkspaceView;
use Delnavazan\Platform\Core\Application\EnrolmentWorkspaceReadService;

$read = new EnrolmentWorkspaceReadService();
ob_start();
EnrolmentWorkspaceView::dashboard($read, array());
$intro = (string) ob_get_clean();
$checks = array(
    '<h1>Enrolment records</h1>' => 'The create-only Enrolment page must render',
    'dzn-enrolment__pointer' => 'The page must point at the one Enrolment desk',
    'Open Enrolment desk' => 'The pointer must link to the desk',
    'Create standard class' => 'Manual standard class creation must render',
    'Local start time' => 'Create intro must render the local start time field',
    'Local timezone (service area)' => 'Create intro must render the service-area timezone field',
    '<button class="button button-primary">Create</button>' => 'Create intro must use the single Create button',
    'data-dzn-open-dialog="dzn-create-intro"' => 'The intro action must open a dialog',
);
foreach ($checks as $needle => $message) {
    if (!str_contains($intro, $needle)) throw new RuntimeException($message . ': ' . $needle);
}
// The snapshot, the public offer, the class history and the queue are one page now: the desk.
foreach (array('Overview snapshot', 'Offered instruments', 'Class finder', 'Needs attention first') as $moved) {
    if (str_contains($intro, $moved)) throw new RuntimeException('The Enrolment page must not repeat the desk panel: ' . $moved);
}

ob_start();
EnrolmentDeskView::index(array(array(
    'id' => 7,
    'request_id' => 7,
    'enrolment_id' => 55,
    'reference' => 'ENR-0055',
    'desk_origin' => 'Intro BR-0007',
    'learner_name' => 'Synthetic Learner',
    'instrument' => 'Piano',
    'desk_teacher' => 'Synthetic Teacher',
    'desk_when' => 'Tue 18:45 Europe/Berlin',
    'desk_status' => 'Active term · 7/12',
    'desk_next' => 'Open the progression',
    'desk_tone' => 'ok',
    'desk_href' => admin_url('admin.php?page=dzn-enrolment-desk&request_id=7'),
    'age_label' => '2 days',
    'progression' => array('label' => 'Intro BR-0007 → Active term ENR-0055 · 7/12'),
)), 1, null, array());
$desk = (string) ob_get_clean();
foreach (array(
    '<h1>Enrolment desk</h1>' => 'The desk list must render',
    'One person, one progression, one next action.' => 'The desk must state the one-progression rule',
    'dzn-enrolment__hero-actions' => 'The desk must carry the creation and Class admin buttons',
    'Open Class admin' => 'The desk must link to Class admin',
    'Create intro' => 'The desk must link to intro creation',
    'Create standard class' => 'The desk must link to standard class creation',
    'Create term' => 'The desk must link to term creation',
    'Create instrument' => 'The desk must link to instrument creation',
    '<tbody class="dzn-desk-group">' => 'The desk must group the queue by status',
    'ENR-0055' => 'The desk must show the enrolment reference of a converted progression',
    'Intro BR-0007' => 'The desk must name the introduction a progression came from',
    'Active term · 7/12' => 'The desk must show the live term progress',
) as $needle => $message) {
    if (!str_contains($desk, $needle)) throw new RuntimeException($message . ': ' . $needle);
}
if (str_contains($desk, 'Offered instruments')) throw new RuntimeException('The Enrolment desk must not render the offered instruments panel.');
if (str_contains($intro, '<nav class="nav-tab-wrapper dzn-enrolment__tabs"')) throw new RuntimeException('Enrolment must not render sub-tabs');
if (str_contains($intro, '>Enrolled classes</a>')) throw new RuntimeException('The old Enrolled classes tab is still rendered');
if (str_contains($intro, 'Enrolment administration')) throw new RuntimeException('The old Enrolment administration card text is still rendered');
if (str_contains($intro, 'Check this slot')) throw new RuntimeException('The separate preview/check action is still rendered');

ob_start();
dzn_theme_component('notification-banner', array('items' => array(array('id' => 7, 'title' => 'Synthetic notice', 'message' => 'Synthetic message', 'is_unread' => true, 'date' => 'today', 'link_url' => '')), 'actions' => array(), 'role' => 'student'));
$banner = (string) ob_get_clean();
if (!str_contains($banner, 'data-dzn-notification-banner') || !str_contains($banner, 'data-dzn-notification-close')) throw new RuntimeException('Notification banner did not render for an unread notification');
ob_start();
dzn_theme_component('notification-banner', array('items' => array(), 'actions' => array(), 'role' => 'student'));
$emptyBanner = trim((string) ob_get_clean());
if ($emptyBanner !== '') throw new RuntimeException('Notification banner rendered when no notification exists');

echo "Enrolment page and desk render proof passed\n";
