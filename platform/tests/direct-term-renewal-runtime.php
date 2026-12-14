<?php
/**
 * Disposable production-path direct (no-intro) Term renewal proof.
 *
 * Run inside the offline WordPress runtime after the direct-term fixture exists:
 *   DZN_DIRECT_TERM_RUNTIME_TEST=authority wp eval-file platform/tests/direct-term-renewal-runtime.php
 *
 * Synthetic local data only. It never contacts Stripe or Google.
 *
 * Covers: operator creation (provision), send + repeat send, successor Term on the same
 * Enrolment, the legacy-duplicate guard, the checkout/schedule-release race, and the
 * settlement -> capacity claim -> funding -> recurring-enrolment chain.
 */
if (getenv('DZN_DIRECT_TERM_RUNTIME_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Direct-term runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\{CanonicalLessonAuthorityService,CanonicalLessonScheduleService,CanonicalTermAuthorityService,CommercialCapacityService,CommercialPaymentService,DirectEnrolmentService,DirectTermContinuationService,DirectTermProvisioningService,DirectTermSystemActor};
use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalLessonScheduleRepository,CheckoutSessionRepository,CommercialAuthorityRepository,DirectTermActivationRepository,RecurringEnrolmentRepository};
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Integrations\DirectTermActivationWorker;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$actor = 1;
$fixture = get_option('dzn_direct_term_fixture');
if (!is_array($fixture) || empty($fixture['student_id']) || empty($fixture['course_id']) || empty($fixture['teacher_id'])) throw new RuntimeException('Direct-term fixture required');

// Reset only derived direct/commercial/canonical storage so repeated runs are deterministic.
// Fixture-owned rows (students, teachers, courses, products, prices) are preserved.
foreach (array(
    'direct_term_activation_jobs',
    'enrolment_direct_commands','enrolment_lifecycle_events','enrolments',
    'recurring_enrolment_commands','recurring_enrolment_events','recurring_enrolments',
    'term_commands','term_lifecycle_events','terms',
    'canonical_lesson_schedule_commands','canonical_lesson_schedule_versions','canonical_lesson_commands','canonical_lesson_lifecycle_events','lessons',
    'teacher_assignment_commands','teacher_assignment_lifecycle_events','teacher_assignments',
    'commercial_commands','commercial_capacity_claim_intervals','commercial_capacity_claims','commercial_recurring_patterns',
    'commercial_obligation_settlements','commercial_payment_facts','commercial_payment_evidence','commercial_term_funding_plans',
    'commercial_entitlements','commercial_purchases','commercial_offer_obligations','commercial_offer_policies','commercial_offer_adjustments',
    'commercial_offers','commercial_promotion_redemptions','commercial_account_adjustment_events','commercial_account_adjustments',
    'commercial_promotions','commercial_account_roots','commercial_exceptions',
) as $resetTable) {
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $p . $resetTable)) === $p . $resetTable) {
        $wpdb->query("DELETE FROM {$p}{$resetTable}");
    }
}

$studentId = (int) $fixture['student_id'];
$courseId = (int) $fixture['course_id'];
$teacherId = (int) $fixture['teacher_id'];
$studentPrincipal = (int) $fixture['student_principal'];
$now = gmdate('Y-m-d H:i:s');

function dzn_dt_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function dzn_dt_key(string $label): string { return 'dzn-direct-term-' . $label . '-' . wp_generate_uuid4(); }
function dzn_dt_evidence(string $reference): array { return array('evidence_channel' => 'staff_record', 'evidence_reference' => $reference, 'evidence_at' => gmdate('Y-m-d H:i:s')); }

wp_set_current_user($actor);
add_filter('pre_wp_mail', static fn() => true);

$authority = new CommercialAuthorityRepository();
$schedules = new CanonicalLessonScheduleRepository();

// A. The automation identity is provisioned only by an explicit administrator.
$actorId = DirectTermSystemActor::provision();
dzn_dt_assert($actorId > 0 && (int) get_option(DirectTermSystemActor::USER_OPTION) === $actorId, 'the actor must provision idempotently');

// B. Operator creation: provision a direct Enrolment + Term + 12 sessions + recurring pattern.
$provisionInput = array(
    'student_id' => $studentId,
    'course_id' => $courseId,
    'teacher_id' => $teacherId,
    'schedule_timezone' => 'UTC',
    'first_local_wall_date' => gmdate('Y-m-d', strtotime('+14 days')),
    'first_local_wall_time' => '09:00:00',
);
$first = (new DirectTermProvisioningService())->provision($provisionInput, dzn_dt_key('provision-1'));
dzn_dt_assert((int) $first['session_count'] === 12, 'the first Term must schedule exactly 12 sessions');
$firstTermId = (int) $first['term_id'];
$firstEnrolmentId = (int) $first['enrolment_id'];
$firstPatternId = (int) $first['pattern_id'];
dzn_dt_assert($firstTermId > 0 && $firstEnrolmentId > 0 && $firstPatternId > 0, 'provision must return Term, Enrolment and pattern ids');
$enrolment = $authority->enrolment($firstEnrolmentId, false);
dzn_dt_assert($enrolment !== null && !empty($enrolment->direct_source), 'the Enrolment must carry the direct_source marker');
dzn_dt_assert(count($schedules->applicableVersionsForTerm($firstTermId)) === 12, '12 applicable schedule versions required');

// C. Send payment link, then repeat it: the second send must converge on the same offer.
$sent = (new DirectTermContinuationService())->sendPaymentLink($firstTermId, $actor, array('plan_kind' => 'full', 'note' => 'runtime first send'));
dzn_dt_assert(!empty($sent['offer_uid']) && (int) $sent['offer_id'] > 0, 'send must issue an offer');
dzn_dt_assert(!empty($sent['delivery']['recorded']), 'the payment-link notification must be recorded');
$offerId = (int) $sent['offer_id'];
$offerUid = (string) $sent['offer_uid'];
$repeat = (new DirectTermContinuationService())->sendPaymentLink($firstTermId, $actor, array('plan_kind' => 'full', 'note' => 'runtime repeat send'));
dzn_dt_assert((int) $repeat['offer_id'] === $offerId, 'a repeat send must reuse the existing offer');
dzn_dt_assert(count($authority->offersForTerm($firstTermId)) === 1, 'one live offer per Term');

// D. Legacy duplicate guard: an active legacy Enrolment for the same triple must be refused.
$wpdb->insert($p . 'enrolments', array('student_id' => $studentId, 'course_id' => $courseId, 'teacher_id' => $teacherId, 'record_model' => 'legacy_phase1', 'status' => 'active', 'created_at' => $now, 'created_by' => $actor));
$legacyEnrolmentId = (int) $wpdb->insert_id;
dzn_dt_assert($legacyEnrolmentId > 0, 'legacy enrolment seed');
$wpdb->insert($p . 'terms', array('uid' => Identifier::uid(), 'reference_code' => 'DZN-TRM-LEGACY', 'enrolment_id' => $legacyEnrolmentId, 'sequence_number' => 1, 'status' => 'active', 'lesson_allocation' => 12, 'replacement_allowance' => 0, 'payment_state' => 'not_applicable', 'record_model' => 'legacy_term', 'created_at' => $now, 'created_by' => $actor));
$legacyTermId = (int) $wpdb->insert_id;
dzn_dt_assert($legacyTermId > 0, 'legacy term seed');
$caught = null;
try { (new DirectEnrolmentService())->establish(array('student_id' => $studentId, 'course_id' => $courseId, 'teacher_id' => $teacherId), dzn_dt_key('establish-dup')); } catch (\InvalidArgumentException $error) { $caught = $error; }
dzn_dt_assert($caught !== null && $caught->getMessage() === 'active_legacy_enrolment_exists', 'an active legacy Enrolment must block a new direct Enrolment');
$wpdb->query($wpdb->prepare("DELETE FROM {$p}terms WHERE id=%d", $legacyTermId));
$wpdb->query($wpdb->prepare("DELETE FROM {$p}enrolments WHERE id=%d", $legacyEnrolmentId));

// E. Checkout/schedule-release race: opening checkout must freeze the schedule. A synthetic
// session double proves the guard without contacting Stripe (the offline runtime has no provider).
$obligations = $authority->obligationsForOffer($offerId);
dzn_dt_assert(count($obligations) >= 1, 'the offer must carry obligations');
$obligation = $obligations[0];
$sessions = new CheckoutSessionRepository();
$sessionId = $sessions->insert(array(
    'uid' => Identifier::uid(),
    'student_id' => $studentId,
    'offer_id' => $offerId,
    'obligation_id' => (int) $obligation->id,
    'amount_minor' => (int) $obligation->amount_minor,
    'currency' => (string) $obligation->currency,
    'state' => 'creating',
    'active_slot' => 1,
    'request_key_digest' => hash('sha256', wp_generate_uuid4()),
    'provider_key' => 'synthetic_provider',
    'provider_mode' => 'live',
    'created_at' => $now,
    'created_by' => $actor,
));
dzn_dt_assert($sessionId > 0, 'an offline checkout session must be created');
$sessions->recordOpen($sessionId, hash('sha256', 'synthetic-checkout-reference'), gmdate('Y-m-d H:i:s', time() + 3600));
$openSession = $sessions->latestForObligation((int) $obligation->id, false);
dzn_dt_assert($openSession !== null && (string) $openSession->state === 'open', 'the offline checkout session must be open');
$firstLessonId = (int) $first['lesson_ids'][0];
$firstVersion = $schedules->firstApplicableVersionForTerm($firstTermId);
dzn_dt_assert($firstVersion !== null, 'the first applicable schedule version is required');
$caught = null;
try {
    (new CanonicalLessonScheduleService())->release($firstLessonId, array(
        'reason_code' => 'direct_term_runtime_release',
        'evidence_channel' => 'staff_record',
        'evidence_reference' => 'runtime-release',
        'evidence_at' => $now,
        'expected_schedule_version_id' => (int) $firstVersion->id,
    ), dzn_dt_key('release-while-open'));
} catch (\InvalidArgumentException $error) { $caught = $error; }
dzn_dt_assert($caught !== null && $caught->getMessage() === 'direct_term_checkout_open', 'schedule release must be refused while checkout can collect payment');
// Close the synthetic session so the settled path can proceed.
$sessions->close($sessionId, 'expired', 'runtime_release', $now);

// F. Settlement -> capacity claim -> funding -> recurring enrolment.
$offer = $authority->offerByUid($offerUid, false);
dzn_dt_assert($offer !== null, 'offer required for settlement');
$suffix = substr(hash('sha256', wp_generate_uuid4()), 0, 10);
$settled = (new CommercialPaymentService())->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live',
    'provider_reference' => 'direct-term-success-' . $suffix,
    'evidence_kind' => 'success',
    'amount_minor' => (string) $obligations[0]->amount_minor,
    'currency' => (string) $obligations[0]->currency,
    'obligation_reference' => (string) $offerUid . ':1',
    'provider_occurred_at' => $now,
    'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'direct-term-success-evidence-' . $suffix,
    'evidence_at' => $now,
), $settleKey = dzn_dt_key('settle'));
$purchaseId = (int) $settled['purchase_id'];
dzn_dt_assert($purchaseId > 0, 'settlement must record a purchase');
$entitlementId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_entitlements WHERE purchase_id=%d", $purchaseId));
dzn_dt_assert($entitlementId > 0, 'settlement must issue an entitlement');
$jobId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}direct_term_activation_jobs WHERE entitlement_id=%d", $entitlementId));
dzn_dt_assert($jobId > 0, 'the settlement hook must enqueue an activation job');
DirectTermActivationWorker::run();
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_capacity_claims WHERE entitlement_id=%d AND source_kind='direct_term'", $entitlementId)) > 0, 'a direct capacity claim must be established');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_term_funding_plans WHERE entitlement_id=%d", $entitlementId)) > 0, 'the funding plan must bind to the existing Term');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}recurring_enrolments WHERE enrolment_id=%d", $firstEnrolmentId)) > 0, 'a recurring enrolment must be established');

// Replay settlement with the SAME key: converge on the same purchase without duplicating records.
$replayed = (new CommercialPaymentService())->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live',
    'provider_reference' => 'direct-term-success-' . $suffix,
    'evidence_kind' => 'success',
    'amount_minor' => (string) $obligations[0]->amount_minor,
    'currency' => (string) $obligations[0]->currency,
    'obligation_reference' => (string) $offerUid . ':1',
    'provider_occurred_at' => $now,
    'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'direct-term-success-evidence-' . $suffix,
    'evidence_at' => $now,
), $settleKey);
dzn_dt_assert((int) $replayed['purchase_id'] === $purchaseId, 'settlement replay must converge on the same purchase');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_purchases WHERE offer_id=%d", $offerId)) === 1, 'settlement replay must not duplicate the purchase');

// G. Successor Term on the same Enrolment via NORMAL closure: the first Term's claim intervals are
// already satisfied (bound to the scheduled lessons), so no claim release is needed. Complete the
// 12 lessons, release their schedules (the Term is funded and the checkout guard lifts), close the
// Term, then provision again from a genuinely later start and prove the successor funds with the
// shared pattern and recurring enrolment (no second recurring row).
$claimId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_capacity_claims WHERE entitlement_id=%d AND source_kind='direct_term'", $entitlementId));
dzn_dt_assert($claimId > 0, 'the first Term must own a direct capacity claim');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_capacity_claim_intervals WHERE claim_id=%d AND state='protected'", $claimId)) === 0, 'the direct claim intervals must be satisfied, not protected, so close() is not blocked');
$firstLessons = $wpdb->get_results($wpdb->prepare("SELECT id FROM {$p}lessons WHERE term_id=%d ORDER BY canonical_sequence ASC", $firstTermId));
dzn_dt_assert(count($firstLessons) === 12, 'the first Term must own 12 lessons to complete');
$versionsByLesson = array();
foreach ($schedules->applicableVersionsForTerm($firstTermId) as $version) { $versionsByLesson[(int) $version->lesson_id] = $version; }
foreach ($firstLessons as $lessonRow) {
    (new CanonicalLessonAuthorityService())->complete((int) $lessonRow->id, 'authorised', dzn_dt_evidence('runtime-successor-completion'), dzn_dt_key('complete-lesson'));
}
foreach ($firstLessons as $lessonRow) {
    $version = $versionsByLesson[(int) $lessonRow->id] ?? null;
    if ($version === null) { continue; }
    (new CanonicalLessonScheduleService())->release((int) $lessonRow->id, array(
        'reason_code' => 'direct_term_runtime_release',
        'evidence_channel' => 'staff_record',
        'evidence_reference' => 'runtime-successor-completion',
        'evidence_at' => $now,
        'expected_schedule_version_id' => (int) $version->id,
    ), dzn_dt_key('release-lesson'));
}
(new CanonicalTermAuthorityService())->close($firstTermId, 'current', dzn_dt_evidence('runtime-successor-completion'), dzn_dt_key('close-first'));
// A genuinely later successor start (well past the first Term's +14-day anchor).
$successorInput = $provisionInput;
$successorInput['first_local_wall_date'] = gmdate('Y-m-d', strtotime('+100 days'));
$second = (new DirectTermProvisioningService())->provision($successorInput, dzn_dt_key('provision-2'));
$secondTermId = (int) $second['term_id'];
dzn_dt_assert($secondTermId > 0 && $secondTermId !== $firstTermId, 'the successor Term must be a distinct row');
dzn_dt_assert((int) $second['session_count'] === 12, 'the successor Term must schedule 12 sessions');
dzn_dt_assert((int) $second['pattern_id'] === $firstPatternId, 'the successor Term must reuse the existing recurring pattern');
dzn_dt_assert(count($schedules->applicableVersionsForTerm($secondTermId)) === 12, 'the successor Term must own its own 12 schedule versions');
$sent2 = (new DirectTermContinuationService())->sendPaymentLink($secondTermId, $actor, array('plan_kind' => 'full', 'note' => 'runtime successor send'));
dzn_dt_assert(!empty($sent2['offer_uid']) && (int) $sent2['offer_id'] > 0, 'the successor Term must accept its own payment link');
$secondOfferId = (int) $sent2['offer_id'];
$secondOffer = $authority->offerByUid((string) $sent2['offer_uid'], false);
$secondObligations = $authority->obligationsForOffer($secondOfferId);
dzn_dt_assert(count($secondObligations) >= 1, 'the successor offer must carry obligations');
$secondSuffix = substr(hash('sha256', wp_generate_uuid4()), 0, 10);
$secondSettled = (new CommercialPaymentService())->ingest(array(
    'provider_key' => 'synthetic_provider', 'provider_mode' => 'live',
    'provider_reference' => 'direct-term-successor-' . $secondSuffix,
    'evidence_kind' => 'success',
    'amount_minor' => (string) $secondObligations[0]->amount_minor,
    'currency' => (string) $secondObligations[0]->currency,
    'obligation_reference' => (string) $secondOffer->uid . ':1',
    'provider_occurred_at' => $now,
    'evidence_channel' => 'provider_evidence',
    'evidence_reference' => 'direct-term-successor-evidence-' . $secondSuffix,
    'evidence_at' => $now,
), dzn_dt_key('settle-successor'));
$secondPurchaseId = (int) $secondSettled['purchase_id'];
dzn_dt_assert($secondPurchaseId > 0, 'the successor settlement must record a purchase');
$secondEntitlementId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_entitlements WHERE purchase_id=%d", $secondPurchaseId));
dzn_dt_assert($secondEntitlementId > 0, 'the successor settlement must issue an entitlement');
DirectTermActivationWorker::run();
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_capacity_claims WHERE entitlement_id=%d AND source_kind='direct_term'", $secondEntitlementId)) > 0, 'the successor must establish its own direct capacity claim');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_term_funding_plans WHERE entitlement_id=%d", $secondEntitlementId)) > 0, 'the successor must bind its funding plan');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recurring_enrolments WHERE enrolment_id=%d", $firstEnrolmentId)) === 1, 'the successor must reuse the Enrolment recurring relationship, not create a second');

echo "Direct-term runtime: PASS\n";
