<?php
namespace Delnavazan\Platform\Core\Application\Finance\Read;

use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;
use Delnavazan\Platform\Core\Application\Finance\OperationalCashRule;
use Delnavazan\Platform\Core\Application\Finance\Reporting\StudentReceiptsReportService;
use Delnavazan\Platform\Core\Infrastructure\Repository\OperationalCashRepository;

/**
 * Read-only consolidated Financial Management view for Finance operators.
 *
 * Every figure is read from an existing authoritative ledger or read service. Amounts are exact
 * stored minor units grouped by their recorded currency and are never summed across currencies.
 * Cash collected, outstanding receivables, recorded teacher liabilities/payments and recorded
 * cashbook expenses are labelled with their own basis. Earned revenue and prepaid tuition have no
 * authoritative accounting ledger in this platform and are reported as explicit unavailable
 * states rather than estimated or invented. This class writes nothing and creates no accounting,
 * revenue-recognition or profitability authority.
 */
final class FinanceManagementReadService {
    public const CAPABILITY = 'dzn_view_finance_authority';
    public const PAYMENT_CAPABILITY = 'dzn_view_payment_execution_authority';
    public const CASHBOOK_CAPABILITY = 'dzn_view_cash_ledger';
    public const TIMEZONE = 'Asia/Tehran';

    private string $p;

    public function __construct() {
        global $wpdb;
        $this->p = $wpdb->prefix . 'dzn_';
    }

    /**
     * @return array<string,mixed>
     */
    public function overview(string $month = ''): array {
        FinanceSupport::requireCapability(self::CAPABILITY);
        $period = $this->period($month);
        $tuition = $this->tuitionCollected($period);
        $receivables = $this->outstandingReceivables();
        $teacher = $this->teacherRemuneration();
        $expenses = $this->feesAndExpenses($period);
        $monthly = $this->monthlyPerformance($period['month']);
        $reconciliation = $this->reconciliationStatus();
        $earnedRevenue = $this->earnedRevenueState();
        $prepaidTuition = $this->prepaidTuitionState();
        $sections = array(
            'tuition_collected' => array('label' => 'Tuition collected (cash receipts)', 'state' => $tuition['state']),
            'outstanding_receivables' => array('label' => 'Outstanding receivables', 'state' => $receivables['state']),
            'earned_revenue' => array('label' => 'Earned revenue', 'state' => $earnedRevenue['state']),
            'prepaid_tuition' => array('label' => 'Prepaid tuition for undelivered classes', 'state' => $prepaidTuition['state']),
            'teacher_remuneration' => array('label' => 'Teacher remuneration', 'state' => $teacher['state']),
            'fees_and_expenses' => array('label' => 'Fees and recorded operating expenses', 'state' => $expenses['state']),
            'monthly_performance' => array('label' => 'Monthly performance', 'state' => $monthly['state']),
            'reconciliation' => array('label' => 'Reconciliation status', 'state' => $reconciliation['state']),
        );
        $hasFailure = false;
        $hasLimited = false;
        foreach ($sections as $section) {
            if ($section['state'] === 'read_failed') $hasFailure = true;
            elseif ($section['state'] !== 'available') $hasLimited = true;
        }
        return array(
            'generated_at' => gmdate('c'),
            'period' => $period,
            'read_health' => array(
                'state' => $hasFailure ? 'degraded' : ($hasLimited ? 'limited' : 'ok'),
                'detail' => $hasFailure
                    ? 'One or more sources could not be read. Missing values are reported as unavailable and no financial record was changed.'
                    : ($hasLimited ? 'Some financial distinctions are not recorded by the platform or require a separate capability; those sections report an explicit unavailable or restricted state.' : 'All requested sources were read.'),
                'sections' => $sections,
            ),
            'tuition_collected' => $tuition,
            'outstanding_receivables' => $receivables,
            'earned_revenue' => $earnedRevenue,
            'prepaid_tuition' => $prepaidTuition,
            'teacher_remuneration' => $teacher,
            'fees_and_expenses' => $expenses,
            'monthly_performance' => $monthly,
            'reconciliation' => $reconciliation,
            'projections' => array(
                'profitability' => array(
                    'state' => 'unavailable',
                    'detail' => 'Profitability is not calculated. Earned revenue and complete accrual operating expenses are not recorded by this platform, and cash receipts are not revenue.',
                ),
            ),
        );
    }

    /**
     * @return array{month:string,label:string,timezone:string,start_utc:string,end_utc:string,start_date:string,end_date:string}
     */
    public function period(string $month = ''): array {
        $zone = new \DateTimeZone(self::TIMEZONE);
        $now = new \DateTimeImmutable('now', $zone);
        $requested = trim($month);
        $start = null;
        if ($requested !== '') {
            $candidate = \DateTimeImmutable::createFromFormat('!Y-m', $requested, $zone);
            if ($candidate instanceof \DateTimeImmutable && $candidate->format('Y-m') === $requested) $start = $candidate;
        }
        if (!$start) $start = $now->modify('first day of this month')->setTime(0, 0, 0);
        $end = $start->modify('first day of next month')->setTime(0, 0, 0);
        $utc = new \DateTimeZone('UTC');
        return array(
            'month' => $start->format('Y-m'),
            'label' => $start->format('F Y'),
            'timezone' => self::TIMEZONE,
            'start_utc' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end_utc' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $end->modify('-1 day')->format('Y-m-d'),
        );
    }

    /** @return array<string,mixed> */
    private function tuitionCollected(array $period): array {
        if (!current_user_can(self::PAYMENT_CAPABILITY)) {
            return array(
                'state' => 'restricted',
                'detail' => 'Payment execution view authority is required to read student tuition receipts.',
                'totals' => array(),
            );
        }
        try {
            $report = (new StudentReceiptsReportService())->report(array('month' => $period['month']));
            $totals = array();
            foreach ((array) ($report['totals'] ?? array()) as $row) {
                $totals[] = array(
                    'currency' => $this->currency((string) ($row['currency'] ?? '')),
                    'gross_minor' => (int) ($row['gross_minor'] ?? 0),
                    'refunds_minor' => (int) ($row['refunds_minor'] ?? 0),
                    'net_minor' => (int) ($row['net_minor'] ?? 0),
                );
            }
            $excluded = array();
            foreach ((array) ($report['excluded_totals'] ?? array()) as $row) {
                $excluded[] = array(
                    'currency' => $this->currency((string) ($row['currency'] ?? '')),
                    'gross_minor' => (int) ($row['gross_minor'] ?? 0),
                    'refunds_minor' => (int) ($row['refunds_minor'] ?? 0),
                    'net_minor' => (int) ($row['net_minor'] ?? 0),
                );
            }
            $sources = array();
            foreach ((array) ($report['sources'] ?? array()) as $group) {
                foreach ((array) $group as $source) {
                    if (!is_array($source)) continue;
                    $key = (string) ($source['source_key'] ?? '');
                    $label = (string) ($source['source_label'] ?? $key);
                    if ($key === '' && $label === '') continue;
                    $sources[$key !== '' ? $key : $label] = array('source_key' => $key, 'source_label' => $label);
                }
            }
            ksort($sources);
            return array(
                'state' => 'available',
                'detail' => 'Accepted student settlement and refund evidence (Stripe and recorded offline), grouped by currency. Cash receipts are not earned revenue and this is not a tax invoice.',
                'totals' => $totals,
                'refunds_included' => (bool) ($report['include_refunds'] ?? false),
                'excluded_totals' => $excluded,
                'excluded_row_count' => (int) ($report['excluded_row_count'] ?? 0),
                'sources' => array_values($sources),
                'date_basis' => (string) ($report['date_basis'] ?? ''),
                'period_label' => (string) ($report['period_label'] ?? $period['label']),
                'timezone' => (string) ($report['timezone'] ?? self::TIMEZONE),
                'period_start_utc' => (string) ($report['start_utc'] ?? $period['start_utc']),
                'period_end_utc' => (string) ($report['end_utc'] ?? $period['end_utc']),
            );
        } catch (\Throwable $error) {
            return array(
                'state' => 'read_failed',
                'detail' => 'Tuition receipt evidence could not be read. No financial record was changed.',
                'totals' => array(),
            );
        }
    }

    /** @return array<string,mixed> */
    private function outstandingReceivables(): array {
        if (!current_user_can(self::PAYMENT_CAPABILITY)) {
            return array(
                'state' => 'restricted',
                'detail' => 'Payment execution view authority is required to read outstanding student receivables.',
                'rows' => array(),
            );
        }
        global $wpdb;
        try {
            $rows = $wpdb->get_results(
                "SELECT UPPER(obligation.currency) currency,
                        COALESCE(SUM(obligation.amount_minor),0) amount_minor,
                        COUNT(*) obligation_count,
                        COALESCE(SUM(CASE WHEN obligation.due_at IS NOT NULL AND obligation.due_at<UTC_TIMESTAMP() THEN obligation.amount_minor ELSE 0 END),0) overdue_minor,
                        SUM(CASE WHEN obligation.due_at IS NOT NULL AND obligation.due_at<UTC_TIMESTAMP() THEN 1 ELSE 0 END) overdue_count,
                        COALESCE(SUM(CASE WHEN obligation.due_at IS NULL THEN obligation.amount_minor ELSE 0 END),0) undated_minor,
                        SUM(CASE WHEN obligation.due_at IS NULL THEN 1 ELSE 0 END) undated_count,
                        MIN(CASE WHEN obligation.due_at IS NOT NULL AND obligation.due_at>=UTC_TIMESTAMP() THEN obligation.due_at ELSE NULL END) next_due_at
                 FROM {$this->p}commercial_offer_obligations obligation
                 INNER JOIN {$this->p}commercial_offers offer_row ON offer_row.id=obligation.offer_id
                 LEFT JOIN {$this->p}commercial_obligation_settlements settlement ON settlement.obligation_id=obligation.id AND settlement.provider_mode IN ('live','manual','platform')
                 WHERE settlement.id IS NULL AND obligation.amount_minor>0
                   AND (offer_row.state='accepted' OR (offer_row.state='issued' AND (offer_row.expires_at IS NULL OR offer_row.expires_at>UTC_TIMESTAMP())))
                 GROUP BY obligation.currency ORDER BY obligation.currency"
            );
            if ($wpdb->last_error !== '') throw new \RuntimeException('receivables_unavailable');
            $normalised = array();
            foreach ((array) $rows as $row) {
                $normalised[] = array(
                    'currency' => $this->currency((string) ($row->currency ?? '')),
                    'amount_minor' => (int) ($row->amount_minor ?? 0),
                    'obligation_count' => (int) ($row->obligation_count ?? 0),
                    'overdue_minor' => (int) ($row->overdue_minor ?? 0),
                    'overdue_count' => (int) ($row->overdue_count ?? 0),
                    'undated_minor' => (int) ($row->undated_minor ?? 0),
                    'undated_count' => (int) ($row->undated_count ?? 0),
                    'next_due_at' => $row->next_due_at !== null ? (string) $row->next_due_at : null,
                );
            }
            return array(
                'state' => 'available',
                'detail' => 'Unpaid canonical student obligations on accepted or still-valid issued offers, grouped by currency. A holder recorded live/manual/platform settlement clears the obligation. This is not a forecast or a bad-debt provision.',
                'rows' => $normalised,
            );
        } catch (\Throwable $error) {
            return array(
                'state' => 'read_failed',
                'detail' => 'Outstanding receivables could not be read. Missing values are shown as unavailable; no financial record was changed.',
                'rows' => array(),
            );
        }
    }

    /** @return array<string,mixed> */
    private function earnedRevenueState(): array {
        return array(
            'state' => 'unavailable',
            'detail' => 'The platform does not record a revenue-recognition ledger. Accepted tuition receipts are cash collected, not earned revenue, so no earned-revenue amount is calculated.',
        );
    }

    /** @return array<string,mixed> */
    private function prepaidTuitionState(): array {
        return array(
            'state' => 'unavailable',
            'detail' => 'The platform does not record a deferred-tuition ledger allocating receipts to delivered and undelivered classes. Illustrative allocation estimates are not an accounting ledger and are not used here, so no prepaid-tuition amount is calculated.',
        );
    }

    /** @return array<string,mixed> */
    private function teacherRemuneration(): array {
        global $wpdb;
        try {
            $baseRows = $wpdb->get_results(
                "SELECT COALESCE(correction.corrected_currency,snapshot.currency) currency,
                        COALESCE(SUM(COALESCE(correction.corrected_derived_amount_minor,snapshot.derived_amount_minor)),0) amount_minor,
                        COUNT(DISTINCT snapshot.lesson_id) lesson_count
                 FROM {$this->p}finance_lesson_snapshots snapshot
                 INNER JOIN {$this->p}finance_payability_evaluations evaluation ON evaluation.snapshot_id=snapshot.id AND evaluation.applicable_slot=1 AND evaluation.disposition='payable'
                 LEFT JOIN {$this->p}finance_snapshot_corrections correction ON correction.snapshot_id=snapshot.id AND correction.applicable_slot=1
                 GROUP BY COALESCE(correction.corrected_currency,snapshot.currency)
                 ORDER BY COALESCE(correction.corrected_currency,snapshot.currency)"
            );
            if ($wpdb->last_error !== '') throw new \RuntimeException('teacher_earned_unavailable');
            $bonusRows = $wpdb->get_results(
                "SELECT golden.currency currency,COALESCE(SUM(golden.total_bonus_minor),0) bonus_minor
                 FROM {$this->p}finance_lesson_snapshots snapshot
                 INNER JOIN {$this->p}finance_payability_evaluations evaluation ON evaluation.snapshot_id=snapshot.id AND evaluation.applicable_slot=1 AND evaluation.disposition='payable'
                 LEFT JOIN {$this->p}finance_snapshot_corrections correction ON correction.snapshot_id=snapshot.id AND correction.applicable_slot=1
                 INNER JOIN {$this->p}finance_golden_hour_details golden ON golden.snapshot_version_reference=CONCAT('S',snapshot.id,':C',COALESCE(correction.id,0))
                 GROUP BY golden.currency ORDER BY golden.currency"
            );
            if ($wpdb->last_error !== '') throw new \RuntimeException('teacher_bonus_unavailable');
            $liabilityRows = $wpdb->get_results(
                "SELECT UPPER(statement.currency) currency,
                        COALESCE(SUM(GREATEST(0,GREATEST(0,statement.payable_amount_minor+COALESCE((SELECT SUM(CASE WHEN adjustment.event_type='adjustment_recorded' THEN CASE WHEN adjustment.adjustment_type='debit' THEN COALESCE(adjustment.amount_minor,0) ELSE -COALESCE(adjustment.amount_minor,0) END ELSE 0 END) FROM {$this->p}finance_statement_events adjustment WHERE adjustment.statement_id=statement.id),0))-COALESCE((SELECT SUM(CASE WHEN payment.event_type='payment_recorded' THEN COALESCE(payment.amount_minor,statement.payable_amount_minor) WHEN payment.event_type='payment_reversed' THEN -COALESCE(payment.amount_minor,statement.payable_amount_minor) ELSE 0 END) FROM {$this->p}finance_statement_events payment WHERE payment.statement_id=statement.id),0))),0) amount_minor,
                        COUNT(*) statement_count
                 FROM {$this->p}finance_statements statement
                 WHERE statement.state='issued'
                 GROUP BY statement.currency ORDER BY statement.currency"
            );
            if ($wpdb->last_error !== '') throw new \RuntimeException('teacher_liability_unavailable');
            $paymentRows = $wpdb->get_results(
                "SELECT COALESCE(event.currency,statement.currency) currency,
                        COALESCE(SUM(CASE WHEN event.event_type='payment_recorded'
                                          THEN COALESCE(event.amount_minor,statement.payable_amount_minor)
                                          ELSE -COALESCE(event.amount_minor,statement.payable_amount_minor) END),0) amount_minor,
                        COUNT(DISTINCT CASE WHEN event.event_type='payment_recorded' THEN statement.teacher_id END) teachers,
                        SUM(CASE WHEN event.event_type='payment_recorded' THEN 1 ELSE 0 END) payment_count
                 FROM {$this->p}finance_statement_events event
                 INNER JOIN {$this->p}finance_statements statement ON statement.id=event.statement_id
                 WHERE event.event_type IN ('payment_recorded','payment_reversed')
                 GROUP BY COALESCE(event.currency,statement.currency)
                 ORDER BY COALESCE(event.currency,statement.currency)"
            );
            if ($wpdb->last_error !== '') throw new \RuntimeException('teacher_payment_unavailable');

            $earned = array();
            foreach ((array) $baseRows as $row) {
                $currency = $this->currency((string) ($row->currency ?? ''));
                $earned[$currency] ??= array('currency' => $currency, 'base_minor' => 0, 'bonus_minor' => 0, 'earned_minor' => 0, 'lesson_count' => 0);
                $earned[$currency]['base_minor'] += (int) ($row->amount_minor ?? 0);
                $earned[$currency]['lesson_count'] += (int) ($row->lesson_count ?? 0);
            }
            foreach ((array) $bonusRows as $row) {
                $currency = $this->currency((string) ($row->currency ?? ''));
                $earned[$currency] ??= array('currency' => $currency, 'base_minor' => 0, 'bonus_minor' => 0, 'earned_minor' => 0, 'lesson_count' => 0);
                $earned[$currency]['bonus_minor'] += (int) ($row->bonus_minor ?? 0);
            }
            foreach ($earned as $currency => $facts) {
                $earned[$currency]['earned_minor'] = (int) $facts['base_minor'] + (int) $facts['bonus_minor'];
            }
            $earned = $this->sortByCurrency(array_values($earned));

            $liabilities = array();
            $balances = array();
            foreach ((array) $liabilityRows as $row) {
                $currency = $this->currency((string) ($row->currency ?? ''));
                $amount = (int) ($row->amount_minor ?? 0);
                $liabilities[$currency] = array(
                    'currency' => $currency,
                    'amount_minor' => $amount,
                    'statement_count' => (int) ($row->statement_count ?? 0),
                );
                $balances[$currency] ??= array('currency' => $currency, 'issued_unpaid_minor' => 0, 'recorded_net_payments_minor' => 0);
                $balances[$currency]['issued_unpaid_minor'] += $amount;
            }
            $liabilities = $this->sortByCurrency(array_values($liabilities));

            $payments = array();
            foreach ((array) $paymentRows as $row) {
                $currency = $this->currency((string) ($row->currency ?? ''));
                $amount = (int) ($row->amount_minor ?? 0);
                $payments[$currency] = array(
                    'currency' => $currency,
                    'amount_minor' => $amount,
                    'teachers' => (int) ($row->teachers ?? 0),
                    'payment_count' => (int) ($row->payment_count ?? 0),
                );
                $balances[$currency] ??= array('currency' => $currency, 'issued_unpaid_minor' => 0, 'recorded_net_payments_minor' => 0);
                $balances[$currency]['recorded_net_payments_minor'] += $amount;
            }
            $payments = $this->sortByCurrency(array_values($payments));
            $balances = $this->sortByCurrency(array_values($balances));

            return array(
                'state' => 'available',
                'detail' => 'Recorded payable Lesson snapshots plus committed golden-hour bonuses are anchored to the Lesson occurrence date; recorded statement payments (net of reversals) are anchored to the payment date. Issued unpaid statements are the recorded liability. Occasion-date earned is never subtracted from payment-date paid and currencies are never summed.',
                'earned_basis' => 'Occurrence date',
                'paid_basis' => 'Payment date',
                'earned' => $earned,
                'liabilities' => $liabilities,
                'payments' => $payments,
                'statement_balances' => $balances,
            );
        } catch (\Throwable $error) {
            return array(
                'state' => 'read_failed',
                'detail' => 'Teacher remuneration records could not be read. Missing values are shown as unavailable; no financial record was changed.',
                'earned' => array(),
                'liabilities' => array(),
                'payments' => array(),
                'statement_balances' => array(),
            );
        }
    }

    /** @return array<string,mixed> */
    private function feesAndExpenses(array $period): array {
        if (!current_user_can(self::CASHBOOK_CAPABILITY)) {
            return array(
                'state' => 'restricted',
                'detail' => 'Academy ledger view authority is required to read recorded cashbook fees and operating expenses.',
                'rows' => array(),
                'pending_fee_payments' => null,
            );
        }
        global $wpdb;
        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT UPPER(ledger.currency) currency,COALESCE(NULLIF(ledger.effective_category,''),'Uncategorised') category,
                        COALESCE(SUM(CAST(ledger.amount_minor AS SIGNED)*(0-ledger.direction)),0) amount_minor,COUNT(*) row_count
                 FROM (
                    SELECT cash_tx.*,CASE WHEN cash_tx.transaction_kind='reversal' THEN original.transaction_kind ELSE cash_tx.transaction_kind END effective_kind,
                           CASE WHEN cash_tx.transaction_kind='reversal' THEN original.category ELSE cash_tx.category END effective_category
                    FROM {$this->p}finance_cash_transactions cash_tx
                    LEFT JOIN {$this->p}finance_cash_transactions original ON original.id=cash_tx.reverses_transaction_id
                    WHERE cash_tx.transaction_date BETWEEN %s AND %s
                 ) ledger
                 WHERE ledger.effective_kind='expense'
                 GROUP BY UPPER(ledger.currency),COALESCE(NULLIF(ledger.effective_category,''),'Uncategorised')
                 ORDER BY UPPER(ledger.currency),COALESCE(NULLIF(ledger.effective_category,''),'Uncategorised')",
                $period['start_date'], $period['end_date']
            ));
            if ($wpdb->last_error !== '') throw new \RuntimeException('expenses_unavailable');
            $pending = $wpdb->get_var(
                "SELECT COUNT(*) FROM {$this->p}finance_cash_source_links payment_link
                 LEFT JOIN {$this->p}finance_cash_source_links fee_link
                   ON fee_link.source_domain=payment_link.source_domain
                  AND fee_link.source_uid=payment_link.source_uid
                  AND fee_link.leg='fee'
                 WHERE payment_link.leg='payment' AND payment_link.fee_state='pending' AND fee_link.id IS NULL"
            );
            if ($wpdb->last_error !== '') throw new \RuntimeException('fees_unavailable');
            $normalised = array();
            foreach ((array) $rows as $row) {
                $category = (string) ($row->category ?? 'Uncategorised');
                $normalised[] = array(
                    'currency' => $this->currency((string) ($row->currency ?? '')),
                    'category' => $category,
                    'amount_minor' => (int) ($row->amount_minor ?? 0),
                    'row_count' => (int) ($row->row_count ?? 0),
                    'is_payment_fees' => strcasecmp($category, 'Payment fees') === 0,
                );
            }
            return array(
                'state' => 'available',
                'detail' => 'Recorded cashbook expense transactions dated by recorded transaction date for the selected month, including recorded payment-processing fees. This is not a complete accrual expense ledger: unrecorded or unreconciled operating expenses may exist. It includes recorded Teacher statement payments, so it is not additive with the Teacher remuneration section. Originals and their reversals are netted by effective category and every currency stays separate.',
                'rows' => $normalised,
                'pending_fee_payments' => (int) $pending,
            );
        } catch (\Throwable $error) {
            return array(
                'state' => 'read_failed',
                'detail' => 'Recorded cashbook fees and operating expenses could not be read. Missing values are shown as unavailable; no financial record was changed.',
                'rows' => array(),
                'pending_fee_payments' => null,
            );
        }
    }

    /** @return array<string,mixed> */
    private function monthlyPerformance(string $month): array {
        if (!current_user_can(self::PAYMENT_CAPABILITY)) {
            return array(
                'state' => 'restricted',
                'detail' => 'Payment execution view authority is required to read monthly student payment activity.',
            );
        }
        try {
            $activity = (new FinanceAdminReadService())->monthlyActivity($month);
            return array(
                'state' => 'available',
                'detail' => 'Online Stripe student receipts/refunds and recorded teacher payments (net of reversals) for the calendar month; recorded offline/manual student receipts are shown in Tuition collected. Month boundaries follow the WordPress timezone reported below; cash and accrual bases are not mixed.',
                'month' => (string) ($activity['month'] ?? $month),
                'period_label' => (string) ($activity['period_label'] ?? $month),
                'period_start_utc' => (string) ($activity['period_start_utc'] ?? ''),
                'period_end_utc' => (string) ($activity['period_end_utc'] ?? ''),
                'timezone' => (string) ($activity['timezone'] ?? ''),
                'students_paid' => (int) ($activity['students_paid'] ?? 0),
                'student_receipts' => (array) ($activity['student_receipts'] ?? array()),
                'teacher_payments' => (array) ($activity['teacher_payments'] ?? array()),
                'teacher_payments_available' => (bool) ($activity['teacher_payments_available'] ?? false),
            );
        } catch (\Throwable $error) {
            return array(
                'state' => 'read_failed',
                'detail' => 'Monthly payment activity could not be read. Missing values are shown as unavailable; no financial record was changed.',
            );
        }
    }

    /** @return array<string,mixed> */
    private function reconciliationStatus(): array {
        global $wpdb;
        $finance = array(
            'state' => 'available',
            'detail' => 'Open finance exceptions and the latest reconciliation run are read-only records. Cashbook reconciliation shows the most recent recorded statement comparison per account; a missing reconciliation is not proof of agreement.',
            'open_exceptions' => array(),
            'open_exception_count' => 0,
            'latest_run' => null,
        );
        $cash = array(
            'state' => current_user_can(self::CASHBOOK_CAPABILITY) ? 'available' : 'restricted',
            'detail' => current_user_can(self::CASHBOOK_CAPABILITY)
                ? 'Most recent recorded cashbook statement comparison per active account, plus the current recorded cashbook balance. Each account keeps its own currency.'
                : 'Academy ledger view authority is required to read cashbook reconciliation status.',
            'accounts' => array(),
        );
        try {
            $rows = $wpdb->get_results(
                "SELECT exception.reason_code,exception.severity,COUNT(*) exception_count
                 FROM {$this->p}finance_exceptions exception
                 WHERE exception.state='open'
                 GROUP BY exception.reason_code,exception.severity
                 ORDER BY exception_count DESC,exception.reason_code,exception.severity"
            );
            if ($wpdb->last_error !== '') throw new \RuntimeException('exceptions_unavailable');
            $open = array();
            $total = 0;
            foreach ((array) $rows as $row) {
                $count = (int) ($row->exception_count ?? 0);
                $total += $count;
                $open[] = array(
                    'reason_code' => (string) ($row->reason_code ?? ''),
                    'severity' => (string) ($row->severity ?? ''),
                    'count' => $count,
                );
            }
            $finance['open_exceptions'] = $open;
            $finance['open_exception_count'] = $total;

            $run = $wpdb->get_row(
                "SELECT run.id,run.reference_code,run.state,run.failure_reason_code,run.period_start_utc,run.period_end_utc,
                        run.line_count,run.matched_count,run.mismatch_count,run.unresolved_count,run.created_at
                 FROM {$this->p}finance_reconciliation_runs run
                 ORDER BY run.created_at DESC,run.id DESC LIMIT 1"
            );
            if ($wpdb->last_error !== '') throw new \RuntimeException('reconciliation_run_unavailable');
            if ($run) {
                $finance['latest_run'] = array(
                    'id' => (int) ($run->id ?? 0),
                    'reference_code' => $run->reference_code !== null ? (string) $run->reference_code : null,
                    'state' => (string) ($run->state ?? ''),
                    'failure_reason_code' => $run->failure_reason_code !== null ? (string) $run->failure_reason_code : null,
                    'period_start_utc' => (string) ($run->period_start_utc ?? ''),
                    'period_end_utc' => (string) ($run->period_end_utc ?? ''),
                    'line_count' => (int) ($run->line_count ?? 0),
                    'matched_count' => (int) ($run->matched_count ?? 0),
                    'mismatch_count' => (int) ($run->mismatch_count ?? 0),
                    'unresolved_count' => (int) ($run->unresolved_count ?? 0),
                    'created_at' => (string) ($run->created_at ?? ''),
                );
            } else {
                $finance['latest_run'] = array('state' => 'no_run_recorded');
            }
        } catch (\Throwable $error) {
            $finance['state'] = 'read_failed';
            $finance['detail'] = 'Finance reconciliation records could not be read. Missing values are shown as unavailable; no financial record was changed.';
        }

        if ($cash['state'] === 'available') {
            try {
                $repository = new OperationalCashRepository();
                $accounts = $repository->accounts();
                if ($wpdb->last_error !== '') throw new \RuntimeException('cash_accounts_unavailable');
                $normalised = array();
                foreach ((array) $accounts as $account) {
                    $accountId = (int) ($account->id ?? 0);
                    $accountKey = (string) ($account->account_key ?? '');
                    $meta = OperationalCashRule::account($accountKey);
                    $balance = $repository->balance($accountId);
                    if ($wpdb->last_error !== '') throw new \RuntimeException('cash_balance_unavailable');
                    $reconciliations = $repository->reconciliations($accountId);
                    if ($wpdb->last_error !== '') throw new \RuntimeException('cash_reconciliation_unavailable');
                    $latest = $reconciliations ? $reconciliations[0] : null;
                    $difference = $latest !== null && $latest->difference_minor !== null ? (int) $latest->difference_minor : null;
                    $normalised[] = array(
                        'account_key' => $accountKey,
                        'label' => (string) ($meta['label'] ?? $accountKey),
                        'currency' => $this->currency((string) ($meta['currency'] ?? ($account->currency ?? ''))),
                        'recorded_balance_minor' => $balance,
                        'latest_as_of_date' => $latest !== null ? (string) ($latest->as_of_date ?? '') : null,
                        'statement_balance_minor' => $latest !== null && $latest->statement_balance_minor !== null ? (int) $latest->statement_balance_minor : null,
                        'difference_minor' => $difference,
                        'reconciliation_state' => $latest === null
                            ? 'never_reconciled'
                            : ($difference === null ? 'reported_without_difference' : ($difference === 0 ? 'reconciled_no_difference' : 'statement_difference')),
                    );
                }
                $cash['accounts'] = $normalised;
            } catch (\Throwable $error) {
                $cash['state'] = 'read_failed';
                $cash['detail'] = 'Cashbook reconciliation status could not be read. Missing values are shown as unavailable; no financial record was changed.';
                $cash['accounts'] = array();
            }
        }

        $state = ($finance['state'] === 'read_failed' || $cash['state'] === 'read_failed')
            ? 'read_failed'
            : (($cash['state'] === 'restricted') ? 'restricted' : 'available');
        return array(
            'state' => $state,
            'detail' => $cash['state'] === 'restricted'
                ? 'Finance reconciliation records are shown; cashbook reconciliation is restricted because the Academy ledger view capability is required.'
                : 'Finance exceptions, latest reconciliation run and cashbook account reconciliation status are shown per their own scopes; none is repaired here.',
            'finance' => $finance,
            'cashbook' => $cash,
        );
    }

    private function currency(string $currency): string {
        $normalised = strtoupper(trim($currency));
        return $normalised !== '' ? $normalised : 'UNSPECIFIED';
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function sortByCurrency(array $rows): array {
        usort($rows, static fn(array $a, array $b): int => strcmp((string) ($a['currency'] ?? ''), (string) ($b['currency'] ?? '')));
        return $rows;
    }
}
