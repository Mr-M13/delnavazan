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
   foreach(array('provider_attempted','provider_evidence_digest','provider_evidence_at','provider_outcome','ambiguous','pre_send_retry_proof') as $key){
    if(array_key_exists($key,$handoff))$provider[$key]=$handoff[$key];
   }
   $classification=self::classifyHandoff($handoff);
   if($classification['outcome']==='acknowledged'){
    $ack=$evidence+array('acknowledged'=>true);
    if(($classification['reason_code']??NotificationRule::ACKNOWLEDGED_OUTCOME)!==NotificationRule::ACKNOWLEDGED_OUTCOME)$ack['acknowledgement_diagnostic']=(string)$classification['reason_code'];
    $outcome=$this->dispatch->recordOutcome($attempt,$ack,'worker:outcome:'.$attempt.':'.$stamp);
   }elseif($classification['outcome']==='terminal'){
    $outcome=$this->dispatch->recordOutcome($attempt,$evidence+$provider+array('acknowledged'=>false,'failure_class'=>'terminal','reason_code'=>$classification['reason_code']),'worker:outcome:'.$attempt.':'.$stamp);
   }else{
    $outcome=$this->dispatch->recordOutcome($attempt,$evidence+$provider+array('acknowledged'=>false,'failure_class'=>'retryable','reason_code'=>NotificationRule::PRE_SEND_RETRY_OUTCOME),'worker:outcome:'.$attempt.':'.$stamp);
   }
   return array('recovery'=>$recovery,'claim'=>$claim,'handoff'=>$handoff,'outcome'=>$outcome);
  });
 }

 /** Classify a hand-off result without treating a missing permanent-failure code as refusal. */
 public static function classifyHandoff(array $handoff):array{
  if(!empty($handoff['acknowledged']))return array('outcome'=>'acknowledged','reason_code'=>self::acknowledgementDiagnostic($handoff));
  $permanent=trim((string)($handoff['permanent_failure']??''));
  if($permanent!=='')return array('outcome'=>'terminal','reason_code'=>$permanent);
  if(!empty($handoff['retryable'])&&empty($handoff['ambiguous'])&&!empty($handoff['pre_send_retry_proof']))return array('outcome'=>'retryable','reason_code'=>'retryable');
  return array('outcome'=>'terminal','reason_code'=>'provider_outcome_unknown');
 }

 /** Build a safe bounded partial-outcome diagnostic from per-channel outcome codes. */
 public static function acknowledgementDiagnostic(array $handoff):string{
  $channels=isset($handoff['channel_outcomes'])&&is_array($handoff['channel_outcomes'])?$handoff['channel_outcomes']:array();
  $parts=array();$partial=false;
  $outcomes=NotificationRule::CHANNEL_OUTCOMES;
  foreach($channels as $channel=>$outcome){
   $name=strtolower(trim((string)$channel));
   if(preg_match('/^[a-z][a-z0-9_]{0,15}$/',$name)!==1)continue;
   $code=is_string($outcome)?trim($outcome):'unknown';
   if(!in_array($code,$outcomes,true))$code='unknown';
   if($code!=='acknowledged')$partial=true;
   $parts[$name]=$code;
  }
  ksort($parts);
  if($parts!==array()&&$partial){
   $tokens=array();
   foreach($parts as $name=>$code)$tokens[]=$name.'='.$code;
   $candidate=NotificationRule::ACKNOWLEDGED_PARTIAL_PREFIX.implode(',',$tokens);
   if(NotificationRule::acknowledgementDiagnostic($candidate))return $candidate;
   if(in_array('ambiguous',array_values($parts),true))return 'acknowledged_partial_ambiguity';
   if(in_array('retryable',array_values($parts),true))return 'acknowledged_partial_retryable';
   if(in_array('refused',array_values($parts),true))return 'acknowledged_partial_refusal';
   return 'acknowledged_partial_unknown';
  }
  if($parts===array()){
   if(!empty($handoff['ambiguous']))return 'acknowledged_partial_ambiguity';
   if(!empty($handoff['retryable']))return 'acknowledged_partial_retryable';
  }
  return NotificationRule::ACKNOWLEDGED_OUTCOME;
 }
}
