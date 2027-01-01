<?php
/** Disposable proof for monthly draft-only schedule history, readiness gates and idempotency. */
if (getenv('DZN_FINANCE_SCHEDULE_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Finance schedule runtime refused.\n"); exit(1);
}
use Delnavazan\Platform\Core\Application\Finance\Statements\StatementPeriod;
use Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService;
use Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService;
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Core\Support\PersianCalendar;
function dzn_schedule_runtime_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
global $wpdb; $p = $wpdb->prefix . 'dzn_';
wp_set_current_user(1);
$wpdb->query("DELETE FROM {$p}finance_statement_batch_runs");
delete_option(TeacherStatementScheduleService::OPTION_ENABLED);
delete_option(TeacherStatementScheduleService::ACTOR_OPTION);
$runCount = static function () use ($wpdb, $p): int { return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}finance_statement_batch_runs"); };
$schedule = new TeacherStatementScheduleService();
dzn_schedule_runtime_assert(!$schedule->enabled(), 'Monthly scheduling must default off');
$unconfiguredReadiness = $schedule->readiness();
dzn_schedule_runtime_assert(($unconfiguredReadiness['ready'] ?? true) === false
    && in_array('actor_unconfigured', $unconfiguredReadiness['blockers'] ?? array(), true)
    && ($unconfiguredReadiness['open_blocking_exceptions'] ?? -1) === 0
    && ($unconfiguredReadiness['teachers_not_ready'] ?? -1) === 0,
    'Readiness must reject an unconfigured schedule actor without a blocking exception or preview failure');
/* Synthetic capability actors prove the actor must hold both statement-management and finance-view authority. */
require_once ABSPATH . 'wp-admin/includes/user.php';
$userSuffix = bin2hex(random_bytes(5));
$createActor = static function (string $key) use ($userSuffix): int {
    $id = wp_insert_user(array(
        'user_login' => 'dzn-sched-' . $key . '-' . $userSuffix,
        'user_pass' => 'Synthetic-Pass-' . $userSuffix . '!',
        'user_email' => 'dzn-sched-' . $key . '-' . $userSuffix . '@example.invalid',
        'role' => 'subscriber',
    ));
    if (is_wp_error($id)) throw new RuntimeException('Synthetic schedule actor fixture failed: ' . $id->get_error_message());
    return (int) $id;
};
$noCapActorId = $createActor('nocap');
$manageOnlyActorId = $createActor('manage');
$manageOnlyActor = new WP_User($manageOnlyActorId);
$manageOnlyActor->add_cap('dzn_manage_finance_statements');
clean_user_cache($manageOnlyActorId);
$viewOnlyActorId = $createActor('view');
$viewOnlyActor = new WP_User($viewOnlyActorId);
$viewOnlyActor->add_cap('dzn_view_finance_authority');
clean_user_cache($viewOnlyActorId);
$noCapReadiness = $schedule->readiness($noCapActorId);
dzn_schedule_runtime_assert(($noCapReadiness['ready'] ?? true) === false
    && in_array('actor_manage_capability_missing', $noCapReadiness['blockers'] ?? array(), true)
    && in_array('actor_view_capability_missing', $noCapReadiness['blockers'] ?? array(), true),
    'Readiness must reject a schedule actor with neither statement-management nor finance-view authority');
$manageOnlyReadiness = $schedule->readiness($manageOnlyActorId);
dzn_schedule_runtime_assert(($manageOnlyReadiness['ready'] ?? true) === false
    && in_array('actor_view_capability_missing', $manageOnlyReadiness['blockers'] ?? array(), true)
    && !in_array('actor_manage_capability_missing', $manageOnlyReadiness['blockers'] ?? array(), true),
    'Readiness must report a schedule actor missing finance-view authority');
$viewOnlyReadiness = $schedule->readiness($viewOnlyActorId);
dzn_schedule_runtime_assert(($viewOnlyReadiness['ready'] ?? true) === false
    && in_array('actor_manage_capability_missing', $viewOnlyReadiness['blockers'] ?? array(), true)
    && !in_array('actor_view_capability_missing', $viewOnlyReadiness['blockers'] ?? array(), true),
    'Readiness must report a schedule actor missing statement-management authority');
/* The real daily callback skips a configured actor lacking statement authority and writes no batch row. */
update_option(TeacherStatementScheduleService::OPTION_ENABLED, '1', false);
update_option(TeacherStatementScheduleService::ACTOR_OPTION, (string) $viewOnlyActorId, false);
$actorSkipReason = null;
$actorSkipListener = static function ($reason) use (&$actorSkipReason): void { $actorSkipReason = $reason; };
add_action(TeacherStatementScheduleService::SKIPPED_ACTION, $actorSkipListener, 10, 1);
do_action(TeacherStatementScheduleService::HOOK);
remove_action(TeacherStatementScheduleService::SKIPPED_ACTION, $actorSkipListener, 10);
dzn_schedule_runtime_assert($actorSkipReason === 'readiness_blocked' && $runCount() === 0, 'The daily callback must skip an unauthorised schedule actor without writing a batch run');
delete_option(TeacherStatementScheduleService::OPTION_ENABLED);
delete_option(TeacherStatementScheduleService::ACTOR_OPTION);
foreach (array($noCapActorId, $manageOnlyActorId, $viewOnlyActorId) as $actorId) wp_delete_user($actorId);
$now = gmdate('Y-m-d H:i:s');
$blockingFingerprint = hash('sha256', 'finance-schedule-readiness-blocking-' . bin2hex(random_bytes(4)));
$blockingUid = substr('RDSCHED' . bin2hex(random_bytes(16)), 0, 26);
$blockingInserted = $wpdb->insert($p . 'finance_exceptions', array(
    'uid' => $blockingUid, 'reference_code' => null, 'reason_code' => 'snapshot_missing_for_lesson', 'severity' => 'blocking', 'state' => 'open',
    'fingerprint' => $blockingFingerprint, 'open_fingerprint' => $blockingFingerprint, 'summary' => 'Synthetic schedule readiness blocker',
    'safe_detail' => null, 'teacher_id' => null, 'lesson_id' => null, 'statement_id' => null, 'snapshot_id' => null,
    'detected_at' => $now, 'last_seen_at' => $now, 'occurrence_count' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
));
dzn_schedule_runtime_assert($blockingInserted !== false, 'Synthetic blocking Finance exception fixture failed: ' . $wpdb->last_error);
$blockingExceptionId = (int) $wpdb->insert_id;
$blockedMessage = null;
try { $schedule->setEnabled(true); } catch (Throwable $error) { $blockedMessage = $error->getMessage(); }
dzn_schedule_runtime_assert($blockedMessage === 'statement_schedule_readiness_blocked' && !$schedule->enabled(), 'Enabling must fail closed while a blocking Finance exception is open');
dzn_schedule_runtime_assert(get_option(TeacherStatementScheduleService::OPTION_ENABLED, false) === false
    && get_option(TeacherStatementScheduleService::ACTOR_OPTION, false) === false
    && $runCount() === 0,
    'A blocked enable must leave schedule options and batch-run history unchanged');
$blockedReadiness = $schedule->readiness(1);
dzn_schedule_runtime_assert(($blockedReadiness['ready'] ?? true) === false && in_array('open_blocking_finance_exceptions', $blockedReadiness['blockers'] ?? array(), true) && ($blockedReadiness['open_blocking_exceptions'] ?? 0) === 1, 'Readiness must report the open blocking Finance exception');
$wpdb->delete($p . 'finance_exceptions', array('id' => $blockingExceptionId));
$missingReadiness = $schedule->readiness(999999);
dzn_schedule_runtime_assert(($missingReadiness['ready'] ?? true) === false && in_array('actor_missing_or_inactive', $missingReadiness['blockers'] ?? array(), true), 'Readiness must reject a missing/inactive schedule actor');
/* A prior completed Persian month with a working Teacher and missing snapshot facts blocks readiness and enable. */
$previousRange = PersianCalendar::previousMonthForInstant(gmdate('Y-m-d H:i:s'), StatementPeriod::boundaryTimezone(null));
$fixtureStart = gmdate('Y-m-d H:i:s', strtotime((string) $previousRange['start_utc'] . ' UTC') + 3600);
$fixtureEnd = gmdate('Y-m-d H:i:s', strtotime($fixtureStart . ' UTC') + 1800);
$fixtureTeacher = $wpdb->insert($p . 'teachers', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'status' => 'active', 'display_name' => 'Synthetic Schedule Readiness Teacher',
    'email' => '', 'phone' => null, 'whatsapp_phone' => null, 'country_code' => null, 'city' => null, 'timezone' => null,
    'timezone_source' => null, 'locale' => null, 'calendar_preference' => null, 'wordpress_user_id' => null,
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null,
));
dzn_schedule_runtime_assert($fixtureTeacher === 1, 'Synthetic readiness Teacher fixture failed: ' . $wpdb->last_error);
$fixtureTeacherId = (int) $wpdb->insert_id;
$fixtureLesson = $wpdb->insert($p . 'lessons', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'student_id' => 0, 'teacher_id' => $fixtureTeacherId, 'course_id' => 0,
    'enrolment_id' => null, 'term_id' => null, 'lesson_type' => 'introductory', 'record_model' => 'legacy_phase1', 'status' => 'completed',
    'activity_type' => 'production', 'sequence_number' => null, 'current_schedule_version_id' => null, 'replacement_for_lesson_id' => null,
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null,
));
dzn_schedule_runtime_assert($fixtureLesson === 1, 'Synthetic readiness Lesson fixture failed: ' . $wpdb->last_error);
$fixtureLessonId = (int) $wpdb->insert_id;
$fixtureSchedule = $wpdb->insert($p . 'lesson_schedule_versions', array(
    'lesson_id' => $fixtureLessonId, 'version_number' => 1, 'starts_at_utc' => $fixtureStart, 'ends_at_utc' => $fixtureEnd,
    'schedule_timezone' => 'UTC', 'local_wall_date' => substr($fixtureStart, 0, 10), 'local_wall_time' => substr($fixtureStart, 11),
    'reason' => 'synthetic_schedule_readiness', 'changed_by' => 1, 'created_at' => $now, 'superseded_at' => null,
));
dzn_schedule_runtime_assert($fixtureSchedule === 1, 'Synthetic readiness schedule fixture failed: ' . $wpdb->last_error);
$fixtureVersionId = (int) $wpdb->insert_id;
$wpdb->update($p . 'lessons', array('current_schedule_version_id' => $fixtureVersionId), array('id' => $fixtureLessonId));
try {
    $notReadyReadiness = $schedule->readiness(1);
    dzn_schedule_runtime_assert(($notReadyReadiness['ready'] ?? true) === false
        && in_array('previous_period_not_ready', $notReadyReadiness['blockers'] ?? array(), true)
        && (int) ($notReadyReadiness['teachers_not_ready'] ?? 0) >= 1
        && (string) ($notReadyReadiness['period_month'] ?? '') === (string) $previousRange['key'],
        'Readiness must block a previous completed Persian month with missing snapshot facts');
    $notReadyBlockedMessage = null;
    try { $schedule->setEnabled(true); } catch (Throwable $error) { $notReadyBlockedMessage = $error->getMessage(); }
    dzn_schedule_runtime_assert($notReadyBlockedMessage === 'statement_schedule_readiness_blocked'
        && get_option(TeacherStatementScheduleService::OPTION_ENABLED, false) === false
        && get_option(TeacherStatementScheduleService::ACTOR_OPTION, false) === false
        && $runCount() === 0,
        'Enabling must fail closed on a not-ready previous period without writing options or batch rows');
} finally {
    $wpdb->delete($p . 'lesson_schedule_versions', array('lesson_id' => $fixtureLessonId));
    $wpdb->delete($p . 'lessons', array('id' => $fixtureLessonId));
    $wpdb->delete($p . 'teachers', array('id' => $fixtureTeacherId));
}
/* A failed Finance-exception read and a failed preview read must both fail closed. */
$renamedExceptions = $wpdb->query("RENAME TABLE `{$p}finance_exceptions` TO `{$p}finance_exceptions_read_hold`");
dzn_schedule_runtime_assert($renamedExceptions !== false, 'Synthetic exception-table rename fixture failed: ' . $wpdb->last_error);
$exceptionReadReadiness = null;
try {
    $exceptionReadReadiness = $schedule->readiness(1);
} finally {
    $restoredExceptions = $wpdb->query("RENAME TABLE `{$p}finance_exceptions_read_hold` TO `{$p}finance_exceptions`");
    dzn_schedule_runtime_assert($restoredExceptions !== false, 'Exception-table restore failed: ' . $wpdb->last_error);
}
dzn_schedule_runtime_assert(($exceptionReadReadiness['ready'] ?? true) === false
    && in_array('readiness_read_failed', $exceptionReadReadiness['blockers'] ?? array(), true)
    && array_key_exists('open_blocking_exceptions', $exceptionReadReadiness) && $exceptionReadReadiness['open_blocking_exceptions'] === null,
    'Readiness must fail closed when the open blocking Finance-exception count cannot be read');
$renamedSchedule = $wpdb->query("RENAME TABLE `{$p}lesson_schedule_versions` TO `{$p}lesson_schedule_versions_read_hold`");
dzn_schedule_runtime_assert($renamedSchedule !== false, 'Synthetic preview-table rename fixture failed: ' . $wpdb->last_error);
$previewReadReadiness = null;
$previewBlockedMessage = null;
try {
    $previewReadReadiness = $schedule->readiness(1);
    try { $schedule->setEnabled(true); } catch (Throwable $error) { $previewBlockedMessage = $error->getMessage(); }
} finally {
    $restoredSchedule = $wpdb->query("RENAME TABLE `{$p}lesson_schedule_versions_read_hold` TO `{$p}lesson_schedule_versions`");
    dzn_schedule_runtime_assert($restoredSchedule !== false, 'Preview-table restore failed: ' . $wpdb->last_error);
}
dzn_schedule_runtime_assert(($previewReadReadiness['ready'] ?? true) === false
    && in_array('readiness_preview_failed', $previewReadReadiness['blockers'] ?? array(), true)
    && array_key_exists('teachers_not_ready', $previewReadReadiness) && $previewReadReadiness['teachers_not_ready'] === null,
    'Readiness must fail closed when the previous-period preview cannot be read');
dzn_schedule_runtime_assert($previewBlockedMessage === 'statement_schedule_readiness_blocked'
    && get_option(TeacherStatementScheduleService::OPTION_ENABLED, false) === false
    && get_option(TeacherStatementScheduleService::ACTOR_OPTION, false) === false
    && $runCount() === 0,
    'A failed preview read must block enabling without writing options or batch rows');
$readyReadiness = $schedule->readiness(1);
dzn_schedule_runtime_assert(($readyReadiness['ready'] ?? false) === true && ($readyReadiness['blockers'] ?? array()) === array() && ($readyReadiness['open_blocking_exceptions'] ?? -1) === 0 && ($readyReadiness['teachers_not_ready'] ?? -1) === 0, 'Readiness must pass for a clean authorised actor and previous-month preview');
$schedule->setEnabled(true);
dzn_schedule_runtime_assert($schedule->enabled() && (int) get_option(TeacherStatementScheduleService::ACTOR_OPTION) === 1, 'Enabling must record the authorising administrator');
TeacherStatementScheduleService::schedule();
dzn_schedule_runtime_assert((bool) wp_next_scheduled(TeacherStatementScheduleService::HOOK), 'Enabling must schedule the daily worker hook for the no-op check');
$first = $schedule->runMonth('2026-01');
dzn_schedule_runtime_assert((string) ($first['state'] ?? '') === 'completed', 'A draft-only monthly run must complete');
$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_batch_runs WHERE run_key=%s", 'utc_month:2026-01'));
dzn_schedule_runtime_assert($row !== null && (string) $row->state === 'completed' && (int) $row->attempt_count === 1 && $row->result_json !== null, 'A completed run must persist its result and attempt history');
$again = $schedule->runMonth('2026-01');
dzn_schedule_runtime_assert((string) ($again['state'] ?? '') === 'already_completed', 'A completed month must not be drafted twice');
dzn_schedule_runtime_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}finance_statement_batch_runs WHERE period_month='2026-01'") === 1, 'Idempotency must keep exactly one run row per month');
$history = $schedule->history(10);
dzn_schedule_runtime_assert(count($history) === 1 && (string) $history[0]->mode === 'draft_only', 'Run history must expose the draft-only mode');
// First pass completes the previous month; the daily hook callback over that completed month is a verified no-op.
$dailyFirst = $schedule->runPreviousMonth(false);
dzn_schedule_runtime_assert(in_array((string) ($dailyFirst['state'] ?? ''), array('completed', 'already_completed'), true), 'the previous-month pass must complete before the no-op check');
do_action(TeacherStatementScheduleService::HOOK);
$scheduleHealth = null;
foreach ((new WorkerHealthService())->inventory() as $workerRow) {
    if ($workerRow['hook'] === TeacherStatementScheduleService::HOOK) $scheduleHealth = $workerRow;
}
dzn_schedule_runtime_assert($scheduleHealth !== null && $scheduleHealth['state'] === 'noop' && $scheduleHealth['last_worker_outcome'] === 'noop' && $scheduleHealth['last_error_code'] === 'already_completed' && $scheduleHealth['last_success_at'] === null, 'A second daily pass over an already-completed month must record a verified no-op, not actionable skip');
$scheduleSummary = (new WorkerHealthService())->summary();
dzn_schedule_runtime_assert(!in_array('teacher_statement.schedule', $scheduleSummary['attention_ids'], true), 'A verified already-completed monthly no-op must not raise daily attention');
$runsBeforeBlockedDaily = $runCount();
$previousRunKey = 'persian_month:' . (string) $previousRange['key'];
$previousRunBefore = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_batch_runs WHERE run_key=%s", $previousRunKey));
dzn_schedule_runtime_assert($previousRunBefore !== null && (string) $previousRunBefore->state === 'completed' && (int) $previousRunBefore->attempt_count === 1, 'The completed previous-month run must exist before the blocked daily pass');
$blockingFingerprint2 = hash('sha256', 'finance-schedule-readiness-runtime-block-' . bin2hex(random_bytes(4)));
$blockingUid2 = substr('RDSCHED' . bin2hex(random_bytes(16)), 0, 26);
$blockingInserted2 = $wpdb->insert($p . 'finance_exceptions', array(
    'uid' => $blockingUid2, 'reference_code' => null, 'reason_code' => 'snapshot_missing_for_lesson', 'severity' => 'blocking', 'state' => 'open',
    'fingerprint' => $blockingFingerprint2, 'open_fingerprint' => $blockingFingerprint2, 'summary' => 'Synthetic scheduled-run readiness blocker',
    'safe_detail' => null, 'teacher_id' => null, 'lesson_id' => null, 'statement_id' => null, 'snapshot_id' => null,
    'detected_at' => $now, 'last_seen_at' => $now, 'occurrence_count' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
));
dzn_schedule_runtime_assert($blockingInserted2 !== false, 'Synthetic scheduled-run readiness blocker fixture failed: ' . $wpdb->last_error);
$blockingExceptionId2 = (int) $wpdb->insert_id;
$skippedReason = null;
$skipListener = static function ($reason) use (&$skippedReason): void { $skippedReason = $reason; };
add_action(TeacherStatementScheduleService::SKIPPED_ACTION, $skipListener, 10, 1);
do_action(TeacherStatementScheduleService::HOOK);
remove_action(TeacherStatementScheduleService::SKIPPED_ACTION, $skipListener, 10);
dzn_schedule_runtime_assert($skippedReason === 'readiness_blocked', 'The daily hook must skip automatic drafts when readiness is blocked');
$previousRunAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_batch_runs WHERE run_key=%s", $previousRunKey));
dzn_schedule_runtime_assert($runCount() === $runsBeforeBlockedDaily
    && $previousRunAfter !== null && (string) $previousRunAfter->state === 'completed' && (int) $previousRunAfter->attempt_count === 1,
    'A readiness-blocked daily pass must not write or mutate a batch-run row');
$wpdb->delete($p . 'finance_exceptions', array('id' => $blockingExceptionId2));
/* Real runDue caught-failure path: readiness passes, then batch-run persistence failure emits the failed worker signal. */
$batchRunRows = $runCount();
$renamedBatchRuns = $wpdb->query("RENAME TABLE `{$p}finance_statement_batch_runs` TO `{$p}finance_statement_batch_runs_runtime_hold`");
dzn_schedule_runtime_assert($renamedBatchRuns !== false, 'Synthetic caught-failure rename fixture failed: ' . $wpdb->last_error);
try {
    do_action(TeacherStatementScheduleService::HOOK);
} finally {
    $restoredBatchRuns = $wpdb->query("RENAME TABLE `{$p}finance_statement_batch_runs_runtime_hold` TO `{$p}finance_statement_batch_runs`");
    dzn_schedule_runtime_assert($restoredBatchRuns !== false, 'Caught-failure batch-run table restore failed: ' . $wpdb->last_error);
}
$caughtFailureHealth = null;
foreach ((new WorkerHealthService())->inventory() as $workerRow) {
    if ($workerRow['hook'] === TeacherStatementScheduleService::HOOK) $caughtFailureHealth = $workerRow;
}
dzn_schedule_runtime_assert($caughtFailureHealth !== null
    && $caughtFailureHealth['state'] === 'failed'
    && $caughtFailureHealth['last_worker_outcome'] === 'failed'
    && $caughtFailureHealth['last_error_code'] === 'dzn_monthly_statement_draft_failed'
    && $runCount() === $batchRunRows,
    'The real daily callback caught-failure path must record a failed worker outcome without mutating batch-run history');
$schedule->setEnabled(false);
dzn_schedule_runtime_assert(!$schedule->enabled(), 'Monthly scheduling must be disableable');
echo "Finance schedule runtime: PASS\n";
