<?php
$w=file_get_contents(dirname(__DIR__).'/src/Core/Application/NotificationDispatchWorker.php');
foreach(array('$runId=NotificationSupport::uid(); $stamp=NotificationSupport::uid();','worker:outcome:','.$stamp','acknowledged','permanent_failure','retryable') as $needle)if(strpos($w,$needle)===false)throw new RuntimeException('Notification worker outcome contract missing '.$needle);
if(preg_match('/(?<![A-Za-z0-9_])\$stamp\b/',$w,$m,PREG_OFFSET_CAPTURE)!==1)throw new RuntimeException('Notification worker stamp missing');
require_once dirname(__DIR__).'/src/Core/Application/NotificationRule.php';
require_once dirname(__DIR__).'/src/Core/Application/NotificationSupport.php';
require_once dirname(__DIR__).'/src/Core/Application/NotificationSystemActor.php';
require_once dirname(__DIR__).'/src/Core/Application/NotificationDispatchWorker.php';
$cases=array(
 array('handoff'=>array('acknowledged'=>true),'outcome'=>'acknowledged','reason_code'=>'acknowledged'),
 array('handoff'=>array('acknowledged'=>true,'ambiguous'=>true),'outcome'=>'acknowledged','reason_code'=>'acknowledged_partial_ambiguity'),
 array('handoff'=>array('acknowledged'=>true,'channel_outcomes'=>array('whatsapp'=>'ambiguous','sms'=>'acknowledged')),'outcome'=>'acknowledged','reason_code'=>'ack_partial:sms=acknowledged,whatsapp=ambiguous'),
 array('handoff'=>array('acknowledged'=>false,'permanent_failure'=>'send_refused'),'outcome'=>'terminal','reason_code'=>'send_refused'),
 array('handoff'=>array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>true),'outcome'=>'terminal','reason_code'=>'provider_outcome_unknown'),
 array('handoff'=>array('acknowledged'=>false,'permanent_failure'=>null),'outcome'=>'terminal','reason_code'=>'provider_outcome_unknown'),
 array('handoff'=>array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>false,'retryable'=>true),'outcome'=>'terminal','reason_code'=>'provider_outcome_unknown'),
 array('handoff'=>array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>false,'retryable'=>true,'pre_send_retry_proof'=>'proof'),'outcome'=>'retryable','reason_code'=>'retryable'),
);
foreach($cases as $i=>$case){
 $classified=\Delnavazan\Platform\Core\Application\NotificationDispatchWorker::classifyHandoff($case['handoff']);
 if(($classified['outcome']??'')!==$case['outcome']||($classified['reason_code']??'')!==$case['reason_code'])throw new RuntimeException('Notification worker hand-off classification failed case '.$i.': '.json_encode($classified));
}
if(!in_array('provider_outcome_unknown',\Delnavazan\Platform\Core\Application\NotificationRule::TERMINAL_REASONS,true))throw new RuntimeException('Ambiguous hand-off terminal reason must be part of the terminal vocabulary');
echo "Notification worker outcome contract passed\n";
