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
 * preflight therefore performs provider reads only, before the transaction starts. A session whose
 * recorded provider expiry has passed is already not payable; an earlier open session is refused
 * unless the payment adapter reports it `expired` or `not_found`. Every unavailable or ambiguous
 * read refuses the rebook, and no method here writes local or provider state.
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
     * @return array{eligible:bool,reason:?string,proof:string,obligation_id:int,session_id:int,not_payable:bool}
     */
    public function resolve(int $bookingRequestId, string $now): array {
        $none = array('eligible' => true, 'reason' => null, 'proof' => 'no_obligation', 'obligation_id' => 0, 'session_id' => 0, 'not_payable' => true);
        if ($bookingRequestId < 1) return $none;
        $now = trim($now) !== '' ? trim($now) : gmdate('Y-m-d H:i:s');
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
        $session = $this->repository->activeSession($obligationId);
        if ($session === null) {
            if ($this->repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
            return array('eligible' => true, 'reason' => null, 'proof' => 'no_active_checkout', 'obligation_id' => $obligationId, 'session_id' => 0, 'not_payable' => true);
        }
        $sessionId = (int) $session->id;
        if (!in_array((string) $session->state, array('creating', 'open'), true)) {
            return $this->refuse('intro_rebook_checkout_unverified', 'checkout_state_unknown', $obligationId, $sessionId);
        }
        $expiresAt = trim((string) ($session->expires_at ?? ''));
        if ($expiresAt !== '' && $expiresAt <= $now) {
            // The provider recorded this expiry when the session was created; a session past it is
            // no longer payable. This local fact avoids a provider call for an already-dead page.
            return array('eligible' => true, 'reason' => null, 'proof' => 'recorded_expiry_passed', 'obligation_id' => $obligationId, 'session_id' => $sessionId, 'not_payable' => true);
        }
        if ((string) $session->state === 'creating') {
            // A session still being created has no readable provider status yet.
            return $this->refuse('intro_rebook_checkout_unverified', 'checkout_creation_in_flight', $obligationId, $sessionId);
        }
        if (!is_object($this->stripe) || !method_exists($this->stripe, 'retrieve')) {
            return $this->refuse('intro_rebook_checkout_unverified', 'checkout_provider_unconfigured', $obligationId, $sessionId);
        }
        try {
            $references = $this->storedReferences($session);
        } catch (\Throwable) {
            return $this->refuse('intro_rebook_checkout_unverified', 'checkout_reference_unavailable', $obligationId, $sessionId);
        }
        if ($references === null) {
            return $this->refuse('intro_rebook_checkout_unverified', 'checkout_reference_unavailable', $obligationId, $sessionId);
        }
        $providerReference = (string) ($references['provider_object_reference'] ?? '');
        $provider = $this->stripe->retrieve($providerReference);
        $state = (string) ($provider['state'] ?? 'unavailable');
        $paymentState = (string) ($provider['payment_state'] ?? '');
        if ($state === 'expired' || $state === 'not_found') {
            return array('eligible' => true, 'reason' => null, 'proof' => 'provider_not_payable', 'obligation_id' => $obligationId, 'session_id' => $sessionId, 'not_payable' => true);
        }
        if ($state === 'complete' && $paymentState === 'paid') {
            return $this->refuse('intro_rebook_payment_exists', 'provider_payment_captured', $obligationId, $sessionId);
        }
        if ($state === 'open' || $state === 'complete') {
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
