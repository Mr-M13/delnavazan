<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Finance\Intro\IntroPaymentService;
use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalEnrolmentLifecycleRepository,CanonicalLessonScheduleRepository,CommercialAuthorityRepository,ConfirmedIntroBookingCancellationRepository,LessonRescheduleRepository,PostIntroRepository};
use Delnavazan\Platform\Core\Support\PersianCalendar;
use Delnavazan\Platform\Integrations\BookingCalendarProjectionService;
use Delnavazan\Platform\Portals\PortalPrincipalResolver;

/**
 * Cancellation, Student no-show closure and reschedule authority for a confirmed
 * introductory booking.
 *
 * An introductory booking is a booking-request confirmation, not a canonical Term
 * Lesson. This service therefore owns exactly that aggregate: it never invents a
 * Term, Enrolment or synthetic Lesson. Ownership is proven for the administrator,
 * the Student and the confirming Teacher. A reschedule revalidates the real
 * Teacher/Student occupancy, protected continuation holds and commercial capacity
 * before changing the confirmation. Every decision is append-only audited and
 * queues the same durable notification rows as the rest of the booking lifecycle.
 */
final class IntroLessonLifecycleService {
    public const REASONS = array('student_requested', 'teacher_requested', 'operational_change', 'duplicate_request');
    /** Closure reason recorded when the Student did not attend the confirmed introduction. */
    public const NO_SHOW_REASON = 'student_no_show';

    private string $p;

    public function __construct(private ?BookingCalendarProjectionService $projector = null, private ?ConfirmedIntroBookingCancellationRepository $cancellations = null) {
        $this->cancellations ??= new ConfirmedIntroBookingCancellationRepository();
        global $wpdb;
        $this->p = $wpdb->prefix . 'dzn_';
    }

    /** @return array{confirmation_id:int,state:string,message:string,provider_sync:string} */
    public function cancel(int $requestId, string $actorRole, string $reason, string $idempotencyKey, int $expectedId = 0, int $expectedVersion = 0): array {
        return $this->close($requestId, $actorRole, $this->reason($reason), 'cancelled', $idempotencyKey, $expectedId, $expectedVersion);
    }

    /**
     * Cancel inside a transaction owned by the caller (Academy atomic rebook).
     *
     * Every write here is a row/notification/outbox write; provider retraction is a durable job, so
     * no external call escapes the owner's transaction. The owner must roll back on any failure.
     *
     * @return array{confirmation_id:int,state:string,message:string,provider_sync:string}
     */
    public function cancelWithinTransaction(int $requestId, string $actorRole, string $reason, string $idempotencyKey, int $expectedId = 0, int $expectedVersion = 0): array {
        return $this->close($requestId, $actorRole, $this->reason($reason), 'cancelled', $idempotencyKey, $expectedId, $expectedVersion, '', null, true);
    }

    /**
     * Close a confirmed introductory booking because the Student did not attend.
     *
     * The Administrator attests the no-show after the agreed start time. The booking
     * then closes as `student_no_show` rather than as a cancellation, so the record
     * states what actually happened. A closure already written for another reason (an
     * operator who could only choose a cancellation reason) is reclassified in place
     * instead of being duplicated. No Student notice is queued: no approved no-show
     * template exists, and telling the Student the lesson "was cancelled" would
     * misstate the record; the same is true for the Teacher. No automatic notice is
     * queued for either party: the follow-up stays an operator action.
     *
     * @return array{confirmation_id:int,state:string,message:string,provider_sync:string}
     */
    public function closeAsStudentNoShow(int $requestId, string $idempotencyKey, int $expectedId = 0, int $expectedVersion = 0, string $note = ''): array {
        return $this->close($requestId, 'admin', self::NO_SHOW_REASON, self::NO_SHOW_REASON, $idempotencyKey, $expectedId, $expectedVersion, $note);
    }

    /**
     * Cancel a confirmed introductory booking because its Student said they will not attend.
     *
     * The sender's number has already been proven to belong to $studentId by the notification
     * contact projection, so this path does not resolve a portal session: it binds the command to
     * that exact Student, refuses a request owned by anyone else, and records the attribution as a
     * verified sender reply rather than an administrator decision. The closure itself is the same
     * reviewed cancellation: the Teacher and the Student are notified and the provider projection
     * is retracted. Nothing is inferred about attendance or payment.
     *
     * @return array{confirmation_id:int,state:string,message:string,provider_sync:string}
     */
    public function cancelFromVerifiedReply(int $requestId, int $studentId, string $reason, string $idempotencyKey, string $note = ''): array {
        if ($studentId < 1) throw new \InvalidArgumentException('intro_reply_sender_required');
        return $this->close($requestId, 'student', $this->reason($reason), 'cancelled', $idempotencyKey, 0, 0, $note, $studentId);
    }

    /** @return array{confirmation_id:int,state:string,message:string,provider_sync:string} */
    private function close(int $requestId, string $actorRole, string $reason, string $mode, string $idempotencyKey, int $expectedId = 0, int $expectedVersion = 0, string $note = '', ?int $verifiedStudentId = null, bool $withinTransaction = false): array {
        if ($requestId < 1) throw new \InvalidArgumentException('Choose an introductory booking');
        $noShow = $mode === self::NO_SHOW_REASON;
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') throw new \InvalidArgumentException('A command key is required');
        global $wpdb;
        $repository = $this->cancellations;
        $keyDigest = hash_hmac('sha256', 'intro-cancel-command:' . $idempotencyKey, wp_salt('dzn_intro_cancellation'));
        $evidenceDigest = hash_hmac('sha256', 'intro-cancel-evidence:' . $idempotencyKey, wp_salt('dzn_intro_cancellation'));
        $payloadDigest = hash_hmac('sha256', 'intro-cancel-payload:' . $requestId . '|' . $reason . '|' . $expectedId . '|' . $expectedVersion, wp_salt('dzn_intro_cancellation'));
        $bookingLockStudentId = 0;
        if (!$withinTransaction) $repository->begin();
        try {
            if ($winner = $repository->command($keyDigest)) {
                $result = $this->replayCancellation($winner, $payloadDigest, $mode);
                if (!$withinTransaction) $repository->commit();
                return $result;
            }
            // Same root order as the Academy rebook and every other booking write: Student root,
            // then Teacher root, then the aggregate rows. The unlocked preview only identifies the
            // roots; every fact is re-read and re-verified after both roots are held.
            $previewRequest = $repository->requestForRead($requestId);
            if (!$previewRequest || $previewRequest->privacy_erased_at !== null) throw new \InvalidArgumentException('Introductory booking not found');
            $previewConfirmation = $repository->confirmationForRequest($requestId);
            if (!$previewConfirmation) throw new \InvalidArgumentException('intro_booking_confirmation_required');
            $rootStudentId = (int) ($previewConfirmation->student_id ?? 0);
            $rootTeacherId = (int) ($previewConfirmation->teacher_id ?? 0);
            $rootActor = max(0, (int) get_current_user_id());
            $rootNow = gmdate('Y-m-d H:i:s');
            // Serialize the closure with continuation/preparation/activation work for this Student
            // before any row lock is taken; activation holds the same connection-scoped lock.
            if ($rootStudentId > 0) {
                PostIntroBookingLock::acquire($rootStudentId);
                $bookingLockStudentId = $rootStudentId;
            }
            // The commercial serialization root must be taken before the scheduling roots: the
            // closure writes commercial offers/obligations, and commercial commands take this root
            // before any Enrolment-chain or Teacher-root lock. Taking it first keeps that order.
            if ($rootStudentId > 0) (new CommercialAuthorityRepository())->lockAccountRoot($rootStudentId, $rootActor);
            $schedules = new CanonicalLessonScheduleRepository();
            if ($rootStudentId > 0) $schedules->ensureAndLockStudentRoot($rootStudentId, $rootNow, $rootActor);
            // A linked post-intro Enrolment chain must be locked in the documented global order:
            // Student scheduling root → Student–Course identity root → Enrolment → Teacher root.
            // Taking the identity root before the Teacher root also serializes the ORP-FIN-006
            // partial-activation reconciliation inside this transaction.
            if ($rootStudentId > 0) {
                $postIntroPreview = new PostIntroRepository();
                $previewPreparation = $postIntroPreview->preparationByBooking($requestId);
                if ($postIntroPreview->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
                if ($previewPreparation && (int) ($previewPreparation->enrolment_id ?? 0) > 0 && (int) ($previewPreparation->standard_course_id ?? 0) > 0) {
                    (new CanonicalEnrolmentLifecycleRepository())->lockRoot((object) array(
                        'student_id' => $rootStudentId,
                        'course_id' => (int) $previewPreparation->standard_course_id,
                    ));
                }
            }
            if ($rootTeacherId > 0) $schedules->ensureAndLockTeacherRoot($rootTeacherId, $rootNow, $rootActor);
            do_action('dzn_intro_cancellation_teacher_root_held', $requestId, $rootTeacherId);

            $request = $repository->requestForUpdate($requestId);
            if (!$request || $request->privacy_erased_at !== null) throw new \InvalidArgumentException('Introductory booking not found');
            $confirmation = $repository->confirmationForRequest($requestId, true);
            if (!$confirmation) throw new \InvalidArgumentException('intro_booking_confirmation_required');
            if ((int) ($confirmation->student_id ?? 0) !== $rootStudentId
                || (int) $confirmation->teacher_id !== $rootTeacherId) {
                throw new \RuntimeException('Booking confirmation changed concurrently');
            }
            [$actorId, $actorType] = $this->authorise($actorRole, $request, $confirmation, $verifiedStudentId);
            if ($expectedId > 0 && (int) $confirmation->id !== $expectedId) throw new \RuntimeException('Booking confirmation changed concurrently');
            if ($expectedVersion > 0 && (int) $confirmation->version !== $expectedVersion) throw new \RuntimeException('Booking confirmation changed concurrently');
            if ((string) $confirmation->state === 'cancelled') {
                $existing = $repository->cancellationForConfirmation((int) $confirmation->id, true);
                if (!$noShow) {
                    // Reconcile legacy cancelled bookings whose monetary state was left open; a
                    // normal already-closed replay is an idempotent no-op.
                    $this->closeCancelledBookingMoneyState($requestId, false, $actorType, $actorId, $idempotencyKey, gmdate('Y-m-d H:i:s'));
                    if (!$withinTransaction) $repository->commit();
                    return array('confirmation_id' => (int) $confirmation->id, 'state' => 'cancelled', 'message' => 'This introductory lesson was already cancelled. No duplicate cancellation, notice or retraction job was created.', 'provider_sync' => 'not_required');
                }
                if (!$existing) throw new \RuntimeException('intro_closure_evidence_missing');
                if ((string) $existing->reason_code === self::NO_SHOW_REASON) {
                    if (!$withinTransaction) $repository->commit();
                    return array('confirmation_id' => (int) $confirmation->id, 'state' => self::NO_SHOW_REASON, 'message' => 'This introductory booking is already recorded as a Student no-show. No duplicate record, notice or retraction job was created.', 'provider_sync' => 'not_required');
                }
                // The booking was already closed for another reason. The confirmed time,
                // the Teacher and the Student are unchanged, so only the recorded outcome
                // is corrected: the closure row, the request resolution and the
                // coordination case are relabelled in place and the original evidence is
                // kept rather than replaced by a second closure.
                $now = gmdate('Y-m-d H:i:s');
                $previousResolution = (string) $confirmation->resolution_state;
                if ($previousResolution !== self::NO_SHOW_REASON) $repository->reclassifyClosure($requestId, $previousResolution, self::NO_SHOW_REASON, $now, $actorId);
                $repository->updateCancellationReason((int) $existing->id, self::NO_SHOW_REASON);
                $repository->reclassifyCoordinationCase($requestId, self::NO_SHOW_REASON, self::NO_SHOW_REASON, $now, $actorId);
                $repository->insertCommand(array(
                    'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
                    'command_key_digest' => $keyDigest,
                    'command_payload_digest' => $payloadDigest,
                    'cancellation_id' => (int) $existing->id,
                    'result_state' => self::NO_SHOW_REASON,
                    'created_at' => $now,
                    'created_by' => $actorId,
                ));
                $this->audit($requestId, 'booking_request.intro_closure_reclassified', $actorType, $actorId, self::NO_SHOW_REASON, array(
                    'confirmation_id' => (int) $confirmation->id,
                    'actor_role' => $actorRole,
                    'cancellation_id' => (int) $existing->id,
                    'from_reason_code' => (string) $existing->reason_code,
                    'previous_request_resolution' => $previousResolution,
                    'student_notice' => 'not_queued_no_show',
                    'note' => $note,
                ), 'intro-no-show-reclassify:' . $idempotencyKey, $now);
                $this->closeCancelledBookingMoneyState($requestId, true, $actorType, $actorId, $idempotencyKey, $now);
                if (!$withinTransaction) $repository->commit();
                return array('confirmation_id' => (int) $confirmation->id, 'state' => self::NO_SHOW_REASON, 'message' => 'The recorded closure was reclassified as a Student no-show. No automatic notice was sent; follow up with the Student directly.', 'provider_sync' => 'not_required');
            }
            $studentId = (int) ($confirmation->student_id ?? 0);
            if ($studentId < 1) throw new \InvalidArgumentException('Resolved Student required');
            $now = gmdate('Y-m-d H:i:s');
            $cancellationId = $repository->insertCancellation(array(
                'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
                'confirmation_id' => (int) $confirmation->id,
                'booking_request_id' => $requestId,
                'delivery_id' => (int) $confirmation->delivery_id,
                'teacher_id' => (int) $confirmation->teacher_id,
                'student_id' => $studentId,
                'reason_code' => $reason,
                'evidence_reference_digest' => $evidenceDigest,
                'previous_confirmation_state' => (string) $confirmation->state,
                'previous_delivery_state' => (string) $confirmation->delivery_state,
                'previous_request_lifecycle' => (string) $confirmation->lifecycle_status,
                'previous_request_resolution' => (string) $confirmation->resolution_state,
                'cancelled_at' => $now,
                'cancelled_by' => $actorId,
                'command_key_digest' => $keyDigest,
                'created_at' => $now,
            ));
            $repository->transitionConfirmation((int) $confirmation->id, (int) $confirmation->version, (string) $confirmation->state, 'cancelled', $now, $actorId);
            $repository->transitionDelivery((int) $confirmation->delivery_id, (string) $confirmation->delivery_state, 'cancelled', $now);
            $repository->cancelRequest($requestId, (string) $confirmation->lifecycle_status, (string) $confirmation->resolution_state, $noShow ? self::NO_SHOW_REASON : 'cancelled', $now, $actorId);
            $repository->closeCoordinationCase($requestId, $now, $actorId, $noShow ? self::NO_SHOW_REASON : 'closed', $noShow ? self::NO_SHOW_REASON : 'booking_cancelled');
            // A no-show closure queues no automatic notice for either party: the only
            // approved cancellation templates state that the Academy cancelled the
            // introduction, which would misstate a Student no-show. The follow-up is an
            // operator action for both the Student and the Teacher.
            if (!$noShow) {
                $this->queueNotification((int) $confirmation->delivery_id, (int) $confirmation->id, 'cancelled_teacher', $now, false);
                if (class_exists('Delnavazan\\Platform\\Integrations\\Notifications\\Rules\\NotificationRuleEventPublisher')) {
                    try {
                        global $wpdb;
                        $row = $wpdb->get_row($wpdb->prepare(
                            "SELECT t.display_name AS teacher_name, s.display_name AS student_name, cr.name_fa AS course_name, cr.name_en AS course_name_en
                               FROM {$wpdb->prefix}dzn_teachers t
                               JOIN {$wpdb->prefix}dzn_students s ON s.id = %d
                               LEFT JOIN {$wpdb->prefix}dzn_courses cr ON cr.id = %d
                              WHERE t.id = %d LIMIT 1",
                            (int) $confirmation->student_id, (int) ($confirmation->course_id ?? 0), (int) $confirmation->teacher_id
                        ));
                        \Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleEventPublisher::dispatch(
                            'booking.cancelled.teacher', 'booking', (int) $confirmation->id,
                            array(
                                'teacher_id' => (int) $confirmation->teacher_id,
                                'start_at' => (string) ($confirmation->starts_at_utc ?? ''),
                                'course' => !empty($row->course_name) ? (string) $row->course_name : (string) ($row->course_name_en ?? ''),
                                'teacher' => (string) ($row->teacher_name ?? ''),
                                'student' => (string) ($row->student_name ?? ''),
                                'when' => (string) ($confirmation->starts_at_utc ?? ''),
                                'teacher_portal_url' => home_url('/teacher-portal/'),
                            ),
                            'intro_cancel:' . (int) $confirmation->id, true
                        );
                    } catch (\Throwable $error) {
                        // Fail-soft: the durable legacy queue already owns the notice.
                    }
                }
            }
            $secret = $repository->projectionSecret((int) $confirmation->id);
            $centralClassroom = null;
            if (class_exists('Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceRepository')) {
                $centralClassroom = (new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository())
                    ->activeClassroomForBooking((int) $confirmation->id);
            }
            $needsProviderRetraction = (bool) $secret || (bool) $centralClassroom;
            $jobId = $repository->insertRetractionJob(array(
                'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
                'cancellation_id' => $cancellationId,
                'confirmation_id' => (int) $confirmation->id,
                'connection_id' => $centralClassroom && ! $secret ? 0 : (int) $confirmation->connection_id,
                'teacher_id' => (int) $confirmation->teacher_id,
                'state' => 'queued',
                'idempotency_key' => hash_hmac('sha256', 'intro-cancel-retraction:' . $cancellationId, wp_salt('dzn_intro_cancellation')),
                'attempt_count' => 0,
                'next_attempt_at' => $now,
                'lease_token_digest' => null,
                'lease_expires_at' => null,
                'last_error_code' => null,
                'completed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            $repository->insertCommand(array(
                'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
                'command_key_digest' => $keyDigest,
                'command_payload_digest' => $payloadDigest,
                'cancellation_id' => $cancellationId,
                'result_state' => $mode,
                'created_at' => $now,
                'created_by' => $actorId,
            ));
            $this->audit($requestId, $noShow ? 'booking_request.intro_student_no_show' : 'booking_request.intro_cancelled', $actorType, $actorId, $reason, array(
                'confirmation_id' => (int) $confirmation->id,
                'actor_role' => $actorRole,
                'cancellation_id' => $cancellationId,
                'retraction_job_id' => $jobId,
                'starts_at_utc' => (string) $confirmation->starts_at_utc,
                'timezone' => (string) $confirmation->schedule_timezone,
                'resolution_state' => $noShow ? self::NO_SHOW_REASON : 'cancelled',
                'student_notice' => $noShow ? 'not_queued_no_show' : 'removed',
                'teacher_notice' => $noShow ? 'not_queued_no_show' : 'queued',
                'note' => $note,
                'provider_sync' => 'queued',
            ), ($noShow ? 'intro-no-show:' : 'intro-cancel:') . $idempotencyKey, $now);
            // The booking aggregate is closed above; the Phase-Q continuation hold this introduction
            // owns is a separate aggregate the cancellation authority does not otherwise touch.
            // Cancelling an introduction whose scheduled window already ended must therefore also
            // release that hold, otherwise the Teacher's weekly slot stays blocked by an active
            // reservation. The release is a no-op for every booking that never produced a hold.
            $this->releaseContinuationHoldForCancelledBooking($requestId, $actorType, $actorId, $idempotencyKey);
            $this->closeCancelledBookingMoneyState($requestId, $noShow, $actorType, $actorId, $idempotencyKey, $now);
            if (!$withinTransaction) $repository->commit();
            $providerSync = $needsProviderRetraction ? 'queued' : 'not_required';
            if ($noShow) {
                return array(
                    'confirmation_id' => (int) $confirmation->id,
                    'state' => self::NO_SHOW_REASON,
                    'message' => $needsProviderRetraction
                        ? 'Introductory booking closed as a Student no-show. Google Calendar/Meet retraction is queued for the provider worker. No automatic notice was sent to the Student or the Teacher.'
                        : 'Introductory booking closed as a Student no-show; no active provider projection required retraction. No automatic notice was sent to the Student or the Teacher.',
                    'provider_sync' => $providerSync,
                );
            }
            return array(
                'confirmation_id' => (int) $confirmation->id,
                'state' => 'cancelled',
                'message' => $needsProviderRetraction
                    ? 'Introductory lesson cancelled. The Teacher notice is queued; Google Calendar/Meet retraction is queued for the provider worker.'
                    : 'Introductory lesson cancelled. The Teacher notice is queued; no active provider projection required retraction.',
                'provider_sync' => $providerSync,
            );
        } catch (\Throwable $exception) {
            $contention = BookingContention::capture($exception, BookingContentionException::TEACHER_BUSY);
            if (!$withinTransaction) {
                $repository->rollback();
                if ($winner = $repository->command($keyDigest)) return $this->replayCancellation($winner, $payloadDigest, $mode);
            }
            throw $contention ?? $exception;
        } finally {
            if ($bookingLockStudentId > 0) PostIntroBookingLock::release($bookingLockStudentId);
        }
    }

    private function replayCancellation(object $command, string $payloadDigest, string $mode): array {
        if (!hash_equals((string) $command->command_payload_digest, $payloadDigest)) throw new IdempotencyConflictException('Idempotency conflict');
        $cancellation = $this->cancellations->cancellation((int) $command->cancellation_id);
        if (!$cancellation) throw new \RuntimeException('Contaminated cancellation command');
        if ($mode === self::NO_SHOW_REASON) return array('confirmation_id' => (int) $cancellation->confirmation_id, 'state' => self::NO_SHOW_REASON, 'message' => 'This introductory booking is already recorded as a Student no-show. No duplicate record, notice or retraction job was created.', 'provider_sync' => 'not_required');
        return array('confirmation_id' => (int) $cancellation->confirmation_id, 'state' => 'cancelled', 'message' => 'This introductory lesson was already cancelled. No duplicate cancellation, notice or retraction job was created.', 'provider_sync' => 'not_required');
    }

    /**
     * Release the Phase-Q continuation hold when the cancelled introduction already ended.
     *
     * The hold lives on the continuation case this booking owns after delivery; the cancellation
     * authority does not otherwise touch that aggregate, so without this release a cancelled
     * introduction leaves the Teacher's weekly slot blocked by an active reservation. The lookup is
     * the same introduced-lesson query the Academy rebook uses, and the release itself is a no-op
     * for every introduction that never produced a continuation case or an active reservation.
     */
    private function releaseContinuationHoldForCancelledBooking(int $requestId, string $actorType, int $actorId, string $idempotencyKey): void {
        global $wpdb;
        $introLessonId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->p}lessons WHERE booking_request_id=%d AND lesson_type='introductory' AND archived_at IS NULL ORDER BY id DESC LIMIT 1",
            $requestId
        ));
        if ($introLessonId < 1) return;
        (new CanonicalContinuationService())->releaseHoldForCancelledBookingWithinTransaction($introLessonId, $actorType, $actorId, 'intro-cancel-release-hold:' . $idempotencyKey);
    }

    /**
     * Close the monetary state the booking closure ends, inside the cancellation transaction.
     *
     * A still-pending introductory payment obligation is cancelled and its local Checkout attempt
     * is closed even for an introduction with no Lesson yet. Where the introduction produced a
     * continuation case, any unpaid commercial offer and hosted Checkout are retired so a delayed
     * payment cannot reactivate the closed continuation. Both closes are idempotent and roll back
     * with the booking closure on failure.
     */
    private function closeCancelledBookingMoneyState(int $requestId, bool $noShow, string $actorType, int $actorId, string $idempotencyKey, string $now): void {
        $reason = $noShow ? PostIntroCancellationService::REASON_NO_SHOW : PostIntroCancellationService::REASON_CANCELLED;
        (new IntroPaymentService())->closeForBookingClosureWithinTransaction($requestId, $reason, $now);
        global $wpdb;
        $introLessonId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->p}lessons WHERE booking_request_id=%d AND lesson_type='introductory' AND archived_at IS NULL ORDER BY id DESC LIMIT 1",
            $requestId
        ));
        if ($introLessonId < 1) return;
        (new PostIntroCancellationService())->closeForCancelledBookingWithinTransaction(
            $introLessonId,
            $actorType,
            max(1, $actorId),
            $idempotencyKey,
            $now,
            $noShow,
            $requestId
        );
    }

    /**
     * Administrator total-override reschedule for a confirmed introduction.
     *
     * The administrator has already attested that the Teacher and the Student agreed
     * to the new time. Availability, Teacher/Student occupancy, continuation holds and
     * commercial capacity are therefore bypassed, while the ordinary confirmation
     * update, notification queue, provider revision and audit remain unchanged.
     *
     * @return array{confirmation_id:int,state:string,local_label:string,provider_sync:string}
     */
    public function administratorTotalOverrideReschedule(int $requestId, array $slot, string $reason, string $idempotencyKey, int $expectedId = 0, int $expectedVersion = 0): array {
        if (!current_user_can('dzn_manage_booking_request_coordination')
            || !current_user_can('dzn_manage_teacher_availability_assent')
            || !current_user_can('dzn_override_canonical_lesson_schedule_availability')) {
            throw new \RuntimeException('Unauthorized');
        }
        return $this->reschedule($requestId, 'admin', $slot, $reason, $idempotencyKey, $expectedId, $expectedVersion, true, true);
    }

    /** @return array{confirmation_id:int,state:string,local_label:string,provider_sync:string} */
    public function reschedule(int $requestId, string $actorRole, array $slot, string $reason, string $idempotencyKey, int $expectedId = 0, int $expectedVersion = 0, bool $administratorOverride = false, bool $totalOverride = false): array {
        if ($requestId < 1) throw new \InvalidArgumentException('Choose an introductory booking');
        if (!in_array($actorRole, array('admin', 'teacher'), true)) throw new \RuntimeException('Unauthorized');
        $reason = $this->reason($reason);
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') throw new \InvalidArgumentException('A command key is required');
        if ($expectedVersion < 1) throw new \InvalidArgumentException('A current booking confirmation version is required');
        global $wpdb;
        $request = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}booking_requests WHERE id=%d AND privacy_erased_at IS NULL", $requestId));
        if (!$request) throw new \InvalidArgumentException('Introductory booking not found');
        $confirmation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}booking_request_confirmations WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1", $requestId));
        if (!$confirmation) throw new \InvalidArgumentException('intro_booking_confirmation_required');
        // A recorded outcome freezes the introductory occurrence as history. Repurposing a
        // delivered introduction by rescheduling it (the request #56 seam) is refused here;
        // the first regular class is moved through its own action instead.
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->p}booking_request_intro_outcomes WHERE booking_request_id=%d LIMIT 1", $requestId))) throw new \InvalidArgumentException('intro_occurrence_history_locked');
        if (!in_array((string) $confirmation->state, array('confirmed', 'awaiting_payment', 'pending_projection', 'retryable', 'awaiting_conference'), true)) throw new \InvalidArgumentException('intro_lesson_not_reschedulable');
        [$actorId, $actorType] = $this->authorise($actorRole, $request, $confirmation);
        if ($expectedId > 0 && (int) $confirmation->id !== $expectedId) throw new \RuntimeException('Booking confirmation changed concurrently');
        if ($expectedVersion > 0 && (int) $confirmation->version !== $expectedVersion) throw new \RuntimeException('Booking confirmation changed concurrently');
        $timezone = trim((string) ($slot['timezone'] ?? $confirmation->schedule_timezone));
        if (!in_array($timezone, timezone_identifiers_list(), true)) throw new \InvalidArgumentException('Choose a valid service-area timezone');
        $calendar = 'persian' === strtolower(trim((string) ($slot['calendar'] ?? 'gregorian'))) ? 'persian' : 'gregorian';
        $date = $this->gregorianWallDate($calendar, $slot);
        $time = trim((string) ($slot['local_start_time'] ?? ''));
        if (preg_match('/^\d{2}:\d{2}$/D', $time)) $time .= ':00';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1 || preg_match('/^\d{2}:\d{2}:\d{2}$/D', $time) !== 1) throw new \InvalidArgumentException('Choose a valid local date and start time');
        $zone = new \DateTimeZone($timezone);
        $local = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . $time, $zone);
        if (!$local || $local->format('Y-m-d H:i:s') !== $date . ' ' . $time) throw new \InvalidArgumentException('This local time does not exist in the chosen timezone');
        $requestedTime = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}booking_request_requested_times WHERE id=%d AND booking_request_id=%d",
            (int) $confirmation->requested_time_id,
            $requestId
        ));
        $duration = max(5, (int) round((strtotime((string) $confirmation->ends_at_utc . ' UTC') - strtotime((string) $confirmation->starts_at_utc . ' UTC')) / 60));
        if ($requestedTime) $duration = max(5, (int) $requestedTime->instructional_duration_minutes);
        $buffer = max(0, (int) ($requestedTime->buffer_minutes ?? 0));
        $end = $local->modify('+' . $duration . ' minutes');
        $occupiedEnd = $end->modify('+' . $buffer . ' minutes');
        $utc = new \DateTimeZone('UTC');
        $startsAtUtc = $local->setTimezone($utc)->format('Y-m-d H:i:s');
        $endsAtUtc = $end->setTimezone($utc)->format('Y-m-d H:i:s');
        $occupiedEndsAtUtc = $occupiedEnd->setTimezone($utc)->format('Y-m-d H:i:s');
        if ($startsAtUtc <= gmdate('Y-m-d H:i:s')) throw new \InvalidArgumentException('Choose a future introductory time');
        $studentId = (int) ($request->student_id ?? 0);
        if ($studentId < 1) throw new \InvalidArgumentException('Resolved Student required');
        $teacherId = (int) $confirmation->teacher_id;
        $now = gmdate('Y-m-d H:i:s');
        $confirmationState = (string) $confirmation->state;
        $providerSync = 'not_required';
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || $wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('Intro reschedule transaction start failed');
        try {
            // Same global order as intake and acceptance: Student root, then Teacher root.
            $schedules = new CanonicalLessonScheduleRepository();
            $schedules->ensureAndLockStudentRoot($studentId, $now, $actorId);
            $schedules->ensureAndLockTeacherRoot($teacherId, $now, $actorId);
            $locked = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}booking_request_confirmations WHERE id=%d FOR UPDATE", (int) $confirmation->id));
            if (!$locked) throw new \RuntimeException('Booking confirmation changed concurrently');
            // Re-check under the row lock: a recorded outcome freezes the occurrence forever.
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->p}booking_request_intro_outcomes WHERE booking_request_id=%d LIMIT 1", $requestId))) throw new \InvalidArgumentException('intro_occurrence_history_locked');
            if (!in_array((string) $locked->state, array('confirmed', 'awaiting_payment', 'pending_projection', 'retryable', 'awaiting_conference'), true)) throw new \InvalidArgumentException('intro_lesson_not_reschedulable');
            if ($expectedId > 0 && (int) $locked->id !== $expectedId) throw new \RuntimeException('Booking confirmation changed concurrently');
            if ($expectedVersion > 0 && (int) $locked->version !== $expectedVersion) throw new \RuntimeException('Booking confirmation changed concurrently');
            do_action('dzn_intro_reschedule_locked', (int) $locked->id, (int) $locked->version);
            $confirmationState = (string) $locked->state;
            $courseId = (int) ($locked->course_id ?? $request->selected_intro_course_id ?? 0);
            $coveredByPublishedAvailability = $this->coveredByPublishedAvailability($teacherId, $startsAtUtc, $occupiedEndsAtUtc, $courseId > 0 ? $courseId : null);
            if (! $totalOverride) {
                if (! $coveredByPublishedAvailability && $actorType !== 'teacher' && !($administratorOverride && $actorType === 'administrator')) {
                    throw new \InvalidArgumentException('The Teacher must explicitly choose a time outside published availability.');
                }
                // Booking authority, not canonical-only occupancy: an intro confirmation or a
                // pending offer for the same Teacher must be re-read under the root. Pending
                // offers are retired by the winner below rather than treated as hard refusals.
                $conflict = (new BookingTeacherOccupancyReadService())->overlapping($teacherId, $startsAtUtc, $occupiedEndsAtUtc, 0, $requestId, false);
                if ($conflict) throw new \InvalidArgumentException('The Teacher already has a class at that time. Choose another slot.');
                try {
                    CanonicalContinuationCapacityAuthority::assertNoActiveHold($teacherId, $startsAtUtc, $occupiedEndsAtUtc);
                    CommercialCapacityAuthority::assertNoConflictingClaim($teacherId, $startsAtUtc, $occupiedEndsAtUtc);
                } catch (\InvalidArgumentException $exception) {
                    if ($exception->getMessage() === 'teacher_slot_conflict') throw new \InvalidArgumentException('The Teacher has a reserved continuation slot at that time. Choose another slot.');
                    throw $exception;
                }
                // The booking being moved is not its own conflict: its confirmation is stored
                // against one of its requested times, so exclude the request itself.
                if ((new LessonRescheduleRepository())->studentConflict($studentId, $startsAtUtc, $occupiedEndsAtUtc, 0, $requestId)) {
                    throw new \InvalidArgumentException('The Student already has a class at that time. Choose another slot.');
                }
            }
            (new BookingOfferRetirementService())->retireCompeting($teacherId, $startsAtUtc, $occupiedEndsAtUtc, $requestId, $now);
            $providerColumns = $confirmationState === 'confirmed' ? ",failure_reason_code='reschedule_provider_pending:revision_required',attempt_count=0,next_attempt_at=%s" : '';
            $updateArgs = array($startsAtUtc, $endsAtUtc, $timezone, $date, $time, $now, $actorId);
            if ($confirmationState === 'confirmed') $updateArgs[] = $now;
            $updateArgs[] = (int) $locked->id;
            $updateArgs[] = (int) $locked->version;
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->p}booking_request_confirmations SET starts_at_utc=%s,ends_at_utc=%s,schedule_timezone=%s,local_wall_date=%s,local_wall_time=%s,version=version+1,updated_at=%s,updated_by=%d{$providerColumns} WHERE id=%d AND version=%d",
                ...$updateArgs
            ));
            if ($updated !== 1) throw new \RuntimeException('Booking confirmation changed concurrently');
            if ($requestedTime) {
                $requestedTimeUpdated = $wpdb->query($wpdb->prepare(
                    "UPDATE {$this->p}booking_request_requested_times SET local_date=%s,local_start_time=%s,timezone=%s,starts_at_utc=%s,instructional_ends_at_utc=%s,occupied_ends_at_utc=%s,version=version+1 WHERE id=%d",
                    $date,
                    $time,
                    $timezone,
                    $startsAtUtc,
                    $endsAtUtc,
                    $occupiedEndsAtUtc,
                    (int) $requestedTime->id
                ));
                if ($requestedTimeUpdated !== 1) throw new \RuntimeException('Booking requested time changed concurrently');
            }
            if (IntroRecurringSlotOverridePolicy::requiresRecord($actorType, $coveredByPublishedAvailability)) {
                $this->recordRecurringSlotOverride((int) $locked->id, (int) $locked->booking_request_id, (int) $locked->teacher_id, $actorType, $actorId, $startsAtUtc, $endsAtUtc, $timezone, $date, $time, $now);
            }
            $this->queueNotification((int) $locked->delivery_id, (int) $locked->id, 'rescheduled', $now, true);
            $this->audit($requestId, 'booking_request.intro_rescheduled', $actorType, $actorId, $reason, array(
                'confirmation_id' => (int) $locked->id,
                'actor_role' => $actorRole,
                'previous_starts_at_utc' => (string) $locked->starts_at_utc,
                'starts_at_utc' => $startsAtUtc,
                'ends_at_utc' => $endsAtUtc,
                'timezone' => $timezone,
                'total_override' => $totalOverride,
            ), 'intro-reschedule:' . $idempotencyKey, $now);
            if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('Intro reschedule transaction commit failed');
        } catch (\Throwable $exception) {
            $contention = BookingContention::capture($exception, BookingContentionException::TEACHER_BUSY);
            $wpdb->query('ROLLBACK');
            throw $contention ?? $exception;
        }
        do_action('dzn_intro_reschedule_committed', (int) $confirmation->id, (int) $locked->version + 1);
        // The provider obligation was committed with the canonical change. A failed
        // immediate attempt leaves that obligation for the projection worker.
        if ($confirmationState === 'confirmed') {
            $providerCode = null;
            try {
                $outcome = $this->projector()->retryReschedule((int) $confirmation->id, (int) $locked->version + 1);
                $providerSync = (string) ($outcome['state'] ?? 'updated');
            } catch (\Throwable $exception) {
                $providerCode = $this->safeProviderCode($exception);
                $providerSync = 'pending:' . $providerCode;
            }
            $postNow = gmdate('Y-m-d H:i:s');
            $this->recordProviderSyncOutcome($requestId, $actorType, $actorId, $reason, $idempotencyKey, (int) $confirmation->id, (int) $locked->version + 1, $startsAtUtc, $endsAtUtc, $timezone, $providerSync, $providerCode !== null, $postNow);
        }
        return array(
            'confirmation_id' => (int) $confirmation->id,
            'state' => $confirmationState,
            'local_label' => $local->format('D j M Y, H:i') . ' ' . $timezone,
            'provider_sync' => $providerSync,
        );
    }

    /** Append-only evidence of the provider outcome, written after the canonical commit. */
    private function recordProviderSyncOutcome(int $requestId, string $actorType, int $actorId, string $reason, string $idempotencyKey, int $confirmationId, int $confirmationVersion, string $startsAtUtc, string $endsAtUtc, string $timezone, string $providerSync, bool $retryable, string $now): void {
        try {
            $this->audit($requestId, 'booking_request.intro_reschedule_provider_sync', $actorType, $actorId, $reason, array(
                'confirmation_id' => $confirmationId,
                'confirmation_version' => $confirmationVersion,
                'starts_at_utc' => $startsAtUtc,
                'ends_at_utc' => $endsAtUtc,
                'timezone' => $timezone,
                'provider_sync' => $providerSync,
                'retryable' => $retryable,
            ), 'intro-reschedule-provider:' . $idempotencyKey, $now);
        } catch (\Throwable $error) {
            do_action('dzn_intro_reschedule_provider_audit_failed', $confirmationId, get_class($error));
        }
    }

    private function coveredByPublishedAvailability(int $teacherId, string $startsAtUtc, string $endsAtUtc, ?int $courseId = null): bool {
        try {
            $availability = new TeacherAvailabilityService();
            $segments = $availability->effective($teacherId, $startsAtUtc, $endsAtUtc, $courseId !== null && $courseId > 0 ? $availability->instrumentIdForCourse($courseId) : null);
        } catch (\Throwable) {
            return false;
        }
        $cursor = $startsAtUtc;
        foreach ($segments as $segment) {
            if (!in_array((string) ($segment['state'] ?? ''), array('preferred', 'requestable'), true)) return false;
            if ((string) ($segment['starts_at_utc'] ?? '') > $cursor) return false;
            if ((string) ($segment['ends_at_utc'] ?? '') > $cursor) $cursor = min($endsAtUtc, (string) $segment['ends_at_utc']);
            if ($cursor === $endsAtUtc) return true;
        }
        return false;
    }

    /**
     * Record the administrator's attested authority for a confirmed intro outside the
     * Teacher's published availability. The total-override path bypasses that preference,
     * so the post-intro preparation needs the same explicit override record the Teacher
     * reschedule path writes; otherwise the continuation would refuse the agreed slot.
     */
    public function recordAdministratorAgreementOverride(int $confirmationId, int $bookingRequestId, int $teacherId, int $actorId, string $startsAtUtc, string $endsAtUtc, string $timezone, string $date, string $time, ?string $courseId = null): void {
        if (!current_user_can('dzn_manage_booking_request_coordination')) throw new \RuntimeException('Unauthorized');
        if ($confirmationId < 1 || $bookingRequestId < 1 || $teacherId < 1 || $actorId < 1) throw new \InvalidArgumentException('Confirmed administrator agreement required');
        $now = gmdate('Y-m-d H:i:s');
        $covered = $this->coveredByPublishedAvailability($teacherId, $startsAtUtc, $endsAtUtc, $courseId !== null && $courseId !== '' ? (int) $courseId : null);
        if ($covered) return;
        $this->recordRecurringSlotOverride($confirmationId, $bookingRequestId, $teacherId, 'administrator', $actorId, $startsAtUtc, $endsAtUtc, $timezone, $date, $time, $now);
    }

    /**
     * Record the system's automatic acceptance of a confirmed intro whose weekly continuation slot
     * falls outside the Teacher's published availability. This is the teacher_unavailable
     * auto-create path: the preparation records the override, then proceeds to issue the payment
     * link and materialise classes, leaving the Teacher to coordinate any change with the Student.
     */
    public function recordSystemAvailabilityOverride(int $confirmationId, int $bookingRequestId, int $teacherId, int $actorId, string $startsAtUtc, string $endsAtUtc, string $timezone, string $date, string $time): void {
        if ($confirmationId < 1 || $bookingRequestId < 1 || $teacherId < 1) throw new \InvalidArgumentException('Confirmed introduction required');
        $now = gmdate('Y-m-d H:i:s');
        $this->recordRecurringSlotOverride($confirmationId, $bookingRequestId, $teacherId, 'system', $actorId, $startsAtUtc, $endsAtUtc, $timezone, $date, $time, $now);
    }

    private function recordRecurringSlotOverride(int $confirmationId, int $bookingRequestId, int $teacherId, string $actorType, int $actorId, string $startsAtUtc, string $endsAtUtc, string $timezone, string $date, string $time, string $now): void {
        global $wpdb;
        $basis = $actorType === 'administrator' ? IntroRecurringSlotOverridePolicy::ADMIN_BASIS : ($actorType === 'system' ? IntroRecurringSlotOverridePolicy::SYSTEM_BASIS : IntroRecurringSlotOverridePolicy::BASIS);
        $digest = hash_hmac('sha256', implode('|', array('recurring-slot-override', $actorType, $confirmationId, $teacherId, $startsAtUtc, $endsAtUtc, $timezone, $date, $time, $actorId)), wp_salt('dzn_intro_recurring_slot_override'));
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$this->p}booking_request_recurring_slot_overrides (uid,confirmation_id,booking_request_id,teacher_id,actor_type,actor_id,authority_basis,schedule_timezone,local_wall_date,local_wall_time,starts_at_utc,ends_at_utc,evidence_reference_digest,recorded_at,created_at) VALUES (%s,%d,%d,%d,%s,%d,%s,%s,%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE id=id",
            \Delnavazan\Platform\Core\Support\Identifier::uid(), $confirmationId, $bookingRequestId, $teacherId, $actorType, $actorId,
            $basis, $timezone, $date, $time, $startsAtUtc, $endsAtUtc, $digest, $now, $now
        ));
        if ($inserted === false) throw new \RuntimeException('intro_recurring_slot_override_persistence_failed');
    }

    /** @return array{0:int,1:string} */
    private function authorise(string $role, object $request, object $confirmation, ?int $verifiedStudentId = null): array {
        if ($role === 'admin') {
            if (!current_user_can('dzn_manage_booking_request_coordination')) throw new \RuntimeException('Unauthorized');
            $actorId = (int) get_current_user_id();
            if ($actorId < 1) throw new \RuntimeException('Unauthorized');
            return array($actorId, 'administrator');
        }
        if (!in_array($role, array('teacher', 'student'), true)) throw new \RuntimeException('Unauthorized');
        if ($role === 'student' && $verifiedStudentId !== null) {
            // A verified sender reply is bound to the Student the contact projection resolved; it
            // must still own this exact request and never borrow another Student's confirmation.
            if ($verifiedStudentId < 1 || $verifiedStudentId !== (int) $request->student_id) throw new \InvalidArgumentException('portal_object_not_owned');
            return array($verifiedStudentId, 'student_reply');
        }
        $principal = (new PortalPrincipalResolver())->resolve($role);
        $id = (int) ($principal['id'] ?? 0);
        if ($role === 'teacher') {
            if ($id < 1 || $id !== (int) $confirmation->teacher_id) throw new \InvalidArgumentException('portal_object_not_owned');
            return array($id, 'teacher');
        }
        if ($id < 1 || $id !== (int) $request->student_id) throw new \InvalidArgumentException('portal_object_not_owned');
        return array($id, 'student');
    }

    private function reason(string $reason): string {
        $reason = sanitize_key($reason);
        return in_array($reason, self::REASONS, true) ? $reason : 'operational_change';
    }

    private function queueNotification(int $deliveryId, int $confirmationId, string $kind, string $now, bool $replace): void {
        global $wpdb;
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id,state FROM {$this->p}booking_request_student_notifications WHERE delivery_id=%d AND notification_kind=%s",
            $deliveryId,
            $kind
        ));
        if ($existing) {
            if (!$replace && (string) $existing->state !== 'failed') return;
            $wpdb->query($wpdb->prepare(
                "UPDATE {$this->p}booking_request_student_notifications SET confirmation_id=%d,state='queued',attempt_count=0,next_attempt_at=%s,lease_token_digest=NULL,lease_expires_at=NULL,last_error_code=NULL,handed_off_at=NULL,updated_at=%s WHERE id=%d",
                $confirmationId,
                $now,
                $now,
                (int) $existing->id
            ));
            return;
        }
        $inserted = $wpdb->insert($this->p . 'booking_request_student_notifications', array(
            'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
            'delivery_id' => $deliveryId,
            'confirmation_id' => $confirmationId,
            'notification_kind' => $kind,
            'state' => 'queued',
            'attempt_count' => 0,
            'next_attempt_at' => $now,
            'lease_token_digest' => null,
            'lease_expires_at' => null,
            'last_error_code' => null,
            'handed_off_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        if ($inserted === false) throw new \RuntimeException('intro_notification_queue_failed: ' . $wpdb->last_error);
    }

    private function audit(int $requestId, string $eventType, string $actorType, int $actorId, string $reason, array $detail, string $key, string $now): void {
        global $wpdb;
        $digest = hash_hmac('sha256', $key, function_exists('wp_salt') ? wp_salt('dzn_platform_audit') : 'dzn-platform-audit');
        $inserted = $wpdb->insert($this->p . 'platform_audit_events', array(
            'aggregate_type' => 'booking_request',
            'aggregate_id' => $requestId,
            'event_type' => $eventType,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'reason_code' => $reason,
            'safe_detail' => function_exists('wp_json_encode') ? wp_json_encode($detail) : json_encode($detail),
            'idempotency_key' => $digest,
            'occurred_at' => $now,
        ));
        if ($inserted === false) throw new \RuntimeException('intro_audit_write_failed');
    }

    private function projector(): BookingCalendarProjectionService {
        return $this->projector ??= new BookingCalendarProjectionService();
    }

    private function safeProviderCode(\Throwable $exception): string {
        $message = trim($exception->getMessage());
        return preg_match('/^[a-z0-9_:\-]{1,80}$/D', $message) === 1 ? $message : 'provider_sync_failed';
    }

    /**
     * The Gregorian local wall date (`Y-m-d`) for the requested slot.
     *
     * A Persian selection is converted with the pure Jalali arithmetic; the
     * caller then interprets the wall date in the chosen IANA timezone and
     * converts it to UTC exactly as the Gregorian path does. Invalid Jalali
     * dates fail closed with the same user-facing message as an invalid
     * Gregorian date.
     */
    private function gregorianWallDate(string $calendar, array $slot): string {
        if ('persian' !== $calendar) return trim((string) ($slot['local_date'] ?? ''));
        $year = (int) ($slot['jalali_year'] ?? 0);
        $month = (int) ($slot['jalali_month'] ?? 0);
        $day = (int) ($slot['jalali_day'] ?? 0);
        if ($year < 1300 || $year > 1600 || $month < 1 || $month > 12 || $day < 1 || $day > 31) {
            throw new \InvalidArgumentException('Choose a valid local date and start time');
        }
        try {
            [$gy, $gm, $gd] = PersianCalendar::toGregorian($year, $month, $day);
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Choose a valid local date and start time');
        }
        return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
    }
}
