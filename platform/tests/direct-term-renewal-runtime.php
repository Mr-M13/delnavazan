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

use Delnavazan\Platform\Core\Application\{CanonicalLessonAuthorityService,CanonicalLessonScheduleService,CanonicalTermAuthorityService,CommercialCapacityService,CommercialPaymentService,CommercialPolicyService,DirectEnrolmentService,DirectTermContinuationService,DirectTermPaymentLinkDeliveryService,DirectTermProvisioningService,DirectTermSystemActor,InstalmentDeadlinePolicy,PortalNotificationRecorder};
use Delnavazan\Platform\Core\Application\Checkout\{CheckoutRequest,CheckoutSessionPort,StudentCheckoutInitiationService};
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
$capturedMail = array();
add_filter('pre_wp_mail', static function ($null, $atts) use (&$capturedMail) {
    $capturedMail[] = array('to' => (string) ($atts['to'] ?? ''), 'subject' => (string) ($atts['subject'] ?? ''), 'message' => (string) ($atts['message'] ?? ''));
    return true;
}, 10, 2);

$authority = new CommercialAuthorityRepository();
$schedules = new CanonicalLessonScheduleRepository();

// A. The automation identity is provisioned only by an explicit administrator, and provisioning
// must refuse an unverified reserved-login account without changing role, principal, option or job.
$reservedExisting = get_user_by('login', DirectTermSystemActor::LOGIN);
$originalActorOption = (int) get_option(DirectTermSystemActor::USER_OPTION, 0);
$createdUnverified = false;
if ($reservedExisting instanceof WP_User) {
    $preflightActor = $reservedExisting;
    $originalPreflightMarker = (string) get_user_meta((int) $preflightActor->ID, DirectTermSystemActor::USER_MARKER, true);
} else {
    $unverifiedId = wp_insert_user(array(
        'user_login' => DirectTermSystemActor::LOGIN,
        'user_pass' => wp_generate_password(32, true, true),
        'user_email' => DirectTermSystemActor::LOGIN . '@example.invalid',
        'display_name' => 'Unverified reserved account',
        'role' => 'subscriber',
    ));
    dzn_dt_assert(!is_wp_error($unverifiedId) && (int) $unverifiedId > 0, 'unverified reserved-login fixture creation failed');
    $preflightActor = get_user_by('id', (int) $unverifiedId);
    $originalPreflightMarker = '';
    $createdUnverified = true;
}
$preflightActorId = (int) $preflightActor->ID;
$roleBeforePreflight = get_role(DirectTermSystemActor::ROLE);
$roleCapsBefore = $roleBeforePreflight ? $roleBeforePreflight->capabilities : null;
$userCapsBefore = (array) get_userdata($preflightActorId)->caps;
$jobsBeforePreflight = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}direct_term_activation_jobs");
update_user_meta($preflightActorId, DirectTermSystemActor::USER_MARKER, '0');
update_option(DirectTermSystemActor::USER_OPTION, $preflightActorId, false);
$preflightRefusal = null;
try { DirectTermSystemActor::provision(); }
catch (\Throwable $error) { $preflightRefusal = $error; }
dzn_dt_assert($preflightRefusal !== null && $preflightRefusal->getMessage() === 'direct_term_automation_actor_conflict', 'provisioning must refuse an unverified reserved-login account even when the option points to it');
dzn_dt_assert((string) get_user_meta($preflightActorId, DirectTermSystemActor::USER_MARKER, true) === '0', 'refused provisioning must not mark the unverified account as the actor');
dzn_dt_assert((array) get_userdata($preflightActorId)->caps === $userCapsBefore, 'refused provisioning must not change the unverified account role or capabilities');
$roleAfterPreflight = get_role(DirectTermSystemActor::ROLE);
dzn_dt_assert($roleBeforePreflight === null ? $roleAfterPreflight === null : ($roleAfterPreflight !== null && $roleAfterPreflight->capabilities === $roleCapsBefore), 'refused provisioning must not create or change the automation role');
dzn_dt_assert((int) get_option(DirectTermSystemActor::USER_OPTION, 0) === $preflightActorId, 'refused provisioning must not overwrite the actor option');
dzn_dt_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}direct_term_activation_jobs") === $jobsBeforePreflight, 'refused provisioning must not change activation jobs');
if ($createdUnverified) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    dzn_dt_assert(wp_delete_user($preflightActorId) !== false, 'unverified fixture account cleanup failed');
    update_option(DirectTermSystemActor::USER_OPTION, 0, false);
} else {
    update_user_meta($preflightActorId, DirectTermSystemActor::USER_MARKER, $originalPreflightMarker);
    update_option(DirectTermSystemActor::USER_OPTION, $originalActorOption, false);
}

$actorId = DirectTermSystemActor::provision();
dzn_dt_assert($actorId > 0 && (int) get_option(DirectTermSystemActor::USER_OPTION) === $actorId, 'the actor must provision idempotently');

// B. Operator creation: provision a direct Enrolment + Term + 12 sessions + recurring pattern.
$provisionInput = array(
    'student_id' => $studentId,
    'course_id' => $courseId,
    'teacher_id' => $teacherId,
    'schedule_timezone' => 'UTC',
    'first_local_wall_date' => gmdate('Y-m-d', time() + 14 * 86400),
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

// C. Send payment link, then repeat it: the second send must converge on the same offer,
// append a new audit event/note, refresh the same portal row, and exact-request retry must replay.
$policySet = (new CommercialPolicyService())->set('INSTALMENT_DUE_DATE_POLICY', array(
    'policy_value' => '1', 'value_type' => 'weeks', 'reason_code' => 'owner_approved_b2b',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-instalment-policy', 'evidence_at' => $now,
), dzn_dt_key('instalment-policy'));
$instalmentPolicyVersion = (int) $policySet['policy_version'];
$lesson7Start = null;
foreach ($schedules->applicableVersionsForTerm($firstTermId) as $scheduleVersion) {
    if ((int) $scheduleVersion->canonical_sequence === 7) {
        $lesson7Start = (string) $scheduleVersion->starts_at_utc;
        break;
    }
}
dzn_dt_assert($lesson7Start !== null, 'the first Term must have an applicable Lesson 7');
$firstDeadline = (new InstalmentDeadlinePolicy())->forTerm($firstTermId, $now);
dzn_dt_assert(!empty($firstDeadline['configured']) && $firstDeadline['lesson_starts_at'] === $lesson7Start, 'first-Term deadline must resolve its own Lesson 7');
dzn_dt_assert(strtotime((string) $firstDeadline['due_at'] . ' UTC') === strtotime($lesson7Start . ' UTC') - 604800 && (int) $firstDeadline['policy_version'] === $instalmentPolicyVersion, 'first-Term deadline must be exactly 168h before Lesson 7 with the active policy version');

$firstSendKey = dzn_dt_key('first-send');
$sent = (new DirectTermContinuationService())->sendPaymentLink($firstTermId, $actor, array('plan_kind' => 'full', 'note' => 'runtime first send', 'request_key' => $firstSendKey));
dzn_dt_assert(!empty($sent['offer_uid']) && (int) $sent['offer_id'] > 0, 'send must issue an offer');
dzn_dt_assert(!empty($sent['delivery']['recorded']) && ($sent['delivery']['portal']['state'] ?? '') === 'generated', 'the payment-link portal notice must be generated');
dzn_dt_assert(($sent['delivery']['email']['state'] ?? '') === 'dispatched' && !empty($sent['delivery']['generated']['email']) && !empty($sent['delivery']['dispatched']['email']), 'the approved email channel must be rendered and handed off');
dzn_dt_assert(($sent['delivery']['confirmed']['email'] ?? true) === false && ($sent['delivery']['queued']['email'] ?? true) === false, 'WordPress mail handoff must not be reported as queued or confirmed delivery');
$offerId = (int) $sent['offer_id'];
$offerUid = (string) $sent['offer_uid'];
$firstTermRow = $authority->term($firstTermId, false);
$firstPortalRows = $wpdb->get_results($wpdb->prepare("SELECT id,title,body,expires_at FROM {$p}portal_notifications WHERE event_key='direct_term.payment_link.student' AND audience='student' AND recipient_id=%d AND source_kind='direct_term_offer' AND source_id=%d", $studentId, $offerId));
dzn_dt_assert(count($firstPortalRows) === 1 && str_contains((string) $firstPortalRows[0]->body, (string) $firstTermRow->reference_code), 'one offer-scoped portal notice must exist with the Term reference');
$firstPortalId = (int) $firstPortalRows[0]->id;
dzn_dt_assert(count($capturedMail) === 1 && str_contains((string) $capturedMail[0]['message'], (string) $firstTermRow->reference_code), 'one approved email handoff must carry the Term reference');

$repeatKey = dzn_dt_key('repeat-send');
$repeat = (new DirectTermContinuationService())->sendPaymentLink($firstTermId, $actor, array('plan_kind' => 'full', 'note' => 'runtime repeat send', 'request_key' => $repeatKey));
dzn_dt_assert((int) $repeat['offer_id'] === $offerId, 'a repeat send must reuse the existing offer');
dzn_dt_assert(count($authority->offersForTerm($firstTermId)) === 1, 'one live offer per Term');
$repeatPortalRows = $wpdb->get_results($wpdb->prepare("SELECT id,body,expires_at FROM {$p}portal_notifications WHERE event_key='direct_term.payment_link.student' AND audience='student' AND recipient_id=%d AND source_kind='direct_term_offer' AND source_id=%d", $studentId, $offerId));
dzn_dt_assert(count($repeatPortalRows) === 1 && (int) $repeatPortalRows[0]->id === $firstPortalId, 'repeat send must refresh the same portal row, not duplicate it');
$sentAuditRows = $wpdb->get_results("SELECT safe_detail FROM {$p}platform_audit_events WHERE event_type='direct_term.payment_link_sent' ORDER BY id ASC");
dzn_dt_assert(count($sentAuditRows) === 2, 'each meaningful send request must append its own audit event');
$sentNotes = array_map(static fn($row) => (string) (json_decode((string) $row->safe_detail, true)['note'] ?? ''), $sentAuditRows);
dzn_dt_assert(in_array('runtime first send', $sentNotes, true) && in_array('runtime repeat send', $sentNotes, true), 'both send notes must be retained in audit history');
dzn_dt_assert(count($capturedMail) === 2, 'the new request action must hand off its email');
$repeatDelivery = $repeat['delivery'];
$auditCountBeforeReplay = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}platform_audit_events");
$mailCountBeforeReplay = count($capturedMail);
$repeatReplay = (new DirectTermContinuationService())->sendPaymentLink($firstTermId, $actor, array('plan_kind' => 'full', 'note' => 'runtime repeat send', 'request_key' => $repeatKey));
dzn_dt_assert($repeatReplay['delivery'] === $repeatDelivery, 'an exact request retry must replay the recorded delivery state');
dzn_dt_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}platform_audit_events") === $auditCountBeforeReplay && count($capturedMail) === $mailCountBeforeReplay, 'an exact request retry must not append audit rows or re-send email');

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

// E. Checkout/schedule-release race: drive the REAL Student checkout service with a fake provider
// port, then exercise the completed-but-unsettled window. This proves the checkout-time fundability
// check and the schedule guard without contacting Stripe (the offline runtime has no real provider).
$obligations = $authority->obligationsForOffer($offerId);
dzn_dt_assert(count($obligations) >= 1, 'the offer must carry obligations');
$obligation = $obligations[0];
$obligationUid = (string) $obligation->uid;
$sessions = new CheckoutSessionRepository();
$fakeCheckout = new class implements CheckoutSessionPort {
    public int $calls = 0;
    public function key(): string { return 'stripe'; }
    public function create(CheckoutRequest $request): array {
        $this->calls++;
        return array(
            'state' => 'open',
            'redirect_url' => 'https://checkout.stripe.com/c/pay/cs_test_runtime',
            'provider_reference' => 'cs_test_' . str_repeat('a', 16),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
            'reason_code' => null,
        );
    }
    public function retrieve(string $providerReference): array { return array('state' => 'complete', 'payment_state' => 'paid'); }
    public function completionEvent(string $providerReference, int $sessionCreatedAt): array { return array('state' => 'found'); }
    public function expire(string $providerReference): array { return array('state' => 'expired'); }
};
wp_set_current_user($studentPrincipal);
$initiated = (new StudentCheckoutInitiationService(checkout: $fakeCheckout))->initiate(array('obligation_uid' => $obligationUid));
wp_set_current_user($actor);
dzn_dt_assert(($initiated['checkout_state'] ?? '') === 'open' && is_string($initiated['redirect_url'] ?? null), 'the real checkout service must open a session through the fake provider');
$openSession = $sessions->latestForObligation((int) $obligation->id, false);
dzn_dt_assert($openSession !== null && (string) $openSession->state === 'open', 'the checkout session must be open');
$firstLessonId = (int) $first['lesson_ids'][0];
$firstVersion = $schedules->firstApplicableVersionForTerm($firstTermId);
dzn_dt_assert($firstVersion !== null, 'the first applicable schedule version is required');
$releaseIntent = static function () use ($firstLessonId, $firstVersion, $now): void {
    (new CanonicalLessonScheduleService())->release($firstLessonId, array(
        'reason_code' => 'direct_term_runtime_release',
        'evidence_channel' => 'staff_record',
        'evidence_reference' => 'runtime-release',
        'evidence_at' => $now,
        'expected_schedule_version_id' => (int) $firstVersion->id,
    ), dzn_dt_key('release-while-open'));
};
$cancelIntent = static function () use ($firstLessonId): void {
    (new CanonicalLessonAuthorityService())->cancel($firstLessonId, 'authorised', dzn_dt_evidence('runtime-cancel'), dzn_dt_key('cancel-lesson'));
};
$caught = null;
try { $releaseIntent(); } catch (\InvalidArgumentException $error) { $caught = $error; }
dzn_dt_assert($caught !== null && $caught->getMessage() === 'direct_term_checkout_open', 'schedule release must be refused while checkout can collect payment');
// Cancelling a lesson shrinks the fundable count, so it must respect the same payment window.
$caught = null;
try { $cancelIntent(); } catch (\InvalidArgumentException $error) { $caught = $error; }
dzn_dt_assert($caught !== null && $caught->getMessage() === 'direct_term_checkout_open', 'lesson cancellation must be refused while checkout can collect payment');
// Completed-but-unsettled window: reconciliation marks the session completed before settlement lands;
// the guard must still refuse release until funding is secured.
$sessions->close((int) $openSession->id, 'completed', 'provider_payment_confirmed', $now);
$caught = null;
try { $releaseIntent(); } catch (\InvalidArgumentException $error) { $caught = $error; }
dzn_dt_assert($caught !== null && $caught->getMessage() === 'direct_term_checkout_open', 'schedule release must be refused while the session is completed but unsettled');
// Cancelling a lesson in the same completed-but-unsettled window must be refused too: dropping the
// lesson now would shrink the fundable count after payment was already confirmed.
$caught = null;
try { $cancelIntent(); } catch (\InvalidArgumentException $error) { $caught = $error; }
dzn_dt_assert($caught !== null && $caught->getMessage() === 'direct_term_checkout_open', 'lesson cancellation must be refused while the session is completed but unsettled');
// A paid completion awaiting settlement must not mint a second Stripe session for the same obligation.
wp_set_current_user($studentPrincipal);
$caught = null;
try { (new StudentCheckoutInitiationService(checkout: $fakeCheckout))->initiate(array('obligation_uid' => $obligationUid)); }
catch (\InvalidArgumentException $error) { $caught = $error; }
wp_set_current_user($actor);
dzn_dt_assert($caught !== null && $caught->getMessage() === 'checkout_payment_awaiting_settlement', 'checkout must refuse a second session while a paid completion awaits settlement');
dzn_dt_assert($fakeCheckout->calls === 1, 'the provider must be called exactly once for the obligation');

// F. Settlement -> capacity claim -> funding -> recurring enrolment. The checkout session was
// driven through the real checkout service with a simulated provider completion (scenario E); here
// the provider evidence settles the obligation, the settlement hook enqueues an activation job, and
// the worker establishes the direct claim, binds funding and creates the recurring enrolment.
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
// An accepted offer must not emit another payment link during the settled-but-unfunded window.
$acceptedAuditBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}platform_audit_events");
$acceptedMailBefore = count($capturedMail);
$caught = null;
try { (new DirectTermContinuationService())->sendPaymentLink($firstTermId, $actor, array('plan_kind' => 'full', 'note' => 'runtime accepted resend', 'request_key' => dzn_dt_key('accepted-resend'))); }
catch (\InvalidArgumentException $error) { $caught = $error; }
dzn_dt_assert($caught !== null && $caught->getMessage() === 'direct_term_payment_already_accepted', 'resending an accepted direct-Term payment link must be refused');
dzn_dt_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}platform_audit_events") === $acceptedAuditBefore && count($capturedMail) === $acceptedMailBefore, 'an accepted-offer resend refusal must not add audit rows or send email');
// Settled-before-worker window: settlement marks the offer accepted but the funding plan and claim do
// not exist until the worker runs; a release in that window must still be refused so a charged
// student cannot lose a lesson before funding is secured.
$caught = null;
try { $releaseIntent(); } catch (\InvalidArgumentException $error) { $caught = $error; }
dzn_dt_assert($caught !== null && $caught->getMessage() === 'direct_term_checkout_open', 'schedule release must be refused while settled but not yet funded');
$caught = null;
try { $cancelIntent(); } catch (\InvalidArgumentException $error) { $caught = $error; }
dzn_dt_assert($caught !== null && $caught->getMessage() === 'direct_term_checkout_open', 'lesson cancellation must be refused while settled but not yet funded');
// Simulate the production failure state: without the provisioned automation actor the worker
// records a controlled failure. The operator retry command must report without writing by default,
// then requeue and execute the one job after the actor is restored through the existing worker.
$actorOption = (int) get_option(DirectTermSystemActor::USER_OPTION, 0);
dzn_dt_assert($actorOption > 0, 'the provisioned automation actor option is required before the failure simulation');
update_option(DirectTermSystemActor::USER_OPTION, 0, false);
DirectTermActivationWorker::run();
$failedJob = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}direct_term_activation_jobs WHERE id=%d", $jobId));
dzn_dt_assert($failedJob !== null && (string) $failedJob->state === 'failed' && (string) $failedJob->last_error_code === 'direct_term_automation_unconfigured' && (int) $failedJob->attempt_count === 1, 'an unconfigured actor must leave the job failed with the controlled error code and attempt evidence');

// CM-20261228-06: a real non-actor WordPress account in the actor option must fail validation as
// unconfigured and must not reach requeue or mutate the failed job's attempt/error evidence.
$invalidActor = $studentPrincipal > 0 ? $studentPrincipal : $actor;
dzn_dt_assert($invalidActor !== $actorOption, 'a distinct invalid actor fixture is required');
update_option(DirectTermSystemActor::USER_OPTION, $invalidActor, false);
dzn_dt_assert(!DirectTermSystemActor::isConfigured(), 'a non-actor account in the actor option must not report configured');
$actorRefusal = null;
try { DirectTermSystemActor::ensure(); } catch (\Throwable $error) { $actorRefusal = $error; }
dzn_dt_assert($actorRefusal !== null && in_array($actorRefusal->getMessage(), array('direct_term_automation_actor_unverified', 'direct_term_automation_actor_invalid', 'direct_term_automation_actor_role_invalid'), true), 'an invalid actor must fail closed with a controlled reason');
$unchangedJob = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}direct_term_activation_jobs WHERE id=%d", $jobId));
dzn_dt_assert($unchangedJob !== null && (string) $unchangedJob->state === 'failed' && (int) $unchangedJob->attempt_count === 1 && (string) $unchangedJob->last_error_code === 'direct_term_automation_unconfigured', 'invalid actor validation must not alter the failed job evidence');

// A competing worker lease must also prevent requeue from resetting a claimed job.
$repository = new DirectTermActivationRepository();
$leaseDigest = hash('sha256', 'competing-worker-claim-' . $suffix);
$nowLease = gmdate('Y-m-d H:i:s');
dzn_dt_assert($wpdb->update($p . 'direct_term_activation_jobs', array('state' => 'running', 'lease_token_digest' => $leaseDigest, 'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + 600), 'updated_at' => $nowLease), array('id' => $jobId)) === 1, 'competing lease fixture update failed');
$auditBeforeRequeue = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='direct_term_activation_job' AND aggregate_id={$jobId} AND event_type='direct_term.activation_requeued'");
dzn_dt_assert($repository->requeueJob($jobId, $nowLease, $actor) === false, 'requeue must refuse a job currently leased by a competing worker');
$claimedJob = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}direct_term_activation_jobs WHERE id=%d", $jobId));
dzn_dt_assert($claimedJob !== null && (string) $claimedJob->state === 'running' && (string) $claimedJob->lease_token_digest === $leaseDigest && (int) $claimedJob->attempt_count === 1 && (string) $claimedJob->last_error_code === 'direct_term_automation_unconfigured', 'competing worker claim must keep the lease and failure evidence intact');
dzn_dt_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='direct_term_activation_job' AND aggregate_id={$jobId} AND event_type='direct_term.activation_requeued'") === $auditBeforeRequeue, 'refused requeue must not record a requeue audit event');
dzn_dt_assert($wpdb->update($p . 'direct_term_activation_jobs', array('state' => 'failed', 'lease_token_digest' => null, 'lease_expires_at' => null, 'attempt_count' => 1, 'last_error_code' => 'direct_term_automation_unconfigured', 'last_error_detail' => 'direct_term_automation_unconfigured', 'next_attempt_at' => null, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => $jobId)) === 1, 'failed job fixture restore failed');

update_option(DirectTermSystemActor::USER_OPTION, $actorOption, false);
wp_set_current_user($actor);
$retryCommand = new \Delnavazan\Platform\Admin\Cli\DirectTermCommand();
$retryCommand->retry_job(array((string) $jobId), array());
$stillFailed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}direct_term_activation_jobs WHERE id=%d", $jobId));
dzn_dt_assert($stillFailed !== null && (string) $stillFailed->state === 'failed' && (int) $stillFailed->attempt_count === 1, 'report mode must not requeue or execute the failed job');
$retryCommand->retry_job(array((string) $jobId), array('confirm' => \Delnavazan\Platform\Admin\Cli\DirectTermCommand::RETRY_CONFIRM));
$completedJob = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}direct_term_activation_jobs WHERE id=%d", $jobId));
dzn_dt_assert($completedJob !== null && (string) $completedJob->state === 'completed' && (int) $completedJob->attempt_count === 1, 'confirmed retry-job must requeue and execute the failed activation to completion');
$requeueAudit = $wpdb->get_row($wpdb->prepare("SELECT safe_detail,actor_type,actor_id FROM {$p}platform_audit_events WHERE aggregate_type='direct_term_activation_job' AND aggregate_id=%d AND event_type='direct_term.activation_requeued' ORDER BY id DESC LIMIT 1", $jobId));
dzn_dt_assert($requeueAudit !== null && str_contains((string) $requeueAudit->safe_detail, 'previous_state=failed;previous_attempts=1;previous_error_code=direct_term_automation_unconfigured') && (string) $requeueAudit->actor_type === 'user' && (int) $requeueAudit->actor_id === $actor, 'confirmed requeue must preserve the prior failure/attempt evidence in one audit event');
$retryCommand->retry_job(array((string) $jobId), array('confirm' => \Delnavazan\Platform\Admin\Cli\DirectTermCommand::RETRY_CONFIRM));
$completedAgain = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}direct_term_activation_jobs WHERE id=%d", $jobId));
dzn_dt_assert($completedAgain !== null && (string) $completedAgain->state === 'completed' && (int) $completedAgain->attempt_count === 1, 'retrying a completed job must be an idempotent no-op');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_capacity_claims WHERE entitlement_id=%d AND source_kind='direct_term'", $entitlementId)) > 0, 'a direct capacity claim must be established');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_term_funding_plans WHERE entitlement_id=%d", $entitlementId)) > 0, 'the funding plan must bind to the existing Term');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}recurring_enrolments WHERE enrolment_id=%d", $firstEnrolmentId)) > 0, 'a recurring enrolment must be established');

// Replay settlement with the SAME key: converge on the same purchase without a second entitlement,
// funding plan or recurring enrolment.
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
// already satisfied (bound to the scheduled lessons), so no claim release is needed. Model elapsed,
// delivered lessons by completing the 12 lessons and backdating their schedule history (so no future
// schedule remains and close() is not blocked), then close the Term. We must NOT release the
// schedules — release reopens the satisfied claim intervals to protected and blocks closure.
$claimId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_capacity_claims WHERE entitlement_id=%d AND source_kind='direct_term'", $entitlementId));
dzn_dt_assert($claimId > 0, 'the first Term must own a direct capacity claim');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_capacity_claim_intervals WHERE claim_id=%d AND state='protected'", $claimId)) === 0, 'the direct claim intervals must be satisfied, not protected, so close() is not blocked');
$firstLessons = $wpdb->get_results($wpdb->prepare("SELECT id FROM {$p}lessons WHERE term_id=%d ORDER BY canonical_sequence ASC", $firstTermId));
dzn_dt_assert(count($firstLessons) === 12, 'the first Term must own 12 lessons to complete');
// Backdate the schedule history FIRST so the lesson transition (complete) and Term close() no longer
// see a future schedule (CanonicalLessonAuthorityRepository::transition refuses complete/cancel on any
// lesson whose applicable schedule version is still in the future). The versions are kept (history
// intact), so the satisfied claim intervals are untouched. DATE_SUB shifts starts/ends/occupied and
// local_wall_date by the SAME 120 days, preserving the immutable interval self-consistency
// (ends = starts + duration, occupied = ends + buffer, starts = wall-clock in UTC) that
// CanonicalLessonScheduleValidator::interval() enforces.
$wpdb->query($wpdb->prepare(
    "UPDATE {$p}canonical_lesson_schedule_versions SET starts_at_utc=DATE_SUB(starts_at_utc, INTERVAL 120 DAY), ends_at_utc=DATE_SUB(ends_at_utc, INTERVAL 120 DAY), occupied_ends_at_utc=DATE_SUB(occupied_ends_at_utc, INTERVAL 120 DAY), local_wall_date=DATE_SUB(local_wall_date, INTERVAL 120 DAY) WHERE term_id=%d",
    $firstTermId
));
dzn_dt_assert(
    (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE term_id=%d AND starts_at_utc > %s", $firstTermId, gmdate('Y-m-d H:i:s'))) === 0,
    'backdating schedule history must leave no future schedule for close()'
);
foreach ($firstLessons as $lessonRow) {
    (new CanonicalLessonAuthorityService())->complete((int) $lessonRow->id, 'authorised', dzn_dt_evidence('runtime-successor-completion'), dzn_dt_key('complete-lesson'));
}
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_capacity_claim_intervals WHERE claim_id=%d AND state='protected'", $claimId)) === 0, 'backdating schedule history must not reopen the satisfied claim intervals');
(new CanonicalTermAuthorityService())->close($firstTermId, 'current', dzn_dt_evidence('runtime-successor-completion'), dzn_dt_key('close-first'));
// A genuinely later successor start (well past the first Term's +14-day anchor).
$successorInput = $provisionInput;
$successorInput['first_local_wall_date'] = gmdate('Y-m-d', time() + 100 * 86400);
$second = (new DirectTermProvisioningService())->provision($successorInput, dzn_dt_key('provision-2'));
$secondTermId = (int) $second['term_id'];
dzn_dt_assert($secondTermId > 0 && $secondTermId !== $firstTermId, 'the successor Term must be a distinct row');
dzn_dt_assert((int) $second['session_count'] === 12, 'the successor Term must schedule 12 sessions');
dzn_dt_assert((int) $second['pattern_id'] === $firstPatternId, 'the successor Term must reuse the existing recurring pattern');
$secondVersions = $schedules->applicableVersionsForTerm($secondTermId);
dzn_dt_assert(count($secondVersions) === 12, 'the successor Term must own its own 12 schedule versions');
$secondSorted = $secondVersions;
usort($secondSorted, static fn($a, $b) => strcmp((string) $a->starts_at_utc, (string) $b->starts_at_utc));
for ($i = 1; $i < count($secondSorted); $i++) {
    $gap = strtotime((string) $secondSorted[$i]->starts_at_utc) - strtotime((string) $secondSorted[$i - 1]->starts_at_utc);
    dzn_dt_assert($gap === 604800, 'the successor lessons must keep the weekly cadence (7 days between consecutive sessions)');
}
$secondLesson7Start = null;
foreach ($secondSorted as $scheduleVersion) {
    if ((int) $scheduleVersion->canonical_sequence === 7) {
        $secondLesson7Start = (string) $scheduleVersion->starts_at_utc;
        break;
    }
}
dzn_dt_assert($secondLesson7Start !== null, 'the successor Term must have an applicable Lesson 7');
$secondTwoKey = dzn_dt_key('successor-two');
$sentTwo = (new DirectTermContinuationService())->sendPaymentLink($secondTermId, $actor, array('plan_kind' => 'two_instalments', 'note' => 'runtime successor two', 'request_key' => $secondTwoKey));
$twoOfferId = (int) $sentTwo['offer_id'];
dzn_dt_assert($twoOfferId > 0 && ($sentTwo['plan_kind'] ?? '') === 'two_instalments', 'the successor Term must accept its own two-instalment payment link');
$twoOffer = $authority->offerByUid((string) $sentTwo['offer_uid'], false);
$twoObligations = $authority->obligationsForOffer($twoOfferId);
$twoSecond = null;
foreach ($twoObligations as $twoObligation) {
    if ((int) $twoObligation->obligation_sequence === 2) $twoSecond = $twoObligation;
}
dzn_dt_assert($twoSecond !== null && (string) $twoSecond->due_at !== '', 'the successor two-instalment offer must carry a second due date');
dzn_dt_assert(strtotime((string) $twoSecond->due_at . ' UTC') === strtotime($secondLesson7Start . ' UTC') - 604800, 'successor second-instalment due date must be exactly 168h before the successor Term Lesson 7');
$twoOfferPolicyVersion = (int) $wpdb->get_var($wpdb->prepare("SELECT policy_version FROM {$p}commercial_offer_policies WHERE offer_id=%d AND policy_key='INSTALMENT_DUE_DATE_POLICY' LIMIT 1", $twoOfferId));
dzn_dt_assert($twoOfferPolicyVersion === $instalmentPolicyVersion, 'the successor offer must freeze the active policy version');
// A legacy notice for another Term whose Term id numerically equals this Term's previous offer id
// must not be expired by offer-scoped supersession under the separate direct_term_offer namespace.
$legacyCollisionId = PortalNotificationRecorder::student($studentId, 'direct_term.payment_link.student', 'direct_term', $twoOfferId, array('term_reference' => 'OTHER-LEGACY', 'amount' => '1.00', 'portal_url' => 'https://example.test/student-portal/'), 'https://example.test/student-portal/', true);
dzn_dt_assert($legacyCollisionId !== null, 'cross-Term legacy namespace fixture must persist');
$wpdb->query("DROP TRIGGER IF EXISTS dzn_dt_fail_supersede");
$wpdb->query("CREATE TRIGGER dzn_dt_fail_supersede BEFORE UPDATE ON {$p}portal_notifications FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected_supersede_failure'");
$sent2 = (new DirectTermContinuationService())->sendPaymentLink($secondTermId, $actor, array('plan_kind' => 'full', 'note' => 'runtime successor send', 'request_key' => dzn_dt_key('successor-full')));
$wpdb->query("DROP TRIGGER IF EXISTS dzn_dt_fail_supersede");
dzn_dt_assert(!empty($sent2['offer_uid']) && (int) $sent2['offer_id'] > 0, 'the successor Term must accept its own payment link');
dzn_dt_assert(($sent2['delivery']['portal']['state'] ?? '') === 'generated' && ($sent2['delivery']['portal']['supersede_state'] ?? '') === 'failed' && ($sent2['delivery']['state'] ?? '') === 'partial', 'a failed supersede must keep the new notice recorded but surface partial/supersede_state=failed');
dzn_dt_assert(str_contains(DirectTermPaymentLinkDeliveryService::operatorSummary($sent2['delivery']), 'earlier notices could not be superseded'), 'operator summary must disclose a failed supersede instead of claiming a clean portal state');
dzn_dt_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}portal_notifications WHERE event_key='direct_term.payment_link.student' AND audience='student' AND recipient_id=%d AND source_kind='direct_term_offer' AND source_id=%d AND (expires_at IS NULL OR expires_at>%s)", $studentId, (int) $sent2['offer_id'], gmdate('Y-m-d H:i:s'))) === 1, 'the current offer notice must remain generated even when supersede fails');
$legacyCollision = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}portal_notifications WHERE id=%d", (int) $legacyCollisionId));
dzn_dt_assert($legacyCollision !== null && ($legacyCollision->expires_at === null || (string) $legacyCollision->expires_at > gmdate('Y-m-d H:i:s')), 'another Term legacy notice colliding with an offer id must remain active');
// Retire the prior notice through the canonical recorder so downstream assertions reflect the
// successful-supersede state; the failed-supersede delivery/audit state remains captured above.
PortalNotificationRecorder::expireStudentEventSources('direct_term.payment_link.student',$studentId,'direct_term_offer',array($twoOfferId));
$secondOfferId = (int) $sent2['offer_id'];
dzn_dt_assert($secondOfferId !== $twoOfferId, 'the plan switch must create the successor full offer');
$twoNotice = $wpdb->get_row($wpdb->prepare("SELECT id,expires_at FROM {$p}portal_notifications WHERE event_key='direct_term.payment_link.student' AND audience='student' AND recipient_id=%d AND source_kind='direct_term_offer' AND source_id=%d", $studentId, $twoOfferId));
dzn_dt_assert($twoNotice === null || (string) $twoNotice->expires_at <= gmdate('Y-m-d H:i:s'), 'the superseded two-instalment portal notice must be expired/hidden');
$currentNoticeRows = $wpdb->get_results($wpdb->prepare("SELECT id FROM {$p}portal_notifications WHERE event_key='direct_term.payment_link.student' AND audience='student' AND recipient_id=%d AND source_kind='direct_term_offer' AND source_id=%d AND (expires_at IS NULL OR expires_at>%s)", $studentId, $secondOfferId, gmdate('Y-m-d H:i:s')));
dzn_dt_assert(count($currentNoticeRows) === 1, 'the current full-plan offer must own one active portal notice');
$secondTermRow = $authority->term($secondTermId, false);
$studentWpUser = (int) $wpdb->get_var($wpdb->prepare("SELECT wordpress_user_id FROM {$p}student_principal_links WHERE student_id=%d AND status='active' AND active_slot=1 ORDER BY id DESC LIMIT 1", $studentId));
dzn_dt_assert($studentWpUser > 0, 'the Student portal principal must resolve for refresh verification');
$currentNoticeId = (int) $currentNoticeRows[0]->id;
$wpdb->update($p . 'portal_notifications', array('wp_user_id' => 999999, 'button_parts' => '["stale"]'), array('id' => $currentNoticeId));
$refreshedId = (new \Delnavazan\Platform\Portals\PortalNotificationInbox())->record('direct_term.payment_link.student', 'student', $studentId, 'direct_term_offer', $secondOfferId, array('term_reference' => (string) $secondTermRow->reference_code, 'amount' => '1.00', 'portal_url' => 'https://example.test/student-portal/'), 'https://example.test/student-portal/', true);
$refreshedNotice = $wpdb->get_row($wpdb->prepare("SELECT wp_user_id,button_parts FROM {$p}portal_notifications WHERE id=%d", $currentNoticeId));
dzn_dt_assert($refreshedId === $currentNoticeId && $refreshedNotice !== null && (int) $refreshedNotice->wp_user_id === $studentWpUser, 'refreshing a portal notice must rebind it to the current resolved WordPress recipient');
dzn_dt_assert($refreshedNotice->button_parts !== '["stale"]', 'refreshing a portal notice must clear or replace stale button parts');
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

// H. A cancelled lesson must not count toward the 12 sessions being sold. Checkout and the capacity
// claim both read applicableVersionsForTerm as their fundable-session source of truth; a cancelled
// lesson must drop out so a 12-session offer can never sell a session that was cancelled.
$beforeCancel = count($schedules->applicableVersionsForTerm($secondTermId));
$cancelLessonId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}lessons WHERE term_id=%d ORDER BY canonical_sequence ASC LIMIT 1", $secondTermId));
dzn_dt_assert($cancelLessonId > 0, 'the successor must own a lesson to cancel');
// The successor lesson is still future-scheduled, and CanonicalLessonAuthorityRepository::transition
// refuses a cancel on any lesson whose applicable schedule version is still in the future. Backdate
// that one applicable version to the past so the cancel succeeds; the lesson lifecycle (authorised ->
// cancelled) is what drops it out of the fundable count, not the schedule.
$cancelVersionId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d AND applicable_slot=1 ORDER BY id DESC LIMIT 1", $cancelLessonId));
$wpdb->query($wpdb->prepare(
    "UPDATE {$p}canonical_lesson_schedule_versions SET starts_at_utc=DATE_SUB(starts_at_utc, INTERVAL 130 DAY), ends_at_utc=DATE_SUB(ends_at_utc, INTERVAL 130 DAY), occupied_ends_at_utc=DATE_SUB(occupied_ends_at_utc, INTERVAL 130 DAY), local_wall_date=DATE_SUB(local_wall_date, INTERVAL 130 DAY) WHERE id=%d",
    $cancelVersionId
));
(new CanonicalLessonAuthorityService())->cancel($cancelLessonId, 'authorised', dzn_dt_evidence('runtime-cancel'), dzn_dt_key('cancel-lesson'));
$afterCancel = count($schedules->applicableVersionsForTerm($secondTermId));
dzn_dt_assert($beforeCancel === 12 && $afterCancel === 11, 'a cancelled lesson must drop out of the fundable session count');

// A new-kind offer notice whose source id equals another Term id must survive legacy Term-id
// supersession: the two namespaces are independent even when numeric ids coincide.
$namespaceTermId = 777777;
$namespaceOfferId = 888888;
$namespaceOfferNoticeId = PortalNotificationRecorder::student($studentId, 'direct_term.payment_link.student', 'direct_term_offer', $namespaceTermId, array('term_reference' => 'OTHER-OFFER', 'amount' => '1.00', 'portal_url' => 'https://example.test/student-portal/'), 'https://example.test/student-portal/', true);
$sameTermLegacyId = PortalNotificationRecorder::student($studentId, 'direct_term.payment_link.student', 'direct_term', $namespaceTermId, array('term_reference' => 'SAME-LEGACY', 'amount' => '1.00', 'portal_url' => 'https://example.test/student-portal/'), 'https://example.test/student-portal/', true);
dzn_dt_assert($namespaceOfferNoticeId !== null && $sameTermLegacyId !== null, 'namespace and same-Term legacy fixture must persist');
$priorOfferSource = $authority->offerByUid((string) $sent2['offer_uid'], false);
$priorOfferSyntheticId = 888887;
$priorOfferInserted = $wpdb->insert($p . 'commercial_offers', array(
    'id' => $priorOfferSyntheticId, 'uid' => '01' . strtoupper(bin2hex(random_bytes(12))), 'reference_code' => null,
    'beneficiary_student_id' => (int) $priorOfferSource->beneficiary_student_id, 'authority_basis' => (string) $priorOfferSource->authority_basis,
    'source_kind' => (string) $priorOfferSource->source_kind, 'continuation_case_id' => (int) $priorOfferSource->continuation_case_id,
    'intro_lesson_id' => (int) $priorOfferSource->intro_lesson_id, 'student_id' => (int) $priorOfferSource->student_id,
    'teacher_id' => (int) $priorOfferSource->teacher_id, 'course_id' => (int) $priorOfferSource->course_id,
    'product_id' => (int) $priorOfferSource->product_id, 'course_price_id' => (int) $priorOfferSource->course_price_id,
    'region_code' => (string) $priorOfferSource->region_code, 'currency' => (string) $priorOfferSource->currency,
    'base_amount_minor' => (int) $priorOfferSource->base_amount_minor, 'discount_total_minor' => (int) $priorOfferSource->discount_total_minor,
    'amount_due_minor' => (int) $priorOfferSource->amount_due_minor, 'plan_kind' => (string) $priorOfferSource->plan_kind,
    'committed_sessions' => (int) $priorOfferSource->committed_sessions, 'calculation_version' => (string) $priorOfferSource->calculation_version,
    'evidence_channel' => (string) $priorOfferSource->evidence_channel, 'evidence_reference_digest' => (string) $priorOfferSource->evidence_reference_digest,
    'evidence_at' => (string) $priorOfferSource->evidence_at, 'issued_at' => (string) $priorOfferSource->issued_at,
    'state' => (string) $priorOfferSource->state, 'offer_version' => 1, 'anchor_term_id' => $namespaceTermId,
    'created_at' => $now, 'created_by' => (int) $priorOfferSource->created_by, 'updated_at' => $now, 'updated_by' => (int) $priorOfferSource->updated_by,
));
dzn_dt_assert($priorOfferInserted !== false, 'synthetic prior offer fixture for namespace isolation must persist');
$otherTermLegacyId = PortalNotificationRecorder::student($studentId, 'direct_term.payment_link.student', 'direct_term', $priorOfferSyntheticId, array('term_reference' => 'OTHER-LEGACY', 'amount' => '1.00', 'portal_url' => 'https://example.test/student-portal/'), 'https://example.test/student-portal/', true);
dzn_dt_assert($otherTermLegacyId !== null, 'other-Term legacy collision fixture must persist');
$namespaceDelivery = (new DirectTermPaymentLinkDeliveryService())->deliver($studentId, (object) array('id' => $namespaceTermId, 'reference_code' => 'DZN-TRM-NAMESPACE'), array('amount_due_minor' => 1000, 'currency' => 'AUD'), $namespaceOfferId, 'https://example.test/student-portal/', gmdate('Y-m-d H:i:s'), dzn_dt_key('namespace-separation'));
$namespaceOfferRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}portal_notifications WHERE id=%d", (int) $namespaceOfferNoticeId));
$sameTermLegacyRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}portal_notifications WHERE id=%d", (int) $sameTermLegacyId));
$otherTermLegacyRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}portal_notifications WHERE id=%d", (int) $otherTermLegacyId));
dzn_dt_assert(($namespaceDelivery['portal']['state'] ?? '') === 'generated' && ($namespaceDelivery['portal']['supersede_state'] ?? '') === 'superseded' && $namespaceOfferRow !== null && ($namespaceOfferRow->expires_at === null || (string) $namespaceOfferRow->expires_at > gmdate('Y-m-d H:i:s')), 'another Term new-kind notice colliding with a Term id must remain active');
dzn_dt_assert($sameTermLegacyRow !== null && (string) $sameTermLegacyRow->expires_at <= gmdate('Y-m-d H:i:s') && (int) ($namespaceDelivery['portal']['superseded'] ?? 0) >= 1, 'a same-Term legacy Term-id notice must be retired on successful delivery');
dzn_dt_assert($otherTermLegacyRow !== null && ($otherTermLegacyRow->expires_at === null || (string) $otherTermLegacyRow->expires_at > gmdate('Y-m-d H:i:s')), 'another Term legacy notice colliding with a prior offer id must remain active after successful supersession');

// Same numeric termId and offerId must still retire the legacy same-Term notice (separate namespaces).
$sameIdTerm = 777778;
$sameIdLegacyId = PortalNotificationRecorder::student($studentId, 'direct_term.payment_link.student', 'direct_term', $sameIdTerm, array('term_reference' => 'SAME-ID-LEGACY', 'amount' => '1.00', 'portal_url' => 'https://example.test/student-portal/'), 'https://example.test/student-portal/', true);
$sameIdDelivery = (new DirectTermPaymentLinkDeliveryService())->deliver($studentId, (object) array('id' => $sameIdTerm, 'reference_code' => 'DZN-TRM-SAMEID'), array('amount_due_minor' => 1000, 'currency' => 'AUD'), $sameIdTerm, 'https://example.test/student-portal/', gmdate('Y-m-d H:i:s'), dzn_dt_key('same-id'));
$sameIdLegacyRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}portal_notifications WHERE id=%d", (int) $sameIdLegacyId));
dzn_dt_assert($sameIdLegacyId !== null && ($sameIdDelivery['portal']['state'] ?? '') === 'generated' && $sameIdLegacyRow !== null && (string) $sameIdLegacyRow->expires_at <= gmdate('Y-m-d H:i:s'), 'a legacy notice must be retired even when termId equals offerId');

echo "Direct-term runtime: PASS\n";
