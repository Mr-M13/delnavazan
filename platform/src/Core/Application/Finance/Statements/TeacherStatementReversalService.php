<?php
namespace Delnavazan\Platform\Core\Application\Finance\Statements;

use Delnavazan\Platform\Core\Application\Finance\{FinanceRefusalException,FinanceRule,FinanceSupport};
use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceStatementRepository;

/**
 * Reverses one recorded Teacher compensation payment.
 *
 * A paid statement is a terminal settlement fact. A correction therefore never rewrites the
 * payment event: it appends one `payment_reversed` event that names the payment it reverses,
 * and moves the statement from `paid` to `reversed`. The period becomes live again so a
 * corrected statement can be drafted, issued and paid as a separate settlement.
 *
 * A reversal is a controlled teacher-statement disbursement correction, not broad payment
 * execution, so it requires statement management and the dedicated disbursement capability
 * through TeacherStatementDisbursementAuthority.
 */
final class TeacherStatementReversalService {
    private const METHODS=array('manual_bank_transfer','cash','other');

    public function __construct(private ?FinanceStatementRepository $statements=null){
        $this->statements??=new FinanceStatementRepository();
    }

    /**
     * @param array{reversed_at?:string,method_code?:string,account_label?:string,note?:string,evidence_channel?:string,evidence_reference?:string,reason?:string} $input
     * @return array{statement_id:int,state:string,reversed_at:string,amount_minor:int,currency:string,method_code:string,account_label:?string,note:?string,idempotent?:bool,command_id:int}
     */
    public function reverse(int $statementId,array $input,string $rawKey):array{
        TeacherStatementDisbursementAuthority::requireDisbursement();
        if($statementId<1)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $reversedAt=trim((string)($input['reversed_at']??$now));
        if(!FinanceRule::utc($reversedAt)||$reversedAt>$now)throw new FinanceRefusalException('statement_payment_instant_invalid','A reversal instant must be a valid past-or-present UTC instant',array('statement_id'=>$statementId));
        $accountLabel=trim((string)($input['account_label']??''));
        if(strlen($accountLabel)>191)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reversal account label is at most 191 characters',array('statement_id'=>$statementId));
        $note=trim((string)($input['note']??''));
        if(strlen($note)>190)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reversal note is at most 190 characters',array('statement_id'=>$statementId));
        $method=trim((string)($input['method_code']??''));
        if($method!==''&&!in_array($method,self::METHODS,true))throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reversal method is one of the declared kinds',array('statement_id'=>$statementId));
        $reason=FinanceSupport::operatorReason($input);
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;
        $evidence=FinanceSupport::evidence($input);
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'reverse_payment','reversed_at'=>$reversedAt,'method_code'=>$method,'account_label'=>$accountLabel,'note'=>$note,'evidence_reference_digest'=>$evidence['digest']));
        $command=array(
            'command_domain'=>FinanceRule::DOMAIN,'operation'=>'reverse_payment','command_key_digest'=>$digest,
            'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,
            'result_state'=>FinanceRule::commandSuccessState('reverse_payment'),'result_statement_id'=>$statementId,
            'reason_code'=>$reason,'created_at'=>$now,'created_by'=>$actor,
        );
        $lock=static function()use($statementId,$actor):void{
            $statement=(new FinanceStatementRepository())->byId($statementId);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            FinanceSupport::lockPolicyRootThenTeacher((int)$statement->teacher_id,$actor);
        };
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$reversedAt,$method,$accountLabel,$note,$evidence,$reason,$actor,$now,$digest,$payload,&$command):array{
            if($existing=$this->statements->command($digest)){
                if(!hash_equals((string)$existing->command_payload_digest,$payload))throw new FinanceRefusalException('command_replay_conflict','The replay payload differs from the recorded reversal command');
                FinanceSupport::assertReplayState($existing,'reverse_payment');
                $event=$this->statements->reversalFor($statementId);
                if(!$event)throw new FinanceRefusalException('command_replay_conflict','The recorded reversal has no reversal event');
                return array('statement_id'=>$statementId,'state'=>'reversed','reversed_at'=>(string)$event->occurred_at,'amount_minor'=>(int)$event->amount_minor,'currency'=>(string)$event->currency,'method_code'=>(string)$event->method_code,'account_label'=>$event->account_label!==null?(string)$event->account_label:null,'note'=>$event->note!==null?(string)$event->note:null,'idempotent'=>true,'command_id'=>(int)$existing->id);
            }
            $statement=$this->statements->byId($statementId,true);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$statement->teacher_id,'statement_id'=>$statementId);
            if((string)$statement->state!=='paid')throw new FinanceRefusalException('statement_state_transition_conflict','Only a paid statement can be reversed (current state: '.(string)$statement->state.')',$scope);
            $payment=$this->statements->paymentFor($statementId);
            if(!$payment)throw new FinanceRefusalException('statement_state_transition_conflict','A paid statement must carry its settlement event',$scope);
            if($reversedAt<(string)$payment->occurred_at)throw new FinanceRefusalException('statement_payment_instant_invalid','A reversal cannot precede the settlement it reverses',$scope);
            if($this->statements->reversalFor($statementId)!==null)throw new FinanceRefusalException('statement_state_transition_conflict','This statement already carries a reversal event',$scope);
            $method=$method!=='' ? $method : (string)($payment->method_code ?? '');
            if($method==='')$method='other';
            $amount=(int)($payment->amount_minor ?? $statement->payable_amount_minor);
            $currency=(string)($payment->currency ?? $statement->currency);
            $accountLabel=$accountLabel!=='' ? $accountLabel : (string)($payment->account_label ?? '');
            if($this->statements->reversePayment($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The reversal lost its compare-and-swap against the statement state',$scope);
            $this->statements->insertEvent(array(
                'statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),
                'event_type'=>'payment_reversed','from_state'=>'paid','to_state'=>'reversed','superseded_by_statement_id'=>null,
                'reason_code'=>$reason,'evidence_channel'=>$evidence['channel'],'evidence_reference_digest'=>$evidence['digest'],
                'evidence_at'=>$reversedAt,'occurred_at'=>$reversedAt,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
                'amount_minor'=>$amount,'currency'=>$currency,'method_code'=>$method,
                'account_label'=>$accountLabel!==''?$accountLabel:null,'note'=>$note!==''?$note:null,'reverses_event_id'=>(int)$payment->id,
            ));
            FinanceSupport::audit('finance_statements',$statementId,'reverse_payment',$actor,$digest,$reason,$now,null);
            $commandId=$this->statements->insertCommand($command);
            return array('statement_id'=>$statementId,'state'=>'reversed','reversed_at'=>$reversedAt,'amount_minor'=>$amount,'currency'=>$currency,'method_code'=>$method,'account_label'=>$accountLabel!==''?$accountLabel:null,'note'=>$note!==''?$note:null,'command_id'=>$commandId);
        });
    }
}
