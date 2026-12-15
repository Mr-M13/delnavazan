<?php
/**
 * Synthetic Term #7 diagnostics fixture.
 *
 * The shape reproduces the Phase-1 acceptance incident without inventing a cause:
 *
 *  - four canonical lesson records exist in one Term, but only sequence 1 has an applicable
 *    canonical schedule version;
 *  - `lessons.current_schedule_version_id` is unset on every canonical lesson. That is the
 *    required canonical shape, not a missing schedule, and the fixture lets the report say so;
 *  - the canonical schedule version for sequence 1 exists even though the legacy pointer is
 *    unset;
 *  - the activation attempt requested session 2 but selected canonical sequence 4;
 *  - protected capacity interval 2 is anchored on the recurring date of session 4;
 *  - a recorded claim says all 12 recurring dates matched, while current state has 1 applied
 *    schedule version;
 *  - the failed attempt, the retry blocker and the verified cleanup each have their own evidence.
 *    No recovery evidence is recorded, so recovery must not be inferred from cleanup.
 *
 * The fixture is data only. It is never executed against production and it writes nothing.
 * `prior_term` exists so TermApplicabilityAssessment can validate a sequence-2 Term against a
 * closed sequence-1 predecessor in the runtime harness.
 */
$uid = static function (string $seed): string {
    $clean = strtoupper((string) preg_replace('/[^0-9A-HJKMNP-TV-Z]/', '', $seed));
    return substr(str_pad($clean, 26, '0'), 0, 26);
};
$digest = static fn(string $seed): string => hash('sha256', 'term-7-fixture:' . $seed);
$utc = static fn(string $value): string => $value;

$termEvents = array(
    array(
        'id' => 1, 'uid' => $uid('TRM7EV1'), 'term_id' => 7, 'event_sequence' => 1,
        'from_state' => null, 'to_state' => 'authorised', 'reason_code' => 'canonical_term_created',
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => $digest('term-7-created'),
        'occurred_at' => '2026-10-20 09:00:00', 'recorded_at' => '2026-10-20 09:00:00', 'recorded_by' => 1,
        'created_at' => '2026-10-20 09:00:00', 'created_by' => 1,
    ),
    array(
        'id' => 2, 'uid' => $uid('TRM7EV2'), 'term_id' => 7, 'event_sequence' => 2,
        'from_state' => 'authorised', 'to_state' => 'current', 'reason_code' => 'canonical_term_activated',
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => $digest('term-7-activated'),
        'occurred_at' => '2026-10-21 09:00:00', 'recorded_at' => '2026-10-21 09:00:00', 'recorded_by' => 1,
        'created_at' => '2026-10-21 09:00:00', 'created_by' => 1,
    ),
);
$priorTermEvents = array(
    array(
        'id' => 10, 'uid' => $uid('TRM6EV1'), 'term_id' => 6, 'event_sequence' => 1,
        'from_state' => null, 'to_state' => 'authorised', 'reason_code' => 'canonical_term_created',
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => $digest('term-6-created'),
        'occurred_at' => '2026-06-01 09:00:00', 'recorded_at' => '2026-06-01 09:00:00', 'recorded_by' => 1,
        'created_at' => '2026-06-01 09:00:00', 'created_by' => 1,
    ),
    array(
        'id' => 11, 'uid' => $uid('TRM6EV2'), 'term_id' => 6, 'event_sequence' => 2,
        'from_state' => 'authorised', 'to_state' => 'current', 'reason_code' => 'canonical_term_activated',
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => $digest('term-6-activated'),
        'occurred_at' => '2026-06-02 09:00:00', 'recorded_at' => '2026-06-02 09:00:00', 'recorded_by' => 1,
        'created_at' => '2026-06-02 09:00:00', 'created_by' => 1,
    ),
    array(
        'id' => 12, 'uid' => $uid('TRM6EV3'), 'term_id' => 6, 'event_sequence' => 3,
        'from_state' => 'current', 'to_state' => 'closed', 'reason_code' => 'canonical_term_closed',
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => $digest('term-6-closed'),
        'occurred_at' => '2026-10-19 09:00:00', 'recorded_at' => '2026-10-19 09:00:00', 'recorded_by' => 1,
        'created_at' => '2026-10-19 09:00:00', 'created_by' => 1,
    ),
);

$lessons = array();
$lessonEvents = array();
$scheduleVersions = array();
$scheduleEvents = array();
$weekly = array('2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24', '2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29', '2027-01-05', '2027-01-12', '2027-01-19');
foreach (array(1, 2, 3, 4) as $sequence) {
    $lessonId = 700 + $sequence;
    $lessons[] = array(
        'id' => $lessonId, 'uid' => $uid('LES' . $lessonId), 'reference_code' => 'DZN-LSN-' . $lessonId,
        'student_id' => 71, 'teacher_id' => 72, 'course_id' => 73, 'enrolment_id' => 70, 'term_id' => 7,
        'lesson_type' => 'standard', 'status' => 'canonical', 'sequence_number' => null,
        'current_schedule_version_id' => null, 'replacement_for_lesson_id' => null,
        'created_at' => '2026-10-21 09:00:00', 'updated_at' => '2026-10-21 09:00:00',
        'created_by' => 1, 'updated_by' => 1, 'cancelled_at' => null, 'completed_at' => null,
        'archived_at' => null, 'archived_by' => null,
        'record_model' => 'canonical_term_lesson_v1', 'lifecycle_state' => 'authorised',
        'canonical_sequence' => $sequence, 'teacher_assignment_id' => 74,
        'canonical_replacement_origin_lesson_id' => null,
    );
    $lessonEvents[] = array(
        'id' => 7000 + $sequence, 'uid' => $uid('LIF' . $lessonId), 'lesson_id' => $lessonId,
        'event_sequence' => 1, 'from_state' => null, 'to_state' => 'authorised',
        'reason_code' => 'canonical_standard_issued', 'evidence_channel' => 'staff_record',
        'evidence_reference_digest' => $digest('lesson-' . $lessonId . '-authorised'),
        'occurred_at' => '2026-10-21 09:00:00', 'recorded_at' => '2026-10-21 09:00:00', 'recorded_by' => 1,
        'created_at' => '2026-10-21 09:00:00', 'created_by' => 1,
    );
}

// Only canonical sequence 1 has an applicable schedule version. The legacy pointer stays unset,
// which is exactly what a canonical lesson requires.
$firstLessonId = 701;
$scheduleVersions[] = array(
    'id' => 7101, 'uid' => $uid('SCH7101'), 'lesson_id' => $firstLessonId, 'version_number' => 1,
    'applicable_slot' => 1, 'enrolment_id' => 70, 'term_id' => 7, 'teacher_assignment_id' => 74, 'teacher_id' => 72,
    'starts_at_utc' => '2026-11-03 10:00:00', 'ends_at_utc' => '2026-11-03 10:45:00',
    'duration_minutes' => 45, 'buffer_minutes' => 15, 'duration_source' => 'course_default',
    'occupied_ends_at_utc' => '2026-11-03 11:00:00', 'schedule_timezone' => 'UTC',
    'local_wall_date' => '2026-11-03', 'local_wall_time' => '10:00:00', 'availability_basis' => 'within_availability',
    'override_reason_code' => null, 'override_evidence_channel' => null,
    'override_evidence_reference_digest' => null, 'override_evidence_at' => null,
    'reason_code' => 'confirmed_booking_recurrence', 'evidence_channel' => 'authenticated_platform',
    'evidence_reference_digest' => $digest('schedule-7101'), 'evidence_at' => '2026-10-21 09:00:00',
    'superseded_at' => null, 'superseded_by_version_id' => null,
    'created_at' => '2026-10-21 09:00:00', 'created_by' => 1,
);
$scheduleEvents[] = array(
    'id' => 8101, 'uid' => $uid('SEV7101'), 'lesson_id' => $firstLessonId, 'event_sequence' => 1,
    'event_type' => 'scheduled', 'from_schedule_version_id' => null, 'to_schedule_version_id' => 7101,
    'reason_code' => 'confirmed_booking_recurrence', 'evidence_channel' => 'authenticated_platform',
    'evidence_reference_digest' => $digest('schedule-7101'),
    'recorded_at' => '2026-10-21 09:00:00', 'recorded_by' => 1,
    'created_at' => '2026-10-21 09:00:00', 'created_by' => 1,
);

$intervals = array();
foreach (array(1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12) as $session) {
    // Interval 2 is deliberately anchored on the session-4 recurring date. Every other interval
    // is on its own weekly date. This is the "wrong protected interval" the report must prove.
    $date = $session === 2 ? $weekly[3] : $weekly[$session - 1];
    $intervals[] = array(
        'id' => 80 + $session, 'uid' => $uid('CAP' . (80 + $session)), 'claim_id' => 80,
        'teacher_id' => 72, 'interval_sequence' => $session, 'expected_session' => $session,
        'starts_at_utc' => $date . ' 10:00:00', 'ends_at_utc' => $date . ' 10:45:00',
        'occupied_ends_at_utc' => $date . ' 11:00:00', 'duration_minutes' => 45, 'buffer_minutes' => 15,
        'schedule_timezone' => 'UTC', 'local_wall_date' => $date, 'local_wall_time' => '10:00:00',
        'state' => 'protected', 'satisfied_lesson_id' => null, 'satisfied_schedule_version_id' => null,
        'satisfied_at' => null, 'released_at' => null, 'interval_version' => 1,
        'created_at' => '2026-10-21 09:00:00', 'created_by' => 1,
        'updated_at' => '2026-10-21 09:00:00', 'updated_by' => 1,
    );
}

$auditEvents = array(
    array(
        'id' => 9001, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event' => 'term_activation_requested',
        'event_label' => 'Term activation requested', 'actor_type' => 'administrator', 'actor_id' => 1,
        'actor' => 'Administrator', 'reason' => '', 'occurred_at' => '2026-10-21 08:55:00', 'attempt_state' => 'attempted',
        'detail' => array('attempt' => 1, 'requested_session' => 2, 'selected_lesson_id' => 704, 'selected_canonical_sequence' => 4),
    ),
    array(
        'id' => 9002, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event' => 'term_activation_failed',
        'event_label' => 'Term activation failed', 'actor_type' => 'administrator', 'actor_id' => 1,
        'actor' => 'Administrator', 'reason' => 'activation_session_mismatch', 'occurred_at' => '2026-10-21 09:05:00', 'attempt_state' => 'failed',
        'detail' => array('attempt' => 1, 'reason_code' => 'activation_session_mismatch', 'requested_session' => 2, 'selected_lesson_id' => 704, 'selected_canonical_sequence' => 4),
    ),
    array(
        'id' => 9003, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event' => 'term_recurring_dates_claimed',
        'event_label' => 'Term recurring dates claimed', 'actor_type' => 'administrator', 'actor_id' => 1,
        'actor' => 'Administrator', 'reason' => '', 'occurred_at' => '2026-10-21 08:58:00', 'attempt_state' => 'verified',
        'detail' => array('claim' => 'all_12_recurring_dates_matched', 'matched' => 12, 'expected' => 12),
    ),
    array(
        'id' => 9004, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event' => 'term_activation_retry_blocked',
        'event_label' => 'Term activation retry blocked', 'actor_type' => 'administrator', 'actor_id' => 1,
        'actor' => 'Administrator', 'reason' => 'protected_interval_session_mismatch', 'occurred_at' => '2026-10-22 09:00:00', 'attempt_state' => 'blocked',
        'detail' => array('attempt' => 2, 'blocker_code' => 'protected_interval_session_mismatch', 'expected_session' => 2, 'interval_id' => 82),
    ),
    array(
        'id' => 9005, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event' => 'term_cleanup_verified',
        'event_label' => 'Term cleanup verified', 'actor_type' => 'administrator', 'actor_id' => 1,
        'actor' => 'Administrator', 'reason' => '', 'occurred_at' => '2026-10-23 09:00:00', 'attempt_state' => 'cleanup',
        'detail' => array('verified' => 1, 'cleanup' => 'retired_wrong_protected_interval_copy'),
    ),
);

return array(
    'name' => 'Synthetic Term #7 — four lessons, one scheduled class, wrong protected interval',
    'term' => array(
        'id' => 7, 'uid' => $uid('TERM7'), 'reference_code' => 'DZN-TRM-7', 'enrolment_id' => 70,
        'sequence_number' => 2, 'status' => 'canonical', 'lesson_allocation' => 12, 'replacement_allowance' => 2,
        'starts_at' => null, 'ends_at' => null, 'activated_at' => null, 'completed_at' => null,
        'payment_state' => 'not_applicable', 'created_at' => '2026-10-20 09:00:00', 'updated_at' => '2026-10-21 09:00:00',
        'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null,
        'record_model' => 'canonical_enrolment_term_v1', 'lifecycle_state' => 'current', 'applicable_slot' => 1,
    ),
    'prior_term' => array(
        'id' => 6, 'uid' => $uid('TERM6'), 'reference_code' => 'DZN-TRM-6', 'enrolment_id' => 70,
        'sequence_number' => 1, 'status' => 'canonical', 'lesson_allocation' => 12, 'replacement_allowance' => 2,
        'starts_at' => null, 'ends_at' => null, 'activated_at' => null, 'completed_at' => null,
        'payment_state' => 'not_applicable', 'created_at' => '2026-06-01 09:00:00', 'updated_at' => '2026-10-19 09:00:00',
        'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null,
        'record_model' => 'canonical_enrolment_term_v1', 'lifecycle_state' => 'closed', 'applicable_slot' => null,
    ),
    'enrolment' => array(
        'id' => 70, 'uid' => $uid('ENR70'), 'reference_code' => 'DZN-ENR-70', 'student_id' => 71, 'teacher_id' => 72,
        'course_id' => 73, 'status' => 'canonical', 'started_at' => '2026-05-01 09:00:00', 'ended_at' => null,
        'preferred_weekday' => null, 'preferred_local_time' => null, 'schedule_timezone' => 'UTC',
        'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-10-21 09:00:00',
        'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null,
        'record_model' => 'canonical_student_course_v1', 'lifecycle_state' => 'current', 'applicable_slot' => 1,
        'accepted_service_arrangement_id' => 700,
    ),
    'student' => array(
        'id' => 71, 'uid' => $uid('PUP71'), 'reference_code' => 'DZN-STU-71', 'status' => 'active',
        'first_name' => 'Synthetic', 'last_name' => 'Student', 'display_name' => 'Synthetic Student',
        'email' => 'synthetic.student@dzn.invalid', 'phone' => null, 'whatsapp_phone' => null,
        'country_code' => 'AU', 'city' => 'Brisbane', 'timezone' => 'Australia/Brisbane',
        'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00',
    ),
    'teacher' => array(
        'id' => 72, 'uid' => $uid('TCH72'), 'reference_code' => null, 'status' => 'active',
        'persian_name' => null, 'english_name' => 'Synthetic Teacher', 'display_name' => 'Synthetic Teacher',
        'email' => 'synthetic.teacher@dzn.invalid', 'timezone' => 'UTC',
        'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00',
    ),
    'course' => array(
        'id' => 73, 'uid' => $uid('CRS73'), 'reference_code' => 'DZN-CRS-73', 'instrument_id' => 75,
        'name_fa' => 'دوره آزمایشی', 'name_en' => 'Synthetic Instrument Course', 'course_type' => 'standard',
        'status' => 'active', 'default_duration_minutes' => 45, 'default_buffer_minutes' => 15,
        'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00',
    ),
    'instrument' => array(
        'id' => 75, 'uid' => $uid('INS75'), 'reference_code' => 'DZN-INS-75', 'slug' => 'synthetic-instrument-75',
        'name_fa' => 'ساز آزمایشی', 'name_en' => 'Synthetic Instrument', 'status' => 'active',
        'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00',
    ),
    'assignment' => array(
        'id' => 74, 'uid' => $uid('ASN74'), 'reference_code' => null, 'enrolment_id' => 70, 'teacher_id' => 72,
        'assignment_sequence' => 1, 'state' => 'assigned', 'applicable_slot' => 1,
        'predecessor_assignment_id' => null, 'assignment_origin' => 'fixture',
        'source_accepted_service_arrangement_id' => null, 'assigned_at' => '2026-05-01 09:00:00', 'assigned_by' => 1,
        'terminated_at' => null, 'terminated_by' => null, 'created_at' => '2026-05-01 09:00:00', 'created_by' => 1,
    ),
    'lessons' => $lessons,
    'lesson_lifecycle_events' => $lessonEvents,
    'schedule_versions' => $scheduleVersions,
    'schedule_events' => $scheduleEvents,
    'term_events' => $termEvents,
    'prior_term_events' => $priorTermEvents,
    'capacity_claim' => array(
        'id' => 80, 'uid' => $uid('CLAIM80'), 'reference_code' => null, 'entitlement_id' => 900, 'purchase_id' => 901,
        'term_id' => 7, 'student_id' => 71, 'teacher_id' => 72, 'course_id' => 73,
        'source_kind' => 'fixture', 'pattern_id' => null, 'predecessor_reservation_id' => null,
        'committed_sessions' => 12, 'interval_count' => 12, 'state' => 'active', 'release_reason_code' => null,
        'established_at' => '2026-10-21 09:00:00', 'released_at' => null, 'claim_version' => 1,
        'rule_version' => 'fixture_v1', 'evidence_channel' => 'staff_record',
        'evidence_reference_digest' => $digest('claim-80'), 'evidence_at' => '2026-10-21 09:00:00',
        'created_at' => '2026-10-21 09:00:00', 'created_by' => 1, 'updated_at' => '2026-10-21 09:00:00', 'updated_by' => 1,
    ),
    'capacity_intervals' => $intervals,
    'funding' => array(
        'term_id' => 7, 'commercially_funded' => true, 'committed_sessions' => 12, 'effective_sessions' => 12,
        'settled_sessions' => 0, 'allowance' => 12, 'plan_kind' => 'full', 'offer_id' => 900,
        'entitlement_id' => 900, 'obligations' => array(),
    ),
    'audit_events' => $auditEvents,
    'expected' => array(
        'lesson_records' => 4,
        'scheduled_classes' => 1,
        'allocation' => 12,
        'requested_session' => 2,
        'selected_canonical_sequence' => 4,
        'wrong_interval_session' => 2,
        'wrong_interval_occupies_session' => 4,
        'claimed_recurring_dates' => 12,
        'actual_recurring_dates' => 1,
        'cleanup_verified' => true,
        'recovery_verified' => false,
    ),
);
