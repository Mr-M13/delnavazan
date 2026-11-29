<?php
/** Source contract: Quiet Hours are advisory, teacher-local and never a hidden booking block. */
$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$contains = static function (string $source, array $needles, string $message): void {
    foreach ($needles as $needle) if (!str_contains($source, $needle)) throw new RuntimeException($message . ' Missing: ' . $needle);
};
$expect = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

$policy = $read('src/Core/Application/BookingAvailabilityPolicy.php');
$advisory = $read('src/Core/Application/QuietHoursAdvisoryService.php');
$assessment = $read('src/Core/Application/BookingAvailabilityAssessmentService.php');
$preview = $read('src/Core/Application/BookingAvailabilityPreviewService.php');
$day = $read('src/Core/Application/BookingDayAvailabilityService.php');
$validation = $read('src/Core/Application/BookingRequestValidationService.php');
$rest = $read('src/Public/BookingRequestRestController.php');
$policies = $read('src/Admin/Controller/PoliciesController.php');
$bookingTemplate = $read('../theme/inc/booking.php');
$bookingJs = $read('../theme/assets/js/booking.js');
$bookingCss = $read('../theme/assets/css/booking.css');
$clockAnalyzer = $read('src/Core/Application/InstrumentCoverageClockAnalyzer.php');
$clockView = $read('src/Admin/View/InstrumentCoverageClockView.php');

$contains($policy, array(
    'quiet_hours_enabled',
    'quiet_start',
    'quiet_end',
    'quiet_timezone_basis',
    'quiet_student_advisory',
    'quiet_timezone_basis',
    'Historical quiet_start/quiet_end',
), 'Quiet Hours must be a restored, configurable advisory policy.');
$expect(!str_contains($policy, 'student_quiet_start') && !str_contains($policy, 'student_quiet_end'), 'Obsolete student-local quiet keys must not be restored.');
$expect(str_contains($policy, "'quiet_start' => '01:00:00'") && str_contains($policy, "'quiet_end' => '06:00:00'"), 'Default Quiet Hours must be 01:00–06:00.');

$contains($advisory, array(
    'forCandidates(',
    'evaluate(',
    'teacher_local_start',
    'teacher_local_date',
    'student_quiet_start_at_utc',
    'student_quiet_end_at_utc',
    'student_crosses_midnight',
    'student_range_available',
    'timezone_basis',
    'affected_candidate_count',
    "'all'",
    "'some'",
    "'none'",
), 'The advisory projection must convert teacher-local Quiet Hours into the student timezone and aggregate candidates.');
$expect(!preg_match('/teacher[_-]?(name|id)/i', $advisory), 'The advisory projection must not expose Teacher identity.');

$contains($assessment, array(
    'QuietHoursAdvisoryService',
    "'quiet_hours'",
    'array_keys( $timezones )',
    '->overlapping(',
    'assertNoActiveHold(',
), 'Booking assessment must keep all conflict authorities and add the advisory without blocking.');
$expect(!str_contains($assessment, 'overlapsQuiet') && !str_contains($assessment, 'quiet_hours_enabled'), 'Booking assessment must not gate on Quiet Hours.');
$contains($preview, array("'quiet_hours'"), 'The preview response must carry the advisory for each selected time.');
$contains($day, array('BookingAvailabilityAssessmentService', "status'] === 'blocked'"), 'The day grid must keep using the shared assessment and only omit genuinely blocked candidates.');
$expect(!str_contains($day, 'quiet'), 'The day grid must not filter Quiet Hours.');
$expect(!str_contains($validation, 'overlapsIranQuietHours') && !str_contains($validation, 'overlapsAcademyQuietHours') && !str_contains($validation, 'overlapsStudentQuietHours'), 'Submission must not enforce Quiet Hours through the normalization authority.');
$expect(!str_contains($rest, 'quiet_hours_enabled') && !str_contains($rest, 'overlaps'), 'The public submission endpoint must not consult Quiet Hours.');

$contains($policies, array(
    'ACTION_QUIET_HOURS',
    'quietHoursCard',
    'quiet_hours_enabled',
    'quiet_start',
    'quiet_end',
    'quiet_timezone_basis',
    'quiet_student_advisory',
    'never removes a slot',
), 'Admin → Settings → Policies must expose the advisory policy and its fields.');

// The Academy clock is one setting with one administration surface. It used to point at a
// Teacher availability page that is not registered anywhere, so it could not be recorded.
$academyClock = $read('src/Core/Application/AcademyClock.php');
$dashboard = $read('src/Admin/Controller/AcademyOperationsController.php');
$contains($academyClock, array(
    'public static function identifier(',
    'public static function recorded(',
    'public static function reset(',
), 'The Academy clock must be one resolver that can report whether its zone is recorded.');
$contains($policies, array(
    'ACTION_ACADEMY_CLOCK',
    'saveAcademyClock',
    'academyClockCard',
    'AcademyClock::recorded()',
    'AcademyClock::reset()',
    'dzn_manage_teacher_availability',
    'dzn-academy-clock-zones',
    'Australia/Brisbane',
), 'Settings → Policy must let an administrator record the Academy time zone that every Overview clock reads.');
$expect(!str_contains($policies, 'Change it in Teacher availability'), 'The Academy time zone must not point at a page that is not registered.');
$contains($dashboard, array(
    'AcademyClock::recorded()',
    'dzn-academy-clock-source',
    'PoliciesController::MENU_SLUG',
), 'The Overview must name the inherited clock source instead of silently showing the site timezone.');

$contains($bookingTemplate, array('data-calendar="<?php echo esc_attr( $booking_calendar ); ?>"'), 'The booking page must pass the student calendar preference to the advisory.');
$contains($bookingJs, array(
    'quiet_hours',
    'quietHoursText',
    'appendQuietHours',
    'dzn-booking__quiet-hours',
    'calendarLocale',
    'formatZoneTime',
    'formatTeacherClock',
    'candidate.timezone',
    'student_quiet_start_at_utc',
    'زمان انتخابی به وقت',
    'پیشنهاد می‌کنیم زمانی خارج از بازه زمانی',
), 'The student UI must render a non-blocking, localized advisory.');
$contains($bookingCss, array('.dzn-booking__quiet-hours'), 'The advisory must have a small, non-blocking visual style.');
$expect(!preg_match('/quiet[^\\n]{0,80}splice/i', $bookingJs), 'Quiet Hours must never remove a selected slot.');

$expect(!str_contains($clockAnalyzer, 'quiet') && !str_contains($clockView, 'quiet'), 'Quiet Hours must not grey out coverage-clock capacity.');
$expect(str_contains($read('src/Core/Application/Finance/GoldenHourPolicyService.php'), 'coverageWindows'), 'Golden Hour policy must remain untouched.');

echo "quiet-hours-advisory-contract: OK\n";
