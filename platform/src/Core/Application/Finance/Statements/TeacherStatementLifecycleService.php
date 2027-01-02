<?php
namespace Delnavazan\Platform\Core\Application\Finance\Statements;

use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementIntegrity;
use Delnavazan\Platform\Core\Application\Finance\{FinanceRefusalException,FinanceRule,FinanceSupport};
use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceStatementRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * FIN-014 controlled statement amendments: audited adjustments and unpaid issued reopening.
 *
 * Adjustments never rewrite issued lines or the recorded payable total. They append a signed
 * immutable debit/credit event in the statement's exact currency and recompute the effective payable,
 * outstanding liability and explicit overpayment credit. Reopening is allowed only for an issued
 * statement that has no payment or adjustment events; the prior issued version snapshot stays
 * immutable and the statement can then be amended/reissued or superseded as a fresh version.
 */
final class TeacherStatementLifecycleService {
    public function __construct(private ?FinanceStatementRepository $statements=null){
        $this->statements??=new FinanceStatementRepository();
    }

    /**
     * @param array{adjustment_type?:string,amount_minor?:int|string,currency?:string,effective_date?:string,reference_label?:string,note?:string,evidence_channel?:string,evidence_reference?:string,evidence_at?:string,reason?:string,reason_code?:string} $input
     * @return array<string,mixed>
     */
    public function recordAdjustment(int $statementId,array $input,string $rawKey):array{
        FinanceSupport::requireCapability('dzn_manage_finance_statements');
        if($statementId<1)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;$statementCurrency=(string)$hint->currency;
        $type=strtolower(trim((string)($input['adjustment_type']??'')));
        if(!in_array($type,FinanceRule::STATEMENT_ADJUSTMENT_TYPES,true))throw new FinanceRefusalException('statement_adjustment_invalid','An adjustment type must be debit or credit',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        try{$amount=FinanceSupport::amount($input['amount_minor']??0,'An adjustment amount must be a whole positive amount');}
        catch(\InvalidArgumentException $error){throw new FinanceRefusalException('statement_adjustment_invalid','An adjustment amount must be a whole positive amount',array('teacher_id'=>$teacherId,'statement_id'=>$statementId),$error);}
        if($amount<1)throw new FinanceRefusalException('statement_adjustment_invalid','An adjustment amount must be greater than zero',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $currency=strtoupper(trim((string)($input['currency']??$statementCurrency)));
        if($currency===''||!preg_match('/^[A-Z]{3}$/D',$currency)||$currency!==strtoupper($statementCurrency))throw new FinanceRefusalException('currency_mismatch_for_statement','An adjustment must carry the exact statement currency; no conversion or substitution is allowed',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $effectiveDate=trim((string)($input['effective_date']??substr($now,0,10)));
        if(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$effectiveDate)!==1||strtotime($effectiveDate.' UTC')===false||$effectiveDate>substr($now,0,10))throw new FinanceRefusalException('statement_adjustment_invalid','An adjustment effective date must be a valid date no later than today',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $referenceLabel=trim((string)($input['reference_label']??''));
        if(strlen($referenceLabel)>191)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','An adjustment reference label is at most 191 characters',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $note=trim((string)($input['note']??''));
        if(strlen($note)>190)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','An adjustment note is at most 190 characters',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $reason=$this->reason($input);
        $evidence=FinanceSupport::evidence(array(
            'evidence_channel'=>(string)($input['evidence_channel']??'authenticated_platform'),
            'evidence_reference'=>(string)($input['evidence_reference']??''),
            'evidence_at'=>(string)($input['evidence_at']??$now),
        ));
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'record_adjustment','adjustment_type'=>$type,'amount_minor'=>$amount,'currency'=>$currency,'effective_date'=>$effectiveDate,'reference_label'=>$referenceLabel,'note'=>$note,'evidence_reference_digest'=>$evidence['digest']));
        $command=array(
            'command_domain'=>FinanceRule::DOMAIN,'operation'=>'record_adjustment','command_key_digest'=>$digest,
            'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,
            'result_state'=>FinanceRule::commandSuccessState('record_adjustment'),'result_statement_id'=>$statementId,
            'reason_code'=>$reason,'created_at'=>$now,'created_by'=>$actor,
        );
        $lock=static function()use($statementId,$actor):void{
            $statement=(new FinanceStatementRepository())->byId($statementId);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            FinanceSupport::lockPolicyRootThenTeacher((int)$statement->teacher_id,$actor);
        };
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$type,$amount,$currency,$effectiveDate,$referenceLabel,$note,$evidence,$reason,$actor,$now,$digest,$payload,$statementCurrency,&$command):array{
            if($existing=$this->statements->command($digest)){
                if(!hash_equals((string)$existing->command_payload_digest,$payload))throw new FinanceRefusalException('command_replay_conflict','The replay payload differs from the recorded adjustment command');
                FinanceSupport::assertReplayState($existing,'record_adjustment');
                FinanceSupport::assertReplayResultShape($existing,'finance_statement_commands','record_adjustment');
                $event=$this->statements->eventForCommand($digest);
                if(!$event||(string)$event->event_type!=='adjustment_recorded'||(int)$event->statement_id!==$statementId)throw new FinanceRefusalException('command_replay_conflict','The recorded adjustment has no adjustment event');
                $statement=$this->statements->byId($statementId,true);
                if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
                $balances=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
                return $this->result($statementId,(string)$statement->state,(int)$event->id,(string)$event->adjustment_type,(int)$event->amount_minor,(string)$event->currency,(string)$event->adjustment_effective_date,$balances,true,(int)$existing->id);
            }
            $statement=$this->statements->byId($statementId,true);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$statement->teacher_id,'statement_id'=>$statementId);
            $currentState=(string)$statement->state;
            if(!in_array($currentState,array('issued','paid'),true))throw new FinanceRefusalException('statement_state_transition_conflict','Only an issued or paid statement can record an adjustment (current state: '.$currentState.')',$scope);
            if((string)$statement->currency!==$statementCurrency||$currency!==strtoupper($statementCurrency))throw new FinanceRefusalException('currency_mismatch_for_statement','An adjustment must carry the exact statement currency; no conversion or substitution is allowed',$scope);
            FinanceStatementIntegrity::assertTotals($statementId,$this->statements,null,null);
            $balances=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            if($type==='credit'&&$amount>(int)$balances['effective_payable_minor'])throw new FinanceRefusalException('statement_adjustment_exceeds_effective_payable','A credit adjustment may not reduce the effective payable below zero',$scope);
            $adjustmentsAfter=(int)$balances['adjustments_net_minor']+($type==='debit'?$amount:-$amount);
            $effective=(int)$balances['payable_amount_minor']+$adjustmentsAfter;
            if($effective<0)throw new FinanceRefusalException('statement_adjustment_exceeds_effective_payable','A credit adjustment may not reduce the effective payable below zero',$scope);
            $netPaid=(int)$balances['net_paid_minor'];
            $outstandingAfter=max(0,$effective-$netPaid);
            $creditAfter=max(0,$netPaid-$effective);
            $targetState=$currentState;
            if($currentState==='issued'&&$outstandingAfter===0)$targetState='paid';
            if($currentState==='paid'&&$outstandingAfter>0)$targetState='issued';
            $eventUid=Identifier::uid();
            $eventId=$this->statements->insertEvent(array(
                'statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),
                'event_uid'=>$eventUid,'command_key_digest'=>$digest,
                'event_type'=>'adjustment_recorded','from_state'=>$currentState,'to_state'=>$targetState,'superseded_by_statement_id'=>null,
                'reason_code'=>$reason,'evidence_channel'=>$evidence['channel'],'evidence_reference_digest'=>$evidence['digest'],
                'evidence_at'=>$evidence['at'],'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
                'amount_minor'=>$amount,'currency'=>$statementCurrency,'adjustment_type'=>$type,
                'adjustment_effective_date'=>$effectiveDate,'reference_label'=>$referenceLabel!==''?$referenceLabel:null,
                'note'=>$note!==''?$note:null,'reverses_event_id'=>null,
            ));
            if($targetState!==$currentState){
                if($currentState==='issued'&&$targetState==='paid'){
                    if($this->statements->markPaid($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The adjustment lost its compare-and-swap against the statement state',$scope);
                }else{
                    if($this->statements->markIssuedFromPaid($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The adjustment lost its compare-and-swap against the statement state',$scope);
                }
            }else{
                $this->statements->touchStatement($statementId,$actor,$now);
            }
            $this->statements->appendVersion($statementId,$eventId,$actor,$now);
            FinanceSupport::audit('finance_statements',$statementId,'record_adjustment',$actor,$digest,$reason,$now,null);
            $commandId=$this->statements->insertCommand($command);
            $balancesAfter=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            return $this->result($statementId,$targetState,$eventId,$type,$amount,$statementCurrency,$effectiveDate,$balancesAfter,false,$commandId)+array('adjustment_event_uid'=>$eventUid,'outstanding_minor'=>$outstandingAfter,'credit_minor'=>$creditAfter);
        });
    }

    /**
     * Reopen one unpaid issued statement to draft with immutable version/audit evidence.
     *
     * @param array{reference_label?:string,note?:string,evidence_channel?:string,evidence_reference?:string,evidence_at?:string,reason?:string,reason_code?:string} $input
     * @return array<string,mixed>
     */
    public function reopen(int $statementId,array $input,string $rawKey):array{
        FinanceSupport::requireCapability('dzn_manage_finance_statements');
        if($statementId<1)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;
        $reason=$this->reason($input);
        $referenceLabel=trim((string)($input['reference_label']??''));
        if(strlen($referenceLabel)>191)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reopen reference label is at most 191 characters',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $note=trim((string)($input['note']??''));
        if(strlen($note)>190)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reopen note is at most 190 characters',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $evidence=FinanceSupport::evidence(array(
            'evidence_channel'=>(string)($input['evidence_channel']??'authenticated_platform'),
            'evidence_reference'=>(string)($input['evidence_reference']??''),
            'evidence_at'=>(string)($input['evidence_at']??$now),
        ));
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'reopen','reference_label'=>$referenceLabel,'note'=>$note,'evidence_reference_digest'=>$evidence['digest'],'reason'=>$reason));
        $command=array(
            'command_domain'=>FinanceRule::DOMAIN,'operation'=>'reopen','command_key_digest'=>$digest,
            'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,
            'result_state'=>FinanceRule::commandSuccessState('reopen'),'result_statement_id'=>$statementId,
            'reason_code'=>$reason,'created_at'=>$now,'created_by'=>$actor,
        );
        $lock=static function()use($statementId,$actor):void{
            $statement=(new FinanceStatementRepository())->byId($statementId);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            FinanceSupport::lockPolicyRootThenTeacher((int)$statement->teacher_id,$actor);
        };
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$referenceLabel,$note,$evidence,$reason,$actor,$now,$digest,$payload,&$command):array{
            if($existing=$this->statements->command($digest)){
                if(!hash_equals((string)$existing->command_payload_digest,$payload))throw new FinanceRefusalException('command_replay_conflict','The replay payload differs from the recorded reopen command');
                FinanceSupport::assertReplayState($existing,'reopen');
                FinanceSupport::assertReplayResultShape($existing,'finance_statement_commands','reopen');
                $event=$this->statements->eventForCommand($digest);
                if(!$event||(string)$event->event_type!=='statement_reopened'||(int)$event->statement_id!==$statementId)throw new FinanceRefusalException('command_replay_conflict','The recorded reopen has no reopen event');
                $statement=$this->statements->byId($statementId,true);
                if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
                return array('statement_id'=>$statementId,'state'=>(string)$statement->state,'reopened_at'=>(string)$event->occurred_at,'event_id'=>(int)$event->id,'idempotent'=>true,'command_id'=>(int)$existing->id);
            }
            $statement=$this->statements->byId($statementId,true);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$statement->teacher_id,'statement_id'=>$statementId);
            if((string)$statement->state!=='issued')throw new FinanceRefusalException('statement_reopen_conflict','Only an issued statement can be reopened (current state: '.(string)$statement->state.')',$scope);
            if($this->statements->hasPaymentEvents($statementId)||$this->statements->hasAdjustmentEvents($statementId))throw new FinanceRefusalException('statement_reopen_conflict','Only an unpaid issued statement with no payment or adjustment events can be reopened',$scope);
            FinanceStatementIntegrity::assertTotals($statementId,$this->statements,null,null);
            FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            $eventUid=Identifier::uid();
            $eventId=$this->statements->insertEvent(array(
                'statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),
                'event_uid'=>$eventUid,'command_key_digest'=>$digest,
                'event_type'=>'statement_reopened','from_state'=>'issued','to_state'=>'draft','superseded_by_statement_id'=>null,
                'reason_code'=>$reason,'evidence_channel'=>$evidence['channel'],'evidence_reference_digest'=>$evidence['digest'],
                'evidence_at'=>$evidence['at'],'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
                'amount_minor'=>null,'currency'=>(string)$statement->currency,'reference_label'=>$referenceLabel!==''?$referenceLabel:null,
                'note'=>$note!==''?$note:null,'reverses_event_id'=>null,
            ));
            if($this->statements->reopenIssued($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The reopening lost its compare-and-swap against the statement state',$scope);
            $this->statements->appendVersion($statementId,$eventId,$actor,$now);
            FinanceSupport::audit('finance_statements',$statementId,'reopen',$actor,$digest,$reason,$now,null);
            $commandId=$this->statements->insertCommand($command);
            return array('statement_id'=>$statementId,'state'=>'draft','reopened_at'=>$now,'event_id'=>$eventId,'reopen_event_uid'=>$eventUid,'command_id'=>$commandId);
        });
    }

    private function reason(array $input):string{
        $reason=(string)($input['reason_code']??$input['reason']??'');
        if(!FinanceRule::operatorReason($reason))throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A statement lifecycle reason is an operator reason');
        return $reason;
    }

    /** @param array<string,int> $balances @return array<string,mixed> */
    private function result(int $statementId,string $state,int $eventId,string $type,int $amountMinor,string $currency,string $effectiveDate,array $balances,bool $idempotent,int $commandId):array{
        $out=array(
            'statement_id'=>$statementId,'state'=>$state,'event_id'=>$eventId,'adjustment_type'=>$type,
            'amount_minor'=>$amountMinor,'currency'=>$currency,'effective_date'=>$effectiveDate,
            'outstanding_minor'=>(int)$balances['outstanding_minor'],'credit_minor'=>(int)$balances['credit_minor'],
            'net_paid_minor'=>(int)$balances['net_paid_minor'],'adjustments_net_minor'=>(int)$balances['adjustments_net_minor'],
            'effective_payable_minor'=>(int)$balances['effective_payable_minor'],'command_id'=>$commandId,
        );
        if($idempotent)$out['idempotent']=true;
        return $out;
    }
}
