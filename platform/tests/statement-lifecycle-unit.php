<?php
/**
 * Pure FIN-014 statement lifecycle balance and vocabulary proof.
 *
 * No WordPress, database or network: it loads the real Finance vocabulary, idempotency boundary and
 * pure statement ledger and proves partial payments, underpayment/overpayment, debit/credit
 * adjustments, payment-event reversal, cross-currency/lineage refusals and immutable version digests.
 */
if (!function_exists('wp_salt')) { function wp_salt(string $scheme = ''): string { return 'statement-lifecycle-unit-' . $scheme; } }
$root = dirname(__DIR__);
require $root . '/src/Core/Application/Finance/FinanceRefusalException.php';
require $root . '/src/Core/Application/Finance/FinanceIdempotency.php';
require $root . '/src/Core/Application/Finance/FinanceRule.php';
require $root . '/src/Core/Application/Finance/FinanceSupport.php';
require $root . '/src/Core/Application/Finance/Integrity/FinanceStatementLedger.php';

use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementLedger;

$fail = 0;
$assert = static function (bool $condition, string $message) use (&$fail): void {
    if (!$condition) { $fail++; fwrite(STDERR, "statement-lifecycle-unit: FAIL — {$message}\n"); }
};
$refusal = static function (callable $call, string $expected, string $message) use ($assert): void {
    $caught = null;
    try { $call(); } catch (Throwable $error) { $caught = $error; }
    $assert($caught !== null && $caught->getMessage() === $expected, $message . ' (got ' . ($caught === null ? 'no refusal' : $caught->getMessage()) . ')');
};
$statement = static function (string $state = 'issued', int $payable = 10000, string $currency = 'TOM'): object {
    return (object) array('id' => 7, 'state' => $state, 'payable_amount_minor' => $payable, 'currency' => $currency);
};
$event = static function (int $id, string $type, array $extra = array()): object {
    return (object) array_merge(array('id' => $id, 'event_type' => $type, 'amount_minor' => null, 'currency' => 'TOM', 'reverses_event_id' => null, 'adjustment_type' => null, 'adjustment_effective_date' => null), $extra);
};

// Vocabulary: the FIN-014 events and commands exist; credit application/refund are out of scope.
$assert(in_array('statement_reopened', FinanceRule::STATEMENT_EVENT_TYPES, true), 'statement_reopened must be a declared event');
$assert(in_array('adjustment_recorded', FinanceRule::STATEMENT_EVENT_TYPES, true), 'adjustment_recorded must be a declared event');
$assert(array_values(array_intersect(array('credit_applied', 'credit_refunded'), FinanceRule::STATEMENT_EVENT_TYPES)) === array(), 'credit_applied/credit_refunded must never be declared');
$assert(FinanceRule::commandSuccessState('record_adjustment') === 'recorded' && FinanceRule::commandSuccessState('reopen') === 'draft' && FinanceRule::commandSuccessState('regenerate_draft') === 'recorded', 'adjustment/reopen/draft-regeneration command success states must be declared');
$assert(FinanceRule::commandSuccessState('record_payment') === 'recorded' && FinanceRule::commandSuccessState('reverse_payment') === 'recorded', 'partial-capable payment and reversal commands must record the operation-level recorded state');
$assert(FinanceRule::commandOutcomeStates('record_payment') === array('recorded', 'paid') && FinanceRule::commandOutcomeStates('reverse_payment') === array('recorded', 'reversed'), 'payment and reversal replay must accept legacy paid/reversed outcomes alongside recorded');
$assert(in_array('finance_statement_versions', FinanceRule::TABLES, true) && in_array('finance_statement_event_cash_links', FinanceRule::TABLES, true), 'FIN-014 tables must be declared');
$assert(FinanceRule::STATEMENT_ADJUSTMENT_TYPES === array('debit', 'credit'), 'adjustment types must be signed debit/credit only');

// Partial payment: underpayment remains explicit outstanding liability.
$partial = FinanceStatementLedger::balances($statement('issued'), array(
    $event(1, 'payment_recorded', array('amount_minor' => 4000)),
));
$assert($partial['net_paid_minor'] === 4000 && $partial['outstanding_minor'] === 6000 && $partial['credit_minor'] === 0 && $partial['effective_payable_minor'] === 10000, 'first partial payment must leave explicit outstanding liability');

// Full sequence: two partial events settle the effective payable exactly.
$full = FinanceStatementLedger::balances($statement('paid'), array(
    $event(1, 'payment_recorded', array('amount_minor' => 4000)),
    $event(2, 'payment_recorded', array('amount_minor' => 6000)),
));
$assert($full['net_paid_minor'] === 10000 && $full['outstanding_minor'] === 0 && $full['credit_minor'] === 0, 'two partial payments must settle the statement exactly');

// Overpayment becomes explicit recoverable credit; it is never auto-applied or refunded.
$over = FinanceStatementLedger::balances($statement('paid'), array(
    $event(1, 'payment_recorded', array('amount_minor' => 12000)),
));
$assert($over['net_paid_minor'] === 12000 && $over['outstanding_minor'] === 0 && $over['credit_minor'] === 2000, 'overpayment must be explicit credit_minor');

// Adjustments: debit raises effective payable, credit lowers it, net is signed.
$debit = FinanceStatementLedger::balances($statement('issued'), array(
    $event(1, 'adjustment_recorded', array('amount_minor' => 1500, 'adjustment_type' => 'debit', 'adjustment_effective_date' => '2027-01-02')),
));
$assert($debit['adjustments_net_minor'] === 1500 && $debit['effective_payable_minor'] === 11500 && $debit['outstanding_minor'] === 11500, 'debit adjustment must increase effective payable');
$credit = FinanceStatementLedger::balances($statement('issued'), array(
    $event(1, 'adjustment_recorded', array('amount_minor' => 500, 'adjustment_type' => 'credit', 'adjustment_effective_date' => '2027-01-02')),
));
$assert($credit['adjustments_net_minor'] === -500 && $credit['effective_payable_minor'] === 9500 && $credit['outstanding_minor'] === 9500, 'credit adjustment must reduce effective payable');

// Reversal of one exact payment event preserves the other and restores liability.
$events = array(
    $event(1, 'payment_recorded', array('amount_minor' => 4000)),
    $event(2, 'payment_recorded', array('amount_minor' => 6000)),
    $event(3, 'payment_reversed', array('amount_minor' => 4000, 'reverses_event_id' => 1)),
);
$reversed = FinanceStatementLedger::assertEvents($statement('issued'), $events);
$assert($reversed['net_paid_minor'] === 6000 && $reversed['outstanding_minor'] === 4000 && $reversed['payment_count'] === 2 && $reversed['reversal_count'] === 1, 'reversing one payment event must restore only its amount to outstanding liability');

// Reversal that still covers the effective payable leaves zero outstanding (explicit credit possible).
$creditAfterReversal = FinanceStatementLedger::balances($statement('paid'), array(
    $event(1, 'payment_recorded', array('amount_minor' => 2000)),
    $event(2, 'payment_recorded', array('amount_minor' => 5000)),
    $event(3, 'payment_recorded', array('amount_minor' => 5000)),
    $event(4, 'payment_reversed', array('amount_minor' => 2000, 'reverses_event_id' => 1)),
));
$assert($creditAfterReversal['net_paid_minor'] === 10000 && $creditAfterReversal['outstanding_minor'] === 0, 'remaining payments covering the payable must leave zero outstanding');

// Reversal lineage and currency refusals fail closed.
$refusal(static fn() => FinanceStatementLedger::assertEvents($statement(), array($event(1, 'payment_reversed', array('amount_minor' => 4000, 'reverses_event_id' => 99)))), 'statement_derivation_mismatch', 'reversal naming an absent payment event must fail closed');
$refusal(static fn() => FinanceStatementLedger::assertEvents($statement(), array(
    $event(1, 'payment_recorded', array('amount_minor' => 4000)),
    $event(2, 'payment_reversed', array('amount_minor' => 4000, 'reverses_event_id' => 1)),
    $event(3, 'payment_reversed', array('amount_minor' => 4000, 'reverses_event_id' => 1)),
)), 'statement_derivation_mismatch', 'one payment event may be reversed only once');
$refusal(static fn() => FinanceStatementLedger::assertEvents($statement(), array(
    $event(1, 'payment_recorded', array('amount_minor' => 4000)),
    $event(2, 'payment_reversed', array('amount_minor' => 3000, 'reverses_event_id' => 1)),
)), 'statement_totals_mismatch', 'a reversal must equal its original payment amount');
$refusal(static fn() => FinanceStatementLedger::assertEvents($statement('issued', 10000, 'TOM'), array(
    $event(1, 'adjustment_recorded', array('amount_minor' => 100, 'adjustment_type' => 'credit', 'adjustment_effective_date' => '2027-01-02', 'currency' => 'AUD')),
)), 'currency_mismatch_for_statement', 'cross-currency adjustment must fail closed');
$refusal(static fn() => FinanceStatementLedger::assertEvents($statement('draft'), array(
    $event(1, 'payment_recorded', array('amount_minor' => 4000)),
)), 'statement_derivation_mismatch', 'draft/terminal statements may not carry settlement events');
$refusal(static fn() => FinanceStatementLedger::assertEvents($statement('issued', 10000, 'TOM'), array(
    $event(1, 'adjustment_recorded', array('amount_minor' => 12000, 'adjustment_type' => 'credit', 'adjustment_effective_date' => '2027-01-02')),
)), 'statement_totals_mismatch', 'a credit adjustment may not take effective payable below zero');
$refusal(static fn() => FinanceStatementLedger::assertEvents($statement('paid'), array(
    $event(1, 'payment_recorded', array('amount_minor' => 4000)),
)), 'statement_totals_mismatch', 'a paid statement must have zero outstanding after its events');

// Immutable version digest is deterministic and sensitive to every material field.
$versionValues = array(
    'statement_id' => 7, 'version_number' => 1, 'state' => 'issued', 'currency' => 'TOM',
    'payable_amount_minor' => 10000, 'adjustments_net_minor' => 0, 'net_paid_minor' => 4000,
    'effective_payable_minor' => 10000, 'outstanding_minor' => 6000, 'credit_minor' => 0,
    'line_count' => 2, 'lines_digest' => str_repeat('a', 64), 'derivation_digest' => str_repeat('b', 64),
    'source_version_id' => null, 'event_id' => 11, 'issued_at' => '2027-01-02 00:00:00',
);
$digest = FinanceStatementLedger::versionDigest($versionValues);
$assert(preg_match('/^[0-9a-f]{64}$/D', $digest) === 1, 'version digest must be a sha256 hex string');
$assert(hash_equals($digest, FinanceStatementLedger::versionDigest($versionValues)), 'version digest must be deterministic');
$changed = $versionValues; $changed['outstanding_minor'] = 5999;
$assert(!hash_equals($digest, FinanceStatementLedger::versionDigest($changed)), 'version digest must bind outstanding balance');
$assert(FinanceStatementLedger::versionDigestMatches($versionValues + array('version_digest' => $digest)), 'version digest matcher must accept its own digest');
$assert(!FinanceStatementLedger::versionDigestMatches($versionValues + array('version_digest' => str_repeat('c', 64))), 'version digest matcher must reject tampering');

if ($fail > 0) { fwrite(STDERR, "statement-lifecycle-unit: {$fail} failure(s)\n"); exit(1); }
echo "statement-lifecycle-unit: OK\n";
