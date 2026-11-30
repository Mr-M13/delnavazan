<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\NotificationSupport;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationAttemptRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationProviderRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationTemplateRepository;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;
use Delnavazan\Platform\Integrations\Notifications\TelnyxTemplateAuthority;
use Delnavazan\Platform\Integrations\Notifications\TelnyxTemplateRegistry;

/**
 * Telnyx WhatsApp API adapter for approved business-initiated templates.
 *
 * Local notification parameters are mapped to the approved provider template by event key. The
 * adapter never invents a parameter: a missing local variable is a permanent refusal. SMS is a
 * separate pre-send channel choice and is never activated by a WhatsApp outcome.
 */
final class TelnyxWhatsAppAdapter {
    public function __construct(
        private $settings,
        private $http=null,
        private ?NotificationProviderRepository $provider=null,
        private ?NotificationRepository $notifications=null,
        private ?NotificationAttemptRepository $attempts=null,
        private ?NotificationTemplateRepository $templates=null,
        private ?TelnyxTemplateAuthority $templateAuthority=null
    ){
        $this->provider??=new NotificationProviderRepository();
        $this->notifications??=new NotificationRepository();
        $this->attempts??=new NotificationAttemptRepository();
        $this->templates??=new NotificationTemplateRepository();
        $this->templateAuthority??=new TelnyxTemplateAuthority($this->provider);
    }

    /**
     * Explicit operator test. It uses an approved template and synthetic parameters, and never creates
     * a notification/attempt correlation row. The caller must supply an authorised destination.
     */
    public function sendTest(string $to,string $name,string $language,array $parameters):array{
        $to=PhoneNumberNormalizer::toE164($to);
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('state'=>'failed','code'=>'destination_invalid');
        $sender=(string)$this->settings->value('whatsapp','sender_id');
        $order=TelnyxTemplateRegistry::variableOrderForName($name);
        if($sender===''||$name===''||$order===array())return array('state'=>'failed','code'=>'telnyx_test_template_not_configured');
        foreach($order as $code)if(!array_key_exists($code,$parameters))return array('state'=>'failed','code'=>'test_template_variable_missing');
        $profile=(string)$this->settings->value('whatsapp','messaging_profile_id');
        $payload=self::templatePayload($sender,$to,$name,$language,$order,$parameters,$profile);
        $response=$this->post('https://api.telnyx.com/v2/messages/whatsapp',array(
            'timeout'=>20,'redirection'=>0,
            'headers'=>array('Authorization'=>'Bearer '.(string)$this->settings->value('sms','api_key'),'Content-Type'=>'application/json'),
            'body'=>wp_json_encode($payload),
        ));
        if(is_wp_error($response))return array('state'=>'failed','code'=>'telnyx_transport_failed','template'=>$name,'language'=>$language);
        $status=(int)wp_remote_retrieve_response_code($response);
        $body=json_decode((string)wp_remote_retrieve_body($response),true);
        if($status>=200&&$status<300){
            $reference=is_array($body)?(string)($body['data']['id']??''):'';
            if($reference!=='')$this->rememberTest($reference,$name,$language);
            return array('state'=>'success','code'=>'telnyx_accepted','http'=>$status,'template'=>$name,'language'=>$language,'reference_present'=>$reference!=='');
        }
        return array_merge(array('state'=>'failed','code'=>'telnyx_http_'.$status,'http'=>$status,'template'=>$name,'language'=>$language),self::providerError(is_array($body)?$body:null));
    }

    /** Reduce a Telnyx error body to safe code/title/detail without recipient data. */
    public static function providerError(?array $body):array{
        $error=is_array($body)&&is_array($body['errors']??null)?($body['errors'][0]??null):null;
        if(!is_array($error))return array('provider_code'=>null,'provider_title'=>null,'provider_detail'=>null);
        return array(
            'provider_code'=>isset($error['code'])?(string)$error['code']:null,
            'provider_title'=>self::safeProviderText((string)($error['title']??''),80),
            'provider_detail'=>self::safeProviderText((string)($error['detail']??''),240),
        );
    }
    private static function safeProviderText(string $text,int $limit):?string{
        $text=trim(strip_tags($text));
        if($text==='')return null;
        $text=preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i','[email]',$text)??$text;
        $text=preg_replace('/\+?[0-9][0-9\s().-]{6,}[0-9]/','[number]',$text)??$text;
        $text=preg_replace('/\b[0-9]{5,}\b/','[number]',$text)??$text;
        return mb_substr($text,0,$limit);
    }

    public function send(array $command):array{
        $to=PhoneNumberNormalizer::toE164((string)($command['to']??''));
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable');
        $sender=(string)$this->settings->value('whatsapp','sender_id');
        if($sender==='')return array('acknowledged'=>false,'permanent_failure'=>'send_refused');
        $notification=$this->notification($command);
        $attempt=$this->attempt($command,$notification);
        if($notification&&$attempt&&$this->provider->messageForAttempt((int)$notification->id,(int)$attempt->id,'whatsapp','canonical')){
            return array('acknowledged'=>true,'permanent_failure'=>null,'idempotent'=>true);
        }
        $mapped=$this->mapping($command);
        if($mapped===null)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'template_not_mapped');
        foreach($mapped['variable_order'] as $code)if(!array_key_exists($code,(array)($command['parameters']??array())))return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'variable_contract_mismatch');
        $profile=(string)$this->settings->value('whatsapp','messaging_profile_id');
        $payload=self::templatePayload($sender,$to,$mapped['name'],$mapped['language'],$mapped['variable_order'],(array)($command['parameters']??array()),$profile);
        $response=$this->post('https://api.telnyx.com/v2/messages/whatsapp',array(
            'timeout'=>20,'redirection'=>0,
            'headers'=>array('Authorization'=>'Bearer '.(string)$this->settings->value('sms','api_key'),'Content-Type'=>'application/json'),
            'body'=>wp_json_encode($payload),
        ));
        if(is_wp_error($response))return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'transport','ambiguous'=>true);
        $status=(int)wp_remote_retrieve_response_code($response);
        $body=json_decode((string)wp_remote_retrieve_body($response),true);
        if($status<200||$status>=300){
            $permanent=self::permanentFailure($status);
            $error=self::providerError(is_array($body)?$body:null);
            $result=array('acknowledged'=>false,'permanent_failure'=>$permanent,'http'=>$status,'provider_attempted'=>true,'ambiguous'=>$permanent===null);
            // Provider evidence records the WhatsApp result only; it never authorises another channel.
            return array_merge($result,$error);
        }
        $body=json_decode((string)wp_remote_retrieve_body($response),true);
        $reference=is_array($body)?(string)($body['data']['id']??''):'';
        if($reference!==''&&$notification&&$attempt)$this->remember($notification,$attempt,$reference,$mapped['name'],$mapped['language']);
        return array('acknowledged'=>true,'permanent_failure'=>null,'provider_attempted'=>true,'provider_reference_present'=>$reference!=='');
    }

    /**
     * Business hand-off for an event-owned durable queue (booking/intro notices).
     *
     * The booking queue is not a canonical notification aggregate, so the booking notification id is
     * stored with attempt_id 0 and an explicit tracked correlation kind. That keeps delivery receipts
     * updating the provider message state without attempting a canonical aggregate transition, and
     * stops a real hand-off from being mistaken for an operator test. The digest-once check makes a
     * leased retry idempotent even when the caller has no canonical attempt row.
     */
    public function sendBookingNotification(string $to,int $notificationId,string $eventKey,array $parameters,string $scope='booking_notification'):array{
        $to=PhoneNumberNormalizer::toE164($to);
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable');
        if($notificationId<1)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'booking_notification_required');
        if($this->provider->messageForAttempt($notificationId,0,'whatsapp',$scope))return array('acknowledged'=>true,'permanent_failure'=>null,'idempotent'=>true);
        $sender=(string)$this->settings->value('whatsapp','sender_id');
        if($sender==='')return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'sender_not_configured');
        $mapped=$this->eventMapping($eventKey);
        if($mapped===null)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'template_not_mapped');
        foreach($mapped['variable_order'] as $code)if(!array_key_exists($code,$parameters))return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'variable_contract_mismatch');
        $profile=(string)$this->settings->value('whatsapp','messaging_profile_id');
        $payload=self::templatePayload($sender,$to,$mapped['name'],$mapped['language'],$mapped['variable_order'],$parameters,$profile);
        $response=$this->post('https://api.telnyx.com/v2/messages/whatsapp',array(
            'timeout'=>20,'redirection'=>0,
            'headers'=>array('Authorization'=>'Bearer '.(string)$this->settings->value('sms','api_key'),'Content-Type'=>'application/json'),
            'body'=>wp_json_encode($payload),
        ));
        if(is_wp_error($response))return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'transport','ambiguous'=>true);
        $status=(int)wp_remote_retrieve_response_code($response);
        $body=json_decode((string)wp_remote_retrieve_body($response),true);
        if($status<200||$status>=300){
            $permanent=self::permanentFailure($status);
            $error=self::providerError(is_array($body)?$body:null);
            $result=array('acknowledged'=>false,'permanent_failure'=>$permanent,'http'=>$status,'provider_attempted'=>true,'ambiguous'=>$permanent===null);
            // Surface the provider's own refusal so the durable queue can explain the failed hand-off.
            return array_merge($result,$error);
        }
        $reference=is_array($body)?(string)($body['data']['id']??''):'';
        if($reference!=='')$this->rememberBooking($reference,$notificationId,$mapped['name'],$mapped['language'],$scope);
        return array('acknowledged'=>true,'permanent_failure'=>null,'provider_attempted'=>true,'provider_reference_present'=>$reference!=='','channel'=>'whatsapp');
    }

    /**
     * Manual operational send over the announcement template. Unlike the event-owned send, the
     * template is supplied by the caller (the manual-send authority) rather than resolved from a
     * catalogue event. The correlation id is stored with attempt_id 0, the same tracked shape the
     * webhook already understands, so a delivery receipt can still update the message state.
     *
     * @param string[] $order
     * @param array<string,string> $parameters
     */
    /**
     * Event-owned send with a provider idempotency key.
     *
     * The booking-notification path keys idempotency on a numeric notification id. A booking request
     * id is not a notification id, so using it there could collide with an earlier WhatsApp message
     * and make this send look already delivered. This path resolves the same approved template
     * authority but never consults that numeric correlation.
     */
    public function sendEventOnce(string $to,string $eventKey,array $parameters,string $idempotencyKey):array{
        $to=PhoneNumberNormalizer::toE164($to);
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable');
        if(trim($idempotencyKey)==='')return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'idempotency_key_required');
        $mapped=$this->eventMapping($eventKey);
        if($mapped===null)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'template_not_mapped');
        return $this->sendManual($to,(string)$mapped['name'],(string)$mapped['language'],(array)$mapped['variable_order'],$parameters,0,$idempotencyKey,'event_once');
    }

    public function sendManual(string $to,string $templateName,string $language,array $order,array $parameters,int $correlationId,?string $idempotencyKey=null,string $scope='manual'):array{
        $to=PhoneNumberNormalizer::toE164($to);
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable');
        if($templateName===''||$order===array())return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'template_not_configured');
        foreach($order as $code)if(!array_key_exists($code,$parameters)||trim((string)$parameters[$code])==='')return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'variable_contract_mismatch');
        $sender=(string)$this->settings->value('whatsapp','sender_id');
        if($sender==='')return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'sender_not_configured');
        $profile=(string)$this->settings->value('whatsapp','messaging_profile_id');
        $payload=self::templatePayload($sender,$to,$templateName,$language,$order,$parameters,$profile);
        $headers=array('Authorization'=>'Bearer '.(string)$this->settings->value('sms','api_key'),'Content-Type'=>'application/json');
        if($idempotencyKey!==null&&$idempotencyKey!=='')$headers['Idempotency-Key']=$idempotencyKey;
        $response=$this->post('https://api.telnyx.com/v2/messages/whatsapp',array(
            'timeout'=>20,'redirection'=>0,
            'headers'=>$headers,
            'body'=>wp_json_encode($payload),
        ));
        if(is_wp_error($response))return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'transport','ambiguous'=>true);
        $status=(int)wp_remote_retrieve_response_code($response);
        $body=json_decode((string)wp_remote_retrieve_body($response),true);
        if($status<200||$status>=300){
            $permanent=self::permanentFailure($status);
            $error=self::providerError(is_array($body)?$body:null);
            return array_merge(array('acknowledged'=>false,'permanent_failure'=>$permanent,'http'=>$status,'provider_attempted'=>true,'ambiguous'=>$permanent===null),$error);
        }
        $reference=is_array($body)?(string)($body['data']['id']??''):'';
        if($reference!=='')$this->rememberManual($reference,$correlationId,$templateName,$language,$scope);
        return array('acknowledged'=>true,'permanent_failure'=>null,'provider_attempted'=>true,'provider_reference_present'=>$reference!=='','channel'=>'whatsapp');
    }

    /** @param string[] $order @param array<string,string> $parameters */
    public static function templatePayload(string $from,string $to,string $name,string $language,array $order,array $parameters,string $profile=''):array{
        $params=array();
        foreach($order as $code)$params[]=array('type'=>'text','text'=>(string)$parameters[$code]);
        $payload=array(
            'from'=>$from,'to'=>$to,
            'whatsapp_message'=>array(
                'type'=>'template',
                'template'=>array(
                    'name'=>$name,
                    'language'=>array('policy'=>'deterministic','code'=>$language),
                    'components'=>array(array('type'=>'body','parameters'=>$params)),
                ),
            ),
        );
        if($profile!=='')$payload['messaging_profile_id']=$profile;
        return $payload;
    }
    public static function permanentFailure(int $status):?string{
        if(in_array($status,array(408,425,429),true)||$status>=500)return null;
        return 'send_refused';
    }
    /** Approved provider template for one catalogue event, with the same fail-closed contract. */
    private function eventMapping(string $eventKey):?array{
        $approved=$this->templateAuthority->resolve($eventKey,NotificationCatalogue::PRIMARY_LOCALE);
        if($approved['state']===TelnyxTemplateAuthority::MAPPED)return array('name'=>$approved['name'],'language'=>$approved['language'],'variable_order'=>$approved['variable_order']);
        if($approved['state']!==TelnyxTemplateAuthority::NOT_MAPPED)return null;
        $templateKey=$eventKey.'.whatsapp.'.NotificationCatalogue::PRIMARY_LOCALE;
        $manual=(new NotificationTemplateLibrary(null,null,$this->templateAuthority))->providerMapping($templateKey);
        $name=trim((string)($manual['name']??''));
        if($name==='')return null;
        $definition=TelnyxTemplateRegistry::definitionForName($name);
        if($definition===null||(string)$definition['event_key']!==$eventKey)return null;
        $language=(string)($manual['language']??TelnyxTemplateRegistry::LANGUAGE);
        $known=$this->provider->templateByName('telnyx',$name,$language);
        if($known&&(strtoupper((string)$known->status)!=='APPROVED'||(string)$known->event_key!==$eventKey))return null;
        $order=array_values((array)$definition['variable_order']);
        return $order===array()?null:array('name'=>$name,'language'=>$language,'variable_order'=>$order);
    }
    /** @return array{name:string,language:string,variable_order:string[]}|null */
    private function mapping(array $command):?array{
        $templateVersionId=(int)($command['template_version_id']??0);
        $version=$templateVersionId>0?$this->templates->version($templateVersionId):null;
        if(!$version)return null;
        $template=$this->templates->template((int)$version->template_id);
        if(!$template)return null;
        $parts=explode('.',(string)$template->template_key);
        if(count($parts)<3)return null;
        $locale=array_pop($parts);$channel=array_pop($parts);$eventKey=implode('.',$parts);
        if($channel!=='whatsapp')return null;
        $providerLanguage=TelnyxTemplateAuthority::providerLanguage($locale);
        $approved=$this->templateAuthority->resolve($eventKey,$locale);
        if($approved['state']===TelnyxTemplateAuthority::MAPPED){
            return array('name'=>$approved['name'],'language'=>$approved['language'],'variable_order'=>$approved['variable_order']);
        }
        // Provider evidence that exists but is ambiguous, unapproved or contract-invalid must fail
        // closed.  A legacy manual option is considered only when discovery has no event mapping.
        if($approved['state']!==TelnyxTemplateAuthority::NOT_MAPPED)return null;
        $manual=(new NotificationTemplateLibrary(null,null,$this->templateAuthority))->providerMapping((string)$template->template_key);
        $name=(string)($manual['name']??'');
        if($name==='')return null;
        $language=(string)($manual['language']??TelnyxTemplateRegistry::LANGUAGE);
        $known=$this->provider->templateByName('telnyx',$name,$language);
        $definition=TelnyxTemplateRegistry::definitionForName($name);
        if($definition===null||(string)$definition['event_key']!==$eventKey)return null;
        if($known&&(strtoupper((string)$known->status)!=='APPROVED'||(string)$known->event_key!==$eventKey||(string)$known->audience!==(string)$definition['audience']))return null;
        $order=$known?array_values(array_filter(array_map('trim',explode(',',(string)$known->variable_order)))):array_values((array)$definition['variable_order']);
        if($order!==array_values((array)$definition['variable_order']))return null;
        return $order===array()?null:array('name'=>$name,'language'=>$language,'variable_order'=>$order);
    }
    private function notification(array $command):?object{
        $key=(string)($command['notification_key_digest']??'');
        return $key===''?null:$this->notifications->byKeyDigest($key);
    }
    private function attempt(array $command,?object $notification):?object{
        if(!$notification)return null;
        return $this->attempts->bySequence((int)$notification->id,(int)($command['attempt_sequence']??0));
    }
    /** Explicit tests have no notification/attempt; zero ids mark a tracked test delivery. */
    private function rememberTest(string $reference,string $name,string $language):void{
        $digest=hash_hmac('sha256','telnyx:message:'.$reference,NotificationSupport::salt());$now=NotificationSupport::now();
        try{$this->provider->insertMessage(array(
            'uid'=>NotificationSupport::uid(),'provider'=>'telnyx','channel'=>'whatsapp','message_reference_digest'=>$digest,
            'notification_id'=>0,'attempt_id'=>0,'correlation_kind'=>'test','provider_template_name'=>$name,'provider_template_language'=>$language,
            'state'=>'sent','created_at'=>$now,'updated_at'=>$now,
        ));}catch(\Throwable $error){if(!$this->provider->messageForReference($digest))throw $error;}
    }
    /** Booking queue has no canonical attempt row; attempt_id 0 is the tracked business hand-off. */
    private function rememberBooking(string $reference,int $notificationId,string $name,string $language,string $scope):void{
  $this->rememberCorrelated($reference,$notificationId,$name,$language,'tracked',$scope);
 }
 /** Manual/announcement send: correlation id is not a canonical notification, attempt_id stays 0. */
 private function rememberManual(string $reference,int $correlationId,string $name,string $language,string $scope):void{
  $this->rememberCorrelated($reference,$correlationId,$name,$language,'tracked',$scope);
 }
 private function rememberCorrelated(string $reference,int $correlationId,string $name,string $language,string $kind,string $scope):void{
        $digest=hash_hmac('sha256','telnyx:message:'.$reference,NotificationSupport::salt());
        $now=NotificationSupport::now();
        try{
            $this->provider->insertMessage(array(
                'uid'=>NotificationSupport::uid(),'provider'=>'telnyx','channel'=>'whatsapp',
                'message_reference_digest'=>$digest,'notification_id'=>$correlationId,'attempt_id'=>0,
                'correlation_kind'=>$kind,'correlation_scope'=>$scope,'provider_template_name'=>$name,'provider_template_language'=>$language,'state'=>'sent',
                'created_at'=>$now,'updated_at'=>$now,
            ));
        }catch(\Throwable $error){
            if($this->provider->messageForReference($digest))return;
            throw $error;
        }
    }
    private function remember(object $notification,object $attempt,string $reference,string $name,string $language):void{
        $digest=hash_hmac('sha256','telnyx:message:'.$reference,NotificationSupport::salt());
        $now=NotificationSupport::now();
        try{
            $this->provider->insertMessage(array(
                'uid'=>NotificationSupport::uid(),'provider'=>'telnyx','channel'=>'whatsapp',
                'message_reference_digest'=>$digest,'notification_id'=>(int)$notification->id,'attempt_id'=>(int)$attempt->id,
                'correlation_kind'=>'canonical','correlation_scope'=>'canonical','provider_template_name'=>$name,'provider_template_language'=>$language,'state'=>'sent',
                'created_at'=>$now,'updated_at'=>$now,
            ));
        }catch(\Throwable $error){
            if($this->provider->messageForReference($digest))return;
            throw $error;
        }
    }
    private function post(string $url,array $args){
        return is_callable($this->http)?($this->http)($url,$args):wp_remote_post($url,$args);
    }
}
