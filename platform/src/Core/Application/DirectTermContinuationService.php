<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney;
use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonScheduleRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CommercialAuthorityRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;

/**
 * Operator-triggered direct-Term continuation.
 *
 * The direct-Term renewal is operator-initiated (user decision 1): an administrator sends the
 * payment link for an already-created canonical Term, without the booking → coordination → proposal
 * → final-acceptance → conversion → activation chain the paid-intro flow walks. The canonical
 * enrolment + term + schedules + teacher assignment + recurring pattern already exist (created via
 * the direct authority at term-creation time), so this service only has to converge those facts
 * idempotently and then issue the commercial offer that the Student pays.
 *
 * Every authority below is idempotent on a deterministic key derived from the Term identity, so a
 * re-click or a retried request converges instead of duplicating.
 */
final class DirectTermContinuationService {

    public function sendPaymentLink(int $termId, int $administratorUserId, array $input): array {
        CommercialSupport::requireCapability('dzn_issue_commercial_offers');
        CommercialSupport::requireCapability('dzn_manage_teacher_assignments');
        CommercialSupport::requireCapability('dzn_manage_commercial_capacity');
        if ($administratorUserId < 1 || $administratorUserId !== get_current_user_id()) {
            throw new \RuntimeException('Unauthorized');
        }
        $note = trim((string) ($input['note'] ?? ''));
        if ($note === '' || mb_strlen($note) > 1000) {
            throw new \InvalidArgumentException('A 1–1000 character note is required');
        }
        $planKind = (string) ($input['plan_kind'] ?? 'full');
        if (!in_array($planKind, CommercialRule::PLAN_KINDS, true)) {
            throw new \InvalidArgumentException('Controlled payment plan required');
        }
        $requestKey = trim((string) ($input['request_key'] ?? ''));
        if ($requestKey === '' || mb_strlen($requestKey) > 191) {
            throw new \InvalidArgumentException('direct_term_request_key_required');
        }

        $authority = new CommercialAuthorityRepository();

        $term = $authority->term($termId, false);
        if (!$term
            || (string) $term->record_model !== 'canonical_enrolment_term_v1'
            || $term->archived_at !== null
            || !in_array((string) $term->lifecycle_state, array('authorised', 'current'), true)) {
            throw new \InvalidArgumentException('canonical_source_term_required');
        }
        $enrolment = $authority->enrolment((int) $term->enrolment_id, false);
        if (!$enrolment || !CanonicalEnrolmentLifecycleValidator::isDirect($enrolment)) {
            throw new \InvalidArgumentException('direct_term_required');
        }
        $enrolmentId = (int) $enrolment->id;
        $studentId = (int) $enrolment->student_id;
        $teacherId = (int) $enrolment->teacher_id;
        $courseId = (int) $enrolment->course_id;

        // Exactly one active sellable product serves this Course; the direct flow has no booking
        // snapshot, so the product is resolved from the Course alone.
        $products = $authority->productsForCourse($courseId);
        $active = array_values(array_filter($products, static function ($p) {
            return $p->archived_at === null && (string) $p->status === 'active';
        }));
        if (count($active) !== 1) {
            throw new \InvalidArgumentException('commercial_product_unresolved');
        }
        $productId = (int) $active[0]->id;

        // Price region from the Student's stored country, falling back to the default region when no
        // administrator price exists for the mapped region. issueDirect's own resolvePrice still
        // enforces the final price exists (commercial_price_required).
        $country = (string) (new PostIntroRepository())->studentCountry($studentId);
        $regionCode = RegionalPricingRule::regionForCountry($country);
        if (!$authority->priceForRegion($productId, $regionCode, false)
            && $regionCode !== RegionalPricingRule::DEFAULT_REGION) {
            $regionCode = RegionalPricingRule::DEFAULT_REGION;
        }

        // Prove the Term is fundable before any checkout is offered: it must be the exact applicable
        // unfunded Term with all 12 canonical sessions scheduled for the correct Teacher. A partial
        // or already-funded Term refuses the payment link instead of taking money it cannot settle.
        $this->assertFundable($termId, (int) $term->applicable_slot, $teacherId, $enrolmentId);

        $now = CommercialSupport::now();
        // The assignment idempotency key must satisfy TeacherAssignmentIdempotency's 24–255 char
        // key contract for EVERY term, including low IDs (a `direct-term-<int>` key is ~20 chars and
        // would throw). The Term UID is a stable 26-char Crockford identifier, so the key is valid
        // for any Term ID and converges on a repeat send.
        $keySeed = 'direct-term-' . (string) $term->uid;
        $evidence = array(
            'evidence_channel' => 'staff_record',
            'evidence_reference' => 'direct-term:' . (string) $term->uid,
            'evidence_at' => $now,
        );

        // Converge the direct teacher assignment and recurring pattern (both idempotent when the
        // Term was already created through the direct authority).
        (new TeacherAssignmentService())->assignDirect($enrolmentId, $teacherId, $keySeed . '-assign');
        // Converge the recurring pattern idempotently. A successor Term on the same Enrolment shares
        // the already-active weekly pattern (anchored to the first Term); re-establishing it would
        // throw commercial_pattern_exists. Only a missing pattern is established here.
        $capacityRepository = new CommercialCapacityRepository();
        $patternRow = $capacityRepository->patternForAnchorTerm($termId);
        if (!$patternRow) {
            $patternRow = $capacityRepository->activePatternFor($studentId, $courseId, false);
        }
        if (!$patternRow) {
            (new CommercialPatternService())->establishDirect(
                array(
                    'anchor_term_id' => $termId,
                    'course_id' => $courseId,
                    'evidence_channel' => $evidence['evidence_channel'],
                    'evidence_reference' => $evidence['evidence_reference'],
                    'evidence_at' => $evidence['evidence_at'],
                ),
                $keySeed . '-pattern'
            );
            $patternRow = $capacityRepository->patternForAnchorTerm($termId);
            if (!$patternRow) {
                $patternRow = $capacityRepository->activePatternFor($studentId, $courseId, false);
            }
        }

        // The two-instalment deadline is one week before THIS canonical Term's own Lesson 7.
        // A successor Term reuses the first-Term pattern anchor, so pattern-relative send-time
        // derivation would put its deadline months early. Read the Term's authoritative schedule.
        $instalmentDueAt = null;
        $instalmentPolicyVersion = null;
        if ($planKind === 'two_instalments') {
            $deadline = (new InstalmentDeadlinePolicy())->forTerm($termId, $now);
            if (!empty($deadline['configured'])) {
                $instalmentDueAt = (string) $deadline['due_at'];
                $instalmentPolicyVersion = (int) $deadline['policy_version'];
            }
        }

        // Converge the offer on the requested plan. A repeat send with the same plan reuses the
        // live offer; a different plan supersedes an unpaid issued offer through the canonical
        // change-plan authority (never a second parallel offer on the same Term). A Term that has
        // never had an offer keeps the original deterministic issue key.
        $commercial = new CommercialOfferService();
        $existingOffers = $authority->offersForTerm($termId);
        $liveOffer = null;
        foreach ($existingOffers as $candidate) {
            if (in_array((string) $candidate->state, array('issued', 'accepted'), true)) {
                $liveOffer = $candidate;
            }
        }
        if ($liveOffer !== null) {
            if ((string) $liveOffer->state === 'accepted') {
                throw new \InvalidArgumentException('direct_term_payment_already_accepted');
            }
            if ((string) $liveOffer->plan_kind !== $planKind) {
                if ((string) $liveOffer->state !== 'issued') {
                    throw new \InvalidArgumentException('plan_change_unavailable');
                }
                $offer = $commercial->changePlan(
                    (int) $liveOffer->id,
                    $planKind,
                    $studentId,
                    $instalmentDueAt,
                    $instalmentPolicyVersion
                );
            } else {
                $offer = array(
                    'offer_uid' => (string) $liveOffer->uid,
                    'offer_id' => (int) $liveOffer->id,
                    'amount_due_minor' => (int) $liveOffer->amount_due_minor,
                    'currency' => (string) $liveOffer->currency,
                    'plan_kind' => (string) $liveOffer->plan_kind,
                    'state' => (string) $liveOffer->state,
                );
            }
        } else {
            $offerKey = $existingOffers === array()
                ? $keySeed . '-offer'
                : $keySeed . '-offer-' . count($existingOffers);
            $offer = $commercial->issueDirect(
                array(
                    'anchor_term_id' => $termId,
                    'product_id' => $productId,
                    'region_code' => $regionCode,
                    'plan_kind' => $planKind,
                    'instalment_due_at' => $instalmentDueAt,
                    'instalment_due_date_policy_version' => $instalmentPolicyVersion,
                    'evidence_channel' => $evidence['evidence_channel'],
                    'evidence_reference' => $evidence['evidence_reference'],
                    'evidence_at' => $evidence['evidence_at'],
                ),
                $offerKey
            );
        }

        // Retain the operator's note as durable audit evidence, then deliver the payment link through
        // the approved portal + email channels; the Student completes payment via the existing
        // checkout flow (StudentCheckoutInitiationService). Each meaningful action has its own
        // request key so exact request retries replay while later sends/offers keep full audit.
        $this->recordPaymentLinkAudit($term, $enrolmentId, $offer, $note, $administratorUserId, $now, $requestKey);
        $delivery = $this->notifyStudent($studentId, $enrolmentId, $term, $offer, $now, $requestKey, $administratorUserId);

        return array(
            'state' => 'checkout_pending',
            'message' => 'Payment link issued for direct term ' . (string) $term->reference_code,
            'offer_uid' => $offer['offer_uid'],
            'offer_id' => $offer['offer_id'],
            'plan_kind' => (string) ($offer['plan_kind'] ?? $planKind),
            'term_id' => $termId,
            'enrolment_id' => $enrolmentId,
            'delivery' => $delivery,
        );
    }

    /**
     * Prove the Term can settle before a checkout is offered (finding 3): the Term must be the exact
     * applicable, unfunded Term carrying all 12 canonical sessions for the correct Teacher. Any gap
     * refuses the payment link with a controlled code.
     */
    private function assertFundable(int $termId, int $applicableSlot, int $teacherId, int $enrolmentId): void {
        if ($applicableSlot !== 1) {
            throw new \InvalidArgumentException('direct_term_not_fundable');
        }
        if ((new CommercialAuthorityRepository())->fundingPlanForTerm($termId) !== null) {
            throw new \InvalidArgumentException('direct_term_not_fundable');
        }
        // A historical import already recorded as paid is financial history: offering a payment link
        // for it would double-charge the Student. Refuse when the import audit shows a claimed payment.
        global $wpdb;
        $paidImport = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}dzn_platform_audit_events WHERE aggregate_type = 'enrolment' AND aggregate_id = %d AND event_type = 'enrolment.historical_import' AND safe_detail LIKE '%\"payment_claimed_paid\":true%' LIMIT 1",
            $enrolmentId
        ));
        if ($paidImport !== null) {
            throw new \InvalidArgumentException('direct_term_not_fundable');
        }
        $versions = (new CanonicalLessonScheduleRepository())->applicableVersionsForTerm($termId);
        if (count($versions) !== CanonicalTermAuthorityService::SESSION_ALLOCATION) {
            throw new \InvalidArgumentException('direct_term_sessions_incomplete');
        }
        $sequences = array();
        foreach ($versions as $version) {
            if ((int) $version->teacher_id !== $teacherId) {
                throw new \InvalidArgumentException('direct_term_teacher_mismatch');
            }
            $sequences[(int) $version->canonical_sequence] = true;
        }
        if (count($sequences) !== CanonicalTermAuthorityService::SESSION_ALLOCATION) {
            throw new \InvalidArgumentException('direct_term_sessions_incomplete');
        }
        for ($sequence = 1; $sequence <= CanonicalTermAuthorityService::SESSION_ALLOCATION; $sequence++) {
            if (!isset($sequences[$sequence])) {
                throw new \InvalidArgumentException('direct_term_sessions_incomplete');
            }
        }
    }

    /**
     * Write the operator's note as a durable audit event so a later read can always show who sent
     * which offer, plan and note. Exact request retries replay the recorded event; each new request
     * action has its own request key and appends a new immutable audit row.
     */
    private function recordPaymentLinkAudit(object $term, int $enrolmentId, array $offer, string $note, int $administratorUserId, string $now, string $requestKey): void {
        global $wpdb;
        $planKind = (string) ($offer['plan_kind'] ?? 'full');
        $digest = hash_hmac('sha256', 'direct-term-payment-link:' . (string) $term->uid . ':' . $planKind . ':' . $requestKey, wp_salt('dzn_platform_audit'));
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}dzn_platform_audit_events WHERE idempotency_key = %s LIMIT 1",
            $digest
        ));
        if ($existing !== null) {
            return;
        }
        $inserted = $wpdb->insert($wpdb->prefix . 'dzn_platform_audit_events', array(
            'aggregate_type' => 'enrolment',
            'aggregate_id' => $enrolmentId,
            'event_type' => 'direct_term.payment_link_sent',
            'actor_type' => 'administrator',
            'actor_id' => $administratorUserId,
            'reason_code' => 'direct_term_payment_link_sent',
            'safe_detail' => wp_json_encode(array(
                'term_id' => (int) $term->id,
                'offer_uid' => (string) ($offer['offer_uid'] ?? ''),
                'offer_id' => (int) ($offer['offer_id'] ?? 0),
                'plan_kind' => $planKind,
                'note' => $note,
            )),
            'idempotency_key' => $digest,
            'occurred_at' => $now,
        ));
        if ($inserted === false) {
            throw new \RuntimeException('direct_term_payment_link_audit_failed');
        }
    }

    /**
     * Deliver the payment-link notification through the approved portal + email channels and keep
     * exact-request idempotency. A delivery audit row holds the sanitized lifecycle result; a retry
     * with the same request key returns it without re-sending. A new action gets a new key.
     *
     * @return array<string,mixed>
     */
    private function notifyStudent(int $studentId, int $enrolmentId, object $term, array $offer, string $now, string $requestKey, int $administratorUserId): array {
        $deliveryDigest = hash_hmac(
            'sha256',
            'direct-term-payment-link-delivery:' . (string) $term->uid . ':' . (int) ($offer['offer_id'] ?? 0) . ':' . $requestKey,
            wp_salt('dzn_platform_audit')
        );
        $existing = $this->existingPaymentLinkDelivery($deliveryDigest);
        if ($existing !== null) {
            return $existing;
        }
        $portalUrl = function_exists('home_url') ? (string) home_url('/student-portal/') : '';
        $delivery = (new DirectTermPaymentLinkDeliveryService())->deliver(
            $studentId,
            $term,
            $offer,
            (int) ($offer['offer_id'] ?? 0),
            $portalUrl,
            $now,
            $requestKey
        );
        $inserted = $this->recordPaymentLinkDeliveryAudit($term, $enrolmentId, $offer, $delivery, $deliveryDigest, $administratorUserId, $now);
        if (!$inserted) {
            throw new \RuntimeException('direct_term_payment_link_delivery_audit_failed');
        }
        return $delivery;
    }

    /** @return array<string,mixed>|null */
    private function existingPaymentLinkDelivery(string $digest): ?array {
        global $wpdb;
        $detail = $wpdb->get_var($wpdb->prepare(
            "SELECT safe_detail FROM {$wpdb->prefix}dzn_platform_audit_events WHERE idempotency_key = %s AND event_type = 'direct_term.payment_link_delivery' LIMIT 1",
            $digest
        ));
        if ($detail === null) {
            return null;
        }
        $decoded = json_decode((string) $detail, true);
        if (!is_array($decoded) || !isset($decoded['delivery']) || !is_array($decoded['delivery'])) {
            throw new \RuntimeException('direct_term_payment_link_delivery_audit_failed');
        }
        return $decoded['delivery'];
    }

    /** @param array<string,mixed> $delivery */
    private function recordPaymentLinkDeliveryAudit(object $term, int $enrolmentId, array $offer, array $delivery, string $digest, int $administratorUserId, string $now): bool {
        global $wpdb;
        $safeDelivery = array(
            'state' => (string) ($delivery['state'] ?? 'failed'),
            'generated' => (array) ($delivery['generated'] ?? array()),
            'queued' => (array) ($delivery['queued'] ?? array()),
            'dispatched' => (array) ($delivery['dispatched'] ?? array()),
            'confirmed' => (array) ($delivery['confirmed'] ?? array()),
            'portal' => array(
                'state' => (string) ($delivery['portal']['state'] ?? 'failed'),
                'notification_id' => isset($delivery['portal']['notification_id']) ? (int) $delivery['portal']['notification_id'] : null,
            ),
            'email' => array(
                'state' => (string) ($delivery['email']['state'] ?? 'failed'),
                'handoff_accepted' => !empty($delivery['email']['handoff_accepted']),
                'provider' => (string) ($delivery['email']['provider'] ?? 'wordpress_mail'),
            ),
            'recorded' => !empty($delivery['recorded']),
        );
        $inserted = $wpdb->insert($wpdb->prefix . 'dzn_platform_audit_events', array(
            'aggregate_type' => 'enrolment',
            'aggregate_id' => $enrolmentId,
            'event_type' => 'direct_term.payment_link_delivery',
            'actor_type' => 'administrator',
            'actor_id' => $administratorUserId,
            'reason_code' => 'direct_term_payment_link_delivery',
            'safe_detail' => wp_json_encode(array(
                'term_id' => (int) $term->id,
                'offer_uid' => (string) ($offer['offer_uid'] ?? ''),
                'offer_id' => (int) ($offer['offer_id'] ?? 0),
                'plan_kind' => (string) ($offer['plan_kind'] ?? ''),
                'delivery' => $safeDelivery,
            )),
            'idempotency_key' => $digest,
            'occurred_at' => $now,
        ));
        return $inserted !== false;
    }
}
