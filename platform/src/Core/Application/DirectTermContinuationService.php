<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\CommercialAuthorityRepository;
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

        $now = CommercialSupport::now();
        $keySeed = 'direct-term-' . $termId;
        $evidence = array(
            'evidence_channel' => 'staff_record',
            'evidence_reference' => 'direct-term:' . (string) $term->uid,
            'evidence_at' => $now,
        );

        // Converge the direct teacher assignment and recurring pattern (both idempotent when the
        // Term was already created through the direct authority).
        (new TeacherAssignmentService())->assignDirect($enrolmentId, $teacherId, $keySeed . '-assign');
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

        // Issue the direct offer + obligations; the Student then completes the payment-link checkout.
        $offer = (new CommercialOfferService())->issueDirect(
            array(
                'anchor_term_id' => $termId,
                'product_id' => $productId,
                'region_code' => $regionCode,
                'plan_kind' => $planKind,
                'evidence_channel' => $evidence['evidence_channel'],
                'evidence_reference' => $evidence['evidence_reference'],
                'evidence_at' => $evidence['evidence_at'],
            ),
            $keySeed . '-offer'
        );

        return array(
            'state' => 'checkout_pending',
            'message' => 'Payment link issued for direct term ' . (string) $term->reference_code,
            'offer_uid' => $offer['offer_uid'],
            'offer_id' => $offer['offer_id'],
            'term_id' => $termId,
            'enrolment_id' => $enrolmentId,
        );
    }
}
