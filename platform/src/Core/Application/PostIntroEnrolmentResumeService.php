<?php
/**
 * Post-intro enrolment resume engine.
 *
 * One Academy action ("Resume enrolment") recovers a post-intro enrolment from its actual
 * stopping point. The engine inspects the delivered intro, its slot and reservation, the
 * arrangement and enrolment, the offer and checkout, the notification, the verified payment
 * and the activation, then dispatches exactly one recovery action to the owning authority:
 *
 *   - prepare_continuation  — the invitation was never prepared (prepare/repair);
 *   - retry_preparation     — a preparation exception is retried once the obstacle is gone;
 *   - repair_invitation     — a prepared case is missing its invitation queue record;
 *   - resend_invitation     — an existing invitation delivery needs a retry;
 *   - resolve_slot          — a conflicted continuation slot is re-checked and resolved;
 *   - reopen_payment_window — an unpaid window whose reservation or checkout has lapsed;
 *   - close_stale_checkout  — a healthy window with stale hosted checkout sessions;
 *   - resume_activation     — payment is verified; activation resumes;
 *   - completed             — the fulfilment is already complete.
 *
 * Every attempt is appended to the recovery history (actor, time, step, stable reason code,
 * safe explanation, affected record references, the action taken and a correlation id).
 */
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;

final class PostIntroEnrolmentResumeService
{
    public const STEP_INSPECT = 'inspect';
    public const STEP_PREPARATION = 'preparation';
    public const STEP_INVITATION = 'invitation';
    public const STEP_RESERVATION = 'reservation';
    public const STEP_CHECKOUT = 'checkout';
    public const STEP_ACTIVATION = 'activation';

    public function __construct(
        private ?PostIntroRepository $repository = null,
        private ?PostIntroPreparationService $preparations = null,
        private ?AcademyIntroCommandService $academy = null,
        private ?PostIntroRecoveryService $recovery = null,
        private ?CanonicalContinuationService $continuations = null,
        private ?PostIntroNotificationAdministrationService $notifications = null,
    ) {
        $this->repository ??= new PostIntroRepository();
        $this->preparations ??= new PostIntroPreparationService();
        $this->academy ??= new AcademyIntroCommandService();
        $this->recovery ??= new PostIntroRecoveryService();
        $this->continuations ??= new CanonicalContinuationService();
        $this->notifications ??= new PostIntroNotificationAdministrationService();
    }

    /**
     * @return array{action_taken:string,student_next_step:string,message:string,correlation_id:string,state:string}
     */
    public function resume(int $requestId, int $actorUserId, string $note): array
    {
        if (!current_user_can('dzn_manage_post_intro_automation') || !current_user_can('dzn_manage_booking_request_coordination')) {
            throw new \RuntimeException('Unauthorized');
        }
        if ($requestId < 1 || $actorUserId < 1) {
            throw new \InvalidArgumentException('post_intro_invitation_not_found');
        }
        $correlationId = \Delnavazan\Platform\Core\Support\Identifier::uid();
        $lockName = 'dzn_post_intro_resume_' . $requestId;
        $acquired = $this->dbLock($lockName, 0);
        if ($acquired === null) {
            $this->attempt($requestId, null, null, $actorUserId, self::STEP_INSPECT, 'post_intro_resume_lock_unavailable', 'The resume lock could not be acquired; another attempt may be in progress.', null, null, 'failed', $correlationId);
            throw new \RuntimeException('post_intro_resume_lock_unavailable');
        }
        if ($acquired === false) {
            $this->attempt($requestId, null, null, $actorUserId, self::STEP_INSPECT, 'post_intro_resume_in_progress', 'Another administrator resume is already running for this introduction.', null, null, 'concurrent', $correlationId);
            return array(
                'action_taken' => 'concurrent_resume',
                'student_next_step' => 'Wait a moment and resume again.',
                'message' => 'Another administrator resume is already in progress for this introduction.',
                'correlation_id' => $correlationId,
                'state' => 'preparing',
            );
        }
        try {
            return $this->resumeUnderLock($requestId, $actorUserId, $note, $correlationId);
        } finally {
            $this->dbUnlock($lockName);
        }
    }

    private function resumeUnderLock(int $requestId, int $actorUserId, string $note, string $correlationId): array
    {
        $outcome = $this->repository->outcomeByBooking($requestId);
        if (!$outcome) {
            $this->attempt($requestId, null, null, $actorUserId, self::STEP_INSPECT, 'post_intro_invitation_not_found', 'No recorded introductory outcome exists for this request; resume cannot start.', null, null, 'refused', $correlationId);
            throw new \InvalidArgumentException('post_intro_invitation_not_found');
        }
        if ((string) $outcome->outcome !== PostIntroPreparationService::OUTCOME_DELIVERED) {
            $this->attempt($requestId, null, null, $actorUserId, self::STEP_INSPECT, 'continuation_reopen_not_eligible', 'The introductory outcome was not delivered; there is nothing to resume.', null, null, 'refused', $correlationId);
            throw new \InvalidArgumentException('continuation_reopen_not_eligible');
        }
        $preparation = $this->repository->preparationByBooking($requestId);
        $preparationId = $preparation ? (int) $preparation->id : 0;

        // 1. The preparation itself: missing → prepare; exception → handle the specific obstacle.
        if (!$preparation) {
            $this->dispatch($requestId, null, null, $actorUserId, self::STEP_PREPARATION, 'post_intro_preparation_missing', 'The continuation preparation was never created; preparing it now.', 'preparation:' . (int) $outcome->id, 'prepare_continuation', 'dispatched', $correlationId, function () use ($outcome): array {
                $result = $this->preparations->prepare((int) $outcome->id);
                return array($result, (string) ($result['state'] ?? 'preparing'));
            });
            $preparation = $this->repository->preparationByBooking($requestId);
            $preparationId = $preparation ? (int) $preparation->id : 0;
        }
        if (!$preparation) {
            $this->attempt($requestId, null, null, $actorUserId, self::STEP_PREPARATION, 'post_intro_preparation_missing', 'The preparation still does not exist after the prepare dispatch.', null, 'prepare_continuation', 'failed', $correlationId);
            throw new \InvalidArgumentException('post_intro_preparation_missing');
        }
        $state = (string) $preparation->state;
        if ($state === 'activated') {
            return $this->completed($requestId, $preparation, $actorUserId, $correlationId);
        }
        if ($state === 'exception') {
            return $this->handleException($requestId, $preparation, $actorUserId, $note, $correlationId);
        }
        if ($state === 'payment_received') {
            $paidCaseId = (int) ($preparation->continuation_case_id ?? 0);
            if ($paidCaseId > 0) {
                $reopened = $this->reopenLapsedSettlementHold($requestId, $preparation, $paidCaseId, $actorUserId, $correlationId);
                if ($reopened !== null) {
                    return $reopened;
                }
            }
            return $this->resumeActivation($requestId, $preparation, $actorUserId, $correlationId);
        }

        // 2. The invitation queue record: a prepared case must own its invitation row.
        $confirmation = $this->repository->confirmationByBooking($requestId);
        if (!$confirmation) {
            $this->attempt($requestId, $preparationId, null, $actorUserId, self::STEP_INVITATION, 'confirmed_intro_booking_required', 'The confirmed introductory booking row is missing.', null, null, 'refused', $correlationId);
            throw new \InvalidArgumentException('confirmed_intro_booking_required');
        }
        $invitation = $this->invitationRow((int) $confirmation->delivery_id);
        if (!$invitation) {
            return $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_INVITATION, 'post_intro_invitation_queue_missing', 'The prepared case has no invitation queue record; restoring it.', 'delivery:' . (int) $confirmation->delivery_id, 'repair_invitation', 'dispatched', $correlationId, function () use ($confirmation): array {
                $this->repository->insertNotificationIfMissing((int) $confirmation->delivery_id, (int) $confirmation->id, 'post_intro_invitation', gmdate('Y-m-d H:i:s'));
                return array(array('queued' => true), 'queued');
            });
        }
        $invitationState = $invitation ? (string) $invitation->state : 'missing';
        if (in_array($invitationState, array('failed', 'retryable'), true)) {
            $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_INVITATION, 'post_intro_invitation_redelivery_required', 'The payment invitation delivery failed and needs a retry; resending the existing invitation.', 'notification:' . (int) $invitation->id, 'resend_invitation', 'dispatched', $correlationId, function () use ($requestId): array {
                $result = $this->notifications->resendPaymentLink($requestId, 'academy-resume-resend:' . $requestId . ':' . (int) get_current_user_id() . ':' . \Delnavazan\Platform\Core\Support\Identifier::uid());
                return array($result, 'queued');
            });
        }

        // 3. The reservation and window: released is terminal; conflicted resolves; lapsed reopens.
        //    A verified settlement always wins: it skips every window repair and resumes activation.
        $caseId = (int) ($preparation->continuation_case_id ?? 0);
        if ($caseId > 0 && $this->settlementsForCase($caseId) > 0 && $state !== 'activated') {
            if ($state !== 'payment_received') {
                $this->repository->updatePreparation((int) $preparation->id, array(
                    'state' => 'payment_received',
                    'exception_code' => null,
                    'exception_detail' => null,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ));
            }
            $reopened = $this->reopenLapsedSettlementHold($requestId, $preparation, $caseId, $actorUserId, $correlationId);
            if ($reopened !== null) {
                return $reopened;
            }
            return $this->resumeActivation($requestId, $this->repository->preparation((int) $preparation->id) ?? $preparation, $actorUserId, $correlationId);
        }
        if ($caseId > 0) {
            $reservation = $this->reservationForCase($caseId);
            $studentActed = (int) ($preparation->offer_id ?? 0) > 0
                || in_array($state, array('checkout_pending', 'payment_received'), true)
                || !empty($preparation->student_action_at);
            if (!$reservation && $studentActed) {
                $this->attempt($requestId, $preparationId, null, $actorUserId, self::STEP_RESERVATION, 'continuation_reservation_required', 'The continuation case owns no reservation row; the preparation must be retried to rebuild it.', 'case:' . $caseId, 'retry_preparation', 'dispatched', $correlationId);
                $this->preparations->retry($preparationId);
                $rebuilt = $this->reservationForCase($caseId);
                if (!$rebuilt) {
                    $this->attempt($requestId, $preparationId, null, $actorUserId, self::STEP_RESERVATION, 'continuation_reservation_required', 'The reservation still could not be rebuilt after retrying the preparation.', 'case:' . $caseId, 'retry_preparation', 'failed', $correlationId);
                    throw new \InvalidArgumentException('continuation_reservation_required');
                }
                $preparation = $this->repository->preparation((int) $preparation->id);
                return $this->resumeUnderLock($requestId, $actorUserId, $note, $correlationId);
            }
            if ($reservation && (string) $reservation->state === 'released') {
                $this->attempt($requestId, $preparationId, null, $actorUserId, self::STEP_RESERVATION, 'continuation_closed', 'The continuation hold was released and the case is closed; resume cannot reopen it.', 'case:' . $caseId . ',reservation:' . (int) $reservation->id, null, 'refused', $correlationId);
                throw new \InvalidArgumentException('continuation_closed');
            }
            if ($reservation && (string) $reservation->state === 'conflicted') {
                return $this->resolveSlot($requestId, $preparation, $caseId, $reservation, $actorUserId, $note, $correlationId);
            }
            if ($reservation) {
                $now = gmdate('Y-m-d H:i:s');
                $lapsed = \Delnavazan\Platform\Core\Application\EmergencySuspensionService::deadlinePassed((string) $reservation->expires_at, $now);
                if ($lapsed) {
                    return $this->reopenWindow($requestId, $preparation, $caseId, $actorUserId, $note, $correlationId);
                }
            }
        }

        // 4. Checkout hygiene: a healthy window with stale hosted checkout sessions is cleaned so
        //    the prior checkout can never collect payment after the window state changed.
        $offerId = (int) ($preparation->offer_id ?? 0);
        if ($state === 'checkout_pending' && $offerId > 0) {
            $openSessions = $this->openCheckoutSessions($offerId);
            if ($openSessions > 0) {
                $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_CHECKOUT, 'checkout_sessions_stale', 'Open hosted checkout sessions are closed before the student retries payment.', 'offer:' . $offerId . ',checkout_sessions:' . $openSessions, 'close_stale_checkout', 'dispatched', $correlationId, function () use ($offerId): array {
                    $commercial = new CommercialOfferService();
                    $commercial->closeActiveCheckoutSessions($offerId, gmdate('Y-m-d H:i:s'));
                    return array(array('closed' => true), 'checkout_pending');
                });
                return array(
                    'action_taken' => 'close_stale_checkout',
                    'student_next_step' => 'Open the portal again and complete the payment; the plan chooser and a fresh checkout are available.',
                    'message' => 'The stale hosted checkout was closed. The Student can complete payment through their own portal.',
                    'correlation_id' => $correlationId,
                    'state' => 'checkout_pending',
                );
            }
        }

        if ($state === 'expired') {
            $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_PREPARATION, 'post_intro_invitation_expired', 'The preparation was marked expired; resetting it so the plan chooser is available again.', null, 'reopen_payment_window', 'dispatched', $correlationId, function () use ($preparation): array {
                $this->repository->updatePreparation((int) $preparation->id, array(
                    'state' => 'prepared',
                    'exception_code' => null,
                    'exception_detail' => null,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ));
                return array(array('state' => 'prepared'), 'prepared');
            });
        }

        // Nothing further to do: the case is healthy and the ball is with the student or the worker.
        // Before declaring an unpaid case ready, verify the plan chooser can actually be built.
        if ($offerId < 1 && in_array($state, array('prepared', 'checkout_pending'), true)) {
            if ((int) ($preparation->standard_course_id ?? 0) < 1 || (int) ($preparation->product_id ?? 0) < 1) {
                $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_PREPARATION, 'post_intro_invitation_not_ready', 'The plan chooser cannot be built because the commercial context is incomplete; retrying the preparation.', 'preparation:' . $preparationId, 'retry_preparation', 'dispatched', $correlationId, function () use ($preparationId): array {
                    $result = $this->preparations->retry($preparationId);
                    return array($result, (string) ($result['state'] ?? 'preparing'));
                });
                $fresh = $this->repository->preparation($preparationId);
                if (!$fresh || (string) $fresh->state === 'exception') {
                    throw new \InvalidArgumentException('post_intro_invitation_not_ready');
                }
                return $this->resumeUnderLock($requestId, $actorUserId, $note, $correlationId);
            }
        }
        $next = $offerId > 0
            ? 'Complete the payment through the portal checkout.'
            : 'Choose the full or two-instalment plan in the portal to receive the payment link.';
        $this->attempt($requestId, $preparationId, (int) ($preparation->enrolment_id ?? 0), $actorUserId, self::STEP_INSPECT, null, 'The enrolment case is healthy; no recovery action was needed.', null, null, 'healthy', $correlationId);
        return array(
            'action_taken' => 'none',
            'student_next_step' => $next,
            'message' => 'The enrolment is healthy and needs no repair. ' . $next,
            'correlation_id' => $correlationId,
            'state' => $state,
        );
    }

    private function handleException(int $requestId, object $preparation, int $actorUserId, string $note, string $correlationId): array
    {
        $preparationId = (int) $preparation->id;
        $code = (string) ($preparation->exception_code ?? 'post_intro_preparation_failed');
        $caseId = (int) ($preparation->continuation_case_id ?? 0);
        if ($code === 'historical_occurrence_evidence_missing') {
            $this->attempt($requestId, $preparationId, null, $actorUserId, self::STEP_PREPARATION, $code, (string) ($preparation->exception_detail ?? 'The original occurrence cannot be reconstructed.'), 'preparation:' . $preparationId, 'attest_intro_occurrence', 'blocked', $correlationId);
            throw new \InvalidArgumentException('historical_occurrence_evidence_missing');
        }
        if ($code === 'teacher_slot_conflict' && $caseId > 0) {
            return $this->resolveSlotFromException($requestId, $preparation, $caseId, $actorUserId, $note, $correlationId);
        }
        if ($code === 'teacher_unavailable') {
            $this->attempt($requestId, $preparationId, null, $actorUserId, self::STEP_PREPARATION, $code, (string) ($preparation->exception_detail ?? 'The slot is outside published availability.'), 'preparation:' . $preparationId, 'record_continuation_override', 'blocked', $correlationId);
            throw new \InvalidArgumentException('teacher_unavailable');
        }
        $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_PREPARATION, $code, (string) ($preparation->exception_detail ?? 'The preparation failed and is retried.'), 'preparation:' . $preparationId, 'retry_preparation', 'dispatched', $correlationId, function () use ($preparationId): array {
            $result = $this->preparations->retry($preparationId);
            return array($result, (string) ($result['state'] ?? 'preparing'));
        });
        $fresh = $this->repository->preparation((int) $preparation->id);
        if ($fresh && (string) $fresh->state === 'exception') {
            $freshCode = (string) ($fresh->exception_code ?? 'post_intro_preparation_failed');
            $this->attempt($requestId, $preparationId, null, $actorUserId, self::STEP_PREPARATION, $freshCode, (string) ($fresh->exception_detail ?? 'The preparation is still failing.'), 'preparation:' . $preparationId, 'retry_preparation', 'failed', $correlationId);
            throw new \InvalidArgumentException($freshCode);
        }
        return $this->resumeUnderLock($requestId, $actorUserId, $note, $correlationId);
    }

    private function resolveSlot(int $requestId, object $preparation, int $caseId, object $reservation, int $actorUserId, string $note, string $correlationId): array
    {
        $preparationId = (int) $preparation->id;
        return $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_RESERVATION, 'post_intro_slot_unresolved', 'The continuation slot is conflicted; re-checking the Teacher capacity now.', 'case:' . $caseId . ',reservation:' . (int) $reservation->id, 'resolve_slot', 'dispatched', $correlationId, function () use ($caseId, $actorUserId, $requestId, $preparationId, $note, $correlationId): array {
            try {
                $resolved = $this->continuations->resolveConflictedReservation($caseId, gmdate('Y-m-d H:i:s'), $actorUserId);
                $state = $resolved['resolved'] ? 'active' : (string) $resolved['state'];
            } catch (\Delnavazan\Platform\Core\Application\ContinuationCapacityConflictException $exception) {
                $this->attempt($requestId, $preparationId, null, $actorUserId, self::STEP_RESERVATION, 'teacher_slot_conflict', $exception->detail(), 'case:' . $caseId, 'move_first_class', 'blocked', $correlationId);
                throw new \InvalidArgumentException('teacher_slot_conflict');
            }
            return array($resolved, $state);
        });
    }

    private function resolveSlotFromException(int $requestId, object $preparation, int $caseId, int $actorUserId, string $note, string $correlationId): array
    {
        $reservation = $this->reservationForCase($caseId);
        if ($reservation && (string) $reservation->state === 'conflicted') {
            return $this->resolveSlot($requestId, $preparation, $caseId, $reservation, $actorUserId, $note, $correlationId);
        }
        $this->attempt($requestId, (int) $preparation->id, null, $actorUserId, self::STEP_PREPARATION, 'teacher_slot_conflict', (string) ($preparation->exception_detail ?? 'The slot is occupied.'), 'preparation:' . (int) $preparation->id, 'move_first_class', 'blocked', $correlationId);
        throw new \InvalidArgumentException('teacher_slot_conflict');
    }

    private function reopenWindow(int $requestId, object $preparation, int $caseId, int $actorUserId, string $note, string $correlationId): array
    {
        $preparationId = (int) $preparation->id;
        $offerId = (int) ($preparation->offer_id ?? 0);
        if ($offerId > 0) {
            return $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_RESERVATION, 'continuation_reservation_expired', 'The payment window has lapsed; reopening it and retiring the stale plan.', 'case:' . $caseId . ',offer:' . $offerId, 'reopen_payment_window', 'dispatched', $correlationId, function () use ($requestId, $note, $actorUserId): array {
                $result = $this->academy->reopenContinuation($requestId, $note, 7);
                return array($result, 'prepared');
            });
        }
        return $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_RESERVATION, 'continuation_reservation_expired', 'The reservation has lapsed before any plan was chosen; reopening the hold so the plan chooser returns.', 'case:' . $caseId, 'reopen_payment_window', 'dispatched', $correlationId, function () use ($caseId, $actorUserId, $preparationId, $requestId, $note, $correlationId): array {
            try {
                $result = $this->continuations->reopenReservation($caseId, 7, $actorUserId);
            } catch (\Delnavazan\Platform\Core\Application\ContinuationCapacityConflictException $exception) {
                $this->attempt($requestId, $preparationId, null, $actorUserId, self::STEP_RESERVATION, 'teacher_slot_conflict', $exception->detail(), 'case:' . $caseId, 'move_first_class', 'blocked', $correlationId);
                throw new \InvalidArgumentException('teacher_slot_conflict');
            }
            $this->repository->updatePreparation($preparationId, array(
                'state' => 'prepared',
                'offer_id' => 0,
                'offer_uid' => '',
                'exception_code' => null,
                'exception_detail' => null,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ));
            return array($result, 'prepared');
        });
    }

    private function resumeActivation(int $requestId, object $preparation, int $actorUserId, string $correlationId): array
    {
        $preparationId = (int) $preparation->id;
        $enrolmentId = (int) ($preparation->enrolment_id ?? 0);
        if ($enrolmentId > 0) {
            return $this->dispatch($requestId, $preparationId, $enrolmentId, $actorUserId, self::STEP_ACTIVATION, 'post_intro_activation_required', 'Payment is verified but activation did not complete; resuming it.', 'enrolment:' . $enrolmentId . ',preparation:' . $preparationId, 'resume_activation', 'dispatched', $correlationId, function () use ($enrolmentId): array {
                $result = $this->recovery->recover($enrolmentId);
                return array($result, (string) ($result['state'] ?? 'provisioning'));
            });
        }
        return $this->dispatch($requestId, $preparationId, null, $actorUserId, self::STEP_ACTIVATION, 'post_intro_activation_required', 'Payment is verified but activation did not complete; queueing it.', 'preparation:' . $preparationId, 'resume_activation', 'dispatched', $correlationId, function () use ($preparationId): array {
            $result = $this->recovery->queueActivation($preparationId);
            return array($result, (string) ($result['state'] ?? 'provisioning'));
        });
    }

    private function completed(int $requestId, object $preparation, int $actorUserId, string $correlationId): array
    {
        $this->attempt($requestId, (int) $preparation->id, (int) ($preparation->enrolment_id ?? 0), $actorUserId, self::STEP_ACTIVATION, null, 'The enrolment is already activated.', null, null, 'completed', $correlationId);
        return array(
            'action_taken' => 'none',
            'student_next_step' => 'The classes are scheduled; nothing else is required.',
            'message' => 'The enrolment is already activated; no recovery was needed.',
            'correlation_id' => $correlationId,
            'state' => 'activated',
        );
    }

    private function dispatch(int $requestId, ?int $preparationId, ?int $enrolmentId, int $actorUserId, string $step, string $reasonCode, string $explanation, ?string $affected, string $action, string $result, string $correlationId, callable $fn): array
    {
        try {
            $dispatched = $fn();
            $this->attempt($requestId, $preparationId, $enrolmentId, $actorUserId, $step, $reasonCode, $explanation, $affected, $action, $result, $correlationId);
        } catch (\Throwable $exception) {
            $this->attempt($requestId, $preparationId, $enrolmentId, $actorUserId, $step, $this->controlledCode($exception), $this->safeDetail($exception), $affected, $action, 'failed', $correlationId);
            throw $exception;
        }
        $state = isset($dispatched[1]) ? (string) $dispatched[1] : 'preparing';
        return array(
            'action_taken' => $action,
            'student_next_step' => $this->studentNextStep($action),
            'message' => $this->actionMessage($action),
            'correlation_id' => $correlationId,
            'state' => $state,
        );
    }

    private function studentNextStep(string $action): string
    {
        switch ($action) {
            case 'prepare_continuation':
            case 'retry_preparation':
            case 'repair_invitation':
            case 'resend_invitation':
            case 'reopen_payment_window':
                return 'Open the portal and choose the full or two-instalment plan, then complete the payment.';
            case 'resolve_slot':
                return 'The slot was freed; the preparation continues automatically.';
            case 'close_stale_checkout':
                return 'Open the portal again and complete the payment in a fresh checkout.';
            case 'resume_activation':
                return 'The classes are being scheduled; the Student sees them as soon as activation completes.';
            default:
                return 'The student can continue from their portal.';
        }
    }

    private function actionMessage(string $action): string
    {
        switch ($action) {
            case 'prepare_continuation':
                return 'The continuation was prepared; the Student can now choose the plan.';
            case 'retry_preparation':
                return 'The preparation was retried.';
            case 'repair_invitation':
                return 'The missing invitation was queued; the Student will receive the payment link.';
            case 'resend_invitation':
                return 'The existing payment invitation was queued for redelivery.';
            case 'resolve_slot':
                return 'The conflicted slot was re-checked and the hold released; the preparation continues.';
            case 'reopen_payment_window':
                return 'The payment window was reopened; the Student chooses the plan and pays in their own account.';
            case 'close_stale_checkout':
                return 'The stale hosted checkout was closed; the Student can complete payment in a fresh checkout.';
            case 'resume_activation':
                return 'Activation resumed; the classes are being scheduled.';
            default:
                return 'The enrolment recovery completed.';
        }
    }

    private function attempt(int $requestId, ?int $preparationId, ?int $enrolmentId, int $actorUserId, string $step, ?string $reasonCode, ?string $explanation, ?string $affected, ?string $action, string $result, string $correlationId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->repository->insertRecoveryAttempt(array(
            'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
            'preparation_id' => $preparationId !== null && $preparationId > 0 ? $preparationId : null,
            'booking_request_id' => $requestId,
            'enrolment_id' => $enrolmentId !== null && $enrolmentId > 0 ? $enrolmentId : null,
            'actor_type' => 'administrator',
            'actor_id' => $actorUserId,
            'attempted_at' => $now,
            'step' => $step,
            'reason_code' => $reasonCode,
            'explanation' => $explanation !== null && $explanation !== '' ? mb_substr($explanation, 0, 500) : null,
            'affected_references' => $affected !== null && $affected !== '' ? mb_substr($affected, 0, 1000) : null,
            'recovery_action' => $action,
            'result' => $result,
            'correlation_id' => $correlationId,
            'created_at' => $now,
        ));
    }

    private function invitationRow(int $deliveryId): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id,state,attempt_count,next_attempt_at,last_error_code FROM {$wpdb->prefix}dzn_booking_request_student_notifications WHERE delivery_id=%d AND notification_kind='post_intro_invitation' ORDER BY id DESC LIMIT 1",
            $deliveryId
        ));
        return $row instanceof \stdClass ? $row : null;
    }

    private function reservationForCase(int $caseId): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id,continuation_case_id,state,expires_at,conflict_detail FROM {$wpdb->prefix}dzn_canonical_continuation_reservations WHERE continuation_case_id=%d ORDER BY id DESC LIMIT 1",
            $caseId
        ));
        return $row instanceof \stdClass ? $row : null;
    }

    private function openCheckoutSessions(int $offerId): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}dzn_checkout_sessions WHERE offer_id=%d AND state IN ('creating','open')",
            $offerId
        ));
    }

    private function settlementsForCase(int $caseId): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}dzn_commercial_obligation_settlements s INNER JOIN {$wpdb->prefix}dzn_commercial_offer_obligations o ON o.id=s.obligation_id INNER JOIN {$wpdb->prefix}dzn_commercial_offers f ON f.id=o.offer_id WHERE f.continuation_case_id=%d",
            $caseId
        ));
    }

    /**
     * A verified payment whose continuation reservation has lapsed cannot hand its protected
     * capacity over to the enrolment claim (the capacity authority requires an active predecessor
     * hold). Reopen the reservation first so the verified payment funds the enrolment instead of
     * dying at activation. Returns null when no reopen is needed.
     */
    private function reopenLapsedSettlementHold(int $requestId, object $preparation, int $caseId, int $actorUserId, string $correlationId): ?array
    {
        $reservation = $this->reservationForCase($caseId);
        if ($reservation === null
            || (string) $reservation->state === 'released'
            || ((string) $reservation->state === 'active' && !\Delnavazan\Platform\Core\Application\EmergencySuspensionService::deadlinePassed((string) $reservation->expires_at, gmdate('Y-m-d H:i:s')))) {
            return null;
        }
        return $this->dispatch($requestId, (int) $preparation->id, (int) ($preparation->enrolment_id ?? 0), $actorUserId, self::STEP_RESERVATION, 'continuation_reservation_expired', 'The payment is verified but its continuation reservation has lapsed; reopening the reservation so the verified payment can fund the enrolment.', sprintf('continuation case #%d reservation #%d', (int) $caseId, (int) $reservation->id), 'reopen_payment_window', 'dispatched', $correlationId, function () use ($caseId, $actorUserId): array {
            $result = $this->continuations->reopenReservation($caseId, 7, $actorUserId);
            return array($result, 'active');
        });
    }

    /** @return true|false|null true = acquired, false = concurrent owner, null = lock failure */
    private function dbLock(string $name, int $timeout)
    {
        global $wpdb;
        $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $name, $timeout));
        if ($result === null || $result === false) {
            return null;
        }
        return $result === '1';
    }

    private function dbUnlock(string $name): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    private function controlledCode(\Throwable $exception): string
    {
        $code = trim($exception->getMessage());
        return preg_match('/^[a-z0-9_]{3,64}$/D', $code) === 1 ? $code : 'post_intro_resume_failed';
    }

    private function safeDetail(\Throwable $exception): string
    {
        if ($exception instanceof \Delnavazan\Platform\Core\Application\ContinuationCapacityConflictException) {
            return $exception->detail();
        }
        $message = trim($exception->getMessage());
        if ($message === '') {
            $message = get_class($exception);
        }
        return mb_substr($message, 0, 480);
    }
}
