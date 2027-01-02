<?php
/**
 * Disposable WordPress/MariaDB runtime proof for FIN-014 / ORP-REM-056 statement lifecycle.
 *
 * Run with: DZN_STATEMENT_LIFECYCLE_RUNTIME_TEST=authority wp eval-file ... --user=1
 * Synthetic disposable data only. It proves partial/full payments, overpayment credit, per-event TOM
 * cashbook posting and replay, payment-event reversal with mandatory cashbook reversal, adjustments,
 * paid→issued liability restoration, controlled unpaid reopen/reissue/supersession lineage,
 * transactional rollback on cashbook failure and a two-connection locking race.
 */
if (getenv('DZN_STATEMENT_LIFECYCLE_RUNTIME_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Statement lifecycle runtime refused.\n");
    exit(1);
}
require __DIR__ . '/phase-2a2u-fixture.php';

use Delnavazan\Platform\Core\Application\Finance\{FinanceCashAutomationService, FinancePolicyService, FinanceRefusalException, FinanceRule, FinanceSupport, LessonFinanceSnapshotService, LessonPayabilityService, TeacherStatementService};
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementIntegrity;
use Delnavazan\Platform\Core\Application\Finance\Read\TeacherStatementReadService;
use Delnavazan\Platform\Core\Application\Finance\Statements\{TeacherStatementLifecycleService, TeacherStatementPaymentService, TeacherStatementReversalService};
use Delnavazan\Platform\Core\Infrastructure\Migration\Migrator;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
function dzn_fl_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function dzn_fl_refused(callable $call, string $expected, string $message): void {
    $caught = null;
    try { $call(); } catch (Throwable $error) { $caught = $error; }
    dzn_fl_assert($caught instanceof FinanceRefusalException, $message . ' must be a controlled Finance refusal');
    dzn_fl_assert($caught->reasonCode() === $expected, $message . ' refused with ' . $caught->reasonCode() . ' instead of ' . $expected);
}
function dzn_fl_count(string $table, string $where = '', array $args = array()): int {
    global $wpdb; $p = $wpdb->prefix . 'dzn_';
    $sql = "SELECT COUNT(*) FROM {$p}{$table}" . ($where === '' ? '' : ' WHERE ' . $where);
    return (int) ($args === array() ? $wpdb->get_var($sql) : $wpdb->get_var($wpdb->prepare($sql, ...$args)));
}
function dzn_fl_input(string $reference, array $extra = array()): array {
    $evidenceAt = (string) ($extra['evidence_at'] ?? $extra['reversed_at'] ?? gmdate('Y-m-d H:i:s'));
    return array_merge(array(
        'evidence_channel' => 'staff_record',
        'evidence_reference' => $reference,
        'evidence_at' => $evidenceAt,
        'reason_code' => 'operator_decision',
    ), $extra);
}

$fixture = get_option('dzn_phase_2a2j_fixture');
dzn_fl_assert(is_array($fixture) && count($fixture['sources'] ?? array()) >= 5, 'Five synthetic canonical sources are required');
dzn_fl_assert((string) DZN_PLATFORM_SCHEMA_VERSION === '69', 'Statement lifecycle runtime requires Schema 69');
dzn_fl_assert((string) get_option('dzn_platform_schema_version') === '69', 'Schema 69 must be installed');
dzn_fl_assert(in_array('106_statement_lifecycle_authority', (array) get_option('dzn_platform_completed_migrations', array()), true), 'Migration 106 must be recorded');
foreach (array('finance_statement_versions', 'finance_statement_event_cash_links') as $table) {
    dzn_fl_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s", $p . $table)) === 1, 'Missing FIN-014 table ' . $table);
}
wp_set_current_user(1);
dzn_u_fix_reset();

$policies = new FinancePolicyService();
$snapshots = new LessonFinanceSnapshotService();
$payability = new LessonPayabilityService();
$statements = new TeacherStatementService();
$payments = new TeacherStatementPaymentService();
$reversals = new TeacherStatementReversalService();
$lifecycle = new TeacherStatementLifecycleService();
$read = new TeacherStatementReadService();
$suffix = strtolower(substr(hash('sha256', (string) microtime(true) . wp_generate_uuid4()), 0, 8));

$policies->record('FINANCE_STATEMENT_TIMEZONE', array(
    'policy_value' => 'UTC', 'value_type' => 'timezone',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 7200),
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-timezone-policy', 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_u_fix_key('fl-timezone-policy'));

// Build five independent teachers/statements; record every rate before its snapshot capture and
// wait once for all occurrences to elapsed so each statement can be issued.
$built = array();
foreach (array('A' => 10000, 'B' => 10000, 'C' => 10000, 'D' => 10000, 'E' => 10000) as $label => $rateMinor) {
    $chain = dzn_u_fix_chain($fixture);
    $teacher = (int) $chain['teacher_id'];
    $wpdb->update($p . 'teachers', array('timezone' => 'UTC'), array('id' => $teacher));
    if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_onboarding_states WHERE teacher_id=%d", $teacher)) === 0) {
        $onboardingInserted = $wpdb->insert($p . 'teacher_onboarding_states', array(
            'teacher_id' => $teacher, 'state' => 'active', 'readiness_state' => 'ready',
            'version' => 1, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'), 'created_by' => 1, 'updated_by' => 1,
        ));
        dzn_fl_assert($onboardingInserted === 1, 'active/ready Teacher onboarding fixture required for availability scheduling');
    }
    $rate = dzn_u_fix_rate($teacher, array(
        'scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => $rateMinor, 'currency' => 'TOM',
        'effective_from' => gmdate('Y-m-d H:i:s', time() - 3600), 'compensation_basis' => 'per_session',
    ), 'fl-rate-' . $label);
    $occurrence = dzn_u_fix_occurrence($chain, $fixture, 'fl-' . $label, 2, 1);
    $built[$label] = array('chain' => $chain, 'teacher' => $teacher, 'rate' => $rate, 'occurrence' => $occurrence);
}
dzn_u_fix_settle(array_map(static fn(array $row): array => $row['occurrence'], $built));
foreach ($built as $label => &$row) {
    $lessonId = (int) $row['occurrence']['lesson_id'];
    $outcome = dzn_u_fix_outcome($row['occurrence'], 'delivered', 'fl-' . $label, 'authorised');
    dzn_fl_assert((int) ($outcome['id'] ?? $outcome['outcome_id'] ?? 0) > 0, 'delivery outcome must be recorded for ' . $label);
    dzn_u_fix_complete($row['occurrence'], 'fl-' . $label);
    $snapshots->capture($lessonId, dzn_u_fix_key('fl-capture-' . $label));
    $payability->evaluate($lessonId, dzn_u_fix_key('fl-evaluate-' . $label));
    $row['period_start'] = gmdate('Y-m-d H:i:s', strtotime((string) $row['occurrence']['starts_at_utc'] . ' UTC') - 3600);
    $row['period_end'] = (string) $row['occurrence']['ends_at_utc'];
    $draft = $statements->draft($row['teacher'], $row['period_start'], $row['period_end'], dzn_u_fix_key('fl-draft-' . $label));
    $row['statement_id'] = (int) $draft['statement_id'];
    dzn_fl_assert((int) $draft['totals']['payable_amount_minor'] === 10000 && $draft['currency'] === 'TOM', 'statement ' . $label . ' must record the exact TOM payable');
    $issued = $statements->issue($row['statement_id'], dzn_u_fix_key('fl-issue-' . $label));
    dzn_fl_assert((string) $issued['state'] === 'issued', 'statement ' . $label . ' must issue');
    $row['version_count'] = 1;
}
unset($row);
$idA = (int) $built['A']['statement_id'];
$idB = (int) $built['B']['statement_id'];
$idC = (int) $built['C']['statement_id'];
$idD = (int) $built['D']['statement_id'];
$idE = (int) $built['E']['statement_id'];

// ---------------------------------------------------------------- A: partials, replay, overpayment credit, event reversal, adjustments
$now = gmdate('Y-m-d H:i:s');
$resA1 = $payments->record($idA, array(
    'paid_at' => $now, 'amount_minor' => 4000, 'currency' => 'TOM', 'method_code' => 'manual_bank_transfer',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-a-payment-1', 'reason' => 'operator_decision',
), 'fl-a-pay-1-' . $suffix);
dzn_fl_assert($resA1['state'] === 'issued' && $resA1['amount_minor'] === 4000 && $resA1['outstanding_minor'] === 6000 && $resA1['credit_minor'] === 0, 'partial payment must keep the statement issued with explicit outstanding liability');
$shapeA1 = $read->statement($idA);
dzn_fl_assert($shapeA1['net_paid_minor'] === 4000 && $shapeA1['outstanding_minor'] === 6000 && $shapeA1['payment_count'] === 1 && count($shapeA1['versions']) === 2, 'statement read must expose partial balance and immutable versions');
dzn_fl_assert(count($shapeA1['payment_events']) === 1 && (int) $shapeA1['payment_events'][0]['cash_transaction_id'] > 0, 'payment event must expose its linked cashbook transaction');
$replayA1 = $payments->record($idA, array(
    'paid_at' => $now, 'amount_minor' => 4000, 'currency' => 'TOM', 'method_code' => 'manual_bank_transfer',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-a-payment-1', 'reason' => 'operator_decision',
), 'fl-a-pay-1-' . $suffix);
dzn_fl_assert(!empty($replayA1['idempotent']) && (int) $replayA1['event_id'] === (int) $resA1['event_id'] && (int) $replayA1['amount_minor'] === 4000, 'payment replay must converge on the exact original event');
dzn_fl_assert(dzn_fl_count('finance_statement_events', 'statement_id=%d AND event_type=%s', array($idA, 'payment_recorded')) === 1, 'payment replay must not duplicate the event');
dzn_fl_assert(dzn_fl_count('finance_cash_source_links', "source_domain='teacher_statement' AND leg='payment' AND source_uid=%s", array('teacher_statement_payment:' . $resA1['payment_event_uid'])) === 1, 'payment replay must not duplicate the cashbook source link');
dzn_fl_assert(dzn_fl_count('finance_statement_event_cash_links', 'event_id=%d', array((int) $resA1['event_id'])) === 1, 'payment event must have exactly one durable cashbook link');

$resA2 = $payments->record($idA, array(
    'paid_at' => $now, 'amount_minor' => 6000, 'currency' => 'TOM', 'method_code' => 'cash',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-a-payment-2', 'reason' => 'operator_decision',
), 'fl-a-pay-2-' . $suffix);
dzn_fl_assert($resA2['state'] === 'paid' && $resA2['outstanding_minor'] === 0 && $resA2['net_paid_minor'] === 10000, 'second partial settlement must move the statement to paid');
dzn_fl_assert(dzn_fl_count('finance_statement_event_cash_links', 'statement_id=%d', array($idA)) === 2, 'each partial payment event must post its own cashbook link');
dzn_fl_assert(dzn_fl_count('finance_cash_source_links', "source_domain='teacher_statement' AND leg='payment' AND source_uid LIKE %s", array('teacher_statement_payment:%')) >= 2, 'each partial payment must post its own distinct cashbook expense');

$shapeA2 = $read->statement($idA);
$paymentEvent1 = (int) $shapeA2['payment_events'][0]['event_id'];
$originalCashTx = (int) $shapeA2['payment_events'][0]['cash_transaction_id'];
$revA1 = $reversals->reverseEvent($idA, $paymentEvent1, dzn_fl_input('fl-a-reversal-1', array('reversed_at' => $now)), 'fl-a-rev-1-' . $suffix);
dzn_fl_assert($revA1['state'] === 'issued' && $revA1['outstanding_minor'] === 4000 && $revA1['net_paid_minor'] === 6000 && $revA1['reverses_event_id'] === $paymentEvent1, 'reversing one payment event must restore only its amount to outstanding liability');
dzn_fl_assert(dzn_fl_count('finance_statement_events', 'statement_id=%d AND event_type=%s', array($idA, 'payment_recorded')) === 2 && dzn_fl_count('finance_statement_events', 'statement_id=%d AND event_type=%s', array($idA, 'payment_reversed')) === 1, 'payment reversal must append one reversal event without deleting the original payment');
$reversalTx = (int) $wpdb->get_var($wpdb->prepare("SELECT cash_transaction_id FROM {$p}finance_statement_event_cash_links WHERE event_id=%d", (int) $revA1['event_id']));
$reversalRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_cash_transactions WHERE id=%d", $reversalTx));
dzn_fl_assert($reversalRow !== null && (string) $reversalRow->transaction_kind === 'reversal' && (int) $reversalRow->reverses_transaction_id === $originalCashTx && (int) $reversalRow->direction === 1 && (int) $reversalRow->amount_minor === 4000, 'payment reversal must append a linked TOM cashbook reversal of the exact original transaction');
dzn_fl_assert($wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_cash_transactions WHERE id=%d", $originalCashTx)) !== null, 'the original payment cashbook transaction must remain immutable history');
$revReplay = $reversals->reverseEvent($idA, $paymentEvent1, dzn_fl_input('fl-a-reversal-1', array('reversed_at' => $now)), 'fl-a-rev-1-' . $suffix);
dzn_fl_assert(!empty($revReplay['idempotent']) && (int) $revReplay['event_id'] === (int) $revA1['event_id'], 'reversal replay must converge on the original reversal event');
dzn_fl_assert(dzn_fl_count('finance_statement_events', 'statement_id=%d AND event_type=%s', array($idA, 'payment_reversed')) === 1, 'reversal replay must not duplicate the reversal event');

$resA3 = $payments->record($idA, array(
    'paid_at' => $now, 'amount_minor' => 4000, 'currency' => 'TOM', 'method_code' => 'manual_bank_transfer',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-a-payment-3', 'reason' => 'operator_decision',
), 'fl-a-pay-3-' . $suffix);
dzn_fl_assert($resA3['state'] === 'paid' && $resA3['outstanding_minor'] === 0 && $resA3['net_paid_minor'] === 10000, 'corrected payment must settle the restored liability');

$adjCredit = $lifecycle->recordAdjustment($idA, array(
    'adjustment_type' => 'credit', 'amount_minor' => 1000, 'currency' => 'TOM',
    'effective_date' => substr($now, 0, 10), 'reference_label' => 'FL-ADJ-CREDIT',
    'evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'fl-a-adjust-credit', 'evidence_at' => $now, 'reason_code' => 'operator_decision',
), 'fl-a-adj-1-' . $suffix);
dzn_fl_assert($adjCredit['state'] === 'paid' && $adjCredit['adjustments_net_minor'] === -1000 && $adjCredit['effective_payable_minor'] === 9000 && $adjCredit['credit_minor'] === 1000 && $adjCredit['outstanding_minor'] === 0, 'a paid statement credit adjustment must stay paid with explicit recoverable credit');
$adjReplay = $lifecycle->recordAdjustment($idA, array(
    'adjustment_type' => 'credit', 'amount_minor' => 1000, 'currency' => 'TOM',
    'effective_date' => substr($now, 0, 10), 'reference_label' => 'FL-ADJ-CREDIT',
    'evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'fl-a-adjust-credit', 'evidence_at' => $now, 'reason_code' => 'operator_decision',
), 'fl-a-adj-1-' . $suffix);
dzn_fl_assert(!empty($adjReplay['idempotent']) && (int) $adjReplay['event_id'] === (int) $adjCredit['event_id'], 'adjustment replay must converge without a duplicate adjustment event');
$adjDebit = $lifecycle->recordAdjustment($idA, array(
    'adjustment_type' => 'debit', 'amount_minor' => 1500, 'currency' => 'TOM',
    'effective_date' => substr($now, 0, 10), 'reference_label' => 'FL-ADJ-DEBIT',
    'evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'fl-a-adjust-debit', 'evidence_at' => $now, 'reason_code' => 'operator_decision',
), 'fl-a-adj-2-' . $suffix);
dzn_fl_assert($adjDebit['state'] === 'issued' && $adjDebit['effective_payable_minor'] === 10500 && $adjDebit['outstanding_minor'] === 500 && $adjDebit['credit_minor'] === 0, 'a paid statement debit adjustment restoring outstanding liability must transition paid→issued');
$versionsBeforeRefusals = dzn_fl_count('finance_statement_versions', 'statement_id=%d', array($idA));
$eventsBeforeRefusals = dzn_fl_count('finance_statement_events', 'statement_id=%d', array($idA));
$cashBeforeRefusals = dzn_fl_count('finance_cash_transactions');
dzn_fl_refused(fn() => $lifecycle->recordAdjustment($idA, array(
    'adjustment_type' => 'credit', 'amount_minor' => 20000, 'currency' => 'TOM',
    'effective_date' => substr($now, 0, 10), 'evidence_channel' => 'authenticated_platform',
    'evidence_reference' => 'fl-a-adjust-too-large', 'evidence_at' => $now, 'reason_code' => 'operator_decision',
), 'fl-a-adj-too-large-' . $suffix), 'statement_adjustment_exceeds_effective_payable', 'credit adjustment exceeding effective payable');
dzn_fl_refused(fn() => $payments->record($idA, array(
    'paid_at' => $now, 'amount_minor' => 500, 'currency' => 'AUD', 'method_code' => 'cash',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-a-aud', 'reason' => 'operator_decision',
), 'fl-a-aud-' . $suffix), 'currency_mismatch_for_statement', 'cross-currency payment');
dzn_fl_refused(fn() => $lifecycle->reopen($idA, dzn_fl_input('fl-a-reopen'), 'fl-a-reopen-' . $suffix), 'statement_reopen_conflict', 'reopening a statement with payment events');
dzn_fl_refused(fn() => (new FinanceCashAutomationService())->postTeacherStatementPayment(array(
    'source_uid' => 'teacher_statement_payment:aud-check', 'statement_id' => $idA, 'currency' => 'AUD', 'amount_minor' => 100,
)), 'statement_cashbook_currency_unsupported', 'direct non-TOM cashbook posting');
dzn_fl_assert(dzn_fl_count('finance_statement_versions', 'statement_id=%d', array($idA)) === $versionsBeforeRefusals && dzn_fl_count('finance_statement_events', 'statement_id=%d', array($idA)) === $eventsBeforeRefusals && dzn_fl_count('finance_cash_transactions') === $cashBeforeRefusals, 'refused adjustment/currency/reopen must write no ledger, version or cashbook row');
dzn_fl_assert(FinanceStatementIntegrity::assertLifecycle($idA)['outstanding_minor'] === 500, 'statement A lifecycle integrity must prove the final 500 TOM outstanding liability');
$shapeA3 = $read->statement($idA);
dzn_fl_assert(count($shapeA3['versions']) === $versionsBeforeRefusals && count($shapeA3['adjustments']) === 2, 'statement A must expose both immutable adjustments and its version chain');
$balanceA = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(CAST(amount_minor AS SIGNED)*direction),0) FROM {$p}finance_cash_transactions WHERE account_key='iran' AND currency='TOM'"));
dzn_fl_assert($balanceA === -10000, 'Iran TOM cashbook net movement for statement A must equal the 10000 net paid after reversal');

// ---------------------------------------------------------------- B: transactional rollback on cashbook failure and replay/retry
$cashBeforeB = dzn_fl_count('finance_cash_transactions');
$linksBeforeB = dzn_fl_count('finance_cash_source_links');
$wpdb->query("RENAME TABLE {$p}finance_cash_transactions TO {$p}finance_cash_transactions_runtime_hold");
$failure = null;
try {
    $payments->record($idB, array(
        'paid_at' => $now, 'amount_minor' => 3000, 'currency' => 'TOM', 'method_code' => 'cash',
        'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-b-fail', 'reason' => 'operator_decision',
    ), 'fl-b-pay-fail-' . $suffix);
} catch (Throwable $error) {
    $failure = $error;
} finally {
    $wpdb->query("RENAME TABLE {$p}finance_cash_transactions_runtime_hold TO {$p}finance_cash_transactions");
}
dzn_fl_assert($failure instanceof FinanceRefusalException && $failure->reasonCode() === 'statement_cashbook_posting_failed', 'cashbook failure must fail the payment closed with the controlled refusal');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_recorded'", array($idB)) === 0 && dzn_fl_count('finance_statement_event_cash_links', 'statement_id=%d', array($idB)) === 0 && dzn_fl_count('finance_cash_source_links') === $linksBeforeB, 'cashbook failure must roll back the event and link');
dzn_fl_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $idB)) === 'issued' && dzn_fl_count('finance_statement_versions', 'statement_id=%d', array($idB)) === 1, 'cashbook failure must leave statement state/version unchanged');
dzn_fl_assert(dzn_fl_count('finance_statement_commands', "statement_id=%d AND operation='record_payment' AND result_state='refused' AND reason_code='statement_cashbook_posting_failed'", array($idB)) === 1, 'cashbook failure must preserve its refused command evidence');
$replayFailed = null;
try {
    $payments->record($idB, array(
        'paid_at' => $now, 'amount_minor' => 3000, 'currency' => 'TOM', 'method_code' => 'cash',
        'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-b-fail', 'reason' => 'operator_decision',
    ), 'fl-b-pay-fail-' . $suffix);
} catch (Throwable $error) { $replayFailed = $error; }
dzn_fl_assert($replayFailed instanceof FinanceRefusalException && $replayFailed->reasonCode() === 'statement_cashbook_posting_failed', 'a failed command replay must converge on its refusal');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_recorded'", array($idB)) === 0, 'refused replay must not append a payment event');
$resB = $payments->record($idB, array(
    'paid_at' => $now, 'amount_minor' => 3000, 'currency' => 'TOM', 'method_code' => 'cash',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-b-retry', 'reason' => 'operator_decision',
), 'fl-b-pay-retry-' . $suffix);
dzn_fl_assert($resB['state'] === 'issued' && $resB['outstanding_minor'] === 7000 && $resB['amount_minor'] === 3000, 'fresh-key retry after the cashbook is restored must succeed');
dzn_fl_assert(dzn_fl_count('finance_cash_transactions') === $cashBeforeB + 1 && dzn_fl_count('finance_cash_source_links') === $linksBeforeB + 1, 'the successful retry must post exactly one cashbook expense and source link');
$resB2 = $payments->record($idB, array(
    'paid_at' => $now, 'amount_minor' => 7000, 'currency' => 'TOM', 'method_code' => 'manual_bank_transfer',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-b-final', 'reason' => 'operator_decision',
), 'fl-b-pay-final-' . $suffix);
dzn_fl_assert($resB2['state'] === 'paid' && $resB2['net_paid_minor'] === 10000 && $resB2['outstanding_minor'] === 0, 'two partial payments must fully settle statement B');
$bTerminalKey = 'fl-b-terminal-' . $suffix;
$bTerminal = $reversals->reverse($idB, dzn_fl_input('fl-b-terminal', array('reversed_at' => $now)), $bTerminalKey);
dzn_fl_assert($bTerminal['state'] === 'reversed' && $bTerminal['amount_minor'] === 10000, 'whole-statement terminal reversal must reverse every recorded payment event and report the total');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_reversed'", array($idB)) === 2, 'terminal reversal of two partial payments must append two reversal events referencing each payment');
$bRevLinks = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_statement_event_cash_links WHERE statement_id=%d AND event_type='payment_reversed'", $idB));
dzn_fl_assert($bRevLinks === 2, 'each terminal reversal event must have its own linked cashbook reversal');
$bTerminalReplay = $reversals->reverse($idB, dzn_fl_input('fl-b-terminal', array('reversed_at' => $now)), $bTerminalKey);
dzn_fl_assert(!empty($bTerminalReplay['idempotent']) && $bTerminalReplay['amount_minor'] === 10000 && $bTerminalReplay['state'] === 'reversed', 'terminal reversal replay must report the full reversed total, not only the last event amount');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_reversed'", array($idB)) === 2, 'terminal reversal replay must not append duplicate reversal events');

// ---------------------------------------------------------------- C: controlled unpaid reopen, reissue, reopen and supersede lineage
$reopenC = $lifecycle->reopen($idC, dzn_fl_input('fl-c-reopen', array('reference_label' => 'FL-REOPEN-1')), 'fl-c-reopen-' . $suffix);
dzn_fl_assert($reopenC['state'] === 'draft', 'unpaid issued statement must reopen to draft');
$shapeC1 = $read->statement($idC);
dzn_fl_assert($shapeC1['state'] === 'draft' && $shapeC1['issued_at'] === null && count($shapeC1['versions']) === 2 && end($shapeC1['versions'])['state'] === 'draft', 'the prior issued version snapshot must stay immutable while the reopened draft records a new snapshot');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='statement_reopened' AND from_state='issued' AND to_state='draft'", array($idC)) === 1, 'reopen must append one issued→draft event');
dzn_fl_refused(fn() => $lifecycle->reopen($idC, dzn_fl_input('fl-c-reopen-2'), 'fl-c-reopen-2-' . $suffix), 'statement_reopen_conflict', 'reopening a non-issued statement');
$issueC2 = $statements->issue($idC, dzn_u_fix_key('fl-c-issue-2'));
dzn_fl_assert($issueC2['state'] === 'issued', 'reopened draft must be reissuable');
$versionsC = (array) $read->statement($idC)['versions'];
dzn_fl_assert(count($versionsC) === 3 && $versionsC[2]['source_version_id'] === $versionsC[1]['version_id'], 'reissue must append a new immutable version referencing its prior version');
$reopenC3 = $lifecycle->reopen($idC, dzn_fl_input('fl-c-reopen-3', array('reference_label' => 'FL-REOPEN-2')), 'fl-c-reopen-3-' . $suffix);
dzn_fl_assert($reopenC3['state'] === 'draft', 'reissued unpaid statement must be reopenable again');
$supC = $statements->supersede($idC, dzn_fl_input('fl-c-supersede'), 'fl-c-supersede-' . $suffix);
$idC2 = (int) $supC['statement_id'];
dzn_fl_assert($idC2 > 0 && $idC2 !== $idC, 'superseding a reopened draft must create a fresh successor draft');
dzn_fl_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $idC)) === 'superseded', 'the reopened predecessor must become superseded history');
$issueC3 = $statements->issue($idC2, dzn_u_fix_key('fl-c2-issue'));
dzn_fl_assert($issueC3['state'] === 'issued', 'the successor draft must issue');
$c2Debit = $lifecycle->recordAdjustment($idC2, array(
    'adjustment_type' => 'debit', 'amount_minor' => 500, 'currency' => 'TOM',
    'effective_date' => substr($now, 0, 10), 'reference_label' => 'FL-C2-DEBIT',
    'evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'fl-c2-adjust-debit', 'evidence_at' => $now, 'reason_code' => 'operator_decision',
), 'fl-c2-adj-' . $suffix);
dzn_fl_assert($c2Debit['state'] === 'issued' && $c2Debit['effective_payable_minor'] === 10500 && $c2Debit['outstanding_minor'] === 10500, 'a debit adjustment on an unpaid issued statement must remain issued with the increased effective payable');
dzn_fl_refused(fn() => $lifecycle->reopen($idC2, dzn_fl_input('fl-c2-reopen'), 'fl-c2-reopen-' . $suffix), 'statement_reopen_conflict', 'reopening an issued statement that already carries an adjustment event');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='statement_reopened'", array($idC2)) === 0, 'a refused adjustment-only reopen must append no reopen event');
$predLatest = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_statement_versions WHERE statement_id=%d ORDER BY version_number DESC LIMIT 1", $idC));
$succFirst = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_versions WHERE statement_id=%d ORDER BY version_number ASC LIMIT 1", $idC2));
dzn_fl_assert($succFirst !== null && (int) $succFirst->source_version_id === $predLatest, 'the successor issued snapshot must reference the superseded verdict version lineage');
dzn_fl_assert(FinanceStatementIntegrity::assertLifecycle($idC)['net_paid_minor'] === 0 && FinanceStatementIntegrity::assertLifecycle($idC2)['net_paid_minor'] === 0, 'both superseded and successor statement lifecycles must prove clean balances');

// ---------------------------------------------------------------- D: two-connection locking race, same key and distinct partial keys
dzn_fl_assert(function_exists('proc_open'), 'Two-connection race proof requires proc_open');
$raceDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-statement-race-' . bin2hex(random_bytes(6));
dzn_fl_assert(mkdir($raceDir, 0700, true), 'Statement race directory must be creatable');
$runRace = static function (array $workers) use ($raceDir): array {
    $barrier = $raceDir . '/barrier-' . bin2hex(random_bytes(4));
    $paidAt = gmdate('Y-m-d H:i:s');
    $processes = array();
    foreach ($workers as $index => $worker) {
        $env = getenv();
        if (!is_array($env)) $env = array();
        $env = array_merge($env, array(
            'DZN_STATEMENT_RACE_ACTION' => 'payment',
            'DZN_WP_ROOT' => ABSPATH,
            'DZN_STATEMENT_RACE_STATEMENT' => (string) $worker['statement'],
            'DZN_STATEMENT_RACE_KEY' => (string) $worker['key'],
            'DZN_STATEMENT_RACE_AMOUNT' => (string) $worker['amount'],
            'DZN_STATEMENT_RACE_BARRIER' => $barrier,
            'DZN_STATEMENT_RACE_PAID_AT' => $paidAt,
        ));
        $process = proc_open(array(PHP_BINARY, __DIR__ . '/finance-statement-race-helper.php'), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
        if (!is_resource($process)) throw new RuntimeException('Failed to start statement race helper');
        $processes[$index] = array($process, $pipes);
    }
    file_put_contents($barrier, 'go');
    $results = array();
    foreach ($processes as $index => $entry) {
        list($process, $pipes) = $entry;
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
        $exit = proc_close($process);
        $decoded = json_decode(trim($stdout), true);
        if (!is_array($decoded)) throw new RuntimeException('Statement race helper returned invalid output: ' . $stdout . ' stderr=' . $stderr . ' exit=' . $exit);
        if ($exit !== 0 || empty($decoded['ok'])) throw new RuntimeException('Statement race helper failed: ' . json_encode($decoded) . ' stderr=' . $stderr);
        $results[$index] = $decoded;
    }
    return $results;
};
$sameKey = 'fl-d-race-same-' . $suffix;
$sameResults = $runRace(array(
    array('statement' => $idD, 'key' => $sameKey, 'amount' => 3000),
    array('statement' => $idD, 'key' => $sameKey, 'amount' => 3000),
));
$idempotentCount = count(array_filter($sameResults, static fn(array $r): bool => !empty($r['idempotent'])));
dzn_fl_assert($idempotentCount === 1 && $sameResults[0]['event_id'] === $sameResults[1]['event_id'], 'two same-key connections must converge on one payment event with exactly one replay');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_recorded'", array($idD)) === 1, 'same-key race must append exactly one payment event');
dzn_fl_assert(dzn_fl_count('finance_statement_event_cash_links', 'statement_id=%d', array($idD)) === 1, 'same-key race must post exactly one cashbook link');
$distinctResults = $runRace(array(
    array('statement' => $idD, 'key' => 'fl-d-race-1-' . $suffix, 'amount' => 2000),
    array('statement' => $idD, 'key' => 'fl-d-race-2-' . $suffix, 'amount' => 2000),
));
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_recorded'", array($idD)) === 3, 'two distinct concurrent partial payments must both append events');
dzn_fl_assert(dzn_fl_count('finance_statement_event_cash_links', 'statement_id=%d', array($idD)) === 3, 'each concurrent partial payment must have its own cashbook link');
$shapeD = $read->statement($idD);
dzn_fl_assert($shapeD['state'] === 'issued' && $shapeD['net_paid_minor'] === 7000 && $shapeD['outstanding_minor'] === 3000 && count($shapeD['versions']) === 4, 'the root-then-Teacher lock must serialize concurrent partial payments without lost balances or versions');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_recorded'", array($idD)) === 3 && count(array_filter($distinctResults, static fn(array $r): bool => !empty($r['idempotent']))) === 0, 'distinct-key race must record two non-idempotent events');
$dFirstEvent = (int) $sameResults[0]['event_id'];
$overD = $payments->record($idD, array(
    'paid_at' => $now, 'amount_minor' => 4000, 'currency' => 'TOM', 'method_code' => 'manual_bank_transfer',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-d-overpay', 'reason' => 'operator_decision',
), 'fl-d-overpay-' . $suffix);
dzn_fl_assert($overD['state'] === 'paid' && $overD['net_paid_minor'] === 11000 && $overD['credit_minor'] === 1000 && $overD['outstanding_minor'] === 0, 'direct overpayment must become explicit recoverable credit with the statement paid');
$dShapeOver = $read->statement($idD);
dzn_fl_assert($dShapeOver['credit_minor'] === 1000 && $dShapeOver['outstanding_minor'] === 0 && $dShapeOver['payment_state'] === 'paid', 'overpaid statement read must expose explicit credit');
$dVersionsBeforeFail = dzn_fl_count('finance_statement_versions', 'statement_id=%d', array($idD));
$dLinksBeforeFail = dzn_fl_count('finance_statement_event_cash_links', 'statement_id=%d', array($idD));
$dCashBeforeFail = dzn_fl_count('finance_cash_transactions');
$dLatestPaymentAt = (string) $wpdb->get_var($wpdb->prepare("SELECT MAX(occurred_at) FROM {$p}finance_statement_events WHERE statement_id=%d AND event_type='payment_recorded'", $idD));
$dReversedAt = gmdate('Y-m-d H:i:s');
if ($dReversedAt < $dLatestPaymentAt) $dReversedAt = $dLatestPaymentAt;
$wpdb->query("RENAME TABLE {$p}finance_cash_transactions TO {$p}finance_cash_transactions_runtime_hold");
$revFailure = null;
try {
    $reversals->reverseEvent($idD, $dFirstEvent, dzn_fl_input('fl-d-rev-fail', array('reversed_at' => $dReversedAt)), 'fl-d-rev-fail-' . $suffix);
} catch (Throwable $error) {
    $revFailure = $error;
} finally {
    $wpdb->query("RENAME TABLE {$p}finance_cash_transactions_runtime_hold TO {$p}finance_cash_transactions");
}
dzn_fl_assert($revFailure instanceof FinanceRefusalException && $revFailure->reasonCode() === 'statement_cashbook_posting_failed', 'a reversal cashbook failure must fail closed with the controlled refusal');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_reversed'", array($idD)) === 0 && dzn_fl_count('finance_statement_event_cash_links', 'statement_id=%d', array($idD)) === $dLinksBeforeFail && dzn_fl_count('finance_statement_versions', 'statement_id=%d', array($idD)) === $dVersionsBeforeFail && dzn_fl_count('finance_cash_transactions') === $dCashBeforeFail && (string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $idD)) === 'paid', 'reversal cashbook failure must roll back the reversal event, link, state and version');
$revD = $reversals->reverseEvent($idD, $dFirstEvent, dzn_fl_input('fl-d-rev-ok', array('reversed_at' => $dReversedAt)), 'fl-d-rev-ok-' . $suffix);
dzn_fl_assert($revD['state'] === 'issued' && $revD['net_paid_minor'] === 8000 && $revD['outstanding_minor'] === 2000 && $revD['reverses_event_id'] === $dFirstEvent, 'fresh-key reversal retry after restoring the cashbook must succeed');
$dCredit = $lifecycle->recordAdjustment($idD, array(
    'adjustment_type' => 'credit', 'amount_minor' => 1000, 'currency' => 'TOM',
    'effective_date' => substr($now, 0, 10), 'reference_label' => 'FL-D-CREDIT',
    'evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'fl-d-adjust-credit', 'evidence_at' => $now, 'reason_code' => 'operator_decision',
), 'fl-d-adj-' . $suffix);
dzn_fl_assert($dCredit['state'] === 'issued' && $dCredit['effective_payable_minor'] === 9000 && $dCredit['outstanding_minor'] === 1000, 'credit adjustment on the issued overpaid statement must reduce effective payable and leave explicit outstanding');
$dPay = $payments->record($idD, array(
    'paid_at' => $now, 'amount_minor' => 1000, 'currency' => 'TOM', 'method_code' => 'cash',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-d-final-payment', 'reason' => 'operator_decision',
), 'fl-d-final-pay-' . $suffix);
dzn_fl_assert($dPay['state'] === 'paid' && $dPay['outstanding_minor'] === 0 && $dPay['credit_minor'] === 0, 'settling the adjusted remaining liability must move the statement to paid');
$dRevEventsBefore = dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_reversed'", array($idD));
dzn_fl_refused(fn() => $reversals->reverse($idD, dzn_fl_input('fl-d-terminal', array('reversed_at' => $now)), 'fl-d-terminal-' . $suffix), 'statement_state_transition_conflict', 'terminal whole-statement reversal of a paid statement carrying adjustments');
dzn_fl_assert(dzn_fl_count('finance_statement_events', "statement_id=%d AND event_type='payment_reversed'", array($idD)) === $dRevEventsBefore && (string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $idD)) === 'paid', 'a refused adjusted terminal reversal must leave the statement unchanged');

// ---------------------------------------------------------------- E: whole terminal reversal and corrected replacement statement
$resE = $payments->record($idE, array(
    'paid_at' => $now, 'amount_minor' => 10000, 'currency' => 'TOM', 'method_code' => 'manual_bank_transfer',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-e-payment', 'reason' => 'operator_decision',
), 'fl-e-pay-' . $suffix);
dzn_fl_assert($resE['state'] === 'paid' && $resE['credit_minor'] === 0, 'statement E must settle in full');
$revE = $reversals->reverse($idE, dzn_fl_input('fl-e-reversal', array('reversed_at' => $now)), 'fl-e-rev-' . $suffix);
dzn_fl_assert($revE['state'] === 'reversed' && $revE['reverses_event_id'] === (int) $resE['event_id'], 'whole-statement reversal must move paid→reversed referencing its payment event');
$eventCountsE = $wpdb->get_row($wpdb->prepare("SELECT SUM(event_type='payment_recorded') recorded,SUM(event_type='payment_reversed') reversed FROM {$p}finance_statement_events WHERE statement_id=%d", $idE));
dzn_fl_assert((int) $eventCountsE->recorded === 1 && (int) $eventCountsE->reversed === 1, 'whole reversal must preserve the payment event and append one reversal event');
$revLink = $wpdb->get_row($wpdb->prepare("SELECT link.* FROM {$p}finance_statement_event_cash_links link WHERE link.statement_id=%d AND link.event_type='payment_reversed'", $idE));
dzn_fl_assert($revLink !== null && (string) $wpdb->get_var($wpdb->prepare("SELECT transaction_kind FROM {$p}finance_cash_transactions WHERE id=%d", (int) $revLink->cash_transaction_id)) === 'reversal', 'whole reversal must append its linked cashbook reversal');
$redraftE = $statements->draft((int) $built['E']['teacher'], (string) $built['E']['period_start'], (string) $built['E']['period_end'], dzn_u_fix_key('fl-e-redraft'));
$idE2 = (int) $redraftE['statement_id'];
dzn_fl_assert($idE2 > 0 && $idE2 !== $idE, 'a terminally reversed statement must free its period for a corrected replacement draft');
$linesBeforeRegen = dzn_fl_count('finance_statement_lines', 'statement_id=%d', array($idE2));
$regenKey = dzn_u_fix_key('fl-e-regenerate');
$regenE = $statements->regenerateDraft($idE2, $regenKey);
$idE3 = (int) $regenE['statement_id'];
dzn_fl_assert($idE3 > 0 && $idE3 !== $idE2 && $regenE['state'] === 'draft', 'draft regeneration must create a fresh draft statement');
dzn_fl_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $idE2)) === 'withdrawn', 'the regenerated draft predecessor must become withdrawn terminal history');
dzn_fl_assert((int) $wpdb->get_var($wpdb->prepare("SELECT superseded_statement_id FROM {$p}finance_statements WHERE id=%d", $idE3)) === $idE2, 'the fresh draft must name its predecessor');
dzn_fl_assert(dzn_fl_count('finance_statement_lines', 'statement_id=%d', array($idE2)) === $linesBeforeRegen && dzn_fl_count('finance_statement_lines', 'statement_id=%d', array($idE3)) === $linesBeforeRegen, 'draft regeneration must preserve the old immutable lines and draft the complete new line set');
$regenReplay = $statements->regenerateDraft($idE2, $regenKey);
dzn_fl_assert(!empty($regenReplay['idempotent']) && (int) $regenReplay['statement_id'] === $idE3, 'draft regeneration replay must converge on the same fresh draft');
$issueE2 = $statements->issue($idE3, dzn_u_fix_key('fl-e-reissue'));
dzn_fl_assert($issueE2['state'] === 'issued', 'the regenerated replacement statement must issue');
dzn_fl_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $idE)) === 'reversed', 'the terminally reversed statement must remain immutable history');
$e3Credit = $lifecycle->recordAdjustment($idE3, array(
    'adjustment_type' => 'credit', 'amount_minor' => 10000, 'currency' => 'TOM',
    'effective_date' => substr($now, 0, 10), 'reference_label' => 'FL-E3-CREDIT-TO-ZERO',
    'evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'fl-e3-adjust-zero', 'evidence_at' => $now, 'reason_code' => 'operator_decision',
), 'fl-e3-adj-zero-' . $suffix);
dzn_fl_assert($e3Credit['state'] === 'paid' && $e3Credit['effective_payable_minor'] === 0 && $e3Credit['outstanding_minor'] === 0 && $e3Credit['credit_minor'] === 0, 'a credit adjustment bringing an issued statement to zero outstanding must transition it to paid with zero credit');

// Verifier pass over the complete lifecycle dataset (partials, adjustments, reopen/reissue,
// supersession, event/terminal reversals, credit-to-zero and race rows).
// The shared Phase-J fixture seeds active teacher_principal_links without updating the teachers
// projection column; align the projection before asking the complete production verifier to run.
$wpdb->query("UPDATE {$p}teachers t INNER JOIN {$p}teacher_principal_links l ON l.teacher_id=t.id AND l.status='active' AND l.revoked_at IS NULL SET t.wordpress_user_id=l.wordpress_user_id");
Migrator::maybe_upgrade();
dzn_fl_assert((string) get_option('dzn_platform_schema_version') === '69' && in_array('106_statement_lifecycle_authority', (array) get_option('dzn_platform_completed_migrations', array()), true), 'Migrator verification must accept the complete FIN-014 lifecycle dataset');

// Simulate a pre-106 Schema 68 database carrying a legacy null-amount TOM payment event and
// legacy statement-level cashbook source link, then prove migration 106 backfills versional and
// cash-link lineage, verifies it, reruns idempotently and replays legacy command payloads.
$ePaymentEvent = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_events WHERE statement_id=%d AND event_type='payment_recorded' ORDER BY id LIMIT 1", $idE));
$eReversalEvent = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_events WHERE statement_id=%d AND event_type='payment_reversed' ORDER BY id LIMIT 1", $idE));
dzn_fl_assert($ePaymentEvent !== null && $eReversalEvent !== null, 'legacy migration fixture requires statement E payment and reversal events');
$ePaymentCashTx = (int) $wpdb->get_var($wpdb->prepare("SELECT cash_transaction_id FROM {$p}finance_statement_event_cash_links WHERE event_id=%d", (int) $ePaymentEvent->id));
dzn_fl_assert($ePaymentCashTx > 0, 'legacy migration fixture requires statement E payment cashbook link');
$legacyPaymentPayload = FinanceSupport::payload(array(
    'statement_id' => $idE, 'operation' => 'record_payment', 'paid_at' => $now,
    'method_code' => (string) $ePaymentEvent->method_code,
    'account_label' => $ePaymentEvent->account_label !== null ? (string) $ePaymentEvent->account_label : '',
    'note' => $ePaymentEvent->note !== null ? (string) $ePaymentEvent->note : '',
    'amount_minor' => 10000, 'currency' => 'TOM',
    'evidence_reference_digest' => (string) $ePaymentEvent->evidence_reference_digest,
));
$legacyReversalPayload = FinanceSupport::payload(array(
    'statement_id' => $idE, 'operation' => 'reverse_payment', 'reversed_at' => $now,
    'method_code' => '',
    'account_label' => $eReversalEvent->account_label !== null ? (string) $eReversalEvent->account_label : '',
    'note' => $eReversalEvent->note !== null ? (string) $eReversalEvent->note : '',
    'evidence_reference_digest' => (string) $eReversalEvent->evidence_reference_digest,
));
$eventsTable = $p.'finance_statement_events';
$wpdb->query($wpdb->prepare("UPDATE {$p}finance_cash_source_links SET source_uid=%s WHERE source_domain='teacher_statement' AND leg='payment' AND transaction_id=%d", 'statement:' . $idE, $ePaymentCashTx));
$wpdb->query($wpdb->prepare("UPDATE {$eventsTable} SET amount_minor=NULL,currency=NULL WHERE id=%d", (int) $ePaymentEvent->id));
$wpdb->query("DELETE FROM {$eventsTable} WHERE event_type='adjustment_recorded'");
$wpdb->query($wpdb->prepare("UPDATE {$p}finance_statement_commands SET command_payload_digest=%s WHERE statement_id=%d AND operation='record_payment' AND command_key_digest=%s", $legacyPaymentPayload, $idE, FinanceSupport::key('fl-e-pay-' . $suffix)));
$wpdb->query($wpdb->prepare("UPDATE {$p}finance_statement_commands SET command_payload_digest=%s WHERE statement_id=%d AND operation='reverse_payment' AND command_key_digest=%s", $legacyReversalPayload, $idE, FinanceSupport::key('fl-e-rev-' . $suffix)));
dzn_fl_assert($wpdb->query("DROP TABLE {$p}finance_statement_event_cash_links") !== false && $wpdb->query("DROP TABLE {$p}finance_statement_versions") !== false, 'legacy migration fixture must drop FIN-014 tables');
dzn_fl_assert($wpdb->query("ALTER TABLE {$eventsTable} DROP INDEX event_uid, DROP INDEX command_key_digest_unique, DROP INDEX reverses_event_unique, DROP INDEX statement_event_type") !== false, 'legacy migration fixture must drop FIN-014 event indexes');
dzn_fl_assert($wpdb->query("ALTER TABLE {$eventsTable} DROP COLUMN event_uid, DROP COLUMN command_key_digest, DROP COLUMN adjustment_type, DROP COLUMN adjustment_effective_date, DROP COLUMN reference_label") !== false, 'legacy migration fixture must drop FIN-014 event columns');
$legacyMigrations = array_values(array_filter((array) get_option('dzn_platform_completed_migrations', array()), static fn($id): bool => $id !== '106_statement_lifecycle_authority'));
update_option('dzn_platform_completed_migrations', $legacyMigrations, false);
update_option('dzn_platform_schema_version', '68', false);
Migrator::maybe_upgrade();
dzn_fl_assert((string) get_option('dzn_platform_schema_version') === '69' && in_array('106_statement_lifecycle_authority', (array) get_option('dzn_platform_completed_migrations', array()), true), 'migration 106 must upgrade simulated Schema 68 to Schema 69');
dzn_fl_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s", $p.'finance_statement_versions')) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s", $p.'finance_statement_event_cash_links')) === 1, 'migration 106 must recreate both FIN-014 tables');
$expectedLegacyVersions = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_statements WHERE state IN ('issued','paid','reversed','superseded')"));
dzn_fl_assert(dzn_fl_count('finance_statement_versions') === $expectedLegacyVersions && $expectedLegacyVersions > 0, 'migration 106 must backfill exactly one immutable version per historical issued/paid/reversed/superseded statement');
$legacyLink = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_event_cash_links WHERE event_id=%d", (int) $ePaymentEvent->id));
dzn_fl_assert($legacyLink !== null && (int) $legacyLink->cash_transaction_id === $ePaymentCashTx && (int) $legacyLink->amount_minor === 10000 && (string) $legacyLink->currency === 'TOM' && (string) $legacyLink->leg === 'payment', 'migration 106 must link the legacy null-amount TOM payment event to its exact legacy cashbook transaction');
dzn_fl_assert(FinanceStatementIntegrity::assertLifecycle($idE)['net_paid_minor'] === 0, 'migration 106 backfilled lineage must prove statement E lifecycle integrity');
Migrator::maybe_upgrade();
$legacyVersionsAfterFirst = dzn_fl_count('finance_statement_versions');
$legacyLinksAfterFirst = dzn_fl_count('finance_statement_event_cash_links');
$legacyMigrations = array_values(array_filter((array) get_option('dzn_platform_completed_migrations', array()), static fn($id): bool => $id !== '106_statement_lifecycle_authority'));
update_option('dzn_platform_completed_migrations', $legacyMigrations, false);
update_option('dzn_platform_schema_version', '68', false);
Migrator::maybe_upgrade();
dzn_fl_assert((string) get_option('dzn_platform_schema_version') === '69' && in_array('106_statement_lifecycle_authority', (array) get_option('dzn_platform_completed_migrations', array()), true), 'migration 106 rerun must retain Schema 69');
dzn_fl_assert(dzn_fl_count('finance_statement_versions') === $legacyVersionsAfterFirst && dzn_fl_count('finance_statement_event_cash_links') === $legacyLinksAfterFirst, 'migration 106 rerun must be idempotent without duplicating versions or links');
$legacyPaymentReplay = $payments->record($idE, array(
    'paid_at' => $now, 'method_code' => 'manual_bank_transfer', 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fl-e-payment', 'reason' => 'operator_decision',
), 'fl-e-pay-' . $suffix);
dzn_fl_assert(!empty($legacyPaymentReplay['idempotent']) && $legacyPaymentReplay['amount_minor'] === 10000 && $legacyPaymentReplay['currency'] === 'TOM' && $legacyPaymentReplay['state'] === 'reversed', 'legacy pre-106 payment command must replay idempotently with NULL legacy event amount/currency fallback');
$legacyReversalReplay = $reversals->reverse($idE, array(
    'reversed_at' => $now, 'evidence_at' => (string) $eReversalEvent->evidence_at,
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fl-e-reversal', 'reason_code' => 'operator_decision',
), 'fl-e-rev-' . $suffix);
dzn_fl_assert(!empty($legacyReversalReplay['idempotent']) && $legacyReversalReplay['amount_minor'] === 10000 && $legacyReversalReplay['state'] === 'reversed', 'legacy pre-106 terminal reversal command must replay idempotently with preserved total and legacy payload shape');
dzn_fl_assert(dzn_fl_count('finance_statement_events', 'statement_id=%d', array($idE)) === 4, 'legacy command replay must not append events');

// No out-of-scope credit application/refund event may exist anywhere.
dzn_fl_assert(dzn_fl_count('finance_statement_events', "event_type IN ('credit_applied','credit_refunded')") === 0, 'credit_applied and credit_refunded events must never be written');

echo "finance-statement-lifecycle-runtime: OK\n";
