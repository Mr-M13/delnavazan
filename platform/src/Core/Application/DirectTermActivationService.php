<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\DirectTermActivationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\RecurringEnrolmentRepository;

/**
 * Activates a verified direct-Term purchase through the existing commercial and recurring
 * authorities, in strict order: capacity claim over the Term's own schedule, funding bind to the
 * existing Term, then recurring-enrolment establish.
 *
 * The direct Term, its canonical schedules, its Teacher assignment and its recurring pattern
 * already exist before any offer is issued (created by the direct-enrolment and pattern
 * authorities). Payment only funds and activates the already-materialised academic truth, so this
 * service never creates a Term, Lesson, schedule or assignment.
 *
 * Replay-safe: every consequential command uses a deterministic key derived from the job's
 * immutable uid, so a retry re-enters the same authorities and converges on the committed result.
 */
final class DirectTermActivationService {
    public function __construct(private ?DirectTermActivationRepository $repository = null) {
        $this->repository = $repository ?? new DirectTermActivationRepository();
    }

    /** @return array{state:string,term_id:int,enrolment_id:int,recurring_enrolment_id:int,collection_mode:string} */
    public function activate(int $jobId): array {
        $job = $this->repository->job($jobId);
        if (!$job) throw new \InvalidArgumentException('direct_term_job_not_found');
        if ((string) $job->state === 'completed') {
            return array('state' => 'completed', 'term_id' => (int) $job->term_id, 'enrolment_id' => 0, 'recurring_enrolment_id' => 0, 'collection_mode' => 'manual');
        }
        $entitlementId = (int) $job->entitlement_id;
        $termId = (int) $job->term_id;
        if ($entitlementId < 1) throw new \RuntimeException('commercial_entitlement_required');
        if ($termId < 1) throw new \RuntimeException('canonical_source_term_required');
        $entitlement = $this->repository->entitlement($entitlementId);
        if (!$entitlement) throw new \RuntimeException('commercial_entitlement_required');
        $purchase = $this->repository->purchase((int) $entitlement->purchase_id);
        if (!$purchase) throw new \RuntimeException('commercial_purchase_required');

        return DirectTermSystemActor::run(function () use ($job, $entitlementId, $termId, $purchase): array {
            // The purchase's immutable acceptance instant is the first verified settlement. It
            // never moves on a later retry, so every convergence run reconstructs the same payload.
            $evidenceAt = $this->stableEvidenceAt($job, (string) ($purchase->accepted_at ?? ''));
            $evidence = array(
                'evidence_channel' => 'authenticated_platform',
                'evidence_reference' => 'direct-term:' . $termId,
                'evidence_at' => $evidenceAt,
            );
            $key = 'direct-term-' . (int) $job->id . '-' . (string) $job->uid;

            (new CommercialCapacityService())->establishDirectClaimFromTerm(
                $entitlementId,
                $termId,
                $evidence,
                $key . ':claim'
            );

            $bound = (new CommercialTermFundingService())->bindEntitlementToExistingTerm(
                $entitlementId,
                $termId,
                $evidence,
                $key . ':bind'
            );
            $enrolmentId = (int) $bound['enrolment_id'];
            if ($enrolmentId < 1) throw new \RuntimeException('canonical_enrolment_required');

            // A recurring enrolment is per-Enrolment (one financial recurring relationship), not per
            // Term. A successor Term reuses the existing recurring enrolment instead of establishing a
            // second one (which would throw recurring_enrolment_already_exists).
            $recurringRepo = new RecurringEnrolmentRepository();
            $existingRecurring = $recurringRepo->byEnrolment($enrolmentId);
            if ($existingRecurring) {
                $recurringId = (int) $existingRecurring->id;
            } else {
                $recurring = (new RecurringEnrolmentService())->establish(array(
                    'enrolment_id' => $enrolmentId,
                    'collection_mode' => 'manual',
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => 'direct-term:' . $termId,
                    'evidence_at' => $evidenceAt,
                ), $key . ':recurring');
                $recurringId = (int) $recurring['recurring_enrolment_id'];
            }

            return array(
                'state' => 'activated',
                'term_id' => $termId,
                'enrolment_id' => $enrolmentId,
                'recurring_enrolment_id' => $recurringId,
                'collection_mode' => 'manual',
            );
        });
    }

    /**
     * A durable timestamp for every canonical command in this activation.
     *
     * The verified provider payment instant is the authoritative checkpoint; the job's immutable
     * creation time is the fallback for a settlement without a provider occurrence time. The
     * earlier of the two is chosen once and never moves, so a retry cannot switch payloads.
     */
    private function stableEvidenceAt(object $job, ?string $purchaseAcceptedAt = null): string {
        $candidates = array();
        foreach (array((string) ($purchaseAcceptedAt ?? ''), (string) ($job->created_at ?? '')) as $candidate) {
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $candidate) === 1) $candidates[] = $candidate;
        }
        if (!$candidates) throw new \RuntimeException('direct_term_activation_evidence_time_unavailable');
        sort($candidates, SORT_STRING);
        return $candidates[0];
    }
}
