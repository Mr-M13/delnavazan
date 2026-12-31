<?php
/**
 * Disposable WordPress/MariaDB proof for instrument-scoped availability.
 *
 * This exercises the real self-service clear operation, persisted rules and
 * the administrator coverage projection. It must only run in the disposable
 * local runtime via the matching runner.
 */
if (getenv('DZN_TEACHER_AVAILABILITY_INSTRUMENT_RUNTIME') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Teacher instrument availability runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\{CatalogueService, InstrumentCoverageClockReadService, TeacherAcceptingStateService, TeacherAvailabilityService, TeacherService, TeachingEligibilityService};

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$suffix = substr(hash('sha256', wp_generate_uuid4()), 0, 10);
$admin = 1;
wp_set_current_user($admin);

$catalogue = new CatalogueService();
$first = $catalogue->setupInstrument(array('name' => 'Runtime Scope A ' . $suffix, 'standard_duration_minutes' => 30, 'gap_between_lessons_minutes' => 0, 'introductory_lesson_billing' => 'free'));
$second = $catalogue->setupInstrument(array('name' => 'Runtime Scope B ' . $suffix, 'standard_duration_minutes' => 30, 'gap_between_lessons_minutes' => 0, 'introductory_lesson_billing' => 'free'));
$instrumentA = (int) $first['instrument_id'];
$instrumentB = (int) $second['instrument_id'];
$courseA = (int) $first['introductory_course_id'];
$courseB = (int) $second['introductory_course_id'];
$third = $catalogue->setupInstrument(array('name' => 'Runtime Scope C ' . $suffix, 'standard_duration_minutes' => 30, 'gap_between_lessons_minutes' => 0, 'introductory_lesson_billing' => 'free'));
$instrumentC = (int) $third['instrument_id'];
$courseC = (int) $third['introductory_course_id'];
$fourth = $catalogue->setupInstrument(array('name' => 'Runtime Scope D ' . $suffix, 'standard_duration_minutes' => 30, 'gap_between_lessons_minutes' => 0, 'introductory_lesson_billing' => 'free'));
$instrumentD = (int) $fourth['instrument_id'];
$courseD = (int) $fourth['introductory_course_id'];

$teacher = (new TeacherService())->create(array('display_name' => 'Runtime instrument scope ' . $suffix, 'email' => 'runtime-scope-' . $suffix . '@example.invalid', 'timezone' => 'UTC'));
$now = gmdate('Y-m-d H:i:s');
$assert($wpdb->insert($p . 'teacher_onboarding_states', array('teacher_id' => $teacher, 'state' => 'active', 'readiness_state' => 'ready', 'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $admin, 'updated_by' => $admin)) === 1, 'Unable to persist ready Teacher state.');
(new TeachingEligibilityService())->setEligibility(array('teacher_id' => $teacher, 'course_id' => $courseA, 'status' => 'active', 'reason_code' => 'runtime_fixture'));
(new TeachingEligibilityService())->setEligibility(array('teacher_id' => $teacher, 'course_id' => $courseB, 'status' => 'active', 'reason_code' => 'runtime_fixture'));
(new TeachingEligibilityService())->setEligibility(array('teacher_id' => $teacher, 'course_id' => $courseC, 'status' => 'active', 'reason_code' => 'runtime_fixture'));
(new TeachingEligibilityService())->setEligibility(array('teacher_id' => $teacher, 'course_id' => $courseD, 'status' => 'active', 'reason_code' => 'runtime_fixture'));
(new TeacherAcceptingStateService())->set(array('teacher_id' => $teacher, 'state' => 'accepting', 'reason_code' => 'runtime_fixture'));

$availability = new TeacherAvailabilityService();
$availability->setProfile(array('teacher_id' => $teacher, 'timezone' => 'UTC', 'status' => 'active', 'reason_code' => 'runtime_fixture'));
// Each instrument gets a distinct Monday window. These are real rows written
// through the service, not fixture-only source strings or mocked availability.
$availability->setRecurringRule(array('teacher_id' => $teacher, 'instrument_id' => $instrumentA, 'weekday' => 1, 'local_start_time' => '09:00:00', 'local_end_time' => '12:00:00', 'state' => 'preferred', 'timezone' => 'UTC', 'status' => 'active', 'reason_code' => 'runtime_fixture'));
$availability->setRecurringRule(array('teacher_id' => $teacher, 'instrument_id' => $instrumentB, 'weekday' => 1, 'local_start_time' => '13:00:00', 'local_end_time' => '16:00:00', 'state' => 'preferred', 'timezone' => 'UTC', 'status' => 'active', 'reason_code' => 'runtime_fixture'));

$teacherUser = wp_insert_user(array('user_login' => 'dzn-runtime-scope-' . $suffix, 'user_pass' => wp_generate_password(32, true, true), 'user_email' => 'runtime-scope-user-' . $suffix . '@example.invalid', 'role' => 'dzn_teacher'));
$assert(!is_wp_error($teacherUser), 'Unable to create the linked runtime Teacher user.');
$assert($wpdb->insert($p . 'teacher_principal_links', array('teacher_id' => $teacher, 'wordpress_user_id' => (int) $teacherUser, 'status' => 'active', 'linked_at' => $now, 'linked_by' => $admin)) === 1, 'Unable to link the runtime Teacher user.');

wp_set_current_user((int) $teacherUser);
(new TeacherAvailabilityService())->configureOwnInstrument($instrumentA);
wp_set_current_user($admin);

$activeA = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active'", $teacher, $instrumentA));
$inactiveA = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='inactive' AND reason_code='teacher_self_service_instrument_cleared'", $teacher, $instrumentA));
$activeB = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active'", $teacher, $instrumentB));
$configuredA = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_instrument_states WHERE teacher_id=%d AND instrument_id=%d AND status='configured'", $teacher, $instrumentA));
$assert($activeA === 0 && $inactiveA > 0 && $configuredA === 1, 'Configured-empty must retire the instrument’s persisted active rules and record its state.');
$assert($activeB > 0, 'Clearing one instrument must not retire another instrument’s rules.');

$monday = (new DateTimeImmutable('next monday', new DateTimeZone('UTC')))->format('Y-m-d');
$assert($availability->coverage($teacher, $monday . ' 09:00:00', $monday . ' 09:30:00', $instrumentA) === null, 'A configured-empty instrument must have no effective coverage.');
$assert($availability->coverage($teacher, $monday . ' 13:00:00', $monday . ' 13:30:00', $instrumentB) === 'preferred', 'The other instrument must retain its own effective coverage.');

$find = static function (array $overview, int $instrument): ?array {
    foreach ((array) ($overview['instruments'] ?? array()) as $row) if ((int) ($row['id'] ?? 0) === $instrument) return $row;
    return null;
};
$segment = static function (array $row, int $minute): ?array {
    foreach ((array) ($row['clocks'][1]['segments'] ?? array()) as $candidate) if ((int) ($candidate['minute'] ?? -1) === $minute) return $candidate;
    return null;
};
$clock = new InstrumentCoverageClockReadService();
$all = $clock->admin(array('date' => $monday, 'timezone' => 'UTC'));
$rowA = $find($all, $instrumentA); $rowB = $find($all, $instrumentB);
$aAtNine = $rowA ? $segment($rowA, 9 * 60) : null; $bAtThirteen = $rowB ? $segment($rowB, 13 * 60) : null;
$assert($aAtNine !== null && (int) $aAtNine['teacher_count'] === 0, 'The all-instruments overview must show the cleared instrument without coverage.');
$assert($bAtThirteen !== null && (int) $bAtThirteen['teacher_count'] === 1, 'The all-instruments overview must read the other card in its own instrument scope.');

$selected = (new InstrumentCoverageClockReadService())->admin(array('date' => $monday, 'timezone' => 'UTC', 'instrument_id' => $instrumentA));
$selectedB = $find($selected, $instrumentB); $selectedBAtThirteen = $selectedB ? $segment($selectedB, 13 * 60) : null;
$assert($selectedBAtThirteen !== null && (int) $selectedBAtThirteen['teacher_count'] === 1, 'Selecting one instrument must not reuse its facts for another instrument card.');

// The interactive planner saves a whole instrument week atomically and must
// preserve legacy inheritance rules for instruments that are not configured.
wp_set_current_user($admin);
$availability->setRecurringRule(array('teacher_id' => $teacher, 'weekday' => 1, 'local_start_time' => '06:00:00', 'local_end_time' => '07:00:00', 'state' => 'preferred', 'timezone' => 'UTC', 'status' => 'active', 'reason_code' => 'runtime_legacy'));
$assert($availability->coverage($teacher, $monday . ' 06:15:00', $monday . ' 06:45:00', $instrumentC) === 'preferred', 'An unconfigured instrument must inherit the legacy unscoped schedule.');

wp_set_current_user((int) $teacherUser);
$availability->replaceOwnWeeklySchedule($instrumentB, array(
    array('weekday' => 2, 'start' => '08:00', 'end' => '10:00'),
    array('weekday' => 2, 'start' => '15:00', 'end' => '22:00'),
));
$tuesday = (new DateTimeImmutable('next tuesday', new DateTimeZone('UTC')))->format('Y-m-d');
$activeB = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active'", $teacher, $instrumentB));
$configuredB = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_instrument_states WHERE teacher_id=%d AND instrument_id=%d AND status='configured'", $teacher, $instrumentB));
$assert($activeB === 2 && $configuredB === 1, 'The planner save must persist both ranges and the explicit instrument state.');
$assert($availability->coverage($teacher, $tuesday . ' 08:30:00', $tuesday . ' 09:00:00', $instrumentB) === 'preferred', 'The first planner range must be effective.');
$assert($availability->coverage($teacher, $tuesday . ' 15:30:00', $tuesday . ' 16:00:00', $instrumentB) === 'preferred', 'The second planner range must be effective.');
$assert($availability->coverage($teacher, $tuesday . ' 11:00:00', $tuesday . ' 11:30:00', $instrumentB) === null, 'A gap between planner ranges must remain unavailable.');
$availability->replaceOwnWeeklySchedule($instrumentC, array());
$assert($availability->coverage($teacher, $monday . ' 06:15:00', $monday . ' 06:45:00', $instrumentC) === null, 'An explicit instrument schedule must stop legacy inheritance for that instrument.');
$availability->replaceOwnWeeklySchedule($instrumentC, array(array('weekday' => 3, 'start' => '10:00', 'end' => '12:00')));
$wednesday = (new DateTimeImmutable('next wednesday', new DateTimeZone('UTC')))->format('Y-m-d');
$assert($availability->coverage($teacher, $wednesday . ' 10:30:00', $wednesday . ' 11:00:00', $instrumentC) === 'preferred', 'An instrument must return to an explicit schedule after its empty state is cleared.');

$availability->replaceOwnWeeklySchedule($instrumentB, array());
$activeB = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active'", $teacher, $instrumentB));
$assert($activeB === 0, 'Saving an empty planner week must retire the instrument’s active rules.');
$assert($availability->coverage($teacher, $tuesday . ' 08:30:00', $tuesday . ' 09:00:00', $instrumentB) === null, 'An explicitly empty instrument must have no effective availability.');

$availability->replaceOwnWeeklySchedule($instrumentB, array(array('weekday' => 2, 'start' => '09:00', 'end' => '11:00')));
$activeB = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active'", $teacher, $instrumentB));
$assert($activeB === 1, 'Adding hours after an empty state must clear the empty state and persist the new range.');
$assert($availability->coverage($teacher, $tuesday . ' 09:30:00', $tuesday . ' 10:00:00', $instrumentB) === 'preferred', 'Availability must return after the explicit empty state is cleared.');

// Multiple same-day periods, including adjacent periods and a newly added
// period, must persist independently without rewriting other periods/days or
// other instruments, and must feed the same coverage authority used by booking.
wp_set_current_user((int) $teacherUser);
$availability->replaceOwnWeeklySchedule($instrumentC, array(
    array('weekday' => 4, 'start' => '09:00', 'end' => '10:00'),
    array('weekday' => 4, 'start' => '10:00', 'end' => '11:00'),
    array('weekday' => 4, 'start' => '14:00', 'end' => '15:30'),
));
$cRows = $wpdb->get_results($wpdb->prepare("SELECT weekday,local_start_time,local_end_time,state FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active' ORDER BY weekday,local_start_time", $teacher, $instrumentC), ARRAY_A);
$assert(is_array($cRows) && count($cRows) === 3, 'Adjacent and separate same-day periods must remain three active rows.');
$assert($cRows[0]['weekday'] === '4' && $cRows[0]['local_start_time'] === '09:00:00' && $cRows[0]['local_end_time'] === '10:00:00', 'First adjacent period must persist unchanged.');
$assert($cRows[1]['weekday'] === '4' && $cRows[1]['local_start_time'] === '10:00:00' && $cRows[1]['local_end_time'] === '11:00:00', 'Second adjacent period must persist independently, not merged.');
$assert($cRows[2]['weekday'] === '4' && $cRows[2]['local_start_time'] === '14:00:00' && $cRows[2]['local_end_time'] === '15:30:00', 'Separate third period must persist unchanged.');
$thursday = (new DateTimeImmutable('next thursday', new DateTimeZone('UTC')))->format('Y-m-d');
$assert($availability->coverage($teacher, $thursday . ' 09:30:00', $thursday . ' 10:00:00', $instrumentC) === 'preferred', 'First adjacent period must be effective for downstream scheduling.');
$assert($availability->coverage($teacher, $thursday . ' 10:30:00', $thursday . ' 11:00:00', $instrumentC) === 'preferred', 'Second adjacent period must be effective for downstream scheduling.');
$assert($availability->coverage($teacher, $thursday . ' 15:00:00', $thursday . ' 15:30:00', $instrumentC) === 'preferred', 'Third same-day period must be effective for downstream scheduling.');
$assert($availability->coverage($teacher, $thursday . ' 12:00:00', $thursday . ' 12:30:00', $instrumentC) === null, 'Gap between same-day periods must remain unavailable.');
$bBefore = $wpdb->get_results($wpdb->prepare("SELECT weekday,local_start_time,local_end_time FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active' ORDER BY id", $teacher, $instrumentB), ARRAY_A);
$availability->replaceOwnWeeklySchedule($instrumentC, array(
    array('weekday' => 4, 'start' => '09:00', 'end' => '10:00'),
    array('weekday' => 4, 'start' => '10:00', 'end' => '11:00'),
    array('weekday' => 4, 'start' => '14:00', 'end' => '15:30'),
    array('weekday' => 4, 'start' => '16:00', 'end' => '17:00'),
));
$cRowsAfter = $wpdb->get_results($wpdb->prepare("SELECT weekday,local_start_time,local_end_time,state FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active' ORDER BY weekday,local_start_time", $teacher, $instrumentC), ARRAY_A);
$assert(is_array($cRowsAfter) && count($cRowsAfter) === 4, 'Adding a fourth period must persist four active rows.');
$assert(array_slice($cRowsAfter, 0, 3) === $cRows, 'Adding a period must not alter previously saved periods.');
$assert($availability->coverage($teacher, $thursday . ' 16:30:00', $thursday . ' 17:00:00', $instrumentC) === 'preferred', 'Newly added same-day period must become effective.');
$bAfter = $wpdb->get_results($wpdb->prepare("SELECT weekday,local_start_time,local_end_time FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active' ORDER BY id", $teacher, $instrumentB), ARRAY_A);
$assert($bAfter === $bBefore, 'Saving one instrument must not modify another instrument schedule.');
$friday = (new DateTimeImmutable('next friday', new DateTimeZone('UTC')))->format('Y-m-d');
$assert($availability->coverage($teacher, $friday . ' 09:30:00', $friday . ' 10:00:00', $instrumentC) === null, 'Periods must remain scoped to their weekday.');

// An untouched requestable period must remain the same active fact/state across
// a later planner save; a newly added period gets preferred.
wp_set_current_user($admin);
$availability->setRecurringRule(array('teacher_id' => $teacher, 'instrument_id' => $instrumentC, 'weekday' => 5, 'local_start_time' => '08:00:00', 'local_end_time' => '09:00:00', 'state' => 'requestable', 'timezone' => 'UTC', 'status' => 'active', 'reason_code' => 'runtime_requestable'));
$requestableBefore = $wpdb->get_row($wpdb->prepare("SELECT id,state,status,version,local_start_time,local_end_time FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND weekday=5 AND status='active'", $teacher, $instrumentC), ARRAY_A);
$assert(is_array($requestableBefore) && $requestableBefore['state'] === 'requestable', 'Requestable fixture period must persist as requestable.');
wp_set_current_user((int) $teacherUser);
$availability->replaceOwnWeeklySchedule($instrumentC, array(
    array('weekday' => 4, 'start' => '09:00', 'end' => '10:00'),
    array('weekday' => 4, 'start' => '10:00', 'end' => '11:00'),
    array('weekday' => 4, 'start' => '14:00', 'end' => '15:30'),
    array('weekday' => 4, 'start' => '16:00', 'end' => '17:00'),
    array('weekday' => 5, 'start' => '08:00', 'end' => '09:00', 'state' => 'requestable'),
    array('weekday' => 5, 'start' => '10:00', 'end' => '11:00'),
));
$requestableAfter = $wpdb->get_row($wpdb->prepare("SELECT id,state,status,version,local_start_time,local_end_time FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND weekday=5 AND status='active' AND local_start_time='08:00:00' AND local_end_time='09:00:00'", $teacher, $instrumentC), ARRAY_A);
$assert(is_array($requestableAfter) && $requestableAfter === $requestableBefore, 'An unchanged requestable period must remain the same active row, state and version after a planner save.');
$friday = (new DateTimeImmutable('next friday', new DateTimeZone('UTC')))->format('Y-m-d');
$assert($availability->coverage($teacher, $friday . ' 08:30:00', $friday . ' 08:45:00', $instrumentC) === 'requestable', 'The unchanged requestable period must remain effective as requestable.');
$assert($availability->coverage($teacher, $friday . ' 10:30:00', $friday . ' 10:45:00', $instrumentC) === 'preferred', 'A newly added period must be persisted as preferred.');
$newFridayState = $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND weekday=5 AND status='active' AND local_start_time='10:00:00' AND local_end_time='11:00:00'", $teacher, $instrumentC));
$assert($newFridayState === 'preferred', 'A newly added period must carry the preferred state.');

$legacy = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id IS NULL AND status='active'", $teacher));
$assert($legacy === 1, 'Planner saves must never retire or rewrite the legacy unscoped rule.');

// Materialising inherited unscoped periods must preserve a matching period's
// requestable state and leave the shared unscoped rules untouched; a newly
// added period is still preferred.
wp_set_current_user($admin);
$availability->setRecurringRule(array('teacher_id' => $teacher, 'weekday' => 2, 'local_start_time' => '04:00:00', 'local_end_time' => '05:00:00', 'state' => 'requestable', 'timezone' => 'UTC', 'status' => 'active', 'reason_code' => 'runtime_legacy_requestable'));
$unscopedBefore = $wpdb->get_results($wpdb->prepare("SELECT id,weekday,local_start_time,local_end_time,state,status,version FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id IS NULL AND status='active' ORDER BY id", $teacher), ARRAY_A);
$assert(is_array($unscopedBefore) && count($unscopedBefore) === 2, 'Two active legacy unscoped rules must exist before inherited materialisation.');
wp_set_current_user((int) $teacherUser);
$availability->replaceOwnWeeklySchedule($instrumentD, array(
    array('weekday' => 1, 'start' => '06:00', 'end' => '07:00'),
    array('weekday' => 2, 'start' => '04:00', 'end' => '05:00'),
    array('weekday' => 2, 'start' => '06:00', 'end' => '07:00'),
));
$dRows = $wpdb->get_results($wpdb->prepare("SELECT weekday,local_start_time,local_end_time,state FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id=%d AND status='active' ORDER BY weekday,local_start_time", $teacher, $instrumentD), ARRAY_A);
$assert(is_array($dRows) && count($dRows) === 3, 'Materialising inherited periods must persist three explicit instrument rules.');
$assert($dRows[0]['weekday'] === '1' && $dRows[0]['local_start_time'] === '06:00:00' && $dRows[0]['state'] === 'preferred', 'Inherited preferred period must stay preferred when materialised.');
$assert($dRows[1]['weekday'] === '2' && $dRows[1]['local_start_time'] === '04:00:00' && $dRows[1]['state'] === 'requestable', 'Matching inherited requestable period must remain requestable when materialised.');
$assert($dRows[2]['weekday'] === '2' && $dRows[2]['local_start_time'] === '06:00:00' && $dRows[2]['state'] === 'preferred', 'New period alongside inherited materialisation must be preferred.');
$assert($availability->coverage($teacher, $monday . ' 06:15:00', $monday . ' 06:45:00', $instrumentD) === 'preferred', 'Materialised inherited preferred period must remain effective.');
$assert($availability->coverage($teacher, $tuesday . ' 04:15:00', $tuesday . ' 04:45:00', $instrumentD) === 'requestable', 'Materialised inherited requestable period must remain effective as requestable.');
$assert($availability->coverage($teacher, $tuesday . ' 06:15:00', $tuesday . ' 06:45:00', $instrumentD) === 'preferred', 'New period next to inherited materialisation must become effective as preferred.');
$unscopedAfter = $wpdb->get_results($wpdb->prepare("SELECT id,weekday,local_start_time,local_end_time,state,status,version FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND instrument_id IS NULL AND status='active' ORDER BY id", $teacher), ARRAY_A);
$assert($unscopedAfter === $unscopedBefore, 'Saving a materialised instrument schedule must not retire or rewrite the shared unscoped rules.');

// A failed availability projection must render the unavailable state with no
// editable save form; after storage recovers the existing rules are untouched
// and cannot have been cleared by a failed-load empty save.
if (!function_exists('dzn_theme_platform_teacher_availability_planner')) { require_once dirname(__DIR__, 2) . '/theme/inc/platform-bridge.php'; }
if (!function_exists('dzn_theme_nonce_field')) { require_once dirname(__DIR__, 2) . '/theme/inc/nonce.php'; }
$catalogueRows = array((object) array('selected' => true, 'instrument_id' => $instrumentA, 'instrument' => 'Runtime Scope A'));
$plannerBefore = dzn_theme_platform_teacher_availability_planner($teacher, $catalogueRows, array(), array(), 0, 'UTC');
$assert(isset($plannerBefore['available']) && $plannerBefore['available'] === true, 'Planner must load normally before the unreadable-read fixture.');
$ruleCountBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND status='active'", $teacher));
$hiddenTable = $p . 'teacher_availability_rules__runtime_hidden';
$assert($wpdb->query("RENAME TABLE {$p}teacher_availability_rules TO {$hiddenTable}") !== false, 'Could not hide availability rules for the failed-read fixture.');
try {
    $unavailable = dzn_theme_platform_teacher_availability_planner($teacher, $catalogueRows, array(), array(), 0, 'UTC');
    $assert(isset($unavailable['available']) && $unavailable['available'] === false, 'An unreadable availability projection must be reported unavailable, not as an empty schedule.');
    $renderPlanner = static function (array $plannerModel): string {
        $args = array('model' => array('profile' => array('timezone' => 'UTC'), 'availability_planner' => $plannerModel));
        ob_start();
        include dirname(__DIR__, 2) . '/theme/template-parts/teacher-portal/availability-planner.php';
        return (string) ob_get_clean();
    };
    $unavailableHtml = $renderPlanner($unavailable);
    $assert(!str_contains($unavailableHtml, 'data-dzn-ap-form') && !str_contains($unavailableHtml, 'planner_ready'), 'A failed availability read must not render an editable save form.');
    $assert(str_contains($unavailableHtml, 'خوانده نشد') || str_contains($unavailableHtml, 'در دسترس نیست'), 'A failed availability read must render an unavailable state instead of an empty schedule.');
} finally {
    $assert($wpdb->query("RENAME TABLE {$hiddenTable} TO {$p}teacher_availability_rules") !== false, 'Could not restore availability rules after the failed-read fixture.');
}
$ruleCountAfter = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_availability_rules WHERE teacher_id=%d AND status='active'", $teacher));
$assert($ruleCountAfter === $ruleCountBefore, 'A failed availability load followed by storage recovery must leave saved rules untouched.');
$assert($availability->coverage($teacher, $tuesday . ' 04:15:00', $tuesday . ' 04:45:00', $instrumentD) === 'requestable', 'Saved requestable availability must remain effective after failed-read recovery.');

echo "Teacher instrument availability runtime passed\n";
