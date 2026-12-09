<?php
$root=dirname(__DIR__);
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppConfiguration.php';
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppConfiguration;
final class DznMetaConfigSettings {
    public function __construct(public array $values=array()){}
    public function value(string $provider,string $field):string{return (string)($this->values[$provider][$field]??'');}
}
$complete=array('whatsapp'=>array(
    'app_id'=>'123456789','business_account_id'=>'1421107699354690','phone_number_id'=>'987654321',
    'access_token'=>'token-value','app_secret'=>'secret-value','verify_token'=>'verify-value','graph_api_version'=>'v23.0',
));
$settings=new DznMetaConfigSettings($complete);$configuration=new MetaWhatsAppConfiguration($settings);
if(!$configuration->ready()||!$configuration->sendReady()||!$configuration->webhookReady())throw new RuntimeException('complete Meta configuration must be ready');
if($configuration->apiVersion()!=='v23.0'||$configuration->phoneNumberId()!=='987654321')throw new RuntimeException('Meta configuration projection failed');
$missing=new DznMetaConfigSettings(array('whatsapp'=>array('phone_number_id'=>'1','access_token'=>'t')));
$partial=new MetaWhatsAppConfiguration($missing);
if($partial->ready()||!$partial->sendReady()||$partial->webhookReady())throw new RuntimeException('Meta readiness must require all credentials');
$invalid=new DznMetaConfigSettings($complete);$invalid->values['whatsapp']['graph_api_version']='../../v1';
$bad=new MetaWhatsAppConfiguration($invalid);
if($bad->versionValid()||$bad->apiVersion()!=='v23.0')throw new RuntimeException('invalid Graph version must not become a URL path');
$legacy=new DznMetaConfigSettings(array('sms'=>array('api_key'=>'t'),'whatsapp'=>array('sender_id'=>'+15550000001','waba_id'=>'1','messaging_profile_id'=>'p','webhook_public_key'=>'k')));
if((new MetaWhatsAppConfiguration($legacy))->ready())throw new RuntimeException('Telnyx-shaped settings must never satisfy Meta readiness');
echo "Meta WhatsApp configuration unit passed\n";
