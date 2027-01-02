<?php
/**
 * Disposable MariaDB/WordPress regression for the Academy snapshot SQL.
 *
 * Run inside the offline runtime:
 *   DZN_ACADEMY_SNAPSHOT_RUNTIME=authority wp eval-file platform/tests/academy-snapshot-runtime.php
 *
 * Synthetic local data only. The test inserts the schema rows the snapshot reads,
 * calls the real AcademySnapshotReadService against MariaDB, and verifies the
 * displayed counts and the two replay paths.
 */
if (getenv('DZN_ACADEMY_SNAPSHOT_RUNTIME') !== 'authority'
    || !defined('WP_CLI') || !WP_CLI
    || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Academy snapshot runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\AcademyClock;
use Delnavazan\Platform\Core\Application\AcademyQuickActionService;
use Delnavazan\Platform\Core\Application\AcademySnapshotReadService;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;
use Delnavazan\Platform\Core\Application\CanonicalStandardClassCreationService;
use Delnavazan\Platform\Core\Application\ProviderEvidenceSystemActor;
use Delnavazan\Platform\Core\Application\ProviderReferenceVault;
use Delnavazan\Platform\Core\Infrastructure\Migration\Migrator;
use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomRule;
use Delnavazan\Platform\Integrations\GoogleWorkspace\MeetIntroAttendanceService;
use Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
wp_set_current_user(1);
update_option('dzn_booking_availability_policy', array('academy_timezone' => 'Australia/Brisbane'));
AcademyClock::reset();

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$nowUtc = $now->format('Y-m-d H:i:s');
$brisbane = new DateTimeZone('Australia/Brisbane');
$utc = new DateTimeZone('UTC');
$todayLocal = $now->setTimezone($brisbane)->setTime(0, 0, 0);

function dzn_snapshot_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

function dzn_snapshot_uid(string $seed): string {
    return substr(hash('sha256', $seed . ':' . random_int(1, PHP_INT_MAX)), 0, 26);
}

function dzn_snapshot_hash(string $seed): string {
    return hash('sha256', $seed . ':' . random_int(1, PHP_INT_MAX));
}

function dzn_snapshot_insert(string $table, array $data): int {
    global $wpdb;
    $ok = $wpdb->insert($wpdb->prefix . 'dzn_' . $table, $data);
    if ($ok === false) throw new RuntimeException('Fixture insert failed for ' . $table . ': ' . $wpdb->last_error);
    return (int) $wpdb->insert_id;
}

function dzn_snapshot_organizer_binding(): string {
    static $binding = null;
    if (is_string($binding)) return $binding;
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $now = gmdate('Y-m-d H:i:s');
    $identity = hash('sha256', 'academy-snapshot-organizer');
    $connection = $wpdb->get_row("SELECT * FROM {$p}meet_workspace_connections WHERE active_slot=1 ORDER BY id DESC LIMIT 1");
    if (!$connection) {
        $uid = dzn_snapshot_uid('organizer');
        $inserted = $wpdb->insert($p . 'meet_workspace_connections', array(
            'uid' => $uid, 'organizer_email' => 'owner@example.test',
            'connection_state' => 'connected', 'connection_version' => 1, 'active_slot' => 1,
            'scope_snapshot' => GoogleWorkspaceClassroomRule::scopeSnapshot(),
            'consent_version' => GoogleWorkspaceClassroomRule::CONSENT_VERSION,
            'identity_digest' => $identity, 'identity_state' => 'verified', 'failure_reason_code' => null,
            'authorized_at' => '2020-01-01 00:00:00', 'connected_at' => '2020-01-01 00:00:00', 'last_checked_at' => $now,
            'disconnected_at' => null, 'revoked_at' => null,
            'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
        ));
        if ($inserted === false) throw new RuntimeException('Snapshot organizer connection fixture failed: ' . $wpdb->last_error);
    } else {
        $uid = (string) $connection->uid;
        $updated = $wpdb->update($p . 'meet_workspace_connections', array(
            'connection_state' => 'connected', 'identity_digest' => $identity, 'identity_state' => 'verified',
            'connected_at' => '2020-01-01 00:00:00', 'disconnected_at' => null, 'revoked_at' => null,
            'updated_at' => $now, 'updated_by' => 1,
        ), array('id' => (int) $connection->id));
        if ($updated === false) throw new RuntimeException('Snapshot organizer connection alignment failed: ' . $wpdb->last_error);
    }
    $binding = MeetOrganizerAuthority::bindingReference($uid, $identity);
    $organizerAccountDigest = \Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency::evidence('users/snapshot-organizer');
    $hasLiaison = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND provider_account_digest=%s AND participant_role='liaison'",
        $organizerAccountDigest
    ));
    if ($hasLiaison === 0) {
        $insertedLiaison = $wpdb->insert($p . 'canonical_attendance_participant_mappings', array(
            'uid' => dzn_snapshot_uid('organizer-liaison'), 'provider_code' => 'google_meet',
            'provider_account_digest' => $organizerAccountDigest, 'participant_role' => 'liaison', 'participant_id' => 0,
            'state' => 'verified',
            'provenance_digest' => hash('sha256', 'academy-snapshot-organizer-liaison'),
            'evidence_reference_digest' => \Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency::evidence($binding),
            'verified_at' => $now, 'revoked_at' => null, 'mapping_version' => 1,
            'recorded_at' => $now, 'recorded_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
        ));
        if ($insertedLiaison === false) throw new RuntimeException('Snapshot organizer liaison fixture failed: ' . $wpdb->last_error);
    }
    return $binding;
}

/** @return array{start:string,end:string,occupied_end:string,local_date:string,local_time:string} */
function dzn_snapshot_slot(DateTimeImmutable $day, string $localTime, int $duration = 45, int $buffer = 15): array {
    $zone = new DateTimeZone('Australia/Brisbane');
    $utc = new DateTimeZone('UTC');
    $local = new DateTimeImmutable($day->format('Y-m-d') . ' ' . $localTime, $zone);
    $end = $local->modify('+' . $duration . ' minutes');
    $occupied = $end->modify('+' . $buffer . ' minutes');
    return array(
        'start' => $local->setTimezone($utc)->format('Y-m-d H:i:s'),
        'end' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
        'occupied_end' => $occupied->setTimezone($utc)->format('Y-m-d H:i:s'),
        'local_date' => $local->format('Y-m-d'),
        'local_time' => $local->format('H:i:s'),
    );
}

function dzn_snapshot_request(string $lifecycle = 'closed', string $resolution = 'teacher_confirmed', int $studentId = 1): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('booking_requests', array(
        'uid' => dzn_snapshot_uid('request'),
        'reference_code' => null,
        'student_id' => $studentId,
        'requested_instrument_id' => 1,
        'selected_intro_course_id' => 1,
        'lifecycle_status' => $lifecycle,
        'resolution_state' => $resolution,
        'retention_due_at' => gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + 60 * 86400),
        'version' => 1,
        'created_at' => $now,
        'updated_at' => $now,
        'created_by' => 1,
        'updated_by' => 1,
    ));
}

function dzn_snapshot_confirmation(int $requestId, array $slot, int $deliveryId, string $state = 'confirmed'): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('booking_request_confirmations', array(
        'uid' => dzn_snapshot_uid('confirmation'),
        'delivery_id' => $deliveryId,
        'booking_request_id' => $requestId,
        'requested_time_id' => 1,
        'teacher_id' => 1,
        'connection_id' => 0,
        'state' => $state,
        'version' => 2,
        'starts_at_utc' => $slot['start'],
        'ends_at_utc' => $slot['end'],
        'schedule_timezone' => 'Australia/Brisbane',
        'local_wall_date' => $slot['local_date'],
        'local_wall_time' => $slot['local_time'],
        'provider_code' => 'google_calendar',
        'provider_event_digest' => null,
        'failure_reason_code' => null,
        'attempt_count' => 0,
        'next_attempt_at' => null,
        'confirmed_at' => $now,
        'created_at' => $now,
        'created_by' => 1,
        'updated_at' => $now,
        'updated_by' => 1,
    ));
}

function dzn_snapshot_delivery(int $requestId, int $deliveryId, int $requestedTimeId): void {
    $now = gmdate('Y-m-d H:i:s');
    dzn_snapshot_insert('booking_request_teacher_deliveries', array(
        'id' => $deliveryId,
        'uid' => dzn_snapshot_uid('delivery'),
        'booking_request_id' => $requestId,
        'requested_time_id' => $requestedTimeId,
        'teacher_id' => 1,
        'state' => 'confirmed',
        'match_strength' => 'exact',
        'created_at' => $now,
        'updated_at' => $now,
        'responded_at' => $now,
    ));
}

function dzn_snapshot_outcome(int $requestId, int $confirmationId, string $outcome, string $source, string $occurredAt): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('booking_request_intro_outcomes', array(
        'uid' => dzn_snapshot_uid('outcome'),
        'booking_request_id' => $requestId,
        'confirmation_id' => $confirmationId,
        'teacher_id' => 1,
        'student_id' => 1,
        'outcome' => $outcome,
        'note' => null,
        'occurred_at' => $occurredAt,
        'source' => $source,
        'recorded_by' => 1,
        'recorded_at' => $now,
        'created_at' => $now,
    ));
}

function dzn_snapshot_prep(int $requestId, int $outcomeId, string $state, ?int $enrolmentId = null, ?int $continuationCaseId = null): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('post_intro_preparations', array(
        'uid' => dzn_snapshot_uid('prep'),
        'booking_request_id' => $requestId,
        'outcome_id' => $outcomeId,
        'student_id' => 1,
        'teacher_id' => 1,
        'enrolment_id' => $enrolmentId,
        'continuation_case_id' => $continuationCaseId,
        'state' => $state,
        'created_at' => $now,
        'updated_at' => $now,
    ));
}

/**
 * Durable Google Meet evidence for one booking occurrence: an active classroom whose
 * schedule matches the confirmation, a conference record, and the requested participant
 * roles over one or more presence segments. The record may represent a different interval
 * than the classroom. A separate call can add another conference to the same classroom.
 *
 * @param array{start:string,end:string} $slot current confirmation/classroom occurrence
 * @param array{start:string,end:string}|null $recordSlot conference record interval
 * @param list<array{start:string,end:string}>|null $segments participant intervals
 * @param list<string> $roles participant roles to insert
 * @param int|null $classroomId reuse an existing booking classroom
 */
function dzn_snapshot_meet_attendance(int $confirmationId, array $slot, ?array $recordSlot = null, ?array $segments = null, array $roles = array('teacher', 'student'), ?int $classroomId = null, ?int $confirmationVersion = null, bool $reconcile = false): int {
    $now = gmdate('Y-m-d H:i:s');
    global $wpdb;
    $recordSlot ??= $slot;
    $segments ??= array(array('start' => $recordSlot['start'], 'end' => $recordSlot['end']));
    $spaceName = null;
    if ($classroomId === null) {
        $spaceName = 'spaces/snapshot-' . dzn_snapshot_uid('space');
        $classroom = dzn_snapshot_insert('meet_classrooms', array(
            'uid' => dzn_snapshot_uid('classroom'),
            'lesson_id' => null,
            'schedule_version_id' => null,
            'booking_confirmation_id' => $confirmationId,
            'classroom_kind' => 'booking_confirmation',
            'teacher_id' => 1,
            'student_id' => 1,
            'teacher_email_digest' => dzn_snapshot_hash('teacher-email'),
            'student_email_digest' => dzn_snapshot_hash('student-email'),
            'organizer_email' => 'owner@example.test',
            'calendar_id' => 'owner@example.test',
            'event_id_digest' => null,
            'space_name' => $spaceName,
            'meet_uri_digest' => null,
            'conference_record_name' => null,
            'classroom_state' => 'ready',
            'active_slot' => 1,
            'recording_state' => 'disabled',
            'cohost_state' => 'verified',
            'starts_at_utc' => $slot['start'],
            'ends_at_utc' => $slot['end'],
            'schedule_timezone' => 'Australia/Brisbane',
            'version' => 1,
            'created_at' => $now,
            'created_by' => 1,
            'updated_at' => $now,
            'updated_by' => 1,
        ));
        $sealed = (new ProviderReferenceVault())->seal('meet_classroom', $classroom, array(
            'space_name' => $spaceName, 'space_origin' => 'app',
            'space_organizer' => 'owner@example.test',
            'space_organizer_binding' => dzn_snapshot_organizer_binding(),
        ));
        dzn_snapshot_insert('meet_classroom_references', array_merge($sealed, array(
            'uid' => dzn_snapshot_uid('meet-reference'), 'classroom_id' => $classroom,
            'state' => 'active', 'active_slot' => 1, 'created_at' => $now, 'created_by' => 1,
            'retired_at' => null, 'retired_by' => null,
        )));
    } else {
        $classroom = $classroomId;
        $spaceName = (string) $wpdb->get_var($wpdb->prepare("SELECT space_name FROM {$wpdb->prefix}dzn_meet_classrooms WHERE id=%d", $classroom));
    }
    if ($reconcile) {
        $classroomObject = (object) array(
            'id' => $classroom,
            'version' => 1,
            'booking_confirmation_id' => $confirmationId,
            'starts_at_utc' => $slot['start'],
            'ends_at_utc' => $slot['end'],
            'recording_state' => 'disabled',
        );
        $earned = (new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingService(new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository()))->upsertConferenceRecord($classroomObject, array(
            'name' => 'conferenceRecords/' . dzn_snapshot_uid('record'),
            'space' => $spaceName,
            'startTime' => gmdate('Y-m-d\TH:i:s\Z', strtotime($recordSlot['start'] . ' UTC')),
            'endTime' => gmdate('Y-m-d\TH:i:s\Z', strtotime($recordSlot['end'] . ' UTC')),
        ));
        if (!is_object($earned)) throw new \RuntimeException('snapshot reconcile did not publish a conference');
        $record = (int) ($earned->id ?? 0);
    } else {
        $record = dzn_snapshot_insert('meet_conference_records', array(
            'uid' => dzn_snapshot_uid('conference'),
            'classroom_id' => $classroom,
            'conference_record_name' => 'conferenceRecords/' . dzn_snapshot_uid('record'),
            'space_name' => $spaceName,
            'start_time' => $recordSlot['start'],
            'end_time' => $recordSlot['end'],
            'recording_expected' => 0,
            'confirmation_version' => $confirmationVersion,
            'discovered_at' => $now,
            'created_at' => $now,
        ));
    }
    foreach ($roles as $role) {
        $digest = dzn_snapshot_hash('participant-' . $role);
        foreach ($segments as $segment) {
            dzn_snapshot_insert('meet_participant_sessions', array(
                'uid' => dzn_snapshot_uid('participant-session'),
                'classroom_id' => $classroom,
                'conference_record_id' => $record,
                'participant_name' => ucfirst($role),
                'participant_type' => 'signedin',
                'participant_account_digest' => $digest,
                'participant_session_name' => 'sessions/' . dzn_snapshot_uid('participant'),
                'join_at_utc' => $segment['start'],
                'leave_at_utc' => $segment['end'],
                'observed_at' => $now,
                'mapped_role' => $role,
                'mapped_participant_id' => 1,
                'mapping_state' => 'verified_booking',
                'created_at' => $now,
            ));
        }
    }
    return $classroom;
}

/** Rewrite the booking into the exact closure shape the cancellation authority writes. */
function dzn_snapshot_cancellation(int $requestId, int $confirmationId, int $deliveryId, string $resolution = 'cancelled'): void {
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $now = gmdate('Y-m-d H:i:s');
    $wpdb->update($p . 'booking_request_confirmations', array(
        'state' => 'cancelled',
        'version' => 4,
        'updated_at' => $now,
        'updated_by' => 1,
    ), array('id' => $confirmationId));
    $wpdb->update($p . 'booking_requests', array(
        'lifecycle_status' => 'closed',
        'resolution_state' => $resolution,
        'version' => 2,
        'updated_at' => $now,
        'updated_by' => 1,
    ), array('id' => $requestId));
    dzn_snapshot_insert('booking_request_cancellations', array(
        'uid' => dzn_snapshot_uid('cancellation'),
        'confirmation_id' => $confirmationId,
        'booking_request_id' => $requestId,
        'delivery_id' => $deliveryId,
        'teacher_id' => 1,
        'student_id' => 1,
        'reason_code' => $resolution === 'student_no_show' ? 'student_no_show' : 'student_request',
        'evidence_reference_digest' => dzn_snapshot_hash('cancellation-evidence'),
        'previous_confirmation_state' => 'confirmed',
        'previous_delivery_state' => 'confirmed',
        'previous_request_lifecycle' => 'closed',
        'previous_request_resolution' => 'teacher_confirmed',
        'cancelled_at' => $now,
        'cancelled_by' => 1,
        'command_key_digest' => dzn_snapshot_hash('cancellation-command'),
        'created_at' => $now,
    ));
}

function dzn_snapshot_identity_root(int $studentId, int $courseId): int {
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$p}enrolment_identity_roots WHERE student_id=%d AND course_id=%d",
        $studentId,
        $courseId
    ));
    if ($existing) return (int) $existing;
    return dzn_snapshot_insert('enrolment_identity_roots', array(
        'student_id' => $studentId,
        'course_id' => $courseId,
        'created_at' => gmdate('Y-m-d H:i:s'),
        'created_by' => 1,
    ));
}

function dzn_snapshot_accepted_arrangement(int $bookingRequestId, int $studentId, int $courseId, int $seed): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('accepted_service_arrangements', array(
        'uid' => dzn_snapshot_uid('arrangement'),
        'reference_code' => null,
        'booking_request_id' => $bookingRequestId,
        'coordination_case_id' => $seed * 100 + 7,
        'proposal_family_id' => $seed * 100 + 1,
        'proposal_option_id' => $seed * 100 + 2,
        'proposal_version_id' => $seed * 100 + 3,
        'provisional_acceptance_event_id' => $seed * 100 + 4,
        'student_id' => $studentId,
        'teacher_id' => 1,
        'family_uid' => dzn_snapshot_uid('family'),
        'option_uid' => dzn_snapshot_uid('option'),
        'version_uid' => dzn_snapshot_uid('version'),
        'version_number' => 1,
        'version_fingerprint' => dzn_snapshot_hash('version-fingerprint'),
        'prospective_subject_ref' => 'fixture:' . $seed,
        'course_id' => $courseId,
        'unresolved_course_spec' => null,
        'delivery_mode' => 'online',
        'location_scope' => 'online',
        'frequency_per_week' => 1,
        'expected_duration_minutes' => 45,
        'schedule_constraints' => '',
        'commencement_window_start' => $now,
        'commencement_window_end' => gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + 30 * 86400),
        'timezone' => 'Australia/Brisbane',
        'conditions_code' => null,
        'arrangement_fingerprint' => dzn_snapshot_hash('arrangement-fingerprint'),
        'identity_resolution_event_id' => $seed * 100 + 5,
        'identity_resolution_sequence' => 1,
        'capacity_classification_id' => $seed * 100 + 6,
        'capacity_classification' => 'standard',
        'authority_route' => 'fixture',
        'accepting_wordpress_user_id' => 1,
        'principal_link_id' => null,
        'principal_link_version' => null,
        'guardian_grant_id' => null,
        'guardian_grant_version' => null,
        'confirmation_value' => 'confirmed',
        'confirmation_channel' => 'staff_record',
        'confirmation_evidence_reference' => dzn_snapshot_hash('arrangement-evidence'),
        'confirmed_at' => $now,
        'accepted_at' => $now,
        'accepted_by' => 1,
        'command_key_digest' => dzn_snapshot_hash('arrangement-command-key'),
        'command_payload_digest' => dzn_snapshot_hash('arrangement-command-payload'),
        'created_at' => $now,
        'created_by' => 1,
    ));
}

function dzn_snapshot_continuation_case(int $introLessonId, int $enrolmentId, int $studentId, int $courseId, array $slot): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('canonical_continuation_cases', array(
        'uid' => dzn_snapshot_uid('case'),
        'reference_code' => null,
        'intro_lesson_id' => $introLessonId,
        'intro_schedule_version_id' => 0,
        'intro_starts_at_utc' => $slot['start'],
        'intro_ends_at_utc' => $slot['end'],
        'intro_timezone' => 'Australia/Brisbane',
        'intro_local_wall_date' => $slot['local_date'],
        'intro_local_wall_time' => $slot['local_time'],
        'student_id' => $studentId,
        'teacher_id' => 1,
        'course_id' => $courseId,
        'enrolment_id' => $enrolmentId,
        'teacher_assignment_id' => null,
        'accepted_service_arrangement_id' => null,
        'rule_version' => 'canonical_continuation_v1',
        'current_decision' => 'continue_with_teacher',
        'decision_at' => $now,
        'case_version' => 1,
        'latest_decision_id' => null,
        'created_at' => $now,
        'created_by' => 1,
        'updated_at' => $now,
        'updated_by' => 1,
    ));
}

function dzn_snapshot_enrolment(int $studentId, int $courseId, string $model = 'canonical_student_course_v1', string $lifecycle = 'current', ?int $applicable = 1, ?int $acceptedServiceArrangementId = null): int {
    $now = gmdate('Y-m-d H:i:s');
    $legacy = $model === 'legacy_phase1';
    if (!$legacy) dzn_snapshot_identity_root($studentId, $courseId);
    return dzn_snapshot_insert('enrolments', array(
        'uid' => dzn_snapshot_uid('enrolment'),
        'reference_code' => null,
        'student_id' => $studentId,
        'teacher_id' => 1,
        'course_id' => $courseId,
        'status' => $legacy ? 'active' : 'canonical',
        'started_at' => $now,
        'ended_at' => null,
        'preferred_weekday' => null,
        'preferred_local_time' => null,
        'schedule_timezone' => 'Australia/Brisbane',
        'created_at' => $now,
        'updated_at' => $now,
        'created_by' => 1,
        'updated_by' => 1,
        'archived_at' => null,
        'archived_by' => null,
        'record_model' => $model,
        'lifecycle_state' => $legacy ? null : $lifecycle,
        'applicable_slot' => $legacy ? null : $applicable,
        'accepted_service_arrangement_id' => $legacy ? null : $acceptedServiceArrangementId,
    ));
}

function dzn_snapshot_term(int $enrolmentId, ?string $endsAtUtc, bool $legacy = false, ?string $lifecycle = null, ?int $applicable = 1): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('terms', array(
        'uid' => dzn_snapshot_uid('term'),
        'reference_code' => null,
        'enrolment_id' => $enrolmentId,
        'sequence_number' => 1,
        'status' => $legacy ? 'active' : 'canonical',
        'lesson_allocation' => 12,
        'replacement_allowance' => 2,
        'starts_at' => $now,
        'ends_at' => $endsAtUtc,
        'activated_at' => null,
        'completed_at' => null,
        'payment_state' => 'not_applicable',
        'created_at' => $now,
        'updated_at' => $now,
        'created_by' => 1,
        'updated_by' => 1,
        'archived_at' => null,
        'archived_by' => null,
        'record_model' => $legacy ? 'legacy_phase1' : 'canonical_enrolment_term_v1',
        'lifecycle_state' => $legacy ? null : ($lifecycle ?? 'current'),
        'applicable_slot' => $legacy ? null : $applicable,
    ));
}

function dzn_snapshot_lesson(int $termId, int $enrolmentId, string $type = 'standard', string $lifecycle = 'authorised', ?int $sequence = 1, ?int $bookingRequestId = null, bool $legacy = false): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('lessons', array(
        'uid' => dzn_snapshot_uid('lesson'),
        'reference_code' => null,
        'student_id' => 1,
        'teacher_id' => 1,
        'course_id' => 1,
        'enrolment_id' => $enrolmentId,
        'term_id' => $termId,
        'lesson_type' => $type,
        'status' => $legacy ? 'scheduled' : 'canonical',
        'sequence_number' => null,
        'current_schedule_version_id' => null,
        'replacement_for_lesson_id' => null,
        'booking_request_id' => $bookingRequestId,
        'created_at' => $now,
        'updated_at' => $now,
        'created_by' => 1,
        'updated_by' => 1,
        'cancelled_at' => $lifecycle === 'cancelled' ? $now : null,
        'completed_at' => null,
        'archived_at' => null,
        'archived_by' => null,
        'record_model' => $legacy ? 'legacy_phase1' : 'canonical_term_lesson_v1',
        'lifecycle_state' => $legacy ? null : $lifecycle,
        'canonical_sequence' => $legacy ? null : $sequence,
        'teacher_assignment_id' => null,
    ));
}

function dzn_snapshot_canonical_schedule(int $lessonId, int $enrolmentId, int $termId, array $slot): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('canonical_lesson_schedule_versions', array(
        'uid' => dzn_snapshot_uid('schedule'),
        'lesson_id' => $lessonId,
        'version_number' => 1,
        'applicable_slot' => 1,
        'enrolment_id' => $enrolmentId,
        'term_id' => $termId,
        'teacher_assignment_id' => 0,
        'teacher_id' => 1,
        'starts_at_utc' => $slot['start'],
        'ends_at_utc' => $slot['end'],
        'duration_minutes' => 45,
        'buffer_minutes' => 15,
        'duration_source' => 'course_default',
        'occupied_ends_at_utc' => $slot['occupied_end'],
        'schedule_timezone' => 'Australia/Brisbane',
        'local_wall_date' => $slot['local_date'],
        'local_wall_time' => $slot['local_time'],
        'availability_basis' => 'published',
        'override_reason_code' => null,
        'override_evidence_channel' => null,
        'override_evidence_reference_digest' => null,
        'override_evidence_at' => null,
        'reason_code' => 'manual_standard_creation',
        'evidence_channel' => 'staff_record',
        'evidence_reference_digest' => dzn_snapshot_hash('schedule-evidence'),
        'evidence_at' => $now,
        'superseded_at' => null,
        'superseded_by_version_id' => null,
        'created_at' => $now,
        'created_by' => 1,
    ));
}

function dzn_snapshot_legacy_schedule(int $lessonId, array $slot): int {
    $now = gmdate('Y-m-d H:i:s');
    $versionId = dzn_snapshot_insert('lesson_schedule_versions', array(
        'lesson_id' => $lessonId,
        'version_number' => 1,
        'starts_at_utc' => $slot['start'],
        'ends_at_utc' => $slot['end'],
        'schedule_timezone' => 'Australia/Brisbane',
        'local_wall_date' => $slot['local_date'],
        'local_wall_time' => $slot['local_time'],
        'reason' => 'academy snapshot runtime fixture',
        'changed_by' => 1,
        'created_at' => $now,
        'superseded_at' => null,
    ));
    global $wpdb;
    $wpdb->update($wpdb->prefix . 'dzn_lessons', array('current_schedule_version_id' => $versionId), array('id' => $lessonId));
    return $versionId;
}

function dzn_snapshot_teacher_assignment(int $enrolmentId): int {
    $now = gmdate('Y-m-d H:i:s');
    return dzn_snapshot_insert('teacher_assignments', array(
        'uid' => dzn_snapshot_uid('assignment'),
        'reference_code' => null,
        'enrolment_id' => $enrolmentId,
        'teacher_id' => 1,
        'assignment_sequence' => 1,
        'state' => 'assigned',
        'applicable_slot' => 1,
        'predecessor_assignment_id' => null,
        'assignment_origin' => 'fixture',
        'source_accepted_service_arrangement_id' => null,
        'assigned_at' => $now,
        'assigned_by' => 1,
        'terminated_at' => null,
        'terminated_by' => null,
        'created_at' => $now,
        'created_by' => 1,
    ));
}

function dzn_snapshot_audit(int $requestId, string $eventType, string $occurredAt, ?array $safeDetail = null): int {
    return dzn_snapshot_insert('platform_audit_events', array(
        'aggregate_type' => 'booking_request',
        'aggregate_id' => $requestId,
        'event_type' => $eventType,
        'actor_type' => 'administrator',
        'actor_id' => 1,
        'reason_code' => 'runtime_fixture',
        'safe_detail' => $safeDetail === null ? null : (function_exists('wp_json_encode') ? wp_json_encode($safeDetail) : json_encode($safeDetail)),
        'idempotency_key' => dzn_snapshot_hash('audit-' . $eventType . '-' . $requestId),
        'occurred_at' => $occurredAt,
    ));
}

// A real Teacher row is needed by the canonical Lesson replay path.
if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}teachers WHERE id=%d", 1))) {
    dzn_snapshot_insert('teachers', array(
        'id' => 1,
        'uid' => dzn_snapshot_uid('teacher'),
        'reference_code' => null,
        'status' => 'active',
        'persian_name' => null,
        'english_name' => 'Runtime Teacher',
        'display_name' => 'Runtime Teacher',
        'email' => null,
        'phone' => null,
        'whatsapp_phone' => null,
        'country_code' => null,
        'city' => null,
        'timezone' => 'Asia/Tehran',
        'timezone_source' => 'fixture',
        'locale' => null,
        'calendar_preference' => null,
        'wordpress_user_id' => null,
        'created_at' => $nowUtc,
        'updated_at' => $nowUtc,
        'created_by' => 1,
        'updated_by' => 1,
        'archived_at' => null,
        'archived_by' => null,
    ));
}

$tomorrow = $todayLocal->modify('+1 day');
$yesterday = $todayLocal->modify('-1 day');
$slotToday = dzn_snapshot_slot($todayLocal, '10:00:00');
$slotTomorrow = dzn_snapshot_slot($tomorrow, '10:00:00');

// Active/Today: normal closed/teacher_confirmed bookings must count.
$r1 = dzn_snapshot_request();
dzn_snapshot_confirmation($r1, $slotTomorrow, 1001);
$r2 = dzn_snapshot_request('submitted', 'unresolved');
dzn_snapshot_confirmation($r2, dzn_snapshot_slot($tomorrow, '11:00:00'), 1002);
$r3 = dzn_snapshot_request();
dzn_snapshot_confirmation($r3, dzn_snapshot_slot($yesterday, '10:00:00'), 1003);
$r4 = dzn_snapshot_request();
dzn_snapshot_confirmation($r4, dzn_snapshot_slot($todayLocal, '12:00:00'), 1004, 'cancelled');
$r5 = dzn_snapshot_request('submitted', 'unresolved');
dzn_snapshot_insert('booking_allocation_offers', array(
    'booking_request_id' => $r5,
    'delivery_id' => 1005,
    'teacher_id' => 1,
    'requested_time_id' => 1,
    'offer_sequence' => 1,
    'state' => 'pending',
    'active_slot' => 1,
    'match_strength' => 'automatic',
    'offered_at' => $nowUtc,
    'deadline_at' => gmdate('Y-m-d H:i:s', strtotime($nowUtc . ' UTC') + 3600),
    'responded_at' => null,
    'reason_code' => null,
    'expiry_notified_at' => null,
));

// A converted normal booking: a current canonical continuation case linked through
// its introductory lesson must remove it from Active (Today remains a schedule count).
$r6 = dzn_snapshot_request('closed', 'teacher_confirmed', 30);
$c6 = dzn_snapshot_confirmation($r6, dzn_snapshot_slot($todayLocal, '11:00:00'), 1006);
$e6 = dzn_snapshot_enrolment(30, 30);
$l6 = dzn_snapshot_lesson(0, $e6, 'introductory', 'completed', null, $r6, true);
$case6 = dzn_snapshot_continuation_case($l6, $e6, 30, 30, dzn_snapshot_slot($todayLocal, '11:00:00'));

// Today-only closed/teacher_confirmed booking.
$r18 = dzn_snapshot_request();
$c18 = dzn_snapshot_confirmation($r18, $slotToday, 1018);

// Conversion cohort. Every delivered non-automatic outcome contributes to the
// denominator unless it is rescheduled after its occurrence, rebooked, closed by a
// later cancellation/no-show, or linked only to a legacy Enrolment. Administrator
// completion additionally needs independent Meet attendance evidence.
$r7 = dzn_snapshot_request();
$s7 = dzn_snapshot_slot($todayLocal->modify('-2 days'), '10:00:00');
$c7 = dzn_snapshot_confirmation($r7, $s7, 1007);
$o7 = dzn_snapshot_outcome($r7, $c7, 'delivered', 'provider_evidence', $s7['end']);
dzn_snapshot_prep($r7, $o7, 'payment_received');

$r11 = dzn_snapshot_request();
$s11 = dzn_snapshot_slot($todayLocal->modify('-4 days'), '10:00:00');
$c11 = dzn_snapshot_confirmation($r11, $s11, 1011);
dzn_snapshot_outcome($r11, $c11, 'delivered', 'provider_evidence', $s11['end']);

$r12 = dzn_snapshot_request();
$s12 = dzn_snapshot_slot($todayLocal->modify('-3 days'), '10:00:00');
$c12 = dzn_snapshot_confirmation($r12, $s12, 1012);
$o12 = dzn_snapshot_outcome($r12, $c12, 'delivered', 'provider_evidence', $s12['end']);
$e12 = dzn_snapshot_enrolment(12, 12);
$l12 = dzn_snapshot_lesson(0, $e12, 'introductory', 'completed', null, $r12, true);
$case12 = dzn_snapshot_continuation_case($l12, $e12, 12, 12, $s12);
dzn_snapshot_prep($r12, $o12, 'payment_received', $e12, $case12);

$r17 = dzn_snapshot_request();
$s17 = dzn_snapshot_slot($todayLocal->modify('-5 days'), '10:00:00');
$c17 = dzn_snapshot_confirmation($r17, $s17, 1017);
$o17 = dzn_snapshot_outcome($r17, $c17, 'delivered', 'provider_evidence', $s17['end']);
$e17 = dzn_snapshot_enrolment(17, 17, 'legacy_phase1', 'current', null);
dzn_snapshot_prep($r17, $o17, 'payment_received', $e17);

// A paid preparation pointing at an unrelated canonical Enrolment: the intro stays
// in the denominator as attended, but the missing same-intro case lineage keeps it
// out of the numerator.
$r19 = dzn_snapshot_request();
$s19 = dzn_snapshot_slot($todayLocal->modify('-11 days'), '10:00:00');
$c19 = dzn_snapshot_confirmation($r19, $s19, 1019);
$o19 = dzn_snapshot_outcome($r19, $c19, 'delivered', 'provider_evidence', $s19['end']);
$e19 = dzn_snapshot_enrolment(19, 19);
dzn_snapshot_prep($r19, $o19, 'payment_received', $e19);

$r13 = dzn_snapshot_request();
$s13 = dzn_snapshot_slot($todayLocal->modify('-6 days'), '10:00:00');
$c13 = dzn_snapshot_confirmation($r13, $s13, 1013);
dzn_snapshot_outcome($r13, $c13, 'delivered', 'automatic_completion', $s13['end']);

$r14 = dzn_snapshot_request();
$s14 = dzn_snapshot_slot($todayLocal->modify('-7 days'), '10:00:00');
$c14 = dzn_snapshot_confirmation($r14, $s14, 1014);
dzn_snapshot_outcome($r14, $c14, 'student_no_show', 'provider_evidence', $s14['end']);

$r15 = dzn_snapshot_request();
$s15 = dzn_snapshot_slot($todayLocal->modify('-8 days'), '10:00:00');
$c15 = dzn_snapshot_confirmation($r15, $s15, 1015);
dzn_snapshot_outcome($r15, $c15, 'delivered', 'provider_evidence', $s15['end']);
// A real reschedule updates the same confirmation in place. The old outcome's
// occurred_at still names the old occurrence end, so the current confirmation end
// proves the outcome superseded without relying on audit ordering.
$s15new = dzn_snapshot_slot($todayLocal->modify('-6 days'), '12:00:00');
$wpdb->update($p . 'booking_request_confirmations', array(
    'starts_at_utc' => $s15new['start'],
    'ends_at_utc' => $s15new['end'],
    'schedule_timezone' => 'Australia/Brisbane',
    'local_wall_date' => $s15new['local_date'],
    'local_wall_time' => $s15new['local_time'],
    'version' => 3,
    'updated_at' => $nowUtc,
), array('id' => $c15));

$r16 = dzn_snapshot_request();
$s16 = dzn_snapshot_slot($todayLocal->modify('-9 days'), '10:00:00');
$c16 = dzn_snapshot_confirmation($r16, $s16, 1016);
dzn_snapshot_outcome($r16, $c16, 'delivered', 'provider_evidence', $s16['end']);
dzn_snapshot_audit($r16, 'booking_request.intro_rebooked', $now->modify('-8 days')->format('Y-m-d H:i:s'));

// A qualifying replacement after a reschedule: the confirmation moved before the
// replacement occurrence happened, the outcome names the new occurrence, and the
// continuation case was opened from that same occurrence.
$r21 = dzn_snapshot_request();
$s21old = dzn_snapshot_slot($todayLocal->modify('-10 days'), '10:00:00');
$c21 = dzn_snapshot_confirmation($r21, $s21old, 1021);
$s21 = dzn_snapshot_slot($todayLocal->modify('-9 days'), '12:00:00');
$wpdb->update($p . 'booking_request_confirmations', array(
    'starts_at_utc' => $s21['start'],
    'ends_at_utc' => $s21['end'],
    'schedule_timezone' => 'Australia/Brisbane',
    'local_wall_date' => $s21['local_date'],
    'local_wall_time' => $s21['local_time'],
    'version' => 3,
    'updated_at' => $nowUtc,
), array('id' => $c21));
$o21 = dzn_snapshot_outcome($r21, $c21, 'delivered', 'provider_evidence', $s21['end']);
$e21 = dzn_snapshot_enrolment(21, 21);
$l21 = dzn_snapshot_lesson(0, $e21, 'introductory', 'completed', null, $r21, true);
$case21 = dzn_snapshot_continuation_case($l21, $e21, 21, 21, $s21);
dzn_snapshot_prep($r21, $o21, 'payment_received', $e21, $case21);

// Administrator completion starts the payment workflow; it is not attendance. With no
// Meet participant evidence it must leave both conversion counts.
$r22 = dzn_snapshot_request();
$s22 = dzn_snapshot_slot($todayLocal->modify('-12 days'), '10:00:00');
$c22 = dzn_snapshot_confirmation($r22, $s22, 1022);
dzn_snapshot_outcome($r22, $c22, 'delivered', 'administrator_completion', $nowUtc);

// The same administrative source qualifies when the durable Meet evidence exists for
// this exact occurrence, and the canonical paid lineage is complete.
$r23 = dzn_snapshot_request();
$s23 = dzn_snapshot_slot($todayLocal->modify('-13 days'), '10:00:00');
$c23 = dzn_snapshot_confirmation($r23, $s23, 1023);
dzn_snapshot_meet_attendance($c23, $s23);
$o23 = dzn_snapshot_outcome($r23, $c23, 'delivered', 'administrator_completion', $s23['end']);
$e23 = dzn_snapshot_enrolment(23, 23);
$l23 = dzn_snapshot_lesson(0, $e23, 'introductory', 'completed', null, $r23, true);
$case23 = dzn_snapshot_continuation_case($l23, $e23, 23, 23, $s23);
dzn_snapshot_prep($r23, $o23, 'payment_received', $e23, $case23);

// A delivered provider outcome followed by cancellation keeps its row, but the closure
// rewrites the confirmation, request and cancellation ledger, so it must leave both counts.
$r24 = dzn_snapshot_request();
$s24 = dzn_snapshot_slot($todayLocal->modify('-14 days'), '10:00:00');
$c24 = dzn_snapshot_confirmation($r24, $s24, 1024);
$o24 = dzn_snapshot_outcome($r24, $c24, 'delivered', 'provider_evidence', $s24['end']);
$e24 = dzn_snapshot_enrolment(24, 24);
$l24 = dzn_snapshot_lesson(0, $e24, 'introductory', 'completed', null, $r24, true);
$case24 = dzn_snapshot_continuation_case($l24, $e24, 24, 24, $s24);
dzn_snapshot_prep($r24, $o24, 'payment_received', $e24, $case24);
dzn_snapshot_cancellation($r24, $c24, 1024);

// A legacy link through the continuation case alone must exclude the intro from both
// counts; the preparation is deliberately absent so only the case link can match.
$r25 = dzn_snapshot_request();
$s25 = dzn_snapshot_slot($todayLocal->modify('-15 days'), '10:00:00');
$c25 = dzn_snapshot_confirmation($r25, $s25, 1025);
dzn_snapshot_outcome($r25, $c25, 'delivered', 'provider_evidence', $s25['end']);
$e25 = dzn_snapshot_enrolment(25, 25, 'legacy_phase1', 'current', null);
$l25 = dzn_snapshot_lesson(0, $e25, 'introductory', 'completed', null, $r25, true);
dzn_snapshot_continuation_case($l25, $e25, 25, 25, $s25);

// Two ten-minute reconnect segments total the canonical twenty minutes even though no
// single pair of sessions overlaps for the threshold.
$r26 = dzn_snapshot_request();
$s26 = dzn_snapshot_slot($todayLocal->modify('-16 days'), '10:00:00');
$c26 = dzn_snapshot_confirmation($r26, $s26, 1026);
$s26Start = strtotime($s26['start'] . ' UTC');
$reconnectSegments = array(
    array(
        'start' => gmdate('Y-m-d H:i:s', $s26Start),
        'end' => gmdate('Y-m-d H:i:s', $s26Start + 10 * 60),
    ),
    array(
        'start' => gmdate('Y-m-d H:i:s', $s26Start + 11 * 60),
        'end' => gmdate('Y-m-d H:i:s', $s26Start + 21 * 60),
    ),
);
dzn_snapshot_meet_attendance($c26, $s26, null, $reconnectSegments);
$o26 = dzn_snapshot_outcome($r26, $c26, 'delivered', 'administrator_completion', $s26['end']);
$e26 = dzn_snapshot_enrolment(26, 26);
$l26 = dzn_snapshot_lesson(0, $e26, 'introductory', 'completed', null, $r26, true);
$case26 = dzn_snapshot_continuation_case($l26, $e26, 26, 26, $s26);
dzn_snapshot_prep($r26, $o26, 'payment_received', $e26, $case26);

// The original conference ran after the replacement was recorded but at the previous
// occurrence's start. Its sessions overlap the replacement's grace window, but the record
// starts closer to the previous start than to the current confirmation, so it cannot
// represent this occurrence.
$r27 = dzn_snapshot_request();
$s27 = dzn_snapshot_slot($todayLocal->modify('-17 days'), '09:30:00');
$c27 = dzn_snapshot_confirmation($r27, $s27, 1027);
$s27Start = strtotime($s27['start'] . ' UTC');
$oldConferenceStart = gmdate('Y-m-d H:i:s', $s27Start - 45 * 60);
$oldConferenceEnd = gmdate('Y-m-d H:i:s', $s27Start);
dzn_snapshot_meet_attendance($c27, $s27, array(
    'start' => $oldConferenceStart,
    'end' => $oldConferenceEnd,
), array(array(
    'start' => $oldConferenceStart,
    'end' => $oldConferenceEnd,
)), array('teacher', 'student'));
dzn_snapshot_audit($r27, 'booking_request.intro_rescheduled', gmdate('Y-m-d H:i:s', $s27Start - 75 * 60), array(
    'confirmation_id' => $c27,
    'previous_starts_at_utc' => $oldConferenceStart,
    'starts_at_utc' => $s27['start'],
    'ends_at_utc' => $s27['end'],
));
$o27 = dzn_snapshot_outcome($r27, $c27, 'delivered', 'administrator_completion', $s27['end']);
$e27 = dzn_snapshot_enrolment(27, 27);
$l27 = dzn_snapshot_lesson(0, $e27, 'introductory', 'completed', null, $r27, true);
$case27 = dzn_snapshot_continuation_case($l27, $e27, 27, 27, $s27);
dzn_snapshot_prep($r27, $o27, 'payment_received', $e27, $case27);

// An abandoned conference that opened at 10:10 after a recorded 10:00 -> 10:15
// reschedule cannot be confidently attributed to the replacement, so it stays unbound
// even though its sessions overlap the replacement grace window.
$r28 = dzn_snapshot_request();
$s28 = dzn_snapshot_slot($todayLocal->modify('-18 days'), '10:15:00');
$c28 = dzn_snapshot_confirmation($r28, $s28, 1028);
$s28Start = strtotime($s28['start'] . ' UTC');
$dznSnapshotOldStart = gmdate('Y-m-d H:i:s', $s28Start - 15 * 60);
$dznSnapshotOldEnd = gmdate('Y-m-d H:i:s', $s28Start + 30 * 60);
dzn_snapshot_audit($r28, 'booking_request.intro_rescheduled', gmdate('Y-m-d H:i:s', $s28Start - 30 * 60), array(
    'confirmation_id' => $c28,
    'previous_starts_at_utc' => $dznSnapshotOldStart,
    'starts_at_utc' => $s28['start'],
    'ends_at_utc' => $s28['end'],
));
$oldSessionsStart = gmdate('Y-m-d H:i:s', $s28Start - 5 * 60);
$oldSessionsEnd = gmdate('Y-m-d H:i:s', $s28Start + 40 * 60);
dzn_snapshot_meet_attendance($c28, $s28, array(
    'start' => $oldSessionsStart,
    'end' => $oldSessionsEnd,
), array(array(
    'start' => $oldSessionsStart,
    'end' => $oldSessionsEnd,
)), array('teacher', 'student'));
$o28 = dzn_snapshot_outcome($r28, $c28, 'delivered', 'administrator_completion', $s28['end']);
$e28 = dzn_snapshot_enrolment(28, 28);
$l28 = dzn_snapshot_lesson(0, $e28, 'introductory', 'completed', null, $r28, true);
$case28 = dzn_snapshot_continuation_case($l28, $e28, 28, 28, $s28);
dzn_snapshot_prep($r28, $o28, 'payment_received', $e28, $case28);

// The replacement conference opened at 10:05 and is stamped with the current confirmation
// version because it is nearer the replacement start than the recorded previous start.
$r29 = dzn_snapshot_request();
$s29 = dzn_snapshot_slot($todayLocal->modify('-19 days'), '10:15:00');
$c29 = dzn_snapshot_confirmation($r29, $s29, 1029);
$s29Start = strtotime($s29['start'] . ' UTC');
dzn_snapshot_audit($r29, 'booking_request.intro_rescheduled', gmdate('Y-m-d H:i:s', $s29Start - 30 * 60), array(
    'confirmation_id' => $c29,
    'previous_starts_at_utc' => gmdate('Y-m-d H:i:s', $s29Start - 90 * 60),
    'starts_at_utc' => $s29['start'],
    'ends_at_utc' => $s29['end'],
));
$replacementStart = gmdate('Y-m-d H:i:s', $s29Start - 60);
$replacementEnd = gmdate('Y-m-d H:i:s', $s29Start + 35 * 60);
$replacementClassroom = dzn_snapshot_meet_attendance($c29, $s29, array(
    'start' => $replacementStart,
    'end' => $replacementEnd,
), array(array(
    'start' => $replacementStart,
    'end' => $replacementEnd,
)), array('teacher', 'student'), null, null, true);
dzn_snapshot_assert((int) $wpdb->get_var($wpdb->prepare("SELECT confirmation_version FROM {$p}meet_conference_records WHERE classroom_id=%d ORDER BY id DESC LIMIT 1", $replacementClassroom)) === 2, 'replacement discovery must earn the current confirmation version');
$o29 = dzn_snapshot_outcome($r29, $c29, 'delivered', 'administrator_completion', $s29['end']);
$e29 = dzn_snapshot_enrolment(29, 29);
$l29 = dzn_snapshot_lesson(0, $e29, 'introductory', 'completed', null, $r29, true);
$case29 = dzn_snapshot_continuation_case($l29, $e29, 29, 29, $s29);
dzn_snapshot_prep($r29, $o29, 'payment_received', $e29, $case29);

// Separate conferences cannot pair a teacher alone in one with a student alone in the
// other, even though both belong to the same unrescheduled occurrence.
$r30 = dzn_snapshot_request();
$s30 = dzn_snapshot_slot($todayLocal->modify('-20 days'), '10:15:00');
$c30 = dzn_snapshot_confirmation($r30, $s30, 1030);
$s30Start = strtotime($s30['start'] . ' UTC');
$soloStart = gmdate('Y-m-d H:i:s', $s30Start);
$soloEnd = gmdate('Y-m-d H:i:s', $s30Start + 20 * 60);
$classroom30 = dzn_snapshot_meet_attendance($c30, $s30, array(
    'start' => $soloStart,
    'end' => $soloEnd,
), array(array(
    'start' => $soloStart,
    'end' => $soloEnd,
)), array('teacher'));
dzn_snapshot_meet_attendance($c30, $s30, array(
    'start' => $soloStart,
    'end' => $soloEnd,
), array(array(
    'start' => $soloStart,
    'end' => $soloEnd,
)), array('student'), $classroom30);
$o30 = dzn_snapshot_outcome($r30, $c30, 'delivered', 'administrator_completion', $s30['end']);
$e30 = dzn_snapshot_enrolment(130, 130);
$l30 = dzn_snapshot_lesson(0, $e30, 'introductory', 'completed', null, $r30, true);
$case30 = dzn_snapshot_continuation_case($l30, $e30, 130, 130, $s30);
dzn_snapshot_prep($r30, $o30, 'payment_received', $e30, $case30);

// Two genuine conferences with valid co-presence each contribute ten minutes; the union
// is twenty minutes without double counting.
$r31 = dzn_snapshot_request();
$s31 = dzn_snapshot_slot($todayLocal->modify('-21 days'), '10:15:00');
$c31 = dzn_snapshot_confirmation($r31, $s31, 1031);
$s31Start = strtotime($s31['start'] . ' UTC');
$firstConference = array(
    'start' => gmdate('Y-m-d H:i:s', $s31Start),
    'end' => gmdate('Y-m-d H:i:s', $s31Start + 10 * 60),
);
$secondConference = array(
    'start' => gmdate('Y-m-d H:i:s', $s31Start + 11 * 60),
    'end' => gmdate('Y-m-d H:i:s', $s31Start + 21 * 60),
);
$classroom31 = dzn_snapshot_meet_attendance($c31, $s31, $firstConference, array($firstConference), array('teacher', 'student'));
dzn_snapshot_meet_attendance($c31, $s31, $secondConference, array($secondConference), array('teacher', 'student'), $classroom31);
$o31 = dzn_snapshot_outcome($r31, $c31, 'delivered', 'administrator_completion', $s31['end']);
$e31 = dzn_snapshot_enrolment(31, 31);
$l31 = dzn_snapshot_lesson(0, $e31, 'introductory', 'completed', null, $r31, true);
$case31 = dzn_snapshot_continuation_case($l31, $e31, 31, 31, $s31);
dzn_snapshot_prep($r31, $o31, 'payment_received', $e31, $case31);

// Active Terms and the schedule-derived fallback for a canonical Term without ends_at.
$termEnrolments = array();
for ($i = 1; $i <= 7; $i++) $termEnrolments[$i] = dzn_snapshot_enrolment(100 + $i, 100);
$termLegacyEnrolment = dzn_snapshot_enrolment(200, 100, 'legacy_phase1', 'current', null);
$endOfDay = static fn(int $offsetDays): string => $todayLocal->modify(($offsetDays >= 0 ? '+' : '') . $offsetDays . ' days')->setTime(23, 0)->setTimezone($utc)->format('Y-m-d H:i:s');
$term1 = dzn_snapshot_term($termEnrolments[1], $endOfDay(1));
$term2 = dzn_snapshot_term($termEnrolments[2], $endOfDay(7));
$term3 = dzn_snapshot_term($termEnrolments[3], $endOfDay(8));
$term4 = dzn_snapshot_term($termEnrolments[4], $endOfDay(28));
$term5 = dzn_snapshot_term($termEnrolments[5], $endOfDay(29));
$term6 = dzn_snapshot_term($termEnrolments[6], $endOfDay(-1));
$term7 = dzn_snapshot_term($termEnrolments[7], null);
$term8 = dzn_snapshot_term($termLegacyEnrolment, $endOfDay(3), true);

$lesson1 = dzn_snapshot_lesson($term1, $termEnrolments[1], 'standard', 'authorised', 1);
dzn_snapshot_canonical_schedule($lesson1, $termEnrolments[1], $term1, dzn_snapshot_slot($todayLocal, '10:00:00'));
$lesson2 = dzn_snapshot_lesson($term8, $termLegacyEnrolment, 'standard', 'scheduled', null, null, true);
dzn_snapshot_legacy_schedule($lesson2, dzn_snapshot_slot($todayLocal, '11:00:00'));
$lesson3 = dzn_snapshot_lesson($term2, $termEnrolments[2], 'standard', 'authorised', 1);
dzn_snapshot_canonical_schedule($lesson3, $termEnrolments[2], $term2, dzn_snapshot_slot($todayLocal->modify('+2 days'), '10:00:00'));
$lesson4 = dzn_snapshot_lesson($term8, $termLegacyEnrolment, 'standard', 'scheduled', null, null, true);
dzn_snapshot_legacy_schedule($lesson4, dzn_snapshot_slot($todayLocal->modify('+3 days'), '10:00:00'));
$lesson5 = dzn_snapshot_lesson($term1, $termEnrolments[1], 'introductory', 'authorised', 2);
dzn_snapshot_canonical_schedule($lesson5, $termEnrolments[1], $term1, dzn_snapshot_slot($todayLocal, '12:00:00'));
$lesson6 = dzn_snapshot_lesson($term1, $termEnrolments[1], 'standard', 'cancelled', 3);
dzn_snapshot_canonical_schedule($lesson6, $termEnrolments[1], $term1, dzn_snapshot_slot($todayLocal, '13:00:00'));
$lesson7 = dzn_snapshot_lesson($term1, $termEnrolments[1], 'standard', 'authorised', 4);
dzn_snapshot_canonical_schedule($lesson7, $termEnrolments[1], $term1, dzn_snapshot_slot($todayLocal, '14:00:00'));
dzn_snapshot_legacy_schedule($lesson7, dzn_snapshot_slot($todayLocal, '15:00:00'));
$lesson8 = dzn_snapshot_lesson($term7, $termEnrolments[7], 'standard', 'authorised', 1);
dzn_snapshot_canonical_schedule($lesson8, $termEnrolments[7], $term7, dzn_snapshot_slot($todayLocal->modify('+14 days'), '10:00:00'));

// Create-Class replay: the Lesson is durable even when scheduling fails; a retry
// with the same key/evidence must not create a second Lesson or consume allocation.
// The fixture supplies the identity root, applicable canonical Enrolment, accepted
// arrangement and assigned Teacher that the Lesson authority requires.
$classRequest = dzn_snapshot_request('closed', 'teacher_confirmed', 300);
$classArrangement = dzn_snapshot_accepted_arrangement($classRequest, 300, 300, 31);
$classEnrolment = dzn_snapshot_enrolment(300, 300, 'canonical_student_course_v1', 'current', 1, $classArrangement);
$classTerm = dzn_snapshot_term($classEnrolment, $endOfDay(30));
$classAssignment = dzn_snapshot_teacher_assignment($classEnrolment);
$classKey = 'academy-runtime-class-replay';
$classEvidenceAt = $now->modify('-1 hour')->format('Y-m-d H:i:s');
$classInput = array(
    'schedule_timezone' => 'Australia/Brisbane',
    'local_wall_date' => $todayLocal->modify('-1 day')->format('Y-m-d'),
    'local_wall_time' => '10:00:00',
    'evidence_reference' => 'academy-runtime-class-replay',
    'evidence_at' => $classEvidenceAt,
    'duration_minutes' => 45,
);
$classService = new CanonicalStandardClassCreationService();
$classFirst = $classService->create($classTerm, $classAssignment, $classInput, $classKey, 'academy-runtime-class-replay', $classEvidenceAt);
$classSecond = $classService->create($classTerm, $classAssignment, $classInput, $classKey, 'academy-runtime-class-replay', $classEvidenceAt);
dzn_snapshot_assert($classFirst['scheduled'] === false && $classSecond['scheduled'] === false, 'the forced schedule refusal must be reported as partial success');
dzn_snapshot_assert((int) $classFirst['lesson_id'] === (int) $classSecond['lesson_id'], 'a class replay must return the original Lesson');
$classLessonCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard' AND archived_at IS NULL", $classTerm));
dzn_snapshot_assert($classLessonCount === 1, 'a class replay must not create a second Lesson');

// Create-Term replay through the real authority: the first attempt creates the Term;
// an identical retry returns it; changed evidence under the same key is refused.
$termRequest = dzn_snapshot_request('closed', 'teacher_confirmed', 400);
$termArrangement = dzn_snapshot_accepted_arrangement($termRequest, 400, 400, 32);
$termReplayEnrolment = dzn_snapshot_enrolment(400, 400, 'canonical_student_course_v1', 'current', 1, $termArrangement);
$termKey = 'academy-runtime-term-replay';
$termFirst = (new AcademyQuickActionService())->createTerm(array(
    'enrolment_id' => $termReplayEnrolment,
    'evidence_reference' => 'academy-runtime-term-replay',
    'evidence_at' => $nowUtc,
), $termKey);
dzn_snapshot_assert(!empty($termFirst['created']), 'the first Term creation must commit through the authority');
$termReplayResult = (new AcademyQuickActionService())->createTerm(array(
    'enrolment_id' => $termReplayEnrolment,
    'evidence_reference' => 'academy-runtime-term-replay',
    'evidence_at' => $nowUtc,
), $termKey);
dzn_snapshot_assert((int) $termReplayResult['term_id'] === (int) $termFirst['term_id'], 'a Term replay must return the original Term');
dzn_snapshot_assert(!empty($termReplayResult['idempotent']), 'a Term replay must report idempotency');
$termChangedReference = null;
try {
    (new AcademyQuickActionService())->createTerm(array(
        'enrolment_id' => $termReplayEnrolment,
        'evidence_reference' => 'changed-term-reference',
        'evidence_at' => $nowUtc,
    ), $termKey);
} catch (\Throwable $error) {
    $termChangedReference = $error;
}
dzn_snapshot_assert($termChangedReference !== null && $termChangedReference->getMessage() === 'Idempotency conflict', 'a changed Term evidence reference must be refused');
$termChangedTime = null;
try {
    (new AcademyQuickActionService())->createTerm(array(
        'enrolment_id' => $termReplayEnrolment,
        'evidence_reference' => 'academy-runtime-term-replay',
        'evidence_at' => $now->modify('-1 hour')->format('Y-m-d H:i:s'),
    ), $termKey);
} catch (\Throwable $error) {
    $termChangedTime = $error;
}
dzn_snapshot_assert($termChangedTime !== null && $termChangedTime->getMessage() === 'Idempotency conflict', 'a changed Term evidence instant must be refused');
$termReplayCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", $termReplayEnrolment));
dzn_snapshot_assert($termReplayCount === 1, 'a Term replay must not create a second Term');

// Execute the real snapshot SQL.
$snapshot = (new AcademySnapshotReadService())->snapshot($now);
$activeTodayRow = $slotToday['end'] >= $nowUtc ? 1 : 0;
dzn_snapshot_assert($snapshot['intros']['coordination'] === 1, 'coordination count');
dzn_snapshot_assert($snapshot['intros']['today'] === 2, 'today count');
dzn_snapshot_assert($snapshot['intros']['active'] === 3 + $activeTodayRow, 'active count must include closed/teacher_confirmed bookings');
dzn_snapshot_assert($snapshot['intros']['completed'] === 1, 'completed count');
dzn_snapshot_assert($snapshot['intros']['enrolled'] === 10, 'enrolled count: ' . var_export($snapshot['intros']['enrolled'], true));
dzn_snapshot_assert($snapshot['intros']['conversion']['denominator'] === 9, 'conversion denominator: ' . var_export($snapshot['intros']['conversion']['denominator'], true));
dzn_snapshot_assert($snapshot['intros']['conversion']['numerator'] === 6, 'conversion numerator: ' . var_export($snapshot['intros']['conversion']['numerator'], true));
dzn_snapshot_assert($snapshot['intros']['conversion']['percentage'] === 67, 'conversion percentage: ' . var_export($snapshot['intros']['conversion']['percentage'], true));
dzn_snapshot_assert($snapshot['intros']['not_converted'] === 3, 'not-converted remainder');
dzn_snapshot_assert($snapshot['terms']['active'] === 10, 'active Terms include the class-replay and authority-created Terms');
dzn_snapshot_assert($snapshot['terms']['scheduled_today'] === 3, 'scheduled today');
dzn_snapshot_assert($snapshot['terms']['scheduled_next_7'] === 2, 'scheduled next 7 days');
dzn_snapshot_assert($snapshot['terms']['ending'] === 3, 'ending Terms');
dzn_snapshot_assert($snapshot['terms']['almost_ending'] === 3, 'almost-ending Terms');
dzn_snapshot_assert($snapshot['terms']['closed_overdue'] === 1, 'closed Terms');
dzn_snapshot_assert($snapshot['read_health']['status'] === 'ok', 'snapshot read health');

// The same shared evidence service gates automatic settlement. An unbound old conference
// cannot settle a rescheduled booking, while a conference stamped with the current
// confirmation version can.
ProviderEvidenceSystemActor::provision();
$settleOldRequest = dzn_snapshot_request();
$settleOldSlot = dzn_snapshot_slot($todayLocal->modify('-22 days'), '10:15:00');
dzn_snapshot_delivery($settleOldRequest, 1032, 2032);
$settleOldConfirmation = dzn_snapshot_confirmation($settleOldRequest, $settleOldSlot, 1032);
$settleOldStart = strtotime($settleOldSlot['start'] . ' UTC');
dzn_snapshot_audit($settleOldRequest, 'booking_request.intro_rescheduled', gmdate('Y-m-d H:i:s', $settleOldStart - 30 * 60), array(
    'confirmation_id' => $settleOldConfirmation,
    'previous_starts_at_utc' => gmdate('Y-m-d H:i:s', $settleOldStart - 15 * 60),
    'starts_at_utc' => $settleOldSlot['start'],
    'ends_at_utc' => $settleOldSlot['end'],
));
$settleOldConference = array(
    'start' => gmdate('Y-m-d H:i:s', $settleOldStart - 5 * 60),
    'end' => gmdate('Y-m-d H:i:s', $settleOldStart + 40 * 60),
);
$settleOldClassroom = dzn_snapshot_meet_attendance($settleOldConfirmation, $settleOldSlot, $settleOldConference, array($settleOldConference), array('teacher', 'student'));
$settleOldWindow = CanonicalAttendanceRule::window($settleOldSlot['start'], $settleOldSlot['end']);
$settleOldAt = gmdate('Y-m-d H:i:s', (int) $settleOldWindow['window_end_ts'] + 60);
$settleOldResult = (new MeetIntroAttendanceService())->settleClassroom($settleOldClassroom, $settleOldAt);
dzn_snapshot_assert((string) ($settleOldResult['state'] ?? '') === 'conference_record_required', 'automatic settlement must refuse a rescheduled original conference: ' . json_encode($settleOldResult));
dzn_snapshot_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", $settleOldRequest)) === 0, 'a rescheduled original conference must not create a delivered outcome');

$settleReplacementRequest = dzn_snapshot_request();
$settleReplacementSlot = dzn_snapshot_slot($todayLocal->modify('-23 days'), '10:15:00');
dzn_snapshot_delivery($settleReplacementRequest, 1033, 2033);
$settleReplacementConfirmation = dzn_snapshot_confirmation($settleReplacementRequest, $settleReplacementSlot, 1033);
$settleReplacementStart = strtotime($settleReplacementSlot['start'] . ' UTC');
dzn_snapshot_audit($settleReplacementRequest, 'booking_request.intro_rescheduled', gmdate('Y-m-d H:i:s', $settleReplacementStart - 30 * 60), array(
    'confirmation_id' => $settleReplacementConfirmation,
    'previous_starts_at_utc' => gmdate('Y-m-d H:i:s', $settleReplacementStart - 90 * 60),
    'starts_at_utc' => $settleReplacementSlot['start'],
    'ends_at_utc' => $settleReplacementSlot['end'],
));
$settleReplacementConference = array(
    'start' => gmdate('Y-m-d H:i:s', $settleReplacementStart - 60),
    'end' => gmdate('Y-m-d H:i:s', $settleReplacementStart + 35 * 60),
);
$settleReplacementClassroom = dzn_snapshot_meet_attendance($settleReplacementConfirmation, $settleReplacementSlot, $settleReplacementConference, array($settleReplacementConference), array('teacher', 'student'), null, null, true);
dzn_snapshot_assert((int) $wpdb->get_var($wpdb->prepare("SELECT confirmation_version FROM {$p}meet_conference_records WHERE classroom_id=%d ORDER BY id DESC LIMIT 1", $settleReplacementClassroom)) === 2, 'automatic settlement replacement discovery must earn the current confirmation version');
$settleReplacementWindow = CanonicalAttendanceRule::window($settleReplacementSlot['start'], $settleReplacementSlot['end']);
$settleReplacementAt = gmdate('Y-m-d H:i:s', (int) $settleReplacementWindow['window_end_ts'] + 60);
$settleReplacementResult = (new MeetIntroAttendanceService())->settleClassroom($settleReplacementClassroom, $settleReplacementAt);
dzn_snapshot_assert((string) ($settleReplacementResult['state'] ?? '') === 'delivered', 'automatic settlement must accept a replacement conference stamped with the current confirmation version: ' . json_encode($settleReplacementResult));
dzn_snapshot_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", $settleReplacementRequest)) === 1, 'an attributable replacement conference must create exactly one delivered outcome');

// Teacher alone in one conference and student alone in another are not co-present.
$settleSplitRequest = dzn_snapshot_request();
$settleSplitSlot = dzn_snapshot_slot($todayLocal->modify('-24 days'), '10:15:00');
dzn_snapshot_delivery($settleSplitRequest, 1034, 2034);
$settleSplitConfirmation = dzn_snapshot_confirmation($settleSplitRequest, $settleSplitSlot, 1034);
$settleSplitStart = strtotime($settleSplitSlot['start'] . ' UTC');
$settleSplitSegment = array(
    'start' => gmdate('Y-m-d H:i:s', $settleSplitStart),
    'end' => gmdate('Y-m-d H:i:s', $settleSplitStart + 20 * 60),
);
$settleSplitClassroom = dzn_snapshot_meet_attendance($settleSplitConfirmation, $settleSplitSlot, $settleSplitSegment, array($settleSplitSegment), array('teacher'));
dzn_snapshot_meet_attendance($settleSplitConfirmation, $settleSplitSlot, $settleSplitSegment, array($settleSplitSegment), array('student'), $settleSplitClassroom);
$settleSplitWindow = CanonicalAttendanceRule::window($settleSplitSlot['start'], $settleSplitSlot['end']);
$settleSplitAt = gmdate('Y-m-d H:i:s', (int) $settleSplitWindow['window_end_ts'] + 60);
$settleSplitResult = (new MeetIntroAttendanceService())->settleClassroom($settleSplitClassroom, $settleSplitAt);
dzn_snapshot_assert((string) ($settleSplitResult['state'] ?? '') === 'not_eligible', 'separate solo conferences must not settle attendance');
dzn_snapshot_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", $settleSplitRequest)) === 0, 'separate solo conferences must not create a delivered outcome');

// A failed audit read must never look like "never rescheduled": both the single-request
// reader and the bulk reader must fail closed for every requested id.
$auditTable = $p . 'platform_audit_events';
$auditProbe = $auditTable . '_read_failure_probe';
$wpdb->query("RENAME TABLE {$auditTable} TO {$auditProbe}");
$failedHistory = array();
$failedBulk = array();
try {
    $failedHistory = (new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository())->introRescheduleHistory($r29);
    $historyReader = new \ReflectionMethod(\Delnavazan\Platform\Integrations\GoogleWorkspace\IntroAttendanceEvidenceService::class, 'rescheduleHistoriesByRequest');
    $failedBulk = (array) $historyReader->invoke(new \Delnavazan\Platform\Integrations\GoogleWorkspace\IntroAttendanceEvidenceService(), array($r29));
} finally {
    $wpdb->query("RENAME TABLE {$auditProbe} TO {$auditTable}");
}
dzn_snapshot_assert(!empty($failedHistory['recorded']) && empty($failedHistory['complete']) && $failedHistory['starts'] === array(), 'a failed audit read must be recorded and incomplete, never "never rescheduled"');
dzn_snapshot_assert(!empty($failedBulk[$r29]['recorded']) && empty($failedBulk[$r29]['complete']), 'a failed bulk audit read must mark every requested history incomplete');

class DznSnapshotInterleavingRecordingService extends \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingService {
    protected function beforePointerUpdate(object $classroom): void {
        global $wpdb;
        $table = $wpdb->prefix . 'dzn_meet_classrooms';
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET version=version+1 WHERE id=%d", (int) $classroom->id));
    }
}
// A reschedule that commits during publication must leave neither a conference row nor a pointer.
$staleRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_classrooms WHERE id=%d", (int) $replacementClassroom));
dzn_snapshot_assert(is_object($staleRow), 'publication probe needs the replacement classroom');
$staleSnapshot = (object) array(
    'id' => (int) $staleRow->id,
    'version' => (int) $staleRow->version,
    'starts_at_utc' => (string) $staleRow->starts_at_utc,
    'ends_at_utc' => (string) $staleRow->ends_at_utc,
    'booking_confirmation_id' => (int) $staleRow->booking_confirmation_id,
    'recording_state' => (string) $staleRow->recording_state,
);
$staleStart = strtotime((string) $staleRow->starts_at_utc . ' UTC');
$staleName = 'conferenceRecords/interleave-probe-' . bin2hex(random_bytes(6));
$staleProvider = array(
    'name' => $staleName,
    'startTime' => gmdate('c', $staleStart - 60),
    'endTime' => gmdate('c', $staleStart + 2100),
);
$pointerBefore = (string) $wpdb->get_var($wpdb->prepare("SELECT conference_record_name FROM {$p}meet_classrooms WHERE id=%d", (int) $staleRow->id));
$staleResult = (new DznSnapshotInterleavingRecordingService())->upsertConferenceRecord($staleSnapshot, $staleProvider);
$staleRowCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_conference_records WHERE conference_record_name=%s", $staleName));
$pointerAfter = (string) $wpdb->get_var($wpdb->prepare("SELECT conference_record_name FROM {$p}meet_classrooms WHERE id=%d", (int) $staleRow->id));
dzn_snapshot_assert($staleResult === null, 'an interleaved reschedule must refuse publication');
dzn_snapshot_assert($staleRowCount === 0, 'an interleaved reschedule must leave no new conference row');
dzn_snapshot_assert($pointerAfter === $pointerBefore, 'an interleaved reschedule must leave the replacement pointer untouched');

// An unreadable audit read during publication defers without writing; a retry can still bind.
$retryName = 'conferenceRecords/retry-probe-' . bin2hex(random_bytes(6));
$retryProvider = array(
    'name' => $retryName,
    'startTime' => gmdate('c', $staleStart - 60),
    'endTime' => gmdate('c', $staleStart + 2100),
);
$retryService = new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingService();
$wpdb->query("RENAME TABLE {$auditTable} TO {$auditProbe}");
$retryFirst = null;
$retryThrew = false;
try {
    $retryFirst = $retryService->upsertConferenceRecord($staleSnapshot, $retryProvider);
} catch (\Throwable $error) {
    $retryThrew = true;
} finally {
    $wpdb->query("RENAME TABLE {$auditProbe} TO {$auditTable}");
}
$retryDeferredRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_conference_records WHERE conference_record_name=%s", $retryName));
dzn_snapshot_assert(!$retryThrew && $retryFirst === null, 'an unreadable audit read during publication must defer without throwing');
dzn_snapshot_assert($retryDeferredRows === 0, 'a deferred publication must not leave a conference row behind');
$retrySecond = $retryService->upsertConferenceRecord($staleSnapshot, $retryProvider);
dzn_snapshot_assert(is_object($retrySecond), 'the same conference must publish on retry after audit recovery');
$retryStamp = $wpdb->get_var($wpdb->prepare("SELECT confirmation_version FROM {$p}meet_conference_records WHERE conference_record_name=%s", $retryName));
dzn_snapshot_assert((int) $retryStamp === 2, 'the recovered retry conference must bind to the current confirmation version');

// The canonical confirmation can advance while the Meet classroom row stays unchanged.
// Publication must lock and validate it inside the transaction for both new and existing rows.
$wpdb->query($wpdb->prepare("UPDATE {$p}booking_request_confirmations SET version=version+1 WHERE id=%d", (int) $staleRow->booking_confirmation_id));
$confirmPointerBefore = (string) $wpdb->get_var($wpdb->prepare("SELECT conference_record_name FROM {$p}meet_classrooms WHERE id=%d", (int) $staleRow->id));
$confirmName = 'conferenceRecords/confirm-race-' . bin2hex(random_bytes(6));
$confirmProvider = array(
    'name' => $confirmName,
    'startTime' => gmdate('c', $staleStart - 60),
    'endTime' => gmdate('c', $staleStart + 2100),
);
$confirmService = new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingService();
$confirmNew = $confirmService->upsertConferenceRecord($staleSnapshot, $confirmProvider, 2);
$confirmExisting = $confirmService->upsertConferenceRecord($staleSnapshot, $retryProvider, 2);
$confirmRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_conference_records WHERE conference_record_name=%s", $confirmName));
$confirmPointerAfter = (string) $wpdb->get_var($wpdb->prepare("SELECT conference_record_name FROM {$p}meet_classrooms WHERE id=%d", (int) $staleRow->id));
dzn_snapshot_assert($confirmNew === null, 'a confirmation version advance must refuse a new publication');
dzn_snapshot_assert($confirmExisting === null, 'a confirmation version advance must refuse an existing conference return');
dzn_snapshot_assert($confirmRows === 0, 'a refused confirmation race must leave no new conference row');
dzn_snapshot_assert($confirmPointerAfter === $confirmPointerBefore, 'a refused confirmation race must leave the pointer untouched');

// A failed selection confirmation read must defer; when the locked read recovers, an existing
// conference stamped for an earlier confirmation version must not be returned.
class DznSnapshotFailOnceRecordingService extends \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingService {
    public int $confirmationReads = 0;
    protected function readConfirmation(int $id, bool $lock = false): ?object {
        $this->confirmationReads++;
        if ($this->confirmationReads === 1) return null;
        return parent::readConfirmation($id, $lock);
    }
}
$staleStampName = 'conferenceRecords/stale-stamp-' . bin2hex(random_bytes(6));
$staleStampProvider = array(
    'name' => $staleStampName,
    'startTime' => gmdate('c', $staleStart - 60),
    'endTime' => gmdate('c', $staleStart + 2100),
);
$staleStampRowId = dzn_snapshot_insert('meet_conference_records', array(
    'uid' => dzn_snapshot_uid('record'),
    'classroom_id' => (int) $staleRow->id,
    'conference_record_name' => $staleStampName,
    'space_name' => (string) $staleRow->space_name,
    'start_time' => gmdate('Y-m-d H:i:s', $staleStart - 60),
    'end_time' => gmdate('Y-m-d H:i:s', $staleStart + 2100),
    'recording_expected' => 0,
    'confirmation_version' => 1,
    'discovered_at' => gmdate('Y-m-d H:i:s'),
    'created_at' => gmdate('Y-m-d H:i:s'),
));
$lockedConfirmationVersion = (int) $wpdb->get_var($wpdb->prepare("SELECT version FROM {$p}booking_request_confirmations WHERE id=%d", (int) $staleRow->booking_confirmation_id));
$failOnce = new DznSnapshotFailOnceRecordingService();
$failService = $failOnce;
$failSelection = $failService->selectRecord(array($staleStampProvider), $staleSnapshot);
$failPointerBefore = (string) $wpdb->get_var($wpdb->prepare("SELECT conference_record_name FROM {$p}meet_classrooms WHERE id=%d", (int) $staleRow->id));
$failPublication = $failService->upsertConferenceRecord($staleSnapshot, $staleStampProvider, $lockedConfirmationVersion);
$failPointerAfter = (string) $wpdb->get_var($wpdb->prepare("SELECT conference_record_name FROM {$p}meet_classrooms WHERE id=%d", (int) $staleRow->id));
$staleStampAfter = (int) $wpdb->get_var($wpdb->prepare("SELECT confirmation_version FROM {$p}meet_conference_records WHERE id=%d", (int) $staleStampRowId));
dzn_snapshot_assert($failSelection === null, 'a failed selection confirmation read must defer instead of using the never-rescheduled path');
dzn_snapshot_assert($failOnce->confirmationReads >= 2, 'the locked confirmation read must run after selection recovers');
dzn_snapshot_assert($failPublication === null, 'a recovered locked read must not return an existing conference stamped for an earlier occurrence');
dzn_snapshot_assert($failPointerAfter === $failPointerBefore, 'a refused stale existing conference must leave the pointer untouched');
dzn_snapshot_assert($staleStampAfter === 1, 'a refused stale existing conference must keep its stored stamp unchanged');

// A failed transaction start must occur before any insert or pointer write.
class DznSnapshotStartFailureRecordingService extends \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingService {
    protected function beginPublication(): void { throw new \RuntimeException('meet_txn_start_failed'); }
}
$startFailureName = 'conferenceRecords/start-failure-' . bin2hex(random_bytes(6));
$startPointerBefore = (string) $wpdb->get_var($wpdb->prepare("SELECT conference_record_name FROM {$p}meet_classrooms WHERE id=%d", (int) $staleRow->id));
$startFailureResult = (new DznSnapshotStartFailureRecordingService())->upsertConferenceRecord($staleSnapshot, array(
    'name' => $startFailureName,
    'startTime' => gmdate('c', $staleStart - 60),
    'endTime' => gmdate('c', $staleStart + 2100),
), 3);
$startFailureRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_conference_records WHERE conference_record_name=%s", $startFailureName));
$startPointerAfter = (string) $wpdb->get_var($wpdb->prepare("SELECT conference_record_name FROM {$p}meet_classrooms WHERE id=%d", (int) $staleRow->id));
dzn_snapshot_assert($startFailureResult === null, 'a failed transaction start must refuse publication');
dzn_snapshot_assert($startFailureRows === 0, 'a failed transaction start must leave no conference row');
dzn_snapshot_assert($startPointerAfter === $startPointerBefore, 'a failed transaction start must leave the pointer untouched');

// Migration 094 rehearsal: an existing schema-61 install must add the nullable stamp
// without losing retained conference rows, and a repeat activation must stay idempotent.
$migrationConferenceId = (int) $wpdb->get_var("SELECT id FROM {$p}meet_conference_records ORDER BY id LIMIT 1");
dzn_snapshot_assert($migrationConferenceId > 0, 'migration rehearsal needs an existing conference row');
$wpdb->query("ALTER TABLE {$p}meet_conference_records DROP COLUMN confirmation_version");
$migrationCompleted = array_values(array_filter((array) get_option('dzn_platform_completed_migrations', array()), static fn($migration): bool => $migration !== '097_meet_conference_occurrence_binding'));
update_option('dzn_platform_completed_migrations', $migrationCompleted, false);
update_option('dzn_platform_schema_version', '61', false);
Migrator::maybe_upgrade();
dzn_snapshot_assert((bool) $wpdb->get_row("SHOW COLUMNS FROM {$p}meet_conference_records LIKE 'confirmation_version'"), 'migration 097 must restore the confirmation stamp column');
dzn_snapshot_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_conference_records WHERE id=%d", $migrationConferenceId)) === 1, 'the existing conference must survive migration 097');
dzn_snapshot_assert($wpdb->get_var($wpdb->prepare("SELECT confirmation_version FROM {$p}meet_conference_records WHERE id=%d", $migrationConferenceId)) === null, 'an existing conference must survive migration 097 unbound');
$migrationCompleted = (array) get_option('dzn_platform_completed_migrations', array());
dzn_snapshot_assert(count(array_keys($migrationCompleted, '097_meet_conference_occurrence_binding', true)) === 1, 'migration 097 must be recorded exactly once');
dzn_snapshot_assert((string) get_option('dzn_platform_schema_version') === '69', 'migration 101 must publish schema 65');
$migrationRowCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}meet_conference_records");
Migrator::maybe_upgrade();
dzn_snapshot_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}meet_conference_records") === $migrationRowCount, 'a repeat activation must not rewrite conference rows');
dzn_snapshot_assert(count(array_keys((array) get_option('dzn_platform_completed_migrations', array()), '097_meet_conference_occurrence_binding', true)) === 1, 'a repeat activation must not duplicate migration 097');

echo "Academy snapshot runtime: PASS\n";
