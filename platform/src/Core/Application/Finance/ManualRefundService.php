<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Application\{CommercialExceptionService,CommercialIdempotency,CommercialPaymentService,CommercialSupport};
use Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney;
use Delnavazan\Platform\Core\Application\RefundReviewService;
use Delnavazan\Platform\Core\Infrastructure\Repository\{CommercialAuthorityRepository,CommercialPaymentRepository,ManualRefundReservationRepository};
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Administrator-only manual refund reservation, evidence and review authority.
 *
 * A refund request first takes a durable reservation under the Student commercial account-root lock.
 * The reservation is the idempotency and concurrency boundary: accepted refunds plus still-reserved
 * amounts can never exceed the canonical settled amount. Evidence and review creation remain the
 * existing CommercialPaymentService and RefundReviewService authorities; this class never wraps those
 * services' internal transactions. A committed evidence row with a missing review is therefore a
 * recoverable state, not a lost refund or a second financial fact.
 *
 * A release is the explicit recovery path for an interrupted *pre-evidence* attempt, so it must prove
 * that no accepted refund evidence exists for this reservation. The reservation's own `evidence_id`
 * is not proof: a crash between accepted ingestion and the `evidence_recorded` transition leaves the
 * reservation `reserved` with `evidence_id = NULL` while the accepted evidence is already counted in
 * the refunded total. Release therefore also looks the evidence up by the deterministic provider
 * reference this class derives from the reservation uid, and — when it finds accepted evidence —
 * routes that evidence into an alerted review case and refuses the release instead of orphaning it.
 *
 * Money movement remains external and manual. No settlement, purchase, entitlement, funding plan,
 * Lesson, statement or Central Ledger row is rewritten.
 */
final class ManualRefundService {
    public const VIEW_CAPABILITY = 'dzn_view_recurring_authority';
    public const MANAGE_CAPABILITY = 'dzn_manage_refund_reviews';
    public const PROVIDER_KEY = 'manual';

    /**
     * The controlled reasons an administrator may record when releasing a reservation.
     *
     * A release frees held refundable balance without any money movement, so its reason is a closed
     * vocabulary rather than free text: an arbitrary string cannot explain a balance change in the
     * append-only event history.
     */
    public const RELEASE_REASON_CODES = array(
        'abandoned_before_evidence',
        'duplicate_request',
        'operator_recorded_error',
        'superseded_by_replacement',
    );

    public function __construct(
        private ?CommercialAuthorityRepository $authority = null,
        private ?CommercialPaymentRepository $payments = null,
        private ?RefundReviewService $reviews = null,
        private ?ManualRefundReservationRepository $reservations = null,
        private ?CommercialExceptionService $exceptions = null
    ) {
        $this->authority ??= new CommercialAuthorityRepository();
        $this->payments ??= new CommercialPaymentRepository();
        $this->reviews ??= new RefundReviewService();
        $this->reservations ??= new ManualRefundReservationRepository();
        $this->exceptions ??= new CommercialExceptionService();
    }

    /**
     * Record one manual refund against one settled obligation.
     *
     * @param array{offer_uid?:string,obligation_sequence?:int|string,amount?:string,evidence_reference?:string,refunded_on?:string,note?:string} $input
     * @return array<string,mixed>
     */
    public function record(array $input, string $commandKey): array {
        FinanceSupport::requireCapability(self::MANAGE_CAPABILITY);
        $commandKey = trim($commandKey);
        if ($commandKey === '') throw new \InvalidArgumentException('manual_refund_command_required');
        $offerUid = $this->uid((string) ($input['offer_uid'] ?? ''), 'offer_uid');
        $sequence = $this->sequence($input['obligation_sequence'] ?? null);
        $evidenceReference = $this->evidenceReference($input['evidence_reference'] ?? null);
        $refundedOn = $this->occurredAt($input['refunded_on'] ?? null);
        $note = trim((string) ($input['note'] ?? ''));
        if (strlen($note) > 500) throw new \InvalidArgumentException('manual_refund_note_too_long');

        $offer = $this->authority->offerByUid($offerUid);
        if (!$offer) throw new \InvalidArgumentException('manual_refund_offer_required');
        $obligation = $this->authority->obligationByOfferSequence((int) $offer->id, $sequence);
        if (!$obligation) throw new \InvalidArgumentException('manual_refund_obligation_required');
        $purchase = $this->authority->purchaseByOffer((int) $offer->id);
        if (!$purchase) throw new \InvalidArgumentException('manual_refund_purchase_required');
        if ((int) $purchase->beneficiary_student_id !== (int) $offer->beneficiary_student_id) {
            throw new \InvalidArgumentException('manual_refund_ownership_conflict');
        }
        $settlement = $this->payments->settlementForObligation((int) $obligation->id);
        if (!$settlement) throw new \InvalidArgumentException('manual_refund_settlement_required');
        if (substr($refundedOn, 0, 10) < substr((string) $settlement->settled_at, 0, 10)) {
            throw new \InvalidArgumentException('manual_refund_before_settlement');
        }

        $currency = (string) $obligation->currency;
        $currency = \Delnavazan\Platform\Core\Application\CommercialRule::currency($currency) ?? '';
        if ($currency === '') throw new \InvalidArgumentException('manual_refund_currency_invalid');

        $requestKeyDigest = CommercialIdempotency::key('manual_refund_request:' . $commandKey);
        $evidenceKeyDigest = CommercialIdempotency::key('manual_refund_evidence:' . $offerUid . ':' . $sequence . ':' . strtoupper($evidenceReference));

        // Backward-compatible recovery for a PR #461 request whose old command is already recorded.
        $legacy = $this->authority->command(CommercialSupport::keyString($commandKey . ':refund'));
        if ($legacy) return $this->legacyResult($legacy, $purchase, $obligation, $input, $commandKey, $currency);

        $existing = $this->reservations->byRequestKey($requestKeyDigest)
            ?: $this->reservations->byEvidenceKey($evidenceKeyDigest);
        if ($existing) {
            $this->assertExistingRequest($existing, $obligation, $currency, $input, $evidenceKeyDigest, $refundedOn, $note, $offerUid, $sequence);
            return $this->continueReservation($existing);
        }

        $balance = $this->refundBalance((int) $obligation->id);
        // A legacy accepted chargeback without an authoritative lifecycle marker is ambiguous
        // regardless of the arithmetic remainder: block manual refunds until finance resolves it.
        if ($balance['unresolved_chargeback_minor'] > 0) {
            $this->recordUnresolvedChargebackException($offer, $obligation, $purchase, $balance);
            throw new \InvalidArgumentException('manual_refund_unresolved_chargeback_review_required');
        }
        if ($balance['remaining_minor'] < 1) {
            if ($balance['over_refund_minor'] > 0) {
                // Accepted refund evidence already exceeds the settlement. This cannot arise from a
                // refund this release recorded, so it is a legacy/foreign-data conflict: surface it
                // in the controlled commercial exception vocabulary before refusing the request.
                $this->recordOverRefundException($offer, $obligation, $purchase, $balance);
                throw new \InvalidArgumentException('manual_refund_over_refund_detected');
            }
            throw new \InvalidArgumentException('manual_refund_already_complete');
        }
        $reservation = $this->reserve($offer, $obligation, $purchase, $settlement, $input, $currency, $requestKeyDigest, $evidenceKeyDigest, $refundedOn, $note);
        // Post-commit seam after the durable reservation, before evidence consumption. The evidence
        // boundary still revalidates the balance under the account-root lock, so a concurrent
        // chargeback between reservation and consumption can never be recorded as a manual refund.
        if (function_exists('do_action')) do_action('dzn_manual_refund_after_reservation', (int) $reservation->id);
        return $this->continueReservation($reservation);
    }

    /**
     * The explicit refund balance of one obligation.
     *
     * `remaining_minor` is clamped for callers that need a non-negative amount to request, but the
     * over-refund is returned separately instead of being silently floored away: accepted refunds
     * beyond the settled amount are a conflict an operator must see, never a zero balance. The
     * over-refund counts accepted evidence only; a concurrent outstanding reservation is a balance
     * constraint, not evidence that money was already returned.
     *
     * Completed refunds and accepted chargebacks both consume the refundable balance. Pending,
     * failed, deferred, rejected and reversed refund/dispute facts are excluded because they are
     * not accepted money-out evidence. A concurrent reservation is a balance constraint, not money
     * already returned.
     *
     * @return array{settled_minor:int,refunded_minor:int,chargeback_minor:int,unresolved_chargeback_minor:int,consumed_minor:int,reserved_minor:int,remaining_minor:int,over_refund_minor:int}
     */
    public function refundBalance(int $obligationId): array {
        $settlement = $this->payments->settlementForObligation($obligationId);
        $settled = $settlement ? max(0, (int) $settlement->amount_minor) : 0;
        $refunded = $this->refundedMinor($obligationId);
        $chargebacks = $this->chargebackMinor($obligationId);
        $unresolvedLegacy = $this->legacyChargebackMinor($obligationId);
        $consumed = $refunded + $chargebacks + $unresolvedLegacy;
        $reserved = $this->reservations->sumReserved($obligationId);
        $available = $settled - $consumed - $reserved;
        return array(
            'settled_minor' => $settled,
            'refunded_minor' => $refunded,
            'chargeback_minor' => $chargebacks,
            'unresolved_chargeback_minor' => $unresolvedLegacy,
            'consumed_minor' => $consumed,
            'reserved_minor' => $reserved,
            'remaining_minor' => max(0, $available),
            'over_refund_minor' => max(0, $consumed - $settled),
        );
    }

    /** Refundable balance including accepted refunds, accepted chargebacks and outstanding reservations. */
    public function remainingMinor(int $obligationId): int {
        return $this->refundBalance($obligationId)['remaining_minor'];
    }

    /** Accepted refund and chargeback exposure beyond the settled amount, never floored away. */
    public function overRefundMinor(int $obligationId): int {
        return $this->refundBalance($obligationId)['over_refund_minor'];
    }

    private function recordOverRefundException(object $offer, object $obligation, object $purchase, array $balance): void {
        try {
            $this->exceptions->recordAfterFailure(array(
                'reason_code' => RefundEvidencePolicy::OVER_REFUND_REASON,
                'severity' => 'error',
                'summary' => 'Accepted refund evidence exceeds the settled amount for this obligation',
                'student_id' => (int) $offer->beneficiary_student_id,
                'teacher_id' => (int) $offer->teacher_id,
                'offer_id' => (int) $offer->id,
                'purchase_id' => (int) $purchase->id,
                'obligation_id' => (int) $obligation->id,
                'fingerprint_value' => 'manual_refund:obligation:' . (int) $obligation->id,
            ));
        } catch (\Throwable) {
            // The refund is refused regardless; a failed exception write must not turn a controlled
            // refusal into a fatal, but the refusal itself stays visible to the operator.
        }
    }

    /** Sum of accepted refund evidence for one obligation. */
    public function refundedMinor(int $obligationId): int {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount_minor),0) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund' AND processing_state='accepted'",
            $obligationId
        ));
    }

    private function recordUnresolvedChargebackException(object $offer, object $obligation, object $purchase, array $balance): void {
        try {
            $this->exceptions->recordAfterFailure(array(
                'reason_code' => 'legacy_chargeback_state_unresolved',
                'severity' => 'error',
                'summary' => 'A legacy accepted chargeback row has no authoritative lifecycle marker; manual refunds are blocked until finance reviews its state',
                'student_id' => (int) $offer->beneficiary_student_id,
                'teacher_id' => (int) $offer->teacher_id,
                'offer_id' => (int) $offer->id,
                'purchase_id' => (int) $purchase->id,
                'obligation_id' => (int) $obligation->id,
                'fingerprint_value' => 'manual_refund:legacy_chargeback:obligation:' . (int) $obligation->id,
            ));
        } catch (\Throwable) {
        }
    }

    /** Sum of accepted chargeback evidence for one obligation. */
    public function chargebackMinor(int $obligationId): int {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount_minor),0) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='chargeback' AND processing_state='accepted' AND reason_code IN ('".RefundEvidencePolicy::CHARGEBACK_ACCEPTED_REASON."','".RefundEvidencePolicy::OVER_CHARGEBACK_REASON."')",
            $obligationId
        ));
    }

    /** Legacy accepted chargeback rows without authoritative lifecycle marker (blocked for review). */
    public function legacyChargebackMinor(int $obligationId): int {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount_minor),0) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='chargeback' AND processing_state='accepted' AND (reason_code IS NULL OR reason_code='')",
            $obligationId
        ));
    }

    /** Completed refunds plus accepted/legacy chargebacks: the consumed refundable exposure. */
    public function consumedMinor(int $obligationId): int {
        return $this->refundedMinor($obligationId) + $this->chargebackMinor($obligationId) + $this->legacyChargebackMinor($obligationId);
    }

    /** @return list<object> */
    public function reservations(int $limit = 100): array {
        FinanceSupport::requireCapability(self::VIEW_CAPABILITY);
        return $this->reservations->recent($limit);
    }

    /**
     * Release a reservation that never produced accepted evidence. This never deletes evidence or
     * changes a review. It is the explicit recovery path for an interrupted pre-evidence attempt.
     *
     * The state, the `evidence_id` column and the accepted evidence row are checked under the one
     * reservation lock, so a concurrent ingest or a crash between ingest and `evidence_recorded`
     * cannot be released away. A replay of the same release converges on the recorded outcome. When
     * accepted evidence exists, the reservation is recovered into its review state (or, for a
     * reservation released before this guard existed, only the review is recovered) and the release
     * is refused, so no accepted refund is ever left without a visible review case.
     */
    public function release(int $reservationId, string $reasonCode, string $commandKey): array {
        FinanceSupport::requireCapability(self::MANAGE_CAPABILITY);
        $reasonCode = trim($reasonCode);
        if (!in_array($reasonCode, self::RELEASE_REASON_CODES, true)) throw new \InvalidArgumentException('manual_refund_release_reason_invalid');
        $commandKey = trim($commandKey);
        if ($commandKey === '') throw new \InvalidArgumentException('manual_refund_command_required');
        $this->reservations->begin();
        try {
            $reservation = $this->reservations->find($reservationId, true);
            if (!$reservation) throw new \InvalidArgumentException('manual_refund_reservation_required');
            $state = (string) $reservation->state;
            if ($state === 'released' && (string) $reservation->failure_reason_code !== $reasonCode) {
                // A different reason would rewrite why the balance was freed.
                throw new \InvalidArgumentException('manual_refund_reservation_not_releasable');
            }
            $accepted = $this->acceptedRefundEvidence($reservation);
            if ($accepted !== null) {
                // Accepted refund evidence is durable and already counted in the refunded total. The
                // reservation can be `reserved` only because the evidence-recorded transition never
                // ran. Releasing now would orphan that evidence with no review case, so the evidence
                // is recovered into an alerted review first and a live reservation is refused.
                $this->reservations->rollback();
                try {
                    $this->recoverAcceptedEvidence($reservation, $accepted);
                } catch (\Throwable $error) {
                    do_action('dzn_manual_refund_evidence_review_failed', $reservationId, (int) $accepted->id, get_class($error));
                    throw new \InvalidArgumentException('manual_refund_evidence_review_failed');
                }
                if ($state !== 'released') throw new \InvalidArgumentException('manual_refund_evidence_already_accepted');
                // A reservation released before this guard existed is not re-released: its accepted
                // evidence is now in review and the recorded release stays exactly as it was.
                return array('reservation_id' => $reservationId, 'state' => 'released', 'reason_code' => $reasonCode, 'idempotent' => true, 'recovered' => true);
            }
            if ($state === 'released') {
                // A replay of the recorded release has no financial effect.
                $this->reservations->commit();
                return array('reservation_id' => $reservationId, 'state' => 'released', 'reason_code' => $reasonCode, 'idempotent' => true, 'recovered' => false);
            }
            if ($state !== 'reserved' || $reservation->evidence_id !== null) {
                throw new \InvalidArgumentException('manual_refund_reservation_not_releasable');
            }
            $now = gmdate('Y-m-d H:i:s');
            $actor = FinanceSupport::actor();
            $this->reservations->update($reservationId, (int) $reservation->reservation_version, array(
                'state' => 'released', 'failure_reason_code' => $reasonCode, 'updated_at' => $now, 'updated_by' => $actor,
            ));
            $this->reservations->insertEvent(array(
                'uid' => Identifier::uid(), 'reservation_id' => $reservationId,
                'event_sequence' => $this->reservations->nextEventSequence($reservationId),
                'event_type' => 'released', 'from_state' => 'reserved', 'to_state' => 'released',
                'reason_code' => $reasonCode, 'evidence_id' => null, 'refund_review_id' => null,
                'occurred_at' => $now, 'recorded_at' => $now, 'recorded_by' => $actor,
            ));
            $this->reservations->commit();
            return array('reservation_id' => $reservationId, 'state' => 'released', 'reason_code' => $reasonCode, 'idempotent' => false, 'recovered' => false);
        } catch (\Throwable $error) {
            $this->reservations->rollback();
            throw $error;
        }
    }

    /**
     * The accepted refund evidence this reservation itself would have produced, if it exists.
     *
     * The provider reference is derived from the reservation uid and is therefore deterministic even
     * when the reservation never recorded an `evidence_id`. The lookup never guesses: evidence for a
     * different obligation, kind or processing state is not this reservation's accepted refund.
     */
    private function acceptedRefundEvidence(object $reservation): ?object {
        $digest = CommercialIdempotency::providerReference(self::PROVIDER_KEY, self::evidenceProviderReference($reservation));
        $evidence = $this->payments->evidenceByProviderReference(self::PROVIDER_KEY, $digest, true);
        if (!$evidence) return null;
        if ((int) $evidence->obligation_id !== (int) $reservation->obligation_id) return null;
        if ((string) $evidence->evidence_kind !== 'refund' || (string) $evidence->processing_state !== 'accepted') return null;
        return $evidence;
    }

    /**
     * Recover a reservation whose accepted evidence was committed before the review transition.
     *
     * The review case is created through the existing RefundReviewService authority, which records it
     * *for review*: the case owns its `review_required` history and its REFUND_REVIEW_REQUIRED intent
     * from the moment it exists, and the refund notification producer is fired with it. A case an
     * earlier build left `open` is still routed here. The reservation then records `review_open` with
     * the evidence and review ids, so the append-only history shows why it left `reserved`. Every step
     * is idempotent on the reservation uid.
     */
    private function recoverAcceptedEvidence(object $reservation, object $evidence): void {
        $evidenceId = (int) $evidence->id;
        $review = $this->reviews->existingForEvidence($evidenceId);
        if ($review === null) {
            try {
                $review = $this->reviews->recordRefundEvidence($this->reviewInput($reservation, $evidence), 'manual-refund-review:' . (string) $reservation->uid);
            } catch (\Throwable $error) {
                $review = $this->reviews->existingForEvidence($evidenceId);
                if ($review === null) throw $error;
            }
        }
        $reviewId = (int) ($review['refund_review_id'] ?? 0);
        if ($reviewId < 1) throw new \RuntimeException('manual_refund_evidence_required');
        if ((string) ($review['state'] ?? '') === 'open') $review = $this->routeReview(self::reviewRouteReference($reservation), $reviewId);
        if ((string) $reservation->state === 'reserved') {
            $this->transition($reservation, 'review_open', 'refund_evidence_already_accepted', $evidenceId, $reviewId);
        }
    }

    private function reserve(object $offer, object $obligation, object $purchase, object $settlement, array $input, string $currency, string $requestKeyDigest, string $evidenceKeyDigest, string $refundedOn, string $note): object {
        $this->reservations->begin();
        try {
            $existing = $this->reservations->byRequestKey($requestKeyDigest, true)
                ?: $this->reservations->byEvidenceKey($evidenceKeyDigest, true);
            if ($existing) {
                $this->assertExistingRequest($existing, $obligation, $currency, $input, $evidenceKeyDigest, $refundedOn, $note, (string) $offer->uid, (int) $obligation->obligation_sequence);
                $this->reservations->commit();
                return $existing;
            }
            $actor = FinanceSupport::actor();
            // The account root is the canonical per-Student serialisation root. Holding it across the
            // balance read and reservation insert makes two concurrent refunds atomic, without wrapping
            // CommercialPaymentService or RefundReviewService (both commit their own transactions).
            $this->authority->lockAccountRoot((int) $purchase->beneficiary_student_id, $actor);
            if ($this->legacyChargebackMinor((int) $obligation->id) > 0) {
                throw new \InvalidArgumentException('manual_refund_unresolved_chargeback_review_required');
            }
            $settledMinor = (int) $settlement->amount_minor;
            $remaining = max(0, $settledMinor - $this->consumedMinor((int) $obligation->id) - $this->reservations->sumReserved((int) $obligation->id));
            $amount = $this->requestedAmount($input, $currency, $remaining);
            if ($amount < 1) throw new \InvalidArgumentException('manual_refund_amount_required');
            if ($amount > $remaining) throw new \InvalidArgumentException('manual_refund_exceeds_remaining');
            $payloadDigest = $this->payloadDigest((string) $offer->uid, (int) $obligation->obligation_sequence, $amount, $currency, $evidenceKeyDigest, $refundedOn, $note);
            $payloadExisting = $this->reservations->byPayload($payloadDigest, true);
            if ($payloadExisting) {
                $this->reservations->commit();
                return $payloadExisting;
            }
            $now = gmdate('Y-m-d H:i:s');
            $id = $this->reservations->insert(array(
                'uid' => Identifier::uid(), 'request_key_digest' => $requestKeyDigest, 'evidence_key_digest' => $evidenceKeyDigest,
                'payload_digest' => $payloadDigest, 'student_id' => (int) $purchase->beneficiary_student_id,
                'purchase_id' => (int) $purchase->id, 'offer_id' => (int) $offer->id, 'obligation_id' => (int) $obligation->id,
                'amount_minor' => $amount, 'currency' => $currency, 'refunded_on' => $refundedOn, 'note' => $note === '' ? null : $note, 'state' => 'reserved',
                'evidence_id' => null, 'refund_review_id' => null, 'failure_reason_code' => null,
                'reservation_version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $actor, 'updated_by' => $actor,
            ));
            $this->reservations->insertEvent(array(
                'uid' => Identifier::uid(), 'reservation_id' => $id, 'event_sequence' => 1,
                'event_type' => 'reserved', 'from_state' => null, 'to_state' => 'reserved', 'reason_code' => 'reserved',
                'evidence_id' => null, 'refund_review_id' => null, 'occurred_at' => $now, 'recorded_at' => $now, 'recorded_by' => $actor,
            ));
            $this->reservations->commit();
            $reservation = $this->reservations->find($id);
            if (!$reservation) throw new \RuntimeException('manual_refund_reservation_required');
            return $reservation;
        } catch (\Throwable $error) {
            $this->reservations->rollback();
            if ($error instanceof \InvalidArgumentException && $error->getMessage() === 'manual_refund_unresolved_chargeback_review_required') {
                $this->recordUnresolvedChargebackException($offer, $obligation, $purchase, $this->refundBalance((int) $obligation->id));
            }
            $existing = $this->reservations->byRequestKey($requestKeyDigest)
                ?: $this->reservations->byEvidenceKey($evidenceKeyDigest);
            if ($existing) {
                $this->assertExistingRequest($existing, $obligation, $currency, $input, $evidenceKeyDigest, $refundedOn, $note, (string) $offer->uid, (int) $obligation->obligation_sequence);
                return $existing;
            }
            throw $error;
        }
    }

    private function continueReservation(object $reservation): array {
        $state = (string) $reservation->state;
        if (in_array($state, array('review_open', 'completed'), true)) {
            return $this->resultFromReservation($reservation, true, false);
        }
        if (in_array($state, array('failed', 'evidence_failed'), true)) throw new \InvalidArgumentException((string) ($reservation->failure_reason_code ?: 'manual_refund_failed'));
        if ($state === 'released') throw new \InvalidArgumentException('manual_refund_reservation_released');

        if ($state === 'evidence_recorded' && $reservation->evidence_id !== null) {
            return $this->finalizeReview($reservation);
        }
        if ($state !== 'reserved') throw new \RuntimeException('manual_refund_reservation_state_invalid');

        $evidence = (new CommercialPaymentService($this->authority, $this->payments))->ingest(array(
            'provider_key' => self::PROVIDER_KEY,
            'provider_reference' => self::evidenceProviderReference($reservation),
            'evidence_kind' => 'refund',
            'amount_minor' => (int) $reservation->amount_minor,
            'currency' => (string) $reservation->currency,
            'obligation_reference' => $this->obligationReference($reservation),
            'provider_occurred_at' => (string) $reservation->refunded_on,
            'provider_mode' => 'manual',
            'evidence_channel' => 'staff_record',
            'evidence_reference' => 'refund-reservation:' . (string) $reservation->uid,
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'manual-refund-evidence:' . (string) $reservation->uid);
        if ((string) ($evidence['processing_state'] ?? '') !== 'accepted' || (int) ($evidence['evidence_id'] ?? 0) < 1) {
            $reason = (string) ($evidence['reason_code'] ?? 'manual_refund_not_accepted');
            $refusal = in_array($reason, array(RefundEvidencePolicy::OVER_REFUND_REASON, RefundEvidencePolicy::OVER_CHARGEBACK_REASON), true)
                ? 'manual_refund_over_refund_detected'
                : ($reason === 'legacy_chargeback_state_unresolved' ? 'manual_refund_unresolved_chargeback_review_required' : $reason);
            $this->transition($reservation, 'evidence_failed', $reason, null, null);
            throw new \InvalidArgumentException($refusal);
        }
        $reservation = $this->transition($reservation, 'evidence_recorded', null, (int) $evidence['evidence_id'], null);
        return $this->finalizeReview($reservation);
    }

    private function finalizeReview(object $reservation): array {
        if ($reservation->evidence_id === null) throw new \RuntimeException('manual_refund_evidence_required');
        $evidenceId = (int) $reservation->evidence_id;
        do_action('dzn_manual_refund_before_review', (int) $reservation->id, $evidenceId);
        try {
            $review = $this->reviews->recordRefundEvidence($this->reviewInput($reservation), 'manual-refund-review:' . (string) $reservation->uid);
        } catch (\Throwable $error) {
            $existing = $this->reviews->existingForEvidence($evidenceId);
            if ($existing === null) throw $error;
            $review = $existing;
        }
        $reviewId = (int) ($review['refund_review_id'] ?? 0);
        // `record_refund_evidence` records the case for review and publishes REFUND_REVIEW_REQUIRED
        // with it. This still routes a case an earlier build left `open`, so its alert is published
        // exactly once through the idempotent intent.
        if ($reviewId > 0 && (string) ($review['state'] ?? '') === 'open') {
            $review = $this->routeReview(self::reviewRouteReference($reservation), $reviewId);
        }
        $reservation = $this->transition($reservation, 'review_open', null, $evidenceId, $reviewId);
        return $this->resultFromReservation($reservation, false, true);
    }

    /** The deterministic provider reference one reservation's refund evidence is ingested under. */
    private static function evidenceProviderReference(object $reservation): string {
        return self::PROVIDER_KEY . ':refund:' . (string) $reservation->uid;
    }

    /** The stable evidence reference a manual review case is routed under, so a retry converges. */
    private static function reviewRouteReference(object $reservation): string {
        return 'refund-reservation-review:' . (string) $reservation->uid;
    }

    /**
     * The review-case payload for one reservation.
     *
     * The amount, currency and evidence identity are adopted from the accepted evidence when the
     * caller has it, exactly as RefundReviewService adopts them, so a recovery can never assert a
     * refund sum the recorded evidence does not carry.
     */
    private function reviewInput(object $reservation, ?object $evidence = null): array {
        $amount = $evidence !== null && $evidence->amount_minor !== null ? (int) $evidence->amount_minor : (int) $reservation->amount_minor;
        $currency = $evidence !== null && (string) $evidence->currency !== '' ? (string) $evidence->currency : (string) $reservation->currency;
        return array(
            'purchase_id' => (int) $reservation->purchase_id,
            'obligation_id' => (int) $reservation->obligation_id,
            'evidence_id' => $evidence !== null ? (int) $evidence->id : (int) $reservation->evidence_id,
            'kind' => 'refund',
            'amount_minor' => $amount,
            'currency' => $currency,
            'note' => $reservation->note === null ? '' : (string) $reservation->note,
            'evidence_channel' => 'staff_record',
            'evidence_reference' => 'refund-reservation:' . (string) $reservation->uid,
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        );
    }

    /** Route one recorded review case to `review_required` through the existing R2 authority. */
    private function routeReview(string $reference, int $reviewId): array {
        return $this->reviews->routeForReview($reviewId, array(
            'evidence_channel' => 'staff_record',
            'evidence_reference' => $reference,
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), 'manual-refund-review-route:' . $reference);
    }

    private function transition(object $reservation, string $toState, ?string $reason, ?int $evidenceId, ?int $reviewId): object {
        $this->reservations->begin();
        try {
            $current = $this->reservations->find((int) $reservation->id, true);
            if (!$current) throw new \RuntimeException('manual_refund_reservation_required');
            if ((string) $current->state === $toState) {
                $this->reservations->commit();
                return $current;
            }
            $now = gmdate('Y-m-d H:i:s');
            $actor = FinanceSupport::actor();
            $changes = array('state' => $toState, 'updated_at' => $now, 'updated_by' => $actor);
            if ($evidenceId !== null) $changes['evidence_id'] = $evidenceId;
            if ($reviewId !== null) $changes['refund_review_id'] = $reviewId;
            if ($reason !== null) $changes['failure_reason_code'] = $reason;
            $this->reservations->update((int) $current->id, (int) $current->reservation_version, $changes);
            $this->reservations->insertEvent(array(
                'uid' => Identifier::uid(), 'reservation_id' => (int) $current->id,
                'event_sequence' => $this->reservations->nextEventSequence((int) $current->id),
                'event_type' => $toState, 'from_state' => (string) $current->state, 'to_state' => $toState,
                'reason_code' => $reason ?? $toState, 'evidence_id' => $evidenceId, 'refund_review_id' => $reviewId,
                'occurred_at' => $now, 'recorded_at' => $now, 'recorded_by' => $actor,
            ));
            $this->reservations->commit();
            $fresh = $this->reservations->find((int) $current->id);
            if (!$fresh) throw new \RuntimeException('manual_refund_reservation_required');
            return $fresh;
        } catch (\Throwable $error) {
            $this->reservations->rollback();
            throw $error;
        }
    }

    private function resultFromReservation(object $reservation, bool $idempotent, bool $recovered): array {
        $remaining = $this->remainingMinor((int) $reservation->obligation_id);
        return array(
            'reservation_id' => (int) $reservation->id,
            'reservation_uid' => (string) $reservation->uid,
            'evidence_id' => $reservation->evidence_id === null ? null : (int) $reservation->evidence_id,
            'refund_review_id' => $reservation->refund_review_id === null ? null : (int) $reservation->refund_review_id,
            'state' => (string) $reservation->state,
            'amount_minor' => (int) $reservation->amount_minor,
            'currency' => (string) $reservation->currency,
            'remaining_minor' => $remaining,
            'idempotent' => $idempotent,
            'recovered' => $recovered,
        );
    }

    private function assertExistingRequest(object $reservation, object $obligation, string $currency, array $input, string $evidenceKeyDigest, string $refundedOn, string $note, string $offerUid, int $sequence): void {
        if ((int) $reservation->obligation_id !== (int) $obligation->id || (string) $reservation->currency !== $currency || (string) $reservation->evidence_key_digest !== $evidenceKeyDigest) {
            throw new \InvalidArgumentException('manual_refund_request_conflict');
        }
        $amountInput = trim((string) ($input['amount'] ?? ''));
        if ($amountInput !== '' && PricingMoney::toMinor($amountInput, $currency) !== (int) $reservation->amount_minor) {
            throw new \InvalidArgumentException('manual_refund_request_conflict');
        }
        $payload = $this->payloadDigest($offerUid, $sequence, (int) $reservation->amount_minor, $currency, $evidenceKeyDigest, $refundedOn, $note);
        if (!hash_equals((string) $reservation->payload_digest, $payload)) {
            throw new \InvalidArgumentException('manual_refund_request_conflict');
        }
    }

    private function payloadDigest(string $offerUid, int $sequence, int $amountMinor, string $currency, string $evidenceKeyDigest, string $refundedOn, string $note): string {
        return CommercialIdempotency::payload(array(
            'domain' => 'manual_refund_v1', 'offer_uid' => $offerUid, 'obligation_sequence' => $sequence,
            'amount_minor' => $amountMinor, 'currency' => $currency, 'evidence_key_digest' => $evidenceKeyDigest,
            'refunded_on' => $refundedOn, 'note_digest' => hash('sha256', 'manual_refund_note:' . $note),
        ));
    }

    private function requestedAmount(array $input, string $currency, int $remaining): int {
        $value = trim((string) ($input['amount'] ?? ''));
        return $value === '' ? $remaining : PricingMoney::toMinor($value, $currency);
    }

    private function obligationReference(object $reservation): string {
        $offer = $this->authority->offer((int) $reservation->offer_id);
        $obligation = $this->authority->obligation((int) $reservation->obligation_id);
        if (!$offer || !$obligation) throw new \RuntimeException('manual_refund_obligation_required');
        return (string) $offer->uid . ':' . (int) $obligation->obligation_sequence;
    }

    private function legacyResult(object $command, object $purchase, object $obligation, array $input, string $commandKey, string $currency): array {
        $evidence = $this->payments->evidence((int) $command->result_id);
        if (!$evidence) throw new \RuntimeException('manual_refund_evidence_required');
        $review = $this->reviews->existingForEvidence((int) $evidence->id);
        if ($review === null) {
            try {
                $review = $this->reviews->recordRefundEvidence(array(
                    'purchase_id' => (int) $purchase->id, 'obligation_id' => (int) $obligation->id, 'evidence_id' => (int) $evidence->id,
                    'kind' => 'refund', 'amount_minor' => (int) $evidence->amount_minor, 'currency' => (string) $evidence->currency,
                    'note' => trim((string) ($input['note'] ?? '')), 'evidence_channel' => 'staff_record',
                    'evidence_reference' => 'refund-legacy:' . (string) $evidence->id, 'evidence_at' => gmdate('Y-m-d H:i:s'),
                ), $commandKey . ':review');
            } catch (\Throwable $error) {
                $review = $this->reviews->existingForEvidence((int) $evidence->id);
                if ($review === null) throw $error;
            }
        }
        $reviewId = (int) ($review['refund_review_id'] ?? 0);
        // The legacy recovery path must not leave an unnotified `open` case either.
        if ($reviewId > 0 && (string) ($review['state'] ?? '') === 'open') {
            $review = $this->routeReview('refund-legacy-review:' . (string) $evidence->uid, $reviewId);
        }
        return array('evidence_id' => (int) $evidence->id, 'refund_review_id' => (int) ($review['refund_review_id'] ?? 0), 'state' => (string) ($review['state'] ?? 'open'), 'amount_minor' => (int) $evidence->amount_minor, 'currency' => (string) $evidence->currency, 'remaining_minor' => $this->remainingMinor((int) $obligation->id), 'idempotent' => true);
    }

    private static function uid(string $value, string $field): string {
        $value = trim($value);
        if (preg_match('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/D', $value) !== 1) throw new \InvalidArgumentException('manual_refund_' . $field . '_invalid');
        return $value;
    }

    private static function sequence(mixed $value): int {
        if (is_int($value)) $sequence = $value;
        elseif (is_string($value) && preg_match('/^\d{1,3}$/D', trim($value)) === 1) $sequence = (int) trim($value);
        else throw new \InvalidArgumentException('manual_refund_obligation_sequence_invalid');
        if ($sequence < 1) throw new \InvalidArgumentException('manual_refund_obligation_sequence_invalid');
        return $sequence;
    }

    private static function evidenceReference(mixed $value): string {
        $reference = trim((string) $value);
        if ($reference === '' || strlen($reference) > 191 || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
            throw new \InvalidArgumentException('manual_refund_evidence_reference_required');
        }
        return $reference;
    }

    private static function occurredAt(mixed $value): string {
        $value = trim((string) $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) $value .= ' 00:00:00';
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1 || strtotime($value . ' UTC') === false) {
            throw new \InvalidArgumentException('manual_refund_date_invalid');
        }
        if ($value > gmdate('Y-m-d H:i:s')) throw new \InvalidArgumentException('manual_refund_date_invalid');
        return $value;
    }
}
