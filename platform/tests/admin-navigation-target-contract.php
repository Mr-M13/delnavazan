<?php
/** Current six-area administration navigation and protected legacy-route contract. */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/src/Admin/Controller/' . $path);
$require = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$shell = $read('AdminShellController.php');
$menu = $read('Menu.php');
$general = $read('GeneralSettingsController.php');
$finance = $read('FinanceAdminController.php');

foreach (array('overview' => 'Overview', 'academy' => 'Academy', 'enrolment' => 'Enrolment', 'students' => 'Students', 'teachers' => 'Teachers', 'notifications' => 'Notifications', 'finance' => 'Finance', 'crm' => 'CRM', 'settings' => 'Settings') as $key => $label) {
    $require(str_contains($shell, "'{$key}' => ['{$label}'"), "Missing primary area {$label}");
}
$require(9 === preg_match_all("/\\n        '([a-z]+)' => \\['(?:Overview|Academy|Enrolment|Students|Teachers|Notifications|Finance|CRM|Settings)'/", $shell), 'Exactly nine primary areas are required');
$orderedAreas = array("'overview' => ['Overview'", "'academy' => ['Academy'", "'enrolment' => ['Enrolment'", "'students' => ['Students'", "'teachers' => ['Teachers'", "'notifications' => ['Notifications'", "'finance' => ['Finance'", "'crm' => ['CRM'", "'settings' => ['Settings'");
$previousArea = -1;
foreach ($orderedAreas as $areaEntry) {
    $areaPosition = strpos($shell, $areaEntry);
    $require($areaPosition !== false && $areaPosition > $previousArea, 'Primary navigation order must be Overview, Academy, Enrolment, Students, Teachers, Notifications, Finance, CRM, Settings');
    $previousArea = $areaPosition;
}
$require(str_contains($shell, "'godmode' => ['God Mode', ['dzn-god-mode']]"), 'God Mode must be a Settings section');
foreach (array(
    "['Overview', 'dzn-academy-dashboard', 'dzn_view_booking_requests']",
    "['Academy', 'dzn-academy', Menu::ENROLMENT_WORKSPACE_CAP]",
    "['Teachers', 'dzn-teachers-menu', Menu::TEACHER_OPERATIONS_CAP]",
    "['Directory', 'dzn-student', 'dzn_manage_students']",
    "['CRM', 'dzn-people', Menu::PEOPLE_DIRECTORY_CAP]",
    "['Enrolment', 'dzn-enrolment-desk', Menu::ENROLMENT_WORKSPACE_CAP]",
    "['Finance', 'dzn-finance', Menu::FINANCE_WORKSPACE_CAP, ['tab' => 'payments']]",
    "'general' => ['General'", "'access' => ['Roles'",
    "'courses' => ['Courses'", "['Courses', 'dzn-courses', 'dzn_manage_courses']",
    "'policy' => ['Policy'", "'notifications' => ['Notifications'",
    "'integrations' => ['Integrations'", "'diagnostics' => ['Diagnostics'",
    "'dzn-catalogue-workspace' => 'enrolment'",
) as $needle) $require(str_contains($shell, $needle), 'Missing current destination: ' . $needle);
$require(str_contains($menu, "['Courses', CourseSettingsController::CAPABILITY, CourseSettingsController::MENU_SLUG"), 'Courses Settings route must be registered with its capability and slug');
$require(str_contains($general, 'Backup and rollback'), 'General must own the read-only backup and rollback status card');
$require(str_contains($general, 'Site information') && !str_contains($general, 'dzn-catalogue-workspace'), 'General must be simplified and must not own catalogue management');
foreach (array('dzn-booking-requests','dzn-booking-request-coordination','dzn-enrolment','dzn-term','dzn-course','dzn-instrument','dzn-attendance-review','dzn-post-intro','dzn-recording-notices','dzn-core-dataset-readiness') as $slug) {
    $require(str_contains($menu . $shell . $read('RecordingNoticeAdminController.php'), $slug), 'Protected legacy route lost: ' . $slug);
}
foreach (array("self::TAB_PAYMENTS => 'Student payments'", "self::TAB_STATEMENTS => 'Teacher payments'", "self::TAB_LEDGER => 'Academy ledger'", "self::TAB_SETTINGS => 'Settings'") as $needle) {
    $require(str_contains($finance, $needle), 'Finance tab missing: ' . $needle);
}
$require(str_contains($shell, 'count($visible) <= 1') && str_contains($shell, 'renderSettingsNavigation'), 'Shared shell must suppress redundant subnavigation');

echo "Admin navigation target contract passed\n";
