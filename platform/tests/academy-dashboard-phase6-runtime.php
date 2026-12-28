<?php
/**
 * Disposable WordPress/MariaDB end-to-end Academy Phase 6 regression.
 *
 * Run inside the offline runtime:
 *   DZN_ACADEMY_PHASE6_RUNTIME=authority wp eval-file platform/tests/academy-dashboard-phase6-runtime.php
 *
 * Synthetic local data only. No provider, mail or payment network is contacted. It drives the
 * shipped authorities through the full Academy journey:
 *
 *   empty state -> create intro (idempotent) -> allocate Teacher (coordinate) -> Teacher outcome
 *   deliver/complete -> start enrolment -> verified settlement -> activation (Term + 12 classes)
 *   -> Academy reads/snapshot -> staff attendance (idempotent, no false attendance) -> renewal.
 *
 * It also proves permission denial on direct commands and that queued notifications are never
 * reported as delivered.
 */
if (getenv('DZN_ACADEMY_PHASE6_RUNTIME') !== 'authority'
    || !defined('WP_CLI') || !WP_CLI
    || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Academy Phase 6 runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\AcademyClassCommandService;
use Delnavazan\Platform\Core\Application\AcademyClock;
use Delnavazan\Platform\Core\Application\AcademyIntroCommandService;
use Delnavazan\Platform\Core\Application\AcademyQuickActionService;
use Delnavazan\Platform\Core\Application\AcademySnapshotReadService;
use Delnavazan\Platform\Core\Application\AcademyTabReadService;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;
use Delnavazan\Platform\Core\Application\CatalogueService;
use Delnavazan\Platform\Core\Application\Finance\FinancePolicyService;
use Delnavazan\Platform\Core\Application\Finance\TeacherRateService;
use Delnavazan\Platform\Core\Application\Finance\TeacherStatementService;
use Delnavazan\Platform\Core\Application\CommercialCatalogueService;
use Delnavazan\Platform\Core\Application\CommercialPaymentService;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsReadService;
use Delnavazan\Platform\Core\Application\NotificationDeliveryStatusReadService;
use Delnavazan\Platform\Core\Application\PostIntroContinuationService;
use Delnavazan\Platform\Core\Application\PostIntroPreparationService;
use Delnavazan\Platform\Core\Application\PostIntroSystemActor;
use Delnavazan\Platform\Core\Application\RecurringEnrolmentService;
use Delnavazan\Platform\Core\Application\RenewalCycleService;
use Delnavazan\Platform\Core\Application\StudentService;
use Delnavazan\Platform\Core\Application\TeacherAcceptingStateService;
use Delnavazan\Platform\Core\Application\TeacherAvailabilityService;
use Delnavazan\Platform\Core\Application\TeacherService;
use Delnavazan\Platform\Core\Application\TeachingEligibilityService;
use Delnavazan\Platform\Core\Application\CollectionIntentService;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Integrations\PostIntroActivationWorker;

// wp eval-file evaluates the file inside a function scope. Publish the fixture prefix as a
// global so helper functions and closures that read `$p` share the same table prefix.
global $wpdb, $p;
$p = $wpdb->prefix . 'dzn_';
$suffix = strtolower(wp_generate_password(10, false, false));
$now = gmdate('Y-m-d H:i:s');
$financeEffective = gmdate('Y-m-d H:i:s', time() - 30 * 86400);

function dzn_p6_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function dzn_p6_key(string $label): string {
    return 'dzn-phase6-' . $label . '-' . wp_generate_uuid4();
}
function dzn_p6_count(string $table, string $where = '', int ...$args): int {
    global $wpdb, $p;
    if ($where === '') return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}{$table}");
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}{$table} WHERE {$where}", ...$args));
}
function dzn_p6_evidence(string $reference): array {
    return array('evidence_channel' => 'staff_record', 'evidence_reference' => $reference, 'evidence_at' => gmdate('Y-m-d H:i:s'));
}

// Offline safety net: no provider or mail call can leave the disposable stack.
add_filter('pre_wp_mail', static fn() => true);
add_filter('pre_http_request', static fn() => new WP_Error('dzn_phase6_offline', 'Offline synthetic runtime'));

wp_set_current_user(1);
$admin = get_user_by('id', 1);
if (!$admin instanceof WP_User) throw new RuntimeException('The disposable administrator is missing.');
foreach (array(
    'manage_options', 'dzn_view_booking_requests', 'dzn_access_enrolment_workspace', 'dzn_view_diagnostics',
    'dzn_manage_students', 'dzn_manage_teachers', 'dzn_manage_courses', 'dzn_manage_teaching_eligibility',
    'dzn_manage_teacher_availability', 'dzn_manage_commercial_catalogue', 'dzn_manage_teacher_availability_assent',
    'dzn_override_canonical_lesson_schedule_availability', 'dzn_manage_booking_request_coordination',
    'dzn_manage_post_intro_automation', 'dzn_finalize_service_arrangements',
    'dzn_convert_service_arrangements_to_enrolments', 'dzn_issue_commercial_offers', 'dzn_ingest_commercial_payment_evidence',
    'dzn_issue_booking_request_proposals', 'dzn_record_booking_request_provisional_acceptance',
    'dzn_manage_canonical_continuation', 'dzn_manage_canonical_terms', 'dzn_manage_canonical_lessons',
    'dzn_manage_canonical_lesson_schedules', 'dzn_manage_canonical_lesson_delivery', 'dzn_manage_lessons',
    'dzn_manage_terms', 'dzn_manage_enrolments', 'dzn_manage_canonical_attendance_review',
    'dzn_view_canonical_attendance_review', 'dzn_manage_recurring_enrolments', 'dzn_manage_renewal_cycles',
    'dzn_manage_collection_intents', 'dzn_manage_payment_execution',
    'dzn_view_finance_authority', 'dzn_view_notification_authority', 'dzn_manage_commercial_capacity',
    'dzn_bind_commercial_term_funding', 'dzn_view_commercial_authority', 'dzn_manage_commercial_policies',
    'dzn_manage_commercial_promotions',
    'dzn_manage_canonical_enrolment_lifecycle', 'dzn_manage_teacher_assignments', 'dzn_view_recording_operations',
    'dzn_view_provider_integrations', 'dzn_manage_finance_policies', 'dzn_manage_teacher_rates',
    'dzn_manage_finance_statements', 'dzn_manage_lesson_payability',
) as $capability) {
    if (!$admin->has_cap($capability)) $admin->add_cap($capability);
}
wp_set_current_user(0);
wp_set_current_user(1);

update_option('dzn_booking_availability_policy', array('academy_timezone' => 'Australia/Brisbane'));
AcademyClock::reset();
PostIntroSystemActor::provision();

// ---------------------------------------------------------------------------
// 1. Empty states are healthy zero/unavailable, never fabricated rows.
// ---------------------------------------------------------------------------
$read = new AcademyTabReadService();
$emptyIntros = $read->intros(50);
dzn_p6_assert(($emptyIntros['counts'] ?? null) === array('coordination' => 0, 'waiting_list' => 0, 'booked' => 0, 'completed' => 0, 'past' => 0), 'An empty Academy must report zero introduction buckets');
dzn_p6_assert(($emptyIntros['read_health']['status'] ?? '') === 'ok', 'An empty introduction ledger must be a healthy read');
$emptyEnrolments = $read->enrolments(50);
dzn_p6_assert($emptyEnrolments === array() && ($read->lastReadHealth()['status'] ?? '') === 'ok', 'An empty enrolment ledger must be a healthy empty read');
$emptySnapshot = (new AcademySnapshotReadService())->snapshot();
dzn_p6_assert(($emptySnapshot['intros']['active'] ?? null) === 0 && ($emptySnapshot['intros']['conversion']['label'] ?? '') === 'Unavailable', 'An empty snapshot must show zero metrics and an unavailable conversion rate');
dzn_p6_assert(($emptySnapshot['terms']['active'] ?? null) === 0 && ($emptySnapshot['read_health']['status'] ?? '') === 'ok', 'An empty snapshot must report healthy zero Terms');

// ---------------------------------------------------------------------------
// 2. Synthetic catalogue, Teachers, availability and Student.
// ---------------------------------------------------------------------------
$catalogue = new CatalogueService();
$setup = $catalogue->setupInstrument(array(
    'name_fa' => 'ساز فاز شش ' . $suffix,
    'name_en' => 'Phase Six Synthetic ' . $suffix,
    'standard_duration_minutes' => 30,
    'gap_between_lessons_minutes' => 15,
));
$instrumentId = (int) $setup['instrument_id'];
$introCourse = (int) $setup['introductory_course_id'];
$standardCourse = (int) $setup['standard_course_id'];
$productId = (int) $setup['product_id'];
dzn_p6_assert($instrumentId > 0 && $introCourse > 0 && $standardCourse > 0 && $productId > 0, 'The Academy catalogue setup must create the instrument, both Courses and the standard product');
(new CommercialCatalogueService())->setPrice(array(
    'product_id' => $productId,
    'region_code' => 'AU',
    'amount_minor' => 12000,
    'evidence_channel' => 'staff_record',
    'evidence_reference' => 'phase6-price-' . $suffix,
    'evidence_at' => $now,
), dzn_p6_key('price'));

$makeTeacher = static function (string $label) use ($introCourse, $standardCourse, $suffix, $now): array {
    global $p;
    $user = wp_insert_user(array(
        'user_login' => 'phase6-teacher-' . strtolower($label) . '-' . $suffix,
        'user_pass' => wp_generate_password(32, true, true),
        'user_email' => 'phase6-teacher-' . strtolower($label) . '-' . $suffix . '@example.invalid',
        'role' => 'subscriber',
        'display_name' => 'Phase Six Teacher ' . $label,
    ));
    if (is_wp_error($user)) throw new RuntimeException('Synthetic Teacher user creation failed');
    $teacherId = (new TeacherService())->create(array(
        'display_name' => 'Phase Six Teacher ' . $label,
        'english_name' => 'Phase Six Teacher ' . $label,
        'email' => 'phase6-teacher-' . strtolower($label) . '-' . $suffix . '@example.invalid',
        'timezone' => 'UTC',
        'timezone_source' => 'admin_selected',
        'country_code' => 'AU',
        'locale' => 'en_AU',
        'calendar_preference' => 'gregorian',
        'status' => 'active',
        'wordpress_user_id' => (int) $user,
    ));
    $wpdb = $GLOBALS['wpdb'];
    $wpdb->insert($p . 'teacher_principal_links', array(
        'teacher_id' => $teacherId, 'wordpress_user_id' => (int) $user, 'status' => 'active',
        'linked_at' => $now, 'linked_by' => 1,
    ));
    $wpdb->insert($p . 'teacher_onboarding_states', array(
        'teacher_id' => $teacherId, 'state' => 'active', 'readiness_state' => 'ready',
        'profile_state' => 'complete', 'availability_state' => 'complete',
        'agreement_state' => 'not_required', 'activated_at' => $now, 'version' => 1,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    $eligibility = new TeachingEligibilityService();
    $eligibility->setEligibility(array('teacher_id' => $teacherId, 'course_id' => $introCourse, 'status' => 'active', 'reason_code' => 'phase6_runtime'));
    $eligibility->setEligibility(array('teacher_id' => $teacherId, 'course_id' => $standardCourse, 'status' => 'active', 'reason_code' => 'phase6_runtime'));
    (new TeacherAcceptingStateService())->set(array('teacher_id' => $teacherId, 'state' => 'accepting', 'reason_code' => 'phase6_runtime'));
    $availability = new TeacherAvailabilityService();
    $availability->setProfile(array('teacher_id' => $teacherId, 'timezone' => 'UTC', 'status' => 'active', 'reason_code' => 'phase6_runtime'));
    foreach (array(1, 2, 3, 4, 5, 6, 7) as $weekday) {
        $availability->setRecurringRule(array(
            'teacher_id' => $teacherId, 'timezone' => 'UTC', 'weekday' => $weekday,
            'local_start_time' => '00:00:00', 'local_end_time' => '23:59:59',
            'state' => 'requestable', 'status' => 'active', 'reason_code' => 'phase6_runtime',
        ));
    }
    return array('id' => $teacherId, 'user' => (int) $user);
};
$teacherOne = $makeTeacher('one');
$teacherTwo = $makeTeacher('two');
// A delivered legacy introductory Lesson now invokes Finance snapshot capture after its completion
// commits, so the Teacher must have an effective rate before the outcome is recorded.
(new TeacherRateService())->record((int) $teacherTwo['id'], array(
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => 5000, 'currency' => 'AUD',
    'effective_from' => $financeEffective, 'compensation_basis' => 'per_session', 'rate_origin' => 'explicit',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'phase6-rate-intro-' . $suffix, 'evidence_at' => $now,
), dzn_p6_key('rate-intro'));
// Migration 030 seeds the intro policy at install time; this fixture moves the confirmed intro
// occurrence into the recent past to exercise continuation preparation, so the same seeded intro
// policy version must cover that earlier occurrence for the new automatic snapshot capture.
$introPolicyMoved = $wpdb->update($p . 'finance_policies', array('effective_from' => $financeEffective), array('policy_key' => 'INTRO_PAYABILITY_POLICY', 'policy_version' => 1));
dzn_p6_assert($introPolicyMoved === 1, 'The synthetic intro policy seed must cover the past occurrence');
$studentId = (new StudentService())->create(array(
    'display_name' => 'Phase Six Student ' . $suffix,
    'first_name' => 'Phase', 'last_name' => 'Six Student',
    'email' => 'phase6-student-' . $suffix . '@example.invalid',
    'phone' => '+61400000606', 'whatsapp_phone' => '+61400000606',
    'country_code' => 'AU', 'city' => 'Brisbane', 'timezone' => 'Australia/Brisbane',
    'timezone_source' => 'admin_selected', 'locale' => 'en_AU', 'calendar_preference' => 'gregorian', 'status' => 'active',
));
dzn_p6_assert($studentId > 0, 'The synthetic Student must be created');

// ---------------------------------------------------------------------------
// 3. Create intro (Academy command, idempotent) and invalid-input refusal.
// ---------------------------------------------------------------------------
$commands = new AcademyIntroCommandService();
$slotDate = gmdate('Y-m-d', time() + 21 * 86400);
$createKey = dzn_p6_key('create');
$invalidCaught = null;
try {
    $commands->create($studentId, $introCourse, (int) $teacherOne['id'], $slotDate, '10:00', 'UTC', ' ', 'phone', 'phase6-invalid-' . $suffix, $now, $createKey);
} catch (Throwable $error) {
    $invalidCaught = $error->getMessage();
}
dzn_p6_assert($invalidCaught !== null && str_contains($invalidCaught, 'staff reason'), 'A missing staff reason must be refused');
dzn_p6_assert(dzn_p6_count('booking_requests', 'student_id=%d', $studentId) === 0, 'An invalid create must not leave a booking request behind');
$created = $commands->create($studentId, $introCourse, (int) $teacherOne['id'], $slotDate, '10:00', 'UTC', 'Phase 6 synthetic create intro reason', 'phone', 'phase6-agreement-' . $suffix, $now, $createKey);
$requestId = (int) ($created['request_id'] ?? 0);
$confirmationId = (int) ($created['confirmation_id'] ?? 0);
dzn_p6_assert($requestId > 0 && $confirmationId > 0, 'Academy create must return the request and confirmation identities');
dzn_p6_assert(in_array((string) ($created['state'] ?? ''), array('confirmed', 'awaiting_payment', 'pending_projection', 'retryable', 'failed', 'awaiting_conference'), true), 'Academy create must return a controlled confirmation state, got ' . (string) ($created['state'] ?? ''));
$projectedConfirmation = $wpdb->get_row($wpdb->prepare("SELECT state,attempt_count,failure_reason_code FROM {$p}booking_request_confirmations WHERE id=%d", $confirmationId));
dzn_p6_assert($projectedConfirmation !== null && ((string) $projectedConfirmation->state !== 'pending_projection' || (int) $projectedConfirmation->attempt_count > 0), 'Academy create must invoke the confirmation projector');
$replay = $commands->create($studentId, $introCourse, (int) $teacherOne['id'], $slotDate, '10:00', 'UTC', 'Phase 6 synthetic create intro reason', 'phone', 'phase6-agreement-' . $suffix, $now, $createKey);
dzn_p6_assert((int) ($replay['request_id'] ?? 0) === $requestId && (int) ($replay['confirmation_id'] ?? 0) === $confirmationId, 'A duplicate create command must replay the same request and confirmation');
dzn_p6_assert(dzn_p6_count('booking_requests', 'student_id=%d', $studentId) === 1, 'Create replay must not create a duplicate booking request');
dzn_p6_assert(dzn_p6_count('booking_request_confirmations', 'booking_request_id=%d', $requestId) === 1, 'Create replay must not create a duplicate confirmation');
dzn_p6_assert(dzn_p6_count('booking_request_intro_outcomes', 'booking_request_id=%d', $requestId) === 0, 'Create must not claim a delivery outcome');

// ---------------------------------------------------------------------------
// 4. Coordinate: Teacher reallocation total override with version + audit evidence.
// ---------------------------------------------------------------------------
$confirmation = $wpdb->get_row($wpdb->prepare("SELECT id,version,teacher_id FROM {$p}booking_request_confirmations WHERE id=%d", $confirmationId));
dzn_p6_assert($confirmation !== null && (int) $confirmation->teacher_id === (int) $teacherOne['id'], 'The created confirmation must start with the first Teacher');
$allocated = $commands->allocate($requestId, (int) $teacherTwo['id'], $confirmationId, (int) $confirmation->version);
dzn_p6_assert((int) ($allocated['teacher_id'] ?? 0) === (int) $teacherTwo['id'] && in_array((string) ($allocated['state'] ?? ''), array('confirmed', 'awaiting_payment', 'pending_projection', 'retryable', 'awaiting_conference'), true), 'Teacher allocation must move the confirmation to the second Teacher');
$afterAllocate = $wpdb->get_row($wpdb->prepare("SELECT teacher_id,version FROM {$p}booking_request_confirmations WHERE id=%d", $confirmationId));
dzn_p6_assert($afterAllocate !== null && (int) $afterAllocate->teacher_id === (int) $teacherTwo['id'] && (int) $afterAllocate->version === (int) $confirmation->version + 1, 'Allocation must rewrite the confirmation Teacher and bump its version');
dzn_p6_assert(dzn_p6_count('platform_audit_events', "aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_teacher_allocated'", $requestId) === 1, 'Allocation must write exactly one audit event');
$confirmedDeliveryId = (int) $wpdb->get_var($wpdb->prepare("SELECT delivery_id FROM {$p}booking_request_confirmations WHERE id=%d", $confirmationId));
dzn_p6_assert(dzn_p6_count('booking_request_student_notifications', "delivery_id=%d AND notification_kind='rescheduled'", $confirmedDeliveryId) === 1, 'Allocation must queue one rescheduled Student notice');

// Move the confirmed occurrence to a recent past 10:00 UTC window so the weekly continuation
// slot is deterministic, mid-day in the Teacher's calendar and safely inside published
// availability. The confirmed interval keeps the 30-minute course duration and 15-minute buffer.
$pastDate = gmdate('Y-m-d', time() - 7200);
$startPast = $pastDate . ' 10:00:00';
if (strtotime($startPast . ' UTC') + 1800 > time()) {
    $pastDate = gmdate('Y-m-d', time() - 86400);
    $startPast = $pastDate . ' 10:00:00';
}
$startPastTs = strtotime($startPast . ' UTC');
$endPast = gmdate('Y-m-d H:i:s', $startPastTs + 30 * 60);
$occupiedPast = gmdate('Y-m-d H:i:s', $startPastTs + 45 * 60);
$confirmationRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE id=%d", $confirmationId));
dzn_p6_assert($confirmationRow !== null, 'The confirmation row must exist before the synthetic time shift');
$wpdb->update($p . 'booking_request_requested_times', array(
    'local_date' => $pastDate, 'local_start_time' => '10:00:00',
    'timezone' => 'UTC', 'starts_at_utc' => $startPast, 'instructional_ends_at_utc' => $endPast, 'occupied_ends_at_utc' => $occupiedPast,
), array('id' => (int) $confirmationRow->requested_time_id));
$wpdb->update($p . 'booking_request_confirmations', array(
    'starts_at_utc' => $startPast, 'ends_at_utc' => $endPast, 'schedule_timezone' => 'UTC',
    'local_wall_date' => $pastDate, 'local_wall_time' => '10:00:00',
), array('id' => $confirmationId));
// The disposable stack has no Google organizer connection, so the projector correctly leaves the
// confirmation retryable. Normalise that provider-only lease to the fixture shape the remaining
// local authorities expect, exactly as the post-intro runtime does.
$wpdb->update($p . 'booking_requests', array(
    'lifecycle_status' => 'closed', 'resolution_state' => 'teacher_confirmed', 'updated_at' => $now, 'updated_by' => 1,
), array('id' => $requestId));
$wpdb->update($p . 'booking_request_teacher_deliveries', array(
    'state' => 'confirmed', 'teacher_id' => (int) $teacherTwo['id'], 'updated_at' => $now, 'responded_at' => $now,
), array('id' => $confirmedDeliveryId));
$wpdb->update($p . 'booking_request_confirmations', array(
    'state' => 'confirmed', 'confirmed_at' => $now, 'failure_reason_code' => null, 'next_attempt_at' => null,
    'updated_at' => $now, 'updated_by' => 1,
), array('id' => $confirmationId));
$confirmationRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE id=%d", $confirmationId));
dzn_p6_assert($confirmationRow !== null && (string) $confirmationRow->state === 'confirmed', 'The synthetic provider normalisation must confirm the occurrence');

// ---------------------------------------------------------------------------
// 5. Deliver and complete the introduction through the Teacher outcome path.
// ---------------------------------------------------------------------------
$confirmationUid = (string) $confirmationRow->uid;
wp_set_current_user((int) $teacherTwo['user']);
$outcome = (new PostIntroPreparationService())->recordTeacherOutcome($confirmationUid, (int) $teacherTwo['id'], 'delivered', 'Phase 6 synthetic delivered intro');
$repository = new PostIntroRepository();
$preparation = null;
$deadline = microtime(true) + 10.0;
do {
    $preparation = $repository->preparationByBooking($requestId);
    if ($preparation && (string) $preparation->state !== 'preparing') break;
    if ($preparation) {
        try { (new PostIntroPreparationService())->prepare((int) $preparation->outcome_id); } catch (Throwable) {}
    }
    usleep(200000);
} while (microtime(true) < $deadline);
wp_set_current_user(1);
dzn_p6_assert((int) ($outcome['outcome_id'] ?? 0) > 0, 'The Teacher outcome must be recorded');
dzn_p6_assert($preparation !== null && (string) $preparation->state === 'prepared', 'The delivered intro must prepare the continuation, got ' . (string) ($preparation->state ?? 'missing'));
dzn_p6_assert(dzn_p6_count('booking_request_intro_outcomes', 'booking_request_id=%d', $requestId) === 1, 'The introduction must have exactly one outcome');
dzn_p6_assert(dzn_p6_count('booking_request_student_notifications', "delivery_id=%d AND notification_kind='post_intro_invitation'", (int) $confirmationRow->delivery_id) === 1, 'Preparation must queue exactly one continuation invitation');
$preparationUid = (string) $preparation->uid;

// Queued booking notices must not over-claim delivery at this point.
$noticeStatus = (new NotificationDeliveryStatusReadService())->forBookingRequest($requestId);
dzn_p6_assert(!empty($noticeStatus['available']), 'The notification status source must be available');
$noticeSummary = (array) ($noticeStatus['summary'] ?? array());
dzn_p6_assert((int) ($noticeSummary[NotificationDeliveryStatusReadService::DELIVERY_CONFIRMED] ?? 0) === 0, 'Queued notices must never report delivery confirmed without a provider receipt');
$invitationEvidence = AcademyTabReadService::notificationEvidence($noticeStatus, 'post_intro_invitation');
dzn_p6_assert(($invitationEvidence['key'] ?? '') === NotificationDeliveryStatusReadService::QUEUED && empty($invitationEvidence['confirmed']), 'The invitation evidence chip must not claim confirmed delivery from a queued notice');

// ---------------------------------------------------------------------------
// 6. Enrol: start the continuation as administrator, then settle payment and activate.
// ---------------------------------------------------------------------------
$started = $commands->startEnrolment($requestId, 'full', 'Phase 6 synthetic administrator continuation agreement');
$preparation = $repository->preparationByBooking($requestId);
$enrolmentId = (int) ($preparation->enrolment_id ?? 0);
$offerId = (int) ($preparation->offer_id ?? 0);
dzn_p6_assert($enrolmentId > 0 && $offerId > 0, 'Starting the enrolment must create the canonical Enrolment and the offer');
dzn_p6_assert(in_array((string) $started['state'], array('checkout_pending', 'payment_received'), true), 'Starting the enrolment must issue a pending payment offer');
dzn_p6_assert(dzn_p6_count('terms', 'enrolment_id=%d', $enrolmentId) === 0, 'No Term may exist before verified payment');
dzn_p6_assert(dzn_p6_count('lessons', 'enrolment_id=%d', $enrolmentId) === 0, 'No class may exist before verified payment');
dzn_p6_assert(dzn_p6_count('enrolments', 'id=%d', $enrolmentId) === 1, 'Exactly one Enrolment must exist for the continuation');
$offer = $repository->offer($offerId);
$obligations = $repository->obligationsForOffer($offerId);
dzn_p6_assert($offer !== null && count($obligations) === 1, 'A full plan must hold exactly one payment obligation');
$obligation = $obligations[0];
sleep(1);
$paymentAt = gmdate('Y-m-d H:i:s');
$settled = (new CommercialPaymentService())->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'phase6-payment-' . $suffix,
    'evidence_kind' => 'success', 'amount_minor' => (string) $obligation->amount_minor, 'currency' => (string) $obligation->currency,
    'obligation_reference' => (string) $offer->uid . ':1', 'provider_occurred_at' => $paymentAt,
    'evidence_channel' => 'provider_evidence', 'evidence_reference' => 'phase6-payment-evidence-' . $suffix, 'evidence_at' => $paymentAt,
), dzn_p6_key('payment'));
dzn_p6_assert(($settled['processing_state'] ?? '') === 'accepted', 'The verified payment must be accepted, got ' . json_encode($settled));
$job = $wpdb->get_row($wpdb->prepare("SELECT j.* FROM {$p}post_intro_activation_jobs j INNER JOIN {$p}commercial_purchases c ON c.id=j.purchase_id WHERE c.offer_id=%d ORDER BY j.id DESC LIMIT 1", $offerId));
dzn_p6_assert($job !== null && (string) $job->state === 'queued', 'Verified settlement must enqueue exactly one activation job');
$activation = PostIntroActivationWorker::runJob((int) $job->id);
dzn_p6_assert(is_array($activation) && isset($activation['state']), 'The activation worker must return a controlled state');
if ((string) ($activation['state'] ?? '') !== 'completed') {
    dzn_p6_assert(!empty($activation['last_error_code']), 'A partial provider failure must keep its controlled error code');
}
// Provider projection may be left retryable offline; canonical provisioning must still commit.
$enrolmentRow = $repository->enrolment($enrolmentId);
dzn_p6_assert($enrolmentRow !== null && (string) $enrolmentRow->lifecycle_state === 'current', 'The paid Enrolment must become current');
$preparation = $repository->preparationByBooking($requestId);
dzn_p6_assert($preparation !== null && (string) $preparation->state === 'activated', 'The preparation must become activated after canonical provisioning');
$termId = (int) $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$p}commercial_term_funding_plans WHERE purchase_id=%d LIMIT 1", (int) $job->purchase_id));
$term = $repository->term($termId);
dzn_p6_assert($termId > 0 && $term !== null && (string) $term->lifecycle_state === 'current', 'Activation must create one current canonical Term');
$lessonCount = dzn_p6_count('lessons', "term_id=%d AND lesson_type='standard'", $termId);
$scheduledCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d AND v.applicable_slot=1 AND v.superseded_at IS NULL", $termId));
dzn_p6_assert($lessonCount === 12 && $scheduledCount === 12, 'Activation must create twelve standard Lessons with one applicable schedule each, got ' . $lessonCount . '/' . $scheduledCount);
dzn_p6_assert(dzn_p6_count('terms', 'enrolment_id=%d', $enrolmentId) === 1, 'Activation must not create a duplicate Term');
dzn_p6_assert(dzn_p6_count('enrolments', 'id=%d', $enrolmentId) === 1, 'Activation must not create a duplicate Enrolment');

// ---------------------------------------------------------------------------
// 7. Academy reads and snapshot reflect the converted introduction once.
// ---------------------------------------------------------------------------
$afterConversion = new AcademyTabReadService();
$introsAfter = $afterConversion->intros(50);
dzn_p6_assert(($introsAfter['counts'] ?? null) === array('coordination' => 0, 'waiting_list' => 0, 'booked' => 0, 'completed' => 0, 'past' => 0), 'A converted introduction must leave the introduction ledger entirely');
$enrolmentRows = $afterConversion->enrolments(50);
dzn_p6_assert(count($enrolmentRows) === 1 && (int) $enrolmentRows[0]['enrolment_id'] === $enrolmentId, 'The paid Enrolment must appear exactly once in Academy Enrolments');
dzn_p6_assert((int) $enrolmentRows[0]['term_id'] === $termId && count((array) $enrolmentRows[0]['classes']) === 12, 'The enrolment row must carry the current Term and twelve classes');
dzn_p6_assert(count(array_unique(array_map(static fn(array $class): int => (int) $class['lesson_id'], (array) $enrolmentRows[0]['classes']))) === 12, 'The class list must not duplicate a lesson');
dzn_p6_assert(($enrolmentRows[0]['integrity']['stray_unscheduled'] ?? 0) === 0 && ($enrolmentRows[0]['integrity']['legacy_canonical_duplicates'] ?? 0) === 0, 'A clean activation must carry no class integrity warning');
dzn_p6_assert(($afterConversion->lastReadHealth()['status'] ?? '') === 'ok', 'A healthy enrolment ledger must report healthy read_health');
$snapshot = (new AcademySnapshotReadService())->snapshot();
dzn_p6_assert(($snapshot['read_health']['status'] ?? '') === 'ok', 'The healthy snapshot must report ok');
dzn_p6_assert((int) ($snapshot['intros']['enrolled'] ?? 0) === 1, 'The snapshot Enrolled count must include the converted introduction');
dzn_p6_assert((int) ($snapshot['intros']['conversion']['numerator'] ?? 0) === 1 && (int) ($snapshot['intros']['conversion']['denominator'] ?? 0) === 1 && (string) ($snapshot['intros']['conversion']['label'] ?? '') === '100%', 'The all-time conversion rate must count this delivered, paid, same-intro enrolment once');
dzn_p6_assert((int) ($snapshot['terms']['active'] ?? 0) === 1, 'The active Term count must be one');

// ---------------------------------------------------------------------------
// 7b. Finance policy/rate fixture so attendance settlement captures a real snapshot and payability.
// ---------------------------------------------------------------------------
// Migration 030 seeds the two compensation policy defaults (payable) at install time.
$policyBase = (string) $wpdb->get_var("SELECT MAX(effective_from) FROM {$p}finance_policies WHERE policy_key IN ('STUDENT_NO_SHOW_COMPENSATION_POLICY','INTERRUPTION_COMPENSATION_POLICY') AND status='active'");
$policyBaseTs = $policyBase !== '' ? strtotime($policyBase . ' UTC') : false;
dzn_p6_assert($policyBaseTs !== false, 'Migration 030 must seed the compensation policy defaults before attendance Finance tests');
(new FinancePolicyService())->record('FINANCE_STATEMENT_TIMEZONE', array(
    'policy_value' => 'UTC', 'value_type' => 'timezone', 'effective_from' => $financeEffective,
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'phase6-policy-timezone-' . $suffix, 'evidence_at' => $now,
), dzn_p6_key('policy-timezone'));
$assignedTeacherId = (int) $wpdb->get_var($wpdb->prepare("SELECT teacher_id FROM {$p}lessons WHERE term_id=%d ORDER BY canonical_sequence,id LIMIT 1", $termId));
dzn_p6_assert($assignedTeacherId > 0, 'Activation must assign the Term Teacher before attendance Finance tests');
if ($assignedTeacherId !== (int) $teacherTwo['id']) {
    (new TeacherRateService())->record($assignedTeacherId, array(
        'scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => 5000, 'currency' => 'AUD',
        'effective_from' => $financeEffective, 'compensation_basis' => 'per_session', 'rate_origin' => 'explicit',
        'evidence_channel' => 'staff_record', 'evidence_reference' => 'phase6-rate-' . $suffix, 'evidence_at' => $now,
    ), dzn_p6_key('rate'));
}

// ---------------------------------------------------------------------------
// 8. Attendance: an ended class is not attendance until staff confirmation; replay is idempotent.
// ---------------------------------------------------------------------------
$attendanceClass = $wpdb->get_row($wpdb->prepare(
    "SELECT l.id lesson_id,v.id schedule_version_id,v.starts_at_utc,v.ends_at_utc,
            v.duration_minutes,v.buffer_minutes,l.lifecycle_state
       FROM {$p}lessons l
       INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL
      WHERE l.term_id=%d AND l.lesson_type='standard'
      ORDER BY l.canonical_sequence,l.id LIMIT 1",
    $termId
));
dzn_p6_assert($attendanceClass !== null, 'The activated Term must have a first class to attend');
$classLessonId = (int) $attendanceClass->lesson_id;
$classVersionId = (int) $attendanceClass->schedule_version_id;
$endedStartTs = time() - 7200;
$endedStart = gmdate('Y-m-d H:i:s', $endedStartTs);
// Preserve the canonical interval arithmetic and wall-clock provenance the schedule validator
// checks; only the occurrence moves into the recent past for staff confirmation.
$endedEnd = gmdate('Y-m-d H:i:s', $endedStartTs + (int) $attendanceClass->duration_minutes * 60);
$endedOccupied = gmdate('Y-m-d H:i:s', $endedStartTs + ((int) $attendanceClass->duration_minutes + (int) $attendanceClass->buffer_minutes) * 60);
$wpdb->update($p . 'canonical_lesson_schedule_versions', array(
    'starts_at_utc' => $endedStart, 'ends_at_utc' => $endedEnd, 'occupied_ends_at_utc' => $endedOccupied,
    'schedule_timezone' => 'UTC', 'local_wall_date' => gmdate('Y-m-d', $endedStartTs), 'local_wall_time' => gmdate('H:i:s', $endedStartTs),
), array('id' => $classVersionId));
$pastPolicy = $wpdb->insert($p . 'canonical_attendance_cutover_policies', array(
    'uid' => Identifier::uid(), 'policy_version' => 'canonical_attendance_cutover_v1',
    'cutover_utc' => gmdate('Y-m-d H:i:s', time() - 30 * 86400),
    'rule_version' => CanonicalAttendanceRule::RULE_VERSION,
    'threshold_seconds' => CanonicalAttendanceRule::THRESHOLD_SECONDS,
    'pre_grace_seconds' => CanonicalAttendanceRule::PRE_GRACE_SECONDS,
    'post_grace_seconds' => CanonicalAttendanceRule::POST_GRACE_SECONDS,
    'created_at' => $now, 'created_by' => 1,
));
dzn_p6_assert($pastPolicy !== false && dzn_p6_count('canonical_attendance_cases') === 0, 'The past cutover policy must be seeded without inventing an attendance case');

$beforeAttendance = $afterConversion->enrolments(50);
dzn_p6_assert(($beforeAttendance[0]['term_progress']['counts']['completed'] ?? -1) === 0 && ($beforeAttendance[0]['term_progress']['counts']['awaiting'] ?? 0) === 1, 'An ended class without confirmation must be awaiting outcome, never completed');
$beforeDetail = (array) ($beforeAttendance[0]['classes'][0]['detail'] ?? array());
dzn_p6_assert(empty($beforeDetail['attendance']['available']) && empty($beforeDetail['delivery']['available']), 'A scheduled/ended class with no evidence must not claim attendance or delivery');

$attendanceCommands = new AcademyClassCommandService();
$attendanceReference = 'phase6-staff-attendance-' . $suffix;
$confirmed = $attendanceCommands->changeAttendance($classLessonId, $classVersionId, $attendanceReference);
dzn_p6_assert((string) ($confirmed['state'] ?? '') === 'settled', 'Staff attendance confirmation must settle the canonical attendance case');
$counts = static function () use ($wpdb, $p, $classLessonId): array {
    return array(
        'cases' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_cases WHERE lesson_id=%d", $classLessonId)),
        'evidence' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE lesson_id=%d", $classLessonId)),
        'decisions' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions d INNER JOIN {$p}canonical_attendance_cases c ON c.id=d.case_id WHERE c.lesson_id=%d", $classLessonId)),
        'outcomes' => dzn_p6_count('canonical_lesson_delivery_outcomes', 'lesson_id=%d', $classLessonId),
    );
};
$firstCounts = $counts();
dzn_p6_assert($firstCounts['cases'] === 1 && $firstCounts['evidence'] === 1 && $firstCounts['outcomes'] === 1, 'The first confirmation must record one case, one claim and one delivered outcome');
sleep(1);
$replayedAttendance = $attendanceCommands->changeAttendance($classLessonId, $classVersionId, $attendanceReference);
dzn_p6_assert(!empty($replayedAttendance['idempotent']), 'A later-second attendance replay must be idempotent');
dzn_p6_assert($counts() === $firstCounts, 'An attendance replay must not duplicate case, evidence, decision or outcome rows');
$afterAttendance = (new AcademyTabReadService())->enrolments(50);
dzn_p6_assert(($afterAttendance[0]['term_progress']['counts']['completed'] ?? 0) === 1 && ($afterAttendance[0]['term_progress']['counts']['absent'] ?? 0) === 0, 'The confirmed class must count as one completed session, never absent');
$afterDetail = (array) ($afterAttendance[0]['classes'][0]['detail'] ?? array());
dzn_p6_assert(!empty($afterDetail['attendance']['available']) && (string) ($afterDetail['attendance']['status'] ?? '') === 'settled', 'The class detail must carry the settled attendance evidence');
dzn_p6_assert(!empty($afterDetail['delivery']['available']) && (string) ($afterDetail['delivery']['outcome'] ?? '') === 'delivered', 'The class detail must carry the canonical delivered outcome');
dzn_p6_assert(dzn_p6_count('lessons', 'term_id=%d', $termId) === 12, 'Attendance must not duplicate or delete Lessons');
dzn_p6_assert(dzn_p6_count('finance_lesson_snapshots', 'lesson_id=%d', $classLessonId) === 1 && dzn_p6_count('finance_payability_evaluations', "lesson_id=%d AND applicable_slot=1 AND disposition='payable' AND basis_code='delivered_occurrence'", $classLessonId) === 1, 'Delivered attendance settlement must capture one immutable Finance snapshot and derive payable delivered_occurrence');

// ---------------------------------------------------------------------------
// 9. Renewal: establish the recurring enrolment and collect one renewal cycle.
// ---------------------------------------------------------------------------
$recurringResult = (new RecurringEnrolmentService())->establish(array(
    'enrolment_id' => $enrolmentId, 'collection_mode' => 'manual',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'phase6-renewal-establish-' . $suffix,
    'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_p6_key('recurring-establish'));
$recurringId = (int) ($recurringResult['recurring_enrolment_id'] ?? 0);
dzn_p6_assert($recurringId > 0 && ($recurringResult['state'] ?? '') === 'active', 'The funded Enrolment must establish the recurring renewal authority');
$cycleKey = dzn_p6_key('renewal-cycle');
$cycleInput = array(
    'source_term_id' => $termId,
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'phase6-renewal-cycle-' . $suffix,
    'evidence_at' => gmdate('Y-m-d H:i:s'),
);
$cycleResult = (new RenewalCycleService())->openCycle($recurringId, $cycleInput, $cycleKey);
$cycleId = (int) ($cycleResult['renewal_cycle_id'] ?? 0);
dzn_p6_assert($cycleId > 0 && ($cycleResult['state'] ?? '') === 'pending' && ($cycleResult['boundary_derived_at'] ?? '') > $endedEnd, 'The renewal cycle must open pending with a derived next-Term boundary');
$replayedCycle = (new RenewalCycleService())->openCycle($recurringId, $cycleInput, $cycleKey);
dzn_p6_assert(!empty($replayedCycle['idempotent']) && (int) $replayedCycle['renewal_cycle_id'] === $cycleId, 'A renewal cycle replay must return the original cycle');
dzn_p6_assert(dzn_p6_count('renewal_cycles', 'recurring_enrolment_id=%d', $recurringId) === 1, 'A renewal cycle replay must not create a second cycle');
$cycles = new RenewalCycleService();
$guaranteed = $cycles->activateManualGuarantee($cycleId, dzn_p6_evidence('phase6-guarantee-' . $suffix), dzn_p6_key('guarantee'));
dzn_p6_assert(($guaranteed['state'] ?? '') === 'guarantee_protected', 'The manual same-slot guarantee must protect the renewal slot');
$required = $cycles->requirePayment($cycleId, dzn_p6_evidence('phase6-payment-required-' . $suffix), dzn_p6_key('require'));
dzn_p6_assert(($required['state'] ?? '') === 'payment_required', 'The renewal cycle must enter payment_required');
$collections = new CollectionIntentService();
$intent = $collections->openManualPaymentRequired($cycleId, array(
    'obligation_id' => (int) $obligation->id,
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'phase6-collection-intent-' . $suffix,
    'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_p6_key('collection-intent'));
$intentId = (int) ($intent['collection_intent_id'] ?? 0);
dzn_p6_assert($intentId > 0 && ($intent['state'] ?? '') === 'pending', 'A manual collection intent must open for the cycle obligation');
$collections->submit($intentId, dzn_p6_evidence('phase6-collection-submit-' . $suffix), dzn_p6_key('collection-submit'));
$collections->confirm($intentId, dzn_p6_evidence('phase6-collection-confirm-' . $suffix), dzn_p6_key('collection-confirm'));
$collected = $cycles->confirmCollection($cycleId, dzn_p6_evidence('phase6-collect-' . $suffix), dzn_p6_key('collect'));
dzn_p6_assert(($collected['state'] ?? '') === 'collected', 'The settled obligation must collect the renewal cycle');
dzn_p6_assert(dzn_p6_count('recurring_enrolments', 'enrolment_id=%d', $enrolmentId) === 1, 'Renewal must keep exactly one recurring enrolment');
dzn_p6_assert(dzn_p6_count('renewal_cycles', 'recurring_enrolment_id=%d', $recurringId) === 1, 'Renewal must keep exactly one cycle');
dzn_p6_assert(dzn_p6_count('collection_intents', 'renewal_cycle_id=%d', $cycleId) === 1, 'Renewal must keep exactly one collection intent');

// ---------------------------------------------------------------------------
// 9b. Canonical attendance status selector: statuses, transitions, audit, idempotency, Finance
// snapshot/statement and replacement/obligation consequences.
// ---------------------------------------------------------------------------
$statusRows = $wpdb->get_results($wpdb->prepare(
    "SELECT l.id lesson_id,v.id schedule_version_id,v.duration_minutes,v.buffer_minutes
       FROM {$p}lessons l
       INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL
      WHERE l.term_id=%d AND l.lesson_type='standard'
      ORDER BY l.canonical_sequence,l.id LIMIT 12",
    $termId
));
dzn_p6_assert(count($statusRows) === 12, 'The activated Term must provide the status-selector fixture classes');
$statusTimes = array(
    1 => $policyBaseTs,
    2 => $policyBaseTs,
    3 => $policyBaseTs + 1,
    4 => $policyBaseTs + 1,
    5 => $policyBaseTs + 1,
    6 => $policyBaseTs,
    7 => $policyBaseTs,
    8 => $policyBaseTs + 1,
    9 => $policyBaseTs + 1,
    10 => $policyBaseTs + 1,
    11 => $policyBaseTs + 1,
);
$statusFixture = array();
foreach ($statusTimes as $index => $startTs) {
    $row = $statusRows[$index];
    $start = gmdate('Y-m-d H:i:s', $startTs);
    $end = gmdate('Y-m-d H:i:s', $startTs + 60);
    $occupied = gmdate('Y-m-d H:i:s', $startTs + 60 + (int) $row->buffer_minutes * 60);
    $updated = $wpdb->update($p . 'canonical_lesson_schedule_versions', array(
        'starts_at_utc' => $start, 'ends_at_utc' => $end, 'occupied_ends_at_utc' => $occupied,
        'duration_minutes' => 1, 'schedule_timezone' => 'UTC',
        'local_wall_date' => gmdate('Y-m-d', $startTs), 'local_wall_time' => gmdate('H:i:s', $startTs),
    ), array('id' => (int) $row->schedule_version_id));
    dzn_p6_assert($updated === 1, 'The status fixture schedule must move to the deterministic post-policy instant');
    $statusFixture[$index] = array('lesson_id' => (int) $row->lesson_id, 'schedule_version_id' => (int) $row->schedule_version_id, 'start' => $start, 'end' => $end);
}
// The compensation policies were seeded at $policyBaseTs; wait for the one-minute fixture
// occurrences starting at/after that instant to finish before exercising attendance authorities.
$statusReadyAt = $policyBaseTs + 61;
while (time() < $statusReadyAt) sleep(1);
$statusOutcome = static function (int $lessonId) use ($wpdb, $p): ?object {
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d AND applicable_slot=1", $lessonId));
};
$statusLessonState = static function (int $lessonId) use ($wpdb, $p): string {
    return (string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d", $lessonId));
};
$statusSnapshots = static function (int $lessonId) use ($wpdb, $p): int {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $lessonId));
};
$statusPayability = static function (int $lessonId) use ($wpdb, $p): ?object {
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_payability_evaluations WHERE lesson_id=%d AND applicable_slot=1", $lessonId));
};
$statusAuditCount = static function (int $lessonId) use ($wpdb, $p): int {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='lesson' AND aggregate_id=%d AND event_type='admin_classroom.attendance_status_applied'", $lessonId));
};
$statusCommandCount = static function (int $lessonId) use ($wpdb, $p): array {
    return array(
        'outcomes' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d", $lessonId)),
        'delivery_commands' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_commands WHERE lesson_id=%d", $lessonId)),
        'completions' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d AND to_state='completed'", $lessonId)),
        'snapshots' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $lessonId)),
    );
};

// Validation and authority refusals leave the class untouched.
$noShowFixture = $statusFixture[1];
$missingReason = null;
try { $attendanceCommands->applyAttendanceStatus($noShowFixture['lesson_id'], $noShowFixture['schedule_version_id'], 'student_no_show', 'phase6-status-missing-reason-' . $suffix, '   '); }
catch (Throwable $error) { $missingReason = $error->getMessage(); }
dzn_p6_assert($missingReason === 'attendance_correction_reason_required', 'A blank correction reason must be refused before any write');
$missingReference = null;
try { $attendanceCommands->applyAttendanceStatus($noShowFixture['lesson_id'], $noShowFixture['schedule_version_id'], 'student_no_show', '   ', 'Student did not attend'); }
catch (Throwable $error) { $missingReference = $error->getMessage(); }
dzn_p6_assert($missingReference === 'attendance_evidence_reference_required', 'A blank evidence reference must be refused before any write');
$longReason = null;
try { $attendanceCommands->applyAttendanceStatus($noShowFixture['lesson_id'], $noShowFixture['schedule_version_id'], 'student_no_show', 'phase6-status-long-reason-' . $suffix, str_repeat('a', 501)); }
catch (Throwable $error) { $longReason = $error->getMessage(); }
dzn_p6_assert($longReason === 'attendance_correction_reason_required', 'A correction reason longer than 500 characters must be refused');
$longReference = null;
try { $attendanceCommands->applyAttendanceStatus($noShowFixture['lesson_id'], $noShowFixture['schedule_version_id'], 'student_no_show', str_repeat('r', 192), 'Student did not attend'); }
catch (Throwable $error) { $longReference = $error->getMessage(); }
dzn_p6_assert($longReference === 'attendance_evidence_reference_required', 'An evidence reference longer than 191 bytes must be refused');
$controlReference = null;
try { $attendanceCommands->applyAttendanceStatus($noShowFixture['lesson_id'], $noShowFixture['schedule_version_id'], 'student_no_show', "bad\nreference", 'Student did not attend'); }
catch (Throwable $error) { $controlReference = $error->getMessage(); }
dzn_p6_assert($controlReference === 'attendance_evidence_reference_required', 'A control character in the evidence reference must be refused');
$noChangeMissingCase = null;
try { $attendanceCommands->applyAttendanceStatus($noShowFixture['lesson_id'], $noShowFixture['schedule_version_id'], 'record_no_change', 'phase6-status-no-case-' . $suffix, 'No attendance change requested'); }
catch (Throwable $error) { $noChangeMissingCase = $error->getMessage(); }
dzn_p6_assert($noChangeMissingCase === 'canonical_attendance_case_required', 'No-change without an attendance case must be refused');
dzn_p6_assert($statusOutcome($noShowFixture['lesson_id']) === null && $statusSnapshots($noShowFixture['lesson_id']) === 0 && $statusAuditCount($noShowFixture['lesson_id']) === 0, 'Refused status selections must leave no outcome, snapshot or audit row');

// Student no-show: canonical delivery outcome + Lesson completion + Finance policy + audit.
$noShowReference = 'phase6-status-noshow-' . $suffix;
$noShowReason = 'Student did not attend; verified staff evidence';
$noShowApplied = $attendanceCommands->applyAttendanceStatus($noShowFixture['lesson_id'], $noShowFixture['schedule_version_id'], 'student_no_show', $noShowReference, $noShowReason);
$noShowOutcome = $statusOutcome($noShowFixture['lesson_id']);
dzn_p6_assert(($noShowApplied['attendance_status'] ?? '') === 'student_no_show' && $noShowOutcome !== null && (string) $noShowOutcome->outcome_code === 'student_no_show' && (string) $noShowOutcome->attendance_state === 'student_absent', 'student_no_show must record the canonical delivery/attendance outcome');
dzn_p6_assert($statusLessonState($noShowFixture['lesson_id']) === 'completed', 'student_no_show must complete the delivered occurrence');
dzn_p6_assert($statusSnapshots($noShowFixture['lesson_id']) === 1, 'student_no_show must capture exactly one Finance snapshot');
$noShowPay = $statusPayability($noShowFixture['lesson_id']);
dzn_p6_assert($noShowPay !== null && (string) $noShowPay->disposition === 'payable' && (string) $noShowPay->basis_code === 'student_no_show', 'student_no_show must derive payability from its declared policy');
dzn_p6_assert(dzn_p6_count('canonical_attendance_cases', 'lesson_id=%d', $noShowFixture['lesson_id']) === 0 && dzn_p6_count('canonical_academy_obligations', 'source_lesson_id=%d', $noShowFixture['lesson_id']) === 0, 'A no-show must not create a stranded attendance case or academy obligation');
$noShowAudit = (string) $wpdb->get_var($wpdb->prepare("SELECT safe_detail FROM {$p}platform_audit_events WHERE aggregate_type='lesson' AND aggregate_id=%d AND event_type='admin_classroom.attendance_status_applied' ORDER BY id DESC LIMIT 1", $noShowFixture['lesson_id']));
dzn_p6_assert($statusAuditCount($noShowFixture['lesson_id']) === 1 && str_contains($noShowAudit, $noShowReason) && !str_contains($noShowAudit, $noShowReference), 'The status audit must retain the correction reason and only a digest of the evidence reference');
$noShowReplayBefore = $statusCommandCount($noShowFixture['lesson_id']);
$noShowReplay = $attendanceCommands->applyAttendanceStatus($noShowFixture['lesson_id'], $noShowFixture['schedule_version_id'], 'student_no_show', $noShowReference, $noShowReason);
dzn_p6_assert(!empty($noShowReplay['idempotent']) && $statusCommandCount($noShowFixture['lesson_id']) === $noShowReplayBefore && $statusAuditCount($noShowFixture['lesson_id']) === 1, 'A no-show replay must not duplicate outcomes, commands, completions, snapshots or audit rows');

// Interruption: delivered occurrence, completion, interruption compensation policy, and a
// multibyte Persian/ZWNJ correction reason retained verbatim in append-only audit JSON.
$interruptFixture = $statusFixture[2];
$multibyteReason = trim(str_repeat('حضور دانش‌آموز تأیید شد؛ ', 20));
dzn_p6_assert(mb_strlen($multibyteReason) <= 500 && strlen($multibyteReason) > 500 && $multibyteReason === trim($multibyteReason), 'The audit fixture must exceed 500 bytes, stay within 500 characters and contain no trimmed edge whitespace');
// Fail the append-only audit insert once to prove the surfaced failure and safe idempotent retry.
$auditFailFilter = static function (string $query): string {
    if (str_contains($query, 'platform_audit_events') && str_contains($query, 'admin_classroom.attendance_status_applied')) return '';
    return $query;
};
add_filter('query', $auditFailFilter, 10, 1);
$auditFailure = null;
try {
    $attendanceCommands->applyAttendanceStatus($interruptFixture['lesson_id'], $interruptFixture['schedule_version_id'], 'interruption', 'phase6-status-interrupt-' . $suffix, $multibyteReason);
} catch (Throwable $error) {
    $auditFailure = $error->getMessage();
}
remove_filter('query', $auditFailFilter, 10);
dzn_p6_assert($auditFailure === 'attendance_status_audit_failed', 'An audit insert failure must surface as attendance_status_audit_failed after the canonical writes');
$interruptOutcome = $statusOutcome($interruptFixture['lesson_id']);
dzn_p6_assert($interruptOutcome !== null && (string) $interruptOutcome->outcome_code === 'interruption' && $statusLessonState($interruptFixture['lesson_id']) === 'completed' && $statusSnapshots($interruptFixture['lesson_id']) === 1 && $statusAuditCount($interruptFixture['lesson_id']) === 0, 'The canonical interruption outcome, completion and snapshot must persist while only the failed audit row is absent');
$interruptRetry = $attendanceCommands->applyAttendanceStatus($interruptFixture['lesson_id'], $interruptFixture['schedule_version_id'], 'interruption', 'phase6-status-interrupt-' . $suffix, $multibyteReason);
$interruptOutcome = $statusOutcome($interruptFixture['lesson_id']);
$interruptPay = $statusPayability($interruptFixture['lesson_id']);
dzn_p6_assert(!empty($interruptRetry['idempotent']) && $interruptOutcome !== null && (string) $interruptOutcome->outcome_code === 'interruption' && $statusLessonState($interruptFixture['lesson_id']) === 'completed' && $statusSnapshots($interruptFixture['lesson_id']) === 1, 'A retry after audit failure must converge on the single canonical outcome, completion and snapshot');
dzn_p6_assert($interruptPay !== null && (string) $interruptPay->disposition === 'payable' && (string) $interruptPay->basis_code === 'interruption', 'Interruption must derive payability from its declared policy');
$interruptAuditRaw = (string) $wpdb->get_var($wpdb->prepare("SELECT safe_detail FROM {$p}platform_audit_events WHERE aggregate_type='lesson' AND aggregate_id=%d AND event_type='admin_classroom.attendance_status_applied' ORDER BY id DESC LIMIT 1", $interruptFixture['lesson_id']));
$interruptAudit = json_decode($interruptAuditRaw, true);
dzn_p6_assert($statusAuditCount($interruptFixture['lesson_id']) === 1 && is_array($interruptAudit) && ($interruptAudit['correction_reason'] ?? null) === $multibyteReason && str_contains($multibyteReason, 'دانش‌آموز'), 'A multibyte Persian/ZWNJ correction reason must survive audit JSON encoding verbatim after the retry');

// Review required then legitimate correction to teacher/academy non-delivery (authorised Lesson).
$reviewFixture = $statusFixture[3];
$attendanceCommands->applyAttendanceStatus($reviewFixture['lesson_id'], $reviewFixture['schedule_version_id'], 'review_required', 'phase6-status-review-' . $suffix, 'Attendance evidence needs review');
$reviewOutcome = $statusOutcome($reviewFixture['lesson_id']);
$reviewCase = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d", $reviewFixture['lesson_id'], $reviewFixture['schedule_version_id']));
dzn_p6_assert($reviewOutcome !== null && (string) $reviewOutcome->outcome_code === 'review_required' && $statusLessonState($reviewFixture['lesson_id']) === 'authorised' && $reviewCase !== null && (string) $reviewCase->state === 'adjudicated', 'Review required must block completion and leave the attendance case adjudicated');
dzn_p6_assert($statusSnapshots($reviewFixture['lesson_id']) === 0 && $statusAuditCount($reviewFixture['lesson_id']) === 1, 'Review required must not capture a Finance snapshot and must record its audit');
$attendanceCommands->applyAttendanceStatus($reviewFixture['lesson_id'], $reviewFixture['schedule_version_id'], 'teacher_non_delivery', 'phase6-status-review-to-nondelivery-' . $suffix, 'Teacher did not deliver the class');
$reviewNonDelivery = $statusOutcome($reviewFixture['lesson_id']);
dzn_p6_assert($reviewNonDelivery !== null && (string) $reviewNonDelivery->outcome_code === 'teacher_non_delivery' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d", $reviewFixture['lesson_id'])) === 2, 'Correcting review_required to teacher_non_delivery must append the canonical outcome history');
dzn_p6_assert(dzn_p6_count('canonical_academy_obligations', "source_lesson_id=%d AND state='owed'", $reviewFixture['lesson_id']) === 1 && $statusLessonState($reviewFixture['lesson_id']) === 'authorised', 'Teacher non-delivery must owe exactly one academy obligation and keep completion blocked');
// Simulate the durable partial-failure state: effective outcome already matches the requested
// status while the case was left settlement_pending before its final adjudication decision.
$reviewCaseForPartial = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d", $reviewFixture['lesson_id'], $reviewFixture['schedule_version_id']));
$wpdb->update($p . 'canonical_attendance_cases', array('state' => 'settlement_pending'), array('id' => (int) $reviewCaseForPartial->id));
$partialRetry = $attendanceCommands->applyAttendanceStatus($reviewFixture['lesson_id'], $reviewFixture['schedule_version_id'], 'teacher_non_delivery', 'phase6-status-partial-converge-' . $suffix, 'Converge the interrupted adjudication without duplicate obligation');
$reviewCaseConverged = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d", (int) $reviewCaseForPartial->id));
dzn_p6_assert(!empty($partialRetry['converged']) && (string) $reviewCaseConverged->state === 'adjudicated' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d", $reviewFixture['lesson_id'])) === 2 && dzn_p6_count('canonical_academy_obligations', "source_lesson_id=%d AND state='owed'", $reviewFixture['lesson_id']) === 1, 'A retry with an already-matching effective outcome must converge the case to adjudicated without duplicate outcomes or obligations');
$removalAttempt = null;
try { $attendanceCommands->applyAttendanceStatus($reviewFixture['lesson_id'], $reviewFixture['schedule_version_id'], 'delivered', 'phase6-status-remove-obligation-' . $suffix, 'Attempt to remove the obligation'); }
catch (Throwable $error) { $removalAttempt = $error->getMessage(); }
dzn_p6_assert($removalAttempt === 'academy_obligation_cannot_be_removed' && (string) $statusOutcome($reviewFixture['lesson_id'])->outcome_code === 'teacher_non_delivery', 'An academy obligation must not be removed by the attendance selector');

// Fresh teacher non-delivery and obligation protections (no completion, no Finance snapshot).
$nonDeliveryFixture = $statusFixture[4];
$attendanceCommands->applyAttendanceStatus($nonDeliveryFixture['lesson_id'], $nonDeliveryFixture['schedule_version_id'], 'teacher_non_delivery', 'phase6-status-nondelivery-' . $suffix, 'Academy could not deliver the class');
dzn_p6_assert((string) $statusOutcome($nonDeliveryFixture['lesson_id'])->outcome_code === 'teacher_non_delivery' && dzn_p6_count('canonical_academy_obligations', "source_lesson_id=%d AND state='owed'", $nonDeliveryFixture['lesson_id']) === 1 && $statusSnapshots($nonDeliveryFixture['lesson_id']) === 0, 'Teacher non-delivery must create one obligation without completing or snapshotting the Lesson');
foreach (array('review_required', 'student_no_show') as $blockedStatus) {
    $blockedError = null;
    try { $attendanceCommands->applyAttendanceStatus($nonDeliveryFixture['lesson_id'], $nonDeliveryFixture['schedule_version_id'], $blockedStatus, 'phase6-status-blocked-' . $blockedStatus . '-' . $suffix, 'Attempt to remove the obligation'); }
    catch (Throwable $error) { $blockedError = $error->getMessage(); }
    dzn_p6_assert($blockedError === 'academy_obligation_cannot_be_removed', 'An existing academy obligation must block ' . $blockedStatus . ' removal; got ' . var_export($blockedError, true));
}
dzn_p6_assert($statusAuditCount($nonDeliveryFixture['lesson_id']) === 1, 'Refused obligation-removal attempts must not write status audit rows');

// No attendance change closes an open case without canonical outcome/completion/Finance;
// reassessment remains available only on an open case.
$noChangeFixture = $statusFixture[5];
$intake = new CanonicalAttendanceIntakeService();
$intake->submitClaim($noChangeFixture['lesson_id'], $noChangeFixture['schedule_version_id'], array(
    'claim_kind' => 'attendance_claim', 'observed_at' => $noChangeFixture['end'],
    'reason_code' => 'phase6_staff_claim', 'evidence_reference' => 'phase6-status-claim-nochange-' . $suffix,
), dzn_p6_key('status-claim-nochange'), true);
$attendanceCommands->applyAttendanceStatus($noChangeFixture['lesson_id'], $noChangeFixture['schedule_version_id'], 'record_no_change', 'phase6-status-nochange-' . $suffix, 'No canonical attendance change is needed');
$noChangeCase = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d", $noChangeFixture['lesson_id'], $noChangeFixture['schedule_version_id']));
dzn_p6_assert($noChangeCase !== null && (string) $noChangeCase->state === 'closed_no_change', 'No attendance change must close the attendance case without canonical change');
dzn_p6_assert($statusOutcome($noChangeFixture['lesson_id']) === null && $statusLessonState($noChangeFixture['lesson_id']) === 'authorised' && $statusSnapshots($noChangeFixture['lesson_id']) === 0, 'No attendance change must leave the Lesson, delivery outcome and Finance untouched');
$closedReassess = null;
try { $attendanceCommands->applyAttendanceStatus($noChangeFixture['lesson_id'], $noChangeFixture['schedule_version_id'], 'reassess', 'phase6-status-reassess-closed-' . $suffix, 'Reassess a closed case'); }
catch (Throwable $error) { $closedReassess = $error->getMessage(); }
dzn_p6_assert($closedReassess === 'attendance_case_not_confirmable', 'Reassess must not reopen a closed attendance case');
$noChangeReplayBefore = $statusCommandCount($noChangeFixture['lesson_id']);
$noChangeReplay = $attendanceCommands->applyAttendanceStatus($noChangeFixture['lesson_id'], $noChangeFixture['schedule_version_id'], 'record_no_change', 'phase6-status-nochange-' . $suffix, 'No canonical attendance change is needed');
dzn_p6_assert(!empty($noChangeReplay['idempotent']) && $statusCommandCount($noChangeFixture['lesson_id']) === $noChangeReplayBefore && $statusAuditCount($noChangeFixture['lesson_id']) === 1, 'A no-change replay must not duplicate outcomes, commands or audit rows');

// Reassess an open case, then settle delivered through the same selector.
$reassessFixture = $statusFixture[6];
$intake->submitClaim($reassessFixture['lesson_id'], $reassessFixture['schedule_version_id'], array(
    'claim_kind' => 'attendance_claim', 'observed_at' => $reassessFixture['end'],
    'reason_code' => 'phase6_staff_claim', 'evidence_reference' => 'phase6-status-claim-reassess-' . $suffix,
), dzn_p6_key('status-claim-reassess'), true);
$reassessBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions d INNER JOIN {$p}canonical_attendance_cases c ON c.id=d.case_id WHERE c.lesson_id=%d", $reassessFixture['lesson_id']));
$reassessKey = 'phase6-status-reassess-' . $suffix;
$reassessReason = 'Reassess the reported evidence';
$reassessApplied = $attendanceCommands->applyAttendanceStatus($reassessFixture['lesson_id'], $reassessFixture['schedule_version_id'], 'reassess', $reassessKey, $reassessReason);
$reassessCase = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d", $reassessFixture['lesson_id'], $reassessFixture['schedule_version_id']));
$reassessAfter = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions d INNER JOIN {$p}canonical_attendance_cases c ON c.id=d.case_id WHERE c.lesson_id=%d", $reassessFixture['lesson_id']));
dzn_p6_assert(($reassessApplied['attendance_status'] ?? '') === 'reassess' && $reassessCase !== null && (string) $reassessCase->state === 'ready_for_review' && $reassessAfter > $reassessBefore, 'Reassess must append the current evidence assessment and keep the case visible for review');
$reassessReplayBefore = $statusCommandCount($reassessFixture['lesson_id']);
$attendanceCommands->applyAttendanceStatus($reassessFixture['lesson_id'], $reassessFixture['schedule_version_id'], 'reassess', $reassessKey, $reassessReason);
dzn_p6_assert($statusCommandCount($reassessFixture['lesson_id']) === $reassessReplayBefore && $statusAuditCount($reassessFixture['lesson_id']) === 1, 'A reassess replay must not duplicate commands, outcomes or audit rows');
$attendanceCommands->applyAttendanceStatus($reassessFixture['lesson_id'], $reassessFixture['schedule_version_id'], 'delivered', 'phase6-status-delivered-' . $suffix, 'Confirmed attended after reassessment');
$reassessCaseAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d", $reassessFixture['lesson_id'], $reassessFixture['schedule_version_id']));
dzn_p6_assert($reassessCaseAfter !== null && (string) $reassessCaseAfter->state === 'settled' && (string) $statusOutcome($reassessFixture['lesson_id'])->outcome_code === 'delivered' && $statusLessonState($reassessFixture['lesson_id']) === 'completed' && $statusSnapshots($reassessFixture['lesson_id']) === 1, 'Delivered after reassessment must settle the case, complete the Lesson and capture one snapshot');
$deliveredPay = $statusPayability($reassessFixture['lesson_id']);
dzn_p6_assert($deliveredPay !== null && (string) $deliveredPay->disposition === 'payable' && (string) $deliveredPay->basis_code === 'delivered_occurrence', 'Delivered status must derive payable delivered_occurrence');
// Repeated completed-lesson review/dispute and settlement-correction cycles: every legitimate
// transition gets its own canonical delivery command key and preserves one completion/snapshot.
$attendanceCommands->applyAttendanceStatus($reassessFixture['lesson_id'], $reassessFixture['schedule_version_id'], 'review_required', 'phase6-status-dispute-1-' . $suffix, 'Dispute the completed attendance decision');
dzn_p6_assert((string) $statusOutcome($reassessFixture['lesson_id'])->outcome_code === 'review_required' && $statusLessonState($reassessFixture['lesson_id']) === 'completed' && (int) $wpdb->get_var($wpdb->prepare("SELECT reconciles_completion_event_id FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d AND applicable_slot=1", $reassessFixture['lesson_id'])) > 0 && (string) $statusPayability($reassessFixture['lesson_id'])->basis_code === 'delivery_review_required', 'Dispute on a completed Lesson must append review_required with completion lineage and pending payability');
$attendanceCommands->applyAttendanceStatus($reassessFixture['lesson_id'], $reassessFixture['schedule_version_id'], 'delivered', 'phase6-status-settle-1-' . $suffix, 'Resolve the first dispute to delivered');
dzn_p6_assert((string) $statusOutcome($reassessFixture['lesson_id'])->outcome_code === 'delivered' && (string) $statusPayability($reassessFixture['lesson_id'])->basis_code === 'delivered_occurrence' && dzn_p6_count('canonical_lesson_lifecycle_events', "lesson_id=%d AND to_state='completed'", $reassessFixture['lesson_id']) === 1 && $statusSnapshots($reassessFixture['lesson_id']) === 1, 'The first dispute resolution must restore delivered payability without a second completion or snapshot');
$attendanceCommands->applyAttendanceStatus($reassessFixture['lesson_id'], $reassessFixture['schedule_version_id'], 'review_required', 'phase6-status-dispute-2-' . $suffix, 'Dispute the resolved attendance decision again');
dzn_p6_assert((string) $statusOutcome($reassessFixture['lesson_id'])->outcome_code === 'review_required' && (string) $statusPayability($reassessFixture['lesson_id'])->basis_code === 'delivery_review_required', 'A second dispute cycle must append review_required without a delivery command key collision');
$attendanceCommands->applyAttendanceStatus($reassessFixture['lesson_id'], $reassessFixture['schedule_version_id'], 'delivered', 'phase6-status-settle-2-' . $suffix, 'Resolve the second dispute to delivered');
dzn_p6_assert((string) $statusOutcome($reassessFixture['lesson_id'])->outcome_code === 'delivered' && (string) $statusPayability($reassessFixture['lesson_id'])->basis_code === 'delivered_occurrence' && dzn_p6_count('canonical_lesson_lifecycle_events', "lesson_id=%d AND to_state='completed'", $reassessFixture['lesson_id']) === 1 && $statusSnapshots($reassessFixture['lesson_id']) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d", $reassessFixture['lesson_id'])) === 5, 'A second settlement correction must converge on delivered with one completion and one snapshot across all five appended outcomes');

// Correct a no-show back to delivered append-only: one snapshot, one completion, updated payability.
$correctFixture = $statusFixture[7];
$attendanceCommands->applyAttendanceStatus($correctFixture['lesson_id'], $correctFixture['schedule_version_id'], 'student_no_show', 'phase6-status-correct-noshow-' . $suffix, 'Initial no-show record');
dzn_p6_assert($statusSnapshots($correctFixture['lesson_id']) === 1 && (string) $statusPayability($correctFixture['lesson_id'])->basis_code === 'student_no_show', 'The corrected class must first hold the no-show snapshot and policy evaluation');
$attendanceCommands->applyAttendanceStatus($correctFixture['lesson_id'], $correctFixture['schedule_version_id'], 'delivered', 'phase6-status-correct-delivered-' . $suffix, 'Verified attendance; correct the earlier no-show');
$correctOutcome = $statusOutcome($correctFixture['lesson_id']);
$correctCase = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d", $correctFixture['lesson_id'], $correctFixture['schedule_version_id']));
$correctPay = $statusPayability($correctFixture['lesson_id']);
dzn_p6_assert($correctOutcome !== null && (string) $correctOutcome->outcome_code === 'delivered' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d", $correctFixture['lesson_id'])) === 2, 'Correcting a no-show to delivered must append the delivery outcome history');
dzn_p6_assert($statusLessonState($correctFixture['lesson_id']) === 'completed' && dzn_p6_count('canonical_lesson_lifecycle_events', "lesson_id=%d AND to_state='completed'", $correctFixture['lesson_id']) === 1 && $statusSnapshots($correctFixture['lesson_id']) === 1, 'Correcting a no-show to delivered must keep one completion and one snapshot');
dzn_p6_assert($correctCase !== null && (string) $correctCase->state === 'settled' && $correctPay !== null && (string) $correctPay->disposition === 'payable' && (string) $correctPay->basis_code === 'delivered_occurrence', 'Correction to delivered must settle the attendance case and re-derive payable delivered_occurrence');
$correctReplayBefore = $statusCommandCount($correctFixture['lesson_id']);
$correctReplay = $attendanceCommands->applyAttendanceStatus($correctFixture['lesson_id'], $correctFixture['schedule_version_id'], 'delivered', 'phase6-status-correct-delivered-' . $suffix, 'Verified attendance; correct the earlier no-show');
dzn_p6_assert(!empty($correctReplay['idempotent']) && $statusCommandCount($correctFixture['lesson_id']) === $correctReplayBefore && $statusAuditCount($correctFixture['lesson_id']) === 2 && dzn_p6_count('canonical_attendance_cases', 'lesson_id=%d', $correctFixture['lesson_id']) === 1, 'A delivered correction replay must not duplicate outcomes, commands, completions, snapshots, cases or audit rows');
// Delivered -> student_no_show -> delivered correction cycle on the completed Lesson.
$attendanceCommands->applyAttendanceStatus($correctFixture['lesson_id'], $correctFixture['schedule_version_id'], 'student_no_show', 'phase6-status-delivered-to-noshow-' . $suffix, 'Correct the delivered status back to student no-show');
dzn_p6_assert((string) $statusOutcome($correctFixture['lesson_id'])->outcome_code === 'student_no_show' && (string) $statusPayability($correctFixture['lesson_id'])->basis_code === 'student_no_show' && $statusSnapshots($correctFixture['lesson_id']) === 1 && dzn_p6_count('canonical_lesson_lifecycle_events', "lesson_id=%d AND to_state='completed'", $correctFixture['lesson_id']) === 1, 'Delivered to no-show correction must append the outcome, keep one completion/snapshot and rederive no-show payability');
$attendanceCommands->applyAttendanceStatus($correctFixture['lesson_id'], $correctFixture['schedule_version_id'], 'delivered', 'phase6-status-noshow-to-delivered-2-' . $suffix, 'Restore delivered after the no-show correction');
$correctCaseFinal = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d", $correctFixture['lesson_id'], $correctFixture['schedule_version_id']));
dzn_p6_assert((string) $statusOutcome($correctFixture['lesson_id'])->outcome_code === 'delivered' && (string) $statusPayability($correctFixture['lesson_id'])->basis_code === 'delivered_occurrence' && $correctCaseFinal !== null && (string) $correctCaseFinal->state === 'settled' && $statusSnapshots($correctFixture['lesson_id']) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d", $correctFixture['lesson_id'])) === 4, 'Restoring delivered after a no-show correction must settle the existing case with one completion/snapshot and appended history');

// Completed Lesson reconciliation: teacher non-delivery preserves completion history, owes the
// academy obligation and cannot be undone either through the selector or directly.
$reconcileFixture = $statusFixture[8];
$attendanceCommands->applyAttendanceStatus($reconcileFixture['lesson_id'], $reconcileFixture['schedule_version_id'], 'delivered', 'phase6-status-reconcile-delivered-' . $suffix, 'Delivered class before late non-delivery reconciliation');
dzn_p6_assert((string) $statusOutcome($reconcileFixture['lesson_id'])->outcome_code === 'delivered' && $statusLessonState($reconcileFixture['lesson_id']) === 'completed' && $statusSnapshots($reconcileFixture['lesson_id']) === 1, 'The reconciliation fixture must complete as delivered first');
$attendanceCommands->applyAttendanceStatus($reconcileFixture['lesson_id'], $reconcileFixture['schedule_version_id'], 'teacher_non_delivery', 'phase6-status-reconcile-nondelivery-' . $suffix, 'Teacher did not deliver the completed class');
$reconcileOutcome = $statusOutcome($reconcileFixture['lesson_id']);
$reconcilePay = $statusPayability($reconcileFixture['lesson_id']);
$reconcileCase = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d", $reconcileFixture['lesson_id'], $reconcileFixture['schedule_version_id']));
dzn_p6_assert($reconcileOutcome !== null && (string) $reconcileOutcome->outcome_code === 'teacher_non_delivery' && (int) $reconcileOutcome->reconciles_completion_event_id > 0 && $statusLessonState($reconcileFixture['lesson_id']) === 'completed' && dzn_p6_count('canonical_academy_obligations', "source_lesson_id=%d AND state='owed'", $reconcileFixture['lesson_id']) === 1 && $statusSnapshots($reconcileFixture['lesson_id']) === 1, 'Completed-lesson teacher non-delivery must reconcile completion append-only, owe one obligation and keep one snapshot');
dzn_p6_assert($reconcilePay !== null && (string) $reconcilePay->disposition === 'non_payable' && (string) $reconcilePay->basis_code === 'academy_obligation' && $reconcileCase !== null && (string) $reconcileCase->state === 'adjudicated', 'Reconciled non-delivery must derive non-payable academy obligation and adjudicate the case');
$directUndoRefusal = null;
try {
    (new \Delnavazan\Platform\Core\Application\CanonicalLessonDeliveryService())->correct($reconcileFixture['lesson_id'], (int) $reconcileOutcome->id, array(
        'outcome_code' => 'delivered', 'reason_code' => 'attempt_undo_reconciliation', 'evidence_channel' => 'staff_record',
        'evidence_reference' => 'phase6-direct-undo-' . $suffix, 'evidence_at' => $reconcileFixture['end'],
    ), 'phase6-direct-undo-' . $suffix);
} catch (Throwable $error) {
    $directUndoRefusal = $error->getMessage();
}
dzn_p6_assert($directUndoRefusal === 'completion_reconciliation_cannot_be_undone', 'Direct delivery authority must refuse undoing a completion reconciliation; got ' . var_export($directUndoRefusal, true));
$selectorUndo = null;
try {
    $attendanceCommands->applyAttendanceStatus($reconcileFixture['lesson_id'], $reconcileFixture['schedule_version_id'], 'delivered', 'phase6-status-reconcile-undo-' . $suffix, 'Attempt to undo the completion reconciliation');
} catch (Throwable $error) {
    $selectorUndo = $error->getMessage();
}
dzn_p6_assert($selectorUndo === 'academy_obligation_cannot_be_removed' && (string) $statusOutcome($reconcileFixture['lesson_id'])->outcome_code === 'teacher_non_delivery' && dzn_p6_count('canonical_academy_obligations', "source_lesson_id=%d AND state='owed'", $reconcileFixture['lesson_id']) === 1, 'The attendance selector must not remove a reconciled academy obligation');

// Replacement/entitlement effects: only teacher non-delivery creates academy obligations;
// no replacement Lesson is issued automatically.
dzn_p6_assert(dzn_p6_count('lessons', "term_id=%d AND lesson_type='replacement'", $termId) === 0, 'Attendance status application must not issue an automatic replacement Lesson');
dzn_p6_assert(dzn_p6_count('canonical_academy_obligations', "source_lesson_id IN (%d,%d,%d)", $reviewFixture['lesson_id'], $nonDeliveryFixture['lesson_id'], $reconcileFixture['lesson_id']) === 3 && dzn_p6_count('canonical_academy_obligations', "source_lesson_id IN (%d,%d,%d,%d,%d)", $noShowFixture['lesson_id'], $interruptFixture['lesson_id'], $reassessFixture['lesson_id'], $correctFixture['lesson_id'], $noChangeFixture['lesson_id']) === 0, 'Only teacher/academy non-delivery may owe an academy obligation');

// Classes-tab read model exposes the selector for completed Lessons and the true canonical badge
// label for review/non-delivery outcomes.
$statusRead = (new AcademyTabReadService())->enrolments(50);
$statusEnrolment = null;
foreach ($statusRead as $row) if ((int) ($row['enrolment_id'] ?? 0) === $enrolmentId) { $statusEnrolment = $row; break; }
dzn_p6_assert($statusEnrolment !== null, 'The status fixture enrolment must remain readable in Academy Enrolments');
$statusClassesById = array();
foreach ((array) ($statusEnrolment['classes'] ?? array()) as $classRow) $statusClassesById[(int) $classRow['lesson_id']] = $classRow;
$completedStatusClass = (array) ($statusClassesById[$reassessFixture['lesson_id']] ?? array());
dzn_p6_assert(!empty($completedStatusClass['can_change_attendance']) && (string) ($completedStatusClass['status_label'] ?? '') === 'Delivered — attended', 'A completed ended Lesson must expose the canonical attendance selector and its true delivered label from the Classes tab');
$nonDeliveryStatusClass = (array) ($statusClassesById[$reconcileFixture['lesson_id']] ?? array());
dzn_p6_assert(!empty($nonDeliveryStatusClass['can_change_attendance']) && (string) ($nonDeliveryStatusClass['status_label'] ?? '') === 'Teacher/academy non-delivery', 'A completed reconciled non-delivery Lesson must expose the selector with the true non-delivery label instead of Delivered outcome recorded');

// A cancelled Lesson keeps Cancelled precedence even when an attendance case exists.
$cancelledLabelFixture = $statusFixture[10];
$wpdb->update($p . 'lessons', array('lifecycle_state' => 'cancelled'), array('id' => $cancelledLabelFixture['lesson_id']));
$cutoverPolicyId = (int) $wpdb->get_var("SELECT id FROM {$p}canonical_attendance_cutover_policies ORDER BY id DESC LIMIT 1");
$cancelledAssignmentId = (int) $wpdb->get_var($wpdb->prepare("SELECT teacher_assignment_id FROM {$p}lessons WHERE id=%d", $cancelledLabelFixture['lesson_id']));
dzn_p6_assert($cutoverPolicyId > 0 && $cancelledAssignmentId > 0, 'The cancelled-label fixture requires a cutover policy and assignment');
$wpdb->insert($p . 'canonical_attendance_cases', array(
    'uid' => Identifier::uid(), 'lesson_id' => $cancelledLabelFixture['lesson_id'], 'schedule_version_id' => $cancelledLabelFixture['schedule_version_id'],
    'enrolment_id' => $enrolmentId, 'term_id' => $termId, 'student_id' => $studentId, 'teacher_id' => $assignedTeacherId,
    'teacher_assignment_id' => $cancelledAssignmentId,
    'occurrence_start_utc' => $cancelledLabelFixture['start'], 'occurrence_end_utc' => $cancelledLabelFixture['end'],
    'window_end_utc' => gmdate('Y-m-d H:i:s', strtotime($cancelledLabelFixture['end'] . ' UTC') + 1800),
    'rule_version' => CanonicalAttendanceRule::RULE_VERSION, 'cutover_policy_id' => $cutoverPolicyId,
    'state' => 'ready_for_review', 'case_version' => 1, 'latest_decision_id' => null,
    'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
));
$statusReadCancelled = (new AcademyTabReadService())->enrolments(50);
$cancelledStatusClass = array();
foreach ($statusReadCancelled as $row) {
    if ((int) ($row['enrolment_id'] ?? 0) !== $enrolmentId) continue;
    foreach ((array) ($row['classes'] ?? array()) as $classRow) {
        if ((int) $classRow['lesson_id'] === $cancelledLabelFixture['lesson_id']) $cancelledStatusClass = $classRow;
    }
}
dzn_p6_assert((string) ($cancelledStatusClass['status_key'] ?? '') === 'cancelled' && (string) ($cancelledStatusClass['status_label'] ?? '') === 'Cancelled', 'A cancelled Lesson must keep the Cancelled badge label even when an attendance case exists');

// Applying a non-blocking outcome to a Lesson that already has an open attendance case must close
// that case with no canonical change (not leave a stale review-queue item), and replay idempotently.
$openCaseFixture = $statusFixture[11];
$intake->submitClaim($openCaseFixture['lesson_id'], $openCaseFixture['schedule_version_id'], array(
    'claim_kind' => 'attendance_claim', 'observed_at' => $openCaseFixture['end'],
    'reason_code' => 'phase6_open_case_claim', 'evidence_reference' => 'phase6-open-case-claim-' . $suffix,
), dzn_p6_key('status-open-case-claim'), true);
$openCaseBefore = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d", $openCaseFixture['lesson_id'], $openCaseFixture['schedule_version_id']));
dzn_p6_assert($openCaseBefore !== null && (string) $openCaseBefore->state === 'ready_for_review', 'The existing-case fixture must start with a reviewable attendance case');
$attendanceCommands->applyAttendanceStatus($openCaseFixture['lesson_id'], $openCaseFixture['schedule_version_id'], 'student_no_show', 'phase6-open-case-noshow-' . $suffix, 'Student did not attend; close the open review case');
$openCaseAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d", (int) $openCaseBefore->id));
dzn_p6_assert($openCaseAfter !== null && (string) $openCaseAfter->state === 'closed_no_change' && (string) $statusOutcome($openCaseFixture['lesson_id'])->outcome_code === 'student_no_show' && $statusLessonState($openCaseFixture['lesson_id']) === 'completed' && $statusSnapshots($openCaseFixture['lesson_id']) === 1 && $statusAuditCount($openCaseFixture['lesson_id']) === 1, 'A non-blocking outcome must close an existing open attendance case without stale review state and keep the canonical outcome/completion/Finance/audit');
$openCaseReplayBefore = $statusCommandCount($openCaseFixture['lesson_id']);
$openCaseReplay = $attendanceCommands->applyAttendanceStatus($openCaseFixture['lesson_id'], $openCaseFixture['schedule_version_id'], 'student_no_show', 'phase6-open-case-noshow-' . $suffix, 'Student did not attend; close the open review case');
$openCaseAfterReplay = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d", (int) $openCaseBefore->id));
dzn_p6_assert(!empty($openCaseReplay['idempotent']) && $statusCommandCount($openCaseFixture['lesson_id']) === $openCaseReplayBefore && $openCaseAfterReplay !== null && (string) $openCaseAfterReplay->state === 'closed_no_change' && $statusAuditCount($openCaseFixture['lesson_id']) === 1, 'Replaying a no-show after closing its existing case must not duplicate outcomes, commands, audit or reopen the case');

// One Finance statement over the completed status classes proves snapshot/payability/remuneration
// consistency without duplicated lines. The period is one second wide, covering only the four
// lessons whose occurrence starts exactly at the seeded policy instant (the other fixture lessons
// start one second later and are outside the half-open period).
$statementStart = $policyBase;
$statementEnd = gmdate('Y-m-d H:i:s', $policyBaseTs + 1);
$statementDraft = (new TeacherStatementService())->draft($assignedTeacherId, $statementStart, $statementEnd, dzn_p6_key('attendance-statement-draft'));
$statementTotals = (array) ($statementDraft['totals'] ?? array());
dzn_p6_assert(($statementDraft['state'] ?? '') === 'draft' && (int) ($statementTotals['total_line_count'] ?? 0) === 4 && (int) ($statementTotals['payable_line_count'] ?? 0) === 4 && (int) ($statementTotals['payable_amount_minor'] ?? 0) >= 20000, 'The attendance statuses must produce one payable Finance statement line per completed class without duplicates: ' . json_encode($statementDraft));
$statementIssued = (new TeacherStatementService())->issue((int) $statementDraft['statement_id'], dzn_p6_key('attendance-statement-issue'));
dzn_p6_assert(($statementIssued['state'] ?? '') === 'issued' && dzn_p6_count('finance_statement_lines', 'statement_id=%d', (int) $statementDraft['statement_id']) === 4, 'The completed attendance statement must issue with exactly four lines');

// Two-connection selector race: a cancellation holding the canonical occurrence locks must make
// the competing attendance status submission lose cleanly with no case, outcome, claim or audit.
$raceFixture = $statusFixture[9];
dzn_p6_assert(function_exists('proc_open'), 'The selector two-connection race requires proc_open in the disposable runtime');
$raceDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-status-selector-race-' . bin2hex(random_bytes(6));
dzn_p6_assert(mkdir($raceDir, 0700, true), 'The selector race fixture directory must be creatable');
$raceLocked = $raceDir . '/locked';
$raceStarted = $raceDir . '/started';
$raceErrorFile = $raceDir . '/child-error';
$raceEnv = getenv();
if (!is_array($raceEnv)) $raceEnv = array();
$raceEnv = array_merge($raceEnv, array(
    'DZN_ACADEMY_CANCEL_HOLD' => 'authority',
    'DZN_WP_ROOT' => ABSPATH,
    'DZN_CHILD_LESSON' => (string) $raceFixture['lesson_id'],
    'DZN_CHILD_VERSION' => (string) $raceFixture['schedule_version_id'],
    'DZN_CHILD_LOCKED' => $raceLocked,
    'DZN_CHILD_STARTED' => $raceStarted,
    'DZN_CHILD_ERROR' => $raceErrorFile,
    'DZN_CHILD_KEY' => 'phase6-selector-race-' . $suffix,
    'DZN_CHILD_REFERENCE' => 'phase6 selector race cancellation',
));
$raceChild = proc_open(array(PHP_BINARY, __DIR__ . '/academy-enrolment-cancel-hold.php'), array(
    1 => array('pipe', 'w'),
    2 => array('pipe', 'w'),
), $racePipes, null, $raceEnv);
dzn_p6_assert(is_resource($raceChild), 'The selector race child process must start');
$raceDeadline = microtime(true) + 20.0;
while (!is_file($raceLocked) && microtime(true) < $raceDeadline) usleep(50000);
dzn_p6_assert(is_file($raceLocked), 'The selector race child must hold the canonical occurrence locks');
file_put_contents($raceStarted, 'started');
$raceRefusal = null;
$raceStartedAt = microtime(true);
try {
    $attendanceCommands->applyAttendanceStatus($raceFixture['lesson_id'], $raceFixture['schedule_version_id'], 'delivered', 'phase6-status-race-delivered-' . $suffix, 'Competing selector delivery after cancellation');
} catch (Throwable $error) {
    $raceRefusal = $error->getMessage();
}
$raceElapsed = microtime(true) - $raceStartedAt;
$raceStdout = stream_get_contents($racePipes[1]);
$raceStderr = stream_get_contents($racePipes[2]);
fclose($racePipes[1]);
fclose($racePipes[2]);
$raceExit = proc_close($raceChild);
$raceError = is_file($raceErrorFile) ? trim((string) file_get_contents($raceErrorFile)) : '';
@unlink($raceLocked);
@unlink($raceStarted);
@unlink($raceErrorFile);
@rmdir($raceDir);
dzn_p6_assert($raceExit === 0 && $raceError === '', 'The selector race child must commit cleanly: ' . $raceError . ' ' . trim($raceStderr));
dzn_p6_assert(in_array($raceRefusal, array('stale_schedule_version', 'canonical_lesson_cancelled'), true), 'The losing selector status submission must be refused by the canonical occurrence guard; got ' . var_export($raceRefusal, true));
dzn_p6_assert($raceElapsed >= 1.5, 'The competing selector submission must reach the contested canonical lock, elapsed=' . $raceElapsed);
dzn_p6_assert($statusOutcome($raceFixture['lesson_id']) === null && $statusAuditCount($raceFixture['lesson_id']) === 0 && dzn_p6_count('canonical_attendance_cases', 'lesson_id=%d', $raceFixture['lesson_id']) === 0 && $statusLessonState($raceFixture['lesson_id']) === 'cancelled', 'A refused selector race must leave no outcome, audit or attendance case and preserve the committed cancellation');

// ---------------------------------------------------------------------------
// 10. Permission denial and direct Inspect refusal do not mutate records.
// ---------------------------------------------------------------------------
$limitedId = wp_create_user(
    'phase6-limited-' . $suffix,
    wp_generate_password(24),
    'phase6-limited-' . $suffix . '@example.invalid'
);
if (is_wp_error($limitedId)) throw new RuntimeException('Could not create the limited Phase 6 actor.');
$limited = new WP_User((int) $limitedId);
$limited->set_role('subscriber');
$limited->add_cap('dzn_access_enrolment_workspace');
$limited->add_cap('dzn_view_booking_requests');
$limited->add_cap('dzn_view_canonical_attendance_review');
wp_set_current_user((int) $limitedId);
$deniedCreate = null;
try {
    (new AcademyIntroCommandService())->create($studentId, $introCourse, (int) $teacherOne['id'], gmdate('Y-m-d', time() + 25 * 86400), '11:00', 'UTC', 'Unauthorized attempt', 'phone', 'phase6-denied-' . $suffix, $now, dzn_p6_key('denied-create'));
} catch (Throwable $error) {
    $deniedCreate = $error->getMessage();
}
dzn_p6_assert($deniedCreate === 'Unauthorized', 'A limited actor must be denied the total-override create command');
dzn_p6_assert(dzn_p6_count('booking_requests', 'student_id=%d', $studentId) === 1, 'A denied create must not create a booking request');
$deniedAttendance = null;
try {
    (new AcademyClassCommandService())->changeAttendance($classLessonId, $classVersionId, 'denied reference');
} catch (Throwable $error) {
    $deniedAttendance = $error->getMessage();
}
dzn_p6_assert($deniedAttendance === 'Unauthorized', 'Attendance-view-only must not confirm attendance');
dzn_p6_assert($counts() === $firstCounts, 'A denied attendance command must not mutate attendance evidence');
$deniedStatus = null;
try {
    (new AcademyClassCommandService())->applyAttendanceStatus($classLessonId, $classVersionId, 'student_no_show', 'denied-status-reference', 'Denied status selection');
} catch (Throwable $error) {
    $deniedStatus = $error->getMessage();
}
dzn_p6_assert($deniedStatus === 'Unauthorized', 'Attendance-view-only must not apply a canonical attendance status');
dzn_p6_assert($counts() === $firstCounts, 'A denied attendance status must not mutate attendance evidence');
$deniedTerm = null;
try {
    (new AcademyQuickActionService())->createTerm(array('enrolment_id' => $enrolmentId, 'evidence_reference' => 'denied-term-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s')), dzn_p6_key('denied-term'));
} catch (Throwable $error) {
    $deniedTerm = $error->getMessage();
}
dzn_p6_assert($deniedTerm === 'Unauthorized', 'A limited actor must not create a canonical Term');
dzn_p6_assert(dzn_p6_count('terms', 'enrolment_id=%d', $enrolmentId) === 1, 'A denied Term create must not change the Term count');
$deniedInspect = null;
try {
    (new RecordDiagnosticsReadService())->summary('term', $termId, 'academy');
} catch (Throwable $error) {
    $deniedInspect = $error->getMessage();
}
dzn_p6_assert($deniedInspect === 'Unauthorized', 'A direct Inspect id for a Term must be refused without the diagnostics capability');
wp_set_current_user(1);

// ---------------------------------------------------------------------------
// 11. Admin Inspect and final duplicate/notification honesty checks.
// ---------------------------------------------------------------------------
$diagnostics = new RecordDiagnosticsReadService();
$termSummary = $diagnostics->summary('term', $termId, 'term');
dzn_p6_assert(($termSummary['identity']['type_label'] ?? '') === 'Term', 'The exact Term diagnostics record must open for the authorized actor');
$termMarkdown = $diagnostics->markdown('term', $termId, 'term');
dzn_p6_assert(str_contains($termMarkdown, 'Source freshness and availability'), 'The copyable Term report must contain the source freshness section');
dzn_p6_assert(!str_contains($termMarkdown, 'phase6-student-' . $suffix . '@example.invalid'), 'The diagnostics report must not leak the Student contact address');
$classSummary = $diagnostics->summary('lesson', $classLessonId, 'lesson');
dzn_p6_assert(($classSummary['identity']['record_model'] ?? '') === 'canonical_term_lesson_v1', 'The exact Class diagnostics record must open for the authorized actor');
$finalCounts = array(
    'requests' => dzn_p6_count('booking_requests', 'student_id=%d', $studentId),
    'confirmations' => dzn_p6_count('booking_request_confirmations', 'booking_request_id=%d', $requestId),
    'outcomes' => dzn_p6_count('booking_request_intro_outcomes', 'booking_request_id=%d', $requestId),
    'enrolments' => dzn_p6_count('enrolments', 'student_id=%d', $studentId),
    'terms' => dzn_p6_count('terms', 'enrolment_id=%d', $enrolmentId),
    'lessons' => dzn_p6_count('lessons', 'term_id=%d', $termId),
    'attendance_cases' => $counts()['cases'],
    'attendance_outcomes' => $counts()['outcomes'],
    'renewal_cycles' => dzn_p6_count('renewal_cycles', 'recurring_enrolment_id=%d', $recurringId),
);
dzn_p6_assert($finalCounts === array(
    'requests' => 1, 'confirmations' => 1, 'outcomes' => 1, 'enrolments' => 1, 'terms' => 1,
    'lessons' => 12, 'attendance_cases' => 1, 'attendance_outcomes' => 1, 'renewal_cycles' => 1,
), 'The full Academy journey must leave no duplicate records: ' . json_encode($finalCounts));
$finalNotifications = (new NotificationDeliveryStatusReadService())->forBookingRequest($requestId);
$finalSummary = (array) ($finalNotifications['summary'] ?? array());
dzn_p6_assert((int) ($finalSummary[NotificationDeliveryStatusReadService::DELIVERY_CONFIRMED] ?? 0) === 0, 'The offline journey must never over-claim notification delivery');

echo "Academy dashboard Phase 6 runtime passed\n";
