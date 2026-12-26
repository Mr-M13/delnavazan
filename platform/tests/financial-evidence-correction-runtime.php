<?php
/**
 * Disposable MariaDB/WordPress proof for the scoped Q-8 financial evidence correction workflow.
 *
 * Synthetic local data only. Exercises the real commercial_payment_evidence / provider-object /
 * platform_audit_events schema, actual PaymentProviderObjectService::link, deferred reconciliation
 * hook and a real audit-write failure recovery; no provider network call or funds movement occurs.
 */
if (getenv('DZN_FINANCIAL_EVIDENCE_CORRECTION_TEST') !== 'runtime' || !defined('WP_CLI') || !WP_CLI
    || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Financial evidence correction runtime refused.\n");
    exit(1);
}
require __DIR__ . '/phase-2a2r1-fixture.php';

use Delnavazan\Platform\Core\Application\CommercialPaymentService;
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency;
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentProviderAccountService;
use Delnavazan\Platform\Core\Application\Finance\FinancialEvidenceCorrectionService;
use Delnavazan\Platform\Admin\Controller\FinanceReconciliationController;

function dzn_q8_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$fixture = get_option('dzn_phase_2a2j_fixture');
dzn_q8_assert(is_array($fixture) && count($fixture['sources'] ?? array()) >= 1, 'Phase-J fixture required');
$wpdb->query('DROP TRIGGER IF EXISTS dzn_q8_fail_audit');
wp_set_current_user(1);
dzn_r1_fix_reset(array(
    'finance_manual_refund_events', 'finance_manual_refund_reservations',
    'refund_review_events', 'refund_review_commands', 'refund_review_cases',
    'payment_provider_object_events', 'payment_provider_object_commands', 'payment_provider_objects',
    'payment_provider_account_events', 'payment_provider_account_commands', 'payment_provider_accounts',
    'payment_provider_event_decisions', 'payment_provider_event_decision_claims', 'payment_provider_events', 'payment_provider_event_receipts',
    'commercial_commands', 'commercial_capacity_claim_intervals', 'commercial_capacity_claims', 'commercial_recurring_patterns',
    'commercial_obligation_settlements', 'commercial_payment_facts', 'commercial_payment_evidence', 'commercial_term_funding_plans',
    'commercial_entitlements', 'commercial_purchases', 'commercial_offer_obligations', 'commercial_offer_policies',
    'commercial_offer_adjustments', 'commercial_offers', 'commercial_promotion_redemptions', 'commercial_account_adjustment_events',
    'commercial_account_adjustments', 'commercial_promotions', 'commercial_prices', 'commercial_products', 'commercial_policies',
    'commercial_account_roots', 'commercial_exceptions', 'platform_audit_events',
    'canonical_continuation_commands', 'canonical_continuation_interventions', 'canonical_continuation_reservations',
    'canonical_continuation_decisions', 'canonical_continuation_cases', 'canonical_continuation_slot_authorities',
));
dzn_r1_fix_availability($fixture['teachers'] ?? array());
$suffix = strtolower(bin2hex(random_bytes(5)));
$allCaps = array(
    'dzn_view_finance_authority', 'dzn_manage_refund_reviews', 'dzn_manage_finance_statements',
    'dzn_manage_finance_policies', 'dzn_manage_payment_providers', 'dzn_ingest_commercial_payment_evidence',
    'dzn_view_payment_execution_authority', 'dzn_view_commercial_authority',
);
$proposer = get_user_by('id', 1);
if (!$proposer) throw new RuntimeException('Administrator user 1 required');
foreach ($allCaps as $cap) $proposer->add_cap($cap);
$approverId = wp_insert_user(array(
    'user_login' => 'q8approver' . $suffix,
    'user_email' => 'q8-approver-' . $suffix . '@example.test',
    'user_pass' => wp_generate_password(24, true, true),
    'role' => 'administrator',
));
dzn_q8_assert(!is_wp_error($approverId) && (int) $approverId > 0, 'Synthetic second administrator must be created');
$approver = get_user_by('id', (int) $approverId);
foreach ($allCaps as $cap) $approver->add_cap($cap);

$source = $fixture['sources'][3] ?? $fixture['sources'][0];
$scenario = dzn_r1_fix_scenario($source, 'q8-correction-' . $suffix, 4);
$productId = dzn_r1_fix_product((int) $scenario['course_id'], 'AU', 25000, 'q8-correction-' . $suffix);
dzn_r1_fix_activate_enrolment((int) $scenario['enrolment_id'], 'q8-correction-' . $suffix);
dzn_r1_fix_pattern($scenario, 'q8-correction-' . $suffix);
$offer = dzn_r1_fix_offer($scenario, $productId, 'full', 'q8-correction-' . $suffix);
$obligation = dzn_r1_fix_obligation($offer, 1);
$obligationId = (int) $obligation['obligation_id'];
dzn_r1_fix_settle($offer, 1, 'q8-correction-settle-' . $suffix);

$accountReference = 'acctq8' . $suffix;
$account = (new PaymentProviderAccountService())->register(array(
    'provider_key' => 'stripe', 'mode' => 'test', 'reference_code' => $accountReference,
    'account_reference' => $accountReference, 'execution_state' => 'disabled', 'credential_state' => 'unconfigured',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'q8-account-' . $suffix,
    'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_r1_fix_key('q8-account-' . $suffix));
$accountId = (int) ($account['provider_account_id'] ?? 0);
dzn_q8_assert($accountId > 0, 'Provider account registration must succeed');

$ingestEvidence = static function (string $objectReference, int $amount, string $label) use ($wpdb, $p, $accountId, $accountReference, $suffix): int {
    $objectDigest = PaymentExecutionIdempotency::reference($objectReference);
    $out = (new CommercialPaymentService())->ingest(array(
        'provider_key' => 'stripe',
        'provider_reference' => 're_q8_' . $label . '_' . $suffix,
        'evidence_kind' => 'refund', 'amount_minor' => $amount, 'currency' => 'AUD',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'test',
        'provider_account_reference' => $accountReference,
        'provider_account_id' => $accountId,
        'related_object_digests' => array($objectDigest),
        'deferred_constraints' => array('provider_account_id' => $accountId),
        'evidence_channel' => 'provider_evidence',
        'evidence_reference' => 'q8-evidence-' . $label . '-' . $suffix,
        'evidence_at' => gmdate('Y-m-d H:i:s'),
    ), dzn_r1_fix_key('q8-evidence-' . $label . '-' . $suffix));
    $id = (int) ($out['evidence_id'] ?? 0);
    dzn_q8_assert($id > 0, 'Evidence ingestion must create a row: ' . $label);
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", $id));
    dzn_q8_assert($row !== null && (string) $row->processing_state === 'unmatched' && (int) $row->amount_minor === $amount,
        'The unmatched evidence fixture must persist with exact facts: ' . $label);
    $evidenceDigest = PaymentExecutionIdempotency::reference($objectDigest);
    $exception = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE reason_code='unmatched_payment_evidence' AND evidence_id=%d ORDER BY id DESC LIMIT 1", $id));
    dzn_q8_assert($exception !== null && str_contains((string) $exception->safe_detail, $objectDigest),
        'The unmatched evidence exception must retain the related object digest for attribution: ' . $label);
    return $id;
};

$hookFailures = array();
add_action('dzn_financial_reconciliation_failed', static function ($obligationId = 0, $evidenceId = 0, $class = '') use (&$hookFailures): void {
    $hookFailures[] = array((int) $obligationId, (int) $evidenceId, (string) $class);
}, 10, 3);

$objectRef1 = 'ch_q8_' . bin2hex(random_bytes(8));
$evidence1Id = $ingestEvidence($objectRef1, 5000, 'one');
$service = new FinancialEvidenceCorrectionService();
wp_set_current_user(1);
$listed = $service->listEvidence(50);
$listedRow = null;
foreach ($listed as $row) if ((int) $row['evidence_id'] === $evidence1Id) $listedRow = $row;
dzn_q8_assert(is_array($listedRow) && ($listedRow['reference_digest_present'] ?? false) === true,
    'listEvidence must query the canonical schema (evidence_reference_digest) and report digest presence');
dzn_q8_assert(!str_contains(json_encode($listed), 're_q8_') && !str_contains(json_encode($listed), $objectRef1),
    'Sanitized evidence list must not expose raw provider references');

$noteKey = 'q8-note-' . $suffix;
$note = $service->recordTriageNote(array('evidence_id' => $evidence1Id, 'category' => 'provider_statement_checked', 'note' => 'Checked synthetic statement row'), $noteKey);
dzn_q8_assert(($note['recorded'] ?? false) === true && ($note['replayed'] ?? true) === false, 'Informational note must persist');
$noteReplay = $service->recordTriageNote(array('evidence_id' => $evidence1Id, 'category' => 'provider_statement_checked', 'note' => 'Checked synthetic statement row'), $noteKey);
dzn_q8_assert(($noteReplay['replayed'] ?? false) === true && (int) $noteReplay['event_id'] === (int) $note['event_id'], 'Informational note replay must converge');
$noteConflict = '';
try { $service->recordTriageNote(array('evidence_id' => $evidence1Id, 'category' => 'triaged', 'note' => 'Changed note payload'), $noteKey); }
catch (Throwable $e) { $noteConflict = $e->getMessage(); }
dzn_q8_assert($noteConflict === 'financial_correction_idempotency_conflict', 'Same-key changed note payload must conflict');

$proposeKey = 'q8-propose-' . $suffix;
$proposal = $service->proposeMapping(array(
    'evidence_id' => $evidence1Id, 'provider_account_id' => $accountId, 'object_kind' => 'charge',
    'canonical_id' => $obligationId, 'object_reference' => $objectRef1, 'note' => 'Synthetic statement row 5',
), $proposeKey);
$proposalId = (int) ($proposal['proposal_id'] ?? 0);
dzn_q8_assert($proposalId > 0 && ($proposal['state'] ?? '') === 'pending', 'Mapping proposal must persist pending');
$proposalAudit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}platform_audit_events WHERE id=%d", $proposalId));
dzn_q8_assert($proposalAudit !== null && !str_contains((string) $proposalAudit->safe_detail, $objectRef1)
    && str_contains((string) $proposalAudit->safe_detail, PaymentExecutionIdempotency::reference($objectRef1)),
    'Proposal audit must retain the provider object digest and never the raw reference');

ob_start();
FinanceReconciliationController::render();
$rendered = (string) ob_get_clean();
dzn_q8_assert(str_contains($rendered, 'Financial evidence corrections (scoped ORP workflow)')
    && str_contains($rendered, 'Triage note') && !str_contains($rendered, $objectRef1),
    'Finance workspace must render the capability-gated sanitized correction workflow with escaped copy');

$selfApprove = '';
try {
    $service->approveMapping($proposalId, array('object_reference' => $objectRef1, 'note' => 'Self approval attempt'), 'q8-self-' . $suffix);
} catch (Throwable $e) { $selfApprove = $e->getMessage(); }
dzn_q8_assert($selfApprove === 'financial_correction_secondary_authorisation_required', 'Proposer must not self-approve');

wp_set_current_user((int) $approverId);
$wrongReference = '';
try {
    $service->approveMapping($proposalId, array('object_reference' => $objectRef1 . '_wrong', 'note' => 'Wrong reference'), 'q8-wrong-' . $suffix);
} catch (Throwable $e) { $wrongReference = $e->getMessage(); }
dzn_q8_assert($wrongReference === 'financial_correction_reference_mismatch', 'Approver must re-enter the exact provider object reference');

$approval = $service->approveMapping($proposalId, array('object_reference' => $objectRef1, 'note' => 'Approved synthetic statement'), 'q8-approve-' . $suffix);
$providerObjectId = (int) ($approval['provider_object_id'] ?? 0);
dzn_q8_assert(($approval['state'] ?? '') === 'approved' && $providerObjectId > 0 && (int) $approval['approved_by'] === (int) $approverId,
    'Secondary approval must execute the real provider-object authority exactly once');
$digest1 = PaymentExecutionIdempotency::reference($objectRef1);
$mapping1 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}payment_provider_objects WHERE payment_provider_account_id=%d AND object_kind='charge' AND object_reference_digest=%s", $accountId, $digest1));
dzn_q8_assert($mapping1 !== null && (int) $mapping1->id === $providerObjectId && (int) $mapping1->active_slot === 1
    && (string) $mapping1->canonical_kind === 'obligation' && (int) $mapping1->canonical_id === $obligationId,
    'Approval must create one real active provider-object mapping to the target obligation');
$evidence1After = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", $evidence1Id));
dzn_q8_assert($evidence1After !== null && (string) $evidence1After->processing_state === 'accepted'
    && (int) $evidence1After->obligation_id === $obligationId,
    'The real link hook must reconcile the unmatched evidence into accepted evidence for the target obligation');
$approvalEvents = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}platform_audit_events WHERE event_type='finance.evidence_correction.mapping_approved' AND aggregate_type='financial_evidence_correction' AND aggregate_id=%d ORDER BY id", $proposalId));
dzn_q8_assert(count($approvalEvents) === 1 && (int) $approvalEvents[0]->actor_id === (int) $approverId
    && !str_contains((string) $approvalEvents[0]->safe_detail, $objectRef1)
    && str_contains((string) $approvalEvents[0]->safe_detail, $digest1),
    'Approval audit must record one approver event with digest only and no raw reference');

$replayedApproval = $service->approveMapping($proposalId, array('object_reference' => $objectRef1, 'note' => 'Second approval attempt'), 'q8-approve-replay-' . $suffix);
dzn_q8_assert(($replayedApproval['replayed'] ?? false) === true && (int) $replayedApproval['provider_object_id'] === $providerObjectId,
    'Already-approved proposal must replay without another mapping or approval audit');
$approvalCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='finance.evidence_correction.mapping_approved' AND aggregate_type='financial_evidence_correction' AND aggregate_id=%d", $proposalId));
dzn_q8_assert($approvalCount === 1, 'Replayed approval must not create a second approval audit');
$listedProposals = $service->listProposals(50);
$listedProposal = null;
foreach ($listedProposals as $row) if ((int) $row['proposal_id'] === $proposalId) $listedProposal = $row;
dzn_q8_assert(is_array($listedProposal) && $listedProposal['state'] === 'approved' && (int) $listedProposal['approved_by'] === (int) $approverId,
    'Proposal listing must reflect the real approved state and approver');
dzn_q8_assert($hookFailures === array(), 'Deferred reconciliation hook must not fail during approval');

/* Audit-write failure after a real link is recoverable even after the link hook reconciles evidence. */
wp_set_current_user(1);
$objectRef2 = 'pi_q8_' . bin2hex(random_bytes(8));
$evidence2Id = $ingestEvidence($objectRef2, 1000, 'two');
$proposal2 = $service->proposeMapping(array(
    'evidence_id' => $evidence2Id, 'provider_account_id' => $accountId, 'object_kind' => 'intent',
    'canonical_id' => $obligationId, 'object_reference' => $objectRef2, 'note' => 'Recoverable synthetic mapping',
), 'q8-propose2-' . $suffix);
$proposal2Id = (int) ($proposal2['proposal_id'] ?? 0);
dzn_q8_assert($proposal2Id > 0, 'Second proposal must persist');
wp_set_current_user((int) $approverId);
$wpdb->query('DROP TRIGGER IF EXISTS dzn_q8_fail_audit');
$oldSuppress = $wpdb->suppress_errors(true);
$triggerCreated = $wpdb->query("CREATE TRIGGER dzn_q8_fail_audit BEFORE INSERT ON {$p}platform_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected_q8_audit_failure'");
$wpdb->suppress_errors($oldSuppress);
dzn_q8_assert($triggerCreated !== false, 'Audit failure trigger must install');
$pendingFailure = '';
try {
    $service->approveMapping($proposal2Id, array('object_reference' => $objectRef2, 'note' => 'Recoverable approval'), 'q8-approve2-' . $suffix);
} catch (Throwable $e) { $pendingFailure = $e->getMessage(); }
$wpdb->query('DROP TRIGGER IF EXISTS dzn_q8_fail_audit');
dzn_q8_assert($pendingFailure === 'financial_correction_approval_audit_pending',
    'A failed approval audit after real link must report the recoverable audit-pending state');
$digest2 = PaymentExecutionIdempotency::reference($objectRef2);
$mapping2 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}payment_provider_objects WHERE payment_provider_account_id=%d AND object_kind='intent' AND object_reference_digest=%s", $accountId, $digest2));
dzn_q8_assert($mapping2 !== null && (int) $mapping2->active_slot === 1 && (int) $mapping2->canonical_id === $obligationId,
    'The failed-audit approval must leave the exact real mapping active for recovery');
$approvals2Before = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='finance.evidence_correction.mapping_approved' AND aggregate_type='financial_evidence_correction' AND aggregate_id=%d", $proposal2Id));
dzn_q8_assert($approvals2Before === 0, 'Failed approval audit must leave no false approval audit row');
$evidence2After = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", $evidence2Id));
dzn_q8_assert($evidence2After !== null && (string) $evidence2After->processing_state === 'accepted'
    && (int) $evidence2After->obligation_id === $obligationId,
    'The link hook must reconcile evidence even when the approval audit initially fails');
$recoveredApproval = $service->approveMapping($proposal2Id, array('object_reference' => $objectRef2, 'note' => 'Recoverable approval'), 'q8-approve2-retry-' . $suffix);
dzn_q8_assert(($recoveredApproval['state'] ?? '') === 'approved' && (int) $recoveredApproval['provider_object_id'] === (int) $mapping2->id,
    'Approval retry must recover the existing matching mapping without requiring evidence to remain eligible');
$approvals2After = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}platform_audit_events WHERE event_type='finance.evidence_correction.mapping_approved' AND aggregate_type='financial_evidence_correction' AND aggregate_id=%d", $proposal2Id));
dzn_q8_assert(count($approvals2After) === 1 && (int) $approvals2After[0]->actor_id === (int) $approverId,
    'Recovered approval must persist exactly one approval audit');
$mapping2Count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_objects WHERE payment_provider_account_id=%d AND object_kind='intent' AND object_reference_digest=%s", $accountId, $digest2));
dzn_q8_assert($mapping2Count === 1, 'Approval recovery must reuse the single real mapping row');
$rawLeak = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(*) FROM {$p}platform_audit_events WHERE INSTR(safe_detail,%s)>0 OR INSTR(safe_detail,%s)>0",
    $objectRef1, $objectRef2
));
dzn_q8_assert($rawLeak === 0, 'Raw provider object references must never persist in audit detail');
dzn_q8_assert($hookFailures === array(), 'Deferred reconciliation hook must not fail during recoverable approval');

echo "Financial evidence correction runtime passed\n";
