<?php
/**
 * Disposable runtime fixture/helper for the read-only production release diagnostic.
 *
 * Synthetic local data only. The fixture setup and snapshot/assertion helpers run with
 * --skip-plugins --skip-themes so the stale-schema fixture never triggers plugin bootstrap repair
 * paths; the diagnostic itself is executed separately by the runner script under the same flags.
 */
if (getenv('DZN_RELEASE_DIAGNOSTIC_RUNTIME') === false
    || !defined('WP_CLI') || !WP_CLI
    || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Release diagnostic runtime refused.\n");
    exit(1);
}

global $wpdb;
$mode = (string) getenv('DZN_RELEASE_DIAGNOSTIC_RUNTIME');
$p = $wpdb->prefix . 'dzn_';

function dzn_release_diagnostic_runtime_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('Release diagnostic runtime failed: ' . $message);
}

$snapshot = static function () use ($wpdb): array {
    $tables = $wpdb->get_col('SHOW TABLES');
    sort($tables);
    $result = array();
    foreach ((array) $tables as $table) {
        $quoted = str_replace('`', '``', (string) $table);
        $row = $wpdb->get_row("CHECKSUM TABLE `{$quoted}`", ARRAY_A);
        $result[(string) $table] = is_array($row) ? ($row['Checksum'] ?? null) : null;
    }
    return $result;
};
$saltOptions = array(
    'auth_key','auth_salt','secure_auth_key','secure_auth_salt',
    'logged_in_key','logged_in_salt','nonce_key','nonce_salt','secret_key','secret_salt',
);

if ($mode === 'setup') {
    // Stale schema plus a partial completed-migration marker: if delnavazan-platform.php were
    // loaded, plugins_loaded would call Migrator::maybe_upgrade() and mutate the schema/options.
    update_option('dzn_platform_schema_version', '58', false);
    update_option('dzn_platform_completed_migrations', array('052_payment_plan_choice'), false);
    update_option('dzn_financial_reconciliation_cursors', array(), false);
    $inserted = $wpdb->query($wpdb->prepare(
        "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",
        'dzn_platform_migration_lock',
        ''
    ));
    dzn_release_diagnostic_runtime_assert($inserted !== false, 'could not seed empty migration lock option row');
    delete_option('dzn_provider_evidence_system_user_id');
    delete_option('dzn_attendance_settlement_system_user_id');
    echo json_encode(array('setup' => true, 'schema' => (string) get_option('dzn_platform_schema_version'))), "\n";
} elseif ($mode === 'backup_recovery_fixture') {
    update_option('updraftplus', array(
        'updraft_service' => array('googledrive'),
        'updraft_interval' => 'weekly',
        'updraft_interval_database' => 'daily',
        'updraft_retain' => '2',
        'updraft_retain_db' => '4',
        'updraft_include_plugins' => '1',
        'updraft_include_themes' => '1',
        'updraft_include_uploads' => '1',
        'updraft_include_others' => '1',
        'updraft_include_wpcore' => '0',
        'updraft_include_muplugins' => '1',
        'updraft_encryptionphrase' => 'runtime-secret-updraft-passphrase',
        'updraft_gdrive_folder' => 'runtime-secret-gdrive-folder',
        'updraft_gdrive_token' => 'runtime-secret-gdrive-token',
    ), false);
    update_option('updraft_backup_history', array(
        '1790000000' => array(
            'service' => array('googledrive'),
            'status' => 'finished',
            'db' => '1',
            'files' => '1',
            'db_size' => 4321,
            'files_size' => 8765,
            'nonce' => 'runtime-secret-history-nonce',
        ),
    ), false);
    update_option('updraftplus-addons_options', array(
        'email' => 'runtime-secret-licence@example.invalid',
        'updraft_licence' => 'runtime-secret-licence-key',
        'status' => 'active',
        'expires' => 1893456000,
    ), false);
    update_option('updraft_last_backup', 'runtime-secret-last-backup-value', false);
    echo json_encode(array('backup_recovery_fixture' => true)), "\n";
} elseif ($mode === 'bcp_fixture') {
    update_option('dzn_bcp_001_suspension', array(
        'version' => 1,
        'suspensions' => array(
            array(
                'id' => 'BCP-20270102T120000Z-abcdef12',
                'started_at_utc' => '2027-01-02 12:00:00',
                'started_by' => 1,
                'start_note' => 'Synthetic release diagnostic continuity fixture',
                'reopened_at_utc' => null,
                'reopened_by' => null,
                'reopen_note' => '',
                'grace_days' => 7,
                'grace_until_utc' => null,
                'exemptions' => array(),
            ),
        ),
    ), false);
    $auditInserted = $wpdb->insert($p . 'platform_audit_events', array(
        'aggregate_type' => 'bcp_suspension',
        'aggregate_id' => 0,
        'event_type' => 'bcp_suspension.started',
        'actor_type' => 'administrator',
        'actor_id' => 1,
        'reason_code' => 'bcp_suspension_started',
        'safe_detail' => json_encode(array('suspension_id' => 'BCP-20270102T120000Z-abcdef12', 'started_at_utc' => '2027-01-02 12:00:00', 'note' => 'Synthetic release diagnostic continuity fixture')),
        'idempotency_key' => hash('sha256', 'release-diagnostic-bcp:' . bin2hex(random_bytes(16))),
        'occurred_at' => '2027-01-02 12:00:00',
    ));
    dzn_release_diagnostic_runtime_assert($auditInserted !== false, 'bcp fixture audit insert failed: ' . $wpdb->last_error);
    foreach (array(
        array('booking_request_id' => 900001, 'confirmation_id' => 900002, 'source' => 'automatic_completion', 'recorded_at' => '2027-01-01 12:00:00'),
        array('booking_request_id' => 900003, 'confirmation_id' => 900004, 'source' => 'teacher_portal', 'recorded_at' => '2027-01-01 13:00:00'),
    ) as $outcomeRow) {
        $outcomeInserted = $wpdb->insert($p . 'booking_request_intro_outcomes', array(
            'uid' => strtoupper(substr(str_replace('-', '', wp_generate_uuid4()), 0, 26)),
            'booking_request_id' => $outcomeRow['booking_request_id'],
            'confirmation_id' => $outcomeRow['confirmation_id'],
            'teacher_id' => 15,
            'student_id' => 35,
            'outcome' => 'delivered',
            'note' => 'Synthetic release diagnostic intro outcome fixture',
            'occurred_at' => $outcomeRow['recorded_at'],
            'source' => $outcomeRow['source'],
            'recorded_by' => 1,
            'recorded_at' => $outcomeRow['recorded_at'],
            'created_at' => $outcomeRow['recorded_at'],
        ));
        dzn_release_diagnostic_runtime_assert($outcomeInserted !== false, 'bcp fixture intro outcome insert failed: ' . $wpdb->last_error);
    }
    echo json_encode(array('bcp_fixture' => true, 'exposure_start_utc' => '2027-01-01 00:00:00', 'activation_started_at_utc' => '2027-01-02 12:00:00')), "\n";
} elseif ($mode === 'bcp_cleanup') {
    delete_option('dzn_bcp_001_suspension');
    $wpdb->query("DELETE FROM {$p}booking_request_intro_outcomes WHERE booking_request_id IN (900001,900003)");
    echo json_encode(array('bcp_cleanup' => true)), "\n";
} elseif ($mode === 'provision_actors') {
    require_once dirname(__DIR__) . '/src/Core/Application/ProviderEvidenceSystemActor.php';
    require_once dirname(__DIR__) . '/src/Core/Application/CanonicalAttendanceSettlementSystemActor.php';
    wp_set_current_user(1);
    $providerId = \Delnavazan\Platform\Core\Application\ProviderEvidenceSystemActor::provision();
    $settlementId = \Delnavazan\Platform\Core\Application\CanonicalAttendanceSettlementSystemActor::provision();
    dzn_release_diagnostic_runtime_assert($providerId > 0 && $settlementId > 0, 'actor provisioning failed');
    echo json_encode(array('provider_actor_id' => $providerId, 'settlement_actor_id' => $settlementId)), "\n";
} elseif ($mode === 'tamper_settlement_actor') {
    $settlementId = (int) get_option('dzn_attendance_settlement_system_user_id', 0);
    dzn_release_diagnostic_runtime_assert($settlementId > 0, 'settlement actor must exist before tamper');
    update_user_meta($settlementId, 'dzn_attendance_settlement_system_actor', '0');
    if (function_exists('clean_user_cache')) clean_user_cache($settlementId);
    echo json_encode(array('tampered_user_id' => $settlementId)), "\n";
} elseif ($mode === 'break_reads') {
    $renames = array(
        $p . 'commercial_payment_evidence' => $p . 'commercial_payment_evidence_hidden',
        $p . 'commercial_exceptions' => $p . 'commercial_exceptions_hidden',
        $p . 'finance_exceptions' => $p . 'finance_exceptions_hidden',
        $p . 'commercial_commands' => $p . 'commercial_commands_hidden',
        $p . 'canonical_attendance_cases' => $p . 'canonical_attendance_cases_hidden',
        $p . 'teacher_principal_links' => $p . 'teacher_principal_links_hidden',
        $p . 'teacher_availability_rules' => $p . 'teacher_availability_rules_hidden',
    );
    $broken = array();
    foreach ($renames as $from => $to) {
        $existsFrom = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $from));
        if ((string) $existsFrom !== $from) continue;
        $existsTo = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $to));
        dzn_release_diagnostic_runtime_assert((string) $existsTo !== $to, 'hidden table already exists: ' . $to);
        $renamed = $wpdb->query("RENAME TABLE `{$from}` TO `{$to}`");
        dzn_release_diagnostic_runtime_assert($renamed !== false, 'could not hide table: ' . $from);
        $broken[] = $from;
    }
    dzn_release_diagnostic_runtime_assert(count($broken) === count($renames), 'all expected tables must be hidden');
    echo json_encode(array('broken_tables' => $broken)), "\n";
} elseif ($mode === 'hide_review_table' || $mode === 'restore_review_table') {
    $allowed = array(
        'canonical_attendance_evidence' => 'canonical_attendance_evidence_hidden',
        'canonical_attendance_decisions' => 'canonical_attendance_decisions_hidden',
        'canonical_attendance_case_anomalies' => 'canonical_attendance_case_anomalies_hidden',
    );
    $table = (string) getenv('DZN_RELEASE_DIAGNOSTIC_REVIEW_TABLE');
    dzn_release_diagnostic_runtime_assert(isset($allowed[$table]), 'review dependency table is not allowlisted: ' . $table);
    $live = $p . $table;
    $hidden = $p . $allowed[$table];
    if ($mode === 'hide_review_table') {
        dzn_release_diagnostic_runtime_assert((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $live)) === $live, 'review dependency table missing: ' . $table);
        dzn_release_diagnostic_runtime_assert((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $hidden)) !== $hidden, 'hidden review dependency table already exists: ' . $table);
        dzn_release_diagnostic_runtime_assert($wpdb->query("RENAME TABLE `{$live}` TO `{$hidden}`") !== false, 'could not hide review dependency table: ' . $table);
    } else {
        dzn_release_diagnostic_runtime_assert((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $hidden)) === $hidden, 'hidden review dependency table missing: ' . $table);
        dzn_release_diagnostic_runtime_assert((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $live)) !== $live, 'live review dependency table already present: ' . $table);
        dzn_release_diagnostic_runtime_assert($wpdb->query("RENAME TABLE `{$hidden}` TO `{$live}`") !== false, 'could not restore review dependency table: ' . $table);
    }
    echo json_encode(array('review_table' => $table, 'hidden' => $mode === 'hide_review_table')), "\n";
} elseif ($mode === 'hardening_fixture') {
    $now = gmdate('Y-m-d H:i:s');
    $uid = static function (string $prefix): string {
        return substr($prefix . bin2hex(random_bytes(16)), 0, 26);
    };
    $cipher = static function (string $character): string {
        return 'v1:' . base64_encode(str_repeat($character, 64));
    };
    update_option('dzn_platform_schema_version', '66-malformed<script>alert(1)</script>', false);
    update_option('dzn_integration_settings_v1', array(
        'google' => array(
            'client_id' => 'runtime-google-client-identifier',
            'client_secret' => $cipher('g'),
        ),
        'sms_ir' => array(
            'api_key' => $cipher('s'),
            'sender_id' => 'runtime-sms-sender',
            'endpoint' => 'https://sms.example.invalid',
        ),
        'whatsapp' => array(
            'phone_number_id' => 'runtime-whatsapp-phone',
            'access_token' => $cipher('w'),
            'app_secret' => $cipher('a'),
            'verify_token' => $cipher('v'),
            'graph_api_version' => 'v23.0',
        ),
    ), false);
    update_option('dzn_integration_test_sms_ir', array('state' => 'success'), false);
    dzn_release_diagnostic_runtime_assert(is_array(get_option('dzn_integration_settings_v1', null)), 'integration settings fixture missing');

    $commandInserted = $wpdb->insert($p . 'commercial_commands', array(
        'uid' => $uid('RDC'),
        'command_domain' => 'commercial_v1',
        'operation' => 'reconcile_financial_evidence',
        'command_key_digest' => hash('sha256', 'release-diagnostic-deferred-key'),
        'command_payload_digest' => hash('sha256', 'release-diagnostic-deferred-payload'),
        'result_state' => 'deferred',
        'result_id' => null,
        'created_at' => $now,
        'created_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($commandInserted !== false, 'deferred command fixture failed');

    $missingUserId = 999999;
    $teacherInserted = $wpdb->insert($p . 'teachers', array(
        'uid' => $uid('RDT'),
        'status' => 'active',
        'display_name' => 'Synthetic Release Diagnostic Teacher',
        'timezone' => 'UTC',
        'wordpress_user_id' => $missingUserId,
        'created_at' => $now,
        'updated_at' => $now,
        'created_by' => 1,
        'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($teacherInserted !== false, 'teacher fixture failed');
    $teacherId = (int) $wpdb->insert_id;
    $onboardingInserted = $wpdb->insert($p . 'teacher_onboarding_states', array(
        'teacher_id' => $teacherId,
        'state' => 'active',
        'readiness_state' => 'ready',
        'profile_state' => 'complete',
        'availability_state' => 'complete',
        'agreement_state' => 'not_required',
        'version' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ));
    dzn_release_diagnostic_runtime_assert($onboardingInserted !== false, 'onboarding fixture failed');
    $linkInserted = $wpdb->insert($p . 'teacher_principal_links', array(
        'teacher_id' => $teacherId,
        'wordpress_user_id' => $missingUserId,
        'status' => 'active',
        'linked_at' => $now,
        'linked_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($linkInserted !== false, 'principal link fixture failed');
    $profileInserted = $wpdb->insert($p . 'teacher_availability_profiles', array(
        'teacher_id' => $teacherId,
        'timezone' => 'UTC',
        'status' => 'active',
        'version' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ));
    dzn_release_diagnostic_runtime_assert($profileInserted !== false, 'availability profile fixture failed');
    $profileId = (int) $wpdb->insert_id;
    $ruleInserted = $wpdb->insert($p . 'teacher_availability_rules', array(
        'profile_id' => $profileId,
        'teacher_id' => $teacherId,
        'weekday' => 1,
        'local_start_time' => '00:00:00',
        'local_end_time' => '23:59:59',
        'state' => 'requestable',
        'timezone' => 'UTC',
        'status' => 'active',
        'version' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ));
    dzn_release_diagnostic_runtime_assert($ruleInserted !== false, 'availability rule fixture failed');

    $startsAt = gmdate('Y-m-d H:i:s', time() + 3600);
    $endsAt = gmdate('Y-m-d H:i:s', time() + 5400);
    $classroomInserted = $wpdb->insert($p . 'meet_classrooms', array(
        'uid' => $uid('RDM'),
        'classroom_kind' => 'standard_lesson',
        'teacher_id' => $teacherId,
        'student_id' => 0,
        'teacher_email_digest' => hash('sha256', 'runtime-teacher-email'),
        'organizer_email' => 'organizer@example.invalid',
        'calendar_id' => 'runtime-synthetic-calendar',
        'classroom_state' => 'ready',
        'active_slot' => 1,
        'recording_state' => 'disabled',
        'cohost_state' => 'verified',
        'starts_at_utc' => $startsAt,
        'ends_at_utc' => $endsAt,
        'schedule_timezone' => 'UTC',
        'version' => 1,
        'created_at' => $now,
        'created_by' => 1,
        'updated_at' => $now,
        'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($classroomInserted !== false, 'meet classroom fixture failed');
    $classroomId = (int) $wpdb->insert_id;
    $referenceInserted = $wpdb->insert($p . 'meet_classroom_references', array(
        'uid' => $uid('RDR'),
        'classroom_id' => $classroomId,
        'state' => 'active',
        'key_version' => 'dzn_provider_reference_v1',
        'cipher_version' => 'sodium_secretbox_v1',
        'nonce' => base64_encode(str_repeat('n', 24)),
        'ciphertext' => base64_encode(str_repeat('c', 64)),
        'active_slot' => 1,
        'created_at' => $now,
        'created_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($referenceInserted !== false, 'meet reference fixture failed');

    $bookingRequestId = $wpdb->insert($p . 'booking_requests', array(
        'uid' => $uid('RDQ'),
        'reference_code' => 'REQ-RD001',
        'requested_instrument_id' => 1,
        'lifecycle_status' => 'submitted',
        'resolution_state' => 'unresolved',
        'retention_due_at' => gmdate('Y-m-d H:i:s', time() + 30 * 86400),
        'version' => 1,
        'created_at' => $now,
        'updated_at' => $now,
        'created_by' => 1,
        'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($bookingRequestId !== false, 'booking request fixture failed');
    $bookingRequestId = (int) $wpdb->insert_id;
    $deliveryId = $wpdb->insert($p . 'booking_request_teacher_deliveries', array(
        'uid' => $uid('RDD'),
        'booking_request_id' => $bookingRequestId,
        'requested_time_id' => 1,
        'teacher_id' => $teacherId,
        'state' => 'accepting',
        'match_strength' => 'strong',
        'created_at' => $now,
        'updated_at' => $now,
    ));
    dzn_release_diagnostic_runtime_assert($deliveryId !== false, 'booking delivery fixture failed');
    $deliveryId = (int) $wpdb->insert_id;
    $confirmationStart = time() + 86400;
    $confirmationId = $wpdb->insert($p . 'booking_request_confirmations', array(
        'uid' => $uid('RDC'),
        'delivery_id' => $deliveryId,
        'booking_request_id' => $bookingRequestId,
        'requested_time_id' => 1,
        'teacher_id' => $teacherId,
        'connection_id' => 0,
        'state' => 'failed',
        'version' => 1,
        'starts_at_utc' => gmdate('Y-m-d H:i:s', $confirmationStart),
        'ends_at_utc' => gmdate('Y-m-d H:i:s', $confirmationStart + 1800),
        'schedule_timezone' => 'UTC',
        'local_wall_date' => gmdate('Y-m-d', $confirmationStart),
        'local_wall_time' => gmdate('H:i:s', $confirmationStart),
        'provider_code' => 'google_meet',
        'failure_reason_code' => 'meet_cohost_assignment_blocked',
        'attempt_count' => 1,
        'created_at' => $now,
        'created_by' => 1,
        'updated_at' => $now,
        'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($confirmationId !== false, 'booking confirmation fixture failed');
    $confirmationId = (int) $wpdb->insert_id;

    update_option('cron', array(
        time() + 300 => array(
            'dzn_google_meet_classroom_worker' => array(
                time() + 300 => array(
                    'schedule' => 'dzn_five_minutes',
                    'args' => array('release_diagnostic_cron_secret_marker' => 'should_not_emit'),
                ),
            ),
        ),
    ), false);
    echo json_encode(array(
        'hardening_fixture' => true,
        'teacher_id' => $teacherId,
        'classroom_id' => $classroomId,
        'confirmation_id' => $confirmationId,
        'cron_shape' => 'legacy_versionless',
    )), "\n";
} elseif ($mode === 'student_verification_fixture') {
    $now = gmdate('Y-m-d H:i:s');
    $uid = static function (string $prefix): string {
        return substr($prefix . bin2hex(random_bytes(16)), 0, 26);
    };
    $studentInserted = $wpdb->insert($p . 'students', array(
        'uid' => $uid('RDS'),
        'reference_code' => 'DZN-STU-000035',
        'status' => 'active',
        'display_name' => 'Synthetic Release Diagnostic Student',
        'timezone' => 'UTC',
        'created_at' => $now,
        'updated_at' => $now,
        'created_by' => 1,
        'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($studentInserted !== false, 'student verification student fixture failed');
    $studentId = (int) $wpdb->insert_id;
    $enrolmentInserted = $wpdb->insert($p . 'enrolments', array(
        'uid' => $uid('RDE'),
        'reference_code' => 'ENR-RD-001',
        'student_id' => $studentId,
        'teacher_id' => 1,
        'course_id' => 1,
        'status' => 'active',
        'record_model' => 'canonical_enrolment_v1',
        'lifecycle_state' => 'current',
        'started_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
        'created_by' => 1,
        'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($enrolmentInserted !== false, 'student verification enrolment fixture failed');
    $enrolmentId = (int) $wpdb->insert_id;
    $offerInserted = $wpdb->insert($p . 'commercial_offers', array(
        'uid' => $uid('RDO'),
        'reference_code' => 'OFF-RD-001',
        'beneficiary_student_id' => $studentId,
        'authority_basis' => 'post_intro',
        'source_kind' => 'post_intro',
        'continuation_case_id' => 1,
        'intro_lesson_id' => 1,
        'student_id' => $studentId,
        'teacher_id' => 1,
        'course_id' => 1,
        'product_id' => 1,
        'course_price_id' => 1,
        'region_code' => 'IR',
        'currency' => 'IRR',
        'base_amount_minor' => 1000000,
        'discount_total_minor' => 0,
        'amount_due_minor' => 1000000,
        'plan_kind' => 'full',
        'committed_sessions' => 12,
        'calculation_version' => 'v1',
        'evidence_channel' => 'authenticated_platform',
        'evidence_reference_digest' => hash('sha256', 'release-diagnostic-offer'),
        'evidence_at' => $now,
        'issued_at' => $now,
        'state' => 'accepted',
        'offer_version' => 1,
        'created_at' => $now,
        'created_by' => 1,
        'updated_at' => $now,
        'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($offerInserted !== false, 'student verification offer fixture failed: ' . $wpdb->last_error);
    $offerId = (int) $wpdb->insert_id;
    $exceptionFingerprint = hash('sha256', 'release-diagnostic-finance-exception');
    $exceptionInserted = $wpdb->insert($p . 'finance_exceptions', array(
        'uid' => $uid('RDF'),
        'reference_code' => null,
        'reason_code' => 'snapshot_missing_for_lesson',
        'severity' => 'blocking',
        'state' => 'open',
        'fingerprint' => $exceptionFingerprint,
        'open_fingerprint' => $exceptionFingerprint,
        'summary' => 'Synthetic release diagnostic missing-snapshot exception',
        'safe_detail' => null,
        'teacher_id' => 1,
        'lesson_id' => null,
        'statement_id' => null,
        'snapshot_id' => null,
        'detected_at' => $now,
        'last_seen_at' => $now,
        'occurrence_count' => 1,
        'resolved_at' => null,
        'resolved_by' => null,
        'resolution_note' => null,
        'created_at' => $now,
        'created_by' => 1,
        'updated_at' => $now,
        'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($exceptionInserted !== false, 'student verification finance exception fixture failed: ' . $wpdb->last_error);
    $exceptionId = (int) $wpdb->insert_id;
    $legacyStart = gmdate('Y-m-d H:i:s', time() - 7200);
    $legacyEnd = gmdate('Y-m-d H:i:s', time() - 3600);
    $legacyLessonInserted = $wpdb->insert($p . 'lessons', array(
        'uid' => $uid('RDL'),
        'reference_code' => null,
        'student_id' => 1,
        'teacher_id' => 1,
        'course_id' => 1,
        'enrolment_id' => null,
        'term_id' => null,
        'lesson_type' => 'introductory',
        'status' => 'completed',
        'sequence_number' => 1,
        'current_schedule_version_id' => null,
        'created_at' => $now,
        'updated_at' => $now,
        'created_by' => 1,
        'updated_by' => 1,
        'completed_at' => $now,
        'record_model' => 'legacy_phase1',
        'activity_type' => 'production',
    ));
    dzn_release_diagnostic_runtime_assert($legacyLessonInserted !== false, 'student verification legacy Lesson fixture failed: ' . $wpdb->last_error);
    $legacyLessonId = (int) $wpdb->insert_id;
    $legacyScheduleInserted = $wpdb->insert($p . 'lesson_schedule_versions', array(
        'lesson_id' => $legacyLessonId,
        'version_number' => 1,
        'starts_at_utc' => $legacyStart,
        'ends_at_utc' => $legacyEnd,
        'schedule_timezone' => 'UTC',
        'local_wall_date' => gmdate('Y-m-d', (int) strtotime($legacyStart . ' UTC')),
        'local_wall_time' => gmdate('H:i:s', (int) strtotime($legacyStart . ' UTC')),
        'created_at' => $now,
        'superseded_at' => null,
    ));
    dzn_release_diagnostic_runtime_assert($legacyScheduleInserted !== false, 'student verification legacy schedule fixture failed: ' . $wpdb->last_error);
    $legacyScheduleId = (int) $wpdb->insert_id;
    $legacyUpdated = $wpdb->update($p . 'lessons', array('current_schedule_version_id' => $legacyScheduleId), array('id' => $legacyLessonId));
    dzn_release_diagnostic_runtime_assert($legacyUpdated !== false, 'student verification legacy schedule link failed: ' . $wpdb->last_error);
    $jobInserted = $wpdb->insert($p . 'direct_term_activation_jobs', array(
        'uid' => $uid('RDJ'),
        'purchase_id' => 999991,
        'term_id' => 999992,
        'offer_id' => 999993,
        'entitlement_id' => 999994,
        'state' => 'failed',
        'attempt_count' => 1,
        'next_attempt_at' => null,
        'lease_token_digest' => null,
        'lease_expires_at' => null,
        'last_error_code' => 'direct_term_automation_unconfigured',
        'last_error_detail' => 'direct_term_automation_unconfigured',
        'completed_at' => null,
        'created_at' => $now,
        'updated_at' => $now,
    ));
    dzn_release_diagnostic_runtime_assert($jobInserted !== false, 'student verification direct-term job fixture failed: ' . $wpdb->last_error);
    $jobId = (int) $wpdb->insert_id;
    echo json_encode(array('student_verification_fixture' => true, 'student_id' => $studentId, 'enrolment_id' => $enrolmentId, 'offer_id' => $offerId, 'exception_id' => $exceptionId, 'direct_term_job_id' => $jobId, 'legacy_lesson_id' => $legacyLessonId)), "\n";
} elseif ($mode === 'finance_recovery_fixture') {
    $now = gmdate('Y-m-d H:i:s');
    $suffix = bin2hex(random_bytes(4));
    $uid = static function (string $prefix) use ($suffix): string {
        return substr($prefix . $suffix . bin2hex(random_bytes(8)), 0, 26);
    };
    $studentInserted = $wpdb->insert($p . 'students', array(
        'uid' => $uid('RDS'), 'reference_code' => 'DZN-STU-000774', 'status' => 'active',
        'display_name' => 'Runtime Secret Finance Student', 'email' => 'runtime-secret-student@example.invalid',
        'timezone' => 'UTC', 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($studentInserted !== false, 'finance recovery student fixture failed: ' . $wpdb->last_error);
    $studentId = (int) $wpdb->insert_id;
    $teacherInserted = $wpdb->insert($p . 'teachers', array(
        'uid' => $uid('RDT'), 'reference_code' => 'DZN-TCH-000774', 'status' => 'active',
        'display_name' => 'Runtime Secret Finance Teacher', 'email' => 'runtime-secret-teacher@example.invalid',
        'timezone' => 'UTC', 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($teacherInserted !== false, 'finance recovery teacher fixture failed: ' . $wpdb->last_error);
    $teacherId = (int) $wpdb->insert_id;
    $instrumentInserted = $wpdb->insert($p . 'instruments', array(
        'uid' => $uid('RDI'), 'reference_code' => 'DZN-INS-000774', 'slug' => 'rd-finance-recovery-' . $suffix,
        'name_fa' => 'Runtime Instrument', 'name_en' => 'Runtime Instrument', 'status' => 'active',
        'created_at' => $now, 'updated_at' => $now,
    ));
    dzn_release_diagnostic_runtime_assert($instrumentInserted !== false, 'finance recovery instrument fixture failed: ' . $wpdb->last_error);
    $instrumentId = (int) $wpdb->insert_id;
    $courseInserted = $wpdb->insert($p . 'courses', array(
        'uid' => $uid('RDC'), 'reference_code' => 'DZN-CRS-000774', 'instrument_id' => $instrumentId,
        'name_fa' => 'Runtime Course', 'name_en' => 'Runtime Course', 'course_type' => 'standard', 'status' => 'active',
        'default_duration_minutes' => 30, 'default_buffer_minutes' => 0,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($courseInserted !== false, 'finance recovery course fixture failed: ' . $wpdb->last_error);
    $courseId = (int) $wpdb->insert_id;
    $lessonInserted = $wpdb->insert($p . 'lessons', array(
        'uid' => $uid('RDL'), 'reference_code' => 'DZN-LSN-000774', 'student_id' => $studentId,
        'teacher_id' => $teacherId, 'course_id' => $courseId, 'enrolment_id' => null, 'term_id' => null,
        'lesson_type' => 'introductory', 'status' => 'completed', 'sequence_number' => 1,
        'record_model' => 'legacy_phase1', 'activity_type' => 'production', 'completed_at' => '2026-11-25 17:55:00',
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($lessonInserted !== false, 'finance recovery lesson fixture failed: ' . $wpdb->last_error);
    $lessonId = (int) $wpdb->insert_id;
    $scheduleInserted = $wpdb->insert($p . 'lesson_schedule_versions', array(
        'lesson_id' => $lessonId, 'version_number' => 1, 'starts_at_utc' => '2026-11-25 17:45:00',
        'ends_at_utc' => '2026-11-25 18:15:00', 'schedule_timezone' => 'UTC', 'local_wall_date' => '2026-11-25',
        'local_wall_time' => '17:45:00', 'created_at' => $now, 'superseded_at' => null,
    ));
    dzn_release_diagnostic_runtime_assert($scheduleInserted !== false, 'finance recovery schedule fixture failed: ' . $wpdb->last_error);
    $scheduleId = (int) $wpdb->insert_id;
    $lessonUpdated = $wpdb->update($p . 'lessons', array('current_schedule_version_id' => $scheduleId), array('id' => $lessonId));
    dzn_release_diagnostic_runtime_assert($lessonUpdated !== false, 'finance recovery schedule link failed: ' . $wpdb->last_error);
    $rateInserted = $wpdb->insert($p . 'finance_teacher_rates', array(
        'uid' => $uid('RDR'), 'reference_code' => 'DZN-RATE-000774', 'teacher_id' => $teacherId, 'scope_kind' => 'teacher',
        'course_scope_id' => 0, 'compensation_basis' => 'per_session', 'amount_minor' => 1234500, 'currency' => 'TOM',
        'effective_from' => '2026-01-01 00:00:00', 'effective_until' => null, 'status' => 'active',
        'rate_version' => 1, 'active_slot' => 1, 'rate_origin' => 'explicit', 'recorded_at' => $now,
        'created_at' => $now, 'created_by' => 1, 'updated_at' => $now,
    ));
    dzn_release_diagnostic_runtime_assert($rateInserted !== false, 'finance recovery rate fixture failed: ' . $wpdb->last_error);
    $rateId = (int) $wpdb->insert_id;
    $withdrawnRateInserted = $wpdb->insert($p . 'finance_teacher_rates', array(
        'uid' => $uid('RDR'), 'reference_code' => 'DZN-RATE-000776', 'teacher_id' => $teacherId, 'scope_kind' => 'teacher_course',
        'course_scope_id' => $courseId, 'compensation_basis' => 'per_session', 'amount_minor' => 1111100, 'currency' => 'TOM',
        'effective_from' => '2026-01-01 00:00:00', 'effective_until' => '2027-01-01 00:00:00', 'status' => 'withdrawn',
        'rate_version' => 2, 'active_slot' => null, 'rate_origin' => 'explicit', 'recorded_at' => $now,
        'created_at' => $now, 'created_by' => 1, 'updated_at' => $now,
    ));
    dzn_release_diagnostic_runtime_assert($withdrawnRateInserted !== false, 'finance recovery withdrawn rate fixture failed: ' . $wpdb->last_error);
    $withdrawnRateId = (int) $wpdb->insert_id;
    $courseRateInserted = $wpdb->insert($p . 'finance_teacher_rates', array(
        'uid' => $uid('RDR'), 'reference_code' => 'DZN-RATE-000775', 'teacher_id' => $teacherId, 'scope_kind' => 'teacher_course',
        'course_scope_id' => $courseId, 'compensation_basis' => 'per_session', 'amount_minor' => 2000000, 'currency' => 'TOM',
        'effective_from' => '2026-01-01 00:00:00', 'effective_until' => null, 'status' => 'active',
        'rate_version' => 1, 'active_slot' => 1, 'rate_origin' => 'explicit', 'recorded_at' => $now,
        'created_at' => $now, 'created_by' => 1, 'updated_at' => $now,
    ));
    dzn_release_diagnostic_runtime_assert($courseRateInserted !== false, 'finance recovery course rate fixture failed: ' . $wpdb->last_error);
    $courseRateId = (int) $wpdb->insert_id;
    $fingerprint = hash('sha256', 'release-diagnostic-finance-recovery-' . $suffix);
    $exceptionInserted = $wpdb->insert($p . 'finance_exceptions', array(
        'uid' => $uid('RDE'), 'reference_code' => 'FINEX-RD-774', 'reason_code' => 'snapshot_missing_for_lesson',
        'severity' => 'blocking', 'state' => 'open', 'fingerprint' => $fingerprint, 'open_fingerprint' => $fingerprint,
        'summary' => 'Synthetic release diagnostic recovery exception', 'safe_detail' => null,
        'teacher_id' => $teacherId, 'lesson_id' => $lessonId, 'statement_id' => null, 'snapshot_id' => null,
        'detected_at' => $now, 'last_seen_at' => $now, 'occurrence_count' => 1, 'created_at' => $now,
        'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($exceptionInserted !== false, 'finance recovery exception fixture failed: ' . $wpdb->last_error);
    $exceptionId = (int) $wpdb->insert_id;
    $operatorLogin = 'runtime-secret-login-' . $suffix;
    $operatorEmail = 'runtime-secret-operator-' . $suffix . '@example.invalid';
    $operatorId = wp_insert_user(array(
        'user_login' => $operatorLogin, 'user_email' => $operatorEmail,
        'user_pass' => wp_generate_password(24, true), 'display_name' => 'Runtime Secret Operator Name', 'role' => 'subscriber',
    ));
    dzn_release_diagnostic_runtime_assert(!is_wp_error($operatorId) && (int) $operatorId > 0, 'finance recovery operator fixture failed');
    $operatorId = (int) $operatorId;
    $operator = get_userdata($operatorId);
    dzn_release_diagnostic_runtime_assert(is_object($operator), 'finance recovery operator lookup failed');
    foreach (array('dzn_manage_finance_statements', 'dzn_manage_teacher_statement_disbursements', 'dzn_view_finance_authority', 'dzn_manage_payment_execution', 'dzn_manage_teacher_rates') as $cap) {
        $operator->add_cap($cap);
    }
    echo json_encode(array(
        'finance_recovery_fixture' => true, 'student_id' => $studentId, 'student_reference' => 'DZN-STU-000774',
        'teacher_id' => $teacherId, 'teacher_reference' => 'DZN-TCH-000774', 'course_reference' => 'DZN-CRS-000774',
        'lesson_id' => $lessonId, 'lesson_reference' => 'DZN-LSN-000774', 'rate_id' => $rateId,
        'withdrawn_rate_id' => $withdrawnRateId, 'course_rate_id' => $courseRateId,
        'rate_reference' => 'DZN-RATE-000774', 'exception_id' => $exceptionId, 'operator_user_id' => $operatorId,
        'secret_markers' => array($operatorLogin, $operatorEmail, 'Runtime Secret Operator Name', 'Runtime Secret Finance Teacher', 'Runtime Secret Finance Student'),
    )), "\n";
} elseif ($mode === 'availability_fixture') {
    $now = gmdate('Y-m-d H:i:s');
    $teacherId = 424242;
    dzn_release_diagnostic_runtime_assert($wpdb->query("DELETE FROM {$p}teacher_availability_rules") !== false, 'availability rules reset failed: ' . $wpdb->last_error);
    dzn_release_diagnostic_runtime_assert($wpdb->query("DELETE FROM {$p}teacher_availability_profiles") !== false, 'availability profiles reset failed: ' . $wpdb->last_error);
    dzn_release_diagnostic_runtime_assert($wpdb->query("DELETE FROM {$p}teacher_availability_instrument_states") !== false, 'availability instrument states reset failed: ' . $wpdb->last_error);
    $profileInserted = $wpdb->insert($p . 'teacher_availability_profiles', array(
        'teacher_id' => $teacherId, 'timezone' => 'UTC', 'status' => 'active', 'version' => 1,
        'reason_code' => null, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($profileInserted !== false, 'availability profile fixture failed: ' . $wpdb->last_error);
    $profileId = (int) $wpdb->insert_id;
    $rules = array(
        array(1, '09:00:00', '10:00:00', 'preferred', 'active', 'UTC'),
        array(1, '10:00:00', '11:00:00', 'preferred', 'active', 'UTC'),
        array(2, '12:00:00', '11:00:00', 'preferred', 'active', 'UTC'),
        array(3, '09:00:00', '11:00:00', 'preferred', 'active', 'UTC'),
        array(3, '10:00:00', '12:00:00', 'preferred', 'active', 'UTC'),
        array(4, '15:00:00', '14:00:00', 'preferred', 'inactive', 'UTC'),
        array(5, '09:05:00', '09:50:00', 'preferred', 'active', 'UTC'),
        array(6, '09:00:00', '10:00:00', 'preferred', 'active', 'Asia/Tehran'),
        array(7, '09:00:00', '10:00:00', 'blocked', 'active', 'UTC', null),
    );
    foreach ($rules as $index => $rule) {
        $inserted = $wpdb->insert($p . 'teacher_availability_rules', array(
            'profile_id' => $profileId, 'teacher_id' => $teacherId, 'instrument_id' => count($rule) > 6 ? $rule[6] : 7,
            'weekday' => $rule[0], 'local_start_time' => $rule[1], 'local_end_time' => $rule[2],
            'state' => $rule[3], 'timezone' => $rule[5], 'status' => $rule[4], 'version' => 1,
            'reason_code' => $rule[4] === 'inactive' ? 'teacher_self_service_schedule' : null,
            'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
        ));
        dzn_release_diagnostic_runtime_assert($inserted !== false, 'availability rule fixture failed: ' . $index . ' ' . $wpdb->last_error);
    }
    $stateInserted = $wpdb->insert($p . 'teacher_availability_instrument_states', array(
        'teacher_id' => $teacherId, 'instrument_id' => 7, 'status' => 'configured', 'version' => 1,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($stateInserted !== false, 'availability instrument state fixture failed: ' . $wpdb->last_error);
    echo json_encode(array('availability_fixture' => true, 'profile_id' => $profileId, 'rule_count' => count($rules))), "\n";
} elseif ($mode === 'review_case_fixture') {
    $now = gmdate('Y-m-d H:i:s');
    $uid = static function (string $prefix): string {
        return substr($prefix . bin2hex(random_bytes(16)), 0, 26);
    };
    $insert = static function (string $table, array $data, string $label) use ($wpdb, $p): int {
        $ok = $wpdb->insert($p . $table, $data);
        dzn_release_diagnostic_runtime_assert($ok !== false && (int) $wpdb->insert_id > 0, $label . ' failed: ' . $wpdb->last_error);
        return (int) $wpdb->insert_id;
    };
    $startA = '2031-01-02 03:04:00'; $endA = '2031-01-02 03:34:00'; $windowA = '2031-01-02 04:04:00';
    $startB = '2031-01-03 05:06:00'; $endB = '2031-01-03 05:36:00'; $windowB = '2031-01-03 06:06:00';
    $instrumentId = $insert('instruments', array(
        'uid' => $uid('RDI'), 'reference_code' => 'RDI-RD999999', 'slug' => 'rd-fixture-instrument',
        'name_fa' => 'Synthetic Review Instrument', 'name_en' => 'Synthetic Review Instrument',
        'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ), 'review instrument fixture');
    $courseId = $insert('courses', array(
        'uid' => $uid('RDC'), 'reference_code' => 'RDC-RD999999', 'instrument_id' => $instrumentId,
        'name_fa' => 'Synthetic Review Course', 'name_en' => 'Synthetic Review Course',
        'course_type' => 'standard', 'status' => 'active', 'default_duration_minutes' => 30, 'default_buffer_minutes' => 0,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ), 'review course fixture');
    $studentId = $insert('students', array(
        'uid' => $uid('RDS'), 'reference_code' => 'DZN-STU-RD999999', 'status' => 'active',
        'display_name' => 'Synthetic Review Student Secret', 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ), 'review student fixture');
    $teacherId = $insert('teachers', array(
        'uid' => $uid('RDT'), 'reference_code' => 'DZN-TCH-RD999999', 'status' => 'active',
        'display_name' => 'Synthetic Review Teacher Secret', 'timezone' => 'UTC',
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ), 'review teacher fixture');
    $enrolmentId = $insert('enrolments', array(
        'uid' => $uid('RDE'), 'reference_code' => 'DZN-ENR-RD999999', 'student_id' => $studentId, 'teacher_id' => $teacherId,
        'course_id' => $courseId, 'status' => 'canonical', 'record_model' => 'canonical_student_course_v1',
        'accepted_service_arrangement_id' => null, 'direct_source' => 'operator_term_renewal',
        'lifecycle_state' => 'current', 'applicable_slot' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ), 'review enrolment fixture');
    $termId = $insert('terms', array(
        'uid' => $uid('RDT'), 'reference_code' => 'DZN-TRM-RDTERM', 'enrolment_id' => $enrolmentId,
        'sequence_number' => 1, 'status' => 'active', 'lesson_allocation' => 12, 'replacement_allowance' => 2,
        'payment_state' => 'not_applicable', 'record_model' => 'canonical_enrolment_term_v1',
        'lifecycle_state' => 'current', 'applicable_slot' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ), 'review term fixture');
    $assignmentId = $insert('teacher_assignments', array(
        'uid' => $uid('RDA'), 'reference_code' => 'DZN-TAS-RD999999', 'enrolment_id' => $enrolmentId, 'teacher_id' => $teacherId,
        'assignment_sequence' => 1, 'state' => 'assigned', 'applicable_slot' => 1, 'assignment_origin' => 'initial',
        'assigned_at' => $now, 'assigned_by' => 1, 'created_at' => $now, 'created_by' => 1,
    ), 'review assignment fixture');
    $lessonId = $insert('lessons', array(
        'uid' => $uid('RDL'), 'reference_code' => 'RD-LESSON-1', 'student_id' => $studentId, 'teacher_id' => $teacherId,
        'course_id' => $courseId, 'enrolment_id' => $enrolmentId, 'term_id' => $termId, 'lesson_type' => 'standard',
        'status' => 'scheduled', 'sequence_number' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
        'record_model' => 'canonical_term_lesson_v1', 'lifecycle_state' => 'authorised', 'canonical_sequence' => 1,
        'teacher_assignment_id' => $assignmentId,
    ), 'review lesson fixture');
    $versionId = $insert('canonical_lesson_schedule_versions', array(
        'uid' => $uid('RDV'), 'lesson_id' => $lessonId, 'version_number' => 1, 'applicable_slot' => 1,
        'enrolment_id' => $enrolmentId, 'term_id' => $termId, 'teacher_assignment_id' => $assignmentId, 'teacher_id' => $teacherId,
        'starts_at_utc' => $startA, 'ends_at_utc' => $endA, 'duration_minutes' => 30, 'buffer_minutes' => 0,
        'duration_source' => 'course_default', 'occupied_ends_at_utc' => $endA,
        'schedule_timezone' => 'UTC', 'local_wall_date' => '2031-01-02', 'local_wall_time' => '03:04:00',
        'availability_basis' => 'within_availability', 'reason_code' => 'scheduled',
        'evidence_channel' => 'staff_record', 'evidence_reference_digest' => hash('sha256', 'rd-review-schedule'),
        'evidence_at' => $now, 'created_at' => $now, 'created_by' => 1,
    ), 'review schedule version fixture');
    $policyId = $insert('canonical_attendance_cutover_policies', array(
        'uid' => $uid('RDP'), 'policy_version' => 'rd-fixture-policy-v1', 'cutover_utc' => '2026-01-01 00:00:00',
        'rule_version' => 'canonical_attendance_presence_v3', 'threshold_seconds' => 1200,
        'pre_grace_seconds' => 1800, 'post_grace_seconds' => 1800, 'created_at' => $now, 'created_by' => 1,
    ), 'review cutover policy fixture');
    $caseA = $insert('canonical_attendance_cases', array(
        'uid' => $uid('RDC'), 'lesson_id' => $lessonId, 'schedule_version_id' => $versionId, 'enrolment_id' => $enrolmentId,
        'term_id' => $termId, 'student_id' => $studentId, 'teacher_id' => $teacherId, 'teacher_assignment_id' => $assignmentId,
        'occurrence_start_utc' => $startA, 'occurrence_end_utc' => $endA, 'window_end_utc' => $windowA,
        'rule_version' => 'canonical_attendance_presence_v3', 'cutover_policy_id' => $policyId, 'state' => 'ready_for_review',
        'case_version' => 1, 'latest_decision_id' => null, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ), 'review attendance case A fixture');
    $caseB = $insert('canonical_attendance_cases', array(
        'uid' => $uid('RDC'), 'lesson_id' => $lessonId, 'schedule_version_id' => 999999, 'enrolment_id' => $enrolmentId,
        'term_id' => $termId, 'student_id' => $studentId, 'teacher_id' => $teacherId, 'teacher_assignment_id' => $assignmentId,
        'occurrence_start_utc' => $startB, 'occurrence_end_utc' => $endB, 'window_end_utc' => $windowB,
        'rule_version' => 'canonical_attendance_presence_v3', 'cutover_policy_id' => $policyId, 'state' => 'ready_for_review',
        'case_version' => 1, 'latest_decision_id' => null, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ), 'review attendance case B fixture');
    $decisionA = $insert('canonical_attendance_decisions', array(
        'uid' => $uid('RDD'), 'case_id' => $caseA, 'decision_sequence' => 1, 'decision_kind' => 'assessment',
        'state_after' => 'ready_for_review', 'rule_version' => 'canonical_attendance_presence_v3',
        'threshold_seconds' => 1200, 'qualifying_overlap_seconds' => 0, 'decision_basis' => 'review_required',
        'created_at' => $now, 'created_by' => 1,
    ), 'review attendance decision A fixture');
    $decisionB = $insert('canonical_attendance_decisions', array(
        'uid' => $uid('RDD'), 'case_id' => $caseB, 'decision_sequence' => 1, 'decision_kind' => 'assessment',
        'state_after' => 'ready_for_review', 'rule_version' => 'canonical_attendance_presence_v3',
        'threshold_seconds' => 1200, 'qualifying_overlap_seconds' => 0, 'decision_basis' => 'review_required',
        'created_at' => $now, 'created_by' => 1,
    ), 'review attendance decision B fixture');
    $insert('canonical_attendance_evidence', array(
        'uid' => $uid('RDX'), 'case_id' => $caseA, 'lesson_id' => $lessonId, 'schedule_version_id' => $versionId,
        'source_kind' => 'student', 'evidence_kind' => 'advance_absence_claim', 'verification_state' => 'unverified',
        'observed_at' => $startA, 'received_at' => '2030-12-30 10:11:12', 'reason_code' => 'student_advance_absence',
        'evidence_reference_digest' => hash('sha256', 'rd-review-absence-claim'), 'attribution' => 'own_principal',
        'created_at' => $now, 'created_by' => 1,
    ), 'review attendance evidence A fixture');
    $insert('canonical_attendance_evidence', array(
        'uid' => $uid('RDX'), 'case_id' => $caseB, 'lesson_id' => $lessonId, 'schedule_version_id' => 999999,
        'source_kind' => 'teacher', 'evidence_kind' => 'delivery_claim', 'verification_state' => 'unverified',
        'observed_at' => $startB, 'received_at' => '2030-12-31 11:12:13', 'reason_code' => 'teacher_delivery_issue',
        'evidence_reference_digest' => hash('sha256', 'rd-review-teacher-issue-claim'), 'attribution' => 'own_principal',
        'created_at' => $now, 'created_by' => 1,
    ), 'review attendance evidence B fixture');
    echo json_encode(array('review_case_fixture' => true, 'case_a_id' => $caseA, 'case_b_id' => $caseB, 'student_id' => $studentId, 'teacher_id' => $teacherId, 'lesson_id' => $lessonId, 'version_id' => $versionId)), "\n";
} elseif ($mode === 'snapshot_after_salt_delete') {
    $placeholders = implode(',', array_fill(0, count($saltOptions), '%s'));
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name IN ({$placeholders})", ...$saltOptions));
    echo json_encode($snapshot(), JSON_UNESCAPED_SLASHES), "\n";
} elseif ($mode === 'snapshot') {
    echo json_encode($snapshot(), JSON_UNESCAPED_SLASHES), "\n";
} elseif ($mode === 'prepare_prior_plugin') {
    $source = dirname(__DIR__);
    $destination = rtrim((string) ABSPATH, '/') . '/prior-plugin';
    dzn_release_diagnostic_runtime_assert(is_dir($source) && is_readable($source . '/delnavazan-platform.php'), 'candidate plugin source missing');
    dzn_release_diagnostic_runtime_assert(!file_exists($destination), 'prior plugin destination already exists');
    $copy = static function (string $from, string $to) use (&$copy): void {
        if (is_dir($from)) {
            if (!mkdir($to, 0755, true) && !is_dir($to)) throw new RuntimeException('could not create prior plugin directory: ' . $to);
            foreach (scandir($from) ?: array() as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                $copy($from . '/' . $entry, $to . '/' . $entry);
            }
            return;
        }
        if (!copy($from, $to)) throw new RuntimeException('could not copy prior plugin file: ' . $from);
    };
    $copy($source, $destination);
    $serviceFile = $destination . '/src/Core/Application/BookingRecoveryAuditService.php';
    $serviceSource = file_get_contents($serviceFile);
    dzn_release_diagnostic_runtime_assert(is_string($serviceSource) && str_contains($serviceSource, 'inconsistentWithoutOrganizerHealth'), 'candidate booking recovery method missing in prior plugin copy');
    file_put_contents($serviceFile, str_replace('inconsistentWithoutOrganizerHealth', 'legacyInconsistentWithOrganizerHealth', $serviceSource));
    echo json_encode(array('prior_plugin_prepared' => true)), "\n";
} elseif ($mode === 'use_prior_plugin') {
    $pluginLink = rtrim((string) WP_PLUGIN_DIR, '/\\') . '/delnavazan-platform';
    $candidateLink = $pluginLink . '-candidate-link';
    $priorPlugin = rtrim((string) ABSPATH, '/') . '/prior-plugin';
    dzn_release_diagnostic_runtime_assert(is_link($pluginLink) || file_exists($pluginLink), 'candidate plugin link missing');
    dzn_release_diagnostic_runtime_assert(!file_exists($candidateLink) && !is_link($candidateLink), 'candidate plugin backup link already exists');
    dzn_release_diagnostic_runtime_assert(is_readable($priorPlugin . '/delnavazan-platform.php'), 'prior plugin bootstrap missing');
    dzn_release_diagnostic_runtime_assert(rename($pluginLink, $candidateLink), 'could not park candidate plugin link');
    dzn_release_diagnostic_runtime_assert(symlink($priorPlugin, $pluginLink), 'could not link prior plugin');
    echo json_encode(array('prior_plugin_active' => true)), "\n";
} elseif ($mode === 'restore_candidate_plugin') {
    $pluginLink = rtrim((string) WP_PLUGIN_DIR, '/\\') . '/delnavazan-platform';
    $candidateLink = $pluginLink . '-candidate-link';
    dzn_release_diagnostic_runtime_assert(is_link($pluginLink), 'prior plugin link missing');
    dzn_release_diagnostic_runtime_assert(is_link($candidateLink) || file_exists($candidateLink), 'candidate backup link missing');
    dzn_release_diagnostic_runtime_assert(unlink($pluginLink), 'could not remove prior plugin link');
    dzn_release_diagnostic_runtime_assert(rename($candidateLink, $pluginLink), 'could not restore candidate plugin link');
    echo json_encode(array('candidate_plugin_restored' => true)), "\n";
} elseif ($mode === 'third_party_cron_fixture') {
    update_option('cron', array(
        'version' => 2,
        time() + 240 => array(
            'dzn_google_meet_classroom_worker' => array(
                'diagnostic-meet' => array('schedule' => 'dzn_five_minutes', 'args' => array()),
            ),
            'ThirdParty/Plugin:Hook@v2' => array(
                'diagnostic-third-party' => array('schedule' => 'third_party_custom_interval', 'args' => array()),
            ),
            'dzn_notification_rule_dispatch' => array(
                'diagnostic-third-party-notification' => array('schedule' => 'third_party_custom_interval', 'args' => array()),
            ),
        ),
    ), false);
    echo json_encode(array('third_party_cron_fixture' => true)), "\n";
} elseif ($mode === 'malformed_cron_fixture') {
    update_option('cron', array(
        'version' => 2,
        0 => array(
            'dzn_google_meet_classroom_worker' => array(
                'bad-epoch' => array('schedule' => 'dzn_five_minutes', 'args' => array()),
            ),
        ),
        'not-a-timestamp' => array(
            'dzn_google_meet_classroom_worker' => array(
                'bad-text' => array('schedule' => 'release_diagnostic_unknown_recurrence_marker', 'args' => array()),
            ),
        ),
        -5 => array(
            'dzn_google_meet_classroom_worker' => array(
                'bad-negative' => array('schedule' => 'dzn_two_minutes', 'args' => array()),
            ),
        ),
        time() + 302 => 'release_diagnostic_invalid_bucket_marker',
        time() + 303 => array(
            "release_diagnostic_control_hook_marker\x01" => array('bad-control' => array('schedule' => 'dzn_two_minutes', 'args' => array())),
        ),
        time() + 304 => array(
            'release_diagnostic_shape_hook_marker' => 'not-an-event-list',
        ),
        time() + 305 => array(
            'release_diagnostic_schedule_hook_marker' => array('bad-schedule' => array('schedule' => null, 'args' => array())),
        ),
        time() + 300 => array(
            'dzn_notification_dispatch' => array(
                'bad-valid' => array('schedule' => 'dzn_two_minutes', 'args' => array()),
            ),
        ),
        time() + 301 => array(
            'dzn_google_meet_classroom_worker' => array(
                'bad-unknown' => array('schedule' => 'release_diagnostic_unknown_recurrence_marker', 'args' => array()),
            ),
        ),
    ), false);
    echo json_encode(array('malformed_cron_fixture' => true)), "\n";
} elseif ($mode === 'hide_plugin_root') {
    $pluginRoot = rtrim((string) WP_PLUGIN_DIR, '/\\') . '/delnavazan-platform';
    $hiddenRoot = $pluginRoot . '-hidden';
    dzn_release_diagnostic_runtime_assert(is_link($pluginRoot) || file_exists($pluginRoot), 'plugin root link missing');
    dzn_release_diagnostic_runtime_assert(!file_exists($hiddenRoot) && !is_link($hiddenRoot), 'hidden plugin root already present');
    dzn_release_diagnostic_runtime_assert(rename($pluginRoot, $hiddenRoot), 'could not hide plugin root');
    echo json_encode(array('plugin_root_hidden' => true)), "\n";
} else {
    fwrite(STDERR, "Unknown release diagnostic runtime mode.\n");
    exit(1);
}
