<?php
require dirname(__DIR__).'/src/Core/Application/PaymentExecution/PaymentExecutionSupport.php';
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionSupport as Support;
function get_option($key){return $GLOBALS['principal'];}
function get_user_by($field,$id){return $GLOBALS['worker'];}
$principal=11;
$valid=(object)['user_status'=>0,'roles'=>[Support::WORKER_ROLE],'caps'=>[Support::WORKER_ROLE=>true],'allcaps'=>array_fill_keys(Support::WORKER_ALLOWED_CAPABILITIES,true)];
$worker=clone $valid;
if(Support::workerPrincipalId()!==11)throw new RuntimeException('Valid bounded worker refused');
$cases=1;
foreach(['unset','missing','inactive','combined_role','wrong_role','direct_grant','missing_cap','admin','extra_cap'] as $case){
    $principal=11;$worker=clone $valid;
    switch($case){
        case 'unset':$principal=0;break;
        case 'missing':$worker=null;break;
        case 'inactive':$worker->user_status=1;break;
        case 'combined_role':$worker->roles[]='subscriber';break;
        case 'wrong_role':$worker->roles=['administrator'];break;
        case 'direct_grant':$worker->caps['read']=true;break;
        case 'missing_cap':unset($worker->allcaps[Support::WORKER_CAPABILITIES[0]]);break;
        case 'admin':$worker->allcaps['manage_options']=true;break;
        case 'extra_cap':$worker->allcaps['edit_posts']=true;break;
    }
    if(Support::workerPrincipalId()!==0)throw new RuntimeException('Unsafe worker accepted: '.$case);
    $cases++;
}
echo "Payment worker principal: $cases scenarios passed\n";

// [H1-3] Retention may only delete non-authoritative intake plumbing. The policy is asserted here so a
// future edit cannot quietly widen the sweep to accepted evidence, settlements, review cases, statement
// events or audit events, and the conservative defaults stay the ones the scheduled pass runs with.
require dirname(__DIR__).'/src/Core/Application/PaymentExecution/PaymentEventRetentionService.php';
$retention = \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentEventRetentionService::class;
if ($retention::PRUNABLE_DECISION_STATES !== array('refused', 'ignored')) throw new RuntimeException('Retention may only prune refused/ignored decisions');
foreach (array('translated', 'observed', 'conflicted', 'recorded', 'pending') as $state) if (in_array($state, $retention::PRUNABLE_DECISION_STATES, true)) throw new RuntimeException('Retention must never prune authoritative decision state '.$state);
foreach (array('commercial_evidence_id', 'obligation_id', 'purchase_id', 'collection_intent_id', 'renewal_cycle_id', 'execution_command_id') as $column) if (!in_array($column, $retention::PROTECTED_LINK_COLUMNS, true)) throw new RuntimeException('Retention must treat '.$column.' as authority');
if (count($retention::OWNED_TABLES) !== 4 || !in_array('payment_provider_event_receipts', $retention::OWNED_TABLES, true) || !in_array('payment_provider_events', $retention::OWNED_TABLES, true)) throw new RuntimeException('Retention storage scope changed');
foreach (array('commercial_payment_evidence', 'commercial_obligation_settlements', 'refund_review_cases', 'statement_events', 'audit_events') as $table) if (in_array($table, $retention::OWNED_TABLES, true)) throw new RuntimeException('Retention must never own '.$table);
if ($retention::retentionDays() !== 90 || $retention::batch() !== 250) throw new RuntimeException('Retention must keep conservative defaults');
echo "Payment event retention policy passed\n";
