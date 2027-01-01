<?php
/** Disposable proof for monthly draft-only schedule history and idempotency. */
if (getenv('DZN_FINANCE_SCHEDULE_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Finance schedule runtime refused.\n"); exit(1);
}
use Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService;
use Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService;
function dzn_schedule_runtime_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
global $wpdb; $p = $wpdb->prefix . 'dzn_';
wp_set_current_user(1);
$wpdb->query("DELETE FROM {$p}finance_statement_batch_runs");
delete_option(TeacherStatementScheduleService::OPTION_ENABLED);
delete_option(TeacherStatementScheduleService::ACTOR_OPTION);
$schedule = new TeacherStatementScheduleService();
dzn_schedule_runtime_assert(!$schedule->enabled(), 'Monthly scheduling must default off');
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
$blockedReadiness = $schedule->readiness(1);
dzn_schedule_runtime_assert(($blockedReadiness['ready'] ?? true) === false && in_array('open_blocking_finance_exceptions', $blockedReadiness['blockers'] ?? array(), true) && ($blockedReadiness['open_blocking_exceptions'] ?? 0) === 1, 'Readiness must report the open blocking Finance exception');
$wpdb->delete($p . 'finance_exceptions', array('id' => $blockingExceptionId));
$missingReadiness = $schedule->readiness(999999);
dzn_schedule_runtime_assert(($missingReadiness['ready'] ?? true) === false && in_array('actor_missing_or_inactive', $missingReadiness['blockers'] ?? array(), true), 'Readiness must reject a missing/inactive schedule actor');
$readyReadiness = $schedule->readiness(1);
dzn_schedule_runtime_assert(($readyReadiness['ready'] ?? false) === true && ($readyReadiness['blockers'] ?? array()) === array() && ($readyReadiness['open_blocking_exceptions'] ?? -1) === 0, 'Readiness must pass for a clean authorised actor and previous-month preview');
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
$wpdb->delete($p . 'finance_exceptions', array('id' => $blockingExceptionId2));
$schedule->setEnabled(false);
dzn_schedule_runtime_assert(!$schedule->enabled(), 'Monthly scheduling must be disableable');
echo "Finance schedule runtime: PASS\n";
