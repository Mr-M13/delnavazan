<?php
/**
 * Disposable MariaDB/WordPress regression for the Academy atomic rebook.
 *
 * Run inside the offline runtime:
 *   DZN_ACADEMY_REBOOK_RUNTIME=authority wp eval-file platform/tests/academy-rebook-runtime.php
 *
 * Synthetic local data only. The test creates the real catalogue, Student, Teacher and
 * booking chain through the shipped authorities, then drives AcademyIntroCommandService.
 * It proves that a failed replacement leaves the original confirmation, continuation hold
 * and unpaid plan exactly as they were, and that a duplicate/concurrent retry produces at
 * most one replacement.
 */
if (!defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Academy rebook runtime refused.\n");
    exit(1);
}
$stage = (string) (getenv('DZN_REBOOK_STAGE') ?: 'runtime');
$allowedStages = array('runtime', 'concurrency_setup', 'concurrency_worker', 'concurrency_verify');
if (!in_array($stage, $allowedStages, true)) {
    fwrite(STDERR, "Academy rebook runtime stage refused.\n");
    exit(1);
}
if ($stage === 'runtime' && getenv('DZN_ACADEMY_REBOOK_RUNTIME') !== 'authority') {
    fwrite(STDERR, "Academy rebook runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\AcademyIntroCommandService;
use Delnavazan\Platform\Core\Application\AdministratorIntroBookingService;
use Delnavazan\Platform\Core\Application\PostIntroSystemActor;
use Delnavazan\Platform\Core\Application\CanonicalContinuationRule;
use Delnavazan\Platform\Core\Support\Identifier;

// wp eval-file evaluates the file inside a function scope. Publish the fixture context as
// globals so the helper functions and the concurrency worker stages see the same values.
global $wpdb, $p, $now, $suffix;
$p = $wpdb->prefix . 'dzn_';
$now = gmdate('Y-m-d H:i:s');
$suffix = strtolower(wp_generate_password(10, false, false));
wp_set_current_user(1);

function dzn_rebook_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

function dzn_rebook_insert(string $table, array $data): int {
    global $wpdb;
    $ok = $wpdb->insert($wpdb->prefix . 'dzn_' . $table, $data);
    if ($ok === false) throw new RuntimeException('Fixture insert failed for ' . $table . ': ' . $wpdb->last_error);
    return (int) $wpdb->insert_id;
}

function dzn_rebook_uid(string $seed): string {
    return substr(hash('sha256', $seed . ':' . random_int(1, PHP_INT_MAX)), 0, 26);
}

/** @return array{instrument:int,course:int} */
function dzn_rebook_catalogue(string $label): array {
    global $wpdb, $p, $now, $suffix;
    $instrument = dzn_rebook_insert('instruments', array(
        'uid' => Identifier::uid(), 'reference_code' => 'DZN-I-RB-' . strtoupper(substr(md5($label . $suffix), 0, 12)),
        'slug' => 'rebook-runtime-' . strtolower($label) . '-' . $suffix,
        'name_fa' => 'ساز ' . $label, 'name_en' => 'Rebook Runtime ' . $label,
        'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ));
    $course = dzn_rebook_insert('courses', array(
        'uid' => Identifier::uid(), 'reference_code' => 'DZN-C-RB-' . strtoupper(substr(md5($label . $suffix), 0, 12)),
        'instrument_id' => $instrument, 'name_fa' => 'دورهٔ ' . $label, 'name_en' => 'Rebook Runtime ' . $label,
        'course_type' => 'introductory', 'status' => 'active', 'default_duration_minutes' => 30,
        'default_buffer_minutes' => 15, 'created_at' => $now, 'updated_at' => $now,
    ));
    return array('instrument' => $instrument, 'course' => $course);
}

function dzn_rebook_student(string $label): int {
    global $p, $now, $suffix;
    return dzn_rebook_insert('students', array(
        'uid' => Identifier::uid(), 'reference_code' => 'DZN-S-RB-' . strtoupper(substr(md5($label . $suffix), 0, 12)),
        'status' => 'active', 'display_name' => 'Rebook Runtime ' . $label,
        'email' => 'rebook-runtime-' . strtolower($label) . '-' . $suffix . '@example.invalid',
        'phone' => '+61400000000', 'country_code' => 'AU', 'city' => 'Brisbane',
        'timezone' => 'Australia/Brisbane', 'locale' => 'fa_IR', 'calendar_preference' => 'persian',
        'created_at' => $now, 'updated_at' => $now,
    ));
}

/** @return int */
function dzn_rebook_teacher(string $label, int $courseId): int {
    global $p, $now, $suffix;
    $user = wp_insert_user(array(
        'user_login' => 'rebook-runtime-teacher-' . strtolower($label) . '-' . $suffix,
        'user_pass' => wp_generate_password(32, true, true),
        'user_email' => 'rebook-runtime-teacher-' . strtolower($label) . '-' . $suffix . '@example.invalid',
        'role' => 'subscriber', 'display_name' => 'Rebook Runtime Teacher ' . $label,
    ));
    if (is_wp_error($user)) throw new RuntimeException('Runtime Teacher user failed');
    $teacher = dzn_rebook_insert('teachers', array(
        'uid' => Identifier::uid(), 'reference_code' => 'DZN-T-RB-' . strtoupper(substr(md5($label . $suffix), 0, 12)),
        'status' => 'active', 'display_name' => 'Rebook Runtime Teacher ' . $label,
        'english_name' => 'Rebook Runtime Teacher ' . $label,
        'email' => 'rebook-runtime-teacher-' . strtolower($label) . '-' . $suffix . '@example.invalid',
        'timezone' => 'UTC', 'timezone_source' => 'admin_selected', 'locale' => 'fa_IR',
        'calendar_preference' => 'persian', 'wordpress_user_id' => (int) $user,
        'created_at' => $now, 'updated_at' => $now,
    ));
    dzn_rebook_insert('teacher_principal_links', array(
        'teacher_id' => $teacher, 'wordpress_user_id' => (int) $user, 'status' => 'active',
        'linked_at' => $now, 'linked_by' => 1,
    ));
    dzn_rebook_insert('teacher_onboarding_states', array(
        'teacher_id' => $teacher, 'state' => 'active', 'readiness_state' => 'ready',
        'profile_state' => 'complete', 'availability_state' => 'complete',
        'agreement_state' => 'not_required', 'activated_at' => $now, 'version' => 1,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_rebook_insert('teacher_course_eligibilities', array(
        'teacher_id' => $teacher, 'course_id' => $courseId, 'status' => 'active', 'version' => 1,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_rebook_insert('teacher_availability_profiles', array(
        'teacher_id' => $teacher, 'timezone' => 'UTC', 'status' => 'active', 'version' => 1,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    return $teacher;
}

/** @return array{local_date:string,local_start_time:string,timezone:string} */
function dzn_rebook_slot(int $offsetDays, string $time = '10:00'): array {
    $start = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $start = $start->modify('+' . $offsetDays . ' days')->setTime((int) substr($time, 0, 2), (int) substr($time, 3, 2));
    return array(
        'local_date' => $start->format('Y-m-d'),
        'local_start_time' => $start->format('H:i'),
        'timezone' => 'UTC',
    );
}

/** Create one original through the real administrator booking authority. */
function dzn_rebook_original(int $studentId, int $courseId, int $teacherId, array $slot, string $label): array {
    global $p, $now, $suffix;
    $result = (new AdministratorIntroBookingService())->create(
        $studentId,
        $courseId,
        $teacherId,
        $slot,
        array(
            'agreement_channel' => 'phone',
            'agreement_reference' => 'rebook-runtime-agreement-' . $label . '-' . $suffix,
            'agreement_at' => $now,
            'staff_reason' => 'Synthetic rebook runtime original',
            'override_reason_code' => 'operational_exception',
        ),
        'rebook-runtime-original-' . $label . '-' . $suffix,
        true
    );
    $requestId = (int) ($result['request_id'] ?? 0);
    dzn_rebook_assert($requestId > 0, 'Original booking request must be created');
    $confirmation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT * FROM {$p}booking_request_confirmations WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1",
        $requestId
    ));
    dzn_rebook_assert($confirmation !== null, 'Original confirmation must exist');
    return array(
        'request_id' => $requestId,
        'confirmation_id' => (int) $confirmation->id,
        'confirmation_version' => (int) $confirmation->version,
        'delivery_id' => (int) $confirmation->delivery_id,
    );
}

/** Seed one live pending introductory payment link for the original confirmation. */
function dzn_rebook_pending_link(array $original): int {
    global $p, $now;
    $confirmation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT * FROM {$p}booking_request_confirmations WHERE id=%d",
        (int) $original['confirmation_id']
    ));
    $request = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT * FROM {$p}booking_requests WHERE id=%d",
        (int) $original['request_id']
    ));
    dzn_rebook_assert($confirmation !== null && $request !== null, 'A pending intro link needs its original confirmation');
    $existing = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
        "SELECT id FROM {$p}intro_payment_obligations WHERE booking_request_id=%d",
        (int) $original['request_id']
    ));
    if ($existing > 0) return $existing;
    $seed = 'rebook-runtime-link-' . (int) $original['request_id'] . '-' . $now;
    return dzn_rebook_insert('intro_payment_obligations', array(
        'uid' => dzn_rebook_uid('intro-link'), 'reference_code' => 'INTRO-RB-' . strtoupper(substr(hash('sha256', $seed), 0, 12)),
        'reference_digest' => hash('sha256', $seed), 'booking_request_id' => (int) $original['request_id'],
        'confirmation_id' => (int) $original['confirmation_id'], 'student_id' => (int) $request->student_id,
        'teacher_id' => (int) $confirmation->teacher_id, 'course_id' => (int) $request->selected_intro_course_id,
        'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 1200, 'state' => 'pending',
        'provider_key' => 'stripe', 'payment_due_at' => gmdate('Y-m-d H:i:s', time() + 5 * 86400),
        'paid_at' => null, 'failed_at' => null, 'refunded_at' => null, 'failure_reason_code' => null,
        'version' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
}

/** @return array{state:string,version:int} */
function dzn_rebook_confirmation(int $requestId): array {
    global $p;
    $row = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT id,state,version FROM {$p}booking_request_confirmations WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1",
        $requestId
    ));
    return array('state' => (string) ($row->state ?? ''), 'version' => (int) ($row->version ?? 0));
}

function dzn_rebook_count(string $table, string $where, int ...$args): int {
    global $p;
    return (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT COUNT(*) FROM {$p}{$table} WHERE {$where}", ...$args));
}

/**
 * Seed one delivered introduction with a live continuation case, an active hold and an
 * issued unpaid plan, then return every identity the runtime asserts on. The booking,
 * continuation and commercial rows are the real schema; the command under test is real.
 *
 * @return array<string,int>
 */
function dzn_rebook_completed_fixture(int $studentId, int $courseId, int $teacherId): array {
    global $p, $now;
    $start = gmdate('Y-m-d H:i:s', time() - 3 * 86400);
    $end = gmdate('Y-m-d H:i:s', time() - 3 * 86400 + 1800);
    $requestId = dzn_rebook_insert('booking_requests', array(
        'uid' => dzn_rebook_uid('request'), 'reference_code' => 'REQ-RB-' . strtoupper(substr(dzn_rebook_uid('reference'), 0, 12)),
        'student_id' => $studentId, 'requested_instrument_id' => (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d", $courseId)),
        'selected_intro_course_id' => $courseId, 'lifecycle_status' => 'closed', 'resolution_state' => 'teacher_confirmed',
        'retention_due_at' => gmdate('Y-m-d H:i:s', time() + 90 * 86400), 'version' => 2,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    $deliveryId = dzn_rebook_insert('booking_request_teacher_deliveries', array(
        'uid' => dzn_rebook_uid('delivery'), 'booking_request_id' => $requestId, 'requested_time_id' => 0,
        'teacher_id' => $teacherId, 'state' => 'confirmed', 'match_strength' => 'runtime',
        'created_at' => $now, 'updated_at' => $now, 'responded_at' => $now,
    ));
    $confirmationId = dzn_rebook_insert('booking_request_confirmations', array(
        'uid' => dzn_rebook_uid('confirmation'), 'delivery_id' => $deliveryId, 'booking_request_id' => $requestId,
        'requested_time_id' => 0, 'teacher_id' => $teacherId, 'connection_id' => 0, 'state' => 'confirmed', 'version' => 2,
        'starts_at_utc' => $start, 'ends_at_utc' => $end, 'schedule_timezone' => 'UTC',
        'local_wall_date' => substr($start, 0, 10), 'local_wall_time' => substr($start, 11),
        'provider_code' => 'google_calendar', 'provider_event_digest' => hash('sha256', 'rebook-runtime-' . $requestId),
        'failure_reason_code' => null, 'attempt_count' => 0, 'next_attempt_at' => null,
        'confirmed_at' => $now, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
    $outcomeId = dzn_rebook_insert('booking_request_intro_outcomes', array(
        'uid' => dzn_rebook_uid('outcome'), 'booking_request_id' => $requestId, 'confirmation_id' => $confirmationId,
        'teacher_id' => $teacherId, 'student_id' => $studentId, 'outcome' => 'delivered',
        'note' => 'Synthetic delivered introduction for the rebook regression',
        'occurred_at' => $end, 'source' => 'admin', 'recorded_by' => 1, 'recorded_at' => $now, 'created_at' => $now,
    ));
    $lessonId = dzn_rebook_insert('lessons', array(
        'uid' => dzn_rebook_uid('lesson'), 'reference_code' => null, 'student_id' => $studentId,
        'teacher_id' => $teacherId, 'course_id' => $courseId, 'enrolment_id' => null, 'term_id' => null,
        'lesson_type' => 'introductory', 'status' => 'scheduled', 'sequence_number' => null,
        'current_schedule_version_id' => null, 'replacement_for_lesson_id' => null,
        'booking_request_id' => $requestId, 'created_at' => $now, 'updated_at' => $now,
        'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'record_model' => 'legacy_phase1',
        'lifecycle_state' => null, 'canonical_sequence' => null, 'teacher_assignment_id' => null,
    ));
    $scheduleId = dzn_rebook_insert('lesson_schedule_versions', array(
        'lesson_id' => $lessonId, 'version_number' => 1, 'starts_at_utc' => $start, 'ends_at_utc' => $end,
        'schedule_timezone' => 'UTC', 'local_wall_date' => substr($start, 0, 10), 'local_wall_time' => substr($start, 11),
        'reason' => 'rebook runtime fixture', 'changed_by' => 1, 'created_at' => $now, 'superseded_at' => null,
    ));
    $GLOBALS['wpdb']->update($p . 'lessons', array('current_schedule_version_id' => $scheduleId), array('id' => $lessonId));

    $caseId = dzn_rebook_insert('canonical_continuation_cases', array(
        'uid' => dzn_rebook_uid('case'), 'reference_code' => null, 'intro_lesson_id' => $lessonId,
        'intro_schedule_version_id' => $scheduleId, 'intro_starts_at_utc' => $start, 'intro_ends_at_utc' => $end,
        'intro_timezone' => 'UTC', 'intro_local_wall_date' => substr($start, 0, 10), 'intro_local_wall_time' => substr($start, 11),
        'student_id' => $studentId, 'teacher_id' => $teacherId, 'course_id' => $courseId,
        'enrolment_id' => null, 'teacher_assignment_id' => null, 'accepted_service_arrangement_id' => null,
        'rule_version' => CanonicalContinuationRule::RULE_VERSION, 'current_decision' => 'continue_with_teacher',
        'decision_at' => $now, 'case_version' => 1, 'latest_decision_id' => null,
        'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
    $decisionId = dzn_rebook_insert('canonical_continuation_decisions', array(
        'uid' => dzn_rebook_uid('decision'), 'continuation_case_id' => $caseId, 'decision_sequence' => 1,
        'decision' => 'continue_with_teacher', 'source' => 'administrator', 'actor_basis' => 'administrator',
        'actor_user_id' => 1, 'evidence_channel' => 'staff_record',
        'evidence_reference_digest' => hash('sha256', 'rebook-runtime-decision-' . $requestId),
        'evidence_at' => $now, 'occurred_at' => $now, 'recorded_at' => $now, 'created_at' => $now, 'created_by' => 1,
    ));
    $GLOBALS['wpdb']->update($p . 'canonical_continuation_cases', array('latest_decision_id' => $decisionId, 'case_version' => 2), array('id' => $caseId));
    $slotStart = gmdate('Y-m-d H:i:s', time() + 7 * 86400);
    $slotEnd = gmdate('Y-m-d H:i:s', time() + 7 * 86400 + 1800);
    $slotId = dzn_rebook_insert('canonical_continuation_slot_authorities', array(
        'uid' => dzn_rebook_uid('slot'), 'intro_lesson_id' => $lessonId, 'intro_schedule_version_id' => $scheduleId,
        'student_id' => $studentId, 'teacher_id' => $teacherId, 'course_id' => $courseId,
        'schedule_timezone' => 'UTC', 'local_wall_date' => substr($slotStart, 0, 10), 'local_wall_time' => substr($slotStart, 11),
        'starts_at_utc' => $slotStart, 'ends_at_utc' => $slotEnd,
        'occupied_ends_at_utc' => gmdate('Y-m-d H:i:s', strtotime($slotEnd . ' UTC +15 minutes')),
        'duration_minutes' => 30, 'buffer_minutes' => 15, 'authority_basis' => 'administrator_attestation',
        'reason_code' => 'agreed_regular_slot', 'evidence_channel' => 'staff_record',
        'evidence_reference_digest' => hash('sha256', 'rebook-runtime-slot-' . $requestId),
        'evidence_at' => $now, 'rule_version' => CanonicalContinuationRule::RULE_VERSION,
        'recorded_at' => $now, 'recorded_by' => 1,
    ));
    $reservationId = dzn_rebook_insert('canonical_continuation_reservations', array(
        'uid' => dzn_rebook_uid('reservation'), 'continuation_case_id' => $caseId, 'decision_id' => $decisionId,
        'slot_authority_id' => $slotId, 'teacher_id' => $teacherId, 'student_id' => $studentId, 'course_id' => $courseId,
        'source_intro_lesson_id' => $lessonId, 'source_intro_schedule_version_id' => $scheduleId,
        'starts_at_utc' => $slotStart, 'ends_at_utc' => $slotEnd,
        'occupied_ends_at_utc' => gmdate('Y-m-d H:i:s', strtotime($slotEnd . ' UTC +15 minutes')),
        'duration_minutes' => 30, 'buffer_minutes' => 15, 'schedule_timezone' => 'UTC',
        'local_wall_date' => substr($slotStart, 0, 10), 'local_wall_time' => substr($slotStart, 11),
        'reserved_at' => $now, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 30 * 86400), 'state' => 'active',
        'rule_version' => CanonicalContinuationRule::RULE_VERSION, 'reservation_version' => 1,
        'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
    $offerId = dzn_rebook_insert('commercial_offers', array(
        'uid' => dzn_rebook_uid('offer'), 'reference_code' => null, 'beneficiary_student_id' => $studentId,
        'authority_basis' => 'staff_attestation', 'principal_link_id' => null, 'guardian_grant_id' => null,
        'source_kind' => 'continuation_case', 'continuation_case_id' => $caseId, 'intro_lesson_id' => $lessonId,
        'slot_authority_id' => $slotId, 'reservation_id' => $reservationId, 'student_id' => $studentId,
        'teacher_id' => $teacherId, 'course_id' => $courseId, 'product_id' => 0, 'course_price_id' => 0,
        'region_code' => 'AU', 'currency' => 'AUD', 'base_amount_minor' => 360000, 'discount_total_minor' => 0,
        'amount_due_minor' => 360000, 'plan_kind' => 'full', 'committed_sessions' => 12,
        'promotion_id' => null, 'promotion_amount_minor' => null, 'account_adjustment_id' => null,
        'account_adjustment_amount_minor' => null, 'calculation_version' => 'rebook_runtime_v1',
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => hash('sha256', 'rebook-runtime-offer-' . $requestId),
        'evidence_at' => $now, 'issued_at' => $now, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 30 * 86400),
        'state' => 'issued', 'offer_version' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
    dzn_rebook_insert('commercial_offer_obligations', array(
        'uid' => dzn_rebook_uid('obligation'), 'offer_id' => $offerId, 'obligation_sequence' => 1,
        'sessions_from' => 1, 'sessions_to' => 12, 'sessions_covered' => 12, 'amount_minor' => 360000,
        'currency' => 'AUD', 'due_at' => null, 'obligation_reference_digest' => hash('sha256', 'rebook-runtime-obligation-' . $requestId),
        'created_at' => $now, 'created_by' => 1,
    ));
    $prepId = dzn_rebook_insert('post_intro_preparations', array(
        'uid' => dzn_rebook_uid('prep'), 'booking_request_id' => $requestId, 'outcome_id' => $outcomeId,
        'student_id' => $studentId, 'teacher_id' => $teacherId, 'intro_lesson_id' => $lessonId,
        'standard_course_id' => $courseId, 'continuation_case_id' => $caseId, 'slot_authority_id' => $slotId,
        'reservation_id' => $reservationId, 'offer_id' => $offerId, 'offer_uid' => dzn_rebook_uid('offer-uid'),
        'state' => 'prepared', 'prepared_at' => $now, 'last_attempt_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ));
    dzn_rebook_insert('booking_request_student_notifications', array(
        'uid' => dzn_rebook_uid('notification'), 'delivery_id' => $deliveryId, 'confirmation_id' => $confirmationId,
        'notification_kind' => 'post_intro_invitation', 'state' => 'handed_off', 'attempt_count' => 1,
        'next_attempt_at' => null, 'lease_token_digest' => null, 'lease_expires_at' => null,
        'last_error_code' => null, 'handed_off_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ));
    return array(
        'request_id' => $requestId, 'confirmation_id' => $confirmationId, 'lesson_id' => $lessonId,
        'case_id' => $caseId, 'reservation_id' => $reservationId, 'offer_id' => $offerId, 'prep_id' => $prepId,
        'delivery_id' => $deliveryId,
    );
}

/** @return array<string,mixed> */
function dzn_rebook_snapshot(int $requestId, array $fixture): array {
    global $p;
    $confirmation = dzn_rebook_confirmation($requestId);
    $request = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT lifecycle_status,resolution_state FROM {$p}booking_requests WHERE id=%d",
        $requestId
    ));
    $case = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT current_decision,case_version FROM {$p}canonical_continuation_cases WHERE id=%d",
        (int) $fixture['case_id']
    ));
    $reservation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT state FROM {$p}canonical_continuation_reservations WHERE id=%d",
        (int) $fixture['reservation_id']
    ));
    $offer = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT state FROM {$p}commercial_offers WHERE id=%d",
        (int) $fixture['offer_id']
    ));
    $prep = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT state,offer_id FROM {$p}post_intro_preparations WHERE id=%d",
        (int) $fixture['prep_id']
    ));
    $introLink = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT state,version FROM {$p}intro_payment_obligations WHERE booking_request_id=%d",
        $requestId
    ));
    return array(
        'confirmation_state' => $confirmation['state'],
        'confirmation_version' => $confirmation['version'],
        'request_lifecycle' => (string) ($request->lifecycle_status ?? ''),
        'request_resolution' => (string) ($request->resolution_state ?? ''),
        'case_decision' => (string) ($case->current_decision ?? ''),
        'case_version' => (int) ($case->case_version ?? 0),
        'reservation_state' => (string) ($reservation->state ?? ''),
        'offer_state' => (string) ($offer->state ?? ''),
        'prep_state' => (string) ($prep->state ?? ''),
        'prep_offer_id' => (int) ($prep->offer_id ?? 0),
        'intro_link_state' => (string) ($introLink->state ?? ''),
        'intro_link_version' => (int) ($introLink->version ?? 0),
        'notifications' => dzn_rebook_count('booking_request_student_notifications', 'delivery_id=%d', (int) $fixture['delivery_id']),
        'rebook_audits' => dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $requestId),
    );
}

function dzn_rebook_call(int $requestId, int $confirmationId, int $confirmationVersion, int $teacherId, array $slot): array {
    return (new AcademyIntroCommandService())->rebook(
        $requestId,
        $confirmationId,
        $confirmationVersion,
        $teacherId,
        $slot['local_date'],
        $slot['local_start_time'],
        $slot['timezone']
    );
}

$results = array();

if ($stage === 'concurrency_setup') {
    $catalogue = dzn_rebook_catalogue('concurrency');
    $student = dzn_rebook_student('concurrency');
    $teacher = dzn_rebook_teacher('concurrency', $catalogue['course']);
    $original = dzn_rebook_original($student, $catalogue['course'], $teacher, dzn_rebook_slot(3, '09:00'), 'concurrency');
    $target = dzn_rebook_slot(5, '11:00');
    $path = (string) getenv('DZN_REBOOK_CONCURRENCY_FILE');
    dzn_rebook_assert($path !== '', 'Concurrency fixture path required');
    $payload = array(
        'request_id' => $original['request_id'],
        'confirmation_id' => $original['confirmation_id'],
        'confirmation_version' => $original['confirmation_version'],
        'teacher_id' => $teacher,
        'slot' => $target,
    );
    if (function_exists('wp_mkdir_p')) wp_mkdir_p(dirname($path));
    if (file_put_contents($path, (string) wp_json_encode($payload)) === false) throw new RuntimeException('Concurrency fixture write failed');
    echo "REBOOK_CONCURRENCY_READY\n";
    exit(0);
}

if ($stage === 'concurrency_worker') {
    $path = (string) getenv('DZN_REBOOK_CONCURRENCY_FILE');
    $worker = (string) getenv('DZN_REBOOK_WORKER');
    dzn_rebook_assert($path !== '' && $worker !== '', 'Concurrency worker context required');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert(is_array($payload), 'Concurrency fixture unavailable');
    try {
        $result = dzn_rebook_call(
            (int) ($payload['request_id'] ?? 0),
            (int) ($payload['confirmation_id'] ?? 0),
            (int) ($payload['confirmation_version'] ?? 0),
            (int) ($payload['teacher_id'] ?? 0),
            (array) ($payload['slot'] ?? array())
        );
        echo 'REBOOK_RESULT ' . wp_json_encode(array(
            'worker' => $worker,
            'request_id' => (int) ($result['request_id'] ?? 0),
            'idempotent' => !empty($result['idempotent']),
        )) . "\n";
    } catch (Throwable $error) {
        echo 'REBOOK_RESULT ' . wp_json_encode(array(
            'worker' => $worker,
            'request_id' => 0,
            'idempotent' => false,
            'refused' => trim($error->getMessage()),
        )) . "\n";
    }
    exit(0);
}

if ($stage === 'concurrency_verify') {
    $path = (string) getenv('DZN_REBOOK_CONCURRENCY_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert(is_array($payload), 'Concurrency fixture unavailable');
    $requestId = (int) ($payload['request_id'] ?? 0);
    $audits = dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $requestId);
    dzn_rebook_assert($audits === 1, 'Concurrent rebooks must commit exactly one replacement, got ' . $audits);
    $audit = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT safe_detail FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked' LIMIT 1",
        $requestId
    ));
    $detail = json_decode((string) ($audit->safe_detail ?? ''), true);
    $replacement = (int) ($detail['replacement_request_id'] ?? 0);
    dzn_rebook_assert($replacement > 0, 'The one rebook audit must name its replacement');
    dzn_rebook_assert(dzn_rebook_confirmation($requestId)['state'] === 'cancelled', 'The one winner must cancel the original');
    echo "REBOOK_CONCURRENCY_PASS\n";
    exit(0);
}

// ---------------------------------------------------------------- successful live replacement
$catalogue = dzn_rebook_catalogue('success');
$student = dzn_rebook_student('success');
$teacher = dzn_rebook_teacher('success', $catalogue['course']);
$original = dzn_rebook_original($student, $catalogue['course'], $teacher, dzn_rebook_slot(3, '09:00'), 'success');
dzn_rebook_pending_link($original);
$before = dzn_rebook_confirmation($original['request_id']);
$replacement = dzn_rebook_call($original['request_id'], $original['confirmation_id'], $original['confirmation_version'], $teacher, dzn_rebook_slot(4, '10:00'));
$replacementId = (int) ($replacement['request_id'] ?? 0);
dzn_rebook_assert($replacementId > 0 && $replacementId !== $original['request_id'], 'A successful rebook must create a distinct replacement');
dzn_rebook_assert(dzn_rebook_confirmation($original['request_id'])['state'] === 'cancelled', 'The original confirmation must be cancelled');
dzn_rebook_assert(dzn_rebook_confirmation($original['request_id'])['version'] > $before['version'], 'The original confirmation must keep its append-only version history');
dzn_rebook_assert(dzn_rebook_count('booking_request_confirmations', 'booking_request_id=%d', $replacementId) === 1, 'The replacement must own exactly one confirmation');
dzn_rebook_assert(dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $original['request_id']) === 1, 'A successful rebook must write exactly one audit event');
dzn_rebook_assert(dzn_rebook_count('booking_request_student_notifications', 'delivery_id=%d', $original['delivery_id']) > 0, 'The original confirmation notice evidence must remain readable');
dzn_rebook_assert((string) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE booking_request_id=%d", $original['request_id'])) === 'cancelled', 'A successful rebook must close the pending introductory payment link');
$results['success'] = 'PASS';

// ---------------------------------------------------------------- duplicate retry
$duplicate = dzn_rebook_call($original['request_id'], $original['confirmation_id'], $original['confirmation_version'], $teacher, dzn_rebook_slot(4, '10:00'));
dzn_rebook_assert(!empty($duplicate['idempotent']), 'A duplicate retry must replay the committed replacement');
dzn_rebook_assert((int) ($duplicate['request_id'] ?? 0) === $replacementId, 'A duplicate retry must name the same replacement');
dzn_rebook_assert(dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $original['request_id']) === 1, 'A duplicate retry must not add a second audit');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $student) === 2, 'A duplicate retry must not add a second replacement request');
$results['duplicate'] = 'PASS';

// ---------------------------------------------------------------- invalid replacement preserves the original
$invalidCatalogue = dzn_rebook_catalogue('invalid');
$invalidStudent = dzn_rebook_student('invalid');
$invalidTeacher = dzn_rebook_teacher('invalid', $invalidCatalogue['course']);
$invalid = dzn_rebook_original($invalidStudent, $invalidCatalogue['course'], $invalidTeacher, dzn_rebook_slot(3, '09:00'), 'invalid');
dzn_rebook_pending_link($invalid);
$invalidBefore = dzn_rebook_snapshot($invalid['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $invalid['delivery_id']));
$invalidError = null;
try {
    dzn_rebook_call($invalid['request_id'], $invalid['confirmation_id'], $invalid['confirmation_version'], $invalidTeacher, array('local_date' => 'not-a-date', 'local_start_time' => '10:00', 'timezone' => 'UTC'));
} catch (Throwable $error) {
    $invalidError = $error;
}
dzn_rebook_assert($invalidError !== null, 'An invalid replacement must be refused');
$invalidAfter = dzn_rebook_snapshot($invalid['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $invalid['delivery_id']));
dzn_rebook_assert($invalidAfter === $invalidBefore, 'An invalid replacement must leave the original confirmation, request and message evidence unchanged');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $invalidStudent) === 1, 'An invalid replacement must not create a request');
$results['invalid'] = 'PASS';

// ---------------------------------------------------------------- occupied replacement preserves the original
$occupiedCatalogue = dzn_rebook_catalogue('occupied');
$occupiedStudent = dzn_rebook_student('occupied');
$occupiedTeacher = dzn_rebook_teacher('occupied', $occupiedCatalogue['course']);
$occupiedOtherTeacher = dzn_rebook_teacher('occupied-other', $occupiedCatalogue['course']);
$occupied = dzn_rebook_original($occupiedStudent, $occupiedCatalogue['course'], $occupiedTeacher, dzn_rebook_slot(3, '09:00'), 'occupied');
$occupiedSlot = dzn_rebook_slot(5, '12:00');
dzn_rebook_original($occupiedStudent, $occupiedCatalogue['course'], $occupiedOtherTeacher, $occupiedSlot, 'occupied-blocker');
$occupiedBefore = dzn_rebook_snapshot($occupied['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $occupied['delivery_id']));
$occupiedError = null;
try {
    dzn_rebook_call($occupied['request_id'], $occupied['confirmation_id'], $occupied['confirmation_version'], $occupiedTeacher, $occupiedSlot);
} catch (Throwable $error) {
    $occupiedError = $error;
}
dzn_rebook_assert($occupiedError !== null && str_contains($occupiedError->getMessage(), 'slot_conflict'), 'An occupied replacement must be refused as a slot conflict');
$occupiedAfter = dzn_rebook_snapshot($occupied['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $occupied['delivery_id']));
dzn_rebook_assert($occupiedAfter === $occupiedBefore, 'An occupied replacement must leave the original confirmation, request and message evidence unchanged');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $occupiedStudent) === 2, 'An occupied replacement must not create a third request');
$results['occupied'] = 'PASS';

// ---------------------------------------------------------------- completed introduction + unpaid plan
if (getenv('DZN_REBOOK_COMPLETED') === '1') {
    PostIntroSystemActor::provision();
    $completedCatalogue = dzn_rebook_catalogue('completed');
    $completedStudent = dzn_rebook_student('completed');
    $completedTeacher = dzn_rebook_teacher('completed', $completedCatalogue['course']);
    $completed = dzn_rebook_completed_fixture($completedStudent, $completedCatalogue['course'], $completedTeacher);
    $completedBefore = dzn_rebook_snapshot($completed['request_id'], $completed);
    dzn_rebook_assert($completedBefore['case_decision'] === 'continue_with_teacher' && $completedBefore['reservation_state'] === 'active' && $completedBefore['offer_state'] === 'issued' && $completedBefore['prep_state'] === 'prepared', 'The completed fixture must start with a live hold and an issued unpaid plan');
    $completedError = null;
    try {
        dzn_rebook_call($completed['request_id'], $completed['confirmation_id'], 0, $completedTeacher, array('local_date' => 'not-a-date', 'local_start_time' => '10:00', 'timezone' => 'UTC'));
    } catch (Throwable $error) {
        $completedError = $error;
    }
    dzn_rebook_assert($completedError !== null, 'An invalid completed rebook must be refused');
    $completedAfterFailure = dzn_rebook_snapshot($completed['request_id'], $completed);
    dzn_rebook_assert($completedAfterFailure === $completedBefore, 'A failed completed rebook must preserve the continuation decision, the active hold, the issued plan and the message evidence');
    $completedResult = dzn_rebook_call($completed['request_id'], $completed['confirmation_id'], 0, $completedTeacher, dzn_rebook_slot(6, '14:00'));
    dzn_rebook_assert((int) ($completedResult['request_id'] ?? 0) > 0, 'A completed rebook must create the replacement');
    $completedAfter = dzn_rebook_snapshot($completed['request_id'], $completed);
    dzn_rebook_assert($completedAfter['case_decision'] === 'not_continuing', 'A completed rebook must close the continuation through the canonical decision');
    dzn_rebook_assert($completedAfter['reservation_state'] === 'released', 'A completed rebook must release the held slot');
    dzn_rebook_assert($completedAfter['offer_state'] === 'expired', 'A completed rebook must expire the unpaid plan');
    dzn_rebook_assert($completedAfter['prep_state'] === 'expired' && $completedAfter['prep_offer_id'] === 0, 'A completed rebook must close the preparation without a stale offer');
    $results['completed'] = 'PASS';
}

echo 'Academy rebook runtime results: ' . wp_json_encode($results) . "\n";
echo "Academy rebook runtime: PASS\n";
