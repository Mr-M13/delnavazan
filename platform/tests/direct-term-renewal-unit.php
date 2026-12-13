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

    echo "Direct no-intro Term renewal unit passed\n";
}
