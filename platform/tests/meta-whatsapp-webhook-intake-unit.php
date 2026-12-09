<?php
$root=dirname(__DIR__);
$GLOBALS['wpdb']=(object)array('prefix'=>'wp_');
function wp_salt(string $scheme='auth'):string{return 'meta-webhook-unit-salt-'.$scheme;}
function wp_json_encode($value):string{return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
function get_option(string $key,$default=false){return $default;}
function is_user_logged_in():bool{return false;}
function current_user_can(string $capability):bool{return false;}
function get_user_by(string $field,$value){return null;}
function user_can($user,string $capability):bool{return false;}
function wp_set_current_user(int $id):void{}
require_once $root.'/src/Core/Support/Identifier.php';
require_once $root.'/src/Core/Application/NotificationRule.php';
require_once $root.'/src/Core/Application/NotificationSupport.php';
require_once $root.'/src/Core/Application/NotificationDeliveryEvidenceService.php';
require_once $root.'/src/Core/Application/NotificationDeliveryStateService.php';
require_once $root.'/src/Core/Application/NotificationSuppressionService.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationRepository.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationAttemptRepository.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationDeliveryRepository.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationSuppressionRepository.php';
require_once $root.'/src/Core/Application/NotificationSystemActor.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationProviderRepository.php';
require_once $root.'/src/Integrations/Notifications/StudentNotificationContactLookup.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppWebhookSignature.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppWebhookEvent.php';
require_once $root.'/src/Integrations/Notifications/InboundWhatsAppReplyHandler.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppWebhookService.php';
require_once $root.'/src/Integrations/Notifications/WhatsAppAbsenceReplyService.php';
use Delnavazan\Platform\Core\Application\NotificationDeliveryEvidenceService;
use Delnavazan\Platform\Core\Application\NotificationSuppressionService;
use Delnavazan\Platform\Core\Application\NotificationSupport;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationProviderRepository;
use Delnavazan\Platform\Integrations\Notifications\InboundWhatsAppReplyHandler;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppWebhookService;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppWebhookSignature;
use Delnavazan\Platform\Integrations\Notifications\StudentNotificationContactLookup;
use Delnavazan\Platform\Integrations\Notifications\WhatsAppAbsenceReplyService;

class DznFakeMetaProvider extends NotificationProviderRepository {
    public array $events=array();public array $messages=array();public int $replays=0;
    public function event(string $digest):?object{return $this->events[$digest]??null;}
    public function insertEvent(array $data):int{$id=count($this->events)+1;$data['id']=$id;$this->events[$data['event_reference_digest']]=(object)$data;return $id;}
    public function updateEvent(int $id,array $fields):void{foreach($this->events as $key=>$row)if((int)$row->id===$id){foreach($fields as $k=>$v)$row->$k=$v;$this->events[$key]=$row;}}
    public function incrementReplay(int $id):void{$this->replays++;foreach($this->events as $key=>$row)if((int)$row->id===$id){$row->replay_count++;$this->events[$key]=$row;}}
    public function messageForReference(string $digest):?object{return $this->messages[$digest]??null;}
    public function updateMessageState(string $digest,string $state,string $now):void{if(isset($this->messages[$digest]))$this->messages[$digest]->state=$state;}
}
class DznFakeMetaEvidence extends NotificationDeliveryEvidenceService {
    public array $calls=array();public string $outcome='applied';
    public function submit(array $facts):array{$this->calls[]=$facts;return array('applied'=>$this->outcome==='applied','outcome'=>$this->outcome,'delivery_id'=>1);}
}
class DznFakeMetaSuppressions extends NotificationSuppressionService {
    public array $calls=array();
    public function suppressFromVerifiedProvider(array $input,string $key):array{$this->calls[]=array($input,$key);return array('suppression_id'=>1,'state'=>'active','created'=>true);}
}
class DznFakeMetaContacts extends StudentNotificationContactLookup {
    public array $studentIds=array();public array $teacherIds=array();
    public function studentIdsForPhone(string $phone):array{return $this->studentIds[$phone]??array();}
    public function teacherIdsForPhone(string $phone):array{return $this->teacherIds[$phone]??array();}
    public function recipientDigest(int $studentId):string{return hash_hmac('sha256','recipient:student:'.$studentId,NotificationSupport::salt());}
    public function teacherRecipientDigest(int $teacherId):string{return hash_hmac('sha256','recipient:teacher:'.$teacherId,NotificationSupport::salt());}
}
class DznFakeMetaAbsence implements InboundWhatsAppReplyHandler {
    public array $calls=array();public string $outcome='whatsapp_absence_recorded';public ?string $detail=null;
    public function handle(string $phone,string $text,string $occurredAt,string $eventDigest):array{$this->calls[]=array($phone,$text,$occurredAt,$eventDigest);return array('outcome'=>$this->outcome,'detail'=>$this->detail);}
}
function dzn_meta_body(array $value):string{return json_encode(array('object'=>'whatsapp_business_account','entry'=>array(array('id'=>'waba','changes'=>array(array('field'=>'messages','value'=>$value))))),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
function dzn_meta_headers(string $body,string $secret):array{return array('x-hub-signature-256'=>'sha256='.hash_hmac('sha256',$body,$secret));}
function dzn_meta_status(string $reference,string $state,string $at,array $errors=array()):array{return array('messaging_product'=>'whatsapp','metadata'=>array('phone_number_id'=>'123'),'statuses'=>array(array('id'=>$reference,'status'=>$state,'timestamp'=>$at,'recipient_id'=>'15550001111','errors'=>$errors)));}

$secret='meta-app-secret';$signature=new MetaWhatsAppWebhookSignature($secret);
$provider=new DznFakeMetaProvider();$evidence=new DznFakeMetaEvidence();$suppressions=new DznFakeMetaSuppressions();$contacts=new DznFakeMetaContacts();
$contacts->studentIds['+15550001111']=array(42);$contacts->teacherIds['+15550002222']=array(73);$contacts->studentIds['+15550003333']=array(5,6);
$service=new MetaWhatsAppWebhookService($signature,$provider,$evidence,$suppressions,$contacts);
$reference='wamid.one';$digest=hash_hmac('sha256','meta:message:'.$reference,NotificationSupport::salt());
$provider->messages[$digest]=(object)array('notification_id'=>7,'attempt_id'=>9,'state'=>'sent');
$body=dzn_meta_body(dzn_meta_status($reference,'delivered','1761828000'));$headers=dzn_meta_headers($body,$secret);
$r=$service->receive($body,$headers,time());
if($r['http']!==200||$r['outcome']!=='delivery_applied'||count($evidence->calls)!==1)throw new RuntimeException('first Meta delivery receipt was not applied');
$r=$service->receive($body,$headers,time());
if($r['http']!==200||!$r['replayed']||count($evidence->calls)!==1||$provider->replays!==1)throw new RuntimeException('duplicate Meta receipt was not idempotent');
$evidence->outcome='delivery_regression_attempt';
$body=dzn_meta_body(dzn_meta_status($reference,'failed','1761828060',array(array('code'=>'131026','title'=>'Undeliverable'))));$headers=dzn_meta_headers($body,$secret);
$r=$service->receive($body,$headers,time());
if($r['outcome']!=='delivery_regression')throw new RuntimeException('out-of-order Meta fact was not retained as a regression');
if(($provider->messages[$digest]->state??'')!=='delivered')throw new RuntimeException('an out-of-order fact must not regress the message state');

$inbound=dzn_meta_body(array('messaging_product'=>'whatsapp','messages'=>array(array('from'=>'15550001111','id'=>'wamid.stop','timestamp'=>'1761828120','type'=>'text','text'=>array('body'=>'STOP')))));
$headers=dzn_meta_headers($inbound,$secret);
$r=$service->receive($inbound,$headers,time());
if($r['outcome']!=='suppressed'||count($suppressions->calls)!==1)throw new RuntimeException('inbound Meta STOP was not suppressed');
if(($suppressions->calls[0][0]['purpose']??'')!=='*'||($suppressions->calls[0][0]['evidence_channel']??'')!=='provider_evidence')throw new RuntimeException('STOP suppression must be purpose-wide provider evidence');
$r=$service->receive($inbound,$headers,time());
if(!$r['replayed']||count($suppressions->calls)!==1)throw new RuntimeException('replayed STOP must not create a second suppression');
$inbound=dzn_meta_body(array('messaging_product'=>'whatsapp','messages'=>array(array('from'=>'15559999999','id'=>'wamid.unknownstop','timestamp'=>'1761828130','type'=>'text','text'=>array('body'=>'لغو')))));
$r=$service->receive($inbound,dzn_meta_headers($inbound,$secret),time());
if($r['outcome']!=='suppression_unresolved')throw new RuntimeException('unknown STOP sender must be recorded without suppression');
$inbound=dzn_meta_body(array('messaging_product'=>'whatsapp','messages'=>array(array('from'=>'15550002222','id'=>'wamid.teacherstop','timestamp'=>'1761828140','type'=>'text','text'=>array('body'=>'توقف')))));
$r=$service->receive($inbound,dzn_meta_headers($inbound,$secret),time());
if($r['outcome']!=='suppressed'||($suppressions->calls[1][0]['subject_kind']??'')!=='teacher')throw new RuntimeException('teacher STOP was not suppressed');
$inbound=dzn_meta_body(array('messaging_product'=>'whatsapp','messages'=>array(array('from'=>'15550003333','id'=>'wamid.sharedstop','timestamp'=>'1761828150','type'=>'text','text'=>array('body'=>'انصراف')))));
$r=$service->receive($inbound,dzn_meta_headers($inbound,$secret),time());
if($r['outcome']!=='suppressed'||count($suppressions->calls)!==4)throw new RuntimeException('shared-number STOP must suppress every matching student');

$replies=new DznFakeMetaAbsence();
$replyService=new MetaWhatsAppWebhookService($signature,$provider,$evidence,$suppressions,$contacts,null,$replies);
$inbound=dzn_meta_body(array('messaging_product'=>'whatsapp','messages'=>array(array('from'=>'15550001111','id'=>'wamid.absence','timestamp'=>'1761828180','type'=>'text','text'=>array('body'=>'نمی‌آیم')))));
$headers=dzn_meta_headers($inbound,$secret);
$r=$replyService->receive($inbound,$headers,time());
if($r['outcome']!=='whatsapp_absence_recorded'||count($replies->calls)!==1)throw new RuntimeException('an inbound Meta absence reply was not routed to the handler');
if($replies->calls[0][0]!=='+15550001111'||$replies->calls[0][1]!=='نمی‌آیم'||strlen($replies->calls[0][3])!==64)throw new RuntimeException('the reply handler must receive sender, text and stable digest');
$r=$replyService->receive($inbound,$headers,time());
if(!$r['replayed']||count($replies->calls)!==1)throw new RuntimeException('a replayed inbound reply must not be handled twice');
$replies->outcome='ignored_inbound';
$inbound=dzn_meta_body(array('messaging_product'=>'whatsapp','messages'=>array(array('from'=>'15550001111','id'=>'wamid.chat','timestamp'=>'1761828190','type'=>'text','text'=>array('body'=>'سلام، ممنون')))));
$r=$replyService->receive($inbound,dzn_meta_headers($inbound,$secret),time());
if($r['outcome']!=='ignored_inbound'||count($replies->calls)!==2)throw new RuntimeException('ordinary chat must stay ignored');

$body='not-json';$headers=dzn_meta_headers($body,$secret);
$r=$service->receive($body,$headers,time());
if($r['http']!==400||$r['outcome']!=='webhook_payload_invalid')throw new RuntimeException('malformed verified JSON must be refused');
$r=$service->receive($body,array('x-hub-signature-256'=>'sha256=bad'),time());
if($r['http']!==403||$r['outcome']!=='webhook_signature_invalid')throw new RuntimeException('invalid signature must be refused before parsing');
$unsigned=$service->receive($body,array(),time());
if($unsigned['http']!==403||$unsigned['outcome']!=='webhook_signature_missing')throw new RuntimeException('a missing signature must be refused');
$unconfigured=(new MetaWhatsAppWebhookService(new MetaWhatsAppWebhookSignature(''),$provider,$evidence,$suppressions,$contacts))->receive($body,dzn_meta_headers($body,''),time());
if($unconfigured['http']!==503||$unconfigured['outcome']!=='webhook_signature_unconfigured')throw new RuntimeException('an unconfigured secret must fail closed');

$testReference='wamid.test';$testDigest=hash_hmac('sha256','meta:message:'.$testReference,NotificationSupport::salt());$provider->messages[$testDigest]=(object)array('notification_id'=>0,'attempt_id'=>0,'correlation_kind'=>'test','state'=>'sent');
$body=dzn_meta_body(dzn_meta_status($testReference,'read','1761828240'));$before=count($evidence->calls);
$r=$service->receive($body,dzn_meta_headers($body,$secret),time());
if($r['outcome']!=='test_delivery'||count($evidence->calls)!==$before)throw new RuntimeException('explicit test delivery must be tracked without canonical evidence');

$bookingReference='wamid.booking';$bookingDigest=hash_hmac('sha256','meta:message:'.$bookingReference,NotificationSupport::salt());
$provider->messages[$bookingDigest]=(object)array('notification_id'=>412,'attempt_id'=>0,'correlation_kind'=>'tracked','state'=>'sent');
$body=dzn_meta_body(dzn_meta_status($bookingReference,'failed','1761828300',array(array('code'=>'131026','title'=>'Undeliverable','error_data'=>array('details'=>'Recipient +15550001111 student@example.com cannot receive')))));
$before=count($evidence->calls);
$r=$service->receive($body,dzn_meta_headers($body,$secret),time());
if($r['outcome']!=='delivery_tracked_failed'||count($evidence->calls)!==$before)throw new RuntimeException('a tracked failure must not be submitted as canonical evidence');
if(($provider->messages[$bookingDigest]->state??'')!=='failed')throw new RuntimeException('a tracked failure must update the message state');
$stored=null;foreach($provider->events as $event)if((string)($event->outcome_code??'')==='delivery_tracked_failed')$stored=$event;
if(!$stored||(string)$stored->failure_code!=='131026'||!str_contains((string)$stored->failure_detail,'[email]')||!str_contains((string)$stored->failure_detail,'[number]')||str_contains((string)$stored->failure_detail,'student@example.com'))throw new RuntimeException('bounded, redacted Meta failure evidence must be retained');
$r=$service->receive($body,dzn_meta_headers($body,$secret),time());
if(!$r['replayed']||$r['outcome']!=='delivery_tracked_failed'||count($evidence->calls)!==$before)throw new RuntimeException('a replayed tracked receipt must stay idempotent');

$manualReference='wamid.manual';$manualDigest=hash_hmac('sha256','meta:message:'.$manualReference,NotificationSupport::salt());
$provider->messages[$manualDigest]=(object)array('notification_id'=>0,'attempt_id'=>0,'correlation_kind'=>'tracked','state'=>'sent');
$body=dzn_meta_body(dzn_meta_status($manualReference,'delivered','1761828360'));
$r=$service->receive($body,dzn_meta_headers($body,$secret),time());
if($r['outcome']!=='delivery_tracked')throw new RuntimeException('an explicitly tracked manual send is not a test delivery');
echo "Meta WhatsApp webhook intake unit passed\n";
