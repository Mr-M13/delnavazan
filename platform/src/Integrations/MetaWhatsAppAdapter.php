<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\NotificationSupport;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationAttemptRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationProviderRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationTemplateRepository;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppConfiguration;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;

/**
 * Meta WhatsApp Cloud API adapter for reviewed, approved business-initiated templates.
 *
 * The event allowlist and the positional body contract come from MetaWhatsAppTemplateRegistry. A
 * locally configured template is never enough: the last Meta refresh must report APPROVED and the
 * body parameter count must match. A provider error is recorded as this channel's evidence only and
 * never activates SMS or email.
 */
final class MetaWhatsAppAdapter {
    public function __construct(
        private $settings,
        private $http=null,
        private ?NotificationProviderRepository $provider=null,
        private ?NotificationRepository $notifications=null,
        private ?NotificationAttemptRepository $attempts=null,
        private ?NotificationTemplateRepository $templates=null,
        private ?MetaWhatsAppTemplateAuthority $authority=null,
        private ?MetaWhatsAppConfiguration $configuration=null
    ){
        $this->provider??=new NotificationProviderRepository();
        $this->notifications??=new NotificationRepository();
        $this->attempts??=new NotificationAttemptRepository();
        $this->templates??=new NotificationTemplateRepository();
        $this->authority??=new MetaWhatsAppTemplateAuthority($settings);
        $this->configuration??=new MetaWhatsAppConfiguration($settings);
    }

    /** Explicit operator test against one reviewed template. No canonical aggregate is created. */
    public function sendTest(string $to,string $name,string $language,array $parameters):array{
        $to=PhoneNumberNormalizer::toE164($to);
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('state'=>'failed','code'=>'destination_invalid');
        if(!$this->configuration->sendReady())return array('state'=>'failed','code'=>'meta_configuration_incomplete');
        $definition=$this->reviewedByName($name,$language);
        if($definition===null)return array('state'=>'failed','code'=>'meta_test_template_not_reviewed');
        $approved=$this->authority->resolve((string)$definition['event_key'],(string)$definition['locale']);
        if($approved['state']!==MetaWhatsAppTemplateAuthority::MAPPED)return array('state'=>'failed','code'=>'meta_test_template_not_approved','reason'=>$approved['reason']);
        foreach($definition['variable_order'] as $code)if(!array_key_exists($code,$parameters))return array('state'=>'failed','code'=>'test_template_variable_missing');
        $payload=self::templatePayload($to,$name,$language,$definition['variable_order'],$parameters);
        $response=$this->post($this->endpoint(),$this->args($payload));
        if(is_wp_error($response))return array('state'=>'failed','code'=>'meta_transport_failed','template'=>$name,'language'=>$language);
        $status=(int)wp_remote_retrieve_response_code($response);
        $body=json_decode((string)wp_remote_retrieve_body($response),true);
        if($status>=200&&$status<300){
            $reference=is_array($body)?(string)($body['messages'][0]['id']??''):'';
            if($reference!=='')$this->rememberTest($reference,$name,$language);
            return array('state'=>'success','code'=>'meta_accepted','http'=>$status,'template'=>$name,'language'=>$language,'reference_present'=>$reference!=='');
        }
        return array_merge(array('state'=>'failed','code'=>'meta_http_'.$status,'http'=>$status,'template'=>$name,'language'=>$language),self::providerError(is_array($body)?$body:null));
    }

    /** Canonical transport hand-off used by the notification runtime. */
    public function send(array $command):array{
        $to=PhoneNumberNormalizer::toE164((string)($command['to']??''));
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable');
        if(!$this->configuration->sendReady())return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'meta_configuration_incomplete');
        $notification=$this->notification($command);
        $attempt=$this->attempt($command,$notification);
        if($notification&&$attempt&&$this->provider->messageForAttempt((int)$notification->id,(int)$attempt->id,'whatsapp','canonical')){
            return array('acknowledged'=>true,'permanent_failure'=>null,'idempotent'=>true);
        }
        $mapped=$this->mapping($command);
        if($mapped===null)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'template_not_mapped');
        foreach($mapped['variable_order'] as $code)if(!array_key_exists($code,(array)($command['parameters']??array())))return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'variable_contract_mismatch');
        $payload=self::templatePayload($to,$mapped['name'],$mapped['language'],$mapped['variable_order'],(array)($command['parameters']??array()));
        $response=$this->post($this->endpoint(),$this->args($payload));
        if(is_wp_error($response))return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'transport','ambiguous'=>true);
        [$statusValid,$status,$body,$reference]=self::responseParts($response);
        if(!$statusValid)return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'provider_status_unconfirmed','reason'=>'provider_status_unconfirmed','http'=>null,'provider_attempted'=>true,'provider_reference_present'=>$reference!=='','ambiguous'=>true);
        if($status<200||$status>=300){
            if($reference!=='')return self::conflictResponse($status,$body);
            $permanent=self::permanentFailure($status);
            return array_merge(array('acknowledged'=>false,'permanent_failure'=>$permanent,'http'=>$status,'provider_attempted'=>true,'ambiguous'=>$permanent===null),self::providerError($body));
        }
        if($reference==='')return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'provider_acknowledgement_unconfirmed','reason'=>'provider_acknowledgement_unconfirmed','http'=>$status,'provider_attempted'=>true,'ambiguous'=>true);
        if($notification&&$attempt)$this->remember($notification,$attempt,$reference,$mapped['name'],$mapped['language']);
        return array('acknowledged'=>true,'permanent_failure'=>null,'provider_attempted'=>true,'provider_reference_present'=>true,'channel'=>'whatsapp');
    }

    /** Business hand-off for a durable booking/intro queue; attempt_id 0 is a tracked receipt. */
    public function sendBookingNotification(string $to,int $notificationId,string $eventKey,array $parameters,string $scope='booking_notification'):array{
        $to=PhoneNumberNormalizer::toE164($to);
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable');
        if($notificationId<1)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'booking_notification_required');
        if($this->provider->messageForAttempt($notificationId,0,'whatsapp',$scope))return array('acknowledged'=>true,'permanent_failure'=>null,'idempotent'=>true);
        if(!$this->configuration->sendReady())return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'meta_configuration_incomplete');
        $mapped=$this->eventMapping($eventKey);
        if($mapped===null)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'template_not_mapped');
        foreach($mapped['variable_order'] as $code)if(!array_key_exists($code,$parameters))return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'variable_contract_mismatch');
        $payload=self::templatePayload($to,$mapped['name'],$mapped['language'],$mapped['variable_order'],$parameters);
        $response=$this->post($this->endpoint(),$this->args($payload));
        if(is_wp_error($response))return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'transport','ambiguous'=>true);
        [$statusValid,$status,$body,$reference]=self::responseParts($response);
        if(!$statusValid)return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'provider_status_unconfirmed','reason'=>'provider_status_unconfirmed','http'=>null,'provider_attempted'=>true,'provider_reference_present'=>$reference!=='','ambiguous'=>true);
        if($status<200||$status>=300){
            // A provider message id paired with a rejection HTTP status is conflicting evidence;
            // never record it as a retry-authorizing refusal.
            if($reference!=='')return self::conflictResponse($status,$body);
            $permanent=self::permanentFailure($status);
            return array_merge(array('acknowledged'=>false,'permanent_failure'=>$permanent,'http'=>$status,'provider_attempted'=>true,'ambiguous'=>$permanent===null),self::providerError($body));
        }
        if($reference===''){
            // A 2xx without a provider message id does not establish acceptance; keep the
            // outcome ambiguous so the queue blocks it for review instead of recording hand-off.
            return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'provider_acknowledgement_unconfirmed','reason'=>'provider_acknowledgement_unconfirmed','ambiguous'=>true,'http'=>$status,'provider_attempted'=>true);
        }
        $receiptFailure=false;
        try{$this->rememberCorrelated($reference,$notificationId,$mapped['name'],$mapped['language'],'tracked',$scope);}
        catch(\Throwable $error){$receiptFailure=true;}
        return array('acknowledged'=>true,'permanent_failure'=>null,'provider_attempted'=>true,'provider_reference_present'=>true,'channel'=>'whatsapp','receipt_persistence_failed'=>$receiptFailure);
    }

    /** Event-owned durable send with a stable idempotency key (admin intro alert). */
    public function sendEventOnce(string $to,string $eventKey,array $parameters,string $idempotencyKey):array{
        $to=PhoneNumberNormalizer::toE164($to);
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable');
        if(trim($idempotencyKey)==='')return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'idempotency_key_required');
        $scope='event_once_'.substr(hash_hmac('sha256','meta:event:'.$idempotencyKey,NotificationSupport::salt()),0,16);
        if($this->provider->messageForAttempt(0,0,'whatsapp',$scope))return array('acknowledged'=>true,'permanent_failure'=>null,'idempotent'=>true);
        $mapped=$this->eventMapping($eventKey);
        if($mapped===null)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'template_not_mapped');
        return $this->sendManual($to,(string)$mapped['name'],(string)$mapped['language'],(array)$mapped['variable_order'],$parameters,0,null,$scope);
    }

    /**
     * Manual send is limited to a reviewed allowlisted event template. Free-form announcement names are
     * refused: WhatsApp is not an operator broadcast surface and is never a fallback channel.
     */
    public function sendManual(string $to,string $templateName,string $language,array $order,array $parameters,int $correlationId,?string $idempotencyKey=null,string $scope='manual'):array{
        $to=PhoneNumberNormalizer::toE164($to);
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$to))return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable');
        if(!$this->configuration->sendReady())return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'meta_configuration_incomplete');
        $definition=$this->reviewedByName($templateName,$language);
        if($definition===null)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'template_not_reviewed');
        $expected=array_values($definition['variable_order']);
        if(array_values($order)!==$expected)return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'variable_contract_mismatch');
        foreach($expected as $code)if(!array_key_exists($code,$parameters)||trim((string)$parameters[$code])==='')return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'variable_contract_mismatch');
        $payload=self::templatePayload($to,$templateName,$language,$expected,$parameters);
        $response=$this->post($this->endpoint(),$this->args($payload));
        if(is_wp_error($response))return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'transport','ambiguous'=>true);
        [$statusValid,$status,$body,$reference]=self::responseParts($response);
        if(!$statusValid)return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'provider_status_unconfirmed','reason'=>'provider_status_unconfirmed','http'=>null,'provider_attempted'=>true,'provider_reference_present'=>$reference!=='','ambiguous'=>true);
        if($status<200||$status>=300){
            if($reference!=='')return self::conflictResponse($status,$body);
            $permanent=self::permanentFailure($status);
            return array_merge(array('acknowledged'=>false,'permanent_failure'=>$permanent,'http'=>$status,'provider_attempted'=>true,'ambiguous'=>$permanent===null),self::providerError($body));
        }
        if($reference==='')return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'provider_acknowledgement_unconfirmed','reason'=>'provider_acknowledgement_unconfirmed','http'=>$status,'provider_attempted'=>true,'ambiguous'=>true);
        $this->rememberCorrelated($reference,$correlationId,$templateName,$language,'tracked',$scope);
        return array('acknowledged'=>true,'permanent_failure'=>null,'provider_attempted'=>true,'provider_reference_present'=>true,'channel'=>'whatsapp');
    }

    /** @param string[] $order @param array<string,string> $parameters */
    public static function templatePayload(string $to,string $name,string $language,array $order,array $parameters):array{
        $params=array();
        foreach($order as $code)$params[]=array('type'=>'text','text'=>(string)$parameters[$code]);
        return array(
            'messaging_product'=>'whatsapp','recipient_type'=>'individual','to'=>$to,'type'=>'template',
            'template'=>array(
                'name'=>$name,
                'language'=>array('code'=>$language),
                'components'=>array(array('type'=>'body','parameters'=>$params)),
            ),
        );
    }

    /** Reduce a Meta error body to safe evidence; never echo the recipient or the request body. */
    public static function providerError(?array $body):array{
        $error=is_array($body)&&is_array($body['error']??null)?$body['error']:null;
        if(!is_array($error))return array('provider_code'=>null,'provider_title'=>null,'provider_detail'=>null);
        return array(
            'provider_code'=>isset($error['code'])?(string)$error['code']:null,
            'provider_title'=>self::safeProviderText((string)($error['error_user_title']??$error['type']??''),80),
            'provider_detail'=>self::safeProviderText((string)($error['error_user_msg']??$error['message']??''),240),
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
    /** @return array{0:bool,1:int,2:?array,3:string} validated status, decoded body and trimmed provider message id */
    private static function responseParts($response):array{
        $raw=wp_remote_retrieve_response_code($response);
        $valid=(is_int($raw)||(is_float($raw)&&floor($raw)==$raw)||(is_string($raw)&&ctype_digit(trim($raw)))) && (int)$raw>=100 && (int)$raw<=599;
        $status=$valid?(int)$raw:0;
        $body=json_decode((string)wp_remote_retrieve_body($response),true);
        $body=is_array($body)?$body:null;
        $rawReference=$body['messages'][0]['id']??null;
        $reference=is_string($rawReference)?trim($rawReference):'';
        return array($valid,$status,$body,$reference);
    }

    private static function conflictResponse(int $status,?array $body):array{
        return array_merge(array(
            'acknowledged'=>false,'permanent_failure'=>null,'failure'=>'conflicting_response',
            'reason'=>'provider_response_conflicting','http'=>$status,'provider_attempted'=>true,
            'provider_reference_present'=>true,'ambiguous'=>true,
        ),self::providerError($body));
    }

    public static function permanentFailure(int $status):?string{
        if(in_array($status,array(408,425,429),true)||$status>=500)return null;
        return 'send_refused';
    }

    private function endpoint():string{
        return 'https://graph.facebook.com/'.$this->configuration->apiVersion().'/'.rawurlencode($this->configuration->phoneNumberId()).'/messages';
    }
    private function args(array $payload):array{
        return array(
            'timeout'=>20,'redirection'=>0,
            'headers'=>array('Authorization'=>'Bearer '.$this->configuration->accessToken(),'Content-Type'=>'application/json'),
            'body'=>wp_json_encode($payload),
        );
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
        if($channel!=='whatsapp'||!MetaWhatsAppTemplateRegistry::allowlisted($eventKey))return null;
        $approved=$this->authority->resolve($eventKey,$locale);
        if($approved['state']!==MetaWhatsAppTemplateAuthority::MAPPED)return null;
        return array('name'=>$approved['name'],'language'=>$approved['language'],'variable_order'=>$approved['variable_order']);
    }
    /** @return array{name:string,language:string,variable_order:string[]}|null */
    private function eventMapping(string $eventKey):?array{
        if(!MetaWhatsAppTemplateRegistry::allowlisted($eventKey))return null;
        $approved=$this->authority->resolve($eventKey,'fa-IR');
        if($approved['state']!==MetaWhatsAppTemplateAuthority::MAPPED)return null;
        return array('name'=>$approved['name'],'language'=>$approved['language'],'variable_order'=>$approved['variable_order']);
    }
    /** @return array{event_key:string,audience:string,name:string,locale:string,language:string,variable_order:string[]}|null */
    private function reviewedByName(string $name,string $language):?array{
        foreach(MetaWhatsAppTemplateRegistry::definitions() as $definition){
            if($definition['name']===$name&&$definition['language']===$language)return $definition;
        }
        return null;
    }
    private function notification(array $command):?object{
        $key=(string)($command['notification_key_digest']??'');
        return $key===''?null:$this->notifications->byKeyDigest($key);
    }
    private function attempt(array $command,?object $notification):?object{
        if(!$notification)return null;
        return $this->attempts->bySequence((int)$notification->id,(int)($command['attempt_sequence']??0));
    }
    private function rememberTest(string $reference,string $name,string $language):void{
        $digest=hash_hmac('sha256','meta:message:'.$reference,NotificationSupport::salt());$now=NotificationSupport::now();
        try{$this->provider->insertMessage(array(
            'uid'=>NotificationSupport::uid(),'provider'=>'meta','channel'=>'whatsapp','message_reference_digest'=>$digest,
            'notification_id'=>0,'attempt_id'=>0,'correlation_kind'=>'test','provider_template_name'=>$name,'provider_template_language'=>$language,
            'state'=>'sent','created_at'=>$now,'updated_at'=>$now,
        ));}catch(\Throwable $error){if(!$this->provider->messageForReference($digest))throw $error;}
    }
    private function rememberCorrelated(string $reference,int $correlationId,string $name,string $language,string $kind,string $scope):void{
        $digest=hash_hmac('sha256','meta:message:'.$reference,NotificationSupport::salt());$now=NotificationSupport::now();
        try{$this->provider->insertMessage(array(
            'uid'=>NotificationSupport::uid(),'provider'=>'meta','channel'=>'whatsapp','message_reference_digest'=>$digest,
            'notification_id'=>$correlationId,'attempt_id'=>0,'correlation_kind'=>$kind,'correlation_scope'=>$scope,
            'provider_template_name'=>$name,'provider_template_language'=>$language,'state'=>'sent','created_at'=>$now,'updated_at'=>$now,
        ));}catch(\Throwable $error){if($this->provider->messageForReference($digest))return;throw $error;}
    }
    private function remember(object $notification,object $attempt,string $reference,string $name,string $language):void{
        $digest=hash_hmac('sha256','meta:message:'.$reference,NotificationSupport::salt());$now=NotificationSupport::now();
        try{$this->provider->insertMessage(array(
            'uid'=>NotificationSupport::uid(),'provider'=>'meta','channel'=>'whatsapp','message_reference_digest'=>$digest,
            'notification_id'=>(int)$notification->id,'attempt_id'=>(int)$attempt->id,
            'correlation_kind'=>'canonical','correlation_scope'=>'canonical','provider_template_name'=>$name,'provider_template_language'=>$language,
            'state'=>'sent','created_at'=>$now,'updated_at'=>$now,
        ));}catch(\Throwable $error){if($this->provider->messageForReference($digest))return;throw $error;}
    }
    private function post(string $url,array $args){return is_callable($this->http)?($this->http)($url,$args):wp_remote_post($url,$args);}
}
