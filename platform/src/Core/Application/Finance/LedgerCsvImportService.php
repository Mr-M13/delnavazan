<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * Preview-first CSV import for the Academy ledger.
 *
 * Parsing and validation are pure. Duplicate detection and commit use WordPress only when the
 * operator has already reviewed the preview; every committed row still goes through
 * OperationalCashLedgerService, so the ledger stays append-only and each row keeps its own
 * idempotency key.
 */
final class LedgerCsvImportService {
    public const MAX_ROWS=500;
    public const MAX_BYTES=2097152;
    public const HEADERS=array('account','type','date','amount','description','category','counterparty','invoice_reference','due_date','evidence_reference','currency');

    /** @return array{rows:list<array<string,mixed>>,errors:list<string>,headers:list<string>} */
    public static function parse(string $csv):array{
        $csv=preg_replace('/^\xEF\xBB\xBF/','',$csv)??$csv;
        $lines=preg_split('/\r\n|\r|\n/',$csv)??array();
        $rows=array();$errors=array();$header=null;$seen=array();$lineNumber=0;
        foreach($lines as$line){
            $lineNumber++;
            if(trim($line)==='')continue;
            $fields=str_getcsv($line,',','"','\\');
            if($header===null){
                $header=array();
                foreach($fields as$index=>$value)$header[$index]=self::headerName((string)$value);
                $missing=array_diff(array('account','type','date','amount','description'),$header);
                if($missing)$errors[]='The CSV header is missing: '.implode(', ',$missing).'.';
                continue;
            }
            if(count($rows)>=self::MAX_ROWS){$errors[]='The file has more than '.self::MAX_ROWS.' data rows. Split it into smaller files.';break;}
            $values=array();
            foreach($header as$index=>$name){if($name==='')continue;$values[$name]=trim((string)($fields[$index]??''));}
            $row=self::row($values,$lineNumber);
            $canonical=self::canonical($row['input']);
            if(isset($seen[$canonical]))$row['duplicate_of']='row '.$seen[$canonical];else$seen[$canonical]=$lineNumber;
            $rows[]=$row;
        }
        if($header===null)$errors[]='The file is empty. Add a header row and at least one entry.';
        elseif(!$rows&&!$errors)$errors[]='The file has a header but no ledger rows.';
        return array('rows'=>$rows,'errors'=>$errors,'headers'=>$header??array());
    }

    /**
     * Revalidate parsed rows and add duplicate markers against the current ledger.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{rows:list<array<string,mixed>>,valid:int,invalid:int,duplicates:int,errors:list<string>}
     */
    public function preview(array $rows):array{
        global $wpdb;
        $table=$wpdb->prefix.'dzn_finance_cash_transactions';
        $seen=array();$valid=0;$invalid=0;$duplicates=0;$errors=array();
        foreach($rows as&$row){
            $row=self::revalidate($row);
            $row['duplicate_of']=null;
            if($row['errors']){$invalid++;continue;}
            $canonical=self::canonical($row['input']);
            if(isset($seen[$canonical])){$row['duplicate_of']='row '.$seen[$canonical];$duplicates++;continue;}
            $seen[$canonical]=(int)($row['line']??0);
            $id=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE account_key=%s AND transaction_date=%s AND transaction_kind=%s AND amount_minor=%d AND description=%s LIMIT 1",
                (string)$row['input']['account_key'],(string)$row['input']['transaction_date'],(string)$row['input']['transaction_kind'],(int)$row['amount_minor'],(string)$row['input']['description']
            ));
            if($id>0){$row['duplicate_of']='ledger #'.$id;$duplicates++;continue;}
            $valid++;
        }
        unset($row);
        if($invalid)$errors[]=$invalid.' row'.($invalid===1?' has':'s have').' an error and will be skipped.';
        if($duplicates)$errors[]=$duplicates.' row'.($duplicates===1?' looks':'s look').' like a duplicate and will be skipped.';
        return array('rows'=>$rows,'valid'=>$valid,'invalid'=>$invalid,'duplicates'=>$duplicates,'errors'=>$errors);
    }

    /**
     * Commit the reviewed rows. Invalid and duplicate rows are skipped rather than guessed.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{recorded:int,already:int,skipped:int,failed:int,errors:list<string>}
     */
    public function commit(array $rows,string $fileHash,string $label):array{
        $preview=$this->preview($rows);
        $service=new OperationalCashLedgerService();
        $recorded=0;$already=0;$skipped=0;$failed=0;$errors=array();
        foreach($preview['rows'] as$row){
            if($row['errors']||$row['duplicate_of']!==null){$skipped++;continue;}
            $input=$row['input'];
            $input['evidence_channel']='staff_record';
            if(trim((string)($input['evidence_reference']??''))==='')$input['evidence_reference']='CSV import '.$label.' row '.$row['line'];
            $key='csv-import:'.hash('sha256',$fileHash.'|'.(int)$row['line'].'|'.self::canonical($input));
            try{
                $result=$service->record($input,$key);
                if($result['idempotent']??false)$already++;else$recorded++;
            }catch(\InvalidArgumentException $error){
                $failed++;$errors[]='Row '.$row['line'].': '.$error->getMessage();
            }catch(\Throwable){
                $failed++;$errors[]='Row '.$row['line'].': the entry was not recorded.';
            }
        }
        return array('recorded'=>$recorded,'already'=>$already,'skipped'=>$skipped,'failed'=>$failed,'errors'=>$errors);
    }

    public static function template():string{
        return "account,type,date,amount,description,category,counterparty,invoice_reference,due_date,evidence_reference\n"
            ."australia,expense,2026-01-15,125.50,Example supplier invoice,Office,Example Vendor,INV-1001,2026-02-01,Receipt or invoice reference\n"
            ."iran,income,2026-01-15,5000000,Example receipt,Lesson fees,Example payer,,,Transfer reference\n";
    }

    /** @return array<string,mixed> */
    private static function row(array $values,int $line):array{
        $input=array(
            'account_key'=>self::accountKey((string)($values['account']??'')),
            'transaction_kind'=>self::kind((string)($values['type']??'')),
            'transaction_date'=>trim((string)($values['date']??'')),
            'amount'=>trim((string)($values['amount']??'')),
            'description'=>trim((string)($values['description']??'')),
            'category'=>trim((string)($values['category']??'')),
            'counterparty'=>trim((string)($values['counterparty']??'')),
            'invoice_reference'=>trim((string)($values['invoice_reference']??'')),
            'due_date'=>trim((string)($values['due_date']??'')),
            'evidence_reference'=>trim((string)($values['evidence_reference']??'')),
            'currency'=>trim((string)($values['currency']??'')),
        );
        $row=array('line'=>$line,'input'=>$input,'errors'=>array(),'amount_minor'=>0,'duplicate_of'=>null);
        return self::revalidate($row);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function revalidate(array $row):array{
        $row['errors']=array();$input=$row['input'];
        $account=(string)($input['account_key']??'');
        if(!isset(OperationalCashRule::ACCOUNTS[$account])){$row['errors'][]='Choose australia or iran.';return $row;}
        $currency=(string)OperationalCashRule::ACCOUNTS[$account]['currency'];
        $kind=(string)($input['transaction_kind']??'');
        if(!in_array($kind,array('income','expense'),true))$row['errors'][]='Choose income or expense.';
        try{$date=OperationalCashRule::date($input['transaction_date']??null);$input['transaction_date']=$date;}catch(\InvalidArgumentException $error){$row['errors'][]='Date: '.$error->getMessage();}
        try{$amount=OperationalCashRule::amount($input['amount']??null,$currency);$row['amount_minor']=$amount;}catch(\InvalidArgumentException $error){$row['errors'][]='Amount: '.$error->getMessage();}
        try{$input['description']=OperationalCashRule::text($input['description']??null,500,'Add a description.');}catch(\InvalidArgumentException $error){$row['errors'][]=$error->getMessage();}
        try{$input['category']=OperationalCashRule::optionalText($input['category']??null,100);}catch(\InvalidArgumentException $error){$row['errors'][]='Category: '.$error->getMessage();}
        try{$input['counterparty']=OperationalCashRule::optionalText($input['counterparty']??null,191);}catch(\InvalidArgumentException $error){$row['errors'][]='Vendor / payer: '.$error->getMessage();}
        try{$input['invoice_reference']=OperationalCashRule::optionalText($input['invoice_reference']??null,191);}catch(\InvalidArgumentException $error){$row['errors'][]='Invoice reference: '.$error->getMessage();}
        try{$input['due_date']=OperationalCashRule::dueDate($input['due_date']??null);}catch(\InvalidArgumentException $error){$row['errors'][]='Due date: '.$error->getMessage();}
        try{$input['evidence_reference']=OperationalCashRule::optionalText($input['evidence_reference']??null,191);}catch(\InvalidArgumentException $error){$row['errors'][]='Evidence reference: '.$error->getMessage();}
        $declared=strtoupper(trim((string)($input['currency']??'')));
        if($declared!==''&&$declared!==$currency)$row['errors'][]='The currency must match the account ('.$currency.').';
        unset($input['currency']);
        $row['input']=$input;
        return $row;
    }

    private static function accountKey(string $value):string{
        $value=strtolower(trim($value));
        return match($value){'australia','australian','aud'=>'australia','iran','iranian','toman','tom'=>'iran',default=>$value};
    }

    private static function kind(string $value):string{
        $value=strtolower(trim($value));$value=str_replace(array(' ','-'),'_',$value);
        return match($value){'income','in','money_in','received','receipt','credit'=>'income','expense','out','money_out','paid','payment','debit'=>'expense',default=>$value};
    }

    private static function headerName(string $value):string{
        $value=strtolower(trim($value));$value=str_replace(array(' ','-'),'_',$value);
        return match($value){'account_key'=>'account','transaction_kind'=>'type','kind'=>'type','transaction_date'=>'date','details'=>'description','vendor'=>'counterparty','payer'=>'counterparty','invoice'=>'invoice_reference','invoice_number'=>'invoice_reference','due'=>'due_date','evidence'=>'evidence_reference',default=>$value};
    }

    /** @param array<string,mixed> $input */
    private static function canonical(array $input):string{
        return strtolower(implode('|',array(
            (string)($input['account_key']??''),(string)($input['transaction_kind']??''),(string)($input['transaction_date']??''),
            (string)($input['amount']??''),(string)($input['description']??''),(string)($input['invoice_reference']??''),
        )));
    }
}
