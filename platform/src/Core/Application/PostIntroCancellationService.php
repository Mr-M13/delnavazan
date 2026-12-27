<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalContinuationRepository,CommercialAuthorityRepository,PostIntroRepository};

/**
 * Close post-introduction commercial commitments when the introductory booking is closed.
 *
 * A cancelled introduction or a recorded Student no-show ends the continuation path. The booking
 * authority already records the closure and releases the Phase-Q hold; this seam then retires any
 * still-payable offer and its local hosted-checkout attempt in the SAME transaction, so a delayed
 * payment cannot settle against a closed booking. An already accepted purchase is never rewritten
 * as an unpaid expiry: its money stays visible and is routed to a commercial exception for finance
 * review, while the activation authority refuses to create an Enrolment, Term or Lessons.
 *
 * The caller owns the transaction, holds the Student commercial account root (before the
 * scheduling roots) and has already closed the booking aggregate.
 */
final class PostIntroCancellationService {
    public const REASON_CANCELLED = 'intro_booking_cancelled';
    public const REASON_NO_SHOW = 'intro_booking_no_show';

    public function __construct(
        private ?CanonicalContinuationRepository $continuations = null,
        private ?CommercialAuthorityRepository $commercial = null,
        private ?PostIntroRepository $postIntro = null,
        private ?CommercialOfferService $offers = null,
        private ?CommercialExceptionService $exceptions = null,
        private ?PostIntroPartialActivationReconciler $partialActivation = null
    ) {
        $this->continuations ??= new CanonicalContinuationRepository();
        $this->commercial ??= new CommercialAuthorityRepository();
        $this->postIntro ??= new PostIntroRepository();
        $this->offers ??= new CommercialOfferService();
        $this->exceptions ??= new CommercialExceptionService();
        $this->partialActivation ??= new PostIntroPartialActivationReconciler();
    }

    /**
     * @return array{closed:bool,case_id:?int,expired_offer_ids:list<int>,accepted_offer_ids:list<int>,closed_checkout_sessions:int,preparation_closed:bool,reason:string}
     */
    public function closeForCancelledBookingWithinTransaction(
        int $introLessonId,
        string $actorType,
        int $actorId,
        string $idempotencyKey,
        string $now,
        bool $noShow = false,
        int $bookingRequestId = 0
    ): array {
        if ($introLessonId < 1) throw new \InvalidArgumentException('Introductory lesson required');
        $reason = $noShow ? self::REASON_NO_SHOW : self::REASON_CANCELLED;
        $now = trim($now) !== '' ? trim($now) : gmdate('Y-m-d H:i:s');
        $case = $this->continuations->caseForIntro($introLessonId, true);
        $caseId = $case ? (int) $case->id : 0;
        $preparation = null;
        if ($caseId > 0) {
            $preparation = $this->postIntro->preparationByContinuationCase($caseId, true);
            if ($this->postIntro->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        }
        // A delivered introduction with a prepared continuation may not have opened a
        // continuation case yet (the Student has not acted). The preparation is still closed so
        // the Student portal cannot start a payment path for a cancelled booking.
        if (!$preparation && $bookingRequestId > 0) {
            $preparation = $this->postIntro->preparationByBooking($bookingRequestId, true);
            if ($this->postIntro->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        }
        $offers = $caseId > 0 ? $this->commercial->offersForContinuation($caseId, true) : array();
        if ($caseId > 0 && $this->commercial->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        if (!$case && !$preparation) {
            return array(
                'closed' => false, 'case_id' => null, 'expired_offer_ids' => array(),
                'accepted_offer_ids' => array(), 'closed_checkout_sessions' => 0,
                'preparation_closed' => false, 'reason' => $reason,
            );
        }

        $expiredOffers = array();
        $acceptedOffers = array();
        $purchases = array();
        $closedSessions = 0;
        foreach ($offers as $offer) {
            $offerId = (int) $offer->id;
            $state = (string) $offer->state;
            if ($state === 'issued') {
                $purchase = $this->postIntro->purchaseForOffer($offerId, true);
                if ($this->postIntro->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
                if ($purchase) throw new \RuntimeException('commercial_offer_integrity_conflict');
                $closed = PostIntroSystemActor::run(function (int $actorId) use ($offerId, $reason, $idempotencyKey, $now): array {
                    return $this->offers->expireWithinTransaction(
                        $offerId,
                        array(
                            'reason_code' => $reason,
                            'evidence_channel' => 'authenticated_platform',
                            'evidence_reference' => 'intro-closure:' . $idempotencyKey,
                            'evidence_at' => $now,
                        ),
                        'intro-closure-offer:' . $offerId . ':' . $idempotencyKey
                    );
                });
                if ((string) ($closed['state'] ?? '') !== 'expired') throw new \RuntimeException('commercial_offer_integrity_conflict');
                $closedSessions += $this->offers->closeActiveCheckoutSessions($offerId, $now, $reason);
                $expiredOffers[] = $offerId;
            } elseif ($state === 'accepted') {
                // An accepted commitment already holds money. It is never rewritten as an unpaid
                // expiry; stop any further hosted collection and route the closure to finance.
                $closedSessions += $this->offers->closeActiveCheckoutSessions($offerId, $now, $reason);
                $acceptedOffers[] = $offerId;
                $purchase = $this->postIntro->purchaseForOffer($offerId, true);
                if ($this->postIntro->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
                if ($purchase) $purchases[] = (int) $purchase->id;
            }
        }

        $preparationClosed = false;
        $preparationState = $preparation ? (string) $preparation->state : '';
        $existingExceptionCode = $preparation ? (string) ($preparation->exception_code ?? '') : '';
        // No-show is a real closure reason and never gets overwritten by a later cancellation
        // replay. The legacy outcome exception `intro_student_no_show` is also preserved for the
        // supported no-show reversal path.
        $preserveNoShowException = $preparation && (
            ($noShow && $preparationState === 'exception' && $existingExceptionCode === 'intro_student_no_show')
            || ($noShow && $preparationState === 'expired' && $existingExceptionCode === self::REASON_NO_SHOW && (int) ($preparation->offer_id ?? 0) === 0)
            || (!$noShow && in_array($existingExceptionCode, array(self::REASON_NO_SHOW, 'intro_student_no_show'), true))
        );
        if ($preparation && !$preserveNoShowException
            && in_array($preparationState, array('preparing', 'prepared', 'checkout_pending', 'expired', 'exception'), true)) {
            $updated = $this->postIntro->updatePreparation((int) $preparation->id, array(
                'state' => 'expired',
                'exception_code' => $reason,
                'exception_detail' => $noShow
                    ? 'The introductory booking was recorded as a Student no-show; the continuation was closed.'
                    : 'The introductory booking was cancelled; the continuation was closed.',
                'offer_id' => null,
                'offer_uid' => null,
                'updated_at' => $now,
            ));
            if (!$updated) throw new \RuntimeException('post_intro_preparation_update_failed');
            $verified = $this->postIntro->preparation((int) $preparation->id);
            if (!$verified || (string) $verified->state !== 'expired'
                || (string) ($verified->exception_code ?? '') !== $reason
                || (int) ($verified->offer_id ?? 0) !== 0) {
                throw new \RuntimeException('post_intro_preparation_update_failed');
            }
            $preparationClosed = true;
        }
        if ($bookingRequestId > 0) {
            $this->postIntro->cancelQueuedInvitation($bookingRequestId, $reason, $now);
        }

        // Money already accepted before the closure is not silently discarded or expired. When
        // activation was interrupted after a committed Enrolment activation (ORP-FIN-006), first
        // reconcile only a provably partial Enrolment inside this transaction; ambiguous academic
        // or capacity state is left intact and surfaced in a second operator-visible exception.
        $partialActivation = array('state' => 'not_evaluated', 'enrolment_id' => 0, 'enrolment_state' => 'none');
        if ($case && ($acceptedOffers !== array() || $purchases !== array())
            && $preparationState !== 'activated' && $preparation) {
            $partialActivation = $this->partialActivation->reconcileWithinCancellationTransaction(
                $preparation,
                $reason,
                $now
            );
        }
        if ($case && ($acceptedOffers !== array() || $purchases !== array())
            && $preparationState !== 'activated') {
            $offerId = $acceptedOffers !== array() ? (int) $acceptedOffers[0] : (int) end($expiredOffers);
            $purchaseId = $purchases !== array() ? (int) $purchases[0] : null;
            $partialDetail = $this->partialActivationDetail($partialActivation);
            $recordException = function () use ($case, $reason, $actorType, $offerId, $purchaseId, $bookingRequestId, $partialDetail): int {
                return $this->exceptions->recordWithinTransaction(array(
                    'reason_code' => 'booking_closed_after_payment',
                    'severity' => 'error',
                    'summary' => 'The introductory booking was closed after a commercial payment was already accepted; activation is blocked pending finance review',
                    'safe_detail' => 'reason=' . $reason . ';actor_type=' . $actorType . ';purchase_id=' . (int) $purchaseId . ';' . $partialDetail,
                    'student_id' => (int) $case->student_id,
                    'teacher_id' => (int) $case->teacher_id,
                    'offer_id' => $offerId > 0 ? $offerId : null,
                    'purchase_id' => $purchaseId,
                    'fingerprint_value' => 'continuation_case:' . (int) $case->id . ':' . $reason . ':' . $bookingRequestId,
                ));
            };
            if ((int) get_current_user_id() > 0) {
                $recordException();
            } else {
                PostIntroSystemActor::run(fn(int $actorId): int => $recordException());
            }
            if ((string) ($partialActivation['state'] ?? '') === 'ambiguous') {
                $recordAmbiguity = function () use ($case, $reason, $offerId, $purchaseId, $bookingRequestId, $partialActivation, $partialDetail): int {
                    return $this->exceptions->recordWithinTransaction(array(
                        'reason_code' => 'partial_activation_reconciliation_required',
                        'severity' => 'error',
                        'summary' => 'Cancellation found a partially activated Enrolment with ambiguous academic or capacity state; manual reconciliation is required',
                        'safe_detail' => $partialDetail . ';booking_request_id=' . (int) $bookingRequestId,
                        'student_id' => (int) $case->student_id,
                        'teacher_id' => (int) $case->teacher_id,
                        'offer_id' => $offerId > 0 ? $offerId : null,
                        'purchase_id' => $purchaseId,
                        'fingerprint_value' => 'continuation_case:' . (int) $case->id . ':partial_activation:' . $reason . ':' . $bookingRequestId,
                    ));
                };
                if ((int) get_current_user_id() > 0) {
                    $recordAmbiguity();
                } else {
                    PostIntroSystemActor::run(fn(int $actorId): int => $recordAmbiguity());
                }
            }
        }

        return array(
            'closed' => $expiredOffers !== array() || $acceptedOffers !== array()
                || $closedSessions > 0 || $preparationClosed,
            'case_id' => $caseId > 0 ? $caseId : null,
            'expired_offer_ids' => $expiredOffers,
            'accepted_offer_ids' => $acceptedOffers,
            'closed_checkout_sessions' => $closedSessions,
            'preparation_closed' => $preparationClosed,
            'reason' => $reason,
        );
    }

    /** @param array<string,mixed> $result */
    private function partialActivationDetail(array $result): string {
        $clean = static fn($value): string => preg_replace('/[^a-z0-9_]/', '', strtolower((string) $value)) ?: 'unknown';
        $parts = array('partial_activation=' . $clean($result['state'] ?? 'unknown'));
        if (!empty($result['enrolment_id'])) $parts[] = 'enrolment_id=' . (int) $result['enrolment_id'];
        if (!empty($result['enrolment_state'])) $parts[] = 'enrolment_state=' . $clean($result['enrolment_state']);
        if (!empty($result['reason_code'])) $parts[] = 'reason_code=' . $clean($result['reason_code']);
        if (isset($result['terms'])) $parts[] = 'terms=' . (int) $result['terms'];
        if (isset($result['lessons'])) $parts[] = 'lessons=' . (int) $result['lessons'];
        if (isset($result['assignments'])) $parts[] = 'assignments=' . (int) $result['assignments'];
        if (!empty($result['claim_id'])) $parts[] = 'claim_id=' . (int) $result['claim_id'];
        if (!empty($result['capacity_claim'])) $parts[] = 'capacity_claim=' . $clean($result['capacity_claim']);
        return implode(';', $parts);
    }
}
