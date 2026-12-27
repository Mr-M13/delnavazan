<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Integrations\MetaWhatsAppAdapter;

/**
 * Administrator-triggered delivery verification through the production transport composition.
 *
 * Email and SMS use the same configured provider binding ports the runtime uses. WhatsApp uses the
 * reviewed Meta event-template path (`sendEventOnce`) with the same mapping authority as production
 * event notifications. This service deliberately has no direct provider test-send adapter and never
 * bypasses channel configuration: a disabled or unconfigured provider is reported as a failure.
 *
 * Results are labeled hand-off, not mailbox/provider delivery confirmation. The bounded history is
 * an operator diagnostic log with explicit retry support; it is never a notification business event.
 */
final class NotificationTestDeliveryService {
    public const OPTION_DESTINATIONS='dzn_notification_test_destinations_v1';
    public const OPTION_HISTORY='dzn_notification_test_history_v1';
    public const DEFAULT_EMAIL='hamed.moqadasi@yahoo.com';
    public const DEFAULT_PHONE='+61481122452';
    public const HISTORY_LIMIT=25;
    public const CHANNELS=array('email','sms','whatsapp');

    /** @return array{email:string,phone:string} */
    public function destinations():array{
        $saved=function_exists('get_option')?get_option(self::OPTION_DESTINATIONS,array()):array();
        $saved=is_array($saved)?$saved:array();
        $email=trim((string)($saved['email']??''));
        if(!$this->validEmail($email))$email=self::DEFAULT_EMAIL;
        $phone=(string)($saved['phone']??'');
        $normalized=PhoneNumberNormalizer::toE164($phone);
        if(!$this->validPhone($normalized))$normalized=self::DEFAULT_PHONE;
        return array('email'=>$email,'phone'=>$normalized);
    }

    /** @return array{email:string,phone:string} */
    public function saveDestinations(string $email,string $phone):array{
        $email=trim($email);
        if(!$this->validEmail($email))throw new \InvalidArgumentException('test_email_invalid');
        $normalized=PhoneNumberNormalizer::toE164(trim($phone));
        if(!$this->validPhone($normalized))throw new \InvalidArgumentException('test_phone_invalid');
        $saved=array('email'=>$email,'phone'=>$normalized);
        if(function_exists('update_option'))update_option(self::OPTION_DESTINATIONS,$saved,false);
        return $saved;
    }

    /** @return array<int,array<string,mixed>> */
    public function history():array{
        $rows=function_exists('get_option')?get_option(self::OPTION_HISTORY,array()):array();
        if(!is_array($rows))return array();
        $out=array();
        foreach($rows as $row){
            if(!is_array($row)||!isset($row['id'],$row['channel'],$row['status']))continue;
            $out[]=$row;
        }
        return array_slice($out,0,self::HISTORY_LIMIT);
    }

    /**
     * Send one operator-triggered test through the production provider path.
     *
     * @return array<string,mixed> persisted attempt row
     */
    public function send(string $channel,?string $email=null,?string $phone=null,?string $retryOf=null):array{
        if(!in_array($channel,self::CHANNELS,true))throw new \InvalidArgumentException('test_channel_invalid');
        $settings=new IntegrationSettingsService();
        $destinations=$this->destinations();
        if($channel==='email'){
            $to=trim((string)($email??$destinations['email']));
            if(!$this->validEmail($to))throw new \InvalidArgumentException('test_email_invalid');
            $eventKey='lesson.reminder.student';
        }else{
            $to=PhoneNumberNormalizer::toE164((string)($phone??$destinations['phone']));
            if(!$this->validPhone($to))throw new \InvalidArgumentException('test_phone_invalid');
            $eventKey=$channel==='sms'?'booking.new.teacher':'lesson.reminder.student';
        }
        $locale=NotificationCatalogue::PRIMARY_LOCALE;
        $event=(array)(NotificationCatalogue::get($eventKey)??array());
        $variables=NotificationCatalogue::previewVariables($eventKey);
        $fallback=NotificationCatalogue::defaultCopy($eventKey,$channel,$locale);
        if(!is_array($fallback))$fallback=array('subject'=>'Delnavazan test notification','body'=>'This is a test notification from Delnavazan.');
        $subject='';$body='';$buttonParts=null;
        if($channel!=='whatsapp'){
            $copy=$channel==='email'
                ?NotificationCopyResolver::email($eventKey,$locale,$variables,$fallback)
                :NotificationCopyResolver::message($eventKey,'sms',$locale,$variables,$fallback);
            $subject=$this->replaceVariables((string)($copy['subject']??$fallback['subject']??''),$variables);
            $body=$this->replaceVariables((string)($copy['body']??$fallback['body']??''),$variables);
            $buttonParts=$channel==='email'?(($copy['button_parts']??null) ?: null):null;
        }
        $idempotencyKey='dzn-notification-test:'.($retryOf!==null?$retryOf.':':' ').bin2hex(random_bytes(10));
        $idempotencyKey=str_replace(' ','',$idempotencyKey);
        $response=array();$status='failed';$reason='';$message='';
        try{
            if($channel==='email'){
                $binding=$this->binding('email',$settings);
                if($binding===null){
                    $reason='email_provider_unavailable';$message='WordPress mail is not ready. Check Integrations → Email.';
                }else{
                    $result=$binding['port']->handoff(array('to'=>$to,'subject'=>$subject,'body'=>$body,'locale'=>$locale,'audience'=>(string)($event['audience']??'student'),'button_parts'=>$buttonParts));
                    $response=is_array($result)?$result:array();
                }
            }elseif($channel==='sms'){
                $binding=$this->binding('sms',$settings);
                if($binding===null){
                    $reason='sms_provider_unavailable';$message='SMS.ir is not configured and verified. Check Integrations → SMS.';
                }else{
                    $result=(new \Delnavazan\Platform\Integrations\SmsIrAdapter($settings))->sendBookingNotification($to,1,'',$eventKey,$variables);
                    $response=is_array($result)?$result:array();
                }
            }else{
                $meta=new MetaWhatsAppConfiguration($settings);
                if(!$meta->sendReady()){
                    $reason='whatsapp_provider_unavailable';$message='Meta WhatsApp sending is not configured. Check Integrations → WhatsApp.';
                }else{
                    $order=MetaWhatsAppTemplateRegistry::variableOrder($eventKey);
                    $samples=MetaWhatsAppTemplateRegistry::sampleParameters();
                    $parameters=array();
                    foreach($order as $name)$parameters[$name]=(string)($samples[$name]??'');
                    $result=(new MetaWhatsAppAdapter($settings))->sendEventOnce($to,$eventKey,$parameters,$idempotencyKey);
                    $response=is_array($result)?$result:array();
                }
            }
            if($reason===''){
                if(!empty($response['acknowledged'])){
                    $status='handed_off';
                    $message=$channel==='email'
                        ?'Handed off to the production WordPress mail path; mailbox delivery is not confirmed.'
                        :($channel==='sms'
                            ?'Handed off to SMS.ir through the production provider path; delivery confirmation depends on provider evidence.'
                            :'Handed off to Meta WhatsApp through the production event-template path; delivery confirmation depends on provider evidence.');
                }elseif(!empty($response['ambiguous'])){
                    $status='uncertain';
                    $reason=(string)($response['reason']??$response['provider_outcome']??'provider_outcome_uncertain');
                    $message='The provider outcome is uncertain. Delivery may or may not have occurred; retry may create a second message.';
                }else{
                    $status='failed';
                    $reason=(string)($response['reason']??$response['permanent_failure']??'send_refused');
                    $message=$this->failureMessage($channel,$reason);
                }
            }
        }catch(\Throwable $error){
            $status='failed';$reason='provider_exception';
            $message='The production provider path raised an error ('.get_class($error).').';
        }
        $row=array(
            'id'=>bin2hex(random_bytes(10)),
            'channel'=>$channel,
            'destination'=>$to,
            'event_key'=>$eventKey,
            'locale'=>$locale,
            'status'=>$status,
            'acknowledged'=>$status==='handed_off',
            'permanent_failure'=>(string)($response['permanent_failure']??''),
            'reason'=>$reason,
            'provider_code'=>(int)($response['provider_code']??0),
            'message'=>$message,
            'provider_attempted'=>!empty($response['provider_attempted']),
            'provider_reference_present'=>!empty($response['provider_reference_present']),
            'ambiguous'=>!empty($response['ambiguous'])||$status==='uncertain',
            'provider_outcome'=>substr((string)($response['provider_outcome']??''),0,80),
            'attempted_at'=>gmdate('c'),
            'retry_of'=>$retryOf,
            'actor_id'=>function_exists('get_current_user_id')?(int)get_current_user_id():0,
        );
        $this->remember($row);
        return $row;
    }

    /**
     * Retry one failed or uncertain attempt with a fresh idempotency key and the recorded destination.
     *
     * @return array<string,mixed>
     */
    public function retry(string $deliveryId):array{
        foreach($this->history() as $row){
            if((string)$row['id']!==$deliveryId)continue;
            $channel=(string)$row['channel'];
            $destination=(string)($row['destination']??'');
            if(!in_array($channel,self::CHANNELS,true))throw new \InvalidArgumentException('test_channel_invalid');
            return $channel==='email'
                ?$this->send($channel,$destination,null,$deliveryId)
                :$this->send($channel,null,$destination,$deliveryId);
        }
        throw new \InvalidArgumentException('test_delivery_not_found');
    }

    /** @param array<string,mixed> $row */
    private function remember(array $row):void{
        $rows=$this->history();
        array_unshift($rows,$row);
        $rows=array_slice($rows,0,self::HISTORY_LIMIT);
        if(function_exists('update_option'))update_option(self::OPTION_HISTORY,$rows,false);
    }

    /** @return array{channel:string,configured:bool,port:object}|null */
    private function binding(string $channel,IntegrationSettingsService $settings):?array{
        foreach(NotificationProviderBindings::bindings($settings) as $binding){
            if((string)($binding['channel']??'')===$channel&&isset($binding['port'])&&is_object($binding['port']))return $binding;
        }
        // The WordPress filter is registered by WordPressMailSettings in the full bootstrap. The
        // explicit production email port keeps the same wrapper when the binding is ready but the
        // filter has not been registered in a focused runtime/test composition.
        if($channel==='email'&&$settings->ready('email'))return array('channel'=>'email','configured'=>true,'port'=>new WordPressEmailTransport(array(NotificationProviderBindings::class,'sendEmail')));
        return null;
    }

    /** @param array<string,mixed> $variables */
    private function replaceVariables(string $value,array $variables):string{
        $replace=array();
        foreach($variables as $key=>$replacement)$replace['{{'.$key.'}}']=(string)$replacement;
        return strtr($value,$replace);
    }

    private function failureMessage(string $channel,string $reason):string{
        return match($reason){
            'contact_unusable','test_email_invalid','test_phone_invalid'=>'The destination contact is invalid or unusable.',
            'no_route'=>'No configured production route can deliver this channel.',
            'send_refused'=>'The production provider refused the hand-off.',
            'parameter_validation','provider_parameter_validation','sms_parameter_too_long','sms_parameter_missing','parameter_too_long','parameter_missing'=>'The SMS template parameters failed validation; no invalid payload was sent.',
            'template_not_mapped'=>'The reviewed Meta template for this event is not mapped or approved.',
            'variable_contract_mismatch'=>'The mapped provider template does not match the reviewed variable contract.',
            'meta_configuration_incomplete'=>'Meta WhatsApp sending is not configured completely.',
            default=>'The production provider did not acknowledge the hand-off ('.($reason!==''?$reason:'unknown_error').').',
        };
    }

    private function validEmail(string $value):bool{
        if($value==='')return false;
        if(function_exists('is_email'))return (bool)is_email($value);
        return filter_var($value,FILTER_VALIDATE_EMAIL)!==false;
    }

    private function validPhone(string $value):bool{
        return preg_match('/^\+[1-9][0-9]{7,14}$/',$value)===1;
    }
}
