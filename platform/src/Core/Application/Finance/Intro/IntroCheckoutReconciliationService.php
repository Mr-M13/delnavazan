<?php
namespace Delnavazan\Platform\Core\Application\Finance\Intro;

use Delnavazan\Platform\Core\Application\PaymentExecution\{PaymentExecutionIdempotency,PaymentExecutionSupport,StripeProviderMode};
use Delnavazan\Platform\Core\Application\ProviderReferenceVault;
use Delnavazan\Platform\Core\Infrastructure\Repository\{IntroPaymentRepository,ProviderIntegrationRepository};
use Delnavazan\Platform\Integrations\Payment\Stripe\StripeCheckoutAdapter;

/**
 * Guarded recovery of one lost introductory Checkout outcome.
 *
 * A verified webhook is the normal authority, so a lost delivery leaves a paid introductory lesson
 * pending forever. This service reads back the one locally owned Checkout attempt, proves Stripe's
 * terminal facts against that local attempt identity, and then submits the exact provider success
 * event to the existing intro payment authority. It never creates a settlement of its own, never
 * refunds, never charges, never creates a Checkout Session and never moves money.
 *
 * The only write that does not pass through `IntroPaymentService` is closing a locally open attempt
 * that Stripe reports as expired: that releases the attempt for a retry and touches no money.
 */
final class IntroCheckoutReconciliationService {
    public const CAPABILITY = 'dzn_manage_payment_execution';
    private const PROVIDER_KEY = 'stripe';
    /** Bounded proof: at most this many locally recorded attempts are read back per request. */
    private const MAX_ATTEMPTS = 5;
    private const DECISION_SETTLED = 'settled';
    private const DECISION_ALREADY_SETTLED = 'already_settled';
    private const DECISION_EXPIRED = 'expired';
    private const DECISION_UNRESOLVED = 'unresolved';

    public function __construct(
        private ?IntroPaymentRepository $repository = null,
        private ?object $stripe = null,
        private ?object $vault = null,
        private ?object $references = null,
        private ?IntroPaymentService $payments = null
    ) {
        $this->repository ??= new IntroPaymentRepository();
        $this->stripe ??= new StripeCheckoutAdapter();
        $this->vault ??= new ProviderReferenceVault();
        $this->references ??= new ProviderIntegrationRepository();
        $this->payments ??= new IntroPaymentService($this->repository);
    }

    /**
     * @param array{intro_obligation_uid?:string} $input
     * @return array{state:string,reason_code:?string,obligation_uid:string}
     */
    public function reconcile(array $input): array {
        PaymentExecutionSupport::requireCapability(self::CAPABILITY);
        $actor = PaymentExecutionSupport::actor();
        if (array_keys($input) !== array('intro_obligation_uid')) throw new \InvalidArgumentException('checkout_reconciliation_unavailable');
        $uid = trim((string) ($input['intro_obligation_uid'] ?? ''));
        if (preg_match('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/D', $uid) !== 1) throw new \InvalidArgumentException('checkout_reconciliation_unavailable');
        $obligation = $this->repository->obligationByUid($uid);
        if (!$obligation) throw new \InvalidArgumentException('intro_payment_obligation_required');
        if (in_array((string) $obligation->state, array(IntroPaymentService::STATE_PAID, IntroPaymentService::STATE_REFUNDED), true)) {
            // A failed exception write from deferred-refund reconciliation is retried on the same
            // idempotent reconciliation request for both paid and later-refunded obligations.
            $this->payments->retryRejectedRefundReconciliationExceptions((int) $obligation->id);
            if ((string) $obligation->state === IntroPaymentService::STATE_PAID) {
                return $this->decide($obligation, self::DECISION_ALREADY_SETTLED, null, $actor);
            }
        }
        if (!in_array((string) $obligation->state, array(IntroPaymentService::STATE_PENDING, IntroPaymentService::STATE_FAILED), true)) {
            // A closed obligation is never reopened or settled by a manual recovery. The verified
            // webhook still records the captured evidence and raises the finance review.
            return $this->decide($obligation, self::DECISION_UNRESOLVED, 'intro_payment_state_conflict', $actor);
        }
        if (!is_object($this->stripe) || !method_exists($this->stripe, 'retrieve') || !method_exists($this->stripe, 'completionEvent')) {
            return $this->decide($obligation, self::DECISION_UNRESOLVED, 'checkout_provider_unconfigured', $actor);
        }

        $unresolved = 'provider_reference_unavailable';
        $expiredAttempt = null;
        $now = gmdate('Y-m-d H:i:s');
        foreach ($this->repository->sessionsForObligation((int) $obligation->id, self::MAX_ATTEMPTS) as $session) {
            try {
                $references = $this->storedReferences($session);
            } catch (\Throwable $error) {
                $unresolved = 'provider_reference_unavailable';
                continue;
            }
            if ($references === null) continue;
            $providerReference = (string) ($references['provider_object_reference'] ?? '');
            $mode = (string) ($session->provider_mode ?? StripeProviderMode::TEST);
            $provider = $this->stripe->retrieve($providerReference);
            if ((string) ($provider['state'] ?? '') === 'unavailable' || (string) ($provider['state'] ?? '') === 'not_found') {
                $unresolved = $this->boundedReason((string) ($provider['reason_code'] ?? ''));
                continue;
            }
            $correlation = $this->correlationProblem($obligation, $session, $provider, $providerReference, $mode);
            if ($correlation !== null) {
                $unresolved = $correlation;
                continue;
            }
            $state = (string) ($provider['state'] ?? '');
            if ($state === 'complete' && (string) ($provider['payment_state'] ?? '') === 'paid') {
                $event = $this->stripe->completionEvent($providerReference, (int) ($provider['session_created_at'] ?? 0));
                if ((string) ($event['state'] ?? '') !== 'found') {
                    $unresolved = $this->boundedReason((string) ($event['reason_code'] ?? ''));
                    continue;
                }
                $eventProblem = $this->eventProblem($provider, $event, $session, $mode);
                if ($eventProblem !== null) {
                    $unresolved = $eventProblem;
                    continue;
                }
                $result = $this->payments->recordProviderEvent(array(
                    'reference' => (string) $obligation->reference_code,
                    'provider_key' => self::PROVIDER_KEY,
                    'event_reference' => (string) $event['provider_reference'],
                    'event_kind' => 'payment_succeeded',
                    'amount_minor' => (int) $event['amount_minor'],
                    'currency' => strtoupper((string) $event['currency']),
                    'provider_occurred_at' => (string) $event['provider_occurred_at'],
                    'provider_mode' => $mode,
                ));
                if (empty($result['accepted'])) {
                    return $this->decide($obligation, self::DECISION_UNRESOLVED, $this->boundedReason((string) ($result['reason'] ?? '')), $actor);
                }
                return $this->decide($obligation, empty($result['idempotent']) ? self::DECISION_SETTLED : self::DECISION_ALREADY_SETTLED, null, $actor);
            }
            if ($state === 'expired' && (int) ($session->active_slot ?? 0) === 1 && in_array((string) $session->state, array('creating', 'open'), true)) {
                // Stripe closed the attempt before any payment: close the local projection so the
                // Student can start a fresh attempt. The obligation and its deadline are untouched.
                $expiredAttempt = (int) $session->id;
            } elseif ($state === 'open' || $state === 'complete') {
                // Still actionable at the provider: the Student may finish it, and nothing is
                // settled or released by guessing ahead of Stripe.
                $unresolved = 'provider_payment_unconfirmed';
            }
        }
        if ($expiredAttempt !== null) {
            try {
                $this->repository->begin();
                $this->repository->closeSession($expiredAttempt, 'expired', 'provider_session_expired', $now);
                $this->repository->commit();
            } catch (\Throwable $error) {
                $this->repository->rollback();
                return $this->decide($obligation, self::DECISION_UNRESOLVED, 'checkout_reconciliation_unavailable', $actor);
            }
            return $this->decide($obligation, self::DECISION_EXPIRED, 'provider_session_expired', $actor);
        }
        return $this->decide($obligation, self::DECISION_UNRESOLVED, $unresolved, $actor);
    }

    /** The exact local provider reference of one attempt, from the existing encrypted vault. */
    private function storedReferences(object $session): ?array {
        $mode = (string) ($session->provider_mode ?? StripeProviderMode::TEST);
        $digest = trim((string) ($session->provider_reference_digest ?? ''));
        if ($digest === '' || (int) ($session->id ?? 0) < 1) return null;
        $row = $this->references->projectionSecret('intro_checkout_session', (int) $session->id);
        if (!$row || (string) ($row->state ?? '') !== 'active') return null;
        $opened = $this->vault->open('intro_checkout_session', (int) $session->id, $row);
        $providerReference = (string) ($opened['provider_object_reference'] ?? '');
        if (!StripeProviderMode::checkoutReference($providerReference, $mode)) return null;
        if (!hash_equals($digest, PaymentExecutionIdempotency::reference($providerReference))) return null;
        return $opened;
    }

    /**
     * Stripe's facts must name exactly the local attempt, obligation, amount and mode. Any drift is
     * a refusal, never a settlement against a nearby record.
     */
    private function correlationProblem(object $obligation, object $session, array $provider, string $providerReference, string $mode): ?string {
        if (($provider['mode'] ?? $mode) !== $mode) return 'provider_session_mismatch';
        if (!hash_equals($providerReference, (string) ($provider['provider_reference'] ?? ''))) return 'provider_session_mismatch';
        if (!hash_equals((string) $session->uid, (string) ($provider['attempt_uid'] ?? ''))) return 'provider_session_mismatch';
        if (!hash_equals((string) $obligation->reference_code, (string) ($provider['obligation_reference'] ?? ''))) return 'provider_session_mismatch';
        if (trim((string) ($provider['account_reference'] ?? '')) === '') return 'provider_session_mismatch';
        if ((int) ($provider['amount_minor'] ?? -1) !== (int) $obligation->amount_minor) return 'provider_amount_mismatch';
        if (strtoupper((string) ($provider['currency'] ?? '')) !== strtoupper((string) $obligation->currency)) return 'provider_currency_mismatch';
        if ((int) $session->amount_minor !== (int) $obligation->amount_minor || strtoupper((string) $session->currency) !== strtoupper((string) $obligation->currency)) return 'provider_amount_mismatch';
        return null;
    }

    /** The success event must be the provider's own completion event for the same session and money. */
    private function eventProblem(array $provider, array $event, object $session, string $mode): ?string {
        if ((string) ($event['mode'] ?? $mode) !== $mode) return 'provider_event_mismatch';
        if (!hash_equals((string) $session->uid, (string) ($event['attempt_uid'] ?? ''))) return 'provider_event_mismatch';
        if (!hash_equals((string) $provider['obligation_reference'], (string) ($event['obligation_reference'] ?? ''))) return 'provider_event_mismatch';
        if (!hash_equals((string) $provider['account_reference'], (string) ($event['account_reference'] ?? ''))) return 'provider_event_mismatch';
        if ((int) ($event['amount_minor'] ?? -1) !== (int) $provider['amount_minor']) return 'provider_event_mismatch';
        if (strtoupper((string) ($event['currency'] ?? '')) !== strtoupper((string) $provider['currency'])) return 'provider_event_mismatch';
        if (preg_match('/^evt_[A-Za-z0-9]+$/D', (string) ($event['provider_reference'] ?? '')) !== 1) return 'provider_event_mismatch';
        if (!is_string($event['provider_occurred_at'] ?? null) || trim((string) $event['provider_occurred_at']) === '') return 'provider_event_mismatch';
        return null;
    }

    private function boundedReason(string $reason): string {
        $reason = strtolower(trim($reason));
        if (preg_match('/^[a-z0-9_]{1,64}$/D', $reason) !== 1) return 'provider_reconciliation_unavailable';
        if (!in_array($reason, array(
            'provider_unavailable', 'provider_request_rejected', 'provider_response_unusable',
            'provider_session_not_found', 'provider_reference_invalid', 'checkout_provider_unconfigured',
            'provider_payment_unconfirmed', 'provider_success_event_not_found',
            'provider_session_mismatch', 'provider_event_mismatch',
            'provider_amount_mismatch', 'provider_currency_mismatch', 'provider_reference_unavailable',
            'intro_payment_amount_required', 'intro_payment_amount_mismatch', 'intro_payment_currency_mismatch',
            'intro_payment_state_conflict', 'intro_payment_refund_exceeds_amount',
            'checkout_reconciliation_unavailable', 'provider_event_search_incomplete',
        ), true)) return 'provider_reconciliation_unavailable';
        return $reason;
    }

    /**
     * Record the recovery decision through the existing append-only audit authority, then return it.
     * The canonical payment evidence, when one was recovered, is the `intro_payment_events` row the
     * intro payment authority wrote; this row records only what the operator's recovery decided.
     */
    private function decide(object $obligation, string $state, ?string $reason, int $actor): array {
        $now = gmdate('Y-m-d H:i:s');
        $digest = hash('sha256', 'dzn-intro-payment-reconcile:' . (string) $obligation->uid . ':' . $state . ':' . (string) $reason);
        try {
            if (!$this->repository->auditByDigest($digest)) {
                $this->repository->insertAudit(array(
                    'aggregate_type' => 'intro_payment_obligation', 'aggregate_id' => (int) $obligation->id,
                    'event_type' => 'intro_payment_reconciled', 'actor_type' => 'administrator', 'actor_id' => $actor,
                    'reason_code' => $reason === null ? $state : $reason,
                    'safe_detail' => (string) json_encode(array('decision' => $state, 'reason_code' => $reason)),
                    'idempotency_key' => $digest, 'occurred_at' => $now,
                ));
            }
        } catch (\Throwable $error) {
            // A concurrent recovery may have written the same idempotent audit row.
            if (!$this->repository->auditByDigest($digest)) throw $error;
        }
        return array('state' => $state, 'reason_code' => $reason, 'obligation_uid' => (string) $obligation->uid);
    }
}
