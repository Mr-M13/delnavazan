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
$allowedStages = array(
    'runtime',
    'concurrency_setup', 'concurrency_worker', 'concurrency_verify',
    'independent_setup', 'independent_worker', 'independent_verify',
    'live_independent_setup', 'live_independent_worker', 'live_independent_verify',
    'payment_race_setup', 'payment_race_rebook', 'payment_race_payment', 'payment_race_verify',
    'rebook_cancel_setup', 'rebook_cancel_cancellation', 'rebook_cancel_rebook', 'rebook_cancel_verify',
    'same_cancel_setup', 'same_cancel_cancellation', 'same_cancel_rebook', 'same_cancel_verify',
    'checkout_provider_regression',
);
if (!in_array($stage, $allowedStages, true)) {
    fwrite(STDERR, "Academy rebook runtime stage refused.\n");
    exit(1);
}
if ($stage === 'runtime' && getenv('DZN_ACADEMY_REBOOK_RUNTIME') !== 'authority') {
    fwrite(STDERR, "Academy rebook runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\AcademyIntroCommandService;
use Delnavazan\Platform\Core\Application\AcademyTabReadService;
use Delnavazan\Platform\Core\Application\AdministratorIntroBookingService;
use Delnavazan\Platform\Core\Application\IntroLessonLifecycleService;
use Delnavazan\Platform\Core\Application\PostIntroSystemActor;
use Delnavazan\Platform\Core\Application\CanonicalContinuationRule;
use Delnavazan\Platform\Core\Application\Finance\Intro\IntroPaymentService;
use Delnavazan\Platform\Core\Support\Identifier;

// wp eval-file evaluates the file inside a function scope. Publish the fixture context as
// globals so the helper functions and the concurrency worker stages see the same values.
global $wpdb, $p, $now, $suffix;
$p = $wpdb->prefix . 'dzn_';
$now = gmdate('Y-m-d H:i:s');
$suffix = strtolower(wp_generate_password(10, false, false));
wp_set_current_user(1);

// Fault injection for the original-side read after the payment/cancellation writes. The
// wrapper in the command service must refuse on the failed statement, and the outer transaction
// must restore every original record instead of leaving a partial closure.
add_filter('query', static function (string $query): string {
    global $wpdb;
    if (($GLOBALS['dzn_rebook_fault'] ?? '') === 'closure_read'
        && str_contains($query, 'booking_request_cancellations WHERE confirmation_id=')) {
        return 'SELECT id FROM ' . $wpdb->prefix . 'dzn_rebook_missing_table WHERE id=1';
    }
    if (($GLOBALS['dzn_rebook_fault'] ?? '') === 'hold_read'
        && str_contains($query, 'canonical_continuation_reservations')
        && str_contains($query, "state='active'")) {
        return 'SELECT id FROM ' . $wpdb->prefix . 'dzn_rebook_missing_table WHERE id=1';
    }
    return $query;
});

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
    $reference = 'DZN-INTRO-' . Identifier::uid();
    return dzn_rebook_insert('intro_payment_obligations', array(
        'uid' => dzn_rebook_uid('intro-link'), 'reference_code' => $reference,
        'reference_digest' => hash('sha256', 'dzn-intro-payment:' . $reference), 'booking_request_id' => (int) $original['request_id'],
        'confirmation_id' => (int) $original['confirmation_id'], 'student_id' => (int) $request->student_id,
        'teacher_id' => (int) $confirmation->teacher_id, 'course_id' => (int) $request->selected_intro_course_id,
        'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 1200, 'state' => 'pending',
        'provider_key' => 'stripe', 'payment_due_at' => gmdate('Y-m-d H:i:s', time() + 5 * 86400),
        'paid_at' => null, 'failed_at' => null, 'refunded_at' => null, 'failure_reason_code' => null,
        'version' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
}

/** The synthetic provider reference used by the injected read-only preflight in this runtime. */
function dzn_rebook_test_reference(): string {
    return 'cs_test_RebookRuntimeSynthetic';
}

/**
 * Seed one active Checkout attempt for a pending original obligation.
 *
 * The provider digest matches the synthetic adapter used by `dzn_rebook_default_preflight()`. The
 * local expiry is deliberately a timestamp only: the preflight must still ask the provider, and the
 * regressions vary this value to prove it never bypasses the guard.
 */
function dzn_rebook_active_session(int $obligationId, int $expiresInSeconds = -60, string $state = 'open'): int {
    global $p, $now;
    $obligation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT * FROM {$p}intro_payment_obligations WHERE id=%d",
        $obligationId
    ));
    dzn_rebook_assert($obligation !== null, 'An active Checkout session needs its obligation');
    $seed = 'rebook-runtime-session-' . $obligationId . '-' . random_int(1, PHP_INT_MAX);
    return dzn_rebook_insert('intro_checkout_sessions', array(
        'uid' => dzn_rebook_uid('intro-session'), 'intro_obligation_id' => $obligationId,
        'student_id' => (int) $obligation->student_id, 'amount_minor' => (int) $obligation->amount_minor,
        'currency' => (string) $obligation->currency, 'state' => $state, 'active_slot' => 1,
        'request_key_digest' => hash('sha256', $seed), 'provider_key' => 'stripe', 'provider_mode' => 'test',
        'provider_reference_digest' => \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference(dzn_rebook_test_reference()),
        'created_at' => $now, 'created_by' => 1,
        'expires_at' => gmdate('Y-m-d H:i:s', time() + $expiresInSeconds),
        'closed_at' => null, 'close_reason' => null,
    ));
}

/** Insert one historical Checkout attempt with an exact synthetic provider reference. */
function dzn_rebook_session_attempt(int $obligationId, string $providerReference, string $state, ?int $activeSlot, string $closeReason = ''): int {
    global $p, $now;
    $obligation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT * FROM {$p}intro_payment_obligations WHERE id=%d",
        $obligationId
    ));
    dzn_rebook_assert($obligation !== null, 'A Checkout attempt needs its obligation');
    $seed = 'rebook-runtime-session-' . $obligationId . '-' . random_int(1, PHP_INT_MAX);
    return dzn_rebook_insert('intro_checkout_sessions', array(
        'uid' => dzn_rebook_uid('intro-session'), 'intro_obligation_id' => $obligationId,
        'student_id' => (int) $obligation->student_id, 'amount_minor' => (int) $obligation->amount_minor,
        'currency' => (string) $obligation->currency, 'state' => $state, 'active_slot' => $activeSlot,
        'request_key_digest' => hash('sha256', $seed), 'provider_key' => 'stripe', 'provider_mode' => 'test',
        'provider_reference_digest' => \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference($providerReference),
        'created_at' => $now, 'created_by' => 1, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
        'closed_at' => $activeSlot === null ? $now : null,
        'close_reason' => $activeSlot === null ? ($closeReason !== '' ? $closeReason : 'retry_superseded') : null,
    ));
}

/** Mark one existing pending obligation as paid, for the paid-original refusal regression. */
function dzn_rebook_paid_link(array $original): int {
    global $p, $now;
    $obligation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT * FROM {$p}intro_payment_obligations WHERE booking_request_id=%d",
        (int) $original['request_id']
    ));
    if (!$obligation) {
        $id = dzn_rebook_pending_link($original);
        $obligation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT * FROM {$p}intro_payment_obligations WHERE id=%d", $id));
    }
    dzn_rebook_assert($obligation !== null, 'A paid original needs its obligation');
    $changed = $GLOBALS['wpdb']->update($p . 'intro_payment_obligations', array(
        'state' => 'paid', 'paid_at' => $now, 'failed_at' => null, 'failure_reason_code' => null,
        'version' => (int) $obligation->version + 1, 'updated_at' => $now, 'updated_by' => 1,
    ), array('id' => (int) $obligation->id, 'version' => (int) $obligation->version));
    dzn_rebook_assert($changed === 1, 'The paid original obligation could not be recorded');
    return (int) $obligation->id;
}

/** Seed one valid active commercial claim protecting the exact target interval. */
function dzn_rebook_commercial_claim(int $studentId, int $teacherId, int $courseId, array $slot): int {
    global $p, $now;
    $local = new DateTimeImmutable($slot['local_date'] . ' ' . $slot['local_start_time'], new DateTimeZone($slot['timezone']));
    $utc = new DateTimeZone('UTC');
    $start = $local->setTimezone($utc)->format('Y-m-d H:i:s');
    $end = $local->modify('+30 minutes')->setTimezone($utc)->format('Y-m-d H:i:s');
    $occupied = $local->modify('+45 minutes')->setTimezone($utc)->format('Y-m-d H:i:s');
    $claimSeed = dzn_rebook_uid('claim-evidence');
    $claimId = dzn_rebook_insert('commercial_capacity_claims', array(
        'uid' => dzn_rebook_uid('claim'), 'reference_code' => null, 'entitlement_id' => null,
        'purchase_id' => null, 'term_id' => null, 'student_id' => $studentId, 'teacher_id' => $teacherId,
        'course_id' => $courseId, 'source_kind' => 'regular_pattern', 'pattern_id' => null,
        'predecessor_reservation_id' => null, 'committed_sessions' => 1, 'interval_count' => 1,
        'state' => 'active', 'release_reason_code' => null, 'established_at' => $now,
        'released_at' => null, 'claim_version' => 1, 'rule_version' => 'rebook_runtime_v1',
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => hash('sha256', 'claim-' . $claimSeed),
        'evidence_at' => $now, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
    dzn_rebook_insert('commercial_capacity_claim_intervals', array(
        'uid' => dzn_rebook_uid('claim-interval'), 'claim_id' => $claimId, 'teacher_id' => $teacherId,
        'interval_sequence' => 1, 'expected_session' => 1, 'starts_at_utc' => $start, 'ends_at_utc' => $end,
        'occupied_ends_at_utc' => $occupied, 'duration_minutes' => 30, 'buffer_minutes' => 15,
        'schedule_timezone' => $slot['timezone'], 'local_wall_date' => $slot['local_date'],
        'local_wall_time' => $slot['local_start_time'] . ':00', 'state' => 'protected',
        'satisfied_lesson_id' => null, 'satisfied_schedule_version_id' => null, 'satisfied_at' => null,
        'released_at' => null, 'interval_version' => 1, 'created_at' => $now, 'created_by' => 1,
        'updated_at' => $now, 'updated_by' => 1,
    ));
    return $claimId;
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
function dzn_rebook_completed_fixture(int $studentId, int $courseId, int $teacherId, bool $breakOccurrence = false): array {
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
    $fixtureRequestedTimeId = 100000000 + $requestId;
    $deliveryId = dzn_rebook_insert('booking_request_teacher_deliveries', array(
        'uid' => dzn_rebook_uid('delivery'), 'booking_request_id' => $requestId, 'requested_time_id' => $fixtureRequestedTimeId,
        'teacher_id' => $teacherId, 'state' => 'confirmed', 'match_strength' => 'runtime',
        'created_at' => $now, 'updated_at' => $now, 'responded_at' => $now,
    ));
    $confirmationId = dzn_rebook_insert('booking_request_confirmations', array(
        'uid' => dzn_rebook_uid('confirmation'), 'delivery_id' => $deliveryId, 'booking_request_id' => $requestId,
        'requested_time_id' => $fixtureRequestedTimeId, 'teacher_id' => $teacherId, 'connection_id' => 0, 'state' => 'confirmed', 'version' => 2,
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
    if ($breakOccurrence) {
        // The continuation authority must refuse this fixture; the rebook must roll back rather
        // than commit a replacement while the original preparation/hold remains intact.
        $GLOBALS['wpdb']->update($p . 'lessons', array('current_schedule_version_id' => 0), array('id' => $lessonId));
    }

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
        'reserved_at' => $now, 'expires_at' => CanonicalContinuationRule::expiresAt($end), 'state' => 'active',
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
        'hold_slot' => array(
            'local_date' => substr($slotStart, 0, 10),
            'local_start_time' => substr($slotStart, 11, 5),
            'timezone' => 'UTC',
        ),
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
        "SELECT state,version,paid_at,refunded_at FROM {$p}intro_payment_obligations WHERE booking_request_id=%d",
        $requestId
    ));
    $session = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT state,active_slot,close_reason FROM {$p}intro_checkout_sessions
          WHERE intro_obligation_id IN (SELECT id FROM {$p}intro_payment_obligations WHERE booking_request_id=%d)
          ORDER BY id DESC LIMIT 1",
        $requestId
    ));
    $delivery = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT state FROM {$p}booking_request_teacher_deliveries WHERE id=%d",
        (int) $fixture['delivery_id']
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
        'intro_link_paid_at' => (string) ($introLink->paid_at ?? ''),
        'intro_link_refunded_at' => (string) ($introLink->refunded_at ?? ''),
        'intro_session_state' => (string) ($session->state ?? ''),
        'intro_session_active' => $session === null ? 0 : (int) ($session->active_slot ?? 0),
        'intro_session_close_reason' => (string) ($session->close_reason ?? ''),
        'delivery_state' => (string) ($delivery->state ?? ''),
        'cancellations' => dzn_rebook_count('booking_request_cancellations', 'booking_request_id=%d', $requestId),
        'retractions' => dzn_rebook_count('booking_request_provider_retraction_jobs', 'confirmation_id=%d', (int) ($fixture['confirmation_id'] ?? 0)),
        'notifications' => dzn_rebook_count('booking_request_student_notifications', 'delivery_id=%d', (int) ($fixture['delivery_id'] ?? 0)),
        'case_override_audits' => dzn_rebook_count('platform_audit_events', "aggregate_type='canonical_continuation' AND aggregate_id=%d AND event_type='canonical_continuation.inconsistent_case_closed'", (int) ($fixture['case_id'] ?? 0)),
        'rebook_audits' => dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $requestId),
    );
}

/** The real preflight with a synthetic read-only provider adapter for this offline runtime. */
function dzn_rebook_default_preflight(array $provider = array('state' => 'expired', 'payment_state' => 'unpaid')): \Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutRebookPreflight {
    return new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutRebookPreflight(
        new \Delnavazan\Platform\Core\Infrastructure\Repository\IntroPaymentRepository(),
        new DznRebookFakeStripe($provider),
        new DznRebookFakeVault(dzn_rebook_test_reference()),
        new DznRebookFakeReferences()
    );
}

function dzn_rebook_call(int $requestId, int $confirmationId, int $confirmationVersion, int $teacherId, array $slot, ?\Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutRebookPreflight $preflight = null): array {
    $preflight ??= dzn_rebook_default_preflight();
    return (new AcademyIntroCommandService(null, $preflight))->rebook(
        $requestId,
        $confirmationId,
        $confirmationVersion,
        $teacherId,
        $slot['local_date'],
        $slot['local_start_time'],
        $slot['timezone']
    );
}

/** Synthetic payment repository for the provider-adapter preflight regression. */
final class DznRebookFakePaymentRepository extends \Delnavazan\Platform\Core\Infrastructure\Repository\IntroPaymentRepository {
    public function __construct(
        private ?object $obligation = null,
        private ?object $session = null,
        private bool $failed = false,
        private array $attempts = array()
    ) {}
    public function obligationByBookingRequest(int $bookingRequestId, bool $lock = false): ?object { return $this->obligation; }
    public function activeSession(int $obligationId, bool $lock = false): ?object { return $this->session; }
    public function checkoutAttemptsForObligation(int $obligationId, bool $lock = false): array {
        if ($this->attempts !== array()) return $this->attempts;
        return $this->session === null ? array() : array($this->session);
    }
    public function lastReadFailed(): bool { return $this->failed; }
}

/** Synthetic provider adapter: records what the preflight did without any network call. */
final class DznRebookFakeStripe {
    public int $retrieveCalls = 0;
    public int $expireCalls = 0;
    /**
     * @param array<string,mixed> $retrieveResult default result
     * @param array<string,array<string,mixed>> $byReference per-reference results
     */
    public function __construct(public array $retrieveResult = array(), private array $byReference = array()) {}
    public function retrieve(string $providerReference): array {
        $this->retrieveCalls++;
        return $this->byReference[$providerReference] ?? $this->retrieveResult;
    }
    public function expire(string $providerReference): array {
        $this->expireCalls++;
        return array('state' => 'expired', 'provider_reference' => $providerReference, 'status' => 'expired', 'reason_code' => null);
    }
}

final class DznRebookFakeVault {
    /** @param string|array<int,string> $providerReference fixed reference or session-id map */
    public function __construct(private string|array $providerReference) {}
    public function open(string $kind, int $mappingId, object|array $row): array {
        $reference = is_array($this->providerReference)
            ? (string) ($this->providerReference[$mappingId] ?? '')
            : $this->providerReference;
        return array('provider_object_reference' => $reference);
    }
}

final class DznRebookFakeReferences {
    public function projectionSecret(string $kind, int $mappingId, bool $lock = false): ?object {
        return (object) array('state' => 'active');
    }
}

$results = array();

if ($stage === 'checkout_provider_regression') {
    $providerReference = 'cs_test_RebookRuntimeSynthetic';
    $digest = \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference($providerReference);
    $obligation = (object) array('id' => 41, 'state' => 'pending', 'paid_at' => null, 'refunded_at' => null);
    $future = '2026-12-13 18:00:00';
    $now = '2026-12-13 12:00:00';
    $session = static function (string $state, string $expiresAt) use ($digest): object {
        return (object) array(
            'id' => 77, 'state' => $state, 'active_slot' => 1, 'expires_at' => $expiresAt,
            'provider_mode' => 'test', 'provider_reference_digest' => $digest,
            'created_at' => '2026-12-13 12:00:00', 'closed_at' => null, 'close_reason' => null,
            'amount_minor' => 1200, 'currency' => 'AUD',
        );
    };
    $preflight = static function (object $session, DznRebookFakeStripe $stripe) use ($obligation, $providerReference): \Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutRebookPreflight {
        return new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutRebookPreflight(
            new DznRebookFakePaymentRepository($obligation, $session),
            $stripe,
            new DznRebookFakeVault($providerReference),
            new DznRebookFakeReferences()
        );
    };

    $openStripe = new DznRebookFakeStripe(array('state' => 'open', 'payment_state' => 'unpaid'));
    $open = $preflight($session('open', $future), $openStripe)->resolve(1, $now);
    dzn_rebook_assert(!$open['eligible'] && $open['reason'] === 'intro_rebook_checkout_active', 'An open hosted Checkout must refuse rebook');
    dzn_rebook_assert($openStripe->retrieveCalls === 1 && $openStripe->expireCalls === 0, 'The preflight must read the provider and never expire it');

    $expiredStripe = new DznRebookFakeStripe(array('state' => 'expired', 'payment_state' => 'unpaid'));
    $expired = $preflight($session('open', $future), $expiredStripe)->resolve(1, $now);
    dzn_rebook_assert($expired['eligible'] && $expired['not_payable'] && $expired['session_id'] === 77, 'Provider expiry must prove the original Checkout is no longer payable');
    dzn_rebook_assert($expiredStripe->expireCalls === 0, 'Provider expiry proof must not call expire()');

    $missingStripe = new DznRebookFakeStripe(array('state' => 'not_found', 'payment_state' => null));
    $missing = $preflight($session('open', $future), $missingStripe)->resolve(1, $now);
    dzn_rebook_assert(!$missing['eligible'] && $missing['reason'] === 'intro_rebook_checkout_unverified' && $missing['proof'] === 'provider_session_not_found', 'A 404 for a previously issued Checkout is not proof that it is expired and unpaid');

    $expiredPaidStripe = new DznRebookFakeStripe(array('state' => 'expired', 'payment_state' => 'paid'));
    $expiredPaid = $preflight($session('open', $future), $expiredPaidStripe)->resolve(1, $now);
    dzn_rebook_assert(!$expiredPaid['eligible'] && $expiredPaid['reason'] === 'intro_rebook_payment_exists', 'An expired provider state with a captured payment must still refuse rebook');

    $paidStripe = new DznRebookFakeStripe(array('state' => 'complete', 'payment_state' => 'paid'));
    $paid = $preflight($session('open', $future), $paidStripe)->resolve(1, $now);
    dzn_rebook_assert(!$paid['eligible'] && $paid['reason'] === 'intro_rebook_payment_exists', 'A provider-captured Checkout must refuse rebook');

    $unavailableStripe = new DznRebookFakeStripe(array('state' => 'unavailable', 'payment_state' => null));
    $unavailable = $preflight($session('open', $future), $unavailableStripe)->resolve(1, $now);
    dzn_rebook_assert(!$unavailable['eligible'] && $unavailable['reason'] === 'intro_rebook_checkout_unverified', 'An unreadable provider status must fail closed');

    $lapsedOpenStripe = new DznRebookFakeStripe(array('state' => 'open', 'payment_state' => 'unpaid'));
    $lapsedOpen = $preflight($session('open', '2026-12-13 11:00:00'), $lapsedOpenStripe)->resolve(1, $now);
    dzn_rebook_assert(!$lapsedOpen['eligible'] && $lapsedOpen['reason'] === 'intro_rebook_checkout_active', 'A locally lapsed open attempt must not bypass the provider guard');
    dzn_rebook_assert($lapsedOpenStripe->retrieveCalls === 1, 'A locally lapsed open attempt must still ask the provider');

    $creatingStripe = new DznRebookFakeStripe(array('state' => 'expired', 'payment_state' => 'unpaid'));
    $creating = $preflight($session('creating', '2026-12-13 11:00:00'), $creatingStripe)->resolve(1, $now);
    dzn_rebook_assert(!$creating['eligible'] && $creating['reason'] === 'intro_rebook_checkout_active' && $creating['proof'] === 'checkout_creation_in_flight', 'An unresolved creating attempt must refuse rebook even after its creation window lapses');
    dzn_rebook_assert($creatingStripe->retrieveCalls === 0, 'An unresolved creating attempt has no provider identity to read');

    $lapsedExpiredStripe = new DznRebookFakeStripe(array('state' => 'expired', 'payment_state' => 'unpaid'));
    $lapsedExpired = $preflight($session('open', '2026-12-13 11:00:00'), $lapsedExpiredStripe)->resolve(1, $now);
    dzn_rebook_assert($lapsedExpired['eligible'] && $lapsedExpired['proof'] === 'all_checkout_attempts_terminal_unpaid', 'A lapsed attempt is allowed only when every provider attempt is terminal and unpaid');
    dzn_rebook_assert($openStripe->expireCalls + $expiredStripe->expireCalls + $missingStripe->expireCalls + $expiredPaidStripe->expireCalls + $paidStripe->expireCalls + $unavailableStripe->expireCalls + $lapsedOpenStripe->expireCalls + $creatingStripe->expireCalls + $lapsedExpiredStripe->expireCalls === 0, 'The rebook preflight must never expire, cancel or otherwise mutate a Checkout at the provider');
    echo "REBOOK_CHECKOUT_PROVIDER_PASS\n";
    exit(0);
}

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

if ($stage === 'independent_setup') {
    PostIntroSystemActor::provision();
    $catalogue = dzn_rebook_catalogue('independent');
    $teacher = dzn_rebook_teacher('independent', $catalogue['course']);
    $target = dzn_rebook_slot(8, '09:00');
    $contenders = array();
    foreach (array(1, 2) as $index) {
        $student = dzn_rebook_student('independent-' . $index);
        $fixture = dzn_rebook_completed_fixture($student, $catalogue['course'], $teacher);
        $before = dzn_rebook_snapshot($fixture['request_id'], $fixture);
        $contenders[] = array(
            'request_id' => $fixture['request_id'],
            'confirmation_id' => $fixture['confirmation_id'],
            'confirmation_version' => 0,
            'teacher_id' => $teacher,
            'slot' => $target,
            'case_id' => $fixture['case_id'],
            'reservation_id' => $fixture['reservation_id'],
            'offer_id' => $fixture['offer_id'],
            'prep_id' => $fixture['prep_id'],
            'delivery_id' => $fixture['delivery_id'],
            'before' => $before,
        );
    }
    $path = (string) getenv('DZN_REBOOK_INDEPENDENT_FILE');
    dzn_rebook_assert($path !== '', 'Independent-contender fixture path required');
    if (function_exists('wp_mkdir_p')) wp_mkdir_p(dirname($path));
    if (file_put_contents($path, (string) wp_json_encode(array('target' => $target, 'contenders' => $contenders))) === false) {
        throw new RuntimeException('Independent-contender fixture write failed');
    }
    echo "REBOOK_INDEPENDENT_READY\n";
    exit(0);
}

if ($stage === 'independent_worker') {
    $path = (string) getenv('DZN_REBOOK_INDEPENDENT_FILE');
    $index = (int) (getenv('DZN_REBOOK_CONTENDER') ?: 0);
    dzn_rebook_assert($path !== '' && in_array($index, array(1, 2), true), 'Independent-contender worker context required');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert(is_array($payload), 'Independent-contender fixture unavailable');
    $contender = (array) (($payload['contenders'] ?? array())[$index - 1] ?? array());
    try {
        $result = dzn_rebook_call(
            (int) ($contender['request_id'] ?? 0),
            (int) ($contender['confirmation_id'] ?? 0),
            (int) ($contender['confirmation_version'] ?? 0),
            (int) ($contender['teacher_id'] ?? 0),
            (array) ($contender['slot'] ?? array())
        );
        echo 'REBOOK_INDEPENDENT_RESULT ' . wp_json_encode(array(
            'contender' => $index,
            'request_id' => (int) ($result['request_id'] ?? 0),
            'idempotent' => !empty($result['idempotent']),
            'projection_state' => (string) ($result['projection_state'] ?? ''),
        )) . "\n";
    } catch (Throwable $error) {
        echo 'REBOOK_INDEPENDENT_RESULT ' . wp_json_encode(array(
            'contender' => $index,
            'request_id' => 0,
            'idempotent' => false,
            'refused' => trim($error->getMessage()),
        )) . "\n";
    }
    exit(0);
}

if ($stage === 'independent_verify') {
    $path = (string) getenv('DZN_REBOOK_INDEPENDENT_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert(is_array($payload), 'Independent-contender fixture unavailable');
    $contenders = (array) ($payload['contenders'] ?? array());
    dzn_rebook_assert(count($contenders) === 2, 'Independent-contender fixture must hold two originals');
    $audits = 0;
    foreach ($contenders as $contender) {
        $audits += dzn_rebook_count(
            'platform_audit_events',
            "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'",
            (int) $contender['request_id']
        );
    }
    dzn_rebook_assert($audits === 1, 'Independent contenders must commit exactly one replacement, got ' . $audits);
    $winner = null;
    $loser = null;
    foreach ($contenders as $contender) {
        $audit = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
            "SELECT safe_detail FROM {$p}platform_audit_events
              WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked' LIMIT 1",
            (int) $contender['request_id']
        ));
        if ($audit) $winner = $contender;
        else $loser = $contender;
    }
    dzn_rebook_assert($winner !== null && $loser !== null, 'Independent contenders must have one winner and one loser');
    $winnerSnapshot = dzn_rebook_snapshot((int) $winner['request_id'], $winner);
    dzn_rebook_assert($winnerSnapshot['case_decision'] === 'not_continuing', 'The winner must close its original continuation');
    dzn_rebook_assert($winnerSnapshot['reservation_state'] === 'released', 'The winner must release the original hold');
    dzn_rebook_assert($winnerSnapshot['offer_state'] === 'expired', 'The winner must expire the original unpaid plan');
    dzn_rebook_assert($winnerSnapshot['prep_state'] === 'expired', 'The winner must close the original preparation');
    dzn_rebook_assert(($winnerSnapshot['case_override_audits'] ?? 0) === 0, 'The winner must close a verified continuation, never an overridden aggregate');
    $winnerAudit = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT safe_detail FROM {$p}platform_audit_events
          WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked' LIMIT 1",
        (int) $winner['request_id']
    ));
    $winnerDetail = json_decode((string) ($winnerAudit->safe_detail ?? ''), true);
    $winnerReplacement = (int) ($winnerDetail['replacement_request_id'] ?? 0);
    dzn_rebook_assert($winnerReplacement > 0 && dzn_rebook_count('booking_request_confirmations', 'booking_request_id=%d', $winnerReplacement) === 1, 'The one winner must have one committed replacement confirmation');
    $loserSnapshot = dzn_rebook_snapshot((int) $loser['request_id'], $loser);
    dzn_rebook_assert($loserSnapshot['case_decision'] === 'continue_with_teacher' && $loserSnapshot['reservation_state'] === 'active', 'The losing contender must preserve the original continuation and hold');
    dzn_rebook_assert($loserSnapshot['offer_state'] === 'issued' && $loserSnapshot['prep_state'] === 'prepared' && $loserSnapshot['prep_offer_id'] === (int) $loser['offer_id'], 'The losing contender must preserve the original unpaid plan and preparation');
    dzn_rebook_assert(($loser['before'] ?? array()) === $loserSnapshot, 'The losing contender must preserve every original record, notice and retraction state');
    dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=(SELECT student_id FROM ' . $p . 'booking_requests WHERE id=%d)', (int) $loser['request_id']) === 1, 'The losing contender must not create a replacement');
    echo "REBOOK_INDEPENDENT_PASS\n";
    exit(0);
}

if ($stage === 'live_independent_setup') {
    $catalogue = dzn_rebook_catalogue('live-independent');
    $teacher = dzn_rebook_teacher('live-independent', $catalogue['course']);
    $target = dzn_rebook_slot(5, '11:00');
    $contenders = array();
    foreach (array(1, 2) as $index) {
        $student = dzn_rebook_student('live-independent-' . $index);
        $original = dzn_rebook_original($student, $catalogue['course'], $teacher, dzn_rebook_slot(3, $index === 1 ? '09:00' : '10:00'), 'live-independent-' . $index);
        $obligationId = dzn_rebook_pending_link($original);
        dzn_rebook_active_session($obligationId);
        $before = dzn_rebook_snapshot($original['request_id'], array(
            'case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0,
            'delivery_id' => $original['delivery_id'], 'confirmation_id' => $original['confirmation_id'],
        ));
        $contenders[] = array(
            'request_id' => $original['request_id'], 'confirmation_id' => $original['confirmation_id'],
            'confirmation_version' => $original['confirmation_version'], 'teacher_id' => $teacher,
            'slot' => $target, 'student_id' => $student, 'delivery_id' => $original['delivery_id'], 'before' => $before,
        );
    }
    dzn_rebook_assert($contenders[0]['request_id'] !== $contenders[1]['request_id'], 'Live independent contenders must own distinct original requests');
    $path = (string) getenv('DZN_REBOOK_LIVE_INDEPENDENT_FILE');
    dzn_rebook_assert($path !== '', 'Live independent fixture path required');
    if (function_exists('wp_mkdir_p')) wp_mkdir_p(dirname($path));
    foreach (array('.ready-1', '.ready-2', '.entered-1', '.entered-2') as $marker) @unlink($path . $marker);
    if (file_put_contents($path, (string) wp_json_encode(array('contenders' => $contenders))) === false) {
        throw new RuntimeException('Live independent fixture write failed');
    }
    echo "REBOOK_LIVE_INDEPENDENT_READY\n";
    exit(0);
}

if ($stage === 'live_independent_worker') {
    $path = (string) getenv('DZN_REBOOK_LIVE_INDEPENDENT_FILE');
    $index = (int) (getenv('DZN_REBOOK_CONTENDER') ?: 0);
    dzn_rebook_assert($path !== '' && in_array($index, array(1, 2), true), 'Live independent worker context required');
    $payload = json_decode((string) file_get_contents($path), true);
    $contender = (array) (($payload['contenders'] ?? array())[$index - 1] ?? array());
    // Deterministic two-connection start: both workers write their readiness marker, then wait
    // until the other connection has arrived before entering the command. The command records
    // that each transaction actually started, so the verifier proves the contested path was hit.
    if (file_put_contents($path . '.ready-' . $index, '1') === false) throw new RuntimeException('Live contender barrier write failed');
    $deadline = microtime(true) + 15;
    while ((!is_file($path . '.ready-1') || !is_file($path . '.ready-2')) && microtime(true) < $deadline) {
        usleep(50000);
    }
    dzn_rebook_assert(is_file($path . '.ready-1') && is_file($path . '.ready-2'), 'Both live contenders must reach the start barrier');
    add_action('dzn_academy_rebook_transaction_started', static function (int $requestId, int $teacherId) use ($path, $index): void {
        @file_put_contents($path . '.entered-' . $index, (string) $requestId);
    }, 10, 2);
    try {
        $result = dzn_rebook_call(
            (int) ($contender['request_id'] ?? 0), (int) ($contender['confirmation_id'] ?? 0),
            (int) ($contender['confirmation_version'] ?? 0), (int) ($contender['teacher_id'] ?? 0),
            (array) ($contender['slot'] ?? array())
        );
        echo 'REBOOK_LIVE_INDEPENDENT_RESULT ' . wp_json_encode(array(
            'contender' => $index, 'request_id' => (int) ($result['request_id'] ?? 0),
            'projection_state' => (string) ($result['projection_state'] ?? ''),
        )) . "\n";
    } catch (Throwable $error) {
        echo 'REBOOK_LIVE_INDEPENDENT_RESULT ' . wp_json_encode(array(
            'contender' => $index, 'request_id' => 0, 'refused' => trim($error->getMessage()),
        )) . "\n";
    }
    exit(0);
}

if ($stage === 'live_independent_verify') {
    $path = (string) getenv('DZN_REBOOK_LIVE_INDEPENDENT_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    $contenders = (array) ($payload['contenders'] ?? array());
    dzn_rebook_assert(count($contenders) === 2, 'Live independent fixture must hold two originals');
    dzn_rebook_assert(is_file($path . '.ready-1') && is_file($path . '.ready-2'), 'Both live contenders must pass the start barrier');
    dzn_rebook_assert(is_file($path . '.entered-1') && is_file($path . '.entered-2'), 'Both live contenders must enter their rebook transactions');
    $audits = 0;
    foreach ($contenders as $contender) {
        $audits += dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", (int) $contender['request_id']);
    }
    dzn_rebook_assert($audits === 1, 'Live independent contenders must commit exactly one replacement, got ' . $audits);
    $winner = null;
    $loser = null;
    foreach ($contenders as $contender) {
        $audit = $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
            "SELECT id FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked' LIMIT 1",
            (int) $contender['request_id']
        ));
        if ($audit !== null) $winner = $contender;
        else $loser = $contender;
    }
    dzn_rebook_assert($winner !== null && $loser !== null, 'Live independent contenders must have one winner and one loser');
    $winnerSnapshot = dzn_rebook_snapshot((int) $winner['request_id'], array(
        'case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0,
        'delivery_id' => (int) $winner['delivery_id'], 'confirmation_id' => (int) $winner['confirmation_id'],
    ));
    dzn_rebook_assert($winnerSnapshot['confirmation_state'] === 'cancelled' && $winnerSnapshot['intro_link_state'] === 'cancelled', 'The live winner must cancel the original confirmation and payment link');
    dzn_rebook_assert($winnerSnapshot['intro_session_state'] === 'expired' && $winnerSnapshot['intro_session_active'] === 0, 'The live winner must close the original Checkout session with expired');
    dzn_rebook_assert($winnerSnapshot['cancellations'] >= 1 && $winnerSnapshot['retractions'] >= 1, 'The live winner must commit the normal cancellation notices and retraction job');
    $loserSnapshot = dzn_rebook_snapshot((int) $loser['request_id'], array(
        'case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0,
        'delivery_id' => (int) $loser['delivery_id'], 'confirmation_id' => (int) $loser['confirmation_id'],
    ));
    $liveBefore = (array) ($loser['before'] ?? array());
    if ($liveBefore !== $loserSnapshot) {
        $diff = array();
        foreach ($liveBefore as $key => $value) {
            if (($loserSnapshot[$key] ?? null) !== $value) $diff[$key] = array('before' => $value, 'after' => $loserSnapshot[$key] ?? null);
        }
        throw new RuntimeException('The live loser must preserve its confirmation, payment session, notices and retraction state: ' . wp_json_encode($diff));
    }
    dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', (int) $loser['student_id']) === 1, 'The live loser must not create a replacement');
    echo "REBOOK_LIVE_INDEPENDENT_PASS\n";
    exit(0);
}

if ($stage === 'rebook_cancel_setup') {
    $catalogue = dzn_rebook_catalogue('rebook-vs-cancel');
    $teacher = dzn_rebook_teacher('rebook-vs-cancel', $catalogue['course']);
    $cancelStudent = dzn_rebook_student('rebook-vs-cancel-a');
    $cancelOriginal = dzn_rebook_original($cancelStudent, $catalogue['course'], $teacher, dzn_rebook_slot(3, '09:00'), 'rebook-vs-cancel-a');
    $rebookStudent = dzn_rebook_student('rebook-vs-cancel-b');
    $rebookOriginal = dzn_rebook_original($rebookStudent, $catalogue['course'], $teacher, dzn_rebook_slot(3, '10:00'), 'rebook-vs-cancel-b');
    $rebookObligation = dzn_rebook_pending_link($rebookOriginal);
    dzn_rebook_active_session($rebookObligation);
    $target = dzn_rebook_slot(5, '12:00');
    $blockerStudent = dzn_rebook_student('rebook-vs-cancel-blocker');
    $blockerOriginal = dzn_rebook_original($blockerStudent, $catalogue['course'], $teacher, $target, 'rebook-vs-cancel-blocker');
    $before = dzn_rebook_snapshot($rebookOriginal['request_id'], array(
        'case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0,
        'delivery_id' => $rebookOriginal['delivery_id'],
    ));
    $path = (string) getenv('DZN_REBOOK_CANCEL_FILE');
    dzn_rebook_assert($path !== '', 'Rebook-versus-cancellation fixture path required');
    if (function_exists('wp_mkdir_p')) wp_mkdir_p(dirname($path));
    foreach (array('.cancel-held', '.rebook-reaching') as $marker) @unlink($path . $marker);
    if (file_put_contents($path, (string) wp_json_encode(array(
        'cancellation' => array(
            'request_id' => $cancelOriginal['request_id'], 'confirmation_id' => $cancelOriginal['confirmation_id'],
            'confirmation_version' => $cancelOriginal['confirmation_version'], 'teacher_id' => $teacher,
        ),
        'rebook' => array(
            'request_id' => $rebookOriginal['request_id'], 'confirmation_id' => $rebookOriginal['confirmation_id'],
            'confirmation_version' => $rebookOriginal['confirmation_version'], 'teacher_id' => $teacher,
            'slot' => $target, 'student_id' => $rebookStudent, 'delivery_id' => $rebookOriginal['delivery_id'],
            'before' => $before,
        ),
        'blocker' => array('request_id' => $blockerOriginal['request_id'], 'confirmation_id' => $blockerOriginal['confirmation_id']),
    ))) === false) throw new RuntimeException('Rebook-versus-cancellation fixture write failed');
    echo "REBOOK_CANCEL_READY\n";
    exit(0);
}

if ($stage === 'rebook_cancel_cancellation') {
    $path = (string) getenv('DZN_REBOOK_CANCEL_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert($path !== '' && is_array($payload), 'Rebook-versus-cancellation fixture unavailable');
    $cancellation = (array) ($payload['cancellation'] ?? array());
    // Hold the Teacher root while the competing rebook reaches it, then let the cancellation
    // commit. The rebook is blocked on this root before it can touch the original rows.
    add_action('dzn_intro_cancellation_teacher_root_held', static function (int $requestId, int $teacherId) use ($path): void {
        if (file_put_contents($path . '.cancel-held', (string) $requestId) === false) throw new RuntimeException('Cancellation lock marker write failed');
        $deadline = microtime(true) + 15;
        while (!is_file($path . '.rebook-reaching') && microtime(true) < $deadline) usleep(50000);
        if (!is_file($path . '.rebook-reaching')) throw new RuntimeException('The competing rebook never reached the Teacher lock');
        usleep(300000);
    }, 10, 2);
    try {
        $result = (new IntroLessonLifecycleService())->cancel(
            (int) ($cancellation['request_id'] ?? 0),
            'admin',
            'operational_change',
            'academy-rebook-cancel-race:' . (int) ($cancellation['request_id'] ?? 0),
            (int) ($cancellation['confirmation_id'] ?? 0),
            (int) ($cancellation['confirmation_version'] ?? 0)
        );
        echo 'REBOOK_CANCEL_RESULT ' . wp_json_encode(array('actor' => 'cancellation', 'state' => (string) ($result['state'] ?? ''), 'confirmation_id' => (int) ($result['confirmation_id'] ?? 0))) . "\n";
    } catch (Throwable $error) {
        echo 'REBOOK_CANCEL_RESULT ' . wp_json_encode(array('actor' => 'cancellation', 'state' => 'refused', 'refused' => trim($error->getMessage()))) . "\n";
    }
    exit(0);
}

if ($stage === 'rebook_cancel_rebook') {
    $path = (string) getenv('DZN_REBOOK_CANCEL_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert($path !== '' && is_array($payload), 'Rebook-versus-cancellation fixture unavailable');
    $rebook = (array) ($payload['rebook'] ?? array());
    add_action('dzn_academy_rebook_teacher_lock_waiting', static function (int $requestId, string $teacherIds) use ($path): void {
        if (file_put_contents($path . '.rebook-reaching', (string) $requestId) === false) throw new RuntimeException('Rebook lock marker write failed');
    }, 10, 2);
    try {
        $result = dzn_rebook_call(
            (int) ($rebook['request_id'] ?? 0), (int) ($rebook['confirmation_id'] ?? 0),
            (int) ($rebook['confirmation_version'] ?? 0), (int) ($rebook['teacher_id'] ?? 0),
            (array) ($rebook['slot'] ?? array())
        );
        echo 'REBOOK_CANCEL_RESULT ' . wp_json_encode(array('actor' => 'rebook', 'request_id' => (int) ($result['request_id'] ?? 0))) . "\n";
    } catch (Throwable $error) {
        echo 'REBOOK_CANCEL_RESULT ' . wp_json_encode(array('actor' => 'rebook', 'request_id' => 0, 'refused' => trim($error->getMessage()))) . "\n";
    }
    exit(0);
}

if ($stage === 'rebook_cancel_verify') {
    $path = (string) getenv('DZN_REBOOK_CANCEL_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert($path !== '' && is_array($payload), 'Rebook-versus-cancellation fixture unavailable');
    dzn_rebook_assert(is_file($path . '.cancel-held') && is_file($path . '.rebook-reaching'), 'The rebook must reach the Teacher lock while cancellation holds it');
    $cancellation = (array) ($payload['cancellation'] ?? array());
    $rebook = (array) ($payload['rebook'] ?? array());
    $blocker = (array) ($payload['blocker'] ?? array());
    dzn_rebook_assert(dzn_rebook_count('booking_request_cancellations', 'booking_request_id=%d', (int) $cancellation['request_id']) === 1, 'The cancellation must be the one committed command');
    $cancelled = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT state,version FROM {$p}booking_request_confirmations WHERE id=%d",
        (int) $cancellation['confirmation_id']
    ));
    dzn_rebook_assert($cancelled !== null && (string) $cancelled->state === 'cancelled', 'The cancellation must commit its original closure');
    dzn_rebook_assert(dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", (int) $rebook['request_id']) === 0, 'The losing rebook must not commit a replacement audit');
    $after = dzn_rebook_snapshot((int) $rebook['request_id'], array(
        'case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0,
        'delivery_id' => (int) $rebook['delivery_id'],
    ));
    dzn_rebook_assert($after === (array) ($rebook['before'] ?? array()), 'The losing rebook must leave every original record, notice and retraction state untouched');
    dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', (int) $rebook['student_id']) === 1, 'The losing rebook must not create a replacement');
    $blocked = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT state FROM {$p}booking_request_confirmations WHERE id=%d",
        (int) $blocker['confirmation_id']
    ));
    dzn_rebook_assert($blocked !== null && (string) $blocked->state !== 'cancelled', 'The persistent target blocker must remain in place');
    echo "REBOOK_CANCEL_PASS\n";
    exit(0);
}

if ($stage === 'same_cancel_setup') {
    $catalogue = dzn_rebook_catalogue('same-rebook-cancel');
    $student = dzn_rebook_student('same-rebook-cancel');
    $teacher = dzn_rebook_teacher('same-rebook-cancel', $catalogue['course']);
    $original = dzn_rebook_original($student, $catalogue['course'], $teacher, dzn_rebook_slot(3, '09:00'), 'same-rebook-cancel');
    $obligationId = dzn_rebook_pending_link($original);
    $sessionId = dzn_rebook_active_session($obligationId);
    $target = dzn_rebook_slot(4, '10:00');
    $path = (string) getenv('DZN_REBOOK_SAME_CANCEL_FILE');
    dzn_rebook_assert($path !== '', 'Same-original cancellation fixture path required');
    if (function_exists('wp_mkdir_p')) wp_mkdir_p(dirname($path));
    foreach (array('.cancel-held', '.rebook-waiting') as $marker) @unlink($path . $marker);
    $before = array(
        'obligation' => (array) $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT state,version FROM {$p}intro_payment_obligations WHERE id=%d", $obligationId)),
        'session' => (array) $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT state,active_slot,close_reason FROM {$p}intro_checkout_sessions WHERE id=%d", $sessionId)),
    );
    if (file_put_contents($path, (string) wp_json_encode(array(
        'request_id' => $original['request_id'], 'confirmation_id' => $original['confirmation_id'],
        'confirmation_version' => $original['confirmation_version'], 'teacher_id' => $teacher,
        'student_id' => $student, 'delivery_id' => $original['delivery_id'], 'slot' => $target,
        'obligation_id' => $obligationId, 'session_id' => $sessionId, 'before' => $before,
    ))) === false) throw new RuntimeException('Same-original cancellation fixture write failed');
    echo "REBOOK_SAME_CANCEL_READY\n";
    exit(0);
}

if ($stage === 'same_cancel_cancellation') {
    $path = (string) getenv('DZN_REBOOK_SAME_CANCEL_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert($path !== '' && is_array($payload), 'Same-original cancellation fixture unavailable');
    add_action('dzn_intro_cancellation_teacher_root_held', static function (int $requestId, int $teacherId) use ($path): void {
        if (file_put_contents($path . '.cancel-held', (string) $requestId) === false) throw new RuntimeException('Same-original cancellation marker write failed');
        $deadline = microtime(true) + 15;
        while (!is_file($path . '.rebook-waiting') && microtime(true) < $deadline) usleep(50000);
        if (!is_file($path . '.rebook-waiting')) throw new RuntimeException('The same-original rebook never reached the Student root');
        usleep(300000);
    }, 10, 2);
    try {
        $result = (new IntroLessonLifecycleService())->cancel(
            (int) ($payload['request_id'] ?? 0), 'admin', 'operational_change',
            'academy-rebook-same-cancel:' . (int) ($payload['request_id'] ?? 0),
            (int) ($payload['confirmation_id'] ?? 0), (int) ($payload['confirmation_version'] ?? 0)
        );
        echo 'REBOOK_SAME_CANCEL_RESULT ' . wp_json_encode(array('actor' => 'cancellation', 'state' => (string) ($result['state'] ?? ''))) . "\n";
    } catch (Throwable $error) {
        echo 'REBOOK_SAME_CANCEL_RESULT ' . wp_json_encode(array('actor' => 'cancellation', 'state' => 'refused', 'refused' => trim($error->getMessage()))) . "\n";
    }
    exit(0);
}

if ($stage === 'same_cancel_rebook') {
    $path = (string) getenv('DZN_REBOOK_SAME_CANCEL_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert($path !== '' && is_array($payload), 'Same-original cancellation fixture unavailable');
    add_action('dzn_academy_rebook_root_waiting', static function (int $requestId, int $studentId) use ($path): void {
        if (file_put_contents($path . '.rebook-waiting', (string) $requestId) === false) throw new RuntimeException('Same-original rebook marker write failed');
    }, 10, 2);
    try {
        $result = dzn_rebook_call(
            (int) ($payload['request_id'] ?? 0), (int) ($payload['confirmation_id'] ?? 0),
            (int) ($payload['confirmation_version'] ?? 0), (int) ($payload['teacher_id'] ?? 0),
            (array) ($payload['slot'] ?? array())
        );
        echo 'REBOOK_SAME_CANCEL_RESULT ' . wp_json_encode(array('actor' => 'rebook', 'request_id' => (int) ($result['request_id'] ?? 0))) . "\n";
    } catch (Throwable $error) {
        echo 'REBOOK_SAME_CANCEL_RESULT ' . wp_json_encode(array('actor' => 'rebook', 'request_id' => 0, 'refused' => trim($error->getMessage()))) . "\n";
    }
    exit(0);
}

if ($stage === 'same_cancel_verify') {
    $path = (string) getenv('DZN_REBOOK_SAME_CANCEL_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert($path !== '' && is_array($payload), 'Same-original cancellation fixture unavailable');
    dzn_rebook_assert(is_file($path . '.cancel-held') && is_file($path . '.rebook-waiting'), 'The same-original rebook must contend behind the cancellation roots');
    $requestId = (int) $payload['request_id'];
    $confirmationId = (int) $payload['confirmation_id'];
    $deliveryId = (int) $payload['delivery_id'];
    $studentId = (int) $payload['student_id'];
    $cancelled = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT state FROM {$p}booking_request_confirmations WHERE id=%d", $confirmationId));
    dzn_rebook_assert($cancelled !== null && (string) $cancelled->state === 'cancelled', 'The cancellation must be the one committed outcome for the same original');
    dzn_rebook_assert(dzn_rebook_count('booking_request_cancellations', 'booking_request_id=%d', $requestId) === 1, 'The same original must have exactly one cancellation row');
    dzn_rebook_assert(dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $requestId) === 0, 'The losing same-original rebook must not commit a replacement audit');
    dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $studentId) === 1, 'The losing same-original rebook must not create a replacement request');
    dzn_rebook_assert(dzn_rebook_count('booking_request_student_notifications', "delivery_id=%d AND notification_kind='cancelled'", $deliveryId) === 0, 'The retired Student cancellation notice must not be queued');
    dzn_rebook_assert(dzn_rebook_count('booking_request_student_notifications', "delivery_id=%d AND notification_kind='cancelled_teacher'", $deliveryId) === 1, 'The cancellation must queue exactly one Teacher cancellation notice');
    dzn_rebook_assert(dzn_rebook_count('booking_request_provider_retraction_jobs', 'confirmation_id=%d', $confirmationId) <= 1, 'The same original must not accumulate duplicate retraction jobs');
    $beforeObligation = (array) ($payload['before']['obligation'] ?? array());
    $beforeSession = (array) ($payload['before']['session'] ?? array());
    $obligation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT state,version,failure_reason_code FROM {$p}intro_payment_obligations WHERE id=%d", (int) $payload['obligation_id']));
    $session = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT state,active_slot,close_reason FROM {$p}intro_checkout_sessions WHERE id=%d", (int) $payload['session_id']));
    dzn_rebook_assert($obligation !== null && (string) $obligation->state === 'cancelled'
        && (string) $obligation->failure_reason_code === 'intro_booking_cancelled'
        && (int) $obligation->version === (int) ($beforeObligation['version'] ?? 0) + 1,
        'The committed cancellation must close the pending introductory payment obligation exactly once with its stable closure reason');
    dzn_rebook_assert($session !== null && (string) $session->state === 'expired'
        && $session->active_slot === null && (string) $session->close_reason === 'intro_booking_cancelled',
        'The committed cancellation must close the active Checkout attempt exactly once; the losing rebook must not mutate it further');
    dzn_rebook_assert(dzn_rebook_count('booking_request_confirmations', 'booking_request_id=%d', $requestId) === 1,
        'The losing rebook must not create a replacement confirmation for the same original');
    echo "REBOOK_SAME_CANCEL_PASS\n";
    exit(0);
}

if ($stage === 'payment_race_setup') {
    $catalogue = dzn_rebook_catalogue('payment-race');
    $student = dzn_rebook_student('payment-race');
    $teacher = dzn_rebook_teacher('payment-race', $catalogue['course']);
    $original = dzn_rebook_original($student, $catalogue['course'], $teacher, dzn_rebook_slot(3, '09:00'), 'payment-race');
    $obligationId = dzn_rebook_pending_link($original);
    dzn_rebook_active_session($obligationId);
    $obligation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT * FROM {$p}intro_payment_obligations WHERE id=%d", $obligationId));
    dzn_rebook_assert($obligation !== null, 'Payment race obligation required');
    $path = (string) getenv('DZN_REBOOK_PAYMENT_RACE_FILE');
    dzn_rebook_assert($path !== '', 'Payment race fixture path required');
    if (function_exists('wp_mkdir_p')) wp_mkdir_p(dirname($path));
    $payload = array(
        'request_id' => $original['request_id'], 'confirmation_id' => $original['confirmation_id'],
        'confirmation_version' => $original['confirmation_version'], 'teacher_id' => $teacher,
        'slot' => dzn_rebook_slot(4, '10:00'), 'student_id' => $student,
        'obligation_id' => $obligationId, 'reference' => (string) $obligation->reference_code,
        'amount_minor' => (int) $obligation->amount_minor, 'currency' => (string) $obligation->currency,
    );
    if (file_put_contents($path, (string) wp_json_encode($payload)) === false) throw new RuntimeException('Payment race fixture write failed');
    echo "REBOOK_PAYMENT_RACE_READY\n";
    exit(0);
}

if ($stage === 'payment_race_rebook' || $stage === 'payment_race_payment') {
    $path = (string) getenv('DZN_REBOOK_PAYMENT_RACE_FILE');
    dzn_rebook_assert($path !== '', 'Payment race context required');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert(is_array($payload), 'Payment race fixture unavailable');
    if ($stage === 'payment_race_rebook') {
        try {
            $result = dzn_rebook_call((int) $payload['request_id'], (int) $payload['confirmation_id'], (int) $payload['confirmation_version'], (int) $payload['teacher_id'], (array) $payload['slot']);
            echo 'REBOOK_PAYMENT_RACE_RESULT ' . wp_json_encode(array('actor' => 'rebook', 'request_id' => (int) ($result['request_id'] ?? 0))) . "\n";
        } catch (Throwable $error) {
            echo 'REBOOK_PAYMENT_RACE_RESULT ' . wp_json_encode(array('actor' => 'rebook', 'request_id' => 0, 'refused' => trim($error->getMessage()))) . "\n";
        }
    } else {
        $result = (new IntroPaymentService())->recordProviderEvent(array(
            'reference' => (string) $payload['reference'], 'provider_key' => 'stripe', 'provider_mode' => 'test',
            'event_reference' => 'evt_RBPAY' . strtoupper(bin2hex(random_bytes(8))),
            'event_kind' => 'payment_succeeded', 'amount_minor' => (int) $payload['amount_minor'],
            'currency' => (string) $payload['currency'], 'provider_occurred_at' => $now,
        ));
        echo 'REBOOK_PAYMENT_RACE_RESULT ' . wp_json_encode(array('actor' => 'payment', 'accepted' => !empty($result['accepted']), 'reason' => (string) ($result['reason'] ?? ''))) . "\n";
    }
    exit(0);
}

if ($stage === 'payment_race_verify') {
    $path = (string) getenv('DZN_REBOOK_PAYMENT_RACE_FILE');
    $payload = json_decode((string) file_get_contents($path), true);
    dzn_rebook_assert(is_array($payload), 'Payment race fixture unavailable');
    $requestId = (int) $payload['request_id'];
    $obligationId = (int) $payload['obligation_id'];
    $audits = dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $requestId);
    $obligationState = (string) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE id=%d", $obligationId));
    $event = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT result_state,reason_code FROM {$p}intro_payment_events WHERE intro_obligation_id=%d ORDER BY id DESC LIMIT 1", $obligationId));
    dzn_rebook_assert($event !== null, 'The payment race must record the provider event decision');
    if ($audits === 1) {
        dzn_rebook_assert($obligationState === 'cancelled', 'The rebook winner must leave the original payment obligation cancelled');
        dzn_rebook_assert((string) $event->result_state === 'rejected' && (string) $event->reason_code === 'intro_payment_state_conflict', 'A payment losing to rebook must be rejected through the existing reconciliation path');
        dzn_rebook_assert(dzn_rebook_confirmation($requestId)['state'] === 'cancelled', 'The rebook winner must cancel the original confirmation');
        dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', (int) $payload['student_id']) === 2, 'The rebook winner must create exactly one replacement');
    } else {
        dzn_rebook_assert($audits === 0, 'The payment-versus-rebook race must have one committed outcome');
        dzn_rebook_assert($obligationState === 'paid', 'The payment winner must leave the original obligation paid');
        dzn_rebook_assert((string) $event->result_state === 'accepted', 'The payment winner must accept the provider event');
        dzn_rebook_assert(dzn_rebook_confirmation($requestId)['state'] !== 'cancelled', 'The payment winner must preserve the original confirmation');
        dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', (int) $payload['student_id']) === 1, 'The payment winner must not create a replacement');
    }
    echo "REBOOK_PAYMENT_RACE_PASS\n";
    exit(0);
}

// ---------------------------------------------------------------- successful live replacement
$catalogue = dzn_rebook_catalogue('success');
$student = dzn_rebook_student('success');
$teacher = dzn_rebook_teacher('success', $catalogue['course']);
$original = dzn_rebook_original($student, $catalogue['course'], $teacher, dzn_rebook_slot(3, '09:00'), 'success');
$obligationId = dzn_rebook_pending_link($original);
dzn_rebook_active_session($obligationId);
$before = dzn_rebook_confirmation($original['request_id']);
$replacement = dzn_rebook_call($original['request_id'], $original['confirmation_id'], $original['confirmation_version'], $teacher, dzn_rebook_slot(4, '10:00'));
$replacementId = (int) ($replacement['request_id'] ?? 0);
dzn_rebook_assert($replacementId > 0 && $replacementId !== $original['request_id'], 'A successful rebook must create a distinct replacement');
dzn_rebook_assert(dzn_rebook_confirmation($original['request_id'])['state'] === 'cancelled', 'The original confirmation must be cancelled');
dzn_rebook_assert(dzn_rebook_confirmation($original['request_id'])['version'] > $before['version'], 'The original confirmation must keep its append-only version history');
dzn_rebook_assert(dzn_rebook_count('booking_request_confirmations', 'booking_request_id=%d', $replacementId) === 1, 'The replacement must own exactly one confirmation');
dzn_rebook_assert(dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $original['request_id']) === 1, 'A successful rebook must write exactly one audit event');
dzn_rebook_assert(dzn_rebook_count('booking_request_student_notifications', 'delivery_id=%d', $original['delivery_id']) > 0, 'The original confirmation notice evidence must remain readable');
$originalObligation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT * FROM {$p}intro_payment_obligations WHERE booking_request_id=%d", $original['request_id']));
dzn_rebook_assert($originalObligation !== null && (string) $originalObligation->state === 'cancelled', 'A successful rebook must close the pending introductory payment link');
$closedSession = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT * FROM {$p}intro_checkout_sessions WHERE intro_obligation_id=%d ORDER BY id DESC LIMIT 1", $obligationId));
dzn_rebook_assert($closedSession !== null && (string) $closedSession->state === 'expired' && $closedSession->active_slot === null && (string) $closedSession->close_reason === 'superseded_by_rebook', 'An active Checkout session must close with the supported expired terminal transition');
dzn_rebook_assert(in_array((string) ($replacement['projection_state'] ?? ''), array('confirmed', 'retryable', 'awaiting_conference'), true), 'The rebook result must report its actual projection state');
dzn_rebook_assert(!empty($replacement['projection_attempted']), 'A projectable free replacement must be projected after commit');
// A late capture against the closed obligation must be rejected and reconciled, not applied.
$late = (new IntroPaymentService())->recordProviderEvent(array(
    'reference' => (string) $originalObligation->reference_code,
    'provider_key' => 'stripe', 'provider_mode' => 'test',
    'event_reference' => 'evt_RB' . strtoupper(bin2hex(random_bytes(8))),
    'event_kind' => 'payment_succeeded', 'amount_minor' => (int) $originalObligation->amount_minor,
    'currency' => (string) $originalObligation->currency, 'provider_occurred_at' => $now,
));
dzn_rebook_assert(!$late['accepted'] && (string) ($late['reason'] ?? '') === 'intro_payment_state_conflict', 'A late capture against a rebooked original must be rejected by the existing reconciliation path');
dzn_rebook_assert((string) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE id=%d", $obligationId)) === 'cancelled', 'A late capture must not move the closed obligation');
$results['success'] = 'PASS';

// ---------------------------------------------------------------- duplicate retry
$duplicate = dzn_rebook_call($original['request_id'], $original['confirmation_id'], $original['confirmation_version'], $teacher, dzn_rebook_slot(4, '10:00'));
dzn_rebook_assert(!empty($duplicate['idempotent']), 'A duplicate retry must replay the committed replacement');
dzn_rebook_assert((int) ($duplicate['request_id'] ?? 0) === $replacementId, 'A duplicate retry must name the same replacement');
dzn_rebook_assert(dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $original['request_id']) === 1, 'A duplicate retry must not add a second audit');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $student) === 2, 'A duplicate retry must not add a second replacement request');
$results['duplicate'] = 'PASS';

// ---------------------------------------------------------------- a different second replacement is refused
$differentError = null;
try {
    dzn_rebook_call($original['request_id'], $original['confirmation_id'], $original['confirmation_version'], $teacher, dzn_rebook_slot(5, '11:00'));
} catch (Throwable $error) {
    $differentError = $error;
}
dzn_rebook_assert($differentError !== null && trim($differentError->getMessage()) === 'intro_rebook_already_replaced', 'A different second replacement for the same original must be refused');
dzn_rebook_assert(dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $original['request_id']) === 1, 'A different replacement attempt must not add an audit');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $student) === 2, 'A different replacement attempt must not add a request');
$results['different_replacement'] = 'PASS';

// ---------------------------------------------------------------- paid original refuses rebook
$paidCatalogue = dzn_rebook_catalogue('paid-original');
$paidStudent = dzn_rebook_student('paid-original');
$paidTeacher = dzn_rebook_teacher('paid-original', $paidCatalogue['course']);
$paidOriginal = dzn_rebook_original($paidStudent, $paidCatalogue['course'], $paidTeacher, dzn_rebook_slot(3, '09:00'), 'paid-original');
dzn_rebook_pending_link($paidOriginal);
dzn_rebook_paid_link($paidOriginal);
$paidBefore = dzn_rebook_snapshot($paidOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $paidOriginal['delivery_id']));
$paidError = null;
try {
    dzn_rebook_call($paidOriginal['request_id'], $paidOriginal['confirmation_id'], $paidOriginal['confirmation_version'], $paidTeacher, dzn_rebook_slot(4, '10:00'));
} catch (Throwable $error) {
    $paidError = $error;
}
dzn_rebook_assert($paidError !== null && trim($paidError->getMessage()) === 'intro_rebook_payment_exists', 'A paid original must refuse rebook');
$paidAfter = dzn_rebook_snapshot($paidOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $paidOriginal['delivery_id']));
dzn_rebook_assert($paidAfter === $paidBefore, 'A paid-original refusal must not mutate the confirmation, obligation, session or notices');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $paidStudent) === 1, 'A paid-original refusal must not create a request');
$results['paid_original'] = 'PASS';

// ---------------------------------------------------------------- stale confirmation/version submission
$staleCatalogue = dzn_rebook_catalogue('stale');
$staleStudent = dzn_rebook_student('stale');
$staleTeacher = dzn_rebook_teacher('stale', $staleCatalogue['course']);
$stale = dzn_rebook_original($staleStudent, $staleCatalogue['course'], $staleTeacher, dzn_rebook_slot(3, '09:00'), 'stale');
$staleObligation = dzn_rebook_pending_link($stale);
dzn_rebook_active_session($staleObligation);
$staleBefore = dzn_rebook_snapshot($stale['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $stale['delivery_id']));
$staleError = null;
try {
    dzn_rebook_call($stale['request_id'], $stale['confirmation_id'], (int) $stale['confirmation_version'] + 1, $staleTeacher, dzn_rebook_slot(4, '10:00'));
} catch (Throwable $error) {
    $staleError = $error;
}
dzn_rebook_assert($staleError !== null, 'A stale confirmation version must be refused');
$staleAfter = dzn_rebook_snapshot($stale['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $stale['delivery_id']));
dzn_rebook_assert($staleAfter === $staleBefore, 'A stale version must roll back the payment close and leave every original record intact');
$results['stale_version'] = 'PASS';

// ---------------------------------------------------------------- an open hosted Checkout refuses rebook
$openCatalogue = dzn_rebook_catalogue('open-checkout');
$openStudent = dzn_rebook_student('open-checkout');
$openTeacher = dzn_rebook_teacher('open-checkout', $openCatalogue['course']);
$openOriginal = dzn_rebook_original($openStudent, $openCatalogue['course'], $openTeacher, dzn_rebook_slot(3, '09:00'), 'open-checkout');
$openObligation = dzn_rebook_pending_link($openOriginal);
dzn_rebook_active_session($openObligation, 3600);
$openBefore = dzn_rebook_snapshot($openOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $openOriginal['delivery_id']));
$openError = null;
try {
    dzn_rebook_call($openOriginal['request_id'], $openOriginal['confirmation_id'], $openOriginal['confirmation_version'], $openTeacher, dzn_rebook_slot(4, '10:00'), dzn_rebook_default_preflight(array('state' => 'open', 'payment_state' => 'unpaid')));
} catch (Throwable $error) {
    $openError = $error;
}
dzn_rebook_assert($openError !== null && trim($openError->getMessage()) === 'intro_rebook_checkout_active', 'An open hosted Checkout must refuse rebook');
$openAfter = dzn_rebook_snapshot($openOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $openOriginal['delivery_id']));
dzn_rebook_assert($openAfter === $openBefore, 'An open Checkout refusal must leave the session, obligation, confirmation and notices untouched');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $openStudent) === 1, 'An open Checkout refusal must not create a replacement');
$results['open_checkout'] = 'PASS';

// ---------------------------------------------------------------- lapsed creating attempt refuses
$creatingCatalogue = dzn_rebook_catalogue('creating-checkout');
$creatingStudent = dzn_rebook_student('creating-checkout');
$creatingTeacher = dzn_rebook_teacher('creating-checkout', $creatingCatalogue['course']);
$creatingOriginal = dzn_rebook_original($creatingStudent, $creatingCatalogue['course'], $creatingTeacher, dzn_rebook_slot(3, '09:00'), 'creating-checkout');
$creatingObligation = dzn_rebook_pending_link($creatingOriginal);
dzn_rebook_active_session($creatingObligation, -3600, 'creating');
$creatingBefore = dzn_rebook_snapshot($creatingOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $creatingOriginal['delivery_id']));
$creatingError = null;
try {
    dzn_rebook_call($creatingOriginal['request_id'], $creatingOriginal['confirmation_id'], $creatingOriginal['confirmation_version'], $creatingTeacher, dzn_rebook_slot(4, '10:00'), dzn_rebook_default_preflight(array('state' => 'expired', 'payment_state' => 'unpaid')));
} catch (Throwable $error) {
    $creatingError = $error;
}
dzn_rebook_assert($creatingError !== null && trim($creatingError->getMessage()) === 'intro_rebook_checkout_active', 'A lapsed creating Checkout attempt must refuse rebook without a provider identity');
$creatingAfter = dzn_rebook_snapshot($creatingOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $creatingOriginal['delivery_id']));
dzn_rebook_assert($creatingAfter === $creatingBefore, 'A lapsed creating attempt must leave the session, obligation, confirmation and notices untouched');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $creatingStudent) === 1, 'A lapsed creating attempt must not create a replacement');
$results['lapsed_creating'] = 'PASS';

// ---------------------------------------------------------------- captured payment before expiry + delayed webhook
$capturedCatalogue = dzn_rebook_catalogue('captured-payment');
$capturedStudent = dzn_rebook_student('captured-payment');
$capturedTeacher = dzn_rebook_teacher('captured-payment', $capturedCatalogue['course']);
$capturedOriginal = dzn_rebook_original($capturedStudent, $capturedCatalogue['course'], $capturedTeacher, dzn_rebook_slot(3, '09:00'), 'captured-payment');
$capturedObligationId = dzn_rebook_pending_link($capturedOriginal);
dzn_rebook_active_session($capturedObligationId, 3600);
$capturedBefore = dzn_rebook_snapshot($capturedOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $capturedOriginal['delivery_id']));
$capturedError = null;
try {
    dzn_rebook_call($capturedOriginal['request_id'], $capturedOriginal['confirmation_id'], $capturedOriginal['confirmation_version'], $capturedTeacher, dzn_rebook_slot(4, '10:00'), dzn_rebook_default_preflight(array('state' => 'complete', 'payment_state' => 'paid')));
} catch (Throwable $error) {
    $capturedError = $error;
}
dzn_rebook_assert($capturedError !== null && trim($capturedError->getMessage()) === 'intro_rebook_payment_exists', 'A captured payment before local expiry must refuse rebook');
$capturedAfter = dzn_rebook_snapshot($capturedOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $capturedOriginal['delivery_id']));
dzn_rebook_assert($capturedAfter === $capturedBefore, 'A captured payment refusal must leave the session, obligation, confirmation and notices untouched');
$capturedObligation = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT * FROM {$p}intro_payment_obligations WHERE id=%d", $capturedObligationId));
dzn_rebook_assert($capturedObligation !== null, 'The captured payment regression needs its obligation');
try {
    (new IntroPaymentService())->recordProviderEvent(array(
        'reference' => (string) $capturedObligation->reference_code,
        'provider_key' => 'stripe', 'provider_mode' => 'test',
        'event_reference' => 'evt_RB' . strtoupper(bin2hex(random_bytes(8))),
        'event_kind' => 'payment_succeeded',
        'amount_minor' => (int) $capturedObligation->amount_minor,
        'currency' => (string) $capturedObligation->currency,
        'provider_occurred_at' => $now,
    ));
} catch (Throwable $delayedWebhookError) {
    // The provider event is committed before any projection attempt; the database assertions below
    // prove the delayed webhook still settled even if a post-commit projector retry failed.
}
$capturedEvent = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
    "SELECT result_state,reason_code FROM {$p}intro_payment_events WHERE intro_obligation_id=%d ORDER BY id DESC LIMIT 1",
    $capturedObligationId
));
dzn_rebook_assert($capturedEvent !== null && (string) $capturedEvent->result_state === 'accepted', 'The delayed webhook after the rebook refusal must still record the captured payment');
dzn_rebook_assert((string) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE id=%d", $capturedObligationId)) === 'paid', 'The delayed webhook must still settle the original obligation');
$results['captured_before_expiry'] = 'PASS';

// ---------------------------------------------------------------- historical Checkout attempt captured before its delayed webhook
$historyCatalogue = dzn_rebook_catalogue('historical-checkout');
$historyStudent = dzn_rebook_student('historical-checkout');
$historyTeacher = dzn_rebook_teacher('historical-checkout', $historyCatalogue['course']);
$historyOriginal = dzn_rebook_original($historyStudent, $historyCatalogue['course'], $historyTeacher, dzn_rebook_slot(3, '09:00'), 'historical-checkout');
$historyObligation = dzn_rebook_pending_link($historyOriginal);
$oldReference = 'cs_test_RebookRuntimeOld' . strtoupper(bin2hex(random_bytes(3)));
$newReference = 'cs_test_RebookRuntimeNew' . strtoupper(bin2hex(random_bytes(3)));
$oldSession = dzn_rebook_session_attempt($historyObligation, $oldReference, 'expired', null, 'retry_superseded');
$newSession = dzn_rebook_session_attempt($historyObligation, $newReference, 'open', 1);
$historyBefore = dzn_rebook_snapshot($historyOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $historyOriginal['delivery_id']));
$oldBefore = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT state,active_slot,close_reason,closed_at FROM {$p}intro_checkout_sessions WHERE id=%d", $oldSession));
$historyPreflight = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutRebookPreflight(
    new \Delnavazan\Platform\Core\Infrastructure\Repository\IntroPaymentRepository(),
    new DznRebookFakeStripe(array(), array(
        $oldReference => array('state' => 'complete', 'payment_state' => 'paid'),
        $newReference => array('state' => 'expired', 'payment_state' => 'unpaid'),
    )),
    new DznRebookFakeVault(array($oldSession => $oldReference, $newSession => $newReference)),
    new DznRebookFakeReferences()
);
$historyError = null;
try {
    dzn_rebook_call($historyOriginal['request_id'], $historyOriginal['confirmation_id'], $historyOriginal['confirmation_version'], $historyTeacher, dzn_rebook_slot(4, '10:00'), $historyPreflight);
} catch (Throwable $error) {
    $historyError = $error;
}
dzn_rebook_assert($historyError !== null && trim($historyError->getMessage()) === 'intro_rebook_payment_exists', 'A captured historical Checkout attempt must refuse rebook even after a retry closed it locally');
$oldAfter = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT state,active_slot,close_reason,closed_at FROM {$p}intro_checkout_sessions WHERE id=%d", $oldSession));
dzn_rebook_assert((array) $oldAfter === (array) $oldBefore, 'The locally closed historical attempt must remain untouched');
$historyAfter = dzn_rebook_snapshot($historyOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $historyOriginal['delivery_id']));
dzn_rebook_assert($historyAfter === $historyBefore, 'A captured historical Checkout refusal must leave the obligation, active attempt, confirmation and notices untouched');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $historyStudent) === 1, 'A captured historical Checkout refusal must not create a replacement');
$historyObligationRow = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT * FROM {$p}intro_payment_obligations WHERE id=%d", $historyObligation));
try {
    (new IntroPaymentService())->recordProviderEvent(array(
        'reference' => (string) $historyObligationRow->reference_code,
        'provider_key' => 'stripe', 'provider_mode' => 'test',
        'event_reference' => 'evt_RBH' . strtoupper(bin2hex(random_bytes(8))),
        'event_kind' => 'payment_succeeded', 'amount_minor' => (int) $historyObligationRow->amount_minor,
        'currency' => (string) $historyObligationRow->currency, 'provider_occurred_at' => $now,
    ));
} catch (Throwable $historyWebhookError) {
    // Committed before the post-commit projection attempt; state is checked below.
}
$historyEvent = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT result_state FROM {$p}intro_payment_events WHERE intro_obligation_id=%d ORDER BY id DESC LIMIT 1", $historyObligation));
dzn_rebook_assert($historyEvent !== null && (string) $historyEvent->result_state === 'accepted', 'The delayed historical capture must still be recorded after the rebook refusal');
dzn_rebook_assert((string) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE id=%d", $historyObligation)) === 'paid', 'The delayed historical capture must still settle the obligation');
$results['historical_checkout_capture'] = 'PASS';

// ---------------------------------------------------------------- historical attempt returns 404 while the newer attempt is expired
$notFoundCatalogue = dzn_rebook_catalogue('historical-not-found');
$notFoundStudent = dzn_rebook_student('historical-not-found');
$notFoundTeacher = dzn_rebook_teacher('historical-not-found', $notFoundCatalogue['course']);
$notFoundOriginal = dzn_rebook_original($notFoundStudent, $notFoundCatalogue['course'], $notFoundTeacher, dzn_rebook_slot(3, '09:00'), 'historical-not-found');
$notFoundObligation = dzn_rebook_pending_link($notFoundOriginal);
$oldNotFoundReference = 'cs_test_RebookRuntimeMissing' . strtoupper(bin2hex(random_bytes(3)));
$newExpiredReference = 'cs_test_RebookRuntimeExpired' . strtoupper(bin2hex(random_bytes(3)));
$oldNotFoundSession = dzn_rebook_session_attempt($notFoundObligation, $oldNotFoundReference, 'expired', null, 'retry_superseded');
$newExpiredSession = dzn_rebook_session_attempt($notFoundObligation, $newExpiredReference, 'open', 1);
$notFoundBefore = dzn_rebook_snapshot($notFoundOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $notFoundOriginal['delivery_id']));
$oldNotFoundBefore = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT state,active_slot,close_reason,closed_at FROM {$p}intro_checkout_sessions WHERE id=%d", $oldNotFoundSession));
$notFoundPreflight = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutRebookPreflight(
    new \Delnavazan\Platform\Core\Infrastructure\Repository\IntroPaymentRepository(),
    new DznRebookFakeStripe(array(), array(
        $oldNotFoundReference => array('state' => 'not_found', 'payment_state' => null),
        $newExpiredReference => array('state' => 'expired', 'payment_state' => 'unpaid'),
    )),
    new DznRebookFakeVault(array($oldNotFoundSession => $oldNotFoundReference, $newExpiredSession => $newExpiredReference)),
    new DznRebookFakeReferences()
);
$notFoundError = null;
try {
    dzn_rebook_call($notFoundOriginal['request_id'], $notFoundOriginal['confirmation_id'], $notFoundOriginal['confirmation_version'], $notFoundTeacher, dzn_rebook_slot(4, '10:00'), $notFoundPreflight);
} catch (Throwable $error) {
    $notFoundError = $error;
}
dzn_rebook_assert($notFoundError !== null && trim($notFoundError->getMessage()) === 'intro_rebook_checkout_unverified', 'A 404 for an older locally closed attempt must refuse rebook even when the newer attempt is expired');
$oldNotFoundAfter = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT state,active_slot,close_reason,closed_at FROM {$p}intro_checkout_sessions WHERE id=%d", $oldNotFoundSession));
dzn_rebook_assert((array) $oldNotFoundAfter === (array) $oldNotFoundBefore, 'The 404 historical attempt must remain untouched');
$notFoundAfter = dzn_rebook_snapshot($notFoundOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $notFoundOriginal['delivery_id']));
dzn_rebook_assert($notFoundAfter === $notFoundBefore, 'A 404 historical attempt refusal must preserve the original booking and payment records');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $notFoundStudent) === 1, 'A 404 historical attempt refusal must create no replacement');
dzn_rebook_assert(dzn_rebook_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rebooked'", $notFoundOriginal['request_id']) === 0, 'A 404 historical attempt refusal must create no rebook audit');
$results['historical_checkout_not_found'] = 'PASS';

// ---------------------------------------------------------------- obligation-locked attempt history re-verification
$recheckCatalogue = dzn_rebook_catalogue('checkout-recheck');
$recheckStudent = dzn_rebook_student('checkout-recheck');
$recheckTeacher = dzn_rebook_teacher('checkout-recheck', $recheckCatalogue['course']);
$recheckOriginal = dzn_rebook_original($recheckStudent, $recheckCatalogue['course'], $recheckTeacher, dzn_rebook_slot(3, '09:00'), 'checkout-recheck');
$recheckObligation = dzn_rebook_pending_link($recheckOriginal);
$recheckSession = dzn_rebook_active_session($recheckObligation);
$recheckProof = dzn_rebook_default_preflight()->resolve($recheckOriginal['request_id'], $now);
dzn_rebook_assert(!empty($recheckProof['eligible']) && !empty($recheckProof['history_digest']), 'The attempt-history recheck needs an eligible provider proof');
$GLOBALS['wpdb']->update($p . 'intro_checkout_sessions', array(
    'state' => 'expired', 'active_slot' => null, 'closed_at' => $now, 'close_reason' => 'retry_superseded',
), array('id' => $recheckSession));
$recheckBefore = dzn_rebook_snapshot($recheckOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $recheckOriginal['delivery_id']));
$recheckRepository = new \Delnavazan\Platform\Core\Infrastructure\Repository\IntroPaymentRepository();
$recheckRepository->begin();
$recheckError = null;
try {
    (new IntroPaymentService($recheckRepository))->closeForRebookWithinTransaction($recheckOriginal['request_id'], 'superseded_by_rebook', $now, $recheckProof);
} catch (Throwable $error) {
    $recheckError = $error;
} finally {
    $recheckRepository->rollback();
}
dzn_rebook_assert($recheckError !== null && trim($recheckError->getMessage()) === 'intro_rebook_checkout_history_changed', 'A changed attempt history must invalidate the preflight under the obligation lock');
$recheckAfter = dzn_rebook_snapshot($recheckOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $recheckOriginal['delivery_id']));
dzn_rebook_assert($recheckAfter === $recheckBefore, 'A failed attempt-history recheck must not close or mutate any original payment state');
$results['checkout_history_recheck'] = 'PASS';

// ---------------------------------------------------------------- proved provider expiry + rejected replacement
$proofCatalogue = dzn_rebook_catalogue('checkout-proof');
$proofStudent = dzn_rebook_student('checkout-proof');
$proofTeacher = dzn_rebook_teacher('checkout-proof', $proofCatalogue['course']);
$proofOriginal = dzn_rebook_original($proofStudent, $proofCatalogue['course'], $proofTeacher, dzn_rebook_slot(3, '09:00'), 'checkout-proof');
$proofObligation = dzn_rebook_pending_link($proofOriginal);
$proofSession = dzn_rebook_active_session($proofObligation, 3600);
$proofTarget = dzn_rebook_slot(5, '12:00');
$proofBlockerStudent = dzn_rebook_student('checkout-proof-blocker');
dzn_rebook_original($proofBlockerStudent, $proofCatalogue['course'], $proofTeacher, $proofTarget, 'checkout-proof-blocker');
$proofBefore = dzn_rebook_snapshot($proofOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $proofOriginal['delivery_id']));
$proofReference = 'cs_test_RebookRuntimeProof' . strtoupper(bin2hex(random_bytes(4)));
$GLOBALS['wpdb']->update($p . 'intro_checkout_sessions', array(
    'provider_reference_digest' => \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference($proofReference),
), array('id' => $proofSession));
$proofStripe = new DznRebookFakeStripe(array('state' => 'expired', 'payment_state' => 'unpaid'));
$proofPreflight = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutRebookPreflight(
    new \Delnavazan\Platform\Core\Infrastructure\Repository\IntroPaymentRepository(),
    $proofStripe,
    new DznRebookFakeVault($proofReference),
    new DznRebookFakeReferences()
);
$proofError = null;
try {
    dzn_rebook_call($proofOriginal['request_id'], $proofOriginal['confirmation_id'], $proofOriginal['confirmation_version'], $proofTeacher, $proofTarget, $proofPreflight);
} catch (Throwable $error) {
    $proofError = $error;
}
dzn_rebook_assert($proofError !== null, 'A replacement rejected after provider expiry proof must refuse the rebook');
dzn_rebook_assert($proofStripe->retrieveCalls === 1, 'The real preflight must prove the session through the provider adapter');
dzn_rebook_assert($proofStripe->expireCalls === 0, 'A rejected replacement must never have expired the original Checkout at the provider');
$proofAfter = dzn_rebook_snapshot($proofOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $proofOriginal['delivery_id']));
dzn_rebook_assert($proofAfter === $proofBefore, 'A rejected replacement must restore the original Checkout, obligation, confirmation and notices');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $proofStudent) === 1, 'A rejected replacement must not create a request');
$results['checkout_proof_rejection'] = 'PASS';

// ---------------------------------------------------------------- failed original-side read rolls back partial closure
$faultCatalogue = dzn_rebook_catalogue('read-fault');
$faultStudent = dzn_rebook_student('read-fault');
$faultTeacher = dzn_rebook_teacher('read-fault', $faultCatalogue['course']);
$faultOriginal = dzn_rebook_original($faultStudent, $faultCatalogue['course'], $faultTeacher, dzn_rebook_slot(3, '09:00'), 'read-fault');
$faultObligation = dzn_rebook_pending_link($faultOriginal);
dzn_rebook_active_session($faultObligation);
$faultBefore = dzn_rebook_snapshot($faultOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $faultOriginal['delivery_id']));
$GLOBALS['dzn_rebook_fault'] = 'closure_read';
$GLOBALS['wpdb']->suppress_errors(true);
$faultError = null;
try {
    dzn_rebook_call($faultOriginal['request_id'], $faultOriginal['confirmation_id'], $faultOriginal['confirmation_version'], $faultTeacher, dzn_rebook_slot(4, '10:00'));
} catch (Throwable $error) {
    $faultError = $error;
} finally {
    $GLOBALS['dzn_rebook_fault'] = null;
    $GLOBALS['wpdb']->suppress_errors(false);
}
dzn_rebook_assert($faultError !== null && trim($faultError->getMessage()) === 'intro_rebook_read_failed', 'A failed original-side read must refuse the rebook');
$faultAfter = dzn_rebook_snapshot($faultOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $faultOriginal['delivery_id']));
dzn_rebook_assert($faultAfter === $faultBefore, 'A failed original-side read must leave the booking, payment, notices and retraction state untouched');
dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $faultStudent) === 1, 'A failed original-side read must not create a partial replacement');
$results['read_fault'] = 'PASS';

// ---------------------------------------------------------------- denied permission mutates nothing
$deniedCatalogue = dzn_rebook_catalogue('denied');
$deniedStudent = dzn_rebook_student('denied');
$deniedTeacher = dzn_rebook_teacher('denied', $deniedCatalogue['course']);
$denied = dzn_rebook_original($deniedStudent, $deniedCatalogue['course'], $deniedTeacher, dzn_rebook_slot(3, '09:00'), 'denied');
$deniedBefore = dzn_rebook_snapshot($denied['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $denied['delivery_id']));
$deniedUser = wp_insert_user(array(
    'user_login' => 'rebook-runtime-denied-' . $suffix,
    'user_pass' => wp_generate_password(32, true, true),
    'user_email' => 'rebook-runtime-denied-' . $suffix . '@example.invalid',
    'role' => 'subscriber', 'display_name' => 'Rebook Runtime Denied',
));
dzn_rebook_assert(!is_wp_error($deniedUser), 'The denied-permission user could not be created');
wp_set_current_user((int) $deniedUser);
$deniedError = null;
try {
    dzn_rebook_call($denied['request_id'], $denied['confirmation_id'], $denied['confirmation_version'], $deniedTeacher, dzn_rebook_slot(4, '10:00'));
} catch (Throwable $error) {
    $deniedError = $error;
} finally {
    wp_set_current_user(1);
}
dzn_rebook_assert($deniedError !== null && trim($deniedError->getMessage()) === 'Unauthorized', 'A capability failure must be refused');
$deniedAfter = dzn_rebook_snapshot($denied['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $denied['delivery_id']));
dzn_rebook_assert($deniedAfter === $deniedBefore, 'A denied permission must not mutate anything');
$results['denied'] = 'PASS';

// ---------------------------------------------------------------- Teacher occupancy blocks the replacement
$teacherCatalogue = dzn_rebook_catalogue('teacher-occupied');
$teacherStudent = dzn_rebook_student('teacher-occupied');
$teacherOriginalTeacher = dzn_rebook_teacher('teacher-occupied', $teacherCatalogue['course']);
$teacherOccupied = dzn_rebook_original($teacherStudent, $teacherCatalogue['course'], $teacherOriginalTeacher, dzn_rebook_slot(3, '09:00'), 'teacher-occupied');
$teacherTarget = dzn_rebook_slot(5, '12:00');
$teacherBlockerStudent = dzn_rebook_student('teacher-occupied-blocker');
dzn_rebook_original($teacherBlockerStudent, $teacherCatalogue['course'], $teacherOriginalTeacher, $teacherTarget, 'teacher-occupied-blocker');
$teacherBefore = dzn_rebook_snapshot($teacherOccupied['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $teacherOccupied['delivery_id']));
$teacherError = null;
try {
    dzn_rebook_call($teacherOccupied['request_id'], $teacherOccupied['confirmation_id'], $teacherOccupied['confirmation_version'], $teacherOriginalTeacher, $teacherTarget);
} catch (Throwable $error) {
    $teacherError = $error;
}
dzn_rebook_assert($teacherError !== null, 'A Teacher-occupied replacement must be refused under the shared Teacher lock');
$teacherAfter = dzn_rebook_snapshot($teacherOccupied['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $teacherOccupied['delivery_id']));
dzn_rebook_assert($teacherAfter === $teacherBefore, 'A Teacher-occupied replacement must leave the original confirmation and notices intact');
$results['teacher_occupancy'] = 'PASS';

// ---------------------------------------------------------------- commercial claim blocks the replacement
$claimCatalogue = dzn_rebook_catalogue('claim');
$claimStudent = dzn_rebook_student('claim');
$claimTeacher = dzn_rebook_teacher('claim', $claimCatalogue['course']);
$claimOriginal = dzn_rebook_original($claimStudent, $claimCatalogue['course'], $claimTeacher, dzn_rebook_slot(3, '09:00'), 'claim');
$claimTarget = dzn_rebook_slot(5, '13:00');
dzn_rebook_commercial_claim(dzn_rebook_student('claim-owner'), $claimTeacher, $claimCatalogue['course'], $claimTarget);
$claimBefore = dzn_rebook_snapshot($claimOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $claimOriginal['delivery_id']));
$claimError = null;
try {
    dzn_rebook_call($claimOriginal['request_id'], $claimOriginal['confirmation_id'], $claimOriginal['confirmation_version'], $claimTeacher, $claimTarget);
} catch (Throwable $error) {
    $claimError = $error;
}
dzn_rebook_assert($claimError !== null, 'An active commercial claim must block the replacement under the shared lock');
$claimAfter = dzn_rebook_snapshot($claimOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $claimOriginal['delivery_id']));
dzn_rebook_assert($claimAfter === $claimBefore, 'A commercial-claim refusal must leave the original intact');
$results['commercial_claim'] = 'PASS';

// ---------------------------------------------------------------- active continuation hold blocks the replacement
$holdCatalogue = dzn_rebook_catalogue('hold');
$holdStudent = dzn_rebook_student('hold');
$holdTeacher = dzn_rebook_teacher('hold', $holdCatalogue['course']);
$holdBlockerStudent = dzn_rebook_student('hold-blocker');
$holdBlocker = dzn_rebook_completed_fixture($holdBlockerStudent, $holdCatalogue['course'], $holdTeacher);
$holdOriginal = dzn_rebook_original($holdStudent, $holdCatalogue['course'], $holdTeacher, dzn_rebook_slot(3, '09:00'), 'hold');
$holdBefore = dzn_rebook_snapshot($holdOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $holdOriginal['delivery_id']));
$holdError = null;
try {
    dzn_rebook_call($holdOriginal['request_id'], $holdOriginal['confirmation_id'], $holdOriginal['confirmation_version'], $holdTeacher, $holdBlocker['hold_slot']);
} catch (Throwable $error) {
    $holdError = $error;
}
dzn_rebook_assert($holdError !== null, 'An active continuation hold must block the replacement under the shared lock');
$holdAfter = dzn_rebook_snapshot($holdOriginal['request_id'], array('case_id' => 0, 'reservation_id' => 0, 'offer_id' => 0, 'prep_id' => 0, 'delivery_id' => $holdOriginal['delivery_id']));
dzn_rebook_assert($holdAfter === $holdBefore, 'A continuation-hold refusal must leave the original intact');
$results['continuation_hold'] = 'PASS';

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
$occupiedObligation = dzn_rebook_pending_link($occupied);
dzn_rebook_active_session($occupiedObligation);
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
    dzn_rebook_assert(($completedBefore['case_override_audits'] ?? 0) === 0, 'The completed fixture must be a valid continuation aggregate, not an override case');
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
    dzn_rebook_assert(($completedAfter['case_override_audits'] ?? 0) === 0, 'A rebook must close a verified continuation, never an overridden aggregate');
    dzn_rebook_assert(in_array((string) ($completedResult['projection_state'] ?? ''), array('confirmed', 'retryable', 'awaiting_conference'), true), 'A completed successful rebook must report its actual projection state');
    $results['completed'] = 'PASS';

    // A failed original-side read after the continuation closure must restore the decision, hold,
    // unpaid plan, preparation and message evidence.
    $holdFaultCatalogue = dzn_rebook_catalogue('hold-read-fault');
    $holdFaultStudent = dzn_rebook_student('hold-read-fault');
    $holdFaultTeacher = dzn_rebook_teacher('hold-read-fault', $holdFaultCatalogue['course']);
    $holdFault = dzn_rebook_completed_fixture($holdFaultStudent, $holdFaultCatalogue['course'], $holdFaultTeacher);
    $holdFaultBefore = dzn_rebook_snapshot($holdFault['request_id'], $holdFault);
    $GLOBALS['dzn_rebook_fault'] = 'hold_read';
    $GLOBALS['wpdb']->suppress_errors(true);
    $holdFaultError = null;
    try {
        dzn_rebook_call($holdFault['request_id'], $holdFault['confirmation_id'], 0, $holdFaultTeacher, dzn_rebook_slot(9, '16:00'));
    } catch (Throwable $error) {
        $holdFaultError = $error;
    } finally {
        $GLOBALS['dzn_rebook_fault'] = null;
        $GLOBALS['wpdb']->suppress_errors(false);
    }
    dzn_rebook_assert($holdFaultError !== null && trim($holdFaultError->getMessage()) === 'intro_rebook_read_failed', 'A failed continuation-hold read must refuse the rebook');
    $holdFaultAfter = dzn_rebook_snapshot($holdFault['request_id'], $holdFault);
    dzn_rebook_assert($holdFaultAfter === $holdFaultBefore, 'A failed continuation-hold read must restore the hold, plan, preparation and notices');
    dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $holdFaultStudent) === 1, 'A failed continuation-hold read must not create a replacement');
    $results['hold_read_fault'] = 'PASS';

    // The original-side closure must refuse and roll back if the continuation cannot be verified.
    $brokenCatalogue = dzn_rebook_catalogue('broken-continuation');
    $brokenStudent = dzn_rebook_student('broken-continuation');
    $brokenTeacher = dzn_rebook_teacher('broken-continuation', $brokenCatalogue['course']);
    $broken = dzn_rebook_completed_fixture($brokenStudent, $brokenCatalogue['course'], $brokenTeacher, true);
    $brokenBefore = dzn_rebook_snapshot($broken['request_id'], $broken);
    $brokenError = null;
    try {
        dzn_rebook_call($broken['request_id'], $broken['confirmation_id'], 0, $brokenTeacher, dzn_rebook_slot(9, '15:00'));
    } catch (Throwable $error) {
        $brokenError = $error;
    }
    dzn_rebook_assert($brokenError !== null, 'A continuation that cannot be verified must refuse the rebook');
    $brokenAfter = dzn_rebook_snapshot($broken['request_id'], $broken);
    dzn_rebook_assert($brokenAfter === $brokenBefore, 'A refused original-side closure must roll back the replacement and preserve the old hold/preparation/payment evidence');
    dzn_rebook_assert(dzn_rebook_count('booking_requests', 'student_id=%d', $brokenStudent) === 1, 'A refused original-side closure must not create a replacement');
    $results['closure_refusal'] = 'PASS';
}

// ---------------------------------------------------------------- golden-hour policy at the class start instant
$goldenClassA = dzn_rebook_slot(30, '13:00');
$goldenClassB = dzn_rebook_slot(30, '14:00');
$goldenChange = $goldenClassA['local_date'] . ' 13:30:00';
$goldenCatalogue = dzn_rebook_catalogue('golden-policy-change');
$goldenTeacher = dzn_rebook_teacher('golden-policy-change', $goldenCatalogue['course']);
$goldenStudentA = dzn_rebook_student('golden-policy-change-a');
$goldenStudentB = dzn_rebook_student('golden-policy-change-b');
$goldenOriginalA = dzn_rebook_original($goldenStudentA, $goldenCatalogue['course'], $goldenTeacher, $goldenClassA, 'golden-policy-change-a');
$goldenOriginalB = dzn_rebook_original($goldenStudentB, $goldenCatalogue['course'], $goldenTeacher, $goldenClassB, 'golden-policy-change-b');
$goldenKey = \Delnavazan\Platform\Core\Application\Finance\GoldenHourRule::POLICY_KEY_PREFIX . \Delnavazan\Platform\Core\Application\Finance\GoldenHourRule::GLOBAL_IRAN_KEY;
$GLOBALS['wpdb']->delete($p . 'finance_settings', array('setting_key' => $goldenKey));
$goldenPolicy = static function (int $basisPoints, string $effectiveFrom): array {
    return array(
        'area' => 'GLOBAL_IRAN', 'label' => 'Iran global golden hours', 'enabled' => true,
        'timezone' => 'Asia/Tehran', 'weekdays' => array(1, 2, 3, 4, 5, 6, 7),
        'start' => '16:00', 'end' => '21:00',
        'periods' => array(array('start' => '16:00', 'end' => '21:00')),
        'bonus_basis_points' => $basisPoints, 'rules_configured' => true,
        'rules' => array(array(
            'weekdays' => array(1, 2, 3, 4, 5, 6, 7), 'start' => '16:00', 'end' => '21:00',
            'bonus_basis_points' => $basisPoints, 'effective_from' => $effectiveFrom,
        )),
        'effective_from' => $effectiveFrom, 'effective_until' => null,
    );
};
foreach (array(
    array(1, 500, '2020-01-01 00:00:00', 'superseded', null),
    array(2, 1000, $goldenChange, 'active', 1),
) as $version) {
    dzn_rebook_insert('finance_settings', array(
        'uid' => Identifier::uid(), 'setting_key' => $goldenKey, 'setting_type' => 'golden_hour_policy',
        'setting_value' => wp_json_encode($goldenPolicy((int) $version[1], (string) $version[2])),
        'setting_version' => (int) $version[0], 'status' => (string) $version[3], 'active_slot' => $version[4],
        'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
}
$goldenRead = (new AcademyTabReadService())->intros(300);
$goldenRows = array();
foreach ($goldenRead as $goldenSection) {
    if (!is_array($goldenSection)) continue;
    foreach ($goldenSection as $goldenRow) {
        if (is_array($goldenRow) && isset($goldenRow['request_id'])) $goldenRows[(int) $goldenRow['request_id']] = $goldenRow;
    }
}
$goldenRowA = $goldenRows[(int) $goldenOriginalA['request_id']] ?? null;
$goldenRowB = $goldenRows[(int) $goldenOriginalB['request_id']] ?? null;
dzn_rebook_assert(is_array($goldenRowA) && is_array($goldenRowB), 'The Academy read path must return both golden-hour fixture rows');
dzn_rebook_assert((string) ($goldenRowA['golden_hour']['key'] ?? '') === 'yes' && (string) ($goldenRowA['golden_hour']['label'] ?? '') === 'Golden hour · 5%', 'A class before the policy change must resolve the 500-basis-point policy at its own start');
dzn_rebook_assert((string) ($goldenRowB['golden_hour']['key'] ?? '') === 'yes' && (string) ($goldenRowB['golden_hour']['label'] ?? '') === 'Golden hour · 10%', 'A class after the policy change must resolve the new policy at its own start');
$results['golden_policy_start'] = 'PASS';

echo 'Academy rebook runtime results: ' . wp_json_encode($results) . "\n";
echo "Academy rebook runtime: PASS\n";
