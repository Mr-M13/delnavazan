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
$fail(is_file($serviceFile), 'WorkerHealthService must exist');
$service = (string) file_get_contents($serviceFile);
$registry = (string) file_get_contents($registryFile);
$plugin = (string) file_get_contents($pluginFile);
$migrator = (string) file_get_contents($migratorFile);

$fail(str_contains($plugin, 'WorkerHealthService::register()'), 'Plugin bootstrap must register worker health instrumentation');
$lastWorker = strpos($plugin, 'RenewalAutomationWorker::register()');
$healthRegister = strpos($plugin, 'WorkerHealthService::register()');
$fail($lastWorker !== false && $healthRegister !== false && $healthRegister > $lastWorker, 'Worker health must register after every recurring worker hook');

$fail(str_contains($registry, "'jobs.workers'"), 'Diagnostics registry must expose jobs.workers');
$fail(str_contains($registry, 'checkWorkers'), 'Diagnostics registry must define checkWorkers');
$fail(str_contains($registry, "'Scheduled workers report recent execution and bounded pending work.'"), 'Worker check must carry its operator description');

$expected = array(
    'RecordingReconciliationWorker::HOOK', 'ConsentLifecycleWorker::CRON_HOOK', 'AttendanceEscalationWorker::CRON_HOOK',
    'TeacherInvitationDeliveryWorker::HOOK', 'NotificationWorkerBootstrap::HOOK', 'LessonRescheduleWorker::HOOK',
    'BookingCalendarProjectionWorker::HOOK', 'WhatsAppBookingGroupWorker::HOOK', 'ChatGptAdsConversionWorker::HOOK',
    'BookingStudentNotificationWorker::HOOK', 'BookingAllocationWorker::HOOK', 'BookingAllocationNotificationWorker::HOOK',
    'IntroPaymentExpiryWorker::HOOK', 'BookingCancellationRetractionWorker::HOOK', 'GoogleWorkspaceWorker::HOOK',
    'GoogleCalendarProjectionWorker::HOOK', 'PostIntroActivationWorker::HOOK', 'DirectTermActivationWorker::HOOK',
    'LessonCompletionAutomationWorker::HOOK', 'IntroCompletionDeadlineWorker::HOOK', 'LessonReminderWorker::HOOK',
    'IntroReminderWorker::HOOK', 'RenewalReminderWorker::HOOK', 'PostIntroSurveyWorker::HOOK',
    'TeacherStatementEmailWorker::HOOK', 'TeacherStatementScheduleService::HOOK', 'FinanceNotificationService::HOOK',
    'FinanceOutboxIntentDispositionService::HOOK', 'RenewalAutomationWorker::HOOK',
);
foreach ($expected as $constant) {
    $fail(str_contains($service, $constant), 'Worker inventory is missing scheduled hook ' . $constant);
}
$fail(!str_contains($service, 'DISPATCH_HOOK'), 'One-off event hooks must not be misrepresented as recurring workers');
$fail(substr_count($service, "'pending' => array(self::class") >= 9, 'Main queues must expose pending aggregates and oldest pending work');

$fail(!str_contains($service, 'wp_schedule_event') && !str_contains($service, 'wp_schedule_single_event'), 'Worker health must not add schedules or event hooks');
$fail(!str_contains($migrator, 'WorkerHealth') && !str_contains($migrator, 'worker_health'), 'Worker health must not add a schema table or migration');
$fail(!str_contains($service, 'SELECT *'), 'Worker health must use bounded aggregate reads only');
$fail(!str_contains($service, 'shell_exec') && !str_contains($service, 'eval('), 'Worker health must not execute commands');
foreach (array('message_body', 'access_token', 'phone_number', 'recipient_contact') as $forbidden) {
    $fail(!str_contains($service, $forbidden), 'Worker health must not read or expose sensitive data: ' . $forbidden);
}
$fail(str_contains($service, "'worker_interrupted'"), 'Interrupted execution must be recorded as failure evidence');
$fail(str_contains($service, 'register_shutdown_function'), 'Uncaught worker failure must be finalised on shutdown');
$fail(str_contains($service, 'pending_readable'), 'Pending read failure must be represented honestly');
$fail(str_contains($registry, "worker_health_stalled") && str_contains($registry, "worker_health_attention"), 'Diagnostic check must distinguish stalled and attention states');

echo "Worker health contract passed\n";
