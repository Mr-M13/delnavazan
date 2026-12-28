<?php
namespace Delnavazan\Platform\Admin\Cli;

use Delnavazan\Platform\Core\Application\DirectTermSystemActor;
use Delnavazan\Platform\Core\Infrastructure\Repository\DirectTermActivationRepository;
use Delnavazan\Platform\Integrations\DirectTermActivationWorker;

/**
 * Operator commands for the direct-Term renewal automation.
 *
 * The direct-Term flow is operator-triggered (a "Send payment link" action on the Enrolment Desk).
 * The automation that runs after settlement needs a narrow, self-provisioned system actor. These
 * commands provision and inspect that actor. No command here deletes data or issues an offer.
 */
final class DirectTermCommand {
    public const RETRY_CONFIRM = 'RETRY_DIRECT_TERM_JOB';
    public static function register(): void {
        \WP_CLI::add_command('dzn-direct-term', __CLASS__);
    }

    /** Strict canonical positive identifier argument; rejects signs, leading zeros, text and overflow. */
    private static function positiveIdArgument(mixed $raw, string $message): int {
        $value = is_string($raw) ? $raw : '';
        if ($value === '' || preg_match('/^[1-9][0-9]{0,18}$/D', $value) !== 1) \WP_CLI::error($message);
        $id = filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if (!is_int($id) || (string) $id !== $value) \WP_CLI::error($message);
        return $id;
    }

    /** Every mutating manual command must run as a real administrator. */
    private static function requireOperator(): int {
        $id = (int) get_current_user_id();
        if (!function_exists('current_user_can') || !current_user_can('manage_options')) {
            \WP_CLI::error('Administrator authorization is required. Run with --user=<administrator_id>.');
        }
        return $id;
    }

    /**
     * Provision the narrow system actor that runs direct-Term activation after payment settlement.
     *
     * The actor holds only read, dzn_manage_commercial_capacity, dzn_bind_commercial_term_funding
     * and dzn_manage_recurring_enrolments — no payment execution, no offer issuance, no post-intro
     * automation.
     *
     * ## EXAMPLES
     *     wp dzn-direct-term provision-actor --user=1
     */
    public function provision_actor(array $args, array $assoc): void {
        self::requireOperator();
        try {
            $id = DirectTermSystemActor::provision();
        } catch (\Throwable $error) {
            if ($error->getMessage() === 'direct_term_automation_unauthorized') {
                \WP_CLI::error('A real administrator is required. Re-run with --user=<administrator_id>.');
            }
            throw $error;
        }
        \WP_CLI::success('Direct-term automation actor ready: ' . $id . '.');
    }

    /** Report the direct-Term automation state without changing anything. */
    public function status(): void {
        self::requireOperator();
        \WP_CLI::log('Actor configured: ' . (DirectTermSystemActor::isConfigured() ? 'ready' : 'unconfigured'));
        \WP_CLI::log('Activation worker scheduled: ' . (wp_next_scheduled(\Delnavazan\Platform\Integrations\DirectTermActivationWorker::HOOK) ? 'yes' : 'no'));
    }

    /**
     * Report or retry one failed/retryable direct-Term activation job.
     *
     * Default mode prints sanitized job facts and changes nothing. Re-run with
     * `--confirm=RETRY_DIRECT_TERM_JOB` to requeue and execute the one job through the existing
     * leased worker. Provision the automation actor first (`provision-actor`); a missing actor
     * leaves the job failed with `direct_term_automation_unconfigured` rather than fabricating.
     *
     * ## OPTIONS
     *
     * <job-id>
     * : Positive direct-Term activation job id.
     *
     * [--confirm=<token>]
     * : Required to execute; must equal RETRY_DIRECT_TERM_JOB.
     *
     * ## EXAMPLES
     *     wp dzn-direct-term retry-job 1 --user=1
     *     wp dzn-direct-term retry-job 1 --user=1 --confirm=RETRY_DIRECT_TERM_JOB
     */
    public function retry_job(array $args, array $assoc): void {
        self::requireOperator();
        $jobId = self::positiveIdArgument($args[0] ?? null, 'A positive direct-Term activation job id is required: wp dzn-direct-term retry-job <job-id> --user=<administrator_id>');
        $repository = new DirectTermActivationRepository();
        $job = $repository->job($jobId);
        if (!$job) {
            \WP_CLI::error('Direct-Term activation job ' . $jobId . ' does not exist.');
            return;
        }
        $state = preg_replace('/[^a-z0-9_]/', '', (string) ($job->state ?? ''));
        if ($state === 'completed') {
            \WP_CLI::log('Direct-Term activation job ' . $jobId . ' is already completed; no change made.');
            return;
        }
        if (!in_array($state, array('failed', 'retryable'), true)) {
            \WP_CLI::error('Direct-Term activation job ' . $jobId . ' is in state ' . $state . ' and cannot be retried; only failed or retryable jobs may be requeued.');
            return;
        }
        $confirm = isset($assoc['confirm']) ? (string) $assoc['confirm'] : '';
        if ($confirm !== '' && $confirm !== self::RETRY_CONFIRM) {
            \WP_CLI::error('Invalid confirmation token for direct-Term retry. No change was made.');
            return;
        }
        if ($confirm !== self::RETRY_CONFIRM) {
            \WP_CLI::log('DRY_RUN job=' . $jobId
                . ' entitlement=' . (int) ($job->entitlement_id ?? 0)
                . ' term=' . (int) ($job->term_id ?? 0)
                . ' offer=' . (int) ($job->offer_id ?? 0)
                . ' purchase=' . (int) ($job->purchase_id ?? 0)
                . ' state=' . $state
                . ' attempts=' . (int) ($job->attempt_count ?? 0)
                . ' last_error_code=' . ($job->last_error_code === null ? 'none' : preg_replace('/[^a-z0-9_]/', '', (string) $job->last_error_code)));
            \WP_CLI::log('Actor configured: ' . (DirectTermSystemActor::isConfigured() ? 'ready' : 'unconfigured') . '.');
            \WP_CLI::log('No change made. Re-run with --confirm=' . self::RETRY_CONFIRM . ' to requeue and execute this failed job through DirectTermActivationWorker.');
            return;
        }
        try {
            // Validate the actor principal before requeue: the worker also fails closed, but requeue
            // resets the job's retry budget and clears its last error, so an invalid actor must never
            // reach it and destroy the preserved failure/attempt evidence.
            DirectTermSystemActor::ensure();
            DirectTermActivationWorker::requeue($jobId);
            $result = DirectTermActivationWorker::runJob($jobId);
        } catch (\Throwable $error) {
            $message = trim($error->getMessage());
            $code = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'direct_term_retry_failed';
            \WP_CLI::error($code);
            return;
        }
        $resultState = preg_replace('/[^a-z0-9_]/', '', (string) ($result['state'] ?? 'unknown'));
        $errorCode = isset($result['last_error_code']) && $result['last_error_code'] !== null
            ? preg_replace('/[^a-z0-9_]/', '', (string) $result['last_error_code'])
            : null;
        if ($resultState !== 'completed') {
            \WP_CLI::error('Direct-Term activation job ' . $jobId . ' did not complete (state=' . $resultState . ($errorCode !== null && $errorCode !== '' ? ', error=' . $errorCode : '') . ').');
            return;
        }
        \WP_CLI::success('Direct-Term activation job ' . $jobId . ' completed (attempts=' . (int) ($result['attempt_count'] ?? 0) . ').');
    }
}
