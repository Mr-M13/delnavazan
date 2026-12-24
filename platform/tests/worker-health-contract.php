<?php
/**
 * Source contract for the OPS-01/OPS-02 worker health inventory and diagnostics check.
 */
$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$root = dirname(__DIR__);
$serviceFile = $root . '/src/Core/Application/Diagnostics/WorkerHealthService.php';
$registryFile = $root . '/src/Core/Application/Diagnostics/DiagnosticRegistry.php';
$pluginFile = $root . '/delnavazan-platform.php';
$migratorFile = $root . '/src/Core/Infrastructure/Migration/Migrator.php';
$portalFile = $root . '/src/Core/Application/PortalNotificationRecorder.php';
$statementWorkerFile = $root . '/src/Core/Application/Finance/Statements/TeacherStatementScheduleService.php';
$lessonWorkerFile = $root . '/src/Integrations/LessonRescheduleWorker.php';
$statementEmailWorkerFile = $root . '/src/Integrations/TeacherStatementEmailWorker.php';
$financeNotificationFile = $root . '/src/Core/Application/Finance/FinanceNotificationService.php';
$noMatchWorkerFile = $root . '/src/Integrations/BookingNoMatchWhatsAppWorker.php';
$calendarWorkerFile = $root . '/src/Integrations/GoogleCalendarProjectionWorker.php';
$workspaceWorkerFile = $root . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceWorker.php';
$renewalWorkerFile = $root . '/src/Integrations/RenewalReminderWorker.php';
$projectionDispatchFile = dirname($root) . '/deployment/qa/production-calendar-projection-dispatch.php';
$calendarRecoveryFile = dirname($root) . '/deployment/qa/production-calendar-job-recovery.php';
$fail(is_file($serviceFile), 'WorkerHealthService must exist');
$service = (string) file_get_contents($serviceFile);
$registry = (string) file_get_contents($registryFile);
$plugin = (string) file_get_contents($pluginFile);
$migrator = (string) file_get_contents($migratorFile);
$portal = (string) file_get_contents($portalFile);
$statementWorker = (string) file_get_contents($statementWorkerFile);
$lessonWorker = (string) file_get_contents($lessonWorkerFile);
$statementEmailWorker = (string) file_get_contents($statementEmailWorkerFile);
$financeNotification = (string) file_get_contents($financeNotificationFile);
$noMatchWorker = (string) file_get_contents($noMatchWorkerFile);
$calendarWorker = (string) file_get_contents($calendarWorkerFile);
$workspaceWorker = (string) file_get_contents($workspaceWorkerFile);
$renewalWorker = (string) file_get_contents($renewalWorkerFile);
$projectionDispatch = (string) file_get_contents($projectionDispatchFile);
$calendarRecovery = (string) file_get_contents($calendarRecoveryFile);

$fail(str_contains($plugin, 'WorkerHealthService::register()'), 'Plugin bootstrap must register worker health instrumentation');
$lastWorker = strpos($plugin, 'RenewalAutomationWorker::register()');
$healthRegister = strpos($plugin, 'WorkerHealthService::register()');
$fail($lastWorker !== false && $healthRegister !== false && $healthRegister > $lastWorker, 'Worker health must register after every recurring worker hook');
$fail(str_contains($portal, "RETENTION_HOOK = 'dzn_portal_notification_retention'") && str_contains($portal, 'self::RETENTION_HOOK'), 'Portal notification retention must expose and schedule its hook constant');

$fail(str_contains($registry, "'jobs.workers'"), 'Diagnostics registry must expose jobs.workers');
$fail(str_contains($registry, 'checkWorkers'), 'Diagnostics registry must define checkWorkers');
$fail(str_contains($registry, 'missing_schedule'), 'Diagnostics check must include missing required schedules in attention');
$fail(str_contains($registry, 'pending_truncated') && str_contains($registry, 'sample-only oldest'), 'Diagnostics check must label truncated queue ages as sample-only');
$fail(!str_contains($registry, "post_intro_activation_jobs WHERE state IN ('pending','scheduled','retry')"), 'Post-intro queue check must not use the retired legacy states');
$fail(str_contains($registry, "'Scheduled workers report recent execution and bounded pending work.'"), 'Worker check must carry its operator description');

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Delnavazan\\Platform\\';
    if (!str_starts_with($class, $prefix)) return;
    $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_readable($file)) require_once $file;
});
require_once $serviceFile;
$definitions = \Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService::definitions();
$definedHooks = array_column($definitions, 'hook');

/* Every recurring hook scheduled by a class actually registered in the plugin must be covered. */
preg_match_all('/([A-Za-z0-9_\\\\]+)::register\(\)/', $plugin, $registrations);
$scheduledHooks = array();
foreach (array_unique($registrations[1]) as $class) {
    $prefix = 'Delnavazan\\Platform\\';
    if (!str_starts_with($class, $prefix)) continue;
    $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (!is_readable($file)) continue;
    $source = (string) file_get_contents($file);
    if (!str_contains($source, 'wp_schedule_event')) continue;
    preg_match_all('/const\s+([A-Z0-9_]+)\s*=\s*\'([^\']+)\'/i', $source, $constants, PREG_SET_ORDER);
    $byName = array();
    foreach ($constants as $constant) $byName[strtoupper($constant[1])] = $constant[2];
    foreach (array('HOOK', 'CRON_HOOK', 'RETENTION_HOOK') as $name) {
        if (isset($byName[$name])) $scheduledHooks[] = $byName[$name];
    }
    if (!isset($byName['HOOK']) && !isset($byName['CRON_HOOK']) && !isset($byName['RETENTION_HOOK'])) {
        if (preg_match_all('/wp_schedule_event\s*\([^;]*?,\s*(?:self::[A-Z0-9_]+|\'[^\']+\')\s*,\s*\'([^\']+)\'/i', $source, $literal)) {
            foreach ($literal[1] as $hook) $scheduledHooks[] = $hook;
        }
    }
}
$scheduledHooks = array_values(array_unique($scheduledHooks));
sort($scheduledHooks);
$definedSorted = array_values(array_unique($definedHooks));
sort($definedSorted);
$fail($scheduledHooks !== array(), 'Contract must discover recurring hooks from plugin-registered classes');
$missingHooks = array_values(array_diff($scheduledHooks, $definedSorted));
$extraHooks = array_values(array_diff($definedSorted, $scheduledHooks));
$fail($missingHooks === array(), 'Worker inventory misses plugin-registered recurring hooks: ' . implode(', ', $missingHooks));
$fail($extraHooks === array(), 'Worker inventory declares hooks not scheduled by plugin-registered classes: ' . implode(', ', $extraHooks));
$fail(in_array('dzn_portal_notification_retention', $definedSorted, true), 'Portal notification retention must be in the inventory');
foreach ($definitions as $definition) {
    if (empty($definition['optional'])) continue;
    $fail(is_callable($definition['enabled'] ?? null), 'Optional worker must declare its enablement condition: ' . $definition['hook']);
}

/* Overlap/finalization, failure signals, locking and bounded pending probes are required. */
foreach (array('active_runs', 'last_callback_completed_at', 'last_worker_outcome', 'recordSignal', 'GET_LOCK', 'RELEASE_LOCK', 'reconcileAbandoned', 'worker_abandoned', 'MAX_ACTIVE_RUNS', 'worker_active_run_bound', 'worker_outcome_unknown', 'timed_out_runs', 'MAX_TIMED_OUT_RUNS', 'noop_code', 'dzn_monthly_statement_draft_noop', 'last_outcome_started_at', 'last_run_order', 'last_outcome_order', 'late_completions', 'late_interruptions', 'late_failures', 'notoptions', 'heartbeat', 'heartbeat_at', 'last_heartbeat_at', 'FAILURE_OPTION_PREFIX', 'worker_health_lock_unavailable', 'worker_health_callback_failed', 'worker_health_write_failed') as $needle) {
    $fail(str_contains($service, $needle), 'Worker health must implement concurrency/outcome evidence: ' . $needle);
}
$fail(str_contains($service, "'dzn_payment_event_retention_failed'") && str_contains($service, "'dzn_renewal_reminder_email_failed', 'dzn_renewal_reminder_whatsapp_failed'"), 'Worker health must subscribe payment retention and renewal channel failure signals');
$fail(str_contains($service, "'dzn_meet_recording_retention_failed'") && str_contains($service, "'dzn_meet_workspace_skipped'") && str_contains($service, "'dzn_meet_workspace_completed'"), 'Google Workspace worker must map retention failure, skip and completion outcomes');
$fail(str_contains($service, "'dzn_google_calendar_projection_skipped'") && str_contains($service, "'dzn_google_calendar_projection_completed'"), 'Google Calendar projection worker must map skip and completion outcomes');
$fail(str_contains($service, 'googleWorkspaceEnabled') && str_contains($service, 'googleCalendarProjectionEnabled') && str_contains($service, 'renewalReminderEnabled'), 'Optional Google and renewal workers must declare enablement predicates');
$fail(str_contains($calendarWorker, 'SKIPPED_ACTION') && str_contains($calendarWorker, 'COMPLETED_ACTION') && str_contains($calendarWorker, 'WorkerHealthService::heartbeat') && str_contains($calendarWorker, "'oauth_not_configured'") && str_contains($calendarWorker, "'principal_unavailable'"), 'Calendar projection worker must emit explicit skip/completion outcomes and heartbeats');
$fail(str_contains($workspaceWorker, 'SKIPPED_ACTION') && str_contains($workspaceWorker, 'COMPLETED_ACTION') && str_contains($workspaceWorker, 'WorkerHealthService::heartbeat') && str_contains($workspaceWorker, "'oauth_not_configured'") && str_contains($workspaceWorker, "'oauth_not_connected'") && str_contains($workspaceWorker, "'worker_lock_unavailable'"), 'Google Workspace worker must emit explicit skip/completion outcomes and heartbeats');
$fail(str_contains($renewalWorker, 'public static function schedulingEnabled') && str_contains($renewalWorker, 'COMPLETED_ACTION') && str_contains($renewalWorker, 'WorkerHealthService::heartbeat') && str_contains($renewalWorker, "'renewal_storage_unavailable'"), 'Renewal reminder worker must expose scheduling enablement and explicit outcomes');
$fail(str_contains($projectionDispatch, "do_action(\$workerClass::HOOK)") && !str_contains($projectionDispatch, '$workerClass::run()'), 'Projection dispatch payload must invoke the instrumented worker hook, not bypass it');
$fail(str_contains($calendarRecovery, 'do_action(\\Delnavazan\\Platform\\Integrations\\GoogleCalendarProjectionWorker::HOOK)') && !str_contains($calendarRecovery, 'GoogleCalendarProjectionWorker::run()'), 'Calendar recovery payload must invoke the instrumented worker hook, not bypass it');
$fail(str_contains($service, 'dzn_lesson_reschedule_notification_failed') && str_contains($service, 'dzn_lesson_reschedule_calendar_failed'), 'Lesson reschedule failure signals must be wired');
$fail(str_contains($service, "failure_actions' => array('dzn_monthly_statement_draft_failed')") && str_contains($service, "skipped_actions' => array('dzn_monthly_statement_draft_skipped')") && str_contains($service, "success_actions' => array('dzn_monthly_statement_draft_completed')") && str_contains($service, "noop_actions' => array('dzn_monthly_statement_draft_noop')") && str_contains($service, "'require_outcome' => true"), 'Monthly statement worker must use explicit failure/skipped/noop/success outcome signals');
$fail(str_contains($statementWorker, 'FAILED_ACTION') && str_contains($statementWorker, 'SKIPPED_ACTION') && str_contains($statementWorker, 'COMPLETED_ACTION') && str_contains($statementWorker, 'NOOP_ACTION') && str_contains($statementWorker, 'NOOP_ACTION, $state') && str_contains($statementWorker, "SKIPPED_ACTION, 'disabled'") && str_contains($statementWorker, 'FAILED_ACTION, get_class($error)'), 'Monthly statement worker must emit explicit disabled/actionable-skip/noop/failure outcomes');
$fail(str_contains($service, "array('dzn_teacher_statement_email_failed', 'dzn_teacher_statement_email_retryable')") && str_contains($service, "array('dzn_finance_notification_failed', 'dzn_finance_notification_retryable')"), 'Delivery workers must wire failed and retryable batch outcome actions');
$fail(str_contains($statementEmailWorker, "result['failed']") && str_contains($statementEmailWorker, "result['retryable']") && str_contains($statementEmailWorker, 'dzn_teacher_statement_email_retryable'), 'Statement email worker must map failed/retryable batch counts to health signals');
$fail(str_contains($financeNotification, "result['failed']") && str_contains($financeNotification, "result['retryable']") && str_contains($financeNotification, 'dzn_finance_notification_retryable'), 'Finance notification worker must map failed/retryable batch counts to health signals');
$fail(str_contains($lessonWorker, "if((int)(\$result['failed']??0)>0)do_action('dzn_lesson_reschedule_notification_failed'") && str_contains($lessonWorker, "if((int)(\$result['failed']??0)>0)do_action('dzn_lesson_reschedule_calendar_failed'"), 'Lesson reschedule worker must signal caught dispatch failures too');
$fail(str_contains($service, "'booking.no_match_whatsapp'") && str_contains($service, "'dzn_booking_no_match_failed'"), 'No-match WhatsApp worker must map its failure action into health evidence');
$fail(str_contains($noMatchWorker, 'waiting_query_failed') && str_contains($noMatchWorker, 'marker_write_failed') && str_contains($noMatchWorker, 'dzn_booking_no_match_failed') && str_contains($noMatchWorker, "last_error"), 'No-match WhatsApp worker must signal waiting-query and marker-write DB failures');
$fail(str_contains($noMatchWorker, "add_action(self::HOOK,array(__CLASS__,'runScheduled'))") && preg_match('/public static function runScheduled\(\):void\{\s*self::run\(\);\s*\}/', $noMatchWorker) === 1, 'No-match WhatsApp hook must register an argument-free callback');
$fail(str_contains($noMatchWorker, 'request_lookup_failed') && str_contains($noMatchWorker, "'state'=>'failed'") && str_contains($noMatchWorker, "'state'=>'missing'") && str_contains($noMatchWorker, "if(\$lookup['state']==='failed')return array('mark'=>false,'state'=>'lookup_failed')") && str_contains($noMatchWorker, "if(\$lookup['state']==='missing')return array('mark'=>true,'state'=>'request_unavailable')"), 'No-match WhatsApp worker must distinguish a failed request lookup from a genuinely absent request');
$fail(str_contains($service, 'missing_schedule') && str_contains($service, 'disabled') && str_contains($service, 'skipped') && str_contains($service, 'unknown_outcome'), 'Missing schedules, disabled, skipped and unknown outcomes must be distinguished');
$fail(str_contains($service, 'array(\'queued\' => null, \'retryable\' => null, \'running\' => $expired)') && str_contains($service, "lease_expires_at") && str_contains($service, "'next_attempt_at'"), 'Activation probes must align with repository claim lifecycle');
$fail(str_contains($service, 'pendingByState') && str_contains($service, 'boundedStateRows') && str_contains($service, 'PENDING_ROW_LIMIT') && str_contains($service, 'get_results') && str_contains($service, "WHERE {\$stateColumn}='{\$state}' ORDER BY {\$orderColumn}, id LIMIT {\$limit}") && str_contains($service, "'next_attempt_at, lease_expires_at'") && str_contains($service, "'dispatch');"), 'Pending probes must use bounded per-state index-compatible row fetches');
$fail(!str_contains($service, 'SELECT COUNT(*)') && !str_contains($service, 'SELECT MIN(created_at)') && !str_contains($service, 'state IN ('), 'Pending probes must not run unbounded aggregate or cross-state scans');
$fail(!str_contains($service, 'wp_schedule_event') && !str_contains($service, 'wp_schedule_single_event'), 'Worker health must not add schedules or event hooks');
$fail(!str_contains($migrator, 'WorkerHealth') && !str_contains($migrator, 'worker_health'), 'Worker health must not add a schema table or migration');
$fail(!str_contains($service, 'SELECT *'), 'Worker health must use bounded reads only');
$fail(!str_contains($service, 'shell_exec') && !str_contains($service, 'eval('), 'Worker health must not execute commands');
foreach (array('message_body', 'access_token', 'phone_number', 'recipient_contact') as $forbidden) {
    $fail(!str_contains($service, $forbidden), 'Worker health must not read or expose sensitive data: ' . $forbidden);
}

echo "Worker health contract passed\n";
