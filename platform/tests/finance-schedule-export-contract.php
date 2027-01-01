<?php
/** Source/unit contract for monthly draft scheduling and read-only finance exports. */
$root = dirname(__DIR__);
require_once $root . '/src/Core/Application/Finance/FinanceExportService.php';
require_once $root . '/src/Core/Application/PaymentProvenance.php';
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': ' . $needle);
};
$schedule = $read('src/Core/Application/Finance/Statements/TeacherStatementScheduleService.php');
$controller = $read('src/Admin/Controller/FinanceAdminController.php');
$export = $read('src/Core/Application/Finance/FinanceExportService.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$plugin = $read('delnavazan-platform.php');

$contains($schedule, array('OPTION_ENABLED', "get_option(self::OPTION_ENABLED, '0')", 'previous completed Persian', 'PersianCalendar', 'draft_only', 'runPreviousMonth', 'runPersianMonth', 'run_key', 'already_completed', 'already_running', 'lease_expires_at', 'ACTOR_OPTION'), 'Monthly scheduling must be default-off, Persian-month, draft-only, durable and retryable');
$assert(!str_contains($schedule, "'issue' => '1'") && !str_contains($schedule, "'email' => '1'"), 'Scheduled runs must never issue or email automatically');
$contains($migration, array('062_statement_batch_runs', 'finance_statement_batch_runs', 'run_key'), 'Schema 062 must persist batch-run history');
$contains($controller, array('handleStatementSchedule', 'handleExport', 'dzn_finance_statement_schedule', 'dzn_finance_export', 'Draft previous month now', 'Export payments CSV', 'Export refunds CSV', 'Export statements CSV', 'statement_schedule_readiness_blocked', 'Readiness:', 'Enable monthly scheduling'), 'Finance must expose guarded schedule, readiness and export actions');
$contains($schedule, array('function readiness', 'open_blocking_finance_exceptions', 'previous_period_not_ready', 'actor_manage_capability_missing', 'actor_view_capability_missing', 'readiness_blocked', 'statement_schedule_readiness_blocked'), 'Monthly scheduling must enforce the read-only readiness gate on enable and automatic runs');
$contains($export, array('PAYMENTS_CAPABILITY', 'REFUNDS_CAPABILITY', 'STATEMENTS_CAPABILITY', 'csvRow', 'fputcsv', 'settlement_uid', 'refund_review_id', 'statement_uid', 'preg_match(\'/^[=+\\-@]/\''), 'Exports must be capability-gated, stable and CSV-injection safe');
$assert(!preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $export), 'Exports must never write financial state');

$row = \Delnavazan\Platform\Core\Application\Finance\FinanceExportService::csvRow(array('=cmd', 'a,b', '"quote"', 'plain'));
$assert(str_starts_with($row, "\"'=cmd\"") || str_contains($row, "'=cmd"), 'CSV must neutralise formula-looking cells');
$assert(str_contains($row, '"a,b"') && str_contains($row, '"""quote"""'), 'CSV must quote delimiters and quotes');
$assert(str_contains($plugin, 'TeacherStatementScheduleService::register'), 'The monthly schedule worker must be registered at bootstrap');

// Provenance is a controlled value, and only real (non-test, proven) money may enter a live total.
$provenance = \Delnavazan\Platform\Core\Application\PaymentProvenance::class;
$assert($provenance::providerMode('test') === 'test' && $provenance::providerMode('LIVE') === 'live', 'A provider fact must prove test or live mode explicitly');
$assert($provenance::isLiveRevenue('live') && $provenance::isLiveRevenue('manual') && $provenance::isLiveRevenue('platform'), 'Live, manual and zero-value platform facts are real revenue');
$assert(!$provenance::isLiveRevenue('test') && !$provenance::isLiveRevenue('unknown'), 'Test and unproven provenance must never be live revenue');
$rejectedMode = false;
try { $provenance::providerMode(''); } catch (InvalidArgumentException $error) { $rejectedMode = $error->getMessage() === 'Controlled provider mode required'; }
$assert($rejectedMode, 'An unproven provider mode must fail closed');
$assert(str_contains($export, 'settlement.provider_mode') && str_contains($export, "'provider_mode'"), 'The payments export must expose every settlement provenance');

echo "finance-schedule-export-contract: OK\n";
