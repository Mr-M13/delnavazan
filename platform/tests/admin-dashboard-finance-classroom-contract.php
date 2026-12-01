<?php
/**
 * Source contract for the Overview boundary around Finance and classroom administration.
 *
 * The Overview is the attention inbox: it deep-links to the authority that completes the work
 * and never re-renders a money snapshot or the class workspace. This contract keeps both halves
 * of that boundary honest — the Overview really has no finance/classroom presentation left, and
 * the canonical finance and classroom authorities those links open still exist unchanged.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($expect): void {
    foreach ($needles as $needle) $expect(str_contains($source, $needle), $message . ': ' . $needle);
};
$absent = static function (string $source, array $needles, string $message) use ($expect): void {
    foreach ($needles as $needle) $expect(!str_contains($source, $needle), $message . ': ' . $needle);
};

$dashboard = $read('src/Admin/Controller/AcademyOperationsController.php');
$dashboardRead = $read('src/Core/Application/AcademyDashboardReadService.php');
$financeRead = $read('src/Core/Application/Finance/Read/FinanceAdminReadService.php');
$enrolmentView = $read('src/Admin/View/EnrolmentWorkspaceView.php');
$classOperations = $read('src/Admin/Controller/AcademyClassOperationsController.php');
$adminService = $read('src/Integrations/GoogleWorkspace/MeetAdministratorClassroomService.php');
$adminController = $read('src/Integrations/GoogleWorkspace/MeetAdministratorJoinController.php');
$css = $read('src/Admin/Assets/admin.css');
$js = $read('src/Admin/Assets/admin.js');

// Boundary: the Overview renders neither the finance snapshot nor the class workspace.
$absent($dashboard, array(
    'Manual bookkeeping',
    'Iran Balance',
    'Australia Balance',
    'Monthly payment activity',
    'Students Paid',
    'Student Receipts',
    'Teacher Payments',
    'OperationalCashRule',
    'net_financial_position',
    'overviewCategories',
    'dzn_admin_meet_class',
    'dzn_admin_classroom_meet',
    'data-dzn-copy',
    'data-dzn-meet-copy',
    'Mark attended',
    'Change class time',
), 'The Overview must not repeat the Finance snapshot or the class workspace.');
$contains($dashboard, array(
    "'page' => 'dzn-finance'",
    "'page' => 'dzn-finance-payability'",
    "'page' => 'dzn-finance-reconciliation'",
    "'page' => 'dzn-enrolment-workspace'",
    "'page' => 'dzn-lesson'",
), 'Every money and class task in the attention inbox must open the workspace that owns it.');

// Finance authority: the manual ledger and monthly Stripe activity stay independent.
$contains($dashboardRead, array(
    'OperationalCashReadService',
    'monthlyActivity',
    'teacherPaymentsThisMonth',
    'cashbook_available',
    'manual_accounts',
    'monthly_available',
), 'The dashboard read service must project the manual ledger and monthly Stripe activity independently.');
$contains($financeRead, array(
    'public function monthlyActivity',
    'public function teacherPaymentsThisMonth',
    "provider_key='stripe'",
    "evidence_kind='success'",
    "event_kind='payment_succeeded'",
    "event_type='payment_recorded'",
    'paid_students',
), 'Monthly finance must use canonical Stripe evidence and recorded statement settlements.');
$monthlyMethod = substr($financeRead, strpos($financeRead, 'public function monthlyActivity'));
$monthlyMethod = substr($monthlyMethod, 0, strpos($monthlyMethod, 'public function payments'));
$expect(strpos($monthlyMethod, 'checkout_sessions') === false, 'Monthly finance must not count checkout attempts.');
$expect(strpos($monthlyMethod, 'finance_cash_') === false, 'Monthly Stripe finance must not read the manual cashbook.');

// Classroom authority: the class workspace keeps the administrator action set.
$contains($enrolmentView, array(
    'dzn_admin_meet_class',
    'dzn_admin_classroom_meet',
    'data-dzn-copy',
    'data-dzn-meet-copy',
    'Copy Meet link',
    'dzn-class-actions',
), 'The Enrolment class workspace must expose administrator Meet, participant-copy and Meet-link controls.');
$contains($classOperations, array(
    "add_action('admin_post_dzn_academy_mark_attended'",
    "add_action('admin_post_dzn_academy_reschedule_class'",
    "check_admin_referer('dzn_academy_mark_attended')",
    "check_admin_referer('dzn_academy_reschedule_class')",
), 'Attendance and schedule changes must stay authenticated command handlers in the class workspace.');
$contains($adminService, array(
    'dzn_manage_lessons',
    'forLesson',
    'forBooking',
    'joinUriForLesson',
    'joinUriForBooking',
), 'The administrator classroom service must authorise and expose the central Meet classroom.');
$contains($adminController, array(
    'dzn_admin_meet_class',
    'MeetAdministratorClassroomService',
    "check_admin_referer('dzn_admin_meet_class')",
    'Referrer-Policy: no-referrer',
), 'Meet opening must be authenticated, nonce-protected and referrer-safe.');

// No privileged material is rendered by the Overview.
$expect(!str_contains($dashboard, 'api_secret') && !str_contains($dashboard, 'apiSecret'), 'The dashboard must not expose provider credentials.');
$expect(!str_contains($dashboard, 'livekit_token') && !str_contains($dashboard, 'AccessToken'), 'The dashboard must not render a permanent LiveKit token.');
$contains($css, array('.dzn-class-actions'), 'The class workspace needs its compact classroom action layout.');
$contains($js, array('data-dzn-copy', 'data-dzn-meet-copy', 'X-WP-Nonce', 'navigator.clipboard'), 'Copy controls must be real and nonce-protected.');

echo "Admin dashboard finance and classroom boundary contract passed\n";
