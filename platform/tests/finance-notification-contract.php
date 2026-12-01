<?php
/** Source contract for durable Student finance notifications. */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void { foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': ' . $needle); };
$service = $read('src/Core/Application/Finance/FinanceNotificationService.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$plugin = $read('delnavazan-platform.php');
$contains($migration, array('063_finance_notification_outbox','finance_notification_intents','event_key'), 'Schema 063 must persist finance notification intents');
$contains($service, array('event_key','STATE_PENDING','STATE_LEASED','STATE_TRANSPORT_ACCEPTED','STATE_RETRYABLE','STATE_FAILED','transport_accepted_at','delivered_at','DelnavazanEmailRenderer','payment_received','refund_recorded','refund_in_review','refund_completed','refund_dismissed','dzn_phase_2a2r1_after_settlement','dzn_phase_2a2r2_after_refund_review_event_insert'), 'Finance notifications must be durable, idempotent, retryable and use the existing branded renderer');
$assert(!str_contains($service, "'delivered_at'=>\$now") && !str_contains($service, "'delivered_at' => \$now"), 'A successful mail call must not be recorded as delivered');
$assert(str_contains($service, 'catch (\\Throwable)') && str_contains($service, 'never reverse'), 'Notification failures must never reverse a financial transaction');
$contains($plugin, array('FinanceNotificationService::register'), 'The finance notification worker must be registered');
$assert(str_contains($plugin, 'FinanceOutboxIntentDispositionService::register'), 'The finance outbox intent disposition worker must be registered');

// ---- The three Finance intents reach an explicit terminal state, never lingering `pending`. ----
$disposition = $read('src/Core/Application/FinanceOutboxIntentDispositionService.php');
$repository = $read('src/Core/Infrastructure/Repository/PlatformOutboxDispositionRepository.php');
$notifications = $read('src/Core/Application/NotificationRule.php');
$diagnostics = $read('src/Core/Application/Diagnostics/DiagnosticRegistry.php');
require_once $root . '/src/Core/Application/Finance/FinanceRule.php';
require_once $root . '/src/Core/Application/NotificationRule.php';
require_once $root . '/src/Core/Application/FinanceOutboxIntentDispositionService.php';

$declared = array_keys(\Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService::INTENT_REASONS);
sort($declared);
$finance = \Delnavazan\Platform\Core\Application\Finance\FinanceRule::OUTBOX_INTENTS;
sort($finance);
$assert($declared === $finance, 'Every declared Finance intent must have exactly one terminal disposition');
foreach (\Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService::INTENT_REASONS as $intent => $reason) {
    $assert(\Delnavazan\Platform\Core\Application\Finance\FinanceRule::notificationIntent($intent), 'A disposition must name a declared Finance intent: ' . $intent);
    $assert(preg_match('/^[a-z][a-z0-9_]{2,63}$/', $reason) === 1, 'A disposition reason must be a stable snake_case code: ' . $reason);
}
$assert(\Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService::TERMINAL_STATUS === 'not_applicable', 'A Finance intent must close in the explicit not_applicable state');
$assert(\Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService::STUCK_AFTER_SECONDS === 86400, 'A Finance intent is only stuck beyond a declared 24-hour window');
$assert(\Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService::stuckCutoff('2026-12-01 12:00:00') === '2026-11-30 12:00:00', 'The stuck cutoff must be the declared window, not a query literal');
$assert(in_array('not_applicable', \Delnavazan\Platform\Core\Application\NotificationRule::OUTBOX_STATUS_VOCABULARY, true), 'The shared outbox status vocabulary must accept the terminal disposition');
$assert(str_contains($notifications, 'OUTBOX_STATUS_VOCABULARY') && str_contains($notifications, "'not_applicable'"), 'The terminal disposition must be registered in the shared outbox vocabulary');
$contains($disposition, array('assertVocabulary', 'INTENT_REASONS', 'TERMINAL_STATUS', 'reasonFor', 'settleDue', 'PlatformOutboxDispositionRepository'), 'The disposition service must be bounded, declared and vocabulary-checked');
$assert(str_contains($disposition, 'FinanceRule::OUTBOX_INTENTS'), 'The disposition vocabulary must be proved against the Finance intent set');
$contains($repository, array("WHERE id=%d AND status='pending'", 'failure_reason_code', 'processed_at', 'settleNotApplicable'), 'A closure must be a recorded compare-and-swap, never an unguarded update');
$assert(!str_contains($repository, 'DELETE FROM') && !str_contains($repository, 'DROP TABLE'), 'A finance intent must never be deleted or dropped');
$contains($diagnostics, array('outbox_finance_intents_stuck', 'FinanceOutboxIntentDispositionService::stuckCutoff', 'not_applicable'), 'Diagnostics must distinguish a stuck Finance intent from healthy pending work');
echo "finance-notification-contract: OK\n";
