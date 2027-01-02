<?php
/**
 * Disposable WordPress/MariaDB proof for the finance administration redesign.
 * Run with: DZN_FINANCE_RUNTIME_TEST=authority wp eval-file ... --user=1
 */
if (getenv('DZN_FINANCE_RUNTIME_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Finance administration runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\CommercialCatalogueService;
use Delnavazan\Platform\Core\Application\Finance\FinanceIdempotency;
use Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException;
use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Application\Finance\FinanceSettingsService;
use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;
use Delnavazan\Platform\Core\Application\Finance\LessonFinanceCaptureRecoveryService;
use Delnavazan\Platform\Core\Application\Finance\TeacherStatementService;
use Delnavazan\Platform\Core\Application\Finance\LedgerCsvImportService;
use Delnavazan\Platform\Core\Application\Finance\Read\FinanceAdminReadService;
use Delnavazan\Platform\Core\Application\Finance\Intro\{IntroCheckoutInitiationService,IntroCheckoutReturnReadService,IntroPaymentService};
use Delnavazan\Platform\Core\Application\Finance\Pricing\{PricingMoney,RegionalPricingService};
use Delnavazan\Platform\Core\Application\Finance\TeacherRateInheritanceService;
use Delnavazan\Platform\Core\Application\Finance\TeacherRateService;
use Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementBatchService;
use Delnavazan\Platform\Admin\Controller\FinanceAdminController;
use Delnavazan\Platform\Admin\Controller\FinanceReconciliationController;
use Delnavazan\Platform\Core\Application\TeacherService;
use Delnavazan\Platform\Core\Infrastructure\Migration\Migrator;
use Delnavazan\Platform\Core\Support\Identifier;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
wp_set_current_user(1);
function dzn_fin_runtime_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function dzn_fin_runtime_count(string $table): int { global $wpdb; return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}dzn_{$table}"); }

dzn_fin_runtime_assert((string) DZN_PLATFORM_SCHEMA_VERSION === '67', 'Finance runtime requires the current package schema');
dzn_fin_runtime_assert((string) get_option('dzn_platform_schema_version') === '67', 'The current schema must be installed');
dzn_fin_runtime_assert(in_array('060_manual_refund_reservations', (array) get_option('dzn_platform_completed_migrations', array()), true), 'Migration 060 must be recorded');
dzn_fin_runtime_assert(in_array('061_statement_email_outbox', (array) get_option('dzn_platform_completed_migrations', array()), true), 'Migration 061 must be recorded');
dzn_fin_runtime_assert(in_array('062_statement_batch_runs', (array) get_option('dzn_platform_completed_migrations', array()), true), 'Migration 062 must be recorded');
dzn_fin_runtime_assert(in_array('063_finance_notification_outbox', (array) get_option('dzn_platform_completed_migrations', array()), true), 'Migration 063 must be recorded');
dzn_fin_runtime_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$p}finance_manual_refund_reservations'") === 1, 'The manual refund reservation table must exist');

/* ---------------------------------------------------------------- golden-hour window-definition repair */
// A migrated legacy detail can carry a blank window definition. The repair may restore only the exact
// window its own breakdown recorded; it must never invent one, and a correction of a record it could
// not restore must refuse with the declared code instead of a date parse error.
dzn_fin_runtime_assert(in_array('088_golden_hour_window_definition_repair', (array) get_option('dzn_platform_completed_migrations', array()), true), 'Migration 088 must be recorded');
dzn_fin_runtime_assert(in_array('090_finance_cashbook_automation', (array) get_option('dzn_platform_completed_migrations', array()), true), 'Migration 090 must be recorded');
dzn_fin_runtime_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$p}finance_cash_source_links'") === 1, 'The cashbook source-link table must exist');
$ghNow = gmdate('Y-m-d H:i:s');
$ghBreakdown = static fn(string $start, string $end): string => wp_json_encode(array(array('basis_points'=>2000,'seconds'=>3600,'minutes'=>60,'bonus_minor'=>800,'window_start'=>$start,'window_end'=>$end,'weekdays'=>array(1,2,3,4,5))));
$ghRows = array(
    990088001 => array('window_breakdown' => $ghBreakdown('16:00','21:00'), 'window_definitions' => wp_json_encode(array(array('source'=>'AU','timezone'=>'Australia/Brisbane','weekdays'=>array(1,2,3,4,5),'start'=>'','end'=>'21:00','bonus_basis_points'=>2000)))),
    990088002 => array('window_breakdown' => $ghBreakdown('',''), 'window_definitions' => null),
);
foreach (array(990088001, 990088002) as $ghSnapshot) {
    dzn_fin_runtime_assert($wpdb->insert($p . 'finance_golden_hour_details', array(
        'snapshot_id' => $ghSnapshot, 'snapshot_correction_id' => 0, 'snapshot_version_reference' => 'S' . $ghSnapshot . ':C0',
        'lesson_id' => $ghSnapshot, 'policy_setting_version' => 3, 'service_area_key' => 'AU', 'policy_timezone' => 'Australia/Brisbane',
        'lesson_starts_at_utc' => '2026-10-05 06:00:00', 'lesson_ends_at_utc' => '2026-10-05 07:00:00',
        'base_amount_minor' => 4000, 'currency' => 'AUD', 'eligible_seconds' => 3600, 'eligible_minutes' => 60,
        'window_breakdown' => $ghRows[$ghSnapshot]['window_breakdown'], 'window_definitions' => $ghRows[$ghSnapshot]['window_definitions'],
        'total_bonus_minor' => 800, 'committed_total_minor' => 4800, 'calculation_version' => 'golden_hour_pay_v1',
        'calculation_outcome' => 'bonus_applied', 'created_at' => $ghNow, 'created_by' => 1,
    )) === 1, 'The synthetic golden-hour detail fixture must insert');
}
$doneGh = array_values(array_filter((array) get_option('dzn_platform_completed_migrations', array()), static fn($migration): bool => $migration !== '088_golden_hour_window_definition_repair'));
update_option('dzn_platform_completed_migrations', $doneGh, false);
Migrator::maybe_upgrade();
$ghRepairId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_golden_hour_details WHERE snapshot_version_reference=%s", 'S990088001:C0'));
$ghMissing = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_golden_hour_details WHERE snapshot_version_reference=%s", 'S990088002:C0'));
$ghRestored = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT window_definitions FROM {$p}finance_golden_hour_details WHERE id=%d", $ghRepairId)), true);
dzn_fin_runtime_assert(is_array($ghRestored) && count($ghRestored) === 1 && (string) $ghRestored[0]['start'] === '16:00' && (string) $ghRestored[0]['end'] === '21:00' && (string) $ghRestored[0]['timezone'] === 'Australia/Brisbane', 'The repair must restore exactly the recorded legacy window');
dzn_fin_runtime_assert($ghMissing !== null && $ghMissing->window_definitions === null && (int) $ghMissing->committed_total_minor === 4800, 'An unreadable legacy window must stay unrecorded with its committed amounts intact');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}dzn_platform_audit_events WHERE aggregate_type='finance_golden_hour_details' AND aggregate_id=%d AND event_type='golden_hour_window_definitions_repaired'", $ghRepairId)) === 1, 'A restored definition must be audited once');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}dzn_platform_audit_events WHERE aggregate_type='finance_golden_hour_details' AND aggregate_id=%d AND event_type='golden_hour_window_definition_review_required'", (int) $ghMissing->id)) === 1, 'An unreadable paying window must be reported for operator correction');
$ghRefusal = null;
try {
    (new \Delnavazan\Platform\Core\Application\Finance\GoldenHourPayService())->correctBase(990088002, 990088002, 7001, 4200, 'AUD', 1, $ghNow);
} catch (\Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException $error) {
    $ghRefusal = $error;
}
dzn_fin_runtime_assert($ghRefusal !== null && $ghRefusal->reasonCode() === 'golden_hour_window_definition_invalid', 'A correction of an unreadable recorded window must refuse with the declared code');
dzn_fin_runtime_assert(str_contains($ghRefusal->summary(), 'policy version 3'), 'The refusal must name the recorded policy version');
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}dzn_platform_audit_events WHERE aggregate_type='finance_golden_hour_details' AND aggregate_id IN (%d,%d)", $ghRepairId, (int) $ghMissing->id));
$wpdb->query($wpdb->prepare("DELETE FROM {$p}finance_golden_hour_details WHERE snapshot_version_reference IN (%s,%s)", 'S990088001:C0', 'S990088002:C0'));

/* ---------------------------------------------------------------- regional price authority + conflicts */
foreach (array('commercial_commands','commercial_capacity_claim_intervals','commercial_capacity_claims','commercial_recurring_patterns','commercial_obligation_settlements','commercial_payment_facts','commercial_payment_evidence','commercial_term_funding_plans','commercial_entitlements','commercial_purchases','commercial_offer_obligations','commercial_offer_policies','commercial_offer_adjustments','commercial_offers','commercial_promotion_redemptions','commercial_account_adjustment_events','commercial_account_adjustments','commercial_promotions','commercial_prices','commercial_products','commercial_policies','commercial_account_roots','commercial_exceptions') as $table) $wpdb->query("DELETE FROM {$p}{$table}");
foreach (array('finance_regional_prices','finance_golden_hour_details','finance_settings','finance_manual_refund_events','finance_manual_refund_reservations','finance_statement_email_attempts','finance_statement_email_intents','finance_statement_batch_runs','finance_notification_intents','intro_payment_events','intro_checkout_sessions','intro_payment_obligations','intro_payment_commands') as $table) $wpdb->query("DELETE FROM {$p}{$table}");

$pricingEmpty = new RegionalPricingService();
dzn_fin_runtime_assert($pricingEmpty->activeAll() === array() && $pricingEmpty->conflicts() === array(), 'An empty catalogue must have no invented regional price or conflict');

$suffix = strtolower(substr(hash('sha256', (string) microtime(true)), 0, 8));
$instrumentA = (new \Delnavazan\Platform\Core\Application\CatalogueService())->instrument(array('slug' => 'finance-runtime-a-' . $suffix, 'name_fa' => 'تار آزمون ' . $suffix, 'name_en' => 'Test Tar ' . $suffix, 'status' => 'active'));
$instrumentB = (new \Delnavazan\Platform\Core\Application\CatalogueService())->instrument(array('slug' => 'finance-runtime-b-' . $suffix, 'name_fa' => 'پیانو آزمون ' . $suffix, 'name_en' => 'Test Piano ' . $suffix, 'status' => 'active'));
$courseA = (new \Delnavazan\Platform\Core\Application\CatalogueService())->course(array('instrument_id' => $instrumentA, 'name_fa' => 'کلاس استاندارد تار ' . $suffix, 'name_en' => 'Standard Tar ' . $suffix, 'course_type' => 'standard', 'status' => 'active', 'default_duration_minutes' => 30, 'default_buffer_minutes' => 15));
$courseB = (new \Delnavazan\Platform\Core\Application\CatalogueService())->course(array('instrument_id' => $instrumentB, 'name_fa' => 'کلاس استاندارد پیانو ' . $suffix, 'name_en' => 'Standard Piano ' . $suffix, 'course_type' => 'standard', 'status' => 'active', 'default_duration_minutes' => 30, 'default_buffer_minutes' => 15));
$now = gmdate('Y-m-d H:i:s');
$productA = (int) $wpdb->insert($p . 'commercial_products', array('uid' => Identifier::uid(), 'course_id' => $courseA, 'name_fa' => 'Tar ' . $suffix, 'name_en' => 'Tar ' . $suffix, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null));
$productA = (int) $wpdb->insert_id;
$productB = (int) $wpdb->insert($p . 'commercial_products', array('uid' => Identifier::uid(), 'course_id' => $courseB, 'name_fa' => 'Piano ' . $suffix, 'name_en' => 'Piano ' . $suffix, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null));
$productB = (int) $wpdb->insert_id;
dzn_fin_runtime_assert($productA > 0 && $productB > 0, 'Commercial products required');

$priceA = (int) $wpdb->insert($p . 'commercial_prices', array('uid' => Identifier::uid(), 'product_id' => $productA, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 1000, 'status' => 'active', 'active_slot' => 1, 'effective_from' => $now, 'effective_until' => null, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null));
$priceA = (int) $wpdb->insert_id;
$priceB = (int) $wpdb->insert($p . 'commercial_prices', array('uid' => Identifier::uid(), 'product_id' => $productB, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 1500, 'status' => 'active', 'active_slot' => 1, 'effective_from' => $now, 'effective_until' => null, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null));
$priceB = (int) $wpdb->insert_id;

$pricing = new RegionalPricingService();
$subscriberId = (int) wp_insert_user(array('user_login' => 'finance-runtime-subscriber-' . $suffix, 'user_pass' => wp_generate_password(24), 'role' => 'subscriber'));
wp_set_current_user($subscriberId);
try { $pricing->saveRegion(array('region_code' => 'AU', 'currency' => 'AUD', 'standard_price' => '99.00', 'introductory_mode' => 'free', 'effective_from' => $now)); throw new RuntimeException('Unauthorised regional price change was accepted'); }
catch (RuntimeException $error) { dzn_fin_runtime_assert($error->getMessage() === 'Unauthorized', 'Unauthorised regional price change must fail closed'); }
wp_set_current_user(1);
$conflicts = $pricing->conflicts();
$auConflict = array_values(array_filter($conflicts, static fn(array $row): bool => $row['region_code'] === 'AU'));
dzn_fin_runtime_assert($auConflict !== array(), 'Conflicting AU course prices must be reported');

$saved = $pricing->saveRegion(array('region_code' => 'AU', 'currency' => 'AUD', 'standard_price' => '40.00', 'introductory_mode' => 'paid', 'introductory_price' => '10.00', 'effective_from' => $now));
dzn_fin_runtime_assert((int) $saved['price_id'] > 0, 'Regional price save must succeed');
$activeA = (int) $wpdb->get_var($wpdb->prepare("SELECT amount_minor FROM {$p}commercial_prices WHERE product_id=%d AND region_code='AU' AND active_slot=1", $productA));
$activeB = (int) $wpdb->get_var($wpdb->prepare("SELECT amount_minor FROM {$p}commercial_prices WHERE product_id=%d AND region_code='AU' AND active_slot=1", $productB));
dzn_fin_runtime_assert($activeA === 4000 && $activeB === 4000, 'Every standard Course in AUD must use the same 4000 minor-unit price');
$oldA = (int) $wpdb->get_var($wpdb->prepare("SELECT amount_minor FROM {$p}commercial_prices WHERE id=%d", $priceA));
dzn_fin_runtime_assert($oldA === 1000, 'Historical product price must not be rewritten');

$savedUs = $pricing->saveRegion(array('region_code' => 'US', 'currency' => 'USD', 'standard_price' => '55.00', 'introductory_mode' => 'free', 'effective_from' => $now));
dzn_fin_runtime_assert((int) $savedUs['price_id'] > 0, 'US regional price save must succeed');
$usPrices = (array) $wpdb->get_col("SELECT price.amount_minor FROM {$p}commercial_prices price INNER JOIN {$p}commercial_products product ON product.id=price.product_id WHERE price.region_code='US' AND price.active_slot=1 AND product.id IN ({$productA},{$productB})");
dzn_fin_runtime_assert(count($usPrices) === 2 && array_unique(array_map('intval', $usPrices)) === array(5500), 'Every standard Course in USD must use the manually configured 5500 price');

$offerSuffix = Identifier::uid();
$offerInserted = $wpdb->insert($p . 'commercial_offers', array(
    'uid' => $offerSuffix, 'reference_code' => null, 'beneficiary_student_id' => 999999, 'authority_basis' => 'staff_attestation',
    'principal_link_id' => null, 'guardian_grant_id' => null, 'source_kind' => 'continuation_case', 'continuation_case_id' => 999999,
    'intro_lesson_id' => 999999, 'slot_authority_id' => null, 'reservation_id' => null, 'student_id' => 999999,
    'teacher_id' => 999999, 'course_id' => $courseA, 'product_id' => $productA, 'course_price_id' => $priceA,
    'region_code' => 'AU', 'currency' => 'AUD', 'base_amount_minor' => 1000, 'discount_total_minor' => 0,
    'amount_due_minor' => 1000, 'plan_kind' => 'full', 'committed_sessions' => 12, 'promotion_id' => null,
    'promotion_amount_minor' => null, 'account_adjustment_id' => null, 'account_adjustment_amount_minor' => null,
    'calculation_version' => 'commercial_pricing_v1', 'evidence_channel' => 'staff_record', 'evidence_reference_digest' => hash('sha256', 'runtime-offer'),
    'evidence_at' => $now, 'issued_at' => $now, 'expires_at' => null, 'state' => 'issued', 'offer_version' => 1,
    'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
));
dzn_fin_runtime_assert($offerInserted === 1, 'Historical offer fixture required');
$offerId = (int) $wpdb->insert_id;
$pricing->saveRegion(array('region_code' => 'AU', 'currency' => 'AUD', 'standard_price' => '42.00', 'introductory_mode' => 'paid', 'introductory_price' => '12.00', 'effective_from' => gmdate('Y-m-d H:i:s')));
$offerPriceId = (int) $wpdb->get_var($wpdb->prepare("SELECT course_price_id FROM {$p}commercial_offers WHERE id=%d", $offerId));
$offerPriceAmount = (int) $wpdb->get_var($wpdb->prepare("SELECT amount_minor FROM {$p}commercial_prices WHERE id=%d", $offerPriceId));
dzn_fin_runtime_assert($offerPriceId === $priceA && $offerPriceAmount === 1000, 'An existing offer must retain its recorded price row and amount');

$resolvedA = (new CommercialCatalogueService())->resolvePrice($productA, 'AU');
$resolvedB = (new CommercialCatalogueService())->resolvePrice($productB, 'AU');
dzn_fin_runtime_assert((int) $resolvedA->amount_minor === (int) $resolvedB->amount_minor, 'Checkout resolution must be identical across standard Courses');

/* ---------------------------------------------------------------- migration repeatability */
$before = array('regional' => dzn_fin_runtime_count('finance_regional_prices'), 'settings' => dzn_fin_runtime_count('finance_settings'), 'intro' => dzn_fin_runtime_count('intro_payment_obligations'));
Migrator::maybe_upgrade();
Migrator::maybe_upgrade();
$after = array('regional' => dzn_fin_runtime_count('finance_regional_prices'), 'settings' => dzn_fin_runtime_count('finance_settings'), 'intro' => dzn_fin_runtime_count('intro_payment_obligations'));
dzn_fin_runtime_assert($before === $after, 'Repeated migration must not duplicate regional/settings/intro rows');
dzn_fin_runtime_assert((string) get_option('dzn_platform_schema_version') === '67', 'Repeated migration must retain the current schema');

/* ---------------------------------------------------------------- duplicate finance exceptions (087)
   §13.2: one open exception per fingerprint is a database invariant. The writer used to read an open
   row and then insert, so two concurrent evaluations could both insert; the unique open fingerprint
   plus the writer's read-back now make the second raise converge on the first row. The migration also
   reconciles open duplicates that predate the index without deleting a row. */
$exceptionTeacher = 900000000 + (int) (hexdec(substr(hash('sha256', 'exception-teacher-' . $suffix), 0, 6)) % 1000000);
$exceptionLesson = 800000000 + (int) (hexdec(substr(hash('sha256', 'exception-lesson-' . $suffix), 0, 6)) % 1000000);
$exceptionScope = array('teacher_id' => $exceptionTeacher, 'lesson_id' => $exceptionLesson);
$exceptionReason = 'snapshot_missing_for_lesson';
$exceptionAt = gmdate('Y-m-d H:i:s', time() - 60);
$firstExceptionId = \Delnavazan\Platform\Core\Application\Finance\FinanceSupport::exception($exceptionReason, 'Synthetic duplicate fixture', $exceptionScope, 1, $exceptionAt);
$secondExceptionId = \Delnavazan\Platform\Core\Application\Finance\FinanceSupport::exception($exceptionReason, 'Synthetic duplicate fixture', $exceptionScope, 1, $exceptionAt);
dzn_fin_runtime_assert($firstExceptionId === $secondExceptionId, 'Two identical raises must converge on one exception row');
$exceptionFingerprint = FinanceIdempotency::fingerprint($exceptionReason, array('teacher_id' => $exceptionTeacher, 'lesson_id' => $exceptionLesson, 'statement_id' => null, 'snapshot_id' => null));
$openRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE fingerprint=%s AND state='open'", $exceptionFingerprint));
$openRow = $wpdb->get_row($wpdb->prepare("SELECT id,occurrence_count,open_fingerprint FROM {$p}finance_exceptions WHERE fingerprint=%s AND state='open'", $exceptionFingerprint));
dzn_fin_runtime_assert($openRows === 1 && (int) $openRow->id === $firstExceptionId, 'Two identical raises must leave exactly one open row');
dzn_fin_runtime_assert((string) $openRow->open_fingerprint === $exceptionFingerprint, 'The surviving open row must hold the unique open-fingerprint slot');
dzn_fin_runtime_assert((int) $openRow->occurrence_count === 2, 'A converged raise must still count its occurrence');
$distinctScope = array('teacher_id' => $exceptionTeacher, 'lesson_id' => $exceptionLesson + 1);
$distinctExceptionId = \Delnavazan\Platform\Core\Application\Finance\FinanceSupport::exception($exceptionReason, 'Synthetic distinct fixture', $distinctScope, 1, $exceptionAt);
dzn_fin_runtime_assert($distinctExceptionId !== $firstExceptionId, 'A different fingerprint must remain a distinct open exception');

/* The unique scope is enforced by the database, so even a direct writer that skips the read still
   cannot leave two open rows for one cause. */
$uniqueIndex = $wpdb->get_row($wpdb->prepare('SHOW INDEX FROM ' . $p . 'finance_exceptions WHERE Key_name=%s', 'open_fingerprint'));
dzn_fin_runtime_assert($uniqueIndex !== null && (int) $uniqueIndex->Non_unique === 0, 'The open fingerprint scope must be a unique index');
$rawFingerprint = hash('sha256', 'finance-exception-raw-' . $suffix);
$rawRow = array('uid' => Identifier::uid(), 'reference_code' => null, 'reason_code' => $exceptionReason, 'severity' => 'blocking', 'state' => 'open', 'fingerprint' => $rawFingerprint, 'open_fingerprint' => $rawFingerprint, 'summary' => 'Synthetic unique proof', 'safe_detail' => null, 'detected_at' => $exceptionAt, 'last_seen_at' => $exceptionAt, 'occurrence_count' => 1, 'created_at' => $exceptionAt, 'created_by' => 1, 'updated_at' => $exceptionAt, 'updated_by' => 1);
dzn_fin_runtime_assert($wpdb->insert($p . 'finance_exceptions', $rawRow) === 1, 'The synthetic open exception fixture must insert');
$rawId = (int) $wpdb->insert_id;
$oldSuppress = $wpdb->suppress_errors(true);
$duplicateInsert = $wpdb->insert($p . 'finance_exceptions', $rawRow);
$duplicateError = $wpdb->last_error;
$wpdb->suppress_errors($oldSuppress);
dzn_fin_runtime_assert($duplicateInsert === false && str_contains($duplicateError, 'Duplicate entry'), 'The database must refuse a second open row for one fingerprint');

/* A duplicated blocking cause must never double-count as two statement blockers. */
$statementRepository = new \Delnavazan\Platform\Core\Infrastructure\Repository\FinanceStatementRepository();
$blockingRows = $statementRepository->blockingExceptions($exceptionTeacher, gmdate('Y-m-d H:i:s', time() - 86400), gmdate('Y-m-d H:i:s', time() + 86400));
$blockingForCause = array_values(array_filter($blockingRows, static fn(object $row): bool => (string) $row->fingerprint === $exceptionFingerprint));
dzn_fin_runtime_assert(count($blockingForCause) === 1, 'One duplicated cause must yield exactly one statement blocking row');

/* Simulate a pre-087 database: no open-fingerprint scope, two open duplicates of one fingerprint and
   one genuinely resolved row of that same fingerprint. The migration must keep the earliest open row,
   absorb the duplicates' occurrences, close the later duplicates without deleting them, leave the
   resolved history untouched and record one audit row per merge. */
$wpdb->query("ALTER TABLE {$p}finance_exceptions DROP INDEX open_fingerprint");
$wpdb->query("ALTER TABLE {$p}finance_exceptions DROP COLUMN open_fingerprint");
$migrationFingerprint = hash('sha256', 'finance-exception-migration-' . $suffix);
$resolvedAt = gmdate('Y-m-d H:i:s', time() - 7200);
$earlierSeen = gmdate('Y-m-d H:i:s', time() - 3600);
$laterSeen = gmdate('Y-m-d H:i:s', time() - 60);
$legacyRow = static function (string $fingerprint, string $state, int $occurrences, string $lastSeen, ?string $note) use ($exceptionAt, $resolvedAt): array {
    return array('uid' => Identifier::uid(), 'reference_code' => null, 'reason_code' => 'snapshot_missing_for_lesson', 'severity' => 'blocking', 'state' => $state, 'fingerprint' => $fingerprint, 'summary' => 'Synthetic legacy duplicate', 'safe_detail' => null, 'detected_at' => $exceptionAt, 'last_seen_at' => $lastSeen, 'occurrence_count' => $occurrences, 'resolved_at' => $state === 'resolved' ? $resolvedAt : null, 'resolved_by' => $state === 'resolved' ? 1 : null, 'resolution_note' => $note, 'created_at' => $exceptionAt, 'created_by' => 1, 'updated_at' => $exceptionAt, 'updated_by' => 1);
};
$wpdb->insert($p . 'finance_exceptions', $legacyRow($migrationFingerprint, 'open', 2, $earlierSeen, null));
$earliestOpenId = (int) $wpdb->insert_id;
$wpdb->insert($p . 'finance_exceptions', $legacyRow($migrationFingerprint, 'resolved', 1, $earlierSeen, 'Historical resolution'));
$historicalResolvedId = (int) $wpdb->insert_id;
$wpdb->insert($p . 'finance_exceptions', $legacyRow($migrationFingerprint, 'open', 5, $laterSeen, null));
$mergedOpenId = (int) $wpdb->insert_id;
dzn_fin_runtime_assert($earliestOpenId > 0 && $historicalResolvedId > 0 && $mergedOpenId > $earliestOpenId, 'The legacy duplicate fixture must have a later duplicate row');
$completedMigrations = array_values(array_filter((array) get_option('dzn_platform_completed_migrations', array()), static fn(string $id): bool => $id !== '087_finance_exception_dedupe'));
update_option('dzn_platform_completed_migrations', $completedMigrations, false);
update_option('dzn_platform_schema_version', '86', false);
Migrator::maybe_upgrade();
dzn_fin_runtime_assert((string) get_option('dzn_platform_schema_version') === '67', 'The dedupe migration must keep schema 61');
dzn_fin_runtime_assert(in_array('087_finance_exception_dedupe', (array) get_option('dzn_platform_completed_migrations', array()), true), 'The dedupe migration must join the completed ledger');
$survivor = $wpdb->get_row($wpdb->prepare("SELECT id,state,occurrence_count,last_seen_at,open_fingerprint FROM {$p}finance_exceptions WHERE id=%d", $earliestOpenId));
$mergedRow = $wpdb->get_row($wpdb->prepare("SELECT state,resolved_by,resolution_note,open_fingerprint FROM {$p}finance_exceptions WHERE id=%d", $mergedOpenId));
$historyRow = $wpdb->get_row($wpdb->prepare("SELECT state,resolution_note FROM {$p}finance_exceptions WHERE id=%d", $historicalResolvedId));
dzn_fin_runtime_assert($survivor !== null && (string) $survivor->state === 'open' && (string) $survivor->open_fingerprint === $migrationFingerprint, 'The earliest open exception must survive as the open row and hold the open slot');
dzn_fin_runtime_assert((int) $survivor->occurrence_count === 7 && (string) $survivor->last_seen_at === $laterSeen, 'The survivor must absorb the merged occurrences and latest seen instant');
dzn_fin_runtime_assert($mergedRow !== null && (string) $mergedRow->state === 'resolved' && $mergedRow->open_fingerprint === null && (int) $mergedRow->resolved_by === 0 && str_contains((string) $mergedRow->resolution_note, '#' . $earliestOpenId), 'A duplicate must be closed with a note naming the survivor and release its slot, not be deleted');
dzn_fin_runtime_assert($historyRow !== null && (string) $historyRow->state === 'resolved' && (string) $historyRow->resolution_note === 'Historical resolution', 'Resolved history of the same fingerprint must be untouched');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE fingerprint=%s AND state='open'", $migrationFingerprint)) === 1, 'The migration must leave exactly one open row per fingerprint');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE fingerprint=%s", $migrationFingerprint)) === 3, 'The migration must not delete a duplicate row');
$mergeAudit = $wpdb->get_row($wpdb->prepare("SELECT safe_detail FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='exception_duplicate_merged'", $earliestOpenId));
dzn_fin_runtime_assert($mergeAudit !== null && str_contains((string) $mergeAudit->safe_detail, 'merged_exception_id=' . $mergedOpenId), 'Each merged duplicate must be recorded on the survivor');
$restoredIndex = $wpdb->get_row($wpdb->prepare('SHOW INDEX FROM ' . $p . 'finance_exceptions WHERE Key_name=%s', 'open_fingerprint'));
dzn_fin_runtime_assert($restoredIndex !== null && (int) $restoredIndex->Non_unique === 0, 'The migration must restore the unique open fingerprint index');

$wpdb->query($wpdb->prepare("DELETE FROM {$p}finance_exceptions WHERE fingerprint IN (%s,%s,%s)", $exceptionFingerprint, FinanceIdempotency::fingerprint($exceptionReason, array('teacher_id' => $exceptionTeacher, 'lesson_id' => $exceptionLesson + 1, 'statement_id' => null, 'snapshot_id' => null)), $rawFingerprint));
$wpdb->query($wpdb->prepare("DELETE FROM {$p}finance_exceptions WHERE fingerprint=%s", $migrationFingerprint));
$wpdb->query($wpdb->prepare("DELETE FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='exception_duplicate_merged'", $earliestOpenId));

/* ---------------------------------------------------------------- teacher rate inheritance */
$settings = new FinanceSettingsService();
$activationA = gmdate('Y-m-d H:i:s', time() - (2 * 86400));
$globalA = gmdate('Y-m-d H:i:s', time() - (5 * 86400));
$settings->saveGlobalTeacherRate(array('amount' => '450000', 'effective_from' => $globalA, 'apply_to_teachers' => '0'));
$teacherId = (new TeacherService())->create(array('display_name' => 'Finance Teacher ' . $suffix, 'email' => 'finance-teacher-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
dzn_fin_runtime_assert($teacherId > 0, 'Teacher fixture required');
$wpdb->insert($p . 'teacher_onboarding_states', array('teacher_id' => $teacherId, 'state' => 'active', 'readiness_state' => 'ready', 'profile_state' => 'complete', 'availability_state' => 'complete', 'agreement_state' => 'not_required', 'activated_at' => $activationA, 'version' => 1, 'created_at' => $activationA, 'updated_at' => $activationA, 'created_by' => 1, 'updated_by' => 1));
$inherited = (new TeacherRateInheritanceService())->applyForTeacher($teacherId);
dzn_fin_runtime_assert(!empty($inherited['applied']) && ($inherited['effective_from'] ?? '') === $activationA, 'A newly activated Teacher must inherit the rate no earlier than activation');
$rateRow = $wpdb->get_row($wpdb->prepare("SELECT id,amount_minor,currency,scope_kind,status,effective_from,rate_origin,origin_setting_version FROM {$p}finance_teacher_rates WHERE teacher_id=%d ORDER BY id DESC LIMIT 1", $teacherId));
dzn_fin_runtime_assert($rateRow && (int) $rateRow->amount_minor === 450000 && (string) $rateRow->currency === 'TOM' && (string) $rateRow->scope_kind === 'teacher' && (string) $rateRow->rate_origin === 'global_inherited', 'Inherited rate must be a teacher-scope TOM rate with global-inherited provenance');
dzn_fin_runtime_assert((string) $rateRow->effective_from === $activationA, 'Inherited rate must not be backdated before activation');
$firstRateId = (int) $rateRow->id;
$rateCount = dzn_fin_runtime_count('finance_teacher_rates');
$again = (new TeacherRateInheritanceService())->applyForTeacher($teacherId);
dzn_fin_runtime_assert(empty($again['applied']) && dzn_fin_runtime_count('finance_teacher_rates') === $rateCount, 'Repeated activation must not append a duplicate rate version');

/* Activation after the last global save. The operator who approves onboarding may hold only the
   onboarding authority, so inheritance must be a consequence of that activation rather than a new
   finance rate decision, and must never require the operator to re-save the global default. */
$laterTeacher = (new TeacherService())->create(array('display_name' => 'Finance Later ' . $suffix, 'email' => 'finance-later-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_teacher_rates WHERE teacher_id=%d", $laterTeacher)) === 0, 'A Teacher activated after the last global save must start with no rate');
$laterActivation = gmdate('Y-m-d H:i:s', time() - 3600);
$wpdb->insert($p . 'teacher_onboarding_states', array('teacher_id' => $laterTeacher, 'state' => 'active', 'readiness_state' => 'ready', 'profile_state' => 'complete', 'availability_state' => 'complete', 'agreement_state' => 'not_required', 'activated_at' => $laterActivation, 'version' => 1, 'created_at' => $now, 'updated_at' => $laterActivation, 'created_by' => 1, 'updated_by' => 1));
$onboardingOperator = (int) wp_insert_user(array('user_login' => 'finance-onboarding-' . $suffix, 'user_pass' => wp_generate_password(24), 'role' => 'subscriber'));
dzn_fin_runtime_assert($onboardingOperator > 0, 'Onboarding operator fixture required');
get_userdata($onboardingOperator)->add_cap('dzn_manage_onboarding');
wp_set_current_user($onboardingOperator);
do_action('dzn_teacher_activated', $laterTeacher);
wp_set_current_user(1);
$laterRate = $wpdb->get_row($wpdb->prepare("SELECT id,amount_minor,currency,effective_from,effective_until,status,rate_origin FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND scope_kind='teacher' AND status='active'", $laterTeacher));
dzn_fin_runtime_assert($laterRate !== null && (int) $laterRate->amount_minor === 450000 && (string) $laterRate->currency === 'TOM' && (string) $laterRate->rate_origin === 'global_inherited' && (string) $laterRate->effective_from === $laterActivation, 'Activation after the global save must materialise the saved default at the activation instant, without the finance rate capability');
$laterRateId = (int) $laterRate->id;
$resolvedAtActivation = (new TeacherRateService())->resolveFor($laterTeacher, $courseA, $laterActivation);
dzn_fin_runtime_assert($resolvedAtActivation['resolved'] && (int) $resolvedAtActivation['rate']->id === $laterRateId, 'The inherited row must cover the activation instant');
$resolvedBeforeActivation = (new TeacherRateService())->resolveFor($laterTeacher, $courseA, gmdate('Y-m-d H:i:s', strtotime($laterActivation) - 1));
dzn_fin_runtime_assert(!$resolvedBeforeActivation['resolved'] && ($resolvedBeforeActivation['reason'] ?? '') === 'rate_missing_for_lesson' && !empty($resolvedBeforeActivation['gap']), 'The inherited interval must stay half-open: nothing covers the instant before activation');
$laterCount = dzn_fin_runtime_count('finance_teacher_rates');
wp_set_current_user($onboardingOperator);
do_action('dzn_teacher_activated', $laterTeacher);
wp_set_current_user(1);
dzn_fin_runtime_assert(dzn_fin_runtime_count('finance_teacher_rates') === $laterCount && (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND status='active' AND effective_until IS NULL", $laterTeacher)) === $laterRateId, 'Replayed activation must converge on the one live interval instead of appending a duplicate');

$snapshotsBefore = dzn_fin_runtime_count('finance_lesson_snapshots');
$statementsBefore = dzn_fin_runtime_count('finance_statements');
$settings->saveGlobalTeacherRate(array('amount' => '460000', 'effective_from' => gmdate('Y-m-d H:i:s'), 'apply_to_teachers' => '1'));
$newInherited = $wpdb->get_row($wpdb->prepare("SELECT id,amount_minor,effective_from,rate_origin FROM {$p}finance_teacher_rates WHERE teacher_id=%d ORDER BY id DESC LIMIT 1", $teacherId));
dzn_fin_runtime_assert($newInherited && (int) $newInherited->amount_minor === 460000 && (string) $newInherited->rate_origin === 'global_inherited', 'A global default change must update an inherited rate');
$oldRate = $wpdb->get_row($wpdb->prepare("SELECT amount_minor,status,effective_until FROM {$p}finance_teacher_rates WHERE id=%d", $firstRateId));
dzn_fin_runtime_assert($oldRate && (int) $oldRate->amount_minor === 450000 && (string) $oldRate->status === 'superseded' && $oldRate->effective_until !== null, 'A superseded inherited rate must stay as immutable history');
dzn_fin_runtime_assert(dzn_fin_runtime_count('finance_lesson_snapshots') === $snapshotsBefore && dzn_fin_runtime_count('finance_statements') === $statementsBefore, 'Rate changes must not alter historical snapshots or statements');

/* The rate inherited on activation takes part in exactly the same versioning as one created by a
   global save: the later default supersedes it and the old interval is closed, never rewritten. */
$laterUpdated = $wpdb->get_row($wpdb->prepare("SELECT id,amount_minor,effective_from,status,rate_origin FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND scope_kind='teacher' ORDER BY id DESC LIMIT 1", $laterTeacher));
$laterHistory = $wpdb->get_row($wpdb->prepare("SELECT status,effective_until FROM {$p}finance_teacher_rates WHERE id=%d", $laterRateId));
dzn_fin_runtime_assert($laterUpdated && (int) $laterUpdated->amount_minor === 460000 && (string) $laterUpdated->status === 'active' && (string) $laterUpdated->rate_origin === 'global_inherited', 'A later global save must still update the rate inherited on activation');
dzn_fin_runtime_assert($laterHistory && (string) $laterHistory->status === 'superseded' && (string) $laterHistory->effective_until === (string) $laterUpdated->effective_from, 'The activation interval must be closed by the later global save, not rewritten');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND status='active' AND effective_until IS NULL", $laterTeacher)) === 1, 'Inheritance must keep exactly one live teacher-scope interval');
$resolveBeforeBoundary = (new TeacherRateService())->resolveFor($laterTeacher, $courseA, gmdate('Y-m-d H:i:s', strtotime((string) $laterUpdated->effective_from) - 1));
$resolveAtBoundary = (new TeacherRateService())->resolveFor($laterTeacher, $courseA, (string) $laterUpdated->effective_from);
dzn_fin_runtime_assert($resolveBeforeBoundary['resolved'] && (int) $resolveBeforeBoundary['rate']->amount_minor === 450000 && $resolveAtBoundary['resolved'] && (int) $resolveAtBoundary['rate']->amount_minor === 460000, 'The inherited history must preserve the exact half-open interval boundary');

$futureEffective = gmdate('Y-m-d H:i:s', time() + 86400);
$settings->saveGlobalTeacherRate(array('amount' => '470000', 'effective_from' => $futureEffective, 'apply_to_teachers' => '1'));
$futureRate = $wpdb->get_row($wpdb->prepare("SELECT amount_minor,effective_from,rate_origin FROM {$p}finance_teacher_rates WHERE teacher_id=%d ORDER BY id DESC LIMIT 1", $teacherId));
dzn_fin_runtime_assert($futureRate && (int) $futureRate->amount_minor === 470000 && (string) $futureRate->effective_from === $futureEffective, 'A future global effective date must be respected');
try { $settings->saveGlobalTeacherRate(array('amount' => '465000', 'effective_from' => gmdate('Y-m-d H:i:s', time() + 3600), 'apply_to_teachers' => '0')); throw new RuntimeException('A backwards global effective date was accepted'); } catch (InvalidArgumentException $error) { dzn_fin_runtime_assert($error->getMessage() === 'invalid_effective_from', 'A backwards global effective date must fail closed'); }

$overrideTeacher = (new TeacherService())->create(array('display_name' => 'Finance Override ' . $suffix, 'email' => 'finance-override-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
$settings->saveTeacherRate($overrideTeacher, array('amount' => '500000', 'scope_kind' => 'teacher', 'effective_from' => $now));
$courseTeacher = (new TeacherService())->create(array('display_name' => 'Finance Course ' . $suffix, 'email' => 'finance-course-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
$settings->saveTeacherRate($courseTeacher, array('amount' => '600000', 'scope_kind' => 'teacher_course', 'course_scope_id' => $courseA, 'effective_from' => $now));
$settings->saveGlobalTeacherRate(array('amount' => '480000', 'effective_from' => gmdate('Y-m-d H:i:s', time() + 90000), 'apply_to_teachers' => '1'));
$overrideRate = $wpdb->get_row($wpdb->prepare("SELECT amount_minor,rate_origin FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND status='active' AND effective_until IS NULL ORDER BY id DESC LIMIT 1", $overrideTeacher));
dzn_fin_runtime_assert($overrideRate && (int) $overrideRate->amount_minor === 500000 && (string) $overrideRate->rate_origin === 'explicit', 'A global change must not overwrite an explicit teacher override');
$courseRate = $wpdb->get_row($wpdb->prepare("SELECT amount_minor,rate_origin FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND scope_kind='teacher_course' AND course_scope_id=%d AND status='active' ORDER BY id DESC LIMIT 1", $courseTeacher, $courseA));
$teacherDefaultRate = $wpdb->get_row($wpdb->prepare("SELECT amount_minor,rate_origin FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND scope_kind='teacher' AND status='active' ORDER BY id DESC LIMIT 1", $courseTeacher));
dzn_fin_runtime_assert($courseRate && (int) $courseRate->amount_minor === 600000 && (string) $courseRate->rate_origin === 'explicit', 'A course-specific override must be preserved');
dzn_fin_runtime_assert($teacherDefaultRate && (int) $teacherDefaultRate->amount_minor === 480000 && (string) $teacherDefaultRate->rate_origin === 'global_inherited', 'A course-specific override must not block the teacher-scope global default');
$courseInheritedAgain = (new TeacherRateInheritanceService())->applyForTeacher($courseTeacher);
dzn_fin_runtime_assert(empty($courseInheritedAgain['applied']), 'Activation retry after a global save must not duplicate the teacher-scope rate');
$resolvedOverride = (new TeacherRateService())->resolveFor($courseTeacher, $courseA, gmdate('Y-m-d H:i:s', time() + 172800));
dzn_fin_runtime_assert($resolvedOverride['resolved'] && (int) $resolvedOverride['rate']->amount_minor === 600000, 'Course-specific rate must retain precedence for its Course');

$settings->resumeGlobalTeacherRate($overrideTeacher);
$resumed = $wpdb->get_row($wpdb->prepare("SELECT amount_minor,rate_origin FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND scope_kind='teacher' AND status='active' ORDER BY id DESC LIMIT 1", $overrideTeacher));
dzn_fin_runtime_assert($resumed && (int) $resumed->amount_minor === 480000 && (string) $resumed->rate_origin === 'global_inherited', 'Resume global default must record a new inherited version');
dzn_fin_runtime_assert(!in_array($overrideTeacher, $settings->overrides(), true), 'Resume global default must clear the override marker');

$legacyTeacher = (new TeacherService())->create(array('display_name' => 'Finance Legacy ' . $suffix, 'email' => 'finance-legacy-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
(new TeacherRateService())->record($legacyTeacher, array('scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => 100000, 'currency' => 'TOM', 'effective_from' => gmdate('Y-m-d H:i:s', time() - 86400), 'compensation_basis' => 'per_session', 'rate_origin' => 'global_inherited', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-legacy-inherited', 'evidence_at' => $now), 'runtime-legacy-inherited-' . $suffix);
$legacyUpdate = (new TeacherRateInheritanceService())->applyForTeacher($legacyTeacher);
dzn_fin_runtime_assert(!empty($legacyUpdate['applied']), 'A previously inherited rate with a different amount must not be classified as an explicit override');
$legacyNew = $wpdb->get_row($wpdb->prepare("SELECT amount_minor,rate_origin FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND status='active' ORDER BY id DESC LIMIT 1", $legacyTeacher));
dzn_fin_runtime_assert($legacyNew && (int) $legacyNew->amount_minor === 480000 && (string) $legacyNew->rate_origin === 'global_inherited' && !in_array($legacyTeacher, $settings->overrides(), true), 'Inherited-origin legacy rate must update without becoming an override');

$pendingTeacher = (new TeacherService())->create(array('display_name' => 'Finance Pending ' . $suffix, 'email' => 'finance-pending-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
$wpdb->insert($p . 'teacher_onboarding_states', array('teacher_id' => $pendingTeacher, 'state' => 'pending_review', 'readiness_state' => 'ready', 'profile_state' => 'complete', 'availability_state' => 'complete', 'agreement_state' => 'not_required', 'activated_at' => null, 'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1));
$pendingResult = (new TeacherRateInheritanceService())->applyForTeacher($pendingTeacher);
dzn_fin_runtime_assert(empty($pendingResult['applied']) && ($pendingResult['reason'] ?? '') === 'teacher_not_activated' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_teacher_rates WHERE teacher_id=%d", $pendingTeacher)) === 0, 'A Teacher awaiting onboarding activation must not receive a compensation rate');

/* ---------------------------------------------------------------- evidence-proven legacy classification */
$legacyRateId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND status='active' ORDER BY id DESC LIMIT 1", $legacyTeacher));
$wpdb->update($p . 'finance_teacher_rates', array(
    'rate_origin' => null,
    'evidence_reference_digest' => FinanceIdempotency::evidence('finance-settings:inherit-global-rate:' . $legacyTeacher),
), array('id' => $legacyRateId));
$unknownTeacher = (new TeacherService())->create(array('display_name' => 'Finance Unknown ' . $suffix, 'email' => 'finance-unknown-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
(new TeacherRateService())->record($unknownTeacher, array('scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => 91000, 'currency' => 'TOM', 'effective_from' => gmdate('Y-m-d H:i:s', time() - 3600), 'compensation_basis' => 'per_session', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-unknown-explicit', 'evidence_at' => $now), 'runtime-unknown-explicit-' . $suffix);
$unknownRateId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_teacher_rates WHERE teacher_id=%d ORDER BY id DESC LIMIT 1", $unknownTeacher));
$wpdb->update($p . 'finance_teacher_rates', array('rate_origin' => null, 'evidence_reference_digest' => hash('sha256', 'not-an-inherited-reference')), array('id' => $unknownRateId));
$done = (array) get_option('dzn_platform_completed_migrations', array());
update_option('dzn_platform_completed_migrations', array_values(array_filter($done, static fn($migration): bool => $migration !== '051_teacher_rate_origin')), false);
Migrator::maybe_upgrade();
$classifiedLegacy = (string) $wpdb->get_var($wpdb->prepare("SELECT rate_origin FROM {$p}finance_teacher_rates WHERE id=%d", $legacyRateId));
$unknownOrigin = $wpdb->get_var($wpdb->prepare("SELECT rate_origin FROM {$p}finance_teacher_rates WHERE id=%d", $unknownRateId));
dzn_fin_runtime_assert($classifiedLegacy === 'global_inherited', 'Schema 052 must classify only evidence-proven historical inherited rates');
dzn_fin_runtime_assert($unknownOrigin === null, 'Schema 052 must not reinterpret historical explicit/unknown rates');
dzn_fin_runtime_assert((string) get_option('dzn_platform_schema_version') === '67', 'Schema 052 classification must retain the current schema');
$unknownResult = (new TeacherRateInheritanceService())->applyForTeacher($unknownTeacher);
dzn_fin_runtime_assert(empty($unknownResult['applied']) && ($unknownResult['reason'] ?? '') === 'existing_rate_preserved' && in_array($unknownTeacher, $settings->overrides(), true), 'An unknown historical rate must be preserved as an explicit/unknown override');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_teacher_rates WHERE teacher_id=%d", $unknownTeacher)) === 1, 'An unknown historical rate must not be duplicated');

/* ---------------------------------------------------------------- rate interval edges */
/* The interval proof is strict and half-open: a successor may begin exactly at its predecessor's
   recorded end, an explicit closure may be followed by a gap fill without being closed a second time,
   and only an interval that shares an instant with a neighbour is refused. */
$gapTeacher = (new TeacherService())->create(array('display_name' => 'Finance Gap ' . $suffix, 'email' => 'finance-gap-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
$gapBase = time();
$gapAt = static fn(int $offset): string => gmdate('Y-m-d H:i:s', $gapBase + $offset);
$gapRate = static fn(int $amountMinor, string $effectiveFrom, string $label): array => (new TeacherRateService())->record($gapTeacher, array('scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => $amountMinor, 'currency' => 'TOM', 'effective_from' => $effectiveFrom, 'compensation_basis' => 'per_session', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-gap-' . $label, 'evidence_at' => $now), 'runtime-gap-' . $label . '-' . $suffix);
$gapFirst = $gapRate(100000, $gapAt(-259200), 'first');
$gapSecond = $gapRate(110000, $gapAt(-86400), 'second');
$gapClosedAt = $gapAt(86400);
(new TeacherRateService())->close((int) $gapSecond['rate_id'], $gapClosedAt, array('evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-gap-close', 'evidence_at' => $now), 'runtime-gap-close-' . $suffix);
$gapFill = $gapRate(120000, $gapClosedAt, 'fill');
$gapFillRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_teacher_rates WHERE id=%d", (int) $gapFill['rate_id']));
dzn_fin_runtime_assert($gapFillRow !== null && (string) $gapFillRow->effective_from === $gapClosedAt && (int) $gapFillRow->active_slot === 1 && (string) $gapFillRow->status === 'active', 'A successor that begins exactly at its predecessor end must fill the gap and take the live slot');
$gapSecondRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_teacher_rates WHERE id=%d", (int) $gapSecond['rate_id']));
dzn_fin_runtime_assert($gapSecondRow !== null && (string) $gapSecondRow->status === 'superseded' && $gapSecondRow->active_slot === null && (string) $gapSecondRow->effective_until === $gapClosedAt, 'Gap fill must supersede the closed predecessor without rewriting its recorded end');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_teacher_rate_events WHERE rate_id=%d AND event_type='closed'", (int) $gapSecond['rate_id'])) === 1, 'An already-closed predecessor must never be closed a second time');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_teacher_rates WHERE teacher_id=%d AND scope_kind='teacher' AND active_slot=1", $gapTeacher)) === 1, 'Gap fill must leave exactly one live interval in the scope');
$gapResolvedBefore = (new TeacherRateService())->resolveFor($gapTeacher, $courseA, $gapAt(86399));
$gapResolvedAt = (new TeacherRateService())->resolveFor($gapTeacher, $courseA, $gapClosedAt);
dzn_fin_runtime_assert($gapResolvedBefore['resolved'] && (int) $gapResolvedBefore['rate']->id === (int) $gapSecond['rate_id'], 'The instant before the shared boundary must still resolve the closed predecessor');
dzn_fin_runtime_assert($gapResolvedAt['resolved'] && (int) $gapResolvedAt['rate']->id === (int) $gapFill['rate_id'], 'The shared boundary must resolve the gap fill, never its predecessor');
$gapNext = $gapRate(130000, $gapAt(172800), 'next');
$gapRefused = null;
try { $gapRate(140000, $gapClosedAt, 'overlap'); } catch (Throwable $error) { $gapRefused = $error->getMessage(); }
dzn_fin_runtime_assert($gapRefused === 'teacher_rate_timeline_overlap', 'A rate recorded onto an interval that already covers the instant must be refused as a genuine overlap');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_teacher_rates WHERE teacher_id=%d", $gapTeacher)) === 4, 'A refused overlap must write no rate row');
$gapNextRow = $wpdb->get_row($wpdb->prepare("SELECT status,effective_until FROM {$p}finance_teacher_rates WHERE id=%d", (int) $gapFill['rate_id']));
dzn_fin_runtime_assert($gapNextRow !== null && (string) $gapNextRow->status === 'superseded' && (string) $gapNextRow->effective_until === $gapAt(172800), 'A later successor must close the gap fill at exactly its own effective instant');
dzn_fin_runtime_assert((int) $gapFirst['rate_id'] > 0 && (int) $gapNext['rate_id'] > 0, 'The adjacent interval chain must be recorded in order');

/* ---------------------------------------------------------------- statement template versioning */
$templateSave = $settings->saveTemplate(array('header_html' => '<header><h1>{{academy_name}}</h1></header>', 'body_html' => '<p>{{period_label}}</p>', 'footer_html' => '<footer>{{teacher_name}}</footer>', 'css' => 'body{font-family:Tahoma}', 'logo_url' => '', 'locale' => 'fa'));
$templateRead = $settings->template();
dzn_fin_runtime_assert((int) ($templateRead['template_version'] ?? 0) >= 1, 'Saved statement templates must carry a version');
$settings->resetTemplate();
$templateReset = $settings->template();
dzn_fin_runtime_assert((int) ($templateReset['template_version'] ?? 0) > (int) $templateSave['setting_version'], 'Template reset must create a new version without rewriting history');

/* ---------------------------------------------------------------- paid intro obligation + event */
$studentId = (int) $wpdb->insert($p . 'students', array('uid' => Identifier::uid(), 'reference_code' => 'DZN-STU-RT-' . $suffix, 'status' => 'active', 'display_name' => 'Finance Student ' . $suffix, 'email' => 'finance-student-' . $suffix . '@example.com', 'country_code' => 'AU', 'timezone' => 'Australia/Sydney', 'locale' => 'en_AU', 'calendar_preference' => 'auto', 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null));
$studentId = (int) $wpdb->insert_id;
$wpdb->insert($p . 'student_principal_links', array('student_id' => $studentId, 'wordpress_user_id' => 1, 'status' => 'active', 'link_sequence' => 1, 'active_slot' => 1, 'version' => 1, 'verification_basis' => 'runtime_fixture', 'evidence_channel' => 'authenticated_platform', 'evidence_reference' => 'runtime-finance-' . $suffix, 'evidence_at' => $now, 'linked_at' => $now, 'linked_by' => 1, 'updated_at' => $now, 'updated_by' => 1));
$introCourseId = (int) $wpdb->insert($p . 'courses', array('uid' => Identifier::uid(), 'reference_code' => 'DZN-CRS-RT-' . $suffix, 'instrument_id' => $instrumentA, 'name_fa' => 'کلاس معارفه آزمون ' . $suffix, 'name_en' => 'Intro Test ' . $suffix, 'course_type' => 'introductory', 'status' => 'active', 'default_duration_minutes' => 30, 'default_buffer_minutes' => 15, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null));
$introCourseId = (int) $wpdb->insert_id;
$teacherForBooking = $teacherId;
$insertRequestTime = static function (int $bookingRequestId) use ($wpdb, $p, $now): int {
    $start = gmdate('Y-m-d H:i:s', time() + 86400);
    $end = gmdate('Y-m-d H:i:s', time() + 88200);
    $inserted = $wpdb->insert($p . 'booking_request_requested_times', array(
        'booking_request_id' => $bookingRequestId, 'sequence_number' => 1,
        'local_date' => gmdate('Y-m-d', time() + 86400), 'local_start_time' => '10:00:00',
        'timezone' => 'Australia/Sydney', 'starts_at_utc' => $start,
        'instructional_ends_at_utc' => $end, 'occupied_ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 89100),
        'instructional_duration_minutes' => 30, 'buffer_minutes' => 15, 'version' => 1, 'created_at' => $now,
    ));
    dzn_fin_runtime_assert($inserted === 1, 'Finance fixture needs a real unique requested time');
    return (int) $wpdb->insert_id;
};
$requestId = (int) $wpdb->insert($p . 'booking_requests', array('uid' => Identifier::uid(), 'reference_code' => null, 'student_id' => $studentId, 'requested_instrument_id' => $instrumentA, 'selected_intro_course_id' => $introCourseId, 'lifecycle_status' => 'submitted', 'resolution_state' => 'unresolved', 'retention_due_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1));
$requestId = (int) $wpdb->insert_id;
$requestedTimeId = $insertRequestTime($requestId);
$wpdb->insert($p . 'booking_request_contact_snapshots', array('booking_request_id' => $requestId, 'snapshot_sequence' => 1, 'full_name' => 'Finance Student ' . $suffix, 'email' => 'finance-student-' . $suffix . '@example.com', 'mobile' => '+61400000000', 'country' => 'AU', 'city' => 'Sydney', 'timezone' => 'Australia/Sydney', 'communication_language' => 'en', 'whatsapp_same_as_mobile' => 1, 'whatsapp_number' => '+61400000000', 'privacy_notice_version' => '1', 'privacy_notice_accepted' => 1, 'privacy_notice_accepted_at' => $now, 'submission_source' => 'runtime', 'created_at' => $now));
$deliveryId = (int) $wpdb->insert($p . 'booking_request_teacher_deliveries', array('uid' => Identifier::uid(), 'booking_request_id' => $requestId, 'requested_time_id' => $requestedTimeId, 'teacher_id' => $teacherForBooking, 'state' => 'accepting', 'match_strength' => 'strong', 'created_at' => $now, 'updated_at' => $now));
$deliveryId = (int) $wpdb->insert_id;
$confirmationId = (int) $wpdb->insert($p . 'booking_request_confirmations', array('uid' => Identifier::uid(), 'delivery_id' => $deliveryId, 'booking_request_id' => $requestId, 'requested_time_id' => $requestedTimeId, 'teacher_id' => $teacherForBooking, 'connection_id' => 0, 'state' => 'awaiting_payment', 'version' => 1, 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 86400), 'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 88200), 'schedule_timezone' => 'Australia/Sydney', 'local_wall_date' => gmdate('Y-m-d', time() + 86400), 'local_wall_time' => '10:00:00', 'provider_code' => 'google_calendar', 'provider_event_digest' => null, 'failure_reason_code' => null, 'attempt_count' => 0, 'next_attempt_at' => $now, 'confirmed_at' => null, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1));
$confirmationId = (int) $wpdb->insert_id;

$intro = new IntroPaymentService();
$obligation = $intro->ensureObligation(array('booking_request_id' => $requestId, 'confirmation_id' => $confirmationId, 'student_id' => $studentId, 'teacher_id' => $teacherForBooking, 'course_id' => $introCourseId, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 1000), 'runtime-intro-' . $suffix);
dzn_fin_runtime_assert((string) $obligation['state'] === 'pending' && (int) $obligation['amount_minor'] === 1000, 'A paid intro must create one pending obligation');

$fakeCheckout = new class {
    public function key(): string { return 'stripe'; }
    public function create($request): array {
        $ref = 'cs_test_' . $request->attemptUid();
        return array('state' => 'open', 'redirect_url' => 'https://checkout.stripe.com/c/pay/' . $ref, 'provider_reference' => $ref, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 1800));
    }
};
$checkout = new IntroCheckoutInitiationService(null, $fakeCheckout);
$firstCheckout = $checkout->initiate(array('intro_obligation_uid' => $obligation['uid']));
$secondCheckout = $checkout->initiate(array('intro_obligation_uid' => $obligation['uid']));
dzn_fin_runtime_assert(($firstCheckout['checkout_state'] ?? '') === 'open' && ($secondCheckout['redirect_url'] ?? '') === ($firstCheckout['redirect_url'] ?? ''), 'Repeated checkout must reuse the same open attempt');
dzn_fin_runtime_assert(dzn_fin_runtime_count('intro_checkout_sessions') === 1, 'Repeated checkout must not create a second session');
$attemptUid = substr((string) $firstCheckout['redirect_url'], strlen('https://checkout.stripe.com/c/pay/cs_test_'));
$checkoutStatus = (new IntroCheckoutReturnReadService())->read(array('attempt_uid' => $attemptUid));
dzn_fin_runtime_assert(($checkoutStatus['payment_state'] ?? '') === 'processing' && ($checkoutStatus['checkout_state'] ?? '') === 'open', 'Owner-bound intro return status must report an open unpaid attempt');

$event = $intro->recordProviderEvent(array('reference' => $obligation['reference'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRuntime' . $suffix, 'event_kind' => 'payment_succeeded', 'amount_minor' => 1000, 'currency' => 'AUD', 'provider_occurred_at' => $now, 'provider_mode' => 'live'));
dzn_fin_runtime_assert($event['accepted'] === true, 'A verified success event must be accepted');
$paid = $wpdb->get_row($wpdb->prepare("SELECT state,paid_at FROM {$p}intro_payment_obligations WHERE id=%d", (int) $obligation['obligation_id']));
dzn_fin_runtime_assert($paid && (string) $paid->state === 'paid' && $paid->paid_at !== null, 'Successful payment must mark the obligation paid');
$confirmationState = (string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}booking_request_confirmations WHERE id=%d", $confirmationId));
dzn_fin_runtime_assert($confirmationState !== 'awaiting_payment' && $confirmationState !== 'confirmed', 'Payment must release the payment gate without falsely confirming before Calendar/Meet');
dzn_fin_runtime_assert(dzn_fin_runtime_count('lessons') === 0, 'Payment completion must not create a standard lesson or post-intro enrolment');
$duplicateEvent = $intro->recordProviderEvent(array('reference' => $obligation['reference'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRuntime' . $suffix, 'event_kind' => 'payment_succeeded', 'amount_minor' => 1000, 'currency' => 'AUD', 'provider_occurred_at' => $now, 'provider_mode' => 'live'));
dzn_fin_runtime_assert($duplicateEvent['idempotent'] === true && dzn_fin_runtime_count('intro_payment_events') === 1, 'Duplicate webhook must not duplicate payment evidence');

$request2 = (int) $wpdb->insert($p . 'booking_requests', array('uid' => Identifier::uid(), 'reference_code' => null, 'student_id' => $studentId, 'requested_instrument_id' => $instrumentA, 'selected_intro_course_id' => $introCourseId, 'lifecycle_status' => 'submitted', 'resolution_state' => 'unresolved', 'retention_due_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1));
$request2 = (int) $wpdb->insert_id;
$requestedTimeId2 = $insertRequestTime($request2);
$wpdb->insert($p . 'booking_request_contact_snapshots', array('booking_request_id' => $request2, 'snapshot_sequence' => 1, 'full_name' => 'Finance Student ' . $suffix, 'email' => 'finance-student-' . $suffix . '@example.com', 'mobile' => '+61400000000', 'country' => 'AU', 'city' => 'Sydney', 'timezone' => 'Australia/Sydney', 'communication_language' => 'en', 'whatsapp_same_as_mobile' => 1, 'whatsapp_number' => '+61400000000', 'privacy_notice_version' => '1', 'privacy_notice_accepted' => 1, 'privacy_notice_accepted_at' => $now, 'submission_source' => 'runtime', 'created_at' => $now));
$delivery2 = (int) $wpdb->insert($p . 'booking_request_teacher_deliveries', array('uid' => Identifier::uid(), 'booking_request_id' => $request2, 'requested_time_id' => $requestedTimeId2, 'teacher_id' => $teacherForBooking, 'state' => 'accepting', 'match_strength' => 'strong', 'created_at' => $now, 'updated_at' => $now));
$delivery2 = (int) $wpdb->insert_id;
$confirmation2 = (int) $wpdb->insert($p . 'booking_request_confirmations', array('uid' => Identifier::uid(), 'delivery_id' => $delivery2, 'booking_request_id' => $request2, 'requested_time_id' => $requestedTimeId2, 'teacher_id' => $teacherForBooking, 'connection_id' => 0, 'state' => 'awaiting_payment', 'version' => 1, 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 86400), 'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 88200), 'schedule_timezone' => 'Australia/Sydney', 'local_wall_date' => gmdate('Y-m-d', time() + 86400), 'local_wall_time' => '10:00:00', 'provider_code' => 'google_calendar', 'provider_event_digest' => null, 'failure_reason_code' => null, 'attempt_count' => 0, 'next_attempt_at' => $now, 'confirmed_at' => null, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1));
$confirmation2 = (int) $wpdb->insert_id;
$obligation2 = $intro->ensureObligation(array('booking_request_id' => $request2, 'confirmation_id' => $confirmation2, 'student_id' => $studentId, 'teacher_id' => $teacherForBooking, 'course_id' => $introCourseId, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 1000), 'runtime-intro-fail-' . $suffix);
$failed = $intro->recordProviderEvent(array('reference' => $obligation2['reference'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroFail' . $suffix, 'event_kind' => 'payment_failed', 'amount_minor' => 1000, 'currency' => 'AUD', 'provider_occurred_at' => $now, 'provider_mode' => 'live'));
dzn_fin_runtime_assert($failed['accepted'] === true, 'A failed payment event is recorded');
$failedRow = $wpdb->get_row($wpdb->prepare("SELECT state,failure_reason_code FROM {$p}intro_payment_obligations WHERE id=%d", (int) $obligation2['obligation_id']));
dzn_fin_runtime_assert($failedRow && (string) $failedRow->state === 'pending' && (string) $failedRow->failure_reason_code === 'payment_failed', 'Failed payment must remain unpaid and retryable');

/* ---------------------------------------------------------------- instalment schedule visibility */
$wpdb->update($p . 'commercial_offers', array('plan_kind' => 'two_instalments'), array('id' => $offerId));
foreach (array(array(1, 1, 6, 500), array(2, 7, 12, 500)) as $tranche) {
    [$sequence, $from, $to, $amount] = $tranche;
    $inserted = $wpdb->insert($p . 'commercial_offer_obligations', array(
        'uid' => Identifier::uid(), 'offer_id' => $offerId, 'obligation_sequence' => $sequence,
        'sessions_from' => $from, 'sessions_to' => $to, 'sessions_covered' => $to - $from + 1,
        'amount_minor' => $amount, 'currency' => 'AUD', 'due_at' => null,
        'obligation_reference_digest' => hash('sha256', 'runtime-obligation-' . $offerSuffix . '-' . $sequence),
        'created_at' => $now, 'created_by' => 1,
    ));
    dzn_fin_runtime_assert($inserted === 1, 'Instalment schedule fixture required');
}
/* A time-lapsed issued offer is not collectable, while an accepted commitment remains actionable. */
$wpdb->update($p . 'commercial_offers', array('expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)), array('id' => $offerId));
$lapsed = (new FinanceAdminReadService())->instalmentSchedules(array('state' => 'outstanding'))['rows'];
$lapsed = array_values(array_filter($lapsed, static fn(object $row): bool => (string) $row->offer_uid === (string) $offerSuffix));
dzn_fin_runtime_assert($lapsed === array(), 'A time-lapsed issued offer must not inflate actionable receivables');
$lapsedAll = (new FinanceAdminReadService())->instalmentSchedules(array())['rows'];
$lapsedAll = array_values(array_filter($lapsedAll, static fn(object $row): bool => (string) $row->offer_uid === (string) $offerSuffix));
dzn_fin_runtime_assert($lapsedAll === array(), 'A lapsed issued schedule is not an actual arrangement and is excluded');
$wpdb->update($p . 'commercial_offers', array('state' => 'accepted'), array('id' => $offerId));
$acceptedLapsed = (new FinanceAdminReadService())->instalmentSchedules(array('state' => 'outstanding'))['rows'];
$acceptedLapsed = array_values(array_filter($acceptedLapsed, static fn(object $row): bool => (string) $row->offer_uid === (string) $offerSuffix));
dzn_fin_runtime_assert(count($acceptedLapsed) === 2, 'An accepted commitment must remain actionable after its original checkout window');
$wpdb->update($p . 'commercial_offers', array('state' => 'issued', 'expires_at' => null), array('id' => $offerId));

$instalments = (new FinanceAdminReadService())->instalmentSchedules(array('state' => 'outstanding'));
dzn_fin_runtime_assert(count($instalments['rows']) === 2, 'The instalment schedule read must return both ordered obligations');
dzn_fin_runtime_assert((int) $instalments['rows'][0]->sessions_from === 1 && (int) $instalments['rows'][1]->sessions_to === 12, 'The schedule must expose exact Lesson ranges');
dzn_fin_runtime_assert((int) $instalments['rows'][0]->outstanding_minor === 1000, 'The outstanding balance must be the offer total when nothing has settled');
$searchByUid = (new FinanceAdminReadService())->instalmentSchedules(array('q' => (string) $offerSuffix))['rows'];
$searchByUid = array_values(array_filter($searchByUid, static fn(object $row): bool => (string) $row->offer_uid === (string) $offerSuffix));
dzn_fin_runtime_assert(count($searchByUid) === 2, 'The instalment search must find the visible offer identifier');
$scheduleRows = static function (array $filters) use ($offerSuffix): array {
    $rows = (new FinanceAdminReadService())->instalmentSchedules($filters)['rows'];
    return array_values(array_filter($rows, static fn(object $row): bool => (string) $row->offer_uid === (string) $offerSuffix));
};
$offerObligations = static function () use ($wpdb, $p, $offerId): array {
    return $wpdb->get_results($wpdb->prepare("SELECT id,obligation_sequence,sessions_from,sessions_to,amount_minor FROM {$p}commercial_offer_obligations WHERE offer_id=%d ORDER BY obligation_sequence", $offerId)) ?: array();
};
$obligations = $offerObligations();
dzn_fin_runtime_assert(count($obligations) === 2, 'The schedule must contain exactly two obligations');
dzn_fin_runtime_assert(array_sum(array_map(static fn(object $row): int => (int) $row->amount_minor, $obligations)) === (int) $instalments['rows'][0]->amount_due_minor, 'Obligation amounts must reconcile to the offer total');
$settlementsBefore = dzn_fin_runtime_count('commercial_obligation_settlements');
$evidenceBefore = dzn_fin_runtime_count('commercial_payment_evidence');
$settle = static function (int $obligationIndex, int $amountMinor, string $suffixLabel) use ($wpdb, $p, $obligations, $now): void {
    $obligation = $obligations[$obligationIndex];
    $evidence = $wpdb->insert($p . 'commercial_payment_evidence', array(
        'uid' => Identifier::uid(), 'reference_code' => null, 'provider_key' => 'stripe', 'provider_mode' => 'live',
        'provider_account_digest' => hash('sha256', 'runtime-account'), 'evidence_reference_digest' => hash('sha256', 'runtime-evidence-' . $suffixLabel),
        'evidence_fact_digest' => hash('sha256', 'runtime-fact-' . $suffixLabel), 'evidence_kind' => 'payment',
        'amount_minor' => $amountMinor, 'currency' => 'AUD', 'obligation_reference_digest' => null,
        'provider_occurred_at' => $now, 'ingested_at' => $now, 'processing_state' => 'settled', 'reason_code' => null,
        'offer_id' => null, 'purchase_id' => null, 'obligation_id' => (int) $obligation->id,
        'created_at' => $now, 'created_by' => 1,
    ));
    dzn_fin_runtime_assert($evidence === 1, 'Instalment settlement evidence fixture required');
    $settlement = $wpdb->insert($p . 'commercial_obligation_settlements', array(
        'uid' => Identifier::uid(), 'obligation_id' => (int) $obligation->id, 'evidence_id' => (int) $wpdb->insert_id,
        'provider_mode' => 'live', 'amount_minor' => $amountMinor, 'currency' => 'AUD', 'settled_at' => $now, 'created_at' => $now, 'created_by' => 1,
    ));
    dzn_fin_runtime_assert($settlement === 1, 'Instalment settlement fixture required');
};

/* Partially paid: the first tranche is settled, the second is still outstanding. */
$settle(0, 500, $offerSuffix . '-first');
$partial = $scheduleRows(array('state' => 'outstanding'));
dzn_fin_runtime_assert(count($partial) === 2, 'A partially paid offer must remain in the outstanding schedule with both tranches');
dzn_fin_runtime_assert((int) $partial[0]->obligation_sequence === 1 && (int) $partial[0]->settled_amount_minor === 500, 'The first tranche must report its settled amount');
dzn_fin_runtime_assert($partial[1]->settled_at === null, 'The second tranche must remain unsettled');
foreach ($partial as $row) dzn_fin_runtime_assert((int) $row->outstanding_minor === 500, 'A partially paid offer must report the remaining 500 minor units');
dzn_fin_runtime_assert($scheduleRows(array('state' => 'paid')) === array(), 'A partially paid offer must not be reported as fully paid');
dzn_fin_runtime_assert($scheduleRows(array('state' => 'overdue')) === array(), 'A schedule without a due date must never be reported overdue');

/* Overdue only reflects a configured past deadline on an unpaid tranche. */
$wpdb->update($p . 'commercial_offer_obligations', array('due_at' => gmdate('Y-m-d H:i:s', time() - 3600)), array('offer_id' => $offerId, 'obligation_sequence' => 2));
$overdue = $scheduleRows(array('state' => 'overdue'));
dzn_fin_runtime_assert($overdue !== array(), 'An unpaid tranche past its due date must be reported overdue');
$overdueSecond = array_values(array_filter($overdue, static fn(object $row): bool => (int) $row->obligation_sequence === 2));
dzn_fin_runtime_assert(count($overdueSecond) === 1 && strtotime((string) $overdueSecond[0]->due_at) < time(), 'Overdue must be derived from the stored due_at timestamp');
dzn_fin_runtime_assert($scheduleRows(array('state' => 'paid')) === array(), 'An overdue instalment must never be reported as paid');
$wpdb->update($p . 'commercial_offer_obligations', array('due_at' => gmdate('Y-m-d H:i:s', time() + 3600)), array('offer_id' => $offerId, 'obligation_sequence' => 2));
dzn_fin_runtime_assert($scheduleRows(array('state' => 'overdue')) === array(), 'A future due date must not be reported overdue');
$wpdb->update($p . 'commercial_offer_obligations', array('due_at' => gmdate('Y-m-d H:i:s', time() - 3600)), array('offer_id' => $offerId, 'obligation_sequence' => 2));

/* Fully paid: both tranches reconcile to the offer total with nothing outstanding. */
$settle(1, 500, $offerSuffix . '-second');
$paidSchedule = $scheduleRows(array('state' => 'paid'));
dzn_fin_runtime_assert(count($paidSchedule) === 2, 'A fully paid offer must be reported with both settled tranches');
foreach ($paidSchedule as $row) dzn_fin_runtime_assert((int) $row->outstanding_minor === 0 && $row->settled_at !== null, 'A fully paid offer must report zero outstanding');
dzn_fin_runtime_assert((int) $paidSchedule[0]->settled_amount_minor + (int) $paidSchedule[1]->settled_amount_minor === (int) $paidSchedule[0]->amount_due_minor, 'Settled tranches must reconcile to the offer total');
dzn_fin_runtime_assert($scheduleRows(array('state' => 'outstanding')) === array(), 'A fully paid offer must leave the outstanding schedule');
dzn_fin_runtime_assert($scheduleRows(array('state' => 'overdue')) === array(), 'A fully paid offer must never be reported overdue');
dzn_fin_runtime_assert(dzn_fin_runtime_count('commercial_obligation_settlements') === $settlementsBefore + 2, 'Settling two tranches must create exactly two settlements');
dzn_fin_runtime_assert(dzn_fin_runtime_count('commercial_payment_evidence') === $evidenceBefore + 2, 'Settling two tranches must create exactly two evidence rows');
dzn_fin_runtime_assert(count($offerObligations()) === 2, 'Reading and settling a schedule must never duplicate obligations');

/* A withdrawn or expired offer is historical truth, never an actionable receivable. */
$wpdb->update($p . 'commercial_offers', array('state' => 'withdrawn'), array('id' => $offerId));
dzn_fin_runtime_assert($scheduleRows(array('state' => 'outstanding')) === array(), 'A withdrawn offer must not be counted as outstanding receivables');
dzn_fin_runtime_assert($scheduleRows(array('state' => 'overdue')) === array(), 'A withdrawn offer must not be counted as overdue receivables');
$allSchedules = $scheduleRows(array());
dzn_fin_runtime_assert($allSchedules === array(), 'A withdrawn offer is historical and excluded from actual instalment arrangements');
dzn_fin_runtime_assert($scheduleRows(array('state' => 'paid')) === array(), 'A withdrawn offer is excluded from the actual instalment table even when its settlements remain stored');
$wpdb->update($p . 'commercial_offers', array('state' => 'issued'), array('id' => $offerId));
$wpdb->update($p . 'commercial_offer_obligations', array('due_at' => null), array('offer_id' => $offerId));

/* ---------------------------------------------------------------- preview-first CSV import */
$importSuffix = substr(hash('sha256', wp_generate_uuid4()), 0, 10);
$importCsv = "account,type,date,amount,description,counterparty,invoice_reference,due_date\n"
    . "australia,expense,2025-12-30,123.45,CSV runtime expense {$importSuffix},Runtime Vendor,INV-{$importSuffix},2026-01-31\n"
    . "iran,income,2025-12-30,9876543,CSV runtime receipt {$importSuffix},Runtime Payer,,\n";
$importParsed = (new LedgerCsvImportService())->parse($importCsv);
dzn_fin_runtime_assert($importParsed['errors'] === array() && count($importParsed['rows']) === 2, 'A valid two-account CSV must parse without errors');
$importResult = (new LedgerCsvImportService())->commit($importParsed['rows'], hash('sha256', $importCsv), 'runtime.csv');
dzn_fin_runtime_assert((int) $importResult['recorded'] === 2 && (int) $importResult['failed'] === 0, 'Committing a valid CSV must record both rows');
$importedIds = $wpdb->get_col($wpdb->prepare(
    "SELECT id FROM {$p}finance_cash_transactions WHERE description IN (%s,%s) ORDER BY id",
    'CSV runtime expense ' . $importSuffix,
    'CSV runtime receipt ' . $importSuffix
));
dzn_fin_runtime_assert(count($importedIds) === 2, 'An imported CSV must create exactly one transaction per row');
foreach ($importedIds as $importedId) {
    $importedLink = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$p}finance_cash_source_links WHERE transaction_id=%d AND source_domain='manual'",
        (int) $importedId
    ));
    dzn_fin_runtime_assert($importedLink !== null, 'Every imported row must carry a manual source link');
}
$importedExpense = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_cash_transactions WHERE id=%d", (int) $importedIds[0]));
dzn_fin_runtime_assert($importedExpense !== null && (string) $importedExpense->description === 'CSV runtime expense ' . $importSuffix, 'The expense row must be stored verbatim');
$importedExpenseLink = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_cash_source_links WHERE transaction_id=%d", (int) $importedIds[0]));
dzn_fin_runtime_assert($importedExpenseLink !== null && (string) $importedExpenseLink->invoice_reference === 'INV-' . $importSuffix && (string) $importedExpenseLink->counterparty === 'Runtime Vendor' && (string) $importedExpenseLink->due_date === '2026-01-31', 'Imported invoice/vendor/due metadata must persist on the source link');
$importAgain = (new LedgerCsvImportService())->commit($importParsed['rows'], hash('sha256', $importCsv), 'runtime.csv');
dzn_fin_runtime_assert((int) $importAgain['recorded'] === 0 && (int) $importAgain['skipped'] === 2, 'Re-importing the same rows must skip both as duplicates');

/* ---------------------------------------------------------------- actual five-tab screen render */
$_GET = array('page' => 'dzn-finance', 'tab' => 'payments');
ob_start();
FinanceAdminController::screen();
$paymentsHtml = (string) ob_get_clean();
dzn_fin_runtime_assert(str_contains($paymentsHtml, 'Instalment schedules') && str_contains($paymentsHtml, 'Instalment</th>') && str_contains($paymentsHtml, 'Status</th>') && str_contains($paymentsHtml, 'dzn-finance-pill">Paid') && !str_contains($paymentsHtml, 'dzn-finance-pill">Settled') && !str_contains($paymentsHtml, 'Offer outstanding') && !str_contains($paymentsHtml, 'Open Stripe integration') && !str_contains($paymentsHtml, 'payments-needing-attention'), 'Payments must render the actual grouped instalment schedule with Paid status and no removed surfaces');
dzn_fin_runtime_assert(str_contains($paymentsHtml, 'Manual refunds') && str_contains($paymentsHtml, 'Refund review cases'), 'Payments must render the administrator-only refund workspace');
$_GET = array('page' => 'dzn-finance', 'tab' => 'settings');
ob_start();
FinanceAdminController::screen();
$screenHtml = (string) ob_get_clean();
dzn_fin_runtime_assert(substr_count($screenHtml, 'class="nav-tab') >= 5, 'The actual Finance screen must render five tabs');
foreach (array('Student payments', 'Teacher payments', 'Academy ledger', 'Financial management', 'Settings') as $tabLabel) dzn_fin_runtime_assert(str_contains($screenHtml, '>' . $tabLabel . '<'), 'Rendered Finance tab missing: ' . $tabLabel);
dzn_fin_runtime_assert(str_contains($screenHtml, 'Regional student prices') && str_contains($screenHtml, 'save_regional_pricing_bundle') && str_contains($screenHtml, 'Teacher compensation') && str_contains($screenHtml, 'Finance policies') && !str_contains($screenHtml, 'Stripe integration and safeguards'), 'Settings tab must render pricing and compensation without duplicating Stripe integration');

/* The read-only Financial management tab must render every section, its basis copy and read-only month selector. */
$_GET = array('page' => 'dzn-finance', 'tab' => 'management');
ob_start();
FinanceAdminController::screen();
$managementHtml = (string) ob_get_clean();
dzn_fin_runtime_assert(str_contains($managementHtml, 'Financial management') && str_contains($managementHtml, 'Read health and completeness'), 'Financial management must render its heading and read-health summary');
foreach (array('Tuition collected by currency', 'Outstanding receivables by currency', 'Teacher remuneration', 'Fees and recorded operating expenses', 'Monthly performance', 'Unavailable accounting distinctions', 'Reconciliation status', 'Prepaid tuition for undelivered classes', 'Profitability is not calculated') as $sectionLabel) {
    dzn_fin_runtime_assert(str_contains($managementHtml, $sectionLabel), 'Financial management section missing: ' . $sectionLabel);
}
dzn_fin_runtime_assert(str_contains($managementHtml, 'method="get"') && str_contains($managementHtml, 'Read-only month selection.') && !str_contains($managementHtml, 'admin-post.php'), 'Financial management must be read-only with GET-only month selection and no write form');
dzn_fin_runtime_assert(str_contains($managementHtml, 'Amounts are grouped by their recorded currency and are never summed across currencies.'), 'Financial management must state its currency-separation rule');
dzn_fin_runtime_assert(str_contains($managementHtml, 'Recorded payment source links awaiting fee evidence (pending fee state; all-time, not limited to the selected month)'), 'Financial management must label all-time pending fee evidence accurately');
dzn_fin_runtime_assert(str_contains($managementHtml, 'Student receipts in this monthly activity are online Stripe evidence only; recorded offline/manual student receipts are included in Tuition collected above.'), 'Financial management monthly activity must disclose its online Stripe population');
dzn_fin_runtime_assert(str_contains($managementHtml, 'Recorded cashbook expense transactions dated by recorded transaction date') && str_contains($managementHtml, 'recorded transaction date'), 'Financial management expenses must disclose their recorded-cashbook basis');
dzn_fin_runtime_assert(str_contains($managementHtml, 'Students with online Stripe receipts') && str_contains($managementHtml, 'Online Stripe student receipts and refunds by currency'), 'Financial management monthly activity headings must name online Stripe evidence');
$_GET = array();

/* The Teacher payments tab must expose the reviewed draft/issue/send workflow and the unset-timezone warning. */
$_GET = array('page' => 'dzn-finance', 'tab' => 'statements', 'teacher_id' => $teacherId);
ob_start();
FinanceAdminController::screen();
$statementsHtml = (string) ob_get_clean();
dzn_fin_runtime_assert(str_contains($statementsHtml, 'Statement timezone policy is unset'), 'Teacher payments must warn when the timezone policy is unset');
dzn_fin_runtime_assert(str_contains($statementsHtml, 'Teacher payments'), 'Teacher payments must render its own tab content');
dzn_fin_runtime_assert(str_contains($statementsHtml, 'Generate teacher statements') && str_contains($statementsHtml, 'Preview eligible teachers') && str_contains($statementsHtml, 'Generate drafts'), 'Teacher payments must expose preview and draft generation');
dzn_fin_runtime_assert(str_contains($statementsHtml, 'Statement batch history') && str_contains($statementsHtml, 'Individual statement review'), 'Teacher payments must expose batch history and individual review');
$previousMonth = gmdate('Y-m', strtotime('first day of last month UTC'));
$batchPreview = (new TeacherStatementBatchService())->preview($previousMonth);
dzn_fin_runtime_assert(isset($batchPreview['month'], $batchPreview['period_start'], $batchPreview['period_end'], $batchPreview['teachers']), 'The monthly batch preview must return its period and candidate list');
$batchResult = (new TeacherStatementBatchService())->run($previousMonth, array('issue' => '1', 'email' => ''), 'finance-runtime-batch-' . wp_generate_uuid4());
dzn_fin_runtime_assert(isset($batchResult['summary']['teachers']) && is_array($batchResult['teachers']), 'The monthly batch must return an isolated per-Teacher result set');
$_GET = array();

/* ORP-FIN-008: a missing-snapshot row with a Lesson exposes Retry and context; a lesson-less row explains why Retry is unavailable. */
$makeOrpFinLesson = static function (int $teacherId, string $tag) use ($wpdb, $p, $studentId, $courseA, $now, $suffix): int {
    $referenceCode = 'DZN-L8-' . $tag . '-' . $suffix;
    dzn_fin_runtime_assert(strlen($referenceCode) <= 32, 'ORP-FIN-008 lesson fixture reference_code must fit varchar(32)');
    $inserted = $wpdb->insert($p . 'lessons', array(
        'uid' => Identifier::uid(), 'reference_code' => $referenceCode,
        'student_id' => $studentId, 'teacher_id' => $teacherId, 'course_id' => $courseA,
        'enrolment_id' => null, 'term_id' => null, 'lesson_type' => 'standard', 'status' => 'authorised',
        'sequence_number' => null, 'current_schedule_version_id' => null, 'replacement_for_lesson_id' => null,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
        'archived_at' => null, 'archived_by' => null,
    ));
    dzn_fin_runtime_assert($inserted === 1, 'ORP-FIN-008 lesson fixture insert required');
    $lessonId = (int) $wpdb->insert_id;
    dzn_fin_runtime_assert($lessonId > 0, 'ORP-FIN-008 lesson fixture must bind the inserted Lesson ID');
    return $lessonId;
};
$orpFinTeacher = (new TeacherService())->create(array('display_name' => 'Finance ORP FIN008 Teacher ' . $suffix, 'email' => 'finance-orp-fin008-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
$orpFinLesson = $makeOrpFinLesson($orpFinTeacher, 'base');
$orpFinScoped = FinanceSupport::exception('snapshot_missing_for_lesson', 'Synthetic ORP-FIN-008 pending snapshot', array('teacher_id' => $orpFinTeacher, 'lesson_id' => $orpFinLesson), 1, $now, 'ORP-FIN-008 synthetic retryable context');
$orpFinMissing = FinanceSupport::exception('snapshot_missing_for_lesson', 'Synthetic ORP-FIN-008 teacher context', array('teacher_id' => $orpFinTeacher), 1, $now, 'ORP-FIN-008 synthetic missing lesson context');
$evidenceRunResult = array(
    'period_label' => 'Persian month 1405-09 (synthetic)',
    'period_start' => '2026-11-21 20:30:00',
    'period_end' => '2026-12-21 20:30:00',
    'teachers' => array(array('teacher_id' => $orpFinTeacher, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)),
);
$evidenceRunInserted = $wpdb->insert($p . 'finance_statement_batch_runs', array(
    'uid' => Identifier::uid(), 'run_key' => 'runtime-orp-fin-015-' . $suffix, 'period_month' => '1405-09',
    'mode' => 'draft_only', 'state' => 'completed', 'attempt_count' => 1, 'last_error_code' => null,
    'result_json' => wp_json_encode($evidenceRunResult), 'started_at' => $now, 'completed_at' => $now,
    'lease_expires_at' => null, 'run_version' => 1, 'created_at' => $now, 'updated_at' => $now,
    'created_by' => 1, 'updated_by' => 1,
));
dzn_fin_runtime_assert($evidenceRunInserted === 1, 'The synthetic completed batch-run evidence fixture must insert');
$evidenceRunId = (int) $wpdb->insert_id;
dzn_fin_runtime_assert($evidenceRunId > 0, 'The synthetic batch-run evidence fixture must bind its ID');
$orpFinScopedRow = $wpdb->get_row($wpdb->prepare("SELECT reference_code,lesson_id FROM {$p}finance_exceptions WHERE id=%d", $orpFinScoped));
$orpFinMissingRow = $wpdb->get_row($wpdb->prepare("SELECT reference_code,lesson_id FROM {$p}finance_exceptions WHERE id=%d", $orpFinMissing));
dzn_fin_runtime_assert($orpFinScopedRow !== null && (int) $orpFinScopedRow->lesson_id === $orpFinLesson && (string) $orpFinScopedRow->reference_code !== '', 'A lesson-scoped snapshot exception must retain its Lesson and public reference');
dzn_fin_runtime_assert($orpFinMissingRow !== null && $orpFinMissingRow->lesson_id === null && (string) $orpFinMissingRow->reference_code !== '', 'A lesson-less snapshot exception must remain distinguishable');
$_GET = array('page' => 'dzn-finance-reconciliation');
ob_start();
FinanceReconciliationController::render();
$orpFinHtml = (string) ob_get_clean();
dzn_fin_runtime_assert(str_contains($orpFinHtml, (string) $orpFinScopedRow->reference_code) && str_contains($orpFinHtml, 'ORP-FIN-008 synthetic retryable context'), 'The reconciliation screen must show the exception reference and safe detail');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Retry snapshot capture') && str_contains($orpFinHtml, 'Creates the missing snapshot.'), 'A lesson-scoped pending-snapshot exception must expose Retry snapshot capture');
dzn_fin_runtime_assert(str_contains($orpFinHtml, (string) $orpFinMissingRow->reference_code) && str_contains($orpFinHtml, 'ORP-FIN-008 synthetic missing lesson context'), 'The reconciliation screen must show context for a lesson-less exception');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Retry is unavailable for') && str_contains($orpFinHtml, 'no Lesson ID is recorded') && str_contains($orpFinHtml, 'Retry needs a Lesson ID'), 'A lesson-less pending-snapshot exception must explain why Retry cannot target a Lesson');
dzn_fin_runtime_assert(substr_count($orpFinHtml, '>Retry snapshot capture</button>') === 1, 'Only the lesson-scoped draft exception may offer a Retry action on this page');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Finance ORP FIN008 Teacher ' . $suffix) && str_contains($orpFinHtml, 'Finance Student ' . $suffix), 'The reconciliation screen must show teacher and student names where known');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Open exceptions are grouped by Teacher and affected financial period') && str_contains($orpFinHtml, 'class="dzn-finance-reconciliation-group"'), 'The reconciliation screen must group exceptions by teacher and financial period while preserving rows');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Missing finance snapshot') && str_contains($orpFinHtml, 'Recommended action') && str_contains($orpFinHtml, 'Safe automatic repair') && str_contains($orpFinHtml, 'Resolution result') && str_contains($orpFinHtml, 'Technical details'), 'The reconciliation screen must explain the business problem, consequences, repair availability, resolution result and expandable technical details');
dzn_fin_runtime_assert(!str_contains($orpFinHtml, 'wp dzn-finance lessonless-evidence'), 'Routine reconciliation must not require WP-CLI evidence inspection');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Teacher statement generation and issuance are blocked for this teacher/period'), 'The impact wording must distinguish the statement issuance gate from unsupported payment claims');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Completed batch run that recorded this gap') && str_contains($orpFinHtml, 'list="dzn-finance-batch-evidence-'), 'Lesson-less resolution must label the suggested run accurately and allow an authoritative ID entry');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Run #' . $evidenceRunId . ' · Persian month 1405-09 (synthetic)'), 'The completed batch-run option must identify the recorded period');
$recoveryKey = FinanceSupport::key('orp-fin-008-recovery-' . $suffix);
$recoveredId = (new LessonFinanceCaptureRecoveryService())->recover($orpFinLesson, $orpFinTeacher, 'runtime_test', $recoveryKey, 1);
dzn_fin_runtime_assert($recoveredId === $orpFinScoped, 'Canonical capture recovery must resolve the exact lesson-scoped statement-draft exception');
$orpFinResolved = $wpdb->get_row($wpdb->prepare("SELECT state,resolution_note FROM {$p}finance_exceptions WHERE id=%d", $orpFinScoped));
dzn_fin_runtime_assert($orpFinResolved !== null && (string) $orpFinResolved->state === 'resolved' && str_contains((string) $orpFinResolved->resolution_note, 'Snapshot captured'), 'The lesson-scoped exception must record its recovery resolution evidence');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='capture_recovered'", $orpFinScoped)) === 1, 'Canonical capture recovery must audit the resolved exception once');
$remainingMissing = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d", $orpFinMissing));
dzn_fin_runtime_assert($remainingMissing !== null && (string) $remainingMissing->state === 'open', 'Capture recovery must not clear a lesson-less row that cannot match the exact Lesson fingerprint');

/* Replaying a refused same-key draft/issue command must preserve Lesson scope and never create a teacher-only duplicate. */
$replayTeacher = (new TeacherService())->create(array('display_name' => 'Finance Replay Teacher ' . $suffix, 'email' => 'finance-replay-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
$replayLesson = $makeOrpFinLesson($replayTeacher, 'draft-replay');
$replayDraftException = FinanceSupport::exception('snapshot_missing_for_lesson', 'Synthetic refused draft replay', array('teacher_id' => $replayTeacher, 'lesson_id' => $replayLesson), 1, $now, 'draft replay target');
$replayKey = 'orp-fin-008-draft-replay-' . $suffix;
$replayDigest = FinanceSupport::key($replayKey);
$replayPayload = FinanceSupport::payload(array('teacher_id' => $replayTeacher, 'start' => '2026-01-01 00:00:00', 'end' => '2026-02-01 00:00:00', 'operation' => 'draft'));
$refusedDraftCommand = $wpdb->insert($p . 'finance_statement_commands', array(
    'command_domain' => FinanceRule::DOMAIN, 'operation' => 'draft', 'command_key_digest' => $replayDigest,
    'command_payload_digest' => $replayPayload, 'teacher_id' => $replayTeacher, 'statement_id' => null,
    'result_state' => FinanceRule::COMMAND_REFUSAL_STATE, 'result_statement_id' => null,
    'reason_code' => 'snapshot_missing_for_lesson', 'created_at' => $now, 'created_by' => 1,
));
dzn_fin_runtime_assert($refusedDraftCommand === 1, 'Refused draft replay command fixture required');
$statements = new TeacherStatementService();
$replayCaught = null;
try {
    $statements->draft($replayTeacher, '2026-01-01 00:00:00', '2026-02-01 00:00:00', $replayKey);
} catch (FinanceRefusalException $error) {
    $replayCaught = $error;
}
dzn_fin_runtime_assert($replayCaught !== null && $replayCaught->reasonCode() === 'snapshot_missing_for_lesson' && ($replayCaught->scope()['lesson_id'] ?? 0) === $replayLesson, 'A refused snapshot-missing draft replay must preserve the exact Lesson scope');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code='snapshot_missing_for_lesson' AND teacher_id=%d AND lesson_id IS NULL", $replayTeacher)) === 0, 'A refused draft replay must never create a teacher-only lesson-less snapshot exception');
$replayRow = $wpdb->get_row($wpdb->prepare("SELECT state,occurrence_count FROM {$p}finance_exceptions WHERE id=%d", $replayDraftException));
dzn_fin_runtime_assert($replayRow !== null && (string) $replayRow->state === 'open' && (int) $replayRow->occurrence_count === 2, 'The refused draft replay must converge on the existing lesson-scoped exception row');
$issueTeacher = (new TeacherService())->create(array('display_name' => 'Finance Issue Replay Teacher ' . $suffix, 'email' => 'finance-issue-replay-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
$issueLesson = $makeOrpFinLesson($issueTeacher, 'issue-replay');
$issueStatementInserted = $wpdb->insert($p . 'finance_statements', array(
    'uid' => Identifier::uid(), 'reference_code' => 'DZN-STM-RT-FIN008-' . $suffix, 'teacher_id' => $issueTeacher,
    'period_start_utc' => '2026-01-01 00:00:00', 'period_end_utc' => '2026-02-01 00:00:00',
    'period_timezone' => 'UTC', 'period_label' => 'January 2026', 'currency' => 'AUD', 'state' => 'draft', 'statement_version' => 1,
    'rule_version' => FinanceRule::STATEMENT_RULE_VERSION, 'derivation_digest' => str_repeat('a', 64),
    'total_line_count' => 0, 'payable_line_count' => 0, 'payable_amount_minor' => 0, 'non_payable_line_count' => 0,
    'pending_line_count' => 0, 'excluded_archived_count' => 0, 'created_at' => $now, 'created_by' => 1,
    'updated_at' => $now, 'updated_by' => 1,
));
dzn_fin_runtime_assert($issueStatementInserted === 1, 'Refused issue replay statement fixture insert required');
$issueStatementId = (int) $wpdb->insert_id;
dzn_fin_runtime_assert($issueStatementId > 0, 'Refused issue replay statement fixture must bind the inserted statement ID');
$issueStatementBound = $wpdb->get_row($wpdb->prepare("SELECT id,teacher_id,period_start_utc FROM {$p}finance_statements WHERE id=%d", $issueStatementId));
dzn_fin_runtime_assert($issueStatementBound !== null && (int) $issueStatementBound->teacher_id === $issueTeacher && (string) $issueStatementBound->period_start_utc === '2026-01-01 00:00:00', 'Refused issue replay statement fixture must match the bound inserted ID');
$replayIssueException = FinanceSupport::exception('snapshot_missing_for_lesson', 'Synthetic refused issue replay', array('teacher_id' => $issueTeacher, 'lesson_id' => $issueLesson, 'statement_id' => $issueStatementId), 1, $now, 'issue replay target');
$issueReplayKey = 'orp-fin-008-issue-replay-' . $suffix;
$issueReplayDigest = FinanceSupport::key($issueReplayKey);
$issueReplayPayload = FinanceSupport::payload(array('statement_id' => $issueStatementId, 'operation' => 'issue'));
$refusedIssueCommand = $wpdb->insert($p . 'finance_statement_commands', array(
    'command_domain' => FinanceRule::DOMAIN, 'operation' => 'issue', 'command_key_digest' => $issueReplayDigest,
    'command_payload_digest' => $issueReplayPayload, 'teacher_id' => $issueTeacher, 'statement_id' => $issueStatementId,
    'result_state' => FinanceRule::COMMAND_REFUSAL_STATE, 'result_statement_id' => null,
    'reason_code' => 'snapshot_missing_for_lesson', 'created_at' => $now, 'created_by' => 1,
));
dzn_fin_runtime_assert($refusedIssueCommand === 1, 'Refused issue replay command fixture required');
$issueReplayCaught = null;
try {
    $statements->issue($issueStatementId, $issueReplayKey);
} catch (FinanceRefusalException $error) {
    $issueReplayCaught = $error;
}
dzn_fin_runtime_assert($issueReplayCaught !== null && $issueReplayCaught->reasonCode() === 'snapshot_missing_for_lesson' && ($issueReplayCaught->scope()['lesson_id'] ?? 0) === $issueLesson && ($issueReplayCaught->scope()['statement_id'] ?? 0) === $issueStatementId, 'A refused statement-issue replay must preserve Teacher, Lesson and Statement scope');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code='snapshot_missing_for_lesson' AND teacher_id=%d AND lesson_id IS NULL", $issueTeacher)) === 0, 'A refused issue replay must never create a teacher-only lesson-less snapshot exception');
$issueReplayRow = $wpdb->get_row($wpdb->prepare("SELECT state,occurrence_count,statement_id FROM {$p}finance_exceptions WHERE id=%d", $replayIssueException));
dzn_fin_runtime_assert($issueReplayRow !== null && (string) $issueReplayRow->state === 'open' && (int) $issueReplayRow->occurrence_count === 2 && (int) $issueReplayRow->statement_id === $issueStatementId, 'The refused issue replay must converge on the existing statement-scoped exception row');
/* A stale replay after the only lesson-scoped debt was resolved must fail closed, not reopen a resolved debt or create a teacher-only row. */
$staleTeacher = (new TeacherService())->create(array('display_name' => 'Finance Stale Replay Teacher ' . $suffix, 'email' => 'finance-stale-replay-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
$staleLesson = $makeOrpFinLesson($staleTeacher, 'stale-replay');
$staleException = FinanceSupport::exception('snapshot_missing_for_lesson', 'Synthetic stale resolved replay', array('teacher_id' => $staleTeacher, 'lesson_id' => $staleLesson), 1, $now, 'stale replay target');
$staleRecoveredId = (new LessonFinanceCaptureRecoveryService())->recover($staleLesson, $staleTeacher, 'runtime_test', FinanceSupport::key('orp-fin-008-stale-recovery-' . $suffix), 1);
dzn_fin_runtime_assert($staleRecoveredId === $staleException, 'Stale replay setup must resolve its lesson-scoped exception through canonical recovery');
$staleReplayKey = 'orp-fin-008-stale-replay-' . $suffix;
$staleReplayDigest = FinanceSupport::key($staleReplayKey);
$staleReplayPayload = FinanceSupport::payload(array('teacher_id' => $staleTeacher, 'start' => '2026-03-01 00:00:00', 'end' => '2026-04-01 00:00:00', 'operation' => 'draft'));
$refusedStaleCommand = $wpdb->insert($p . 'finance_statement_commands', array(
    'command_domain' => FinanceRule::DOMAIN, 'operation' => 'draft', 'command_key_digest' => $staleReplayDigest,
    'command_payload_digest' => $staleReplayPayload, 'teacher_id' => $staleTeacher, 'statement_id' => null,
    'result_state' => FinanceRule::COMMAND_REFUSAL_STATE, 'result_statement_id' => null,
    'reason_code' => 'snapshot_missing_for_lesson', 'created_at' => $now, 'created_by' => 1,
));
dzn_fin_runtime_assert($refusedStaleCommand === 1, 'Refused stale replay command fixture required');
$staleReplayCaught = null;
try {
    $statements->draft($staleTeacher, '2026-03-01 00:00:00', '2026-04-01 00:00:00', $staleReplayKey);
} catch (RuntimeException $error) {
    $staleReplayCaught = $error;
}
dzn_fin_runtime_assert($staleReplayCaught !== null && $staleReplayCaught->getMessage() === 'finance refusal replay scope unavailable', 'A stale refused replay with no open lesson-scoped debt or canonical missing Lesson must fail closed without recording new exception evidence');
dzn_fin_runtime_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code='snapshot_missing_for_lesson' AND teacher_id=%d AND state='open'", $staleTeacher)) === 0, 'A stale refused replay must not reopen a resolved debt or create a teacher-only row');
$blankNoteCleared = $wpdb->query($wpdb->prepare("UPDATE {$p}finance_exceptions SET resolution_note=NULL WHERE id=%d", $staleException));
dzn_fin_runtime_assert($blankNoteCleared === 1, 'The blank-note resolved fixture must clear its note');
$hostileTeacherName = 'Finance <script>alert(1)</script> ' . $suffix;
$hostileTeacher = (new TeacherService())->create(array('display_name' => 'Finance Hostile Name ' . $suffix, 'email' => 'finance-hostile-' . $suffix . '@example.com', 'country_code' => 'IR', 'timezone' => 'Asia/Tehran'));
$hostileUpdated = $wpdb->update($p . 'teachers', array('display_name' => $hostileTeacherName), array('id' => $hostileTeacher));
dzn_fin_runtime_assert($hostileUpdated === 1, 'The hostile display-name fixture must update');
$hostileException = FinanceSupport::exception('snapshot_missing_for_lesson', 'Synthetic hostile display name', array('teacher_id' => $hostileTeacher), 1, $now, 'hostile display name fixture');
dzn_fin_runtime_assert($hostileException > 0, 'The hostile display-name exception fixture must insert');
$_GET = array('page' => 'dzn-finance-reconciliation');
ob_start();
FinanceReconciliationController::render();
$orpFinHtml = (string) ob_get_clean();
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Statement-scoped exception; Retry cannot clear it'), 'A statement-scoped snapshot exception must not promise that Retry clears it');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Statement issuance is blocked until this exception is resolved; the draft may still be withdrawn'), 'The statement-scoped impact wording must state the actual issuance gate and draft withdrawal option');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'No qualifying completed batch run was found; complete a batch for the affected period that records this gap, or leave open and escalate'), 'The no-options path must explain the authoritative evidence rule without suggesting a clean batch');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'id="resolved-finance-exceptions"') && str_contains($orpFinHtml, 'Resolved — closed with recorded note evidence'), 'The reconciliation screen must show recently resolved exceptions with recorded note evidence');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Resolved — closed without a recorded note'), 'A resolved exception with no recorded note must not claim note evidence');
dzn_fin_runtime_assert(str_contains($orpFinHtml, 'Finance &lt;script&gt;alert(1)&lt;/script&gt; ' . $suffix) && !str_contains($orpFinHtml, $hostileTeacherName), 'Teacher display names must be HTML-escaped in the reconciliation screen');
$batchTable = $p . 'finance_statement_batch_runs';
$offlineBatchTable = $batchTable . '_offline_test';
$renamed = $wpdb->query("RENAME TABLE {$batchTable} TO {$offlineBatchTable}");
dzn_fin_runtime_assert($renamed !== false, 'The runtime fixture must be able to simulate an unreadable batch-evidence table');
$unavailableHtml = '';
try {
    ob_start();
    FinanceReconciliationController::render();
    $unavailableHtml = (string) ob_get_clean();
} finally {
    $restored = $wpdb->query("RENAME TABLE {$offlineBatchTable} TO {$batchTable}");
}
dzn_fin_runtime_assert($restored !== false, 'The runtime fixture must restore the batch-evidence table');
dzn_fin_runtime_assert(str_contains($unavailableHtml, 'The completed batch-run evidence list could not be read; lesson-less resolution still requires the correct batch run ID and live revalidation.'), 'A batch-evidence read failure must show an unavailable warning rather than an empty list');
dzn_fin_runtime_assert(str_contains($unavailableHtml, 'The batch-run evidence list could not be read; enter the authoritative completed batch-run ID or retry after the repair.'), 'A row must not claim no qualifying run was found when the evidence list could not be read');
$_GET = array();

echo 'Finance administration runtime: PASS' . PHP_EOL;
