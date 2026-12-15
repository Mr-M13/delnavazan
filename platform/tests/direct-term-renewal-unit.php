<?php
/**
 * Pure unit coverage for the direct (no-intro) Term renewal authority.
 *
 * No database. WordPress helpers are stubbed to a deterministic salt/encoder so the
 * idempotency digests are reproducible; the regional pricing resolver is pure static,
 * and the direct-source / activation-key contract is asserted at source level.
 */
namespace {
    if (!function_exists('wp_salt')) {
        function wp_salt(string $scheme = 'auth'): string { return 'dzn-unit-salt-' . $scheme; }
    }
    if (!function_exists('wp_json_encode')) {
        function wp_json_encode($data, int $options = 0): string { return json_encode($data, $options); }
    }
}

namespace {
    require_once dirname(__DIR__) . '/src/Core/Application/DirectEnrolmentIdempotency.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/Pricing/RegionalPricingRule.php';

    use Delnavazan\Platform\Core\Application\DirectEnrolmentIdempotency;
    use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingRule;

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

    // Key digest: deterministic, salted, 64 lowercase hex chars, input-sensitive.
    $key = 'direct-term-renewal-20261213';
    $assert(DirectEnrolmentIdempotency::keyDigest($key) === DirectEnrolmentIdempotency::keyDigest($key), 'The key digest must be deterministic.');
    $assert(preg_match('/^[0-9a-f]{64}$/D', DirectEnrolmentIdempotency::keyDigest($key)) === 1, 'The key digest must be a 64-char lowercase hex digest.');
    $assert(DirectEnrolmentIdempotency::keyDigest($key) !== DirectEnrolmentIdempotency::keyDigest($key . 'x'), 'A different key must produce a different digest.');
    $assert(DirectEnrolmentIdempotency::keyDigest($key) !== DirectEnrolmentIdempotency::keyDigest(substr($key, 0, -1) . 'z'), 'The digest must be input-sensitive.');

    // Key length guard: below 24 characters is rejected.
    try {
        DirectEnrolmentIdempotency::keyDigest('too-short');
        $assert(false, 'A key shorter than 24 characters must be rejected.');
    } catch (\InvalidArgumentException $e) {
        $assert(true, 'A key shorter than 24 characters must be rejected.');
    }

    // Payload digest: deterministic over (student, course, teacher, direct_source) + operation.
    $payload = DirectEnrolmentIdempotency::payloadDigest(7, 32, 11, 'operator_term_renewal');
    $assert($payload === DirectEnrolmentIdempotency::payloadDigest(7, 32, 11, 'operator_term_renewal'), 'The payload digest must be deterministic.');
    $assert($payload !== DirectEnrolmentIdempotency::payloadDigest(8, 32, 11, 'operator_term_renewal'), 'The payload digest must bind the student.');
    $assert($payload !== DirectEnrolmentIdempotency::payloadDigest(7, 33, 11, 'operator_term_renewal'), 'The payload digest must bind the course.');
    $assert($payload !== DirectEnrolmentIdempotency::payloadDigest(7, 32, 12, 'operator_term_renewal'), 'The payload digest must bind the teacher.');
    $assert($payload !== DirectEnrolmentIdempotency::payloadDigest(7, 32, 11, 'operator_term_renewal2'), 'The payload digest must bind the direct source.');

    // Region resolution: country → region, with the documented USD default fallback.
    $assert(RegionalPricingRule::regionForCountry('DE') === 'EU', 'A euro-area country must resolve to EU.');
    $assert(RegionalPricingRule::regionForCountry('us') === 'US', 'A lowercase country must be normalised before mapping.');
    $assert(RegionalPricingRule::regionForCountry('IR') === RegionalPricingRule::DEFAULT_REGION, 'An unmapped country must fall back to the default price region.');
    $assert(RegionalPricingRule::DEFAULT_REGION === 'US', 'The default price region must be US.');
    $assert(RegionalPricingRule::supportsCountry('GB') === true, 'A mapped country must be reported as supported.');
    $assert(RegionalPricingRule::supportsCountry('IR') === false, 'An unmapped country must be reported as unsupported.');

    // Direct-source marker + deterministic activation-key contract (source-level).
    $service = file_get_contents(dirname(__DIR__) . '/src/Core/Application/DirectEnrolmentService.php');
    $assert(str_contains($service, "'dzn_create_direct_enrolments'"), 'The direct enrolment authority capability must be declared.');
    $assert(str_contains($service, "'operator_term_renewal'"), 'The direct enrolment source must be operator_term_renewal.');
    $activation = file_get_contents(dirname(__DIR__) . '/src/Core/Application/DirectTermActivationService.php');
    $assert(str_contains($activation, "'direct-term-'"), 'The activation key must derive from the direct term identity.');
    $assert(str_contains($activation, "':claim'") && str_contains($activation, "':bind'") && str_contains($activation, "':recurring'"), 'The activation key must namespace the claim, bind and recurring steps so retries converge.');

    // Provisioning converges on a stable seed derived from the Term UID, never the numeric ID, so the
    // 24-char idempotency-key contract holds for every Term (including low IDs) and a retry reuses the
    // same keys (finding 2 + 3).
    $provision = file_get_contents(dirname(__DIR__) . '/src/Core/Application/DirectTermProvisioningService.php');
    $assert(str_contains($provision, "'direct-term-'") && str_contains($provision, '->uid'), 'The provisioning seed must derive from the Term UID (stable, ≥24 chars) for every Term.');

    // --- Commitment-validator runtime harness (third-review P1: exact-count must not break the
    //     flexible post-intro path). Drive the REAL validator classes with synthetic aggregates. ---
    require_once dirname(__DIR__) . '/src/Core/Application/CommercialRule.php';
    require_once dirname(__DIR__) . '/src/Core/Application/CommercialValidator.php';
    require_once dirname(__DIR__) . '/src/Core/Application/CommercialCommitmentValidator.php';

    $commitmentValidator = 'Delnavazan\\Platform\\Core\\Application\\CommercialCommitmentValidator';

    $entitlement = (object) array('id' => 40, 'state' => 'issued');
    $purchase = (object) array('id' => 30, 'beneficiary_student_id' => 7);
    $offer = (object) array(
        'beneficiary_student_id' => 7,
        'teacher_id' => 11,
        'course_id' => 32,
        'committed_sessions' => 12,
        'reservation_id' => 5,
    );

    $makeIntervals = static function (int $count, int $teacherId, int $committed): array {
        $out = array();
        for ($i = 1; $i <= $count; $i++) {
            $out[] = (object) array(
                'interval_sequence' => $i,
                'teacher_id' => $teacherId,
                'expected_session' => min($i, $committed),
                'starts_at_utc' => '2026-12-14 10:00:00',
                'ends_at_utc' => '2026-12-14 10:30:00',
                'occupied_ends_at_utc' => '2026-12-14 11:00:00',
                'duration_minutes' => 30,
                'buffer_minutes' => 15,
                'local_wall_date' => '2026-12-14',
                'state' => 'protected',
                'satisfied_lesson_id' => null,
                'satisfied_schedule_version_id' => null,
                'satisfied_at' => null,
                'released_at' => null,
                'interval_version' => 1,
            );
        }
        return $out;
    };

    $makeClaim = static function (string $sourceKind, int $intervalCount, int $committed, ?int $predecessorReservationId, ?int $patternId): object {
        return (object) array(
            'entitlement_id' => 40,
            'purchase_id' => 30,
            'student_id' => 7,
            'teacher_id' => 11,
            'course_id' => 32,
            'committed_sessions' => $committed,
            'source_kind' => $sourceKind,
            'predecessor_reservation_id' => $predecessorReservationId,
            'pattern_id' => $patternId,
            'state' => 'active',
            'interval_count' => $intervalCount,
            'claim_version' => 1,
            'established_at' => '2026-12-14 09:00:00',
            'evidence_reference_digest' => str_repeat('a', 64),
            'released_at' => null,
            'release_reason_code' => null,
        );
    };

    $reject = static function (string $name, callable $fn) use ($assert): void {
        try {
            $fn();
            $assert(false, $name . ' must be rejected.');
        } catch (\InvalidArgumentException $e) {
            $assert(str_contains($e->getMessage(), 'commercial_capacity_integrity_conflict'), $name . ' must fail closed with the integrity-conflict code.');
        }
    };

    // 1. Direct-term exact-session guard: 11 protected intervals for a 12-session commitment is refused.
    $direct11 = $makeClaim('direct_term', 11, 12, null, 3);
    $reject('A direct-term claim protecting fewer than its committed sessions', static function () use ($commitmentValidator, $direct11, $entitlement, $purchase, $offer, $makeIntervals) {
        $commitmentValidator::assertClaimAggregateBelongsToCommitment($direct11, $makeIntervals(11, 11, 12), $entitlement, $purchase, $offer, array('active'));
    });

    // 2. Direct-term exact-session guard: exactly 12 is accepted.
    $direct12 = $makeClaim('direct_term', 12, 12, null, 3);
    $commitmentValidator::assertClaimAggregateBelongsToCommitment($direct12, $makeIntervals(12, 11, 12), $entitlement, $purchase, $offer, array('active'));
    $assert(true, 'A direct-term claim protecting exactly its committed sessions must be accepted.');

    // 3. Flexible q_succession path (the pre-existing post-intro flow): one authorised interval for a
    //    12-session commitment (no regular pattern) is a valid partial claim.
    $qs = $makeClaim('q_succession', 1, 12, 5, null);
    $commitmentValidator::assertClaimAggregateBelongsToCommitment($qs, $makeIntervals(1, 11, 12), $entitlement, $purchase, $offer, array('active'));
    $assert(true, 'A q_succession claim with one authorised interval for a 12-session commitment must be accepted (flexible path preserved).');

    // 4. regular_pattern full claim still accepted.
    $regular = $makeClaim('regular_pattern', 12, 12, 5, 4);
    $commitmentValidator::assertClaimAggregateBelongsToCommitment($regular, $makeIntervals(12, 11, 12), $entitlement, $purchase, $offer, array('active'));
    $assert(true, 'A regular-pattern claim protecting its full commitment must be accepted.');

    // 5. A direct-term claim whose pattern reference is missing fails closed at the ownership proof.
    $directNoPattern = $makeClaim('direct_term', 12, 12, null, null);
    $reject('A direct-term claim without a pattern reference', static function () use ($commitmentValidator, $directNoPattern, $entitlement, $purchase, $offer) {
        $commitmentValidator::assertClaimBelongsToCommitment($directNoPattern, $entitlement, $purchase, $offer);
    });

    echo "Direct no-intro Term renewal unit passed\n";
}
