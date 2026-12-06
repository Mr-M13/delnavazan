<?php
require_once dirname(__DIR__).'/src/Core/Application/Finance/OperationalCashRule.php';
require_once dirname(__DIR__).'/src/Core/Application/Finance/LedgerCsvImportService.php';
use Delnavazan\Platform\Core\Application\Finance\LedgerCsvImportService;
use Delnavazan\Platform\Core\Application\Finance\OperationalCashRule;
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$parse=static function(string $csv):array{return LedgerCsvImportService::parse($csv);};

$csv="account,type,date,amount,description,category,counterparty,invoice_reference,due_date,evidence_reference\n"
    ."australia,expense,2025-10-03,60.00,Phone number 1 year,Other,Example Vendor,INV-1,2026-12-31,Receipt\n"
    ."iran,income,2025-11-25,\"98,000,000\",حواله,Lesson fees,Example payer,,,Transfer\n";
$parsed=$parse($csv);
$assert($parsed['errors']===array(),'A well-formed two-account CSV must parse without file errors');
$assert(count($parsed['rows'])===2,'The parser must return every data row');
$assert($parsed['rows'][0]['input']['account_key']==='australia'&&$parsed['rows'][0]['amount_minor']===6000,'AUD rows must become exact cents');
$assert($parsed['rows'][1]['input']['account_key']==='iran'&&$parsed['rows'][1]['amount_minor']===98000000,'TOM rows must become exact whole tomans');
$assert($parsed['rows'][1]['input']['description']==='حواله','Persian descriptions must be preserved');
$assert($parsed['rows'][0]['duplicate_of']===null&&$parsed['rows'][1]['duplicate_of']===null,'Distinct rows must not be marked duplicate');

$aliases=$parse("account_key,kind,transaction_date,amount,details,vendor,invoice,due,evidence\niran,out,2025-11-25,1280000,کلاس سنتور,Tenant,INV-2,2026-01-01,Ref\n");
$assert($aliases['rows'][0]['input']['transaction_kind']==='expense','The parser must accept expense synonyms');
$assert($aliases['rows'][0]['input']['counterparty']==='Tenant','The parser must accept vendor as counterparty');
$assert($aliases['rows'][0]['input']['invoice_reference']==='INV-2','The parser must accept invoice aliases');
$assert($aliases['rows'][0]['input']['due_date']==='2026-01-01','Future invoice due dates must be accepted');

$duplicate=$parse("account,type,date,amount,description\niran,income,2025-11-25,1000,A\niran,income,2025-11-25,1000,A\n");
$assert($duplicate['rows'][1]['duplicate_of']==='row 2','Repeated rows inside one file must be marked duplicate');

$bad=$parse("account,type,date,amount,description,currency\niran,income,2999-01-01,12.5,Future,USD\n");
$assert(count($bad['rows'])===1&&count($bad['rows'][0]['errors'])>=3,'A future date, fractional toman and wrong currency must all be rejected');
$assert(str_contains(implode(' ',$bad['rows'][0]['errors']),'currency'),'A currency mismatch must be reported');

$missing=$parse("account,type,date,amount\niran,income,2025-11-25,1000\n");
$assert($missing['errors']!==array()&&str_contains(implode(' ',$missing['errors']),'description'),'A missing description column must fail the file header');
$assert(str_contains(LedgerCsvImportService::template(),'account,type,date,amount,description'),'The template must show the required columns');
$assert(OperationalCashRule::dueDate('2027-01-01')==='2027-01-01','The ledger rule must keep due dates distinct from posting dates');
echo "ledger-csv-import-unit: pass\n";
