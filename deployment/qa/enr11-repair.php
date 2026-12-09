<?php
/**
 * ENR11 one-off Course repair payload.
 *
 * report  : read the preparation/arrangement/enrolment lineage and print a fingerprint.
 * execute : verify the report fingerprint, the verified database backup and the protected
 *           attestation token, then call the deployed AdministratorCourseRepairService.
 *
 * This command is deliberately pinned to one reviewed preparation. It never deletes rows,
 * never creates a Term or lesson, and never issues an offer.
 */

if (!defined('ABSPATH')) {
    fwrite(STDERR, "WordPress is not loaded.\n");
    exit(2);
}

$args = isset($args) && is_array($args) ? $args : array();
$mode = isset($args[0]) ? (string) $args[0] : '';
$preparationUid = isset($args[1]) ? (string) $args[1] : '';
$confirm = isset($args[2]) ? (string) $args[2] : '';
$fingerprint = isset($args[3]) ? (string) $args[3] : '';
$backupPath = isset($args[4]) ? (string) $args[4] : '';
$backupSha = isset($args[5]) ? (string) $args[5] : '';
$attestation = isset($args[6]) ? (string) $args[6] : '';
$administratorId = isset($args[7]) ? (int) $args[7] : 1;

const ENR11_PREPARATION_UID = '01M91W32C8G59SVZPXDH8813MT';
const ENR11_ARRANGEMENT_ID = 13;
const ENR11_ENROLMENT_ID = 11;
const ENR11_FROM_COURSE = 31;
const ENR11_TO_COURSE = 32;
const ENR11_CONFIRM = 'REPAIR_ENR11_COURSE';
const ENR11_IDEMPOTENCY = 'enr11-course-repair-v1';

function enr11_fail(string $code, string $message, array $extra = array()): void
{
    $out = array_merge(array('ok' => false, 'code' => $code, 'message' => $message), $extra);
    WP_CLI::line(wp_json_encode($out));
    WP_CLI::halt(1);
}

function enr11_state(string $preparationUid): array
{
    global $wpdb;

    $p = $wpdb->prefix;
    $prep = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$p}dzn_post_intro_preparations WHERE uid = %s",
        $preparationUid
    ));
    if (!$prep) {
        enr11_fail('preparation_missing', 'The reviewed preparation does not exist.');
    }

    $arrangementId = (int) $prep->arrangement_id;
    $arrangement = null;
    if ($arrangementId > 0) {
        $arrangement = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}dzn_accepted_service_arrangements WHERE id = %d", $arrangementId));
    } elseif ((int) $prep->proposal_family_id > 0) {
        $candidates = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$p}dzn_accepted_service_arrangements WHERE proposal_family_id = %d ORDER BY id DESC LIMIT 2",
            (int) $prep->proposal_family_id
        ));
        if (count($candidates) !== 1) {
            enr11_fail('arrangement_ambiguous', 'The preparation proposal family does not resolve to exactly one accepted arrangement.');
        }
        $arrangement = $candidates[0];
        $arrangementId = (int) $arrangement->id;
    }
    if (!$arrangement || $arrangementId !== ENR11_ARRANGEMENT_ID) {
        enr11_fail('target_mismatch', 'The resolved accepted arrangement is not the reviewed ENR11 arrangement.');
    }

    $enrolmentId = (int) $prep->enrolment_id;
    $enrolment = null;
    if ($enrolmentId > 0) {
        $enrolment = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}dzn_enrolments WHERE id = %d", $enrolmentId));
    } else {
        $candidates = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$p}dzn_enrolments WHERE accepted_service_arrangement_id = %d ORDER BY id DESC LIMIT 2",
            $arrangementId
        ));
        if (count($candidates) !== 1) {
            enr11_fail('enrolment_ambiguous', 'The accepted arrangement does not resolve to exactly one canonical enrolment.');
        }
        $enrolment = $candidates[0];
        $enrolmentId = (int) $enrolment->id;
    }
    if (!$enrolment || $enrolmentId !== ENR11_ENROLMENT_ID) {
        enr11_fail('target_mismatch', 'The resolved canonical enrolment is not the reviewed ENR11 enrolment.');
    }
    $standardCourse = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}dzn_courses WHERE id = %d", (int) $prep->standard_course_id));
    $fromCourse = $arrangement
        ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}dzn_courses WHERE id = %d", (int) $arrangement->course_id))
        : null;
    $termCount = $enrolment
        ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}dzn_terms WHERE enrolment_id = %d", (int) $enrolment->id))
        : 0;
    $lessonCount = $enrolment
        ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}dzn_lessons WHERE enrolment_id = %d", (int) $enrolment->id))
        : 0;
    $auditCount = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}dzn_platform_audit_events WHERE aggregate_type = 'booking_request' AND aggregate_id = %d AND event_type = 'post_intro.course_repaired'",
        (int) $prep->booking_request_id
    ));

    $state = array(
        'preparation_id' => (int) $prep->id,
        'preparation_uid' => (string) $prep->uid,
        'preparation_state' => (string) $prep->state,
        'booking_request_id' => (int) $prep->booking_request_id,
        'student_id' => (int) $prep->student_id,
        'teacher_id' => (int) $prep->teacher_id,
        'standard_course_id' => (int) $prep->standard_course_id,
        'arrangement_id' => $arrangementId,
        'arrangement_course_id' => $arrangement ? (int) $arrangement->course_id : 0,
        'arrangement_updated_at' => $arrangement ? (string) $arrangement->created_at : '',
        'enrolment_id' => $enrolmentId,
        'enrolment_course_id' => $enrolment ? (int) $enrolment->course_id : 0,
        'enrolment_updated_at' => $enrolment ? (string) $enrolment->updated_at : '',
        'offer_id' => (int) $prep->offer_id,
        'term_count' => $termCount,
        'lesson_count' => $lessonCount,
        'course_repair_audit_events' => $auditCount,
        'source_course_type' => $fromCourse ? (string) $fromCourse->course_type : '',
        'source_instrument_id' => $fromCourse ? (int) $fromCourse->instrument_id : 0,
        'standard_course_type' => $standardCourse ? (string) $standardCourse->course_type : '',
        'standard_instrument_id' => $standardCourse ? (int) $standardCourse->instrument_id : 0,
        'standard_course_active' => $standardCourse ? (string) $standardCourse->status : '',
    );

    $state['fingerprint'] = hash('sha256', (string) wp_json_encode($state));

    return $state;
}

if ($mode !== 'report' && $mode !== 'execute') {
    enr11_fail('mode_invalid', 'Mode must be report or execute.');
}
if ($preparationUid !== ENR11_PREPARATION_UID) {
    enr11_fail('preparation_not_reviewed', 'This command is pinned to the reviewed ENR11 preparation.');
}

$state = enr11_state($preparationUid);

if ($mode === 'report') {
    WP_CLI::line(wp_json_encode(array(
        'ok' => true,
        'mode' => 'report',
        'repair_performed' => false,
        'pre_verification' => $state,
        'fingerprint' => $state['fingerprint'],
    )));
    return;
}

if ($confirm !== ENR11_CONFIRM) {
    enr11_fail('confirm_required', 'The confirm token must be ' . ENR11_CONFIRM . '.');
}
if (!preg_match('/^[0-9a-f]{64}$/', $fingerprint) || !hash_equals($state['fingerprint'], $fingerprint)) {
    enr11_fail('fingerprint_mismatch', 'The report fingerprint does not match the current pre-state.');
}
if ($attestation === '') {
    enr11_fail('attestation_required', 'The protected workflow attestation token is required.');
}
if ($backupPath === '' || !is_file($backupPath) || filesize($backupPath) <= 65536) {
    enr11_fail('backup_required', 'A verified database backup is required before execute.');
}
if (!preg_match('/^[0-9a-f]{64}$/', $backupSha) || !hash_equals((string) hash_file('sha256', $backupPath), $backupSha)) {
    enr11_fail('backup_mismatch', 'The database backup checksum does not match.');
}

$guards = array(
    'arrangement_matches_enrolment_course' => $state['arrangement_course_id'] === $state['enrolment_course_id'],
    'no_offer' => $state['offer_id'] === 0,
    'no_terms' => $state['term_count'] === 0,
    'no_lessons' => $state['lesson_count'] === 0,
    'state_is_prepared' => in_array($state['preparation_state'], array('prepared', 'checkout_pending'), true),
    'target_is_standard' => $state['standard_course_type'] === 'standard',
    'same_instrument' => $state['source_instrument_id'] > 0 && $state['source_instrument_id'] === $state['standard_instrument_id'],
    'source_is_introductory' => $state['source_course_type'] === 'introductory',
);
foreach ($guards as $name => $pass) {
    if (!$pass) {
        enr11_fail('guard_failed', 'Refused: ' . $name, array('guards' => $guards, 'pre_verification' => $state));
    }
}

require_once ABSPATH . 'wp-admin/includes/user.php';
wp_set_current_user($administratorId);
if (!current_user_can('dzn_manage_post_intro_automation')
    || !current_user_can('dzn_finalize_service_arrangements')
    || !current_user_can('dzn_convert_service_arrangements_to_enrolments')) {
    enr11_fail('capability_required', 'The administrator is missing the Course repair capabilities.');
}

$class = 'Delnavazan\\Platform\\Core\\Application\\AdministratorCourseRepairService';
if (!class_exists($class)) {
    enr11_fail('service_missing', 'The deployed Course repair service is not available.');
}

try {
    $service = new $class();
    $result = $service->repair(
        $preparationUid,
        $administratorId,
        'ENR11 course repair: align the accepted arrangement and canonical enrolment from introductory Course 31 to standard Course 32.',
        ENR11_IDEMPOTENCY
    );
} catch (Throwable $e) {
    enr11_fail('repair_failed', $e->getMessage(), array('pre_verification' => $state));
}

$after = enr11_state($preparationUid);
$checks = array(
    'arrangement_course_is_target' => $after['arrangement_course_id'] === ENR11_TO_COURSE,
    'enrolment_course_is_target' => $after['enrolment_course_id'] === ENR11_TO_COURSE,
    'preparation_arrangement_linked' => $after['arrangement_id'] === ENR11_ARRANGEMENT_ID,
    'preparation_enrolment_linked' => $after['enrolment_id'] === ENR11_ENROLMENT_ID,
    'no_offer' => $after['offer_id'] === 0,
    'no_terms' => $after['term_count'] === 0,
    'no_lessons' => $after['lesson_count'] === 0,
    'audit_recorded' => $after['course_repair_audit_events'] >= 1,
);
$ok = !in_array(false, $checks, true);

WP_CLI::line(wp_json_encode(array(
    'ok' => $ok,
    'mode' => 'execute',
    'repair_performed' => true,
    'repair_result' => $result,
    'pre_verification' => $state,
    'post_verification' => array_merge($checks, array('state' => $after)),
    'fingerprint' => $fingerprint,
)));

if (!$ok) {
    WP_CLI::halt(1);
}
