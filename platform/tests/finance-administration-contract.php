<?php
/**
 * Source contract for the consolidated Finance administration redesign.
 *
 * This is a WordPress-free guard for the navigation shape, migration, single pricing
 * authority, Toman teacher default, safe statement template and public-price reuse.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': ' . $needle);
};

$finance = $read('src/Admin/Controller/FinanceAdminController.php');
$shell = $read('src/Admin/Controller/AdminShellController.php');
$menu = $read('src/Admin/Controller/Menu.php');
$platform = $read('delnavazan-platform.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$pricing = $read('src/Core/Application/Finance/Pricing/RegionalPricingService.php');
$rule = $read('src/Core/Application/Finance/Pricing/RegionalPricingRule.php');
$money = $read('src/Core/Application/Finance/Pricing/PricingMoney.php');
$settings = $read('src/Core/Application/Finance/FinanceSettingsService.php');
$template = $read('src/Core/Application/Finance/Statements/StatementTemplateRule.php');
$catalogue = $read('src/Core/Application/CommercialCatalogueService.php');
$themePricing = $read('../theme/inc/pricing.php');

// Exactly five Finance tabs: the four existing tabs plus the read-only Financial management view.
$contains($finance, array(
    "const TAB_PAYMENTS = 'payments'", "const TAB_LEDGER = 'ledger'",
    "const TAB_STATEMENTS = 'statements'", "const TAB_MANAGEMENT = 'management'", "const TAB_SETTINGS = 'settings'",
    "self::TAB_PAYMENTS => 'Student payments'", "self::TAB_STATEMENTS => 'Teacher payments'",
    "self::TAB_LEDGER => 'Academy ledger'", "self::TAB_MANAGEMENT => 'Financial management'", "self::TAB_SETTINGS => 'Settings'",
    "'student-payments' => self::TAB_PAYMENTS", "'teacher-payments' => self::TAB_STATEMENTS",
    "'manual-ledger' => self::TAB_LEDGER", "'central-ledger' => self::TAB_LEDGER",
    "'financial-management' => self::TAB_MANAGEMENT", "'finance-management' => self::TAB_MANAGEMENT",
), 'Finance must expose exactly the five required visible tabs in order while preserving old tab parameters');
$assert(strpos($finance, "self::TAB_PAYMENTS => 'Student payments'") < strpos($finance, "self::TAB_STATEMENTS => 'Teacher payments'")
    && strpos($finance, "self::TAB_STATEMENTS => 'Teacher payments'") < strpos($finance, "self::TAB_LEDGER => 'Academy ledger'")
    && strpos($finance, "self::TAB_LEDGER => 'Academy ledger'") < strpos($finance, "self::TAB_MANAGEMENT => 'Financial management'")
    && strpos($finance, "self::TAB_MANAGEMENT => 'Financial management'") < strpos($finance, "self::TAB_SETTINGS => 'Settings'"), 'The five visible Finance tabs must be ordered Student payments, Teacher payments, Academy ledger, Financial management, Settings');
$assert(substr_count($finance, 'self::TAB_') >= 10, 'All five tabs must be reachable');
$assert(!str_contains($finance, 'dzn-commercial-catalogue'), 'Ordinary pricing must not navigate to a separate catalogue page');
$contains($shell, array(
    "'finance' => ['Finance'",
    "['Finance', 'dzn-finance', Menu::FINANCE_WORKSPACE_CAP, ['tab' => 'payments']]",
), 'Finance must have one visible destination');
$assert(!str_contains($shell, "['Teacher rates (temporary)'") && !str_contains($shell, "['Finance policies'"), 'Redundant Finance navigation entries must be removed');
$contains($menu, array('FINANCE_WORKSPACE_CAP', "'dzn_view_finance_authority'", "'dzn_view_payment_execution_authority'", "'dzn_view_cash_ledger'", "'dzn_manage_commercial_catalogue'"), 'Finance navigation must delegate to existing capabilities');
$contains($finance, array('current_user_can(Menu::FINANCE_WORKSPACE_CAP)', "check_admin_referer('dzn_finance_settings')", "current_user_can('dzn_view_payment_execution_authority')", "current_user_can('dzn_view_cash_ledger')", "current_user_can('dzn_view_finance_authority')"), 'Every Finance surface must stay capability- and nonce-gated');
$contains($finance, array(
    '$financeView = current_user_can(\'dzn_view_finance_authority\')',
    '$teacherAuthority = $financeView || current_user_can(FinanceSettingsService::MANAGE_TEACHER_RATE_CAPABILITY)',
    '$policyAuthority = $financeView || current_user_can(\'dzn_manage_finance_policies\')',
    'catalogue-only operator must never see them',
    'if ($teacherAuthority) self::renderTeacherSettings',
    'if ($policyAuthority) self::renderPolicySettings',
), 'Finance settings must separate catalogue pricing from Teacher pay, policy and golden-hour authority');
$assert(!str_contains($finance, "if (!current_user_can('dzn_view_finance_authority') && !current_user_can(RegionalPricingService::MANAGE_CAPABILITY))"), 'Catalogue-only access must not open every Finance settings section');

// Additive migration and rollback-safe preservation.
$assert(str_contains($platform, "DZN_PLATFORM_SCHEMA_VERSION', '68'"), 'Schema version must include all current additive migrations');
$contains($migration, array(
    "'049_finance_administration'", 'install_finance_administration', 'verify_finance_administration_schema',
    "'050_intro_payment_authority'", 'install_intro_payment_authority', 'verify_intro_payment_authority_schema',
    "'051_teacher_rate_origin'", 'install_teacher_rate_origin', 'verify_teacher_rate_origin_schema', 'rate_origin', 'origin_setting_version',
    'finance_regional_prices', 'finance_settings', 'intro_payment_obligations', 'intro_checkout_sessions', 'intro_payment_events',
    'UNIQUE KEY region_active(region_code,active_slot)', 'UNIQUE KEY setting_active(setting_key,active_slot)',
    "COUNT(DISTINCT price.currency)", "COUNT(DISTINCT price.amount_minor)",
), 'Migration must be additive, versioned and conflict-safe');
$assert(str_contains($migration, 'if((int)$region->currencies!==1||(int)$region->amounts!==1||(int)$region->amount_minor<1)continue;'), 'Migration must skip conflicting or ambiguous prices instead of silently choosing one');
$assert(!str_contains($migration, 'DELETE FROM {$p}commercial_prices') && !str_contains($migration, 'DROP TABLE'), 'Migration must not delete financial history');

// One regional student price, converted exactly, kept in step with commercial snapshots.
$contains($pricing, array(
    'activeForRegion', 'saveRegion', 'syncProducts', 'assertProductPriceAllowed',
    'RegionalPricingRule::standardPrice', 'PricingMoney::format', 'ensureProductPrice',
    'standard_amount_minor', 'introductory_amount_minor', 'operator_decision', 'defaultRegion',
), 'Regional pricing service must own the authoritative amount, intro configuration and USD default');
$assert(!str_contains($pricing, '250') && !str_contains($pricing, '150'), 'No hardcoded public price may remain in the pricing authority');
$contains($money, array('toMinor', 'fromMinor', 'minorDigits', 'TOM', 'Persian/Arabic'), 'Money conversion must handle exact minor units and Persian digits');
$contains($rule, array('REGIONS', 'COUNTRY_TO_REGION', 'DEFAULT_REGION', 'regionForCountry', 'INTRO_FREE', 'INTRO_PAID', 'currency_region_mismatch'), 'Regional and introductory rules must be structural and preserved');
$assert(str_contains($rule, "DEFAULT_REGION = 'US'"), 'A country without a linked regional price must default to US dollars.');

// `effective_from` is an activation gate, not a label. A regional price is selected by the interval
// that contains the evaluation instant, so a future-dated price is never charged early and a
// backdated change stays a new version instead of rewriting the one a quote was priced in.
$pricingRepo = $read('src/Core/Infrastructure/Repository/RegionalPricingRepository.php');
$contains($pricingRepo, array(
    'public function effectiveAt', 'public function effectiveAll',
    'effective_from<=%s', '(effective_until IS NULL OR effective_until>%s)',
    'public function supersede',
), 'A regional price must be selected by its declared effective interval, and a change must close rather than rewrite history');
$contains($rule, array('public static function instant', 'public static function effectiveAt', 'public static function selectEffective'), 'The effective-interval rule must be one testable, shared rule');
$contains($pricing, array('public function activeForRegion(string $regionCode, ?string $asOf = null)', 'RegionalPricingRule::instant'), 'Every regional price read must resolve at an explicit evaluation instant');
$introPricing = $read('src/Core/Application/Finance/Pricing/IntroPricingService.php');
$assert(!str_contains($introPricing, 'snapshot_sequence=1'), 'Introductory pricing must read the latest contact snapshot, never the superseded first one');
$contains($introPricing, array(
    'ORDER BY latest.snapshot_sequence DESC,latest.id DESC LIMIT 1',
    'activeForRegion($region, $instant)', 'price_id', 'price_effective_from', 'contact_snapshot_id', 'priced_at',
), 'Introductory pricing must price from the latest snapshot at the quote instant and name the selected price version');
$introCheckoutUnit = $read('src/Core/Application/Finance/Intro/IntroCheckoutInitiationService.php');
$assert(!str_contains($introCheckoutUnit, 'RegionalPricingService') && !str_contains($introCheckoutUnit, 'IntroPricingService'), 'Checkout must charge the recorded obligation and never re-resolve a regional price');

$contains($introPricing, array('RegionalPricingRule::regionForCountry'), 'Teacher acceptance must resolve the same USD default as presentation.');
$postIntro = $read('src/Core/Application/PostIntroPreparationService.php');
$contains($postIntro, array('RegionalPricingRule::regionForCountry'), 'Post-intro finance must resolve the same USD default as presentation.');
$assert(!str_contains($postIntro, 'EU_COUNTRIES'), 'Post-intro finance must not keep a second, divergent country-to-region table.');
$contains($catalogue, array('RegionalPricingService', 'assertProductPriceAllowed', 'ensureProductPrice'), 'Catalogue and checkout price resolution must use the shared authority');
$catalogueController = $read('src/Admin/Controller/CommercialCatalogueController.php');
foreach (array('name="operator_key"', 'name="amount_minor"', 'name="evidence_at"', 'staff_record') as $forbiddenField) $assert(!str_contains($catalogueController, $forbiddenField), 'Ordinary catalogue administration must not expose technical field: ' . $forbiddenField);
$assert(!str_contains($read('src/Core/Application/CatalogueService.php'), 'paid_introductory_lesson_unsupported'), 'Introductory pricing must not be rejected by instrument setup');
$contains($themePricing, array('RegionalPricingService', 'publicConfig', 'dzn_theme_introductory_pricing_note', 'defaultRegion'), 'Homepage must read the authoritative price and its USD default');
$contains($read('../theme/assets/js/pricing-region.js'), array('config.defaultRegion', 'showDefault'), 'The public price ledger must present the USD default when the visitor has no linked regional price');
$assert(!str_contains($themePricing, "amount' => 250") && !str_contains($themePricing, "'display' => 'A$250'"), 'Homepage must not keep hardcoded prices');
$assert(!str_contains($read('../theme/patterns/homepage-editorial.php'), '۲۵۰ دلار آمریکا'), 'Homepage markup must not keep a hardcoded fallback price');

// Teacher compensation: Toman global default and explicit overrides.
$contains($settings, array(
    'TEACHER_GLOBAL_RATE_KEY', 'template_version', 'TEACHER_CURRENCY', 'TEACHER_CURRENCY = ', "'TOM'",
    'saveGlobalTeacherRate', 'saveTeacherRate', 'resumeGlobalTeacherRate', 'markOverride', 'TeacherRateService',
), 'Teacher global Toman rate and per-Teacher override must use the existing rate authority');
$assert(str_contains($settings, 'public function markOverride(int $teacherId, string $reason): void') && str_contains($settings, "FinanceSupport::requireCapability(self::MANAGE_TEACHER_RATE_CAPABILITY);\n        \$this->recordOverride(\$teacherId, \$reason);"), 'An override marker must require the rate capability, an authenticated actor and an explicit reason; no public unguarded write may remain');
$assert(str_contains($settings, 'OVERRIDE_REASONS') && str_contains($settings, 'teacher_rate_override_reason_invalid') && str_contains($settings, 'recordActivationOverride'), 'Override reasons must be a controlled set and the activation consequence must use its own guarded path');
$assert(!str_contains($settings, 'public function markOverride(int $teacherId): void'), 'The old unguarded override write must be gone');
$contains($finance, array('Global default', 'Teacher-specific rate', 'Amount per session (Toman)', 'Toman', 'resume_global_teacher_rate', 'Advanced · course-specific override'), 'Settings must expose a compact Toman global default, teacher-specific override and preserved advanced course override');

// Statement template editor: safe, presentation-only, reset and placeholders.
$contains($template, array('sanitizeHtml', 'sanitizeCss', 'safeUrl', 'DEFAULT_HEADER', 'DEFAULT_BODY', 'DEFAULT_FOOTER', 'PLACEHOLDERS', 'LESSON_PLACEHOLDERS'), 'Template must be sanitised, defaulted and documented');
$contains($finance, array('Statement template and sample', 'Sample statement and placeholders', 'logo_url', 'Reset to default template', 'dzn-finance-live-preview', 'Print / open'), 'Template settings must include collapsed sample/placeholders, editor, live preview, validation, default and reset');
$assert(str_contains($template, 'script|style|iframe|object|embed|form') && str_contains($template, 'javascript'), 'Template sanitizer must explicitly block scripts and unsafe URLs');

// Stripe and finance policies are consolidated without changing security or commercial rules.
$contains($finance, array('Finance policies', 'save_finance_policy', 'save_commercial_policy', 'Structural accounting invariants are not configurable'), 'Finance policies remain in Settings');
$contains($read('src/Admin/Controller/IntegrationControlPlaneController.php'), array('stripeSettingsContent', 'dzn-stripe-environment', 'redirectStripe'), 'Stripe configuration must live in Integrations');
$assert(!str_contains($finance, 'sk_live_') && !str_contains($finance, 'sk_test_'), 'Secret keys must never be embedded in the Finance UI');

// Academy ledger automation and manual coexistence.
// Paid introductory payment lifecycle.
$intro = $read('src/Core/Application/Finance/Intro/IntroPaymentService.php');
$introRepo = $read('src/Core/Infrastructure/Repository/IntroPaymentRepository.php');
$introCheckout = $read('src/Core/Application/Finance/Intro/IntroCheckoutInitiationService.php');
$teacherResponse = $read('src/Core/Application/BookingTeacherResponseService.php');
$projection = $read('src/Integrations/BookingCalendarProjectionService.php');
$intake = $read('src/Core/Application/PaymentExecution/PaymentEventIntakeService.php');
$studentController = $read('src/Portals/StudentCheckoutController.php');
$portalRead = $read('src/Portals/PortalAuthenticatedReadService.php');
$contains($intro, array('STATE_PENDING', 'STATE_PAID', 'STATE_REFUNDED', 'ensureObligation', 'recordProviderEvent', 'payment_succeeded', 'payment_failed', 'refund_recorded', 'intro_payment_amount_mismatch', 'confirmPaidBooking', 'assertPaidSlotAvailable', 'transitionConfirmation'), 'Paid intro must create an idempotent obligation and settle only verified provider evidence');
$contains($introRepo, array('booking_request_confirmations', 'payment_due_at', 'transitionConfirmation'), 'The intro payment repository must own the confirmation settlement and payment deadline');
$contains($introCheckout, array('IntroCheckoutInitiationService', 'checkout.stripe.com', 'activeSession', 'providerIdempotencyKey', 'storeReferences', 'intro_obligation_uid'), 'Paid intro Checkout must reuse the Stripe adapter and prevent duplicate sessions');
$contains($introCheckout, array('creationLapsed', 'provider_creation_lapsed', 'CREATION_WINDOW_SECONDS'), 'A stale creating intro attempt must be closed and replaced so payment cannot be blocked forever');
$contains($teacherResponse, array('IntroPricingService', 'IntroPaymentService', 'awaiting_payment', 'intro_payment_student_required'), 'Teacher acceptance must stop at a payment gate for paid introductions');
$assert(str_contains($teacherResponse, 'awaiting_payment') && !str_contains($teacherResponse, "state'=>'pending_projection'"), 'Paid acceptance must not project Calendar/Meet before payment');
$contains($projection, array("awaiting_payment", 'intro_payment_required'), 'Calendar projection must refuse a paid intro before payment');
$contains($intake, array('DZN-INTRO-', 'translateIntro', 'IntroPaymentService', 'duplicate_provider_event'), 'The existing verified Stripe webhook must route intro references without entering R1');
$contains($studentController, array("'/student/intro-checkout'", "'/student/intro-checkout-status'", 'IntroCheckoutInitiationService', 'IntroCheckoutReturnReadService'), 'Student portal must expose owner-bound intro Checkout and status routes');
$contains($portalRead, array('intro_payment_obligations', 'intro_payment', 'payment_required', 'confirmation_state'), 'Student portal must expose the paid intro state and retryable action');
$contains($finance, array('Introductory lesson payments', 'introPaymentCounts', 'introPayments', 'last_event_kind', 'Awaiting payment'), 'Finance Payments must show paid introductory obligations and provider events');
$contains($read('../theme/assets/js/intro-checkout.js'), array('student/intro-checkout', 'intro_obligation_uid', 'data.redirect_url', 'dzn-intro-status'), 'Portal intro payment UI must be identifier-only and redirect to Stripe Checkout');
$contains($read('../theme/template-parts/portal/booking-requests.php'), array('data-dzn-intro-checkout', 'data-dzn-intro-status', 'obligation_uid', 'intro_payment'), 'Portal booking request must render the paid intro action without exposing amount/currency inputs');

// Automatic teacher-rate inheritance.
$contains($migration, array('UNIQUE KEY teacher_scope_slot(teacher_id,scope_kind,course_scope_id,active_slot)', 'UNIQUE KEY command_key_digest(command_key_digest)'), 'Teacher-rate concurrency must fail closed through the existing active-scope and command-key uniqueness');
$contains($read('src/Core/Application/Finance/TeacherRateInheritanceService.php'), array('applyForTeacher', 'globalTeacherRate', 'overrides', 'TeacherRateService', 'TEACHER_CURRENCY', 'already_inherited', 'existing_rate_preserved', 'activationInstant', 'activated_at', 'teacher_not_activated', 'rate_origin', 'global_inherited', '->later('), 'Newly activated Teachers must inherit the global Toman rate without replacing explicit overrides or backdating before activation');
$contains($read('src/Core/Application/Finance/FinanceSettingsService.php'), array('rate_origin', 'origin_setting_version', 'inheritedCurrent', 'liveTeacherRate', 'activationInstant'), 'Global saves must use provenance and activation eligibility rather than amount/effective-date matching');
$assert(!str_contains($read('src/Core/Infrastructure/Repository/TeacherRateRepository.php'), 'updated_by=%d'), 'Teacher-rate interval closure must not write a non-existent updated_by column');
$contains($read('src/Core/Application/TeacherOnboardingService.php'), array("do_action( 'dzn_teacher_activated'", "decision === 'approve'"), 'The authoritative onboarding approval must emit the activation event');
$contains($platform, array('dzn_teacher_activated', 'TeacherRateInheritanceService', 'dzn_teacher_rate_inheritance_failed'), 'Runtime must apply rate inheritance on activation and expose failures');
// Activation inheritance is a system consequence of an approval the onboarding authority already
// owns. It therefore gets its own narrow seam over the existing record command instead of borrowing
// the operator-only rate capability, and it may only ever record an inherited origin.
$rateService = $read('src/Core/Application/Finance/TeacherRateService.php');
$contains($rateService, array(
    'recordInherited', 'Only an inherited rate may be materialised here',
    'Only an inherited teacher-scope rate may be materialised here',
    'INHERITANCE_CAPABILITY', "'dzn_manage_onboarding'",
    'private function write(', 'assertIntervalFree', 'rate_effective_from_precedes_snapshot',
    "if(\$existing=\$this->rates->command(\$digest))return \$this->replay(\$existing,\$payload,'record');",
), 'Activation inheritance must reuse the record command, the interval proof and the snapshot-instant guard through a narrowly scoped inherited seam');
$assert(substr_count($rateService, 'FinanceSupport::requireCapability(self::CAPABILITY)') >= 2, 'Operator rate commands must keep their own capability gate after the shared write extraction');
$inheritance = $read('src/Core/Application/Finance/TeacherRateInheritanceService.php');
$contains($inheritance, array('recordInherited(', 'single materialisation point', 'converge on the existing row'), 'Activation must materialise a real inherited rate through the inherited seam');
$assert(!str_contains($inheritance, '->record('), 'Activation inheritance must not borrow the operator-only record authority');
$contains($read('src/Core/Application/Finance/Read/FinanceAdminRedesignReadService.php'), array(
    'rate_origin', "'Global default'", "'Teacher-specific'", "'Global default (not yet applied)'",
), 'The Finance summary must label an inherited row as the global default it is and must not present an unapplied default as a recorded base rate');

// §7.1/§7.4 interval admissibility is one strict half-open proof, and it is executable here: adjacent
// intervals compose, a genuine overlap is refused, gap fill after an explicit closure is admissible,
// and the backdating guard fires only where the new interval would rewrite authority a committed
// snapshot already locked. Pure and WordPress-free, so the edges are proved without a database.
require_once $root . '/src/Core/Application/Finance/TeacherRateIntervalRule.php';
$intervalRule = 'Delnavazan\Platform\Core\Application\Finance\TeacherRateIntervalRule';
$intervalRow = static fn(string $from, ?string $until, ?int $slot = null) => (object) array('effective_from' => $from, 'effective_until' => $until, 'active_slot' => $slot);
$predecessorInterval = $intervalRow('2026-01-01 00:00:00', '2026-03-01 00:00:00');
$successorInterval = $intervalRow('2026-03-01 00:00:00', '2026-05-01 00:00:00');
$assert($intervalRule::conflicts('2026-03-01 00:00:00', null, $predecessorInterval) === false, 'A successor that begins exactly at its predecessor end must fill the gap instead of overlapping it');
$assert($intervalRule::conflicts('2026-02-28 00:00:00', null, $predecessorInterval) === true, 'A successor that begins one day inside its predecessor must still be a refused overlap');
$assert($intervalRule::conflicts('2026-01-01 00:00:00', null, $predecessorInterval) === true, 'A successor may never re-open its predecessor own start instant');
$assert($intervalRule::overlaps('2026-01-01 00:00:00', '2026-03-01 00:00:00', $successorInterval) === false, 'A closure may land exactly on the next interval start');
$assert($intervalRule::overlaps('2026-01-01 00:00:00', '2026-03-02 00:00:00', $successorInterval) === true, 'A closure that cuts one day into the next interval must be refused');
$assert($intervalRule::overlaps('2026-01-31 00:00:00', '2026-03-31 00:00:00', $successorInterval) === true, 'A closure that swallows the next interval must be refused');
$liveOpenInterval = $intervalRow('2026-01-01 00:00:00', null, 1);
$assert($intervalRule::conflicts('2026-03-01 00:00:00', null, $liveOpenInterval) === false, 'The live row is truncated by the successor that supersedes it, so it never blocks a legitimate succession');
$assert($intervalRule::conflicts('2025-12-01 00:00:00', null, $liveOpenInterval) === true, 'An open-ended live row still reaches past a candidate that begins before it');
$assert($intervalRule::overlaps('2026-03-01 00:00:00', '2026-05-01 00:00:00', $predecessorInterval) === false
    && $intervalRule::overlaps('2026-01-01 00:00:00', '2026-03-01 00:00:00', $successorInterval) === false, 'Adjacent intervals must compose into one continuous half-open timeline, each side reaching the shared boundary without covering it');
$teacherLock = (object) array('snapshot_instant_utc' => '2026-04-10 00:00:00', 'scope_kind' => 'teacher', 'course_scope_id' => 0);
$courseLock = (object) array('snapshot_instant_utc' => '2026-04-10 00:00:00', 'scope_kind' => 'teacher_course', 'course_scope_id' => 9);
$assert($intervalRule::rewritesLockedInstant(array($teacherLock), 'teacher', 0, '2026-02-01 00:00:00') === true, 'A teacher rate backdated over a locked teacher instant must be refused');
$assert($intervalRule::rewritesLockedInstant(array($teacherLock), 'teacher', 0, '2026-04-10 00:00:00') === true, 'A rate that begins exactly at a locked instant covers it and must be refused');
$assert($intervalRule::rewritesLockedInstant(array($teacherLock), 'teacher', 0, '2026-05-01 00:00:00') === false, 'A backdated interval that intersects no locked instant must stay admissible');
$assert($intervalRule::rewritesLockedInstant(array($courseLock), 'teacher', 0, '2026-02-01 00:00:00') === false, 'A course-scope lock must not block the broader teacher scope it never resolved');
$assert($intervalRule::rewritesLockedInstant(array($courseLock), 'teacher_course', 9, '2026-02-01 00:00:00') === true, 'A course rate backdated over a lock its own Course won must be refused');
$assert($intervalRule::rewritesLockedInstant(array($courseLock), 'teacher_course', 7, '2026-02-01 00:00:00') === false, 'Another Course lock is not rewritten by an unrelated course rate');
$assert($intervalRule::rewritesLockedInstant(array($teacherLock), 'teacher_course', 7, '2026-02-01 00:00:00') === true, 'A course rate backdated over a teacher-wide lock would take the instant over and must be refused');
$assert($intervalRule::rewritesLockedInstant(array(), 'teacher', 0, '2026-02-01 00:00:00') === false, 'A Teacher with no snapshot has no locked authority to protect');
$contains($rateService, array(
    'TeacherRateIntervalRule::conflicts($effectiveFrom,null,$row)',
    'TeacherRateIntervalRule::overlaps($rowStart,$bound,$row)',
    'TeacherRateIntervalRule::rewritesLockedInstant($locked,$scopeKind,$courseScopeId,$effectiveFrom)',
    'lockedAuthority', 'if($predecessorEnd===null){',
), 'The rate registry must judge every edge through the one half-open proof, guard backdating against the authority a snapshot locked, and never close an already-closed predecessor twice');
$assert(!str_contains($rateService, 'max($consumed)'), 'The backdating guard must not collapse to the newest snapshot instant of the whole Teacher');

$contains($finance, array('One append-only book for money held in Australia', 'Stripe and introductory payments post automatically', 'Manual invoice and cash entries', 'Reconciliation', 'Not reconciled'), 'The academy ledger must combine source-linked automatic entries with manual invoice entries');
$contains($finance, array('dzn_cashbook_record', 'wp_nonce_field(\'cashbook_record\')'), 'Manual ledger entry must reuse the existing cashbook command and nonce');
$contains($finance, array('source_gross_minor', 'source_fee_minor', 'source_net_minor', 'fee_state', 'invoice_reference'), 'The ledger must show source provenance, fee breakdown and invoice metadata');

// Instalment schedule visibility stays read-only and uses stored obligations.
$financeRead = $read('src/Core/Application/Finance/Read/FinanceAdminReadService.php');
$contains($financeRead, array('instalmentSchedules', "plan_kind='two_instalments'", 'actionableOfferSql', "offer_row.state='accepted'", "offer_row.state='issued'", 'offer_row.expires_at>UTC_TIMESTAMP()', 'outstanding_minor', 'commercial_obligation_settlements'), 'Instalment schedules must read stored offers, obligations and settlements and exclude closed or time-lapsed offers from receivables');
$contains($finance, array('instalmentScheduleGroups', 'Only actual two-instalment arrangements', 'Paid', 'Scheduled', 'Instalment</th>', 'Status</th>', 'Applied discount:', 'dzn-finance-pill--soon', 'dzn-finance-pill--urgent'), 'Instalment schedules must show only actual arrangements grouped per student with Paid/Scheduled status and conditional discounts');
$contains($finance, array('renderInstalmentSchedules', 'instalment-schedules', 'Instalment schedules', 'Outstanding', 'Before Lesson 7', 'inst_state', 'inst_paged', 'Enrolments and instalments', 'Status'), 'Finance Payments must expose read-only instalment schedules and outstanding balances');
$readOnly = substr($financeRead, strpos($financeRead, 'public function instalmentSchedules'), strpos($financeRead, 'public function introPaymentCounts') - strpos($financeRead, 'public function instalmentSchedules'));
$assert(preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $readOnly) !== 1, 'Instalment visibility must never write financial state');
$assert(strpos($readOnly, 'FinanceSupport::requireCapability') !== false, 'Instalment visibility must retain the payment view capability');

// The teacher self-service statement email reports success from the explicit enqueue outcome and reads
// the statement through the Teacher own-statement seam; it never widens the finance-admin capability.
$statementController = $read('src/Admin/Controller/FinanceStatementController.php');
$statementEmail = $read('src/Core/Application/Finance/Statements/TeacherStatementEmailService.php');
$statementRead = $read('src/Core/Application/Finance/Read/TeacherStatementReadService.php');
$contains($statementController, array(
    'TeacherStatementEmailService::uiStatus($result)',
    '->enqueueOwn($statementId)',
    "check_admin_referer('dzn_teacher_statement_email')",
), 'The teacher statement email action must report the shared enqueue outcome');
$assert(!str_contains($statementController, "['ok']"), 'The teacher statement email action must not assume an ok result key');
$assert(substr_count($statementController, "'dzn_view_finance_authority'") === 1, 'The teacher statement email action must not require the finance-admin view capability');
$contains($statementEmail, array(
    "'queued' => \$queued, 'reason' => \$reason, 'intent_id' => \$intentId",
    'public static function uiStatus',
    'public function enqueueOwn',
    'private function loadOwnStatement',
    'hasOwnTeacherAuthority',
), 'The statement email service must expose queued/reason/intent_id/state and resolve the Teacher own-statement seam');
$assert(!str_contains($statementEmail, "'ok' =>"), 'The statement email outcome must never carry an ok key');
$contains($statementRead, array(
    'public function ownStatement',
    'private function ownTeacherId',
    'public function ownTeacherIdentity',
    'FinanceSupport::requireCapability(self::CAPABILITY)',
), 'The statement read seam must keep the administrator path capability-protected beside the own-statement path');

// An open Finance exception must be resolvable from the admin, through the audited service, and a
// run must still repair nothing. See OPS-24.
$reconciliation = $read('src/Admin/Controller/FinanceReconciliationController.php');
$contains($reconciliation, array(
    "add_action('admin_post_'.self::RESOLVE_ACTION",
    'FinanceReconciliationService',
    'resolveException',
    "check_admin_referer(self::RESOLVE_ACTION)",
    "current_user_can('dzn_manage_finance_statements')",
    'resolution_note',
), 'An open Finance exception must be resolvable through the audited reconciliation authority');
$assert(!str_contains($reconciliation, '$wpdb->update') && !str_contains($reconciliation, '$wpdb->insert'), 'The reconciliation surface must not write exception rows directly');
$contains($reconciliation, array(
    'Retry snapshot capture',
    'Resolve without repair',
    'does not create a snapshot',
    'correct that Finance blocker',
    'reference_code',
    'safe_detail',
    'occurrence_count',
    'last_seen_at',
    'Retry needs a Lesson ID',
    'missingSnapshotWithoutLesson',
    'no Lesson ID is recorded',
    'finance_snapshot_retry_statement_scoped',
    'Statement-scoped exception; Retry cannot clear it',
    'exception_not_cleared',
    'Open exceptions are grouped by Teacher and affected financial period',
    'Missing finance snapshot',
    'Recommended action',
    'Safe automatic repair',
    'Resolution result',
    'Technical details',
    'No WP-CLI step is required for routine reconciliation',
    'batchEvidenceRunsByTeacher',
    'evidence_batch_run_id',
    'Completed batch run that recorded this gap',
    'Choose a suggested run or enter the authoritative completed batch-run ID',
    'No qualifying completed batch run was found; complete a batch for the affected period that records this gap, or leave open and escalate',
    'Statement issuance is blocked until this exception is resolved; the draft may still be withdrawn',
    'Teacher statement generation and issuance are blocked for this teacher/period',
    'Recently resolved Finance exceptions could not be read right now',
    'Resolved — closed without a recorded note',
    'mb_strlen($note)',
    'The batch-run evidence list could not be read; enter the authoritative completed batch-run ID',
    'SELECT id,result_json FROM {$p}finance_statement_batch_runs',
    'RETRY_PROPAGATION_ACTION',
    'Retry Finance propagation',
    'Open Teacher statements',
    'Open Lesson payability',
    'Attendance correction blocked by an issued statement',
    'Attendance correction blocked by a paid statement',
    'Attendance correction Finance propagation failed',
    'Resolve is unavailable until convergence is proved',
    'Resolve repaired exception',
), 'The reconciliation surface must distinguish snapshot retry from closing an exception, show actionable plain-language grouped exception context, surface read failures honestly and avoid routine WP-CLI dependence');
$contains($reconciliation, array(
    "add_action('admin_post_'.self::RETRY_PROPAGATION_ACTION",
    'DeliveryFinancePropagationService',
    '->retry((int)$row->lesson_id)',
    'finance_propagation_retry_not_applicable',
    "if((string)\$row->state==='resolved')",
    'already resolved; no duplicate evaluation or resolution was created',
    'statementBlockerRepaired',
    'Resolve repaired exception',
    'Resolve is unavailable until convergence is proved',
), 'Attendance propagation failures must have an authorised convergence-checked retry action and repaired-only statement-blocker resolution');
$contains($read('src/Core/Application/Finance/DeliveryFinancePropagationService.php'), array(
    'public const FAILURE_REASON',
    'FinanceSupport::exception(self::FAILURE_REASON',
    'openExceptionForLesson($code,$lessonId)',
    'public function retry(int $lessonId):array',
    'assertRecovered',
    'assertStatementBlockerRepaired',
    'effectiveDeliveryOutcomeId',
    'Ordinary canonical and legacy introductory Lessons legitimately have no delivery',
    'outcome row (O-D2)',
    '$this->payability->effective($lessonId)===null',
), 'Attendance correction propagation failures must be durably recorded and recoverable');
$contains($read('src/Core/Application/Finance/FinanceReconciliationService.php'), array(
    'assertRecovered',
    'assertStatementBlockerRepaired',
    'DeliveryFinancePropagationService::STATEMENT_BLOCKERS',
    '$guardScope',
    'catch(\\Throwable $guardError)',
    'FinanceSupport::refusalFrom($guardError)',
    'teacher_id',
    'statement_id',
    'snapshot_id',
), 'Resolution must refuse un-repaired propagation and statement-blocker exceptions while preserving original exception scope');
$assert(!str_contains($reconciliation, 'Originating completed batch run'), 'The batch-run selector must not overpromise that every suggested run is the strict originating run');
$assert(!str_contains($reconciliation, 'run a clean month preview/batch first'), 'The no-evidence hint must not direct operators to a clean batch that cannot record a snapshot gap');
$assert(!str_contains($reconciliation, 'wp dzn-finance lessonless-evidence'), 'Routine reconciliation must not instruct administrators to use WP-CLI for lesson-less evidence');
$statementDraftSource = $read('src/Core/Application/Finance/TeacherStatementService.php');
$contains($statementDraftSource, array(
    'public static function snapshotMissingRefusal(int $teacherId,int $lessonId,?int $statementId=null,?string $summary=null):FinanceRefusalException',
    "throw self::snapshotMissingRefusal((int)\$teacherId,(int)\$lessonId);",
    "throw self::snapshotMissingRefusal((int)\$statement->teacher_id,(int)\$lessonId,\$statementId,'Every Lesson of the period must be stated or counted as an archive exclusion');",
    "if(\$error->getMessage()==='snapshot_missing_for_lesson')",
    'replayRefusalScope($row,$reason,$operation,$context)',
    "if(\$reason!=='snapshot_missing_for_lesson')return array();",
    "throw new \\RuntimeException('finance refusal replay scope unavailable')",
    "AND state='open'",
    "if(\$canonicalDerivable)throw new \\RuntimeException('finance refusal replay scope unavailable');",
), 'Statement snapshot failures and rejected-command replay must preserve the exact Lesson scope for operator recovery');
$assert(strpos($statementDraftSource, "\$canonicalDerivable=true") !== false && strpos($statementDraftSource, "AND state='open'") !== false && strpos($statementDraftSource, "\$canonicalDerivable=true") < strpos($statementDraftSource, "AND state='open'"), 'Refused replay must prefer canonical period/statement facts and only fall back to an existing open Lesson-scoped debt');
$contains($read('src/Core/Application/Finance/FinanceSupport.php'), array(
    'public static function assertReplayState(object $row,string $operation,?callable $refusalScope=null):void',
    '$scope=$refusalScope!==null?(array)$refusalScope($reason,$row):array();',
), 'Refused replay may carry the originally refused scope instead of collapsing to teacher-only evidence');
$assert(str_contains($finance, 'Pending Checkout attempts usually need no action'), 'The payments surface must say that pending Checkout attempts need no routine action');

// Teacher settlement authority is statement management plus the dedicated teacher statement disbursement capability, never broad payment execution or one capability alone.
$disbursementAuthority = $read('src/Core/Application/Finance/Statements/TeacherStatementDisbursementAuthority.php');
$statementPayment = $read('src/Core/Application/Finance/Statements/TeacherStatementPaymentService.php');
$statementReversal = $read('src/Core/Application/Finance/Statements/TeacherStatementReversalService.php');
$teacherView = $read('src/Admin/View/TeacherWorkspaceView.php');
$screen = $read('src/Admin/Controller/ScreenController.php');
$ownerFollowup = $read('src/Portals/OwnerFollowupPaymentController.php');
$contains($disbursementAuthority, array(
    "STATEMENT_CAPABILITY = 'dzn_manage_finance_statements'",
    "DISBURSEMENT_CAPABILITY = 'dzn_manage_teacher_statement_disbursements'",
    'public static function canDisburse',
    'public static function requireDisbursement',
), 'The disbursement authority must name statement management and the dedicated disbursement capability and expose one can/require pair');
$assert(!str_contains($disbursementAuthority, 'dzn_manage_payment_execution'), 'Teacher statement disbursement must not depend on broad payment execution');
$contains($statementPayment, array('TeacherStatementDisbursementAuthority::requireDisbursement()', "'record_payment'"), 'Recording a settlement must require statement management and the dedicated disbursement capability');
$contains($statementReversal, array('TeacherStatementDisbursementAuthority::requireDisbursement()', "'reverse_payment'"), 'Reversing a settlement must require statement management and the dedicated disbursement capability');
$assert(!str_contains($statementPayment, 'requireCapability(self::CAPABILITY)') && !str_contains($statementReversal, 'requireCapability(self::CAPABILITY)'), 'Neither settlement service may keep the old statement-only capability check');
$contains($finance, array(
    '$canDisburse = TeacherStatementDisbursementAuthority::canDisburse()',
    "in_array(\$operation, array('record_payment', 'reverse_payment'), true) && !TeacherStatementDisbursementAuthority::canDisburse()",
    'Teacher statement disbursement authority is required to record a settlement',
    'Teacher statement disbursement authority is required to reverse a settlement',
), 'The Finance workspace must gate the Mark-paid and Reverse-payment controls and handlers on the dedicated statement disbursement authority');
$assert(substr_count($finance, 'TeacherStatementDisbursementAuthority::canDisburse()') >= 2, 'Both the rendered controls and the direct handler must ask the disbursement authority');
$contains($teacherView, array('TeacherStatementDisbursementAuthority::canDisburse()', 'Record payment'), 'The Teacher profile must not offer settlement without the dedicated statement disbursement authority');
$contains($screen, array(
    "'record_teacher_statement_payment' => array('dzn_manage_finance_statements', 'dzn_manage_teacher_statement_disbursements')",
    'array_filter($capabilities',
), 'The Teacher profile mutation gate must require statement management and dedicated disbursement, not just the action name');
$contains($ownerFollowup, array('TeacherStatementDisbursementAuthority::canDisburse()'), 'The single-operator follow-up settlement must also prove statement disbursement authority');
$ownerFollowupView = $read('../theme/template-parts/teacher-portal/owner-followups.php');
$assert(str_contains($ownerFollowupView, 'TeacherStatementDisbursementAuthority::canDisburse()') && str_contains($ownerFollowupView, 'ثبت پرداخت به اختیار پرداخت صورت‌حساب معلم نیاز دارد'), 'The owner-follow-up view must gate its payment form on the same disbursement authority');

// §10.2 ownership binding: a statement's derivation binds its owner and recorded timezone, every line
// must name the statement's own Teacher, and the teacher read seam never selects a foreign line.
$statementIntegrity = $read('src/Core/Application/Finance/Integrity/FinanceStatementIntegrity.php');
$financeRule = $read('src/Core/Application/Finance/FinanceRule.php');
$contains($financeRule, array(
    "STATEMENT_DIGEST_FIELDS=array('teacher_id','period_start_utc'",
    "'period_timezone','period_label'",
    "STATEMENT_LEGACY_DIGEST_FIELDS=array('period_start_utc'",
    "STATEMENT_LEGACY_RULE_VERSION='finance_statement_v1'",
), 'The statement derivation must bind the owner and timezone while keeping the legacy v1 field set');
$contains($statementIntegrity, array(
    "'statement_owner_mismatch'",
    'public static function derivationVersion',
    'public static function recordedDerivationDigest',
    'public static function ownershipDiagnostic',
), 'The statement integrity proof must refuse a foreign line owner and re-prove each recorded digest version');
$contains($statementRead, array(
    'line.teacher_id=%d',
    'statement_owner_mismatch',
    'public function ownershipMismatches',
), 'The teacher read seam must filter by the line owner and expose an identity-only ownership diagnosis');
$assert(preg_match('/SELECT COUNT\(\*\) FROM \{\$p\}finance_statement_lines WHERE statement_id=%d AND teacher_id<>%d/', $statementRead) === 1, 'The ownership conflict must be counted without reading any amount');
$contains($statementController, array('ownershipMismatches', 'statement_owner_mismatch'), 'The admin statement surface must diagnose an ownership conflict without amounts');

// A rendered `command_key` is the command's idempotency key: the handler must use the posted value,
// not mint a fresh UUID that turns a double-click or retry into a second command.
$contains($finance, array(
    "AdminCommandInput::key(\$_POST, 'finance-statement-' . \$operation . '-')",
    "AdminCommandInput::key(\$_POST, 'finance-refund-review-' . \$operation . '-' . \$caseId . '-')",
), 'Statement and refund-review handlers must replay the posted command key');
$assert(!str_contains($finance, "'finance-statement-' . \$operation . '-' . wp_generate_uuid4()"), 'The statement handler must not replace a posted command key with a fresh UUID');
$assert(!str_contains($finance, "'finance-refund-review-' . \$operation . '-' . \$caseId . '-' . wp_generate_uuid4()"), 'The refund-review handler must not replace a posted command key with a fresh UUID');
$contains($screen, array(
    "AdminCommandInput::key(\$post, 'teacher-workspace-draft-')",
    "AdminCommandInput::key(\$post, 'teacher-workspace-issue-')",
    "AdminCommandInput::key(\$post, 'teacher-workspace-payment-')",
), 'Teacher-workspace statement actions must replay the posted command key');
$contains($teacherView, array(
    "'draft_teacher_statement', 'issue_teacher_statement', 'record_teacher_statement_payment'",
    'name="command_key"',
    'name="payment_at"',
), 'The Teacher workspace must render one command key and captured payment instant per statement form');
$contains($ownerFollowup, array(
    "AdminCommandInput::key(\$commandInput, 'owner-followup-' . \$statementId . '-')",
    "AdminCommandInput::instant(\$commandInput, 'payment_at'",
), 'The owner follow-up payment must replay its posted command key and captured settlement instant');

// Behaviour: one rendered form posts one key, so two submissions converge on one command, while a
// reuse of that key for another target or operation is refused rather than silently converged.
if (!function_exists('wp_salt')) { function wp_salt(string $scheme = ''): string { return 'finance-administration-contract-' . $scheme; } }
if (!function_exists('wp_generate_uuid4')) { function wp_generate_uuid4(): string { return 'fixture-uuid-0001'; } }
require_once $root . '/src/Core/Application/Finance/FinanceRefusalException.php';
require_once $root . '/src/Core/Application/Finance/FinanceIdempotency.php';
require_once $root . '/src/Core/Application/Finance/FinanceRule.php';
require_once $root . '/src/Core/Application/Finance/FinanceSupport.php';
require_once $root . '/src/Admin/Controller/AdminCommandInput.php';
$commandInput = 'Delnavazan\\Platform\\Admin\\Controller\\AdminCommandInput';
$posted = array('command_key' => '11111111-2222-3333-4444-555555555555');
$firstKey = $commandInput::key($posted, 'finance-statement-issue-');
$secondKey = $commandInput::key($posted, 'finance-statement-issue-');
$assert($firstKey === $posted['command_key'] && $secondKey === $firstKey, 'Same posted key must resolve to the same idempotency key on every submission');
$assert(\Delnavazan\Platform\Core\Application\Finance\FinanceIdempotency::commandKey($firstKey) === \Delnavazan\Platform\Core\Application\Finance\FinanceIdempotency::commandKey($secondKey), 'A double-submit must produce one command digest, not two');
$assert($commandInput::key(array(), 'legacy-command-') === 'legacy-command-fixture-uuid-0001', 'A legacy form without the field must still work through one generated fallback key');
foreach (array('short', 'bad key!', str_repeat('a', 192)) as $badKey) {
    $refused = false;
    try { $commandInput::key(array('command_key' => $badKey), 'prefix-'); } catch (InvalidArgumentException $e) { $refused = $e->getMessage() === 'command_key_invalid'; }
    $assert($refused, 'A posted key that is present but malformed must be refused, not replaced');
}
$recordedPayload = \Delnavazan\Platform\Core\Application\Finance\FinanceSupport::payload(array('statement_id' => 101, 'operation' => 'issue'));
\Delnavazan\Platform\Core\Application\Finance\FinanceSupport::assertReplayPayload($recordedPayload, array('statement_id' => 101, 'operation' => 'issue'), 'finance_statement_commands');
foreach (array(array('statement_id' => 102, 'operation' => 'issue'), array('statement_id' => 101, 'operation' => 'draft')) as $mismatchedFacts) {
    $refused = false;
    try { \Delnavazan\Platform\Core\Application\Finance\FinanceSupport::assertReplayPayload($recordedPayload, $mismatchedFacts, 'finance_statement_commands'); } catch (\Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException $e) { $refused = $e->getMessage() === 'command_replay_conflict'; }
    $assert($refused, 'Reusing one command key for another statement or operation must be refused');
}
$commandStore = array();
for ($submit = 0; $submit < 2; $submit++) {
    $digest = \Delnavazan\Platform\Core\Application\Finance\FinanceIdempotency::commandKey($commandInput::key($posted, 'finance-statement-issue-'));
    if (!isset($commandStore[$digest])) $commandStore[$digest] = 1;
}
$assert(count($commandStore) === 1 && array_sum($commandStore) === 1, 'A double-submit must leave exactly one command row for the unique command digest');
$capturedAt = '2026-11-01 10:00:00';
$assert($commandInput::instant(array('payment_at' => $capturedAt), 'payment_at', 'fallback') === $capturedAt, 'The form-captured settlement instant must be stable across a double-submit');
$assert($commandInput::instant(array(), 'payment_at', 'fallback') === 'fallback', 'A legacy form without a captured instant must keep the current fallback behaviour');
$assert($commandInput::instant(array('payment_at' => '2999-01-01 00:00:00'), 'payment_at', 'fallback') === 'fallback', 'A future captured instant must be refused in favour of the fallback');

// §13.2 concurrency: one open exception per fingerprint is a database invariant, not a read-then-write
// convention. A stored generated `open_fingerprint` is unique while the row is open and NULL once it is
// resolved, so resolved history is never constrained; the writer treats the insert as the arbitration
// point and reads a losing concurrent insert back instead of raising a second exception.
$contains($migration, array(
    '087_finance_exception_dedupe', 'install_finance_exception_dedupe', 'verify_finance_exception_dedupe_schema',
    'ADD COLUMN open_fingerprint char(64) NULL AFTER fingerprint',
    'ADD UNIQUE KEY open_fingerprint(open_fingerprint)',
    "SET open_fingerprint=fingerprint WHERE state='open'",
    "SET open_fingerprint=NULL WHERE state<>'open'",
    'merge_finance_exception_duplicates', 'exception_duplicate_merged', 'Duplicate merged into exception #',
), 'The exception dedupe migration must add a unique open-fingerprint slot and reconcile duplicates');
$assert(substr_count($migration, 'finance_exception_dedupe') >= 5, 'The dedupe migration must be scheduled, required, verified and repeated before schema activation');
$assert(str_contains($platform, "DZN_PLATFORM_SCHEMA_VERSION', '68'"), 'The dedupe migration is additive and keeps schema 61');
$assert(!str_contains($migration, 'DELETE FROM {$p}finance_exceptions') && !str_contains($migration, 'TRUNCATE'), 'Duplicate reconciliation must never delete an exception row');
$support = $read('src/Core/Application/Finance/FinanceSupport.php');
$contains($support, array(
    'insert is the arbitration point',
    'for($attempt=1;$attempt<=2;$attempt++)',
    "'open_fingerprint'=>\$fingerprint",
    'occurrence_count=occurrence_count+1',
    "SELECT * FROM {\$p}finance_exceptions WHERE fingerprint=%s AND state='open' FOR UPDATE",
), 'The exception writer must let the unique index arbitrate the insert and converge a loser on the winner');
$contains($read('src/Core/Infrastructure/Repository/FinanceReconciliationRepository.php'), array(
    "SET state='resolved',open_fingerprint=NULL",
), 'Resolving an exception must release its open-fingerprint slot');
$contains($read('src/Core/Application/Finance/LessonFinanceCaptureRecoveryService.php'), array(
    "'state'=>'resolved','open_fingerprint'=>null",
), 'The capture-recovery resolver must release the open-fingerprint slot');

// Behaviour without WordPress: a losing concurrent insert converges on the winner row, a repeat on one
// fingerprint reuses it, and different fingerprints stay distinct.
require_once $root . '/src/Core/Support/Identifier.php';
final class DznFakeFinanceExceptionStore {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public int $inserts = 0;
    public int $updates = 0;
    public array $rows = array();
    private bool $loseRace;
    public function __construct(bool $loseRace = false) { $this->loseRace = $loseRace; }
    public function suppress_errors(bool $suppress = true): bool { return false; }
    public function prepare(string $query, ...$args): string {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        $index = 0;
        return (string) preg_replace_callback('/%[sd]/', static function (array $match) use (&$index, $args): string {
            $value = $args[$index++] ?? '';
            return $match[0] === '%d' ? (string) (int) $value : (string) $value;
        }, $query);
    }
    public function get_row(string $query): ?object {
        return preg_match("/fingerprint='?([0-9a-f]+)'? AND state='open'/", $query, $match) === 1 ? ($this->rows[$match[1]] ?? null) : null;
    }
    public function insert(string $table, array $data) {
        $this->inserts++;
        $fingerprint = (string) ($data['fingerprint'] ?? '');
        if ($this->loseRace && !isset($this->rows[$fingerprint])) {
            $this->rows[$fingerprint] = (object) array('id' => 77, 'occurrence_count' => 1);
            $this->last_error = 'Duplicate entry for key open_fingerprint';
            return false;
        }
        if (isset($this->rows[$fingerprint])) { $this->last_error = 'Duplicate entry for key open_fingerprint'; return false; }
        $id = count($this->rows) + 1;
        $this->rows[$fingerprint] = (object) array('id' => $id, 'occurrence_count' => 1);
        $this->insert_id = $id; $this->last_error = '';
        return 1;
    }
    public function update(string $table, array $data, array $where) { $this->updates++; return 1; }
    public function query(string $sql) {
        if (preg_match('/WHERE id=(\d+)$/', $sql, $match) === 1 && str_contains($sql, 'occurrence_count=occurrence_count+1')) {
            foreach ($this->rows as $row) if ((int) $row->id === (int) $match[1]) $row->occurrence_count++;
        }
        return 1;
    }
}
$financeSupport = 'Delnavazan\\Platform\\Core\\Application\\Finance\\FinanceSupport';
$losingStore = new DznFakeFinanceExceptionStore(true);
$GLOBALS['wpdb'] = $losingStore;
$convergedId = $financeSupport::exception('snapshot_missing_for_lesson', 'Synthetic concurrent raise', array('teacher_id' => 11, 'lesson_id' => 22), 1, '2026-11-01 10:00:00', null);
$assert($convergedId === 77, 'A losing concurrent exception insert must converge on the winner row');
$assert($losingStore->inserts === 1 && count($losingStore->rows) === 1, 'A losing concurrent raise must leave exactly one open row');
$assert(array_values($losingStore->rows)[0]->occurrence_count === 2, 'The converged occurrence must still be counted on the winner');
$freshStore = new DznFakeFinanceExceptionStore(false);
$GLOBALS['wpdb'] = $freshStore;
$firstException = $financeSupport::exception('snapshot_missing_for_lesson', 'Synthetic distinct scope', array('lesson_id' => 22), 1, '2026-11-01 10:00:00', null);
$secondException = $financeSupport::exception('snapshot_missing_for_lesson', 'Synthetic distinct scope', array('lesson_id' => 23), 1, '2026-11-01 10:00:00', null);
$assert($firstException !== $secondException && count($freshStore->rows) === 2, 'Different fingerprints must remain distinct open exceptions');
$repeatedException = $financeSupport::exception('snapshot_missing_for_lesson', 'Synthetic distinct scope', array('lesson_id' => 22), 1, '2026-11-01 10:00:00', null);
$assert($repeatedException === $firstException && $freshStore->inserts === 2, 'A repeated identical raise must reuse the existing row');
require_once $root . '/src/Core/Application/Finance/TeacherStatementService.php';
$statementServiceClass = 'Delnavazan\\Platform\\Core\\Application\\Finance\\TeacherStatementService';
$draftSnapshotRefusal = $statementServiceClass::snapshotMissingRefusal(15, 12);
$assert($draftSnapshotRefusal->reasonCode() === 'snapshot_missing_for_lesson' && ($draftSnapshotRefusal->scope()['teacher_id'] ?? 0) === 15 && ($draftSnapshotRefusal->scope()['lesson_id'] ?? 0) === 12 && !isset($draftSnapshotRefusal->scope()['statement_id']), 'A statement-draft missing-snapshot refusal must name the exact Teacher and Lesson, not only the Teacher');
$issueSnapshotRefusal = $statementServiceClass::snapshotMissingRefusal(15, 12, 77, 'Every Lesson of the period must be stated or counted as an archive exclusion');
$assert(($issueSnapshotRefusal->scope()['teacher_id'] ?? 0) === 15 && ($issueSnapshotRefusal->scope()['lesson_id'] ?? 0) === 12 && ($issueSnapshotRefusal->scope()['statement_id'] ?? 0) === 77 && $issueSnapshotRefusal->summary() === 'Every Lesson of the period must be stated or counted as an archive exclusion', 'A statement-issue refusal must name the Teacher, Lesson and blocked Statement with its truthful stale-draft summary');
$recoveryFingerprint = \Delnavazan\Platform\Core\Application\Finance\FinanceIdempotency::fingerprint('snapshot_missing_for_lesson', array('teacher_id' => 15, 'lesson_id' => 12, 'statement_id' => null, 'snapshot_id' => null));
$draftScope = $draftSnapshotRefusal->scope();
$draftRefusalFingerprint = \Delnavazan\Platform\Core\Application\Finance\FinanceIdempotency::fingerprint($draftSnapshotRefusal->reasonCode(), array('teacher_id' => $draftScope['teacher_id'] ?? null, 'lesson_id' => $draftScope['lesson_id'] ?? null, 'statement_id' => $draftScope['statement_id'] ?? null, 'snapshot_id' => $draftScope['snapshot_id'] ?? null));
$assert($recoveryFingerprint === $draftRefusalFingerprint, 'The draft refusal scope must match the Lesson capture-recovery fingerprint');
$refusedReplayCaught = null;
try {
    $financeSupport::assertReplayState((object) array('result_state' => \Delnavazan\Platform\Core\Application\Finance\FinanceRule::COMMAND_REFUSAL_STATE, 'reason_code' => 'snapshot_missing_for_lesson'), 'draft', static fn(string $reason, object $row): array => array('teacher_id' => 15, 'lesson_id' => 12));
} catch (\Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException $error) {
    $refusedReplayCaught = $error;
}
$assert($refusedReplayCaught !== null && $refusedReplayCaught->reasonCode() === 'snapshot_missing_for_lesson' && ($refusedReplayCaught->scope()['teacher_id'] ?? 0) === 15 && ($refusedReplayCaught->scope()['lesson_id'] ?? 0) === 12, 'A refused replay must carry the scope resolved from the original refusal instead of empty teacher-only evidence');
// ---------------------------------------------------------------------------------------------
// Whole-bundle regional pricing: one transaction, replay-safe command, truthful audit.
//
// The saved bundle used to open one transaction per region, so a failure in region N left the
// earlier regions (and their commercial prices and audit rows) live while the operator saw an
// error. These guards drive the real service and repository against an in-memory WordPress
// stand-in whose START TRANSACTION behaves like InnoDB: a nested start commits the previous
// work, so the old per-region transaction model fails this test instead of hiding behind it.
// ---------------------------------------------------------------------------------------------
if (!function_exists('current_user_can')) { function current_user_can(string $capability): bool { return true; } }
if (!function_exists('get_current_user_id')) { function get_current_user_id(): int { return 7; } }

final class DznFinanceAdminFakeWpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';
    /** Simulated persistence failure for one region, so a mid-bundle failure is reproducible. */
    public ?string $failRegionInsert = null;
    /** Simulated lost compare-and-swap on a policy supersession, so the atomic save can be driven. */
    public bool $failPolicySupersede = false;
    private bool $suppress = false;
    private array $tables = array();
    private ?array $snapshot = null;
    private int $next = 1;

    public function suppress_errors(bool $suppress = true): bool { $previous = $this->suppress; $this->suppress = $suppress; return $previous; }

    public function prepare(string $sql, ...$args): string {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        $index = 0;
        return (string) preg_replace_callback('/%[ds]/', static function (array $match) use (&$index, $args): string {
            $value = $args[$index++] ?? '';
            return $match[0] === '%d' ? (string) (int) $value : "'" . str_replace("'", "''", (string) $value) . "'";
        }, $sql);
    }

    public function query(string $sql): int|false {
        $statement = strtoupper(trim($sql));
        if (str_starts_with($statement, 'SET TRANSACTION')) return 0;
        if ($statement === 'START TRANSACTION') {
            // InnoDB implicitly commits an open transaction when a new one starts.
            $this->snapshot = $this->deepCopy();
            return 0;
        }
        if ($statement === 'COMMIT') { $this->snapshot = null; return 0; }
        if ($statement === 'ROLLBACK') { if ($this->snapshot !== null) $this->tables = $this->snapshot; $this->snapshot = null; return 0; }
        if (preg_match("/^UPDATE\s+`?\w*finance_exceptions`?\s+SET\s+last_seen_at='([^']*)',occurrence_count=occurrence_count\+1,updated_at='([^']*)',updated_by=(\d+)\s+WHERE\s+id=(\d+)$/i", trim($sql), $match) === 1) {
            $id = (int) $match[4];
            if (!isset($this->tables['finance_exceptions'][$id])) return 0;
            $this->tables['finance_exceptions'][$id]['last_seen_at'] = $match[1];
            $this->tables['finance_exceptions'][$id]['occurrence_count'] = ((int) ($this->tables['finance_exceptions'][$id]['occurrence_count'] ?? 0)) + 1;
            $this->tables['finance_exceptions'][$id]['updated_at'] = $match[2];
            $this->tables['finance_exceptions'][$id]['updated_by'] = (int) $match[3];
            return 1;
        }
        return 0;
    }

    public function get_row(string $sql): ?object {
        $rows = $this->select($sql);
        return $rows === array() ? null : (object) reset($rows);
    }

    public function get_results(string $sql): array {
        return array_map(static fn(array $row): object => (object) $row, $this->select($sql));
    }

    /** Scalar read, used by the digest-only audit seam's idempotency-key check. */
    public function get_var(string $sql): mixed {
        $rows = $this->select($sql);
        if ($rows === array()) return null;
        $row = reset($rows);
        if (preg_match('/^\s*SELECT\s+([a-z0-9_.`]+)/i', $sql, $match) === 1) {
            $parts = explode('.', str_replace('`', '', $match[1]));
            $column = end($parts);
            if (array_key_exists($column, $row)) return $row[$column];
        }
        return reset($row);
    }

    public function insert(string $table, array $data): int|false {
        $this->last_error = '';
        $short = $this->shortName($table);
        if ($short === 'finance_regional_prices' && $this->failRegionInsert !== null && (string) ($data['region_code'] ?? '') === $this->failRegionInsert) {
            $this->last_error = 'Simulated regional price persistence failure';
            return false;
        }
        if ($short === 'finance_regional_prices' && (int) ($data['active_slot'] ?? 0) === 1) {
            foreach ($this->tables[$short] ?? array() as $row) {
                if ((string) $row['region_code'] === (string) $data['region_code'] && (int) $row['active_slot'] === 1) {
                    $this->last_error = "Duplicate entry for key 'region_active'";
                    return false;
                }
            }
        }
        foreach (array('commercial_commands' => 'command_key_digest', 'finance_policy_commands' => 'command_key_digest', 'platform_audit_events' => 'idempotency_key') as $uniqueTable => $column) {
            if ($short !== $uniqueTable || !isset($data[$column])) continue;
            foreach ($this->tables[$short] ?? array() as $row) {
                if ((string) ($row[$column] ?? '') === (string) $data[$column]) {
                    $this->last_error = "Duplicate entry for key '" . $column . "'";
                    return false;
                }
            }
        }
        $id = $this->next++;
        $data['id'] = $id;
        $this->tables[$short][$id] = $data;
        $this->insert_id = $id;
        return 1;
    }

    public function update(string $table, array $data, array $where): int {
        $this->last_error = '';
        $short = $this->shortName($table);
        // A lost compare-and-swap on the policy lifecycle is how the pre-fix non-atomic save left a
        // second active version behind, so the failure must be reproducible.
        if ($short === 'finance_policies' && $this->failPolicySupersede && (string) ($data['status'] ?? '') === 'superseded') {
            $this->last_error = 'Simulated lost policy supersession compare-and-swap';
            return 0;
        }
        $changed = 0;
        foreach ($this->tables[$short] ?? array() as $id => $row) {
            $matches = true;
            foreach ($where as $column => $expected) {
                if ($expected === null || !array_key_exists($column, $row) || (string) $row[$column] !== (string) $expected) { $matches = false; break; }
            }
            if (!$matches) continue;
            $this->tables[$short][$id] = array_merge($row, $data);
            $changed++;
        }
        return $changed;
    }

    public function rows(string $table): array { return array_values($this->tables[$this->shortName($table)] ?? array()); }
    public function count(string $table): int { return count($this->tables[$this->shortName($table)] ?? array()); }

    private function shortName(string $table): string {
        return str_contains($table, 'dzn_') ? substr($table, strpos($table, 'dzn_') + 4) : $table;
    }

    private function select(string $sql): array {
        if (preg_match('/\bFROM\s+(?:`?\w+`?\.)?`?(\w+)`?/i', $sql, $match) !== 1) return array();
        $short = $this->shortName($match[1]);
        $rows = array_values($this->tables[$short] ?? array());
        $where = '';
        if (preg_match('/\bWHERE\s+(.+?)(?:\s+ORDER BY\s+.+)?(?:\s+FOR UPDATE)?$/is', $sql, $match) === 1) $where = trim($match[1]);
        if ($where !== '') {
            $flat = preg_replace('/\s+/', ' ', $where) ?? $where;
            $flat = preg_replace('/\s+FOR UPDATE$/i', '', $flat) ?? $flat;
            $rows = array_values(array_filter($rows, fn(array $row): bool => $this->matches($row, $flat)));
        }
        if (preg_match('/\bORDER BY\s+(.+?)(?:\s+LIMIT\s+\d+)?(?:\s+FOR UPDATE)?$/is', $sql, $order) === 1) {
            $terms = array_values(array_filter(array_map('trim', explode(',', $order[1]))));
            usort($rows, function (array $a, array $b) use ($terms): int {
                foreach ($terms as $term) {
                    if (preg_match('/^([a-z0-9_]+)(?:\s+(ASC|DESC))?$/i', $term, $parts) !== 1) return 0;
                    $column = $parts[1];
                    $direction = strtoupper($parts[2] ?? 'ASC') === 'DESC' ? -1 : 1;
                    $left = $a[$column] ?? null;
                    $right = $b[$column] ?? null;
                    if ($left === $right) continue;
                    if ($left === null) return -1 * $direction;
                    if ($right === null) return 1 * $direction;
                    $comparison = is_numeric($left) && is_numeric($right) ? ((float) $left <=> (float) $right) : strcmp((string) $left, (string) $right);
                    if ($comparison !== 0) return $comparison * $direction;
                }
                return 0;
            });
        }
        return $rows;
    }

    private function matches(array $row, string $where): bool {
        foreach (preg_split('/\s+AND\s+/i', $where) ?: array() as $condition) {
            $condition = trim($condition);
            // Support the effective-interval predicates the pricing reads use, not only equality.
            if (preg_match("/^([a-z0-9_]+)\\s*<=\\s*'([^']*)'$/i", $condition, $match) === 1) {
                if (!array_key_exists($match[1], $row) || $row[$match[1]] === null || (string) $row[$match[1]] > $match[2]) return false;
                continue;
            }
            if (preg_match("/^\\(([a-z0-9_]+)\\s+IS\\s+NULL\\s+OR\\s+\\1\\s*>\\s*'([^']*)'\\)$/i", $condition, $match) === 1) {
                if (array_key_exists($match[1], $row) && $row[$match[1]] !== null && (string) $row[$match[1]] <= $match[2]) return false;
                continue;
            }
            if (preg_match('/^([a-z0-9_]+)\\s+IS\\s+NULL$/i', $condition, $match) === 1) {
                if (($row[$match[1]] ?? null) !== null) return false;
                continue;
            }
            if (preg_match("/^([a-z0-9_]+)\\s*=\\s*(?:'((?:[^'\\\\]|\\\\.)*)'|(-?\\d+))$/i", $condition, $match) !== 1) return false;
            $column = $match[1];
            $expected = isset($match[3]) && $match[3] !== '' ? $match[3] : (string) ($match[2] ?? '');
            if (!array_key_exists($column, $row) || $row[$column] === null || (string) $row[$column] !== $expected) return false;
        }
        return true;
    }

    private function deepCopy(): array {
        $copy = array();
        foreach ($this->tables as $table => $rows) foreach ($rows as $id => $row) $copy[$table][$id] = $row;
        return $copy;
    }
}

require_once $root . '/src/Core/Support/Identifier.php';
require_once $root . '/src/Core/Application/Finance/Pricing/PricingMoney.php';
require_once $root . '/src/Core/Application/Finance/Pricing/RegionalPricingRule.php';
require_once $root . '/src/Core/Infrastructure/Repository/RegionalPricingRepository.php';
require_once $root . '/src/Core/Infrastructure/Repository/CommercialAuthorityRepository.php';
require_once $root . '/src/Core/Application/Finance/Pricing/RegionalPricingService.php';

$GLOBALS['wpdb'] = new DznFinanceAdminFakeWpdb();
$db = $GLOBALS['wpdb'];
$pricingService = new \Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingService();
$effectiveFrom = gmdate('Y-m-d H:i:s', time() - 60);
$bundle = static fn(string $key): array => array(
    'introductory_mode' => 'free',
    'effective_from' => $effectiveFrom,
    'regions' => array(
        'AU' => array('standard_price' => '40.00', 'introductory_price' => ''),
        'US' => array('standard_price' => '55.00', 'introductory_price' => ''),
        'GB' => array('standard_price' => '60.00', 'introductory_price' => ''),
    ),
    'command_key' => $key,
);

// A persistence failure in the third region leaves nothing behind: no regional row, no commercial
// price row, no audit row for the regions that had already been written, and no command receipt.
$db->failRegionInsert = 'GB';
$failed = false;
try { $pricingService->saveBundle($bundle('bundle-failure-0001')); } catch (RuntimeException $error) { $failed = str_contains($error->getMessage(), 'Regional price persistence failed'); }
$assert($failed, 'A mid-bundle persistence failure must surface as a failure');
$db->failRegionInsert = null;
$assert($db->count('finance_regional_prices') === 0, 'A failure in region N must roll back every region written before it');
$assert($db->count('commercial_prices') === 0, 'A failed bundle must roll back the commercial prices it had already written');
$assert($db->count('platform_audit_events') === 0, 'A failed bundle must leave no audit row for any region');
$assert($db->count('commercial_commands') === 0, 'A failed bundle must leave no committed command receipt');

// The same command key may retry after the failure, and the retry commits the whole bundle.
$committed = $pricingService->saveBundle($bundle('bundle-failure-0001'));
$assert((int) $committed['saved'] === 3 && !isset($committed['idempotent']), 'A retry after a rolled-back bundle must commit every region');
$assert($db->count('finance_regional_prices') === 3, 'A committed bundle must apply exactly one active price per region');
$assert($db->count('commercial_commands') === 1, 'A committed bundle must record exactly one command receipt');
$auditRows = $db->rows('platform_audit_events');
$assert(count($auditRows) === 3, 'Only the committed regions may be audited');
$auditedRegions = array_map(static fn(array $row): string => (string) $row['safe_detail'], $auditRows);
sort($auditedRegions);
$assert($auditedRegions === array('AU', 'GB', 'US'), 'The audit trail must name exactly the regions the bundle committed');

// DRY-RUN scope parity: a subset preview evaluates only the submitted region, so another
// configured region's active effective_from can never reject or inflate the preview.
$subsetPreview = $pricingService->previewBundle(array(
    'introductory_mode' => 'free',
    'effective_from' => $effectiveFrom,
    'regions' => array('AU' => array('standard_price' => '41.00', 'introductory_price' => '')),
), array('AU'));
$assert(count($subsetPreview['rows']) === 1 && ($subsetPreview['rows'][0]['region_code'] ?? '') === 'AU', 'Scoped preview must include only the submitted region');
$assert((int) $subsetPreview['changed'] === 1 && ($subsetPreview['rows'][0]['changed'] ?? false) === true, 'Scoped preview must report the submitted region change');
$fullPreview = $pricingService->previewBundle(array(
    'introductory_mode' => 'free',
    'effective_from' => $effectiveFrom,
    'regions' => array('AU' => array('standard_price' => '41.00', 'introductory_price' => '')),
));
$assert(count($fullPreview['rows']) === 3, 'Unscoped preview must retain all configured regions');
$activeIds = array_map(static fn(array $row): int => (int) $row['id'], $db->rows('finance_regional_prices'));
$auditedIds = array_map(static fn(array $row): int => (int) $row['aggregate_id'], $auditRows);
sort($activeIds);
sort($auditedIds);
$assert($auditedIds === $activeIds, 'Every audit row must point at the regional price row the bundle committed');

// The same rendered form submitted twice replays the recorded result instead of writing again.
$replay = $pricingService->saveBundle($bundle('bundle-failure-0001'));
$assert(($replay['idempotent'] ?? false) === true, 'An existing command key must return the prior result');
$assert((int) $replay['saved'] === 3 && (string) $replay['effective_from'] === (string) $committed['effective_from'], 'The replayed result must be the committed bundle');
$assert($db->count('finance_regional_prices') === 3 && $db->count('platform_audit_events') === 3 && $db->count('commercial_commands') === 1, 'A replay must not duplicate prices, audit or command rows');

// A fresh form (new command key) with the same values converges: nothing is rewritten or re-audited.
$converged = $pricingService->saveBundle($bundle('bundle-double-submit-0002'));
$assert((int) $converged['saved'] === 3 && count(array_filter($converged['rows'], static fn(array $row): bool => (bool) $row['changed'])) === 0, 'A repeated identical bundle must report no region as changed');
$assert($db->count('finance_regional_prices') === 3 && $db->count('platform_audit_events') === 3, 'A repeated identical bundle must not duplicate prices or audit history');

// Reusing one command key for a materially different bundle is refused, never silently applied.
$conflict = false;
try { $pricingService->saveBundle(array_merge($bundle('bundle-failure-0001'), array('regions' => array('AU' => array('standard_price' => '41.00', 'introductory_price' => ''))))); }
catch (RuntimeException $error) { $conflict = $error->getMessage() === 'command_replay_conflict'; }
$assert($conflict, 'A command key reused for a different bundle must be refused');
$assert($db->count('finance_regional_prices') === 3 && $db->count('platform_audit_events') === 3, 'A refused replay must leave the committed bundle untouched');

// ---------------------------------------------------------------- test-mode settlement provenance
$provenance = $read('src/Core/Application/PaymentProvenance.php');
$commercial = $read('src/Core/Application/CommercialPaymentService.php');
$intake = $read('src/Core/Application/PaymentExecution/PaymentEventIntakeService.php');
$statementRepo = $read('src/Core/Infrastructure/Repository/FinanceStatementRepository.php');
$receipts = $read('src/Core/Application/Finance/Reporting/StudentReceiptsReportService.php');
$adminRead = $read('src/Core/Application/Finance/Read/FinanceAdminReadService.php');
$export = $read('src/Core/Application/Finance/FinanceExportService.php');
$intro = $read('src/Core/Application/Finance/Intro/IntroPaymentService.php');
$contains($provenance, array("const TEST='test'", "const LIVE='live'", "const MANUAL='manual'", "const UNKNOWN='unknown'", 'LIVE_REVENUE_MODES', 'providerMode(', 'isLiveRevenue(', 'liveRevenueSql('), 'Payment provenance must be one controlled value with an explicit fail-closed unknown');
$contains($migration, array("'089_test_mode_settlement_marker'", 'install_test_mode_settlement_marker', 'verify_test_mode_settlement_marker_schema', "provider_mode varchar(16) NOT NULL DEFAULT 'unknown'", "provider_mode NOT IN ('test','live','manual','platform','unknown')"), 'Migration 089 must add a controlled, non-null provenance column and verify it');
$assert(str_contains($platform, "DZN_PLATFORM_SCHEMA_VERSION', '68'"), 'The provenance migration is additive and does not bump the package schema version');
$contains($commercial, array("PaymentProvenance::storedMode", "===PaymentProvenance::UNKNOWN", "'provider_mode'=>\$providerMode", "'provider_mode'=>PaymentProvenance::PLATFORM", 'insertSettlement', 'insertFact'), 'Commercial evidence, facts and settlements must record the proven mode at ingestion');
$contains($intake, array('providerModeForEvent', "'provider_mode'=>\$providerMode"), 'Verified webhook intake must pass the account-proven mode into every evidence path');
$contains($intro, array('PaymentProvenance::providerMode', "'provider_mode' => \$providerMode", 'PaymentProvenance::MANUAL', 'PaymentProvenance::UNKNOWN'), 'Intro payment obligations and events must record test, live or manual provenance');
$contains($statementRepo, array("settlement.provider_mode NOT IN ('live','manual','platform')", 'commercial_term_funding_plans plan'), 'A test or unproven settlement must not make its Term eligible for a teacher statement');
$contains($receipts, array('excluded_totals', 'excluded_row_count', 'live_revenue', 'PaymentProvenance::isLiveRevenue'), 'A test-mode receipt must stay queryable but be excluded from live totals');
$contains($adminRead, array("evidence.provider_mode IN ('live','manual','platform')", "event.provider_mode IN ('live','manual','platform')", 'monthlyActivity'), 'Monthly live totals must exclude test and unproven settlements');
$contains($export, array('settlement.provider_mode', "'provider_mode'"), 'Payment exports must expose provenance and never hide test evidence');
// ---------------------------------------------------------------------------------------------
// Finance policy save atomicity: record + supersede in one transaction, one active version.
//
// `saveFinancePolicy` recorded the new version and then ran the supersede in a `catch (\Throwable) {}`
// loop, so a failed second step committed the new version alone and left two versions recorded active;
// `renderPolicySettings` then showed whichever active row it met first. These guards prove the write is
// atomic, that the "at most one active version" invariant holds at the write boundary and in the read,
// that replay is idempotent, and that legacy double-active data is diagnosed instead of silently picked.
// ---------------------------------------------------------------------------------------------
$policyServiceSource = $read('src/Core/Application/Finance/FinancePolicyService.php');
$policyRepositorySource = $read('src/Core/Infrastructure/Repository/FinancePolicyRepository.php');
$saveFinancePolicySource = static function (string $source): string {
    $start = strpos($source, 'private static function saveFinancePolicy(): void');
    $end = $start === false ? false : strpos($source, 'private static function saveCommercialPolicy', $start);
    return $start === false || $end === false ? '' : substr($source, $start, $end - $start);
};
$savePolicy = $saveFinancePolicySource($finance);
$assert($savePolicy !== '', 'The Finance policy save handler must exist');
$assert(!str_contains($savePolicy, 'catch (\Throwable)') && !str_contains($savePolicy, 'wp_generate_uuid4()'), 'The Finance policy save must not swallow a supersession failure and must not mint a fresh command key');
$contains($savePolicy, array('AdminCommandInput::key($_POST, \'finance-settings-policy-\'', 'replaceActive(', '-record', '-supersede'), 'The Finance policy save must replay one posted key through one atomic record-and-supersede command');
$contains($policyServiceSource, array(
    'public function replaceActive(string $policyKey,array $input,string $recordRawKey,string $supersedeRawKey):array',
    'public function policyState(string $policyKey):array',
    'compare-and-swap inside the recorded save',
), 'The policy authority must expose one atomic save and a conflict-aware read');
$assert(str_contains($policyServiceSource, 'if($this->policies->supersede((int)$target->id,$now,$actor)!==1)throw new FinanceRefusalException'), 'A lost supersession must refuse the whole save instead of being swallowed');
$assert(str_contains($policyRepositorySource, "status='active'") && str_contains($policyRepositorySource, 'public function activeVersions'), 'The policy repository must read every active version under the held root');
$contains($finance, array('Policy data conflict.', 'policyState($key)'), 'The Settings read must diagnose two active versions instead of picking one');

require_once $root . '/src/Core/Infrastructure/Repository/FinanceRepository.php';
require_once $root . '/src/Core/Infrastructure/Repository/FinancePolicyRepository.php';
require_once $root . '/src/Core/Application/Finance/FinancePolicyService.php';
$policyModule = 'Delnavazan\\Platform\\Core\\Application\\Finance\\FinancePolicyService';
$policyRepositoryClass = 'Delnavazan\\Platform\\Core\\Infrastructure\\Repository\\FinancePolicyRepository';

$policyDb = new DznFinanceAdminFakeWpdb();
$GLOBALS['wpdb'] = $policyDb;
$policyDb->insert('wp_dzn_finance_policy_roots', array('root_key' => 'finance_policy'));
$seedPolicy = static function (string $key, int $version, string $value, string $status, string $effectiveFrom) use ($policyDb): void {
    $policyDb->insert('wp_dzn_finance_policies', array(
        'policy_key' => $key, 'policy_version' => $version, 'policy_value' => $value, 'value_type' => 'policy_reference',
        'effective_from' => $effectiveFrom, 'status' => $status, 'reason_code' => null,
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => str_repeat('a', 64), 'evidence_at' => '2026-11-01 09:00:00',
        'recorded_at' => '2026-11-01 09:00:00', 'recorded_by' => 7, 'created_at' => '2026-11-01 09:00:00', 'created_by' => 7, 'updated_at' => '2026-11-01 09:00:00',
    ));
};
$policyInput = static fn(string $value, string $effectiveFrom = '2026-12-01 10:00:00'): array => array(
    'policy_value' => $value, 'value_type' => 'policy_reference', 'effective_from' => $effectiveFrom,
    'evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'finance-settings:test:' . $effectiveFrom,
    'evidence_at' => gmdate('Y-m-d H:i:s'),
);
$activeVersions = static function (string $key) use ($policyDb): array {
    $versions = array();
    foreach ($policyDb->rows('finance_policies') as $row) if ((string) $row['policy_key'] === $key && (string) $row['status'] === 'active') $versions[] = (int) $row['policy_version'];
    sort($versions, SORT_NUMERIC);
    return $versions;
};
$assertRefusal = static function (callable $command, string $expected, string $message) use ($assert): void {
    $reason = null;
    try { $command(); } catch (\Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException $error) { $reason = $error->reasonCode(); }
    $assert($reason === $expected, $message . ' (got ' . var_export($reason, true) . ')');
};

$policyService = new $policyModule(new $policyRepositoryClass());
$policyKey = 'STUDENT_NO_SHOW_COMPENSATION_POLICY';
$seedPolicy($policyKey, 1, 'payable', 'active', '2026-11-01 00:00:00');

// 1. A failure on the supersede step commits nothing: no new version, and the prior version stays the
//    only active one. The attempted save is recorded as exactly one refused command, not a success.
$policyDb->failPolicySupersede = true;
$assertRefusal(
    static fn() => $policyService->replaceActive($policyKey, $policyInput('non_payable'), 'policy-save-fail-record', 'policy-save-fail-supersede'),
    'finance_policy_version_conflict',
    'A lost supersede compare-and-swap must refuse the whole save'
);
$assert($policyDb->count('finance_policies') === 1, 'A failed supersede must roll the new version back');
$assert($activeVersions($policyKey) === array(1), 'A failed supersede must leave zero new active versions');
$refusedCommands = array_values(array_filter($policyDb->rows('finance_policy_commands'), static fn(array $row): bool => (string) $row['result_state'] === 'refused'));
$assert(count($refusedCommands) === 1 && $refusedCommands[0]['result_policy_id'] === null, 'A refused save must record one refused command row with no typed result');
$assert((string) $refusedCommands[0]['reason_code'] === 'finance_policy_version_conflict', 'The refused save must carry its declared reason code');
$policyDb->failPolicySupersede = false;

// 2. An identical retry converges on the recorded refusal; it never records a second active version.
$assertRefusal(
    static fn() => $policyService->replaceActive($policyKey, $policyInput('non_payable'), 'policy-save-fail-record', 'policy-save-fail-supersede'),
    'finance_policy_version_conflict',
    'A retry of a refused save must converge on its refusal'
);
$assert($policyDb->count('finance_policies') === 1 && $policyDb->count('finance_policy_commands') === 1, 'A refused replay must not append a second version or command row');

// 3. Success commits the new version and the supersession together: exactly one active version, with
//    the version history and both command receipts intact.
$saved = $policyService->replaceActive($policyKey, $policyInput('non_payable'), 'policy-save-ok-record', 'policy-save-ok-supersede');
$assert((int) $saved['policy_version'] === 2 && ($saved['idempotent'] ?? true) === false, 'A saved policy must record the next version');
$assert((int) $saved['superseded']['policy_version'] === 1 && $saved['superseded']['superseded'] === true, 'The save must report the supersession it committed');
$assert($activeVersions($policyKey) === array(2) && $saved['active_versions'] === array(2), 'A successful save must leave exactly one active version');
$policyRows = array_values(array_filter($policyDb->rows('finance_policies'), static fn(array $row): bool => (string) $row['policy_key'] === $policyKey));
$assert(count($policyRows) === 2, 'A successful save must keep the superseded version as history');
$assert($policyDb->count('finance_policy_commands') === 3, 'A successful save must record one record and one supersede command');
$supersedeReceipt = array_values(array_filter($policyDb->rows('finance_policy_commands'), static fn(array $row): bool => (string) $row['operation'] === 'supersede'));
$assert(count($supersedeReceipt) === 1 && (string) $supersedeReceipt[0]['result_state'] === 'superseded' && (int) $supersedeReceipt[0]['policy_version'] === 1, 'The supersede command must record its own declared state and typed result');
$auditedIds = array_map(static fn(array $row): int => (int) $row['aggregate_id'], $policyDb->rows('platform_audit_events'));
$assert(in_array((int) $saved['policy_id'], $auditedIds, true) && in_array((int) $saved['superseded']['policy_id'], $auditedIds, true), 'Both policy transitions must stay audited');

// 4. Replay is idempotent: the same posted key returns the recorded result and writes nothing.
$auditCount = $policyDb->count('platform_audit_events');
$replayed = $policyService->replaceActive($policyKey, $policyInput('non_payable'), 'policy-save-ok-record', 'policy-save-ok-supersede');
$assert(($replayed['idempotent'] ?? false) === true && (int) $replayed['policy_version'] === 2, 'A replay must converge on the recorded version');
$assert($policyDb->count('finance_policies') === 2 && $policyDb->count('finance_policy_commands') === 3 && $policyDb->count('platform_audit_events') === $auditCount, 'A replay must not duplicate a version, a command receipt or an audit row');
$assert($activeVersions($policyKey) === array(2), 'A replay must not create a duplicate active version');

// 5. Legacy data with two active versions: the write fails closed and the read diagnoses it. No
//    version is picked, no history is deleted, and no new version is recorded.
$legacyKey = 'INTERRUPTION_COMPENSATION_POLICY';
$seedPolicy($legacyKey, 1, 'payable', 'active', '2026-11-01 00:00:00');
$seedPolicy($legacyKey, 2, 'non_payable', 'active', '2026-11-05 00:00:00');
$assertRefusal(
    static fn() => $policyService->replaceActive($legacyKey, $policyInput('payable'), 'policy-save-legacy-record', 'policy-save-legacy-supersede'),
    'finance_policy_version_conflict',
    'A save over legacy double-active data must refuse instead of silently picking one'
);
$assert($activeVersions($legacyKey) === array(1, 2), 'A refused legacy save must preserve both recorded versions');
$assert(count(array_filter($policyDb->rows('finance_policies'), static fn(array $row): bool => (string) $row['policy_key'] === $legacyKey)) === 2, 'A refused legacy save must not record a third version');
$diagnosis = $policyService->policyState($legacyKey);
$assert($diagnosis['state'] === 'conflict' && $diagnosis['active_versions'] === array(1, 2) && $diagnosis['value'] === null, 'The administrative read must fail closed and name every active version');
$healthy = $policyService->policyState($policyKey);
$assert($healthy['state'] === 'active' && $healthy['value'] === 'non_payable' && $healthy['version'] === 2, 'A single-active key must read its one recorded version');

// A blocking reconciliation finding must gate statement issuance, and a run may only claim a match in
// its own unit. The decision units are pure, so they are exercised directly here, and the one read the
// issuance gate depends on is exercised against a recording fake database.
$reconciliationService = $read('src/Core/Application/Finance/FinanceReconciliationService.php');
$statementService = $read('src/Core/Application/Finance/TeacherStatementService.php');
$gate = $read('src/Core/Application/Finance/Integrity/FinanceReconciliationGate.php');
$rateIntegrity = $read('src/Core/Application/Finance/Integrity/FinanceRateIntegrity.php');
require_once $root . '/src/Admin/OperatorRefusalCopy.php';

// The issuance gate reads the open blocking findings of the Teacher and the statement's period, and the
// informational findings of the same run are never part of that read.
$contains($statementService, array(
    'FinanceReconciliationGate::openBlocking',
    '$this->reconciliation->openBlockingFindings(',
    '$this->reconciliation->findingResolutions(',
    'FinanceReconciliationGate::REASON',
), 'Statement issuance must refuse an unresolved blocking reconciliation finding for the statement period');
$contains($gate, array(
    "REASON='reconciliation_finding_open'",
    'public static function openBlocking',
    'public static function fingerprint',
    "\$severity!=='blocking'",
), 'The reconciliation gate must be a pure blocking-only decision over finding locations');
$contains($reconciliationService, array(
    'FinanceReconciliationIntegrity::counters($scope,$findings)',
    "if(\$tail['gap'])",
    'FinanceRateIntegrity::uncoveredTail(',
    "if((string)\$finding['severity']==='blocking')FinanceSupport::exception(FinanceReconciliationGate::REASON",
), 'A run must count in like units, report the open-ended rate gap and record each blocking finding as a resolvable debt');
$contains($rateIntegrity, array('public static function uncoveredTail', 'function covers'), 'The open-ended rate gap must be one pure coverage test of the recorded timeline');
$assert(substr_count($reconciliationService, "'matched_count'=>max(0,") === 0, 'A run must never derive a matched count by subtracting findings from Teachers');

// The refusal code is a declared blocking exception reason with an operator sentence: the coverage
// ratchet must pass without regenerating its baseline.
$assert(in_array('reconciliation_finding_open', \Delnavazan\Platform\Core\Application\Finance\FinanceRule::EXCEPTION_REASON_CODES, true), 'The reconciliation gate refusal must be a declared exception reason');
$assert(in_array('reconciliation_finding_open', \Delnavazan\Platform\Core\Application\Finance\FinanceRule::FINDING_CODES, true) === false, 'The gate refusal must not be a finding code');
$reasonMirror = array();
if (preg_match('/private static function finance_exception_reason\(string \$code\):bool\{(.*?)\n\t\}/s', $migration, $reasonBody)) {
    preg_match_all("/'([a-z0-9_]+)'/", $reasonBody[1], $reasonMatches);
    $reasonMirror = array_values(array_unique($reasonMatches[1]));
}
$ruleReasons = \Delnavazan\Platform\Core\Application\Finance\FinanceRule::EXCEPTION_REASON_CODES;
sort($reasonMirror); sort($ruleReasons);
$assert($reasonMirror === $ruleReasons, 'Migrator finance_exception_reason() must mirror FinanceRule::EXCEPTION_REASON_CODES exactly');
$assert(in_array('delivery_correction_propagation_failed', \Delnavazan\Platform\Core\Application\Finance\FinanceRule::EXCEPTION_REASON_CODES, true), 'Delivery propagation failure must be a declared durable exception reason');
$assert(\Delnavazan\Platform\Core\Application\Finance\FinanceSupport::blocking('reconciliation_finding_open') === true, 'The reconciliation gate refusal must raise a blocking exception');
$assert(\Delnavazan\Platform\Admin\OperatorRefusalCopy::sentence('reconciliation_finding_open') !== null, 'The reconciliation gate refusal must carry an operator sentence');

require_once $root . '/src/Core/Application/Finance/Integrity/FinanceReconciliationIntegrity.php';
require_once $root . '/src/Core/Application/Finance/Integrity/FinanceRateIntegrity.php';
require_once $root . '/src/Core/Application/Finance/Integrity/FinanceReconciliationGate.php';
require_once $root . '/src/Core/Infrastructure/Repository/FinanceRepository.php';
require_once $root . '/src/Core/Infrastructure/Repository/FinanceReconciliationRepository.php';

use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceRateIntegrity;
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceReconciliationGate;
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceReconciliationIntegrity;
use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceReconciliationRepository;

// ---- matched_count counts Teacher-periods, never Teachers minus findings. --------------------------
$counters = FinanceReconciliationIntegrity::counters(array(11, 12), array(
    array('finding_code' => 'teacher_rate_timeline_gap', 'severity' => 'blocking', 'teacher_id' => 11),
    array('finding_code' => 'payability_pending', 'severity' => 'blocking', 'teacher_id' => 11),
));
$assert($counters['line_count'] === 2 && $counters['matched_count'] === 1, 'A matched count must be the compared Teacher-periods that produced no finding');
$assert($counters['mismatch_count'] === 2 && $counters['unresolved_count'] === 2, 'Mismatches and unresolved counts must stay findings, not Teacher-periods');
$assert($counters['matched_count'] >= 0, 'A matched count can never go negative because it is not a subtraction of findings');
$clean = FinanceReconciliationIntegrity::counters(array(11, 12, 13), array(
    array('finding_code' => 'override_applied', 'severity' => 'informational', 'teacher_id' => 11),
));
$assert($clean['matched_count'] === 2 && $clean['mismatch_count'] === 1 && $clean['unresolved_count'] === 0, 'An informational finding is still a reported difference, so its Teacher-period is not matched — but it never counts as unresolved');

// ---- The open-ended rate gap is a tail, not a next-interval comparison. --------------------------
$rate = static fn(string $from, ?string $until, string $status = 'active'): object => (object) array(
    'effective_from' => $from, 'effective_until' => $until, 'status' => $status,
);
$tail = FinanceRateIntegrity::uncoveredTail(array(
    $rate('2026-01-01 00:00:00', '2026-06-30 23:59:59'),
), '2026-07-01 00:00:00');
$assert($tail['gap'] === true && (string) $tail['rate']->effective_from === '2026-01-01 00:00:00', 'A timeline that stops before the period must be reported as a gap naming its last interval');
$assert(FinanceRateIntegrity::uncoveredTail(array($rate('2026-01-01 00:00:00', null)), '2027-01-01 00:00:00')['gap'] === false, 'An open-ended interval must cover any later period');
$assert(FinanceRateIntegrity::uncoveredTail(array($rate('2026-01-01 00:00:00', '2026-06-30 23:59:59'), $rate('2026-07-01 00:00:00', null, 'superseded')), '2026-08-01 00:00:00')['gap'] === false, 'A later interval must cover the period instead of reporting a gap');
$assert(FinanceRateIntegrity::uncoveredTail(array($rate('2026-01-01 00:00:00', '2026-06-30 23:59:59')), '2025-07-01 00:00:00')['gap'] === false, 'A period that precedes the whole recorded timeline is not a tail gap');
$assert(FinanceRateIntegrity::uncoveredTail(array(), '2026-07-01 00:00:00')['gap'] === false, 'A Teacher with no recorded rate yet must not be reported as a tail gap');
$withdrawn = FinanceRateIntegrity::uncoveredTail(array($rate('2026-01-01 00:00:00', '2026-06-30 23:59:59', 'withdrawn')), '2026-07-01 00:00:00');
$assert($withdrawn['gap'] === true && $withdrawn['rate'] === null, 'A withdrawn interval can never cover the period, and no live interval is invented');

// ---- The issuance gate: blocking, resolved, stale and informational findings. --------------------
// A finding detected by a run and the same finding reloaded from the database must resolve on one
// fingerprint, or resolving the debt could never clear it.
$detectedAt = '2026-07-02 03:00:00';
$detected = array('finding_code' => 'teacher_rate_timeline_gap', 'severity' => 'blocking', 'teacher_id' => 7, 'lesson_id' => null, 'statement_id' => null, 'snapshot_id' => null, 'detected_at' => $detectedAt);
$stored = (object) array('id' => '11', 'finding_code' => 'teacher_rate_timeline_gap', 'severity' => 'blocking', 'teacher_id' => '7', 'lesson_id' => null, 'statement_id' => null, 'snapshot_id' => null, 'detected_at' => $detectedAt, 'run_id' => '3', 'period_start_utc' => '2026-07-01 00:00:00', 'period_end_utc' => '2026-08-01 00:00:00');
$assert(FinanceReconciliationGate::fingerprint($detected) === FinanceReconciliationGate::fingerprint($stored), 'A detected finding and its stored row must share one resolution fingerprint');
$fingerprint = FinanceReconciliationGate::fingerprint($stored);
$assert(count(FinanceReconciliationGate::openBlocking(array($stored), array())) === 1, 'An unresolved blocking finding must block');
$assert(FinanceReconciliationGate::openBlocking(array($stored), array($fingerprint => '2026-07-03 00:00:00')) === array(), 'A finding resolved after it was detected must no longer block');
$assert(count(FinanceReconciliationGate::openBlocking(array($stored), array($fingerprint => '2026-07-01 00:00:00'))) === 1, 'A resolution recorded before the finding was detected must not close it');
$informational = (object) array_merge((array) $stored, array('severity' => 'informational'));
$assert(FinanceReconciliationGate::openBlocking(array($informational), array()) === array(), 'An informational finding must never block issuance');
$assert(count(FinanceReconciliationGate::openBlocking(array($stored), array(FinanceReconciliationGate::fingerprint((object) array_merge((array) $stored, array('lesson_id' => '12'))) => '2026-07-03 00:00:00'))) === 1, 'A resolution at another location must not close this finding');

// The one read the issuance gate performs returns the period's blocking findings and their resolutions,
// and it prepares the period as a half-open overlap rather than a text scan.
final class DznFinanceReconciliationGateFakeWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    /** @var list<object> */
    public array $findings = array();
    /** @var list<object> */
    public array $resolutions = array();
    /** @var list<string> */
    public array $queries = array();
    public function prepare(string $sql, ...$args): string {
        $this->queries[] = $sql;
        return (string) preg_replace('/%[ds]/', "'%s'", $sql);
    }
    public function get_results(string $sql): array {
        $this->queries[] = $sql;
        if (str_contains($sql, 'finance_reconciliation_findings')) return $this->findings;
        if (str_contains($sql, 'finance_exceptions')) return $this->resolutions;
        return array();
    }
}
$previousWpdb = $GLOBALS['wpdb'] ?? null;
$gateDb = new DznFinanceReconciliationGateFakeWpdb();
$gateDb->findings = array($stored);
$GLOBALS['wpdb'] = $gateDb;
$reconciliationRepository = new FinanceReconciliationRepository();
$periodFindings = $reconciliationRepository->openBlockingFindings(7, '2026-07-01 00:00:00', '2026-08-01 00:00:00');
$assert(count($periodFindings) === 1, 'The issuance gate must read the period blocking findings');
$assert(str_contains($gateDb->queries[0], "finding.severity='blocking'") && str_contains($gateDb->queries[0], "run.state='completed'") && str_contains($gateDb->queries[0], 'run.period_start_utc<%s AND run.period_end_utc>%s'), 'The gate read must filter blocking findings of a completed run by period overlap');
$assert($reconciliationRepository->findingResolutions(array()) === array(), 'A gate read with no findings must not query resolutions');
$gateDb->resolutions = array((object) array('fingerprint' => $fingerprint, 'resolved_at' => '2026-07-03 00:00:00'));
$resolutions = $reconciliationRepository->findingResolutions(array($fingerprint));
$assert(($resolutions[$fingerprint] ?? null) === '2026-07-03 00:00:00', 'The gate must read the latest resolution instant of a finding location');
$assert(FinanceReconciliationGate::openBlocking($periodFindings, $resolutions) === array(), 'A resolved finding must allow the statement to issue');
$gateDb->resolutions = array();
$assert(count(FinanceReconciliationGate::openBlocking($periodFindings, $reconciliationRepository->findingResolutions(array($fingerprint)))) === 1, 'An open finding must refuse the statement');
$GLOBALS['wpdb'] = $previousWpdb;

// Finance diagnostics must classify the durable severity vocabulary it actually records.
$diagnostics = $read('src/Core/Application/Diagnostics/DiagnosticRegistry.php');
$contains($diagnostics, array(
    "severity IN ('blocking','error','critical')",
    'finance_exceptions_high',
    "state='draft' AND updated_at",
), 'Finance diagnostics must count a blocking exception as high severity and only stale drafts as stalled statements');
$assert(!str_contains($diagnostics, "state IN ('draft','pending')"), 'Finance diagnostics must not query a statement state that does not exist');

// A newly supported currency must appear in the regional price table with a suggested amount the
// operator reviews, so a region can never go live silently unpriced.
$financeAdmin = $read('src/Admin/Controller/FinanceAdminController.php');
$contains($financeAdmin, array(
    'RegionalPricingRule::suggestedStandardAmountMinor($currency)',
    'Not configured · suggested ',
), 'Every unpriced region must be prefilled with its suggested amount in the regional price settings');

// Legacy introductory Lessons complete through the legacy Lesson authority, never the canonical
// lifecycle, so their Finance snapshot needs the same durable completion proof and legacy schedule
// anchor. The operator recovery command is report-first and delegates entirely to the canonical
// retry seam; it performs no direct database mutation itself.
$lessonService = $read('src/Core/Application/LessonService.php');
$orchestration = $read('src/Core/Application/Finance/LessonFinanceOrchestrationService.php');
$captureContext = $read('src/Core/Application/Finance/LessonFinanceCaptureContext.php');
$recoveryCommand = $read('src/Admin/Cli/FinanceRecoveryCommand.php');
$snapshotService = $read('src/Core/Application/Finance/LessonFinanceSnapshotService.php');
$contains($lessonService, array('captureAfterCompletion($lessonId,\'legacy_intro_completion\')', 'error_log(\'[Delnavazan finance] legacy introductory snapshot capture failed:'), 'Legacy introductory completion must invoke Finance capture after commit without reversing completion');
$contains($orchestration, array('lesson_schedule_versions', 'current_schedule_version_id', "lesson.record_model='legacy_phase1'", "lesson.lesson_type='introductory'", 'lesson.term_id IS NULL'), 'Legacy introductory capture must use the current unsuperseded legacy schedule anchor');
$contains($orchestration, array('existingSnapshotId(', "'lesson-finance-capture-converged:'", 'payability->effective($lessonId)'), 'Existing-snapshot convergence and truthful replay disposition must be owned by the orchestration seam');
$contains($snapshotService, array('function existingSnapshotId('), 'The snapshot service must expose read-only existing-snapshot detection');
$contains($captureContext, array("'legacy_intro_completion'=>'legacy_intro_completed'", "record_model??'')!=='legacy_phase1'", "status??'')!=='completed'", 'lesson_schedule_versions'), 'The legacy intro completion proof must require durable legacy completion facts');
$contains($recoveryCommand, array("add_command('dzn-finance'", 'function backfill_snapshot(', "CONFIRM = 'BACKFILL_FINANCE_SNAPSHOT'", "current_user_can('manage_options')", "current_user_can('dzn_manage_finance_statements')", 'retryCapture($lessonId)', 'No change made.', 'Invalid confirmation token', 'Immutable Finance snapshot #', 'payability remains pending', 'function preflight(', 'intro_policy=', 'rate='), 'Finance recovery must be admin-authorised, report-first, token-checked, truthful, preflight-reading and delegate to retryCapture');
$contains($platform, array('FinanceRecoveryCommand::register()'), 'The Finance recovery CLI must be registered with the other WP-CLI operator commands');
foreach (array('UPDATE ', 'INSERT INTO', 'DELETE FROM') as $forbiddenWrite) {
    $assert(!str_contains($recoveryCommand, $forbiddenWrite), 'Finance recovery CLI must not write directly: ' . $forbiddenWrite);
}

echo "finance-administration-contract: OK\n";
