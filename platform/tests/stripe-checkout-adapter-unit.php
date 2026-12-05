<?php
define('DZN_PLATFORM_PAYMENT_TEST_VAULT',true);
define('DZN_STRIPE_CHECKOUT_TEST_MODE_AUTHORIZED',true);
$source=dirname(__DIR__).'/src/';
spl_autoload_register(static function(string $class)use($source):void{
    $prefix='Delnavazan\\Platform\\';
    if(!str_starts_with($class,$prefix))return;
    $path=$source.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
    if(is_file($path))require_once $path;
});
function wp_salt($scheme='auth'){return 'checkout-test-only-fixed-salt-value-'.$scheme;}
function wp_get_environment_type(){return $GLOBALS['checkout_fake_environment']??'development';}
function home_url($path='/'){return 'https://example.invalid'.'/'.ltrim($path,'/');}
function is_wp_error($value){return $value instanceof CheckoutFakeWpError;}
function wp_remote_post($url,$args){$GLOBALS['checkout_fake_calls'][]=array($url,$args);return $GLOBALS['checkout_fake_response'];}
function wp_remote_retrieve_response_code($response){return (int)($response['response']['code']??0);}
function wp_remote_retrieve_body($response){return (string)($response['body']??'');}
final class CheckoutFakeWpError{}
final class CheckoutFakeCredentialSource implements \Delnavazan\Platform\Integrations\Payment\Stripe\StripeCheckoutCredentialSource{
    public ?array $value;
    public function __construct(?array $value=null){$this->value=$value??array('api_key'=>'sk_test_'.str_repeat('A',24),'account_reference'=>'test_account_41');}
    public function credentials():?array{return $this->value;}
}
function checkout_assert(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}

$GLOBALS['checkout_fake_calls']=array();
$transport=static function(string $url,array $options){$GLOBALS['checkout_fake_calls'][]=array($url,$options);return $GLOBALS['checkout_fake_response'];};
$credentialSource=new CheckoutFakeCredentialSource();
$adapter=new \Delnavazan\Platform\Integrations\Payment\Stripe\StripeCheckoutAdapter($credentialSource,$transport);
$request=new \Delnavazan\Platform\Core\Application\Checkout\CheckoutRequest(7,8,9,15000,'AUD','OFFERUID:1','stable-server-key',str_repeat('A',26));
$response=array(
    'object'=>'checkout.session','id'=>'cs_test_'.str_repeat('C',30),'mode'=>'payment','status'=>'open','payment_status'=>'unpaid','livemode'=>false,
    'amount_total'=>15000,'currency'=>'aud','created'=>time()-120,'expires_at'=>time()+3600,'url'=>'https://checkout.stripe.com/c/pay/session',
    'metadata'=>array('checkout_attempt_uid'=>$request->attemptUid(),'obligation_reference'=>$request->obligationReference(),'provider_account_reference'=>'test_account_41'),
);
$GLOBALS['checkout_fake_response']=array('response'=>array('code'=>200),'body'=>json_encode($response));
$created=$adapter->create($request);
checkout_assert($created['state']==='open'&&$created['provider_reference']===$response['id'],'Valid test session was not accepted');
checkout_assert($created['redirect_url']===$response['url'],'Validated hosted URL was not returned');
[$url,$options]=$GLOBALS['checkout_fake_calls'][0];
checkout_assert($url==='https://api.stripe.com/v1/checkout/sessions','Adapter used a non-fixed Stripe endpoint');
checkout_assert(($options['headers']['Idempotency-Key']??'')===$request->idempotencyKey(),'Server idempotency key was not sent');
checkout_assert(str_starts_with(base64_decode(substr((string)$options['headers']['Authorization'],6),true)?:'','sk_test_'),'Only a test-mode key may reach the transport');
checkout_assert(($options['body']['line_items[0][price_data][unit_amount]']??null)===15000,'Server amount was not used');
checkout_assert(($options['body']['metadata[checkout_attempt_uid]']??'')===$request->attemptUid(),'Attempt correlation metadata missing');
checkout_assert(($options['body']['metadata[obligation_reference]']??'')===$request->obligationReference(),'Obligation correlation metadata missing');
checkout_assert(($options['body']['metadata[provider_account_reference]']??'')==='test_account_41','Provider account correlation metadata missing');

$retrieved=$adapter->retrieve($response['id']);
checkout_assert($retrieved['state']==='open'&&$retrieved['payment_state']==='unpaid','Exact test Checkout Session was not retrieved: '.json_encode($retrieved));
checkout_assert($retrieved['provider_reference']===$response['id']&&$retrieved['attempt_uid']===$request->attemptUid(),'Retrieved Checkout Session identity/correlation changed');
[$retrieveUrl,$retrieveOptions]=$GLOBALS['checkout_fake_calls'][1];
checkout_assert($retrieveUrl==='https://api.stripe.com/v1/checkout/sessions/'.$response['id'],'Adapter did not retrieve the exact fixed Stripe Checkout Session endpoint');
checkout_assert(($retrieveOptions['sslverify']??false)===true&&($retrieveOptions['redirection']??-1)===0,'Checkout Session retrieval transport protections missing');
$checkoutEvent=array('id'=>'evt_CheckoutPaid123','object'=>'event','type'=>'checkout.session.completed','created'=>time()-30,'livemode'=>false,
    'data'=>array('object'=>array('object'=>'checkout.session','id'=>$response['id'],'livemode'=>false,'mode'=>'payment','status'=>'complete','payment_status'=>'paid',
        'amount_total'=>15000,'currency'=>'aud','metadata'=>$response['metadata'])));
$GLOBALS['checkout_fake_response']=array('response'=>array('code'=>200),'body'=>json_encode(array('object'=>'list','data'=>array($checkoutEvent),'has_more'=>false)));
$paidEvent=$adapter->completionEvent($response['id'],$response['created']);
checkout_assert($paidEvent['state']==='found'&&$paidEvent['provider_reference']==='evt_CheckoutPaid123','Exact successful Checkout event was not found');
checkout_assert($paidEvent['provider_occurred_at']===gmdate('Y-m-d H:i:s',$checkoutEvent['created']),'Provider event occurrence time was not retained');
$GLOBALS['checkout_fake_response']=array('response'=>array('code'=>200),'body'=>json_encode(array('object'=>'list','data'=>array(),'has_more'=>false)));
checkout_assert($adapter->completionEvent($response['id'],$response['created'])['reason_code']==='provider_success_event_not_found','Missing provider completion event was not left unresolved');
$callsBeforeInvalid=count($GLOBALS['checkout_fake_calls']);
checkout_assert($adapter->retrieve('cs_live_'.str_repeat('X',20))['state']==='unavailable','Live Checkout Session id reached test retrieval');
checkout_assert(count($GLOBALS['checkout_fake_calls'])===$callsBeforeInvalid,'Invalid session reference reached Stripe transport');

$GLOBALS['checkout_fake_response']=array('response'=>array('code'=>404),'body'=>'{}');
checkout_assert($adapter->retrieve($response['id'])['state']==='not_found','Authoritative Stripe session 404 was not distinguished');
$GLOBALS['checkout_fake_response']=array('response'=>array('code'=>200),'body'=>json_encode(array_merge($response,array('livemode'=>true))));
checkout_assert($adapter->retrieve($response['id'])['state']==='unavailable','Live-mode Checkout Session retrieval response was accepted');

/*
 * Expire: switching an unpaid plan must close the hosted page, so expiry has to prove the exact
 * Session is gone — and must never report success for a Session that is still open or already paid.
 */
$expireQueue=array();
$expireTransport=static function(string $url,array $options)use(&$expireQueue){
    $GLOBALS['checkout_fake_calls'][]=array($url,$options);
    return array_shift($expireQueue);
};
$expiring=new \Delnavazan\Platform\Integrations\Payment\Stripe\StripeCheckoutAdapter($credentialSource,$expireTransport);
$expireCall=static function()use($expiring,$response){
    $calls=count($GLOBALS['checkout_fake_calls']);
    $result=$expiring->expire($response['id']);
    return array($result,$calls,count($GLOBALS['checkout_fake_calls']));
};
$expireQueue=array(array('response'=>array('code'=>200),'body'=>json_encode(array_merge($response,array('status'=>'expired','payment_status'=>'unpaid')))));
[$expired,$before,$after]=$expireCall();
checkout_assert($expired['state']==='expired'&&$expired['status']==='expired','A confirmed expired Session was not accepted: '.json_encode($expired));
checkout_assert($after===$before+1,'Expire did not call the provider exactly once');
[$expireUrl,$expireOptions]=$GLOBALS['checkout_fake_calls'][$before];
checkout_assert($expireUrl==='https://api.stripe.com/v1/checkout/sessions/'.$response['id'].'/expire','Expire did not address the exact Session endpoint');
checkout_assert(($expireOptions['headers']['Idempotency-Key']??'')==='expire-'.$response['id'],'Expire did not send a stable idempotency key');
checkout_assert(($expireOptions['sslverify']??false)===true&&($expireOptions['redirection']??-1)===0,'Expire transport protections missing');
checkout_assert(str_starts_with(base64_decode(substr((string)$expireOptions['headers']['Authorization'],6),true)?:'','sk_test_'),'A non-test key reached expire');
$expireQueue=array(array('response'=>array('code'=>200),'body'=>json_encode(array_merge($response,array('status'=>'complete','payment_status'=>'paid')))));
[$paid,$before,$after]=$expireCall();
checkout_assert($paid['state']==='complete'&&$paid['reason_code']==='provider_session_complete','An already-paid Session was not reported as complete: '.json_encode($paid));
$expireQueue=array(
    array('response'=>array('code'=>400),'body'=>'{}'),
    array('response'=>array('code'=>200),'body'=>json_encode(array_merge($response,array('status'=>'open','payment_status'=>'unpaid')))),
);
[$open,$before,$after]=$expireCall();
checkout_assert($open['state']==='unavailable'&&$open['reason_code']==='provider_session_still_open','A Session still open after a 4xx was treated as expired: '.json_encode($open));
checkout_assert($after===$before+2,'A 4xx expire did not fall back to reading the Session');
$expireQueue=array(
    array('response'=>array('code'=>409),'body'=>'{}'),
    array('response'=>array('code'=>200),'body'=>json_encode(array_merge($response,array('status'=>'expired','payment_status'=>'unpaid')))),
);
[$resolved,$before,$after]=$expireCall();
checkout_assert($resolved['state']==='expired','A Session proven expired by the fallback read was not accepted: '.json_encode($resolved));
$expireQueue=array(array('response'=>array('code'=>404),'body'=>'{}'));
[$missing,$before,$after]=$expireCall();
checkout_assert($missing['state']==='not_found'&&$missing['reason_code']==='provider_session_not_found','A missing Session was not distinguished from a live one');
$expireQueue=array(new CheckoutFakeWpError());
[$offline,$before,$after]=$expireCall();
checkout_assert($offline['state']==='unavailable'&&$offline['reason_code']==='provider_unavailable','An ambiguous expire transport error was not fail-closed');
$before=count($GLOBALS['checkout_fake_calls']);
checkout_assert($expiring->expire('cs_live_'.str_repeat('X',20))['state']==='unavailable','A live Session reference reached test expire');
checkout_assert(count($GLOBALS['checkout_fake_calls'])===$before,'An invalid Session reference reached the expire transport');

$response['livemode']=true;
$GLOBALS['checkout_fake_response']=array('response'=>array('code'=>200),'body'=>json_encode($response));
checkout_assert($adapter->create($request)['state']==='unavailable','A live-mode session response was accepted');
$response['livemode']=false;$response['amount_total']=14999;
$GLOBALS['checkout_fake_response']=array('response'=>array('code'=>200),'body'=>json_encode($response));
checkout_assert($adapter->create($request)['state']==='unavailable','A mismatched provider amount was accepted');
$GLOBALS['checkout_fake_response']=new CheckoutFakeWpError();
checkout_assert($adapter->create($request)['state']==='unavailable','An ambiguous transport error was treated as success or definitive failure');
$GLOBALS['checkout_fake_response']=array('response'=>array('code'=>422),'body'=>'{}');
checkout_assert($adapter->create($request)['state']==='failed','A definitive provider rejection was not classified as failed');
$calls=count($GLOBALS['checkout_fake_calls']);
$credentialSource->value=null;
checkout_assert($adapter->create($request)['state']==='unavailable','Missing test credentials did not fail closed');
checkout_assert(count($GLOBALS['checkout_fake_calls'])===$calls,'Adapter sent traffic without test credentials');
$credentialSource->value=array('api_key'=>'sk_live_'.str_repeat('X',24),'account_reference'=>'test_account_41');
checkout_assert($adapter->create($request)['state']==='unavailable','A live credential reached the HTTP transport');
checkout_assert(count($GLOBALS['checkout_fake_calls'])===$calls,'Adapter sent traffic with a live credential');
$credentialSource->value=array('api_key'=>'sk_test_'.str_repeat('A',24),'account_reference'=>'test_account_41');
$GLOBALS['checkout_fake_environment']='production';
checkout_assert(!\Delnavazan\Platform\Core\Application\PaymentExecution\StripeTestConfigurationService::testEnvironmentAllowed(),'Production TEST configuration was allowed without the explicit pre-launch gate.');
checkout_assert($adapter->create($request)['state']==='unavailable','Checkout was activated in a production environment');
checkout_assert(count($GLOBALS['checkout_fake_calls'])===$calls,'Adapter sent traffic from a production environment');
$GLOBALS['checkout_fake_environment']='unknown';
checkout_assert($adapter->create($request)['state']==='unavailable','Checkout was activated in an unrecognised environment');
checkout_assert(count($GLOBALS['checkout_fake_calls'])===$calls,'Adapter sent traffic from an unrecognised environment');
echo "Stripe Checkout adapter fake-provider unit checks passed\n";

/*
 * Payment execution: the terminal result a provider outcome records.
 *
 * Regression — the execution seam persisted `completed` for every port outcome, so a declined card, a
 * rejected request and a transient outage were all indistinguishable from a confirmed charge. A
 * transient outcome must stay unresolved (retryable under the same command and idempotency key); only a
 * confirmed provider acceptance may ever be recorded as `completed`.
 */
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIntegrity;
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionRule;
use Delnavazan\Platform\Integrations\Payment\Stripe\StripePaymentAdapter;

$GLOBALS['wpdb']=$GLOBALS['wpdb']??(object)['prefix'=>'wp_'];

// 1. Only a confirmed provider acceptance is a completed result; a decline is never one.
$expectedResults=array(
    'accepted_by_provider'=>'completed',
    'declined'=>'declined',
    'requires_action'=>'requires_action',
    'invalid_request'=>'invalid_request',
    'unavailable'=>null,
    'not_attempted'=>null,
);
foreach($expectedResults as $outcomeState=>$resultState){
    checkout_assert(PaymentExecutionRule::member($outcomeState,PaymentExecutionRule::OUTCOME_STATES),'The outcome vocabulary lost a member: '.$outcomeState);
    checkout_assert(PaymentExecutionRule::resultStateForOutcome($outcomeState)===$resultState,'Outcome '.$outcomeState.' must record '.(string)$resultState);
    if($outcomeState!=='accepted_by_provider')
        checkout_assert(PaymentExecutionRule::resultStateForOutcome($outcomeState)!=='completed','Only a confirmed provider acceptance may be completed: '.$outcomeState);
    if($resultState!==null)
        checkout_assert(PaymentExecutionRule::member($resultState,PaymentExecutionRule::RESULT_STATES),'A recorded result state must be locked vocabulary: '.$resultState);
    // A retryable outcome is exactly an outcome that records no terminal result.
    checkout_assert(PaymentExecutionRule::retryableOutcome($outcomeState)===($resultState===null),'Retryability and terminality disagree for '.$outcomeState);
}
checkout_assert(PaymentExecutionRule::RETRYABLE_OUTCOMES===array('unavailable','not_attempted'),'The retryable outcome set must be exactly an outage and an uncalled request');
checkout_assert(in_array('declined',PaymentExecutionRule::RESULT_STATES,true)&&in_array('invalid_request',PaymentExecutionRule::RESULT_STATES,true),'The result vocabulary must be able to record a provider failure');
checkout_assert(PaymentExecutionRule::dispatchTransition('in_flight','claimed'),'A retryable outcome must be able to release its call generation for the same command');
checkout_assert(!PaymentExecutionRule::terminalDispatchState('claimed'),'A released-for-retry claim is not terminal');

// 2. The real Stripe adapter's classification: a transport/5xx outage is unavailable, a card failure is
//    a customer decline, and a malformed rejection is invalid_request — never a success.
$stripeAdapter=new StripePaymentAdapter();
$classify=new ReflectionMethod(StripePaymentAdapter::class,'failureOutcome');
$classify->setAccessible(true);
$outcomeOf=static function(int $code,array $body)use($stripeAdapter,$classify){
    $outcome=$classify->invoke($stripeAdapter,$code,$body);
    checkout_assert(PaymentExecutionRule::member($outcome->outcomeState(),PaymentExecutionRule::OUTCOME_STATES),'The adapter invented an outcome state: '.$outcome->outcomeState());
    checkout_assert(PaymentExecutionRule::member((string)$outcome->outcomeReasonCode(),PaymentExecutionRule::ATTEMPT_REASONS),'The adapter invented an attempt reason: '.(string)$outcome->outcomeReasonCode());
    return $outcome->outcomeState();
};
foreach(array(0,401,403,408,429,500,502,503) as $transportCode)
    checkout_assert($outcomeOf($transportCode,array())==='unavailable','HTTP/transport '.$transportCode.' must be a retryable outage');
checkout_assert($outcomeOf(402,array('error'=>array('type'=>'card_error','code'=>'card_declined')))==='declined','A Stripe card decline must be a customer decline');
checkout_assert($outcomeOf(402,array('error'=>array('decline_code'=>'insufficient_funds')))==='declined','A Stripe decline_code must be a customer decline');
checkout_assert($outcomeOf(400,array('error'=>array('type'=>'invalid_request_error','code'=>'parameter_invalid')))==='invalid_request','A malformed request must be invalid_request');
checkout_assert(PaymentExecutionRule::resultStateForOutcome($outcomeOf(503,array()))!=='completed','A provider outage must never record a completed command');

// 3. A completed result names a confirmed attempt — including a retry that succeeded — and may never
//    name a declined attempt.
$attemptOf=static fn(int $id,int $sequence,string $outcomeState,?string $reason)=>(object)[
    'id'=>$id,'execution_command_id'=>41,'attempt_sequence'=>$sequence,'outcome_state'=>$outcomeState,
    'outcome_reason_code'=>$reason,'provider_reference_digest'=>null,
];
$resultOf=static fn(string $state,?int $resultId,?string $reason)=>(object)[
    'execution_command_id'=>41,'result_state'=>$state,'result_id'=>$resultId,'reason_code'=>$reason,
];
PaymentExecutionIntegrity::result($resultOf('completed',700,null),$attemptOf(700,2,'accepted_by_provider','provider_accepted'),41);
PaymentExecutionIntegrity::attempt($attemptOf(701,2,'unavailable','provider_unavailable'));
PaymentExecutionIntegrity::result($resultOf('declined',null,'provider_declined'),null,41);
PaymentExecutionIntegrity::result($resultOf('invalid_request',null,'provider_request_rejected'),null,41);
foreach(array(
    array(fn()=>PaymentExecutionIntegrity::result($resultOf('completed',700,null),$attemptOf(700,1,'declined','provider_declined'),41),'a completed result naming a declined attempt'),
    array(fn()=>PaymentExecutionIntegrity::result($resultOf('declined',700,'provider_declined'),null,41),'a declined result naming an attempt'),
    array(fn()=>PaymentExecutionIntegrity::result($resultOf('declined',null,'invented_reason'),null,41),'a declined result with an invented reason'),
    array(fn()=>PaymentExecutionIntegrity::attempt($attemptOf(702,0,'unavailable','provider_unavailable')),'a non-positive attempt sequence'),
) as $rejected){
    $caught=null;try{$rejected[0]();}catch(RuntimeException $error){$caught=$error;}
    checkout_assert($caught instanceof RuntimeException,$rejected[1].' was accepted as authority');
}
echo "Stripe Checkout adapter unit: OK\n";
