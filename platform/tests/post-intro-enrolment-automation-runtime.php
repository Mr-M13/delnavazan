<?php
/**
 * Disposable production-path post-introductory enrolment automation proof.
 *
 * Run inside the offline WordPress runtime after the Phase-J fixture exists:
 *   DZN_POST_INTRO_RUNTIME_TEST=authority wp eval-file platform/tests/post-intro-enrolment-automation-runtime.php
 *
 * Synthetic local data only. It never contacts Stripe or Google. The Calendar projection uses the
 * real pending-mapping and HTTP-transport path, with WordPress's local HTTP seam returning one
 * failure followed by acknowledged deterministic event writes.
 */
if (getenv('DZN_POST_INTRO_RUNTIME_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Post-intro runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\{BookingRequestSubmissionService,CanonicalAttendanceIdempotency,CanonicalAttendanceIdentityService,CanonicalTermAuthorityService,CatalogueService,CommercialCatalogueService,CommercialOfferService,CommercialPatternService,CommercialPaymentService,CommercialPolicyService,CommercialSupport,InstalmentDeadlinePolicy,IntegrationSecretService,PostIntroContinuationService,PostIntroFulfilmentReadService,PostIntroPlanQuoteService,PostIntroPreparationService,PostIntroRecoveryService,PostIntroSystemActor,ProviderEvidenceSystemActor,ProviderIntegrationRule,ProviderIntegrationService,ProviderReferenceVault,StudentAcceptanceAuthorityService,StudentIdentityResolutionService,TeachingEligibilityService,TeacherAvailabilityService};
use Delnavazan\Platform\Core\Application\Checkout\{CheckoutSessionPort,StudentCheckoutInitiationService,StudentCommercialCheckoutReadService};
use Delnavazan\Platform\Core\Infrastructure\Repository\{CommercialAuthorityRepository,PostIntroRepository};
use Delnavazan\Platform\Integrations\{ContractProviderAdapters,PostIntroActivationWorker,PostIntroSettlementHook};
use Delnavazan\Platform\Integrations\GoogleWorkspace\{GoogleWorkspaceClassroomRule,MeetIntroAttendanceService,MeetOrganizerAuthority};
use Delnavazan\Platform\Portals\PortalAuthenticatedReadService;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$actor = 1;
$fixture = get_option('dzn_phase_2a2j_fixture');
if (!is_array($fixture) || empty($fixture['sources'][0]) || empty($fixture['teacherUsers'][0])) throw new RuntimeException('Phase-J fixture required');
// The disposable runtime does not activate the production theme. Load only the presentation
// boundary under test so the teacher view model is exercised against the real canonical read.
if (!function_exists('dzn_theme_platform_teacher_model')) {
    require_once dirname(__DIR__, 2) . '/theme/inc/teacher-portal.php';
    require_once dirname(__DIR__, 2) . '/theme/inc/platform-bridge.php';
}
// This is a disposable, standalone runtime. Reset only derived automation/commercial/schedule
// storage so repeated runs are deterministic; the Phase-J accepted Enrolments themselves remain.
foreach (array(
    'post_intro_activation_jobs','post_intro_plan_choices','post_intro_preparations','booking_request_intro_outcomes',
    'provider_integration_commands','provider_calendar_event_mappings','provider_meeting_mappings','provider_identity_mappings',
    'canonical_lesson_schedule_commands','canonical_lesson_schedule_versions','canonical_lesson_commands','canonical_lesson_lifecycle_events','lessons',
    'teacher_assignment_commands','teacher_assignment_lifecycle_events','teacher_assignments',
    'term_commands','term_lifecycle_events','terms',
    'commercial_commands','commercial_capacity_claim_intervals','commercial_capacity_claims','commercial_recurring_patterns',
    'commercial_obligation_settlements','commercial_payment_facts','commercial_payment_evidence','commercial_term_funding_plans',
    'commercial_entitlements','commercial_purchases','commercial_offer_obligations','commercial_offer_policies','commercial_offer_adjustments',
    'commercial_offers','commercial_promotion_redemptions','commercial_account_adjustment_events','commercial_account_adjustments',
    'commercial_promotions','commercial_prices','commercial_products','commercial_policies','commercial_account_roots','commercial_exceptions',
    'canonical_continuation_commands','canonical_continuation_interventions','canonical_continuation_reservations',
    'canonical_continuation_decisions','canonical_continuation_cases','canonical_continuation_slot_authorities',
) as $resetTable) {
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $p . $resetTable)) === $p . $resetTable) {
        $wpdb->query("DELETE FROM {$p}{$resetTable}");
    }
}
$source = $fixture['sources'][0];
$teacherId = (int) $source['teacher_id'];
$teacherUser = (int) $fixture['teacherUsers'][0];
$introCourse = (int) $source['course_id'];
$instrumentId = (int) $wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d", $introCourse));
if ($instrumentId < 1) throw new RuntimeException('Fixture instrument required');
$suffix = substr(hash('sha256', wp_generate_uuid4()), 0, 10);
$now = gmdate('Y-m-d H:i:s');

function dzn_pia_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function dzn_pia_key(string $label): string { return 'dzn-post-intro-' . $label . '-' . wp_generate_uuid4(); }
function dzn_pia_evidence(string $reference): array { return array('evidence_channel' => 'staff_record', 'evidence_reference' => $reference, 'evidence_at' => gmdate('Y-m-d H:i:s')); }

wp_set_current_user($actor);
add_filter('pre_wp_mail', static fn() => true);

// A. Actor identity is explicitly provisioned and ordinary runtime never creates or repairs it.
$expectActorFailure = static function (string $code, callable $attempt): void {
    $caught = null;
    try { $attempt(); } catch (Throwable $error) { $caught = $error; }
    dzn_pia_assert($caught !== null && $caught->getMessage() === $code, 'expected actor failure ' . $code . ', got ' . ($caught?->getMessage() ?? 'none'));
};
$bootstrapActorId = (int) get_option(PostIntroSystemActor::USER_OPTION);
dzn_pia_assert($bootstrapActorId > 0, 'the controlled bootstrap must provision the actor before runtime');

// This runtime is a genuine WP-CLI process, so the real-context bootstrap may provision. The
// impersonation regression (a web subscriber supplying an administrator ID/channel) is exercised
// by post-intro-system-actor-unit.php, where the non-WP-CLI context can be represented exactly.
$actorId = PostIntroSystemActor::provision();
dzn_pia_assert($actorId === $bootstrapActorId, 'explicit provisioning must be idempotent');
dzn_pia_assert($actorId > 0 && (int) get_option(PostIntroSystemActor::USER_OPTION) === $actorId, 'explicit administrator provisioning must bind the actor option');
$actorUser = get_user_by('id', $actorId);
dzn_pia_assert($actorUser instanceof WP_User, 'provisioned actor must exist');
dzn_pia_assert(get_user_meta($actorId, PostIntroSystemActor::USER_MARKER, true) === '1', 'provisioned actor must carry the plugin marker');
dzn_pia_assert(array_values(array_unique(array_map('strval', (array) $actorUser->roles))) === array(PostIntroSystemActor::ROLE), 'the actor must hold exactly one dedicated role');
$actorRole = get_role(PostIntroSystemActor::ROLE);
$actorRoleCaps = array_keys(array_filter((array) $actorRole->capabilities));
sort($actorRoleCaps);
$expectedActorCaps = PostIntroSystemActor::CAPABILITIES;
sort($expectedActorCaps);
dzn_pia_assert($actorRoleCaps === $expectedActorCaps, 'the actor role must hold exactly the allowlisted capability set');
$ranAs = 0;
PostIntroSystemActor::run(static function (int $id) use (&$ranAs): void { $ranAs = $id; });
dzn_pia_assert($ranAs === $actorId, 'the validated actor must run under its own principal');

// An extra role is a widened identity and must be rejected, not silently repaired at runtime.
$actorUser->add_role('administrator');
$expectActorFailure('post_intro_automation_actor_role_invalid', static fn() => PostIntroSystemActor::run(static fn() => true));
$actorId = PostIntroSystemActor::provision($actor, 'wp_cli');

// A direct user grant is rejected even when it is not part of the dedicated role.
$actorUser = get_user_by('id', $actorId);
$actorUser->add_cap('manage_options');
$expectActorFailure('post_intro_automation_actor_direct_grant', static fn() => PostIntroSystemActor::run(static fn() => true));
$actorId = PostIntroSystemActor::provision($actor, 'wp_cli');

// An unexpected capability on the dedicated role is rejected.
$actorRole = get_role(PostIntroSystemActor::ROLE);
$actorRole->add_cap('edit_posts');
$expectActorFailure('post_intro_automation_role_capability_invalid', static fn() => PostIntroSystemActor::run(static fn() => true));
$actorId = PostIntroSystemActor::provision($actor, 'wp_cli');

// A missing required permission is rejected rather than being added at runtime.
$actorRole = get_role(PostIntroSystemActor::ROLE);
$actorRole->remove_cap('dzn_manage_canonical_lessons');
$expectActorFailure('post_intro_automation_capability_missing', static fn() => PostIntroSystemActor::run(static fn() => true));
$actorId = PostIntroSystemActor::provision($actor, 'wp_cli');

// An unmarked account can never be adopted as the automation identity.
update_user_meta($actorId, PostIntroSystemActor::USER_MARKER, '0');
$expectActorFailure('post_intro_automation_actor_unverified', static fn() => PostIntroSystemActor::run(static fn() => true));
$actorId = PostIntroSystemActor::provision($actor, 'wp_cli');

// Missing configuration must fail closed without provisioning silently during runtime.
$roleBefore = get_role(PostIntroSystemActor::ROLE)->capabilities;
$usersBefore = count(get_users(array('fields' => 'ID')));
update_option(PostIntroSystemActor::USER_OPTION, 0, false);
$expectActorFailure('post_intro_automation_unconfigured', static fn() => PostIntroSystemActor::run(static fn() => true));
dzn_pia_assert((int) get_option(PostIntroSystemActor::USER_OPTION) === 0, 'runtime must not rewrite the actor option');
dzn_pia_assert(get_role(PostIntroSystemActor::ROLE)->capabilities === $roleBefore, 'runtime must not repair role capabilities');
dzn_pia_assert(count(get_users(array('fields' => 'ID'))) === $usersBefore, 'runtime must not create an actor user');
update_option(PostIntroSystemActor::USER_OPTION, $actorId, false);
PostIntroSystemActor::run(static fn() => true);
$standardCourse = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}courses WHERE instrument_id=%d AND course_type='standard' AND status='active' AND archived_at IS NULL ORDER BY id LIMIT 1", $instrumentId));
if ($standardCourse < 1) {
    $standardCourse = (new CatalogueService())->course(array(
        'instrument_id' => $instrumentId,
        'name_fa' => 'دورهٔ استاندارد آزمون',
        'name_en' => 'Synthetic Standard ' . $suffix,
        'course_type' => 'standard',
        'status' => 'active',
        'default_duration_minutes' => 60,
        'default_buffer_minutes' => 15,
    ));
}
(new TeachingEligibilityService())->setEligibility(array('teacher_id' => $teacherId, 'course_id' => $standardCourse, 'status' => 'active', 'reason_code' => 'synthetic_post_intro'));
$teacherTimezone = (string) $wpdb->get_var($wpdb->prepare("SELECT timezone FROM {$p}teachers WHERE id=%d", $teacherId));
if (!in_array($teacherTimezone, timezone_identifiers_list(), true)) $teacherTimezone = 'UTC';
try { (new TeacherAvailabilityService())->setProfile(array('teacher_id' => $teacherId, 'timezone' => $teacherTimezone, 'status' => 'active', 'reason_code' => 'synthetic_post_intro')); } catch (Throwable $ignored) {}
$wpdb->query($wpdb->prepare("DELETE FROM {$p}teacher_availability_rules WHERE teacher_id=%d", $teacherId));
$wpdb->query($wpdb->prepare("DELETE FROM {$p}teacher_availability_exceptions WHERE teacher_id=%d", $teacherId));
$availability = new TeacherAvailabilityService();
foreach (array(1, 2, 3, 4, 5, 6, 7) as $weekday) {
    $availability->setRecurringRule(array('teacher_id' => $teacherId, 'timezone' => $teacherTimezone, 'weekday' => $weekday, 'local_start_time' => '00:00:00', 'local_end_time' => '23:59:59', 'state' => 'requestable', 'status' => 'active', 'reason_code' => 'synthetic_post_intro'));
}
$catalogue = new CommercialCatalogueService();
$productId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_products WHERE course_id=%d AND status='active' AND archived_at IS NULL ORDER BY id LIMIT 1", $standardCourse));
if ($productId < 1) {
    $product = $catalogue->createProduct(array('course_id' => $standardCourse, 'name_fa' => 'محصول آزمون', 'name_en' => 'Synthetic product', 'status' => 'active', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'post-intro-product-' . $suffix, 'evidence_at' => $now), dzn_pia_key('product'));
    $productId = (int) $product['product_id'];
}
if (!$wpdb->get_row($wpdb->prepare("SELECT id FROM {$p}commercial_prices WHERE product_id=%d AND region_code='AU' AND active_slot=1 AND status='active' AND archived_at IS NULL LIMIT 1", $productId))) {
    $catalogue->setPrice(array('product_id' => $productId, 'region_code' => 'AU', 'amount_minor' => 12000, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'post-intro-price-' . $suffix, 'evidence_at' => $now), dzn_pia_key('price'));
}

/**
 * Create one synthetic confirmed introductory booking for an already-created fixture Student.
 *
 * @return array{request:int,student:int,principal:int,confirmation:string,delivery:int}
 */
$bookingSequence = 0;
$booking = function (string $label, int $hoursAgo, string $wallTime, ?string $futureDate = null) use ($wpdb, $p, $instrumentId, $introCourse, $teacherId, $actor, $suffix, $now, &$bookingSequence): array {
    wp_set_current_user($actor);
    $bookingSequence++;
    $futureDate ??= gmdate('Y-m-d', strtotime('+' . (14 + $bookingSequence) . ' days'));
    $submission = (new BookingRequestSubmissionService())->submitPublic(array(
        'requested_instrument_id' => $instrumentId,
        'selected_intro_course_id' => $introCourse,
        'full_name' => 'Synthetic Post Intro ' . $label,
        'email' => 'post-intro-' . $label . '-' . $suffix . '@phase-post-intro.invalid',
        'mobile' => '+61400000000',
        'country' => 'AU',
        'city' => 'Brisbane',
        'timezone' => 'UTC',
        'communication_language' => 'en',
        'whatsapp_same_as_mobile' => true,
        'whatsapp_number' => '',
        'privacy_notice_accepted' => true,
        'privacy_notice_version' => '2026-09-05',
        'adult_self_attested' => true,
        // Intake delivery happens before this fixture rewrites the confirmed time below. Keep
        // that temporary request outside the continuation's protected recurring slot (04:xx),
        // otherwise a later scenario is correctly declined as unavailable before its own
        // historical confirmation can be installed.
        'requested_times' => array(array('local_date' => $futureDate, 'local_start_time' => '12:17', 'timezone' => 'UTC')),
    ), dzn_pia_key('request-' . $label));
    $requestId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}booking_requests WHERE reference_code=%s", (string) $submission['request_reference']));
    dzn_pia_assert($requestId > 0, 'booking request persistence');
    $eventId = (new StudentIdentityResolutionService())->createAndResolve($requestId, array('display_name' => 'Synthetic Post Intro ' . $label), 'synthetic_fixture', 'synthetic_fixture', $now, $actor);
    $studentId = (int) $wpdb->get_var($wpdb->prepare("SELECT student_id FROM {$p}booking_requests WHERE id=%d", $requestId));
    dzn_pia_assert($studentId > 0, 'identity resolution must bind the Student');
    $userId = wp_insert_user(array(
        'user_login' => 'post-intro-' . $label . '-' . $suffix,
        'user_pass' => wp_generate_password(32, true, true),
        'user_email' => 'post-intro-' . $label . '-' . $suffix . '@principal.invalid',
        'role' => 'dzn_student',
    ));
    if (is_wp_error($userId)) throw new RuntimeException('Synthetic Student principal creation failed');
    $authority = new StudentAcceptanceAuthorityService();
    $authority->classify($studentId, 'adult', 'self_attestation', 'authenticated_platform', $now, $actor);
    $authority->establishPrincipal($studentId, (int) $userId, 'synthetic_fixture', 'synthetic_fixture', $now, $actor);

    $delivery = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_teacher_deliveries WHERE booking_request_id=%d LIMIT 1", $requestId));
    if (!$delivery) {
        // Allocation may leave a synthetic request unassigned when its generated date falls on a
        // weekday outside the fixture Teacher's availability. This fixture is not proving the
        // allocator; create the delivery row the confirmation scenario needs.
        $requestedTimeId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}booking_request_requested_times WHERE booking_request_id=%d ORDER BY sequence_number LIMIT 1", $requestId));
        dzn_pia_assert($requestedTimeId > 0, 'requested time required');
        $inserted = $wpdb->insert($p . 'booking_request_teacher_deliveries', array(
            'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
            'booking_request_id' => $requestId, 'requested_time_id' => $requestedTimeId,
            'teacher_id' => $teacherId, 'state' => 'pending_request', 'match_strength' => 'possible',
            'created_at' => $now, 'updated_at' => $now, 'responded_at' => null,
        ));
        dzn_pia_assert($inserted === 1, 'delivery fixture persistence');
        $delivery = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_teacher_deliveries WHERE booking_request_id=%d LIMIT 1", $requestId));
    }
    dzn_pia_assert($delivery !== null, 'intake delivery required');
    $deliveryId = (int) $delivery->id;
    $requestedTimeId = (int) $delivery->requested_time_id;
    $start = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC -' . $hoursAgo . ' hours'));
    $start = substr($start, 0, 11) . $wallTime;
    // The outcome service correctly refuses a class until it has ended. A start earlier in the
    // same hour can still have a future end (for example, a 04:05–04:35 class at 04:23), so the
    // fixture must prove the full confirmed interval is historical, not only its start.
    $end = gmdate('Y-m-d H:i:s', strtotime($start . ' UTC +30 minutes'));
    if ($end > $now) {
        $start = gmdate('Y-m-d H:i:s', strtotime($start . ' UTC -1 day'));
        $end = gmdate('Y-m-d H:i:s', strtotime($start . ' UTC +30 minutes'));
    }
    $occupied = gmdate('Y-m-d H:i:s', strtotime($end . ' UTC +15 minutes'));
    $localDate = substr($start, 0, 10);
    dzn_pia_assert($wpdb->update($p . 'booking_request_requested_times', array('local_date' => $localDate, 'local_start_time' => $wallTime, 'timezone' => 'UTC', 'starts_at_utc' => $start, 'instructional_ends_at_utc' => $end, 'occupied_ends_at_utc' => $occupied), array('id' => $requestedTimeId)) === 1, 'requested time import');
    dzn_pia_assert($wpdb->update($p . 'booking_requests', array('student_id' => $studentId, 'lifecycle_status' => 'closed', 'resolution_state' => 'teacher_confirmed', 'updated_at' => $now, 'updated_by' => $actor), array('id' => $requestId)) === 1, 'booking request confirmation state');
    dzn_pia_assert($wpdb->update($p . 'booking_request_contact_snapshots', array('adult_self_attested' => 1), array('booking_request_id' => $requestId, 'snapshot_sequence' => 1)) !== false, 'adult attestation persistence');
    // The production allocation rotates Teachers. This synthetic historical
    // confirmation deliberately belongs to the fixture Teacher used below.
    dzn_pia_assert($wpdb->update($p . 'booking_request_teacher_deliveries', array('teacher_id' => $teacherId, 'state' => 'confirmed', 'updated_at' => $now, 'responded_at' => $now), array('id' => $deliveryId)) !== false, 'delivery confirmation');
    $wpdb->update($p . 'booking_allocation_offers', array('teacher_id' => $teacherId, 'state' => 'accepted', 'active_slot' => null, 'responded_at' => $now), array('booking_request_id' => $requestId, 'state' => 'pending'));
    $confirmationUid = \Delnavazan\Platform\Core\Support\Identifier::uid();
    dzn_pia_assert($wpdb->insert($p . 'booking_request_confirmations', array('uid' => $confirmationUid, 'delivery_id' => $deliveryId, 'booking_request_id' => $requestId, 'requested_time_id' => $requestedTimeId, 'teacher_id' => $teacherId, 'connection_id' => 0, 'state' => 'confirmed', 'version' => 1, 'starts_at_utc' => $start, 'ends_at_utc' => $end, 'schedule_timezone' => 'UTC', 'local_wall_date' => $localDate, 'local_wall_time' => $wallTime, 'provider_code' => 'google_calendar', 'provider_event_digest' => null, 'failure_reason_code' => null, 'attempt_count' => 0, 'next_attempt_at' => null, 'confirmed_at' => $now, 'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor)) === 1, 'confirmation persistence');
    return array('request' => $requestId, 'student' => $studentId, 'principal' => (int) $userId, 'confirmation' => $confirmationUid, 'delivery' => $deliveryId);
};

$preparations = new PostIntroPreparationService();
$continuations = new PostIntroContinuationService();
$repository = new PostIntroRepository();
/**
 * PostIntroPreparationService::prepare() sets `state='preparing'` and takes an advisory lock with a
 * zero-second timeout. When another attempt owns the lock it deliberately returns the durable state
 * without preparing, so a caller that reads the row once can observe `preparing` and then be refused
 * by continue() with post_intro_invitation_not_ready. That is correct service behaviour and a real
 * asynchronous post-condition; the fixture must wait for it instead of asserting it synchronously.
 *
 * Retry prepare() (which is idempotent) until the preparation leaves `preparing`, bounded so a real
 * failure still fails the suite.
 */
$awaitPreparation = function (callable $lookup) use ($preparations): object {
    $deadline = microtime(true) + 15.0;
    $last = null;
    do {
        $preparation = $lookup();
        if (!$preparation) throw new RuntimeException('preparation required');
        if ((string) $preparation->state !== 'preparing') return $preparation;
        try {
            $preparations->prepare((int) $preparation->outcome_id);
        } catch (Throwable $error) {
            $last = $error;   // lock unavailable or a transient write failure; retry within the bound
        }
        usleep(250000);
    } while (microtime(true) < $deadline);
    $preparation = $lookup();
    if (!$preparation || (string) $preparation->state === 'preparing') {
        throw new RuntimeException('preparation did not leave preparing within the bounded wait' . ($last !== null ? ': ' . $last->getMessage() : ''));
    }
    return $preparation;
};
/**
 * Name the interval that blocked a preparation.
 *
 * A refused preparation historically reported only `teacher_slot_conflict`, which
 * is the service being correct about a real collision but is indistinguishable from
 * a fixture collision between two synthetic intros. Resolve the slot the
 * preparation wanted and print every canonical and booking occupancy inside it, so
 * the next failure names the fixture pair instead of needing a bisect.
 */
$explainConflict = function (object $preparation) use ($repository, $teacherId): string {
    $text = 'state=' . (string) ($preparation->state ?? '') . ' code=' . (string) ($preparation->exception_code ?? '') . ' detail=' . (string) ($preparation->exception_detail ?? '');
    try {
        $introLessonId = (int) ($preparation->intro_lesson_id ?? 0);
        $slot = $introLessonId > 0 ? $repository->slotAuthorityForIntro($introLessonId) : null;
        if (!$slot) return $text . ' slot=unavailable';
        $from = (string) $slot->starts_at_utc;
        $until = (string) ($slot->occupied_ends_at_utc ?? $slot->ends_at_utc);
        $text .= ' wanted=' . $from . '..' . $until;
        foreach ((new \Delnavazan\Platform\Core\Application\CanonicalTeacherOccupancyReadService())->inRange($teacherId, $from, $until) as $row) {
            $text .= ' | canonical=' . wp_json_encode($row);
        }
        foreach ((new \Delnavazan\Platform\Core\Infrastructure\Repository\TeacherBookingOccupancyQuery())->conflictsRange($teacherId, $from, $until) as $row) {
            $text .= ' | booking=' . wp_json_encode($row);
        }
    } catch (Throwable $diagnosisError) {
        // Diagnosis must never mask the failure it describes.
        $text .= ' diagnosis-failed=' . $diagnosisError->getMessage();
    }
    return $text;
};

$continuePrepared = function (string $uid, int $principal, string $plan = 'full') use ($repository, $continuations, $awaitPreparation, $explainConflict): array {
    wp_set_current_user($principal);
    // continue() reads the row again, so a concurrent prepare() attempt can move it back to
    // `preparing` between our wait and the call. Retry the documented refusal for the same bounded
    // window instead of failing on the race; any other refusal is rethrown unchanged.
    $deadline = microtime(true) + 15.0;
    do {
        $preparation = $awaitPreparation(static fn() => $repository->preparationByUid($uid));
        $quote = (new \Delnavazan\Platform\Core\Application\PostIntroPlanQuoteService())->forPreparation($preparation, (int) $preparation->student_id);
        try {
            return $continuations->continue($uid, true, $plan, (string) $quote['quote_token'], $plan === 'two_instalments');
        } catch (\InvalidArgumentException $error) {
            if ($error->getMessage() !== 'post_intro_invitation_not_ready') throw $error;
            usleep(250000);
        }
    } while (microtime(true) < $deadline);
    $final = $repository->preparationByUid($uid);
    throw new RuntimeException('continue() kept refusing post_intro_invitation_not_ready; ' . $explainConflict($final));
};

// A. Delivered intro -> preparation, student payment action, verified settlement, activation.
//
// The wall clock is not free to choose: the preparation holds the next weekly occurrence of this
// intro as real Teacher capacity, and that hold lasts the standard course's duration plus buffer
// (60 + 15 = 75 minutes), so a 04:mm intro occupies [04:mm, 05:mm + 15). Two fixture windows sit
// beside it for the whole run: the automatic-attendance intro at 03:10 (its hold ends 04:25) and
// the expiry intro at 06:05 (its hold ends 07:20). The minute is fixed rather than random so a
// failure is reproducible: 04:30 leaves five minutes above the 03:10 hold and twenty below the
// 06:05 hold, and still tolerates a 75- or 90-minute hold.
$mainWall = '04:30:00';
$main = $booking('main', 2, $mainWall);
wp_set_current_user($teacherUser);
$outcome = $preparations->recordTeacherOutcome($main['confirmation'], $teacherId, 'delivered', 'Synthetic delivered intro');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT recorded_by FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", (int) $main['request'])) === $teacherUser, 'teacher outcome must record the authenticated WordPress actor');
$prep = $awaitPreparation(static fn() => $repository->preparationByBooking($main['request']));
dzn_pia_assert($prep !== null, 'preparation row');
dzn_pia_assert((string) $prep->state === 'prepared', 'delivered intro must prepare the continuation, got ' . (string) ($prep->state ?? 'missing'));
$prepUid = (string) $prep->uid;
dzn_pia_assert((int) $prep->intro_lesson_id > 0, 'intro lesson provenance');
dzn_pia_assert((string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$p}lessons WHERE id=%d", (int) $prep->intro_lesson_id)) === 'completed', 'intro lesson must be genuinely completed');
$bookedIntroCourse = (int) $wpdb->get_var($wpdb->prepare("SELECT selected_intro_course_id FROM {$p}booking_requests WHERE id=%d", (int) $main['request']));
$introLessonCourse = (int) $wpdb->get_var($wpdb->prepare("SELECT course_id FROM {$p}lessons WHERE id=%d", (int) $prep->intro_lesson_id));
dzn_pia_assert($bookedIntroCourse > 0 && $introLessonCourse === $bookedIntroCourse, 'the introductory Lesson must keep the booked introductory Course');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_continuation_slot_authorities WHERE intro_lesson_id=%d", (int) $prep->intro_lesson_id)) === 1, 'one first-regular-slot authority');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}proposal_versions WHERE proposal_option_id=%d", (int) $prep->proposal_option_id)) === 1, 'one initial proposal version');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_student_notifications WHERE delivery_id=%d AND notification_kind='post_intro_invitation'", (int) $main['delivery'])) === 1, 'durable continuation invitation');

$card = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $main['student']);
dzn_pia_assert(count($card) === 1 && $card[0]['state'] === 'ready' && $card[0]['actionable'] === true, 'Student Portal must expose one ready payment action');

// A real, read-only SELECT failure on disposable MariaDB must not become "no invitation".
// The WordPress query filter changes only this synthetic test's SELECT target.
wp_set_current_user((int) $main['principal']);
$baselineRead = (new PortalAuthenticatedReadService())->student();
dzn_pia_assert(count($baselineRead['post_intro'] ?? array()) === 1 && ($baselineRead['read_health']['post_intro']['state'] ?? '') === 'ok', 'normal post-intro read must remain available');
$injectMissingTable = static function (string $sql) use ($p): string {
    $target = "FROM {$p}post_intro_preparations p";
    return str_contains($sql, $target)
        ? str_replace($target, "FROM {$p}task02_missing_preparations p", $sql)
        : $sql;
};
add_filter('query', $injectMissingTable);
$oldSuppression = $wpdb->suppress_errors(true);
try {
    $failedRead = (new PortalAuthenticatedReadService())->student();
} finally {
    remove_filter('query', $injectMissingTable);
    $wpdb->suppress_errors($oldSuppression);
}
dzn_pia_assert(($failedRead['read_health']['post_intro']['state'] ?? '') === 'unavailable' && $failedRead['post_intro'] === array(), 'database SELECT failure must be explicitly unavailable');
dzn_pia_assert(($failedRead['read_health']['reschedule_proposals']['state'] ?? '') === 'ok', 'independent reschedule read must survive post-intro outage');
$restoredRead = (new PortalAuthenticatedReadService())->student();
dzn_pia_assert(count($restoredRead['post_intro'] ?? array()) === 1 && ($restoredRead['read_health']['post_intro']['state'] ?? '') === 'ok', 'transient post-intro database outage must recover without mutation');

$injectMissingReschedule = static function (string $sql) use ($p): string {
    $target = "FROM {$p}lesson_reschedule_proposals r";
    return str_contains($sql, $target)
        ? str_replace($target, "FROM {$p}task02_missing_reschedule_proposals r", $sql)
        : $sql;
};
add_filter('query', $injectMissingReschedule);
$oldSuppression = $wpdb->suppress_errors(true);
try {
    $failedReschedule = (new PortalAuthenticatedReadService())->student();
} finally {
    remove_filter('query', $injectMissingReschedule);
    $wpdb->suppress_errors($oldSuppression);
}
dzn_pia_assert(($failedReschedule['read_health']['reschedule_proposals']['state'] ?? '') === 'unavailable', 'reschedule SELECT failure must be explicitly unavailable');
dzn_pia_assert(count($failedReschedule['post_intro'] ?? array()) === 1, 'post-intro invitation must survive independent reschedule outage');
dzn_pia_assert(($restoredRead['post_intro'][0]['reference'] ?? '') === ((new PortalAuthenticatedReadService())->student()['post_intro'][0]['reference'] ?? ''), 'failure and retry must not change invitation identity');


// Cross-student authorization is rejected before any commercial mutation (cross_student).
$otherStudentId = (int) $fixture['sources'][1]['student_id'];
$otherUser = (int) $wpdb->get_var($wpdb->prepare("SELECT wordpress_user_id FROM {$p}student_principal_links WHERE student_id=%d AND status='active' AND active_slot=1 LIMIT 1", $otherStudentId));
dzn_pia_assert($otherUser > 0, 'second Student principal required');
wp_set_current_user($otherUser);
$crossCaught = null;
try { $continuations->continue($prepUid, true); } catch (Throwable $e) { $crossCaught = $e; }
dzn_pia_assert($crossCaught !== null && $crossCaught->getMessage() === 'Unauthorized', 'cross-student continuation must be rejected');

wp_set_current_user((int) $main['principal']);
$action = $continuePrepared($prepUid, (int) $main['principal']);
dzn_pia_assert(in_array($action['state'], array('checkout_pending', 'payment_received'), true), 'Student action must reach the canonical offer');
$prep = $repository->preparationByUid($prepUid);
dzn_pia_assert((int) $prep->offer_id > 0 && (int) $prep->continuation_case_id > 0 && (int) $prep->pattern_id > 0, 'Student action must create the offer, continuation case and pattern');
// A termination between the continuation command and the preparation checkpoint must recover
// the durable reservation on the next Student action instead of failing forever.
$wpdb->update($p . 'post_intro_preparations', array('reservation_id' => null), array('id' => (int) $prep->id));
$resumedAction = $continuePrepared($prepUid, (int) $main['principal']);
$prep = $repository->preparationByUid($prepUid);
dzn_pia_assert((int) $prep->reservation_id > 0, 'a replayed continuation must recover its durable reservation');
dzn_pia_assert(in_array($resumedAction['state'], array('checkout_pending', 'payment_received'), true), 'a replayed Student action must remain actionable');
$caseCourse = (int) $wpdb->get_var($wpdb->prepare("SELECT course_id FROM {$p}canonical_continuation_cases WHERE id=%d", (int) $prep->continuation_case_id));
$offerCourse = (int) $wpdb->get_var($wpdb->prepare("SELECT course_id FROM {$p}commercial_offers WHERE id=%d", (int) $prep->offer_id));
dzn_pia_assert($caseCourse === $standardCourse && $offerCourse === $standardCourse, 'continuation case and offer must carry the ongoing standard Course');
$obligations = $repository->obligationsForOffer((int) $prep->offer_id);
dzn_pia_assert(count($obligations) === 1, 'a full plan must have one obligation');
$obligation = $obligations[0];
$offer = $repository->offer((int) $prep->offer_id);
dzn_pia_assert($offer !== null && (string) $offer->state === 'issued', 'offer must be issued before settlement');

// The Student Portal must remain usable while the Enrolment has no Term/Teacher Assignment yet.
// This is the production failure shape: an accepted arrangement converted to an Enrolment before payment.
$pendingPortal = (new PortalAuthenticatedReadService())->student();
dzn_pia_assert(count((array) ($pendingPortal['enrolments'] ?? array())) === 1, 'Student Portal must expose the paid-pending Enrolment without a Term');
$pendingEnrolment = $pendingPortal['enrolments'][0];
dzn_pia_assert(($pendingEnrolment['term_reference'] ?? '') === '' && ($pendingEnrolment['assigned_teacher_display_reference'] ?? '') === '', 'the pending Enrolment must not invent a Term or Teacher Assignment');
dzn_pia_assert(($pendingEnrolment['fulfilment_state'] ?? '') === 'awaiting_payment', 'the pending Enrolment must not claim a verified payment');
dzn_pia_assert(($pendingEnrolment['provisioning_message_code'] ?? '') === 'enrolment_awaiting_payment_confirmation', 'the pending Portal message must be the truthful awaiting-payment state');

// A mismatched payment must fail closed and must not enqueue activation.
wp_set_current_user($actor);
$payments = new CommercialPaymentService();
$paymentAt = gmdate('Y-m-d H:i:s');
$rejected = $payments->ingest(array('provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'post-intro-reject-' . $suffix, 'evidence_kind' => 'success', 'amount_minor' => '1', 'currency' => 'AUD', 'obligation_reference' => (string) $offer->uid . ':1', 'provider_occurred_at' => $paymentAt, 'evidence_channel' => 'provider_evidence', 'evidence_reference' => 'post-intro-reject-evidence-' . $suffix, 'evidence_at' => $now), dzn_pia_key('rejected'));
dzn_pia_assert(($rejected['processing_state'] ?? '') === 'rejected', 'amount mismatch must be rejected');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_purchases WHERE offer_id=%d", (int) $prep->offer_id)) === 0, 'a mismatched payment must not create a purchase');

// Verified settlement enqueues exactly one durable job.
$settled = $payments->ingest(array('provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'post-intro-success-' . $suffix, 'evidence_kind' => 'success', 'amount_minor' => (string) $obligation->amount_minor, 'currency' => (string) $obligation->currency, 'obligation_reference' => (string) $offer->uid . ':1', 'provider_occurred_at' => $paymentAt, 'evidence_channel' => 'provider_evidence', 'evidence_reference' => 'post-intro-success-evidence-' . $suffix, 'evidence_at' => $now), dzn_pia_key('success'));
dzn_pia_assert(($settled['processing_state'] ?? '') === 'accepted', 'verified settlement must be accepted');
$purchaseId = (int) $wpdb->get_var($wpdb->prepare("SELECT purchase_id FROM {$p}commercial_entitlements WHERE purchase_id IN (SELECT id FROM {$p}commercial_purchases WHERE offer_id=%d) LIMIT 1", (int) $prep->offer_id));
$job = $repository->activeJobForPurchase($purchaseId);
dzn_pia_assert($job !== null && (string) $job->state === 'queued', 'settlement must enqueue exactly one activation job');
// Simulate a genuinely delayed worker so stable evidence is observable rather than
// coincidentally equal to the current second.
$activationCheckpoint = $paymentAt;
sleep(2);
$prep = $repository->preparationByUid($prepUid);
dzn_pia_assert((string) $prep->state === 'payment_received', 'verified payment must move the preparation to payment_received');

// Duplicate webhook: the unique purchase job and settlement replay must not create a second path.
$replay = $payments->ingest(array('provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'post-intro-success-' . $suffix, 'evidence_kind' => 'success', 'amount_minor' => (string) $obligation->amount_minor, 'currency' => (string) $obligation->currency, 'obligation_reference' => (string) $offer->uid . ':1', 'provider_occurred_at' => $paymentAt, 'evidence_channel' => 'provider_evidence', 'evidence_reference' => 'post-intro-success-evidence-' . $suffix, 'evidence_at' => $now), dzn_pia_key('success'));
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}post_intro_activation_jobs WHERE purchase_id=%d", $purchaseId)) === 1, 'duplicate webhook must not duplicate the activation job');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements s INNER JOIN {$p}commercial_offer_obligations o ON o.id=s.obligation_id WHERE o.offer_id=%d", (int) $prep->offer_id)) === 1, 'duplicate webhook must not duplicate settlement');

// The narrow recovery path must inspect a verified-but-unprovisioned Enrolment and then provision it
// through the existing activation worker. Establish a real authority-owned Calendar connection with
// a local sealed credential; only the final HTTP request is intercepted below, so retry state remains
// the production pending-map -> dispatch -> acknowledgement sequence.
$calendarAdapters = new ContractProviderAdapters();
$calendarAuthority = new ProviderIntegrationService(null, null, $calendarAdapters, $calendarAdapters, $calendarAdapters);
$calendarAuthorization = $calendarAuthority->beginAuthorization(array(
    'provider_code' => 'google_calendar',
    'teacher_id' => $teacherId,
    'client_reference' => 'post-intro-runtime',
    'redirect_uri' => 'https://example.invalid/post-intro-calendar-retry',
    'scope_snapshot' => ProviderIntegrationRule::GOOGLE_CALENDAR_SCOPE,
) + dzn_pia_evidence('post-intro-calendar-consent-' . $suffix), dzn_pia_key('calendar-consent'));
$calendarConnection = $calendarAuthority->completeAuthorization(array(
    'state' => (string) $calendarAuthorization['state'],
    'code_verifier' => (string) $calendarAuthorization['code_verifier'],
    'code' => 'post-intro-calendar-code-' . $suffix,
    'redirect_uri' => 'https://example.invalid/post-intro-calendar-retry',
), dzn_pia_key('calendar-complete'));
$calendarConnectionId = (int) $calendarConnection['connection_id'];
$calendarCredential = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}integration_credentials WHERE connection_id=%d AND state='active' ORDER BY id DESC LIMIT 1", $calendarConnectionId));
dzn_pia_assert($calendarCredential !== null, 'Calendar retry fixture requires an active credential');
$calendarSealed = (new IntegrationSecretService())->seal($calendarConnectionId, 'google_calendar', wp_json_encode(array('access_token' => 'local-calendar-retry-token')));
dzn_pia_assert($wpdb->update($p . 'integration_credentials', $calendarSealed, array('id' => (int) $calendarCredential->id, 'state' => 'active')) === 1, 'Calendar retry fixture must replace only its local sealed credential');
$calendarTransportCalls = 0;
$calendarAcknowledgedEventIds = array();
$calendarHttp = static function ($preempt, array $args, string $url) use (&$calendarTransportCalls, &$calendarAcknowledgedEventIds) {
    if (!str_starts_with($url, 'https://www.googleapis.com/calendar/v3/calendars/primary/events')) return $preempt;
    $calendarTransportCalls++;
    if ($calendarTransportCalls === 1) return new WP_Error('dzn_calendar_retry_failure', 'Synthetic Calendar transport failure');
    $request = json_decode((string) ($args['body'] ?? ''), true);
    $eventId = is_array($request) ? trim((string) ($request['id'] ?? '')) : '';
    if ($eventId === '') throw new RuntimeException('Calendar retry transport requires the deterministic event identifier');
    $calendarAcknowledgedEventIds[] = $eventId;
    return array(
        'headers' => array(),
        'body' => wp_json_encode(array('id' => $eventId, 'hangoutLink' => 'https://meet.google.com/abc-defg-hij')),
        'response' => array('code' => 200, 'message' => 'OK'),
        'cookies' => array(),
        'filename' => null,
    );
};
add_filter('pre_http_request', $calendarHttp, 10, 3);
$recovery = new PostIntroRecoveryService();
$paidInspection = $recovery->inspect((int) $prep->enrolment_id);
dzn_pia_assert(!empty($paidInspection['payment_verified']) && ($paidInspection['fulfilment_state'] ?? '') === 'payment_received', 'verified settlement must be visible as payment_received');
dzn_pia_assert((int) $paidInspection['term_id'] === 0 && (int) $paidInspection['assignment_id'] === 0, 'dry-run must not invent a Term or Assignment');
dzn_pia_assert(in_array('canonical_term', (array) ($paidInspection['planned'] ?? array()), true) && in_array('canonical_lessons:12', (array) ($paidInspection['planned'] ?? array()), true), 'dry-run must plan the Term and twelve Lessons');
$recovered = $recovery->recover((int) $prep->enrolment_id);
dzn_pia_assert(in_array(($recovered['state'] ?? ''), array('completed', 'already_completed'), true), 'canonical provisioning must remain complete after a provider-only Calendar failure while the activation job stays failed');
$prep = $repository->preparationByUid($prepUid);
dzn_pia_assert((string) $prep->state === 'activated', 'core activation must complete before provider projection');
$enrolment = $repository->enrolment((int) $prep->enrolment_id);
dzn_pia_assert($enrolment && (string) $enrolment->lifecycle_state === 'current', 'Enrolment must be current');
dzn_pia_assert((int) $enrolment->course_id === $standardCourse, 'the active Enrolment must use the ongoing standard Course');
$termId = (int) $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$p}commercial_term_funding_plans WHERE purchase_id=%d LIMIT 1", $purchaseId));
$term = $repository->term($termId);
dzn_pia_assert($term && (string) $term->lifecycle_state === 'current', 'Term must be current');
$assignment = $repository->assignmentForEnrolment((int) $enrolment->id);
dzn_pia_assert($assignment && (string) $assignment->state === 'assigned', 'Teacher Assignment must be assigned');
$lessonCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $termId));
dzn_pia_assert($lessonCount === 12, 'the purchased entitlement must create twelve future Lessons, got ' . $lessonCount);
$scheduledCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d AND v.superseded_at IS NULL", $termId));
dzn_pia_assert($scheduledCount === 12, 'every created Lesson must have a committed schedule');

// Student and Teacher portals read the same canonical Lesson schedule after provisioning.
wp_set_current_user((int) $main['principal']);
$activePortal = (new PortalAuthenticatedReadService())->student();
$activeEnrolment = $activePortal['enrolments'][0] ?? array();
dzn_pia_assert(($activeEnrolment['fulfilment_state'] ?? '') === 'completed', 'a provider-only Calendar failure must not erase completed canonical fulfilment from the Student Portal');
dzn_pia_assert(($activeEnrolment['term_reference'] ?? '') !== '' && ($activeEnrolment['assigned_teacher_display_reference'] ?? '') !== '', 'the provisioned Enrolment must expose its Term and Teacher Assignment');
$studentCourseName = trim((string) ($activeEnrolment['course_name'] ?? ''));
$studentInstrumentName = trim((string) ($activeEnrolment['instrument_name'] ?? '')) ?: $studentCourseName;
dzn_pia_assert($studentCourseName !== '' && $studentCourseName !== (string) ($activeEnrolment['course_reference'] ?? ''), 'the Student Enrolment must expose a human Course name, not only its reference');
dzn_pia_assert($studentInstrumentName !== '', 'the Student Enrolment must expose its instrument name');
$futureStudentLessons = array_values(array_filter((array) ($activePortal['lessons'] ?? array()), static fn(array $row): bool => strtotime((string) ($row['starts_at_utc'] ?? '') . ' UTC') >= time()));
dzn_pia_assert(count($futureStudentLessons) === 12, 'the Student Portal must show twelve future canonical Lessons');
dzn_pia_assert(trim((string) ($futureStudentLessons[0]['course_name'] ?? '')) === $studentCourseName, 'the Student Lesson must carry the same human Course name');
dzn_pia_assert(trim((string) ($futureStudentLessons[0]['instrument_name'] ?? '')) === $studentInstrumentName, 'the Student Lesson must carry the instrument name');
$studentModel = dzn_theme_platform_student_model('home');
dzn_pia_assert(trim((string) ($studentModel['upcoming_lesson']['course'] ?? '')) === $studentInstrumentName, 'the Student Portal must display the instrument name rather than an internal reference');
dzn_pia_assert(empty($studentModel['provisioning']), 'a completed canonical Enrolment must not show a provisioning error notice');
$studentLessonUids = array_map(static fn(array $row): string => (string) ($row['lesson_uid'] ?? ''), $futureStudentLessons);
sort($studentLessonUids);
wp_set_current_user($teacherUser);
$teacherPortal = (new PortalAuthenticatedReadService())->teacher();
$futureTeacherLessons = array_values(array_filter((array) ($teacherPortal['lessons'] ?? array()), static fn(array $row): bool => strtotime((string) ($row['starts_at_utc'] ?? '') . ' UTC') >= time()));
dzn_pia_assert(count($futureTeacherLessons) === 12, 'the Teacher Portal must show the same twelve future canonical Lessons');
$teacherLessonUids = array_map(static fn(array $row): string => (string) ($row['lesson_uid'] ?? ''), $futureTeacherLessons);
sort($teacherLessonUids);
dzn_pia_assert($studentLessonUids === $teacherLessonUids, 'Student and Teacher portals must read the same canonical Lesson schedule records');

// The production teacher portal is server-rendered through the theme view model. Exercise that
// exact presentation boundary with the funded Term and twelve canonical Lessons.
wp_set_current_user($teacherUser);
$truthCounts = static function () use ($wpdb, $p, $prep, $enrolment, $termId, $purchaseId): array {
    return array(
        'purchases' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_purchases WHERE id=%d", $purchaseId)),
        'settlements' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements s INNER JOIN {$p}commercial_offer_obligations o ON o.id=s.obligation_id WHERE o.offer_id=%d", (int) $prep->offer_id)),
        'terms' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", (int) $enrolment->id)),
        'assignments' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_assignments WHERE enrolment_id=%d", (int) $enrolment->id)),
        'lessons' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $termId)),
        'schedules' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d AND v.superseded_at IS NULL", $termId)),
    );
};
$truthBefore = $truthCounts();
$teacherModel = dzn_theme_platform_teacher_model('home');
dzn_pia_assert(($teacherModel['available'] ?? false) === true, 'the teacher theme view model must be available');
dzn_pia_assert(dzn_theme_teacher_portal_validate_model($teacherModel, 'home'), 'the teacher theme view model must satisfy the presentation contract');
$themeClassesAll = array_values((array) ($teacherModel['classes'] ?? array()));
// The teacher model may also carry today's introductory booking. The funded Term is the
// source of truth for the twelve future canonical Lessons; assert against those exactly.
$themeClasses = array_values(array_filter($themeClassesAll, static fn(array $row): bool => in_array((string) ($row['lesson_uid'] ?? ''), $studentLessonUids, true)));
dzn_pia_assert(count($themeClasses) === 12, 'the teacher theme view model must render all twelve future canonical Lessons, got ' . count($themeClasses) . ' of ' . count($themeClassesAll) . ' displayed classes');
$themeLessonUids = array();
foreach ($themeClasses as $themeClass) {
    dzn_pia_assert(dzn_theme_teacher_portal_class_valid($themeClass), 'every canonical teacher class must satisfy the display contract');
    dzn_pia_assert(trim((string) ($themeClass['ref'] ?? '')) !== '', 'a canonical class must never expose an empty display reference');
    dzn_pia_assert(trim((string) ($themeClass['lesson_uid'] ?? '')) !== '', 'a canonical class must retain its canonical Lesson UID');
    dzn_pia_assert(trim((string) ($themeClass['course'] ?? '')) === $studentInstrumentName, 'the teacher class must display the instrument name');
    dzn_pia_assert(($themeClass['timezone'] ?? '') === ($teacherModel['teacher_timezone'] ?? ''), 'the class timezone must be the teacher timezone');
    dzn_pia_assert(($themeClass['time'] ?? '') === dzn_theme_platform_calendar_time((string) ($themeClass['starts_at_utc'] ?? ''), (string) ($teacherModel['teacher_timezone'] ?? ''), (string) ($teacherModel['teacher_calendar'] ?? 'gregorian'), (string) ($teacherModel['teacher_locale'] ?? ''), 'time'), 'the class time must match the canonical UTC start in the teacher timezone');
    $themeLessonUids[] = (string) $themeClass['lesson_uid'];
}
sort($themeLessonUids);
dzn_pia_assert(count(array_intersect($themeLessonUids, $studentLessonUids)) > 0, 'the teacher theme view model must expose canonical Lesson UIDs shared with the Student Portal');
dzn_pia_assert(dzn_theme_platform_zoned_time('2026-11-01 07:15:00', 'H:i', 'Asia/Tehran') === '10:45', 'the presentation boundary must preserve the authoritative Asia/Tehran conversion');
$teacherViewModel = dzn_theme_teacher_portal_view_model('home');
$teacherViewModelClasses = array_values(array_filter((array) ($teacherViewModel['classes'] ?? array()), static fn(array $row): bool => in_array((string) ($row['lesson_uid'] ?? ''), $studentLessonUids, true)));
dzn_pia_assert(($teacherViewModel['available'] ?? false) === true && count($teacherViewModelClasses) === count($themeClasses), 'the teacher portal view model must render the same twelve healthy canonical classes');
$optionalNoteClass = $themeClasses[0];
$optionalNoteClass['previous_private_note'] = '';
dzn_pia_assert(dzn_theme_teacher_portal_class_valid($optionalNoteClass), 'a legitimately absent private note must not invalidate a class');
$resilientModel = $teacherModel;
$resilientModel['classes'][0]['ref'] = '';
dzn_pia_assert(dzn_theme_teacher_portal_validate_model($resilientModel, 'home'), 'one malformed optional class must not disable the whole teacher home');
$truthAfter = $truthCounts();
dzn_pia_assert($truthBefore === $truthAfter, 'rendering the teacher view model must not mutate purchase, settlement, Term, Assignment, Lesson or schedule records');

$otherTeacherUser = 0;
foreach ((array) ($fixture['teacherUsers'] ?? array()) as $candidateTeacherUser) {
    if ((int) $candidateTeacherUser > 0 && (int) $candidateTeacherUser !== $teacherUser) { $otherTeacherUser = (int) $candidateTeacherUser; break; }
}
dzn_pia_assert($otherTeacherUser > 0, 'a second teacher principal is required for the ownership regression');
$canonicalLessonId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard' ORDER BY id LIMIT 1", $termId));
dzn_pia_assert($canonicalLessonId > 0, 'the ownership regression requires a canonical Lesson');
wp_set_current_user($otherTeacherUser);
$crossTeacherDenied = false;
try {
    $otherTeacherPrincipal = (new \Delnavazan\Platform\Portals\PortalPrincipalResolver())->resolve('teacher');
    \Delnavazan\Platform\Portals\PortalAccessPolicy::assertObject('teacher_portal', 'lesson', $canonicalLessonId, $otherTeacherPrincipal);
} catch (\Throwable $error) {
    $crossTeacherDenied = in_array($error->getMessage(), array('portal_object_not_owned', 'portal_object_not_portal_visible', 'portal_principal_unresolved', 'teacher_onboarding_required'), true);
}
dzn_pia_assert($crossTeacherDenied, 'another teacher must not read Teacher 7-like canonical Lessons');
wp_set_current_user($actor);

$evidenceOccurredAt = (string) $wpdb->get_var($wpdb->prepare(
    "SELECT e.occurred_at FROM {$p}canonical_lesson_lifecycle_events e INNER JOIN {$p}lessons l ON l.id=e.lesson_id WHERE l.term_id=%d AND l.lesson_type='standard' AND e.to_state='authorised' ORDER BY e.id LIMIT 1",
    $termId
));
dzn_pia_assert($evidenceOccurredAt === $activationCheckpoint, 'activation must reuse the durable settlement checkpoint as evidence time');
$job = $repository->activeJobForPurchase($purchaseId);
dzn_pia_assert($job !== null && (string) $job->state === 'retryable', 'a transient Calendar transport failure must be automatically retryable');
dzn_pia_assert((string) $job->last_error_code === 'google_calendar_transport_failed', 'the retryable failure must preserve the Calendar transport code, got ' . (string) $job->last_error_code);
dzn_pia_assert($job->next_attempt_at !== null && strtotime((string) $job->next_attempt_at . ' UTC') > time(), 'a transient Calendar transport failure must schedule a bounded future attempt');
dzn_pia_assert(strtotime((string) $job->next_attempt_at . ' UTC') <= time() + 1800, 'the Calendar retry backoff must stay bounded');
dzn_pia_assert($calendarTransportCalls === 1, 'the first activation must issue exactly one Calendar transport attempt before failure');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_calendar_event_mappings WHERE projection_state='pending'")) === 1, 'a failed provider write must leave exactly one pending Calendar mapping');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_calendar_event_mappings WHERE projection_state='verified'")) === 0, 'provider projection must not be marked verified without an acknowledgement');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_projection_secrets WHERE mapping_kind='calendar_event' AND state='active'")) === 0, 'a pending translation must not persist a provider reference');
$pendingCalendarDigest = (string) $wpdb->get_var($wpdb->prepare("SELECT event_digest FROM {$p}provider_calendar_event_mappings WHERE projection_state='pending' LIMIT 1"));
dzn_pia_assert((bool) preg_match('/^[a-f0-9]{64}$/D', $pendingCalendarDigest), 'a pending mapping may retain only its translation digest');
$calendarTruthBeforeRetry = $truthCounts();

// A terminal provider-projection failure must not regress Student-visible canonical fulfilment.
$jobStateBeforeFailureTest = (string) $job->state;
$jobErrorBeforeFailureTest = $job->last_error_code === null ? null : (string) $job->last_error_code;
dzn_pia_assert($wpdb->update($p . 'post_intro_activation_jobs', array('state' => 'failed', 'next_attempt_at' => null, 'last_error_code' => 'provider_credential_refresh_required', 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => (int) $job->id)) !== false, 'provider failure fixture update');
$failedProjection = (new PostIntroFulfilmentReadService())->forEnrolment((int) $enrolment->id);
dzn_pia_assert(($failedProjection['fulfilment_state'] ?? '') === 'completed', 'a terminal provider projection failure must not erase completed canonical fulfilment');
dzn_pia_assert(($failedProjection['message_code'] ?? null) === null, 'a completed canonical Enrolment must not emit a provisioning error after provider failure');
dzn_pia_assert(in_array('activation_job_failed', (array) ($failedProjection['blockers'] ?? array()), true), 'the provider failure must remain visible as an operator blocker');
wp_set_current_user((int) $main['principal']);
$failedPortal = (new PortalAuthenticatedReadService())->student();
$failedEnrolment = $failedPortal['enrolments'][0] ?? array();
dzn_pia_assert(($failedEnrolment['fulfilment_state'] ?? '') === 'completed' && ($failedEnrolment['provisioning_message_code'] ?? null) === null, 'the Student Portal must keep completed fulfilment after a provider projection failure');
$failedThemeModel = dzn_theme_platform_student_model('home');
dzn_pia_assert(empty($failedThemeModel['provisioning']), 'a provider projection failure must not show the Student a schedule-review error');
$wpdb->update($p . 'post_intro_activation_jobs', array('state' => $jobStateBeforeFailureTest, 'last_error_code' => $jobErrorBeforeFailureTest, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => (int) $job->id));
wp_set_current_user($actor);

// The authorised operator retry route replays the durable pending mapping, then the real transport
// acknowledgement promotes it; no test row is inserted or promoted directly.
$attemptsBefore = (int) $job->attempt_count;
dzn_pia_assert($repository->requeueJob((int) $job->id, gmdate('Y-m-d H:i:s')), 'the failed Calendar transport job must be safely requeueable');
PostIntroActivationWorker::run();
$job = $repository->activeJobForPurchase($purchaseId);
dzn_pia_assert($job !== null && (string) $job->state === 'completed', 'a provider acknowledgement must complete the requeued activation job');
dzn_pia_assert($calendarTransportCalls === 13, 'one failed request followed by twelve acknowledged Calendar writes is required');
dzn_pia_assert(count($calendarAcknowledgedEventIds) === 12 && count(array_unique($calendarAcknowledgedEventIds)) === 12, 'retries must use one deterministic Calendar event identifier per Lesson');
dzn_pia_assert($calendarTruthBeforeRetry === $truthCounts(), 'Calendar retries must not mutate Term, Assignment, Lesson or schedule truth');
wp_set_current_user((int) $main['principal']);
$acknowledgedPortal = (new PortalAuthenticatedReadService())->student();
dzn_pia_assert((($acknowledgedPortal['enrolments'][0] ?? array())['fulfilment_state'] ?? '') === 'completed', 'the Student Portal must keep completed canonical fulfilment after Calendar acknowledgement');
wp_set_current_user($actor);
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_calendar_event_mappings WHERE projection_state='verified'")) === 12, 'all twelve Calendar projections must be verified after acknowledgement');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_calendar_event_mappings WHERE projection_state='pending'")) === 0, 'no Calendar mapping may remain pending after acknowledged retry');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_projection_secrets WHERE mapping_kind='calendar_event' AND state='active'")) === 12, 'provider references must be persisted only after acknowledgement');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_calendar_event_mappings WHERE projection_state='verified' AND event_digest NOT REGEXP '^[a-f0-9]{64}$'")) === 0, 'verified mappings must retain provider identities only as digests');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d", $termId)) === $lessonCount, 'retry must not duplicate Lessons');
$retriedEvidenceAt = (string) $wpdb->get_var($wpdb->prepare(
    "SELECT e.occurred_at FROM {$p}canonical_lesson_lifecycle_events e INNER JOIN {$p}lessons l ON l.id=e.lesson_id WHERE l.term_id=%d AND l.lesson_type='standard' AND e.to_state='authorised' ORDER BY e.id LIMIT 1",
    $termId
));
dzn_pia_assert($retriedEvidenceAt === $activationCheckpoint, 'an expected retry must reconstruct the identical canonical evidence time');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_assignments WHERE enrolment_id=%d", (int) $enrolment->id)) === 1, 'retry must not duplicate Teacher Assignment');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_term_funding_plans WHERE purchase_id=%d", $purchaseId)) === 1, 'retry must not duplicate Term funding');
$firstCalendarMapping = $wpdb->get_row($wpdb->prepare("SELECT m.id FROM {$p}provider_calendar_event_mappings m INNER JOIN {$p}lessons l ON l.id=m.lesson_id WHERE l.term_id=%d ORDER BY m.id ASC LIMIT 1", $termId));
dzn_pia_assert($firstCalendarMapping !== null, 'the acknowledged callback replay requires the first Calendar mapping');
$callbackReplay = $calendarAuthority->acknowledgeCalendarProjection((int) $firstCalendarMapping->id, array(
    'provider_object_reference' => $calendarAcknowledgedEventIds[0],
    'join_uri_reference' => 'https://meet.google.com/abc-defg-hij',
) + dzn_pia_evidence('post-intro-calendar-callback-replay-' . $suffix), 'post-intro-calendar-dispatch-' . $prepUid . '-1');
dzn_pia_assert(!empty($callbackReplay['idempotent']), 'the repeated acknowledged callback must converge on its existing Calendar projection');
$calendarCountsBeforeReplay = array('mappings' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_calendar_event_mappings")), 'secrets' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_projection_secrets WHERE mapping_kind='calendar_event'")));
$completedReplay = PostIntroActivationWorker::runJob((int) $job->id);
dzn_pia_assert(($completedReplay['state'] ?? '') === 'completed' && $calendarTransportCalls === 13, 'a completed job replay must not create another provider event');
dzn_pia_assert($calendarCountsBeforeReplay === array('mappings' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_calendar_event_mappings")), 'secrets' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_projection_secrets WHERE mapping_kind='calendar_event'"))), 'repeated callbacks and completed retries must not duplicate Calendar references');
dzn_pia_assert($calendarTruthBeforeRetry === $truthCounts(), 'repeated callbacks and completed retries must not duplicate canonical records');
remove_filter('pre_http_request', $calendarHttp, 10);

// Repeated recovery is a no-op once canonical provisioning is complete.
wp_set_current_user($actor);
$repeatRecovery = (new PostIntroRecoveryService())->recover((int) $enrolment->id);
dzn_pia_assert(($repeatRecovery['state'] ?? '') === 'already_completed', 'repeated recovery must be idempotent');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d", $termId)) === $lessonCount, 'repeated recovery must not duplicate Lessons');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", (int) $enrolment->id)) === 1, 'repeated recovery must not duplicate the Term');

// A partial activation (for example a worker failure after five Lessons) must recover the missing
// Lesson/schedule commands without duplicating the five already committed records. Restore the
// pre-existing fixture shape of an unavailable provider before deleting derived records; this keeps
// the partial-canonical recovery independent of the Calendar acknowledgement proof above.
$wpdb->update($p . 'integration_connections', array('connection_state' => 'disconnected', 'active_slot' => null), array('id' => $calendarConnectionId, 'connection_state' => 'connected'));
$wpdb->update($p . 'post_intro_activation_jobs', array('state' => 'retryable', 'next_attempt_at' => gmdate('Y-m-d H:i:s'), 'last_error_code' => 'provider_connection_unusable', 'last_error_detail' => 'provider_connection_unusable'), array('id' => (int) $job->id, 'state' => 'completed'));
$standardLessonIds = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT id FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard' ORDER BY id", $termId)));
dzn_pia_assert(count($standardLessonIds) === 12, 'partial recovery fixture requires twelve Lessons');
$removeLessonIds = array_slice($standardLessonIds, 5);
$removeIn = implode(',', array_map('intval', $removeLessonIds));
if ($removeIn !== '') {
    dzn_pia_assert($wpdb->query($wpdb->prepare("UPDATE {$p}commercial_capacity_claim_intervals SET state='protected',satisfied_lesson_id=NULL,satisfied_schedule_version_id=NULL,satisfied_at=NULL,updated_at=%s,updated_by=%d WHERE satisfied_lesson_id IN ({$removeIn})", $now, $actor)) !== false, 'partial recovery fixture capacity reset failed');
    $calendarMappingIds = array_map('intval', (array) $wpdb->get_col("SELECT id FROM {$p}provider_calendar_event_mappings WHERE lesson_id IN ({$removeIn})"));
    if ($calendarMappingIds) $wpdb->query("DELETE FROM {$p}provider_projection_secrets WHERE mapping_kind='calendar_event' AND mapping_id IN (" . implode(',', $calendarMappingIds) . ')');
    $meetingMappingIds = array_map('intval', (array) $wpdb->get_col("SELECT id FROM {$p}provider_meeting_mappings WHERE lesson_id IN ({$removeIn})"));
    if ($meetingMappingIds) $wpdb->query("DELETE FROM {$p}provider_projection_secrets WHERE mapping_kind='meeting_conference' AND mapping_id IN (" . implode(',', $meetingMappingIds) . ')');
    foreach (array(
        "DELETE FROM {$p}provider_integration_commands WHERE lesson_id IN ({$removeIn})",
        "DELETE FROM {$p}provider_meeting_mappings WHERE lesson_id IN ({$removeIn})",
        "DELETE FROM {$p}provider_calendar_event_mappings WHERE lesson_id IN ({$removeIn})",
        "DELETE FROM {$p}canonical_lesson_schedule_events WHERE lesson_id IN ({$removeIn})",
        "DELETE FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id IN ({$removeIn})",
        "DELETE FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id IN ({$removeIn})",
        "DELETE FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id IN ({$removeIn})",
        "DELETE FROM {$p}canonical_lesson_commands WHERE result_lesson_id IN ({$removeIn})",
        "DELETE FROM {$p}lessons WHERE id IN ({$removeIn})",
    ) as $deleteSql) {
        dzn_pia_assert($wpdb->query($deleteSql) !== false, 'partial recovery fixture deletion failed: ' . $wpdb->last_error);
    }
}
$partialInspection = $recovery->inspect((int) $enrolment->id);
dzn_pia_assert(($partialInspection['fulfilment_state'] ?? '') === 'partial', 'a Term with partial Lessons must be reported as partial');
dzn_pia_assert((int) $partialInspection['lesson_count'] === 5 && (int) $partialInspection['expected_lesson_count'] === 12, 'partial inspection must report five of twelve Lessons');
$partialRecovery = $recovery->recover((int) $enrolment->id);
dzn_pia_assert(($partialRecovery['state'] ?? '') === 'completed', 'partial recovery must complete the missing Lessons');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $termId)) === 12, 'partial recovery must restore exactly twelve Lessons');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT id) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $termId)) === 12, 'partial recovery must not duplicate Lesson identities');
$recoveredScheduleCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d AND l.lesson_type='standard' AND v.superseded_at IS NULL", $termId));
$recoveredScheduledLessonCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT v.lesson_id) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d AND l.lesson_type='standard' AND v.superseded_at IS NULL", $termId));
dzn_pia_assert($recoveredScheduleCount === 12 && $recoveredScheduledLessonCount === 12, 'partial recovery must restore one active schedule for each of the twelve canonical Lessons without duplicates');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_assignments WHERE enrolment_id=%d", (int) $enrolment->id)) === 1, 'partial recovery must not duplicate the Teacher Assignment');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", (int) $enrolment->id)) === 1, 'partial recovery must not duplicate the Term');
// Once the canonical Lesson exists the operator projection must hand off, not duplicate the booking.
wp_set_current_user($actor);
foreach ((new \Delnavazan\Platform\Core\Application\ConfirmedIntroBookingReadService())->upcoming() as $operatorRow) {
    dzn_pia_assert((string) $operatorRow->confirmation_uid !== (string) $main['confirmation'], 'a canonical Lesson must replace its confirmed-intro operator row');
}
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE booking_request_id=%d", (int) $main['request'])) === 1, 'the canonical intro Lesson must be the single schedule record');


// B. A delivered intro outside published availability is auto-accepted: the system records a
// recurring-slot override and still invites payment instead of failing closed.
// Fixed minutes keep every fixture band reproducible: the expiry hold ends 07:20, so 07:25
// opens with a real margin instead of a random overlap.
$noAvailWall = '07:25:00';
$noAvailBooking = $booking('no-availability', 2, $noAvailWall);
// Admin Classes/Academy must see a future confirmed intro before any Lesson exists. Move this
// synthetic confirmation forward for the read-only assertion, then restore its delivery facts.
$adminOriginal = $wpdb->get_row($wpdb->prepare("SELECT starts_at_utc,ends_at_utc,local_wall_date,local_wall_time,provider_event_digest FROM {$p}booking_request_confirmations WHERE uid=%s", $noAvailBooking['confirmation']));
$adminFutureStart = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC +24 hours'));
$adminFutureEnd = gmdate('Y-m-d H:i:s', strtotime($adminFutureStart . ' UTC +30 minutes'));
dzn_pia_assert($adminOriginal !== null && $wpdb->update($p . 'booking_request_confirmations', array(
    'starts_at_utc' => $adminFutureStart,
    'ends_at_utc' => $adminFutureEnd,
    'local_wall_date' => substr($adminFutureStart, 0, 10),
    'local_wall_time' => substr($adminFutureStart, 11, 8),
    'provider_event_digest' => hash('sha256', 'operator-visible-' . $noAvailBooking['confirmation']),
), array('uid' => $noAvailBooking['confirmation'])) !== false, 'future admin-visible confirmation fixture');
wp_set_current_user($actor);
$adminIntros = (new \Delnavazan\Platform\Core\Application\ConfirmedIntroBookingReadService())->upcoming();
$adminIntro = null;
foreach ($adminIntros as $candidate) if ((string) $candidate->confirmation_uid === (string) $noAvailBooking['confirmation']) { $adminIntro = $candidate; break; }
dzn_pia_assert($adminIntro !== null, 'confirmed introductory booking must be visible to the operator schedule');
dzn_pia_assert((string) $adminIntro->record_model === 'confirmed_intro_booking_v1' && (string) $adminIntro->class_status === 'Confirmed intro', 'operator intro row must be explicit and not a fabricated Lesson');
dzn_pia_assert((int) $adminIntro->booking_request_id === (int) $noAvailBooking['request'], 'operator intro row must link to its booking request');
dzn_pia_assert((string) $adminIntro->schedule_timezone === 'UTC', 'operator intro row must preserve the confirmation schedule timezone');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE booking_request_id=%d", (int) $noAvailBooking['request'])) === 0, 'admin visibility must not fabricate an introductory Lesson');
$wpdb->update($p . 'booking_request_confirmations', array(
    'starts_at_utc' => $adminOriginal->starts_at_utc,
    'ends_at_utc' => $adminOriginal->ends_at_utc,
    'local_wall_date' => $adminOriginal->local_wall_date,
    'local_wall_time' => $adminOriginal->local_wall_time,
    'provider_event_digest' => $adminOriginal->provider_event_digest,
), array('uid' => $noAvailBooking['confirmation']));
$wpdb->query($wpdb->prepare("DELETE FROM {$p}teacher_availability_rules WHERE teacher_id=%d", $teacherId));
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($noAvailBooking['confirmation'], $teacherId, 'delivered', 'Synthetic no availability');
$noAvailPrep = $awaitPreparation(static fn () => $repository->preparationByBooking($noAvailBooking['request']));
dzn_pia_assert($noAvailPrep !== null && (string) $noAvailPrep->state === 'prepared', 'a delivered intro outside published availability must auto-accept the weekly slot and prepare, got ' . (string) $noAvailPrep->state);
$noAvailConfirmationId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}booking_request_confirmations WHERE uid=%s", $noAvailBooking['confirmation']));
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_recurring_slot_overrides WHERE confirmation_id=%d AND actor_type='system'", $noAvailConfirmationId)) === 1, 'the system must record a recurring-slot override for the accepted outside-availability slot');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_student_notifications WHERE delivery_id=%d AND notification_kind='post_intro_invitation'", (int) $noAvailBooking['delivery'])) === 1, 'an auto-accepted outside-availability slot must still invite payment');
wp_set_current_user($actor);
foreach (array(1, 2, 3, 4, 5, 6, 7) as $weekday) {
    $availability->setRecurringRule(array('teacher_id' => $teacherId, 'timezone' => $teacherTimezone, 'weekday' => $weekday, 'local_start_time' => '00:00:00', 'local_end_time' => '23:59:59', 'state' => 'requestable', 'status' => 'active', 'reason_code' => 'synthetic_post_intro'));
}

// B2. A genuine occupant holds the promised anchor instead of aborting: the continuation still
// prepares and invites payment, but its reservation is held `conflicted` (holding no capacity) and
// surfaced for rescheduling until the weekly slot is free. The two one-off intros sit 60 minutes
// apart (21:00 vs 22:00, chosen clear of every other scenario's wall time) so they never collide,
// while their next-weekly continuations overlap (21:00–22:15 vs 22:00), producing the deterministic
// clash. A 26-hour delivery age keeps both confirmations on the same past date so the weekly slots
// land on the same weekday regardless of the runtime clock.
$conflictABooking = $booking('conflict-a', 26, '21:00:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($conflictABooking['confirmation'], $teacherId, 'delivered', 'Synthetic conflict A');
$conflictAPrep = $awaitPreparation(static fn () => $repository->preparationByBooking($conflictABooking['request']));
dzn_pia_assert($conflictAPrep !== null && (string) $conflictAPrep->state === 'prepared', 'the first occupant continuation must prepare');
$conflictBBooking = $booking('conflict-b', 26, '22:00:00');
$preparations->recordTeacherOutcome($conflictBBooking['confirmation'], $teacherId, 'delivered', 'Synthetic conflict B');
$conflictBPrep = $awaitPreparation(static fn () => $repository->preparationByBooking($conflictBBooking['request']));
dzn_pia_assert($conflictBPrep !== null && (string) $conflictBPrep->state === 'prepared', 'a genuine slot clash must still prepare and hold the anchor, got ' . (string) $conflictBPrep->state);
// A continues first and holds the shared weekly slot; B then collides with A's active reservation.
$continuePrepared((string) $conflictAPrep->uid, (int) $conflictABooking['principal']);
$continuePrepared((string) $conflictBPrep->uid, (int) $conflictBBooking['principal']);
$conflictBPrep = $repository->preparationByBooking($conflictBBooking['request']);
$conflictBReservation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_continuation_reservations WHERE continuation_case_id=%d", (int) $conflictBPrep->continuation_case_id));
dzn_pia_assert($conflictBReservation !== null && (string) $conflictBReservation->state === 'conflicted', 'the second continuation must hold a conflicted reservation, got ' . ($conflictBReservation->state ?? 'none'));
dzn_pia_assert(!empty((string) $conflictBReservation->conflict_detail) && str_contains((string) $conflictBReservation->conflict_detail, 'conflicts with'), 'the conflicted reservation must name the occupant, got ' . (string) $conflictBReservation->conflict_detail);
wp_set_current_user($actor);
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_continuation_reservations res INNER JOIN {$p}post_intro_preparations p ON p.continuation_case_id=res.continuation_case_id WHERE res.state='conflicted' AND p.id=%d", (int) $conflictBPrep->id)) === 1, 'Needs attention must surface the conflicted continuation');
$resolveWhileOccupied = null;
try {
    (new \Delnavazan\Platform\Core\Application\CanonicalContinuationService())->resolveConflictedReservation((int) $conflictBPrep->continuation_case_id, gmdate('Y-m-d H:i:s'), (int) $actor);
} catch (Throwable $e) { $resolveWhileOccupied = $e; }
dzn_pia_assert($resolveWhileOccupied !== null && $resolveWhileOccupied->getMessage() === 'teacher_slot_conflict', 'resolving a still-occupied slot must fail closed with teacher_slot_conflict');
// Free A's hold, then B's anchor resolves to active.
$conflictAPrep = $repository->preparationByBooking($conflictABooking['request']);
$wpdb->update($p . 'canonical_continuation_reservations', array('state' => 'released'), array('id' => (int) $conflictAPrep->reservation_id));
$resolved = (new \Delnavazan\Platform\Core\Application\CanonicalContinuationService())->resolveConflictedReservation((int) $conflictBPrep->continuation_case_id, gmdate('Y-m-d H:i:s'), (int) $actor);
dzn_pia_assert(($resolved['resolved'] ?? false) === true && ($resolved['state'] ?? '') === 'active', 'a freed slot must resolve the conflicted hold to active');
$conflictBReservation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_continuation_reservations WHERE continuation_case_id=%d", (int) $conflictBPrep->continuation_case_id));
dzn_pia_assert($conflictBReservation !== null && (string) $conflictBReservation->state === 'active' && (string) $conflictBReservation->conflict_detail === '', 'the resolved hold must be active with no conflict detail');
wp_set_current_user($actor);

// C. Historical outcomes are outside the automation window.
$cutoffBooking = $booking('cutoff', 2, '08:45:00');
$wpdb->update($p . 'booking_request_confirmations', array('starts_at_utc' => '2026-10-20 03:00:00', 'ends_at_utc' => '2026-10-20 03:30:00', 'local_wall_date' => '2026-10-20', 'local_wall_time' => '03:00:00'), array('uid' => $cutoffBooking['confirmation']));
wp_set_current_user($teacherUser);
$cutoffCaught = null;
try { $preparations->recordTeacherOutcome($cutoffBooking['confirmation'], $teacherId, 'delivered', 'Synthetic historical'); } catch (Throwable $e) { $cutoffCaught = $e; }
dzn_pia_assert($cutoffCaught !== null && $cutoffCaught->getMessage() === 'intro_outcome_outside_window', 'historical intro must be outside the automation window');
dzn_pia_assert($repository->preparationByBooking($cutoffBooking['request']) === null, 'historical intro must not create a preparation');

// D. Privacy erasure clears the not-null attestation without failing.
wp_set_current_user($actor);
$eraseSubmission = (new BookingRequestSubmissionService())->submitPublic(array(
    'requested_instrument_id' => $instrumentId,
    'selected_intro_course_id' => $introCourse,
    'full_name' => 'Synthetic Erasure',
    'email' => 'erase-' . $suffix . '@phase-post-intro.invalid',
    'mobile' => '+61400000000',
    'country' => 'AU',
    'city' => 'Brisbane',
    'timezone' => 'UTC',
    'communication_language' => 'en',
    'whatsapp_same_as_mobile' => true,
    'whatsapp_number' => '',
    'privacy_notice_accepted' => true,
    'privacy_notice_version' => '2026-09-05',
    'adult_self_attested' => true,
    'requested_times' => array(array('local_date' => gmdate('Y-m-d', strtotime('+40 days')), 'local_start_time' => '04:17', 'timezone' => 'UTC')),
), dzn_pia_key('erase-request'));
$eraseRequestId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}booking_requests WHERE reference_code=%s", (string) $eraseSubmission['request_reference']));
dzn_pia_assert($eraseRequestId > 0, 'erase request persistence');
(new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingRequestIntakeRepository())->eraseRequestPii($eraseRequestId, $actor, 'synthetic_privacy', hash('sha256', 'privacy-' . $suffix), $now);
$eraseAttestation = (int) $wpdb->get_var($wpdb->prepare("SELECT adult_self_attested FROM {$p}booking_request_contact_snapshots WHERE booking_request_id=%d AND snapshot_sequence=1", $eraseRequestId));
dzn_pia_assert($eraseAttestation === 0, 'privacy erasure must clear the attestation to zero');

// E. Pattern reuse is Teacher-scoped.
$mainPattern = $repository->activePatternFor((int) $main['student'], $standardCourse, $teacherId);
dzn_pia_assert($mainPattern !== null && (int) $mainPattern->id === (int) $prep->pattern_id, 'same-Teacher pattern must be found');
$exactPattern = $repository->patternForSlotAuthority((int) $prep->slot_authority_id);
dzn_pia_assert($exactPattern !== null && (int) $exactPattern->id === (int) $prep->pattern_id, 'pattern lookup must be exact for the slot authority');
$otherTeacher = (int) $fixture['teachers'][1];
$wpdb->update($p . 'commercial_recurring_patterns', array('teacher_id' => $otherTeacher), array('id' => (int) $mainPattern->id));
dzn_pia_assert($repository->activePatternFor((int) $main['student'], $standardCourse, $teacherId) === null, 'a different-Teacher pattern must not be reused');
dzn_pia_assert($repository->activePatternForAnyTeacher((int) $main['student'], $standardCourse) !== null, 'the conflicting pattern must remain visible for the exception');
$wpdb->update($p . 'commercial_recurring_patterns', array('teacher_id' => $teacherId), array('id' => (int) $mainPattern->id));

// F. No-show and cancellation never invite continuation.
foreach (array('student_no_show', 'teacher_cancelled') as $index => $badOutcome) {
    $badBooking = $booking('bad-' . $badOutcome, 3 + $index, '03:2' . $index . ':00');
    wp_set_current_user($teacherUser);
    $result = $preparations->recordTeacherOutcome($badBooking['confirmation'], $teacherId, $badOutcome, 'Synthetic non-delivery');
    $bad = $repository->preparationByBooking($badBooking['request']);
    dzn_pia_assert($bad !== null && (string) $bad->state === 'exception', $badOutcome . ' must become an explicit exception');
    dzn_pia_assert((string) $bad->exception_code === ($badOutcome === 'student_no_show' ? 'intro_student_no_show' : 'intro_cancelled'), $badOutcome . ' exception code');
    dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_student_notifications WHERE delivery_id=%d AND notification_kind='post_intro_invitation'", (int) $badBooking['delivery'])) === 0, $badOutcome . ' must not enqueue a continuation invitation');
    dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE booking_request_id=%d", (int) $badBooking['request'])) === 0, $badOutcome . ' must not create an intro Lesson');
}

// C. Expired reservation is terminal and requires admin intervention.
// 06:05 keeps this hold (06:05-07:20) clear of the main intro's 04:30 continued slot and of the
// no-availability intro at 07:25. Fixed so the band is reproducible.
$expiredBooking = $booking('expired', 4, '06:05:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($expiredBooking['confirmation'], $teacherId, 'delivered', 'Synthetic expiry');
$expiredPrep = $repository->preparationByBooking($expiredBooking['request']);
wp_set_current_user((int) $expiredBooking['principal']);
$continuePrepared((string) $expiredPrep->uid, (int) $expiredBooking['principal']);
$expiredPrep = $repository->preparationByBooking($expiredBooking['request']);
$wpdb->update($p . 'canonical_continuation_reservations', array('expires_at' => gmdate('Y-m-d H:i:s', time() - 60)), array('id' => (int) $expiredPrep->reservation_id));
$expiredCaught = null;
try { $continuePrepared((string) $expiredPrep->uid, (int) $expiredBooking['principal']); } catch (Throwable $e) { $expiredCaught = $e; }
dzn_pia_assert($expiredCaught !== null && $expiredCaught->getMessage() === 'post_intro_invitation_expired', 'an expired hold must be rejected');
$expiredPrep = $repository->preparationByBooking($expiredBooking['request']);
dzn_pia_assert((string) $expiredPrep->state === 'expired', 'an expired hold must become an explicit terminal state');

// D. The durable worker lease is single-owner.
$leaseOne = bin2hex(random_bytes(16));
$leaseTwo = bin2hex(random_bytes(16));
$jobId = (int) $job->id;
$wpdb->update($p . 'post_intro_activation_jobs', array('state' => 'queued', 'next_attempt_at' => gmdate('Y-m-d H:i:s'), 'lease_token_digest' => null, 'lease_expires_at' => null), array('id' => $jobId));
dzn_pia_assert($repository->claimJob($jobId, hash('sha256', $leaseOne), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s', time() + 60)) === true, 'first worker must claim the job');
dzn_pia_assert($repository->claimJob($jobId, hash('sha256', $leaseTwo), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s', time() + 60)) === false, 'second concurrent worker must not claim the leased job');
$leaseThree = bin2hex(random_bytes(16));
$wpdb->update($p . 'post_intro_activation_jobs', array('lease_expires_at' => gmdate('Y-m-d H:i:s', time() - 60)), array('id' => $jobId));
dzn_pia_assert($repository->claimJob($jobId, hash('sha256', $leaseThree), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s', time() + 60)) === true, 'an expired lease must be reclaimable');
$staleRelease = null;
try { $repository->releaseJob($jobId, 'retryable', array('next_attempt_at' => gmdate('Y-m-d H:i:s')), hash('sha256', $leaseOne)); } catch (Throwable $e) { $staleRelease = $e; }
dzn_pia_assert($staleRelease !== null && $staleRelease->getMessage() === 'post_intro_job_lease_lost', 'a stale worker must not overwrite a reclaimed job');
$repository->releaseJob($jobId, 'queued', array('next_attempt_at' => gmdate('Y-m-d H:i:s')), hash('sha256', $leaseThree));

// G. A Teacher retry after a committed outcome with no preparation must resume the workflow.
$replayedPrepId = (int) $prep->id;
$wpdb->delete($p . 'post_intro_preparations', array('id' => $replayedPrepId));
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($main['confirmation'], $teacherId, 'delivered', 'Synthetic resumed outcome');
$recoveredPrep = $repository->preparationByBooking((int) $main['request']);
dzn_pia_assert($recoveredPrep !== null && (int) $recoveredPrep->id !== $replayedPrepId, 'replaying an existing outcome must recreate the missing preparation');
dzn_pia_assert((string) $recoveredPrep->state === 'prepared', 'a resumed preparation must reach the prepared state');

// H. A Term already created by an authorised operator action is identified and funded, not duplicated.
$existingTermBooking = $booking('existing-term', 24, '09:37:00'); // previous day: clear of the cutoff booking's buffered committed intro
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($existingTermBooking['confirmation'], $teacherId, 'delivered', 'Synthetic existing-term delivery');
$existingTermPrep = $repository->preparationByBooking((int) $existingTermBooking['request']);
dzn_pia_assert($existingTermPrep !== null, 'existing-term preparation');
dzn_pia_assert((string) $existingTermPrep->state === 'prepared', 'existing-term preparation must be prepared, got ' . $explainConflict($existingTermPrep));
wp_set_current_user((int) $existingTermBooking['principal']);
$continuePrepared((string) $existingTermPrep->uid, (int) $existingTermBooking['principal']);
$existingTermPrep = $repository->preparationByBooking((int) $existingTermBooking['request']);
$existingEnrolmentId = (int) $existingTermPrep->enrolment_id;
dzn_pia_assert($existingEnrolmentId > 0, 'existing-term enrolment');
wp_set_current_user($actor);
$operatorTerm = (new CanonicalTermAuthorityService())->create(
    $existingEnrolmentId,
    null,
    null,
    array('evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'operator-existing-term:' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s')),
    'operator-existing-term-' . $suffix
);
$operatorTermId = (int) $operatorTerm['term_id'];
$existingOffer = $repository->offer((int) $existingTermPrep->offer_id);
$existingObligations = $repository->obligationsForOffer((int) $existingOffer->id);
$existingObligation = $existingObligations[0];
$existingPaymentAt = gmdate('Y-m-d H:i:s');
$existingPayment = $payments->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live',
    'provider_reference' => 'existing-term-success-' . $suffix,
    'evidence_kind' => 'success',
    'amount_minor' => (string) $existingObligation->amount_minor,
    'currency' => (string) $existingObligation->currency,
    'obligation_reference' => (string) $existingOffer->uid . ':1',
    'provider_occurred_at' => $existingPaymentAt,
    'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'existing-term-success-evidence-' . $suffix,
    'evidence_at' => $now,
), dzn_pia_key('existing-term-success'));
dzn_pia_assert(($existingPayment['processing_state'] ?? '') === 'accepted', 'existing-term settlement must be accepted');
$existingInspection = $recovery->inspect($existingEnrolmentId);
dzn_pia_assert((int) $existingInspection['term_id'] === $operatorTermId, 'inspection must identify the existing Term');
dzn_pia_assert(!in_array('canonical_term', (array) ($existingInspection['planned'] ?? array()), true), 'existing-Term recovery must not plan a second Term');
dzn_pia_assert(in_array('teacher_assignment', (array) ($existingInspection['planned'] ?? array()), true) && in_array('canonical_lessons:12', (array) ($existingInspection['planned'] ?? array()), true), 'existing-Term recovery must plan the Assignment and remaining Lessons');
$existingRecovery = $recovery->recover($existingEnrolmentId);
dzn_pia_assert(($existingRecovery['state'] ?? '') === 'completed', 'existing-Term recovery must complete provisioning');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", $existingEnrolmentId)) === 1, 'existing-Term recovery must not duplicate the Term');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}terms WHERE enrolment_id=%d", $existingEnrolmentId)) === $operatorTermId, 'existing-Term recovery must reuse the operator-created Term');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_assignments WHERE enrolment_id=%d", $existingEnrolmentId)) === 1, 'existing-Term recovery must create one Teacher Assignment');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $operatorTermId)) === 12, 'existing-Term recovery must create twelve Lessons');

// I. Reviewed repair of an unmatched provider evidence row (the production double-hashed legacy shape).
$repairBooking = $booking('unmatched-repair', 2, '12:47:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($repairBooking['confirmation'], $teacherId, 'delivered', 'Synthetic unmatched repair delivery');
$repairPrep = $repository->preparationByBooking((int) $repairBooking['request']);
wp_set_current_user((int) $repairBooking['principal']);
$continuePrepared((string) $repairPrep->uid, (int) $repairBooking['principal']);
$repairPrep = $repository->preparationByBooking((int) $repairBooking['request']);
$repairOffer = $repository->offer((int) $repairPrep->offer_id);
$repairObligations = $repository->obligationsForOffer((int) $repairOffer->id);
$repairObligation = $repairObligations[0];
$rawObligationReference = (string) $repairOffer->uid . ':1';
$legacyObligationReference = CommercialSupport::obligationReference((string) $repairOffer->uid, 1);
$repairAccountReference = 'acct_repair_' . $suffix;
$repairOccurredAt = gmdate('Y-m-d H:i:s');
$repairProviderReference = 'evt_repair_' . $suffix;
wp_set_current_user($actor);
$unmatchedRepair = $payments->ingest(array(
    'provider_key' => 'stripe',
    'provider_mode' => 'live',
    'provider_reference' => $repairProviderReference,
    'evidence_kind' => 'success',
    'amount_minor' => (string) $repairObligation->amount_minor,
    'currency' => (string) $repairObligation->currency,
    'obligation_reference' => $legacyObligationReference,
    'provider_occurred_at' => $repairOccurredAt,
    'provider_account_reference' => $repairAccountReference,
    'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'repair-unmatched-evidence-' . $suffix,
    'evidence_at' => $repairOccurredAt,
), dzn_pia_key('repair-unmatched'));
dzn_pia_assert(($unmatchedRepair['processing_state'] ?? '') === 'unmatched', 'legacy double-hashed metadata must be preserved as unmatched');
$unmatchedEvidenceId = (int) $unmatchedRepair['evidence_id'];
$repairKey = dzn_pia_key('repair-unmatched-settle');
$repairResult = $payments->repairUnmatchedEvidence(
    $repairProviderReference,
    $rawObligationReference,
    $repairAccountReference,
    $repairOccurredAt,
    (int) $repairObligation->amount_minor,
    (string) $repairObligation->currency,
    $repairKey
);
dzn_pia_assert(($repairResult['processing_state'] ?? '') === 'accepted' && !empty($repairResult['repaired']), 'reviewed repair must attribute and settle the exact unmatched evidence');
dzn_pia_assert((int) $repairResult['purchase_id'] > 0, 'reviewed repair must create the purchase');
$repairEvidence = $wpdb->get_row($wpdb->prepare("SELECT processing_state,reason_code,offer_id,obligation_id,purchase_id FROM {$p}commercial_payment_evidence WHERE id=%d", $unmatchedEvidenceId));
dzn_pia_assert($repairEvidence && (string) $repairEvidence->processing_state === 'accepted' && $repairEvidence->reason_code === null && (int) $repairEvidence->offer_id === (int) $repairOffer->id && (int) $repairEvidence->obligation_id === (int) $repairObligation->id && (int) $repairEvidence->purchase_id === (int) $repairResult['purchase_id'], 'repair must correct attribution and preserve provider facts');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", (int) $repairObligation->id)) === 1, 'repair must create exactly one settlement');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE evidence_id=%d AND state='resolved'", $unmatchedEvidenceId)) === 1, 'repair must resolve the unmatched-evidence exception');
$repairPurchasesBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_purchases WHERE offer_id=%d", (int) $repairOffer->id));
$payments->repairUnmatchedEvidence(
    $repairProviderReference,
    $rawObligationReference,
    $repairAccountReference,
    $repairOccurredAt,
    (int) $repairObligation->amount_minor,
    (string) $repairObligation->currency,
    $repairKey
);
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_purchases WHERE offer_id=%d", (int) $repairOffer->id)) === $repairPurchasesBefore, 'repeated repair must not duplicate the purchase');

// Align an accepted evidence ingestion instant that predates its settlement (the production repair
// shape), then prove the normal activation worker can consume the repaired commitment.
$settlementSettledAt = (string) $wpdb->get_var($wpdb->prepare("SELECT settled_at FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", (int) $repairObligation->id));
dzn_pia_assert($settlementSettledAt !== '', 'repair settlement timestamp');
$wpdb->update($p . 'commercial_payment_evidence', array('ingested_at' => gmdate('Y-m-d H:i:s', time() - 120)), array('id' => $unmatchedEvidenceId));
$payments->alignAcceptedEvidenceIngestionTime($unmatchedEvidenceId, dzn_pia_key('align-repair-evidence'));
$alignedEvidence = $wpdb->get_row($wpdb->prepare("SELECT ingested_at,processing_state FROM {$p}commercial_payment_evidence WHERE id=%d", $unmatchedEvidenceId));
dzn_pia_assert($alignedEvidence && (string) $alignedEvidence->processing_state === 'accepted' && (string) $alignedEvidence->ingested_at === $settlementSettledAt, 'timeline repair must align only the accepted evidence ingestion instant');
$repairRecovery = $recovery->recover((int) $repairPrep->enrolment_id);
dzn_pia_assert(($repairRecovery['state'] ?? '') === 'completed', 'repaired evidence must support normal post-intro activation');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", (int) $repairPrep->enrolment_id)) === 1, 'repaired evidence activation must create one Term');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE enrolment_id=%d AND lesson_type='standard'", (int) $repairPrep->enrolment_id)) === 12, 'repaired evidence activation must create twelve Lessons');

/* -------------------------------------------------------------------------------------------------
 * J. Student-selected two-instalment plan, prerequisite gate, later-instalment convergence,
 *    immutable plan after issuance, and out-of-sequence reconciliation.
 * ------------------------------------------------------------------------------------------------- */
$twoBooking = $booking('two-instalment', 2, '14:17:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($twoBooking['confirmation'], $teacherId, 'delivered', 'Synthetic two-instalment delivery');
$twoPrep = $repository->preparationByBooking($twoBooking['request']);
dzn_pia_assert($twoPrep !== null && (string) $twoPrep->state === 'prepared', 'two-instalment preparation');
wp_set_current_user((int) $twoBooking['principal']);
$twoQuote = (new PostIntroPlanQuoteService())->forPreparation($twoPrep, (int) $twoPrep->student_id);
dzn_pia_assert(isset($twoQuote['options'][1]['plan_kind']) && $twoQuote['options'][1]['plan_kind'] === 'two_instalments', 'two-instalment quote option');
$noOptIn = null;
try { $continuations->continue((string) $twoPrep->uid, true, 'two_instalments', (string) $twoQuote['quote_token'], false); } catch (Throwable $error) { $noOptIn = $error; }
dzn_pia_assert($noOptIn !== null && $noOptIn->getMessage() === 'plan_unavailable', 'two instalments must require the explicit opt-in');
$twoAction = $continuations->continue((string) $twoPrep->uid, true, 'two_instalments', (string) $twoQuote['quote_token'], true);
dzn_pia_assert(in_array($twoAction['state'], array('checkout_pending', 'payment_received'), true), 'two-instalment Student action must issue its offer');
$twoPrep = $repository->preparationByBooking($twoBooking['request']);
$twoOffer = $repository->offer((int) $twoPrep->offer_id);
dzn_pia_assert($twoOffer !== null && (string) $twoOffer->plan_kind === 'two_instalments', 'the issued offer must be the selected two-instalment plan');
$twoObligations = $repository->obligationsForOffer((int) $twoOffer->id);
dzn_pia_assert(count($twoObligations) === 2, 'a two-instalment offer must have two obligations');
dzn_pia_assert((int) $twoObligations[0]->sessions_from === 1 && (int) $twoObligations[0]->sessions_to === 6 && (int) $twoObligations[1]->sessions_from === 7 && (int) $twoObligations[1]->sessions_to === 12, 'two-instalment Lesson ranges');
$choice = $repository->activePlanChoice((int) $twoPrep->id);
dzn_pia_assert($choice !== null && (string) $choice->plan_kind === 'two_instalments' && (int) $choice->offer_id === (int) $twoOffer->id, 'the active plan choice must link the issued offer');
$duplicateChoice = null;
$priorErrorSuppression = $wpdb->suppress_errors(true);
try {
    $repository->insertPlanChoice(array('uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(), 'preparation_id' => (int) $twoPrep->id, 'active_slot' => 1, 'student_id' => (int) $twoPrep->student_id, 'plan_kind' => 'full', 'quote_digest' => str_repeat('a', 64), 'quoted_amount_due_minor' => 1, 'currency' => 'AUD', 'instalment_due_at' => null, 'policy_version' => null, 'offer_id' => null, 'chosen_at' => gmdate('Y-m-d H:i:s'), 'chosen_by' => (int) $twoBooking['principal'], 'created_at' => gmdate('Y-m-d H:i:s')));
} catch (Throwable $error) { $duplicateChoice = $error; } finally { $wpdb->suppress_errors($priorErrorSuppression); }
dzn_pia_assert($duplicateChoice !== null && (string) $repository->activePlanChoice((int) $twoPrep->id)->plan_kind === 'two_instalments', 'the unique active-slot guard must reject a competing plan choice');

// Normal Student Checkout for tranche 2 is refused until tranche 1 settles.
$fakeCheckout = new class implements CheckoutSessionPort {
    public function key(): string { return 'stripe'; }
    public function create(\Delnavazan\Platform\Core\Application\Checkout\CheckoutRequest $request): array { throw new RuntimeException('create must not be called'); }
    public function retrieve(string $providerReference): array { throw new RuntimeException('retrieve must not be called'); }
    public function completionEvent(string $providerReference, int $sessionCreatedAt): array { throw new RuntimeException('completionEvent must not be called'); }
    public function expire(string $providerReference): array { throw new RuntimeException('expire must not be called'); }
};
$prerequisiteRefusal = null;
try {
    (new StudentCheckoutInitiationService(null, null, null, $fakeCheckout))->initiate(array('obligation_uid' => (string) $twoObligations[1]->uid));
} catch (Throwable $error) {
    $prerequisiteRefusal = $error;
}
dzn_pia_assert($prerequisiteRefusal !== null && $prerequisiteRefusal->getMessage() === 'checkout_prerequisite_pending', 'normal Checkout for instalment 2 must be refused before instalment 1 settles');

// A provider call that never reported back leaves the attempt in `creating` with the active slot
// held and no redirect URL. Inside the creation window a retry replays the same durable attempt;
// once that window lapses the attempt is closed, its slot released and replaced so the Student can
// start a payable attempt again.
$recordingCheckout = new class implements CheckoutSessionPort {
    public array $attempts = array();
    public function key(): string { return 'stripe'; }
    public function create(\Delnavazan\Platform\Core\Application\Checkout\CheckoutRequest $request): array {
        $this->attempts[] = $request->attemptUid();
        return array('state' => 'failed', 'reason_code' => 'provider_request_rejected');
    }
    public function retrieve(string $providerReference): array { throw new RuntimeException('retrieve must not be called'); }
    public function completionEvent(string $providerReference, int $sessionCreatedAt): array { throw new RuntimeException('completionEvent must not be called'); }
    public function expire(string $providerReference): array { throw new RuntimeException('expire must not be called'); }
};
$attemptFixture = static function (string $state, string $expiresAt, string $createdAt) use ($wpdb, $p, $twoPrep, $twoOffer, $twoObligations): string {
    $uid = \Delnavazan\Platform\Core\Support\Identifier::uid();
    dzn_pia_assert($wpdb->insert($p . 'checkout_sessions', array(
        'uid' => $uid, 'student_id' => (int) $twoPrep->student_id, 'offer_id' => (int) $twoOffer->id,
        'obligation_id' => (int) $twoObligations[0]->id, 'amount_minor' => (int) $twoObligations[0]->amount_minor,
        'currency' => (string) $twoObligations[0]->currency, 'state' => $state, 'active_slot' => 1,
        'request_key_digest' => hash('sha256', 'post-intro-checkout-' . $uid), 'provider_key' => 'stripe',
        'provider_mode' => 'test', 'provider_reference_digest' => null, 'created_at' => $createdAt,
        'created_by' => 1, 'expires_at' => $expiresAt, 'closed_at' => null, 'close_reason' => null,
    )) === 1, 'A disposable checkout attempt fixture is required');
    return $uid;
};
$attemptRow = static function (string $uid) use ($wpdb, $p): ?object {
    return $wpdb->get_row($wpdb->prepare("SELECT uid,state,active_slot,close_reason FROM {$p}checkout_sessions WHERE uid=%s", $uid));
};
$checkoutService = new StudentCheckoutInitiationService(null, null, null, $recordingCheckout);

// The offer's own continuation ran against the disposable stack's unconfigured provider, so the
// truthful refusal must have closed that attempt and released the active slot instead of leaving a
// permanent `creating` row behind. Stage a fresh `creating` attempt to prove the replay window.
$continuationAttempt = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}checkout_sessions WHERE obligation_id=%d ORDER BY id DESC LIMIT 1", (int) $twoObligations[0]->id));
dzn_pia_assert($continuationAttempt !== null && (string) $continuationAttempt->state === 'failed' && $continuationAttempt->active_slot === null && (string) $continuationAttempt->close_reason === 'checkout_provider_unconfigured', 'an unconfigured provider must close the continuation attempt and release the active slot');
$freshAttemptUid = $attemptFixture('creating', gmdate('Y-m-d H:i:s', time() + 240), gmdate('Y-m-d H:i:s'));
$freshInitiation = $checkoutService->initiate(array('obligation_uid' => (string) $twoObligations[0]->uid));
dzn_pia_assert(($freshInitiation['checkout_state'] ?? '') === 'unavailable' && $recordingCheckout->attempts === array($freshAttemptUid), 'a fresh creating attempt must replay its own durable provider key');
$freshRow = $attemptRow($freshAttemptUid);
dzn_pia_assert($freshRow !== null && (string) $freshRow->state === 'failed' && $freshRow->active_slot === null, 'the replayed attempt must be the same row, closed only by the reported provider failure');

$staleAttemptUid = $attemptFixture('creating', gmdate('Y-m-d H:i:s', time() - 60), gmdate('Y-m-d H:i:s', time() - 360));
$recordingCheckout->attempts = array();
$checkoutService->initiate(array('obligation_uid' => (string) $twoObligations[0]->uid));
dzn_pia_assert(count($recordingCheckout->attempts) === 1 && $recordingCheckout->attempts[0] !== $staleAttemptUid, 'a stale creating attempt must be replaced, never replayed');
$staleRow = $attemptRow($staleAttemptUid);
dzn_pia_assert($staleRow !== null && (string) $staleRow->state === 'expired' && $staleRow->active_slot === null && (string) $staleRow->close_reason === 'provider_creation_lapsed', 'a stale creating attempt must be closed as creation-lapsed and release the active slot');
$staleReplacement = $attemptRow($recordingCheckout->attempts[0]);
dzn_pia_assert($staleReplacement !== null && (string) $staleReplacement->uid !== $staleAttemptUid && (string) $staleReplacement->state === 'failed', 'a stale creating attempt must be replaced by one new attempt');

$openAttemptUid = $attemptFixture('open', gmdate('Y-m-d H:i:s', time() - 60), gmdate('Y-m-d H:i:s', time() - 3600));
$recordingCheckout->attempts = array();
$checkoutService->initiate(array('obligation_uid' => (string) $twoObligations[0]->uid));
dzn_pia_assert(count($recordingCheckout->attempts) === 1 && $recordingCheckout->attempts[0] !== $openAttemptUid, 'a lapsed open attempt must be replaced, never replayed');
$openRow = $attemptRow($openAttemptUid);
dzn_pia_assert($openRow !== null && (string) $openRow->state === 'expired' && $openRow->active_slot === null && (string) $openRow->close_reason === 'provider_session_expired', 'a lapsed open attempt must keep expiring on the existing provider-session window');
$openReplacement = $attemptRow($recordingCheckout->attempts[0]);
dzn_pia_assert($openReplacement !== null && (string) $openReplacement->uid !== $openAttemptUid, 'a lapsed open attempt must be replaced by one new attempt');

// A different plan while the offer is still unpaid is now allowed (supersession + provider
// expiry); the paid-offer refusal is asserted right after tranche 1 settles below.

// Before tranche 1, the read projection blocks tranche 2 and never offers a button.
wp_set_current_user((int) $twoBooking['principal']);
$beforeFirst = (new StudentCommercialCheckoutReadService())->read();
$beforeFirstRows = array_values(array_filter($beforeFirst['obligations'], static fn(array $row): bool => (string) ($row['offer_uid'] ?? '') === (string) $twoOffer->uid));
dzn_pia_assert(count($beforeFirstRows) === 2 && $beforeFirstRows[1]['payment_state'] === 'prerequisite_pending' && $beforeFirstRows[1]['action'] === null, 'the read projection must block tranche 2 before tranche 1 settles');

// Tranche 1: verified settlement, six effective Lessons, six further sessions outstanding.
wp_set_current_user($actor);
$twoPaymentAt = gmdate('Y-m-d H:i:s');
$twoFirst = $payments->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'two-first-' . $suffix,
    'evidence_kind' => 'success', 'amount_minor' => (string) $twoObligations[0]->amount_minor,
    'currency' => (string) $twoObligations[0]->currency, 'obligation_reference' => (string) $twoOffer->uid . ':1',
    'provider_occurred_at' => $twoPaymentAt, 'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'two-first-evidence-' . $suffix, 'evidence_at' => $twoPaymentAt,
), dzn_pia_key('two-first'));
dzn_pia_assert(($twoFirst['processing_state'] ?? '') === 'accepted' && (int) ($twoFirst['effective_sessions'] ?? 0) === 6, 'tranche 1 must fund exactly six sessions');
// Money is captured now, so the same snapshot is immutable again: no plan change, no second offer.
$paidPlanChange = null;
try {
    (new CommercialOfferService())->changePlan((int) $twoOffer->id, 'full', (int) $twoPrep->student_id);
} catch (Throwable $error) {
    $paidPlanChange = $error;
}
dzn_pia_assert($paidPlanChange !== null && $paidPlanChange->getMessage() === 'plan_change_unavailable', 'a different plan after payment must be refused');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_offers WHERE continuation_case_id=%d", (int) $twoPrep->continuation_case_id)) === 1, 'a refused plan change must never create a second offer');
$twoPurchaseId = (int) ($twoFirst['purchase_id'] ?? 0);
$twoJob = $repository->activeJobForPurchase($twoPurchaseId);
dzn_pia_assert($twoJob !== null && (int) $twoJob->funding_target === 6, 'tranche 1 must queue a six-session activation target');
$twoRunOne = PostIntroActivationWorker::runJob((int) $twoJob->id);
$twoTermId = (int) $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$p}commercial_term_funding_plans WHERE purchase_id=%d LIMIT 1", $twoPurchaseId));
dzn_pia_assert($twoTermId > 0, 'tranche 1 activation must bind one Term');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $twoTermId)) === 6, 'tranche 1 must materialise only Lessons 1-6');
$twoHalfFunded = (new PostIntroFulfilmentReadService())->forEnrolment((int) $twoPrep->enrolment_id);
dzn_pia_assert(($twoHalfFunded['fulfilment_state'] ?? '') === 'awaiting_next_instalment', 'a half-funded two-instalment Term must be an expected intermediate state');
dzn_pia_assert((int) $twoHalfFunded['lesson_count'] === 6 && (int) $twoHalfFunded['effective_lesson_count'] === 6 && (int) $twoHalfFunded['expected_lesson_count'] === 12, 'the half-funded projection must expose the funded and committed Lesson counts');
dzn_pia_assert(!in_array('lessons_missing', (array) $twoHalfFunded['blockers'], true), 'a half-funded two-instalment Term must not report missing Lessons');
wp_set_current_user($actor);
dzn_pia_assert((new PostIntroRecoveryService())->recover((int) $twoPrep->enrolment_id)['state'] === 'awaiting_next_instalment', 'admin recovery must recognise the expected half-funded state instead of failing');

// After tranche 1, the second instalment becomes normally collectable in the read projection.
wp_set_current_user((int) $twoBooking['principal']);
$afterFirst = (new StudentCommercialCheckoutReadService())->read();
$afterFirstRows = array_values(array_filter($afterFirst['obligations'], static fn(array $row): bool => (string) ($row['offer_uid'] ?? '') === (string) $twoOffer->uid));
dzn_pia_assert(count($afterFirstRows) === 2 && $afterFirstRows[1]['payment_state'] === 'required' && $afterFirstRows[1]['prerequisite_satisfied'] === true, 'tranche 2 must become payable only after tranche 1 settles');
// The original checkout hold is not the life of the plan: an accepted commitment must keep
// tranche 2 payable weeks later, up to its own recorded due date.
$wpdb->update($p . 'commercial_offers', array('expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)), array('id' => (int) $twoOffer->id));
$afterHold = (new StudentCommercialCheckoutReadService())->read();
$afterHoldRows = array_values(array_filter($afterHold['obligations'], static fn(array $row): bool => (string) ($row['offer_uid'] ?? '') === (string) $twoOffer->uid));
dzn_pia_assert(count($afterHoldRows) === 2 && $afterHoldRows[1]['payment_state'] === 'required' && $afterHoldRows[1]['action'] === 'pay', 'an accepted commitment must keep tranche 2 payable after the original checkout hold');

// Simulate the exact race: a worker holds the earlier target while tranche 2 settles, then the
// worker completes the earlier target. The later target must survive and re-arm the job.
$raceLease = bin2hex(random_bytes(16));
$wpdb->update($p . 'post_intro_activation_jobs', array(
    'state' => 'running', 'funding_target' => 6, 'funding_materialised' => 6,
    'lease_token_digest' => hash('sha256', $raceLease),
    'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + 300),
), array('id' => (int) $twoJob->id));
wp_set_current_user($actor);
$twoSecond = $payments->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'two-second-' . $suffix,
    'evidence_kind' => 'success', 'amount_minor' => (string) $twoObligations[1]->amount_minor,
    'currency' => (string) $twoObligations[1]->currency, 'obligation_reference' => (string) $twoOffer->uid . ':2',
    'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'two-second-evidence-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_pia_key('two-second'));
dzn_pia_assert(($twoSecond['processing_state'] ?? '') === 'accepted' && (int) ($twoSecond['effective_sessions'] ?? 0) === 12, 'tranche 2 must raise effective sessions to twelve');
$raceJob = $repository->activeJobForPurchase($twoPurchaseId);
dzn_pia_assert($raceJob !== null && (string) $raceJob->state === 'running' && (int) $raceJob->funding_target === 12, 'a live worker must retain its lease while the target rises to twelve');
$wpdb->update($p . 'post_intro_activation_jobs', array('state' => 'completed', 'funding_materialised' => 6, 'lease_token_digest' => null, 'lease_expires_at' => null, 'completed_at' => gmdate('Y-m-d H:i:s')), array('id' => (int) $raceJob->id));
PostIntroSettlementHook::handle($twoPurchaseId);
$raceJob = $repository->activeJobForPurchase($twoPurchaseId);
dzn_pia_assert($raceJob !== null && (string) $raceJob->state === 'queued' && (int) $raceJob->funding_target === 12, 'a completed earlier target must be re-armed by the later settlement');
$twoRunTwo = PostIntroActivationWorker::runJob((int) $raceJob->id);
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $twoTermId)) === 12, 'tranche 2 must incrementally materialise Lessons 7-12');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d AND v.superseded_at IS NULL", $twoTermId)) === 12, 'tranche 2 must schedule exactly twelve Lessons');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", (int) $twoPrep->enrolment_id)) === 1, 'incremental activation must not duplicate the Term');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_assignments WHERE enrolment_id=%d", (int) $twoPrep->enrolment_id)) === 1, 'incremental activation must not duplicate the Teacher Assignment');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard' AND canonical_sequence<=6", $twoTermId)) === 6, 'tranche 2 must replay, not duplicate, Lessons 1-6');
$twoComplete = (new PostIntroFulfilmentReadService())->forEnrolment((int) $twoPrep->enrolment_id);
dzn_pia_assert(($twoComplete['fulfilment_state'] ?? '') === 'completed' && (int) $twoComplete['lesson_count'] === 12, 'tranche 2 must converge the fulfilment projection to twelve Lessons');

wp_set_current_user((int) $twoBooking['principal']);
$twoRead = (new StudentCommercialCheckoutReadService())->read();
$twoRows = array_values(array_filter($twoRead['obligations'], static fn(array $row): bool => (string) ($row['offer_uid'] ?? '') === (string) $twoOffer->uid));
dzn_pia_assert(count($twoRows) === 2 && $twoRows[0]['term_paid'] === true && (int) $twoRows[0]['paid_instalments'] === 2 && (int) $twoRows[0]['term_sequence'] === 1, 'the Student account must read the term as paid after both instalments');

// Duplicate settlement replay must not add Lessons, settlements or a second job.
$twoSettlementsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements s INNER JOIN {$p}commercial_offer_obligations o ON o.id=s.obligation_id WHERE o.offer_id=%d", (int) $twoOffer->id));
wp_set_current_user($actor);
$payments->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'two-second-' . $suffix,
    'evidence_kind' => 'success', 'amount_minor' => (string) $twoObligations[1]->amount_minor,
    'currency' => (string) $twoObligations[1]->currency, 'obligation_reference' => (string) $twoOffer->uid . ':2',
    'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'two-second-evidence-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_pia_key('two-second-replay'));
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements s INNER JOIN {$p}commercial_offer_obligations o ON o.id=s.obligation_id WHERE o.offer_id=%d", (int) $twoOffer->id)) === $twoSettlementsBefore, 'duplicate tranche 2 evidence must not duplicate settlement');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $twoTermId)) === 12, 'duplicate tranche 2 evidence must not duplicate Lessons');

// K. Out-of-sequence reconciliation: money is recorded, academic funding stays blocked until
//    its prerequisite settles, then the full twelve Lessons converge in order.
$oooBooking = $booking('out-of-sequence', 2, '16:23:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($oooBooking['confirmation'], $teacherId, 'delivered', 'Synthetic out-of-sequence delivery');
$oooPrep = $repository->preparationByBooking($oooBooking['request']);
wp_set_current_user((int) $oooBooking['principal']);
$oooQuote = (new PostIntroPlanQuoteService())->forPreparation($oooPrep, (int) $oooPrep->student_id);
$continuations->continue((string) $oooPrep->uid, true, 'two_instalments', (string) $oooQuote['quote_token'], true);
$oooPrep = $repository->preparationByBooking($oooBooking['request']);
$oooOffer = $repository->offer((int) $oooPrep->offer_id);
$oooObligations = $repository->obligationsForOffer((int) $oooOffer->id);
wp_set_current_user($actor);
$oooSecond = $payments->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'ooo-second-' . $suffix,
    'evidence_kind' => 'success', 'amount_minor' => (string) $oooObligations[1]->amount_minor,
    'currency' => (string) $oooObligations[1]->currency, 'obligation_reference' => (string) $oooOffer->uid . ':2',
    'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'ooo-second-evidence-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_pia_key('ooo-second'));
dzn_pia_assert(($oooSecond['processing_state'] ?? '') === 'accepted' && (int) ($oooSecond['effective_sessions'] ?? -1) === 0, 'an out-of-sequence second payment must record but fund zero sessions');
$oooPurchaseId = (int) $oooSecond['purchase_id'];
$oooJob = $repository->activeJobForPurchase($oooPurchaseId);
dzn_pia_assert($oooJob === null, 'an out-of-sequence second payment must not queue a materialisation job before its prerequisite');
wp_set_current_user((int) $oooBooking['principal']);
$oooRead = (new StudentCommercialCheckoutReadService())->read();
$oooRows = array_values(array_filter($oooRead['obligations'], static fn(array $row): bool => (string) ($row['offer_uid'] ?? '') === (string) $oooOffer->uid));
dzn_pia_assert(count($oooRows) === 2 && $oooRows[1]['payment_state'] === 'paid_prerequisite_pending' && $oooRows[0]['term_paid'] === false, 'an out-of-sequence payment must be visible but not claim a paid term');
wp_set_current_user($actor);
$oooFirst = $payments->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live', 'provider_reference' => 'ooo-first-' . $suffix,
    'evidence_kind' => 'success', 'amount_minor' => (string) $oooObligations[0]->amount_minor,
    'currency' => (string) $oooObligations[0]->currency, 'obligation_reference' => (string) $oooOffer->uid . ':1',
    'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'ooo-first-evidence-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_pia_key('ooo-first'));
dzn_pia_assert(($oooFirst['processing_state'] ?? '') === 'accepted' && (int) ($oooFirst['effective_sessions'] ?? 0) === 12, 'settling the prerequisite must make all twelve sessions effective');
$oooJob = $repository->activeJobForPurchase($oooPurchaseId);
dzn_pia_assert($oooJob !== null && (int) $oooJob->funding_target === 12, 'the prerequisite settlement must queue the full twelve-session target');
PostIntroActivationWorker::runJob((int) $oooJob->id);
$oooTermId = (int) $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$p}commercial_term_funding_plans WHERE purchase_id=%d LIMIT 1", $oooPurchaseId));
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $oooTermId)) === 12, 'out-of-sequence reconciliation must converge to twelve ordered Lessons');

/* -------------------------------------------------------------------------------------------------
 * L. B2b: the second-instalment deadline is opt-in configuration, exactly 168 hours before Lesson 7.
 * ------------------------------------------------------------------------------------------------- */
dzn_pia_assert($twoObligations[1]->due_at === null && $oooObligations[1]->due_at === null, 'an unset deadline policy must leave second instalments without an invented due date');

$deadlineUnsetBooking = $booking('deadline-unset', 2, '10:57:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($deadlineUnsetBooking['confirmation'], $teacherId, 'delivered', 'Synthetic unset-deadline delivery');
$deadlineUnsetPrep = $repository->preparationByBooking($deadlineUnsetBooking['request']);
wp_set_current_user((int) $deadlineUnsetBooking['principal']);
$deadlineUnsetQuote = (new PostIntroPlanQuoteService())->forPreparation($deadlineUnsetPrep, (int) $deadlineUnsetPrep->student_id);
$continuations->continue((string) $deadlineUnsetPrep->uid, true, 'two_instalments', (string) $deadlineUnsetQuote['quote_token'], true);
$deadlineUnsetPrep = $repository->preparationByBooking($deadlineUnsetBooking['request']);
$deadlineUnsetOffer = $repository->offer((int) $deadlineUnsetPrep->offer_id);
$deadlineUnsetObligations = $repository->obligationsForOffer((int) $deadlineUnsetOffer->id);
dzn_pia_assert(count($deadlineUnsetObligations) === 2 && $deadlineUnsetObligations[1]->due_at === null, 'the default unset policy must not invent a second-instalment deadline');
$deadlineUnsetChoice = $repository->activePlanChoice((int) $deadlineUnsetPrep->id);
dzn_pia_assert($deadlineUnsetChoice !== null && $deadlineUnsetChoice->instalment_due_at === null && $deadlineUnsetChoice->policy_version === null, 'an unset policy must record no due instant or policy version');

wp_set_current_user($actor);
$policyService = new CommercialPolicyService();

// An explicit non-approved value fails closed rather than inventing a different deadline. The
// same preparation is retried after the approved value is recorded.
$policyService->set(InstalmentDeadlinePolicy::POLICY_KEY, array(
    'policy_value' => '2', 'value_type' => 'weeks', 'reason_code' => 'owner_invalid_probe',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-b2b-invalid-' . $suffix,
    'evidence_at' => gmdate('Y-m-d H:i:s'),
), 'runtime-b2b-invalid-' . $suffix);
$deadlineBooking = $booking('deadline-configured', 2, '17:43:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($deadlineBooking['confirmation'], $teacherId, 'delivered', 'Synthetic configured-deadline delivery');
$deadlinePrep = $repository->preparationByBooking($deadlineBooking['request']);
wp_set_current_user((int) $deadlineBooking['principal']);
$deadlineQuote = (new PostIntroPlanQuoteService())->forPreparation($deadlinePrep, (int) $deadlinePrep->student_id);
$invalidDeadlineError = null;
try {
    $continuations->continue((string) $deadlinePrep->uid, true, 'two_instalments', (string) $deadlineQuote['quote_token'], true);
} catch (Throwable $error) {
    $invalidDeadlineError = $error;
}
dzn_pia_assert($invalidDeadlineError !== null && $invalidDeadlineError->getMessage() === 'instalment_due_date_policy_invalid', 'a non-approved deadline value must fail closed');
$deadlinePrep = $repository->preparationByBooking($deadlineBooking['request']);
dzn_pia_assert((int) $deadlinePrep->offer_id === 0, 'a refused deadline policy must not issue an offer');

wp_set_current_user($actor);
$policySet = $policyService->set(InstalmentDeadlinePolicy::POLICY_KEY, array(
    'policy_value' => '1', 'value_type' => 'weeks', 'reason_code' => 'owner_approved_b2b',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-b2b-policy-' . $suffix,
    'evidence_at' => gmdate('Y-m-d H:i:s'),
), 'runtime-b2b-policy-' . $suffix);
dzn_pia_assert((int) ($policySet['policy_version'] ?? 0) >= 1, 'an administrator must be able to record the approved deadline policy');
wp_set_current_user((int) $deadlineBooking['principal']);
$continuations->continue((string) $deadlinePrep->uid, true, 'two_instalments', (string) $deadlineQuote['quote_token'], true);
$deadlinePrep = $repository->preparationByBooking($deadlineBooking['request']);
$deadlineOffer = $repository->offer((int) $deadlinePrep->offer_id);
$deadlineObligations = $repository->obligationsForOffer((int) $deadlineOffer->id);
dzn_pia_assert(count($deadlineObligations) === 2 && $deadlineObligations[1]->due_at !== null, 'the configured policy must record a second-instalment due date');
$deadlinePattern = $repository->pattern((int) $deadlinePrep->pattern_id);
$deadlineIntervals = (new CommercialPatternService())->intervalsFor($deadlinePattern, InstalmentDeadlinePolicy::LESSON_SEQUENCE);
$expectedDueAt = gmdate('Y-m-d H:i:s', strtotime((string) $deadlineIntervals[InstalmentDeadlinePolicy::LESSON_SEQUENCE - 1]['starts_at_utc'] . ' UTC') - InstalmentDeadlinePolicy::LEAD_SECONDS);
dzn_pia_assert((string) $deadlineObligations[1]->due_at === $expectedDueAt, 'the due instant must be exactly 168 hours before the canonical Lesson 7 start');
$deadlineChoice = $repository->activePlanChoice((int) $deadlinePrep->id);
dzn_pia_assert($deadlineChoice !== null && (string) $deadlineChoice->instalment_due_at === $expectedDueAt, 'the Student choice must record the derived due instant');
dzn_pia_assert((int) $deadlineChoice->policy_version === (int) $policySet['policy_version'], 'the Student choice must record the exact policy version');
$deadlineOfferPolicies = (new CommercialAuthorityRepository())->offerPolicies((int) $deadlineOffer->id);
$deadlineSnapshot = array_values(array_filter($deadlineOfferPolicies, static fn(object $row): bool => (string) $row->policy_key === InstalmentDeadlinePolicy::POLICY_KEY));
dzn_pia_assert(count($deadlineSnapshot) === 1 && (int) $deadlineSnapshot[0]->policy_version === (int) $policySet['policy_version'], 'the offer must snapshot the exact deadline policy version');

// A future-dated policy version must not hide the currently effective approved version.
wp_set_current_user($actor);
$futurePolicy = $policyService->set(InstalmentDeadlinePolicy::POLICY_KEY, array(
    'policy_value' => '2', 'value_type' => 'weeks',
    'effective_from' => gmdate('Y-m-d H:i:s', time() + 3600),
    'reason_code' => 'owner_future_policy', 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'runtime-b2b-future-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), 'runtime-b2b-future-' . $suffix);
$effectiveNow = (new InstalmentDeadlinePolicy())->forPattern($deadlinePattern, gmdate('Y-m-d H:i:s'));
dzn_pia_assert($effectiveNow['configured'] === true && (int) $effectiveNow['policy_version'] === (int) $policySet['policy_version'] && (string) $effectiveNow['due_at'] === $expectedDueAt, 'a future policy version must not hide the currently effective approved deadline');
$futureInvalid = null;
try {
    (new InstalmentDeadlinePolicy())->forPattern($deadlinePattern, gmdate('Y-m-d H:i:s', time() + 7200));
} catch (Throwable $error) {
    $futureInvalid = $error;
}
dzn_pia_assert($futureInvalid !== null && $futureInvalid->getMessage() === 'instalment_due_date_policy_invalid', 'once effective, an unsupported future value must fail closed');

wp_set_current_user($actor);
$policyService->set(InstalmentDeadlinePolicy::POLICY_KEY, array(
    'reason_code' => 'owner_deferred', 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'runtime-b2b-unset-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), 'runtime-b2b-unset-' . $suffix);
dzn_pia_assert($policyService->current(InstalmentDeadlinePolicy::POLICY_KEY)['set'] === false, 'the deadline policy must remain explicitly unset when deferred');
$afterUnset = (new InstalmentDeadlinePolicy())->forPattern($deadlinePattern, gmdate('Y-m-d H:i:s'));
dzn_pia_assert($afterUnset['configured'] === false && $afterUnset['due_at'] === null && $afterUnset['policy_version'] === null, 'an explicit unset must resolve to no deadline');
$unchangedObligations = $repository->obligationsForOffer((int) $deadlineOffer->id);
$unchangedChoice = $repository->activePlanChoice((int) $deadlinePrep->id);
dzn_pia_assert((string) $unchangedObligations[1]->due_at === $expectedDueAt, 'unsetting the policy must not rewrite an existing offer deadline');
dzn_pia_assert((int) $unchangedChoice->policy_version === (int) $policySet['policy_version'], 'unsetting the policy must not rewrite an existing plan-choice version');

// ---------------------------------------------------------------------------
// Automatic introductory attendance from durable Meet participant sessions.
// The booking Lesson does not exist yet, so this path must re-read the sessions,
// resolve the exact Teacher/Student through the identity registry, apply the same
// 20-minute rule, and record the delivered outcome through the provider actor.
// ---------------------------------------------------------------------------
$autoBooking = $booking('auto-attendance', 3, '03:10:00', gmdate('Y-m-d', strtotime('+15 days')));
// 03:10 + the 75-minute continued slot ends at 04:25, which is why the main intro above is held
// inside 04:26-04:35 instead of the whole 04:0x-04:5x hour.
$autoConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $autoBooking['confirmation']));
dzn_pia_assert($autoConfirmation !== null, 'auto-attendance confirmation required');
$autoStart = (string) $autoConfirmation->starts_at_utc;
$autoEnd = (string) $autoConfirmation->ends_at_utc;

wp_set_current_user($actor);
$providerActorId = ProviderEvidenceSystemActor::provision();
dzn_pia_assert($providerActorId > 0 && ProviderEvidenceSystemActor::isConfigured(), 'provider evidence actor must be provisioned for automatic attendance');
$teacherMeetAccount = 'users/auto-teacher-' . $suffix;
$studentMeetAccount = 'users/auto-student-' . $suffix;
$identities = new CanonicalAttendanceIdentityService();
$identities->record(array(
    'provider_code' => 'google_meet', 'participant_role' => 'teacher', 'participant_id' => $teacherId,
    'provider_account_key' => $teacherMeetAccount,
    'provenance_reference' => 'runtime-auto-teacher', 'evidence_reference' => 'runtime-auto-teacher-' . $suffix,
), 'runtime-auto-map-teacher-' . $suffix);
$identities->record(array(
    'provider_code' => 'google_meet', 'participant_role' => 'student', 'participant_id' => (int) $autoBooking['student'],
    'provider_account_key' => $studentMeetAccount,
    'provenance_reference' => 'runtime-auto-student', 'evidence_reference' => 'runtime-auto-student-' . $suffix,
), 'runtime-auto-map-student-' . $suffix);

$organizerConnection = $wpdb->get_row("SELECT * FROM {$p}meet_workspace_connections WHERE active_slot=1 ORDER BY id DESC LIMIT 1");
$organizerIdentity = hash('sha256', 'runtime-auto-organizer-' . $suffix);
if (!$organizerConnection) {
    $organizerUid = \Delnavazan\Platform\Core\Support\Identifier::uid();
    $organizerInserted = $wpdb->insert($p . 'meet_workspace_connections', array(
        'uid' => $organizerUid, 'organizer_email' => GoogleWorkspaceClassroomRule::organizerEmail(),
        'connection_state' => 'connected', 'connection_version' => 1, 'active_slot' => 1,
        'scope_snapshot' => GoogleWorkspaceClassroomRule::scopeSnapshot(),
        'consent_version' => GoogleWorkspaceClassroomRule::CONSENT_VERSION,
        'identity_digest' => $organizerIdentity, 'identity_state' => 'verified', 'failure_reason_code' => null,
        'authorized_at' => '2020-01-01 00:00:00', 'connected_at' => '2020-01-01 00:00:00', 'last_checked_at' => $now,
        'disconnected_at' => null, 'revoked_at' => null,
        'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor,
    ));
    dzn_pia_assert($organizerInserted === 1, 'auto-attendance organizer connection persistence');
} else {
    $organizerUid = (string) $organizerConnection->uid;
    $organizerUpdated = $wpdb->update($p . 'meet_workspace_connections', array(
        'connection_state' => 'connected', 'identity_digest' => $organizerIdentity, 'identity_state' => 'verified',
        'connected_at' => '2020-01-01 00:00:00', 'disconnected_at' => null, 'revoked_at' => null,
        'updated_at' => $now, 'updated_by' => $actor,
    ), array('id' => (int) $organizerConnection->id));
    dzn_pia_assert($organizerUpdated !== false, 'auto-attendance organizer connection alignment');
}
$organizerBinding = MeetOrganizerAuthority::bindingReference($organizerUid, $organizerIdentity);
$organizerLiaison = $identities->record(array(
    'provider_code' => 'google_meet', 'participant_role' => 'liaison', 'participant_id' => 0,
    'provider_account_key' => 'users/auto-organizer-' . $suffix, 'state' => 'verified',
    'provenance_reference' => 'runtime-auto-organizer-liaison',
    'evidence_reference' => $organizerBinding,
), 'runtime-auto-map-organizer-' . $suffix);
dzn_pia_assert(($organizerLiaison['state'] ?? '') === 'verified', 'auto-attendance organizer liaison persistence');
$autoSpaceName = 'spaces/runtime-auto-' . $suffix;
$autoClassroomId = (int) $wpdb->insert($p . 'meet_classrooms', array(
    'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
    'lesson_id' => null, 'schedule_version_id' => null, 'booking_confirmation_id' => (int) $autoConfirmation->id,
    'space_name' => $autoSpaceName,
    'classroom_kind' => 'booking_confirmation', 'teacher_id' => $teacherId, 'student_id' => 0,
    'teacher_email_digest' => hash('sha256', 'runtime-auto-teacher-' . $suffix),
    'student_email_digest' => hash('sha256', 'runtime-auto-student-' . $suffix),
    'organizer_email' => 'classroom@delnavazan.com', 'calendar_id' => 'primary',
    'classroom_state' => 'ready', 'active_slot' => 1, 'recording_state' => 'not_requested',
    'cohost_state' => 'ready', 'starts_at_utc' => $autoStart, 'ends_at_utc' => $autoEnd,
    'schedule_timezone' => 'UTC', 'version' => 1,
    'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor,
));
dzn_pia_assert($autoClassroomId > 0, 'auto-attendance classroom persistence');
$autoSealed = (new ProviderReferenceVault())->seal('meet_classroom', $autoClassroomId, array(
    'space_name' => $autoSpaceName, 'space_origin' => 'app',
    'space_organizer' => GoogleWorkspaceClassroomRule::organizerEmail(),
    'space_organizer_binding' => $organizerBinding,
));
$autoReferenceId = (int) $wpdb->insert($p . 'meet_classroom_references', array_merge($autoSealed, array(
    'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(), 'classroom_id' => $autoClassroomId,
    'state' => 'active', 'active_slot' => 1, 'created_at' => $now, 'created_by' => $actor,
    'retired_at' => null, 'retired_by' => null,
)));
dzn_pia_assert($autoReferenceId > 0, 'auto-attendance classroom reference persistence');
$autoRecordId = (int) $wpdb->insert($p . 'meet_conference_records', array(
    'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(), 'classroom_id' => $autoClassroomId,
    'conference_record_name' => 'conferenceRecords/runtime-auto-' . $suffix,
    'space_name' => $autoSpaceName,
    'start_time' => $autoStart, 'end_time' => $autoEnd, 'recording_expected' => 0,
    'discovered_at' => $now, 'created_at' => $now,
));
dzn_pia_assert($autoRecordId > 0, 'auto-attendance conference record persistence');
$autoJoin = gmdate('Y-m-d H:i:s', strtotime($autoStart . ' UTC +5 minutes'));
$autoLeave = gmdate('Y-m-d H:i:s', strtotime($autoStart . ' UTC +27 minutes'));
foreach (array(
    array('role' => 'teacher', 'account' => $teacherMeetAccount),
    array('role' => 'student', 'account' => $studentMeetAccount),
) as $participant) {
    $ok = $wpdb->insert($p . 'meet_participant_sessions', array(
        'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
        'classroom_id' => $autoClassroomId, 'conference_record_id' => $autoRecordId,
        'participant_name' => 'participants/runtime-auto-' . $participant['role'] . '-' . $suffix,
        'participant_type' => 'signedin',
        'participant_account_digest' => CanonicalAttendanceIdempotency::evidence((string) $participant['account']),
        'participant_session_name' => 'participantSessions/runtime-auto-' . $participant['role'] . '-' . $suffix,
        'join_at_utc' => $autoJoin, 'leave_at_utc' => $autoLeave, 'observed_at' => $now,
        'mapped_role' => null, 'mapped_participant_id' => null, 'mapping_state' => 'unverified',
        'created_at' => $now,
    ));
    dzn_pia_assert($ok === 1, 'auto-attendance participant session persistence: ' . $participant['role']);
}

// settleClassroom() refuses while [end + 1h] is still in the future, and this fixture's class is
// pinned to a fixed wall time. Decide at an explicit instant just after the qualifying window so the
// suite is independent of the clock it runs on (the service takes $now for exactly this).
$autoWindow = \Delnavazan\Platform\Core\Application\CanonicalAttendanceRule::window($autoStart, $autoEnd);
$autoSettlementAt = gmdate('Y-m-d H:i:s', (int) $autoWindow['window_end_ts'] + 60);
$autoSettlement = (new MeetIntroAttendanceService())->settleClassroom($autoClassroomId, $autoSettlementAt);
dzn_pia_assert(($autoSettlement['state'] ?? '') === 'delivered', 'automatic introductory attendance must deliver on qualifying provider evidence');
$autoOutcome = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", (int) $autoBooking['request']));
dzn_pia_assert($autoOutcome !== null && (string) $autoOutcome->outcome === 'delivered' && (string) $autoOutcome->source === 'provider_evidence', 'automatic attendance must record the provider-evidence delivered outcome');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='intro_attendance.auto_delivered'", (int) $autoBooking['request'])) === 1, 'automatic attendance must leave exactly one audit event');

$autoRepeat = (new MeetIntroAttendanceService())->settleClassroom($autoClassroomId, $autoSettlementAt);
dzn_pia_assert(($autoRepeat['state'] ?? '') === 'already_recorded', 'a repeated automatic-attendance pass must not re-record the outcome');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", (int) $autoBooking['request'])) === 1, 'a repeated automatic-attendance pass must keep one outcome');

/* -------------------------------------------------------------------------------------------------
 * M. The term payment step applies a Student discount code before any hosted Checkout exists.
 * ------------------------------------------------------------------------------------------------- */
$promotions = new \Delnavazan\Platform\Core\Application\CommercialPromotionService();
wp_set_current_user($actor);
dzn_pia_assert(user_can($actor, 'dzn_manage_commercial_promotions'), 'the runtime administrator must hold the promotion capability');
$discountCode = 'RUNTIME10-' . strtoupper(substr($suffix, 0, 4));
$promotion = $promotions->define(array(
    'promotion_code' => $discountCode, 'kind' => 'percentage', 'percentage_bp' => 1000,
    'per_beneficiary_limit' => 1, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'runtime-discount-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_pia_key('promotion'));
dzn_pia_assert((int) ($promotion['promotion_id'] ?? 0) > 0, 'an administrator must be able to define the discount code');

$discountBooking = $booking('discount', 2, '00:17:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($discountBooking['confirmation'], $teacherId, 'delivered', 'Synthetic discount delivery');
$discountPrep = $repository->preparationByBooking($discountBooking['request']);
dzn_pia_assert($discountPrep !== null && (string) $discountPrep->state === 'prepared', 'discount preparation must be prepared, got ' . ($discountPrep ? $explainConflict($discountPrep) : 'missing'));
wp_set_current_user((int) $discountBooking['principal']);
$discountQuote = (new PostIntroPlanQuoteService())->forPreparation($discountPrep, (int) $discountPrep->student_id);
$discountCard = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $discountBooking['student']);
dzn_pia_assert(count($discountCard) === 1 && $discountCard[0]['promotion_eligible'] === true && $discountCard[0]['promotion_applied'] === false, 'the term payment card must offer the discount field before a code is applied');

// A wrong code is refused safely and leaves the issued offer payable and unchanged.
$discountRefusal = null;
try {
    $continuations->continue((string) $discountPrep->uid, true, 'full', (string) $discountQuote['quote_token'], false, 'NOT-A-REAL-CODE');
} catch (Throwable $error) { $discountRefusal = $error; }
dzn_pia_assert($discountRefusal !== null && $discountRefusal->getMessage() === 'post_intro_promotion_invalid', 'an unknown code must return the controlled invalid status, got ' . ($discountRefusal ? get_debug_type($discountRefusal) . ': ' . $discountRefusal->getMessage() : 'no exception'));
$discountPrep = $repository->preparationByBooking($discountBooking['request']);
$issuedDiscountOffer = $repository->offer((int) $discountPrep->offer_id);
dzn_pia_assert($issuedDiscountOffer !== null && (string) $issuedDiscountOffer->state === 'issued' && $issuedDiscountOffer->promotion_id === null, 'a refused code must leave the issued offer payable and un-discounted');
dzn_pia_assert((string) $discountPrep->state === 'checkout_pending', 'a refused code must keep the invitation actionable');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_offers WHERE continuation_case_id=%d", (int) $discountPrep->continuation_case_id)) === 1, 'a refused code must not create an offer revision');
$retryCard = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $discountBooking['student']);
dzn_pia_assert(count($retryCard) === 1 && $retryCard[0]['promotion_eligible'] === true && $retryCard[0]['promotion_applied'] === false, 'a refused code must leave the discount field available for a retry');

// The same Student submits the valid code: the issued snapshot is superseded, never edited.
$discountAction = $continuations->continue((string) $discountPrep->uid, true, 'full', (string) $discountQuote['quote_token'], false, $discountCode);
dzn_pia_assert(($discountAction['state'] ?? '') === 'checkout_pending', 'the discounted payment step must stay payable');
$discountPrep = $repository->preparationByBooking($discountBooking['request']);
$discountedOffer = $repository->offer((int) $discountPrep->offer_id);
$discountedRows = (new CommercialAuthorityRepository())->offersForContinuation((int) $discountPrep->continuation_case_id);
$supersededRows = array_values(array_filter($discountedRows, static fn(object $row): bool => (string) $row->state === 'superseded'));
$expectedDiscount = \Delnavazan\Platform\Core\Application\CommercialMoney::percentage((int) $issuedDiscountOffer->base_amount_minor, 1000);
dzn_pia_assert($discountedOffer !== null && (int) $discountedOffer->id !== (int) $issuedDiscountOffer->id, 'the discounted offer must be a new immutable revision');
dzn_pia_assert((int) $discountedOffer->promotion_id === (int) $promotion['promotion_id'] && (int) $discountedOffer->promotion_amount_minor === $expectedDiscount, 'the live revision must snapshot the exact promotion and amount');
dzn_pia_assert((int) $discountedOffer->amount_due_minor === (int) $issuedDiscountOffer->base_amount_minor - $expectedDiscount, 'the payable amount must be the canonical discounted amount');
dzn_pia_assert((int) $discountedOffer->base_amount_minor === (int) $issuedDiscountOffer->base_amount_minor, 'discounting must not rewrite the base price');
dzn_pia_assert(count($supersededRows) === 1 && (string) $supersededRows[0]->state === 'superseded', 'the original snapshot must become superseded history');
dzn_pia_assert((int) $discountPrep->offer_id === (int) $discountedOffer->id && (string) $discountPrep->offer_uid === (string) $discountedOffer->uid, 'the preparation must follow the live discounted revision');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_promotion_redemptions WHERE promotion_id=%d", (int) $promotion['promotion_id'])) === 0, 'an unpaid discounted offer must not consume the code');

// The card now reports the applied code and no longer offers another one.
$discountCard = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $discountBooking['student']);
dzn_pia_assert(count($discountCard) === 1 && $discountCard[0]['promotion_applied'] === true && $discountCard[0]['promotion_eligible'] === false, 'the card must stop offering a code once the revision carries one');
$discountedObligations = $repository->obligationsForOffer((int) $discountedOffer->id);
dzn_pia_assert(count($discountedObligations) === 1 && (int) $discountedObligations[0]->amount_minor === (int) $discountedOffer->amount_due_minor, 'the discounted obligation must be the payable amount, not a client value');

// A 100% code settles internally: the Student is enrolled without a provider Checkout or a charge.
$freeCode = 'RUNTIMEFREE-' . strtoupper(substr($suffix, 0, 4));
// Defining a code is an owner action; the preceding assertions left the Student principal current.
wp_set_current_user($actor);
$freePromotion = $promotions->define(array(
    'promotion_code' => $freeCode, 'kind' => 'percentage', 'percentage_bp' => 10000,
    'per_beneficiary_limit' => 1, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'runtime-free-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_pia_key('promotion-free'));
$freeBooking = $booking('discount-free', 2, '01:47:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($freeBooking['confirmation'], $teacherId, 'delivered', 'Synthetic full-discount delivery');
$freePrep = $repository->preparationByBooking($freeBooking['request']);
wp_set_current_user((int) $freeBooking['principal']);
$freeQuote = (new PostIntroPlanQuoteService())->forPreparation($freePrep, (int) $freePrep->student_id);
$freeAction = $continuations->continue((string) $freePrep->uid, true, 'full', (string) $freeQuote['quote_token'], false, $freeCode);
dzn_pia_assert(($freeAction['state'] ?? '') === 'payment_received' && $freeAction['redirect_url'] === null, 'a fully discounted term must settle without a provider redirect');
$freePrep = $repository->preparationByBooking($freeBooking['request']);
dzn_pia_assert((string) $freePrep->state === 'payment_received', 'a fully discounted term must be recorded as paid');
$freeOffer = $repository->offer((int) $freePrep->offer_id);
dzn_pia_assert($freeOffer !== null && (int) $freeOffer->amount_due_minor === 0 && (int) $freeOffer->promotion_id === (int) $freePromotion['promotion_id'], 'the live revision must carry the full discount');
$freeObligations = $repository->obligationsForOffer((int) $freeOffer->id);
dzn_pia_assert(count($freeObligations) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", (int) $freeObligations[0]->id)) === 1, 'the zero-value obligation must have exactly one internal settlement');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}post_intro_activation_jobs WHERE preparation_id=%d", (int) $freePrep->id)) === 1, 'the paid term must enqueue exactly one activation job');

/* -------------------------------------------------------------------------------------------------
 * N–R. Academy resume surface: historical occurrences, window re-opens, step-distinct diagnosis.
 *
 * Every new scenario sits on its own weekly-slot date (hoursAgo 50/74/98/122/146 → the slot lands
 * day+5…day+1), so the new holds can never collide with the A–M bands on day+6/day+7 or with each
 * other, regardless of the wall clock the runtime runs at.
 * ------------------------------------------------------------------------------------------------- */
dzn_pia_assert(user_can($actor, 'dzn_manage_post_intro_automation') && user_can($actor, 'dzn_manage_booking_request_coordination') && user_can($actor, 'dzn_manage_canonical_continuation'), 'the runtime administrator must hold the post-intro resume and continuation capabilities');

// N. A delivered introduction stays historical (request #56): the original occurrence is frozen,
// a duplicate at its weekly slot is cancelled, rescheduling is refused, the first regular class
// moves without touching the occurrence, and repeated resumes never reopen or duplicate anything.
$nBooking = $booking('n', 50, '09:15:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($nBooking['confirmation'], $teacherId, 'delivered', 'Synthetic request-56 delivery');
$nPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $nBooking['request']));
dzn_pia_assert($nPrep !== null && (string) $nPrep->state === 'prepared', 'N delivered intro must prepare the continuation');
$nConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $nBooking['confirmation']));
dzn_pia_assert($nConfirmation !== null, 'N confirmation required');
$nLessonId = (int) $nPrep->intro_lesson_id;
$nSchedule = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lesson_schedule_versions WHERE lesson_id=%d AND superseded_at IS NULL", $nLessonId));
dzn_pia_assert($nSchedule !== null && (string) $nSchedule->starts_at_utc === (string) $nConfirmation->starts_at_utc && (string) $nSchedule->ends_at_utc === (string) $nConfirmation->ends_at_utc, 'the original occurrence must be bound exactly to the confirmation');
$nOrigStarts = (string) $nSchedule->starts_at_utc;
$nOrigEnds = (string) $nSchedule->ends_at_utc;
$nOrigTz = (string) $nSchedule->schedule_timezone;
dzn_pia_assert($nOrigTz === 'UTC', 'N occurrence must be recorded in UTC');
$nSlot = $repository->slotAuthorityForIntro($nLessonId);
dzn_pia_assert($nSlot !== null, 'N weekly slot authority required');
$nSlotStart = (string) $nSlot->starts_at_utc;
$nSlotOccEnd = (string) $nSlot->occupied_ends_at_utc;

// A duplicate booking at the same weekly slot is committed Teacher capacity until it is
// cancelled (per #1140 the cancellation releases the slot for the continuation hold).
$nDup = $booking('n-dup', 50, '09:15:00');
$nDupConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $nDup['confirmation']));
dzn_pia_assert($nDupConfirmation !== null, 'N duplicate confirmation required');
dzn_pia_assert($wpdb->update($p . 'booking_request_requested_times', array(
    'local_date' => gmdate('Y-m-d', strtotime($nSlotStart . ' UTC')),
    'local_start_time' => gmdate('H:i:s', strtotime($nSlotStart . ' UTC')),
    'timezone' => 'UTC',
    'starts_at_utc' => $nSlotStart,
    'instructional_ends_at_utc' => gmdate('Y-m-d H:i:s', strtotime($nSlotStart . ' UTC +30 minutes')),
    'occupied_ends_at_utc' => gmdate('Y-m-d H:i:s', strtotime($nSlotStart . ' UTC +45 minutes')),
), array('id' => (int) $nDupConfirmation->requested_time_id)) === 1, 'duplicate requested time must land on the weekly slot');
dzn_pia_assert($wpdb->update($p . 'booking_request_confirmations', array(
    'starts_at_utc' => $nSlotStart,
    'ends_at_utc' => gmdate('Y-m-d H:i:s', strtotime($nSlotStart . ' UTC +30 minutes')),
    'local_wall_date' => gmdate('Y-m-d', strtotime($nSlotStart . ' UTC')),
    'local_wall_time' => gmdate('H:i:s', strtotime($nSlotStart . ' UTC')),
), array('id' => (int) $nDupConfirmation->id)) === 1, 'duplicate confirmation must land on the weekly slot');
$nDupOccupies = array_values(array_filter((new \Delnavazan\Platform\Core\Infrastructure\Repository\TeacherBookingOccupancyQuery())->committedConfirmationConflicts($teacherId, $nSlotStart, $nSlotOccEnd, 0), static fn (array $row): bool => (int) $row['conflict_id'] === (int) $nDupConfirmation->id));
dzn_pia_assert(count($nDupOccupies) === 1, 'a future confirmed duplicate must be committed Teacher capacity at the weekly slot');
wp_set_current_user($actor);
$nCancel = (new \Delnavazan\Platform\Core\Application\AcademyIntroCommandService())->cancel((int) $nDup['request'], (int) $nDupConfirmation->id, (int) $nDupConfirmation->version);
dzn_pia_assert(($nCancel['state'] ?? '') === 'cancelled', 'the duplicate must cancel through the Academy command');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_cancellations WHERE booking_request_id=%d", (int) $nDup['request'])) === 1, 'the cancellation must leave one durable row');
$nDupReleased = array_values(array_filter((new \Delnavazan\Platform\Core\Infrastructure\Repository\TeacherBookingOccupancyQuery())->committedConfirmationConflicts($teacherId, $nSlotStart, $nSlotOccEnd, 0), static fn (array $row): bool => (int) $row['conflict_id'] === (int) $nDupConfirmation->id));
dzn_pia_assert(count($nDupReleased) === 0, 'cancelling the duplicate must release the weekly slot (per #1140)');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", (int) $nBooking['request'])) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}post_intro_preparations WHERE booking_request_id=%d", (int) $nBooking['request'])) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE booking_request_id=%d", (int) $nBooking['request'])) === 1, 'the duplicate cancellation must never disturb the delivered original');

// Rescheduling a delivered introduction is refused: its occurrence is locked history.
$nRescheduleRefused = null;
try {
    (new \Delnavazan\Platform\Core\Application\AcademyIntroCommandService())->reschedule((int) $nBooking['request'], (int) $nConfirmation->id, (int) $nConfirmation->version, '2030-01-01', '10:00', 'UTC');
} catch (Throwable $nRescheduleError) {
    $nRescheduleRefused = $nRescheduleError;
}
dzn_pia_assert($nRescheduleRefused !== null && $nRescheduleRefused->getMessage() === 'intro_occurrence_history_locked', 'a delivered introduction must refuse rescheduling as locked history');

// The Student chooses the plan, then the first regular class moves +1h pre-activation: the
// introductory occurrence stays untouched while the slot authority and the hold move together.
wp_set_current_user((int) $nBooking['principal']);
$nAction = $continuePrepared((string) $nPrep->uid, (int) $nBooking['principal']);
dzn_pia_assert(in_array($nAction['state'], array('checkout_pending', 'payment_received'), true), 'N Student action must issue the offer');
$nPrep = $repository->preparationByBooking((int) $nBooking['request']);
dzn_pia_assert((int) $nPrep->continuation_case_id > 0 && (int) $nPrep->reservation_id > 0, 'N must hold its case and reservation before the first-class move');
$nReservationBefore = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_continuation_reservations WHERE continuation_case_id=%d", (int) $nPrep->continuation_case_id));
$nSlotBefore = $repository->slotAuthorityForIntro($nLessonId);
dzn_pia_assert($nReservationBefore !== null && $nSlotBefore !== null && (string) $nReservationBefore->starts_at_utc === (string) $nSlotBefore->starts_at_utc, 'the hold must be bound to the slot authority');
// The pre-activation move reads the preparation's enrolment pointer to choose between the hold
// move and the canonical lesson revision. The production checkpoint writes the enrolment during
// the Student action, so restore the pre-enrolment-checkpoint shape for the move; the enrolment
// row itself stays and the pointer is restored afterwards.
$nEnrolmentPointer = (int) $nPrep->enrolment_id;
wp_set_current_user($actor);
dzn_pia_assert($wpdb->update($p . 'post_intro_preparations', array('enrolment_id' => null), array('id' => (int) $nPrep->id)) === 1, 'pre-activation checkpoint fixture');
$nMoved = null;
try {
    $nMoved = (new \Delnavazan\Platform\Core\Application\AcademyIntroCommandService())->moveFirstClass(
        (int) $nBooking['request'],
        'UTC',
        gmdate('Y-m-d', strtotime($nSlotBefore->starts_at_utc . ' UTC')),
        gmdate('H:i:00', strtotime($nSlotBefore->starts_at_utc . ' UTC') + 3600),
        'Synthetic one-hour shift'
    );
} finally {
    $wpdb->update($p . 'post_intro_preparations', array('enrolment_id' => $nEnrolmentPointer), array('id' => (int) $nPrep->id));
}
dzn_pia_assert(is_array($nMoved) && ($nMoved['starts_at_utc'] ?? '') === gmdate('Y-m-d H:i:s', strtotime($nSlotBefore->starts_at_utc . ' UTC') + 3600), 'the pre-activation move must land one hour after the slot');
$nScheduleAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lesson_schedule_versions WHERE lesson_id=%d AND superseded_at IS NULL", $nLessonId));
dzn_pia_assert((string) $nScheduleAfter->starts_at_utc === $nOrigStarts && (string) $nScheduleAfter->ends_at_utc === $nOrigEnds, 'the introductory occurrence must stay untouched by the first-class move');
$nSlotAfter = $repository->slotAuthorityForIntro($nLessonId);
$nReservationAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_continuation_reservations WHERE continuation_case_id=%d", (int) $nPrep->continuation_case_id));
$nExpectedMovedStart = gmdate('Y-m-d H:i:s', strtotime($nSlotBefore->starts_at_utc . ' UTC') + 3600);
dzn_pia_assert((string) $nSlotAfter->starts_at_utc === $nExpectedMovedStart && (string) $nReservationAfter->starts_at_utc === $nExpectedMovedStart, 'the slot authority and the reservation must move together');
dzn_pia_assert((int) $nReservationAfter->reservation_version === (int) $nReservationBefore->reservation_version + 1, 'the moved hold must increment its reservation version');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='post_intro.first_class_moved'", (int) $nBooking['request'])) === 1, 'the first-class move must leave exactly one audit event');

// Two resumes on the healthy moved case record two correlation ids and never reopen the window.
wp_set_current_user($actor);
$nResume = new \Delnavazan\Platform\Core\Application\PostIntroEnrolmentResumeService();
$nResume1 = $nResume->resume((int) $nBooking['request'], $actor, 'Synthetic resume #1');
$nResume2 = $nResume->resume((int) $nBooking['request'], $actor, 'Synthetic resume #2');
dzn_pia_assert((string) $nResume1['correlation_id'] !== '' && (string) $nResume2['correlation_id'] !== '' && $nResume1['correlation_id'] !== $nResume2['correlation_id'], 'each resume must record its own correlation id');
dzn_pia_assert(in_array($nResume1['action_taken'], array('none', 'repair_invitation'), true) && in_array($nResume2['action_taken'], array('none', 'repair_invitation'), true), 'a healthy delivered continuation must never reopen the payment window');
dzn_pia_assert(count($repository->recoveryAttemptsForRequest((int) $nBooking['request'])) >= 2, 'both resumes must append to the recovery history');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_student_notifications WHERE delivery_id=%d AND notification_kind='post_intro_invitation'", (int) $nBooking['delivery'])) === 1, 'exactly one durable invitation row');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_continuation_reservations WHERE continuation_case_id=%d", (int) $nPrep->continuation_case_id)) === 1, 'exactly one reservation for the case');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}post_intro_preparations WHERE booking_request_id=%d", (int) $nBooking['request'])) === 1, 'exactly one preparation');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}enrolments WHERE student_id=%d AND teacher_id=%d", (int) $nBooking['student'], $teacherId)) === 1, 'resumes must never duplicate the enrolment');

// Portals agree: the Student keeps the ORIGINAL occurrence and the Teacher sees history only.
$nCard = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $nBooking['student']);
dzn_pia_assert(count($nCard) === 1 && ($nCard[0]['intro_starts_at_utc'] ?? '') === $nOrigStarts, 'the Student card must keep the ORIGINAL intro start, not the moved hold');
wp_set_current_user($teacherUser);
$nTeacherModel = dzn_theme_platform_teacher_model('classes');
$nIntroLessonUid = (string) $wpdb->get_var($wpdb->prepare("SELECT uid FROM {$p}lessons WHERE id=%d", $nLessonId));
$nIntroVisibleFuture = array_values(array_filter(array_merge((array) ($nTeacherModel['today_classes'] ?? array()), (array) ($nTeacherModel['next_classes'] ?? array())), static fn (array $row): bool => (string) ($row['lesson_uid'] ?? '') === $nIntroLessonUid));
dzn_pia_assert(count($nIntroVisibleFuture) === 0, 'the delivered intro must be history, never a future class');
$nRecordedRow = array_values(array_filter((array) ($nTeacherModel['post_intro_recorded_outcomes'] ?? array()), static fn (array $row): bool => (string) ($row['student'] ?? '') === 'Synthetic Post Intro n'));
dzn_pia_assert(count($nRecordedRow) === 1, 'the recorded outcome list must keep the delivered result');
dzn_pia_assert(!empty($nCard[0]['plan_options']), 'the Student must keep the plan chooser after the first-class move');
dzn_pia_assert(($nCard[0]['hold_expires_at'] ?? '') !== '' && strtotime((string) $nCard[0]['hold_expires_at'] . ' UTC') > time(), 'the moved hold must keep a future payment window');

/* -------------------------------------------------------------------------------------------------
 * O. A live offer behind a lapsed reservation with a stale hosted checkout reopens twice; the plan
 * chooser returns each time and the prior checkout can never collect.
 * ------------------------------------------------------------------------------------------------- */
$oBooking = $booking('o', 74, '10:05:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($oBooking['confirmation'], $teacherId, 'delivered', 'Synthetic lapsed-window delivery');
$oPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $oBooking['request']));
dzn_pia_assert($oPrep !== null && (string) $oPrep->state === 'prepared', 'O preparation');
wp_set_current_user((int) $oBooking['principal']);
$oAction = $continuePrepared((string) $oPrep->uid, (int) $oBooking['principal']);
dzn_pia_assert(in_array($oAction['state'], array('checkout_pending', 'payment_received'), true), 'O Student action must issue the offer');
$oPrep = $repository->preparationByBooking((int) $oBooking['request']);
$oCaseId = (int) $oPrep->continuation_case_id;
dzn_pia_assert($oCaseId > 0 && (int) $oPrep->offer_id > 0, 'O must own its case and issued offer');
$oOldOffer = $repository->offer((int) $oPrep->offer_id);
dzn_pia_assert($oOldOffer !== null && (string) $oOldOffer->state === 'issued', 'the first offer must be issued');
$oOldObligations = $repository->obligationsForOffer((int) $oOldOffer->id);
dzn_pia_assert(count($oOldObligations) === 1, 'a full plan must have one obligation');
$oReservation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_continuation_reservations WHERE continuation_case_id=%d", $oCaseId));
dzn_pia_assert($oReservation !== null && (string) $oReservation->state === 'active', 'the initial hold must be active');
// A raw hosted checkout session a provider never reported back on.
dzn_pia_assert($wpdb->insert($p . 'checkout_sessions', array(
    'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(), 'student_id' => (int) $oPrep->student_id,
    'offer_id' => (int) $oOldOffer->id, 'obligation_id' => (int) $oOldObligations[0]->id,
    'amount_minor' => (int) $oOldObligations[0]->amount_minor, 'currency' => (string) $oOldObligations[0]->currency,
    'state' => 'open', 'active_slot' => 1, 'request_key_digest' => hash('sha256', 'post-intro-o-checkout-' . wp_generate_uuid4()),
    'provider_key' => 'stripe', 'provider_mode' => 'test', 'provider_reference_digest' => null,
    'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => $actor,
    'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'closed_at' => null, 'close_reason' => null,
)) === 1, 'a stale open hosted checkout fixture is required');
$oSessionUid = (string) $wpdb->get_var($wpdb->prepare("SELECT uid FROM {$p}checkout_sessions WHERE offer_id=%d ORDER BY id DESC LIMIT 1", (int) $oOldOffer->id));
// Lapse the hold behind the live offer (the expired-hold shape of #1082).
dzn_pia_assert($wpdb->update($p . 'canonical_continuation_reservations', array('expires_at' => gmdate('Y-m-d H:i:s', time() - 60), 'state' => 'expired'), array('id' => (int) $oReservation->id)) === 1, 'reservation lapse fixture');
// Resume #1 reopens the window, retires the stale plan and closes its hosted checkout.
wp_set_current_user($actor);
$oResume = new \Delnavazan\Platform\Core\Application\PostIntroEnrolmentResumeService();
$oResume1 = $oResume->resume((int) $oBooking['request'], $actor, 'Synthetic reopen one');
dzn_pia_assert(($oResume1['action_taken'] ?? '') === 'reopen_payment_window', 'a lapsed hold with a live offer must reopen the payment window, got ' . ($oResume1['action_taken'] ?? 'none'));
$oExpiredAttempt = array_values(array_filter($repository->recoveryAttemptsForRequest((int) $oBooking['request']), static fn (object $row): bool => (string) $row->reason_code === 'continuation_reservation_expired' && (string) $row->recovery_action === 'reopen_payment_window'));
dzn_pia_assert(count($oExpiredAttempt) >= 1, 'the resume must record the expired-reservation reason');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='post_intro.reopened'", (int) $oBooking['request'])) === 1, 'the reopen must leave one audit event');
$oOldOffer = $repository->offer((int) $oOldOffer->id);
dzn_pia_assert((string) $oOldOffer->state === 'expired', 'the stale plan must be expired, never edited');
$oSession = $wpdb->get_row($wpdb->prepare("SELECT state,closed_at FROM {$p}checkout_sessions WHERE uid=%s", $oSessionUid));
dzn_pia_assert($oSession !== null && !in_array((string) $oSession->state, array('open', 'creating'), true), 'the stale hosted checkout must be closed');
$oPrep = $repository->preparationByBooking((int) $oBooking['request']);
dzn_pia_assert((string) $oPrep->state === 'prepared' && (int) $oPrep->offer_id === 0, 'the reopen must return the preparation to the plan chooser');
// The Student re-chooses the other plan and gets a fresh snapshot.
wp_set_current_user((int) $oBooking['principal']);
$oCard = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $oBooking['student']);
$oPlanKinds = array_map(static fn (array $option): string => (string) ($option['plan_kind'] ?? ''), (array) ($oCard[0]['plan_options'] ?? array()));
dzn_pia_assert(in_array('full', $oPlanKinds, true) && in_array('two_instalments', $oPlanKinds, true), 'the reopened window must offer both plans');
$oRechoose = $continuePrepared((string) $oPrep->uid, (int) $oBooking['principal'], 'two_instalments');
dzn_pia_assert(in_array($oRechoose['state'], array('checkout_pending', 'payment_received'), true), 'the re-chosen plan must issue its offer');
$oPrep = $repository->preparationByBooking((int) $oBooking['request']);
$oNewOffer = $repository->offer((int) $oPrep->offer_id);
dzn_pia_assert($oNewOffer !== null && (int) $oNewOffer->id !== (int) $oOldOffer->id && (string) $oNewOffer->plan_kind === 'two_instalments' && (string) $oNewOffer->state === 'issued', 'the re-choice must issue a fresh two-instalment snapshot');
$oNewObligations = $repository->obligationsForOffer((int) $oNewOffer->id);
dzn_pia_assert(count($oNewObligations) === 2, 'a two-instalment offer must have two obligations');
// Lapse again, keeping the new offer issued and adding another open hosted checkout.
dzn_pia_assert($wpdb->update($p . 'canonical_continuation_reservations', array('expires_at' => gmdate('Y-m-d H:i:s', time() - 60), 'state' => 'expired'), array('continuation_case_id' => $oCaseId)) === 1, 'second lapse fixture');
dzn_pia_assert($wpdb->insert($p . 'checkout_sessions', array(
    'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(), 'student_id' => (int) $oPrep->student_id,
    'offer_id' => (int) $oNewOffer->id, 'obligation_id' => (int) $oNewObligations[0]->id,
    'amount_minor' => (int) $oNewObligations[0]->amount_minor, 'currency' => (string) $oNewObligations[0]->currency,
    'state' => 'open', 'active_slot' => 1, 'request_key_digest' => hash('sha256', 'post-intro-o-checkout-2-' . wp_generate_uuid4()),
    'provider_key' => 'stripe', 'provider_mode' => 'test', 'provider_reference_digest' => null,
    'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => $actor,
    'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'closed_at' => null, 'close_reason' => null,
)) === 1, 'second stale hosted checkout fixture is required');
// Resume #2 reopens again; the case keeps exactly two expired snapshots and zero money.
wp_set_current_user($actor);
$oResume2 = $oResume->resume((int) $oBooking['request'], $actor, 'Synthetic reopen two');
dzn_pia_assert(($oResume2['action_taken'] ?? '') === 'reopen_payment_window', 'the second lapse must reopen the window again');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='post_intro.reopened'", (int) $oBooking['request'])) === 2, 'each reopen must leave its own audit event');
$oPrep = $repository->preparationByBooking((int) $oBooking['request']);
dzn_pia_assert((string) $oPrep->state === 'prepared' && (int) $oPrep->offer_id === 0, 'the second reopen must restore the plan chooser again');
$oOffers = (new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialAuthorityRepository())->offersForContinuation($oCaseId);
$oExpiredOffers = array_values(array_filter($oOffers, static fn (object $row): bool => (string) $row->state === 'expired'));
dzn_pia_assert(count($oOffers) === 2 && count($oExpiredOffers) === 2, 'the case must keep exactly two expired snapshots');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements s INNER JOIN {$p}commercial_offer_obligations o ON o.id=s.obligation_id INNER JOIN {$p}commercial_offers f ON f.id=o.offer_id WHERE f.continuation_case_id=%d", $oCaseId)) === 0, 'no money may exist on the case');
// The prior hosted checkout can never collect against its retired snapshot.
$oStaleIngest = null;
try {
    $oStaleIngest = $payments->ingest(array(
        'provider_key' => 'synthetic_provider', 'provider_mode' => 'live',
        'provider_reference' => 'post-intro-o-stale-' . $suffix, 'evidence_kind' => 'success',
        'amount_minor' => (string) $oOldObligations[0]->amount_minor, 'currency' => (string) $oOldObligations[0]->currency,
        'obligation_reference' => (string) $oOldOffer->uid . ':1', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'),
        'evidence_channel' => 'provider_evidence', 'evidence_reference' => 'post-intro-o-stale-evidence-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
    ), dzn_pia_key('o-stale-payment'));
} catch (Throwable $oStaleError) {
    $oStaleIngest = array('processing_state' => 'rejected', 'reason_code' => trim($oStaleError->getMessage()));
}
dzn_pia_assert(($oStaleIngest['processing_state'] ?? '') === 'rejected', 'the retired snapshot must refuse a late provider payment');
dzn_pia_assert(in_array((string) ($oStaleIngest['reason_code'] ?? ''), array('invalid_or_expired_offer', 'late_payment_after_offer_window'), true), 'the refusal must name the retired offer, got ' . (string) ($oStaleIngest['reason_code'] ?? 'none'));
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements s INNER JOIN {$p}commercial_offer_obligations o ON o.id=s.obligation_id INNER JOIN {$p}commercial_offers f ON f.id=o.offer_id WHERE f.continuation_case_id=%d", $oCaseId)) === 0, 'the refused payment must never settle');
wp_set_current_user((int) $oBooking['principal']);
$oCardAfter = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $oBooking['student']);
dzn_pia_assert(!empty($oCardAfter[0]['plan_options']), 'the plan chooser must remain usable after both reopens');

/* -------------------------------------------------------------------------------------------------
 * P. Failure injections and concurrency: a lost invitation is repaired exactly once, a stale offer
 * behind a live hold is never reopened, sequential administrator resumes converge without
 * duplicates, and a payment arriving mid-recovery wins over the lapsed hold.
 * ------------------------------------------------------------------------------------------------- */
$pBooking = $booking('p', 98, '11:25:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($pBooking['confirmation'], $teacherId, 'delivered', 'Synthetic injection delivery');
$pPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $pBooking['request']));
dzn_pia_assert($pPrep !== null && (string) $pPrep->state === 'prepared', 'P preparation');
$pResume = new \Delnavazan\Platform\Core\Application\PostIntroEnrolmentResumeService();
// A lost invitation queue record is repaired exactly once.
dzn_pia_assert($wpdb->delete($p . 'booking_request_student_notifications', array('delivery_id' => (int) $pBooking['delivery'], 'notification_kind' => 'post_intro_invitation')) === 1, 'invitation-loss fixture');
wp_set_current_user($actor);
$pRepair = $pResume->resume((int) $pBooking['request'], $actor, 'Synthetic repair one');
dzn_pia_assert(($pRepair['action_taken'] ?? '') === 'repair_invitation', 'a lost invitation must be repaired, got ' . ($pRepair['action_taken'] ?? 'none'));
$pRepairAttempts = array_values(array_filter($repository->recoveryAttemptsForRequest((int) $pBooking['request']), static fn (object $row): bool => (string) $row->step === 'invitation' && (string) $row->reason_code === 'post_intro_invitation_queue_missing' && (string) $row->recovery_action === 'repair_invitation'));
dzn_pia_assert(count($pRepairAttempts) >= 1, 'the repair must record the invitation step');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_student_notifications WHERE delivery_id=%d AND notification_kind='post_intro_invitation'", (int) $pBooking['delivery'])) === 1, 'the repair must recreate exactly one invitation row');
$pRepeat = $pResume->resume((int) $pBooking['request'], $actor, 'Synthetic repair two');
dzn_pia_assert(($pRepeat['action_taken'] ?? '') === 'none', 'a second resume must find nothing to repair');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_student_notifications WHERE delivery_id=%d AND notification_kind='post_intro_invitation'", (int) $pBooking['delivery'])) === 1, 'the second resume must not duplicate the invitation');
// A stale offer snapshot behind a live hold is history: resume must not reopen the window.
wp_set_current_user((int) $pBooking['principal']);
$pAction = $continuePrepared((string) $pPrep->uid, (int) $pBooking['principal']);
dzn_pia_assert(in_array($pAction['state'], array('checkout_pending', 'payment_received'), true), 'P Student action must issue the offer');
$pPrep = $repository->preparationByBooking((int) $pBooking['request']);
$pCaseId = (int) $pPrep->continuation_case_id;
$pStaleOfferId = (int) $pPrep->offer_id;
dzn_pia_assert($pCaseId > 0 && $pStaleOfferId > 0, 'P must own its case and offer');
dzn_pia_assert($wpdb->update($p . 'commercial_offers', array('state' => 'expired'), array('id' => $pStaleOfferId)) === 1, 'stale offer fixture');
dzn_pia_assert($wpdb->delete($p . 'commercial_commands', array('offer_id' => $pStaleOfferId, 'operation' => 'issue_offer')) !== false, 'stale offer command fixture');
dzn_pia_assert($wpdb->update($p . 'post_intro_preparations', array('offer_id' => 0, 'offer_uid' => '', 'state' => 'prepared'), array('id' => (int) $pPrep->id)) === 1, 'lost offer checkpoint fixture');
wp_set_current_user($actor);
$pStaleResume = $pResume->resume((int) $pBooking['request'], $actor, 'Synthetic stale-offer resume');
dzn_pia_assert(($pStaleResume['action_taken'] ?? '') === 'none', 'a stale snapshot behind a live hold must not reopen the window, got ' . ($pStaleResume['action_taken'] ?? 'none'));
wp_set_current_user((int) $pBooking['principal']);
$pCard = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $pBooking['student']);
dzn_pia_assert(!empty($pCard[0]['plan_options']), 'the plan chooser must be restored while the hold stays live');
$pFresh = $continuePrepared((string) $pPrep->uid, (int) $pBooking['principal']);
dzn_pia_assert(in_array($pFresh['state'], array('checkout_pending', 'payment_received'), true), 'the Student must be able to re-issue the plan');
$pPrep = $repository->preparationByBooking((int) $pBooking['request']);
$pFreshOffer = $repository->offer((int) $pPrep->offer_id);
dzn_pia_assert($pFreshOffer !== null && (string) $pFreshOffer->state === 'issued' && (int) $pFreshOffer->id !== $pStaleOfferId, 'the re-issue must create a fresh live snapshot');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_offers WHERE continuation_case_id=%d AND state='issued'", $pCaseId)) === 1, 'exactly one live offer may exist for the case');
// Two sequential administrator resumes converge without duplicating records.
wp_set_current_user($actor);
$pConcurrent1 = $pResume->resume((int) $pBooking['request'], $actor, 'Synthetic concurrent resume #1');
$pConcurrent2 = $pResume->resume((int) $pBooking['request'], $actor, 'Synthetic concurrent resume #2');
dzn_pia_assert(in_array($pConcurrent1['action_taken'], array('none', 'concurrent_resume'), true) && in_array($pConcurrent2['action_taken'], array('none', 'concurrent_resume'), true), 'sequential administrator resumes must converge');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}post_intro_preparations WHERE booking_request_id=%d", (int) $pBooking['request'])) === 1, 'converged resumes must not duplicate the preparation');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_continuation_reservations WHERE continuation_case_id=%d", $pCaseId)) === 1, 'converged resumes must not duplicate the reservation');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_student_notifications WHERE delivery_id=%d AND notification_kind='post_intro_invitation'", (int) $pBooking['delivery'])) === 1, 'converged resumes must not duplicate the invitation');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_offers WHERE continuation_case_id=%d AND state='issued'", $pCaseId)) === 1, 'converged resumes must not duplicate the live offer');
// A payment arriving mid-recovery wins over the lapsed hold: the settlements guard resumes
// activation instead of reopening the window.
$pObligations = $repository->obligationsForOffer((int) $pFreshOffer->id);
dzn_pia_assert(count($pObligations) === 1, 'the fresh full offer must have one obligation');
dzn_pia_assert($wpdb->update($p . 'canonical_continuation_reservations', array('expires_at' => gmdate('Y-m-d H:i:s', time() - 60), 'state' => 'expired'), array('continuation_case_id' => $pCaseId)) === 1, 'late payment window fixture');
$pPaymentAt = gmdate('Y-m-d H:i:s');
$pSettled = $payments->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live',
    'provider_reference' => 'post-intro-p-success-' . $suffix, 'evidence_kind' => 'success',
    'amount_minor' => (string) $pObligations[0]->amount_minor, 'currency' => (string) $pObligations[0]->currency,
    'obligation_reference' => (string) $pFreshOffer->uid . ':1', 'provider_occurred_at' => $pPaymentAt,
    'evidence_channel' => 'provider_evidence', 'evidence_reference' => 'post-intro-p-success-evidence-' . $suffix, 'evidence_at' => $pPaymentAt,
), dzn_pia_key('p-success'));
dzn_pia_assert(($pSettled['processing_state'] ?? '') === 'accepted', 'the verified payment must settle');
$pPurchaseId = (int) $pSettled['purchase_id'];
$pResumePaid = $pResume->resume((int) $pBooking['request'], $actor, 'Synthetic resume after payment');
dzn_pia_assert(($pResumePaid['action_taken'] ?? '') === 'reopen_payment_window', 'a lapsed hold under a verified settlement must reopen first, got ' . ($pResumePaid['action_taken'] ?? 'none'));
$pResumePaid2 = $pResume->resume((int) $pBooking['request'], $actor, 'Synthetic resume after payment window reopened');
dzn_pia_assert(($pResumePaid2['action_taken'] ?? '') === 'resume_activation', 'a verified settlement must win over the lapsed hold, got ' . ($pResumePaid2['action_taken'] ?? 'none'));
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements s INNER JOIN {$p}commercial_offer_obligations o ON o.id=s.obligation_id INNER JOIN {$p}commercial_offers f ON f.id=o.offer_id WHERE f.continuation_case_id=%d", $pCaseId)) === 1, 'exactly one settlement for the case');
$pReopenAttempts = array_values(array_filter($repository->recoveryAttemptsForRequest((int) $pBooking['request']), static fn (object $row): bool => (string) $row->step === 'reservation' && (string) $row->recovery_action === 'reopen_payment_window'));
dzn_pia_assert(count($pReopenAttempts) >= 1, 'the resume must record the reopened payment window');
$pActivationAttempts = array_values(array_filter($repository->recoveryAttemptsForRequest((int) $pBooking['request']), static fn (object $row): bool => (string) $row->step === 'activation' && (string) $row->recovery_action === 'resume_activation'));
dzn_pia_assert(count($pActivationAttempts) >= 1, 'the resume must record the activation step');
\Delnavazan\Platform\Integrations\PostIntroActivationWorker::run();
$pPrep = $repository->preparationByBooking((int) $pBooking['request']);
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}post_intro_activation_jobs WHERE preparation_id=%d", (int) $pPrep->id)) === 1, 'exactly one activation job for the preparation');
dzn_pia_assert((int) $pPrep->enrolment_id > 0, 'P enrolment must exist');
$pTermId = (int) $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$p}commercial_term_funding_plans WHERE purchase_id=%d LIMIT 1", $pPurchaseId));
dzn_pia_assert($pTermId > 0, 'the payment must fund one Term');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $pTermId)) === 12, 'activation must materialise twelve standard Lessons');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT id) FROM {$p}lessons WHERE term_id=%d AND lesson_type='standard'", $pTermId)) === 12, 'activation must not duplicate Lessons');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", (int) $pPrep->enrolment_id)) === 1, 'activation must not duplicate the Term');

/* -------------------------------------------------------------------------------------------------
 * Q. Step-distinct diagnosis: an occupied future slot fails at the reservation step, a missing
 * historical occurrence fails at the preparation step, and the recovery history separates them.
 * ------------------------------------------------------------------------------------------------- */
$qBooking = $booking('q', 122, '13:40:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($qBooking['confirmation'], $teacherId, 'delivered', 'Synthetic conflict-step delivery');
$qPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $qBooking['request']));
dzn_pia_assert($qPrep !== null && (string) $qPrep->state === 'prepared', 'Q preparation must be clean before the occupant exists');
$qSlot = $repository->slotAuthorityForIntro((int) $qPrep->intro_lesson_id);
dzn_pia_assert($qSlot !== null, 'Q slot authority required');
$qSlotStart = (string) $qSlot->starts_at_utc;
// An occupant: a future CONFIRMED booking for the same Teacher at the slot's next weekly
// occurrence is committed Teacher capacity, so the hold attempt must fail against it.
$qOccupant = $booking('q-occupant', 122, '13:40:00');
$qOccupantConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $qOccupant['confirmation']));
dzn_pia_assert($qOccupantConfirmation !== null, 'occupant confirmation required');
dzn_pia_assert($wpdb->update($p . 'booking_request_requested_times', array(
    'local_date' => gmdate('Y-m-d', strtotime($qSlotStart . ' UTC')),
    'local_start_time' => gmdate('H:i:s', strtotime($qSlotStart . ' UTC')),
    'timezone' => 'UTC',
    'starts_at_utc' => $qSlotStart,
    'instructional_ends_at_utc' => gmdate('Y-m-d H:i:s', strtotime($qSlotStart . ' UTC +30 minutes')),
    'occupied_ends_at_utc' => gmdate('Y-m-d H:i:s', strtotime($qSlotStart . ' UTC +45 minutes')),
), array('id' => (int) $qOccupantConfirmation->requested_time_id)) === 1, 'occupant requested time must land on the weekly slot');
dzn_pia_assert($wpdb->update($p . 'booking_request_confirmations', array(
    'starts_at_utc' => $qSlotStart,
    'ends_at_utc' => gmdate('Y-m-d H:i:s', strtotime($qSlotStart . ' UTC +30 minutes')),
    'local_wall_date' => gmdate('Y-m-d', strtotime($qSlotStart . ' UTC')),
    'local_wall_time' => gmdate('H:i:s', strtotime($qSlotStart . ' UTC')),
), array('id' => (int) $qOccupantConfirmation->id)) === 1, 'occupant confirmation must land on the weekly slot');
// The Student continues: the hold attempt at the future slot fails against the occupant and the
// continuation holds `conflicted` (no capacity) while the offer still issues.
wp_set_current_user((int) $qBooking['principal']);
$qAction = $continuePrepared((string) $qPrep->uid, (int) $qBooking['principal']);
dzn_pia_assert(in_array($qAction['state'], array('checkout_pending', 'payment_received'), true), 'the conflicted continuation must still issue its offer');
$qPrep = $repository->preparationByBooking((int) $qBooking['request']);
$qCaseId = (int) $qPrep->continuation_case_id;
$qReservation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_continuation_reservations WHERE continuation_case_id=%d", $qCaseId));
dzn_pia_assert($qReservation !== null && (string) $qReservation->state === 'conflicted' && str_contains((string) $qReservation->conflict_detail, 'confirmed intro booking'), 'the occupied future slot must hold the reservation conflicted, got ' . (string) ($qReservation->conflict_detail ?? 'none'));
// Resume resolves the slot, finds the occupant still there, and records the step-distinct refusal.
wp_set_current_user($actor);
$qResume = new \Delnavazan\Platform\Core\Application\PostIntroEnrolmentResumeService();
$qResumeCaught = null;
try {
    $qResume->resume((int) $qBooking['request'], $actor, 'Synthetic slot resolve');
} catch (Throwable $qResumeError) {
    $qResumeCaught = $qResumeError;
}
dzn_pia_assert($qResumeCaught !== null && $qResumeCaught->getMessage() === 'teacher_slot_conflict', 'resolving a still-occupied slot must fail closed with teacher_slot_conflict');
$qReservationAttempts = array_values(array_filter($repository->recoveryAttemptsForRequest((int) $qBooking['request']), static fn (object $row): bool => (string) $row->step === 'reservation' && (string) $row->reason_code === 'teacher_slot_conflict' && (string) $row->recovery_action === 'move_first_class' && (string) $row->result === 'blocked'));
dzn_pia_assert(count($qReservationAttempts) >= 1, 'the future-slot failure must be recorded at the reservation step with the move_first_class recovery action');
// A failed historical lesson write: the confirmation is edited after the outcome froze, and the
// derived records are removed so the re-run must reconstruct the occurrence from history.
$q2Booking = $booking('q2', 122, '14:50:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($q2Booking['confirmation'], $teacherId, 'delivered', 'Synthetic tampered-history delivery');
$q2Prep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $q2Booking['request']));
dzn_pia_assert($q2Prep !== null && (string) $q2Prep->state === 'prepared', 'Q2 must prepare before the tamper');
$q2Outcome = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", (int) $q2Booking['request']));
$q2Confirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $q2Booking['confirmation']));
dzn_pia_assert($q2Outcome !== null && $q2Confirmation !== null, 'Q2 outcome and confirmation required');
$q2OriginalEnds = (string) $q2Outcome->occurred_at;
$q2OriginalStarts = gmdate('Y-m-d H:i:s', strtotime($q2OriginalEnds . ' UTC -30 minutes'));
// A later confirmation edit moves the wall facts two hours, the request #56 seam.
dzn_pia_assert($wpdb->update($p . 'booking_request_confirmations', array(
    'starts_at_utc' => gmdate('Y-m-d H:i:s', strtotime($q2Confirmation->starts_at_utc . ' UTC +2 hours')),
    'ends_at_utc' => gmdate('Y-m-d H:i:s', strtotime($q2Confirmation->ends_at_utc . ' UTC +2 hours')),
    'version' => (int) $q2Confirmation->version + 1,
), array('id' => (int) $q2Confirmation->id)) === 1, 'confirmation edit fixture');
// Remove the derived records so advance() must re-bind the occurrence from history.
$q2LessonId = (int) $q2Prep->intro_lesson_id;
foreach (array(
    $wpdb->prepare("DELETE FROM {$p}post_intro_preparations WHERE booking_request_id=%d", (int) $q2Booking['request']),
    $wpdb->prepare("DELETE FROM {$p}canonical_continuation_slot_authorities WHERE intro_lesson_id=%d", $q2LessonId),
    $wpdb->prepare("DELETE FROM {$p}lesson_schedule_versions WHERE lesson_id=%d", $q2LessonId),
    $wpdb->prepare("DELETE FROM {$p}lessons WHERE id=%d", $q2LessonId),
) as $q2DeleteSql) {
    dzn_pia_assert($wpdb->query($q2DeleteSql) !== false, 'Q2 derived-record deletion failed: ' . $wpdb->last_error);
}
dzn_pia_assert($wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}booking_request_intro_outcomes WHERE id=%d", (int) $q2Outcome->id)) !== null, 'the outcome must survive as the occurrence anchor');
$q2Prepare = null;
try {
    $q2Prepare = $preparations->prepare((int) $q2Outcome->id);
} catch (Throwable $q2PrepareError) {
    $q2Prepare = array('state' => 'exception', 'code' => trim($q2PrepareError->getMessage()));
}
dzn_pia_assert(($q2Prepare['state'] ?? '') === 'exception' || isset($q2Prepare['code']), 'the re-run must refuse the unprovable occurrence');
$q2Prep = $repository->preparationByBooking((int) $q2Booking['request']);
dzn_pia_assert($q2Prep !== null && (string) $q2Prep->state === 'exception' && (string) $q2Prep->exception_code === 'historical_occurrence_evidence_missing', 'the re-run must name the missing historical evidence');
$q2ResumeCaught = null;
try {
    wp_set_current_user($actor);
    $qResume->resume((int) $q2Booking['request'], $actor, 'Synthetic historical resume');
} catch (Throwable $q2ResumeError) {
    $q2ResumeCaught = $q2ResumeError;
}
dzn_pia_assert($q2ResumeCaught !== null && $q2ResumeCaught->getMessage() === 'historical_occurrence_evidence_missing', 'the resume must refuse with the missing historical evidence');
$q2PreparationAttempts = array_values(array_filter($repository->recoveryAttemptsForRequest((int) $q2Booking['request']), static fn (object $row): bool => (string) $row->step === 'preparation' && (string) $row->reason_code === 'historical_occurrence_evidence_missing' && (string) $row->recovery_action === 'attest_intro_occurrence' && (string) $row->result === 'blocked'));
dzn_pia_assert(count($q2PreparationAttempts) >= 1, 'the historical failure must be recorded at the preparation step with the attest recovery action');
// The controlled correction attests the original occurrence and the continuation prepares from it.
wp_set_current_user($actor);
$q2Attested = (new \Delnavazan\Platform\Core\Application\AcademyIntroCommandService())->attestIntroOccurrence(
    (int) $q2Booking['request'],
    'UTC',
    gmdate('Y-m-d', strtotime($q2OriginalStarts . ' UTC')),
    gmdate('H:i:s', strtotime($q2OriginalStarts . ' UTC')),
    'Synthetic attestation of the original occurrence'
);
dzn_pia_assert(($q2Attested['starts_at_utc'] ?? '') === $q2OriginalStarts, 'the attestation must freeze the original start');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_occurrence_attestations WHERE booking_request_id=%d", (int) $q2Booking['request'])) === 1, 'exactly one attestation row');
$q2Prep = $repository->preparationByBooking((int) $q2Booking['request']);
dzn_pia_assert($q2Prep !== null && (string) $q2Prep->state === 'prepared', 'the attested occurrence must prepare the continuation');
$q2ReboundSchedule = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lesson_schedule_versions WHERE lesson_id=%d AND superseded_at IS NULL", (int) $q2Prep->intro_lesson_id));
dzn_pia_assert($q2ReboundSchedule !== null && (string) $q2ReboundSchedule->starts_at_utc === $q2OriginalStarts && (string) $q2ReboundSchedule->ends_at_utc === $q2OriginalEnds, 'the rebound occurrence must be the attested original, never the edited confirmation');
// The two failure modes record DIFFERENT steps.
$qSteps = array_values(array_unique(array_map(static fn (object $row): string => (string) $row->step, $repository->recoveryAttemptsForRequest((int) $qBooking['request']))));
$q2Steps = array_values(array_unique(array_map(static fn (object $row): string => (string) $row->step, $repository->recoveryAttemptsForRequest((int) $q2Booking['request']))));
dzn_pia_assert(in_array('reservation', $qSteps, true) && !in_array('preparation', $qSteps, true), 'the slot failure must be diagnosed at the reservation step');
dzn_pia_assert(in_array('preparation', $q2Steps, true) && !in_array('reservation', $q2Steps, true), 'the historical failure must be diagnosed at the preparation step');

/* -------------------------------------------------------------------------------------------------
 * R. Zero-pending Teacher visibility: a recorded outcome leaves no pending item, the recorded
 * history still renders, and the Student reads the same past occurrence.
 * ------------------------------------------------------------------------------------------------- */
$rBooking = $booking('r', 146, '15:30:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($rBooking['confirmation'], $teacherId, 'delivered', 'Synthetic recorded-history delivery');
$rPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $rBooking['request']));
dzn_pia_assert($rPrep !== null && (string) $rPrep->state === 'prepared', 'R preparation');
$rModel = dzn_theme_platform_teacher_model('classes');
$rPending = array_values(array_filter((array) ($rModel['post_intro_outcomes'] ?? array()), static fn (array $row): bool => (string) ($row['confirmation_uid'] ?? '') === (string) $rBooking['confirmation']));
dzn_pia_assert(count($rPending) === 0, 'a recorded outcome must leave zero pending outcome items for its confirmation');
$rRecorded = array_values(array_filter((array) ($rModel['post_intro_recorded_outcomes'] ?? array()), static fn (array $row): bool => (string) ($row['student'] ?? '') === 'Synthetic Post Intro r'));
dzn_pia_assert(count($rRecorded) === 1 && trim((string) ($rRecorded[0]['course'] ?? '')) !== '' && trim((string) ($rRecorded[0]['outcome'] ?? '')) !== '', 'the delivered result must stay visible with zero pending outcomes');
// The template renders the recorded history without any pending items.
$rRendered = (static function (array $items, array $recorded): string {
    ob_start();
    $args = array('items' => $items, 'recorded' => $recorded);
    require dirname(__DIR__, 2) . '/theme/template-parts/teacher-portal/post-intro-outcomes.php';
    return (string) ob_get_clean();
})(array(), (array) ($rModel['post_intro_recorded_outcomes'] ?? array()));
dzn_pia_assert(str_contains($rRendered, 'dzn-tp-post-intro'), 'the post-intro section must render with zero pending items');
dzn_pia_assert(str_contains($rRendered, 'dzn-tp-outcome-history'), 'the recorded history block must render');
// The Student reads the same past occurrence with a live payment window.
wp_set_current_user((int) $rBooking['principal']);
$rCard = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $rBooking['student']);
dzn_pia_assert(count($rCard) === 1 && ($rCard[0]['state'] ?? '') === 'ready' && ($rCard[0]['actionable'] ?? false) === true, 'the Student must read one ready continuation card');
dzn_pia_assert(strtotime((string) ($rCard[0]['intro_starts_at_utc'] ?? '') . ' UTC') < time(), 'the introductory occurrence must be past for the Student');
dzn_pia_assert(($rCard[0]['hold_expires_at'] ?? '') !== '' && strtotime((string) $rCard[0]['hold_expires_at'] . ' UTC') > time(), 'the payment window must still be future');
$rStudentModel = dzn_theme_platform_student_model('home');
dzn_pia_assert((string) ($rStudentModel['post_intro'][0]['intro_starts_at_utc'] ?? '') === (string) $rCard[0]['intro_starts_at_utc'], 'the Student theme model must expose the same past occurrence');

/* -------------------------------------------------------------------------------------------------
 * S. Post-intro notification administration transactional concurrency (ORP-NOT-003).
 * Real two-connection MariaDB races for resend/reminder same-key, distinct-key, cross-booking
 * conflict and concurrent Student-decision eligibility visibility.
 * ------------------------------------------------------------------------------------------------- */
wp_set_current_user($actor);
dzn_pia_assert(user_can($actor, 'dzn_manage_post_intro_automation'), 'the notification race administrator must hold the post-intro automation capability');
dzn_pia_assert(function_exists('proc_open'), 'The notification administration race proof requires proc_open');
$raceKey = static fn(string $label): string => 'race-' . $suffix . '-' . $label;
$notificationAdminRace = static function (array $specs) use ($actor): array {
    $dir = rtrim(sys_get_temp_dir(), '/') . '/dzn-notif-admin-race-' . bin2hex(random_bytes(6));
    if (!mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('notification race directory unavailable');
    $barrier = $dir . '/start';
    $baseEnv = getenv();
    if (!is_array($baseEnv)) $baseEnv = array();
    $children = array();
    foreach ($specs as $index => $spec) {
        $env = array_merge($baseEnv, array(
            'DZN_NOTIF_ADMIN_RACE' => 'authority',
            'DZN_WP_ROOT' => ABSPATH,
            'DZN_RACE_ACTOR' => (string) $actor,
            'DZN_RACE_ACTION' => (string) $spec['action'],
            'DZN_RACE_REQUEST' => (string) $spec['request'],
            'DZN_RACE_KEY' => (string) $spec['key'],
            'DZN_RACE_START' => $barrier,
        ));
        $process = proc_open(array(PHP_BINARY, __DIR__ . '/post-intro-notification-admin-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
        if (!is_resource($process)) throw new RuntimeException('notification race child failed to start');
        $children[$index] = array($process, $pipes);
    }
    file_put_contents($barrier, 'go');
    $results = array();
    foreach ($children as $index => $child) {
        list($process, $pipes) = $child;
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $decoded = json_decode($stdout, true);
        if (!is_array($decoded)) $decoded = array('error' => 'invalid_child_output');
        $decoded['_exit'] = $exit;
        $decoded['_stderr'] = $stderr;
        $results[$index] = $decoded;
    }
    return $results;
};
$raceRows = static function (int $requestId, string $kind) use ($wpdb, $p): array {
    return $wpdb->get_results($wpdb->prepare(
        "SELECT n.* FROM {$p}booking_request_student_notifications n
         INNER JOIN {$p}booking_request_teacher_deliveries d ON d.id=n.delivery_id
         WHERE d.booking_request_id=%d AND n.notification_kind=%s",
        $requestId, $kind
    )) ?: array();
};
$raceAuditCount = static function (array $requestIds, string $eventType) use ($wpdb, $p): int {
    if ($requestIds === array()) return 0;
    $sql = "SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND event_type=%s AND aggregate_id IN (";
    $args = array($eventType);
    $parts = array();
    foreach ($requestIds as $id) { $parts[] = '%d'; $args[] = (int) $id; }
    $sql .= implode(',', $parts) . ')';
    return (int) $wpdb->get_var($wpdb->prepare($sql, ...$args));
};
$raceClearAudit = static function (array $requestIds, array $events) use ($wpdb, $p): void {
    foreach ($requestIds as $id) {
        foreach ($events as $event) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type=%s", (int) $id, $event));
        }
    }
};
$raceDeleteNotifications = static function (int $requestId, string $kind) use ($wpdb, $p): void {
    $wpdb->query($wpdb->prepare(
        "DELETE n FROM {$p}booking_request_student_notifications n
         INNER JOIN {$p}booking_request_teacher_deliveries d ON d.id=n.delivery_id
         WHERE d.booking_request_id=%d AND n.notification_kind=%s",
        $requestId, $kind
    ));
};
$raceEnsureInvitation = static function (int $requestId) use ($repository): void {
    $confirmation = $repository->confirmationByBooking($requestId);
    dzn_pia_assert($confirmation !== null, 'notification race confirmation required');
    $repository->insertNotificationIfMissing((int) $confirmation->delivery_id, (int) $confirmation->id, 'post_intro_invitation', gmdate('Y-m-d H:i:s'));
};
$raceResetInvitation = static function (int $requestId) use ($wpdb, $p): void {
    $wpdb->query($wpdb->prepare(
        "UPDATE {$p}booking_request_student_notifications n
         INNER JOIN {$p}booking_request_teacher_deliveries d ON d.id=n.delivery_id
         SET n.state='failed',n.attempt_count=1,n.next_attempt_at=NULL,n.lease_token_digest=NULL,
             n.lease_expires_at=NULL,n.last_error_code='pre_send_retryable_race_fixture',n.handed_off_at=NULL,
             n.updated_at='2026-01-01 00:00:00'
         WHERE d.booking_request_id=%d AND n.notification_kind='post_intro_invitation'",
        $requestId
    ));
};
$raceResetReminderFailed = static function (int $requestId) use ($wpdb, $p): void {
    $wpdb->query($wpdb->prepare(
        "UPDATE {$p}booking_request_student_notifications n
         INNER JOIN {$p}booking_request_teacher_deliveries d ON d.id=n.delivery_id
         SET n.state='failed',n.attempt_count=1,n.next_attempt_at=NULL,n.lease_token_digest=NULL,
             n.lease_expires_at=NULL,n.last_error_code='pre_send_retryable_race_fixture',n.handed_off_at=NULL,
             n.updated_at='2026-01-01 00:00:00'
         WHERE d.booking_request_id=%d AND n.notification_kind='post_intro_reminder'",
        $requestId
    ));
};
$racePrep = static function (int $requestId) use ($wpdb, $p, $repository): void {
    dzn_pia_assert($repository->preparationByBooking($requestId) !== null, 'notification race preparation required');
    $updated = $wpdb->update($p . 'post_intro_preparations', array('state' => 'checkout_pending', 'student_action_at' => null, 'offer_id' => null), array('booking_request_id' => $requestId));
    dzn_pia_assert($updated !== false, 'notification race preparation update failed');
};
$requestA = (int) $rBooking['request'];
$requestB = (int) $q2Booking['request'];
$racePrep($requestA);
$racePrep($requestB);
$raceEnsureInvitation($requestA);
$raceEnsureInvitation($requestB);

// S1. Concurrent same-key resend: one queue mutation/audit, one stable replay.
$raceResetInvitation($requestA);
$raceClearAudit(array($requestA), array('post_intro.payment_link_resend'));
$resendSame = $notificationAdminRace(array(
    array('action' => 'resend', 'request' => $requestA, 'key' => $raceKey('resend-same')),
    array('action' => 'resend', 'request' => $requestA, 'key' => $raceKey('resend-same')),
));
dzn_pia_assert(($resendSame[0]['_exit'] ?? 1) === 0 && ($resendSame[1]['_exit'] ?? 1) === 0 && empty($resendSame[0]['error']) && empty($resendSame[1]['error']), 'same-key resend race failed: ' . wp_json_encode($resendSame));
$resendSameFresh = count(array_filter($resendSame, static fn(array $r): bool => ($r['state'] ?? '') === 'queued' && empty($r['replayed'])));
$resendSameReplay = count(array_filter($resendSame, static fn(array $r): bool => ($r['state'] ?? '') === 'queued' && !empty($r['replayed'])));
dzn_pia_assert($resendSameFresh === 1 && $resendSameReplay === 1, 'same-key resend race must return one queued and one replay: ' . wp_json_encode($resendSame));
dzn_pia_assert($raceAuditCount(array($requestA), 'post_intro.payment_link_resend') === 1, 'same-key resend race must record one audit outcome');
$resendRows = $raceRows($requestA, 'post_intro_invitation');
dzn_pia_assert(count($resendRows) === 1 && (string) $resendRows[0]->state === 'queued', 'same-key resend race must leave one queued notification');

// S2. Concurrent distinct-key resend on one booking: one requeue, one already_queued no-op.
$raceResetInvitation($requestA);
$raceClearAudit(array($requestA), array('post_intro.payment_link_resend'));
$resendDistinct = $notificationAdminRace(array(
    array('action' => 'resend', 'request' => $requestA, 'key' => $raceKey('resend-a')),
    array('action' => 'resend', 'request' => $requestA, 'key' => $raceKey('resend-b')),
));
dzn_pia_assert(($resendDistinct[0]['_exit'] ?? 1) === 0 && ($resendDistinct[1]['_exit'] ?? 1) === 0 && empty($resendDistinct[0]['error']) && empty($resendDistinct[1]['error']), 'distinct-key resend race failed: ' . wp_json_encode($resendDistinct));
$distinctStates = array_map(static fn(array $r): string => (string) ($r['state'] ?? ''), $resendDistinct);
sort($distinctStates);
dzn_pia_assert($distinctStates === array('already_queued', 'queued'), 'distinct-key resend race must return queued + already_queued: ' . wp_json_encode($resendDistinct));
dzn_pia_assert($raceAuditCount(array($requestA), 'post_intro.payment_link_resend') === 2, 'distinct-key resend race must record both command outcomes once');
$resendRows = $raceRows($requestA, 'post_intro_invitation');
dzn_pia_assert(count($resendRows) === 1 && (string) $resendRows[0]->state === 'queued', 'distinct-key resend race must leave one queued notification');

// S3. Concurrent same-key resend on two bookings: one wins, the loser conflicts and rolls back.
$raceResetInvitation($requestA);
$raceResetInvitation($requestB);
$raceClearAudit(array($requestA, $requestB), array('post_intro.payment_link_resend'));
$resendConflict = $notificationAdminRace(array(
    array('action' => 'resend', 'request' => $requestA, 'key' => $raceKey('resend-shared')),
    array('action' => 'resend', 'request' => $requestB, 'key' => $raceKey('resend-shared')),
));
dzn_pia_assert(($resendConflict[0]['_exit'] ?? 1) === 0 && ($resendConflict[1]['_exit'] ?? 1) === 0, 'cross-booking resend conflict race did not terminate cleanly');
$conflictWins = count(array_filter($resendConflict, static fn(array $r): bool => ($r['state'] ?? '') === 'queued' && empty($r['replayed']) && empty($r['error'])));
$conflictErrors = count(array_filter($resendConflict, static fn(array $r): bool => ($r['error'] ?? '') === 'notification_action_idempotency_conflict'));
dzn_pia_assert($conflictWins === 1 && $conflictErrors === 1, 'cross-booking resend race must return one winner and one conflict: ' . wp_json_encode($resendConflict));
dzn_pia_assert($raceAuditCount(array($requestA, $requestB), 'post_intro.payment_link_resend') === 1, 'cross-booking resend race must record one audit outcome');
$rowA = $raceRows($requestA, 'post_intro_invitation');
$rowB = $raceRows($requestB, 'post_intro_invitation');
dzn_pia_assert(count($rowA) === 1 && count($rowB) === 1 && count(array_filter(array((string) $rowA[0]->state, (string) $rowB[0]->state), static fn(string $s): bool => $s === 'queued')) === 1 && count(array_filter(array((string) $rowA[0]->state, (string) $rowB[0]->state), static fn(string $s): bool => $s === 'failed')) === 1, 'cross-booking resend race must leave winner queued and loser unchanged');

// S4. Concurrent same-key reminder: one insert/audit, one stable replay, one notification row.
$racePrep($requestA);
$raceDeleteNotifications($requestA, 'post_intro_reminder');
$raceClearAudit(array($requestA), array('post_intro.payment_reminder'));
$reminderSame = $notificationAdminRace(array(
    array('action' => 'reminder', 'request' => $requestA, 'key' => $raceKey('reminder-same')),
    array('action' => 'reminder', 'request' => $requestA, 'key' => $raceKey('reminder-same')),
));
dzn_pia_assert(($reminderSame[0]['_exit'] ?? 1) === 0 && ($reminderSame[1]['_exit'] ?? 1) === 0 && empty($reminderSame[0]['error']) && empty($reminderSame[1]['error']), 'same-key reminder race failed: ' . wp_json_encode($reminderSame));
$reminderSameFresh = count(array_filter($reminderSame, static fn(array $r): bool => ($r['state'] ?? '') === 'queued' && empty($r['replayed'])));
$reminderSameReplay = count(array_filter($reminderSame, static fn(array $r): bool => ($r['state'] ?? '') === 'queued' && !empty($r['replayed'])));
dzn_pia_assert($reminderSameFresh === 1 && $reminderSameReplay === 1, 'same-key reminder race must return one queued and one replay: ' . wp_json_encode($reminderSame));
dzn_pia_assert($raceAuditCount(array($requestA), 'post_intro.payment_reminder') === 1, 'same-key reminder race must record one audit outcome');
$reminderRows = $raceRows($requestA, 'post_intro_reminder');
dzn_pia_assert(count($reminderRows) === 1 && (string) $reminderRows[0]->state === 'queued', 'same-key reminder race must leave one queued reminder row');

// S5. Concurrent distinct-key reminder on one booking: one queued outcome; the other is refused by 24h policy.
$raceResetReminderFailed($requestA);
$raceClearAudit(array($requestA), array('post_intro.payment_reminder'));
$reminderDistinct = $notificationAdminRace(array(
    array('action' => 'reminder', 'request' => $requestA, 'key' => $raceKey('reminder-a')),
    array('action' => 'reminder', 'request' => $requestA, 'key' => $raceKey('reminder-b')),
));
dzn_pia_assert(($reminderDistinct[0]['_exit'] ?? 1) === 0 && ($reminderDistinct[1]['_exit'] ?? 1) === 0, 'distinct-key reminder race did not terminate cleanly');
$reminderQueued = count(array_filter($reminderDistinct, static fn(array $r): bool => ($r['state'] ?? '') === 'queued' && empty($r['replayed'])));
$reminderRefused = count(array_filter($reminderDistinct, static fn(array $r): bool => str_contains((string) ($r['error'] ?? ''), 'last 24 hours')));
dzn_pia_assert($reminderQueued === 1 && $reminderRefused === 1, 'distinct-key reminder race must return one queued and one 24h refusal: ' . wp_json_encode($reminderDistinct));
dzn_pia_assert($raceAuditCount(array($requestA), 'post_intro.payment_reminder') === 1, 'distinct-key reminder race must record one mutation audit outcome');
$reminderRows = $raceRows($requestA, 'post_intro_reminder');
dzn_pia_assert(count($reminderRows) === 1 && (string) $reminderRows[0]->state === 'queued', 'distinct-key reminder race must leave one queued reminder row');

// S6. Concurrent same-key reminder on two bookings: one inserts, the loser conflicts and rolls back its insert.
$racePrep($requestA);
$racePrep($requestB);
$raceDeleteNotifications($requestA, 'post_intro_reminder');
$raceDeleteNotifications($requestB, 'post_intro_reminder');
$raceClearAudit(array($requestA, $requestB), array('post_intro.payment_reminder'));
$reminderConflict = $notificationAdminRace(array(
    array('action' => 'reminder', 'request' => $requestA, 'key' => $raceKey('reminder-shared')),
    array('action' => 'reminder', 'request' => $requestB, 'key' => $raceKey('reminder-shared')),
));
dzn_pia_assert(($reminderConflict[0]['_exit'] ?? 1) === 0 && ($reminderConflict[1]['_exit'] ?? 1) === 0, 'cross-booking reminder conflict race did not terminate cleanly');
$reminderConflictWins = count(array_filter($reminderConflict, static fn(array $r): bool => ($r['state'] ?? '') === 'queued' && empty($r['replayed']) && empty($r['error'])));
$reminderConflictErrors = count(array_filter($reminderConflict, static fn(array $r): bool => ($r['error'] ?? '') === 'notification_action_idempotency_conflict'));
dzn_pia_assert($reminderConflictWins === 1 && $reminderConflictErrors === 1, 'cross-booking reminder race must return one winner and one conflict: ' . wp_json_encode($reminderConflict));
dzn_pia_assert($raceAuditCount(array($requestA, $requestB), 'post_intro.payment_reminder') === 1, 'cross-booking reminder race must record one audit outcome');
dzn_pia_assert(count($raceRows($requestA, 'post_intro_reminder')) + count($raceRows($requestB, 'post_intro_reminder')) === 1, 'cross-booking reminder race must leave exactly one reminder row');

// S7. Concurrent Student-decision eligibility visibility: READ COMMITTED + row lock refuses after the writer commits.
$racePrep($requestB);
$raceDeleteNotifications($requestB, 'post_intro_reminder');
$raceClearAudit(array($requestB), array('post_intro.payment_reminder'));
$decisionDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-notif-decision-race-' . bin2hex(random_bytes(6));
if (!mkdir($decisionDir, 0700, true) && !is_dir($decisionDir)) throw new RuntimeException('decision race directory unavailable');
$decisionLocked = $decisionDir . '/locked';
$decisionEnv = getenv();
if (!is_array($decisionEnv)) $decisionEnv = array();
$decisionEnv = array_merge($decisionEnv, array(
    'DZN_NOTIF_ADMIN_RACE' => 'authority',
    'DZN_WP_ROOT' => ABSPATH,
    'DZN_RACE_ACTOR' => (string) $actor,
    'DZN_RACE_ACTION' => 'hold_decision',
    'DZN_RACE_REQUEST' => (string) $requestB,
    'DZN_RACE_KEY' => '',
    'DZN_RACE_LOCKED' => $decisionLocked,
    'DZN_RACE_START' => '',
));
$decisionChild = proc_open(array(PHP_BINARY, __DIR__ . '/post-intro-notification-admin-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $decisionPipes, null, $decisionEnv);
dzn_pia_assert(is_resource($decisionChild), 'decision race child must start');
$decisionDeadline = microtime(true) + 20.0;
while (!is_file($decisionLocked) && microtime(true) < $decisionDeadline) usleep(20000);
dzn_pia_assert(is_file($decisionLocked), 'decision race child must hold the preparation lock');
$decisionError = null;
try {
    (new \Delnavazan\Platform\Core\Application\PostIntroNotificationAdministrationService())->sendReminder($requestB, $raceKey('reminder-decision'));
} catch (\Throwable $error) {
    $decisionError = $error;
}
$decisionStdout = (string) stream_get_contents($decisionPipes[1]);
$decisionStderr = (string) stream_get_contents($decisionPipes[2]);
fclose($decisionPipes[1]);
fclose($decisionPipes[2]);
$decisionExit = proc_close($decisionChild);
$decisionResult = json_decode($decisionStdout, true);
dzn_pia_assert($decisionExit === 0 && is_array($decisionResult) && ($decisionResult['state'] ?? '') === 'decision_committed', 'decision race child must commit the Student decision: ' . $decisionStdout . ' ' . $decisionStderr);
dzn_pia_assert($decisionError instanceof \InvalidArgumentException && str_contains($decisionError->getMessage(), 'already made a decision'), 'the blocked reminder must observe the committed Student decision and refuse, got ' . ($decisionError !== null ? get_class($decisionError) . ': ' . $decisionError->getMessage() : 'none'));
dzn_pia_assert(count($raceRows($requestB, 'post_intro_reminder')) === 0 && $raceAuditCount(array($requestB), 'post_intro.payment_reminder') === 0, 'eligibility refusal must leave no reminder row or audit outcome');

// S8. Concurrent verified-payment visibility: child holds the preparation lock and commits a purchase while the parent reminder waits.
$requestQ = (int) $qBooking['request'];
$qPrepFresh = $repository->preparationByBooking($requestQ);
dzn_pia_assert($qPrepFresh !== null && (int) ($qPrepFresh->offer_id ?? 0) > 0, 'the Q offer fixture is required for the payment race');
$wpdb->update($p . 'post_intro_preparations', array('state' => 'checkout_pending', 'student_action_at' => null), array('id' => (int) $qPrepFresh->id));
$wpdb->query($wpdb->prepare("DELETE FROM {$p}commercial_purchases WHERE offer_id=%d", (int) $qPrepFresh->offer_id));
$raceDeleteNotifications($requestQ, 'post_intro_reminder');
$raceClearAudit(array($requestQ), array('post_intro.payment_reminder'));
$paymentDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-notif-payment-race-' . bin2hex(random_bytes(6));
if (!mkdir($paymentDir, 0700, true) && !is_dir($paymentDir)) throw new RuntimeException('payment race directory unavailable');
$paymentLocked = $paymentDir . '/locked';
$paymentEnv = getenv();
if (!is_array($paymentEnv)) $paymentEnv = array();
$paymentEnv = array_merge($paymentEnv, array(
    'DZN_NOTIF_ADMIN_RACE' => 'authority',
    'DZN_WP_ROOT' => ABSPATH,
    'DZN_RACE_ACTOR' => (string) $actor,
    'DZN_RACE_ACTION' => 'hold_payment',
    'DZN_RACE_REQUEST' => (string) $requestQ,
    'DZN_RACE_KEY' => '',
    'DZN_RACE_LOCKED' => $paymentLocked,
    'DZN_RACE_START' => '',
));
$paymentChild = proc_open(array(PHP_BINARY, __DIR__ . '/post-intro-notification-admin-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $paymentPipes, null, $paymentEnv);
dzn_pia_assert(is_resource($paymentChild), 'payment race child must start');
$paymentDeadline = microtime(true) + 20.0;
while (!is_file($paymentLocked) && microtime(true) < $paymentDeadline) usleep(20000);
dzn_pia_assert(is_file($paymentLocked), 'payment race child must hold the preparation lock');
$paymentError = null;
try {
    (new \Delnavazan\Platform\Core\Application\PostIntroNotificationAdministrationService())->sendReminder($requestQ, $raceKey('reminder-payment'));
} catch (\Throwable $error) {
    $paymentError = $error;
}
$paymentStdout = (string) stream_get_contents($paymentPipes[1]);
$paymentStderr = (string) stream_get_contents($paymentPipes[2]);
fclose($paymentPipes[1]);
fclose($paymentPipes[2]);
$paymentExit = proc_close($paymentChild);
$paymentResult = json_decode($paymentStdout, true);
dzn_pia_assert($paymentExit === 0 && is_array($paymentResult) && ($paymentResult['state'] ?? '') === 'payment_committed', 'payment race child must commit the verified purchase: ' . $paymentStdout . ' ' . $paymentStderr);
dzn_pia_assert($paymentError instanceof \InvalidArgumentException && str_contains($paymentError->getMessage(), 'Verified payment already exists'), 'the blocked reminder must observe the committed verified purchase and refuse, got ' . ($paymentError !== null ? get_class($paymentError) . ': ' . $paymentError->getMessage() : 'none'));
dzn_pia_assert(count($raceRows($requestQ, 'post_intro_reminder')) === 0 && $raceAuditCount(array($requestQ), 'post_intro.payment_reminder') === 0, 'verified-payment refusal must leave no reminder row or audit outcome');

/* -------------------------------------------------------------------------------------------------
 * T. Booking closure closes unpaid continuation money and blocks reactivation.
 *    T1: an issued/unpaid offer and open hosted Checkout are retired atomically by cancellation;
 *        a delayed provider success is refused as a finance exception and settles nothing.
 *    T2: an accepted payment survives as history, is routed to a finance exception and can never
 *        activate the Enrolment/Term after cancellation.
 * ------------------------------------------------------------------------------------------------- */
$tBooking = $booking('t-closure', 74, '18:47:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($tBooking['confirmation'], $teacherId, 'delivered', 'Synthetic closure delivery');
$tPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $tBooking['request']));
dzn_pia_assert($tPrep !== null && (string) $tPrep->state === 'prepared', 'T closure preparation');
wp_set_current_user((int) $tBooking['principal']);
$tAction = $continuePrepared((string) $tPrep->uid, (int) $tBooking['principal']);
dzn_pia_assert(in_array($tAction['state'], array('checkout_pending', 'payment_received'), true), 'T closure continuation must issue an offer');
$tPrep = $repository->preparationByBooking((int) $tBooking['request']);
$tCaseId = (int) $tPrep->continuation_case_id;
$tOfferId = (int) $tPrep->offer_id;
$tOffer = $repository->offer($tOfferId);
dzn_pia_assert($tCaseId > 0 && $tOffer !== null && (string) $tOffer->state === 'issued', 'T closure must own an issued unpaid offer');
$tObligations = $repository->obligationsForOffer($tOfferId);
dzn_pia_assert(count($tObligations) === 1, 'T closure full offer must have one obligation');
$tSession = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}checkout_sessions WHERE obligation_id=%d AND active_slot=1", (int) $tObligations[0]->id));
if (!$tSession) {
    dzn_pia_assert($wpdb->insert($p . 'checkout_sessions', array(
        'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(), 'student_id' => (int) $tPrep->student_id,
        'offer_id' => $tOfferId, 'obligation_id' => (int) $tObligations[0]->id,
        'amount_minor' => (int) $tObligations[0]->amount_minor, 'currency' => (string) $tObligations[0]->currency,
        'state' => 'open', 'active_slot' => 1, 'request_key_digest' => hash('sha256', 'post-intro-t-checkout-' . wp_generate_uuid4()),
        'provider_key' => 'stripe', 'provider_mode' => 'test', 'provider_reference_digest' => null,
        'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => $actor,
        'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'closed_at' => null, 'close_reason' => null,
    )) === 1, 'T closure open Checkout fixture is required');
    $tSession = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}checkout_sessions WHERE obligation_id=%d AND active_slot=1", (int) $tObligations[0]->id));
}
dzn_pia_assert($tSession !== null && (string) $tSession->state === 'open', 'T closure must start with an open Checkout attempt');
$tConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $tBooking['confirmation']));
dzn_pia_assert($tConfirmation !== null, 'T closure confirmation required');
wp_set_current_user($actor);
$tCancelled = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $tBooking['request'], 'admin', 'operational_change', 'post-intro-t-cancel-' . $suffix,
    (int) $tConfirmation->id, (int) $tConfirmation->version
);
dzn_pia_assert(($tCancelled['state'] ?? '') === 'cancelled', 'T closure cancellation failed');
$tCase = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_continuation_cases WHERE id=%d", $tCaseId));
$tReservation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_continuation_reservations WHERE continuation_case_id=%d", $tCaseId));
dzn_pia_assert($tCase !== null && (string) $tCase->current_decision === 'not_continuing', 'T cancellation must close the continuation case');
dzn_pia_assert($tReservation !== null && (string) $tReservation->state === 'released', 'T cancellation must release the continuation hold');
$tOffer = $repository->offer($tOfferId);
$tPrep = $repository->preparationByBooking((int) $tBooking['request']);
dzn_pia_assert($tOffer !== null && (string) $tOffer->state === 'expired', 'T cancellation must expire the unpaid commercial offer');
dzn_pia_assert($tPrep !== null && (string) $tPrep->state === 'expired' && (string) $tPrep->exception_code === 'intro_booking_cancelled' && (int) ($tPrep->offer_id ?? 0) === 0,
    'T cancellation must close and detach the unpaid continuation preparation');
$tSession = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}checkout_sessions WHERE id=%d", (int) $tSession->id));
dzn_pia_assert($tSession !== null && (string) $tSession->state === 'failed' && $tSession->active_slot === null && (string) $tSession->close_reason === 'intro_booking_cancelled',
    'T cancellation must close the open hosted Checkout attempt');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_commands WHERE offer_id=%d AND operation='expire_offer'", $tOfferId)) === 1,
    'T cancellation must record one authoritative offer-expiry command');
$tLate = $payments->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live',
    'provider_reference' => 'post-intro-t-late-' . $suffix, 'evidence_kind' => 'success',
    'amount_minor' => (string) $tObligations[0]->amount_minor, 'currency' => (string) $tObligations[0]->currency,
    'obligation_reference' => (string) $tOffer->uid . ':1', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'),
    'evidence_channel' => 'provider_evidence', 'evidence_reference' => 'post-intro-t-late-evidence-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_pia_key('t-late'));
dzn_pia_assert(($tLate['processing_state'] ?? '') === 'rejected' && (string) ($tLate['reason_code'] ?? '') === 'payment_after_booking_closure',
    'a delayed payment on a cancelled continuation must be rejected with the closure reason');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements s INNER JOIN {$p}commercial_offer_obligations o ON o.id=s.obligation_id WHERE o.offer_id=%d", $tOfferId)) === 0,
    'the refused late payment must never settle');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_purchases WHERE offer_id=%d", $tOfferId)) === 0,
    'the refused late payment must never create a purchase');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='payment_after_booking_closure' AND offer_id=%d AND state='open'", $tOfferId)) === 1,
    'the refused late payment must leave one finance-visible exception');
// The unmatched-evidence repair path must reject the same closed continuation and preserve the
// unmatched evidence as a finance-visible rejection instead of settling it.
$tOccurredAt = gmdate('Y-m-d H:i:s');
$tUnmatchedRef = 'cs_unmatched_closure_' . $suffix;
$tUnmatchedProviderDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $tUnmatchedRef);
$tUnmatchedAccountDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::evidence('acct-' . $suffix);
$tUnmatchedFactDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerFact(array(
    'provider_key' => 'stripe', 'provider_reference_digest' => $tUnmatchedProviderDigest, 'evidence_kind' => 'success',
    'amount_minor' => (int) $tObligations[0]->amount_minor, 'currency' => (string) $tObligations[0]->currency,
    'obligation_reference_digest' => null, 'provider_occurred_at' => $tOccurredAt,
    'provider_account_digest' => $tUnmatchedAccountDigest, 'offer_id' => null, 'obligation_id' => null,
));
dzn_pia_assert($wpdb->insert($p . 'commercial_payment_evidence', array(
    'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(), 'reference_code' => null, 'provider_key' => 'stripe',
    'provider_account_digest' => $tUnmatchedAccountDigest, 'provider_mode' => 'live',
    'evidence_reference_digest' => $tUnmatchedProviderDigest, 'evidence_fact_digest' => $tUnmatchedFactDigest,
    'evidence_kind' => 'success', 'amount_minor' => (int) $tObligations[0]->amount_minor,
    'currency' => (string) $tObligations[0]->currency, 'obligation_reference_digest' => null,
    'provider_occurred_at' => $tOccurredAt, 'ingested_at' => $tOccurredAt,
    'processing_state' => 'unmatched', 'reason_code' => 'unmatched_payment_evidence',
    'offer_id' => null, 'purchase_id' => null, 'obligation_id' => null,
    'created_at' => $tOccurredAt, 'created_by' => $actor,
)) === 1, 'T closure unmatched evidence fixture is required');
$tUnmatchedEvidenceId = (int) $wpdb->insert_id;
$tUnmatchedExceptionId = (new \Delnavazan\Platform\Core\Application\CommercialExceptionService())->recordWithinTransaction(array(
    'reason_code' => 'unmatched_payment_evidence', 'severity' => 'warning',
    'summary' => 'Provider evidence could not be attributed to a Platform obligation',
    'evidence_id' => $tUnmatchedEvidenceId, 'fingerprint_value' => 'stripe:' . $tUnmatchedProviderDigest,
));
$tRepairKey = dzn_pia_key('t-repair');
$tRepair = $payments->repairUnmatchedEvidence(
    $tUnmatchedRef, (string) $tOffer->uid . ':1', 'acct-' . $suffix, $tOccurredAt,
    (int) $tObligations[0]->amount_minor, (string) $tObligations[0]->currency,
    $tRepairKey, 'live'
);
dzn_pia_assert(($tRepair['processing_state'] ?? '') === 'rejected' && (string) ($tRepair['reason_code'] ?? '') === 'payment_after_booking_closure'
    && !empty($tRepair['rejected']) && empty($tRepair['repaired']), 'unmatched-evidence repair must reject a closed continuation with the closure reason');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE evidence_reference_digest=%s AND processing_state='rejected' AND reason_code='payment_after_booking_closure'", $tUnmatchedProviderDigest)) === 1,
    'the unmatched evidence must be preserved as rejected after closure');
dzn_pia_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}commercial_exceptions WHERE id=%d", $tUnmatchedExceptionId)) === 'resolved',
    'the refused repair must resolve the original unmatched-evidence exception');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='payment_after_booking_closure' AND offer_id=%d AND state='open'", $tOfferId)) === 2,
    'the refused repair must preserve its own finance-visible closure exception');
$tRepairReplay = $payments->repairUnmatchedEvidence(
    $tUnmatchedRef, (string) $tOffer->uid . ':1', 'acct-' . $suffix, $tOccurredAt,
    (int) $tObligations[0]->amount_minor, (string) $tObligations[0]->currency,
    $tRepairKey, 'live'
);
dzn_pia_assert(($tRepairReplay['processing_state'] ?? '') === 'rejected'
    && (string) ($tRepairReplay['reason_code'] ?? '') === 'payment_after_booking_closure'
    && !empty($tRepairReplay['rejected']) && empty($tRepairReplay['repaired']),
    'replaying the rejected repair must preserve the same deterministic rejected shape');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='payment_after_booking_closure' AND offer_id=%d AND state='open'", $tOfferId)) === 2,
    'replaying the rejected repair must not add a duplicate closure exception');
// Zero-value promotion settlement must refuse the closed continuation too.
$tOriginalDue = (int) $wpdb->get_var($wpdb->prepare("SELECT amount_due_minor FROM {$p}commercial_offers WHERE id=%d", $tOfferId));
$wpdb->update($p . 'commercial_offers', array('amount_due_minor' => 0), array('id' => $tOfferId));
$tZeroOffer = $repository->offer($tOfferId);
$tZeroRefused = false;
try {
    $payments->settleZeroValueOffer($tZeroOffer, dzn_pia_key('t-zero'), $actor, gmdate('Y-m-d H:i:s'));
} catch (Throwable $zeroError) {
    $tZeroRefused = $zeroError->getMessage() === 'payment_after_booking_closure';
}
dzn_pia_assert($tZeroRefused, 'zero-value settlement must refuse a closed continuation');
$wpdb->update($p . 'commercial_offers', array('amount_due_minor' => $tOriginalDue), array('id' => $tOfferId));
wp_set_current_user((int) $tBooking['principal']);
$tCard = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $tBooking['student']);
// The portal's confirmation projection intentionally lists confirmed bookings only; a cancelled
// introduction therefore has no live continuation card and is never actionable.
dzn_pia_assert(count($tCard) === 0, 'the cancelled continuation must not appear as an actionable Student portal card');

// A delivered introduction prepared for continuation but not yet acted on (no case/offer) must
// also stop offering a payment action when its booking is cancelled.
$vBooking = $booking('v-closure-prepared', 110, '20:57:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($vBooking['confirmation'], $teacherId, 'delivered', 'Synthetic prepared closure delivery');
$vPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $vBooking['request']));
dzn_pia_assert($vPrep !== null && (string) $vPrep->state === 'prepared' && (int) ($vPrep->continuation_case_id ?? 0) === 0, 'V prepared closure fixture');
// Exercise the in-flight preparing state too: cancellation must close it, never leave it live.
dzn_pia_assert($wpdb->update($p . 'post_intro_preparations', array('state' => 'preparing'), array('id' => (int) $vPrep->id)) === 1, 'V preparing closure fixture');
$vConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $vBooking['confirmation']));
dzn_pia_assert($vConfirmation !== null, 'V prepared closure confirmation required');
wp_set_current_user($actor);
$vCancelled = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $vBooking['request'], 'admin', 'operational_change', 'post-intro-v-cancel-' . $suffix,
    (int) $vConfirmation->id, (int) $vConfirmation->version
);
dzn_pia_assert(($vCancelled['state'] ?? '') === 'cancelled', 'V prepared cancellation failed');
$vPrep = $repository->preparationByBooking((int) $vBooking['request']);
dzn_pia_assert($vPrep !== null && (string) $vPrep->state === 'expired' && (string) $vPrep->exception_code === 'intro_booking_cancelled',
    'cancellation must close a prepared continuation that had not opened a case yet');
wp_set_current_user((int) $vBooking['principal']);
$vCard = (new \Delnavazan\Platform\Portals\PostIntroStudentReadService())->forStudent((int) $vBooking['student']);
dzn_pia_assert(count($vCard) === 0,
    'a cancelled prepared continuation must not appear as an actionable Student portal card');

// Two-connection race: a Student continuation starts while cancellation holds the booking lock
// and must serialize behind it, then refuse the expired/closed preparation without creating a
// continuation case, offer or active reservation.
$wBooking = $booking('w-closure-race', 122, '21:11:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($wBooking['confirmation'], $teacherId, 'delivered', 'Synthetic continuation race delivery');
$wPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $wBooking['request']));
dzn_pia_assert($wPrep !== null && (string) $wPrep->state === 'prepared', 'W continuation race preparation');
$wConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $wBooking['confirmation']));
dzn_pia_assert($wConfirmation !== null, 'W continuation race confirmation required');
$wQuote = (new \Delnavazan\Platform\Core\Application\PostIntroPlanQuoteService())->forPreparation($wPrep, (int) $wBooking['student']);
$wRaceDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-post-intro-continue-race-' . bin2hex(random_bytes(6));
if (!mkdir($wRaceDir, 0700, true) && !is_dir($wRaceDir)) throw new RuntimeException('W race directory unavailable');
$wRaceGo = $wRaceDir . '/go';
$wRaceStarted = $wRaceDir . '/started';
$wRaceHook = static function (int $requestId, int $teacherId) use ($wRaceGo, $wRaceStarted): void {
    file_put_contents($wRaceGo, 'go');
    $deadline = microtime(true) + 15.0;
    while (!is_file($wRaceStarted) && microtime(true) < $deadline) usleep(10000);
    if (!is_file($wRaceStarted)) throw new RuntimeException('continuation race child never started');
    usleep(300000);
};
add_action('dzn_intro_cancellation_teacher_root_held', $wRaceHook, 10, 2);
$wRaceEnv = getenv();
if (!is_array($wRaceEnv)) $wRaceEnv = array();
$wRaceEnv = array_merge($wRaceEnv, array(
    'DZN_BOOKING_RACE' => 'authority',
    'DZN_WP_ROOT' => ABSPATH,
    'DZN_BOOKING_RACE_ACTION' => 'continue',
    'DZN_BOOKING_RACE_PREPARATION' => (string) $wPrep->uid,
    'DZN_BOOKING_RACE_QUOTE' => (string) $wQuote['quote_token'],
    'DZN_BOOKING_RACE_ACTOR' => (string) $wBooking['principal'],
    'DZN_BOOKING_RACE_WAIT' => $wRaceGo,
    'DZN_BOOKING_RACE_STARTED' => $wRaceStarted,
));
$wRaceChild = proc_open(array(PHP_BINARY, __DIR__ . '/post-intro-booking-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $wRacePipes, null, $wRaceEnv);
dzn_pia_assert(is_resource($wRaceChild), 'W continuation race child must start');
wp_set_current_user($actor);
$wCancelled = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $wBooking['request'], 'admin', 'operational_change', 'post-intro-w-race-cancel-' . $suffix,
    (int) $wConfirmation->id, (int) $wConfirmation->version
);
$wRaceStdout = (string) stream_get_contents($wRacePipes[1]);
$wRaceStderr = (string) stream_get_contents($wRacePipes[2]);
fclose($wRacePipes[1]);
fclose($wRacePipes[2]);
$wRaceExit = proc_close($wRaceChild);
remove_action('dzn_intro_cancellation_teacher_root_held', $wRaceHook, 10);
$wRaceResult = json_decode($wRaceStdout, true);
dzn_pia_assert(($wCancelled['state'] ?? '') === 'cancelled', 'W continuation race cancellation failed');
dzn_pia_assert($wRaceExit === 0 && is_array($wRaceResult) && empty($wRaceResult['ok']) && (string) ($wRaceResult['error'] ?? '') === 'post_intro_invitation_expired',
    'the raced Student continuation must observe the closed preparation: ' . $wRaceStdout . ' ' . $wRaceStderr);
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_continuation_cases WHERE intro_lesson_id=%d", (int) $wPrep->intro_lesson_id)) === 0,
    'the raced continuation must never create a continuation case');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_offers WHERE intro_lesson_id=%d", (int) $wPrep->intro_lesson_id)) === 0,
    'the raced continuation must never issue an offer');
$wPrep = $repository->preparationByBooking((int) $wBooking['request']);
dzn_pia_assert($wPrep !== null && (string) $wPrep->state === 'expired' && (string) $wPrep->exception_code === 'intro_booking_cancelled',
    'the raced continuation must leave the cancelled preparation terminal');

// Two-connection race: administrative completion starts while cancellation holds the booking
// lock and must serialize behind it, then refuse the cancelled confirmation before any outcome
// or preparation row is written.
$xBooking = $booking('x-admin-completion-race', 146, '22:47:00');
$xConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $xBooking['confirmation']));
dzn_pia_assert($xConfirmation !== null, 'X administrative completion race confirmation required');
$xRaceDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-post-intro-admin-race-' . bin2hex(random_bytes(6));
if (!mkdir($xRaceDir, 0700, true) && !is_dir($xRaceDir)) throw new RuntimeException('X race directory unavailable');
$xRaceGo = $xRaceDir . '/go';
$xRaceStarted = $xRaceDir . '/started';
$xRaceHook = static function (int $requestId, int $teacherId) use ($xRaceGo, $xRaceStarted): void {
    file_put_contents($xRaceGo, 'go');
    $deadline = microtime(true) + 15.0;
    while (!is_file($xRaceStarted) && microtime(true) < $deadline) usleep(10000);
    if (!is_file($xRaceStarted)) throw new RuntimeException('administrative race child never started');
    usleep(600000);
};
add_action('dzn_intro_cancellation_teacher_root_held', $xRaceHook, 10, 2);
$xRaceEnv = getenv();
if (!is_array($xRaceEnv)) $xRaceEnv = array();
$xRaceEnv = array_merge($xRaceEnv, array(
    'DZN_BOOKING_RACE' => 'authority',
    'DZN_WP_ROOT' => ABSPATH,
    'DZN_BOOKING_RACE_ACTION' => 'admin_completion',
    'DZN_BOOKING_RACE_REQUEST' => (string) (int) $xBooking['request'],
    'DZN_BOOKING_RACE_ACTOR' => (string) $actor,
    'DZN_BOOKING_RACE_WAIT' => $xRaceGo,
    'DZN_BOOKING_RACE_STARTED' => $xRaceStarted,
));
$xRaceChild = proc_open(array(PHP_BINARY, __DIR__ . '/post-intro-booking-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $xRacePipes, null, $xRaceEnv);
dzn_pia_assert(is_resource($xRaceChild), 'X administrative completion race child must start');
wp_set_current_user($actor);
$xCancelled = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $xBooking['request'], 'admin', 'operational_change', 'post-intro-x-race-cancel-' . $suffix,
    (int) $xConfirmation->id, (int) $xConfirmation->version
);
$xRaceStdout = (string) stream_get_contents($xRacePipes[1]);
$xRaceStderr = (string) stream_get_contents($xRacePipes[2]);
fclose($xRacePipes[1]);
fclose($xRacePipes[2]);
$xRaceExit = proc_close($xRaceChild);
remove_action('dzn_intro_cancellation_teacher_root_held', $xRaceHook, 10);
$xRaceResult = json_decode($xRaceStdout, true);
dzn_pia_assert(($xCancelled['state'] ?? '') === 'cancelled', 'X administrative completion race cancellation failed');
dzn_pia_assert($xRaceExit === 0 && is_array($xRaceResult) && empty($xRaceResult['ok'])
    && in_array((string) ($xRaceResult['error'] ?? ''), array('intro_booking_not_confirmed', 'intro_booking_not_found'), true),
    'the raced administrative completion must observe the cancelled confirmation: ' . $xRaceStdout . ' ' . $xRaceStderr);
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", (int) $xBooking['request'])) === 0,
    'a losing administrative completion must never write a delivered outcome');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}post_intro_preparations WHERE booking_request_id=%d", (int) $xBooking['request'])) === 0,
    'a losing administrative completion must never write a preparation');

// A Student no-show closure must remain honest across preparation retry and cancellation replay.
$yBooking = $booking('y-no-show-reclass', 150, '22:35:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($yBooking['confirmation'], $teacherId, 'delivered', 'Synthetic no-show reclassification delivery');
$yPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $yBooking['request']));
dzn_pia_assert($yPrep !== null && (string) $yPrep->state === 'prepared', 'Y no-show reclassification preparation');
$yOutcome = $repository->outcomeByBooking((int) $yBooking['request']);
$yConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $yBooking['confirmation']));
dzn_pia_assert($yOutcome !== null && $yConfirmation !== null, 'Y no-show reclassification fixtures required');
wp_set_current_user($actor);
$yCancelled = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $yBooking['request'], 'admin', 'operational_change', 'post-intro-y-cancel-' . $suffix,
    (int) $yConfirmation->id, (int) $yConfirmation->version
);
dzn_pia_assert(($yCancelled['state'] ?? '') === 'cancelled', 'Y initial cancellation failed');
$yPrep = $repository->preparationByBooking((int) $yBooking['request']);
dzn_pia_assert($yPrep !== null && (string) $yPrep->state === 'expired' && (string) $yPrep->exception_code === 'intro_booking_cancelled',
    'Y cancellation must close the prepared continuation with the cancellation reason');
$yNoShow = (new \Delnavazan\Platform\Core\Application\IntroStudentNoShowService())->close(
    (int) $yBooking['request'], 'post-intro-y-noshow-' . $suffix,
    'Synthetic reclassification to Student no-show', (int) $yConfirmation->id
);
dzn_pia_assert(($yNoShow['state'] ?? '') === 'student_no_show', 'Y no-show reclassification failed');
$yPrep = $repository->preparationByBooking((int) $yBooking['request']);
dzn_pia_assert($yPrep !== null && (string) $yPrep->state === 'expired' && (string) $yPrep->exception_code === 'intro_booking_no_show',
    'Y no-show reclassification must update the preparation closure reason');
$preparations->prepare((int) $yOutcome->id);
$yPrep = $repository->preparationByBooking((int) $yBooking['request']);
dzn_pia_assert($yPrep !== null && (string) $yPrep->state === 'expired' && (string) $yPrep->exception_code === 'intro_booking_no_show',
    'Y preparation retry must preserve the recorded no-show closure reason');
$yReplay = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $yBooking['request'], 'admin', 'operational_change', 'post-intro-y-cancel-replay-' . $suffix,
    (int) $yConfirmation->id, 0
);
dzn_pia_assert(($yReplay['state'] ?? '') === 'cancelled', 'Y cancellation replay failed');
$yPrep = $repository->preparationByBooking((int) $yBooking['request']);
dzn_pia_assert($yPrep !== null && (string) $yPrep->state === 'expired' && (string) $yPrep->exception_code === 'intro_booking_no_show',
    'Y cancellation replay must not downgrade the recorded no-show closure reason');

// The continuation route must map a promoted-offer closure to its controlled Student-facing status.
$promotionFailureStatus = new ReflectionMethod(\Delnavazan\Platform\Core\Application\PostIntroContinuationService::class, 'promotionFailureStatus');
$promotionFailureStatus->setAccessible(true);
dzn_pia_assert($promotionFailureStatus->invoke(null, new \InvalidArgumentException('post_intro_promotion_offer_closed')) === 'post_intro_promotion_offer_closed',
    'a closed continuation promotion offer must retain its controlled Student-facing status');

$uBooking = $booking('u-closure-paid', 98, '19:53:00');
wp_set_current_user($teacherUser);
$preparations->recordTeacherOutcome($uBooking['confirmation'], $teacherId, 'delivered', 'Synthetic paid closure delivery');
$uPrep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $uBooking['request']));
dzn_pia_assert($uPrep !== null && (string) $uPrep->state === 'prepared', 'U paid closure preparation');
wp_set_current_user((int) $uBooking['principal']);
$uAction = $continuePrepared((string) $uPrep->uid, (int) $uBooking['principal']);
dzn_pia_assert(in_array($uAction['state'], array('checkout_pending', 'payment_received'), true), 'U paid closure continuation must issue an offer');
$uPrep = $repository->preparationByBooking((int) $uBooking['request']);
$uCaseId = (int) $uPrep->continuation_case_id;
$uOfferId = (int) $uPrep->offer_id;
$uOffer = $repository->offer($uOfferId);
$uObligations = $repository->obligationsForOffer($uOfferId);
dzn_pia_assert($uOffer !== null && (string) $uOffer->state === 'issued' && count($uObligations) === 1, 'U paid closure offer fixture');
wp_set_current_user($actor);
$uSettled = $payments->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live',
    'provider_reference' => 'post-intro-u-paid-' . $suffix, 'evidence_kind' => 'success',
    'amount_minor' => (string) $uObligations[0]->amount_minor, 'currency' => (string) $uObligations[0]->currency,
    'obligation_reference' => (string) $uOffer->uid . ':1', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'),
    'evidence_channel' => 'provider_evidence', 'evidence_reference' => 'post-intro-u-paid-evidence-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_pia_key('u-paid'));
dzn_pia_assert(($uSettled['processing_state'] ?? '') === 'accepted' && (int) ($uSettled['purchase_id'] ?? 0) > 0, 'U paid closure settlement fixture');
$uPurchaseId = (int) $uSettled['purchase_id'];
$uPrep = $repository->preparationByBooking((int) $uBooking['request']);
dzn_pia_assert($uPrep !== null && (string) $uPrep->state === 'payment_received', 'U settlement must queue activation');
$uEnrolmentId = (int) $uPrep->enrolment_id;
dzn_pia_assert($uEnrolmentId > 0, 'U paid preparation must own its canonical Enrolment');
$uJob = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}post_intro_activation_jobs WHERE purchase_id=%d", $uPurchaseId));
dzn_pia_assert($uJob !== null && (string) $uJob->state === 'queued', 'U settlement must create a queued activation job');
$uConfirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $uBooking['confirmation']));
dzn_pia_assert($uConfirmation !== null, 'U paid closure confirmation required');
// Two-connection race: activation starts while cancellation holds the booking lock and must
// serialize behind it, then refuse the closed continuation before any Enrolment mutation.
$uRaceDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-post-intro-activation-race-' . bin2hex(random_bytes(6));
if (!mkdir($uRaceDir, 0700, true) && !is_dir($uRaceDir)) throw new RuntimeException('U race directory unavailable');
$uRaceGo = $uRaceDir . '/go';
$uRaceStarted = $uRaceDir . '/started';
$uRaceHook = static function (int $requestId, int $teacherId) use ($uRaceGo, $uRaceStarted): void {
    file_put_contents($uRaceGo, 'go');
    $deadline = microtime(true) + 15.0;
    while (!is_file($uRaceStarted) && microtime(true) < $deadline) usleep(10000);
    if (!is_file($uRaceStarted)) throw new RuntimeException('activation race child never started');
    usleep(300000);
};
add_action('dzn_intro_cancellation_teacher_root_held', $uRaceHook, 10, 2);
$uRaceEnv = getenv();
if (!is_array($uRaceEnv)) $uRaceEnv = array();
$uRaceEnv = array_merge($uRaceEnv, array(
    'DZN_BOOKING_RACE' => 'authority',
    'DZN_WP_ROOT' => ABSPATH,
    'DZN_BOOKING_RACE_ACTION' => 'activate',
    'DZN_BOOKING_RACE_JOB' => (string) (int) $uJob->id,
    'DZN_BOOKING_RACE_ACTOR' => (string) $actor,
    'DZN_BOOKING_RACE_WAIT' => $uRaceGo,
    'DZN_BOOKING_RACE_STARTED' => $uRaceStarted,
));
$uRaceChild = proc_open(array(PHP_BINARY, __DIR__ . '/post-intro-booking-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $uRacePipes, null, $uRaceEnv);
dzn_pia_assert(is_resource($uRaceChild), 'U activation race child must start');
wp_set_current_user($actor);
$uCancelled = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $uBooking['request'], 'admin', 'operational_change', 'post-intro-u-cancel-' . $suffix,
    (int) $uConfirmation->id, (int) $uConfirmation->version
);
$uRaceStdout = (string) stream_get_contents($uRacePipes[1]);
$uRaceStderr = (string) stream_get_contents($uRacePipes[2]);
fclose($uRacePipes[1]);
fclose($uRacePipes[2]);
$uRaceExit = proc_close($uRaceChild);
remove_action('dzn_intro_cancellation_teacher_root_held', $uRaceHook, 10);
$uRaceResult = json_decode($uRaceStdout, true);
dzn_pia_assert(($uCancelled['state'] ?? '') === 'cancelled', 'U paid cancellation failed');
$uOffer = $repository->offer($uOfferId);
dzn_pia_assert($uOffer !== null && (string) $uOffer->state === 'accepted', 'U cancellation must never rewrite an accepted payment as an unpaid expiry');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='booking_closed_after_payment' AND offer_id=%d AND state='open'", $uOfferId)) === 1,
    'U cancellation after payment must leave one finance-visible exception');
dzn_pia_assert($uRaceExit === 0 && is_array($uRaceResult) && !empty($uRaceResult['ok']), 'the activation race child must complete: ' . $uRaceStdout . ' ' . $uRaceStderr);
$uActivation = (array) ($uRaceResult['result'] ?? array());
dzn_pia_assert(($uActivation['state'] ?? '') === 'failed' && (string) ($uActivation['last_error_code'] ?? '') === 'continuation_closed',
    'the raced activation after cancellation must fail with continuation_closed, got ' . wp_json_encode($uActivation));
dzn_pia_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}enrolments WHERE id=%d", $uEnrolmentId)) !== 'current',
    'a closed continuation must never activate the Enrolment');
dzn_pia_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", $uEnrolmentId)) === 0,
    'a closed continuation must never create a Term');
$uPrep = $repository->preparationByBooking((int) $uBooking['request']);
dzn_pia_assert($uPrep !== null && (string) $uPrep->state === 'exception' && (string) $uPrep->exception_code === 'continuation_closed',
    'the failed activation must leave an honest continuation_closed exception');

// Z. ORP-FIN-006: interrupted partial activation + cancellation on a second connection.
$fin006StartChild = function (array $env) use ($actor): array {
    $merged = getenv();
    if (!is_array($merged)) $merged = array();
    $merged = array_merge($merged, array(
        'DZN_BOOKING_RACE' => 'authority',
        'DZN_WP_ROOT' => ABSPATH,
        'DZN_BOOKING_RACE_ACTOR' => (string) $actor,
    ), $env);
    $proc = proc_open(array(PHP_BINARY, __DIR__ . '/post-intro-booking-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $merged);
    dzn_pia_assert(is_resource($proc), 'FIN-006 race child must start');
    return array('proc' => $proc, 'pipes' => $pipes);
};
$fin006FinishChild = function (array $child): array {
    $stdout = (string) stream_get_contents($child['pipes'][1]);
    $stderr = (string) stream_get_contents($child['pipes'][2]);
    fclose($child['pipes'][1]);
    fclose($child['pipes'][2]);
    $exit = proc_close($child['proc']);
    return array('exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'result' => json_decode($stdout, true));
};
$fin006Fixture = function (string $label, int $hoursAgo, string $wallTime) use ($booking, $preparations, $repository, $awaitPreparation, $continuePrepared, $payments, $teacherUser, $teacherId, $wpdb, $p, $actor, $suffix): array {
    $b = $booking($label, $hoursAgo, $wallTime);
    wp_set_current_user($teacherUser);
    $preparations->recordTeacherOutcome($b['confirmation'], $teacherId, 'delivered', 'Synthetic ' . $label . ' delivery');
    $prep = $awaitPreparation(static fn () => $repository->preparationByBooking((int) $b['request']));
    dzn_pia_assert($prep !== null && (string) $prep->state === 'prepared', $label . ': preparation required');
    wp_set_current_user((int) $b['principal']);
    $action = $continuePrepared((string) $prep->uid, (int) $b['principal']);
    dzn_pia_assert(in_array($action['state'], array('checkout_pending', 'payment_received'), true), $label . ': continuation offer required');
    $prep = $repository->preparationByBooking((int) $b['request']);
    $offer = $repository->offer((int) $prep->offer_id);
    $obligations = $repository->obligationsForOffer((int) $prep->offer_id);
    dzn_pia_assert($offer !== null && count($obligations) === 1, $label . ': offer fixture required');
    wp_set_current_user($actor);
    $settled = $payments->ingest(array(
        'provider_key' => 'synthetic_provider', 'provider_mode' => 'live',
        'provider_reference' => 'post-intro-' . $label . '-paid-' . $suffix, 'evidence_kind' => 'success',
        'amount_minor' => (string) $obligations[0]->amount_minor, 'currency' => (string) $obligations[0]->currency,
        'obligation_reference' => (string) $offer->uid . ':1', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'),
        'evidence_channel' => 'provider_evidence', 'evidence_reference' => 'post-intro-' . $label . '-paid-evidence-' . $suffix, 'evidence_at' => gmdate('Y-m-d H:i:s'),
    ), dzn_pia_key($label . '-paid'));
    dzn_pia_assert(($settled['processing_state'] ?? '') === 'accepted' && (int) ($settled['purchase_id'] ?? 0) > 0, $label . ': settlement required');
    $purchaseId = (int) $settled['purchase_id'];
    $prep = $repository->preparationByBooking((int) $b['request']);
    dzn_pia_assert($prep !== null && (string) $prep->state === 'payment_received', $label . ': preparation must be payment_received');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}post_intro_activation_jobs WHERE purchase_id=%d", $purchaseId));
    dzn_pia_assert($job !== null && (string) $job->state === 'queued', $label . ': queued activation job required');
    $confirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $b['confirmation']));
    dzn_pia_assert($confirmation !== null, $label . ': confirmation row required');
    return array('booking' => $b, 'prep' => $prep, 'offer' => $offer, 'obligations' => $obligations, 'purchase_id' => $purchaseId, 'job' => $job, 'confirmation' => $confirmation);
};
$fin006Counts = function (int $enrolmentId) use ($wpdb, $p): array {
    return array(
        'state' => (string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}enrolments WHERE id=%d", $enrolmentId)),
        'terms' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}terms WHERE enrolment_id=%d", $enrolmentId)),
        'lessons' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE enrolment_id=%d", $enrolmentId)),
        'assignments' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_assignments WHERE enrolment_id=%d", $enrolmentId)),
        'close_events' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}enrolment_lifecycle_events WHERE enrolment_id=%d AND to_state='closed'", $enrolmentId)),
        'close_commands' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}enrolment_lifecycle_commands WHERE enrolment_id=%d AND operation='close'", $enrolmentId)),
    );
};
$fin006OpenExceptions = function (int $offerId) use ($wpdb, $p): array {
    $rows = $wpdb->get_results($wpdb->prepare("SELECT reason_code,safe_detail FROM {$p}commercial_exceptions WHERE offer_id=%d AND state='open' ORDER BY id", $offerId));
    $summary = array();
    foreach ($rows ?: array() as $row) $summary[] = array('reason' => (string) $row->reason_code, 'detail' => (string) ($row->safe_detail ?? ''));
    return $summary;
};
$fin006WaitFile = function (string $file, string $label): void {
    $deadline = microtime(true) + 15.0;
    while (!is_file($file) && microtime(true) < $deadline) usleep(10000);
    dzn_pia_assert(is_file($file), 'FIN-006: timed out waiting for ' . $label);
};
$fin006WaitHook = function (array $child, string $file, string $label) use ($fin006FinishChild): void {
    $deadline = microtime(true) + 15.0;
    while (microtime(true) < $deadline) {
        if (is_file($file)) return;
        $status = proc_get_status($child['proc']);
        if (empty($status['running'])) {
            $finished = $fin006FinishChild($child);
            dzn_pia_assert(false, 'FIN-006: ' . $label . ' child exited before the hook: ' . wp_json_encode($finished));
        }
        usleep(10000);
    }
    dzn_pia_assert(false, 'FIN-006: timed out waiting for ' . $label);
};

// Z1: activation is interrupted (abrupt exit) after the Enrolment activation commit while it
// still holds the Student booking lock. A second connection starts cancellation and blocks on the
// lock; when the worker connection dies the lock releases and cancellation must reconcile the
// provably partial Enrolment (current with no Term/Assignment/Lesson) through the canonical
// authority while preserving the Finance exception.
$z1 = $fin006Fixture('fin006-enrolment', 130, '08:30:00');
$z1EnrolmentId = (int) $z1['prep']->enrolment_id;
$z1Dir = rtrim(sys_get_temp_dir(), '/') . '/dzn-fin006-z1-' . bin2hex(random_bytes(5));
if (!mkdir($z1Dir, 0700, true) && !is_dir($z1Dir)) throw new RuntimeException('FIN-006 Z1 temp directory unavailable');
$z1Hook = $z1Dir . '/hook';
$z1Release = $z1Dir . '/release';
$z1CancelStarted = $z1Dir . '/cancel-started';
$z1Worker = $fin006StartChild(array(
    'DZN_BOOKING_RACE_ACTION' => 'activate_interrupt',
    'DZN_BOOKING_RACE_JOB' => (string) (int) $z1['job']->id,
    'DZN_BOOKING_RACE_INTERRUPT_HOOK' => 'dzn_post_intro_enrolment_activation_committed',
    'DZN_BOOKING_RACE_HOOK_MARKER' => $z1Hook,
    'DZN_BOOKING_RACE_RELEASE' => $z1Release,
));
$fin006WaitHook($z1Worker, $z1Hook, 'Z1 enrolment activation commit');
$z1CancelKey = 'post-intro-z1-cancel-' . $suffix;
$z1Cancel = $fin006StartChild(array(
    'DZN_BOOKING_RACE_ACTION' => 'cancel',
    'DZN_BOOKING_RACE_REQUEST' => (string) (int) $z1['booking']['request'],
    'DZN_BOOKING_RACE_CANCEL_KEY' => $z1CancelKey,
    'DZN_BOOKING_RACE_CANCEL_REASON' => 'operational_change',
    'DZN_BOOKING_RACE_CONFIRMATION_ID' => (string) (int) $z1['confirmation']->id,
    'DZN_BOOKING_RACE_CONFIRMATION_VERSION' => (string) (int) $z1['confirmation']->version,
    'DZN_BOOKING_RACE_STARTED' => $z1CancelStarted,
));
$fin006WaitFile($z1CancelStarted, 'Z1 cancellation child start');
usleep(500000);
$z1CancelStatus = proc_get_status($z1Cancel['proc']);
dzn_pia_assert(!empty($z1CancelStatus['running']), 'FIN-006 Z1: cancellation must wait on the Student booking lock held by the interrupted worker');
file_put_contents($z1Release, 'release');
$z1WorkerResult = $fin006FinishChild($z1Worker);
dzn_pia_assert($z1WorkerResult['exit'] === 99, 'FIN-006 Z1: interrupted activation must exit abruptly after the commit; got ' . wp_json_encode($z1WorkerResult));
$z1CancelResult = $fin006FinishChild($z1Cancel);
dzn_pia_assert($z1CancelResult['exit'] === 0 && is_array($z1CancelResult['result']) && !empty($z1CancelResult['result']['ok'])
    && (($z1CancelResult['result']['result']['state'] ?? '') === 'cancelled'),
    'FIN-006 Z1: cancellation on the second connection must complete: ' . wp_json_encode($z1CancelResult));
$z1Counts = $fin006Counts($z1EnrolmentId);
dzn_pia_assert($z1Counts['state'] === 'closed' && $z1Counts['terms'] === 0 && $z1Counts['lessons'] === 0 && $z1Counts['assignments'] === 0,
    'FIN-006 Z1: cancellation after interrupted activation must close the provably partial Enrolment without Terms/Lessons: ' . wp_json_encode($z1Counts));
dzn_pia_assert($z1Counts['close_events'] === 1 && $z1Counts['close_commands'] === 1,
    'FIN-006 Z1: the Enrolment close must be one canonical idempotent authority command: ' . wp_json_encode($z1Counts));
$z1Exceptions = $fin006OpenExceptions((int) $z1['offer']->id);
$z1Finance = array_values(array_filter($z1Exceptions, static fn (array $row): bool => $row['reason'] === 'booking_closed_after_payment'));
dzn_pia_assert(count($z1Finance) === 1 && str_contains($z1Finance[0]['detail'], 'partial_activation='),
    'FIN-006 Z1: the Finance exception must be preserved with partial-activation reconciliation evidence: ' . wp_json_encode($z1Exceptions));
wp_set_current_user($actor);
$z1Replay = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $z1['booking']['request'], 'admin', 'operational_change', $z1CancelKey,
    (int) $z1['confirmation']->id, (int) $z1['confirmation']->version
);
dzn_pia_assert(($z1Replay['state'] ?? '') === 'cancelled', 'FIN-006 Z1: cancellation replay must be idempotent');
$z1AfterReplay = $fin006Counts($z1EnrolmentId);
dzn_pia_assert($z1AfterReplay === $z1Counts, 'FIN-006 Z1: cancellation replay must not duplicate Enrolment close evidence');
$wpdb->update($p . 'post_intro_activation_jobs', array('lease_expires_at' => gmdate('Y-m-d H:i:s', time() - 60)), array('id' => (int) $z1['job']->id));
$z1Retry = PostIntroActivationWorker::runJob((int) $z1['job']->id);
dzn_pia_assert(($z1Retry['state'] ?? '') === 'failed' && ($z1Retry['last_error_code'] ?? '') === 'continuation_closed',
    'FIN-006 Z1: activation retry after cancellation must fail closed with continuation_closed: ' . wp_json_encode($z1Retry));
$z1AfterRetry = $fin006Counts($z1EnrolmentId);
dzn_pia_assert($z1AfterRetry === $z1Counts, 'FIN-006 Z1: activation retry must not duplicate or re-open the closed Enrolment: ' . wp_json_encode($z1AfterRetry));
dzn_pia_assert(count($fin006OpenExceptions((int) $z1['offer']->id)) === count($z1Exceptions),
    'FIN-006 Z1: retries must preserve exactly one Finance exception');
$z1PrepAfter = $repository->preparationByBooking((int) $z1['booking']['request']);
dzn_pia_assert($z1PrepAfter !== null && (string) $z1PrepAfter->state === 'exception' && (string) $z1PrepAfter->exception_code === 'continuation_closed',
    'FIN-006 Z1: activation retry must leave an honest continuation_closed preparation exception');

// Z2: interruption after the capacity handoff commit (active protected claim, no Term yet).
// Cancellation must release the claim through the canonical capacity authority and close the
// partially activated Enrolment in the same transaction.
$z2 = $fin006Fixture('fin006-handoff', 138, '10:05:00');
$z2EnrolmentId = (int) $z2['prep']->enrolment_id;
$z2EntitlementId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_entitlements WHERE purchase_id=%d", (int) $z2['purchase_id']));
dzn_pia_assert($z2EntitlementId > 0, 'FIN-006 Z2: entitlement fixture required');
$z2Dir = rtrim(sys_get_temp_dir(), '/') . '/dzn-fin006-z2-' . bin2hex(random_bytes(5));
if (!mkdir($z2Dir, 0700, true) && !is_dir($z2Dir)) throw new RuntimeException('FIN-006 Z2 temp directory unavailable');
$z2Hook = $z2Dir . '/hook';
$z2Worker = $fin006StartChild(array(
    'DZN_BOOKING_RACE_ACTION' => 'activate_interrupt',
    'DZN_BOOKING_RACE_JOB' => (string) (int) $z2['job']->id,
    'DZN_BOOKING_RACE_INTERRUPT_HOOK' => 'dzn_post_intro_capacity_handoff_committed',
    'DZN_BOOKING_RACE_HOOK_MARKER' => $z2Hook,
));
$z2WorkerResult = $fin006FinishChild($z2Worker);
dzn_pia_assert($z2WorkerResult['exit'] === 99 && is_file($z2Hook), 'FIN-006 Z2: interrupted handoff activation must exit abruptly after commit');
$z2Mid = $fin006Counts($z2EnrolmentId);
dzn_pia_assert($z2Mid['state'] === 'current' && $z2Mid['terms'] === 0 && $z2Mid['lessons'] === 0 && $z2Mid['assignments'] === 0,
    'FIN-006 Z2: fixture must be a current Enrolment with no academic artifacts: ' . wp_json_encode($z2Mid));
$z2Claim = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_capacity_claims WHERE entitlement_id=%d", $z2EntitlementId));
dzn_pia_assert($z2Claim !== null && (string) $z2Claim->state === 'active' && $z2Claim->term_id === null,
    'FIN-006 Z2: fixture must hold an active unbound capacity claim');
wp_set_current_user($actor);
$z2CancelKey = 'post-intro-z2-cancel-' . $suffix;
$z2Cancelled = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $z2['booking']['request'], 'admin', 'operational_change', $z2CancelKey,
    (int) $z2['confirmation']->id, (int) $z2['confirmation']->version
);
dzn_pia_assert(($z2Cancelled['state'] ?? '') === 'cancelled', 'FIN-006 Z2: cancellation failed');
$z2After = $fin006Counts($z2EnrolmentId);
dzn_pia_assert($z2After['state'] === 'closed' && $z2After['terms'] === 0 && $z2After['lessons'] === 0 && $z2After['assignments'] === 0 && $z2After['close_events'] === 1,
    'FIN-006 Z2: cancellation must close the partial Enrolment with no Terms/Lessons: ' . wp_json_encode($z2After));
$z2ClaimAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_capacity_claims WHERE entitlement_id=%d", $z2EntitlementId));
dzn_pia_assert($z2ClaimAfter !== null && (string) $z2ClaimAfter->state === 'released' && in_array((string) $z2ClaimAfter->release_reason_code, array('commitment_cancelled', 'commercial_resolution', 'payment_opportunity_lapsed'), true),
    'FIN-006 Z2: cancellation must release the partial active capacity claim through the canonical interval release');
$z2Protected = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_capacity_claim_intervals WHERE claim_id=%d AND state='protected'", (int) $z2Claim->id));
dzn_pia_assert($z2Protected === 0, 'FIN-006 Z2: released claim must leave no protected intervals');
$z2ReleaseCommands = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_commands WHERE operation='release_protected_capacity' AND claim_id=%d", (int) $z2Claim->id));
dzn_pia_assert($z2ReleaseCommands === 1, 'FIN-006 Z2: capacity release must be one canonical command');
$z2Finance = array_values(array_filter($fin006OpenExceptions((int) $z2['offer']->id), static fn (array $row): bool => $row['reason'] === 'booking_closed_after_payment'));
dzn_pia_assert(count($z2Finance) === 1 && str_contains($z2Finance[0]['detail'], 'partial_activation='),
    'FIN-006 Z2: Finance exception must be preserved with reconciliation evidence');

// Z3: partial activation already produced a canonical Term before interruption. Academic
// consequences are ambiguous, so cancellation must NOT silently close the Enrolment; it records
// a visible reconciliation exception and preserves the financial exception.
$z3 = $fin006Fixture('fin006-term', 142, '12:15:00');
$z3EnrolmentId = (int) $z3['prep']->enrolment_id;
$z3Dir = rtrim(sys_get_temp_dir(), '/') . '/dzn-fin006-z3-' . bin2hex(random_bytes(5));
if (!mkdir($z3Dir, 0700, true) && !is_dir($z3Dir)) throw new RuntimeException('FIN-006 Z3 temp directory unavailable');
$z3Hook = $z3Dir . '/hook';
$z3Worker = $fin006StartChild(array(
    'DZN_BOOKING_RACE_ACTION' => 'activate_interrupt',
    'DZN_BOOKING_RACE_JOB' => (string) (int) $z3['job']->id,
    'DZN_BOOKING_RACE_INTERRUPT_HOOK' => 'dzn_post_intro_term_funding_bound',
    'DZN_BOOKING_RACE_HOOK_MARKER' => $z3Hook,
));
$z3WorkerResult = $fin006FinishChild($z3Worker);
dzn_pia_assert($z3WorkerResult['exit'] === 99 && is_file($z3Hook), 'FIN-006 Z3: interrupted term-binding activation must exit abruptly after commit');
$z3Mid = $fin006Counts($z3EnrolmentId);
dzn_pia_assert($z3Mid['state'] === 'current' && $z3Mid['terms'] === 1 && $z3Mid['lessons'] === 0,
    'FIN-006 Z3: fixture must be a current Enrolment with a canonical Term and no Lessons: ' . wp_json_encode($z3Mid));
$z3CancelKey = 'post-intro-z3-cancel-' . $suffix;
wp_set_current_user($actor);
$z3Cancelled = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
    (int) $z3['booking']['request'], 'admin', 'operational_change', $z3CancelKey,
    (int) $z3['confirmation']->id, (int) $z3['confirmation']->version
);
dzn_pia_assert(($z3Cancelled['state'] ?? '') === 'cancelled', 'FIN-006 Z3: cancellation failed');
$z3After = $fin006Counts($z3EnrolmentId);
dzn_pia_assert($z3After['state'] === 'current' && $z3After['terms'] === 1 && $z3After['close_events'] === 0 && $z3After['close_commands'] === 0,
    'FIN-006 Z3: cancellation must not silently close an Enrolment whose academic consequences are ambiguous: ' . wp_json_encode($z3After));
$z3Exceptions = $fin006OpenExceptions((int) $z3['offer']->id);
$z3Finance = array_values(array_filter($z3Exceptions, static fn (array $row): bool => $row['reason'] === 'booking_closed_after_payment'));
$z3Ambiguous = array_values(array_filter($z3Exceptions, static fn (array $row): bool => $row['reason'] === 'partial_activation_reconciliation_required'));
dzn_pia_assert(count($z3Finance) === 1 && count($z3Ambiguous) === 1
    && str_contains($z3Ambiguous[0]['detail'], 'academic_records_present')
    && str_contains($z3Ambiguous[0]['detail'], 'terms=1'),
    'FIN-006 Z3: ambiguous partial activation must be visible in a distinct open reconciliation exception: ' . wp_json_encode($z3Exceptions));
$wpdb->update($p . 'post_intro_activation_jobs', array('lease_expires_at' => gmdate('Y-m-d H:i:s', time() - 60)), array('id' => (int) $z3['job']->id));
$z3Retry = PostIntroActivationWorker::runJob((int) $z3['job']->id);
dzn_pia_assert(($z3Retry['state'] ?? '') === 'failed' && ($z3Retry['last_error_code'] ?? '') === 'continuation_closed',
    'FIN-006 Z3: activation retry must fail closed with continuation_closed');
$z3AfterRetry = $fin006Counts($z3EnrolmentId);
dzn_pia_assert($z3AfterRetry === $z3After && count($fin006OpenExceptions((int) $z3['offer']->id)) === 2,
    'FIN-006 Z3: retries must not close the ambiguous Enrolment or duplicate exceptions');

$GLOBALS['dzn_pia_booking_fixture'] = $booking ?? null;
require __DIR__ . '/teacher-role-integrity-runtime.php';

echo "Post-intro enrolment automation runtime passed\n";
