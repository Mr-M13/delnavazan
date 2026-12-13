<?php
namespace Delnavazan\Platform\Core\Application\Finance\Intro;

use Delnavazan\Platform\Core\Application\PaymentExecution\{PaymentExecutionIdempotency,StripeProviderMode};
use Delnavazan\Platform\Core\Application\ProviderReferenceVault;
use Delnavazan\Platform\Core\Infrastructure\Repository\{IntroPaymentRepository,ProviderIntegrationRepository};
use Delnavazan\Platform\Integrations\Payment\Stripe\StripeCheckoutAdapter;

/**
 * Read-only proof that an original hosted Checkout can no longer take money before a rebook.
 *
 * The rebook transaction must never expire a Checkout at the provider before the replacement has
 * committed: a later refusal would leave the original lesson alive but its payment page dead. This
 * preflight therefore performs provider reads only, before the transaction starts. A hosted attempt
 * is refused unless the payment adapter reports that exact session `expired` with payment state
 * `unpaid`. A local timestamp, a local close state or a `not_found` response is not evidence that
 * the session is terminal and unpaid. Every unavailable or ambiguous read refuses the rebook, and no
 * method here writes local or provider state.
 */
final class IntroCheckoutRebookPreflight {
    public function __construct(
        private ?IntroPaymentRepository $repository = null,
        private ?object $stripe = null,
        private ?object $vault = null,
        private ?object $references = null
    ) {
        $this->repository ??= new IntroPaymentRepository();
        $this->stripe ??= new StripeCheckoutAdapter();
        $this->vault ??= new ProviderReferenceVault();
        $this->references ??= new ProviderIntegrationRepository();
    }

    /**
     * @return array{eligible:bool,reason:?string,proof:string,obligation_id:int,session_id:int,not_payable:bool,history_digest?:string}
     */
    public function resolve(int $bookingRequestId, string $now): array {
        $none = array('eligible' => true, 'reason' => null, 'proof' => 'no_obligation', 'obligation_id' => 0, 'session_id' => 0, 'not_payable' => true);
        if ($bookingRequestId < 1) return $none;
        $obligation = $this->repository->obligationByBookingRequest($bookingRequestId);
        if ($obligation === null) {
            if ($this->repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
            return $none;
        }
        $obligationId = (int) $obligation->id;
        if (in_array((string) $obligation->state, array(IntroPaymentService::STATE_PAID, IntroPaymentService::STATE_REFUNDED), true)
            || $obligation->paid_at !== null
            || $obligation->refunded_at !== null) {
            return $this->refuse('intro_rebook_payment_exists', 'payment_recorded', $obligationId, 0);
        }
        $attempts = $this->repository->checkoutAttemptsForObligation($obligationId);
        if ($this->repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        $activeSessionId = 0;
        $activeCount = 0;
        foreach ($attempts as $attempt) {
            if ((int) ($attempt->active_slot ?? 0) === 1) {
                $activeCount++;
                $activeSessionId = (int) $attempt->id;
            }
            $refusal = $this->proveAttempt($obligationId, $attempt);
            if ($refusal !== null) return $refusal;
        }
        if ($activeCount > 1) {
            return $this->refuse('intro_rebook_checkout_unverified', 'multiple_active_attempts', $obligationId, $activeSessionId);
        }
        return array(
            'eligible' => true, 'reason' => null,
            'proof' => $attempts === array() ? 'no_checkout_attempt' : 'all_checkout_attempts_terminal_unpaid',
            'obligation_id' => $obligationId, 'session_id' => $activeSessionId, 'not_payable' => true,
            'history_digest' => IntroPaymentService::checkoutHistoryDigest($attempts),
        );
    }

    /**
     * Prove one historical attempt terminal and unpaid. A local expiry, failure or close state is
     * never enough: every attempt with a provider identity is read back read-only, and an attempt
     * without a provider identity is refused because it may still have reached Stripe.
     *
     * @return array{eligible:bool,reason:?string,proof:string,obligation_id:int,session_id:int,not_payable:bool}|null
     */
    private function proveAttempt(int $obligationId, object $attempt): ?array {
        $sessionId = (int) ($attempt->id ?? 0);
        $state = (string) ($attempt->state ?? '');
        if ($state === 'completed') {
            return $this->refuse('intro_rebook_payment_exists', 'local_checkout_completed', $obligationId, $sessionId);
        }
        if ($state === 'creating') {
            return $this->refuse('intro_rebook_checkout_active', 'checkout_creation_in_flight', $obligationId, $sessionId);
        }
        if (!is_object($this->stripe) || !method_exists($this->stripe, 'retrieve')) {
            return $this->refuse('intro_rebook_checkout_unverified', 'checkout_provider_unconfigured', $obligationId, $sessionId);
        }
        try {
            $references = $this->storedReferences($attempt);
        } catch (\Throwable) {
            return $this->refuse('intro_rebook_checkout_unverified', 'checkout_reference_unavailable', $obligationId, $sessionId);
        }
        if ($references === null) {
            return $this->refuse('intro_rebook_checkout_unverified', 'checkout_reference_unavailable', $obligationId, $sessionId);
        }
        $providerReference = (string) ($references['provider_object_reference'] ?? '');
        $provider = $this->stripe->retrieve($providerReference);
        $providerState = (string) ($provider['state'] ?? 'unavailable');
        $paymentState = (string) ($provider['payment_state'] ?? '');
        if (in_array($providerState, array('complete', 'expired'), true) && $paymentState === 'paid') {
            return $this->refuse('intro_rebook_payment_exists', 'provider_payment_captured', $obligationId, $sessionId);
        }
        // Only positive evidence that this exact session is expired and unpaid is proof. A 404 for
        // a previously issued session is ambiguous: the reference may be missing, mis-scoped or
        // deleted while the hosted page still settled, so it must fail closed.
        if ($providerState === 'expired' && $paymentState === 'unpaid') return null;
        if ($providerState === 'not_found') {
            return $this->refuse('intro_rebook_checkout_unverified', 'provider_session_not_found', $obligationId, $sessionId);
        }
        if ($providerState === 'open' || $providerState === 'complete') {
            return $this->refuse('intro_rebook_checkout_active', 'provider_session_actionable', $obligationId, $sessionId);
        }
        return $this->refuse('intro_rebook_checkout_unverified', 'provider_status_unavailable', $obligationId, $sessionId);
    }

    /**
     * @return array{eligible:bool,reason:?string,proof:string,obligation_id:int,session_id:int,not_payable:bool}
     */
    private function refuse(string $reason, string $proof, int $obligationId, int $sessionId): array {
        return array('eligible' => false, 'reason' => $reason, 'proof' => $proof, 'obligation_id' => $obligationId, 'session_id' => $sessionId, 'not_payable' => false);
    }

    /**
     * The exact local provider reference of one active attempt, from the existing encrypted vault.
     *
     * @return array<string,mixed>|null
     */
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
}
