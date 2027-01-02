<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\View\EnrolmentWorkspaceView;
use Delnavazan\Platform\Core\Application\AcademyClassCommandService;
use Delnavazan\Platform\Core\Application\AdministratorAgreementService;
use Delnavazan\Platform\Core\Application\AdministratorBookingMatchService;
use Delnavazan\Platform\Core\Application\AdministratorIntroBookingService;
use Delnavazan\Platform\Core\Application\BookingNotificationRecoveryService;
use Delnavazan\Platform\Core\Application\BookingAllocationService;
use Delnavazan\Platform\Core\Application\BookingTeacherResponseService;
use Delnavazan\Platform\Core\Application\BookingRequestMatchAssessmentService;
use Delnavazan\Platform\Core\Application\BookingRequestPrivacyService;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService;
use Delnavazan\Platform\Core\Application\CanonicalEnrolmentLifecycleService;
use Delnavazan\Platform\Core\Application\CanonicalLessonAuthorityService;
use Delnavazan\Platform\Core\Application\CanonicalLessonDeliveryService;
use Delnavazan\Platform\Core\Application\CanonicalLessonScheduleReadService;
use Delnavazan\Platform\Core\Application\CanonicalLessonScheduleService;
use Delnavazan\Platform\Core\Application\CanonicalStandardClassCreationService;
use Delnavazan\Platform\Core\Application\CanonicalTermAuthorityService;
use Delnavazan\Platform\Core\Application\CatalogueService;
use Delnavazan\Platform\Core\Application\CoordinationCaseService;
use Delnavazan\Platform\Core\Application\CoordinationWorkspaceReadService;
use Delnavazan\Platform\Core\Application\DeclineBookingRequestService;
use Delnavazan\Platform\Core\Application\DirectTermContinuationService;
use Delnavazan\Platform\Core\Application\DirectTermProvisioningService;
use Delnavazan\Platform\Core\Application\EnrolmentWorkspaceReadService;
use Delnavazan\Platform\Core\Application\HistoricalEnrolmentImportService;
use Delnavazan\Platform\Core\Application\HistoricalEnrolmentRetirementService;
use Delnavazan\Platform\Core\Application\IntroLessonLifecycleService;
use Delnavazan\Platform\Core\Application\LessonScheduleService;
use Delnavazan\Platform\Core\Application\LessonService;
use Delnavazan\Platform\Core\Application\PostIntroNotificationAdministrationService;
use Delnavazan\Platform\Core\Application\PostIntroPreparationService;
use Delnavazan\Platform\Core\Application\ProposalService;
use Delnavazan\Platform\Core\Application\StudentIdentityResolutionService;
use Delnavazan\Platform\Core\Application\StudentService;
use Delnavazan\Platform\Core\Application\SkipIntroBookingService;
use Delnavazan\Platform\Core\Application\TeacherAssignmentService;
use Delnavazan\Platform\Core\Application\TeacherAvailabilityAssentService;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonScheduleRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\BookingRequestIntakeRepository;
use Delnavazan\Platform\Integrations\BookingCalendarProjectionService;
use Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAdministratorClassroomService;

/**
 * Consolidated Enrolment administration workspace.
 *
 * One queue and record workflow share the existing booking and class authorities.
 * Older protected routes remain registered for existing deep links and handlers.
 */
final class EnrolmentWorkspaceController {
    public const PAGE = 'dzn-enrolment-workspace';
    public const ACTION = 'dzn_enrolment_workspace';

    public static function register(): void {
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handle'));
    }

    public static function screen(): void {
        if (!current_user_can(Menu::ENROLMENT_WORKSPACE_CAP)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        $operationalCaps = array('dzn_view_booking_requests', 'dzn_manage_booking_request_coordination', 'dzn_manage_lessons', 'dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules', 'dzn_manage_canonical_attendance_review', 'dzn_manage_post_intro_automation', 'dzn_manage_enrolments', 'dzn_manage_terms');
        if (!array_filter($operationalCaps, 'current_user_can')) { EnrolmentWorkspaceView::offerOnly(); return; }
        $requestId = absint($_GET['request_id'] ?? 0);
        $classId = absint($_GET['class_id'] ?? 0);
        $read = new EnrolmentWorkspaceReadService();
        if (($_GET['view'] ?? '') === 'insights') {
            if (!current_user_can(Menu::ENROLMENT_TRIALS_CAP)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
            EnrolmentWorkspaceView::introInsights($read, $_GET);
            return;
        }
        if (($_GET['view'] ?? '') === 'reconciliation') {
            if (!current_user_can(Menu::ENROLMENT_TRIALS_CAP)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
            echo '<div class="wrap dzn-enrolment"><h1>Enrolment reconciliation</h1><p><a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE)) . '">← Back to Enrolment</a></p>';
            EnrolmentWorkspaceView::reconciliationPanel($read);
            echo '</div>';
            return;
        }
        if ($requestId > 0) {
            if (!current_user_can(Menu::ENROLMENT_TRIALS_CAP)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
            $case = $read->bookingCase($requestId);
            if (!$case) { self::notFound('Booking request not found'); return; }
            $coordination = null;
            $caseId = (int) ($case['coordination']['case_id'] ?? 0);
            if ($caseId > 0 && current_user_can('dzn_manage_booking_request_coordination') && current_user_can('dzn_view_booking_requests')) {
                $coordination = (new CoordinationWorkspaceReadService())->caseDetail($caseId);
            }
            $intake = current_user_can('dzn_view_booking_requests')
                ? $read->bookingIntake($requestId, (string) ($_GET['dzn_allocation_preview'] ?? '') === '1')
                : null;
            if ($intake !== null) {
                $assessmentKey = 'dzn_match_assessment_' . get_current_user_id() . '_' . $requestId;
                $assessment = get_transient($assessmentKey);
                if (is_array($assessment)) {
                    $intake['assessment'] = $assessment;
                    delete_transient($assessmentKey);
                }
            }
            EnrolmentWorkspaceView::bookingCase($case, self::classroomForBooking($case), $coordination, $intake);
            return;
        }
        if ($classId > 0) {
            if (!current_user_can(Menu::ENROLLED_CLASSES_CAP)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
            $class = $read->classDetail($classId);
            if (!$class) { self::notFound('Class not found'); return; }
            EnrolmentWorkspaceView::classDetail($class, self::classroomForClass($class));
            return;
        }
        // Enrolment is one operational surface. Legacy ?view= links still land here.
        EnrolmentWorkspaceView::dashboard($read, $_GET);
    }

    public static function handle(): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
        if (!current_user_can(Menu::ENROLMENT_WORKSPACE_CAP)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        check_admin_referer(self::ACTION);
        $operation = sanitize_key((string) ($_POST['operation'] ?? ''));
        $return = self::returnUrl();
        try {
            $message = self::dispatch($operation, wp_unslash($_POST));
            self::redirect($return, $message, false);
        } catch (\Throwable $exception) {
            // A browser-facing message must never expose provider or database detail, but an
            // opaque reference lets an administrator connect a generic refusal to the exact
            // server-side failure. This is particularly important for manual intro creation:
            // a retry after an ambiguous result can otherwise create a second request.
            $failureReference = 'EWI-' . strtoupper(substr(hash_hmac('sha256', $operation . '|' . wp_generate_uuid4(), wp_salt('dzn_platform_workspace_failure')), 0, 12));
            error_log('[Delnavazan enrolment workspace][' . $failureReference . '] ' . $operation . ' ' . get_class($exception) . ' ' . $exception->getMessage());
            $message = self::safeMessage($exception, $failureReference);
            if ($operation === 'create_intro') {
                set_transient('dzn_intro_form_' . get_current_user_id(), array(
                    'message' => $message,
                    'values' => self::introFormValues(wp_unslash($_POST)),
                ), 120);
                self::redirect($return, $message, true, array('dzn_form' => 'intro'), 'dzn-create-intro');
            }
            if ($operation === 'create_instrument') {
                set_transient('dzn_instrument_form_' . get_current_user_id(), array('message'=>$message,'values'=>array_intersect_key(wp_unslash($_POST),array_flip(array('name_fa','name_en','standard_duration_minutes','gap_between_lessons_minutes')))), 120);
                self::redirect($return,$message,true,array('dzn_form'=>'instrument'),'dzn-create-instrument');
            }
            if ($operation === 'create_standard_class') self::redirect($return,$message,true,array('dzn_form'=>'standard'),'dzn-create-standard');
            if ($operation === 'create_direct_renewal') self::redirect($return,$message,true,array('dzn_form'=>'direct-renewal'),'dzn-create-direct-renewal');
            if ($operation === 'retire_historical_enrolment') self::redirect($return,$message,true,array('dzn_form'=>'standard'),'dzn-create-standard');
            self::redirect($return, $message, true);
        }
    }

    /** @return string */
    private static function dispatch(string $operation, array $post): string {
        $idempotency = sanitize_text_field((string) ($post['idempotency_key'] ?? ''));
        if ($idempotency === '') $idempotency = wp_generate_uuid4();
        $requestId = absint($post['request_id'] ?? 0);
        $classId = absint($post['class_id'] ?? 0);
        switch ($operation) {
            case 'create_instrument':
                self::requireOfferCaps();
                (new CatalogueService())->setupInstrument(array(
                    'name_fa' => sanitize_text_field((string)($post['name_fa'] ?? '')),
                    'name_en' => sanitize_text_field((string)($post['name_en'] ?? '')),
                    'standard_duration_minutes' => absint($post['standard_duration_minutes'] ?? 30),
                    'gap_between_lessons_minutes' => absint($post['gap_between_lessons_minutes'] ?? 15),
                ));
                return 'Instrument, introductory and standard courses, and public booking offer are ready.';
            case 'update_instrument':
                self::requireOfferCaps();
                (new CatalogueService())->updateInstrument(
                    absint($post['instrument_id'] ?? 0),
                    sanitize_text_field((string)($post['name_fa'] ?? '')),
                    sanitize_text_field((string)($post['name_en'] ?? '')),
                    sanitize_key((string)($post['status'] ?? ''))
                );
                return 'Instrument offer updated.';
            case 'assess_matches':
                self::requireCap('dzn_view_booking_requests');
                self::requireCap('dzn_prepare_booking_request_matches');
                if ($requestId < 1) throw new \InvalidArgumentException('Choose a booking request first.');
                $assessment = (new BookingRequestMatchAssessmentService())->assess($requestId, get_current_user_id());
                set_transient('dzn_match_assessment_' . get_current_user_id() . '_' . $requestId, $assessment, 300);
                return 'Current Teacher match assessment completed. Review its coverage below.';
            case 'execute_agreement':
                self::requireCap('dzn_manage_booking_request_coordination');
                self::requireCap('dzn_manage_teacher_availability_assent');
                if ($requestId < 1) throw new \InvalidArgumentException('Choose a booking request first.');
                $agreement = (new AdministratorAgreementService())->execute($requestId, array(
                    'outcome' => sanitize_key((string) ($post['agreement_outcome'] ?? '')),
                    'teacher_id' => absint($post['teacher_id'] ?? 0),
                    'local_date' => sanitize_text_field((string) ($post['local_date'] ?? '')),
                    'local_start_time' => sanitize_text_field((string) ($post['local_start_time'] ?? '')),
                    'timezone' => sanitize_text_field((string) ($post['schedule_timezone'] ?? '')),
                    'plan_kind' => sanitize_key((string) ($post['plan_kind'] ?? 'full')),
                    'payment_mode' => sanitize_key((string) ($post['payment_mode'] ?? 'pending')),
                    'receipt_reference' => sanitize_text_field((string) ($post['receipt_reference'] ?? '')),
                    'received_on' => sanitize_text_field((string) ($post['received_on'] ?? '')),
                    'note' => sanitize_textarea_field((string) ($post['note'] ?? '')),
                    'attestation' => !empty($post['attestation']),
                ), 'execute-agreement-' . $idempotency);
                return (string) ($agreement['message'] ?? 'Administrator agreement executed.') . ((string) ($agreement['offer_uid'] ?? '') !== '' ? ' Offer ' . (string) $agreement['offer_uid'] . ' is ready.' : '');
            case 'recover_allocation':
                self::requireCap('dzn_view_booking_requests');
                self::requireCap('dzn_manage_booking_request_coordination');
                if ($requestId < 1) throw new \InvalidArgumentException('Choose a booking request first.');
                $recovery = (new BookingAllocationService())->recover($requestId, gmdate('Y-m-d H:i:s'));
                return match ((string) ($recovery['action'] ?? '')) {
                    'preserve_existing_lifecycle' => 'No recovery was applied; this request is no longer eligible.',
                    'already_allocated' => 'No recovery was applied; an allocation offer already exists.',
                    'missing' => 'No recovery was applied; the booking request was not found.',
                    'reconcile_legacy_offer' => 'The existing Teacher offer was reconciled. Review its current state.',
                    'start_offer' => 'A reviewed Teacher offer was started. Review its current state.',
                    'refer_administrator', 'manual_review' => 'The booking was referred for administrator review.',
                    default => 'Allocation recovery was reviewed. Check the current request state.',
                };
            case 'review_duplicate':
                self::requireCap('dzn_view_booking_requests');
                self::requireCap('dzn_review_booking_request_duplicates');
                $flagId = absint($post['flag_id'] ?? 0);
                $status = sanitize_key((string) ($post['review_status'] ?? ''));
                $reason = sanitize_key((string) ($post['reason'] ?? ''));
                if ($requestId < 1 || $flagId < 1 || !in_array($status, array('reviewed_no_match', 'reviewed_possible_duplicate', 'dismissed'), true) || !preg_match('/^[a-z0-9_]{3,64}$/D', $reason)) throw new \InvalidArgumentException('Choose a duplicate review decision and reason.');
                (new BookingRequestIntakeRepository())->reviewDuplicateFlag($requestId, $flagId, $status, $reason, get_current_user_id(), gmdate('Y-m-d H:i:s'));
                return 'Duplicate review recorded.';
            case 'erase_request_pii':
                self::requireCap('dzn_view_booking_requests');
                self::requireCap('dzn_erase_booking_request_pii');
                $reason = sanitize_key((string) ($post['reason'] ?? ''));
                if ($requestId < 1 || !preg_match('/^[a-z0-9_]{3,64}$/D', $reason)) throw new \InvalidArgumentException('Record a reason for privacy erasure.');
                (new BookingRequestPrivacyService())->erase($requestId, get_current_user_id(), $reason);
                return 'Booking request identifying data erased through the privacy authority.';
            case 'identity_resolve':
                self::requireCap('dzn_resolve_booking_request_student_identity');
                self::requireCap('dzn_view_student_acceptance_eligibility');
                $studentId = absint($post['student_id'] ?? 0);
                if ($studentId < 1) {
                    self::requireCap('dzn_manage_students');
                    $displayName = sanitize_text_field((string) ($post['display_name'] ?? ''));
                    if ($displayName === '') throw new \InvalidArgumentException('Choose an existing Student or provide a name for a reviewed new Student');
                    $studentId = (new StudentService())->create(array(
                        'display_name' => $displayName,
                        'email' => sanitize_email((string) ($post['email'] ?? '')),
                        'phone' => sanitize_text_field((string) ($post['phone'] ?? '')),
                        'country_code' => strtoupper(substr(sanitize_text_field((string) ($post['country_code'] ?? '')), 0, 2)),
                        'city' => sanitize_text_field((string) ($post['city'] ?? '')),
                        'timezone' => sanitize_text_field((string) ($post['timezone'] ?? '')),
                        'locale' => 'en_AU',
                        'calendar_preference' => 'auto',
                        'status' => 'active',
                    ));
                }
                (new StudentIdentityResolutionService())->resolveExisting(
                    $requestId,
                    $studentId,
                    'human_review',
                    'reviewer_attestation',
                    gmdate('Y-m-d H:i:s'),
                    (int) get_current_user_id()
                );
                return 'Identity resolved and recorded.';
            case 'identity_blocker':
                self::requireCap('dzn_resolve_booking_request_student_identity');
                $outcome = sanitize_key((string) ($post['outcome'] ?? ''));
                (new StudentIdentityResolutionService())->recordOutcome(
                    $requestId,
                    $outcome,
                    'human_review',
                    'reviewer_attestation',
                    gmdate('Y-m-d H:i:s'),
                    (int) get_current_user_id()
                );
                return 'Identity outcome recorded.';
            case 'open_coordination':
                self::requireCap('dzn_manage_booking_request_coordination');
                $result = (new CoordinationCaseService())->open($requestId, sanitize_key((string) ($post['reason'] ?? 'admin_opened')));
                return 'Coordination case opened.';
            case 'add_candidate':
                self::requireCap('dzn_manage_booking_request_coordination');
                (new CoordinationCaseService())->addCandidate(absint($post['case_id'] ?? 0), absint($post['teacher_id'] ?? 0), sanitize_key((string) ($post['source'] ?? 'manual_search')), sanitize_key((string) ($post['reason'] ?? 'manual_review')));
                return 'Teacher candidate added.';
            case 'record_assent':
                self::requireCap('dzn_manage_teacher_availability_assent');
                (new TeacherAvailabilityAssentService())->recordAdministratorAttestation(self::assentInput($post));
                return 'Teacher agreement evidence recorded.';
            case 'issue_proposal':
                self::requireCap('dzn_issue_booking_request_proposals');
                (new ProposalService())->issueInitial(absint($post['candidate_id'] ?? 0), sanitize_text_field((string) ($post['arrangement_fingerprint'] ?? '')), $idempotency);
                return 'Proposal issued from the recorded Teacher agreement.';
            case 'decline_request':
                self::requireCap('dzn_manage_booking_request_coordination');
                $declineReason = trim(sanitize_text_field((string) ($post['reason'] ?? '')));
                if ($declineReason === '') throw new \InvalidArgumentException('Record a decline reason.');
                (new DeclineBookingRequestService())->decline($requestId, $declineReason, 'decline-' . $idempotency);
                return 'The booking request was declined and removed from the active queues. Student archiving remains a separate action.';
            case 'skip_intro':
                self::requireCap('dzn_manage_booking_request_coordination');
                $skipReason = trim(sanitize_text_field((string) ($post['reason'] ?? '')));
                if ($skipReason === '') throw new \InvalidArgumentException('Record the skip-intro reason.');
                (new SkipIntroBookingService())->skip($requestId, $skipReason, 'skip-intro-' . $idempotency);
                return 'Skip-intro recorded. The accepted arrangement can now be converted to an Enrolment.';
            case 'total_override_intro':
                self::requireCap('dzn_manage_booking_request_coordination');
                self::requireCap('dzn_manage_teacher_availability_assent');
                self::requireCap('dzn_override_canonical_lesson_schedule_availability');
                if (empty($post['override_ack'])) throw new \InvalidArgumentException('Confirm the prior Teacher and Student agreement and the total override responsibility.');
                $overrideReason = trim(sanitize_textarea_field((string) ($post['override_reason'] ?? '')));
                if ($overrideReason === '') throw new \InvalidArgumentException('Record the prior agreement and the reason for this override.');
                $projector = class_exists(BookingCalendarProjectionService::class) ? new BookingCalendarProjectionService() : null;
                $result = (new BookingTeacherResponseService(null, $projector))->administratorTotalOverrideConfirmDelivery(
                    $requestId,
                    absint($post['teacher_id'] ?? 0),
                    array(
                        'local_date' => sanitize_text_field((string) ($post['override_local_date'] ?? '')),
                        'local_start_time' => sanitize_text_field((string) ($post['override_local_start_time'] ?? '')),
                        'timezone' => sanitize_text_field((string) ($post['override_schedule_timezone'] ?? '')),
                        'arrangement_ack' => sanitize_key((string) ($post['arrangement_ack'] ?? '')),
                    ),
                    $overrideReason,
                    'total-override-' . $idempotency
                );
                return (string) ($result['state'] ?? '') === 'awaiting_payment'
                    ? 'Introductory lesson confirmed with a total scheduling override. The introductory payment is now pending; the standard provider projection follows verified payment.'
                    : 'Introductory lesson confirmed with a total scheduling override. The standard provider projection and notification path is now running.';
            case 'manual_match':
                self::requireCap('dzn_manage_booking_request_coordination');
                self::requireCap('dzn_manage_teacher_availability_assent');
                $result = (new AdministratorBookingMatchService())->confirm(
                    $requestId,
                    absint($post['requested_time_id'] ?? 0),
                    absint($post['teacher_id'] ?? 0),
                    $post,
                    $idempotency
                );
                return $result['availability_overridden']
                    ? 'Manual match confirmed with an audited availability override; the booking now waits for the same provider projection and notification state as a normal match.'
                    : 'Teacher match confirmed; the booking now waits for the same provider projection and notification state as a normal match.';
            case 'create_intro':
                self::requireCap('dzn_manage_booking_request_coordination');
                self::requireCap('dzn_manage_teacher_availability_assent');
                $result = (new AdministratorIntroBookingService())->create(
                    absint($post['student_id'] ?? 0),
                    absint($post['course_id'] ?? 0),
                    absint($post['teacher_id'] ?? 0),
                    array(
                        'local_date' => sanitize_text_field((string) ($post['local_date'] ?? '')),
                        'local_start_time' => sanitize_text_field((string) ($post['local_start_time'] ?? '')),
                        'timezone' => sanitize_text_field((string) ($post['schedule_timezone'] ?? '')),
                    ),
                    $post,
                    $idempotency
                );
                return 'Introductory booking created once: ' . (string) ($result['request_reference'] ?: ('request #' . (int) $result['request_id'])) . '.';
            case 'intro_reschedule':
                self::requireCap('dzn_manage_booking_request_coordination');
                $result = (new IntroLessonLifecycleService())->reschedule(
                    $requestId,
                    'admin',
                    array(
                        'local_date' => sanitize_text_field((string) ($post['local_date'] ?? '')),
                        'local_start_time' => sanitize_text_field((string) ($post['local_start_time'] ?? '')),
                        'timezone' => sanitize_text_field((string) ($post['schedule_timezone'] ?? '')),
                    ),
                    sanitize_key((string) ($post['reason_code'] ?? 'operational_change')),
                    $idempotency,
                    absint($post['expected_confirmation_id'] ?? 0),
                    absint($post['expected_confirmation_version'] ?? 0)
                );
                $providerNote = (string) ($result['provider_sync'] ?? '') === 'updated'
                    ? ' The provider calendar was updated.'
                    : ((string) ($result['provider_sync'] ?? '') === 'not_required' ? '' : ' The portal and notifications are updated; the provider calendar sync is pending and requires support follow-up.');
                return 'Introductory lesson rescheduled to ' . (string) $result['local_label'] . '. The Student and Teacher were notified.' . $providerNote;
            case 'intro_cancel':
                self::requireCap('dzn_manage_booking_request_coordination');
                $result = (new IntroLessonLifecycleService())->cancel(
                    $requestId,
                    'admin',
                    sanitize_key((string) ($post['reason_code'] ?? 'operational_change')),
                    $idempotency,
                    absint($post['expected_confirmation_id'] ?? 0),
                    absint($post['expected_confirmation_version'] ?? 0)
                );
                return (string) $result['message'];
            case 'intro_administrative_completion':
                // The introductory stage can be recorded as completed without holding the class:
                // a returning Student, or an agreed skip, still needs the normal continuation,
                // payment invitation and paid-term activation. The record is attributed to this
                // administrator through the outcome source and the note.
                self::requireCap('dzn_manage_post_intro_automation');
                self::requireCap('dzn_manage_booking_request_coordination');
                if ($requestId < 1) throw new \InvalidArgumentException('Choose a booking request first.');
                if (empty($post['acknowledge'])) throw new \InvalidArgumentException('Confirm that the Teacher and the Student/guardian agreed to skip the introduction.');
                $completionNote = trim(sanitize_textarea_field((string) ($post['note'] ?? '')));
                if ($completionNote === '') throw new \InvalidArgumentException('Record who agreed, how and when.');
                $completionConfirmation = (new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository())->confirmationByBooking($requestId);
                if (!$completionConfirmation) throw new \InvalidArgumentException('intro_booking_confirmation_required');
                if ((string) $completionConfirmation->state !== 'confirmed') throw new \InvalidArgumentException('intro_booking_not_confirmed');
                // A future occurrence must not stay on the Teacher/Student calendars.
                $providerState = 'not_required';
                if ((string) $completionConfirmation->starts_at_utc > gmdate('Y-m-d H:i:s')) {
                    try {
                        $provider = (new \Delnavazan\Platform\Integrations\BookingCalendarProjectionService())->cancel((int) $completionConfirmation->id);
                        $providerState = (string) ($provider['state'] ?? 'unknown');
                    } catch (\Throwable $providerError) {
                        $providerState = 'retraction_pending';
                    }
                }
                $completion = (new PostIntroPreparationService())->recordAdministrativeCompletion($requestId, (int) get_current_user_id(), $completionNote);
                $completionState = (string) ($completion['state'] ?? 'unknown');
                return 'Introductory stage recorded as completed administratively (' . $completionState . '; provider event: ' . $providerState . '). '
                    . 'The normal continuation now runs: the payment invitation is prepared and no class exists until the payment is verified.';
            case 'intro_no_show_reversal':
                // A no-show recorded by mistake is reversed from the record it wrote. A closure
                // restores the states its evidence row kept; an outcome recorded on a still
                // confirmed booking is simply corrected. Either way the continuation resumes.
                self::requireCap('dzn_manage_post_intro_automation');
                self::requireCap('dzn_manage_booking_request_coordination');
                if ($requestId < 1) throw new \InvalidArgumentException('intro_no_show_reversal_request_missing');
                if (empty($post['acknowledge'])) throw new \InvalidArgumentException('Confirm that the no-show was recorded by mistake.');
                $reversalNote = trim(sanitize_textarea_field((string) ($post['note'] ?? '')));
                if ($reversalNote === '') throw new \InvalidArgumentException('intro_no_show_reversal_note_required');
                $reversal = (new \Delnavazan\Platform\Core\Application\IntroNoShowReversalService())->reverse($requestId, 'intro-no-show-reversal-' . $idempotency, $reversalNote);
                $reversalSuffix = !empty($reversal['replayed']) ? ' (this command was already applied)' : '';
                if ((string) ($reversal['preparation_state'] ?? '') === 'prepared') {
                    return 'No-show reversed' . $reversalSuffix . ': the outcome is corrected back to delivered on the confirmed booking, and the payment invitation is queued. No attendance evidence was invented and nothing was deleted.';
                }
                if ((string) ($reversal['exception_code'] ?? '') === 'continuation_window_expired') {
                    return 'No-show reversed' . $reversalSuffix . ': the outcome is corrected and the confirmed booking is preserved, but the five-week continuation window has closed, so the automatic payment invitation cannot be issued on this request; create a new introductory booking for the Student.';
                }
                $reversalState = (string) ($reversal['preparation_state'] ?? '');
                return 'No-show reversed' . $reversalSuffix . ': the outcome is corrected on the confirmed booking. The continuation is now '
                    . ($reversalState !== '' ? $reversalState : 'pending') . ' and the payment invitation follows its normal state.';
            case 'retry_booking_projection':
                self::requireCap('dzn_manage_booking_request_coordination');
                $confirmationId = absint($post['confirmation_id'] ?? 0);
                $expectedVersion = absint($post['expected_confirmation_version'] ?? 0);
                if ($confirmationId < 1 || $expectedVersion < 1) throw new \InvalidArgumentException('A current booking confirmation is required for classroom retry');
                $result = (new BookingCalendarProjectionService())->retryFailed(
                    $confirmationId,
                    $expectedVersion,
                    'administrator_projection_retry'
                );
                $state = (string) ($result['state'] ?? 'unknown');
                if ($state === 'confirmed') return 'The classroom was created without a new Teacher acceptance and the confirmed notification was queued once.';
                if ($state === 'failed') return 'Teacher acceptance was preserved, but Google still refused classroom creation. The record remains available for administrator retry.';
                return 'Teacher acceptance was preserved. Classroom provisioning is queued for retry; no new Teacher acceptance or offer was created.';
            case 'record_outcome':
                self::requireCap('dzn_manage_post_intro_automation');
                $confirmation = (new PostIntroRepository())->confirmationByBooking($requestId);
                if (!$confirmation) throw new \InvalidArgumentException('Confirmed introductory booking required');
                (new PostIntroPreparationService())->recordAdministrativeOutcome(
                    (string) $confirmation->uid,
                    (int) get_current_user_id(),
                    sanitize_key((string) ($post['outcome'] ?? '')),
                    sanitize_textarea_field((string) ($post['note'] ?? ''))
                );
                return 'Introductory outcome recorded.';
            case 'recover_booking_notification':
                self::requireCap('dzn_operate_notification_dispatch');
                $result = (new BookingNotificationRecoveryService())->recover(
                    absint($post['notification_id'] ?? 0),
                    'enrolment-notification-recovery:' . $idempotency
                );
                if ((string) $result['state'] !== 'queued') {
                    $reasons = array(
                        'invitation_stale' => 'The invitation is cancelled, resolved or no longer relevant; recovery was refused.',
                        'recipient_contact_unusable' => 'The current canonical recipient address is missing or invalid. Update the contact record before retrying.',
                        'notification_not_retryable' => 'Only a failed notification can be recovered.',
                        'notification_ambiguity_review_required' => 'The previous delivery outcome is unknown or ambiguous, so recovery was refused. Review the provider delivery evidence and escalate before any manual retry.',
                    );
                    return (string) ($reasons[(string) ($result['reason'] ?? '')] ?? 'Notification recovery was refused.');
                }
                return $result['replayed'] ? 'This recovery was already recorded; no duplicate notification was queued.' : 'The failed notification was requeued once. Booking and Teacher delivery state were not changed.';
            case 'resend_payment_link':
                self::requireCap('dzn_manage_post_intro_automation');
                $result = (new PostIntroNotificationAdministrationService())->resendPaymentLink($requestId, $idempotency);
                return (string) $result['message'];
            case 'send_reminder':
                self::requireCap('dzn_manage_post_intro_automation');
                $result = (new PostIntroNotificationAdministrationService())->sendReminder($requestId, $idempotency);
                return (string) $result['message'];
            case 'class_reschedule':
                self::requireCap('dzn_manage_canonical_lesson_schedules');
                $wallTime = sanitize_text_field((string) ($post['local_wall_time'] ?? ''));
                if (preg_match('/^\d{2}:\d{2}$/D', $wallTime)) $wallTime .= ':00';
                $input = array(
                    'schedule_timezone' => sanitize_text_field((string) ($post['schedule_timezone'] ?? '')),
                    'local_wall_date' => sanitize_text_field((string) ($post['local_wall_date'] ?? '')),
                    'local_wall_time' => $wallTime,
                    'reason_code' => sanitize_key((string) ($post['reason_code'] ?? 'operator_reschedule')),
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => sanitize_text_field((string) ($post['evidence_reference'] ?? '')),
                    'evidence_at' => gmdate('Y-m-d H:i:s'),
                );
                if (sanitize_key((string) ($post['record_model'] ?? '')) === 'canonical_term_lesson_v1') {
                    $expectedVersion = absint($post['expected_schedule_version_id'] ?? 0);
                    $expectedAssignment = absint($post['expected_assignment_id'] ?? 0);
                    $service = new CanonicalLessonScheduleService();
                    if ($expectedVersion > 0) {
                        $input['expected_schedule_version_id'] = $expectedVersion;
                        $service->revise($classId, $expectedAssignment, $input, $idempotency);
                    } else {
                        $service->schedule($classId, $expectedAssignment, $input, $idempotency);
                    }
                } else {
                    (new LessonScheduleService())->reschedule($classId, array(
                        'schedule_timezone' => $input['schedule_timezone'],
                        'local_wall_date' => $input['local_wall_date'],
                        'local_wall_time' => $input['local_wall_time'],
                        'reason' => $input['reason_code'],
                    ));
                }
                return 'Class time change recorded through the existing scheduling authority.';
            case 'class_change_teacher':
                self::requireCap('dzn_manage_teacher_assignments');
                (new TeacherAssignmentService())->replace(
                    absint($post['enrolment_id'] ?? 0),
                    absint($post['new_teacher_id'] ?? 0),
                    array(
                        'expected_assignment_id' => absint($post['expected_assignment_id'] ?? 0),
                        'route' => 'staff_attestation',
                        'evidence_channel' => sanitize_key((string) ($post['evidence_channel'] ?? 'phone')),
                        'evidence_reference' => sanitize_text_field((string) ($post['evidence_reference'] ?? '')),
                        'evidence_at' => sanitize_text_field((string) ($post['evidence_at'] ?? gmdate('Y-m-d H:i:s'))),
                    ),
                    $idempotency
                );
                return 'Teacher assignment replaced with recorded agreement and retained history. Re-schedule future classes if needed.';
            case 'class_cancel':
                self::requireCap('dzn_manage_canonical_lessons');
                $cancelReason = sanitize_key((string) ($post['reason_code'] ?? 'academy_unavailable'));
                $cancelReference = sanitize_text_field((string) ($post['evidence_reference'] ?? ''));
                $expectedSchedule = absint($post['expected_schedule_version_id'] ?? 0);
                if ($expectedSchedule > 0) {
                    // Cancellation is a lifecycle decision; the current occurrence must be
                    // released through the schedule authority first so the audit retains both facts.
                    (new CanonicalLessonScheduleService())->release($classId, array(
                        'expected_schedule_version_id' => $expectedSchedule,
                        'reason_code' => 'class_cancelled',
                        'evidence_channel' => 'staff_record',
                        'evidence_reference' => $cancelReference !== '' ? $cancelReference : 'class-cancel-release',
                        'evidence_at' => gmdate('Y-m-d H:i:s'),
                    ), $idempotency . '-release');
                }
                (new CanonicalLessonAuthorityService())->cancel(
                    $classId,
                    'authorised',
                    array(
                        'reason_code' => $cancelReason,
                        'evidence_channel' => 'staff_record',
                        'evidence_reference' => $cancelReference !== '' ? $cancelReference : 'class-cancel',
                        'evidence_at' => gmdate('Y-m-d H:i:s'),
                    ),
                    $idempotency
                );
                return 'Class cancelled. The schedule release, audit, attendance evidence, replacement eligibility and financial history are preserved.';
            case 'class_complete':
                self::requireCap('dzn_manage_canonical_lessons');
                $result = (new CanonicalLessonAuthorityService())->complete($classId, 'authorised', array(
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => sanitize_text_field((string) ($post['evidence_reference'] ?? '')),
                    'evidence_at' => gmdate('Y-m-d H:i:s'),
                ), $idempotency);
                try { (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService())->captureAfterCompletion((int) $result['lesson_id'], 'administrator_completion'); } catch (\Throwable) {}
                return 'Class completed. Finance remains pending if its own authority has not settled.';
            case 'class_attendance_status':
                self::requireCap('dzn_manage_canonical_attendance_review');
                $status = sanitize_key((string) ($post['attendance_status'] ?? ''));
                if ($status === '') throw new \InvalidArgumentException('attendance_status_invalid');
                return self::applyAttendanceStatusFromPost($classId, $status, $post);
            case 'class_delivery':
                // Kept as a compatibility entry point, but it must not bypass the unified
                // attendance authority, reason/evidence requirement, completion or Finance path.
                self::requireCap('dzn_manage_canonical_attendance_review');
                $outcome = sanitize_key((string) ($post['outcome_code'] ?? ''));
                $statusMap = array('delivered' => 'delivered', 'student_no_show' => 'student_no_show', 'interruption' => 'interruption', 'review_required' => 'review_required');
                if (!isset($statusMap[$outcome])) throw new \InvalidArgumentException('attendance_status_invalid');
                return self::applyAttendanceStatusFromPost($classId, $statusMap[$outcome], $post);
            case 'class_attendance':
                self::requireCap('dzn_manage_canonical_attendance_review');
                $status = sanitize_key((string) ($post['attendance_status'] ?? ''));
                if ($status === '') {
                    $adjudication = sanitize_key((string) ($post['adjudication'] ?? ''));
                    $statusMap = array(
                        'settle_delivered' => 'delivered',
                        'record_no_change' => 'record_no_change',
                        'review_required' => 'review_required',
                        'teacher_non_delivery' => 'teacher_non_delivery',
                        'reassess' => 'reassess',
                    );
                    if (!isset($statusMap[$adjudication])) throw new \InvalidArgumentException('attendance_status_invalid');
                    $status = $statusMap[$adjudication];
                }
                return self::applyAttendanceStatusFromPost($classId, $status, $post);
            case 'import_commit':
                self::requireCap('dzn_manage_enrolments');
                self::requireCap('dzn_manage_terms');
                self::requireCap('dzn_manage_lessons');
                $result = (new HistoricalEnrolmentImportService())->import($post, $idempotency);
                return ($result['idempotent'] ? 'Import already completed; no duplicate records were created.' : 'Imported historical course with ' . count($result['lesson_ids']) . ' future classes.')
                    . ' Completed classes: ' . (int) $result['completed_classes'] . '.';
            case 'retire_historical_enrolment':
                self::requireCap('dzn_manage_lessons');
                $retired = (new HistoricalEnrolmentRetirementService())->retire(
                    absint($post['enrolment_id'] ?? 0),
                    sanitize_textarea_field((string) ($post['note'] ?? '')),
                    $idempotency
                );
                return ($retired['already_retired']
                        ? 'That historical enrolment was already retired; nothing changed.'
                        : 'Historical enrolment ' . $retired['reference'] . ' was retired. A canonical enrolment can be opened for that Student now.')
                    . ' Nothing was deleted.';
            case 'create_standard_class':
                $termId = absint($post['term_id'] ?? 0);
                $assignmentId = absint($post['assignment_id'] ?? 0);
                $enrolmentId = 0;
                $teacherId = 0;
                $studentId = 0;
                $courseId = 0;
                $recordModel = 'canonical_student_course_v1';
                $choice = sanitize_text_field((string) ($post['term_assignment'] ?? ''));
                if ($choice !== '' && str_contains($choice, ':')) {
                    $parts = explode(':', $choice);
                    $termId = absint($parts[0] ?? 0);
                    $assignmentId = absint($parts[1] ?? 0);
                    $recordModel = sanitize_key((string) ($parts[2] ?? $recordModel));
                    $enrolmentId = absint($parts[3] ?? 0);
                    $teacherId = absint($parts[4] ?? 0);
                    $studentId = absint($parts[5] ?? 0);
                    $courseId = absint($parts[6] ?? 0);
                }
                if ($termId < 1) throw new \InvalidArgumentException('Choose an active Enrolment with a current Term');
                $evidenceReference = sanitize_text_field((string) ($post['evidence_reference'] ?? 'manual-standard-class'));
                $wallTime = sanitize_text_field((string) ($post['local_wall_time'] ?? ''));
                if (preg_match('/^\d{2}:\d{2}$/D', $wallTime)) $wallTime .= ':00';
                $scheduleInput = array(
                    'schedule_timezone' => sanitize_text_field((string) ($post['schedule_timezone'] ?? '')),
                    'local_wall_date' => sanitize_text_field((string) ($post['local_wall_date'] ?? '')),
                    'local_wall_time' => $wallTime,
                    'evidence_reference' => $evidenceReference,
                    'evidence_at' => sanitize_text_field((string) ($post['evidence_at'] ?? '')) ?: gmdate('Y-m-d H:i:s'),
                    'duration_minutes' => absint($post['duration_minutes'] ?? 0) ?: null,
                );
                // Intentionally retained (scope decision, not a restriction): the legacy
                // `legacy_phase1` branch remains an ordinary legacy creation path. It is kept — not
                // blocked — because the retire-imported-enrolment corrective flow and
                // historical-import audit evidence depend on legacy records. New direct-renewal
                // classes use the default (canonical) branch or `create_direct_renewal`.
                if ($recordModel === 'legacy_phase1') {
                    self::requireCap('dzn_manage_lessons');
                    if ($enrolmentId < 1 || $teacherId < 1 || $studentId < 1 || $courseId < 1) throw new \InvalidArgumentException('Choose an active Enrolment with a current Term and Teacher');
                    global $wpdb;
                    $wpdb->query('START TRANSACTION');
                    try {
                        $term = $wpdb->get_row($wpdb->prepare(
                            "SELECT id,lesson_allocation FROM {$wpdb->prefix}dzn_terms WHERE id=%d AND enrolment_id=%d AND archived_at IS NULL AND status IN ('active','current') FOR UPDATE",
                            $termId,
                            $enrolmentId
                        ));
                        $used = (int) $wpdb->get_var($wpdb->prepare(
                            "SELECT COUNT(*) FROM {$wpdb->prefix}dzn_lessons WHERE term_id=%d AND lesson_type='standard' AND archived_at IS NULL AND status NOT IN ('cancelled','archived')",
                            $termId
                        ));
                        if (!$term || $used >= (int) $term->lesson_allocation) throw new \InvalidArgumentException('The selected historical Term has no remaining standard-class allocation');
                        $lessonId = (new LessonService())->create(array(
                            'student_id' => $studentId,
                            'teacher_id' => $teacherId,
                            'course_id' => $courseId,
                            'lesson_type' => 'standard',
                            'status' => 'draft',
                            'enrolment_id' => $enrolmentId,
                            'term_id' => $termId,
                        ), true);
                        $wpdb->query('COMMIT');
                    } catch (\Throwable $legacyCreateError) {
                        $wpdb->query('ROLLBACK');
                        throw $legacyCreateError;
                    }
                    try {
                        (new LessonScheduleService())->initial($lessonId, array(
                            'schedule_timezone' => $scheduleInput['schedule_timezone'],
                            'local_wall_date' => $scheduleInput['local_wall_date'],
                            'local_wall_time' => $scheduleInput['local_wall_time'],
                            'reason' => 'manual standard class',
                        ));
                    } catch (\Throwable $scheduleError) {
                        error_log('[Delnavazan enrolment workspace] create_legacy_standard_schedule ' . get_class($scheduleError) . ' ' . $scheduleError->getMessage());
                        return 'Standard class created, but the requested time was refused. ' . self::safeMessage($scheduleError) . ' Open the class and schedule it from the class record; the allocation is retained.';
                    }
                    return 'Standard class created and scheduled through the historical class authority.';
                }
                self::requireCap('dzn_manage_canonical_lessons');
                self::requireCap('dzn_manage_canonical_lesson_schedules');
                if ($assignmentId < 1) throw new \InvalidArgumentException('Choose an active Enrolment with a current Term and assigned Teacher');
                $created = (new CanonicalStandardClassCreationService())->create(
                    $termId,
                    $assignmentId,
                    $scheduleInput,
                    $idempotency,
                    $evidenceReference,
                    (string) ($scheduleInput['evidence_at'] ?? '')
                );
                if (empty($created['scheduled'])) {
                    // The canonical Lesson is already durable. Keep it visible and unscheduled so
                    // the operator can choose another time instead of creating a duplicate class.
                    $scheduleError = (string) ($created['schedule_error'] ?? '');
                    $scheduleClass = (string) ($created['schedule_error_class'] ?? 'RuntimeException');
                    error_log('[Delnavazan enrolment workspace] create_standard_schedule ' . $scheduleClass . ' ' . $scheduleError);
                    return 'Standard class created, but the requested time was refused. '
                        . ucfirst(CanonicalStandardClassCreationService::scheduleRefusalSentence($scheduleError))
                        . ' Open the class and schedule it from the class record; the allocation is retained.';
                }
                return 'Standard class created and scheduled through the canonical lesson and schedule authorities.';
            case 'create_owed_replacement':
                self::requireCap('dzn_manage_canonical_lessons');
                self::requireCap('dzn_manage_canonical_lesson_schedules');
                self::requireCap('dzn_manage_canonical_lesson_delivery');
                $obligationId = absint($post['obligation_id'] ?? 0);
                if ($obligationId < 1) throw new \InvalidArgumentException('academy_obligation_required');
                $wallTime = sanitize_text_field((string) ($post['local_wall_time'] ?? ''));
                $duration = trim((string) ($post['duration_minutes'] ?? ''));
                $owedResult = (new \Delnavazan\Platform\Core\Application\CanonicalAcademyObligationReplacementService())->issue($obligationId, array(
                    'schedule_timezone' => sanitize_text_field((string) ($post['schedule_timezone'] ?? '')),
                    'local_wall_date' => sanitize_text_field((string) ($post['local_wall_date'] ?? '')),
                    'local_wall_time' => $wallTime,
                    'duration_minutes' => $duration === '' ? null : $duration,
                    'evidence_reference' => sanitize_text_field((string) ($post['evidence_reference'] ?? '')),
                    'evidence_at' => sanitize_text_field((string) ($post['evidence_at'] ?? '')),
                    'evidence_channel' => 'staff_record',
                ), $idempotency);
                return !empty($owedResult['idempotent'])
                    ? 'Academy-owed replacement class was already created and scheduled; no duplicate Lesson, schedule, entitlement or remuneration was created.'
                    : 'Academy-owed replacement class created and scheduled. The source obligation is preserved, the Student replacement allowance was not consumed, and exactly one replacement exists.';
            case 'send_direct_payment_link':
                self::requireCap('dzn_issue_commercial_offers');
                $directTermId = absint($post['term_id'] ?? 0);
                if ($directTermId < 1) throw new \InvalidArgumentException('Choose a term first.');
                $directNote = sanitize_textarea_field((string) ($post['note'] ?? ''));
                if (trim($directNote) === '') throw new \InvalidArgumentException('Record what was agreed before sending the payment link.');
                $directPlan = sanitize_key((string) ($post['plan_kind'] ?? 'full'));
                $directResult = (new DirectTermContinuationService())->sendPaymentLink($directTermId, (int) get_current_user_id(), array(
                    'plan_kind' => $directPlan,
                    'note' => $directNote,
                    'request_key' => 'direct-payment-link:' . $idempotency,
                ));
                $directPlanLabel = $directPlan === 'two_instalments' ? 'two instalments' : 'full payment';
                return 'Payment step opened (' . (string) $directResult['state'] . ') with ' . $directPlanLabel . '. The offer is issued. '
                    . \Delnavazan\Platform\Core\Application\DirectTermPaymentLinkDeliveryService::operatorSummary((array) ($directResult['delivery'] ?? array()));
            case 'create_direct_renewal':
                self::requireCap('dzn_create_direct_enrolments');
                self::requireCap('dzn_manage_canonical_terms');
                self::requireCap('dzn_manage_teacher_assignments');
                self::requireCap('dzn_manage_commercial_capacity');
                self::requireCap('dzn_issue_commercial_offers');
                $renewalStudentId = absint($post['student_id'] ?? 0);
                $renewalCourseId = absint($post['course_id'] ?? 0);
                $renewalTeacherId = absint($post['teacher_id'] ?? 0);
                if ($renewalStudentId < 1 || $renewalCourseId < 1 || $renewalTeacherId < 1) throw new \InvalidArgumentException('Choose a verified Student, an active Course and an active Teacher.');
                $renewalTimezone = sanitize_text_field((string) ($post['schedule_timezone'] ?? ''));
                if (!in_array($renewalTimezone, timezone_identifiers_list(), true)) throw new \InvalidArgumentException('Choose a valid service-area timezone.');
                $renewalDate = sanitize_text_field((string) ($post['local_wall_date'] ?? ''));
                $renewalTime = sanitize_text_field((string) ($post['local_wall_time'] ?? ''));
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $renewalDate) !== 1) throw new \InvalidArgumentException('Choose the first class date.');
                if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/D', $renewalTime) !== 1) throw new \InvalidArgumentException('Choose the first class time.');
                if (strlen($renewalTime) === 5) $renewalTime .= ':00';
                $renewalNote = trim(sanitize_textarea_field((string) ($post['note'] ?? '')));
                if ($renewalNote === '' || mb_strlen($renewalNote) > 1000) throw new \InvalidArgumentException('Record what was agreed (1 to 1000 characters) before creating the Enrolment.');
                $renewalResult = (new DirectTermProvisioningService())->provision(array(
                    'student_id' => $renewalStudentId,
                    'course_id' => $renewalCourseId,
                    'teacher_id' => $renewalTeacherId,
                    'schedule_timezone' => $renewalTimezone,
                    'first_local_wall_date' => $renewalDate,
                    'first_local_wall_time' => $renewalTime,
                    'duration_minutes' => absint($post['duration_minutes'] ?? 0) ?: null,
                ), $idempotency);
                $renewalPlan = sanitize_key((string) ($post['plan_kind'] ?? 'full'));
                $renewalPayment = (new DirectTermContinuationService())->sendPaymentLink(
                    (int) $renewalResult['term_id'],
                    (int) get_current_user_id(),
                    array('plan_kind' => $renewalPlan, 'note' => $renewalNote, 'request_key' => 'create-direct-renewal:' . $idempotency)
                );
                $renewalPlanLabel = $renewalPlan === 'two_instalments' ? 'The two-instalment payment link' : 'The payment link';
                return 'Enrolment created: #' . (int) $renewalResult['enrolment_id'] . ', Term #' . (int) $renewalResult['term_id'] . ' with ' . (int) $renewalResult['session_count'] . ' scheduled sessions. '
                    . $renewalPlanLabel . ' was issued. '
                    . \Delnavazan\Platform\Core\Application\DirectTermPaymentLinkDeliveryService::operatorSummary((array) ($renewalPayment['delivery'] ?? array()));
            default:
                throw new \InvalidArgumentException('Unsupported operation');
        }
    }

    /** @return array<string,mixed> */
    private static function assentInput(array $post): array {
        return array(
            'candidate_id' => absint($post['candidate_id'] ?? 0),
            'candidate_version' => absint($post['candidate_version'] ?? 0),
            'teacher_id' => absint($post['teacher_id'] ?? 0),
            'course_id' => absint($post['course_id'] ?? 0),
            'delivery_mode' => 'online',
            'location_scope' => 'not_applicable',
            'frequency_per_week' => max(1, absint($post['frequency_per_week'] ?? 1)),
            'expected_duration_minutes' => max(5, absint($post['expected_duration_minutes'] ?? 30)),
            'commencement_window_start' => sanitize_text_field((string) ($post['commencement_window_start'] ?? '')),
            'commencement_window_end' => sanitize_text_field((string) ($post['commencement_window_end'] ?? '')),
            'timezone' => sanitize_text_field((string) ($post['assent_timezone'] ?? 'UTC')),
            'conditions_code' => 'none',
            'valid_until' => sanitize_text_field((string) ($post['valid_until'] ?? '')),
            'review_by' => sanitize_text_field((string) ($post['review_by'] ?? '')),
            'attribution_basis' => sanitize_key((string) ($post['attribution_basis'] ?? 'direct_teacher_statement')),
            'evidence_channel' => sanitize_key((string) ($post['evidence_channel'] ?? 'phone')),
            'evidence_at' => sanitize_text_field((string) ($post['evidence_at'] ?? gmdate('Y-m-d H:i:s'))),
        );
    }

    /** @return array<string,mixed>|null */
    private static function classroomForClass(array $class): ?array {
        if ((string) $class['record_model'] !== 'canonical_term_lesson_v1') return null;
        try { return (new MeetAdministratorClassroomService())->forLesson((int) $class['id']); }
        catch (\Throwable) { return null; }
    }

    /** @return array<string,mixed>|null */
    private static function classroomForBooking(array $case): ?array {
        $confirmation = $case['confirmed'] ?? null;
        if (!$confirmation || (string) ($confirmation['state'] ?? '') !== 'confirmed') return null;
        try { return (new MeetAdministratorClassroomService())->forBooking((string) $confirmation['confirmation_uid']); }
        catch (\Throwable) { return null; }
    }

    private static function returnUrl(): string {
        $returnPage = is_scalar($_POST['dzn_return_page'] ?? null) ? wp_unslash((string) $_POST['dzn_return_page']) : '';
        $args = array('page' => $returnPage === 'dzn-courses' ? 'dzn-courses' : self::PAGE);
        foreach (array('view', 'request_id', 'class_id', 'q', 'stage', 'type', 'attention', 'when', 'teacher_id', 'student_id', 'course_id', 'term_id', 'date', 'action', 'dzn_modal') as $key) {
            $raw = $_GET[$key] ?? (in_array($key, array('request_id', 'class_id', 'dzn_modal'), true) ? ($_POST[$key] ?? null) : null);
            if (!is_scalar($raw)) continue;
            $value = wp_unslash((string) $raw);
            $args[$key] = in_array($key, array('request_id', 'class_id', 'teacher_id', 'student_id', 'course_id', 'term_id'), true) ? absint($value) : sanitize_text_field($value);
        }
        return add_query_arg($args, admin_url('admin.php'));
    }

    private static function redirect(string $url, string $message, bool $error, array $extra = array(), string $fragment = ''): never {
        $url = add_query_arg(array_merge(array('dzn_workspace_notice' => $message, 'dzn_workspace_error' => $error ? '1' : '0'), $extra), $url);
        if ($fragment !== '') $url .= '#' . rawurlencode($fragment);
        nocache_headers();
        if (wp_safe_redirect($url)) exit;
        wp_die(esc_html($message), 'Delnavazan', array('response' => $error ? 400 : 200, 'back_link' => true));
    }

    /** @return array<string,string> */
    private static function introFormValues(array $post): array {
        $values = array();
        foreach (array('student_id', 'course_id', 'teacher_id', 'local_date', 'local_start_time', 'schedule_timezone', 'agreement_channel', 'agreement_reference', 'agreement_at', 'override_reason_code', 'staff_reason') as $key) {
            $values[$key] = sanitize_text_field((string) ($post[$key] ?? ''));
        }
        return $values;
    }

    private static function safeMessage(\Throwable $exception, string $failureReference = ''): string {
        $message = $exception->getMessage();
        // A PHP Error is an internal defect, never user input. Say so plainly instead of
        // presenting an opaque reference for something the administrator cannot influence.
        if ($exception instanceof \Error) {
            return 'The platform failed internally while processing this action. Nothing was saved. '
                . ($failureReference !== '' ? 'Give support this reference: ' . $failureReference : 'Contact support.');
        }

        if (str_starts_with($message, 'Booking Request compensation failed')) {
            return 'The failed booking could not be fully cleaned up. Contact support with the reference.';
        }
        return match ($message) {
            'allocation_busy','teacher_busy' => 'Another booking change is being committed for this Teacher. Nothing was changed; retry in a moment.',
            'Unauthorized' => 'You no longer have permission for this action.',
            'attendance_status_invalid' => 'Choose one of the available canonical attendance statuses.',
            'attendance_cause_code_invalid' => 'Choose a cancellation cause when the status is Cancelled, and clear it for every other status.',
            'delivery_cause_code_invalid' => 'A cancelled occurrence requires one of the controlled cancellation causes.',
            'attendance_correction_reason_required' => 'Record a short correction reason (3 to 500 characters) for this attendance action.',
            'attendance_status_audit_failed' => 'The attendance change was recorded, but its audit note could not be saved. Retry the same status action to save the evidence; canonical idempotency prevents duplicate settlement or remuneration.',
            'attendance_evidence_reference_required' => 'Record the evidence reference for this attendance action.',
            'attendance_evidence_channel_invalid' => 'That attendance evidence channel is not allowed.',
            'attendance_command_key_required' => 'The attendance form expired. Reload the class and try again.',
            'attendance_observed_at_invalid' => 'The attendance observation time is not a valid UTC instant.',
            'canonical_occurrence_required' => 'This class has no scheduled applicable occurrence, so its attendance cannot be changed.',
            'occurrence_not_started' => 'The class has not started yet, so attendance cannot be recorded.',
            'occurrence_not_ended' => 'The class has not ended yet, so attendance cannot be recorded.',
            'canonical_lesson_cancelled' => 'The class was cancelled, so attendance cannot be confirmed.',
            'canonical_delivery_integrity_conflict' => 'The attendance and delivery evidence for this class is inconsistent, so nothing was changed.',
            'canonical_attendance_case_required' => 'This action needs an existing attendance case for the class.',
            'canonical_attendance_integrity_conflict' => 'The attendance evidence for this class is incomplete or inconsistent, so nothing was changed.',
            'attendance_case_not_confirmable' => 'This attendance case is already final or is not in a state that allows that decision.',
            'academy_obligation_cannot_be_removed' => 'An academy obligation already exists for this class; it cannot be removed through the attendance selector.',
            'completion_reconciliation_cannot_be_undone' => 'This non-delivery reconciliation cannot be undone through the attendance selector.',
            'lesson_delivery_review_required' => 'The class has an unresolved attendance review, so it cannot be completed until that review is resolved.',
            'lesson_not_delivered' => 'The class is recorded as not delivered, so it cannot be completed.',
            'canonical_truth_conflict' => 'The recorded delivery truth conflicts with that attendance status. Review the class delivery record before changing it.',
            'delivery_outcome_exists' => 'This class already has a recorded attendance outcome; change it through the canonical correction path.',
            'attendance_settlement_not_pending' => 'This attendance case is not waiting for settlement, so it cannot be settled again.',
            'expected_case_version_required' => 'The attendance case version is missing. Reload the class and try again.',
            'stale_case_version' => 'The attendance case changed while you were reviewing it. Reload the class and try again; nothing was changed.',
            'occurrence_before_cutover' => 'This class occurred before the attendance policy cutover, so it cannot be changed here.',
            'cutover_policy_required' => 'No attendance cutover policy covers this class yet, so its attendance cannot be changed here.',
            'attendance_rule_version_unknown' => 'This attendance case uses an unsupported policy version. Review it in the protected attendance queue.',
            'schedule_required_for_delivery_outcome' => 'This class has no scheduled occurrence to record attendance against.',
            'lesson_not_delivery_recordable' => 'The class cannot take that attendance outcome in its current state.',
            'stale_lesson_state' => 'The class changed while you were looking at it. Reload the class and try again.',
            'lesson_completed_reconciliation_required' => 'The class is already completed; use the canonical reconciliation path for that outcome.',
            'teacher_slot_conflict' => 'The Teacher already has a class at that time. Choose another slot; nothing was double-booked.',
            'student_slot_conflict' => 'The Student already has an overlapping booking or class. Choose another time; nothing was duplicated.',
            'student_instrument_already_enrolled' => 'This Student already has an active enrolment for this instrument. An introductory lesson was not created.',
            'historical_enrolment_required' => 'Choose a historical (pre-canonical) enrolment to retire. Canonical enrolments are never retired from this form.',
            'historical_enrolment_note_required' => 'Record a short note explaining why this historical enrolment is being retired (3 to 500 characters).',
            'historical_enrolment_has_lineage' => 'That historical enrolment already carries canonical lineage, so it is live history rather than a leftover import. Review it in the Enrolments workspace instead of retiring it.',
            'historical_enrolment_has_lessons' => 'That historical enrolment still owns classes that have not been archived. Archive or move those classes first; nothing was retired.',
            'historical_enrolment_audit_failed' => 'The retirement evidence could not be saved, so the enrolment was not archived. Nothing changed; retry in a moment.',
            'historical_enrolment_archive_failed' => 'The enrolment could not be archived. Nothing changed; retry in a moment.',
            'Choose an active introductory Course' => 'Choose the introductory Course for this instrument. A standard Course cannot carry an introductory booking.',
            'Choose an active Student', 'Student, Course and Teacher are required' => 'Choose an active Student, the introductory Course and the Teacher who agreed.',
            'The Teacher already has a class at that time. Choose another slot.' => 'The Teacher already has a class at that time. Choose another slot; nothing was double-booked.',
            'The Teacher has a reserved continuation slot at that time. Choose another slot.' => 'That slot is reserved for a Teacher continuation. Choose another slot or clear the hold first.',
            'Choose a future introductory time' => 'Choose a future introductory time.',
            'This local time does not exist in the chosen timezone' => 'That local time does not exist in the chosen timezone (daylight-saving gap). Choose another time.',
            'Valid local date required', 'Valid local time required' => 'Choose a valid local date and start time.',
            'The Teacher is not ready to accept bookings' => 'This Teacher is not ready to accept bookings yet. Complete their onboarding or choose another Teacher.',
            'Select the availability-preference override reason' => 'That time is outside the Teacher availability you recorded. Choose a covered time, or select an availability override reason.',
            'The Teacher already has a reserved class or continuation slot at that time. Choose another slot.' => 'That slot is reserved by another class or a continuation hold. Choose another slot.',
            'The Teacher is not eligible for the introductory Course' => 'This Teacher is not eligible for that introductory Course.',
            'A valid active introductory Course is required for this request' => 'The request has no active introductory Course. Fix the request before matching a Teacher.',
            'Choose one of the requested times' => 'Choose one of the Student requested times.',
            'The chosen time must be in the future' => 'The chosen time must be in the future.',
            'Resolve the student identity before confirming a Teacher match' => 'Resolve the Student identity before confirming a Teacher.',
            'Record how the Teacher agreed', 'Record an attributable Teacher agreement reference' => 'Record how and when the Teacher agreed, with a reference.',
            'Teacher agreement time must be a valid past or present UTC instant' => 'The Teacher agreement time must be a valid past or present UTC instant.',
            'Record the staff reason for this manual match' => 'Record the staff reason for this booking.',
            'Student occupancy read failed' => 'The Student calendar could not be checked. No change was saved; retry in a moment.',
            'Booking Request persistence failed' => 'The booking request could not be saved. No change was saved; retry.',
            'Booking Request contact snapshot persistence failed' => 'The Student contact snapshot could not be saved. Review the Student contact fields and retry.',
            'Booking Request requested time persistence failed' => 'The selected time could not be saved. No change was saved; retry or choose another time.',
            'Idempotency persistence failed','Idempotency completion failed','Idempotency operation unavailable' => 'The booking attempt could not be finalized. Reload the page and try again; no change was saved.',
            'Introductory booking request could not be resolved' => 'The booking request could not be resolved after creation. Check the Student’s requests before retrying.',
            'Introductory booking time could not be resolved' => 'The booking time could not be resolved after creation. Check the Student’s requests before retrying.',
            'active_future_schedule_exists' => 'This Enrolment still has future scheduled classes. Cancel or reschedule them before changing the Teacher assignment.',
            'intro_not_finished' => 'The introductory lesson has not finished yet.',
            'intro_outcome_already_recorded' => 'A different outcome is already recorded for this introductory lesson.',
            'intro_lesson_transaction_failed' => 'The introductory Lesson completion could not open its database transaction, so nothing was changed.',
            'intro_lesson_commit_failed' => 'The introductory Lesson completion could not be committed, so nothing was changed.',
            'intro_correction_finance_evidence_failed' => 'The correction was rolled back because related Finance evidence could not be checked safely. Nothing was changed; retry or review the Finance records.',
            'post_intro_invitation_expired' => 'The continuation window has expired.',
            'stale_schedule_version' => 'The class schedule changed while you were editing. Reload and review the current version.',
            'schedule_start_not_future' => 'Choose a future class time.',
            'Booking confirmation changed concurrently' => 'This introductory booking changed while you were editing. Reload and review the current confirmation before acting.',
            'Booking delivery is not recoverable' => 'The Teacher acceptance is recorded, but this delivery is no longer recoverable. Review the canonical case before taking further action.',
            'Booking delivery no longer owns this confirmation' => 'The booking was reassigned after the failure. Classroom retry was refused to avoid a duplicate class; review the current Teacher assignment.',
            'Booking allocation has been superseded' => 'A newer Teacher allocation exists for this request. Classroom retry was refused to avoid a duplicate class or offer.',
            'Booking request is no longer pending' => 'This booking request is no longer pending. Reload the case and review its current state.',
            'Booking request is no longer active' => 'This request is cancelled, superseded or no longer active. A failed classroom cannot be resurrected.',
            'meet_booking_ended' => 'The introductory class time has already passed. A new booking is required instead of a classroom retry.',
            'A current booking confirmation is required for classroom retry' => 'Reload the case and use the current confirmation before retrying classroom creation.',
            'intro_booking_confirmation_required' => 'A confirmed introductory booking is required before this action.',
            'intro_lesson_not_reschedulable' => 'This introductory lesson can no longer be rescheduled.',
            'Choose an active Enrolment with a current Term and assigned Teacher' => 'Choose an active Enrolment that already has a current Term and an assigned Teacher.',
            'standard_allocation_exhausted' => 'This Term has no remaining standard class allocation. Use a replacement or start a new Term.',
            'standard_funding_exhausted' => 'The funded allocation for this Term is exhausted; a standard class cannot be added.',
            'intro_not_completed' => 'Record the introductory outcome (or an audited skip-intro decision) before converting this arrangement to an Enrolment.',
            'intro_payment_pending' => 'The introductory payment is still pending. Settle or refund it in Finance, then run the agreement again. No Enrolment or classes were created.',
            'intro_projection_pending' => 'The introductory classroom is not confirmed yet. Retry after the provider projection completes. No Enrolment or classes were created.',
            'intro_booking_not_confirmed' => 'The introductory booking is not confirmed. Review its current state before running the agreement.',
            'student_acceptance_capacity_unresolved' => 'The Student is not classified as an adult or a minor. Classify acceptance capacity first, then run the agreement again.',
            'continuation_case_missing' => 'The post-intro continuation record is incomplete. Review the post-intro preparation, then retry.',
            'continuation_reservation_required' => 'The first regular class slot has no active reservation. Review the post-intro preparation, then retry.',
            'commercial_pattern_exists' => 'An active recurring pattern already exists for this Student and Course. Review the existing pattern before creating another.',
            'post_intro_invitation_not_ready' => 'The post-intro preparation is not ready. Review its state, then retry.',
            'post_intro_invitation_not_found' => 'The post-intro preparation could not be found for this request.',
            'post_intro_preparation_unavailable' => 'The post-intro preparation is unavailable. Review the case and retry.',
            'post_intro_preparation_failed' => 'The post-intro preparation failed. Open the protected Post-intro diagnostics for the exact reason.',
            'manual_payment_evidence_reference_required' => 'Enter the receipt or verified reference for the offline payment.',
            'teacher_not_eligible_for_standard_course' => 'This Teacher is not eligible for the Student’s standard Course. Choose an eligible Teacher or correct eligibility first.',
            'standard_course_unresolved' => 'The standard Course for this instrument is not uniquely configured. Fix the Catalogue, then retry.',
            'commercial_product_unresolved' => 'The commercial product for the standard Course is not uniquely configured. Fix the Catalogue, then retry.',
            'commercial_price_unresolved' => 'No price is configured for this Student’s region and product. Fix the Catalogue, then retry.',
            'plan_choice_conflict' => 'The Student already chose a different payment plan. Choose that plan or review the existing offer before retrying.',
            'plan_change_unavailable' => 'The plan cannot change because this offer is already being paid, its hold has expired, or its payment link could not be cancelled. Review the payment state before retrying.',
            'plan_unavailable' => 'The requested payment plan is not available for this offer. Choose another plan.',
            'plan_quote_stale' => 'The commercial quote changed while you were working. Reload the case and retry.',
            'commercial_offer_exists' => 'A live commercial offer already exists for this continuation. Review it instead of creating another.',
            'commercial_obligation_missing' => 'The commercial offer has no payable obligation. Review the offer before recording a payment.',
            'replacement_allocation_exhausted' => 'This Term has no remaining replacement allowance.',
            'stale_teacher_assignment' => 'The Teacher assignment changed while you were working. Reload and review the current Enrolment.',
            'canonical_enrolment_required' => 'This Enrolment is not eligible for a canonical class.',
            'canonical_term_required' => 'The selected Term is no longer current for this Enrolment.',
            'Choose a valid service-area timezone' => 'Choose one of the service-area timezones before saving.',
            'Choose a valid local date and start time' => 'Choose a valid local date and a start time from the list.',
            'Choose a future introductory time' => 'Choose a future introductory time.',
            'Teacher agreement time must be a valid past or present UTC instant' => 'Record the Teacher agreement time as a valid past or present time.',
            'Record how the Teacher agreed' => 'Choose how the Teacher agreed to this time.',
            'Record an attributable Teacher agreement reference' => 'Record a reference that identifies the Teacher agreement.',
            'Record the staff reason for this manual match' => 'Record the staff reason for this manual match.',
            'Select the availability-preference override reason' => 'Select the override reason, or choose a time inside the Teacher’s declared availability.',
            'This local time does not exist in the chosen timezone' => 'That local time does not exist in the chosen timezone. Choose another time.',
            'The Teacher is not ready to accept bookings' => 'This Teacher is not ready to accept bookings yet.',
            'The Teacher is not eligible for the introductory Course' => 'This Teacher is not eligible for the introductory Course.',
            'Requested interval overlaps Student quiet hours' => 'That time is inside the Student’s quiet hours. Choose a different time.',
            'Booking Request rate limited' => 'Too many booking attempts were made in a short time. Wait a few minutes, then try again.',
            'Idempotency conflict' => 'This form submission was already processed differently. Reload the page before trying again.',
            'The Teacher already has a class at that time. Choose another slot.' => 'The Teacher already has a class at that time. Choose another slot; nothing was double-booked.',
            'The Teacher has a reserved continuation slot at that time. Choose another slot.' => 'The Teacher has a reserved continuation slot at that time. Choose another slot.',
            'The Student already has a class at that time. Choose another slot.' => 'The Student already has a class at that time. Choose another slot.',
            'A payment reminder was already created in the last 24 hours' => 'A payment reminder was already created in the last 24 hours. No duplicate was queued.',
            'A link was sent less than 24 hours ago. Use Send reminder when a reminder is appropriate.' => 'A payment link was sent less than 24 hours ago. Use Send reminder if a reminder is appropriate.',
            'Verified payment already exists; no payment prompt is permitted' => 'Verified payment already exists. No payment prompt is permitted.',
            'The continuation is not in an open decision or payment period' => 'The continuation is not in an open decision or payment period.',
            default => \Delnavazan\Platform\Admin\OperatorRefusalCopy::sentence($message) ?? (preg_match('/^(?:The|A|An|This|No|Choose|Resolve|Record|Verified|Confirm|Select|Enter|Cannot)\b.{8,220}$/u', $message) === 1
                ? $message
                : (str_starts_with($message, 'teacher_') || str_contains($message, 'required')
                    ? ucfirst(str_replace('_', ' ', $message)) . '.'
                    : 'The action could not be completed; no change was saved.' . ($failureReference !== '' ? ' Reference: ' . $failureReference . '.' : ''))),
        };
    }

    /** Apply one selected canonical attendance status from any class form on the workspace. */
    private static function applyAttendanceStatusFromPost(int $classId, string $status, array $post): string {
        if ($classId < 1) throw new \InvalidArgumentException('Choose a class first.');
        $scheduleVersionId = absint($post['schedule_version_id'] ?? 0);
        if ($scheduleVersionId < 1) {
            $version = (new CanonicalLessonScheduleRepository())->applicableVersion($classId);
            if (!$version) throw new \InvalidArgumentException('canonical_occurrence_required');
            $scheduleVersionId = (int) $version->id;
        }
        $result = (new AcademyClassCommandService())->applyAttendanceStatus(
            $classId,
            $scheduleVersionId,
            $status,
            sanitize_text_field((string) ($post['evidence_reference'] ?? '')),
            sanitize_textarea_field((string) ($post['correction_reason'] ?? '')),
            sanitize_key((string) ($post['cause_code'] ?? ''))
        );
        return (string) ($result['message'] ?? 'Canonical attendance status applied.');
    }

    private static function requireCap(string $capability): void {
        if (!current_user_can($capability)) throw new \RuntimeException('Unauthorized');
    }

    private static function requireOfferCaps(): void {
        foreach (array('dzn_manage_courses','dzn_manage_teaching_eligibility','dzn_manage_commercial_catalogue') as $capability) {
            if (!current_user_can($capability)) wp_die('Instrument offer authority required', 'Delnavazan', array('response'=>403));
        }
    }

    private static function notFound(string $message): void {
        echo '<div class="wrap dzn-enrolment"><p><a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE)) . '">← Back to Enrolment</a></p><div class="dzn-empty-state"><h1>' . esc_html($message) . '</h1><p>The record may have been archived or is no longer available.</p></div></div>';
    }
}
