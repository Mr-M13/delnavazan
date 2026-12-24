<?php
/**
 * Source contract for the completed Overview: exactly two sections — the attention inbox, which
 * opens with the live Academy snapshot (Introductions and Terms and classes, moved from the
 * Academy tab) rendered as KPI tiles with honest Unavailable/read-health states before the
 * grouped, record-level administrator work (including intro requests inside a Teacher acceptance
 * window), and the coverage clock — plus the workspaces those tasks open.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($expect): void {
    foreach ($needles as $needle) $expect(str_contains($source, $needle), $message . ': ' . $needle);
};
$notContains = static function (string $source, array $needles, string $message) use ($expect): void {
    foreach ($needles as $needle) $expect(!str_contains($source, $needle), $message . ': ' . $needle);
};

$shell = $read('src/Admin/Controller/AdminShellController.php');
$dashboard = $read('src/Admin/Controller/AcademyOperationsController.php');
$readService = $read('src/Core/Application/AcademyDashboardReadService.php');
$journey = $read('src/Core/Application/AcademyJourneyReadService.php');
$screenOptions = $read('src/Admin/AcademyDashboardScreen.php');
$menu = $read('src/Admin/Controller/Menu.php');
$screen = $read('src/Admin/Controller/ScreenController.php');
$attendance = $read('src/Core/Application/AdminAttendanceConfirmationService.php');
$classController = $read('src/Admin/Controller/AcademyClassOperationsController.php');
$enrolmentWorkspace = $read('src/Admin/Controller/EnrolmentWorkspaceController.php');
$css = $read('src/Admin/Assets/admin.css');
$bootstrap = $read('delnavazan-platform.php');

// Eight primary areas in the agreed order, and the approved brand asset.
foreach (array(
    "'overview' => ['Overview'",
    "'enrolments' => ['Enrolments'",
    "'students' => ['Students'",
    "'teachers' => ['Teachers'",
    "'notifications' => ['Notifications'",
    "'finance' => ['Finance'",
    "'crm' => ['CRM'",
    "'settings' => ['Settings'",
) as $tab) $expect(str_contains($shell, $tab), 'Missing primary area: ' . $tab);
$expect(8 === preg_match_all("/\\n        '([a-z]+)' => \\['(?:Overview|Enrolments|Students|Teachers|Notifications|Finance|CRM|Settings)'/", $shell), 'Exactly eight primary areas must be declared.');
$previousPosition = -1;
foreach (array("'overview' => ['Overview'", "'enrolments' => ['Enrolments'", "'students' => ['Students'", "'teachers' => ['Teachers'", "'notifications' => ['Notifications'", "'finance' => ['Finance'", "'crm' => ['CRM'", "'settings' => ['Settings'") as $entry) {
    $position = strpos($shell, $entry);
    $expect($position !== false && $position > $previousPosition, 'Primary navigation order is wrong at: ' . $entry);
    $previousPosition = $position;
}
$expect(!str_contains($shell, "'godmode' => ['God Mode', [\n"), 'God Mode must not be a primary destination.');
$contains($shell, array(
    "['Overview', 'dzn-academy-dashboard', 'dzn_view_booking_requests']",
    "['Enrolments', 'dzn-academy', Menu::ENROLMENT_WORKSPACE_CAP]",
    "'dzn-catalogue-workspace' => 'enrolments'",
    "get_theme_file_uri('assets/images/delnavazan-logo.png')",
), 'Enrolments must be one operational surface and Overview must use the approved logo.');
$expect(!str_contains($shell, 'dzn-enrolment-desk'), 'The retired Enrolment desk destination must be gone.');
$expect(!str_contains($shell, '<svg viewBox="0 0 24 24"'), 'The improvised dashboard SVG mark must be replaced by the approved logo.');
$contains($menu, array("['Overview', 'dzn_view_booking_requests', 'dzn-academy-dashboard'"), 'The registered Overview route must keep its page slug and capability.');
$contains($dashboard, array('<h1>Overview</h1>'), 'The visible page title must be Overview.');

// The Overview is an attention inbox plus the coverage clock, and nothing else.
$renderStart = strpos($dashboard, 'public static function screen()');
$renderEnd = strpos($dashboard, 'private static function pendingActions', $renderStart);
$render = substr($dashboard, $renderStart, $renderEnd - $renderStart);
$contains($render, array(
    "AcademyDashboardScreen::shows('actions')",
    'self::pendingActions($summary, $snapshot)',
    'self::coveragePanel()',
), 'Overview must render the attention inbox and the coverage clock.');
$expect(strpos($render, 'self::pendingActions($summary, $snapshot)') < strpos($render, 'self::coveragePanel()'), 'Needs Attention must render above the coverage clock.');
// The retired Overview renderers are gone, not merely unreferenced: no hero, KPI, pipeline,
// activity, journey, timetable or finance render path may remain in this controller.
$notContains($dashboard, array(
    'function hero(', 'function overviewCategories(', 'function quickActions(', 'function kpiCards(',
    'function pipelinePanel(', 'function activityPanel(', 'function journeyQueue(', 'function rescheduleQueue(',
    'function todayClasses(', 'function scheduledIntroClasses(', 'function classRow(', 'function classClock(',
    'function financePanel(', 'function manualFinanceSource(', 'function monthlyFinanceSource(',
    'self::hero(', 'self::quickActions(', 'self::kpiCards(', 'self::pipelinePanel(', 'self::activityPanel(',
    'self::journeyQueue(', 'self::todayClasses(', 'self::scheduledIntroClasses(', 'self::financePanel(',
    "shows('schedule')", "shows('finance')",
), 'Removed Overview sections must not render or survive as dead renderers.');
$contains($dashboard, array('Needs Attention', 'id="dzn-pending-work"', 'Intro class outcomes due', 'Post-intro enrolments needing attention', 'Payment webhooks refused'), 'The attention inbox must retain every administrator task it collects.');
$notContains($dashboard, array('Introductions booked', "'intro_booked'"), 'The Overview must not present the Introductions booked card; booked introductions stay in Enrolments.');
// The Overview opens with the live Academy snapshot inside the attention inbox: the Introductions
// and Terms and classes metrics moved from the Academy tab, drawn from AcademySnapshotReadService
// (never a second write path or a duplicated WordPress dashboard widget) and rendered as honest
// Unavailable/read-health states when a figure cannot be read.
$contains($dashboard, array(
    'private static function snapshotBand',
    'self::snapshotBand($snapshot)',
    'Academy snapshot',
    'AcademySnapshotReadService',
    'dzn-snapshot-band',
    'dzn-academy-snapshot',
    'dzn-academy-snapshot__card--intro',
    'dzn-academy-snapshot__card--terms',
    'dzn-kpi-grid',
    'dzn-kpi--restricted',
    'dzn-academy-metric__unavailable',
    'Unavailable',
    'dzn-academy-snapshot__health',
    'Active Intros',
    'Coordination needed',
    "Today's Intros",
    'Completed Intros',
    'Enrolled',
    'Not converted',
    'Conversion rate',
    'Active Terms',
    'Scheduled Classes',
    'Needs renewal (ending)',
    'Almost ending',
    'Closed / overdue',
    'Today: ',
    'Next 7 days: ',
    "\$snapshot['intros']",
    "\$snapshot['terms']",
), 'The Overview must open with the live Academy snapshot (Introductions and Terms and classes) moved from the Academy tab.');
$contains($css, array('.dzn-snapshot-band', '.dzn-kpi-grid', '.dzn-kpi', '.dzn-academy-snapshot'), 'The Academy snapshot needs its KPI band styling.');
$expect(!file_exists($root . '/src/Admin/Controller/AdminDashboardController.php'), 'The dead WordPress dashboard widget controller must be deleted, not merely unreferenced.');
$expect(!str_contains($dashboard, 'wp_add_dashboard_widget'), 'The Overview must not re-add a WordPress dashboard widget.');
$contains($dashboard, array(
    'introResponseQueue()',
    'introResponseRequests()',
    'Intro requests awaiting Teacher response',
    'pendingTeacherResponses(',
    'data-dzn-offer-deadline',
    'data-dzn-offer-countdown',
    'dzn-intro-response__offers',
    'offered_teacher_count',
), 'The attention inbox must carry the introductory requests still inside a Teacher acceptance window, with the remaining time and how many Teachers were offered.');
$attentionStart = strpos($dashboard, 'private static function pendingActions');
$attentionEnd = strpos($dashboard, 'private static function snapshotBand', $attentionStart);
$expect(str_contains(substr($dashboard, (int) $attentionStart, (int) $attentionEnd - (int) $attentionStart), 'self::introResponseQueue()'), 'Introductory requests awaiting a Teacher must render inside the attention inbox, not as a separate panel.');
$expect(str_contains(substr($dashboard, (int) $attentionStart, (int) $attentionEnd - (int) $attentionStart), 'self::snapshotBand($snapshot)'), 'The academy snapshot must render inside the attention inbox, not as a separate panel.');
$contains($dashboard, array(
    'private static function attentionAreas',
    "'learners' => 'Learners & bookings'",
    "'classes' => 'Classes & teaching'",
    "'finance' => 'Finance'",
    "'teachers' => 'Teachers & compliance'",
    "'platform' => 'Platform & operations'",
    'dzn-attention-group',
    'No administrator task is waiting',
    'Bookings awaiting coordination',
    'Identities awaiting review',
    'Service arrangements awaiting acceptance',
    'Accepted arrangements awaiting enrolment',
    'Enrolments awaiting a Teacher assignment',
    'Checkout payments awaiting an outcome',
    'Overdue payment obligations',
    'Refund reviews awaiting a decision',
    'Teacher statements open',
    'Lessons with pending payability',
    'Open finance exceptions',
    'Teacher profiles still in setup',
    'Notification delivery failures',
), 'Needs Attention must collect every administrator task and group it by operational area.');
$contains($css, array('.dzn-attention-group', '.dzn-attention-group__title'), 'The attention inbox needs grouped-area styling.');
$notContains($dashboard, array(
    'dzn-attention-summary',
    'dzn-attention-chip',
    'attentionStat',
    'Needs attention now',
), 'The Needs Attention summary section and its Open, Needs attention now and Waiting counters must be removed.');
$notContains($css, array('.dzn-attention-summary', '.dzn-attention-chip', '.dzn-attention-stat'), 'The removed attention summary must not keep styling.');
$contains($dashboard, array(
    'id="dzn-attention-',
    'dzn-attention-group__urgent',
    'dzn-action-card__more',
    'array_slice($details, 0, 3)',
), 'The attention inbox must stay compact: collapsible area groups and at most three record rows per card.');
$contains($css, array('.dzn-attention-group > summary', '.dzn-action-card__more', '.dzn-attention-group__description', '.dzn-attention-intro', '.dzn-intro-response'), 'The compact attention inbox needs its disclosure, category description and introductory-request styling.');
$contains($dashboard, array('dzn-action-card__details', "'learner_name'", "'requested_time'", "'source'", 'Open intro bookings', 'stageQueue((string) $stage, 5)', "'action' => 'Review acceptance'"), 'Every learner card must list the records it counts and open the section that resolves the missing link.');
$contains($journey, array('public function stageQueue', 'ELIGIBLE_SQL', 'stageSql($stage)', 'contact.full_name', 'booking_request_requested_times', 'Ready for final acceptance', 'active_candidates'), 'The stage queue must reuse the canonical eligible/stage predicates, the current contact snapshot and the acceptance readiness facts.');
$contains($dashboard, array('notificationAttention(', 'dzn-system-health', "'component' => 'notifications'", 'dzn-notifications', "'retry_exhausted'", "'stuck_lease'", "'orphan_outbox_row'", "'unregistered_intent'", 'Open notification diagnostics'), 'Notification failures must land on the diagnostics surface with one resolving path per failure class.');
$notContains($dashboard, array("'dzn-communications'", 'Open communications diagnostics'), 'Notification failures must not point at the legacy communications stub.');
$contains($screenOptions, array("'actions' => 'Needs Attention'", "'coverage' => 'Coverage Clock'"), 'Screen Options must describe the two retained sections.');
$expect(!str_contains($screenOptions, "'finance' => 'Finance snapshot'"), 'The finance snapshot is no longer an Overview section.');
$expect(!str_contains($screenOptions, "'schedule' =>"), 'The class schedule is no longer an Overview section.');

// Class decisions belong to Enrolment; the Overview only counts them and opens that workspace.
$contains($dashboard, array(
    "'area' => 'classes'",
    'classAttentionRows',
    'Integrity review needed',
    'Schedule needs review',
    'Ready to schedule',
    "'page' => 'dzn-enrolment-workspace'",
    "'page' => 'dzn-lesson'",
), 'The Overview must count unresolved class decisions and open the class workspace.');
$expect(!str_contains($dashboard, 'Mark attended') && !str_contains($dashboard, 'Change class time'), 'Attendance and time-change controls must not be repeated on the Overview.');

// Every Overview clock is Academy-dominant with the record's own timezone beneath it.
$contains($dashboard, array(
    'dualClock(',
    'academyTimezoneIdentifier(',
    'AcademyClock::identifier(',
    'zoneShortLabel(',
    'dzn-list__time-local',
), 'Overview clocks must render the Academy time as dominant and the record time as secondary.');
$contains($css, array('.dzn-list__time-local'), 'The secondary clock needs its own styling under the dominant Academy time.');
$notContains($dashboard, array('Next classes', 'Today and upcoming lessons from'), 'The Overview must not render a next/upcoming class list.');
$contains($attendance, array(
    "const CAPABILITY = 'dzn_manage_canonical_attendance_review'",
    "claim_kind' => 'attendance_claim'",
    "'adjudication' => 'settle_delivered'",
    'canonical attendance',
), 'Attendance confirmation must use the existing canonical attendance authority.');
$contains($classController, array('dzn_academy_mark_attended', 'dzn_academy_reschedule_class', 'CanonicalLessonScheduleService', 'AdminAttendanceConfirmationService'), 'Overview class actions need authenticated canonical HTTP boundaries.');
$contains($enrolmentWorkspace, array('EnrolmentWorkspaceView', 'AdministratorBookingMatchService', 'HistoricalEnrolmentImportService', 'CanonicalLessonScheduleService'), 'Enrolment must deliver the unified surface, guided match/import actions and manual standard class creation.');
$contains((string) file_get_contents($root . '/src/Admin/View/EnrolmentWorkspaceView.php'), array('conversion', 'Shared class action component', 'Create standard class', 'dzn-enrolment__pointer', 'Open Enrolments'), 'The Enrolment workspace must keep the create surface and the shared class actions, and must point at the Enrolments tab instead of repeating the queue.');
$expect(!file_exists($root . '/src/Admin/Controller/EnrolmentDeskController.php') && !file_exists($root . '/src/Admin/View/EnrolmentDeskView.php') && !file_exists($root . '/src/Admin/View/EnrolmentOverviewView.php'), 'The retired Enrolment desk screen must be deleted, not merely hidden.');
$contains((string) file_get_contents($root . '/src/Admin/View/AcademyTabView.php'), array('Create intro', 'Create class', 'Create Enrolment', 'Create instrument', 'Enrolments'), 'The Enrolments tab must expose the consolidated entry points without reimplementing their commands.');
$expect(str_contains($bootstrap, 'AcademyClassOperationsController::register()'), 'Class action controllers must be registered by the plugin bootstrap.');

// Finance work is owned by the Finance workspace; the Overview only opens it.
$notContains($dashboard, array(
    'Manual bookkeeping',
    'Iran Balance',
    'Australia Balance',
    'Monthly payment activity',
    'Students Paid',
    'Student Receipts',
    'Teacher Payments',
    'OperationalCashRule',
), 'The Overview must not repeat the finance snapshot.');
$contains($dashboard, array(
    "'page' => 'dzn-finance'",
    "'page' => 'dzn-finance-payability'",
    "'page' => 'dzn-finance-reconciliation'",
), 'Finance attention cards must open the Finance workspace that records the outcome.');

// Responsive visual layer retained and extended.
$contains($css, array('.dzn-attention-group', '@media (max-width: 782px)', '.dzn-intro-response'), 'The attention inbox and the intro bundle must remain responsive.');

/* The required source gate also executes the rendered Overview/diagnostics failure-honesty unit. */
(static function (): void { require __DIR__ . '/diagnostics-read-service-unit.php'; })();

echo "Admin Overview completion contract passed\n";
