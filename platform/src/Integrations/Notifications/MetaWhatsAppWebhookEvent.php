<?php
namespace Delnavazan\Platform\Integrations\Notifications;

/**
 * Normalise a Meta WhatsApp Cloud API webhook payload into channel-neutral events.
 *
 * Only message receipts and inbound messages are interpreted. Group lifecycle payloads belong to the
 * separate `/provider-events/meta-groups` route and are never mixed here. The raw payload is not
 * retained; the service stores keyed digests and redacted error codes only.
 */
final class MetaWhatsAppWebhookEvent {
    public const MESSAGE_EVENT='message.received';
    public const STATUS_EVENT='message.status';
    private const STOP_WORDS=array('STOP','STOPALL','STOP ALL','UNSUBSCRIBE','CANCEL','END','QUIT','OPT OUT','OPTOUT','لغو','توقف','انصراف');

    /** @return array<int,array<string,mixed>> */
    public static function normalise(string $rawBody):array{
        $payload=json_decode($rawBody,true);
        if(!is_array($payload))throw new \InvalidArgumentException('webhook_payload_invalid');
        if((string)($payload['object']??'')!=='whatsapp_business_account')throw new \InvalidArgumentException('webhook_event_unsupported');
        $events=array();
        foreach((array)($payload['entry']??array()) as $entry){
            if(!is_array($entry))continue;
            foreach((array)($entry['changes']??array()) as $change){
                if(!is_array($change)||(string)($change['field']??'')!=='messages')continue;
                $value=is_array($change['value']??null)?$change['value']:array();
                foreach((array)($value['messages']??array()) as $message){
                    if(!is_array($message))continue;
                    $event=self::message($message);
                    if($event!==null)$events[]=$event;
                }
                foreach((array)($value['statuses']??array()) as $status){
                    if(!is_array($status))continue;
                    $event=self::status($status);
                    if($event!==null)$events[]=$event;
                }
            }
        }
        return $events;
    }

    private static function message(array $message):?array{
        $id=trim((string)($message['id']??''));
        $from=trim((string)($message['from']??''));
        if($id===''||$from==='')return null;
        $text=self::text($message);
        return array(
            'event_id'=>$id,'event_type'=>self::MESSAGE_EVENT,'channel'=>'whatsapp',
            'message_reference'=>$id,'recipient_phone'=>self::phone($from),'text'=>$text,
            'delivery_state'=>null,'failure_code'=>null,'failure_detail'=>null,
            'occurred_at'=>self::instant($message['timestamp']??null),'stop'=>self::isStop($text),
        );
    }

    private static function status(array $status):?array{
        $id=trim((string)($status['id']??''));
        $state=strtolower(trim((string)($status['status']??'')));
        $timestamp=(string)($status['timestamp']??'');
        if($id===''||$state==='')return null;
        $delivery=self::deliveryState($state);
        if($delivery===null)return null;
        $error=is_array($status['errors'][0]??null)?$status['errors'][0]:array();
        return array(
            'event_id'=>$id.':'.$state.':'.$timestamp,'event_type'=>self::STATUS_EVENT,'channel'=>'whatsapp',
            'message_reference'=>$id,'recipient_phone'=>self::phone((string)($status['recipient_id']??'')),
            'text'=>'','delivery_state'=>$delivery,
            'failure_code'=>isset($error['code'])?substr((string)$error['code'],0,64):null,
            'failure_detail'=>self::safeText((string)($error['error_data']['details']??$error['title']??$error['message']??''),240),
            'occurred_at'=>self::instant($timestamp),'stop'=>false,
        );
    }

    public static function deliveryState(string $status):?string{
        return match(strtolower(trim($status))){
            'sent'=>'sent','delivered'=>'delivered','read'=>'delivered',
            'failed'=>'failed','undelivered'=>'undelivered','expired'=>'expired',
            default=>null,
        };
    }
    public static function isStop(string $text):bool{
        $text=strtoupper(trim(preg_replace('/[\s\p{P}]+/u',' ',$text)??$text));
        return in_array($text,self::STOP_WORDS,true);
    }
    private static function text(array $message):string{
        $type=(string)($message['type']??'');
        if($type==='text')return (string)($message['text']['body']??'');
        if($type==='button')return (string)($message['button']['text']??'');
        if($type==='interactive')return (string)($message['interactive']['button_reply']['title']??$message['interactive']['list_reply']['title']??'');
        return '';
    }
    private static function phone(string $phone):string{
        $phone=trim($phone);
        if($phone==='')return '';
        return str_starts_with($phone,'+')?$phone:'+'.$phone;
    }
    private static function instant($timestamp):string{
        if(is_numeric($timestamp))$seconds=(int)$timestamp;
        else $seconds=strtotime((string)$timestamp) ?: time();
        return gmdate('Y-m-d H:i:s',$seconds);
    }
    private static function safeText(string $text,int $limit):?string{
        $text=trim(strip_tags($text));
        if($text==='')return null;
        $text=preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i','[email]',$text)??$text;
        $text=preg_replace('/\+?[0-9][0-9\s().-]{6,}[0-9]/','[number]',$text)??$text;
        return mb_substr($text,0,$limit);
    }
}
