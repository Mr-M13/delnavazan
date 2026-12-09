<?php
namespace Delnavazan\Platform\Core\Application\Checkout;

/**
 * Customer checkout transport only. This port cannot settle commercial truth.
 * Settlement remains owned by verified provider evidence and CommercialPaymentService.
 */
interface CheckoutSessionPort {
    /**
     * Refusal reasons that prove no hosted session exists. A transport that cannot even attempt a
     * provider call refuses here, so these must be reported as unavailable — never as an ambiguous
     * pending payment that leaves a Student waiting for a session that will never appear.
     */
    public const DEFINITIVE_REFUSALS=array('checkout_provider_unconfigured','checkout_live_readiness_stale','provider_request_rejected');
    public function key():string;
    /** @return array{state:string,redirect_url:?string,provider_reference:?string,expires_at:?string,reason_code:?string} */
    public function create(CheckoutRequest $request):array;
    /** @return array{state:string,payment_state:?string,provider_reference:?string,session_created_at:?int,amount_minor:?int,currency:?string,obligation_reference:?string,attempt_uid:?string,account_reference:?string,reason_code:?string} */
    public function retrieve(string $providerReference):array;
    /** @return array{state:string,provider_reference:?string,provider_occurred_at:?string,amount_minor:?int,currency:?string,obligation_reference:?string,attempt_uid:?string,account_reference:?string,reason_code:?string} */
    public function completionEvent(string $providerReference,int $sessionCreatedAt):array;
    /**
     * Expire one exact Checkout Session so its hosted page can no longer be paid.
     * `expired` and `not_found` are safe to supersede; `complete` and `terminal` must block.
     * @return array{state:string,provider_reference:?string,status:?string,reason_code:?string}
     */
    public function expire(string $providerReference):array;
}
