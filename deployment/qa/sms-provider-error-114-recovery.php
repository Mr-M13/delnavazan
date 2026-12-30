<?php
/**
 * Guarded SMS Provider error 114 recovery and verification command.
 * Run on the host through deployment/qa/sms-provider-error-114-recovery.sh only.
 */
if (!defined('ABSPATH')) { fwrite(STDERR, "wordpress_not_loaded\n"); exit(1); }

const DZN_SMS114_CONFIRM = 'RECOVER_SMS_ERROR_114';
const DZN_SMS114_RECOVERY_STATE_CODE = 'requeued_after_verified_sms_114_refusal';
const DZN_SMS114_STUDENT_114_CODE = 'refused_mobile_failed_parameter_validation_114';
const DZN_SMS114_RULE_114_CODE = 'refused_parameter_validation_114';
const DZN_SMS114_LEGACY_STUDENT_114_CODE = 'mobile_failed_parameter_validation_114';
const DZN_SMS114_LEGACY_RULE_114_CODE = 'parameter_validation_114';
const DZN_SMS114_LEGACY_RECOVERY_STATE_CODE = 'requeued_after_sms_114_fix';

function dzn_sms114_clean(string $value): string {
    return substr((string) preg_replace('/[^a-z0-9_]+/i', '_', $value), 0, 64);
}

function dzn_sms114_is_ambiguous_code(string $code): bool {
    $code = strtolower(dzn_sms114_clean($code));
    if ($code === '') return false;
    if (class_exists('\\Delnavazan\\Platform\\Core\\Application\\NotificationHandoffAmbiguity')) {
        return \Delnavazan\Platform\Core\Application\NotificationHandoffAmbiguity::isCode($code);
    }
    return in_array($code, array('handoff_outcome_unknown', 'handoff_unknown', 'sms_outcome_unknown', 'channel_partial_acceptance'), true)
        || str_starts_with($code, 'mobile_unknown')
        || str_starts_with($code, 'mobile_retryable')
        || str_contains($code, 'outcome_unknown')
        || str_contains($code, 'ambiguous')
        || str_contains($code, 'conflicting')
        || str_contains($code, 'unconfirmed');
}

function dzn_sms114_is_exact_student_114(string $code): bool {
    return $code === DZN_SMS114_STUDENT_114_CODE;
}

function dzn_sms114_is_exact_rule_114(string $code): bool {
    return $code === DZN_SMS114_RULE_114_CODE;
}

function dzn_sms114_is_legacy_student_114(string $code): bool {
    return $code === DZN_SMS114_LEGACY_STUDENT_114_CODE;
}

function dzn_sms114_is_legacy_rule_114(string $code): bool {
    return $code === DZN_SMS114_LEGACY_RULE_114_CODE;
}

function dzn_sms114_is_legacy_recovery_marker(string $code): bool {
    return $code === DZN_SMS114_LEGACY_RECOVERY_STATE_CODE;
}

function dzn_sms114_looks_like_114(string $code): bool {
    $code = strtolower(dzn_sms114_clean($code));
    return $code !== '' && preg_match('/parameter_validation.*114\d*|114\d*.*parameter_validation/', $code) === 1;
}

/** Closed public diagnostic vocabulary: raw stored evidence never leaves the database via report output. */
function dzn_sms114_safe_error_label(string $raw): string {
    if ($raw === '') return 'empty_error_code';
    if ($raw === DZN_SMS114_RECOVERY_STATE_CODE) return 'verified_recovery_marker';
    if (dzn_sms114_is_exact_student_114($raw)) return 'verified_student_114_refusal';
    if (dzn_sms114_is_exact_rule_114($raw)) return 'verified_rule_114_refusal';
    if (dzn_sms114_is_legacy_student_114($raw) || dzn_sms114_is_legacy_rule_114($raw)) return 'legacy_114_review';
    if (dzn_sms114_is_legacy_recovery_marker($raw)) return 'legacy_recovery_marker';
    if (dzn_sms114_is_ambiguous_code($raw)) return 'ambiguous_handoff_code';
    if (dzn_sms114_looks_like_114($raw)) return 'lookalike_114_code';
    return 'other_failure_code';
}

function dzn_sms114_safe_error_code(Throwable $error): string {
    $allowed = array(
        'attempt_history_read_failed', 'confirm_token_invalid', 'workflow_attestation_invalid',
        'administrator_principal_required', 'approved_test_destination_unavailable', 'sms_ir_not_verified',
        'fingerprint_invalid', 'database_export_checksum_invalid', 'candidate_scan_failed',
        'candidate_scan_incomplete', 'fingerprint_mismatch', 'recovery_transaction_start_failed',
        'recovery_locked_read_failed', 'audit_persist_failed', 'requeue_update_failed',
        'post_audit_verification_read_failed', 'post_state_verification_failed',
        'post_audit_count_verification_failed', 'post_audit_evidence_verification_failed',
        'recovery_transaction_commit_failed', 'mode_invalid',
    );
    $message = $error->getMessage();
    if (in_array($message, $allowed, true)) return $message;
    if (str_starts_with($message, 'recovery_rolled_back:')) {
        $inner = substr($message, strlen('recovery_rolled_back:'));
        if (in_array($inner, $allowed, true)) return 'recovery_rolled_back:' . $inner;
    }
    return 'recovery_error';
}

function dzn_sms114_safe_reason_label(string $reason): string {
    $reason = strtolower(trim($reason));
    if ($reason === '') return '';
    return in_array($reason, array('acknowledged', 'idempotent', 'provider_failed', 'send_refused', 'unknown_channel'), true)
        ? $reason
        : 'provider_reason_redacted';
}

function dzn_sms114_safe_event_key(string $eventKey): string {
    if ($eventKey === '') return '';
    static $cache = array();
    if (array_key_exists($eventKey, $cache)) return $cache[$eventKey];
    $safe = 'unregistered_event_key';
    if (class_exists('\\Delnavazan\\Platform\\Integrations\\Notifications\\Rules\\NotificationEventRegistry')) {
        try {
            if (\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationEventRegistry::has($eventKey)) $safe = $eventKey;
        } catch (Throwable $error) {
            $safe = 'unregistered_event_key';
        }
    }
    return $cache[$eventKey] = $safe;
}

function dzn_sms114_safe_notification_kind(string $kind): string {
    if ($kind === '') return '';
    $registered = array(
        'confirmed', 'cancelled', 'cancelled_teacher', 'declined', 'rescheduled', 'rescheduled_teacher',
        'requested_teacher', 'requested_student', 'hold_teacher', 'payment_lapsed', 'payment_lapsed_teacher',
        'payment_conflict', 'terminal', 'intro_reminder', 'post_intro_invitation', 'post_intro_reminder',
        'post_intro_activated', 'post_intro_survey', 'term_payment_teacher',
    );
    return in_array($kind, $registered, true) ? $kind : 'unregistered_notification_kind';
}

function dzn_sms114_safe_channels(array $channels): array {
    $registered = array('website', 'email', 'whatsapp', 'sms');
    $out = array();
    foreach ($channels as $channel) {
        $safe = in_array((string) $channel, $registered, true) ? (string) $channel : 'unregistered_channel';
        if (!in_array($safe, $out, true)) $out[] = $safe;
    }
    return $out;
}

/** Positive non-acceptance proof for one finalized prior rule attempt (never a bare/legacy generic error). */
function dzn_sms114_attempt_proves_non_acceptance(string $outcome): bool {
    if ($outcome === '') return false;
    if (dzn_sms114_is_ambiguous_code($outcome)) return false;
    $lower = strtolower($outcome);
    if (str_contains($lower, 'acknowledged') || str_contains($lower, 'accepted')) return false;
    if (in_array($lower, array('wp_mail_failed', 'provider_failed', 'handoff_error', 'unknown', 'channel_failed', 'retry_exhausted', 'retry_window_exhausted', 'send_refused', 'parameter_validation_114', 'parameter_validation'), true)) return false;
    if (str_starts_with($lower, 'handoff_error')) return false;
    // Confirmed refusal tokens must be canonical persisted tokens: only case folding is
    // tolerated, never punctuation rewriting into an allowlisted token.
    if (preg_match('/^refused_[a-z0-9_]+(?::[a-z0-9_]+)?$/', $lower) === 1) return true;
    $confirmed = array(
        'contact_unusable', 'website_unavailable', 'website_render_failed', 'sms_render_failed',
        'sms_copy_unavailable', 'template_not_mapped', 'variable_contract_mismatch', 'unknown_channel',
        'inbox_refused', 'copy_unavailable', 'copy_missing_for_lifecycle_event', 'empty_body',
        'whatsapp_body_too_long', 'sms_exceeds_two_segments', 'website_body_too_long',
    );
    if (in_array($lower, $confirmed, true)) return true;
    foreach (array('required_variable_empty:', 'template_variable_missing:', 'unknown_variable:') as $prefix) {
        if (str_starts_with($lower, $prefix) && preg_match('/^[a-z0-9_]+$/', substr($lower, strlen($prefix))) === 1) return true;
    }
    if (str_starts_with($lower, 'render_failed (')) return true;
    return false;
}

/** Current corrected SMS parameter contract (template shape + validator behaviour) bound into the report. */
function dzn_sms114_parameter_contract(string $eventKey): array {
    $contract = array(
        'template_key' => '',
        'variables' => array(),
        'body_sha256' => '',
        'max_parameter_length' => 0,
        'display_name_shortened' => false,
    );
    if (class_exists('\\Delnavazan\\Platform\\Integrations\\Notifications\\SmsIrTemplateRegistry')) {
        try {
            $key = \Delnavazan\Platform\Integrations\Notifications\SmsIrTemplateRegistry::keyForEvent($eventKey);
            if ($key !== '') {
                $definition = \Delnavazan\Platform\Integrations\Notifications\SmsIrTemplateRegistry::forEvent($eventKey);
                $contract['template_key'] = $key;
                $contract['variables'] = array_values(array_map('strval', (array) ($definition['variables'] ?? array())));
                $contract['body_sha256'] = hash('sha256', (string) ($definition['body'] ?? ''));
            }
        } catch (Throwable $error) {
            // Keep the empty contract so recovery fails closed.
        }
    }
    if (class_exists('\\Delnavazan\\Platform\\Integrations\\Notifications\\SmsParameterValidator')) {
        try {
            $contract['max_parameter_length'] = (int) \Delnavazan\Platform\Integrations\Notifications\SmsParameterValidator::MAX_PARAMETER_LENGTH;
            $sample = str_repeat('ب', 80);
            $shortened = \Delnavazan\Platform\Integrations\Notifications\SmsParameterValidator::displayName($sample);
            $contract['display_name_shortened'] = is_string($shortened) && $shortened !== '' && mb_strlen($shortened, 'UTF-8') <= 25;
        } catch (Throwable $error) {
            $contract['display_name_shortened'] = false;
        }
    }
    $contract['digest'] = hash('sha256', (string) wp_json_encode($contract));
    return $contract;
}

function dzn_sms114_parameter_contract_ready(array $contract): bool {
    return (string) ($contract['template_key'] ?? '') !== ''
        && (int) ($contract['max_parameter_length'] ?? 0) === 25
        && !empty($contract['display_name_shortened'])
        && (string) ($contract['digest'] ?? '') !== '';
}

function dzn_sms114_rule_attempts(int $deliveryId, bool $lock = false): array {
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at FROM {$p}notification_rule_attempts WHERE delivery_id=%d ORDER BY attempt_sequence ASC, channel ASC, id ASC" . ($lock ? ' FOR UPDATE' : ''),
        $deliveryId
    ), ARRAY_A);
    if (!is_array($rows) || (isset($wpdb->last_error) && (string) $wpdb->last_error !== '')) {
        throw new RuntimeException('attempt_history_read_failed');
    }
    return $rows;
}

function dzn_sms114_normalise_attempts(array $rows): array {
    $out = array();
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $out[] = array(
            'id' => (int) ($row['id'] ?? 0),
            'attempt_sequence' => (int) ($row['attempt_sequence'] ?? 0),
            'channel' => strtolower(trim((string) ($row['channel'] ?? ''))),
            'state' => strtolower(trim((string) ($row['state'] ?? ''))),
            'outcome_code' => (string) ($row['outcome_code'] ?? ''),
            'attempted_at' => (string) ($row['attempted_at'] ?? ''),
            'finished_at' => (string) ($row['finished_at'] ?? ''),
        );
    }
    return $out;
}

function dzn_sms114_attempt_history_digest(array $attempts): string {
    return hash('sha256', (string) wp_json_encode($attempts));
}

function dzn_sms114_candidate_queries(string $p): array {
    return array(
        'booking_allocation_notifications' => "SELECT id,state,attempt_count,last_error_code,offer_id AS reference_id,updated_at FROM {$p}booking_allocation_notifications WHERE state IN ('failed','retryable') AND (LEFT(LOWER(COALESCE(last_error_code,'')),4)='sms_' OR LOWER(COALESCE(last_error_code,''))='') ORDER BY id ASC LIMIT 501",
        'booking_request_student_notifications' => "SELECT id,delivery_id,confirmation_id,state,attempt_count,next_attempt_at,lease_token_digest,lease_expires_at,last_error_code,notification_kind,handed_off_at,updated_at FROM {$p}booking_request_student_notifications WHERE state IN ('failed','retryable') AND (LOCATE('114', LOWER(COALESCE(last_error_code,'')))>0 OR LOCATE('parameter', LOWER(COALESCE(last_error_code,'')))>0 OR LEFT(LOWER(COALESCE(last_error_code,'')),15)='requeued_after_' OR LEFT(LOWER(COALESCE(last_error_code,'')),14)='mobile_unknown' OR LOCATE('ambiguous', LOWER(COALESCE(last_error_code,'')))>0 OR LOCATE('conflicting', LOWER(COALESCE(last_error_code,'')))>0 OR LOCATE('outcome_unknown', LOWER(COALESCE(last_error_code,'')))>0 OR LOCATE('unconfirmed', LOWER(COALESCE(last_error_code,'')))>0 OR LOWER(COALESCE(last_error_code,'')) IN ('send_refused','mobile_send_refused')) ORDER BY id ASC LIMIT 501",
        'notification_rule_deliveries' => "SELECT id,uid,rule_id,version_id,event_id,event_key,channels,state,attempt_count,last_error_code,expires_at,next_attempt_at,delivery_version,updated_at FROM {$p}notification_rule_deliveries WHERE state='failed' AND (LOCATE('114', LOWER(COALESCE(last_error_code,'')))>0 OR LOCATE('parameter', LOWER(COALESCE(last_error_code,'')))>0 OR LEFT(LOWER(COALESCE(last_error_code,'')),15)='requeued_after_' OR LOCATE('ambiguous', LOWER(COALESCE(last_error_code,'')))>0 OR LOCATE('conflicting', LOWER(COALESCE(last_error_code,'')))>0 OR LOCATE('outcome_unknown', LOWER(COALESCE(last_error_code,'')))>0 OR LOCATE('unconfirmed', LOWER(COALESCE(last_error_code,'')))>0) ORDER BY id ASC LIMIT 501",
    );
}

function dzn_sms114_row_in_scope(string $table, array $row): bool {
    $error = strtolower((string) ($row['last_error_code'] ?? ''));
    $common = str_contains($error, '114')
        || str_contains($error, 'parameter')
        || str_starts_with($error, 'requeued_after_')
        || str_contains($error, 'ambiguous')
        || str_contains($error, 'conflicting')
        || str_contains($error, 'outcome_unknown')
        || str_contains($error, 'unconfirmed');
    if ($table === 'booking_allocation_notifications') {
        return $error === '' || str_starts_with($error, 'sms_');
    }
    if ($table === 'booking_request_student_notifications') {
        return $common || str_starts_with($error, 'mobile_unknown') || in_array($error, array('send_refused', 'mobile_send_refused'), true);
    }
    if ($table === 'notification_rule_deliveries') {
        return $common;
    }
    return false;
}

function dzn_sms114_classify_rule(array $row, array $attempts, string $now): array {
    $state = (string) ($row['state'] ?? '');
    $rawError = (string) ($row['last_error_code'] ?? '');
    $errorCode = strtolower(dzn_sms114_clean($rawError !== '' ? $rawError : 'unknown'));
    $eventKey = (string) ($row['event_key'] ?? '');
    $attemptCount = (int) ($row['attempt_count'] ?? 0);
    $deliveryVersion = (int) ($row['delivery_version'] ?? 0);
    $expiresAt = trim((string) ($row['expires_at'] ?? ''));
    $expired = $expiresAt !== '' && $expiresAt <= $now;
    $rawChannels = json_decode((string) ($row['channels'] ?? ''), true);
    $channels = is_array($rawChannels)
        ? array_values(array_map(static fn($channel): string => strtolower(dzn_sms114_clean((string) $channel)), array_filter($rawChannels, 'is_string')))
        : array();
    $history = dzn_sms114_normalise_attempts($attempts);
    $historyDigest = dzn_sms114_attempt_history_digest($history);
    $contract = dzn_sms114_parameter_contract($eventKey);
    $relevant = false;
    $reason = 'not_relevant';

    $acceptedHistory = false;
    $ambiguousHistory = false;
    $unfinishedHistory = false;
    $siblingHistory = false;
    $inconsistentHistory = false;
    $priorNonAcceptanceUnproven = false;
    $maxSequence = 0;
    foreach ($history as $attempt) {
        $sequence = (int) $attempt['attempt_sequence'];
        if ($sequence > $maxSequence) $maxSequence = $sequence;
        if ((string) $attempt['channel'] !== 'sms') $siblingHistory = true;
        if ((string) $attempt['state'] === 'acknowledged' || str_contains(strtolower((string) $attempt['outcome_code']), 'acknowledged') || str_contains(strtolower((string) $attempt['outcome_code']), 'accepted')) $acceptedHistory = true;
        if (in_array((string) $attempt['state'], array('handed_off', 'leased', 'expired', 'abandoned'), true) || (string) $attempt['state'] === '' || (string) $attempt['outcome_code'] === '') $unfinishedHistory = true;
        if (dzn_sms114_is_ambiguous_code((string) $attempt['outcome_code'])) $ambiguousHistory = true;
        if ((string) $attempt['state'] !== 'failed' && (string) $attempt['state'] !== 'acknowledged') $unfinishedHistory = true;
        if ((string) $attempt['finished_at'] === '') $unfinishedHistory = true;
    }
    $latestRows = array_values(array_filter($history, static fn(array $attempt): bool => (int) $attempt['attempt_sequence'] === $maxSequence));
    if ($history !== array()) {
        if (count($latestRows) !== 1 || (string) ($latestRows[0]['channel'] ?? '') !== 'sms') $inconsistentHistory = true;
        if ($maxSequence !== $attemptCount || $attemptCount < 1) $inconsistentHistory = true;
        if ((string) ($latestRows[0]['finished_at'] ?? '') === '') $unfinishedHistory = true;
        $bySequence = array();
        foreach ($history as $attempt) {
            $seq = (int) $attempt['attempt_sequence'];
            if ($seq < 1) $inconsistentHistory = true;
            else $bySequence[$seq][] = $attempt;
        }
        if ($maxSequence < 1 || count($history) !== $maxSequence || count($bySequence) !== $maxSequence) $inconsistentHistory = true;
        for ($seq = 1; $seq <= $maxSequence; $seq++) {
            if (!isset($bySequence[$seq]) || count($bySequence[$seq]) !== 1) {
                $inconsistentHistory = true;
                continue;
            }
            if ($seq < $maxSequence) {
                $prior = $bySequence[$seq][0];
                if ((string) $prior['state'] !== 'failed' || (string) $prior['channel'] !== 'sms' || !dzn_sms114_attempt_proves_non_acceptance((string) $prior['outcome_code'])) {
                    $priorNonAcceptanceUnproven = true;
                }
            }
        }
    }
    $latest = $latestRows !== array() ? $latestRows[0] : null;

    if ($state !== 'failed') {
        $reason = 'non_failed_rule_delivery';
    } elseif ($channels !== array('sms')) {
        $reason = $channels === array() ? 'rule_channel_evidence_unusable' : 'multi_channel_rule_delivery_do_not_replay';
    } elseif ($siblingHistory) {
        $reason = 'sibling_channel_evidence_do_not_replay';
    } elseif ($acceptedHistory) {
        $reason = 'acceptance_history_do_not_requeue';
    } elseif ($ambiguousHistory || dzn_sms114_is_ambiguous_code($rawError)) {
        $reason = 'ambiguous_attempt_history_do_not_requeue';
    } elseif ($unfinishedHistory) {
        $reason = 'unfinished_attempt_history_do_not_requeue';
    } elseif ($inconsistentHistory || $history === array() || $latest === null) {
        $reason = 'attempt_history_inconsistent';
    } elseif ($priorNonAcceptanceUnproven) {
        $reason = 'prior_attempt_non_acceptance_unproven';
    } elseif (in_array($eventKey, array('booking.new.teacher', 'attendance.absence_reported.teacher'), true)) {
        $reason = 'excluded_rule_event';
    } elseif ($expired) {
        $reason = 'expired_rule_delivery';
    } elseif (dzn_sms114_is_legacy_recovery_marker($rawError)) {
        $reason = 'legacy_recovery_marker_requires_review';
    } elseif (dzn_sms114_is_legacy_rule_114((string) ($latest['outcome_code'] ?? '')) || dzn_sms114_is_legacy_rule_114($rawError)) {
        $reason = 'legacy_unverified_114_evidence_refused';
    } elseif (!dzn_sms114_is_exact_rule_114((string) ($latest['outcome_code'] ?? '')) || !dzn_sms114_is_exact_rule_114($rawError)) {
        $reason = dzn_sms114_looks_like_114((string) ($latest['outcome_code'] ?? '')) || dzn_sms114_looks_like_114($rawError)
            ? 'lookalike_114_evidence_refused'
            : 'insufficient_114_refusal_evidence';
    } elseif (!dzn_sms114_parameter_contract_ready($contract)) {
        $reason = 'parameter_correction_not_deployed_or_template_unmapped';
    } else {
        $relevant = true;
        $reason = $expiresAt === '' ? 'open_operational_rule_delivery' : 'expiry_open_operational_rule_delivery';
    }

    $evidence = array(
        'table' => 'notification_rule_deliveries',
        'id' => (int) ($row['id'] ?? 0),
        'state' => $state,
        'attempt_count' => $attemptCount,
        'delivery_version' => $deliveryVersion,
        'error_code' => $errorCode,
        'raw_error_code' => $rawError,
        'event_key' => $eventKey,
        'channels' => $channels,
        'expires_at' => $expiresAt,
        'next_attempt_at' => (string) ($row['next_attempt_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'attempt_history_digest' => $historyDigest,
        'latest_attempt' => $latest,
        'parameter_contract_digest' => (string) $contract['digest'],
    );
    $evidenceDigest = hash('sha256', (string) wp_json_encode($evidence));
    return array(
        'relevant' => $relevant,
        'decision' => $reason,
        'evidence_digest' => $evidenceDigest,
        'channel' => 'sms',
        'attempt_history_digest' => $historyDigest,
        'attempt_count' => count($history),
        'attempt_identity' => $latest !== null ? array(
            'attempt_id' => (int) $latest['id'],
            'attempt_sequence' => (int) $latest['attempt_sequence'],
            'channel' => (string) $latest['channel'] === 'sms' ? 'sms' : 'other_channel',
            'outcome_digest' => hash('sha256', (string) $latest['outcome_code']),
        ) : null,
        'channels' => dzn_sms114_safe_channels($channels),
        'parameter_contract' => $contract,
    );
}

function dzn_sms114_classify_student(array $row): array {
    $state = (string) ($row['state'] ?? '');
    $kind = (string) ($row['notification_kind'] ?? '');
    $rawError = (string) ($row['last_error_code'] ?? '');
    $errorCode = strtolower(dzn_sms114_clean($rawError !== '' ? $rawError : 'unknown'));
    $attemptCount = (int) ($row['attempt_count'] ?? 0);
    $ambiguous = dzn_sms114_is_ambiguous_code($rawError);
    $contract = dzn_sms114_parameter_contract('post_intro.term_payment.teacher');
    $relevant = false;
    $reason = 'not_relevant';
    if ($ambiguous) {
        $reason = 'ambiguous_handoff_do_not_requeue';
    } elseif (dzn_sms114_is_legacy_recovery_marker($rawError)) {
        $reason = 'legacy_recovery_marker_requires_review';
    } elseif ($kind !== 'term_payment_teacher') {
        $reason = 'historical_or_obsolete_booking_notification_do_not_resend';
    } elseif ($state !== 'failed') {
        $reason = 'non_failed_student_notification';
    } elseif ((string) ($row['next_attempt_at'] ?? '') !== '' || (string) ($row['lease_token_digest'] ?? '') !== '' || (string) ($row['lease_expires_at'] ?? '') !== '') {
        $reason = 'nonterminal_student_notification_state';
    } elseif ($attemptCount < 1) {
        $reason = 'missing_attempt_identity';
    } elseif ((string) ($row['handed_off_at'] ?? '') !== '') {
        $reason = 'handed_off_evidence_present_do_not_requeue';
    } elseif (dzn_sms114_is_legacy_student_114($rawError)) {
        $reason = 'legacy_unverified_114_evidence_refused';
    } elseif (!dzn_sms114_is_exact_student_114($rawError)) {
        $reason = dzn_sms114_looks_like_114($rawError) ? 'lookalike_114_evidence_refused' : 'insufficient_114_refusal_evidence';
    } elseif (!dzn_sms114_parameter_contract_ready($contract)) {
        $reason = 'parameter_correction_not_deployed';
    } else {
        $relevant = true;
        $reason = 'operational_term_payment_notice';
    }
    $evidence = array(
        'table' => 'booking_request_student_notifications',
        'id' => (int) ($row['id'] ?? 0),
        'delivery_id' => (int) ($row['delivery_id'] ?? 0),
        'confirmation_id' => (int) ($row['confirmation_id'] ?? 0),
        'state' => $state,
        'attempt_count' => $attemptCount,
        'error_code' => $errorCode,
        'raw_error_code' => $rawError,
        'notification_kind' => $kind,
        'next_attempt_at' => (string) ($row['next_attempt_at'] ?? ''),
        'lease_token_digest' => (string) ($row['lease_token_digest'] ?? ''),
        'lease_expires_at' => (string) ($row['lease_expires_at'] ?? ''),
        'handed_off_at' => (string) ($row['handed_off_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'parameter_contract_digest' => (string) $contract['digest'],
    );
    $evidenceDigest = hash('sha256', (string) wp_json_encode($evidence));
    return array(
        'relevant' => $relevant,
        'decision' => $reason,
        'evidence_digest' => $evidenceDigest,
        'channel' => 'sms',
        'attempt_identity' => array(
            'attempt_count' => $attemptCount,
            'notification_kind' => dzn_sms114_safe_notification_kind($kind),
            'stored_error_digest' => hash('sha256', $rawError),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ),
        'parameter_contract' => $contract,
    );
}

function dzn_sms114_report(): array {
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $now = gmdate('Y-m-d H:i:s');
    $queries = dzn_sms114_candidate_queries($p);
    $scan = array(
        'scope' => 'sms114_candidate_scan_v3',
        'limit_per_table' => 500,
        'tables' => array_keys($queries),
        'complete' => true,
        'truncated_tables' => array(),
        'read_errors' => array(),
    );
    $candidates = array();
    foreach ($queries as $table => $sql) {
        $rows = null;
        try {
            $rows = $wpdb->get_results($sql, ARRAY_A);
        } catch (Throwable $error) {
            $rows = null;
        }
        if (!is_array($rows) || (isset($wpdb->last_error) && (string) $wpdb->last_error !== '')) {
            $scan['read_errors'][$table] = 'candidate_read_failed';
            continue;
        }
        // A full sentinel page (501 rows) proves SQL scope may have truncated before PHP
        // filtering; never rely on post-filter counts alone to establish completeness.
        if (count($rows) > 500) {
            $scan['truncated_tables'][$table] = true;
            $rows = array_slice($rows, 0, 500);
        }
        $scoped = array();
        foreach ($rows as $row) {
            if (is_array($row) && dzn_sms114_row_in_scope($table, $row)) $scoped[] = $row;
        }
        if (count($scoped) > 500) {
            $scan['truncated_tables'][$table] = true;
            $scoped = array_slice($scoped, 0, 500);
        }
        foreach ($scoped as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) continue;
            if ($table === 'booking_allocation_notifications') {
                $rawError = (string) ($row['last_error_code'] ?? '');
                $candidates[] = array(
                    'table' => $table,
                    'id' => $id,
                    'state' => (string) ($row['state'] ?? ''),
                    'attempt_count' => (int) ($row['attempt_count'] ?? 0),
                    'error_label' => dzn_sms114_safe_error_label($rawError),
                    'notification_kind' => '',
                    'relevant' => false,
                    'decision' => 'booking_request_obsolete_do_not_resend',
                );
                continue;
            }
            if ($table === 'booking_request_student_notifications') {
                $classification = dzn_sms114_classify_student($row);
                $candidates[] = array(
                    'table' => $table,
                    'id' => $id,
                    'state' => (string) ($row['state'] ?? ''),
                    'attempt_count' => (int) ($row['attempt_count'] ?? 0),
                    'error_label' => dzn_sms114_safe_error_label((string) ($row['last_error_code'] ?? '')),
                    'notification_kind' => dzn_sms114_safe_notification_kind((string) ($row['notification_kind'] ?? '')),
                    'relevant' => $classification['relevant'],
                    'decision' => $classification['decision'],
                    'evidence_digest' => $classification['evidence_digest'],
                    'channel' => 'sms',
                    'attempt_identity' => $classification['attempt_identity'],
                    'parameter_contract' => $classification['parameter_contract'],
                );
                continue;
            }
            try {
                $attempts = dzn_sms114_rule_attempts($id, false);
            } catch (Throwable $error) {
                $scan['read_errors']['notification_rule_attempts:' . $id] = 'attempt_history_read_failed';
                continue;
            }
            $classification = dzn_sms114_classify_rule($row, $attempts, $now);
            $safeEventKey = dzn_sms114_safe_event_key((string) ($row['event_key'] ?? ''));
            $candidates[] = array(
                'table' => $table,
                'id' => $id,
                'state' => (string) ($row['state'] ?? ''),
                'attempt_count' => (int) ($row['attempt_count'] ?? 0),
                'delivery_version' => (int) ($row['delivery_version'] ?? 0),
                'error_label' => dzn_sms114_safe_error_label((string) ($row['last_error_code'] ?? '')),
                'notification_kind' => $safeEventKey,
                'event_key' => $safeEventKey,
                'channels' => $classification['channels'],
                'expires_at' => trim((string) ($row['expires_at'] ?? '')),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
                'relevant' => $classification['relevant'],
                'decision' => $classification['decision'],
                'evidence_digest' => $classification['evidence_digest'],
                'channel' => 'sms',
                'attempt_count_observed' => (int) ($classification['attempt_count'] ?? 0),
                'attempt_history_digest' => $classification['attempt_history_digest'],
                'attempt_identity' => $classification['attempt_identity'],
                'parameter_contract' => $classification['parameter_contract'],
            );
        }
    }
    $scan['complete'] = $scan['truncated_tables'] === array() && $scan['read_errors'] === array();
    usort($candidates, static fn(array $a, array $b): int => array($a['table'], $a['id']) <=> array($b['table'], $b['id']));
    $fingerprint = hash('sha256', (string) wp_json_encode(array('scope' => $scan, 'candidates' => $candidates)));
    $ok = $scan['complete'];
    $error = '';
    if ($scan['read_errors'] !== array()) $error = 'candidate_scan_failed';
    elseif ($scan['truncated_tables'] !== array()) $error = 'candidate_scan_incomplete';
    return array(
        'ok' => $ok,
        'mode' => 'report',
        'mutation_performed' => false,
        'error' => $error,
        'scan' => $scan,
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
            'permanent_failure' => dzn_sms114_safe_reason_label((string) ($result['permanent_failure'] ?? '')),
            'permanent_failure_digest' => ($raw = strtolower(trim((string) ($result['permanent_failure'] ?? '')))) === '' ? '' : hash('sha256', $raw),
            'reason' => dzn_sms114_safe_reason_label((string) ($result['reason'] ?? '')),
            'reason_digest' => ($reasonRaw = strtolower(trim((string) ($result['reason'] ?? '')))) === '' ? '' : hash('sha256', $reasonRaw),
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
    if (($report['ok'] ?? false) !== true || ($report['scan']['complete'] ?? false) !== true) {
        throw new RuntimeException((string) ($report['error'] ?? '') !== '' ? (string) $report['error'] : 'candidate_scan_incomplete');
    }
    if (!hash_equals((string) $report['fingerprint'], $fingerprint)) throw new RuntimeException('fingerprint_mismatch');
    global $wpdb;
    $p = $wpdb->prefix . 'dzn_';
    $requeued = array();
    $skipped = array();
    $actor = get_current_user_id();
    if ($wpdb->query('START TRANSACTION') === false) throw new RuntimeException('recovery_transaction_start_failed');
    try {
        foreach ((array) $report['sms_provider_error_114_candidates'] as $candidate) {
            $table = (string) ($candidate['table'] ?? '');
            $id = (int) ($candidate['id'] ?? 0);
            if (empty($candidate['relevant'])) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => (string) ($candidate['decision'] ?? 'not_relevant'));
                continue;
            }
            if (!in_array($table, array('booking_request_student_notifications', 'notification_rule_deliveries'), true)) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'unsupported_recovery_table');
                continue;
            }
            $auditKey = hash('sha256', 'sms114-recovery:v2:' . $table . ':' . $id . ':' . (string) ($candidate['evidence_digest'] ?? '') . ':' . $fingerprint . ':' . $backupChecksum);
            $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}platform_audit_events WHERE idempotency_key=%s LIMIT 1", $auditKey));
            if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') throw new RuntimeException('recovery_locked_read_failed');
            if ($existing) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'already_requeued_duplicate_prevented');
                continue;
            }
            if ($table === 'booking_request_student_notifications') {
                $current = $wpdb->get_row($wpdb->prepare(
                    "SELECT id,delivery_id,confirmation_id,state,attempt_count,next_attempt_at,lease_token_digest,lease_expires_at,last_error_code,notification_kind,handed_off_at,updated_at FROM {$p}booking_request_student_notifications WHERE id=%d FOR UPDATE",
                    $id
                ), ARRAY_A);
                if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') throw new RuntimeException('recovery_locked_read_failed');
                if (!is_array($current)) {
                    $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'candidate_missing');
                    continue;
                }
                if (dzn_sms114_is_ambiguous_code((string) ($current['last_error_code'] ?? ''))) {
                    $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'ambiguous_handoff_blocked');
                    continue;
                }
                $currentClassification = dzn_sms114_classify_student($current);
                if (!$currentClassification['relevant']) {
                    $skipped[] = array('table' => $table, 'id' => $id, 'decision' => (string) $currentClassification['decision']);
                    continue;
                }
                if (!hash_equals((string) ($candidate['evidence_digest'] ?? ''), (string) $currentClassification['evidence_digest'])) {
                    $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'evidence_changed_since_report');
                    continue;
                }
                $now = gmdate('Y-m-d H:i:s');
                $previousError = DZN_SMS114_STUDENT_114_CODE;
                $attemptIdentity = (string) ($candidate['attempt_identity']['attempt_count'] ?? '') . ':' . (string) ($candidate['attempt_identity']['updated_at'] ?? '');
                $safeDetail = 'table=' . $table . ';channel=sms;previous_state=' . (string) $current['state']
                    . ';previous_error=' . $previousError . ';attempt=' . $attemptIdentity
                    . ';parameter_contract=' . (string) ($candidate['parameter_contract']['digest'] ?? '')
                    . ';incident=sms_provider_error_114;backup_sha256=' . $backupChecksum;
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
                $updated = $wpdb->update(
                    $p . 'booking_request_student_notifications',
                    array(
                        'state' => 'retryable', 'next_attempt_at' => $now,
                        'last_error_code' => DZN_SMS114_RECOVERY_STATE_CODE,
                        'lease_token_digest' => null, 'lease_expires_at' => null, 'updated_at' => $now,
                    ),
                    array('id' => $id, 'state' => 'failed', 'attempt_count' => (int) $current['attempt_count'], 'last_error_code' => (string) $current['last_error_code'])
                );
                if ($updated !== 1) throw new RuntimeException('requeue_update_failed');
                $requeued[] = array('table' => $table, 'id' => $id, 'audit_id' => $auditId, 'previous_error' => $previousError, 'audit_key' => $auditKey, 'attempt_identity' => $attemptIdentity, 'expected_detail' => $safeDetail);
                continue;
            }
            // Rule delivery recovery only permits a single-channel SMS delivery with complete,
            // non-ambiguous attempt history; an entire multi-channel rule is never replayed.
            $current = $wpdb->get_row($wpdb->prepare(
                "SELECT id,uid,rule_id,version_id,event_id,event_key,channels,state,attempt_count,last_error_code,expires_at,next_attempt_at,delivery_version,updated_at FROM {$p}notification_rule_deliveries WHERE id=%d FOR UPDATE",
                $id
            ), ARRAY_A);
            if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') throw new RuntimeException('recovery_locked_read_failed');
            if (!is_array($current)) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'candidate_missing');
                continue;
            }
            $currentError = (string) ($current['last_error_code'] ?? '');
            if (dzn_sms114_is_ambiguous_code($currentError)) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'ambiguous_handoff_blocked');
                continue;
            }
            $currentAttempts = dzn_sms114_rule_attempts($id, true);
            $now = gmdate('Y-m-d H:i:s');
            $currentExpires = trim((string) ($current['expires_at'] ?? ''));
            if ($currentExpires !== '' && $currentExpires <= $now) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'expired_since_report');
                continue;
            }
            $currentClassification = dzn_sms114_classify_rule($current, $currentAttempts, $now);
            $mappedDecision = match ((string) $currentClassification['decision']) {
                'ambiguous_attempt_history_do_not_requeue', 'unfinished_attempt_history_do_not_requeue' => 'ambiguous_handoff_blocked',
                'acceptance_history_do_not_requeue' => 'newer_acceptance_blocked',
                'multi_channel_rule_delivery_do_not_replay', 'sibling_channel_evidence_do_not_replay' => 'multi_channel_rule_delivery_blocked',
                'expired_rule_delivery' => 'expired_since_report',
                default => (string) $currentClassification['decision'],
            };
            if (!$currentClassification['relevant']) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => $mappedDecision);
                continue;
            }
            if (!hash_equals((string) ($candidate['evidence_digest'] ?? ''), (string) $currentClassification['evidence_digest'])) {
                $skipped[] = array('table' => $table, 'id' => $id, 'decision' => 'evidence_changed_since_report');
                continue;
            }
            $previousErrorLower = DZN_SMS114_RULE_114_CODE;
            $attemptIdentity = (string) ($currentClassification['attempt_identity']['attempt_id'] ?? 0) . ':' . (string) ($currentClassification['attempt_identity']['attempt_sequence'] ?? 0);
            $safeDetail = 'table=' . $table . ';channel=sms;previous_state=' . (string) $current['state']
                . ';previous_error=' . $previousErrorLower . ';attempt=' . $attemptIdentity
                . ';parameter_contract=' . (string) ($currentClassification['parameter_contract']['digest'] ?? '')
                . ';incident=sms_provider_error_114;backup_sha256=' . $backupChecksum;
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
            $updated = $wpdb->update(
                $p . 'notification_rule_deliveries',
                array(
                    'state' => 'queued', 'next_attempt_at' => $now, 'scheduled_for' => $now,
                    'last_error_code' => DZN_SMS114_RECOVERY_STATE_CODE,
                    'delivery_version' => (int) $current['delivery_version'] + 1,
                    'updated_at' => $now,
                ),
                array('id' => $id, 'state' => 'failed', 'delivery_version' => (int) $current['delivery_version'], 'attempt_count' => (int) $current['attempt_count'], 'last_error_code' => $currentError)
            );
            if ($updated !== 1) throw new RuntimeException('requeue_update_failed');
            $requeued[] = array('table' => $table, 'id' => $id, 'audit_id' => $auditId, 'previous_error' => $previousErrorLower, 'audit_key' => $auditKey, 'attempt_identity' => $attemptIdentity, 'expected_detail' => $safeDetail);
        }
        $duplicatePrevented = false;
        $failurePreserved = false;
        if ($requeued !== array()) {
            foreach ($requeued as $row) {
                $table = (string) $row['table'];
                $physical = $p . $table;
                $id = (int) $row['id'];
                $expectedState = $table === 'booking_request_student_notifications' ? 'retryable' : 'queued';
                $state = $wpdb->get_var($wpdb->prepare("SELECT state FROM {$physical} WHERE id=%d LIMIT 1", $id));
                if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') throw new RuntimeException('post_audit_verification_read_failed');
                if ((string) $state !== $expectedState) throw new RuntimeException('post_state_verification_failed');
                $auditCount = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE idempotency_key=%s AND event_type='sms_provider_error_114.recovery_requeued' LIMIT 1", (string) $row['audit_key']));
                if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') throw new RuntimeException('post_audit_verification_read_failed');
                if ((string) $auditCount !== '1') throw new RuntimeException('post_audit_count_verification_failed');
                $auditRowId = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}platform_audit_events WHERE idempotency_key=%s LIMIT 1", (string) $row['audit_key']));
                if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') throw new RuntimeException('post_audit_verification_read_failed');
                if ((string) $auditRowId !== (string) $row['audit_id']) throw new RuntimeException('post_audit_evidence_verification_failed');
                $detail = $wpdb->get_var($wpdb->prepare("SELECT safe_detail FROM {$p}platform_audit_events WHERE idempotency_key=%s LIMIT 1", (string) $row['audit_key']));
                if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') throw new RuntimeException('post_audit_verification_read_failed');
                if (!is_string($detail) || !hash_equals((string) $row['expected_detail'], $detail)) throw new RuntimeException('post_audit_evidence_verification_failed');
            }
            $duplicatePrevented = true;
            $failurePreserved = true;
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
        'requeued' => array_map(static fn(array $row): array => array(
            'table' => $row['table'], 'id' => $row['id'], 'audit_id' => $row['audit_id'],
            'previous_error' => $row['previous_error'], 'attempt_identity' => $row['attempt_identity'],
        ), $requeued),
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
        $output = array('ok' => false, 'mode' => $mode, 'mutation_performed' => false, 'error' => dzn_sms114_safe_error_code($error));
        echo wp_json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
        exit(1);
    }
    echo wp_json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}
