<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Application\NotificationDeliveryEvidenceService;
use Delnavazan\Platform\Core\Application\NotificationDeliveryStateService;
use Delnavazan\Platform\Core\Application\NotificationSuppressionService;
use Delnavazan\Platform\Core\Application\NotificationSupport;
use Delnavazan\Platform\Core\Application\NotificationSystemActor;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationProviderRepository;

/**
 * Idempotent Meta WhatsApp Cloud API webhook intake.
 *
 * Trust is established by the HMAC signature over the exact raw body before JSON is parsed. Every
 * status/message in a batch is reduced to a keyed digest and recorded once, so a provider retry is
 * acknowledged without repeating a side effect. Delivery facts use the existing monotonic evidence
 * service. Inbound STOP is a purpose-wide suppression; other inbound text is offered to the absence
 * reply handler, which alone decides whether it is a Student report. A provider failure never
 * triggers another channel.
 */
final class MetaWhatsAppWebhookService {
    public function __construct(
        private ?MetaWhatsAppWebhookSignature $signature=null,
        private ?NotificationProviderRepository $provider=null,
        private ?NotificationDeliveryEvidenceService $evidence=null,
        private ?NotificationSuppressionService $suppressions=null,
        private ?StudentNotificationContactLookup $contacts=null,
        private ?NotificationDeliveryStateService $states=null,
        private ?InboundWhatsAppReplyHandler $absence=null
    ){
        $this->provider??=new NotificationProviderRepository();
        $this->evidence??=new NotificationDeliveryEvidenceService();
        $this->suppressions??=new NotificationSuppressionService();
        $this->contacts??=new StudentNotificationContactLookup();
        $this->states??=new NotificationDeliveryStateService();
    }
    public static function fromSettings($settings):self{
        return new self(MetaWhatsAppWebhookSignature::fromSettings($settings));
    }

    /** @param array<string,string> $headers lower-case request headers */
    public function receive(string $rawBody,array $headers,int $now):array{
        if($this->signature===null)return array('http'=>503,'outcome'=>'webhook_not_configured','replayed'=>false);
        $verification=$this->signature->verify($rawBody,$headers);
        if(!($verification['valid']??false)){
            $code=(string)$verification['code'];
            return array('http'=>$code==='webhook_signature_unconfigured'?503:403,'outcome'=>$code,'replayed'=>false);
        }
        try{$events=MetaWhatsAppWebhookEvent::normalise($rawBody);}
        catch(\InvalidArgumentException $error){
            $code=$error->getMessage();
            return array('http'=>$code==='webhook_event_unsupported'?200:400,'outcome'=>$code==='webhook_event_unsupported'?'ignored_event':$code,'replayed'=>false);
        }
        if($events===array())return array('http'=>200,'outcome'=>'ignored_event','replayed'=>false);
        $outcomes=array();$replayed=false;$processed=0;$unmapped=0;
        foreach($events as $event){
            $result=$this->receiveOne($event);
            $outcomes[]=$result['outcome'];
            $replayed=$replayed||$result['replayed'];
            if($result['outcome']==='unmapped_message')$unmapped++;
            else $processed++;
        }
        $http=$unmapped>0&&$processed===0?503:200;
        return array('http'=>$http,'outcome'=>implode(',',array_unique($outcomes)),'replayed'=>$replayed);
    }

    /** @return array{outcome:string,replayed:bool} */
    private function receiveOne(array $event):array{
        $eventDigest=$this->digest('event:'.$event['event_id']);
        $existing=$this->provider->event($eventDigest);
        if($existing){
            $this->provider->incrementReplay((int)$existing->id);
            if($this->terminal((string)$existing->outcome_code)){
                if((int)($existing->notification_id??0)>0&&str_starts_with((string)$existing->outcome_code,'delivery_')&&!str_starts_with((string)$existing->outcome_code,'delivery_tracked'))$this->applyAggregate((int)$existing->notification_id);
                return array('outcome'=>(string)$existing->outcome_code,'replayed'=>true);
            }
            $eventId=(int)$existing->id;
        }else{
            try{
                $eventId=$this->provider->insertEvent(array(
                    'uid'=>NotificationSupport::uid(),'provider'=>'meta','event_reference_digest'=>$eventDigest,
                    'event_type'=>$event['event_type'],'message_reference_digest'=>$event['message_reference']!==''?$this->digest('message:'.$event['message_reference']):null,
                    'notification_id'=>null,'attempt_id'=>null,'delivery_state'=>$event['delivery_state'],
                    'failure_code'=>$event['failure_code']??null,'failure_detail'=>$event['failure_detail']??null,
                    'outcome_code'=>'received','occurred_at'=>$event['occurred_at'],'received_at'=>NotificationSupport::now(),
                    'processed_at'=>null,'replay_count'=>0,
                ));
            }catch(\Throwable $error){
                $winner=$this->provider->event($eventDigest);
                if(!$winner)throw $error;
                $eventId=(int)$winner->id;$this->provider->incrementReplay($eventId);
                return array('outcome'=>(string)$winner->outcome_code,'replayed'=>true);
            }
        }
        try{$result=$this->process($event,$eventDigest);}
        catch(\Throwable $error){
            $this->provider->updateEvent($eventId,array('outcome_code'=>'processing_failed','processed_at'=>NotificationSupport::now()));
            throw $error;
        }
        $this->provider->updateEvent($eventId,array(
            'notification_id'=>$result['notification_id'],'attempt_id'=>$result['attempt_id'],
            'delivery_state'=>$result['delivery_state'],'outcome_code'=>$result['outcome'],'processed_at'=>NotificationSupport::now(),
            'failure_code'=>$result['failure_code']??$event['failure_code'],'failure_detail'=>$result['failure_detail']??$event['failure_detail'],
        ));
        return array('outcome'=>$result['outcome'],'replayed'=>false);
    }

    /** @return array{outcome:string,notification_id:?int,attempt_id:?int,delivery_state:?string,failure_code:?string,failure_detail:?string} */
    private function process(array $event,string $eventDigest):array{
        if($event['event_type']===MetaWhatsAppWebhookEvent::MESSAGE_EVENT){
            if(!($event['stop']??false))return $this->inboundReply($event,$eventDigest);
            $phone=$event['recipient_phone'];$subjects=array();
            if($phone!=='')foreach($this->contacts->studentIdsForPhone($phone) as $id)$subjects[]=array('student',$this->contacts->recipientDigest($id));
            if($phone!=='')foreach($this->contacts->teacherIdsForPhone($phone) as $id)$subjects[]=array('teacher',$this->contacts->teacherRecipientDigest($id));
            if($subjects===array())return $this->result('suppression_unresolved');
            foreach($subjects as [$subjectKind,$subjectDigest]){
                $this->suppressions->suppressFromVerifiedProvider(array(
                    'subject_kind'=>$subjectKind,'subject_digest'=>$subjectDigest,
                    'purpose'=>'*','reason_code'=>'provider_stop','effective_from'=>NotificationSupport::now(),
                    'evidence_channel'=>'provider_evidence','evidence_reference'=>'meta:'.$eventDigest,'evidence_at'=>$event['occurred_at'],
                ),'meta-stop:'.$subjectKind.':'.$subjectDigest);
            }
            return $this->result('suppressed');
        }
        if($event['message_reference']==='')return $this->result('message_reference_missing');
        $referenceDigest=$this->digest('message:'.$event['message_reference']);
        $message=$this->provider->messageForReference($referenceDigest);
        if(!$message)return $this->result('unmapped_message',null,null,$event['delivery_state']);
        $state=$event['delivery_state'];
        $notificationId=(int)($message->notification_id??0);
        $attemptId=(int)($message->attempt_id??0);
        $kind=strtolower(trim((string)($message->correlation_kind??'')));
        if(!in_array($kind,array('canonical','tracked','test'),true))$kind=$attemptId<1?($notificationId<1?'test':'tracked'):'canonical';
        if($kind==='test'){
            if($state!==null)$this->provider->updateMessageState($referenceDigest,$state,NotificationSupport::now());
            return $this->result('test_delivery',null,null,$state);
        }
        if($kind==='tracked'){
            if($state===null)return $this->result('ignored_status',$notificationId,$attemptId);
            $this->provider->updateMessageState($referenceDigest,$state,NotificationSupport::now());
            $failed=in_array($state,array('failed','undelivered'),true);
            return $this->result($failed?'delivery_tracked_failed':'delivery_tracked',$notificationId,$attemptId,$state,$event['failure_code']??null,$event['failure_detail']??null);
        }
        if($state===null)return $this->result('ignored_status',$notificationId,$attemptId);
        $result=$this->evidence->submit(array(
            'notification_id'=>$notificationId,'attempt_id'=>$attemptId,
            'delivery_state'=>$state,'provider_fact_digest'=>$this->digest('fact:'.$event['message_reference'].'|'.$state.'|'.$event['occurred_at']),
            'provider_event_reference_digest'=>$eventDigest,'occurred_at'=>$event['occurred_at'],
        ));
        if(!empty($result['applied']))$this->provider->updateMessageState($referenceDigest,$state,NotificationSupport::now());
        $outcome=match($result['outcome']){
            'applied'=>'delivery_applied','replay'=>'delivery_replay',
            'delivery_regression_attempt'=>'delivery_regression','delivery_event_stale'=>'delivery_stale',
            default=>'delivery_'.(string)$result['outcome'],
        };
        $this->applyAggregate($notificationId);
        return $this->result($outcome,$notificationId,$attemptId,$state);
    }
    private function inboundReply(array $event,string $eventDigest):array{
        $handler=$this->absence;
        if($handler===null){
            if(!class_exists(WhatsAppAbsenceReplyService::class))return $this->result('ignored_inbound');
            $handler=new WhatsAppAbsenceReplyService();
        }
        $reply=$handler->handle((string)($event['recipient_phone']??''),(string)($event['text']??''),(string)($event['occurred_at']??''),$eventDigest);
        return $this->result((string)($reply['outcome']??'ignored_inbound'),null,null,null,null,($reply['detail']??null));
    }
    private function applyAggregate(int $notificationId):void{
        try{NotificationSystemActor::run(fn()=>$this->states->apply($notificationId));}
        catch(\RuntimeException $error){if($error->getMessage()!=='notification_system_actor_unconfigured')throw $error;}
        catch(\Error){/* Non-runtime/unit environments have no database; evidence is already durable. */}
    }
    private function result(string $outcome,?int $notificationId=null,?int $attemptId=null,?string $deliveryState=null,?string $failureCode=null,?string $failureDetail=null):array{
        return array('outcome'=>$outcome,'notification_id'=>$notificationId,'attempt_id'=>$attemptId,'delivery_state'=>$deliveryState,'failure_code'=>$failureCode,'failure_detail'=>$failureDetail);
    }
    private function digest(string $value):string{return hash_hmac('sha256','meta:'.$value,NotificationSupport::salt());}
    private function terminal(string $outcome):bool{return !in_array($outcome,array('received','processing_failed','unmapped_message'),true);}
}
