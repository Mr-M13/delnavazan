<?php
/**
 * Guarded SMS Provider error 114 recovery and verification command.
 * Run on the host through deployment/qa/sms-provider-error-114-recovery.sh only.
 */
if (!defined('ABSPATH')) { fwrite(STDERR, "wordpress_not_loaded\n"); exit(1); }

const DZN_SMS114_CONFIRM = 'RECOVER_SMS_ERROR_114';

function dzn_sms114_clean(string $value): string {
    return substr((string) preg_replace('/[^a-z0-9_]+/i', '_', $value), 0, 64);
}

function dzn_sms114_is_ambiguous_code(string $code): bool {
    $code = strtolower(dzn_sms114_clean($code));
    if ($code === '') return false;
    if (class_exists('\\Delnavazan\\Platform\\Core\\Application\\NotificationHandoffAmbiguity')) {
        return \Delnavazan\Platform\Core\Application\NotificationHandoffAmbiguity::isCode($code);
    }
    return in_array($code, array('handoff_outcome_unknown', 'handoff_unknown', 'sms_outcome_unknown'), true)
        || str_starts_with($code, 'mobile_unknown')
        || str_starts_with($code, 'mobile_retryable')
        || str_contains($code, 'outcome_unknown');
}

function dzn_sms114_has_114_refusal(string $code): bool {
    $code = strtolower(dzn_sms114_clean($code));
    if ($code === '' || dzn_sms114_is_ambiguous_code($code)) return false;
    return str_contains($code, 'parameter_validation') && preg_match('/114/', $code) === 1;
}

function dzn_sms114_rule_114_outcome(int $deliveryId): string {
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $outcome = $wpdb->get_var($wpdb->prepare(
        "SELECT outcome_code FROM {$p}notification_rule_attempts WHERE delivery_id=%d AND channel='sms' AND outcome_code IS NOT NULL AND outcome_code LIKE '%parameter_validation%' AND outcome_code LIKE '%114%' ORDER BY attempt_sequence DESC LIMIT 1",
        $deliveryId
    ));
    return is_string($outcome) ? $outcome : '';
}

function dzn_sms114_candidate_queries(string $p): array {
    return array(
        'booking_allocation_notifications' => "SELECT id,state,attempt_count,last_error_code,offer_id AS reference_id,updated_at FROM {$p}booking_allocation_notifications WHERE state IN ('failed','retryable') AND (last_error_code LIKE 'sms\\_%' OR last_error_code IS NULL) ORDER BY id ASC LIMIT 500",
        'booking_request_student_notifications' => "SELECT id,state,attempt_count,last_error_code,notification_kind,updated_at FROM {$p}booking_request_student_notifications WHERE state IN ('failed','retryable') AND (last_error_code LIKE 'mobile\\_%' OR last_error_code LIKE 'sms\\_%' OR last_error_code='send_refused') ORDER BY id ASC LIMIT 500",
        'notification_rule_deliveries' => "SELECT id,state,attempt_count,last_error_code,event_key,expires_at,updated_at FROM {$p}notification_rule_deliveries WHERE state='failed' AND (last_error_code LIKE '%sms%' OR last_error_code LIKE '%parameter%' OR last_error_code IN ('channel_failed','retry_exhausted','send_refused')) ORDER BY id ASC LIMIT 500",
    );
}

function dzn_sms114_rule_relevant(array $row, string $now): bool {
    $eventKey = (string) ($row['event_key'] ?? '');
    if (in_array($eventKey, array('booking.new.teacher', 'attendance.absence_reported.teacher'), true)) return false;
    if ((string) ($row['state'] ?? '') !== 'failed') return false;
    $expires = trim((string) ($row['expires_at'] ?? ''));
    return $expires === '' || $expires > $now;
}

function dzn_sms114_report(): array {
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $now = gmdate('Y-m-d H:i:s');
    $candidates = array();
    foreach (dzn_sms114_candidate_queries($p) as $table => $sql) {
        try {
            $rows = (array) $wpdb->get_results($sql, ARRAY_A);
        } catch (Throwable $error) {
            $rows = array();
        }
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) continue;
            $state = (string) ($row['state'] ?? '');
            $rawError = (string) ($row['last_error_code'] ?? '');
            $errorCode = dzn_sms114_clean($rawError !== '' ? $rawError : 'unknown');
            $kind = (string) ($row['notification_kind'] ?? ($table === 'notification_rule_deliveries' ? (string) ($row['event_key'] ?? '') : ''));
            $relevant = false;
            $reason = 'not_relevant';
            $ambiguous = dzn_sms114_is_ambiguous_code($rawError);
            if ($table === 'booking_allocation_notifications') {
                $reason = 'booking_request_obsolete_do_not_resend';
            } elseif ($table === 'booking_request_student_notifications') {
                if ($ambiguous) {
                    $reason = 'ambiguous_handoff_do_not_requeue';
                } elseif ($kind !== 'term_payment_teacher') {
                    $reason = 'historical_or_obsolete_booking_notification_do_not_resend';
                } elseif (!dzn_sms114_has_114_refusal($rawError)) {
                    $reason = 'insufficient_114_refusal_evidence';
                } else {
                    $relevant = true;
                    $reason = 'operational_term_payment_notice';
                }
            } elseif ($table === 'notification_rule_deliveries') {
                $ruleOutcome = $state === 'failed' ? dzn_sms114_rule_114_outcome($id) : '';
                $ruleAmbiguous = $ambiguous || dzn_sms114_is_ambiguous_code($ruleOutcome);
                $expires = trim((string) ($row['expires_at'] ?? ''));
                if ($ruleAmbiguous) {
                    $reason = 'ambiguous_handoff_do_not_requeue';
                } elseif (!dzn_sms114_rule_relevant($row, $now)) {
                    $reason = $state !== 'failed' ? 'non_failed_rule_delivery' : 'expired_or_obsolete_or_excluded_rule_delivery';
                } elseif (!dzn_sms114_has_114_refusal($ruleOutcome)) {
                    $reason = 'insufficient_114_refusal_evidence';
                } else {
                    $relevant = true;
                    $reason = $expires === '' ? 'open_operational_rule_delivery' : 'expiry_open_operational_rule_delivery';
                }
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
    if (trim($attestation) === '' || $attestation === 'none') throw new RuntimeException('workflow_attestation_invalid');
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
        'booking.new.teacher' => array('template_key' => 'teacher_new_booking', 'variables' => array('teacher' => 'باران تست')),
        'attendance.absence_reported.teacher' => array('template_key' => 'teacher_absence_notice', 'variables' => array('student' => 'باران تست')),
    );
    $results = array();
    foreach ($cases as $eventKey => $case) {
        $field = \Delnavazan\Platform\Integrations\Notifications\SmsIrTemplateRegistry::settingsField((string) $case['template_key']);
        $templateId = (int) $settings->value('sms_ir', $field);
        $result = $adapter->sendBookingNotification($to, 1, '', $eventKey, (array) $case['variables']);
        $results[$eventKey] = array(
            'route' => $templateId > 0 ? 'template_endpoint' : 'bulk',
            'template_id' => $templateId,
            'template_id_configured' => $templateId > 0,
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
    $allowed = array(
        'booking_request_student_notifications' => array('table' => $p . 'booking_request_student_notifications', 'update' => array(
            'state' => 'retryable', 'attempt_count' => 0, 'next_attempt_at' => $now,
            'last_error_code' => 'requeued_after_sms_114_fix', 'lease_token_digest' => null, 'lease_expires_at' => null, 'updated_at' => $now,
        ), 'expected_state' => 'retryable'),
        'notification_rule_deliveries' => array('table' => $p . 'notification_rule_deliveries', 'update' => array(
            'state' => 'queued', 'next_attempt_at' => $now, 'scheduled_for' => $now,
            'last_error_code' => 'requeued_after_sms_114_fix', 'updated_at' => $now,
        ), 'expected_state' => 'queued'),
    );
    if ($wpdb->query('START TRANSACTION') === false) throw new RuntimeException('recovery_transaction_start_failed');
    try {
        foreach ((array) $report['sms_provider_error_114_candidates'] as $candidate) {
            if (empty($candidate['relevant'])) { $skipped[] = array('table' => $candidate['table'], 'id' => $candidate['id'], 'decision' => $candidate['decision']); continue; }
            $table = (string) $candidate['table'];
            if (!isset($allowed[$table])) { $skipped[] = array('table' => $table, 'id' => $candidate['id'], 'decision' => 'unsupported_recovery_table'); continue; }
            $id = (int) $candidate['id'];
            $target = $allowed[$table];
            $auditKey = hash('sha256', 'sms114-recovery:' . $table . ':' . $id . ':' . $fingerprint . ':' . $backupChecksum);
            $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}platform_audit_events WHERE idempotency_key=%s LIMIT 1", $auditKey));
            if ($existing) { $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'already_requeued_duplicate_prevented'); continue; }
            $current = $wpdb->get_row($wpdb->prepare("SELECT id,state,attempt_count,last_error_code FROM {$target['table']} WHERE id=%d FOR UPDATE", $id), ARRAY_A);
            $currentRaw = is_array($current) ? (string) ($current['last_error_code'] ?? '') : '';
            if (is_array($current) && dzn_sms114_is_ambiguous_code($currentRaw)) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'ambiguous_handoff_blocked');
                continue;
            }
            if (!is_array($current) || (string) ($current['state'] ?? '') !== (string) $candidate['state']
                || dzn_sms114_clean($currentRaw) !== (string) $candidate['error_code']) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'state_changed_since_report');
                continue;
            }
            if ($table === 'booking_request_student_notifications' && !dzn_sms114_has_114_refusal($currentRaw)) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'insufficient_114_refusal_evidence');
                continue;
            }
            if ($table === 'notification_rule_deliveries') {
                $currentOutcome = dzn_sms114_rule_114_outcome($id);
                if (dzn_sms114_is_ambiguous_code($currentOutcome)) {
                    $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'ambiguous_handoff_blocked');
                    continue;
                }
                if (!dzn_sms114_has_114_refusal($currentOutcome)) {
                    $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'insufficient_114_refusal_evidence');
                    continue;
                }
            }
            $update = $target['update'];
            if ($table === 'notification_rule_deliveries') {
                $maxSequence = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(attempt_sequence),0) FROM {$p}notification_rule_attempts WHERE delivery_id=%d", $id));
                $currentAttempt = (int) ($current['attempt_count'] ?? 0);
                if ($maxSequence > $currentAttempt) $update['attempt_count'] = $maxSequence;
            }
            $safeDetail = 'table=' . $table . ';previous_state=' . $candidate['state']
                . ';previous_error=' . $candidate['error_code'] . ';incident=sms_provider_error_114;backup_sha256=' . $backupChecksum;
            $audit = array(
                'aggregate_type' => 'notification',
                'aggregate_id' => $id,
                'event_type' => 'sms_provider_error_114.recovery_requeued',
                'actor_type' => 'user',
                'actor_id' => $actor,
                'reason_code' => 'administrator_authorised_sms_114_recovery',
                'safe_detail' => $safeDetail,
                'idempotency_key' => $auditKey,
                'occurred_at' => $now,
            );
            if ($wpdb->insert($p . 'platform_audit_events', $audit) === false) throw new RuntimeException('audit_persist_failed');
            $auditId = (int) $wpdb->insert_id;
            if ($auditId < 1) throw new RuntimeException('audit_persist_failed');
            $updated = $wpdb->update($target['table'], $update, array('id' => $id, 'state' => $candidate['state']));
            if ($updated !== 1) throw new RuntimeException('requeue_update_failed');
            $requeued[] = array('table' => $table, 'id' => $id, 'audit_id' => $auditId, 'previous_error' => $candidate['error_code'], 'audit_key' => $auditKey);
        }
        $duplicatePrevented = false;
        $failurePreserved = false;
        if ($requeued !== array()) {
            $duplicatePrevented = true;
            $failurePreserved = true;
            foreach ($requeued as $row) {
                $target = $allowed[(string) $row['table']];
                $state = (string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$target['table']} WHERE id=%d LIMIT 1", (int) $row['id']));
                $auditCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE idempotency_key=%s AND event_type='sms_provider_error_114.recovery_requeued' LIMIT 1", (string) $row['audit_key']));
                $detail = (string) $wpdb->get_var($wpdb->prepare("SELECT safe_detail FROM {$p}platform_audit_events WHERE idempotency_key=%s LIMIT 1", (string) $row['audit_key']));
                if ($state !== $target['expected_state']) throw new RuntimeException('post_state_verification_failed');
                if ($auditCount !== 1) $duplicatePrevented = false;
                if (!str_contains($detail, 'previous_error=' . $row['previous_error']) || !str_contains($detail, 'table=' . $row['table'])) $failurePreserved = false;
            }
        }
        if ($wpdb->query('COMMIT') === false) throw new RuntimeException('recovery_transaction_commit_failed');
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        throw new RuntimeException('recovery_rolled_back:' . $error->getMessage());
    }
    return array(
        'ok' => true,
        'mode' => 'recover',
        'mutation_performed' => count($requeued) > 0,
        'fingerprint' => $fingerprint,
        'backup_checksum' => $backupChecksum,
        'requeued' => array_map(static fn(array $row): array => array('table' => $row['table'], 'id' => $row['id'], 'audit_id' => $row['audit_id'], 'previous_error' => $row['previous_error']), $requeued),
        'skipped' => $skipped,
        'post_verification' => array(
            'duplicate_prevented' => $duplicatePrevented,
            'original_failure_preserved_in_audit' => $failurePreserved,
            'verified_requeued' => count($requeued),
        ),
        'checked_at' => gmdate('c'),
    );
}

if (!defined('DZN_SMS114_LIBRARY_ONLY')) {
    $mode = (string) ($args[0] ?? 'report');
    $output = array();
    try {
        if ($mode === 'report') {
            $output = dzn_sms114_report();
        } elseif ($mode === 'test') {
            $output = dzn_sms114_test((string) ($args[1] ?? ''), (string) getenv('DZN_MUTATION_ATTESTATION'));
        } elseif ($mode === 'recover') {
            $output = dzn_sms114_recover((string) ($args[1] ?? ''), (string) getenv('DZN_MUTATION_ATTESTATION'), (string) ($args[2] ?? ''), (string) ($args[3] ?? ''));
        } else {
            throw new RuntimeException('mode_invalid');
        }
    } catch (Throwable $error) {
        $output = array('ok' => false, 'mode' => $mode, 'mutation_performed' => false, 'error' => $error->getMessage());
        echo wp_json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
        exit(1);
    }
    echo wp_json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}
