<?php
/** Synthetic fixture for concurrent settlement/refund and refund/chargeback reconciliation races. */
if (getenv('DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST') !== 'setup' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Financial reconciliation concurrency setup refused.\n"); exit(1);
}
require __DIR__ . '/phase-2a2r1-fixture.php';
global $wpdb; $p = $wpdb->prefix . 'dzn_';
$fixture = get_option('dzn_phase_2a2j_fixture');
if (!is_array($fixture) || count($fixture['sources'] ?? array()) < 1) throw new RuntimeException('Phase-J fixture required');
wp_set_current_user(1);
dzn_r1_fix_reset(array(
    'finance_manual_refund_events', 'finance_manual_refund_reservations',
    'refund_review_events', 'refund_review_commands', 'refund_review_cases',
    'payment_provider_event_decisions', 'payment_provider_event_decision_claims', 'payment_provider_events', 'payment_provider_event_receipts',
    'commercial_commands', 'commercial_capacity_claim_intervals', 'commercial_capacity_claims', 'commercial_recurring_patterns',
    'commercial_obligation_settlements', 'commercial_payment_facts', 'commercial_payment_evidence', 'commercial_term_funding_plans',
    'commercial_entitlements', 'commercial_purchases', 'commercial_offer_obligations', 'commercial_offer_policies',
    'commercial_offer_adjustments', 'commercial_offers', 'commercial_promotion_redemptions', 'commercial_account_adjustment_events',
    'commercial_account_adjustments', 'commercial_promotions', 'commercial_prices', 'commercial_products', 'commercial_policies',
    'commercial_account_roots', 'commercial_exceptions', 'canonical_continuation_commands', 'canonical_continuation_interventions',
    'canonical_continuation_reservations', 'canonical_continuation_decisions', 'canonical_continuation_cases',
    'canonical_continuation_slot_authorities',
));
dzn_r1_fix_availability($fixture['teachers'] ?? array());
// The manual-refund concurrency suite reuses source[0] in the same database; take fresh distinct
// sources so the order-independent fixture never collides with its earlier Student schedule.
$sourceA = $fixture['sources'][1] ?? $fixture['sources'][0];
$scenarioA = dzn_r1_fix_scenario($sourceA, 'recon-race-settle', 1);
$productA = dzn_r1_fix_product((int)$scenarioA['course_id'], 'AU', 25000, 'recon-race-settle');
dzn_r1_fix_activate_enrolment((int)$scenarioA['enrolment_id'], 'recon-race-settle');
dzn_r1_fix_pattern($scenarioA, 'recon-race-settle');
$offerA = dzn_r1_fix_offer($scenarioA, $productA, 'full', 'recon-race-settle');
$obligationA = dzn_r1_fix_obligation($offerA, 1);
$sourceB = $fixture['sources'][2] ?? $fixture['sources'][0];
$scenarioB = dzn_r1_fix_scenario($sourceB, 'recon-race-exposure', 2);
$productB = dzn_r1_fix_product((int)$scenarioB['course_id'], 'AU', 25000, 'recon-race-exposure');
dzn_r1_fix_activate_enrolment((int)$scenarioB['enrolment_id'], 'recon-race-exposure');
dzn_r1_fix_pattern($scenarioB, 'recon-race-exposure');
$offerB = dzn_r1_fix_offer($scenarioB, $productB, 'full', 'recon-race-exposure');
$obligationB = dzn_r1_fix_obligation($offerB, 1);
dzn_r1_fix_settle($offerB, 1, 'recon-race-settled');
update_option('dzn_financial_reconciliation_concurrency_fixture', array(
    'settle_offer_uid' => (string)$offerA['offer_uid'],
    'settle_obligation_id' => (int)$obligationA['obligation_id'],
    'exposure_offer_uid' => (string)$offerB['offer_uid'],
    'exposure_obligation_id' => (int)$obligationB['obligation_id'],
    'settled_amount_minor' => 25000,
    'refund_amount_minor' => 5000,
    'exposure_amount_minor' => 16000,
    'currency' => (string)$offerA['currency'],
), false);
echo "Financial reconciliation concurrency fixture ready\n";
