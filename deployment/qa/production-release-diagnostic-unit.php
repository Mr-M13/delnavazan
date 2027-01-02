<?php
/**
 * Pure output contract for the read-only production release diagnostic.
 *
 * The WordPress/WP-CLI surface is replaced with deterministic read-only stubs. No database,
 * provider, cron event, notification or booking is touched.
 */
namespace {
    $GLOBALS['dzn_diag_mode'] = getenv('DZN_DIAG_UNIT_MODE') ?: 'default';
    if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'operational_verification') {
        putenv('DZN_DIAGNOSTIC_STUDENT_REFERENCE=DZN-STU-000035');
        putenv('DZN_DIAGNOSTIC_OPERATOR_USER_ID=77');
        if (getenv('DZN_DIAG_OPERATOR_OVERRIDE') !== false) putenv('DZN_DIAGNOSTIC_OPERATOR_USER_ID=' . getenv('DZN_DIAG_OPERATOR_OVERRIDE'));
    }
    if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_active') {
        putenv('DZN_DIAGNOSTIC_EXPOSURE_START_UTC=2027-01-01T00:00:00Z');
    }
    $GLOBALS['dzn_diag_wp_salt_calls'] = 0;
    $GLOBALS['dzn_diag_wp_cron_array_calls'] = 0;
    $GLOBALS['dzn_diag_removed_actions'] = array();
    $GLOBALS['dzn_diag_recovery_constructor_calls'] = 0;
    $GLOBALS['dzn_diag_recovery_isolated_calls'] = 0;
    $GLOBALS['dzn_diag_recovery_legacy_calls'] = 0;
    $GLOBALS['dzn_diag_decrypt_calls'] = array(
        'google_workspace_oauth_service_configured' => 0,
        'provider_reference_vault_open' => 0,
        'integration_settings_verified' => 0,
        'integration_settings_value' => 0,
        'meta_whatsapp_send_ready' => 0,
        'meta_whatsapp_webhook_ready' => 0,
        'notification_runtime_configured' => 0,
    );
}

namespace Delnavazan\Platform\Integrations\GoogleWorkspace {
    require_once __DIR__ . '/../../platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceFeatureFlags.php';
    require_once __DIR__ . '/../../platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceWorker.php';

    if (!class_exists(__NAMESPACE__ . '\\GoogleWorkspaceOAuthService')) {
        class GoogleWorkspaceOAuthService {
            public static function configured(): bool {
                $GLOBALS['dzn_diag_decrypt_calls']['google_workspace_oauth_service_configured']++;
                return true;
            }
        }
    }
}

namespace Delnavazan\Platform\Core\Application {
    final class ProviderReferenceVault {
        public function open(string $kind, int $mappingId, object|array $row): array {
            $GLOBALS['dzn_diag_decrypt_calls']['provider_reference_vault_open']++;
            $row = (array) $row;
            if ((string) ($row['ciphertext'] ?? '') === 'malformed') {
                throw new \RuntimeException('provider_reference_authentication_failed');
            }
            return array(
                'provider_object_reference' => 'event-' . $mappingId,
                'join_uri_reference' => 'https://meet.google.com/abc-defg-hij',
                'space_name' => 'spaces/abc-defg-hij',
                'space_origin' => (string) ($row['ciphertext'] ?? 'app'),
            );
        }
    }
    final class IntegrationSettingsService {
        public function verified(string $provider): bool {
            $GLOBALS['dzn_diag_decrypt_calls']['integration_settings_verified']++;
            return $provider === 'sms_ir';
        }
        public function value(string $provider, string $field): string {
            $GLOBALS['dzn_diag_decrypt_calls']['integration_settings_value']++;
            return '';
        }
    }
    final class ProviderEvidenceSystemActor {
        public static function isConfigured(): bool { return ($GLOBALS['dzn_diag_mode'] ?? 'default') === 'edges'; }
    }
    final class CanonicalAttendanceSettlementSystemActor {
        public static function isConfigured(): bool { return ($GLOBALS['dzn_diag_mode'] ?? 'default') === 'edges'; }
    }
    if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'legacy_booking_recovery') {
        final class BookingRecoveryAuditService {
            public function __construct() { $GLOBALS['dzn_diag_recovery_constructor_calls']++; }
            public function inconsistent(int $limit = 200): array {
                $GLOBALS['dzn_diag_recovery_legacy_calls']++;
                return array();
            }
        }
    } else {
        final class BookingRecoveryAuditService {
            public function __construct() { $GLOBALS['dzn_diag_recovery_constructor_calls']++; }
            public function inconsistent(int $limit = 200): array {
                $GLOBALS['dzn_diag_recovery_legacy_calls']++;
                return array();
            }
            public function inconsistentWithoutOrganizerHealth(int $limit = 200): array {
                $GLOBALS['dzn_diag_recovery_isolated_calls']++;
                return array();
            }
        }
    }
}

namespace Delnavazan\Platform\Core\Application {
    if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'legacy_attendance_service') {
        final class CanonicalAttendanceReviewQueueReadService {
            public function __construct(?object $repository = null, ?string $timezone = null) {}
            public function queue(array $filters = array(), int $limit = 100, string $returnUrl = ''): array { return array(); }
            public function timezone(): string { return 'Australia/Brisbane'; }
        }
    }
}

namespace Delnavazan\Platform\Integrations\Notifications {
    final class MetaWhatsAppConfiguration {
        public function __construct(private object $settings) {}
        public function sendReady(): bool {
            $GLOBALS['dzn_diag_decrypt_calls']['meta_whatsapp_send_ready']++;
            return true;
        }
        public function webhookReady(): bool {
            $GLOBALS['dzn_diag_decrypt_calls']['meta_whatsapp_webhook_ready']++;
            return false;
        }
    }
    final class NotificationRuntimeFactory {
        public static function configured(): bool {
            $GLOBALS['dzn_diag_decrypt_calls']['notification_runtime_configured']++;
            return true;
        }
    }
    final class NotificationWorkerBootstrap {
        public const HOOK = 'dzn_notification_dispatch';
    }
}

namespace Delnavazan\Platform\Integrations\Notifications\Rules {
    final class NotificationRuleDispatchWorker {
        public const HOOK = 'dzn_notification_rule_dispatch';
    }
}

namespace {
    defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');

    $GLOBALS['dzn_diag_options'] = array(
        'active_plugins' => array('delnavazan-platform/delnavazan-platform.php', 'updraftplus/updraftplus.php'),
        'updraftplus' => array(
            'updraft_service' => array('googledrive'),
            'updraft_interval' => 'weekly',
            'updraft_interval_database' => 'daily',
            'updraft_retain' => '2',
            'updraft_retain_db' => '4',
            'updraft_incremental' => '0',
            'updraft_include_plugins' => '1',
            'updraft_include_themes' => '1',
            'updraft_include_uploads' => '1',
            'updraft_include_others' => '1',
            'updraft_include_wpcore' => '0',
            'updraft_include_muplugins' => '1',
            'updraft_include_wpconfig' => '1',
            'updraft_include_more_path' => array('/secret/updraft-additional-path'),
            'updraft_include_uploads_exclude' => array('secret-updraft-exclude-path'),
            'updraft_encryptionphrase' => 'secret-updraft-encryption-passphrase',
            'updraft_gdrive_folder' => 'secret-gdrive-folder-name',
            'updraft_gdrive_token' => 'secret-gdrive-token',
        ),
        'updraft_backup_history' => array(
            '1790000000' => array(
                'service' => array('googledrive'),
                'status' => 'finished',
                'db' => '1',
                'files' => '1',
                'db_size' => 1234,
                'files_size' => 5678,
                'nonce' => 'secret-updraft-history-nonce',
            ),
            'not-a-timestamp' => array('status' => 'secret-malformed-history'),
        ),
        'updraftplus-addons_options' => array(
            'email' => 'secret-licence-email@example.invalid',
            'password' => 'secret-licence-password',
            'updraft_licence' => 'secret-licence-key',
            'status' => 'active',
            'expires' => 1893456000,
        ),
        'updraft_last_backup' => 'secret-updraft-last-backup-value',
        'stylesheet' => 'delnavazan-theme',
        'dzn_platform_schema_version' => '58',
        'dzn_platform_completed_migrations' => array('052_payment_plan_choice'),
        'dzn_replacement_system_user_id' => 0,
        'dzn_reschedule_system_user_id' => 0,
        'dzn_reschedule_calendar_system_user_id' => 0,
        'dzn_worker_health_dzn_google_meet_classroom_worker' => array(
            'last_started_at' => 1790000000,
            'last_heartbeat_at' => 1790000060,
            'last_success_at' => 1790000080,
            'last_failure_at' => 0,
            'last_outcome' => 'success',
            'last_failure_error_code' => '',
            'consecutive_failures' => 0,
            'active_runs' => array(),
            'timed_out_runs' => array(),
        ),
        'dzn_worker_health_io_dzn_google_meet_classroom_worker_' . substr(hash('sha256', 'dzn_google_meet_classroom_worker'), 0, 8) => array(
            'at' => 1790000000,
            'code' => 'worker_health_write_failed',
        ),
        'dzn_notification_rule_cutover' => array(
            'booking.confirmed.student' => true,
            'lesson.reminder.student' => false,
            'not a valid event key!' => true,
        ),
        'dzn_worker_health_dzn_notification_dispatch' => array(
            'last_started_at' => 1790000100,
            'last_heartbeat_at' => 1790000110,
            'last_success_at' => 1790000120,
            'last_failure_at' => 0,
            'last_outcome' => 'success',
            'last_failure_error_code' => '',
            'consecutive_failures' => 0,
            'active_runs' => array(),
            'timed_out_runs' => array(),
        ),
        'dzn_worker_health_io_dzn_notification_dispatch_' . substr(hash('sha256', 'dzn_notification_dispatch'), 0, 8) => array(
            'at' => 1790000100,
            'code' => 'worker_health_write_failed',
        ),
        'dzn_financial_reconciliation_cursors' => array('unmatched' => 12, 'secret-provider-text' => 'hidden'),
        'dzn_integration_settings_v1' => array(
            'google' => array(
                'client_id' => 'unit-google-client-id',
                'client_secret' => 'v1:' . base64_encode(str_repeat('g', 64)),
            ),
            'sms_ir' => array(
                'api_key' => 'v1:' . base64_encode(str_repeat('s', 64)),
                'sender_id' => 'unit-sender',
                'endpoint' => 'https://sms.example.invalid',
            ),
            'whatsapp' => array(
                'phone_number_id' => 'unit-phone-number-id',
                'access_token' => 'v1:' . base64_encode(str_repeat('w', 64)),
                'app_secret' => 'v1:' . base64_encode(str_repeat('a', 64)),
                'verify_token' => 'v1:' . base64_encode(str_repeat('v', 64)),
                'graph_api_version' => 'v23.0',
            ),
        ),
        'dzn_integration_test_sms_ir' => array('state' => 'success'),
        'dzn_worker_health_dzn_notification_rule_dispatch' => array(
            'last_started_at' => 1790000200,
            'last_heartbeat_at' => 1790000210,
            'last_success_at' => 0,
            'last_failure_at' => 1790000220,
            'last_outcome' => 'failed',
            'last_failure_error_code' => 'provider_error',
            'consecutive_failures' => 2,
            'active_runs' => array(array('started_at' => 1790000200)),
            'timed_out_runs' => array(array('started_at' => 1790000100)),
        ),
    );
    if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_active') {
        $GLOBALS['dzn_diag_options']['dzn_bcp_001_suspension'] = array(
            'version' => 3,
            'suspensions' => array(
                array(
                    'id' => 'BCP-20270102T120000Z-abcd1234',
                    'started_at_utc' => '2027-01-02 12:00:00',
                    'started_by' => 7,
                    'start_note' => 'Iran blackout emergency <script>alert(1)</script> unit-start-note',
                    'reopened_at_utc' => null,
                    'reopened_by' => null,
                    'reopen_note' => '',
                    'grace_days' => 7,
                    'grace_until_utc' => null,
                    'exemptions' => array(
                        '19' => array(
                            'teacher_id' => 19,
                            'authorised_by' => 7,
                            'authorised_at_utc' => '2027-01-02 12:05:00',
                            'note' => 'Connectivity confirmed unit-exemption-note',
                        ),
                    ),
                ),
            ),
        );
    } elseif (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_corrupt') {
        $GLOBALS['dzn_diag_options']['dzn_bcp_001_suspension'] = 'unit-raw-bcp-secret-marker';
    } elseif (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'edges') {
        $GLOBALS['dzn_diag_options']['dzn_platform_migration_lock'] = '';
        $GLOBALS['dzn_diag_options']['dzn_financial_reconciliation_cursors'] = array();
    } elseif (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'options_absent') {
        unset($GLOBALS['dzn_diag_options']['dzn_financial_reconciliation_cursors']);
    } elseif (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'options_malformed') {
        $GLOBALS['dzn_diag_options']['dzn_financial_reconciliation_cursors'] = 'not-an-array';
    } elseif (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'hardening') {
        $GLOBALS['dzn_diag_options']['dzn_platform_schema_version'] = '58-malformed<script>alert(1)</script>';
    }
    $GLOBALS['dzn_diag_cron'] = array(
        time() + 300 => array(
            'dzn_google_meet_classroom_worker' => array(
                time() + 300 => array('schedule' => 'dzn_five_minutes', 'args' => array()),
            ),
            'dzn_post_intro_activation_dispatch' => array(
                time() + 600 => array('schedule' => 'dzn_five_minutes', 'args' => array()),
            ),
            'dzn_notification_dispatch' => array(
                time() + 300 => array('schedule' => 'dzn_two_minutes', 'args' => array()),
            ),
            'dzn_notification_rule_dispatch' => array(
                time() + 120 => array('schedule' => 'dzn_two_minutes', 'args' => array()),
            ),
        ),
    );
    $dznCronMode = $GLOBALS['dzn_diag_mode'] ?? 'default';
    if ($dznCronMode === 'legacy_cron') {
        $GLOBALS['dzn_diag_options']['cron'] = $GLOBALS['dzn_diag_cron'];
    } elseif ($dznCronMode === 'unknown_recurrence_cron') {
        $dznUnknownCron = array('version' => 2) + $GLOBALS['dzn_diag_cron'];
        foreach ($dznUnknownCron as $cronTs => $cronEvents) {
            if (!is_array($cronEvents) || !isset($cronEvents['dzn_google_meet_classroom_worker'])) continue;
            foreach ($cronEvents['dzn_google_meet_classroom_worker'] as $eventKey => $event) {
                $dznUnknownCron[$cronTs]['dzn_google_meet_classroom_worker'][$eventKey]['schedule'] = 'unit_unknown_recurrence_secret';
            }
        }
        $GLOBALS['dzn_diag_options']['cron'] = $dznUnknownCron;
    } elseif ($dznCronMode === 'third_party_cron') {
        $dznThirdPartyCron = array('version' => 2) + $GLOBALS['dzn_diag_cron'];
        $dznThirdPartyCron[time() + 420] = array(
            'ThirdParty/Plugin:Hook@v2' => array(
                'third-party-event' => array('schedule' => 'third_party_custom_interval', 'args' => array()),
            ),
        );
        $dznThirdPartyCron[time() + 425] = array(
            'dzn_notification_rule_dispatch' => array(
                'third-party-notification-custom' => array('schedule' => 'third_party_custom_interval', 'args' => array()),
            ),
        );
        $GLOBALS['dzn_diag_options']['cron'] = $dznThirdPartyCron;
    } elseif ($dznCronMode === 'malformed_cron') {
        $GLOBALS['dzn_diag_options']['cron'] = array(
            'version' => 2,
            0 => array(
                'dzn_google_meet_classroom_worker' => array(
                    'bad-epoch' => array('schedule' => 'dzn_five_minutes', 'args' => array()),
                ),
            ),
            'not-a-timestamp' => array(
                'dzn_google_meet_classroom_worker' => array(
                    'bad-text' => array('schedule' => 'unit_unknown_recurrence_secret', 'args' => array()),
                ),
            ),
            time() + 300 => array(
                'dzn_notification_dispatch' => array(
                    'bad-valid' => array('schedule' => 'dzn_two_minutes', 'args' => array()),
                ),
            ),
        );
    } elseif ($dznCronMode === 'malformed_root_cron') {
        $GLOBALS['dzn_diag_options']['cron'] = 'unit_root_secret_marker';
    } elseif ($dznCronMode === 'malformed_structure_cron') {
        $dznMalformedStructureCron = array('version' => 2);
        $dznMalformedStructureCron[time() + 100] = 'unit_invalid_bucket_secret';
        $dznMalformedStructureCron[time() + 101] = array();
        $dznMalformedStructureCron[time() + 102] = array(
            '' => array('empty-hook' => array('schedule' => 'dzn_five_minutes', 'args' => array())),
            "unit_control_secret\x01hook" => array('control-hook' => array('schedule' => 'dzn_five_minutes', 'args' => array())),
            "unit_c1_secret\xC2\x85hook" => array('c1-hook' => array('schedule' => 'dzn_five_minutes', 'args' => array())),
            "unit_invalid_utf8_secret\xC3\x28hook" => array('utf8-hook' => array('schedule' => 'dzn_five_minutes', 'args' => array())),
            str_repeat('o', 192) => array('overlong-hook' => array('schedule' => 'dzn_five_minutes', 'args' => array())),
            '   ' => array('whitespace-hook' => array('schedule' => 'dzn_five_minutes', 'args' => array())),
            'unit_invalid_shape_scalar_secret' => 'not-an-event-list',
            'unit_invalid_shape_empty_secret' => array(),
            'unit_invalid_shape_list_secret' => array('bad-event' => 'not-an-array'),
            'unit_missing_args_secret' => array('bad-event' => array('schedule' => 'dzn_five_minutes')),
            'unit_bad_args_secret' => array('bad-event' => array('schedule' => 'dzn_five_minutes', 'args' => 'not-an-array')),
            'dzn_notification_dispatch' => array(
                'bad-empty' => array('schedule' => '', 'args' => array()),
                'bad-null' => array('schedule' => null, 'args' => array()),
                'bad-int' => array('schedule' => 5, 'args' => array()),
            ),
        );
        $dznMalformedStructureCron[time() + 300] = array(
            'dzn_notification_dispatch' => array(
                'good-event' => array('schedule' => 'dzn_two_minutes', 'args' => array()),
            ),
        );
        $GLOBALS['dzn_diag_options']['cron'] = $dznMalformedStructureCron;
    } else {
        $GLOBALS['dzn_diag_options']['cron'] = array('version' => 2) + $GLOBALS['dzn_diag_cron'];
    }

    function get_option(string $key, mixed $default = false): mixed {
        return array_key_exists($key, $GLOBALS['dzn_diag_options'])
            ? $GLOBALS['dzn_diag_options'][$key]
            : $default;
    }
    function get_bloginfo(string $key = ''): string { return '6.4'; }
    function wp_is_maintenance_mode(): bool { return false; }
    $GLOBALS['dzn_diag_users'] = array(
        101 => (object) array('roles' => array('dzn_teacher')),
        102 => (object) array('roles' => array('subscriber')),
    );
    function get_user_by(string $field, int $id): object|false {
        if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'hardening') return false;
        return $GLOBALS['dzn_diag_users'][$id] ?? false;
    }
    function wp_salt(string $scheme = 'auth'): string {
        $GLOBALS['dzn_diag_wp_salt_calls']++;
        return 'unit-salt-' . $scheme;
    }
    function remove_action(string $hook, string $callback): void {
        $GLOBALS['dzn_diag_removed_actions'][] = $hook . ':' . $callback;
    }
    function user_can(int|object $user, string $capability): bool {
        if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'operational_verification') {
            $id = is_object($user) ? (int) ($user->ID ?? 0) : (int) $user;
            return $id === 77 && in_array($capability, array('dzn_manage_finance_statements', 'dzn_manage_teacher_statement_disbursements', 'dzn_view_finance_authority', 'dzn_manage_teacher_rates'), true);
        }
        if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_active') {
            $id = is_object($user) ? (int) ($user->ID ?? 0) : (int) $user;
            return $id === 7 && $capability === 'manage_options';
        }
        return false;
    }
    function get_userdata(int $id): object|false {
        if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'operational_verification' && $id === 77) {
            return (object) array('ID' => 77, 'user_status' => 0, 'roles' => array('subscriber'));
        }
        if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'operational_verification' && $id === 88) {
            return (object) array('ID' => 88, 'user_status' => 0, 'roles' => array('subscriber'));
        }
        if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_active' && $id === 7) {
            return (object) array('ID' => 7, 'user_status' => 0, 'roles' => array('administrator'));
        }
        return false;
    }
    function get_current_user_id(): int { return 0; }
    function has_action(string $hook): int|false {
        return in_array($hook, array('dzn_google_meet_classroom_worker', 'dzn_notification_dispatch', 'dzn_notification_rule_dispatch'), true) ? 10 : false;
    }
    function _get_cron_array(): array {
        $GLOBALS['dzn_diag_wp_cron_array_calls']++;
        return $GLOBALS['dzn_diag_cron'];
    }

    final class DznDiagnosticWpdb {
        public string $prefix = 'wp_';
        public string $options = 'wp_options';
        public string $usermeta = 'wp_usermeta';
        public string $last_error = '';
        public bool $suppress = false;
        public function suppress_errors(bool $suppress = true): bool {
            $old = $this->suppress;
            $this->suppress = $suppress;
            return $old;
        }
        public function prepare(string $sql, mixed ...$args): string {
            if (str_contains($sql, 'FROM wp_options WHERE option_name') && isset($args[0])) {
                return $sql . ' [[OPTION:' . (string) $args[0] . ']]';
            }
            return $sql;
        }
        public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }
        public function get_var(string $sql): mixed {
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_active') {
                if (str_contains($sql, 'booking_request_waiting_entries')) return 1;
                if (str_contains($sql, "resolution_state='waiting_list'")) return 3;
                if (str_contains($sql, 'canonical_lesson_presumed_completed')) return 1;
                if (str_contains($sql, "l.record_model='legacy_phase1' AND l.status='completed'")) return 1;
                if (str_contains($sql, 'booking_request_intro_outcomes')) return str_contains($sql, "source='automatic_completion'") ? 1 : 2;
                if (str_contains($sql, 'canonical_attendance_cases WHERE occurrence_end_utc>=%s')) return 1;
                if (str_contains($sql, 'commercial_offers WHERE expires_at>=%s')) return 2;
                if (str_contains($sql, 'canonical_continuation_reservations WHERE expires_at>=%s')) return 2;
                if (str_contains($sql, 'finance_lesson_snapshots WHERE created_at>=%s')) return 1;
            }
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_failed_reads'
                && (str_contains($sql, "s.status='active' AND s.archived_at IS NULL")
                    || str_contains($sql, 'FROM wp_dzn_portal_notifications'))) {
                $this->last_error = 'Simulated database error: raw SQL detail must never be printed';
                return null;
            }
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'failed_reads'
                && (str_contains($sql, 'commercial_payment_evidence')
                    || str_contains($sql, 'commercial_exceptions')
                    || str_contains($sql, 'finance_exceptions')
                    || str_contains($sql, 'commercial_commands')
                    || str_contains($sql, 'canonical_attendance_cases')
                    || str_contains($sql, 'payment_provider_objects')
                    || (str_contains($sql, 'teacher_principal_links') && str_contains($sql, 't.wordpress_user_id'))
                    || str_contains($sql, 'option_name'))) {
                $this->last_error = 'Simulated database error: raw SQL detail must never be printed';
                return null;
            }
            if (str_contains($sql, '[[OPTION:')) {
                if (preg_match('/\[\[OPTION:([a-z0-9_]+)\]\]/', $sql, $optionMatch) !== 1) return null;
                return array_key_exists($optionMatch[1], $GLOBALS['dzn_diag_options']) ? $optionMatch[1] : null;
            }
            if (str_contains($sql, 'notification_rule_events')) {
                if (str_contains($sql, 'INTERVAL 60 MINUTE')) return 5;
                if (str_contains($sql, 'INTERVAL 15 MINUTE')) return 4;
            }
            if (str_contains($sql, 'notification_rule_deliveries')) {
                if (str_contains($sql, 'state IN (\'suppressed\',\'cancelled\')')) return 7;
                if (str_contains($sql, 'next_attempt_at > UTC_TIMESTAMP()')) return 6;
                if (str_contains($sql, 'next_attempt_at<=UTC_TIMESTAMP()')) return 2;
                if (str_contains($sql, 'INTERVAL 15 MINUTE')) return 1;
                if (str_contains($sql, 'scheduled_for<=UTC_TIMESTAMP()')) return 3;
            }
            if (str_contains($sql, 'platform_outbox') && str_contains($sql, 'notification_id IS NOT NULL') && str_contains($sql, 'status=\'pending\'')) {
                return str_contains($sql, 'INTERVAL 60 MINUTE') ? 2 : 1;
            }
            if (str_contains($sql, 'notification_attempts')) {
                if (str_contains($sql, 'leased_at < UTC_TIMESTAMP()')) return 1;
                if (str_contains($sql, 'lease_expires_at<=UTC_TIMESTAMP()')) return 2;
            }
            if (str_contains($sql, 'notification_deliveries')) {
                if (str_contains($sql, 'applied=0')) return 4;
                if (str_contains($sql, 'occurred_at>=UTC_TIMESTAMP()')) return 6;
            }
            if (str_contains($sql, 'notifications WHERE')) {
                if (str_contains($sql, "state='suppressed'")) return 4;
                if (str_contains($sql, 'state IN (\'pending\',\'scheduled\',\'queued\')')) {
                    return str_contains($sql, 'INTERVAL 60 MINUTE') ? 3 : 2;
                }
            }
            if (str_contains($sql, 'commercial_payment_evidence')) {
                if (str_contains($sql, "processing_state='unmatched'")) return 2;
                if (str_contains($sql, "processing_state='deferred'")) return 1;
                if (str_contains($sql, "processing_state='rejected'")) return 3;
                if (str_contains($sql, "processing_state='reversed'")) return 5;
                if (str_contains($sql, 'reason_code IS NULL')) return 1;
            }
            if (str_contains($sql, 'commercial_exceptions') && str_contains($sql, "reason_code='financial_reconciliation_pending'")) return 6;
            if (str_contains($sql, 'canonical_attendance_cases') && str_contains($sql, "state='settlement_pending'")) return 7;
            if (str_contains($sql, 'teacher_principal_links') && str_contains($sql, 't.wordpress_user_id')) return 1;
            if (str_contains($sql, 'payment_provider_objects') && str_contains($sql, "canonical_kind='intro_obligation'")) {
                return ($GLOBALS['dzn_diag_mode'] ?? 'default') === 'edges' ? 4 : 0;
            }
            return str_contains($sql, 'COUNT(*)') ? 0 : null;
        }
        public function get_row(string $sql, mixed $mode = null): ?array {
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_failed_reads'
                && str_contains($sql, 'booking_request_confirmations')
                && str_contains($sql, 'pending_projection')) {
                $this->last_error = 'Simulated database error: raw SQL detail must never be printed';
                return null;
            }
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'operational_verification'
                && str_contains($sql, 'FROM wp_dzn_students WHERE reference_code')) {
                return array(
                    'id' => 35,
                    'reference_code' => 'DZN-STU-000035',
                    'status' => 'active',
                    'archived_at' => null,
                    'created_at' => '2026-11-01 10:00:00',
                );
            }
            if (str_contains($sql, 'telnyx_events') && str_contains($sql, 'SUM(replay_count)')) {
                return array('total_replays' => 3, 'replayed_events' => 2);
            }
            if (str_contains($sql, 'meet_workspace_connections')) {
                return array(
                    'id' => 4,
                    'connection_state' => 'connected',
                    'identity_state' => 'verified',
                    'last_checked_at' => '2026-11-05 01:00:00',
                    'failure_reason_code' => null,
                );
            }
            if (str_contains($sql, 'meet_workspace_credentials')) {
                return array('state' => 'active', 'valid_until_utc' => gmdate('Y-m-d H:i:s', time() + 3600));
            }
            if (str_contains($sql, 'booking_request_confirmations c')) {
                return array(
                    'id' => 9,
                    'confirmation_state' => 'failed',
                    'starts_at_utc' => '2026-11-05 05:45:00',
                    'ends_at_utc' => '2026-11-05 06:15:00',
                    'schedule_timezone' => 'Asia/Tehran',
                    'confirmation_failure_reason_code' => 'meet_cohost_assignment_blocked',
                    'attempt_count' => 6,
                    'next_attempt_at' => null,
                    'confirmation_updated_at' => '2026-11-05 01:30:00',
                    'classroom_id' => 901,
                    'classroom_state' => 'blocked',
                    'cohost_state' => 'blocked',
                    'cohost_error_code' => 'meet_cohost_assignment_refused',
                    'classroom_failure_reason_code' => 'meet_cohost_assignment_blocked',
                    'classroom_updated_at' => '2026-11-05 01:29:00',
                    'join_reference_present' => 0,
                    'reference_present' => 1,
                );
            }
            return null;
        }
        public function get_col(string $sql): array {
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'failed_reads'
                && str_contains($sql, 'teacher_principal_links')) {
                $this->last_error = 'Simulated database error: raw SQL detail must never be printed';
                return array();
            }
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'operational_verification' && str_contains($sql, 'FROM wp_usermeta')) {
                if ((getenv('DZN_DIAG_FINANCE_CASE') ?: 'default') === 'operator_truncated') return array_merge(array(77, 88), range(100, 1099));
                return array(77, 88);
            }
            if (str_contains($sql, 'teacher_principal_links l')) return array(101, 102);
            return array();
        }
        public function get_results(string $sql, mixed $mode = null): array {
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_active') {
                if (str_contains($sql, "WHERE aggregate_type='bcp_suspension' GROUP BY event_type")) {
                    return array(
                        array('event_type' => 'bcp_suspension.started', 'total' => 1, 'newest_utc' => '2027-01-02 12:00:00'),
                        array('event_type' => 'bcp_suspension.teacher_exempted', 'total' => 1, 'newest_utc' => '2027-01-02 12:05:00'),
                    );
                }
                if (str_contains($sql, "WHERE aggregate_type='bcp_suspension' ORDER BY id DESC")) {
                    return array(
                        array(
                            'id' => 22, 'aggregate_id' => 0, 'event_type' => 'bcp_suspension.teacher_exempted', 'actor_type' => 'administrator', 'actor_id' => 7,
                            'reason_code' => 'bcp_teacher_exempted', 'occurred_at' => '2027-01-02 12:05:00',
                            'safe_detail' => json_encode(array('suspension_id' => 'BCP-20270102T120000Z-abcd1234', 'teacher_id' => 19, 'authorised_at_utc' => '2027-01-02 12:05:00', 'note' => 'Connectivity confirmed unit-exemption-note', 'ignored_secret' => 'unit-secret-audit-detail')),
                        ),
                        array(
                            'id' => 21, 'aggregate_id' => 0, 'event_type' => 'bcp_suspension.started', 'actor_type' => 'administrator', 'actor_id' => 7,
                            'reason_code' => 'bcp_suspension_started', 'occurred_at' => '2027-01-02 12:00:00',
                            'safe_detail' => json_encode(array('suspension_id' => 'BCP-20270102T120000Z-abcd1234', 'started_at_utc' => '2027-01-02 12:00:00', 'note' => 'Iran blackout emergency <script>alert(1)</script> unit-start-note')),
                        ),
                    );
                }
                if (str_contains($sql, 'record_model=\'canonical_term_lesson_v1\'') && str_contains($sql, 'LIMIT 501')) {
                    return array(
                        array('lesson_id' => 501, 'lesson_reference' => 'DZN-LSN-501', 'teacher_id' => 15, 'teacher_reference' => 'DZN-TCH-15', 'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'course_id' => 3, 'course_reference' => 'DZN-CRS-3', 'lesson_type' => 'standard', 'canonical_sequence' => 4, 'starts_at_utc' => '2027-01-03 10:00:00', 'ends_at_utc' => '2027-01-03 10:30:00', 'schedule_timezone' => 'Asia/Tehran'),
                        array('lesson_id' => 502, 'lesson_reference' => 'DZN-LSN-502', 'teacher_id' => 19, 'teacher_reference' => 'DZN-TCH-19', 'student_id' => 36, 'student_reference' => 'DZN-STU-000036', 'course_id' => 4, 'course_reference' => 'DZN-CRS-4', 'lesson_type' => 'standard', 'canonical_sequence' => 2, 'starts_at_utc' => '2027-01-03 12:00:00', 'ends_at_utc' => '2027-01-03 12:30:00', 'schedule_timezone' => 'Asia/Tehran'),
                    );
                }
                if (str_contains($sql, "l.record_model='legacy_phase1' AND l.status='scheduled'")) {
                    return array(
                        array('lesson_id' => 601, 'lesson_reference' => 'DZN-LSN-601', 'teacher_id' => 15, 'teacher_reference' => 'DZN-TCH-15', 'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'course_id' => 3, 'course_reference' => 'DZN-CRS-3', 'lesson_type' => 'standard', 'starts_at_utc' => '2027-01-04 10:00:00', 'ends_at_utc' => '2027-01-04 10:30:00', 'schedule_timezone' => 'Asia/Tehran'),
                    );
                }
                if (str_contains($sql, 'FROM wp_dzn_booking_request_confirmations c') && str_contains($sql, 'LIMIT 501')) {
                    return array(
                        array('confirmation_id' => 71, 'booking_request_id' => 81, 'request_reference' => 'DZN-REQ-81', 'teacher_id' => 15, 'teacher_reference' => 'DZN-TCH-15', 'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'state' => 'confirmed', 'starts_at_utc' => '2027-01-03 08:00:00', 'ends_at_utc' => '2027-01-03 08:30:00', 'schedule_timezone' => 'Asia/Tehran'),
                        array('confirmation_id' => 72, 'booking_request_id' => 82, 'request_reference' => 'DZN-REQ-82', 'teacher_id' => 19, 'teacher_reference' => 'DZN-TCH-19', 'student_id' => 36, 'student_reference' => 'DZN-STU-000036', 'state' => 'confirmed', 'starts_at_utc' => '2027-01-03 09:00:00', 'ends_at_utc' => '2027-01-03 09:30:00', 'schedule_timezone' => 'Asia/Tehran'),
                    );
                }
                if (str_contains($sql, 'booking_request_waiting_entries') && str_contains($sql, 'GROUP BY state')) {
                    return array(array('label' => 'active', 'total' => 1));
                }
                if (str_contains($sql, 'FROM wp_dzn_booking_request_waiting_entries w')) {
                    return array(array('id' => 9, 'booking_request_id' => 91, 'request_reference' => 'DZN-REQ-91', 'retired_reason_code' => 'terminal_offer_window_closed', 'state' => 'active', 'retired_at' => '2027-01-01 10:00:00', 'reactivated_at' => null, 'original_local_date' => '2027-01-08', 'original_local_start_time' => '18:00:00', 'original_timezone' => 'Asia/Tehran'));
                }
                if (str_contains($sql, 'canonical_lesson_lifecycle_events ev') && str_contains($sql, 'LIMIT 201')) {
                    return array(array('lesson_id' => 701, 'lesson_reference' => 'DZN-LSN-701', 'teacher_id' => 15, 'teacher_reference' => 'DZN-TCH-15', 'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'course_id' => 3, 'course_reference' => 'DZN-CRS-3', 'lesson_type' => 'standard', 'completed_at' => '2027-01-01 12:35:00', 'starts_at_utc' => '2027-01-01 12:00:00', 'ends_at_utc' => '2027-01-01 12:30:00', 'completion_reason' => 'canonical_lesson_presumed_completed', 'occurred_at' => '2027-01-01 12:35:00'));
                }
                if (str_contains($sql, "l.record_model='legacy_phase1' AND l.status='completed'") && str_contains($sql, 'LIMIT 201')) {
                    return array(array('lesson_id' => 702, 'lesson_reference' => 'DZN-LSN-702', 'teacher_id' => 16, 'teacher_reference' => 'DZN-TCH-16', 'student_id' => 36, 'student_reference' => 'DZN-STU-000036', 'course_id' => 4, 'course_reference' => 'DZN-CRS-4', 'lesson_type' => 'standard', 'completed_at' => '2027-01-01 15:05:00', 'starts_at_utc' => '2027-01-01 15:00:00', 'ends_at_utc' => '2027-01-01 15:30:00'));
                }
                if (str_contains($sql, 'FROM wp_dzn_booking_request_intro_outcomes o') && str_contains($sql, 'LIMIT 201')) {
                    return array(
                        array('outcome_id' => 31, 'booking_request_id' => 81, 'request_reference' => 'DZN-REQ-81', 'confirmation_id' => 71, 'teacher_id' => 15, 'teacher_reference' => 'DZN-TCH-15', 'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'outcome' => 'delivered', 'source' => 'automatic_completion', 'occurred_at' => '2027-01-01 08:30:00', 'recorded_at' => '2027-01-01 08:40:00', 'confirmation_starts_at_utc' => '2027-01-01 08:00:00', 'confirmation_ends_at_utc' => '2027-01-01 08:30:00'),
                        array('outcome_id' => 32, 'booking_request_id' => 82, 'request_reference' => 'DZN-REQ-82', 'confirmation_id' => 72, 'teacher_id' => 19, 'teacher_reference' => 'DZN-TCH-19', 'student_id' => 36, 'student_reference' => 'DZN-STU-000036', 'outcome' => 'delivered', 'source' => 'teacher_portal', 'occurred_at' => '2027-01-01 09:30:00', 'recorded_at' => '2027-01-01 09:40:00', 'confirmation_starts_at_utc' => '2027-01-01 09:00:00', 'confirmation_ends_at_utc' => '2027-01-01 09:30:00'),
                    );
                }
                if (str_contains($sql, 'FROM wp_dzn_canonical_attendance_cases c LEFT JOIN wp_dzn_teachers t') && str_contains($sql, 'LIMIT 201')) {
                    return array(array('case_id' => 41, 'lesson_id' => 701, 'teacher_id' => 15, 'teacher_reference' => 'DZN-TCH-15', 'state' => 'settled', 'occurrence_start_utc' => '2027-01-01 12:00:00', 'occurrence_end_utc' => '2027-01-01 12:30:00', 'updated_at' => '2027-01-01 12:40:00'));
                }
                if (str_contains($sql, 'FROM wp_dzn_commercial_offers o LEFT JOIN wp_dzn_students s') && str_contains($sql, 'LIMIT 101')) {
                    return array(
                        array('offer_id' => 51, 'reference_code' => 'DZN-OFF-51', 'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'state' => 'issued', 'currency' => 'TOM', 'amount_due_minor' => 1200000, 'expires_at' => '2027-01-01 18:00:00'),
                        array('offer_id' => 52, 'reference_code' => 'DZN-OFF-52', 'student_id' => 36, 'student_reference' => 'DZN-STU-000036', 'state' => 'accepted', 'currency' => 'TOM', 'amount_due_minor' => 1200000, 'expires_at' => '2027-01-01 19:00:00'),
                    );
                }
                if (str_contains($sql, 'FROM wp_dzn_canonical_continuation_reservations r') && str_contains($sql, 'LIMIT 101')) {
                    return array(
                        array('reservation_id' => 61, 'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'teacher_id' => 15, 'teacher_reference' => 'DZN-TCH-15', 'state' => 'released', 'starts_at_utc' => '2027-01-08 10:00:00', 'ends_at_utc' => '2027-01-08 10:30:00', 'expires_at' => '2027-01-01 20:00:00'),
                        array('reservation_id' => 62, 'student_id' => 36, 'student_reference' => 'DZN-STU-000036', 'teacher_id' => 19, 'teacher_reference' => 'DZN-TCH-19', 'state' => 'active', 'starts_at_utc' => '2027-01-08 12:00:00', 'ends_at_utc' => '2027-01-08 12:30:00', 'expires_at' => '2027-01-01 21:00:00'),
                    );
                }
                if (str_contains($sql, 'FROM wp_dzn_finance_lesson_snapshots fs') && str_contains($sql, 'LIMIT 101')) {
                    return array(array('snapshot_id' => 81, 'snapshot_reference' => 'DZN-FSN-81', 'lesson_id' => 701, 'lesson_reference' => 'DZN-LSN-701', 'teacher_id' => 15, 'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'occurrence_starts_at_utc' => '2027-01-01 12:00:00', 'occurrence_ends_at_utc' => '2027-01-01 12:30:00', 'created_at' => '2027-01-01 12:36:00', 'payability_disposition_at_capture' => 'pending'));
                }
            }
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_corrupt'
                && str_contains($sql, 'record_model=\'canonical_term_lesson_v1\'') && str_contains($sql, 'LIMIT 501')) {
                return array(array('lesson_id' => 501, 'lesson_reference' => 'DZN-LSN-501', 'teacher_id' => 15, 'teacher_reference' => 'DZN-TCH-15', 'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'course_id' => 3, 'course_reference' => 'DZN-CRS-3', 'lesson_type' => 'standard', 'canonical_sequence' => 4, 'starts_at_utc' => '2027-01-03 10:00:00', 'ends_at_utc' => '2027-01-03 10:30:00', 'schedule_timezone' => 'Asia/Tehran'));
            }
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'bcp_failed_reads'
                && (str_contains($sql, "s.status='active' AND s.archived_at IS NULL")
                    || str_contains($sql, 'FROM wp_dzn_portal_notifications')
                    || str_contains($sql, 'commercial_offer_obligations o'))) {
                $this->last_error = 'Simulated database error: raw SQL detail must never be printed';
                return array();
            }
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'operational_verification') {
                if (str_contains($sql, 'FROM wp_dzn_lessons l') && str_contains($sql, 'WHERE l.id=%d LIMIT 1')) {
                    $financeCase = getenv('DZN_DIAG_FINANCE_CASE') ?: 'default';
                    if ($financeCase === 'missing_lesson') return array();
                    return array(array(
                        'lesson_id' => 502, 'lesson_reference' => 'DZN-LSN-502', 'teacher_id' => 16, 'teacher_reference' => 'DZN-TCH-16',
                        'student_id' => 35, 'student_reference' => 'DZN-STU-000035', 'course_id' => 1, 'course_reference' => 'DZN-CRS-1',
                        'term_id' => null, 'enrolment_id' => null, 'record_model' => 'legacy_phase1', 'lifecycle_state' => null,
                        'status' => 'completed', 'lesson_type' => 'introductory', 'canonical_sequence' => 1,
                        'schedule_version_id' => 601,
                        'occurrence_starts_at_utc' => $financeCase === 'occurrence_missing' ? null : '2026-12-08 09:45:00',
                        'occurrence_ends_at_utc' => $financeCase === 'occurrence_missing' ? null : '2026-12-08 10:15:00',
                        'completed_at' => '2026-12-08 10:26:25', 'cancelled_at' => null, 'snapshot_present' => 0,
                        'payability_present' => 1, 'payability_disposition' => 'payable',
                    ));
                }
                if (str_contains($sql, 'FROM wp_dzn_finance_teacher_rates')) {
                    $financeCase = getenv('DZN_DIAG_FINANCE_CASE') ?: 'default';
                    if ($financeCase === 'rate_read_failed') { $this->last_error = 'Simulated database error: raw SQL detail must never be printed'; return array(); }
                    $teacherRate = array('id' => 9, 'reference_code' => 'RATE-9', 'teacher_id' => 16, 'scope_kind' => 'teacher', 'course_scope_id' => 0, 'compensation_basis' => 'per_session', 'amount_minor' => 100000, 'currency' => 'TOM', 'effective_from' => '2026-01-01 00:00:00', 'effective_until' => null, 'status' => 'active', 'rate_version' => 1, 'active_slot' => 1);
                    if ($financeCase === 'no_rate') return array();
                    if ($financeCase === 'invalid_rate') { $teacherRate['status'] = 'withdrawn'; $teacherRate['active_slot'] = null; $teacherRate['effective_until'] = null; return array($teacherRate); }
                    if ($financeCase === 'invalid_scope') { $teacherRate['course_scope_id'] = 1; return array($teacherRate); }
                    if ($financeCase === 'truncated') { $rows = array(); for ($i = 0; $i < 101; $i++) { $row = $teacherRate; $row['id'] = 9 + $i; $row['reference_code'] = 'RATE-' . (9 + $i); $row['rate_version'] = $i + 1; $row['active_slot'] = null; $rows[] = $row; } return $rows; }
                    if ($financeCase === 'withdrawn') { $teacherRate['status'] = 'withdrawn'; $teacherRate['active_slot'] = null; $teacherRate['effective_until'] = '2027-01-01 00:00:00'; return array($teacherRate); }
                    if ($financeCase === 'ambiguous') { $second = $teacherRate; $second['id'] = 10; $second['reference_code'] = 'RATE-10'; return array($teacherRate, $second); }
                    if ($financeCase === 'course') {
                        $courseRate = array('id' => 11, 'reference_code' => 'RATE-11', 'teacher_id' => 16, 'scope_kind' => 'teacher_course', 'course_scope_id' => 1, 'compensation_basis' => 'per_session', 'amount_minor' => 200000, 'currency' => 'TOM', 'effective_from' => '2026-01-01 00:00:00', 'effective_until' => null, 'status' => 'active', 'rate_version' => 1, 'active_slot' => 1);
                        $withdrawn = $courseRate; $withdrawn['id'] = 12; $withdrawn['reference_code'] = 'RATE-12'; $withdrawn['status'] = 'withdrawn'; $withdrawn['rate_version'] = 2; $withdrawn['active_slot'] = null; $withdrawn['effective_until'] = '2027-01-01 00:00:00';
                        return array($teacherRate, $courseRate, $withdrawn);
                    }
                    return array($teacherRate);
                }
                if (str_contains($sql, 'FROM wp_dzn_finance_lesson_snapshots WHERE lesson_id=%d LIMIT 1') || str_contains($sql, 'FROM wp_dzn_finance_snapshot_commands WHERE lesson_id=%d')) {
                    if ((getenv('DZN_DIAG_FINANCE_CASE') ?: 'default') === 'snapshot_read_failed') { $this->last_error = 'Simulated database error: raw SQL detail must never be printed'; return array(); }
                    return array();
                }
                if (str_contains($sql, 'finance_exceptions') && str_contains($sql, "state='open' AND reason_code='snapshot_missing_for_lesson'")) {
                    if ((getenv('DZN_DIAG_FINANCE_CASE') ?: 'default') === 'base_failed') { $this->last_error = 'Simulated database error: raw SQL detail must never be printed'; return array(); }
                    return array(
                        array('id' => 12, 'reference_code' => 'FINEX-12', 'reason_code' => 'snapshot_missing_for_lesson', 'severity' => 'blocking', 'state' => 'open', 'teacher_id' => 15, 'lesson_id' => null, 'statement_id' => null, 'snapshot_id' => null, 'summary' => 'A Lesson of the period has no Finance snapshot', 'safe_detail' => null, 'detected_at' => '2026-12-22 02:44:07', 'last_seen_at' => '2026-12-22 02:44:07', 'occurrence_count' => 1, 'created_at' => '2026-12-22 02:44:07', 'created_by' => 1),
                        array('id' => 13, 'reference_code' => 'FINEX-13', 'reason_code' => 'snapshot_missing_for_lesson', 'severity' => 'blocking', 'state' => 'open', 'teacher_id' => 16, 'lesson_id' => 502, 'statement_id' => null, 'snapshot_id' => null, 'summary' => 'Lesson finance snapshot is pending after attendance_settlement (rate_missing_for_snapshot)', 'safe_detail' => 'capture_reason=attendance_settlement;cause=rate_missing_for_snapshot', 'detected_at' => '2026-12-22 02:44:08', 'last_seen_at' => '2026-12-22 02:44:08', 'occurrence_count' => 2, 'created_at' => '2026-12-22 02:44:08', 'created_by' => 1),
                    );
                }
                if (str_contains($sql, 'finance_exceptions e') && str_contains($sql, "e.state='resolved'")) {
                    return array(
                        array('id' => 9, 'reference_code' => 'FINEX-9', 'reason_code' => 'snapshot_missing_for_lesson', 'severity' => 'blocking', 'state' => 'resolved', 'teacher_id' => 15, 'lesson_id' => 91, 'statement_id' => null, 'snapshot_id' => null, 'occurrence_count' => 1, 'detected_at' => '2026-12-01 02:00:00', 'resolved_at' => '2026-12-02 03:00:00', 'resolution_note_present' => 1, 'lesson_snapshot_present' => 1, 'capture_recovered_audit' => 1, 'resolution_note' => 'secret-resolution-note'),
                    );
                }
                if (str_contains($sql, 'finance_statement_batch_runs')) {
                    return array(
                        array(
                            'id' => 7, 'run_key' => 'persian_month:1405-09', 'period_month' => '1405-09', 'mode' => 'draft_only', 'state' => 'completed',
                            'attempt_count' => 1, 'last_error_code' => null,
                            'result_json' => json_encode(array(
                                'period_start' => '2026-11-21 20:30:00', 'period_end' => '2026-12-21 20:30:00',
                                'calendar' => 'persian', 'timezone' => 'Asia/Tehran',
                                'summary' => array('teachers' => 7, 'drafted' => 0, 'failed' => 6, 'skipped' => 1, 'issued' => 0),
                                'teachers' => array(
                                    array('teacher_id' => 15, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1, 'statement_id' => null, 'payable_lessons' => 0, 'currency' => 'IRR', 'payable_amount_minor' => 0, 'teacher_name' => 'secret-teacher-name', 'teacher_email' => 'secret-teacher-email@example.invalid'),
                                    array('teacher_id' => 18, 'state' => 'drafted', 'reason' => null, 'missing_count' => 0, 'statement_id' => 77),
                                ),
                            )),
                            'started_at' => '2026-12-22 02:44:07', 'completed_at' => '2026-12-22 02:44:09',
                        ),
                    );
                }
                if (str_contains($sql, 'finance_lesson_snapshots snapshot') && str_contains($sql, "l.lifecycle_state IN ('completed','cancelled')") && str_contains($sql, 'snapshot.id IS NULL')) {
                    return array(
                        array('lesson_id' => 501, 'teacher_id' => 15, 'term_id' => 300, 'lifecycle_state' => 'completed', 'lesson_type' => 'standard', 'schedule_version_id' => 401, 'starts_at_utc' => '2026-12-10 10:00:00', 'ends_at_utc' => '2026-12-10 10:30:00', 'completed_at' => '2026-12-10 10:35:00', 'cancelled_at' => null, 'payability_present' => 0, 'payability_disposition' => null),
                    );
                }
                if (str_contains($sql, 'finance_statement_commands') && str_contains($sql, "result_state='refused'")) {
                    return array(
                        array('id' => 31, 'operation' => 'draft', 'teacher_id' => 15, 'statement_id' => null, 'result_state' => 'refused', 'reason_code' => 'snapshot_missing_for_lesson', 'created_at' => '2026-12-22 02:44:07'),
                    );
                }
                if (str_contains($sql, 'canonical_attendance_cases c') && str_contains($sql, 'finance_payability_evaluations pay') && str_contains($sql, 'finance_statement_lines')) {
                    return array(
                        array('case_id' => 21, 'lesson_id' => 501, 'teacher_id' => 15, 'state' => 'settled', 'rule_version' => 'canonical_attendance_presence_v3', 'occurrence_start_utc' => '2026-12-10 10:00:00', 'occurrence_end_utc' => '2026-12-10 10:30:00', 'created_at' => '2026-12-10 10:35:00', 'updated_at' => '2026-12-10 10:40:00', 'lesson_lifecycle_state' => 'completed', 'completed_at' => '2026-12-10 10:36:00', 'lesson_archived_at' => null, 'outcome_code' => 'delivered', 'delivery_state' => 'delivered', 'attendance_state' => 'present', 'snapshot_present' => 1, 'payability_disposition' => 'payable', 'payability_basis' => 'delivered_standard', 'statement_line_present' => 1, 'student_email' => 'secret-student-email@example.invalid'),
                    );
                }
                if (str_contains($sql, 'finance_lesson_snapshots snapshot') && str_contains($sql, "snapshot.id IS NULL") && str_contains($sql, 'ORDER BY l.completed_at DESC')) {
                    return array(array('lesson_id' => 777, 'teacher_id' => 15, 'term_id' => 300, 'lesson_type' => 'standard', 'completed_at' => '2026-12-10 10:36:00'));
                }
                if (str_contains($sql, 'canonical_lesson_schedule_versions schedule') && str_contains($sql, 'ends_at_utc<UTC_TIMESTAMP()') && str_contains($sql, 'meet_classrooms mc')) {
                    return array(array('lesson_id' => 888, 'teacher_id' => 15, 'term_id' => 300, 'schedule_version_id' => 402, 'starts_at_utc' => '2026-12-09 10:00:00', 'ends_at_utc' => '2026-12-09 10:30:00', 'classroom_id' => 901, 'classroom_state' => 'ready', 'cohost_state' => 'verified', 'recording_state' => 'disabled', 'delivery_outcome_present' => 0));
                }
                if (str_contains($sql, 'FROM wp_dzn_accepted_service_arrangements WHERE student_id=%d')) {
                    return array(array('id' => 10, 'reference_code' => 'ASA-10', 'booking_request_id' => 2, 'course_id' => 3, 'teacher_id' => 15, 'delivery_mode' => 'online', 'frequency_per_week' => 1, 'expected_duration_minutes' => 30, 'confirmed_at' => '2026-10-01 10:00:00', 'accepted_at' => '2026-10-01 10:05:00', 'conditions_code' => 'secret-conditions'));
                }
                if (str_contains($sql, 'FROM wp_dzn_enrolments WHERE student_id=%d')) {
                    return array(array('id' => 20, 'reference_code' => 'ENR-20', 'record_model' => 'canonical_enrolment_v1', 'course_id' => 3, 'teacher_id' => 15, 'lifecycle_state' => 'current', 'status' => 'active', 'accepted_service_arrangement_id' => 10, 'started_at' => '2026-10-02 10:00:00', 'ended_at' => null, 'archived_at' => null));
                }
                if (str_contains($sql, 'FROM wp_dzn_terms WHERE enrolment_id IN')) {
                    return array(array('id' => 30, 'reference_code' => 'TRM-30', 'enrolment_id' => 20, 'sequence_number' => 1, 'record_model' => 'canonical_enrolment_term_v1', 'lifecycle_state' => 'current', 'status' => 'active', 'payment_state' => 'paid', 'lesson_allocation' => 12, 'replacement_allowance' => 2, 'starts_at' => '2026-10-02 10:00:00', 'ends_at' => '2027-01-02 10:00:00', 'activated_at' => '2026-10-02 10:01:00', 'completed_at' => null, 'archived_at' => null));
                }
                if (str_contains($sql, 'FROM wp_dzn_teacher_assignments WHERE enrolment_id IN')) {
                    return array(array('id' => 40, 'enrolment_id' => 20, 'teacher_id' => 15, 'state' => 'assigned', 'applicable_slot' => 1, 'assigned_at' => '2026-10-02 10:00:00', 'terminated_at' => null));
                }
                if (str_contains($sql, 'FROM wp_dzn_commercial_offers WHERE beneficiary_student_id=%d')) {
                    return array(array('id' => 50, 'reference_code' => 'OFF-50', 'state' => 'accepted', 'plan_kind' => 'full', 'currency' => 'IRR', 'base_amount_minor' => 12000000, 'discount_total_minor' => 1200000, 'amount_due_minor' => 10800000, 'promotion_id' => 5, 'promotion_amount_minor' => 1200000, 'account_adjustment_id' => null, 'account_adjustment_amount_minor' => null, 'committed_sessions' => 12, 'source_kind' => 'post_intro', 'authority_basis' => 'accepted_arrangement', 'course_id' => 3, 'teacher_id' => 15, 'issued_at' => '2026-10-02 10:02:00', 'expires_at' => null, 'beneficiary_name' => 'secret-student-name'));
                }
                if (str_contains($sql, 'FROM wp_dzn_commercial_offer_obligations o')) {
                    return array(array('offer_id' => 50, 'obligation_id' => 60, 'obligation_sequence' => 1, 'sessions_from' => 1, 'sessions_to' => 12, 'sessions_covered' => 12, 'amount_minor' => 10800000, 'currency' => 'IRR', 'due_at' => '2026-10-02 10:00:00', 'settlement_id' => 61, 'settled_amount' => 10800000, 'settlement_currency' => 'IRR', 'settled_at' => '2026-10-02 11:00:00', 'settlement_provider_mode' => 'manual', 'evidence_id' => 62, 'evidence_provider_key' => 'manual', 'evidence_kind' => 'payment', 'processing_state' => 'accepted', 'evidence_provider_mode' => 'manual', 'reason_code' => null));
                }
                if (str_contains($sql, 'FROM wp_dzn_commercial_purchases WHERE beneficiary_student_id=%d')) {
                    return array(array('id' => 70, 'reference_code' => 'PUR-70', 'offer_id' => 50, 'currency' => 'IRR', 'amount_minor' => 10800000, 'plan_kind' => 'full', 'state' => 'accepted', 'reconciliation_state' => 'matched', 'accepted_at' => '2026-10-02 11:00:00', 'first_evidence_id' => 62, 'created_at' => '2026-10-02 11:00:00'));
                }
                if (str_contains($sql, 'FROM wp_dzn_commercial_entitlements WHERE beneficiary_student_id=%d')) {
                    return array(array('id' => 80, 'reference_code' => 'ENT-80', 'purchase_id' => 70, 'session_count' => 12, 'state' => 'bound', 'term_id' => 30, 'enrolment_id' => 20, 'issued_at' => '2026-10-02 11:01:00', 'bound_at' => '2026-10-02 11:02:00'));
                }
                if (str_contains($sql, 'FROM wp_dzn_commercial_term_funding_plans WHERE enrolment_id IN')) {
                    return array(array('id' => 81, 'term_id' => 30, 'enrolment_id' => 20, 'entitlement_id' => 80, 'purchase_id' => 70, 'offer_id' => 50, 'committed_sessions' => 12, 'plan_kind' => 'full', 'bound_at' => '2026-10-02 11:02:00'));
                }
                if (str_contains($sql, 'FROM wp_dzn_commercial_promotion_redemptions pr')) {
                    return array(array('id' => 82, 'state' => 'consumed', 'offer_id' => 50, 'promotion_id' => 5, 'consumed_at' => '2026-10-02 11:00:00', 'revoked_at' => null, 'reason_code' => null, 'promotion_reference_code' => 'PROMO-5', 'kind' => 'percentage', 'percentage_bp' => 1000, 'fixed_amount_minor' => null, 'promotion_currency' => 'IRR', 'first_term_only' => 1, 'promotion_name' => 'secret-promo'));
                }
                if (str_contains($sql, 'FROM wp_dzn_commercial_payment_evidence WHERE')) {
                    return array(array('id' => 62, 'reference_code' => 'EVD-62', 'provider_key' => 'manual', 'evidence_kind' => 'payment', 'amount_minor' => 10800000, 'currency' => 'IRR', 'processing_state' => 'accepted', 'reason_code' => null, 'offer_id' => 50, 'purchase_id' => 70, 'obligation_id' => 60, 'provider_occurred_at' => '2026-10-02 10:50:00', 'ingested_at' => '2026-10-02 11:00:00', 'provider_mode' => 'manual', 'evidence_reference_digest' => 'secret-digest'));
                }
                if (str_contains($sql, 'FROM wp_dzn_checkout_sessions WHERE student_id=%d')) {
                    return array(array('id' => 83, 'offer_id' => 50, 'obligation_id' => 60, 'amount_minor' => 10800000, 'currency' => 'IRR', 'state' => 'completed', 'provider_key' => 'manual', 'provider_mode' => 'manual', 'created_at' => '2026-10-02 10:30:00', 'expires_at' => null, 'closed_at' => '2026-10-02 11:00:00', 'close_reason' => 'paid', 'provider_reference_digest' => 'secret-checkout'));
                }
                if (str_contains($sql, 'FROM wp_dzn_intro_payment_obligations WHERE student_id=%d')) {
                    return array(array('id' => 84, 'reference_code' => 'INT-84', 'booking_request_id' => 2, 'confirmation_id' => 1, 'teacher_id' => 15, 'course_id' => 3, 'currency' => 'IRR', 'amount_minor' => 0, 'state' => 'paid', 'provider_key' => 'manual', 'paid_at' => '2026-09-20 10:00:00', 'failed_at' => null, 'refunded_at' => null, 'failure_reason_code' => null, 'created_at' => '2026-09-19 10:00:00'));
                }
                if (str_contains($sql, 'FROM wp_dzn_lessons WHERE student_id=%d')) {
                    return array(array('id' => 501, 'reference_code' => 'LES-501', 'term_id' => 30, 'enrolment_id' => 20, 'teacher_id' => 15, 'lesson_type' => 'standard', 'lifecycle_state' => 'completed', 'status' => 'canonical', 'canonical_sequence' => 1, 'sequence_number' => null, 'completed_at' => '2026-12-10 10:36:00', 'cancelled_at' => null, 'archived_at' => null));
                }
                if (str_contains($sql, 'FROM wp_dzn_commercial_exceptions WHERE student_id=%d')) {
                    return array(array('id' => 85, 'reference_code' => 'CEX-85', 'reason_code' => 'snapshot_missing_for_lesson', 'severity' => 'blocking', 'state' => 'open', 'offer_id' => 50, 'purchase_id' => 70, 'obligation_id' => 60, 'occurrence_count' => 1, 'detected_at' => '2026-12-10 10:40:00', 'resolved_at' => null));
                }
                if (str_contains($sql, 'FROM wp_dzn_payment_execution_commands c')) {
                    return array(array('id' => 86, 'provider_key' => 'manual', 'mode' => 'manual', 'amount_minor' => 10800000, 'currency' => 'IRR', 'obligation_id' => 60, 'purchase_id' => 70, 'authorised_at' => '2026-10-02 10:50:00', 'result_state' => 'accepted', 'result_reason_code' => null, 'outcome_state' => 'confirmed', 'outcome_reason_code' => null));
                }
                if (str_contains($sql, 'direct_term_activation_jobs') && str_contains($sql, 'GROUP BY state')) {
                    return array(array('label' => 'failed', 'total' => 1));
                }
                if (str_contains($sql, 'FROM wp_dzn_direct_term_activation_jobs ORDER BY id DESC')) {
                    return array(array('id' => 5, 'purchase_id' => 11, 'term_id' => 13, 'offer_id' => 36, 'entitlement_id' => 11, 'state' => 'failed', 'attempt_count' => 1, 'next_attempt_at' => null, 'last_error_code' => 'direct_term_automation_unconfigured', 'created_at' => '2026-12-16 05:51:19', 'updated_at' => '2026-12-16 05:51:19', 'completed_at' => null));
                }
            }
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'failed_reads'
                && (str_contains($sql, 'commercial_payment_evidence')
                    || str_contains($sql, 'commercial_exceptions')
                    || str_contains($sql, 'finance_exceptions')
                    || str_contains($sql, 'commercial_commands')
                    || str_contains($sql, 'canonical_attendance_cases')
                    || str_contains($sql, 'platform_audit_events'))) {
                $this->last_error = 'Simulated database error: raw SQL detail must never be printed';
                return array();
            }
            if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'edges') {
                if (str_contains($sql, 'commercial_payment_evidence') && str_contains($sql, 'GROUP BY evidence_kind')) {
                    return array(
                        array('evidence_kind' => 'chargeback', 'processing_state' => 'unmatched', 'reason_code' => 'unmatched_payment_evidence', 'total' => 2),
                        array('evidence_kind' => 'refund', 'processing_state' => 'accepted', 'reason_code' => '', 'total' => 1),
                        array('evidence_kind' => 'refund', 'processing_state' => 'accepted', 'reason_code' => 're_synthetic123', 'total' => 3),
                        array('evidence_kind' => 'refund', 'processing_state' => 'accepted', 'reason_code' => 'another_unknown_reason', 'total' => 4),
                        array('evidence_kind' => 'refund', 'processing_state' => 'unknown_state', 'reason_code' => 'unmatched_payment_evidence', 'total' => 5),
                        array('evidence_kind' => 'unknown_kind', 'processing_state' => 'unknown_state', 'reason_code' => 'unknown_reason', 'total' => 6),
                        array('evidence_kind' => 'chargeback', 'processing_state' => 'accepted', 'reason_code' => 'chargeback_authoritative_lost', 'total' => 2),
                    );
                }
                if (str_contains($sql, 'commercial_exceptions') && str_contains($sql, 'GROUP BY reason_code')) {
                    return array(
                        array('reason_code' => 'conflicting_payment_evidence', 'total' => 3),
                        array('reason_code' => 'secret-provider-text', 'total' => 1),
                        array('reason_code' => 'custom_reason_alpha', 'total' => 2),
                        array('reason_code' => 'custom_reason_beta', 'total' => 4),
                        array('reason_code' => 'chargeback_authoritative_lost', 'total' => 5),
                    );
                }
                if (str_contains($sql, 'finance_exceptions') && str_contains($sql, 'GROUP BY reason_code')) {
                    return array(
                        array('reason_code' => 'reconciliation_finding_open', 'total' => 1),
                        array('reason_code' => 'manual_over_refund', 'total' => 2),
                        array('reason_code' => 'custom_finance_reason', 'total' => 3),
                    );
                }
                if (str_contains($sql, 'commercial_commands') && str_contains($sql, 'GROUP BY operation,result_state')) {
                    return array(
                        array('operation' => 'reconcile_financial_evidence', 'result_state' => 'accepted', 'total' => 4),
                        array('operation' => 'apply_chargeback_reversal', 'result_state' => 'conflicted', 'total' => 1),
                        array('operation' => 'reconcile_financial_evidence', 'result_state' => 'mystery_state', 'total' => 2),
                        array('operation' => 'other_operation', 'result_state' => 'accepted', 'total' => 3),
                        array('operation' => 'reconcile_financial_evidence', 'result_state' => 'deferred', 'total' => 5),
                    );
                }
            }
            if (str_contains($sql, 'commercial_payment_evidence') && str_contains($sql, 'GROUP BY evidence_kind')) {
                return array(
                    array('evidence_kind' => 'chargeback', 'processing_state' => 'unmatched', 'reason_code' => 'unmatched_payment_evidence', 'total' => 2),
                    array('evidence_kind' => 'refund', 'processing_state' => 'accepted', 'reason_code' => '', 'total' => 1),
                );
            }
            if (str_contains($sql, 'commercial_exceptions') && str_contains($sql, 'GROUP BY reason_code')) {
                return array(
                    array('reason_code' => 'conflicting_payment_evidence', 'total' => 3),
                    array('reason_code' => 'secret-provider-text', 'total' => 1),
                );
            }
            if (str_contains($sql, 'finance_exceptions') && str_contains($sql, 'GROUP BY reason_code')) {
                return array(
                    array('reason_code' => 'reconciliation_finding_open', 'total' => 2),
                    array('reason_code' => 'secret-provider-text', 'total' => 1),
                );
            }
            if (str_contains($sql, 'commercial_commands') && str_contains($sql, 'GROUP BY operation,result_state')) {
                return array(
                    array('operation' => 'reconcile_financial_evidence', 'result_state' => 'accepted', 'total' => 4),
                    array('operation' => 'apply_chargeback_reversal', 'result_state' => 'conflicted', 'total' => 1),
                    array('operation' => 'reconcile_financial_evidence', 'result_state' => 'deferred', 'total' => 3),
                );
            }
            if (str_contains($sql, 'notification_rule_definitions') && str_contains($sql, 'GROUP BY state')) {
                return array(
                    array('label' => 'active', 'total' => 2),
                    array('label' => 'draft', 'total' => 1),
                );
            }
            if (str_contains($sql, 'notification_rule_versions') && str_contains($sql, 'GROUP BY state')) {
                return array(
                    array('label' => 'active', 'total' => 2),
                    array('label' => 'superseded', 'total' => 1),
                );
            }
            if (str_contains($sql, 'notification_rule_events') && str_contains($sql, 'GROUP BY state')) {
                return array(
                    array('label' => 'pending', 'total' => 3),
                    array('label' => 'processed', 'total' => 4),
                );
            }
            if (str_contains($sql, 'notification_rule_deliveries') && str_contains($sql, 'GROUP BY state')) {
                return array(
                    array('label' => 'scheduled', 'total' => 4),
                    array('label' => 'delivered', 'total' => 2),
                );
            }
            if (str_contains($sql, 'notification_rule_attempts') && str_contains($sql, 'GROUP BY channel,state,outcome_code')) {
                return array(
                    array(
                        'channel' => 'email', 'state' => 'succeeded', 'outcome_code' => 'sent', 'total' => 5,
                        'payload' => 'secret-provider-text', 'contact_envelope' => 'secret-recipient',
                    ),
                );
            }
            if (str_contains($sql, 'notification_rule_logs') && str_contains($sql, 'GROUP BY level,code')) {
                return array(
                    array('level' => 'info', 'code' => 'rate_limited', 'total' => 2, 'detail' => 'secret-provider-text'),
                    array('level' => 'warning', 'code' => 'raw secret-provider-text', 'total' => 1, 'detail' => 'secret-recipient'),
                );
            }
            if (str_contains($sql, 'platform_outbox') && str_contains($sql, 'notification_id IS NOT NULL')) {
                return array(array('status' => 'pending', 'total' => 6), array('status' => 'processed', 'total' => 1));
            }
            if (str_contains($sql, 'notification_attempts') && str_contains($sql, 'GROUP BY state,outcome_code,failure_class')) {
                return array(array(
                    'state' => 'leased', 'outcome_code' => 'timeout', 'failure_class' => 'network', 'total' => 1,
                    'secret' => 'secret-provider-text', 'contact_digest' => 'secret-digest',
                ));
            }
            if (str_contains($sql, 'notification_deliveries') && str_contains($sql, 'GROUP BY delivery_state,applied')) {
                return array(
                    array('delivery_state' => 'delivered', 'applied' => 1, 'total' => 8),
                    array('delivery_state' => 'failed', 'applied' => 0, 'total' => 2),
                );
            }
            if (str_contains($sql, 'telnyx_messages') && str_contains($sql, 'GROUP BY provider,channel,state')) {
                return array(array(
                    'provider' => 'meta', 'channel' => 'whatsapp', 'state' => 'sent', 'total' => 9,
                    'oldest' => '2026-11-05 00:00:00', 'newest' => '2026-11-05 01:00:00',
                    'payload' => 'secret-message-body', 'contact_envelope' => 'secret-recipient',
                ));
            }
            if (str_contains($sql, 'telnyx_events') && str_contains($sql, 'GROUP BY provider,event_type,delivery_state,outcome_code')) {
                return array(array(
                    'provider' => 'meta', 'event_type' => 'statuses', 'delivery_state' => 'delivered',
                    'outcome_code' => 'ok', 'total' => 4, 'newest' => '2026-11-05 01:00:00',
                    'payload' => 'secret-webhook-body', 'provider_event_reference_digest' => 'secret-provider-ref',
                ));
            }
            if (str_contains($sql, 'notifications GROUP BY state') && !str_contains($sql, 'notification_rule_')) {
                return array(array('label' => 'pending', 'total' => 5), array('label' => 'delivered', 'total' => 7));
            }
            if (str_contains($sql, 'notification_suppressions') && str_contains($sql, 'GROUP BY state')) {
                return array(array('label' => 'active', 'total' => 2), array('label' => 'released', 'total' => 1));
            }
            if (str_contains($sql, 'meet_classroom_events') && str_contains($sql, 'GROUP BY operation')) {
                return array(
                    array(
                        'operation' => 'update', 'result_state' => 'reminders_failed',
                        'reason_code' => 'HTTP 403 permission_denied · secret-provider-text',
                        'total' => 2, 'latest_at' => '2026-11-05 01:20:00',
                    ),
                    array(
                        'operation' => 'update', 'result_state' => 'recording_disabled',
                        'reason_code' => 'recording_provider_not_consent_enforced',
                        'total' => 3, 'latest_at' => '2026-11-05 01:10:00',
                    ),
                );
            }
            if (str_contains($sql, 'r.id reference_id') && str_contains($sql, 'mc.id classroom_id')) {
                return array(
                    array('classroom_id' => 101, 'classroom_state' => 'ready', 'recording_state' => 'configured',
                        'subject_kind' => 'lesson', 'reference_id' => 1, 'reference_state' => 'active',
                        'reference_active_slot' => 1, 'ciphertext' => 'app'),
                    array('classroom_id' => 102, 'classroom_state' => 'ready', 'recording_state' => 'configured',
                        'subject_kind' => 'booking', 'reference_id' => 2, 'reference_state' => 'active',
                        'reference_active_slot' => 1, 'ciphertext' => 'calendar'),
                    array('classroom_id' => 103, 'classroom_state' => 'ready', 'recording_state' => 'configured',
                        'subject_kind' => 'lesson', 'reference_id' => 3, 'reference_state' => 'active',
                        'reference_active_slot' => 1, 'ciphertext' => 'malformed'),
                    array('classroom_id' => 104, 'classroom_state' => 'failed', 'recording_state' => 'other',
                        'subject_kind' => 'other', 'reference_id' => null, 'reference_state' => null,
                        'reference_active_slot' => null, 'ciphertext' => null),
                );
            }
            if (str_contains($sql, 'meet_classroom_references r') && str_contains($sql, 'GROUP BY mc.classroom_state')) {
                return array(
                    array(
                        'classroom_state' => 'ready', 'cohost_state' => 'verified', 'cohost_due' => 1,
                        'subject_kind' => 'lesson', 'reference_active' => 1, 'recording_state' => 'configured', 'total' => 4,
                    ),
                    array(
                        'classroom_state' => 'failed', 'cohost_state' => 'blocked', 'cohost_due' => 0,
                        'subject_kind' => 'booking', 'reference_active' => 0, 'recording_state' => 'mystery', 'total' => 1,
                    ),
                );
            }
            if (str_contains($sql, 'lessons l') && str_contains($sql, 'meet_classrooms')) {
                return array(
                    array(
                        'lesson_id' => 22,
                        'lesson_lifecycle_state' => 'authorised',
                        'current_schedule_version_id' => 26,
                        'starts_at_utc' => '2026-12-08 07:00:00',
                        'ends_at_utc' => '2026-12-08 07:30:00',
                        'schedule_timezone' => 'Asia/Tehran',
                        'classroom_id' => 2201,
                        'classroom_state' => 'ready',
                        'cohost_state' => 'verified',
                        'cohost_error_code' => null,
                        'failure_reason_code' => null,
                        'classroom_schedule_version_id' => 26,
                        'classroom_updated_at' => '2026-11-05 00:45:00',
                        'join_reference_present' => 1,
                        'reference_present' => 1,
                        'provider_calendar_projection_state' => 'verified',
                        'provider_calendar_updated_at' => '2026-11-05 00:40:00',
                        'provider_meeting_projection_state' => 'verified',
                        'provider_meeting_updated_at' => '2026-11-05 00:41:00',
                        'provider_join_reference_present' => 1,
                    ),
                    array(
                        'lesson_id' => 23,
                        'lesson_lifecycle_state' => 'authorised',
                        'current_schedule_version_id' => 27,
                        'starts_at_utc' => '2026-12-15 07:00:00',
                        'ends_at_utc' => '2026-12-15 07:30:00',
                        'schedule_timezone' => 'Asia/Tehran',
                        // Central classroom is intentionally absent; a verified provider
                        // projection must still be reported and must not look "missing".
                        'classroom_id' => 0,
                        'classroom_state' => null,
                        'cohost_state' => null,
                        'cohost_error_code' => null,
                        'failure_reason_code' => null,
                        'classroom_schedule_version_id' => null,
                        'classroom_updated_at' => null,
                        'join_reference_present' => 0,
                        'reference_present' => 0,
                        'provider_calendar_projection_state' => 'verified',
                        'provider_calendar_updated_at' => '2026-11-05 00:42:00',
                        'provider_meeting_projection_state' => 'verified',
                        'provider_meeting_updated_at' => '2026-11-05 00:43:00',
                        'provider_join_reference_present' => 1,
                    ),
                );
            }
            return array();
        }
    }

    $dznRuntimeFixture = rtrim(sys_get_temp_dir(), '/') . '/dzn-runtime-fixture-' . getmypid() . '-' . bin2hex(random_bytes(4));
    if (!mkdir($dznRuntimeFixture, 0700, true) && !is_dir($dznRuntimeFixture)) {
        throw new RuntimeException('Could not create runtime fixture directory.');
    }
    file_put_contents($dznRuntimeFixture . '/.htaccess', implode("\n", array(
        '# AddHandler application/x-httpd-php-comment-secret',
        'AddHandler application/x-httpd-ea-php81 .php',
        'AddType application/x-httpd-php83 .php',
        'SetHandler application/x-httpd-php',
        'AddHandler lsphp81 .php',
        'AddHandler /home/user/secret-token.php .php',
        'AddHandler application/x-httpd-php<script> .php',
        'AddHandler application/x-httpd-php8.1secret .php',
        'AddHandler application/x-httpd-' . str_repeat('a', 100) . ' .php',
    )) . "\n");
    $dznIsolatedPluginRoot = '';
    $dznUpdraftPluginRoot = $dznRuntimeFixture . '/wp-content/plugins/updraftplus';
    $dznUpdraftPremiumRoot = $dznRuntimeFixture . '/wp-content/plugins/updraftplus-premium';
    mkdir($dznUpdraftPluginRoot, 0700, true);
    mkdir($dznUpdraftPremiumRoot, 0700, true);
    file_put_contents($dznUpdraftPluginRoot . '/updraftplus.php', implode("\n", array(
        '<?php',
        '/*',
        ' * Plugin Name: UpdraftPlus - Backup/Restore',
        ' * Version: 1.24.99',
        ' */',
        "file_put_contents(__DIR__ . '/executed.marker', 'executed');",
    )) . "\n");
    file_put_contents($dznUpdraftPremiumRoot . '/updraftplus.php', implode("\n", array(
        '<?php',
        '/*',
        ' * Plugin Name: UpdraftPlus Premium',
        ' * Version: 2.24.99',
        ' */',
    )) . "\n");
    if (($GLOBALS['dzn_diag_mode'] ?? 'default') === 'isolated_stub') {
        $dznIsolatedPluginRoot = $dznRuntimeFixture . '/wp-content/plugins/delnavazan-platform';
        mkdir($dznIsolatedPluginRoot . '/src', 0700, true);
        file_put_contents($dznIsolatedPluginRoot . '/delnavazan-platform.php', implode("\n", array(
            '<?php',
            "define('DZN_PLATFORM_VERSION', '0.1.0');",
            "define('DZN_PLATFORM_SCHEMA_VERSION', '66');",
            "define('DZN_PLATFORM_BUILD_ID', 'main-stubbuild');",
            "file_put_contents(__DIR__ . '/bootstrap-executed.marker', 'executed');",
        )) . "\n");
        define('WP_PLUGIN_DIR', $dznRuntimeFixture . '/wp-content/plugins');
    }
    define('ABSPATH', $dznRuntimeFixture . '/');
    register_shutdown_function(static function () use ($dznRuntimeFixture, $dznIsolatedPluginRoot, $dznUpdraftPluginRoot, $dznUpdraftPremiumRoot): void {
        if ($dznIsolatedPluginRoot !== '') {
            @unlink($dznIsolatedPluginRoot . '/delnavazan-platform.php');
            @rmdir($dznIsolatedPluginRoot . '/src');
            @rmdir($dznIsolatedPluginRoot);
            @rmdir(dirname($dznIsolatedPluginRoot));
            @rmdir(dirname(dirname($dznIsolatedPluginRoot)));
        }
        foreach (array($dznUpdraftPluginRoot, $dznUpdraftPremiumRoot) as $dznUpdraftRoot) {
            @unlink($dznUpdraftRoot . '/updraftplus.php');
            @unlink($dznUpdraftRoot . '/executed.marker');
            @rmdir($dznUpdraftRoot);
        }
        @rmdir($dznRuntimeFixture . '/wp-content/plugins');
        @rmdir($dznRuntimeFixture . '/wp-content');
        @unlink($dznRuntimeFixture . '/.htaccess');
        @rmdir($dznRuntimeFixture);
    });
    require_once __DIR__ . '/../../platform/src/Core/Application/EmergencySuspensionPolicy.php';
    require_once __DIR__ . '/../../platform/src/Core/Application/CommercialRule.php';
    require_once __DIR__ . '/../../platform/src/Core/Application/Finance/FinanceRule.php';
    require_once __DIR__ . '/../../platform/src/Core/Application/Finance/RefundEvidencePolicy.php';
    $wpdb = new DznDiagnosticWpdb();

    ob_start();
    require __DIR__ . '/production-release-diagnostic.php';
    $json = (string) ob_get_clean();

    $assert = static function (bool $ok, string $message): void {
        if (!$ok) throw new RuntimeException($message);
    };
    $out = json_decode($json, true);
    $mode = $GLOBALS['dzn_diag_mode'] ?? 'default';
    $assert(is_array($out), 'The diagnostic must emit valid JSON.');
    $bcp = $out['business_continuity_impact'] ?? null;
    $assert(is_array($bcp) && ($bcp['read_only'] ?? false) === true, 'Business continuity impact section must be present and explicitly read-only.');
    foreach (array('windows', 'students', 'teachers', 'scheduled_classes', 'expiry_and_deadline_processes', 'outstanding_payments_and_renewals', 'notification_and_automation_queues') as $bcpKey) {
        $assert(array_key_exists($bcpKey, $bcp), 'Business continuity impact section missing key: ' . $bcpKey);
    }
    $assert(($bcp['scheduled_classes']['active_intro_confirmation_states'] ?? array()) === array('confirmed', 'awaiting_payment', 'pending_projection', 'awaiting_conference', 'retryable'), 'Business continuity impact must cover all active introductory confirmation states.');
    foreach (array('introductory_7d', 'introductory_14d', 'introductory_30d') as $bcpWindow) {
        $assert(array_key_exists($bcpWindow, $bcp['scheduled_classes']), 'Business continuity impact missing introductory window: ' . $bcpWindow);
    }
    $payloadSourceBcp = (string) file_get_contents(__DIR__ . '/production-release-diagnostic.php');
    $assert(strpos($payloadSourceBcp, "\$activeIntroStates = array('confirmed', 'awaiting_payment', 'pending_projection', 'awaiting_conference', 'retryable');") !== false, 'Business continuity impact active intro state list must be explicit in payload source.');
    $emergency = $out['emergency_continuity'] ?? null;
    $assert(is_array($emergency) && ($emergency['read_only'] ?? false) === true && ($emergency['option'] ?? '') === 'dzn_bcp_001_suspension', 'Emergency continuity section must be present and read-only.');
    foreach (array('active', 'suspension', 'history', 'audit', 'upcoming_protection', 'waiting_list', 'automation_guards', 'unrelated_control_surfaces', 'pre_activation_reconciliation') as $emergencyKey) {
        $assert(array_key_exists($emergencyKey, $emergency), 'Emergency continuity section missing key: ' . $emergencyKey);
    }
    if ($mode === 'bcp_active') {
        $assert(($emergency['active'] ?? null) === true && ($emergency['intake_paused'] ?? null) === true && ($emergency['deadlines_deferred'] ?? null) === true && ($emergency['notifications_paused'] ?? null) === true, 'Active suspension state booleans are wrong.');
        $suspension = $emergency['suspension'] ?? array();
        $assert(($suspension['id'] ?? '') === 'BCP-20270102T120000Z-abcd1234' && ($suspension['started_at_utc'] ?? '') === '2027-01-02 12:00:00', 'Active suspension identity/start timestamp is wrong.');
        $assert(($suspension['started_by'] ?? 0) === 7 && ($suspension['started_by_actor']['user_exists'] ?? false) === true && ($suspension['started_by_actor']['roles'] ?? array()) === array('administrator') && ($suspension['started_by_actor']['can_manage_options'] ?? false) === true, 'Administrator actor identity evidence is wrong.');
        $assert(($suspension['start_note']['present'] ?? false) === true && str_contains((string) ($suspension['start_note']['safe_text'] ?? ''), 'blackout') && !str_contains($json, '<script>alert(1)</script>'), 'Suspension note must be sanitized and preserve safe text.');
        $assert(($suspension['exemption_count'] ?? 0) === 1 && ($suspension['exemptions'][0]['teacher_id'] ?? 0) === 19 && ($suspension['exemptions'][0]['admin_path'] ?? '') === 'admin.php?page=dzn-teachers-menu&id=19', 'Teacher exemption scope is wrong.');
        $assert(($emergency['audit']['read_status'] ?? '') === 'ok' && count($emergency['audit']['event_counts'] ?? array()) === 2 && count($emergency['audit']['events'] ?? array()) === 2, 'Suspension audit evidence is missing.');
        $assert(!str_contains($json, 'unit-secret-audit-detail'), 'Audit detail must withhold unknown fields.');
        $canonical = $emergency['upcoming_protection']['canonical_lessons'] ?? array();
        $assert(($canonical['read_status'] ?? '') === 'ok' && ($canonical['total'] ?? -1) === 2 && ($canonical['counts']['protected'] ?? 0) === 1 && ($canonical['counts']['teacher_exempt'] ?? 0) === 1, 'Upcoming canonical protection classification is wrong.');
        $legacyProtection = $emergency['upcoming_protection']['legacy_lessons'] ?? array();
        $assert(($legacyProtection['counts']['protected'] ?? 0) === 1, 'Upcoming legacy protection classification is wrong.');
        $intros = $emergency['upcoming_protection']['intro_confirmations'] ?? array();
        $assert(($intros['total'] ?? -1) === 2 && ($intros['counts']['protected'] ?? 0) === 1 && ($intros['counts']['teacher_exempt'] ?? 0) === 1, 'Upcoming intro protection classification is wrong.');
        $assert(($intros['items'][0]['admin_path'] ?? '') === 'admin.php?page=dzn-booking-requests&request_id=81', 'Protected intro admin link is wrong.');
        $waiting = $emergency['waiting_list'] ?? array();
        $assert(($waiting['read_status'] ?? '') === 'ok' && ($waiting['entries_total'] ?? -1) === 1 && ($waiting['requests_in_waiting_list_state'] ?? -1) === 3 && count($waiting['entries'] ?? array()) === 1, 'Waiting-list preservation evidence is wrong.');
        $reconciliation = $emergency['pre_activation_reconciliation'] ?? array();
        $assert(($reconciliation['window_status'] ?? '') === 'ready' && ($reconciliation['exposure_start_utc'] ?? '') === '2027-01-01 00:00:00' && ($reconciliation['activation_started_at_utc'] ?? '') === '2027-01-02 12:00:00', 'Pre-activation reconciliation window is wrong.');
        $facts = $reconciliation['facts'] ?? array();
        $expectedFactTotals = array(
            'canonical_presumed_completed_lessons' => 1,
            'legacy_completed_lessons' => 1,
            'intro_outcomes' => 2,
            'attendance_cases' => 1,
            'commercial_offer_deadlines' => 2,
            'continuation_reservation_deadlines' => 2,
            'finance_snapshots' => 1,
        );
        foreach ($expectedFactTotals as $factKey => $expectedTotal) {
            $assert(($facts[$factKey]['read_status'] ?? '') === 'ok' && ($facts[$factKey]['total'] ?? -1) === $expectedTotal && count($facts[$factKey]['items'] ?? array()) === $expectedTotal, 'Pre-activation reconciliation fact is wrong: ' . $factKey);
        }
        $assert(($facts['intro_outcomes']['automatic_total'] ?? -1) === 1 && ($facts['intro_outcomes']['items'][0]['source'] ?? '') === 'automatic_completion' && ($facts['intro_outcomes']['items'][0]['recommended_safe_action'] ?? '') === 'review_and_reorganize_intro_without_second_payment', 'Automatic intro outcome reconciliation evidence is wrong.');
        $assert(($facts['intro_outcomes']['items'][1]['source'] ?? '') === 'teacher_portal' && ($facts['intro_outcomes']['items'][1]['recommended_safe_action'] ?? '') === 'reassess_attendance_under_canonical_authority', 'Non-automatic intro outcome action must remain attendance reassessment.');
        $assert(($facts['commercial_offer_deadlines']['items'][0]['recommended_safe_action'] ?? '') === 'reopen_payment_window_via_resume_enrolment' && ($facts['commercial_offer_deadlines']['items'][1]['recommended_safe_action'] ?? '') === 'review_payment_outcome_under_canonical_authority', 'Offer remediation action must be state-aware.');
        $assert(($facts['continuation_reservation_deadlines']['items'][0]['recommended_safe_action'] ?? '') === 'review_schedule_outcome_under_canonical_authority' && ($facts['continuation_reservation_deadlines']['items'][1]['recommended_safe_action'] ?? '') === 'restore_schedule_via_reschedule_authority', 'Reservation remediation action must be state-aware.');
        $assert(($facts['canonical_presumed_completed_lessons']['items'][0]['admin_path'] ?? '') === 'admin.php?page=dzn-lesson&id=701', 'Reconciliation lesson admin link is wrong.');
        $assert(($emergency['unrelated_control_surfaces']['backup_recovery_section_read_only'] ?? false) === true && ($emergency['unrelated_control_surfaces']['financial_operational_section_read_only'] ?? false) === true, 'Unrelated control surfaces must remain read-only.');
        $assert(strpos($json, 'unit-raw-bcp-secret-marker') === false, 'Raw suspension option marker must not leak.');
    } elseif ($mode === 'bcp_corrupt') {
        $assert(($emergency['corrupt'] ?? false) === true && ($emergency['fail_closed'] ?? false) === true && ($emergency['active'] ?? false) === true && array_key_exists('suspension', $emergency) && $emergency['suspension'] === null, 'Corrupt suspension state must fail closed.');
        $assert(($emergency['deadlines_deferred'] ?? false) === true && ($emergency['notifications_paused'] ?? false) === true, 'Corrupt suspension state must defer deadlines and pause notices.');
        $assert(($emergency['upcoming_protection']['canonical_lessons']['counts']['protected_fail_closed'] ?? 0) === 1 && ($emergency['upcoming_protection']['canonical_lessons']['items'][0]['classification'] ?? '') === 'protected_fail_closed', 'Corrupt suspension state must classify upcoming occurrences as protected fail-closed.');
        $assert(($emergency['pre_activation_reconciliation']['window_status'] ?? '') === 'state_corrupt_fail_closed', 'Corrupt suspension reconciliation status must fail closed.');
        $assert(strpos($json, 'unit-raw-bcp-secret-marker') === false, 'Raw corrupt suspension option must never leak.');
    } elseif ($mode === 'default') {
        $assert(($emergency['active'] ?? true) === false && ($emergency['corrupt'] ?? true) === false && array_key_exists('suspension', $emergency) && $emergency['suspension'] === null, 'Absent suspension option must report inactive, not corrupt.');
        $assert(($emergency['read_status'] ?? '') === 'ok' && ($emergency['pre_activation_reconciliation']['window_status'] ?? '') === 'suspension_not_active', 'Absent suspension option reconciliation status is wrong.');
    }
    $meet = $out['meet_operational'] ?? null;
    $assert(is_array($meet) && ($meet['read_only'] ?? false) === true, 'The Meet diagnostic section must be present and explicitly read-only.');

    $flags = $meet['flags'] ?? array();
    $assert(($flags['classroom_enabled']['effective'] ?? null) === true, 'Provisioning effective state is wrong.');
    $assert(($flags['classroom_enabled']['source'] ?? '') === 'default', 'Provisioning source is wrong.');
    $assert(($flags['auto_reconcile']['effective'] ?? null) === false, 'Automatic reconciliation must remain disabled by default.');
    $assert(($flags['auto_reconcile']['source'] ?? '') === 'default', 'Automatic reconciliation source is wrong.');

    $worker = $meet['worker'] ?? array();
    $assert(($worker['class_loaded'] ?? false) === true, 'Worker class presence is missing.');
    $assert(array_key_exists('hook_registered', $worker) && $worker['hook_registered'] === null && ($worker['hook_registration_status'] ?? '') === 'unavailable_isolated_bootstrap', 'Worker hook registration must always report unavailable in the isolated diagnostic.');
    $malformedModes = array('malformed_cron', 'malformed_root_cron', 'malformed_structure_cron');
    if (in_array($mode, array_merge(array('legacy_cron'), $malformedModes), true)) {
        $expectedStatus = $mode === 'legacy_cron' ? 'legacy_versionless' : 'malformed';
        $assert(($worker['schedule_read_status'] ?? '') === $expectedStatus, 'Unavailable cron status must be explicit.');
        $assert(array_key_exists('scheduled', $worker) && $worker['scheduled'] === null && array_key_exists('occurrences', $worker) && $worker['occurrences'] === null && $worker['recurrence'] === null && $worker['next_run_utc'] === null, 'Unavailable cron must not be reported as unscheduled/clean.');
        $assert(($out['cron_read_status'] ?? '') === $expectedStatus && ($out['cron_hooks'] ?? null) === array(), 'Top-level unavailable cron status/hooks must be explicit.');
        $diag = $out['cron_diagnostics'] ?? array();
        $assert(($diag['details_withheld'] ?? false) === true, 'Cron diagnostics must declare details withheld.');
        if ($mode === 'malformed_cron') {
            $malformedCategories = $diag['malformed_categories'] ?? array();
            $assert(($diag['malformed_event_count'] ?? 0) >= 2 && ($malformedCategories['invalid_timestamp'] ?? 0) >= 2, 'Malformed cron must classify structural failure categories without exposing stored text.');
            $assert(($diag['valid_event_count'] ?? 0) === 1, 'Valid cron entries must remain countable alongside malformed categories.');
        } elseif ($mode === 'malformed_root_cron') {
            $malformedCategories = $diag['malformed_categories'] ?? array();
            $assert(($malformedCategories['invalid_root'] ?? 0) === 1 && ($diag['malformed_event_count'] ?? 0) === 1 && ($diag['valid_event_count'] ?? 1) === 0, 'Malformed root cron must be counted as one invalid root with no valid events.');
            $assert(strpos($json, 'unit_root_secret_marker') === false, 'Malformed root cron must never expose the stored scalar.');
        } elseif ($mode === 'malformed_structure_cron') {
            $malformedCategories = $diag['malformed_categories'] ?? array();
            $expectedCategories = array('invalid_root' => 0, 'invalid_timestamp' => 0, 'invalid_event_bucket' => 2, 'invalid_hook_name' => 6, 'invalid_event_shape' => 5, 'invalid_schedule' => 3);
            $assert($malformedCategories === $expectedCategories && ($diag['malformed_event_count'] ?? 0) === 16 && ($diag['valid_event_count'] ?? 0) === 1, 'Malformed structure cron categories/counts are wrong.');
            $assert(($out['cron_recurrence_sanitized'] ?? true) === false, 'Invalid schedules must not be counted as sanitized custom recurrences.');
            foreach (array('unit_invalid_bucket_secret', 'unit_control_secret', 'unit_c1_secret', 'unit_invalid_utf8_secret', 'unit_invalid_shape_scalar_secret', 'unit_missing_args_secret', 'unit_bad_args_secret', 'not-an-event-list', 'not-an-array') as $secret) {
                $assert(strpos($json, $secret) === false, 'Malformed structure cron must never expose stored values: ' . $secret);
            }
        }
    } else {
        $assert(($out['cron_read_status'] ?? '') === 'ok', 'Supported cron shape must report ok.');
        $diag = $out['cron_diagnostics'] ?? array();
        $assert(($diag['details_withheld'] ?? false) === true && ($diag['malformed_event_count'] ?? -1) === 0, 'Supported valid cron shape must report zero malformed entries.');
        if ($mode === 'third_party_cron') {
            $assert(($out['cron_recurrence_sanitized'] ?? false) === true, 'Third-party custom recurrence must be sanitized as other.');
            $assert(($diag['valid_event_count'] ?? 0) === 6 && ($diag['other_hook_count'] ?? 0) === 1 && ($diag['custom_recurrence_count'] ?? 0) === 1, 'Valid third-party hooks/custom recurrences must be classified separately from malformed cron data.');
            $assert(!str_contains($json, 'ThirdParty/Plugin:Hook@v2') && !str_contains($json, 'third_party_custom_interval'), 'Third-party hook/recurrence names must never be emitted.');
        }
        $assert(($worker['schedule_read_status'] ?? '') === 'ok', 'Supported cron worker status must report ok.');
        $assert(($worker['scheduled'] ?? false) === true, 'Worker scheduling is missing.');
        $assert(($worker['occurrences'] ?? 0) === 1, 'Worker occurrence count is wrong.');
        if ($mode === 'unknown_recurrence_cron') {
            $assert(($worker['recurrence'] ?? '') === 'other' && ($out['cron_recurrence_sanitized'] ?? false) === true, 'Unknown recurrence must map to other and be declared sanitized.');
        } elseif ($mode === 'third_party_cron') {
            $assert(($worker['recurrence'] ?? '') === 'dzn_five_minutes' && ($out['cron_recurrence_sanitized'] ?? false) === true, 'Third-party cron must preserve the tracked worker recurrence and flag sanitization.');
            $notificationRule = ($out['notification_operational']['worker_health']['rule_dispatch'] ?? array());
            $ruleRecurrences = explode(',', (string) ($notificationRule['recurrence'] ?? ''));
            sort($ruleRecurrences);
            $assert($ruleRecurrences === array('dzn_two_minutes', 'other'), 'Custom recurrence on a tracked notification worker must map to other.');
        } else {
            $assert(($worker['recurrence'] ?? '') === 'dzn_five_minutes' && ($out['cron_recurrence_sanitized'] ?? true) === false, 'Worker recurrence is wrong.');
        }
        $assert(is_string($worker['next_run_utc'] ?? null), 'Worker next run is missing.');
    }

    $codeProbe = $meet['code_probe'] ?? array();
    $assert(preg_match('/^[0-9a-f]{64}$/', (string) ($codeProbe['worker_sha256'] ?? '')) === 1, 'Worker code hash is missing.');
    $upcomingProbe = $meet['upcoming_probe'] ?? array();
    $assert(array_key_exists('available', $upcomingProbe) && array_key_exists('count', $upcomingProbe), 'Upcoming probe section is missing.');

    $oauth = $meet['organizer_oauth'] ?? array();
    $assert(array_key_exists('configured', $oauth) && $oauth['configured'] === null && ($oauth['configured_status'] ?? '') === 'unavailable_isolated_bootstrap', 'Organizer decrypt-dependent configured state must be unavailable.');
    $assert(($oauth['configuration_presence']['application_identifier_present'] ?? false) === true && ($oauth['configuration_presence']['application_credential_present'] ?? false) === true, 'Organizer client credential presence must be read without decryption.');
    $assert(($oauth['connection_state'] ?? '') === 'connected', 'Organizer connection state is wrong.');
    $assert(($oauth['identity_state'] ?? '') === 'verified', 'Organizer identity state is wrong.');
    $assert(($oauth['credential_state'] ?? '') === 'active', 'Organizer credential state is wrong.');
    $assert(($oauth['credential_expiration'] ?? '') === 'valid', 'Organizer credential expiration is wrong.');

    $health = $worker['health'] ?? array();
    $assert(($health['last_outcome'] ?? '') === 'success', 'Worker health last outcome is wrong.');
    $assert(($health['last_heartbeat_at'] ?? '') === gmdate('Y-m-d H:i:s', 1790000060), 'Worker health heartbeat missing.');
    $assert(($health['last_failure_error_code'] ?? 'x') === '', 'Worker health must keep an empty failure code empty.');
    $assert(($health['internal_failure_code'] ?? '') === 'worker_health_write_failed', 'Worker health must read the suffixed internal failure option.');

    $recording = $meet['recording_configuration'] ?? array();
    $breakdown = $recording['upcoming_breakdown'] ?? array();
    $assert(count($breakdown) === 2, 'Recording breakdown rows are missing.');
    $assert(($breakdown[0]['cohost_due'] ?? false) === true && ($breakdown[0]['reference_active'] ?? false) === true, 'Recording breakdown booleans are wrong.');
    $assert(($breakdown[1]['cohost_due'] ?? true) === false && ($breakdown[1]['reference_active'] ?? true) === false, 'Recording breakdown false booleans are wrong.');
    $assert(($breakdown[1]['recording_state'] ?? '') === 'other', 'Recording breakdown state must use the safe other bucket.');
    $probe = $recording['upcoming_reference_probe'] ?? array();
    $assert(count($probe) === 3, 'Reference probe profile buckets are missing.');
    $profiles = array();
    foreach ($probe as $probeRow) {
        $profileKey = (string) ($probeRow['reference_profile'] ?? '');
        $profiles[$profileKey] = ($profiles[$profileKey] ?? 0) + (int) ($probeRow['total'] ?? 0);
    }
    $assert(($profiles['vault_open_unavailable_isolated_bootstrap'] ?? 0) === 3, 'Active references must be reported unavailable without decryption.');
    $assert(($profiles['no_active_reference'] ?? 0) === 1, 'No-reference profile is wrong.');
    $assert(!isset($profiles['open_ok_app_origin_with_named_space']) && !isset($profiles['open_error_provider_reference_authentication_failed']), 'Isolated diagnostic must never open provider references.');
    $events = $recording['recent_events'] ?? array();
    $assert(count($events) === 2, 'Recording recent events are missing.');
    $assert(($events[0]['reason_code'] ?? '') === 'other', 'Free-text reason_code must be normalised to other.');
    $assert(($events[1]['reason_code'] ?? '') === 'recording_provider_not_consent_enforced', 'Machine reason_code must be preserved.');
    $assert(strpos($meetJson = (string) json_encode($meet, JSON_UNESCAPED_SLASHES), 'secret-provider-text') === false, 'Recent events must not leak free-text provider detail.');

    $lesson22 = $meet['lessons'][22] ?? array();
    $assert(($lesson22['found'] ?? false) === true, 'Lesson 22 row is missing.');
    $assert(($lesson22['classroom_exists'] ?? false) === true, 'Lesson 22 central classroom is missing.');
    $assert(($lesson22['classroom_state'] ?? '') === 'ready' && ($lesson22['cohost_state'] ?? '') === 'verified', 'Lesson 22 central readiness is wrong.');
    $assert(($lesson22['active_schedule_version_match'] ?? false) === true, 'Lesson 22 schedule match is wrong.');
    $assert(($lesson22['reference_present'] ?? false) === true && ($lesson22['join_reference_present'] ?? false) === true, 'Lesson 22 reference presence is wrong.');
    $assert(($lesson22['join_ready'] ?? false) === true && ($lesson22['projection_verified'] ?? false) === true, 'Lesson 22 join readiness is wrong.');

    $lesson23 = $meet['lessons'][23] ?? array();
    $assert(($lesson23['found'] ?? false) === true, 'Lesson 23 row is missing.');
    $assert(($lesson23['classroom_exists'] ?? true) === false, 'Lesson 23 central classroom scenario is wrong.');
    $assert(($lesson23['provider_calendar_projection_state'] ?? '') === 'verified' && ($lesson23['provider_meeting_projection_state'] ?? '') === 'verified', 'Lesson 23 provider projection state is wrong.');
    $assert(($lesson23['provider_join_reference_present'] ?? false) === true, 'Lesson 23 provider join reference is missing.');
    $assert(($lesson23['provider_join_ready'] ?? false) === true && ($lesson23['projection_verified'] ?? false) === true, 'Lesson 23 verified provider projection must not look missing.');
    $assert(($lesson23['join_ready'] ?? false) === true, 'Lesson 23 join readiness is wrong.');

    $booking = $meet['booking_confirmation'] ?? array();
    $assert(($booking['found'] ?? false) === true, 'Booking #9 row is missing.');
    $assert(($booking['confirmation_state'] ?? '') === 'failed', 'Booking #9 confirmation state is wrong.');
    $assert(($booking['classroom_exists'] ?? false) === true, 'Booking #9 classroom is missing.');
    $assert(($booking['classroom_state'] ?? '') === 'blocked' && ($booking['cohost_state'] ?? '') === 'blocked', 'Booking #9 classroom state is wrong.');
    $assert(($booking['join_ready'] ?? true) === false, 'Booking #9 join readiness must be false.');
    $assert(($booking['failure_code'] ?? '') === 'meet_cohost_assignment_blocked', 'Booking #9 failure code is wrong.');
    $assert(($booking['attempt_count'] ?? 0) === 6 && array_key_exists('next_attempt_at', $booking) && $booking['next_attempt_at'] === null, 'Booking #9 retry state is wrong.');

    $meetJson = json_encode($meet, JSON_UNESCAPED_SLASHES);
    foreach (array('@', 'ciphertext', 'access_token', 'refresh_token', 'client_secret', 'client_id', 'organizer_email', 'teacher_email', 'student_email', 'teacher_email_digest', 'student_email_digest', 'event_digest', 'meet_uri_digest', 'conference_digest', 'space_name', 'calendar_id', 'provider_payload', 'meeting_code', 'secret-provider-text', 'ciphertext', 'nonce', 'key_version') as $forbidden) {
        $assert(strpos($meetJson, $forbidden) === false, 'Meet diagnostic leaked a sensitive field or raw address: ' . $forbidden);
    }

    $notification = $out['notification_operational'] ?? null;
    $assert(is_array($notification) && ($notification['read_only'] ?? false) === true, 'Notification operational section must be present and read-only.');
    $rule = $notification['rule_engine'] ?? array();
    $assert(($rule['cutover_option_present'] ?? false) === true, 'Rule cutover option presence is wrong.');
    $assert(($rule['cutover_map'] ?? array()) === array('booking.confirmed.student' => true, 'lesson.reminder.student' => false), 'Rule cutover map must keep only valid event keys and booleans.');
    $assert(($rule['cutover_enabled_count'] ?? 0) === 1 && ($rule['cutover_enabled_events'] ?? array()) === array('booking.confirmed.student'), 'Rule cutover enabled events are wrong.');
    $assert(($rule['rule_definition_states']['active'] ?? 0) === 2, 'Rule definition state counts are wrong.');
    $assert(($rule['rule_event_states']['pending'] ?? 0) === 3, 'Rule event state counts are wrong.');
    $assert(($rule['rule_delivery_states']['scheduled'] ?? 0) === 4, 'Rule delivery state counts are wrong.');
    $ruleAttempts = $rule['rule_attempt_outcomes'][0] ?? array();
    $assert(($ruleAttempts['channel'] ?? '') === 'email' && ($ruleAttempts['state'] ?? '') === 'succeeded' && ($ruleAttempts['outcome_code'] ?? '') === 'sent' && ($ruleAttempts['total'] ?? 0) === 5, 'Rule attempt aggregate is wrong.');
    $assert(!array_key_exists('payload', $ruleAttempts) && !array_key_exists('contact_envelope', $ruleAttempts), 'Rule attempt aggregate must whitelist safe fields.');
    $assert(($rule['rule_version_states']['active'] ?? 0) === 2 && ($rule['rule_version_states']['superseded'] ?? 0) === 1, 'Rule version state counts are wrong.');
    $assert(($rule['rule_events_pending_older_15m'] ?? 0) === 4 && ($rule['rule_events_pending_older_60m'] ?? 0) === 5, 'Rule event age buckets are wrong.');
    $assert(($rule['rule_deliveries_due'] ?? 0) === 3 && ($rule['rule_deliveries_overdue_15m'] ?? 0) === 1 && ($rule['rule_deliveries_retry_due'] ?? 0) === 2 && ($rule['rule_deliveries_retry_next_hour'] ?? 0) === 6 && ($rule['rule_suppressed_deliveries'] ?? 0) === 7, 'Rule delivery buckets and suppression counts are wrong.');
    $logCodes = array_column($rule['rule_log_codes_24h'] ?? array(), 'total', 'code');
    $assert(($logCodes['rate_limited'] ?? 0) === 2 && ($logCodes['other'] ?? 0) === 1, 'Rule log codes must be normalized to safe codes.');
    $canonical = $notification['canonical_queue'] ?? array();
    $assert(($canonical['notification_states']['pending'] ?? 0) === 5 && ($canonical['notification_states']['delivered'] ?? 0) === 7, 'Canonical notification state counts are wrong.');
    $assert(($canonical['notification_pending_older_15m'] ?? 0) === 2 && ($canonical['notification_pending_older_60m'] ?? 0) === 3 && ($canonical['suppressed_notifications'] ?? 0) === 4, 'Canonical notification age/suppression counts are wrong.');
    $assert(($canonical['outbox_by_status']['pending'] ?? 0) === 6 && ($canonical['outbox_pending_older_15m'] ?? 0) === 1 && ($canonical['outbox_pending_older_60m'] ?? 0) === 2, 'Notification outbox status/age counts are wrong.');
    $assert(($canonical['attempts_leased_older_15m'] ?? 0) === 1 && ($canonical['attempt_expired_leases'] ?? 0) === 2, 'Canonical attempt lease counts are wrong.');
    $assert(($canonical['deliveries_unapplied'] ?? 0) === 4 && ($canonical['deliveries_observed_24h'] ?? 0) === 6, 'Canonical delivery age/applicability counts are wrong.');
    $assert(($canonical['suppression_states']['active'] ?? 0) === 2 && ($canonical['suppression_states']['released'] ?? 0) === 1, 'Canonical suppression state counts are wrong.');
    $assert(($canonical['provider_webhook_replays']['total_replays'] ?? 0) === 3 && ($canonical['provider_webhook_replays']['replayed_events'] ?? 0) === 2, 'Provider webhook replay counters are wrong.');
    $attemptOutcome = $canonical['attempt_outcomes'][0] ?? array();
    $assert(($attemptOutcome['state'] ?? '') === 'leased' && ($attemptOutcome['outcome_code'] ?? '') === 'timeout' && ($attemptOutcome['failure_class'] ?? '') === 'network' && ($attemptOutcome['total'] ?? 0) === 1, 'Canonical attempt aggregate is wrong.');
    $assert(!array_key_exists('secret', $attemptOutcome) && !array_key_exists('contact_digest', $attemptOutcome), 'Canonical attempt aggregate must whitelist safe fields.');
    $delivery = $canonical['deliveries'][0] ?? array();
    $assert(($delivery['delivery_state'] ?? '') === 'delivered' && ($delivery['applied'] ?? null) === true && ($delivery['total'] ?? 0) === 8, 'Canonical delivery aggregate is wrong.');
    $providerMessage = $canonical['provider_message_states'][0] ?? array();
    $assert(($providerMessage['provider'] ?? '') === 'meta' && ($providerMessage['channel'] ?? '') === 'whatsapp' && ($providerMessage['state'] ?? '') === 'sent' && ($providerMessage['total'] ?? 0) === 9, 'Provider message aggregate is wrong.');
    $assert(!array_key_exists('payload', $providerMessage) && !array_key_exists('contact_envelope', $providerMessage), 'Provider message aggregate must whitelist safe fields.');
    $webhook = $canonical['provider_webhook_outcomes'][0] ?? array();
    $assert(($webhook['provider'] ?? '') === 'meta' && ($webhook['event_type'] ?? '') === 'statuses' && ($webhook['outcome_code'] ?? '') === 'ok' && ($webhook['total'] ?? 0) === 4, 'Provider webhook aggregate is wrong.');
    $assert(!array_key_exists('payload', $webhook) && !array_key_exists('provider_event_reference_digest', $webhook), 'Provider webhook aggregate must whitelist safe fields.');
    $workers = $notification['worker_health'] ?? array();
    $dispatch = $workers['dispatch'] ?? array();
    $dispatchHookOk = array_key_exists('hook_registered', $dispatch) && $dispatch['hook_registered'] === null && ($dispatch['hook_registration_status'] ?? '') === 'unavailable_isolated_bootstrap';
    $dispatchHealthOk = ($dispatch['health']['last_outcome'] ?? '') === 'success' && ($dispatch['health']['last_success_at'] ?? '') === gmdate('Y-m-d H:i:s', 1790000120);
    $ruleWorker = $workers['rule_dispatch'] ?? array();
    $ruleHealthOk = ($ruleWorker['health']['last_outcome'] ?? '') === 'failed' && ($ruleWorker['health']['last_failure_error_code'] ?? '') === 'provider_error' && ($ruleWorker['health']['consecutive_failures'] ?? 0) === 2 && ($ruleWorker['health']['active_run_count'] ?? 0) === 1 && ($ruleWorker['health']['timed_out_run_count'] ?? 0) === 1;
    if (in_array($mode, array_merge(array('legacy_cron'), $malformedModes), true)) {
        $expectedStatus = $mode === 'legacy_cron' ? 'legacy_versionless' : 'malformed';
        $assert(($dispatch['class_loaded'] ?? false) === true && $dispatchHookOk && ($dispatch['schedule_read_status'] ?? '') === $expectedStatus && array_key_exists('scheduled', $dispatch) && $dispatch['scheduled'] === null && $dispatch['occurrences'] === null && ($dispatch['schedule_status'] ?? '') === 'unavailable', 'Unavailable cron notification dispatch status must be explicit.');
        $assert($dispatchHealthOk, 'Notification dispatch worker health values are wrong.');
        $assert(($ruleWorker['schedule_read_status'] ?? '') === $expectedStatus && array_key_exists('scheduled', $ruleWorker) && $ruleWorker['scheduled'] === null && ($ruleWorker['schedule_status'] ?? '') === 'unavailable', 'Unavailable cron rule dispatch status must be explicit.');
        $assert($ruleHealthOk, 'Notification rule dispatch worker health values are wrong.');
    } else {
        $assert(($dispatch['class_loaded'] ?? false) === true && $dispatchHookOk && ($dispatch['scheduled'] ?? false) === true && ($dispatch['occurrences'] ?? 0) === 1 && ($dispatch['recurrence'] ?? '') === 'dzn_two_minutes', 'Notification dispatch worker health scheduling is wrong.');
        $assert($dispatchHealthOk && ($dispatch['schedule_status'] ?? '') === 'scheduled' && ($dispatch['overdue'] ?? true) === false && ($dispatch['health_attention'] ?? false) === true, 'Notification dispatch worker scheduling/attention flags are wrong.');
        $assert(($ruleWorker['scheduled'] ?? false) === true, 'Notification rule dispatch scheduling is wrong.');
        $assert($ruleHealthOk && ($ruleWorker['schedule_status'] ?? '') === 'scheduled' && ($ruleWorker['overdue'] ?? true) === false && ($ruleWorker['health_attention'] ?? false) === true, 'Notification rule dispatch scheduling/attention flags are wrong.');
    }
    $readiness = $notification['provider_readiness'] ?? array();
    $assert(($readiness['status'] ?? '') === 'partial_isolated_bootstrap' && ($readiness['credential_read_status'] ?? '') === 'unavailable_isolated_bootstrap' && ($readiness['notification_runtime_status'] ?? '') === 'unavailable_isolated_bootstrap', 'Provider readiness must report isolated credential/runtime unavailability.');
    foreach (array('whatsapp_send_ready', 'whatsapp_webhook_ready', 'sms_ir_verified', 'notification_runtime_configured') as $field) {
        $assert(array_key_exists($field, $readiness) && $readiness[$field] === null, 'Decryption-dependent readiness must be null: ' . $field);
    }
    $presence = $readiness['configuration_presence'] ?? array();
    foreach (array('integration_settings_option_present', 'sms_ir_credential_present', 'sms_ir_sender_present', 'sms_ir_test_success_recorded', 'whatsapp_phone_identifier_present', 'whatsapp_credential_present', 'whatsapp_signing_credential_present', 'whatsapp_webhook_verification_present', 'google_application_identifier_present', 'google_application_credential_present') as $field) {
        $assert(($presence[$field] ?? false) === true, 'Presence-only credential read must be true: ' . $field);
    }
    $notificationJson = (string) json_encode($notification, JSON_UNESCAPED_SLASHES);
    foreach (array('secret-provider-text', 'secret-recipient', 'secret-digest', 'secret-message-body', 'secret-webhook-body', 'secret-provider-ref', 'contact_envelope', 'recipient_digest', 'provider_event_reference_digest', 'access_token', 'app_secret', 'payload', 'v1:', 'unit-google-client-id', 'unit-sender', 'unit-phone-number-id', substr(base64_encode(str_repeat('g', 64)), 0, 24)) as $forbidden) {
        $assert(strpos($notificationJson, $forbidden) === false, 'Notification operational diagnostic leaked a sensitive field or raw text: ' . $forbidden);
    }
    $assert(array_key_exists('google_oauth_configured', $out) && $out['google_oauth_configured'] === null && ($out['google_oauth_status'] ?? '') === 'unavailable_isolated_bootstrap', 'Top-level Google OAuth configured state must be unavailable.');
    $runtime = $out['runtime_compatibility'] ?? null;
    $assert(is_array($runtime) && ($runtime['read_only'] ?? false) === true, 'Runtime compatibility section must be present and read-only.');
    $assert(($runtime['wp_cli_php_version'] ?? '') === PHP_VERSION && ($runtime['wp_cli_sapi'] ?? '') === PHP_SAPI, 'Runtime compatibility CLI identity is wrong.');
    $assert(array_key_exists('wp_cron_disabled', $runtime) && ($runtime['htaccess_present_and_readable'] ?? false) === true && is_array($runtime['htaccess_php_handler_tokens'] ?? null), 'Runtime compatibility structure is wrong.');
    $handlerTokens = $runtime['htaccess_php_handler_tokens'];
    $expectedHandlers = array('application/x-httpd-ea-php81', 'application/x-httpd-php', 'application/x-httpd-php83', 'lsphp81');
    sort($handlerTokens);
    sort($expectedHandlers);
    $assert($handlerTokens === $expectedHandlers, 'Runtime .htaccess PHP handler token extraction is wrong.');
    $runtimeJson = (string) json_encode($runtime, JSON_UNESCAPED_SLASHES);
    foreach (array('secret-token', '/home/user', 'comment-secret', 'php<script>', 'httpd-' . str_repeat('a', 20)) as $forbidden) {
        $assert(strpos($runtimeJson, $forbidden) === false, 'Runtime compatibility diagnostic leaked raw .htaccess content: ' . $forbidden);
    }
    $assert(($runtime['web_php_version_status'] ?? '') === 'requires_authorised_host_operator_or_shell_probe_evidence' && ($runtime['worker_runtime_status'] ?? '') === 'requires_authorised_host_operator_or_shell_probe_evidence', 'Runtime compatibility unverified status must remain explicit.');

    $backup = $out['backup_recovery'] ?? null;
    $assert(is_array($backup) && ($backup['read_only'] ?? false) === true, 'Backup recovery audit section must be present and read-only.');
    $updraft = $backup['updraftplus'] ?? null;
    $assert(is_array($updraft) && ($updraft['installed'] ?? false) === true && ($updraft['active'] ?? false) === true && ($updraft['version'] ?? '') === '1.24.99', 'UpdraftPlus plugin metadata detection is wrong.');
    $assert(($updraft['premium_installed'] ?? false) === true && ($updraft['premium_active'] ?? true) === false && ($updraft['component_count'] ?? 0) === 2, 'UpdraftPlus premium metadata detection is wrong.');
    $assert(!is_file($dznUpdraftPluginRoot . '/executed.marker'), 'UpdraftPlus plugin header scan must never execute plugin code.');
    $assert(($updraft['option_presence']['main_settings'] ?? false) === true && ($updraft['option_presence']['backup_history'] ?? false) === true && ($updraft['option_presence']['addons_options'] ?? false) === true && ($updraft['option_presence']['last_backup'] ?? false) === true, 'UpdraftPlus option presence is wrong.');
    $assert(($updraft['schedule']['files_frequency'] ?? '') === 'weekly' && ($updraft['schedule']['database_frequency'] ?? '') === 'daily' && ($updraft['schedule']['retain_files'] ?? null) === 2 && ($updraft['schedule']['retain_database'] ?? null) === 4 && ($updraft['schedule']['incremental'] ?? true) === false, 'UpdraftPlus schedule/retention sanitization is wrong.');
    $assert(($updraft['coverage']['core'] ?? true) === false && ($updraft['coverage']['plugins'] ?? false) === true && ($updraft['coverage']['themes'] ?? false) === true && ($updraft['coverage']['uploads'] ?? false) === true && ($updraft['coverage']['mu_plugins'] ?? false) === true && ($updraft['coverage']['others'] ?? false) === true && ($updraft['coverage']['wp_config'] ?? false) === true, 'UpdraftPlus coverage booleans are wrong.');
    $assert(($updraft['coverage']['additional_directories_count'] ?? 0) === 1 && ($updraft['coverage']['exclude_rule_count'] ?? 0) === 1, 'UpdraftPlus directory/exclusion counts are wrong.');
    $assert(($updraft['remote']['google_drive_selected'] ?? false) === true && ($updraft['remote']['google_drive_folder_set'] ?? false) === true && ($updraft['remote']['google_drive_auth_material_present'] ?? false) === true && ($updraft['remote']['encryption_configured'] ?? false) === true && ($updraft['remote']['service_labels'] ?? array()) === array('googledrive'), 'UpdraftPlus remote/encryption presence is wrong.');
    $assert(($updraft['history']['backup_set_count'] ?? 0) === 1 && ($updraft['history']['malformed_entry_count'] ?? 0) === 1 && ($updraft['history']['latest_backup_utc'] ?? '') === gmdate('Y-m-d H:i:s', 1790000000) && ($updraft['history']['latest_backup_status'] ?? '') === 'finished' && ($updraft['history']['latest_backup_has_database'] ?? false) === true && ($updraft['history']['latest_backup_has_files'] ?? false) === true && ($updraft['history']['latest_backup_db_bytes'] ?? null) === 1234 && ($updraft['history']['latest_backup_files_bytes'] ?? null) === 5678 && ($updraft['history']['remote_service_backup_count'] ?? 0) === 1, 'UpdraftPlus history sanitization is wrong.');
    $assert(($updraft['licence']['licence_key_present'] ?? false) === true && ($updraft['licence']['email_present'] ?? false) === true && ($updraft['licence']['password_present'] ?? false) === true && ($updraft['licence']['status'] ?? '') === 'active' && ($updraft['licence']['expires_utc'] ?? '') === gmdate('Y-m-d H:i:s', 1893456000), 'UpdraftPlus licence presence sanitization is wrong.');
    $backupJson = (string) json_encode($backup, JSON_UNESCAPED_SLASHES);
    foreach (array(
        'secret-updraft-encryption-passphrase', 'secret-gdrive-folder-name', 'secret-gdrive-token',
        'secret-updraft-history-nonce', 'secret-licence-email@example.invalid', 'secret-licence-password',
        'secret-licence-key', 'secret-updraft-last-backup-value', 'secret-malformed-history',
        '/secret/updraft-additional-path', 'secret-updraft-exclude-path', 'updraftplus/updraftplus.php',
    ) as $forbidden) {
        $assert(strpos($backupJson, $forbidden) === false, 'Backup recovery audit leaked a secret/raw option/path: ' . $forbidden);
    }

    $isolated = $out['isolated_bootstrap'] ?? null;
    $assert(is_array($isolated) && ($isolated['read_only'] ?? false) === true, 'Isolated bootstrap section must be present and read-only.');
    $assert(($isolated['plugin_bootstrap_executed'] ?? true) === false, 'Plugin bootstrap must never execute.');
    if ($mode === 'isolated_stub') {
        $assert(($isolated['plugin_root_found'] ?? false) === true && ($isolated['plugin_bootstrap_file_read'] ?? false) === true, 'Isolated fixture plugin root must be read textually.');
        $assert(!is_file($dznIsolatedPluginRoot . '/bootstrap-executed.marker'), 'Plugin bootstrap must not be included or executed.');
        $assert(($out['build'] ?? null) === 'main-stubbuild' && ($out['platform_version'] ?? null) === '0.1.0', 'Bootstrap definitions must be read without executing the bootstrap.');
    } else {
        $assert(($isolated['plugin_root_found'] ?? true) === false && ($isolated['plugin_bootstrap_file_read'] ?? true) === false, 'Unit fixture has no plugin root; bootstrap must not be read.');
    }
    $assert(($isolated['runtime_hooks_observed'] ?? true) === false && ($isolated['runtime_hooks_status'] ?? '') === 'unavailable_isolated_bootstrap', 'Runtime hooks must be unavailable regardless of plugin-root discovery.');
    $assert(($isolated['wp_cron_execution_suppressed'] ?? false) === true, 'WP-Cron execution suppression must be declared.');
    $assert(($meet['worker']['hook_registration_status'] ?? '') === 'unavailable_isolated_bootstrap', 'Worker hook status must be unavailable.');
    $assert(($notification['provider_readiness']['notification_runtime_status'] ?? '') === 'unavailable_isolated_bootstrap', 'Notification runtime status must be unavailable.');
    $assert($wpdb->suppress === true, 'Diagnostic must suppress raw database error output.');
    $assert($GLOBALS['dzn_diag_wp_salt_calls'] === 0, 'Diagnostic must never call wp_salt().');
    $assert($GLOBALS['dzn_diag_wp_cron_array_calls'] === 0, 'Diagnostic must never call WordPress _get_cron_array().');
    foreach (array('init:wp_cron', 'init:wp_schedule_update_checks', 'init:wp_schedule_delete_old_privacy_export_files', 'init:wp_schedule_personal_data_cleanup_requests', 'shutdown:_wp_cron') as $removedHook) {
        $assert(in_array($removedHook, $GLOBALS['dzn_diag_removed_actions'], true), 'Diagnostic must remove process-local root cron hook: ' . $removedHook);
    }
    foreach ($GLOBALS['dzn_diag_decrypt_calls'] as $callName => $callCount) {
        $assert($callCount === 0, 'Diagnostic must never invoke credential/reference decryption path: ' . $callName);
    }
    if ($mode === 'legacy_booking_recovery') {
        $assert(array_key_exists('available', $meet['booking_recovery'] ?? array()) && $meet['booking_recovery']['available'] === false && ($meet['booking_recovery']['error'] ?? '') === 'booking_recovery_isolated_read_unavailable', 'Prior plugin without isolated booking method must fail closed.');
        $assert($GLOBALS['dzn_diag_recovery_constructor_calls'] === 0 && $GLOBALS['dzn_diag_recovery_legacy_calls'] === 0 && $GLOBALS['dzn_diag_recovery_isolated_calls'] === 0, 'Prior plugin booking service must not be invoked.');
    } else {
        $assert(($meet['booking_recovery']['available'] ?? false) === true && ($meet['booking_recovery']['organizer_read_status'] ?? '') === 'unavailable_isolated_bootstrap', 'Booking recovery must report organizer health unavailable.');
        $assert($GLOBALS['dzn_diag_recovery_constructor_calls'] === 1 && $GLOBALS['dzn_diag_recovery_isolated_calls'] === 1 && $GLOBALS['dzn_diag_recovery_legacy_calls'] === 0, 'Candidate booking recovery must call only the isolated read method.');
    }

    $migration = $out['migration_readiness'] ?? null;
    $assert(is_array($migration) && ($migration['read_only'] ?? false) === true, 'Migration readiness diagnostic section must be present and read-only.');
    if ($mode !== 'hardening') {
        $assert(($migration['schema_option'] ?? '') === '58' && ($out['schema'] ?? '') === '58' && ($migration['schema_option_status'] ?? '') === 'valid' && ($out['schema_status'] ?? '') === 'valid', 'Validated schema option must match in both fields.');
    }
    $assert(($migration['completed_marker_count'] ?? 0) === 1, 'Migration readiness marker summary is wrong.');
    $assert(($migration['completed_093_teacher_principal_role_backfill'] ?? true) === false, 'Migration readiness must expose the 093 marker state.');
    $roleIntegrity = $out['teacher_role_integrity'] ?? null;
    $assert(is_array($roleIntegrity) && ($roleIntegrity['read_only'] ?? false) === true, 'Teacher role integrity diagnostic section must be present and read-only.');
    $assert(($roleIntegrity['role_change_origin_audit_scope'] ?? '') === 'platform_lifecycle_events_only_no_native_wordpress_role_edit_audit' && ($roleIntegrity['native_wordpress_role_edit_audit'] ?? '') === 'unavailable', 'Teacher role integrity must state its audit coverage limits honestly.');

    $rollback = $out['rollback_compatibility'] ?? null;
    $assert(is_array($rollback) && ($rollback['read_only'] ?? false) === true, 'Rollback compatibility section must be present and read-only.');
    $assert(($rollback['automatic_rollback_guard'] ?? '') === 'refuses_previous_release_without_intro_obligation_support_when_rows_exist', 'Rollback compatibility must state the intro mapping guard.');

    $financial = $out['financial_operational'] ?? null;
    $assert(is_array($financial) && ($financial['read_only'] ?? false) === true, 'Financial operational section must be present and read-only.');
    $actors = $meet['attendance_actors'] ?? null;
    $assert(is_array($actors) && ($actors['read_only'] ?? false) === true, 'Attendance actor diagnostic section must be present and read-only.');
    $operational = $out['operational_verification'] ?? null;
    $assert(is_array($operational) && ($operational['read_only'] ?? false) === true, 'Operational verification section must be present and read-only.');
    $financeVerification = $operational['finance_exception_verification'] ?? array();
    $attendanceVerification = $operational['attendance_delivery_verification'] ?? array();
    $studentVerification = $operational['student_payment_verification'] ?? array();
    $directTermVerification = $operational['direct_term_verification'] ?? array();
    $assert(($financeVerification['read_only'] ?? false) === true && ($attendanceVerification['read_only'] ?? false) === true && ($studentVerification['read_only'] ?? false) === true && ($directTermVerification['read_only'] ?? false) === true, 'Operational verification subsections must be explicitly read-only.');
    if ($mode === 'operational_verification') {
        $financeCase = getenv('DZN_DIAG_FINANCE_CASE') ?: 'default';
        $expectedFinanceStatus = array('open_exceptions' => 'ok', 'resolved_exceptions' => 'ok', 'batch_runs' => 'ok', 'open_exception_contexts' => 'ok', 'draft_refusals' => 'ok');
        if (in_array($financeCase, array('rate_read_failed', 'snapshot_read_failed'), true)) $expectedFinanceStatus['open_exception_contexts'] = 'read_failed';
        if ($financeCase === 'base_failed') { $expectedFinanceStatus['open_exceptions'] = 'read_failed'; $expectedFinanceStatus['open_exception_contexts'] = 'read_failed'; }
        $assert(($financeVerification['read_status'] ?? array()) === $expectedFinanceStatus, 'Finance exception verification read status is wrong: ' . $financeCase);
        $openContexts = $financeVerification['open_exception_contexts'] ?? array();
        $operatorAuthority = $operational['finance_operator_authority'] ?? array();
        if ($financeCase === 'base_failed') {
            $assert($openContexts === array(), 'Open exception contexts must be empty when base exceptions are unreadable.');
        } elseif ($financeCase === 'missing_lesson') {
            $assert(count($openContexts) === 1 && ($openContexts[0]['lesson_present'] ?? true) === false && ($openContexts[0]['read_status'] ?? '') === 'lesson_missing', 'Missing lesson context must be distinguished from read failure.');
        } else {
            $assert(count($openContexts) === 1 && ($openContexts[0]['lesson_id'] ?? 0) === 502 && ($openContexts[0]['student_reference'] ?? '') === 'DZN-STU-000035', 'Open exception lesson/student context is wrong.');
            $assert(($openContexts[0]['payability_present'] ?? false) === true && ($openContexts[0]['payability_disposition'] ?? '') === 'payable', 'Open exception payability presence/disposition is wrong.');
            $rem = $openContexts[0]['remuneration_evidence'] ?? array();
            if ($financeCase === 'rate_read_failed') {
                $assert(($rem['read_status'] ?? '') === 'read_failed' && ($openContexts[0]['read_status'] ?? '') === 'partial_read_failed' && ($rem['canonical_resolution']['reason'] ?? '') === 'read_failed', 'Rate read failure must propagate to context and resolution status.');
            } elseif ($financeCase === 'snapshot_read_failed') {
                $assert(($rem['read_status'] ?? '') === 'ok' && ($openContexts[0]['snapshot_evidence']['snapshot_read_status'] ?? '') === 'read_failed' && ($openContexts[0]['snapshot_evidence']['capture_command_read_status'] ?? '') === 'read_failed' && ($openContexts[0]['read_status'] ?? '') === 'partial_read_failed', 'Snapshot/capture read failure must propagate to context status.');
            } else {
                $assert(($rem['read_status'] ?? '') === 'ok' && ($openContexts[0]['snapshot_evidence']['snapshot_read_status'] ?? '') === 'ok' && ($openContexts[0]['snapshot_evidence']['snapshot_present'] ?? true) === false && ($openContexts[0]['read_status'] ?? '') === 'ok', 'Open context nested read status is wrong.');
                $res = $rem['canonical_resolution'] ?? array();
                if ($financeCase === 'course') {
                    $assert(($rem['covering_count'] ?? 0) === 3 && ($res['resolved'] ?? false) === true && ($res['winning_specificity'] ?? '') === 'teacher_course' && ($res['rate_id'] ?? 0) === 11 && ($res['amount_minor'] ?? 0) === 200000 && ($res['withdrawn_count'] ?? 0) === 1 && ($rem['rate_missing_for_occurrence'] ?? true) === false, 'Course precedence/withdrawn rate resolution is wrong.');
                } elseif ($financeCase === 'withdrawn') {
                    $assert(($rem['covering_count'] ?? 0) === 1 && ($rem['rate_resolution_status'] ?? '') === 'rate_missing_for_lesson' && ($res['resolved'] ?? true) === false && ($res['reason'] ?? '') === 'rate_missing_for_lesson' && ($rem['rate_missing_for_occurrence'] ?? false) === true, 'Withdrawn-only rate must resolve as missing.');
                } elseif ($financeCase === 'ambiguous') {
                    $assert(($rem['covering_count'] ?? 0) === 2 && ($rem['rate_resolution_status'] ?? '') === 'ambiguous_teacher_rate' && ($res['resolved'] ?? true) === false && ($res['reason'] ?? '') === 'ambiguous_teacher_rate' && ($rem['rate_missing_for_occurrence'] ?? true) === false, 'Ambiguous rate coverage must fail closed separately from missing.');
                } elseif ($financeCase === 'no_rate') {
                    $assert(($rem['covering_count'] ?? 1) === 0 && ($rem['rate_resolution_status'] ?? '') === 'rate_missing_for_lesson' && ($res['resolved'] ?? true) === false && ($res['reason'] ?? '') === 'rate_missing_for_lesson' && ($rem['rate_missing_for_occurrence'] ?? false) === true, 'No covering rate must resolve as missing.');
                } elseif ($financeCase === 'invalid_rate' || $financeCase === 'invalid_scope') {
                    $assert(($rem['covering_count'] ?? 0) === 1 && ($rem['covering_records'][0]['integrity_valid'] ?? true) === false && ($rem['rate_resolution_status'] ?? '') === 'rate_state_not_resolvable' && ($res['resolved'] ?? true) === false && ($res['reason'] ?? '') === 'rate_state_not_resolvable' && array_key_exists('rate_missing_for_occurrence', $rem) && $rem['rate_missing_for_occurrence'] === null, 'Corrupt rate row must fail closed as rate_state_not_resolvable.');
                } elseif ($financeCase === 'truncated') {
                    $assert(($rem['covering_count'] ?? 0) === 101 && ($rem['covering_truncated'] ?? false) === true && count($rem['covering_records'] ?? array()) === 100 && ($rem['rate_resolution_status'] ?? '') === 'rate_evidence_truncated' && ($res['resolved'] ?? true) === false && array_key_exists('rate_missing_for_occurrence', $rem) && $rem['rate_missing_for_occurrence'] === null, 'Covering rate truncation must fail closed and be explicit.');
                } elseif ($financeCase === 'occurrence_missing') {
                    $assert(($rem['occurrence_available'] ?? true) === false && ($rem['covering_count'] ?? 1) === 0 && ($rem['rate_resolution_status'] ?? '') === 'occurrence_anchor_missing' && ($res['reason'] ?? '') === 'occurrence_anchor_missing' && array_key_exists('rate_missing_for_occurrence', $rem) && $rem['rate_missing_for_occurrence'] === null, 'Missing occurrence anchor must not resolve rates.');
                } else {
                    $assert(($rem['covering_count'] ?? 0) === 1 && ($res['resolved'] ?? false) === true && ($res['rate_id'] ?? 0) === 9 && ($rem['rate_missing_for_occurrence'] ?? true) === false, 'Open exception remuneration evidence is wrong.');
                }
            }
        }
        if ($financeCase === 'operator_truncated') {
            $assert(($operatorAuthority['read_only'] ?? false) === true && ($operatorAuthority['users_truncated'] ?? false) === true && ($operatorAuthority['read_status']['users'] ?? '') === 'truncated' && ($operatorAuthority['read_status']['user_lookup'] ?? '') === 'partial_failure' && ($operatorAuthority['target_account']['user_id'] ?? 0) === 77, 'Operator discovery truncation must be explicit and retain the requested target.');
        } elseif ($financeCase === 'operator_invalid') {
            $assert(($operatorAuthority['requested_user_id_valid'] ?? true) === false && array_key_exists('requested_user_id', $operatorAuthority) && $operatorAuthority['requested_user_id'] === null && array_key_exists('target_account', $operatorAuthority) && $operatorAuthority['target_account'] === null && ($operatorAuthority['accounts_count'] ?? 0) === 1 && ($operatorAuthority['read_status']['users'] ?? '') === 'ok' && ($operatorAuthority['read_status']['user_lookup'] ?? '') === 'ok', 'Invalid operator id must be rejected without leaking or breaking discovery.');
        } elseif ($financeCase === 'operator_missing') {
            $assert(($operatorAuthority['requested_user_id_valid'] ?? false) === true && ($operatorAuthority['requested_user_id'] ?? 0) === 999 && array_key_exists('target_account', $operatorAuthority) && $operatorAuthority['target_account'] === null && ($operatorAuthority['accounts_count'] ?? 0) === 1 && ($operatorAuthority['read_status']['users'] ?? '') === 'ok' && ($operatorAuthority['read_status']['user_lookup'] ?? '') === 'partial_failure', 'Nonexistent requested operator must report partial lookup failure and null target.');
        } else {
            $assert(($operatorAuthority['read_only'] ?? false) === true && ($operatorAuthority['target_account']['user_id'] ?? 0) === 77 && ($operatorAuthority['target_account']['statement_disbursement_ready'] ?? false) === true && ($operatorAuthority['target_account']['broad_payment_execution'] ?? true) === false && in_array('subscriber', $operatorAuthority['target_account']['roles'] ?? array(), true), 'Finance operator authority target account is wrong.');
            $assert(($operatorAuthority['accounts_count'] ?? 0) === 1 && ($operatorAuthority['finance_capable_accounts'][0]['user_id'] ?? 0) === 77 && ($operatorAuthority['users_truncated'] ?? false) === false && ($operatorAuthority['candidate_limit'] ?? 0) === 1000 && ($operatorAuthority['read_status']['users'] ?? '') === 'ok' && ($operatorAuthority['read_status']['user_lookup'] ?? '') === 'ok', 'Finance operator authority discovery/filtering is wrong.');
            $assert(in_array('dzn_manage_commercial_policies', $operatorAuthority['policy']['prohibited_unrelated'] ?? array(), true) && in_array('dzn_manage_commercial_promotions', $operatorAuthority['policy']['prohibited_unrelated'] ?? array(), true) && count(array_keys(array_count_values($operatorAuthority['policy']['prohibited_unrelated'] ?? array()), 2)) === 0, 'Finance operator prohibited capability vocabulary is wrong.');
        }
        if ($financeCase !== 'base_failed') {
        $assert(count($financeVerification['open_exception_rows'] ?? array()) === 2 && array_key_exists('lesson_id', $financeVerification['open_exception_rows'][0] ?? array()) && $financeVerification['open_exception_rows'][0]['lesson_id'] === null && ($financeVerification['open_exception_rows'][1]['lesson_id'] ?? 0) === 502, 'Finance exception rows must expose Lesson scope truthfully.');
        $assert(($financeVerification['batch_runs'][0]['period_start'] ?? '') === '2026-11-21 20:30:00' && ($financeVerification['batch_runs'][0]['failed_or_missing_teachers'][0]['teacher_id'] ?? 0) === 15, 'Finance batch-run period/teacher linkage is wrong.');
        $assert(count($financeVerification['candidate_missing_snapshot_lessons'][0]['lessons'] ?? array()) === 1 && ($financeVerification['candidate_missing_snapshot_lessons'][0]['lessons'][0]['lesson_id'] ?? 0) === 501, 'Candidate missing-snapshot Lesson linkage is wrong.');
        $assert(($financeVerification['resolved_snapshot_exceptions']['recent'][0]['capture_recovered_audit'] ?? false) === true && ($financeVerification['resolved_snapshot_exceptions']['recent'][0]['lesson_snapshot_present'] ?? false) === true, 'Resolved exception capture evidence is wrong.');
        $assert(($attendanceVerification['read_status'] ?? array()) === array('cases' => 'ok', 'completed_missing_snapshot' => 'ok', 'past_ended_authorised_without_case' => 'ok'), 'Attendance verification read status must be ok.');
        $attendanceCase = $attendanceVerification['cases'][0] ?? array();
        $assert(($attendanceCase['case_id'] ?? 0) === 21 && ($attendanceCase['snapshot_present'] ?? false) === true && ($attendanceCase['payability_disposition'] ?? '') === 'payable' && ($attendanceCase['statement_line_present'] ?? false) === true, 'Attendance case end-to-end linkage is wrong.');
        $assert(($attendanceVerification['completed_lessons_missing_snapshot'][0]['lesson_id'] ?? 0) === 777 && ($attendanceVerification['past_ended_authorised_without_case'][0]['lesson_id'] ?? 0) === 888, 'Attendance missing-snapshot/ended-lesson details are wrong.');
        $assert(($directTermVerification['read_status']['jobs'] ?? '') === 'ok' && ($directTermVerification['activation_jobs'][0]['state'] ?? '') === 'failed' && ($directTermVerification['activation_jobs'][0]['last_error_code'] ?? '') === 'direct_term_automation_unconfigured' && ($directTermVerification['actor_option_configured'] ?? true) === false, 'Direct-term activation diagnostics are wrong.');
        $assert(($financeVerification['candidate_missing_snapshot_lessons'][0]['exception_ids'] ?? array()) === array(12) && ($financeVerification['candidate_missing_snapshot_lessons'][0]['exception_references'] ?? array()) === array('FINEX-12'), 'Candidate missing-snapshot entries must name their source exceptions.');
        $assert(($studentVerification['requested'] ?? false) === true && ($studentVerification['found'] ?? false) === true && ($studentVerification['student']['student_id'] ?? 0) === 35, 'Student payment verification lookup is wrong.');
        foreach (($studentVerification['read_status'] ?? array()) as $sectionKey => $sectionStatus) {
            $assert($sectionStatus === 'ok', 'Student payment verification read must be ok: ' . $sectionKey);
        }
        $assert(($studentVerification['summary']['offer_count'] ?? 0) === 1 && ($studentVerification['summary']['settled_obligation_count'] ?? 0) === 1 && ($studentVerification['summary']['settlement_provider_modes']['manual'] ?? 0) === 1, 'Student payment summary is wrong.');
        $assert(($studentVerification['payment_evidence'][0]['provider_mode'] ?? '') === 'manual' && ($studentVerification['payment_execution_commands'][0]['result_state'] ?? '') === 'accepted', 'Student payment evidence/command details are wrong.');
        $operationalJson = (string) json_encode($operational, JSON_UNESCAPED_SLASHES);
        foreach (array('secret-teacher-name', 'secret-teacher-email', 'secret-resolution-note', 'secret-student-email', 'secret-student-name', 'secret-conditions', 'secret-promo', 'secret-digest', 'secret-checkout') as $secret) {
            $assert(strpos($operationalJson, $secret) === false, 'Operational verification diagnostic leaked a sensitive/free-text field: ' . $secret);
        }
        }
    }
    if ($mode === 'failed_reads') {
        $assert(($financeVerification['read_status']['open_exceptions'] ?? '') === 'read_failed' && ($attendanceVerification['read_status']['cases'] ?? '') === 'read_failed', 'Operational verification reads must fail closed when tables are unavailable.');
    }
    if ($mode === 'legacy_attendance_service') {
        $legacyReview = $out['attendance_review_presentation'] ?? null;
        $assert(is_array($legacyReview) && ($legacyReview['read_only'] ?? false) === true && ($legacyReview['service_loaded'] ?? false) === true, 'Legacy attendance service probe must load read-only.');
        $assert(($legacyReview['read_status'] ?? '') === 'unavailable', 'Legacy attendance service without lastReadStatus must report unavailable, not ok/read_failed.');
    }

    if (in_array($mode, array('default', 'isolated_stub'), true)) {
        $assert(($migration['teacher_principal_projection_mismatch_count'] ?? null) === 1, 'Teacher principal projection drift count is wrong.');
        $assert(($migration['teacher_principal_role_backfill_expected_count'] ?? null) === 2 && ($migration['teacher_principal_role_backfill_missing_role_count'] ?? null) === 1, 'Teacher principal role backfill drift counts are wrong.');
        $assert(($migration['migration_lock_present'] ?? true) === false, 'Absent migration lock option must be false.');
        $assert(($migration['read_status'] ?? array()) === array('role_backfill' => 'ok', 'projection' => 'ok', 'migration_lock_option' => 'ok'), 'Migration read status must be ok.');
        $assert(($roleIntegrity['active_teacher_principal_count'] ?? null) === 2 && ($roleIntegrity['teacher_role_present_count'] ?? null) === 1 && ($roleIntegrity['teacher_role_missing_count'] ?? null) === 1, 'Teacher role integrity counts are wrong.');
        $assert(($roleIntegrity['role_state_counts'] ?? array()) === array('teacher_role_only' => 1, 'teacher_plus_subscriber' => 0, 'teacher_plus_other_roles' => 0, 'missing_teacher_role_subscriber' => 1, 'missing_teacher_role_other' => 0), 'Teacher role state buckets are wrong.');
        $assert(($roleIntegrity['role_audit_event_counts'] ?? null) === array(), 'Teacher role audit event aggregate must be an empty successful list when none are recorded.');
        $assert(($roleIntegrity['read_status'] ?? array()) === array('role_directory' => 'ok', 'user_role_lookup' => 'ok', 'role_audit_events' => 'ok'), 'Teacher role integrity read status must be ok.');
        $assert(($rollback['intro_obligation_mapping_count'] ?? null) === 0 && ($rollback['pre_1390_code_compatible'] ?? null) === true && ($rollback['read_status'] ?? '') === 'ok', 'Rollback compatibility must report zero intro mappings as compatible.');
        $assert(($financial['unmatched_evidence_count'] ?? 0) === 2 && ($financial['deferred_evidence_count'] ?? 0) === 1 && ($financial['rejected_evidence_count'] ?? 0) === 3 && ($financial['reversed_evidence_count'] ?? 0) === 5, 'Financial evidence state counts are wrong.');
        $assert(($financial['reconciliation_pending_exception_count'] ?? 0) === 6 && ($financial['legacy_unmarked_accepted_chargeback_count'] ?? 0) === 1, 'Financial exception/reconciliation counts are wrong.');
        $evidenceFirst = $financial['refund_chargeback_evidence'][0] ?? array();
        $assert(($evidenceFirst['evidence_kind'] ?? '') === 'chargeback' && ($evidenceFirst['processing_state'] ?? '') === 'unmatched' && ($evidenceFirst['reason_code'] ?? '') === 'unmatched_payment_evidence' && ($evidenceFirst['total'] ?? 0) === 2, 'Financial evidence aggregate is wrong.');
        $assert(array_key_exists('reason_code', $financial['refund_chargeback_evidence'][1] ?? array()) && $financial['refund_chargeback_evidence'][1]['reason_code'] === null, 'Empty evidence reason must normalise to null.');
        $openReasons = array_column($financial['open_commercial_exceptions'] ?? array(), 'total', 'reason_code');
        $assert(($openReasons['conflicting_payment_evidence'] ?? 0) === 3 && ($openReasons['other'] ?? 0) === 1 && !isset($openReasons['secret-provider-text']), 'Open commercial exception reasons must be normalised safely.');
        $financeReasons = array_column($financial['open_finance_exceptions'] ?? array(), 'total', 'reason_code');
        $assert(($financeReasons['reconciliation_finding_open'] ?? 0) === 2 && ($financeReasons['other'] ?? 0) === 1, 'Open finance exception aggregate is wrong.');
        $commandMap = array();
        foreach (($financial['reconciliation_command_states'] ?? array()) as $row) $commandMap[($row['operation'] ?? '') . '|' . ($row['result_state'] ?? '')] = $row['total'] ?? 0;
        $assert(($commandMap['reconcile_financial_evidence|accepted'] ?? 0) === 4 && ($commandMap['apply_chargeback_reversal|conflicted'] ?? 0) === 1 && ($commandMap['reconcile_financial_evidence|deferred'] ?? 0) === 3, 'Reconciliation command state aggregate must preserve canonical deferred.');
        $assert(($financial['reconciliation_cursor_option_present'] ?? false) === true && ($financial['reconciliation_cursor_value_valid'] ?? false) === true && ($financial['reconciliation_cursor_keys'] ?? array()) === array('unmatched'), 'Reconciliation cursor option and allowlisted keys are wrong.');
        $assert(($financial['read_status'] ?? array()) === array('evidence' => 'ok', 'commercial_exceptions' => 'ok', 'finance_exceptions' => 'ok', 'reconciliation_commands' => 'ok', 'reconciliation_cursor_option' => 'ok'), 'Financial read status must be ok.');
        $financialJson = (string) json_encode($financial, JSON_UNESCAPED_SLASHES);
        $assert(strpos($financialJson, 'secret-provider-text') === false && strpos($financialJson, 'hidden') === false, 'Financial diagnostic must not expose unrecognised labels or cursor values.');
        $assert(($actors['provider_evidence_configured'] ?? true) === false && ($actors['settlement_configured'] ?? true) === false && ($actors['pending_settlements_count'] ?? 0) === 7, 'Attendance actor readiness/pending counts are wrong.');
        $assert(($actors['actor_probe_status'] ?? '') === 'observed_structural_check' && ($actors['pending_settlements_read'] ?? '') === 'ok', 'Attendance actor probe/read status is wrong.');
    } elseif ($mode === 'edges') {
        $assert(($migration['migration_lock_present'] ?? false) === true, 'Empty migration-lock row must still report present.');
        $assert(($rollback['intro_obligation_mapping_count'] ?? null) === 4 && ($rollback['pre_1390_code_compatible'] ?? null) === false && ($rollback['read_status'] ?? '') === 'ok', 'Present intro_obligation mappings must mark pre-1390 rollback incompatible.');
        $assert(($migration['read_status']['migration_lock_option'] ?? '') === 'ok', 'Migration lock read status must be ok.');
        $evMap = array();
        foreach (($financial['refund_chargeback_evidence'] ?? array()) as $row) {
            $evMap[($row['evidence_kind'] ?? '') . '|' . ($row['processing_state'] ?? '') . '|' . (($row['reason_code'] === null) ? '<null>' : (string) $row['reason_code'])] = $row['total'] ?? 0;
        }
        $assert(($evMap['chargeback|unmatched|unmatched_payment_evidence'] ?? 0) === 2, 'Valid chargeback unmatched label missing.');
        $assert(($evMap['refund|accepted|<null>'] ?? 0) === 1, 'Empty evidence reason missing.');
        $assert(($evMap['refund|accepted|other'] ?? 0) === 7, 'Distinct unknown evidence reasons must merge into one other bucket.');
        $assert(($evMap['refund|other|unmatched_payment_evidence'] ?? 0) === 5, 'Unknown processing state must map to other.');
        $assert(($evMap['other|other|other'] ?? 0) === 6, 'Unknown evidence kind/state/reason must map to one other bucket.');
        $assert(($evMap['chargeback|accepted|chargeback_authoritative_lost'] ?? 0) === 2, 'Chargeback accepted reason must stay allowlisted.');
        $assert(count($evMap) === 6, 'Evidence buckets must coalesce unknown labels.');
        $commReasons = array_column($financial['open_commercial_exceptions'] ?? array(), 'total', 'reason_code');
        $assert(($commReasons['conflicting_payment_evidence'] ?? 0) === 3 && ($commReasons['other'] ?? 0) === 7 && ($commReasons['chargeback_authoritative_lost'] ?? 0) === 5, 'Unknown commercial exception reasons must merge into one other bucket.');
        $finReasons = array_column($financial['open_finance_exceptions'] ?? array(), 'total', 'reason_code');
        $assert(($finReasons['reconciliation_finding_open'] ?? 0) === 1 && ($finReasons['other'] ?? 0) === 5, 'Unknown finance exception reasons must merge into one other bucket.');
        $cmdMap = array();
        foreach (($financial['reconciliation_command_states'] ?? array()) as $row) $cmdMap[($row['operation'] ?? '') . '|' . ($row['result_state'] ?? '')] = $row['total'] ?? 0;
        $assert(($cmdMap['reconcile_financial_evidence|accepted'] ?? 0) === 4 && ($cmdMap['apply_chargeback_reversal|conflicted'] ?? 0) === 1 && ($cmdMap['reconcile_financial_evidence|other'] ?? 0) === 2 && ($cmdMap['other|accepted'] ?? 0) === 3 && ($cmdMap['reconcile_financial_evidence|deferred'] ?? 0) === 5, 'Unknown command labels must merge into one other bucket per grouping and deferred must stay canonical.');
        $assert(($financial['reconciliation_cursor_option_present'] ?? false) === true && ($financial['reconciliation_cursor_value_valid'] ?? false) === true && ($financial['reconciliation_cursor_keys'] ?? null) === array(), 'Present empty cursor array must report valid with no keys.');
        $financialJson = (string) json_encode($financial, JSON_UNESCAPED_SLASHES);
        foreach (array('re_synthetic123', 'another_unknown_reason', 'unknown_kind', 'unknown_state', 'unknown_reason', 'secret-provider-text', 'custom_reason', 'manual_over_refund', 'custom_finance_reason', 'mystery_state', 'other_operation') as $rawLabel) {
            $assert(strpos($financialJson, $rawLabel) === false, 'Financial diagnostic leaked an unallowlisted label: ' . $rawLabel);
        }
        $assert(($actors['provider_evidence_configured'] ?? null) === true && ($actors['settlement_configured'] ?? null) === true, 'Configured attendance actors must report true.');
    } elseif ($mode === 'options_absent') {
        $assert(($financial['reconciliation_cursor_option_present'] ?? true) === false, 'Absent cursor option must report false.');
        $assert(array_key_exists('reconciliation_cursor_value_valid', $financial) && $financial['reconciliation_cursor_value_valid'] === null, 'Absent cursor option value validity must be null.');
        $assert(($financial['reconciliation_cursor_keys'] ?? null) === array(), 'Absent cursor option keys must be an empty list.');
        $assert(($financial['read_status']['reconciliation_cursor_option'] ?? '') === 'ok', 'Absent cursor option is a successful read.');
        $assert(($migration['migration_lock_present'] ?? true) === false, 'Absent migration lock option must report false.');
    } elseif ($mode === 'options_malformed') {
        $assert(($financial['reconciliation_cursor_option_present'] ?? false) === true, 'Present malformed cursor option must report present.');
        $assert(($financial['reconciliation_cursor_value_valid'] ?? true) === false, 'Malformed cursor option value must report invalid.');
        $assert(array_key_exists('reconciliation_cursor_keys', $financial) && $financial['reconciliation_cursor_keys'] === null, 'Malformed cursor option keys must be null.');
        $assert(($financial['read_status']['reconciliation_cursor_option'] ?? '') === 'ok', 'Malformed cursor option is still a successful read.');
        $assert(($actors['provider_evidence_configured'] ?? true) === false && ($actors['settlement_configured'] ?? true) === false, 'Default fixture actors remain invalid/unconfigured.');
    } elseif ($mode === 'hardening') {
        $assert(array_key_exists('schema', $out) && $out['schema'] === null && ($out['schema_status'] ?? '') === 'invalid', 'Malformed stored schema must be null/invalid at top level.');
        $assert(array_key_exists('schema_option', $migration) && $migration['schema_option'] === null && ($migration['schema_option_status'] ?? '') === 'invalid', 'Malformed stored schema must be null/invalid in migration readiness.');
        $assert(strpos($json, '58-malformed') === false && strpos($json, '<script>') === false, 'Malformed stored schema text must never be emitted.');
        $assert(($migration['teacher_principal_role_backfill_expected_count'] ?? null) === 2 && array_key_exists('teacher_principal_role_backfill_missing_role_count', $migration) && $migration['teacher_principal_role_backfill_missing_role_count'] === null, 'Failed role lookup must make missing-role count unavailable.');
        $assert(($migration['read_status']['role_backfill'] ?? '') === 'user_lookup_failed' && ($migration['read_status']['projection'] ?? '') === 'ok', 'Failed role lookup status must be explicit and distinct from zero drift.');
        $assert(($roleIntegrity['active_teacher_principal_count'] ?? null) === 2 && array_key_exists('teacher_role_present_count', $roleIntegrity) && $roleIntegrity['teacher_role_present_count'] === null && array_key_exists('teacher_role_missing_count', $roleIntegrity) && $roleIntegrity['teacher_role_missing_count'] === null && array_key_exists('role_state_counts', $roleIntegrity) && $roleIntegrity['role_state_counts'] === null, 'Failed teacher role lookup must not report partial/zero role counts.');
        $assert(($roleIntegrity['read_status'] ?? array()) === array('role_directory' => 'ok', 'user_role_lookup' => 'user_lookup_failed', 'role_audit_events' => 'ok'), 'Failed teacher role lookup must fail closed in its read status.');
        $cmdMap = array();
        foreach (($financial['reconciliation_command_states'] ?? array()) as $row) $cmdMap[($row['operation'] ?? '') . '|' . ($row['result_state'] ?? '')] = $row['total'] ?? 0;
        $assert(($cmdMap['reconcile_financial_evidence|deferred'] ?? 0) === 3 && !isset($cmdMap['reconcile_financial_evidence|other']), 'Canonical deferred command state must be preserved.');
        $assert(($financial['read_status']['reconciliation_commands'] ?? '') === 'ok', 'Deferred command read must be ok.');
    } elseif ($mode === 'bcp_failed_reads') {
        $assert(($bcp['read_only'] ?? false) === true, 'Business continuity impact section must remain read-only on failed reads.');
        $assert(array_key_exists('total_active', $bcp['students']) && $bcp['students']['total_active'] === null, 'Failed active student count must be null.');
        $assert(array_key_exists('active_by_country_code', $bcp['students']) && $bcp['students']['active_by_country_code'] === null, 'Failed student country grouping must be null.');
        $assert(array_key_exists('introductory_7d', $bcp['scheduled_classes']) && $bcp['scheduled_classes']['introductory_7d'] === null, 'Failed introductory window must be null.');
        $assert(array_key_exists('unsettled_obligations_by_currency', $bcp['outstanding_payments_and_renewals']) && $bcp['outstanding_payments_and_renewals']['unsettled_obligations_by_currency'] === null, 'Failed unsettled obligation grouping must be null.');
        $assert(array_key_exists('portal_notifications_total', $bcp['notification_and_automation_queues']) && $bcp['notification_and_automation_queues']['portal_notifications_total'] === null, 'Failed portal notification total must be null.');
        $assert(strpos($json, 'Simulated database error') === false && strpos($json, 'raw SQL detail') === false, 'Business continuity failed reads must not print raw database error text.');
    } elseif ($mode === 'failed_reads') {
        $assert(array_key_exists('migration_lock_present', $migration) && $migration['migration_lock_present'] === null, 'Failed option probe must report null migration lock presence.');
        $assert(array_key_exists('intro_obligation_mapping_count', $rollback) && $rollback['intro_obligation_mapping_count'] === null && array_key_exists('pre_1390_code_compatible', $rollback) && $rollback['pre_1390_code_compatible'] === null && ($rollback['read_status'] ?? '') === 'read_failed', 'Failed intro mapping read must be null/read_failed (fail closed).');
        $assert(array_key_exists('teacher_principal_projection_mismatch_count', $migration) && $migration['teacher_principal_projection_mismatch_count'] === null && array_key_exists('teacher_principal_role_backfill_expected_count', $migration) && $migration['teacher_principal_role_backfill_expected_count'] === null && array_key_exists('teacher_principal_role_backfill_missing_role_count', $migration) && $migration['teacher_principal_role_backfill_missing_role_count'] === null, 'Failed migration reads must be null, not zero.');
        $assert(($migration['read_status'] ?? array()) === array('role_backfill' => 'read_failed', 'projection' => 'read_failed', 'migration_lock_option' => 'read_failed'), 'Failed migration read status must be explicit.');
        $assert(array_key_exists('active_teacher_principal_count', $roleIntegrity) && $roleIntegrity['active_teacher_principal_count'] === null && array_key_exists('teacher_role_present_count', $roleIntegrity) && $roleIntegrity['teacher_role_present_count'] === null && array_key_exists('teacher_role_missing_count', $roleIntegrity) && $roleIntegrity['teacher_role_missing_count'] === null && array_key_exists('role_state_counts', $roleIntegrity) && $roleIntegrity['role_state_counts'] === null && array_key_exists('role_audit_event_counts', $roleIntegrity) && $roleIntegrity['role_audit_event_counts'] === null, 'Failed teacher role reads must be null, not zero.');
        $assert(($roleIntegrity['read_status'] ?? array()) === array('role_directory' => 'read_failed', 'user_role_lookup' => 'read_failed', 'role_audit_events' => 'read_failed'), 'Failed teacher role read status must be explicit.');
        foreach (array('unmatched_evidence_count', 'deferred_evidence_count', 'rejected_evidence_count', 'reversed_evidence_count', 'reconciliation_pending_exception_count', 'legacy_unmarked_accepted_chargeback_count') as $field) {
            $assert(array_key_exists($field, $financial) && $financial[$field] === null, 'Failed finance count must be null: ' . $field);
        }
        foreach (array('refund_chargeback_evidence', 'open_commercial_exceptions', 'open_finance_exceptions', 'reconciliation_command_states', 'reconciliation_cursor_option_present', 'reconciliation_cursor_value_valid', 'reconciliation_cursor_keys') as $field) {
            $assert(array_key_exists($field, $financial) && $financial[$field] === null, 'Failed finance grouped/option read must be null: ' . $field);
        }
        $assert(($financial['read_status'] ?? array()) === array('evidence' => 'read_failed', 'commercial_exceptions' => 'read_failed', 'finance_exceptions' => 'read_failed', 'reconciliation_commands' => 'read_failed', 'reconciliation_cursor_option' => 'read_failed'), 'Failed finance read status must be explicit.');
        $assert(array_key_exists('pending_settlements_count', $actors) && $actors['pending_settlements_count'] === null && ($actors['pending_settlements_read'] ?? '') === 'read_failed', 'Failed attendance pending read must be null/read_failed.');
        $assert(array_key_exists('attendance_cases', $out) && $out['attendance_cases'] === null, 'Failed grouped attendance read must be null.');
        $assert(strpos($json, 'Simulated database error') === false && strpos($json, 'raw SQL detail') === false, 'Failed reads must not print raw database error text.');
    }

    if ($mode === 'default') {
        foreach (array('edges', 'options_absent', 'options_malformed', 'hardening', 'failed_reads', 'bcp_failed_reads', 'bcp_active', 'bcp_corrupt', 'legacy_attendance_service', 'isolated_stub', 'legacy_cron', 'unknown_recurrence_cron', 'third_party_cron', 'malformed_cron', 'malformed_root_cron', 'malformed_structure_cron', 'legacy_booking_recovery', 'operational_verification') as $childMode) {
            $output = array();
            $exitCode = 0;
            exec('DZN_DIAG_UNIT_MODE=' . escapeshellarg($childMode) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1', $output, $exitCode);
            if ($exitCode !== 0 || !in_array('Production release diagnostic output unit passed', $output, true)) {
                throw new RuntimeException('Production release diagnostic unit mode failed: ' . $childMode . "\n" . implode("\n", $output));
            }
        }
        foreach (array('course', 'withdrawn', 'ambiguous', 'rate_read_failed', 'base_failed', 'missing_lesson', 'operator_truncated', 'no_rate', 'invalid_rate', 'invalid_scope', 'truncated', 'occurrence_missing', 'snapshot_read_failed') as $financeCase) {
            $output = array();
            $exitCode = 0;
            exec('DZN_DIAG_UNIT_MODE=operational_verification DZN_DIAG_FINANCE_CASE=' . escapeshellarg($financeCase) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1', $output, $exitCode);
            if ($exitCode !== 0 || !in_array('Production release diagnostic output unit passed', $output, true)) {
                throw new RuntimeException('Production release diagnostic unit finance case failed: ' . $financeCase . "\n" . implode("\n", $output));
            }
        }
        foreach (array('operator_invalid' => 'bad', 'operator_missing' => '999') as $financeCase => $operatorOverride) {
            $output = array();
            $exitCode = 0;
            exec('DZN_DIAG_UNIT_MODE=operational_verification DZN_DIAG_FINANCE_CASE=' . escapeshellarg($financeCase) . ' DZN_DIAG_OPERATOR_OVERRIDE=' . escapeshellarg($operatorOverride) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1', $output, $exitCode);
            if ($exitCode !== 0 || !in_array('Production release diagnostic output unit passed', $output, true)) {
                throw new RuntimeException('Production release diagnostic unit finance operator case failed: ' . $financeCase . "\n" . implode("\n", $output));
            }
        }
    }

    echo "Production release diagnostic output unit passed\n";
}
