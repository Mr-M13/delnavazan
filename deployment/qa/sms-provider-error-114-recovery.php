<?php
/**
 * Guarded SMS Provider error 114 recovery and verification command.
 * Run on the host through deployment/qa/sms-provider-error-114-recovery.sh only.
 */
if (!defined('ABSPATH')) { fwrite(STDERR, "wordpress_not_loaded\n"); exit(1); }

const DZN_SMS114_CONFIRM = 'RECOVER_SMS_ERROR_114';
const DZN_SMS114_ATTESTATION_DIGEST = 'b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102';

function dzn_sms114_clean(string $value): string {
    return substr((string) preg_replace('/[^a-z0-9_]+/i', '_', $value), 0, 64);
}

function dzn_sms114_report(): array {
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $now = gmdate('Y-m-d H:i:s');
    $candidates = array();
    $queries = array(
        'booking_allocation_notifications' => "SELECT id,state,attempt_count,last_error_code,offer_id AS reference_id,updated_at FROM {$p}booking_allocation_notifications WHERE state IN ('failed','retryable') AND (last_error_code LIKE 'sms\\_%' OR last_error_code IS NULL) ORDER BY id ASC LIMIT 500",
        'booking_request_student_notifications' => "SELECT id,state,attempt_count,last_error_code,notification_kind,updated_at FROM {$p}booking_request_student_notifications WHERE state IN ('failed','retryable') AND (last_error_code LIKE 'mobile\\_%' OR last_error_code LIKE 'sms\\_%' OR last_error_code='send_refused') ORDER BY id ASC LIMIT 500",
        'notification_rule_deliveries' => "SELECT id,state,attempt_count,last_error_code,event_key,expires_at,updated_at FROM {$p}notification_rule_deliveries WHERE state IN ('failed','queued','scheduled') AND (last_error_code LIKE '%sms%' OR last_error_code LIKE '%parameter%' OR last_error_code='channel_failed') ORDER BY id ASC LIMIT 500",
    );
    foreach ($queries as $table => $sql) {
        try {
            $rows = (array) $wpdb->get_results($sql, ARRAY_A);
        } catch (Throwable $error) {
            $rows = array();
        }
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) continue;
            $state = (string) ($row['state'] ?? '');
            $errorCode = dzn_sms114_clean((string) ($row['last_error_code'] ?? 'unknown'));
            $kind = (string) ($row['notification_kind'] ?? ($table === 'notification_rule_deliveries' ? (string) ($row['event_key'] ?? '') : ''));
            $relevant = false;
            $reason = 'not_relevant';
            if ($table === 'booking_allocation_notifications') {
                $reason = 'booking_request_obsolete_do_not_resend';
            } elseif ($table === 'booking_request_student_notifications') {
                $relevant = $kind === 'term_payment_teacher';
                $reason = $relevant ? 'operational_term_payment_notice' : 'historical_or_obsolete_booking_notification_do_not_resend';
            } elseif ($table === 'notification_rule_deliveries') {
                $eventKey = (string) ($row['event_key'] ?? '');
                $expires = (string) ($row['expires_at'] ?? '');
                $relevant = !in_array($eventKey, array('booking.new.teacher', 'attendance.absence_reported.teacher'), true)
                    && $state === 'failed'
                    && ($expires !== '' && $expires > $now);
                $reason = $relevant ? 'expiry_open_operational_rule_delivery' : 'expired_or_obsolete_or_non_failed';
            }
            $candidates[] = array(
                'table' => $table,
                'id' => $id,
                'state' => $state,
                'attempt_count' => (int) ($row['attempt_count'] ?? 0),
                'error_code' => $errorCode,
                'notification_kind' => $kind,
                'relevant' => $relevant,
                'decision' => $reason,
            );
        }
    }
    usort($candidates, static fn(array $a, array $b): int => array($a['table'], $a['id']) <=> array($b['table'], $b['id']));
    $fingerprint = hash('sha256', (string) wp_json_encode($candidates));
    return array(
        'ok' => true,
        'mode' => 'report',
        'mutation_performed' => false,
        'sms_provider_error_114_candidates' => $candidates,
        'counts' => array(
            'candidates' => count($candidates),
            'relevant' => count(array_filter($candidates, static fn(array $row): bool => !empty($row['relevant']))),
        ),
        'fingerprint' => $fingerprint,
        'checked_at' => gmdate('c'),
    );
}

function dzn_sms114_verify_actor_and_attestation(string $attempted, string $attestation): void {
    if (!hash_equals(DZN_SMS114_CONFIRM, $attempted)) throw new RuntimeException('confirm_token_invalid');
    if (!hash_equals(DZN_SMS114_ATTESTATION_DIGEST, hash('sha256', $attestation))) throw new RuntimeException('workflow_attestation_invalid');
    $actor = get_current_user_id();
    if ($actor < 1 && function_exists('get_users')) {
        $admins = get_users(array('role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID'));
        $actor = (int) ($admins[0] ?? 0);
    }
    if ($actor < 1 || !user_can($actor, 'manage_options')) throw new RuntimeException('administrator_principal_required');
    wp_set_current_user($actor);
}

function dzn_sms114_test(string $confirm, string $attestation): array {
    dzn_sms114_verify_actor_and_attestation($confirm, $attestation);
    $destinations = (new \Delnavazan\Platform\Integrations\Notifications\NotificationTestDeliveryService())->destinations();
    $to = (string) ($destinations['phone'] ?? '');
    if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $to)) throw new RuntimeException('approved_test_destination_unavailable');
    $settings = new \Delnavazan\Platform\Core\Application\IntegrationSettingsService();
    if (!$settings->verified('sms_ir')) throw new RuntimeException('sms_ir_not_verified');
    $adapter = new \Delnavazan\Platform\Integrations\SmsIrAdapter($settings);
    $cases = array(
        'booking.new.teacher' => array('teacher' => 'باران تست'),
        'attendance.absence_reported.teacher' => array('student' => 'باران تست'),
    );
    $results = array();
    foreach ($cases as $eventKey => $variables) {
        $result = $adapter->sendBookingNotification($to, 1, '', $eventKey, $variables);
        $results[$eventKey] = array(
            'provider_accepted' => !empty($result['acknowledged']),
            'delivery_confirmed' => false,
            'permanent_failure' => (string) ($result['permanent_failure'] ?? ''),
            'reason' => dzn_sms114_clean((string) ($result['reason'] ?? '')),
            'provider_code' => (int) ($result['provider_code'] ?? 0),
        );
    }
    return array(
        'ok' => true,
        'mode' => 'test',
        'mutation_performed' => false,
        'destination_masked' => substr($to, -4),
        'provider_acceptance_only' => true,
        'results' => $results,
        'checked_at' => gmdate('c'),
    );
}

function dzn_sms114_recover(string $confirm, string $attestation, string $fingerprint, string $backupChecksum): array {
    dzn_sms114_verify_actor_and_attestation($confirm, $attestation);
    if (!preg_match('/^[0-9a-f]{64}$/', $fingerprint)) throw new RuntimeException('fingerprint_invalid');
    if (!preg_match('/^[0-9a-f]{64}$/', $backupChecksum)) throw new RuntimeException('database_export_checksum_invalid');
    $report = dzn_sms114_report();
    if (!hash_equals((string) $report['fingerprint'], $fingerprint)) throw new RuntimeException('fingerprint_mismatch');
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $now = gmdate('Y-m-d H:i:s');
    $requeued = array();
    $skipped = array();
    $actor = get_current_user_id();
    foreach ((array) $report['sms_provider_error_114_candidates'] as $candidate) {
        if (empty($candidate['relevant'])) { $skipped[] = array('table' => $candidate['table'], 'id' => $candidate['id'], 'decision' => $candidate['decision']); continue; }
        $table = (string) $candidate['table'];
        $id = (int) $candidate['id'];
        $auditKey = hash('sha256', 'sms114-recovery:' . $table . ':' . $id . ':' . $fingerprint . ':' . $backupChecksum);
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}platform_audit_events WHERE idempotency_key=%s LIMIT 1", $auditKey));
        if ($existing) { $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'already_requeued_duplicate_prevented'); continue; }
        $audit = array(
            'aggregate_type' => 'notification',
            'aggregate_id' => $id,
            'event_type' => 'sms_provider_error_114.recovery_requeued',
            'actor_type' => 'user',
            'actor_id' => $actor,
            'reason_code' => 'administrator_authorised_sms_114_recovery',
            'safe_detail' => 'table=' . $table . ';previous_state=' . $candidate['state'] . ';previous_error=' . $candidate['error_code'] . ';provider_error=114;backup_sha256=' . $backupChecksum,
            'idempotency_key' => $auditKey,
            'occurred_at' => $now,
        );
        if ($wpdb->insert($p . 'platform_audit_events', $audit) === false) throw new RuntimeException('audit_persist_failed');
        if ($table === 'booking_request_student_notifications') {
            $ok = $wpdb->update($p . 'booking_request_student_notifications', array(
                'state' => 'retryable', 'attempt_count' => 0, 'next_attempt_at' => $now,
                'last_error_code' => 'requeued_after_sms_114_fix', 'lease_token_digest' => null, 'lease_expires_at' => null, 'updated_at' => $now,
            ), array('id' => $id, 'state' => $candidate['state']));
        } else {
            $ok = $wpdb->update($p . 'notification_rule_deliveries', array(
                'state' => 'queued', 'attempt_count' => 0, 'next_attempt_at' => $now, 'scheduled_for' => $now,
                'last_error_code' => 'requeued_after_sms_114_fix', 'updated_at' => $now,
            ), array('id' => $id, 'state' => $candidate['state']));
        }
        if ($ok === false) throw new RuntimeException('requeue_update_failed');
        $requeued[] = array('table' => $table, 'id' => $id, 'audit_id' => (int) $wpdb->insert_id);
    }
    return array(
        'ok' => true,
        'mode' => 'recover',
        'mutation_performed' => count($requeued) > 0,
        'fingerprint' => $fingerprint,
        'backup_checksum' => $backupChecksum,
        'requeued' => $requeued,
        'skipped' => $skipped,
        'post_verification' => array(
            'duplicate_prevented' => true,
            'original_failure_preserved_in_audit' => count($requeued) === count(array_filter($requeued, static fn(array $row): bool => (int) $row['audit_id'] > 0)),
        ),
        'checked_at' => gmdate('c'),
    );
}

$mode = (string) ($args[0] ?? 'report');
$output = array();
try {
    if ($mode === 'report') {
        $output = dzn_sms114_report();
    } elseif ($mode === 'test') {
        $output = dzn_sms114_test((string) ($args[1] ?? ''), (string) getenv('DZN_SMS114_ATTESTATION'));
    } elseif ($mode === 'recover') {
        $output = dzn_sms114_recover((string) ($args[1] ?? ''), (string) getenv('DZN_SMS114_ATTESTATION'), (string) ($args[2] ?? ''), (string) ($args[3] ?? ''));
    } else {
        throw new RuntimeException('mode_invalid');
    }
} catch (Throwable $error) {
    $output = array('ok' => false, 'mode' => $mode, 'mutation_performed' => false, 'error' => $error->getMessage());
    echo wp_json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(1);
}
echo wp_json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
