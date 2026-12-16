<?php
/** Disposable render check for the create-only Enrolment page and its pointer to the Enrolments tab. */
if (getenv('DZN_ENROLMENT_RENDER_RUNTIME_TEST') !== 'local_only' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Enrolment workspace render test refused.\n");
    exit(1);
}
wp_set_current_user(1);
use Delnavazan\Platform\Admin\View\EnrolmentWorkspaceView;
use Delnavazan\Platform\Core\Application\EnrolmentWorkspaceReadService;

$read = new EnrolmentWorkspaceReadService();
ob_start();
EnrolmentWorkspaceView::dashboard($read, array());
$intro = (string) ob_get_clean();
$checks = array(
    '<h1>Enrolment records</h1>' => 'The create-only Enrolment page must render',
    'dzn-enrolment__pointer' => 'The page must point at the one Enrolments tab',
    'Open Enrolments' => 'The pointer must link to the Enrolments tab',
    'Create standard class' => 'Manual standard class creation must render',
    'Local start time' => 'Create intro must render the local start time field',
    'Local timezone (service area)' => 'Create intro must render the service-area timezone field',
    '<button class="button button-primary">Create</button>' => 'Create intro must use the single Create button',
    'data-dzn-open-dialog="dzn-create-intro"' => 'The intro action must open a dialog',
);
foreach ($checks as $needle => $message) {
    if (!str_contains($intro, $needle)) throw new RuntimeException($message . ': ' . $needle);
}
// The snapshot and offered-instruments panels must never return to the workspace.
foreach (array('Overview snapshot', 'Offered instruments', 'Class finder', 'Needs attention first') as $moved) {
    if (str_contains($intro, $moved)) throw new RuntimeException('The Enrolment page must not repeat the ledger panel: ' . $moved);
}
if (!str_contains($intro, 'admin.php?page=dzn-academy')) throw new RuntimeException('The workspace pointer must open the Enrolments tab.');
if (str_contains($intro, 'dzn-enrolment-desk')) throw new RuntimeException('The retired Enrolment desk route must not remain in the workspace.');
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

echo "Enrolment page render proof passed\n";
