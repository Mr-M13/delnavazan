<?php
namespace Delnavazan\Platform\Core\Application\Finance\Intro;

use Delnavazan\Platform\Core\Application\BookingAllocationService;
use Delnavazan\Platform\Core\Application\ExceptionService;
use Delnavazan\Platform\Core\Application\PaymentProvenance;
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency;
use Delnavazan\Platform\Core\Infrastructure\Repository\BookingAllocationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\IntroPaymentRepository;
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Integrations\BookingCalendarProjectionService;

/**
 * Authoritative pre-introductory payment obligation.
 *
 * A paid introduction is accepted by the Teacher first. This service then records one
 * obligation for that booking/confirmation pair and waits for the existing verified Stripe
 * webhook. Free introductions never create a row here.
 */
final class IntroPaymentService {
    public const PROVIDER_KEY = 'stripe';
    /** Administrator-recorded offline evidence uses a distinct, non-Stripe provider key. */
    public const MANUAL_PROVIDER_KEY = 'manual';
    public const STATE_PENDING = 'pending';
    public const STATE_PAID = 'paid';
    public const STATE_FAILED = 'failed';
    public const STATE_EXPIRED = 'expired';
    public const STATE_REFUNDED = 'refunded';
    public const STATE_CANCELLED = 'cancelled';
    /** An unpaid acceptance never holds the slot past this horizon. */
    public const PAYMENT_DEADLINE_SECONDS = 604800;

    public function __construct(
        private ?IntroPaymentRepository $repository = null,
        private ?BookingCalendarProjectionService $projector = null,
        private ?\Closure $coordination = null,
        private ?\Closure $operatorException = null
    ) {
        $this->repository ??= new IntroPaymentRepository();
        $this->projector ??= new BookingCalendarProjectionService();
    }

    /**
     * `min(created_at + 7 days, class start)`, in UTC.
     *
     * The class start wins when it is sooner, so the payment gate can never
     * outlive the lesson it is paying for. A missing start keeps the seven-day
     * horizon; every production acceptance supplies the start.
     */
    public static function paymentDueAt(string $createdAt, ?string $startsAtUtc): string {
        $created = new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC'));
        $deadline = $created->modify('+' . self::PAYMENT_DEADLINE_SECONDS . ' seconds');
        $start = trim((string) $startsAtUtc);
        if ($start !== '') {
            try {
                $startAt = new \DateTimeImmutable($start, new \DateTimeZone('UTC'));
                if ($startAt < $deadline) $deadline = $startAt;
            } catch (\Throwable) {
            }
        }
        return $deadline->format('Y-m-d H:i:s');
    }

    /** @return array{obligation_id:int,uid:string,reference:string,state:string,amount_minor:int,currency:string,created:bool} */
    public function ensureObligation(array $context, string $rawKey, bool $withinTransaction = false): array {
        $bookingRequestId = (int) ($context['booking_request_id'] ?? 0);
        $confirmationId = (int) ($context['confirmation_id'] ?? 0);
        $studentId = (int) ($context['student_id'] ?? 0);
        $teacherId = (int) ($context['teacher_id'] ?? 0);
        $courseId = (int) ($context['course_id'] ?? 0);
        $region = strtoupper(trim((string) ($context['region_code'] ?? '')));
        $currency = strtoupper(trim((string) ($context['currency'] ?? '')));
        $amount = (int) ($context['amount_minor'] ?? 0);
        // The quote's source: the effective-dated price row that was selected, its declared
        // effective instant, the contact snapshot the country came from and when it was priced.
        $regionalPriceId = max(0, (int) ($context['regional_price_id'] ?? 0));
        $priceEffectiveFrom = trim((string) ($context['price_effective_from'] ?? ''));
        $contactSnapshotId = max(0, (int) ($context['contact_snapshot_id'] ?? 0));
        $pricedAt = trim((string) ($context['priced_at'] ?? ''));
        if ($bookingRequestId < 1 || $confirmationId < 1 || $studentId < 1 || $teacherId < 1 || $courseId < 1) throw new \InvalidArgumentException('intro_payment_context_required');
        if ($amount < 1 || preg_match('/^[A-Z]{3}$/D', $currency) !== 1 || $region === '') throw new \InvalidArgumentException('intro_payment_amount_required');
        $keyDigest = hash('sha256', 'dzn-intro-payment-obligation:' . trim($rawKey));
        // The payload binds the obligation to the exact price version it was quoted from, so the
        // recorded command can never be replayed against another selected version.
        $payloadDigest = hash('sha256', json_encode(array($bookingRequestId, $confirmationId, $studentId, $teacherId, $courseId, $region, $currency, $amount, $regionalPriceId, $priceEffectiveFrom, $contactSnapshotId)));
        $now = gmdate('Y-m-d H:i:s');
        $startsAtUtc = trim((string) ($context['starts_at_utc'] ?? ''));
        $paymentDueAt = self::paymentDueAt($now, $startsAtUtc);
        $actor = max(0, (int) get_current_user_id());
        if (!$withinTransaction) $this->repository->begin();
        try {
            if ($command = $this->repository->command($keyDigest)) {
                $obligation = $this->repository->obligation((int) $command->result_id);
                if (!$obligation) throw new \RuntimeException('intro_payment_obligation_required');
                if (!$withinTransaction) $this->repository->commit();
                return $this->shape($obligation, false);
            }
            $existing = $this->repository->obligationByBookingRequest($bookingRequestId, true);
            if ($existing) {
                // An accepted obligation's amount is authoritative. A price change after the fact —
                // including a backdated one — is refused here instead of silently re-pricing it.
                if ((int) $existing->amount_minor !== $amount || (string) $existing->currency !== $currency || (int) $existing->confirmation_id !== $confirmationId) {
                    throw new \InvalidArgumentException('intro_payment_conflict');
                }
                // A row created before the deadline migration still converges to the
                // same policy instead of staying pending forever.
                if ((string) $existing->state === self::STATE_PENDING && ($existing->payment_due_at === null || trim((string) $existing->payment_due_at) === '')) {
                    $this->repository->updateObligation((int) $existing->id, (int) $existing->version, array(
                        'payment_due_at' => self::paymentDueAt((string) $existing->created_at, $startsAtUtc),
                        'updated_at' => $now, 'updated_by' => $actor,
                    ));
                    $existing = $this->repository->obligation((int) $existing->id, true);
                    if (!$existing) throw new \RuntimeException('intro_payment_obligation_required');
                }
                if (!$withinTransaction) $this->repository->commit();
                return $this->shape($existing, false);
            }
            $uid = Identifier::uid();
            $reference = 'DZN-INTRO-' . $uid;
            $digest = hash('sha256', 'dzn-intro-payment:' . $reference);
            $id = $this->repository->insertObligation(array(
                'uid' => $uid, 'reference_code' => $reference, 'reference_digest' => $digest,
                'booking_request_id' => $bookingRequestId, 'confirmation_id' => $confirmationId,
                'student_id' => $studentId, 'teacher_id' => $teacherId, 'course_id' => $courseId,
                'region_code' => $region, 'currency' => $currency, 'amount_minor' => $amount,
                'state' => self::STATE_PENDING, 'provider_key' => self::PROVIDER_KEY, 'provider_mode' => PaymentProvenance::UNKNOWN,
                'paid_at' => null, 'failed_at' => null, 'refunded_at' => null, 'failure_reason_code' => null,
                'payment_due_at' => $paymentDueAt,
                'version' => 1, 'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor,
            ));
            $this->repository->insertCommand(array(
                'uid' => Identifier::uid(), 'command_domain' => 'intro_payment_v1', 'operation' => 'ensure_obligation',
                'command_key_digest' => $keyDigest, 'command_payload_digest' => $payloadDigest,
                'intro_obligation_id' => $id, 'result_state' => self::STATE_PENDING, 'result_id' => $id,
                'created_at' => $now, 'created_by' => $actor,
            ));
            $this->recordPricingSource($uid, $id, array(
                'booking_request_id' => $bookingRequestId, 'confirmation_id' => $confirmationId,
                'region_code' => $region, 'currency' => $currency, 'amount_minor' => $amount,
                'regional_price_id' => $regionalPriceId, 'price_effective_from' => $priceEffectiveFrom === '' ? null : $priceEffectiveFrom,
                'contact_snapshot_id' => $contactSnapshotId, 'priced_at' => $pricedAt === '' ? $now : $pricedAt,
            ), $now);
            $obligation = $this->repository->obligation($id);
            if (!$obligation) throw new \RuntimeException('intro_payment_obligation_required');
            if (!$withinTransaction) $this->repository->commit();
            return $this->shape($obligation, true);
        } catch (\Throwable $error) {
            if (!$withinTransaction) $this->repository->rollback();
            throw $error;
        }
    }

    public function obligationByUid(string $uid): ?object {
        if (preg_match('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/D', $uid) !== 1) return null;
        return $this->repository->obligationByUid($uid);
    }

    public function referenceDigest(string $reference): string {
        return hash('sha256', 'dzn-intro-payment:' . trim($reference));
    }

    public function isIntroReference(string $reference): bool {
        return preg_match('/^DZN-INTRO-[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/D', trim($reference)) === 1;
    }

    /**
     * Record one verified Stripe event. Signature, account binding and duplicate event identity
     * have already been proved by the existing webhook intake.
     *
     * A refund carries its own provider refund identity (`refund_reference`). When it is supplied it
     * replaces the event id as the recorded identity, so the `charge.refunded`, `refund.created` and
     * `refund.updated` deliveries of one refund converge instead of counting the same money twice.
     *
     * @return array{accepted:bool,reason:?string,obligation_id:int,idempotent:bool}
     */
    public function recordProviderEvent(array $event): array {
        $reference = trim((string) ($event['reference'] ?? ''));
        $provider = strtolower(trim((string) ($event['provider_key'] ?? '')));
        $providerMode = PaymentProvenance::providerMode((string) ($event['provider_mode'] ?? ''));
        $eventReference = trim((string) ($event['event_reference'] ?? ''));
        $kind = (string) ($event['event_kind'] ?? '');
        $amount = $event['amount_minor'] === null ? null : (int) $event['amount_minor'];
        $currency = $event['currency'] === null ? null : strtoupper(trim((string) $event['currency']));
        $occurredAt = isset($event['provider_occurred_at']) && is_string($event['provider_occurred_at']) ? $event['provider_occurred_at'] : null;
        $refundReference = isset($event['refund_reference']) && is_string($event['refund_reference']) ? trim($event['refund_reference']) : '';
        $disputeReference = '';
        if (preg_match('/^dp_[A-Za-z0-9]+$/D', $refundReference) === 1) $disputeReference = $refundReference;
        // Only a real Stripe refund identity may replace the event identity. Any other shape keeps
        // the event id, which is unique on its own, instead of inventing a refund key.
        if (preg_match('/^re_[A-Za-z0-9]+$/D', $refundReference) !== 1) $refundReference = '';
        $transitionAt = isset($event['provider_transition_at']) && is_string($event['provider_transition_at']) && trim($event['provider_transition_at']) !== ''
            ? trim($event['provider_transition_at']) : null;
        if (!$this->isIntroReference($reference)) throw new \InvalidArgumentException('intro_payment_obligation_required');
        if ($provider !== self::PROVIDER_KEY || preg_match('/^evt_[A-Za-z0-9]+$/D', $eventReference) !== 1) throw new \InvalidArgumentException('intro_payment_provider_event_required');
        $lifecycleKinds = array('refund_pending', 'refund_failed', 'chargeback_pending', 'chargeback_recorded', 'chargeback_reversed');
        if (!in_array($kind, array_merge(array('payment_succeeded', 'payment_failed', 'refund_recorded'), $lifecycleKinds), true)) throw new \InvalidArgumentException('intro_payment_event_not_supported');
        $digest = $this->referenceDigest($reference);
        // One refund object is one money fact: its own identity outranks the delivery event identity.
        // Chargeback lifecycle rows carry the dispute identity in a deterministic prefix of the
        // event digest (the remaining suffix keeps each transition event unique), so exposure is
        // evaluated per dispute instead of summing independent deliveries.
        $lifecycle = in_array($kind, $lifecycleKinds, true);
        $disputeLifecycle = in_array($kind, array('chargeback_pending', 'chargeback_recorded', 'chargeback_reversed'), true);
        $disputePrefix = '';
        if ($disputeLifecycle && $disputeReference !== '') {
            $disputePrefix = substr(PaymentExecutionIdempotency::eventReference('intro_dispute:' . $provider . ':' . $disputeReference), 0, 32);
            $eventDigest = $disputePrefix . substr(PaymentExecutionIdempotency::eventReference($eventReference), 0, 32);
        } else {
            $eventDigest = PaymentExecutionIdempotency::eventReference($kind === 'refund_recorded' && $refundReference !== '' ? $refundReference : $eventReference);
        }
        $now = gmdate('Y-m-d H:i:s');
        $actor = max(0, (int) get_current_user_id());
        $dispatch = null;
        $deferredRefundRejections = array();
        $this->repository->begin();
        try {
            $obligation = $this->repository->obligationByReference($digest, true);
            if (!$obligation) throw new \InvalidArgumentException('intro_payment_obligation_required');
            $existing = $this->repository->eventFor($provider, $eventDigest);
            if ($existing) {
                $recordedMode = (string) ($existing->provider_mode ?? PaymentProvenance::UNKNOWN);
                if ($recordedMode !== PaymentProvenance::UNKNOWN && $recordedMode !== $providerMode) throw new \InvalidArgumentException('intro_payment_conflict');
                $retryDispatch = ($kind === 'payment_succeeded' && (string) $existing->result_state === 'accepted' && (string) $obligation->state === self::STATE_PAID) ? (int) $obligation->confirmation_id : null;
                $retryRejectedRefunds = ($kind === 'payment_succeeded' && (string) $existing->result_state === 'accepted');
                $this->repository->commit();
                if ($retryDispatch !== null) $this->confirmPaidBooking($retryDispatch);
                if ($retryRejectedRefunds) {
                    // A deferred refund rejected during reconciliation is committed beside the
                    // payment event; if its exception write failed, provider redelivery retries
                    // every rejected reconciliation row and not only the first one, even after a
                    // later accepted refund has moved the obligation from paid to refunded.
                    $this->retryRejectedRefundReconciliationExceptions((int) $obligation->id);
                }
                if ($lifecycle && in_array((string) $existing->result_state, array('observed', 'accepted'), true)) $this->recordLifecycleProviderEvent($obligation, $kind);
                if ((string) $existing->result_state === 'deferred') $this->recordDeferredRefundException($obligation, $existing);
                // A webhook retry re-records the fingerprinted operational exception so a
                // transient exception-write failure cannot hide the captured payment.
                if ((string) $existing->result_state === 'rejected') {
                    $this->recordRejectedProviderEvent($obligation, $kind, (string) $existing->reason_code, $existing->amount_minor === null ? null : (int) $existing->amount_minor, $existing->currency === null ? null : (string) $existing->currency);
                }
                return array('accepted' => in_array((string) $existing->result_state, array('accepted', 'observed', 'deferred'), true), 'reason' => $existing->reason_code === null ? null : (string) $existing->reason_code, 'obligation_id' => (int) $obligation->id, 'idempotent' => true);
            }
            if ($lifecycle) {
                // A verified refund/dispute lifecycle observation is durably recorded without
                // changing money state or booking state: only a succeeded refund or accepted
                // chargeback evidence may drive a financial consequence, and those remain explicit.
                $lifecycleReason = null;
                $storedOccurredAt = $disputeLifecycle ? ($transitionAt ?? $occurredAt ?? $now) : $occurredAt;
                if ($disputeLifecycle) {
                    if ($disputeReference === '' || $transitionAt === null) {
                        $lifecycleReason = 'intro_payment_provider_event_required';
                    } elseif ($amount === null || $amount < 1 || $currency === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
                        $lifecycleReason = 'intro_payment_amount_required';
                    } elseif (strtoupper((string) $obligation->currency) !== $currency) {
                        $lifecycleReason = 'intro_payment_currency_mismatch';
                    } elseif ($amount > (int) $obligation->amount_minor) {
                        $lifecycleReason = 'intro_payment_amount_mismatch';
                    } elseif ($disputePrefix !== '') {
                        // Every accepted/observed transition of one dispute must keep the same amount
                        // and currency. Rejected observations never constrain a later valid fact.
                        foreach ($this->repository->eventsFor((int) $obligation->id) as $prior) {
                            if (!in_array((string) $prior->result_state, array('accepted', 'observed'), true)) continue;
                            if (!in_array((string) $prior->event_kind, array('chargeback_recorded', 'chargeback_reversed'), true)) continue;
                            if (substr((string) $prior->provider_event_reference_digest, 0, 32) !== $disputePrefix) continue;
                            if ($prior->currency !== null && strtoupper((string) $prior->currency) !== $currency) { $lifecycleReason = 'intro_payment_currency_mismatch'; break; }
                        }
                    }
                }
                $acceptedLifecycle = $lifecycleReason === null && in_array($kind, array('chargeback_recorded', 'chargeback_reversed'), true);
                $terminalContradiction = false;
                if ($acceptedLifecycle && $disputePrefix !== '') {
                    foreach ($this->repository->eventsFor((int) $obligation->id) as $prior) {
                        if ((string) $prior->result_state !== 'accepted') continue;
                        if (!in_array((string) $prior->event_kind, array('chargeback_recorded', 'chargeback_reversed'), true)) continue;
                        if (substr((string) $prior->provider_event_reference_digest, 0, 32) !== $disputePrefix) continue;
                        if ((string) $prior->provider_occurred_at === $storedOccurredAt && (string) $prior->event_kind !== $kind) { $terminalContradiction = true; break; }
                        if ($prior->amount_minor !== null && (int) $prior->amount_minor !== $amount) { $terminalContradiction = true; break; }
                    }
                }
                $resultState = $lifecycleReason !== null ? 'rejected' : ($acceptedLifecycle ? 'accepted' : 'observed');
                $this->repository->insertEvent(array(
                    'uid' => Identifier::uid(), 'intro_obligation_id' => (int) $obligation->id,
                    'provider_key' => $provider, 'provider_mode' => $providerMode, 'provider_event_reference_digest' => $eventDigest,
                    'event_kind' => $kind, 'amount_minor' => $amount, 'currency' => $currency,
                    'provider_occurred_at' => $storedOccurredAt, 'result_state' => $resultState, 'reason_code' => $lifecycleReason ?? $kind,
                    'recorded_at' => $now, 'created_at' => $now,
                ));
                $this->repository->commit();
                if ($lifecycleReason !== null) {
                    $this->recordRejectedProviderEvent($obligation, $kind, $lifecycleReason, $amount, $currency);
                    return array('accepted' => false, 'reason' => $lifecycleReason, 'obligation_id' => (int) $obligation->id, 'idempotent' => false);
                }
                $this->recordLifecycleProviderEvent($obligation, $kind);
                if ($terminalContradiction) $this->recordChargebackContradiction($obligation, (string) $storedOccurredAt);
                return array('accepted' => true, 'reason' => null, 'obligation_id' => (int) $obligation->id, 'idempotent' => false);
            }
            $reason = null;
            $deferRefund = false;
            // A captured event must carry a usable amount and currency before it can be compared
            // with the obligation. A failed event carries no money, so only its state is checked.
            if ($kind === 'payment_succeeded' || $kind === 'refund_recorded') {
                if ($amount === null || $amount < 1 || $currency === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
                    $reason = 'intro_payment_amount_required';
                } elseif ($kind === 'payment_succeeded' && (int) $obligation->amount_minor !== $amount) {
                    $reason = 'intro_payment_amount_mismatch';
                } elseif ($kind === 'refund_recorded' && $amount > (int) $obligation->amount_minor - (int) ($obligation->refunded_amount_minor ?? 0) - $this->introChargebackExposure((int) $obligation->id)) {
                    // The cumulative refunded amount plus accepted chargeback exposure can never exceed the captured amount.
                    $reason = 'intro_payment_refund_exceeds_amount';
                } elseif (strtoupper((string) $obligation->currency) !== $currency) {
                    $reason = 'intro_payment_currency_mismatch';
                }
            }
            // The state gate is evaluated for every event kind, never inside the amount branch:
            // a failed event against a paid obligation is a conflict, not an accepted fact.
            if ($reason === null && $kind === 'payment_succeeded' && in_array((string) $obligation->state, array(self::STATE_REFUNDED, self::STATE_CANCELLED, self::STATE_EXPIRED), true)) {
                $reason = 'intro_payment_state_conflict';
                // The money is captured but the obligation is closed: the event is
                // rejected, so no booking moves. The operational exception recorded
                // below is the finance-visible authority for reconciliation.
            } elseif ($reason === null && $kind === 'refund_recorded' && !in_array((string) $obligation->state, array(self::STATE_PAID, self::STATE_REFUNDED), true)) {
                if (in_array((string) $obligation->state, array(self::STATE_PENDING, self::STATE_FAILED), true)) {
                    // Verified refund arrived before the intro payment was captured: retain it for
                    // deterministic reconciliation when a later verified settlement succeeds.
                    $reason = 'refund_awaiting_settlement';
                    $deferRefund = true;
                } else {
                    $reason = 'intro_payment_state_conflict';
                }
            } elseif ($reason === null && $kind === 'payment_failed' && in_array((string) $obligation->state, array(self::STATE_PAID, self::STATE_REFUNDED, self::STATE_CANCELLED, self::STATE_EXPIRED), true)) {
                $reason = 'intro_payment_state_conflict';
            }
            $deferRefund = $deferRefund ?? false;
            $resultState = $deferRefund ? 'deferred' : ($reason === null ? 'accepted' : 'rejected');
            $this->repository->insertEvent(array(
                'uid' => Identifier::uid(), 'intro_obligation_id' => (int) $obligation->id,
                'provider_key' => $provider, 'provider_mode' => $providerMode, 'provider_event_reference_digest' => $eventDigest,
                'event_kind' => $kind, 'amount_minor' => $amount, 'currency' => $currency,
                'provider_occurred_at' => $occurredAt, 'result_state' => $resultState, 'reason_code' => $reason,
                'recorded_at' => $now, 'created_at' => $now,
            ));
            if ($resultState === 'accepted') {
                if ($kind === 'payment_succeeded') {
                    if ((string) $obligation->state !== self::STATE_PAID) {
                        $this->repository->updateObligation((int) $obligation->id, (int) $obligation->version, array(
                            'state' => self::STATE_PAID, 'provider_mode' => $providerMode, 'paid_at' => $now, 'failed_at' => null,
                            'failure_reason_code' => null, 'updated_at' => $now, 'updated_by' => $actor,
                        ));
                        $session = $this->repository->activeSession((int) $obligation->id, true);
                        if ($session) $this->repository->closeSession((int) $session->id, 'completed', 'payment_succeeded', $now);
                    }
                    $dispatch = (int) $obligation->confirmation_id;
                } elseif ($kind === 'payment_failed') {
                    if ((string) $obligation->state === self::STATE_PENDING) {
                        $this->repository->updateObligation((int) $obligation->id, (int) $obligation->version, array(
                            'failed_at' => $now, 'failure_reason_code' => 'payment_failed', 'updated_at' => $now, 'updated_by' => $actor,
                        ));
                    }
                    $session = $this->repository->activeSession((int) $obligation->id, true);
                    if ($session) $this->repository->closeSession((int) $session->id, 'failed', 'payment_failed', $now);
                } elseif ($kind === 'refund_recorded') {
                    // Cumulative, not terminal: a partial refund keeps the captured payment as the
                    // obligation's state and only adds to the refunded amount. The obligation becomes
                    // `refunded` when the recorded refunds cover the captured amount exactly.
                    $refundedAmount = (int) ($obligation->refunded_amount_minor ?? 0) + (int) $amount;
                    $changes = array(
                        'refunded_amount_minor' => $refundedAmount,
                        'updated_at' => $now, 'updated_by' => $actor,
                    );
                    if ((string) ($obligation->provider_mode ?? PaymentProvenance::UNKNOWN) === PaymentProvenance::UNKNOWN) $changes['provider_mode'] = $providerMode;
                    if ($refundedAmount >= (int) $obligation->amount_minor) {
                        $changes['state'] = self::STATE_REFUNDED;
                        $changes['refunded_at'] = $now;
                    }
                    $this->repository->updateObligation((int) $obligation->id, (int) $obligation->version, $changes);
                }
                if ($kind === 'payment_succeeded') {
                    $fresh = $this->repository->obligation((int) $obligation->id, true);
                    if ($fresh) $deferredRefundRejections = $this->reconcileDeferredIntroRefunds($fresh, $actor, $now);
                }
            }
            if ($resultState === 'accepted' && $kind === 'payment_succeeded' && $currency === 'AUD' && $amount !== null && $amount > 0 && PaymentProvenance::isLiveRevenue($providerMode)) {
                $feeState = (string) ($event['fee_state'] ?? (array_key_exists('fee_minor', $event) && $event['fee_minor'] !== null ? 'known' : ($provider === self::PROVIDER_KEY ? 'pending' : 'known')));
                $fee = $feeState === 'known' ? (int) ($event['fee_minor'] ?? 0) : null;
                if (function_exists('do_action')) do_action('dzn_finance_cash_intro_payment', array(
                    'source_uid' => 'intro:obligation:' . (int) $obligation->id,
                    'gross_minor' => (int) $amount,
                    'fee_minor' => $fee,
                    'fee_state' => $feeState,
                    'transaction_date' => substr((string) ($occurredAt ?? $now), 0, 10),
                    'description' => 'Introductory lesson payment · Obligation #' . (int) $obligation->id,
                    'category' => 'Introductory payments',
                ));
            }
            $this->repository->commit();
        } catch (\Throwable $error) {
            $this->repository->rollback();
            throw $error;
        }
        if ($dispatch !== null) $this->confirmPaidBooking($dispatch);
        if ($resultState === 'deferred') $this->recordDeferredRefundException($obligation, (object) array('intro_obligation_id' => (int) $obligation->id, 'amount_minor' => $amount, 'currency' => $currency));
        foreach ($deferredRefundRejections as $rejection) $this->recordRejectedProviderEvent($rejection['obligation'], 'refund_recorded', (string) $rejection['reason'], $rejection['amount'], $rejection['currency']);
        // Every rejected event is preserved as an operational exception: an accepted-looking
        // webhook that moved nothing must never be invisible to finance.
        if ($resultState === 'rejected') $this->recordRejectedProviderEvent($obligation, $kind, (string) $reason, $amount, $currency);
        return array('accepted' => in_array($resultState, array('accepted', 'deferred'), true), 'reason' => $reason, 'obligation_id' => (int) $obligation->id, 'idempotent' => false);
    }

    /**
     * Record one administrator-verified offline payment for this introductory obligation.
     *
     * The amount and currency are taken from the stored obligation, never from the browser. The
     * existing paid transition and booking projection are reused so a manual settlement converges
     * with the verified Stripe path. The provider event is recorded as `manual` evidence and can
     * never be mistaken for a Stripe signature.
     *
     * @param array{evidence_reference?:string,provider_occurred_at?:string} $input
     * @return array{accepted:bool,reason:?string,obligation_id:int,idempotent:bool,manual:bool}
     */
    public function recordManualSettlement(string $obligationUid, array $input, string $commandKey): array {
        // Manual settlement is payment evidence as well as payment execution. The standard path
        // reaches the ingestion authority through CommercialPaymentService; this path writes its
        // own event, so it proves the same authority here instead of skipping it.
        if (!current_user_can('dzn_manage_payment_execution') || !current_user_can('dzn_ingest_commercial_payment_evidence')) throw new \RuntimeException('Unauthorized');
        $obligationUid = trim($obligationUid);
        $commandKey = trim($commandKey);
        if (preg_match('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/D', $obligationUid) !== 1 || $commandKey === '') {
            throw new \InvalidArgumentException('intro_payment_manual_command_required');
        }
        $evidenceReference = trim((string) ($input['evidence_reference'] ?? ''));
        if ($evidenceReference === '' || strlen($evidenceReference) > 191 || preg_match('/[\x00-\x1F\x7F]/', $evidenceReference) === 1) {
            throw new \InvalidArgumentException('intro_payment_manual_evidence_required');
        }
        $occurredAt = trim((string) ($input['provider_occurred_at'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $occurredAt) === 1) $occurredAt .= ' 00:00:00';
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $occurredAt) !== 1 || strtotime($occurredAt . ' UTC') === false) {
            throw new \InvalidArgumentException('intro_payment_manual_occurred_at_invalid');
        }
        $now = gmdate('Y-m-d H:i:s');
        if ($occurredAt > $now) throw new \InvalidArgumentException('intro_payment_manual_occurred_at_invalid');
        $actor = max(0, (int) get_current_user_id());
        $keyDigest = hash('sha256', 'dzn-intro-manual-settlement:' . $commandKey);
        $payloadDigest = hash('sha256', json_encode(array($obligationUid, $evidenceReference, $occurredAt, self::MANUAL_PROVIDER_KEY)));
        $this->repository->begin();
        try {
            if ($command = $this->repository->command($keyDigest)) {
                $obligation = $this->repository->obligation((int) $command->result_id);
                if (!$obligation) throw new \RuntimeException('intro_payment_obligation_required');
                if ((string) $command->command_payload_digest !== $payloadDigest) throw new \RuntimeException('intro_payment_manual_replay_conflict');
                $confirmationId = (int) $obligation->confirmation_id;
                $this->repository->commit();
                $projectionPending = $this->finalizeManualSettlementProjection($confirmationId);
                return array('accepted' => (string) $obligation->state === self::STATE_PAID, 'reason' => null, 'obligation_id' => (int) $obligation->id, 'idempotent' => true, 'manual' => true, 'projection_pending' => $projectionPending);
            }
            $obligation = $this->repository->obligationByUid($obligationUid, true);
            if (!$obligation) throw new \InvalidArgumentException('intro_payment_obligation_required');
            if (!in_array((string) $obligation->state, array(self::STATE_PENDING, self::STATE_FAILED), true)) {
                throw new \InvalidArgumentException('intro_payment_state_conflict');
            }
            $createdDate = substr(trim((string) $obligation->created_at), 0, 10);
            if ($createdDate !== '' && substr($occurredAt, 0, 10) < $createdDate) {
                throw new \InvalidArgumentException('intro_payment_manual_occurred_at_invalid');
            }
            $eventDigest = PaymentExecutionIdempotency::eventReference('manual:' . $obligationUid . ':' . $keyDigest);
            $this->repository->insertEvent(array(
                'uid' => Identifier::uid(), 'intro_obligation_id' => (int) $obligation->id,
                'provider_key' => self::MANUAL_PROVIDER_KEY, 'provider_mode' => PaymentProvenance::MANUAL, 'provider_event_reference_digest' => $eventDigest,
                'event_kind' => 'payment_succeeded', 'amount_minor' => (int) $obligation->amount_minor,
                'currency' => (string) $obligation->currency, 'provider_occurred_at' => $occurredAt,
                'result_state' => 'accepted', 'reason_code' => null, 'recorded_at' => $now, 'created_at' => $now,
            ));
            $this->repository->updateObligation((int) $obligation->id, (int) $obligation->version, array(
                'state' => self::STATE_PAID, 'provider_mode' => PaymentProvenance::MANUAL, 'paid_at' => $now, 'failed_at' => null,
                'failure_reason_code' => null, 'updated_at' => $now, 'updated_by' => $actor,
            ));
            $session = $this->repository->activeSession((int) $obligation->id, true);
            if ($session) $this->repository->closeSession((int) $session->id, 'completed', 'manual_payment_recorded', $now);
            $this->repository->insertCommand(array(
                'uid' => Identifier::uid(), 'command_domain' => 'intro_payment_v1', 'operation' => 'manual_settlement',
                'command_key_digest' => $keyDigest, 'command_payload_digest' => $payloadDigest,
                'intro_obligation_id' => (int) $obligation->id, 'result_state' => self::STATE_PAID,
                'result_id' => (int) $obligation->id, 'created_at' => $now, 'created_by' => $actor,
            ));
            $confirmationId = (int) $obligation->confirmation_id;
            $closedConfirmation = false;
            if ($confirmationId > 0) {
                $confirmation = $this->repository->confirmation($confirmationId);
                if ($confirmation && (string) $confirmation->state === 'cancelled') {
                    // Record the captured-on-closed-booking finance exception inside the manual
                    // settlement transaction: if that write fails the paid obligations and command
                    // roll back, so a fresh or replayed operator retry can converge atomically.
                    $paidObligation = $this->repository->obligation((int) $obligation->id) ?? $obligation;
                    $this->recordCapturedOnClosedBooking($paidObligation, 'booking_closed_before_confirmation');
                    $closedConfirmation = true;
                }
            }
            if (strtoupper((string) $obligation->currency) === 'AUD') {
                if (function_exists('do_action')) do_action('dzn_finance_cash_intro_payment', array(
                    'source_uid' => 'intro:obligation:' . (int) $obligation->id,
                    'gross_minor' => (int) $obligation->amount_minor,
                    'fee_minor' => 0,
                    'fee_state' => 'known',
                    'transaction_date' => substr($occurredAt, 0, 10),
                    'description' => 'Introductory lesson payment · Obligation #' . (int) $obligation->id,
                    'category' => 'Introductory payments',
                ));
            }
            $this->repository->commit();
        } catch (\Throwable $error) {
            $this->repository->rollback();
            throw $error;
        }
        $projectionPending = $closedConfirmation ? false : $this->finalizeManualSettlementProjection($confirmationId);
        return array('accepted' => true, 'reason' => null, 'obligation_id' => (int) $obligation->id, 'idempotent' => false, 'manual' => true, 'projection_pending' => $projectionPending);
    }

    /**
     * Stable digest of every local Checkout attempt for one obligation.
     *
     * The whole history is bound into the proof: a retry that closes an older attempt, or a new
     * attempt that appears, changes the digest and must invalidate a preflight performed before the
     * obligation lock.
     *
     * @param list<object|array<string,mixed>> $attempts
     */
    public static function checkoutHistoryDigest(array $attempts): string {
        $parts = array();
        foreach ($attempts as $attempt) {
            $row = (array) $attempt;
            $parts[] = implode('|', array(
                (int) ($row['id'] ?? 0),
                (string) ($row['state'] ?? ''),
                (int) ($row['active_slot'] ?? 0),
                (string) ($row['provider_mode'] ?? ''),
                (string) ($row['provider_reference_digest'] ?? ''),
                (string) ($row['created_at'] ?? ''),
                (string) ($row['expires_at'] ?? ''),
                (string) ($row['closed_at'] ?? ''),
                (string) ($row['close_reason'] ?? ''),
                (int) ($row['amount_minor'] ?? 0),
                (string) ($row['currency'] ?? ''),
            ));
        }
        sort($parts, SORT_STRING);
        return hash('sha256', implode("\n", $parts));
    }

    /**
     * Resolve the original introductory payment link before a rebook.
     *
     * The caller owns the transaction (the Academy atomic rebook). The obligation row is the
     * payment lock: a paid or refunded original is refused before any destructive step, and a
     * pending original is closed under that same lock. An active Checkout session may close
     * locally only when the read-only preflight proved it can no longer take money; an open or
     * unverified session refuses the rebook. The provider is never expired from inside this
     * transaction, so a later refusal cannot kill the original payment page.
     *
     * @param array{session_id?:int,not_payable?:bool,history_digest?:string} $checkoutProof read-only preflight result
     * @return array{obligation_id:int,state:string,previous_state:string,paid:bool,session_closed:bool}
     */
    public function closeForRebookWithinTransaction(int $bookingRequestId, string $reason, string $now, array $checkoutProof = array()): array {
        if ($bookingRequestId < 1) {
            return array('obligation_id' => 0, 'state' => 'none', 'previous_state' => 'none', 'paid' => false, 'session_closed' => false);
        }
        $reason = trim($reason) !== '' ? trim($reason) : 'superseded_by_rebook';
        $now = trim($now) !== '' ? trim($now) : gmdate('Y-m-d H:i:s');
        $obligation = $this->repository->obligationByBookingRequest($bookingRequestId, true);
        if ($this->repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        if (!$obligation) {
            return array('obligation_id' => 0, 'state' => 'none', 'previous_state' => 'none', 'paid' => false, 'session_closed' => false);
        }
        $state = (string) $obligation->state;
        // The payment lock decides paid vs pending, not a later read. A captured obligation is
        // financial history and must never be rebooked over.
        if (in_array($state, array(self::STATE_PAID, self::STATE_REFUNDED), true)
            || $obligation->paid_at !== null
            || $obligation->refunded_at !== null) {
            throw new \InvalidArgumentException('intro_rebook_payment_exists');
        }
        $attempts = $this->repository->checkoutAttemptsForObligation((int) $obligation->id, true);
        if ($this->repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        $expectedHistory = (string) ($checkoutProof['history_digest'] ?? '');
        if ($expectedHistory === '' || !hash_equals($expectedHistory, self::checkoutHistoryDigest($attempts))) {
            // The provider-proof manifest was built before the obligation lock. A retry may have
            // closed an older attempt or appended a new one; the proof no longer covers history.
            throw new \RuntimeException('intro_rebook_checkout_history_changed');
        }
        if (empty($checkoutProof['not_payable'])) {
            throw new \RuntimeException('intro_rebook_checkout_active');
        }
        $session = null;
        foreach ($attempts as $attempt) {
            if ((int) ($attempt->active_slot ?? 0) !== 1) continue;
            if ($session !== null) throw new \RuntimeException('intro_rebook_checkout_history_changed');
            $session = $attempt;
        }
        $sessionClosed = false;
        if ($session) {
            $provenSessionId = (int) ($checkoutProof['session_id'] ?? 0);
            if ($provenSessionId < 1
                || $provenSessionId !== (int) $session->id
                || !in_array((string) $session->state, array('creating', 'open'), true)) {
                throw new \RuntimeException('intro_rebook_checkout_active');
            }
            // `expired` is the supported unpaid terminal transition for an already dead attempt.
            $this->repository->closeSession((int) $session->id, 'expired', $reason, $now);
            $sessionClosed = true;
        } elseif ((int) ($checkoutProof['session_id'] ?? 0) > 0) {
            throw new \RuntimeException('intro_rebook_checkout_history_changed');
        }
        if ($state !== self::STATE_PENDING) {
            return array(
                'obligation_id' => (int) $obligation->id,
                'state' => $state,
                'previous_state' => $state,
                'paid' => false,
                'session_closed' => $sessionClosed,
            );
        }
        $actor = function_exists('get_current_user_id') ? max(0, (int) get_current_user_id()) : 0;
        $this->repository->updateObligation((int) $obligation->id, (int) $obligation->version, array(
            'state' => self::STATE_CANCELLED,
            'failed_at' => $now,
            'failure_reason_code' => $reason,
            'updated_at' => $now,
            'updated_by' => $actor,
        ));
        $this->audit('intro_payment_cancelled', $reason, $bookingRequestId, (int) $obligation->confirmation_id, (string) $obligation->uid, $now);
        return array(
            'obligation_id' => (int) $obligation->id,
            'state' => self::STATE_CANCELLED,
            'previous_state' => $state,
            'paid' => false,
            'session_closed' => $sessionClosed,
        );
    }

    /**
     * Close an unpaid intro obligation when its confirmed booking is cancelled or closed as a no-show.
     *
     * The caller owns the surrounding transaction and already holds the booking aggregate and the
     * Student/Teacher scheduling roots. The obligation row is locked here so a concurrent payment
     * event either settles before this closure (paid history is left untouched) or observes the
     * cancelled obligation and is refused with an operational exception. The local Checkout attempt
     * is closed in the same transaction; the provider page may still exist, so a later verified
     * success is intentionally rejected by the existing state gate rather than silently settling.
     *
     * @return array{obligation_id:int,state:string,previous_state:string,paid:bool,session_closed:bool}
     */
    public function closeForBookingClosureWithinTransaction(int $bookingRequestId, string $reason, string $now): array {
        if ($bookingRequestId < 1) {
            return array('obligation_id' => 0, 'state' => 'none', 'previous_state' => 'none', 'paid' => false, 'session_closed' => false);
        }
        $reason = trim($reason) !== '' ? trim($reason) : 'intro_booking_cancelled';
        $now = trim($now) !== '' ? trim($now) : gmdate('Y-m-d H:i:s');
        $obligation = $this->repository->obligationByBookingRequest($bookingRequestId, true);
        if ($this->repository->lastReadFailed()) throw new \RuntimeException('intro_payment_conflict');
        if (!$obligation) {
            return array('obligation_id' => 0, 'state' => 'none', 'previous_state' => 'none', 'paid' => false, 'session_closed' => false);
        }
        $state = (string) $obligation->state;
        // A captured or refunded obligation is financial history and is never rewritten by a
        // booking closure. A cancellation after payment remains an operator/finance decision.
        if (in_array($state, array(self::STATE_PAID, self::STATE_REFUNDED), true)
            || ($obligation->paid_at ?? null) !== null
            || ($obligation->refunded_at ?? null) !== null) {
            if ($state !== self::STATE_REFUNDED && ($obligation->refunded_at ?? null) === null) {
                $this->recordCapturedOnClosedBooking($obligation, 'booking_closed_after_payment');
            }
            return array(
                'obligation_id' => (int) $obligation->id,
                'state' => $state,
                'previous_state' => $state,
                'paid' => true,
                'session_closed' => false,
            );
        }
        $sessionClosed = false;
        $session = $this->repository->activeSession((int) $obligation->id, true);
        if ($this->repository->lastReadFailed()) throw new \RuntimeException('intro_payment_conflict');
        if ($session) {
            // `expired` is the supported unpaid terminal transition; the closed booking can never
            // complete this attempt, and any late provider capture is rejected by the state gate.
            $this->repository->closeSession((int) $session->id, 'expired', $reason, $now);
            $sessionClosed = true;
        }
        if (in_array($state, array(self::STATE_CANCELLED, self::STATE_EXPIRED), true)) {
            $previousReason = (string) ($obligation->failure_reason_code ?? '');
            // A closure reclassification (cancellation -> Student no-show) must update the closed
            // obligation's reason. Any other terminal replay preserves the recorded reason, so a
            // no-show record is never downgraded back to a generic cancellation.
            if ($state === self::STATE_CANCELLED && $reason === 'intro_booking_no_show'
                && $previousReason !== $reason) {
                $actor = function_exists('get_current_user_id') ? max(0, (int) get_current_user_id()) : 0;
                $this->repository->updateObligation((int) $obligation->id, (int) $obligation->version, array(
                    'failure_reason_code' => $reason,
                    'updated_at' => $now,
                    'updated_by' => $actor,
                ));
            }
            return array(
                'obligation_id' => (int) $obligation->id,
                'state' => $state,
                'previous_state' => $state,
                'paid' => false,
                'session_closed' => $sessionClosed,
            );
        }
        $actor = function_exists('get_current_user_id') ? max(0, (int) get_current_user_id()) : 0;
        $this->repository->updateObligation((int) $obligation->id, (int) $obligation->version, array(
            'state' => self::STATE_CANCELLED,
            'failed_at' => $now,
            'failure_reason_code' => $reason,
            'updated_at' => $now,
            'updated_by' => $actor,
        ));
        $this->audit('intro_payment_cancelled', $reason, $bookingRequestId, (int) $obligation->confirmation_id, (string) $obligation->uid, $now);
        return array(
            'obligation_id' => (int) $obligation->id,
            'state' => self::STATE_CANCELLED,
            'previous_state' => $state,
            'paid' => false,
            'session_closed' => $sessionClosed,
        );
    }

    /**
     * Net accepted intro chargeback exposure for one obligation, evaluated per dispute identity.
     * The latest authoritative accepted transition (by provider time then row id) decides each
     * dispute's state, so duplicate loss or reversal deliveries cannot double count or cancel
     * exposure belonging to another dispute.
     */
    private function introChargebackExposure(int $obligationId): int {
        $groups = array();
        foreach ($this->repository->eventsFor($obligationId) as $e) {
            if ((string) $e->result_state !== 'accepted') continue;
            $kind = (string) $e->event_kind;
            if (!in_array($kind, array('chargeback_recorded', 'chargeback_reversed'), true)) continue;
            $key = substr((string) $e->provider_event_reference_digest, 0, 32);
            $at = (string) ($e->provider_occurred_at ?? '');
            $groups[$key][] = array('at' => $at, 'kind' => $kind, 'amount' => max(0, (int) $e->amount_minor));
        }
        $exposure = 0;
        foreach ($groups as $transitions) {
            $amounts = array();
            $recordedAmounts = array();
            $latestAt = '';
            foreach ($transitions as $row) {
                $amounts[(string) $row['amount']] = true;
                if ($row['kind'] === 'chargeback_recorded') $recordedAmounts[(string) $row['amount']] = true;
                if (strcmp((string) $row['at'], $latestAt) > 0) $latestAt = (string) $row['at'];
            }
            $latestKinds = array();
            foreach ($transitions as $row) if ((string) $row['at'] === $latestAt) $latestKinds[$row['kind']] = true;
            $singleAmount = count($amounts) === 1;
            // Exposure clears only when every verified terminal transition agrees on one amount and
            // the latest authoritative timestamp is a reversal. Amount disagreement or a recorded
            // loss at the latest timestamp conservatively retains the largest recorded loss, so the
            // result never depends on the delivery order.
            if ($singleAmount && isset($latestKinds['chargeback_reversed']) && !isset($latestKinds['chargeback_recorded'])) {
                continue;
            }
            if ($recordedAmounts === array()) continue;
            $exposure += max(array_map('intval', array_keys($recordedAmounts)));
        }
        return $exposure;
    }

    /** Re-evaluate retained pre-settlement intro refund events after a verified payment succeeds. */
    private function reconcileDeferredIntroRefunds(object $obligation, int $actor, string $now): array {
        $rejections = array();
        foreach ($this->repository->eventsFor((int) $obligation->id) as $event) {
            if ((string) $event->event_kind !== 'refund_recorded' || (string) $event->result_state !== 'deferred') continue;
            $digest = PaymentExecutionIdempotency::eventReference('intro_refund_reconcile:' . (string) $event->uid);
            if ($this->repository->eventFor((string) $event->provider_key, $digest)) continue;
            $amount = $event->amount_minor === null ? null : (int) $event->amount_minor;
            $currency = $event->currency === null ? null : strtoupper((string) $event->currency);
            $reason = null;
            $current = $this->repository->obligation((int) $obligation->id, true) ?? $obligation;
            if ($amount === null || $amount < 1 || $currency === null) $reason = 'intro_payment_amount_required';
            elseif (strtoupper((string) $current->currency) !== $currency) $reason = 'intro_payment_currency_mismatch';
            elseif ($amount > (int) $current->amount_minor - (int) ($current->refunded_amount_minor ?? 0) - $this->introChargebackExposure((int) $current->id)) $reason = 'intro_payment_refund_exceeds_amount';
            $state = $reason === null ? 'accepted' : 'rejected';
            $this->repository->insertEvent(array(
                'uid' => Identifier::uid(), 'intro_obligation_id' => (int) $current->id,
                'provider_key' => (string) $event->provider_key, 'provider_mode' => (string) $event->provider_mode,
                'provider_event_reference_digest' => $digest, 'event_kind' => 'refund_recorded',
                'amount_minor' => $amount, 'currency' => $currency, 'provider_occurred_at' => $event->provider_occurred_at,
                'result_state' => $state, 'reason_code' => $reason ?? 'reconciled_after_settlement',
                'recorded_at' => $now, 'created_at' => $now,
            ));
            if ($reason === null) {
                $refundedAmount = (int) ($current->refunded_amount_minor ?? 0) + (int) $amount;
                $changes = array('refunded_amount_minor' => $refundedAmount, 'updated_at' => $now, 'updated_by' => $actor);
                if ($refundedAmount >= (int) $current->amount_minor) {
                    $changes['state'] = self::STATE_REFUNDED;
                    $changes['refunded_at'] = $now;
                }
                $this->repository->updateObligation((int) $current->id, (int) $current->version, $changes);
            } else {
                $rejections[] = array('obligation' => $current, 'reason' => $reason, 'amount' => $amount, 'currency' => $currency);
            }
        }
        return $rejections;
    }

    /**
     * Retry fingerprint-keyed exceptions for rejected refund rows created by post-settlement
     * reconciliation. Rows are identified by their deterministic reconciliation digest against a
     * still-present deferred refund event; ordinary rejected refunds keep their own delivery retry.
     */
    public function retryRejectedRefundReconciliationExceptions(int $obligationId): void {
        $obligation = $this->repository->obligation($obligationId);
        if ($this->repository->lastReadFailed()) $this->failIntroExceptionDurability($obligationId);
        if (!$obligation) return;
        try {
            $events = $this->repository->eventsFor((int) $obligation->id);
        } catch (\Throwable $error) {
            $this->failIntroExceptionDurability((int) $obligation->id, $error);
        }
        if ($this->repository->lastReadFailed() || !is_array($events)) $this->failIntroExceptionDurability((int) $obligation->id);
        $deferredDigests = array();
        foreach ($events as $event) {
            if ((string) $event->event_kind === 'refund_recorded' && (string) $event->result_state === 'deferred') {
                $deferredDigests[PaymentExecutionIdempotency::eventReference('intro_refund_reconcile:' . (string) $event->uid)] = true;
            }
        }
        if ($deferredDigests === array()) return;
        foreach ($events as $event) {
            if ((string) $event->event_kind !== 'refund_recorded' || (string) $event->result_state !== 'rejected') continue;
            $digest = (string) ($event->provider_event_reference_digest ?? '');
            if (!isset($deferredDigests[$digest])) continue;
            $reason = (string) ($event->reason_code ?? '');
            if ($reason === '') continue;
            $this->recordRejectedProviderEvent(
                $obligation, 'refund_recorded', $reason,
                $event->amount_minor === null ? null : (int) $event->amount_minor,
                $event->currency === null ? null : (string) $event->currency
            );
        }
    }

    /** Fail closed when the rejected-reconciliation retry cannot read its obligation or event history. */
    private function failIntroExceptionDurability(int $obligationId, ?\Throwable $previous = null): void {
        if (function_exists('do_action')) do_action('dzn_intro_payment_unreconciled_exception_failed', $obligationId, $previous === null ? 'RuntimeException' : get_class($previous));
        throw new \RuntimeException('intro_payment_unreconciled_exception_failed', 0, $previous);
    }

    /** Project the already-committed manual payment without swallowing an exception-durability failure. */
    private function finalizeManualSettlementProjection(int $confirmationId): bool {
        if ($confirmationId < 1) return false;
        try {
            $this->confirmPaidBooking($confirmationId);
            return false;
        } catch (\RuntimeException $error) {
            if ($error->getMessage() === 'intro_payment_unreconciled_exception_failed') throw $error;
            // The payment and its paid obligation are already committed. A projection failure is
            // retried by the existing booking worker; it must never be reported as a lost payment.
            return true;
        } catch (\Throwable) {
            return true;
        }
    }

    private function recordDeferredRefundException(object $obligation, ?object $event = null): void {
        $requestId = (int) $obligation->booking_request_id;
        $reason = 'intro_payment_refund_awaiting_settlement';
        $detail = 'kind=refund_recorded;reason=' . $reason . ';amount_minor=' . (int) ($event->amount_minor ?? 0) . ';currency=' . (string) ($event->currency ?? '');
        if ($this->operatorException !== null) {
            ($this->operatorException)($requestId, $reason, $detail, (int) $obligation->id);
            return;
        }
        if (!class_exists(ExceptionService::class)) return;
        try {
            (new ExceptionService())->recordTrusted(array(
                'exception_type' => 'intro_payment_unreconciled', 'severity' => 'warning',
                'entity_type' => 'booking_request', 'entity_id' => $requestId,
                'fingerprint_key' => 'refund_recorded:' . $reason,
                'summary' => 'Intro refund retained before payment settlement; it will be re-evaluated when the payment succeeds',
                'safe_detail' => $detail, 'error_code' => $reason, 'retry_available' => false,
            ));
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_intro_payment_unreconciled_exception_failed', (int) $obligation->id, get_class($error));
            // The deferred refund fact is already committed; failing the delivery/decision instead
            // of swallowing the exception makes provider redelivery retry this idempotent record.
            throw new \RuntimeException('intro_payment_unreconciled_exception_failed', 0, $error);
        }
    }

    /**
     * Expire one pending intro obligation whose payment deadline has passed.
     *
     * Locks the Student/Teacher scheduling roots in the documented order first,
     * then the obligation and its confirmation. Failing the confirmation is what
     * releases the slot (the occupancy authority ignores a failed confirmation),
     * and closing the accepted delivery prevents a phantom active acceptance.
     * Idempotent: a second pass sees `expired` and does nothing.
     *
     * @return array{obligation_id:int,state:string,expired:bool}
     */
    public function expireLapsedObligation(int $obligationId, string $now): array {
        $now = trim($now) !== '' ? $now : gmdate('Y-m-d H:i:s');
        $actor = function_exists('get_current_user_id') ? max(0, (int) get_current_user_id()) : 0;
        $this->repository->begin();
        try {
            // Read the aggregate identity without a lock: the roots must be acquired
            // before the obligation row, because the acceptance path holds the roots
            // and then creates the obligation. Locking the row first would deadlock.
            $observed = $this->repository->obligation($obligationId);
            if (!$observed || (string) $observed->state !== self::STATE_PENDING || $observed->payment_due_at === null || !\Delnavazan\Platform\Core\Application\EmergencySuspensionService::deadlinePassed((string) $observed->payment_due_at, $now)) {
                $this->repository->commit();
                return array('obligation_id' => $obligationId, 'state' => $observed ? (string) $observed->state : 'missing', 'expired' => false);
            }
            $this->repository->lockSchedulingRoots((int) $observed->student_id, (int) $observed->teacher_id, $now, $actor);
            $obligation = $this->repository->obligation($obligationId, true);
            if (!$obligation || (string) $obligation->state !== self::STATE_PENDING || $obligation->payment_due_at === null || !\Delnavazan\Platform\Core\Application\EmergencySuspensionService::deadlinePassed((string) $obligation->payment_due_at, $now)) {
                $this->repository->commit();
                return array('obligation_id' => $obligationId, 'state' => $obligation ? (string) $obligation->state : 'missing', 'expired' => false);
            }
            $confirmation = $this->repository->confirmation((int) $obligation->confirmation_id, true);
            if (!$confirmation || (string) $confirmation->state !== 'awaiting_payment') {
                $this->repository->commit();
                return array('obligation_id' => $obligationId, 'state' => (string) $obligation->state, 'expired' => false);
            }
            $this->repository->updateObligation((int) $obligation->id, (int) $obligation->version, array(
                'state' => self::STATE_EXPIRED, 'failed_at' => $now,
                'failure_reason_code' => 'payment_deadline_lapsed',
                'updated_at' => $now, 'updated_by' => $actor,
            ));
            $this->repository->transitionConfirmation((int) $confirmation->id, (int) $confirmation->version, 'awaiting_payment', 'failed', 'payment_deadline_lapsed', $now, $actor);
            $this->repository->closeActiveSession((int) $obligation->id, 'expired', 'payment_deadline_lapsed', $now);
            $this->repository->closeDelivery((int) $confirmation->delivery_id, $now);
            $this->refer((int) $obligation->booking_request_id, 'payment_deadline_lapsed', $now);
            $this->audit('intro_payment_expired', 'payment_deadline_lapsed', (int) $obligation->booking_request_id, (int) $confirmation->id, (string) $obligation->uid, $now);
            $this->repository->commit();
        } catch (\Throwable $error) {
            $this->repository->rollback();
            throw $error;
        }
        return array('obligation_id' => $obligationId, 'state' => self::STATE_EXPIRED, 'expired' => true);
    }

    private function confirmPaidBooking(int $confirmationId): void {
        $now = gmdate('Y-m-d H:i:s');
        $actor = function_exists('get_current_user_id') ? max(0, (int) get_current_user_id()) : 0;
        $conflict = false;
        $confirmation = null;
        $this->repository->begin();
        try {
            $confirmation = $this->repository->confirmation($confirmationId);
            if (!$confirmation || (string) $confirmation->state === 'confirmed') {
                $this->repository->commit();
                return;
            }
            if (!in_array((string) $confirmation->state, array('awaiting_payment', 'pending_projection', 'awaiting_conference', 'retryable'), true)) {
                // A concurrent cancellation may have closed the confirmation after payment
                // evidence settled. The money stays recorded, never silently discarded; finance
                // receives the same closure-conflict exception the state gate raises for a late
                // event, then no booking transition or projection occurs.
                $closedObligation = (string) $confirmation->state === 'cancelled'
                    ? $this->repository->obligationByBookingRequest((int) $confirmation->booking_request_id)
                    : null;
                $this->repository->commit();
                if ($closedObligation && (string) $closedObligation->state === self::STATE_PAID
                    && ($closedObligation->refunded_at ?? null) === null) {
                    $this->recordCapturedOnClosedBooking($closedObligation, 'booking_closed_before_confirmation');
                }
                return;
            }
            if ((string) $confirmation->state === 'awaiting_payment') {
                $studentId = $this->repository->studentForRequest((int) $confirmation->booking_request_id);
                if ($studentId < 1) throw new \RuntimeException('intro_payment_student_required');
                $allocation = new BookingAllocationService();
                // Root locks before the confirmation row lock: the acceptance path
                // takes the same order, so a paid settlement cannot deadlock it.
                $slot = $allocation->assertPaidSlotAvailable(
                    (int) $confirmation->booking_request_id,
                    (int) $confirmation->teacher_id,
                    (int) $confirmation->requested_time_id,
                    $studentId,
                    (string) $confirmation->starts_at_utc,
                    (string) $confirmation->ends_at_utc,
                    $now
                );
                $locked = $this->repository->confirmation($confirmationId, true);
                if (!$locked || (string) $locked->state !== 'awaiting_payment') {
                    $this->repository->commit();
                    return;
                }
                if ($slot === null) {
                    // The money is safe. The obligation stays `paid` as a credit and
                    // coordination arranges a new time; no refund is inferred here.
                    $this->repository->transitionConfirmation((int) $locked->id, (int) $locked->version, 'awaiting_payment', 'failed', 'slot_taken_after_payment', $now, $actor);
                    $this->refer((int) $locked->booking_request_id, 'payment_slot_conflict', $now);
                    $this->audit('intro_payment_slot_conflict', 'payment_slot_conflict', (int) $locked->booking_request_id, (int) $locked->id, (string) $locked->uid, $now);
                    $this->repository->commit();
                    $conflict = true;
                } else {
                    $this->repository->transitionConfirmation((int) $locked->id, (int) $locked->version, 'awaiting_payment', 'pending_projection', null, $now, $actor);
                    $allocation->retireOverlappingOffers((int) $locked->booking_request_id, (int) $locked->teacher_id, $slot['starts_at_utc'], $slot['occupied_ends_at_utc'], $now);
                    $this->repository->commit();
                }
            } else {
                $this->repository->commit();
            }
        } catch (\Throwable $error) {
            $this->repository->rollback();
            throw $error;
        }
        if ($conflict) return;
        $this->projector->dispatch($confirmationId);
    }

    /**
     * Record the exact source one obligation was priced from, in the append-only audit trail.
     *
     * The obligation row already carries the region, currency and amount, which is what settlement
     * and any refund are judged against. This event adds the selected effective-dated price row,
     * its declared effective instant, the contact snapshot the country came from and the instant
     * the quote was priced at, so a later — including backdated — price change is provably a
     * different version rather than a rewrite of this one.
     */
    private function recordPricingSource(string $uid, int $obligationId, array $facts, string $now): void {
        $digest = hash('sha256', 'dzn-intro-payment-priced:' . $uid);
        if ($this->repository->auditByDigest($digest)) return;
        try {
            $this->repository->insertAudit(array(
                'aggregate_type' => 'intro_payment_obligation', 'aggregate_id' => $obligationId,
                'event_type' => 'intro_payment_priced', 'actor_type' => 'system', 'actor_id' => 0,
                'reason_code' => 'regional_price_selected',
                'safe_detail' => (string) json_encode($facts),
                'idempotency_key' => $digest, 'occurred_at' => $now,
            ));
        } catch (\Throwable $error) {
            // A concurrent acceptance may have written the same idempotent audit row.
            if (!$this->repository->auditByDigest($digest)) throw $error;
        }
    }

    private function refer(int $requestId, string $reason, string $now): void {
        if ($this->coordination !== null) {
            ($this->coordination)($requestId, $reason, $now);
            return;
        }
        (new BookingAllocationRepository())->referral($requestId, $reason, $now);
    }

    private function audit(string $eventType, string $reason, int $requestId, int $confirmationId, string $uid, string $now): void {
        $digest = hash('sha256', 'dzn-intro-payment-audit:' . $eventType . ':' . $uid);
        if ($this->repository->auditByDigest($digest)) return;
        try {
            $this->repository->insertAudit(array(
                'aggregate_type' => 'booking_confirmation', 'aggregate_id' => $confirmationId,
                'event_type' => $eventType, 'actor_type' => 'system', 'actor_id' => 0,
                'reason_code' => $reason,
                'safe_detail' => (string) json_encode(array('booking_request_id' => $requestId, 'confirmation_id' => $confirmationId)),
                'idempotency_key' => $digest, 'occurred_at' => $now,
            ));
        } catch (\Throwable $error) {
            // A concurrent worker may have written the same idempotent audit row.
            if (!$this->repository->auditByDigest($digest)) throw $error;
        }
    }

    /**
     * A captured intro payment whose booking is already closed has no service to fund. Record the
     * same operator-visible finance exception used for a refused late provider event; the money
     * remains recorded as history and the disposition stays an operator/finance decision.
     */
    private function recordCapturedOnClosedBooking(object $obligation, string $closure): void {
        $requestId = (int) $obligation->booking_request_id;
        $detail = 'kind=payment_succeeded;reason=intro_payment_state_conflict;closure=' . $closure
            . ';amount_minor=' . (int) $obligation->amount_minor . ';currency=' . (string) $obligation->currency;
        if ($this->operatorException !== null) {
            ($this->operatorException)($requestId, 'intro_payment_state_conflict', $detail, (int) $obligation->id);
            return;
        }
        if (!class_exists(ExceptionService::class)) return;
        try {
            (new ExceptionService())->recordTrusted(array(
                'exception_type' => 'intro_payment_unreconciled',
                'severity' => 'error',
                'entity_type' => 'booking_request',
                'entity_id' => $requestId,
                'fingerprint_key' => 'payment_succeeded:intro_payment_state_conflict',
                'summary' => 'Intro payment captured while the booking was already closed',
                'safe_detail' => $detail,
                'error_code' => 'intro_payment_state_conflict',
                'retry_available' => false,
            ));
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_intro_payment_unreconciled_exception_failed', (int) $obligation->id, get_class($error));
            // Never close or confirm around captured money without the required finance exception:
            // propagate so a closure transaction rolls back or the paid event decision remains owed
            // and can be retried idempotently.
            throw new \RuntimeException('intro_payment_unreconciled_exception_failed', 0, $error);
        }
    }

    /**
     * A verified refund/dispute lifecycle observation was recorded. Failed refunds, pending or
     * reversed disputes and accepted chargebacks on an intro payment do not mutate booking/payment
     * state here; they stay visible as an operator finance exception for reconciliation.
     */
    private function recordChargebackContradiction(object $obligation, string $transitionAt): void {
        $requestId = (int) $obligation->booking_request_id;
        $reason = 'intro_payment_state_conflict';
        $detail = 'kind=chargeback_contradiction;reason=' . $reason . ';transition_at=' . $transitionAt
            . ';amount_minor=' . (int) $obligation->amount_minor . ';currency=' . (string) $obligation->currency;
        if ($this->operatorException !== null) {
            ($this->operatorException)($requestId, $reason, $detail, (int) $obligation->id);
            return;
        }
        if (!class_exists(ExceptionService::class)) return;
        try {
            (new ExceptionService())->recordTrusted(array(
                'exception_type' => 'intro_payment_unreconciled',
                'severity' => 'error',
                'entity_type' => 'booking_request',
                'entity_id' => $requestId,
                'fingerprint_key' => 'chargeback_contradiction:' . $reason . ':' . $transitionAt,
                'summary' => 'Contradictory same-timestamp intro dispute transitions require finance review',
                'safe_detail' => $detail,
                'error_code' => $reason,
                'retry_available' => false,
            ));
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_intro_payment_unreconciled_exception_failed', (int) $obligation->id, get_class($error));
        }
    }

    private function recordLifecycleProviderEvent(object $obligation, string $kind): void {
        if (!in_array($kind, array('refund_failed', 'chargeback_pending', 'chargeback_recorded', 'chargeback_reversed'), true)) return;
        $requestId = (int) $obligation->booking_request_id;
        $reason = $kind === 'chargeback_recorded' ? 'intro_payment_chargeback_recorded' : 'intro_payment_' . $kind;
        $detail = 'kind=' . $kind . ';reason=' . $reason . ';amount_minor=' . (int) $obligation->amount_minor . ';currency=' . (string) $obligation->currency;
        if ($this->operatorException !== null) {
            ($this->operatorException)($requestId, $reason, $detail, (int) $obligation->id);
            return;
        }
        if (!class_exists(ExceptionService::class)) return;
        try {
            (new ExceptionService())->recordTrusted(array(
                'exception_type' => 'intro_payment_unreconciled',
                'severity' => $kind === 'chargeback_recorded' ? 'error' : 'warning',
                'entity_type' => 'booking_request',
                'entity_id' => $requestId,
                'fingerprint_key' => $kind . ':' . $reason,
                'summary' => 'Intro payment lifecycle fact requires finance review: ' . $kind,
                'safe_detail' => $detail,
                'error_code' => $reason,
                'retry_available' => false,
            ));
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_intro_payment_unreconciled_exception_failed', (int) $obligation->id, get_class($error));
        }
    }

    /**
     * A verified provider event was refused against this obligation. The evidence row keeps the
     * reason, but a rejected row alone is passive; this durable operational exception is the
     * operator-facing record. It is fingerprinted per request, reason and event kind, so a webhook
     * retry converges on the one open row instead of spawning duplicates.
     */
    private function recordRejectedProviderEvent(object $obligation, string $kind, string $reason, ?int $amount, ?string $currency): void {
        if ($reason === '') return;
        $requestId = (int) $obligation->booking_request_id;
        $detail = 'kind=' . $kind . ';reason=' . $reason . ';amount_minor=' . (int) $amount . ';currency=' . (string) $currency;
        if ($this->operatorException !== null) {
            ($this->operatorException)($requestId, $reason, $detail, (int) $obligation->id);
            return;
        }
        if (!class_exists(ExceptionService::class)) return;
        try {
            (new ExceptionService())->recordTrusted(array(
                'exception_type' => 'intro_payment_unreconciled',
                'severity' => $kind === 'payment_failed' ? 'warning' : 'error',
                'entity_type' => 'booking_request',
                'entity_id' => $requestId,
                'fingerprint_key' => $kind . ':' . $reason,
                'summary' => 'Intro payment event refused: ' . $reason,
                'safe_detail' => $detail,
                'error_code' => $reason,
                'retry_available' => false,
            ));
        } catch (\Throwable $error) {
            // The rejected obligation/evidence fact is committed. Do not let the caller append a
            // terminal decision: failing delivery leaves the event owed so redelivery retries this
            // idempotent finance exception record instead of hiding captured money permanently.
            if (function_exists('do_action')) do_action('dzn_intro_payment_unreconciled_exception_failed', (int) $obligation->id, get_class($error));
            throw new \RuntimeException('intro_payment_unreconciled_exception_failed', 0, $error);
        }
    }

    private function shape(object $obligation, bool $created): array {
        return array(
            'obligation_id' => (int) $obligation->id, 'uid' => (string) $obligation->uid,
            'reference' => (string) $obligation->reference_code, 'state' => (string) $obligation->state,
            'amount_minor' => (int) $obligation->amount_minor, 'currency' => (string) $obligation->currency,
            'created' => $created,
        );
    }
}
