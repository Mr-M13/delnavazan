<?php
/**
 * Disposable MariaDB/WordPress regression for the Phase 4 Academy enrolment surface.
 *
 * Run inside the offline runtime:
 *   DZN_ACADEMY_ENROLMENT_RUNTIME=authority wp eval-file platform/tests/academy-enrolment-runtime.php
 *
 * Synthetic local data only. It inserts the schema rows the Academy reads, calls the real
 * services against MariaDB, and proves:
 *
 *  - current-Term-only class detail with legacy readability;
 *  - one class per lesson when both schedule truths exist, with canonical preference;
 *  - a stray unscheduled lesson is an integrity warning, not a class;
 *  - the 12-session progress composition includes completed, in-progress, absent, cancelled,
 *    awaiting and rescheduled statuses;
 *  - attendance source and recording permission are composed with their capabilities;
 *  - staff confirmation revalidates the exact applicable, ended occurrence under the canonical
 *    locks, and a two-connection cancellation-first race leaves no case, evidence, decision or
 *    command while a successful later-second retry replays;
 *  - playback status follows the exact displayed recording when two recordings exist for one
 *    lesson;
 *  - class cancellation is atomic, version-validated and safely retryable;
 *  - a refused reschedule leaves the original schedule version applicable.
 */
if (getenv('DZN_ACADEMY_ENROLMENT_RUNTIME') !== 'authority'
    || !defined('WP_CLI') || !WP_CLI
    || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Academy enrolment runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\AdminAttendanceConfirmationService;
use Delnavazan\Platform\Core\Application\AcademyClassCommandService;
use Delnavazan\Platform\Core\Application\AcademyClassDetailReadService;
use Delnavazan\Platform\Core\Application\AcademyClock;
use Delnavazan\Platform\Core\Application\AcademyTabReadService;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;
use Delnavazan\Platform\Core\Application\CanonicalAcademyObligationValidator;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceReadService;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceValidator;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;
use Delnavazan\Platform\Core\Application\CanonicalLessonAuthorityService;
use Delnavazan\Platform\Core\Application\CanonicalLessonAuthorityValidator;
use Delnavazan\Platform\Core\Application\CanonicalLessonDeliveryValidator;
use Delnavazan\Platform\Core\Application\CanonicalLessonScheduleValidator;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonScheduleRepository;
use Delnavazan\Platform\Core\Application\CanonicalLessonScheduleService;
use Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService;
use Delnavazan\Platform\Core\Application\PortalNotificationRecorder;
use Delnavazan\Platform\Integrations\PostIntroActivationWorker;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
wp_set_current_user(1);
update_option('dzn_booking_availability_policy', array('academy_timezone' => 'Australia/Brisbane'));
AcademyClock::reset();

$now = gmdate('Y-m-d H:i:s');
$nowTs = time();

function dzn_enrolment_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function dzn_enrolment_uid(string $seed): string {
    // Canonical 26-character Crockford UID shape, matching Identifier::uid(). Fixtures must use
    // the same alphabet the read paths validate, or a format guard would mask a real regression.
    return strtoupper(substr(hash('sha256', $seed . ':' . random_int(1, PHP_INT_MAX)), 0, 26));
}
function dzn_enrolment_hash(string $seed): string {
    return hash('sha256', $seed . ':' . random_int(1, PHP_INT_MAX));
}
function dzn_enrolment_insert(string $table, array $data): int {
    global $wpdb;
    $ok = $wpdb->insert($wpdb->prefix . 'dzn_' . $table, $data);
    if ($ok === false) throw new RuntimeException('Fixture insert failed for ' . $table . ': ' . $wpdb->last_error);
    return (int) $wpdb->insert_id;
}
/** @return array{start:string,end:string,occupied:string,date:string,time:string} */
function dzn_enrolment_slot(int $offsetDays, string $time, int $duration = 45, int $buffer = 15): array {
    $start = new DateTimeImmutable(gmdate('Y-m-d', time() + $offsetDays * 86400) . ' ' . $time, new DateTimeZone('UTC'));
    $end = $start->modify('+' . $duration . ' minutes');
    return array(
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $end->format('Y-m-d H:i:s'),
        'occupied' => $end->modify('+' . $buffer . ' minutes')->format('Y-m-d H:i:s'),
        'date' => $start->format('Y-m-d'),
        'time' => $start->format('H:i:s'),
    );
}

/** A slot anchored to an explicit UNIX instant, for ended and in-progress confirmations. */
function dzn_enrolment_slot_from(int $startTs, int $duration = 45, int $buffer = 15): array {
    $start = (new DateTimeImmutable('@' . $startTs))->setTimezone(new DateTimeZone('UTC'));
    $end = $start->modify('+' . $duration . ' minutes');
    return array(
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $end->format('Y-m-d H:i:s'),
        'occupied' => $end->modify('+' . $buffer . ' minutes')->format('Y-m-d H:i:s'),
        'date' => $start->format('Y-m-d'),
        'time' => $start->format('H:i:s'),
    );
}
function dzn_enrolment_identity_root(int $studentId, int $courseId): void {
    global $wpdb;
    $exists = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}dzn_enrolment_identity_roots WHERE student_id=%d AND course_id=%d",
        $studentId, $courseId
    ));
    if ($exists > 0) return;
    dzn_enrolment_insert('enrolment_identity_roots', array(
        'student_id' => $studentId, 'course_id' => $courseId, 'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => 1,
    ));
}
function dzn_enrolment_enrolment(int $studentId, int $courseId, string $model, string $lifecycle, ?int $applicable): int {
    $now = gmdate('Y-m-d H:i:s');
    $legacy = $model === 'legacy_phase1';
    if (!$legacy) dzn_enrolment_identity_root($studentId, $courseId);
    return dzn_enrolment_insert('enrolments', array(
        'uid' => dzn_enrolment_uid('enrolment'), 'reference_code' => null,
        'student_id' => $studentId, 'teacher_id' => 1, 'course_id' => $courseId,
        'status' => $legacy ? 'active' : 'canonical', 'started_at' => $now, 'ended_at' => null,
        'preferred_weekday' => null, 'preferred_local_time' => null, 'schedule_timezone' => 'UTC',
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
        'archived_at' => null, 'archived_by' => null, 'record_model' => $model,
        'lifecycle_state' => $legacy ? null : $lifecycle, 'applicable_slot' => $legacy ? null : $applicable,
        'accepted_service_arrangement_id' => null,
    ));
}
function dzn_enrolment_term(int $enrolmentId, int $sequence, string $lifecycle, ?int $applicable, int $allocation = 12): int {
    $now = gmdate('Y-m-d H:i:s');
    $legacy = $lifecycle === 'legacy';
    return dzn_enrolment_insert('terms', array(
        'uid' => dzn_enrolment_uid('term'), 'reference_code' => null, 'enrolment_id' => $enrolmentId,
        'sequence_number' => $sequence, 'status' => $legacy ? 'active' : 'canonical',
        'lesson_allocation' => $allocation, 'replacement_allowance' => 2,
        'starts_at' => $now, 'ends_at' => gmdate('Y-m-d H:i:s', time() + 60 * 86400),
        'activated_at' => null, 'completed_at' => null, 'payment_state' => 'not_applicable',
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
        'archived_at' => null, 'archived_by' => null,
        'record_model' => $legacy ? 'legacy_phase1' : 'canonical_enrolment_term_v1',
        'lifecycle_state' => $legacy ? null : $lifecycle, 'applicable_slot' => $legacy ? null : $applicable,
    ));
}
function dzn_enrolment_assignment(int $enrolmentId): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_enrolment_insert('teacher_assignments', array(
        'uid' => dzn_enrolment_uid('assignment'), 'reference_code' => null, 'enrolment_id' => $enrolmentId,
        'teacher_id' => 1, 'assignment_sequence' => 1, 'state' => 'assigned', 'applicable_slot' => 1,
        'predecessor_assignment_id' => null, 'assignment_origin' => 'fixture',
        'source_accepted_service_arrangement_id' => null, 'assigned_at' => $now, 'assigned_by' => 1,
        'terminated_at' => null, 'terminated_by' => null, 'created_at' => $now, 'created_by' => 1,
    ));
}
function dzn_enrolment_lesson(int $termId, int $enrolmentId, int $assignmentId, int $sequence, string $state, string $type = 'standard', bool $legacy = false): int {
    global $wpdb;
    $enrolment = $wpdb->get_row($wpdb->prepare(
        "SELECT student_id,teacher_id,course_id FROM {$wpdb->prefix}dzn_enrolments WHERE id=%d",
        $enrolmentId
    ));
    if (!$enrolment) throw new RuntimeException('Lesson fixture enrolment missing: ' . $enrolmentId);
    $now = gmdate('Y-m-d H:i:s');
    return dzn_enrolment_insert('lessons', array(
        'uid' => dzn_enrolment_uid('lesson'), 'reference_code' => null,
        'student_id' => (int) $enrolment->student_id, 'teacher_id' => (int) $enrolment->teacher_id, 'course_id' => (int) $enrolment->course_id,
        'enrolment_id' => $enrolmentId, 'term_id' => $termId, 'lesson_type' => $type,
        'status' => $legacy ? $state : 'canonical', 'sequence_number' => null,
        'current_schedule_version_id' => null, 'replacement_for_lesson_id' => null,
        'booking_request_id' => null, 'created_at' => $now, 'updated_at' => $now,
        'created_by' => 1, 'updated_by' => 1,
        'cancelled_at' => $state === 'cancelled' ? $now : null, 'completed_at' => null,
        'archived_at' => null, 'archived_by' => null,
        'record_model' => $legacy ? 'legacy_phase1' : 'canonical_term_lesson_v1',
        'lifecycle_state' => $legacy ? null : $state,
        'canonical_sequence' => $legacy ? null : $sequence,
        'teacher_assignment_id' => $legacy ? null : $assignmentId,
    ));
}
function dzn_enrolment_lifecycle(int $lessonId, string $toState, string $reason, int $sequence, string $recordedAt): int {
    return dzn_enrolment_insert('canonical_lesson_lifecycle_events', array(
        'uid' => dzn_enrolment_uid('lifecycle'), 'lesson_id' => $lessonId, 'event_sequence' => $sequence,
        'from_state' => $sequence === 1 ? null : 'authorised', 'to_state' => $toState,
        'reason_code' => $reason, 'evidence_channel' => 'staff_record',
        'evidence_reference_digest' => dzn_enrolment_hash('lifecycle-' . $lessonId . '-' . $sequence),
        'occurred_at' => $recordedAt, 'recorded_at' => $recordedAt, 'recorded_by' => 1,
        'created_at' => $recordedAt, 'created_by' => 1,
    ));
}
/** @return array{id:int,uid:string,created_at:string} */
function dzn_enrolment_schedule(int $lessonId, int $enrolmentId, int $termId, int $assignmentId, array $slot, int $versionNumber, ?int $applicable, ?int $supersededBy, ?string $supersededAt): array {
    $now = gmdate('Y-m-d H:i:s');
    $uid = dzn_enrolment_uid('schedule');
    $id = dzn_enrolment_insert('canonical_lesson_schedule_versions', array(
        'uid' => $uid, 'lesson_id' => $lessonId, 'version_number' => $versionNumber,
        'applicable_slot' => $applicable, 'enrolment_id' => $enrolmentId, 'term_id' => $termId,
        'teacher_assignment_id' => $assignmentId, 'teacher_id' => 1,
        'starts_at_utc' => $slot['start'], 'ends_at_utc' => $slot['end'], 'duration_minutes' => 45,
        'buffer_minutes' => 15, 'duration_source' => 'course_default', 'occupied_ends_at_utc' => $slot['occupied'],
        'schedule_timezone' => 'UTC', 'local_wall_date' => $slot['date'], 'local_wall_time' => $slot['time'],
        'availability_basis' => 'within_availability', 'override_reason_code' => null, 'override_evidence_channel' => null,
        'override_evidence_reference_digest' => null, 'override_evidence_at' => null,
        'reason_code' => 'manual_standard_creation', 'evidence_channel' => 'staff_record',
        'evidence_reference_digest' => hash('sha256', 'schedule-evidence-' . $lessonId),
        'evidence_at' => $now, 'superseded_at' => $supersededAt, 'superseded_by_version_id' => $supersededBy,
        'created_at' => $now, 'created_by' => 1,
    ));
    return array('id' => $id, 'uid' => $uid, 'created_at' => $now);
}
function dzn_enrolment_schedule_event(int $lessonId, int $sequence, string $type, ?int $from, ?int $to, string $recordedAt): int {
    return dzn_enrolment_insert('canonical_lesson_schedule_events', array(
        'uid' => dzn_enrolment_uid('schedule-event'), 'lesson_id' => $lessonId, 'event_sequence' => $sequence,
        'event_type' => $type, 'from_schedule_version_id' => $from, 'to_schedule_version_id' => $to,
        'reason_code' => 'manual_standard_creation', 'evidence_channel' => 'staff_record',
        'evidence_reference_digest' => hash('sha256', 'schedule-evidence-' . $lessonId),
        'recorded_at' => $recordedAt, 'recorded_by' => 1, 'created_at' => $recordedAt, 'created_by' => 1,
    ));
}
function dzn_enrolment_legacy_schedule(int $lessonId, array $slot): int {
    $now = gmdate('Y-m-d H:i:s');
    $id = dzn_enrolment_insert('lesson_schedule_versions', array(
        'lesson_id' => $lessonId, 'version_number' => 1, 'starts_at_utc' => $slot['start'],
        'ends_at_utc' => $slot['end'], 'schedule_timezone' => 'UTC', 'local_wall_date' => $slot['date'],
        'local_wall_time' => $slot['time'], 'reason' => 'academy enrolment runtime fixture',
        'changed_by' => 1, 'created_at' => $now, 'superseded_at' => null,
    ));
    global $wpdb;
    $wpdb->update($wpdb->prefix . 'dzn_lessons', array('current_schedule_version_id' => $id), array('id' => $lessonId));
    return $id;
}
function dzn_enrolment_outcome(int $lessonId, int $enrolmentId, int $termId, int $assignmentId, int $versionId, array $slot, string $code): int {
    $now = gmdate('Y-m-d H:i:s');
    $profiles = array(
        'delivered' => array('delivered', 'attended'),
        'student_no_show' => array('delivered', 'student_absent'),
    );
    $profile = $profiles[$code] ?? array('unknown', 'unknown');
    return dzn_enrolment_insert('canonical_lesson_delivery_outcomes', array(
        'uid' => dzn_enrolment_uid('outcome'), 'lesson_id' => $lessonId, 'outcome_sequence' => 1,
        'applicable_slot' => 1, 'enrolment_id' => $enrolmentId, 'term_id' => $termId,
        'teacher_assignment_id' => $assignmentId, 'teacher_id' => 1, 'outcome_code' => $code,
        'delivery_state' => $profile[0],
        'attendance_state' => $profile[1],
        'remedy_class' => 'none', 'occurrence_attempted' => 1, 'schedule_version_id' => $versionId,
        'occurrence_starts_at_utc' => $slot['start'], 'occurrence_ends_at_utc' => $slot['end'],
        'reconciles_completion_event_id' => null, 'reason_code' => 'administrator_attendance_review',
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => dzn_enrolment_hash('outcome-' . $lessonId),
        'evidence_at' => $now, 'superseded_at' => null, 'superseded_by_outcome_id' => null,
        'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1,
    ));
}
function dzn_enrolment_recording(int $lessonId, int $versionId, string $versionUid, int $teacherId, int $studentId, int $durationMs, string $state = 'archived', string $disposition = 'none'): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_enrolment_insert('recordings', array(
        'uid' => dzn_enrolment_uid('recording'), 'lesson_id' => $lessonId, 'schedule_version_id' => $versionId,
        'schedule_version_uid' => $versionUid, 'teacher_id' => $teacherId, 'student_id' => $studentId,
        'teacher_uid' => dzn_enrolment_uid('teacher-owner'), 'student_uid' => dzn_enrolment_uid('student-owner'),
        'authorisation_evidence_id' => 1, 'authorisation_digest' => dzn_enrolment_hash('recording-auth'),
        'lifecycle_state' => $state, 'media_format' => 'mp4', 'duration_ms' => $durationMs,
        'disposition_state' => $disposition, 'legal_hold_state' => 'none', 'version' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ));
}

function dzn_enrolment_case(int $lessonId, int $versionId, int $enrolmentId, int $termId, int $assignmentId, array $slot, int $cutoverPolicyId, string $state = 'open'): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_enrolment_insert('canonical_attendance_cases', array(
        'uid' => dzn_enrolment_uid('attendance-case'), 'lesson_id' => $lessonId, 'schedule_version_id' => $versionId,
        'enrolment_id' => $enrolmentId, 'term_id' => $termId, 'student_id' => 1, 'teacher_id' => 1,
        'teacher_assignment_id' => $assignmentId, 'occurrence_start_utc' => $slot['start'], 'occurrence_end_utc' => $slot['end'],
        'window_end_utc' => gmdate('Y-m-d H:i:s', strtotime($slot['end'] . ' UTC') + 1800),
        'rule_version' => CanonicalAttendanceRule::RULE_VERSION, 'cutover_policy_id' => $cutoverPolicyId,
        'state' => $state, 'case_version' => 1, 'latest_decision_id' => null,
        'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
}
function dzn_enrolment_meet(int $lessonId, int $versionId, array $slot): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_enrolment_insert('meet_classrooms', array(
        'uid' => dzn_enrolment_uid('classroom'), 'lesson_id' => $lessonId, 'schedule_version_id' => $versionId,
        'classroom_kind' => 'lesson', 'teacher_id' => 1, 'student_id' => 1,
        'teacher_email_digest' => dzn_enrolment_hash('teacher-email'), 'student_email_digest' => dzn_enrolment_hash('student-email'),
        'organizer_email' => 'academy@dzn.invalid', 'calendar_id' => 'primary',
        'meet_uri_digest' => dzn_enrolment_hash('meet-uri'), 'classroom_state' => 'ready', 'active_slot' => 1,
        'recording_state' => 'ready', 'cohost_state' => 'verified',
        'starts_at_utc' => $slot['start'], 'ends_at_utc' => $slot['end'], 'schedule_timezone' => 'UTC',
        'version' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
}
function dzn_enrolment_calendar(int $lessonId, int $versionId, array $slot, string $state = 'verified'): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_enrolment_insert('provider_calendar_event_mappings', array(
        'uid' => dzn_enrolment_uid('calendar-mapping'), 'connection_id' => 1, 'provider_code' => 'google',
        'lesson_id' => $lessonId, 'schedule_version_id' => $versionId,
        'event_digest' => dzn_enrolment_hash('calendar-event'), 'projection_state' => $state,
        'mapping_version' => 1, 'active_slot' => 1, 'superseded_by_mapping_id' => null,
        'starts_at_utc' => $slot['start'], 'ends_at_utc' => $slot['end'], 'schedule_timezone' => 'UTC',
        'local_wall_date' => $slot['date'], 'local_wall_time' => $slot['time'],
        'provider_occurred_at_utc' => $now, 'projection_command_id' => null, 'revoked_at' => null,
        'recorded_at' => $now, 'recorded_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
}
function dzn_enrolment_reschedule_notice(int $lessonId, int $versionId, int $enrolmentId, int $termId, int $assignmentId, array $slot): int {
    $now = gmdate('Y-m-d H:i:s');
    $proposalId = dzn_enrolment_insert('lesson_reschedule_proposals', array(
        'uid' => dzn_enrolment_uid('proposal'), 'lesson_id' => $lessonId, 'schedule_version_id' => $versionId,
        'teacher_id' => 1, 'student_id' => 1, 'enrolment_id' => $enrolmentId, 'term_id' => $termId,
        'teacher_assignment_id' => $assignmentId, 'proposed_starts_at_utc' => $slot['start'],
        'proposed_ends_at_utc' => $slot['end'], 'proposed_occupied_ends_at_utc' => $slot['occupied'],
        'duration_minutes' => 45, 'buffer_minutes' => 15, 'schedule_timezone' => 'UTC',
        'local_wall_date' => $slot['date'], 'local_wall_time' => $slot['time'], 'state' => 'proposed',
        'pending_slot' => 1, 'command_key_digest' => dzn_enrolment_hash('proposal-command'),
        'command_payload_digest' => dzn_enrolment_hash('proposal-payload'), 'decision_key_digest' => null,
        'decided_at' => null, 'decided_by' => null, 'failure_code' => null, 'result_schedule_version_id' => null,
        'expires_at' => null, 'version' => 1, 'created_at' => $now, 'created_by' => 1,
        'updated_at' => $now, 'updated_by' => 1,
    ));
    dzn_enrolment_insert('portal_notifications', array(
        'uid' => dzn_enrolment_uid('portal-notification'), 'event_key' => 'class_rescheduled',
        'category' => 'schedule', 'audience' => 'student', 'recipient_id' => 1, 'wp_user_id' => 0,
        'title' => 'Class rescheduled', 'body' => 'Synthetic portal-only reschedule notice.',
        'link_url' => null, 'source_kind' => 'lesson_reschedule', 'source_id' => $proposalId,
        'dedupe_key' => dzn_enrolment_hash('portal-notification'), 'read_at' => null,
        'created_at' => $now, 'expires_at' => null,
    ));
    return $proposalId;
}

// A real Student row is required by the canonical reads and by the recording principal resolver.
if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}students WHERE id=%d", 1))) {
    dzn_enrolment_insert('students', array(
        'id' => 1, 'uid' => dzn_enrolment_uid('student'), 'reference_code' => 'DZN-STU-RUNTIME-1',
        'status' => 'active', 'first_name' => 'Runtime', 'last_name' => 'Student',
        'display_name' => 'Runtime Student', 'email' => 'runtime-student@dzn.invalid',
        'phone' => null, 'whatsapp_phone' => null, 'country_code' => 'AU', 'city' => 'Brisbane',
        'timezone' => 'UTC', 'timezone_source' => 'fixture', 'locale' => 'en',
        'calendar_preference' => 'auto', 'wordpress_user_id' => 1,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
        'archived_at' => null, 'archived_by' => null,
    ));
}
// A real Teacher row is required by the canonical aggregate and the read joins.
if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}teachers WHERE id=%d", 1))) {
    dzn_enrolment_insert('teachers', array(
        'id' => 1, 'uid' => dzn_enrolment_uid('teacher'), 'reference_code' => null, 'status' => 'active',
        'persian_name' => null, 'english_name' => 'Runtime Teacher', 'display_name' => 'Runtime Teacher',
        'email' => null, 'phone' => null, 'whatsapp_phone' => null, 'country_code' => null, 'city' => null,
        'timezone' => 'UTC', 'timezone_source' => 'fixture', 'locale' => null, 'calendar_preference' => null,
        'wordpress_user_id' => null, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1,
        'updated_by' => 1, 'archived_at' => null, 'archived_by' => null,
    ));
}
// Recording-operator capability is explicit in this disposable stack.
$admin = get_user_by('id', 1);
if ($admin instanceof WP_User) {
    foreach (array('dzn_view_recording_operations','dzn_view_canonical_attendance_review','dzn_manage_canonical_attendance_review','dzn_manage_canonical_lessons','dzn_manage_canonical_lesson_schedules','dzn_manage_canonical_lesson_delivery','dzn_manage_enrolments') as $cap) $admin->add_cap($cap);
    // Reload the current user so the capability set the services see is the one just written.
    wp_set_current_user(0);
    wp_set_current_user(1);
}
dzn_enrolment_assert(current_user_can('dzn_view_canonical_attendance_review'), 'The runtime actor must hold the attendance view capability');
dzn_enrolment_assert(current_user_can('dzn_manage_canonical_attendance_review'), 'The runtime actor must hold the attendance review capability');

// ---------------------------------------------------------------------------
// Fixture A: a canonical enrolment with two Terms and the full status table.
// ---------------------------------------------------------------------------
$e1 = dzn_enrolment_enrolment(1, 1, 'canonical_student_course_v1', 'current', 1);
$a1 = dzn_enrolment_assignment($e1);
$tOld = dzn_enrolment_term($e1, 1, 'closed', null);
$t = dzn_enrolment_term($e1, 2, 'current', 1);

$oldLesson = dzn_enrolment_lesson($tOld, $e1, $a1, 1, 'authorised');
$oldSchedule = dzn_enrolment_schedule($oldLesson, $e1, $tOld, $a1, dzn_enrolment_slot(9, '09:00:00'), 1, 1, null, null);
dzn_enrolment_schedule_event($oldLesson, 1, 'scheduled', null, $oldSchedule['id'], $oldSchedule['created_at']);

$l1 = dzn_enrolment_lesson($t, $e1, $a1, 1, 'completed');
$s1 = dzn_enrolment_schedule($l1, $e1, $t, $a1, dzn_enrolment_slot(1, '10:00:00'), 1, 1, null, null);
dzn_enrolment_lifecycle($l1, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_lifecycle($l1, 'completed', 'canonical_lesson_completed', 2, $now);
dzn_enrolment_outcome($l1, $e1, $t, $a1, $s1['id'], dzn_enrolment_slot(1, '10:00:00'), 'delivered');

$l2 = dzn_enrolment_lesson($t, $e1, $a1, 2, 'completed');
$s2 = dzn_enrolment_schedule($l2, $e1, $t, $a1, dzn_enrolment_slot(2, '10:00:00'), 1, 1, null, null);
dzn_enrolment_lifecycle($l2, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_lifecycle($l2, 'completed', 'canonical_lesson_completed', 2, $now);
dzn_enrolment_outcome($l2, $e1, $t, $a1, $s2['id'], dzn_enrolment_slot(2, '10:00:00'), 'student_no_show');

$l3 = dzn_enrolment_lesson($t, $e1, $a1, 3, 'cancelled');
$s3 = dzn_enrolment_schedule($l3, $e1, $t, $a1, dzn_enrolment_slot(3, '10:00:00'), 1, null, null, $now);
dzn_enrolment_lifecycle($l3, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_lifecycle($l3, 'cancelled', 'canonical_lesson_cancelled', 2, $now);
dzn_enrolment_schedule_event($l3, 1, 'scheduled', null, $s3['id'], $s3['created_at']);
dzn_enrolment_schedule_event($l3, 2, 'released', $s3['id'], null, $now);

$l4 = dzn_enrolment_lesson($t, $e1, $a1, 4, 'authorised');
$s4 = dzn_enrolment_schedule($l4, $e1, $t, $a1, dzn_enrolment_slot(-3, '10:00:00'), 1, 1, null, null);
dzn_enrolment_lifecycle($l4, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($l4, 1, 'scheduled', null, $s4['id'], $s4['created_at']);

$l5 = dzn_enrolment_lesson($t, $e1, $a1, 5, 'authorised');
$s5a = dzn_enrolment_schedule($l5, $e1, $t, $a1, dzn_enrolment_slot(20, '10:00:00'), 1, null, null, $now);
$s5b = dzn_enrolment_schedule($l5, $e1, $t, $a1, dzn_enrolment_slot(20, '12:00:00'), 2, 1, null, null);
$wpdb->update($p . 'canonical_lesson_schedule_versions', array('superseded_by_version_id' => $s5b['id']), array('id' => $s5a['id']));
dzn_enrolment_lifecycle($l5, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($l5, 1, 'scheduled', null, $s5a['id'], $s5a['created_at']);
dzn_enrolment_schedule_event($l5, 2, 'rescheduled', $s5a['id'], $s5b['id'], $s5b['created_at']);

$l6 = dzn_enrolment_lesson($t, $e1, $a1, 6, 'authorised');
$s6 = dzn_enrolment_schedule($l6, $e1, $t, $a1, dzn_enrolment_slot(21, '10:00:00'), 1, 1, null, null);
dzn_enrolment_lifecycle($l6, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($l6, 1, 'scheduled', null, $s6['id'], $s6['created_at']);

// Both schedule truths for one lesson: canonical must win and the class must appear once.
$l7 = dzn_enrolment_lesson($t, $e1, $a1, 7, 'authorised');
$s7canonical = dzn_enrolment_schedule($l7, $e1, $t, $a1, dzn_enrolment_slot(6, '09:00:00'), 1, 1, null, null);
dzn_enrolment_lifecycle($l7, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($l7, 1, 'scheduled', null, $s7canonical['id'], $s7canonical['created_at']);
dzn_enrolment_legacy_schedule($l7, dzn_enrolment_slot(6, '11:00:00'));

$l8 = dzn_enrolment_lesson($t, $e1, $a1, 8, 'authorised');
$s8 = dzn_enrolment_schedule($l8, $e1, $t, $a1, dzn_enrolment_slot(22, '10:00:00'), 1, 1, null, null);
dzn_enrolment_lifecycle($l8, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($l8, 1, 'scheduled', null, $s8['id'], $s8['created_at']);
dzn_enrolment_recording($l8, $s8['id'], $s8['uid'], 1, 1, 2700000);
dzn_enrolment_insert('meet_classrooms', array(
    'uid' => dzn_enrolment_uid('classroom'), 'lesson_id' => $l8, 'schedule_version_id' => $s8['id'],
    'classroom_kind' => 'lesson', 'teacher_id' => 1, 'student_id' => 1,
    'teacher_email_digest' => dzn_enrolment_hash('teacher-email'), 'student_email_digest' => dzn_enrolment_hash('student-email'),
    'organizer_email' => 'academy@dzn.invalid', 'calendar_id' => 'primary',
    'meet_uri_digest' => dzn_enrolment_hash('meet-uri'), 'classroom_state' => 'ready', 'active_slot' => 1,
    'recording_state' => 'ready', 'cohost_state' => 'verified',
    'starts_at_utc' => dzn_enrolment_slot(22, '10:00:00')['start'],
    'ends_at_utc' => dzn_enrolment_slot(22, '10:00:00')['end'], 'schedule_timezone' => 'UTC',
    'version' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
));

$l9 = dzn_enrolment_lesson($t, $e1, $a1, 9, 'authorised');
$s9 = dzn_enrolment_schedule($l9, $e1, $t, $a1, dzn_enrolment_slot(23, '10:00:00'), 1, 1, null, null);
dzn_enrolment_lifecycle($l9, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($l9, 1, 'scheduled', null, $s9['id'], $s9['created_at']);
dzn_enrolment_outcome($l9, $e1, $t, $a1, $s9['id'], dzn_enrolment_slot(23, '10:00:00'), 'student_no_show');

$l10 = dzn_enrolment_lesson($t, $e1, $a1, 10, 'authorised');
$s10 = dzn_enrolment_schedule($l10, $e1, $t, $a1, dzn_enrolment_slot(24, '10:00:00'), 1, 1, null, null);
dzn_enrolment_lifecycle($l10, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($l10, 1, 'scheduled', null, $s10['id'], $s10['created_at']);

$l11 = dzn_enrolment_lesson($t, $e1, $a1, 11, 'authorised');
$s11 = dzn_enrolment_schedule($l11, $e1, $t, $a1, dzn_enrolment_slot(25, '12:00:00'), 1, 1, null, null);
dzn_enrolment_lifecycle($l11, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($l11, 1, 'scheduled', null, $s11['id'], $s11['created_at']);

// Sequence 12 has no schedule at all: an integrity warning, never an invented class.
$l12 = dzn_enrolment_lesson($t, $e1, $a1, 12, 'authorised');

// Fixture B: legacy enrolment stays readable with no current Term.
$e2 = dzn_enrolment_enrolment(2, 2, 'legacy_phase1', 'legacy', null);
$lLegacy = dzn_enrolment_lesson(0, $e2, 0, 1, 'scheduled', 'standard', true);
dzn_enrolment_legacy_schedule($lLegacy, dzn_enrolment_slot(2, '15:00:00'));

// ---------------------------------------------------------------------------
// Read assertions: current-Term scope, dedupe, legacy readability, integrity.
// ---------------------------------------------------------------------------
$read = new AcademyTabReadService();
$rows = $read->enrolments(50);
$byId = array();
foreach ($rows as $row) $byId[(int) $row['enrolment_id']] = $row;
dzn_enrolment_assert(isset($byId[$e1]), 'The canonical enrolment must be listed');
$canonical = $byId[$e1];
$classIds = array_map(static fn(array $class): int => (int) $class['lesson_id'], $canonical['classes']);
dzn_enrolment_assert(!in_array($oldLesson, $classIds, true), 'An older-Term class must never appear in the current-Term detail');
dzn_enrolment_assert(in_array($l1, $classIds, true) && in_array($l12, $classIds, true) === false, 'Current-Term classes render and the stray unscheduled lesson is excluded');
dzn_enrolment_assert((int) $canonical['integrity']['stray_unscheduled'] === 1, 'The stray unscheduled lesson must be one integrity warning');
dzn_enrolment_assert(count(array_unique($classIds)) === count($classIds), 'No lesson may render twice');
$l7Classes = array_values(array_filter($canonical['classes'], static fn(array $class): bool => (int) $class['lesson_id'] === $l7));
dzn_enrolment_assert(count($l7Classes) === 1, 'Both schedule truths for one lesson must yield one class');
dzn_enrolment_assert((int) $canonical['integrity']['legacy_canonical_duplicates'] === 1, 'The deduped schedule truths must be reported once');
dzn_enrolment_assert($l7Classes[0]['starts_at_utc'] === dzn_enrolment_slot(6, '09:00:00')['start'], 'The canonical schedule truth must win the duplicate');
dzn_enrolment_assert((int) $canonical['next_class_lesson_id'] === $l7, 'The next class must be the earliest current-Term occurrence');
dzn_enrolment_assert($canonical['next_class_utc'] === dzn_enrolment_slot(6, '09:00:00')['start'], 'The next class must use the canonical truth, not the legacy duplicate');

$progress = $canonical['term_progress'];
dzn_enrolment_assert(count($progress['slots']) === 12, 'The Term must render 12 session indicators');
dzn_enrolment_assert((int) $progress['counts']['completed'] === 1, 'A delivered completed class must be one completed session');
dzn_enrolment_assert((int) $progress['counts']['absent'] === 2, 'Both recorded student no-shows must be absent sessions');
dzn_enrolment_assert((int) $progress['counts']['cancelled'] === 1, 'A cancelled class must be one cancelled session');
dzn_enrolment_assert((int) $progress['counts']['awaiting'] === 1, 'An ended class without an outcome must be awaiting');
dzn_enrolment_assert((int) $progress['counts']['rescheduled'] === 1, 'A moved occurrence must be one rescheduled session');
dzn_enrolment_assert((int) $progress['counts']['scheduled'] === 5, 'Every remaining future class must be scheduled');
dzn_enrolment_assert((int) $progress['counts']['not_scheduled'] === 1, 'The stray lesson must be the one not-scheduled indicator');
dzn_enrolment_assert($canonical['renewal_count'] === 1, 'The second Term is the one renewal');

dzn_enrolment_assert(isset($byId[$e2]), 'A legacy enrolment must stay readable');
dzn_enrolment_assert(count($byId[$e2]['classes']) === 1 && (int) $byId[$e2]['classes'][0]['lesson_id'] === $lLegacy, 'The legacy lesson must render without a canonical Term');
dzn_enrolment_assert(empty($byId[$e2]['classes'][0]['can_cancel']), 'A legacy class is never offered the canonical cancellation');

// ---------------------------------------------------------------------------
// Attendance source and recording permission.
// ---------------------------------------------------------------------------
$intake = new CanonicalAttendanceIntakeService();
$cutover = gmdate('Y-m-d H:i:s', time() + 60);
$intake->recordCutoverPolicy($cutover, 'academy-enrolment-runtime-cutover-' . $nowTs);
$claim = $intake->submitClaim($l8, (int) $s8['id'], array(
    'claim_kind' => 'attendance_claim',
    'observed_at' => gmdate('Y-m-d H:i:s'),
    'reason_code' => 'administrator_attendance_confirmation',
    'evidence_reference' => 'academy-runtime-absence-request',
), 'academy-enrolment-runtime-claim-' . $nowTs);
dzn_enrolment_assert((int) $claim['case_id'] > 0, 'The attendance claim must create a canonical case');

$classForDetail = array(
    'lesson_id' => $l8, 'lesson_uid' => (string) $wpdb->get_var($wpdb->prepare("SELECT uid FROM {$p}lessons WHERE id=%d", $l8)),
    'schedule_version_id' => (int) $s8['id'], 'starts_at_utc' => dzn_enrolment_slot(22, '10:00:00')['start'],
    'ends_at_utc' => dzn_enrolment_slot(22, '10:00:00')['end'], 'local_date' => dzn_enrolment_slot(22, '10:00:00')['date'],
    'local_time' => dzn_enrolment_slot(22, '10:00:00')['time'], 'timezone' => 'UTC', 'duration_minutes' => 45,
    'state' => 'authorised', 'outcome_code' => '', 'attendance_state' => '', 'canonical' => true, 'version_count' => 1,
);
$detailRead = new AcademyClassDetailReadService();
$directAttendance = null;
$directAttendanceError = '';
try {
    $directAttendance = (new CanonicalAttendanceReadService())->forOccurrence($l8, (int) $s8['id']);
} catch (Throwable $error) {
    $directAttendanceError = get_class($error) . ': ' . $error->getMessage();
}
if ($directAttendance === null) {
    $casesRepo = new CanonicalAttendanceRepository();
    $lessonsRepo = new CanonicalLessonAuthorityRepository();
    $schedulesRepo = new CanonicalLessonScheduleRepository();
    $case = $casesRepo->caseFor($l8, (int) $s8['id']);
    $lessonRow = $lessonsRepo->lesson($l8);
    $checks = array(
        'case' => $case ? (int) $case->id : 0,
        'case_valid' => $case !== null && CanonicalAttendanceValidator::validForCase((int) $case->id, $casesRepo, $lessonsRepo, $schedulesRepo),
        'lesson_valid' => $lessonRow !== null && CanonicalLessonAuthorityValidator::valid($lessonRow, $lessonsRepo->events($l8), $lessonsRepo),
        'schedule_valid' => CanonicalLessonScheduleValidator::validForLesson($l8, $schedulesRepo, $lessonsRepo),
        'delivery_valid' => CanonicalLessonDeliveryValidator::validForLesson($l8),
        'obligation_valid' => CanonicalAcademyObligationValidator::validForLesson($l8),
    );
    $versions = $schedulesRepo->versionsForLesson($l8);
    $events = $schedulesRepo->eventsForLesson($l8);
    $version = $versions[0] ?? null;
    $event = $events[0] ?? null;
    $assignmentRow = $version ? $lessonsRepo->assignmentById((int) $version->teacher_assignment_id) : null;
    $checks['schedule_detail'] = array(
        'lesson' => $lessonRow,
        'version' => $version,
        'event' => $event,
        'assignment' => $assignmentRow,
        'version_count' => count($versions),
        'event_count' => count($events),
    );
    throw new RuntimeException('The canonical attendance read failed: ' . $directAttendanceError . ' checks=' . json_encode($checks));
}
$details = $detailRead->details(array($classForDetail));
$attendance = $details[$l8]['attendance'];
dzn_enrolment_assert($attendance['permitted'] === true, 'The attendance-review permission must expose attendance evidence');
dzn_enrolment_assert($attendance['available'] === true, 'The canonical attendance read must compose for a valid case');
dzn_enrolment_assert(count($attendance['claims']) >= 1, 'The absence request claim must be visible');
dzn_enrolment_assert((string) $attendance['source'] === 'Attendance confirmation', 'The administrator attendance claim must be labelled as a confirmation, not an absence request');
dzn_enrolment_assert(!empty($attendance['claims'][0]['is_confirmation']) && empty($attendance['claims'][0]['is_absence']), 'The confirmation claim must be distinguished from an absence claim');
$recording = $details[$l8]['recording'];
dzn_enrolment_assert($recording['permitted'] === true && $recording['present'] === true, 'A recording operator must see the recording status');
dzn_enrolment_assert((int) $recording['duration_ms'] === 2700000, 'The recording duration is a distinct measured value');
dzn_enrolment_assert($details[$l8]['meet']['state'] === 'ready' && $details[$l8]['meet']['link_recorded'] === true, 'The Meet projection state and recorded link must be visible');

$plain = wp_insert_user(array(
    'user_login' => 'academy-plain-' . substr(wp_generate_uuid4(), 0, 8),
    'user_pass' => wp_generate_password(32, true, true),
    'user_email' => 'academy-plain-' . wp_generate_uuid4() . '@dzn.invalid',
    'role' => 'subscriber',
));
dzn_enrolment_assert(!is_wp_error($plain), 'The permission test user must be created');
$plainUser = get_user_by('id', (int) $plain);
$plainUser->add_cap('dzn_manage_canonical_lessons');
wp_set_current_user((int) $plain);
$plainDetails = $detailRead->details(array($classForDetail));
dzn_enrolment_assert($plainDetails[$l8]['recording']['permitted'] === false, 'Recording evidence must be refused without a recording capability');
dzn_enrolment_assert($plainDetails[$l8]['attendance']['permitted'] === false, 'Attendance evidence must be refused without the review capability');
wp_set_current_user(1);

// ---------------------------------------------------------------------------
// Attendance confirmation: staff evidence, exact occurrence end and replay.
// ---------------------------------------------------------------------------
// A past cutover policy covers the ended/in-progress occurrences without pretending a future
// policy is authoritative for them. The policy row is immutable production authority; this
// disposable fixture writes the same shape the intake command would have written earlier.
$pastPolicy = dzn_enrolment_insert('canonical_attendance_cutover_policies', array(
    'uid' => dzn_enrolment_uid('cutover-past'),
    'policy_version' => 'canonical_attendance_cutover_v1',
    'cutover_utc' => gmdate('Y-m-d H:i:s', time() - 30 * 86400),
    'rule_version' => CanonicalAttendanceRule::RULE_VERSION,
    'threshold_seconds' => CanonicalAttendanceRule::THRESHOLD_SECONDS,
    'pre_grace_seconds' => CanonicalAttendanceRule::PRE_GRACE_SECONDS,
    'post_grace_seconds' => CanonicalAttendanceRule::POST_GRACE_SECONDS,
    'created_at' => $now,
    'created_by' => 1,
));
dzn_enrolment_assert($pastPolicy > 0, 'The past attendance cutover policy must be seeded');

$e4 = dzn_enrolment_enrolment(4, 4, 'canonical_student_course_v1', 'current', 1);
$a4 = dzn_enrolment_assignment($e4);
$t4 = dzn_enrolment_term($e4, 1, 'current', 1);
$lConfirm = dzn_enrolment_lesson($t4, $e4, $a4, 1, 'authorised');
$confirmSlot = dzn_enrolment_slot_from(time() - 3600);
$sConfirm = dzn_enrolment_schedule($lConfirm, $e4, $t4, $a4, $confirmSlot, 1, 1, null, null);
dzn_enrolment_lifecycle($lConfirm, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($lConfirm, 1, 'scheduled', null, $sConfirm['id'], $sConfirm['created_at']);

$lProgress = dzn_enrolment_lesson($t4, $e4, $a4, 2, 'authorised');
$progressSlot = dzn_enrolment_slot_from(time() - 300);
$sProgress = dzn_enrolment_schedule($lProgress, $e4, $t4, $a4, $progressSlot, 1, 1, null, null);
dzn_enrolment_lifecycle($lProgress, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($lProgress, 1, 'scheduled', null, $sProgress['id'], $sProgress['created_at']);

$attendanceCounts = static function (int $lessonId) use ($wpdb, $p): array {
    return array(
        'cases' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_cases WHERE lesson_id=%d", $lessonId)),
        'evidence' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE lesson_id=%d", $lessonId)),
        'decisions' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions d INNER JOIN {$p}canonical_attendance_cases c ON c.id=d.case_id WHERE c.lesson_id=%d", $lessonId)),
        'commands' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE lesson_id=%d", $lessonId)),
    );
};
$emptyAttendance = array('cases' => 0, 'evidence' => 0, 'decisions' => 0, 'commands' => 0);
dzn_enrolment_assert($attendanceCounts($lConfirm) === $emptyAttendance, 'The ended confirmation fixture starts with no attendance rows');
dzn_enrolment_assert($attendanceCounts($lProgress) === $emptyAttendance, 'The in-progress fixture starts with no attendance rows');

// A blank staff evidence reference is refused by the command and by the authority itself.
$commands = new AcademyClassCommandService();
dzn_enrolment_assert($lConfirm > 0 && (int) $sConfirm['id'] > 0, 'The confirmation fixture must carry lesson and schedule ids');
dzn_enrolment_assert(current_user_can('dzn_manage_canonical_attendance_review'), 'The runtime actor must hold the attendance review capability at confirmation time');
$blankCommand = null;
try {
    $commands->changeAttendance($lConfirm, (int) $sConfirm['id'], '   ');
} catch (Throwable $error) {
    $blankCommand = $error->getMessage();
}
dzn_enrolment_assert($blankCommand === 'attendance_evidence_reference_required', 'A blank staff evidence reference must be refused; got ' . var_export($blankCommand, true) . ' user=' . get_current_user_id() . ' cap=' . (current_user_can('dzn_manage_canonical_attendance_review') ? '1' : '0') . ' lesson=' . $lConfirm . ' version=' . (int) $sConfirm['id']);
$blankAuthority = null;
try {
    (new AdminAttendanceConfirmationService())->confirm($lConfirm, (int) $sConfirm['id'], array('evidence_reference' => ''), 'runtime-blank-' . $nowTs);
} catch (Throwable $error) {
    $blankAuthority = $error->getMessage();
}
dzn_enrolment_assert($blankAuthority === 'attendance_evidence_reference_required', 'The attendance authority must refuse a blank reference');
dzn_enrolment_assert($attendanceCounts($lConfirm) === $emptyAttendance, 'A blank reference must leave no case, evidence, decision or command');

// A class that has started but not ended is refused before any claim is written.
$progressCommand = null;
try {
    $commands->changeAttendance($lProgress, (int) $sProgress['id'], 'runtime in-progress evidence');
} catch (Throwable $error) {
    $progressCommand = $error->getMessage();
}
dzn_enrolment_assert($progressCommand === 'occurrence_not_ended', 'An in-progress class must be refused until the occurrence ends');
$progressAuthority = null;
try {
    (new AdminAttendanceConfirmationService())->confirm($lProgress, (int) $sProgress['id'], array('evidence_reference' => 'runtime in-progress authority'), 'runtime-progress-' . $nowTs);
} catch (Throwable $error) {
    $progressAuthority = $error->getMessage();
}
dzn_enrolment_assert($progressAuthority === 'occurrence_not_ended', 'The attendance authority must enforce the occurrence end');
dzn_enrolment_assert($attendanceCounts($lProgress) === $emptyAttendance, 'An in-progress refusal must leave no case, evidence, decision or command');

// The same staff evidence retried a second later must replay the canonical payload, not add a
// second claim or decision.
$confirmed = $commands->changeAttendance($lConfirm, (int) $sConfirm['id'], 'runtime staff confirmation');
dzn_enrolment_assert((string) ($confirmed['state'] ?? '') === 'settled', 'An ended class with staff evidence must settle');
$beforeReplay = $attendanceCounts($lConfirm);
dzn_enrolment_assert($beforeReplay['cases'] === 1 && $beforeReplay['evidence'] === 1, 'The first confirmation must record exactly one case and one claim');
dzn_enrolment_assert($beforeReplay['decisions'] > 0 && $beforeReplay['commands'] > 0, 'The first confirmation must record its decisions and commands');
sleep(1);
$replayed = $commands->changeAttendance($lConfirm, (int) $sConfirm['id'], 'runtime staff confirmation');
dzn_enrolment_assert(!empty($replayed['idempotent']), 'A later-second retry must replay idempotently');
$afterReplay = $attendanceCounts($lConfirm);
dzn_enrolment_assert($afterReplay === $beforeReplay, 'A later-second replay must not duplicate evidence, decisions or commands');
dzn_enrolment_assert($afterReplay['evidence'] === 1, 'A later-second replay must leave exactly one claim');

// ---------------------------------------------------------------------------
// Two-connection cancellation-first staff confirmation.
// ---------------------------------------------------------------------------
$e7 = dzn_enrolment_enrolment(7, 7, 'canonical_student_course_v1', 'current', 1);
$a7 = dzn_enrolment_assignment($e7);
$t7 = dzn_enrolment_term($e7, 1, 'current', 1);
$lRace = dzn_enrolment_lesson($t7, $e7, $a7, 1, 'authorised');
$raceSlot = dzn_enrolment_slot_from(time() - 3600);
$sRace = dzn_enrolment_schedule($lRace, $e7, $t7, $a7, $raceSlot, 1, 1, null, null);
dzn_enrolment_lifecycle($lRace, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($lRace, 1, 'scheduled', null, $sRace['id'], $sRace['created_at']);
dzn_enrolment_assert($attendanceCounts($lRace) === $emptyAttendance, 'The cancellation-first fixture starts with no attendance rows');

dzn_enrolment_assert(function_exists('proc_open'), 'The two-connection regression requires proc_open');
$raceDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-academy-cancel-hold-' . bin2hex(random_bytes(6));
dzn_enrolment_assert(mkdir($raceDir, 0700, true), 'The cancellation-hold fixture directory must be creatable');
$raceLocked = $raceDir . '/locked';
$raceStarted = $raceDir . '/started';
$raceErrorFile = $raceDir . '/child-error';
$childEnv = getenv();
if (!is_array($childEnv)) $childEnv = array();
$childEnv = array_merge($childEnv, array(
    'DZN_ACADEMY_CANCEL_HOLD' => 'authority',
    'DZN_WP_ROOT' => ABSPATH,
    'DZN_CHILD_LESSON' => (string) $lRace,
    'DZN_CHILD_VERSION' => (string) $sRace['id'],
    'DZN_CHILD_LOCKED' => $raceLocked,
    'DZN_CHILD_STARTED' => $raceStarted,
    'DZN_CHILD_ERROR' => $raceErrorFile,
    'DZN_CHILD_KEY' => 'academy-race-' . $nowTs,
    'DZN_CHILD_REFERENCE' => 'academy race cancellation',
));
$child = proc_open(array(PHP_BINARY, __DIR__ . '/academy-enrolment-cancel-hold.php'), array(
    1 => array('pipe', 'w'),
    2 => array('pipe', 'w'),
), $childPipes, null, $childEnv);
dzn_enrolment_assert(is_resource($child), 'The cancellation-hold child process must start');
$deadline = microtime(true) + 20.0;
while (!is_file($raceLocked) && microtime(true) < $deadline) usleep(50000);
dzn_enrolment_assert(is_file($raceLocked), 'The cancellation child must hold the canonical locks');
file_put_contents($raceStarted, 'started');

$raceRefusal = null;
$raceStartedAt = microtime(true);
try {
    (new AdminAttendanceConfirmationService())->confirm($lRace, (int) $sRace['id'], array(
        'evidence_reference' => 'academy race staff confirmation',
        'evidence_channel' => 'staff_record',
    ), 'academy-race-confirm-' . $nowTs);
} catch (Throwable $error) {
    $raceRefusal = $error->getMessage();
}
$raceElapsed = microtime(true) - $raceStartedAt;
$childStdout = stream_get_contents($childPipes[1]);
$childStderr = stream_get_contents($childPipes[2]);
fclose($childPipes[1]);
fclose($childPipes[2]);
$childExit = proc_close($child);
$childError = is_file($raceErrorFile) ? trim((string) file_get_contents($raceErrorFile)) : '';
@unlink($raceLocked);
@unlink($raceStarted);
@unlink($raceErrorFile);
@rmdir($raceDir);

dzn_enrolment_assert($childExit === 0 && $childError === '', 'The cancellation child must commit cleanly: ' . $childError . ' ' . trim($childStderr));
dzn_enrolment_assert($raceRefusal !== null, 'A staff confirmation that loses the cancellation race must be refused');
dzn_enrolment_assert(in_array($raceRefusal, array('stale_schedule_version', 'canonical_lesson_cancelled'), true), 'The lost-race confirmation must be refused by the canonical occurrence guard, got ' . $raceRefusal);
dzn_enrolment_assert($raceElapsed >= 1.5, 'The competing confirmation must reach the contested lock, elapsed=' . $raceElapsed);
dzn_enrolment_assert($attendanceCounts($lRace) === $emptyAttendance, 'A refused lost-race confirmation must leave no attendance case, evidence, decision or command');
dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d", $lRace)) === 'cancelled', 'The cancellation child must commit the lesson cancellation');
dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT applicable_slot FROM {$p}canonical_lesson_schedule_versions WHERE id=%d", (int) $sRace['id'])) !== '1', 'The cancellation child must commit the schedule release');

// ---------------------------------------------------------------------------
// Class evidence: canonical-first next class, exact version binding and labels.
// ---------------------------------------------------------------------------
// A canonical applicable occurrence in the past must not fall through to a future legacy row.
$e5 = dzn_enrolment_enrolment(5, 5, 'canonical_student_course_v1', 'current', 1);
$a5 = dzn_enrolment_assignment($e5);
$t5 = dzn_enrolment_term($e5, 1, 'current', 1);
$l5c = dzn_enrolment_lesson($t5, $e5, $a5, 1, 'authorised');
$s5c = dzn_enrolment_schedule($l5c, $e5, $t5, $a5, dzn_enrolment_slot_from(time() - 7200), 1, 1, null, null);
dzn_enrolment_lifecycle($l5c, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($l5c, 1, 'scheduled', null, $s5c['id'], $s5c['created_at']);
dzn_enrolment_legacy_schedule($l5c, dzn_enrolment_slot_from(time() + 86400));

// An enrolment whose only lesson has no schedule at all must surface the all-unscheduled warning.
$e6 = dzn_enrolment_enrolment(6, 6, 'canonical_student_course_v1', 'current', 1);
$a6 = dzn_enrolment_assignment($e6);
$t6 = dzn_enrolment_term($e6, 1, 'current', 1);
$l6unscheduled = dzn_enrolment_lesson($t6, $e6, $a6, 1, 'authorised');
dzn_enrolment_lifecycle($l6unscheduled, 'authorised', 'canonical_standard_issued', 1, $now);

// Current evidence for L5 is bound to its applicable v2. The Meet/calendar/attendance evidence is
// historical v1 (labelled); the recording evidence is the exact v2 recording, and the playback
// badge must follow that row even though a newer historical recording exists for the lesson.
$l5v1 = (int) $s5a['id'];
$l5v1Uid = (string) $s5a['uid'];
$l5v1Slot = dzn_enrolment_slot(20, '10:00:00');
$l5v2 = (int) $s5b['id'];
$l5v2Uid = (string) $s5b['uid'];
dzn_enrolment_case($l5, $l5v1, $e1, $t, $a1, $l5v1Slot, $pastPolicy, 'ready_for_review');
$currentRecordingId = dzn_enrolment_recording($l5, $l5v2, $l5v2Uid, 1, 1, 1800000);
$currentRecording = $wpdb->get_row($wpdb->prepare("SELECT uid FROM {$p}recordings WHERE id=%d", $currentRecordingId));
$currentRecordingUid = $currentRecording ? (string) $currentRecording->uid : '';
dzn_enrolment_assert($currentRecordingUid !== '', 'The current recording fixture must have a UID');
// The historical recording is newer by id and not a playback candidate. A lesson-level descriptor
// would pick it; the exact-recording badge must not.
dzn_enrolment_recording($l5, $l5v1, $l5v1Uid, 1, 1, 1200000, 'quarantined');
$studentLink = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT id FROM {$p}student_principal_links WHERE student_id=%d AND wordpress_user_id=%d AND status='active' AND revoked_at IS NULL LIMIT 1",
    1, 1
));
if ($studentLink < 1) {
    dzn_enrolment_insert('student_principal_links', array(
        'student_id' => 1, 'wordpress_user_id' => 1, 'status' => 'active', 'link_sequence' => 1,
        'active_slot' => 1, 'version' => 1, 'verification_basis' => 'runtime_fixture',
        'evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'academy-enrolment-runtime-link',
        'evidence_at' => $now, 'linked_at' => $now, 'linked_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
}
update_option('dzn_recording_service_health', array(
    'received_at' => time(), 'ready' => true, 'archive_available' => true,
    'archive_mount_identity' => 'academy-enrolment-runtime', 'archive_free_bytes' => 1073741824,
));
dzn_enrolment_meet($l5, $l5v1, $l5v1Slot);
dzn_enrolment_calendar($l5, $l5v1, $l5v1Slot);
dzn_enrolment_reschedule_notice($l5, $l5v1, $e1, $t, $a1, $l5v1Slot);

// A cancelled class whose only schedule version is historical must label all exact evidence as
// historical as well.
$l3Slot = dzn_enrolment_slot(3, '10:00:00');
dzn_enrolment_recording($l3, (int) $s3['id'], (string) $s3['uid'], 1, 1, 600000);
dzn_enrolment_meet($l3, (int) $s3['id'], $l3Slot);
dzn_enrolment_calendar($l3, (int) $s3['id'], $l3Slot);

// An absence request is a distinct claim kind from an attendance confirmation.
$absence = $intake->submitClaim($l4, (int) $s4['id'], array(
    'claim_kind' => 'advance_absence_claim',
    'observed_at' => gmdate('Y-m-d H:i:s'),
    'reason_code' => 'student_advance_absence',
    'evidence_reference' => 'academy-runtime-absence-request-2',
), 'academy-enrolment-runtime-absence-' . $nowTs);
dzn_enrolment_assert((int) $absence['case_id'] > 0, 'The absence request must create an attendance case');

$reread = $read->enrolments(50);
$byId = array();
foreach ($reread as $row) $byId[(int) $row['enrolment_id']] = $row;
dzn_enrolment_assert(isset($byId[$e5]), 'The canonical-first fixture must be listed');
dzn_enrolment_assert(($byId[$e5]['next_class_utc'] ?? '') === '', 'A past canonical occurrence must not fall through to a future legacy occurrence');
dzn_enrolment_assert(isset($byId[$e6]) && $byId[$e6]['classes'] === array(), 'An all-unscheduled Term must expose no class rows');
dzn_enrolment_assert((int) $byId[$e6]['integrity']['stray_unscheduled'] === 1, 'The all-unscheduled Term must carry the integrity warning count');

$e1Classes = array();
foreach ($byId[$e1]['classes'] as $class) $e1Classes[(int) $class['lesson_id']] = $class;
$l5detail = (array) ($e1Classes[$l5]['detail'] ?? array());
dzn_enrolment_assert(empty($l5detail['recording']['historical']) && (int) $l5detail['recording']['schedule_version_id'] === $l5v2, 'The current recording must bind to the exact displayed schedule version');
dzn_enrolment_assert((string) $l5detail['recording']['uid'] === $currentRecordingUid, 'The recording badge must identify the displayed recording');
dzn_enrolment_assert(!empty($l5detail['recording']['playback_available']), 'The playback badge must follow the exact displayed recording, not a newer historical one');
$l5LessonUid = (string) $wpdb->get_var($wpdb->prepare("SELECT uid FROM {$p}lessons WHERE id=%d", $l5));
$lessonLevelDescriptor = (new \Delnavazan\Platform\Core\Application\Recording\RecordingPlaybackGrantService())->descriptorForLesson($l5LessonUid);
dzn_enrolment_assert(empty($lessonLevelDescriptor['available']), 'The lesson-level descriptor must resolve the newer historical recording and remain unavailable');
dzn_enrolment_assert(!empty($l5detail['meet']['historical']) && (int) $l5detail['meet']['schedule_version_id'] === $l5v1, 'A Meet room from another version must be labelled historical');
dzn_enrolment_assert(!empty($l5detail['calendar']['historical']) && (int) $l5detail['calendar']['schedule_version_id'] === $l5v1, 'A calendar projection from another version must be labelled historical');
dzn_enrolment_assert(!empty($l5detail['attendance']['historical']) && (int) $l5detail['attendance']['schedule_version_id'] === $l5v1, 'Attendance from another version must be labelled historical');
dzn_enrolment_assert((string) $l5detail['attendance']['source'] === 'Historical evidence', 'A historical attendance case must name itself historical');
dzn_enrolment_assert(!empty($l5detail['notifications']['available']), 'Portal-only reschedule notices must make notification evidence available');
$noticeKeys = array_map(static fn(array $row): string => (string) ($row['event_key'] ?? ''), (array) ($l5detail['notifications']['rows'] ?? array()));
dzn_enrolment_assert(in_array('class_rescheduled', $noticeKeys, true), 'A portal-only reschedule notice must be included');

$l3detail = (array) ($e1Classes[$l3]['detail'] ?? array());
dzn_enrolment_assert(!empty($e1Classes[$l3]['schedule_historical']), 'A cancelled released class must be marked historical');
dzn_enrolment_assert(!empty($l3detail['recording']['historical']) && !empty($l3detail['meet']['historical']) && !empty($l3detail['calendar']['historical']), 'Exact evidence on a historical occurrence must be labelled historical');

$l4detail = (array) ($e1Classes[$l4]['detail'] ?? array());
$l4claims = (array) ($l4detail['attendance']['claims'] ?? array());
dzn_enrolment_assert((string) $l4detail['attendance']['source'] === 'Absence request', 'An advance absence claim must be labelled as an absence request');
dzn_enrolment_assert(!empty($l4claims) && !empty($l4claims[0]['is_absence']) && empty($l4claims[0]['is_confirmation']), 'The absence claim must not be labelled as an attendance confirmation');

$l8detail = (array) ($e1Classes[$l8]['detail'] ?? array());
$l8claims = (array) ($l8detail['attendance']['claims'] ?? array());
dzn_enrolment_assert(!empty($l8claims) && !empty($l8claims[0]['is_confirmation']) && empty($l8claims[0]['is_absence']), 'The administrator attendance claim must remain an attendance confirmation');

$l4Class = (array) ($e1Classes[$l4] ?? array());
dzn_enrolment_assert((string) ($l4Class['status_key'] ?? '') === 'awaiting_outcome', 'An ended class without an outcome must be awaiting an outcome');
dzn_enrolment_assert(!empty($l4Class['can_absent']) && !empty($l4Class['can_change_attendance']) && empty($l4Class['can_reschedule']), 'An ended class may take attendance actions but not be rescheduled');
$l7Class = (array) ($e1Classes[$l7] ?? array());
dzn_enrolment_assert((string) ($l7Class['status_key'] ?? '') === 'scheduled' && !empty($l7Class['can_reschedule']) && empty($l7Class['can_change_attendance']), 'A future class may be rescheduled but not take attendance actions');
$e4Classes = array();
foreach ((array) ($byId[$e4]['classes'] ?? array()) as $class) $e4Classes[(int) $class['lesson_id']] = $class;
$progressClass = (array) ($e4Classes[$lProgress] ?? array());
dzn_enrolment_assert((string) ($progressClass['status_key'] ?? '') === 'in_progress', 'A started, not-ended class must be in progress, not awaiting an outcome');
dzn_enrolment_assert(empty($progressClass['can_absent']) && empty($progressClass['can_change_attendance']) && empty($progressClass['can_reschedule']), 'An in-progress class must not offer attendance actions or a reschedule');

// ---------------------------------------------------------------------------
// Atomic cancellation: stale version, rollback after release, retry, capability.
// ---------------------------------------------------------------------------
// A stale version is refused before any change.
$stale = null;
try {
    $commands->cancelClass($l10, (int) $s10['id'] + 999, 'teacher_cancelled', 'stale');
} catch (Throwable $error) {
    $stale = $error->getMessage();
}
dzn_enrolment_assert($stale === 'stale_schedule_version', 'A stale schedule version must be refused');
dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT applicable_slot FROM {$p}canonical_lesson_schedule_versions WHERE id=%d", (int) $s10['id'])) === '1', 'A stale refusal must not release the schedule');

// The delivery outcome makes the guard refuse after the release ran; the transaction must roll
// back both the release and the cancellation.
$failed = null;
try {
    $commands->cancelClass($l9, (int) $s9['id'], 'academy_unavailable', 'atomic-failure');
} catch (Throwable $error) {
    $failed = $error->getMessage();
}
dzn_enrolment_assert($failed === 'delivery_outcome_exists', 'The guard must refuse a class that already holds an outcome');
dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d", $l9)) === 'authorised', 'A failed cancellation must leave the lesson authorised');
dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT applicable_slot FROM {$p}canonical_lesson_schedule_versions WHERE id=%d", (int) $s9['id'])) === '1', 'A failed cancellation must leave the occurrence applicable');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_events WHERE lesson_id=%d AND event_type='released'", $l9)) === 0, 'A failed cancellation must not leave a released event');

// The same class is retryable with a reason that the guard does not block.
$retry = $commands->cancelClass($l9, (int) $s9['id'], 'teacher_cancelled', 'atomic-failure');
dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d", $l9)) === 'cancelled', 'The retry must cancel the lesson');
dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT applicable_slot FROM {$p}canonical_lesson_schedule_versions WHERE id=%d", (int) $s9['id'])) !== '1', 'The retry must release the occurrence');
$cancelEvidenceBefore = (string) $wpdb->get_var($wpdb->prepare("SELECT evidence_at FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id=%d AND operation='schedule_release'", $l9));
// An identical retry in a later second must reuse the durable evidence instant and replay, not conflict.
$beforeSecond = gmdate('Y-m-d H:i:s');
while (gmdate('Y-m-d H:i:s') === $beforeSecond) usleep(100000);
$retryAgain = $commands->cancelClass($l9, (int) $s9['id'], 'teacher_cancelled', 'atomic-failure');
dzn_enrolment_assert(!empty($retryAgain['idempotent']), 'A later-second identical cancellation retry must converge idempotently');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d AND to_state='cancelled'", $l9)) === 1, 'A retry must never write a second cancellation event');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_events WHERE lesson_id=%d AND event_type='released'", $l9)) === 1, 'A later-second identical retry must never write a second release event');
$cancelEvidenceAfter = (string) $wpdb->get_var($wpdb->prepare("SELECT evidence_at FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id=%d AND operation='schedule_release'", $l9));
dzn_enrolment_assert($cancelEvidenceAfter === $cancelEvidenceBefore, 'A later-second identical retry must reuse the stored evidence instant');

// Changed cancellation inputs must never replay the first cancellation result.
foreach (array(
    'changed reason' => array('student_cancelled', 'atomic-failure', (int) $s9['id']),
    'changed note' => array('teacher_cancelled', 'changed-evidence-reference', (int) $s9['id']),
    'changed schedule version' => array('teacher_cancelled', 'atomic-failure', (int) $s9['id'] + 999),
) as $label => $changedInput) {
    $changedRefusal = null;
    try {
        $commands->cancelClass($l9, $changedInput[2], $changedInput[0], $changedInput[1]);
    } catch (Throwable $error) {
        $changedRefusal = $error->getMessage();
    }
    dzn_enrolment_assert($changedRefusal === 'stale_schedule_version', 'A cancellation retry with ' . $label . ' must be refused as stale, never replay the first result; got ' . var_export($changedRefusal, true));
}
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_events WHERE lesson_id=%d AND event_type='released'", $l9)) === 1, 'Changed-input retries must not write another release event');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d AND to_state='cancelled'", $l9)) === 1, 'Changed-input retries must not write another cancellation event');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id=%d AND operation='schedule_release'", $l9)) === 1, 'Changed-input retries must not persist another schedule release command');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands WHERE expected_lesson_id=%d AND operation='cancel'", $l9)) === 1, 'Changed-input retries must not persist another cancellation command');

// A lesson-only operator must be refused before the transaction starts.
wp_set_current_user((int) $plain);
$denied = null;
try {
    $commands->cancelClass($l10, (int) $s10['id'], 'teacher_cancelled', 'no-schedule-cap');
} catch (Throwable $error) {
    $denied = $error->getMessage();
}
dzn_enrolment_assert($denied === 'Unauthorized', 'Cancellation must require the schedule capability up front');
dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d", $l10)) === 'authorised', 'A capability refusal must not change the lesson');
wp_set_current_user(1);

// ---------------------------------------------------------------------------
// Advance-cancellation reasons remain idempotent after the scheduled start passes.
// ---------------------------------------------------------------------------
$e8 = dzn_enrolment_enrolment(8, 8, 'canonical_student_course_v1', 'current', 1);
$a8 = dzn_enrolment_assignment($e8);
$t8 = dzn_enrolment_term($e8, 1, 'current', 1);
$boundaryStart = time() + 5;
$boundarySlot = dzn_enrolment_slot_from($boundaryStart);
$boundaryRows = array();
$boundarySequence = 1;
foreach (array(
    array('academy_unavailable', 'boundary-academy-retry'),
    array('attested_non_delivery', 'boundary-attested-retry'),
) as $boundaryCase) {
    list($boundaryReason, $boundaryNote) = $boundaryCase;
    $boundaryLesson = dzn_enrolment_lesson($t8, $e8, $a8, $boundarySequence++, 'authorised');
    $boundarySchedule = dzn_enrolment_schedule($boundaryLesson, $e8, $t8, $a8, $boundarySlot, 1, 1, null, null);
    dzn_enrolment_lifecycle($boundaryLesson, 'authorised', 'canonical_standard_issued', 1, $now);
    dzn_enrolment_schedule_event($boundaryLesson, 1, 'scheduled', null, $boundarySchedule['id'], $boundarySchedule['created_at']);
    $first = $commands->cancelClass($boundaryLesson, (int) $boundarySchedule['id'], $boundaryReason, $boundaryNote);
    dzn_enrolment_assert(empty($first['idempotent']), 'The pre-start ' . $boundaryReason . ' cancellation must be a fresh write');
    dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d", $boundaryLesson)) === 'cancelled', 'The pre-start ' . $boundaryReason . ' cancellation must cancel the lesson');
    $boundaryRows[] = array($boundaryLesson, (int) $boundarySchedule['id'], $boundaryReason, $boundaryNote);
}
while (time() < $boundaryStart) usleep(50000);
foreach ($boundaryRows as $boundaryRow) {
    list($boundaryLesson, $boundaryVersion, $boundaryReason, $boundaryNote) = $boundaryRow;
    $boundaryReplay = $commands->cancelClass($boundaryLesson, $boundaryVersion, $boundaryReason, $boundaryNote);
    dzn_enrolment_assert(!empty($boundaryReplay['idempotent']), 'A post-start identical retry of ' . $boundaryReason . ' must replay the committed cancellation');
    dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d AND to_state='cancelled'", $boundaryLesson)) === 1, 'A post-start ' . $boundaryReason . ' replay must not write another cancellation event');
    dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_events WHERE lesson_id=%d AND event_type='released'", $boundaryLesson)) === 1, 'A post-start ' . $boundaryReason . ' replay must not write another release event');
    dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id=%d AND operation='schedule_release'", $boundaryLesson)) === 1, 'A post-start ' . $boundaryReason . ' replay must not persist another schedule release command');
    dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands WHERE expected_lesson_id=%d AND operation='cancel'", $boundaryLesson)) === 1, 'A post-start ' . $boundaryReason . ' replay must not persist another cancellation command');
}

// ---------------------------------------------------------------------------
// Two-connection conflict retry: the second caller reads before the first commits.
// ---------------------------------------------------------------------------
$e9 = dzn_enrolment_enrolment(9, 9, 'canonical_student_course_v1', 'current', 1);
$a9 = dzn_enrolment_assignment($e9);
$t9 = dzn_enrolment_term($e9, 1, 'current', 1);
$lConflict = dzn_enrolment_lesson($t9, $e9, $a9, 1, 'authorised');
$conflictSlot = dzn_enrolment_slot(26, '10:00:00');
$sConflict = dzn_enrolment_schedule($lConflict, $e9, $t9, $a9, $conflictSlot, 1, 1, null, null);
dzn_enrolment_lifecycle($lConflict, 'authorised', 'canonical_standard_issued', 1, $now);
dzn_enrolment_schedule_event($lConflict, 1, 'scheduled', null, $sConflict['id'], $sConflict['created_at']);
$conflictNote = 'conflict-retry';
$conflictKey = 'academy-class-cancel:' . $lConflict . ':' . (int) $sConflict['id'] . ':teacher_cancelled:' . hash('sha256', $conflictNote) . ':1';
$conflictDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-academy-cancel-conflict-' . bin2hex(random_bytes(6));
dzn_enrolment_assert(mkdir($conflictDir, 0700, true), 'The cancellation conflict directory must be creatable');
$conflictLocked = $conflictDir . '/locked';
$conflictStarted = $conflictDir . '/started';
$conflictErrorFile = $conflictDir . '/child-error';
$conflictEnv = getenv();
if (!is_array($conflictEnv)) $conflictEnv = array();
$conflictEnv = array_merge($conflictEnv, array(
    'DZN_ACADEMY_CANCEL_HOLD' => 'authority',
    'DZN_WP_ROOT' => ABSPATH,
    'DZN_CHILD_LESSON' => (string) $lConflict,
    'DZN_CHILD_VERSION' => (string) $sConflict['id'],
    'DZN_CHILD_LOCKED' => $conflictLocked,
    'DZN_CHILD_STARTED' => $conflictStarted,
    'DZN_CHILD_ERROR' => $conflictErrorFile,
    'DZN_CHILD_KEY' => $conflictKey,
    'DZN_CHILD_REFERENCE' => $conflictNote,
));
$conflictChild = proc_open(array(PHP_BINARY, __DIR__ . '/academy-enrolment-cancel-hold.php'), array(
    1 => array('pipe', 'w'),
    2 => array('pipe', 'w'),
), $conflictPipes, null, $conflictEnv);
dzn_enrolment_assert(is_resource($conflictChild), 'The cancellation conflict child process must start');
$conflictDeadline = microtime(true) + 20.0;
while (!is_file($conflictLocked) && microtime(true) < $conflictDeadline) usleep(50000);
dzn_enrolment_assert(is_file($conflictLocked), 'The cancellation conflict child must hold the canonical locks');
$lockedSecond = (int) filemtime($conflictLocked);
while (time() <= $lockedSecond) usleep(50000);
file_put_contents($conflictStarted, 'started');
$conflictStartedAt = microtime(true);
$conflictReplay = null;
$conflictException = null;
try {
    $conflictReplay = $commands->cancelClass($lConflict, (int) $sConflict['id'], 'teacher_cancelled', $conflictNote);
} catch (Throwable $error) {
    $conflictException = $error->getMessage();
}
$conflictElapsed = microtime(true) - $conflictStartedAt;
$conflictStdout = stream_get_contents($conflictPipes[1]);
$conflictStderr = stream_get_contents($conflictPipes[2]);
fclose($conflictPipes[1]);
fclose($conflictPipes[2]);
$conflictExit = proc_close($conflictChild);
$conflictChildError = is_file($conflictErrorFile) ? trim((string) file_get_contents($conflictErrorFile)) : '';
@unlink($conflictLocked);
@unlink($conflictStarted);
@unlink($conflictErrorFile);
@rmdir($conflictDir);
dzn_enrolment_assert($conflictExit === 0 && $conflictChildError === '', 'The conflict child must commit cleanly: ' . $conflictChildError . ' ' . trim($conflictStderr));
dzn_enrolment_assert($conflictException === null, 'The second caller must resolve the conflict and replay, not refuse: ' . var_export($conflictException, true));
dzn_enrolment_assert(is_array($conflictReplay) && !empty($conflictReplay['idempotent']), 'The second caller must return an idempotent replay after the first commits');
dzn_enrolment_assert($conflictElapsed >= 1.5, 'The second caller must reach the contested canonical locks before the first commits, elapsed=' . $conflictElapsed);
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d AND to_state='cancelled'", $lConflict)) === 1, 'The two-connection conflict retry must not write another cancellation event');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_events WHERE lesson_id=%d AND event_type='released'", $lConflict)) === 1, 'The two-connection conflict retry must not write another release event');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id=%d AND operation='schedule_release'", $lConflict)) === 1, 'The two-connection conflict retry must persist one schedule release command');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands WHERE expected_lesson_id=%d AND operation='cancel'", $lConflict)) === 1, 'The two-connection conflict retry must persist one cancellation command');

// ---------------------------------------------------------------------------
// Reschedule safety: a refused replacement leaves the original occurrence intact.
// ---------------------------------------------------------------------------
$beforeVersions = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d", $l11));
$refused = null;
try {
    // The target is the block lesson's occupied slot.
    $block = dzn_enrolment_slot(21, '10:00:00');
    $commands->rescheduleClass($l11, (int) $s11['id'], $a1, $block['date'], '10:00', 'UTC', 'conflict');
} catch (Throwable $error) {
    $refused = $error->getMessage();
}
dzn_enrolment_assert($refused !== null, 'A conflicting replacement must be refused');
dzn_enrolment_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d", $l11)) === 'authorised', 'A refused replacement must leave the lesson authorised');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT applicable_slot FROM {$p}canonical_lesson_schedule_versions WHERE id=%d", (int) $s11['id'])) === 1, 'A refused replacement must leave the original version applicable');
dzn_enrolment_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d", $l11)) === $beforeVersions, 'A refused replacement must not create a replacement version');

// ---------------------------------------------------------------------------
// Worker health pending probes against seeded MariaDB lifecycle rows.
// ---------------------------------------------------------------------------
$wpdb->query("DELETE FROM {$p}post_intro_activation_jobs");
$wpdb->query("DELETE FROM {$p}direct_term_activation_jobs");
$seedActivation = static function (string $table, array $row) use ($wpdb, $p): void {
    $defaults = array(
        'uid' => dzn_enrolment_uid('worker-health-' . $table . '-' . $row['state'] . '-' . random_int(1, PHP_INT_MAX)),
        'attempt_count' => 0,
        'next_attempt_at' => null,
        'lease_token_digest' => null,
        'lease_expires_at' => null,
        'last_error_code' => null,
        'last_error_detail' => null,
        'completed_at' => null,
        'updated_at' => $row['created_at'],
    );
    if ($table === 'post_intro_activation_jobs') {
        $defaults['preparation_id'] = 900000 + random_int(1, 99999);
        $defaults['checkpoint'] = null;
        $defaults['entitlement_id'] = null;
    } else {
        $defaults['term_id'] = 900000 + random_int(1, 99999);
        $defaults['entitlement_id'] = 900000 + random_int(1, 99999);
    }
    $data = array_merge($defaults, $row);
    if ($wpdb->insert($p . $table, $data) === false) throw new RuntimeException('worker health seed failed for ' . $table . ': ' . $wpdb->last_error);
};
$oldestPost = gmdate('Y-m-d H:i:s', $nowTs - 7200);
$midPost = gmdate('Y-m-d H:i:s', $nowTs - 3600);
$recentPost = gmdate('Y-m-d H:i:s', $nowTs - 600);
$futureLease = gmdate('Y-m-d H:i:s', $nowTs + 3600);
foreach (array(
    array('state' => 'queued', 'created_at' => $oldestPost, 'lease_expires_at' => null),
    array('state' => 'retryable', 'created_at' => $midPost, 'lease_expires_at' => null),
    array('state' => 'running', 'created_at' => $recentPost, 'lease_expires_at' => $midPost),
    array('state' => 'running', 'created_at' => $recentPost, 'lease_expires_at' => $futureLease),
    array('state' => 'pending', 'created_at' => $oldestPost, 'lease_expires_at' => null),
    array('state' => 'scheduled', 'created_at' => $oldestPost, 'lease_expires_at' => null),
    array('state' => 'retry', 'created_at' => $oldestPost, 'lease_expires_at' => null),
    array('state' => 'completed', 'created_at' => $oldestPost, 'lease_expires_at' => null),
    array('state' => 'failed', 'created_at' => $oldestPost, 'lease_expires_at' => null),
) as $index => $row) {
    $seedActivation('post_intro_activation_jobs', $row + array('purchase_id' => 910000 + $index, 'offer_id' => 920000 + $index));
}
$oldestDirect = gmdate('Y-m-d H:i:s', $nowTs - 9000);
$midDirect = gmdate('Y-m-d H:i:s', $nowTs - 5000);
foreach (array(
    array('state' => 'retryable', 'created_at' => $oldestDirect, 'lease_expires_at' => null),
    array('state' => 'running', 'created_at' => $midDirect, 'lease_expires_at' => $midDirect),
    array('state' => 'running', 'created_at' => $midDirect, 'lease_expires_at' => $futureLease),
    array('state' => 'queued', 'created_at' => $midDirect, 'lease_expires_at' => null),
    array('state' => 'pending', 'created_at' => $oldestDirect, 'lease_expires_at' => null),
    array('state' => 'failed', 'created_at' => $oldestDirect, 'lease_expires_at' => null),
) as $index => $row) {
    $seedActivation('direct_term_activation_jobs', $row + array('purchase_id' => 930000 + $index, 'offer_id' => 940000 + $index));
}
$postProbe = WorkerHealthService::pendingPostIntroJobs();
$directProbe = WorkerHealthService::pendingDirectTermJobs();
dzn_enrolment_assert($postProbe === array(3, $oldestPost, false), 'Post-intro pending probe must count queued, retryable and expired running jobs from real MariaDB rows');
dzn_enrolment_assert($directProbe === array(3, $oldestDirect, false), 'Direct-term pending probe must count queued, retryable and expired running jobs from real MariaDB rows');
$postInventory = null;
foreach ((new WorkerHealthService())->inventory($nowTs) as $row) {
    if ($row['hook'] === PostIntroActivationWorker::HOOK) $postInventory = $row;
}
dzn_enrolment_assert($postInventory !== null && $postInventory['pending_count'] === 3 && $postInventory['oldest_pending_at'] === $oldestPost, 'Worker inventory must expose the seeded post-intro pending count and oldest timestamp');
$jobsCategory = (new \Delnavazan\Platform\Core\Application\Diagnostics\DiagnosticRegistry())->category('jobs');
$jobChecks = array_column($jobsCategory['checks'], null, 'id');
dzn_enrolment_assert(str_contains((string) ($jobChecks['jobs.post_intro']['detail'] ?? ''), '3 pending post-intro activation job(s)') && str_contains((string) ($jobChecks['jobs.post_intro']['detail'] ?? ''), $oldestPost), 'Post-intro diagnostic check must report the seeded lifecycle-based pending count and oldest timestamp');

// Mixed-state MariaDB fixture: the older retryable row sits behind 500 newer queued rows;
// per-state bounded probes still find it and label the truncated age as sample-only.
$wpdb->query("DELETE FROM {$p}post_intro_activation_jobs");
$olderHidden = gmdate('Y-m-d H:i:s', $nowTs - 20000);
$wpdb->query('START TRANSACTION');
try {
    for ($i = 0; $i < WorkerHealthService::PENDING_ROW_LIMIT + 1; $i++) {
        $seedActivation('post_intro_activation_jobs', array(
            'state' => 'queued',
            'created_at' => gmdate('Y-m-d H:i:s', $nowTs - 1000 + $i),
            'lease_expires_at' => null,
            'purchase_id' => 950000 + $i,
            'offer_id' => 960000 + $i,
        ));
    }
    $seedActivation('post_intro_activation_jobs', array(
        'state' => 'retryable',
        'created_at' => $olderHidden,
        'lease_expires_at' => null,
        'purchase_id' => 970000,
        'offer_id' => 980000,
    ));
    $wpdb->query('COMMIT');
} catch (Throwable $error) {
    $wpdb->query('ROLLBACK');
    throw $error;
}
$mixedProbe = WorkerHealthService::pendingPostIntroJobs();
dzn_enrolment_assert($mixedProbe === array(501, $olderHidden, true), 'Mixed-state MariaDB fixture must expose the older retryable row and mark the bounded sample truncated');
$mixedJobs = array_column((new \Delnavazan\Platform\Core\Application\Diagnostics\DiagnosticRegistry())->category('jobs')['checks'], null, 'id');
$mixedDetail = (string) ($mixedJobs['jobs.post_intro']['detail'] ?? '');
dzn_enrolment_assert(str_contains($mixedDetail, '501+ pending post-intro activation job(s)') && str_contains($mixedDetail, 'sample-only oldest ' . $olderHidden), 'jobs.post_intro must label a truncated age as sample-only and not claim it is the proven oldest');

// Allocation queue plan and work bound on a large same-state fixture.
$wpdb->query("DELETE FROM {$p}booking_allocation_notifications");
$sameNext = gmdate('Y-m-d H:i:s', $nowTs - 3600);
$expiredLease = gmdate('Y-m-d H:i:s', $nowTs - 60);
$wpdb->query('START TRANSACTION');
try {
    for ($i = 0; $i < 1500; $i++) {
        $ok = $wpdb->insert($p . 'booking_allocation_notifications', array(
            'offer_id' => 7000000 + $i,
            'state' => 'sending',
            'attempt_count' => 1,
            'next_attempt_at' => $sameNext,
            'lease_expires_at' => $expiredLease,
            'created_at' => gmdate('Y-m-d H:i:s', $nowTs - 10000 + $i),
            'updated_at' => gmdate('Y-m-d H:i:s', $nowTs - 10000 + $i),
        ));
        if ($ok === false) throw new RuntimeException('allocation queue seed failed: ' . $wpdb->last_error);
    }
    $wpdb->query('COMMIT');
} catch (Throwable $error) {
    $wpdb->query('ROLLBACK');
    throw $error;
}
$allocationPlan = $wpdb->get_row("EXPLAIN SELECT created_at, lease_expires_at FROM {$p}booking_allocation_notifications FORCE INDEX (dispatch) WHERE state='sending' ORDER BY next_attempt_at, lease_expires_at, id LIMIT 501");
dzn_enrolment_assert($allocationPlan !== null && (string) ($allocationPlan->key ?? '') === 'dispatch' && !str_contains(strtolower((string) ($allocationPlan->Extra ?? '')), 'filesort'), 'allocation notification probe query must use the dispatch index without filesort');
$handlerSum = static function () use ($wpdb): int {
    $sum = 0;
    foreach ((array) $wpdb->get_results("SHOW SESSION STATUS LIKE 'Handler_read%'") as $row) $sum += (int) ($row->Value ?? 0);
    return $sum;
};
$handlerBefore = $handlerSum();
$allocationProbe = WorkerHealthService::pendingAllocationNotifications();
$handlerAfter = $handlerSum();
$handlerDelta = $handlerAfter - $handlerBefore;
dzn_enrolment_assert($allocationProbe[0] === WorkerHealthService::PENDING_ROW_LIMIT && $allocationProbe[1] !== null && $allocationProbe[2] === true, 'Large same-state allocation fixture must return a bounded truncated sample');
dzn_enrolment_assert($handlerDelta <= 2500, 'allocation notification probe must examine bounded index rows, handler delta was ' . $handlerDelta);
$wpdb->query("DELETE FROM {$p}booking_allocation_notifications");

$cron = function_exists('_get_cron_array') ? _get_cron_array() : array();
$scheduledRecurring = array();
foreach ((array) $cron as $events) {
    foreach ((array) $events as $hook => $entries) {
        if (!is_string($hook) || !str_starts_with($hook, 'dzn_')) continue;
        foreach ((array) $entries as $entry) {
            if (!empty($entry['schedule'])) { $scheduledRecurring[] = $hook; break; }
        }
    }
}
$definedHooks = array_column(WorkerHealthService::definitions(), 'hook');
$missingScheduled = array_values(array_diff(array_unique($scheduledRecurring), $definedHooks));
dzn_enrolment_assert($missingScheduled === array(), 'Worker inventory must cover every recurring dzn hook actually scheduled by the plugin: ' . implode(', ', $missingScheduled));
dzn_enrolment_assert(in_array(PortalNotificationRecorder::RETENTION_HOOK, $definedHooks, true), 'Portal notification retention must be in the worker inventory');
dzn_enrolment_assert(count($definedHooks) >= 31, 'Worker inventory must cover every active recurring hook');

echo "Academy enrolment runtime passed\n";
