<?php
$root=dirname(__DIR__);
$GLOBALS['wpdb']=(object)array('prefix'=>'wp_');
$GLOBALS['dzn_email_enabled']=false;
function apply_filters(string $tag,mixed $value):mixed{return $tag==='dzn_notification_email_transport_configured'&&!empty($GLOBALS['dzn_email_enabled'])?true:$value;}
require_once $root.'/src/Core/Application/NotificationTransportPort.php';
require_once $root.'/src/Core/Application/NotificationRule.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationRepository.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationAttemptRepository.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationTemplateRepository.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationProviderRepository.php';
require_once $root.'/src/Integrations/Notifications/SmsTransport.php';
require_once $root.'/src/Integrations/Notifications/WhatsAppTransport.php';
require_once $root.'/src/Integrations/Notifications/WordPressEmailTransport.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppConfiguration.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppTemplateAuthority.php';
require_once $root.'/src/Integrations/Notifications/NotificationProviderBindings.php';
require_once $root.'/src/Integrations/SmsIrAdapter.php';
require_once $root.'/src/Integrations/MetaWhatsAppAdapter.php';
use Delnavazan\Platform\Integrations\Notifications\NotificationProviderBindings;
use Delnavazan\Platform\Integrations\Notifications\SmsTransport;
use Delnavazan\Platform\Integrations\Notifications\WhatsAppTransport;
use Delnavazan\Platform\Integrations\MetaWhatsAppAdapter;
class DznMetaBindingSettings {
    public function __construct(private array $values){}
    public function value(string $provider,string $field):string{return (string)($this->values[$provider][$field]??'');}
    public function verified(string $provider):bool{return $provider==='sms_ir'&&!empty($this->values['sms_ir']['verified']);}
}
$settings=new DznMetaBindingSettings(array(
    'sms_ir'=>array('api_key'=>'test-key','sender_id'=>'300000','verified'=>true),
    'whatsapp'=>array('app_id'=>'123','business_account_id'=>'1421107699354690','phone_number_id'=>'987654321','access_token'=>'token','app_secret'=>'secret','verify_token'=>'verify','graph_api_version'=>'v23.0'),
));
$bindings=NotificationProviderBindings::bindings($settings);
if(count($bindings)!==2||$bindings[0]['channel']!=='sms'||$bindings[0]['provider']!=='sms_ir'||$bindings[1]['channel']!=='whatsapp'||$bindings[1]['provider']!=='meta')throw new RuntimeException('SMS.ir and Meta bindings must be exposed');
if(!$bindings[0]['port'] instanceof SmsTransport||!$bindings[1]['port'] instanceof WhatsAppTransport)throw new RuntimeException('provider bindings must use the channel-neutral transports');
$unverified=new DznMetaBindingSettings(array('sms_ir'=>array('api_key'=>'k','sender_id'=>'1','verified'=>false),'whatsapp'=>array('phone_number_id'=>'1','access_token'=>'t')));
if(count(NotificationProviderBindings::bindings($unverified))!==0)throw new RuntimeException('unverified SMS.ir and incomplete Meta must stay unconfigured');
$GLOBALS['dzn_email_enabled']=true;
$email=NotificationProviderBindings::bindings($unverified);
if(count($email)!==1||$email[0]['channel']!=='email')throw new RuntimeException('email binding must be independent of mobile providers');
$GLOBALS['dzn_email_enabled']=false;
$payload=MetaWhatsAppAdapter::templatePayload('+15550001111','dzn_class_reminder_student_fa','fa',array('name','course','teacher','when'),array('name'=>'باران','course'=>'تار','teacher'=>'ندا','when'=>'شنبه'));
$template=$payload['template']??array();
if(($template['name']??'')!=='dzn_class_reminder_student_fa'||($template['language']['code']??'')!=='fa')throw new RuntimeException('Meta template identity contract failed');
if(array_column($template['components'][0]['parameters']??array(),'text')!==array('باران','تار','ندا','شنبه'))throw new RuntimeException('Meta parameter order must follow the reviewed registry');
if(MetaWhatsAppAdapter::permanentFailure(429)!==null||MetaWhatsAppAdapter::permanentFailure(500)!==null)throw new RuntimeException('Meta transient status must remain retryable');
if(MetaWhatsAppAdapter::permanentFailure(400)!=='send_refused')throw new RuntimeException('Meta refusal must be permanent');
$error=MetaWhatsAppAdapter::providerError(array('error'=>array('code'=>'131026','type'=>'OAuthException','message'=>'The number +15550001111 or student@example.com is invalid')));
if(($error['provider_code']??'')!=='131026'||!str_contains((string)$error['provider_detail'],'[number]')||!str_contains((string)$error['provider_detail'],'[email]')||str_contains((string)$error['provider_detail'],'+15550001111'))throw new RuntimeException('Meta provider detail must be redacted');
$ambiguous=(new SmsTransport(static fn(array $c):array=>array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>true)))->handoff(array());
if(empty($ambiguous['ambiguous']))throw new RuntimeException('SMS wrapper must preserve ambiguous evidence');
$rejection=(new WhatsAppTransport(static fn(array $c):array=>array('acknowledged'=>false,'permanent_failure'=>'send_refused','provider_attempted'=>true,'provider_evidence_digest'=>str_repeat('a',64),'provider_outcome'=>'rejected')))->handoff(array());
if(empty($rejection['provider_attempted'])||($rejection['provider_outcome']??'')!=='rejected')throw new RuntimeException('WhatsApp wrapper must preserve rejection evidence');
if(str_contains((string)file_get_contents($root.'/src/Integrations/MetaWhatsAppAdapter.php'),'api.telnyx.com'))throw new RuntimeException('Meta adapter must never contain a Telnyx endpoint');
echo "Meta WhatsApp provider binding unit passed\n";
