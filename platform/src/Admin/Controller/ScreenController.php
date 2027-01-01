<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\Diagnostic\NonceLifecycleDiagnostic;
use Delnavazan\Platform\Core\Application\{
    ArchiveService,
    CanonicalEnrolmentLifecycleService,
    CanonicalLessonAuthorityService,
    CanonicalLessonCompletionPolicy,
    CanonicalLessonDeliveryReadService,
    CanonicalLessonDeliveryService,
    CanonicalLessonScheduleReadService,
    CanonicalLessonScheduleService,
    CanonicalTermAuthorityService,
    CatalogueService,
    CoreReadService,
    DiagnosticsService,
    ExceptionService,
    LessonScheduleService,
    LessonService,
    PostIntroPreparationService,
    StudentService,
    TeacherService,
    TermService
};

final class ScreenController {
    private const ENTITIES = [
        'teacher' => ['Teachers', Menu::TEACHER_OPERATIONS_CAP],
        'student' => ['Students', 'dzn_manage_students'],
        'instrument' => ['Instruments', 'dzn_manage_courses'],
        'course' => ['Courses', 'dzn_manage_courses'],
        'enrolment' => ['Enrolments', 'dzn_manage_enrolments'],
        'term' => ['Terms', 'dzn_manage_terms'],
        'lesson' => ['Lessons', 'dzn_manage_lessons'],
    ];
    // Form data crosses into repositories through the application services.
    // Never pass nonce, action, referrer, or other request-control fields on.
    private const CREATE_FIELDS = [
        'teacher' => ['persian_name', 'english_name', 'display_name', 'email', 'phone', 'whatsapp_phone', 'country_code', 'city', 'timezone', 'timezone_source', 'locale', 'calendar_preference', 'status'],
        'student' => ['first_name', 'last_name', 'display_name', 'email', 'phone', 'whatsapp_phone', 'country_code', 'city', 'timezone', 'timezone_source', 'locale', 'calendar_preference', 'status', 'capacity'],
        'instrument' => ['name', 'standard_duration_minutes', 'introductory_lesson_billing', 'gap_between_lessons_minutes'],
        'course' => ['instrument_id', 'name_fa', 'name_en', 'course_type', 'status', 'default_duration_minutes', 'default_buffer_minutes'],
        'term' => ['enrolment_id', 'sequence_number', 'status', 'lesson_allocation', 'replacement_allowance', 'payment_state'],
        'lesson' => ['student_id', 'teacher_id', 'course_id', 'lesson_type', 'status', 'enrolment_id', 'term_id', 'replacement_for_lesson_id'],
    ];

    public static function status(): void {
        // Compatibility entry point for the protected dzn-system-health route.
        DiagnosticsController::screen();
    }

    public static function screen(string $screen): void {
        NonceLifecycleDiagnostic::logStage('submenu_callback');
        if ($screen === 'exception') { self::exceptionScreen(); return; }
        if ($screen === 'student') { StudentWorkspaceController::screen(); return; }
        if (!isset(self::ENTITIES[$screen]) || !current_user_can(self::ENTITIES[$screen][1])) { self::forbidden(); return; }
        self::renderMessages();
        \Delnavazan\Platform\Admin\RecordAction\RecordActionRenderer::renderNotices();
        if ($screen === 'teacher') { TeacherWorkspaceController::screen(); return; }
        $id = absint($_GET['id'] ?? 0);
        echo '<div class="wrap"><h1>Delnavazan ' . esc_html(self::ENTITIES[$screen][0]) . '</h1>';
        if ($id) {
            try { self::entityDetail($screen, $id); }
            catch (\InvalidArgumentException $exception) {
                if ($exception->getMessage() !== 'data_integrity_conflict') throw $exception;
                echo '<p class="notice notice-error">Canonical lifecycle history failed integrity validation.</p>';
            }
        } else {
            if ($screen === 'student') self::studentCreateDisclosure();
            elseif ($screen === 'enrolment') {
                // The Enrolments tab owns the list now (one row per progression). This route keeps
                // only the direct record view (admin.php?page=dzn-enrolment&id=N) and its handler,
                // so an old link still lands on the record it names.
                echo '<p>Enrolments are read-only here. The ledger lives on the Enrolments tab, one row per progression. Generic creation is disabled: an enrolment is created by the introduction conversion or the schedule authority, never by a form here.</p>';
                if (current_user_can(Menu::ENROLMENT_WORKSPACE_CAP)) {
                    echo '<p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=dzn-academy')) . '">Open Enrolments</a></p>';
                }
                echo '</div>';
                return;
            }
            elseif ($screen === 'term') self::termCreateSection();
            elseif ($screen === 'lesson') self::classCreateSection();
            elseif (in_array($screen, array('instrument', 'course'), true)) {
                echo '<p>New instruments and their courses are created together in <a href="' . esc_url(admin_url('admin.php?page=' . EnrolmentWorkspaceController::PAGE)) . '">Enrolment</a>.</p>';
            }
            elseif ($screen !== 'teacher') self::entityCreateForm($screen);
            self::entityList($screen);
        }
        echo '</div>';
    }

    public static function handlePost(string $screen): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
        $post = wp_unslash($_POST);
        $action = sanitize_key($post['dzn_action'] ?? '');
        $capability = $screen === 'teacher'
            ? self::teacherActionCapability($action)
            : ($screen === 'lesson' && in_array($action,array('complete_canonical_lesson'),true)
            ? 'dzn_manage_canonical_lessons'
            : ($screen === 'lesson' && in_array($action,array('record_canonical_delivery','correct_canonical_delivery','reconcile_canonical_delivery','dispute_canonical_delivery'),true)
            ? 'dzn_manage_canonical_lesson_delivery'
            : ($screen === 'exception'
            ? 'dzn_manage_exceptions'
            : (self::ENTITIES[$screen][1] ?? ''))));
        // A Teacher action may need more than one authority. Recording a Teacher statement
        // settlement requires statement management plus the dedicated statement disbursement
        // authority, not broad payment execution.
        $capabilities = is_array($capability) ? $capability : array($capability);
        if ($capabilities === array() || array_filter($capabilities, static fn(string $cap): bool => !current_user_can($cap)) !== array()) {
            wp_die('Access denied.', 'Delnavazan', ['response' => 403]);
        }
        NonceLifecycleDiagnostic::logStage('mutation_load_hook');
        self::handleMutation();
    }

    /** @return string|string[] One capability, or every capability an action needs. */
    private static function teacherActionCapability(string $action): string|array {
        return match ($action) {
            'create_teacher', 'update_teacher_profile', 'archive', 'restore' => 'dzn_manage_teachers',
            'issue_teacher_invitation_by_email' => 'dzn_issue_teacher_invitations',
            'revoke_teacher_invitation' => 'dzn_revoke_teacher_invitations',
            'admin_link_teacher_principal' => 'dzn_manage_onboarding',
            'offboard_teacher_principal' => 'dzn_relink_teacher_principal',
            'approve_teacher_onboarding', 'return_teacher_onboarding', 'reject_teacher_onboarding' => 'dzn_manage_onboarding',
            'set_teacher_course_eligibility', 'set_teacher_accepting_state', 'remove_teacher_course_eligibility' => 'dzn_manage_teaching_eligibility',
            'set_availability_profile', 'set_availability_rule', 'set_availability_exception', 'retire_teacher_availability_rule', 'retire_teacher_availability_exception', 'apply_teacher_unavailability', 'clear_teacher_unavailability' => 'dzn_manage_teacher_availability',
            'revoke_remove_teacher_invitation' => 'dzn_manage_teachers',
            'reset_teacher_onboarding' => 'dzn_manage_onboarding',
            'save_teacher_rate' => 'dzn_manage_teacher_rates',
            'set_teacher_booking_priority' => 'dzn_manage_teacher_rates',
            'draft_teacher_statement', 'issue_teacher_statement' => 'dzn_manage_finance_statements',
            'record_teacher_statement_payment' => array('dzn_manage_finance_statements', 'dzn_manage_teacher_statement_disbursements'),
            'resolve_teacher_attendance' => 'dzn_manage_canonical_attendance_review',
            'confirm_teacher_reschedule', 'cancel_teacher_reschedule' => 'dzn_manage_lessons',
            'pause_teacher_student', 'resume_teacher_student' => 'dzn_manage_canonical_enrolment_lifecycle',
            default => '',
        };
    }

    private static function exceptionScreen(): void {
        if (!current_user_can('dzn_manage_exceptions')) { self::forbidden(); return; }
        self::renderMessages(); $id = absint($_GET['id'] ?? 0);
        echo '<div class="wrap"><h1>Delnavazan Exceptions</h1>';
        if ($id) self::exceptionDetail($id); else self::exceptionList();
        echo '</div>';
    }

    private static function handleMutation(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
        $post = wp_unslash($_POST); $action = sanitize_key($post['dzn_action'] ?? '');
        if ($action === '') return;
        self::logNonceDiagnostic($action, $post);
        check_admin_referer(self::nonceAction($action));
        NonceLifecycleDiagnostic::logStage('nonce_verified');
        try {
            $id = match ($action) {
                'create_teacher' => (new TeacherService())->create(self::createPayload('teacher', $post)),
                'update_teacher_profile' => self::updateTeacherProfile($post),
                'issue_teacher_invitation_by_email' => self::issueTeacherInvitation($post),
                'revoke_teacher_invitation' => self::revokeTeacherInvitation($post),
                'admin_link_teacher_principal' => self::linkTeacherPrincipal($post),
                'offboard_teacher_principal' => self::offboardTeacherPrincipal($post),
                'approve_teacher_onboarding' => self::reviewTeacherOnboarding($post, 'approve'),
                'return_teacher_onboarding' => self::reviewTeacherOnboarding($post, 'return'),
                'reject_teacher_onboarding' => self::reviewTeacherOnboarding($post, 'reject'),
                'set_teacher_course_eligibility' => (new \Delnavazan\Platform\Core\Application\TeachingEligibilityService())->setEligibility($post),
                'remove_teacher_course_eligibility' => self::removeTeacherCourseEligibility($post),
                'set_teacher_accepting_state' => (new \Delnavazan\Platform\Core\Application\TeacherAcceptingStateService())->set($post),
                'set_availability_profile' => (new \Delnavazan\Platform\Core\Application\TeacherAvailabilityService())->setProfile($post),
                'set_availability_rule' => (new \Delnavazan\Platform\Core\Application\TeacherAvailabilityService())->setRecurringRule($post),
                'set_availability_exception' => (new \Delnavazan\Platform\Core\Application\TeacherAvailabilityService())->setDatedException($post),
                'retire_teacher_availability_rule' => self::retireTeacherAvailabilityRule($post),
                'retire_teacher_availability_exception' => self::retireTeacherAvailabilityException($post),
                'apply_teacher_unavailability' => self::applyTeacherUnavailability($post),
                'clear_teacher_unavailability' => self::clearTeacherUnavailability($post),
                'revoke_remove_teacher_invitation' => self::revokeRemoveTeacherInvitation($post),
                'reset_teacher_onboarding' => self::resetTeacherOnboarding($post),
                'save_teacher_rate' => self::saveTeacherRate($post),
                'set_teacher_booking_priority' => self::setTeacherBookingPriority($post),
                'draft_teacher_statement' => self::draftTeacherStatement($post),
                'issue_teacher_statement' => self::issueTeacherStatement($post),
                'record_teacher_statement_payment' => self::recordTeacherStatementPayment($post),
                'resolve_teacher_attendance' => self::resolveTeacherAttendance($post),
                'confirm_teacher_reschedule' => self::teacherRescheduleDecision($post, 'confirm'),
                'cancel_teacher_reschedule' => self::teacherRescheduleDecision($post, 'cancel'),
                'pause_teacher_student' => self::teacherStudentLifecycle($post, 'pause'),
                'resume_teacher_student' => self::teacherStudentLifecycle($post, 'resume'),
                'create_student' => (new \Delnavazan\Platform\Core\Application\StudentAdministrationService())->createFromAdmin(
                    self::createPayload('student', $post),
                    sanitize_text_field((string) ($post['student_form_id'] ?? ''))
                ),
                'create_instrument' => (new CatalogueService())->setupInstrument(self::createPayload('instrument', $post))['instrument_id'],
                'create_course' => (new CatalogueService())->course(self::createPayload('course', $post)),
                // Intentionally retained (scope decision, not a restriction): the legacy Term write
                // path remains an ordinary legacy creation path. It is kept — not blocked — because
                // the retire-imported-enrolment corrective flow and historical-import audit evidence
                // depend on legacy records. New direct-renewal terms are created through
                // `create_canonical_term` (or DirectTermProvisioningService).
                'create_term' => (new TermService())->create(self::createPayload('term', $post)),
                'create_canonical_term' => self::canonicalTermCreate($post),
                'activate_canonical_enrolment' => self::canonicalEnrolmentTransition($post, 'activate'),
                'pause_canonical_enrolment' => self::canonicalEnrolmentTransition($post, 'pause'),
                'resume_canonical_enrolment' => self::canonicalEnrolmentTransition($post, 'resume'),
                'close_canonical_enrolment' => self::canonicalEnrolmentTransition($post, 'close'),
                'activate_canonical_term' => self::canonicalTermTransition($post, 'activate'),
                'close_canonical_term' => self::canonicalTermTransition($post, 'close'),
                'cancel_canonical_term' => self::canonicalTermTransition($post, 'cancel'),
                'create_canonical_lesson' => self::canonicalLessonCreate($post),
                'complete_canonical_lesson' => self::completeCanonicalLesson($post),
                'record_canonical_delivery' => self::recordCanonicalDelivery($post),
                'correct_canonical_delivery' => self::correctCanonicalDelivery($post),
                'reconcile_canonical_delivery' => self::reconcileCanonicalDelivery($post),
                'dispute_canonical_delivery' => self::disputeCanonicalDelivery($post),
                'record_intro_outcome' => self::recordIntroOutcome($post),
                'schedule_canonical_lesson' => self::canonicalScheduleAction($post, 'schedule_initial'),
                'revise_canonical_lesson' => self::canonicalScheduleAction($post, 'schedule_revise'),
                'release_canonical_lesson' => self::canonicalScheduleAction($post, 'schedule_release'),
                'archive' => self::archive($post), 'restore' => self::restore($post),
                'initial_schedule' => self::schedule($post, true), 'reschedule' => self::schedule($post, false),
                'acknowledge_exception' => self::transition($post, 'acknowledged'),
                'resolve_exception' => self::transition($post, 'resolved'),
                'dismiss_exception' => self::transition($post, 'dismissed'),
                'retry_exception' => self::retry($post),
                default => throw new \InvalidArgumentException('Unsupported action'),
            };
            NonceLifecycleDiagnostic::logStage('mutation_complete');
            $teacherActions=['update_teacher_profile','revoke_teacher_invitation','admin_link_teacher_principal','offboard_teacher_principal','approve_teacher_onboarding','return_teacher_onboarding','reject_teacher_onboarding','set_teacher_course_eligibility','remove_teacher_course_eligibility','set_teacher_accepting_state','set_availability_profile','set_availability_rule','set_availability_exception','retire_teacher_availability_rule','retire_teacher_availability_exception','apply_teacher_unavailability','clear_teacher_unavailability','revoke_remove_teacher_invitation','reset_teacher_onboarding','save_teacher_rate','set_teacher_booking_priority','draft_teacher_statement','issue_teacher_statement','record_teacher_statement_payment','resolve_teacher_attendance','confirm_teacher_reschedule','cancel_teacher_reschedule','pause_teacher_student','resume_teacher_student'];
            $teacherLifecycleAction=in_array($action,['archive','restore'],true)&&sanitize_key($post['entity']??'')==='teacher';
            $currentPage=sanitize_key(wp_unslash($_GET['page']??''));
            $teacherRemoved=$action==='revoke_remove_teacher_invitation';
            self::redirectNotice('Saved' . ($id && $currentPage !== 'dzn-teachers-menu' ? ' #' . (int) $id : ''), false, ($teacherRemoved?[]:(in_array($action,$teacherActions,true) ? ['id' => absint($post['teacher_id'] ?? 0)] : ($teacherLifecycleAction?['id'=>absint($post['id']??0)]:[]))));
        } catch (\Throwable $e) {
            if ($action === 'issue_teacher_invitation_by_email' && !in_array($e->getMessage(), array('invitation_dispatch_failed', 'invitation_dispatch_outcome_unrecorded', 'invitation_dispatch_state_unverified'), true)) {
                $category = \Delnavazan\Platform\Core\Application\TeacherInvitationIssuanceFailure::category($e);
                \Delnavazan\Platform\Core\Application\TeacherInvitationIssuanceFailure::log($category);
                self::redirectNotice(\Delnavazan\Platform\Core\Application\TeacherInvitationIssuanceFailure::notice($category), true);
            }
            self::redirectNotice(self::failureNotice($e->getMessage()), true, ['id' => absint($post['teacher_id'] ?? 0)]);
        }
    }

    private static function failureNotice(string $message): string {
        return match ($message) {
            'invitation_dispatch_failed' => 'Invitation dispatch failed; the recorded status below is authoritative.',
            'invitation_dispatch_outcome_unrecorded' => 'The invitation email was accepted by the transport, but its delivery status could not be recorded; the recorded status below remains authoritative. Do not resend blindly.',
            'invitation_dispatch_state_unverified' => 'The invitation was saved, but immediate dispatch could not be verified. Reload and check the recorded delivery status before retrying.',
            'student_identity_already_exists' => 'A student with this email or phone already exists. Open the existing record instead of creating a duplicate.',
            default => 'Operation failed; no change was saved.',
        };
    }

    private static function createPayload(string $entity, array $post): array {
        if (!isset(self::CREATE_FIELDS[$entity])) throw new \InvalidArgumentException('Unsupported create entity');
        return array_intersect_key($post, array_flip(self::CREATE_FIELDS[$entity]));
    }

    private static function nonceAction(string $action): string {
        return 'dzn_platform_' . $action;
    }

    private static function logNonceDiagnostic(string $action, array $post): void {
        if (!defined('DZN_PLATFORM_PHASE_1F_NONCE_DIAGNOSTICS') || DZN_PLATFORM_PHASE_1F_NONCE_DIAGNOSTICS !== true) return;
        $noncePresent = array_key_exists('_wpnonce', $post);
        $nonceScalar = $noncePresent && is_string($post['_wpnonce']) && $post['_wpnonce'] !== '';
        $verification = $nonceScalar ? (int) wp_verify_nonce($post['_wpnonce'], self::nonceAction($action)) : 0;
        $page = sanitize_key(wp_unslash($_GET['page'] ?? ''));
        $entity = str_starts_with($page, 'dzn-') ? substr($page, 4) : '';
        $capability = $entity === 'exception' ? 'dzn_manage_exceptions' : (self::ENTITIES[$entity][1] ?? '');
        $diagnostic = [
            'action' => $action,
            'nonce_present' => $noncePresent,
            'nonce_scalar' => $nonceScalar,
            'nonce_verify' => $verification,
            'user_id' => get_current_user_id(),
            'capability_allowed' => $capability !== '' && current_user_can($capability),
            'page' => $page,
            'method' => sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')),
        ];
        error_log('[Delnavazan Platform Phase 1F nonce] ' . wp_json_encode($diagnostic));
    }

    private static function archive(array $post): int { $entity=self::entityFromPost($post);if($entity==='teacher')throw new \InvalidArgumentException('Use the authorised Teacher record action');$id=absint($post['id']??0);(new ArchiveService())->archive($entity,$id);return $id; }
    private static function restore(array $post): int { $entity=self::entityFromPost($post);if($entity==='teacher')throw new \InvalidArgumentException('Use the authorised Teacher record action');$id=absint($post['id']??0);(new ArchiveService())->restore($entity,$id);return $id; }
    private static function schedule(array $post, bool $initial): int { $id = absint($post['lesson_id'] ?? 0); return $initial ? (new LessonScheduleService())->initial($id, $post) : (new LessonScheduleService())->reschedule($id, $post); }
    private static function transition(array $post, string $to): int { (new ExceptionService())->transition(absint($post['id'] ?? 0), $to, $post['resolution_note'] ?? null); return 0; }
    private static function retry(array $post): int { (new ExceptionService())->incrementRetry(absint($post['id'] ?? 0)); return 0; }

    private static function entityFromPost(array $post): string {
        $entity = sanitize_key($post['entity'] ?? '');
        if (!isset(self::ENTITIES[$entity])) throw new \InvalidArgumentException('Unsupported entity');
        return $entity;
    }

    private static function entityList(string $entity): void {
        if ($entity === 'student') { self::studentList(); return; }
        if($entity==='lesson'){
            $records=(new CoreReadService())->classOperatorRows();
            $queue=isset($_GET['class_queue'])&&is_scalar($_GET['class_queue'])?sanitize_key(wp_unslash((string)$_GET['class_queue'])):'';
            if(in_array($queue,array('resolutions','ready','review'),true)){
                $records=array_values(array_filter($records,static function(object $row)use($queue):bool{
                    $status=(string)($row->class_status??'');
                    if($queue==='ready')return $status==='Ready to schedule';
                    if($queue==='review')return in_array($status,array('Integrity review needed','Schedule needs review'),true);
                    return in_array($status,array('Integrity review needed','Schedule needs review','Ready to schedule'),true);
                }));
            }
            echo '<h2>Classes and schedule</h2><p>Review each learner, teacher, class state and next scheduling handoff. Schedule changes stay with the authorised schedule workflow. Confirmed introductory bookings are shown from their booking confirmation until the post-intro workflow creates the canonical Lesson.</p>';
            $allUrl=add_query_arg(array('page'=>'dzn-lesson'),admin_url('admin.php'));
            $resolutionUrl=add_query_arg(array('page'=>'dzn-lesson','class_queue'=>'resolutions'),admin_url('admin.php'));
            $readyUrl=add_query_arg(array('page'=>'dzn-lesson','class_queue'=>'ready'),admin_url('admin.php'));
            $reviewUrl=add_query_arg(array('page'=>'dzn-lesson','class_queue'=>'review'),admin_url('admin.php'));
            echo '<p><a class="button'.($queue===''?' button-primary':'').'" href="'.esc_url($allUrl).'">All classes</a> <a class="button'.($queue==='resolutions'?' button-primary':'').'" href="'.esc_url($resolutionUrl).'">Class resolutions</a> <a class="button'.($queue==='ready'?' button-primary':'').'" href="'.esc_url($readyUrl).'">Ready to schedule</a> <a class="button'.($queue==='review'?' button-primary':'').'" href="'.esc_url($reviewUrl).'">Integrity review</a></p>';
            if(!$records){echo '<p>No classes match this class resolution queue.</p>';return;}
            echo '<table class="widefat striped"><thead><tr><th>Class</th><th>Student / course</th><th>Teacher</th><th>Class status</th><th>Schedule</th><th>Next step</th></tr></thead><tbody>';
            foreach($records as$row){
                $intro=($row->record_model??'')==='confirmed_intro_booking_v1';
                $url=$intro?add_query_arg(array('page'=>'dzn-booking-requests','request_id'=>(int)$row->booking_request_id),admin_url('admin.php')):add_query_arg(array('page'=>'dzn-lesson','id'=>(int)$row->id),admin_url('admin.php'));
                $label=(string)($row->reference_code?:($intro?'Confirmed intro':'Class'));
                echo '<tr><td><a href="'.esc_url($url).'">'.esc_html($label).'</a></td><td>'.esc_html((string)($row->student_name?:'Student')).'<br>'.esc_html((string)($row->course_name?:'Course')).'</td><td>'.esc_html((string)($row->teacher_name?:'Teacher')).'</td><td>'.esc_html((string)$row->class_status).'</td><td>'.esc_html((string)$row->schedule_label).'</td><td><a class="button" href="'.esc_url($url).'">'.esc_html((string)$row->next_action).'</a></td></tr>';
            }
            echo '</tbody></table>';return;
        }
        if ($entity === 'teacher') {
            // The legacy Teachers branch was replaced by TeacherWorkspaceController::screen(), which
            // screen() dispatches before this method. Its handlers were removed with the consolidated
            // workspace (3ca0bcea); keeping the calls here was a latent fatal. See OPS-07.
            return;
        }
        $studentFilter = $entity === 'enrolment' ? max(0, absint($_GET['student_id'] ?? 0)) : 0;
        if ($studentFilter > 0) {
            if (!current_user_can('dzn_manage_enrolments')) { self::forbidden(); return; }
            $records = (new \Delnavazan\Platform\Core\Infrastructure\Repository\EnrolmentRepository())->forStudent($studentFilter);
            $studentName = (new \Delnavazan\Platform\Core\Infrastructure\Repository\StudentRepository())->nameForId($studentFilter);
            echo '<div class="notice notice-info inline"><p>Filtered to <strong>' . esc_html($studentName !== '' ? $studentName : 'this student') . '</strong>. <a href="' . esc_url(admin_url('admin.php?page=dzn-enrolment')) . '">Clear student filter</a></p></div>';
        } else {
            try { $records = in_array($entity,['course','instrument'],true)?(new CoreReadService())->catalogueRows($entity):(new CoreReadService())->recent($entity); }
            catch (\InvalidArgumentException $exception) {
                if ($entity !== 'enrolment' || $exception->getMessage() !== 'data_integrity_conflict') throw $exception;
                echo '<p class="notice notice-error">Canonical lifecycle history failed integrity validation.</p>';
                return;
            }
        }
        echo '<h2>Recent records</h2>';
        if (in_array($entity, ['student','teacher'], true)) self::objectTable($records, 'dzn-' . $entity, self::profileFields($entity));
        elseif(in_array($entity,['course','instrument'],true)) self::objectTable($records, 'dzn-' . $entity, self::catalogueFields($entity));
        else self::objectTable($records, 'dzn-' . $entity);
    }

    private static function entityDetail(string $entity, int $id): void {
        if ($entity === 'teacher' && !current_user_can('dzn_manage_teachers')) { self::forbidden(); return; }
        $record = $entity==='lesson'?(new CoreReadService())->lessonOperatorRecord($id):($entity==='teacher'?(new CoreReadService())->teacherAdminProfile($id):(new CoreReadService())->find($entity, $id));
        if (!$record && $entity==='term' && current_user_can('dzn_manage_canonical_terms')) $record=(new CoreReadService())->canonicalTerm($id);
        if (!$record) { echo '<p>Record not found.</p>'; return; }
        $profile=in_array($entity,['student','teacher'],true);
        $canonicalTerm=$entity==='term'&&($record->record_model??null)==='canonical_enrolment_term_v1';
        $canonicalLesson=$entity==='lesson'&&($record->record_model??null)==='canonical_term_lesson_v1';
        if ($entity === 'student') {
            $studentName = trim(($record->first_name ?? '') . ' ' . ($record->last_name ?? ''));
            $heading = 'Student · ' . (string) ($record->display_name ?: ($studentName !== '' ? $studentName : 'Profile'));
        } else {
            $heading = $profile ? ucfirst($entity) . ' profile · ' . (string) ($record->reference_code ?? '') : ($canonicalTerm ? 'Term · ' . (string) ($record->reference_code ?? '') : ($canonicalLesson ? 'Class · ' . (string) ($record->reference_code ?? '') : 'Record #' . (string) $id));
        }
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=' . ($entity==='teacher'?'dzn-teachers-menu':'dzn-'.$entity))) . '">← Back to list</a></p><h2>' . esc_html($heading) . '</h2>';
        if (in_array($entity, array('term', 'lesson'), true) && class_exists(\Delnavazan\Platform\Admin\Controller\RecordDiagnosticsController::class)) {
            $inspect = \Delnavazan\Platform\Admin\Controller\RecordDiagnosticsController::recordLink($entity, $id, $entity);
            if ($inspect !== '') echo '<p><a class="button" href="' . esc_url($inspect) . '">Inspect this ' . ($entity === 'term' ? 'Term' : 'class') . '</a></p>';
        }
        if ($entity === 'student') {
            self::studentDetailTabs($record);
            return;
        }
        $displayRecord=in_array($entity,['course','instrument'],true)?(new CoreReadService())->catalogueRecord($entity,$id):$record;
        $allowed=$profile?self::profileFields($entity):(in_array($entity,['course','instrument'],true)?self::catalogueFields($entity):($canonicalTerm?self::canonicalTermFields():(($entity==='lesson')?array('reference_code','student_name','teacher_name','course_name','lesson_type','class_status','schedule_label'):null)));
        self::objectTable([$displayRecord??$record], null, $allowed);
        if (!$canonicalTerm && ($entity !== 'enrolment' || ($record->record_model ?? 'legacy_phase1') === 'legacy_phase1')) self::archiveActions($entity, $id, (string) $record->status);
        if ($entity === 'enrolment') {
            echo '<h2>Canonical lifecycle history</h2>';
            try { $history = (new CoreReadService())->enrolmentLifecycle($id); }
            catch (\InvalidArgumentException $exception) {
                if ($exception->getMessage() !== 'data_integrity_conflict') throw $exception;
                echo '<p class="notice notice-error">Canonical lifecycle history failed integrity validation.</p>';
                return;
            }
            if ($history) self::objectTable($history, null); else echo '<p>No canonical lifecycle history.</p>';
            if (($record->record_model ?? '') === 'canonical_student_course_v1' && current_user_can('dzn_manage_canonical_enrolment_lifecycle')) self::canonicalEnrolmentLifecycleForm($record);
        }
        if ($canonicalTerm && current_user_can('dzn_manage_canonical_terms')) { self::canonicalTermHistory($id); self::canonicalTermLifecycleForm($record); }
        if ($entity === 'lesson') { if(!$canonicalLesson)self::introductoryOutcomeForm($record); self::lessonOperationsSection($record,$canonicalLesson); if(!$canonicalLesson)self::lessonSchedules($id,(string)$record->status,(int)($record->current_schedule_version_id??0),true); }
        if ( $entity === 'lesson' && class_exists(NotificationManagementController::class) ) NotificationManagementController::renderRecordStatus('lesson',$id);
    }

    private static function updateTeacherProfile(array $post): int {
        if ( ! current_user_can( 'dzn_manage_teachers' ) ) throw new \RuntimeException( 'Unauthorized' );
        $fields = ['persian_name','english_name','display_name','email','phone','whatsapp_phone','country_code','city','timezone','locale','calendar_preference'];
        ( new \Delnavazan\Platform\Core\Application\TeacherOnboardingService() )->updateByAdministrator( absint( $post['teacher_id'] ?? 0 ), array_intersect_key( $post, array_flip( $fields ) ) );
        return absint( $post['teacher_id'] ?? 0 );
    }

    /** Invitation is the authorization decision. A mail failure is surfaced as a failure, never as "sent". */
    private static function issueTeacherInvitation(array $post): int {
        $formId=sanitize_text_field($post['invitation_form_id']??'');
        if(!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i',$formId))throw new \InvalidArgumentException('invitation_form_expired');
        $service=new \Delnavazan\Platform\Core\Application\PrincipalInvitationService();
        $phone=sanitize_text_field((string)($post['phone']??''));
        $result=$service->issueForEmail(sanitize_email($post['recipient']??''),604800,hash('sha256','dzn_teacher_invitation_form:'.$formId),$phone);
        $generation=(int)($result['generation_id']??0);
        if($generation>0){
            $dispatch=\Delnavazan\Platform\Core\Application\TeacherInvitationDeliveryWorker::dispatchNow($generation);
            if($dispatch==='failed')throw new \RuntimeException('invitation_dispatch_failed');
            if($dispatch==='accepted_by_transport_outcome_unrecorded')throw new \RuntimeException('invitation_dispatch_outcome_unrecorded');
            if($dispatch==='dispatch_state_unverified')throw new \RuntimeException('invitation_dispatch_state_unverified');
        }
        return (int)($result['teacher_id']??0);
    }
    private static function revokeTeacherInvitation(array $post): int { (new \Delnavazan\Platform\Core\Application\PrincipalInvitationService())->revoke(absint($post['teacher_id']??0),'admin_revoked'); return absint($post['teacher_id']??0); }
    private static function linkTeacherPrincipal(array $post): int { $teacherId=absint($post['teacher_id']??0); (new \Delnavazan\Platform\Core\Application\PrincipalInvitationService())->linkExistingPrincipal($teacherId,absint($post['wordpress_user_id']??0)); return $teacherId; }
    private static function offboardTeacherPrincipal(array $post): int { (new \Delnavazan\Platform\Core\Application\PrincipalInvitationService())->offboard(absint($post['teacher_id']??0),'admin_offboarded'); return absint($post['teacher_id']??0); }
    private static function reviewTeacherOnboarding(array $post,string $decision):int{$teacherId=absint($post['teacher_id']??0);(new \Delnavazan\Platform\Core\Application\TeacherOnboardingService())->review($teacherId,$decision,sanitize_key($post['reason_code']??''));return$teacherId;}

    private static function resolveTeacherAttendance(array $post): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        $caseId = absint($post['case_id'] ?? 0);
        $version = absint($post['expected_case_version'] ?? 0);
        $operation = sanitize_key((string) ($post['review_operation'] ?? ''));
        $key = sanitize_text_field((string) ($post['operator_key'] ?? ''));
        if ($key === '') $key = wp_generate_uuid4();
        $service = new \Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService();
        if ($operation === 'reassess') $service->reassess($caseId, array('expected_case_version' => $version), $key);
        else $service->adjudicate($caseId, array('expected_case_version' => $version, 'adjudication' => $operation), $key);
        return $teacherId;
    }

    private static function teacherRescheduleDecision(array $post, string $operation): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        $proposalUid = sanitize_text_field((string) ($post['proposal_uid'] ?? ''));
        $key = sanitize_text_field((string) ($post['decision_key'] ?? ''));
        if (strlen($key) < 16) $key = wp_generate_uuid4();
        $service = new \Delnavazan\Platform\Core\Application\LessonRescheduleService();
        if ($operation === 'confirm') $service->confirmAsAdministrator($proposalUid, $key);
        else $service->cancelAsAdministrator($proposalUid, $key);
        return $teacherId;
    }

    private static function teacherStudentLifecycle(array $post, string $operation): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        $enrolmentId = absint($post['enrolment_id'] ?? 0);
        $expected = sanitize_key((string) ($post['expected_state'] ?? ''));
        $service = new \Delnavazan\Platform\Core\Application\CanonicalEnrolmentLifecycleService();
        $evidence = array(
            'evidence_channel' => 'authenticated_platform',
            'evidence_reference' => 'teacher-workspace-' . $operation . ':' . $enrolmentId . ':' . wp_generate_uuid4(),
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        );
        if ($operation === 'pause') $service->pause($enrolmentId, $expected, $evidence, 'teacher-workspace-pause-' . wp_generate_uuid4());
        else $service->resume($enrolmentId, $expected, $evidence, 'teacher-workspace-resume-' . wp_generate_uuid4());
        return $teacherId;
    }

    private static function removeTeacherCourseEligibility(array $post): int {
        (new \Delnavazan\Platform\Core\Application\TeachingEligibilityService())->setEligibility(array_merge($post, array(
            'status' => 'inactive',
            'reason_code' => 'teacher_admin_removed',
        )));
        return absint($post['teacher_id'] ?? 0);
    }

    private static function retireTeacherAvailabilityRule(array $post): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        (new \Delnavazan\Platform\Core\Application\TeacherAvailabilityService())->retireRule($teacherId, absint($post['rule_id'] ?? 0));
        return $teacherId;
    }

    private static function retireTeacherAvailabilityException(array $post): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        (new \Delnavazan\Platform\Core\Application\TeacherAvailabilityService())->retireException($teacherId, absint($post['exception_id'] ?? 0));
        return $teacherId;
    }

    private static function applyTeacherUnavailability(array $post): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        (new \Delnavazan\Platform\Core\Application\TeacherUnavailabilityService())->apply(
            $teacherId,
            sanitize_text_field((string) ($post['from'] ?? '')),
            sanitize_text_field((string) ($post['to'] ?? '')),
            sanitize_key((string) ($post['reason'] ?? '')),
            !empty($post['acknowledge_conflicts'])
        );
        return $teacherId;
    }

    private static function clearTeacherUnavailability(array $post): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        (new \Delnavazan\Platform\Core\Application\TeacherUnavailabilityService())->clearFuture($teacherId);
        return $teacherId;
    }

    private static function revokeRemoveTeacherInvitation(array $post): int {
        (new \Delnavazan\Platform\Core\Application\TeacherOnboardingLifecycleService())->revokeAndRemove(absint($post['teacher_id'] ?? 0), sanitize_key((string) ($post['reason'] ?? 'admin_revoked')));
        return 0;
    }

    private static function resetTeacherOnboarding(array $post): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        (new \Delnavazan\Platform\Core\Application\TeacherOnboardingLifecycleService())->resetOnboarding($teacherId, sanitize_key((string) ($post['reason'] ?? 'admin_reset')));
        return $teacherId;
    }

    private static function saveTeacherRate(array $post): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        $effective = trim((string) ($post['effective_from'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $effective) === 1) $effective = str_replace('T', ' ', $effective) . ':00';
        (new \Delnavazan\Platform\Core\Application\Finance\FinanceSettingsService())->saveTeacherRate($teacherId, array(
            'amount' => sanitize_text_field((string) ($post['amount'] ?? '')),
            'effective_from' => $effective,
            'scope_kind' => sanitize_key((string) ($post['scope_kind'] ?? 'teacher')),
            'course_scope_id' => absint($post['course_scope_id'] ?? 0),
            'evidence_reference' => sanitize_text_field((string) ($post['evidence_reference'] ?? '')),
        ));
        return $teacherId;
    }

    /** A reversible, audited first-offer priority; it never changes eligibility or availability. */
    private static function setTeacherBookingPriority(array $post): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        $scopeValue = sanitize_text_field((string) ($post['priority_scope'] ?? 'teacher:0'));
        $parts = array_pad(explode(':', $scopeValue, 2), 2, '0');
        $scopeKind = sanitize_key((string) $parts[0]);
        $courseScopeId = $scopeKind === 'teacher_course' ? absint($parts[1]) : 0;
        $enabled = (string) ($post['priority_state'] ?? '') === 'active';
        $reasonCode = sanitize_key((string) ($post['reason_code'] ?? ''));
        $formId = sanitize_text_field((string) ($post['priority_form_id'] ?? ''));
        (new \Delnavazan\Platform\Core\Application\Booking\TeacherBookingPriorityService())->set(
            $teacherId, $scopeKind, $courseScopeId, $enabled, $reasonCode,
            'teacher-priority:' . $teacherId . ':' . $scopeKind . ':' . $courseScopeId . ':' . $formId
        );
        return $teacherId;
    }

    private static function draftTeacherStatement(array $post): int {
        $teacherId = absint($post['teacher_id'] ?? 0);
        // The operator enters inclusive local calendar dates. Both statement entry points bind the
        // period timezone once and interpret those dates in it, so the profile form and the batch
        // workflow can never read one date as two different instants.
        $binding = \Delnavazan\Platform\Core\Application\Finance\Statements\StatementPeriod::resolve(
            new \Delnavazan\Platform\Core\Application\Finance\FinancePolicyService(),
            gmdate('Y-m-d H:i:s')
        );
        $period = \Delnavazan\Platform\Core\Application\Finance\Statements\StatementPeriod::fromLocalDates(
            trim((string) ($post['period_start'] ?? '')),
            trim((string) ($post['period_end'] ?? '')),
            $binding
        );
        $result = (new \Delnavazan\Platform\Core\Application\Finance\TeacherStatementService())->draft($teacherId, $period['start_utc'], $period['end_utc'], AdminCommandInput::key($post, 'teacher-workspace-draft-'), $binding);
        return (int) ($result['statement_id'] ?? $teacherId);
    }

    private static function issueTeacherStatement(array $post): int {
        $statementId = absint($post['statement_id'] ?? 0);
        (new \Delnavazan\Platform\Core\Application\Finance\TeacherStatementService())->issue($statementId, AdminCommandInput::key($post, 'teacher-workspace-issue-'));
        return absint($post['teacher_id'] ?? 0);
    }

    private static function recordTeacherStatementPayment(array $post): int {
        $statementId = absint($post['statement_id'] ?? 0);
        $date = trim((string) ($post['payment_date'] ?? ''));
        $now = gmdate('Y-m-d H:i:s');
        $paidAt = $now;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1) {
            $paidAt = $date === gmdate('Y-m-d') ? AdminCommandInput::instant($post, 'payment_at', $now) : $date . ' 23:59:59';
        }
        (new \Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementPaymentService())->record($statementId, array(
            'paid_at' => $paidAt,
            'method_code' => sanitize_key((string) ($post['payment_method'] ?? 'manual_bank_transfer')),
            'evidence_channel' => 'authenticated_platform',
            'evidence_reference' => sanitize_text_field((string) ($post['payment_reference'] ?? '')),
            'reason' => 'operator_decision',
        ), AdminCommandInput::key($post, 'teacher-workspace-payment-'));
        return absint($post['teacher_id'] ?? 0);
    }

    /**
     * Canonical authority first. The legacy creator remains available only as a labelled
     * compatibility path and only when a real legacy Enrolment can satisfy it.
     */
    private static function termCreateSection(): void {
        $canonical = current_user_can('dzn_manage_canonical_terms');
        if ($canonical) self::canonicalTermCreateForm();
        try { $legacy = (new CoreReadService())->legacyEnrolmentOptionsForTerm(); }
        catch (\Throwable) { $legacy = array(); }
        if (!$legacy) {
            if ($canonical) echo '<p class="description">Canonical Terms are the current workflow. The legacy Term form is unavailable because no legacy Enrolment exists; create the Term above instead.</p>';
            else self::entityCreateForm('term');
            return;
        }
        echo '<details class="dzn-legacy-term-create"><summary class="button">Legacy Term compatibility</summary>';
        echo '<p class="description">This compatibility form accepts legacy Enrolments only. For a converted Enrolment, use <strong>Create canonical Term</strong> above.</p>';
        self::entityCreateForm('term');
        echo '</details>';
    }

    /**
     * Canonical class issuance is the only manual class creation path. Introductory and legacy
     * classes are no longer created here: an introductory class comes from a booking request in the
     * Enrolment workspace, and a legacy record is read-only history. LessonService::create stays for
     * the post-intro and historical-import workflows, which own their own evidence.
     */
    private static function classCreateSection(): void {
        $canonical = current_user_can('dzn_manage_canonical_lessons');
        if ($canonical) { self::canonicalLessonCreateForm(); return; }
        echo '<p class="description">Creating a class here needs the canonical lesson capability. Introductory classes are booked from the Enrolment workspace, and standard or replacement classes are issued from a current canonical Term.</p>';
    }

    private static function entityCreateForm(string $entity): void {
        echo '<h2>Create</h2>'; self::formStart('create_' . $entity);
        match ($entity) {
            'teacher' => self::teacherFields(), 'student' => self::studentFields(), 'instrument' => self::instrumentFields(),
            'course' => self::courseFields(), 'term' => self::termFields(),
        };
        submit_button('Create ' . self::ENTITIES[$entity][0]); echo '</form>';
    }

    private static function studentCreateDisclosure(): void {
        echo '<details class="dzn-student-create"><summary class="button">Add student</summary><p>Create a student profile for a learner already identified by your team.</p>';
        self::entityCreateForm('student');
        echo '</details>';
    }

    private static function studentList(): void {
        $query = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        $requested = sanitize_key(wp_unslash($_GET['student_status'] ?? 'active'));
        $status = in_array($requested, array('active','inactive','archived','all'), true) ? $requested : 'active';
        $page = max(1, absint($_GET['paged'] ?? 1));
        $result = (new CoreReadService())->studentAdminRows($query, $status, $page);
        echo '<h2>Student directory</h2><p>Active students appear first. Search by name, email, phone or reference.</p>';
        echo '<form method="get" class="dzn-student-filters"><input type="hidden" name="page" value="dzn-student"><label>Search students <input type="search" name="s" value="'.esc_attr($query).'" placeholder="Name, email, phone or reference"></label> <label>Show <select name="student_status">';
        foreach (array('active'=>'Active students','inactive'=>'Inactive students','archived'=>'Archived students','all'=>'All non-archived students') as $value=>$label) echo '<option value="'.esc_attr($value).'"'.selected($status,$value,false).'>'.esc_html($label).'</option>';
        echo '</select></label> <button class="button">Filter</button> <a class="button" href="'.esc_url(admin_url('admin.php?page=dzn-student')).'">Reset</a></form>';
        if (!$result['rows']) { echo '<p>No students match these filters. Try another search or choose a different status.</p>'; return; }
        echo '<p><strong>'.esc_html(number_format_i18n((int)$result['total'])).'</strong> student'.($result['total']===1?'':'s').'</p><table class="widefat striped"><thead><tr><th>Student</th><th>Contact</th><th>Location / time zone</th><th>Status</th><th>Profile</th></tr></thead><tbody>';
        foreach ($result['rows'] as $student) {
            $url = add_query_arg(array('page'=>'dzn-student','id'=>(int)$student->id),admin_url('admin.php'));
            $name = (string)($student->display_name ?: trim((string)($student->first_name ?? '').' '.(string)($student->last_name ?? '')) ?: 'Student');
            $contact = array_filter(array((string)($student->email ?? ''),(string)($student->phone ?? '')));
            $place = array_filter(array((string)($student->city ?? ''),(string)($student->country_code ?? '')));
            echo '<tr><td><a href="'.esc_url($url).'"><strong>'.esc_html($name).'</strong></a>'.($student->reference_code?'<br><small>'.esc_html((string)$student->reference_code).'</small>':'').'</td><td>'.esc_html($contact ? implode(' · ',$contact) : 'No contact details').'</td><td>'.esc_html($place ? implode(', ',$place) : 'Location not recorded').'<br><small>'.esc_html((string)($student->timezone ?: 'Time zone not recorded')).'</small></td><td>'.esc_html(self::studentStatus((string)($student->status ?? ''),(bool)($student->archived_at ?? false))).'</td><td><a class="button" href="'.esc_url($url).'">Open profile</a></td></tr>';
        }
        echo '</tbody></table>';
        $base = array('page'=>'dzn-student','s'=>$query,'student_status'=>$status);
        echo '<p class="tablenav"><span>'.esc_html((string)$result['total']).' students · Page '.esc_html((string)$result['page']).' of '.esc_html((string)$result['pages']).'</span> ';
        if ($result['page'] > 1) echo '<a class="button" href="'.esc_url(add_query_arg($base + array('paged'=>$result['page']-1),admin_url('admin.php'))).'">Previous</a> ';
        if ($result['page'] < $result['pages']) echo '<a class="button" href="'.esc_url(add_query_arg($base + array('paged'=>$result['page']+1),admin_url('admin.php'))).'">Next</a>';
        echo '</p>';
    }

    private static function studentStatus(string $status, bool $archived): string {
        if ($archived || $status === 'archived') return 'Archived';
        return match ($status) {
            'active' => 'Active',
            'inactive' => 'Inactive',
            default => $status === '' ? 'Not recorded' : ucfirst(str_replace('_', ' ', $status)),
        };
    }

    private static function studentDetailTabs(object $student): void {
        $id = (int)$student->id;
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'overview'));
        if (!in_array($tab, array('overview','account','administration'), true)) $tab = 'overview';
        $url = static fn(string $key): string => add_query_arg(array('page'=>'dzn-student','id'=>$id,'tab'=>$key),admin_url('admin.php'));
            echo '<nav class="nav-tab-wrapper" aria-label="Student profile sections"><a class="nav-tab'.($tab==='overview'?' nav-tab-active':'').'" href="'.esc_url($url('overview')).'">Overview</a><a class="nav-tab'.($tab==='account'?' nav-tab-active':'').'" href="'.esc_url($url('account')).'">Account &amp; Communication</a><a class="nav-tab'.($tab==='administration'?' nav-tab-active':'').'" href="'.esc_url($url('administration')).'">Administration</a></nav>';
        if ($tab === 'overview') {
            self::objectTable(array($student), null, array('reference_code','display_name','first_name','last_name','status','city','country_code','timezone','locale','calendar_preference'));
            echo '<p><a class="button" href="'.esc_url($url('account')).'">Continue to account &amp; communication</a></p>';
        } elseif ($tab === 'account') {
            self::objectTable(array($student), null, array('email','phone','whatsapp_phone'));
            if (current_user_can('dzn_view_student_acceptance_eligibility')) echo '<p><a class="button" href="'.esc_url(add_query_arg(array('page'=>'dzn-student-identity-authority','student_id'=>$id),admin_url('admin.php'))).'">Review account &amp; acceptance status</a></p>';
            else echo '<p>Account and acceptance details are available to staff with account review access.</p>';
            echo '<p>Communication history is not available on this profile.</p>';
        } else {
            echo '<h3>Administration</h3><p>Archiving removes this student from active operational lists. Existing records remain available.</p>';
            self::archiveActions('student',$id,(string)$student->status);
        }
    }

    private static function canonicalTermCreate(array $post): int {
        if (!current_user_can('dzn_manage_canonical_terms')) throw new \RuntimeException('Unauthorized');
        $expected = absint($post['expected_latest_term_id'] ?? 0);
        $result = (new CanonicalTermAuthorityService())->create(absint($post['enrolment_id'] ?? 0), $expected ?: null, $expected ? sanitize_key($post['expected_latest_state'] ?? '') : null, self::canonicalEvidence($post), (string)($post['idempotency_key'] ?? ''));
        return (int)$result['term_id'];
    }

    /**
     * Issue one canonical standard or replacement Lesson for a current Term and current Teacher
     * Assignment. Lifecycle starts at `authorised`; the class type is never a status value.
     */
    private static function canonicalLessonCreate(array $post): int {
        if (!current_user_can('dzn_manage_canonical_lessons')) throw new \RuntimeException('Unauthorized');
        $type = sanitize_key((string) ($post['lesson_type'] ?? 'standard'));
        if (!in_array($type, array('standard', 'replacement'), true)) throw new \InvalidArgumentException('Controlled class type required');
        $evidence = self::canonicalEvidence($post);
        $key = (string) ($post['idempotency_key'] ?? '');
        $service = new CanonicalLessonAuthorityService();
        if ($type === 'replacement') {
            $originId = absint($post['replacement_for_lesson_id'] ?? 0);
            if ($originId < 1) throw new \InvalidArgumentException('Eligible original class required');
            $origin = (new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository())->lesson($originId);
            if (!$origin) throw new \InvalidArgumentException('Eligible original class required');
            $assignment = (new \Delnavazan\Platform\Core\Infrastructure\Repository\TeacherAssignmentRepository())->currentForEnrolment((int) $origin->enrolment_id);
            if (!$assignment) throw new \InvalidArgumentException('Current Teacher Assignment required');
            $result = $service->createReplacement((int) $origin->term_id, (int) $assignment->id, $originId, $evidence, $key);
            return (int) $result['lesson_id'];
        }
        $termId = absint($post['term_id'] ?? 0);
        $assignmentId = absint($post['teacher_assignment_id'] ?? 0);
        if ($termId < 1) throw new \InvalidArgumentException('Canonical Term required');
        if ($assignmentId < 1) {
            // The form carries the current Assignment; resolve it only as a safe fallback so the
            // service can still prove the same expected Assignment under its locks.
            $term = (new \Delnavazan\Platform\Core\Infrastructure\Repository\TermRepository())->findAny($termId);
            $assignment = $term ? (new \Delnavazan\Platform\Core\Infrastructure\Repository\TeacherAssignmentRepository())->currentForEnrolment((int) $term->enrolment_id) : null;
            if (!$assignment) throw new \InvalidArgumentException('Current Teacher Assignment required');
            $assignmentId = (int) $assignment->id;
        }
        $result = $service->createStandard($termId, $assignmentId, $evidence, $key);
        return (int) $result['lesson_id'];
    }

    /** Completion remains canonical, evidence-backed and unavailable before the scheduled end. */
    private static function completeCanonicalLesson(array $post): int {
        if (!current_user_can('dzn_manage_canonical_lessons')) throw new \RuntimeException('Unauthorized');
        $lessonId = absint($post['lesson_id'] ?? 0);
        $lesson = (new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository())->lesson($lessonId);
        if (!$lesson || (string) ($lesson->record_model ?? '') !== 'canonical_term_lesson_v1') throw new \InvalidArgumentException('canonical_lesson_required');
        if ((string) $lesson->lifecycle_state !== 'authorised') throw new \InvalidArgumentException('stale_lesson_state');
        $state = (new CanonicalLessonScheduleReadService())->forLessonCompletion($lessonId);
        $active = $state['active_version'] ?? null;
        if (!$active) throw new \InvalidArgumentException('confirmed_occurrence_required');
        if ((string) $active->ends_at_utc > gmdate('Y-m-d H:i:s')) throw new \InvalidArgumentException('class_not_finished');
        $result = (new CanonicalLessonAuthorityService())->complete(
            $lessonId,
            'authorised',
            self::canonicalEvidence($post),
            (string) ($post['idempotency_key'] ?? '')
        );
        // Attendance/completion remains successful even when Finance is pending. The orchestration
        // invokes the existing snapshot/payability authority and records its own pending evidence.
        try { (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService())->captureAfterCompletion((int) $result['lesson_id'], 'administrator_completion'); }
        catch (\Throwable) { /* Finance pending must never reverse a completed attendance fact. */ }
        return (int) $result['lesson_id'];
    }

    /**
     * Canonical delivery/attendance outcome recording. The same append-only authority is used for a
     * first record, a late correction of a presumed completion, and an explicit non-delivery
     * reconciliation. Every command records the acting administrator, UTC instant, reason, prior
     * outcome and resulting outcome; no historical row is rewritten.
     */
    private static function recordCanonicalDelivery(array $post): int {
        if (!current_user_can('dzn_manage_canonical_lesson_delivery')) throw new \RuntimeException('Unauthorized');
        $lessonId = absint($post['lesson_id'] ?? 0);
        $lesson = (new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository())->lesson($lessonId);
        if (!$lesson || (string) ($lesson->record_model ?? '') !== 'canonical_term_lesson_v1') throw new \InvalidArgumentException('canonical_lesson_required');
        $state = (string) $lesson->lifecycle_state;
        if (!in_array($state, array('authorised', 'completed'), true)) throw new \InvalidArgumentException('lesson_not_delivery_recordable');
        $outcome = sanitize_key((string) ($post['outcome_code'] ?? ''));
        if (!in_array($outcome, array('delivered', 'student_no_show', 'interruption', 'teacher_non_delivery', 'review_required'), true)) throw new \InvalidArgumentException('Controlled delivery outcome code required');
        if ($state === 'completed' && in_array($outcome, array('teacher_non_delivery', 'review_required'), true)) throw new \InvalidArgumentException('lesson_completed_reconciliation_required');
        $result = (new CanonicalLessonDeliveryService())->record($lessonId, $state, self::deliveryInput($post, $outcome), (string) ($post['idempotency_key'] ?? ''));
        return (int) $result['lesson_id'];
    }

    private static function correctCanonicalDelivery(array $post): int {
        if (!current_user_can('dzn_manage_canonical_lesson_delivery')) throw new \RuntimeException('Unauthorized');
        $lessonId = absint($post['lesson_id'] ?? 0);
        $outcomeId = absint($post['expected_outcome_id'] ?? 0);
        $outcome = sanitize_key((string) ($post['outcome_code'] ?? ''));
        if (!in_array($outcome, array('delivered', 'student_no_show', 'interruption', 'review_required'), true)) throw new \InvalidArgumentException('Controlled delivery outcome code required');
        $lesson = (new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository())->lesson($lessonId);
        if (!$lesson || (string) ($lesson->record_model ?? '') !== 'canonical_term_lesson_v1') throw new \InvalidArgumentException('canonical_lesson_required');
        $state = (string) $lesson->lifecycle_state;
        if ($state === 'completed' && $outcome === 'review_required') throw new \InvalidArgumentException('use_explicit_dispute_command');
        $result = (new CanonicalLessonDeliveryService())->correct($lessonId, $outcomeId, self::deliveryInput($post, $outcome), (string) ($post['idempotency_key'] ?? ''));
        return (int) $result['lesson_id'];
    }

    private static function reconcileCanonicalDelivery(array $post): int {
        if (!current_user_can('dzn_manage_canonical_lesson_delivery')) throw new \RuntimeException('Unauthorized');
        $result = (new CanonicalLessonDeliveryService())->reconcile(absint($post['lesson_id'] ?? 0), self::deliveryInput($post, 'teacher_non_delivery'), (string) ($post['idempotency_key'] ?? ''));
        return (int) $result['lesson_id'];
    }

    private static function disputeCanonicalDelivery(array $post): int {
        if (!current_user_can('dzn_manage_canonical_lesson_delivery')) throw new \RuntimeException('Unauthorized');
        $result = (new CanonicalLessonDeliveryService())->dispute(absint($post['lesson_id'] ?? 0), self::deliveryInput($post, 'review_required'), (string) ($post['idempotency_key'] ?? ''));
        return (int) $result['lesson_id'];
    }

    private static function deliveryInput(array $post, string $outcome): array {
        return array(
            'outcome_code' => $outcome,
            'reason_code' => sanitize_key((string) ($post['reason_code'] ?? 'administrative_delivery_outcome')),
        ) + self::canonicalEvidence($post);
    }

    private static function canonicalLessonDeliverySection(object $lesson): void {
        if (!current_user_can('dzn_manage_canonical_lesson_delivery')) return;
        $read = new CanonicalLessonDeliveryReadService();
        $history = $read->forLesson((int) $lesson->id);
        $lifecycle = (new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository())->events((int) $lesson->id);
        $basis = CanonicalLessonCompletionPolicy::completionBasis($lifecycle);
        echo '<h2>Delivery &amp; attendance</h2>';
        echo '<p><strong>Completion basis:</strong> ' . ($basis === 'presumed' ? 'Presumed completed from elapsed scheduled time; attendance is not independently verified.' : ($basis === 'verified' ? 'Completed with explicit operator evidence.' : 'Not completed.')) . '</p>';
        echo '<p>Human Teacher/Student reports are evidence only. Apply a canonical outcome here after reviewing the exact Lesson record and any attendance review case.</p>';
        if ($history['outcomes']) {
            $rows = array();
            foreach ($history['outcomes'] as $outcome) {
                $rows[] = array(
                    'outcome_sequence' => (int) $outcome->outcome_sequence,
                    'outcome_code' => (string) $outcome->outcome_code,
                    'delivery_state' => (string) $outcome->delivery_state,
                    'attendance_state' => (string) $outcome->attendance_state,
                    'remedy_class' => (string) $outcome->remedy_class,
                    'applicable' => (int) ($outcome->applicable_slot ?? 0) === 1 ? 'current' : 'superseded',
                    'reason_code' => (string) $outcome->reason_code,
                    'recorded_at' => (string) $outcome->recorded_at,
                    'recorded_by' => (int) $outcome->recorded_by,
                    'superseded_by_outcome_id' => $outcome->superseded_by_outcome_id === null ? '' : (int) $outcome->superseded_by_outcome_id,
                );
            }
            self::objectTable(array_map(static fn(array $row): object => (object) $row, $rows), null, array('outcome_sequence','outcome_code','delivery_state','attendance_state','remedy_class','applicable','reason_code','recorded_at','recorded_by','superseded_by_outcome_id'));
        } else {
            echo '<p>No exceptional delivery outcome is recorded. Ordinary delivery is represented by absence of an outcome; a presumed completion remains unverified.</p>';
        }
        $effective = $history['effective'];
        if ((string) $lesson->lifecycle_state === 'completed') {
            if ($effective && (string) $effective->outcome_code !== 'teacher_non_delivery') {
                self::formStart('correct_canonical_delivery');
                echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lesson->id) . '"><input type="hidden" name="expected_outcome_id" value="' . esc_attr((string) $effective->id) . '">';
                echo '<p><label>Correct effective outcome<br><select name="outcome_code"><option value="delivered">Delivered</option><option value="student_no_show">Student no-show</option><option value="interruption">Interrupted</option></select></label></p>';
                self::input('reason_code', 'Reason code', true, 'text', 'administrator_correction');
                self::canonicalEvidenceFields();
                submit_button('Append corrected outcome', 'secondary');
                echo '</form>';
            } elseif ($effective) {
                echo '<p class="notice notice-info">A reconciled academy non-delivery is protected from conversion into verified delivery by the append-only O-D8 rule.</p>';
            } else {
                self::formStart('record_canonical_delivery');
                echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lesson->id) . '">';
                echo '<p><label>Record verified outcome<br><select name="outcome_code"><option value="delivered">Delivered</option><option value="student_no_show">Student no-show</option><option value="interruption">Interrupted</option></select></label></p>';
                self::input('reason_code', 'Reason code', true, 'text', 'administrator_verified_outcome');
                self::canonicalEvidenceFields();
                submit_button('Record verified outcome', 'secondary');
                echo '</form>';
            }
            if (!$effective || (string) $effective->outcome_code !== 'teacher_non_delivery') {
                self::formStart('reconcile_canonical_delivery');
                echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lesson->id) . '">';
                self::input('reason_code', 'Reason code', true, 'text', 'administrator_non_delivery');
                self::canonicalEvidenceFields();
                submit_button('Reconcile completion as not delivered', 'secondary');
                echo '</form>';
            }
            if (!$effective || !in_array((string) $effective->outcome_code, array('review_required', 'teacher_non_delivery'), true)) {
                self::formStart('dispute_canonical_delivery');
                echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lesson->id) . '">';
                self::input('reason_code', 'Reason code', true, 'text', 'late_report_dispute');
                self::canonicalEvidenceFields();
                submit_button('Mark completion disputed', 'secondary');
                echo '</form>';
            }
        } elseif ($effective) {
            self::formStart('correct_canonical_delivery');
            echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lesson->id) . '"><input type="hidden" name="expected_outcome_id" value="' . esc_attr((string) $effective->id) . '">';
            echo '<p><label>Correct effective outcome<br><select name="outcome_code"><option value="delivered">Delivered</option><option value="student_no_show">Student no-show</option><option value="interruption">Interrupted</option></select></label></p>';
            self::input('reason_code', 'Reason code', true, 'text', 'administrator_correction');
            self::canonicalEvidenceFields();
            submit_button('Append corrected outcome', 'secondary');
            echo '</form>';
        } elseif ((string) $lesson->lifecycle_state === 'authorised' && !$effective) {
            try { $schedule = (new CanonicalLessonScheduleReadService())->forLessonDelivery((int) $lesson->id); }
            catch (\InvalidArgumentException $exception) {
                if ($exception->getMessage() !== 'canonical_schedule_integrity_conflict') throw $exception;
                echo '<p class="notice notice-error">Delivery recording is unavailable because the schedule failed integrity validation.</p>';
                return;
            }
            $current = $schedule['active_version'] ?? null;
            if ($current && (string) $current->ends_at_utc <= gmdate('Y-m-d H:i:s')) {
                self::formStart('record_canonical_delivery');
                echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lesson->id) . '">';
                echo '<p><label>Record occurrence outcome<br><select name="outcome_code"><option value="delivered">Delivered</option><option value="student_no_show">Student no-show</option><option value="interruption">Interrupted</option><option value="teacher_non_delivery">Teacher/academy non-delivery</option><option value="review_required">Review required</option></select></label></p>';
                self::input('reason_code', 'Reason code', true, 'text', 'administrator_occurrence_outcome');
                self::canonicalEvidenceFields();
                submit_button('Record outcome', 'secondary');
                echo '</form>';
            }
        }
    }

    /**
     * Record a real introductory delivery outcome. A booking-linked introduction goes through the
     * post-intro authority so a delivered outcome starts the existing continuation workflow; a
     * standalone introductory Lesson is completed through the existing Lesson authority.
     */
    private static function recordIntroOutcome(array $post): int {
        if (!current_user_can('dzn_manage_lessons')) throw new \RuntimeException('Unauthorized');
        $lessonId = absint($post['id'] ?? 0);
        $lesson = (new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonRepository())->findAny($lessonId);
        if (!$lesson || ($lesson->record_model ?? 'legacy_phase1') !== 'legacy_phase1'
            || (string) $lesson->lesson_type !== 'introductory' || $lesson->archived_at !== null) {
            throw new \InvalidArgumentException('introductory_lesson_required');
        }
        if ((string) $lesson->status === 'completed') return $lessonId;
        if (!in_array((string) $lesson->status, array('draft', 'scheduled'), true)) throw new \InvalidArgumentException('introductory_lesson_not_completable');

        $schedule = (new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonScheduleVersionRepository())->current($lessonId);
        if (!$schedule || (int) $lesson->current_schedule_version_id !== (int) $schedule->id) throw new \InvalidArgumentException('confirmed_occurrence_required');
        if ((string) $schedule->ends_at_utc > gmdate('Y-m-d H:i:s')) throw new \InvalidArgumentException('intro_not_finished');

        $outcome = sanitize_key((string) ($post['outcome'] ?? ''));
        $bookingId = (int) ($lesson->booking_request_id ?? 0);
        $allowed = $bookingId > 0
            ? array('delivered', 'student_no_show', 'teacher_cancelled', 'student_cancelled')
            : array('delivered');
        if (!in_array($outcome, $allowed, true)) throw new \InvalidArgumentException('intro_outcome_invalid');

        if ($bookingId > 0) {
            if (!current_user_can('dzn_manage_post_intro_automation')) throw new \RuntimeException('Unauthorized');
            $confirmation = (new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository())->confirmationByBooking($bookingId);
            if (!$confirmation || (string) $confirmation->state !== 'confirmed') throw new \InvalidArgumentException('intro_booking_not_confirmed');
            $note = sanitize_textarea_field((string) ($post['note'] ?? ''));
            (new PostIntroPreparationService())->recordAdministrativeOutcome((string) $confirmation->uid, (int) get_current_user_id(), $outcome, $note);
            return $lessonId;
        }

        (new LessonService())->completeScheduledIntroductory($lessonId, (int) $schedule->id);
        return $lessonId;
    }

    private static function canonicalEnrolmentTransition(array $post, string $operation): int {
        if (!current_user_can('dzn_manage_canonical_enrolment_lifecycle')) throw new \RuntimeException('Unauthorized');
        $service = new CanonicalEnrolmentLifecycleService();
        $result = $service->{$operation}(absint($post['enrolment_id'] ?? 0), sanitize_key($post['expected_state'] ?? ''), self::canonicalEvidence($post), (string)($post['idempotency_key'] ?? ''));
        return (int)$result['enrolment_id'];
    }

    private static function saveEnrolmentServiceArea(array $post): int {
        $result = (new \Delnavazan\Platform\Core\Application\EnrolmentServiceAreaService())->set(
            absint($post['enrolment_id'] ?? 0),
            (string) ($post['service_area_key'] ?? '')
        );
        return (int) $result['enrolment_id'];
    }

    /** The one explicit service-area fact used by Golden Hour pay; blank requires review. */
    private static function enrolmentServiceAreaForm(object $enrolment): void {
        $current = (string) ($enrolment->service_area_key ?? '');
        $policy = new \Delnavazan\Platform\Core\Application\Finance\GoldenHourPolicyService();
        echo '<h2>Service area for golden hours</h2>';
        echo '<p>This explicit Enrolment value decides which configured local window applies to teacher pay. It is never inferred from country, teacher timezone, browser timezone, or bonus size. Changing it affects future compensation commitments only; committed snapshots remain unchanged.</p>';
        self::formStart('save_enrolment_service_area');
        echo '<input type="hidden" name="enrolment_id" value="' . esc_attr((string) $enrolment->id) . '">';
        echo '<p><label>Service area for golden hours<br><select name="service_area_key">';
        echo '<option value=""' . selected($current, '', false) . '>Not set — Golden-hour bonus requires service-area review</option>';
        foreach (\Delnavazan\Platform\Core\Application\Finance\GoldenHourRule::defaults() as $key => $default) {
            $configured = $policy->latest($key);
            $label = (string) $default['label'] . ' · ' . (string) ($configured['timezone'] ?? $default['timezone']) . ' · ' . $key;
            echo '<option value="' . esc_attr($key) . '"' . selected($current, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></p>';
        submit_button('Save service area');
        echo '</form>';
    }

    private static function canonicalEnrolmentLifecycleForm(object $enrolment): void {
        $operations = match ((string)$enrolment->lifecycle_state) {
            'authorised' => array('activate','close'),
            'current' => array('pause','close'),
            'paused' => array('resume','close'),
            default => array(),
        };
        echo '<h2>Canonical Enrolment lifecycle</h2>';
        foreach ($operations as $operation) { self::formStart($operation.'_canonical_enrolment'); echo '<input type="hidden" name="enrolment_id" value="'.esc_attr((string)$enrolment->id).'"><input type="hidden" name="expected_state" value="'.esc_attr((string)$enrolment->lifecycle_state).'">'; self::canonicalEvidenceFields(); submit_button(ucfirst($operation).' canonical Enrolment'); echo '</form>'; }
    }

    private static function canonicalTermTransition(array $post, string $operation): int {
        if (!current_user_can('dzn_manage_canonical_terms')) throw new \RuntimeException('Unauthorized');
        $service = new CanonicalTermAuthorityService();
        $result = $service->{$operation}(absint($post['term_id'] ?? 0), sanitize_key($post['expected_state'] ?? ''), self::canonicalEvidence($post), (string)($post['idempotency_key'] ?? ''));
        return (int)$result['term_id'];
    }

    private static function canonicalEvidence(array $post): array { return array('evidence_channel'=>sanitize_key($post['evidence_channel']??''),'evidence_reference'=>sanitize_text_field($post['evidence_reference']??''),'evidence_at'=>sanitize_text_field($post['evidence_at']??'')); }

    private static function canonicalTermCreateForm(): void {
        $options=(new CoreReadService())->canonicalTermCreateOptions();
        echo '<h2>Create canonical Term</h2>';
        if(!$options){echo '<p>No canonical Enrolment is ready for another Term.</p>';return;}
        $requested=wp_unslash($_GET['enrolment_id']??'');$selected=is_scalar($requested)&&preg_match('/^[1-9][0-9]*$/D',(string)$requested)?(string)absint($requested):'';
        self::formStart('create_canonical_term');
        echo '<p><label>Student and Course<br><select required name="enrolment_id">';
        foreach($options as $option){
            $value=(string)$option['enrolment_id'];
            $expectedTerm=esc_attr((string)$option['expected_latest_term_id']);
            $expectedState=esc_attr((string)$option['expected_latest_state']);
            $label=esc_html((string)$option['label']);
            echo '<option value="'.esc_attr($value).'" data-expected-term="'.$expectedTerm.'" data-expected-state="'.$expectedState.'"'.selected($selected,$value,false).'>'.$label.'</option>';
        }
        echo '</select></label></p><input type="hidden" name="expected_latest_term_id" value=""><input type="hidden" name="expected_latest_state" value="">';
        echo '<p class="description">The latest closed or cancelled Term is checked automatically before creation.</p>';
        self::canonicalEvidenceFields(); submit_button('Create canonical Term'); echo '</form>';
        echo '<script>(function(){const f=document.querySelector("input[name=\'dzn_action\'][value=\'create_canonical_term\']")?.form;if(!f)return;const s=f.querySelector("select[name=\'enrolment_id\']"),i=f.querySelector("[name=\'expected_latest_term_id\']"),t=f.querySelector("[name=\'expected_latest_state\']");const sync=()=>{const o=s.options[s.selectedIndex];i.value=o?.dataset.expectedTerm||"";t.value=o?.dataset.expectedState||"";};s.addEventListener("change",sync);sync();})();</script>';
    }

    private static function canonicalLessonCreateForm(): void {
        $options = (new CoreReadService())->canonicalLessonIssueOptions();
        $terms = array_values(array_filter($options['terms'] ?? array(), static fn(array $term): bool => (int) ($term['standard_remaining'] ?? 0) > 0));
        $replacements = $options['replacements'] ?? array();
        echo '<h2>Create class</h2>';
        echo '<p class="description">A standard paid class is issued against a current canonical Term and its current Teacher Assignment. A replacement class is issued from an eligible cancelled standard class. Both begin in the authorised lifecycle state; class type is never a status.</p>';
        if (!$terms && !$replacements) {
            echo '<p>No current canonical Term with a current Teacher Assignment is ready. Create and activate the canonical Term first, or use the introductory class setup below.</p>';
            return;
        }
        self::formStart('create_canonical_lesson');
        echo '<p><label>Class type<br><select name="lesson_type">';
        if ($terms) echo '<option value="standard">Standard paid class</option>';
        if ($replacements) echo '<option value="replacement">Replacement class</option>';
        echo '</select></label></p>';
        if ($terms) {
            echo '<p><label>Course, Term and Teacher Assignment<br><select required name="term_id" id="dzn-canonical-lesson-term">';
            foreach ($terms as $term) {
                echo '<option value="' . esc_attr((string) $term['term_id']) . '" data-assignment-id="' . esc_attr((string) $term['assignment_id']) . '">' . esc_html((string) $term['label']) . '</option>';
            }
            echo '</select><br><span class="description">Only current Terms with a current Teacher Assignment are listed.</span></label></p>';
            echo '<input type="hidden" name="teacher_assignment_id" id="dzn-canonical-lesson-assignment" value="' . esc_attr((string) ($terms[0]['assignment_id'] ?? '')) . '">';
        }
        if ($replacements) {
            echo '<p><label>Replacement for<br><select name="replacement_for_lesson_id"><option value="">Choose an eligible cancelled class</option>';
            foreach ($replacements as $replacement) {
                echo '<option value="' . esc_attr((string) $replacement['lesson_id']) . '">' . esc_html((string) $replacement['label']) . '</option>';
            }
            echo '</select><br><span class="description">Only a cancelled standard class with controlled replacement eligibility and no existing replacement is listed.</span></label></p>';
        }
        self::canonicalEvidenceFields();
        submit_button('Create class');
        echo '</form>';
        if ($terms) {
            echo '<script>(function(){const f=document.querySelector("input[name=\'dzn_action\'][value=\'create_canonical_lesson\']")?.form;if(!f)return;const s=f.querySelector("#dzn-canonical-lesson-term"),a=f.querySelector("#dzn-canonical-lesson-assignment");const sync=()=>{const o=s.options[s.selectedIndex];if(a)a.value=o?.dataset.assignmentId||"";};s.addEventListener("change",sync);sync();})();</script>';
        }
    }

    private static function introductoryOutcomeForm(object $lesson): void {
        if (($lesson->record_model ?? 'legacy_phase1') !== 'legacy_phase1' || (string) $lesson->lesson_type !== 'introductory' || $lesson->archived_at !== null) return;
        if ((string) $lesson->status === 'completed') { echo '<p class="notice notice-success">The introductory delivery outcome is recorded as completed.</p>'; return; }
        if (!in_array((string) $lesson->status, array('draft', 'scheduled'), true)) return;
        $schedule = (new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonScheduleVersionRepository())->current((int) $lesson->id);
        if (!$schedule || (int) $lesson->current_schedule_version_id !== (int) $schedule->id) {
            echo '<p class="notice notice-info">A confirmed occurrence is required before the delivery outcome can be recorded.</p>';
            return;
        }
        if ((string) $schedule->ends_at_utc > gmdate('Y-m-d H:i:s')) {
            echo '<p class="notice notice-info">The delivery outcome can be recorded after the scheduled introductory occurrence ends.</p>';
            return;
        }
        $bookingLinked = (int) ($lesson->booking_request_id ?? 0) > 0;
        if ($bookingLinked && (string) $schedule->ends_at_utc < PostIntroPreparationService::ELIGIBLE_FROM) {
            echo '<p class="notice notice-info">This booking-linked introductory occurrence predates the post-intro automation window and cannot start a payment invitation.</p>';
            return;
        }
        if ($bookingLinked && !current_user_can('dzn_manage_post_intro_automation')) {
            echo '<p>Recording this booking-linked outcome requires post-intro automation access.</p>';
            return;
        }
        echo '<h2>Introductory delivery outcome</h2>';
        echo '<p class="description">Record what actually happened. Only a delivered outcome starts the continuation workflow; a no-show or cancellation is retained as an exception and never sends a payment invitation.</p>';
        self::formStart('record_intro_outcome');
        echo '<input type="hidden" name="id" value="' . esc_attr((string) $lesson->id) . '">';
        echo '<p><label>Outcome<br><select name="outcome" required>';
        echo '<option value="delivered">Delivered</option>';
        if ($bookingLinked) {
            echo '<option value="student_no_show">Student no-show</option>';
            echo '<option value="student_cancelled">Student cancelled</option>';
            echo '<option value="teacher_cancelled">Teacher cancelled</option>';
        }
        echo '</select></label></p>';
        echo '<p><label>Note (optional)<br><textarea name="note" rows="3" cols="60"></textarea></label></p>';
        submit_button('Record outcome');
        echo '</form>';
    }

    private static function canonicalTermLifecycleForm(object $term): void {
        echo '<h2>Canonical lifecycle</h2>';
        foreach (array('activate','close','cancel') as $operation) { self::formStart($operation.'_canonical_term'); echo '<input type="hidden" name="term_id" value="'.esc_attr((string)$term->id).'"><input type="hidden" name="expected_state" value="'.esc_attr((string)$term->lifecycle_state).'">'; self::canonicalEvidenceFields(); submit_button(ucfirst($operation).' canonical Term'); echo '</form>'; }
    }

    private static function canonicalEvidenceFields(): void { self::select('evidence_channel','Evidence source',['staff_record','authenticated_platform','document_reference'],'staff_record'); self::input('evidence_reference','Operator evidence reference',true); self::input('evidence_at','Evidence time (UTC)',true,'text',gmdate('Y-m-d H:i:s')); echo '<input type="hidden" name="idempotency_key" value="'.esc_attr(wp_generate_uuid4()).'">'; }

    private static function profileFields(string $entity): array {
        return $entity==='teacher'
            ? array('id','reference_code','display_name','persian_name','english_name','email','phone','whatsapp_phone','country_code','city','timezone','locale','calendar_preference','status')
            : array('id','reference_code','display_name','first_name','last_name','email','phone','whatsapp_phone','country_code','city','timezone','locale','calendar_preference','status');
    }
    private static function catalogueFields(string $entity): array { return $entity==='course'?array('id','reference_code','name_en','name_fa','instrument','course_type','default_duration_minutes','default_buffer_minutes','status'):array('id','reference_code','name_en','name_fa','status'); }
    private static function canonicalTermFields(): array { return array('id','reference_code','student_name','course_name','sequence_number','lifecycle_state','lesson_allocation','replacement_allowance'); }
    private static function canonicalTermHistory(int $termId): void { $events=(new CoreReadService())->canonicalTermHistory($termId); echo '<h2>Term history</h2>'; if(!$events){echo '<p>No lifecycle events recorded.</p>';return;} $rows=array_map(static fn(array $event):object=>(object)$event,$events); self::objectTable($rows,null,array('event_sequence','from_state','to_state','reason_code','evidence_channel','occurred_at')); }

    private static function teacherFields(): void {
        self::input('persian_name', 'Persian name'); self::input('english_name', 'English name'); self::input('display_name', 'Display name', true); self::input('email', 'Email', false, 'email'); self::input('phone', 'Phone'); self::input('whatsapp_phone', 'WhatsApp'); self::input('country_code', 'Country code', false, 'text', 'IR'); self::input('city', 'City'); self::input('timezone', 'Timezone', false, 'text', 'Asia/Tehran'); self::select('timezone_source', 'Timezone source', ['admin_selected', 'student_selected', 'imported', 'system_suggested'], 'admin_selected'); self::input('locale', 'Locale', false, 'text', 'fa_IR'); self::select('calendar_preference', 'Calendar', ['persian', 'gregorian', 'auto'], 'persian'); self::select('status', 'Status', ['active', 'inactive'], 'active');
    }

    private static function studentFields(): void {
        self::input('first_name', 'First name'); self::input('last_name', 'Last name'); self::input('display_name', 'Display name', true); self::input('email', 'Email', false, 'email'); self::input('phone', 'Phone'); self::input('whatsapp_phone', 'WhatsApp'); self::input('country_code', 'Country code', false, 'text', 'AU'); self::input('city', 'City'); self::input('timezone', 'Timezone', false, 'text', 'Australia/Brisbane'); self::select('timezone_source', 'Timezone source', ['admin_selected', 'student_selected', 'imported', 'system_suggested'], 'admin_selected'); self::input('locale', 'Locale', false, 'text', 'en_AU'); self::select('calendar_preference', 'Calendar', ['gregorian', 'persian', 'auto'], 'gregorian'); self::select('status', 'Status', ['active', 'inactive'], 'active');
    }

    private static function instrumentFields(): void { self::input('name', 'Instrument name', true); self::input('standard_duration_minutes', 'Standard lesson duration (minutes)', true, 'number', '30'); echo '<input type="hidden" name="introductory_lesson_billing" value="free"><p class="description"><strong>Introductory lesson availability</strong> is created here. Its free or paid price is configured by currency region in <a href="'.esc_url(FinanceAdminController::tabUrl(FinanceAdminController::TAB_SETTINGS)).'#regional-pricing">Finance → Settings</a>; no instrument-specific price is configured.</p>'; self::input('gap_between_lessons_minutes', 'Gap between lessons (minutes)', true, 'number', '15'); echo '<p class="description">The introductory Course uses this same duration and gap. New Courses are named “کلاس معارفه [نام ساز]” and “کلاس [نام ساز]”. This creates or safely reconciles the introductory and standard Courses, the standard commercial product, and the public introductory default. The shared regional price is applied automatically.</p>'; }
    private static function courseFields(): void { self::instrumentSelector(); self::input('name_fa', 'Persian name', true); self::input('name_en', 'English name', true); self::select('course_type', 'Course type', ['standard', 'introductory'], 'standard'); self::select('status', 'Status', ['active', 'inactive'], 'active'); self::input('default_duration_minutes', 'Duration minutes', true, 'number', '30'); self::input('default_buffer_minutes', 'Buffer minutes', true, 'number', '15'); }
    private static function instrumentSelector(): void {
        $instruments = (new CoreReadService())->instrumentOptionsForCourse();
        echo '<p><label>Instrument<br><select required name="instrument_id"><option value="">Choose an instrument</option>';
        foreach ($instruments as $instrument) {
            $name = (string) ($instrument->name_en ?: $instrument->name_fa ?: 'Instrument');
            $label = $name . ((string) $instrument->status === 'active' ? '' : ' (inactive)');
            echo '<option value="' . esc_attr((string) $instrument->id) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></label><br><span class="description">Choose the instrument this Course teaches. Archived instruments are unavailable.</span></p>';
    }
    private static function termFields(): void { self::legacyEnrolmentSelector('Enrolment', true); self::input('sequence_number', 'Sequence', true, 'number', '1'); self::select('status', 'Status', ['draft', 'awaiting_payment', 'active', 'completed', 'cancelled'], 'draft'); self::input('lesson_allocation', 'Lesson allocation', true, 'number', '12'); self::input('replacement_allowance', 'Replacement allowance', true, 'number', '2'); self::select('payment_state', 'Claimed payment state (recorded claim, not verified by finance)', ['not_required', 'pending', 'paid', 'failed', 'refunded'], 'not_required'); }

    private static function lessonSelector(string $entity, string $label, bool $required): void {
        $rows=(new CoreReadService())->lessonOperatorOptions($entity);
        echo '<p><label>'.esc_html($label).'<br><select name="'.esc_attr($entity==='lesson'?'replacement_for_lesson_id':$entity.'_id').'"'.($required?' required':'').'><option value="">Choose '.esc_html(strtolower($label)).'</option>';
        foreach($rows as $row){$status=(string)($row->status??'');$text=match($entity){'student'=>(string)($row->display_name?:trim(($row->first_name??'').' '.($row->last_name??''))?:'Student'),'teacher'=>(string)($row->display_name?:$row->english_name?:$row->persian_name?:'Teacher'),'course'=>(string)($row->name_en?:$row->name_fa?:'Course'),'enrolment'=>(string)($row->student?:'Student').' · '.(string)($row->course?:'Course').' · '.(string)($row->teacher?:'Teacher'),'term'=>'Term '.(string)($row->sequence_number??'').' · '.(string)($row->student?:'Student'),'lesson'=>(string)($row->student?:'Student').' · '.(string)($row->course?:'Course').' · '.ucfirst((string)($row->lesson_type??'lesson')),default=>'Record'};if($status!==''&&$status!=='active')$text.=' ('.str_replace('_',' ',$status).')';echo '<option value="'.esc_attr((string)$row->id).'">'.esc_html($text).'</option>';}
        echo '</select></label></p>';
    }

    private static function legacyEnrolmentSelector(string $label, bool $required): void { $rows=(new CoreReadService())->legacyEnrolmentOptionsForTerm(); echo '<p><label>'.esc_html($label).'<br><select name="enrolment_id"'.($required?' required':'').'><option value="">Choose a legacy Enrolment</option>'; foreach($rows as$row){$text=(string)($row->student?:'Student').' · '.(string)($row->course?:'Course').' · '.(string)($row->teacher?:'Teacher');if($row->status!=='active')$text.=' ('.str_replace('_',' ',(string)$row->status).')';echo '<option value="'.esc_attr((string)$row->id).'">'.esc_html($text).'</option>';}echo '</select><br><span class="description">This compatibility form accepts legacy Enrolments only. Use the canonical Term workflow above for a converted Enrolment.</span></label></p>'; }

    private static function lessonSchedules(int $lessonId, string $lessonStatus, int $schedulePointer, bool $readOnly=false): void {
        $state = (new CoreReadService())->lessonSchedule($lessonId);
        $fields=array('version_number','local_wall_date','local_wall_time','schedule_timezone');
        echo '<h2>Schedule</h2>'; if ($state['current']) self::objectTable([$state['current']], null,$fields); else echo '<p>No current schedule.</p>';
        echo '<h3>Schedule history</h3>'; self::objectTable($state['history'], null,$fields);
        if($readOnly)return;
        if($schedulePointer!==(int)($state['current']->id??0)){echo '<p class="notice notice-error">The class schedule pointer needs staff review before it can be changed.</p>';return;}
        if(!in_array($lessonStatus,array('draft','scheduled'),true)){echo '<p>Scheduling is closed for this class status.</p>';return;}
        self::formStart($state['current'] ? 'reschedule' : 'initial_schedule'); echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lessonId) . '">';
        self::input('schedule_timezone', 'Schedule timezone', true, 'text', 'Australia/Brisbane'); self::input('local_wall_date', 'Local date', true, 'date'); self::input('local_wall_time', 'Local time (HH:MM:SS)', true, 'text'); self::input('reason', 'Reason'); submit_button($state['current'] ? 'Reschedule' : 'Create initial schedule'); echo '</form>';
    }

    /**
     * The Classes screen is a read-only record. Scheduling, teacher changes,
     * delivery, attendance and completion are recorded in the Enrolment
     * workspace, so an operator has one authority and one audit trail instead
     * of two forms writing the same class through different services.
     */
    private static function lessonOperationsSection(object $lesson, bool $canonicalLesson): void {
        $url = admin_url('admin.php?page=dzn-enrolment-workspace&class_id=' . (int) $lesson->id);
        echo '<h2>Class operations</h2>';
        echo '<p>' . ($canonicalLesson ? 'This class is governed by a canonical Term schedule.' : 'This is a historical class record.') . ' Schedule changes, teacher changes, delivery, attendance and completion are recorded in the Enrolment workspace, where each operation is re-checked against the current schedule version and kept in one audit trail.</p>';
        echo '<p><a class="button" href="' . esc_url($url) . '">Open this class in the Enrolment workspace</a></p>';
    }

    private static function exceptionList(): void {
        $requested = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : ''; $status = in_array($requested, ['open', 'acknowledged', 'resolved', 'dismissed'], true) ? $requested : null;
        echo '<p>'; foreach (['' => 'All', 'open' => 'Open', 'acknowledged' => 'Acknowledged', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed'] as $value => $label) { $url = add_query_arg(array_filter(['page' => 'dzn-exception', 'status' => $value]), admin_url('admin.php')); echo '<a class="button" href="' . esc_url($url) . '">' . esc_html($label) . '</a> '; } echo '</p>';
        self::objectTable((new CoreReadService())->exceptions($status), 'dzn-exception');
    }

    private static function exceptionDetail(int $id): void {
        $exception = (new CoreReadService())->exception($id);
        if (!$exception) { echo '<p>Exception not found.</p>'; return; }
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=dzn-exception')) . '">← Back to list</a></p><h2>Exception #' . esc_html((string) $id) . '</h2>';
        self::objectTable([$exception], null, ['id', 'uid', 'exception_type', 'severity', 'entity_type', 'entity_id', 'status', 'summary', 'safe_detail', 'error_code', 'detected_at', 'last_seen_at', 'resolved_at', 'resolved_by', 'resolution_note', 'retry_available', 'retry_count']);
        if ($exception->status === 'open') self::actionForm('acknowledge_exception', $id, 'Acknowledge');
        if (in_array($exception->status, ['open', 'acknowledged'], true)) { self::noteActionForm('resolve_exception', $id, 'Resolve'); self::noteActionForm('dismiss_exception', $id, 'Dismiss'); if ((int) $exception->retry_available === 1) self::actionForm('retry_exception', $id, 'Increment retry'); }
    }

    private static function archiveActions(string $entity, int $id, string $status): void { if ($status === 'archived') { self::entityActionForm('restore', $entity, $id, 'Restore'); return; } self::entityActionForm('archive', $entity, $id, 'Archive'); }
    private static function entityActionForm(string $action, string $entity, int $id, string $label): void { self::formStart($action); echo '<input type="hidden" name="entity" value="' . esc_attr($entity) . '"><input type="hidden" name="id" value="' . esc_attr((string) $id) . '">'; submit_button($label, 'secondary', 'submit', false); echo '</form> '; }
    private static function actionForm(string $action, int $id, string $label): void { self::formStart($action); echo '<input type="hidden" name="id" value="' . esc_attr((string) $id) . '">'; submit_button($label, 'secondary', 'submit', false); echo '</form> '; }
    private static function noteActionForm(string $action, int $id, string $label): void { self::formStart($action); echo '<input type="hidden" name="id" value="' . esc_attr((string) $id) . '"><p><label>Resolution note<br><textarea name="resolution_note" rows="3" cols="60"></textarea></label></p>'; submit_button($label, 'secondary', 'submit', false); echo '</form> '; }
    private static function formStart(string $action): void { echo '<form method="post">'; wp_nonce_field(self::nonceAction($action)); echo '<input type="hidden" name="dzn_action" value="' . esc_attr($action) . '">'; }
    private static function input(string $name, string $label, bool $required = false, string $type = 'text', string $value = ''): void { echo '<p><label>' . esc_html($label) . '<br><input class="regular-text" type="' . esc_attr($type) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"' . ($required ? ' required' : '') . '></label></p>'; }
    private static function select(string $name, string $label, array $options, string $selected): void { echo '<p><label>' . esc_html($label) . '<br><select name="' . esc_attr($name) . '">'; foreach ($options as $option) echo '<option value="' . esc_attr($option) . '"' . selected($selected, $option, false) . '>' . esc_html($option) . '</option>'; echo '</select></label></p>'; }

    private static function objectTable(array $records, ?string $page, ?array $allowed = null): void {
        if (!$records) { echo '<p>No records.</p>'; return; }
        $humanReference=$allowed!==null&&in_array('id',$allowed,true)&&in_array('reference_code',$allowed,true);
        $fields = $allowed ?? array_keys(get_object_vars($records[0])); if($humanReference)$fields=array_values(array_filter($fields,static fn($field)=>$field!=='id'));
        $labels=array('reference_code'=>'Reference','display_name'=>'Display name','persian_name'=>'Persian name','english_name'=>'English name','name_en'=>'English name','name_fa'=>'Persian name','first_name'=>'First name','last_name'=>'Last name','student_name'=>'Student','teacher_name'=>'Teacher','course_name'=>'Course','class_status'=>'Class status','schedule_label'=>'Schedule','lesson_type'=>'Class type','canonical_sequence'=>'Class in Term','whatsapp_phone'=>'WhatsApp','country_code'=>'Country','timezone'=>'Time zone','schedule_timezone'=>'Time zone','local_wall_date'=>'Local date','local_wall_time'=>'Local start time','duration_minutes'=>'Lesson length (minutes)','buffer_minutes'=>'Changeover buffer (minutes)','availability_basis'=>'Availability check','version_number'=>'Schedule version','event_type'=>'Schedule change','recorded_at'=>'Recorded','locale'=>'Language/locale','calendar_preference'=>'Calendar','status'=>'Status','instrument'=>'Instrument','course_type'=>'Course type','default_duration_minutes'=>'Lesson duration','default_buffer_minutes'=>'Buffer between lessons','sequence_number'=>'Term number','lifecycle_state'=>'Term status','lesson_allocation'=>'Lessons included','replacement_allowance'=>'Replacement lessons allowed','event_sequence'=>'Event','from_state'=>'Previous status','to_state'=>'New status','reason_code'=>'Reason','evidence_channel'=>'Evidence source','occurred_at'=>'Recorded at');
        echo '<table class="widefat striped"><thead><tr>'; foreach ($fields as $field) echo '<th>' . esc_html($labels[$field]??ucfirst(str_replace('_',' ',(string)$field))) . '</th>'; echo '</tr></thead><tbody>';
        foreach ($records as $record) { echo '<tr>'; foreach ($fields as $field) { $value = $record->$field ?? null; if ($field === 'reference_code' && $humanReference && $page !== null) { $link = '<a href="' . esc_url(add_query_arg(['page' => $page, 'id' => (int) ($record->id??0)], admin_url('admin.php'))) . '">' . esc_html(self::operatorValue((string)$field,$value)) . '</a>'; echo '<td>' . $link . '</td>'; } elseif ($field === 'id' && $page !== null) { $link = '<a href="' . esc_url(add_query_arg(['page' => $page, 'id' => (int) $value], admin_url('admin.php'))) . '">' . esc_html((string) $value) . '</a>'; echo '<td>' . $link . '</td>'; } else echo '<td>' . esc_html(self::operatorValue((string)$field,$value)) . '</td>'; } echo '</tr>'; }
        echo '</tbody></table>';
    }
    private static function operatorValue(string $field,mixed $value):string { if(in_array($field,['status','lifecycle_state','from_state','to_state'],true))return match((string)$value){'active'=>'Active','inactive'=>'Inactive','archived'=>'Archived','authorised'=>'Authorised','current'=>'Current','paused'=>'Paused','closed'=>'Closed','cancelled'=>'Cancelled',default=>self::displayValue($value)}; if($field==='course_type')return match((string)$value){'introductory'=>'Introductory Course','standard'=>'Standard Course',default=>self::displayValue($value)}; if($field==='lesson_type')return match((string)$value){'introductory'=>'Introductory class','standard'=>'Regular class','replacement'=>'Replacement class',default=>self::displayValue($value)}; return self::displayValue($value); }
    private static function displayValue(mixed $value): string { return ($value === null || $value === '' || !is_scalar($value)) ? '—' : (string) $value; }
    private static function redirectNotice(string $notice, bool $error = false, array $extra = []): never {
        $page = sanitize_key(wp_unslash($_GET['page'] ?? 'dzn-platform'));
        $view = sanitize_key(wp_unslash($_GET['view'] ?? ''));
        $viewArgs = $page === 'dzn-teachers-menu' && $view === 'onboarding' ? ['view' => 'onboarding'] : [];
        $url = add_query_arg(array_merge(['page' => $page, 'dzn_notice' => $notice, 'dzn_error' => $error ? '1' : '0'], $viewArgs, $extra), admin_url('admin.php'));
        NonceLifecycleDiagnostic::logStage('redirect_enter');
        nocache_headers();
        if (wp_safe_redirect($url)) exit;
        NonceLifecycleDiagnostic::logStage('redirect_failed');
        wp_die(esc_html($notice), 'Delnavazan', ['response' => $error ? 500 : 200, 'back_link' => true]);
    }
    private static function renderMessages(): void { if (!isset($_GET['dzn_notice'])) return; $notice = sanitize_text_field(wp_unslash($_GET['dzn_notice'])); echo '<div class="notice ' . esc_attr((($_GET['dzn_error'] ?? '') === '1') ? 'notice-error' : 'notice-success') . '"><p>' . esc_html($notice) . '</p></div>'; }
    private static function forbidden(): void { echo '<div class="wrap"><h1>Delnavazan</h1><p>Access denied.</p></div>'; }
    /** Phase 2A.2-N: minimum administrator invocation for canonical Lesson scheduling. */
    private static function canonicalScheduleAction(array $post, string $operation): int {
        if (!current_user_can('dzn_manage_canonical_lesson_schedules')) throw new \RuntimeException('Unauthorized');
        $service = new CanonicalLessonScheduleService();
        $lessonId = absint($post['lesson_id'] ?? 0);
        $key = (string) ($post['idempotency_key'] ?? '');
        $reason = sanitize_key($post['reason_code'] ?? '');
        if ($operation === 'schedule_release') {
            $result = $service->release($lessonId, array(
                'expected_schedule_version_id' => absint($post['expected_schedule_version_id'] ?? 0),
                'reason_code' => $reason,
            ) + self::canonicalEvidence($post), $key);
            return (int) $result['schedule_version_id'];
        }
        $input = array(
            'schedule_timezone' => sanitize_text_field($post['schedule_timezone'] ?? ''),
            'local_wall_date' => sanitize_text_field($post['local_wall_date'] ?? ''),
            'local_wall_time' => sanitize_text_field($post['local_wall_time'] ?? ''),
            'reason_code' => $reason,
            'duration_minutes' => sanitize_text_field($post['duration_minutes'] ?? ''),
            'expected_schedule_version_id' => absint($post['expected_schedule_version_id'] ?? 0),
        ) + self::canonicalEvidence($post);
        if (!empty($post['availability_override'])) {
            $input['availability_override'] = true;
            $input['override_reason_code'] = sanitize_key($post['override_reason_code'] ?? '');
            $input['override_evidence_channel'] = sanitize_key($post['override_evidence_channel'] ?? '');
            $input['override_evidence_reference'] = sanitize_text_field($post['override_evidence_reference'] ?? '');
            $input['override_evidence_at'] = sanitize_text_field($post['override_evidence_at'] ?? '');
        }
        $expectedAssignment = absint($post['expected_assignment_id'] ?? 0);
        $result = $operation === 'schedule_initial' ? $service->schedule($lessonId, $expectedAssignment, $input, $key) : $service->revise($lessonId, $expectedAssignment, $input, $key);
        return (int) $result['schedule_version_id'];
    }
    private static function canonicalLessonSchedule(object $lesson): void {
        if (!current_user_can('dzn_manage_canonical_lesson_schedules')) return;
        echo '<h2>Canonical Lesson schedule</h2>';
        try { $state = (new CanonicalLessonScheduleReadService())->forLesson((int) $lesson->id); }
        catch (\InvalidArgumentException $exception) {
            if ($exception->getMessage() !== 'canonical_schedule_integrity_conflict') throw $exception;
            echo '<p class="notice notice-error">Canonical schedule failed integrity validation.</p>';
            return;
        }
        $scheduleFields=array('version_number','local_wall_date','local_wall_time','schedule_timezone','duration_minutes','buffer_minutes','availability_basis');
        if ($state['active_version']) self::objectTable(array($state['active_version']), null, $scheduleFields); else echo '<p>No applicable canonical schedule.</p>';
        if ($state['versions']) { echo '<h3>Schedule history</h3>'; self::objectTable($state['versions'], null, $scheduleFields); }
        if ($state['events']) { echo '<h3>Schedule changes</h3>'; self::objectTable(array_map(static fn(object $event):array=>array('event_type'=>$event->event_type,'recorded_at'=>$event->recorded_at),$state['events']), null, array('event_type','recorded_at')); }
        if((string)$lesson->lifecycle_state!=='authorised'){echo '<p>Scheduling is closed for this class status.</p>';return;}
        $active = $state['active_version'];
        self::formStart($active ? 'revise_canonical_lesson' : 'schedule_canonical_lesson');
        echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lesson->id) . '">';
        echo '<input type="hidden" name="expected_assignment_id" value="' . esc_attr((string) $lesson->teacher_assignment_id) . '">';
        if ($active) echo '<input type="hidden" name="expected_schedule_version_id" value="' . esc_attr((string) $active->id) . '">';
        self::input('schedule_timezone', 'Schedule timezone', true, 'text', 'Australia/Brisbane');
        self::input('local_wall_date', 'Local date', true, 'date');
        self::input('local_wall_time', 'Local time (HH:MM:SS)', true, 'text');
        self::input('duration_minutes', 'Duration override (minutes, optional)');
        self::input('reason_code', 'Reason code', true);
        self::canonicalEvidenceFields();
        if (current_user_can('dzn_override_canonical_lesson_schedule_availability')) {
            echo '<p><label><input type="checkbox" name="availability_override" value="1"> Administrative availability override</label></p>';
            self::input('override_reason_code', 'Override reason code');
            self::select('override_evidence_channel', 'Override evidence channel', array('staff_record','authenticated_platform','document_reference'), 'staff_record');
            self::input('override_evidence_reference', 'Override evidence reference');
            self::input('override_evidence_at', 'Override evidence UTC', false, 'text', gmdate('Y-m-d H:i:s'));
        }
        submit_button($active ? 'Revise canonical schedule' : 'Create canonical schedule');
        echo '</form>';
        if (!$active) return;
        self::formStart('release_canonical_lesson');
        echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lesson->id) . '">';
        echo '<input type="hidden" name="expected_schedule_version_id" value="' . esc_attr((string) $active->id) . '">';
        self::input('reason_code', 'Reason code', true);
        self::canonicalEvidenceFields();
        submit_button('Release canonical schedule');
        echo '</form>';
    }

    /** Contextual manual completion is independent of schedule-edit access. */
    private static function canonicalLessonCompletionForm(object $lesson): void {
        if (!current_user_can('dzn_manage_canonical_lessons') || (string) $lesson->lifecycle_state !== 'authorised') return;
        try { $state = (new CanonicalLessonScheduleReadService())->forLessonCompletion((int) $lesson->id); }
        catch (\InvalidArgumentException $exception) {
            if ($exception->getMessage() !== 'canonical_schedule_integrity_conflict') throw $exception;
            echo '<p class="notice notice-error">Class completion is unavailable because the schedule failed integrity validation.</p>';
            return;
        }
        $active = $state['active_version'] ?? null;
        if (!$active) { echo '<p class="notice notice-info">Mark as completed becomes available after a canonical schedule is confirmed.</p>'; return; }
        if ((string) $active->ends_at_utc > gmdate('Y-m-d H:i:s')) { echo '<p class="notice notice-info">Mark as completed becomes available after the scheduled class ends.</p>'; return; }
        echo '<h2>Class completion</h2><p>Record the completed class with an operator evidence reference. This final action remains subject to the canonical delivery integrity checks.</p>';
        self::formStart('complete_canonical_lesson');
        echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $lesson->id) . '">';
        self::canonicalEvidenceFields();
        submit_button('Mark class as completed', 'primary');
        echo '</form>';
    }
}
