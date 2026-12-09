<?php
$root=dirname(__DIR__);
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppWebhookEvent.php';
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppWebhookEvent;
function dzn_meta_event_payload(array $value,string $field='messages'):string{return json_encode(array('object'=>'whatsapp_business_account','entry'=>array(array('id'=>'waba','changes'=>array(array('field'=>$field,'value'=>$value))))),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
$events=MetaWhatsAppWebhookEvent::normalise(dzn_meta_event_payload(array(
    'messaging_product'=>'whatsapp','metadata'=>array('phone_number_id'=>'123'),
    'messages'=>array(
        array('from'=>'989121234567','id'=>'wamid.text','timestamp'=>'1761828000','type'=>'text','text'=>array('body'=>'سلام')),
        array('from'=>'989121234568','id'=>'wamid.button','timestamp'=>'1761828001','type'=>'button','button'=>array('text'=>'تأیید')),
        array('from'=>'989121234569','id'=>'wamid.interactive','timestamp'=>'1761828002','type'=>'interactive','interactive'=>array('button_reply'=>array('title'=>'بله'))),
        array('from'=>'989121234570','id'=>'wamid.stop','timestamp'=>'1761828003','type'=>'text','text'=>array('body'=>' STOP ')),
        array('from'=>'989121234571','id'=>'wamid.unsupported','timestamp'=>'1761828004','type'=>'image'),
    ),
    'statuses'=>array(
        array('id'=>'wamid.text','status'=>'sent','timestamp'=>'1761828010','recipient_id'=>'989121234567'),
        array('id'=>'wamid.text','status'=>'delivered','timestamp'=>'1761828020','recipient_id'=>'989121234567'),
        array('id'=>'wamid.text','status'=>'read','timestamp'=>'1761828030','recipient_id'=>'989121234567'),
        array('id'=>'wamid.text','status'=>'failed','timestamp'=>'1761828040','recipient_id'=>'989121234567','errors'=>array(array('code'=>'131026','title'=>'Undeliverable','error_data'=>array('details'=>'+989121234567 student@example.com failed')))),
        array('id'=>'wamid.text','status'=>'deleted','timestamp'=>'1761828050','recipient_id'=>'989121234567'),
    ),
)));
if(count($events)!==9)throw new RuntimeException('expected five messages and four supported statuses');
$byId=array();foreach($events as $event)$byId[$event['event_id']]=$event;
$text=$byId['wamid.text'];if($text['event_type']!=='message.received'||$text['recipient_phone']!=='+989121234567'||$text['text']!=='سلام'||$text['occurred_at']!=='2025-10-30 12:40:00')throw new RuntimeException('text message normalisation failed');
if($byId['wamid.button']['text']!=='تأیید'||$byId['wamid.interactive']['text']!=='بله')throw new RuntimeException('button/interactive text normalisation failed');
if(!$byId['wamid.stop']['stop']||$byId['wamid.unsupported']['text']!=='')throw new RuntimeException('STOP and unsupported message handling failed');
$sent=$byId['wamid.text:sent:1761828010'];if($sent['event_type']!=='message.status'||$sent['delivery_state']!=='sent'||$sent['event_id']!=='wamid.text:sent:1761828010')throw new RuntimeException('sent status normalisation failed');
if($byId['wamid.text:delivered:1761828020']['delivery_state']!=='delivered')throw new RuntimeException('delivered status normalisation failed');
if($byId['wamid.text:read:1761828030']['delivery_state']!=='delivered')throw new RuntimeException('read must imply delivered');
$failed=$byId['wamid.text:failed:1761828040'];
if($failed['delivery_state']!=='failed'||$failed['failure_code']!=='131026'||str_contains((string)$failed['failure_detail'],'student@example.com')||!str_contains((string)$failed['failure_detail'],'[email]')||!str_contains((string)$failed['failure_detail'],'[number]'))throw new RuntimeException('failure evidence must be bounded and redacted');
if(MetaWhatsAppWebhookEvent::deliveryState('deleted')!==null)throw new RuntimeException('an unknown status must not become a delivery fact');
foreach(array('STOP','stop all','Unsubscribe','لغو','توقف','انصراف') as $word)if(!MetaWhatsAppWebhookEvent::isStop($word))throw new RuntimeException('STOP vocabulary missed '.$word);
if(MetaWhatsAppWebhookEvent::isStop('سلام'))throw new RuntimeException('ordinary text must not be a STOP');
$empty=MetaWhatsAppWebhookEvent::normalise(dzn_meta_event_payload(array('messaging_product'=>'whatsapp'),'group_lifecycle_update'));
if($empty!==array())throw new RuntimeException('group lifecycle payloads must not be parsed here');
foreach(array('not-json','{"object":"page"}') as $bad){$threw=false;try{MetaWhatsAppWebhookEvent::normalise($bad);}catch(InvalidArgumentException){$threw=true;}if(!$threw)throw new RuntimeException('malformed or foreign payload must be refused');}
echo "Meta WhatsApp webhook event unit passed\n";
