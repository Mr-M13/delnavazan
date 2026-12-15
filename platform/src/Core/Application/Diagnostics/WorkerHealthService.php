<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics;

use Delnavazan\Platform\Core\Application\AttendanceEscalationWorker;
use Delnavazan\Platform\Core\Application\ConsentLifecycleWorker;
use Delnavazan\Platform\Core\Application\Finance\FinanceNotificationService;
use Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService;
use Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService;
use Delnavazan\Platform\Core\Application\Recording\RecordingReconciliationWorker;
use Delnavazan\Platform\Core\Application\TeacherInvitationDeliveryWorker;
use Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker;
use Delnavazan\Platform\Integrations\BookingAllocationWorker;
use Delnavazan\Platform\Integrations\BookingCalendarProjectionWorker;
use Delnavazan\Platform\Integrations\BookingCancellationRetractionWorker;
use Delnavazan\Platform\Integrations\BookingStudentNotificationWorker;
use Delnavazan\Platform\Integrations\ChatGptAdsConversionWorker;
use Delnavazan\Platform\Integrations\DirectTermActivationWorker;
use Delnavazan\Platform\Integrations\GoogleCalendarProjectionWorker;
use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceWorker;
use Delnavazan\Platform\Integrations\IntroCompletionDeadlineWorker;
use Delnavazan\Platform\Integrations\IntroPaymentExpiryWorker;
use Delnavazan\Platform\Integrations\IntroReminderWorker;
use Delnavazan\Platform\Integrations\LessonCompletionAutomationWorker;
use Delnavazan\Platform\Integrations\LessonReminderWorker;
use Delnavazan\Platform\Integrations\LessonRescheduleWorker;
use Delnavazan\Platform\Integrations\Notifications\NotificationWorkerBootstrap;
use Delnavazan\Platform\Integrations\PostIntroActivationWorker;
use Delnavazan\Platform\Integrations\PostIntroSurveyWorker;
use Delnavazan\Platform\Integrations\RenewalAutomationWorker;
use Delnavazan\Platform\Integrations\RenewalReminderWorker;
use Delnavazan\Platform\Integrations\TeacherStatementEmailWorker;
use Delnavazan\Platform\Integrations\WhatsAppGroups\WhatsAppBookingGroupWorker;

/**
 * Recurring worker inventory and execution evidence.
 *
 * Health evidence is stored per hook in a non-autoloaded option, so one worker's record cannot
 * overwrite another's and no schema migration is needed. A completion is recorded only when the
 * whole hook finishes; an exception or fatal error leaves a running marker that shutdown finalises
 * as an interrupted attempt, never as a success. Pending counts are bounded aggregate reads and an
 * unreadable queue is reported as unavailable rather than zero.
 */
final class WorkerHealthService {
    public const OPTION_PREFIX = 'dzn_worker_health_';
    public const INSTALLED_OPTION = 'dzn_worker_health_installed_at';
    public const STALL_AFTER_SECONDS = 900;
    public const MIN_FRESHNESS_SECONDS = 900;
    public const MIN_SCHEDULE_GRACE_SECONDS = 300;
    private static bool $registered = false;

    /**
     * Descriptor list for every recurring worker registered by the plugin. One-off event hooks are
     * intentionally excluded because they have no cadence or scheduled inventory entry.
     *
     * @return array<string,array{label:string,domain:string,hook:string,interval:int,pending:?callable}>
     */
    public static function definitions(): array {
        return array(
            'recording.reconcile' => array('label' => 'Recording reconciliation', 'domain' => 'Classes', 'hook' => RecordingReconciliationWorker::HOOK, 'interval' => 300, 'pending' => null),
            'consent.lifecycle' => array('label' => 'Consent lifecycle processing', 'domain' => 'Policies', 'hook' => ConsentLifecycleWorker::CRON_HOOK, 'interval' => 3600, 'pending' => array(self::class, 'pendingConsentJobs')),
            'attendance.escalation' => array('label' => 'Attendance escalation', 'domain' => 'Classes', 'hook' => AttendanceEscalationWorker::CRON_HOOK, 'interval' => 3600, 'pending' => null),
            'teacher.invitation_delivery' => array('label' => 'Teacher invitation delivery', 'domain' => 'Enrolment', 'hook' => TeacherInvitationDeliveryWorker::HOOK, 'interval' => 300, 'pending' => array(self::class, 'pendingTeacherInvitations')),
            'notifications.dispatch' => array('label' => 'Durable notification dispatch', 'domain' => 'Notifications', 'hook' => NotificationWorkerBootstrap::HOOK, 'interval' => 300, 'pending' => array(self::class, 'pendingNotifications')),
            'lesson.reschedule' => array('label' => 'Lesson reschedule dispatch', 'domain' => 'Classes', 'hook' => LessonRescheduleWorker::HOOK, 'interval' => 300, 'pending' => array(self::class, 'pendingLessonReschedule')),
            'booking.calendar_projection' => array('label' => 'Booking calendar projection', 'domain' => 'Booking', 'hook' => BookingCalendarProjectionWorker::HOOK, 'interval' => 120, 'pending' => null),
            'whatsapp.booking_groups' => array('label' => 'WhatsApp booking groups', 'domain' => 'Integrations', 'hook' => WhatsAppBookingGroupWorker::HOOK, 'interval' => 120, 'pending' => null),
            'chatgpt.ads_conversions' => array('label' => 'ChatGPT Ads conversions', 'domain' => 'Integrations', 'hook' => ChatGptAdsConversionWorker::HOOK, 'interval' => 3600, 'pending' => null),
            'booking.student_notification' => array('label' => 'Booking student notifications', 'domain' => 'Notifications', 'hook' => BookingStudentNotificationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingStudentNotifications')),
            'booking.allocation' => array('label' => 'Booking allocation offers', 'domain' => 'Booking', 'hook' => BookingAllocationWorker::HOOK, 'interval' => 120, 'pending' => null),
            'booking.allocation_notification' => array('label' => 'Booking allocation notifications', 'domain' => 'Notifications', 'hook' => BookingAllocationNotificationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingAllocationNotifications')),
            'intro.payment_expiry' => array('label' => 'Intro payment expiry', 'domain' => 'Finance', 'hook' => IntroPaymentExpiryWorker::HOOK, 'interval' => 120, 'pending' => null),
            'booking.cancellation_retraction' => array('label' => 'Booking cancellation retraction', 'domain' => 'Booking', 'hook' => BookingCancellationRetractionWorker::HOOK, 'interval' => 120, 'pending' => null),
            'google.workspace' => array('label' => 'Google Workspace projection', 'domain' => 'Integrations', 'hook' => GoogleWorkspaceWorker::HOOK, 'interval' => 300, 'pending' => null),
            'google.calendar_projection' => array('label' => 'Google Calendar projection', 'domain' => 'Integrations', 'hook' => GoogleCalendarProjectionWorker::HOOK, 'interval' => 300, 'pending' => null),
            'post_intro.activation' => array('label' => 'Post-intro activation', 'domain' => 'Enrolment', 'hook' => PostIntroActivationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingPostIntroJobs')),
            'direct_term.activation' => array('label' => 'Direct-term activation', 'domain' => 'Enrolment', 'hook' => DirectTermActivationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingDirectTermJobs')),
            'lesson.completion_automation' => array('label' => 'Lesson completion automation', 'domain' => 'Classes', 'hook' => LessonCompletionAutomationWorker::HOOK, 'interval' => 300, 'pending' => null),
            'intro.completion_deadline' => array('label' => 'Intro completion deadline', 'domain' => 'Classes', 'hook' => IntroCompletionDeadlineWorker::HOOK, 'interval' => 300, 'pending' => null),
            'lesson.reminder' => array('label' => 'Lesson reminders', 'domain' => 'Notifications', 'hook' => LessonReminderWorker::HOOK, 'interval' => 120, 'pending' => null),
            'intro.reminder' => array('label' => 'Intro reminders', 'domain' => 'Notifications', 'hook' => IntroReminderWorker::HOOK, 'interval' => 120, 'pending' => null),
            'renewal.reminder' => array('label' => 'Renewal reminders', 'domain' => 'Notifications', 'hook' => RenewalReminderWorker::HOOK, 'interval' => 86400, 'pending' => null),
            'post_intro.survey' => array('label' => 'Post-intro surveys', 'domain' => 'Notifications', 'hook' => PostIntroSurveyWorker::HOOK, 'interval' => 86400, 'pending' => null),
            'teacher_statement.email' => array('label' => 'Teacher statement email', 'domain' => 'Finance', 'hook' => TeacherStatementEmailWorker::HOOK, 'interval' => 3600, 'pending' => null),
            'teacher_statement.schedule' => array('label' => 'Teacher statement schedule', 'domain' => 'Finance', 'hook' => TeacherStatementScheduleService::HOOK, 'interval' => 86400, 'pending' => null),
            'finance.notification' => array('label' => 'Finance notifications', 'domain' => 'Finance', 'hook' => FinanceNotificationService::HOOK, 'interval' => 3600, 'pending' => null),
            'finance.outbox_intent' => array('label' => 'Finance outbox intent disposition', 'domain' => 'Finance', 'hook' => FinanceOutboxIntentDispositionService::HOOK, 'interval' => 3600, 'pending' => array(self::class, 'pendingOutbox')),
            'renewal.automation' => array('label' => 'Renewal automation', 'domain' => 'Enrolment', 'hook' => RenewalAutomationWorker::HOOK, 'interval' => 120, 'pending' => null),
        );
    }

    /** Attach start/completion wrappers around every recurring worker hook. */
    public static function register(): void {
        if (self::$registered) return;
        self::$registered = true;
        if (function_exists('get_option') && function_exists('update_option')) {
            $installed = (int) get_option(self::INSTALLED_OPTION, 0);
            if ($installed <= 0) update_option(self::INSTALLED_OPTION, time(), false);
        }
        if (!function_exists('add_action')) return;
        foreach (self::definitions() as $definition) {
            $hook = (string) $definition['hook'];
            add_action($hook, static function () use ($hook): void { self::begin($hook); }, PHP_INT_MIN);
            add_action($hook, static function () use ($hook): void { self::complete($hook); }, PHP_INT_MAX);
        }
    }

    public static function begin(string $hook, ?int $at = null): void {
        $now = $at ?? time();
        $read = self::readRecord($hook);
        $record = $read['record'];
        $token = bin2hex(random_bytes(12));
        $record['last_started_at'] = $now;
        $record['running_since'] = $now;
        $record['running_token'] = $token;
        self::writeRecord($hook, $record);
        if (function_exists('register_shutdown_function')) {
            register_shutdown_function(static function () use ($hook, $token): void {
                self::interrupted($hook, $token);
            });
        }
    }

    public static function complete(string $hook, ?int $at = null): void {
        $now = $at ?? time();
        $read = self::readRecord($hook);
        $record = $read['record'];
        $duration = null;
        if ($record['running_since'] > 0) {
            $duration = max(0, ($now - $record['running_since']) * 1000);
        }
        $record['last_success_at'] = $now;
        $record['last_duration_ms'] = $duration === null ? 0 : $duration;
        $record['last_outcome'] = 'success';
        $record['last_error_code'] = '';
        $record['consecutive_failures'] = 0;
        $record['running_since'] = 0;
        $record['running_token'] = '';
        $record['run_count'] = $record['run_count'] + 1;
        self::writeRecord($hook, $record);
    }

    /** Finalise an execution whose request ended without reaching the completion wrapper. */
    public static function interrupted(string $hook, string $token, ?int $at = null): void {
        $read = self::readRecord($hook);
        if ($read['corrupt']) return;
        $record = $read['record'];
        if ($record['running_token'] === '' || !hash_equals($record['running_token'], $token)) return;
        $record['last_failure_at'] = $at ?? time();
        $record['last_outcome'] = 'interrupted';
        $record['last_error_code'] = 'worker_interrupted';
        $record['consecutive_failures'] = $record['consecutive_failures'] + 1;
        $record['running_since'] = 0;
        $record['running_token'] = '';
        self::writeRecord($hook, $record);
    }

    /** @return array<int,array<string,mixed>> */
    public function inventory(?int $now = null): array {
        $now = $now ?? time();
        $installedAt = 0;
        if (function_exists('get_option')) $installedAt = (int) get_option(self::INSTALLED_OPTION, 0);
        $rows = array();
        foreach (self::definitions() as $id => $definition) {
            $hook = (string) $definition['hook'];
            $interval = max(60, (int) $definition['interval']);
            $read = self::readRecord($hook);
            $record = $read['record'];
            $scheduledNext = null;
            if (function_exists('wp_next_scheduled')) {
                $scheduled = wp_next_scheduled($hook);
                if (is_numeric($scheduled) && (int) $scheduled > 0) $scheduledNext = (int) $scheduled;
            }
            $evaluated = self::evaluate($record, $read['corrupt'], $now, $interval, $scheduledNext, $installedAt);
            $pendingApplicable = is_callable($definition['pending'] ?? null);
            $pendingReadable = true;
            $pendingCount = null;
            $oldestPending = null;
            if ($pendingApplicable) {
                try {
                    $pending = call_user_func($definition['pending']);
                    $pendingCount = isset($pending[0]) ? max(0, (int) $pending[0]) : 0;
                    $oldestPending = isset($pending[1]) && $pending[1] !== null && $pending[1] !== '' ? (string) $pending[1] : null;
                } catch (\Throwable $error) {
                    $pendingReadable = false;
                    $pendingCount = null;
                    $oldestPending = null;
                }
            }
            $rows[] = array(
                'id' => (string) $id,
                'label' => (string) $definition['label'],
                'domain' => (string) $definition['domain'],
                'hook' => $hook,
                'cadence_seconds' => $interval,
                'cadence_label' => self::cadenceLabel($interval),
                'next_scheduled' => $scheduledNext,
                'next_scheduled_at' => self::date($scheduledNext),
                'last_started' => $record['last_started_at'] > 0 ? $record['last_started_at'] : null,
                'last_started_at' => self::date($record['last_started_at']),
                'last_success' => $record['last_success_at'] > 0 ? $record['last_success_at'] : null,
                'last_success_at' => self::date($record['last_success_at']),
                'last_failure_at' => self::date($record['last_failure_at']),
                'duration_ms' => $record['last_success_at'] > 0 ? $record['last_duration_ms'] : null,
                'consecutive_failures' => $record['consecutive_failures'],
                'last_error_code' => $record['last_error_code'],
                'state' => $evaluated[0],
                'detail' => $evaluated[1],
                'pending_applicable' => $pendingApplicable,
                'pending_readable' => $pendingReadable,
                'pending_count' => $pendingCount,
                'oldest_pending_at' => $oldestPending,
            );
        }
        return $rows;
    }

    /**
     * @return array{total:int,healthy:int,running:int,awaiting_first_run:int,not_scheduled:int,overdue:int,stale:int,failed:int,stalled:int,unscheduled:int,unknown:int,attention:int,attention_ids:array<int,string>,stalled_ids:array<int,string>,failed_ids:array<int,string>,pending_unreadable:int,pending_unreadable_ids:array<int,string>,total_pending:int,oldest_pending_at:?string}
     */
    public function summary(?int $now = null): array {
        $rows = $this->inventory($now);
        $states = array('healthy', 'running', 'awaiting_first_run', 'not_scheduled', 'overdue', 'stale', 'failed', 'stalled', 'unscheduled', 'unknown');
        $summary = array('total' => count($rows), 'attention' => 0, 'attention_ids' => array(), 'stalled_ids' => array(), 'failed_ids' => array(), 'pending_unreadable' => 0, 'pending_unreadable_ids' => array(), 'total_pending' => 0, 'oldest_pending_at' => null);
        foreach ($states as $state) $summary[$state] = 0;
        foreach ($rows as $row) {
            $state = (string) $row['state'];
            if (isset($summary[$state])) $summary[$state]++;
            if ($row['pending_applicable'] && $row['pending_readable'] && $row['pending_count'] !== null) {
                $summary['total_pending'] += (int) $row['pending_count'];
            }
            if ($row['pending_applicable'] && !$row['pending_readable']) {
                $summary['pending_unreadable']++;
                $summary['pending_unreadable_ids'][] = (string) $row['id'];
            }
            if ($row['oldest_pending_at'] !== null && ($summary['oldest_pending_at'] === null || strcmp((string) $row['oldest_pending_at'], (string) $summary['oldest_pending_at']) < 0)) {
                $summary['oldest_pending_at'] = (string) $row['oldest_pending_at'];
            }
            if (in_array($state, array('overdue', 'stale', 'failed', 'stalled', 'unscheduled', 'unknown'), true)) {
                $summary['attention']++;
                $summary['attention_ids'][] = (string) $row['id'];
            }
            if ($state === 'stalled') $summary['stalled_ids'][] = (string) $row['id'];
            if ($state === 'failed') $summary['failed_ids'][] = (string) $row['id'];
        }
        return $summary;
    }

    /** @return array{corrupt:bool,record:array<string,mixed>} */
    private static function readRecord(string $hook): array {
        $default = array(
            'last_started_at' => 0,
            'last_success_at' => 0,
            'last_failure_at' => 0,
            'last_duration_ms' => 0,
            'last_outcome' => '',
            'last_error_code' => '',
            'consecutive_failures' => 0,
            'running_since' => 0,
            'running_token' => '',
            'run_count' => 0,
        );
        if (!function_exists('get_option')) return array('corrupt' => false, 'record' => $default);
        $raw = get_option(self::optionKey($hook), false);
        if ($raw === false || $raw === null) return array('corrupt' => false, 'record' => $default);
        if (!is_array($raw)) return array('corrupt' => true, 'record' => $default);
        return array(
            'corrupt' => false,
            'record' => array(
                'last_started_at' => max(0, (int) ($raw['last_started_at'] ?? 0)),
                'last_success_at' => max(0, (int) ($raw['last_success_at'] ?? 0)),
                'last_failure_at' => max(0, (int) ($raw['last_failure_at'] ?? 0)),
                'last_duration_ms' => max(0, (int) ($raw['last_duration_ms'] ?? 0)),
                'last_outcome' => in_array((string) ($raw['last_outcome'] ?? ''), array('success', 'interrupted'), true) ? (string) $raw['last_outcome'] : '',
                'last_error_code' => preg_replace('/[^a-z0-9_]+/', '_', strtolower((string) ($raw['last_error_code'] ?? ''))) ?? '',
                'consecutive_failures' => max(0, (int) ($raw['consecutive_failures'] ?? 0)),
                'running_since' => max(0, (int) ($raw['running_since'] ?? 0)),
                'running_token' => (string) ($raw['running_token'] ?? ''),
                'run_count' => max(0, (int) ($raw['run_count'] ?? 0)),
            ),
        );
    }

    /** @param array<string,mixed> $record */
    private static function writeRecord(string $hook, array $record): void {
        if (!function_exists('update_option')) return;
        update_option(self::optionKey($hook), $record, false);
    }

    private static function optionKey(string $hook): string {
        $safe = preg_replace('/[^a-z0-9_]+/', '_', strtolower($hook)) ?? 'worker';
        return substr(self::OPTION_PREFIX . trim($safe, '_'), 0, 191);
    }

    /**
     * @param array<string,mixed> $record
     * @return array{0:string,1:string}
     */
    private static function evaluate(array $record, bool $corrupt, int $now, int $interval, ?int $scheduledNext, int $installedAt): array {
        if ($corrupt) return array('unknown', 'Worker health evidence is unreadable and will be replaced on the next run.');
        if ($record['running_since'] > 0) {
            if ($now - $record['running_since'] > self::STALL_AFTER_SECONDS) {
                return array('stalled', 'Execution started at ' . self::date($record['running_since']) . ' UTC and has not completed within ' . self::STALL_AFTER_SECONDS . ' seconds.');
            }
            return array('running', 'Execution started at ' . self::date($record['running_since']) . ' UTC and is in progress.');
        }
        $grace = max(self::MIN_SCHEDULE_GRACE_SECONDS, min($interval, 3600));
        if ($scheduledNext !== null && $scheduledNext < $now - $grace) {
            return array('overdue', 'Next scheduled run was due ' . self::date($scheduledNext) . ' UTC and is overdue.');
        }
        if ((string) $record['last_outcome'] === 'interrupted') {
            return array('failed', 'Last attempt ended without completion at ' . self::date($record['last_failure_at']) . ' UTC (' . $record['last_error_code'] . ').');
        }
        if ($record['last_success_at'] === 0 && $record['last_failure_at'] === 0) {
            if ($scheduledNext === null) return array('not_scheduled', 'No recurring schedule is registered for this hook.');
            if ($installedAt > 0 && $now - $installedAt > max(2 * $interval, self::MIN_FRESHNESS_SECONDS)) {
                return array('overdue', 'No execution has been recorded since worker health monitoring started at ' . self::date($installedAt) . ' UTC.');
            }
            return array('awaiting_first_run', 'Scheduled for ' . self::date($scheduledNext) . ' UTC; no completed run has been recorded yet.');
        }
        if ($scheduledNext === null) {
            $last = $record['last_success_at'] > 0 ? $record['last_success_at'] : $record['last_failure_at'];
            return array('unscheduled', 'Last activity at ' . self::date($last) . ' UTC, but no next run is scheduled.');
        }
        if ($record['last_success_at'] === 0) {
            return array('failed', 'No successful completion has been recorded; last attempt failed at ' . self::date($record['last_failure_at']) . ' UTC.');
        }
        $staleAfter = max(2 * $interval, self::MIN_FRESHNESS_SECONDS);
        if ($now - $record['last_success_at'] > $staleAfter) {
            return array('stale', 'Last successful completion was ' . self::date($record['last_success_at']) . ' UTC, older than ' . $staleAfter . ' seconds.');
        }
        return array('healthy', 'Last completed at ' . self::date($record['last_success_at']) . ' UTC in ' . (int) $record['last_duration_ms'] . ' ms.');
    }

    private static function date(?int $timestamp): ?string {
        return $timestamp !== null && $timestamp > 0 ? gmdate('Y-m-d H:i:s', $timestamp) : null;
    }

    private static function cadenceLabel(int $seconds): string {
        if ($seconds === 60) return 'Every minute';
        if ($seconds % 86400 === 0) return 'Every ' . (int) ($seconds / 86400) . ' day' . ($seconds === 86400 ? '' : 's');
        if ($seconds % 3600 === 0) return 'Every ' . (int) ($seconds / 3600) . ' hour' . ($seconds === 3600 ? '' : 's');
        if ($seconds % 60 === 0) return 'Every ' . (int) ($seconds / 60) . ' minute' . ($seconds === 60 ? '' : 's');
        return 'Every ' . $seconds . ' seconds';
    }

    /** @return array{0:int,1:?string} */
    private static function pendingQuery(string $table, string $where): array {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix) || !method_exists($wpdb, 'get_var')) {
            throw new \RuntimeException('pending database unavailable');
        }
        $from = $wpdb->prefix . 'dzn_' . $table;
        $count = $wpdb->get_var("SELECT COUNT(*) FROM {$from} WHERE {$where}");
        if (($wpdb->last_error ?? '') !== '') throw new \RuntimeException('pending query failed');
        $oldest = $wpdb->get_var("SELECT MIN(created_at) FROM {$from} WHERE {$where}");
        if (($wpdb->last_error ?? '') !== '') throw new \RuntimeException('pending query failed');
        return array((int) $count, $oldest === null || $oldest === '' ? null : (string) $oldest);
    }

    /** @return array{0:int,1:?string} */
    public static function pendingConsentJobs(): array {
        return self::pendingQuery('consent_processing_jobs', "state IN ('pending','leased','retry')");
    }

    /** @return array{0:int,1:?string} */
    public static function pendingTeacherInvitations(): array {
        return self::pendingQuery('platform_outbox', "event_type='teacher_invitation.delivery_requested' AND status='pending'");
    }

    /** @return array{0:int,1:?string} */
    public static function pendingNotifications(): array {
        return self::pendingQuery('notifications', "state IN ('scheduled','queued','retryable')");
    }

    /** @return array{0:int,1:?string} */
    public static function pendingLessonReschedule(): array {
        return self::pendingQuery('lesson_reschedule_notifications', "state IN ('queued','retry')");
    }

    /** @return array{0:int,1:?string} */
    public static function pendingStudentNotifications(): array {
        return self::pendingQuery('booking_request_student_notifications', "state IN ('queued','retryable','sending')");
    }

    /** @return array{0:int,1:?string} */
    public static function pendingAllocationNotifications(): array {
        return self::pendingQuery('booking_allocation_notifications', "state IN ('queued','retryable','sending')");
    }

    /** @return array{0:int,1:?string} */
    public static function pendingPostIntroJobs(): array {
        return self::pendingQuery('post_intro_activation_jobs', "state IN ('pending','scheduled','retry')");
    }

    /** @return array{0:int,1:?string} */
    public static function pendingDirectTermJobs(): array {
        return self::pendingQuery('direct_term_activation_jobs', "state IN ('pending','scheduled','retry')");
    }

    /** @return array{0:int,1:?string} */
    public static function pendingOutbox(): array {
        return self::pendingQuery('platform_outbox', "status='pending' AND event_type IN ('TEACHER_STATEMENT_ISSUED','TEACHER_STATEMENT_SUPERSEDED','FINANCE_RECONCILIATION_EXCEPTION_RAISED')");
    }
}
