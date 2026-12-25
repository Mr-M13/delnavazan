<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\{CanonicalContinuationRule,CommercialExceptionService,CommercialTermFundingService};
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Enqueue post-intro activation inside the verified settlement transaction.
 *
 * The job row commits atomically with the payment settlement. Any persistence error is thrown so
 * the payment webhook retries rather than leaving a paid obligation without an activation path.
 */
final class PostIntroSettlementHook {
    public static function register(): void {
        add_action('dzn_phase_2a2r1_after_settlement', array(__CLASS__, 'handle'), 10, 1);
    }

    public static function handle(int $purchaseId): void {
        $repository = new PostIntroRepository();
        $purchase = $repository->purchase($purchaseId);
        if (!$purchase) throw new \RuntimeException('commercial_purchase_required');
        $preparation = $repository->preparationByOffer((int) $purchase->offer_id);
        if (!$preparation) return;
        $offer = $repository->offer((int) $purchase->offer_id);
        // A settlement for a closed continuation is a late-capture exception, never a silent
        // activation. Keep the verified money evidence and raise one finance-visible exception;
        // do not queue an activation job or rewrite the preparation to payment_received.
        if ($offer !== null && (string) ($offer->source_kind ?? '') === 'continuation_case'
            && self::continuationClosed($repository, $offer)) {
            (new CommercialExceptionService())->recordWithinTransaction(array(
                'reason_code' => 'payment_after_booking_closure',
                'severity' => 'error',
                'summary' => 'A verified payment arrived for a continuation that was already closed; activation was blocked and finance review is required',
                'safe_detail' => 'offer_id=' . (int) $offer->id . ';purchase_id=' . (int) $purchase->id,
                'student_id' => (int) $offer->beneficiary_student_id,
                'teacher_id' => (int) $offer->teacher_id,
                'offer_id' => (int) $offer->id,
                'purchase_id' => (int) $purchase->id,
                'fingerprint_value' => 'purchase:' . (int) $purchase->id,
            ));
            return;
        }

        $now = gmdate('Y-m-d H:i:s');
        // The academic target is derived from the settled obligations, not from the current
        // preparation state or an earlier worker run. A later verified settlement therefore
        // raises the target even when the first activation already completed.
        $effective = (new CommercialTermFundingService())->effectiveSessions((int) $purchase->offer_id);
        $job = $repository->activeJobForPurchase($purchaseId, true);

        if ($job === null && $effective > 0) {
            try {
                $repository->insertJob(array(
                    'uid' => Identifier::uid(),
                    'purchase_id' => $purchaseId,
                    'preparation_id' => (int) $preparation->id,
                    'offer_id' => (int) $purchase->offer_id,
                    'entitlement_id' => null,
                    'state' => 'queued',
                    'attempt_count' => 0,
                    'next_attempt_at' => $now,
                    'lease_token_digest' => null,
                    'lease_expires_at' => null,
                    'last_error_code' => null,
                    'last_error_detail' => null,
                    'checkpoint' => 'paid',
                    'funding_target' => $effective,
                    'funding_materialised' => 0,
                    'completed_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ));
            } catch (\Throwable $error) {
                $job = $repository->activeJobForPurchase($purchaseId, true);
                if (!$job) throw $error;
            }
        }

        if (is_object($job)) {
            $target = max((int) $job->funding_target, $effective);
            $raised = $target > (int) $job->funding_target;
            $state = (string) $job->state;
            if ($state === 'running') {
                // Never clear a live worker's lease. It re-reads the target before completing and
                // requeues itself when more sessions became effective during its run.
                if ($raised) $repository->updateJob((int) $job->id, array('funding_target' => $target, 'next_attempt_at' => $now, 'updated_at' => $now));
            } elseif ($raised || ($state === 'completed' && (int) $job->funding_materialised < $effective)) {
                $changes = array(
                    'state' => 'queued',
                    'funding_target' => $target,
                    'attempt_count' => 0,
                    'next_attempt_at' => $now,
                    'lease_token_digest' => null,
                    'lease_expires_at' => null,
                    'last_error_code' => null,
                    'last_error_detail' => null,
                    'completed_at' => null,
                    'checkpoint' => 'additional_funding',
                    'updated_at' => $now,
                );
                $repository->updateJob((int) $job->id, $changes);
            }
        }

        // An expired hold is terminal for the Student action. The verified payment is still
        // recorded and the activation target is raised so the admin sees the exact late-capture
        // exception; the preparation state is never silently rewritten to "payment received".
        if (!in_array((string) $preparation->state, array('expired', 'activated'), true)) {
            $repository->updatePreparation((int) $preparation->id, array(
                'state' => 'payment_received',
                'exception_code' => null,
                'exception_detail' => null,
                'last_attempt_at' => $now,
                'updated_at' => $now,
            ));
        }
    }

    /** A continuation whose case is not continuing or whose hold was released is terminal. */
    private static function continuationClosed(PostIntroRepository $repository, object $offer): bool {
        $caseId = (int) ($offer->continuation_case_id ?? 0);
        if ($caseId < 1) return true;
        $case = $repository->continuationCase($caseId);
        if (!$case) return true;
        if ((string) $case->current_decision !== CanonicalContinuationRule::DECISION_CONTINUE) return true;
        $reservation = $repository->reservationForCase($caseId);
        return $reservation !== null && (string) $reservation->state === 'released';
    }
}
