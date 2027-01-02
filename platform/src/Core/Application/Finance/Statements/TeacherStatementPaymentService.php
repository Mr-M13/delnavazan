<?php
namespace Delnavazan\Platform\Core\Application\Finance\Statements;

use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementIntegrity;
use Delnavazan\Platform\Core\Application\Finance\{FinanceCashAutomationService,FinanceIdempotency,FinanceRefusalException,FinanceRule,FinanceSupport};
use Delnavazan\Platform\Core\Infrastructure\Repository\{FinancePayabilityRepository,FinanceSnapshotRepository,FinanceStatementRepository};
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Records one externally paid Teacher compensation statement payment event.
 *
 * FIN-014: partial payments are supported. The issued statement remains the recorded amount owed;
 * each `payment_recorded` event is immutable evidence of one external payment amount in the
 * statement's exact currency. Underpayment stays issued with explicit outstanding liability,
 * overpayment becomes explicit recoverable credit and never auto-refunds or auto-applies, and a
 * full payment moves the statement to paid. Every payment event posts exactly one TOM Iran cashbook
 * expense in the same locked transaction through its per-event identity; a non-TOM statement or a
 * cashbook failure fails closed and rolls the whole payment back.
 *
 * Recording the external settlement uses the dedicated teacher-statement disbursement capability
 * together with statement management through TeacherStatementDisbursementAuthority; it does not
 * require or grant broad payment execution or authority to initiate a transfer.
 */
final class TeacherStatementPaymentService {
    private const METHODS=array('manual_bank_transfer','cash','other');

    public function __construct(
        private ?FinanceStatementRepository $statements=null,
        private ?FinanceSnapshotRepository $snapshots=null,
        private ?FinancePayabilityRepository $evaluations=null
    ){
        $this->statements??=new FinanceStatementRepository();
        $this->snapshots??=new FinanceSnapshotRepository();
        $this->evaluations??=new FinancePayabilityRepository();
    }

    /**
     * @param array{paid_at?:string,amount_minor?:int|string,currency?:string,method_code?:string,account_label?:string,note?:string,reference_label?:string,evidence_channel?:string,evidence_reference?:string,reason?:string} $input
     * @return array{statement_id:int,state:string,paid_at:string,amount_minor:int,currency:string,method_code:string,account_label:?string,note:?string,event_id:int,outstanding_minor:int,credit_minor:int,idempotent?:bool,command_id:int}
     */
    public function record(int $statementId,array $input,string $rawKey):array{
        TeacherStatementDisbursementAuthority::requireDisbursement();
        if($statementId<1)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $paidAt=trim((string)($input['paid_at']??$now));
        if(!FinanceRule::utc($paidAt)||$paidAt>$now)throw new FinanceRefusalException('statement_payment_instant_invalid','A settlement instant must be a valid past-or-present UTC instant',array('statement_id'=>$statementId));
        $method=(string)($input['method_code']??'manual_bank_transfer');
        if(!in_array($method,self::METHODS,true))throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A settlement method is one of the declared kinds',array('statement_id'=>$statementId));
        $reference=trim((string)($input['evidence_reference']??''));
        if($reference==='')throw new FinanceRefusalException('statement_payment_evidence_invalid','A settlement requires an external evidence reference',array('statement_id'=>$statementId));
        $accountLabel=trim((string)($input['account_label']??''));
        if(strlen($accountLabel)>191)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A settlement account label is at most 191 characters',array('statement_id'=>$statementId));
        $note=trim((string)($input['note']??''));
        if(strlen($note)>190)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A settlement note is at most 190 characters',array('statement_id'=>$statementId));
        $referenceLabel=trim((string)($input['reference_label']??''));
        if(strlen($referenceLabel)>191)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A settlement reference label is at most 191 characters',array('statement_id'=>$statementId));
        $reason=(string)($input['reason']??'operator_decision');
        if(!FinanceRule::operatorReason($reason))throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A settlement reason is an operator reason',array('statement_id'=>$statementId));
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;
        $statementCurrency=(string)$hint->currency;
        $currency=strtoupper(trim((string)($input['currency']??$statementCurrency)));
        if($currency===''||!preg_match('/^[A-Z]{3}$/D',$currency)||$currency!==$statementCurrency)throw new FinanceRefusalException('currency_mismatch_for_statement','A settlement must carry the exact statement currency; no conversion or substitution is allowed',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $requestedAmount=null;
        if(array_key_exists('amount_minor',$input)&&$input['amount_minor']!==null&&$input['amount_minor']!==''){
            try{$requestedAmount=FinanceSupport::amount($input['amount_minor'],'A settlement amount must be a whole positive amount');}
            catch(\InvalidArgumentException $error){throw new FinanceRefusalException('finance_amount_not_exact','A settlement amount must be a whole positive amount',array('teacher_id'=>$teacherId,'statement_id'=>$statementId),$error);}
            if($requestedAmount<1)throw new FinanceRefusalException('finance_amount_not_exact','A settlement amount must be greater than zero',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        }
        $channel=(string)($input['evidence_channel']??'authenticated_platform');
        $evidence=FinanceSupport::evidence(array('evidence_channel'=>$channel,'evidence_reference'=>$reference,'evidence_at'=>$paidAt));
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'record_payment','paid_at'=>$paidAt,'method_code'=>$method,'account_label'=>$accountLabel,'note'=>$note,'reference_label'=>$referenceLabel,'amount_minor'=>$requestedAmount,'currency'=>$currency,'evidence_reference_digest'=>$evidence['digest']));
        $command=array(
            'command_domain'=>FinanceRule::DOMAIN,'operation'=>'record_payment','command_key_digest'=>$digest,
            'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,
            'result_state'=>FinanceRule::commandSuccessState('record_payment'),'result_statement_id'=>$statementId,
            'reason_code'=>$reason,'created_at'=>$now,'created_by'=>$actor,
        );
        $lock=static function()use($statementId,$actor):void{
            $statement=(new FinanceStatementRepository())->byId($statementId);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            FinanceSupport::lockPolicyRootThenTeacher((int)$statement->teacher_id,$actor);
        };
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$paidAt,$method,$accountLabel,$note,$referenceLabel,$evidence,$reason,$actor,$now,$digest,$payload,$currency,$requestedAmount,$statementCurrency,$hint,&$command):array{
            if($existing=$this->statements->command($digest)){
                $legacyPayload=($referenceLabel===''&&$requestedAmount===null)?FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'record_payment','paid_at'=>$paidAt,'method_code'=>$method,'account_label'=>$accountLabel,'note'=>$note,'amount_minor'=>(int)$hint->payable_amount_minor,'currency'=>$statementCurrency,'evidence_reference_digest'=>$evidence['digest'])):null;
                if(!hash_equals((string)$existing->command_payload_digest,$payload)&&($legacyPayload===null||!hash_equals((string)$existing->command_payload_digest,$legacyPayload)))throw new FinanceRefusalException('command_replay_conflict','The replay payload differs from the recorded payment command');
                FinanceSupport::assertReplayState($existing,'record_payment');
                FinanceSupport::assertReplayResultShape($existing,'finance_statement_commands','record_payment');
                $event=$this->statements->eventForCommand($digest);
                if(!$event){$paymentEvents=$this->statements->paymentEvents($statementId);if(count($paymentEvents)===1&&$paymentEvents[0]->command_key_digest===null)$event=$this->statements->paymentFor($statementId);}
                if(!$event||(string)$event->event_type!=='payment_recorded'||(int)$event->statement_id!==$statementId)throw new FinanceRefusalException('command_replay_conflict','The recorded payment has no payment event');
                $statement=$this->statements->byId($statementId,true);
                if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
                $balances=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
                return array('statement_id'=>$statementId,'state'=>(string)$statement->state,'paid_at'=>(string)$event->occurred_at,'amount_minor'=>(int)($event->amount_minor??$statement->payable_amount_minor),'currency'=>(string)($event->currency??$statement->currency),'method_code'=>(string)($event->method_code??'other'),'account_label'=>$event->account_label!==null?(string)$event->account_label:null,'note'=>$event->note!==null?(string)$event->note:null,'event_id'=>(int)$event->id,'outstanding_minor'=>(int)$balances['outstanding_minor'],'credit_minor'=>(int)$balances['credit_minor'],'net_paid_minor'=>(int)$balances['net_paid_minor'],'effective_payable_minor'=>(int)$balances['effective_payable_minor'],'idempotent'=>true,'command_id'=>(int)$existing->id);
            }
            $statement=$this->statements->byId($statementId,true);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$statement->teacher_id,'statement_id'=>$statementId);
            if((string)$statement->state!=='issued')throw new FinanceRefusalException('statement_state_transition_conflict','Only an issued statement can record a payment (current state: '.(string)$statement->state.')',$scope);
            if((string)$statement->currency!==$statementCurrency||(string)$statement->currency!==$currency)throw new FinanceRefusalException('currency_mismatch_for_statement','A settlement must carry the exact statement currency; no conversion or substitution is allowed',$scope);
            if($paidAt<(string)$statement->issued_at)throw new FinanceRefusalException('statement_payment_instant_invalid','A settlement cannot precede the statement issue instant',$scope);
            if($currency!=='TOM')throw new FinanceRefusalException('statement_cashbook_currency_unsupported','Teacher statement cashbook entries are TOM on the Iran account only; no currency conversion or silent skip is allowed',$scope);
            FinanceStatementIntegrity::assertTotals($statementId,$this->statements,$this->snapshots,$this->evaluations);
            $balances=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            $amount=$requestedAmount??(int)$balances['outstanding_minor'];
            if($amount<1)throw new FinanceRefusalException($requestedAmount===null?'statement_state_transition_conflict':'finance_amount_not_exact',$requestedAmount===null?'The statement has no outstanding amount to settle':'A settlement amount must be greater than zero',$scope);
            $netPaidAfter=(int)$balances['net_paid_minor']+$amount;
            $effective=(int)$balances['effective_payable_minor'];
            $outstandingAfter=max(0,$effective-$netPaidAfter);
            $creditAfter=max(0,$netPaidAfter-$effective);
            $targetState=$outstandingAfter===0?'paid':'issued';
            $eventUid=Identifier::uid();
            $eventId=$this->statements->insertEvent(array(
                'statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),
                'event_uid'=>$eventUid,'command_key_digest'=>$digest,
                'event_type'=>'payment_recorded','from_state'=>'issued','to_state'=>$targetState,'superseded_by_statement_id'=>null,
                'reason_code'=>$reason,'evidence_channel'=>$evidence['channel'],'evidence_reference_digest'=>$evidence['digest'],
                'evidence_at'=>$paidAt,'occurred_at'=>$paidAt,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
                'amount_minor'=>$amount,'currency'=>(string)$statement->currency,
                'method_code'=>$method,'account_label'=>$accountLabel!==''?$accountLabel:null,'note'=>$note!==''?$note:null,
                'reference_label'=>$referenceLabel!==''?$referenceLabel:null,'reverses_event_id'=>null,
            ));
            $cashSourceUid='teacher_statement_payment:'.$eventUid;
            $posted=(new FinanceCashAutomationService())->postTeacherStatementPayment(array(
                'source_uid'=>$cashSourceUid,
                'statement_id'=>$statementId,
                'currency'=>(string)$statement->currency,
                'amount_minor'=>$amount,
                'transaction_date'=>substr($paidAt,0,10),
                'description'=>'Teacher statement #'.$statementId.' · '.str_replace('_',' ',$method),
                'category'=>'Teacher statements',
            ));
            $cashTransactionId=(int)($posted['transaction_id']??0);
            if($cashTransactionId<1)throw new FinanceRefusalException('statement_cashbook_posting_failed','The Teacher statement payment cashbook entry could not be recorded',$scope);
            $this->statements->insertCashLink(array(
                'uid'=>Identifier::uid(),'statement_id'=>$statementId,'event_id'=>$eventId,'event_type'=>'payment_recorded',
                'cash_transaction_id'=>$cashTransactionId,'source_uid'=>$cashSourceUid,'leg'=>'payment',
                'amount_minor'=>$amount,'currency'=>(string)$statement->currency,'created_at'=>$now,'created_by'=>$actor,
            ));
            if($targetState==='paid'){
                if($this->statements->markPaid($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The settlement lost its compare-and-swap against the statement state',$scope);
            }else{
                $this->statements->touchStatement($statementId,$actor,$now);
            }
            $this->statements->appendVersion($statementId,$eventId,$actor,$now);
            FinanceSupport::audit('finance_statements',$statementId,'record_payment',$actor,$digest,$reason,$now,null);
            $commandId=$this->statements->insertCommand($command);
            return array(
                'statement_id'=>$statementId,'state'=>$targetState,'paid_at'=>$paidAt,'amount_minor'=>$amount,
                'currency'=>(string)$statement->currency,'method_code'=>$method,
                'account_label'=>$accountLabel!==''?$accountLabel:null,'note'=>$note!==''?$note:null,
                'event_id'=>$eventId,'payment_event_uid'=>$eventUid,'cash_transaction_id'=>$cashTransactionId,
                'outstanding_minor'=>$outstandingAfter,'credit_minor'=>$creditAfter,
                'net_paid_minor'=>$netPaidAfter,'effective_payable_minor'=>$effective,'command_id'=>$commandId,
            );
        });
    }
}
