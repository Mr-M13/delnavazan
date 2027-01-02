<?php
/**
 * Source contract for recording settlement of an issued Teacher compensation statement.
 *
 * The statement remains the recorded amount owed; the settlement event is the append-only
 * evidence that the academy paid it. No bank/card/IBAN data and no partial settlement are
 * introduced.
 */
$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $file = $root . '/' . $path;
    if (!is_file($file)) throw new RuntimeException('Missing required file: ' . $path);
    return (string) file_get_contents($file);
};
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$service = $read('src/Core/Application/Finance/Statements/TeacherStatementPaymentService.php');
$reversalService = $read('src/Core/Application/Finance/Statements/TeacherStatementReversalService.php');
$disbursementAuthority = $read('src/Core/Application/Finance/Statements/TeacherStatementDisbursementAuthority.php');
$rule = $read('src/Core/Application/Finance/FinanceRule.php');
$repo = $read('src/Core/Infrastructure/Repository/FinanceStatementRepository.php');
$readService = $read('src/Core/Application/Finance/Read/TeacherStatementReadService.php');
$summary = $read('src/Core/Application/Finance/Read/TeacherFinanceSummaryReadService.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$template = $read('../theme/template-parts/teacher-portal/finance.php');

$assert(str_contains($disbursementAuthority, "STATEMENT_CAPABILITY = 'dzn_manage_finance_statements'") && str_contains($disbursementAuthority, "DISBURSEMENT_CAPABILITY = 'dzn_manage_teacher_statement_disbursements'"), 'Settlement must require statement management and the dedicated teacher statement disbursement capability.');
$assert(!str_contains($disbursementAuthority, 'dzn_manage_payment_execution'), 'Teacher statement settlement must not require or reference broad payment execution.');
$assert(str_contains($service, 'TeacherStatementDisbursementAuthority::requireDisbursement()'), 'Recording a settlement must prove the disbursement authority before any write.');
$assert(str_contains($reversalService, 'TeacherStatementDisbursementAuthority::requireDisbursement()'), 'Reversing a settlement must prove the disbursement authority before any write.');
$assert(str_contains($service, 'FinanceStatementIntegrity::assertTotals'), 'Settlement must prove the issued statement totals before paying it.');
$assert(str_contains($service, "event_type'=>'payment_recorded'") && str_contains($service, "'from_state'=>'issued'") && str_contains($service, '$targetState=$outstandingAfter===0?\'paid\':\'issued\''), 'Settlement must append one issued → paid event for full settlement or keep issued for partial settlement.');
$assert(str_contains($service, 'markPaid') && str_contains($repo, "SET state='paid'") && str_contains($repo, "state='issued'"), 'The paid transition must be a compare-and-swap from issued.');
$assert(str_contains($service, 'command_replay_conflict') && str_contains($service, 'idempotent'), 'Settlement must be idempotent and replay-verified.');
$assert(str_contains($service, "'manual_bank_transfer','cash','other'"), 'Settlement methods must be a closed, non-sensitive vocabulary.');
$assert(!preg_match('/iban|card_number|account_number|bank_account|cvc|\bpan\b/i', $service), 'Settlement must store no bank/card data.');
$assert(str_contains($rule, "public const STATEMENT_STATES=array('draft','issued','paid','reversed','superseded','withdrawn');"), 'The paid and reversed states must be declared statement states.');
$assert(str_contains($rule, "public const STATEMENT_EVENT_TYPES=array('drafted','issued','payment_recorded','payment_reversed','statement_reopened','adjustment_recorded','superseded','withdrawn','email_queued','email_transport_accepted','email_failed');"), 'payment_recorded, payment_reversed, statement_reopened, adjustment_recorded and the statement-email facts must be declared statement events.');
$assert(str_contains($rule, 'record_adjustment') && str_contains($rule, 'reopen') && str_contains($rule, "STATEMENT_ADJUSTMENT_TYPES=array('debit','credit')"), 'FIN-014 adjustment and reopen commands must be declared.');
$assert(!str_contains($rule, 'credit_applied') && !str_contains($rule, 'credit_refunded'), 'Credit application and credit refund remain out of FIN-014 scope.');
$assert(str_contains($rule, "'record_payment'=>'recorded'") && str_contains($rule, "'reverse_payment'=>'recorded'") && str_contains($rule, "'record_payment'=>array('result_statement_id')"), 'Partial-capable payment and reversal commands must declare the operation-level recorded state with legacy outcome compatibility.');
$assert(str_contains($repo, 'function markPaid') && str_contains($repo, 'function paymentFor') && str_contains($repo, 'function appendVersion') && str_contains($repo, 'function insertCashLink'), 'The repository must expose payment, version and cashbook-link persistence.');
$assert(str_contains($read('src/Core/Application/Finance/Integrity/FinanceSnapshotIntegrity.php'), '$integerFields') && str_contains($read('src/Core/Application/Finance/Integrity/FinancePayabilityIntegrity.php'), '$integerFields') && str_contains($read('src/Core/Application/Finance/Integrity/FinanceStatementIntegrity.php'), '$integerFields'), 'Stored Finance digests must be re-proved with capture-time integer types.');
$assert(str_contains($repo, 'assignPublicHandle') && str_contains($repo, "Identifier::reference('FINST'"), 'Statement drafting must assign its stable public handle.');
$assert(str_contains($readService, "'payment_state'=>\$paymentState") && str_contains($readService, "'payment_amount_minor'") && str_contains($readService, "'reversed_at'"), 'The Teacher statement read must expose settlement, disbursement and reversal state.');
$assert(str_contains($summary, 'paymentStatus') && str_contains($summary, "'overdue'"), 'The Teacher summary must derive pending/overdue/up-to-date status.');
$assert(str_contains($migration, "'issued','paid','reversed','superseded'"), 'The statement verifier must accept the paid and reversed states.');
$controller = $read('src/Admin/Controller/FinanceAdminController.php');
$assert(str_contains($controller, "'record_payment'") && str_contains($controller, 'TeacherStatementPaymentService'), 'The administrator surface must expose the settlement command through the canonical service.');
$assert(str_contains($controller, 'Mark paid') && str_contains($controller, 'payment_reference'), 'The administrator must provide an external settlement reference.');
$assert(!str_contains($template, 'درآمد ثبت‌شده در صورت‌حساب‌ها') && !str_contains($template, '<strong>وضعیت پرداخت</strong>') && !str_contains($template, 'پرداخت‌های واقعی') && !str_contains($template, 'ماندهٔ پرداخت‌نشده'), 'The Teacher finance template must not present the removed income and payment-status blocks.');

echo "teacher-statement-payment-contract: OK\n";
