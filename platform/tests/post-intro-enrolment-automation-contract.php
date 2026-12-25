<?php
/**
 * Source contract for the post-introductory enrolment automation.
 *
 * This guard is deliberately source-level: the full lifecycle is exercised in the disposable
 * WordPress runtime (platform/tests/post-intro-enrolment-automation-runtime.php), while this
 * contract prevents the durable invariants from silently disappearing during refactors.
 */
$root = dirname(__DIR__, 2);
$read = static function (string $path) use ($root): string {
    $full = $root . '/' . ltrim($path, '/');
    if (!is_readable($full)) throw new RuntimeException('missing file: ' . $path);
    return (string) file_get_contents($full);
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$contains = static function (string $haystack, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($haystack, $needle), $message . ': ' . $needle);
};

$migrator = $read('platform/src/Core/Infrastructure/Migration/Migrator.php');
$plugin = $read('platform/delnavazan-platform.php');
$preparation = $read('platform/src/Core/Application/PostIntroPreparationService.php');
$continuation = $read('platform/src/Core/Application/PostIntroContinuationService.php');
$continuationService = $read('platform/src/Core/Application/CanonicalContinuationService.php');
$validator = $read('platform/src/Core/Application/CanonicalContinuationValidator.php');
$activation = $read('platform/src/Core/Application/PostIntroActivationService.php');
$repository = $read('platform/src/Core/Infrastructure/Repository/PostIntroRepository.php');
$actor = $read('platform/src/Core/Application/PostIntroSystemActor.php');
$hook = $read('platform/src/Integrations/PostIntroSettlementHook.php');
$worker = $read('platform/src/Integrations/PostIntroActivationWorker.php');
$admin = $read('platform/src/Admin/Controller/PostIntroAdminController.php');
$studentRead = $read('platform/src/Portals/PostIntroStudentReadService.php');
$studentController = $read('platform/src/Portals/PostIntroContinuationController.php');
$teacherController = $read('platform/src/Portals/PostIntroTeacherOutcomeController.php');
$bookingValidation = $read('platform/src/Core/Application/BookingRequestValidationService.php');
$bookingForm = $read('theme/inc/booking.php');
$bookingJs = $read('theme/assets/js/booking.js');
$portalBridge = $read('theme/inc/platform-bridge.php');
$studentShell = $read('theme/template-parts/portal/shell.php');
$studentCard = $read('theme/template-parts/portal/post-intro.php');
// The continuation status copy has one owner in the theme so the shell notice and the card can
// never disagree; both files are the presentation surface for these codes.
$portalFunctions = $read('theme/inc/portal.php');
$studentStatusCopy = $studentCard . $portalFunctions;
$teacherCard = $read('theme/template-parts/teacher-portal/post-intro-outcomes.php');
$teacherHome = $read('theme/template-parts/teacher-portal/home.php');
$notificationWorker = $read('platform/src/Integrations/BookingStudentNotificationWorker.php');
$executionRule = $read('platform/src/Core/Application/PaymentExecution/PaymentExecutionRule.php');
$resume = $read('platform/src/Core/Application/PostIntroEnrolmentResumeService.php');
$academyCommands = $read('platform/src/Core/Application/AcademyIntroCommandService.php');
$commercialPattern = $read('platform/src/Core/Application/CommercialPatternService.php');
$commercialCapacity = $read('platform/src/Core/Infrastructure/Repository/CommercialCapacityRepository.php');

// 1. Additive migration and existing-data compatibility.
$assert(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '66'"), 'The current additive schema must be published');
$contains($migrator, array(
    '048_post_intro_enrolment_automation',
    "'adult_self_attested'",
    "adult_self_attested tinyint(1) NOT NULL DEFAULT 0",
    'booking_request_id bigint unsigned NULL',
    'ADD UNIQUE KEY booking_request_id(booking_request_id)',
    'post_intro_preparations',
    'post_intro_activation_jobs',
    'booking_request_intro_outcomes',
    'pattern_id',
    'teacher_notified_at',
    'student_action_at',
    'verify_post_intro_enrolment_automation_schema',
), 'post-intro migration invariant missing');
$assert(str_contains($migrator, "get_row(\"SHOW COLUMNS FROM {\$lessons} LIKE 'booking_request_id'\")"), 'Lesson provenance must be added only when absent');
$assert(str_contains($migrator, 'dbDelta(self::dbdelta_sql($sql))'), 'Schema 48 table creation must be idempotent');
$assert(str_contains($migrator, "ADD COLUMN adult_self_attested tinyint(1) NOT NULL DEFAULT 0"), 'adult attestation must be additive with a safe default');

// 1b. Recovery diagnostics migration 099: append-only attempts and the one-per-request occurrence
// attestation, both additive, alongside the 098 conflicted-hold column.
$contains($migrator, array(
    '099_post_intro_recovery_diagnostics',
    'install_post_intro_recovery_diagnostics',
    'verify_post_intro_recovery_diagnostics',
    'CREATE TABLE {$p}post_intro_recovery_attempts',
    'CREATE TABLE {$p}booking_request_intro_occurrence_attestations',
    'KEY request_time(booking_request_id,attempted_at)',
    'UNIQUE KEY booking_request_id(booking_request_id)',
    'correlation_id char(26) NOT NULL',
    'evidence_reference_digest char(64) NOT NULL',
    'conflict_detail varchar(500)',
), 'recovery diagnostics migration invariant missing');

// 2. Booking intake self-attestation is explicit, backward compatible, and never inferred.
$contains($bookingForm, array('data-adult-attested', 'required'), 'booking form must require the adult self-attestation');
$assert(str_contains($bookingJs, 'adult_self_attested: Boolean('), 'booking submission must send the attestation');
$contains($bookingValidation, array("'adult_self_attested'", 'FILTER_VALIDATE_BOOLEAN', "'adult_self_attested' => \$adultAttested ? 1 : 0"), 'backend must accept and persist a boolean attestation');
$assert(!str_contains($bookingValidation, 'date_of_birth'), 'the automation must not invent a date-of-birth field');

// 3. The preparation sequence reuses every canonical authority and checkpoints each step.
$contains($preparation, array(
    'PostIntroSystemActor::run',
    'new LessonService())->create',
    "'lesson_type' => 'introductory'",
    "'course_id' => \$introCourseId",
    "'ongoing_course_id' => (int) \$course->id",
    "'booking_request_id' => \$bookingId",
    'recordConfirmedBookingOccurrence',
    'completeIntroductory',
    'recordFirstRegularSlot',
    "'authority_basis' => 'confirmed_booking_recurrence'",
    "'reason_code' => 'confirmed_booking_weekly_slot'",
    'new CoordinationCaseService())->open',
    "'confirmed_booking'",
    'recordConfirmedBookingAcceptance',
    "'confirmed_booking_teacher_acceptance'",
    'new ProposalService())->issueInitial',
    "'post_intro_invitation'",
), 'preparation must reuse the canonical authorities');
$assert(str_contains($repository, 'canonical_continuation_slot_authorities'), 'the preparation must read the persisted slot authority');
$assert(str_contains($preparation, 'assertSlotAvailable') && str_contains($preparation, "'teacher_unavailable'"), 'the committed slot must be covered by published Teacher availability');
$assert(str_contains($preparation, 'ELIGIBLE_FROM') && str_contains($preparation, 'intro_outcome_outside_window'), 'historical intros must not enter the automation queue');
$assert(str_contains($preparation, 'ManualAttendanceWindowRule::open') && str_contains($preparation, 'manual_attendance_window_expired'), 'a Teacher-owned intro outcome must be bounded by the seven-day manual window');
$assert(str_contains($repository, 'ManualAttendanceWindowRule::DAYS') && str_contains($repository, 'recentRecordedOutcomesForTeacher'), 'the Teacher queue must respect the window and expose recently recorded outcomes');
$outcomeController = $read('platform/src/Portals/PostIntroTeacherOutcomeController.php');
$outcomeTemplate = $read('theme/template-parts/teacher-portal/post-intro-outcomes.php');
$assert(str_contains($outcomeController, 'window_expired') && str_contains($outcomeTemplate, "'window_expired'"), 'an expired Teacher outcome must return and explain the bounded-window status');
$assert(str_contains($repository, 'activePatternForAnyTeacher') && str_contains($continuation, 'commercial_pattern_teacher_conflict'), 'a pattern for another Teacher must fail closed');
$assert(str_contains($continuationService, 'assertOngoingCourse') && str_contains($continuationService, 'ongoing_course_instrument_conflict'), 'the ongoing Course must be validated against the intro Course instrument');
$assert(str_contains($continuationService, 'DECISION_TEACHER_UNSUITABLE,$now,$actor,$ongoingCourseId'), 'the Teacher match-exception path must pass the ongoing Course to openCase');
$assert(str_contains($validator, '$lesson->course_id===(int)$case->course_id') && str_contains($validator, "'standard'"), 'the continuation case must carry the ongoing standard Course while the Lesson keeps the intro Course');
$assert(str_contains($worker, 'post_intro_job_lease_lost'), 'job release must be fenced by the lease token');
$assert(str_contains($repository, 'function requeueJob') && str_contains($repository, "state IN ('failed','retryable') AND lease_token_digest IS NULL"), 'admin requeue must not clear a live worker lease');
$assert(str_contains($preparation, 'standardCoursesForInstrument'), 'the ongoing Course must be resolved from the instrument');
$assert(str_contains($preparation, 'count($courses) !== 1'), 'ambiguous standard Courses must fail closed');
$assert(str_contains($preparation, "candidate->format('Y-m-d H:i:s')"), 'DST spring-forward wall clocks must fail closed instead of shifting');
$assert(str_contains($preparation, 'RegionalPricingRule::regionForCountry') && str_contains($preparation, 'commercial_price_unresolved'), 'an unsupported country must resolve the shared USD default and a missing price for that region must fail closed');
$assert(str_contains($preparation, 'teacher_not_eligible_for_standard_course'), 'Teacher eligibility must be re-proved');
$assert(str_contains($preparation, "'state' => 'exception'"), 'preparation failures must become an explicit exception state');
$assert(str_contains($preparation, 'intro_student_no_show') && str_contains($preparation, 'intro_cancelled'), 'no-show and cancellation must never invite continuation');
$assert(str_contains($preparation, 'self::OUTCOME_DELIVERED'), 'only a delivered outcome may continue');
$assert(!str_contains($preparation, 'EU_COUNTRIES') && !str_contains($preparation, 'commercial_region_unresolved'), 'post-intro finance must not keep a second country-to-region table or reject an unmapped country');
$assert(str_contains($preparation, 'get_current_user_id()') && str_contains($preparation, "'teacher_portal', \$recordedBy"), 'teacher outcomes must audit the authenticated WordPress actor');
$assert(str_contains($preparation, 'intro_outcome_already_recorded') && str_contains($preparation, '$prepared = $this->prepare((int) $existing->id)'), 'replaying an existing outcome must resume preparation without silently changing it');
$assert(str_contains($preparation, "SOURCE_CORRECTION = 'admin_correction'") && str_contains($preparation, 'public function correctOutcome(') && str_contains($preparation, "'booking_request.intro_outcome_corrected'") && str_contains($preparation, 'intro_correction_outside_scope') && str_contains($preparation, 'withdrawIntroLesson'), 'a wrongly recorded delivered outcome must be correctable only inside the audited, pre-continuation boundary');
$assert(str_contains($preparation, 'assertCorrectionScope') && str_contains($preparation, 'enrolment_id') && str_contains($preparation, 'continuation_case_id') && str_contains($preparation, 'correctOutcome((int) $existing->id, self::OUTCOME_DELIVERED, $outcome'), 'correction must refuse any preparation that already produced commercial or Enrolment relations and may replace only a delivered outcome');

// 4. The Student action is owned by the Student and uses the existing commercial/checkout seam.
$contains($continuation, array(
    'PortalPrincipalResolver',
    "resolve('student')",
    '(int) $preparation->student_id !== $studentId',
    "'Unauthorized'",
    'adult_attestation_required',
    'guardian_required',
    'StudentAcceptanceAuthorityService',
    'ProposalAcceptanceService',
    'FinalAcceptanceService',
    'EnrolmentConversionService',
    'continueWithTeacher',
    "'ongoing_course_id' => (int) \$preparation->standard_course_id",
    'CommercialPatternService',
    'CommercialOfferService',
    'StudentCheckoutInitiationService',
    "'obligation_uid' => (string) \$first->uid",
), 'the Student continuation action must preserve ownership and reuse canonical services');
$assert(str_contains($continuation, 'post-intro-provisional-') && str_contains($continuation, 'post-intro-final-') && str_contains($continuation, 'post-intro-conversion-') && str_contains($continuation, 'post-intro-continuation-') && str_contains($continuation, 'post-intro-pattern-') && str_contains($continuation, 'post-intro-offer-'), 'every command must use a deterministic idempotency key');

// 4b. The continuation may only commit the resolved standard Course (ENR11 regression).
$courseGuard = $read('platform/src/Core/Application/PostIntroCourseContinuity.php');
$operatorCopy = $read('platform/src/Admin/OperatorRefusalCopy.php');
$contains($courseGuard, array(
    "CONFLICT = 'continuation_course_conflict'",
    'public static function assertAligned',
), 'the shared Course continuity guard must exist');
$assert(str_contains($preparation, 'PostIntroCourseContinuity::assertAligned'), 'preparation must refuse a reused proposal captured for another Course');
$assert(substr_count($continuation, 'PostIntroCourseContinuity::assertAligned') >= 4, 'both continuation routes must refuse a mismatched arrangement and enrolment before an offer or Checkout');
$assert(str_contains($activation, 'PostIntroCourseContinuity::assertAligned'), 'activation must refuse a mismatched enrolment or offer before mutating');
$assert(str_contains($operatorCopy, "'continuation_course_conflict'"), 'the operator must receive a sentence for a Course continuity refusal');
$assert(str_contains($continuation, "state' => 'expired'") && str_contains($continuation, 'continuation_reservation_expired'), 'expired holds must become an explicit terminal state');
$assert(str_contains($continuation, 'patternForSlotAuthority') && str_contains($continuation, 'assertPatternIdentity'), 'only the pattern created from this slot authority may be reused');
$assert(str_contains($continuation, 'reservationForCase') && str_contains($continuation, 'existingReservation'), 'a replayed case must recover its durable reservation');
$assert(str_contains($continuation, 'claimStudentActionAt') && str_contains($continuation, 'concurrentReplay'), 'Student commands must use one durable action instant and not poison the invitation');
$assert(str_contains($continuation, "'post_intro_retryable'") && str_contains($studentController, "'post_intro_retryable'"), 'A pre-payment transient failure must leave the Student invitation retryable.');
$assert(!str_contains($continuation, "'prepared', 'checkout_pending', 'exception'"), 'an exception preparation must require admin retry before the Student action');
$assert(str_contains($continuation, 'applyPromotion') && str_contains($continuation, 'promotionFailureStatus'), 'the term payment step must apply a Student code through the canonical promotion authority');
$assert(strpos($continuation, 'applyPromotion') < strpos($continuation, 'new StudentCheckoutInitiationService()'), 'a code must be applied before any hosted Checkout session is created');
foreach (array('post_intro_promotion_invalid', 'post_intro_promotion_already_applied', 'post_intro_promotion_offer_closed', 'post_intro_promotion_rate_limited', 'post_intro_promotion_unavailable') as $promotionStatus) {
    $assert(str_contains($continuation, $promotionStatus) && str_contains($studentController, $promotionStatus), 'every controlled promotion refusal must reach the portal as a safe status: ' . $promotionStatus);
}
$assert(!str_contains($studentController, 'error_log') && !str_contains($studentController, 'var_dump'), 'a Student promotion code must never be logged');
$assert(str_contains($studentController, "'promotion_code'") && str_contains($studentController, 'sanitize_text_field') && str_contains($studentController, '0, 64'), 'the Student action must accept only a bounded, sanitised code');
$assert(str_contains($repository, 'r.privacy_erased_at IS NULL') && str_contains($preparation, 'privacy_erased_at'), 'privacy-erased bookings must not surface a Student invitation');
$assert(str_contains($continuation, "== 'unavailable'") && str_contains($continuation, 'checkout_temporarily_unavailable'), 'explicit checkout unavailability must not be reported as pending');
$assert(!str_contains($continuation, 'date_of_birth'), 'the Student action must not invent demographic authority');

// 5. Settlement enqueues exactly one durable job inside the verified transaction.
$contains($hook, array(
    "'dzn_phase_2a2r1_after_settlement'",
    'preparationByOffer',
    'activeJobForPurchase',
    'insertJob',
    "'state' => 'queued'",
    "'state' => 'payment_received'",
), 'settlement must enqueue a durable activation job');
$assert(str_contains($hook, 'throw $error'), 'job persistence failure must roll back settlement rather than lose the activation path');
$assert(str_contains($plugin, 'PostIntroSettlementHook::register()'), 'settlement hook must be registered');

// 6. Activation, retry, lease and idempotency.
$contains($activation, array(
    'PostIntroSystemActor::run',
    'CanonicalEnrolmentLifecycleService',
    "'authorised'",
    'handoffFromEntitlement',
    'bindEntitlementToTerm',
    'CanonicalTermAuthorityService',
    'assignInitial',
    'intervalsFor',
    'createStandard',
    'schedule(',
    'projectCalendarEvent',
    'GoogleCalendarProjectionService',
    "'post-intro-enrolment-activate-' . \$uid",
    "'post-intro-handoff-' . \$uid",
    "'post-intro-term-bind-' . \$uid",
    "'post-intro-term-activate-' . \$uid",
    "'post-intro-assignment-' . \$uid",
    "'post-intro-lesson-' . \$uid",
    "'post-intro-schedule-' . \$uid",
    "'post-intro-calendar-' . \$uid",
), 'activation must be replay-safe and canonical');
$assert(str_contains($activation, "if ((string) \$mapping->projection_state !== 'pending') return;"), 'a verified projection must not be dispatched twice');
$assert(str_contains($activation, "'continuation_closed'") && str_contains($activation, "'continuation_reservation_expired'") && str_contains($activation, 'paymentOccurredAt('), 'activation must refuse a closed or lapsed continuation before mutating the Enrolment graph');
$cancellation = $read('platform/src/Core/Application/PostIntroCancellationService.php');
$commercialPayment = $read('platform/src/Core/Application/CommercialPaymentService.php');
$commercialRule = $read('platform/src/Core/Application/CommercialRule.php');
$assert(str_contains($cancellation, 'closeForCancelledBookingWithinTransaction(') && str_contains($cancellation, 'expireWithinTransaction(') && str_contains($cancellation, 'closeActiveCheckoutSessions(') && str_contains($cancellation, "'booking_closed_after_payment'"), 'booking cancellation must retire unpaid offers/checkout and route accepted payments to finance');
$assert(str_contains($commercialPayment, "'payment_after_booking_closure'") && str_contains($commercialRule, "'payment_after_booking_closure'") && str_contains($commercialRule, "'booking_closed_after_payment'") && str_contains($hook, "'payment_after_booking_closure'"), 'late continuation payments must be rejected as finance-visible exceptions');
$assert(str_contains($activation, 'stableEvidenceAt') && str_contains($activation, "evidence_at' => \$evidenceAt"), 'activation retries must reuse a stable evidence timestamp');
$assert(str_contains($activation, 'accepted_at') && str_contains($repository, 'commercial_purchases'), 'activation must use the immutable purchase acceptance instant');
$assert(str_contains($worker, 'attempt_count=attempt_count+1') || str_contains($repository, 'attempt_count=attempt_count+1'), 'a reclaimed lease must count as an attempt');
$assert(str_contains($activation, 'patternForSlotAuthority') && str_contains($activation, 'commercial_pattern_conflict'), 'activation must resolve the exact slot-authority pattern');
$assert(!str_contains($activation, 'meet.google.com') && !str_contains($activation, 'join_uri_reference' . ' = '), 'activation must never fabricate a Meet URL');
$assert(str_contains($activation, 'provider_connection_required') || str_contains($activation, "projectCalendarEvent"), 'provider projection must go through the provider authority');
$contains($worker, array(
    'claimJob',
    "hash('sha256'",
    'MAX_ATTEMPTS',
    'retryable',
    'failed',
    'completed',
    'PostIntroActivationService',
), 'the worker must be leased and retry safe');
$assert(str_contains($worker, "releaseJob((int) \$job->id, 'completed'"), 'successful activation must close the job');

// 7. Retryable provider/notification failures never fabricate canonical truth.
$assert(str_contains($worker, "str_starts_with(\$message, 'provider_')"), 'provider failures must be retried');
$assert(str_contains($worker, "'teacher_notification_failed'"), 'notification failure must be retried');
$assert(str_contains($worker, "state' => 'exception'"), 'non-retryable failures must become an explicit exception');

// 8. Least-privilege automation principal.
$contains($actor, array(
    "'dzn_manage_booking_request_coordination'",
    "'dzn_manage_teacher_availability_assent'",
    "'dzn_issue_booking_request_proposals'",
    "'dzn_convert_service_arrangements_to_enrolments'",
    "'dzn_manage_canonical_enrolment_lifecycle'",
    "'dzn_manage_commercial_capacity'",
    "'dzn_issue_commercial_offers'",
    "'dzn_bind_commercial_term_funding'",
    "'dzn_manage_canonical_terms'",
    "'dzn_manage_teacher_assignments'",
    "'dzn_manage_canonical_lessons'",
    "'dzn_manage_canonical_lesson_schedules'",
    "'dzn_manage_provider_integrations'",
    'wp_set_current_user',
), 'the system actor must hold exactly the existing canonical capabilities');
$assert(str_contains($actor, 'ALLOWED_CAPABILITIES') && str_contains($actor, 'FORBIDDEN_CAPABILITIES'), 'the actor must publish an explicit capability allowlist and forbidden set');
$allowlistSource = substr($actor, (int) strpos($actor, 'public const CAPABILITIES'), (int) strpos($actor, 'public const FORBIDDEN_CAPABILITIES') - (int) strpos($actor, 'public const CAPABILITIES'));
$assert(!str_contains($allowlistSource, "'manage_options'"), 'the automation principal must not be an administrator');
$assert(!str_contains($allowlistSource, "'dzn_manage_post_intro_automation'"), 'the automation must not hold the administrative recovery capability');
$assert(!str_contains($allowlistSource, "'dzn_override_canonical_lesson_schedule_availability'"), 'the automation must not hold the schedule override capability');
// Runtime validation is read-only; only the explicit administrator entry point may provision.
$provisionStart = (int) strpos($actor, 'public static function provision(');
$runtimeActor = substr($actor, 0, $provisionStart);
$assert(!str_contains($runtimeActor, 'wp_insert_user') && !str_contains($runtimeActor, 'add_role(') && !str_contains($runtimeActor, 'update_option(self::USER_OPTION'), 'ordinary runtime must never provision or repair the actor');
$contains($actor, array(
    'post_intro_automation_unconfigured',
    'post_intro_automation_actor_role_invalid',
    'post_intro_automation_actor_direct_grant',
    'post_intro_automation_role_capability_invalid',
    'post_intro_automation_capability_missing',
    'post_intro_automation_capability_forbidden',
    'post_intro_automation_administrator_required',
    'post_intro_automation_identity_not_effective',
    'public static function provision(): int',
    'public static function bootstrap(): int',
    'requireAuthenticatedAdministrator',
    'requireCliBootstrapPrincipal',
    'isRealCliBootstrapContext',
    'get_current_user_id()',
    "current_user_can('manage_options')",
    "PHP_SAPI === 'cli'",
    "defined('WP_CLI')",
    "class_exists('WP_CLI', false)",
    "'manage_options'",
), 'the actor must fail closed on widened, directly granted or improperly configured identities and provision only explicitly');
$assert(!str_contains($actor, 'PROVISION_CHANNELS'), 'provisioning must not trust a caller-supplied channel label');
$assert(!str_contains($actor, 'function provision(int $administratorId'), 'provisioning must not trust a caller-supplied administrator ID');
$assert(!str_contains($actor, 'function bootstrap(int $administratorId'), 'bootstrap must not trust a caller-supplied administrator ID');

// 9. Student and Teacher portal projections expose no internal identifiers or raw errors.
$contains($studentRead, array(
    'preparationsForStudent',
    'studentCapacity',
    'action_url',
    'wp_create_nonce',
    'ادامهٔ کلاس با همین مدرس',
    'plan_options',
    'quote_token',
    'selected_plan_kind',
), 'the Student card must be read-only and actionable');
$assert(!str_contains($studentRead, 'exception_detail'), 'the Student projection must not expose raw exception detail');
$contains($studentCard, array('dzn_post_intro_continue', 'preparation_uid', 'adult_attested', 'پرداخت کامل ترم', 'two_instalments', 'instalments_opt_in'), 'the Student card must render the full-term default and explicit instalment opt-in');
$assert(str_contains($studentRead, "'promotion_eligible'") && str_contains($studentRead, "'promotion_applied'"), 'the Student card must expose the canonical code eligibility, not infer it in the browser');
$assert(str_contains($studentCard, 'name="promotion_code"') && str_contains($studentCard, 'promotion_eligible') && str_contains($studentCard, 'promotion_applied'), 'the term payment step must render the discount field it applies');
$assert(!str_contains($studentCard, 'name="amount_minor"') && !str_contains($studentCard, 'name="discount_minor"'), 'the Student card must never submit an amount or a discount');
foreach (array('post_intro_promotion_invalid', 'post_intro_promotion_already_applied', 'post_intro_promotion_offer_closed', 'post_intro_promotion_rate_limited', 'post_intro_promotion_unavailable') as $promotionStatus) {
    $assert(str_contains($studentStatusCopy, $promotionStatus), 'the Student card must explain a refused code: ' . $promotionStatus);
}
$contains($studentShell, array("dzn_theme_portal_component( 'post-intro'"), 'the Student shell must include the continuation card');
$contains($studentController, array('check_admin_referer', 'wp_redirect', 'safeStatus'), 'the Student action must verify the nonce and redirect safely');
$assert(str_contains($studentController, "checkout_temporarily_unavailable") && str_contains($studentController, "\$result['message']"), 'explicit checkout unavailability must reach the portal message');
$assert(str_contains($studentController, "home_url('/student-portal/?portal-view=payments')"), 'a refused continuation must return the Student to the payments screen, not the class list');
$assert(str_contains($studentShell, 'dzn_theme_post_intro_status_message()') && str_contains($studentShell, 'role="alert"'), 'the shared shell must render the continuation status above the class list');
$assert(str_contains($portalFunctions, 'function dzn_theme_post_intro_status_messages') && str_contains($portalFunctions, "'checkout_temporarily_unavailable'"), 'the continuation status copy must keep a single owner');
$assert(str_contains($continuation, "\$retryableStatus . ':' . \$reasonCode"), 'a retryable refusal must carry the rule that stopped it, never a bare retry');
$assert(str_contains($studentController, 'post_intro_code') && str_contains($studentController, 'sanitize_key(substr($message, strlen('), 'the controller must forward the refusal reference instead of discarding it');
$assert(str_contains($portalFunctions, 'function dzn_theme_post_intro_status_reference') && str_contains($studentShell, 'dzn_theme_post_intro_status_reference()'), 'the shell notice must show the refusal reference so a silent retry is diagnosable');
$assert(str_contains($continuation, "'legacy_review_required', 'source_integrity_conflict', 'source_not_final'"), 'a conversion that needs academy review must never be answered with a retry');
$assert(str_contains($studentController, "'post_intro_academy_review_required'") && str_contains($portalFunctions, "'post_intro_academy_review_required'"), 'the academy-review refusal must reach the Student with its own copy');
$contains($teacherCard, array('dzn_post_intro_outcome', 'delivered', 'student_no_show', 'teacher_cancelled'), 'the Teacher card must record the real outcome');
$contains($teacherHome, array("dzn_theme_teacher_portal_component( 'post-intro-outcomes'"), 'the Teacher portal must include the outcome control');
$contains($teacherController, array('resolve(\'teacher\')', 'recordTeacherOutcome'), 'the Teacher outcome must be Teacher-owned');
$contains($portalBridge, array("'post_intro_outcomes'", 'pendingOutcomeConfirmationsForTeacher'), 'the Teacher model must carry pending outcomes');
$contains($portalBridge, array("'post_intro'", '$post_intro'), 'the Student model must carry post-intro state');

// 10. Admin intervention is exception-only and capability-gated.
$contains($admin, array(
    "'dzn_manage_post_intro_automation'",
    'exceptionPreparations',
    'failedJobs',
    'pendingOutcomeConfirmations',
    'PostIntroAttentionReadService',
    'queue_activation',
    'Needs attention now',
    'retry_preparation',
    'retry_activation',
    'record_outcome',
    'check_admin_referer',
), 'the admin surface must be exception-only and nonce-protected');
$contains($admin, array(
    'record_continuation_override',
    'recordAdministratorAgreementOverride',
    "'dzn_manage_booking_request_coordination'",
    'intro_override_note_required',
    'Record attested override and retry',
    'continuation_override_recorded',
), 'the availability override must be an attested, capability-gated page action');
$assert(str_contains($migrator, "add_cap('dzn_manage_post_intro_automation')"), 'the admin exception capability must be installed');
$assert(str_contains($plugin, 'PostIntroAdminController::register()'), 'the admin exception surface must be registered');
$adminShell = $read('platform/src/Admin/Controller/AdminShellController.php');
$attendanceWorkspace = $read('platform/src/Admin/Controller/AttendanceWorkspaceController.php');
$assert(str_contains($adminShell, "'dzn-post-intro'") && str_contains($attendanceWorkspace, "'dzn-post-intro'") && str_contains($attendanceWorkspace, "'dzn_manage_post_intro_automation'"), 'the admin exception surface must remain discoverable through the consolidated Attendance & Post-intro workspace');

// 11. Notification delivery reuses the durable hand-off table and adds explicit kinds.
$contains($notificationWorker, array(
    "'post_intro_invitation'",
    "home_url('/student-portal/')",
), 'post-intro invitation email must reuse the durable notification worker');
$assert(!str_contains($notificationWorker, "notification_kind==='post_intro_activated'") && str_contains($notificationWorker, "'post_intro_activated'") && !str_contains($read('platform/src/Core/Application/PostIntroActivationService.php'), 'post_intro_activated'), 'the retired post-intro activation notice must never be delivered');
$assert(str_contains($repository, "insertNotificationIfMissing"), 'notification enqueue must be idempotent');

// 11b. Last-day post-intro feedback is separate from continuation and uses the durable queue.
$surveyWorker = $read('platform/src/Integrations/PostIntroSurveyWorker.php');
$surveyController = $read('platform/src/Portals/PostIntroSurveyController.php');
$feedbackRule = $read('platform/src/Core/Application/PostIntroFeedbackRule.php');
$feedbackService = $read('platform/src/Core/Application/PostIntroFeedbackService.php');
$feedbackRepository = $read('platform/src/Core/Infrastructure/Repository/PostIntroFeedbackRepository.php');
$catalogue = $read('platform/src/Integrations/Notifications/NotificationCatalogue.php');
$assert(str_contains($plugin, 'PostIntroSurveyWorker::register()') && str_contains($plugin, 'PostIntroSurveyController::register()'), 'the last-day follow-up worker and controller must be registered');
$contains($surveyWorker, array('CanonicalContinuationRule::expiresAt', 'NOTIFICATION_KIND', 'insertNotificationIfMissing', 'GRACE_SECONDS', 'eligibleForDispatch'), 'the follow-up must be bounded, durable and rechecked at dispatch');
$assert(!str_contains($surveyWorker, 'wp_mail') && !str_contains($surveyWorker, 'DelnavazanEmailRenderer'), 'the survey worker must not own a second email sender');
$contains($surveyController, array('check_admin_referer', 'PostIntroFeedbackService', 'dzn_post_intro_survey'), 'the survey must be nonce-protected and use the feedback service');
$assert(!str_contains($surveyController, 'stopContinuation') && !str_contains($surveyController, 'requestContact'), 'feedback submission must not call the continuation authority directly');
$contains($feedbackRule, array("'contact_me'", "'not_continuing'", "'feedback_only'", "'new'", "'contacted'", "'awaiting_response'", "'resolved'", "'closed'"), 'the feedback rule must separate continuation choices and follow-up states');
$contains($feedbackService, array('PostIntroFeedbackRule::CHOICE_FEEDBACK_ONLY', 'requestContact', 'requestDifferentTeacher', 'stopContinuation', 'attachWithRetry', 'continuationCaseForIntro'), 'only an explicit choice may reach the canonical continuation authority');
$contains($feedbackRepository, array('post_intro_feedback', 'preparation_id', 'feedback_version', 'updateFollowUp', 'attachDecision'), 'feedback persistence must be unique and versioned');
$contains($migrator, array('071_post_intro_feedback', 'install_post_intro_feedback', 'verify_post_intro_feedback_schema', 'post_intro_feedback'), 'the feedback store must have an additive migration');
$contains($notificationWorker, array('PostIntroSurveyWorker::NOTIFICATION_KIND', 'eligibleForDispatch', 'post_intro_survey'), 'the survey must use the existing durable notification dispatcher');
$contains($studentRead, array('survey_available', 'survey_action_url', 'survey_options', 'survey_choices', 'hold_expires_at', "'teacher_fit'", "'schedule'", "'price'", "'other'", 'feedbackRepository->byPreparation'), 'the Student read must expose the last-day survey only when eligible and unanswered');
$contains($studentCard, array('dzn_post_intro_survey', 'name="feedback_reason"', 'name="continuation_choice"', 'feedback_comment', 'survey_choices'), 'the portal must render reasons, an optional comment and a separate continuation choice');
$contains($catalogue, array("'post_intro.survey.student'", '{{survey_url}}', '{{hold_status_note}}', 'مدرس دیگری', 'زمان کلاس', 'هزینه'), 'the follow-up notification copy must offer the controlled reasons and never imply an expired hold is still reserved');
$contains($admin, array('PostIntroFeedbackRepository', 'update_feedback_followup', 'feedback_status', 'feedback_reason', 'Do not contact'), 'the admin surface must filter and update staff follow-up');
$assert(!str_contains($admin, 'recentDeclinedFeedback'), 'the obsolete declined-only feedback read must be removed');

// 12. No live execution or secret exposure.
$assert(str_contains($executionRule, 'LIVE_EXECUTION_PROVIDERS=array()') && str_contains($executionRule, 'PROVISIONABLE_PROVIDERS=array()'), 'live execution must stay closed');
$assert(!str_contains($activation, 'sk_live_') && !str_contains($continuation, 'sk_live_'), 'no live Stripe secret may appear');
$assert(!str_contains($admin, 'exception_detail') || str_contains($admin, 'esc_html'), 'admin detail must be escaped');

// 13. The runtime lifecycle test must exist and cover the required scenarios.
$runtime = $read('platform/tests/post-intro-enrolment-automation-runtime.php');
$contains($runtime, array(
    'DZN_POST_INTRO_RUNTIME_TEST',
    'delivered',
    'student_no_show',
    'teacher_cancelled',
    'duplicate',
    'concurrent',
    'payment',
    'expired',
    'provider',
    'cross_student',
    'post-intro-notification-admin-race-helper.php',
    '$raceKey',
    "'resend-same'",
    "'reminder-same'",
    "'resend-shared'",
    "'reminder-shared'",
    'hold_decision',
    'hold_payment',
    'payment_committed',
    'notification_action_idempotency_conflict',
), 'the runtime test must cover the required lifecycle, failure and notification-administration concurrency scenarios');
$runtimeHelper = $read('platform/tests/post-intro-notification-admin-race-helper.php');
$contains($runtimeHelper, array(
    'DZN_NOTIF_ADMIN_RACE',
    'wp-load.php',
    'PostIntroNotificationAdministrationService',
    'preparationByBooking($requestId, true)',
    'student_action_at',
    'commercial_purchases',
    'purchase_exists',
), 'the race helper must load the disposable WordPress runtime and exercise real service/DB locks');

// 14. Owner-executed agreements reuse the same preparation/payment/activation path.
$finalAcceptance = $read('platform/src/Core/Application/FinalAcceptanceService.php');
$agreement = $read('platform/src/Core/Application/AdministratorAgreementService.php');
$contains($preparation, array(
    'public function recordAdministrativeCompletion(',
    "'administrator_completion'",
    'Administrative completion:',
    'intro_booking_not_confirmed',
    'intro_outcome_already_recorded',
), 'administrative completion must be explicit, distinct from provider/Teacher evidence and idempotent');
$contains($finalAcceptance, array('public function acceptAttested(', "'administrator_attested'", 'accepting_wordpress_user_id', 'Attesting administrator does not exist'), 'the administrator-attested acceptance must record the administrator identity and keep the strict route intact');
$contains($continuation, array(
    'public function continueAsAdministrator(',
    'acceptAttested',
    'offline_paid',
    'payment_received',
    'ManualPaymentSettlementService',
    'post_intro_invitation_not_ready',
), 'the administrator continuation must reuse the normal offer, settlement and activation path');
$contains($agreement, array(
    'OUTCOME_INTRO',
    'OUTCOME_FULL_TERM',
    'recordAdministrativeCompletion',
    'continueAsAdministrator',
    'original_requested_time',
    'administrator_agreement_executed',
), 'the owner execution service must support Intro and Full term, preserve the original time and audit the administrator action');

// 15. An unpaid plan change is a supersession, never an edit: the hosted page is expired first,
// the frozen snapshot is replaced, and the Student's saved choice follows the new offer.
$commercialOffer = $read('platform/src/Core/Application/CommercialOfferService.php');
$checkoutPort = $read('platform/src/Core/Application/Checkout/CheckoutSessionPort.php');
$checkoutAdapter = $read('platform/src/Integrations/Payment/Stripe/StripeCheckoutAdapter.php');
$changeStart = strpos($commercialOffer, 'public function changePlan(');
$changeEnd = strpos($commercialOffer, 'public function withdraw(');
$assert(is_int($changeStart) && is_int($changeEnd) && $changeEnd > $changeStart, 'the unpaid plan-change service must exist');
$planChange = substr($commercialOffer, $changeStart, $changeEnd - $changeStart);
$contains($planChange, array(
    'purchaseByOffer(',
    "'change_plan'",
    "'superseded'",
    'expireCheckoutSessions(',
    'repointPostIntroOffer(',
    'retargetPostIntroPlan(',
    'INSTALMENT_DUE_DATE_POLICY',
    'plan_change_unavailable',
    'plan_choice_conflict',
), 'an unpaid plan change must prove no money was captured, expire the hosted page and supersede the snapshot');
$expireAt = strpos($planChange, 'expireCheckoutSessions(');
$supersedeAt = strpos($planChange, "'superseded'");
$assert(is_int($expireAt) && is_int($supersedeAt) && $expireAt < $supersedeAt, 'the hosted payment page must be closed before the old offer is superseded');
$contains($checkoutPort, array('public function expire('), 'the Checkout port must be able to expire a hosted Session');
$contains($checkoutAdapter, array('/expire', "'Idempotency-Key'=>'expire-'"), 'the Stripe adapter must expire the exact Session through its own idempotent endpoint');
$contains($continuation, array('assertPlanChangeable(', 'changePlan(', 'plan_change_unavailable'), 'the Student continuation must route an unpaid plan change through the commercial authority');
$contains($studentRead, array("'plan_changeable'", 'offerPlanOptions('), 'the Student read model must expose a changeable plan and both previews');
$contains($studentStatusCopy, array('plan_changeable', 'plan_change_unavailable'), 'the card must offer the switch and explain a refused one');
$contains($studentController, array('plan_change_unavailable'), 'the controller must not collapse a plan-change refusal into an unknown error');
$contains($studentShell, array('$payable_intro', "dzn_theme_portal_component( 'post-intro'"), 'the billing screen must render the pending registration plan chooser where the Student looks for it');
$contains($portalBridge, array('A pending post-intro payment is a bill too'), 'the billing model must carry the pending post-intro card');
$contains($preparation, array('RegionalPricingRule::supportsCountry(', '$repository->studentCountry('), 'an empty contact-snapshot country must fall back to the Student profile country before the USD default');
$contains($continuation, array('offerWindowLapsed(', 'releaseLapsedOffer(', "'reason_code' => 'offer_window_lapsed'"), 'a lapsed unpaid plan window must be expired and re-quoted, never re-offered as a plan that cannot be paid');
$contains($continuation, array("!in_array((string) \$existing->state, array('issued', 'accepted'), true)"), 'a re-adopted offer must be a live revision, never a lapsed or superseded row');
$contains($studentController, array("'continuation_reservation_expired' => 'post_intro_invitation_expired'"), 'a lapsed place hold must reach the Student as an actionable invitation-expired message, not an unknown error');
$contains($continuation, array("if (\$message === 'continuation_reservation_expired') {", "throw new \\InvalidArgumentException('post_intro_invitation_expired');"), 'a lapsed place hold must expire the preparation instead of staying retryable');

// 16. The paid-term activation diagnostic is read-only and exposes the exact protected-interval diff.
$recovery = $read('platform/src/Core/Application/PostIntroRecoveryService.php');
$contains($recovery, array(
    'CommercialCapacityRepository',
    "'schedule_diagnostic'",
    'private function scheduleDiagnostic',
    'private function buildScheduleDiagnostic',
    'private function diagnosticEvidenceAt',
    'claimsForTerm',
    'intervals(',
    'patternForSlotAuthority',
    'pattern(',
    'intervalsFor',
    'protected_interval_mismatch',
    'protected_interval_missing',
    'protected_interval_teacher_mismatch',
    'diagnostic_unavailable',
    'accepted_at',
    'created_at',
), 'the Inspect read must expose a protected-interval diff for a schedule refusal');
$diagStart = strpos($recovery, 'private function scheduleDiagnostic');
$diagEnd = strpos($recovery, 'private function actions');
$assert(is_int($diagStart) && is_int($diagEnd) && $diagEnd > $diagStart, 'the diagnostic must be a bounded region of the recovery read');
$diagRegion = substr($recovery, $diagStart, $diagEnd - $diagStart);
foreach (array('teacher_id', 'starts_at_utc', 'ends_at_utc', 'occupied_ends_at_utc', 'schedule_timezone', 'local_wall_date', 'local_wall_time') as $intervalField) {
    $assert(str_contains($diagRegion, "'" . $intervalField . "'"), 'the diagnostic must compare the exact protected-interval field: ' . $intervalField);
}
$assert(!str_contains($diagRegion, '->update(') && !str_contains($diagRegion, '->insert(') && !str_contains($diagRegion, '->delete(') && !str_contains($diagRegion, 'satisfyInterval') && !str_contains($diagRegion, 'requeue') && !str_contains($diagRegion, 'runJob'), 'the protected-interval diagnostic must be strictly read-only');
$contains($admin, array('Protected interval diff', "'schedule_diagnostic'"), 'the admin Inspect must render the protected-interval diff');
$assert(str_contains($activation, 'stableEvidenceAt') && str_contains($recovery, 'diagnosticEvidenceAt'), 'the diagnostic must reproduce the activation worker evidence anchor');

// 17. A paid term's canonical lesson sequence is deterministic: the activation loop passes its
// pattern sequence (the claim's expected_session) explicitly, so a lesson's canonical_sequence
// never diverges from the protected interval it must satisfy across partial retries or an
// out-of-band lesson.
$lessonAuthority = $read('platform/src/Core/Application/CanonicalLessonAuthorityService.php');
$assert(str_contains($lessonAuthority, 'createStandard(int $termId,int $expectedAssignment,array $evidence,string $key,?int $canonicalSequence=null'), 'the lesson authority must accept an explicit canonical sequence');
$assert(str_contains($lessonAuthority, '($canonicalSequence!==null&&$canonicalSequence>=1)?$canonicalSequence:count($lessons)+1'), 'an explicit canonical sequence must override the count-derived fallback');
$assert(str_contains($activation, ",\n                    \$sequence\n                );"), 'the activation loop must pass its sequence as the explicit canonical sequence');

// 18. A capacity/availability refusal carries a structured, single-line operator explanation next to
// its machine-readable code, without changing the code any existing catch site compares.
$capacityConflict = $read('platform/src/Core/Application/ContinuationCapacityConflictException.php');
$occupancyRead = $read('platform/src/Core/Application/CanonicalTeacherOccupancyReadService.php');
$commercialAuthority = $read('platform/src/Core/Application/CommercialCapacityAuthority.php');
$contains($capacityConflict, array(
    'final class ContinuationCapacityConflictException extends \InvalidArgumentException',
    'public function detail(): string',
    'mb_substr',
    'parent::__construct($code)',
), 'the structured conflict exception must extend InvalidArgumentException and expose a single-line detail');
$assert(str_contains($preparation, 'instanceof ContinuationCapacityConflictException') && str_contains($preparation, '$error->detail()'), 'the preparation must surface the structured conflict detail, not discard it');
$assert(str_contains($preparation, 'ContinuationCapacityConflictException') && str_contains($preparation, 'new ContinuationCapacityConflictException'), 'the slot-availability refusal must be raised through the structured exception');
$contains($occupancyRead, array("'kind'=>'booking_confirmation'", "'kind'=>'lesson'"), 'committed occupancy must carry the source kind so a conflict can be named');
$assert(str_contains($commercialAuthority, 'public static function conflictingClaims'), 'the commercial authority must expose the blocking interval rows, not only a count');
$contains($continuationService, array(
    'new ContinuationCapacityConflictException(\'teacher_slot_conflict\'',
    'function slotConflict(',
    'function slotLabel(',
    'function utcShort(',
    'conflictingClaims(',
    'continuation reservation #',
    'paid claim #',
    'confirmed intro booking #',
), 'the canonical continuation must name exactly what occupies a conflicted slot');
$assert(str_contains($continuationService, 'overlappingEffectiveReservations') && str_contains($continuationService, "'teacher_slot_conflict'"), 'the reservation capacity check must remain explicit');

// 19. A genuine slot clash keeps the promised anchor and the payment link, but defers activation
// until the occupant clears; a published-availability gap auto-creates the classes and notifies the
// Teacher. Neither changes the machine-readable code any existing catch site compares.
$rule = $read('platform/src/Core/Application/CanonicalContinuationRule.php');
$attention = $read('platform/src/Core/Application/PostIntroAttentionReadService.php');
$overridePolicy = $read('platform/src/Core/Application/IntroRecurringSlotOverridePolicy.php');
$lifecycle = $read('platform/src/Core/Application/IntroLessonLifecycleService.php');
$continuationRepository = $read('platform/src/Core/Infrastructure/Repository/CanonicalContinuationRepository.php');
$assert(str_contains($rule, "'active','expired','released','conflicted'"), 'a conflicted reservation state must exist without holding capacity');
$assert(str_contains($rule, 'public static function proceedsToOffer') && str_contains($rule, "\$state==='conflicted'"), 'a conflicted hold must still proceed to the offer while never counting as effective capacity');
$assert(str_contains($rule, "return \$state==='active'&&\$expiresAt>\$now"), 'capacityEffective must stay active-only so a conflicted hold blocks nothing');
$contains($continuationService, array(
    'conflict_detail',
    'function conflictDetail(',
    'public function resolveConflictedReservation(',
), 'the hold must record its conflict and expose a resolve path');
$assert(str_contains($continuationRepository, 'function resolveReservation') && str_contains($continuationRepository, "'conflict_detail'=>null"), 'resolving a conflicted hold must clear the conflict detail and re-activate it');
$assert(str_contains($continuation, 'proceedsToOffer') && str_contains($commercialOffer, 'proceedsToOffer'), 'both the Student and administrator continuation and the commercial offer must accept a conflicted hold');
$assert(str_contains($activation, 'post_intro_slot_unresolved'), 'activation must refuse to materialise classes while the weekly slot is still conflicted');
$assert(str_contains($worker, "'post_intro_slot_unresolved'"), 'an unresolved slot must leave the activation job retryable, not failed');
$assert(str_contains($repository, 'conflictedPreparations') && str_contains($repository, "res.state='conflicted'"), 'the repository must surface preparations waiting on a conflicted slot');
$contains($attention, array(
    "'slot_conflict'",
    'Continuation slot needs rescheduling',
    "'resolve_slot'",
    'conflictedPreparations',
), 'the Needs Attention inbox must name the slot conflict and its resolve action');
$assert(str_contains($admin, "'resolve_slot'") && str_contains($admin, 'resolveConflictedReservation'), 'the admin surface must offer the resolve-slot action');
$assert(str_contains($admin, "'slot_resolved'"), 'the admin surface must explain a resolved slot');
$assert(str_contains($overridePolicy, 'SYSTEM_BASIS') && str_contains($overridePolicy, "\$actor === 'system'"), 'the system must be able to attest an availability gap without a human');
$assert(str_contains($lifecycle, 'recordSystemAvailabilityOverride') && str_contains($lifecycle, "\$actorType === 'system' ? IntroRecurringSlotOverridePolicy::SYSTEM_BASIS"), 'the lifecycle must record a system-attested availability override');
$assert(str_contains($preparation, 'recordSystemAvailabilityOverride') && str_contains($preparation, "getMessage() !== 'teacher_unavailable'"), 'preparation must auto-accept a published-availability gap and only that gap');
$assert(str_contains($migrator, '098_post_intro_slot_conflict') && str_contains($migrator, 'conflict_detail varchar(500) NULL'), 'the conflicted hold must have an additive schema migration');
$assert(!str_contains($migrator, "'state','conflict_detail','rule_version'"), 'conflict_detail must be owned by migration 098, not the Phase-Q reservation whitelist (which runs before 098 on an upgrade)');

// 20. A non-code throw (a human-readable domain error) must stay diagnosable: the preparation must
// record the exception class and message rather than collapsing every non-code failure into the
// opaque generic sentence that hid the real blocker on the post-intro automation page.
$assert(str_contains($preparation, 'get_class($error)') && str_contains($preparation, 'mb_substr($detail, 0, 480)'), 'a non-code preparation failure must surface the exception class and message, not a generic redaction');

// 20b. A residual preparation whose booking request or outcome was deleted is orphan storage,
// never an actionable exception. Every attention/recent read resolves both source rows so the
// UI can never label it with a synthetic "Request N / Learner" row.
$assert(
    str_contains($repository, 'private function livePreparationJoinSql')
    && str_contains($repository, 'INNER JOIN {$this->p}booking_requests r ON r.id={$alias}.booking_request_id')
    && str_contains($repository, 'INNER JOIN {$this->p}booking_request_intro_outcomes o ON o.id={$alias}.outcome_id'),
    'attention reads must require a live booking request and intro outcome'
);
foreach (array('recentPreparations', 'exceptionPreparations', 'conflictedPreparations', 'failedJobs', 'paidPreparationsWithoutActivationJob') as $liveMethod) {
    $liveStart = strpos($repository, 'public function ' . $liveMethod . '(');
    $liveNext = is_int($liveStart) ? strpos($repository, 'public function ', $liveStart + 1) : false;
    $liveBody = is_int($liveStart) ? substr($repository, $liveStart, is_int($liveNext) ? $liveNext - $liveStart : strlen($repository)) : '';
    $assert(
        $liveBody !== '' && str_contains($liveBody, "livePreparationJoinSql('p')"),
        'the live preparation source guard must remain in ' . $liveMethod
    );
}

// 21. The recovery attempt history is append-only and read through one repository.
$contains($repository, array(
    'public function insertRecoveryAttempt(array $data): void',
    'post_intro_recovery_attempt_persistence_failed',
    'public function recoveryAttemptsForRequest(int $requestId, int $limit = 20): array',
    'public function recoveryAttemptsForPreparation(int $preparationId, int $limit = 20): array',
    'public function recoveryAttemptsByCorrelation(string $correlationId, int $limit = 50): array',
    'Append-only recovery attempt history; attempts are never updated or deleted.',
    'public function occurrenceAttestationForRequest(int $requestId): ?object',
    'public function insertOccurrenceAttestation(array $data): void',
    'intro_occurrence_attestation_persistence_failed',
    'public function firstRescheduleAuditForRequest(int $requestId): ?object',
    "aggregate_type='booking_request'",
    'booking_request.intro_rescheduled',
    'ORDER BY id ASC LIMIT 1',
), 'the recovery history and the occurrence evidence must live behind one repository');
$assert(substr_count($repository, 'post_intro_recovery_attempts') === 4, 'the attempts table must be touched exactly once per repository method (one insert, three reads)');
$assert(!str_contains($resume, 'post_intro_recovery_attempts') && !str_contains($admin, 'post_intro_recovery_attempts'), 'the resume engine and the admin surface must record attempts only through the repository');
$assert(str_contains($migrator, "'post_intro_recovery_attempts'=>array('uid','preparation_id'"), 'the verified attempt columns must stay enumerated in the migration');

// 22. The resume engine: six named steps, a closed action vocabulary, one connection-scoped lock
// and the settlement guard that never reopens a paid case.
$contains($resume, array(
    "public const STEP_INSPECT = 'inspect';",
    "public const STEP_PREPARATION = 'preparation';",
    "public const STEP_INVITATION = 'invitation';",
    "public const STEP_RESERVATION = 'reservation';",
    "public const STEP_CHECKOUT = 'checkout';",
    "public const STEP_ACTIVATION = 'activation';",
    'GET_LOCK',
    'dzn_post_intro_resume_',
    'post_intro_resume_lock_unavailable',
    'post_intro_resume_in_progress',
    'prepare_continuation',
    'retry_preparation',
    'repair_invitation',
    'resend_invitation',
    'resolve_slot',
    'reopen_payment_window',
    'close_stale_checkout',
    'resume_activation',
    "'actor_type' => 'administrator'",
    "'correlation_id' => \$correlationId",
    '$this->repository->insertRecoveryAttempt(array(',
), 'the resume engine must own its steps, actions, lock and audit append');
$assert(str_contains($resume, 'settlementsForCase') && str_contains($resume, 'dzn_commercial_obligation_settlements') && str_contains($resume, 'f.continuation_case_id=%d'), 'a verified settlement must always win over every window repair');
$assert(str_contains($resume, 'mb_substr($explanation, 0, 500)') && str_contains($resume, 'mb_substr($affected, 0, 1000)'), 'attempt explanations and references must stay inside their column bounds');

// 23. A delivered introduction locks its occurrence history; only the first regular class moves.
$assert(substr_count($lifecycle, 'intro_occurrence_history_locked') >= 2, 'the history lock must hold at the early guard and inside the reschedule transaction');
$assert(substr_count($lifecycle, 'booking_request_intro_outcomes') >= 2, 'both lock sites must check the recorded outcome table');
$contains($academyCommands, array(
    'public function moveFirstClass(',
    'moveFirstRegularSlot(',
    'post_intro.first_class_moved',
    'CanonicalLessonScheduleService',
    'agreed_replacement_slot',
    'CommercialPatternService())->reschedule(',
), 'move-first-class must reuse the continuation, schedule and pattern authorities');
$contains($commercialPattern, array(
    'public function reschedule(',
    "'operation'=>'reschedule_pattern'",
    'commercial_pattern_required',
    'commercial_pattern_claims_exist',
), 'pattern rescheduling must be an idempotent, claim-guarded in-place move');
$contains($continuationRepository, array(
    'public function moveReservation(',
    'Stale continuation reservation',
    'public function updateSlotAuthority(',
    "'reservation_version'=>\$expectedVersion+1",
), 'the reservation move must be version-guarded and in place');
$contains($commercialCapacity, array(
    'public function updatePattern(',
    'public function claimsForPattern(',
    "'pattern_version'=>\$expectedVersion+1",
), 'the pattern update must be version-guarded and in place');
$moveStart = (int) strpos($continuationService, 'public function moveFirstRegularSlot(');
$moveEnd = (int) strpos($continuationService, 'private function convergeExistingCase');
$assert($moveStart > 0 && $moveEnd > $moveStart, 'the in-place slot move must be a bounded command body');
$moveRegion = substr($continuationService, $moveStart, $moveEnd - $moveStart);
$contains($moveRegion, array(
    "'domain'=>'canonical_continuation_v1','operation'=>'move_first_regular_slot'",
    'continuation_case_missing',
    'continuation_not_active',
    'first_regular_slot_authority_required',
    'continuation_reservation_required',
    'continuation_reopen_not_eligible',
    'first_regular_slot_not_after_introduction',
    'first_regular_slot_not_future',
    'continuation_slot_wall_date_required',
    'continuation_slot_wall_time_required',
    'confirmed_booking_recurrence',
    'conflict_detail',
    'conflictingClaims(',
    'overlappingEffectiveReservations',
    'ensureAndLockTeacherRoot',
    'slotConflict(',
    'moveReservation(',
    'updateSlotAuthority(',
    'rescheduled_agreement',
), 'the in-place slot move must keep every guard and the capacity re-check inside its own command');

// 24. The historical occurrence is reconstructed from attested or audited evidence, never guessed.
$contains($academyCommands, array(
    'public function attestIntroOccurrence(',
    'intro_occurrence_attestation_date_required',
    'intro_occurrence_attestation_time_required',
    'intro_occurrence_attestation_outcome_required',
    'intro_occurrence_attestation_out_of_order',
    'intro_occurrence_attestation_time_invalid',
    'intro_occurrence_attestation_audit_failed',
    'post_intro.occurrence_attested',
    '(new PostIntroPreparationService())->prepare((int) $outcome->id);',
    '$endsAtUtc = (string) $outcome->occurred_at;',
), 'attestation must freeze the recorded outcome end and restart preparation');
$assert(str_contains($repository, 'booking_request_intro_occurrence_attestations'), 'the attestation must be persisted through the repository');
$contains($preparation, array(
    'private function historicalOccurrence(',
    '$this->historicalOccurrence(',
    'occurrenceAttestationForRequest(',
    'firstRescheduleAuditForRequest(',
    'historical_occurrence_evidence_missing',
    '$outcome->occurred_at === $confirmation->ends_at_utc',
    'previous_starts_at_utc',
    'private function wallFactsFor(',
), 'the historical occurrence must prefer confirmation facts, then the attestation, then the reschedule audit');

echo "Post-intro enrolment automation contract passed.\n";
