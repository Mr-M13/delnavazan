<?php
/**
 * Pure unit harness for the Academy dashboard shell.
 *
 * Proves the two clocks use IANA zones and the saved Academy policy, the renewal
 * labels stop exactly at the 28/7/0-day boundaries, the conversion rate never
 * reports 0% for a zero denominator, and the sort allowlist is closed and stable.
 */
require dirname(__DIR__) . '/src/Core/Application/BookingAvailabilityPolicy.php';
require dirname(__DIR__) . '/src/Core/Application/AcademyClock.php';
require dirname(__DIR__) . '/src/Core/Application/EmergencySuspensionPolicy.php';
require dirname(__DIR__) . '/src/Core/Application/EmergencySuspensionService.php';
require dirname(__DIR__) . '/src/Core/Application/CanonicalContinuationValidator.php';
require dirname(__DIR__) . '/src/Core/Application/CanonicalContinuationRule.php';
require dirname(__DIR__) . '/src/Core/Application/CanonicalAttendanceRule.php';
require dirname(__DIR__) . '/src/Core/Application/CanonicalAttendanceValidator.php';
require dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/IntroAttendanceEvidenceService.php';
require dirname(__DIR__) . '/src/Core/Application/AcademySnapshotReadService.php';
require dirname(__DIR__) . '/src/Core/Application/AcademyTableSort.php';
require dirname(__DIR__) . '/src/Core/Application/CanonicalStandardClassCreationService.php';
require dirname(__DIR__) . '/src/Core/Application/CanonicalTermIdempotency.php';
require dirname(__DIR__) . '/src/Core/Support/Identifier.php';
require dirname(__DIR__) . '/src/Core/Infrastructure/Repository/CanonicalTermAuthorityRepository.php';
require dirname(__DIR__) . '/src/Core/Application/AcademyQuickActionService.php';

use Delnavazan\Platform\Core\Application\AcademyClock;
use Delnavazan\Platform\Core\Application\AcademyQuickActionService;
use Delnavazan\Platform\Core\Application\AcademySnapshotReadService;
use Delnavazan\Platform\Core\Application\AcademyTableSort;
use Delnavazan\Platform\Core\Application\CanonicalStandardClassCreationService;
use Delnavazan\Platform\Core\Application\CanonicalTermIdempotency;
use Delnavazan\Platform\Integrations\GoogleWorkspace\IntroAttendanceEvidenceService;

$expect = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

$GLOBALS['dzn_test_policy_option'] = array('academy_timezone' => 'Australia/Brisbane');
if (!function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed {
        $stored = $GLOBALS['dzn_test_policy_option'] ?? null;
        return $name === 'dzn_booking_availability_policy' && is_array($stored) ? $stored : $default;
    }
}
if (!function_exists('wp_timezone_string')) {
    function wp_timezone_string(): string { return 'Europe/London'; }
}
if (!function_exists('current_user_can')) {
    function current_user_can(string $capability): bool { return true; }
}
if (!function_exists('wp_salt')) {
    function wp_salt(string $scheme = 'auth'): string { return 'unit-test-salt'; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $options = 0): string|false { return json_encode($data, $options); }
}

$instant = new DateTimeImmutable('2026-12-12 09:00:00', new DateTimeZone('UTC'));

// 1. The saved Brisbane policy is the Academy clock; Tehran is the Teacher reference.
AcademyClock::reset();
$clocks = AcademySnapshotReadService::clockCards($instant);
$expect($clocks['academy']['zone'] === 'Australia/Brisbane', 'The saved Academy policy must drive the first clock');
$expect($clocks['academy']['is_brisbane'] === true, 'The Academy clock must identify its Brisbane policy');
$expect($clocks['academy']['time'] === '19:00:00', 'Brisbane must be rendered from the IANA zone, not a fixed offset');
$expect($clocks['teacher']['zone'] === 'Asia/Tehran', 'The Teacher reference clock must be Asia/Tehran');
$expect($clocks['teacher']['time'] === '12:30:00', 'Tehran must be rendered from its IANA zone');
$expect(array_keys($clocks) === array('academy', 'teacher', 'warning'), 'Academy must precede the Teacher clock');
$expect($clocks['warning'] === '', 'A recorded Brisbane policy must not warn');

// 2. An unrecorded or non-Brisbane policy is visible, never silently presented as Brisbane.
$GLOBALS['dzn_test_policy_option'] = array();
AcademyClock::reset();
$unrecorded = AcademySnapshotReadService::clockCards($instant);
$expect($unrecorded['academy']['zone'] === 'Europe/London', 'An unrecorded policy must use the site timezone fallback');
$expect($unrecorded['academy']['recorded'] === false, 'An unrecorded policy must report itself');
$expect($unrecorded['warning'] !== '', 'An unrecorded policy must warn');
$GLOBALS['dzn_test_policy_option'] = array('academy_timezone' => 'Asia/Tehran');
AcademyClock::reset();
$other = AcademySnapshotReadService::clockCards($instant);
$expect($other['academy']['zone'] === 'Asia/Tehran', 'A recorded non-Brisbane policy must render its own zone');
$expect(str_contains($other['warning'], 'not Australia/Brisbane'), 'A non-Brisbane policy must warn explicitly');
$GLOBALS['dzn_test_policy_option'] = array('academy_timezone' => 'Australia/Brisbane');
AcademyClock::reset();

// 3. Brisbane local-day boundaries for Today and the next seven calendar days.
$bounds = AcademySnapshotReadService::dayBounds($instant, new DateTimeZone('Australia/Brisbane'));
$expect($bounds['start_utc'] === '2026-12-11 14:00:00', 'Brisbane midnight must convert to the previous UTC day');
$expect($bounds['end_utc'] === '2026-12-12 14:00:00', 'The Brisbane day must end at the next local midnight');
$expect($bounds['next7_end_utc'] === '2026-12-19 14:00:00', 'Next 7 days must be the seven calendar days after today');
$expect($bounds['local_date'] === '2026-12-12', 'The snapshot must carry the Brisbane local date');

// 4. The renewal bands are mutually exclusive and stop at 28, 7 and 0.
$label = static fn(int $days): array => AcademySnapshotReadService::renewalLabelForDays($days);
$expect($label(29)['key'] === 'none', '29 days must carry no renewal label');
$expect($label(28)['key'] === 'almost_ending', '28 days is the last almost-ending day');
$expect($label(8)['key'] === 'almost_ending', '8 days is the first almost-ending day');
$expect($label(7)['key'] === 'ending', '7 days is the first ending day');
$expect($label(0)['key'] === 'ending', '0 days (the end date) is still ending while not ended');
$expect($label(-1)['key'] === 'closed', 'The day after the end is closed/overdue');
$expect($label(7)['visible'] === true && $label(28)['visible'] === true, 'Both renewal bands must be visible');
$expect($label(29)['visible'] === false && $label(-1)['visible'] === false, 'No label and closed states must not draw a band');
$expect($label(8)['key'] !== $label(7)['key'], 'The bands must be mutually exclusive');

$now = new DateTimeImmutable('2026-12-12 09:00:00', new DateTimeZone('UTC'));
$expect(AcademySnapshotReadService::renewalState('2026-12-19 13:00:00', $now)['days'] === 7, 'The end date must be measured in Brisbane local days');
$expect(AcademySnapshotReadService::renewalState('2026-12-20 13:00:00', $now)['key'] === 'almost_ending', 'A Term ending 8 local days out is almost ending');
$expect(AcademySnapshotReadService::renewalState('2026-12-12 13:00:00', $now)['key'] === 'ending', 'A Term ending later today is ending');
$expect(AcademySnapshotReadService::renewalState('2026-12-11 13:00:00', $now)['key'] === 'closed', 'A Term ended yesterday is closed');
$sameDayEnd = '2026-12-12 05:00:00';
$beforeSameDayEnd = new DateTimeImmutable('2026-12-12 04:00:00', new DateTimeZone('UTC'));
$atSameDayEnd = new DateTimeImmutable('2026-12-12 05:00:00', new DateTimeZone('UTC'));
$afterSameDayEnd = new DateTimeImmutable('2026-12-12 05:30:00', new DateTimeZone('UTC'));
$expect(AcademySnapshotReadService::renewalState($sameDayEnd, $beforeSameDayEnd)['key'] === 'ending', 'A Term is ending before its same-day end instant');
$expect(AcademySnapshotReadService::renewalState($sameDayEnd, $atSameDayEnd)['key'] === 'closed', 'A Term is closed exactly at its end instant');
$expect(AcademySnapshotReadService::renewalState($sameDayEnd, $afterSameDayEnd)['key'] === 'closed', 'A Term is closed after its same-day end instant');

// 5. The conversion denominator excludes automatic completion and non-delivery.
$expect(AcademySnapshotReadService::conversionEligibleOutcome('delivered', 'provider_evidence'), 'Provider delivery evidence must qualify');
$expect(!AcademySnapshotReadService::conversionEligibleOutcome('delivered', 'administrator_completion'), 'Administrator completion alone must not qualify as attendance');
$expect(AcademySnapshotReadService::conversionEligibleOutcome('delivered', 'administrator_completion', true), 'Administrator completion with independent attendance evidence may qualify');
$expect(AcademySnapshotReadService::conversionEligibleOutcome('delivered', 'admin'), 'An administrator-recorded outcome is attendance evidence');
$expect(!AcademySnapshotReadService::conversionEligibleOutcome('delivered', 'automatic_completion'), 'Automatic completion alone must not qualify');
$expect(!AcademySnapshotReadService::conversionEligibleOutcome('student_no_show', 'provider_evidence'), 'A no-show must not qualify');
$expect(!AcademySnapshotReadService::conversionEligibleOutcome('student_cancelled', 'provider_evidence'), 'A cancellation must not qualify');
$expect(!AcademySnapshotReadService::conversionEligibleOutcome('teacher_cancelled', 'provider_evidence'), 'Teacher non-delivery must not qualify');
$expect(!AcademySnapshotReadService::conversionEligibleOutcome('', 'provider_evidence'), 'An unresolved outcome must not qualify');
$expect(!AcademySnapshotReadService::conversionEligibleOutcome('delivered', ''), 'An unknown source must not qualify');

$reconnect = IntroAttendanceEvidenceService::presenceForSessions(array(
    (object) array('participant_account_digest' => 'teacher', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => '2026-12-12 10:10:00'),
    (object) array('participant_account_digest' => 'student', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => '2026-12-12 10:10:00'),
    (object) array('participant_account_digest' => 'teacher', 'join_at_utc' => '2026-12-12 10:11:00', 'leave_at_utc' => '2026-12-12 10:21:00'),
    (object) array('participant_account_digest' => 'student', 'join_at_utc' => '2026-12-12 10:11:00', 'leave_at_utc' => '2026-12-12 10:21:00'),
), '2026-12-12 10:00:00', '2026-12-12 10:45:00');
$expect(!empty($reconnect['eligible']) && (int) $reconnect['seconds'] === 1200, 'Two ten-minute reconnect segments must total the canonical twenty minutes');

$splitPresence = IntroAttendanceEvidenceService::assessmentForSessionsByConference(array(
    1 => array((object) array('participant_account_digest' => 'teacher', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => '2026-12-12 10:20:00')),
    2 => array((object) array('participant_account_digest' => 'student', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => '2026-12-12 10:20:00')),
), '2026-12-12 10:00:00', '2026-12-12 10:45:00');
$expect(empty($splitPresence['eligible']) && (int) $splitPresence['seconds'] === 0, 'A teacher alone in one conference and a student alone in another must never combine');

$multiConference = IntroAttendanceEvidenceService::assessmentForSessionsByConference(array(
    1 => array(
        (object) array('participant_account_digest' => 'teacher', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => '2026-12-12 10:10:00'),
        (object) array('participant_account_digest' => 'student', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => '2026-12-12 10:10:00'),
    ),
    2 => array(
        (object) array('participant_account_digest' => 'teacher', 'join_at_utc' => '2026-12-12 10:11:00', 'leave_at_utc' => '2026-12-12 10:21:00'),
        (object) array('participant_account_digest' => 'student', 'join_at_utc' => '2026-12-12 10:11:00', 'leave_at_utc' => '2026-12-12 10:21:00'),
    ),
), '2026-12-12 10:00:00', '2026-12-12 10:45:00');
$expect(!empty($multiConference['eligible']) && (int) $multiConference['seconds'] === 1200, 'Separate genuine conferences must union their co-presence intervals');

$overlappingConferences = IntroAttendanceEvidenceService::assessmentForSessionsByConference(array(
    1 => array(
        (object) array('participant_account_digest' => 'teacher', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => '2026-12-12 10:10:00'),
        (object) array('participant_account_digest' => 'student', 'join_at_utc' => '2026-12-12 10:00:00', 'leave_at_utc' => '2026-12-12 10:10:00'),
    ),
    2 => array(
        (object) array('participant_account_digest' => 'teacher', 'join_at_utc' => '2026-12-12 10:05:00', 'leave_at_utc' => '2026-12-12 10:15:00'),
        (object) array('participant_account_digest' => 'student', 'join_at_utc' => '2026-12-12 10:05:00', 'leave_at_utc' => '2026-12-12 10:15:00'),
    ),
), '2026-12-12 10:00:00', '2026-12-12 10:45:00');
$expect(empty($overlappingConferences['eligible']) && (int) $overlappingConferences['seconds'] === 900, 'Overlapping conference intervals must not be double counted');

$durableRecords = array(
    (object) array('id' => 1, 'start_time' => '2026-12-12 11:00:00', 'end_time' => '2026-12-12 11:50:00', 'confirmation_version' => 3),
    (object) array('id' => 2, 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00', 'confirmation_version' => 5),
    (object) array('id' => 3, 'start_time' => '2026-12-12 12:00:00', 'end_time' => '2026-12-12 12:50:00', 'confirmation_version' => 4),
    (object) array('id' => 4, 'start_time' => '2026-12-12 18:00:00', 'end_time' => '2026-12-12 18:50:00', 'confirmation_version' => 4),
    (object) array('id' => 5, 'start_time' => null, 'end_time' => null, 'confirmation_version' => 5),
    (object) array('id' => 6, 'start_time' => '2026-12-12 13:10:00', 'end_time' => '2026-12-12 14:00:00', 'confirmation_version' => null),
);
$boundRecords = IntroAttendanceEvidenceService::bindConferenceRecords(
    $durableRecords,
    '2026-12-12 13:00:00',
    '2026-12-12 13:50:00',
    array(strtotime('2026-12-12 11:00:00 UTC')),
    5
);
$expect(array_map(static fn(object $record): int => (int) $record->id, $boundRecords) === array(2), 'Only a record durably stamped with the current confirmation version may bind after a reschedule');

$expect(IntroAttendanceEvidenceService::bindConferenceRecords(array(
    (object) array('id' => 9, 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00', 'confirmation_version' => null),
), '2026-12-12 13:00:00', '2026-12-12 13:50:00', array(strtotime('2026-12-12 11:00:00 UTC')), 5) === array(), 'A legacy unstamped record is unbound once a reschedule exists');

$expect(IntroAttendanceEvidenceService::bindConferenceRecords(array(
    (object) array('id' => 10, 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00', 'confirmation_version' => 5),
), '2026-12-12 13:00:00', '2026-12-12 13:50:00', array(strtotime('2026-12-12 12:30:00 UTC')), 5, true) === array(), 'Overlapping occurrence windows stay unbound even when a record carries a stamp');

$expect(IntroAttendanceEvidenceService::bindConferenceRecords(array(
    (object) array('id' => 11, 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00', 'confirmation_version' => 5),
), '2026-12-12 13:00:00', '2026-12-12 13:50:00', array(0, -10), 5, true) === array(), 'Malformed reschedule history binds nothing');

$expect(array_map(static fn(object $record): int => (int) $record->id, IntroAttendanceEvidenceService::bindConferenceRecords(array(
    (object) array('id' => 1, 'start_time' => '2026-12-12 11:00:00', 'end_time' => '2026-12-12 11:50:00'),
    (object) array('id' => 2, 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00'),
), '2026-12-12 13:00:00', '2026-12-12 13:50:00')) === array(1, 2), 'Without a reschedule every retained record stays available to the canonical presence window');

$expect(IntroAttendanceEvidenceService::bindConferenceRecords(array(
    (object) array('id' => 7, 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00'),
), 'not-a-date', '2026-12-12 13:50:00') === array(), 'An occurrence without a valid interval must bind nothing');

$expect(array_map(static fn(object $record): int => (int) $record->id, IntroAttendanceEvidenceService::bindConferenceRecords(array(
    (object) array('id' => 31, 'space_name' => 'spaces/current', 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00'),
    (object) array('id' => 32, 'space_name' => 'spaces/old', 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00'),
    (object) array('id' => 33, 'space_name' => null, 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00'),
), '2026-12-12 13:00:00', '2026-12-12 13:50:00', array(), 0, false, true, 'spaces/current')) === array(31), 'Introductory occurrence binding must keep only records hosted in the classroom current space');
$expect(IntroAttendanceEvidenceService::bindConferenceRecords(array(
    (object) array('id' => 34, 'space_name' => 'spaces/current', 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00'),
), '2026-12-12 13:00:00', '2026-12-12 13:50:00', array(), 0, false, true, '') === array(), 'Missing expected classroom space must bind no intro records');

$rescheduledClassroom = (object) array('starts_at_utc' => '2026-12-12 13:00:00', 'ends_at_utc' => '2026-12-12 13:50:00');
$previousStarts = array(strtotime('2026-12-12 11:00:00 UTC'));
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($rescheduledClassroom, '2026-12-12 13:00:00', $previousStarts, 5) === 5, 'A replacement record inside the current window is stamped with the current confirmation version');
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($rescheduledClassroom, '2026-12-12 11:00:00', $previousStarts, 5) === 0, 'An old occurrence record is never stamped for the replacement');
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($rescheduledClassroom, '2026-12-12 12:00:00', $previousStarts, 5) === 0, 'An equidistant record is ambiguous and is not stamped');
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($rescheduledClassroom, '2026-12-12 15:00:00', $previousStarts, 5) === 0, 'A record outside the current window is not stamped');
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($rescheduledClassroom, '2026-12-12 13:00:00', $previousStarts, 0) === 0, 'A missing confirmation version can never stamp a record');
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($rescheduledClassroom, '2026-12-12 13:00:00', $previousStarts, 5, true, false) === 0, 'A recorded reschedule with incomplete history can never stamp a record');
$expect(IntroAttendanceEvidenceService::bindConferenceRecords(array(
    (object) array('id' => 21, 'start_time' => '2026-12-12 13:00:00', 'end_time' => '2026-12-12 13:50:00', 'confirmation_version' => 5),
), '2026-12-12 13:00:00', '2026-12-12 13:50:00', $previousStarts, 5, true, false) === array(), 'A recorded reschedule with incomplete history binds nothing even when a stamp matches');
$wideClassroom = (object) array('starts_at_utc' => '2026-12-12 10:35:00', 'ends_at_utc' => '2026-12-12 11:05:00');
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($wideClassroom, '2026-12-12 10:34:00', array(strtotime('2026-12-12 10:00:00 UTC')), 5, true, true) === 0, 'A record inside the previous discovery window is ambiguous even when the scheduled slots do not overlap');
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($wideClassroom, '2026-12-12 10:34:00', array(strtotime('2026-12-12 09:00:00 UTC')), 5, true, true) === 5, 'A record outside every previous discovery window is stamped');
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($rescheduledClassroom, '2026-12-12 13:00:00', array(strtotime('2026-12-12 12:30:00 UTC')), 5, true) === 0, 'Overlapping occurrence windows are never stamped');
$expect(IntroAttendanceEvidenceService::stampOccurrenceVersion($rescheduledClassroom, '2026-12-12 13:00:00', array(0, -10), 5, true) === 0, 'Malformed reschedule history is never stamped');

$rate = AcademySnapshotReadService::conversionPercentage(1, 3);
$expect($rate['available'] === true && $rate['value'] === 33 && $rate['label'] === '33%', 'A real rate must show numerator/denominator as a percentage');
$rate = AcademySnapshotReadService::conversionPercentage(0, 0);
$expect($rate['available'] === false && $rate['value'] === null && $rate['label'] === 'Unavailable', 'A zero denominator must show Unavailable, never 0%');
$rate = AcademySnapshotReadService::conversionPercentage(5, 0);
$expect($rate['available'] === false, 'A zero denominator must stay unavailable even with a stray numerator');
$rate = AcademySnapshotReadService::conversionPercentage(0, 5);
$expect($rate['available'] === true && $rate['value'] === 0, 'A real zero out of five is a real 0%');

// 6. The empty snapshot carries every shell key and starts as unavailable, not zero.
$empty = AcademySnapshotReadService::emptySnapshot(array('academy' => array('zone' => 'Australia/Brisbane')));
foreach (array('generated_at_utc', 'clocks', 'intros', 'terms', 'read_health') as $key) {
    $expect(array_key_exists($key, $empty), 'Missing snapshot key: ' . $key);
}
foreach (array('active', 'coordination', 'today', 'completed', 'enrolled', 'not_converted', 'conversion') as $key) {
    $expect(array_key_exists($key, $empty['intros']), 'Missing intro snapshot key: ' . $key);
}
foreach (array('active', 'scheduled_today', 'scheduled_next_7', 'ending', 'almost_ending', 'closed_overdue') as $key) {
    $expect(array_key_exists($key, $empty['terms']), 'Missing Term snapshot key: ' . $key);
}
$expect($empty['intros']['active'] === null, 'An unread intro metric must be null, not zero');
$expect($empty['intros']['conversion']['label'] === 'Unavailable', 'An unread conversion rate must be unavailable');
$expect($empty['read_health']['status'] === 'ok', 'The empty snapshot starts healthy until a read is attempted');

// 7. The sort allowlist is closed, direction-safe and stable.
$normalised = AcademyTableSort::normalise('student', 'DESC', AcademyTableSort::INTRO_COLUMNS);
$expect($normalised === array('key' => 'student', 'direction' => 'desc'), 'An allowlisted key and direction must survive normalisation');
$expect(AcademyTableSort::normalise('drop-table', 'asc', AcademyTableSort::INTRO_COLUMNS)['key'] === '', 'An unknown key must never reach a comparator');
$expect(AcademyTableSort::normalise('student', 'sideways', AcademyTableSort::INTRO_COLUMNS)['direction'] === 'asc', 'An unknown direction must fall back to ascending');
$expect(AcademyTableSort::defaultDirection('booked') === 'desc' && AcademyTableSort::defaultDirection('student') === 'asc', 'Date columns must default to newest first');
$expect(AcademyTableSort::nextDirection('student', 'asc', 'student', 'asc') === 'desc', 'The active column must toggle direction');
$expect(AcademyTableSort::nextDirection('teacher', 'asc', 'student', 'asc') === 'asc', 'A new column must start in its default direction');

$rows = array(
    array('request_id' => 2, 'student_name' => 'Zed', 'starts_at_utc' => '2026-12-12 10:00:00'),
    array('request_id' => 1, 'student_name' => 'Ada', 'starts_at_utc' => '2026-12-13 10:00:00'),
    array('request_id' => 3, 'student_name' => '', 'starts_at_utc' => ''),
    array('request_id' => 4, 'student_name' => 'Ada', 'starts_at_utc' => '2026-12-11 10:00:00'),
);
$sorted = AcademyTableSort::sort($rows, 'student', 'asc', 'intro');
$expect(array_column($sorted, 'request_id') === array(1, 4, 2, 3), 'Student order must be stable and keep empty values last');
$sorted = AcademyTableSort::sort($rows, 'student', 'desc', 'intro');
$expect(array_column($sorted, 'request_id') === array(2, 1, 4, 3), 'Empty values must stay last in both directions');
$sorted = AcademyTableSort::sort($rows, 'booked', 'asc', 'intro');
$expect(array_column($sorted, 'request_id') === array(4, 2, 1, 3), 'Booked time is an allowlisted instant sort');
$expect(AcademyTableSort::sort($rows, 'not_a_column', 'asc', 'intro') === $rows, 'An unknown column must leave the rows untouched');
$expect(AcademyTableSort::normalise('student; DROP TABLE wp_users', 'asc', AcademyTableSort::INTRO_COLUMNS)['key'] === '', 'An SQL-shaped key must never reach the allowlist');
$expect(AcademyTableSort::sort($rows, 'student; DROP TABLE wp_users', 'asc', 'intro') === $rows, 'An SQL-shaped key must leave the rows untouched');

// 8. A schedule refusal after Lesson creation is described precisely, never with raw driver detail.
$expect(CanonicalStandardClassCreationService::scheduleRefusalSentence('teacher_slot_conflict') === 'the Teacher already has a class at that time.', 'A Teacher conflict must be named');
$expect(CanonicalStandardClassCreationService::scheduleRefusalSentence('lesson_suspended_under_bcp_001') === 'the class is protected by the active emergency academy suspension; reopen the suspension or record an individually authorised Teacher exemption before scheduling.', 'A protected suspension occurrence must have a precise partial-success sentence');
$expect(CanonicalStandardClassCreationService::scheduleRefusalSentence('schedule_start_not_future') === 'the requested time is not in the future.', 'A past time must be named');
$expect(CanonicalStandardClassCreationService::scheduleRefusalSentence('schedule_start_not_future: SQLSTATE[HY000]') === 'the schedule authority refused the requested time.', 'Driver detail must never be echoed');

/**
 * A minimal query-shape double. It models two attended intros: one delivered
 * non-automatic intro with no preparation row (denominator only) and one with a
 * received payment plus the linked canonical enrolment (denominator and numerator).
 */
final class DznAcademySnapshotFakeWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var list<string> */
    public array $queries = array();
    public object $termCommand;
    public object $termRow;

    public function __construct() {
        $this->termCommand = (object) array(
            'command_domain' => 'canonical_term_v1',
            'operation' => 'create',
            'enrolment_id' => 42,
            'expected_term_id' => null,
            'expected_from_state' => null,
            'result_term_id' => 999,
            'result_state' => 'authorised',
            'command_payload_digest' => CanonicalTermIdempotency::payloadDigest(array(
                'domain' => 'canonical_term_v1',
                'operation' => 'create',
                'enrolment_id' => 42,
                'facts' => array(
                    'expected_latest_term_id' => null,
                    'expected_latest_state' => null,
                    'reason_code' => 'canonical_term_created',
                    'evidence_channel' => 'staff_record',
                    'evidence_reference_digest' => CanonicalTermIdempotency::evidenceDigest('academy-create-term:42:runtime-term-replay'),
                    'evidence_at' => '2020-01-01 00:00:00',
                ),
            )),
        );
        $this->termRow = (object) array('id' => 999, 'enrolment_id' => 42, 'lifecycle_state' => 'authorised');
    }

    public function prepare(string $sql, ...$args): string { return $sql; }

    public function get_var(string $sql): int {
        $this->queries[] = $sql;
        $this->last_error = '';
        if (str_contains($sql, 'booking_allocation_offers') && str_contains($sql, 'COUNT(*)')) return 2;
        if (str_contains($sql, 'c.ends_at_utc>=')) return 3;
        if (str_contains($sql, 'c.starts_at_utc>=')) return 1;
        if (str_contains($sql, 'COALESCE(cr.expires_at')) return 4;
        if (str_contains($sql, 'post_intro_preparations lp')) return 2;
        if (str_contains($sql, "o.source<>'automatic_completion'")) return 1;
        if (str_contains($sql, 'post_intro_preparations pp')) return 1;
        return 0;
    }

    /** @return list<string> */
    public function get_col(string $sql): array {
        $this->queries[] = $sql;
        $this->last_error = '';
        return array();
    }

    /** @return list<object> */
    public function get_results(string $sql): array {
        $this->queries[] = $sql;
        $this->last_error = '';
        return array();
    }

    public function get_row(string $sql): ?object {
        $this->queries[] = $sql;
        $this->last_error = '';
        if (str_contains($sql, 'term_commands')) return $this->termCommand;
        if (str_contains($sql, 'dzn_terms') && str_contains($sql, 'WHERE id=')) return $this->termRow;
        if (str_contains($sql, 'COUNT(DISTINCT CASE WHEN')) return (object) array('today' => 2, 'next7' => 8);
        return null;
    }
}

// 9. The snapshot query shapes: denominator attendance without preparation, numerator
// payment + canonical linkage, disjoint active groups, and both scheduled-class truths.
$GLOBALS['wpdb'] = new DznAcademySnapshotFakeWpdb();
$snapshotWithDb = (new AcademySnapshotReadService())->snapshot($instant);
$expect($snapshotWithDb['intros']['coordination'] === 2, 'Coordination must be the authoritative awaiting count');
$expect($snapshotWithDb['intros']['active'] === 5, 'Active Intros must be coordination plus confirmed without overlap');
$expect($snapshotWithDb['intros']['conversion']['denominator'] === 2, 'A delivered non-automatic intro without a preparation must still count as attended');
$expect($snapshotWithDb['intros']['conversion']['numerator'] === 1, 'Only the attended intro with payment and canonical linkage counts as converted');
$expect($snapshotWithDb['intros']['conversion']['percentage'] === 50, 'One of two attended intros must be 50%');
$expect($snapshotWithDb['intros']['not_converted'] === 1, 'The attended non-converted remainder must stay distinct from the numerator');
$expect($snapshotWithDb['terms']['scheduled_today'] === 2 && $snapshotWithDb['terms']['scheduled_next_7'] === 8, 'Scheduled classes must keep the Brisbane today/next-7 buckets');

$queries = $GLOBALS['wpdb']->queries;
$findQuery = static function (callable $match) use ($queries): string {
    foreach ($queries as $query) if ($match($query)) return $query;
    return '';
};
$denominatorSql = $findQuery(static fn(string $sql): bool => str_contains($sql, "o.source<>'automatic_completion'") && str_contains($sql, 'post_intro_preparations lp'));
$expect($denominatorSql !== '' && str_contains($denominatorSql, 'COUNT(DISTINCT r.id)'), 'The denominator must count distinct attended intros');
$expect($denominatorSql !== '' && str_contains($denominatorSql, "le.record_model") && str_contains($denominatorSql, 'legacy_phase1'), 'The denominator must identify the legacy Enrolment link');
$expect($denominatorSql !== '' && str_contains($denominatorSql, 'post_intro_preparations pp'), 'A legacy-linked intro may qualify only through canonical payment lineage');
$expect($denominatorSql !== '' && str_contains($denominatorSql, 'NOT (EXISTS') && str_contains($denominatorSql, 'OR EXISTS'), 'The denominator must negate the whole legacy predicate, not only its first link');
$expect($denominatorSql !== '' && str_contains($denominatorSql, "o.source<>'administrator_completion'") && !str_contains($denominatorSql, 'meet_participant_sessions') && !str_contains($denominatorSql, 'TIMESTAMPDIFF'), 'Administrator completion must use canonical attendance evidence, not a SQL overlap interpretation, in the denominator');
$expect($denominatorSql !== '' && str_contains($denominatorSql, "cc.state='cancelled'") && str_contains($denominatorSql, "'student_no_show'"), 'A delivered outcome followed by cancellation or no-show must leave the denominator');
$numeratorSql = $findQuery(static fn(string $sql): bool => str_contains($sql, "o.source<>'automatic_completion'") && str_contains($sql, 'post_intro_preparations pp') && !str_contains($sql, 'post_intro_preparations lp'));
$expect($numeratorSql !== '' && str_contains($numeratorSql, 'COUNT(DISTINCT r.id)'), 'The numerator must count distinct paid intros');
$expect($numeratorSql !== '' && str_contains($numeratorSql, "o.source<>'administrator_completion'") && !str_contains($numeratorSql, 'meet_participant_sessions') && !str_contains($numeratorSql, 'TIMESTAMPDIFF'), 'Administrator completion must use canonical attendance evidence, not a SQL overlap interpretation, in the numerator');
$expect($numeratorSql !== '' && str_contains($numeratorSql, "cc.state='cancelled'") && str_contains($numeratorSql, "'student_no_show'"), 'A delivered outcome followed by cancellation or no-show must leave the numerator');
$expect($numeratorSql !== '' && str_contains($numeratorSql, 'pcc.enrolment_id=pe.id'), 'The numerator must require the case-owned canonical Enrolment');
$expect($numeratorSql !== '' && str_contains($numeratorSql, 'pcl.booking_request_id=o.booking_request_id'), 'The numerator must link the case lesson to the same intro');
$expect($numeratorSql !== '' && str_contains($numeratorSql, "pp.state IN ('payment_received','activated')"), 'The numerator must require received or activated payment');
$expect($numeratorSql !== '' && str_contains($numeratorSql, 'canonical_continuation_cases scc') && str_contains($numeratorSql, 'scc.intro_ends_at_utc<>sc.ends_at_utc'), 'The numerator must compare the staged occurrence with the current confirmation');
$expect($numeratorSql !== '' && str_contains($numeratorSql, 'po.occurred_at<>pc.ends_at_utc'), 'Provider-style outcome occurrence ends must be compared with the current confirmation');
$coordinationSql = $findQuery(static fn(string $sql): bool => str_contains($sql, 'booking_allocation_offers') && str_contains($sql, 'COUNT(*)'));
$expect($coordinationSql !== '' && str_contains($coordinationSql, 'booking_request_confirmations ac') && str_contains($coordinationSql, 'NOT EXISTS'), 'Coordination must exclude any request that already has a confirmation');
$confirmedSql = $findQuery(static fn(string $sql): bool => str_contains($sql, 'c.ends_at_utc>='));
$expect($confirmedSql !== '' && str_contains($confirmedSql, 'booking_request_confirmations c') && str_contains($confirmedSql, 'c.id=(SELECT MAX(c2.id)'), 'Confirmed active intros must use the latest confirmation');
$expect($confirmedSql !== '' && str_contains($confirmedSql, "resolution_state='teacher_confirmed'"), 'Confirmed active intros must include closed/teacher_confirmed requests');
$scheduledSql = $findQuery(static fn(string $sql): bool => str_contains($sql, 'COUNT(DISTINCT CASE WHEN'));
$expect($scheduledSql !== '' && str_contains($scheduledSql, 'canonical_lesson_schedule_versions csv') && str_contains($scheduledSql, 'lesson_schedule_versions lsv'), 'Scheduled classes must count both schedule truths');
$expect($scheduledSql !== '' && str_contains($scheduledSql, 'NOT EXISTS') && str_contains($scheduledSql, 'lsv.id=l.current_schedule_version_id'), 'Legacy classes must yield to the canonical occurrence');

// 10. A Term retry resolves its durable command before the expected-position check.
$termReplay = (new AcademyQuickActionService())->createTerm(array(
    'enrolment_id' => 42,
    'evidence_reference' => 'runtime-term-replay',
    'evidence_at' => '2020-01-01 00:00:00',
), '00000000-0000-4000-8000-000000000000');
$expect((int) $termReplay['term_id'] === 999, 'A Term replay must return the original Term');
$expect(!empty($termReplay['idempotent']), 'A Term replay must identify itself as idempotent');
$expect(str_contains($termReplay['message'], 'already created'), 'A Term replay must keep the original result message honest');

$changedReference = null;
try {
    (new AcademyQuickActionService())->createTerm(array(
        'enrolment_id' => 42,
        'evidence_reference' => 'changed-term-reference',
        'evidence_at' => '2020-01-01 00:00:00',
    ), '00000000-0000-4000-8000-000000000000');
} catch (\Throwable $error) {
    $changedReference = $error;
}
$expect($changedReference !== null && $changedReference->getMessage() === 'Idempotency conflict', 'A changed evidence reference under the same key must be refused');

$changedTime = null;
try {
    (new AcademyQuickActionService())->createTerm(array(
        'enrolment_id' => 42,
        'evidence_reference' => 'runtime-term-replay',
        'evidence_at' => '2020-01-02 00:00:00',
    ), '00000000-0000-4000-8000-000000000000');
} catch (\Throwable $error) {
    $changedTime = $error;
}
$expect($changedTime !== null && $changedTime->getMessage() === 'Idempotency conflict', 'A changed evidence instant under the same key must be refused');

echo "Academy dashboard shell unit passed\n";
