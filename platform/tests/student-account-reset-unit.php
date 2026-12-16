<?php
declare(strict_types=1);

use Delnavazan\Platform\Core\Application\StudentAccountResetService;

require dirname(__DIR__) . '/src/Core/Application/StudentAccountResetService.php';

function student_reset_unit_state(array $overrides = array()): array
{
    $state = array(
        'version' => 'student-account-reset-v1',
        'now' => '2026-12-16 00:00:00',
        'student' => array('id' => 35, 'reference' => 'DZN-STU-000035', 'available' => true),
        'requests' => array(
            array('id' => 56, 'uid' => 'u1', 'reference' => 'REQ-A', 'student_id' => 35, 'lifecycle_status' => 'closed', 'resolution_state' => 'cancelled', 'erased' => false, 'updated_at' => '2026-12-15 10:00:00'),
            array('id' => 70, 'uid' => 'u2', 'reference' => 'REQ-B', 'student_id' => 35, 'lifecycle_status' => 'closed', 'resolution_state' => 'declined', 'erased' => false, 'updated_at' => '2026-12-12 10:00:00'),
        ),
        'enrolments' => array(
            array(
                'id' => 18, 'uid' => 'e1', 'reference' => 'ENR-000018', 'record_model' => 'canonical_student_course_v1',
                'status' => 'canonical', 'lifecycle_state' => 'current', 'accepted_service_arrangement_id' => 21,
                'archived_at_present' => 0, 'updated_at' => '2026-12-15 15:00:00',
                'terms' => array(
                    array('id' => 12, 'reference' => 'DZN-TRM-000012', 'status' => 'canonical', 'record_model' => 'canonical_enrolment_term_v1', 'payment_state' => 'not_applicable', 'updated_at' => '2026-12-15 15:00:00'),
                ),
                'lessons' => array(),
            ),
        ),
        'outside_lessons' => array(),
        'preparations' => array(),
        'arrangements' => array(
            array('id' => 21, 'reference' => 'ASA000021', 'missing' => 0, 'shared_count' => 0, 'reference_count' => 0, 'references' => array()),
        ),
        'downstream_references' => array(),
        'downstream_reference_count' => 0,
        'delete_sets' => array('enrolments' => array(18), 'booking_requests' => array(56, 70)),
        'preserve_counts' => array('courses' => 5),
    );
    foreach ($overrides as $key => $value) {
        $state[$key] = $value;
    }
    return $state;
}

function student_reset_unit_expect(string $name, array $state, array $expected): void
{
    $observed = StudentAccountResetService::refusals($state);
    $want = $expected;
    sort($want);
    $want = array_values(array_unique($want));
    sort($observed);
    if ($observed !== $want) {
        fwrite(STDERR, "FAIL {$name}: expected " . json_encode($want) . ' got ' . json_encode($observed) . "\n");
        exit(1);
    }
}

$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    if (!$ok) {
        $fail++;
        fwrite(STDERR, "FAIL {$name}\n");
    }
};

student_reset_unit_expect('clean student resets', student_reset_unit_state(), array());
student_reset_unit_expect('missing student refuses', student_reset_unit_state(array('student' => null)), array('student_not_found'));
student_reset_unit_expect('archived student refuses', student_reset_unit_state(array('student' => array('id' => 35, 'reference' => 'DZN-STU-000035', 'available' => false))), array('student_is_archived'));
student_reset_unit_expect('erased request refuses', student_reset_unit_state(array('requests' => array(array('id' => 56, 'student_id' => 35, 'lifecycle_status' => 'closed', 'erased' => true)))), array('request_already_erased'));
student_reset_unit_expect('open request refuses', student_reset_unit_state(array('requests' => array(array('id' => 56, 'student_id' => 35, 'lifecycle_status' => 'submitted', 'erased' => false)))), array('request_not_closed'));
student_reset_unit_expect('request mismatch refuses', student_reset_unit_state(array('requests' => array(array('id' => 56, 'student_id' => 99, 'lifecycle_status' => 'closed', 'erased' => false)))), array('request_student_mismatch'));

$paid = student_reset_unit_state();
$paid['enrolments'][0]['terms'][0]['payment_state'] = 'paid';
student_reset_unit_expect('paid term refuses', $paid, array('term_payment_recorded'));

$started = student_reset_unit_state();
$started['enrolments'][0]['lessons'] = array(array('id' => 139, 'status' => 'scheduled', 'booking_request_id' => 56, 'starts_at_utc' => '2026-12-15 10:00:00', 'reference_count' => 0));
student_reset_unit_expect('started lesson refuses', $started, array('lesson_already_started'));

$noStart = student_reset_unit_state();
$noStart['enrolments'][0]['lessons'] = array(array('id' => 139, 'status' => 'scheduled', 'booking_request_id' => 56, 'starts_at_utc' => '', 'reference_count' => 0));
student_reset_unit_expect('lesson without start refuses', $noStart, array('lesson_already_started'));

$linked = student_reset_unit_state();
$linked['enrolments'][0]['lessons'] = array(array('id' => 139, 'status' => 'scheduled', 'booking_request_id' => 999, 'starts_at_utc' => '2026-12-20 10:00:00', 'reference_count' => 0));
student_reset_unit_expect('lesson linked to external request refuses', $linked, array('lesson_linked_to_external_request'));

$referenced = student_reset_unit_state();
$referenced['enrolments'][0]['lessons'] = array(array('id' => 139, 'status' => 'scheduled', 'booking_request_id' => 56, 'starts_at_utc' => '2026-12-20 10:00:00', 'reference_count' => 1));
student_reset_unit_expect('referenced lesson refuses', $referenced, array('lesson_reference_exists'));

$draftOutside = student_reset_unit_state();
$draftOutside['outside_lessons'] = array(array('id' => 139, 'status' => 'draft', 'booking_request_id' => 56, 'starts_at_utc' => '', 'archived_at_present' => 0, 'reference_count' => 0));
student_reset_unit_expect('outside draft without start is removable', $draftOutside, array());

$outsideStarted = student_reset_unit_state();
$outsideStarted['outside_lessons'] = array(array('id' => 139, 'status' => 'draft', 'booking_request_id' => 56, 'starts_at_utc' => '2026-12-15 10:00:00', 'archived_at_present' => 0, 'reference_count' => 0));
student_reset_unit_expect('outside lesson with past start refuses', $outsideStarted, array('lesson_already_started'));

$outsideFuture = student_reset_unit_state();
$outsideFuture['outside_lessons'] = array(array('id' => 139, 'status' => 'scheduled', 'booking_request_id' => 56, 'starts_at_utc' => '2026-12-20 10:00:00', 'archived_at_present' => 0, 'reference_count' => 0));
student_reset_unit_expect('outside future lesson is removable', $outsideFuture, array());

$outsideReferenced = student_reset_unit_state();
$outsideReferenced['outside_lessons'] = array(array('id' => 139, 'status' => 'draft', 'booking_request_id' => 56, 'starts_at_utc' => '', 'archived_at_present' => 0, 'reference_count' => 1));
student_reset_unit_expect('outside referenced lesson refuses', $outsideReferenced, array('lesson_reference_exists'));

$prepClean = student_reset_unit_state();
$prepClean['preparations'] = array(array('id' => 7, 'booking_request_id' => 56, 'enrolment_id' => 18, 'state' => 'expired', 'reference_count' => 0));
student_reset_unit_expect('terminal preparation is removable', $prepClean, array());

$prepLive = student_reset_unit_state();
$prepLive['preparations'] = array(array('id' => 7, 'booking_request_id' => 56, 'enrolment_id' => 18, 'state' => 'prepared', 'reference_count' => 0));
student_reset_unit_expect('live preparation refuses', $prepLive, array('preparation_not_terminal'));

$prepScope = student_reset_unit_state();
$prepScope['preparations'] = array(array('id' => 7, 'booking_request_id' => 999, 'enrolment_id' => 18, 'state' => 'exception', 'reference_count' => 0));
student_reset_unit_expect('preparation outside scope refuses', $prepScope, array('preparation_request_outside_scope'));

$prepRef = student_reset_unit_state();
$prepRef['preparations'] = array(array('id' => 7, 'booking_request_id' => 56, 'enrolment_id' => 18, 'state' => 'exception', 'reference_count' => 2));
student_reset_unit_expect('referenced preparation refuses', $prepRef, array('preparation_referenced'));

$arrMissing = student_reset_unit_state();
$arrMissing['arrangements'] = array(array('id' => 21, 'reference' => 'ASA000021', 'missing' => 1, 'shared_count' => 0, 'reference_count' => 0));
student_reset_unit_expect('missing arrangement refuses', $arrMissing, array('arrangement_not_found'));

$arrShared = student_reset_unit_state();
$arrShared['arrangements'] = array(array('id' => 21, 'reference' => 'ASA000021', 'missing' => 0, 'shared_count' => 1, 'reference_count' => 0));
student_reset_unit_expect('shared arrangement refuses', $arrShared, array('arrangement_shared'));

$arrRef = student_reset_unit_state();
$arrRef['arrangements'] = array(array('id' => 21, 'reference' => 'ASA000021', 'missing' => 0, 'shared_count' => 0, 'reference_count' => 1));
student_reset_unit_expect('referenced arrangement refuses', $arrRef, array('arrangement_referenced'));

$down = student_reset_unit_state();
$down['downstream_reference_count'] = 1;
student_reset_unit_expect('downstream reference refuses', $down, array('downstream_reference_exists'));

$fp1 = StudentAccountResetService::fingerprint(student_reset_unit_state());
$fp2 = StudentAccountResetService::fingerprint(student_reset_unit_state());
$check('fingerprint is deterministic', $fp1 === $fp2 && strlen($fp1) === 64);
$changed = student_reset_unit_state();
$changed['now'] = '2026-12-17 00:00:00';
$check('fingerprint ignores the clock', StudentAccountResetService::fingerprint($changed) === $fp1);
$changed2 = student_reset_unit_state();
$changed2['enrolments'][0]['terms'][0]['payment_state'] = 'pending';
$check('fingerprint binds term state', StudentAccountResetService::fingerprint($changed2) !== $fp1);

if ($fail > 0) {
    exit(1);
}
echo "student-account-reset unit ok (24 cases + 3 fingerprint checks)\n";
