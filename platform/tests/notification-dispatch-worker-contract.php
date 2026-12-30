<?php
$p=file_get_contents(dirname(__DIR__).'/src/Core/Application/NotificationDispatchWorker.php');
$ordered=array('recoverExpiredLeases','claimLease','handOff','recordOutcome');$last=-1;
foreach($ordered as$n){$i=strpos($p,$n);if($i===false||$i<=$last)throw new RuntimeException('Worker sequence invalid at '.$n);$last=$i;}
foreach(array("NotificationSystemActor::run","NotificationSupport::uid()","evidence_channel'=>'system'","failure_class'=>'terminal'","failure_class'=>'retryable'") as$n)if(strpos($p,$n)===false)throw new RuntimeException('Worker contract missing '.$n);
if(strpos($p,"gmdate('YmdHis')")!==false)throw new RuntimeException('Worker run identity must not use second-resolution clock text');
if(strpos($p,'wp_schedule_event')!==false||strpos($p,'add_action')!==false)throw new RuntimeException('Worker must remain unregistered until live bindings exist');
/* The required source gate also executes the worker recovery-scan boundary unit. */
(static function (): void { require __DIR__ . '/notification-dispatch-worker-recovery-unit.php'; })();
/* ORP-NOT-005: the canonical ambiguity/rearm proof runs on the real composite -> service -> worker path. */
(static function (): void { require __DIR__ . '/notification-dispatch-ambiguity-unit.php'; })();

echo "Notification dispatch worker source contract passed\n";