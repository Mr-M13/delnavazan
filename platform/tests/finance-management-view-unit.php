<?php
/**
 * Unit contract for FinanceManagementReadService.
 *
 * The fake database returns canonical-shaped rows and records every SQL statement. It proves the
 * consolidated view keeps AUD and TOM separate, reports recorded teacher liabilities/payments on
 * their own bases, reports fees/expenses coherently, keeps unavailable accounting distinctions
 * explicit, is read-only, and degrades to read_failed when a source query fails.
 */
namespace {
    if (!function_exists('current_user_can')) {
        function current_user_can(string $capability): bool { return !empty($GLOBALS['dzn_mgmt_caps'][$capability]); }
    }
    if (!function_exists('wp_timezone')) {
        function wp_timezone(): DateTimeZone { return new DateTimeZone('UTC'); }
    }

    final class DznFinanceManagementFakeWpdb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public string $failOn = '';
        public bool $noReconciliationRun = false;
        /** @var list<string> */
        public array $queries = [];
        private function resetError(string $query): void { $this->queries[] = $query; $this->last_error = ($this->failOn !== '' && str_contains($query, $this->failOn)) ? 'simulated read failure' : ''; }
        public function prepare(string $query, ...$args): string { $this->queries[] = $query; return $query; }
        public function get_results(string $query): array {
            $this->resetError($query);
            if ($this->last_error !== '') return [];
            if (str_contains($query, 'settlement.settled_at>=%s')) {
                return [(object) ['transaction_at'=>'2026-11-05 10:00:00','amount_minor'=>10000,'currency'=>'AUD','provider_mode'=>'live','provider_key'=>'stripe','processing_state'=>'accepted','student_name'=>'Student A','student_reference'=>'DZN-STU-000001','course_name'=>'Setar','offer_reference'=>'OFF-1','obligation_sequence'=>1,'reference_code'=>'SET-1','authority'=>'standard']];
            }
            if (str_contains($query, 'FROM wp_dzn_intro_payment_obligations obligation') && str_contains($query, 'obligation.paid_at IS NOT NULL')) {
                return [(object) ['transaction_at'=>'2026-11-06 11:00:00','amount_minor'=>300000,'currency'=>'TOM','provider_mode'=>'manual','provider_key'=>'manual','processing_state'=>'accepted','student_name'=>'Student B','student_reference'=>'DZN-STU-000002','course_name'=>'Setar','offer_reference'=>'INT-1','obligation_sequence'=>1,'reference_code'=>'SET-2','authority'=>'intro']];
            }
            if (str_contains($query, "evidence.evidence_kind='refund'") && str_contains($query, 'commercial_payment_evidence evidence')) {
                if (str_contains($query, 'refunds_minor') && str_contains($query, 'GROUP BY evidence.currency') && !str_contains($query, 'transaction_at')) {
                    return [(object) ['currency'=>'AUD','refunds_minor'=>1000]];
                }
                return [(object) ['transaction_at'=>'2026-11-10 09:00:00','amount_minor'=>1000,'currency'=>'AUD','provider_mode'=>'live','provider_key'=>'stripe','processing_state'=>'accepted','student_name'=>'Student A','student_reference'=>'DZN-STU-000001','course_name'=>'Setar','offer_reference'=>'OFF-1','obligation_sequence'=>1,'reference_code'=>'REF-1','authority'=>'standard']];
            }
            if (str_contains($query, 'intro_payment_events event') && str_contains($query, "event.event_kind='refund_recorded'")) return [];
            if (str_contains($query, 'UPPER(obligation.currency) currency')) {
                return [
                    (object) ['currency'=>'AUD','amount_minor'=>5000,'obligation_count'=>2,'overdue_minor'=>2000,'overdue_count'=>1,'undated_minor'=>0,'undated_count'=>0,'next_due_at'=>'2026-12-15 00:00:00'],
                    (object) ['currency'=>'TOM','amount_minor'=>400000,'obligation_count'=>1,'overdue_minor'=>0,'overdue_count'=>0,'undated_minor'=>400000,'undated_count'=>1,'next_due_at'=>null],
                ];
            }
            if (str_contains($query, 'COUNT(DISTINCT snapshot.lesson_id) lesson_count')) {
                return [
                    (object) ['currency'=>'TOM','amount_minor'=>500000,'lesson_count'=>4],
                    (object) ['currency'=>'USD','amount_minor'=>100,'lesson_count'=>1],
                ];
            }
            if (str_contains($query, 'finance_golden_hour_details golden')) {
                return [(object) ['currency'=>'TOM','bonus_minor'=>50000]];
            }
            if (str_contains($query, "WHERE statement.state='issued'")) {
                return [
                    (object) ['currency'=>'TOM','amount_minor'=>400000,'statement_count'=>2],
                    (object) ['currency'=>'AUD','amount_minor'=>1000,'statement_count'=>1],
                ];
            }
            if (str_contains($query, "GREATEST(0,GREATEST(0,statement.payable_amount_minor")) {
                return [
                    (object) ['currency'=>'TOM','amount_minor'=>400000,'statement_count'=>2],
                    (object) ['currency'=>'AUD','amount_minor'=>1000,'statement_count'=>1],
                ];
            }
            if (str_contains($query, "event.event_type IN ('payment_recorded','payment_reversed')")) {
                if (str_contains($query, 'event.occurred_at>=%s')) return [(object) ['currency'=>'TOM','amount_minor'=>300000,'teachers'=>2]];
                return [
                    (object) ['currency'=>'TOM','amount_minor'=>300000,'teachers'=>2,'payment_count'=>2],
                    (object) ['currency'=>'AUD','amount_minor'=>500,'teachers'=>1,'payment_count'=>1],
                ];
            }
            if (str_contains($query, "evidence_kind='success'") && str_contains($query, 'commercial_payment_evidence')) {
                return [
                    (object) ['currency'=>'AUD','gross_minor'=>13000,'students'=>2],
                    (object) ['currency'=>'TOM','gross_minor'=>300000,'students'=>1],
                ];
            }
            if (str_contains($query, "evidence_kind='refund'") && str_contains($query, 'commercial_payment_evidence refund')) {
                return [(object) ['currency'=>'AUD','refunds_minor'=>1000]];
            }
            if (str_contains($query, "event_kind='payment_succeeded'") && str_contains($query, 'intro_payment_events')) return [];
            if (str_contains($query, "event_kind='refund_recorded'") && str_contains($query, 'intro_payment_events')) return [];
            if (str_contains($query, "event_type='payment_recorded'") && str_contains($query, 'finance_statement_events')) {
                return [(object) ['currency'=>'TOM','amount_minor'=>300000,'teachers'=>2]];
            }
            if (str_contains($query, 'WHERE ledger.effective_kind=')) {
                return [
                    (object) ['currency'=>'AUD','category'=>'Payment fees','amount_minor'=>1200,'row_count'=>3],
                    (object) ['currency'=>'TOM','category'=>'Teacher statements','amount_minor'=>300000,'row_count'=>1],
                ];
            }
            if (str_contains($query, 'FROM wp_dzn_finance_exceptions exception')) {
                return [(object) ['reason_code'=>'reconciliation_finding_open','severity'=>'high','exception_count'=>3]];
            }
            if (str_contains($query, 'FROM wp_dzn_finance_cash_accounts') && str_contains($query, 'active=1')) {
                return [(object) ['id'=>1,'account_key'=>'iran','currency'=>'TOM']];
            }
            if (str_contains($query, 'FROM wp_dzn_finance_cash_reconciliations')) {
                return [(object) ['as_of_date'=>'2026-11-30','system_balance_minor'=>1000000,'statement_balance_minor'=>1000000,'difference_minor'=>0]];
            }
            if (str_contains($query, 'FROM wp_dzn_finance_statement_events event') && str_contains($query, "event.event_type IN ('payment_recorded','payment_reversed')") && str_contains($query, 'WHERE event.event_type IN')) {
                return [(object) ['currency'=>'TOM','amount_minor'=>300000,'teachers'=>2]];
            }
            return [];
        }
        public function get_row(string $query): ?object {
            $this->resetError($query);
            if ($this->last_error !== '') return null;
            if (str_contains($query, 'finance_reconciliation_runs run')) {
                if ($this->noReconciliationRun) return null;
                return (object) ['id'=>9,'reference_code'=>'REC-9','state'=>'completed','failure_reason_code'=>null,'period_start_utc'=>'2026-11-01 00:00:00','period_end_utc'=>'2026-12-01 00:00:00','line_count'=>4,'matched_count'=>4,'mismatch_count'=>0,'unresolved_count'=>0,'created_at'=>'2026-12-01 00:00:00'];
            }
            return null;
        }
        public function get_var(string $query) {
            $this->resetError($query);
            if ($this->last_error !== '') return null;
            if (str_contains($query, 'paid_students')) return 3;
            if (str_contains($query, 'finance_cash_source_links payment_link')) {
                if (str_contains($query, "payment_link.leg='payment' AND payment_link.fee_state='pending' AND fee_link.id IS NULL") && str_contains($query, "fee_link.leg='fee'")) return 2;
                return 999;
            }
            if (str_contains($query, 'finance_cash_source_links')) return 999;
            if (str_contains($query, 'SUM(CAST(amount_minor AS SIGNED)*direction)') && str_contains($query, 'account_id=%d')) return 1000000;
            return null;
        }
    }

    require_once dirname(__DIR__) . '/src/Core/Application/Finance/FinanceSupport.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/FinanceIdempotency.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/FinanceRule.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/OperationalCashRule.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/Pricing/PricingMoney.php';
    require_once dirname(__DIR__) . '/src/Core/Application/PaymentProvenance.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/Reporting/StudentReceiptsReportService.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/Read/FinanceAdminReadService.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/Read/FinanceManagementReadService.php';
    require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/OperationalCashRepository.php';

    use Delnavazan\Platform\Core\Application\Finance\Read\FinanceManagementReadService;

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
    $containsQuery = static function (array $queries, string $needle, string $message) use ($assert): void {
        foreach ($queries as $query) if (str_contains($query, $needle)) return;
        $assert(false, $message);
    };

    global $wpdb;
    $GLOBALS['dzn_mgmt_caps'] = [
        'dzn_view_finance_authority' => true,
        'dzn_view_payment_execution_authority' => true,
        'dzn_view_cash_ledger' => true,
        'dzn_view_recurring_authority' => true,
    ];
    $wpdb = new DznFinanceManagementFakeWpdb();
    $service = new FinanceManagementReadService();
    $overview = $service->overview('2026-11');

    $assert($overview['period']['month'] === '2026-11' && $overview['period']['timezone'] === 'Asia/Tehran', 'The requested reporting month and timezone must be preserved.');
    $assert($overview['period']['start_utc'] === '2026-10-31 20:30:00' && $overview['period']['end_utc'] === '2026-11-30 20:30:00', 'The Asia/Tehran month must map to exact half-open UTC bounds.');
    $currentMonth = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m');
    $assert($service->period('not-a-month')['month'] === $currentMonth && $service->period('2026-13')['month'] === $currentMonth, 'An invalid or malformed month must fall back to the current Asia/Tehran month, never throw or invent bounds.');

    $tuition = $overview['tuition_collected'];
    $assert($tuition['state'] === 'available' && count($tuition['totals']) === 2, 'Tuition receipts must be available per currency.');
    $byCurrency = array();
    foreach ($tuition['totals'] as $row) $byCurrency[$row['currency']] = $row;
    $assert($byCurrency['AUD']['gross_minor'] === 10000 && $byCurrency['AUD']['refunds_minor'] === 1000 && $byCurrency['AUD']['net_minor'] === 9000, 'AUD receipts must net only AUD evidence.');
    $assert($byCurrency['TOM']['gross_minor'] === 300000 && $byCurrency['TOM']['refunds_minor'] === 0 && $byCurrency['TOM']['net_minor'] === 300000, 'TOM receipts must remain separate from AUD.');
    $assert(!isset($tuition['total_minor']), 'Tuition receipts must not expose a cross-currency total.');
    $assert(count($tuition['sources']) === 2, 'Tuition sources must be flattened and de-duplicated across currency groups.');
    $sourceLabels = array();
    foreach ($tuition['sources'] as $source) {
        $assert(array_keys($source) === ['source_key', 'source_label'] && !isset($source[0]) && !isset($source['currency']), 'Each flattened tuition source must be a flat source key/label pair.');
        $sourceLabels[] = $source['source_label'];
    }
    sort($sourceLabels);
    $assert($sourceLabels === ['Recorded offline', 'Stripe'], 'Flattened tuition sources must name both Stripe and recorded offline evidence.');

    $receivables = $overview['outstanding_receivables'];
    $assert($receivables['state'] === 'available' && count($receivables['rows']) === 2, 'Receivables must remain per currency.');
    $assert($receivables['rows'][0]['currency'] === 'AUD' && $receivables['rows'][0]['amount_minor'] === 5000 && $receivables['rows'][0]['overdue_minor'] === 2000, 'AUD outstanding and overdue must be exact.');
    $assert($receivables['rows'][1]['currency'] === 'TOM' && $receivables['rows'][1]['undated_minor'] === 400000 && $receivables['rows'][1]['next_due_at'] === null, 'TOM undated obligations must stay separate.');

    $teacher = $overview['teacher_remuneration'];
    $assert($teacher['state'] === 'available', 'Teacher remuneration must be available.');
    $earned = array();
    foreach ($teacher['earned'] as $row) $earned[$row['currency']] = $row;
    $assert($earned['TOM']['base_minor'] === 500000 && $earned['TOM']['bonus_minor'] === 50000 && $earned['TOM']['earned_minor'] === 550000, 'TOM earned must include committed golden-hour bonus.');
    $assert($earned['USD']['earned_minor'] === 100 && $earned['TOM']['lesson_count'] === 4, 'Currencies and lesson counts must remain separate.');
    $balances = array();
    foreach ($teacher['statement_balances'] as $row) $balances[$row['currency']] = $row;
    $assert($balances['TOM']['issued_unpaid_minor'] === 400000 && $balances['TOM']['recorded_net_payments_minor'] === 300000, 'TOM issued liability and recorded payments must be shown on their own bases.');
    $assert($balances['AUD']['issued_unpaid_minor'] === 1000 && $balances['AUD']['recorded_net_payments_minor'] === 500, 'AUD statement balance must not be combined with TOM.');
    $assert($teacher['earned_basis'] === 'Occurrence date' && $teacher['paid_basis'] === 'Payment date', 'Teacher earned and paid bases must be labelled distinctly.');
    $assert(!isset($teacher['net_balance_minor']) && !isset($teacher['total_minor']), 'Teacher remuneration must not expose a netted cross-currency balance.');

    $expenses = $overview['fees_and_expenses'];
    $assert($expenses['state'] === 'available' && $expenses['pending_fee_payments'] === 2, 'Recorded expenses and all-time pending payment fee evidence must be reported.');
    $assert(str_contains($expenses['detail'], 'recorded transaction date') && str_contains($expenses['detail'], 'not additive with the Teacher remuneration section'), 'Recorded expenses must disclose their date basis and overlap with Teacher statements.');
    $assert($expenses['rows'][0]['currency'] === 'AUD' && $expenses['rows'][0]['is_payment_fees'] === true && $expenses['rows'][0]['amount_minor'] === 1200, 'Recorded payment fees must be identifiable by currency.');
    $assert($expenses['rows'][1]['currency'] === 'TOM' && $expenses['rows'][1]['is_payment_fees'] === false && $expenses['rows'][1]['amount_minor'] === 300000, 'Recorded expenses must stay in their own currency.');

    $assert($overview['earned_revenue']['state'] === 'unavailable' && str_contains($overview['earned_revenue']['detail'], 'revenue-recognition ledger'), 'Earned revenue must be explicitly unavailable, never invented.');
    $assert($overview['prepaid_tuition']['state'] === 'unavailable' && str_contains($overview['prepaid_tuition']['detail'], 'deferred-tuition ledger'), 'Prepaid tuition must be explicitly unavailable, never estimated.');
    $assert($overview['projections']['profitability']['state'] === 'unavailable', 'Profitability must be explicitly unavailable.');

    $monthly = $overview['monthly_performance'];
    $assert($monthly['state'] === 'available' && $monthly['students_paid'] === 3, 'Monthly performance must come from the existing monthly activity read.');
    $assert(str_contains($monthly['detail'], 'Online Stripe student receipts/refunds') && str_contains($monthly['detail'], 'recorded offline/manual student receipts are shown in Tuition collected'), 'Monthly performance must state its Stripe-only population and point offline/manual receipts to Tuition collected.');
    $assert($monthly['teacher_payments_available'] === true && count($monthly['teacher_payments']) === 1 && $monthly['teacher_payments'][0]['currency'] === 'TOM', 'Monthly teacher payments must stay per currency.');

    $reconciliation = $overview['reconciliation'];
    $assert($reconciliation['state'] === 'available' && $reconciliation['finance']['open_exception_count'] === 3, 'Open finance exceptions must be counted per reason.');
    $assert($reconciliation['finance']['latest_run']['reference_code'] === 'REC-9' && $reconciliation['finance']['latest_run']['state'] === 'completed', 'Latest reconciliation run must be reported.');
    $cash = $reconciliation['cashbook']['accounts'];
    $assert(count($cash) === 1 && $cash[0]['account_key'] === 'iran' && $cash[0]['currency'] === 'TOM' && $cash[0]['reconciliation_state'] === 'reconciled_no_difference', 'Cashbook reconciliation must show account currency, balance and zero-difference status.');
    $assert($overview['read_health']['state'] === 'limited', 'Unavailable accounting distinctions must mark read health as limited, not hidden.');

    foreach ($wpdb->queries as $query) {
        $trimmed = ltrim($query);
        $assert(stripos($trimmed, 'SELECT') === 0 || stripos($trimmed, 'FROM ') === 0, 'The management view must issue only read queries: ' . substr($trimmed, 0, 60));
        foreach (array('INSERT ', 'UPDATE ', 'DELETE ', 'REPLACE ') as $write) {
            $assert(stripos($trimmed, $write) === false, 'The management view must never issue write SQL: ' . $write);
        }
    }
    $containsQuery($wpdb->queries, "settlement.provider_mode IN ('live','manual','platform')", 'Receivables must use the canonical live/manual/platform settlement predicate.');
    $containsQuery($wpdb->queries, 'finance_golden_hour_details golden', 'Teacher earned must use committed golden-hour details.');
    $containsQuery($wpdb->queries, "golden.snapshot_version_reference=CONCAT('S',snapshot.id,':C',COALESCE(correction.id,0))", 'Golden-hour details must bind to the exact snapshot version reference.');
    $containsQuery($wpdb->queries, "WHERE ledger.effective_kind='expense'", 'Operating expenses must use reversal-aware cashbook expense records.');
    $containsQuery($wpdb->queries, 'LEFT JOIN wp_dzn_finance_cash_transactions original ON original.id=cash_tx.reverses_transaction_id', 'Operating expenses must resolve reversal originals rather than counting reversals as positive expense.');
    $containsQuery($wpdb->queries, "CASE WHEN cash_tx.transaction_kind='reversal' THEN original.category ELSE cash_tx.category END effective_category", 'Reversed expenses must net by their effective original category.');
    $containsQuery($wpdb->queries, "payment_link.leg='payment' AND payment_link.fee_state='pending' AND fee_link.id IS NULL", 'Pending fee completeness must count payment links with pending fee state and no fee leg.');
    foreach ($wpdb->queries as $query) $assert(!str_contains($query, "WHERE leg='fee' AND fee_state='pending'"), 'The incorrect fee-leg-only pending query must not be used.');

    // A missing reconciliation run is honest state, not a healthy or fabricated run.
    $noRunDb = new DznFinanceManagementFakeWpdb();
    $noRunDb->noReconciliationRun = true;
    $wpdb = $noRunDb;
    $noRun = (new FinanceManagementReadService())->overview('2026-11');
    $assert($noRun['reconciliation']['finance']['state'] === 'available' && $noRun['reconciliation']['finance']['latest_run']['state'] === 'no_run_recorded', 'A missing reconciliation run must be reported as no_run_recorded.');

    // Read failure honesty: a failing teacher query becomes an explicit read_failed section, not a page crash or invented zero.
    $GLOBALS['dzn_mgmt_caps'] = ['dzn_view_finance_authority' => true];
    $wpdb = new DznFinanceManagementFakeWpdb();
    $wpdb->failOn = 'finance_statement_events';
    $failed = (new FinanceManagementReadService())->overview('2026-11');
    $assert($failed['teacher_remuneration']['state'] === 'read_failed', 'A failing teacher source must be reported as read_failed.');
    $assert(str_contains($failed['teacher_remuneration']['detail'], 'no financial record was changed.'), 'Read failure must include the no-change statement.');
    $assert($failed['tuition_collected']['state'] === 'restricted' && $failed['outstanding_receivables']['state'] === 'restricted', 'Missing payment authority must restrict tuition and receivables without leaking them.');
    $assert($failed['fees_and_expenses']['state'] === 'restricted' && $failed['reconciliation']['cashbook']['state'] === 'restricted', 'Missing cashbook authority must restrict expenses and cash reconciliation.');
    $assert($failed['read_health']['state'] === 'degraded', 'A source read failure must degrade read health.');

    // Student receipt query failure must become read_failed for tuition, not available zeroes.
    $GLOBALS['dzn_mgmt_caps'] = [
        'dzn_view_finance_authority' => true,
        'dzn_view_payment_execution_authority' => true,
        'dzn_view_cash_ledger' => true,
        'dzn_view_recurring_authority' => true,
    ];
    $receiptsDb = new DznFinanceManagementFakeWpdb();
    $receiptsDb->failOn = 'FROM wp_dzn_intro_payment_obligations obligation';
    $wpdb = $receiptsDb;
    $tuitionFailed = (new FinanceManagementReadService())->overview('2026-11');
    $assert($tuitionFailed['tuition_collected']['state'] === 'read_failed' && str_contains($tuitionFailed['tuition_collected']['detail'], 'No financial record was changed.'), 'A failing student receipts query must surface as read_failed with the no-change statement, never zero totals.');
    $assert($tuitionFailed['read_health']['state'] === 'degraded', 'A tuition read failure must degrade read health.');

    echo "finance-management-view-unit: pass\n";
}
