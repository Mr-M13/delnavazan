<?php
/**
 * Source contract for ORP-FIN-017 / ORP-REM-059 consolidated read-only Financial management view.
 *
 * Proves the tab is read-only and capability-gated, reuses authoritative finance reads/ledgers,
 * keeps every currency separate, reports explicit unavailable/read-failed states for distinctions
 * the platform does not record, adds no accounting authority and requires no migration.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': ' . $needle);
};

$finance = $read('src/Admin/Controller/FinanceAdminController.php');
$receipts = $read('src/Core/Application/Finance/Reporting/StudentReceiptsReportService.php');
$service = $read('src/Core/Application/Finance/Read/FinanceManagementReadService.php');
$menu = $read('src/Admin/Controller/Menu.php');
$platform = $read('delnavazan-platform.php');
$workflow = $read('../.github/workflows/pr-runtime-gate.yml');
$agents = $read('../AGENTS.md');

// The new tab exists beside the existing four, is strictly read-only, and preserves narrow capabilities.
$contains($finance, array(
    "const TAB_MANAGEMENT = 'management'",
    "self::TAB_MANAGEMENT => 'Financial management'",
    "'financial-management' => self::TAB_MANAGEMENT",
    "'finance-management' => self::TAB_MANAGEMENT",
    'self::TAB_MANAGEMENT => self::renderManagement()',
    'use Delnavazan\Platform\Core\Application\Finance\Read\FinanceManagementReadService;',
), 'Financial management must be a visible Finance tab with compatibility aliases');

$managementStart = strpos($finance, 'private static function renderManagement(): void {');
$managementEnd = strpos($finance, 'private static function managementStateLabel(');
$assert($managementStart !== false && $managementEnd !== false && $managementStart < $managementEnd, 'The read-only management renderer must exist');
$management = substr($finance, $managementStart, $managementEnd - $managementStart);
$contains($management, array(
    "current_user_can('dzn_view_finance_authority')",
    'self::denied(',
    '(new FinanceManagementReadService())->overview($month)',
    'method="get"',
    'Amounts are grouped by their recorded currency and are never summed across currencies.',
    'Read-only month selection.',
    'PricingMoney::format',
    'Earned revenue',
    'Prepaid tuition for undelivered classes',
    'Profitability',
    'Fees and recorded operating expenses',
    'Reconciliation status',
), 'The management tab must enforce Finance authority, show currency separation and render all sections');
$assert(!str_contains($management, 'admin-post.php') && !str_contains($management, 'wp_nonce_field') && !str_contains($management, 'method="post"'), 'The management tab must not contain a write form or admin-post action');
$assert(!str_contains($finance, "add_action('admin_post_dzn_finance_management'") && !str_contains($finance, 'handleManagement'), 'The management tab must add no mutation handler');

// Service is read-only, reuses authoritative sources and never invents accounting.
$contains($service, array(
    "public const CAPABILITY = 'dzn_view_finance_authority'",
    "public const PAYMENT_CAPABILITY = 'dzn_view_payment_execution_authority'",
    "public const CASHBOOK_CAPABILITY = 'dzn_view_cash_ledger'",
    'FinanceSupport::requireCapability(self::CAPABILITY)',
    'StudentReceiptsReportService',
    'FinanceAdminReadService',
    'monthlyActivity(',
    'OperationalCashRepository',
    'OperationalCashRule::account',
    'commercial_offer_obligations obligation',
    "settlement.provider_mode IN ('live','manual','platform')",
    'finance_lesson_snapshots snapshot',
    "evaluation.disposition='payable'",
    'finance_golden_hour_details golden',
    "statement.state='issued'",
    "event.event_type IN ('payment_recorded','payment_reversed')",
    'finance_cash_transactions cash_tx',
    'finance_cash_source_links payment_link',
    "payment_link.leg='payment' AND payment_link.fee_state='pending' AND fee_link.id IS NULL",
    "fee_link.leg='fee'",
    'finance_exceptions exception',
    'finance_reconciliation_runs run',
    '->reconciliations($accountId)',
    'GROUP BY obligation.currency',
    'GROUP BY COALESCE(event.currency,statement.currency)',
    'GROUP BY UPPER(ledger.currency)',
), 'The consolidated view must reuse existing authoritative finance ledgers and group every query by currency');
$contains($service, array(
    'The platform does not record a revenue-recognition ledger',
    'The platform does not record a deferred-tuition ledger',
    'Profitability is not calculated',
    "'state' => 'unavailable'",
    "'state' => 'restricted'",
    "'state' => 'read_failed'",
    'No financial record was changed.',
    "'earned_basis' => 'Occurrence date'",
    "'paid_basis' => 'Payment date'",
    'never subtracted from payment-date paid',
    'not a complete accrual expense ledger',
    'never summed across currencies',
    'Online Stripe student receipts/refunds',
    'recorded offline/manual student receipts are shown in Tuition collected',
    "'source_label' => " . '$label',
    'finance_cash_source_links payment_link',
), 'The view must expose explicit unavailable/restricted/read-failed states, labelled bases and truthful source/population copy');
$contains($finance, array(
    'Recorded payment source links awaiting fee evidence (pending fee state; all-time, not limited to the selected month)',
    'Students with online Stripe receipts',
    'Online Stripe student receipts and refunds by currency',
    'recorded offline/manual student receipts are included in Tuition collected above',
), 'The management tab must label online Stripe monthly activity and all-time pending fee evidence accurately');
$assert(!str_contains($service, 'TuitionAllocationEstimator'), 'Illustrative tuition allocation estimates must not be used as an accounting source');
foreach (array('INSERT INTO', 'UPDATE ', 'DELETE FROM', 'REPLACE INTO', 'ALTER TABLE', 'CREATE TABLE') as $writeSql) {
    $assert(stripos($service, $writeSql) === false, 'The read-only management service must not contain write SQL: ' . $writeSql);
}
$assert(!str_contains($service, "'profit_minor'") && !str_contains($service, "'net_financial_position'") && !str_contains($service, "'total_minor' =>"), 'The service must not invent a cross-currency total, profit or net financial position');
$assert(str_contains($service, "WHERE statement.state='issued'") && !str_contains($service, "statement.state='draft'"), 'Teacher liabilities must come from issued statements only');
$assert(str_contains($receipts, "if (\$wpdb->last_error !== '') throw new \RuntimeException('student_receipts_unavailable');") && str_contains($receipts, "if (\$wpdb->last_error !== '') throw new \RuntimeException('student_refunds_unavailable');"), 'Student receipts report must fail closed on read errors so downstream views report read_failed instead of zeros');

// No migration or schema change is required; existing four tabs are preserved.
$assert(str_contains($platform, "DZN_PLATFORM_SCHEMA_VERSION', '69'"), 'The read-only view must track the current platform schema baseline (69) without adding its own migration');
$assert(!str_contains($service, 'Migrator') && !str_contains($finance, 'install_finance_management'), 'The read-only view must not add a migration');
$assert(str_contains($menu, 'One Finance page with five tabs'), 'Finance navigation comment must reflect the five tabs');
foreach (array("self::TAB_PAYMENTS => 'Student payments'", "self::TAB_STATEMENTS => 'Teacher payments'", "self::TAB_LEDGER => 'Academy ledger'", "self::TAB_SETTINGS => 'Settings'") as $existingTab) {
    $assert(str_contains($finance, $existingTab), 'Existing Finance tab must be preserved: ' . $existingTab);
}

// New tests are wired into the mandatory PHP source contracts job and documented in AGENTS.md.
$assert(str_contains($workflow, 'php platform/tests/finance-management-view-contract.php'), 'The new contract must run in the PR runtime gate');
$assert(str_contains($workflow, 'php platform/tests/finance-management-view-unit.php'), 'The new unit test must run in the PR runtime gate');
$assert(str_contains($agents, 'finance-management-view-contract.php') && str_contains($agents, 'finance-management-view-unit.php'), 'AGENTS.md must document the new Finance management view checks');

echo "finance-management-view-contract: pass\n";
