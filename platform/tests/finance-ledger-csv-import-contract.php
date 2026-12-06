<?php
$root=dirname(__DIR__);
$read=static fn(string $path):string=>(string)file_get_contents($root.'/'.$path);
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};

$service=$read('src/Core/Application/Finance/LedgerCsvImportService.php');
$controller=$read('src/Admin/Controller/FinanceAdminController.php');
$plugin=$read('delnavazan-platform.php');
$runtime=$read('tests/finance-administration-runtime.php');

$assert(str_contains($service,'MAX_ROWS')&&str_contains($service,'MAX_BYTES'),'CSV imports must have bounded row and byte limits');
$assert(str_contains($service,'OperationalCashRule::date')&&str_contains($service,'OperationalCashRule::amount')&&str_contains($service,'OperationalCashRule::dueDate'),'Every imported value must pass the ledger rule parsers');
$assert(str_contains($service,'new OperationalCashLedgerService')&&str_contains($service,"'csv-import:'"),'Imported rows must use the append-only ledger command with a deterministic import key');
$assert(!preg_match('/\$wpdb->(?:insert|update|delete)\s*\(/',$service),'The import service must not write ledger rows directly');
$assert(str_contains($service,"'duplicate_of'")&&str_contains($service,'finance_cash_transactions'),'The preview must detect duplicates against the live ledger');
$assert(str_contains($service,'array_slice')===false,'The importer must report each failed row rather than silently truncating diagnostics');

$assert(str_contains($controller,"'admin_post_dzn_finance_ledger_import'")&&str_contains($controller,"'admin_post_dzn_finance_ledger_import_confirm'"),'The import upload and confirmation actions must be registered');
$assert(str_contains($controller,"check_admin_referer('dzn_finance_ledger_import')")&&str_contains($controller,"check_admin_referer('dzn_finance_ledger_import_confirm')"),'Both import steps must be nonce-checked');
$assert(str_contains($controller,"current_user_can('dzn_manage_cash_ledger')"),'Only a ledger manager may preview or confirm an import');
$assert(str_contains($controller,'set_transient(')&&str_contains($controller,'get_transient('),'The reviewed preview must live in a short-lived, user-bound token');
$assert(str_contains($controller,'ledgerImportPreview')&&str_contains($controller,'ledgerImportForm'),'The Academy ledger must render the upload and preview surfaces');
$assert(str_contains($controller,'Download CSV template'),'The ledger must offer a ready CSV template');
$assert(str_contains($plugin,'FinanceAdminController::register()'),'The Finance controller must remain bootstrapped');
$assert(str_contains($runtime,'LedgerCsvImportService')&&str_contains($runtime,'Re-importing the same rows must skip both as duplicates'),'The runtime gate must prove preview-first import, metadata persistence and duplicate skipping');

echo "finance-ledger-csv-import-contract: pass\n";
