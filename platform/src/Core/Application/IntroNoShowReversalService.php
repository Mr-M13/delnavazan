<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\ConfirmedIntroBookingCancellationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;

/**
 * Reverse a Student no-show that was recorded by mistake.
 *
 * A no-show is a closure: it cancels the confirmation, cancels the Teacher delivery, closes
 * the booking request and retires the coordination case. The closure row is immutable
 * evidence and keeps the states it replaced, so this service restores exactly those states
 * instead of inventing new ones.
 *
 * The reversal is deliberately narrow. It applies only to a no-show that itself closed a
 * confirmed booking, only while the preparation is still the non-delivered exception, and
 * only while no commercial artefact exists. A no-show that was reclassified from another
 * cancellation is not reversed here: that closure had a different cause and a different fix.
 *
 * Nothing is deleted. The confirmation is restored, the request returns to the state the
 * confirmed booking held, the coordination case is reopened, the outcome becomes `delivered`
 * again, and one audit event records the reversal. The preparation is then resumed: the
 * continuation authority decides whether the payment invitation may still be issued or
 * whether the six-day continuation window has closed.
 */
final class IntroNoShowReversalService {
    public const EVENT_TYPE = 'booking_request.intro_no_show_reversed';
    public const REASON_CODE = 'no_show_reversal';
    private const DOWNSTREAM = array('enrolment_id', 'arrangement_id', 'continuation_case_id', 'proposal_family_id', 'proposal_option_id', 'proposal_version_id', 'offer_id', 'reservation_id', 'slot_authority_id', 'pattern_id', 'provisional_event_id', 'candidate_id', 'assent_id');

    private ?PostIntroPreparationService $outcomes;
    private ConfirmedIntroBookingCancellationRepository $cancellations;
    private PostIntroRepository $repository;

    public function __construct(?PostIntroPreparationService $outcomes = null, ?ConfirmedIntroBookingCancellationRepository $cancellations = null, ?PostIntroRepository $repository = null) {
        $this->outcomes = $outcomes;
        $this->cancellations = $cancellations ?? new ConfirmedIntroBookingCancellationRepository();
        $this->repository = $repository ?? new PostIntroRepository();
    }

    /**
     * Pure decision for the reversal. No database and no WordPress: one refusal code per reason.
     *
     * @param array{request?:?object,confirmation?:?object,cancellation?:?object,outcome?:?object,preparation?:?object,lesson_exists?:bool,invitation_exists?:bool} $state
     */
    public static function decision(array $state): string {
        $request = $state['request'] ?? null;
        if (!is_object($request)) return 'intro_no_show_reversal_request_missing';
        if (($request->privacy_erased_at ?? null) !== null) return 'intro_no_show_reversal_request_unavailable';
        if ((string) $request->lifecycle_status !== 'closed' || (string) $request->resolution_state !== 'student_no_show') return 'intro_no_show_reversal_not_applicable';

        $confirmation = $state['confirmation'] ?? null;
        if (!is_object($confirmation)) return 'intro_no_show_reversal_booking_missing';
        if ((string) $confirmation->state !== 'cancelled') return 'intro_no_show_reversal_not_applicable';
        if (($confirmation->privacy_erased_at ?? null) !== null) return 'intro_no_show_reversal_request_unavailable';

        $cancellation = $state['cancellation'] ?? null;
        if (!is_object($cancellation)) return 'intro_no_show_reversal_evidence_missing';
        if ((string) $cancellation->reason_code !== 'student_no_show') return 'intro_no_show_reversal_not_a_no_show';
        // Only a no-show that closed a confirmed booking can be restored. A closure reclassified
        // from another cancellation keeps its own reason and its own corrective path.
        if ((string) $cancellation->previous_confirmation_state !== 'confirmed') return 'intro_no_show_reversal_not_a_confirmed_closure';
        // The restored request must be one the continuation authority accepts: a confirmed
        // booking is a closed request resolved as teacher_confirmed. Anything else is not a
        // state this service is allowed to invent.
        if ((string) $cancellation->previous_request_lifecycle !== 'closed' || (string) $cancellation->previous_request_resolution !== 'teacher_confirmed') return 'intro_no_show_reversal_previous_state_invalid';

        $outcome = $state['outcome'] ?? null;
        if (!is_object($outcome)) return 'intro_no_show_reversal_outcome_missing';
        if ((int) $outcome->confirmation_id !== (int) $confirmation->id) return 'intro_no_show_reversal_outcome_mismatch';
        if ((string) $outcome->outcome !== 'student_no_show') return 'intro_no_show_reversal_not_a_no_show';

        $preparation = $state['preparation'] ?? null;
        if (!is_object($preparation)) return 'intro_no_show_reversal_preparation_missing';
        if ((string) $preparation->state !== 'exception' || (string) $preparation->exception_code !== 'intro_student_no_show') return 'intro_no_show_reversal_outside_scope';
        foreach (self::DOWNSTREAM as $column) {
            if ((int) ($preparation->$column ?? 0) > 0) return 'intro_no_show_reversal_outside_scope';
        }
        // A commercial relation or an issued invitation means the mistaken closure already
        // produced consequences that need a human decision, not an automatic restore.
        if (!empty($state['lesson_exists']) || !empty($state['invitation_exists'])) return 'intro_no_show_reversal_outside_scope';
        return '';
    }

    /**
     * Read-only applicability, for the operator surface.
     *
     * @return array{applicable:bool,code:string,confirmation_id:int,cancellation_id:int,outcome_id:int,preparation_id:int,intro_ends_at:string}
     */
    public function assess(int $requestId): array {
        if (!current_user_can('dzn_manage_booking_request_coordination') || !current_user_can('dzn_manage_post_intro_automation')) return $this->assessment(false, 'Unauthorized', null, null, null, null);
        if ($requestId < 1) return $this->assessment(false, 'intro_no_show_reversal_request_missing', null, null, null, null);
        $request = $this->cancellations->requestForRead($requestId);
        $confirmation = $this->cancellations->confirmationForRequest($requestId, false);
        $cancellation = $confirmation ? $this->cancellations->cancellationForConfirmation((int) $confirmation->id, false) : null;
        $outcome = $this->repository->outcomeByBooking($requestId, false);
        $preparation = $this->repository->preparationByBooking($requestId, false);
        $code = self::decision(array(
            'request' => $request,
            'confirmation' => $confirmation,
            'cancellation' => $cancellation,
            'outcome' => $outcome,
            'preparation' => $preparation,
            'lesson_exists' => $this->repository->lessonForBooking($requestId) !== null,
            'invitation_exists' => $this->repository->notificationForBookingKind($requestId, 'post_intro_invitation') !== null,
        ));
        return $this->assessment($code === '', $code, $confirmation, $cancellation, $outcome, $preparation);
    }

    /**
     * @return array{request_id:int,confirmation_id:int,cancellation_id:int,outcome_id:int,preparation_id:int,preparation_state:string,exception_code:string,invitation_queued:bool,reversed:bool,replayed:bool}
     */
    public function reverse(int $requestId, string $idempotencyKey, string $note): array {
        if (!current_user_can('dzn_manage_booking_request_coordination') || !current_user_can('dzn_manage_post_intro_automation')) throw new \RuntimeException('Unauthorized');
        if ($requestId < 1) throw new \InvalidArgumentException('intro_no_show_reversal_request_missing');
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 120) throw new \InvalidArgumentException('A command key is required');
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) throw new \InvalidArgumentException('intro_no_show_reversal_note_required');
        $key = hash_hmac('sha256', 'intro-no-show-reversal:' . $idempotencyKey, wp_salt('dzn_platform_audit'));
        $now = gmdate('Y-m-d H:i:s');

        $this->cancellations->begin();
        try {
            // The request row is the serialisation point: a no-show close and a reversal can
            // never interleave, and both re-read every fact under this lock.
            $request = $this->cancellations->requestForUpdate($requestId);
            $recorded = $this->repository->auditEventByKey($key);
            if ($recorded !== null && (string) $recorded->event_type === self::EVENT_TYPE) {
                $this->cancellations->commit();
                return $this->summary($requestId, true, true);
            }

            $confirmation = $this->cancellations->confirmationForRequest($requestId, true);
            $cancellation = $confirmation ? $this->cancellations->cancellationForConfirmation((int) $confirmation->id, true) : null;
            $outcome = $this->repository->outcomeByBooking($requestId, true);
            $preparation = $this->repository->preparationByBooking($requestId, true);
            $case = $this->cancellations->coordinationCaseForRequest($requestId, true);
            $lesson = $this->repository->lessonForBooking($requestId);
            $invitation = $this->repository->notificationForBookingKind($requestId, 'post_intro_invitation');
            $refusal = self::decision(array(
                'request' => $request,
                'confirmation' => $confirmation,
                'cancellation' => $cancellation,
                'outcome' => $outcome,
                'preparation' => $preparation,
                'lesson_exists' => $lesson !== null,
                'invitation_exists' => $invitation !== null,
            ));
            if ($refusal !== '') throw new \InvalidArgumentException($refusal);

            $confirmationState = (string) $cancellation->previous_confirmation_state;
            $deliveryState = (string) $cancellation->previous_delivery_state;
            $lifecycle = (string) $cancellation->previous_request_lifecycle;
            $resolution = (string) $cancellation->previous_request_resolution;

            // Restore the records the closure replaced, in the same order the closure wrote them.
            $this->cancellations->transitionConfirmation((int) $confirmation->id, (int) $confirmation->version, 'cancelled', $confirmationState, $now, $actor);
            $this->cancellations->transitionDelivery((int) $confirmation->delivery_id, 'cancelled', $deliveryState, $now);
            $this->cancellations->restoreRequest($requestId, 'student_no_show', $lifecycle, $resolution, $now, $actor);
            if ($case !== null) {
                if ((string) $case->state !== 'student_no_show') throw new \RuntimeException('Coordination Case changed concurrently');
                $this->cancellations->reopenCoordinationCase($requestId, 'student_no_show', $now, $actor);
            }

            $this->repository->correctOutcome((int) $outcome->id, PostIntroPreparationService::OUTCOME_STUDENT_NO_SHOW, PostIntroPreparationService::OUTCOME_DELIVERED, mb_substr('Reversal: ' . $note, 0, 500), PostIntroPreparationService::SOURCE_CORRECTION, $actor, $now);
            $this->repository->updatePreparation((int) $preparation->id, array(
                'state' => 'preparing',
                'exception_code' => null,
                'exception_detail' => null,
                'prepared_at' => null,
                'student_action_at' => null,
                'teacher_notified_at' => null,
                'last_attempt_at' => $now,
                'updated_at' => $now,
            ));

            $retraction = $this->cancellations->retractionJobForCancellation((int) $cancellation->id, true);
            $this->repository->insertAuditEvent(array(
                'aggregate_type' => 'booking_request',
                'aggregate_id' => $requestId,
                'event_type' => self::EVENT_TYPE,
                'actor_type' => 'administrator',
                'actor_id' => $actor,
                'reason_code' => self::REASON_CODE,
                'safe_detail' => (string) wp_json_encode(array(
                    'cancellation_id' => (int) $cancellation->id,
                    'confirmation_id' => (int) $confirmation->id,
                    'previous_confirmation_state' => (string) $confirmation->state,
                    'restored_confirmation_state' => $confirmationState,
                    'previous_delivery_state' => (string) $confirmation->delivery_state,
                    'restored_delivery_state' => $deliveryState,
                    'previous_request_lifecycle' => (string) $request->lifecycle_status,
                    'restored_request_lifecycle' => $lifecycle,
                    'previous_request_resolution' => (string) $request->resolution_state,
                    'restored_request_resolution' => $resolution,
                    'coordination_case_id' => (int) ($case->id ?? 0),
                    'coordination_case_reopened' => $case !== null,
                    'outcome_id' => (int) $outcome->id,
                    'previous_outcome' => PostIntroPreparationService::OUTCOME_STUDENT_NO_SHOW,
                    'preparation_id' => (int) $preparation->id,
                    'retraction_job_state' => $retraction ? (string) $retraction->state : 'none',
                    'provider_reprojected' => false,
                    'note' => $note,
                )),
                'idempotency_key' => $key,
                'occurred_at' => $now,
            ));
            $this->cancellations->commit();
        } catch (\Throwable $error) {
            $this->cancellations->rollback();
            throw $error;
        }

        // Preparation runs after the correction commits: an availability or calendar failure
        // must never roll back the truthfully restored record.
        $this->outcomes()->prepare((int) $outcome->id);
        return $this->summary($requestId, false, true);
    }

    private function assessment(bool $applicable, string $code, ?object $confirmation, ?object $cancellation, ?object $outcome, ?object $preparation): array {
        return array(
            'applicable' => $applicable,
            'code' => $code,
            'confirmation_id' => (int) ($confirmation->id ?? 0),
            'cancellation_id' => (int) ($cancellation->id ?? 0),
            'outcome_id' => (int) ($outcome->id ?? 0),
            'preparation_id' => (int) ($preparation->id ?? 0),
            'intro_ends_at' => (string) ($confirmation->ends_at_utc ?? ''),
        );
    }

    private function summary(int $requestId, bool $replayed, bool $reversed): array {
        $confirmation = $this->cancellations->confirmationForRequest($requestId, false);
        $cancellation = $confirmation ? $this->cancellations->cancellationForConfirmation((int) $confirmation->id, false) : null;
        $outcome = $this->repository->outcomeByBooking($requestId, false);
        $preparation = $this->repository->preparationByBooking($requestId, false);
        $state = $preparation ? (string) $preparation->state : '';
        return array(
            'request_id' => $requestId,
            'confirmation_id' => (int) ($confirmation->id ?? 0),
            'cancellation_id' => (int) ($cancellation->id ?? 0),
            'outcome_id' => (int) ($outcome->id ?? 0),
            'preparation_id' => (int) ($preparation->id ?? 0),
            'preparation_state' => $state,
            'exception_code' => $preparation ? (string) ($preparation->exception_code ?? '') : '',
            'invitation_queued' => $state === 'prepared' && $this->repository->notificationForBookingKind($requestId, 'post_intro_invitation') !== null,
            'reversed' => true,
            'replayed' => $replayed,
        );
    }

    private function outcomes(): PostIntroPreparationService {
        return $this->outcomes ??= new PostIntroPreparationService();
    }
}
