<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Infrastructure\Repository\OperationalCashRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * System-originated cashbook postings.
 *
 * This service deliberately does not require a staff capability or a logged-in actor: it is called
 * from payment, introduction and statement workflows that already own their own authority checks.
 * It never rewrites or deletes a ledger row; each posting appends its transaction(s) plus source links
 * whose unique keys make replay idempotent. Callers must already be inside a database transaction so
 * the source event and its cashbook entry commit or roll back together.
 */
final class FinanceCashAutomationService {
    private OperationalCashRepository $repository;

    public function __construct(?OperationalCashRepository $repository=null){$this->repository=$repository??new OperationalCashRepository();}

    /** Post one Stripe or manual student payment into the Australia account. */
    public function postStudentPayment(array $payment):array{
        return $this->postReceipt('commercial','student_payment',$payment,array('account_key'=>'australia','currency'=>'AUD'));
    }

    /** Post one paid introductory lesson into the Australia account. */
    public function postIntroPayment(array $payment):array{
        return $this->postReceipt('intro_payment','intro_payment',$payment,array('account_key'=>'australia','currency'=>'AUD'));
    }

    /**
     * Post one Teacher statement payment event as an Iran-account TOM expense.
     *
     * FIN-014: the cashbook identity is the payment event, never a statement-level key, so later
     * partial payments are distinct entries. A replay converges through the source-link unique key.
     * Non-TOM statements fail closed and never convert or silently skip the cashbook posting.
     */
    public function postTeacherStatementPayment(array $payment):array{
        $currency=strtoupper(trim((string)($payment['currency']??'TOM')));
        if($currency!=='TOM')throw new FinanceRefusalException('statement_cashbook_currency_unsupported','Teacher statement cashbook entries are TOM on the Iran account only',array('statement_id'=>(int)($payment['statement_id']??0)));
        $uid=trim((string)($payment['source_uid']??''));
        if($uid==='')throw new FinanceRefusalException('statement_cashbook_posting_failed','A Teacher statement payment needs its event cashbook identity',array('statement_id'=>(int)($payment['statement_id']??0)));
        try{
            $amount=$this->positive($payment['gross_minor']??$payment['amount_minor']??0,'Teacher statement amount');
            return $this->postExpense('teacher_statement','teacher_statement',array(
                'source_uid'=>$uid,
                'account_key'=>'iran',
                'currency'=>'TOM',
                'amount_minor'=>$amount,
                'transaction_date'=>$payment['transaction_date']??$payment['paid_at']??null,
                'description'=>$payment['description']??'Teacher statement payment',
                'category'=>$payment['category']??'Teacher statements',
                'counterparty'=>$payment['counterparty']??null,
                'invoice_reference'=>$payment['invoice_reference']??null,
                'due_date'=>$payment['due_date']??null,
            ));
        }catch(FinanceRefusalException $error){
            throw $error;
        }catch(\Throwable $error){
            throw new FinanceRefusalException('statement_cashbook_posting_failed','The Teacher statement cashbook posting failed and the payment was rolled back',array('statement_id'=>(int)($payment['statement_id']??0)),$error);
        }
    }

    /**
     * Append the mandatory reversing cashbook entry for one reversed Teacher statement payment event.
     *
     * The original expense stays immutable; the reversal transaction references it through
     * `reverses_transaction_id`, which the existing cashbook verifier and balance reads already own.
     */
    public function postTeacherStatementPaymentReversal(array $reversal):array{
        $currency=strtoupper(trim((string)($reversal['currency']??'TOM')));
        if($currency!=='TOM')throw new FinanceRefusalException('statement_cashbook_currency_unsupported','Teacher statement cashbook entries are TOM on the Iran account only',array('statement_id'=>(int)($reversal['statement_id']??0)));
        $sourceUid=trim((string)($reversal['source_uid']??''));
        if($sourceUid==='')throw new FinanceRefusalException('statement_cashbook_posting_failed','A Teacher statement reversal needs its event cashbook identity',array('statement_id'=>(int)($reversal['statement_id']??0)));
        $originalId=(int)($reversal['original_transaction_id']??0);
        if($originalId<1)throw new FinanceRefusalException('statement_cashbook_link_missing','The original Teacher statement payment cashbook entry is missing',array('statement_id'=>(int)($reversal['statement_id']??0)));
        try{
            global $wpdb;
            $wpdb->last_error='';
            $original=$this->repository->byId($originalId);
            if($wpdb->last_error!=='')throw new FinanceRefusalException('statement_cashbook_posting_failed','The original Teacher statement payment cashbook entry could not be read',array('statement_id'=>(int)($reversal['statement_id']??0)));
            if(!$original)throw new FinanceRefusalException('statement_cashbook_link_missing','The original Teacher statement payment cashbook entry is missing',array('statement_id'=>(int)($reversal['statement_id']??0)));
            if((string)$original->account_key!=='iran'||(string)$original->currency!=='TOM'||(string)$original->transaction_kind!=='expense'||$original->transfer_id!==null)throw new FinanceRefusalException('statement_cashbook_posting_failed','The original Teacher statement cashbook entry is not an Iran TOM expense',array('statement_id'=>(int)($reversal['statement_id']??0)));
            $amount=$this->positive($reversal['amount_minor']??0,'Teacher statement reversal amount');
            if($amount!==(int)$original->amount_minor)throw new FinanceRefusalException('statement_cashbook_posting_failed','The reversal amount must equal the original Teacher statement cashbook entry',array('statement_id'=>(int)($reversal['statement_id']??0)));
            if($this->repository->isReversed($originalId))throw new FinanceRefusalException('statement_cashbook_posting_failed','The original Teacher statement cashbook entry is already reversed',array('statement_id'=>(int)($reversal['statement_id']??0)));
            $account=OperationalCashRule::account('iran');
            $row=$this->repository->account('iran',true);
            if(!$row)throw new FinanceRefusalException('statement_cashbook_posting_failed','The Iran cashbook account is not installed',array('statement_id'=>(int)($reversal['statement_id']??0)));
            $account['id']=(int)$row->id;
            $date=$this->transactionDate($reversal['transaction_date']??null);
            $now=gmdate('Y-m-d H:i:s');
            $description=trim((string)($reversal['description']??('Reversal of Teacher statement payment transaction #'.$originalId)));
            $transactionId=$this->repository->insert('finance_cash_transactions',array(
                'uid'=>Identifier::uid(),
                'account_id'=>(int)$account['id'],
                'account_key'=>$account['key'],
                'currency'=>$account['currency'],
                'transaction_date'=>$date,
                'transaction_kind'=>'reversal',
                'direction'=>-(int)$original->direction,
                'amount_minor'=>$amount,
                'category'=>$original->category===null?null:OperationalCashRule::optionalText($original->category,100),
                'description'=>OperationalCashRule::text($description,500,'Describe the payment reversal in 500 characters or fewer'),
                'transfer_id'=>null,
                'transfer_leg'=>null,
                'opening_slot'=>null,
                'reverses_transaction_id'=>$originalId,
                'reason_code'=>'data_entry_correction',
                'evidence_channel'=>'document_reference',
                'evidence_reference'=>OperationalCashRule::optionalText($sourceUid,191),
                'evidence_reference_digest'=>FinanceIdempotency::evidence($sourceUid),
                'evidence_at'=>$now,
                'recorded_at'=>$now,
                'recorded_by'=>0,
                'rule_version'=>OperationalCashRule::RULE_VERSION,
                'created_at'=>$now,
                'created_by'=>0,
            ));
            return array('state'=>'recorded','transaction_id'=>$transactionId,'reversed_transaction_id'=>$originalId);
        }catch(FinanceRefusalException $error){
            throw $error;
        }catch(\Throwable $error){
            throw new FinanceRefusalException('statement_cashbook_posting_failed','The Teacher statement reversal cashbook posting failed and the reversal was rolled back',array('statement_id'=>(int)($reversal['statement_id']??0)),$error);
        }
    }

    /** Post a manually entered invoice or payment in either operating account. */
    public function postManualEntry(array $entry):array{
        $kind=(string)($entry['kind']??$entry['transaction_kind']??'');
        if(!in_array($kind,array('income','expense'),true))throw new \InvalidArgumentException('Choose money in or money out');
        $sourceUid=(string)($entry['source_uid']??'');
        if($sourceUid==='')throw new \InvalidArgumentException('A manual ledger entry needs a command identity');
        if($kind==='income'){
            return $this->postReceipt('manual','manual_entry',array(
                'source_uid'=>$sourceUid,
                'account_key'=>$entry['account_key']??'australia',
                'currency'=>$entry['currency']??null,
                'gross_minor'=>$entry['amount_minor']??0,
                'fee_minor'=>0,
                'fee_state'=>'known',
                'transaction_date'=>$entry['transaction_date']??null,
                'description'=>$entry['description']??'Manual payment received',
                'category'=>$entry['category']??null,
                'counterparty'=>$entry['counterparty']??null,
                'invoice_reference'=>$entry['invoice_reference']??null,
                'due_date'=>$entry['due_date']??null,
            ),array());
        }
        return $this->postExpense('manual','manual_entry',array(
            'source_uid'=>$sourceUid,
            'account_key'=>$entry['account_key']??'australia',
            'currency'=>$entry['currency']??null,
            'amount_minor'=>$entry['amount_minor']??0,
            'transaction_date'=>$entry['transaction_date']??null,
            'description'=>$entry['description']??'Manual payment made',
            'category'=>$entry['category']??null,
            'counterparty'=>$entry['counterparty']??null,
            'invoice_reference'=>$entry['invoice_reference']??null,
            'due_date'=>$entry['due_date']??null,
        ));
    }

    /** Attach source metadata to a transaction already posted by the manual cashbook command. */
    public function linkExistingManualEntry(int $transactionId,array $entry):void{
        $sourceUid=(string)($entry['source_uid']??'');
        if($sourceUid==='')return;
        if($this->repository->sourceLink('manual',$sourceUid,'payment'))return;
        $amount=$this->positive($entry['amount_minor']??0,'Manual amount');
        $this->insertLink('manual','manual_entry',$sourceUid,'payment',$transactionId,$amount,0,$amount,'known',$entry['counterparty']??null,$entry['invoice_reference']??null,$entry['due_date']??null);
    }

    /**
     * Add a Stripe fee leg that was not available when the payment itself was posted.
     * The original payment link is left untouched; the fee leg is the durable evidence that the
     * amount is now known.
     */
    public function postKnownPaymentFee(array $payment):array{
        $sourceUid=(string)($payment['source_uid']??'');
        $fee=$this->positive($payment['fee_minor']??0,'Payment fee');
        if($sourceUid==='')throw new \InvalidArgumentException('A fee posting needs its payment identity');
        $domain=(string)($payment['source_domain']??'commercial');
        $paymentLink=$this->repository->sourceLink($domain,$sourceUid,'payment');
        if(!$paymentLink)throw new \RuntimeException('The payment must be posted before its fee');
        $feeLink=$this->repository->sourceLink($domain,$sourceUid,'fee');
        if($feeLink)return array('state'=>'already_recorded','transaction_id'=>(int)$feeLink->transaction_id,'fee_transaction_id'=>(int)$feeLink->transaction_id);
        $account=OperationalCashRule::account('australia');
        $row=$this->repository->account($account['key'],true);
        if(!$row)throw new \RuntimeException('Cashbook account is not installed');
        $account['id']=(int)$row->id;
        $date=$this->transactionDate($payment['transaction_date']??null);
        $description=trim((string)($payment['description']??'Payment processing fee'));
        $feePosting=FinanceCashPostingRule::feeLeg($fee);
        $feeId=$this->insertTransaction($account,'expense',$feePosting['fee_minor'],$date,$description,'Payment fees',$sourceUid);
        $this->insertLink($domain,(string)$paymentLink->source_type,$sourceUid,'fee',$feeId,$feePosting['gross_minor'],$feePosting['fee_minor'],$feePosting['net_minor'],$feePosting['fee_state'],null,null,null);
        return array('state'=>'recorded','transaction_id'=>(int)$paymentLink->transaction_id,'fee_transaction_id'=>$feeId);
    }

    private function postReceipt(string $domain,string $type,array $payment,array $defaults):array{
        $accountKey=(string)($payment['account_key']??$defaults['account_key']??'australia');
        $account=OperationalCashRule::account($accountKey);
        $currency=strtoupper((string)($payment['currency']??$defaults['currency']??$account['currency']));
        if($currency!==$account['currency'])throw new \InvalidArgumentException('The payment currency does not match its cash account');
        $sourceUid=(string)($payment['source_uid']??'');
        if($sourceUid==='')throw new \InvalidArgumentException('A payment posting needs a source identity');
        $gross=$this->positive($payment['gross_minor']??$payment['amount_minor']??0,'Payment amount');
        $feeState=(string)($payment['fee_state']??(array_key_exists('fee_minor',$payment)&&$payment['fee_minor']!==null?'known':'pending'));
        $feeInput=$feeState==='known'?$this->nonNegative($payment['fee_minor']??0,'Payment fee'):null;
        $posting=FinanceCashPostingRule::receipt($gross,$feeInput,$feeState);
        $fee=$posting['fee_minor'];
        $existing=$this->repository->sourceLink($domain,$sourceUid,'payment');
        if($existing)return array('state'=>'already_recorded','transaction_id'=>(int)$existing->transaction_id,'fee_transaction_id'=>null);
        $row=$this->repository->account($accountKey,true);
        if(!$row)throw new \RuntimeException('Cashbook account is not installed');
        $account['id']=(int)$row->id;
        $date=$this->transactionDate($payment['transaction_date']??null);
        $description=trim((string)($payment['description']??'Student payment received'));
        $category=$payment['category']??'Student payments';
        $paymentId=$this->insertTransaction($account,'income',$gross,$date,$description,$category,$sourceUid);
        $this->insertLink($domain,$type,$sourceUid,'payment',$paymentId,$posting['gross_minor'],$posting['fee_minor'],$posting['net_minor'],$posting['fee_state'],$payment['counterparty']??null,$payment['invoice_reference']??null,$payment['due_date']??null);
        $feeId=null;
        if($fee!==null&&$fee>0){
            $feePosting=FinanceCashPostingRule::feeLeg($fee);
            $feeId=$this->insertTransaction($account,'expense',$feePosting['fee_minor'],$date,trim((string)($payment['fee_description']??'Payment processing fee')),'Payment fees',$sourceUid);
            $this->insertLink($domain,$type,$sourceUid,'fee',$feeId,$feePosting['gross_minor'],$feePosting['fee_minor'],$feePosting['net_minor'],$feePosting['fee_state'],null,null,null);
        }
        return array('state'=>'recorded','transaction_id'=>$paymentId,'fee_transaction_id'=>$feeId);
    }

    private function postExpense(string $domain,string $type,array $entry):array{
        $accountKey=(string)($entry['account_key']??'australia');
        $account=OperationalCashRule::account($accountKey);
        $currency=strtoupper((string)($entry['currency']??$account['currency']));
        if($currency!==$account['currency'])throw new \InvalidArgumentException('The payment currency does not match its cash account');
        $sourceUid=(string)($entry['source_uid']??'');
        if($sourceUid==='')throw new \InvalidArgumentException('A payment posting needs a source identity');
        $amount=$this->positive($entry['amount_minor']??$entry['gross_minor']??0,'Payment amount');
        $existing=$this->repository->sourceLink($domain,$sourceUid,'payment');
        if($existing)return array('state'=>'already_recorded','transaction_id'=>(int)$existing->transaction_id);
        $row=$this->repository->account($accountKey,true);
        if(!$row)throw new \RuntimeException('Cashbook account is not installed');
        $account['id']=(int)$row->id;
        $date=$this->transactionDate($entry['transaction_date']??null);
        $description=trim((string)($entry['description']??'Payment made'));
        $transactionId=$this->insertTransaction($account,'expense',$amount,$date,$description,$entry['category']??null,$sourceUid);
        $this->insertLink($domain,$type,$sourceUid,'payment',$transactionId,$amount,0,$amount,'known',$entry['counterparty']??null,$entry['invoice_reference']??null,$entry['due_date']??null);
        return array('state'=>'recorded','transaction_id'=>$transactionId);
    }

    private function insertTransaction(array $account,string $kind,int $amount,string $date,string $description,?string $category,string $evidenceReference):int{
        $now=gmdate('Y-m-d H:i:s');
        return $this->repository->insert('finance_cash_transactions',array(
            'uid'=>Identifier::uid(),
            'account_id'=>(int)$account['id'],
            'account_key'=>$account['key'],
            'currency'=>$account['currency'],
            'transaction_date'=>$date,
            'transaction_kind'=>$kind,
            'direction'=>$kind==='expense'?-1:1,
            'amount_minor'=>$amount,
            'category'=>$category===null?null:OperationalCashRule::optionalText($category,100),
            'description'=>OperationalCashRule::text($description,500,'Describe the payment in 500 characters or fewer'),
            'transfer_id'=>null,
            'transfer_leg'=>null,
            'opening_slot'=>null,
            'reverses_transaction_id'=>null,
            'reason_code'=>null,
            'evidence_channel'=>'document_reference',
            'evidence_reference'=>OperationalCashRule::optionalText($evidenceReference,191),
            'evidence_reference_digest'=>FinanceIdempotency::evidence($evidenceReference),
            'evidence_at'=>$now,
            'recorded_at'=>$now,
            'recorded_by'=>0,
            'rule_version'=>OperationalCashRule::RULE_VERSION,
            'created_at'=>$now,
            'created_by'=>0,
        ));
    }

    private function insertLink(string $domain,string $type,string $sourceUid,string $leg,int $transactionId,int $gross,?int $fee,int $net,string $feeState,?string $counterparty,?string $invoiceReference,?string $dueDate):void{
        $this->repository->insert('finance_cash_source_links',array(
            'uid'=>Identifier::uid(),
            'source_domain'=>$domain,
            'source_type'=>$type,
            'source_uid'=>$sourceUid,
            'leg'=>$leg,
            'transaction_id'=>$transactionId,
            'gross_minor'=>$gross,
            'fee_minor'=>$fee,
            'net_minor'=>$net,
            'fee_state'=>$feeState,
            'counterparty'=>$counterparty===null?null:OperationalCashRule::optionalText($counterparty,191),
            'invoice_reference'=>$invoiceReference===null?null:OperationalCashRule::optionalText($invoiceReference,191),
            'due_date'=>OperationalCashRule::dueDate($dueDate),
            'created_at'=>gmdate('Y-m-d H:i:s'),
            'created_by'=>0,
        ));
    }

    private function transactionDate(mixed $value):string{
        $date=is_scalar($value)?trim((string)$value):'';
        if($date==='')$date=gmdate('Y-m-d');
        if(strlen($date)>10)$date=substr($date,0,10);
        if($date>gmdate('Y-m-d'))$date=gmdate('Y-m-d');
        return OperationalCashRule::date($date);
    }

    private function positive(mixed $value,string $message):int{
        $amount=$this->nonNegative($value,$message);
        if($amount<1)throw new \InvalidArgumentException($message.' must be greater than zero');
        return $amount;
    }

    private function nonNegative(mixed $value,string $message):int{
        if(is_int($value)){
            if($value<0)throw new \InvalidArgumentException($message.' must be a whole non-negative amount');
            return $value;
        }
        if(is_string($value)){
            $value=trim($value);
            $amount=filter_var($value,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>0)));
            if($amount===false)throw new \InvalidArgumentException($message.' must be a whole non-negative amount');
            return $amount;
        }
        if(is_float($value)&&is_finite($value)&&$value>=0&&floor($value)===$value&&$value<=PHP_INT_MAX)return (int)$value;
        throw new \InvalidArgumentException($message.' must be a whole non-negative amount');
    }
}
