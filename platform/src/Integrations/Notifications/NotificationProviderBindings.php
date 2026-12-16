<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Core\Application\NotificationTransportPort;
use Delnavazan\Platform\Integrations\MetaWhatsAppAdapter;
use Delnavazan\Platform\Integrations\SmsIrAdapter;

/**
 * Deployment composition for Meta WhatsApp Cloud API and SMS.ir.
 *
 * WhatsApp is exposed only when the Meta phone number, access token, app secret and verify token are
 * present; SMS only when SMS.ir is configured *and* its live test succeeded. A transport that cannot
 * receive verified delivery evidence is not offered. Meta is the only WhatsApp provider.
 */
final class NotificationProviderBindings {
    /** @return array<int,array{channel:string,provider?:string,configured:bool,port:NotificationTransportPort}> */
    public static function bindings($settings=null):array{
        $settings??=new IntegrationSettingsService();
        $bindings=array();
        if(function_exists('apply_filters')&&(bool)apply_filters('dzn_notification_email_transport_configured',false)){
            $bindings[]=array('channel'=>'email','configured'=>true,'port'=>new WordPressEmailTransport(array(__CLASS__,'sendEmail')));
        }
        if(is_object($settings)&&method_exists($settings,'verified')&&$settings->verified('sms_ir')){
            $adapter=new SmsIrAdapter($settings);
            $bindings[]=array('channel'=>'sms','provider'=>'sms_ir','configured'=>true,'port'=>new SmsTransport(array($adapter,'send')));
        }
        $meta=new MetaWhatsAppConfiguration($settings);
        if($meta->ready()){
            $adapter=new MetaWhatsAppAdapter($settings);
            $bindings[]=array('channel'=>'whatsapp','provider'=>'meta','configured'=>true,'port'=>new WhatsAppTransport(array($adapter,'send')));
        }
        return $bindings;
    }
    /** The generic runtime reports only WordPress-mail hand-off, never mailbox delivery. */
    public static function sendEmail(array $command):array{
        $to=trim((string)($command['to']??''));$subject=trim((string)($command['subject']??''));$body=(string)($command['body']??'');
        if(!is_email($to))return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable');
        if($subject===''||trim($body)==='')return array('acknowledged'=>false,'permanent_failure'=>'send_refused');
        $accepted=DelnavazanEmailRenderer::send($to,$subject,$body,array('locale'=>(string)($command['locale']??NotificationCatalogue::PRIMARY_LOCALE),'audience'=>(string)($command['audience']??''),'button_parts'=>$command['button_parts']??null));
        return array('acknowledged'=>$accepted,'permanent_failure'=>$accepted?null:'send_refused');
    }
    public static function filter($bindings):array{
        $bindings=is_array($bindings)?$bindings:array();
        $existing=array();
        foreach($bindings as $binding)if(is_array($binding)&&!empty($binding['configured'])&&isset($binding['channel']))$existing[(string)$binding['channel'].'|'.(string)($binding['provider']??'')]=true;
        foreach(self::bindings() as $binding){$key=(string)$binding['channel'].'|'.(string)($binding['provider']??'');if(!isset($existing[$key]))$bindings[]=$binding;}
        return $bindings;
    }
}
