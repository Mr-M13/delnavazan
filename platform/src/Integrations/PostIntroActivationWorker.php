<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\CommercialTermFundingService;
use Delnavazan\Platform\Core\Application\PostIntroActivationService;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;

/** Leased WP-Cron dispatch for verified post-intro activation jobs. */
final class PostIntroActivationWorker {
    public const HOOK = 'dzn_post_intro_activation_dispatch';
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
        $repository = new PostIntroRepository();
        foreach ($repository->dueJobs(10) as $job) {
            $token = bin2hex(random_bytes(16));
            $now = gmdate('Y-m-d H:i:s');
            $leaseUntil = gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS);
            $leaseDigest = hash('sha256', $token);
            if (!$repository->claimJob((int) $job->id, $leaseDigest, $now, $leaseUntil)) continue;
            $claimed = $repository->job((int) $job->id);
            if (!$claimed) continue;
            if ((int) $claimed->attempt_count > self::MAX_ATTEMPTS) {
                $preparation = $repository->preparation((int) $claimed->preparation_id);
                if ($preparation && (string) $preparation->state !== 'activated') {
                    $repository->updatePreparation((int) $preparation->id, array(
                        'state' => 'exception',
                        'exception_code' => 'post_intro_attempt_limit_reached',
                        'exception_detail' => 'post_intro_attempt_limit_reached',
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ));
                }
                $repository->releaseJob((int) $claimed->id, 'failed', array(
                    'next_attempt_at' => null,
                    'last_error_code' => 'post_intro_attempt_limit_reached',
                    'last_error_detail' => 'post_intro_attempt_limit_reached',
                ), $leaseDigest);
                continue;
            }
            self::execute($repository, $claimed, $now, $leaseDigest);
        }
    }

    /**
     * Claim and execute exactly one job for a narrow operator recovery.
     *
     * @return array{state:string,attempt_count:int,last_error_code:?string}
     */
    public static function runJob(int $jobId): array {
        $repository = new PostIntroRepository();
        $job = $repository->job($jobId);
        if (!$job) throw new \InvalidArgumentException('post_intro_job_not_found');
        if ((string) $job->state === 'completed') {
            return array('state' => 'completed', 'attempt_count' => (int) $job->attempt_count, 'last_error_code' => null);
        }
        $token = bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d H:i:s');
        $leaseDigest = hash('sha256', $token);
        if (!$repository->claimJob($jobId, $leaseDigest, $now, gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS))) {
            $fresh = $repository->job($jobId);
            if (!$fresh) throw new \RuntimeException('post_intro_job_not_found');
            throw new \RuntimeException((string) $fresh->state === 'running' ? 'post_intro_job_in_progress' : 'post_intro_job_not_due');
        }
        $claimed = $repository->job($jobId);
        if (!$claimed) throw new \RuntimeException('post_intro_job_not_found');
        if ((int) $claimed->attempt_count > self::MAX_ATTEMPTS) {
            $preparation = $repository->preparation((int) $claimed->preparation_id);
            if ($preparation && (string) $preparation->state !== 'activated') {
                $repository->updatePreparation((int) $preparation->id, array(
                    'state' => 'exception',
                    'exception_code' => 'post_intro_attempt_limit_reached',
                    'exception_detail' => 'post_intro_attempt_limit_reached',
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ));
            }
            $repository->releaseJob($jobId, 'failed', array(
                'next_attempt_at' => null,
                'last_error_code' => 'post_intro_attempt_limit_reached',
                'last_error_detail' => 'post_intro_attempt_limit_reached',
            ), $leaseDigest);
            throw new \RuntimeException('post_intro_attempt_limit_reached');
        }
        self::execute($repository, $claimed, $now, $leaseDigest);
        $fresh = $repository->job($jobId);
        return array(
            'state' => (string) ($fresh->state ?? 'unknown'),
            'attempt_count' => (int) ($fresh->attempt_count ?? 0),
            'last_error_code' => $fresh->last_error_code === null ? null : (string) $fresh->last_error_code,
        );
    }

    /** Explicit retry used by the admin exception surface. */
    public static function requeue(int $jobId): void {
        $repository = new PostIntroRepository();
        if (!$repository->requeueJob($jobId, gmdate('Y-m-d H:i:s'))) {
            throw new \RuntimeException('post_intro_job_not_requeueable');
        }
    }

    /** Rule-engine publication for activation; fail-soft so worker convergence is never blocked. */
    private static function publishEnrolmentActivated(PostIntroRepository $repository, int $preparationId, int $offerId, object $job): void {
        try {
            $preparation = $repository->preparation($preparationId);
            if (!$preparation || (int) ($preparation->student_id ?? 0) < 1) return;
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT s.display_name AS student_name, cr.name_fa AS course_name, cr.name_en AS course_name_en,
                        o.course_id
                   FROM {$wpdb->prefix}dzn_commercial_offers o
                   JOIN {$wpdb->prefix}dzn_students s ON s.id = o.beneficiary_student_id
                   LEFT JOIN {$wpdb->prefix}dzn_courses cr ON cr.id = o.course_id
                  WHERE o.id = %d LIMIT 1",
                $offerId
            ));
            \Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleEventPublisher::dispatch(
                'enrolment.activated', 'enrolment', (int) $job->id,
                array(
                    'student_id' => (int) $preparation->student_id,
                    'course' => !empty($row->course_name) ? (string) $row->course_name : (string) ($row->course_name_en ?? ''),
                    'activated_at' => gmdate('Y-m-d H:i:s'),
                    'name' => (string) ($row->student_name ?? ''),
                    'portal_url' => home_url('/student-portal/'),
                ),
                'enrolment_activated:' . (int) $job->id
            );
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_notification_rule_publish_failed', 'enrolment.activated', (string) $error->getMessage());
        }
    }

    private static function execute(PostIntroRepository $repository, object $job, string $now, string $leaseDigest): void {
        try {
            $result = (new PostIntroActivationService($repository))->activate((int) $job->id);
            // Completion and the settlement hook both write funding_target. Lock the job row so a
            // later settlement that raised the target while this worker was running cannot be
            // overwritten by this worker's earlier view of the target.
            $repository->begin();
            try {
                $fresh = $repository->job((int) $job->id, true);
                if (!$fresh || !hash_equals((string) ($fresh->lease_token_digest ?? ''), $leaseDigest)) {
                    $repository->rollback();
                    return;
                }
                $materialised = max((int) ($fresh->funding_materialised ?? 0), (int) ($result['lessons'] ?? 0));
                $effective = (new CommercialTermFundingService())->effectiveSessions((int) $fresh->offer_id);
                $target = max((int) ($fresh->funding_target ?? 0), $effective);
                if ($target > $materialised) {
                    // A later settlement raised the target while this worker was running. Preserve
                    // the completed lessons and converge again; never mark the earlier target final.
                    $repository->releaseJob((int) $job->id, 'retryable', array(
                        'attempt_count' => (int) $fresh->attempt_count,
                        'funding_target' => $target,
                        'funding_materialised' => $materialised,
                        'checkpoint' => 'additional_funding',
                        'completed_at' => null,
                        'next_attempt_at' => gmdate('Y-m-d H:i:s'),
                        'last_error_code' => 'additional_funding_pending',
                        'last_error_detail' => 'additional_funding_pending',
                    ), $leaseDigest);
                } else {
                    $repository->releaseJob((int) $job->id, 'completed', array(
                        'attempt_count' => (int) $fresh->attempt_count,
                        'funding_target' => $target,
                        'funding_materialised' => $materialised,
                        'checkpoint' => 'activated',
                        'completed_at' => gmdate('Y-m-d H:i:s'),
                        'next_attempt_at' => null,
                        'last_error_code' => null,
                        'last_error_detail' => null,
                    ), $leaseDigest);
                }
                $repository->commit();
                self::publishEnrolmentActivated($repository, (int) $job->preparation_id, (int) $fresh->offer_id, $job);
            } catch (\Throwable $convergenceError) {
                $repository->rollback();
                throw $convergenceError;
            }
        } catch (\Throwable $error) {
            if ($error->getMessage() === 'post_intro_job_lease_lost') return;
            $attempt = (int) $job->attempt_count;
            $code = self::code($error);
            do_action('dzn_post_intro_activation_failed', (int) $job->id, get_class($error));
            $retryable = self::retryable($error) && $attempt < self::MAX_ATTEMPTS;
            $preparation = $repository->preparation((int) $job->preparation_id);
            if (!$retryable && $preparation && (string) $preparation->state !== 'activated') {
                $repository->updatePreparation((int) $preparation->id, array(
                    'state' => 'exception',
                    'exception_code' => $code,
                    'exception_detail' => $code,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ));
            }
            try {
                $repository->releaseJob((int) $job->id, $retryable ? 'retryable' : 'failed', array(
                    'attempt_count' => $attempt,
                    'next_attempt_at' => $retryable ? gmdate('Y-m-d H:i:s', time() + min(1800, 30 * (2 ** ($attempt - 1)))) : null,
                    'last_error_code' => $code,
                    'last_error_detail' => $code,
                ), $leaseDigest);
            } catch (\Throwable $releaseError) {
                if ($releaseError->getMessage() !== 'post_intro_job_lease_lost') throw $releaseError;
            }
        }
    }

    private static function retryable(\Throwable $error): bool {
        $message = trim($error->getMessage());
        if (str_starts_with($message, 'provider_')) return true;
        // Central Meet provisioning failures use a shared transient/permanent vocabulary. A blocked
        // co-host or permanent provider refusal requires an administrator decision and must not loop.
        if (str_starts_with($message, 'meet_')
            && class_exists('Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\MeetProvisioningRule')) {
            return \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetProvisioningRule::isRetryableBookingFailure($message);
        }
        if (in_array($message, array('meet_cohost_assignment_retryable','meet_space_config_failed','meet_conference_pending'), true)) return true;
        // Calendar transport/inspection failures are provider-side and transient, but the
        // integration layer deliberately uses precise non-`provider_` codes for them. Classify
        // those exact codes as retryable so the existing bounded exponential backoff and the
        // deterministic provider event id (idempotent replay) apply instead of stranding the job.
        if (in_array($message, array(
            'google_calendar_transport_failed',
            'google_calendar_projection_inspection_failed',
        ), true)) return true;
        if (str_contains($message, 'Deadlock') || str_contains($message, 'Lock wait timeout')) return true;
        return in_array($message, array(
            'commercial_entitlement_required',
            'teacher_notification_failed',
            'post_intro_slot_unresolved',
            'post_intro_booking_locked',
        ), true);
    }

    private static function code(\Throwable $error): string {
        $message = trim($error->getMessage());
        return preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'post_intro_activation_failed';
    }
}
