<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\View\AcademyTabView;
use Delnavazan\Platform\Core\Application\AcademyClassCommandService;
use Delnavazan\Platform\Core\Application\AcademyIntroCommandService;
use Delnavazan\Platform\Core\Application\AcademyQuickActionService;
use Delnavazan\Platform\Core\Application\AcademySnapshotReadService;
use Delnavazan\Platform\Core\Application\AcademyTabReadService;
use Delnavazan\Platform\Core\Application\AcademyTableSort;
use Delnavazan\Platform\Core\Application\CanonicalStandardClassCreationService;
use Delnavazan\Platform\Core\Application\CanonicalAcademyObligationReplacementService;
use Delnavazan\Platform\Core\Application\DirectTermContinuationService;
use Delnavazan\Platform\Core\Application\EnrolmentWorkspaceReadService;

/**
 * The Enrolments tab: the joined introduction and enrolment ledger.
 *
 * The Academy's introduction commands are total-override operator decisions:
 * Create, Cancel, Reschedule and Allocate. Each command re-reads and locks its
 * records, writes the normal workflow records in the background, and returns to
 * this tab. It never hands the operator to another screen.
 */
final class AcademyTabController {
    public const PAGE = 'dzn-academy';
    public const ACTION = 'dzn_academy_row_action';
    public const CAP = Menu::ENROLMENT_WORKSPACE_CAP;

    /** Operator sentences for Academy command refusals that can reach this controller. */
    private const REFUSAL_SENTENCES = array(
        'Unauthorized' => 'You no longer have permission for this action.',
        'intro_lesson_not_allocatable' => 'Only a confirmed or active introduction can be allocated to another Teacher.',
        'intro_rebook_payment_exists' => 'That introduction already holds a payment, so it cannot be rebooked. Resolve the payment first, then book a new introduction.',
        'intro_rebook_checkout_active' => 'The original introductory payment page is still open and could still take money, so the introduction was not rebooked. Close or let that payment page expire first.',
        'intro_rebook_checkout_unverified' => 'The original payment page could not be proved closed, so the introduction was not rebooked. Reconcile the payment first, then retry.',
        'intro_rebook_checkout_history_changed' => 'The original payment attempt history changed while the introduction was being rebooked. Reload the Enrolments tab; nothing was changed.',
        'intro_rebook_original_changed' => 'The original introduction changed while it was being rebooked. Reload the Enrolments tab; nothing was changed.',
        'intro_rebook_read_failed' => 'The original introduction could not be read safely, so nothing was changed. Retry in a moment.',
        'intro_rebook_audit_write_failed' => 'The rebooking evidence could not be saved, so the introduction was not replaced.',
        'intro_rebook_not_eligible' => 'This introduction is no longer waiting for a rebooking decision. Reload the Enrolments tab.',
        'intro_rebook_in_progress' => 'Another rebooking of this introduction is already running. Wait for it to finish, then reload the Enrolments tab.',
        'intro_rebook_transaction_start_failed' => 'The rebooking could not start safely, so nothing was changed. Retry in a moment.',
        'intro_rebook_commit_failed' => 'The rebooking could not be committed, so nothing was changed. Retry in a moment.',
        'intro_rebook_replay_unavailable' => 'This introduction was already rebooked, but its replacement can no longer be read. Review the ledger before trying again.',
        'intro_rebook_replacement_missing' => 'The replacement introduction was not created, so nothing was changed.',
        'intro_rebook_already_replaced' => 'This introduction was already replaced by a different rebook. Reload the Enrolments tab; no second replacement was created.',
        'intro_rebook_original_closure_failed' => 'The original introduction could not be verified as closed, so the replacement was rolled back.',
        'intro_rebook_continuation_required' => 'The completed introduction has no verifiable continuation to close, so it cannot be rebooked here.',
        'intro_rebook_hold_still_active' => 'The original continuation hold is still active, so the replacement was rolled back.',
        'intro_rebook_offer_still_live' => 'The original unpaid plan is still live, so the replacement was rolled back.',
        'intro_rebook_preparation_close_failed' => 'The original continuation preparation could not be closed, so the replacement was rolled back.',
        'intro_rebook_continuation_integrity_conflict' => 'The original continuation record could not be verified, so the replacement was rolled back. Review it on the Post-intro automation page.',
        'continuation_override_audit_failed' => 'The continuation could not be closed because the override evidence could not be saved. Nothing was changed.',
        'legacy_review_required' => 'This Student still holds a historical (pre-canonical) enrolment for this instrument, so a new canonical enrolment cannot be opened over it. Retire that historical enrolment first (the academy imported-enrolment retirement procedure), then start the enrolment again.',
        'source_integrity_conflict' => 'The accepted arrangement no longer matches its own Course or Teacher records, so no enrolment was created. Review the arrangement in the Enrolments workspace before trying again.',
        'source_not_final' => 'The accepted arrangement is not final yet, so no enrolment was created. Confirm the arrangement first, then start the enrolment.',
        'intro_allocation_audit_write_failed' => 'The allocation evidence could not be saved, so the Teacher allocation was not completed.',
        'student_instrument_already_enrolled' => 'The Student already has an active enrolment for that instrument, so another introduction is not created.',
        'student_slot_conflict' => 'The Student already has a class or booking at that time.',
        'teacher_slot_conflict' => 'The Teacher already has a reserved class or continuation slot at that time.',
        'post_intro_invitation_not_found' => 'There is no post-intro continuation for this introduction yet.',
        'post_intro_invitation_not_ready' => 'The continuation is not in an open decision or payment period.',
        'post_intro_invitation_expired' => 'The continuation reservation has expired, so the payment step cannot be opened from here.',
        'continuation_reopen_not_eligible' => 'This introduction cannot be reopened: it is not a delivered, lapsed continuation without payment.',
        'continuation_reopen_not_lapsed' => 'This payment window is still open, or the plan is no longer an issued plan.',
        'continuation_reopen_payment_exists' => 'This plan already holds a payment, so its window cannot be reopened.',
        'continuation_reopen_offer_required' => 'There is no issued plan to reopen for this continuation.',
        'continuation_reopen_days_invalid' => 'Choose a payment window between 3 and 14 days.',
        'post_intro_reopen_audit_failed' => 'The reopen evidence could not be saved, so the payment window was not changed.',
        'plan_unavailable' => 'That payment plan is not available for this Student and Course.',
        'plan_choice_conflict' => 'A different payment plan is already recorded for this continuation.',
        'continuation_closed' => 'The Student already closed this continuation.',
        'continuation_course_conflict' => 'The continuation Course does not match the recorded introduction.',
        'continuation_arrangement_ambiguous' => 'More than one accepted arrangement matches this Student, Teacher and Course, so the decision needs manual review.',
        'introductory_lesson_required' => 'This introduction has no canonical introductory lesson to close.',
        'introductory_occurrence_not_ended' => 'The introduction has not ended yet, so it cannot be closed as not converting.',
        'confirmed_intro_booking_required' => 'The linked introduction booking is not confirmed, so the decision cannot be recorded.',
        'intro_decline_audit_write_failed' => 'The decline evidence could not be saved, so the introduction was not closed.',
        'canonical_lesson_required' => 'Only a class in a running enrolment can be changed from here.',
        'lesson_not_delivery_recordable' => 'This class cannot take an attendance outcome in its current state.',
        'stale_lesson_state' => 'The class changed while you were looking at it. Reload the Enrolments tab and try again.',
        'delivery_outcome_exists' => 'This class already has a recorded attendance outcome.',
        'schedule_required_for_delivery_outcome' => 'This class has no scheduled occurrence to record attendance against.',
        'occurrence_not_started' => 'The class has not started yet, so attendance cannot be recorded.',
        'occurrence_not_ended' => 'The class has not ended yet.',
        'canonical_occurrence_required' => 'This class has no scheduled occurrence, so its attendance cannot be confirmed.',
        'attendance_case_not_confirmable' => 'This attendance case is already settled or is waiting for a different review decision.',
        'attendance_evidence_reference_required' => 'Record the evidence reference for this attendance confirmation.',
        'attendance_observed_at_invalid' => 'The attendance observation time is not a valid UTC instant.',
        'attendance_evidence_channel_invalid' => 'That attendance evidence channel is not allowed.',
        'attendance_command_key_required' => 'The attendance form expired. Reload the Enrolments tab and try again.',
        'attendance_status_invalid' => 'Choose one of the available canonical attendance statuses.',
        'attendance_cause_code_invalid' => 'Choose a cancellation cause when the status is Cancelled, and clear it for every other status.',
        'cancellation_reason_invalid' => 'Choose one of the listed cancellation reasons.',
        'attendance_correction_reason_required' => 'Record a short correction reason (3 to 500 characters) for this attendance action.',
        'attendance_status_audit_failed' => 'The attendance change was recorded, but its audit note could not be saved. Retry the same status action to save the evidence; canonical idempotency prevents duplicate settlement or remuneration.',
        'attendance_settlement_not_pending' => 'This attendance case is not waiting for settlement, so it cannot be settled again.',
        'expected_case_version_required' => 'The attendance case version is missing. Reload the Enrolments tab and try again.',
        'stale_case_version' => 'The attendance case changed while you were reviewing it. Reload the Enrolments tab and try again; nothing was changed.',
        'occurrence_before_cutover' => 'This class occurred before the attendance policy cutover, so it cannot be changed through this selector.',
        'cutover_policy_required' => 'No attendance cutover policy covers this class yet, so its attendance cannot be confirmed from here.',
        'attendance_rule_version_unknown' => 'This attendance case uses an unsupported policy version. Review it in the protected attendance queue.',
        'canonical_truth_conflict' => 'The recorded delivery truth conflicts with that attendance status. Review the class delivery record before changing it.',
        'canonical_delivery_integrity_conflict' => 'The attendance and delivery evidence for this class is inconsistent, so nothing was changed.',
        'lesson_delivery_review_required' => 'The class has an unresolved attendance review, so it cannot be completed until that review is resolved.',
        'lesson_not_delivered' => 'The class is recorded as not delivered, so it cannot be completed.',
        'academy_obligation_cannot_be_removed' => 'An academy obligation already exists for this class; use the canonical reconciliation authority instead of removing it from the attendance selector.',
        'completion_reconciliation_cannot_be_undone' => 'This non-delivery reconciliation cannot be undone through the attendance selector; use the canonical correction authority.',
        'canonical_attendance_case_required' => 'No attendance case exists for this class yet, so attendance cannot be confirmed from here.',
        'canonical_attendance_integrity_conflict' => 'The attendance evidence for this class is incomplete or inconsistent, so it was not confirmed.',
        'canonical_lesson_cancelled' => 'The class was cancelled, so attendance cannot be confirmed.',
        'lesson_completed_reconciliation_required' => 'The class is already completed; a delivered outcome needs the reconciliation path.',
        'stale_schedule_version' => 'The class schedule changed while you were looking at it. Reload the Enrolments tab and try again.',
        'lesson_not_schedulable' => 'This class cannot be rescheduled in its current state.',
        'schedule_start_not_future' => 'The new class time must be in the future.',
        'schedule_unchanged' => 'The new class time is the same as the current time.',
        'stale_teacher_assignment' => 'The Teacher assignment changed while you were looking at it. Reload the Enrolments tab.',
        'teacher_not_available' => 'The Teacher is not available at that time.',
        'teacher_unavailable' => 'The Teacher is not available at that time.',
        'enrolment_not_schedulable' => 'This enrolment cannot be rescheduled in its current state.',
        'term_not_current' => 'Only a class in the current Term can be changed.',
        'transition_not_allowed' => 'The class is not in a state where that action is allowed.',
        'applicable_term_exists' => 'A current or authorised Term already exists for that enrolment. Close it before creating the next Term.',
        'active_legacy_enrolment_exists' => 'An active imported or legacy Enrolment already exists for this Student, Course and Teacher. Reconcile or retire the legacy Enrolment before creating a direct renewal.',
        'direct_term_required' => 'The selected enrolment is not a direct renewal enrolment.',
        'canonical_source_term_required' => 'The term is not a live canonical term, or it has been archived.',
        'manual_payment_ingest_authority_required' => 'Recording an offline payment needs both the payment-execution and the payment-evidence ingestion authorities.',
        'manual_payment_received_on_required' => 'Record the date the payment was received, as YYYY-MM-DD.',
        'manual_payment_offer_required' => 'The offer could not be found. Send the payment link first.',
        'manual_payment_obligation_required' => 'There is no unpaid obligation on this offer.',
        'direct_term_identity_conflict' => 'This Student, Course or Teacher does not match the direct enrolment that already exists. Review the enrolment before retrying.',
        'direct_term_integrity_conflict' => 'The existing enrolment state could not be verified, so no Term or class was created.',
        'direct_term_enrolment_not_activatable' => 'The direct enrolment is not in a state that can be activated.',
        'direct_term_term_not_activatable' => 'The Term is not in a state that can be activated.',
        'direct_term_not_fundable' => 'This Term cannot take a payment link: it is not the single applicable unfunded Term, or the historical import already records it as paid.',
        'direct_term_sessions_incomplete' => 'This Term must have exactly 12 eligible scheduled sessions before a payment link can be issued.',
        'direct_term_teacher_mismatch' => 'Every scheduled session must belong to the Term\'s assigned Teacher before a payment link can be issued.',
        'direct_term_payment_link_audit_failed' => 'The payment-link evidence could not be saved, so the link was not issued. Retry in a moment.',
        'direct_term_request_key_required' => 'The payment-link form expired. Reload the Enrolments tab and try again.',
        'direct_term_payment_already_accepted' => 'This payment link is already accepted or being settled, so a new link was not sent. Review the Term funding instead.',
        'direct_term_payment_link_delivery_audit_failed' => 'The payment-link delivery result could not be saved in the audit trail. Check the Term record before resending.',
        'instalment_due_date_schedule_unavailable' => 'This Term has no authoritative Lesson 7 schedule for the second-instalment deadline, so no two-instalment payment link was issued. Fix the class schedule first.',
        'direct_term_checkout_open' => 'A payment is already being collected for this Term, so its schedule or classes cannot be changed. Wait for checkout to complete or expire.',
        'commercial_product_unresolved' => 'This Course has no single active standard product, so it cannot be priced. Fix the Course catalogue first.',
        'commercial_price_required' => 'This Student\'s country has no standard price configured for the Course product. Set the regional price in Finance settings first.',
        'commercial_offer_exists' => 'A live payment offer already exists for this Term. Reload the Enrolments tab; the existing offer is kept.',
        'commercial_course_continuity_conflict' => 'The Course of the Term does not match the Course product, so no payment link was issued.',
        'commercial_pattern_exists' => 'Another active recurring pattern already exists for this Student and Course, so no second pattern was created.',
        'anchor_schedule_required' => 'Schedule the first class before creating the recurring pattern.',
        'plan_unavailable' => 'That payment plan is not available.',
        'plan_change_unavailable' => 'The payment plan cannot be changed because the offer is already being paid or its payment page could not be closed. Review the payment state before retrying.',
        'stale_term_state' => 'The Term changed while you were looking at it. Reload the Enrolments tab and try again.',
        'canonical_term_required' => 'Only a canonical Term can be created or changed from here.',
        'canonical_enrolment_required' => 'The selected enrolment is no longer a canonical enrolment.',
        'enrolment_not_applicable' => 'That enrolment is not in a state where a Term can be created.',
        'standard_allocation_exhausted' => 'This Term has no remaining standard-class allocation.',
        'standard_funding_exhausted' => 'The funded standard-class allowance for this Term is exhausted.',
        'continuation_case_missing' => 'The continuation record no longer exists, so the introduction cannot be closed from here.',
        'continuation_case_lesson_missing' => 'The introductory lesson bound to this continuation no longer exists, so the introduction cannot be closed from here.',
        'continuation_case_occurrence_changed' => 'This introduction was rescheduled after its continuation record was created, so the continuation can no longer be closed from the Enrolments tab. Review it on the Post-intro automation page.',
        'continuation_case_source_changed' => 'This introduction was reallocated to a different Teacher after its continuation record was created, so the continuation can no longer be closed from the Enrolments tab. Review it on the Post-intro automation page.',
        'continuation_case_decision_missing' => 'The continuation record is incomplete: its decision history does not match its current state. Review it on the Post-intro automation page.',
        'continuation_case_lineage_changed' => 'The enrolment or Teacher assignment behind this continuation changed after the record was created, so the continuation can no longer be closed from the Enrolments tab. Review it on the Post-intro automation page.',
        'continuation_not_active' => 'This introduction is not set to continue with the same Teacher, so the first regular class cannot be moved here.',
        'commercial_pattern_required' => 'The recurring pattern for this enrolment is missing; it must be re-established before the slot can move.',
        'intro_occurrence_history_locked' => 'This introduction already has a recorded outcome, so its history is locked and its time cannot be changed. Move the first regular class instead.',
        'historical_occurrence_evidence_missing' => 'The recorded introduction time cannot be reconstructed from the available records. Attest the historical occurrence from the Academy case to proceed.',
        'intro_occurrence_attestation_date_required' => 'Choose a valid local date for the historical occurrence.',
        'intro_occurrence_attestation_time_required' => 'Choose a valid local start time for the historical occurrence.',
        'intro_occurrence_attestation_outcome_required' => 'This introduction has no recorded outcome, so its occurrence cannot be attested yet.',
        'intro_occurrence_attestation_out_of_order' => 'The attested start must be before the recorded delivery end time.',
        'intro_occurrence_attestation_time_invalid' => 'That date and time do not exist or are ambiguous in the chosen timezone.',
        'intro_occurrence_attestation_audit_failed' => 'The occurrence attestation could not be saved, so nothing was changed.',
        'first_regular_class_date_required' => 'Choose a valid local date for the first regular class.',
        'first_regular_class_time_required' => 'Choose a valid local start time for the first regular class.',
        'first_regular_class_not_found' => 'The first regular class does not exist yet, so it cannot be moved.',
        'intro_first_class_move_audit_failed' => 'The first-class move could not be recorded, so nothing was changed.',
        'continuation_slot_wall_date_required' => 'Choose a valid local date for the replacement weekly slot.',
        'continuation_slot_wall_time_required' => 'Choose a valid local start time for the replacement weekly slot.',
        'first_regular_slot_not_future' => 'The replacement weekly slot must be in the future.',
        'commercial_pattern_wall_date_required' => 'Choose a valid local date for the replacement weekly slot.',
        'commercial_pattern_wall_time_required' => 'Choose a valid local start time for the replacement weekly slot.',
        'commercial_pattern_not_active' => 'The recurring class pattern is no longer active, so it cannot be moved.',
        'commercial_pattern_claims_exist' => 'Paid classes already exist for this pattern; move the first class from the Enrolments workspace instead.',
        'post_intro_resume_lock_unavailable' => 'The recovery engine is busy. Retry the resume in a moment.',
        'post_intro_resume_in_progress' => 'Another resume is already running for this introduction. Wait for it to finish and reload.',
        'post_intro_invitation_queue_missing' => 'The payment invitation queue record was missing and has been restored.',
        'post_intro_invitation_redelivery_required' => 'The payment invitation delivery failed and is being retried.',
        'checkout_sessions_stale' => 'The hosted checkout was stale and has been closed; the Student can pay in a fresh checkout.',
        'post_intro_activation_required' => 'Payment is verified but the classes were not scheduled; activation is resuming.',
        'post_intro_resume_failed' => 'The enrolment recovery failed. Review the recovery history on the Post-intro automation page.',
        'post_intro_slot_unresolved' => 'The continuation slot is still occupied. Free the slot or move the first regular class, then resume again.',
    );

    public static function register(): void {
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handlePost'));
    }

    public static function screen(): void {
        if (!current_user_can(self::CAP)) {
            wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        }
        $read = new AcademyTabReadService();
        $snapshotRead = new AcademySnapshotReadService();
        $canCancel = AcademyIntroCommandService::canCancel();
        $canOverride = AcademyIntroCommandService::canOverride();
        $canManualMatch = AcademyIntroCommandService::canManualMatch();
        $canRetire = AcademyIntroCommandService::canRetire();
        $canReactivate = AcademyIntroCommandService::canReactivate();
        $introSort = AcademyTableSort::normalise($_GET['intro_sort'] ?? '', $_GET['intro_dir'] ?? '', AcademyTableSort::INTRO_COLUMNS);
        $coordinationSort = AcademyTableSort::normalise($_GET['coordination_sort'] ?? '', $_GET['coordination_dir'] ?? '', AcademyTableSort::COORDINATION_COLUMNS);
        $enrolmentSort = AcademyTableSort::normalise($_GET['enrolment_sort'] ?? '', $_GET['enrolment_dir'] ?? '', AcademyTableSort::ENROLMENT_COLUMNS);
        $quickActions = array(
            'intro' => $canOverride,
            'class' => AcademyQuickActionService::canCreateClass(),
            'direct_renewal' => AcademyQuickActionService::canCreateDirectRenewal(),
            'instrument' => AcademyQuickActionService::canCreateInstrument(),
            'class_options' => array(),
            'direct_renewal_options' => array('students' => array(), 'courses' => array(), 'teachers' => array()),
            'class_options_failed' => false,
            'direct_renewal_options_failed' => false,
        );
        if ($quickActions['class']) {
            try {
                $quickActions['class_options'] = $snapshotRead->classEnrolmentOptions();
            } catch (\Throwable $error) {
                $quickActions['class_options_failed'] = true;
                error_log('[Delnavazan Academy quick actions] class options ' . get_class($error) . ': ' . $error->getMessage());
            }
        }
        if ($quickActions['direct_renewal']) {
            try {
                $workspaceRead = new EnrolmentWorkspaceReadService();
                $quickActions['direct_renewal_options'] = array(
                    'students' => $workspaceRead->studentOptions(),
                    'courses' => $workspaceRead->courseOptions(),
                    'teachers' => $workspaceRead->teacherOptions(),
                );
            } catch (\Throwable $error) {
                $quickActions['direct_renewal_options_failed'] = true;
                error_log('[Delnavazan Academy quick actions] direct renewal options ' . get_class($error) . ': ' . $error->getMessage());
            }
        }
        $intros = $read->canReadIntros() ? $read->intros(300, $introSort['key'], $introSort['direction'], $coordinationSort['key'], $coordinationSort['direction']) : null;
        $enrolments = $read->canReadEnrolments() ? $read->enrolments(300, $enrolmentSort['key'], $enrolmentSort['direction']) : null;
        $enrolmentHealth = $read->canReadEnrolments() ? $read->lastReadHealth() : array();
        AcademyTabView::render(
            $intros,
            $enrolments,
            self::notice(),
            ($canOverride || $canManualMatch) ? AcademyIntroCommandService::activeTeachers() : array(),
            $canCancel,
            $canOverride,
            $canOverride ? AcademyIntroCommandService::studentOptions() : array(),
            $canOverride ? AcademyIntroCommandService::introCourseOptions() : array(),
            array(
                'start' => AcademyIntroCommandService::canStartEnrolment(),
                'resend' => AcademyIntroCommandService::canResendPaymentLink(),
                'decline' => AcademyIntroCommandService::canDeclineContinuation(),
                'reopen' => AcademyIntroCommandService::canReopenContinuation(),
                'rebook' => $canOverride && AcademyIntroCommandService::canDeclineContinuation(),
                'resume' => AcademyIntroCommandService::canResumeEnrolment(),
                'move_first_class' => AcademyIntroCommandService::canMoveFirstClass(),
                'attest_occurrence' => AcademyIntroCommandService::canResumeEnrolment(),
            ),
            array(
                'absent' => AcademyClassCommandService::canMarkAbsent(),
                'cancel' => AcademyClassCommandService::canCancelClass(),
                'reschedule' => AcademyClassCommandService::canRescheduleClass(),
                'attendance' => AcademyClassCommandService::canChangeAttendance(),
                'owed_replacement' => AcademyClassCommandService::canScheduleOwedReplacement(),
            ),
            $snapshotRead->snapshot(),
            $quickActions,
            array('intro' => $introSort, 'coordination' => $coordinationSort, 'enrolment' => $enrolmentSort),
            $canManualMatch,
            $enrolmentHealth,
            $canRetire,
            $canReactivate
        );
    }

    /** One authenticated operator command. Every record id is re-read and locked server-side. */
    public static function handlePost(): void {
        if (!current_user_can(self::CAP)) {
            wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        }
        check_admin_referer(self::ACTION);

        $operation = sanitize_key((string) ($_POST['operation'] ?? ''));
        $requestId = absint($_POST['request_id'] ?? 0);
        $confirmationId = absint($_POST['confirmation_id'] ?? 0);
        $confirmationVersion = absint($_POST['confirmation_version'] ?? 0);

        $commands = new AcademyIntroCommandService();
        try {
            if ($operation === 'create_intro') {
                $result = $commands->create(
                    absint($_POST['student_id'] ?? 0),
                    absint($_POST['course_id'] ?? 0),
                    absint($_POST['teacher_id'] ?? 0),
                    sanitize_text_field((string) ($_POST['local_date'] ?? '')),
                    sanitize_text_field((string) ($_POST['local_start_time'] ?? '')),
                    sanitize_text_field((string) ($_POST['schedule_timezone'] ?? '')),
                    sanitize_textarea_field((string) ($_POST['staff_reason'] ?? '')),
                    sanitize_key((string) ($_POST['agreement_channel'] ?? '')),
                    sanitize_text_field((string) ($_POST['agreement_reference'] ?? '')),
                    sanitize_text_field((string) ($_POST['agreement_at'] ?? '')),
                    sanitize_text_field((string) ($_POST['idempotency_key'] ?? ''))
                );
            } elseif (in_array($operation, array('create_class', 'create_direct_renewal', 'create_instrument'), true)) {
                $idempotency = sanitize_text_field((string) ($_POST['idempotency_key'] ?? ''));
                if ($idempotency === '') throw new \InvalidArgumentException('The form expired. Reload the Enrolments tab and try again.');
                $actions = new AcademyQuickActionService();
                if ($operation === 'create_class') {
                    $result = $actions->createClass(array(
                        'term_assignment' => sanitize_text_field((string) ($_POST['term_assignment'] ?? '')),
                        'local_wall_date' => sanitize_text_field((string) ($_POST['local_wall_date'] ?? '')),
                        'local_wall_time' => sanitize_text_field((string) ($_POST['local_wall_time'] ?? '')),
                        'schedule_timezone' => sanitize_text_field((string) ($_POST['schedule_timezone'] ?? '')),
                        'duration_minutes' => absint($_POST['duration_minutes'] ?? 0),
                        'evidence_reference' => sanitize_text_field((string) ($_POST['evidence_reference'] ?? '')),
                        'evidence_at' => sanitize_text_field((string) ($_POST['evidence_at'] ?? '')),
                    ), $idempotency);
                    if (array_key_exists('scheduled', $result) && $result['scheduled'] === false) {
                        $result['message'] = 'A standard class was created (lesson #' . (int) ($result['lesson_id'] ?? 0)
                            . '), but the requested time was refused: ' . CanonicalStandardClassCreationService::scheduleRefusalSentence((string) ($result['schedule_error'] ?? ''))
                            . ' The class is unscheduled; open it in the Enrolment workspace to choose another time. The allocation is retained.';
                    }
                } elseif ($operation === 'create_direct_renewal') {
                    $result = $actions->createDirectRenewal(array(
                        'student_id' => absint($_POST['student_id'] ?? 0),
                        'course_id' => absint($_POST['course_id'] ?? 0),
                        'teacher_id' => absint($_POST['teacher_id'] ?? 0),
                        'local_wall_date' => sanitize_text_field((string) ($_POST['local_wall_date'] ?? '')),
                        'local_wall_time' => sanitize_text_field((string) ($_POST['local_wall_time'] ?? '')),
                        'schedule_timezone' => sanitize_text_field((string) ($_POST['schedule_timezone'] ?? '')),
                        'duration_minutes' => absint($_POST['duration_minutes'] ?? 0),
                        'plan_kind' => sanitize_key((string) ($_POST['plan_kind'] ?? 'full')),
                        'note' => sanitize_textarea_field((string) ($_POST['note'] ?? '')),
                    ), $idempotency);
                } else {
                    $result = $actions->createInstrument(array(
                        'name_fa' => sanitize_text_field((string) ($_POST['name_fa'] ?? '')),
                        'name_en' => sanitize_text_field((string) ($_POST['name_en'] ?? '')),
                        'standard_duration_minutes' => absint($_POST['standard_duration_minutes'] ?? 0),
                        'gap_between_lessons_minutes' => absint($_POST['gap_between_lessons_minutes'] ?? 0),
                    ), $idempotency);
                }
            } elseif ($operation === 'send_direct_payment_link') {
                $termId = absint($_POST['term_id'] ?? 0);
                if ($termId < 1) {
                    self::redirect('Choose a direct renewal Term first.');
                }
                $planKind = sanitize_key((string) ($_POST['plan_kind'] ?? 'full'));
                $requestKey = sanitize_text_field((string) ($_POST['idempotency_key'] ?? ''));
                if ($requestKey === '') throw new \InvalidArgumentException('direct_term_request_key_required');
                $payment = (new DirectTermContinuationService())->sendPaymentLink(
                    $termId,
                    (int) get_current_user_id(),
                    array(
                        'plan_kind' => $planKind,
                        'note' => sanitize_textarea_field((string) ($_POST['note'] ?? '')),
                        'request_key' => $requestKey,
                    )
                );
                $deliverySummary = \Delnavazan\Platform\Core\Application\DirectTermPaymentLinkDeliveryService::operatorSummary((array) ($payment['delivery'] ?? array()));
                $result = array(
                    'message' => 'Payment step opened (' . (string) ($payment['state'] ?? 'checkout_pending') . ') with '
                        . ($planKind === 'two_instalments' ? 'two instalments' : 'full payment') . '. '
                        . 'The offer is issued. ' . $deliverySummary,
                );
            } elseif (in_array($operation, array('start_enrolment', 'resend_payment_link', 'decline_continuation', 'reopen_continuation', 'resume_enrolment', 'attest_intro_occurrence', 'move_first_class'), true)) {
                if ($requestId < 1) {
                    self::redirect('Choose a completed introduction first.');
                }
                if ($operation === 'reopen_continuation') {
                    $result = $commands->reopenContinuation(
                        $requestId,
                        sanitize_textarea_field((string) ($_POST['note'] ?? '')),
                        absint($_POST['days'] ?? 7)
                    );
                } elseif ($operation === 'start_enrolment') {
                    $result = $commands->startEnrolment(
                        $requestId,
                        sanitize_key((string) ($_POST['plan_kind'] ?? '')),
                        sanitize_textarea_field((string) ($_POST['note'] ?? ''))
                    );
                } elseif ($operation === 'resume_enrolment') {
                    $result = $commands->resumeEnrolment(
                        $requestId,
                        sanitize_textarea_field((string) ($_POST['note'] ?? ''))
                    );
                } elseif ($operation === 'attest_intro_occurrence') {
                    $result = $commands->attestIntroOccurrence(
                        $requestId,
                        sanitize_text_field((string) ($_POST['timezone'] ?? '')),
                        sanitize_text_field((string) ($_POST['local_date'] ?? '')),
                        sanitize_text_field((string) ($_POST['local_start_time'] ?? '')),
                        sanitize_textarea_field((string) ($_POST['note'] ?? ''))
                    );
                } elseif ($operation === 'move_first_class') {
                    $result = $commands->moveFirstClass(
                        $requestId,
                        sanitize_text_field((string) ($_POST['timezone'] ?? '')),
                        sanitize_text_field((string) ($_POST['local_date'] ?? '')),
                        sanitize_text_field((string) ($_POST['local_start_time'] ?? '')),
                        sanitize_textarea_field((string) ($_POST['note'] ?? ''))
                    );
                } elseif ($operation === 'resend_payment_link') {
                    $result = $commands->resendPaymentLink($requestId);
                } else {
                    $result = $commands->declineContinuation(
                        $requestId,
                        sanitize_textarea_field((string) ($_POST['note'] ?? ''))
                    );
                }
            } elseif (in_array($operation, array('class_absent', 'class_cancel_lesson', 'class_reschedule', 'class_attendance', 'class_owed_replacement'), true)) {
                $classId = absint($_POST['class_id'] ?? 0);
                if ($classId < 1) {
                    self::redirect('Choose a class first.');
                }
                $classes = new AcademyClassCommandService();
                $reference = sanitize_text_field((string) ($_POST['evidence_reference'] ?? ''));
                if ($operation === 'class_absent') {
                    $result = $classes->markAbsent(
                        $classId,
                        sanitize_key((string) ($_POST['lesson_state'] ?? '')),
                        $reference
                    );
                } elseif ($operation === 'class_cancel_lesson') {
                    $result = $classes->cancelClass(
                        $classId,
                        absint($_POST['schedule_version_id'] ?? 0),
                        sanitize_key((string) ($_POST['reason_code'] ?? '')),
                        $reference
                    );
                } elseif ($operation === 'class_attendance') {
                    $status = sanitize_key((string) ($_POST['attendance_status'] ?? ''));
                    if ($status === '') throw new \InvalidArgumentException('attendance_status_invalid');
                    $result = $classes->applyAttendanceStatus(
                        $classId,
                        absint($_POST['schedule_version_id'] ?? 0),
                        $status,
                        $reference,
                        sanitize_textarea_field((string) wp_unslash($_POST['correction_reason'] ?? '')),
                        sanitize_key((string) ($_POST['cause_code'] ?? ''))
                    );
                } elseif ($operation === 'class_owed_replacement') {
                    $obligationId = absint($_POST['obligation_id'] ?? 0);
                    if ($obligationId < 1) throw new \InvalidArgumentException('academy_obligation_required');
                    $duration = trim(sanitize_text_field((string) ($_POST['duration_minutes'] ?? '')));
                    $owed = (new CanonicalAcademyObligationReplacementService())->issue($obligationId, array(
                        'schedule_timezone' => sanitize_text_field((string) ($_POST['schedule_timezone'] ?? '')),
                        'local_wall_date' => sanitize_text_field((string) ($_POST['local_wall_date'] ?? '')),
                        'local_wall_time' => sanitize_text_field((string) ($_POST['local_wall_time'] ?? '')),
                        'duration_minutes' => $duration === '' ? null : $duration,
                        'evidence_reference' => $reference,
                        'evidence_at' => sanitize_text_field((string) ($_POST['evidence_at'] ?? '')),
                        'evidence_channel' => 'staff_record',
                    ), sanitize_text_field((string) ($_POST['idempotency_key'] ?? '')));
                    $result = $owed + array('message' => !empty($owed['idempotent'])
                        ? 'Academy-owed replacement class was already created and scheduled; no duplicate Lesson, schedule, entitlement or remuneration was created.'
                        : 'Academy-owed replacement class created and scheduled. The source obligation is preserved, the Student replacement allowance was not consumed, and exactly one replacement exists.');
                } else {
                    $result = $classes->rescheduleClass(
                        $classId,
                        absint($_POST['schedule_version_id'] ?? 0),
                        absint($_POST['assignment_id'] ?? 0),
                        sanitize_text_field((string) ($_POST['local_wall_date'] ?? '')),
                        sanitize_text_field((string) ($_POST['local_wall_time'] ?? '')),
                        sanitize_text_field((string) ($_POST['schedule_timezone'] ?? '')),
                        $reference
                    );
                }
            } elseif ($operation === 'match_intro') {
                if ($requestId < 1) {
                    self::redirect('Choose a coordination request first.');
                }
                $result = $commands->manualMatch(
                    $requestId,
                    absint($_POST['requested_time_id'] ?? 0),
                    absint($_POST['teacher_id'] ?? 0),
                    sanitize_key((string) ($_POST['agreement_channel'] ?? '')),
                    sanitize_text_field((string) ($_POST['agreement_reference'] ?? '')),
                    sanitize_text_field((string) ($_POST['agreement_at'] ?? '')),
                    sanitize_textarea_field((string) ($_POST['staff_reason'] ?? '')),
                    sanitize_key((string) ($_POST['override_reason'] ?? ''))
                );
            } elseif (in_array($operation, array('retire_intro', 'reactivate_intro', 'confirm_booking_intro'), true)) {
                if ($requestId < 1) {
                    self::redirect('Choose a coordination or waiting-list request first.');
                }
                if ($operation === 'retire_intro') {
                    $result = $commands->retire($requestId, 'admin_retired', wp_generate_uuid4());
                } elseif ($operation === 'reactivate_intro') {
                    $result = $commands->reactivate($requestId, wp_generate_uuid4());
                } else {
                    $result = $commands->confirmBooking(
                        $requestId,
                        absint($_POST['teacher_id'] ?? 0),
                        sanitize_key((string) ($_POST['agreement_channel'] ?? '')),
                        sanitize_text_field((string) ($_POST['agreement_reference'] ?? '')),
                        sanitize_text_field((string) ($_POST['agreement_at'] ?? '')),
                        sanitize_textarea_field((string) ($_POST['staff_reason'] ?? '')),
                        sanitize_key((string) ($_POST['override_reason'] ?? '')),
                        sanitize_text_field((string) ($_POST['local_date'] ?? '')),
                        sanitize_text_field((string) ($_POST['local_time'] ?? ''))
                    );
                }
            } else {
                if ($requestId < 1) {
                    self::redirect('Choose a booked introduction first.');
                }
                // A rebook replaces an introduction that may already have ended or been cancelled,
                // so it must not depend on a live confirmation version the way cancel and
                // reschedule do; the command itself decides whether there is anything to cancel.
                if ($operation !== 'rebook_intro' && ($confirmationId < 1 || $confirmationVersion < 1)) {
                    self::redirect('Choose a booked introduction first.');
                }
                if ($operation === 'cancel_intro') {
                    $result = $commands->cancel($requestId, $confirmationId, $confirmationVersion);
                } elseif ($operation === 'reschedule_intro') {
                    $result = $commands->reschedule(
                        $requestId,
                        $confirmationId,
                        $confirmationVersion,
                        sanitize_text_field((string) ($_POST['local_date'] ?? '')),
                        sanitize_text_field((string) ($_POST['local_time'] ?? '')),
                        sanitize_text_field((string) ($_POST['timezone'] ?? ''))
                    );
                } elseif ($operation === 'allocate_intro') {
                    $result = $commands->allocate($requestId, absint($_POST['teacher_id'] ?? 0), $confirmationId, $confirmationVersion);
                } elseif ($operation === 'rebook_intro') {
                    $result = $commands->rebook(
                        $requestId,
                        $confirmationId,
                        $confirmationVersion,
                        absint($_POST['teacher_id'] ?? 0),
                        sanitize_text_field((string) ($_POST['local_date'] ?? '')),
                        sanitize_text_field((string) ($_POST['local_time'] ?? '')),
                        sanitize_text_field((string) ($_POST['timezone'] ?? ''))
                    );
                } else {
                    self::redirect('That introduction action is not available.');
                }
            }
        } catch (\InvalidArgumentException | \RuntimeException $error) {
            self::redirect(self::sentence($error->getMessage()), true);
        } catch (\Throwable) {
            self::redirect('The Academy action could not be completed. Please retry.', true);
        }

        self::redirect((string) ($result['message'] ?? 'The Academy record was updated.'));
    }

    /**
     * Phase 3 Inspect seam. The shared Diagnostics route is Phase 5; until it exists the
     * filter returns an empty URL and no Inspect control is rendered, so the Academy never
     * shows a dead end. Phase 5 can register the route here without another read model.
     */
    public static function inspectUrl(string $aggregate, int $id): string {
        if ($aggregate === '' || $id < 1) return '';
        $url = apply_filters('dzn_record_inspect_url', '', $aggregate, $id);
        return is_string($url) ? trim($url) : '';
    }

    /** Turn a domain refusal code into one operator sentence without leaking internals. */
    private static function sentence(string $code): string {
        $code = trim($code);
        if ($code === '') return 'The Academy action was refused.';
        if (isset(self::REFUSAL_SENTENCES[$code])) return self::REFUSAL_SENTENCES[$code];
        if (str_contains($code, ' ')) {
            // Authority persistence messages sometimes append driver detail after a colon.
            // Keep that detail in the log, never in the operator notice.
            if (str_contains($code, ': ')) return 'The Academy action could not be completed. Nothing was changed; retry in a moment.';
            return $code;
        }
        $copy = \Delnavazan\Platform\Admin\OperatorRefusalCopy::sentence($code);
        if ($copy !== null) return $copy;
        $words = str_replace(array('_', '-'), ' ', $code);
        return ucfirst($words) . '.';
    }

    /** @return array{message:string,error:bool}|null */
    private static function notice(): ?array {
        $key = 'dzn_academy_notice_' . get_current_user_id();
        $notice = get_transient($key);
        if (!is_array($notice)) return null;
        delete_transient($key);
        return array(
            'message' => (string) ($notice['message'] ?? ''),
            'error' => !empty($notice['error']),
        );
    }

    private static function redirect(string $message, bool $error = false): never {
        set_transient(
            'dzn_academy_notice_' . get_current_user_id(),
            array('message' => $message, 'error' => $error),
            120
        );
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE));
        exit;
    }
}
