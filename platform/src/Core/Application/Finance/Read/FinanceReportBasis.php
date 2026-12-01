<?php
namespace Delnavazan\Platform\Core\Application\Finance\Read;

/**
 * The reporting basis of a Finance figure, and the rule that currencies are never added together.
 *
 * A figure is only meaningful with the population it covers and the date it is anchored to:
 *  - `earned` is anchored to the Lesson occurrence date (`finance_lesson_snapshots.occurrence_starts_at_utc`);
 *  - `paid` is anchored to the statement settlement date (`finance_statement_events.occurred_at`).
 *
 * Those two dates answer different questions, so this class also refuses to reduce several currencies
 * to one number: a reader gets one total per currency and has to show them separately.
 */
final class FinanceReportBasis {
    /** Earned figures are population = payable occurrence snapshots, date = the Lesson occurrence date. */
    public const EARNED_BASIS = 'occurrence_date';
    /** Paid figures are population = recorded statement settlements, date = the payment date. */
    public const PAID_BASIS = 'payment_date';

    /** The operator-facing sentence for each basis; a surface never invents its own wording. */
    public const BASIS_LABELS = array(
        'occurrence_date' => 'Occurrence date',
        'payment_date' => 'Payment date',
    );

    /** The label of one basis, or an empty string for an unknown basis instead of a guess. */
    public static function label(string $basis): string {
        return self::BASIS_LABELS[$basis] ?? '';
    }

    /**
     * One total per currency, never a cross-currency total.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<string> $amountKeys
     * @return list<array<string,mixed>> ordered by currency, each carrying its own amount keys
     */
    public static function totalsByCurrency(array $rows, array $amountKeys): array {
        $byCurrency = array();
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            $currency = strtoupper(trim((string) ($row['currency'] ?? '')));
            if (!isset($byCurrency[$currency])) {
                $byCurrency[$currency] = array('currency' => $currency);
                foreach ($amountKeys as $key) { $byCurrency[$currency][$key] = 0; }
            }
            foreach ($amountKeys as $key) { $byCurrency[$currency][$key] += (int) ($row[$key] ?? 0); }
        }
        ksort($byCurrency, SORT_STRING);
        return array_values($byCurrency);
    }

    /** The one currency every total uses, or null when the totals are empty or mixed. */
    public static function singleCurrency(array $totals): ?string {
        $currencies = array();
        foreach ($totals as $row) {
            $currency = strtoupper(trim((string) (is_array($row) ? ($row['currency'] ?? '') : '')));
            if ($currency === '') { return null; }
            $currencies[$currency] = true;
        }
        if (count($currencies) === 1) { return (string) array_key_first($currencies); }
        return null;
    }

    /** `none`, `single` or `mixed`; a surface labels the state instead of silently adding. */
    public static function currencyState(array $totals): string {
        if ($totals === array()) { return 'none'; }
        return self::singleCurrency($totals) === null ? 'mixed' : 'single';
    }
}
