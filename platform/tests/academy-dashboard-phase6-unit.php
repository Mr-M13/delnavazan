<?php
/**
 * Phase 6 pure unit and permission-matrix harness for the Academy dashboard.
 *
 * Proves the capability predicates for every Academy action, the Inspect entry/section/related
 * matrix, DST and Brisbane/Tehran boundary arithmetic, read-health and failed-source honesty,
 * no false attendance / notification over-claim, and required-field / empty-state presentation
 * helpers without WordPress or MariaDB.
 */
$root = dirname(__DIR__);
require_once $root . '/src/Core/Application/BookingAvailabilityPolicy.php';
require_once $root . '/src/Core/Application/AcademyClock.php';
require_once $root . '/src/Core/Application/EmergencySuspensionPolicy.php';
require_once $root . '/src/Core/Application/EmergencySuspensionService.php';
require_once $root . '/src/Core/Application/CanonicalContinuationValidator.php';
require_once $root . '/src/Core/Application/CanonicalContinuationRule.php';
require_once $root . '/src/Core/Application/Finance/FinanceRefusalException.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourRule.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowDefinition.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourWindowResolver.php';
require_once $root . '/src/Core/Application/Finance/GoldenHourCalculator.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceRule.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceValidator.php';
require_once $root . '/src/Integrations/GoogleWorkspace/IntroAttendanceEvidenceService.php';
require_once $root . '/src/Core/Application/AcademySnapshotReadService.php';
require_once $root . '/src/Core/Application/AcademyTableSort.php';
require_once $root . '/src/Core/Application/AcademyTermProgress.php';
require_once $root . '/src/Core/Application/NotificationDeliveryStatusReadService.php';
require_once $root . '/src/Core/Application/AcademyClassDetailReadService.php';
require_once $root . '/src/Core/Application/AcademyTabReadService.php';
require_once $root . '/src/Core/Application/AcademyIntroCommandService.php';
require_once $root . '/src/Core/Application/AcademyQuickActionService.php';
require_once $root . '/src/Core/Application/AdminAttendanceConfirmationService.php';
require_once $root . '/src/Core/Application/AcademyClassCommandService.php';
require_once $root . '/src/Core/Application/CanonicalStandardClassCreationService.php';
require_once $root . '/src/Core/Application/CanonicalTermIdempotency.php';
require_once $root . '/src/Core/Infrastructure/Repository/CanonicalTermAuthorityRepository.php';
require_once $root . '/src/Core/Application/PermissionRegistry.php';
require_once $root . '/src/Core/Application/AccessRoleService.php';
require_once $root . '/src/Core/Application/Diagnostics/RecordDiagnosticsContext.php';
require_once $root . '/src/Core/Application/Diagnostics/RecordDiagnosticsReadService.php';
require_once $root . '/src/Core/Application/Diagnostics/RecordDiagnosticsReport.php';
require_once $root . '/src/Core/Application/Diagnostics/RecordDiagnosticsRedaction.php';
require_once $root . '/src/Admin/Controller/AcademyTabController.php';
require_once $root . '/src/Admin/Controller/SupportViewController.php';
require_once $root . '/src/Admin/View/AcademyTabView.php';

use Delnavazan\Platform\Core\Application\AcademyClock;
use Delnavazan\Platform\Core\Application\AcademyClassCommandService;
use Delnavazan\Platform\Core\Application\AcademyClassDetailReadService;
use Delnavazan\Platform\Core\Application\AcademyIntroCommandService;
use Delnavazan\Platform\Core\Application\AcademyQuickActionService;
use Delnavazan\Platform\Core\Application\AcademySnapshotReadService;
use Delnavazan\Platform\Core\Application\AcademyTabReadService;
use Delnavazan\Platform\Core\Application\AcademyTermProgress;
use Delnavazan\Platform\Core\Application\AdminAttendanceConfirmationService;
use Delnavazan\Platform\Core\Application\AccessRoleService;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsContext;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsReadService;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsReport;
use Delnavazan\Platform\Core\Application\NotificationDeliveryStatusReadService;
use Delnavazan\Platform\Core\Application\PermissionRegistry;
use Delnavazan\Platform\Integrations\GoogleWorkspace\IntroAttendanceEvidenceService;

if (!function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed {
        $stored = $GLOBALS['dzn_phase6_policy'] ?? null;
        return $name === 'dzn_booking_availability_policy' && is_array($stored) ? $stored : $default;
    }
}
if (!function_exists('wp_timezone_string')) {
    function wp_timezone_string(): string { return 'Europe/London'; }
}
if (!function_exists('current_user_can')) {
    function current_user_can(string $capability): bool {
        return in_array($capability, (array) ($GLOBALS['dzn_phase6_caps'] ?? array()), true);
    }
}
if (!function_exists('wp_salt')) {
    function wp_salt(string $scheme = 'auth'): string { return 'phase6-salt'; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $options = 0): string|false { return json_encode($data, $options); }
}
if (!function_exists('admin_url')) {
    function admin_url(string $path = ''): string { return 'https://example.test/wp-admin/' . $path; }
}
if (!function_exists('esc_url')) {
    function esc_url(string $url = ''): string { return htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_attr')) {
    function esc_attr(string $value = ''): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_html')) {
    function esc_html(string $value = ''): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('home_url')) {
    function home_url(string $path = ''): string { return 'https://example.test' . $path; }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id(): int { return 7; }
}

$expect = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$withCaps = static function (array $caps) use ($expect): void {
    $GLOBALS['dzn_phase6_caps'] = $caps;
};

// ---------------------------------------------------------------------------
// 1. Permission matrix: every Academy action uses its complete capability set.
// ---------------------------------------------------------------------------
$withCaps(array());
$ledgerReader = new AcademyTabReadService();
$expect(!AcademyIntroCommandService::canCancel() && !AcademyIntroCommandService::canOverride()
    && !AcademyIntroCommandService::canManualMatch() && !AcademyIntroCommandService::canStartEnrolment()
    && !AcademyIntroCommandService::canResendPaymentLink() && !AcademyIntroCommandService::canDeclineContinuation()
    && !AcademyIntroCommandService::canReopenContinuation(), 'No Academy intro action may grant with zero capabilities');
$expect(!AcademyClassCommandService::canMarkAbsent() && !AcademyClassCommandService::canCancelClass()
    && !AcademyClassCommandService::canRescheduleClass() && !AcademyClassCommandService::canChangeAttendance(), 'No Academy class action may grant with zero capabilities');
$expect(!AcademyQuickActionService::canCreateClass() && !AcademyQuickActionService::canCreateTerm()
    && !AcademyQuickActionService::canCreateInstrument(), 'No Academy quick action may grant with zero capabilities');
$expect(!AcademySnapshotReadService::canReadIntros() && !AcademySnapshotReadService::canReadTerms(), 'Snapshot reads must default deny');
$expect(!$ledgerReader->canReadIntros() && !$ledgerReader->canReadEnrolments(), 'Ledger reads must default deny');

$overrideCaps = AcademyIntroCommandService::OVERRIDE_CAPS;
$expect(count($overrideCaps) === 3, 'Total-override actions must require all three authorities');
$withCaps(array($overrideCaps[0], $overrideCaps[1]));
$expect(!AcademyIntroCommandService::canOverride(), 'Missing the schedule-override capability must not grant total override');
$withCaps($overrideCaps);
$expect(AcademyIntroCommandService::canOverride(), 'All three total-override capabilities must grant override');
$expect(AcademyIntroCommandService::canManualMatch(), 'Total override includes coordination and assent, so it also satisfies the manual-match authorities');
$withCaps(array('dzn_manage_booking_request_coordination', 'dzn_override_canonical_lesson_schedule_availability'));
$expect(AcademyIntroCommandService::canOverride() === false && AcademyIntroCommandService::canManualMatch() === false, 'The assent capability is required independently of coordination and schedule override');
$withCaps($overrideCaps);
$expect(!AcademyIntroCommandService::canStartEnrolment(), 'Total override alone must not grant start enrolment');

$withCaps(array('dzn_manage_booking_request_coordination'));
$expect(AcademyIntroCommandService::canCancel(), 'Coordination capability must grant cancellation');
$expect(!AcademyIntroCommandService::canOverride() && !AcademyIntroCommandService::canManualMatch(), 'Coordination alone must not grant total override or manual match');
$withCaps(array('dzn_manage_booking_request_coordination', 'dzn_manage_teacher_availability_assent'));
$expect(AcademyIntroCommandService::canManualMatch(), 'Coordination plus assent must grant manual match');
$expect(!AcademyIntroCommandService::canOverride(), 'Manual match must not require or imply the total schedule override');

$enrolmentCaps = AcademyIntroCommandService::ENROLMENT_CAPS;
$expect(count($enrolmentCaps) === 5, 'Starting an enrolment must require all five continuation/commercial authorities');
foreach ($enrolmentCaps as $missing) {
    $withCaps(array_values(array_diff($enrolmentCaps, array($missing))));
    $expect(!AcademyIntroCommandService::canStartEnrolment(), 'Start enrolment must fail without ' . $missing);
    $expect(!AcademyIntroCommandService::canReopenContinuation(), 'Reopen must use the same five authorities; missing ' . $missing);
}
$withCaps($enrolmentCaps);
$expect(AcademyIntroCommandService::canStartEnrolment() && AcademyIntroCommandService::canReopenContinuation(), 'All five enrolment capabilities must grant start and reopen');
$withCaps(array('dzn_manage_post_intro_automation'));
$expect(AcademyIntroCommandService::canResendPaymentLink(), 'Post-intro automation must grant payment link resend');
$withCaps(array('dzn_manage_canonical_continuation'));
$expect(AcademyIntroCommandService::canDeclineContinuation(), 'Canonical continuation authority must grant decline');

$withCaps(array(AcademyClassCommandService::CANCEL_CAP));
$expect(!AcademyClassCommandService::canCancelClass(), 'Lesson cancellation alone must not offer class cancel; release also requires the schedule authority');
$withCaps(array(AcademyClassCommandService::RESCHEDULE_CAP));
$expect(AcademyClassCommandService::canRescheduleClass(), 'Schedule authority must grant class reschedule');
$expect(!AcademyClassCommandService::canCancelClass(), 'Schedule authority alone must not grant class cancel');
$withCaps(array(AcademyClassCommandService::CANCEL_CAP, AcademyClassCommandService::RESCHEDULE_CAP));
$expect(AcademyClassCommandService::canCancelClass(), 'Both lesson and schedule authorities must grant class cancel');
$withCaps(array('dzn_manage_canonical_lesson_delivery'));
$expect(AcademyClassCommandService::canMarkAbsent(), 'Delivery authority must grant mark absent');
$withCaps(array(AdminAttendanceConfirmationService::CAPABILITY));
$expect(AcademyClassCommandService::canChangeAttendance(), 'Attendance review authority must grant change attendance');

foreach (AcademyQuickActionService::CLASS_CAPABILITIES as $missing) {
    $withCaps(array_values(array_diff(AcademyQuickActionService::CLASS_CAPABILITIES, array($missing))));
    $expect(!AcademyQuickActionService::canCreateClass(), 'Create class must fail without ' . $missing);
}
$withCaps(AcademyQuickActionService::CLASS_CAPABILITIES);
$expect(AcademyQuickActionService::canCreateClass(), 'Both class capabilities must grant create class');
$withCaps(array('dzn_manage_canonical_terms'));
$expect(AcademyQuickActionService::canCreateTerm(), 'Canonical Term authority must grant create Term');
foreach (AcademyQuickActionService::INSTRUMENT_CAPABILITIES as $missing) {
    $withCaps(array_values(array_diff(AcademyQuickActionService::INSTRUMENT_CAPABILITIES, array($missing))));
    $expect(!AcademyQuickActionService::canCreateInstrument(), 'Create instrument must fail without ' . $missing);
}
$withCaps(AcademyQuickActionService::INSTRUMENT_CAPABILITIES);
$expect(AcademyQuickActionService::canCreateInstrument(), 'All three catalogue capabilities must grant create instrument');

$withCaps(array('dzn_view_booking_requests'));
$expect(AcademySnapshotReadService::canReadIntros() && $ledgerReader->canReadIntros(), 'Booking request view must read intros in both ledger and snapshot');
$withCaps(array('dzn_use_enrolment_desk'));
$expect($ledgerReader->canReadIntros(), 'Enrolment desk capability must read the intro ledger');
$expect(!AcademySnapshotReadService::canReadIntros(), 'Snapshot conversion/intro metrics require booking-request view or coordination, not desk alone');
$expect($ledgerReader->canReadEnrolments(), 'Enrolment desk capability must read enrolments');
$withCaps(array('dzn_manage_enrolments'));
$expect($ledgerReader->canReadEnrolments() && AcademySnapshotReadService::canReadTerms(), 'Enrolment authority must read enrolments and Terms');
$withCaps(array('dzn_manage_canonical_terms'));
$expect(AcademySnapshotReadService::canReadTerms(), 'Canonical Term authority must read snapshot Terms');
$expect(!$ledgerReader->canReadEnrolments(), 'Canonical-only Term authority is not a ledger enrolment read grant');

// The delegated Academy coordinator template must carry both the attendance read and review
// capabilities so the Academy class evidence and Inspect attendance section are usable.
$coordinator = AccessRoleService::defaultRoles()['academy_coordinator']['permissions'];
$coordinatorCaps = PermissionRegistry::capabilitiesFor($coordinator);
$expect(in_array(AcademyClassDetailReadService::ATTENDANCE_CAP, $coordinatorCaps, true), 'Academy coordinator role must hold the attendance evidence read capability');
$expect(in_array(AdminAttendanceConfirmationService::CAPABILITY, $coordinatorCaps, true), 'Academy coordinator role must hold the attendance review capability');
$expect(AdminAttendanceConfirmationService::STATUSES === array('delivered','student_no_show','interruption','teacher_non_delivery','cancelled','review_required','record_no_change','reassess'), 'The attendance selector statuses must stay the controlled canonical set');
$attendanceView = PermissionRegistry::capabilitiesFor(array('classes.attendance.view'));
$expect(in_array('dzn_view_canonical_attendance_review', $attendanceView, true) && in_array('dzn_manage_canonical_attendance_review', $attendanceView, true), 'Read-and-decide attendance must project both the read and review capabilities');

// ---------------------------------------------------------------------------
// 2. Inspect entry/section/related navigation and copy permission matrix.
// ---------------------------------------------------------------------------
$withCaps(array());
$diagnostics = new RecordDiagnosticsReadService();
$expect(!$diagnostics->canOpen('lesson') && !$diagnostics->canOpen('term'), 'Inspect must deny without the base diagnostics capability');
$withCaps(array('dzn_view_diagnostics'));
$expect($diagnostics->canOpen('lesson') === false && $diagnostics->canOpen('term') === false, 'Base diagnostics capability alone must not open a record');
foreach (array('dzn_manage_lessons', 'dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules', 'dzn_manage_canonical_lesson_delivery', 'dzn_view_canonical_attendance_review') as $cap) {
    $withCaps(array('dzn_view_diagnostics', $cap));
    $expect($diagnostics->canOpen('lesson'), 'Lesson Inspect must open with base diagnostics + ' . $cap);
    $expect(!$diagnostics->canOpen('term'), 'Lesson-only record capability ' . $cap . ' must not open a Term');
}
foreach (array('dzn_manage_terms', 'dzn_manage_canonical_terms', 'dzn_manage_enrolments') as $cap) {
    $withCaps(array('dzn_view_diagnostics', $cap));
    $expect($diagnostics->canOpen('term'), 'Term Inspect must open with base diagnostics + ' . $cap);
    $expect(!$diagnostics->canOpen('lesson'), 'Term-only record capability ' . $cap . ' must not open a class');
}
$withCaps(array('dzn_view_diagnostics', 'dzn_use_enrolment_desk'));
$expect($diagnostics->canOpen('lesson') && $diagnostics->canOpen('term'), 'The shared Enrolment desk capability must open both Class and Term Inspect');
$withCaps(array('dzn_view_diagnostics', 'dzn_access_enrolment_workspace'));
$expect(!$diagnostics->canOpen('lesson') && !$diagnostics->canOpen('term'), 'The navigation-only Academy workspace meta cap must not widen record Inspect by itself');
$withCaps(array('dzn_view_diagnostics', 'dzn_manage_canonical_terms'));
$expect(!$diagnostics->canOpen('booking_request'), 'Phase 5/6 Inspect must not expose an out-of-scope booking_request record type');
$expect(!$diagnostics->canOpen('student'), 'Phase 5/6 Inspect must not expose an out-of-scope student record type');
try { $diagnostics->assertCanOpen('booking_request'); throw new RuntimeException('unsupported record type accepted'); }
catch (InvalidArgumentException $error) { $expect($error->getMessage() === 'record_type_not_supported', 'Unsupported record type must use the controlled refusal'); }
try { $diagnostics->assertCanOpen('lesson'); throw new RuntimeException('unauthorized record opened'); }
catch (RuntimeException $error) { $expect($error->getMessage() === 'Unauthorized', 'A missing entry/section capability must be refused'); }

$relatedMethod = new ReflectionMethod(RecordDiagnosticsReadService::class, 'classRelated');
$relatedMethod->setAccessible(true);
$termRelatedMethod = new ReflectionMethod(RecordDiagnosticsReadService::class, 'termRelated');
$termRelatedMethod->setAccessible(true);
$lesson = array('id' => 501, 'term_id' => 7, 'enrolment_id' => 70, 'student_id' => 71, 'teacher_id' => 72, 'course_id' => 73);
$enrolment = (object) array('id' => 70, 'reference_code' => 'ENR-70', 'student_id' => 71, 'teacher_id' => 72, 'course_id' => 73);
$term = (object) array('id' => 7, 'reference_code' => 'DZN-TRM-7', 'enrolment_id' => 70);
$student = (object) array('id' => 71, 'display_name' => 'Synthetic Student');
$teacher = (object) array('id' => 72, 'display_name' => 'Synthetic Teacher');
$course = (object) array('id' => 73, 'name_en' => 'Synthetic Course');
$byKind = static function (array $rows): array {
    $map = array();
    foreach ($rows as $row) $map[(string) ($row['kind'] ?? '')] = $row;
    return $map;
};

$withCaps(array('dzn_view_diagnostics', 'dzn_view_canonical_attendance_review'));
$viewOnly = $byKind($relatedMethod->invoke($diagnostics, $lesson, $enrolment, $term, $student, $teacher, $course));
$expect(isset($viewOnly['attendance']) && $viewOnly['attendance']['permitted'] === false && $viewOnly['attendance']['url'] === '', 'Attendance-view-only must not receive a link to the manage-only attendance review route');
$expect($viewOnly['attendance']['reason'] === 'dzn_manage_canonical_attendance_review', 'The restricted attendance link must name the route capability');
$expect(isset($viewOnly['student']) && $viewOnly['student']['permitted'] === false && $viewOnly['student']['value'] === 'Synthetic Student', 'A related record without its read capability must show no link but keep its reference value');
$withCaps(array(
    'dzn_view_diagnostics', 'dzn_manage_canonical_attendance_review', 'dzn_manage_terms', 'dzn_manage_enrolments',
    'dzn_manage_students', 'dzn_manage_teachers', 'dzn_manage_courses', 'dzn_view_notification_authority', 'dzn_manage_lessons',
));
$allRelated = $byKind($relatedMethod->invoke($diagnostics, $lesson, $enrolment, $term, $student, $teacher, $course));
foreach (array('term', 'enrolment', 'student', 'teacher', 'course', 'attendance', 'notifications') as $kind) {
    $expect(!empty($allRelated[$kind]['permitted']) && str_contains((string) ($allRelated[$kind]['url'] ?? ''), 'admin.php?page='), 'A permitted related record must expose its route: ' . $kind);
}
$expect($allRelated['attendance']['url'] === 'admin.php?page=dzn-attendance-review', 'Attendance review link must target the attendance route');
$expect(str_contains($allRelated['notifications']['url'], 'subject=lesson&subject_id=501'), 'Notification register link must be scoped to this exact lesson');

$lessons = array(
    array('lesson_id' => 501, 'sequence' => 1, 'reference' => 'DZN-LSN-501'),
    array('lesson_id' => 502, 'sequence' => 2, 'reference' => 'DZN-LSN-502'),
);
$withCaps(array('dzn_view_diagnostics', 'dzn_view_canonical_attendance_review', 'dzn_manage_canonical_lessons'));
$canonicalOnly = $termRelatedMethod->invoke($diagnostics, (array) $term, $enrolment, $student, $teacher, $course, $lessons);
$lessonRows = array_values(array_filter($canonicalOnly, static fn(array $row): bool => ($row['kind'] ?? '') === 'lesson'));
$expect(count($lessonRows) === 1 && $lessonRows[0]['permitted'] === false && $lessonRows[0]['url'] === '', 'Canonical-lesson capability alone must not link to the legacy Classes route');
$expect(($lessonRows[0]['reason'] ?? '') === 'dzn_manage_lessons', 'The restricted class link must name the Classes route capability');
$withCaps(array('dzn_view_diagnostics', 'dzn_manage_lessons'));
$withLessons = $termRelatedMethod->invoke($diagnostics, (array) $term, $enrolment, $student, $teacher, $course, $lessons);
$permittedLessons = array_values(array_filter($withLessons, static fn(array $row): bool => ($row['kind'] ?? '') === 'lesson' && !empty($row['permitted'])));
$expect(count($permittedLessons) === 2 && $permittedLessons[0]['url'] === 'admin.php?page=dzn-lesson&id=501', 'The Classes route capability must expose exact lesson links');

$withCaps(array('dzn_view_diagnostics', 'dzn_manage_terms'));
$context = RecordDiagnosticsContext::issue('lesson', 501, 'academy', 7, 'phase6-salt', 1000);
$expect(RecordDiagnosticsContext::verify($context, 'lesson', 501, 7, 'phase6-salt', 1001) === 'academy', 'A signed Inspect context must verify the exact record and actor');
foreach (array(
    array($context, 'lesson', 502, 7, 1001, 'different record id'),
    array($context, 'term', 501, 7, 1001, 'different record type'),
    array($context, 'lesson', 501, 8, 1001, 'different actor'),
    array($context, 'lesson', 501, 7, 90000, 'expired context'),
) as [$token, $type, $id, $user, $at, $label]) {
    $expect(RecordDiagnosticsContext::verify($token, $type, $id, $user, 'phase6-salt', $at) === null, 'A signed context must fail closed for a ' . $label);
}
$tampered = substr($context, 0, -1) . (str_ends_with($context, 'a') ? 'b' : 'a');
$expect(RecordDiagnosticsContext::verify($tampered, 'lesson', 501, 7, 'phase6-salt', 1001) === null, 'A tampered signed context must fail closed');

$markdown = RecordDiagnosticsReport::markdown(array(
    'identity' => array('type_label' => 'Term', 'title' => 'DZN-TRM-7', 'record_model' => 'canonical_enrolment_term_v1', 'state_label' => 'Current'),
    'findings' => array(),
    'state' => array('notes' => 'Operator view'),
    'expected_actual' => array(),
    'timeline' => array(),
    'related' => array(),
    'sources' => array(),
    'omitted_sections' => array('Funding evidence', 'Protected capacity evidence'),
    'read_at' => '2026-12-14 09:00:00',
), 'Term DZN-TRM-7 contact analyst@example.test token=supersecret');
$expect(str_contains($markdown, '## Sections omitted') && str_contains($markdown, 'Funding evidence') && str_contains($markdown, 'Protected capacity evidence'), 'A copied report must name restricted sections rather than silently omit them');
$expect(!str_contains($markdown, 'analyst@example.test') && !str_contains($markdown, 'supersecret'), 'A copied report must redact the issue description');
$expect(str_contains($markdown, 'No finding was produced. This is not a healthy result.'), 'An empty finding list must never read as healthy');

// ---------------------------------------------------------------------------
// 3. Timezone boundaries and DST calendar arithmetic.
// ---------------------------------------------------------------------------
$GLOBALS['dzn_phase6_policy'] = array('academy_timezone' => 'Australia/Brisbane');
AcademyClock::reset();
$instant = new DateTimeImmutable('2026-12-12 18:00:00', new DateTimeZone('UTC'));
$clocks = AcademySnapshotReadService::clockCards($instant);
$expect($clocks['academy']['zone'] === 'Australia/Brisbane' && $clocks['academy']['date'] === 'Sun, 13 Dec 2026' && $clocks['academy']['time'] === '04:00:00', 'Brisbane clock must show the next local day at 18:00 UTC');
$expect($clocks['teacher']['zone'] === 'Asia/Tehran' && $clocks['teacher']['date'] === 'Sat, 12 Dec 2026' && $clocks['teacher']['time'] === '21:30:00', 'Tehran clock must stay on the previous local day at 18:00 UTC');
$expect($clocks['warning'] === '', 'The recorded Brisbane policy must not warn');

// Same instant and Term end can be in different Brisbane vs Tehran renewal bands.
$endUtc = '2026-12-20 13:00:00';
$brisbaneRenewal = AcademySnapshotReadService::renewalState($endUtc, $instant, new DateTimeZone('Australia/Brisbane'));
$tehranRenewal = AcademySnapshotReadService::renewalState($endUtc, $instant, new DateTimeZone('Asia/Tehran'));
$expect($brisbaneRenewal['days'] === 7 && $brisbaneRenewal['key'] === 'ending', 'Brisbane local days from 13 Dec to 20 Dec must be 7 (ending)');
$expect($tehranRenewal['days'] === 8 && $tehranRenewal['key'] === 'almost_ending', 'Tehran local days from 12 Dec to 20 Dec must be 8 (almost ending)');

// Brisbane has no DST: 24-hour local days in every season.
$brisbaneZone = new DateTimeZone('Australia/Brisbane');
foreach (array('2026-10-04 05:00:00', '2026-04-05 05:00:00', '2026-12-12 18:00:00') as $utc) {
    $bounds = AcademySnapshotReadService::dayBounds(new DateTimeImmutable($utc, new DateTimeZone('UTC')), $brisbaneZone);
    $start = new DateTimeImmutable($bounds['start_utc'], new DateTimeZone('UTC'));
    $end = new DateTimeImmutable($bounds['end_utc'], new DateTimeZone('UTC'));
    $expect($end->getTimestamp() - $start->getTimestamp() === 86400, 'Brisbane day bounds must always be 24 hours: ' . $utc);
}
$tehranBounds = AcademySnapshotReadService::dayBounds($instant, new DateTimeZone('Asia/Tehran'));
$expect($tehranBounds['start_utc'] === '2026-12-11 20:30:00' && $tehranBounds['end_utc'] === '2026-12-12 20:30:00', 'Tehran midnight must convert to UTC at +03:30');

// DST zones resolve to 23h / 25h local days; renewalState counts local calendar days, not 24h spans.
$sydney = new DateTimeZone('Australia/Sydney');
$springDay = AcademySnapshotReadService::dayBounds(new DateTimeImmutable('2026-10-04 05:00:00', new DateTimeZone('UTC')), $sydney);
$expect($springDay['start_utc'] === '2026-10-03 14:00:00' && $springDay['end_utc'] === '2026-10-04 13:00:00', 'Sydney spring-forward day bounds must be 23 hours across the DST change');
$fallDay = AcademySnapshotReadService::dayBounds(new DateTimeImmutable('2026-04-05 05:00:00', new DateTimeZone('UTC')), $sydney);
$expect($fallDay['start_utc'] === '2026-04-04 13:00:00' && $fallDay['end_utc'] === '2026-04-05 14:00:00', 'Sydney fall-back day bounds must be 25 hours across the DST change');
$newYork = new DateTimeZone('America/New_York');
$nySpring = AcademySnapshotReadService::dayBounds(new DateTimeImmutable('2026-03-08 12:00:00', new DateTimeZone('UTC')), $newYork);
$expect($nySpring['start_utc'] === '2026-03-08 05:00:00' && $nySpring['end_utc'] === '2026-03-09 04:00:00', 'New York spring-forward day bounds must be 23 hours');

// Crossing the Sydney DST transition must still count 8 local calendar days (not 7 elapsed days).
$sydneyNow = new DateTimeImmutable('2026-10-04 12:00:00', new DateTimeZone('UTC')); // 2026-10-04 23:00 AEDT
$sydneyEnd = '2026-10-11 13:30:00'; // 2026-10-12 00:30 AEDT
$sydneyRenewal = AcademySnapshotReadService::renewalState($sydneyEnd, $sydneyNow, $sydney);
$expect($sydneyRenewal['days'] === 8 && $sydneyRenewal['key'] === 'almost_ending', 'Sydney DST-week calendar day count must be 8, not the 7 elapsed 24h days');
$sydneyFallNow = new DateTimeImmutable('2026-04-05 13:30:00', new DateTimeZone('UTC')); // 2026-04-05 23:30 AEST
$sydneyFallEnd = '2026-04-12 14:30:00'; // 2026-04-13 00:30 AEST
$sydneyFallRenewal = AcademySnapshotReadService::renewalState($sydneyFallEnd, $sydneyFallNow, $sydney);
$expect($sydneyFallRenewal['days'] === 8 && $sydneyFallRenewal['key'] === 'almost_ending', 'Sydney fall-back DST-week calendar day count must be 8');
$expect(AcademySnapshotReadService::renewalState('2026-10-04 12:59:59', new DateTimeImmutable('2026-10-04 13:00:00', new DateTimeZone('UTC')), $sydney)['key'] === 'closed', 'A Term at or after its exact end instant is closed');
$expect(AcademySnapshotReadService::renewalLabelForDays(0)['key'] === 'ending' && AcademySnapshotReadService::renewalLabelForDays(-1)['key'] === 'closed', 'The 0-day and closed boundaries must stay mutually exclusive');
$GLOBALS['dzn_phase6_policy'] = array('academy_timezone' => 'Australia/Sydney');
AcademyClock::reset();
$sydneyPolicy = AcademySnapshotReadService::clockCards($instant);
$expect($sydneyPolicy['academy']['zone'] === 'Australia/Sydney' && str_contains($sydneyPolicy['warning'], 'not Australia/Brisbane'), 'A saved DST zone policy must be honoured and warned explicitly');
$GLOBALS['dzn_phase6_policy'] = array('academy_timezone' => 'Not/AZone');
AcademyClock::reset();
$invalidPolicy = AcademySnapshotReadService::clockCards($instant);
$expect($invalidPolicy['academy']['zone'] === 'Europe/London' && $invalidPolicy['warning'] !== '', 'An invalid saved policy must fall back to the site timezone and warn');
$GLOBALS['dzn_phase6_policy'] = array('academy_timezone' => 'Australia/Brisbane');
AcademyClock::reset();

// ---------------------------------------------------------------------------
// 4. Notification honesty and no false attendance.
// ---------------------------------------------------------------------------
$statuses = array(
    NotificationDeliveryStatusReadService::DELIVERY_CONFIRMED => true,
    NotificationDeliveryStatusReadService::HANDED_OFF => false,
    NotificationDeliveryStatusReadService::QUEUED => false,
    NotificationDeliveryStatusReadService::FAILED => false,
    NotificationDeliveryStatusReadService::PORTAL_RECORDED => false,
    NotificationDeliveryStatusReadService::CLOSED => false,
);
foreach ($statuses as $category => $confirmed) {
    $evidence = AcademyTabReadService::notificationEvidence(array('available' => true, 'rows' => array(array('event_key' => 'confirmed', 'category' => $category))), 'confirmed');
    $expect($evidence['confirmed'] === $confirmed, 'Only delivery-confirmed evidence may set confirmed for ' . $category);
    if ($category !== NotificationDeliveryStatusReadService::DELIVERY_CONFIRMED) {
        $expect(!str_contains(strtolower($evidence['label']), 'delivered'), 'A non-delivery status must not be labelled delivered: ' . $category);
    }
}
$overclaim = AcademyTabReadService::notificationEvidence(array('available' => true, 'rows' => array(
    array('event_key' => 'confirmed', 'category' => NotificationDeliveryStatusReadService::HANDED_OFF),
    array('event_key' => 'confirmed', 'category' => NotificationDeliveryStatusReadService::DELIVERY_CONFIRMED),
)), 'confirmed');
$expect($overclaim['key'] === NotificationDeliveryStatusReadService::HANDED_OFF && $overclaim['confirmed'] === false, 'The first matching event row must not be skipped to cherry-pick a later confirmed row');
$unavailableEvidence = AcademyTabReadService::notificationEvidence(array('available' => false, 'rows' => array(array('event_key' => 'confirmed', 'category' => NotificationDeliveryStatusReadService::DELIVERY_CONFIRMED))), 'confirmed');
$expect($unavailableEvidence['key'] === 'unavailable' && $unavailableEvidence['confirmed'] === false, 'An unavailable notification source must never show confirmed');
$expect(AcademyTabReadService::reminderEvidence(array('available' => false), '2026-12-14 10:00:00', '2026-12-13 12:00:00')['key'] === 'unavailable', 'An unavailable reminder source must not be shown as not due');
$expect(AcademyTabReadService::reminderEvidence(array('available' => true), '2026-12-14 10:00:00', '2026-12-13 12:00:00')['key'] === 'due_unsent', 'A reminder inside 24h with no evidence must be due-unsent, not sent');
$expect(AcademyTabReadService::expiryLabel('', '2026-12-13 12:00:00') === 'No expiry recorded', 'A missing expiry must not show as expired or zero days');
$expect(AcademyTabReadService::meetState('confirmed', 'ready', '')['key'] === 'ready' && AcademyTabReadService::meetState('cancelled', 'ready', '')['key'] === 'cancelled', 'A cancelled booking must never show a live Meet room');
$expect(AcademyTabReadService::meetState('confirmed', '', '')['key'] === 'confirmed', 'A confirmed booking without a meeting room must be explicit');
$expect(in_array(AcademyTabReadService::goldenHourLabel(array('enabled' => true, 'timezone' => 'Asia/Tehran', 'rules' => array()), '2026-12-13 13:00:00')['key'], array('no', 'unavailable'), true), 'An enabled policy with no window must not mark the class golden');
$expect(AcademyTabReadService::goldenHourLabel(array(), '2026-12-13 13:00:00')['key'] === 'unavailable', 'An unread golden-hour policy must be unavailable, not not-golden');

$presenceAt = static function (int $seconds): array {
    $end = gmdate('Y-m-d H:i:s', strtotime('2026-12-12 10:00:00 UTC') + $seconds);
    return IntroAttendanceEvidenceService::presenceForSessions(array(
        (object) array('participant_account_digest' => 'teacher', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => $end),
        (object) array('participant_account_digest' => 'student', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => $end),
    ), '2026-12-12 10:00:00', '2026-12-12 10:45:00');
};
$expect(empty($presenceAt(1199)['eligible']) && (int) $presenceAt(1199)['seconds'] === 1199, '1199 seconds of co-presence must not qualify as attendance');
$expect(!empty($presenceAt(1200)['eligible']) && (int) $presenceAt(1200)['seconds'] === 1200, '1200 seconds of co-presence is the canonical attendance threshold');
$expect(empty(AcademySnapshotReadService::conversionEligibleOutcome('delivered', 'automatic_completion')), 'Automatic completion alone is not attendance');
$expect(empty(AcademySnapshotReadService::conversionEligibleOutcome('delivered', 'administrator_completion')), 'Administrative completion alone is not attendance');
$expect(AcademySnapshotReadService::conversionEligibleOutcome('delivered', 'administrator_completion', true), 'Administrative completion with independent canonical attendance evidence may qualify');
$expect(AcademySnapshotReadService::conversionPercentage(0, 0)['label'] === 'Unavailable', 'Zero conversion denominator must show Unavailable, never 0%');

// Expanded classification cases: normal, missing/invalid, closed, historical/legacy and empty.
$classify = static fn(array $row): string => AcademyTabReadService::classify($row, '2026-12-13 12:00:00');
$base = array('converted' => false, 'intro_outcome' => '', 'preparation_state' => '', 'confirmation_state' => 'confirmed', 'starts_at_utc' => '2026-12-14 10:00:00', 'ends_at_utc' => '2026-12-14 11:00:00', 'continuation_decision' => '', 'teacher_id' => 3);
$expect($classify($base) === 'booked', 'A normal future confirmed introduction is booked');
$expect($classify(array_merge($base, array('starts_at_utc' => '', 'ends_at_utc' => ''))) === 'booked', 'Missing schedule information must not classify a confirmed intro as past');
$expect($classify(array_merge($base, array('teacher_id' => 0, 'ends_at_utc' => '2026-12-01 11:00:00'))) === 'booked', 'An unallocated introduction stays waiting in New introductions even when its requested window passed');
$expect($classify(array_merge($base, array('confirmation_state' => 'unknown_state'))) === 'past', 'An invalid confirmation state must not present as live work');
$expect($classify(array_merge($base, array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared', 'ends_at_utc' => '2026-10-01 11:00:00'))) === 'past', 'A legacy delivered intro beyond its five-week window is not converted history');
$expect($classify(array_merge($base, array('intro_outcome' => 'delivered', 'preparation_state' => 'prepared', 'ends_at_utc' => '2026-10-01 11:00:00', 'continuation_expires_at' => '2026-12-20 11:00:00'))) === 'completed', 'A frozen 30-day reservation inside its recorded window stays completed');
$expect($classify(array_merge($base, array('intro_outcome' => 'delivered', 'preparation_state' => 'payment_received', 'ends_at_utc' => '2026-09-01 11:00:00'))) === 'completed', 'A paid preparation is never reclassified as not converted by elapsed time');
$expect(AcademyTabReadService::reopenEligible(array_merge($base, array('intro_outcome' => 'delivered', 'continuation_decision' => 'continue_with_teacher', 'preparation_state' => 'prepared', 'offer_id' => 4, 'offer_state' => 'issued', 'settlement_count' => 0, 'ends_at_utc' => '2026-10-01 11:00:00')), '2026-12-13 12:00:00') === true, 'A lapsed never-paid issued plan is reopenable');
$expect(AcademyTabReadService::reopenEligible(array_merge($base, array('intro_outcome' => 'delivered', 'continuation_decision' => 'continue_with_teacher', 'preparation_state' => 'prepared', 'offer_id' => 4, 'offer_state' => 'issued', 'settlement_count' => 1, 'ends_at_utc' => '2026-10-01 11:00:00')), '2026-12-13 12:00:00') === false, 'A plan holding settlement must never be reopened');

// ---------------------------------------------------------------------------
// 5. Source failure and read-health honesty (ledger and class detail).
// ---------------------------------------------------------------------------
final class DznPhase6EnrolmentWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public string $mode = 'empty';
    public int $baseCalls = 0;
    public function prepare(string $sql, ...$args): string { return $sql; }
    public function get_var(string $sql): mixed { throw new RuntimeException('funding read failed'); }
    public function get_row(string $sql): mixed {
        if ($this->mode === 'funding_query_fail') { $this->last_error = 'funding query failed'; return null; }
        throw new RuntimeException('funding read failed');
    }
    public function get_results(string $sql): array|false {
        $this->last_error = '';
        if (str_contains($sql, 'FROM wp_dzn_enrolments e')) {
            $this->baseCalls++;
            if ($this->mode === 'base_fail') { $this->last_error = 'read failed'; return false; }
            if ($this->mode === 'empty') return array();
            return array((object) array(
                'id' => 55, 'reference_code' => 'ENR-55', 'student_id' => 7, 'teacher_id' => 8, 'course_id' => 9,
                'record_model' => 'canonical_student_course_v1', 'lifecycle_state' => 'current', 'status' => 'canonical',
                'created_at' => '2026-12-01 10:00:00',
                'student_display_name' => 'Synthetic Student', 'student_first_name' => '', 'student_last_name' => '',
                'student_reference' => 'DZN-STU-55', 'student_timezone' => 'Australia/Brisbane',
                'teacher_display_name' => 'Synthetic Teacher', 'teacher_english_name' => '', 'teacher_persian_name' => '',
                'teacher_reference' => 'DZN-TCH-8', 'teacher_timezone' => 'Asia/Tehran',
                'course_name' => 'Synthetic Course', 'instrument_name' => 'Synthetic Instrument', 'instrument_reference' => 'DZN-INS-9',
            ));
        }
        if (str_contains($sql, 'FROM wp_dzn_terms t') && str_contains($sql, 'INNER JOIN (')) {
            if ($this->mode === 'terms_fail') { $this->last_error = 'terms read failed'; return false; }
            if (in_array($this->mode, array('funding_fail', 'funding_query_fail'), true)) return array((object) array(
                'id' => 66, 'enrolment_id' => 55, 'reference_code' => 'DZN-TRM-66',
                'sequence_number' => 1, 'status' => 'current', 'lesson_allocation' => 12, 'replacement_allowance' => 2,
            ));
            return array();
        }
        if (str_contains($sql, 'SELECT enrolment_id,sequence_number,status')) return array();
        if (str_contains($sql, 'FROM wp_dzn_platform_audit_events')) return array();
        if (str_contains($sql, 'UNION ALL')) {
            if ($this->mode === 'helpers_fail') { $this->last_error = 'next class read failed'; return false; }
            return array();
        }
        if (str_contains($sql, 'FROM wp_dzn_lessons l') && str_contains($sql, 'l.term_id IN')) {
            if (in_array($this->mode, array('funding_fail', 'funding_query_fail'), true)) return array((object) array(
                'lesson_id' => 61, 'term_id' => 66, 'lesson_type' => 'standard', 'lifecycle_state' => 'authorised',
                'status' => 'canonical', 'sequence' => 1, 'outcome_code' => '', 'attendance_state' => '',
                'delivery_state' => '', 'starts_at_utc' => '2099-12-20 10:00:00', 'ends_at_utc' => '2099-12-20 10:45:00',
                'local_wall_date' => '2099-12-20', 'local_wall_time' => '10:00:00', 'schedule_timezone' => 'UTC',
                'duration_minutes' => 45, 'legacy_starts_at_utc' => '', 'legacy_ends_at_utc' => '',
                'legacy_local_wall_date' => '', 'legacy_local_wall_time' => '', 'legacy_schedule_timezone' => '',
                'canonical_version_count' => 1, 'legacy_version_count' => 0,
            ));
            return array();
        }
        if (str_contains($sql, 'FROM wp_dzn_lessons l') && str_contains($sql, 'l.enrolment_id IN')) {
            if ($this->mode === 'helpers_fail') { $this->last_error = 'classes read failed'; return false; }
            return array();
        }
        return array();
    }
}

$withCaps(array());
$fake = new DznPhase6EnrolmentWpdb();
$GLOBALS['wpdb'] = $fake;
$ledger = new AcademyTabReadService();
$withCaps(array('dzn_manage_enrolments'));
$fake->mode = 'base_fail';
$expect($ledger->enrolments(50) === array(), 'A failed base enrolment query must return no rows');
$expect(($ledger->lastReadHealth()['status'] ?? '') === 'degraded' && ($ledger->lastReadHealth()['sources']['enrolment_ledger'] ?? '') === 'unavailable', 'A failed base enrolment query must surface read_health as unavailable, never as a valid empty list');
$fake->mode = 'empty';
$expect($ledger->enrolments(50) === array() && ($ledger->lastReadHealth()['status'] ?? '') === 'ok', 'A valid empty enrolment result must stay healthy');
$fake->mode = 'terms_fail';
$rows = $ledger->enrolments(50);
$expect(count($rows) === 1 && ($rows[0]['term_available'] ?? true) === false, 'A failed Term read must mark the row Term unavailable');
$expect(($ledger->lastReadHealth()['sources']['terms'] ?? '') === 'unavailable', 'A failed Term read must be recorded in read_health');
$fake->mode = 'helpers_fail';
$rows = $ledger->enrolments(50);
$expect(count($rows) === 1 && ($rows[0]['next_class_available'] ?? true) === false && ($rows[0]['classes_available'] ?? true) === false, 'Failed helper reads must mark next class and classes unavailable');
$expect(($ledger->lastReadHealth()['sources']['next_classes'] ?? '') === 'unavailable' && ($ledger->lastReadHealth()['sources']['enrolment_classes'] ?? '') === 'unavailable', 'Failed helper reads must be recorded in read_health');
$fake->mode = 'funding_fail';
$rows = $ledger->enrolments(50);
$expect(count($rows) === 1 && ($rows[0]['term_funding_available'] ?? true) === false, 'A failed funding read must mark the row funding unavailable');
$expect(array_key_exists('term_funded_sessions', $rows[0]) && $rows[0]['term_funded_sessions'] === null, 'A failed funding read must not infer the full allocation as funded');
$expect(array_key_exists('funded_sessions', $rows[0]['term_progress']) && $rows[0]['term_progress']['funded_sessions'] === null, 'A failed funding read must publish an unknown funded session count');
$expect(($ledger->lastReadHealth()['sources']['term_funding'] ?? '') === 'unavailable', 'A failed funding read must be recorded in read_health');
foreach ((array) ($rows[0]['term_progress']['slots'] ?? array()) as $slot) {
    $expect(array_key_exists('funded', $slot) && $slot['funded'] === null && $slot['status'] !== 'not_funded', 'A slot under unknown funding must carry unknown funded state, never funded or not funded');
}
$fake->mode = 'funding_query_fail';
$rows = $ledger->enrolments(50);
$expect(count($rows) === 1 && ($rows[0]['term_funding_available'] ?? true) === false, 'A failed funding query that returns null with last_error must mark the row funding unavailable');
$expect(array_key_exists('term_funded_sessions', $rows[0]) && $rows[0]['term_funded_sessions'] === null, 'A null funding query failure must not infer the full allocation as funded');
$expect(array_key_exists('funded_sessions', $rows[0]['term_progress']) && $rows[0]['term_progress']['funded_sessions'] === null, 'A null funding query failure must publish an unknown funded session count');
$expect(($ledger->lastReadHealth()['sources']['term_funding'] ?? '') === 'unavailable', 'A null funding query failure must be recorded in read_health');
foreach ((array) ($rows[0]['term_progress']['slots'] ?? array()) as $slot) {
    $expect(array_key_exists('funded', $slot) && $slot['funded'] === null && $slot['status'] !== 'not_funded', 'A null funding query failure must never label a slot funded or not funded');
}
$unknownProgress = AcademyTermProgress::compose(
    array('lesson_allocation' => 12, 'replacement_allowance' => 2),
    array(array(
        'lesson_id' => 61, 'lesson_type' => 'standard', 'sequence' => 1, 'state' => 'authorised',
        'outcome_code' => '', 'starts_at_utc' => '2099-12-20 10:00:00', 'ends_at_utc' => '2099-12-20 10:45:00',
        'local_date' => '2099-12-20', 'local_time' => '10:00:00', 'timezone' => 'UTC', 'version_count' => 1,
    )),
    null,
    '2026-12-12 00:00:00',
    false
);
$expect($unknownProgress['funded_sessions'] === null, 'Unknown funding must not report a funded session count');
$expect($unknownProgress['slots'][0]['status'] === 'scheduled' && $unknownProgress['slots'][0]['funded'] === null, 'A scheduled class under unknown funding keeps its schedule status with unknown funding');
$expect($unknownProgress['slots'][1]['status'] === 'not_scheduled' && $unknownProgress['slots'][1]['funded'] === null && $unknownProgress['counts']['not_funded'] === 0, 'Unknown funding must never label empty sessions as not funded');

final class DznPhase6DetailWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $fail = true;
    public function prepare(string $sql, ...$args): string { return $sql; }
    public function get_results(string $sql): array|false {
        if ($this->fail) { $this->last_error = 'detail read failed'; return false; }
        $this->last_error = '';
        return array();
    }
    public function get_col(string $sql): array|false {
        if ($this->fail) { $this->last_error = 'detail read failed'; return false; }
        $this->last_error = '';
        return array();
    }
}
$GLOBALS['wpdb'] = new DznPhase6DetailWpdb();
$withCaps(array(AcademyClassDetailReadService::ATTENDANCE_CAP, AcademyClassDetailReadService::DELIVERY_CAP, 'dzn_view_recording_operations'));
$detailService = new AcademyClassDetailReadService();
$classRow = array(
    'lesson_id' => 501, 'evidence_schedule_version_id' => 5502, 'schedule_version_id' => 5502,
    'schedule_historical' => false, 'state' => 'authorised', 'canonical' => true, 'outcome_code' => '',
    'attendance_state' => '', 'starts_at_utc' => '2026-12-20 10:00:00', 'ends_at_utc' => '2026-12-20 10:45:00',
    'local_date' => '2026-12-20', 'local_time' => '10:00:00', 'timezone' => 'UTC', 'duration_minutes' => 45, 'version_count' => 1,
);
$GLOBALS['wpdb']->fail = false;
$healthyDetail = $detailService->details(array(501 => $classRow))[501];
$expect($healthyDetail['unavailable'] === array(), 'A healthy class detail must have no unavailable sources');
$expect($healthyDetail['attendance']['permitted'] === true && $healthyDetail['attendance']['available'] === false && $healthyDetail['attendance']['reason'] === 'no_case', 'A valid absence of an attendance case must remain distinct from unavailable');
$expect($healthyDetail['meet']['label'] === 'No Meet room recorded' && $healthyDetail['calendar']['label'] === 'No calendar projection recorded', 'A valid empty Meet/calendar result must keep its normal empty label');
$expect($healthyDetail['recording']['present'] === false && $healthyDetail['recording']['reason'] === 'none', 'A valid empty recording result must stay distinct from permission or failure');
$expect($healthyDetail['notifications']['available'] === true, 'A valid empty notification discovery must stay available');
$GLOBALS['wpdb']->fail = true;
$failedDetail = $detailService->details(array(501 => $classRow))[501];
foreach (array('attendance', 'recording', 'meet', 'calendar', 'notifications') as $source) {
    $expect(in_array($source, $failedDetail['unavailable'], true), 'A failed class-detail source must be explicit: ' . $source);
}
$expect($failedDetail['attendance']['reason'] === 'unavailable' && $failedDetail['attendance']['available'] === false, 'A failed attendance query must never look like no case');
$expect($failedDetail['meet']['label'] === 'Meet evidence unavailable' && $failedDetail['calendar']['label'] === 'Calendar evidence unavailable', 'Failed Meet/calendar queries must be labelled unavailable');
$expect($failedDetail['recording']['reason'] === 'unavailable', 'A failed recording query must never look like no recording');
$expect($failedDetail['notifications']['available'] === false, 'A failed notification discovery must never look like no notification evidence');

// ---------------------------------------------------------------------------
// 6. Presentation helpers: route links require route capabilities; fallbacks stay honest.
// ---------------------------------------------------------------------------
$viewClass = new ReflectionClass(\Delnavazan\Platform\Admin\View\AcademyTabView::class);
$studentMethod = $viewClass->getMethod('studentIdentity');
$studentMethod->setAccessible(true);
$teacherMethod = $viewClass->getMethod('teacherIdentity');
$teacherMethod->setAccessible(true);
$row = array('student_id' => 71, 'student_name' => 'Synthetic Student', 'teacher_id' => 72, 'teacher_name' => 'Synthetic Teacher', 'student_reference' => 'DZN-STU-71');
$withCaps(array());
$studentHtml = $studentMethod->invoke(null, $row);
$teacherHtml = $teacherMethod->invoke(null, $row);
$expect(!str_contains($studentHtml, 'page=dzn-student') && str_contains($studentHtml, 'Synthetic Student'), 'A Student profile link must not render without the Student route capability');
$expect(!str_contains($teacherHtml, 'page=dzn-teachers-menu') && str_contains($teacherHtml, 'Synthetic Teacher'), 'A Teacher profile link must not render without the Teacher operations capability');
$withCaps(array('dzn_manage_students'));
$studentHtml = $studentMethod->invoke(null, $row);
$expect(str_contains($studentHtml, 'page=dzn-student&amp;id=71'), 'A permitted Student link must render the exact Student route');
$accountActive = $studentMethod->invoke(null, $row + array('account_state' => 'active', 'account_state_label' => 'Account active', 'recording_consent' => true, 'recording_consent_label' => 'Recording choice recorded'));
$expect(str_contains($accountActive, 'dzn-academy-status-icon--account-active') && str_contains($accountActive, 'dzn-academy-status-icon--consent-recorded') && str_contains($accountActive, 'dzn-academy-status-icon--positive') && str_contains($accountActive, 'data-dzn-tip='), 'Account active and recorded recording choice must render as compact green status icons with tooltips');
$expect(!str_contains($accountActive, 'dzn-academy-badge--account-active') && !str_contains($accountActive, 'dzn-academy-badge--consent-recorded'), 'Account active and recording choice recorded must no longer render as visible text badges');
$consentDefault = $studentMethod->invoke(null, $row + array('recording_consent' => false, 'recording_consent_label' => 'Default recording · no explicit choice'));
$expect(str_contains($consentDefault, 'dzn-academy-status-icon--consent-default') && str_contains($consentDefault, 'dzn-academy-status-icon--warning') && !str_contains($consentDefault, 'dzn-academy-status-icon--consent-recorded'), 'Default recording must have its own distinct amber consent icon');
$consentUnavailable = $studentMethod->invoke(null, $row + array('recording_consent' => null, 'recording_consent_label' => 'Recording choice unavailable'));
$expect(str_contains($consentUnavailable, 'dzn-academy-status-icon--consent-unavailable') && str_contains($consentUnavailable, 'dzn-academy-status-icon--danger') && !str_contains($consentUnavailable, 'dzn-academy-status-icon--consent-default'), 'Unavailable recording consent must have its own distinct red icon, never the default state');
$withCaps(array('dzn_access_teacher_operations'));
$teacherHtml = $teacherMethod->invoke(null, $row);
$expect(str_contains($teacherHtml, 'page=dzn-teachers-menu&amp;id=72'), 'A permitted Teacher link must render the exact Teacher route');
$awaiting = $teacherMethod->invoke(null, array('awaiting_state' => 'needs_teacher'));
$expect(str_contains($awaiting, 'Needs Teacher') && !str_contains($awaiting, 'page=dzn-teachers-menu'), 'A row needing a Teacher must say so without inventing a profile link');
$studentDisplayRow = array(
    'student_id' => 71,
    'student_name' => 'Synthetic Student',
    'student_reference' => 'DZN-STU-71',
    'student_email' => 'student@example.test',
    'account_state' => 'active',
    'account_state_label' => 'Account active',
    'recording_consent' => true,
    'recording_consent_label' => 'Recording choice recorded',
    'student_whatsapp' => '+61 412 345 678',
    'student_mobile' => '+61 400 000 000',
);
$withCaps(array('dzn_manage_students'));
$studentDisplay = $studentMethod->invoke(null, $studentDisplayRow);
$expect(!str_contains($studentDisplay, 'Account active') && !str_contains($studentDisplay, 'dzn-academy-badge--account-active'), 'An active account must not render the Account active badge');
$expect(str_contains($studentDisplay, 'dzn-academy-recording-icon--recorded') && str_contains($studentDisplay, 'aria-label="Recording choice recorded"') && !str_contains($studentDisplay, '>Recording choice recorded<'), 'A recorded recording choice must render as a compact camera icon');
$expect(str_contains($studentDisplay, 'href="https://wa.me/61412345678"') && str_contains($studentDisplay, 'target="_blank" rel="noopener noreferrer"') && str_contains($studentDisplay, 'aria-label="Message Synthetic Student on WhatsApp"'), 'The Student field must link directly to WhatsApp Web');
$invited = $studentMethod->invoke(null, array('student_id' => 73, 'student_name' => 'Invited Student', 'account_state' => 'invited', 'account_state_label' => 'Invitation active', 'recording_consent' => false, 'recording_consent_label' => 'Default recording · no explicit choice'));
$expect(str_contains($invited, 'Invitation active') && str_contains($invited, 'dzn-academy-status-icon--account-invited') && str_contains($invited, 'dzn-academy-status-icon--warning') && str_contains($invited, 'dzn-academy-status-icon--consent-default') && str_contains($invited, 'data-dzn-tip=') && !str_contains($invited, 'wa.me/'), 'Other account states and unrecorded consent render as distinct tooltipped status icons and absence of a WhatsApp number removes the button');

$evidenceMethod = $viewClass->getMethod('classEvidence');
$evidenceMethod->setAccessible(true);
$failedEvidence = $evidenceMethod->invoke(null, array('detail' => $failedDetail), 'Australia/Brisbane');
$expect(str_contains($failedEvidence, 'Delivery evidence unavailable.') === false && str_contains($failedEvidence, 'Attendance evidence unavailable.'), 'Failed attendance must render unavailable in the class evidence');
$expect(str_contains($failedEvidence, 'Recording evidence unavailable.') && str_contains($failedEvidence, 'Notification evidence unavailable.'), 'Failed recording and notification sources must render unavailable');
$expect(str_contains($failedEvidence, 'Meet evidence unavailable') && str_contains($failedEvidence, 'Calendar evidence unavailable'), 'Failed Meet and calendar sources must render unavailable');
$healthyEvidence = $evidenceMethod->invoke(null, array('detail' => $healthyDetail), 'Australia/Brisbane');
$expect(str_contains($healthyEvidence, 'No attendance case recorded for this class.') && str_contains($healthyEvidence, 'No recording recorded for this class.'), 'Healthy empty evidence must keep its explicit empty state');
$expect(!str_contains($healthyEvidence, 'evidence unavailable'), 'Healthy empty evidence must never say unavailable');

echo "Academy dashboard Phase 6 unit passed\n";
