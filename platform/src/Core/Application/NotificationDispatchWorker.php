<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * One bounded worker pass. Construction is injected so registration cannot accidentally create a live
 * transport before recipient/contact and provider bindings are configured.
 */
final class NotificationDispatchWorker {
 public function __construct(private NotificationDispatchService $dispatch){}
 public function runOnce():array{
  return NotificationSystemActor::run(function(){
   $runId=NotificationSupport::uid(); $stamp=NotificationSupport::uid();
   $evidence=array('evidence_channel'=>'system','evidence_reference'=>'notification-worker:'.$runId,'evidence_at'=>NotificationSupport::now());
   $recovery=$this->dispatch->recoverExpiredLeases($evidence,'worker:recover:'.$runId);
   $claim=$this->dispatch->claimLease($evidence,'worker:claim:'.$runId);
   if(empty($claim['claimed']))return array('recovery'=>$recovery,'claim'=>$claim);
   $attempt=(int)$claim['attempt_id'];
   $handoff=$this->dispatch->handOff($attempt,$evidence,'worker:handoff:'.$attempt.':'.$runId);
   if(empty($handoff['handed_off']))return array('recovery'=>$recovery,'claim'=>$claim,'handoff'=>$handoff);
   // Only keyed provider evidence crosses back into the closure. No provider payload, recipient value,
   // provider identifier or raw error text is copied into persistence.
   $provider=array();
   foreach(array('provider_attempted','provider_evidence_digest','provider_evidence_at','provider_outcome','ambiguous') as $key){
    if(array_key_exists($key,$handoff))$provider[$key]=$handoff[$key];
   }
   $classification=self::classifyHandoff($handoff);
   if($classification['outcome']==='acknowledged'){
    $outcome=$this->dispatch->recordOutcome($attempt,$evidence+array('acknowledged'=>true),'worker:outcome:'.$attempt.':'.$stamp);
   }elseif($classification['outcome']==='terminal'){
    $outcome=$this->dispatch->recordOutcome($attempt,$evidence+$provider+array('acknowledged'=>false,'failure_class'=>'terminal','reason_code'=>$classification['reason_code']),'worker:outcome:'.$attempt.':'.$stamp);
   }else{
    $outcome=$this->dispatch->recordOutcome($attempt,$evidence+$provider+array('acknowledged'=>false,'failure_class'=>'retryable','reason_code'=>'retryable'),'worker:outcome:'.$attempt.':'.$stamp);
   }
   return array('recovery'=>$recovery,'claim'=>$claim,'handoff'=>$handoff,'outcome'=>$outcome);
  });
 }

 /** Classify a hand-off result without treating a missing permanent-failure code as refusal. */
 public static function classifyHandoff(array $handoff):array{
  if(!empty($handoff['acknowledged']))return array('outcome'=>'acknowledged','reason_code'=>'acknowledged');
  $permanent=trim((string)($handoff['permanent_failure']??''));
  if($permanent!=='')return array('outcome'=>'terminal','reason_code'=>$permanent);
  if(!empty($handoff['retryable'])&&empty($handoff['ambiguous']))return array('outcome'=>'retryable','reason_code'=>'retryable');
  return array('outcome'=>'terminal','reason_code'=>'provider_outcome_unknown');
 }
}
