<?php
/**
 * Source contract for administrator payment completion and statement issuance.
 *
 * This is a WordPress-free guard: it proves that the Finance workspace now has a real, guarded
 * write path for offline payments and for the statement draft/issue lifecycle, and that a completed
 * checkout is never reported as a settled payment on its own.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': ' . $needle);
};

$finance = $read('src/Admin/Controller/FinanceAdminController.php');
$readService = $read('src/Core/Application/Finance/Read/FinanceAdminReadService.php');
$manual = $read('src/Core/Application/Finance/ManualPaymentSettlementService.php');
$intro = $read('src/Core/Application/Finance/Intro/IntroPaymentService.php');
$statement = $read('src/Core/Application/Finance/TeacherStatementService.php');
$staff = $read('src/Admin/Controller/StaffAccessController.php');
$authorityRepository = $read('src/Core/Infrastructure/Repository/CommercialAuthorityRepository.php');

$contains($manual, array(
    "MANAGE_CAPABILITY = 'dzn_manage_payment_execution'",
    "PROVIDER_KEY = 'manual'",
    'markStandardPaid',
    'markIntroPaid',
    'obligationByOfferSequence',
    'settlementForObligation',
    'CommercialPaymentService',
    "'evidence_channel' => 'staff_record'",
    'manual_payment_already_settled',
    'manual_payment_received_on_future',
), 'Offline payment settlement must reuse canonical commercial settlement with exact stored amounts');
$assert(!str_contains($manual, '\'amount_minor\' => (int) ($input'), 'The browser may never supply the manual settlement amount');
$assert(str_contains($manual, '\'amount_minor\' => (int) $obligation->amount_minor'), 'The stored obligation amount must be the only settlement amount');

$contains($intro, array(
    'recordManualSettlement',
    "MANUAL_PROVIDER_KEY = 'manual'",
    "'provider_key' => self::MANUAL_PROVIDER_KEY",
    "'event_kind' => 'payment_succeeded'",
    'intro_payment_state_conflict',
    'projection_pending',
), 'Introductory manual settlement must reuse the paid transition and booking projection');

$contains($finance, array(
    'handleManualPayment',
    'handleStatement',
    "add_action('admin_post_dzn_finance_manual_payment'",
    "add_action('admin_post_dzn_finance_statement'",
    "check_admin_referer('dzn_finance_manual_payment')",
    "check_admin_referer('dzn_finance_statement')",
    'current_user_can(ManualPaymentSettlementService::MANAGE_CAPABILITY)',
    "current_user_can('dzn_manage_finance_statements')",
    'renderOutstandingObligations',
    '<details class="dzn-finance-settings-section" id="outstanding-payments">',
    'Manual Payment',
    'name="payment_kind" value="standard"',
    'name="payment_kind" value="intro"',
    'handleStatementWorkflow',
    "add_action('admin_post_dzn_finance_statement_workflow'",
    'workflow_operation" value="generate"',
    'workflow_operation" value="issue"',
    'workflow_operation" value="send"',
    'TeacherStatementBatchWorkflowService',
    'renderStatementWorkflow',
    'renderStatementHistory',
    'name="statement_operation" value="issue"',
    'name="statement_operation" value="withdraw"',
    'name="statement_operation" value="supersede"',
    'statementTimezone',
), 'Finance must expose guarded offline payment completion and the reviewed statement lifecycle');

$contains($readService, array(
    'outstandingObligations',
    'settled',
    'settlement.id IS NULL',
    'obligation.amount_minor>0',
    'predecessor_outstanding',
    'statementTimezone',
    'recentSettlements',
    'commercial_obligation_settlements',
), 'Outstanding payments and recent settlements must read stored obligations and settlements only');
$assert(!str_contains($finance, "|| \$rowState === 'completed'"), 'A completed checkout must not be displayed as settled by itself');
$assert(str_contains($finance, 'Checkout complete; settlement not accepted'), 'The payment list must distinguish checkout completion from settlement');

$contains($authorityRepository, array('public function offerByUid', 'public function obligationByOfferSequence'), 'The manual settlement service must resolve the offer and its exact obligation through the canonical repository');
$contains($statement, array('public function draft(', 'public function issue(', 'public function withdraw(', 'public function supersede('), 'Statement authority must remain the only issuer');
$staffService = $read('src/Core/Application/StaffAccessService.php');
$contains($staffService, array('dzn_manage_payment_execution', 'dzn_ingest_commercial_payment_evidence', 'dzn_manage_finance_statements', 'dzn_manage_cash_ledger'), 'Finance execution and evidence ingestion must remain separately grantable narrow capabilities');

// A standard settlement is ingested through CommercialPaymentService, which requires the evidence
// ingestion authority as well as the execution authority. Both screens must ask that question, or a
// delegate holding only "Execute payments" is offered a form the service refuses. See OPS-26.
$contains($manual, array(
    "INGEST_CAPABILITY = 'dzn_ingest_commercial_payment_evidence'",
    'public static function canSettleStandard',
    'public static function canSettleIntro',
    'FinanceSupport::requireCapability(self::INGEST_CAPABILITY)',
), 'The settlement service must name every authority a standard or introductory settlement needs');
$contains($finance, array(
    'ManualPaymentSettlementService::canSettleStandard()',
    'ManualPaymentSettlementService::canSettleIntro()',
    'payment-evidence ingestion authorities',
), 'The finance screen must gate the standard and introductory forms on both authorities and refuse by name');
$contains($intro, array("current_user_can('dzn_manage_payment_execution')", "current_user_can('dzn_ingest_commercial_payment_evidence')"), 'An introductory manual settlement must require the same ingestion authority as the standard path');
$assert(!is_file($root . '/src/Admin/Controller/EnrolmentDeskController.php') && !is_file($root . '/src/Admin/View/EnrolmentDeskView.php'), 'The retired Enrolment desk must be deleted; finance commands live on the Finance and Enrolments surfaces.');
$contains($read('src/Admin/Controller/AcademyTabController.php'), array(
    'manual_payment_ingest_authority_required',
    'manual_payment_received_on_required',
), 'The Enrolments controller must keep named refusal sentences for retired desk payment actions');
$contains($finance, array(
    'ManualPaymentSettlementService::canSettleStandard()',
    'ManualPaymentSettlementService::canSettleIntro()',
), 'The Finance surface must remain the one offline/standard and introductory settlement UI with both authorities enforced');

echo "finance-payment-completion-contract: OK\n";
