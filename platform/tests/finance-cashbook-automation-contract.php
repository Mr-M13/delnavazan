<?php
$root=dirname(__DIR__);
$read=static fn(string $path):string=>(string)file_get_contents($root.'/'.$path);
$migration=$read('src/Core/Infrastructure/Migration/Migrator.php');
$rule=$read('src/Core/Application/Finance/OperationalCashRule.php');
$service=$read('src/Core/Application/Finance/FinanceCashAutomationService.php');
$posting=$read('src/Core/Application/Finance/FinanceCashPostingRule.php');
$commercial=$read('src/Core/Application/CommercialPaymentService.php');
$intro=$read('src/Core/Application/Finance/Intro/IntroPaymentService.php');
$statement=$read('src/Core/Application/Finance/Statements/TeacherStatementPaymentService.php');
$intake=$read('src/Core/Application/PaymentExecution/PaymentEventIntakeService.php');
$reader=$read('src/Integrations/Payment/Stripe/StripeFeeReader.php');
$readService=$read('src/Core/Application/Finance/Read/FinanceAdminReadService.php');
$controller=$read('src/Admin/Controller/FinanceAdminController.php');
$export=$read('src/Core/Application/Finance/FinanceExportService.php');
$bootstrap=$read('delnavazan-platform.php');
$registry=$read('src/Core/Application/PaymentExecution/PaymentProviderRegistry.php');
$purge=$read('../deployment/qa/purge-test-data-tables.php');
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$contains=static function(string $source,array $needles,string $message)use($assert):void{foreach($needles as$needle)$assert(str_contains($source,$needle),$message.': '.$needle);};

$assert(substr_count($migration,'CREATE TABLE {$p}finance_cash_source_links ' )===1,'Migration 90 must add exactly one source-link table');
$contains($migration,array(
    "'090_finance_cashbook_automation'",'install_finance_cashbook_automation','verify_finance_cashbook_automation_schema',
    'UNIQUE KEY source_leg(source_domain,source_uid,leg)','fee_state','invoice_reference','due_date',
),'Migration 90 must create and verify the idempotent source-link table');
$contains($rule,array(
    "'finance_cash_source_links'",'SOURCE_DOMAINS','SOURCE_TYPES','SOURCE_LEGS','FEE_STATES','function dueDate',
),'The cashbook rule must own the source vocabulary and the future-capable invoice due date');
$contains($service,array(
    'postStudentPayment','postIntroPayment','postTeacherStatementPayment','postKnownPaymentFee',
    'FinanceCashPostingRule::receipt','sourceLink','finance_cash_source_links','recorded_by'=>0,"\$account['id']=(int)\$row->id",
),'The automation service must post idempotent source-linked rows with the real account id and a system actor');
$assert(!str_contains($service,'requireCapability')&&!str_contains($service,'FinanceSupport::actor'),'System posting must not borrow an operator capability or a logged-in actor');
$assert(!preg_match('/\$wpdb->(?:update|delete)\s*\(/',$service),'Automated ledger posting must stay append-only');
$contains($posting,array('public static function receipt','public static function feeLeg','net_minor','fee_state'),'The pure posting rule must own gross/fee/net arithmetic');
$listener=$read('src/Core/Application/Finance/FinanceCashAutomationListener.php');
$contains($commercial,array(
    "'dzn_finance_cash_student_payment'","'commercial:obligation:'",'fee_state','fee_minor',"'dzn_phase_2a2r1_after_settlement'",'PaymentProvenance::isLiveRevenue($providerMode)',
),'Accepted commercial settlement must fire the gross/fee posting hook inside its transaction, and never post test money');
$contains($intro,array("'dzn_finance_cash_intro_payment'","'intro:obligation:'",'fee_state',"'payment_succeeded'",'PaymentProvenance::isLiveRevenue($providerMode)'),'Accepted introductory payment must fire the Australia posting hook and never post test money');
$contains($statement,array("'teacher_statement_payment:'",'postTeacherStatementPayment','statement_cashbook_currency_unsupported','amount_minor',"'TOM'",'insertCashLink'),'A paid TOM Teacher statement payment event must post its own Iran cashbook expense and durable event link');
$contains($service,array('postTeacherStatementPaymentReversal','reverses_transaction_id','statement_cashbook_currency_unsupported','statement_cashbook_posting_failed'),'A statement payment reversal must append its linked Iran cashbook reversal and fail closed');
$contains($listener,array('register','studentPayment','introPayment','teacherStatement','knownFee','manualLink','postStudentPayment','postIntroPayment','postTeacherStatementPayment','postKnownPaymentFee','linkExistingManualEntry'),'The listener must bridge every source hook to the append-only posting service');
$contains($intake,array('PaymentProviderRegistry::hasFeeReader','PaymentProviderRegistry::feeReader','feeContext','recoverKnownPaymentFee',"'dzn_finance_cash_known_fee'",'fee_minor','fee_state'),'Verified intake must attach the provider fee through the neutral registry and recover a late fee without refusing the payment');
$contains($reader,array('balance_transactions/',"'charges/'",'latest_charge.balance_transaction','state'=>'pending','DISPATCH_CALL_TIMEOUT_SECONDS','implements PaymentFeeReader'),'The Stripe fee reader must be bounded, read-only and fail to pending');
$contains($registry,array('registerFeeReader','hasFeeReader','feeReader'),'The Core registry must resolve a provider fee reader without naming a provider SDK');
$contains($bootstrap,array("hasFeeReader( 'stripe' )",'registerFeeReader','StripeFeeReader'),'The production bootstrap must register the Stripe fee reader');
$contains($readService,array('finance_cash_source_links','source_gross_minor','source_fee_minor','source_net_minor','running_balance_minor','invoice_reference','fee_state'),'The ledger read model must expose provenance, fee detail, running balance and invoice metadata');
$contains($controller,array("'Academy ledger'",'source_gross_minor','source_fee_minor','source_net_minor','Invoice / vendor','Export ledger CSV','dzn_cashbook_record'),'The ledger UI must combine source detail with the manual entry form');
$contains($export,array('LEDGER_CAPABILITY','public function ledger','finance_cash_source_links'),'The ledger CSV export must be capability-gated and source-aware');
$assert(str_contains($purge,"'finance_cash_source_links'"),'The new source-link activity table must be classified for the guarded test-data purge');
echo "finance-cashbook-automation-contract: pass\n";
