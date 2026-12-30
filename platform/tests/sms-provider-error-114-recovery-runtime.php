<?php
/**
 * Disposable MariaDB two-connection proof for protected SMS error 114 recovery.
 *
 * Runs through platform/runtime/bin/run-sms-114-recovery-runtime.sh in the existing
 * required Post-intro runtime lifecycle check. Synthetic identities only.
 */
if (getenv('DZN_SMS114_RUNTIME') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "SMS 114 recovery runtime refused.\n");
    exit(1);
}
if (!defined('DZN_SMS114_LIBRARY_ONLY')) define('DZN_SMS114_LIBRARY_ONLY', true);
$payload = (string) getenv('DZN_SMS114_RECOVERY_PAYLOAD');
if ($payload === '' || !is_file($payload)) throw new RuntimeException('SMS 114 recovery runtime payload missing');
require_once $payload;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$now = gmdate('Y-m-d H:i:s');
$future = gmdate('Y-m-d H:i:s', time() + 3600);
$suffix = bin2hex(random_bytes(6));
$backup = str_repeat('b', 64);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$uid = static fn(string $prefix): string => substr($prefix . $suffix . bin2hex(random_bytes(4)), 0, 26);

function dzn_s114_student_fixture(object $wpdb, string $prefix, string $suffix, string $now): int {
    static $sequence = 0;
    $sequence++;
    $ok = $wpdb->insert($prefix . 'booking_request_student_notifications', array(
        'uid' => substr('s114' . $suffix . bin2hex(random_bytes(3)) . $sequence, 0, 26),
        'delivery_id' => 910000 + (int) hexdec(substr(hash('sha256', $suffix . ':' . $sequence), 0, 6)),
        'confirmation_id' => null,
        'notification_kind' => 'term_payment_teacher',
        'state' => 'failed',
        'attempt_count' => 3,
        'next_attempt_at' => null,
        'lease_token_digest' => null,
        'lease_expires_at' => null,
        'last_error_code' => 'refused_mobile_failed_parameter_validation_114',
        'handed_off_at' => null,
        'created_at' => $now,
        'updated_at' => $now,
    ));
    if ($ok !== 1) throw new RuntimeException('student_fixture_insert_failed');
    return (int) $wpdb->insert_id;
}

function dzn_s114_rule_fixture(object $wpdb, string $prefix, string $suffix, string $now, string $expiresAt): int {
    $ok = $wpdb->insert($prefix . 'notification_rule_deliveries', array(
        'uid' => substr('r114' . $suffix . bin2hex(random_bytes(4)), 0, 26),
        'rule_id' => 1,
        'version_id' => 1,
        'event_id' => 1,
        'event_key' => 'post_intro.term_payment.teacher',
        'recipient_kind' => 'teacher',
        'recipient_id' => 1,
        'recipient_digest' => hash('sha256', 'runtime-recipient-' . $suffix),
        'contact_digest' => hash('sha256', 'runtime-contact-' . $suffix),
        'locale' => 'fa-IR',
        'timezone' => 'UTC',
        'channels' => '["sms"]',
        'scheduled_for' => $now,
        'state' => 'failed',
        'observed_at' => $now,
        'expires_at' => $expiresAt,
        'facts_snapshot' => '{}',
        'idempotency_key' => hash('sha256', 'runtime-sms114-' . $suffix . '-' . bin2hex(random_bytes(4))),
        'attempt_count' => 1,
        'next_attempt_at' => null,
        'last_error_code' => 'refused_parameter_validation_114',
        'delivery_version' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ));
    if ($ok !== 1) throw new RuntimeException('rule_fixture_insert_failed');
    $deliveryId = (int) $wpdb->insert_id;
    $attempt = $wpdb->insert($prefix . 'notification_rule_attempts', array(
        'delivery_id' => $deliveryId,
        'attempt_sequence' => 1,
        'channel' => 'sms',
        'state' => 'failed',
        'outcome_code' => 'refused_parameter_validation_114',
        'attempted_at' => $now,
        'finished_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ));
    if ($attempt !== 1) throw new RuntimeException('rule_attempt_fixture_insert_failed');
    return $deliveryId;
}

function dzn_s114_rule_delivery_fixture(object $wpdb, string $prefix, string $suffix, int $index, string $now, string $expiresAt, string $errorCode): int {
    $ok = $wpdb->insert($prefix . 'notification_rule_deliveries', array(
        'uid' => substr('r114x' . $suffix . $index . bin2hex(random_bytes(4)), 0, 26),
        'rule_id' => 1,
        'version_id' => 1,
        'event_id' => 1,
        'event_key' => 'post_intro.term_payment.teacher',
        'recipient_kind' => 'teacher',
        'recipient_id' => 1,
        'recipient_digest' => hash('sha256', 'runtime-recipient-' . $suffix . '-' . $index),
        'contact_digest' => hash('sha256', 'runtime-contact-' . $suffix . '-' . $index),
        'locale' => 'fa-IR',
        'timezone' => 'UTC',
        'channels' => '["sms"]',
        'scheduled_for' => $now,
        'state' => 'failed',
        'observed_at' => $now,
        'expires_at' => $expiresAt,
        'facts_snapshot' => '{}',
        'idempotency_key' => hash('sha256', 'runtime-sms114-bulk-' . $suffix . '-' . $index . '-' . bin2hex(random_bytes(4))),
        'attempt_count' => 1,
        'next_attempt_at' => null,
        'last_error_code' => $errorCode,
        'delivery_version' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ));
    if ($ok !== 1) throw new RuntimeException('rule_delivery_fixture_insert_failed');
    return (int) $wpdb->insert_id;
}

function dzn_s114_candidate(array $report, int $id, string $table): ?array {
    foreach ($report['sms_provider_error_114_candidates'] as $candidate) {
        if ((int) $candidate['id'] === $id && (string) $candidate['table'] === $table) return $candidate;
    }
    return null;
}

function dzn_s114_audit_count(object $wpdb, string $prefix, int $id): int {
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$prefix}platform_audit_events WHERE aggregate_type='notification' AND aggregate_id=%d AND event_type='sms_provider_error_114.recovery_requeued'",
        $id
    ));
}

function dzn_s114_start_child(string $mode, array $env, &$pipes) {
    $base = getenv();
    if (!is_array($base)) $base = array();
    $merged = array_merge($base, array(
        'DZN_SMS114_CHILD' => $mode,
        'DZN_WP_ROOT' => ABSPATH,
        'DZN_SMS114_RECOVERY_PAYLOAD' => (string) getenv('DZN_SMS114_RECOVERY_PAYLOAD'),
    ), $env);
    return proc_open(array(PHP_BINARY, __DIR__ . '/sms-provider-error-114-recovery-child.php'), array(
        1 => array('pipe', 'w'),
        2 => array('pipe', 'w'),
    ), $pipes, null, $merged);
}

function dzn_s114_finish_child($process, array $pipes, string $resultFile = ''): array {
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $result = null;
    if ($resultFile !== '') {
        $result = is_file($resultFile) ? json_decode((string) file_get_contents($resultFile), true) : null;
        if (!is_array($result)) throw new RuntimeException('SMS 114 child result missing: exit=' . $exit . ' stderr=' . trim((string) $stderr) . ' stdout=' . trim((string) $stdout));
    }
    return array('exit' => $exit, 'result' => $result, 'stderr' => trim((string) $stderr), 'stdout' => trim((string) $stdout));
}

function dzn_s114_wait_file(string $file, float $seconds = 20.0): bool {
    $deadline = microtime(true) + $seconds;
    while (!is_file($file) && microtime(true) < $deadline) usleep(50000);
    return is_file($file);
}

$assert(function_exists('proc_open'), 'Two-connection runtime requires proc_open');
$runDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-sms114-runtime-' . bin2hex(random_bytes(5));
$assert(mkdir($runDir, 0700, true), 'Runtime temp directory must be creatable');
wp_set_current_user(1);

// ---------------------------------------------------------------------------
// 1. Locked expiry: a concurrent writer commits expiry while recovery waits on FOR UPDATE.
// ---------------------------------------------------------------------------
$ruleExpiry = dzn_s114_rule_fixture($wpdb, $p, $suffix . 'a', $now, $future);
$report1 = dzn_sms114_report();
$cand1 = dzn_s114_candidate($report1, $ruleExpiry, 'notification_rule_deliveries');
$assert(is_array($cand1) && !empty($cand1['relevant']), 'Expiry fixture must be relevant before the race');
$ready1 = $runDir . '/ready-expiry';
$pipes1 = array();
$child1 = dzn_s114_start_child('mutate_lock', array(
    'DZN_SMS114_LOCK_TABLE' => 'rule',
    'DZN_SMS114_LOCK_ID' => (string) $ruleExpiry,
    'DZN_SMS114_MUTATION' => 'expiry',
    'DZN_SMS114_READY_FILE' => $ready1,
), $pipes1);
$assert(is_resource($child1), 'Expiry lock child must start');
$assert(dzn_s114_wait_file($ready1), 'Expiry lock child must acquire the row lock');
$assert((string) file_get_contents($ready1) === 'ready', 'Expiry lock child must report readiness');
$recover1Started = microtime(true);
$recover1 = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'runtime-attestation', $report1['fingerprint'], $backup);
$recover1Elapsed = microtime(true) - $recover1Started;
$expiryDone = dzn_s114_finish_child($child1, $pipes1);
$assert($expiryDone['exit'] === 0, 'Expiry lock child must commit cleanly: ' . $expiryDone['stderr']);
$assert($recover1Elapsed >= 1.0, 'Recovery must wait on the locked row before revalidating expiry');
$assert(count($recover1['requeued']) === 0, 'An expired-under-lock rule delivery must not be requeued');
$expirySkip = array_values(array_filter($recover1['skipped'], static fn(array $r): bool => (int) $r['id'] === $ruleExpiry && (string) $r['table'] === 'notification_rule_deliveries'));
$assert(count($expirySkip) === 1 && $expirySkip[0]['decision'] === 'expired_since_report', 'Locked expiry must skip with expired_since_report');
$assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}notification_rule_deliveries WHERE id=%d", $ruleExpiry)) === 'failed', 'Expired rule delivery must remain failed');
$assert(dzn_s114_audit_count($wpdb, $p, $ruleExpiry) === 0, 'Expired rule delivery must not write recovery audit');

// ---------------------------------------------------------------------------
// 1b. Unchanged expiry passing during the lock wait must be refused after a fresh clock read.
// ---------------------------------------------------------------------------
$soon = gmdate('Y-m-d H:i:s', time() + 5);
$ruleHold = dzn_s114_rule_fixture($wpdb, $p, $suffix . 'e', $now, $soon);
$reportHold = dzn_sms114_report();
$candHold = dzn_s114_candidate($reportHold, $ruleHold, 'notification_rule_deliveries');
$assert(is_array($candHold) && !empty($candHold['relevant']), 'Unchanged-expiry fixture must be relevant before the race');
$readyHold = $runDir . '/ready-hold';
$pipesHold = array();
$childHold = dzn_s114_start_child('mutate_lock', array(
    'DZN_SMS114_LOCK_TABLE' => 'rule',
    'DZN_SMS114_LOCK_ID' => (string) $ruleHold,
    'DZN_SMS114_MUTATION' => 'hold',
    'DZN_SMS114_HOLD_US' => '6500000',
    'DZN_SMS114_READY_FILE' => $readyHold,
), $pipesHold);
$assert(is_resource($childHold), 'Hold lock child must start');
$assert(dzn_s114_wait_file($readyHold) && (string) file_get_contents($readyHold) === 'ready', 'Hold lock child must acquire the row lock');
$recoverHoldStarted = microtime(true);
$recoverHold = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'runtime-attestation', $reportHold['fingerprint'], $backup);
$recoverHoldElapsed = microtime(true) - $recoverHoldStarted;
$holdDone = dzn_s114_finish_child($childHold, $pipesHold);
$assert($holdDone['exit'] === 0, 'Hold lock child must commit cleanly: ' . $holdDone['stderr']);
$assert($recoverHoldElapsed >= 1.5, 'Recovery must wait on the locked row before re-reading the clock');
$assert(count($recoverHold['requeued']) === 0, 'A delivery expiring while recovery waited must not be requeued');
$holdSkip = array_values(array_filter($recoverHold['skipped'], static fn(array $r): bool => (int) $r['id'] === $ruleHold && (string) $r['table'] === 'notification_rule_deliveries'));
$assert(count($holdSkip) === 1 && $holdSkip[0]['decision'] === 'expired_since_report', 'Fresh post-lock expiry must skip with expired_since_report');
$assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}notification_rule_deliveries WHERE id=%d", $ruleHold)) === 'failed', 'Unchanged-expiry refusal must leave rule delivery failed');
$assert(dzn_s114_audit_count($wpdb, $p, $ruleHold) === 0, 'Unchanged-expiry refusal must not write recovery audit');

// ---------------------------------------------------------------------------
// 2. Locked evidence mutation: a newer unfinished attempt appears while recovery waits.
// ---------------------------------------------------------------------------
$ruleAttempt = dzn_s114_rule_fixture($wpdb, $p, $suffix . 'b', $now, $future);
$report2 = dzn_sms114_report();
$cand2 = dzn_s114_candidate($report2, $ruleAttempt, 'notification_rule_deliveries');
$assert(is_array($cand2) && !empty($cand2['relevant']), 'Attempt fixture must be relevant before the race');
$ready2 = $runDir . '/ready-attempt';
$pipes2 = array();
$child2 = dzn_s114_start_child('mutate_lock', array(
    'DZN_SMS114_LOCK_TABLE' => 'rule',
    'DZN_SMS114_LOCK_ID' => (string) $ruleAttempt,
    'DZN_SMS114_MUTATION' => 'attempt_newer',
    'DZN_SMS114_READY_FILE' => $ready2,
), $pipes2);
$assert(is_resource($child2), 'Attempt lock child must start');
$assert(dzn_s114_wait_file($ready2) && (string) file_get_contents($ready2) === 'ready', 'Attempt lock child must acquire the row lock');
$recover2Started = microtime(true);
$recover2 = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'runtime-attestation', $report2['fingerprint'], $backup);
$recover2Elapsed = microtime(true) - $recover2Started;
$attemptDone = dzn_s114_finish_child($child2, $pipes2);
$assert($attemptDone['exit'] === 0, 'Attempt lock child must commit cleanly: ' . $attemptDone['stderr']);
$assert($recover2Elapsed >= 1.0, 'Recovery must wait on the locked rule row before reading attempts');
$assert(count($recover2['requeued']) === 0, 'A rule delivery with a newer unfinished attempt must not be requeued');
$attemptSkip = array_values(array_filter($recover2['skipped'], static fn(array $r): bool => (int) $r['id'] === $ruleAttempt && (string) $r['table'] === 'notification_rule_deliveries'));
$assert(count($attemptSkip) === 1 && $attemptSkip[0]['decision'] === 'ambiguous_handoff_blocked', 'Locked attempt-history mutation must block as ambiguous');
$assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}notification_rule_deliveries WHERE id=%d", $ruleAttempt)) === 'failed', 'Attempt-history refusal must leave rule delivery failed');
$assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}notification_rule_attempts WHERE delivery_id=%d", $ruleAttempt)) === 2, 'Attempt-history refusal must preserve the observed attempt rows');
$assert(dzn_s114_audit_count($wpdb, $p, $ruleAttempt) === 0, 'Attempt-history refusal must not write recovery audit');

// ---------------------------------------------------------------------------
// 3. Locked student ambiguity: a concurrent writer changes the row to unknown.
// ---------------------------------------------------------------------------
$studentId = dzn_s114_student_fixture($wpdb, $p, $suffix . 'c', $now);
$report3 = dzn_sms114_report();
$cand3 = dzn_s114_candidate($report3, $studentId, 'booking_request_student_notifications');
$assert(is_array($cand3) && !empty($cand3['relevant']), 'Student fixture must be relevant before the race');
$ready3 = $runDir . '/ready-student';
$pipes3 = array();
$child3 = dzn_s114_start_child('mutate_lock', array(
    'DZN_SMS114_LOCK_TABLE' => 'student',
    'DZN_SMS114_LOCK_ID' => (string) $studentId,
    'DZN_SMS114_MUTATION' => 'student_ambiguous',
    'DZN_SMS114_READY_FILE' => $ready3,
), $pipes3);
$assert(is_resource($child3), 'Student lock child must start');
$assert(dzn_s114_wait_file($ready3) && (string) file_get_contents($ready3) === 'ready', 'Student lock child must acquire the row lock');
$recover3Started = microtime(true);
$recover3 = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'runtime-attestation', $report3['fingerprint'], $backup);
$recover3Elapsed = microtime(true) - $recover3Started;
$studentDone = dzn_s114_finish_child($child3, $pipes3);
$assert($studentDone['exit'] === 0, 'Student lock child must commit cleanly: ' . $studentDone['stderr']);
$assert($recover3Elapsed >= 1.0, 'Recovery must wait on the locked student row');
$assert(count($recover3['requeued']) === 0, 'A student row becoming ambiguous under lock must not be requeued');
$studentSkip = array_values(array_filter($recover3['skipped'], static fn(array $r): bool => (int) $r['id'] === $studentId && (string) $r['table'] === 'booking_request_student_notifications'));
$assert(count($studentSkip) === 1 && $studentSkip[0]['decision'] === 'ambiguous_handoff_blocked', 'Locked student ambiguity must block as ambiguous_handoff_blocked');
$assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}booking_request_student_notifications WHERE id=%d", $studentId)) === 'failed' && (string) $wpdb->get_var($wpdb->prepare("SELECT last_error_code FROM {$p}booking_request_student_notifications WHERE id=%d", $studentId)) === 'mobile_unknown_sms', 'Locked student refusal must preserve the failed unknown row');
$assert(dzn_s114_audit_count($wpdb, $p, $studentId) === 0, 'Locked student refusal must not write recovery audit');

// ---------------------------------------------------------------------------
// 4. Two concurrent recoveries: one commits, the other observes the changed state.
// ---------------------------------------------------------------------------
$ruleRace = dzn_s114_rule_fixture($wpdb, $p, $suffix . 'd', $now, $future);
$report4 = dzn_sms114_report();
$cand4 = dzn_s114_candidate($report4, $ruleRace, 'notification_rule_deliveries');
$assert(is_array($cand4) && !empty($cand4['relevant']), 'Race fixture must be relevant before the race');
$assert($wpdb->query('START TRANSACTION') !== false, 'Parent lock transaction must start');
$lockedRow = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$p}notification_rule_deliveries WHERE id=%d FOR UPDATE", $ruleRace), ARRAY_A);
$assert(is_array($lockedRow), 'Parent must hold the target row lock');
$raceReady = array($runDir . '/ready-race-1', $runDir . '/ready-race-2');
$raceResult = array($runDir . '/result-race-1', $runDir . '/result-race-2');
$racePipes = array(array(), array());
$raceChildren = array();
foreach (array(1, 2) as $index) {
    $raceChildren[$index] = dzn_s114_start_child('recover', array(
        'DZN_SMS114_FINGERPRINT' => $report4['fingerprint'],
        'DZN_SMS114_BACKUP' => $backup,
        'DZN_SMS114_READY_FILE' => $raceReady[$index - 1],
        'DZN_SMS114_RESULT_FILE' => $raceResult[$index - 1],
    ), $racePipes[$index - 1]);
    $assert(is_resource($raceChildren[$index]), 'Race child ' . $index . ' must start');
}
foreach ($raceReady as $ready) $assert(dzn_s114_wait_file($ready), 'Both race children must reach recovery');
usleep(2000000);
$assert($wpdb->query('COMMIT') !== false, 'Parent lock transaction must commit');
$raceDone = array();
foreach (array(1, 2) as $index) $raceDone[$index] = dzn_s114_finish_child($raceChildren[$index], $racePipes[$index - 1], $raceResult[$index - 1]);
$winners = 0;
$losers = 0;
$sawBlocking = false;
foreach ($raceDone as $done) {
    $assert($done['exit'] === 0, 'Race child must exit cleanly: ' . $done['stderr']);
    $result = $done['result'];
    $assert(!empty($result['ok']), 'Race child must return a structured recovery result');
    if (!empty($result['elapsed']) && (float) $result['elapsed'] >= 0.5) $sawBlocking = true;
    foreach ((array) ($result['requeued'] ?? array()) as $row) {
        if ((int) $row['id'] === $ruleRace && (string) $row['table'] === 'notification_rule_deliveries') $winners++;
    }
    foreach ((array) ($result['skipped'] ?? array()) as $row) {
        if ((int) $row['id'] === $ruleRace && (string) $row['table'] === 'notification_rule_deliveries') $losers++;
    }
}
$assert($sawBlocking, 'At least one concurrent recovery must block on the parent row lock');
$assert($winners === 1 && $losers === 1, 'Exactly one concurrent recovery must requeue and one must skip, got winners=' . $winners . ' losers=' . $losers);
$assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}notification_rule_deliveries WHERE id=%d", $ruleRace)) === 'queued', 'Winning recovery must requeue the rule delivery once');
$assert((int) $wpdb->get_var($wpdb->prepare("SELECT attempt_count FROM {$p}notification_rule_deliveries WHERE id=%d", $ruleRace)) === 1, 'Winning recovery must preserve attempt count');
$assert(dzn_s114_audit_count($wpdb, $p, $ruleRace) === 1, 'Concurrent recovery must write exactly one recovery audit');
$assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}notification_rule_attempts WHERE delivery_id=%d", $ruleRace)) === 1, 'Concurrent recovery must preserve the attempt history');
// ---------------------------------------------------------------------------
// 5. Locking-read failure after an earlier candidate wrote: lock wait timeout rolls back the whole batch.
// ---------------------------------------------------------------------------
$studentLockWait = dzn_s114_student_fixture($wpdb, $p, $suffix . 'f', $now);
$ruleLockWait = dzn_s114_rule_fixture($wpdb, $p, $suffix . 'g', $now, $future);
$report5 = dzn_sms114_report();
$candStudent5 = dzn_s114_candidate($report5, $studentLockWait, 'booking_request_student_notifications');
$candRule5 = dzn_s114_candidate($report5, $ruleLockWait, 'notification_rule_deliveries');
$assert(is_array($candStudent5) && !empty($candStudent5['relevant']) && is_array($candRule5) && !empty($candRule5['relevant']), 'Locking-read failure fixtures must both be relevant before the race');
$readyWait = $runDir . '/ready-lockwait';
$pipesWait = array();
$childWait = dzn_s114_start_child('mutate_lock', array(
    'DZN_SMS114_LOCK_TABLE' => 'rule',
    'DZN_SMS114_LOCK_ID' => (string) $ruleLockWait,
    'DZN_SMS114_MUTATION' => 'hold',
    'DZN_SMS114_HOLD_US' => '3500000',
    'DZN_SMS114_READY_FILE' => $readyWait,
), $pipesWait);
$assert(is_resource($childWait), 'Lock wait child must start');
$assert(dzn_s114_wait_file($readyWait) && (string) file_get_contents($readyWait) === 'ready', 'Lock wait child must acquire the rule row lock');
$assert($wpdb->query('SET SESSION innodb_lock_wait_timeout=1') !== false, 'Lock wait timeout must be configurable');
$lockWaitError = null;
$lockWaitStarted = microtime(true);
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'runtime-attestation', $report5['fingerprint'], $backup); } catch (Throwable $e) { $lockWaitError = $e->getMessage(); }
$lockWaitElapsed = microtime(true) - $lockWaitStarted;
$waitDone = dzn_s114_finish_child($childWait, $pipesWait);
$assert($wpdb->query('SET SESSION innodb_lock_wait_timeout=50') !== false, 'Lock wait timeout must restore');
$assert($waitDone['exit'] === 0, 'Lock wait child must commit cleanly: ' . $waitDone['stderr']);
$assert($lockWaitElapsed >= 0.8, 'Recovery must wait on the locked rule row before failing');
$assert(is_string($lockWaitError) && str_contains($lockWaitError, 'recovery_rolled_back:recovery_locked_read_failed'), 'Locking-read failure must throw recovery_locked_read_failed, got ' . var_export($lockWaitError, true));
$assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}booking_request_student_notifications WHERE id=%d", $studentLockWait)) === 'failed' && (string) $wpdb->get_var($wpdb->prepare("SELECT last_error_code FROM {$p}booking_request_student_notifications WHERE id=%d", $studentLockWait)) === 'refused_mobile_failed_parameter_validation_114', 'Earlier student requeue must be rolled back with the failed transaction');
$assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}notification_rule_deliveries WHERE id=%d", $ruleLockWait)) === 'failed', 'Lock-read failure must leave the locked rule delivery failed');
$assert(dzn_s114_audit_count($wpdb, $p, $studentLockWait) === 0 && dzn_s114_audit_count($wpdb, $p, $ruleLockWait) === 0, 'Locking-read failure must roll back all audit rows');

// ---------------------------------------------------------------------------
// 6. Actual SQL limit with malformed SQL-matching rows ahead of a verified refusal must be incomplete.
// ---------------------------------------------------------------------------
for ($index = 0; $index < 501; $index++) {
    dzn_s114_rule_delivery_fixture($wpdb, $p, $suffix . 'h', $index, $now, $future, 'parameterXvalidation_114');
}
$verifiedBeyond = dzn_s114_rule_fixture($wpdb, $p, $suffix . 'i', $now, $future);
$report6 = dzn_sms114_report();
$assert($report6['ok'] === false && ($report6['error'] ?? '') === 'candidate_scan_incomplete' && ($report6['scan']['complete'] ?? true) === false && !empty($report6['scan']['truncated_tables']['notification_rule_deliveries']), 'Full SQL sentinel page must be reported incomplete');
$assert(dzn_s114_candidate($report6, $verifiedBeyond, 'notification_rule_deliveries') === null, 'Verified refusal beyond a full SQL sentinel page must not be reported complete');
$auditBefore6 = count((array) $wpdb->get_results("SELECT id FROM {$p}platform_audit_events WHERE event_type='sms_provider_error_114.recovery_requeued'"));
$bulkError = null;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'runtime-attestation', $report6['fingerprint'], $backup); } catch (Throwable $e) { $bulkError = $e->getMessage(); }
$assert($bulkError === 'candidate_scan_incomplete', 'Recovery must refuse an incomplete SQL sentinel scan, got ' . var_export($bulkError, true));
$auditAfter6 = count((array) $wpdb->get_results("SELECT id FROM {$p}platform_audit_events WHERE event_type='sms_provider_error_114.recovery_requeued'"));
$assert($auditAfter6 === $auditBefore6, 'Incomplete SQL sentinel recovery must not write any audit row');

@unlink($ready1); @unlink($readyHold); @unlink($ready2); @unlink($ready3); @unlink($readyWait);
foreach ($raceReady as $f) @unlink($f);
foreach ($raceResult as $f) @unlink($f);
@rmdir($runDir);

echo "SMS provider error 114 recovery runtime: PASS\n";
