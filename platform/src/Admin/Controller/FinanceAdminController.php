<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Core\Application\CommercialPolicyService;
use Delnavazan\Platform\Core\Application\CommercialPromotionService;
use Delnavazan\Platform\Core\Application\CommercialRule;
use Delnavazan\Platform\Core\Application\Finance\FinancePolicyService;
use Delnavazan\Platform\Core\Application\Finance\FinanceRemunerationAgreementService;
use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Application\Finance\FinanceExportService;
use Delnavazan\Platform\Core\Application\Finance\FinanceSettingsService;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourPolicyService;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourRule;
use Delnavazan\Platform\Core\Application\Finance\LedgerCsvImportService;
use Delnavazan\Platform\Core\Application\Finance\ManualPaymentSettlementService;
use Delnavazan\Platform\Core\Application\Finance\ManualRefundService;
use Delnavazan\Platform\Core\Application\Finance\OperationalCashRule;
use Delnavazan\Platform\Core\Application\Finance\Pricing\{PricingMoney,RegionalPricingRule,RegionalPricingService};
use Delnavazan\Platform\Core\Application\Finance\Read\FinanceAdminReadService;
use Delnavazan\Platform\Core\Application\Finance\Read\FinanceAdminRedesignReadService;
use Delnavazan\Platform\Core\Application\Finance\Read\FinanceManagementReadService;
use Delnavazan\Platform\Core\Application\Finance\Read\TeacherRateReadService;
use Delnavazan\Platform\Core\Application\Finance\Read\TeacherStatementReadService;
use Delnavazan\Platform\Core\Application\Finance\Reporting\{StripeRefundAssessmentService,StudentReceiptsReportService};
use Delnavazan\Platform\Core\Application\Finance\Statements\{StatementPeriod,StatementTemplateRule,StatementTemplateService,TeacherStatementBatchService,TeacherStatementBatchWorkflowService,TeacherStatementDisbursementAuthority,TeacherStatementEmailService,TeacherStatementScheduleService};
use Delnavazan\Platform\Core\Application\Finance\TeacherStatementService;
use Delnavazan\Platform\Core\Application\RefundReviewReadService;
use Delnavazan\Platform\Core\Application\RefundReviewService;
use Delnavazan\Platform\Core\Support\PersianCalendar;
use Delnavazan\Platform\Core\Infrastructure\Repository\{CommercialAuthorityRepository,CourseRepository};
use Delnavazan\Platform\Admin\OperatorRefusalCopy;

/**
 * One Finance administration page with five top-level tabs.
 *
 * Existing routes remain protected direct routes for compatibility, but ordinary finance work
 * happens here: Student payments, Teacher payments, Academy ledger, Financial management and
 * Settings. The tab values (`payments`, `statements`, `ledger`, `management`, `settings`) remain
 * the protected compatibility parameters. Each write keeps its own narrow capability and nonce;
 * the page capability is only a navigation gate. The Financial management tab is strictly
 * read-only and reuses the existing finance read services and ledgers with explicit currency
 * separation and unavailable states.
 */
final class FinanceAdminController {
    public const MENU_SLUG = 'dzn-finance';
    public const PARENT_SLUG = Menu::ROOT_SLUG;
    public const TAB_PAYMENTS = 'payments';
    public const TAB_LEDGER = 'ledger';
    public const TAB_STATEMENTS = 'statements';
    public const TAB_MANAGEMENT = 'management';
    public const TAB_SETTINGS = 'settings';
    public const TABS = array(
        self::TAB_PAYMENTS => 'Student payments',
        self::TAB_STATEMENTS => 'Teacher payments',
        self::TAB_LEDGER => 'Academy ledger',
        self::TAB_MANAGEMENT => 'Financial management',
        self::TAB_SETTINGS => 'Settings',
    );
    /** Old and new human-readable tab parameters that must keep resolving. */
    private const TAB_ALIASES = array(
        'student-payments' => self::TAB_PAYMENTS, 'student_payments' => self::TAB_PAYMENTS,
        'teacher-payments' => self::TAB_STATEMENTS, 'teacher_payments' => self::TAB_STATEMENTS,
        'teacher-statements' => self::TAB_STATEMENTS, 'teacher_statements' => self::TAB_STATEMENTS,
        'manual-ledger' => self::TAB_LEDGER, 'manual_ledger' => self::TAB_LEDGER,
        'central-ledger' => self::TAB_LEDGER, 'central_ledger' => self::TAB_LEDGER,
        'financial-management' => self::TAB_MANAGEMENT, 'financial_management' => self::TAB_MANAGEMENT,
        'finance-management' => self::TAB_MANAGEMENT, 'finance_management' => self::TAB_MANAGEMENT,
    );

    public static function register(): void {
        add_action('admin_post_dzn_finance_settings', array(__CLASS__, 'handleSettings'));
        add_action('admin_post_dzn_finance_promotion', array(__CLASS__, 'handlePromotion'));
        add_action('admin_post_dzn_finance_statement_export', array(__CLASS__, 'exportStatement'));
        add_action('admin_post_dzn_finance_manual_payment', array(__CLASS__, 'handleManualPayment'));
        add_action('admin_post_dzn_finance_statement', array(__CLASS__, 'handleStatement'));
        add_action('admin_post_dzn_finance_statement_email', array(__CLASS__, 'handleStatementEmail'));
        add_action('admin_post_dzn_finance_statement_batch', array(__CLASS__, 'handleStatementBatch'));
        add_action('admin_post_dzn_finance_statement_workflow', array(__CLASS__, 'handleStatementWorkflow'));
        add_action('admin_post_dzn_finance_statement_staff_summary', array(__CLASS__, 'handleStatementStaffSummary'));
        add_action('admin_post_dzn_finance_receipts_report', array(__CLASS__, 'handleReceiptsReport'));
        add_action('admin_post_dzn_finance_refund', array(__CLASS__, 'handleRefund'));
        add_action('admin_post_dzn_finance_refund_review', array(__CLASS__, 'handleRefundReview'));
        add_action('admin_post_dzn_finance_refund_release', array(__CLASS__, 'handleRefundRelease'));
        add_action('admin_post_dzn_finance_statement_schedule', array(__CLASS__, 'handleStatementSchedule'));
        add_action('admin_post_dzn_finance_export', array(__CLASS__, 'handleExport'));
        add_action('admin_post_dzn_finance_ledger_import', array(__CLASS__, 'handleLedgerImport'));
        add_action('admin_post_dzn_finance_ledger_import_confirm', array(__CLASS__, 'handleLedgerImportConfirm'));
        add_action('admin_post_dzn_finance_ledger_import_template', array(__CLASS__, 'handleLedgerImportTemplate'));
    }

    public static function menu(): void {
        if (!function_exists('add_submenu_page')) return;
        add_submenu_page(self::PARENT_SLUG, 'Finance', 'Finance', Menu::FINANCE_WORKSPACE_CAP, self::MENU_SLUG, array(__CLASS__, 'screen'));
    }

    public static function screen(): void {
        if (!current_user_can(Menu::FINANCE_WORKSPACE_CAP)) wp_die('Forbidden', 403);
        $tab = self::tab();
        $read = new FinanceAdminReadService();
        echo '<div class="wrap dzn-finance-admin" dir="' . (is_rtl() ? 'rtl' : 'ltr') . '">';
        self::styles();
        echo '<h1>Finance</h1><p class="dzn-finance-admin__intro">Student payments, teacher compensation, the academy ledger, consolidated financial management and the settings behind them. The ledger combines source-linked automatic entries with manual invoice and cash entries; existing entries are never rewritten by a configuration change. The Financial management tab is read-only and keeps every currency separate.</p>';
        self::notices();
        echo '<nav class="nav-tab-wrapper dzn-finance-admin__tabs" aria-label="Finance sections">';
        foreach (self::TABS as $key => $label) {
            echo '<a class="nav-tab' . ($tab === $key ? ' nav-tab-active' : '') . '" href="' . esc_url(self::tabUrl($key)) . '"' . ($tab === $key ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        try {
            match ($tab) {
                self::TAB_PAYMENTS => self::renderPayments($read),
                self::TAB_LEDGER => self::renderLedger($read),
                self::TAB_STATEMENTS => self::renderStatements($read),
                self::TAB_MANAGEMENT => self::renderManagement(),
                default => self::renderSettings($read),
            };
        } catch (\Throwable $error) {
            echo '<div class="notice notice-error"><p>' . esc_html(self::safeError($error)) . '</p></div>';
        }
        echo '</div>';
        echo '<script>(function(){var root=document.querySelector(".dzn-finance-admin");if(!root)return;root.querySelectorAll("table.widefat").forEach(function(table){if(table.parentElement&&table.parentElement.classList.contains("dzn-finance-table-scroll"))return;var wrap=document.createElement("div");wrap.className="dzn-finance-table-scroll";table.parentNode.insertBefore(wrap,table);wrap.appendChild(table);});})();</script>';
    }

    public static function handleSettings(): void {
        if (!current_user_can(Menu::FINANCE_WORKSPACE_CAP)) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_settings');
        $_POST = wp_unslash($_POST);
        $operation = sanitize_key((string) ($_POST['finance_operation'] ?? ''));
        $result = 'saved';
        $errorCode = '';
        try {
            if ($operation === 'save_regional_price') {
                (new RegionalPricingService())->saveRegion(array(
                    'region_code' => (string) ($_POST['region_code'] ?? ''),
                    'currency' => (string) ($_POST['currency'] ?? ''),
                    'standard_price' => (string) ($_POST['standard_price'] ?? ''),
                    'introductory_mode' => (string) ($_POST['introductory_mode'] ?? RegionalPricingRule::INTRO_FREE),
                    'introductory_price' => (string) ($_POST['introductory_price'] ?? ''),
                    'effective_from' => (string) ($_POST['effective_from'] ?? ''),
                ));
                $result = 'price_saved';
            } elseif ($operation === 'save_regional_pricing_bundle') {
                $regions = array();
                foreach ((array) ($_POST['regions'] ?? array()) as $code => $row) {
                    if (!is_array($row)) continue;
                    $regions[(string) $code] = array(
                        'standard_price' => (string) ($row['standard_price'] ?? ''),
                        'introductory_price' => (string) ($row['introductory_price'] ?? ''),
                    );
                }
                (new RegionalPricingService())->saveBundle(array(
                    'introductory_mode' => (string) ($_POST['introductory_mode'] ?? RegionalPricingRule::INTRO_FREE),
                    'effective_from' => (string) ($_POST['effective_from'] ?? ''),
                    'regions' => $regions,
                    'command_key' => AdminCommandInput::key($_POST, 'finance-regional-pricing-bundle-'),
                ));
                $result = 'price_bundle_saved';
            } elseif ($operation === 'save_intro_payability') {
                $value = isset($_POST['intro_payability']) ? 'payable' : 'non_payable';
                $now = gmdate('Y-m-d H:i:s');
                $command = AdminCommandInput::key($_POST, 'finance-settings-intro-payability-');
                (new FinancePolicyService())->replaceActive('INTRO_PAYABILITY_POLICY', array(
                    'policy_value' => $value,
                    'value_type' => 'policy_reference',
                    'effective_from' => $now,
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => 'finance-settings:intro-payability:' . $now,
                    'evidence_at' => $now,
                ), $command . '-record', $command . '-supersede');
                $result = 'intro_payability_saved';
            } elseif ($operation === 'copy_golden_hour_rule') {
                $source = absint($_POST['golden_rule_index'] ?? 999);
                $days = array_values(array_unique(array_filter(array_map('absint', (array)($_POST['copy_days'] ?? array())), static fn(int $day): bool => $day >= 1 && $day <= 7)));
                if ($days === array()) throw new \InvalidArgumentException('golden_hour_weekdays_invalid');
                $current = (new GoldenHourPolicyService())->latest(GoldenHourRule::GLOBAL_IRAN_KEY);
                $rules = self::goldenRules($current);
                if (!isset($rules[$source])) throw new \InvalidArgumentException('golden_hour_rule_required');
                $base = $rules[$source];
                $baseDays = array_map('intval', (array)($base['weekdays'] ?? array()));
                $days = array_values(array_diff($days, $baseDays));
                if ($days === array()) throw new \InvalidArgumentException('golden_hour_weekdays_invalid');
                foreach ($days as $day) {
                    $rules[] = array(
                        'weekdays' => array($day),
                        'start' => (string)$base['start'],
                        'end' => (string)$base['end'],
                        'bonus_percentage' => number_format(((int)$base['bonus_basis_points']) / 100, 2, '.', ''),
                        'effective_from' => (string)($base['effective_from'] ?? gmdate('Y-m-d H:i:s')),
                    );
                }
                (new GoldenHourPolicyService())->save(GoldenHourRule::GLOBAL_IRAN_KEY, array(
                    'enabled' => !empty($current['enabled']) ? '1' : '',
                    'rules' => $rules,
                    'effective_from' => gmdate('Y-m-d H:i:s'),
                    'effective_until' => '',
                ));
                $result = 'golden_hour_rule_copied';
            } elseif ($operation === 'retire_golden_hour_rule') {
                $index = absint($_POST['golden_rule_index'] ?? 999);
                $current = (new GoldenHourPolicyService())->latest(GoldenHourRule::GLOBAL_IRAN_KEY);
                $rules = self::goldenRules($current);
                if (!isset($rules[$index])) throw new \InvalidArgumentException('golden_hour_rule_required');
                unset($rules[$index]);
                $rules = array_values($rules);
                (new GoldenHourPolicyService())->save(GoldenHourRule::GLOBAL_IRAN_KEY, array(
                    'enabled' => $rules !== array() && !empty($current['enabled']) ? '1' : '',
                    'rules' => $rules,
                    'effective_from' => gmdate('Y-m-d H:i:s'),
                    'effective_until' => '',
                ));
                $result = $rules === array() ? 'golden_hour_rules_cleared' : 'golden_hour_rule_retired';
            } elseif ($operation === 'disable_golden_hour_policy') {
                (new GoldenHourPolicyService())->disable(GoldenHourRule::GLOBAL_IRAN_KEY);
                $result = 'golden_hour_disabled';
            } elseif ($operation === 'save_global_teacher_rate') {
                (new FinanceSettingsService())->saveGlobalTeacherRate(array(
                    'amount' => (string) ($_POST['teacher_global_amount'] ?? ''),
                    'effective_from' => (string) ($_POST['teacher_global_effective_from'] ?? ''),
                    'apply_to_teachers' => isset($_POST['apply_to_teachers']) ? '1' : '0',
                ));
                $result = 'teacher_default_saved';
            } elseif ($operation === 'save_teacher_rate') {
                (new FinanceSettingsService())->saveTeacherRate(absint($_POST['teacher_id'] ?? 0), array(
                    'amount' => (string) ($_POST['teacher_amount'] ?? ''),
                    'effective_from' => (string) ($_POST['teacher_effective_from'] ?? ''),
                    'scope_kind' => (string) ($_POST['scope_kind'] ?? 'teacher'),
                    'course_scope_id' => absint($_POST['course_scope_id'] ?? 0),
                    'evidence_reference' => (string) ($_POST['rate_evidence_reference'] ?? ''),
                ));
                $result = 'teacher_rate_saved';
            } elseif ($operation === 'save_remuneration_agreement') {
                (new FinanceSettingsService())->saveRemunerationAgreement(
                    absint($_POST['student_id'] ?? 0),
                    absint($_POST['teacher_id'] ?? 0),
                    array(
                        'scope_kind' => (string) ($_POST['scope_kind'] ?? 'student_teacher'),
                        'course_scope_id' => absint($_POST['course_scope_id'] ?? 0),
                        'base_rate_amount' => (string) ($_POST['base_rate_amount'] ?? ''),
                        'golden_hour_treatment' => (string) ($_POST['golden_hour_treatment'] ?? 'inherit'),
                        'golden_hour_percentage' => (string) ($_POST['golden_hour_percentage'] ?? ''),
                        'effective_from' => (string) ($_POST['agreement_effective_from'] ?? ''),
                        'evidence_reference' => (string) ($_POST['agreement_evidence_reference'] ?? ''),
                    ),
                    AdminCommandInput::key($_POST, 'finance-remuneration-agreement-')
                );
                $result = 'remuneration_agreement_saved';
            } elseif ($operation === 'close_remuneration_agreement') {
                (new FinanceSettingsService())->closeRemunerationAgreement(
                    absint($_POST['agreement_id'] ?? 0),
                    (string) ($_POST['agreement_effective_until'] ?? ''),
                    array('evidence_reference' => (string) ($_POST['agreement_evidence_reference'] ?? '')),
                    AdminCommandInput::key($_POST, 'finance-remuneration-agreement-close-')
                );
                $result = 'remuneration_agreement_closed';
            } elseif ($operation === 'withdraw_remuneration_agreement') {
                (new FinanceSettingsService())->withdrawRemunerationAgreement(
                    absint($_POST['agreement_id'] ?? 0),
                    array(
                        'reason_code' => (string) ($_POST['reason_code'] ?? 'operator_decision'),
                        'evidence_reference' => (string) ($_POST['agreement_evidence_reference'] ?? ''),
                    ),
                    AdminCommandInput::key($_POST, 'finance-remuneration-agreement-withdraw-')
                );
                $result = 'remuneration_agreement_withdrawn';
            } elseif ($operation === 'resume_global_teacher_rate') {
                (new FinanceSettingsService())->resumeGlobalTeacherRate(absint($_POST['teacher_id'] ?? 0));
                $result = 'teacher_default_resumed';
            } elseif ($operation === 'save_template') {
                (new FinanceSettingsService())->saveTemplate(array(
                    'header_html' => (string) ($_POST['header_html'] ?? ''),
                    'body_html' => (string) ($_POST['body_html'] ?? ''),
                    'footer_html' => (string) ($_POST['footer_html'] ?? ''),
                    'css' => (string) ($_POST['css'] ?? ''),
                    'logo_url' => (string) ($_POST['logo_url'] ?? ''),
                    'locale' => (string) ($_POST['locale'] ?? 'fa'),
                ));
                $result = 'template_saved';
            } elseif ($operation === 'reset_template') {
                (new FinanceSettingsService())->resetTemplate();
                $result = 'template_reset';
            } elseif ($operation === 'save_golden_hour_policy') {
                (new GoldenHourPolicyService())->save(GoldenHourRule::GLOBAL_IRAN_KEY, self::goldenHourInput());
                $result = 'golden_hour_saved';
            } elseif ($operation === 'save_finance_policy') {
                self::saveFinancePolicy();
                $result = 'policy_saved';
            } elseif ($operation === 'save_commercial_policy') {
                self::saveCommercialPolicy();
                $result = 'policy_saved';
            } else {
                throw new \InvalidArgumentException('unknown_finance_operation');
            }
        } catch (\Throwable $error) {
            $result = 'error';
            $message = trim($error->getMessage());
            if (preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1) $errorCode = $message;
        }
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_SETTINGS, 'finance_result' => $result);
        if ($errorCode !== '') $args['finance_error'] = $errorCode;
        $teacherId = absint($_POST['teacher_id'] ?? 0);
        if ($teacherId > 0) $args['teacher_id'] = $teacherId;
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /** Create or deactivate one Student discount code from Finance → Payments. */
    public static function handlePromotion(): void {
        if (!current_user_can('dzn_manage_commercial_promotions')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_promotion');
        $_POST = wp_unslash($_POST);
        $operation = sanitize_key((string) ($_POST['promotion_operation'] ?? ''));
        $result = 'error';
        $errorCode = '';
        $promotionId = 0;
        try {
            $service = new CommercialPromotionService();
            if ($operation === 'create') {
                $code = strtoupper(trim((string) ($_POST['promotion_code'] ?? '')));
                if (preg_match('/^[A-Z0-9._-]{3,32}$/D', $code) !== 1) {
                    throw new \InvalidArgumentException('promotion_code_invalid');
                }
                $percentage = trim(str_replace(',', '.', (string) ($_POST['promotion_percentage'] ?? '')));
                $basisPoints = self::promotionPercentageBasisPoints($percentage);
                $maxRedemptions = self::promotionLimit($_POST['max_redemptions'] ?? '', 1000000, true, 'promotion_limit_invalid');
                $perBeneficiary = self::promotionLimit($_POST['per_beneficiary_limit'] ?? '1', 100, false, 'promotion_limit_invalid');
                $validFrom = self::promotionValidityDate($_POST['valid_from'] ?? '', false);
                $validUntil = self::promotionValidityDate($_POST['valid_until'] ?? '', true);
                if ($validFrom !== null && $validUntil !== null && $validUntil <= $validFrom) {
                    throw new \InvalidArgumentException('promotion_validity_invalid');
                }
                $created = $service->define(array(
                    'promotion_code' => $code,
                    'name' => 'Student percentage discount',
                    'kind' => 'percentage',
                    'percentage_bp' => $basisPoints,
                    'first_term_only' => false,
                    'max_redemptions' => $maxRedemptions,
                    'per_beneficiary_limit' => $perBeneficiary,
                    'stackable' => isset($_POST['stackable']) ? 1 : 0,
                    'valid_from' => $validFrom,
                    'valid_until' => $validUntil,
                    'status' => 'active',
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => 'admin-promotion-' . strtolower($code) . '-' . gmdate('YmdHis'),
                    'evidence_at' => gmdate('Y-m-d H:i:s'),
                ), 'admin-promotion-' . strtolower($code) . '-' . wp_generate_uuid4());
                $promotionId = (int) ($created['promotion_id'] ?? 0);
                $result = 'promotion_created';
            } elseif ($operation === 'deactivate') {
                $promotionId = absint($_POST['promotion_id'] ?? 0);
                if ($promotionId < 1) throw new \InvalidArgumentException('promotion_required');
                $service->updateStatus($promotionId, array(
                    'status' => 'inactive',
                    'reason_code' => 'admin_deactivated',
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => 'admin-promotion-deactivate-' . $promotionId . '-' . gmdate('YmdHis'),
                    'evidence_at' => gmdate('Y-m-d H:i:s'),
                ), 'admin-promotion-deactivate-' . $promotionId . '-' . wp_generate_uuid4());
                $result = 'promotion_deactivated';
            } else {
                throw new \InvalidArgumentException('promotion_operation_invalid');
            }
        } catch (\Throwable $error) {
            $message = trim($error->getMessage());
            $errorCode = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'promotion_operation_failed';
        }
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS, 'finance_result' => $result);
        if ($errorCode !== '') $args['finance_error'] = $errorCode;
        if ($promotionId > 0) $args['finance_promotion_id'] = $promotionId;
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#discount-codes');
        exit;
    }

    /** Parse a human percentage (including 100) into exact integer basis points. */
    private static function promotionPercentageBasisPoints(string $value): int {
        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/D', $value, $matches) !== 1) {
            throw new \InvalidArgumentException('promotion_percentage_invalid');
        }
        $whole = (int) $matches[1];
        $fraction = isset($matches[2]) ? str_pad($matches[2], 2, '0') : '00';
        $basisPoints = $whole * 100 + (int) $fraction;
        if ($basisPoints < 1 || $basisPoints > 10000) {
            throw new \InvalidArgumentException('promotion_percentage_invalid');
        }
        return $basisPoints;
    }

    /** Parse an optional positive usage limit without accepting floats or signs. */
    private static function promotionLimit(mixed $value, int $max, bool $nullable, string $error): ?int {
        $value = trim((string) $value);
        if ($value === '') {
            if ($nullable) return null;
            throw new \InvalidArgumentException($error);
        }
        if (preg_match('/^\d{1,8}$/D', $value) !== 1) throw new \InvalidArgumentException($error);
        $limit = (int) $value;
        if ($limit < 1 || $limit > $max) throw new \InvalidArgumentException($error);
        return $limit;
    }

    /**
     * Convert an optional operator date (YYYY-MM-DD) into a UTC validity boundary.
     *
     * The form exposes dates, not instants: a start date begins at 00:00:00 UTC and an end date
     * covers the whole day through 23:59:59 UTC. Empty means "no bound".
     */
    private static function promotionValidityDate(mixed $value, bool $endOfDay): ?string {
        $value = trim((string) $value);
        if ($value === '') return null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('promotion_validity_invalid');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException('promotion_validity_invalid');
        }
        return $parsed->format('Y-m-d') . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
    }

    /** Read-only CSV export for payments, refunds or teacher statements. */
    public static function handleExport(): void {
        if (!is_user_logged_in()) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_export');
        $_POST = wp_unslash($_POST);
        $type = sanitize_key((string) ($_POST['export_type'] ?? ''));
        try {
            $service = new FinanceExportService();
            $csv = match ($type) {
                'payments' => $service->payments(),
                'refunds' => $service->refunds(),
                'statements' => $service->statements(),
                'ledger' => $service->ledger(),
                default => throw new \InvalidArgumentException('export_type_invalid'),
            };
        } catch (\Throwable) {
            wp_die('Export unavailable', 403);
        }
        $filename = 'delnavazan-' . $type . '-' . gmdate('Ymd-His') . '.csv';
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo "\xEF\xBB\xBF" . $csv;
        exit;
    }

    /** Upload a CSV into a preview. Nothing is written until the operator confirms the preview. */
    public static function handleLedgerImport(): void {
        if (!current_user_can('dzn_manage_cash_ledger')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_ledger_import');
        $file = $_FILES['ledger_csv'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            self::ledgerImportRedirect(array('ledger_import_error' => 'Choose a CSV file to upload.'));
        }
        if ((int) ($file['size'] ?? 0) < 1 || (int) $file['size'] > LedgerCsvImportService::MAX_BYTES) {
            self::ledgerImportRedirect(array('ledger_import_error' => 'The CSV must be between 1 byte and 2 MB.'));
        }
        $name = sanitize_file_name((string) ($file['name'] ?? 'ledger.csv'));
        if (strtolower((string) pathinfo($name, PATHINFO_EXTENSION)) !== 'csv') {
            self::ledgerImportRedirect(array('ledger_import_error' => 'Upload a .csv file.'));
        }
        if (!is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            self::ledgerImportRedirect(array('ledger_import_error' => 'The upload could not be verified. Try again.'));
        }
        $csv = file_get_contents((string) $file['tmp_name']);
        if (!is_string($csv) || trim($csv) === '') {
            self::ledgerImportRedirect(array('ledger_import_error' => 'The CSV is empty.'));
        }
        $parsed = LedgerCsvImportService::parse($csv);
        if ($parsed['errors']) {
            self::ledgerImportRedirect(array('ledger_import_error' => implode(' ', $parsed['errors'])));
        }
        $token = wp_generate_uuid4();
        set_transient('dzn_ledger_import_' . $token, array(
            'user' => get_current_user_id(),
            'label' => $name,
            'hash' => hash('sha256', $csv),
            'rows' => $parsed['rows'],
            'created' => time(),
        ), 30 * MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(array('page' => self::MENU_SLUG, 'tab' => self::TAB_LEDGER, 'ledger_import' => $token), admin_url('admin.php')));
        exit;
    }

    /** Commit the exact preview the operator reviewed. */
    public static function handleLedgerImportConfirm(): void {
        if (!current_user_can('dzn_manage_cash_ledger')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_ledger_import_confirm');
        $token = sanitize_text_field(wp_unslash((string) ($_POST['import_token'] ?? '')));
        $stored = $token !== '' ? get_transient('dzn_ledger_import_' . $token) : false;
        if (!is_array($stored) || (int) ($stored['user'] ?? 0) !== get_current_user_id() || !is_array($stored['rows'] ?? null)) {
            self::ledgerImportRedirect(array('ledger_import_error' => 'This import preview has expired. Upload the CSV again.'));
        }
        $result = (new LedgerCsvImportService())->commit($stored['rows'], (string) ($stored['hash'] ?? ''), (string) ($stored['label'] ?? 'ledger.csv'));
        delete_transient('dzn_ledger_import_' . $token);
        $args = array(
            'ledger_import_result' => $result['failed'] > 0 ? 'partial' : 'recorded',
            'ledger_import_recorded' => $result['recorded'],
            'ledger_import_already' => $result['already'],
            'ledger_import_skipped' => $result['skipped'],
            'ledger_import_failed' => $result['failed'],
        );
        if ($result['errors']) $args['ledger_import_error'] = implode(' ', array_slice($result['errors'], 0, 3));
        self::ledgerImportRedirect($args);
    }

    public static function handleLedgerImportTemplate(): void {
        if (!current_user_can('dzn_manage_cash_ledger')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_ledger_import_template');
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="delnavazan-ledger-import-template.csv"');
        echo "\xEF\xBB\xBF" . LedgerCsvImportService::template();
        exit;
    }

    private static function ledgerImportRedirect(array $args): void {
        $args = array_merge(array('page' => self::MENU_SLUG, 'tab' => self::TAB_LEDGER), $args);
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /** Record an administrator-verified offline payment against one canonical obligation. */
    public static function handleManualPayment(): void {
        if (!current_user_can(ManualPaymentSettlementService::MANAGE_CAPABILITY)) wp_die('Forbidden', 403);
        $kind = sanitize_key((string) ($_POST['payment_kind'] ?? ''));
        // A standard settlement is ingested through CommercialPaymentService, which also requires
        // the payment-evidence ingestion authority. Refuse by name instead of letting the service
        // throw an opaque Unauthorized after the operator has filled the form. See OPS-26.
        if ($kind === 'standard' && !ManualPaymentSettlementService::canSettleStandard()) {
            wp_die('Recording an offline standard payment requires both the payment-execution and the payment-evidence ingestion authorities.', 'Delnavazan', array('response' => 403));
        }
        if ($kind === 'intro' && !ManualPaymentSettlementService::canSettleIntro()) {
            wp_die('Recording an offline introductory payment requires both the payment-execution and the payment-evidence ingestion authorities.', 'Delnavazan', array('response' => 403));
        }
        check_admin_referer('dzn_finance_manual_payment');
        $_POST = wp_unslash($_POST);
        $commandKey = sanitize_text_field((string) ($_POST['command_key'] ?? ''));
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS);
        try {
            $service = new ManualPaymentSettlementService();
            if ($kind === 'standard') {
                $service->markStandardPaid(array(
                    'offer_uid' => (string) ($_POST['offer_uid'] ?? ''),
                    'obligation_sequence' => (string) ($_POST['obligation_sequence'] ?? ''),
                    'evidence_reference' => (string) ($_POST['evidence_reference'] ?? ''),
                    'received_on' => (string) ($_POST['received_on'] ?? ''),
                ), $commandKey);
            } elseif ($kind === 'intro') {
                $service->markIntroPaid(array(
                    'obligation_uid' => (string) ($_POST['obligation_uid'] ?? ''),
                    'evidence_reference' => (string) ($_POST['evidence_reference'] ?? ''),
                    'received_on' => (string) ($_POST['received_on'] ?? ''),
                ), $commandKey);
            } else {
                throw new \InvalidArgumentException('manual_payment_kind_invalid');
            }
            $args['finance_result'] = 'payment_marked_paid';
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'manual_payment_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#outstanding-payments');
        exit;
    }

    /** Draft, issue, withdraw or supersede a teacher compensation statement. */
    public static function handleStatement(): void {
        if (!current_user_can('dzn_manage_finance_statements')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_statement');
        $_POST = wp_unslash($_POST);
        $operation = sanitize_key((string) ($_POST['statement_operation'] ?? ''));
        // A statement manager may draft/issue/supersede the recorded amount owed. Recording or
        // reversing an actual external disbursement needs the dedicated teacher-statement
        // disbursement authority; broad payment execution is neither required nor sufficient.
        if (in_array($operation, array('record_payment', 'reverse_payment'), true) && !TeacherStatementDisbursementAuthority::canDisburse()) {
            wp_die('Forbidden', 403);
        }
        if ($operation === 'reverse_payment_event' && !TeacherStatementDisbursementAuthority::canDisburse()) {
            wp_die('Forbidden', 403);
        }
        $teacherId = absint($_POST['teacher_id'] ?? 0);
        $statementId = absint($_POST['statement_id'] ?? 0);
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS);
        if ($teacherId > 0) $args['teacher_id'] = $teacherId;
        if ($statementId > 0) $args['statement_id'] = $statementId;
        try {
            $service = new TeacherStatementService();
            $now = gmdate('Y-m-d H:i:s');
            $key = AdminCommandInput::key($_POST, 'finance-statement-' . $operation . '-');
            if ($operation === 'draft') {
                // An operator enters inclusive local calendar dates, not UTC instants. Both statement
                // entry points interpret them in the period's bound statement timezone, so the same
                // entered date can never mean one instant here and another in the batch workflow.
                $binding = StatementPeriod::resolve(new FinancePolicyService(), $now);
                $period = StatementPeriod::fromLocalDates(
                    (string) ($_POST['period_start'] ?? ''),
                    (string) ($_POST['period_end'] ?? ''),
                    $binding
                );
                $result = $service->draft($teacherId, $period['start_utc'], $period['end_utc'], $key, $binding);
                $args['statement_id'] = (int) $result['statement_id'];
                $args['finance_result'] = 'statement_drafted';
            } elseif ($operation === 'regenerate_draft') {
                if ($statementId < 1) throw new \InvalidArgumentException('statement_required');
                $result = $service->regenerateDraft($statementId, $key);
                $args['statement_id'] = (int) ($result['statement_id'] ?? $statementId);
                $args['finance_result'] = 'statement_draft_regenerated';
            } elseif ($operation === 'issue') {
                if ($statementId < 1) throw new \InvalidArgumentException('statement_required');
                $service->issue($statementId, $key);
                $args['finance_result'] = 'statement_issued';
            } elseif ($operation === 'withdraw') {
                if ($statementId < 1) throw new \InvalidArgumentException('statement_required');
                $service->withdraw($statementId, array(
                    'reason_code' => 'operator_decision',
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => 'finance-statement-withdraw:' . $statementId . ':' . $now,
                    'evidence_at' => $now,
                ), $key);
                $args['finance_result'] = 'statement_withdrawn';
            } elseif ($operation === 'supersede') {
                if ($statementId < 1) throw new \InvalidArgumentException('statement_required');
                $result = $service->supersede($statementId, array(
                    'reason_code' => 'operator_decision',
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => 'finance-statement-supersede:' . $statementId . ':' . $now,
                    'evidence_at' => $now,
                ), $key);
                $args['statement_id'] = (int) ($result['statement_id'] ?? $statementId);
                $args['finance_result'] = 'statement_superseded';
            } elseif ($operation === 'record_payment') {
                if ($statementId < 1) throw new \InvalidArgumentException('statement_required');
                $paymentDate = trim((string) ($_POST['payment_date'] ?? ''));
                $paidAt = $now;
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $paymentDate) === 1) {
                    $paidAt = $paymentDate === gmdate('Y-m-d')
                        ? AdminCommandInput::instant($_POST, 'payment_at', $now)
                        : $paymentDate . ' 23:59:59';
                }
                $paymentInput = array(
                    'paid_at' => $paidAt,
                    'currency' => sanitize_text_field((string) ($_POST['payment_currency'] ?? '')),
                    'method_code' => sanitize_key((string) ($_POST['payment_method'] ?? 'manual_bank_transfer')),
                    'account_label' => sanitize_text_field((string) ($_POST['payment_account_label'] ?? '')),
                    'note' => sanitize_textarea_field((string) ($_POST['payment_note'] ?? '')),
                    'reference_label' => sanitize_text_field((string) ($_POST['payment_reference_label'] ?? '')),
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => sanitize_text_field((string) ($_POST['payment_reference'] ?? '')),
                    'reason' => 'operator_decision',
                );
                $paymentAmount = trim((string) ($_POST['payment_amount'] ?? ''));
                if ($paymentAmount !== '') $paymentInput['amount_minor'] = $paymentAmount;
                $paymentResult = (new \Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementPaymentService())->record($statementId, $paymentInput, $key);
                $args['finance_result'] = ((string) ($paymentResult['state'] ?? '') === 'paid') ? 'statement_paid' : 'statement_partially_paid';
            } elseif ($operation === 'reverse_payment' || $operation === 'reverse_payment_event') {
                if ($statementId < 1) throw new \InvalidArgumentException('statement_required');
                $reversalDate = trim((string) ($_POST['reversal_date'] ?? ''));
                $reversedAt = $now;
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $reversalDate) === 1) {
                    $reversedAt = $reversalDate === gmdate('Y-m-d')
                        ? AdminCommandInput::instant($_POST, 'reversal_at', $now)
                        : $reversalDate . ' 23:59:59';
                }
                $reversalInput = array(
                    'reversed_at' => $reversedAt,
                    'method_code' => sanitize_key((string) ($_POST['reversal_method'] ?? '')),
                    'account_label' => sanitize_text_field((string) ($_POST['reversal_account_label'] ?? '')),
                    'note' => sanitize_textarea_field((string) ($_POST['reversal_note'] ?? '')),
                    'reference_label' => sanitize_text_field((string) ($_POST['reversal_reference_label'] ?? '')),
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => sanitize_text_field((string) ($_POST['reversal_reference'] ?? '')),
                    'reason' => 'operator_decision',
                );
                $reversalService = new \Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementReversalService();
                if ($operation === 'reverse_payment_event') {
                    $paymentEventId = absint($_POST['payment_event_id'] ?? 0);
                    if ($paymentEventId < 1) throw new \InvalidArgumentException('statement_payment_event_required');
                    $reversedEventResult = $reversalService->reverseEvent($statementId, $paymentEventId, $reversalInput, $key);
                    $args['finance_result'] = (string) ($reversedEventResult['state'] ?? '') === 'reversed' ? 'statement_reversed' : 'statement_payment_reversed';
                } else {
                    $reversalService->reverse($statementId, $reversalInput, $key);
                    $args['finance_result'] = 'statement_reversed';
                }
            } elseif ($operation === 'record_adjustment') {
                if ($statementId < 1) throw new \InvalidArgumentException('statement_required');
                $adjustmentInput = array(
                    'adjustment_type' => sanitize_key((string) ($_POST['adjustment_type'] ?? '')),
                    'amount_minor' => trim((string) ($_POST['adjustment_amount'] ?? '')),
                    'currency' => sanitize_text_field((string) ($_POST['adjustment_currency'] ?? '')),
                    'effective_date' => sanitize_text_field((string) ($_POST['adjustment_effective_date'] ?? '')),
                    'reference_label' => sanitize_text_field((string) ($_POST['adjustment_reference_label'] ?? '')),
                    'note' => sanitize_textarea_field((string) ($_POST['adjustment_note'] ?? '')),
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => sanitize_text_field((string) ($_POST['adjustment_reference'] ?? '')),
                    'evidence_at' => $now,
                    'reason_code' => 'operator_decision',
                );
                (new \Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementLifecycleService())->recordAdjustment($statementId, $adjustmentInput, $key);
                $args['finance_result'] = 'statement_adjusted';
            } elseif ($operation === 'reopen') {
                if ($statementId < 1) throw new \InvalidArgumentException('statement_required');
                (new \Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementLifecycleService())->reopen($statementId, array(
                    'reference_label' => sanitize_text_field((string) ($_POST['reopen_reference_label'] ?? '')),
                    'note' => sanitize_textarea_field((string) ($_POST['reopen_note'] ?? '')),
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => sanitize_text_field((string) ($_POST['reopen_reference'] ?? '')),
                    'evidence_at' => $now,
                    'reason_code' => 'operator_decision',
                ), $key);
                $args['finance_result'] = 'statement_reopened';
            } else {
                throw new \InvalidArgumentException('statement_operation_invalid');
            }
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'statement_operation_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#teacher-statements');
        exit;
    }

    /** Email one issued statement to its recorded Teacher address. */
    public static function handleStatementEmail(): void {
        if (!current_user_can('dzn_manage_finance_statements')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_statement_email');
        $_POST = wp_unslash($_POST);
        $statementId = absint($_POST['statement_id'] ?? 0);
        $teacherId = absint($_POST['teacher_id'] ?? 0);
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS);
        if ($teacherId > 0) $args['teacher_id'] = $teacherId;
        if ($statementId > 0) $args['statement_id'] = $statementId;
        try {
            if ($statementId < 1) throw new \InvalidArgumentException('statement_required');
            $result = (new TeacherStatementEmailService())->enqueue($statementId, isset($_POST['retry_email']));
            if (!empty($result['queued'])) {
                $args['finance_result'] = (string) ($result['reason'] ?? '') === 'already_transport_accepted' ? 'statement_email_already_accepted' : 'statement_email_queued';
            } else {
                $args['finance_result'] = 'statement_email_failed';
                if (!empty($result['reason'])) $args['finance_error'] = (string) $result['reason'];
            }
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'statement_email_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#teacher-statements');
        exit;
    }

    /** Generate one statement per Teacher with active work in the chosen completed month. */
    public static function handleStatementBatch(): void {
        if (!current_user_can('dzn_manage_finance_statements')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_statement_batch');
        $_POST = wp_unslash($_POST);
        $month = sanitize_text_field((string) ($_POST['batch_month'] ?? ''));
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS, 'batch_month' => $month);
        try {
            $result = (new TeacherStatementBatchService())->run($month, array(
                'issue' => isset($_POST['batch_issue']) ? '1' : '',
                'email' => isset($_POST['batch_email']) ? '1' : '',
            ), sanitize_text_field((string) ($_POST['command_key'] ?? '')));
            set_transient('dzn_finance_statement_batch_' . get_current_user_id(), $result, 15 * MINUTE_IN_SECONDS);
            $args['finance_result'] = 'statement_batch_complete';
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'statement_batch_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#statement-batch');
        exit;
    }

    /** Generate drafts, issue reviewed drafts, or send issued statements. */
    public static function handleStatementWorkflow(): void {
        if (!current_user_can(TeacherStatementBatchWorkflowService::MANAGE_CAPABILITY)) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_statement_workflow');
        $_POST = wp_unslash($_POST);
        $operation = sanitize_key((string) ($_POST['workflow_operation'] ?? ''));
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS);
        try {
            $period = self::workflowPeriod();
            $workflow = new TeacherStatementBatchWorkflowService();
            $key = sanitize_text_field((string) ($_POST['command_key'] ?? ''));
            if ($key === '') $key = wp_generate_uuid4();
            $teacherIds = array_map('absint', (array) ($_POST['teacher_ids'] ?? array()));
            $statementIds = array_map('absint', (array) ($_POST['statement_ids'] ?? array()));
            if ($operation === 'generate') {
                $result = $workflow->generateDrafts($period, $teacherIds, $key);
                $args['finance_result'] = 'statement_workflow_generated';
                $args['workflow'] = 'drafts';
            } elseif ($operation === 'issue') {
                $result = $workflow->issue($statementIds, $period, $key);
                $args['finance_result'] = 'statement_workflow_issued';
                $args['workflow'] = 'issue';
            } elseif ($operation === 'send') {
                $result = $workflow->send($statementIds, $period, $key);
                $args['finance_result'] = 'statement_workflow_sent';
                $args['workflow'] = 'send';
            } else {
                throw new \InvalidArgumentException('statement_workflow_operation_invalid');
            }
            set_transient('dzn_finance_statement_workflow_' . get_current_user_id(), $result, 30 * MINUTE_IN_SECONDS);
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'statement_workflow_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#teacher-statement-workflow');
        exit;
    }

    /** Send an administrative batch summary to one staff address. */
    public static function handleStatementStaffSummary(): void {
        if (!current_user_can(TeacherStatementBatchWorkflowService::MANAGE_CAPABILITY)) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_statement_staff_summary');
        $_POST = wp_unslash($_POST);
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS);
        try {
            $result = get_transient('dzn_finance_statement_workflow_' . get_current_user_id());
            if (!is_array($result)) throw new \InvalidArgumentException('statement_workflow_result_required');
            $period = self::workflowPeriod();
            $sent = (new TeacherStatementBatchWorkflowService())->sendStaffSummary(
                $result,
                sanitize_text_field((string) ($_POST['staff_summary_email'] ?? '')),
                $period,
                sanitize_text_field((string) ($_POST['command_key'] ?? wp_generate_uuid4()))
            );
            $args['finance_result'] = !empty($sent['sent']) ? 'statement_staff_summary_sent' : 'statement_staff_summary_failed';
            if (empty($sent['sent'])) $args['finance_error'] = 'staff_summary_transport_failed';
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'statement_staff_summary_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#statement-batch-history');
        exit;
    }

    /** Download the Student receipts report as an auditable CSV. */
    public static function handleReceiptsReport(): void {
        if (!current_user_can(StudentReceiptsReportService::VIEW_CAPABILITY)) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_receipts_report');
        $_POST = wp_unslash($_POST);
        try {
            $report = (new StudentReceiptsReportService())->report(array(
                'month' => sanitize_text_field((string) ($_POST['report_month'] ?? '')),
                'start' => sanitize_text_field((string) ($_POST['report_start'] ?? '')),
                'end' => sanitize_text_field((string) ($_POST['report_end'] ?? '')),
            ));
            $csv = (new StudentReceiptsReportService())->csv($report);
        } catch (\Throwable) {
            wp_die('The receipts report could not be produced. No financial record was changed.', 'Report unavailable', array('response' => 400));
        }
        $filename = 'delnavazan-student-receipts-' . preg_replace('/[^0-9A-Za-z_-]+/', '-', (string) $report['period_label']) . '.csv';
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo "\xEF\xBB\xBF" . $csv;
        exit;
    }

    /** @return array<string,mixed> */
    private static function workflowPeriod(): array {
        $batch = new TeacherStatementBatchService();
        $binding = self::carriedPeriodBinding();
        $mode = sanitize_key((string) ($_POST['period_mode'] ?? 'persian_month'));
        if ($mode === 'custom') {
            return $batch->customPeriod(
                sanitize_text_field((string) ($_POST['period_start'] ?? '')),
                sanitize_text_field((string) ($_POST['period_end'] ?? '')),
                $binding
            );
        }
        $month = sanitize_text_field((string) ($_POST['persian_month'] ?? ''));
        if ($month === '') $month = PersianCalendar::previousMonthForInstant(gmdate('Y-m-d H:i:s'))['key'];
        return $batch->persianPeriod($month, $binding);
    }

    /**
     * The timezone binding the operator previewed, carried through the form.
     *
     * A posted zone is honoured only when it still names the exact recorded policy version the
     * preview bound, so the generate/issue/send step can never be steered to an arbitrary zone and a
     * later policy version can never silently re-mean the reviewed period. A retracted version or a
     * missing pair falls back to the current policy, which is a new period construction.
     *
     * @return array{timezone:?string,timezone_policy_version:?int}|null
     */
    private static function carriedPeriodBinding(): ?array {
        $zone = sanitize_text_field((string) ($_POST['statement_timezone'] ?? ''));
        $version = absint($_POST['timezone_policy_version'] ?? 0);
        if ($zone === '' || $version < 1) return null;
        $recorded = (new FinancePolicyService())->versionRow(FinanceRule::UNSET_POLICY_KEY, $version);
        if (!$recorded || (string) $recorded->policy_value !== $zone || !in_array((string) $recorded->status, array('active', 'superseded'), true)) return null;
        return StatementPeriod::binding($zone, $version);
    }

    /** Record one administrator-only manual refund and its review case. */
    public static function handleRefund(): void {
        if (!current_user_can(ManualRefundService::MANAGE_CAPABILITY)) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_refund');
        $_POST = wp_unslash($_POST);
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS);
        try {
            $result = (new ManualRefundService())->record(array(
                'offer_uid' => (string) ($_POST['offer_uid'] ?? ''),
                'obligation_sequence' => (string) ($_POST['obligation_sequence'] ?? ''),
                'amount' => (string) ($_POST['refund_amount'] ?? ''),
                'evidence_reference' => (string) ($_POST['evidence_reference'] ?? ''),
                'refunded_on' => (string) ($_POST['refunded_on'] ?? ''),
                'note' => (string) ($_POST['refund_note'] ?? ''),
            ), sanitize_text_field((string) ($_POST['command_key'] ?? '')));
            $args['finance_result'] = 'refund_recorded';
            if ((int) ($result['refund_review_id'] ?? 0) > 0) $args['finance_refund_review_id'] = (int) $result['refund_review_id'];
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'refund_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#refund-reviews');
        exit;
    }

    /** Release a pre-evidence reservation that was interrupted before evidence existed. */
    public static function handleRefundRelease(): void {
        if (!current_user_can('dzn_manage_refund_reviews')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_refund_release');
        $_POST = wp_unslash($_POST);
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS);
        try {
            (new ManualRefundService())->release(
                absint($_POST['reservation_id'] ?? 0),
                sanitize_key((string) ($_POST['reason_code'] ?? '')),
                sanitize_text_field((string) ($_POST['command_key'] ?? ''))
            );
            $args['finance_result'] = 'refund_reservation_released';
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'refund_reservation_release_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#refund-reviews');
        exit;
    }

    /**
     * The controlled release reasons, in the order the release form offers them.
     *
     * @return array<string,string> code => operator label
     */
    private static function releaseReasonChoices(): array {
        $labels = array(
            'abandoned_before_evidence' => 'The attempt was abandoned before any refund evidence existed',
            'duplicate_request' => 'The same refund was requested twice',
            'operator_recorded_error' => 'The wrong amount or reference was entered',
            'superseded_by_replacement' => 'A replacement refund request superseded this one',
        );
        $choices = array();
        foreach (ManualRefundService::RELEASE_REASON_CODES as $code) $choices[$code] = $labels[$code] ?? $code;
        return $choices;
    }

    /**
     * Route, resolve or dismiss one manual refund review.
     *
     * This is a review lifecycle over evidence that already exists, so its canonical authority is
     * `dzn_manage_refund_reviews`. It intentionally does not require payment-evidence ingestion,
     * which would only be needed if this action created a provider or commercial payment fact.
     */
    public static function handleRefundReview(): void {
        if (!current_user_can('dzn_manage_refund_reviews')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_refund_review');
        $_POST = wp_unslash($_POST);
        $operation = sanitize_key((string) ($_POST['refund_operation'] ?? ''));
        $caseId = absint($_POST['refund_review_id'] ?? 0);
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS);
        try {
            if ($caseId < 1) throw new \InvalidArgumentException('refund_review_required');
            $now = gmdate('Y-m-d H:i:s');
            $service = new RefundReviewService();
            $recordedAt = AdminCommandInput::instant($_POST, 'command_at', $now);
            $proof = array(
                'evidence_channel' => 'staff_record',
                'evidence_reference' => 'finance-refund-review:' . $operation . ':' . $caseId . ':' . $recordedAt,
                'evidence_at' => $recordedAt,
            );
            $key = AdminCommandInput::key($_POST, 'finance-refund-review-' . $operation . '-' . $caseId . '-');
            if ($operation === 'route') {
                $service->routeForReview($caseId, $proof, $key);
                $args['finance_result'] = 'refund_review_routed';
            } elseif ($operation === 'resolve') {
                $service->resolve($caseId, $proof + array('resolution_note' => sanitize_textarea_field((string) ($_POST['resolution_note'] ?? ''))), $key);
                $args['finance_result'] = 'refund_review_resolved';
            } elseif ($operation === 'dismiss') {
                $service->dismiss($caseId, $proof, $key);
                $args['finance_result'] = 'refund_review_dismissed';
            } else {
                throw new \InvalidArgumentException('refund_review_operation_invalid');
            }
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'refund_review_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#refund-reviews');
        exit;
    }

    /** Enable/disable monthly draft-only scheduling or run the previous month now. */
    public static function handleStatementSchedule(): void {
        if (!current_user_can('dzn_manage_finance_statements')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_statement_schedule');
        $_POST = wp_unslash($_POST);
        $operation = sanitize_key((string) ($_POST['schedule_operation'] ?? ''));
        $args = array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS);
        try {
            $schedule = new TeacherStatementScheduleService();
            if ($operation === 'enable') { $schedule->setEnabled(true); $args['finance_result'] = 'statement_schedule_enabled'; }
            elseif ($operation === 'disable') { $schedule->setEnabled(false); $args['finance_result'] = 'statement_schedule_disabled'; }
            elseif ($operation === 'run') {
                $result = $schedule->runPreviousMonth(false);
                $args['finance_result'] = (string) ($result['state'] ?? '') === 'completed' ? 'statement_schedule_ran' : 'statement_schedule_failed';
            } else throw new \InvalidArgumentException('statement_schedule_operation_invalid');
        } catch (\Throwable $error) {
            $args['finance_result'] = 'error';
            $message = trim($error->getMessage());
            $args['finance_error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'statement_schedule_failed';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#statement-schedule');
        exit;
    }

    public static function exportStatement(): void {
        if (!current_user_can('dzn_view_finance_authority')) wp_die('Forbidden', 403);
        check_admin_referer('dzn_finance_statement_export');
        $_POST = wp_unslash($_POST);
        $statementId = absint($_POST['statement_id'] ?? 0);
        $download = !empty($_POST['download']);
        try {
            $statement = (new TeacherStatementReadService())->statement($statementId);
            $teacher = (new FinanceAdminReadService())->teacherIdentity((int) $statement['teacher_id']);
            $statement['teacher_name'] = $teacher['name'] ?? '';
            $statement['teacher_reference'] = $teacher['reference'] ?? '';
            $lines = (new FinanceAdminReadService())->statementLines($statementId);
            $html = (new StatementTemplateService())->render($statement, $lines, (new FinanceSettingsService())->template(), self::academyName());
            nocache_headers();
            header('Content-Type: text/html; charset=utf-8');
            if ($download) header('Content-Disposition: attachment; filename="teacher-statement-' . $statementId . '.html"');
            echo $html;
            exit;
        } catch (\Throwable) {
            wp_die('The statement could not be rendered. No financial record was changed.', 'Statement unavailable', array('response' => 404));
        }
    }

    private static function renderPayments(FinanceAdminReadService $read): void {
        if (!current_user_can('dzn_view_payment_execution_authority')) { self::denied('Payment execution view authority is required.'); return; }
        $redesign = new FinanceAdminRedesignReadService();
        $counts = $read->paymentCounts();
        $summary = array();
        try { $summary = $redesign->financeSummary(); } catch (\Throwable) { $summary = array(); }
        echo '<section class="dzn-finance-panel"><h2>Student payments</h2><p>Confirmed settlements, outstanding obligations and administrator-recorded offline payments. A checkout attempt is never shown as received money; confirmed paid amounts come only from accepted settlement evidence.</p>';
        echo '<p><strong>Pending Checkout attempts usually need no action.</strong> They resolve when Stripe confirms the payment or the session expires. Act only when a learner reports a completed payment that is still pending: review the retained attempt in <a href="' . esc_url(admin_url('admin.php?page=' . PaymentExecutionController::MENU_SLUG)) . '">Payment Execution</a>. Do not record a paid outcome here.</p>';
        echo '<div class="dzn-finance-cards">';
        foreach (array('all' => 'All attempts', 'pending' => 'Pending', 'checkout_completed' => 'Checkout complete', 'failed' => 'Failed', 'settled' => 'Settled', 'refunded' => 'Refund evidence') as $key => $label) {
            echo '<a class="dzn-finance-card" href="' . esc_url(add_query_arg(array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS, 'state' => $key), admin_url('admin.php'))) . '"><span>' . esc_html($label) . '</span><strong>' . esc_html((string) ($counts[$key] ?? 0)) . '</strong></a>';
        }
        echo '</div>';
        if ($summary !== array()) self::renderFinanceSummaryStrip($summary, 'This month at a glance');
        echo '<p class="dzn-finance-toolbar"><a class="button" href="#active-student-payments">Active student payments</a> <a class="button" href="#student-receipts-report">Student receipts report</a> <a class="button" href="#refund-reviews">Refunds</a> <a class="button" href="#intro-payments">Introductory lesson payments</a></p>';
        self::renderActiveStudentPayments($redesign);
        self::renderStudentPaymentDetail($redesign);
        self::renderRecentSettlements($read);
        self::renderOutstandingObligations($read);
        self::renderCheckoutAttempts($read, $counts);
        self::renderInstalmentSchedules($read);
        self::renderPromotionCodes();
        self::renderStudentReceiptsReport();
        self::renderRefundWorkspace($read);
        self::renderIntroPayments($read);
        echo '<p class="description">Failed or unmatched Stripe events are reconciled only through the existing guarded action in the payment execution service. No provider payload or secret is shown here.</p>';
        self::exportButton('payments', 'Export payments CSV');
        if (current_user_can(FinanceExportService::REFUNDS_CAPABILITY)) self::exportButton('refunds', 'Export refunds CSV');
        echo '</section>';
    }

    /** Shared summary strip used on Student payments and Settings. */
    public static function renderFinanceSummaryStrip(array $summary, string $heading = ''): void {
        if ($heading !== '') echo '<h3 class="dzn-finance-summary__heading">' . esc_html($heading) . '</h3>';
        echo '<div class="dzn-finance-summary">';
        $blocks = array(
            array('title' => 'Confirmed receipts this month', 'rows' => (array)($summary['receipts'] ?? array()), 'mode' => 'gross', 'source' => (string)($summary['receipts_source'] ?? 'Accepted settlement evidence.')),
            array('title' => 'Outstanding due this month', 'rows' => (array)($summary['due_this_month'] ?? array()), 'mode' => 'due', 'source' => (string)($summary['due_source'] ?? 'Canonical obligations.')),
            array('title' => 'Expected due next month', 'rows' => (array)($summary['due_next_month'] ?? array()), 'mode' => 'due', 'source' => (string)($summary['due_source'] ?? 'Canonical obligations.')),
        );
        foreach ($blocks as $block) {
            echo '<div class="dzn-finance-summary__block"><h4>' . esc_html($block['title']) . '</h4>';
            if (!$block['rows']) {
                echo '<p class="dzn-finance-muted">None recorded.</p>';
            } else {
                echo '<dl>';
                foreach ($block['rows'] as $row) {
                    $currency = (string)($row['currency'] ?? '');
                    $amount = $block['mode'] === 'gross' ? (int)($row['gross_minor'] ?? 0) : (int)($row['amount_minor'] ?? 0);
                    echo '<div><dt>' . esc_html($currency) . '</dt><dd>' . esc_html(PricingMoney::format($amount, $currency)) . '</dd></div>';
                }
                echo '</dl>';
            }
            echo '<p class="description">Source: ' . esc_html($block['source']) . '</p></div>';
        }
        echo '</div>';
    }

    /** Searchable, sortable active-student payment table. */
    private static function renderActiveStudentPayments(FinanceAdminRedesignReadService $service): void {
        $filters = array(
            'q' => self::query('student_q'), 'sort' => self::query('student_sort'),
            'status' => self::query('student_status'),
        );
        $page = max(1, absint($_GET['student_paged'] ?? 1));
        $data = $service->activeStudentPayments($filters, $page, 25);
        echo '<section class="dzn-finance-settings-section" id="active-student-payments"><h3>Active student payments</h3>';
        echo '<p>Every current or authorised enrolment and its latest live offer. Confirmed paid is the sum of accepted settlements; outstanding is the canonical offer amount minus those settlements. Select a row to open that exact student and obligation.</p>';
        echo '<form method="get" class="dzn-finance-filter"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_PAYMENTS) . '">';
        echo '<label for="student-q">Search student, course, teacher, term or offer</label><input id="student-q" type="search" name="student_q" value="' . esc_attr($filters['q']) . '">';
        echo '<label for="student-status">Payment state</label><select id="student-status" name="student_status"><option value="">All active students</option><option value="outstanding"' . selected($filters['status'], 'outstanding', false) . '>Outstanding</option><option value="overdue"' . selected($filters['status'], 'overdue', false) . '>Overdue</option><option value="instalments"' . selected($filters['status'], 'instalments', false) . '>Instalment plans</option></select>';
        echo '<label for="student-sort">Sort</label><select id="student-sort" name="student_sort"><option value="student"' . selected($filters['sort'], 'student', false) . '>Student</option><option value="course"' . selected($filters['sort'], 'course', false) . '>Course</option><option value="teacher"' . selected($filters['sort'], 'teacher', false) . '>Teacher</option><option value="paid"' . selected($filters['sort'], 'paid', false) . '>Confirmed paid</option><option value="outstanding"' . selected($filters['sort'], 'outstanding', false) . '>Outstanding</option><option value="due"' . selected($filters['sort'], 'due', false) . '>Next due</option><option value="renewals"' . selected($filters['sort'], 'renewals', false) . '>Renewals</option></select>';
        echo '<button class="button">Apply</button><a class="button-link" href="' . esc_url(self::tabUrl(self::TAB_PAYMENTS) . '#active-student-payments') . '">Reset</a></form>';
        echo '<table class="widefat striped dzn-finance-table dzn-finance-table--students"><thead><tr><th>Student / enrolment</th><th>Course / teacher</th><th>Term / renewals</th><th>Plan / method</th><th>Confirmed paid</th><th>Outstanding</th><th>Next due</th><th>Days</th><th>Replacements</th></tr></thead><tbody>';
        if (!$data['rows']) echo '<tr><td colspan="9">No active student payment row matches these filters.</td></tr>';
        foreach ($data['rows'] as $row) {
            $url = add_query_arg(array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS, 'student_id' => (int)$row['student_id'], 'offer_uid' => $row['offer_uid']), admin_url('admin.php')) . '#student-payment-detail';
            $days = $row['days_until_due'];
            $daysLabel = $days === null ? '—' : ($days < 0 ? 'Overdue ' . abs((int)$days) . 'd' : ((int)$days === 0 ? 'Due today' : (int)$days . 'd'));
            $currency = (string)$row['currency'];
            echo '<tr><td><a href="' . esc_url($url) . '"><strong>' . esc_html($row['student_name'] ?: 'Student #' . $row['student_id']) . '</strong></a><br><small>' . esc_html($row['student_reference']) . ' · ' . esc_html($row['enrolment_reference']) . '</small></td>';
            echo '<td>' . esc_html($row['course_name'] ?: '—') . '<br><small>' . esc_html($row['teacher_name'] ?: 'No teacher') . '</small></td>';
            echo '<td>' . esc_html($row['term_reference'] ?: '—') . '<br><small>' . esc_html((string)$row['renewals']) . ' renewal(s)</small></td>';
            echo '<td>' . esc_html($row['plan_label']) . '<br><small>' . esc_html($row['payment_method']) . '</small></td>';
            echo '<td>' . esc_html($currency !== '' ? PricingMoney::format((int)$row['confirmed_paid_minor'], $currency) : '—') . ($row['refunded_minor'] > 0 ? '<br><small>Refunded ' . esc_html(PricingMoney::format((int)$row['refunded_minor'], $currency)) . '</small>' : '') . '</td>';
            echo '<td><strong>' . esc_html($currency !== '' ? PricingMoney::format((int)$row['outstanding_minor'], $currency) : '—') . '</strong>'
                . ((int)$row['discount_minor'] > 0 ? '<br><small>Applied discount: ' . esc_html($row['discount_label']) . '</small>' : '')
                . '</td>';
            echo '<td>' . esc_html($row['next_due_label']) . '</td>';
            echo '<td>' . ($row['due_state'] === 'overdue' ? '<span class="dzn-finance-pill dzn-finance-pill--danger">' : '<span class="dzn-finance-pill">') . esc_html($daysLabel) . '</span></td>';
            echo '<td>' . esc_html((string)$row['replacements_used']) . '</td></tr>';
        }
        echo '</tbody></table>';
        if ((int)$data['pages'] > 1) {
            $base = array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS) + array_filter($filters, static fn($value) => $value !== '');
            echo '<p class="tablenav">Student page ' . esc_html((string)$data['page']) . ' of ' . esc_html((string)$data['pages']);
            if ((int)$data['page'] > 1) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('student_paged' => (int)$data['page'] - 1), admin_url('admin.php'))) . '#active-student-payments">Previous</a>';
            if ((int)$data['page'] < (int)$data['pages']) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('student_paged' => (int)$data['page'] + 1), admin_url('admin.php'))) . '#active-student-payments">Next</a>';
            echo '</p>';
        }
        echo '<p class="description">Days are counted in the academy reporting timezone, ' . esc_html(PersianCalendar::DEFAULT_TIMEZONE) . '. “Before Lesson 7” is shown only where the existing funding authority has no explicit due date; no deadline is invented.</p></section>';
    }

    /** Exact student and obligation context for a selected active-student row. */
    private static function renderStudentPaymentDetail(FinanceAdminRedesignReadService $service): void {
        $studentId = absint($_GET['student_id'] ?? 0);
        if ($studentId < 1) return;
        $offerUid = self::query('offer_uid');
        $detail = $service->studentPaymentDetail($studentId, $offerUid);
        if ($detail === null) {
            echo '<section class="dzn-finance-settings-section" id="student-payment-detail"><h3>Student payment detail</h3><p>That student could not be read.</p></section>';
            return;
        }
        echo '<section class="dzn-finance-settings-section" id="student-payment-detail"><h3>Student payment detail · ' . esc_html((string)$detail['student']['name']) . '</h3>';
        echo '<p>' . esc_html((string)$detail['student']['reference']) . ($detail['enrolment'] ? ' · enrolment ' . esc_html((string)$detail['enrolment']['reference']) . ' (' . esc_html((string)$detail['enrolment']['state']) . ')' : '') . '</p>';
        echo '<p>' . esc_html((string)($detail['course']['name'] ?? 'No course')) . ' · ' . esc_html((string)($detail['teacher']['name'] ?? 'No teacher')) . ' · ' . esc_html((string)($detail['term']['reference'] ?? 'No current term')) . '</p>';
        echo '<p><a class="button" href="' . esc_url(add_query_arg(array('page' => 'dzn-student', 'student_id' => (int)$detail['student']['id']), admin_url('admin.php'))) . '">Open student profile</a> <a class="button" href="' . esc_url(self::tabUrl(self::TAB_PAYMENTS) . '#active-student-payments') . '">Back to active students</a></p>';
        if ($detail['offer'] !== null) {
            $offer = $detail['offer'];
            echo '<p><strong>Offer ' . esc_html((string)$offer['reference']) . '</strong> · ' . esc_html((string)$offer['state']) . ' · ' . esc_html((string)$offer['plan_kind']) . ' · ' . esc_html(PricingMoney::format((int)$offer['amount_due_minor'], (string)$offer['currency'])) . ' · ' . esc_html((string)$offer['committed_sessions']) . ' lessons</p>';
            echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Instalment</th><th>Lessons</th><th>Amount</th><th>Due</th><th>Settled</th><th>Refunded</th><th>State</th></tr></thead><tbody>';
            foreach ((array)$detail['obligations'] as $obligation) {
                $settled = $obligation->settled_at !== null;
                echo '<tr><td>#' . (int)$obligation->obligation_sequence . '</td><td>' . (int)$obligation->sessions_from . '–' . (int)$obligation->sessions_to . '</td><td>' . esc_html(PricingMoney::format((int)$obligation->amount_minor, (string)$obligation->currency)) . '</td><td>' . esc_html((string)($obligation->due_at ?? ($obligation->obligation_sequence === 2 ? 'Before Lesson 7' : 'Not scheduled'))) . '</td><td>' . ($settled ? esc_html((string)$obligation->settled_at) : 'Not settled') . '</td><td>' . ((int)$obligation->refunded_minor > 0 ? esc_html(PricingMoney::format((int)$obligation->refunded_minor, (string)$obligation->currency)) : '—') . '</td><td><span class="dzn-finance-pill">' . esc_html($settled ? 'Settled' : 'Outstanding') . '</span></td></tr>';
            }
            echo '</tbody></table>';
        }
        if ((array)$detail['settlements'] !== array()) {
            echo '<h4>Settlements</h4><table class="widefat striped dzn-finance-table"><thead><tr><th>Settled</th><th>Amount</th><th>Source</th><th>Evidence</th></tr></thead><tbody>';
            foreach ((array)$detail['settlements'] as $settlement) echo '<tr><td>' . esc_html((string)$settlement->settled_at) . '</td><td>' . esc_html(PricingMoney::format((int)$settlement->amount_minor, (string)$settlement->currency)) . '</td><td>' . esc_html((string)$settlement->provider_key) . '</td><td>' . esc_html((string)$settlement->evidence_kind . ' · ' . (string)$settlement->processing_state) . '</td></tr>';
            echo '</tbody></table>';
        }
        if ((array)$detail['discounts'] !== array()) {
            echo '<h4>Applied discounts</h4><ul>';
            foreach ((array)$detail['discounts'] as $discount) echo '<li>' . esc_html((string)$discount->source_type . ' · ' . (string)$discount->kind . ' · ' . PricingMoney::format((int)$discount->applied_amount_minor, (string)$discount->currency)) . '</li>';
            echo '</ul>';
        }
        echo '<p class="description">Replacement lessons used: ' . (int)$detail['replacements_used'] . '. Manual refunds and ledger entries remain separate paths; this detail creates neither.</p></section>';
    }

    /** Manual Payment: collectable standard-course obligations and the guarded manual-settlement action. */
    private static function renderOutstandingObligations(FinanceAdminReadService $read): void {
        $filters = array(
            'q' => self::query('ob_q'), 'state' => self::query('ob_state'),
            'from' => self::query('ob_from'), 'through' => self::query('ob_through'),
        );
        $page = max(1, absint($_GET['ob_paged'] ?? 1));
        $data = $read->outstandingObligations($filters, $page);
        $canManage = ManualPaymentSettlementService::canSettleStandard();
        echo '<details class="dzn-finance-settings-section" id="outstanding-payments"><summary><strong>Manual Payment</strong> · ' . esc_html((string) (int) $data['total']) . ' obligation(s)</summary>';
        echo '<p>Every collectable obligation with a positive amount. Recording a payment here uses the same canonical settlement and funding authority as Stripe: it creates the purchase, entitlement and academic funding exactly once. The amount is read from the stored obligation and is never entered by the browser.</p>';
        echo '<form method="get" class="dzn-finance-filter"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_PAYMENTS) . '">';
        echo '<label for="ob-q">Search student, offer or obligation</label><input id="ob-q" type="search" name="ob_q" value="' . esc_attr($filters['q']) . '">';
        echo '<label for="ob-state">Status</label><select id="ob-state" name="ob_state"><option value="">All outstanding</option><option value="overdue"' . selected($filters['state'], 'overdue', false) . '>Overdue</option><option value="instalment"' . selected($filters['state'], 'instalment', false) . '>Two-instalment plans</option></select>';
        echo '<label for="ob-from">From</label><input id="ob-from" type="date" name="ob_from" value="' . esc_attr($filters['from']) . '">';
        echo '<label for="ob-through">Through</label><input id="ob-through" type="date" name="ob_through" value="' . esc_attr($filters['through']) . '">';
        echo '<button class="button">Filter manual payments</button></form>';
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Student</th><th>Course / offer</th><th>Instalment</th><th>Amount</th><th>Due</th><th>State</th><th>Settlement</th></tr></thead><tbody>';
        if (!$data['rows']) echo '<tr><td colspan="7">No manual payment obligation matches these filters.</td></tr>';
        foreach ($data['rows'] as $row) {
            $overdue = $row->due_at !== null && (string) $row->due_at < gmdate('Y-m-d H:i:s');
            $instalment = (int) $row->obligation_sequence;
            $plan = (string) $row->plan_kind === 'two_instalments' ? 'Two instalments' : 'Full term';
            $predecessor = (int) ($row->predecessor_outstanding ?? 0) === 1;
            $state = $overdue ? 'Overdue' : 'Outstanding';
            $due = $row->due_at !== null ? (string) $row->due_at : ($instalment === 2 ? 'Before Lesson 7' : 'Not scheduled');
            $action = '—';
            if ($canManage) {
                $action = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-manual-pay">'
                    . '<input type="hidden" name="action" value="dzn_finance_manual_payment"><input type="hidden" name="payment_kind" value="standard">'
                    . '<input type="hidden" name="offer_uid" value="' . esc_attr((string) $row->offer_uid) . '">'
                    . '<input type="hidden" name="obligation_sequence" value="' . esc_attr((string) $instalment) . '">'
                    . '<input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">'
                    . wp_nonce_field('dzn_finance_manual_payment', '_wpnonce', true, false)
                    . '<label>Reference<input type="text" name="evidence_reference" maxlength="191" required placeholder="Bank / receipt reference"></label>'
                    . '<label>Received<input type="date" name="received_on" value="' . esc_attr(gmdate('Y-m-d')) . '" max="' . esc_attr(gmdate('Y-m-d')) . '" required></label>'
                    . '<button class="button button-small">Mark paid</button></form>';
            }
            echo '<tr><td>' . esc_html((string) ($row->student_name ?: '—')) . '<br><small>' . esc_html((string) ($row->student_reference ?: '')) . '</small></td>'
                . '<td>' . esc_html((string) ($row->course_name ?: '—')) . '<br><small>' . esc_html('Offer ' . (string) ($row->offer_reference ?: $row->offer_uid) . ' · ' . $plan . ' · ' . (int) $row->committed_sessions . ' lessons') . '</small></td>'
                . '<td>#' . esc_html((string) $instalment) . '<br><small>Lessons ' . esc_html((string) $row->sessions_from . '–' . (string) $row->sessions_to) . '</small></td>'
                . '<td>' . esc_html(PricingMoney::format((int) $row->amount_minor, (string) $row->currency)) . '</td>'
                . '<td>' . esc_html($due) . '</td>'
                . '<td><span class="dzn-finance-pill">' . esc_html($state) . '</span>'
                . ((string) $row->offer_state === 'issued' && $row->expires_at !== null ? '<br><small>Offer expires ' . esc_html((string) $row->expires_at) . '</small>' : '')
                . ($predecessor ? '<br><small>Earlier instalment outstanding — funding stays blocked until it settles.</small>' : '')
                . '</td><td>' . $action . '</td></tr>';
        }
        echo '</tbody></table>';
        if ((int) $data['pages'] > 1) {
            $base = array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS) + array_filter(array('ob_q' => $filters['q'], 'ob_state' => $filters['state'], 'ob_from' => $filters['from'], 'ob_through' => $filters['through']), static fn($value) => $value !== '');
            echo '<p class="tablenav">Manual Payment page ' . esc_html((string) $data['page']) . ' of ' . esc_html((string) $data['pages']);
            if ((int) $data['page'] > 1) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('ob_paged' => (int) $data['page'] - 1), admin_url('admin.php'))) . '">Previous</a>';
            if ((int) $data['page'] < (int) $data['pages']) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('ob_paged' => (int) $data['page'] + 1), admin_url('admin.php'))) . '">Next</a>';
            echo '</p>';
        }
        echo '<p class="description">A manual payment is recorded as staff evidence with a required receipt/reference and the actual receipt date. It never rewrites a Stripe checkout, and an already-settled obligation cannot be settled again.</p>';
        if (!$canManage) echo '<p class="description">Recording an offline standard payment requires both the payment-execution and the payment-evidence ingestion authorities.</p>';
        echo '</details>';
    }

    /** Authoritative recent settlements, including offline payments with no checkout attempt. */
    private static function renderRecentSettlements(FinanceAdminReadService $read): void {
        $settlements = $read->recentSettlements(25);
        echo '<h3 id="recent-settlements">Recent settlements</h3><p>Authoritative settlement facts, including offline payments that have no checkout attempt. Provider references remain digested and are not displayed. A checkout attempt is not included here unless an accepted settlement exists.</p>';
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Settled</th><th>Student</th><th>Course / offer</th><th>Instalment</th><th>Amount</th><th>Source</th><th>State</th></tr></thead><tbody>';
        if (!$settlements) echo '<tr><td colspan="7">No payment settlement has been recorded yet.</td></tr>';
        foreach ($settlements as $row) {
            $provider = (string) $row->provider_key;
            $source = $provider === 'manual' ? 'Manual / offline' : ($provider === 'stripe' ? 'Stripe' : ucfirst($provider));
            echo '<tr><td>' . esc_html((string) $row->settled_at) . '</td>'
                . '<td>' . esc_html((string) ($row->student_name ?: '—')) . '<br><small>' . esc_html((string) ($row->student_reference ?: '')) . '</small></td>'
                . '<td>' . esc_html((string) ($row->course_name ?: '—')) . '<br><small>' . esc_html('Offer ' . (string) ($row->offer_reference ?: $row->offer_uid)) . '</small></td>'
                . '<td>#' . esc_html((string) (int) $row->obligation_sequence) . '<br><small>Lessons ' . esc_html((string) $row->sessions_from . '–' . (string) $row->sessions_to) . '</small></td>'
                . '<td>' . esc_html(PricingMoney::format((int) $row->amount_minor, (string) $row->currency)) . '</td>'
                . '<td>' . esc_html($source) . '<br><small>' . esc_html((string) $row->evidence_kind) . '</small></td>'
                . '<td><span class="dzn-finance-pill">' . esc_html((string) $row->processing_state) . '</span>' . ($row->reason_code ? '<br><small>' . esc_html((string) $row->reason_code) . '</small>' : '') . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /** Checkout attempts and their payment records, grouped one row per student. */
    private static function renderCheckoutAttempts(FinanceAdminReadService $read, array $counts): void {
        $filters = array('q' => self::query('q'), 'state' => self::query('state'), 'from' => self::query('from'), 'through' => self::query('through'));
        $page = max(1, absint($_GET['paged'] ?? 1));
        $data = $read->payments($filters, $page);
        echo '<details class="dzn-finance-settings-section" id="checkout-attempts"><summary><strong>Checkout attempts and payment records</strong> · ' . esc_html((string)($counts['all'] ?? 0)) . ' attempt(s)</summary>';
        echo '<p>A completed Checkout is not an accepted settlement. Pending attempts usually need no action: they resolve when Stripe confirms the payment or the session expires. If a learner reports a completed payment that is still pending, review the retained attempt in Payment Execution. Administrator-recorded offline payments do not need a Checkout attempt; they appear under Recent settlements.</p>';
        self::filterForm(self::TAB_PAYMENTS, array(
            'q' => array('label' => 'Search student, offer, purchase or attempt', 'type' => 'search'),
            'state' => array('label' => 'Status', 'type' => 'select', 'options' => array('' => 'All statuses', 'pending' => 'Pending', 'checkout_completed' => 'Checkout complete (not yet settled)', 'settled' => 'Settled', 'failed' => 'Failed', 'refunded' => 'Refund evidence')),
            'from' => array('label' => 'From', 'type' => 'date'), 'through' => array('label' => 'Through', 'type' => 'date'),
        ), $filters);
        $grouped = array();
        foreach ($data['rows'] as $row) {
            $key = trim((string) ($row->student_reference ?? ''));
            if ($key === '') $key = trim((string) ($row->student_name ?? ''));
            if ($key === '') $key = 'attempt-' . (int) ($row->id ?? 0);
            if (!isset($grouped[$key])) {
                $grouped[$key] = array('name' => (string) ($row->student_name ?: 'Unknown student'), 'reference' => (string) ($row->student_reference ?: ''), 'rows' => array());
            }
            $grouped[$key]['rows'][] = $row;
        }
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Student</th><th>Attempts and payment records</th></tr></thead><tbody>';
        if (!$grouped) echo '<tr><td colspan="2">No payments match these filters.</td></tr>';
        foreach ($grouped as $student) {
            echo '<tr><td><strong>' . esc_html($student['name']) . '</strong>' . ($student['reference'] !== '' ? '<br><small>' . esc_html($student['reference']) . '</small>' : '') . '</td><td><ul class="dzn-finance-line-list">';
            foreach ($student['rows'] as $row) {
                $rowState = (string) $row->state;
                $paid = (int) ($row->settled_evidence ?? 0) > 0;
                $refund = (int) ($row->refund_evidence ?? 0) > 0;
                $reconciliation = $refund ? 'Refund evidence recorded'
                    : ($paid ? 'Settlement recorded'
                    : ($rowState === 'completed' ? 'Checkout complete; settlement not accepted'
                    : ($rowState === 'failed' ? 'Failed / needs review' : 'Awaiting payment')));
                $offer = (string) ($row->offer_reference ?: ('#' . (int) $row->id));
                $instalment = $row->obligation_sequence !== null && $row->obligation_sequence !== '' ? ' · Instalment #' . (int) $row->obligation_sequence : '';
                echo '<li><strong>' . esc_html((string) $row->created_at) . ' · ' . esc_html(PricingMoney::format((int) $row->amount_minor, (string) $row->currency)) . '</strong>'
                    . ' · ' . esc_html((string) ($row->course_name ?: '—')) . ' · Offer ' . esc_html($offer) . esc_html($instalment)
                    . '<br><span class="dzn-finance-pill">' . esc_html($rowState) . '</span>'
                    . ($row->close_reason ? ' <small>' . esc_html((string) $row->close_reason) . '</small>' : '')
                    . ' · ' . esc_html($reconciliation) . ' <small>(' . esc_html((string) ($row->provider_key ?: 'provider')) . ')</small>'
                    . '<br><code>' . esc_html((string) $row->uid) . '</code>'
                    . ($row->purchase_reference ? ' · <small>Purchase ' . esc_html((string) $row->purchase_reference) . ($row->purchase_state ? ' (' . esc_html((string) $row->purchase_state) . ')' : '') . '</small>' : '')
                    . '</li>';
            }
            echo '</ul></td></tr>';
        }
        echo '</tbody></table>';
        self::pagination($data, self::TAB_PAYMENTS, $filters);
        echo '</details>';
    }

    /** Student receipts report for a calendar month or custom date range. */
    private static function renderStudentReceiptsReport(): void {
        if (!current_user_can(StudentReceiptsReportService::VIEW_CAPABILITY)) return;
        $month = self::query('report_month');
        $start = self::query('report_start');
        $end = self::query('report_end');
        $report = null;
        $error = '';
        if ($month !== '' || ($start !== '' && $end !== '')) {
            try {
                $report = (new StudentReceiptsReportService())->report(array('month' => $month, 'start' => $start, 'end' => $end));
            } catch (\Throwable $exception) {
                $code = trim($exception->getMessage());
                $error = OperatorRefusalCopy::sentence($code) ?? $code;
            }
        }
        echo '<section class="dzn-finance-settings-section" id="student-receipts-report"><h3>Student receipts report</h3>';
        echo '<p>Confirmed student payments and accepted refunds for a calendar month or custom range. Receipts are dated by the recorded settlement/received date; refunds by accepted refund evidence. Boundaries are <strong>' . esc_html(StudentReceiptsReportService::TIMEZONE) . '</strong>. Currencies are never combined. This is a receipts report, not a tax invoice.</p>';
        echo '<form method="get" class="dzn-finance-filter"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_PAYMENTS) . '">';
        echo '<label for="report-month">Calendar month<input id="report-month" type="month" name="report_month" value="' . esc_attr($month) . '"></label>';
        echo '<label for="report-start">Custom start<input id="report-start" type="date" name="report_start" value="' . esc_attr($start) . '"></label>';
        echo '<label for="report-end">Custom end<input id="report-end" type="date" name="report_end" value="' . esc_attr($end) . '"></label>';
        echo '<button class="button button-primary">Show report</button></form>';
        if ($error !== '') echo '<div class="notice notice-error inline"><p>The report could not be produced: ' . esc_html($error) . '.</p></div>';
        if ($report !== null) {
            echo '<h4>' . esc_html((string)$report['period_label']) . '</h4>';
            echo '<p class="description">' . esc_html((string)$report['date_basis']) . ' Generated ' . esc_html((string)$report['generated_at']) . ' UTC.' . (empty($report['include_refunds']) ? ' Refund rows are hidden because your role lacks refund-view authority; totals therefore show receipts only.' : '') . '</p>';
            echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Gross receipts</th><th>Refunds</th><th>Net receipts</th></tr></thead><tbody>';
            if (!$report['totals']) echo '<tr><td colspan="4">No confirmed receipt or accepted refund falls in this period.</td></tr>';
            foreach ((array)$report['totals'] as $total) echo '<tr><td>' . esc_html((string)$total['currency']) . '</td><td>' . esc_html(PricingMoney::format((int)$total['gross_minor'], (string)$total['currency'])) . '</td><td>' . esc_html(PricingMoney::format((int)$total['refunds_minor'], (string)$total['currency'])) . '</td><td><strong>' . esc_html(PricingMoney::format((int)$total['net_minor'], (string)$total['currency'])) . '</strong></td></tr>';
            echo '</tbody></table>';
            foreach ((array)$report['sources'] as $currency => $sources) {
                echo '<h5>' . esc_html((string)$currency) . ' by source</h5><table class="widefat striped dzn-finance-table"><thead><tr><th>Source</th><th>Gross</th><th>Refunds</th></tr></thead><tbody>';
                foreach ((array)$sources as $source) echo '<tr><td>' . esc_html((string)$source['source_label']) . '</td><td>' . esc_html(PricingMoney::format((int)$source['gross_minor'], (string)$currency)) . '</td><td>' . esc_html(PricingMoney::format((int)$source['refunds_minor'], (string)$currency)) . '</td></tr>';
                echo '</tbody></table>';
            }
            echo '<details><summary>Transaction rows (' . count((array)$report['rows']) . ')</summary><table class="widefat striped dzn-finance-table"><thead><tr><th>Type</th><th>Date</th><th>Student</th><th>Course / offer</th><th>Amount</th><th>Source</th></tr></thead><tbody>';
            foreach ((array)$report['rows'] as $row) echo '<tr><td>' . esc_html(ucfirst((string)$row['type'])) . '</td><td>' . esc_html((string)$row['transaction_at']) . '</td><td>' . esc_html((string)$row['student_name']) . '<br><small>' . esc_html((string)$row['student_reference']) . '</small></td><td>' . esc_html((string)$row['course_name']) . '<br><small>' . esc_html((string)$row['offer_reference']) . '</small></td><td>' . esc_html((string)$row['amount_display']) . '</td><td>' . esc_html((string)$row['source_label']) . '</td></tr>';
            echo '</tbody></table></details>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form">';
            echo '<input type="hidden" name="action" value="dzn_finance_receipts_report"><input type="hidden" name="report_month" value="' . esc_attr($month) . '"><input type="hidden" name="report_start" value="' . esc_attr($start) . '"><input type="hidden" name="report_end" value="' . esc_attr($end) . '">';
            wp_nonce_field('dzn_finance_receipts_report');
            echo '<button class="button">Download auditable CSV</button></form>';
        }
        echo '</section>';
    }

    /** Introductory payments remain available for paid mode, collapsed while introductions are free. */
    private static function renderIntroPayments(FinanceAdminReadService $read): void {
        $introCounts = $read->introPaymentCounts();
        $mode = 'free';
        try {
            foreach ((new RegionalPricingService())->activeAll() as $region) {
                if ((string)($region['introductory_mode'] ?? 'free') === RegionalPricingRule::INTRO_PAID) { $mode = 'paid'; break; }
            }
        } catch (\Throwable) { $mode = 'free'; }
        $filters = array('q' => self::query('q'), 'state' => self::query('state'), 'from' => self::query('from'), 'through' => self::query('through'));
        $introPage = max(1, absint($_GET['intro_paged'] ?? 1));
        $introFilters = $filters;
        if (in_array((string)($introFilters['state'] ?? ''), array('successful', 'settled', 'checkout_completed'), true)) $introFilters['state'] = 'paid';
        $intro = $read->introPayments($introFilters, $introPage);
        echo '<details class="dzn-finance-settings-section" id="intro-payments"><summary><strong>Introductory lesson payments</strong> · ' . esc_html((string)($introCounts['all'] ?? 0)) . ' obligation(s) · ' . ($mode === 'free' ? 'currently free' : 'paid mode configured') . '</summary>';
        echo $mode === 'free'
            ? '<p>Every configured region is currently in free introductory mode. No introductory charge is created; this section stays available so paid-intro evidence is preserved if pricing changes.</p>'
            : '<p>Paid introductions use the same verified Stripe webhook and test-mode adapter. A free introduction has no row here and never creates a charge.</p>';
        echo '<div class="dzn-finance-cards">';
        foreach (array('all' => 'All intro obligations', 'pending' => 'Awaiting payment', 'paid' => 'Paid', 'failed' => 'Failed attempt', 'refunded' => 'Refunded') as $key => $label) echo '<div class="dzn-finance-card"><span>' . esc_html($label) . '</span><strong>' . esc_html((string) ($introCounts[$key] ?? 0)) . '</strong></div>';
        echo '</div><table class="widefat striped dzn-finance-table"><thead><tr><th>Created</th><th>Student</th><th>Intro course</th><th>Amount</th><th>Obligation state</th><th>Checkout</th><th>Latest provider event</th><th>Reference</th><th>Action</th></tr></thead><tbody>';
        if (!$intro['rows']) echo '<tr><td colspan="9">No paid introductory obligations match these filters.</td></tr>';
        foreach ($intro['rows'] as $row) {
            $eventLabel = $row->last_event_kind ? (string) $row->last_event_kind . ' · ' . (string) $row->last_event_result . ($row->last_event_reason ? ' · ' . (string) $row->last_event_reason : '') : 'No provider event yet';
            $amountCell = esc_html(PricingMoney::format((int) $row->amount_minor, (string) $row->currency));
            if ((int) ($row->refunded_amount_minor ?? 0) > 0) {
                $amountCell .= '<br><small>' . esc_html('Refunded ' . PricingMoney::format((int) $row->refunded_amount_minor, (string) $row->currency)) . '</small>';
            }
            $introPending = in_array((string) $row->state, array('pending', 'failed'), true);
            $introAction = '—';
            if ($introPending && ManualPaymentSettlementService::canSettleIntro()) {
                $introAction = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form">'
                    . '<input type="hidden" name="action" value="dzn_finance_manual_payment"><input type="hidden" name="payment_kind" value="intro">'
                    . '<input type="hidden" name="obligation_uid" value="' . esc_attr((string) $row->uid) . '">'
                    . '<input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">'
                    . wp_nonce_field('dzn_finance_manual_payment', '_wpnonce', true, false)
                    . '<label>Reference<input type="text" name="evidence_reference" maxlength="191" required placeholder="Bank / receipt reference"></label>'
                    . '<label>Received<input type="date" name="received_on" value="' . esc_attr(gmdate('Y-m-d')) . '" max="' . esc_attr(gmdate('Y-m-d')) . '" required></label>'
                    . '<button class="button button-small">Mark paid</button></form>';
            }
            echo '<tr><td>' . esc_html((string) $row->created_at) . '</td><td>' . esc_html((string) ($row->student_name ?: '—')) . '<br><small>' . esc_html((string) ($row->student_reference ?: '')) . '</small></td><td>' . esc_html((string) ($row->course_name ?: '—')) . '</td><td>' . $amountCell . '</td><td><span class="dzn-finance-pill">' . esc_html((string) $row->state) . '</span></td><td>' . esc_html((string) ($row->checkout_state ?: 'not started')) . '<br><small>' . esc_html((string) ($row->expires_at ?: '')) . '</small></td><td>' . esc_html($eventLabel) . '</td><td><code>' . esc_html((string) $row->reference_code) . '</code></td><td>' . $introAction . '</td></tr>';
        }
        echo '</tbody></table>';
        if ((int) $intro['pages'] > 1) {
            $introBase = array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS) + array_filter($filters, static fn($value) => $value !== '');
            echo '<p class="tablenav">Intro page ' . esc_html((string) $intro['page']) . ' of ' . esc_html((string) $intro['pages']);
            if ((int) $intro['page'] > 1) echo ' <a class="button" href="' . esc_url(add_query_arg($introBase + array('intro_paged' => (int) $intro['page'] - 1), admin_url('admin.php'))) . '">Previous</a>';
            if ((int) $intro['page'] < (int) $intro['pages']) echo ' <a class="button" href="' . esc_url(add_query_arg($introBase + array('intro_paged' => (int) $intro['page'] + 1), admin_url('admin.php'))) . '">Next</a>';
            echo '</p>';
        }
        echo '</details>';
    }

    /** Administrator-only manual refunds and their review lifecycle. */
    private static function renderRefundWorkspace(FinanceAdminReadService $read): void {
        // A refund is payment evidence. Its read view needs the canonical payment-execution view
        // authority as well as the refund/recurring view authority; the two are not interchangeable.
        if (!current_user_can('dzn_view_recurring_authority') || !current_user_can(ManualPaymentSettlementService::VIEW_CAPABILITY)) return;
        $canManage = current_user_can('dzn_manage_refund_reviews');
        $reservations = $read->manualRefundReservations(50);
        $reviews = $read->refundReviews(50);
        echo '<section class="dzn-finance-settings-section" id="refund-reviews"><h3>Manual refunds</h3>';
        echo '<p>Refunds are recorded and reviewed by an administrator only. Recording a refund creates accepted manual refund evidence and a review case. It does not move money, rewrite the settlement, reduce academic funding, cancel a Lesson or change a statement. Complete the actual bank/card refund outside this page, then route and resolve the case here.</p>';
        $stripeAssessment = array();
        try { $stripeAssessment = (new StripeRefundAssessmentService())->summary(); } catch (\Throwable) { $stripeAssessment = array(); }
        if ($stripeAssessment !== array()) {
            echo '<details class="dzn-finance-subsection" id="stripe-refund-assessment"><summary><strong>Integrated Stripe refund · implementation assessment</strong></summary>';
            echo '<p>' . esc_html((string)($stripeAssessment['summary'] ?? '')) . '</p>';
            echo '<p class="description">This is an assessment, not a refund action. No Stripe refund can be created from this page. The manual/offline path below is separate and does not write the Academy ledger.</p><ul>';
            foreach ((array)($stripeAssessment['reasons'] ?? array()) as $reason) echo '<li><code>' . esc_html((string)$reason) . '</code></li>';
            echo '</ul></details>';
        }
        echo '<h4>Refundable settlements</h4>';
        $refundFilters = array(
            'student' => self::query('refund_student'),
            'term' => self::query('refund_term'),
            'enrolment' => self::query('refund_enrolment'),
        );
        $hasRefundSearch = $refundFilters['student'] !== '' || $refundFilters['term'] !== '' || $refundFilters['enrolment'] !== '';
        echo '<p>Search for an already-settled obligation by student, term or enrolment. Only matching settlements are shown, with their refundable balance and the guarded manual-refund action.</p>';
        echo '<form method="get" class="dzn-finance-filter"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_PAYMENTS) . '">';
        echo '<label for="refund-student">Student</label><input id="refund-student" type="search" name="refund_student" value="' . esc_attr($refundFilters['student']) . '" placeholder="Name or DZN-STU reference">';
        echo '<label for="refund-term">Term</label><input id="refund-term" type="search" name="refund_term" value="' . esc_attr($refundFilters['term']) . '" placeholder="DZN-TRM reference">';
        echo '<label for="refund-enrolment">Enrolment</label><input id="refund-enrolment" type="search" name="refund_enrolment" value="' . esc_attr($refundFilters['enrolment']) . '" placeholder="ENR reference">';
        echo '<button class="button">Search refunds</button><a class="button-link" href="' . esc_url(self::tabUrl(self::TAB_PAYMENTS) . '#refund-reviews') . '">Reset</a></form>';
        if (!$hasRefundSearch) {
            echo '<p class="dzn-finance-muted">Enter a student, term or enrolment to find refundable settlements.</p>';
        } else {
            $settlements = $read->searchableSettlements($refundFilters, 50);
            echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Payment date</th><th>Student</th><th>Offer / instalment</th><th>Term</th><th>Enrolment</th><th>Settled amount</th><th>Refunded</th><th>Remaining</th><th>Action</th></tr></thead><tbody>';
            if (!$settlements) echo '<tr><td colspan="9">No settled obligation matches these search terms.</td></tr>';
            foreach ($settlements as $row) {
                $settledMinor = (int) $row->amount_minor;
                $refundedMinor = (int) ($row->refunded_minor ?? 0);
                $chargebackMinor = (int) ($row->chargeback_minor ?? 0);
                $unresolvedChargebackMinor = (int) ($row->unresolved_chargeback_minor ?? 0);
                $reservedMinor = (int) ($row->reserved_minor ?? 0);
                $remaining = (int) ($row->remaining_minor ?? max(0, $settledMinor - $refundedMinor - $chargebackMinor - $reservedMinor));
                $action = $unresolvedChargebackMinor > 0 ? 'Unresolved chargeback — review required' : ($remaining > 0 ? 'Available' : 'Fully refunded');
                if ($canManage && $remaining > 0 && $unresolvedChargebackMinor === 0) {
                    $action = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-manual-pay">'
                        . '<input type="hidden" name="action" value="dzn_finance_refund"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">'
                        . '<input type="hidden" name="offer_uid" value="' . esc_attr((string) $row->offer_uid) . '"><input type="hidden" name="obligation_sequence" value="' . esc_attr((string) (int) $row->obligation_sequence) . '">'
                        . wp_nonce_field('dzn_finance_refund', '_wpnonce', true, false)
                        . '<label>Amount (' . esc_html((string) $row->currency) . ', blank = full remaining)<input type="text" name="refund_amount" inputmode="decimal" placeholder="' . esc_attr(PricingMoney::fromMinor($remaining, (string) $row->currency)) . '"></label>'
                        . '<label>Refunded on<input type="date" name="refunded_on" value="' . esc_attr(gmdate('Y-m-d')) . '" max="' . esc_attr(gmdate('Y-m-d')) . '" required></label>'
                        . '<label>Evidence reference<input type="text" name="evidence_reference" maxlength="191" required placeholder="Bank / refund reference"></label>'
                        . '<label>Note<input type="text" name="refund_note" maxlength="500" placeholder="Optional decision note"></label>'
                        . '<button class="button button-small" onclick="return confirm(\'Record this manual refund? It creates evidence and a review case but does not move money.\')">Record refund</button></form>';
                }
                echo '<tr><td>' . esc_html((string) $row->settled_at) . '</td>'
                    . '<td>' . esc_html((string) ($row->student_name ?: '—')) . '<br><small>' . esc_html((string) ($row->student_reference ?: '')) . '</small></td>'
                    . '<td>' . esc_html((string) $row->offer_reference ?: (string) $row->offer_uid) . '<br><small>#' . esc_html((string) (int) $row->obligation_sequence) . ' · Lessons ' . esc_html((string) $row->sessions_from . '–' . (string) $row->sessions_to) . '</small></td>'
                    . '<td>' . esc_html((string) ($row->term_reference ?: '—')) . '</td>'
                    . '<td>' . esc_html((string) ($row->enrolment_reference ?: '—')) . '</td>'
                    . '<td>' . esc_html(PricingMoney::format($settledMinor, (string) $row->currency)) . '</td>'
                    . '<td>' . esc_html(PricingMoney::format($refundedMinor, (string) $row->currency)) . ($chargebackMinor > 0 ? '<br><small>Chargeback ' . esc_html(PricingMoney::format($chargebackMinor, (string) $row->currency)) . ($unresolvedChargebackMinor > 0 ? ' (legacy unresolved)' : '') . '</small>' : '') . '</td>'
                    . '<td><strong>' . esc_html(PricingMoney::format($remaining, (string) $row->currency)) . '</strong></td>'
                    . '<td>' . $action . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<h4>Refund reservations</h4>';
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Reservation</th><th>Student</th><th>Offer / instalment</th><th>Amount</th><th>State</th><th>Evidence / review</th><th>Action</th></tr></thead><tbody>';
        if (!$reservations) echo '<tr><td colspan="7">No manual refund reservation has been recorded.</td></tr>';
        foreach ($reservations as $reservation) {
            $reservationId = (int) $reservation->id;
            $reservationState = (string) $reservation->state;
            $action = '—';
            if ($canManage && $reservationState === 'reserved' && $reservation->evidence_id === null) {
                $reasons = '';
                foreach (self::releaseReasonChoices() as $code => $label) {
                    $reasons .= '<option value="' . esc_attr($code) . '">' . esc_html($label) . '</option>';
                }
                $action = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline" onsubmit="return confirm(\'Release this reservation? Only do this when no refund evidence exists.\')">'
                    . '<input type="hidden" name="action" value="dzn_finance_refund_release"><input type="hidden" name="reservation_id" value="' . $reservationId . '"><select name="reason_code" aria-label="Release reason">' . $reasons . '</select> <input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">'
                    . wp_nonce_field('dzn_finance_refund_release', '_wpnonce', true, false)
                    . '<button class="button button-small">Release reservation</button></form>';
            }
            $evidence = $reservation->evidence_id === null ? '—' : 'Evidence #' . (int) $reservation->evidence_id;
            if ($reservation->refund_review_id !== null) $evidence .= ' · Review #' . (int) $reservation->refund_review_id;
            echo '<tr><td>#' . $reservationId . '<br><small>' . esc_html((string) $reservation->uid) . '</small></td>'
                . '<td>' . esc_html((string) ($reservation->student_name ?: '—')) . '<br><small>' . esc_html((string) ($reservation->student_reference ?: '')) . '</small></td>'
                . '<td>' . esc_html((string) ($reservation->offer_reference ?: $reservation->offer_uid)) . '<br><small>#' . esc_html((string) (int) $reservation->obligation_sequence) . '</small></td>'
                . '<td>' . esc_html(PricingMoney::format((int) $reservation->amount_minor, (string) $reservation->currency)) . '</td>'
                . '<td><span class="dzn-finance-pill">' . esc_html($reservationState) . '</span>' . ($reservation->failure_reason_code ? '<br><small>' . esc_html((string) $reservation->failure_reason_code) . '</small>' : '') . '</td>'
                . '<td>' . esc_html($evidence) . '</td>'
                . '<td>' . $action . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<h4>Refund review cases</h4>';
        // A case is recorded for review, so an unresolved case that owns no review-required
        // notification intent is a refund that was recorded without its alert reaching the outbox.
        // The count is bounded: it never claims to be a total and never scans the whole table.
        $notificationGaps = array('count' => 0, 'bounded' => false, 'limit' => 0);
        try { $notificationGaps = (new RefundReviewReadService())->notificationGaps(100); } catch (\Throwable) { $notificationGaps = array('count' => 0, 'bounded' => false, 'limit' => 0); }
        if ((int) ($notificationGaps['count'] ?? 0) > 0) {
            $gapCount = (int) $notificationGaps['count'] . (!empty($notificationGaps['bounded']) ? ' or more' : '');
            echo '<div class="notice notice-warning inline"><p><strong>Review alerts missing:</strong> ' . esc_html($gapCount) . ' unresolved refund review case(s) have no review-required notification intent recorded. Each case below is still authoritative; decide it here, and report the missing alert rather than assuming one was sent.</p></div>';
        }
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Case</th><th>Student</th><th>Offer / instalment</th><th>Amount</th><th>State</th><th>Note</th><th>Action</th></tr></thead><tbody>';
        if (!$reviews) echo '<tr><td colspan="7">No refund review case has been recorded.</td></tr>';
        foreach ($reviews as $review) {
            $caseId = (int) $review->id;
            $state = (string) $review->state;
            $action = '—';
            if ($canManage && in_array($state, array('open', 'review_required'), true)) {
                $action = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">'
                    . '<input type="hidden" name="action" value="dzn_finance_refund_review"><input type="hidden" name="refund_review_id" value="' . $caseId . '"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '"><input type="hidden" name="command_at" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '">'
                    . wp_nonce_field('dzn_finance_refund_review', '_wpnonce', true, false);
                if ($state === 'open') {
                    $action .= '<input type="hidden" name="refund_operation" value="route"><button class="button button-small">Route for review</button></form>';
                }
                if ($state === 'review_required') {
                    $action .= '<input type="hidden" name="refund_operation" value="resolve"><input type="text" name="resolution_note" maxlength="500" placeholder="Decision note" required><button class="button button-small button-primary">Resolve</button></form>';
                }
                $action .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">'
                    . '<input type="hidden" name="action" value="dzn_finance_refund_review"><input type="hidden" name="refund_review_id" value="' . $caseId . '"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '"><input type="hidden" name="command_at" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '">'
                    . wp_nonce_field('dzn_finance_refund_review', '_wpnonce', true, false)
                    . '<input type="hidden" name="refund_operation" value="dismiss"><button class="button button-small" onclick="return confirm(\'Dismiss this refund review? This decision is recorded and terminal.\')">Dismiss</button></form>';
            }
            echo '<tr><td>#' . $caseId . '<br><small>' . esc_html((string) ($review->refunded_at ?: '')) . '</small></td>'
                . '<td>' . esc_html((string) ($review->student_name ?: '—')) . '<br><small>' . esc_html((string) ($review->student_reference ?: '')) . '</small></td>'
                . '<td>' . esc_html((string) ($review->offer_reference ?: $review->offer_uid)) . '<br><small>#' . esc_html((string) (int) $review->obligation_sequence) . '</small></td>'
                . '<td>' . esc_html(PricingMoney::format((int) $review->amount_minor, (string) $review->currency)) . '</td>'
                . '<td><span class="dzn-finance-pill">' . esc_html($state) . '</span></td>'
                . '<td>' . esc_html((string) ($review->resolution_note ?: '—')) . '</td>'
                . '<td>' . $action . '</td></tr>';
        }
        echo '</tbody></table>';
        if (!$canManage) echo '<p class="description">Recording, routing, resolving and dismissing a refund require administrator refund-review authority.</p>';
        echo '</section>';
    }

    /** Create, list and deactivate Student percentage discount codes. */
    private static function renderPromotionCodes(): void {
        $canView = current_user_can('dzn_view_commercial_authority');
        $canManage = current_user_can('dzn_manage_commercial_promotions');
        if (!$canView && !$canManage) return;
        echo '<section class="dzn-finance-panel" id="discount-codes"><h2>Discount codes</h2>';
        echo '<p>Create a percentage code that Students can apply themselves on the payment page. The backend re-reads the offer, recalculates the discount and controls Checkout; the browser never supplies an amount. A 100% code settles the offer at zero value and completes the enrolment without a Stripe charge.</p>';
        if ($canManage) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-promotion-form">';
            echo '<input type="hidden" name="action" value="dzn_finance_promotion"><input type="hidden" name="promotion_operation" value="create">';
            wp_nonce_field('dzn_finance_promotion');
            echo '<label for="dzn-promotion-code">Code <span class="dzn-finance-muted">(3–32 letters, numbers, . _ -)</span><input id="dzn-promotion-code" type="text" name="promotion_code" maxlength="32" pattern="[A-Za-z0-9._-]{3,32}" autocomplete="off" spellcheck="false" required></label>';
            echo '<label for="dzn-promotion-percentage">Discount %<input id="dzn-promotion-percentage" type="number" name="promotion_percentage" min="0.01" max="100" step="0.01" required></label>';
            echo '<label for="dzn-promotion-from">Valid from <span class="dzn-finance-muted">(UTC date, optional)</span><input id="dzn-promotion-from" type="date" name="valid_from"></label>';
            echo '<label for="dzn-promotion-until">Valid until <span class="dzn-finance-muted">(UTC date, optional)</span><input id="dzn-promotion-until" type="date" name="valid_until"></label>';
            echo '<label for="dzn-promotion-max">Total use limit <span class="dzn-finance-muted">(blank = unlimited)</span><input id="dzn-promotion-max" type="number" name="max_redemptions" min="1" max="1000000" step="1"></label>';
            echo '<label for="dzn-promotion-per">Uses per Student<input id="dzn-promotion-per" type="number" name="per_beneficiary_limit" min="1" max="100" step="1" value="1" required></label>';
            echo '<label class="dzn-finance-checkbox" for="dzn-promotion-stackable"><input id="dzn-promotion-stackable" type="checkbox" name="stackable" value="1"> Can combine with another code</label>';
            echo '<button class="button button-primary">Create discount code</button></form>';
            echo '<p class="description">Validity dates are stored in UTC; a start date begins at 00:00 and an end date covers the whole day. Leave either field blank for no bound. The stackable flag is saved on the code, but the current payment authority applies one promotion per offer, so a second code is rejected as already applied; true multi-code stacking requires a later schema change.</p>';
        }
        try {
            $promotions = (new CommercialPromotionService())->promotions();
        } catch (\Throwable) {
            $promotions = array();
        }
        $nowUtc = gmdate('Y-m-d H:i:s');
        $activePromotions = array();
        $historicalPromotions = array();
        foreach ($promotions as $promotion) {
            $rawStatus = (string) ($promotion['status'] ?? '');
            $isCurrentlyActive = $rawStatus === 'active'
                && $promotion['archived_at'] === null
                && ($promotion['valid_from'] === null || (string) $promotion['valid_from'] <= $nowUtc)
                && ($promotion['valid_until'] === null || (string) $promotion['valid_until'] >= $nowUtc);
            if ($isCurrentlyActive) $activePromotions[] = $promotion;
            else $historicalPromotions[] = $promotion;
        }
        $renderPromotionRows = static function (array $rows, string $emptyMessage) use ($canManage, $nowUtc): void {
            echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>ID</th><th>Code</th><th>Discount</th><th>Status</th><th>Use limit</th><th>Per Student</th><th>Stackable</th><th>Valid from</th><th>Valid until</th><th>Action</th></tr></thead><tbody>';
            if (!$rows) echo '<tr><td colspan="10">' . esc_html($emptyMessage) . '</td></tr>';
            foreach ($rows as $promotion) {
                $id = (int) $promotion['promotion_id'];
                $code = $promotion['code'] ?? null;
                $discount = $promotion['kind'] === 'percentage' && $promotion['percentage_bp'] !== null
                    ? number_format(((int) $promotion['percentage_bp']) / 100, 2) . '%'
                    : ($promotion['fixed_amount_minor'] !== null ? PricingMoney::format((int) $promotion['fixed_amount_minor'], (string) $promotion['currency']) : '—');
                $rawStatus = (string) $promotion['status'];
                $statusLabel = $rawStatus;
                if ($promotion['archived_at'] !== null) $statusLabel .= ' · archived';
                if ($rawStatus === 'active' && $promotion['valid_from'] !== null && (string) $promotion['valid_from'] > $nowUtc) {
                    $statusLabel .= ' · scheduled';
                } elseif ($rawStatus === 'active' && $promotion['valid_until'] !== null && (string) $promotion['valid_until'] < $nowUtc) {
                    $statusLabel .= ' · expired';
                }
                $max = $promotion['max_redemptions'] === null ? 'Unlimited' : (string) $promotion['max_redemptions'];
                $from = $promotion['valid_from'] !== null ? substr((string) $promotion['valid_from'], 0, 10) : '—';
                $until = $promotion['valid_until'] !== null ? substr((string) $promotion['valid_until'], 0, 10) : '—';
                echo '<tr><td>#' . $id . '</td><td>' . ($code !== null && $code !== '' ? '<code>' . esc_html((string) $code) . '</code>' : '<span class="dzn-finance-muted">Not stored (legacy)</span>') . '</td><td>' . esc_html($discount) . '</td><td><span class="dzn-finance-pill">' . esc_html($statusLabel) . '</span></td><td>' . esc_html($max) . '</td><td>' . esc_html((string) (int) $promotion['per_beneficiary_limit']) . '</td><td>' . (!empty($promotion['stackable']) ? 'Yes' : 'No') . '</td><td>' . esc_html($from) . '</td><td>' . esc_html($until) . '</td><td>';
                if ($canManage && $rawStatus === 'active' && $promotion['archived_at'] === null) {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
                    echo '<input type="hidden" name="action" value="dzn_finance_promotion"><input type="hidden" name="promotion_operation" value="deactivate"><input type="hidden" name="promotion_id" value="' . $id . '">';
                    wp_nonce_field('dzn_finance_promotion');
                    echo '<button class="button button-small">Deactivate</button></form>';
                } else {
                    echo '—';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        };
        echo '<h4>Active discount codes</h4>';
        $renderPromotionRows($activePromotions, 'No active discount codes.');
        echo '<details class="dzn-finance-subsection"><summary><strong>Historical discount codes · ' . esc_html((string) count($historicalPromotions)) . '</strong></summary>';
        $renderPromotionRows($historicalPromotions, 'No historical discount codes.');
        echo '</details>';
        echo '<p class="description">Codes are case-insensitive and are stored in uppercase for display; the lookup itself uses a salted digest. A code that has reached its total-use limit, its per-Student limit, or its validity window is rejected by the backend. The stackable flag is recorded but is not yet enforced for multi-code offers. Codes created before this change have no stored display value and appear as “Not stored (legacy)”.</p></section>';
    }

    private static function renderInstalmentSchedules(FinanceAdminReadService $read): void {
        $filters = array(
            'q' => self::query('inst_q'),
            'state' => self::query('inst_state'),
            'from' => self::query('inst_from'),
            'through' => self::query('inst_through'),
        );
        $page = max(1, absint($_GET['inst_paged'] ?? 1));
        $data = $read->instalmentScheduleGroups($filters, $page);
        $nowUtc = gmdate('Y-m-d H:i:s');
        $nowTs = strtotime($nowUtc . ' UTC');
        echo '<h3 id="instalment-schedules">Instalment schedules</h3><p>Only actual two-instalment arrangements are shown: accepted offers and unexpired issued offers with stored obligations. Each student has one row with their individual enrolments and instalments inside it. This view is read-only and never re-prices, settles or rewrites an offer.</p>';
        echo '<form method="get" class="dzn-finance-filter"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_PAYMENTS) . '">';
        echo '<label for="inst-q">Search student or offer</label><input id="inst-q" type="search" name="inst_q" value="' . esc_attr($filters['q']) . '">';
        echo '<label for="inst-state">Status</label><select id="inst-state" name="inst_state"><option value="">All schedules</option><option value="outstanding"' . selected($filters['state'], 'outstanding', false) . '>Outstanding</option><option value="overdue"' . selected($filters['state'], 'overdue', false) . '>Overdue</option><option value="paid"' . selected($filters['state'], 'paid', false) . '>Fully settled</option></select>';
        echo '<label for="inst-from">From</label><input id="inst-from" type="date" name="inst_from" value="' . esc_attr($filters['from']) . '">';
        echo '<label for="inst-through">Through</label><input id="inst-through" type="date" name="inst_through" value="' . esc_attr($filters['through']) . '">';
        echo '<button class="button">Filter instalments</button></form>';
        echo '<table class="widefat striped dzn-finance-table dzn-finance-table--instalments"><thead><tr><th>Student</th><th>Enrolments and instalments</th></tr></thead><tbody>';
        if (!$data['groups']) echo '<tr><td colspan="2">No actual two-instalment arrangement matches these filters.</td></tr>';
        foreach ($data['groups'] as $group) {
            echo '<tr><td><strong>' . esc_html((string) ($group['student_name'] ?: 'Student #' . (int) $group['student_id'])) . '</strong><br><small>' . esc_html((string) $group['student_reference']) . '</small></td><td>';
            $offers = array();
            foreach ((array) $group['rows'] as $row) {
                $uid = (string) $row->offer_uid;
                if (!isset($offers[$uid])) $offers[$uid] = array('first' => $row, 'rows' => array());
                $offers[$uid]['rows'][] = $row;
            }
            foreach ($offers as $offer) {
                $first = $offer['first'];
                $currency = (string) $first->currency;
                echo '<div class="dzn-finance-enrolment-block"><div class="dzn-finance-enrolment-head"><strong>' . esc_html((string) ($first->course_name ?: '—')) . '</strong> · Offer ' . esc_html((string) ($first->offer_reference ?: $first->offer_uid));
                if (!empty($first->term_reference)) echo ' · Term ' . esc_html((string) $first->term_reference);
                if (!empty($first->enrolment_reference)) echo ' · Enrolment ' . esc_html((string) $first->enrolment_reference);
                echo '<br><small>Issued ' . esc_html((string) $first->issued_at) . ' · ' . esc_html((string) $first->committed_sessions) . ' lessons · ' . esc_html(PricingMoney::format((int) $first->amount_due_minor, $currency)) . ' · Outstanding ' . esc_html(PricingMoney::format((int) $first->outstanding_minor, $currency)) . '</small></div>';
                echo '<table class="widefat striped dzn-finance-table dzn-finance-instalment-lines"><thead><tr><th>Instalment</th><th>Lessons</th><th>Amount</th><th>Outstanding</th><th>Status</th></tr></thead><tbody>';
                $firstLine = true;
                foreach ($offer['rows'] as $row) {
                    $settled = $row->settled_at !== null;
                    $outstandingCell = $firstLine ? esc_html(PricingMoney::format((int) $row->outstanding_minor, $currency)) : '—';
                    if ($firstLine && (int) $row->discount_total_minor > 0) {
                        $outstandingCell .= '<br><small>Applied discount: ' . esc_html(PricingMoney::format((int) $row->discount_total_minor, $currency)) . '</small>';
                    }
                    $firstLine = false;
                    $urgency = '';
                    if ($settled) {
                        $pillClass = 'dzn-finance-pill';
                        $statusLabel = 'Paid';
                        $statusDetail = (string) $row->settled_at;
                    } else {
                        $pillClass = 'dzn-finance-pill';
                        $statusLabel = 'Scheduled';
                        if ($row->due_at !== null && $row->due_at !== '') {
                            $statusDetail = (string) $row->due_at;
                            $dueTs = strtotime((string) $row->due_at . ' UTC');
                            if ($dueTs !== false) {
                                if ($dueTs <= $nowTs + 7 * 86400) $urgency = 'urgent';
                                elseif ($dueTs <= $nowTs + 14 * 86400) $urgency = 'soon';
                            }
                        } else {
                            $statusDetail = (int) $row->obligation_sequence === 2 ? 'Before Lesson 7' : 'Not scheduled';
                        }
                        if ($urgency === 'urgent') { $pillClass .= ' dzn-finance-pill--urgent'; }
                        elseif ($urgency === 'soon') { $pillClass .= ' dzn-finance-pill--soon'; }
                    }
                    $dueCellClass = $urgency === 'urgent' ? ' class="dzn-finance-due-cell--urgent"' : ($urgency === 'soon' ? ' class="dzn-finance-due-cell--soon"' : '');
                    echo '<tr><td>#' . esc_html((string) (int) $row->obligation_sequence) . '</td><td>Lessons ' . esc_html((string) $row->sessions_from . '–' . (string) $row->sessions_to) . '</td><td>' . esc_html(PricingMoney::format((int) $row->obligation_amount_minor, $currency)) . '</td><td>' . $outstandingCell . '</td><td' . $dueCellClass . '><span class="' . esc_attr($pillClass) . '">' . esc_html($statusLabel) . '</span><br><small>' . esc_html($statusDetail) . '</small></td></tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        if ((int) $data['pages'] > 1) {
            $base = array('page' => self::MENU_SLUG, 'tab' => self::TAB_PAYMENTS) + array_filter(array('inst_q' => $filters['q'], 'inst_state' => $filters['state'], 'inst_from' => $filters['from'], 'inst_through' => $filters['through']), static fn($value) => $value !== '');
            echo '<p class="tablenav">Instalment page ' . esc_html((string) $data['page']) . ' of ' . esc_html((string) $data['pages']);
            if ((int) $data['page'] > 1) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('inst_paged' => (int) $data['page'] - 1), admin_url('admin.php'))) . '">Previous</a>';
            if ((int) $data['page'] < (int) $data['pages']) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('inst_paged' => (int) $data['page'] + 1), admin_url('admin.php'))) . '">Next</a>';
            echo '</p>';
        }
        echo '<p class="description">Settled instalments show Paid with the payment date underneath; scheduled instalments show Scheduled with the due date underneath. A second instalment with no recorded date shows Before Lesson 7 (otherwise Not scheduled) and is blocked structurally before Lesson 7; this page does not invent a deadline. Instalments due within 14 days are highlighted yellow and within 7 days red, including overdue instalments. Applied discounts appear under Outstanding only when a discount exists. Historical withdrawn, expired and lapsed offers are not shown.</p>';
    }

    private static function renderLedger(FinanceAdminReadService $read): void {
        if (!current_user_can('dzn_view_cash_ledger')) { self::denied('Academy ledger view authority is required.'); return; }
        $filters = array(
            'q' => self::query('q'), 'account' => self::query('account'), 'kind' => self::query('kind'),
            'source' => self::query('source'), 'from' => self::query('from'), 'through' => self::query('through'),
        );
        $page = max(1, absint($_GET['paged'] ?? 1));
        $data = $read->ledger($filters, $page);
        echo '<section class="dzn-finance-panel"><h2>Academy ledger</h2><p>One append-only book for money held in Australia (AUD) and Iran (TOM). Stripe and introductory payments post automatically after the fee is known, and a paid Teacher statement posts automatically as an Iran expense. Manual invoice and cash entries sit beside them. Every automated row keeps its source and a gross / fee / net breakdown; nothing silently rewrites an earlier entry.</p>';
        echo '<div class="dzn-finance-cards">';
        foreach (OperationalCashRule::ACCOUNTS as $key => $meta) {
            $amount = (int) ($data['balances'][$key] ?? 0);
            $period = $data['summary'][$key] ?? array('income' => 0, 'expense' => 0);
            $periodNet = (int) $period['income'] - (int) $period['expense'];
            echo '<div class="dzn-finance-card"><span>' . esc_html((string) $meta['label']) . '</span><strong>' . esc_html(OperationalCashRule::format($amount, (string) $meta['currency'])) . '</strong><small>In this view: +' . esc_html(OperationalCashRule::format((int) $period['income'], (string) $meta['currency'])) . ' · −' . esc_html(OperationalCashRule::format((int) $period['expense'], (string) $meta['currency'])) . ' · net ' . esc_html(OperationalCashRule::format($periodNet, (string) $meta['currency'])) . '</small></div>';
        }
        echo '</div>';
        self::filterForm(self::TAB_LEDGER, array(
            'q' => array('label' => 'Search description, invoice, vendor or reference', 'type' => 'search'),
            'account' => array('label' => 'Account', 'type' => 'select', 'options' => array('' => 'All accounts', 'australia' => 'Australia account (AUD)', 'iran' => 'Iran account (TOM)')),
            'source' => array('label' => 'Source', 'type' => 'select', 'options' => array('' => 'All sources', 'commercial' => 'Stripe student payment', 'intro_payment' => 'Introductory payment', 'teacher_statement' => 'Teacher statement', 'manual' => 'Manual entry')),
            'kind' => array('label' => 'Entry type', 'type' => 'select', 'options' => array('' => 'All entry types', 'income' => 'Money in', 'expense' => 'Money out', 'opening_balance' => 'Opening balance', 'balance_adjustment' => 'Balance adjustment', 'transfer_out' => 'Transfer out', 'transfer_in' => 'Transfer in', 'reversal' => 'Reversal')),
            'from' => array('label' => 'From', 'type' => 'date'), 'through' => array('label' => 'Through', 'type' => 'date'),
        ), $filters);
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Date</th><th>Source</th><th>Details</th><th>Invoice / vendor</th><th>Amount</th><th>Balance after</th><th>Status</th></tr></thead><tbody>';
        if (!$data['rows']) echo '<tr><td colspan="7">No ledger entries match these filters. Adjust the filters, or record a manual entry below.</td></tr>';
        $labels = array('income' => 'Money in', 'expense' => 'Money out', 'opening_balance' => 'Opening balance', 'balance_adjustment' => 'Balance adjustment', 'transfer_out' => 'Transfer out', 'transfer_in' => 'Transfer in', 'reversal' => 'Reversal', 'conversion' => 'Conversion');
        $sourceLabels = array('commercial' => 'Stripe payment', 'intro_payment' => 'Intro payment', 'teacher_statement' => 'Teacher statement', 'manual' => 'Manual');
        foreach ($data['rows'] as $row) {
            $gross = (int) $row->amount_minor;
            $net = $gross * (int) $row->direction;
            $covered = $row->latest_reconciliation !== null && (string) $row->latest_reconciliation >= (string) $row->transaction_date;
            $difference = $row->latest_reconciliation_difference === null ? null : (int) $row->latest_reconciliation_difference;
            $reference = $row->evidence_reference ?: ('CASH-' . (int) $row->id);
            $reconciliation = !$covered
                ? 'Not reconciled'
                : ($difference === null ? 'Reconciled to statement' : ($difference === 0 ? 'Reconciled · no difference' : 'Statement difference ' . ($difference > 0 ? '+' : '−') . PricingMoney::format(abs($difference), (string) $row->currency)));
            $source = (string) ($row->source_domain ?? '');
            $sourceLabel = $source !== '' ? ($sourceLabels[$source] ?? ucfirst(str_replace('_', ' ', $source))) : 'Cashbook';
            if ((string) ($row->source_leg ?? '') === 'fee') $sourceLabel .= ' fee';
            $details = trim((string) ($row->category ?: '') . ((string) ($row->category ?: '') !== '' && (string) ($row->description ?: '') !== '' ? ' · ' : '') . (string) ($row->description ?: '—'));
            $breakdown = '';
            if ($row->source_gross_minor !== null && (string) ($row->source_leg ?? '') === 'payment') {
                $breakdown = 'Gross ' . OperationalCashRule::format((int) $row->source_gross_minor, (string) $row->currency);
                if ($row->source_fee_minor !== null) $breakdown .= ' · Fee ' . OperationalCashRule::format((int) $row->source_fee_minor, (string) $row->currency) . ' · Net ' . OperationalCashRule::format((int) $row->source_net_minor, (string) $row->currency);
                elseif ((string) ($row->fee_state ?? '') === 'pending') $breakdown .= ' · Fee pending';
            }
            $invoice = [];
            if ((string) ($row->invoice_reference ?? '') !== '') $invoice[] = '<code>' . esc_html((string) $row->invoice_reference) . '</code>';
            if ((string) ($row->counterparty ?? '') !== '') $invoice[] = esc_html((string) $row->counterparty);
            if ((string) ($row->due_date ?? '') !== '') $invoice[] = '<small>Due ' . esc_html((string) $row->due_date) . '</small>';
            $status = '<span class="dzn-finance-pill">' . esc_html($labels[(string) $row->transaction_kind] ?? (string) $row->transaction_kind) . '</span><br><small>' . esc_html($reconciliation) . '</small>';
            if ((string) ($row->fee_state ?? '') === 'pending' && (string) ($row->source_leg ?? '') === 'payment') $status .= '<br><small>Stripe fee pending</small>';
            echo '<tr><td>' . esc_html((string) $row->transaction_date) . '<br><small><code>' . esc_html((string) $reference) . '</code></small></td><td><span class="dzn-finance-pill">' . esc_html($sourceLabel) . '</span></td><td>' . esc_html($details) . ($breakdown !== '' ? '<br><small>' . esc_html($breakdown) . '</small>' : '') . '</td><td>' . ($invoice ? implode('<br>', $invoice) : '—') . '</td><td>' . esc_html(OperationalCashRule::format($net, (string) $row->currency)) . '</td><td>' . esc_html(OperationalCashRule::format((int) $row->running_balance_minor, (string) $row->currency)) . '</td><td>' . $status . '</td></tr>';
        }
        echo '</tbody></table>';
        self::pagination($data, self::TAB_LEDGER, $filters);
        if (current_user_can('dzn_manage_cash_ledger')) {
            self::manualEntryForm();
            self::ledgerImportForm();
            self::ledgerImportPreview(self::query('ledger_import'));
            echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=dzn-finance-cashbook')) . '">Open the full cashbook for transfers, statement comparisons and reversals</a></p>';
        }
        if (current_user_can('dzn_view_cash_ledger')) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline;margin-inline-start:8px">'
                . '<input type="hidden" name="action" value="dzn_finance_export"><input type="hidden" name="export_type" value="ledger">'
                . wp_nonce_field('dzn_finance_export', '_wpnonce', true, false)
                . '<button class="button">Export ledger CSV</button></form>';
        }
        echo '<p class="description">Entries are append-only. Correct a mistake with a reversal and a corrected entry; the original fact stays visible. A Stripe fee that is not available yet leaves the gross receipt posted and marks the fee pending, so a delayed provider response never hides money received. A ledger entry never marks a Student obligation paid, and a Teacher statement remains compensation rather than a tax invoice.</p></section>';
    }

    private static function renderStatements(FinanceAdminReadService $read): void {
        if (!current_user_can('dzn_view_finance_authority')) { self::denied('Finance authority view capability is required.'); return; }
        $redesign = new FinanceAdminRedesignReadService();
        $workflow = new TeacherStatementBatchWorkflowService();
        echo '<section class="dzn-finance-panel" id="teacher-statements"><h2>Teacher payments</h2><p>Completed teaching, recorded compensation and effective-dated statements. A statement records lesson compensation only; it is not a payout, invoice or bank instruction. Generated drafts are reviewed, then issued, then sent. Generating a draft never sends email.</p>';
        self::renderTeacherSummary($redesign);
        self::renderStatementWorkflow($workflow);
        self::renderStatementHistory($workflow);
        self::renderIndividualStatements($read);
        self::renderStatementSchedule();
        self::exportButton('statements', 'Export statements CSV');
        $template = (new FinanceSettingsService())->template();
        self::statementTemplateSettings($template, new StatementTemplateService());
        echo '</section>';
    }

    /** Searchable teacher compensation summary for the current and previous Persian month. */
    private static function renderTeacherSummary(FinanceAdminRedesignReadService $service): void {
        $filters = array('q' => self::query('teacher_q'), 'sort' => self::query('teacher_sort'));
        $page = max(1, absint($_GET['teacher_paged'] ?? 1));
        $data = $service->teacherSummaries($filters, $page, 25);
        $current = $data['current_period'] ?? array('label_fa' => '', 'label' => '');
        $previous = $data['previous_period'] ?? array('label_fa' => '', 'label' => '');
        echo '<section class="dzn-finance-settings-section" id="teacher-payment-summary"><h3>Teacher payment summary</h3>';
        echo '<p>Completed classes and teaching hours for this and the previous Persian month. <strong>Earned</strong> is the recorded payable snapshot plus its committed golden-hour bonus, on the <strong>Lesson occurrence date</strong>. <strong>Paid</strong> is a recorded statement settlement, on the <strong>payment date</strong>. The two bases answer different questions, so they are shown separately and never subtracted from each other. Every amount is read with the currency it recorded; two currencies are shown separately and never added together.</p>';
        echo '<p class="description">Current period: ' . esc_html((string)($current['label_fa'] ?? '')) . ' (' . esc_html((string)($current['start_utc'] ?? '')) . ' → ' . esc_html((string)($current['end_utc'] ?? '')) . ' UTC). Previous: ' . esc_html((string)($previous['label_fa'] ?? '')) . '.</p>';
        echo '<form method="get" class="dzn-finance-filter"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_STATEMENTS) . '">';
        echo '<label for="teacher-q">Search teacher</label><input id="teacher-q" type="search" name="teacher_q" value="' . esc_attr($filters['q']) . '">';
        echo '<label for="teacher-sort">Sort</label><select id="teacher-sort" name="teacher_sort"><option value="teacher"' . selected($filters['sort'], 'teacher', false) . '>Teacher</option><option value="hours"' . selected($filters['sort'], 'hours', false) . '>Teaching hours</option><option value="earned"' . selected($filters['sort'], 'earned', false) . '>Earned (occurrence date)</option><option value="paid"' . selected($filters['sort'], 'paid', false) . '>Paid (payment date)</option><option value="statement"' . selected($filters['sort'], 'statement', false) . '>Latest statement amount</option><option value="status"' . selected($filters['sort'], 'status', false) . '>Statement status</option></select>';
        echo '<button class="button">Apply</button></form>';
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Teacher</th><th>Completed classes<br><small>current / previous</small></th><th>Teaching hours<br><small>current / previous</small></th><th>Base rate</th><th>Golden-hour bonus<br><small>current month · occurrence date</small></th><th>Earned<br><small>current month · occurrence date</small></th><th>Paid<br><small>current month · payment date</small></th><th>Latest payment<br><small>payment date</small></th><th>Latest statement<br><small>statement period</small></th></tr></thead><tbody>';
        if (!$data['rows']) echo '<tr><td colspan="9">No active teacher matches these filters.</td></tr>';
        // One money string per recorded currency; a figure never crosses currencies.
        $moneyLines = static function (array $rows, string $amountKey): string {
            $parts = array();
            foreach ($rows as $entry) {
                $currency = (string)($entry['currency'] ?? '');
                if ($currency === '') { continue; }
                $parts[] = PricingMoney::format((int)($entry[$amountKey] ?? 0), $currency);
            }
            return $parts === array() ? '—' : implode(' + ', $parts);
        };
        $currencyNote = static fn (array $row, string $stateKey): string => (string)($row[$stateKey] ?? '') === 'mixed'
            ? '<br><small>Per currency · never summed</small>' : '';
        foreach ($data['rows'] as $row) {
            $url = add_query_arg(array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS, 'teacher_id' => (int)$row['teacher_id']), admin_url('admin.php')) . '#individual-statement-review';
            $currency = (string)$row['rate_currency'];
            $fmt = static fn(int $minor, string $currency): string => $currency === '' ? '—' : PricingMoney::format($minor, $currency);
            echo '<tr><td><a href="' . esc_url($url) . '"><strong>' . esc_html($row['teacher_name']) . '</strong></a><br><small>' . esc_html($row['teacher_reference']) . '</small></td>';
            echo '<td>' . (int)$row['current_lessons'] . ' / ' . (int)$row['previous_lessons'] . '</td>';
            echo '<td>' . esc_html(number_format((int)$row['current_minutes'] / 60, 1)) . ' / ' . esc_html(number_format((int)$row['previous_minutes'] / 60, 1)) . '</td>';
            echo '<td>' . esc_html($row['rate_minor'] === null ? 'Not configured' : $fmt((int)$row['rate_minor'], $currency)) . '<br><small>' . esc_html($row['rate_source']) . '</small></td>';
            echo '<td>' . esc_html($moneyLines((array)$row['earned_by_currency'], 'bonus_minor')) . $currencyNote($row, 'earned_currency_state') . '</td>';
            echo '<td><strong>' . esc_html($moneyLines((array)$row['earned_by_currency'], 'earned_minor')) . '</strong>' . $currencyNote($row, 'earned_currency_state') . '</td>';
            echo '<td>' . esc_html($moneyLines((array)$row['paid_by_currency'], 'paid_minor')) . $currencyNote($row, 'paid_currency_state') . '</td>';
            echo '<td>' . esc_html($row['latest_paid_at'] !== '' ? $row['latest_paid_at'] : '—') . '</td>';
            $statementCurrency = (string)($row['latest_statement_currency'] ?? '');
            echo '<td><span class="dzn-finance-pill">' . esc_html($row['status_label']) . '</span>' . ($row['latest_statement_id'] > 0 ? '<br><small>#' . (int)$row['latest_statement_id'] . ' · ' . esc_html($row['latest_statement_period']) . ('' !== $statementCurrency ? ' · ' . esc_html($statementCurrency) : '') . '</small>' : '') . '</td></tr>';
        }
        echo '</tbody></table>';
        if ((int)$data['pages'] > 1) {
            $base = array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS) + array_filter($filters, static fn($value) => $value !== '');
            echo '<p class="tablenav">Teacher page ' . esc_html((string)$data['page']) . ' of ' . esc_html((string)$data['pages']);
            if ((int)$data['page'] > 1) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('teacher_paged' => (int)$data['page'] - 1), admin_url('admin.php'))) . '#teacher-payment-summary">Previous</a>';
            if ((int)$data['page'] < (int)$data['pages']) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('teacher_paged' => (int)$data['page'] + 1), admin_url('admin.php'))) . '#teacher-payment-summary">Next</a>';
            echo '</p>';
        }
        echo '</section>';
    }

    /** Preview -> Generate drafts -> Review -> Issue/publish -> Send. */
    private static function renderStatementWorkflow(TeacherStatementBatchWorkflowService $workflow): void {
        $canManage = current_user_can(TeacherStatementBatchWorkflowService::MANAGE_CAPABILITY);
        $defaultMonth = PersianCalendar::previousMonthForInstant(gmdate('Y-m-d H:i:s'))['key'];
        $requestedMonth = self::query('persian_month');
        $mode = self::query('period_mode') ?: 'persian_month';
        $requestedStart = self::query('period_start');
        $requestedEnd = self::query('period_end');
        $previewRequested = self::query('workflow_preview') === '1';
        $period = null;
        $preview = null;
        $previewError = '';
        if ($previewRequested) {
            try {
                $period = $mode === 'custom'
                    ? (new TeacherStatementBatchService())->customPeriod($requestedStart, $requestedEnd)
                    : (new TeacherStatementBatchService())->persianPeriod($requestedMonth !== '' ? $requestedMonth : $defaultMonth);
                $preview = $workflow->preview($period);
            } catch (\Throwable $error) {
                $previewError = trim($error->getMessage());
            }
        }
        $result = get_transient('dzn_finance_statement_workflow_' . get_current_user_id());
        echo '<section class="dzn-finance-settings-section" id="teacher-statement-workflow"><h3>Generate teacher statements</h3>';
        echo '<p>Generate drafts for a completed Persian month or a completed custom range. The preview shows eligible teachers, Lesson lines, applied rate versions, golden-hour bonuses, totals, missing payability evidence and existing statements before anything is written. Draft generation never issues and never sends email.</p>';
        echo '<form method="get" class="dzn-finance-filter"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_STATEMENTS) . '"><input type="hidden" name="workflow_preview" value="1">';
        echo '<label for="workflow-mode">Period</label><select id="workflow-mode" name="period_mode"><option value="persian_month"' . selected($mode, 'persian_month', false) . '>Completed Persian month (statement timezone)</option><option value="custom"' . selected($mode, 'custom', false) . '>Custom completed date range (statement timezone)</option></select>';
        echo '<label for="workflow-month">Persian month <span class="dzn-finance-muted">(YYYY-MM)</span><input id="workflow-month" type="text" name="persian_month" value="' . esc_attr($requestedMonth !== '' ? $requestedMonth : $defaultMonth) . '" pattern="\d{3,4}-(0[1-9]|1[0-2])" placeholder="1405-08"></label>';
        echo '<label for="workflow-start">Custom start<input id="workflow-start" type="date" name="period_start" value="' . esc_attr($requestedStart) . '"></label>';
        echo '<label for="workflow-end">Custom end<input id="workflow-end" type="date" name="period_end" value="' . esc_attr($requestedEnd) . '"></label>';
        echo '<button class="button button-primary">Preview eligible teachers</button></form>';
        if ($previewError !== '') echo '<div class="notice notice-error inline"><p>Preview unavailable: ' . esc_html($previewError) . '.</p></div>';
        if ($preview !== null) {
            echo '<h4>Preview · ' . esc_html((string)$preview['period_label']) . '</h4>';
            $policyNote = (string)($preview['statement_timezone'] ?? '') !== ''
                ? 'Statement timezone ' . (string)$preview['statement_timezone'] . ' (policy v' . (int)($preview['timezone_policy_version'] ?? 0) . ')'
                : 'Statement timezone policy is unset: dates are read in ' . (string)$preview['timezone'] . ' and a draft cannot be issued until a timezone is recorded';
            echo '<p class="description">' . esc_html($policyNote) . ' · ' . esc_html((string)$preview['period_start']) . ' → ' . esc_html((string)$preview['period_end']) . ' UTC. Existing live statements are reported, never silently replaced.</p>';
            echo '<table class="widefat striped dzn-finance-table"><thead><tr><th></th><th>Teacher</th><th>Lessons<br><small>payable / pending / non-payable / archived</small></th><th>Rate versions</th><th>Golden-hour bonus</th><th>Total</th><th>Missing evidence</th><th>Existing statement</th></tr></thead><tbody>';
            if (!$preview['teachers']) echo '<tr><td colspan="8">No Teacher has active Lesson work in this period.</td></tr>';
            foreach ($preview['teachers'] as $teacher) {
                $rateText = array();
                foreach ((array)$teacher['rates'] as $rate) $rateText[] = 'v' . (int)$rate['rate_version'] . ' · ' . PricingMoney::format((int)$rate['amount_minor'], (string)$rate['currency']) . ' · ' . (int)$rate['lessons'] . ' line(s)';
                $currency = (string)($teacher['currency'] ?? '');
                echo '<tr><td><input type="checkbox" name="teacher_ids[]" value="' . (int)$teacher['teacher_id'] . '" checked form="workflow-generate"></td>';
                echo '<td><strong>' . esc_html($teacher['teacher_name']) . '</strong><br><small>' . esc_html($teacher['teacher_reference']) . ' · ' . esc_html($teacher['teacher_email'] ?: 'No recorded email') . '</small></td>';
                echo '<td>' . (int)$teacher['payable_lessons'] . ' / ' . (int)$teacher['pending_lessons'] . ' / ' . (int)$teacher['non_payable_lessons'] . ' / ' . (int)$teacher['archived_lessons'] . '</td>';
                echo '<td>' . ($rateText ? esc_html(implode('; ', $rateText)) : '—') . '</td>';
                echo '<td>' . esc_html($currency !== '' ? PricingMoney::format((int)$teacher['bonus_minor'], $currency) : '—') . '</td>';
                echo '<td><strong>' . esc_html($currency !== '' ? PricingMoney::format((int)$teacher['payable_amount_minor'], $currency) : '—') . '</strong></td>';
                echo '<td>' . ((int)$teacher['missing_count'] > 0 ? '<span class="dzn-finance-pill dzn-finance-pill--danger">' . (int)$teacher['missing_count'] . ' missing</span><br><small>' . esc_html(implode(', ', array_values((array)$teacher['missing']))) . '</small>' : 'Complete') . '</td>';
                echo '<td>' . ((int)($teacher['existing_statement_id'] ?? 0) > 0 ? '#' . (int)$teacher['existing_statement_id'] . ' · ' . esc_html((string)$teacher['existing_state']) : '—') . '</td></tr>';
            }
            echo '</tbody></table>';
            if ($canManage && $preview['teachers']) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="workflow-generate" class="dzn-finance-inline-form" onsubmit="return confirm(\'Generate draft statements for the selected Teachers? This never issues or emails.\')">';
                echo '<input type="hidden" name="action" value="dzn_finance_statement_workflow"><input type="hidden" name="workflow_operation" value="generate"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
                echo '<input type="hidden" name="period_mode" value="' . esc_attr((string)$preview['calendar'] === 'custom' ? 'custom' : 'persian_month') . '"><input type="hidden" name="persian_month" value="' . esc_attr((string)$preview['month']) . '"><input type="hidden" name="period_start" value="' . esc_attr((string)($preview['custom_start'] ?? '')) . '"><input type="hidden" name="period_end" value="' . esc_attr((string)($preview['custom_end'] ?? '')) . '"><input type="hidden" name="statement_timezone" value="' . esc_attr((string)($preview['statement_timezone'] ?? '')) . '"><input type="hidden" name="timezone_policy_version" value="' . (int)($preview['timezone_policy_version'] ?? 0) . '">';
                wp_nonce_field('dzn_finance_statement_workflow');
                echo '<button class="button button-primary">Generate drafts</button><span class="description">Drafts only. Review below, then issue and send separately.</span></form>';
            }
        }
        if (is_array($result)) self::renderStatementWorkflowResult($result, $canManage);
        echo '</section>';
    }

    /** Per-Teacher result and the separate issue/send/staff-summary actions. */
    private static function renderStatementWorkflowResult(array $result, bool $canManage): void {
        $summary = (array)($result['summary'] ?? array());
        $teachers = (array)($result['teachers'] ?? array());
        $period = array(
            'period_key' => (string)($result['period_key'] ?? ''),
            'period_label' => (string)($result['period_label'] ?? ''),
            'calendar' => (string)($result['calendar'] ?? ''),
            'timezone' => (string)($result['timezone'] ?? ''),
            'statement_timezone' => (string)($result['statement_timezone'] ?? ''),
            'timezone_policy_version' => (int)($result['timezone_policy_version'] ?? 0),
            'period_start' => (string)($result['period_start'] ?? ''),
            'period_end' => (string)($result['period_end'] ?? ''),
        );
        echo '<h4>Workflow result · ' . esc_html((string)($result['period_label'] ?? '')) . '</h4>';
        echo '<p><strong>' . (int)($summary['teachers'] ?? 0) . '</strong> Teacher(s) · drafted ' . (int)($summary['drafted'] ?? 0) . ' · issued ' . (int)($summary['issued'] ?? 0) . ' · skipped ' . (int)($summary['skipped'] ?? 0) . ' · failed ' . (int)($summary['failed'] ?? 0) . ' · queued ' . (int)($summary['queued'] ?? 0) . ' · transport accepted ' . (int)($summary['transport_accepted'] ?? 0) . '.</p>';
        $draftIds = array_values(array_filter(array_map(static fn(array $row): int => (string)($row['state'] ?? '') === 'drafted' ? (int)($row['statement_id'] ?? 0) : 0, $teachers)));
        $issuedIds = array_values(array_filter(array_map(static fn(array $row): int => (string)($row['state'] ?? '') === 'issued' ? (int)($row['statement_id'] ?? 0) : 0, $teachers)));
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Teacher</th><th>State</th><th>Statement</th><th>Amount</th><th>Reason / send state</th></tr></thead><tbody>';
        if (!$teachers) echo '<tr><td colspan="5">No Teacher result was recorded.</td></tr>';
        foreach ($teachers as $row) {
            echo '<tr><td>' . esc_html((string)($row['teacher_name'] ?? '')) . '<br><small>' . esc_html((string)($row['teacher_reference'] ?? '')) . '</small></td>';
            echo '<td><span class="dzn-finance-pill' . ((string)($row['state'] ?? '') === 'failed' ? ' dzn-finance-pill--danger' : '') . '">' . esc_html(ucfirst((string)($row['state'] ?? ''))) . '</span></td>';
            echo '<td>' . ((int)($row['statement_id'] ?? 0) > 0 ? '#' . (int)$row['statement_id'] : '—') . '</td>';
            echo '<td>' . esc_html((string)($row['currency'] ?? '') !== '' ? PricingMoney::format((int)($row['payable_amount_minor'] ?? 0), (string)$row['currency']) : '—') . '</td>';
            echo '<td>' . esc_html((string)($row['reason'] ?? '')) . ((string)($row['email_state'] ?? '') !== '' ? ' · email ' . esc_html((string)$row['email_state']) : '') . '</td></tr>';
        }
        echo '</tbody></table>';
        if (!$canManage) return;
        if ($draftIds !== array()) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" onsubmit="return confirm(\'Issue the selected drafts? Each must pass the existing issuance gate independently.\')">';
            echo '<input type="hidden" name="action" value="dzn_finance_statement_workflow"><input type="hidden" name="workflow_operation" value="issue"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            self::workflowPeriodFields($period);
            wp_nonce_field('dzn_finance_statement_workflow');
            foreach ($draftIds as $id) echo '<input type="hidden" name="statement_ids[]" value="' . (int)$id . '">';
            echo '<button class="button button-primary">Issue / publish reviewed drafts (' . count($draftIds) . ')</button></form>';
        }
        if ($issuedIds !== array()) {
            echo '<div class="dzn-finance-split"><div class="dzn-finance-region-card"><h4>Send to teachers</h4><p>Publish each issued statement to that Teacher’s own portal and send it to that Teacher’s recorded, verified address. This never sends every statement to one address.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Send these issued statements to their own recorded Teacher addresses?\')">';
            echo '<input type="hidden" name="action" value="dzn_finance_statement_workflow"><input type="hidden" name="workflow_operation" value="send"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            self::workflowPeriodFields($period);
            wp_nonce_field('dzn_finance_statement_workflow');
            foreach ($issuedIds as $id) echo '<input type="hidden" name="statement_ids[]" value="' . (int)$id . '">';
            echo '<button class="button button-primary">Send to teachers (' . count($issuedIds) . ')</button></form></div>';
            echo '<div class="dzn-finance-region-card"><h4>Send batch summary to staff</h4><p>Send an administrative summary only — counts, currency totals and individual failures. It does not attach or expose every Teacher’s private statement.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="dzn_finance_statement_staff_summary"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            self::workflowPeriodFields($period);
            wp_nonce_field('dzn_finance_statement_staff_summary');
            echo '<label>Staff email<input type="email" name="staff_summary_email" required placeholder="finance@example.com"></label> <button class="button">Send batch summary to staff</button></form></div></div>';
        }
    }

    private static function workflowPeriodFields(array $period): void {
        $key = (string)($period['period_key'] ?? '');
        $month = str_starts_with($key, 'persian:') ? substr($key, 8) : substr($key, 0, 7);
        echo '<input type="hidden" name="period_mode" value="' . esc_attr((string)($period['calendar'] ?? '') === 'custom' ? 'custom' : 'persian_month') . '">';
        echo '<input type="hidden" name="persian_month" value="' . esc_attr($month) . '">';
        echo '<input type="hidden" name="period_start" value="' . esc_attr((string)($period['custom_start'] ?? '')) . '">';
        echo '<input type="hidden" name="period_end" value="' . esc_attr((string)($period['custom_end'] ?? '')) . '">';
        echo '<input type="hidden" name="statement_timezone" value="' . esc_attr((string)($period['statement_timezone'] ?? '')) . '">';
        echo '<input type="hidden" name="timezone_policy_version" value="' . (int)($period['timezone_policy_version'] ?? 0) . '">';
    }

    /** Collapsible history of generated and custom-period batches. */
    private static function renderStatementHistory(TeacherStatementBatchWorkflowService $workflow): void {
        $history = array();
        try { $history = $workflow->history(12); } catch (\Throwable) { $history = array(); }
        echo '<details class="dzn-finance-settings-section" id="statement-batch-history"><summary><strong>Statement batch history</strong> · ' . count($history) . ' recent run(s)</summary>';
        echo '<p>Each run records its period, counts, currency totals, draft/issue/send state and individual failures. Preview again and retry from the original period; a completed month is never silently drafted twice.</p>';
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Run</th><th>Period</th><th>Mode</th><th>Counts</th><th>Totals</th><th>State / failures</th><th>Action</th></tr></thead><tbody>';
        if (!$history) echo '<tr><td colspan="7">No statement batch run has been recorded.</td></tr>';
        foreach ($history as $run) {
            $totals = array();
            foreach ((array)$run['totals_by_currency'] as $total) $totals[] = PricingMoney::format((int)$total['amount_minor'], (string)$total['currency']);
            $summary = (array)$run['summary'];
            $counts = 'teachers ' . (int)($summary['teachers'] ?? 0) . ' · drafted ' . (int)($summary['drafted'] ?? 0) . ' · issued ' . (int)($summary['issued'] ?? 0) . ' · skipped ' . (int)($summary['skipped'] ?? 0) . ' · failed ' . (int)($summary['failed'] ?? 0);
            $retry = '';
            if ((string)($run['retry_params']['period_key'] ?? '') !== '') {
                $params = array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS, 'workflow_preview' => '1');
                if (str_starts_with((string)$run['retry_params']['period_key'], 'persian:')) {
                    $params['period_mode'] = 'persian_month';
                    $params['persian_month'] = substr((string)$run['retry_params']['period_key'], 8);
                } else {
                    $params['period_mode'] = 'custom';
                    $customStart = (string)($run['retry_params']['custom_start'] ?? '');
                    $customEnd = (string)($run['retry_params']['custom_end'] ?? '');
                    // New runs record the operator's local inclusive dates. Legacy runs only have the
                    // UTC boundary, so keep the old truncated-date fallback for them.
                    $params['period_start'] = $customStart !== '' ? $customStart : substr((string)$run['retry_params']['period_start'], 0, 10);
                    $params['period_end'] = $customEnd !== '' ? $customEnd : substr((string)$run['retry_params']['period_end'], 0, 10);
                }
                $retry = '<a class="button button-small" href="' . esc_url(add_query_arg($params, admin_url('admin.php')) . '#teacher-statement-workflow') . '">Preview / retry</a>';
            }
            $failures = '';
            foreach ((array)$run['failures'] as $failure) $failures .= '<br><small>' . esc_html((string)($failure['teacher_name'] ?? '')) . ': ' . esc_html((string)($failure['reason'] ?? 'failed')) . '</small>';
            echo '<tr><td>#' . (int)$run['id'] . '<br><small>' . esc_html($run['completed_at']) . '</small></td><td>' . esc_html($run['period_label']) . '<br><small>' . esc_html($run['period_month']) . '</small></td><td>' . esc_html($run['mode']) . '</td><td>' . esc_html($counts) . '</td><td>' . ($totals ? esc_html(implode(' · ', $totals)) : '—') . '</td><td><span class="dzn-finance-pill">' . esc_html($run['state']) . '</span>' . $failures . '</td><td>' . $retry . '</td></tr>';
        }
        echo '</tbody></table></details>';
    }

    /** Individual Teacher statements, retained for review and the Teachers-profile link. */
    private static function renderIndividualStatements(FinanceAdminReadService $read): void {
        $teachers = $read->selectableTeachers();
        $teacherId = absint($_GET['teacher_id'] ?? 0);
        if ($teacherId < 1 && $teachers) $teacherId = (int) $teachers[0]->id;
        $canManage = current_user_can('dzn_manage_finance_statements');
        $canDisburse = TeacherStatementDisbursementAuthority::canDisburse();
        $statementTimezone = $read->statementTimezone();
        echo '<details class="dzn-finance-settings-section" id="individual-statement-review"><summary><strong>Individual statement review</strong> · Teacher rate and statement management also remains in the Teachers profile</summary>';
        echo '<form method="get" class="dzn-finance-inline-form"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_STATEMENTS) . '"><label for="finance-statement-teacher">Teacher</label><select id="finance-statement-teacher" name="teacher_id">';
        foreach ($teachers as $teacher) echo '<option value="' . (int) $teacher->id . '"' . selected($teacherId, (int) $teacher->id, false) . '>' . esc_html((string) $teacher->display_name) . ' · ' . esc_html((string) $teacher->reference_code) . '</option>';
        echo '</select><button class="button">View statements</button></form>';
        if ($teacherId < 1) { echo '<p>No active Teacher is available.</p></details>'; return; }
        if (!$statementTimezone['set']) {
            echo '<div class="notice notice-warning inline"><p><strong>Statement timezone policy is unset.</strong> A period is bound to the statement timezone when it is entered and a draft records that binding. Until a timezone is recorded in Finance → Settings → Finance policies, a draft records no period timezone and cannot be issued. <a href="' . esc_url(self::tabUrl(self::TAB_SETTINGS) . '#finance-policies') . '">Record the timezone policy</a>.</p></div>';
        }
        try {
            $statements = (new TeacherStatementReadService())->statements($teacherId);
        } catch (\Throwable) { $statements = array(); }
        echo '<p class="description">Partial payments, audited debit/credit adjustments and controlled unpaid reopening are recorded against the same statement ledger. Every payment and reversal posts its own TOM Iran cashbook entry; outstanding liability and overpayment credit are explicit and never netted across statements. Fully paid statements are never destructively reopened.</p>';
        echo '<div class="dzn-tw-table-scroll" role="region" aria-label="Individual teacher statements" tabindex="0"><table class="widefat striped"><thead><tr><th>Statement</th><th>Period</th><th>State</th><th>Currency</th><th>Payable</th><th>Balance</th><th>Lines</th><th>Issued</th><th>Action</th></tr></thead><tbody>';
        if (!$statements) echo '<tr><td colspan="9">No statement has been drafted for this Teacher.</td></tr>';
        foreach ($statements as $statement) {
            $url = add_query_arg(array('page' => self::MENU_SLUG, 'tab' => self::TAB_STATEMENTS, 'teacher_id' => $teacherId, 'statement_id' => (int) $statement['statement_id']), admin_url('admin.php')) . '#individual-statement-review';
            $state = (string) $statement['state'];
            $statementId = (int) $statement['statement_id'];
            $currency = (string) $statement['currency'];
            $versions = (array) ($statement['versions'] ?? array());
            $paymentEvents = (array) ($statement['payment_events'] ?? array());
            $adjustments = (array) ($statement['adjustments'] ?? array());
            $action = '';
            $statementAction = static function (string $operation, string $label, string $confirm, string $buttonClass = 'button button-small') use ($teacherId, $statementId): string {
                return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">'
                    . '<input type="hidden" name="action" value="dzn_finance_statement"><input type="hidden" name="teacher_id" value="' . (int) $teacherId . '"><input type="hidden" name="statement_id" value="' . (int) $statementId . '"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">'
                    . wp_nonce_field('dzn_finance_statement', '_wpnonce', true, false)
                    . '<input type="hidden" name="statement_operation" value="' . esc_attr($operation) . '">'
                    . '<button class="' . esc_attr($buttonClass) . '"' . ($confirm !== '' ? ' onclick="return confirm(\'' . esc_attr(addslashes($confirm)) . '\')"' : '') . '>' . esc_html($label) . '</button></form>';
            };
            $reversalForm = static function (string $operation, string $label, int $paymentEventId = 0) use ($teacherId, $statementId): string {
                $form = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" style="margin-top:6px">'
                    . '<input type="hidden" name="action" value="dzn_finance_statement"><input type="hidden" name="teacher_id" value="' . (int) $teacherId . '"><input type="hidden" name="statement_id" value="' . (int) $statementId . '"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '"><input type="hidden" name="reversal_at" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '">'
                    . wp_nonce_field('dzn_finance_statement', '_wpnonce', true, false)
                    . '<input type="hidden" name="statement_operation" value="' . esc_attr($operation) . '">'
                    . ($paymentEventId > 0 ? '<input type="hidden" name="payment_event_id" value="' . (int) $paymentEventId . '">' : '')
                    . '<label>Reversed on <input type="date" name="reversal_date" value="' . esc_attr(gmdate('Y-m-d')) . '" required></label>'
                    . '<label>Method <select name="reversal_method"><option value="">Same as payment</option><option value="manual_bank_transfer">Bank transfer</option><option value="cash">Cash</option><option value="other">Other</option></select></label>'
                    . '<label>Reference <input type="text" name="reversal_reference" maxlength="191" required></label>'
                    . '<label>Reference label <input type="text" name="reversal_reference_label" maxlength="191"></label>'
                    . '<label>Account label <input type="text" name="reversal_account_label" maxlength="191"></label>'
                    . '<label>Note <input type="text" name="reversal_note" maxlength="190"></label>'
                    . '<button class="button button-small" onclick="return confirm(\'Record an append-only reversal with its linked cashbook reversal? This does not move money.\')">' . esc_html($label) . '</button></form>';
                return $form;
            };
            $adjustmentForm = static function () use ($teacherId, $statementId, $currency): string {
                return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" style="margin-top:6px">'
                    . '<input type="hidden" name="action" value="dzn_finance_statement"><input type="hidden" name="teacher_id" value="' . (int) $teacherId . '"><input type="hidden" name="statement_id" value="' . (int) $statementId . '"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '"><input type="hidden" name="adjustment_currency" value="' . esc_attr($currency) . '">'
                    . wp_nonce_field('dzn_finance_statement', '_wpnonce', true, false)
                    . '<input type="hidden" name="statement_operation" value="record_adjustment">'
                    . '<label>Adjustment <select name="adjustment_type"><option value="debit">Debit · increases amount owed</option><option value="credit">Credit · reduces amount owed</option></select></label>'
                    . '<label>Amount (' . esc_html($currency) . ') <input type="text" name="adjustment_amount" inputmode="numeric" required></label>'
                    . '<label>Effective date <input type="date" name="adjustment_effective_date" value="' . esc_attr(gmdate('Y-m-d')) . '" max="' . esc_attr(gmdate('Y-m-d')) . '" required></label>'
                    . '<label>Reference <input type="text" name="adjustment_reference" maxlength="191" required></label>'
                    . '<label>Reference label <input type="text" name="adjustment_reference_label" maxlength="191"></label>'
                    . '<label>Note <input type="text" name="adjustment_note" maxlength="190"></label>'
                    . '<button class="button button-small" onclick="return confirm(\'Record this audited adjustment? The original payable, payment events and prior version snapshots stay immutable.\')">Record adjustment</button></form>';
            };
            if ($state === 'draft') {
                if ($canManage) {
                    $action .= $statementAction('issue', 'Issue', 'Issue this statement? The issuance gate must pass.');
                    $action .= ' ' . $statementAction('regenerate_draft', 'Regenerate draft', 'Regenerate this draft from current recorded facts? The old draft lines remain immutable history and the new draft is created in one audited command.');
                    if ($versions !== array()) $action .= ' ' . $statementAction('supersede', 'Reissue as fresh draft', 'Create a fresh draft version from current recorded facts and mark this reopened draft superseded?');
                    $action .= ' ' . $statementAction('withdraw', 'Withdraw', 'Withdraw this draft? It becomes terminal and cannot be issued later.');
                } else {
                    $action = '—';
                }
            } elseif ($state === 'issued') {
                if ($canManage && $paymentEvents === array() && $adjustments === array()) {
                    $action .= $statementAction('supersede', 'Supersede', 'Supersede this issued statement? A new draft version is created from current recorded facts.');
                    $action .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" style="margin-top:6px">'
                        . '<input type="hidden" name="action" value="dzn_finance_statement"><input type="hidden" name="teacher_id" value="' . (int) $teacherId . '"><input type="hidden" name="statement_id" value="' . (int) $statementId . '"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">'
                        . wp_nonce_field('dzn_finance_statement', '_wpnonce', true, false)
                        . '<input type="hidden" name="statement_operation" value="reopen">'
                        . '<label>Reopen reference <input type="text" name="reopen_reference" maxlength="191" required></label>'
                        . '<label>Reference label <input type="text" name="reopen_reference_label" maxlength="191"></label>'
                        . '<label>Note <input type="text" name="reopen_note" maxlength="190"></label>'
                        . '<button class="button button-small" onclick="return confirm(\'Reopen this unpaid issued statement to draft? The prior issued version snapshot stays immutable.\')">Reopen unpaid statement</button></form>';
                }
                if ($canDisburse) {
                    $outstanding = (int) ($statement['outstanding_minor'] ?? $statement['payable_amount_minor']);
                    $action .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" style="margin-top:6px">'
                        . '<input type="hidden" name="action" value="dzn_finance_statement"><input type="hidden" name="teacher_id" value="' . (int) $teacherId . '"><input type="hidden" name="statement_id" value="' . (int) $statementId . '"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '"><input type="hidden" name="payment_at" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '"><input type="hidden" name="payment_currency" value="' . esc_attr($currency) . '">'
                        . wp_nonce_field('dzn_finance_statement', '_wpnonce', true, false)
                        . '<input type="hidden" name="statement_operation" value="record_payment">'
                        . '<label>Paid on <input type="date" name="payment_date" value="' . esc_attr(gmdate('Y-m-d')) . '" required></label>'
                        . '<label>Amount (' . esc_html($currency) . ') <input type="text" name="payment_amount" inputmode="numeric" value="' . esc_attr((string) max(1, $outstanding)) . '" required></label>'
                        . '<label>Method <select name="payment_method"><option value="manual_bank_transfer">Bank transfer</option><option value="cash">Cash</option><option value="other">Other</option></select></label>'
                        . '<label>Reference <input type="text" name="payment_reference" maxlength="191" required></label>'
                        . '<label>Reference label <input type="text" name="payment_reference_label" maxlength="191"></label>'
                        . '<label>Account label <input type="text" name="payment_account_label" maxlength="191" placeholder="Bank / account label"></label>'
                        . '<label>Note <input type="text" name="payment_note" maxlength="190"></label>'
                        . '<button class="button button-small" onclick="return confirm(\'Mark paid in full or record this partial payment? Each payment posts its own TOM cashbook expense.\')">Record payment</button></form>';
                } else {
                    $action .= '<div><small>Teacher statement disbursement authority is required to record a settlement.</small></div>';
                }
                foreach ($paymentEvents as $paymentEvent) {
                    if (!empty($paymentEvent['reversed'])) continue;
                    if ($canDisburse) $action .= $reversalForm('reverse_payment_event', 'Reverse this payment', (int) $paymentEvent['event_id']);
                }
                if ($canManage) $action .= $adjustmentForm();
            } elseif ($state === 'paid') {
                $paymentBits = array('Payment recorded');
                if (!empty($statement['paid_at'])) $paymentBits[] = 'on ' . (string) $statement['paid_at'];
                if ($statement['payment_amount_minor'] !== null) $paymentBits[] = PricingMoney::format((int) $statement['payment_amount_minor'], (string) ($statement['payment_currency'] ?: $currency));
                $action = '<div><small>' . esc_html(implode(' · ', $paymentBits)) . '</small></div>';
                if ($canDisburse) {
                    foreach ($paymentEvents as $paymentEvent) {
                        if (!empty($paymentEvent['reversed'])) continue;
                        $action .= $reversalForm('reverse_payment_event', 'Reverse this payment', (int) $paymentEvent['event_id']);
                    }
                    if ((int) ($statement['payment_count'] ?? 0) === 1 && (int) ($statement['reversal_count'] ?? 0) === 0) {
                        $action .= $reversalForm('reverse_payment', 'Void statement (terminal reversal)');
                    }
                } else {
                    $action .= '<div><small>Teacher statement disbursement authority is required to reverse a settlement.</small></div>';
                }
                if ($canManage) $action .= $adjustmentForm();
            } elseif ($state === 'reversed') {
                $reversalBits = array('Payment reversed');
                if (!empty($statement['reversed_at'])) $reversalBits[] = 'on ' . (string) $statement['reversed_at'];
                if ($statement['reversal_amount_minor'] !== null) $reversalBits[] = PricingMoney::format((int) $statement['reversal_amount_minor'], (string) ($statement['reversal_currency'] ?: $currency));
                foreach (array('reversal_method_code' => 'Method', 'reversal_account_label' => 'Account', 'reversal_note' => 'Note') as $key => $label) {
                    if (!empty($statement[$key])) $reversalBits[] = $label . ': ' . (string) $statement[$key];
                }
                $action = '<div><small>' . esc_html(implode(' · ', $reversalBits)) . '</small></div>';
            }
            if ($paymentEvents !== array()) {
                $eventBits = array();
                foreach ($paymentEvents as $paymentEvent) {
                    $eventBits[] = '#' . (int) $paymentEvent['event_id'] . ' · ' . PricingMoney::format((int) $paymentEvent['amount_minor'], (string) $paymentEvent['currency']) . ' · ' . (string) $paymentEvent['paid_at'] . (empty($paymentEvent['reversed']) ? '' : ' · reversed');
                }
                $action .= '<div style="margin-top:6px"><small><strong>Payments:</strong> ' . esc_html(implode(' | ', $eventBits)) . '</small></div>';
            }
            if ($adjustments !== array()) {
                $adjustmentBits = array();
                foreach ($adjustments as $adjustment) {
                    $adjustmentBits[] = (string) $adjustment['adjustment_type'] . ' ' . PricingMoney::format((int) $adjustment['amount_minor'], (string) $adjustment['currency']) . ' on ' . (string) $adjustment['effective_date'];
                }
                $action .= '<div><small><strong>Adjustments:</strong> ' . esc_html(implode(' | ', $adjustmentBits)) . '</small></div>';
            }
            $periodCell = '<td>' . esc_html((string) $statement['period_start_utc'] . ' → ' . (string) $statement['period_end_utc']) . ' UTC';
            if ((string) ($statement['period_label'] ?? '') !== '') $periodCell .= '<br><small>' . esc_html((string) $statement['period_label']) . '</small>';
            $periodCell .= '</td>';
            $effective = (int) ($statement['effective_payable_minor'] ?? $statement['payable_amount_minor']);
            $netPaid = (int) ($statement['net_paid_minor'] ?? 0);
            $outstanding = (int) ($statement['outstanding_minor'] ?? 0);
            $credit = (int) ($statement['credit_minor'] ?? 0);
            $adjustmentsNet = (int) ($statement['adjustments_net_minor'] ?? 0);
            $balanceCell = '<td>Effective ' . esc_html(PricingMoney::format($effective, $currency))
                . '<br><small>Paid ' . esc_html(PricingMoney::format($netPaid, $currency))
                . ' · Outstanding ' . esc_html(PricingMoney::format($outstanding, $currency))
                . ($credit > 0 ? ' · Credit ' . esc_html(PricingMoney::format($credit, $currency)) : '')
                . ($adjustmentsNet !== 0 ? ' · Adjustments ' . esc_html(($adjustmentsNet > 0 ? '+' : '−') . PricingMoney::format(abs($adjustmentsNet), $currency)) : '')
                . '</small></td>';
            $stateCell = '<td>' . esc_html($state);
            if ($versions !== array()) $stateCell .= '<br><small>v' . (int) $statement['statement_version'] . ' · ' . count($versions) . ' immutable snapshot(s)</small>';
            if ($state === 'draft' && $versions !== array()) $stateCell .= '<br><small>Reopened draft</small>';
            $stateCell .= '</td>';
            echo '<tr><td><a href="' . esc_url($url) . '">' . esc_html((string) $statementId) . '</a></td>' . $periodCell . $stateCell . '<td>' . esc_html($currency) . '</td><td>' . esc_html(PricingMoney::format((int) $statement['payable_amount_minor'], $currency)) . '</td>' . $balanceCell . '<td>' . esc_html((string) $statement['total_line_count']) . '</td><td>' . esc_html((string) ($statement['issued_at'] ?? '—')) . '</td><td>' . $action . '</td></tr>';
        }
        echo '</tbody></table></div>';
        $statementId = absint($_GET['statement_id'] ?? 0);
        $selected = null;
        foreach ($statements as $statement) if ((int) $statement['statement_id'] === $statementId) { $selected = $statement; break; }
        $template = (new FinanceSettingsService())->template();
        $renderer = new StatementTemplateService();
        if ($selected) {
            $identity = $read->teacherIdentity($teacherId);
            $selected['teacher_name'] = $identity['name'] ?? '';
            $selected['teacher_reference'] = $identity['reference'] ?? '';
            $html = $renderer->render($selected, $read->statementLines($statementId), $template, self::academyName());
            echo '<div class="dzn-finance-statement-preview"><div class="dzn-finance-statement-preview__head"><h3>Preview · statement ' . esc_html((string) $statementId) . '</h3><div>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" target="_blank" style="display:inline">' . self::exportFields($statementId, false) . '<button class="button">Print / open</button></form> ';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">' . self::exportFields($statementId, true) . '<button class="button">Download HTML</button></form>';
            $emailIntent = null;
            try { $emailIntent = (new TeacherStatementEmailService())->intent($statementId); } catch (\Throwable) { $emailIntent = null; }
            if ($canManage && (string) $selected['state'] === 'issued') {
                $retry = $emailIntent !== null && in_array((string) ($emailIntent['state'] ?? ''), array('failed', 'retryable'), true);
                $alreadyAccepted = $emailIntent !== null && (string) ($emailIntent['state'] ?? '') === 'transport_accepted';
                if (!$alreadyAccepted) {
                    echo ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">'
                        . '<input type="hidden" name="action" value="dzn_finance_statement_email"><input type="hidden" name="statement_id" value="' . (int) $statementId . '"><input type="hidden" name="teacher_id" value="' . (int) $teacherId . '">'
                        . ($retry ? '<input type="hidden" name="retry_email" value="1">' : '')
                        . wp_nonce_field('dzn_finance_statement_email', '_wpnonce', true, false)
                        . '<button class="button">' . ($retry ? 'Retry statement email' : 'Queue statement email') . '</button></form>';
                }
            }
            if ($emailIntent !== null) {
                $delivery = (string) $emailIntent['state'] === 'transport_accepted'
                    ? 'transport accepted at ' . esc_html((string) ($emailIntent['transport_accepted_at'] ?? '—')) . ' UTC; delivery is not confirmed'
                    : 'state ' . esc_html((string) $emailIntent['state']) . '; ' . esc_html((string) ($emailIntent['attempt_count'] ?? 0)) . '/' . esc_html((string) ($emailIntent['max_attempts'] ?? 0)) . ' attempts';
                echo '<p class="description">Email intent #' . (int) $emailIntent['intent_id'] . ': ' . $delivery . '.';
                if (!empty($emailIntent['last_error_code'])) echo ' Last error: ' . esc_html((string) $emailIntent['last_error_code']) . '.';
                echo '</p>';
            }
            echo '</div></div><iframe class="dzn-finance-statement-frame" sandbox title="Teacher statement preview" srcdoc="' . esc_attr($html) . '"></iframe></div>';
        } else {
            echo '<details class="dzn-finance-subsection"><summary>Sample statement and placeholders</summary><p class="description">Choose a statement above to preview recorded facts. The sample below uses illustrative values only.</p><iframe class="dzn-finance-statement-frame" sandbox title="Sample teacher statement" srcdoc="' . esc_attr($renderer->renderSample($template, self::academyName())) . '"></iframe></details>';
        }
        echo '</details>';
    }

    private static function renderStatementSchedule(): void {
        $canManage = current_user_can('dzn_manage_finance_statements');
        $schedule = new TeacherStatementScheduleService();
        $enabled = $schedule->enabled();
        $history = array();
        try { $history = $schedule->history(10); } catch (\Throwable) { $history = array(); }
        echo '<details class="dzn-finance-settings-section" id="statement-schedule"><summary><strong>Persian-month draft-only schedule</strong></summary>';
        echo '<p>When enabled, a daily worker prepares drafts for the <strong>previous completed Persian month</strong> using half-open month boundaries in the statement timezone policy (Asia/Tehran only while that policy is unset). It never issues or emails a statement automatically; the administrator reviews the ready batch, then issues and sends. Disabled by default. One Persian month is never drafted twice.</p>';
        echo '<p><strong>Status:</strong> ' . ($enabled ? 'Enabled' : 'Disabled') . '</p>';
        $readinessActor = $enabled ? null : ($canManage ? (int) get_current_user_id() : null);
        try {
            $readiness = $schedule->readiness($readinessActor);
        } catch (\Throwable $error) {
            $readiness = array('ready' => false, 'blockers' => array('readiness_preview_failed'), 'period_month' => null, 'open_blocking_exceptions' => null, 'teachers_not_ready' => null);
        }
        $readinessLabels = array(
            'actor_unconfigured' => 'No enabled schedule actor is configured yet; enabling records the current authorised administrator as actor.',
            'actor_missing_or_inactive' => 'The schedule actor account is missing or inactive. Correct the actor before enabling or running automatic drafts.',
            'actor_manage_capability_missing' => 'The schedule actor lacks statement-management authority (dzn_manage_finance_statements).',
            'actor_view_capability_missing' => 'The schedule actor lacks finance-view authority needed to preview readiness.',
            'open_blocking_finance_exceptions' => 'Open blocking Finance exceptions remain. Clear them through the authorised reconciliation workflow first.',
            'readiness_read_failed' => 'Finance exception readiness could not be read safely. No automatic drafts may run until the read is healthy.',
            'previous_period_not_ready' => 'The previous completed Persian-month preview still reports missing snapshots, pending payability or Teacher failures.',
            'readiness_preview_failed' => 'The previous-month readiness preview could not be completed safely. No automatic drafts may run.',
        );
        echo '<p><strong>Readiness:</strong> ' . (!empty($readiness['ready']) ? 'Ready' : 'Blocked');
        if (!empty($readiness['period_month'])) echo ' · previous period ' . esc_html((string) $readiness['period_month']);
        if ($readiness['open_blocking_exceptions'] !== null) echo ' · open blocking exceptions ' . esc_html((string) (int) $readiness['open_blocking_exceptions']);
        if ($readiness['teachers_not_ready'] !== null) echo ' · teachers not ready ' . esc_html((string) (int) $readiness['teachers_not_ready']);
        echo '</p>';
        if (empty($readiness['ready'])) {
            echo '<ul class="dzn-finance-readiness-blockers">';
            foreach ((array) $readiness['blockers'] as $blocker) echo '<li>' . esc_html($readinessLabels[$blocker] ?? 'Readiness blocker: ' . $blocker) . '</li>';
            echo '</ul>';
        }
        if ($canManage) {
            $enableDisabled = !$enabled && empty($readiness['ready']);
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" style="display:inline">'
                . '<input type="hidden" name="action" value="dzn_finance_statement_schedule"><input type="hidden" name="schedule_operation" value="' . ($enabled ? 'disable' : 'enable') . '">'
                . wp_nonce_field('dzn_finance_statement_schedule', '_wpnonce', true, false)
                . '<button class="button"' . ($enableDisabled ? ' disabled' : '') . '>' . ($enabled ? 'Disable monthly scheduling' : 'Enable monthly scheduling') . '</button></form> ';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" style="display:inline">'
                . '<input type="hidden" name="action" value="dzn_finance_statement_schedule"><input type="hidden" name="schedule_operation" value="run">'
                . wp_nonce_field('dzn_finance_statement_schedule', '_wpnonce', true, false)
                . '<button class="button button-primary" onclick="return confirm(\'Draft the previous completed month now? This never issues or emails statements.\')">Draft previous month now</button></form>';
        }
        echo '<table class="widefat striped dzn-finance-table" style="margin-top:14px"><thead><tr><th>Run</th><th>Month</th><th>State</th><th>Attempts</th><th>Started</th><th>Completed</th><th>Error</th></tr></thead><tbody>';
        if (!$history) echo '<tr><td colspan="7">No scheduled draft run has been recorded.</td></tr>';
        foreach ($history as $run) {
            echo '<tr><td>#' . (int) $run->id . '<br><small>' . esc_html((string) $run->run_key) . '</small></td>'
                . '<td>' . esc_html((string) $run->period_month) . '</td>'
                . '<td><span class="dzn-finance-pill">' . esc_html((string) $run->state) . '</span></td>'
                . '<td>' . esc_html((string) (int) $run->attempt_count) . '</td>'
                . '<td>' . esc_html((string) ($run->started_at ?? '—')) . '</td>'
                . '<td>' . esc_html((string) ($run->completed_at ?? '—')) . '</td>'
                . '<td>' . esc_html((string) ($run->last_error_code ?? '—')) . '</td></tr>';
        }
        echo '</tbody></table></details>';
    }

    /** Monthly batch generation, preview and per-Teacher results. */
    private static function renderStatementBatch(FinanceAdminReadService $read): void {
        $canManage = current_user_can('dzn_manage_finance_statements');
        $requested = self::query('batch_month') !== '';
        $month = $requested ? self::query('batch_month') : gmdate('Y-m', strtotime('first day of last month UTC'));
        $previousMonth = gmdate('Y-m', strtotime('first day of last month UTC'));
        echo '<details class="dzn-finance-settings-section" id="statement-batch"><summary><strong>Generate statements for every Teacher who worked in a month</strong></summary>';
        echo '<p>Choose a completed month. The batch finds every Teacher with at least one active Lesson in that UTC month, drafts one statement from the recorded Lesson snapshots and payability evaluations, and can issue and email each statement. One Teacher\'s failure never blocks another Teacher.</p>';
        echo '<form method="get" class="dzn-finance-inline-form"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_STATEMENTS) . '"><label>Completed month<input type="month" name="batch_month" value="' . esc_attr($month) . '" max="' . esc_attr($previousMonth) . '" required></label><button class="button">Preview Teachers</button></form>';
        if (!$requested) {
            echo '<p class="description">Preview a month to see which Teachers have active work and whether an email address is recorded.</p></details>';
            return;
        }
        try {
            $preview = (new TeacherStatementBatchService())->preview($month);
        } catch (\Throwable $error) {
            $message = trim($error->getMessage());
            $label = $message === 'statement_period_not_elapsed' ? 'Choose a month that has already ended.' : ($message === 'statement_batch_month_invalid' ? 'Choose a valid month.' : 'The batch preview could not be read. No statement was changed.');
            echo '<div class="notice notice-error inline"><p>' . esc_html($label) . '</p></div></details>';
            return;
        }
        if (!$preview['teachers']) {
            echo '<p>No Teacher has active Lesson work in ' . esc_html($month) . '.</p></details>';
            return;
        }
        echo '<p class="description">' . esc_html((string) count($preview['teachers'])) . ' Teacher(s) have active Lesson work from ' . esc_html($preview['period_start']) . ' to ' . esc_html($preview['period_end']) . ' UTC. Existing live statements are reported and never replaced.</p>';
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Teacher</th><th>Active lessons</th><th>Archived</th><th>Existing statement</th><th>Email</th></tr></thead><tbody>';
        foreach ($preview['teachers'] as $teacher) {
            $existing = (int) ($teacher['existing_statement_id'] ?? 0) > 0
                ? '#' . (int) $teacher['existing_statement_id'] . ' · ' . (string) $teacher['existing_state']
                : '—';
            $email = trim((string) ($teacher['teacher_email'] ?? ''));
            echo '<tr><td>' . esc_html((string) $teacher['teacher_name']) . '<br><small>' . esc_html((string) $teacher['teacher_reference']) . '</small></td>'
                . '<td>' . esc_html((string) (int) $teacher['active_lessons']) . '</td>'
                . '<td>' . esc_html((string) (int) $teacher['archived_lessons']) . '</td>'
                . '<td>' . esc_html($existing) . '</td>'
                . '<td>' . ($email !== '' ? esc_html($email) : '<span class="dzn-finance-muted">Missing — statement can be issued but not emailed</span>') . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($canManage) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" onsubmit="return confirm(\'Generate statements for this month? Each Teacher is drafted and optionally issued and emailed independently.\')">';
            echo '<input type="hidden" name="action" value="dzn_finance_statement_batch"><input type="hidden" name="batch_month" value="' . esc_attr($month) . '"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            wp_nonce_field('dzn_finance_statement_batch');
            echo '<label class="dzn-finance-checkbox"><input type="checkbox" name="batch_issue" value="1" checked> Issue each statement when the gate passes</label>';
            echo '<label class="dzn-finance-checkbox"><input type="checkbox" name="batch_email" value="1" checked> Email each issued statement to the Teacher\'s recorded address</label>';
            echo '<button class="button button-primary">Generate monthly statements</button></form>';
        }
        $result = get_transient('dzn_finance_statement_batch_' . get_current_user_id());
        if (is_array($result)) {
            delete_transient('dzn_finance_statement_batch_' . get_current_user_id());
            $summary = (array) ($result['summary'] ?? array());
            echo '<h4>Batch result · ' . esc_html((string) ($result['month'] ?? $month)) . '</h4>';
            echo '<p><strong>' . esc_html((string) ($summary['teachers'] ?? 0)) . '</strong> Teacher(s) · drafted ' . esc_html((string) ($summary['drafted'] ?? 0)) . ' · issued ' . esc_html((string) ($summary['issued'] ?? 0)) . ' · skipped ' . esc_html((string) ($summary['skipped'] ?? 0)) . ' · failed ' . esc_html((string) ($summary['failed'] ?? 0)) . ' · email queued ' . esc_html((string) ($summary['email_queued'] ?? 0)) . ' · email failed ' . esc_html((string) ($summary['email_failed'] ?? 0)) . '.</p>';
            echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Teacher</th><th>Draft</th><th>Issue</th><th>Statement</th><th>Email</th><th>Reason</th></tr></thead><tbody>';
            foreach ((array) ($result['teachers'] ?? array()) as $row) {
                $state = (string) ($row['state'] ?? '');
                $reason = (string) ($row['reason'] ?? '');
                $email = (string) ($row['email_state'] ?? 'not_requested');
                $sid = (int) ($row['statement_id'] ?? 0);
                $statementCell = $sid > 0 ? '#' . $sid : '—';
                echo '<tr><td>' . esc_html((string) ($row['teacher_name'] ?? '')) . '<br><small>' . esc_html((string) ($row['teacher_reference'] ?? '')) . '</small></td>'
                    . '<td><span class="dzn-finance-pill">' . esc_html((string) ($row['draft_state'] ?? '—')) . '</span></td>'
                    . '<td><span class="dzn-finance-pill">' . esc_html((string) ($row['issue_state'] ?? '—')) . '</span></td>'
                    . '<td>' . esc_html($statementCell) . '</td>'
                    . '<td><span class="dzn-finance-pill">' . esc_html($email) . '</span>' . ((string) ($row['email_reason'] ?? '') !== '' ? '<br><small>' . esc_html((string) $row['email_reason']) . '</small>' : '') . '</td>'
                    . '<td>' . esc_html($reason !== '' ? $reason : '—') . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</details>';
    }

    private static function statementTemplateSettings(array $template, StatementTemplateService $renderer): void {
        $canManage = current_user_can(FinanceSettingsService::MANAGE_TEMPLATE_CAPABILITY);
        echo '<details class="dzn-finance-settings-section" id="statement-template"><summary><strong>Statement template and sample</strong></summary>';
        echo '<p class="description">Template version ' . esc_html((string) ($template['template_version'] ?? 'default')) . ' · previous versions remain in finance settings history. The delivered logo is the approved Delnavazan theme logo; a saved custom https logo is preserved.</p>';
        $sample = $renderer->renderSample($template, self::academyName());
        echo '<details class="dzn-finance-subsection"><summary>Sample statement and placeholders</summary><p class="description">Illustrative values only. The web/print statement is editable; financial values always come from the recorded statement authority.</p><iframe class="dzn-finance-statement-frame" sandbox title="Sample teacher statement" srcdoc="' . esc_attr($sample) . '"></iframe>';
        echo '<table class="widefat striped"><thead><tr><th>Placeholder</th><th>Meaning</th></tr></thead><tbody>';
        foreach (StatementTemplateRule::PLACEHOLDERS as $placeholder => $meaning) echo '<tr><td><code>{{' . esc_html($placeholder) . '}}</code></td><td>' . esc_html($meaning) . '</td></tr>';
        foreach (StatementTemplateRule::LESSON_PLACEHOLDERS as $placeholder => $meaning) echo '<tr><td><code>{{' . esc_html($placeholder) . '}}</code> <small>(inside lessons block)</small></td><td>' . esc_html($meaning) . '</td></tr>';
        echo '<tr><td><code>{{#lessons}}…{{/lessons}}</code></td><td>Repeats the block for every statement line</td></tr><tr><td><code>{{#logo_url}}…{{/logo_url}}</code></td><td>Shows the block only when a logo URL is configured</td></tr></tbody></table></details>';
        if (!$canManage) { echo '<p class="description">You can preview the template but need the statement-management capability to change it.</p></details>'; return; }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-template-form">';
        echo '<input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="save_template">';
        wp_nonce_field('dzn_finance_settings');
        echo '<div class="dzn-finance-template-grid"><div>';
        self::templateTextarea('header_html', 'Header HTML', (string) $template['header_html']);
        self::templateTextarea('body_html', 'Lesson table HTML', (string) $template['body_html']);
        self::templateTextarea('footer_html', 'Footer HTML', (string) $template['footer_html']);
        self::templateTextarea('css', 'CSS', (string) $template['css']);
        echo '</div><div class="dzn-finance-template-preview"><p><strong>Live preview</strong></p><iframe id="dzn-finance-live-preview" sandbox title="Live statement template preview" srcdoc="' . esc_attr($sample) . '"></iframe><p class="description">Preview is sandboxed; scripts cannot run.</p></div></div>';
        echo '<table class="form-table"><tbody><tr><th><label for="finance-template-logo">Logo URL</label></th><td><input class="regular-text" type="url" id="finance-template-logo" name="logo_url" value="' . esc_attr((string) $template['logo_url']) . '" placeholder="https://…"><p class="description">The approved theme logo is used when this is empty. Only https image URLs are accepted.</p></td></tr><tr><th><label for="finance-template-locale">Default direction</label></th><td><select id="finance-template-locale" name="locale"><option value="fa"' . selected($template['locale'], 'fa', false) . '>Persian (RTL)</option><option value="en"' . selected($template['locale'], 'en', false) . '>English (LTR)</option></select></td></tr></tbody></table>';
        echo '<p><button class="button button-primary">Save template</button></p></form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Reset the statement template to the delivered default? Recorded statements are not changed.\')"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="reset_template">';
        wp_nonce_field('dzn_finance_settings');
        echo '<button class="button">Reset to default template</button></form>';
        self::templatePreviewScript();
        echo '</details>';
    }

    /** Read-only finance review entry points. Each route keeps its own authority. */
    private static function renderReviewQueues(): void {
        if (!current_user_can('dzn_view_finance_authority')) return;
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $payability = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE applicable_slot=1 AND disposition='pending'");
        $exceptions = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE state='open'");
        $statements = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}finance_statements WHERE state IN ('draft','issued')");
        echo '<section class="dzn-finance-settings-section" id="finance-review"><h2>Finance review</h2><p>Open the read-only views that support statement issuance and reconciliation. These screens never repair a record or change a payment.</p><div class="dzn-finance-cards">';
        echo '<a class="dzn-finance-card" href="' . esc_url(add_query_arg(array('page' => FinancePayabilityController::MENU_SLUG), admin_url('admin.php'))) . '"><strong>' . esc_html(number_format_i18n($payability)) . '</strong><span>Lessons with pending payability</span></a>';
        echo '<a class="dzn-finance-card" href="' . esc_url(add_query_arg(array('page' => FinanceReconciliationController::MENU_SLUG), admin_url('admin.php'))) . '"><strong>' . esc_html(number_format_i18n($exceptions)) . '</strong><span>Open finance exceptions</span></a>';
        echo '<a class="dzn-finance-card" href="' . esc_url(self::tabUrl(self::TAB_STATEMENTS)) . '"><strong>' . esc_html(number_format_i18n($statements)) . '</strong><span>Draft or issued statements</span></a>';
        echo '<a class="dzn-finance-card" href="' . esc_url(add_query_arg(array('page' => FinanceRateController::MENU_SLUG), admin_url('admin.php'))) . '"><strong>→</strong><span>Teacher rate timelines</span></a>';
        echo '</div></section>';
    }

    /** Read-only consolidated Financial Management view. Every amount stays in its recorded currency. */
    private static function renderManagement(): void {
        if (!current_user_can('dzn_view_finance_authority')) { self::denied('Finance authority view capability is required.'); return; }
        $month = trim((string) self::query('month'));
        try {
            $overview = (new FinanceManagementReadService())->overview($month);
        } catch (\Throwable $error) {
            self::denied(self::safeError($error));
            return;
        }
        $period = $overview['period'];
        $stateBadge = static function (string $state): string {
            return '<span class="dzn-finance-pill">' . esc_html(self::managementStateLabel($state)) . '</span>';
        };
        echo '<div class="dzn-finance-panel" id="finance-management">';
        echo '<h2>Financial management</h2>';
        echo '<p>One read-only consolidated view of authoritative Finance records: tuition collected, outstanding receivables, recorded teacher remuneration, recorded fees and operating expenses, monthly activity and reconciliation status. Amounts are grouped by their recorded currency and are never summed across currencies. This view does not calculate profitability, recognise revenue, allocate prepaid tuition or change any financial record.</p>';
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="dzn-finance-management-period"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TAB_MANAGEMENT) . '"><label for="finance-management-month"><strong>Reporting month</strong></label> <input type="month" id="finance-management-month" name="month" value="' . esc_attr($period['month']) . '"> <button class="button">View month</button> <p class="description">Period: ' . esc_html($period['label']) . ' · ' . esc_html($period['timezone']) . ' (' . esc_html($period['start_utc']) . ' to ' . esc_html($period['end_utc']) . ' UTC). Read-only month selection.</p></form>';

        $health = $overview['read_health'];
        echo '<section class="dzn-finance-settings-section" id="finance-management-health"><h3>Read health and completeness ' . $stateBadge((string) $health['state']) . '</h3><p class="description">' . esc_html((string) $health['detail']) . '</p>';
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Section</th><th>State</th></tr></thead><tbody>';
        foreach ((array) $health['sections'] as $section) {
            echo '<tr><td>' . esc_html((string) $section['label']) . '</td><td>' . $stateBadge((string) $section['state']) . '</td></tr>';
        }
        echo '</tbody></table></section>';

        $tuition = $overview['tuition_collected'];
        echo '<section class="dzn-finance-settings-section" id="finance-management-tuition"><h3>Tuition collected by currency ' . $stateBadge((string) $tuition['state']) . '</h3><p class="description">' . esc_html((string) $tuition['detail']) . '</p>';
        if ($tuition['state'] === 'available') {
            if (!$tuition['refunds_included']) echo '<p class="dzn-finance-muted">Refunds are excluded from these totals because the recurring-refund view capability is not held.</p>';
            if ($tuition['totals']) {
                echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Gross receipts</th><th>Refunds</th><th>Net receipts</th></tr></thead><tbody>';
                foreach ($tuition['totals'] as $row) {
                    echo '<tr><td>' . esc_html($row['currency']) . '</td><td>' . esc_html(PricingMoney::format((int) $row['gross_minor'], $row['currency'])) . '</td><td>' . esc_html(PricingMoney::format((int) $row['refunds_minor'], $row['currency'])) . '</td><td>' . esc_html(PricingMoney::format((int) $row['net_minor'], $row['currency'])) . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="dzn-finance-muted">No accepted tuition receipts are recorded for this month.</p>';
            }
            if ($tuition['excluded_row_count'] > 0) {
                echo '<p class="dzn-finance-muted">' . esc_html(number_format_i18n((int) $tuition['excluded_row_count'])) . ' non-live/test-provenance row(s) excluded from the totals above.</p>';
            }
            if ($tuition['sources']) {
                echo '<p class="description">Sources: ';
                $labels = array();
                foreach ((array) $tuition['sources'] as $source) $labels[] = is_array($source) ? (string) ($source['source_label'] ?? $source['source_key'] ?? '') : (string) $source;
                echo esc_html(implode(', ', array_filter($labels))) . '</p>';
            }
            echo '<p class="description">Period: ' . esc_html((string) $tuition['period_label']) . ' · ' . esc_html((string) $tuition['timezone']) . ' · ' . esc_html((string) $tuition['date_basis']) . '.</p>';
        }
        echo '</section>';

        $receivables = $overview['outstanding_receivables'];
        echo '<section class="dzn-finance-settings-section" id="finance-management-receivables"><h3>Outstanding receivables by currency ' . $stateBadge((string) $receivables['state']) . '</h3><p class="description">' . esc_html((string) $receivables['detail']) . '</p>';
        if ($receivables['state'] === 'available') {
            if ($receivables['rows']) {
                echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Outstanding</th><th>Obligations</th><th>Overdue</th><th>Overdue count</th><th>Undated</th><th>Next due (UTC)</th></tr></thead><tbody>';
                foreach ($receivables['rows'] as $row) {
                    echo '<tr><td>' . esc_html($row['currency']) . '</td><td>' . esc_html(PricingMoney::format((int) $row['amount_minor'], $row['currency'])) . '</td><td>' . esc_html(number_format_i18n((int) $row['obligation_count'])) . '</td><td>' . esc_html(PricingMoney::format((int) $row['overdue_minor'], $row['currency'])) . '</td><td>' . esc_html(number_format_i18n((int) $row['overdue_count'])) . '</td><td>' . esc_html(PricingMoney::format((int) $row['undated_minor'], $row['currency'])) . '</td><td>' . esc_html((string) ($row['next_due_at'] ?? '—')) . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="dzn-finance-muted">No outstanding canonical student obligations are recorded.</p>';
            }
        }
        echo '</section>';

        $teacher = $overview['teacher_remuneration'];
        echo '<section class="dzn-finance-settings-section" id="finance-management-teacher"><h3>Teacher remuneration ' . $stateBadge((string) $teacher['state']) . '</h3><p class="description">' . esc_html((string) $teacher['detail']) . '</p>';
        if ($teacher['state'] === 'available') {
            echo '<h4>Recorded earned compensation (all recorded lessons) · ' . esc_html((string) $teacher['earned_basis']) . ' basis · per currency · never summed</h4>';
            if ($teacher['earned']) {
                echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Base payable snapshots</th><th>Golden-hour bonus</th><th>Earned</th><th>Payable lessons</th></tr></thead><tbody>';
                foreach ($teacher['earned'] as $row) {
                    echo '<tr><td>' . esc_html($row['currency']) . '</td><td>' . esc_html(PricingMoney::format((int) $row['base_minor'], $row['currency'])) . '</td><td>' . esc_html(PricingMoney::format((int) $row['bonus_minor'], $row['currency'])) . '</td><td>' . esc_html(PricingMoney::format((int) $row['earned_minor'], $row['currency'])) . '</td><td>' . esc_html(number_format_i18n((int) $row['lesson_count'])) . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="dzn-finance-muted">No recorded payable Lesson snapshots.</p>';
            }
            echo '<h4>Recorded current liabilities (all-time position) · issued statements awaiting payment · per currency</h4>';
            if ($teacher['liabilities']) {
                echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Outstanding issued statements</th><th>Statements</th></tr></thead><tbody>';
                foreach ($teacher['liabilities'] as $row) {
                    echo '<tr><td>' . esc_html($row['currency']) . '</td><td>' . esc_html(PricingMoney::format((int) $row['amount_minor'], $row['currency'])) . '</td><td>' . esc_html(number_format_i18n((int) $row['statement_count'])) . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="dzn-finance-muted">No issued statements are currently awaiting payment.</p>';
            }
            echo '<h4>Recorded payments (all-time) · ' . esc_html((string) $teacher['paid_basis']) . ' basis · net of recorded reversals · per currency</h4>';
            if ($teacher['payments']) {
                echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Recorded net payments</th><th>Teachers paid</th><th>Payment records</th></tr></thead><tbody>';
                foreach ($teacher['payments'] as $row) {
                    echo '<tr><td>' . esc_html($row['currency']) . '</td><td>' . esc_html(PricingMoney::format((int) $row['amount_minor'], $row['currency'])) . '</td><td>' . esc_html(number_format_i18n((int) $row['teachers'])) . '</td><td>' . esc_html(number_format_i18n((int) $row['payment_count'])) . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="dzn-finance-muted">No recorded teacher statement payments.</p>';
            }
            echo '<h4>Statement balances by currency (current issued liability and recorded net payments shown side by side)</h4>';
            if ($teacher['statement_balances']) {
                echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Issued unpaid liability</th><th>Recorded net payments</th></tr></thead><tbody>';
                foreach ($teacher['statement_balances'] as $row) {
                    echo '<tr><td>' . esc_html($row['currency']) . '</td><td>' . esc_html(PricingMoney::format((int) $row['issued_unpaid_minor'], $row['currency'])) . '</td><td>' . esc_html(PricingMoney::format((int) $row['recorded_net_payments_minor'], $row['currency'])) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
            echo '<p class="description">Occurrence-date earned compensation is never subtracted from payment-date paid amounts, and currencies are never combined.</p>';
        }
        echo '</section>';

        $expenses = $overview['fees_and_expenses'];
        echo '<section class="dzn-finance-settings-section" id="finance-management-expenses"><h3>Fees and recorded operating expenses · ' . esc_html((string) $period['label']) . ' ' . $stateBadge((string) $expenses['state']) . '</h3><p class="description">' . esc_html((string) $expenses['detail']) . '</p>';
        if ($expenses['state'] === 'available') {
            if ($expenses['pending_fee_payments'] !== null) {
                echo '<p class="dzn-finance-muted">Recorded payment source links awaiting fee evidence (pending fee state; all-time, not limited to the selected month): ' . esc_html(number_format_i18n((int) $expenses['pending_fee_payments'])) . '. A pending fee is not estimated here.</p>';
            }
            if ($expenses['rows']) {
                echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Recorded category</th><th>Recorded expense</th><th>Entries</th></tr></thead><tbody>';
                foreach ($expenses['rows'] as $row) {
                    echo '<tr><td>' . esc_html($row['currency']) . '</td><td>' . esc_html($row['category']) . ($row['is_payment_fees'] ? ' <span class="dzn-finance-pill">Payment fees</span>' : '') . '</td><td>' . esc_html(PricingMoney::format((int) $row['amount_minor'], $row['currency'])) . '</td><td>' . esc_html(number_format_i18n((int) $row['row_count'])) . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="dzn-finance-muted">No recorded cashbook expense transactions for this month.</p>';
            }
        }
        echo '</section>';

        $monthly = $overview['monthly_performance'];
        echo '<section class="dzn-finance-settings-section" id="finance-management-monthly"><h3>Monthly performance ' . $stateBadge((string) $monthly['state']) . '</h3><p class="description">' . esc_html((string) $monthly['detail']) . '</p>';
        if ($monthly['state'] === 'available') {
            echo '<div class="dzn-finance-cards"><div class="dzn-finance-card"><span>Students with online Stripe receipts</span><strong>' . esc_html(number_format_i18n((int) $monthly['students_paid'])) . '</strong><small>' . esc_html((string) $monthly['period_label']) . ' · ' . esc_html((string) $monthly['timezone']) . '</small></div></div>';
            echo '<p class="description">Student receipts in this monthly activity are online Stripe evidence only; recorded offline/manual student receipts are included in Tuition collected above.</p>';
            if ($monthly['student_receipts']) {
                echo '<h4>Online Stripe student receipts and refunds by currency</h4><table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Gross</th><th>Refunds</th><th>Net</th></tr></thead><tbody>';
                foreach ($monthly['student_receipts'] as $row) {
                    $currency = (string) ($row['currency'] ?? '');
                    echo '<tr><td>' . esc_html($currency) . '</td><td>' . esc_html(PricingMoney::format((int) ($row['gross_minor'] ?? 0), $currency)) . '</td><td>' . esc_html(PricingMoney::format((int) ($row['refunds_minor'] ?? 0), $currency)) . '</td><td>' . esc_html(PricingMoney::format((int) ($row['net_minor'] ?? 0), $currency)) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
            if ($monthly['teacher_payments_available']) {
                if ($monthly['teacher_payments']) {
                    echo '<h4>Teacher payments by currency · payment date basis</h4><table class="widefat striped dzn-finance-table"><thead><tr><th>Currency</th><th>Recorded net payments</th><th>Teachers paid</th></tr></thead><tbody>';
                    foreach ($monthly['teacher_payments'] as $row) {
                        $currency = (string) ($row['currency'] ?? '');
                        echo '<tr><td>' . esc_html($currency) . '</td><td>' . esc_html(PricingMoney::format((int) ($row['amount_minor'] ?? 0), $currency)) . '</td><td>' . esc_html(number_format_i18n((int) ($row['teachers'] ?? 0))) . '</td></tr>';
                    }
                    echo '</tbody></table>';
                } else {
                    echo '<p class="dzn-finance-muted">No recorded teacher statement payments this month.</p>';
                }
            } else {
                echo '<p class="dzn-finance-muted">Teacher payments are not available for this month.</p>';
            }
        }
        echo '</section>';

        $earned = $overview['earned_revenue'];
        $prepaid = $overview['prepaid_tuition'];
        $profit = $overview['projections']['profitability'];
        echo '<section class="dzn-finance-settings-section" id="finance-management-unavailable"><h3>Unavailable accounting distinctions ' . $stateBadge('unavailable') . '</h3>';
        foreach (array('Earned revenue' => $earned, 'Prepaid tuition for undelivered classes' => $prepaid, 'Profitability' => $profit) as $label => $item) {
            echo '<h4>' . esc_html($label) . '</h4><p class="dzn-finance-muted">' . esc_html((string) $item['detail']) . '</p>';
        }
        echo '</section>';

        $reconciliation = $overview['reconciliation'];
        $finance = $reconciliation['finance'];
        $cash = $reconciliation['cashbook'];
        echo '<section class="dzn-finance-settings-section" id="finance-management-reconciliation"><h3>Reconciliation status ' . $stateBadge((string) $reconciliation['state']) . '</h3><p class="description">' . esc_html((string) $reconciliation['detail']) . '</p>';
        echo '<h4>Finance exceptions and reconciliation runs ' . $stateBadge((string) $finance['state']) . '</h4><p class="description">' . esc_html((string) $finance['detail']) . '</p>';
        if ($finance['state'] === 'available') {
            if ($finance['open_exceptions']) {
                echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Open exception reason</th><th>Severity</th><th>Count</th></tr></thead><tbody>';
                foreach ($finance['open_exceptions'] as $row) {
                    echo '<tr><td><code>' . esc_html((string) $row['reason_code']) . '</code></td><td>' . esc_html((string) $row['severity']) . '</td><td>' . esc_html(number_format_i18n((int) $row['count'])) . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="dzn-finance-muted">No open finance exceptions are recorded.</p>';
            }
            $run = $finance['latest_run'];
            if ($run === null || (isset($run['state']) && $run['state'] === 'no_run_recorded')) {
                echo '<p class="dzn-finance-muted">No finance reconciliation run has been recorded.</p>';
            } else {
                echo '<p><strong>Latest reconciliation run:</strong> ' . esc_html((string) ($run['reference_code'] ?? ('#' . (int) $run['id']))) . ' · state <code>' . esc_html((string) $run['state']) . '</code>' . (!empty($run['failure_reason_code']) ? ' · failure <code>' . esc_html((string) $run['failure_reason_code']) . '</code>' : '') . ' · lines ' . esc_html(number_format_i18n((int) $run['line_count'])) . ' · matched ' . esc_html(number_format_i18n((int) $run['matched_count'])) . ' · mismatches ' . esc_html(number_format_i18n((int) $run['mismatch_count'])) . ' · unresolved ' . esc_html(number_format_i18n((int) $run['unresolved_count'])) . ' · ' . esc_html((string) $run['created_at']) . ' UTC</p>';
            }
        }
        echo '<h4>Cashbook reconciliation ' . $stateBadge((string) $cash['state']) . '</h4><p class="description">' . esc_html((string) $cash['detail']) . '</p>';
        if ($cash['state'] === 'available') {
            if ($cash['accounts']) {
                echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Account</th><th>Currency</th><th>Current recorded balance</th><th>Latest statement date</th><th>Statement balance</th><th>Difference</th><th>Status</th></tr></thead><tbody>';
                foreach ($cash['accounts'] as $row) {
                    $currency = (string) $row['currency'];
                    $status = array(
                        'never_reconciled' => 'Never reconciled',
                        'reported_without_difference' => 'Reconciliation recorded without a difference value',
                        'reconciled_no_difference' => 'Reconciled · no difference',
                        'statement_difference' => 'Statement difference recorded',
                    )[(string) $row['reconciliation_state']] ?? (string) $row['reconciliation_state'];
                    echo '<tr><td>' . esc_html((string) $row['label']) . '</td><td>' . esc_html($currency) . '</td><td>' . esc_html(PricingMoney::format((int) $row['recorded_balance_minor'], $currency)) . '</td><td>' . esc_html((string) ($row['latest_as_of_date'] ?? '—')) . '</td><td>' . ($row['statement_balance_minor'] !== null ? esc_html(PricingMoney::format((int) $row['statement_balance_minor'], $currency)) : '—') . '</td><td>' . ($row['difference_minor'] !== null ? esc_html(PricingMoney::format((int) $row['difference_minor'], $currency)) : '—') . '</td><td>' . esc_html($status) . '</td></tr>';
                }
                echo '</tbody></table>';
            } else {
                echo '<p class="dzn-finance-muted">No active cashbook accounts are recorded.</p>';
            }
        }
        echo '</section>';
        echo '</div>';
    }

    private static function managementStateLabel(string $state): string {
        return array(
            'available' => 'Available',
            'restricted' => 'Restricted — capability required',
            'unavailable' => 'Unavailable — not recorded',
            'read_failed' => 'Unavailable — read failed',
            'degraded' => 'Degraded — read failed',
            'limited' => 'Limited — unavailable distinctions',
            'ok' => 'All sources read',
        )[$state] ?? $state;
    }

    private static function renderSettings(FinanceAdminReadService $read): void {
        $financeView = current_user_can('dzn_view_finance_authority');
        $pricingAuthority = current_user_can(RegionalPricingService::MANAGE_CAPABILITY);
        $teacherAuthority = $financeView || current_user_can(FinanceSettingsService::MANAGE_TEACHER_RATE_CAPABILITY);
        $policyAuthority = $financeView || current_user_can('dzn_manage_finance_policies');
        if (!$financeView && !$pricingAuthority && !$teacherAuthority && !$policyAuthority) { self::denied('Finance settings authority is required.'); return; }
        $pricing = new RegionalPricingService();
        $settings = new FinanceSettingsService();
        $regions = array();
        foreach ($pricing->activeAll() as $row) $regions[$row['region_code']] = $row;
        $conflicts = array();
        try { $conflicts = $pricing->conflicts(); } catch (\Throwable) { $conflicts = array(); }
        echo '<nav class="dzn-finance-settings-nav" aria-label="Finance settings"><a href="#regional-pricing">Regional student prices</a><a href="#teacher-rates">Teacher compensation</a><a href="#finance-policies">Finance policies</a></nav>';
        $sharedMode = RegionalPricingRule::INTRO_FREE;
        foreach ($regions as $region) { if ((string)$region['introductory_mode'] === RegionalPricingRule::INTRO_PAID) { $sharedMode = RegionalPricingRule::INTRO_PAID; break; } }
        $effectiveFrom = gmdate('Y-m-d H:i:s');
        echo '<section class="dzn-finance-settings-section" id="regional-pricing"><h2>Regional student prices</h2><p>Set one standard lesson price for each currency region and choose whether introductory lessons are free or paid. Changes apply from the effective date; existing offers and payments keep their recorded amounts.</p>';
        if ($conflicts) {
            echo '<div class="notice notice-warning"><p><strong>Existing course prices need explicit resolution.</strong> Choose one amount in the affected row; existing offers keep their original price snapshot.</p><ul>';
            foreach ($conflicts as $conflict) echo '<li><strong>' . esc_html((string) $conflict['region_code']) . '</strong> · ' . esc_html((string) $conflict['kind']) . ' · ' . esc_html(implode(', ', array_map(static fn($amount) => PricingMoney::format((int) $amount, (string) $conflict['currency']), $conflict['amounts']))) . '</li>';
            echo '</ul></div>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="regional-pricing-form" onsubmit="return confirm(\'Save this whole regional pricing configuration? Every listed region is validated first. Historical offers keep their original price.\')">';
        echo '<input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="save_regional_pricing_bundle"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
        wp_nonce_field('dzn_finance_settings');
        echo '<div class="dzn-finance-inline-form"><fieldset><legend>Introductory lesson mode</legend><label class="dzn-finance-checkbox"><input type="radio" name="introductory_mode" value="free"' . checked($sharedMode, RegionalPricingRule::INTRO_FREE, false) . '> Free — no charge</label><label class="dzn-finance-checkbox"><input type="radio" name="introductory_mode" value="paid"' . checked($sharedMode, RegionalPricingRule::INTRO_PAID, false) . '> Paid</label></fieldset>';
        echo '<label>Effective from (UTC)<input type="text" name="effective_from" value="' . esc_attr($effectiveFrom) . '" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}" required></label></div>';
        echo '<p class="description">Free means the existing introductory booking, teacher acceptance, Calendar and Meet workflow runs without a charge. Paid reveals a price field for each region. This setting does not disable introductory lesson availability, and it is separate from whether an introductory lesson is payable to the Teacher.</p>';
        echo '<table class="widefat striped dzn-finance-table dzn-finance-pricing-table"><thead><tr><th>Country / region</th><th>Currency</th><th>Standard course price</th><th class="dzn-finance-intro-price">Introductory price <small>(paid mode)</small></th><th>Current</th></tr></thead><tbody>';
        foreach (RegionalPricingRule::REGIONS as $code => $currency) {
            $active = $regions[$code] ?? null;
            $label = RegionalPricingRule::REGION_LABELS[$code] ?? array('fa' => $code, 'en' => $code);
            $mode = $active['introductory_mode'] ?? $sharedMode;
            // A region with no saved price starts from the suggested AUD-equivalent amount so the
            // operator reviews a real value instead of an empty box. Nothing is charged until the
            // form is submitted.
            $suggested = $active ? null : RegionalPricingRule::suggestedStandardAmountMinor($currency);
            echo '<tr><td><strong>' . esc_html($label['en']) . '</strong><br><small>' . esc_html($code) . '</small></td><td>' . esc_html($currency) . '</td>';
            echo '<td><input class="dzn-finance-price-input" name="regions[' . esc_attr($code) . '][standard_price]" inputmode="decimal" value="' . esc_attr($active ? PricingMoney::fromMinor((int)$active['standard_amount_minor'], $currency) : PricingMoney::fromMinor((int)$suggested, $currency)) . '" placeholder="40.00"></td>';
            echo '<td class="dzn-finance-intro-price"><input class="dzn-finance-price-input" name="regions[' . esc_attr($code) . '][introductory_price]" inputmode="decimal" value="' . esc_attr($mode === RegionalPricingRule::INTRO_PAID && $active && $active['introductory_amount_minor'] !== null ? PricingMoney::fromMinor((int)$active['introductory_amount_minor'], $currency) : '') . '" placeholder="0.00"></td>';
            echo '<td><small>' . ($active ? esc_html(PricingMoney::format((int)$active['standard_amount_minor'], $currency)) . ' · ' . esc_html(RegionalPricingRule::introLabel((string)$active['introductory_mode'], $active['introductory_amount_minor'] === null ? null : (int)$active['introductory_amount_minor'], $currency)) . '<br>since ' . esc_html((string)$active['effective_from']) : 'Not configured · suggested ' . esc_html(PricingMoney::format((int)$suggested, $currency))) . '</small></td></tr>';
        }
        echo '</tbody></table>';
        echo '<div class="dzn-finance-preview-card" id="dzn-finance-pricing-preview"><strong>Preview</strong><p>Edit a row to preview what will take effect. No value is saved until the form is submitted.</p></div>';
        echo '<p><button class="button button-primary">Save regional pricing</button></p></form>';
        echo '<script>(function(){var form=document.getElementById("regional-pricing-form");if(!form)return;var table=form.querySelector(".dzn-finance-pricing-table"),preview=document.getElementById("dzn-finance-pricing-preview");if(!table||!preview)return;function render(){var paid=form.querySelector("[name=introductory_mode]:checked")&&form.querySelector("[name=introductory_mode]:checked").value==="paid";table.classList.toggle("dzn-finance-pricing-paid",paid);form.classList.toggle("dzn-finance-pricing-paid",paid);var rows=[];table.querySelectorAll("tbody tr").forEach(function(tr){var cells=tr.querySelectorAll("td"),std=cells[2]?cells[2].querySelector("input"):null,intro=cells[3]?cells[3].querySelector("input"):null;if(!std||std.value.trim()==="")return;rows.push((cells[0]?cells[0].innerText.trim():"Region")+" · "+(cells[1]?cells[1].innerText.trim():"")+" · standard "+std.value+(paid&&intro&&intro.value.trim()!==""?" · introductory "+intro.value:" · introductory free"));});preview.innerHTML="<strong>Preview</strong><p>"+(rows.length?rows.join("<br>"):"No region has a standard price yet.")+"</p>";}form.addEventListener("input",render);form.addEventListener("change",render);render();})();</script></section>';

        self::renderSellableCourses();
        // Regional student pricing is a catalogue concern, but Teacher pay, policy history and
        // golden-hour rules are finance facts. A catalogue-only operator must never see them.
        if (!$teacherAuthority && !$policyAuthority) {
            echo '<section class="dzn-finance-settings-section" id="finance-authority-required"><h2>Teacher compensation and finance policies</h2><p>Teacher compensation, finance policies, introductory payability and golden-hour settings require finance view authority.</p></section>';
            return;
        }
        if ($teacherAuthority) self::renderTeacherSettings($read, $settings);
        if ($policyAuthority) self::renderPolicySettings();
    }

    /** Read-only course products previously shown on the Student pricing route. */
    private static function renderSellableCourses(): void {
        if (!current_user_can('dzn_manage_commercial_catalogue')) return;
        $commercial = new CommercialAuthorityRepository();
        $courses = new CourseRepository();
        echo '<details class="dzn-finance-settings-section" id="student-pricing-products"><summary><strong>Courses using regional prices</strong></summary>';
        echo '<p>One regional rule prices every standard course. Existing offers keep their recorded price.</p><div class="dzn-finance-table-scroll"><table class="widefat"><thead><tr><th>Course</th><th>Current regional prices</th></tr></thead><tbody>';
        $products = $commercial->products();
        foreach ($products as $product) {
            $course = $courses->find((int)$product->course_id);
            echo '<tr><td>' . esc_html((string)($course->name_en ?? $course->name_fa ?? $product->name_fa)) . '</td><td>';
            $shown = false;
            foreach ($commercial->pricesForProduct((int)$product->id) as $price) {
                if ((int)($price->active_slot ?? 0) !== 1) continue;
                $shown = true;
                echo esc_html((string)$price->region_code . ' · ' . PricingMoney::format((int)$price->amount_minor, (string)$price->currency)) . '<br>';
            }
            if (!$shown) echo 'No active regional price';
            echo '</td></tr>';
        }
        if (!$products) echo '<tr><td colspan="2">No standard courses have been offered yet.</td></tr>';
        echo '</tbody></table></div></details>';
    }

    private static function renderTeacherSettings(FinanceAdminReadService $read, FinanceSettingsService $settings): void {
        $global = $settings->globalTeacherRate();
        $teachers = $read->activeTeachers();
        $selectedTeacher = absint($_GET['teacher_id'] ?? 0);
        if ($selectedTeacher < 1 && $teachers) $selectedTeacher = (int) $teachers[0]->id;
        $overrides = $settings->overrides();
        $introPayability = array('set' => false, 'value' => null, 'version' => null);
        try { $introPayability = (new FinancePolicyService())->resolve('INTRO_PAYABILITY_POLICY', gmdate('Y-m-d H:i:s')); } catch (\Throwable) { $introPayability = array('set' => false, 'value' => null, 'version' => null); }
        echo '<section class="dzn-finance-settings-section" id="teacher-rates"><h2>Teacher compensation</h2><p>Teacher pay is separate from student prices and is always denominated in <strong>Iranian toman (TOM)</strong>. The global default applies to Teachers without an explicit rate. A teacher-specific rate overrides it from its effective date. Course-specific overrides, audit evidence and completed lesson snapshots are preserved in the existing rate authority.</p>';
        if (current_user_can(FinanceSettingsService::MANAGE_TEACHER_RATE_CAPABILITY)) {
            echo '<div class="dzn-finance-split"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-region-card" onsubmit="return confirm(\'Save the global teacher-rate default? Eligible Teachers will receive a new effective rate version.\')"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="save_global_teacher_rate">';
            wp_nonce_field('dzn_finance_settings');
            echo '<h3>Global default</h3><p><label>Amount per session (Toman)<input name="teacher_global_amount" inputmode="numeric" required value="' . esc_attr($global ? $global['display'] : '') . '" placeholder="450000"></label></p><p><label>Effective from (UTC)<input type="text" name="teacher_global_effective_from" value="' . esc_attr($global['effective_from'] ?? gmdate('Y-m-d H:i:s')) . '" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}"></label></p><p><label><input type="checkbox" name="apply_to_teachers" value="1" checked> Apply to active Teachers without an explicit override</label></p><button class="button button-primary">Save global default</button>';
            if ($global) echo '<p><small>Current default: ' . esc_html($global['display']) . ' Toman · applied to ' . esc_html((string) $global['applied_teachers']) . ' Teacher(s).</small></p>';
            if ($global && $global['errors']) { echo '<div class="notice notice-warning inline"><p>Some Teachers were not updated because their rate timeline or snapshots require review.</p><ul>'; foreach ($global['errors'] as $failure) echo '<li>Teacher #' . esc_html((string) ($failure['teacher_id'] ?? '')) . ': ' . esc_html((string) ($failure['reason'] ?? 'review required')) . '</li>'; echo '</ul></div>'; }
            echo '</form>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-region-card" onsubmit="return confirm(\'Record this teacher-specific rate override? It will take precedence over the global default from its effective date.\')"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="save_teacher_rate">';
            wp_nonce_field('dzn_finance_settings');
            echo '<h3>Teacher-specific rate</h3><p><label>Teacher<select name="teacher_id">';
            foreach ($teachers as $teacher) echo '<option value="' . (int) $teacher->id . '"' . selected($selectedTeacher, (int) $teacher->id, false) . '>' . esc_html((string) $teacher->display_name) . '</option>';
            echo '</select></label></p><p><label>Amount per session (Toman)<input name="teacher_amount" inputmode="numeric" required placeholder="500000"></label></p><p><label>Effective from (UTC)<input type="text" name="teacher_effective_from" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}"></label></p><p><label>Evidence reference<input name="rate_evidence_reference" required placeholder="Agreement or signed rate record"></label></p><button class="button">Record teacher rate</button><p class="description">A Teacher-specific rate is marked as an override; the global default will not replace it.</p>';
            echo '<details class="dzn-finance-subsection"><summary>Advanced · course-specific override</summary><p><label>Scope<select name="scope_kind"><option value="teacher">All courses for this Teacher</option><option value="teacher_course">One Course</option></select></label></p><p><label>Course (only for one-course scope)<select name="course_scope_id"><option value="0">—</option>';
            foreach ($read->activeCourses() as $course) echo '<option value="' . (int) $course->id . '">' . esc_html((string) $course->name) . '</option>';
            echo '</select></label></p><p class="description">Course-specific rates keep their existing precedence and audit trail. They are not rewritten by this form.</p></details></form></div>';
        } else {
            echo '<p class="description">Teacher rate management requires teacher-rate authority.</p>';
        }
        if ($selectedTeacher > 0) {
            $teacherName = self::teacherName($teachers, $selectedTeacher);
            echo '<h3>Current rate and timeline · ' . esc_html($teacherName) . '</h3>';
            try {
                $timeline = (new TeacherRateReadService())->timeline($selectedTeacher);
                $active = null;
                foreach ($timeline['rates'] as $rate) if ((string)$rate['status'] === 'active') { $active = $rate; break; }
                if ($active) echo '<p><strong>Current:</strong> ' . esc_html(PricingMoney::format((int)$active['amount_minor'], (string)$active['currency'])) . ' per session · version ' . (int)$active['rate_version'] . ' · effective ' . esc_html((string)$active['effective_from']) . '</p>';
                echo '<table class="widefat striped"><thead><tr><th>Version</th><th>Scope</th><th>Source</th><th>Effective from</th><th>Effective until</th><th>Status</th><th>Amount</th><th>Currency</th></tr></thead><tbody>';
                if (!$timeline['rates']) echo '<tr><td colspan="8">No effective-dated rate recorded.</td></tr>';
                foreach ($timeline['rates'] as $rate) {
                    $source = ($rate['rate_origin'] ?? null) === 'global_inherited' ? 'Global default' : (($rate['rate_origin'] ?? null) === 'explicit' ? 'Explicit' : 'Unknown / legacy');
                    echo '<tr><td>' . esc_html((string) $rate['rate_version']) . '</td><td>' . esc_html((string) $rate['scope_kind'] . ((int) $rate['course_scope_id'] > 0 ? ' · #' . (int) $rate['course_scope_id'] : '')) . '</td><td>' . esc_html($source) . '</td><td>' . esc_html((string) $rate['effective_from']) . '</td><td>' . esc_html((string) ($rate['effective_until'] ?? '—')) . '</td><td>' . esc_html((string) $rate['status']) . '</td><td>' . esc_html(PricingMoney::format((int) $rate['amount_minor'], (string) $rate['currency'])) . '</td><td>' . esc_html((string) $rate['currency']) . '</td></tr>';
                }
                echo '</tbody></table>';
            } catch (\Throwable) { echo '<p class="description">Rate history is unavailable for this Teacher.</p>'; }
            if (in_array($selectedTeacher, $overrides, true) && current_user_can(FinanceSettingsService::MANAGE_TEACHER_RATE_CAPABILITY)) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Resume the global teacher-rate default for this Teacher? A new effective rate version will be recorded.\')"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="resume_global_teacher_rate"><input type="hidden" name="teacher_id" value="' . $selectedTeacher . '">';
                wp_nonce_field('dzn_finance_settings');
                echo '<button class="button">Resume global default from now</button></form>';
            }
        }
        self::renderRemunerationAgreements($read, $selectedTeacher, $teachers);
        echo '<section class="dzn-finance-subsection" id="intro-payability"><h3>Teacher payability for introductory lessons</h3><p>This controls whether an introductory lesson is compensable to the Teacher. It is separate from whether a Student is charged for an introductory lesson; changing either setting never changes the other.</p>';
        if (current_user_can('dzn_manage_finance_policies')) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Record a new introductory-lesson teacher-payability policy? Existing snapshots are not rewritten.\')"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="save_intro_payability"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            wp_nonce_field('dzn_finance_settings');
            echo '<label class="dzn-finance-checkbox"><input type="checkbox" name="intro_payability" value="1"' . checked((string)($introPayability['value'] ?? '') === 'payable', true, false) . '> Introductory lessons are payable to the Teacher</label>';
            echo '<p class="description">Current policy: ' . esc_html($introPayability['set'] ? (string)$introPayability['value'] : 'Unset') . ' · version ' . esc_html($introPayability['version'] === null ? '—' : (string)$introPayability['version']) . '. Student introductory pricing is configured only in Regional pricing above.</p><button class="button">Save payability policy</button></form>';
        } else {
            echo '<p class="description">Introductory teacher payability requires finance-policy authority. Current: ' . esc_html($introPayability['set'] ? (string)$introPayability['value'] : 'Unset') . '.</p>';
        }
        echo '</section>';
        self::renderGoldenHourSettings($global);
        echo '</section>';
    }

    /**
     * ORP-FIN-016 / ORP-REM-058: Student+Teacher (+Course) remuneration agreements.
     *
     * A recorded agreement is scoped to one Student and one Teacher (optionally one Course) and can
     * set an agreed base rate and/or suppress or override the golden-hour bonus for matching future
     * Lessons only. It is never a teacher-wide exclusion, and a saved/closed/withdrawn agreement never
     * rewrites a historical snapshot, golden detail or paid statement.
     */
    private static function renderRemunerationAgreements(FinanceAdminReadService $read, int $selectedTeacher, array $teachers): void {
        $canManage = current_user_can(FinanceSettingsService::MANAGE_TEACHER_RATE_CAPABILITY);
        $currency = FinanceSettingsService::TEACHER_CURRENCY;
        $students = array();
        try { $students = $read->activeStudents(); } catch (\Throwable) { $students = array(); }
        $courses = array();
        try { $courses = $read->activeCourses(); } catch (\Throwable) { $courses = array(); }
        echo '<section class="dzn-finance-subsection" id="remuneration-agreements"><h3>Student–Teacher remuneration agreements</h3>';
        echo '<p>Record an effective-dated agreement for one exact <strong>Student and Teacher</strong> (optionally one Course). It may set an agreed base rate and/or suppress or override the golden-hour bonus for that Student’s Lessons with that Teacher only; a teacher-wide exclusion is never allowed. Agreements apply to matching future Lessons and never rewrite a historical snapshot, golden-hour detail or issued or paid statement. History is append-only and every change is audited.</p>';
        if ($canManage) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-region-card" onsubmit="return confirm(\'Record this effective-dated Student–Teacher remuneration agreement? Existing snapshots and paid statements are not rewritten.\')">';
            echo '<input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="save_remuneration_agreement"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            wp_nonce_field('dzn_finance_settings');
            echo '<p><label>Student<select name="student_id" required>';
            foreach ($students as $student) echo '<option value="' . (int) $student->id . '">' . esc_html((string) $student->display_name . ((string) ($student->reference_code ?? '') !== '' ? ' · ' . (string) $student->reference_code : '')) . '</option>';
            echo '</select></label></p><p><label>Teacher<select name="teacher_id" required>';
            foreach ($teachers as $teacher) echo '<option value="' . (int) $teacher->id . '"' . selected($selectedTeacher, (int) $teacher->id, false) . '>' . esc_html((string) $teacher->display_name) . '</option>';
            echo '</select></label></p><p><label>Scope<select name="scope_kind"><option value="student_teacher">This Student and Teacher · all courses</option><option value="student_teacher_course">This Student, Teacher and one Course</option></select></label></p>';
            echo '<p><label>Course (only for one-course scope)<select name="course_scope_id"><option value="0">—</option>';
            foreach ($courses as $course) echo '<option value="' . (int) $course->id . '">' . esc_html((string) $course->name) . '</option>';
            echo '</select></label></p><p><label>Agreed base rate per session (Toman, optional)<input name="base_rate_amount" inputmode="numeric" placeholder="Leave blank to keep the canonical teacher rate"></label></p>';
            echo '<p><label>Golden-hour treatment<select name="golden_hour_treatment"><option value="inherit">Use the global golden-hour policy</option><option value="suppress">Suppress golden-hour bonus for this scope</option><option value="override">Override golden-hour bonus percentage for this scope</option></select></label></p>';
            echo '<p><label>Golden-hour override percentage (only for override)<input type="number" name="golden_hour_percentage" min="0" max="100" step="0.01" placeholder="0 to 100"></label></p>';
            echo '<p><label>Effective from (UTC)<input type="text" name="agreement_effective_from" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}" required></label></p>';
            echo '<p><label>Agreement evidence reference<input name="agreement_evidence_reference" required placeholder="Signed agreement or owner instruction reference"></label></p>';
            echo '<button class="button">Record remuneration agreement</button><p class="description">Amounts are recorded in ' . esc_html($currency) . ' minor units; the golden-hour override is stored as exact basis points. A backdated agreement is refused where a committed Lesson snapshot already locked the instant.</p></form>';
        } else {
            echo '<p class="description">Recording or changing a remuneration agreement requires teacher-rate authority.</p>';
        }
        if ($selectedTeacher > 0) {
            try {
                $timeline = (new FinanceRemunerationAgreementService())->timeline($selectedTeacher);
                $studentNames = array();
                foreach ($students as $student) $studentNames[(int) $student->id] = (string) $student->display_name;
                echo '<h4>Agreement history · ' . esc_html(self::teacherName($teachers, $selectedTeacher)) . '</h4>';
                echo '<table class="widefat striped"><thead><tr><th>Version</th><th>Student</th><th>Scope</th><th>Base rate</th><th>Golden-hour treatment</th><th>Effective from</th><th>Effective until</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
                if (!$timeline['agreements']) echo '<tr><td colspan="9">No Student–Teacher remuneration agreement recorded for this Teacher.</td></tr>';
                foreach ($timeline['agreements'] as $agreement) {
                    $studentLabel = $studentNames[(int) $agreement['student_id']] ?? ('Student #' . (int) $agreement['student_id']);
                    $baseLabel = $agreement['base_rate_amount_minor'] === null ? 'Canonical teacher rate' : PricingMoney::format((int) $agreement['base_rate_amount_minor'], (string) $agreement['base_rate_currency']);
                    $treatment = (string) $agreement['golden_hour_treatment'];
                    if ($treatment === 'suppress') $treatmentLabel = 'Suppress golden-hour bonus';
                    elseif ($treatment === 'override') $treatmentLabel = 'Override to ' . number_format(((int) $agreement['golden_hour_basis_points']) / 100, 2, '.', '') . '%';
                    else $treatmentLabel = 'Inherit global policy';
                    $scopeLabel = (string) $agreement['scope_kind'] === 'student_teacher_course' ? 'Student + Teacher + Course #' . (int) $agreement['course_scope_id'] : 'Student + Teacher (all courses)';
                    echo '<tr><td>' . esc_html((string) $agreement['agreement_version']) . '</td><td>' . esc_html($studentLabel) . ' <small>#' . (int) $agreement['student_id'] . '</small></td><td>' . esc_html($scopeLabel) . '</td><td>' . esc_html($baseLabel) . '</td><td>' . esc_html($treatmentLabel) . '</td><td>' . esc_html((string) $agreement['effective_from']) . '</td><td>' . esc_html((string) ($agreement['effective_until'] ?? '—')) . '</td><td>' . esc_html((string) $agreement['status']) . '</td><td>';
                    if ($canManage && (string) $agreement['status'] === 'active' && $agreement['effective_until'] === null) {
                        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="close_remuneration_agreement"><input type="hidden" name="agreement_id" value="' . (int) $agreement['agreement_id'] . '"><input type="hidden" name="teacher_id" value="' . $selectedTeacher . '"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '"><input name="agreement_effective_until" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}" required size="19">' . wp_nonce_field('dzn_finance_settings', '_wpnonce', true, false) . '<button class="button button-small">Close interval</button></form>';
                    }
                    if ($canManage && (string) $agreement['status'] === 'active') {
                        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" onsubmit="return confirm(\'Withdraw this active remuneration agreement for future resolution? Recorded snapshots and paid statements stay untouched.\')"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="withdraw_remuneration_agreement"><input type="hidden" name="agreement_id" value="' . (int) $agreement['agreement_id'] . '"><input type="hidden" name="teacher_id" value="' . $selectedTeacher . '"><input type="hidden" name="reason_code" value="operator_decision"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">' . wp_nonce_field('dzn_finance_settings', '_wpnonce', true, false) . '<button class="button button-small">Withdraw</button></form>';
                    }
                    echo '</td></tr>';
                }
                echo '</tbody></table>';
            } catch (\Throwable) { echo '<p class="description">Agreement history is unavailable for this Teacher.</p>'; }
        }
        echo '</section>';
    }

    /**
     * Golden-hour teacher pay configuration.
     *
     * The narrow teacher-rate capability is required; the coverage dashboard capability alone can
     * never edit remuneration. A saved version is effective-dated and never rewrites a committed,
     * completed or paid snapshot.
     */
    private static function renderGoldenHourSettings(?array $global): void {
        $canManage = current_user_can(FinanceSettingsService::MANAGE_TEACHER_RATE_CAPABILITY);
        $currency = FinanceSettingsService::TEACHER_CURRENCY;
        $exampleMinor = $global ? (int) $global['amount_minor'] : 0;
        $service = new GoldenHourPolicyService();
        $current = $service->latest(GoldenHourRule::GLOBAL_IRAN_KEY);
        $rules = self::goldenRules($current);
        $history = $service->recordedHistory(GoldenHourRule::GLOBAL_IRAN_KEY);
        $policyTimezone = trim((string) ($current['timezone'] ?? ''));
        if ($policyTimezone === '') $policyTimezone = GoldenHourRule::GLOBAL_IRAN_TIMEZONE;
        // A rules policy has no single rate: preview the real window rates, never row 0 or a mean.
        $ruleRates = array();
        foreach ($rules as $rule) {
            $points = (int) ($rule['bonus_basis_points'] ?? 0);
            if ($points > 0) $ruleRates[$points] = true;
        }
        $ruleRates = array_keys($ruleRates);
        sort($ruleRates, SORT_NUMERIC);
        echo '<section id="golden-hour-pay" class="dzn-finance-golden"><h3>Golden-hour pay bonus · Iran</h3>';
        echo '<p>Configure editable local-time rows in <strong>' . esc_html($policyTimezone) . '</strong>. The time zone is the policy\'s recorded setting and cannot be changed by this form. Each row has weekday(s), a start and finish time, a bonus percentage and an effective date. A row may cross midnight, for example <code>22:00–02:00</code>. Overlaps are refused. A spring-forward window that does not exist pays nothing. The policy applies to otherwise payable lessons only; completed, approved or paid compensation is never rewritten.</p>';
        if (!$canManage) {
            echo '<p class="description">Golden-hour changes require teacher-rate authority. Coverage-dashboard access alone is not sufficient.</p>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-golden-card" onsubmit="return confirm(\'Save these effective-dated Iran golden-hour rules? Committed compensation will not be rewritten.\')">';
            echo '<input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="save_golden_hour_policy"><input type="hidden" name="golden_area" value="' . esc_attr(GoldenHourRule::GLOBAL_IRAN_KEY) . '"><input type="hidden" name="golden_effective_from" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '">';
            wp_nonce_field('dzn_finance_settings');
            echo '<p><label class="dzn-finance-checkbox"><input type="checkbox" name="golden_enabled" value="1"' . checked(!empty($current['enabled']), true, false) . '> Enable the global Iran golden-hour bonus</label></p>';
            echo '<table class="widefat striped dzn-finance-table dzn-finance-golden-table"><thead><tr><th>Days</th><th>Local start</th><th>Local finish</th><th>Bonus %</th><th>Effective from (UTC)</th><th>Action</th></tr></thead><tbody>';
            $weekdayLabels = array(1=>'Mon',2=>'Tue',3=>'Wed',4=>'Thu',5=>'Fri',6=>'Sat',7=>'Sun');
            foreach ($rules as $index => $rule) {
                $selectedDays = array_map('intval', (array)($rule['weekdays'] ?? array()));
                echo '<tr><td class="dzn-finance-golden-days-cell">';
                foreach ($weekdayLabels as $day => $label) echo '<label class="dzn-finance-checkbox"><input type="checkbox" name="golden_rules[' . $index . '][weekdays][]" value="' . $day . '"' . checked(in_array($day, $selectedDays, true), true, false) . '> ' . esc_html($label) . '</label>';
                echo '</td><td><input name="golden_rules[' . $index . '][start]" value="' . esc_attr((string)$rule['start']) . '" pattern="[0-2][0-9]:[0-5][0-9]" placeholder="22:00" required></td>';
                echo '<td><input name="golden_rules[' . $index . '][end]" value="' . esc_attr((string)$rule['end']) . '" pattern="([0-2][0-9]:[0-5][0-9]|24:00)" placeholder="02:00" required></td>';
                echo '<td><input type="number" name="golden_rules[' . $index . '][bonus_percentage]" min="0" max="100" step="0.01" value="' . esc_attr(number_format(((int)$rule['bonus_basis_points']) / 100, 2, '.', '')) . '" required></td>';
                echo '<td><input name="golden_rules[' . $index . '][effective_from]" value="' . esc_attr((string)($rule['effective_from'] ?? gmdate('Y-m-d H:i:s'))) . '" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}" required></td>';
                echo '<td><button class="button button-small" type="submit" form="retire-golden-' . $index . '" onclick="return confirm(\'Retire this row in a new policy version?\')">Retire</button></td></tr>';
                echo '<tr class="dzn-finance-golden-retire"><td colspan="6"><form id="retire-golden-' . $index . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="retire_golden_hour_rule"><input type="hidden" name="golden_rule_index" value="' . $index . '">' . wp_nonce_field('dzn_finance_settings', '_wpnonce', true, false) . '</form></td></tr>';
            }
            $newIndex = count($rules);
            echo '<tr data-dzn-golden-new-row><td class="dzn-finance-golden-days-cell">';
            foreach ($weekdayLabels as $day => $label) echo '<label class="dzn-finance-checkbox"><input type="checkbox" name="golden_rules[' . $newIndex . '][weekdays][]" value="' . $day . '"> ' . esc_html($label) . '</label>';
            echo '</td><td><input name="golden_rules[' . $newIndex . '][start]" pattern="[0-2][0-9]:[0-5][0-9]" placeholder="06:00"></td><td><input name="golden_rules[' . $newIndex . '][end]" pattern="([0-2][0-9]:[0-5][0-9]|24:00)" placeholder="10:00"></td><td><input type="number" name="golden_rules[' . $newIndex . '][bonus_percentage]" min="0" max="100" step="0.01" placeholder="25"></td><td><input name="golden_rules[' . $newIndex . '][effective_from]" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}"></td><td><span class="description">New row</span></td></tr>';
            echo '</tbody></table>';
            echo '<p class="description">Time zone: <strong>' . esc_html($policyTimezone) . '</strong> (the stored policy setting). Each row’s effective date is honoured; earlier committed lesson details are never rewritten. A blank row is ignored.</p>';
            echo '<p><button class="button button-primary">Save golden-hour rules</button></p></form>';
            if ($rules !== array()) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" onsubmit="return confirm(\'Disable the golden-hour bonus in a new policy version? Previous versions stay recorded and committed compensation is not rewritten.\')"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="disable_golden_hour_policy">' . wp_nonce_field('dzn_finance_settings', '_wpnonce', true, false) . '<button class="button button-link-delete">Disable the golden-hour bonus</button></form>';
            }
            echo '<div class="dzn-finance-split"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-region-card"><h4>Copy a row to selected days</h4><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="copy_golden_hour_rule">';
            wp_nonce_field('dzn_finance_settings');
            echo '<label>Source row<select name="golden_rule_index">';
            foreach ($rules as $index => $rule) echo '<option value="' . $index . '">Row ' . ($index + 1) . ' · ' . implode(',', array_map(static fn($d) => $weekdayLabels[(int)$d] ?? (string)$d, (array)$rule['weekdays'])) . ' · ' . esc_html((string)$rule['start'] . '–' . (string)$rule['end']) . '</option>';
            echo '</select></label><fieldset><legend>Copy to days</legend>';
            foreach ($weekdayLabels as $day => $label) echo '<label class="dzn-finance-checkbox"><input type="checkbox" name="copy_days[]" value="' . $day . '"> ' . esc_html($label) . '</label>';
            echo '</fieldset><button class="button">Copy row</button></form>';
            echo '<div class="dzn-finance-region-card"><h4>Preview</h4>';
            if (count($ruleRates) === 1) {
                echo '<p>' . esc_html(GoldenHourRule::previewText($exampleMinor, $currency, (int) $ruleRates[0], $policyTimezone)) . '</p>';
            } else {
                echo '<p>' . esc_html(GoldenHourRule::previewRangeText($exampleMinor, $currency, $ruleRates, $policyTimezone)) . '</p>';
            }
            echo '<p class="description">The preview uses the global teacher rate. Actual bonuses use each Teacher’s effective snapshotted rate.</p></div></div>';
        }
        if ($history) {
            echo '<details class="dzn-finance-golden-history"><summary>Policy history · Iran (' . count($history) . ' versions)</summary><p class="description">History is append-only. A version’s end is the next version’s start, so nothing here can be edited or removed in place.</p><table class="widefat striped"><thead><tr><th>Version</th><th>Status</th><th>Rules</th><th>Time zone</th><th>Effective from</th><th>Effective until</th><th>Recorded</th></tr></thead><tbody>';
            foreach (array_slice($history, 0, 25) as $version) {
                $until = $version['effective_until'] === null ? 'open' : (string) $version['effective_until'];
                $decodedTimezone = trim((string) ($version['timezone'] ?? ''));
                echo '<tr><td>v' . (int) ($version['setting_version'] ?? 0) . '</td><td>' . esc_html((string) ($version['status'] ?? '')) . '</td><td>' . esc_html(self::goldenRulesText($version)) . '</td><td>' . esc_html($decodedTimezone !== '' ? $decodedTimezone : '—') . '</td><td>' . esc_html((string) ($version['effective_from'] ?? '—')) . '</td><td>' . esc_html($until) . '</td><td>' . esc_html((string) ($version['recorded_at'] ?? '')) . '</td></tr>';
            }
            echo '</tbody></table></details>';
        }
        echo '</section>';
    }

    /** @return list<array<string,mixed>> */
    private static function goldenRules(array $policy): array {
        $rules = array_values((array)($policy['rules'] ?? array()));
        if ($rules !== array()) return $rules;
        if (!empty($policy['rules_configured'])) return array();
        $periods = (array)($policy['periods'] ?? array());
        if ($periods === array()) $periods = array(array('start' => (string)($policy['start'] ?? '16:00'), 'end' => (string)($policy['end'] ?? '21:00')));
        $out = array();
        foreach ($periods as $period) {
            $out[] = array(
                'weekdays' => array_values(array_map('intval', (array)($policy['weekdays'] ?? array(1,2,3,4,5,6,7)))),
                'start' => (string)($period['start'] ?? '16:00'),
                'end' => (string)($period['end'] ?? '21:00'),
                'bonus_basis_points' => (int)($policy['bonus_basis_points'] ?? 0),
                'effective_from' => (string)($policy['effective_from'] ?? GoldenHourRule::DEFAULT_EFFECTIVE_FROM),
            );
        }
        return $out;
    }

    private static function goldenRulesText(array $policy): string {
        $rules = self::goldenRules($policy);
        $labels = array(1=>'Mon',2=>'Tue',3=>'Wed',4=>'Thu',5=>'Fri',6=>'Sat',7=>'Sun');
        $parts = array();
        foreach ($rules as $rule) {
            $days = implode(',', array_map(static fn($d) => $labels[(int)$d] ?? (string)$d, (array)($rule['weekdays'] ?? array())));
            $parts[] = $days . ' ' . (string)$rule['start'] . '–' . (string)$rule['end'] . ' @ ' . number_format(((int)$rule['bonus_basis_points']) / 100, 2, '.', '') . '%';
        }
        return implode(' | ', $parts);
    }

    private static function goldenPeriodsText(array $policy): string {
        $periods = (array) ($policy['periods'] ?? array());
        if ($periods === array()) $periods = array(array('start' => (string) ($policy['start'] ?? ''), 'end' => (string) ($policy['end'] ?? '')));
        $lines = array();
        foreach ($periods as $period) {
            $start = substr((string) ($period['start'] ?? ''), 0, 5);
            $end = substr((string) ($period['end'] ?? ''), 0, 5);
            if ($start !== '' && $end !== '') $lines[] = $start . '–' . $end;
        }
        return implode("\n", $lines);
    }

    private static function goldenHourInput(): array {
        $rules = array();
        $rulesSubmitted = array_key_exists('golden_rules', $_POST);
        foreach ((array)($_POST['golden_rules'] ?? array()) as $row) {
            if (!is_array($row)) continue;
            $days = array_values(array_filter(array_map('absint', (array)($row['weekdays'] ?? array())), static fn(int $day): bool => $day >= 1 && $day <= 7));
            $start = trim((string)($row['start'] ?? ''));
            $end = trim((string)($row['end'] ?? ''));
            $bonus = trim((string)($row['bonus_percentage'] ?? ''));
            $effectiveFrom = trim((string)($row['effective_from'] ?? ''));
            if ($days === array() && $start === '' && $end === '' && $bonus === '') continue;
            if ($days === array() || $start === '' || $end === '' || $bonus === '') throw new \InvalidArgumentException('golden_hour_window_invalid');
            $rules[] = array(
                'weekdays' => $days,
                'start' => $start,
                'end' => $end,
                'bonus_percentage' => $bonus,
                'effective_from' => $effectiveFrom !== '' ? $effectiveFrom : gmdate('Y-m-d H:i:s'),
            );
        }
        if ($rules === array() && !$rulesSubmitted) {
            // Compatibility with a pre-redesign form submission.
            $periods = array();
            $text = (string) ($_POST['golden_periods_text'] ?? '');
            foreach (preg_split('/\r\n|\r|\n/', $text) ?: array() as $line) {
                $line = trim($line);
                if ($line === '') continue;
                if (preg_match('/^(\d{1,2}:\d{2})\s*(?:-|–|—|to)\s*(\d{1,2}:\d{2})$/i', $line, $matches) !== 1) {
                    throw new \InvalidArgumentException('golden_hour_window_invalid');
                }
                $periods[] = array('start' => $matches[1], 'end' => $matches[2]);
            }
            if ($periods === array()) throw new \InvalidArgumentException('golden_hour_period_required');
            $weekdays = isset($_POST['golden_weekdays']) && is_array($_POST['golden_weekdays']) ? array_map('absint', $_POST['golden_weekdays']) : array();
            foreach ($periods as $period) {
                $rules[] = array(
                    'weekdays' => $weekdays,
                    'start' => (string)$period['start'],
                    'end' => (string)$period['end'],
                    'bonus_percentage' => (string)($_POST['golden_bonus_percentage'] ?? ''),
                    'effective_from' => (string)($_POST['golden_effective_from'] ?? gmdate('Y-m-d H:i:s')),
                );
            }
        }
        return array(
            'enabled' => isset($_POST['golden_enabled']) ? '1' : '',
            // The policy zone is recorded state. It is never read from the request body, so this
            // submission cannot move bonus eligibility to another clock.
            'rules' => $rules,
            'effective_from' => (string) ($_POST['golden_effective_from'] ?? gmdate('Y-m-d H:i:s')),
            'effective_until' => (string) ($_POST['golden_effective_until'] ?? ''),
        );
    }

    /** The preview follows the global teacher-rate setting; actual pay uses the teacher's snapshotted rate. */
    private static function goldenHourPreviewScript(): void {
        echo '<script>(function(){var forms=document.querySelectorAll("[data-dzn-golden-form]");forms.forEach(function(form){var pct=form.querySelector("[name=golden_bonus_percentage]"),out=form.querySelector("[data-dzn-golden-preview]");if(!pct||!out)return;var tz=form.getAttribute("data-dzn-golden-timezone")||"Asia/Tehran";var update=function(){var p=Math.max(0,Math.min(100,parseFloat(String(pct.value||"0"))||0)),b=Math.max(0,parseFloat(String(form.getAttribute("data-dzn-example-base")||"0").replace(/,/g,""))||0),c=form.getAttribute("data-dzn-currency")||"";var bonus=b*p/100,total=b+bonus;var f=function(n){return n.toLocaleString(undefined,{minimumFractionDigits:c==="TOM"?0:2,maximumFractionDigits:c==="TOM"?0:2});};out.textContent="A base rate of "+f(b)+" "+c+"/hour becomes "+f(total)+" "+c+"/hour during an eligible window ("+p+"% · "+tz+"). A 60-minute lesson entirely inside a window earns a "+f(bonus)+" "+c+" bonus.";};pct.addEventListener("input",update);update();});})();</script>';
    }

    private static function renderPolicySettings(): void {
        $finance = new FinancePolicyService();
        $commercial = new CommercialPolicyService();
        echo '<section class="dzn-finance-settings-section" id="finance-policies"><h2>Finance policies</h2><p>Existing policy rules are consolidated here. Structural accounting invariants are not configurable. Recording a new version never changes a completed transaction or statement.</p>';
        $financeDescriptions = array(
            'STUDENT_NO_SHOW_COMPENSATION_POLICY' => 'Whether a student no-show remains compensable.',
            'INTERRUPTION_COMPENSATION_POLICY' => 'Whether an interrupted lesson remains compensable.',
            'FINANCE_STATEMENT_TIMEZONE' => 'IANA timezone used to present statement periods.',
        );
        echo '<h3>Compensation and statement policies</h3><table class="widefat striped"><thead><tr><th>Key</th><th>Meaning</th><th>Active value</th><th>Version</th><th>Effective from</th></tr></thead><tbody>';
        if (current_user_can('dzn_view_finance_authority')) {
            foreach (FinanceRule::POLICY_KEYS as $key) {
                if ($key === 'INTRO_PAYABILITY_POLICY') continue; // Dedicated control in Teacher compensation above.
                $state = $finance->policyState($key);
                if ($state['state'] === 'conflict') {
                    // Two versions are recorded active, so no single version is in force. Never pick one:
                    // show the diagnosis and let an operator withdraw the duplicate (history is kept).
                    echo '<tr class="dzn-finance-policy-conflict"><td><code>' . esc_html($key) . '</code></td><td>' . esc_html($financeDescriptions[$key] ?? '') . '</td><td colspan="3"><strong>Policy data conflict.</strong> Versions ' . esc_html(implode(', ', array_map('strval', $state['active_versions']))) . ' are all recorded as active, so no single version is in force. Withdraw the duplicate version before recording a new one; recorded history is preserved.</td></tr>';
                    continue;
                }
                $active = $state['state'] === 'active' ? $state : null;
                echo '<tr><td><code>' . esc_html($key) . '</code></td><td>' . esc_html($financeDescriptions[$key] ?? '') . '</td><td>' . esc_html($active ? (string) $active['value'] : 'Unset') . '</td><td>' . esc_html($active ? (string) $active['version'] : '—') . '</td><td>' . esc_html($active ? (string) $active['effective_from'] : '—') . '</td></tr>';
            }
        } else {
            echo '<tr><td colspan="5">Finance policy history requires finance view authority.</td></tr>';
        }
        echo '</tbody></table>';
        if (current_user_can('dzn_manage_finance_policies')) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" onsubmit="return confirm(\'Record a new finance policy version? Existing transactions and statements are not rewritten.\')"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="save_finance_policy"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            wp_nonce_field('dzn_finance_settings');
            echo '<label>Policy<select name="policy_key">';
            foreach (FinanceRule::POLICY_KEYS as $key) if ($key !== 'INTRO_PAYABILITY_POLICY') echo '<option value="' . esc_attr($key) . '">' . esc_html($key) . '</option>';
            echo '</select></label><label>Value<input name="policy_value" required></label><label>Value type<select name="value_type"><option value="policy_reference">Policy reference</option><option value="timezone">IANA timezone</option></select></label><label>Effective from UTC<input name="effective_from" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}"></label><button class="button">Record policy version</button></form>';
        }
        $commercialDescriptions = array(
            'INTRO_BOOKING_HORIZON' => 'How far ahead an introductory booking may be requested.',
            'MANUAL_RENEWAL_SLOT_GUARANTEE_WEEKS' => 'How long a renewal slot is held before collection.',
            'AUTOMATIC_RENEWAL_CHARGE_LEAD_TIME' => 'Lead time before an automatic renewal collection attempt.',
            'PAYMENT_RECOVERY_POLICY' => 'Reference policy for payment recovery and lapse handling.',
            'INSTALMENT_DUE_DATE_POLICY' => 'Second-instalment deadline. Approved value: 1 week or 604800 seconds (168 hours before Lesson 7); unset means no deadline.',
        );
        echo '<h3>Commercial timing and settlement policies</h3><table class="widefat striped"><thead><tr><th>Key</th><th>Meaning</th><th>Active value</th><th>Version</th></tr></thead><tbody>';
        foreach (CommercialRule::POLICY_KEYS as $key) {
            if ($key === 'INTRO_BOOKING_HORIZON') continue;
            try { $current = current_user_can('dzn_view_commercial_authority') ? $commercial->current($key) : array('set' => false, 'value' => null, 'version' => null); } catch (\Throwable) { $current = array('set' => false, 'value' => null, 'version' => null); }
            echo '<tr><td><code>' . esc_html($key) . '</code></td><td>' . esc_html($commercialDescriptions[$key] ?? '') . '</td><td>' . esc_html($current['set'] ? (string) $current['value'] : 'Unset') . '</td><td>' . esc_html($current['version'] === null ? '—' : (string) $current['version']) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<p class="description"><strong>Booking horizon</strong> has moved to <a href="' . esc_url(admin_url('admin.php?page=dzn-policies') . '#booking-horizon') . '">Settings → Policies</a> because it is an academy scheduling rule, not a Finance rule.</p>';
        if (current_user_can('dzn_manage_commercial_policies')) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-finance-inline-form" onsubmit="return confirm(\'Record a new commercial policy version? Existing purchases and payments are not rewritten.\')"><input type="hidden" name="action" value="dzn_finance_settings"><input type="hidden" name="finance_operation" value="save_commercial_policy">';
            wp_nonce_field('dzn_finance_settings');
            echo '<label>Policy<select name="policy_key">';
            foreach (CommercialRule::POLICY_KEYS as $key) if ($key !== 'INTRO_BOOKING_HORIZON') echo '<option value="' . esc_attr($key) . '">' . esc_html($key) . '</option>';
            echo '</select></label><label>Value<input name="policy_value" required></label><label>Value type<select name="value_type"><option value="weeks">Weeks</option><option value="duration">Duration seconds</option><option value="policy_reference">Policy reference</option></select></label><button class="button">Record policy version</button></form>';
        }
        echo '<p class="description">Payment timing, refund review, cancellation and settlement rules remain enforced by their existing services. This page exposes their recorded configuration, not a second rule engine.</p></section>';
    }

    private static function saveFinancePolicy(): void {
        if (!current_user_can('dzn_manage_finance_policies')) throw new \RuntimeException('Unauthorized');
        $key = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', (string) ($_POST['policy_key'] ?? '')) ?? '');
        $now = gmdate('Y-m-d H:i:s');
        // One rendered form posts one key, so a double-click or a browser retry replays both recorded
        // commands instead of recording a second active version.
        $command = AdminCommandInput::key($_POST, 'finance-settings-policy-' . $key . '-');
        (new FinancePolicyService())->replaceActive($key, array(
            'policy_value' => sanitize_text_field((string) ($_POST['policy_value'] ?? '')),
            'value_type' => sanitize_key((string) ($_POST['value_type'] ?? 'policy_reference')),
            'effective_from' => sanitize_text_field((string) ($_POST['effective_from'] ?? $now)),
            'evidence_channel' => 'authenticated_platform',
            'evidence_reference' => 'finance-settings:' . $key . ':' . $now,
            'evidence_at' => $now,
        ), $command . '-record', $command . '-supersede');
    }

    private static function saveCommercialPolicy(): void {
        if (!current_user_can('dzn_manage_commercial_policies')) throw new \RuntimeException('Unauthorized');
        $key = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', (string) ($_POST['policy_key'] ?? '')) ?? '');
        $now = gmdate('Y-m-d H:i:s');
        (new CommercialPolicyService())->set($key, array(
            'policy_value' => sanitize_text_field((string) ($_POST['policy_value'] ?? '')),
            'value_type' => sanitize_key((string) ($_POST['value_type'] ?? 'policy_reference')),
            'reason_code' => 'finance_policy_update',
            'evidence_channel' => 'authenticated_platform',
            'evidence_reference' => 'finance-settings:commercial:' . $key . ':' . $now,
            'evidence_at' => $now,
        ), 'finance-settings-commercial-' . $key . '-' . $now . '-' . wp_generate_uuid4());
    }

    private static function manualEntryForm(): void {
        echo '<details class="dzn-finance-settings-section" open><summary><strong>Record money in, money out or an invoice payment</strong></summary><p>Use this for cash, bank transfers, invoices, refunds or corrections that did not arrive through Stripe or a Teacher statement. It records bookkeeping only: it does not collect a Student payment or change a Teacher statement. Add the vendor and invoice reference when the payment is invoice-based.</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="dzn_cashbook_record"><input type="hidden" name="cashbook_operation" value="record"><input type="hidden" name="command_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
        wp_nonce_field('cashbook_record');
        echo '<datalist id="finance-ledger-categories"><option value="Student payments"><option value="Teacher statements"><option value="Rent"><option value="Utilities"><option value="Books and materials"><option value="Travel"><option value="Bank fees"><option value="Office"><option value="Marketing"><option value="Other"></datalist>';
        echo '<table class="form-table"><tbody><tr><th><label for="finance-ledger-account">Account</label></th><td><select id="finance-ledger-account" name="account_key"><option value="australia">Australia account (AUD)</option><option value="iran">Iran account (TOM)</option></select><p class="description">AUD entries belong in Australia; TOM entries belong in Iran. The account keeps its own currency.</p></td></tr><tr><th><label for="finance-ledger-kind">What happened</label></th><td><select id="finance-ledger-kind" name="transaction_kind"><option value="income">Money in — received</option><option value="expense">Money out — paid</option><option value="opening_balance">Opening balance</option><option value="balance_adjustment">Balance correction</option></select></td></tr><tr><th><label for="finance-ledger-date">Date</label></th><td><input id="finance-ledger-date" type="date" name="transaction_date" required max="' . esc_attr(gmdate('Y-m-d')) . '" value="' . esc_attr(gmdate('Y-m-d')) . '"></td></tr><tr><th><label for="finance-ledger-amount">Amount</label></th><td><input id="finance-ledger-amount" name="amount" inputmode="decimal" required placeholder="For example 125.50 or 98,000,000"><p class="description">Australian dollars allow cents; Tomans are whole numbers.</p></td></tr><tr><th><label for="finance-ledger-category">Category</label></th><td><input id="finance-ledger-category" name="category" maxlength="100" list="finance-ledger-categories" placeholder="For example Student payments or Rent"></td></tr><tr><th><label for="finance-ledger-description">Description</label></th><td><input id="finance-ledger-description" class="large-text" name="description" required maxlength="500" placeholder="What this money was for"></td></tr><tr><th><label for="finance-ledger-counterparty">Vendor / payer</label></th><td><input id="finance-ledger-counterparty" class="large-text" name="counterparty" maxlength="191" placeholder="Who paid or who was paid"><p class="description">Optional. Useful for invoice-based payments and reconciliation.</p></td></tr><tr><th><label for="finance-ledger-invoice">Invoice reference</label></th><td><input id="finance-ledger-invoice" class="large-text" name="invoice_reference" maxlength="191" placeholder="Invoice or bill number"><label for="finance-ledger-due">Due date</label> <input id="finance-ledger-due" type="date" name="due_date"><p class="description">Optional invoice details; they appear with the ledger row.</p></td></tr><tr><th><label for="finance-ledger-direction">Adjustment direction</label></th><td><select id="finance-ledger-direction" name="adjustment_direction"><option value="increase">Increase balance</option><option value="decrease">Decrease balance</option></select> <label for="finance-ledger-reason">Reason</label> <select id="finance-ledger-reason" name="reason_code"><option value="data_entry_correction">Data entry correction</option><option value="opening_balance">Opening balance correction</option><option value="balance_reconciliation">Statement review</option><option value="other_reviewed_correction">Other reviewed correction</option></select><p class="description">Used only for a balance correction.</p></td></tr><tr><th><label for="finance-ledger-evidence">Evidence reference</label></th><td><input id="finance-ledger-evidence" class="large-text" name="evidence_reference" required maxlength="191" placeholder="Receipt, statement, invoice or transfer reference"><input type="hidden" name="evidence_channel" value="staff_record"><p class="description">Required for every manual entry. The reference is kept with a one-way digest.</p></td></tr></tbody></table><button class="button button-primary">Record ledger entry</button></form></details>';
    }

    private static function ledgerImportForm(): void {
        echo '<details class="dzn-finance-settings-section"><summary><strong>Import entries from a CSV</strong></summary><p>Upload a CSV, review every row, then confirm. Nothing is written from the upload alone. The import uses the same append-only ledger command as a manual entry, so re-uploading the same file does not post it twice. Duplicate-looking rows are skipped and reported.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data">'
            . '<input type="hidden" name="action" value="dzn_finance_ledger_import">'
            . wp_nonce_field('dzn_finance_ledger_import', '_wpnonce', true, false)
            . '<input type="file" name="ledger_csv" accept=".csv,text/csv" required> '
            . '<button class="button button-primary">Preview CSV</button></form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline;margin-inline-start:8px">'
            . '<input type="hidden" name="action" value="dzn_finance_ledger_import_template">'
            . wp_nonce_field('dzn_finance_ledger_import_template', '_wpnonce', true, false)
            . '<button class="button">Download CSV template</button></form>';
        echo '<p class="description">Required columns: <code>account</code> (australia or iran), <code>type</code> (income or expense), <code>date</code> (YYYY-MM-DD), <code>amount</code> and <code>description</code>. Optional: category, counterparty, invoice_reference, due_date and evidence_reference. AUD allows cents; TOM is whole numbers. Dates cannot be in the future.</p></details>';
    }

    private static function ledgerImportPreview(string $token): void {
        $token = trim($token);
        if ($token === '') return;
        $stored = get_transient('dzn_ledger_import_' . $token);
        if (!is_array($stored) || (int) ($stored['user'] ?? 0) !== get_current_user_id() || !is_array($stored['rows'] ?? null)) {
            echo '<div class="notice notice-error"><p>This import preview has expired. Upload the CSV again.</p></div>';
            return;
        }
        $preview = (new LedgerCsvImportService())->preview($stored['rows']);
        echo '<section class="dzn-finance-settings-section" style="margin-top:12px"><h3>Review CSV import · ' . esc_html((string) ($stored['label'] ?? 'ledger.csv')) . '</h3>';
        echo '<p><strong>' . esc_html((string) $preview['valid']) . '</strong> ready to record, <strong>' . esc_html((string) $preview['duplicates']) . '</strong> duplicate' . ($preview['duplicates'] === 1 ? '' : 's') . ', <strong>' . esc_html((string) $preview['invalid']) . '</strong> with errors. Only ready rows are recorded.</p>';
        if ($preview['errors']) echo '<div class="notice notice-warning inline"><p>' . esc_html(implode(' ', $preview['errors'])) . '</p></div>';
        echo '<table class="widefat striped dzn-finance-table"><thead><tr><th>Row</th><th>Date</th><th>Account</th><th>Type</th><th>Amount</th><th>Description</th><th>Status</th></tr></thead><tbody>';
        foreach ($preview['rows'] as $row) {
            $input = $row['input'];
            $account = (string) ($input['account_key'] ?? '');
            $currency = isset(OperationalCashRule::ACCOUNTS[$account]) ? (string) OperationalCashRule::ACCOUNTS[$account]['currency'] : '';
            $amount = (int) ($row['amount_minor'] ?? 0) > 0 && $currency !== ''
                ? OperationalCashRule::format((int) $row['amount_minor'], $currency)
                : (string) ($input['amount'] ?? '');
            $status = $row['errors'] ? '<span class="dzn-finance-pill">Error</span><br><small>' . esc_html(implode(' ', $row['errors'])) . '</small>'
                : ($row['duplicate_of'] !== null ? '<span class="dzn-finance-pill">Duplicate</span><br><small>' . esc_html((string) $row['duplicate_of']) . '</small>'
                    : '<span class="dzn-finance-pill">Ready</span>');
            echo '<tr><td>' . esc_html((string) $row['line']) . '</td><td>' . esc_html((string) ($input['transaction_date'] ?? '')) . '</td><td>' . esc_html($account) . '</td><td>' . esc_html((string) ($input['transaction_kind'] ?? '')) . '</td><td>' . esc_html($amount) . '</td><td>' . esc_html((string) ($input['description'] ?? '')) . '</td><td>' . $status . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($preview['valid'] > 0) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:10px">'
                . '<input type="hidden" name="action" value="dzn_finance_ledger_import_confirm">'
                . '<input type="hidden" name="import_token" value="' . esc_attr($token) . '">'
                . wp_nonce_field('dzn_finance_ledger_import_confirm', '_wpnonce', true, false)
                . '<button class="button button-primary">Record ' . esc_html((string) $preview['valid']) . ' reviewed row' . ($preview['valid'] === 1 ? '' : 's') . '</button> '
                . '<a class="button-link" href="' . esc_url(self::tabUrl(self::TAB_LEDGER)) . '">Cancel</a></form>';
        } else {
            echo '<p><a class="button" href="' . esc_url(self::tabUrl(self::TAB_LEDGER)) . '">Cancel import</a></p>';
        }
        echo '</section>';
    }

    private static function exportButton(string $type, string $label): void {
        if (!current_user_can('dzn_view_finance_authority') && !current_user_can('dzn_view_payment_execution_authority') && !current_user_can('dzn_view_recurring_authority')) return;
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline;margin-inline-start:8px">'
            . '<input type="hidden" name="action" value="dzn_finance_export"><input type="hidden" name="export_type" value="' . esc_attr($type) . '">'
            . wp_nonce_field('dzn_finance_export', '_wpnonce', true, false)
            . '<button class="button">' . esc_html($label) . '</button></form>';
    }

    private static function filterForm(string $tab, array $fields, array $values): void {
        echo '<form method="get" class="dzn-finance-filter"><input type="hidden" name="page" value="' . esc_attr(self::MENU_SLUG) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
        foreach ($fields as $name => $field) {
            $id = 'finance-filter-' . $name;
            echo '<label for="' . esc_attr($id) . '">' . esc_html((string) $field['label']) . '</label>';
            if (($field['type'] ?? 'text') === 'select') {
                echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '">';
                foreach ($field['options'] as $value => $label) echo '<option value="' . esc_attr((string) $value) . '"' . selected((string) ($values[$name] ?? ''), (string) $value, false) . '>' . esc_html((string) $label) . '</option>';
                echo '</select>';
            } else {
                echo '<input id="' . esc_attr($id) . '" type="' . esc_attr((string) ($field['type'] ?? 'text')) . '" name="' . esc_attr($name) . '" value="' . esc_attr((string) ($values[$name] ?? '')) . '">';
            }
        }
        echo '<button class="button">Apply filters</button><a class="button-link" href="' . esc_url(self::tabUrl($tab)) . '">Reset</a></form>';
    }

    private static function pagination(array $data, string $tab, array $filters): void {
        if ((int) $data['pages'] <= 1) return;
        $base = array('page' => self::MENU_SLUG, 'tab' => $tab) + array_filter($filters, static fn($value) => $value !== '');
        echo '<p class="tablenav">Page ' . esc_html((string) $data['page']) . ' of ' . esc_html((string) $data['pages']);
        if ((int) $data['page'] > 1) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('paged' => (int) $data['page'] - 1), admin_url('admin.php'))) . '">Previous</a>';
        if ((int) $data['page'] < (int) $data['pages']) echo ' <a class="button" href="' . esc_url(add_query_arg($base + array('paged' => (int) $data['page'] + 1), admin_url('admin.php'))) . '">Next</a>';
        echo '</p>';
    }

    private static function exportFields(int $statementId, bool $download): string {
        $html = '<input type="hidden" name="action" value="dzn_finance_statement_export"><input type="hidden" name="statement_id" value="' . $statementId . '">' . ($download ? '<input type="hidden" name="download" value="1">' : '');
        ob_start();
        wp_nonce_field('dzn_finance_statement_export');
        return $html . (string) ob_get_clean();
    }

    private static function templateTextarea(string $name, string $label, string $value): void {
        echo '<p><label for="finance-template-' . esc_attr($name) . '"><strong>' . esc_html($label) . '</strong></label><textarea class="large-text code" rows="' . ($name === 'css' ? '12' : '6') . '" id="finance-template-' . esc_attr($name) . '" name="' . esc_attr($name) . '">' . esc_textarea($value) . '</textarea></p>';
    }

    private static function templatePreviewScript(): void {
        ?>
        <script>
        (function () {
            const preview = document.getElementById('dzn-finance-live-preview');
            if (!preview) return;
            const fields = ['header_html', 'body_html', 'footer_html', 'css'].map((name) => document.getElementById('finance-template-' + name)).filter(Boolean);
            const values = <?php echo wp_json_encode(array('academy_name' => self::academyName(), 'teacher_name' => 'نمونه استاد', 'teacher_reference' => 'DZN-TCH-0001', 'period_label' => 'October 2026', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'statement_id' => 'SAMPLE-1', 'statement_version' => '1', 'statement_state' => 'draft', 'payable_amount' => '4,500,000 Toman', 'total_lines' => '2', 'payable_lines' => '1', 'generated_at' => '2026-10-26 12:00 UTC', 'currency' => 'TOM', 'direction' => 'rtl', 'locale' => 'fa', 'logo_url' => '')); ?>;
            const lessons = <?php echo wp_json_encode(array(array('lesson_id' => 'DZN-LSN-001', 'lesson_date' => '2026-10-05 15:00:00', 'course' => 'کلاس تار', 'disposition' => 'payable', 'basis' => 'delivered_occurrence', 'amount' => '4,500,000 Toman', 'status' => 'payable'), array('lesson_id' => 'DZN-LSN-002', 'lesson_date' => '2026-10-12 15:00:00', 'course' => 'کلاس تار', 'disposition' => 'non_payable', 'basis' => 'academy_obligation', 'amount' => '0 Toman', 'status' => 'non_payable'))); ?>;
            const escape = (value) => String(value).replace(/[&<>"']/g, (char) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]));
            function render() {
                const get = (name) => { const field = document.getElementById('finance-template-' + name); return field ? field.value : ''; };
                let body = get('body_html');
                const block = body.match(/\{\{#lessons\}\}([\s\S]*?)\{\{\/lessons\}\}/);
                if (block) {
                    const row = lessons.map((lesson) => block[1].replace(/\{\{([a-z0-9_]+)\}\}/gi, (all, key) => escape(lesson[key.toLowerCase()] ?? ''))).join('');
                    body = body.replace(block[0], row);
                }
                let html = get('header_html') + body + get('footer_html');
                html = html.replace(/\{\{([a-z0-9_]+)\}\}/gi, (all, key) => escape(values[key.toLowerCase()] ?? ''));
                preview.srcdoc = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><style>' + get('css') + '</style></head><body><main class="statement">' + html + '</main></body></html>';
            }
            fields.forEach((field) => field.addEventListener('input', render));
        })();
        </script>
        <?php
    }

    private static function notices(): void {
        $state = self::query('finance_result');
        $messages = array(
            'price_saved' => array('success', 'The authoritative regional price was saved. Historical offers and statements were not changed.'),
            'price_bundle_saved' => array('success', 'The whole regional pricing configuration was validated and saved. Historical offers, payments and statements were not changed.'),
            'intro_payability_saved' => array('success', 'The introductory-lesson teacher-payability policy was recorded as a new version. Student introductory pricing was not changed.'),
            'golden_hour_rule_copied' => array('success', 'The golden-hour row was copied to the selected days in a new policy version.'),
            'golden_hour_rule_retired' => array('success', 'The golden-hour row was retired in a new policy version. Committed compensation was not rewritten.'),
            'golden_hour_rules_cleared' => array('success', 'The final golden-hour row was retired. The bonus is now disabled; previous policy versions were retained.'),
            'golden_hour_disabled' => array('success', 'A new policy version disables the golden-hour bonus. Previous versions stay recorded for the instants they covered.'),
            'statement_workflow_generated' => array('success', 'Draft statements were generated. No statement was issued and no email was sent. Review the drafts, then issue and send separately.'),
            'statement_workflow_issued' => array('success', 'Each selected draft passed its own issuance gate or reported its own controlled failure. No email was sent.'),
            'statement_workflow_sent' => array('success', 'Issued statements were queued for their own recorded Teacher addresses. Transport acceptance is not the same as confirmed delivery.'),
            'statement_staff_summary_sent' => array('success', 'The administrative batch summary was sent to the staff address. Individual teacher statements were not attached.'),
            'statement_staff_summary_failed' => array('error', 'The administrative batch summary was not sent. No statement or teacher email was changed.'),
            'teacher_default_saved' => array('success', 'The global Toman teacher-rate default was saved as a new effective version.'),
            'teacher_rate_saved' => array('success', 'The teacher-specific Toman rate was recorded and marked as an override.'),
            'remuneration_agreement_saved' => array('success', 'The effective-dated Student–Teacher remuneration agreement was recorded as an append-only version. Historical snapshots and paid statements were not rewritten.'),
            'remuneration_agreement_closed' => array('success', 'The remuneration agreement interval was closed. Recorded snapshots and paid statements were not rewritten.'),
            'remuneration_agreement_withdrawn' => array('success', 'The remuneration agreement was withdrawn for future resolution. Recorded snapshots and paid statements were not rewritten.'),
            'teacher_default_resumed' => array('success', 'A new effective rate version now resumes the global teacher default.'),
            'golden_hour_saved' => array('success', 'The effective-dated Iran golden-hour policy was saved as a new version. Committed, completed and paid compensation was not rewritten.'),
            'template_saved' => array('success', 'The statement template was saved. Financial calculations were not changed.'),
            'template_reset' => array('success', 'The statement template was reset to the delivered default.'),
            'policy_saved' => array('success', 'A new policy version was recorded.'),
            'promotion_created' => array('success', 'The discount code was created and is active.'),
            'promotion_deactivated' => array('success', 'The discount code was deactivated. Existing offers keep their recorded snapshot.'),
            'payment_marked_paid' => array('success', 'The offline payment was recorded through the canonical settlement authority. The purchase, entitlement and academic funding were materialised exactly once.'),
            'statement_drafted' => array('success', 'The statement draft was recorded from the current Lesson facts and effective payability evaluations.'),
            'statement_issued' => array('success', 'The statement passed its issuance gate and is now issued.'),
            'statement_withdrawn' => array('success', 'The draft statement was withdrawn. Its lines remain recorded and cannot be reused.'),
            'statement_superseded' => array('success', 'A new statement draft version was created and the previous issued version was superseded.'),
            'statement_paid' => array('success', 'The statement was recorded as paid. The append-only settlement event is now visible to the Teacher and the statement remains immutable.'),
            'statement_partially_paid' => array('success', 'The partial payment was recorded with its own TOM cashbook entry. The statement remains issued with an explicit outstanding balance; a replay never duplicates it.'),
            'statement_payment_reversed' => array('success', 'The selected payment event was reversed with a linked TOM cashbook reversal. The original payment stays recorded and the statement balance was recomputed.'),
            'statement_adjusted' => array('success', 'The audited debit/credit adjustment was recorded in the statement currency. The effective payable, outstanding liability and explicit credit were recomputed and a new immutable version snapshot was appended.'),
            'statement_reopened' => array('success', 'The unpaid issued statement was reopened to draft. Its prior issued version snapshot remains immutable; issue or supersede it to create a fresh version.'),
            'statement_draft_regenerated' => array('success', 'A fresh draft was generated from current recorded facts in one audited command. The previous draft lines remain immutable history and the new draft names its predecessor.'),
            'statement_emailed' => array('success', 'The issued statement was emailed to the Teacher\'s recorded address.'),
            'statement_email_queued' => array('success', 'A durable statement-email intent was queued. The worker will record transport acceptance or a retryable failure; delivery is not yet confirmed.'),
            'statement_email_already_accepted' => array('info', 'This statement already has a transport-accepted email intent. No duplicate email was queued.'),
            'statement_email_failed' => array('error', 'The statement email was not sent. The statement itself was not changed.'),
            'statement_batch_complete' => array('success', 'The monthly batch finished. Review each Teacher\'s result below; no failed Teacher blocked another.'),
            'refund_recorded' => array('success', 'The manual refund evidence and review case were recorded. No settlement, funding, Lesson or statement was changed; complete the money movement outside this page.'),
            'refund_review_routed' => array('success', 'The refund review was routed for a human decision.'),
            'refund_review_resolved' => array('success', 'The refund review was resolved and the decision note was recorded.'),
            'refund_review_dismissed' => array('success', 'The refund review was dismissed and the decision was recorded.'),
            'refund_reservation_released' => array('success', 'The interrupted refund reservation was released. No evidence or review was changed.'),
            'statement_schedule_enabled' => array('success', 'Monthly draft-only statement scheduling is enabled. It will never issue or email statements automatically.'),
            'statement_schedule_disabled' => array('success', 'Monthly statement scheduling is disabled.'),
            'statement_schedule_ran' => array('success', 'The previous completed month was drafted. Review the batch result before issuing.'),
            'statement_schedule_failed' => array('error', 'The monthly draft run did not complete. Review the run history for the controlled error.'),
            'use_settings' => array('info', 'Student pricing is configured once per region in Finance → Settings. No technical catalogue fields were changed.'),
            'error' => array('error', 'The change was not saved. Review the highlighted values, permissions and effective dates, then try again.'),
        );
        if (isset($messages[$state])) {
            $detail = '';
            if ($state === 'promotion_created') {
                $createdId = absint(self::query('finance_promotion_id'));
                if ($createdId > 0) $detail = 'Promotion #' . $createdId . '.';
            }
            if ($state === 'error') {
                $detailMap = array(
                    'invalid_amount' => 'Enter a valid amount.',
                    'standard_price_required' => 'A standard lesson price is required.',
                    'introductory_price_required' => 'A paid introductory lesson requires a valid amount.',
                    'amount_has_too_many_decimals' => 'This currency does not accept that many decimal places.',
                    'amount_requires_whole_units' => 'This currency accepts whole units only.',
                    'invalid_effective_from' => 'Enter the effective instant as YYYY-MM-DD HH:MM:SS in UTC.',
                    'invalid_effective_instant' => 'Enter the effective instant as YYYY-MM-DD HH:MM:SS in UTC.',
                    'teacher_global_rate_required' => 'Enter the global teacher rate in Toman.',
                    'teacher_rate_required' => 'Enter the teacher rate in Toman.',
                    'rate_scope_violation' => 'Choose a Course when the rate scope is one Course.',
                    'teacher_rate_timeline_overlap' => 'That rate interval shares time with an existing interval. A new period may start exactly when the previous one ends.',
                    'rate_effective_from_precedes_snapshot' => 'That effective date would change the rate a recorded lesson snapshot already locked. Choose a later date.',
                    'agreement_evidence_required' => 'Enter the agreement evidence reference before recording a remuneration agreement.',
                    'remuneration_agreement_scope_required' => 'Choose both a Student and a Teacher for the remuneration agreement. A teacher-wide agreement is not allowed.',
                    'teacher_rate_state_not_resolvable' => 'That agreement is no longer in the state required for this action. Reload the Teacher and retry.',
                    'ambiguous_teacher_rate' => 'Two effective agreement versions cover the same instant. Review the agreement history before retrying.',
                    'command_replay_conflict' => 'This command key was already used for a different change. Reload the form and try again.',
                    'finance_vocabulary_member_not_allowed' => 'Choose a valid agreement scope and golden-hour treatment.',
                    'finance_amount_not_exact' => 'Enter a valid exact amount and ISO-4217 currency.',
                    'finance_parent_not_live' => 'The selected Student, Teacher, Course or agreement is no longer available. Reload and retry.',
                    'currency_mismatch_for_statement' => 'The agreed base-rate currency must match the Teacher rate currency for that Lesson.',
                    'golden_hour_percentage_invalid' => 'Enter a finite bonus percentage from 0 to 100 with at most two decimal places.',
                    'golden_hour_timezone_invalid' => 'Enter a valid IANA time zone such as Australia/Brisbane.',
                    'golden_hour_weekdays_invalid' => 'Choose at least one valid day of the week.',
                    'golden_hour_window_invalid' => 'Enter valid local start and end times.',
                    'golden_hour_window_definition_invalid' => 'A recorded golden-hour policy window cannot be read, so the bonus was not calculated. Correct that policy version and try again.',
                    'golden_hour_period_required' => 'Add at least one golden-hour row.',
                    'golden_hour_periods_too_many' => 'Add no more than 12 golden-hour rows.',
                    'golden_hour_period_overlap' => 'Two golden-hour rows overlap on the same day. Adjust the times or days before saving.',
                    'golden_hour_rule_required' => 'Choose an existing golden-hour row.',
                    'golden_hour_rule_copied' => 'The golden-hour row was copied.',
                    'report_month_invalid' => 'Choose a valid calendar month.',
                    'report_date_invalid' => 'Enter a valid custom start and end date.',
                    'report_period_invalid' => 'The custom end date must not be before the start date.',
                    'report_period_too_long' => 'Choose a report range of no more than 366 days.',
                    'statement_workflow_operation_invalid' => 'The statement workflow operation was not recognised.',
                    'statement_workflow_result_required' => 'Generate or issue a batch before sending a staff summary.',
                    'staff_summary_email_invalid' => 'Enter a valid staff email address for the administrative summary.',
                    'staff_summary_transport_failed' => 'The mail transport did not accept the administrative summary. No teacher statement was sent.',
                    'statement_workflow_failed' => 'The statement workflow did not complete. No financial record was changed by the failed step.',
                    'teacher_rate_override_reason_invalid' => 'The override reason was not recognised. Reload the Teacher and retry.',
                    'teacher_rate_override_evidence_missing' => 'That Teacher has no recorded non-inherited rate to preserve. Reload the Teacher before retrying.',
                    'golden_hour_effective_from_invalid' => 'Enter the effective-from instant as YYYY-MM-DD HH:MM:SS in UTC.',
                    'golden_hour_effective_until_invalid' => 'The optional effective-until instant must be valid and later than effective-from.',
                    'golden_hour_effective_from_before_current' => 'A new policy version cannot be effective before the current version.',
                    'golden_hour_effective_from_conflict' => 'Change the effective date when recording a materially different policy version.',
                    'golden_hour_area_invalid' => 'Only the global Iran golden-hour policy is supported.',
                    'unsafe_template_url' => 'The logo URL must use https.',
                    'template_html_too_large' => 'The template HTML is too large.',
                    'template_css_too_large' => 'The template CSS is too large.',
                    'promotion_code_invalid' => 'Use 3–32 letters, numbers, dots, underscores or hyphens for the code.',
                    'promotion_percentage_invalid' => 'Enter a discount percentage from 0.01 to 100.',
                    'promotion_limit_invalid' => 'Enter a whole number within the allowed usage range.',
                    'promotion_validity_invalid' => 'Enter a valid start and end date. The end date cannot be before the start date.',
                    'promotion_code_exists' => 'That code already exists. Choose a different code.',
                    'promotion_required' => 'Choose a discount code to deactivate.',
                    'commercial_promotion_required' => 'The discount code was not found.',
                    'promotion_operation_invalid' => 'The requested discount-code operation is not supported.',
                    'promotion_operation_failed' => 'The discount-code change failed. No financial record was changed.',
                    'manual_payment_offer_required' => 'The selected offer no longer exists. Refresh the outstanding payments list.',
                    'manual_payment_obligation_required' => 'The selected obligation no longer exists. Refresh the outstanding payments list.',
                    'manual_payment_already_settled' => 'That obligation is already settled. No second settlement was recorded.',
                    'manual_payment_evidence_reference_required' => 'Enter the bank, receipt or other evidence reference for this payment.',
                    'manual_payment_received_on_invalid' => 'Enter a valid received date that is not in the future.',
                    'manual_payment_received_on_future' => 'The received date cannot be in the future.',
                    'manual_payment_received_before_offer' => 'The received date is earlier than the offer. Record the actual receipt date or issue the current offer first.',
                    'manual_payment_obligation_sequence_invalid' => 'The instalment identifier is invalid. Refresh the list.',
                    'manual_payment_kind_invalid' => 'The payment type was not recognised.',
                    'manual_payment_amount_required' => 'A zero-value obligation is settled by its promotion, not by an offline payment.',
                    'manual_payment_failed' => 'The offline payment was not accepted. No settlement was recorded.',
                    'amount_mismatch' => 'The recorded payment amount does not exactly match the obligation.',
                    'currency_mismatch' => 'The recorded payment currency does not match the obligation.',
                    'late_payment_after_offer_window' => 'The offer window had already closed before the recorded payment date. Issue a current offer.',
                    'conflicting_payment_evidence' => 'Other payment evidence already exists for this obligation. Review it before retrying.',
                    'invalid_or_expired_offer' => 'The offer is no longer payable. Issue a current offer.',
                    'intro_payment_state_conflict' => 'This introductory obligation can no longer be marked paid in its current state.',
                    'intro_payment_manual_evidence_required' => 'Enter the bank, receipt or other evidence reference for this introductory payment.',
                    'intro_payment_manual_occurred_at_invalid' => 'Enter a valid past-or-present received date.',
                    'statement_period_invalid' => 'Enter a valid inclusive start and end date in the statement timezone.',
                    'statement_period_timezone_invalid' => 'The statement timezone policy is not a valid IANA time zone. Record a valid zone in Finance → Settings → Finance policies, then draft the period again.',
                    'statement_required' => 'Choose a statement first.',
                    'statement_payment_event_required' => 'Choose the exact recorded payment event to reverse.',
                    'statement_operation_invalid' => 'The statement operation was not recognised.',
                    'statement_operation_failed' => 'The statement operation failed. No financial record was changed.',
                    'statement_period_too_long' => 'A statement period may not exceed 62 days.',
                    'statement_period_not_elapsed' => 'A statement can only cover a period that has already ended.',
                    'statement_period_overlap' => 'This Teacher already has a live statement overlapping that period.',
                    'lesson_not_finalised_in_period' => 'At least one Lesson in the period is not finalised. Complete attendance first.',
                    'payability_pending' => 'At least one Lesson has pending payability. Resolve the payability review before issuing.',
                    'policy_unset_for_statement_period' => 'The statement timezone policy was unset when the draft was created. Record it before drafting, or draft again after recording it.',
                    'snapshot_missing_for_lesson' => 'At least one Lesson in the period has no Finance snapshot.',
                    'lesson_stated_twice' => 'A live statement already states one of these Lessons.',
                    'statement_state_transition_conflict' => 'The statement state changed. Refresh before retrying.',
                    'statement_reopen_conflict' => 'Only an unpaid issued statement with no payment or adjustment events can be reopened. Record the correction through a payment reversal or adjustment instead.',
                    'statement_adjustment_invalid' => 'Enter a valid debit or credit adjustment amount greater than zero and an effective date no later than today.',
                    'statement_adjustment_exceeds_effective_payable' => 'A credit adjustment cannot reduce the statement effective payable below zero. Reduce the credit amount or record the correction another way.',
                    'statement_cashbook_link_missing' => 'The original payment has no linked TOM cashbook transaction, so no reversal cashbook entry can be proved. Nothing was changed; review the cashbook source link.',
                    'statement_cashbook_currency_unsupported' => 'Teacher statement payments and reversals post only to the TOM Iran cashbook account. Non-TOM statements cannot be settled or reversed here and are never converted.',
                    'statement_cashbook_posting_failed' => 'The linked TOM cashbook entry could not be written, so the statement payment or reversal was rolled back. Check the Iran cashbook account and retry.',
                    'statement_derivation_mismatch' => 'The statement derivation no longer matches the period. Draft a fresh statement.',
                    'statement_owner_mismatch' => 'The statement lines do not name the recorded Teacher, so its totals cannot be proved. Nothing was changed; review the statement record.',
                    'statement_batch_month_invalid' => 'Choose a valid completed month in YYYY-MM form.',
                    'statement_batch_key_required' => 'The batch command key was missing. Retry the batch.',
                    'statement_batch_failed' => 'The batch could not start. No statement was changed.',
                    'statement_email_missing' => 'The Teacher has no recorded email address. Update the Teacher profile and try again.',
                    'statement_email_transport_failed' => 'The email transport did not accept the message. The statement remains issued and unchanged.',
                    'already_queued' => 'A statement-email intent is already queued. No duplicate intent was created.',
                    'statement_email_processing_failed' => 'The email worker could not prepare the statement. The intent remains retryable.',
                    'statement_not_issued' => 'Only an issued statement can be emailed. Issue the draft first.',
                    'manual_refund_command_required' => 'The refund command key was missing. Retry the refund.',
                    'manual_refund_offer_required' => 'The selected offer no longer exists. Refresh the settlements list.',
                    'manual_refund_obligation_required' => 'The selected obligation no longer exists. Refresh the settlements list.',
                    'manual_refund_purchase_required' => 'The obligation has no accepted purchase. A refund cannot be recorded yet.',
                    'manual_refund_settlement_required' => 'Only a settled obligation can be refunded.',
                    'manual_refund_before_settlement' => 'The refund date is earlier than the settlement date.',
                    'manual_refund_already_complete' => 'This obligation has already been fully refunded.',
                    'manual_refund_over_refund_detected' => 'Accepted refund evidence for this obligation already exceeds the settled amount. Nothing was reserved; review the refund exception in Finance before recording another refund.',
                    'manual_refund_unresolved_chargeback_review_required' => 'A legacy accepted chargeback row has no authoritative lifecycle marker. No refund was reserved; review the chargeback evidence and its visible exception before recording another refund.',
                    'financial_reconciliation_required' => 'A retained financial fact needs both a recorded obligation and an idempotency key before reconciliation can run.',
                    'commercial_evidence_not_reconcilable' => 'Only a retained refund or chargeback evidence row can be reconciled; this evidence row is a different financial fact.',
                    'chargeback_reversal_required' => 'A chargeback reversal needs a provider reference and command key; nothing was changed.',
                    'commercial_evidence_account_conflict' => 'The provider account reference no longer matches the verified provider account binding; no payment evidence was changed.',
                    'commercial_attribution_source_invalid' => 'The payment attribution source was not a controlled metadata or mapping value; no payment evidence was changed.',
                    'manual_refund_amount_required' => 'Enter a refund amount greater than zero.',
                    'manual_refund_exceeds_remaining' => 'The refund amount is more than the remaining settled balance.',
                    'manual_refund_evidence_reference_required' => 'Enter the refund/bank evidence reference.',
                    'manual_refund_date_invalid' => 'Enter a valid past-or-present refund date.',
                    'manual_refund_note_too_long' => 'The refund note is too long.',
                    'refund_failed' => 'The manual refund was not recorded. No settlement or review case was changed.',
                    'refund_review_required' => 'Choose a refund review case first.',
                    'refund_review_operation_invalid' => 'The refund review operation was not recognised.',
                    'refund_review_already_exists' => 'This refund evidence already has a review case.',
                    'refund_review_evidence_conflict' => 'The refund evidence does not match the purchase and obligation.',
                    'accepted_payment_evidence_required' => 'Only accepted refund evidence can open a review case.',
                    'reversal_evidence_not_supported' => 'A reversal cannot be represented by this manual refund path.',
                    'invalid_refund_review_state' => 'The refund review state changed. Refresh before retrying.',
                    'refund_review_not_found' => 'The refund review case no longer exists.',
                    'refund_review_failed' => 'The refund review operation failed. No decision was recorded.',
                    'statement_schedule_operation_invalid' => 'The statement schedule operation was not recognised.',
                    'statement_schedule_readiness_blocked' => 'Monthly scheduling is blocked until the readiness checks pass: the acting account needs active statement-management and finance-view authority, no blocking Finance exception may be open, and the previous completed Persian-month preview must have no missing snapshots, pending payability or Teacher failures. No schedule setting was changed.',
                    'manual_refund_ownership_conflict' => 'The offer, purchase and Student ownership do not match. No refund was reserved.',
                    'manual_refund_reservation_required' => 'The refund reservation no longer exists.',
                    'manual_refund_reservation_not_releasable' => 'Only a pre-evidence reservation can be released.',
                    'manual_refund_reservation_released' => 'This reservation was released; use a new evidence reference to request another refund.',
                    'manual_refund_release_reason_invalid' => 'Choose one of the listed release reasons. A release frees held refundable balance, so its reason must be a recorded code.',
                    'manual_refund_evidence_already_accepted' => 'A refund was already accepted for this reservation, so it was not released. The refund is now in review; resolve or dismiss it in refund review.',
                    'manual_refund_evidence_review_failed' => 'A refund was already accepted for this reservation and was not released, but its review case could not be opened. Retry the refund with the same reference to recover the review.',
                    'manual_refund_request_conflict' => 'This idempotency key or evidence reference was already used with a different refund payload.',
                    'manual_refund_reservation_release_failed' => 'The reservation was not released. No evidence, review or balance was changed.',
                );
                $detail = $detailMap[self::query('finance_error')] ?? '';
            }
            echo '<div class="notice notice-' . esc_attr($messages[$state][0]) . ' is-dismissible"><p>' . esc_html(trim($messages[$state][1] . ' ' . $detail)) . '</p></div>';
        }
        $cashbook = self::query('cashbook_result');
        $cashbookMessages = array(
            'recorded' => array('success', 'The ledger entry was recorded.'),
            'already-recorded' => array('success', 'This exact ledger entry was already recorded.'),
            'invalid' => array('error', self::query('cashbook_message') ?: 'The ledger entry was not recorded. Check the values and try again.'),
            'not-recorded' => array('error', 'The ledger entry was not recorded. Review the account history before retrying.'),
        );
        if (isset($cashbookMessages[$cashbook])) echo '<div class="notice notice-' . esc_attr($cashbookMessages[$cashbook][0]) . ' is-dismissible"><p>' . esc_html($cashbookMessages[$cashbook][1]) . '</p></div>';
        $importState = self::query('ledger_import_result');
        if ($importState !== '') {
            $recorded = absint(self::query('ledger_import_recorded'));
            $already = absint(self::query('ledger_import_already'));
            $skipped = absint(self::query('ledger_import_skipped'));
            $failed = absint(self::query('ledger_import_failed'));
            $detail = self::query('ledger_import_error');
            $summary = $recorded . ' recorded, ' . $already . ' already recorded, ' . $skipped . ' skipped, ' . $failed . ' failed.';
            $text = ($importState === 'partial' ? 'The CSV import finished with some rows unrecorded. ' : 'The CSV import finished. ') . $summary . ($detail !== '' ? ' ' . $detail : '');
            echo '<div class="notice notice-' . ($failed > 0 ? 'warning' : 'success') . ' is-dismissible"><p>' . esc_html($text) . '</p></div>';
        }
        $importError = self::query('ledger_import_error');
        if ($importError !== '' && $importState === '') echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($importError) . '</p></div>';
        $stripe = self::query('stripe_result');
        if ($stripe !== '') {
            $stripeMessages = array(
                'saved' => 'Stripe test configuration saved.',
                'success' => 'Stripe accepted the test key and confirmed sandbox mode.',
                'failed' => 'Stripe test connection failed. Check the test key and try again.',
                'blocked' => 'The Stripe operation is not ready. Review the readiness checks below.',
            );
            $stripeText = $stripeMessages[$stripe] ?? (str_starts_with($stripe, 'invalid_') ? 'A Stripe field was rejected. Review the test key format; credential values were not saved.' : 'The Stripe operation did not complete. Review the readiness checks and try again.');
            $stripeClass = in_array($stripe, array('saved', 'success'), true) ? 'info' : (in_array($stripe, array('failed', 'blocked'), true) ? 'warning' : 'error');
            echo '<div class="notice notice-' . esc_attr($stripeClass) . ' is-dismissible"><p>' . esc_html($stripeText) . '</p></div>';
        }
    }

    private static function denied(string $message): void {
        echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
    }

    private static function tab(): string {
        $tab = strtolower(self::query('tab'));
        if (isset(self::TAB_ALIASES[$tab])) $tab = self::TAB_ALIASES[$tab];
        return isset(self::TABS[$tab]) ? $tab : self::TAB_PAYMENTS;
    }

    public static function tabUrl(string $tab): string {
        return admin_url('admin.php?' . http_build_query(array('page' => self::MENU_SLUG, 'tab' => $tab)));
    }

    private static function query(string $key): string {
        return isset($_GET[$key]) && is_scalar($_GET[$key]) ? sanitize_text_field(wp_unslash((string) $_GET[$key])) : '';
    }

    private static function academyName(): string {
        return function_exists('get_bloginfo') ? (string) get_bloginfo('name') : 'Delnavazan';
    }

    private static function teacherName(array $teachers, int $teacherId): string {
        foreach ($teachers as $teacher) if ((int) $teacher->id === $teacherId) return (string) $teacher->display_name;
        return 'Teacher #' . $teacherId;
    }

    private static function safeError(\Throwable $error): string {
        $message = trim($error->getMessage());
        $map = array(
            'regional_price_authority_conflict' => 'The requested per-course price contradicts the configured regional authority. Change the regional price in Settings instead.',
            'amount_requires_whole_units' => 'This currency does not accept decimal minor units. Enter a whole amount.',
            'amount_has_too_many_decimals' => 'Too many decimal places for this currency.',
            'invalid_effective_from' => 'Enter the effective instant as YYYY-MM-DD HH:MM:SS in UTC.',
            'invalid_effective_instant' => 'Enter the effective instant as YYYY-MM-DD HH:MM:SS in UTC.',
            'unsafe_template_url' => 'The logo URL must use https.',
            'template_html_too_large' => 'The template HTML is too large.',
            'template_css_too_large' => 'The template CSS is too large.',
            'Unauthorized' => 'You are not allowed to perform this operation.',
        );
        if (isset($map[$message])) return $map[$message];
        return 'The Finance view could not be completed. No financial record was changed.';
    }

    private static function styles(): void {
        echo '<style>
        .dzn-finance-admin__intro{max-width:980px}.dzn-finance-admin__tabs{margin-block:16px 0}
        .dzn-finance-panel{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:18px;margin-block-start:0}
        .dzn-finance-settings-section{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:18px;margin-block-start:18px}
        .dzn-finance-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-block:14px}
        .dzn-finance-card{display:flex;flex-direction:column;gap:4px;padding:12px;border:1px solid #dcdcde;border-radius:6px;background:#f6f7f7;text-decoration:none;color:#1d2327}
        .dzn-finance-card strong{font-size:22px}.dzn-finance-filter{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-block:14px}
        .dzn-finance-filter label{display:flex;flex-direction:column;gap:4px;font-weight:600;font-size:12px}
        .dzn-finance-table td,.dzn-finance-table th{vertical-align:top}.dzn-finance-pill{display:inline-block;padding:2px 8px;border-radius:999px;background:#f0f0f1;text-transform:capitalize}
        .dzn-finance-region-list{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px}
        .dzn-finance-region-card{border:1px solid #dcdcde;border-radius:6px;padding:14px;background:#fff}
        .dzn-finance-region-card h3{margin-block-start:0}.dzn-finance-region-card label{display:block;margin-block:8px}.dzn-finance-region-card input:not([type=radio]):not([type=checkbox]),.dzn-finance-region-card select{width:100%;margin-block-start:4px}
        .dzn-finance-split{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px}
        .dzn-finance-inline-form{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-block:12px}.dzn-finance-inline-form label{display:flex;flex-direction:column;gap:4px;font-weight:600;font-size:12px}
        .dzn-finance-promotion-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;align-items:end;margin-block:14px;padding:14px;border:1px solid #dcdcde;border-radius:6px;background:#f6f7f7}
        .dzn-finance-promotion-form label{display:flex;flex-direction:column;gap:4px;font-weight:600;font-size:12px}
        .dzn-finance-promotion-form input[type=text],.dzn-finance-promotion-form input[type=number]{width:100%;margin-block-start:0}
        .dzn-finance-promotion-form .dzn-finance-checkbox{flex-direction:row;align-items:center;gap:8px;min-block-size:30px;font-weight:600}
        .dzn-finance-manual-pay{display:flex;flex-direction:column;gap:4px;min-width:190px}.dzn-finance-manual-pay label{display:flex;flex-direction:column;gap:2px;font-size:11px;font-weight:600}.dzn-finance-manual-pay input{width:100%;margin:0}.dzn-finance-manual-pay button{align-self:flex-start}
        .dzn-finance-promotion-form .dzn-finance-checkbox input{margin:0}
        .dzn-finance-statement-preview{margin-block-start:20px}.dzn-finance-statement-preview__head{display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap}
        .dzn-finance-statement-frame{width:100%;min-height:620px;border:1px solid #dcdcde;border-radius:6px;background:#fff}.dzn-finance-template-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(300px,1fr);gap:18px;align-items:start}
        .dzn-finance-template-grid textarea{width:100%;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}.dzn-finance-template-preview{position:sticky;top:40px}
        .dzn-finance-template-preview iframe{width:100%;min-height:420px;border:1px solid #dcdcde;border-radius:6px;background:#fff}.dzn-finance-muted{color:#646970;font-weight:400;font-size:13px}
        .dzn-finance-golden{margin-block-start:24px;border-block-start:1px solid #dcdcde;padding-block-start:16px}
        .dzn-finance-golden-card{border:1px solid #dcdcde;border-radius:6px;padding:14px;background:#fff;margin-block-start:14px}
        .dzn-finance-golden-card h4{margin-block-start:0}.dzn-finance-golden-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px}
        .dzn-finance-golden-grid label{display:flex;flex-direction:column;gap:4px;font-weight:600;font-size:12px}.dzn-finance-golden-grid input{width:100%}
        .dzn-finance-golden-days{border:1px solid #dcdcde;border-radius:6px;padding:10px;margin-block:12px}.dzn-finance-golden-days div{display:flex;flex-wrap:wrap;gap:12px}
        .dzn-finance-golden-days .dzn-finance-checkbox,.dzn-finance-golden-card>.dzn-finance-checkbox{display:inline-flex;align-items:center;gap:6px;font-weight:600}
        .dzn-finance-golden-preview{padding:10px 12px;border-inline-start:4px solid #dba617;background:#fcf9e8;font-weight:600}
        .dzn-finance-golden-periods{display:block;margin-block:12px;font-weight:600}.dzn-finance-golden-periods textarea{display:block;width:100%;margin-block-start:4px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
        .dzn-finance-golden-history{margin-block:12px}
        .dzn-finance-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px;margin-block:14px}
        .dzn-finance-summary__block{border:1px solid #dcdcde;border-radius:8px;background:#fff;padding:14px}
        .dzn-finance-summary__block h4{margin-block-start:0;margin-block-end:8px}
        .dzn-finance-summary dl{display:grid;gap:6px;margin:0}
        .dzn-finance-summary dl>div{display:flex;justify-content:space-between;gap:10px;border-block-end:1px solid #f0f0f1;padding-block-end:4px}
        .dzn-finance-summary dd{margin:0;font-weight:700}
        .dzn-finance-summary__heading{margin-block-start:18px}
        .dzn-finance-pill--danger{background:#fcf0f1;color:#b32d2e;border:1px solid #f0b7b9}
        .dzn-finance-pill--soon{background:#fcf9e8;color:#7a5800;border:1px solid #f0c36d}
        .dzn-finance-pill--urgent{background:#fcf0f1;color:#b32d2e;border:1px solid #f0b7b9}
        .dzn-finance-due-cell--soon{background:#fcf9e8}
        .dzn-finance-due-cell--urgent{background:#fcf0f1}
        .dzn-finance-line-list{margin:0;padding:0;list-style:none}
        .dzn-finance-line-list>li{padding-block:6px;border-block-end:1px solid #f0f0f1}
        .dzn-finance-line-list>li:last-child{border-block-end:0}
        .dzn-finance-enrolment-block{border:1px solid #dcdcde;border-radius:6px;padding:10px;margin-block-end:10px;background:#fff}
        .dzn-finance-enrolment-block:last-child{margin-block-end:0}
        .dzn-finance-enrolment-head{margin-block-end:8px}
        .dzn-finance-enrolment-head small{display:block;color:#646970}
        .dzn-finance-instalment-lines{width:100%;border-collapse:collapse}
        .dzn-finance-instalment-lines th,.dzn-finance-instalment-lines td{border-block-start:1px solid #f0f0f1;padding:6px 8px;text-align:left;vertical-align:top;font-size:12px}
        .dzn-finance-instalment-lines th{font-weight:600;color:#50575e}
        .dzn-finance-toolbar{display:flex;flex-wrap:wrap;gap:8px;margin-block:12px}
        .dzn-finance-subsection{border-block-start:1px solid #f0f0f1;margin-block-start:14px;padding-block-start:12px}
        .dzn-finance-table--students td{min-width:92px}.dzn-finance-table--students th,.dzn-finance-table--students td{font-size:12px}
        .dzn-finance-table-scroll{max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
        .dzn-finance-pricing-table input{width:100%;margin:0}
        .dzn-finance-preview-card{border-inline-start:4px solid #1E7B70;background:#f6f7f7;padding:10px 12px;margin-block:12px}
        .dzn-finance-preview-card p{margin:4px 0 0}
        .dzn-finance-golden-table input[type=number],.dzn-finance-golden-table input:not([type]){max-width:110px}
        .dzn-finance-golden-days-cell{min-width:260px}
        .dzn-finance-golden-days-cell .dzn-finance-checkbox{display:inline-flex;margin-inline-end:6px}
        .dzn-finance-golden-retire td{padding-block:0;border:0}
        .dzn-finance-golden-retire form{margin:0}
        .dzn-finance-intro-price{display:none}
        .dzn-finance-pricing-paid .dzn-finance-intro-price{display:table-cell}
        @media(max-width:900px){.dzn-finance-template-grid{grid-template-columns:1fr}.dzn-finance-template-preview{position:static}}
        @media(max-width:782px){.dzn-finance-admin__tabs .nav-tab{font-size:13px}.dzn-finance-panel,.dzn-finance-settings-section{padding:12px}.dzn-finance-inline-form,.dzn-finance-filter,.dzn-finance-promotion-form{display:grid;grid-template-columns:1fr;gap:8px;align-items:stretch}.dzn-finance-inline-form label,.dzn-finance-filter label,.dzn-finance-promotion-form label,.dzn-finance-inline-form select,.dzn-finance-inline-form input,.dzn-finance-filter select,.dzn-finance-filter input,.dzn-finance-promotion-form input{width:100%;max-width:100%;min-width:0}body.dzn-admin-page .dzn-finance-admin table.widefat,body.dzn-admin-page .dzn-finance-admin .dzn-finance-table{display:block;overflow-x:auto!important;overflow-y:hidden!important;max-width:100%;-webkit-overflow-scrolling:touch}.dzn-finance-summary{grid-template-columns:1fr}.dzn-finance-summary__block{min-width:0}.dzn-finance-summary dl>div{flex-wrap:wrap}.dzn-finance-pricing-table th:last-child,.dzn-finance-pricing-table td:last-child{display:none}body.dzn-admin-page table.dzn-finance-pricing-table{display:table;table-layout:fixed;width:100%;overflow:visible!important}body.dzn-admin-page .dzn-finance-pricing-table th,body.dzn-admin-page .dzn-finance-pricing-table td{padding:4px;word-break:break-word}.dzn-finance-pricing-table input{min-width:0!important;width:100%!important}.dzn-finance-toolbar .button{white-space:normal}}
        </style>';
    }
}
