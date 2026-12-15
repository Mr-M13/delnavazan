<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics;

use Delnavazan\Platform\Core\Application\AttendanceEscalationWorker;
use Delnavazan\Platform\Core\Application\ConsentLifecycleWorker;
use Delnavazan\Platform\Core\Application\Finance\FinanceNotificationService;
use Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService;
use Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService;
use Delnavazan\Platform\Core\Application\PortalNotificationRecorder;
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
use Delnavazan\Platform\Integrations\Notifications\NotificationRuntimeFactory;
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
 * Evidence is stored per hook in a non-autoloaded option and every read-modify-write is serialized
 * with a database advisory lock, so overlapping requests cannot overwrite one another. Each run is
 * bound to its own token; completion and shutdown finalization update only that token's active run
 * and keep the run's own start time for duration. Callback completion is recorded separately from
 * worker outcome: controlled failure signals emitted during the callback fail the attempt even when
 * the callback returns normally. Pending reads fetch at most a bounded number of index-ordered rows
 * and report whether the queue sample was truncated.
 */
final class WorkerHealthService {
    public const OPTION_PREFIX = 'dzn_worker_health_';
    public const INSTALLED_OPTION = 'dzn_worker_health_installed_at';
    public const STALL_AFTER_SECONDS = 900;
    public const MIN_FRESHNESS_SECONDS = 900;
    public const MIN_SCHEDULE_GRACE_SECONDS = 300;
    public const PENDING_ROW_LIMIT = 500;
    private static bool $registered = false;
    /** @var array<string,array<int,string>> */
    private static array $activeStacks = array();

    /**
     * Descriptor list for every recurring worker registered by the plugin. Optional workers are
     * intentionally disabled unless their own enablement condition is satisfied; all others are
     * required and a missing schedule is an attention state.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function definitions(): array {
        return array(
            'recording.reconcile' => array('label' => 'Recording reconciliation', 'domain' => 'Classes', 'hook' => RecordingReconciliationWorker::HOOK, 'interval' => 300, 'pending' => null, 'failure_actions' => array('dzn_recording_reconcile_failed')),
            'consent.lifecycle' => array('label' => 'Consent lifecycle processing', 'domain' => 'Policies', 'hook' => ConsentLifecycleWorker::CRON_HOOK, 'interval' => 3600, 'pending' => array(self::class, 'pendingConsentJobs'), 'failure_actions' => array('dzn_consent_processing_failed')),
            'attendance.escalation' => array('label' => 'Attendance escalation', 'domain' => 'Classes', 'hook' => AttendanceEscalationWorker::CRON_HOOK, 'interval' => 3600, 'pending' => null, 'failure_actions' => array('dzn_attendance_escalation_failed')),
            'teacher.invitation_delivery' => array('label' => 'Teacher invitation delivery', 'domain' => 'Enrolment', 'hook' => TeacherInvitationDeliveryWorker::HOOK, 'interval' => 300, 'pending' => array(self::class, 'pendingTeacherInvitations'), 'failure_actions' => array()),
            'notifications.dispatch' => array('label' => 'Durable notification dispatch', 'domain' => 'Notifications', 'hook' => NotificationWorkerBootstrap::HOOK, 'interval' => 300, 'pending' => array(self::class, 'pendingNotifications'), 'failure_actions' => array(), 'optional' => true, 'enabled' => array(self::class, 'notificationDispatchEnabled'), 'disabled_reason' => 'Notification dispatch is scheduled only in configured staging/production.'),
            'lesson.reschedule' => array('label' => 'Lesson reschedule dispatch', 'domain' => 'Classes', 'hook' => LessonRescheduleWorker::HOOK, 'interval' => 300, 'pending' => array(self::class, 'pendingLessonReschedule'), 'failure_actions' => array('dzn_lesson_reschedule_notification_failed', 'dzn_lesson_reschedule_calendar_failed')),
            'booking.calendar_projection' => array('label' => 'Booking calendar projection', 'domain' => 'Booking', 'hook' => BookingCalendarProjectionWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_booking_calendar_projection_failed')),
            'whatsapp.booking_groups' => array('label' => 'WhatsApp booking groups', 'domain' => 'Integrations', 'hook' => WhatsAppBookingGroupWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_whatsapp_booking_group_failed')),
            'chatgpt.ads_conversions' => array('label' => 'ChatGPT Ads conversions', 'domain' => 'Integrations', 'hook' => ChatGptAdsConversionWorker::HOOK, 'interval' => 3600, 'pending' => null, 'failure_actions' => array()),
            'booking.student_notification' => array('label' => 'Booking student notifications', 'domain' => 'Notifications', 'hook' => BookingStudentNotificationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingStudentNotifications'), 'failure_actions' => array('dzn_booking_student_notification_failed')),
            'booking.allocation' => array('label' => 'Booking allocation offers', 'domain' => 'Booking', 'hook' => BookingAllocationWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_booking_allocation_failed', 'dzn_booking_allocation_notification_failed')),
            'booking.allocation_notification' => array('label' => 'Booking allocation notifications', 'domain' => 'Notifications', 'hook' => BookingAllocationNotificationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingAllocationNotifications'), 'failure_actions' => array('dzn_booking_allocation_notification_failed', 'dzn_booking_allocation_sms_failed')),
            'intro.payment_expiry' => array('label' => 'Intro payment expiry', 'domain' => 'Finance', 'hook' => IntroPaymentExpiryWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_intro_payment_expiry_failed')),
            'booking.cancellation_retraction' => array('label' => 'Booking cancellation retraction', 'domain' => 'Booking', 'hook' => BookingCancellationRetractionWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_booking_cancellation_retraction_failed')),
            'google.workspace' => array('label' => 'Google Workspace projection', 'domain' => 'Integrations', 'hook' => GoogleWorkspaceWorker::HOOK, 'interval' => 300, 'pending' => null, 'failure_actions' => array('dzn_meet_reconciliation_failed', 'dzn_meet_configuration_failed', 'dzn_meet_attendance_reconciliation_failed')),
            'google.calendar_projection' => array('label' => 'Google Calendar projection', 'domain' => 'Integrations', 'hook' => GoogleCalendarProjectionWorker::HOOK, 'interval' => 300, 'pending' => null, 'failure_actions' => array('dzn_google_calendar_projection_dispatch_failed')),
            'post_intro.activation' => array('label' => 'Post-intro activation', 'domain' => 'Enrolment', 'hook' => PostIntroActivationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingPostIntroJobs'), 'failure_actions' => array('dzn_post_intro_activation_failed')),
            'direct_term.activation' => array('label' => 'Direct-term activation', 'domain' => 'Enrolment', 'hook' => DirectTermActivationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingDirectTermJobs'), 'failure_actions' => array('dzn_direct_term_activation_failed')),
            'lesson.completion_automation' => array('label' => 'Lesson completion automation', 'domain' => 'Classes', 'hook' => LessonCompletionAutomationWorker::HOOK, 'interval' => 300, 'pending' => null, 'failure_actions' => array('dzn_lesson_completion_automation_failed')),
            'intro.completion_deadline' => array('label' => 'Intro completion deadline', 'domain' => 'Classes', 'hook' => IntroCompletionDeadlineWorker::HOOK, 'interval' => 300, 'pending' => null, 'failure_actions' => array('dzn_intro_completion_deadline_failed', 'dzn_intro_completion_deadline_audit_failed')),
            'lesson.reminder' => array('label' => 'Lesson reminders', 'domain' => 'Notifications', 'hook' => LessonReminderWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_lesson_reminder_failed')),
            'intro.reminder' => array('label' => 'Intro reminders', 'domain' => 'Notifications', 'hook' => IntroReminderWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_intro_reminder_failed')),
            'renewal.reminder' => array('label' => 'Renewal reminders', 'domain' => 'Notifications', 'hook' => RenewalReminderWorker::HOOK, 'interval' => 86400, 'pending' => null, 'failure_actions' => array('dzn_renewal_reminder_failed')),
            'post_intro.survey' => array('label' => 'Post-intro surveys', 'domain' => 'Notifications', 'hook' => PostIntroSurveyWorker::HOOK, 'interval' => 86400, 'pending' => null, 'failure_actions' => array('dzn_post_intro_survey_enqueue_failed')),
            'portal.notification_retention' => array('label' => 'Portal notification retention', 'domain' => 'Notifications', 'hook' => PortalNotificationRecorder::RETENTION_HOOK, 'interval' => 86400, 'pending' => null, 'failure_actions' => array('dzn_portal_notification_retention_failed')),
            'teacher_statement.email' => array('label' => 'Teacher statement email', 'domain' => 'Finance', 'hook' => TeacherStatementEmailWorker::HOOK, 'interval' => 3600, 'pending' => null, 'failure_actions' => array()),
            'teacher_statement.schedule' => array('label' => 'Teacher statement schedule', 'domain' => 'Finance', 'hook' => TeacherStatementScheduleService::HOOK, 'interval' => 86400, 'pending' => null, 'failure_actions' => array(), 'optional' => true, 'enabled' => array(self::class, 'statementDraftEnabled'), 'disabled_reason' => 'Statement draft scheduling is disabled by its option.'),
            'finance.notification' => array('label' => 'Finance notifications', 'domain' => 'Finance', 'hook' => FinanceNotificationService::HOOK, 'interval' => 3600, 'pending' => null, 'failure_actions' => array()),
            'finance.outbox_intent' => array('label' => 'Finance outbox intent disposition', 'domain' => 'Finance', 'hook' => FinanceOutboxIntentDispositionService::HOOK, 'interval' => 3600, 'pending' => array(self::class, 'pendingOutbox'), 'failure_actions' => array()),
            'renewal.automation' => array('label' => 'Renewal automation', 'domain' => 'Enrolment', 'hook' => RenewalAutomationWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_renewal_automation_failed')),
        );
    }

    /** Attach start/completion wrappers and controlled failure-signal listeners. */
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
            add_action($hook, static function () use ($hook): void {
                $token = self::begin($hook);
                self::$activeStacks[$hook][] = $token;
            }, PHP_INT_MIN);
            add_action($hook, static function () use ($hook): void {
                $stack = self::$activeStacks[$hook] ?? array();
                $token = array_pop($stack);
                if ($stack === array()) unset(self::$activeStacks[$hook]);
                else self::$activeStacks[$hook] = $stack;
                if (is_string($token) && $token !== '') self::complete($hook, $token);
            }, PHP_INT_MAX);
            foreach ((array) ($definition['failure_actions'] ?? array()) as $failureAction) {
                $failureAction = (string) $failureAction;
                add_action($failureAction, static function () use ($hook, $failureAction): void {
                    self::recordFailureSignal($hook, $failureAction);
                }, 10, 1);
            }
        }
    }

    public static function begin(string $hook, ?int $at = null): string {
        $now = $at ?? time();
        $token = bin2hex(random_bytes(12));
        self::withHookLock($hook, static function () use ($hook, $token, $now): void {
            $read = self::readRecord($hook);
            $record = $read['record'];
            $record['last_started_at'] = $now;
            $record['active_runs'][$token] = array('started_at' => $now, 'failure_code' => '', 'failure_at' => 0);
            self::writeRecord($hook, $record);
        });
        if (function_exists('register_shutdown_function')) {
            register_shutdown_function(static function () use ($hook, $token): void {
                self::interrupted($hook, $token);
            });
        }
        return $token;
    }

    public static function complete(string $hook, string $token, ?int $at = null): void {
        $now = $at ?? time();
        self::withHookLock($hook, static function () use ($hook, $token, $now): void {
            $read = self::readRecord($hook);
            if ($read['corrupt']) return;
            $record = $read['record'];
            if (!isset($record['active_runs'][$token])) return;
            $run = $record['active_runs'][$token];
            unset($record['active_runs'][$token]);
            $duration = max(0, ($now - (int) $run['started_at']) * 1000);
            $failureCode = (string) ($run['failure_code'] ?? '');
            $record['last_callback_completed_at'] = $now;
            $record['callback_completions']++;
            $record['last_duration_ms'] = $duration;
            if ($failureCode !== '') {
                $record['last_outcome'] = 'failed';
                $record['last_worker_outcome'] = 'failed';
                $record['last_failure_at'] = $now;
                $record['last_failure_error_code'] = $failureCode;
                $record['last_error_code'] = $failureCode;
                $record['consecutive_failures']++;
            } else {
                $record['last_outcome'] = 'success';
                $record['last_worker_outcome'] = 'success';
                $record['last_success_at'] = $now;
                $record['last_error_code'] = '';
                $record['consecutive_failures'] = 0;
                $record['run_count']++;
            }
            self::writeRecord($hook, $record);
        });
    }

    /** Finalise an execution whose request ended without reaching the completion wrapper. */
    public static function interrupted(string $hook, string $token, ?int $at = null): void {
        $now = $at ?? time();
        self::withHookLock($hook, static function () use ($hook, $token, $now): void {
            $read = self::readRecord($hook);
            if ($read['corrupt']) return;
            $record = $read['record'];
            if (!isset($record['active_runs'][$token])) return;
            unset($record['active_runs'][$token]);
            $record['last_failure_at'] = $now;
            $record['last_outcome'] = 'interrupted';
            $record['last_worker_outcome'] = 'interrupted';
            $record['last_failure_error_code'] = 'worker_interrupted';
            $record['last_error_code'] = 'worker_interrupted';
            $record['consecutive_failures']++;
            self::writeRecord($hook, $record);
        });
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
            $disabled = false;
            if (!empty($definition['optional'])) {
                $enabled = true;
                if (isset($definition['enabled']) && is_callable($definition['enabled'])) {
                    try { $enabled = (bool) call_user_func($definition['enabled']); }
                    catch (\Throwable $error) { $enabled = true; }
                }
                $disabled = !$enabled;
            }
            $evaluated = self::evaluate(
                $record,
                $read['corrupt'],
                $now,
                $interval,
                $scheduledNext,
                $installedAt,
                $disabled,
                (string) ($definition['disabled_reason'] ?? 'Intentionally disabled.')
            );
            $pendingApplicable = is_callable($definition['pending'] ?? null);
            $pendingReadable = true;
            $pendingCount = null;
            $oldestPending = null;
            $pendingTruncated = false;
            if ($pendingApplicable) {
                try {
                    $pending = call_user_func($definition['pending']);
                    $pendingCount = isset($pending[0]) ? max(0, (int) $pending[0]) : 0;
                    $oldestPending = isset($pending[1]) && $pending[1] !== null && $pending[1] !== '' ? (string) $pending[1] : null;
                    $pendingTruncated = !empty($pending[2]);
                } catch (\Throwable $error) {
                    $pendingReadable = false;
                    $pendingCount = null;
                    $oldestPending = null;
                    $pendingTruncated = false;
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
                'last_callback_completed_at' => self::date($record['last_callback_completed_at']),
                'last_outcome' => (string) $record['last_outcome'],
                'last_worker_outcome' => (string) $record['last_worker_outcome'],
                'last_failure_error_code' => (string) $record['last_failure_error_code'],
                'duration_ms' => $record['last_callback_completed_at'] > 0 ? $record['last_duration_ms'] : null,
                'consecutive_failures' => $record['consecutive_failures'],
                'last_error_code' => $record['last_error_code'],
                'active_run_count' => count($record['active_runs']),
                'state' => $evaluated[0],
                'detail' => $evaluated[1],
                'pending_applicable' => $pendingApplicable,
                'pending_readable' => $pendingReadable,
                'pending_count' => $pendingCount,
                'oldest_pending_at' => $oldestPending,
                'pending_truncated' => $pendingTruncated,
            );
        }
        return $rows;
    }

    /**
     * @return array{total:int,healthy:int,running:int,disabled:int,awaiting_first_run:int,overdue:int,stale:int,failed:int,stalled:int,missing_schedule:int,unknown:int,attention:int,attention_ids:array<int,string>,stalled_ids:array<int,string>,failed_ids:array<int,string>,pending_unreadable:int,pending_unreadable_ids:array<int,string>,pending_truncated:int,pending_truncated_ids:array<int,string>,total_pending:int,oldest_pending_at:?string}
     */
    public function summary(?int $now = null): array {
        $rows = $this->inventory($now);
        $states = array('healthy', 'running', 'disabled', 'awaiting_first_run', 'overdue', 'stale', 'failed', 'stalled', 'missing_schedule', 'unknown');
        $summary = array('total' => count($rows), 'attention' => 0, 'attention_ids' => array(), 'stalled_ids' => array(), 'failed_ids' => array(), 'pending_unreadable' => 0, 'pending_unreadable_ids' => array(), 'pending_truncated' => 0, 'pending_truncated_ids' => array(), 'total_pending' => 0, 'oldest_pending_at' => null);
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
            if (!empty($row['pending_truncated'])) {
                $summary['pending_truncated']++;
                $summary['pending_truncated_ids'][] = (string) $row['id'];
            }
            if ($row['oldest_pending_at'] !== null && ($summary['oldest_pending_at'] === null || strcmp((string) $row['oldest_pending_at'], (string) $summary['oldest_pending_at']) < 0)) {
                $summary['oldest_pending_at'] = (string) $row['oldest_pending_at'];
            }
            if (in_array($state, array('overdue', 'stale', 'failed', 'stalled', 'missing_schedule', 'unknown'), true)) {
                $summary['attention']++;
                $summary['attention_ids'][] = (string) $row['id'];
            }
            if ($state === 'stalled') $summary['stalled_ids'][] = (string) $row['id'];
            if ($state === 'failed') $summary['failed_ids'][] = (string) $row['id'];
        }
        return $summary;
    }

    public static function notificationDispatchEnabled(): bool {
        if (!function_exists('wp_get_environment_type')) return false;
        if (!in_array(wp_get_environment_type(), array('staging', 'production'), true)) return false;
        return class_exists(NotificationRuntimeFactory::class) && NotificationRuntimeFactory::configured();
    }

    public static function statementDraftEnabled(): bool {
        return function_exists('get_option') && (string) get_option(TeacherStatementScheduleService::OPTION_ENABLED, '0') === '1';
    }

    /** @return array{corrupt:bool,record:array<string,mixed>} */
    private static function readRecord(string $hook): array {
        $default = array(
            'version' => 2,
            'last_started_at' => 0,
            'last_success_at' => 0,
            'last_failure_at' => 0,
            'last_duration_ms' => 0,
            'last_callback_completed_at' => 0,
            'last_outcome' => '',
            'last_worker_outcome' => '',
            'last_error_code' => '',
            'last_failure_error_code' => '',
            'consecutive_failures' => 0,
            'run_count' => 0,
            'callback_completions' => 0,
            'active_runs' => array(),
        );
        if (!function_exists('get_option')) return array('corrupt' => false, 'record' => $default);
        $raw = get_option(self::optionKey($hook), false);
        if ($raw === false || $raw === null) return array('corrupt' => false, 'record' => $default);
        if (!is_array($raw)) return array('corrupt' => true, 'record' => $default);
        $activeRuns = array();
        $rawRuns = is_array($raw['active_runs'] ?? null) ? $raw['active_runs'] : array();
        foreach ($rawRuns as $token => $run) {
            if (!is_string($token) || preg_match('/^[a-f0-9]{16,64}$/D', $token) !== 1 || !is_array($run)) continue;
            $started = max(0, (int) ($run['started_at'] ?? 0));
            if ($started <= 0) continue;
            $activeRuns[$token] = array(
                'started_at' => $started,
                'failure_code' => self::safeCode((string) ($run['failure_code'] ?? '')),
                'failure_at' => max(0, (int) ($run['failure_at'] ?? 0)),
            );
        }
        if ($activeRuns === array() && (int) ($raw['running_since'] ?? 0) > 0) {
            $legacyToken = (string) ($raw['running_token'] ?? '');
            if (preg_match('/^[a-f0-9]{16,64}$/D', $legacyToken) === 1) {
                $activeRuns[$legacyToken] = array('started_at' => (int) $raw['running_since'], 'failure_code' => '', 'failure_at' => 0);
            }
        }
        $outcome = in_array((string) ($raw['last_outcome'] ?? ''), array('success', 'failed', 'interrupted'), true) ? (string) $raw['last_outcome'] : '';
        $workerOutcome = in_array((string) ($raw['last_worker_outcome'] ?? ''), array('success', 'failed', 'interrupted'), true) ? (string) $raw['last_worker_outcome'] : $outcome;
        return array(
            'corrupt' => false,
            'record' => array(
                'version' => 2,
                'last_started_at' => max(0, (int) ($raw['last_started_at'] ?? 0)),
                'last_success_at' => max(0, (int) ($raw['last_success_at'] ?? 0)),
                'last_failure_at' => max(0, (int) ($raw['last_failure_at'] ?? 0)),
                'last_duration_ms' => max(0, (int) ($raw['last_duration_ms'] ?? 0)),
                'last_callback_completed_at' => max(0, (int) ($raw['last_callback_completed_at'] ?? 0)),
                'last_outcome' => $outcome,
                'last_worker_outcome' => $workerOutcome,
                'last_error_code' => self::safeCode((string) ($raw['last_error_code'] ?? '')),
                'last_failure_error_code' => self::safeCode((string) ($raw['last_failure_error_code'] ?? '')),
                'consecutive_failures' => max(0, (int) ($raw['consecutive_failures'] ?? 0)),
                'run_count' => max(0, (int) ($raw['run_count'] ?? 0)),
                'callback_completions' => max(0, (int) ($raw['callback_completions'] ?? ($raw['run_count'] ?? 0))),
                'active_runs' => $activeRuns,
            ),
        );
    }

    /** @param array<string,mixed> $record */
    private static function writeRecord(string $hook, array $record): void {
        if (!function_exists('update_option')) return;
        update_option(self::optionKey($hook), $record, false);
    }

    private static function recordFailureSignal(string $hook, string $action): void {
        $stack = self::$activeStacks[$hook] ?? array();
        $token = $stack === array() ? '' : (string) $stack[count($stack) - 1];
        if ($token === '') return;
        $code = self::safeCode($action);
        if ($code === '') $code = 'worker_failure_signal';
        self::withHookLock($hook, static function () use ($hook, $token, $code): void {
            $read = self::readRecord($hook);
            if ($read['corrupt']) return;
            $record = $read['record'];
            if (!isset($record['active_runs'][$token])) return;
            if ($record['active_runs'][$token]['failure_code'] === '') $record['active_runs'][$token]['failure_code'] = $code;
            $record['active_runs'][$token]['failure_at'] = time();
            self::writeRecord($hook, $record);
        });
    }

    private static function withHookLock(string $hook, callable $callback): void {
        global $wpdb;
        $lockName = self::lockName($hook);
        $locked = false;
        try {
            if (is_object($wpdb) && method_exists($wpdb, 'get_var') && method_exists($wpdb, 'prepare')) {
                $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lockName));
                $locked = (string) $result === '1';
            }
            if (!$locked) return;
            if (function_exists('wp_cache_delete')) wp_cache_delete(self::optionKey($hook), 'options');
            $callback();
        } catch (\Throwable $error) {
            return;
        } finally {
            if ($locked) {
                try { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName)); }
                catch (\Throwable $error) { /* the database releases the lock with the connection */ }
            }
        }
    }

    private static function lockName(string $hook): string {
        return 'dzn_wh_' . substr(hash('sha256', $hook), 0, 48);
    }

    private static function optionKey(string $hook): string {
        $safe = preg_replace('/[^a-z0-9_]+/', '_', strtolower($hook)) ?? 'worker';
        return substr(self::OPTION_PREFIX . trim($safe, '_'), 0, 191);
    }

    private static function safeCode(string $value): string {
        return substr(preg_replace('/[^a-z0-9_]+/', '_', strtolower($value)) ?? '', 0, 80);
    }

    /**
     * @param array<string,mixed> $record
     * @return array{0:string,1:string}
     */
    private static function evaluate(array $record, bool $corrupt, int $now, int $interval, ?int $scheduledNext, int $installedAt, bool $disabled, string $disabledReason): array {
        if ($corrupt) return array('unknown', 'Worker health evidence is unreadable and will be replaced on the next run.');
        if ($record['active_runs'] !== array()) {
            $oldest = null;
            foreach ($record['active_runs'] as $run) {
                if ($oldest === null || (int) $run['started_at'] < $oldest) $oldest = (int) $run['started_at'];
            }
            if ($oldest !== null && $now - $oldest > self::STALL_AFTER_SECONDS) {
                return array('stalled', count($record['active_runs']) . ' execution(s) in progress; oldest started at ' . self::date($oldest) . ' UTC and has not completed within ' . self::STALL_AFTER_SECONDS . ' seconds.');
            }
            return array('running', count($record['active_runs']) . ' execution(s) in progress; oldest started at ' . self::date($oldest) . ' UTC.');
        }
        if ($scheduledNext === null) {
            if ($disabled) return array('disabled', 'Intentionally disabled: ' . $disabledReason);
            return array('missing_schedule', 'Required worker has no next scheduled run.');
        }
        $grace = max(self::MIN_SCHEDULE_GRACE_SECONDS, min($interval, 3600));
        if ($scheduledNext < $now - $grace) {
            return array('overdue', 'Next scheduled run was due ' . self::date($scheduledNext) . ' UTC and is overdue.');
        }
        if ((string) $record['last_outcome'] === 'interrupted') {
            return array('failed', 'Last attempt ended without completion at ' . self::date($record['last_failure_at']) . ' UTC (' . $record['last_error_code'] . ').');
        }
        if ((string) $record['last_outcome'] === 'failed') {
            $callback = $record['last_callback_completed_at'] > 0 ? '; callback returned at ' . self::date($record['last_callback_completed_at']) . ' UTC' : '';
            return array('failed', 'Last callback recorded worker failure at ' . self::date($record['last_failure_at']) . ' UTC (' . $record['last_error_code'] . ')' . $callback . '.');
        }
        if ($record['last_success_at'] === 0 && $record['last_failure_at'] === 0) {
            if ($installedAt > 0 && $now - $installedAt > max(2 * $interval, self::MIN_FRESHNESS_SECONDS)) {
                return array('overdue', 'No execution has been recorded since worker health monitoring started at ' . self::date($installedAt) . ' UTC.');
            }
            return array('awaiting_first_run', 'Scheduled for ' . self::date($scheduledNext) . ' UTC; no completed run has been recorded yet.');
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

    /** @return array{0:int,1:?string,2:bool} */
    private static function pendingQuery(string $table, string $where, string $orderBy): array {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix) || !method_exists($wpdb, 'get_results')) {
            throw new \RuntimeException('pending database unavailable');
        }
        $from = $wpdb->prefix . 'dzn_' . $table;
        $limit = self::PENDING_ROW_LIMIT + 1;
        $rows = $wpdb->get_results("SELECT created_at FROM {$from} WHERE {$where} ORDER BY {$orderBy} LIMIT {$limit}");
        if (($wpdb->last_error ?? '') !== '') throw new \RuntimeException('pending query failed');
        if (!is_array($rows)) throw new \RuntimeException('pending query failed');
        $truncated = count($rows) > self::PENDING_ROW_LIMIT;
        if ($truncated) $rows = array_slice($rows, 0, self::PENDING_ROW_LIMIT);
        $count = 0;
        $oldest = null;
        foreach ($rows as $row) {
            $created = is_object($row) ? (string) ($row->created_at ?? '') : (string) (is_array($row) ? ($row['created_at'] ?? '') : '');
            if ($created === '') continue;
            $count++;
            if ($oldest === null || strcmp($created, $oldest) < 0) $oldest = $created;
        }
        return array($count, $oldest, $truncated);
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingConsentJobs(): array {
        return self::pendingQuery('consent_processing_jobs', "state='pending' OR (state='running' AND lease_expires_at IS NOT NULL AND lease_expires_at<=UTC_TIMESTAMP())", 'state, available_at, id');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingTeacherInvitations(): array {
        return self::pendingQuery('platform_outbox', "event_type='teacher_invitation.delivery_requested' AND status='pending'", 'status, available_at, id');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingNotifications(): array {
        return self::pendingQuery('notifications', "state IN ('scheduled','queued','retryable')", 'state, scheduled_for, id');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingLessonReschedule(): array {
        return self::pendingQuery('lesson_reschedule_notifications', "state IN ('queued','retry')", 'state, next_attempt_at, id');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingStudentNotifications(): array {
        return self::pendingQuery('booking_request_student_notifications', "(state IN ('queued','retryable') OR (state='sending' AND lease_expires_at IS NOT NULL AND lease_expires_at<=UTC_TIMESTAMP()))", 'state, next_attempt_at, id');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingAllocationNotifications(): array {
        return self::pendingQuery('booking_allocation_notifications', "(state IN ('queued','retryable') OR (state='sending' AND lease_expires_at IS NOT NULL AND lease_expires_at<=UTC_TIMESTAMP()))", 'state, next_attempt_at, id');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingPostIntroJobs(): array {
        return self::pendingQuery('post_intro_activation_jobs', "(state IN ('queued','retryable') OR (state='running' AND lease_expires_at IS NOT NULL AND lease_expires_at<=UTC_TIMESTAMP()))", 'state, next_attempt_at, id');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingDirectTermJobs(): array {
        return self::pendingQuery('direct_term_activation_jobs', "(state IN ('queued','retryable') OR (state='running' AND lease_expires_at IS NOT NULL AND lease_expires_at<=UTC_TIMESTAMP()))", 'state, next_attempt_at, id');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingOutbox(): array {
        return self::pendingQuery('platform_outbox', "status='pending' AND event_type IN ('TEACHER_STATEMENT_ISSUED','TEACHER_STATEMENT_SUPERSEDED','FINANCE_RECONCILIATION_EXCEPTION_RAISED')", 'status, available_at, id');
    }
}
