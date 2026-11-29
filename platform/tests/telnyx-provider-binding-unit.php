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
require_once $root.'/src/Integrations/Notifications/TelnyxConfiguration.php';
require_once $root.'/src/Integrations/Notifications/TelnyxTemplateRegistry.php';
require_once $root.'/src/Integrations/Notifications/TelnyxTemplateAuthority.php';
require_once $root.'/src/Integrations/Notifications/NotificationProviderBindings.php';
require_once $root.'/src/Integrations/TelnyxSmsAdapter.php';
require_once $root.'/src/Integrations/TelnyxWhatsAppAdapter.php';
use Delnavazan\Platform\Integrations\Notifications\NotificationProviderBindings;
use Delnavazan\Platform\Integrations\Notifications\SmsTransport;
use Delnavazan\Platform\Integrations\Notifications\TelnyxConfiguration;
use Delnavazan\Platform\Integrations\Notifications\TelnyxTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\WhatsAppTransport;
use Delnavazan\Platform\Integrations\TelnyxSmsAdapter;
use Delnavazan\Platform\Integrations\TelnyxWhatsAppAdapter;
class DznSettingsFixture {
    public function __construct(private array $values){}
    public function value(string $provider,string $field):string{return (string)($this->values[$provider][$field]??'');}
}
$settings=new DznSettingsFixture(array(
    'sms'=>array('api_key'=>'test-key','messaging_profile_id'=>'profile-1','sender_id'=>'+15550000001','webhook_public_key'=>'public-key'),
    'whatsapp'=>array('sender_id'=>'+15550000001','waba_id'=>'1421107699354690','messaging_profile_id'=>'whatsapp-profile-1','webhook_public_key'=>'public-key'),
));
$configuration=new TelnyxConfiguration($settings);
if(!$configuration->smsReady()||!$configuration->whatsappReady()||!$configuration->webhookReady())throw new RuntimeException('complete Telnyx configuration must be ready');
$bindings=NotificationProviderBindings::bindings($settings);
if(count($bindings)!==2||$bindings[0]['channel']!=='sms'||$bindings[1]['channel']!=='whatsapp')throw new RuntimeException('Telnyx bindings must expose SMS and WhatsApp');
if(!$bindings[0]['port'] instanceof SmsTransport||!$bindings[1]['port'] instanceof WhatsAppTransport)throw new RuntimeException('Telnyx bindings must use the channel-neutral transports');
$missing=new DznSettingsFixture(array('sms'=>array('api_key'=>'test-key','messaging_profile_id'=>'profile-1','sender_id'=>'+15550000001'),'whatsapp'=>array('sender_id'=>'+15550000001','waba_id'=>'1421107699354690','messaging_profile_id'=>'whatsapp-profile-1')));
if(count(NotificationProviderBindings::bindings($missing))!==0)throw new RuntimeException('a transport without verified webhook configuration must stay unconfigured');
$GLOBALS['dzn_email_enabled']=true;
$emailBindings=NotificationProviderBindings::bindings($missing);
if(count($emailBindings)!==1||$emailBindings[0]['channel']!=='email'||!$emailBindings[0]['configured'])throw new RuntimeException('the configured WordPress mail transport must be exposed as the email channel without Telnyx credentials');
$GLOBALS['dzn_email_enabled']=false;
$sms=TelnyxSmsAdapter::messagePayload('+15550001111','سلام','+15550000001','');
if(($sms['from']??'')!=='+15550000001'||isset($sms['messaging_profile_id'])||($sms['text']??'')!=='سلام')throw new RuntimeException('SMS sender payload contract failed');
$sms=TelnyxSmsAdapter::messagePayload('+15550001111','سلام','','profile-1');
if(($sms['messaging_profile_id']??'')!=='profile-1'||isset($sms['from']))throw new RuntimeException('SMS profile payload contract failed');
$wa=TelnyxWhatsAppAdapter::templatePayload('+15550000001','+15550001111','delnavazan_class_access_v2_fa','fa',array('name','course','teacher','when'),array('name'=>'باران','course'=>'تار','teacher'=>'ندا','when'=>'شنبه'),'profile-1');
$template=$wa['whatsapp_message']['template']??array();
if(($template['name']??'')!=='delnavazan_class_access_v2_fa'||($template['language']['code']??'')!=='fa')throw new RuntimeException('WhatsApp template identity contract failed');
if(($wa['messaging_profile_id']??'')!=='profile-1')throw new RuntimeException('WhatsApp payload must include the messaging profile when the sender is not SMS-enabled');
$params=$template['components'][0]['parameters']??array();
if(array_column($params,'text')!==array('باران','تار','ندا','شنبه'))throw new RuntimeException('WhatsApp body parameter order contract failed');
if(TelnyxSmsAdapter::permanentFailure(429)!==null||TelnyxSmsAdapter::permanentFailure(500)!==null)throw new RuntimeException('SMS transient status must remain retryable');
if(TelnyxSmsAdapter::permanentFailure(400)!=='contact_unusable')throw new RuntimeException('SMS invalid destination must be permanent');
if(TelnyxWhatsAppAdapter::permanentFailure(400)!=='send_refused')throw new RuntimeException('WhatsApp template refusal must be permanent');
if(str_contains((string)file_get_contents($root.'/src/Integrations/TelnyxWhatsAppAdapter.php'),'recipientRejection'))throw new RuntimeException('WhatsApp adapter must not contain SMS fallback authorization');
$ambiguous=(new SmsTransport(static fn(array $c):array=>array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>true)))->handoff(array());
if(empty($ambiguous['ambiguous']))throw new RuntimeException('SMS wrapper must preserve ambiguous transport evidence');
$rejection=(new WhatsAppTransport(static fn(array $c):array=>array('acknowledged'=>false,'permanent_failure'=>'send_refused','provider_attempted'=>true,'provider_evidence_digest'=>str_repeat('a',64),'provider_evidence_at'=>'2026-10-31 00:00:00','provider_outcome'=>'rejected')))->handoff(array());
if(empty($rejection['provider_attempted'])||($rejection['provider_evidence_digest']??'')!==str_repeat('a',64)||($rejection['provider_outcome']??'')!=='rejected')throw new RuntimeException('WhatsApp wrapper must preserve keyed rejection evidence');
$registry=TelnyxTemplateRegistry::definitions();
if(count($registry)!==31)throw new RuntimeException('approved template registry must contain thirty-one templates');
if(!isset($registry['delnavazan_admin_new_intro_v3_fa'])||$registry['delnavazan_admin_new_intro_v3_fa']['event_key']!=='booking.submitted.admin')throw new RuntimeException('the new intro admin WhatsApp template must be registered');
if(!isset($registry['delnavazan_enrolment_ready_v3_fa'])||$registry['delnavazan_enrolment_ready_v3_fa']['event_key']!=='post_intro.invitation.student')throw new RuntimeException('the enrolment-ready student WhatsApp template must be registered');
foreach($registry as $name=>$definition){
    if(TelnyxTemplateRegistry::eventKeyForName($name)!==$definition['event_key'])throw new RuntimeException('registry event lookup failed: '.$name);
    if($definition['variable_order']===array()||count($definition['variable_order'])!==count(array_unique($definition['variable_order'])))throw new RuntimeException('registry variable order invalid: '.$name);
}
if(TelnyxTemplateRegistry::nameForEvent('lesson.cancelled.student')!=='delnavazan_class_cancelled_v2_fa')throw new RuntimeException('registry reverse lookup failed');
$error=TelnyxWhatsAppAdapter::providerError(array('errors'=>array(array('code'=>'40310','title'=>'Invalid to','detail'=>'The number +15550001111 or student@example.com is invalid'))));
if(($error['provider_code']??'')!=='40310'||!str_contains((string)$error['provider_title'],'Invalid')||!str_contains((string)$error['provider_detail'],'[number]')||!str_contains((string)$error['provider_detail'],'[email]')||str_contains((string)$error['provider_detail'],'+15550001111')||str_contains((string)$error['provider_detail'],'student@example.com'))throw new RuntimeException('provider error detail must be parsed and redacted');
if(!\Delnavazan\Platform\Core\Application\NotificationRule::providerStopApplies('MANUAL_RENEWAL_PAYMENT_REQUIRED','mobile'))throw new RuntimeException('provider STOP must suppress a mobile payment intent');
if(\Delnavazan\Platform\Core\Application\NotificationRule::providerStopApplies('MANUAL_RENEWAL_PAYMENT_REQUIRED','email'))throw new RuntimeException('provider STOP must not suppress the email route');
if(\Delnavazan\Platform\Core\Application\NotificationRule::providerStopApplies('STUDENT_ACCOUNT_CLAIM_ISSUED','mobile'))throw new RuntimeException('provider STOP must not suppress a security account intent');
echo "Telnyx provider binding unit passed\n";
