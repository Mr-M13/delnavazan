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
    $GLOBALS['dzn_dt_unit_actor_option'] = 0;
    $GLOBALS['dzn_dt_unit_caps'] = array();
    if (!function_exists('get_option')) {
        function get_option(string $name, mixed $default = false): mixed {
            return $name === 'dzn_direct_term_automation_user_id' ? (int) $GLOBALS['dzn_dt_unit_actor_option'] : $default;
        }
    }
    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int { return 7; }
    }
    if (!function_exists('current_user_can')) {
        function current_user_can(string $capability): bool { return in_array($capability, (array) $GLOBALS['dzn_dt_unit_caps'], true); }
    }
}

namespace Delnavazan\Platform\Core\Application {
    final class DirectTermSystemActor {
        public const USER_OPTION = 'dzn_direct_term_automation_user_id';
        public static bool $configured = true;
        public static array $ensureCalls = array();
        public static function isConfigured(): bool { return self::$configured; }
        public static function ensure(): int {
            self::$ensureCalls[] = 1;
            if (!self::$configured) throw new \RuntimeException('direct_term_automation_actor_invalid');
            return 1;
        }
    }
}

namespace Delnavazan\Platform\Core\Infrastructure\Repository {
    final class DirectTermActivationRepository {
        public static array $jobs = array();
        public function job(int $id): ?object { return self::$jobs[$id] ?? null; }
    }
}

namespace Delnavazan\Platform\Integrations {
    final class DirectTermActivationWorker {
        public const HOOK = 'dzn_direct_term_activation_dispatch';
        public static array $requeueCalls = array();
        public static array $runCalls = array();
        public static array $runResult = array();
        public static ?\Throwable $runThrow = null;
        public static function requeue(int $jobId): void { self::$requeueCalls[] = $jobId; if (self::$runThrow !== null) throw self::$runThrow; }
        public static function runJob(int $jobId): array { self::$runCalls[] = $jobId; if (self::$runThrow !== null) throw self::$runThrow; return self::$runResult; }
    }
}

namespace {
    final class DznDtFakeWpCliExit extends RuntimeException {}
    final class WP_CLI {
        public static array $logs = array();
        public static array $successes = array();
        public static array $commands = array();
        public static function add_command(string $name, mixed $callable): void { self::$commands[] = $name; }
        public static function log(string $message): void { self::$logs[] = $message; }
        public static function success(string $message): void { self::$successes[] = $message; }
        public static function error(string $message): void { throw new DznDtFakeWpCliExit($message); }
    }
    require_once dirname(__DIR__) . '/src/Admin/Cli/DirectTermCommand.php';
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

    // Direct-Term activation retry CLI: admin-only, report-first, exact token, worker delegation,
    // completed replay and sanitized failure reporting.
    $workerClass = \Delnavazan\Platform\Integrations\DirectTermActivationWorker::class;
    $repoClass = \Delnavazan\Platform\Core\Infrastructure\Repository\DirectTermActivationRepository::class;
    $cliClass = \Delnavazan\Platform\Admin\Cli\DirectTermCommand::class;
    $cliClass::register();
    $assert(in_array('dzn-direct-term', WP_CLI::$commands, true), 'The direct-Term CLI must register dzn-direct-term.');
    $command = new $cliClass();
    $job = static fn(string $state, ?string $error = null, int $attempts = 1): object => (object) array(
        'id' => 1, 'entitlement_id' => 11, 'term_id' => 13, 'offer_id' => 36, 'purchase_id' => 11,
        'state' => $state, 'attempt_count' => $attempts, 'last_error_code' => $error,
    );
    $actorClass = \Delnavazan\Platform\Core\Application\DirectTermSystemActor::class;
    $resetCli = static function (array $jobs) use ($repoClass, $workerClass, $actorClass): void {
        $repoClass::$jobs = $jobs;
        $workerClass::$requeueCalls = array();
        $workerClass::$runCalls = array();
        $workerClass::$runResult = array();
        $workerClass::$runThrow = null;
        WP_CLI::$logs = array();
        WP_CLI::$successes = array();
        $actorClass::$configured = true;
        $actorClass::$ensureCalls = array();
    };

    $resetCli(array(1 => $job('failed', 'direct_term_automation_unconfigured')));
    $GLOBALS['dzn_dt_unit_caps'] = array();
    $caught = null;
    try { $command->retry_job(array('1'), array()); } catch (DznDtFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && str_contains($caught->getMessage(), 'Administrator authorization is required'), 'Direct-Term retry must refuse an unauthorised caller.');
    $assert($workerClass::$requeueCalls === array() && $workerClass::$runCalls === array(), 'An unauthorised retry must not call the worker.');

    $GLOBALS['dzn_dt_unit_caps'] = array('manage_options');
    $GLOBALS['dzn_dt_unit_actor_option'] = 1;
    $resetCli(array(1 => $job('failed', 'direct_term_automation_unconfigured')));
    $command->retry_job(array('1'), array());
    $assert($workerClass::$requeueCalls === array() && $workerClass::$runCalls === array(), 'Report mode must not requeue or run the job.');
    $logsText = implode("\n", WP_CLI::$logs);
    $assert(str_contains($logsText, 'DRY_RUN job=1') && str_contains($logsText, 'Actor configured: ready.') && str_contains($logsText, 'No change made.'), 'Report mode must print sanitized job facts, actor state and no-change guidance.');

    $resetCli(array(1 => $job('failed', 'direct_term_automation_unconfigured')));
    $caught = null;
    try { $command->retry_job(array('1'), array('confirm' => 'WRONG')); } catch (DznDtFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && str_contains($caught->getMessage(), 'Invalid confirmation token'), 'A wrong retry confirmation token must be refused.');
    $assert($workerClass::$requeueCalls === array() && $workerClass::$runCalls === array(), 'A wrong retry token must not call the worker.');

    $resetCli(array(1 => $job('queued')));
    $caught = null;
    try { $command->retry_job(array('1'), array('confirm' => 'RETRY_DIRECT_TERM_JOB')); } catch (DznDtFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && str_contains($caught->getMessage(), 'cannot be retried'), 'A queued job must not be requeued as a failed retry.');
    $assert($workerClass::$requeueCalls === array(), 'A non-failed job must not reach requeue.');

    $resetCli(array(1 => $job('completed', null, 1)));
    $command->retry_job(array('1'), array());
    $assert(str_contains(implode("\n", WP_CLI::$logs), 'already completed') && $workerClass::$requeueCalls === array(), 'A completed job retry must be an idempotent no-op.');

    $resetCli(array(1 => $job('failed', 'direct_term_automation_unconfigured')));
    $workerClass::$runResult = array('state' => 'completed', 'attempt_count' => 1, 'last_error_code' => null);
    $command->retry_job(array('1'), array('confirm' => 'RETRY_DIRECT_TERM_JOB'));
    $assert($workerClass::$requeueCalls === array(1) && $workerClass::$runCalls === array(1), 'Confirmed retry must requeue then run the one job.');
    $assert(str_contains(implode("\n", WP_CLI::$successes), 'Direct-Term activation job 1 completed (attempts=1).'), 'Confirmed retry must report completion.');

    $resetCli(array(1 => $job('failed', 'direct_term_automation_unconfigured')));
    $workerClass::$runResult = array('state' => 'failed', 'attempt_count' => 1, 'last_error_code' => 'direct_term_automation_unconfigured');
    $caught = null;
    try { $command->retry_job(array('1'), array('confirm' => 'RETRY_DIRECT_TERM_JOB')); } catch (DznDtFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && str_contains($caught->getMessage(), 'did not complete (state=failed, error=direct_term_automation_unconfigured)'), 'A failed retry result must report the controlled error code.');

    $resetCli(array(1 => $job('failed', 'direct_term_automation_unconfigured')));
    $workerClass::$runThrow = new RuntimeException("provider-secret\nraw");
    $caught = null;
    try { $command->retry_job(array('1'), array('confirm' => 'RETRY_DIRECT_TERM_JOB')); } catch (DznDtFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && $caught->getMessage() === 'direct_term_retry_failed', 'Raw worker exception text must be sanitized to a controlled code.');

    // CM-20261228-06: actor principal validation happens before requeue, so an invalid actor
    // cannot reset attempt/error evidence, and malformed identifiers are refused before reads.
    $resetCli(array(1 => $job('failed', 'direct_term_automation_unconfigured')));
    $actorClass::$configured = false;
    $caught = null;
    try { $command->retry_job(array('1'), array('confirm' => 'RETRY_DIRECT_TERM_JOB')); } catch (DznDtFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && $caught->getMessage() === 'direct_term_automation_actor_invalid', 'Confirmed retry must validate the actor principal and report its controlled error.');
    $assert(count($actorClass::$ensureCalls) === 1 && $workerClass::$requeueCalls === array() && $workerClass::$runCalls === array(), 'An invalid actor must be rejected before requeue and never reset the job.');

    $resetCli(array(1 => $job('failed', 'direct_term_automation_unconfigured')));
    $actorClass::$configured = false;
    $command->retry_job(array('1'), array());
    $assert(str_contains(implode("\n", WP_CLI::$logs), 'Actor configured: unconfigured.') && $workerClass::$requeueCalls === array() && $workerClass::$runCalls === array(), 'Report mode must report an invalid actor as unconfigured without touching the job.');

    foreach (array('0', '01', '1.0', '1e2', '-1', 'abc', '9223372036854775808', '99999999999999999999', ' 1') as $malformedId) {
        $resetCli(array(1 => $job('failed', 'direct_term_automation_unconfigured')));
        $caught = null;
        try { $command->retry_job(array($malformedId), array()); } catch (DznDtFakeWpCliExit $error) { $caught = $error; }
        $assert($caught !== null && str_starts_with($caught->getMessage(), 'A positive direct-Term activation job id is required'), 'Malformed Direct-Term job id must be refused: ' . $malformedId);
        $assert($workerClass::$requeueCalls === array() && $workerClass::$runCalls === array(), 'Malformed Direct-Term job id must not reach the worker.');
    }

    echo "Direct no-intro Term renewal unit passed\n";
}
