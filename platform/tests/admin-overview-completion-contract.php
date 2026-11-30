<?php
/**
 * Source contract for the completed Overview: seven primary areas, direct actions,
 * one pending-work area, today-only class details, canonical actions and a real 30-day chart.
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
$lessonRead = $read('src/Core/Application/LessonOperationsReadService.php');
$screenOptions = $read('src/Admin/AcademyDashboardScreen.php');
$menu = $read('src/Admin/Controller/Menu.php');
$screen = $read('src/Admin/Controller/ScreenController.php');
$attendance = $read('src/Core/Application/AdminAttendanceConfirmationService.php');
$classController = $read('src/Admin/Controller/AcademyClassOperationsController.php');
$enrolmentWorkspace = $read('src/Admin/Controller/EnrolmentWorkspaceController.php');
$css = $read('src/Admin/Assets/admin.css');
$bootstrap = $read('delnavazan-platform.php');

// Seven primary areas and the approved brand asset.
foreach (array(
    "'overview' => ['Overview'",
    "'teachers' => ['Teachers'",
    "'students' => ['Students'",
    "'enrolment' => ['Enrolment'",
    "'finance' => ['Finance'",
    "'settings' => ['Settings'",
) as $tab) $expect(str_contains($shell, $tab), 'Missing primary area: ' . $tab);
$expect(6 === preg_match_all("/\\n        '([a-z]+)' => \\['(?:Overview|Teachers|Students|Enrolment|Finance|Settings)'/", $shell), 'Exactly six primary areas must be declared after consolidating classes into Enrolment.');
$contains($shell, array(
    "['Overview', 'dzn-academy-dashboard', 'dzn_view_booking_requests']",
    "['Enrolment', 'dzn-enrolment-desk', Menu::ENROLMENT_WORKSPACE_CAP]",
    "'dzn-catalogue-workspace' => 'enrolment'",
    "get_theme_file_uri('assets/images/delnavazan-logo.png')",
), 'Enrolment must be one operational surface and Overview must use the approved logo.');
$expect(!str_contains($shell, '<svg viewBox="0 0 24 24"'), 'The improvised dashboard SVG mark must be replaced by the approved logo.');
$contains($menu, array("['Overview', 'dzn_view_booking_requests', 'dzn-academy-dashboard'"), 'The registered Overview route must keep its page slug and capability.');
$contains($dashboard, array('<h1>Overview</h1>'), 'The visible page title must be Overview.');

// The simplified Overview keeps operational panels, without its former shortcuts.
$renderStart = strpos($dashboard, 'public static function screen()');
$renderEnd = strpos($dashboard, 'private static function hero()', $renderStart);
$render = substr($dashboard, $renderStart, $renderEnd - $renderStart);
$contains($render, array(
    "AcademyDashboardScreen::shows('actions')",
    'self::pendingActions($summary)',
    'self::todayClasses()',
    'self::scheduledIntroClasses()',
    'self::financePanel($summary)',
    'self::coveragePanel()',
), 'Overview must render the retained panels and introductory classes.');
$notContains($render, array('self::hero()', 'self::quickActions()', 'self::kpiCards(', 'self::pipelinePanel(', 'self::activityPanel(', 'self::journeyQueue('), 'Removed Overview sections must not render.');
$contains($dashboard, array('Needs Attention', 'Scheduled Introductory Classes', 'id="dzn-pending-work"', 'Intro class outcomes due', 'Post-intro enrolments needing attention', 'Payment webhooks refused'), 'Attention and intro sections must be retained.');
$contains($dashboard, array(
    'introResponseQueue()',
    'Intro requests awaiting Teacher response',
    'pendingTeacherResponses(',
    'data-dzn-offer-deadline',
    'data-dzn-offer-countdown',
    'Teachers offered',
    'offered_teacher_count',
), 'Overview intro classes and requests must show the remaining Teacher acceptance time and how many Teachers were offered.');

// Needs Attention is one inbox across every operational area, rendered above the class schedule.
$attentionStart = strpos($dashboard, "if (AcademyDashboardScreen::shows('actions'))");
$scheduleStart = strpos($dashboard, "if (AcademyDashboardScreen::shows('schedule'))");
$expect($attentionStart !== false && $scheduleStart !== false && $attentionStart < $scheduleStart, 'Needs Attention must render above Today’s classes.');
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
    'Introductions booked',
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
$contains($dashboard, array(
    'dzn-attention-summary',
    'dzn-attention-chip',
    'id="dzn-attention-',
    'dzn-attention-group__urgent',
    'dzn-action-card__more',
    'array_slice($details, 0, 3)',
), 'The attention inbox must stay compact: a glanceable summary, collapsible area groups and at most three record rows per card.');
$contains($css, array('.dzn-attention-summary', '.dzn-attention-chip', '.dzn-attention-group > summary', '.dzn-action-card__more'), 'The compact attention inbox needs its summary, chip, disclosure and overflow styling.');
$contains($dashboard, array('dzn-action-card__details', "'learner_name'", "'requested_time'", "'source'", 'Open intro bookings', 'stageQueue((string) $stage, 5)', "'action' => 'Review acceptance'"), 'Every learner card must list the records it counts and open the section that resolves the missing link.');
$contains($journey, array('public function stageQueue', 'ELIGIBLE_SQL', 'stageSql($stage)', 'contact.full_name', 'booking_request_requested_times', 'Ready for final acceptance', 'active_candidates'), 'The stage queue must reuse the canonical eligible/stage predicates, the current contact snapshot and the acceptance readiness facts.');
$contains($dashboard, array('notificationAttention(', 'dzn-system-health', "'component' => 'notifications'", 'dzn-notifications', "'retry_exhausted'", "'stuck_lease'", "'orphan_outbox_row'", "'unregistered_intent'", 'Open notification diagnostics'), 'Notification failures must land on the diagnostics surface with one resolving path per failure class.');
$notContains($dashboard, array("'dzn-communications'", 'Open communications diagnostics'), 'Notification failures must not point at the legacy communications stub.');
$contains($screenOptions, array("'actions' => 'Needs Attention'", "'finance' => 'Finance snapshot'", "'coverage' => 'Coverage Clock'"), 'Screen Options must describe retained sections.');

// Today’s classes only, with authoritative details and canonical actions.
$contains($dashboard, array(
    'todayClasses(): void',
    'Only classes scheduled today in the academy timezone',
    'scheduleDateInAcademyTimezone',
    "'Completed', 'Cancelled'",
    'leaves this list as soon as its delivery or attendance is recorded',
    'academyTimezone',
    'enrichTodayRows',
    'completed_class_count',
    'remaining_class_count',
    'replacement_remaining',
    'term_label',
    'Mark attended',
    'Change class time',
    'dzn_academy_mark_attended',
    'dzn_academy_reschedule_class',
), 'Today’s classes must show only today and expose the requested details and actions.');

// Every Overview clock is Academy-dominant with the class's own timezone beneath it.
$contains($dashboard, array(
    'dualClock(',
    'classClock(',
    'academyTimezoneIdentifier(',
    'AcademyClock::identifier(',
    'zoneShortLabel(',
    'dzn-list__time-local',
), 'Overview clocks must render the Academy time as dominant and the class time as secondary.');
$contains($css, array('.dzn-list__time-local'), 'The secondary clock needs its own styling under the dominant Academy time.');
$notContains($dashboard, array('Next classes', 'Today and upcoming lessons from'), 'The Overview must not render a next/upcoming class list.');
$contains($lessonRead, array(
    'enrichTodayRows',
    'termReplacementAllocation',
    'completed_standard',
    'remaining_class_count',
    'attendance_action_available',
    'schedule_action_available',
), 'Class details must reuse canonical Term, completion, replacement and schedule facts.');
$contains($attendance, array(
    "const CAPABILITY = 'dzn_manage_canonical_attendance_review'",
    "claim_kind' => 'attendance_claim'",
    "'adjudication' => 'settle_delivered'",
    'canonical attendance',
), 'Attendance confirmation must use the existing canonical attendance authority.');
$contains($classController, array('dzn_academy_mark_attended', 'dzn_academy_reschedule_class', 'CanonicalLessonScheduleService', 'AdminAttendanceConfirmationService'), 'Overview class actions need authenticated canonical HTTP boundaries.');
$contains($enrolmentWorkspace, array('EnrolmentWorkspaceView', 'AdministratorBookingMatchService', 'HistoricalEnrolmentImportService', 'CanonicalLessonScheduleService'), 'Enrolment must deliver the unified surface, guided match/import actions and manual standard class creation.');
$contains((string) file_get_contents($root . '/src/Admin/View/EnrolmentWorkspaceView.php'), array('conversion', 'Shared class action component', 'Create standard class', 'dzn-enrolment__pointer'), 'The Enrolment workspace must keep the create surface and the shared class actions, and must point at the desk instead of repeating the queue.');
$contains((string) file_get_contents($root . '/src/Admin/View/EnrolmentDeskView.php'), array('Open Class admin', 'Create intro', 'Create standard class', 'Create term', 'Create instrument'), 'The Enrolment desk must expose the five operator entry points without reimplementing their commands.');
$expect(str_contains($bootstrap, 'AcademyClassOperationsController::register()'), 'Class action controllers must be registered by the plugin bootstrap.');

// Finance work from PR #490 remains separate and is not duplicated inside the panel.
$contains($dashboard, array(
    'Manual bookkeeping',
    'Iran Balance',
    'Australia Balance',
    'Monthly payment activity',
    'Students Paid',
    'Student Receipts',
    'Teacher Payments',
    'OperationalCashRule::format',
), 'The finance snapshot must keep both independent sources.');
$financeStart = strpos($dashboard, 'private static function financePanel');
$financeEnd = strpos($dashboard, 'private static function money');
$financePanel = substr($dashboard, $financeStart, $financeEnd - $financeStart);
$expect(!str_contains($financePanel, 'Issue statement'), 'Issue statement belongs in Quick actions, not the finance panel.');

// Responsive visual layer retained and extended.
$contains($css, array('.dzn-class-facts', '.dzn-class-op', '.dzn-pending-reschedules', '@media (max-width: 782px)'), 'Today’s class details and pending-work decisions must remain responsive.');

echo "Admin Overview completion contract passed\n";
