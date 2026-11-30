<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\ConfirmedIntroBookingCancellationRepository;

/**
 * Close a confirmed introductory booking as a Student no-show.
 *
 * The introductory booking aggregate has two authorities and both are required to record
 * a no-show truthfully: the outcome authority (`PostIntroPreparationService`) states
 * whether the introduction was delivered, and the lifecycle authority
 * (`IntroLessonLifecycleService`) closes the confirmation, the request and the
 * coordination case. This service is the single seam that runs both, in that order, so an
 * operator never records an outcome that leaves the request open, and never closes the
 * request while claiming the introduction was delivered.
 *
 * Two behaviours are deliberate:
 *
 * - A booking that was already closed for another reason is reclassified, not closed a
 *   second time. Its confirmations, requested time, Teacher and Student are unchanged;
 *   only the recorded outcome was wrong.
 * - No Student notice is queued on this path. There is no approved no-show template, and
 *   the cancellation copy would tell the Student the Academy cancelled a lesson she in
 *   fact missed. The Student follow-up is an operator action, recorded in the audit note.
 */
final class IntroStudentNoShowService {
    private ?PostIntroPreparationService $outcomes;
    private ?IntroLessonLifecycleService $lifecycle;
    private ConfirmedIntroBookingCancellationRepository $cancellations;

    public function __construct(?PostIntroPreparationService $outcomes = null, ?IntroLessonLifecycleService $lifecycle = null, ?ConfirmedIntroBookingCancellationRepository $cancellations = null) {
        $this->outcomes = $outcomes;
        $this->lifecycle = $lifecycle;
        $this->cancellations = $cancellations ?? new ConfirmedIntroBookingCancellationRepository();
    }

    /**
     * @return array{confirmation_id:int,state:string,message:string,provider_sync:string,outcome_state:string}
     */
    public function close(int $requestId, string $idempotencyKey, string $note, int $expectedConfirmationId = 0): array {
        if (!current_user_can('dzn_manage_booking_request_coordination') || !current_user_can('dzn_manage_post_intro_automation')) throw new \RuntimeException('Unauthorized');
        if ($requestId < 1) throw new \InvalidArgumentException('Choose an introductory booking');
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') throw new \InvalidArgumentException('A command key is required');
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) throw new \InvalidArgumentException('intro_no_show_note_required');

        $confirmation = $this->cancellations->confirmationForRequest($requestId, false);
        if (!$confirmation) throw new \InvalidArgumentException('intro_booking_confirmation_required');
        if ($confirmation->privacy_erased_at !== null) throw new \InvalidArgumentException('intro_booking_unavailable');
        if ($expectedConfirmationId > 0 && (int) $confirmation->id !== $expectedConfirmationId) throw new \RuntimeException('Booking confirmation changed concurrently');
        // A no-show is only knowable after the agreed time has passed: the Student may
        // still arrive, and the outcome authority refuses an unfinished introduction.
        if ((string) $confirmation->ends_at_utc > gmdate('Y-m-d H:i:s')) throw new \InvalidArgumentException('intro_no_show_before_end');
        if ((string) $confirmation->ends_at_utc < PostIntroPreparationService::ELIGIBLE_FROM) throw new \InvalidArgumentException('intro_no_show_before_window');

        $state = (string) $confirmation->state;
        if (!in_array($state, array('confirmed', 'cancelled'), true)) throw new \InvalidArgumentException('intro_no_show_not_applicable');

        $outcomeState = 'recorded';
        if ($state === 'confirmed') {
            // Records the no-show outcome, then prepares it: preparation lands on its
            // non-delivered exception and no continuation lesson, proposal or offer exists.
            $outcome = $this->outcomes()->recordAdministrativeOutcome((string) $confirmation->uid, (int) get_current_user_id(), PostIntroPreparationService::OUTCOME_STUDENT_NO_SHOW, $note);
            $outcomeState = (string) ($outcome['state'] ?? 'recorded');
        }

        $result = $this->lifecycle()->closeAsStudentNoShow($requestId, $idempotencyKey, $expectedConfirmationId, 0, $note);
        return array(
            'confirmation_id' => (int) $result['confirmation_id'],
            'state' => IntroLessonLifecycleService::NO_SHOW_REASON,
            'message' => (string) $result['message'],
            'provider_sync' => (string) $result['provider_sync'],
            'outcome_state' => $outcomeState,
        );
    }

    private function outcomes(): PostIntroPreparationService {
        return $this->outcomes ??= new PostIntroPreparationService();
    }

    private function lifecycle(): IntroLessonLifecycleService {
        return $this->lifecycle ??= new IntroLessonLifecycleService();
    }
}
