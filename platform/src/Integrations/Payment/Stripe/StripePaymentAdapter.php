<?php
namespace Delnavazan\Platform\Integrations\Payment\Stripe;

use Delnavazan\Platform\Core\Application\PaymentExecution\{DispatchDescriptorPreflight,PaymentExecutionDispatchSeal,PaymentExecutionIdempotency,PaymentExecutionOutcome,PaymentExecutionPort,PaymentExecutionRequest,PaymentExecutionRule,PaymentExecutionSupport,PaymentSecretVault,ProviderDispatchCapability,ProviderDispatchDescriptor,ProviderReferenceClaims,StripeProviderMode};
use Delnavazan\Platform\Core\Infrastructure\Repository\{PaymentProviderRepository,PaymentSecretRepository};

/**
 * The Stripe execution adapter (contract §5.4).
 *
 * No Stripe SDK dependency is added: the adapter performs provider HTTP itself through
 * `wp_remote_post()`/`wp_remote_get()` with `redirection => 0`, a bounded body, no user-supplied URL and
 * the structural `DISPATCH_CALL_TIMEOUT_SECONDS` timeout, and every returned error body is redacted
 * before it can reach a log or an exception. It never decides eligibility, never computes an amount from
 * a provider response, never writes commercial storage and never retries delivery of a customer message.
 *
 * Outbound execution requires an active, encrypted credential for the account's own mode. Live mode is
 * additionally gated by the dashboard activation record and the locked provider authority, so the
 * adapter can never assemble a live request merely because a key exists.
 */
final class StripePaymentAdapter implements PaymentExecutionPort {
    public const PROVIDER_KEY='stripe';
    /** Opened, bound and not-yet-consumed dispatch capabilities, keyed by capability digest. One-use. */
    private array $openCapabilities=array();
    private int $outboundCalls=0;

    public function __construct(
        private ?PaymentProviderRepository $providers=null,
        private ?PaymentSecretRepository $secrets=null,
        private ?PaymentSecretVault $vault=null
    ){
        $this->providers??=new PaymentProviderRepository();
        $this->secrets??=new PaymentSecretRepository();
        $this->vault??=new PaymentSecretVault($this->secrets,$this->providers);
    }

    public function key():string{return self::PROVIDER_KEY;}
    public function supports(PaymentExecutionRequest $request):bool{
        return $request->providerKey()===self::PROVIDER_KEY
            &&PaymentExecutionRule::operation($request->operation())!==null
            &&PaymentExecutionRule::mode($request->mode())!==null;
    }
    /** How many outbound requests this adapter has issued in this instance. */
    public function outboundCalls():int{return $this->outboundCalls;}

    public function sealDispatchDescriptor(PaymentExecutionRequest $request,ProviderReferenceClaims $claims):ProviderDispatchDescriptor{
        $objects=array();
        foreach(PaymentExecutionRule::operationReferences($request->operation()) as $canonicalKind=>$objectKind){
            $reference=$claims->objectReference($canonicalKind);
            if($reference===null)throw new \InvalidArgumentException('dispatch_descriptor_incomplete');
            $objects[$canonicalKind]=$reference;
        }
        $payload=array(
            'provider_account_reference'=>$claims->providerAccountReference(),
            'provider_object_references'=>$objects,
            'operation'=>$request->operation(),'provider_key'=>$request->providerKey(),'mode'=>$request->mode(),
            'student_id'=>$request->studentId(),'purchase_id'=>$request->purchaseId(),'obligation_id'=>$request->obligationId(),
            'collection_intent_id'=>$request->collectionIntentId(),'renewal_cycle_id'=>$request->renewalCycleId(),
            'amount_minor'=>$request->amountMinor(),'currency'=>$request->currency(),
            'idempotency_key'=>$request->idempotencyKey(),'sealed_at'=>PaymentExecutionSupport::now(),
            'command_key_digest'=>$request->commandKeyDigest(),'idempotency_key_digest'=>$request->idempotencyKeyDigest(),
        );
        return PaymentExecutionDispatchSeal::seal($payload,PaymentExecutionDispatchSeal::keyVersion());
    }

    public function preflightDispatchDescriptor(PaymentExecutionRequest $request,ProviderDispatchDescriptor $descriptor,string $expectedClaimIdempotencyKeyDigest):DispatchDescriptorPreflight{
        $fields=PaymentExecutionDispatchSeal::open($descriptor,PaymentExecutionDispatchSeal::keyVersion());
        if($fields===null)return DispatchDescriptorPreflight::unavailable();
        $sealedCommand=(string)($fields['command_key_digest']??'');
        $sealedClaim=(string)($fields['idempotency_key_digest']??'');
        // The claim half of the binding is an explicit expectation, never inferred from the envelope.
        if(!hash_equals($sealedCommand,$request->commandKeyDigest()))return DispatchDescriptorPreflight::unavailable();
        if(!hash_equals($sealedClaim,$expectedClaimIdempotencyKeyDigest))return DispatchDescriptorPreflight::unavailable();
        if(!hash_equals($sealedClaim,$request->idempotencyKeyDigest()))return DispatchDescriptorPreflight::unavailable();
        if((string)($fields['provider_key']??'')!==$request->providerKey())return DispatchDescriptorPreflight::unavailable();
        $capability=new ProviderDispatchCapability(PaymentExecutionIdempotency::capability(bin2hex(random_bytes(16))));
        $this->openCapabilities[$capability->digest()]=array('fields'=>$fields,'requested_at'=>$request->requestedAt());
        return DispatchDescriptorPreflight::ok($sealedCommand,$sealedClaim,$capability);
    }

    public function submit(PaymentExecutionRequest $request,ProviderDispatchCapability $capability):PaymentExecutionOutcome{
        return $this->invoke($request,$capability,'submit');
    }
    public function cancel(PaymentExecutionRequest $request,ProviderDispatchCapability $capability):PaymentExecutionOutcome{
        return $this->invoke($request,$capability,'cancel');
    }
    public function reconcile(PaymentExecutionRequest $request,ProviderDispatchCapability $capability):PaymentExecutionOutcome{
        return $this->invoke($request,$capability,'reconcile');
    }

    private function invoke(PaymentExecutionRequest $request,ProviderDispatchCapability $capability,string $operation):PaymentExecutionOutcome{
        // The capability is one-use and adapter-owned: an unconsumable one issues no request at all.
        $digest=$capability->digest();
        if(!isset($this->openCapabilities[$digest]))return new PaymentExecutionOutcome('not_attempted','dispatch_descriptor_unavailable',null,null);
        $fields=$this->openCapabilities[$digest]['fields'];
        unset($this->openCapabilities[$digest]);
        if((string)($fields['operation']??'')!==$request->operation())return new PaymentExecutionOutcome('not_attempted','dispatch_descriptor_unavailable',null,null);
        $account=$this->providers->account($request->providerAccountId());
        if(!$account)return new PaymentExecutionOutcome('invalid_request','provider_account_inactive',null,null);
        if((string)$account->state!=='active')return new PaymentExecutionOutcome('invalid_request','provider_account_inactive',null,null);
        if((string)$account->execution_state!=='enabled')return new PaymentExecutionOutcome('invalid_request','provider_execution_disabled',null,null);
        if((string)$account->credential_state!=='configured')return new PaymentExecutionOutcome('unavailable','provider_credentials_unconfigured',null,null);
        $mode=(string)$account->mode;
        if($mode==='live'){
            $activation=StripeProviderMode::activation();
            // Hosted Checkout is the only reviewed live charging boundary in this release. The generic
            // recurring worker remains behind the original compile-time allowlist as well as activation;
            // a credential and dashboard activation can never make its incomplete protocol reachable.
            if(!in_array((string)$account->provider_key,PaymentExecutionRule::LIVE_EXECUTION_PROVIDERS,true)
                ||!PaymentExecutionRule::liveExecutionAuthorised((string)$account->provider_key)||!StripeProviderMode::liveActive()
                ||$activation['account_id']!==(int)$account->id)
                return new PaymentExecutionOutcome('invalid_request','live_execution_not_authorised',null,null);
        }
        $secret=$this->secrets->activeSecret('stripe','api_key',(int)$account->id,$mode);
        if(!$secret)return new PaymentExecutionOutcome('unavailable','provider_credentials_unconfigured',null,null);
        $key=$this->vault->reveal((int)$secret->id,'api_key','stripe');
        if(!is_string($key)||preg_match(StripeProviderMode::apiKeyPattern($mode),$key)!==1)
            return new PaymentExecutionOutcome('unavailable','provider_credentials_unconfigured',null,null);
        try{
            return $this->outbound($fields,$operation,$key);
        }finally{unset($key);}
    }

    /**
     * Stripe's own card-failure family. Only these codes may ever be recorded as a customer decline.
     * https://docs.stripe.com/declines/codes
     */
    private const CARD_DECLINE_CODES=array(
        'card_declined','expired_card','incorrect_cvc','incorrect_number','incorrect_zip','invalid_cvc',
        'invalid_expiry_month','invalid_expiry_year','invalid_number','card_not_supported',
        'currency_not_supported','duplicate_charge','fraud','issuer_not_available','lost_card',
        'pickup_card','restricted_card','revocation_of_authorization','security_violation','stolen_card',
        'transaction_not_allowed','withdrawal_count_limit_exceeded','processing_error',
    );

    /**
     * The single outbound path, authenticated with the account's own mode-scoped key.
     *
     * The URL is derived from the controlled operation alone. `submit_collection` creates the intent,
     * `cancel_collection` cancels the already-stored intent through its own `/cancel` endpoint (it never
     * posts a second intent), and `reconcile_collection` reads that stored intent. The request body and
     * headers are otherwise identical, so the idempotency key and the call timeout are preserved.
     */
    private function outbound(array $fields,string $operation,string $apiKey):PaymentExecutionOutcome{
        if(!function_exists('wp_remote_post')||!function_exists('wp_remote_get'))return new PaymentExecutionOutcome('unavailable','provider_unavailable',null,null);
        $command=(string)($fields['operation']??'');
        $intentReference=(string)($fields['provider_object_references']['obligation']??'');
        $cancelling=$command==='cancel_collection';
        // Cancelling a collection without its stored intent is a malformed command: no request is sent,
        // so the provider can never receive a cancel for an empty object name.
        if($cancelling&&$intentReference==='')return new PaymentExecutionOutcome('invalid_request','provider_request_rejected',null,null);
        $intentPath='payment_intents/'.rawurlencode($intentReference);
        $url=match($command){
            'reconcile_collection'=>'https://api.stripe.com/v1/'.$intentPath,
            'cancel_collection'=>'https://api.stripe.com/v1/'.$intentPath.'/cancel',
            default=>'https://api.stripe.com/v1/payment_intents',
        };
        $headers=array(
            'Authorization'=>'Basic '.base64_encode($apiKey.':'),
            'Idempotency-Key'=>(string)$fields['idempotency_key'],
            'Accept'=>'application/json',
        );
        $this->outboundCalls++;
        // A cancel takes no amount or currency: the intent it names already owns them.
        $payload=$cancelling?array():array('amount'=>(int)$fields['amount_minor'],'currency'=>strtolower((string)$fields['currency']));
        $response=$operation==='reconcile'
            ?wp_remote_get($url,array('timeout'=>PaymentExecutionRule::DISPATCH_CALL_TIMEOUT_SECONDS,'redirection'=>0,'sslverify'=>true,'headers'=>$headers))
            :wp_remote_post($url,array('timeout'=>PaymentExecutionRule::DISPATCH_CALL_TIMEOUT_SECONDS,'redirection'=>0,'sslverify'=>true,'body'=>$payload,'headers'=>$headers));
        if(function_exists('is_wp_error')&&is_wp_error($response))return new PaymentExecutionOutcome('unavailable','provider_unavailable',null,null);
        $code=(int)(function_exists('wp_remote_retrieve_response_code')?wp_remote_retrieve_response_code($response):0);
        $body=function_exists('wp_remote_retrieve_body')?(string)wp_remote_retrieve_body($response):'';
        $decoded=json_decode($body,true);
        if(!is_array($decoded))return new PaymentExecutionOutcome('unavailable','provider_response_unusable',null,null);
        if($code>=200&&$code<300){
            $reference=isset($decoded['id'])&&is_string($decoded['id'])?$decoded['id']:null;
            return new PaymentExecutionOutcome('accepted_by_provider','provider_accepted',$reference,gmdate('Y-m-d H:i:s'));
        }
        return $this->failureOutcome($code,$decoded);
    }

    /**
     * Provider error classification. An authority, throttling, transport or provider-side failure is
     * never the customer's decline: it is recorded as `unavailable`. A well-formed request that Stripe
     * rejected for its own shape is `invalid_request`. Only Stripe's card-failure family is `declined`.
     */
    private function failureOutcome(int $code,array $decoded):PaymentExecutionOutcome{
        if($code===0||$code===401||$code===403||$code===408||$code===429||$code>=500)
            return new PaymentExecutionOutcome('unavailable','provider_unavailable',null,null);
        $error=isset($decoded['error'])&&is_array($decoded['error'])?$decoded['error']:array();
        $type=isset($error['type'])&&is_string($error['type'])?$error['type']:'';
        $declineCode=isset($error['decline_code'])&&is_string($error['decline_code'])?$error['decline_code']:'';
        $providerCode=isset($error['code'])&&is_string($error['code'])?$error['code']:'';
        if($declineCode!==''||($type==='card_error'&&in_array($providerCode,self::CARD_DECLINE_CODES,true)))
            return new PaymentExecutionOutcome('declined','provider_declined',null,null);
        return new PaymentExecutionOutcome('invalid_request','provider_request_rejected',null,null);
    }

    /** Redaction helper: no provider error body, credential or key-shaped token may reach a log. */
    public static function redact(string $text):string{
        $redacted=preg_replace('/\b(sk|pk|rk)_[A-Za-z0-9_]{4,}\b/','[REDACTED_SECRET]',$text)??$text;
        $redacted=preg_replace('/\bwhsec_[A-Za-z0-9_]{4,}\b/','[REDACTED_SECRET]',$redacted)??$redacted;
        return preg_replace('/(?i)(authorization|stripe-signature)\s*[:=]\s*\S+/','[REDACTED_SECRET]',$redacted)??$redacted;
    }
}
