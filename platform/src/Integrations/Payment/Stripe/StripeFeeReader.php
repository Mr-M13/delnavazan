<?php
namespace Delnavazan\Platform\Integrations\Payment\Stripe;

use Delnavazan\Platform\Core\Application\PaymentExecution\{PaymentExecutionRule,PaymentFeeReader,PaymentSecretVault,StripeProviderMode};
use Delnavazan\Platform\Core\Infrastructure\Repository\{PaymentProviderRepository,PaymentSecretRepository};

/**
 * Read-only Stripe fee lookup.
 *
 * Stripe exposes the processing fee on a Balance Transaction. The webhook payload names a Charge or
 * PaymentIntent, so this reader resolves the related Balance Transaction with one bounded GET and
 * never writes provider data. A missing credential, unavailable provider or not-yet-created balance
 * transaction is a `pending` result, not a failed payment: the ledger still records the gross receipt
 * and the fee can be attached later by its own idempotent source leg.
 */
final class StripeFeeReader implements PaymentFeeReader {
    public const PROVIDER_KEY='stripe';
    public function key():string{return self::PROVIDER_KEY;}

    public function __construct(
        private ?PaymentProviderRepository $providers=null,
        private ?PaymentSecretRepository $secrets=null,
        private ?PaymentSecretVault $vault=null
    ){
        $this->providers??=new PaymentProviderRepository();
        $this->secrets??=new PaymentSecretRepository();
        $this->vault??=new PaymentSecretVault($this->secrets,$this->providers);
    }

    /**
     * @param array{balance_transaction?:?string,charge?:?string,payment_intent?:?string} $references
     * @return array{state:string,fee_minor:?int,gross_minor:?int,net_minor:?int,currency:?string}
     */
    public function read(int $accountId,array $references):array{
        $pending=array('state'=>'pending','fee_minor'=>null,'gross_minor'=>null,'net_minor'=>null,'currency'=>null);
        if($accountId<1)return $pending;
        try{$account=$this->providers->account($accountId);}catch(\Throwable){return $pending;}
        if(!$account||strtolower((string)$account->provider_key)!==self::PROVIDER_KEY||(string)$account->state!=='active')return $pending;
        $mode=(string)$account->mode;
        if(!StripeProviderMode::member($mode)||(string)$account->credential_state!=='configured')return $pending;
        if($mode===StripeProviderMode::LIVE&&!StripeProviderMode::liveSecretReadable())return $pending;
        try{$secret=$this->secrets->activeSecret(self::PROVIDER_KEY,'api_key',$accountId,$mode);}catch(\Throwable){return $pending;}
        if(!$secret)return $pending;
        try{$key=$this->vault->reveal((int)$secret->id,'api_key',self::PROVIDER_KEY);}catch(\Throwable){return $pending;}
        if(!is_string($key)||preg_match(StripeProviderMode::apiKeyPattern($mode),$key)!==1)return $pending;
        try{
            $balance=$this->resolveBalanceTransaction($references,$key);
            if($balance===null)return $pending;
            $fee=isset($balance['fee'])&&is_numeric($balance['fee'])?(int)$balance['fee']:null;
            $gross=isset($balance['amount'])&&is_numeric($balance['amount'])?(int)$balance['amount']:null;
            $net=isset($balance['net'])&&is_numeric($balance['net'])?(int)$balance['net']:null;
            if($fee===null||$gross===null||$net===null)return $pending;
            return array(
                'state'=>'known','fee_minor'=>$fee,'gross_minor'=>$gross,'net_minor'=>$net,
                'currency'=>isset($balance['currency'])&&is_string($balance['currency'])?strtoupper($balance['currency']):null,
            );
        }catch(\Throwable){return $pending;}finally{unset($key);}
    }

    private function resolveBalanceTransaction(array $references,string $key):?array{
        $balanceReference=$this->reference($references['balance_transaction']??null);
        if($balanceReference!==null){
            $balance=$this->get('balance_transactions/'.rawurlencode($balanceReference),$key);
            if(is_array($balance))return $balance;
        }
        $chargeReference=$this->reference($references['charge']??null);
        if($chargeReference!==null){
            $charge=$this->get('charges/'.rawurlencode($chargeReference).'?expand%5B%5D=balance_transaction',$key);
            $balance=$this->balanceFrom($charge);
            if($balance!==null)return $balance;
            if(is_array($charge)&&is_string($charge['balance_transaction']??null)){
                $resolved=$this->get('balance_transactions/'.rawurlencode($charge['balance_transaction']),$key);
                if(is_array($resolved))return $resolved;
            }
        }
        $intentReference=$this->reference($references['payment_intent']??null);
        if($intentReference!==null){
            $intent=$this->get('payment_intents/'.rawurlencode($intentReference).'?expand%5B%5D=latest_charge.balance_transaction',$key);
            $latestCharge=is_array($intent)?($intent['latest_charge']??null):null;
            $balance=$this->balanceFrom($latestCharge);
            if($balance!==null)return $balance;
            if(is_array($latestCharge)&&is_string($latestCharge['balance_transaction']??null)){
                $resolved=$this->get('balance_transactions/'.rawurlencode($latestCharge['balance_transaction']),$key);
                if(is_array($resolved))return $resolved;
            }
        }
        return null;
    }

    private function balanceFrom(mixed $object):?array{
        if(!is_array($object))return null;
        $balance=$object['balance_transaction']??null;
        if(is_array($balance))return $balance;
        if(is_string($balance)&&trim($balance)!=='')return null;
        return null;
    }

    private function reference(mixed $value):?string{
        if(!is_string($value))return null;
        $value=trim($value);
        return preg_match('/^(bt|ch|pi)_[A-Za-z0-9]+$/D',$value)===1?$value:null;
    }

    private function get(string $path,string $key):?array{
        if(!function_exists('wp_remote_get'))return null;
        $response=wp_remote_get('https://api.stripe.com/v1/'.$path,array(
            'timeout'=>PaymentExecutionRule::DISPATCH_CALL_TIMEOUT_SECONDS,
            'redirection'=>0,
            'sslverify'=>true,
            'headers'=>array('Authorization'=>'Basic '.base64_encode($key.':'),'Accept'=>'application/json'),
        ));
        if(function_exists('is_wp_error')&&is_wp_error($response))return null;
        $code=(int)(function_exists('wp_remote_retrieve_response_code')?wp_remote_retrieve_response_code($response):0);
        if($code<200||$code>=300)return null;
        $body=function_exists('wp_remote_retrieve_body')?(string)wp_remote_retrieve_body($response):'';
        $decoded=json_decode($body,true);
        return is_array($decoded)?$decoded:null;
    }
}
