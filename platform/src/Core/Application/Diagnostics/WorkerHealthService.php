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
use Delnavazan\Platform\Integrations\BookingNoMatchWhatsAppWorker;
use Delnavazan\Platform\Integrations\BookingAllocationWorker;
use Delnavazan\Platform\Integrations\BookingCalendarProjectionWorker;
use Delnavazan\Platform\Integrations\BookingCancellationRetractionWorker;
use Delnavazan\Platform\Integrations\BookingStudentNotificationWorker;
use Delnavazan\Platform\Integrations\ChatGptAdsConversionWorker;
use Delnavazan\Platform\Integrations\DirectTermActivationWorker;
use Delnavazan\Platform\Integrations\GoogleCalendarProjectionWorker;
use Delnavazan\Platform\Integrations\GoogleOAuthController;
use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceOAuthService;
use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceWorker;
use Delnavazan\Platform\Integrations\IntroCompletionDeadlineWorker;
use Delnavazan\Platform\Integrations\IntroPaymentExpiryWorker;
use Delnavazan\Platform\Integrations\IntroReminderWorker;
use Delnavazan\Platform\Integrations\LessonCompletionAutomationWorker;
use Delnavazan\Platform\Integrations\LessonReminderWorker;
use Delnavazan\Platform\Integrations\LessonRescheduleWorker;
use Delnavazan\Platform\Integrations\Notifications\NotificationRuntimeFactory;
use Delnavazan\Platform\Integrations\Notifications\NotificationWorkerBootstrap;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleDispatchWorker;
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
 * and keep the run's own start time for duration. Abandoned tokens are reconciled into durable
 * failure evidence and active run records are capped. Callback completion is recorded separately
 * from worker outcome: controlled failure, skipped and explicit success signals determine the
 * worker outcome, and optional workers that require explicit outcome cannot become success by a
 * plain callback return. Pending reads scan at most a bounded number of rows per indexed state and
 * label truncated samples as sample-only.
 */
final class WorkerHealthService {
    public const OPTION_PREFIX = 'dzn_worker_health_';
    public const FAILURE_OPTION_PREFIX = 'dzn_worker_health_io_';
    public const INSTALLED_OPTION = 'dzn_worker_health_installed_at';
    public const STALL_AFTER_SECONDS = 900;
    public const MIN_FRESHNESS_SECONDS = 900;
    public const MIN_SCHEDULE_GRACE_SECONDS = 300;
    public const PENDING_ROW_LIMIT = 500;
    public const MAX_ACTIVE_RUNS = 32;
    public const MAX_TIMED_OUT_RUNS = 64;
    public const TIMED_OUT_RETENTION_SECONDS = 86400;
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
            'notifications.rule_dispatch' => array('label' => 'Notification rule dispatch', 'domain' => 'Notifications', 'hook' => NotificationRuleDispatchWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array()),
            'booking.allocation' => array('label' => 'Booking allocation offers', 'domain' => 'Booking', 'hook' => BookingAllocationWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_booking_allocation_failed', 'dzn_booking_allocation_notification_failed')),
            'booking.allocation_notification' => array('label' => 'Booking allocation notifications', 'domain' => 'Notifications', 'hook' => BookingAllocationNotificationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingAllocationNotifications'), 'failure_actions' => array('dzn_booking_allocation_notification_failed', 'dzn_booking_allocation_sms_failed')),
            'booking.no_match_whatsapp' => array('label' => 'Booking no-match WhatsApp notice', 'domain' => 'Notifications', 'hook' => BookingNoMatchWhatsAppWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_booking_no_match_failed')),
            'intro.payment_expiry' => array('label' => 'Intro payment expiry', 'domain' => 'Finance', 'hook' => IntroPaymentExpiryWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_intro_payment_expiry_failed')),
            'booking.cancellation_retraction' => array('label' => 'Booking cancellation retraction', 'domain' => 'Booking', 'hook' => BookingCancellationRetractionWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_booking_cancellation_retraction_failed')),
            'google.workspace' => array('label' => 'Google Workspace projection', 'domain' => 'Integrations', 'hook' => GoogleWorkspaceWorker::HOOK, 'interval' => 300, 'pending' => null, 'failure_actions' => array('dzn_meet_reconciliation_failed', 'dzn_meet_configuration_failed', 'dzn_meet_attendance_reconciliation_failed', 'dzn_meet_recording_retention_failed'), 'skipped_actions' => array('dzn_meet_workspace_skipped'), 'success_actions' => array('dzn_meet_workspace_completed'), 'require_outcome' => true, 'optional' => true, 'enabled' => array(self::class, 'googleWorkspaceEnabled'), 'disabled_reason' => 'Google Workspace OAuth is not configured.'),
            'google.calendar_projection' => array('label' => 'Google Calendar projection', 'domain' => 'Integrations', 'hook' => GoogleCalendarProjectionWorker::HOOK, 'interval' => 300, 'pending' => null, 'failure_actions' => array('dzn_google_calendar_projection_dispatch_failed'), 'skipped_actions' => array('dzn_google_calendar_projection_skipped'), 'success_actions' => array('dzn_google_calendar_projection_completed'), 'require_outcome' => true, 'optional' => true, 'enabled' => array(self::class, 'googleCalendarProjectionEnabled'), 'disabled_reason' => 'Google OAuth is not configured.'),
            'post_intro.activation' => array('label' => 'Post-intro activation', 'domain' => 'Enrolment', 'hook' => PostIntroActivationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingPostIntroJobs'), 'failure_actions' => array('dzn_post_intro_activation_failed')),
            'direct_term.activation' => array('label' => 'Direct-term activation', 'domain' => 'Enrolment', 'hook' => DirectTermActivationWorker::HOOK, 'interval' => 120, 'pending' => array(self::class, 'pendingDirectTermJobs'), 'failure_actions' => array('dzn_direct_term_activation_failed')),
            'lesson.completion_automation' => array('label' => 'Lesson completion automation', 'domain' => 'Classes', 'hook' => LessonCompletionAutomationWorker::HOOK, 'interval' => 300, 'pending' => null, 'failure_actions' => array('dzn_lesson_completion_automation_failed')),
            'intro.completion_deadline' => array('label' => 'Intro completion deadline', 'domain' => 'Classes', 'hook' => IntroCompletionDeadlineWorker::HOOK, 'interval' => 300, 'pending' => null, 'failure_actions' => array('dzn_intro_completion_deadline_failed', 'dzn_intro_completion_deadline_audit_failed')),
            'lesson.reminder' => array('label' => 'Lesson reminders', 'domain' => 'Notifications', 'hook' => LessonReminderWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_lesson_reminder_failed')),
            'intro.reminder' => array('label' => 'Intro reminders', 'domain' => 'Notifications', 'hook' => IntroReminderWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_intro_reminder_failed')),
            'renewal.reminder' => array('label' => 'Renewal reminders', 'domain' => 'Notifications', 'hook' => RenewalReminderWorker::HOOK, 'interval' => 86400, 'pending' => null, 'failure_actions' => array('dzn_renewal_reminder_failed', 'dzn_renewal_reminder_email_failed', 'dzn_renewal_reminder_whatsapp_failed'), 'success_actions' => array('dzn_renewal_reminder_completed'), 'require_outcome' => true, 'optional' => true, 'enabled' => array(self::class, 'renewalReminderEnabled'), 'disabled_reason' => 'Renewal reminder scheduling is disabled by its environment or filter.'),
            'post_intro.survey' => array('label' => 'Post-intro surveys', 'domain' => 'Notifications', 'hook' => PostIntroSurveyWorker::HOOK, 'interval' => 86400, 'pending' => null, 'failure_actions' => array('dzn_post_intro_survey_enqueue_failed')),
            'portal.notification_retention' => array('label' => 'Portal notification retention', 'domain' => 'Notifications', 'hook' => PortalNotificationRecorder::RETENTION_HOOK, 'interval' => 86400, 'pending' => null, 'failure_actions' => array('dzn_portal_notification_retention_failed')),
            'teacher_statement.email' => array('label' => 'Teacher statement email', 'domain' => 'Finance', 'hook' => TeacherStatementEmailWorker::HOOK, 'interval' => 3600, 'pending' => null, 'failure_actions' => array('dzn_teacher_statement_email_failed', 'dzn_teacher_statement_email_retryable')),
            'teacher_statement.schedule' => array('label' => 'Teacher statement schedule', 'domain' => 'Finance', 'hook' => TeacherStatementScheduleService::HOOK, 'interval' => 86400, 'pending' => null, 'failure_actions' => array('dzn_monthly_statement_draft_failed'), 'skipped_actions' => array('dzn_monthly_statement_draft_skipped'), 'success_actions' => array('dzn_monthly_statement_draft_completed'), 'noop_actions' => array('dzn_monthly_statement_draft_noop'), 'require_outcome' => true, 'optional' => true, 'enabled' => array(self::class, 'statementDraftEnabled'), 'disabled_reason' => 'Statement draft scheduling is disabled by its option.'),
            'finance.notification' => array('label' => 'Finance notifications', 'domain' => 'Finance', 'hook' => FinanceNotificationService::HOOK, 'interval' => 3600, 'pending' => null, 'failure_actions' => array('dzn_finance_notification_failed', 'dzn_finance_notification_retryable')),
            'finance.outbox_intent' => array('label' => 'Finance outbox intent disposition', 'domain' => 'Finance', 'hook' => FinanceOutboxIntentDispositionService::HOOK, 'interval' => 3600, 'pending' => array(self::class, 'pendingOutbox'), 'failure_actions' => array('dzn_finance_outbox_intent_failed', 'dzn_payment_event_retention_failed')),
            'renewal.automation' => array('label' => 'Renewal automation', 'domain' => 'Enrolment', 'hook' => RenewalAutomationWorker::HOOK, 'interval' => 120, 'pending' => null, 'failure_actions' => array('dzn_renewal_automation_failed')),
        );
    }

    /** Attach start/completion wrappers and controlled outcome-signal listeners. */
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
                $stack = self::$activeStacks[$hook] ?? array();
                $stack[] = $token;
                if (count($stack) > self::MAX_ACTIVE_RUNS) $stack = array_slice($stack, -self::MAX_ACTIVE_RUNS);
                self::$activeStacks[$hook] = $stack;
            }, PHP_INT_MIN);
            add_action($hook, static function () use ($hook): void {
                $stack = self::$activeStacks[$hook] ?? array();
                $token = array_pop($stack);
                if ($stack === array()) unset(self::$activeStacks[$hook]);
                else self::$activeStacks[$hook] = $stack;
                if (is_string($token) && $token !== '') self::complete($hook, $token);
            }, PHP_INT_MAX);
            $signals = array();
            foreach ((array) ($definition['failure_actions'] ?? array()) as $action) $signals[] = array((string) $action, 'failed');
            foreach ((array) ($definition['skipped_actions'] ?? array()) as $action) $signals[] = array((string) $action, 'skipped');
            foreach ((array) ($definition['noop_actions'] ?? array()) as $action) $signals[] = array((string) $action, 'noop');
            foreach ((array) ($definition['success_actions'] ?? array()) as $action) $signals[] = array((string) $action, 'success');
            foreach ($signals as [$action, $kind]) {
                add_action($action, static function ($detail = '') use ($hook, $action, $kind): void {
                    self::recordSignal($hook, $action, $kind, is_scalar($detail) ? (string) $detail : '');
                }, 10, 1);
            }
        }
    }

    public static function begin(string $hook, ?int $at = null): string {
        $now = $at ?? time();
        $token = bin2hex(random_bytes(12));
        self::withHookLock($hook, static function () use ($hook, $token, $now): void {
            $read = self::readRecord($hook);
            $record = self::reconcileAbandoned($read['record'], $now);
            $maxOrder = max((int) ($record['last_run_order'] ?? 0), (int) ($record['last_outcome_order'] ?? 0));
            foreach (array_merge($record['active_runs'], $record['timed_out_runs'] ?? array()) as $existingRun) {
                $maxOrder = max($maxOrder, (int) ($existingRun['order'] ?? 0));
            }
            while (count($record['active_runs']) >= self::MAX_ACTIVE_RUNS) {
                $oldestToken = null;
                $oldestOrder = null;
                $oldestStart = null;
                foreach ($record['active_runs'] as $activeToken => $run) {
                    $order = (int) ($run['order'] ?? 0);
                    $started = (int) $run['started_at'];
                    if ($oldestToken === null || $order < $oldestOrder || ($order === $oldestOrder && ($started < $oldestStart || ($started === $oldestStart && strcmp((string) $activeToken, (string) $oldestToken) < 0)))) {
                        $oldestToken = (string) $activeToken;
                        $oldestOrder = $order;
                        $oldestStart = $started;
                    }
                }
                if ($oldestToken === null) break;
                unset($record['active_runs'][$oldestToken]);
                self::applyFailure($record, $now, 'worker_active_run_bound', (int) ($oldestOrder ?? 0), (int) ($oldestStart ?? 0));
            }
            $order = $maxOrder + 1;
            $record['last_run_order'] = $order;
            $record['last_started_at'] = $now;
            $record['last_heartbeat_at'] = $now;
            $record['active_runs'][$token] = array('started_at' => $now, 'heartbeat_at' => $now, 'heartbeat_count' => 0, 'order' => $order, 'failure_code' => '', 'failure_at' => 0, 'skip_code' => '', 'noop_code' => '', 'success_seen' => false);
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
            $record = self::reconcileAbandoned($read['record'], $now, $token);
            $run = null;
            if (isset($record['active_runs'][$token])) {
                $run = $record['active_runs'][$token];
                unset($record['active_runs'][$token]);
            } elseif (isset($record['timed_out_runs'][$token])) {
                $run = $record['timed_out_runs'][$token];
                unset($record['timed_out_runs'][$token]);
            }
            if (!is_array($run)) return;
            $startedAt = (int) $run['started_at'];
            $runOrder = (int) ($run['order'] ?? 0);
            $duration = max(0, ($now - $startedAt) * 1000);
            $failureCode = (string) ($run['failure_code'] ?? '');
            $skipCode = (string) ($run['skip_code'] ?? '');
            $noopCode = (string) ($run['noop_code'] ?? '');
            $successSeen = !empty($run['success_seen']);
            if ($failureCode !== '') { $outcome = 'failed'; $code = $failureCode; }
            elseif ($skipCode !== '') { $outcome = 'skipped'; $code = $skipCode; }
            elseif ($noopCode !== '') { $outcome = 'noop'; $code = $noopCode; }
            elseif (self::requiresExplicitOutcome($hook) && !$successSeen) { $outcome = 'unknown'; $code = 'worker_outcome_unknown'; }
            else { $outcome = 'success'; $code = ''; }
            $record['callback_completions']++;
            $lastOrder = (int) ($record['last_outcome_order'] ?? 0);
            $lastStarted = (int) ($record['last_outcome_started_at'] ?? 0);
            $isOlder = $runOrder > 0
                ? ($lastOrder > 0 && $runOrder < $lastOrder)
                : ($lastOrder > 0 && $startedAt < $lastStarted);
            if ($isOlder) {
                $record['late_completions'] = (int) ($record['late_completions'] ?? 0) + 1;
                $record['last_late_completion_at'] = $now;
                $record['last_late_completion_outcome'] = $outcome;
                $record['last_late_completion_duration_ms'] = $duration;
                $record['last_late_completion_error_code'] = $code;
                if ($outcome === 'success') $record['run_count']++;
                self::writeRecord($hook, $record);
                return;
            }
            $record['last_callback_completed_at'] = $now;
            $record['last_duration_ms'] = $duration;
            $record['last_outcome_order'] = max($lastOrder, $runOrder);
            $record['last_outcome_started_at'] = max($lastStarted, $startedAt);
            if ($outcome === 'failed') {
                $record['last_outcome'] = 'failed';
                $record['last_worker_outcome'] = 'failed';
                $record['last_failure_at'] = $now;
                $record['last_failure_error_code'] = $failureCode;
                $record['last_error_code'] = $failureCode;
                $record['consecutive_failures']++;
            } elseif ($outcome === 'skipped') {
                $record['last_outcome'] = 'skipped';
                $record['last_worker_outcome'] = 'skipped';
                $record['last_error_code'] = $skipCode;
            } elseif ($outcome === 'noop') {
                $record['last_outcome'] = 'noop';
                $record['last_worker_outcome'] = 'noop';
                $record['last_error_code'] = $noopCode;
            } elseif ($outcome === 'unknown') {
                $record['last_outcome'] = 'unknown';
                $record['last_worker_outcome'] = 'unknown';
                $record['last_error_code'] = 'worker_outcome_unknown';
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

    /** Record an in-run heartbeat for the active hook run; returns true when evidence persisted. */
    public static function heartbeat(string $hook, ?string $token = null, ?int $at = null): bool {
        $now = $at ?? time();
        $updated = false;
        self::withHookLock($hook, static function () use ($hook, $token, $now, &$updated): void {
            $activeToken = $token;
            if ($activeToken === null || $activeToken === '') {
                $stack = self::$activeStacks[$hook] ?? array();
                $activeToken = $stack === array() ? '' : (string) $stack[count($stack) - 1];
            }
            if ($activeToken === '') return;
            $read = self::readRecord($hook);
            if ($read['corrupt']) return;
            $record = self::reconcileAbandoned($read['record'], $now, $activeToken);
            if (!isset($record['active_runs'][$activeToken])) return;
            $record['active_runs'][$activeToken]['heartbeat_at'] = $now;
            $record['active_runs'][$activeToken]['heartbeat_count'] = (int) ($record['active_runs'][$activeToken]['heartbeat_count'] ?? 0) + 1;
            $record['last_heartbeat_at'] = max((int) ($record['last_heartbeat_at'] ?? 0), $now);
            $record['heartbeat_count'] = (int) ($record['heartbeat_count'] ?? 0) + 1;
            $updated = self::writeRecord($hook, $record);
        });
        return $updated;
    }

    /** Finalise an execution whose request ended without reaching the completion wrapper. */
    public static function interrupted(string $hook, string $token, ?int $at = null): void {
        $now = $at ?? time();
        self::withHookLock($hook, static function () use ($hook, $token, $now): void {
            $read = self::readRecord($hook);
            if ($read['corrupt']) return;
            $record = self::reconcileAbandoned($read['record'], $now, $token);
            $timedOut = false;
            $startedAt = 0;
            $runOrder = 0;
            if (isset($record['active_runs'][$token])) {
                $startedAt = (int) $record['active_runs'][$token]['started_at'];
                $runOrder = (int) ($record['active_runs'][$token]['order'] ?? 0);
                unset($record['active_runs'][$token]);
            } elseif (isset($record['timed_out_runs'][$token])) {
                $startedAt = (int) $record['timed_out_runs'][$token]['started_at'];
                $runOrder = (int) ($record['timed_out_runs'][$token]['order'] ?? 0);
                unset($record['timed_out_runs'][$token]);
                $timedOut = true;
            } else {
                return;
            }
            $lastOrder = (int) ($record['last_outcome_order'] ?? 0);
            $lastStarted = (int) ($record['last_outcome_started_at'] ?? 0);
            $isOlder = $runOrder > 0
                ? ($lastOrder > 0 && $runOrder < $lastOrder)
                : ($lastOrder > 0 && $startedAt < $lastStarted);
            if ($isOlder) {
                $record['late_interruptions'] = (int) ($record['late_interruptions'] ?? 0) + 1;
                $record['last_late_interruption_at'] = $now;
                $record['last_late_interruption_error_code'] = 'worker_interrupted';
                self::writeRecord($hook, $record);
                return;
            }
            $record['last_failure_at'] = max((int) $record['last_failure_at'], $now);
            $record['last_outcome'] = 'interrupted';
            $record['last_worker_outcome'] = 'interrupted';
            $record['last_failure_error_code'] = 'worker_interrupted';
            $record['last_error_code'] = 'worker_interrupted';
            $record['last_outcome_order'] = max($lastOrder, $runOrder);
            $record['last_outcome_started_at'] = max($lastStarted, $startedAt);
            if (!$timedOut) $record['consecutive_failures']++;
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
            $record = $read['corrupt'] ? $read['record'] : self::reconcileAbandoned($read['record'], $now);
            $internalFailure = self::readInternalFailure($hook);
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
                (string) ($definition['disabled_reason'] ?? 'Intentionally disabled.'),
                $internalFailure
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
                'last_heartbeat_at' => self::date((int) ($record['last_heartbeat_at'] ?? 0)),
                'heartbeat_count' => (int) ($record['heartbeat_count'] ?? 0),
                'last_internal_failure_at' => self::date($internalFailure['at']),
                'last_internal_failure_code' => $internalFailure['code'],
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
                'timed_out_run_count' => count($record['timed_out_runs'] ?? array()),
                'late_completions' => (int) ($record['late_completions'] ?? 0),
                'last_late_completion_at' => self::date((int) ($record['last_late_completion_at'] ?? 0)),
                'last_late_completion_outcome' => (string) ($record['last_late_completion_outcome'] ?? ''),
                'last_late_completion_duration_ms' => (int) ($record['last_late_completion_duration_ms'] ?? 0),
                'last_late_completion_error_code' => (string) ($record['last_late_completion_error_code'] ?? ''),
                'late_interruptions' => (int) ($record['late_interruptions'] ?? 0),
                'last_late_interruption_at' => self::date((int) ($record['last_late_interruption_at'] ?? 0)),
                'last_late_interruption_error_code' => (string) ($record['last_late_interruption_error_code'] ?? ''),
                'late_failures' => (int) ($record['late_failures'] ?? 0),
                'last_late_failure_at' => self::date((int) ($record['last_late_failure_at'] ?? 0)),
                'last_late_failure_error_code' => (string) ($record['last_late_failure_error_code'] ?? ''),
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
     * @return array{total:int,healthy:int,running:int,disabled:int,awaiting_first_run:int,overdue:int,stale:int,failed:int,stalled:int,skipped:int,unknown_outcome:int,missing_schedule:int,unknown:int,attention:int,attention_ids:array<int,string>,stalled_ids:array<int,string>,failed_ids:array<int,string>,pending_unreadable:int,pending_unreadable_ids:array<int,string>,pending_truncated:int,pending_truncated_ids:array<int,string>,total_pending:int,oldest_pending_at:?string,oldest_pending_sample_only:bool}
     */
    public function summary(?int $now = null): array {
        $rows = $this->inventory($now);
        $states = array('healthy', 'running', 'disabled', 'awaiting_first_run', 'overdue', 'stale', 'failed', 'stalled', 'skipped', 'noop', 'unknown_outcome', 'missing_schedule', 'unknown');
        $summary = array('total' => count($rows), 'attention' => 0, 'attention_ids' => array(), 'stalled_ids' => array(), 'failed_ids' => array(), 'pending_unreadable' => 0, 'pending_unreadable_ids' => array(), 'pending_truncated' => 0, 'pending_truncated_ids' => array(), 'total_pending' => 0, 'oldest_pending_at' => null, 'oldest_pending_sample_only' => false);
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
            if ($row['oldest_pending_at'] !== null) {
                if ($summary['oldest_pending_at'] === null || strcmp((string) $row['oldest_pending_at'], (string) $summary['oldest_pending_at']) < 0) {
                    $summary['oldest_pending_at'] = (string) $row['oldest_pending_at'];
                    $summary['oldest_pending_sample_only'] = !empty($row['pending_truncated']);
                } elseif ((string) $row['oldest_pending_at'] === (string) $summary['oldest_pending_at'] && !empty($row['pending_truncated'])) {
                    $summary['oldest_pending_sample_only'] = true;
                }
            }
            if (in_array($state, array('overdue', 'stale', 'failed', 'stalled', 'skipped', 'unknown_outcome', 'missing_schedule', 'unknown'), true)) {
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

    public static function googleWorkspaceEnabled(): bool {
        try { return GoogleWorkspaceOAuthService::configured(); }
        catch (\Throwable) { return false; }
    }

    public static function googleCalendarProjectionEnabled(): bool {
        try { return GoogleOAuthController::configured(); }
        catch (\Throwable) { return false; }
    }

    public static function renewalReminderEnabled(): bool {
        try { return RenewalReminderWorker::schedulingEnabled(); }
        catch (\Throwable) { return false; }
    }

    private static function requiresExplicitOutcome(string $hook): bool {
        foreach (self::definitions() as $definition) {
            if ((string) $definition['hook'] === $hook) return !empty($definition['require_outcome']);
        }
        return false;
    }

    /** @return array<string,array<string,mixed>> */
    private static function normaliseRuns($rawRuns): array {
        $runs = array();
        if (!is_array($rawRuns)) return $runs;
        foreach ($rawRuns as $token => $run) {
            if (!is_string($token) || preg_match('/^[a-f0-9]{16,64}$/D', $token) !== 1 || !is_array($run)) continue;
            $started = max(0, (int) ($run['started_at'] ?? 0));
            if ($started <= 0) continue;
            $runs[$token] = array(
                'started_at' => $started,
                'heartbeat_at' => max($started, (int) ($run['heartbeat_at'] ?? $started)),
                'heartbeat_count' => max(0, (int) ($run['heartbeat_count'] ?? 0)),
                'order' => max(0, (int) ($run['order'] ?? 0)),
                'failure_code' => self::safeCode((string) ($run['failure_code'] ?? '')),
                'failure_at' => max(0, (int) ($run['failure_at'] ?? 0)),
                'skip_code' => self::safeCode((string) ($run['skip_code'] ?? '')),
                'noop_code' => self::safeCode((string) ($run['noop_code'] ?? '')),
                'success_seen' => !empty($run['success_seen']),
                'timed_out_at' => max(0, (int) ($run['timed_out_at'] ?? 0)),
            );
        }
        return $runs;
    }

    /** @return array{corrupt:bool,record:array<string,mixed>} */
    private static function readRecord(string $hook): array {
        $default = array(
            'version' => 2,
            'last_started_at' => 0,
            'last_heartbeat_at' => 0,
            'heartbeat_count' => 0,
            'last_success_at' => 0,
            'last_failure_at' => 0,
            'last_duration_ms' => 0,
            'last_callback_completed_at' => 0,
            'last_outcome' => '',
            'last_worker_outcome' => '',
            'last_error_code' => '',
            'last_failure_error_code' => '',
            'last_outcome_started_at' => 0,
            'last_run_order' => 0,
            'last_outcome_order' => 0,
            'consecutive_failures' => 0,
            'run_count' => 0,
            'callback_completions' => 0,
            'late_completions' => 0,
            'last_late_completion_at' => 0,
            'last_late_completion_outcome' => '',
            'last_late_completion_duration_ms' => 0,
            'last_late_completion_error_code' => '',
            'late_interruptions' => 0,
            'last_late_interruption_at' => 0,
            'last_late_interruption_error_code' => '',
            'late_failures' => 0,
            'last_late_failure_at' => 0,
            'last_late_failure_error_code' => '',
            'active_runs' => array(),
            'timed_out_runs' => array(),
        );
        if (!function_exists('get_option')) return array('corrupt' => false, 'record' => $default);
        $raw = get_option(self::optionKey($hook), false);
        if ($raw === false || $raw === null) return array('corrupt' => false, 'record' => $default);
        if (!is_array($raw)) return array('corrupt' => true, 'record' => $default);
        $activeRuns = self::normaliseRuns($raw['active_runs'] ?? array());
        $timedOutRuns = self::normaliseRuns($raw['timed_out_runs'] ?? array());
        foreach ($timedOutRuns as $token => $run) $timedOutRuns[$token]['timed_out_at'] = max(0, (int) ($run['timed_out_at'] ?? 0));
        if ($activeRuns === array() && (int) ($raw['running_since'] ?? 0) > 0) {
            $legacyToken = (string) ($raw['running_token'] ?? '');
            if (preg_match('/^[a-f0-9]{16,64}$/D', $legacyToken) === 1) {
                $legacyStarted = (int) $raw['running_since'];
                $activeRuns[$legacyToken] = array('started_at' => $legacyStarted, 'heartbeat_at' => $legacyStarted, 'heartbeat_count' => 0, 'order' => 0, 'failure_code' => '', 'failure_at' => 0, 'skip_code' => '', 'noop_code' => '', 'success_seen' => false);
            }
        }
        $validOutcomes = array('success', 'failed', 'interrupted', 'skipped', 'noop', 'unknown');
        $outcome = in_array((string) ($raw['last_outcome'] ?? ''), $validOutcomes, true) ? (string) $raw['last_outcome'] : '';
        $workerOutcome = in_array((string) ($raw['last_worker_outcome'] ?? ''), $validOutcomes, true) ? (string) $raw['last_worker_outcome'] : $outcome;
        return array(
            'corrupt' => false,
            'record' => array(
                'version' => 2,
                'last_started_at' => max(0, (int) ($raw['last_started_at'] ?? 0)),
                'last_heartbeat_at' => max(0, (int) ($raw['last_heartbeat_at'] ?? 0)),
                'heartbeat_count' => max(0, (int) ($raw['heartbeat_count'] ?? 0)),
                'last_success_at' => max(0, (int) ($raw['last_success_at'] ?? 0)),
                'last_failure_at' => max(0, (int) ($raw['last_failure_at'] ?? 0)),
                'last_duration_ms' => max(0, (int) ($raw['last_duration_ms'] ?? 0)),
                'last_callback_completed_at' => max(0, (int) ($raw['last_callback_completed_at'] ?? 0)),
                'last_outcome' => $outcome,
                'last_worker_outcome' => $workerOutcome,
                'last_error_code' => self::safeCode((string) ($raw['last_error_code'] ?? '')),
                'last_failure_error_code' => self::safeCode((string) ($raw['last_failure_error_code'] ?? '')),
                'last_outcome_started_at' => max(0, (int) ($raw['last_outcome_started_at'] ?? 0)),
                'last_run_order' => max(0, (int) ($raw['last_run_order'] ?? 0)),
                'last_outcome_order' => max(0, (int) ($raw['last_outcome_order'] ?? 0)),
                'consecutive_failures' => max(0, (int) ($raw['consecutive_failures'] ?? 0)),
                'run_count' => max(0, (int) ($raw['run_count'] ?? 0)),
                'callback_completions' => max(0, (int) ($raw['callback_completions'] ?? ($raw['run_count'] ?? 0))),
                'late_completions' => max(0, (int) ($raw['late_completions'] ?? 0)),
                'last_late_completion_at' => max(0, (int) ($raw['last_late_completion_at'] ?? 0)),
                'last_late_completion_outcome' => in_array((string) ($raw['last_late_completion_outcome'] ?? ''), $validOutcomes, true) ? (string) $raw['last_late_completion_outcome'] : '',
                'last_late_completion_duration_ms' => max(0, (int) ($raw['last_late_completion_duration_ms'] ?? 0)),
                'last_late_completion_error_code' => self::safeCode((string) ($raw['last_late_completion_error_code'] ?? '')),
                'late_interruptions' => max(0, (int) ($raw['late_interruptions'] ?? 0)),
                'last_late_interruption_at' => max(0, (int) ($raw['last_late_interruption_at'] ?? 0)),
                'last_late_interruption_error_code' => self::safeCode((string) ($raw['last_late_interruption_error_code'] ?? '')),
                'late_failures' => max(0, (int) ($raw['late_failures'] ?? 0)),
                'last_late_failure_at' => max(0, (int) ($raw['last_late_failure_at'] ?? 0)),
                'last_late_failure_error_code' => self::safeCode((string) ($raw['last_late_failure_error_code'] ?? '')),
                'active_runs' => $activeRuns,
                'timed_out_runs' => $timedOutRuns,
            ),
        );
    }

    /** @param array<string,mixed> $record */
    private static function writeRecord(string $hook, array $record): bool {
        if (!function_exists('update_option')) return true;
        $written = update_option(self::optionKey($hook), $record, false);
        if ($written === false) {
            self::noteInternalFailure($hook, 'worker_health_write_failed');
            return false;
        }
        if (function_exists('wp_cache_delete')) wp_cache_delete('notoptions', 'options');
        self::clearInternalFailure($hook);
        return true;
    }

    /** @return array{at:int,code:string} */
    private static function readInternalFailure(string $hook): array {
        if (!function_exists('get_option')) return array('at' => 0, 'code' => '');
        $raw = get_option(self::failureOptionKey($hook), array());
        if (!is_array($raw)) return array('at' => 0, 'code' => '');
        return array('at' => max(0, (int) ($raw['at'] ?? 0)), 'code' => self::safeCode((string) ($raw['code'] ?? '')));
    }

    private static function noteInternalFailure(string $hook, string $code): void {
        if (!function_exists('update_option')) return;
        try { update_option(self::failureOptionKey($hook), array('at' => time(), 'code' => self::safeCode($code)), false); }
        catch (\Throwable) { /* failure evidence is best-effort; the primary state still fails closed */ }
    }

    private static function clearInternalFailure(string $hook): void {
        if (!function_exists('update_option') || !function_exists('get_option')) return;
        try {
            $raw = get_option(self::failureOptionKey($hook), false);
            if ($raw === false || $raw === null || (is_array($raw) && (int) ($raw['at'] ?? 0) === 0)) return;
            update_option(self::failureOptionKey($hook), array('at' => 0, 'code' => ''), false);
        } catch (\Throwable) { /* a stale marker is preferable to masking a failed clear */ }
    }

    private static function failureOptionKey(string $hook): string {
        return substr(self::FAILURE_OPTION_PREFIX . preg_replace('/[^a-z0-9_]+/', '_', strtolower($hook)) . '_' . substr(hash('sha256', $hook), 0, 8), 0, 191);
    }

    /** @param array<string,mixed> $record */
    private static function applyFailure(array &$record, int $at, string $code, int $runOrder = 0, int $startedAt = 0): void {
        $currentOrder = (int) ($record['last_outcome_order'] ?? 0);
        $currentStarted = (int) ($record['last_outcome_started_at'] ?? 0);
        $older = $runOrder > 0
            ? ($currentOrder > 0 && $runOrder < $currentOrder)
            : ($currentOrder > 0 && $startedAt > 0 && $startedAt < $currentStarted);
        if ($older) {
            $record['late_failures'] = (int) ($record['late_failures'] ?? 0) + 1;
            $record['last_late_failure_at'] = max((int) ($record['last_late_failure_at'] ?? 0), $at);
            $record['last_late_failure_error_code'] = $code;
            return;
        }
        $record['last_failure_at'] = max((int) $record['last_failure_at'], $at);
        $record['last_outcome'] = 'interrupted';
        $record['last_worker_outcome'] = 'interrupted';
        $record['last_failure_error_code'] = $code;
        $record['last_error_code'] = $code;
        $record['last_outcome_order'] = max($currentOrder, $runOrder);
        $record['last_outcome_started_at'] = max($currentStarted, $startedAt);
        $record['consecutive_failures'] = (int) $record['consecutive_failures'] + 1;
    }

    /** @param array<string,mixed> $record
     *  @return array<string,mixed>
     */
    private static function reconcileAbandoned(array $record, int $now, ?string $keepToken = null): array {
        $tokens = array_keys($record['active_runs']);
        usort($tokens, static function (string $a, string $b) use ($record): int {
            $runA = $record['active_runs'][$a];
            $runB = $record['active_runs'][$b];
            $cmp = ((int) ($runA['order'] ?? 0)) <=> ((int) ($runB['order'] ?? 0));
            if ($cmp !== 0) return $cmp;
            $cmp = ((int) ($runA['started_at'] ?? 0)) <=> ((int) ($runB['started_at'] ?? 0));
            return $cmp !== 0 ? $cmp : strcmp($a, $b);
        });
        foreach ($tokens as $token) {
            if ($keepToken !== null && (string) $token === $keepToken) continue;
            if (!isset($record['active_runs'][$token])) continue;
            $run = $record['active_runs'][$token];
            $started = (int) $run['started_at'];
            $heartbeat = max($started, (int) ($run['heartbeat_at'] ?? $started));
            if ($started <= 0 || $now - $heartbeat <= self::STALL_AFTER_SECONDS) continue;
            unset($record['active_runs'][$token]);
            $timedOutAt = $heartbeat + self::STALL_AFTER_SECONDS;
            $run['timed_out_at'] = $timedOutAt;
            $record['timed_out_runs'][(string) $token] = $run;
            self::applyFailure($record, $timedOutAt, 'worker_abandoned', (int) ($run['order'] ?? 0), $started);
        }
        $record['timed_out_runs'] = $record['timed_out_runs'] ?? array();
        foreach ($record['timed_out_runs'] as $token => $run) {
            $timedOutAt = (int) ($run['timed_out_at'] ?? ((int) $run['started_at'] + self::STALL_AFTER_SECONDS));
            if ($now - $timedOutAt > self::TIMED_OUT_RETENTION_SECONDS) unset($record['timed_out_runs'][$token]);
        }
        if (count($record['timed_out_runs']) > self::MAX_TIMED_OUT_RUNS) {
            $ordered = array();
            foreach ($record['timed_out_runs'] as $token => $run) $ordered[$token] = (int) ($run['timed_out_at'] ?? 0);
            arsort($ordered);
            $keep = array_slice(array_keys($ordered), 0, self::MAX_TIMED_OUT_RUNS, true);
            $record['timed_out_runs'] = array_intersect_key($record['timed_out_runs'], array_flip($keep));
        }
        return $record;
    }

    private static function recordSignal(string $hook, string $action, string $kind, string $detail): void {
        $stack = self::$activeStacks[$hook] ?? array();
        $token = $stack === array() ? '' : (string) $stack[count($stack) - 1];
        if ($token === '') return;
        $now = time();
        self::withHookLock($hook, static function () use ($hook, $token, $action, $kind, $detail, $now): void {
            $read = self::readRecord($hook);
            if ($read['corrupt']) return;
            $record = self::reconcileAbandoned($read['record'], $now, $token);
            $bucket = null;
            if (isset($record['active_runs'][$token])) $bucket = 'active_runs';
            elseif (isset($record['timed_out_runs'][$token])) $bucket = 'timed_out_runs';
            if ($bucket === null) return;
            if ($kind === 'failed') {
                if ($record[$bucket][$token]['failure_code'] === '') {
                    $code = self::safeCode($action);
                    $record[$bucket][$token]['failure_code'] = $code === '' ? 'worker_failure_signal' : $code;
                }
                $record[$bucket][$token]['failure_at'] = $now;
            } elseif ($kind === 'skipped') {
                if ($record[$bucket][$token]['skip_code'] === '') {
                    $code = self::safeCode($detail);
                    if ($code === '') $code = self::safeCode($action);
                    $record[$bucket][$token]['skip_code'] = $code === '' ? 'worker_skipped' : $code;
                }
            } elseif ($kind === 'noop') {
                if ($record[$bucket][$token]['noop_code'] === '') {
                    $code = self::safeCode($detail);
                    if ($code === '') $code = self::safeCode($action);
                    $record[$bucket][$token]['noop_code'] = $code === '' ? 'worker_noop' : $code;
                }
            } elseif ($kind === 'success') {
                $record[$bucket][$token]['success_seen'] = true;
            }
            self::writeRecord($hook, $record);
        });
    }

    private static function withHookLock(string $hook, callable $callback): bool {
        global $wpdb;
        $lockName = self::lockName($hook);
        $locked = false;
        try {
            if (is_object($wpdb) && method_exists($wpdb, 'get_var') && method_exists($wpdb, 'prepare')) {
                $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lockName));
                $locked = (string) $result === '1';
            }
            if (!$locked) {
                self::noteInternalFailure($hook, 'worker_health_lock_unavailable');
                return false;
            }
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete(self::optionKey($hook), 'options');
                wp_cache_delete('notoptions', 'options');
            }
            $callback();
            return true;
        } catch (\Throwable $error) {
            self::noteInternalFailure($hook, 'worker_health_callback_failed');
            return false;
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
    private static function evaluate(array $record, bool $corrupt, int $now, int $interval, ?int $scheduledNext, int $installedAt, bool $disabled, string $disabledReason, array $internalFailure = array()): array {
        if ($corrupt) return array('unknown', 'Worker health evidence is unreadable and will be replaced on the next run.');
        if ((int) ($internalFailure['at'] ?? 0) > 0) {
            return array('unknown', 'Worker health evidence could not be persisted at ' . self::date((int) $internalFailure['at']) . ' UTC (' . (string) ($internalFailure['code'] ?? 'worker_health_write_failed') . '). State is unknown, not healthy.');
        }
        if ($record['active_runs'] !== array()) {
            $oldestStart = null;
            $oldestCheckpoint = null;
            foreach ($record['active_runs'] as $run) {
                $started = (int) $run['started_at'];
                $checkpoint = max($started, (int) ($run['heartbeat_at'] ?? $started));
                if ($oldestStart === null || $started < $oldestStart) $oldestStart = $started;
                if ($oldestCheckpoint === null || $checkpoint < $oldestCheckpoint) $oldestCheckpoint = $checkpoint;
            }
            if ($oldestCheckpoint !== null && $now - $oldestCheckpoint > self::STALL_AFTER_SECONDS) {
                return array('stalled', count($record['active_runs']) . ' execution(s) in progress; oldest started at ' . self::date($oldestStart) . ' UTC and no heartbeat for more than ' . self::STALL_AFTER_SECONDS . ' seconds.');
            }
            return array('running', count($record['active_runs']) . ' execution(s) in progress; oldest started at ' . self::date($oldestStart) . ' UTC, oldest heartbeat at ' . self::date($oldestCheckpoint) . ' UTC.');
        }
        if ($disabled) {
            return array('disabled', 'Intentionally disabled: ' . $disabledReason . ($scheduledNext !== null ? ' Recurring event remains scheduled.' : ''));
        }
        if ((string) $record['last_outcome'] === 'interrupted') {
            return array('failed', 'Last attempt ended without completion at ' . self::date($record['last_failure_at']) . ' UTC (' . $record['last_error_code'] . ').');
        }
        if ((string) $record['last_outcome'] === 'failed') {
            $callback = $record['last_callback_completed_at'] > 0 ? '; callback returned at ' . self::date($record['last_callback_completed_at']) . ' UTC' : '';
            return array('failed', 'Last callback recorded worker failure at ' . self::date($record['last_failure_at']) . ' UTC (' . $record['last_error_code'] . ')' . $callback . '.');
        }
        if ((string) $record['last_outcome'] === 'skipped') {
            return array('skipped', 'Last callback reported skipped (' . $record['last_error_code'] . ') at ' . self::date($record['last_callback_completed_at']) . ' UTC; no worker success was recorded.');
        }
        $noopEvidence = (string) $record['last_outcome'] === 'noop';
        if ((string) $record['last_outcome'] === 'unknown') {
            return array('unknown_outcome', 'Last callback returned at ' . self::date($record['last_callback_completed_at']) . ' UTC without explicit worker success evidence.');
        }
        if ($scheduledNext === null) {
            $noopSuffix = $noopEvidence ? '; last callback was a verified no-op (' . $record['last_error_code'] . ') at ' . self::date($record['last_callback_completed_at']) . ' UTC' : '';
            return array('missing_schedule', 'Required worker has no next scheduled run' . $noopSuffix . '.');
        }
        $grace = max(self::MIN_SCHEDULE_GRACE_SECONDS, min($interval, 3600));
        if ($scheduledNext < $now - $grace) {
            $noopSuffix = $noopEvidence ? '; last callback was a verified no-op (' . $record['last_error_code'] . ') at ' . self::date($record['last_callback_completed_at']) . ' UTC' : '';
            return array('overdue', 'Next scheduled run was due ' . self::date($scheduledNext) . ' UTC and is overdue' . $noopSuffix . '.');
        }
        if ($noopEvidence) {
            return array('noop', 'Last callback completed at ' . self::date($record['last_callback_completed_at']) . ' UTC; verified no-op (' . $record['last_error_code'] . ').');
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

    private static function pendingValue($row, string $key): string {
        if (is_object($row)) return (string) ($row->{$key} ?? '');
        if (is_array($row)) return (string) ($row[$key] ?? '');
        return '';
    }

    /** @return array{0:array<int,object|array>,1:bool} */
    private static function boundedStateRows(string $table, string $stateColumn, string $state, string $orderColumn, array $extraColumns = array(), string $forceIndex = ''): array {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix) || !method_exists($wpdb, 'get_results')) {
            throw new \RuntimeException('pending database unavailable');
        }
        foreach (array_merge(array($table, $stateColumn, $state), $extraColumns) as $identifier) {
            if (preg_match('/^[a-z0-9_]+$/D', $identifier) !== 1) throw new \RuntimeException('pending query failed');
        }
        if (preg_match('/^[a-z0-9_]+(?:,\s*[a-z0-9_]+)*$/D', $orderColumn) !== 1) throw new \RuntimeException('pending query failed');
        $from = $wpdb->prefix . 'dzn_' . $table;
        $force = '';
        if ($forceIndex !== '') {
            if (preg_match('/^[a-z0-9_]+$/D', $forceIndex) !== 1) throw new \RuntimeException('pending query failed');
            $force = " FORCE INDEX ({$forceIndex})";
        }
        $columns = array_values(array_unique(array_merge(array('created_at'), $extraColumns)));
        $limit = self::PENDING_ROW_LIMIT + 1;
        $sql = "SELECT " . implode(', ', $columns) . " FROM {$from}{$force} WHERE {$stateColumn}='{$state}' ORDER BY {$orderColumn}, id LIMIT {$limit}";
        $rows = $wpdb->get_results($sql);
        if (($wpdb->last_error ?? '') !== '') throw new \RuntimeException('pending query failed');
        if (!is_array($rows)) throw new \RuntimeException('pending query failed');
        $truncated = count($rows) > self::PENDING_ROW_LIMIT;
        if ($truncated) $rows = array_slice($rows, 0, self::PENDING_ROW_LIMIT);
        return array($rows, $truncated);
    }

    /** @return array{0:int,1:?string,2:bool} */
    private static function pendingByState(string $table, string $stateColumn, array $states, string $orderColumn, array $extraColumns = array(), string $forceIndex = ''): array {
        $rows = array();
        $truncated = false;
        $nowUtc = gmdate('Y-m-d H:i:s');
        foreach ($states as $state => $filter) {
            [$stateRows, $stateTruncated] = self::boundedStateRows($table, $stateColumn, (string) $state, $orderColumn, $extraColumns, $forceIndex);
            if ($stateTruncated) $truncated = true;
            foreach ($stateRows as $row) {
                $values = array();
                foreach (array_merge(array('created_at', 'state', 'lease_expires_at', 'event_type'), $extraColumns) as $column) {
                    $values[$column] = self::pendingValue($row, $column);
                }
                if (is_callable($filter) && !$filter($values, $nowUtc)) continue;
                $rows[] = $values['created_at'];
            }
        }
        $count = 0;
        $oldest = null;
        foreach ($rows as $created) {
            if ($created === '') continue;
            $count++;
            if ($oldest === null || strcmp($created, $oldest) < 0) $oldest = $created;
        }
        return array($count, $oldest, $truncated);
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingConsentJobs(): array {
        $expired = static fn(array $row, string $now): bool => $row['lease_expires_at'] !== '' && strcmp($row['lease_expires_at'], $now) <= 0;
        return self::pendingByState('consent_processing_jobs', 'state', array('pending' => null, 'running' => $expired), 'available_at', array('lease_expires_at'));
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingTeacherInvitations(): array {
        $match = static fn(array $row, string $now): bool => $row['event_type'] === 'teacher_invitation.delivery_requested';
        return self::pendingByState('platform_outbox', 'status', array('pending' => $match), 'available_at', array('event_type'));
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingNotifications(): array {
        return self::pendingByState('notifications', 'state', array('scheduled' => null, 'queued' => null, 'retryable' => null), 'scheduled_for');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingLessonReschedule(): array {
        return self::pendingByState('lesson_reschedule_notifications', 'state', array('queued' => null, 'retry' => null), 'next_attempt_at');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingStudentNotifications(): array {
        $expired = static fn(array $row, string $now): bool => $row['lease_expires_at'] !== '' && strcmp($row['lease_expires_at'], $now) <= 0;
        return self::pendingByState('booking_request_student_notifications', 'state', array('queued' => null, 'retryable' => null, 'sending' => $expired), 'next_attempt_at', array('lease_expires_at'));
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingAllocationNotifications(): array {
        $expired = static fn(array $row, string $now): bool => $row['lease_expires_at'] !== '' && strcmp($row['lease_expires_at'], $now) <= 0;
        return self::pendingByState('booking_allocation_notifications', 'state', array('queued' => null, 'retryable' => null, 'sending' => $expired), 'next_attempt_at, lease_expires_at', array('lease_expires_at'), 'dispatch');
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingPostIntroJobs(): array {
        $expired = static fn(array $row, string $now): bool => $row['lease_expires_at'] !== '' && strcmp($row['lease_expires_at'], $now) <= 0;
        return self::pendingByState('post_intro_activation_jobs', 'state', array('queued' => null, 'retryable' => null, 'running' => $expired), 'next_attempt_at', array('lease_expires_at'));
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingDirectTermJobs(): array {
        $expired = static fn(array $row, string $now): bool => $row['lease_expires_at'] !== '' && strcmp($row['lease_expires_at'], $now) <= 0;
        return self::pendingByState('direct_term_activation_jobs', 'state', array('queued' => null, 'retryable' => null, 'running' => $expired), 'next_attempt_at', array('lease_expires_at'));
    }

    /** @return array{0:int,1:?string,2:bool} */
    public static function pendingOutbox(): array {
        $match = static fn(array $row, string $now): bool => in_array($row['event_type'], array('TEACHER_STATEMENT_ISSUED', 'TEACHER_STATEMENT_SUPERSEDED', 'FINANCE_RECONCILIATION_EXCEPTION_RAISED'), true);
        return self::pendingByState('platform_outbox', 'status', array('pending' => $match), 'available_at', array('event_type'));
    }
}
