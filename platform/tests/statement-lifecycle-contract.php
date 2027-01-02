<?php
/**
 * FIN-014 / ORP-REM-056 source contract: partial payments, adjustments, controlled reopen,
 * immutable statement versions, per-event TOM cashbook linkage and fail-closed cashbook reversal.
 */
$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $file = $root . '/' . $path;
    if (!is_file($file)) throw new RuntimeException('Missing required file: ' . $path);
    return (string) file_get_contents($file);
};
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': missing ' . $needle);
};
$plugin = $read('delnavazan-platform.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$rule = $read('src/Core/Application/Finance/FinanceRule.php');
$repo = $read('src/Core/Infrastructure/Repository/FinanceStatementRepository.php');
$integrity = $read('src/Core/Application/Finance/Integrity/FinanceStatementIntegrity.php');
$ledger = $read('src/Core/Application/Finance/Integrity/FinanceStatementLedger.php');
$payment = $read('src/Core/Application/Finance/Statements/TeacherStatementPaymentService.php');
$reversal = $read('src/Core/Application/Finance/Statements/TeacherStatementReversalService.php');
$lifecycle = $read('src/Core/Application/Finance/Statements/TeacherStatementLifecycleService.php');
$statementService = $read('src/Core/Application/Finance/TeacherStatementService.php');
$cash = $read('src/Core/Application/Finance/FinanceCashAutomationService.php');
$readService = $read('src/Core/Application/Finance/Read/TeacherStatementReadService.php');
$summary = $read('src/Core/Application/Finance/Read/TeacherFinanceSummaryReadService.php');
$controller = $read('src/Admin/Controller/FinanceAdminController.php');
$purge = $read('../deployment/qa/purge-test-data-tables.php');
$reset = $read('src/Core/Application/StudentAccountResetService.php');

$assert(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '69'"), 'Schema 69 must be published after deployed Schema 68');
$contains($migration, array(
    "'106_statement_lifecycle_authority'", 'install_statement_lifecycle_authority', 'verify_statement_lifecycle_authority_schema',
    'finance_statement_versions', 'finance_statement_event_cash_links',
    'UNIQUE KEY statement_version(statement_id,version_number)', 'UNIQUE KEY event_id(event_id)', 'UNIQUE KEY source_uid(source_uid)',
    'UNIQUE KEY reverses_event_unique (reverses_event_id)', 'command_key_digest_unique',
    'event_uid', 'adjustment_type', 'adjustment_effective_date', 'reference_label',
    "\$required[] = '106_statement_lifecycle_authority';",
    "in_array( '106_statement_lifecycle_authority', \$completed, true )",
    "if(!in_array('106_statement_lifecycle_authority',\$done,true))",
    'self::verify_statement_lifecycle_authority_schema();',
), 'Migration 106 / Schema 69 must add immutable versions, event cash links, safe event fields and verification wiring');
$assert(!str_contains($migration, '107_'), 'FIN-014 must not introduce a migration beyond Schema 69 / migration 106');

$contains($rule, array(
    "STATEMENT_STATES=array('draft','issued','paid','reversed','superseded','withdrawn')",
    "STATEMENT_ADJUSTMENT_TYPES=array('debit','credit')",
    'statement_reopened', 'adjustment_recorded', 'record_adjustment', 'reopen', 'regenerate_draft',
    "'record_payment'=>'recorded'", "'reverse_payment'=>'recorded'",
    "'finance_statement_versions'", "'finance_statement_event_cash_links'",
    'statement_reopen_conflict', 'statement_adjustment_exceeds_effective_payable',
    'statement_cashbook_currency_unsupported', 'statement_cashbook_posting_failed',
), 'FinanceRule must declare FIN-014 states/events/commands/tables and fail-closed refusals');
$assert(!str_contains($rule, 'credit_applied') && !str_contains($rule, 'credit_refunded'), 'Credit application and credit refund are out of FIN-014 scope');
$assert(str_contains($rule, "STATEMENT_VERSION_DIGEST_FIELDS=array('statement_id','version_number','state','currency','payable_amount_minor','adjustments_net_minor','net_paid_minor','effective_payable_minor','outstanding_minor','credit_minor','line_count','lines_digest','derivation_digest','source_version_id','event_id','issued_at')"), 'Immutable version digest fields must be declared');

$contains($ledger, array('max(0,$payable+$adjustments)','$outstanding=max(0,$effective-$netPaid)','$credit=max(0,$netPaid-$effective)','versionDigest','assertEvents'), 'Pure ledger must compute payable/adjustment/paid/outstanding/credit and version digests');
$contains($repo, array('function appendVersion', 'function insertCashLink', 'function cashLinkForEvent', 'function eventForCommand', 'function unreversedPaymentEvents', 'function markIssuedFromPaid', 'function reopenIssued', 'function supersedeReopened', 'version_digest'), 'Statement repository must persist immutable versions, event links and controlled lifecycle transitions');
$contains($integrity, array('function assertLifecycle', 'FinanceStatementLedger::assertEvents', 'FinanceStatementLedger::versionDigestMatches', 'version_number'), 'Statement integrity must prove lifecycle balances and immutable version chain');

$contains($payment, array(
    'TeacherStatementDisbursementAuthority::requireDisbursement()', 'FinanceStatementIntegrity::assertTotals', 'FinanceStatementIntegrity::assertLifecycle',
    "event_type'=>'payment_recorded'", "'from_state'=>'issued'", '$targetState=$outstandingAfter===0?\'paid\':\'issued\'',
    'currency_mismatch_for_statement', 'statement_cashbook_currency_unsupported',
    'teacher_statement_payment:', 'postTeacherStatementPayment', 'insertCashLink', "'leg'=>'payment'",
    'markPaid', 'appendVersion', 'command_replay_conflict', 'idempotent', 'legacyPayload',
), 'Payment service must support partial/full payments, exact currency, per-event TOM cashbook link, versioning and replay');
$assert(!preg_match('/wpdb->(?:update|delete)\s*\(/', $payment), 'Payment service must never rewrite or delete historical events directly');
$assert(str_contains($payment, 'finance_statement_commands') && str_contains($payment, 'FinanceRule::commandSuccessState(\'record_payment\')'), 'Payment command must use the existing statement command ledger');

$contains($reversal, array(
    'TeacherStatementDisbursementAuthority::requireDisbursement()', 'function reverseEvent', 'function reverse',
    'FinanceStatementIntegrity::assertLifecycle', 'reverses_event_id', 'reversalForPayment',
    'markIssuedFromPaid', 'reversePayment', 'statement_cashbook_link_missing', 'hasAdjustmentEvents', 'reversalGroupTotal', 'legacyPayload',
    'teacher_statement_reversal:', 'postTeacherStatementPaymentReversal', 'insertCashLink', "'leg'=>'reversal'",
), 'Reversal service must reverse exact payment events, link a mandatory reversing TOM cashbook entry and move paid→issued when liability returns');
$assert(str_contains($reversal, "state!=='paid'"), 'Whole-statement terminal reversal must remain restricted from non-paid states');

$contains($lifecycle, array(
    'function recordAdjustment', 'function reopen', 'FinanceSupport::requireCapability(\'dzn_manage_finance_statements\')',
    "FinanceRule::STATEMENT_ADJUSTMENT_TYPES", "'statement_adjustment_exceeds_effective_payable'",
    "'event_type'=>'adjustment_recorded'", "'adjustment_effective_date'", "'reference_label'",
    "'statement_reopened'", "hasPaymentEvents", "hasAdjustmentEvents", "reopenIssued", 'appendVersion',
    "'to_state'=>'draft'", "markIssuedFromPaid", "markPaid",
), 'Lifecycle service must record audited signed adjustments and controlled unpaid reopening with immutable version evidence');
$contains($statementService, array('assertLifecycle', 'appendVersion', 'supersedeReopened', 'function regenerateDraft', "'statement_reopened'", 'hasPaymentEvents', 'hasAdjustmentEvents'), 'Statement issue/withdraw/supersede/regeneration must preserve version lineage and refuse superseding paid/adjusted statements');
$assert(!str_contains($statementService, "'credit_applied'") && !str_contains($statementService, "'credit_refunded'"), 'No credit application/refund authority may be introduced');

$contains($cash, array(
    'postTeacherStatementPayment', 'postTeacherStatementPaymentReversal',
    'statement_cashbook_currency_unsupported', "if(\$currency!=='TOM')",
    "'transaction_kind'=>'reversal'", "'reverses_transaction_id'=>\$originalId",
    "'direction'=>-(int)\$original->direction", 'statement_cashbook_posting_failed',
), 'Cashbook automation must post one TOM event expense, a linked reversal entry and fail closed on non-TOM or cashbook errors');
$assert(!preg_match('/\$wpdb->(?:update|delete)\s*\(/', $cash) && !preg_match('/->(?:update|delete)\s*\(/', $cash), 'Cashbook automation must stay append-only');

$contains($readService, array('effective_payable_minor', 'outstanding_minor', 'credit_minor', 'payment_events', 'adjustments', 'versions', "'partially_paid'"), 'Teacher statement read must expose partial balances, events, adjustments and immutable versions');
$contains($summary, array('effective_payable_minor', 'net_paid_minor', 'credit_minor', 'adjustments_net_minor'), 'Teacher finance summary must read partial outstanding/credit balances');
$contains($controller, array(
    "'record_adjustment'", "'reopen'", "'reverse_payment_event'", 'TeacherStatementLifecycleService',
    'payment_amount', 'payment_currency', 'adjustment_type', 'adjustment_amount', 'adjustment_reference', 'reopen_reference',
    'Outstanding', 'Credit', 'Reopened draft', 'Reopen unpaid statement', 'Regenerate draft', 'statement_draft_regenerated',
), 'Admin surface must expose partial payments, per-event reversal, adjustments, reopening and balance presentation');
$assert(str_contains($purge, "'finance_statement_versions'") && str_contains($purge, "'finance_statement_event_cash_links'"), 'Guard purge classification must classify FIN-014 tables');
$assert(str_contains($reset, "'finance_statement_versions'") && str_contains($reset, "'finance_statement_event_cash_links'"), 'Student account reset classification must classify FIN-014 tables');

echo "statement-lifecycle-contract: OK\n";
