<?php
namespace Delnavazan\Platform\Core\Application\Finance\Statements;

use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementIntegrity;
use Delnavazan\Platform\Core\Application\Finance\{FinanceCashAutomationService,FinanceRefusalException,FinanceRule,FinanceSupport};
use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceStatementRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Reverses one recorded Teacher compensation payment.
 *
 * FIN-014 distinguishes two controlled paths. `reverseEvent()` reverses one exact
 * `payment_recorded` event, preserves it, appends a `payment_reversed` event naming it and the
 * mandatory reversing TOM cashbook entry, and recomputes the statement balance: a paid statement
 * with restored outstanding liability moves back to issued, while a partial reversal that leaves
 * the statement covered stays paid with explicit credit. `reverse()` is the explicit whole-statement
 * terminal path for a single fully paid statement: it moves paid to reversed and frees the period
 * for a corrected replacement statement. Neither path rewrites or deletes historical payment evidence.
 */
final class TeacherStatementReversalService {
    private const METHODS=array('manual_bank_transfer','cash','other');

    public function __construct(private ?FinanceStatementRepository $statements=null){
        $this->statements??=new FinanceStatementRepository();
    }

    /**
     * Reverse one exact recorded payment event, leaving the statement live with recomputed liability/credit.
     *
     * @param array{reversed_at?:string,currency?:string,method_code?:string,account_label?:string,note?:string,reference_label?:string,evidence_channel?:string,evidence_reference?:string,evidence_at?:string,reason_code?:string} $input
     * @return array<string,mixed>
     */
    public function reverseEvent(int $statementId,int $paymentEventId,array $input,string $rawKey):array{
        TeacherStatementDisbursementAuthority::requireDisbursement();
        if($statementId<1)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        if($paymentEventId<1)throw new FinanceRefusalException('statement_state_transition_conflict','A payment reversal must name the exact payment event',array('statement_id'=>$statementId));
        $prepared=$this->prepare($input);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;
        $statementCurrency=(string)$hint->currency;
        $currency=$prepared['currency']??strtoupper($statementCurrency);
        if($currency!==strtoupper($statementCurrency))throw new FinanceRefusalException('currency_mismatch_for_statement','A reversal must carry the exact statement currency; no conversion or substitution is allowed',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'reverse_payment','payment_event_id'=>$paymentEventId,'reversed_at'=>$prepared['reversed_at'],'currency'=>$currency,'method_code'=>$prepared['method'],'account_label'=>$prepared['account_label'],'note'=>$prepared['note'],'reference_label'=>$prepared['reference_label'],'evidence_reference_digest'=>$prepared['evidence']['digest']));
        $command=array(
            'command_domain'=>FinanceRule::DOMAIN,'operation'=>'reverse_payment','command_key_digest'=>$digest,
            'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,
            'result_state'=>FinanceRule::commandSuccessState('reverse_payment'),'result_statement_id'=>$statementId,
            'reason_code'=>$prepared['reason'],'created_at'=>$now,'created_by'=>$actor,
        );
        $lock=static function()use($statementId,$actor):void{
            $statement=(new FinanceStatementRepository())->byId($statementId);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            FinanceSupport::lockPolicyRootThenTeacher((int)$statement->teacher_id,$actor);
        };
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$paymentEventId,$prepared,$actor,$now,$digest,$payload,$currency,$statementCurrency,&$command):array{
            if($existing=$this->statements->command($digest)){
                if(!hash_equals((string)$existing->command_payload_digest,$payload))throw new FinanceRefusalException('command_replay_conflict','The replay payload differs from the recorded reversal command');
                FinanceSupport::assertReplayState($existing,'reverse_payment');
                FinanceSupport::assertReplayResultShape($existing,'finance_statement_commands','reverse_payment');
                $event=$this->statements->eventForCommand($digest);
                if(!$event||(string)$event->event_type!=='payment_reversed'||(int)$event->statement_id!==$statementId||(int)$event->reverses_event_id!==$paymentEventId)throw new FinanceRefusalException('command_replay_conflict','The recorded reversal has no matching reversal event');
                $statement=$this->statements->byId($statementId,true);
                if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
                $balances=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
                return $this->resultShape($statementId,(string)$statement->state,(string)$event->occurred_at,(int)$event->amount_minor,(string)$event->currency,(string)$event->method_code,$event->account_label!==null?(string)$event->account_label:null,$event->note!==null?(string)$event->note:null,(int)$event->id,$paymentEventId,$balances,true,(int)$existing->id);
            }
            $statement=$this->statements->byId($statementId,true);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$statement->teacher_id,'statement_id'=>$statementId);
            $currentState=(string)$statement->state;
            if(!in_array($currentState,array('issued','paid'),true))throw new FinanceRefusalException('statement_state_transition_conflict','Only an issued or paid statement can reverse one payment event (current state: '.$currentState.')',$scope);
            if((string)$statement->currency!==$statementCurrency||$currency!==strtoupper($statementCurrency))throw new FinanceRefusalException('currency_mismatch_for_statement','A reversal must carry the exact statement currency; no conversion or substitution is allowed',$scope);
            if($currency!=='TOM')throw new FinanceRefusalException('statement_cashbook_currency_unsupported','Teacher statement cashbook entries are TOM on the Iran account only; no currency conversion or silent skip is allowed',$scope);
            FinanceStatementIntegrity::assertTotals($statementId,$this->statements,null,null);
            $balances=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            $payment=$this->statements->paymentEventById($statementId,$paymentEventId);
            if(!$payment)throw new FinanceRefusalException('statement_state_transition_conflict','The named payment event does not belong to this statement',$scope);
            if($this->statements->reversalForPayment($paymentEventId)!==null)throw new FinanceRefusalException('statement_state_transition_conflict','This payment event is already reversed',$scope);
            $reversedAt=$prepared['reversed_at'];
            if($reversedAt<(string)$payment->occurred_at)throw new FinanceRefusalException('statement_payment_instant_invalid','A reversal cannot precede the settlement it reverses',$scope);
            $amount=(int)($payment->amount_minor??$statement->payable_amount_minor);
            if($amount<1)throw new FinanceRefusalException('statement_totals_mismatch','The payment event carries no reversible amount',$scope);
            $paymentCurrency=(string)($payment->currency??$statement->currency);
            if($paymentCurrency!==$statementCurrency)throw new FinanceRefusalException('currency_mismatch_for_statement','The payment event currency differs from the statement currency',$scope);
            $method=$prepared['method']!==''?$prepared['method']:(string)($payment->method_code??'other');
            if(!in_array($method,self::METHODS,true))$method='other';
            $accountLabel=$prepared['account_label']!==''?$prepared['account_label']:(string)($payment->account_label??'');
            $netPaidAfter=(int)$balances['net_paid_minor']-$amount;
            $effective=(int)$balances['effective_payable_minor'];
            $outstandingAfter=max(0,$effective-$netPaidAfter);
            $creditAfter=max(0,$netPaidAfter-$effective);
            $targetState=$currentState==='paid'&&$outstandingAfter>0?'issued':$currentState;
            $eventUid=Identifier::uid();
            $eventId=$this->statements->insertEvent(array(
                'statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),
                'event_uid'=>$eventUid,'command_key_digest'=>$digest,
                'event_type'=>'payment_reversed','from_state'=>$currentState,'to_state'=>$targetState,'superseded_by_statement_id'=>null,
                'reason_code'=>$prepared['reason'],'evidence_channel'=>$prepared['evidence']['channel'],'evidence_reference_digest'=>$prepared['evidence']['digest'],
                'evidence_at'=>$prepared['evidence']['at'],'occurred_at'=>$reversedAt,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
                'amount_minor'=>$amount,'currency'=>$statementCurrency,'method_code'=>$method,
                'account_label'=>$accountLabel!==''?$accountLabel:null,'note'=>$prepared['note']!==''?$prepared['note']:null,
                'reference_label'=>$prepared['reference_label']!==''?$prepared['reference_label']:null,'reverses_event_id'=>(int)$payment->id,
            ));
            $originalLink=$this->statements->cashLinkForEvent((int)$payment->id);
            if(!$originalLink||(int)$originalLink->cash_transaction_id<1)throw new FinanceRefusalException('statement_cashbook_link_missing','The original payment event has no linked cashbook transaction to reverse',$scope);
            $cashSourceUid='teacher_statement_reversal:'.$eventUid;
            $posted=(new FinanceCashAutomationService())->postTeacherStatementPaymentReversal(array(
                'source_uid'=>$cashSourceUid,'statement_id'=>$statementId,'currency'=>$statementCurrency,
                'amount_minor'=>$amount,'original_transaction_id'=>(int)$originalLink->cash_transaction_id,
                'transaction_date'=>substr($reversedAt,0,10),
                'description'=>'Reversal of Teacher statement #'.$statementId.' payment',
            ));
            $cashTransactionId=(int)($posted['transaction_id']??0);
            if($cashTransactionId<1)throw new FinanceRefusalException('statement_cashbook_posting_failed','The Teacher statement reversal cashbook entry could not be recorded',$scope);
            $this->statements->insertCashLink(array(
                'uid'=>Identifier::uid(),'statement_id'=>$statementId,'event_id'=>$eventId,'event_type'=>'payment_reversed',
                'cash_transaction_id'=>$cashTransactionId,'source_uid'=>$cashSourceUid,'leg'=>'reversal',
                'amount_minor'=>$amount,'currency'=>$statementCurrency,'created_at'=>$now,'created_by'=>$actor,
            ));
            if($targetState!==$currentState){
                if($this->statements->markIssuedFromPaid($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The reversal lost its compare-and-swap against the statement state',$scope);
            }else{
                $this->statements->touchStatement($statementId,$actor,$now);
            }
            $this->statements->appendVersion($statementId,$eventId,$actor,$now);
            FinanceSupport::audit('finance_statements',$statementId,'reverse_payment',$actor,$digest,$prepared['reason'],$now,null);
            $commandId=$this->statements->insertCommand($command);
            $balancesAfter=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            return $this->resultShape($statementId,$targetState,$reversedAt,$amount,$statementCurrency,$method,$accountLabel!==''?$accountLabel:null,$prepared['note']!==''?$prepared['note']:null,$eventId,(int)$payment->id,$balancesAfter,false,$commandId)+array('payment_event_uid'=>$eventUid,'cash_transaction_id'=>$cashTransactionId);
        });
    }

    /**
     * Explicit whole-statement terminal reversal for one fully paid statement.
     *
     * @param array{reversed_at?:string,currency?:string,method_code?:string,account_label?:string,note?:string,reference_label?:string,evidence_channel?:string,evidence_reference?:string,evidence_at?:string,reason_code?:string} $input
     * @return array{statement_id:int,state:string,reversed_at:string,amount_minor:int,currency:string,method_code:string,account_label:?string,note:?string,idempotent?:bool,command_id:int}
     */
    public function reverse(int $statementId,array $input,string $rawKey):array{
        TeacherStatementDisbursementAuthority::requireDisbursement();
        if($statementId<1)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $prepared=$this->prepare($input);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;
        $statementCurrency=(string)$hint->currency;
        $currency=$prepared['currency']??strtoupper($statementCurrency);
        if($currency!==strtoupper($statementCurrency))throw new FinanceRefusalException('currency_mismatch_for_statement','A reversal must carry the exact statement currency; no conversion or substitution is allowed',array('teacher_id'=>$teacherId,'statement_id'=>$statementId));
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'reverse_payment','reversed_at'=>$prepared['reversed_at'],'currency'=>$currency,'method_code'=>$prepared['method'],'account_label'=>$prepared['account_label'],'note'=>$prepared['note'],'reference_label'=>$prepared['reference_label'],'evidence_reference_digest'=>$prepared['evidence']['digest']));
        $command=array(
            'command_domain'=>FinanceRule::DOMAIN,'operation'=>'reverse_payment','command_key_digest'=>$digest,
            'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,
            'result_state'=>FinanceRule::commandSuccessState('reverse_payment'),'result_statement_id'=>$statementId,
            'reason_code'=>$prepared['reason'],'created_at'=>$now,'created_by'=>$actor,
        );
        $lock=static function()use($statementId,$actor):void{
            $statement=(new FinanceStatementRepository())->byId($statementId);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            FinanceSupport::lockPolicyRootThenTeacher((int)$statement->teacher_id,$actor);
        };
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$prepared,$actor,$now,$digest,$payload,$currency,$statementCurrency,$hint,&$command):array{
            if($existing=$this->statements->command($digest)){
                $legacyPayload=($prepared['reference_label']===''&&$prepared['currency']===null)?FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'reverse_payment','reversed_at'=>$prepared['reversed_at'],'method_code'=>$prepared['method'],'account_label'=>$prepared['account_label'],'note'=>$prepared['note'],'evidence_reference_digest'=>$prepared['evidence']['digest'])):null;
                if(!hash_equals((string)$existing->command_payload_digest,$payload)&&($legacyPayload===null||!hash_equals((string)$existing->command_payload_digest,$legacyPayload)))throw new FinanceRefusalException('command_replay_conflict','The replay payload differs from the recorded reversal command');
                FinanceSupport::assertReplayState($existing,'reverse_payment');
                FinanceSupport::assertReplayResultShape($existing,'finance_statement_commands','reverse_payment');
                $event=$this->statements->eventForCommand($digest);
                if(!$event){$paymentEvents=$this->statements->paymentEvents($statementId);$reversalEvent=$this->statements->reversalFor($statementId);if(count($paymentEvents)===1&&$reversalEvent&&$reversalEvent->command_key_digest===null)$event=$reversalEvent;}
                if(!$event||(string)$event->event_type!=='payment_reversed'||(int)$event->statement_id!==$statementId)throw new FinanceRefusalException('command_replay_conflict','The recorded reversal has no reversal event');
                $statement=$this->statements->byId($statementId,true);
                if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
                if($this->statements->unreversedPaymentEvents($statementId)!==array())throw new FinanceRefusalException('command_replay_conflict','A replayed terminal reversal still names an unreversed payment event');
                $balances=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
                $total=$this->statements->reversalGroupTotal($statementId,(string)$event->occurred_at,(string)$event->evidence_reference_digest);
                if($total<1)$total=(int)($event->amount_minor??$statement->payable_amount_minor);
                return $this->resultShape($statementId,(string)$statement->state,(string)$event->occurred_at,$total,(string)($event->currency??$statement->currency),(string)($event->method_code??'other'),$event->account_label!==null?(string)$event->account_label:null,$event->note!==null?(string)$event->note:null,(int)$event->id,(int)($event->reverses_event_id??0),$balances,true,(int)$existing->id);
            }
            $statement=$this->statements->byId($statementId,true);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$statement->teacher_id,'statement_id'=>$statementId);
            if((string)$statement->state!=='paid')throw new FinanceRefusalException('statement_state_transition_conflict','Only a paid statement can be terminally reversed (current state: '.(string)$statement->state.')',$scope);
            if((string)$statement->currency!==$statementCurrency||$currency!==strtoupper($statementCurrency))throw new FinanceRefusalException('currency_mismatch_for_statement','A reversal must carry the exact statement currency; no conversion or substitution is allowed',$scope);
            if($currency!=='TOM')throw new FinanceRefusalException('statement_cashbook_currency_unsupported','Teacher statement cashbook entries are TOM on the Iran account only; no currency conversion or silent skip is allowed',$scope);
            FinanceStatementIntegrity::assertTotals($statementId,$this->statements,null,null);
            FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            $payments=$this->statements->unreversedPaymentEvents($statementId);
            if($payments===array())throw new FinanceRefusalException('statement_state_transition_conflict','A terminal reversal requires at least one recorded payment event to reverse',$scope);
            if($this->statements->hasAdjustmentEvents($statementId))throw new FinanceRefusalException('statement_state_transition_conflict','A statement with recorded adjustments cannot be terminally reversed; reverse exact payment events and record correcting adjustments instead',$scope);
            $reversedAt=$prepared['reversed_at'];
            $totalReversed=0;$lastEventId=0;$lastPaymentId=0;$lastCashTransactionId=0;$lastEventUid='';$lastMethod='other';$lastAccountLabel='';
            $paymentCount=count($payments);
            foreach($payments as $index=>$payment){
                if($reversedAt<(string)$payment->occurred_at)throw new FinanceRefusalException('statement_payment_instant_invalid','A reversal cannot precede the settlement it reverses',$scope);
                $amount=(int)($payment->amount_minor??$statement->payable_amount_minor);
                $paymentCurrency=(string)($payment->currency??$statement->currency);
                if($paymentCurrency!==$statementCurrency)throw new FinanceRefusalException('currency_mismatch_for_statement','The payment event currency differs from the statement currency',$scope);
                $method=$prepared['method']!==''?$prepared['method']:(string)($payment->method_code??'other');
                if(!in_array($method,self::METHODS,true))$method='other';
                $accountLabel=$prepared['account_label']!==''?$prepared['account_label']:(string)($payment->account_label??'');
                $isLast=$index===$paymentCount-1;
                $eventUid=Identifier::uid();
                $eventId=$this->statements->insertEvent(array(
                    'statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),
                    'event_uid'=>$eventUid,'command_key_digest'=>$isLast?$digest:null,
                    'event_type'=>'payment_reversed','from_state'=>'paid','to_state'=>$isLast?'reversed':'paid','superseded_by_statement_id'=>null,
                    'reason_code'=>$prepared['reason'],'evidence_channel'=>$prepared['evidence']['channel'],'evidence_reference_digest'=>$prepared['evidence']['digest'],
                    'evidence_at'=>$prepared['evidence']['at'],'occurred_at'=>$reversedAt,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
                    'amount_minor'=>$amount,'currency'=>$statementCurrency,'method_code'=>$method,
                    'account_label'=>$accountLabel!==''?$accountLabel:null,'note'=>$prepared['note']!==''?$prepared['note']:null,
                    'reference_label'=>$prepared['reference_label']!==''?$prepared['reference_label']:null,'reverses_event_id'=>(int)$payment->id,
                ));
                $originalLink=$this->statements->cashLinkForEvent((int)$payment->id);
                if(!$originalLink||(int)$originalLink->cash_transaction_id<1)throw new FinanceRefusalException('statement_cashbook_link_missing','The original payment event has no linked cashbook transaction to reverse',$scope);
                $cashSourceUid='teacher_statement_reversal:'.$eventUid;
                $posted=(new FinanceCashAutomationService())->postTeacherStatementPaymentReversal(array(
                    'source_uid'=>$cashSourceUid,'statement_id'=>$statementId,'currency'=>$statementCurrency,
                    'amount_minor'=>$amount,'original_transaction_id'=>(int)$originalLink->cash_transaction_id,
                    'transaction_date'=>substr($reversedAt,0,10),
                    'description'=>'Reversal of Teacher statement #'.$statementId,
                ));
                $cashTransactionId=(int)($posted['transaction_id']??0);
                if($cashTransactionId<1)throw new FinanceRefusalException('statement_cashbook_posting_failed','The Teacher statement reversal cashbook entry could not be recorded',$scope);
                $this->statements->insertCashLink(array(
                    'uid'=>Identifier::uid(),'statement_id'=>$statementId,'event_id'=>$eventId,'event_type'=>'payment_reversed',
                    'cash_transaction_id'=>$cashTransactionId,'source_uid'=>$cashSourceUid,'leg'=>'reversal',
                    'amount_minor'=>$amount,'currency'=>$statementCurrency,'created_at'=>$now,'created_by'=>$actor,
                ));
                $totalReversed+=$amount;$lastEventId=$eventId;$lastPaymentId=(int)$payment->id;$lastCashTransactionId=$cashTransactionId;$lastEventUid=$eventUid;$lastMethod=$method;$lastAccountLabel=$accountLabel;
            }
            if($this->statements->reversePayment($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The reversal lost its compare-and-swap against the statement state',$scope);
            $this->statements->appendVersion($statementId,$lastEventId,$actor,$now);
            FinanceSupport::audit('finance_statements',$statementId,'reverse_payment',$actor,$digest,$prepared['reason'],$now,null);
            $commandId=$this->statements->insertCommand($command);
            $balancesAfter=FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            return $this->resultShape($statementId,'reversed',$reversedAt,$totalReversed,$statementCurrency,$lastMethod,$lastAccountLabel!==''?$lastAccountLabel:null,$prepared['note']!==''?$prepared['note']:null,$lastEventId,$lastPaymentId,$balancesAfter,false,$commandId)+array('reversal_event_uid'=>$lastEventUid,'cash_transaction_id'=>$lastCashTransactionId);
        });
    }

    /** @return array<string,mixed> */
    private function prepare(array $input):array{
        $now=FinanceSupport::now();
        $reversedAt=trim((string)($input['reversed_at']??$now));
        if(!FinanceRule::utc($reversedAt)||$reversedAt>$now)throw new FinanceRefusalException('statement_payment_instant_invalid','A reversal instant must be a valid past-or-present UTC instant');
        $accountLabel=trim((string)($input['account_label']??''));
        if(strlen($accountLabel)>191)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reversal account label is at most 191 characters');
        $note=trim((string)($input['note']??''));
        if(strlen($note)>190)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reversal note is at most 190 characters');
        $referenceLabel=trim((string)($input['reference_label']??''));
        if(strlen($referenceLabel)>191)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reversal reference label is at most 191 characters');
        $method=trim((string)($input['method_code']??''));
        if($method!==''&&!in_array($method,self::METHODS,true))throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reversal method is one of the declared kinds');
        $reasonInput=array('reason_code'=>(string)($input['reason_code']??$input['reason']??''));
        $reason=FinanceSupport::operatorReason($reasonInput);
        $currency=array_key_exists('currency',$input)&&trim((string)$input['currency'])!==''?strtoupper(trim((string)$input['currency'])):null;
        if($currency!==null&&preg_match('/^[A-Z]{3}$/D',$currency)!==1)throw new FinanceRefusalException('currency_mismatch_for_statement','An explicit ISO-4217 currency is required for a reversal');
        $evidence=FinanceSupport::evidence(array(
            'evidence_channel'=>(string)($input['evidence_channel']??'authenticated_platform'),
            'evidence_reference'=>(string)($input['evidence_reference']??''),
            'evidence_at'=>(string)($input['evidence_at']??$reversedAt),
        ));
        return array('reversed_at'=>$reversedAt,'method'=>$method,'account_label'=>$accountLabel,'note'=>$note,'reference_label'=>$referenceLabel,'reason'=>$reason,'currency'=>$currency,'evidence'=>$evidence);
    }

    /** @param array<string,int> $balances @return array<string,mixed> */
    private function resultShape(int $statementId,string $state,string $reversedAt,int $amountMinor,string $currency,string $method,?string $accountLabel,?string $note,int $eventId,int $paymentEventId,array $balances,bool $idempotent,int $commandId):array{
        $out=array(
            'statement_id'=>$statementId,'state'=>$state,'reversed_at'=>$reversedAt,'amount_minor'=>$amountMinor,'currency'=>$currency,
            'method_code'=>$method,'account_label'=>$accountLabel,'note'=>$note,'event_id'=>$eventId,'reverses_event_id'=>$paymentEventId,
            'outstanding_minor'=>(int)$balances['outstanding_minor'],'credit_minor'=>(int)$balances['credit_minor'],
            'net_paid_minor'=>(int)$balances['net_paid_minor'],'effective_payable_minor'=>(int)$balances['effective_payable_minor'],
            'command_id'=>$commandId,
        );
        if($idempotent)$out['idempotent']=true;
        return $out;
    }
}
