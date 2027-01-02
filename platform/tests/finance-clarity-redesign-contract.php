<?php
/**
 * Source contract for the Finance clarity redesign.
 *
 * Proves the visible five-tab order and legacy aliases, the student/teacher page ordering, the
 * separation of confirmed settlement from a checkout attempt, the auditable receipts report,
 * the Stripe-refund assessment boundary, the Persian-month draft workflow, the golden-hour row
 * editor and the moved booking-horizon rule.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': ' . $needle);
};
$before = static function (string $source, string $first, string $second, string $message) use ($assert): void {
    $a = strpos($source, $first);
    $b = strpos($source, $second);
    $assert($a !== false && $b !== false && $a < $b, $message . ' (' . $first . ' must precede ' . $second . ')');
};

$finance = $read('src/Admin/Controller/FinanceAdminController.php');
$studentRead = $read('src/Core/Application/Finance/Read/FinanceAdminRedesignReadService.php');
$paymentRead = $read('src/Core/Application/Finance/Read/FinanceAdminReadService.php');
$receipts = $read('src/Core/Application/Finance/Reporting/StudentReceiptsReportService.php');
$stripeAssessment = $read('src/Core/Application/Finance/Reporting/StripeRefundAssessmentService.php');
$batch = $read('src/Core/Application/Finance/Statements/TeacherStatementBatchService.php');
$workflow = $read('src/Core/Application/Finance/Statements/TeacherStatementBatchWorkflowService.php');
$schedule = $read('src/Core/Application/Finance/Statements/TeacherStatementScheduleService.php');
$calendar = $read('src/Core/Support/PersianCalendar.php');
$goldenRule = $read('src/Core/Application/Finance/GoldenHourRule.php');
$goldenPolicy = $read('src/Core/Application/Finance/GoldenHourPolicyService.php');
$goldenPay = $read('src/Core/Application/Finance/GoldenHourPayService.php');
$general = $read('src/Admin/Controller/GeneralSettingsController.php');
$policies = $read('src/Admin/Controller/PoliciesController.php');
$regional = $read('src/Core/Application/Finance/Pricing/RegionalPricingService.php');
$platform = $read('delnavazan-platform.php');

// Visible tabs and compatibility aliases.
$contains($finance, array(
    "self::TAB_PAYMENTS => 'Student payments'", "self::TAB_STATEMENTS => 'Teacher payments'",
    "self::TAB_LEDGER => 'Academy ledger'", "self::TAB_MANAGEMENT => 'Financial management'", "self::TAB_SETTINGS => 'Settings'",
    "'student-payments' => self::TAB_PAYMENTS", "'teacher-statements' => self::TAB_STATEMENTS",
    "'teacher-payments' => self::TAB_STATEMENTS", "'central-ledger' => self::TAB_LEDGER",
    "'manual-ledger' => self::TAB_LEDGER", "'financial-management' => self::TAB_MANAGEMENT",
), 'Five visible tabs and legacy tab aliases must be present');
$before($finance, "self::TAB_PAYMENTS => 'Student payments'", "self::TAB_STATEMENTS => 'Teacher payments'", 'Student payments must precede Teacher payments');
$before($finance, "self::TAB_STATEMENTS => 'Teacher payments'", "self::TAB_LEDGER => 'Academy ledger'", 'Teacher payments must precede the Academy ledger');
$before($finance, "self::TAB_LEDGER => 'Academy ledger'", "self::TAB_MANAGEMENT => 'Financial management'", 'The Academy ledger must precede Financial management');
$before($finance, "self::TAB_MANAGEMENT => 'Financial management'", "self::TAB_SETTINGS => 'Settings'", 'Financial management must precede Settings');

// Student payments order and confirmed-settlement truth.
$before($finance, 'renderFinanceSummaryStrip($summary', 'renderActiveStudentPayments($redesign', 'Summary must precede the active-student table');
$assert(!str_contains($finance, 'renderAttention') && !str_contains($finance, 'payments-needing-attention'), 'Payments needing attention must be removed entirely');
$before($finance, 'renderActiveStudentPayments($redesign', 'renderRecentSettlements($read', 'Active-student table must precede recent settlements');
$before($finance, 'renderRecentSettlements($read', 'renderInstalmentSchedules($read', 'Recent settlements must precede instalment schedules');
$before($finance, 'renderInstalmentSchedules($read', 'renderPromotionCodes()', 'Instalments must precede discounts');
$before($finance, 'renderPromotionCodes()', 'renderRefundWorkspace($read', 'Discounts must precede refunds');
$before($finance, 'renderRefundWorkspace($read', 'renderIntroPayments($read', 'Refunds must precede introductory payments');
$contains($finance, array('id="active-student-payments"', 'name="student_q"', 'name="student_sort"', 'student_status', 'student_paged', 'Confirmed paid', 'Outstanding', 'Next due', 'Days', 'Replacements'), 'Active-student table must be searchable, sortable and show the required columns');
$contains($finance, array('Applied discount:', 'discount_minor', 'discount_label'), 'Applied discounts must render underneath Outstanding only when present');
$contains($studentRead, array('confirmed_paid_minor', 'commercial_obligation_settlements', 'next_due_at', 'days_until_due', 'replacements_used', 'discount_total_minor', 'offer_uid', 'student_id'), 'Active-student rows must use confirmed settlements and canonical obligation facts');
$contains($finance, array('student_id', 'offer_uid', 'student-payment-detail', 'Open student profile'), 'A row must open the exact student and obligation context');
$contains($finance, array('Applied discount:', '$row[\'discount_minor\']', 'discount_label'), 'Applied discounts must appear underneath Outstanding only when a discount exists');
$contains($finance, array('Manual Payment', 'id="outstanding-payments"', 'Attempts and payment records', 'dzn-finance-line-list', 'refund_student', 'refund_term', 'refund_enrolment', 'Historical discount codes', 'Only actual two-instalment arrangements', 'dzn-finance-pill--soon', 'dzn-finance-pill--urgent', 'dzn-finance-enrolment-block'), 'Payments must render collapsed Manual Payment, grouped checkout records, refund search, active/historical discounts and grouped actual instalment schedules');
$assert(!str_contains($finance, 'Open Stripe integration'), 'The Open Stripe integration button must be removed from Payments');
$contains($paymentRead, array('searchableSettlements', 'commercial_term_funding_plans'), 'Manual refund search must resolve student, term and enrolment through canonical funding records');
$assert(!str_contains($studentRead, 'checkout_sessions session') || !preg_match('/confirmed_paid_minor[^\n]*checkout_sessions/', $studentRead), 'A checkout attempt must never be the confirmed-paid source');

// Receipts report.
$contains($receipts, array('StudentReceiptsReportService', "TIMEZONE = 'Asia/Tehran'", 'DATE_BASIS', 'provider_key', 'Recorded offline', 'net_minor', 'gross_minor', 'refunds_minor', 'function csv(', 'Currencies are never combined', 'not a tax invoice'), 'Receipts report must separate currencies, identify Stripe/offline sources, label the date basis and be downloadable');
$contains($finance, array('Student receipts report', 'dzn_finance_receipts_report', 'report_month', 'report_start', 'report_end', 'Download auditable CSV'), 'Student receipts report must support month/custom ranges and CSV download');
$assert(!str_contains($finance, 'tax invoice report'), 'The receipts report must not present itself as a tax invoice');

// Stripe refund assessment: no hidden live action.
$contains($stripeAssessment, array('Integrated Stripe refund is not enabled', 'retained_reference_is_checkout_session_not_payment_intent_or_charge', 'provider_binding_is_test_mode_only', 'live_refund_execution_not_authorised', 'no_verified_refund_webhook_consequence', 'required_before_action'), 'Insufficient Stripe refund evidence must produce an explicit implementation assessment');
$assert(!str_contains($stripeAssessment, 'wp_remote_') && !str_contains($stripeAssessment, 'api.stripe.com') && !str_contains($stripeAssessment, 'curl_'), 'The assessment must never call Stripe or create a refund');
$contains($finance, array('Integrated Stripe refund · implementation assessment', 'Manual refunds', 'dzn_finance_refund', 'dzn_finance_refund_review', 'dzn_finance_refund_release'), 'Manual/offline refunds must remain a separate labelled path');
$assert(!str_contains($finance, 'dzn_finance_stripe_refund'), 'No unguarded Stripe refund action may be exposed');

// Teacher summary and workflow ordering.
$contains($finance, array('renderTeacherSummary($redesign', 'Completed classes', 'Teaching hours', 'Golden-hour bonus', 'Earned', 'Paid', 'Latest payment', 'Latest statement'), 'Teacher summary must show current/previous teaching, rate, bonus, earned, paid and latest statement');
$contains($studentRead, array('teacherSummaries', 'previousMonthForInstant', 'finance_lesson_snapshots', 'finance_golden_hour_details', 'payment_recorded'), 'Teacher summary must use Persian months and recorded snapshot/payment facts');

// Reporting population, currency and date basis: one concern across the three finance surfaces.
$statementRepository = $read('src/Core/Infrastructure/Repository/FinanceStatementRepository.php');
$ownerFollowup = $read('src/Core/Application/OwnerFollowupReadService.php');
$reportBasis = $read('src/Core/Application/Finance/Read/FinanceReportBasis.php');
$issuedReadStart = strpos($statementRepository, 'public function issuedWithTeacher');
$issuedReadEnd = strpos($statementRepository, 'public function byId');
$assert($issuedReadStart !== false && $issuedReadEnd !== false && $issuedReadEnd > $issuedReadStart, 'The unpaid statement read must remain locatable');
$issuedRead = substr($statementRepository, $issuedReadStart, $issuedReadEnd - $issuedReadStart);
$assert(!str_contains($issuedRead, "teacher.status='active'") && !str_contains($issuedRead, 'teacher.archived_at IS NULL'), 'An issued statement of an archived Teacher must not be dropped from the unpaid read');
$contains($issuedRead, array('statement.period_timezone', 'teacher.status teacher_status', 'teacher.archived_at teacher_archived_at'), 'The unpaid statement read must expose the statement timezone and the Teacher archive fact');
$contains($ownerFollowup, array("'archived' => \$archived", "'archived_label'", 'labelTimezone', 'policyTimezone', 'FinanceRule::UNSET_POLICY_KEY'), 'The owner follow-up must mark an archived Teacher and label the period from the recorded/policy timezone');
$unpaidReadStart = strpos($ownerFollowup, 'public function unpaidStatements');
$unpaidReadEnd = strpos($ownerFollowup, 'public static function labelTimezone');
$assert($unpaidReadStart !== false && $unpaidReadEnd !== false && $unpaidReadEnd > $unpaidReadStart, 'The unpaid statement read and its label clock must remain locatable');
$assert(!str_contains(substr($ownerFollowup, $unpaidReadStart, $unpaidReadEnd - $unpaidReadStart), "'Asia/Tehran'"), 'The owner follow-up must not silently default the statement label to Asia/Tehran');
$contains($reportBasis, array("EARNED_BASIS = 'occurrence_date'", "PAID_BASIS = 'payment_date'", 'function totalsByCurrency', 'function singleCurrency', 'function currencyState'), 'The reporting basis must declare the two date bases and the no-cross-currency rule');
$contains($studentRead, array('FinanceReportBasis::EARNED_BASIS', 'FinanceReportBasis::PAID_BASIS', "'earned_by_currency'", "'paid_by_currency'", 'golden.snapshot_version_reference'), 'Teacher earned and paid must keep their own basis and per-currency facts, including the effective golden-hour detail');
$assert(!str_contains($studentRead, "'latest_statement_currency' => \$statement ? (string)\$statement->currency : 'TOM'"), 'A missing statement currency must never become TOM');
$assert(!preg_match("/'(?:bonus|earned|paid)_minor'[^\n]*'TOM'/", $finance), 'The teacher summary must not hardcode TOM for earned, bonus or paid money');
$contains($finance, array('occurrence date', 'payment date', 'Per currency · never summed'), 'The teacher summary must label the earned/paid date basis and a mixed-currency figure');
$assert(!str_contains($finance, 'Earned minus paid'), 'No surface may subtract the occurrence-date earned figure from the payment-date paid figure');

// The pure basis rule: each figure keeps its date basis and currencies are never summed.
require_once $root . '/src/Core/Application/Finance/Read/FinanceReportBasis.php';
require_once $root . '/src/Core/Application/OwnerFollowupReadService.php';
$basis = \Delnavazan\Platform\Core\Application\Finance\Read\FinanceReportBasis::class;
$assert($basis::label('occurrence_date') === 'Occurrence date' && $basis::label('payment_date') === 'Payment date' && $basis::label('unknown') === '', 'Each figure must carry its declared date basis');
$mixedTotals = $basis::totalsByCurrency(array(
    array('currency' => 'AUD', 'paid_minor' => 1000),
    array('currency' => 'TOM', 'paid_minor' => 2500),
    array('currency' => 'AUD', 'paid_minor' => 500),
), array('paid_minor'));
$assert(count($mixedTotals) === 2 && $mixedTotals[0]['currency'] === 'AUD' && $mixedTotals[0]['paid_minor'] === 1500 && $mixedTotals[1]['currency'] === 'TOM' && $mixedTotals[1]['paid_minor'] === 2500, 'Two currencies must stay separate instead of being summed');
$assert($basis::singleCurrency($mixedTotals) === null && $basis::currencyState($mixedTotals) === 'mixed', 'A mixed-currency set must not resolve to one number');
$singleTotals = $basis::totalsByCurrency(array(array('currency' => 'AUD', 'earned_minor' => 10), array('currency' => 'AUD', 'earned_minor' => 5)), array('earned_minor'));
$assert($basis::singleCurrency($singleTotals) === 'AUD' && $singleTotals[0]['earned_minor'] === 15 && $basis::currencyState($singleTotals) === 'single', 'One currency may be totalled, and the state names it');
$assert($basis::currencyState(array()) === 'none', 'No facts must not be reported as a currency');
$followupClock = \Delnavazan\Platform\Core\Application\OwnerFollowupReadService::class;
$assert($followupClock::labelTimezone('Australia/Brisbane', 'Asia/Tehran') === 'Australia/Brisbane', 'The statement timezone must win for the label');
$assert($followupClock::labelTimezone('', 'Australia/Brisbane') === 'Australia/Brisbane', 'A statement without a recorded timezone must use the live policy');
$assert($followupClock::labelTimezone('', '', 'Asia/Tehran') === 'Asia/Tehran', 'Without a statement or policy timezone the Academy clock applies');
$assert($followupClock::labelTimezone('', '', '') === 'UTC', 'The last-resort label clock must be deterministic');
$assert($followupClock::labelTimezone('Not/AZone', 'Asia/Tehran') === 'Asia/Tehran', 'An invalid recorded identifier must be skipped, not rendered');

$before($finance, 'Preview eligible teachers</button>', 'Generate drafts</button>', 'Preview must precede generation');
$before($finance, 'Generate drafts</button>', 'Issue / publish reviewed drafts (', 'Generation must precede issue');
$before($finance, 'Issue / publish reviewed drafts (', 'Send to teachers (', 'Issue must precede send');
$contains($finance, array('Generate drafts</button><span class="description">Drafts only', 'This never issues or emails', 'Send to teachers', 'Send batch summary to staff', 'staff_summary_email', 'Send an administrative summary only'), 'Draft generation, issue, teacher send and staff summary must be separate actions');
$assert(strpos($finance, 'Generate drafts') < strpos($finance, 'Send to teachers'), 'Generating drafts must never be combined with sending email');
$contains($workflow, array('generateDrafts', 'function issue(', 'function send(', 'sendStaffSummary', 'function history(', 'manual_drafts', 'manual_issue', 'manual_send', 'staff_summary', 'statement_not_issued', 'This is an administrative batch summary'), 'Workflow service must preserve separate draft/issue/send/staff-summary states and history');
$contains($batch, array('persianPeriod', 'customPeriod', 'previewPeriod', 'runPeriod', 'missing', 'rates', 'bonus_minor', 'payable_amount_minor'), 'Batch service must support Persian/custom periods and preview detail');
$contains($batch, array("'custom_start'", "'custom_end'"), 'Custom statement periods must retain the operator-entered local dates');
$contains($workflow, array("'custom_start'", "'custom_end'"), 'Workflow results and history must retain custom local dates for retry');
$contains($finance, array("'custom_start'", "'custom_end'"), 'Custom period forms must post the operator-entered local dates');
$assert(!str_contains($finance, "substr((string)\$preview['period_start'], 0, 10)"), 'The custom period must not truncate a UTC boundary instant');
$assert(!str_contains($finance, "substr((string)(\$period['period_start'] ?? ''), 0, 10)"), 'Workflow period fields must not truncate a UTC boundary instant');
$repository = $read('src/Core/Infrastructure/Repository/FinanceStatementRepository.php');
$contains($repository, array("lesson.activity_type<>'test'"), 'Statement candidates and teachers with work must exclude test activity');
$contains($finance, array('Statement batch history', 'statement-batch-history', 'Preview / retry', 'individual failures'), 'Batch history must be collapsible and expose retry/failures');

// Persian scheduler and tests.
$contains($schedule, array('PersianCalendar', 'previousMonthForInstant', 'persian_month:', "mode' => 'draft_only'", 'never issues or emails'), 'The scheduler must use the previous completed Persian month, draft only, and be idempotent');
$contains($calendar, array('monthRange', 'previousMonthForInstant', 'isFirstDayOfMonth', 'isLeap', 'monthLength', 'Asia/Tehran'), 'Persian calendar must own month boundaries, leap years and Tehran time');
$assert(str_contains($platform, 'TeacherStatementScheduleService::register()'), 'The Persian statement scheduler must remain registered');

// Settings.
$settingsStart = strpos($finance, 'private static function renderSettings(');
$settingsEnd = strpos($finance, 'private static function renderTeacherSettings(');
$assert($settingsStart !== false && $settingsEnd !== false && $settingsEnd > $settingsStart, 'Settings and Teacher settings methods must remain locatable in order');
$assert(!str_contains(substr($finance, $settingsStart, $settingsEnd - $settingsStart), 'renderFinanceSummaryStrip'), 'Settings must not duplicate finance operational summaries');
$contains($finance, array('save_regional_pricing_bundle', 'regions[', 'introductory_mode', 'effective_from', 'dzn-finance-pricing-preview', 'Save regional pricing'), 'Regional pricing must be one shared-mode, effective-dated, previewed form');
$contains($regional, array('previewBundle', 'saveBundle', 'standardPrice', 'saveRegion'), 'The regional bundle must validate the whole form through the existing versioned writer');
$contains($finance, array('save_intro_payability', 'Introductory lessons are payable to the Teacher', 'Student introductory pricing is configured only in Regional pricing'), 'Teacher intro payability must be one distinct checkbox');
$contains($goldenRule, array('normalizeRules', 'assertNoOverlaps', 'golden_hour_period_overlap', 'effective_from'), 'Golden-hour rules must validate overlaps and retain row effective dates');
$contains($goldenRule, array('function effectiveRules(', 'self::rulesAt(', 'effective_from'), 'Golden-hour calculation must honour row rules and effective dates');
$contains($goldenPay, array('GoldenHourRule::effectiveBonus('), 'Golden-hour calculation must consume the shared effective-rule authority');
$contains($finance, array('golden_rules[', 'Local start', 'Local finish', 'Bonus %', 'Retire', 'Copy row'), 'Golden-hour settings must keep editable rows and their history');
$assert(str_contains($finance, 'overflow') || str_contains($finance, 'Overnight') || str_contains($finance, 'cross midnight'), 'Golden-hour UI must document overnight support');
$assert(!str_contains($general, 'INTRO_BOOKING_HORIZON') && !str_contains($general, 'dzn_general_booking_horizon'), 'Booking horizon must not remain a General Settings control');
$contains($policies, array('Introductory booking horizon', 'INTRO_BOOKING_HORIZON', 'academy scheduling rule', 'horizonConfiguration'), 'Booking horizon must live under Settings → Policies with its effective configuration');
$assert(!str_contains($finance, '<option value="INTRO_BOOKING_HORIZON"'), 'Finance must not keep the booking horizon as a selectable commercial policy');
$assert(str_contains($finance, "'reason_code' => 'finance_policy_update'"), 'Finance commercial policy saves must supply the controlled reason code the commercial authority requires');
$assert(!str_contains($finance, 'Stripe integration and safeguards'), 'Stripe configuration must be removed from Finance settings');
$contains($finance, array("current_user_can(ManualPaymentSettlementService::MANAGE_CAPABILITY)", "current_user_can('dzn_manage_refund_reviews')", "current_user_can('dzn_manage_finance_statements')", "current_user_can(TeacherStatementBatchWorkflowService::MANAGE_CAPABILITY)", "check_admin_referer('dzn_finance_statement_workflow')", "check_admin_referer('dzn_finance_receipts_report')"), 'Every new write/read surface must keep its capability and nonce gate');

// Academy ledger combines automatic and manual entries.
$contains($finance, array('Academy ledger', 'One append-only book for money held in Australia', 'Stripe and introductory payments post automatically', 'Manual invoice and cash entries', 'dzn_cashbook_record'), 'The Academy ledger must combine automatic source-linked entries with manual invoice entries');

// Custom-period round-trip: the operator local dates must rebuild the exact UTC boundaries.
require_once $root . '/src/Core/Application/Finance/FinanceRule.php';
require_once $root . '/src/Core/Support/PersianCalendar.php';
require_once $root . '/src/Core/Application/Finance/Statements/StatementPeriod.php';
require_once $root . '/src/Core/Application/Finance/Statements/TeacherStatementBatchService.php';
$periodService = (new ReflectionClass(\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementBatchService::class))->newInstanceWithoutConstructor();
$custom = $periodService->customPeriod('2025-01-01', '2025-01-31');
$assert($custom['period_start'] === '2024-12-31 20:30:00', 'A custom period must start at the Tehran midnight of the entered local start date');
$assert($custom['period_end'] === '2025-01-31 20:30:00', 'A custom period must end at the Tehran midnight after the entered inclusive local end date');
$assert($custom['custom_start'] === '2025-01-01' && $custom['custom_end'] === '2025-01-31', 'A custom period must retain the entered local dates');
$customAgain = $periodService->customPeriod($custom['custom_start'], $custom['custom_end']);
$assert($customAgain['period_start'] === $custom['period_start'] && $customAgain['period_end'] === $custom['period_end'], 'A preview/generate round-trip must not shift the custom period boundaries');

// The period timezone is bound once at construction and both statement entry points share the one
// conversion: the same operator local dates are the same UTC boundaries, whatever the zone.
$statementPeriodClass = \Delnavazan\Platform\Core\Application\Finance\Statements\StatementPeriod::class;
$boundPeriod = $periodService->customPeriod('2025-01-01', '2025-01-31', $statementPeriodClass::binding('Australia/Brisbane', 3));
$assert($boundPeriod['period_start'] === '2024-12-31 14:00:00' && $boundPeriod['period_end'] === '2025-01-31 14:00:00', 'A bound custom period must convert the entered local dates in its own zone');
$assert($boundPeriod['statement_timezone'] === 'Australia/Brisbane' && $boundPeriod['timezone_policy_version'] === 3, 'A bound period must carry its zone and exact policy version');
$operatorPeriod = $statementPeriodClass::fromLocalDates('2025-01-01', '2025-01-31', $statementPeriodClass::binding('Australia/Brisbane', 3));
$assert($operatorPeriod['start_utc'] === $boundPeriod['period_start'] && $operatorPeriod['end_utc'] === $boundPeriod['period_end'], 'The individual statement form and the batch workflow must produce identical UTC boundaries');
$assert(!str_contains($statementPeriodClass::label($boundPeriod['period_start'], $boundPeriod['period_end'], 'Australia/Brisbane'), 'Asia/Tehran'), 'A period label must render in the bound zone, never a fallback');

// The statement authority carries a constructed period's binding and never re-reads the policy at
// draft time, so a later policy version cannot change what an existing period means; the individual
// handler uses the one conversion rather than reading an operator date as a UTC midnight.
$assert(!str_contains($finance, 'statementDate('), 'The individual statement form must not read an operator date as a UTC midnight');
$assert(str_contains($finance, 'StatementPeriod::fromLocalDates('), 'The individual statement form must use the one period conversion');
$assert(str_contains($finance, 'carriedPeriodBinding'), 'A previewed period binding must be carried through generate/issue/send');
$statementService = $read('src/Core/Application/Finance/TeacherStatementService.php');
$assert(str_contains($statementService, 'supersessionBinding'), 'A supersession must inherit the period binding of the statement it replaces');
$assert(str_contains($statementService, 'StatementPeriod::bindingOf($binding)'), 'A draft must use the binding its period carried');
$assert(!str_contains($statementService, '$this->policies->resolve('), 'The statement authority must never re-resolve the timezone policy while drafting');
$assert(str_contains($statementService, 'StatementPeriod::label('), 'The statement period label must render in the bound period zone');

// Teacher statement disbursement and reversal authority.
$financeRule = $read('src/Core/Application/Finance/FinanceRule.php');
$migrator = $read('src/Core/Infrastructure/Migration/Migrator.php');
$reversal = $read('src/Core/Application/Finance/Statements/TeacherStatementReversalService.php');
$payment = $read('src/Core/Application/Finance/Statements/TeacherStatementPaymentService.php');
$correction = $read('src/Core/Application/Finance/FinanceCorrectionService.php');
$payability = $read('src/Core/Application/Finance/LessonPayabilityService.php');
$operatorCopy = $read('src/Admin/OperatorRefusalCopy.php');
$teacherRead = $read('src/Core/Application/Finance/Read/TeacherStatementReadService.php');
$workspace = $read('src/Core/Application/TeacherWorkspaceReadService.php');
$adminRead = $read('src/Core/Application/Finance/Read/FinanceAdminReadService.php');
$contains($financeRule, array('reverse_payment', 'reversed', 'payment_reversed', 'statement_reversal_required'), 'Teacher statement vocabulary must declare reversal states, event and refusal');
$contains($migrator, array('085_teacher_statement_disbursements', 'install_teacher_statement_disbursements', 'verify_teacher_statement_disbursements_schema', 'account_label', 'reverses_event_id', 'reverses_event'), 'The disbursement migration must add the append-only payment columns and their index');
$contains($reversal, array('class TeacherStatementReversalService', 'payment_reversed', 'reverses_event_id', "state!=='paid'", 'reversePayment'), 'A paid statement must reverse through an append-only, version-checked event');
$disbursementAuthority = $read('src/Core/Application/Finance/Statements/TeacherStatementDisbursementAuthority.php');
$contains($disbursementAuthority, array(
    "STATEMENT_CAPABILITY = 'dzn_manage_finance_statements'",
    "DISBURSEMENT_CAPABILITY = 'dzn_manage_teacher_statement_disbursements'",
    'public static function canDisburse',
    'public static function requireDisbursement',
), 'Teacher disbursement must require statement management and the dedicated statement disbursement capability');
$assert(!str_contains($disbursementAuthority, 'dzn_manage_payment_execution'), 'Teacher disbursement must not require broad payment execution');
$contains($payment, array('TeacherStatementDisbursementAuthority::requireDisbursement()'), 'Recording a settlement must require the disbursement authority, not statement management alone');
$contains($reversal, array('TeacherStatementDisbursementAuthority::requireDisbursement()'), 'Reversing a settlement must require the disbursement authority, not statement management alone');
$contains($finance, array('TeacherStatementDisbursementAuthority::canDisburse()', 'Teacher statement disbursement authority is required to record a settlement', 'Teacher statement disbursement authority is required to reverse a settlement'), 'The Mark-paid and Reverse-payment controls must render only for an operator holding the dedicated statement disbursement authority');
$contains($repository, array('function reversalFor', 'function reversePayment', 'function statementsForLesson'), 'The statement repository must expose reversal and lesson-in-statement lookups');
$contains($payment, array('account_label', 'note', 'amount_minor', 'currency', 'method_code'), 'A recorded payment must persist its amount, currency, method and account label');
$contains($finance, array('reverse_payment', 'reversal_reference', 'payment_account_label', 'payment_note', 'statement_reversed'), 'The admin must offer payment details and an append-only reversal action');
$contains($correction, array('statement_reversal_required', 'paid'), 'A paid statement must block snapshot correction until its payment is reversed');
$contains($payability, array('statement_reversal_required', 'statementsForLesson'), 'A paid statement must block payability override until its payment is reversed');
$contains($operatorCopy, array('statement_reversal_required'), 'The reversal refusal must have an operator-facing sentence');
$contains($teacherRead, array('payment_amount_minor', 'reversed_at', 'reversal_note'), 'The teacher statement read must expose payment and reversal facts');
$contains($workspace, array('payment_reversed', 'Payment reversed'), 'The teacher workspace must show a reversed payment state');
$contains($adminRead, array('payment_reversed', 'COALESCE(event.amount_minor'), 'The admin payment report must net reversals');
$contains($studentRead, array('Payment reversed'), 'The admin redesign must label a reversed statement');

echo "finance-clarity-redesign-contract: OK\n";
