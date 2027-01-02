<?php
namespace Delnavazan\Platform\Core\Application\Finance\Read;

use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;
use Delnavazan\Platform\Core\Application\Finance\OperationalCashRule;

/**
 * Consolidated read projections for the five-tab Finance workspace.
 *
 * The projections are deliberately read-only. Amounts are exact stored minor units and are
 * formatted for display only; nothing here derives a new financial fact.
 */
final class FinanceAdminReadService {
    private string $p;

    public function __construct() {
        global $wpdb;
        $this->p = $wpdb->prefix . 'dzn_';
    }

    /** @return array<string,int> */
    public function paymentCounts(): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $rows = $wpdb->get_results("SELECT state,COUNT(*) total FROM {$this->p}checkout_sessions GROUP BY state") ?: array();
        $counts = array('all' => 0, 'pending' => 0, 'checkout_completed' => 0, 'failed' => 0, 'refunded' => 0, 'settled' => 0);
        foreach ($rows as $row) {
            $state = (string) $row->state;
            $counts['all'] += (int) $row->total;
            if (in_array($state, array('creating', 'open'), true)) $counts['pending'] += (int) $row->total;
            elseif ($state === 'completed') $counts['checkout_completed'] += (int) $row->total;
            elseif ($state === 'failed') $counts['failed'] += (int) $row->total;
        }
        $counts['refunded'] = (int) $wpdb->get_var("SELECT COUNT(DISTINCT offer_id) FROM {$this->p}commercial_payment_evidence WHERE evidence_kind='refund' AND offer_id IS NOT NULL");
        $counts['settled'] = (int) $wpdb->get_var("SELECT COUNT(DISTINCT obligation_id) FROM {$this->p}commercial_obligation_settlements WHERE obligation_id IS NOT NULL AND provider_mode IN ('live','manual','platform')");
        return $counts;
    }

    /**
     * Current-calendar-month online student activity and recorded Teacher payments.
     *
     * This projection deliberately does not read the manual cash ledger. A successful online
     * charge is a provider fact; a settlement is the accepted obligation fact; neither writes a
     * manual bookkeeping balance. Amounts are stored minor units and are grouped by their explicit
     * currency so different currencies are never added together.
     *
     * @return array{
     *   month:string,period_start_utc:string,period_end_utc:string,timezone:string,period_label:string,
     *   students_paid:int,
     *   student_receipts:list<array{currency:string,gross_minor:int,refunds_minor:int,net_minor:int}>,
     *   teacher_payments:list<array{currency:string,amount_minor:int,teachers:int}>
     * }
     */
    public function monthlyActivity(?string $month = null): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $period = $this->calendarMonth($month);

        // Commercial course charges: the accepted provider evidence row is the canonical successful
        // customer charge. Checkout/attempt rows are intentionally not used here.
        $commercial = $wpdb->get_results($wpdb->prepare(
            "SELECT evidence.currency,COALESCE(SUM(evidence.amount_minor),0) gross_minor,
                    COUNT(DISTINCT offer_row.beneficiary_student_id) students
             FROM {$this->p}commercial_payment_evidence evidence
             INNER JOIN {$this->p}commercial_offers offer_row ON offer_row.id=evidence.offer_id
             WHERE evidence.provider_key='stripe' AND evidence.evidence_kind='success'
               AND evidence.processing_state='accepted' AND evidence.amount_minor>0
               AND evidence.provider_mode IN ('live','manual','platform')
               AND evidence.provider_occurred_at>=%s AND evidence.provider_occurred_at<%s
             GROUP BY evidence.currency",
            $period['start'], $period['end']
        ));
        if ($wpdb->last_error !== '') throw new \RuntimeException('finance_monthly_activity_unavailable');

        // Accepted provider refunds are subtracted from the same month's receipts and shown
        // separately so the gross charge figure is never silently rewritten.
        $commercialRefunds = $wpdb->get_results($wpdb->prepare(
            "SELECT evidence.currency,COALESCE(SUM(evidence.amount_minor),0) refunds_minor
             FROM {$this->p}commercial_payment_evidence evidence
             WHERE evidence.provider_key='stripe' AND evidence.evidence_kind='refund'
               AND evidence.processing_state='accepted' AND evidence.amount_minor>0
               AND evidence.provider_mode IN ('live','manual','platform')
               AND evidence.provider_occurred_at>=%s AND evidence.provider_occurred_at<%s
             GROUP BY evidence.currency",
            $period['start'], $period['end']
        ));
        if ($wpdb->last_error !== '') throw new \RuntimeException('finance_monthly_activity_unavailable');

        // Introductory payments are a separate canonical obligation authority. Their accepted
        // provider event is the successful charge, not the checkout attempt.
        $intro = $wpdb->get_results($wpdb->prepare(
            "SELECT obligation.currency,COALESCE(SUM(event.amount_minor),0) gross_minor,
                    COUNT(DISTINCT obligation.student_id) students
             FROM {$this->p}intro_payment_events event
             INNER JOIN {$this->p}intro_payment_obligations obligation ON obligation.id=event.intro_obligation_id
             WHERE event.provider_key='stripe' AND event.event_kind='payment_succeeded'
               AND event.result_state='accepted' AND event.amount_minor>0
               AND event.provider_mode IN ('live','manual','platform')
               AND event.provider_occurred_at>=%s AND event.provider_occurred_at<%s
             GROUP BY obligation.currency",
            $period['start'], $period['end']
        ));
        if ($wpdb->last_error !== '') throw new \RuntimeException('finance_monthly_activity_unavailable');

        $introRefunds = $wpdb->get_results($wpdb->prepare(
            "SELECT obligation.currency,COALESCE(SUM(event.amount_minor),0) refunds_minor
             FROM {$this->p}intro_payment_events event
             INNER JOIN {$this->p}intro_payment_obligations obligation ON obligation.id=event.intro_obligation_id
             WHERE event.provider_key='stripe' AND event.event_kind='refund_recorded'
               AND event.result_state='accepted' AND event.amount_minor>0
               AND event.provider_mode IN ('live','manual','platform')
               AND event.provider_occurred_at>=%s AND event.provider_occurred_at<%s
             GROUP BY obligation.currency",
            $period['start'], $period['end']
        ));
        if ($wpdb->last_error !== '') throw new \RuntimeException('finance_monthly_activity_unavailable');

        $studentsPaid = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM (
                SELECT offer_row.beneficiary_student_id student_id
                FROM {$this->p}commercial_payment_evidence evidence
                INNER JOIN {$this->p}commercial_offers offer_row ON offer_row.id=evidence.offer_id
                WHERE evidence.provider_key='stripe' AND evidence.evidence_kind='success'
                  AND evidence.processing_state='accepted' AND evidence.amount_minor>0
                  AND evidence.provider_mode IN ('live','manual','platform')
                  AND evidence.provider_occurred_at>=%s AND evidence.provider_occurred_at<%s
                  AND offer_row.beneficiary_student_id IS NOT NULL
                UNION
                SELECT obligation.student_id
                FROM {$this->p}intro_payment_events event
                INNER JOIN {$this->p}intro_payment_obligations obligation ON obligation.id=event.intro_obligation_id
                WHERE event.provider_key='stripe' AND event.event_kind='payment_succeeded'
                  AND event.result_state='accepted' AND event.amount_minor>0
                  AND event.provider_mode IN ('live','manual','platform')
                  AND event.provider_occurred_at>=%s AND event.provider_occurred_at<%s
                  AND obligation.student_id IS NOT NULL
            ) paid_students",
            $period['start'], $period['end'], $period['start'], $period['end']
        ));
        if ($wpdb->last_error !== '') throw new \RuntimeException('finance_monthly_activity_unavailable');

        // Teacher compensation is a statement settlement fact. Issued/draft statements are
        // liabilities, not payments, so only the append-only `payment_recorded` event counts.
        $teacher = current_user_can('dzn_view_finance_authority')
            ? $this->teacherPaymentRows($period['start'], $period['end'])
            : array();

        $receipts = array();
        foreach (array_merge((array) $commercial, (array) $intro) as $row) {
            $currency = strtoupper((string) ($row->currency ?? ''));
            if ($currency === '') continue;
            $receipts[$currency]['currency'] = $currency;
            $receipts[$currency]['gross_minor'] = (int) ($receipts[$currency]['gross_minor'] ?? 0) + (int) $row->gross_minor;
        }
        foreach (array_merge((array) $commercialRefunds, (array) $introRefunds) as $row) {
            $currency = strtoupper((string) ($row->currency ?? ''));
            if ($currency === '') continue;
            $receipts[$currency]['currency'] = $currency;
            $receipts[$currency]['gross_minor'] = (int) ($receipts[$currency]['gross_minor'] ?? 0);
            $receipts[$currency]['refunds_minor'] = (int) ($receipts[$currency]['refunds_minor'] ?? 0) + (int) $row->refunds_minor;
        }
        foreach ($receipts as &$receipt) {
            $receipt['refunds_minor'] = (int) ($receipt['refunds_minor'] ?? 0);
            $receipt['net_minor'] = (int) $receipt['gross_minor'] - $receipt['refunds_minor'];
        }
        unset($receipt);
        usort($receipts, static fn(array $a, array $b): int => strcmp($a['currency'], $b['currency']));

        $teacherPayments = array();
        foreach ((array) $teacher as $row) {
            $currency = strtoupper((string) ($row->currency ?? ''));
            if ($currency === '') continue;
            $teacherPayments[] = array(
                'currency' => $currency,
                'amount_minor' => (int) $row->amount_minor,
                'teachers' => (int) $row->teachers,
            );
        }
        usort($teacherPayments, static fn(array $a, array $b): int => strcmp($a['currency'], $b['currency']));

        return array(
            'month' => $period['month'],
            'period_start_utc' => $period['start'],
            'period_end_utc' => $period['end'],
            'timezone' => $period['timezone'],
            'period_label' => $period['label'],
            'students_paid' => $studentsPaid,
            'student_receipts' => array_values($receipts),
            'teacher_payments' => $teacherPayments,
            'teacher_payments_available' => current_user_can('dzn_view_finance_authority'),
        );
    }

    /**
     * Recorded Teacher statement settlements for the current calendar month.
     *
     * @return array{month:string,period_label:string,timezone:string,teacher_payments:list<array{currency:string,amount_minor:int,teachers:int}>}
     */
    public function teacherPaymentsThisMonth(?string $month = null): array {
        FinanceSupport::requireCapability('dzn_view_finance_authority');
        $period = $this->calendarMonth($month);
        $payments = array();
        foreach ($this->teacherPaymentRows($period['start'], $period['end']) as $row) {
            $currency = strtoupper((string) ($row->currency ?? ''));
            if ($currency === '') continue;
            $payments[] = array(
                'currency' => $currency,
                'amount_minor' => (int) $row->amount_minor,
                'teachers' => (int) $row->teachers,
            );
        }
        usort($payments, static fn(array $a, array $b): int => strcmp($a['currency'], $b['currency']));
        return array(
            'month' => $period['month'],
            'period_label' => $period['label'],
            'timezone' => $period['timezone'],
            'teacher_payments' => $payments,
        );
    }

    /** @return list<object> */
    private function teacherPaymentRows(string $start, string $end): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT COALESCE(event.currency,statement.currency) currency,
                    COALESCE(SUM(CASE WHEN event.event_type='payment_recorded'
                                      THEN COALESCE(event.amount_minor,statement.payable_amount_minor)
                                      ELSE -COALESCE(event.amount_minor,statement.payable_amount_minor) END),0) amount_minor,
                    COUNT(DISTINCT CASE WHEN event.event_type='payment_recorded' THEN statement.teacher_id END) teachers
             FROM {$this->p}finance_statement_events event
             INNER JOIN {$this->p}finance_statements statement ON statement.id=event.statement_id
             WHERE event.event_type IN ('payment_recorded','payment_reversed') AND event.to_state IN ('paid','reversed')
               AND event.occurred_at>=%s AND event.occurred_at<%s
             GROUP BY COALESCE(event.currency,statement.currency)",
            $start, $end
        ));
        if ($wpdb->last_error !== '') throw new \RuntimeException('finance_monthly_activity_unavailable');
        return is_array($rows) ? $rows : array();
    }

    /**
     * One calendar month in the Academy's WordPress timezone, returned as a half-open UTC range.
     *
     * @return array{month:string,start:string,end:string,timezone:string,label:string}
     */
    private function calendarMonth(?string $month): array {
        $timezone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        $timezoneName = $timezone instanceof \DateTimeZone ? $timezone->getName() : 'UTC';
        $now = new \DateTimeImmutable('now', $timezone);
        $requested = trim((string) $month);
        $start = null;
        if ($requested !== '') {
            $candidate = \DateTimeImmutable::createFromFormat('!Y-m', $requested, $timezone);
            if ($candidate instanceof \DateTimeImmutable && $candidate->format('Y-m') === $requested) $start = $candidate;
        }
        if (!$start) $start = $now->modify('first day of this month')->setTime(0, 0, 0);
        $end = $start->modify('first day of next month')->setTime(0, 0, 0);
        $utc = new \DateTimeZone('UTC');
        return array(
            'month' => $start->format('Y-m'),
            'start' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
            'timezone' => $timezoneName,
            'label' => $start->format('F Y'),
        );
    }

    /**
     * @return array{rows:list<object>,total:int,page:int,pages:int}
     */
    public function payments(array $filters = array(), int $page = 1, int $perPage = 25): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $where = array('1=1');
        $args = array();
        $state = (string) ($filters['state'] ?? '');
        if ($state === 'pending') { $where[] = "cs.state IN ('creating','open')"; }
        elseif ($state === 'successful' || $state === 'settled') { $where[] = "EXISTS (SELECT 1 FROM {$this->p}commercial_payment_evidence se WHERE se.obligation_id=cs.obligation_id AND se.evidence_kind='success' AND se.processing_state='accepted')"; }
        elseif ($state === 'checkout_completed') { $where[] = "cs.state='completed'"; }
        elseif ($state === 'failed') { $where[] = "cs.state='failed'"; }
        elseif ($state === 'refunded') { $where[] = "EXISTS (SELECT 1 FROM {$this->p}commercial_payment_evidence re WHERE re.offer_id=cs.offer_id AND re.evidence_kind='refund')"; }
        elseif ($state !== '' && $state !== 'all') { $where[] = 'cs.state=%s'; $args[] = $state; }
        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $like = '%' . $wpdb->esc_like($query) . '%';
            $where[] = '(cs.uid LIKE %s OR offer_row.reference_code LIKE %s OR purchase_row.reference_code LIKE %s OR student.display_name LIKE %s OR student.reference_code LIKE %s)';
            array_push($args, $like, $like, $like, $like, $like);
        }
        $from = (string) ($filters['from'] ?? '');
        $through = (string) ($filters['through'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) === 1) { $where[] = 'cs.created_at>=%s'; $args[] = $from . ' 00:00:00'; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $through) === 1) { $where[] = 'cs.created_at<=%s'; $args[] = $through . ' 23:59:59'; }
        $joins = "LEFT JOIN {$this->p}commercial_offers offer_row ON offer_row.id=cs.offer_id
                  LEFT JOIN {$this->p}commercial_offer_obligations obligation ON obligation.id=cs.obligation_id
                  LEFT JOIN {$this->p}students student ON student.id=cs.student_id
                  LEFT JOIN {$this->p}courses course ON course.id=offer_row.course_id
                  LEFT JOIN {$this->p}commercial_purchases purchase_row ON purchase_row.offer_id=cs.offer_id";
        $whereSql = implode(' AND ', $where);
        $countSql = "SELECT COUNT(*) FROM {$this->p}checkout_sessions cs {$joins} WHERE {$whereSql}";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($countSql, ...$args)) : $wpdb->get_var($countSql));
        $perPage = max(1, min(100, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $perPage;
        $sql = "SELECT cs.id,cs.uid,cs.created_at,cs.state,cs.amount_minor,cs.currency,cs.provider_key,cs.close_reason,cs.closed_at,cs.expires_at,
                       offer_row.reference_code offer_reference,offer_row.region_code,obligation.obligation_sequence,
                       student.display_name student_name,student.reference_code student_reference,
                       COALESCE(NULLIF(course.name_en,''),course.name_fa) course_name,
                       purchase_row.reference_code purchase_reference,purchase_row.state purchase_state,
                       (SELECT COUNT(*) FROM {$this->p}commercial_payment_evidence re WHERE re.offer_id=cs.offer_id AND re.evidence_kind='refund') refund_evidence,
                       (SELECT COUNT(*) FROM {$this->p}commercial_payment_evidence ev WHERE ev.offer_id=cs.offer_id AND ev.evidence_kind='success' AND ev.processing_state='accepted') settled_evidence
                FROM {$this->p}checkout_sessions cs {$joins}
                WHERE {$whereSql}
                ORDER BY cs.id DESC LIMIT {$perPage} OFFSET {$offset}";
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, ...$args)) : $wpdb->get_results($sql);
        return array('rows' => $rows ?: array(), 'total' => $total, 'page' => $page, 'pages' => $pages);
    }

    /**
     * Read-only instalment schedules and their outstanding balance.
     *
     * Every amount is the stored obligation amount. The outstanding balance is a presentation
     * subtraction of already-settled obligations and never creates or changes a financial fact.
     *
     * @return array{rows:list<object>,total:int,page:int,pages:int}
     */
    public function instalmentSchedules(array $filters = array(), int $page = 1, int $perPage = 25): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        list($whereSql, $args, $joins) = $this->instalmentScheduleSqlParts($filters);
        $countSql = "SELECT COUNT(*) FROM {$this->p}commercial_offers offer_row {$joins} WHERE {$whereSql}";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($countSql, ...$args)) : $wpdb->get_var($countSql));
        $perPage = max(1, min(100, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $perPage;
        $sql = "SELECT offer_row.id offer_id,offer_row.uid offer_uid,offer_row.reference_code offer_reference,offer_row.state offer_state,
                       offer_row.beneficiary_student_id student_id,offer_row.amount_due_minor,offer_row.discount_total_minor,offer_row.currency,
                       offer_row.committed_sessions,offer_row.issued_at,offer_row.expires_at,
                       obligation.obligation_sequence,obligation.sessions_from,obligation.sessions_to,obligation.amount_minor obligation_amount_minor,
                       obligation.due_at,settlement.settled_at,settlement.amount_minor settled_amount_minor,
                       student.display_name student_name,student.reference_code student_reference,
                       COALESCE(NULLIF(course.name_en,''),course.name_fa) course_name,
                       purchase_row.reference_code purchase_reference,purchase_row.state purchase_state,
                       (SELECT enrol.reference_code FROM {$this->p}commercial_term_funding_plans funding INNER JOIN {$this->p}enrolments enrol ON enrol.id=funding.enrolment_id WHERE funding.offer_id=offer_row.id ORDER BY funding.id DESC LIMIT 1) enrolment_reference,
                       (SELECT term.reference_code FROM {$this->p}commercial_term_funding_plans funding INNER JOIN {$this->p}terms term ON term.id=funding.term_id WHERE funding.offer_id=offer_row.id ORDER BY funding.id DESC LIMIT 1) term_reference,
                       (offer_row.amount_due_minor-COALESCE((SELECT SUM(settled.amount_minor) FROM {$this->p}commercial_obligation_settlements settled INNER JOIN {$this->p}commercial_offer_obligations settled_obligation ON settled_obligation.id=settled.obligation_id WHERE settled_obligation.offer_id=offer_row.id),0)) outstanding_minor
                FROM {$this->p}commercial_offers offer_row {$joins}
                WHERE {$whereSql}
                ORDER BY offer_row.id DESC,obligation.obligation_sequence,obligation.id LIMIT {$perPage} OFFSET {$offset}";
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, ...$args)) : $wpdb->get_results($sql);
        return array('rows' => $rows ?: array(), 'total' => $total, 'page' => $page, 'pages' => $pages);
    }

    /**
     * Read-only instalment schedule rows grouped into one page entry per Student.
     *
     * Every amount is the stored obligation amount. The grouping and outstanding balance are
     * presentation facts only and never create or change a financial record.
     *
     * @return array{groups:list<array{student_id:int,student_name:string,student_reference:string,rows:list<object>}>,total:int,page:int,pages:int}
     */
    public function instalmentScheduleGroups(array $filters = array(), int $page = 1, int $perPage = 25): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        list($whereSql, $args, $joins) = $this->instalmentScheduleSqlParts($filters);
        $countSql = "SELECT COUNT(DISTINCT offer_row.beneficiary_student_id) FROM {$this->p}commercial_offers offer_row {$joins} WHERE {$whereSql}";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($countSql, ...$args)) : $wpdb->get_var($countSql));
        $perPage = max(1, min(100, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $perPage;
        if ($total === 0) return array('groups' => array(), 'total' => 0, 'page' => 1, 'pages' => 1);
        $studentSql = "SELECT offer_row.beneficiary_student_id student_id,student.display_name student_name,student.reference_code student_reference
                       FROM {$this->p}commercial_offers offer_row {$joins}
                       WHERE {$whereSql}
                       GROUP BY offer_row.beneficiary_student_id,student.display_name,student.reference_code
                       ORDER BY student.display_name,student.reference_code,offer_row.beneficiary_student_id
                       LIMIT {$perPage} OFFSET {$offset}";
        $studentRows = $args ? $wpdb->get_results($wpdb->prepare($studentSql, ...$args)) : $wpdb->get_results($studentSql);
        $studentRows = $studentRows ?: array();
        if ($studentRows === array()) return array('groups' => array(), 'total' => $total, 'page' => $page, 'pages' => $pages);
        $ids = array_map(static fn(object $row): int => (int) $row->student_id, $studentRows);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rowSql = "SELECT offer_row.id offer_id,offer_row.uid offer_uid,offer_row.reference_code offer_reference,offer_row.state offer_state,
                          offer_row.beneficiary_student_id student_id,offer_row.amount_due_minor,offer_row.discount_total_minor,offer_row.currency,
                          offer_row.committed_sessions,offer_row.issued_at,offer_row.expires_at,
                          obligation.obligation_sequence,obligation.sessions_from,obligation.sessions_to,obligation.amount_minor obligation_amount_minor,
                          obligation.due_at,settlement.settled_at,settlement.amount_minor settled_amount_minor,
                          student.display_name student_name,student.reference_code student_reference,
                          COALESCE(NULLIF(course.name_en,''),course.name_fa) course_name,
                          purchase_row.reference_code purchase_reference,purchase_row.state purchase_state,
                          (SELECT enrol.reference_code FROM {$this->p}commercial_term_funding_plans funding INNER JOIN {$this->p}enrolments enrol ON enrol.id=funding.enrolment_id WHERE funding.offer_id=offer_row.id ORDER BY funding.id DESC LIMIT 1) enrolment_reference,
                          (SELECT term.reference_code FROM {$this->p}commercial_term_funding_plans funding INNER JOIN {$this->p}terms term ON term.id=funding.term_id WHERE funding.offer_id=offer_row.id ORDER BY funding.id DESC LIMIT 1) term_reference,
                          (offer_row.amount_due_minor-COALESCE((SELECT SUM(settled.amount_minor) FROM {$this->p}commercial_obligation_settlements settled INNER JOIN {$this->p}commercial_offer_obligations settled_obligation ON settled_obligation.id=settled.obligation_id WHERE settled_obligation.offer_id=offer_row.id),0)) outstanding_minor
                   FROM {$this->p}commercial_offers offer_row {$joins}
                   WHERE {$whereSql} AND offer_row.beneficiary_student_id IN ({$placeholders})
                   ORDER BY student.display_name,student.reference_code,offer_row.id DESC,obligation.obligation_sequence,obligation.id";
        $rowArgs = array_merge($args, $ids);
        $rows = $wpdb->get_results($wpdb->prepare($rowSql, ...$rowArgs)) ?: array();
        $byStudent = array();
        foreach ($rows as $row) $byStudent[(int) $row->student_id][] = $row;
        $groups = array();
        foreach ($studentRows as $studentRow) {
            $studentId = (int) $studentRow->student_id;
            $groups[] = array(
                'student_id' => $studentId,
                'student_name' => (string) ($studentRow->student_name ?? ''),
                'student_reference' => (string) ($studentRow->student_reference ?? ''),
                'rows' => $byStudent[$studentId] ?? array(),
            );
        }
        return array('groups' => $groups, 'total' => $total, 'page' => $page, 'pages' => $pages);
    }

    /** Shared read-only filter/join builder for instalment schedules. */
    private function instalmentScheduleSqlParts(array $filters): array {
        global $wpdb;
        $where = array("offer_row.plan_kind='two_instalments'", self::actionableOfferSql());
        $args = array();
        $state = (string) ($filters['state'] ?? '');
        if ($state === 'paid') {
            $where[] = "NOT EXISTS (SELECT 1 FROM {$this->p}commercial_offer_obligations unpaid LEFT JOIN {$this->p}commercial_obligation_settlements paid ON paid.obligation_id=unpaid.id WHERE unpaid.offer_id=offer_row.id AND paid.id IS NULL)";
        } elseif ($state === 'outstanding') {
            $where[] = "EXISTS (SELECT 1 FROM {$this->p}commercial_offer_obligations unpaid LEFT JOIN {$this->p}commercial_obligation_settlements paid ON paid.obligation_id=unpaid.id WHERE unpaid.offer_id=offer_row.id AND paid.id IS NULL)";
        } elseif ($state === 'overdue') {
            $where[] = "EXISTS (SELECT 1 FROM {$this->p}commercial_offer_obligations unpaid LEFT JOIN {$this->p}commercial_obligation_settlements paid ON paid.obligation_id=unpaid.id WHERE unpaid.offer_id=offer_row.id AND paid.id IS NULL AND unpaid.due_at IS NOT NULL AND unpaid.due_at<UTC_TIMESTAMP())";
        }
        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $like = '%' . $wpdb->esc_like($query) . '%';
            $where[] = '(offer_row.uid LIKE %s OR offer_row.reference_code LIKE %s OR purchase_row.reference_code LIKE %s OR student.display_name LIKE %s OR student.reference_code LIKE %s)';
            array_push($args, $like, $like, $like, $like, $like);
        }
        $from = (string) ($filters['from'] ?? '');
        $through = (string) ($filters['through'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) === 1) { $where[] = 'offer_row.issued_at>=%s'; $args[] = $from . ' 00:00:00'; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $through) === 1) { $where[] = 'offer_row.issued_at<=%s'; $args[] = $through . ' 23:59:59'; }
        $joins = "INNER JOIN {$this->p}commercial_offer_obligations obligation ON obligation.offer_id=offer_row.id
                  LEFT JOIN {$this->p}commercial_obligation_settlements settlement ON settlement.obligation_id=obligation.id
                  LEFT JOIN {$this->p}students student ON student.id=offer_row.beneficiary_student_id
                  LEFT JOIN {$this->p}courses course ON course.id=offer_row.course_id
                  LEFT JOIN {$this->p}commercial_purchases purchase_row ON purchase_row.offer_id=offer_row.id";
        return array(implode(' AND ', $where), $args, $joins);
    }

    /** The one SQL predicate for an offer that may still be collected. */
    private static function actionableOfferSql(): string {
        return "(offer_row.state='accepted' OR (offer_row.state='issued' AND (offer_row.expires_at IS NULL OR offer_row.expires_at>UTC_TIMESTAMP())))";
    }

    /**
     * Outstanding, collectable standard-course obligations for administrator settlement.
     *
     * Read-only. The amount and currency are the stored obligation values; the administrator
     * settles the exact obligation rather than entering a new amount.
     *
     * @return array{rows:list<object>,total:int,page:int,pages:int}
     */
    public function outstandingObligations(array $filters = array(), int $page = 1, int $perPage = 25): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $where = array(self::actionableOfferSql(), 'settlement.id IS NULL', 'obligation.amount_minor>0');
        $args = array();
        $state = (string) ($filters['state'] ?? '');
        if ($state === 'overdue') {
            $where[] = 'obligation.due_at IS NOT NULL AND obligation.due_at<UTC_TIMESTAMP()';
        } elseif ($state === 'instalment') {
            $where[] = "offer_row.plan_kind='two_instalments'";
        }
        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $like = '%' . $wpdb->esc_like($query) . '%';
            $where[] = '(offer_row.uid LIKE %s OR offer_row.reference_code LIKE %s OR student.display_name LIKE %s OR student.reference_code LIKE %s OR obligation.uid LIKE %s)';
            array_push($args, $like, $like, $like, $like, $like);
        }
        $from = (string) ($filters['from'] ?? '');
        $through = (string) ($filters['through'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) === 1) { $where[] = 'offer_row.issued_at>=%s'; $args[] = $from . ' 00:00:00'; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $through) === 1) { $where[] = 'offer_row.issued_at<=%s'; $args[] = $through . ' 23:59:59'; }
        $joins = "INNER JOIN {$this->p}commercial_offer_obligations obligation ON obligation.offer_id=offer_row.id
                  LEFT JOIN {$this->p}commercial_obligation_settlements settlement ON settlement.obligation_id=obligation.id
                  LEFT JOIN {$this->p}students student ON student.id=offer_row.beneficiary_student_id
                  LEFT JOIN {$this->p}courses course ON course.id=offer_row.course_id";
        $whereSql = implode(' AND ', $where);
        $countSql = "SELECT COUNT(*) FROM {$this->p}commercial_offers offer_row {$joins} WHERE {$whereSql}";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($countSql, ...$args)) : $wpdb->get_var($countSql));
        $perPage = max(1, min(100, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $perPage;
        $sql = "SELECT offer_row.uid offer_uid,offer_row.reference_code offer_reference,offer_row.state offer_state,
                       offer_row.plan_kind,offer_row.committed_sessions,offer_row.expires_at,
                       obligation.id obligation_id,obligation.uid obligation_uid,obligation.obligation_sequence,
                       obligation.sessions_from,obligation.sessions_to,obligation.amount_minor,obligation.currency,obligation.due_at,
                       student.display_name student_name,student.reference_code student_reference,
                       COALESCE(NULLIF(course.name_en,''),course.name_fa) course_name,
                       EXISTS (SELECT 1 FROM {$this->p}commercial_offer_obligations predecessor
                               LEFT JOIN {$this->p}commercial_obligation_settlements predecessor_settlement ON predecessor_settlement.obligation_id=predecessor.id
                               WHERE predecessor.offer_id=offer_row.id AND predecessor.obligation_sequence<obligation.obligation_sequence AND predecessor_settlement.id IS NULL) predecessor_outstanding
                FROM {$this->p}commercial_offers offer_row {$joins}
                WHERE {$whereSql}
                ORDER BY (obligation.due_at IS NULL),obligation.due_at,offer_row.id DESC,obligation.obligation_sequence
                LIMIT {$perPage} OFFSET {$offset}";
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, ...$args)) : $wpdb->get_results($sql);
        return array('rows' => $rows ?: array(), 'total' => $total, 'page' => $page, 'pages' => $pages);
    }

    /**
     * Recently recorded settlements, including administrator-recorded manual payments.
     *
     * A checkout attempt is not required for an offline payment, so this projection is the
     * authoritative recent-payment view. Provider references remain digests and are never shown.
     *
     * @return list<object>
     */
    public function recentSettlements(int $limit = 25): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $limit = max(1, min(100, $limit));
        $rows = $wpdb->get_results(
            "SELECT settlement.id,settlement.settled_at,settlement.amount_minor,settlement.currency,settlement.provider_mode,
                    evidence.provider_key,evidence.evidence_kind,evidence.processing_state,evidence.reason_code,
                    offer_row.uid offer_uid,offer_row.reference_code offer_reference,
                    obligation.id obligation_id,obligation.obligation_sequence,obligation.sessions_from,obligation.sessions_to,
                    student.display_name student_name,student.reference_code student_reference,
                    COALESCE(NULLIF(course.name_en,''),course.name_fa) course_name,
                    COALESCE((SELECT SUM(refund.amount_minor) FROM {$this->p}commercial_payment_evidence refund WHERE refund.obligation_id=obligation.id AND refund.evidence_kind='refund' AND refund.processing_state='accepted'),0) refunded_minor,
                    COALESCE((SELECT SUM(chargeback.amount_minor) FROM {$this->p}commercial_payment_evidence chargeback WHERE chargeback.obligation_id=obligation.id AND chargeback.evidence_kind='chargeback' AND chargeback.processing_state='accepted'),0) chargeback_minor,
                    COALESCE((SELECT SUM(legacy.amount_minor) FROM {$this->p}commercial_payment_evidence legacy WHERE legacy.obligation_id=obligation.id AND legacy.evidence_kind='chargeback' AND legacy.processing_state='accepted' AND (legacy.reason_code IS NULL OR legacy.reason_code='')),0) unresolved_chargeback_minor,
                    COALESCE((SELECT SUM(reservation.amount_minor) FROM {$this->p}finance_manual_refund_reservations reservation WHERE reservation.obligation_id=obligation.id AND reservation.state='reserved'),0) reserved_minor,
                    GREATEST(0,settlement.amount_minor-COALESCE((SELECT SUM(refund.amount_minor) FROM {$this->p}commercial_payment_evidence refund WHERE refund.obligation_id=obligation.id AND refund.evidence_kind='refund' AND refund.processing_state='accepted'),0)-COALESCE((SELECT SUM(chargeback.amount_minor) FROM {$this->p}commercial_payment_evidence chargeback WHERE chargeback.obligation_id=obligation.id AND chargeback.evidence_kind='chargeback' AND chargeback.processing_state='accepted'),0)-COALESCE((SELECT SUM(reservation.amount_minor) FROM {$this->p}finance_manual_refund_reservations reservation WHERE reservation.obligation_id=obligation.id AND reservation.state='reserved'),0)) remaining_minor
             FROM {$this->p}commercial_obligation_settlements settlement
             INNER JOIN {$this->p}commercial_offer_obligations obligation ON obligation.id=settlement.obligation_id
             INNER JOIN {$this->p}commercial_offers offer_row ON offer_row.id=obligation.offer_id
             INNER JOIN {$this->p}commercial_payment_evidence evidence ON evidence.id=settlement.evidence_id
             LEFT JOIN {$this->p}students student ON student.id=offer_row.beneficiary_student_id
             LEFT JOIN {$this->p}courses course ON course.id=offer_row.course_id
             ORDER BY settlement.id DESC LIMIT {$limit}"
        );
        return $rows ?: array();
    }

    /**
     * Search already-settled obligations for the manual refund workspace.
     *
     * @return list<object>
     */
    public function searchableSettlements(array $filters = array(), int $limit = 50): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $limit = max(1, min(100, $limit));
        $where = array('1=1');
        $args = array();
        $student = trim((string) ($filters['student'] ?? ''));
        $term = trim((string) ($filters['term'] ?? ''));
        $enrolment = trim((string) ($filters['enrolment'] ?? ''));
        if ($student !== '') {
            $like = '%' . $wpdb->esc_like($student) . '%';
            $where[] = '(student.display_name LIKE %s OR student.reference_code LIKE %s)';
            array_push($args, $like, $like);
        }
        if ($term !== '') {
            $like = '%' . $wpdb->esc_like($term) . '%';
            $where[] = "EXISTS (SELECT 1 FROM {$this->p}commercial_term_funding_plans funding INNER JOIN {$this->p}terms term ON term.id=funding.term_id WHERE funding.offer_id=offer_row.id AND term.reference_code LIKE %s)";
            $args[] = $like;
        }
        if ($enrolment !== '') {
            $like = '%' . $wpdb->esc_like($enrolment) . '%';
            $where[] = "EXISTS (SELECT 1 FROM {$this->p}commercial_term_funding_plans funding INNER JOIN {$this->p}enrolments enrolment ON enrolment.id=funding.enrolment_id WHERE funding.offer_id=offer_row.id AND enrolment.reference_code LIKE %s)";
            $args[] = $like;
        }
        $sql = "SELECT settlement.id,settlement.settled_at,settlement.amount_minor,settlement.currency,settlement.provider_mode,
                       evidence.provider_key,evidence.evidence_kind,evidence.processing_state,evidence.reason_code,
                       offer_row.uid offer_uid,offer_row.reference_code offer_reference,
                       obligation.id obligation_id,obligation.obligation_sequence,obligation.sessions_from,obligation.sessions_to,
                       student.display_name student_name,student.reference_code student_reference,
                       COALESCE(NULLIF(course.name_en,''),course.name_fa) course_name,
                       (SELECT term.reference_code FROM {$this->p}commercial_term_funding_plans funding INNER JOIN {$this->p}terms term ON term.id=funding.term_id WHERE funding.offer_id=offer_row.id ORDER BY funding.id DESC LIMIT 1) term_reference,
                       (SELECT enrolment.reference_code FROM {$this->p}commercial_term_funding_plans funding INNER JOIN {$this->p}enrolments enrolment ON enrolment.id=funding.enrolment_id WHERE funding.offer_id=offer_row.id ORDER BY funding.id DESC LIMIT 1) enrolment_reference,
                       COALESCE((SELECT SUM(refund.amount_minor) FROM {$this->p}commercial_payment_evidence refund WHERE refund.obligation_id=obligation.id AND refund.evidence_kind='refund' AND refund.processing_state='accepted'),0) refunded_minor,
                       COALESCE((SELECT SUM(chargeback.amount_minor) FROM {$this->p}commercial_payment_evidence chargeback WHERE chargeback.obligation_id=obligation.id AND chargeback.evidence_kind='chargeback' AND chargeback.processing_state='accepted'),0) chargeback_minor,
                       COALESCE((SELECT SUM(legacy.amount_minor) FROM {$this->p}commercial_payment_evidence legacy WHERE legacy.obligation_id=obligation.id AND legacy.evidence_kind='chargeback' AND legacy.processing_state='accepted' AND (legacy.reason_code IS NULL OR legacy.reason_code='')),0) unresolved_chargeback_minor,
                       COALESCE((SELECT SUM(reservation.amount_minor) FROM {$this->p}finance_manual_refund_reservations reservation WHERE reservation.obligation_id=obligation.id AND reservation.state='reserved'),0) reserved_minor,
                       GREATEST(0,settlement.amount_minor-COALESCE((SELECT SUM(refund.amount_minor) FROM {$this->p}commercial_payment_evidence refund WHERE refund.obligation_id=obligation.id AND refund.evidence_kind='refund' AND refund.processing_state='accepted'),0)-COALESCE((SELECT SUM(chargeback.amount_minor) FROM {$this->p}commercial_payment_evidence chargeback WHERE chargeback.obligation_id=obligation.id AND chargeback.evidence_kind='chargeback' AND chargeback.processing_state='accepted'),0)-COALESCE((SELECT SUM(reservation.amount_minor) FROM {$this->p}finance_manual_refund_reservations reservation WHERE reservation.obligation_id=obligation.id AND reservation.state='reserved'),0)) remaining_minor
                FROM {$this->p}commercial_obligation_settlements settlement
                INNER JOIN {$this->p}commercial_offer_obligations obligation ON obligation.id=settlement.obligation_id
                INNER JOIN {$this->p}commercial_offers offer_row ON offer_row.id=obligation.offer_id
                INNER JOIN {$this->p}commercial_payment_evidence evidence ON evidence.id=settlement.evidence_id
                LEFT JOIN {$this->p}students student ON student.id=offer_row.beneficiary_student_id
                LEFT JOIN {$this->p}courses course ON course.id=offer_row.course_id
                WHERE " . implode(' AND ', $where) . " ORDER BY settlement.id DESC LIMIT {$limit}";
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, ...$args)) : $wpdb->get_results($sql);
        return $rows ?: array();
    }

    /** @return array{set:bool,value:?string,version:?int} */
    public function statementTimezone(): array {
        FinanceSupport::requireCapability('dzn_view_finance_authority');
        $resolved = (new \Delnavazan\Platform\Core\Application\Finance\FinancePolicyService())->resolve(
            \Delnavazan\Platform\Core\Application\Finance\FinanceRule::UNSET_POLICY_KEY,
            gmdate('Y-m-d H:i:s')
        );
        return array('set' => (bool) ($resolved['set'] ?? false), 'value' => $resolved['value'] ?? null, 'version' => isset($resolved['version']) ? (int) $resolved['version'] : null);
    }

    /** @return array<string,int> */
    public function introPaymentCounts(): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $rows = $wpdb->get_results("SELECT state,failure_reason_code,COUNT(*) total FROM {$this->p}intro_payment_obligations GROUP BY state,failure_reason_code") ?: array();
        $counts = array('all' => 0, 'pending' => 0, 'paid' => 0, 'failed' => 0, 'refunded' => 0);
        foreach ($rows as $row) {
            $counts['all'] += (int) $row->total;
            $state = (string) $row->state;
            if ($state === 'pending' && $row->failure_reason_code !== null) $counts['failed'] += (int) $row->total;
            elseif (isset($counts[$state])) $counts[$state] += (int) $row->total;
        }
        return $counts;
    }

    /**
     * Paid introductory payment obligations and their latest checkout/provider state.
     *
     * @return array{rows:list<object>,total:int,page:int,pages:int}
     */
    public function introPayments(array $filters = array(), int $page = 1, int $perPage = 25): array {
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $where = array('1=1');
        $args = array();
        $state = (string) ($filters['state'] ?? '');
        if ($state === 'failed') $where[] = "obligation.state='pending' AND obligation.failure_reason_code IS NOT NULL";
        elseif ($state !== '' && $state !== 'all') { $where[] = 'obligation.state=%s'; $args[] = $state; }
        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $like = '%' . $wpdb->esc_like($query) . '%';
            $where[] = '(obligation.reference_code LIKE %s OR student.display_name LIKE %s OR student.reference_code LIKE %s OR course.name_fa LIKE %s OR course.name_en LIKE %s)';
            array_push($args, $like, $like, $like, $like, $like);
        }
        $from = (string) ($filters['from'] ?? '');
        $through = (string) ($filters['through'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) === 1) { $where[] = 'obligation.created_at>=%s'; $args[] = $from . ' 00:00:00'; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $through) === 1) { $where[] = 'obligation.created_at<=%s'; $args[] = $through . ' 23:59:59'; }
        $joins = "LEFT JOIN {$this->p}students student ON student.id=obligation.student_id
                  LEFT JOIN {$this->p}courses course ON course.id=obligation.course_id
                  LEFT JOIN {$this->p}intro_checkout_sessions session_row ON session_row.id=(SELECT MAX(recent_session.id) FROM {$this->p}intro_checkout_sessions recent_session WHERE recent_session.intro_obligation_id=obligation.id)";
        $whereSql = implode(' AND ', $where);
        $countSql = "SELECT COUNT(*) FROM {$this->p}intro_payment_obligations obligation {$joins} WHERE {$whereSql}";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($countSql, ...$args)) : $wpdb->get_var($countSql));
        $perPage = max(1, min(100, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $perPage;
        $sql = "SELECT obligation.*,student.display_name student_name,student.reference_code student_reference,
                       COALESCE(NULLIF(course.name_en,''),course.name_fa) course_name,
                       session_row.uid attempt_uid,session_row.state checkout_state,session_row.expires_at,
                       (SELECT event_kind FROM {$this->p}intro_payment_events event_row WHERE event_row.intro_obligation_id=obligation.id ORDER BY event_row.id DESC LIMIT 1) last_event_kind,
                       (SELECT result_state FROM {$this->p}intro_payment_events event_row WHERE event_row.intro_obligation_id=obligation.id ORDER BY event_row.id DESC LIMIT 1) last_event_result,
                       (SELECT reason_code FROM {$this->p}intro_payment_events event_row WHERE event_row.intro_obligation_id=obligation.id ORDER BY event_row.id DESC LIMIT 1) last_event_reason
                FROM {$this->p}intro_payment_obligations obligation {$joins}
                WHERE {$whereSql} ORDER BY obligation.id DESC LIMIT {$perPage} OFFSET {$offset}";
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, ...$args)) : $wpdb->get_results($sql);
        return array('rows' => $rows ?: array(), 'total' => $total, 'page' => $page, 'pages' => $pages);
    }

    /**
     * Cross-account academy ledger projection. Source-linked Stripe, introductory, Teacher and
     * manual entries share one append-only book; the source link supplies provenance and the
     * gross/fee/net breakdown without changing the transaction amount itself.
     *
     * @return array{rows:list<object>,total:int,page:int,pages:int,balances:array<string,int>,summary:array<string,array{income:int,expense:int}>}
     */
    public function ledger(array $filters = array(), int $page = 1, int $perPage = 25): array {
        FinanceSupport::requireCapability('dzn_view_cash_ledger');
        global $wpdb;
        $where = array('1=1');
        $args = array();
        $account = (string) ($filters['account'] ?? '');
        if (in_array($account, array('australia', 'iran'), true)) { $where[] = 'tx.account_key=%s'; $args[] = $account; }
        $kind = (string) ($filters['kind'] ?? '');
        if ($kind !== '') { $where[] = 'tx.transaction_kind=%s'; $args[] = $kind; }
        $source = (string) ($filters['source'] ?? '');
        if (in_array($source, OperationalCashRule::SOURCE_DOMAINS, true)) { $where[] = 'source_link.source_domain=%s'; $args[] = $source; }
        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $like = '%' . $wpdb->esc_like($query) . '%';
            $where[] = '(tx.description LIKE %s OR tx.category LIKE %s OR tx.evidence_reference LIKE %s OR source_link.counterparty LIKE %s OR source_link.invoice_reference LIKE %s OR source_link.source_uid LIKE %s)';
            array_push($args, $like, $like, $like, $like, $like, $like);
        }
        $from = (string) ($filters['from'] ?? '');
        $through = (string) ($filters['through'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) === 1) { $where[] = 'tx.transaction_date>=%s'; $args[] = $from; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $through) === 1) { $where[] = 'tx.transaction_date<=%s'; $args[] = $through; }
        $whereSql = implode(' AND ', $where);
        $joinSql = "LEFT JOIN {$this->p}finance_cash_source_links source_link ON source_link.transaction_id=tx.id";
        $countSql = "SELECT COUNT(*) FROM {$this->p}finance_cash_transactions tx {$joinSql} WHERE {$whereSql}";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($countSql, ...$args)) : $wpdb->get_var($countSql));
        $perPage = max(1, min(100, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $perPage;
        $sql = "SELECT tx.*,account.currency account_currency,account.display_name account_label,
                       source_link.source_domain,source_link.source_type,source_link.source_uid,source_link.leg source_leg,
                       source_link.gross_minor source_gross_minor,source_link.fee_minor source_fee_minor,
                       source_link.net_minor source_net_minor,source_link.fee_state,source_link.counterparty,
                       source_link.invoice_reference,source_link.due_date,
                       (SELECT COALESCE(SUM(CAST(prior.amount_minor AS SIGNED)*prior.direction),0)
                          FROM {$this->p}finance_cash_transactions prior
                         WHERE prior.account_id=tx.account_id
                           AND (prior.transaction_date<tx.transaction_date
                                OR (prior.transaction_date=tx.transaction_date AND prior.id<=tx.id))) running_balance_minor,
                       (SELECT MAX(reconciliation.as_of_date) FROM {$this->p}finance_cash_reconciliations reconciliation WHERE reconciliation.account_id=tx.account_id) latest_reconciliation,
                       (SELECT reconciliation.difference_minor FROM {$this->p}finance_cash_reconciliations reconciliation WHERE reconciliation.account_id=tx.account_id ORDER BY reconciliation.as_of_date DESC,reconciliation.id DESC LIMIT 1) latest_reconciliation_difference
                FROM {$this->p}finance_cash_transactions tx
                INNER JOIN {$this->p}finance_cash_accounts account ON account.id=tx.account_id
                {$joinSql}
                WHERE {$whereSql}
                ORDER BY tx.transaction_date DESC,tx.id DESC LIMIT {$perPage} OFFSET {$offset}";
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, ...$args)) : $wpdb->get_results($sql);
        $balances = array();
        $summary = array();
        foreach ($wpdb->get_results("SELECT account_key,currency FROM {$this->p}finance_cash_accounts WHERE active=1") ?: array() as $row) {
            $balances[(string) $row->account_key] = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COALESCE(SUM(CAST(amount_minor AS SIGNED)*direction),0) FROM {$this->p}finance_cash_transactions WHERE account_key=%s",
                (string) $row->account_key
            ));
            $summary[(string) $row->account_key] = array('income' => 0, 'expense' => 0);
        }
        $summarySql = "SELECT tx.account_key,
                              COALESCE(SUM(CASE WHEN tx.direction>0 THEN tx.amount_minor ELSE 0 END),0) income_minor,
                              COALESCE(SUM(CASE WHEN tx.direction<0 THEN tx.amount_minor ELSE 0 END),0) expense_minor
                         FROM {$this->p}finance_cash_transactions tx {$joinSql}
                        WHERE {$whereSql} GROUP BY tx.account_key";
        foreach (($args ? $wpdb->get_results($wpdb->prepare($summarySql, ...$args)) : $wpdb->get_results($summarySql)) ?: array() as $row) {
            $key = (string) $row->account_key;
            $summary[$key] = array('income' => (int) $row->income_minor, 'expense' => (int) $row->expense_minor);
        }
        return array('rows' => $rows ?: array(), 'total' => $total, 'page' => $page, 'pages' => $pages, 'balances' => $balances, 'summary' => $summary);
    }

    /** @return array{type:string,occurred_at:string}|null */
    /**
     * Refund review cases for the administrator-only refund workspace.
     *
     * @return list<object>
     */
    public function refundReviews(int $limit = 50): array {
        FinanceSupport::requireCapability('dzn_view_recurring_authority');
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $limit = max(1, min(100, $limit));
        $rows = $wpdb->get_results(
            "SELECT review.*,purchase.reference_code purchase_reference,
                    offer_row.uid offer_uid,offer_row.reference_code offer_reference,
                    obligation.obligation_sequence,obligation.sessions_from,obligation.sessions_to,
                    student.display_name student_name,student.reference_code student_reference,
                    evidence.provider_occurred_at refunded_at,evidence.provider_key,evidence.processing_state
             FROM {$this->p}refund_review_cases review
             INNER JOIN {$this->p}commercial_purchases purchase ON purchase.id=review.purchase_id
             INNER JOIN {$this->p}commercial_offers offer_row ON offer_row.id=purchase.offer_id
             INNER JOIN {$this->p}commercial_offer_obligations obligation ON obligation.id=review.obligation_id
             INNER JOIN {$this->p}commercial_payment_evidence evidence ON evidence.id=review.evidence_id
             LEFT JOIN {$this->p}students student ON student.id=offer_row.beneficiary_student_id
             ORDER BY review.id DESC LIMIT {$limit}"
        );
        return $rows ?: array();
    }

    /** @return list<object> */
    public function manualRefundReservations(int $limit = 100): array {
        FinanceSupport::requireCapability('dzn_view_recurring_authority');
        FinanceSupport::requireCapability('dzn_view_payment_execution_authority');
        global $wpdb;
        $limit = max(1, min(500, $limit));
        return $wpdb->get_results(
            "SELECT reservation.*,student.display_name student_name,student.reference_code student_reference,
                    offer_row.uid offer_uid,offer_row.reference_code offer_reference,
                    obligation.obligation_sequence
             FROM {$this->p}finance_manual_refund_reservations reservation
             LEFT JOIN {$this->p}students student ON student.id=reservation.student_id
             LEFT JOIN {$this->p}commercial_offers offer_row ON offer_row.id=reservation.offer_id
             LEFT JOIN {$this->p}commercial_offer_obligations obligation ON obligation.id=reservation.obligation_id
             ORDER BY reservation.id DESC LIMIT {$limit}"
        ) ?: array();
    }

    public function statementEmailEvent(int $statementId): ?array {
        FinanceSupport::requireCapability('dzn_view_finance_authority');
        // Delegate to the repository so the declared vocabulary is the single email-event query.
        $row = (new \Delnavazan\Platform\Core\Infrastructure\Repository\FinanceStatementRepository())->latestEmailEvent($statementId);
        return $row === null ? null : array('type' => (string) $row->event_type, 'occurred_at' => (string) $row->occurred_at);
    }

    /** @return list<array<string,mixed>> */
    public function statementLines(int $statementId): array {
        FinanceSupport::requireCapability('dzn_view_finance_authority');
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT line.*,COALESCE(NULLIF(course.name_en,''),course.name_fa) course_name,lesson.reference_code lesson_reference
             FROM {$this->p}finance_statement_lines line
             LEFT JOIN {$this->p}courses course ON course.id=line.course_id
             LEFT JOIN {$this->p}lessons lesson ON lesson.id=line.lesson_id
             WHERE line.statement_id=%d ORDER BY line.line_sequence",
            $statementId
        )) ?: array();
        $golden = new \Delnavazan\Platform\Core\Application\Finance\GoldenHourPayService();
        $out = array();
        foreach ($rows as $row) {
            $bonus = 0;
            if ((string) $row->disposition === 'payable') {
                try {
                    $details = $golden->detailsForVersion((int) $row->snapshot_id, $row->snapshot_correction_id === null ? 0 : (int) $row->snapshot_correction_id);
                    $bonus = $details === null ? 0 : (int) ($details['total_bonus_minor'] ?? 0);
                } catch (\Throwable) {
                    $bonus = 0;
                }
            }
            $lineAmount = (int) $row->line_amount_minor;
            $out[] = array(
                'lesson_id' => (string) $row->lesson_id,
                'lesson_reference' => (string) ($row->lesson_reference ?? ''),
                'occurrence_starts_at_utc' => (string) $row->occurrence_starts_at_utc,
                'course' => (string) ($row->course_name ?? ''),
                'duration_minutes' => (int) $row->duration_minutes,
                'rate_amount_minor' => (int) $row->rate_amount_minor,
                'compensation_basis' => (string) $row->compensation_basis,
                'base_amount_minor' => max(0, $lineAmount - $bonus),
                'bonus_amount_minor' => max(0, $bonus),
                'disposition' => (string) $row->disposition,
                'basis_code' => (string) $row->basis_code,
                'line_amount_minor' => $lineAmount,
                'currency' => (string) $row->currency,
                'status' => (string) $row->disposition,
            );
        }
        return $out;
    }

    /** @return array{name:string,reference:string,email:string,locale:string,timezone:string}|null */
    public function teacherIdentity(int $teacherId): ?array {
        FinanceSupport::requireCapability('dzn_view_finance_authority');
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT display_name,reference_code,email,locale,timezone,calendar_preference FROM {$this->p}teachers WHERE id=%d", $teacherId));
        if (!$row) return null;
        return array(
            'name' => (string) ($row->display_name ?? ''),
            'reference' => (string) ($row->reference_code ?? ''),
            'email' => (string) ($row->email ?? ''),
            'locale' => (string) ($row->locale ?? ''),
            'timezone' => (string) ($row->timezone ?? ''),
            'calendar_preference' => (string) ($row->calendar_preference ?? ''),
        );
    }

    /** @return list<object> */
    public function selectableTeachers(): array {
        $this->requireAny(array('dzn_view_finance_authority','dzn_manage_teacher_rates','dzn_manage_commercial_catalogue'));
        global $wpdb;
        return $wpdb->get_results("SELECT id,display_name,reference_code FROM {$this->p}teachers WHERE archived_at IS NULL ORDER BY display_name,id") ?: array();
    }

    /** @return list<object> */
    public function activeTeachers(): array {
        $this->requireAny(array('dzn_view_finance_authority','dzn_manage_teacher_rates','dzn_manage_commercial_catalogue'));
        global $wpdb;
        return $wpdb->get_results("SELECT id,display_name,reference_code FROM {$this->p}teachers WHERE status='active' AND archived_at IS NULL ORDER BY display_name,id") ?: array();
    }

    /** @return list<object> */
    public function activeCourses(): array {
        $this->requireAny(array('dzn_view_finance_authority','dzn_manage_teacher_rates','dzn_manage_commercial_catalogue'));
        global $wpdb;
        return $wpdb->get_results("SELECT id,COALESCE(NULLIF(name_en,''),name_fa) name FROM {$this->p}courses WHERE status='active' AND archived_at IS NULL ORDER BY name") ?: array();
    }

    /** @return list<object> */
    public function activeStudents(): array {
        $this->requireAny(array('dzn_view_finance_authority','dzn_manage_teacher_rates','dzn_manage_commercial_catalogue'));
        global $wpdb;
        return $wpdb->get_results("SELECT id,display_name,reference_code FROM {$this->p}students WHERE archived_at IS NULL ORDER BY display_name,id") ?: array();
    }

    private function requireAny(array $capabilities): void {
        foreach ($capabilities as $capability) if (current_user_can($capability)) return;
        throw new \RuntimeException('Unauthorized');
    }

    /** @return list<array<string,mixed>> */
    public function statementHistory(int $teacherId): array {
        return (new TeacherStatementReadService())->statements($teacherId);
    }
}
