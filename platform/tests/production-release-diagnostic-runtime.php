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
} elseif ($mode === 'availability_fixture') {
    $now = gmdate('Y-m-d H:i:s');
    $teacherId = 424242;
    $wpdb->query($wpdb->prepare("DELETE FROM {$p}teacher_availability_rules WHERE teacher_id=%d", $teacherId));
    $wpdb->query($wpdb->prepare("DELETE FROM {$p}teacher_availability_profiles WHERE teacher_id=%d", $teacherId));
    $wpdb->query($wpdb->prepare("DELETE FROM {$p}teacher_availability_instrument_states WHERE teacher_id=%d", $teacherId));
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
    );
    foreach ($rules as $index => $rule) {
        $inserted = $wpdb->insert($p . 'teacher_availability_rules', array(
            'profile_id' => $profileId, 'teacher_id' => $teacherId, 'instrument_id' => 7,
            'weekday' => $rule[0], 'local_start_time' => $rule[1], 'local_end_time' => $rule[2],
            'state' => $rule[3], 'timezone' => $rule[5], 'status' => $rule[4], 'version' => 1,
            'reason_code' => $rule[4] === 'inactive' ? 'teacher_self_service_schedule' : null,
            'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
        ));
        dzn_release_diagnostic_runtime_assert($inserted !== false, 'availability rule fixture failed: ' . $index . ' ' . $wpdb->last_error);
    }
    $stateInserted = $wpdb->insert($p . 'teacher_availability_instrument_states', array(
        'teacher_id' => $teacherId, 'instrument_id' => 7, 'status' => 'active', 'version' => 1,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_release_diagnostic_runtime_assert($stateInserted !== false, 'availability instrument state fixture failed: ' . $wpdb->last_error);
    echo json_encode(array('availability_fixture' => true, 'profile_id' => $profileId, 'rule_count' => count($rules))), "\n";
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
