<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalEnrolmentLifecycleRepository,CommercialCapacityRepository,PostIntroRepository};

/**
 * Reconciles a provably partial post-intro activation when the introductory booking is closed.
 *
 * A worker interruption after the canonical Enrolment activation commit (and before capacity
 * handoff/Term creation or after the capacity handoff but before Term binding) leaves a `current`
 * Enrolment with no Terms, Assignments or Lessons. Cancellation must close that provably partial
 * Enrolment through the canonical lifecycle authority and release any unbound active capacity
 * claim through the canonical capacity authority, inside the cancellation's own transaction,
 * while the Finance `booking_closed_after_payment` exception remains durable.
 *
 * When any academic artifact or a bound/mismatched claim already exists, the consequences are
 * ambiguous: this reconciler never closes the Enrolment silently. It returns an `ambiguous`
 * classification so the caller records a visible administrator/finance reconciliation exception
 * and leaves the canonical records intact for controlled recovery.
 *
 * The caller owns the transaction and the Student/account/teacher locks. This service never
 * begins, commits or rolls back a transaction and never writes canonical tables directly.
 */
final class PostIntroPartialActivationReconciler {
    public function __construct(
        private ?PostIntroRepository $postIntro = null,
        private ?CanonicalEnrolmentLifecycleService $enrolments = null,
        private ?CommercialCapacityService $capacity = null,
        private ?CommercialCapacityRepository $capacityRows = null,
        private ?CanonicalEnrolmentLifecycleRepository $lifecycleRows = null
    ) {
        $this->postIntro ??= new PostIntroRepository();
        $this->enrolments ??= new CanonicalEnrolmentLifecycleService();
        $this->capacity ??= new CommercialCapacityService();
        $this->capacityRows ??= new CommercialCapacityRepository();
        $this->lifecycleRows ??= new CanonicalEnrolmentLifecycleRepository();
    }

    /**
     * @return array{state:string,enrolment_id:int,enrolment_state:string,reason_code?:string,terms?:int,lessons?:int,assignments?:int,claim_id?:int,capacity_claim?:string}
     */
    public function reconcileWithinCancellationTransaction(object $preparation, string $reason, string $now): array {
        global $wpdb;
        $enrolmentId = (int) ($preparation->enrolment_id ?? 0);
        if ($enrolmentId < 1) {
            return array('state' => 'not_linked', 'enrolment_id' => 0, 'enrolment_state' => 'none');
        }
        $studentId = (int) ($preparation->student_id ?? 0);
        $courseId = (int) ($preparation->standard_course_id ?? 0);
        if ($studentId < 1 || $courseId < 1) {
            return array(
                'state' => 'ambiguous',
                'enrolment_id' => $enrolmentId,
                'enrolment_state' => 'unknown',
                'reason_code' => 'enrolment_lineage_conflict',
            );
        }
        // Canonical global lock order: Student–Course identity root BEFORE the Enrolment row
        // and its Term/Lesson/Assignment subordinates. closeWithinTransaction re-locks the
        // same row re-entrantly inside this transaction.
        try {
            $this->lifecycleRows->lockRoot((object) array('student_id' => $studentId, 'course_id' => $courseId));
        } catch (\Throwable $error) {
            throw new \RuntimeException('partial_activation_state_unreadable', 0, $error);
        }
        $enrolment = $this->postIntro->enrolmentForUpdate($enrolmentId);
        if (!$enrolment) {
            return array('state' => 'not_found', 'enrolment_id' => $enrolmentId, 'enrolment_state' => 'missing');
        }
        $state = (string) ($enrolment->lifecycle_state ?? '');
        if ($state !== 'current') {
            return array('state' => 'not_partial', 'enrolment_id' => $enrolmentId, 'enrolment_state' => $state);
        }
        if ((string) ($enrolment->record_model ?? '') !== 'canonical_student_course_v1'
            || (int) ($enrolment->student_id ?? 0) !== $studentId
            || (int) ($enrolment->course_id ?? 0) !== $courseId
            || $enrolment->archived_at !== null) {
            return array(
                'state' => 'ambiguous',
                'enrolment_id' => $enrolmentId,
                'enrolment_state' => $state,
                'reason_code' => 'enrolment_lineage_conflict',
            );
        }
        $artifacts = $this->postIntro->partialActivationArtifacts($enrolmentId);
        if ($artifacts['terms'] > 0 || $artifacts['lessons'] > 0 || $artifacts['assignments'] > 0) {
            return array(
                'state' => 'ambiguous',
                'enrolment_id' => $enrolmentId,
                'enrolment_state' => $state,
                'reason_code' => 'academic_records_present',
                'terms' => $artifacts['terms'],
                'lessons' => $artifacts['lessons'],
                'assignments' => $artifacts['assignments'],
            );
        }

        $offerId = (int) ($preparation->offer_id ?? 0);
        if ($offerId < 1) {
            return array(
                'state' => 'ambiguous',
                'enrolment_id' => $enrolmentId,
                'enrolment_state' => $state,
                'reason_code' => 'commitment_missing',
            );
        }
        $purchase = $this->postIntro->purchaseForOfferChecked($offerId, true);
        $entitlement = $purchase ? $this->postIntro->entitlementForPurchaseChecked((int) $purchase->id, true) : null;
        if (!$purchase || !$entitlement) {
            return array(
                'state' => 'ambiguous',
                'enrolment_id' => $enrolmentId,
                'enrolment_state' => $state,
                'reason_code' => 'commitment_missing',
            );
        }

        $wpdb->last_error = '';
        $claim = $this->capacityRows->claimForEntitlement((int) $entitlement->id, true);
        if ((string) $wpdb->last_error !== '') {
            throw new \RuntimeException('partial_activation_state_unreadable');
        }
        $claimToRelease = null;
        $claimOutcome = 'none';
        if ($claim !== null) {
            if ((int) ($claim->entitlement_id ?? 0) !== (int) $entitlement->id
                || (int) ($claim->purchase_id ?? 0) !== (int) $purchase->id
                || (int) ($claim->student_id ?? 0) !== (int) $preparation->student_id
                || (int) ($claim->teacher_id ?? 0) !== (int) $preparation->teacher_id
                || (int) ($claim->course_id ?? 0) !== (int) $preparation->standard_course_id) {
                return array(
                    'state' => 'ambiguous',
                    'enrolment_id' => $enrolmentId,
                    'enrolment_state' => $state,
                    'reason_code' => 'capacity_claim_mismatch',
                    'claim_id' => (int) $claim->id,
                );
            }
            if ($claim->term_id !== null) {
                return array(
                    'state' => 'ambiguous',
                    'enrolment_id' => $enrolmentId,
                    'enrolment_state' => $state,
                    'reason_code' => 'capacity_claim_bound_to_term',
                    'claim_id' => (int) $claim->id,
                );
            }
            if ((string) $claim->state === 'active') {
                $claimToRelease = $claim;
                $claimOutcome = 'released';
            } elseif ((string) $claim->state === 'released') {
                $claimOutcome = 'already_released';
            } else {
                return array(
                    'state' => 'ambiguous',
                    'enrolment_id' => $enrolmentId,
                    'enrolment_state' => $state,
                    'reason_code' => 'capacity_claim_state_conflict',
                    'claim_id' => (int) $claim->id,
                );
            }
        }

        $uid = (string) ($preparation->uid ?? '');
        if ($uid === '') {
            throw new \RuntimeException('partial_activation_state_unreadable');
        }
        $evidence = array(
            'evidence_channel' => 'authenticated_platform',
            'evidence_reference' => 'post-intro-cancellation-partial-activation:' . $uid,
            'evidence_at' => $now,
        );
        $claimId = $claimToRelease ? (int) $claimToRelease->id : 0;
        PostIntroSystemActor::run(function () use ($claimToRelease, $evidence, $enrolmentId, $uid, $claimId): void {
            if ($claimToRelease !== null) {
                $released = $this->capacity->releaseClaimWithinTransaction(
                    $claimId,
                    array(
                        'release_reason_code' => 'commitment_cancelled',
                        'evidence_channel' => $evidence['evidence_channel'],
                        'evidence_reference' => $evidence['evidence_reference'],
                        'evidence_at' => $evidence['evidence_at'],
                    ),
                    'post-intro-partial-claim-release-' . $uid
                );
                if ((string) ($released['state'] ?? '') !== 'released') {
                    throw new \RuntimeException('partial_activation_claim_release_failed');
                }
                global $wpdb;
                $wpdb->last_error = '';
                $freshClaim = $this->capacityRows->claim($claimId, true);
                if ((string) $wpdb->last_error !== '' || !$freshClaim
                    || (string) $freshClaim->state !== 'released'
                    || (string) $freshClaim->release_reason_code !== 'commitment_cancelled') {
                    throw new \RuntimeException('partial_activation_claim_release_failed');
                }
            }
            $closed = $this->enrolments->closeWithinTransaction(
                $enrolmentId,
                'current',
                $evidence,
                'post-intro-partial-enrolment-close-' . $uid
            );
            if ((string) ($closed['operation'] ?? '') !== 'close') {
                throw new \RuntimeException('partial_activation_reconciliation_failed');
            }
            $fresh = $this->postIntro->enrolmentForUpdate($enrolmentId);
            if (!$fresh || (string) $fresh->lifecycle_state !== 'closed') {
                throw new \RuntimeException('partial_activation_reconciliation_failed');
            }
        });

        return array(
            'state' => 'reconciled',
            'enrolment_id' => $enrolmentId,
            'enrolment_state' => 'closed',
            'capacity_claim' => $claimOutcome,
            'claim_id' => $claimId,
        );
    }
}
