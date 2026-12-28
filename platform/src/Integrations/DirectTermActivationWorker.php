<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\DirectTermActivationService;
use Delnavazan\Platform\Core\Infrastructure\Repository\DirectTermActivationRepository;

/** Leased WP-Cron dispatch for verified direct-Term activation jobs. */
final class DirectTermActivationWorker {
    public const HOOK = 'dzn_direct_term_activation_dispatch';
    private const MAX_ATTEMPTS = 8;
    private const LEASE_SECONDS = 900;

    public static function register(): void {
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['dzn_two_minutes'] ??= array('interval' => 120, 'display' => 'Delnavazan every two minutes');
            return $schedules;
        });
        add_action(self::HOOK, array(__CLASS__, 'run'));
        add_action('init', array(__CLASS__, 'ensureScheduled'));
    }

    public static function ensureScheduled(): void {
        if (!wp_next_scheduled(self::HOOK)) wp_schedule_event(time() + 60, 'dzn_two_minutes', self::HOOK);
    }

    public static function run(): void {
        $repository = new DirectTermActivationRepository();
        foreach ($repository->dueJobs(10) as $job) {
            $token = bin2hex(random_bytes(16));
            $now = gmdate('Y-m-d H:i:s');
            $leaseUntil = gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS);
            $leaseDigest = hash('sha256', $token);
            if (!$repository->claimJob((int) $job->id, $leaseDigest, $now, $leaseUntil)) continue;
            $claimed = $repository->job((int) $job->id);
            if (!$claimed) continue;
            if ((int) $claimed->attempt_count > self::MAX_ATTEMPTS) {
                $repository->releaseJob((int) $claimed->id, 'failed', array(
                    'next_attempt_at' => null,
                    'last_error_code' => 'direct_term_attempt_limit_reached',
                    'last_error_detail' => 'direct_term_attempt_limit_reached',
                ), $leaseDigest);
                continue;
            }
            self::execute($repository, $claimed, $leaseDigest);
        }
    }

    /** Claim and execute exactly one job for a narrow operator recovery. */
    public static function runJob(int $jobId): array {
        $repository = new DirectTermActivationRepository();
        $job = $repository->job($jobId);
        if (!$job) throw new \InvalidArgumentException('direct_term_job_not_found');
        if ((string) $job->state === 'completed') {
            return array('state' => 'completed', 'attempt_count' => (int) $job->attempt_count, 'last_error_code' => null);
        }
        $token = bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d H:i:s');
        $leaseDigest = hash('sha256', $token);
        if (!$repository->claimJob($jobId, $leaseDigest, $now, gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS))) {
            $fresh = $repository->job($jobId);
            if (!$fresh) throw new \RuntimeException('direct_term_job_not_found');
            throw new \RuntimeException((string) $fresh->state === 'running' ? 'direct_term_job_in_progress' : 'direct_term_job_not_due');
        }
        $claimed = $repository->job($jobId);
        if (!$claimed) throw new \RuntimeException('direct_term_job_not_found');
        if ((int) $claimed->attempt_count > self::MAX_ATTEMPTS) {
            $repository->releaseJob($jobId, 'failed', array(
                'next_attempt_at' => null,
                'last_error_code' => 'direct_term_attempt_limit_reached',
                'last_error_detail' => 'direct_term_attempt_limit_reached',
            ), $leaseDigest);
            throw new \RuntimeException('direct_term_attempt_limit_reached');
        }
        self::execute($repository, $claimed, $leaseDigest);
        $fresh = $repository->job($jobId);
        return array(
            'state' => (string) ($fresh->state ?? 'unknown'),
            'attempt_count' => (int) ($fresh->attempt_count ?? 0),
            'last_error_code' => $fresh->last_error_code === null ? null : (string) $fresh->last_error_code,
        );
    }

    public static function requeue(int $jobId): void {
        $repository = new DirectTermActivationRepository();
        if (!$repository->requeueJob($jobId, gmdate('Y-m-d H:i:s'), (int) get_current_user_id())) {
            throw new \RuntimeException('direct_term_job_not_requeueable');
        }
    }

    private static function execute(DirectTermActivationRepository $repository, object $job, string $leaseDigest): void {
        try {
            (new DirectTermActivationService($repository))->activate((int) $job->id);
            $repository->begin();
            try {
                $fresh = $repository->job((int) $job->id, true);
                if (!$fresh || !hash_equals((string) ($fresh->lease_token_digest ?? ''), $leaseDigest)) {
                    $repository->rollback();
                    return;
                }
                $repository->releaseJob((int) $job->id, 'completed', array(
                    'attempt_count' => (int) $fresh->attempt_count,
                    'completed_at' => gmdate('Y-m-d H:i:s'),
                    'next_attempt_at' => null,
                    'last_error_code' => null,
                    'last_error_detail' => null,
                ), $leaseDigest);
                $repository->commit();
            } catch (\Throwable $convergenceError) {
                $repository->rollback();
                throw $convergenceError;
            }
        } catch (\Throwable $error) {
            if ($error->getMessage() === 'direct_term_job_lease_lost') return;
            $attempt = (int) $job->attempt_count;
            $code = self::code($error);
            do_action('dzn_direct_term_activation_failed', (int) $job->id, get_class($error));
            $retryable = self::retryable($error) && $attempt < self::MAX_ATTEMPTS;
            try {
                $repository->releaseJob((int) $job->id, $retryable ? 'retryable' : 'failed', array(
                    'attempt_count' => $attempt,
                    'next_attempt_at' => $retryable ? gmdate('Y-m-d H:i:s', time() + min(1800, 30 * (2 ** ($attempt - 1)))) : null,
                    'last_error_code' => $code,
                    'last_error_detail' => $code,
                ), $leaseDigest);
            } catch (\Throwable $releaseError) {
                if ($releaseError->getMessage() !== 'direct_term_job_lease_lost') throw $releaseError;
            }
        }
    }

    private static function retryable(\Throwable $error): bool {
        $message = trim($error->getMessage());
        if (str_contains($message, 'Deadlock') || str_contains($message, 'Lock wait timeout')) return true;
        return in_array($message, array(
            'commercial_entitlement_required',
            'commercial_payment_time_required',
        ), true);
    }

    private static function code(\Throwable $error): string {
        $message = trim($error->getMessage());
        return preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'direct_term_activation_failed';
    }
}
