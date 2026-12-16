<?php
/** Disposable proof for durable finance notification intents, retries and transport semantics. */
if (getenv('DZN_FINANCE_NOTIFICATION_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) { fwrite(STDERR, "Finance notification runtime refused.\n"); exit(1); }
use Delnavazan\Platform\Core\Application\Finance\FinanceNotificationService;
use Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService;
use Delnavazan\Platform\Core\Application\Diagnostics\DiagnosticRegistry;
use Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService;
use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
function dzn_fin_notify_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
global $wpdb; $p = $wpdb->prefix . 'dzn_';
wp_set_current_user(1);
$wpdb->query("DELETE FROM {$p}finance_notification_intents");
$service = new FinanceNotificationService();
$first = $service->enqueue('runtime:payment:1', 'payment_received', 1, 'finance-runtime@example.com', 'fa', 'پرداخت ثبت شد', 'متن آزمایشی');
dzn_fin_notify_assert(!empty($first['queued']) && (string)$first['state'] === 'pending', 'A notification must be queued as pending');
$duplicate = $service->enqueue('runtime:payment:1', 'payment_received', 1, 'finance-runtime@example.com', 'fa', 'پرداخت ثبت شد', 'متن آزمایشی');
dzn_fin_notify_assert(!empty($duplicate['queued']) && (string)$duplicate['reason'] === 'already_queued', 'A duplicate event key must not create a second notification');
$ok = static fn() => true; $fail = static fn() => false;
add_filter('pre_wp_mail', $ok, 10, 1);
$run = $service->processDue(5);
remove_filter('pre_wp_mail', $ok, 10);
dzn_fin_notify_assert((int)($run['transport_accepted'] ?? 0) === 1, 'The worker must record transport acceptance');
$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_notification_intents WHERE event_key=%s", 'runtime:payment:1'));
dzn_fin_notify_assert($row !== null && (string)$row->state === 'transport_accepted' && $row->delivered_at === null, 'Transport acceptance is not confirmed delivery');
$wpdb->update($p.'finance_notification_intents', array('state'=>'retryable','next_attempt_at'=>gmdate('Y-m-d H:i:s'),'transport_accepted_at'=>null,'lease_token_digest'=>null,'lease_expires_at'=>null), array('event_key'=>'runtime:payment:1'));
add_filter('pre_wp_mail', $fail, 10, 1);
$failed = $service->processDue(5);
remove_filter('pre_wp_mail', $fail, 10);
dzn_fin_notify_assert((int)($failed['retryable'] ?? 0) === 1, 'A transport failure must remain retryable');
$wpdb->update($p.'finance_notification_intents', array('next_attempt_at'=>gmdate('Y-m-d H:i:s')), array('event_key'=>'runtime:payment:1'));
add_filter('pre_wp_mail', $ok, 10, 1);
$retry = $service->processDue(5);
remove_filter('pre_wp_mail', $ok, 10);
$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_notification_intents WHERE event_key=%s", 'runtime:payment:1'));
dzn_fin_notify_assert((int)($retry['transport_accepted'] ?? 0) === 1 && (string)$row->state === 'transport_accepted' && (int)$row->attempt_count === 3, 'A retry must converge on transport acceptance and retain the attempt count');

// ---- Actual worker callbacks map retryable and failed batch results to failed health evidence. ----
$workerRetryKey = 'runtime:payment:worker-retryable';
$service->enqueue($workerRetryKey, 'payment_received', 1, 'finance-runtime@example.com', 'fa', 'پرداخت ثبت شد', 'متن آزمایشی');
$wpdb->update($p.'finance_notification_intents', array('state' => 'pending', 'next_attempt_at' => gmdate('Y-m-d H:i:s'), 'lease_token_digest' => null, 'lease_expires_at' => null), array('event_key' => $workerRetryKey));
add_filter('pre_wp_mail', $fail, 10, 1);
do_action(FinanceNotificationService::HOOK);
remove_filter('pre_wp_mail', $fail, 10);
$workerRetryRow = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}finance_notification_intents WHERE event_key=%s", $workerRetryKey));
$workerHealth = null;
foreach ((new WorkerHealthService())->inventory() as $workerRow) if ($workerRow['hook'] === FinanceNotificationService::HOOK) $workerHealth = $workerRow;
dzn_fin_notify_assert($workerRetryRow !== null && (string) $workerRetryRow->state === 'retryable', 'The finance worker failure fixture must remain retryable');
dzn_fin_notify_assert($workerHealth !== null && $workerHealth['state'] === 'failed' && $workerHealth['last_worker_outcome'] === 'failed' && $workerHealth['last_error_code'] === 'dzn_finance_notification_retryable' && $workerHealth['last_success_at'] === null, 'Finance worker callback must record a retryable batch result as failed health evidence');

$workerFailKey = 'runtime:payment:worker-failed';
$service->enqueue($workerFailKey, 'payment_received', 1, 'finance-runtime@example.com', 'fa', 'پرداخت ثبت شد', 'متن آزمایشی');
$wpdb->update($p.'finance_notification_intents', array('state' => 'pending', 'attempt_count' => 0, 'max_attempts' => 1, 'next_attempt_at' => gmdate('Y-m-d H:i:s'), 'lease_token_digest' => null, 'lease_expires_at' => null), array('event_key' => $workerFailKey));
add_filter('pre_wp_mail', $fail, 10, 1);
do_action(FinanceNotificationService::HOOK);
remove_filter('pre_wp_mail', $fail, 10);
$workerFailedRow = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}finance_notification_intents WHERE event_key=%s", $workerFailKey));
$workerHealth = null;
foreach ((new WorkerHealthService())->inventory() as $workerRow) if ($workerRow['hook'] === FinanceNotificationService::HOOK) $workerHealth = $workerRow;
dzn_fin_notify_assert($workerFailedRow !== null && (string) $workerFailedRow->state === 'failed', 'The finance worker failed-batch fixture must reach terminal failed state');
dzn_fin_notify_assert($workerHealth !== null && $workerHealth['state'] === 'failed' && $workerHealth['last_worker_outcome'] === 'failed' && $workerHealth['last_error_code'] === 'dzn_finance_notification_failed' && $workerHealth['last_success_at'] === null, 'Finance worker callback must record a failed batch result as failed health evidence');

// ---- The three Finance intents reach their explicit terminal state and never linger pending. ----
$disposition = new FinanceOutboxIntentDispositionService();
$wpdb->query("DELETE FROM {$p}platform_outbox WHERE aggregate_type IN ('finance_statements','finance_reconciliation_runs')");
$now = gmdate('Y-m-d H:i:s');
$financeIntents = array(
    array('finance_statements', 900001, 'TEACHER_STATEMENT_ISSUED'),
    array('finance_statements', 900002, 'TEACHER_STATEMENT_SUPERSEDED'),
    array('finance_reconciliation_runs', 900003, 'FINANCE_RECONCILIATION_EXCEPTION_RAISED'),
);
foreach ($financeIntents as $index => $intent) {
    dzn_fin_notify_assert(FinanceRule::notificationIntent($intent[2]), 'A seeded intent must be declared Finance vocabulary');
    $wpdb->insert($p.'platform_outbox', array(
        'aggregate_type' => $intent[0], 'aggregate_id' => $intent[1], 'event_type' => $intent[2],
        'invitation_id' => null, 'generation_id' => null,
        'idempotency_key' => hash('sha256', 'runtime-finance-disposition:' . $index),
        'status' => 'pending', 'available_at' => $now, 'leased_at' => null, 'processed_at' => null,
        'attempt_count' => 0, 'created_at' => $now,
    ));
}
$settled = $disposition->settleDue(10);
dzn_fin_notify_assert((int)$settled['settled'] === 3, 'Every pending Finance intent must be closed in one bounded pass');
dzn_fin_notify_assert((int)$settled['skipped'] === 0, 'A declared Finance intent is never skipped');
foreach ($financeIntents as $intent) {
    $intentRow = $wpdb->get_row($wpdb->prepare(
        "SELECT status,failure_reason_code,processed_at FROM {$p}platform_outbox WHERE aggregate_type=%s AND aggregate_id=%d AND event_type=%s",
        $intent[0], $intent[1], $intent[2]
    ));
    dzn_fin_notify_assert($intentRow !== null, 'A Finance intent row must be preserved, never deleted: ' . $intent[2]);
    dzn_fin_notify_assert((string)$intentRow->status === FinanceOutboxIntentDispositionService::TERMINAL_STATUS, 'A Finance intent must close as not applicable: ' . $intent[2]);
    dzn_fin_notify_assert((string)$intentRow->failure_reason_code === (string)FinanceOutboxIntentDispositionService::reasonFor($intent[2]), 'A Finance intent must record its declared reason: ' . $intent[2]);
    dzn_fin_notify_assert($intentRow->processed_at !== null, 'A closed Finance intent must record when it closed: ' . $intent[2]);
}
$pendingFinance = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}platform_outbox WHERE status='pending' AND event_type IN ('TEACHER_STATEMENT_ISSUED','TEACHER_STATEMENT_SUPERSEDED','FINANCE_RECONCILIATION_EXCEPTION_RAISED')");
dzn_fin_notify_assert($pendingFinance === 0, 'No Finance intent may remain pending after the disposition pass');
$again = $disposition->settleDue(10);
dzn_fin_notify_assert((int)$again['settled'] === 0 && (int)$again['skipped'] === 0, 'A repeated disposition pass must converge on the same terminal rows');

// Diagnostics distinguishes a genuinely stuck Finance intent from healthy pending work.
$stuckId = 900004;
$wpdb->insert($p.'platform_outbox', array(
    'aggregate_type' => 'finance_statements', 'aggregate_id' => $stuckId, 'event_type' => 'TEACHER_STATEMENT_ISSUED',
    'invitation_id' => null, 'generation_id' => null,
    'idempotency_key' => hash('sha256', 'runtime-finance-disposition:stuck'),
    'status' => 'pending', 'available_at' => gmdate('Y-m-d H:i:s', time() - 2 * 86400), 'leased_at' => null,
    'processed_at' => null, 'attempt_count' => 0, 'created_at' => gmdate('Y-m-d H:i:s', time() - 2 * 86400),
));
$outboxDiagnostic = static function (): array {
    foreach ((new DiagnosticRegistry())->category('jobs')['checks'] as $check) if (($check['id'] ?? '') === 'jobs.outbox') return $check;
    throw new RuntimeException('The outbox diagnostic must exist in the jobs category');
};
$degraded = $outboxDiagnostic();
dzn_fin_notify_assert((string)$degraded['state'] === 'degraded', 'A Finance intent pending beyond the window must degrade the outbox check');
dzn_fin_notify_assert((string)$degraded['technical_code'] === 'outbox_finance_intents_stuck', 'A stuck Finance intent must carry its own diagnostic code');
$disposition->settleDue(10);
$healthy = $outboxDiagnostic();
dzn_fin_notify_assert((string)$healthy['state'] === 'healthy', 'Closing the stuck Finance intent must return the outbox check to healthy');
dzn_fin_notify_assert((string)$healthy['technical_code'] === 'outbox_progressing', 'A closed Finance intent is healthy pending work, not a failure');
echo "Finance notification runtime: PASS\n";
