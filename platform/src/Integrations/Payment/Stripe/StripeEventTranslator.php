<?php
namespace Delnavazan\Platform\Integrations\Payment\Stripe;

use Delnavazan\Platform\Core\Application\PaymentExecution\{PaymentExecutionIdempotency,ProviderEventEnvelope,ProviderEventTranslator,ProviderVerificationContext,SignatureVerdict,StripeProviderMode};

/**
 * Stripe event normalisation (contract §10).
 *
 * The translator recognises a controlled set of Stripe event types and normalises them into the
 * provider-neutral vocabulary. It writes nothing: the intake service submits the resulting facts to the
 * existing R1 evidence boundary, which alone decides acceptance. Amounts are passed through exactly as
 * observed — never rounded, converted or filtered — so R1's own comparison records any mismatch. The
 * raw payload is never stored; only its digest and the raw type digest survive.
 */
final class StripeEventTranslator implements ProviderEventTranslator {
    public const PROVIDER_KEY='stripe';
    /** Normalised type → the raw Stripe types that carry it. */
    private const TYPE_MAP=array(
        'payment_succeeded'=>array('payment_intent.succeeded','charge.succeeded','invoice.paid','checkout.session.completed','checkout.session.async_payment_succeeded'),
        'payment_failed'=>array('payment_intent.payment_failed','charge.failed','invoice.payment_failed','checkout.session.async_payment_failed'),
        'payment_requires_action'=>array('payment_intent.processing','payment_intent.requires_action'),
        'refund_recorded'=>array('charge.refunded','refund.created','refund.updated'),
        'chargeback_recorded'=>array('charge.dispute.created','charge.dispute.updated','charge.dispute.closed'),
        'mandate_recorded'=>array('setup_intent.succeeded','payment_method.attached','mandate.updated'),
    );
    /** Provider recurring semantics stay an explicit owner decision: recorded, never acted upon (T-D9). */
    private const RECURRING_UNRESOLVED_PREFIXES=array('customer.subscription.','invoice.upcoming','invoice.created');
    private const METHOD_FAMILIES=array('card','bank_redirect','direct_debit','wallet','other');
    /**
     * The events the deployed adapter needs for the customer Checkout and refund path.
     *
     * The dashboard derives the displayed subscription list from this adapter instead of hardcoding a
     * second list. A live destination must subscribe to at least these; additional supported events are
     * shown separately and are safe because translation stays provider-neutral and evidence is validated.
     */
    private const REQUIRED_WEBHOOK_EVENTS=array(
        'checkout.session.completed','checkout.session.async_payment_succeeded','checkout.session.async_payment_failed',
        'payment_intent.succeeded','payment_intent.payment_failed','charge.refunded','refund.created','refund.updated',
        'charge.dispute.created','charge.dispute.updated','charge.dispute.closed',
    );

    public function __construct(private ?StripeSignatureVerifier $verifier=null){$this->verifier??=new StripeSignatureVerifier();}

    public function key():string{return self::PROVIDER_KEY;}

    public function verify(string $rawBody,array $headers,ProviderVerificationContext $context):SignatureVerdict{
        return $this->verifier->verify($rawBody,$headers,$context);
    }

    /** The live destination's minimum event subscription, derived from this adapter. */
    public static function requiredWebhookEvents():array{return self::REQUIRED_WEBHOOK_EVENTS;}
    /** Every raw Stripe event type this adapter can translate, for the dashboard list. */
    public static function supportedRawTypes():array{
        $types=array();
        foreach(self::TYPE_MAP as $rawTypes)foreach($rawTypes as $rawType)$types[$rawType]=true;
        return array_keys($types);
    }

    public function translate(string $rawBody,array $headers,ProviderVerificationContext $context,string $receivedAt):array{
        $decoded=json_decode($rawBody,true);
        if(!is_array($decoded))return array();
        $rawType=isset($decoded['type'])&&is_string($decoded['type'])?$decoded['type']:'';
        if($rawType==='')return array();
        $eventReference=isset($decoded['id'])&&is_string($decoded['id'])?$decoded['id']:'';
        if($eventReference==='')return array();
        $object=isset($decoded['data']['object'])&&is_array($decoded['data']['object'])?$decoded['data']['object']:array();
        if(!StripeProviderMode::member((string)$context->mode()))return array();
        // Test and live evidence may never cross modes, whatever endpoint received the delivery. Stripe
        // events always carry a top-level livemode; a Checkout object may also carry it for compatibility
        // with older payload shapes. A non-Checkout event without the envelope flag fails closed.
        $eventLive=array_key_exists('livemode',$decoded)?$decoded['livemode']:($object['livemode']??null);
        if($eventLive!==null&&!is_bool($eventLive))return array();
        if($eventLive===null&&!str_starts_with($rawType,'checkout.session.'))return array();
        if($context->mode()===StripeProviderMode::LIVE&&$eventLive!==true)return array();
        if($context->mode()===StripeProviderMode::TEST&&$eventLive!==false)return array();
        if(str_starts_with($rawType,'checkout.session.')
            && (($object['object']??'')!=='checkout.session'||($object['mode']??'')!=='payment'
                ||($object['livemode']??null)!==($context->mode()===StripeProviderMode::LIVE)
                ||!StripeProviderMode::checkoutReference((string)($object['id']??''),(string)$context->mode())))return array();
        if($rawType==='checkout.session.completed'&&(string)($object['status']??'')!=='complete')return array();
        $metadata=isset($object['metadata'])&&is_array($object['metadata'])?$object['metadata']:array();
        $eventType=$this->checkoutSessionEventType($rawType,$object);
        // Refund and dispute lifecycle states are provider-authoritative facts. Pending and failed
        // refunds and pending or reversed disputes are recorded as durable non-money events; only a
        // succeeded refund or a lost (accepted) dispute can create financial evidence.
        if($this->isRefund($rawType))$eventType=$this->refundLifecycleEventType($rawType,$object);
        if($this->isDispute($rawType))$eventType=$this->disputeLifecycleEventType($object);
        return array(new ProviderEventEnvelope(
            $context->providerKey(),$eventReference,$eventType,$rawType,
            PaymentExecutionIdempotency::payloadDigest($rawBody),$this->occurredAt($decoded,$rawType,$object),
            $this->amount($object,$rawType),$this->currency($object),$this->reference($metadata,'obligation_reference'),
            $this->reference($metadata,'provider_account_reference'),
            isset($object['id'])&&is_string($object['id'])?$object['id']:null,$this->methodFamily($object),
            $this->evidenceReference($rawType,$object),$this->relatedObjectReferences($object),
            $this->eventCreatedAt($decoded)
        ));
    }

    /** Map one raw Stripe type into the controlled normalised vocabulary. */
    public function normaliseType(string $rawType):string{
        foreach(self::TYPE_MAP as $normalised=>$rawTypes)if(in_array($rawType,$rawTypes,true))return $normalised;
        foreach(self::RECURRING_UNRESOLVED_PREFIXES as $prefix)if(str_starts_with($rawType,$prefix))return 'provider_recurring_semantics_unresolved';
        return 'unrecognised_provider_event';
    }

    /** Completion alone is not payment evidence: unpaid Checkout Sessions remain attempt facts. */
    private function checkoutSessionEventType(string $rawType,array $object):string{
        if(in_array($rawType,array('checkout.session.completed','checkout.session.async_payment_succeeded'),true)
            &&(string)($object['payment_status']??'')!=='paid')return 'payment_requires_action';
        return $this->normaliseType($rawType);
    }

    /** Card, wallets and bank redirects are recorded as a neutral method family, never as authority. */
    public function methodFamily(array $object):string{
        $type='';
        if(isset($object['payment_method_details']['type'])&&is_string($object['payment_method_details']['type']))$type=$object['payment_method_details']['type'];
        elseif(isset($object['payment_method_types'][0])&&is_string($object['payment_method_types'][0]))$type=$object['payment_method_types'][0];
        elseif(isset($object['type'])&&is_string($object['type']))$type=$object['type'];
        $family=match($type){
            'card','card_present'=>'card',
            'ideal','bancontact','sofort','giropay','eps'=>'bank_redirect',
            'sepa_debit','acss_debit','bacs_debit','au_becs_debit'=>'direct_debit',
            'link','apple_pay','google_pay','paypal'=>'wallet',
            default=>'other',
        };
        return in_array($family,self::METHOD_FAMILIES,true)?$family:'other';
    }

    private function occurredAt(array $decoded,string $rawType,array $object):?string{
        // Refund and dispute occurrence is the refund/dispute's own creation instant, not the
        // delivery instant and not the charge's creation. That is what makes `charge.refunded`,
        // `refund.created` and `refund.updated` converge on one evidence fact.
        $created=$this->objectCreatedAt($rawType,$object);
        if($created!==null)return $created;
        foreach(array('created','created_at') as $key)if(isset($decoded[$key])&&is_numeric($decoded[$key]))return gmdate('Y-m-d H:i:s',(int)$decoded[$key]);
        return null;
    }
    private function objectCreatedAt(string $rawType,array $object):?string{
        if($rawType==='charge.refunded'){$refund=$this->refundObject($object);return $refund===null?null:$this->unixTime($refund['created']??null);}
        if(str_starts_with($rawType,'refund.')||str_starts_with($rawType,'charge.dispute.'))return $this->unixTime($object['created']??null);
        return null;
    }
    private function amount(array $object,string $rawType):?int{
        // A Charge object's own `amount` is the full charge, never the refund. The refunded amount
        // lives on the refund object (preferred, per-refund) and only falls back to the cumulative
        // `amount_refunded` when Stripe supplies no refund list.
        if($rawType==='charge.refunded'){
            $refund=$this->refundObject($object);
            if($refund!==null&&isset($refund['amount'])&&is_numeric($refund['amount']))return (int)$refund['amount'];
            return isset($object['amount_refunded'])&&is_numeric($object['amount_refunded'])?(int)$object['amount_refunded']:null;
        }
        if(str_starts_with($rawType,'refund.')||str_starts_with($rawType,'charge.dispute.')){
            return isset($object['amount'])&&is_numeric($object['amount'])?(int)$object['amount']:null;
        }
        foreach(array('amount','amount_received','amount_paid','amount_total','amount_refunded','total') as $key)if(isset($object[$key])&&is_numeric($object[$key]))return (int)$object[$key];
        return null;
    }
    /** A refund carries its own `re_...` identity; using it as the evidence reference dedupes the
     * charge.refunded, refund.created and refund.updated deliveries of one refund. */
    private function evidenceReference(string $rawType,array $object):?string{
        if($rawType==='charge.refunded'){
            $refund=$this->refundObject($object);
            return isset($refund['id'])&&is_string($refund['id'])?$refund['id']:null;
        }
        if(str_starts_with($rawType,'refund.')||str_starts_with($rawType,'charge.dispute.')){
            return isset($object['id'])&&is_string($object['id'])?$object['id']:null;
        }
        return null;
    }
    /** The newest refund in a Charge's refund list, which is the refund whose event this is. */
    private function refundObject(array $object):?array{
        $refund=$object['refunds']['data'][0]??null;
        return is_array($refund)?$refund:null;
    }
    private function isRefund(string $rawType):bool{
        return $rawType==='charge.refunded'||str_starts_with($rawType,'refund.');
    }
    private function isDispute(string $rawType):bool{
        return str_starts_with($rawType,'charge.dispute.');
    }
    /** Authoritative refund lifecycle: only a succeeded refund is money returned. */
    private function refundLifecycleEventType(string $rawType,array $object):string{
        if($rawType==='charge.refunded'){
            // Without a refund object there is no `re_...` identity to dedupe against refund.created;
            // recording the charge's cumulative amount here would double count that refund later.
            $refund=$this->refundObject($object);
            if($refund===null)return 'unrecognised_provider_event';
        }else{
            $refund=$object;
        }
        $status=is_string($refund['status']??null)?strtolower(trim((string)$refund['status'])):'';
        return match($status){
            'succeeded'=>'refund_recorded',
            '','pending','requires_action','processing'=>'refund_pending',
            'failed','canceled','cancelled'=>'refund_failed',
            default=>'unrecognised_provider_event',
        };
    }
    /** Authoritative dispute lifecycle: only `lost` is an accepted chargeback; `won` reverses it. */
    private function disputeLifecycleEventType(array $object):string{
        $status=is_string($object['status']??null)?strtolower(trim((string)$object['status'])):'';
        return match($status){
            'lost'=>'chargeback_recorded',
            'won','warning_closed'=>'chargeback_reversed',
            'needs_response','under_review','warning_needs_response','warning_under_review'=>'chargeback_pending',
            default=>'unrecognised_provider_event',
        };
    }
    /**
     * The PaymentIntent and Charge a verified event also names. They are candidates for an
     * existing local mapping only; no mapping is invented from them unless the event already
     * resolves the canonical obligation.
     *
     * @return list<string>
     */
    private function relatedObjectReferences(array $object):array{
        $references=array();
        foreach(array('payment_intent','charge','latest_charge') as $key){
            $value=$object[$key]??null;
            if(is_string($value)&&trim($value)!=='')$references[]=trim($value);
            elseif(is_array($value)&&is_string($value['id']??null))$references[]=trim($value['id']);
            if(is_array($value)&&is_string($value['balance_transaction']??null))$references[]=trim($value['balance_transaction']);
        }
        $balance=$object['balance_transaction']??null;
        if(is_string($balance)&&trim($balance)!=='')$references[]=trim($balance);
        elseif(is_array($balance)&&is_string($balance['id']??null))$references[]=trim($balance['id']);
        foreach(array('refunds','charges') as $list){
            $rows=$object[$list]['data']??null;
            if(!is_array($rows))continue;
            foreach($rows as $row){
                if(!is_array($row))continue;
                foreach(array('payment_intent','charge') as $key){
                    if(isset($row[$key])&&is_string($row[$key])&&trim($row[$key])!=='')$references[]=trim($row[$key]);
                }
            }
        }
        return array_values(array_unique($references));
    }
    private function eventCreatedAt(array $decoded):?string{
        if(isset($decoded['created'])&&is_numeric($decoded['created']))return gmdate('Y-m-d H:i:s',(int)$decoded['created']);
        return null;
    }
    private function unixTime($value):?string{
        return is_numeric($value)?gmdate('Y-m-d H:i:s',(int)$value):null;
    }
    private function currency(array $object):?string{
        return isset($object['currency'])&&is_string($object['currency'])&&trim($object['currency'])!==''?strtoupper(trim($object['currency'])):null;
    }
    private function reference(array $metadata,string $key):?string{
        $value=$metadata[$key]??null;
        return is_string($value)&&trim($value)!==''?trim($value):null;
    }
}
