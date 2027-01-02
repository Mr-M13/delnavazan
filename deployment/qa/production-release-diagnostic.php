<?php
/**
 * Read-only production release diagnostic.
 *
 * Executed through `wp eval` on the production host. It performs SELECT/read operations only and
 * never writes production state. It never prints a secret value; Stripe output is limited to
 * presence/scope booleans.
 */
global $wpdb;
$p = $wpdb->prefix . 'dzn_';
if (is_object($wpdb) && method_exists($wpdb, 'suppress_errors')) {
    // Never let a failed read print SQL or provider text to stdout/stderr. The fixed
    // read_status fields and null values report the failure instead.
    $wpdb->suppress_errors(true);
}
if (function_exists('remove_action')) {
    // Defense in depth for the process-local WP-Cron suppression already installed by the runner.
    foreach (array(
        'wp_cron',
        'wp_schedule_update_checks',
        'wp_schedule_delete_old_privacy_export_files',
        'wp_schedule_personal_data_cleanup_requests',
    ) as $callback) {
        remove_action('init', $callback);
    }
    remove_action('shutdown', '_wp_cron');
}
// Isolated read-only bootstrap: this payload runs under WP-CLI with --skip-plugins --skip-themes.
// It never includes delnavazan-platform.php (whose plugins_loaded hook can run Migrator/GodMode
// writes). Only plugin definitions are loaded on demand from src/ for read-only probes, and the
// deployed build/version/schema constants are read as text from the bootstrap header.
$diagnosticPluginDir = '';
$pluginDirCandidates = array();
if (defined('WP_PLUGIN_DIR')) $pluginDirCandidates[] = rtrim((string) WP_PLUGIN_DIR, '/\\') . '/delnavazan-platform';
if (defined('ABSPATH')) $pluginDirCandidates[] = rtrim((string) ABSPATH, '/\\') . '/wp-content/plugins/delnavazan-platform';
foreach ($pluginDirCandidates as $pluginDirCandidate) {
    if (is_readable($pluginDirCandidate . '/delnavazan-platform.php')) {
        $realCandidate = realpath($pluginDirCandidate);
        if ($realCandidate !== false) { $diagnosticPluginDir = $realCandidate; break; }
    }
}
$diagnosticPluginVersion = null;
$diagnosticPluginSchema = null;
$diagnosticPluginBuild = null;
$diagnosticPluginBootstrapRead = false;
if ($diagnosticPluginDir !== '') {
    $bootstrapPath = $diagnosticPluginDir . '/delnavazan-platform.php';
    $bootstrapSource = @file_get_contents($bootstrapPath);
    if (is_string($bootstrapSource)) {
        $diagnosticPluginBootstrapRead = true;
        $readBootstrapDefine = static function (string $name) use ($bootstrapSource): ?string {
            $pattern = '/define\s*\(\s*[\'"]' . preg_quote($name, '/') . '[\'"]\s*,\s*[\'"]([^\'"]{1,128})[\'"]\s*\)/';
            return preg_match($pattern, $bootstrapSource, $match) === 1 ? $match[1] : null;
        };
        $version = $readBootstrapDefine('DZN_PLATFORM_VERSION');
        $schema = $readBootstrapDefine('DZN_PLATFORM_SCHEMA_VERSION');
        $build = $readBootstrapDefine('DZN_PLATFORM_BUILD_ID');
        if (is_string($version) && preg_match('/^[0-9A-Za-z._-]{1,32}$/D', $version) === 1) {
            $diagnosticPluginVersion = $version;
            if (!defined('DZN_PLATFORM_VERSION')) define('DZN_PLATFORM_VERSION', $version);
        }
        if (is_string($schema) && preg_match('/^[0-9]{1,6}$/D', $schema) === 1) {
            $diagnosticPluginSchema = $schema;
            if (!defined('DZN_PLATFORM_SCHEMA_VERSION')) define('DZN_PLATFORM_SCHEMA_VERSION', $schema);
        }
        if (is_string($build) && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $build) === 1) {
            $diagnosticPluginBuild = $build;
            if (!defined('DZN_PLATFORM_BUILD_ID')) define('DZN_PLATFORM_BUILD_ID', $build);
        }
        if (!defined('DZN_PLATFORM_FILE')) define('DZN_PLATFORM_FILE', $bootstrapPath);
        if (!defined('DZN_PLATFORM_DIR')) define('DZN_PLATFORM_DIR', $diagnosticPluginDir . '/');
    }
}
// The production runner always invokes WP-CLI with --skip-plugins --skip-themes. Hook
// registration is therefore never observable, independently of whether the plugin directory
// could be located for selective class-definition loading.
if ($diagnosticPluginDir !== '' && is_dir($diagnosticPluginDir . '/src')) {
    $diagnosticSrcBase = realpath($diagnosticPluginDir . '/src');
    if ($diagnosticSrcBase !== false) {
        spl_autoload_register(static function (string $class) use ($diagnosticPluginDir, $diagnosticSrcBase): void {
            $prefix = 'Delnavazan\\Platform\\';
            if (!str_starts_with($class, $prefix)) return;
            $relative = substr($class, strlen($prefix));
            if (preg_match('/^[A-Za-z0-9_\\\\]+$/D', $relative) !== 1) return;
            $file = $diagnosticPluginDir . '/src/' . str_replace('\\', '/', $relative) . '.php';
            $real = realpath($file);
            if ($real !== false && str_starts_with($real, $diagnosticSrcBase . DIRECTORY_SEPARATOR) && is_file($real)) {
                require_once $real;
                return;
            }
            if (str_starts_with($class, 'Delnavazan\\Platform\\Portals\\Portal')) {
                $portal = realpath($diagnosticPluginDir . '/src/Portals/PortalReadModels.php');
                if ($portal !== false && str_starts_with($portal, $diagnosticSrcBase . DIRECTORY_SEPARATOR)) require_once $portal;
            }
        });
    }
}
$safeAllowedLabel = static function ($value, array $allowlist, string $unknown = 'other'): ?string {
    $value = trim((string) $value);
    if ($value === '') return null;
    return in_array($value, $allowlist, true) ? $value : $unknown;
};
// Presence-only read of non-secret option presence. Never call IntegrationSettingsService::value(),
// verified(), MetaWhatsAppConfiguration readiness or Google OAuth configured() here: those methods
// decrypt stored secrets and can reach the WordPress salt helper, which may generate and persist
// fallback salt options when salt constants/options are missing.
$diagnosticIntegrationSettingsRaw = get_option('dzn_integration_settings_v1', null);
$diagnosticIntegrationOptionPresent = is_array($diagnosticIntegrationSettingsRaw);
$diagnosticIntegrationSettings = $diagnosticIntegrationOptionPresent ? $diagnosticIntegrationSettingsRaw : array();
$diagnosticIntegrationFieldPresent = static function (string $provider, string $field) use ($diagnosticIntegrationSettings): bool {
    $providerSettings = $diagnosticIntegrationSettings[$provider] ?? null;
    return is_array($providerSettings) && trim((string) ($providerSettings[$field] ?? '')) !== '';
};
$diagnosticSmsIrTestRaw = get_option('dzn_integration_test_sms_ir', null);
$diagnosticSmsIrTestSuccessRecorded = is_array($diagnosticSmsIrTestRaw)
    && (string) ($diagnosticSmsIrTestRaw['state'] ?? '') === 'success';
$diagnosticGoogleClientIdPresent = $diagnosticIntegrationFieldPresent('google', 'client_id')
    || (defined('DZN_GOOGLE_OAUTH_CLIENT_ID') && trim((string) constant('DZN_GOOGLE_OAUTH_CLIENT_ID')) !== '');
$diagnosticGoogleClientSecretPresent = $diagnosticIntegrationFieldPresent('google', 'client_secret')
    || (defined('DZN_GOOGLE_OAUTH_CLIENT_SECRET') && trim((string) constant('DZN_GOOGLE_OAUTH_CLIENT_SECRET')) !== '');
$count = static function (string $table, string $where = '1=1') use ($wpdb, $p): ?int {
    $wpdb->last_error = '';
    $value = $wpdb->get_var("SELECT COUNT(*) FROM {$p}{$table} WHERE {$where}");
    return $wpdb->last_error === '' ? (int) $value : null;
};
$group = static function (string $table, string $column) use ($wpdb, $p): ?array {
    $wpdb->last_error = '';
    $rows = $wpdb->get_results("SELECT {$column} label,COUNT(*) total FROM {$p}{$table} GROUP BY {$column} ORDER BY {$column}", ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) return null;
    $out = array();
    foreach ($rows as $row) $out[(string) $row['label']] = (int) $row['total'];
    return $out;
};
$meetWorkerClass = 'Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceWorker';
$meetHook = class_exists($meetWorkerClass) ? (string) $meetWorkerClass::HOOK : 'dzn_google_meet_classroom_worker';
$meetOccurrences = 0;
$meetRecurrences = array();
$meetNextRun = null;
// Read the stored cron option directly rather than through WordPress's cron reader: that
// function upgrades a versionless legacy value and persists the converted option.
$cronReadStatus = 'absent';
$cronSupported = false;
$cronSanitizedRecurrence = false;
$cron = array();
$cronTrackedHooks = array(
    'dzn_post_intro_activation_dispatch',
    'dzn_lesson_completion_automation_dispatch',
    'dzn_lesson_reschedule_dispatch',
    'dzn_google_calendar_projection_dispatch',
    $meetHook,
    'dzn_notification_dispatch',
    'dzn_notification_rule_dispatch',
);
$cronDiagnostics = array(
    'valid_event_count' => 0,
    'malformed_event_count' => 0,
    'malformed_categories' => array(
        'invalid_root' => 0,
        'invalid_timestamp' => 0,
        'invalid_event_bucket' => 0,
        'invalid_hook_name' => 0,
        'invalid_event_shape' => 0,
        'invalid_schedule' => 0,
    ),
    'other_hook_count' => 0,
    'custom_recurrence_count' => 0,
    'details_withheld' => true,
);
$cronOtherHooks = array();
$cronCustomRecurrences = array();
$cronOptionRaw = get_option('cron', null);
if (is_array($cronOptionRaw)) {
    if (!array_key_exists('version', $cronOptionRaw)) {
        $cronReadStatus = 'legacy_versionless';
    } elseif (!is_scalar($cronOptionRaw['version']) || (string) $cronOptionRaw['version'] !== '2') {
        $cronReadStatus = 'unsupported_version';
    } else {
        $cronReadStatus = 'ok';
        $cron = $cronOptionRaw;
        unset($cron['version']);
    }
} elseif ($cronOptionRaw !== null && $cronOptionRaw !== false) {
    $cronReadStatus = 'malformed';
    $cronDiagnostics['malformed_categories']['invalid_root'] = 1;
}
$cronKnownRecurrences = array(
    'hourly','twicedaily','daily','weekly','five_minutes','dzn_five_minutes','dzn_two_minutes',
);
$cronParsedEntries = array();
if ($cronReadStatus === 'ok') {
    $cronMalformedEntries = false;
    foreach ($cron as $timestamp => $events) {
        if (!is_int($timestamp) || $timestamp <= 0) {
            $cronDiagnostics['malformed_categories']['invalid_timestamp']++;
            $cronMalformedEntries = true;
            continue;
        }
        if (!is_array($events) || $events === array()) {
            $cronDiagnostics['malformed_categories']['invalid_event_bucket']++;
            $cronMalformedEntries = true;
            continue;
        }
        foreach ($events as $hook => $eventList) {
            // WordPress hook names are plugin-defined and may contain characters such as '/',
            // '@' or Unicode; only non-printable/overlong/empty names are structurally invalid.
            // The actual hook name is never emitted for untracked hooks.
            $hookValid = is_string($hook)
                && $hook !== ''
                && trim($hook) !== ''
                && strlen($hook) <= 191
                && preg_match('//u', $hook) === 1
                && preg_match('/[\p{Cc}\p{Cf}]/u', $hook) !== 1;
            if (!$hookValid) {
                $cronDiagnostics['malformed_categories']['invalid_hook_name']++;
                $cronMalformedEntries = true;
                continue;
            }
            if (!is_array($eventList) || $eventList === array()) {
                $cronDiagnostics['malformed_categories']['invalid_event_shape']++;
                $cronMalformedEntries = true;
                continue;
            }
            foreach ($eventList as $event) {
                if (!is_array($event)
                    || !array_key_exists('schedule', $event)
                    || !array_key_exists('args', $event)
                    || !is_array($event['args'])) {
                    $cronDiagnostics['malformed_categories']['invalid_event_shape']++;
                    $cronMalformedEntries = true;
                    continue;
                }
                $schedule = $event['schedule'];
                if ($schedule === false) {
                    $safeSchedule = null;
                } elseif (is_string($schedule) && $schedule !== '') {
                    if (in_array($schedule, $cronKnownRecurrences, true)) {
                        $safeSchedule = $schedule;
                    } else {
                        $safeSchedule = 'other';
                        $cronSanitizedRecurrence = true;
                        $cronCustomRecurrences[(string) $schedule] = true;
                    }
                } else {
                    $cronDiagnostics['malformed_categories']['invalid_schedule']++;
                    $cronMalformedEntries = true;
                    continue;
                }
                $cronParsedEntries[] = array(
                    'timestamp' => $timestamp,
                    'hook' => $hook,
                    'schedule' => $safeSchedule,
                );
                $cronDiagnostics['valid_event_count']++;
                if (!in_array($hook, $cronTrackedHooks, true)) {
                    $cronOtherHooks[(string) $hook] = true;
                }
            }
        }
    }
    if ($cronMalformedEntries) {
        $cronReadStatus = 'malformed';
        $cronParsedEntries = array();
    }
}
$cronDiagnostics['other_hook_count'] = count($cronOtherHooks);
$cronDiagnostics['custom_recurrence_count'] = count($cronCustomRecurrences);
$cronDiagnostics['malformed_event_count'] = array_sum($cronDiagnostics['malformed_categories']);
$cronSupported = $cronReadStatus === 'ok' || $cronReadStatus === 'absent';
$hooks = array();
foreach ($cronParsedEntries as $entry) {
    $timestamp = $entry['timestamp'];
    $hook = $entry['hook'];
    $schedule = $entry['schedule'];
    if ($hook === $meetHook) {
        $meetOccurrences++;
        if ($meetNextRun === null || $timestamp < $meetNextRun) $meetNextRun = $timestamp;
        if (is_string($schedule) && $schedule !== '') $meetRecurrences[$schedule] = true;
    }
    if (in_array($hook, $cronTrackedHooks, true)) {
        $hooks[$hook] = gmdate('Y-m-d H:i:s', $timestamp);
    }
}
ksort($meetRecurrences);
if (!$cronSupported) {
    $meetOccurrences = null;
    $meetRecurrences = array();
    $meetNextRun = null;
    $hooks = array();
}
$meetFlagReport = static function (string $name, bool $default, bool $emptyConstantIsFalse, ?string $option): array {
    if (defined($name)) {
        $value = strtolower(trim((string) constant($name)));
        $effective = $emptyConstantIsFalse && $value === '' ? false : !in_array($value, array('0', 'false', 'off', 'no'), true);
        return array('effective' => $effective, 'source' => 'constant');
    }
    $environment = getenv($name);
    if (is_string($environment) && trim($environment) !== '') {
        $value = strtolower(trim($environment));
        $effective = $emptyConstantIsFalse && $value === '' ? false : !in_array($value, array('0', 'false', 'off', 'no'), true);
        return array('effective' => $effective, 'source' => 'environment');
    }
    if ($option !== null) {
        $value = get_option($option, null);
        if ($value !== null) return array('effective' => (string) $value === '1', 'source' => 'application_option');
    }
    return array('effective' => $default, 'source' => 'default');
};
$meetFeatureClass = 'Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceFeatureFlags';
$meetFlags = class_exists($meetFeatureClass)
    ? $meetFeatureClass::report()
    : array(
        'classroom_enabled' => $meetFlagReport('DZN_MEET_CLASSROOM_ENABLED', true, false, null),
        'auto_reconcile' => $meetFlagReport('DZN_MEET_AUTO_RECONCILE', false, true, 'dzn_meet_auto_reconcile'),
    );
$stripeClass = 'Delnavazan\\Platform\\Core\\Application\\PaymentExecution\\StripeTestConfigurationService';
$stripe = array();
$publishableTest = false;
$testEnvironmentAllowed = null;
$testActivationAllowed = null;
if (class_exists($stripeClass)) {
    $service = new $stripeClass();
    $stripe = $service->savedState();
    $publishableTest = $service->publishableKey() !== '';
    $testEnvironmentAllowed = $stripeClass::testEnvironmentAllowed();
    $adapter = 'Delnavazan\\Platform\\Integrations\\Payment\\Stripe\\StripeCheckoutAdapter';
    $testActivationAllowed = class_exists($adapter) ? $adapter::testModeActivationAllowed() : null;
}
$accounts = $wpdb->get_results("SELECT mode,state,execution_state,COUNT(*) total FROM {$p}payment_provider_accounts WHERE provider_key='stripe' GROUP BY mode,state,execution_state ORDER BY mode,state,execution_state", ARRAY_A) ?: array();
$policy = $wpdb->get_row("SELECT policy_version,value_type,policy_value,effective_from,status FROM {$p}commercial_policies WHERE policy_key='INSTALMENT_DUE_DATE_POLICY' ORDER BY policy_version DESC,id DESC LIMIT 1", ARRAY_A);
$twoStateRows = $wpdb->get_results("SELECT state label,COUNT(*) total FROM {$p}commercial_offers WHERE plan_kind='two_instalments' GROUP BY state ORDER BY state", ARRAY_A) ?: array();
$twoStates = array();
foreach ($twoStateRows as $row) $twoStates[(string) $row['label']] = (int) $row['total'];
$lessonRows = $wpdb->get_results("SELECT lifecycle_state label,COUNT(*) total FROM {$p}lessons WHERE record_model='canonical_term_lesson_v1' GROUP BY lifecycle_state ORDER BY lifecycle_state", ARRAY_A) ?: array();
$canonicalLessons = array();
foreach ($lessonRows as $row) $canonicalLessons[(string) $row['label']] = (int) $row['total'];
$failedJobs = $wpdb->get_results("SELECT last_error_code label,COUNT(*) total,MIN(created_at) oldest,MAX(updated_at) newest FROM {$p}post_intro_activation_jobs WHERE state='failed' GROUP BY last_error_code ORDER BY total DESC", ARRAY_A) ?: array();
$latestJobs = $wpdb->get_results("SELECT id,state,attempt_count,last_error_code,checkpoint,created_at,updated_at,completed_at FROM {$p}post_intro_activation_jobs ORDER BY updated_at DESC,id DESC LIMIT 5", ARRAY_A) ?: array();
$failedCalendarJobs = $wpdb->get_results("SELECT last_error_code label,COUNT(*) total,MIN(created_at) oldest,MAX(updated_at) newest FROM {$p}lesson_reschedule_calendar_jobs WHERE state='failed' GROUP BY last_error_code ORDER BY total DESC", ARRAY_A) ?: array();
$proposalKindRows = $wpdb->get_results("SELECT COALESCE((SELECT e.reason_code FROM {$p}lesson_reschedule_events e WHERE e.proposal_id=r.id AND e.event_type='proposed' ORDER BY e.id ASC LIMIT 1),'unknown') proposal_reason,r.state,COUNT(*) total FROM {$p}lesson_reschedule_proposals r GROUP BY proposal_reason,r.state ORDER BY proposal_reason,r.state", ARRAY_A) ?: array();
$failedCalendarDetail = $wpdb->get_results("SELECT j.id,j.proposal_id,j.lesson_id,j.from_schedule_version_id,j.to_schedule_version_id,j.attempt_count,j.last_error_code,j.updated_at,p.state proposal_state,l.lesson_type,l.lifecycle_state,v.applicable_slot to_applicable,v.superseded_at to_superseded FROM {$p}lesson_reschedule_calendar_jobs j INNER JOIN {$p}lesson_reschedule_proposals p ON p.id=j.proposal_id INNER JOIN {$p}lessons l ON l.id=j.lesson_id LEFT JOIN {$p}canonical_lesson_schedule_versions v ON v.id=j.to_schedule_version_id WHERE j.state='failed' ORDER BY j.updated_at DESC LIMIT 10", ARRAY_A) ?: array();
$recentCalendarProjections = $wpdb->get_results("SELECT m.lesson_id,m.schedule_version_id,m.projection_state,m.event_digest,m.provider_occurred_at_utc,m.updated_at,c.connection_state,c.identity_state,cr.state credential_state,cr.valid_until_utc credential_valid_until_utc,ps.ciphertext join_secret_ciphertext FROM {$p}provider_calendar_event_mappings m LEFT JOIN {$p}integration_connections c ON c.id=m.connection_id LEFT JOIN {$p}integration_credentials cr ON cr.connection_id=c.id AND cr.state='active' LEFT JOIN {$p}provider_projection_secrets ps ON ps.mapping_kind='calendar_event' AND ps.mapping_id=m.id AND ps.state='active' AND ps.active_slot=1 ORDER BY m.id DESC LIMIT 10", ARRAY_A) ?: array();
$recentMeetingProjections = $wpdb->get_results("SELECT lesson_id,schedule_version_id,projection_state,conference_digest,join_uri_digest,provider_occurred_at_utc,updated_at FROM {$p}provider_meeting_mappings ORDER BY id DESC LIMIT 10", ARRAY_A) ?: array();
$recentCalendarJobs = $wpdb->get_results("SELECT id,lesson_id,proposal_id,state,attempt_count,last_error_code,completed_at,updated_at FROM {$p}lesson_reschedule_calendar_jobs ORDER BY id DESC LIMIT 10", ARRAY_A) ?: array();
$staleCalendarJobs = $wpdb->get_results("SELECT id,state,attempt_count,next_attempt_at,last_error_code,created_at,updated_at FROM {$p}lesson_reschedule_calendar_jobs WHERE state IN ('queued','retry') AND (next_attempt_at IS NULL OR next_attempt_at<DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)) ORDER BY updated_at ASC,id ASC LIMIT 5", ARRAY_A) ?: array();
$screenClass = 'Delnavazan\\Platform\\Admin\\Controller\\ScreenController';
$scheduleClass = 'Delnavazan\\Platform\\Core\\Application\\CanonicalLessonScheduleReadService';
$adminLessonScreen = array(
    'screen_controller_loaded' => class_exists($screenClass),
    'schedule_service_loaded' => class_exists($scheduleClass),
    'stale_admin_namespace_absent' => !class_exists('Delnavazan\\Platform\\Admin\\Controller\\CanonicalLessonScheduleReadService'),
    'schedule_methods' => array(),
);
foreach (array('forLesson', 'forLessonCompletion', 'forLessonDelivery') as $method) {
    $adminLessonScreen['schedule_methods'][$method] = class_exists($scheduleClass) && method_exists($scheduleClass, $method);
}
$actorInfo = static function (int $actorId): array {
    if ($actorId < 1) return array('configured' => false, 'active' => false, 'canonical_lessons' => false, 'canonical_schedules' => false, 'manage_options' => false, 'provider_integrations' => false);
    $user = get_user_by('id', $actorId);
    if (!$user instanceof WP_User) return array('configured' => true, 'active' => false, 'canonical_lessons' => false, 'canonical_schedules' => false, 'manage_options' => false, 'provider_integrations' => false);
    return array(
        'configured' => true,
        'active' => (int) ($user->user_status ?? 0) === 0,
        'canonical_lessons' => user_can($user, 'dzn_manage_canonical_lessons'),
        'canonical_schedules' => user_can($user, 'dzn_manage_canonical_lesson_schedules'),
        'manage_options' => user_can($user, 'manage_options'),
        'provider_integrations' => user_can($user, 'dzn_manage_provider_integrations'),
    );
};
$projectionWorkerClass = 'Delnavazan\\Platform\\Integrations\\ProviderProjectionWorkerContext';
$projectionWorkerReady = class_exists($projectionWorkerClass) && $projectionWorkerClass::principalId() > 0;
// GoogleOAuthController::configured() decrypts the stored client secret through IntegrationSettingsService.
$googleOAuthConfigured = null;
$googleOAuthStatus = 'unavailable_isolated_bootstrap';
$replacementActorId = (int) get_option('dzn_replacement_system_user_id', 0);
$rescheduleActorId = (int) get_option('dzn_reschedule_system_user_id', 0);
$calendarActorId = (int) get_option('dzn_reschedule_calendar_system_user_id', 0);

$meetConnection = $wpdb->get_row(
    "SELECT id,connection_state,identity_state,last_checked_at,failure_reason_code
     FROM {$p}meet_workspace_connections
     ORDER BY (active_slot=1) DESC,id DESC LIMIT 1",
    ARRAY_A
);
$meetCredential = $meetConnection
    ? $wpdb->get_row($wpdb->prepare(
        "SELECT state,valid_until_utc FROM {$p}meet_workspace_credentials
         WHERE connection_id=%d
         ORDER BY (state='active') DESC,credential_sequence DESC,id DESC LIMIT 1",
        (int) $meetConnection['id']
    ), ARRAY_A)
    : null;
$meetCredentialExpiration = 'missing';
if ($meetCredential) {
    if ($meetCredential['valid_until_utc'] === null) $meetCredentialExpiration = 'none';
    elseif ((int) strtotime((string) $meetCredential['valid_until_utc'] . ' UTC') <= time() + 60) $meetCredentialExpiration = 'expired';
    else $meetCredentialExpiration = 'valid';
}
$meetOrganizer = array(
    'configured' => null,
    'configured_status' => 'unavailable_isolated_bootstrap',
    'configuration_presence' => array(
        'application_identifier_present' => $diagnosticGoogleClientIdPresent,
        'application_credential_present' => $diagnosticGoogleClientSecretPresent,
    ),
    'connection_state' => $meetConnection === null ? null : (string) $meetConnection['connection_state'],
    'identity_state' => $meetConnection === null ? null : (string) $meetConnection['identity_state'],
    'credential_state' => $meetCredential === null ? null : (string) $meetCredential['state'],
    'credential_expiration' => $meetCredentialExpiration,
    'last_checked_at' => $meetConnection === null ? null : $meetConnection['last_checked_at'],
    'failure_reason_code' => $meetConnection === null ? null : $meetConnection['failure_reason_code'],
);

$meetLessonIds = array(22, 23);
$meetLessonRows = $wpdb->get_results($wpdb->prepare(
    "SELECT l.id lesson_id,l.lifecycle_state lesson_lifecycle_state,
            v.id current_schedule_version_id,v.starts_at_utc,v.ends_at_utc,v.schedule_timezone,
            mc.id classroom_id,mc.classroom_state,mc.cohost_state,mc.cohost_error_code,mc.failure_reason_code,
            mc.schedule_version_id classroom_schedule_version_id,mc.updated_at classroom_updated_at,
            CASE WHEN mc.meet_uri_digest IS NULL OR mc.meet_uri_digest='' THEN 0 ELSE 1 END join_reference_present,
            CASE WHEN r.id IS NULL THEN 0 ELSE 1 END reference_present,
            pcm.projection_state provider_calendar_projection_state,pcm.updated_at provider_calendar_updated_at,
            pmm.projection_state provider_meeting_projection_state,pmm.updated_at provider_meeting_updated_at,
            CASE WHEN pmm.join_uri_digest IS NULL OR pmm.join_uri_digest='' THEN 0 ELSE 1 END provider_join_reference_present
     FROM {$p}lessons l
     LEFT JOIN {$p}canonical_lesson_schedule_versions v
       ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL
     LEFT JOIN {$p}meet_classrooms mc
       ON mc.id=(SELECT mc2.id FROM {$p}meet_classrooms mc2
                  WHERE mc2.lesson_id=l.id
                  ORDER BY (mc2.active_slot=1) DESC,mc2.id DESC LIMIT 1)
     LEFT JOIN {$p}meet_classroom_references r
       ON r.classroom_id=mc.id AND r.active_slot=1 AND r.state='active'
     LEFT JOIN {$p}provider_calendar_event_mappings pcm
       ON pcm.lesson_id=l.id AND pcm.schedule_version_id=v.id AND pcm.active_slot=1
     LEFT JOIN {$p}provider_meeting_mappings pmm
       ON pmm.lesson_id=l.id AND pmm.schedule_version_id=v.id AND pmm.active_slot=1
     WHERE l.id IN (" . implode(',', array_fill(0, count($meetLessonIds), '%d')) . ")
     ORDER BY l.id",
    ...$meetLessonIds
), ARRAY_A) ?: array();
$meetLessons = array();
foreach ($meetLessonIds as $lessonId) {
    $meetLessons[$lessonId] = array('lesson_id' => $lessonId, 'found' => false);
}
foreach ($meetLessonRows as $row) {
    $lessonId = (int) $row['lesson_id'];
    $exists = (int) $row['classroom_id'] > 0;
    $classroomState = (string) ($row['classroom_state'] ?? '');
    $cohostState = (string) ($row['cohost_state'] ?? '');
    $referencePresent = (int) ($row['reference_present'] ?? 0) === 1;
    $joinReferencePresent = (int) ($row['join_reference_present'] ?? 0) === 1;
    $centralJoinReady = $exists && in_array($classroomState, array('ready', 'rescheduled'), true)
        && in_array($cohostState, array('verified', 'exception_approved'), true)
        && $referencePresent && $joinReferencePresent;
    $providerCalendar = (string) ($row['provider_calendar_projection_state'] ?? '');
    $providerMeeting = (string) ($row['provider_meeting_projection_state'] ?? '');
    $providerJoinReference = (int) ($row['provider_join_reference_present'] ?? 0) === 1;
    $providerJoinReady = $providerCalendar === 'verified' && $providerMeeting === 'verified' && $providerJoinReference;
    $meetLessons[$lessonId] = array(
        'lesson_id' => $lessonId,
        'found' => true,
        'lesson_lifecycle_state' => (string) ($row['lesson_lifecycle_state'] ?? ''),
        'schedule_version_id' => (int) ($row['current_schedule_version_id'] ?? 0),
        'starts_at_utc' => $row['starts_at_utc'] ?? null,
        'ends_at_utc' => $row['ends_at_utc'] ?? null,
        'schedule_timezone' => $row['schedule_timezone'] ?? null,
        'classroom_exists' => $exists,
        'classroom_state' => $exists ? $classroomState : null,
        'cohost_state' => $exists ? $cohostState : null,
        'active_schedule_version_match' => $exists
            && (int) ($row['classroom_schedule_version_id'] ?? 0) === (int) ($row['current_schedule_version_id'] ?? 0),
        'reference_present' => $referencePresent,
        'join_reference_present' => $joinReferencePresent,
        'central_join_ready' => $centralJoinReady,
        'provider_calendar_projection_state' => $providerCalendar !== '' ? $providerCalendar : null,
        'provider_meeting_projection_state' => $providerMeeting !== '' ? $providerMeeting : null,
        'provider_join_reference_present' => $providerJoinReference,
        'provider_join_ready' => $providerJoinReady,
        'projection_verified' => $centralJoinReady || $providerJoinReady,
        'join_ready' => $centralJoinReady || $providerJoinReady,
        'failure_code' => (string) ($row['failure_reason_code'] ?? '') ?: ((string) ($row['cohost_error_code'] ?? '') ?: null),
        'last_update_utc' => max(
            (string) ($row['classroom_updated_at'] ?? ''),
            (string) ($row['provider_calendar_updated_at'] ?? ''),
            (string) ($row['provider_meeting_updated_at'] ?? '')
        ) ?: null,
    );
}

$meetBookingId = 9;
$meetBookingRow = $wpdb->get_row($wpdb->prepare(
    "SELECT c.id,c.state confirmation_state,c.starts_at_utc,c.ends_at_utc,c.schedule_timezone,
            c.failure_reason_code confirmation_failure_reason_code,c.attempt_count,c.next_attempt_at,
            c.updated_at confirmation_updated_at,
            mc.id classroom_id,mc.classroom_state,mc.cohost_state,mc.cohost_error_code,
            mc.failure_reason_code classroom_failure_reason_code,mc.updated_at classroom_updated_at,
            CASE WHEN mc.meet_uri_digest IS NULL OR mc.meet_uri_digest='' THEN 0 ELSE 1 END join_reference_present,
            CASE WHEN r.id IS NULL THEN 0 ELSE 1 END reference_present
     FROM {$p}booking_request_confirmations c
     LEFT JOIN {$p}meet_classrooms mc
       ON mc.id=(SELECT mc2.id FROM {$p}meet_classrooms mc2
                  WHERE mc2.booking_confirmation_id=c.id
                  ORDER BY (mc2.active_slot=1) DESC,mc2.id DESC LIMIT 1)
     LEFT JOIN {$p}meet_classroom_references r
       ON r.classroom_id=mc.id AND r.active_slot=1 AND r.state='active'
     WHERE c.id=%d",
    $meetBookingId
), ARRAY_A);
$meetBooking = array('confirmation_id' => $meetBookingId, 'found' => false);
if ($meetBookingRow) {
    $exists = (int) $meetBookingRow['classroom_id'] > 0;
    $classroomState = (string) ($meetBookingRow['classroom_state'] ?? '');
    $cohostState = (string) ($meetBookingRow['cohost_state'] ?? '');
    $referencePresent = (int) ($meetBookingRow['reference_present'] ?? 0) === 1;
    $joinReferencePresent = (int) ($meetBookingRow['join_reference_present'] ?? 0) === 1;
    $confirmationUpdated = (string) ($meetBookingRow['confirmation_updated_at'] ?? '');
    $classroomUpdated = (string) ($meetBookingRow['classroom_updated_at'] ?? '');
    $meetBooking = array(
        'confirmation_id' => $meetBookingId,
        'found' => true,
        'confirmation_state' => (string) ($meetBookingRow['confirmation_state'] ?? ''),
        'starts_at_utc' => $meetBookingRow['starts_at_utc'] ?? null,
        'ends_at_utc' => $meetBookingRow['ends_at_utc'] ?? null,
        'schedule_timezone' => $meetBookingRow['schedule_timezone'] ?? null,
        'attempt_count' => (int) ($meetBookingRow['attempt_count'] ?? 0),
        'next_attempt_at' => $meetBookingRow['next_attempt_at'] ?? null,
        'classroom_exists' => $exists,
        'classroom_state' => $exists ? $classroomState : null,
        'cohost_state' => $exists ? $cohostState : null,
        'reference_present' => $referencePresent,
        'join_reference_present' => $joinReferencePresent,
        'join_ready' => $exists && in_array($classroomState, array('ready', 'rescheduled'), true)
            && in_array($cohostState, array('verified', 'exception_approved'), true)
            && $referencePresent && $joinReferencePresent,
        'failure_code' => (string) ($meetBookingRow['confirmation_failure_reason_code'] ?? '')
            ?: ((string) ($meetBookingRow['classroom_failure_reason_code'] ?? '')
                ?: ((string) ($meetBookingRow['cohost_error_code'] ?? '') ?: null)),
        'last_update_utc' => max($confirmationUpdated, $classroomUpdated) ?: null,
    );
}
$meetRecordingStates = array('configured' => 0, 'disabled' => 0, 'reconciliation_failed' => 0, 'other' => 0);
$meetRecordingRows = $wpdb->get_results("SELECT recording_state,COUNT(*) total FROM {$p}meet_classrooms WHERE active_slot=1 AND classroom_state IN ('provisioning','ready','rescheduled','failed','blocked') GROUP BY recording_state", ARRAY_A) ?: array();
foreach ($meetRecordingRows as $row) {
    $stateKey = (string) ($row['recording_state'] ?? '');
    if (!in_array($stateKey, array('configured', 'disabled', 'reconciliation_failed'), true)) $stateKey = 'other';
    $meetRecordingStates[$stateKey] += (int) ($row['total'] ?? 0);
}
$meetRecordingUpcoming = $wpdb->get_row($wpdb->prepare(
    "SELECT COUNT(*) total,SUM(CASE WHEN recording_state='configured' THEN 1 ELSE 0 END) configured FROM {$p}meet_classrooms WHERE active_slot=1 AND classroom_state IN ('provisioning','ready','rescheduled','failed','blocked') AND starts_at_utc>=%s",
    gmdate('Y-m-d H:i:s', time() - 3600)
), ARRAY_A) ?: array();
$meetRecordingBreakdown = array();
$meetRecordingBreakdownRows = $wpdb->get_results($wpdb->prepare(
    "SELECT mc.classroom_state,mc.cohost_state,
            CASE WHEN mc.cohost_next_attempt_at IS NULL OR mc.cohost_next_attempt_at<=%s THEN 1 ELSE 0 END cohost_due,
            CASE WHEN mc.lesson_id IS NOT NULL AND mc.lesson_id>0 THEN 'lesson'
                 WHEN mc.booking_confirmation_id IS NOT NULL AND mc.booking_confirmation_id>0 THEN 'booking'
                 ELSE 'other' END subject_kind,
            CASE WHEN EXISTS (SELECT 1 FROM {$p}meet_classroom_references r WHERE r.classroom_id=mc.id AND r.active_slot=1 AND r.state='active') THEN 1 ELSE 0 END reference_active,
            mc.recording_state,COUNT(*) total
     FROM {$p}meet_classrooms mc
     WHERE mc.active_slot=1 AND mc.classroom_state IN ('provisioning','ready','rescheduled','failed','blocked') AND mc.starts_at_utc>=%s
     GROUP BY mc.classroom_state,mc.cohost_state,cohost_due,subject_kind,reference_active,mc.recording_state
     ORDER BY total DESC LIMIT 50",
    gmdate('Y-m-d H:i:s'),
    gmdate('Y-m-d H:i:s', time() - 3600)
), ARRAY_A) ?: array();
foreach ($meetRecordingBreakdownRows as $row) {
    $state = (string) ($row['recording_state'] ?? '');
    if (!in_array($state, array('configured', 'disabled', 'reconciliation_failed'), true)) $state = 'other';
    $meetRecordingBreakdown[] = array(
        'classroom_state' => (string) ($row['classroom_state'] ?? ''),
        'cohost_state' => (string) ($row['cohost_state'] ?? ''),
        'cohost_due' => (int) ($row['cohost_due'] ?? 0) === 1,
        'subject_kind' => (string) ($row['subject_kind'] ?? 'other'),
        'reference_active' => (int) ($row['reference_active'] ?? 0) === 1,
        'recording_state' => $state,
        'total' => (int) ($row['total'] ?? 0),
    );
}
$meetRecentEvents = array();
$meetRecentEventRows = $wpdb->get_results($wpdb->prepare(
    "SELECT operation,result_state,reason_code,COUNT(*) total,MAX(created_at) latest_at
     FROM {$p}meet_classroom_events WHERE created_at>=%s
     GROUP BY operation,result_state,reason_code ORDER BY latest_at DESC LIMIT 30",
    gmdate('Y-m-d H:i:s', time() - 3600)
), ARRAY_A) ?: array();
$meetEventCode = static function (string $value): string {
    return preg_match('/^[a-z0-9_]{3,64}$/D', $value) === 1 ? $value : 'other';
};
$meetReferenceProbe = array();
$meetReferenceProbeRows = $wpdb->get_results($wpdb->prepare(
    "SELECT mc.id classroom_id,mc.classroom_state,mc.recording_state,
            CASE WHEN mc.lesson_id IS NOT NULL AND mc.lesson_id>0 THEN 'lesson'
                 WHEN mc.booking_confirmation_id IS NOT NULL AND mc.booking_confirmation_id>0 THEN 'booking'
                 ELSE 'other' END subject_kind,
            r.id reference_id,r.state reference_state,r.active_slot reference_active_slot
     FROM {$p}meet_classrooms mc
     LEFT JOIN {$p}meet_classroom_references r ON r.classroom_id=mc.id AND r.active_slot=1
     WHERE mc.active_slot=1 AND mc.classroom_state IN ('provisioning','ready','rescheduled','failed','blocked')
       AND mc.starts_at_utc>=%s
     ORDER BY mc.id LIMIT 200",
    gmdate('Y-m-d H:i:s', time() - 3600)
), ARRAY_A) ?: array();
$meetProbeCounts = array();
foreach ($meetReferenceProbeRows as $row) {
    $state = (string) ($row['recording_state'] ?? '');
    if (!in_array($state, array('configured', 'disabled', 'reconciliation_failed'), true)) $state = 'other';
    $profile = 'no_active_reference';
    if ((int) ($row['reference_id'] ?? 0) > 0 && (string) ($row['reference_state'] ?? '') === 'active'
        && (int) ($row['reference_active_slot'] ?? 0) === 1) {
        // Decrypting the reference reaches ProviderReferenceVault::key() and the WordPress salt helper,
        // which may persist fallback salts. Report presence without decrypting.
        $profile = 'vault_open_unavailable_isolated_bootstrap';
    }
    $bucket = (string) ($row['classroom_state'] ?? '') . '|' . $state . '|' . (string) ($row['subject_kind'] ?? 'other') . '|' . $profile;
    if (!isset($meetProbeCounts[$bucket])) {
        $meetProbeCounts[$bucket] = array(
            'classroom_state' => (string) ($row['classroom_state'] ?? ''),
            'recording_state' => $state,
            'subject_kind' => (string) ($row['subject_kind'] ?? 'other'),
            'reference_profile' => $profile,
            'total' => 0,
        );
    }
    $meetProbeCounts[$bucket]['total']++;
}
uasort($meetProbeCounts, static function (array $a, array $b): int { return $b['total'] <=> $a['total']; });
$meetReferenceProbe = array_values($meetProbeCounts);
foreach ($meetRecentEventRows as $row) {
    $reason = $row['reason_code'] ?? null;
    $meetRecentEvents[] = array(
        'operation' => $meetEventCode((string) ($row['operation'] ?? '')),
        'result_state' => $meetEventCode((string) ($row['result_state'] ?? '')),
        'reason_code' => $reason === null ? null : $meetEventCode((string) $reason),
        'total' => (int) ($row['total'] ?? 0),
        'latest_at' => $row['latest_at'] ?? null,
    );
}
$meetSafeHook = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($meetHook)), '_');
$meetWorkerHealthRaw = get_option(substr('dzn_worker_health_' . $meetSafeHook, 0, 191), array());
$meetWorkerHealthIoRaw = get_option(substr('dzn_worker_health_io_' . $meetSafeHook . '_' . substr(hash('sha256', $meetHook), 0, 8), 0, 191), array());
$meetWorkerHealth = array(
    'last_started_at' => is_array($meetWorkerHealthRaw) && (int) ($meetWorkerHealthRaw['last_started_at'] ?? 0) > 0
        ? gmdate('Y-m-d H:i:s', (int) $meetWorkerHealthRaw['last_started_at']) : null,
    'last_heartbeat_at' => is_array($meetWorkerHealthRaw) && (int) ($meetWorkerHealthRaw['last_heartbeat_at'] ?? 0) > 0
        ? gmdate('Y-m-d H:i:s', (int) $meetWorkerHealthRaw['last_heartbeat_at']) : null,
    'last_success_at' => is_array($meetWorkerHealthRaw) && (int) ($meetWorkerHealthRaw['last_success_at'] ?? 0) > 0
        ? gmdate('Y-m-d H:i:s', (int) $meetWorkerHealthRaw['last_success_at']) : null,
    'last_failure_at' => is_array($meetWorkerHealthRaw) && (int) ($meetWorkerHealthRaw['last_failure_at'] ?? 0) > 0
        ? gmdate('Y-m-d H:i:s', (int) $meetWorkerHealthRaw['last_failure_at']) : null,
    'last_outcome' => is_array($meetWorkerHealthRaw) && (string) ($meetWorkerHealthRaw['last_outcome'] ?? '') !== ''
        ? $meetEventCode((string) $meetWorkerHealthRaw['last_outcome']) : '',
    'last_failure_error_code' => is_array($meetWorkerHealthRaw) && (string) ($meetWorkerHealthRaw['last_failure_error_code'] ?? '') !== ''
        ? $meetEventCode((string) $meetWorkerHealthRaw['last_failure_error_code']) : '',
    'consecutive_failures' => is_array($meetWorkerHealthRaw) ? (int) ($meetWorkerHealthRaw['consecutive_failures'] ?? 0) : 0,
    'active_run_count' => is_array($meetWorkerHealthRaw) && is_array($meetWorkerHealthRaw['active_runs'] ?? null)
        ? count($meetWorkerHealthRaw['active_runs']) : 0,
    'timed_out_run_count' => is_array($meetWorkerHealthRaw) && is_array($meetWorkerHealthRaw['timed_out_runs'] ?? null)
        ? count($meetWorkerHealthRaw['timed_out_runs']) : 0,
    'internal_failure_code' => is_array($meetWorkerHealthIoRaw) && (string) ($meetWorkerHealthIoRaw['code'] ?? '') !== ''
        ? $meetEventCode((string) $meetWorkerHealthIoRaw['code']) : '',
);
$meetCodeProbe = array();
foreach (array(
    'worker' => $meetWorkerClass,
    'classroom_service' => 'Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceClassroomService',
    'repository' => 'Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceRepository',
    'reconciler' => 'Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceClassroomReconciler',
) as $label => $class) {
    $meetCodeProbe[$label . '_sha256'] = null;
    if (!class_exists($class)) continue;
    try {
        $file = (new \ReflectionClass($class))->getFileName();
        $meetCodeProbe[$label . '_sha256'] = is_string($file) && is_file($file) ? hash_file('sha256', $file) : null;
    } catch (\Throwable) {
        $meetCodeProbe[$label . '_sha256'] = null;
    }
}
$meetUpcomingProbe = array('available' => false, 'count' => null, 'configured_actionable' => null, 'disabled_guard_current' => null, 'by_recording_state' => array(), 'error' => null);
$meetRepoClass = 'Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceRepository';
if (class_exists($meetRepoClass)) {
    $meetUpcomingProbe['available'] = true;
    try {
        $meetRepoProbe = new $meetRepoClass();
        $meetUpcomingRows = $meetRepoProbe->upcoming(100);
        $meetUpcomingByState = array();
        $meetConfiguredActionable = 0;
        $meetDisabledGuardCurrent = 0;
        foreach ($meetUpcomingRows as $upcomingRow) {
            $state = (string) ($upcomingRow->recording_state ?? '');
            if (!in_array($state, array('configured', 'disabled', 'reconciliation_failed'), true)) $state = 'other';
            $meetUpcomingByState[$state] = ($meetUpcomingByState[$state] ?? 0) + 1;
            $last = (string) ($upcomingRow->recording_consent_at ?? '');
            $guardCurrent = $state === 'disabled' && $last !== '' && strtotime($last . ' UTC') > time() - 3600;
            if ($guardCurrent) $meetDisabledGuardCurrent++;
            if ($state === 'configured') $meetConfiguredActionable++;
        }
        $meetUpcomingProbe['count'] = count($meetUpcomingRows);
        $meetUpcomingProbe['configured_actionable'] = $meetConfiguredActionable;
        $meetUpcomingProbe['disabled_guard_current'] = $meetDisabledGuardCurrent;
        $meetUpcomingProbe['by_recording_state'] = $meetUpcomingByState;
    } catch (\Throwable $error) {
        $message = trim((string) $error->getMessage());
        $meetUpcomingProbe['error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'other';
    }
}
$meetGateClass = 'Delnavazan\\Platform\\Core\\Application\\RecordingAuthorisationGate';
$meetProviderControlVerified = class_exists($meetGateClass)
    && method_exists($meetGateClass, 'providerConsentEnforced')
    && call_user_func(array($meetGateClass, 'providerConsentEnforced'), 'google_meet');
$meetRecordingConfiguration = array(
    'read_only' => true,
    'policy' => 'consent_first',
    'provider_control_verified' => (bool) $meetProviderControlVerified,
    'active_classrooms_by_recording_state' => $meetRecordingStates,
    'upcoming_window' => array(
        'total' => (int) ($meetRecordingUpcoming['total'] ?? 0),
        'configured' => (int) ($meetRecordingUpcoming['configured'] ?? 0),
    ),
    'upcoming_breakdown' => $meetRecordingBreakdown,
    'upcoming_reference_probe' => $meetReferenceProbe,
    'recent_events' => $meetRecentEvents,
);

$bookingRecovery = array(
    'available' => false,
    'rows' => array(),
    'error' => null,
    'organizer_read_status' => 'unavailable_isolated_bootstrap',
);
try {
    if (function_exists('wp_set_current_user')) wp_set_current_user(1);
    $recoveryClass = '\\Delnavazan\\Platform\\Core\\Application\\BookingRecoveryAuditService';
    if (class_exists($recoveryClass)) {
        if (method_exists($recoveryClass, 'inconsistentWithoutOrganizerHealth')) {
            $bookingRecovery['available'] = true;
            $bookingRecovery['rows'] = (new $recoveryClass())->inconsistentWithoutOrganizerHealth(50);
            $bookingRecovery['error'] = null;
        } else {
            $bookingRecovery['error'] = 'booking_recovery_isolated_read_unavailable';
        }
    } else {
        $bookingRecovery['error'] = 'booking_recovery_service_unavailable';
    }
} catch (\Throwable $error) {
    $message = trim($error->getMessage());
    $bookingRecovery['error'] = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'booking_recovery_read_failed';
}

$safeDiagnosticCode = static function (string $value): string {
    $value = strtolower(trim($value));
    return preg_match('/^[a-z0-9_]{1,64}$/D', $value) === 1 ? $value : 'other';
};
$safeDiagnosticCodeOrNone = static function (string $value) use ($safeDiagnosticCode): string {
    $value = trim($value);
    return $value === '' ? 'none' : $safeDiagnosticCode($value);
};
$notificationCutoverOption = get_option('dzn_notification_rule_cutover', null);
$notificationCutoverMap = array();
if (is_array($notificationCutoverOption)) {
    foreach ($notificationCutoverOption as $eventKey => $enabled) {
        $key = (string) $eventKey;
        if (preg_match('/^[a-z0-9_.]{1,191}$/D', $key) === 1) $notificationCutoverMap[$key] = (bool) $enabled;
    }
    ksort($notificationCutoverMap);
}
$notificationCutoverEnabled = array_keys(array_filter($notificationCutoverMap));
$notificationRuleDefinitionStates = $group('notification_rule_definitions', 'state');
$notificationRuleVersionStates = $group('notification_rule_versions', 'state');
$notificationRuleEventStates = $group('notification_rule_events', 'state');
$notificationRuleDeliveryStates = $group('notification_rule_deliveries', 'state');
$notificationRuleAttemptRows = $wpdb->get_results(
    "SELECT channel,state,COALESCE(outcome_code,'') outcome_code,COUNT(*) total FROM {$p}notification_rule_attempts GROUP BY channel,state,outcome_code ORDER BY total DESC LIMIT 50",
    ARRAY_A
) ?: array();
$notificationRuleAttemptOutcomes = array();
foreach ($notificationRuleAttemptRows as $row) {
    $notificationRuleAttemptOutcomes[] = array(
        'channel' => $safeDiagnosticCode((string) ($row['channel'] ?? '')),
        'state' => $safeDiagnosticCode((string) ($row['state'] ?? '')),
        'outcome_code' => $safeDiagnosticCodeOrNone((string) ($row['outcome_code'] ?? '')),
        'total' => (int) ($row['total'] ?? 0),
    );
}
$notificationRuleLogRows = $wpdb->get_results($wpdb->prepare(
    "SELECT level,code,COUNT(*) total FROM {$p}notification_rule_logs WHERE created_at>=%s GROUP BY level,code ORDER BY total DESC LIMIT 30",
    gmdate('Y-m-d H:i:s', time() - 86400)
), ARRAY_A) ?: array();
$notificationRuleLogCodes = array();
foreach ($notificationRuleLogRows as $row) {
    $notificationRuleLogCodes[] = array(
        'level' => $safeDiagnosticCode((string) ($row['level'] ?? '')),
        'code' => $safeDiagnosticCodeOrNone((string) ($row['code'] ?? '')),
        'total' => (int) ($row['total'] ?? 0),
    );
}
$notificationOutboxRows = $wpdb->get_results(
    "SELECT status,COUNT(*) total FROM {$p}platform_outbox WHERE notification_id IS NOT NULL GROUP BY status ORDER BY status",
    ARRAY_A
) ?: array();
$notificationOutboxByStatus = array();
foreach ($notificationOutboxRows as $row) $notificationOutboxByStatus[$safeDiagnosticCode((string) ($row['status'] ?? ''))] = (int) ($row['total'] ?? 0);
$notificationAttemptRows = $wpdb->get_results(
    "SELECT state,COALESCE(outcome_code,'') outcome_code,COALESCE(failure_class,'') failure_class,COUNT(*) total FROM {$p}notification_attempts GROUP BY state,outcome_code,failure_class ORDER BY total DESC LIMIT 50",
    ARRAY_A
) ?: array();
$notificationAttemptOutcomes = array();
foreach ($notificationAttemptRows as $row) {
    $notificationAttemptOutcomes[] = array(
        'state' => $safeDiagnosticCode((string) ($row['state'] ?? '')),
        'outcome_code' => $safeDiagnosticCodeOrNone((string) ($row['outcome_code'] ?? '')),
        'failure_class' => $safeDiagnosticCodeOrNone((string) ($row['failure_class'] ?? '')),
        'total' => (int) ($row['total'] ?? 0),
    );
}
$notificationDeliveryRows = $wpdb->get_results(
    "SELECT delivery_state,applied,COUNT(*) total FROM {$p}notification_deliveries GROUP BY delivery_state,applied ORDER BY delivery_state,applied",
    ARRAY_A
) ?: array();
$notificationDeliveryStates = array();
foreach ($notificationDeliveryRows as $row) {
    $notificationDeliveryStates[] = array(
        'delivery_state' => $safeDiagnosticCode((string) ($row['delivery_state'] ?? '')),
        'applied' => (int) ($row['applied'] ?? 0) === 1,
        'total' => (int) ($row['total'] ?? 0),
    );
}
$notificationProviderMessageRows = $wpdb->get_results(
    "SELECT provider,channel,state,COUNT(*) total,MIN(created_at) oldest,MAX(updated_at) newest FROM {$p}telnyx_messages GROUP BY provider,channel,state ORDER BY provider,channel,state LIMIT 50",
    ARRAY_A
) ?: array();
$notificationProviderMessageStates = array();
foreach ($notificationProviderMessageRows as $row) {
    $notificationProviderMessageStates[] = array(
        'provider' => $safeDiagnosticCode((string) ($row['provider'] ?? '')),
        'channel' => $safeDiagnosticCode((string) ($row['channel'] ?? '')),
        'state' => $safeDiagnosticCode((string) ($row['state'] ?? '')),
        'total' => (int) ($row['total'] ?? 0),
        'oldest_utc' => $row['oldest'] ?? null,
        'newest_utc' => $row['newest'] ?? null,
    );
}
$notificationProviderEventRows = $wpdb->get_results(
    "SELECT provider,event_type,delivery_state,COALESCE(outcome_code,'') outcome_code,COUNT(*) total,MAX(occurred_at) newest FROM {$p}telnyx_events GROUP BY provider,event_type,delivery_state,outcome_code ORDER BY total DESC LIMIT 50",
    ARRAY_A
) ?: array();
$notificationProviderEventOutcomes = array();
foreach ($notificationProviderEventRows as $row) {
    $notificationProviderEventOutcomes[] = array(
        'provider' => $safeDiagnosticCode((string) ($row['provider'] ?? '')),
        'event_type' => $safeDiagnosticCode((string) ($row['event_type'] ?? '')),
        'delivery_state' => $safeDiagnosticCode((string) ($row['delivery_state'] ?? '')),
        'outcome_code' => $safeDiagnosticCodeOrNone((string) ($row['outcome_code'] ?? '')),
        'total' => (int) ($row['total'] ?? 0),
        'newest_utc' => $row['newest'] ?? null,
    );
}
$notificationProviderReplayRow = $wpdb->get_row(
    "SELECT COALESCE(SUM(replay_count),0) total_replays,COALESCE(SUM(CASE WHEN replay_count>0 THEN 1 ELSE 0 END),0) replayed_events FROM {$p}telnyx_events",
    ARRAY_A
) ?: array();
$notificationProviderReplayCounters = array(
    'total_replays' => (int) ($notificationProviderReplayRow['total_replays'] ?? 0),
    'replayed_events' => (int) ($notificationProviderReplayRow['replayed_events'] ?? 0),
);
$notificationHookConstant = static function (string $class, string $fallback): string {
    return class_exists($class) && defined($class . '::HOOK') ? (string) constant($class . '::HOOK') : $fallback;
};
$notificationDispatchClass = 'Delnavazan\\Platform\\Integrations\\Notifications\\NotificationWorkerBootstrap';
$notificationRuleWorkerClass = 'Delnavazan\\Platform\\Integrations\\Notifications\\Rules\\NotificationRuleDispatchWorker';
$notificationWorkerDefinitions = array(
    'dispatch' => array('hook' => $notificationHookConstant($notificationDispatchClass, 'dzn_notification_dispatch'), 'class' => $notificationDispatchClass),
    'rule_dispatch' => array('hook' => $notificationHookConstant($notificationRuleWorkerClass, 'dzn_notification_rule_dispatch'), 'class' => $notificationRuleWorkerClass),
);
$notificationWorkerHealth = array();
foreach ($notificationWorkerDefinitions as $key => $definition) {
    $notificationWorkerHealth[$key] = array(
        'hook' => $definition['hook'],
        'class_loaded' => class_exists($definition['class']),
        'hook_registered' => null,
        'hook_registration_status' => 'unavailable_isolated_bootstrap',
        'schedule_read_status' => $cronReadStatus,
        'scheduled' => false,
        'occurrences' => 0,
        'recurrence' => null,
        'next_run_utc' => null,
        'health' => array(),
    );
}
$notificationNextRun = array();
$notificationRecurrences = array();
foreach ((array) $cron as $timestamp => $events) {
    foreach ((array) $events as $hook => $unused) {
        $hook = (string) $hook;
        foreach ($notificationWorkerDefinitions as $key => $definition) {
            if ($hook !== $definition['hook']) continue;
            $notificationWorkerHealth[$key]['scheduled'] = true;
            $notificationWorkerHealth[$key]['occurrences'] += is_array($unused) ? count($unused) : 1;
            $ts = (int) $timestamp;
            if (!isset($notificationNextRun[$key]) || $ts < $notificationNextRun[$key]) $notificationNextRun[$key] = $ts;
            foreach ((array) $unused as $event) {
                $schedule = is_array($event) ? (string) ($event['schedule'] ?? '') : '';
                if ($schedule !== '') {
                    $notificationRecurrences[$key][in_array($schedule, $cronKnownRecurrences, true) ? $schedule : 'other'] = true;
                }
            }
        }
    }
}
foreach ($notificationWorkerDefinitions as $key => $definition) {
    if (isset($notificationNextRun[$key])) $notificationWorkerHealth[$key]['next_run_utc'] = gmdate('Y-m-d H:i:s', (int) $notificationNextRun[$key]);
    if (!empty($notificationRecurrences[$key])) $notificationWorkerHealth[$key]['recurrence'] = implode(',', array_keys($notificationRecurrences[$key]));
    $hook = $definition['hook'];
    $safeHook = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($hook)), '_');
    $raw = get_option(substr('dzn_worker_health_' . $safeHook, 0, 191), array());
    $ioRaw = get_option(substr('dzn_worker_health_io_' . $safeHook . '_' . substr(hash('sha256', $hook), 0, 8), 0, 191), array());
    $health = is_array($raw) ? $raw : array();
    $io = is_array($ioRaw) ? $ioRaw : array();
    $notificationWorkerHealth[$key]['health'] = array(
        'last_started_at' => (int) ($health['last_started_at'] ?? 0) > 0 ? gmdate('Y-m-d H:i:s', (int) $health['last_started_at']) : null,
        'last_heartbeat_at' => (int) ($health['last_heartbeat_at'] ?? 0) > 0 ? gmdate('Y-m-d H:i:s', (int) $health['last_heartbeat_at']) : null,
        'last_success_at' => (int) ($health['last_success_at'] ?? 0) > 0 ? gmdate('Y-m-d H:i:s', (int) $health['last_success_at']) : null,
        'last_failure_at' => (int) ($health['last_failure_at'] ?? 0) > 0 ? gmdate('Y-m-d H:i:s', (int) $health['last_failure_at']) : null,
        'last_outcome' => (string) ($health['last_outcome'] ?? '') !== '' ? $safeDiagnosticCode((string) $health['last_outcome']) : '',
        'last_failure_error_code' => (string) ($health['last_failure_error_code'] ?? '') !== '' ? $safeDiagnosticCode((string) $health['last_failure_error_code']) : '',
        'consecutive_failures' => (int) ($health['consecutive_failures'] ?? 0),
        'active_run_count' => is_array($health['active_runs'] ?? null) ? count($health['active_runs']) : 0,
        'timed_out_run_count' => is_array($health['timed_out_runs'] ?? null) ? count($health['timed_out_runs']) : 0,
        'internal_failure_code' => (string) ($io['code'] ?? '') !== '' ? $safeDiagnosticCode((string) $io['code']) : '',
    );
    if (!$cronSupported) {
        $notificationWorkerHealth[$key]['scheduled'] = null;
        $notificationWorkerHealth[$key]['occurrences'] = null;
        $notificationWorkerHealth[$key]['recurrence'] = null;
        $notificationWorkerHealth[$key]['next_run_utc'] = null;
    }
    $nextRunTs = $cronSupported ? ($notificationNextRun[$key] ?? null) : null;
    $overdue = $cronSupported && $nextRunTs !== null && (int) $nextRunTs < time() - 300;
    $scheduled = $cronSupported ? (bool) $notificationWorkerHealth[$key]['scheduled'] : null;
    $outcome = (string) $notificationWorkerHealth[$key]['health']['last_outcome'];
    $consecutive = (int) $notificationWorkerHealth[$key]['health']['consecutive_failures'];
    $internalCode = (string) $notificationWorkerHealth[$key]['health']['internal_failure_code'];
    $notificationWorkerHealth[$key]['overdue'] = $overdue;
    $notificationWorkerHealth[$key]['schedule_status'] = !$cronSupported ? 'unavailable' : (!$scheduled ? 'unscheduled' : ($overdue ? 'overdue' : 'scheduled'));
    $notificationWorkerHealth[$key]['health_attention'] = $overdue
        || in_array($outcome, array('failed', 'skipped', 'interrupted', 'stalled', 'unknown'), true)
        || $consecutive > 0
        || $internalCode !== '';
}
$notificationProviderReadiness = array(
    'status' => 'partial_isolated_bootstrap',
    'credential_read_status' => 'unavailable_isolated_bootstrap',
    'notification_runtime_status' => 'unavailable_isolated_bootstrap',
    'whatsapp_send_ready' => null,
    'whatsapp_webhook_ready' => null,
    'sms_ir_verified' => null,
    'notification_runtime_configured' => null,
    'configuration_presence' => array(
        'integration_settings_option_present' => $diagnosticIntegrationOptionPresent,
        'sms_ir_credential_present' => $diagnosticIntegrationFieldPresent('sms_ir', 'api_key'),
        'sms_ir_sender_present' => $diagnosticIntegrationFieldPresent('sms_ir', 'sender_id'),
        'sms_ir_test_success_recorded' => $diagnosticSmsIrTestSuccessRecorded,
        'whatsapp_phone_identifier_present' => $diagnosticIntegrationFieldPresent('whatsapp', 'phone_number_id'),
        'whatsapp_credential_present' => $diagnosticIntegrationFieldPresent('whatsapp', 'access_token'),
        'whatsapp_signing_credential_present' => $diagnosticIntegrationFieldPresent('whatsapp', 'app_secret'),
        'whatsapp_webhook_verification_present' => $diagnosticIntegrationFieldPresent('whatsapp', 'verify_token'),
        'google_application_identifier_present' => $diagnosticGoogleClientIdPresent,
        'google_application_credential_present' => $diagnosticGoogleClientSecretPresent,
    ),
);
$notificationOperational = array(
    'read_only' => true,
    'rule_engine' => array(
        'cutover_option_present' => $notificationCutoverOption !== null,
        'cutover_map' => $notificationCutoverMap,
        'cutover_enabled_count' => count($notificationCutoverEnabled),
        'cutover_enabled_events' => $notificationCutoverEnabled,
        'rule_definition_states' => $notificationRuleDefinitionStates,
        'rule_version_states' => $notificationRuleVersionStates,
        'rule_event_states' => $notificationRuleEventStates,
        'rule_events_pending_older_15m' => $count('notification_rule_events', "state='pending' AND observed_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE"),
        'rule_events_pending_older_60m' => $count('notification_rule_events', "state='pending' AND observed_at < UTC_TIMESTAMP() - INTERVAL 60 MINUTE"),
        'rule_delivery_states' => $notificationRuleDeliveryStates,
        'rule_deliveries_due' => $count('notification_rule_deliveries', "state IN ('scheduled','queued') AND scheduled_for<=UTC_TIMESTAMP()"),
        'rule_deliveries_overdue_15m' => $count('notification_rule_deliveries', "state IN ('scheduled','queued') AND scheduled_for < UTC_TIMESTAMP() - INTERVAL 15 MINUTE"),
        'rule_deliveries_retry_due' => $count('notification_rule_deliveries', "state IN ('scheduled','queued','retry') AND next_attempt_at IS NOT NULL AND next_attempt_at<=UTC_TIMESTAMP()"),
        'rule_deliveries_retry_next_hour' => $count('notification_rule_deliveries', "state IN ('scheduled','queued','retry') AND next_attempt_at IS NOT NULL AND next_attempt_at > UTC_TIMESTAMP() AND next_attempt_at <= UTC_TIMESTAMP() + INTERVAL 1 HOUR"),
        'rule_suppressed_deliveries' => $count('notification_rule_deliveries', "state IN ('suppressed','cancelled')"),
        'rule_attempt_outcomes' => $notificationRuleAttemptOutcomes,
        'rule_log_codes_24h' => $notificationRuleLogCodes,
    ),
    'canonical_queue' => array(
        'notification_states' => $group('notifications', 'state'),
        'notification_pending_older_15m' => $count('notifications', "state IN ('pending','scheduled','queued') AND COALESCE(scheduled_for,created_at) < UTC_TIMESTAMP() - INTERVAL 15 MINUTE"),
        'notification_pending_older_60m' => $count('notifications', "state IN ('pending','scheduled','queued') AND COALESCE(scheduled_for,created_at) < UTC_TIMESTAMP() - INTERVAL 60 MINUTE"),
        'outbox_by_status' => $notificationOutboxByStatus,
        'outbox_pending_older_15m' => $count('platform_outbox', "notification_id IS NOT NULL AND status='pending' AND available_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE"),
        'outbox_pending_older_60m' => $count('platform_outbox', "notification_id IS NOT NULL AND status='pending' AND available_at < UTC_TIMESTAMP() - INTERVAL 60 MINUTE"),
        'attempt_outcomes' => $notificationAttemptOutcomes,
        'attempts_leased_older_15m' => $count('notification_attempts', "state='leased' AND leased_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE"),
        'attempt_expired_leases' => $count('notification_attempts', "state='leased' AND lease_expires_at<=UTC_TIMESTAMP() AND finished_at IS NULL"),
        'deliveries' => $notificationDeliveryStates,
        'deliveries_unapplied' => $count('notification_deliveries', "applied=0"),
        'deliveries_observed_24h' => $count('notification_deliveries', "occurred_at>=UTC_TIMESTAMP() - INTERVAL 24 HOUR"),
        'suppression_states' => $group('notification_suppressions', 'state'),
        'suppressed_notifications' => $count('notifications', "state='suppressed'"),
        'provider_message_states' => $notificationProviderMessageStates,
        'provider_webhook_outcomes' => $notificationProviderEventOutcomes,
        'provider_webhook_replays' => $notificationProviderReplayCounters,
    ),
    'worker_health' => $notificationWorkerHealth,
    'provider_readiness' => $notificationProviderReadiness,
    'generated_at' => gmdate('Y-m-d H:i:s'),
);

$diagnosticRoot = defined('ABSPATH') ? (string) ABSPATH : dirname(__DIR__, 2) . '/';
$diagnosticHtaccess = rtrim($diagnosticRoot, '/') . '/.htaccess';
$diagnosticHtaccessReadable = is_file($diagnosticHtaccess) && is_readable($diagnosticHtaccess)
    && (int) @filesize($diagnosticHtaccess) <= 5 * 1024 * 1024;
$diagnosticHtaccessHandlers = array();
if ($diagnosticHtaccessReadable) {
    $htaccessContents = @file_get_contents($diagnosticHtaccess);
    if (is_string($htaccessContents) && preg_match_all('/^\s*(?:AddHandler|AddType|SetHandler)\s+([^\s#]+)/mi', $htaccessContents, $htaccessMatches)) {
        foreach ($htaccessMatches[1] as $handlerToken) {
            $handlerToken = strtolower(trim((string) $handlerToken));
            if (strlen($handlerToken) > 80) continue;
            if (preg_match('/^(?:application\/x-httpd-[a-z0-9-]{0,32}php[a-z0-9-]{0,16}|lsphp[0-9]{1,3}(?:\.[0-9]{1,2})?|php[0-9]{1,3}(?:\.[0-9]{1,2})?)$/', $handlerToken, $handlerMatch)) {
                $diagnosticHtaccessHandlers[$handlerMatch[0]] = true;
            }
        }
    }
}
$runtimeCompatibility = array(
    'read_only' => true,
    'wp_cli_php_version' => PHP_VERSION,
    'wp_cli_sapi' => PHP_SAPI,
    'wp_cron_disabled' => defined('DISABLE_WP_CRON') ? (bool) DISABLE_WP_CRON : false,
    'htaccess_present_and_readable' => $diagnosticHtaccessReadable,
    'htaccess_php_handler_tokens' => array_keys($diagnosticHtaccessHandlers),
    'web_php_version_status' => 'requires_authorised_host_operator_or_shell_probe_evidence',
    'worker_runtime_status' => 'requires_authorised_host_operator_or_shell_probe_evidence',
);

$completedMigrations = (array) get_option('dzn_platform_completed_migrations', array());
$commercialRuleClass = 'Delnavazan\\Platform\\Core\\Application\\CommercialRule';
$financeRuleClass = 'Delnavazan\\Platform\\Core\\Application\\Finance\\FinanceRule';
$refundPolicyClass = 'Delnavazan\\Platform\\Core\\Application\\Finance\\RefundEvidencePolicy';
// Fixed vocabularies come from the deployed rule classes (loaded as definitions only); if a class
// is unavailable the allowlist is empty and every observed label fails closed to one `other` bucket.
$commercialExceptionReasons = class_exists($commercialRuleClass) && defined($commercialRuleClass . '::EXCEPTION_REASONS')
    ? array_values((array) constant($commercialRuleClass . '::EXCEPTION_REASONS'))
    : array();
$commercialSignals = class_exists($commercialRuleClass) && defined($commercialRuleClass . '::RECONCILIATION_SIGNALS')
    ? array_values((array) constant($commercialRuleClass . '::RECONCILIATION_SIGNALS'))
    : array();
$financeEvidenceKinds = array('refund','chargeback');
$financeEvidenceStates = class_exists($commercialRuleClass) && defined($commercialRuleClass . '::EVIDENCE_STATES')
    ? array_values((array) constant($commercialRuleClass . '::EVIDENCE_STATES'))
    : array();
$chargebackAcceptedReason = class_exists($refundPolicyClass) && defined($refundPolicyClass . '::CHARGEBACK_ACCEPTED_REASON')
    ? (string) constant($refundPolicyClass . '::CHARGEBACK_ACCEPTED_REASON')
    : '';
$financeEvidenceReasons = array_values(array_unique(array_merge(
    $commercialExceptionReasons,
    $commercialSignals,
    array('awaiting_settlement'),
    $chargebackAcceptedReason !== '' ? array($chargebackAcceptedReason) : array()
)));
$commercialExceptionAllowlist = array_values(array_unique(array_merge(
    $commercialExceptionReasons,
    $commercialSignals,
    $chargebackAcceptedReason !== '' ? array($chargebackAcceptedReason) : array()
)));
$financeExceptionReasons = class_exists($financeRuleClass) && defined($financeRuleClass . '::EXCEPTION_REASON_CODES')
    ? array_values((array) constant($financeRuleClass . '::EXCEPTION_REASON_CODES'))
    : array();
$reconciliationOperations = array('reconcile_financial_evidence','apply_chargeback_reversal');
$reconciliationResultStates = array('accepted','rejected','conflicted','reversed','deferred');
$readGroupedRows = static function (string $sql) use ($wpdb): array {
    $wpdb->last_error = '';
    $rows = $wpdb->get_results($sql, ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) return array('ok' => false, 'rows' => array());
    return array('ok' => true, 'rows' => $rows);
};
$readCount = static function (string $table, string $where = '1=1') use ($count): ?int {
    return $count($table, $where);
};
$optionRowExists = static function (string $name) use ($wpdb): ?bool {
    $wpdb->last_error = '';
    $found = $wpdb->get_var($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name));
    if ($wpdb->last_error !== '') return null;
    return $found !== null;
};
$wpdb->last_error = '';
$roleBackfillUsers = $wpdb->get_col("SELECT DISTINCT l.wordpress_user_id FROM {$p}teacher_principal_links l INNER JOIN {$p}teacher_onboarding_states o ON o.teacher_id=l.teacher_id INNER JOIN {$p}teachers t ON t.id=l.teacher_id INNER JOIN {$p}teacher_availability_profiles p ON p.teacher_id=t.id AND p.status='active' AND p.timezone=t.timezone INNER JOIN {$p}teacher_availability_rules r ON r.profile_id=p.id AND r.teacher_id=t.id AND r.status='active' AND r.timezone=p.timezone AND r.state IN ('preferred','requestable') WHERE l.wordpress_user_id IS NOT NULL AND l.status='active' AND l.revoked_at IS NULL AND o.state='active' AND o.readiness_state='ready' AND t.status='active' AND t.archived_at IS NULL");
$roleBackfillReadOk = $wpdb->last_error === '';
$roleBackfillLookupOk = $roleBackfillReadOk;
$roleBackfillMissing = 0;
if ($roleBackfillReadOk) {
    foreach ((array) $roleBackfillUsers as $roleBackfillUserId) {
        try {
            $roleBackfillUser = get_user_by('id', (int) $roleBackfillUserId);
        } catch (\Throwable) {
            $roleBackfillUser = false;
        }
        if (!$roleBackfillUser) {
            $roleBackfillLookupOk = false;
            continue;
        }
        if (!in_array('dzn_teacher', (array) ($roleBackfillUser->roles ?? array()), true)) $roleBackfillMissing++;
    }
}
$wpdb->last_error = '';
$teacherProjectionMismatch = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}teacher_principal_links l INNER JOIN {$p}teachers t ON t.id=l.teacher_id WHERE l.status='active' AND l.revoked_at IS NULL AND (t.wordpress_user_id IS NULL OR t.wordpress_user_id<>l.wordpress_user_id)");
$teacherProjectionReadOk = $wpdb->last_error === '';
$migrationLockPresent = $optionRowExists('dzn_platform_migration_lock');
$storedSchemaOptionRaw = get_option('dzn_platform_schema_version', null);
$schemaOptionValid = is_string($storedSchemaOptionRaw) && preg_match('/^[0-9]{1,6}$/D', trim($storedSchemaOptionRaw)) === 1;
$schemaOptionValue = $schemaOptionValid ? trim($storedSchemaOptionRaw) : null;
$schemaOptionStatus = $storedSchemaOptionRaw === null ? 'missing' : ($schemaOptionValid ? 'valid' : 'invalid');
$migrationReadiness = array(
    'read_only' => true,
    'schema_option' => $schemaOptionValue,
    'schema_option_status' => $schemaOptionStatus,
    'completed_marker_count' => count($completedMigrations),
    'completed_093_teacher_principal_role_backfill' => in_array('093_teacher_principal_role_backfill', $completedMigrations, true),
    'completed_099_booking_waiting_list' => in_array('099_booking_waiting_list', $completedMigrations, true),
    'completed_099_post_intro_recovery_diagnostics' => in_array('099_post_intro_recovery_diagnostics', $completedMigrations, true),
    'completed_101_configuration_centre' => in_array('101_configuration_centre', $completedMigrations, true),
    'completed_103_notification_rule_engine' => in_array('103_notification_rule_engine', $completedMigrations, true),
    'migration_lock_present' => $migrationLockPresent,
    'teacher_principal_projection_mismatch_count' => $teacherProjectionReadOk ? $teacherProjectionMismatch : null,
    'teacher_principal_role_backfill_expected_count' => $roleBackfillReadOk ? count((array) $roleBackfillUsers) : null,
    'teacher_principal_role_backfill_missing_role_count' => ($roleBackfillReadOk && $roleBackfillLookupOk) ? $roleBackfillMissing : null,
    'read_status' => array(
        'role_backfill' => !$roleBackfillReadOk ? 'read_failed' : (!$roleBackfillLookupOk ? 'user_lookup_failed' : 'ok'),
        'projection' => $teacherProjectionReadOk ? 'ok' : 'read_failed',
        'migration_lock_option' => $migrationLockPresent === null ? 'read_failed' : 'ok',
    ),
);
$wpdb->last_error = '';
$activeTeacherPrincipalCol = $wpdb->get_col("SELECT DISTINCT l.wordpress_user_id FROM {$p}teacher_principal_links l INNER JOIN {$p}teachers t ON t.id=l.teacher_id WHERE l.wordpress_user_id IS NOT NULL AND l.status='active' AND l.revoked_at IS NULL AND t.status='active' AND t.archived_at IS NULL");
$activeTeacherPrincipalReadOk = $wpdb->last_error === '' && is_array($activeTeacherPrincipalCol);
$activeTeacherIds = array();
if ($activeTeacherPrincipalReadOk) {
    foreach ($activeTeacherPrincipalCol as $value) {
        $value = (int) $value;
        if ($value > 0) $activeTeacherIds[$value] = true;
    }
    $activeTeacherIds = array_keys($activeTeacherIds);
}
$teacherRoleLookupOk = $activeTeacherPrincipalReadOk;
$teacherRolePresent = 0;
$teacherRoleMissing = 0;
$teacherRoleBuckets = array(
    'teacher_role_only' => 0,
    'teacher_plus_subscriber' => 0,
    'teacher_plus_other_roles' => 0,
    'missing_teacher_role_subscriber' => 0,
    'missing_teacher_role_other' => 0,
);
if ($activeTeacherPrincipalReadOk) {
    foreach ($activeTeacherIds as $teacherUserId) {
        try {
            $teacherRoleUser = get_user_by('id', (int) $teacherUserId);
        } catch (\Throwable) {
            $teacherRoleUser = false;
        }
        if (!$teacherRoleUser) {
            $teacherRoleLookupOk = false;
            continue;
        }
        $teacherRoles = array_values(array_unique(array_map('strval', (array) ($teacherRoleUser->roles ?? array()))));
        if (in_array('dzn_teacher', $teacherRoles, true)) {
            $teacherRolePresent++;
            $otherRoles = array_values(array_diff($teacherRoles, array('dzn_teacher')));
            if ($otherRoles === array()) $teacherRoleBuckets['teacher_role_only']++;
            elseif ($otherRoles === array('subscriber')) $teacherRoleBuckets['teacher_plus_subscriber']++;
            else $teacherRoleBuckets['teacher_plus_other_roles']++;
        } else {
            $teacherRoleMissing++;
            if ($teacherRoles === array('subscriber')) $teacherRoleBuckets['missing_teacher_role_subscriber']++;
            else $teacherRoleBuckets['missing_teacher_role_other']++;
        }
    }
}
$teacherRoleAuditEvents = array(
    'teacher.archived', 'teacher.restored', 'teacher_principal.offboarded',
    'teacher_principal.admin_linked', 'teacher_principal.claim_finalized',
    'teacher_onboarding.reset', 'teacher_onboarding.access_unlinked',
    'teacher_onboarding.exclusive_user_deleted', 'teacher_invitation.removed',
    'teacher_role.granted', 'teacher_role.removed',
);
$teacherRoleAuditRead = $readGroupedRows(
    "SELECT event_type,COUNT(*) total,MAX(occurred_at) newest_utc FROM {$p}platform_audit_events ".
    "WHERE occurred_at>=UTC_TIMESTAMP() - INTERVAL 30 DAY AND event_type IN ('".implode("','", $teacherRoleAuditEvents)."') ".
    "GROUP BY event_type ORDER BY event_type"
);
$teacherRoleAuditBuckets = array();
if ($teacherRoleAuditRead['ok']) {
    foreach ($teacherRoleAuditRead['rows'] as $row) {
        $eventType = $safeAllowedLabel($row['event_type'] ?? null, $teacherRoleAuditEvents);
        if ($eventType === null) continue;
        $teacherRoleAuditBuckets[] = array(
            'event_type' => $eventType,
            'total' => (int) ($row['total'] ?? 0),
            'newest_utc' => isset($row['newest_utc']) && $row['newest_utc'] !== null ? (string) $row['newest_utc'] : null,
        );
    }
}
$teacherRoleIntegrity = array(
    'read_only' => true,
    'active_teacher_principal_count' => $activeTeacherPrincipalReadOk ? count($activeTeacherIds) : null,
    'teacher_role_present_count' => ($activeTeacherPrincipalReadOk && $teacherRoleLookupOk) ? $teacherRolePresent : null,
    'teacher_role_missing_count' => ($activeTeacherPrincipalReadOk && $teacherRoleLookupOk) ? $teacherRoleMissing : null,
    'role_state_counts' => ($activeTeacherPrincipalReadOk && $teacherRoleLookupOk) ? $teacherRoleBuckets : null,
    'role_audit_event_counts' => $teacherRoleAuditRead['ok'] ? $teacherRoleAuditBuckets : null,
    'role_change_origin_audit_scope' => 'platform_lifecycle_events_only_no_native_wordpress_role_edit_audit',
    'native_wordpress_role_edit_audit' => 'unavailable',
    'read_status' => array(
        'role_directory' => $activeTeacherPrincipalReadOk ? 'ok' : 'read_failed',
        'user_role_lookup' => !$activeTeacherPrincipalReadOk ? 'read_failed' : ($teacherRoleLookupOk ? 'ok' : 'user_lookup_failed'),
        'role_audit_events' => $teacherRoleAuditRead['ok'] ? 'ok' : 'read_failed',
    ),
);
$financialEvidenceRead = $readGroupedRows("SELECT evidence_kind,processing_state,COALESCE(reason_code,'') reason_code,COUNT(*) total FROM {$p}commercial_payment_evidence WHERE evidence_kind IN ('refund','chargeback') GROUP BY evidence_kind,processing_state,COALESCE(reason_code,'') ORDER BY evidence_kind,processing_state,reason_code");
$financialEvidenceBuckets = array();
if ($financialEvidenceRead['ok']) {
    foreach ($financialEvidenceRead['rows'] as $row) {
        $evidenceKind = $safeAllowedLabel($row['evidence_kind'] ?? null, $financeEvidenceKinds) ?? 'other';
        $processingState = $safeAllowedLabel($row['processing_state'] ?? null, $financeEvidenceStates) ?? 'other';
        $reasonCode = $safeAllowedLabel($row['reason_code'] ?? null, $financeEvidenceReasons);
        $bucketKey = $evidenceKind . "\x1f" . $processingState . "\x1f" . ($reasonCode ?? '');
        if (!isset($financialEvidenceBuckets[$bucketKey])) {
            $financialEvidenceBuckets[$bucketKey] = array(
                'evidence_kind' => $evidenceKind,
                'processing_state' => $processingState,
                'reason_code' => $reasonCode,
                'total' => 0,
            );
        }
        $financialEvidenceBuckets[$bucketKey]['total'] += (int) ($row['total'] ?? 0);
    }
    ksort($financialEvidenceBuckets);
    $financialEvidenceBuckets = array_values($financialEvidenceBuckets);
}
$commercialExceptionRead = $readGroupedRows("SELECT reason_code,COUNT(*) total FROM {$p}commercial_exceptions WHERE state='open' GROUP BY reason_code ORDER BY reason_code");
$openCommercialExceptionBuckets = array();
if ($commercialExceptionRead['ok']) {
    foreach ($commercialExceptionRead['rows'] as $row) {
        $reasonCode = $safeAllowedLabel($row['reason_code'] ?? null, $commercialExceptionAllowlist) ?? 'other';
        if (!isset($openCommercialExceptionBuckets[$reasonCode])) $openCommercialExceptionBuckets[$reasonCode] = array('reason_code' => $reasonCode, 'total' => 0);
        $openCommercialExceptionBuckets[$reasonCode]['total'] += (int) ($row['total'] ?? 0);
    }
    ksort($openCommercialExceptionBuckets);
    $openCommercialExceptionBuckets = array_values($openCommercialExceptionBuckets);
}
$financeExceptionRead = $readGroupedRows("SELECT reason_code,COUNT(*) total FROM {$p}finance_exceptions WHERE state='open' GROUP BY reason_code ORDER BY reason_code");
$openFinanceExceptionBuckets = array();
if ($financeExceptionRead['ok']) {
    foreach ($financeExceptionRead['rows'] as $row) {
        $reasonCode = $safeAllowedLabel($row['reason_code'] ?? null, $financeExceptionReasons) ?? 'other';
        if (!isset($openFinanceExceptionBuckets[$reasonCode])) $openFinanceExceptionBuckets[$reasonCode] = array('reason_code' => $reasonCode, 'total' => 0);
        $openFinanceExceptionBuckets[$reasonCode]['total'] += (int) ($row['total'] ?? 0);
    }
    ksort($openFinanceExceptionBuckets);
    $openFinanceExceptionBuckets = array_values($openFinanceExceptionBuckets);
}
$reconciliationCommandRead = $readGroupedRows("SELECT operation,result_state,COUNT(*) total FROM {$p}commercial_commands WHERE operation IN ('reconcile_financial_evidence','apply_chargeback_reversal') GROUP BY operation,result_state ORDER BY operation,result_state");
$reconciliationCommandBuckets = array();
if ($reconciliationCommandRead['ok']) {
    foreach ($reconciliationCommandRead['rows'] as $row) {
        $operation = $safeAllowedLabel($row['operation'] ?? null, $reconciliationOperations) ?? 'other';
        $resultState = $safeAllowedLabel($row['result_state'] ?? null, $reconciliationResultStates) ?? 'other';
        $bucketKey = $operation . "\x1f" . $resultState;
        if (!isset($reconciliationCommandBuckets[$bucketKey])) $reconciliationCommandBuckets[$bucketKey] = array('operation' => $operation, 'result_state' => $resultState, 'total' => 0);
        $reconciliationCommandBuckets[$bucketKey]['total'] += (int) ($row['total'] ?? 0);
    }
    ksort($reconciliationCommandBuckets);
    $reconciliationCommandBuckets = array_values($reconciliationCommandBuckets);
}
$financeCursorPresent = $optionRowExists('dzn_financial_reconciliation_cursors');
$financeCursors = get_option('dzn_financial_reconciliation_cursors', null);
$financeCursorValueValid = $financeCursorPresent === true ? is_array($financeCursors) : null;
$financeCursorKeys = null;
if ($financeCursorPresent === false) {
    $financeCursorKeys = array();
} elseif ($financeCursorPresent === true && is_array($financeCursors)) {
    $financeCursorKeys = array();
    foreach (array('legacy', 'orphan', 'deferred', 'pending', 'unmatched', 'restored_review') as $cursorKey) {
        if (array_key_exists($cursorKey, $financeCursors)) $financeCursorKeys[] = $cursorKey;
    }
}
$financialOperational = array(
    'read_only' => true,
    'refund_chargeback_evidence' => $financialEvidenceRead['ok'] ? $financialEvidenceBuckets : null,
    'unmatched_evidence_count' => $readCount('commercial_payment_evidence', "evidence_kind IN ('refund','chargeback') AND processing_state='unmatched'"),
    'deferred_evidence_count' => $readCount('commercial_payment_evidence', "evidence_kind IN ('refund','chargeback') AND processing_state='deferred'"),
    'rejected_evidence_count' => $readCount('commercial_payment_evidence', "evidence_kind IN ('refund','chargeback') AND processing_state='rejected'"),
    'reversed_evidence_count' => $readCount('commercial_payment_evidence', "evidence_kind IN ('refund','chargeback') AND processing_state='reversed'"),
    'reconciliation_pending_exception_count' => $readCount('commercial_exceptions', "reason_code='financial_reconciliation_pending' AND state='open'"),
    'legacy_unmarked_accepted_chargeback_count' => $readCount('commercial_payment_evidence', "evidence_kind='chargeback' AND processing_state='accepted' AND (reason_code IS NULL OR reason_code='')"),
    'open_commercial_exceptions' => $commercialExceptionRead['ok'] ? $openCommercialExceptionBuckets : null,
    'open_finance_exceptions' => $financeExceptionRead['ok'] ? $openFinanceExceptionBuckets : null,
    'reconciliation_command_states' => $reconciliationCommandRead['ok'] ? $reconciliationCommandBuckets : null,
    'reconciliation_cursor_option_present' => $financeCursorPresent,
    'reconciliation_cursor_value_valid' => $financeCursorValueValid,
    'reconciliation_cursor_keys' => $financeCursorKeys,
    'read_status' => array(
        'evidence' => $financialEvidenceRead['ok'] ? 'ok' : 'read_failed',
        'commercial_exceptions' => $commercialExceptionRead['ok'] ? 'ok' : 'read_failed',
        'finance_exceptions' => $financeExceptionRead['ok'] ? 'ok' : 'read_failed',
        'reconciliation_commands' => $reconciliationCommandRead['ok'] ? 'ok' : 'read_failed',
        'reconciliation_cursor_option' => $financeCursorPresent === null ? 'read_failed' : 'ok',
    ),
);
$attendanceProviderActorClass = 'Delnavazan\\Platform\\Core\\Application\\ProviderEvidenceSystemActor';
$attendanceSettlementActorClass = 'Delnavazan\\Platform\\Core\\Application\\CanonicalAttendanceSettlementSystemActor';
$attendanceProviderActorReady = class_exists($attendanceProviderActorClass);
$attendanceSettlementActorReady = class_exists($attendanceSettlementActorClass);
$attendancePendingSettlements = $readCount('canonical_attendance_cases', "state='settlement_pending'");
$attendanceActorOperational = array(
    'read_only' => true,
    'provider_evidence_configured' => $attendanceProviderActorReady ? $attendanceProviderActorClass::isConfigured() : null,
    'settlement_configured' => $attendanceSettlementActorReady ? $attendanceSettlementActorClass::isConfigured() : null,
    'pending_settlements_count' => $attendancePendingSettlements,
    'actor_probe_status' => ($attendanceProviderActorReady && $attendanceSettlementActorReady) ? 'observed_structural_check' : 'unavailable_plugin_class_unavailable',
    'pending_settlements_read' => $attendancePendingSettlements === null ? 'read_failed' : 'ok',
);

$wpdb->last_error = '';
$introObligationMappingCountRaw = $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_objects WHERE canonical_kind='intro_obligation'");
$introObligationMappingReadOk = $wpdb->last_error === '' && $introObligationMappingCountRaw !== null && preg_match('/^[0-9]+$/D', (string) $introObligationMappingCountRaw) === 1;
$rollbackCompatibility = array(
    'read_only' => true,
    'intro_obligation_mapping_count' => $introObligationMappingReadOk ? (int) $introObligationMappingCountRaw : null,
    'pre_1390_code_compatible' => $introObligationMappingReadOk ? ((int) $introObligationMappingCountRaw === 0) : null,
    'automatic_rollback_guard' => 'refuses_previous_release_without_intro_obligation_support_when_rows_exist',
    'read_status' => $introObligationMappingReadOk ? 'ok' : 'read_failed',
);

$operationalSafeToken = static function ($value, int $max = 64): ?string {
    if ($value === null) return null;
    $text = trim((string) $value);
    if ($text === '') return null;
    return preg_match('/^[A-Za-z0-9_.:-]{1,' . $max . '}$/D', $text) === 1 ? $text : 'other';
};
$operationalSafeCode = static function ($value, int $max = 64) use ($operationalSafeToken): ?string {
    $text = $operationalSafeToken($value, $max);
    if ($text === null || $text === 'other') return $text;
    return preg_match('/^[A-Za-z0-9_.-]+$/D', $text) === 1 ? $text : 'other';
};
$operationalSafeCodeOrNull = static function ($value, int $max = 64) use ($operationalSafeCode): ?string {
    if ($value === null) return null;
    $text = trim((string) $value);
    return $text === '' ? null : $operationalSafeCode($text, $max);
};
$operationalSafeKey = static function ($value, int $max = 96): ?string {
    if ($value === null) return null;
    $text = trim((string) $value);
    if ($text === '') return null;
    return preg_match('/^[A-Za-z0-9_.:-]{1,' . $max . '}$/D', $text) === 1 ? $text : 'other';
};
$operationalSafeRef = static function ($value, int $max = 64): ?string {
    if ($value === null) return null;
    $text = trim((string) $value);
    if ($text === '') return null;
    return preg_match('/^[A-Za-z0-9_.-]{1,' . $max . '}$/D', $text) === 1 ? $text : 'other';
};
$operationalSafeTimezone = static function ($value): ?string {
    if ($value === null) return null;
    $text = trim((string) $value);
    if ($text === '') return null;
    return preg_match('/^[A-Za-z0-9_+\/-]{1,64}$/D', $text) === 1 ? $text : 'other';
};
$operationalSafeUtc = static function ($value): ?string {
    $text = trim((string) ($value ?? ''));
    return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $text) === 1 ? $text : null;
};
$operationalSafeInt = static function ($value): ?int {
    if ($value === null || $value === '') return null;
    return is_numeric($value) ? (int) $value : null;
};
$operationalSafeCurrency = static function ($value): ?string {
    $text = strtoupper(trim((string) ($value ?? '')));
    return preg_match('/^[A-Z]{3}$/D', $text) === 1 ? $text : null;
};
$operationalSafeText = static function ($value, int $max = 190): ?string {
    if ($value === null) return null;
    $text = trim((string) $value);
    if ($text === '') return null;
    $text = preg_replace('/[^A-Za-z0-9 _.,:;=()\/+-]+/', ' ', $text) ?? '';
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
    return $text === '' ? null : substr($text, 0, $max);
};
$readOperationalRows = static function (string $sql, array $args = array()) use ($wpdb): array {
    $wpdb->last_error = '';
    $rows = $args === array()
        ? $wpdb->get_results($sql, ARRAY_A)
        : $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) return array(array(), false);
    return array($rows, true);
};
$readOperationalRow = static function (string $sql, array $args = array()) use ($wpdb): array {
    $wpdb->last_error = '';
    $row = $args === array()
        ? $wpdb->get_row($sql, ARRAY_A)
        : $wpdb->get_row($wpdb->prepare($sql, ...$args), ARRAY_A);
    if ($wpdb->last_error !== '' || ($row !== null && !is_array($row))) return array(null, false);
    return array($row, true);
};
$readOperationalCount = static function (string $sql, array $args = array()) use ($wpdb): ?int {
    $wpdb->last_error = '';
    $value = $args === array()
        ? $wpdb->get_var($sql)
        : $wpdb->get_var($wpdb->prepare($sql, ...$args));
    if ($wpdb->last_error !== '' || $value === null) return null;
    return preg_match('/^[0-9]+$/D', (string) $value) === 1 ? (int) $value : null;
};
$mapFinanceException = static function (array $row) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeUtc, $operationalSafeText): array {
    return array(
        'id' => (int) ($row['id'] ?? 0),
        'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
        'reason_code' => $operationalSafeCode($row['reason_code'] ?? null),
        'severity' => $operationalSafeCode($row['severity'] ?? null),
        'state' => $operationalSafeCode($row['state'] ?? null),
        'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
        'lesson_id' => $operationalSafeInt($row['lesson_id'] ?? null),
        'statement_id' => $operationalSafeInt($row['statement_id'] ?? null),
        'snapshot_id' => $operationalSafeInt($row['snapshot_id'] ?? null),
        'summary' => $operationalSafeText($row['summary'] ?? null),
        'safe_detail' => $operationalSafeText($row['safe_detail'] ?? null),
        'detected_at' => $operationalSafeUtc($row['detected_at'] ?? null),
        'last_seen_at' => $operationalSafeUtc($row['last_seen_at'] ?? null),
        'occurrence_count' => (int) ($row['occurrence_count'] ?? 0),
        'created_at' => $operationalSafeUtc($row['created_at'] ?? null),
        'created_by' => $operationalSafeInt($row['created_by'] ?? null),
    );
};

$financeOpenRowsRaw = array();
$financeOpenRowsRead = false;
list($financeOpenRowsRaw, $financeOpenRowsRead) = $readOperationalRows(
    "SELECT id,reference_code,reason_code,severity,state,teacher_id,lesson_id,statement_id,snapshot_id,summary,safe_detail,detected_at,last_seen_at,occurrence_count,created_at,created_by
     FROM {$p}finance_exceptions WHERE state='open' AND reason_code='snapshot_missing_for_lesson' ORDER BY id DESC LIMIT 50"
);
$financeOpenRows = array_map($mapFinanceException, $financeOpenRowsRaw);
$financeResolvedRowsRaw = array();
$financeResolvedRowsRead = false;
list($financeResolvedRowsRaw, $financeResolvedRowsRead) = $readOperationalRows(
    "SELECT e.id,e.reference_code,e.reason_code,e.severity,e.state,e.teacher_id,e.lesson_id,e.statement_id,e.snapshot_id,e.summary,e.safe_detail,e.occurrence_count,e.detected_at,e.last_seen_at,e.resolved_at,e.created_at,e.created_by,
            CASE WHEN e.resolution_note IS NULL OR TRIM(e.resolution_note)='' THEN 0 ELSE 1 END resolution_note_present,
            CASE WHEN e.lesson_id IS NULL THEN NULL WHEN EXISTS (SELECT 1 FROM {$p}finance_lesson_snapshots snapshot WHERE snapshot.lesson_id=e.lesson_id) THEN 1 ELSE 0 END lesson_snapshot_present,
            CASE WHEN EXISTS (SELECT 1 FROM {$p}platform_audit_events audit WHERE audit.aggregate_type='finance_exceptions' AND audit.aggregate_id=e.id AND audit.event_type='capture_recovered') THEN 1 ELSE 0 END capture_recovered_audit
     FROM {$p}finance_exceptions e
     WHERE e.reason_code='snapshot_missing_for_lesson' AND e.state='resolved'
     ORDER BY e.id DESC LIMIT 25"
);
$financeResolvedRows = array_map(static function (array $row) use ($mapFinanceException, $operationalSafeUtc): array {
    $mapped = $mapFinanceException($row);
    $mapped['resolved_at'] = $operationalSafeUtc($row['resolved_at'] ?? null);
    $mapped['resolution_note_present'] = (int) ($row['resolution_note_present'] ?? 0) === 1;
    $mapped['lesson_snapshot_present'] = ($row['lesson_snapshot_present'] ?? null) === null ? null : ((int) $row['lesson_snapshot_present'] === 1);
    $mapped['capture_recovered_audit'] = (int) ($row['capture_recovered_audit'] ?? 0) === 1;
    return $mapped;
}, $financeResolvedRowsRaw);

$financeBatchRowsRaw = array();
$financeBatchRowsRead = false;
list($financeBatchRowsRaw, $financeBatchRowsRead) = $readOperationalRows(
    "SELECT id,run_key,period_month,mode,state,attempt_count,last_error_code,result_json,started_at,completed_at
     FROM {$p}finance_statement_batch_runs ORDER BY id DESC LIMIT 12"
);
$financeBatchRuns = array();
foreach ($financeBatchRowsRaw as $row) {
    $decoded = json_decode((string) ($row['result_json'] ?? ''), true);
    $decoded = is_array($decoded) ? $decoded : array();
    $periodStart = $operationalSafeUtc($decoded['period_start'] ?? null);
    $periodEnd = $operationalSafeUtc($decoded['period_end'] ?? null);
    $summary = array();
    foreach (array('teachers', 'drafted', 'issued', 'skipped', 'failed') as $summaryKey) {
        if (isset($decoded['summary'][$summaryKey]) && is_numeric($decoded['summary'][$summaryKey])) $summary[$summaryKey] = (int) $decoded['summary'][$summaryKey];
    }
    $teacherRows = array();
    foreach ((array) ($decoded['teachers'] ?? array()) as $teacherRow) {
        if (!is_array($teacherRow)) continue;
        $teacherId = (int) ($teacherRow['teacher_id'] ?? 0);
        if ($teacherId < 1) continue;
        $teacherState = $operationalSafeCode($teacherRow['state'] ?? null) ?? 'other';
        $missingCount = isset($teacherRow['missing_count']) && is_numeric($teacherRow['missing_count']) ? (int) $teacherRow['missing_count'] : 0;
        if ($teacherState !== 'failed' && $missingCount < 1) continue;
        $teacherRows[] = array(
            'teacher_id' => $teacherId,
            'state' => $teacherState,
            'reason' => $operationalSafeCodeOrNull($teacherRow['reason'] ?? null),
            'missing_count' => $missingCount,
            'statement_id' => $operationalSafeInt($teacherRow['statement_id'] ?? null),
            'payable_lessons' => isset($teacherRow['payable_lessons']) && is_numeric($teacherRow['payable_lessons']) ? (int) $teacherRow['payable_lessons'] : null,
            'currency' => $operationalSafeCurrency($teacherRow['currency'] ?? null),
            'payable_amount_minor' => $operationalSafeInt($teacherRow['payable_amount_minor'] ?? null),
        );
    }
    $batchRunId = (int) ($row['id'] ?? 0);
    $run = array(
        'id' => $batchRunId,
        'run_key' => $operationalSafeKey($row['run_key'] ?? null),
        'period_month' => $operationalSafeRef($row['period_month'] ?? null, 16),
        'mode' => $operationalSafeCode($row['mode'] ?? null),
        'state' => $operationalSafeCode($row['state'] ?? null),
        'attempt_count' => (int) ($row['attempt_count'] ?? 0),
        'last_error_code' => $operationalSafeCodeOrNull($row['last_error_code'] ?? null),
        'period_start' => $periodStart,
        'period_end' => $periodEnd,
        'calendar' => $operationalSafeCode($decoded['calendar'] ?? null),
        'timezone' => $operationalSafeTimezone($decoded['timezone'] ?? null),
        'summary' => $summary,
        'failed_or_missing_teachers' => array_slice($teacherRows, 0, 50),
        'started_at' => $operationalSafeUtc($row['started_at'] ?? null),
        'completed_at' => $operationalSafeUtc($row['completed_at'] ?? null),
    );
    $financeBatchRuns[] = $run;
}

$financeTeacherCandidatePeriods = array();
$financeTeacherIdsWithoutLesson = array();
foreach ($financeOpenRows as $row) {
    if ($row['lesson_id'] !== null || $row['teacher_id'] === null || $row['teacher_id'] < 1) continue;
    $teacherId = (int) $row['teacher_id'];
    if (!isset($financeTeacherIdsWithoutLesson[$teacherId])) {
        $financeTeacherIdsWithoutLesson[$teacherId] = array('exception_ids' => array(), 'exception_references' => array());
    }
    $financeTeacherIdsWithoutLesson[$teacherId]['exception_ids'][] = (int) $row['id'];
    if ($row['reference_code'] !== null) $financeTeacherIdsWithoutLesson[$teacherId]['exception_references'][] = (string) $row['reference_code'];
    $detectedAt = $row['detected_at'];
    if ($detectedAt !== null && !isset($financeTeacherCandidatePeriods[$teacherId])) {
        foreach ($financeBatchRuns as $run) {
            if ($run['period_start'] === null || $run['period_end'] === null || $run['started_at'] === null) continue;
            $lower = gmdate('Y-m-d H:i:s', (int) strtotime($run['started_at'] . ' UTC') - 300);
            $upperSource = $run['completed_at'] !== null ? $run['completed_at'] : $run['started_at'];
            $upper = gmdate('Y-m-d H:i:s', (int) strtotime($upperSource . ' UTC') + 3600);
            if ($detectedAt >= $lower && $detectedAt <= $upper) {
                $financeTeacherCandidatePeriods[$teacherId] = array('batch_run_id' => $run['id'], 'period_start' => $run['period_start'], 'period_end' => $run['period_end']);
                break;
            }
        }
    }
}
$mapFinanceRateRecord = static function (array $row, ?string $occurrenceStart) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeCurrency, $operationalSafeUtc, $operationalSafeInt): array {
    $effectiveFrom = $operationalSafeUtc($row['effective_from'] ?? null);
    $effectiveUntil = $operationalSafeUtc($row['effective_until'] ?? null);
    $scopeKind = (string) ($row['scope_kind'] ?? '');
    $courseScopeId = (int) ($row['course_scope_id'] ?? 0);
    $status = (string) ($row['status'] ?? '');
    $slot = ($row['active_slot'] ?? null) === null || ($row['active_slot'] ?? null) === '' ? null : (int) $row['active_slot'];
    $integrityValid = (($scopeKind === 'teacher' && $courseScopeId === 0) || ($scopeKind === 'teacher_course' && $courseScopeId > 0))
        && in_array($status, array('active', 'superseded', 'withdrawn'), true)
        && ($slot === null || $slot === 1)
        && !($slot === 1 && $status !== 'active')
        && !($status === 'withdrawn' && $slot === 1)
        && !($status === 'withdrawn' && ($row['effective_until'] ?? null) === null)
        && (string) ($row['compensation_basis'] ?? '') === 'per_session'
        && is_numeric($row['amount_minor'] ?? null) && (int) $row['amount_minor'] >= 0
        && preg_match('/^[A-Z]{3}$/D', (string) ($row['currency'] ?? '')) === 1
        && $effectiveFrom !== null
        && (int) ($row['rate_version'] ?? 0) >= 1
        && (int) ($row['teacher_id'] ?? 0) >= 1
        && (($row['effective_until'] ?? null) === null || ($effectiveUntil !== null && $effectiveUntil > $effectiveFrom));
    $effectiveForOccurrence = null;
    if ($occurrenceStart !== null && $effectiveFrom !== null) {
        $effectiveForOccurrence = $effectiveFrom <= $occurrenceStart && ($effectiveUntil === null || $effectiveUntil > $occurrenceStart);
    }
    return array(
        'rate_id' => $operationalSafeInt($row['id'] ?? null),
        'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
        'scope_kind' => $operationalSafeCode($row['scope_kind'] ?? null),
        'course_scope_id' => $operationalSafeInt($row['course_scope_id'] ?? null),
        'compensation_basis' => $operationalSafeCode($row['compensation_basis'] ?? null),
        'amount_minor' => $operationalSafeInt($row['amount_minor'] ?? null),
        'currency' => $operationalSafeCurrency($row['currency'] ?? null),
        'effective_from' => $effectiveFrom,
        'effective_until' => $effectiveUntil,
        'status' => $operationalSafeCode($row['status'] ?? null),
        'rate_version' => $operationalSafeInt($row['rate_version'] ?? null),
        'effective_for_occurrence' => $effectiveForOccurrence,
        'integrity_valid' => $integrityValid,
    );
};
$financeRateEvidenceCache = array();
$loadFinanceRateEvidence = static function (int $teacherId, int $courseId, ?string $occurrenceStart) use ($wpdb, $p, $readOperationalRows, $mapFinanceRateRecord, &$financeRateEvidenceCache): array {
    $cacheKey = $teacherId . '|' . $courseId . '|' . ($occurrenceStart ?? '');
    if (isset($financeRateEvidenceCache[$cacheKey])) return $financeRateEvidenceCache[$cacheKey];
    $baseSelect = "SELECT id,reference_code,teacher_id,scope_kind,course_scope_id,compensation_basis,amount_minor,currency,effective_from,effective_until,status,rate_version,active_slot FROM {$p}finance_teacher_rates";
    $scopeWhere = "teacher_id=%d AND (scope_kind='teacher' OR (scope_kind='teacher_course' AND course_scope_id=%d))";
    if ($occurrenceStart === null) {
        list($rateRows, $rateRead) = $readOperationalRows(
            "{$baseSelect} WHERE {$scopeWhere} ORDER BY effective_from DESC,id DESC LIMIT 101",
            array($teacherId, $courseId)
        );
        $truncated = $rateRead && count($rateRows) > 100;
        $records = array_map(static fn(array $row): array => $mapFinanceRateRecord($row, null), array_slice($rateRows, 0, 100));
        $out = array(
            'read_status' => $rateRead ? 'ok' : 'read_failed',
            'occurrence_available' => false,
            'all_rate_count' => $rateRead ? count($rateRows) : null,
            'all_rates_truncated' => $truncated,
            'records' => $records,
            'covering_records' => array(),
            'covering_count' => 0,
            'covering_truncated' => false,
            'rate_resolution_status' => $rateRead ? 'occurrence_anchor_missing' : 'read_failed',
            'rate_missing_for_occurrence' => null,
            'canonical_resolution' => array('resolved' => false, 'reason' => $rateRead ? 'occurrence_anchor_missing' : 'read_failed', 'rate_id' => null, 'rate_reference' => null, 'scope_kind' => null, 'amount_minor' => null, 'currency' => null, 'winning_specificity' => null, 'eligible_count' => null, 'withdrawn_count' => null),
        );
        $financeRateEvidenceCache[$cacheKey] = $out;
        return $out;
    }
    list($rateRows, $rateRead) = $readOperationalRows(
        "{$baseSelect} WHERE {$scopeWhere} AND effective_from<=%s AND (effective_until IS NULL OR effective_until>%s) ORDER BY effective_from DESC,id DESC LIMIT 101",
        array($teacherId, $courseId, $occurrenceStart, $occurrenceStart)
    );
    $truncated = $rateRead && count($rateRows) > 100;
    $records = array_map(static fn(array $row): array => $mapFinanceRateRecord($row, $occurrenceStart), array_slice($rateRows, 0, 100));
    $resolution = array('resolved' => false, 'reason' => 'read_failed', 'rate_id' => null, 'rate_reference' => null, 'scope_kind' => null, 'amount_minor' => null, 'currency' => null, 'winning_specificity' => null, 'eligible_count' => null, 'withdrawn_count' => null);
    $status = 'read_failed';
    $missing = null;
    if ($rateRead && $truncated) {
        $status = 'rate_evidence_truncated';
        $resolution['reason'] = $status;
    } elseif ($rateRead) {
        $invalidRows = array_filter($records, static fn(array $row): bool => ($row['integrity_valid'] ?? false) !== true);
        $courseRows = array_values(array_filter($records, static fn(array $row): bool => ($row['scope_kind'] ?? '') === 'teacher_course'));
        $teacherRows = array_values(array_filter($records, static fn(array $row): bool => ($row['scope_kind'] ?? '') === 'teacher'));
        $winning = $courseRows !== array() ? $courseRows : $teacherRows;
        $winningSpecificity = $courseRows !== array() ? 'teacher_course' : ($teacherRows !== array() ? 'teacher' : null);
        $withdrawn = count(array_filter($winning, static fn(array $row): bool => ($row['status'] ?? '') === 'withdrawn'));
        $eligible = array_values(array_filter($winning, static fn(array $row): bool => in_array((string) ($row['status'] ?? ''), array('active', 'superseded'), true)));
        $unknown = count(array_filter($winning, static fn(array $row): bool => !in_array((string) ($row['status'] ?? ''), array('active', 'superseded', 'withdrawn'), true)));
        $resolution['winning_specificity'] = $winningSpecificity;
        $resolution['withdrawn_count'] = $withdrawn;
        $resolution['eligible_count'] = count($eligible);
        if ($invalidRows !== array()) {
            $status = 'rate_state_not_resolvable'; $resolution['reason'] = $status; $missing = null;
            $resolution['winning_specificity'] = null; $resolution['withdrawn_count'] = null; $resolution['eligible_count'] = null;
        } elseif ($winning === array()) {
            $status = 'rate_missing_for_lesson'; $resolution['reason'] = $status; $missing = true;
        } elseif ($unknown > 0) {
            $status = 'rate_state_not_resolvable'; $resolution['reason'] = $status; $missing = null;
        } elseif ($withdrawn === count($winning)) {
            $status = 'rate_missing_for_lesson'; $resolution['reason'] = $status; $missing = true;
        } elseif (count($eligible) > 1) {
            $status = 'ambiguous_teacher_rate'; $resolution['reason'] = $status; $missing = false;
        } elseif ($eligible === array()) {
            $status = 'rate_missing_for_lesson'; $resolution['reason'] = $status; $missing = true;
        } else {
            $winner = $eligible[0];
            $status = 'resolved';
            $missing = false;
            $resolution = array('resolved' => true, 'reason' => null, 'rate_id' => $winner['rate_id'], 'rate_reference' => $winner['reference_code'], 'scope_kind' => $winner['scope_kind'], 'amount_minor' => $winner['amount_minor'], 'currency' => $winner['currency'], 'winning_specificity' => $winningSpecificity, 'eligible_count' => 1, 'withdrawn_count' => $withdrawn);
        }
    }
    $out = array(
        'read_status' => $rateRead ? 'ok' : 'read_failed',
        'occurrence_available' => true,
        'all_rate_count' => null,
        'all_rates_truncated' => false,
        'records' => $records,
        'covering_records' => $records,
        'covering_count' => $rateRead ? count($rateRows) : null,
        'covering_truncated' => $truncated,
        'rate_resolution_status' => $status,
        'rate_missing_for_occurrence' => $missing,
        'canonical_resolution' => $resolution,
    );
    $financeRateEvidenceCache[$cacheKey] = $out;
    return $out;
};
$loadSnapshotEvidence = static function (int $lessonId) use ($wpdb, $p, $readOperationalRows, $operationalSafeCode, $operationalSafeRef, $operationalSafeUtc): array {
    list($snapshotRows, $snapshotRead) = $readOperationalRows(
        "SELECT id,reference_code,created_at FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d LIMIT 1",
        array($lessonId)
    );
    list($commandRows, $commandRead) = $readOperationalRows(
        "SELECT operation,result_state,reason_code,created_at FROM {$p}finance_snapshot_commands WHERE lesson_id=%d ORDER BY id DESC LIMIT 5",
        array($lessonId)
    );
    $commands = array();
    foreach ($commandRows as $commandRow) {
        $commands[] = array(
            'operation' => $operationalSafeCode($commandRow['operation'] ?? null),
            'result_state' => $operationalSafeCode($commandRow['result_state'] ?? null),
            'reason_code' => $operationalSafeCode($commandRow['reason_code'] ?? null),
            'created_at' => $operationalSafeUtc($commandRow['created_at'] ?? null),
        );
    }
    return array(
        'snapshot_present' => $snapshotRead ? ($snapshotRows !== array()) : null,
        'snapshot_reference' => ($snapshotRead && $snapshotRows) ? $operationalSafeRef($snapshotRows[0]['reference_code'] ?? null) : null,
        'snapshot_read_status' => $snapshotRead ? 'ok' : 'read_failed',
        'capture_command_read_status' => $commandRead ? 'ok' : 'read_failed',
        'recent_capture_commands' => $commands,
    );
};
$batchRunsForTeacher = static function (int $teacherId) use ($financeBatchRuns): array {
    $out = array();
    foreach ($financeBatchRuns as $run) {
        foreach ((array) ($run['failed_or_missing_teachers'] ?? array()) as $teacherRow) {
            if ((int) ($teacherRow['teacher_id'] ?? 0) !== $teacherId) continue;
            $out[] = array(
                'batch_run_id' => $run['id'] ?? null,
                'run_key' => $run['run_key'] ?? null,
                'period_month' => $run['period_month'] ?? null,
                'mode' => $run['mode'] ?? null,
                'state' => $run['state'] ?? null,
                'period_start' => $run['period_start'] ?? null,
                'period_end' => $run['period_end'] ?? null,
                'started_at' => $run['started_at'] ?? null,
                'completed_at' => $run['completed_at'] ?? null,
                'teacher_state' => $teacherRow['state'] ?? null,
                'reason' => $teacherRow['reason'] ?? null,
                'missing_count' => $teacherRow['missing_count'] ?? null,
                'statement_id' => $teacherRow['statement_id'] ?? null,
                'payable_lessons' => $teacherRow['payable_lessons'] ?? null,
                'currency' => $teacherRow['currency'] ?? null,
                'payable_amount_minor' => $teacherRow['payable_amount_minor'] ?? null,
            );
        }
    }
    return $out;
};
$mapMissingSnapshotLesson = static function (array $candidate) use ($operationalSafeInt, $operationalSafeCode, $operationalSafeUtc, $operationalSafeRef, $loadFinanceRateEvidence, $loadSnapshotEvidence): array {
    $lessonId = (int) ($candidate['lesson_id'] ?? 0);
    $teacherId = (int) ($candidate['teacher_id'] ?? 0);
    $courseId = (int) ($candidate['course_id'] ?? 0);
    $occurrenceStarts = $operationalSafeUtc($candidate['occurrence_starts_at_utc'] ?? null);
    return array(
        'lesson_id' => $lessonId,
        'lesson_reference' => $operationalSafeRef($candidate['lesson_reference'] ?? null),
        'teacher_id' => $teacherId,
        'teacher_reference' => $operationalSafeRef($candidate['teacher_reference'] ?? null),
        'student_id' => $operationalSafeInt($candidate['student_id'] ?? null),
        'student_reference' => $operationalSafeRef($candidate['student_reference'] ?? null),
        'course_id' => $courseId,
        'course_reference' => $operationalSafeRef($candidate['course_reference'] ?? null),
        'term_id' => $operationalSafeInt($candidate['term_id'] ?? null),
        'enrolment_id' => $operationalSafeInt($candidate['enrolment_id'] ?? null),
        'record_model' => $operationalSafeCode($candidate['record_model'] ?? null),
        'lifecycle_state' => $operationalSafeCode($candidate['lifecycle_state'] ?? null),
        'legacy_status' => $operationalSafeCode($candidate['status'] ?? null),
        'lesson_type' => $operationalSafeCode($candidate['lesson_type'] ?? null),
        'canonical_sequence' => $operationalSafeInt($candidate['canonical_sequence'] ?? null),
        'schedule_version_id' => $operationalSafeInt($candidate['schedule_version_id'] ?? null),
        'occurrence_starts_at_utc' => $occurrenceStarts,
        'occurrence_ends_at_utc' => $operationalSafeUtc($candidate['occurrence_ends_at_utc'] ?? null),
        'completed_at' => $operationalSafeUtc($candidate['completed_at'] ?? null),
        'cancelled_at' => $operationalSafeUtc($candidate['cancelled_at'] ?? null),
        'payability_present' => (int) ($candidate['payability_present'] ?? 0) === 1,
        'payability_disposition' => $operationalSafeCode($candidate['payability_disposition'] ?? null),
        'remuneration_evidence' => $loadFinanceRateEvidence($teacherId, $courseId, $occurrenceStarts),
        'snapshot_evidence' => $loadSnapshotEvidence($lessonId),
    );
};
$financeCandidateMissingLessons = array();
foreach ($financeTeacherIdsWithoutLesson as $teacherId => $exceptionRefs) {
    $period = $financeTeacherCandidatePeriods[$teacherId] ?? null;
    $baseWhereForTeacher = "l.teacher_id=%d AND l.archived_at IS NULL AND l.activity_type<>'test' AND snapshot.id IS NULL
        AND ((l.record_model='canonical_term_lesson_v1' AND l.lesson_type IN ('standard','replacement') AND l.lifecycle_state IN ('completed','cancelled'))
             OR (l.record_model='legacy_phase1' AND l.lesson_type='introductory' AND l.term_id IS NULL AND l.status IN ('completed','cancelled')))
        AND NOT EXISTS (SELECT 1 FROM {$p}commercial_term_funding_plans plan
            WHERE plan.term_id=l.term_id AND EXISTS (
                SELECT 1 FROM {$p}commercial_obligation_settlements settlement
                INNER JOIN {$p}commercial_offer_obligations obligation ON obligation.id=settlement.obligation_id
                WHERE obligation.offer_id=plan.offer_id AND settlement.provider_mode NOT IN ('live','manual','platform')))";
    $queryForTeacher = static function (string $whereSql, array $args) use ($wpdb, $p, $readOperationalRows, $mapMissingSnapshotLesson): array {
        list($rows, $read) = $readOperationalRows(
            "SELECT l.id lesson_id,l.reference_code lesson_reference,l.teacher_id,l.student_id,l.course_id,l.term_id,l.enrolment_id,l.record_model,l.lifecycle_state,l.status,l.lesson_type,l.canonical_sequence,l.completed_at,l.cancelled_at,
                    student.reference_code student_reference,teacher.reference_code teacher_reference,course.reference_code course_reference,
                    COALESCE(outcome.occurrence_starts_at_utc,schedule.starts_at_utc,legacy_schedule.starts_at_utc) occurrence_starts_at_utc,
                    COALESCE(outcome.occurrence_ends_at_utc,schedule.ends_at_utc,legacy_schedule.ends_at_utc) occurrence_ends_at_utc,
                    COALESCE(outcome.schedule_version_id,schedule.id,legacy_schedule.id) schedule_version_id,
                    CASE WHEN pay.id IS NULL THEN 0 ELSE 1 END payability_present,pay.disposition payability_disposition
             FROM {$p}lessons l
             LEFT JOIN {$p}students student ON student.id=l.student_id
             LEFT JOIN {$p}teachers teacher ON teacher.id=l.teacher_id
             LEFT JOIN {$p}courses course ON course.id=l.course_id
             LEFT JOIN {$p}canonical_lesson_schedule_versions schedule ON schedule.lesson_id=l.id AND schedule.applicable_slot=1
             LEFT JOIN {$p}canonical_lesson_delivery_outcomes outcome ON outcome.lesson_id=l.id AND outcome.applicable_slot=1
             LEFT JOIN {$p}lesson_schedule_versions legacy_schedule ON legacy_schedule.lesson_id=l.id AND legacy_schedule.id=l.current_schedule_version_id AND legacy_schedule.superseded_at IS NULL
             LEFT JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.lesson_id=l.id
             LEFT JOIN {$p}finance_payability_evaluations pay ON pay.lesson_id=l.id AND pay.applicable_slot=1
             WHERE {$whereSql}
             ORDER BY occurrence_starts_at_utc,l.id LIMIT 50",
            $args
        );
        return array(array_map($mapMissingSnapshotLesson, $rows), $read);
    };
    list($allLessons, $allRead) = $queryForTeacher($baseWhereForTeacher, array((int) $teacherId));
    $periodLessons = $allLessons;
    $periodRead = $allRead;
    if ($period !== null) {
        $periodWhere = $baseWhereForTeacher . " AND COALESCE(outcome.occurrence_starts_at_utc,schedule.starts_at_utc,legacy_schedule.starts_at_utc)>=%s AND COALESCE(outcome.occurrence_starts_at_utc,schedule.starts_at_utc,legacy_schedule.starts_at_utc)<%s";
        list($periodLessons, $periodRead) = $queryForTeacher($periodWhere, array((int) $teacherId, $period['period_start'], $period['period_end']));
    }
    list($teacherReferenceRow, $teacherReferenceRead) = $readOperationalRow("SELECT reference_code FROM {$p}teachers WHERE id=%d", array((int) $teacherId));
    $teacherReferenceRaw = ($teacherReferenceRead && is_array($teacherReferenceRow)) ? ($teacherReferenceRow['reference_code'] ?? null) : null;
    $financeCandidateMissingLessons[] = array(
        'teacher_id' => (int) $teacherId,
        'teacher_reference' => $operationalSafeRef($teacherReferenceRaw),
        'exception_ids' => $exceptionRefs['exception_ids'],
        'exception_references' => $exceptionRefs['exception_references'],
        'scope' => $period === null ? 'all_finalised_lessons' : 'matched_batch_period',
        'batch_run_id' => $period['batch_run_id'] ?? null,
        'period_start' => $period['period_start'] ?? null,
        'period_end' => $period['period_end'] ?? null,
        'related_batch_runs' => $batchRunsForTeacher((int) $teacherId),
        'read_status' => $periodRead ? 'ok' : 'read_failed',
        'lessons' => $periodLessons,
        'all_finalised_missing_snapshot_lessons' => $allLessons,
        'all_finalised_read_status' => $allRead ? 'ok' : 'read_failed',
    );
}
$financeOpenExceptionContexts = array();
$financeOpenExceptionContextsRead = $financeOpenRowsRead;
foreach ($financeOpenRows as $row) {
    if ($row['lesson_id'] === null) continue;
    list($lessonRows, $lessonRead) = $readOperationalRows(
        "SELECT l.id lesson_id,l.reference_code lesson_reference,l.teacher_id,l.student_id,l.course_id,l.term_id,l.enrolment_id,l.record_model,l.lifecycle_state,l.status,l.lesson_type,l.canonical_sequence,l.completed_at,l.cancelled_at,
                student.reference_code student_reference,teacher.reference_code teacher_reference,course.reference_code course_reference,
                COALESCE(outcome.occurrence_starts_at_utc,schedule.starts_at_utc,legacy_schedule.starts_at_utc) occurrence_starts_at_utc,
                COALESCE(outcome.occurrence_ends_at_utc,schedule.ends_at_utc,legacy_schedule.ends_at_utc) occurrence_ends_at_utc,
                COALESCE(outcome.schedule_version_id,schedule.id,legacy_schedule.id) schedule_version_id,
                CASE WHEN snapshot.id IS NULL THEN 0 ELSE 1 END snapshot_present,
                CASE WHEN pay.id IS NULL THEN 0 ELSE 1 END payability_present,pay.disposition payability_disposition
         FROM {$p}lessons l
         LEFT JOIN {$p}students student ON student.id=l.student_id
         LEFT JOIN {$p}teachers teacher ON teacher.id=l.teacher_id
         LEFT JOIN {$p}courses course ON course.id=l.course_id
         LEFT JOIN {$p}canonical_lesson_schedule_versions schedule ON schedule.lesson_id=l.id AND schedule.applicable_slot=1
         LEFT JOIN {$p}canonical_lesson_delivery_outcomes outcome ON outcome.lesson_id=l.id AND outcome.applicable_slot=1
         LEFT JOIN {$p}lesson_schedule_versions legacy_schedule ON legacy_schedule.lesson_id=l.id AND legacy_schedule.id=l.current_schedule_version_id AND legacy_schedule.superseded_at IS NULL
         LEFT JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.lesson_id=l.id
         LEFT JOIN {$p}finance_payability_evaluations pay ON pay.lesson_id=l.id AND pay.applicable_slot=1
         WHERE l.id=%d LIMIT 1",
        array((int) $row['lesson_id'])
    );
    if (!$lessonRead) {
        $financeOpenExceptionContextsRead = false;
        $financeOpenExceptionContexts[] = array(
            'exception_id' => $row['id'],
            'exception_reference' => $row['reference_code'],
            'teacher_id' => $row['teacher_id'],
            'lesson_id' => $row['lesson_id'],
            'lesson_present' => null,
            'read_status' => 'read_failed',
        );
        continue;
    }
    if (!$lessonRows) {
        $financeOpenExceptionContexts[] = array(
            'exception_id' => $row['id'],
            'exception_reference' => $row['reference_code'],
            'teacher_id' => $row['teacher_id'],
            'lesson_id' => $row['lesson_id'],
            'lesson_present' => false,
            'read_status' => 'lesson_missing',
        );
        continue;
    }
    $context = array('exception_id' => $row['id'], 'exception_reference' => $row['reference_code'], 'lesson_present' => true) + $mapMissingSnapshotLesson($lessonRows[0]);
    $rateRead = (string) ($context['remuneration_evidence']['read_status'] ?? 'read_failed');
    $snapshotRead = (string) ($context['snapshot_evidence']['snapshot_read_status'] ?? 'read_failed');
    $captureRead = (string) ($context['snapshot_evidence']['capture_command_read_status'] ?? 'read_failed');
    $nestedReadOk = $rateRead === 'ok' && $snapshotRead === 'ok' && $captureRead === 'ok';
    if (!$nestedReadOk) $financeOpenExceptionContextsRead = false;
    $context['read_status'] = $nestedReadOk ? 'ok' : 'partial_read_failed';
    $context['related_batch_runs'] = $batchRunsForTeacher((int) ($context['teacher_id'] ?? 0));
    $context['matching_batch_runs'] = array_values(array_filter($context['related_batch_runs'], static function (array $run) use ($context): bool {
        $start = $context['occurrence_starts_at_utc'] ?? null;
        return $start !== null && ($run['period_start'] ?? null) !== null && ($run['period_end'] ?? null) !== null && $start >= $run['period_start'] && $start < $run['period_end'];
    }));
    $financeOpenExceptionContexts[] = $context;
}

$financeDraftRefusalRowsRaw = array();
$financeDraftRefusalRowsRead = false;
list($financeDraftRefusalRowsRaw, $financeDraftRefusalRowsRead) = $readOperationalRows(
    "SELECT id,operation,teacher_id,statement_id,result_state,reason_code,created_at
     FROM {$p}finance_statement_commands
     WHERE result_state='refused' AND reason_code='snapshot_missing_for_lesson' AND operation='draft'
     ORDER BY id DESC LIMIT 30"
);
$financeDraftRefusals = array();
foreach ($financeDraftRefusalRowsRaw as $row) {
    $financeDraftRefusals[] = array(
        'id' => (int) ($row['id'] ?? 0),
        'operation' => $operationalSafeCode($row['operation'] ?? null),
        'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
        'statement_id' => $operationalSafeInt($row['statement_id'] ?? null),
        'result_state' => $operationalSafeCode($row['result_state'] ?? null),
        'reason_code' => $operationalSafeCode($row['reason_code'] ?? null),
        'created_at' => $operationalSafeUtc($row['created_at'] ?? null),
    );
}

$financeExceptionVerification = array(
    'read_only' => true,
    'open_exception_rows' => $financeOpenRows,
    'open_counts' => array(
        'total' => $readOperationalCount("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE state='open' AND reason_code='snapshot_missing_for_lesson'"),
        'without_lesson' => $readOperationalCount("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE state='open' AND reason_code='snapshot_missing_for_lesson' AND lesson_id IS NULL"),
        'without_statement' => $readOperationalCount("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE state='open' AND reason_code='snapshot_missing_for_lesson' AND statement_id IS NULL"),
        'with_lesson' => $readOperationalCount("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE state='open' AND reason_code='snapshot_missing_for_lesson' AND lesson_id IS NOT NULL"),
        'with_statement' => $readOperationalCount("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE state='open' AND reason_code='snapshot_missing_for_lesson' AND statement_id IS NOT NULL"),
    ),
    'resolved_snapshot_exceptions' => array(
        'total' => $readOperationalCount("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE state='resolved' AND reason_code='snapshot_missing_for_lesson'"),
        'capture_recovered_audit_total' => $readOperationalCount("SELECT COUNT(*) FROM {$p}finance_exceptions e WHERE e.state='resolved' AND e.reason_code='snapshot_missing_for_lesson' AND EXISTS (SELECT 1 FROM {$p}platform_audit_events audit WHERE audit.aggregate_type='finance_exceptions' AND audit.aggregate_id=e.id AND audit.event_type='capture_recovered')"),
        'recent' => $financeResolvedRows,
    ),
    'batch_runs' => $financeBatchRuns,
    'candidate_missing_snapshot_lessons' => $financeCandidateMissingLessons,
    'open_exception_contexts' => $financeOpenExceptionContexts,
    'recent_draft_refusals' => $financeDraftRefusals,
    'read_status' => array(
        'open_exceptions' => $financeOpenRowsRead ? 'ok' : 'read_failed',
        'resolved_exceptions' => $financeResolvedRowsRead ? 'ok' : 'read_failed',
        'batch_runs' => $financeBatchRowsRead ? 'ok' : 'read_failed',
        'open_exception_contexts' => $financeOpenExceptionContextsRead ? 'ok' : 'read_failed',
        'draft_refusals' => $financeDraftRefusalRowsRead ? 'ok' : 'read_failed',
    ),
);

$financeOperatorAuthority = (static function () use ($wpdb, $operationalSafeToken, $operationalSafeCode): array {
    $capabilityGroups = array(
        'statement_disbursement_required' => array('dzn_manage_finance_statements', 'dzn_manage_teacher_statement_disbursements'),
        'finance_read' => array('dzn_view_finance_authority', 'dzn_view_payment_execution_authority', 'dzn_view_cash_ledger', 'dzn_view_commercial_authority'),
        'prohibited_unrelated' => array(
            'dzn_manage_payment_execution', 'dzn_manage_refund_reviews',
            'dzn_manage_commercial_policies', 'dzn_manage_commercial_promotions',
            'dzn_manage_teacher_rates', 'dzn_manage_finance_policies', 'dzn_manage_lesson_payability',
            'dzn_manage_cash_ledger', 'dzn_manage_payment_providers', 'dzn_manage_provider_integrations',
            'dzn_ingest_commercial_payment_evidence', 'dzn_ingest_payment_provider_events',
            'dzn_manage_collection_intents', 'dzn_manage_renewal_cycles', 'dzn_manage_teachers',
            'dzn_manage_students', 'manage_options',
        ),
    );
    $allCapabilities = array_values(array_unique(array_merge(...array_values($capabilityGroups))));
    $requestedRaw = trim((string) getenv('DZN_DIAGNOSTIC_OPERATOR_USER_ID'));
    $requestedValid = $requestedRaw === '' || preg_match('/^[1-9][0-9]{0,11}$/D', $requestedRaw) === 1;
    $requested = $requestedValid && $requestedRaw !== '' ? (int) $requestedRaw : null;
    $candidateLimit = 1000;
    $wpdb->last_error = '';
    $candidateRowsRaw = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE (meta_key=%s AND (meta_value LIKE %s OR meta_value LIKE %s)) OR meta_key IN (%s,%s) ORDER BY user_id ASC LIMIT %d",
        $wpdb->prefix . 'capabilities',
        '%' . $wpdb->esc_like('"dzn_') . '%',
        '%' . $wpdb->esc_like('"administrator"') . '%',
        'dzn_access_role_assignment_v1',
        'dzn_staff_access_grants_v1',
        $candidateLimit + 1
    ));
    $usersReadOk = $wpdb->last_error === '' && is_array($candidateRowsRaw);
    $usersTruncated = is_array($candidateRowsRaw) && count($candidateRowsRaw) > $candidateLimit;
    $candidateIds = is_array($candidateRowsRaw) ? array_slice($candidateRowsRaw, 0, $candidateLimit) : array();
    if ($requested !== null) $candidateIds[] = $requested;
    $candidateIds = array_values(array_unique(array_filter(array_map('intval', $candidateIds), static fn(int $id): bool => $id > 0)));
    sort($candidateIds);
    $accounts = array();
    $lookupFailed = 0;
    foreach ($candidateIds as $userId) {
        $user = function_exists('get_userdata') ? get_userdata($userId) : false;
        if (!is_object($user)) {
            $lookupFailed++;
            continue;
        }
        $capabilities = array();
        $anyFinanceCapability = false;
        foreach ($allCapabilities as $capability) {
            $held = function_exists('user_can') ? user_can($user, $capability) : (method_exists($user, 'has_cap') ? $user->has_cap($capability) : false);
            $capabilities[$capability] = (bool) $held;
            if ($held) $anyFinanceCapability = true;
        }
        $roles = array();
        foreach ((array) ($user->roles ?? array()) as $role) {
            $safeRole = $operationalSafeToken($role, 64);
            if ($safeRole !== null) $roles[] = $safeRole;
        }
        $roles = array_values(array_unique($roles));
        $delegated = array('read_status' => 'unavailable_class');
        if (class_exists('Delnavazan\\Platform\\Core\\Application\\AccessRoleService')) {
            try {
                $roleService = new \Delnavazan\Platform\Core\Application\AccessRoleService();
                $assignment = $roleService->assignment($userId);
                $effective = $roleService->effective($userId);
                $roleIds = array();
                foreach ((array) ($assignment['roles'] ?? array()) as $roleId) {
                    $safeRoleId = $operationalSafeToken($roleId, 64);
                    if ($safeRoleId !== null) $roleIds[] = $safeRoleId;
                }
                $allowedFinance = array_values(array_filter(array_map('strval', (array) ($assignment['allow'] ?? array())), static fn(string $permission): bool => str_starts_with($permission, 'finance.')));
                $deniedFinance = array_values(array_filter(array_map('strval', (array) ($assignment['deny'] ?? array())), static fn(string $permission): bool => str_starts_with($permission, 'finance.')));
                $effectiveFinance = array_values(array_filter(array_map('strval', (array) ($effective['permissions'] ?? array())), static fn(string $permission): bool => str_starts_with($permission, 'finance.')));
                $delegated = array(
                    'read_status' => 'ok',
                    'saved_assignment' => $roleService->hasSavedAssignment($userId),
                    'role_ids' => array_values(array_unique($roleIds)),
                    'allowed_finance_permissions' => $allowedFinance,
                    'denied_finance_permissions' => $deniedFinance,
                    'effective_finance_permissions' => $effectiveFinance,
                    'effective_permission_count' => count((array) ($effective['permissions'] ?? array())),
                    'legacy' => (bool) ($effective['legacy'] ?? false),
                    'administrator' => (bool) ($effective['administrator'] ?? false),
                );
            } catch (\Throwable $error) {
                $delegated = array('read_status' => 'read_failed');
            }
        }
        $staffAccess = array('read_status' => 'unavailable_class');
        if (class_exists('Delnavazan\\Platform\\Core\\Application\\StaffAccessService')) {
            try {
                $staff = new \Delnavazan\Platform\Core\Application\StaffAccessService();
                $selection = $staff->selectionFor($userId);
                $enabledAreas = array();
                foreach ((array) ($selection['areas'] ?? array()) as $areaKey => $areaState) {
                    $view = !empty($areaState['view']);
                    $manage = !empty($areaState['manage']);
                    if ($view || $manage) {
                        $safeAreaKey = $operationalSafeToken($areaKey, 64);
                        if ($safeAreaKey !== null) $enabledAreas[$safeAreaKey] = array('view' => $view, 'manage' => $manage);
                    }
                }
                $enabledSensitive = array();
                foreach ((array) ($selection['sensitive'] ?? array()) as $sensitiveKey => $enabled) {
                    if (!$enabled) continue;
                    $safeSensitiveKey = $operationalSafeToken($sensitiveKey, 64);
                    if ($safeSensitiveKey !== null) $enabledSensitive[] = $safeSensitiveKey;
                }
                $staffAccess = array('read_status' => 'ok', 'enabled_areas' => $enabledAreas, 'enabled_sensitive' => array_values(array_unique($enabledSensitive)));
            } catch (\Throwable $error) {
                $staffAccess = array('read_status' => 'read_failed');
            }
        }
        $isRequested = $requested !== null && $userId === $requested;
        $financeSensitive = array_intersect(array('teacher_statement_disbursement', 'payment_execution', 'payment_ingestion', 'provider_secrets', 'commercial_policies', 'exceptions'), (array) ($staffAccess['enabled_sensitive'] ?? array())) !== array();
        $financeArea = isset($staffAccess['enabled_areas']['finance']);
        $hasDelegatedFinance = !empty($delegated['effective_finance_permissions']) || !empty($delegated['role_ids']);
        if (!$anyFinanceCapability && !$financeSensitive && !$financeArea && !$hasDelegatedFinance && !$isRequested) continue;
        $accounts[] = array(
            'user_id' => $userId,
            'active' => ((int) ($user->user_status ?? 0)) === 0,
            'roles' => $roles,
            'capabilities' => $capabilities,
            'statement_disbursement_ready' => $capabilities['dzn_manage_finance_statements'] && $capabilities['dzn_manage_teacher_statement_disbursements'],
            'broad_payment_execution' => $capabilities['dzn_manage_payment_execution'],
            'has_manage_options' => $capabilities['manage_options'],
            'delegated_assignment' => $delegated,
            'staff_access' => $staffAccess,
            'requested' => $isRequested,
        );
    }
    $target = null;
    if ($requested !== null) {
        foreach ($accounts as $account) {
            if ((int) $account['user_id'] === $requested) {
                $target = $account;
                break;
            }
        }
    }
    return array(
        'read_only' => true,
        'policy' => array(
            'statement_disbursement_required' => $capabilityGroups['statement_disbursement_required'],
            'finance_read' => $capabilityGroups['finance_read'],
            'prohibited_unrelated' => array_values(array_unique($capabilityGroups['prohibited_unrelated'])),
            'narrow_role_template' => 'statement_disbursement_officer',
            'note' => 'Read-only audit; no WordPress role, user capability, delegated assignment or production data was changed.',
        ),
        'requested_user_id' => $requested,
        'requested_user_id_valid' => $requestedValid,
        'target_account' => $target,
        'finance_capable_accounts' => $accounts,
        'accounts_count' => count($accounts),
        'candidate_limit' => $candidateLimit,
        'users_truncated' => $usersTruncated,
        'read_status' => array(
            'users' => !$usersReadOk ? 'read_failed' : ($usersTruncated ? 'truncated' : 'ok'),
            'user_lookup' => $lookupFailed === 0 ? 'ok' : 'partial_failure',
        ),
    );
})();

$attendanceCaseRowsRaw = array();
$attendanceCaseRowsRead = false;
list($attendanceCaseRowsRaw, $attendanceCaseRowsRead) = $readOperationalRows(
    "SELECT c.id case_id,c.lesson_id,c.teacher_id,c.state,c.rule_version,c.occurrence_start_utc,c.occurrence_end_utc,c.created_at,c.updated_at,
            l.lifecycle_state lesson_lifecycle_state,l.completed_at,l.archived_at lesson_archived_at,
            outcome.outcome_code,outcome.delivery_state,outcome.attendance_state,
            CASE WHEN snapshot.id IS NULL THEN 0 ELSE 1 END snapshot_present,
            pay.disposition payability_disposition,pay.basis_code payability_basis,
            CASE WHEN line.lesson_id IS NULL THEN 0 ELSE 1 END statement_line_present
     FROM {$p}canonical_attendance_cases c
     LEFT JOIN {$p}lessons l ON l.id=c.lesson_id
     LEFT JOIN {$p}canonical_lesson_delivery_outcomes outcome ON outcome.lesson_id=c.lesson_id AND outcome.applicable_slot=1
     LEFT JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.lesson_id=c.lesson_id
     LEFT JOIN {$p}finance_payability_evaluations pay ON pay.lesson_id=c.lesson_id AND pay.applicable_slot=1
     LEFT JOIN (SELECT DISTINCT lesson_id FROM {$p}finance_statement_lines) line ON line.lesson_id=c.lesson_id
     ORDER BY c.id DESC LIMIT 100"
);
$attendanceCases = array();
foreach ($attendanceCaseRowsRaw as $row) {
    $attendanceCases[] = array(
        'case_id' => (int) ($row['case_id'] ?? 0),
        'lesson_id' => (int) ($row['lesson_id'] ?? 0),
        'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
        'state' => $operationalSafeCode($row['state'] ?? null),
        'rule_version' => $operationalSafeCode($row['rule_version'] ?? null),
        'occurrence_start_utc' => $operationalSafeUtc($row['occurrence_start_utc'] ?? null),
        'occurrence_end_utc' => $operationalSafeUtc($row['occurrence_end_utc'] ?? null),
        'lesson_lifecycle_state' => $operationalSafeCode($row['lesson_lifecycle_state'] ?? null),
        'lesson_completed_at' => $operationalSafeUtc($row['completed_at'] ?? null),
        'lesson_archived_at' => $operationalSafeUtc($row['lesson_archived_at'] ?? null),
        'delivery_outcome_code' => $operationalSafeCode($row['outcome_code'] ?? null),
        'delivery_state' => $operationalSafeCode($row['delivery_state'] ?? null),
        'attendance_state' => $operationalSafeCode($row['attendance_state'] ?? null),
        'snapshot_present' => (int) ($row['snapshot_present'] ?? 0) === 1,
        'payability_present' => $operationalSafeCode($row['payability_disposition'] ?? null) !== null,
        'payability_disposition' => $operationalSafeCode($row['payability_disposition'] ?? null),
        'payability_basis' => $operationalSafeCode($row['payability_basis'] ?? null),
        'statement_line_present' => (int) ($row['statement_line_present'] ?? 0) === 1,
        'updated_at' => $operationalSafeUtc($row['updated_at'] ?? null),
    );
}

$attendanceCompletedMissingSnapshotRowsRaw = array();
$attendanceCompletedMissingSnapshotRead = false;
list($attendanceCompletedMissingSnapshotRowsRaw, $attendanceCompletedMissingSnapshotRead) = $readOperationalRows(
    "SELECT l.id lesson_id,l.teacher_id,l.term_id,l.lesson_type,l.completed_at
     FROM {$p}lessons l
     LEFT JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.lesson_id=l.id
     WHERE l.record_model='canonical_term_lesson_v1' AND l.lifecycle_state='completed' AND l.archived_at IS NULL AND l.activity_type<>'test' AND snapshot.id IS NULL
     ORDER BY l.completed_at DESC,l.id DESC LIMIT 50"
);
$attendanceCompletedMissingSnapshot = array();
foreach ($attendanceCompletedMissingSnapshotRowsRaw as $row) {
    $attendanceCompletedMissingSnapshot[] = array(
        'lesson_id' => (int) ($row['lesson_id'] ?? 0),
        'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
        'term_id' => $operationalSafeInt($row['term_id'] ?? null),
        'lesson_type' => $operationalSafeCode($row['lesson_type'] ?? null),
        'completed_at' => $operationalSafeUtc($row['completed_at'] ?? null),
    );
}

$attendancePastAuthorisedRowsRaw = array();
$attendancePastAuthorisedRead = false;
list($attendancePastAuthorisedRowsRaw, $attendancePastAuthorisedRead) = $readOperationalRows(
    "SELECT l.id lesson_id,l.teacher_id,l.term_id,schedule.id schedule_version_id,schedule.starts_at_utc,schedule.ends_at_utc,
            mc.id classroom_id,mc.classroom_state,mc.cohost_state,mc.recording_state,
            CASE WHEN outcome.id IS NULL THEN 0 ELSE 1 END delivery_outcome_present
     FROM {$p}lessons l
     INNER JOIN {$p}canonical_lesson_schedule_versions schedule ON schedule.lesson_id=l.id AND schedule.applicable_slot=1
     LEFT JOIN {$p}canonical_lesson_delivery_outcomes outcome ON outcome.lesson_id=l.id AND outcome.applicable_slot=1
     LEFT JOIN {$p}meet_classrooms mc ON mc.id=(SELECT mc2.id FROM {$p}meet_classrooms mc2 WHERE mc2.lesson_id=l.id AND mc2.active_slot=1 ORDER BY mc2.id DESC LIMIT 1)
     WHERE l.record_model='canonical_term_lesson_v1' AND l.lifecycle_state='authorised' AND l.archived_at IS NULL AND l.activity_type<>'test'
       AND schedule.ends_at_utc<UTC_TIMESTAMP()
       AND NOT EXISTS (SELECT 1 FROM {$p}canonical_attendance_cases c WHERE c.lesson_id=l.id AND c.schedule_version_id=schedule.id)
     ORDER BY schedule.ends_at_utc DESC,l.id LIMIT 50"
);
$attendancePastAuthorised = array();
foreach ($attendancePastAuthorisedRowsRaw as $row) {
    $attendancePastAuthorised[] = array(
        'lesson_id' => (int) ($row['lesson_id'] ?? 0),
        'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
        'term_id' => $operationalSafeInt($row['term_id'] ?? null),
        'schedule_version_id' => $operationalSafeInt($row['schedule_version_id'] ?? null),
        'starts_at_utc' => $operationalSafeUtc($row['starts_at_utc'] ?? null),
        'ends_at_utc' => $operationalSafeUtc($row['ends_at_utc'] ?? null),
        'classroom_id' => $operationalSafeInt($row['classroom_id'] ?? null),
        'classroom_state' => $operationalSafeCode($row['classroom_state'] ?? null),
        'cohost_state' => $operationalSafeCode($row['cohost_state'] ?? null),
        'recording_state' => $operationalSafeCode($row['recording_state'] ?? null),
        'delivery_outcome_present' => (int) ($row['delivery_outcome_present'] ?? 0) === 1,
    );
}

$attendanceDeliveryVerification = array(
    'read_only' => true,
    'cases' => $attendanceCases,
    'counts' => array(
        'canonical_lessons_completed' => $readOperationalCount("SELECT COUNT(*) FROM {$p}lessons WHERE record_model='canonical_term_lesson_v1' AND lifecycle_state='completed' AND archived_at IS NULL AND activity_type<>'test'"),
        'canonical_lessons_completed_with_snapshot' => $readOperationalCount("SELECT COUNT(*) FROM {$p}lessons l INNER JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.lesson_id=l.id WHERE l.record_model='canonical_term_lesson_v1' AND l.lifecycle_state='completed' AND l.archived_at IS NULL AND l.activity_type<>'test'"),
        'canonical_lessons_completed_without_snapshot' => $readOperationalCount("SELECT COUNT(*) FROM {$p}lessons l LEFT JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.lesson_id=l.id WHERE l.record_model='canonical_term_lesson_v1' AND l.lifecycle_state='completed' AND l.archived_at IS NULL AND l.activity_type<>'test' AND snapshot.id IS NULL"),
        'attendance_cases_total' => $readOperationalCount("SELECT COUNT(*) FROM {$p}canonical_attendance_cases"),
        'attendance_cases_completed_lesson' => $readOperationalCount("SELECT COUNT(*) FROM {$p}canonical_attendance_cases c INNER JOIN {$p}lessons l ON l.id=c.lesson_id WHERE l.lifecycle_state='completed'"),
        'attendance_cases_with_snapshot' => $readOperationalCount("SELECT COUNT(*) FROM {$p}canonical_attendance_cases c INNER JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.lesson_id=c.lesson_id"),
        'attendance_cases_with_payability' => $readOperationalCount("SELECT COUNT(*) FROM {$p}canonical_attendance_cases c INNER JOIN {$p}finance_payability_evaluations pay ON pay.lesson_id=c.lesson_id AND pay.applicable_slot=1"),
        'settled_cases_with_completion_snapshot_payability' => $readOperationalCount("SELECT COUNT(*) FROM {$p}canonical_attendance_cases c INNER JOIN {$p}lessons l ON l.id=c.lesson_id INNER JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.lesson_id=c.lesson_id INNER JOIN {$p}finance_payability_evaluations pay ON pay.lesson_id=c.lesson_id AND pay.applicable_slot=1 WHERE c.state='settled' AND l.lifecycle_state='completed'"),
        'past_ended_authorised_without_attendance_case' => $readOperationalCount("SELECT COUNT(*) FROM {$p}lessons l INNER JOIN {$p}canonical_lesson_schedule_versions schedule ON schedule.lesson_id=l.id AND schedule.applicable_slot=1 WHERE l.record_model='canonical_term_lesson_v1' AND l.lifecycle_state='authorised' AND l.archived_at IS NULL AND l.activity_type<>'test' AND schedule.ends_at_utc<UTC_TIMESTAMP() AND NOT EXISTS (SELECT 1 FROM {$p}canonical_attendance_cases c WHERE c.lesson_id=l.id AND c.schedule_version_id=schedule.id)"),
    ),
    'completed_lessons_missing_snapshot' => $attendanceCompletedMissingSnapshot,
    'past_ended_authorised_without_case' => $attendancePastAuthorised,
    'read_status' => array(
        'cases' => $attendanceCaseRowsRead ? 'ok' : 'read_failed',
        'completed_missing_snapshot' => $attendanceCompletedMissingSnapshotRead ? 'ok' : 'read_failed',
        'past_ended_authorised_without_case' => $attendancePastAuthorisedRead ? 'ok' : 'read_failed',
    ),
);

$directTermJobRowsRaw = array();
$directTermJobsRead = false;
list($directTermJobRowsRaw, $directTermJobsRead) = $readOperationalRows(
    "SELECT id,purchase_id,term_id,offer_id,entitlement_id,state,attempt_count,next_attempt_at,last_error_code,created_at,updated_at,completed_at
     FROM {$p}direct_term_activation_jobs ORDER BY id DESC LIMIT 20"
);
$directTermJobs = array();
foreach ($directTermJobRowsRaw as $row) {
    $directTermJobs[] = array(
        'id' => (int) ($row['id'] ?? 0),
        'purchase_id' => $operationalSafeInt($row['purchase_id'] ?? null),
        'term_id' => $operationalSafeInt($row['term_id'] ?? null),
        'offer_id' => $operationalSafeInt($row['offer_id'] ?? null),
        'entitlement_id' => $operationalSafeInt($row['entitlement_id'] ?? null),
        'state' => $operationalSafeCode($row['state'] ?? null),
        'attempt_count' => (int) ($row['attempt_count'] ?? 0),
        'next_attempt_at' => $operationalSafeUtc($row['next_attempt_at'] ?? null),
        'last_error_code' => $operationalSafeCodeOrNull($row['last_error_code'] ?? null),
        'created_at' => $operationalSafeUtc($row['created_at'] ?? null),
        'updated_at' => $operationalSafeUtc($row['updated_at'] ?? null),
        'completed_at' => $operationalSafeUtc($row['completed_at'] ?? null),
    );
}
$directTermWorkerScheduled = null;
if ($cronReadStatus === 'ok') {
    $directTermWorkerScheduled = false;
    foreach ($cronParsedEntries as $entry) {
        if ((string) ($entry['hook'] ?? '') === 'dzn_direct_term_activation_dispatch') {
            $directTermWorkerScheduled = true;
            break;
        }
    }
} elseif ($cronReadStatus === 'absent') {
    $directTermWorkerScheduled = false;
}
$directTermVerification = array(
    'read_only' => true,
    'activation_jobs' => $directTermJobs,
    'activation_job_states' => $group('direct_term_activation_jobs', 'state'),
    'actor_option_configured' => (int) get_option('dzn_direct_term_automation_user_id', 0) > 0,
    'worker_scheduled' => $directTermWorkerScheduled,
    'read_status' => array(
        'jobs' => $directTermJobsRead ? 'ok' : 'read_failed',
        'cron' => $cronReadStatus === 'ok' ? 'ok' : $cronReadStatus,
    ),
);

$studentReference = trim((string) (getenv('DZN_DIAGNOSTIC_STUDENT_REFERENCE') ?: ''));
$studentReferenceValid = $studentReference !== '' && preg_match('/^DZN-STU-[0-9]{6}$/D', $studentReference) === 1;
$studentPaymentVerification = array(
    'read_only' => true,
    'requested' => $studentReference !== '',
    'reference' => $studentReferenceValid ? $studentReference : null,
    'invalid_reference_rejected' => $studentReference !== '' && !$studentReferenceValid,
    'found' => false,
);
if ($studentReferenceValid) {
    $readStatus = array();
    list($studentRow, $studentRead) = $readOperationalRow(
        "SELECT id,reference_code,status,archived_at,created_at FROM {$p}students WHERE reference_code=%s LIMIT 1",
        array($studentReference)
    );
    $readStatus['student'] = $studentRead ? 'ok' : 'read_failed';
    if ($studentRead && is_array($studentRow)) {
        $studentId = (int) ($studentRow['id'] ?? 0);
        $studentPaymentVerification['student'] = array(
            'student_id' => $studentId,
            'reference_code' => $operationalSafeRef($studentRow['reference_code'] ?? null),
            'status' => $operationalSafeCode($studentRow['status'] ?? null),
            'archived_at' => $operationalSafeUtc($studentRow['archived_at'] ?? null),
            'created_at' => $operationalSafeUtc($studentRow['created_at'] ?? null),
        );
        $studentPaymentVerification['found'] = $studentId > 0;

        $mapRows = static function (array $rows, callable $mapper): array {
            $out = array();
            foreach ($rows as $row) $out[] = $mapper($row);
            return $out;
        };
        list($arrangementRowsRaw, $arrangementRead) = $readOperationalRows(
            "SELECT id,reference_code,booking_request_id,course_id,teacher_id,delivery_mode,frequency_per_week,expected_duration_minutes,confirmed_at,accepted_at
             FROM {$p}accepted_service_arrangements WHERE student_id=%d ORDER BY id DESC LIMIT 20",
            array($studentId)
        );
        $readStatus['accepted_arrangements'] = $arrangementRead ? 'ok' : 'read_failed';
        $arrangements = $mapRows($arrangementRowsRaw, static function (array $row) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeUtc): array {
            return array(
                'id' => (int) ($row['id'] ?? 0),
                'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                'booking_request_id' => $operationalSafeInt($row['booking_request_id'] ?? null),
                'course_id' => $operationalSafeInt($row['course_id'] ?? null),
                'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                'delivery_mode' => $operationalSafeCode($row['delivery_mode'] ?? null),
                'frequency_per_week' => $operationalSafeInt($row['frequency_per_week'] ?? null),
                'expected_duration_minutes' => $operationalSafeInt($row['expected_duration_minutes'] ?? null),
                'confirmed_at' => $operationalSafeUtc($row['confirmed_at'] ?? null),
                'accepted_at' => $operationalSafeUtc($row['accepted_at'] ?? null),
            );
        });

        list($enrolmentRowsRaw, $enrolmentRead) = $readOperationalRows(
            "SELECT id,reference_code,record_model,course_id,teacher_id,lifecycle_state,status,accepted_service_arrangement_id,started_at,ended_at,archived_at
             FROM {$p}enrolments WHERE student_id=%d ORDER BY id DESC LIMIT 20",
            array($studentId)
        );
        $readStatus['enrolments'] = $enrolmentRead ? 'ok' : 'read_failed';
        $enrolmentIds = array();
        $enrolments = $mapRows($enrolmentRowsRaw, static function (array $row) use (&$enrolmentIds, $operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeUtc): array {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) $enrolmentIds[] = $id;
            return array(
                'id' => $id,
                'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                'record_model' => $operationalSafeCode($row['record_model'] ?? null),
                'course_id' => $operationalSafeInt($row['course_id'] ?? null),
                'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                'lifecycle_state' => $operationalSafeCode($row['lifecycle_state'] ?? null),
                'status' => $operationalSafeCode($row['status'] ?? null),
                'accepted_service_arrangement_id' => $operationalSafeInt($row['accepted_service_arrangement_id'] ?? null),
                'started_at' => $operationalSafeUtc($row['started_at'] ?? null),
                'ended_at' => $operationalSafeUtc($row['ended_at'] ?? null),
                'archived_at' => $operationalSafeUtc($row['archived_at'] ?? null),
            );
        });
        $enrolmentIds = array_values(array_unique($enrolmentIds));

        $terms = array();
        $assignmentRows = array();
        if ($enrolmentIds === array()) {
            $readStatus['terms'] = 'ok';
            $readStatus['teacher_assignments'] = 'ok';
        } else {
            $enrolmentIn = implode(',', array_map('intval', $enrolmentIds));
            list($termRowsRaw, $termRead) = $readOperationalRows(
                "SELECT id,reference_code,enrolment_id,sequence_number,record_model,lifecycle_state,status,payment_state,lesson_allocation,replacement_allowance,starts_at,ends_at,activated_at,completed_at,archived_at
                 FROM {$p}terms WHERE enrolment_id IN ({$enrolmentIn}) ORDER BY enrolment_id,sequence_number,id"
            );
            $readStatus['terms'] = $termRead ? 'ok' : 'read_failed';
            $terms = $mapRows($termRowsRaw, static function (array $row) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeUtc): array {
                return array(
                    'id' => (int) ($row['id'] ?? 0),
                    'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                    'enrolment_id' => $operationalSafeInt($row['enrolment_id'] ?? null),
                    'sequence_number' => $operationalSafeInt($row['sequence_number'] ?? null),
                    'record_model' => $operationalSafeCode($row['record_model'] ?? null),
                    'lifecycle_state' => $operationalSafeCode($row['lifecycle_state'] ?? null),
                    'status' => $operationalSafeCode($row['status'] ?? null),
                    'payment_state' => $operationalSafeCode($row['payment_state'] ?? null),
                    'lesson_allocation' => $operationalSafeInt($row['lesson_allocation'] ?? null),
                    'replacement_allowance' => $operationalSafeInt($row['replacement_allowance'] ?? null),
                    'starts_at' => $operationalSafeUtc($row['starts_at'] ?? null),
                    'ends_at' => $operationalSafeUtc($row['ends_at'] ?? null),
                    'activated_at' => $operationalSafeUtc($row['activated_at'] ?? null),
                    'completed_at' => $operationalSafeUtc($row['completed_at'] ?? null),
                    'archived_at' => $operationalSafeUtc($row['archived_at'] ?? null),
                );
            });
            list($assignmentRowsRaw, $assignmentRead) = $readOperationalRows(
                "SELECT id,enrolment_id,teacher_id,state,applicable_slot,assigned_at,terminated_at
                 FROM {$p}teacher_assignments WHERE enrolment_id IN ({$enrolmentIn}) ORDER BY enrolment_id,assignment_sequence,id"
            );
            $readStatus['teacher_assignments'] = $assignmentRead ? 'ok' : 'read_failed';
            $assignmentRows = $mapRows($assignmentRowsRaw, static function (array $row) use ($operationalSafeCode, $operationalSafeInt, $operationalSafeUtc): array {
                return array(
                    'id' => (int) ($row['id'] ?? 0),
                    'enrolment_id' => $operationalSafeInt($row['enrolment_id'] ?? null),
                    'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                    'state' => $operationalSafeCode($row['state'] ?? null),
                    'applicable_slot' => $operationalSafeInt($row['applicable_slot'] ?? null),
                    'assigned_at' => $operationalSafeUtc($row['assigned_at'] ?? null),
                    'terminated_at' => $operationalSafeUtc($row['terminated_at'] ?? null),
                );
            });
        }

        list($offerRowsRaw, $offerRead) = $readOperationalRows(
            "SELECT id,reference_code,state,plan_kind,currency,base_amount_minor,discount_total_minor,amount_due_minor,promotion_id,promotion_amount_minor,account_adjustment_id,account_adjustment_amount_minor,committed_sessions,source_kind,authority_basis,course_id,teacher_id,issued_at,expires_at
             FROM {$p}commercial_offers WHERE beneficiary_student_id=%d ORDER BY id DESC LIMIT 20",
            array($studentId)
        );
        $readStatus['commercial_offers'] = $offerRead ? 'ok' : 'read_failed';
        $offerIds = array();
        $offers = $mapRows($offerRowsRaw, static function (array $row) use (&$offerIds, $operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeCurrency, $operationalSafeUtc): array {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) $offerIds[] = $id;
            return array(
                'id' => $id,
                'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                'state' => $operationalSafeCode($row['state'] ?? null),
                'plan_kind' => $operationalSafeCode($row['plan_kind'] ?? null),
                'currency' => $operationalSafeCurrency($row['currency'] ?? null),
                'base_amount_minor' => $operationalSafeInt($row['base_amount_minor'] ?? null),
                'discount_total_minor' => $operationalSafeInt($row['discount_total_minor'] ?? null),
                'amount_due_minor' => $operationalSafeInt($row['amount_due_minor'] ?? null),
                'promotion_id' => $operationalSafeInt($row['promotion_id'] ?? null),
                'promotion_amount_minor' => $operationalSafeInt($row['promotion_amount_minor'] ?? null),
                'account_adjustment_id' => $operationalSafeInt($row['account_adjustment_id'] ?? null),
                'account_adjustment_amount_minor' => $operationalSafeInt($row['account_adjustment_amount_minor'] ?? null),
                'committed_sessions' => $operationalSafeInt($row['committed_sessions'] ?? null),
                'source_kind' => $operationalSafeCode($row['source_kind'] ?? null),
                'authority_basis' => $operationalSafeCode($row['authority_basis'] ?? null),
                'course_id' => $operationalSafeInt($row['course_id'] ?? null),
                'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                'issued_at' => $operationalSafeUtc($row['issued_at'] ?? null),
                'expires_at' => $operationalSafeUtc($row['expires_at'] ?? null),
            );
        });
        $offerIds = array_values(array_unique($offerIds));

        $obligations = array();
        $obligationIds = array();
        if ($offerIds === array()) {
            $readStatus['commercial_obligations'] = 'ok';
        } else {
            $offerIn = implode(',', array_map('intval', $offerIds));
            list($obligationRowsRaw, $obligationRead) = $readOperationalRows(
                "SELECT o.offer_id,o.id obligation_id,o.obligation_sequence,o.sessions_from,o.sessions_to,o.sessions_covered,o.amount_minor,o.currency,o.due_at,
                        s.id settlement_id,s.amount_minor settled_amount,s.currency settlement_currency,s.settled_at,s.provider_mode settlement_provider_mode,
                        e.id evidence_id,e.provider_key evidence_provider_key,e.evidence_kind,e.processing_state,e.provider_mode evidence_provider_mode,e.reason_code
                 FROM {$p}commercial_offer_obligations o
                 LEFT JOIN {$p}commercial_obligation_settlements s ON s.obligation_id=o.id
                 LEFT JOIN {$p}commercial_payment_evidence e ON e.id=s.evidence_id
                 WHERE o.offer_id IN ({$offerIn})
                 ORDER BY o.offer_id,o.obligation_sequence,o.id"
            );
            $readStatus['commercial_obligations'] = $obligationRead ? 'ok' : 'read_failed';
            $obligations = $mapRows($obligationRowsRaw, static function (array $row) use (&$obligationIds, $operationalSafeInt, $operationalSafeCurrency, $operationalSafeUtc, $operationalSafeCode, $operationalSafeCodeOrNull): array {
                $obligationId = (int) ($row['obligation_id'] ?? 0);
                if ($obligationId > 0) $obligationIds[] = $obligationId;
                return array(
                    'offer_id' => $operationalSafeInt($row['offer_id'] ?? null),
                    'obligation_id' => $obligationId,
                    'obligation_sequence' => $operationalSafeInt($row['obligation_sequence'] ?? null),
                    'sessions_from' => $operationalSafeInt($row['sessions_from'] ?? null),
                    'sessions_to' => $operationalSafeInt($row['sessions_to'] ?? null),
                    'sessions_covered' => $operationalSafeInt($row['sessions_covered'] ?? null),
                    'amount_minor' => $operationalSafeInt($row['amount_minor'] ?? null),
                    'currency' => $operationalSafeCurrency($row['currency'] ?? null),
                    'due_at' => $operationalSafeUtc($row['due_at'] ?? null),
                    'settlement_id' => $operationalSafeInt($row['settlement_id'] ?? null),
                    'settled_amount_minor' => $operationalSafeInt($row['settled_amount'] ?? null),
                    'settlement_currency' => $operationalSafeCurrency($row['settlement_currency'] ?? null),
                    'settled_at' => $operationalSafeUtc($row['settled_at'] ?? null),
                    'settlement_provider_mode' => $operationalSafeCode($row['settlement_provider_mode'] ?? null),
                    'evidence_id' => $operationalSafeInt($row['evidence_id'] ?? null),
                    'evidence_provider_key' => $operationalSafeCode($row['evidence_provider_key'] ?? null),
                    'evidence_kind' => $operationalSafeCode($row['evidence_kind'] ?? null),
                    'processing_state' => $operationalSafeCode($row['processing_state'] ?? null),
                    'evidence_provider_mode' => $operationalSafeCode($row['evidence_provider_mode'] ?? null),
                    'reason_code' => $operationalSafeCodeOrNull($row['reason_code'] ?? null),
                );
            });
            $obligationIds = array_values(array_unique($obligationIds));
        }

        list($purchaseRowsRaw, $purchaseRead) = $readOperationalRows(
            "SELECT id,reference_code,offer_id,currency,amount_minor,plan_kind,state,reconciliation_state,accepted_at,first_evidence_id,created_at
             FROM {$p}commercial_purchases WHERE beneficiary_student_id=%d ORDER BY id DESC LIMIT 20",
            array($studentId)
        );
        $readStatus['commercial_purchases'] = $purchaseRead ? 'ok' : 'read_failed';
        $purchaseIds = array();
        $purchases = $mapRows($purchaseRowsRaw, static function (array $row) use (&$purchaseIds, $operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeCurrency, $operationalSafeUtc): array {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) $purchaseIds[] = $id;
            return array(
                'id' => $id,
                'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                'offer_id' => $operationalSafeInt($row['offer_id'] ?? null),
                'currency' => $operationalSafeCurrency($row['currency'] ?? null),
                'amount_minor' => $operationalSafeInt($row['amount_minor'] ?? null),
                'plan_kind' => $operationalSafeCode($row['plan_kind'] ?? null),
                'state' => $operationalSafeCode($row['state'] ?? null),
                'reconciliation_state' => $operationalSafeCode($row['reconciliation_state'] ?? null),
                'accepted_at' => $operationalSafeUtc($row['accepted_at'] ?? null),
                'first_evidence_id' => $operationalSafeInt($row['first_evidence_id'] ?? null),
                'created_at' => $operationalSafeUtc($row['created_at'] ?? null),
            );
        });
        $purchaseIds = array_values(array_unique($purchaseIds));

        list($entitlementRowsRaw, $entitlementRead) = $readOperationalRows(
            "SELECT id,reference_code,purchase_id,session_count,state,term_id,enrolment_id,issued_at,bound_at
             FROM {$p}commercial_entitlements WHERE beneficiary_student_id=%d ORDER BY id DESC LIMIT 20",
            array($studentId)
        );
        $readStatus['commercial_entitlements'] = $entitlementRead ? 'ok' : 'read_failed';
        $entitlements = $mapRows($entitlementRowsRaw, static function (array $row) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeUtc): array {
            return array(
                'id' => (int) ($row['id'] ?? 0),
                'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                'purchase_id' => $operationalSafeInt($row['purchase_id'] ?? null),
                'session_count' => $operationalSafeInt($row['session_count'] ?? null),
                'state' => $operationalSafeCode($row['state'] ?? null),
                'term_id' => $operationalSafeInt($row['term_id'] ?? null),
                'enrolment_id' => $operationalSafeInt($row['enrolment_id'] ?? null),
                'issued_at' => $operationalSafeUtc($row['issued_at'] ?? null),
                'bound_at' => $operationalSafeUtc($row['bound_at'] ?? null),
            );
        });

        $fundingPlans = array();
        if ($enrolmentIds === array()) {
            $readStatus['funding_plans'] = 'ok';
        } else {
            $enrolmentIn = implode(',', array_map('intval', $enrolmentIds));
            list($fundingRowsRaw, $fundingRead) = $readOperationalRows(
                "SELECT id,term_id,enrolment_id,entitlement_id,purchase_id,offer_id,committed_sessions,plan_kind,bound_at
                 FROM {$p}commercial_term_funding_plans WHERE enrolment_id IN ({$enrolmentIn}) ORDER BY id DESC LIMIT 20"
            );
            $readStatus['funding_plans'] = $fundingRead ? 'ok' : 'read_failed';
            $fundingPlans = $mapRows($fundingRowsRaw, static function (array $row) use ($operationalSafeCode, $operationalSafeInt, $operationalSafeUtc): array {
                return array(
                    'id' => (int) ($row['id'] ?? 0),
                    'term_id' => $operationalSafeInt($row['term_id'] ?? null),
                    'enrolment_id' => $operationalSafeInt($row['enrolment_id'] ?? null),
                    'entitlement_id' => $operationalSafeInt($row['entitlement_id'] ?? null),
                    'purchase_id' => $operationalSafeInt($row['purchase_id'] ?? null),
                    'offer_id' => $operationalSafeInt($row['offer_id'] ?? null),
                    'committed_sessions' => $operationalSafeInt($row['committed_sessions'] ?? null),
                    'plan_kind' => $operationalSafeCode($row['plan_kind'] ?? null),
                    'bound_at' => $operationalSafeUtc($row['bound_at'] ?? null),
                );
            });
        }

        list($promotionRowsRaw, $promotionRead) = $readOperationalRows(
            "SELECT pr.id,pr.state,pr.offer_id,pr.promotion_id,pr.consumed_at,pr.revoked_at,pr.reason_code,pm.reference_code promotion_reference_code,pm.kind,pm.percentage_bp,pm.fixed_amount_minor,pm.currency promotion_currency,pm.first_term_only
             FROM {$p}commercial_promotion_redemptions pr
             LEFT JOIN {$p}commercial_promotions pm ON pm.id=pr.promotion_id
             WHERE pr.beneficiary_student_id=%d ORDER BY pr.id DESC LIMIT 20",
            array($studentId)
        );
        $readStatus['promotion_redemptions'] = $promotionRead ? 'ok' : 'read_failed';
        $promotions = $mapRows($promotionRowsRaw, static function (array $row) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeCodeOrNull, $operationalSafeInt, $operationalSafeCurrency, $operationalSafeUtc): array {
            return array(
                'id' => (int) ($row['id'] ?? 0),
                'state' => $operationalSafeCode($row['state'] ?? null),
                'offer_id' => $operationalSafeInt($row['offer_id'] ?? null),
                'promotion_id' => $operationalSafeInt($row['promotion_id'] ?? null),
                'promotion_reference_code' => $operationalSafeRef($row['promotion_reference_code'] ?? null),
                'kind' => $operationalSafeCode($row['kind'] ?? null),
                'percentage_bp' => $operationalSafeInt($row['percentage_bp'] ?? null),
                'fixed_amount_minor' => $operationalSafeInt($row['fixed_amount_minor'] ?? null),
                'promotion_currency' => $operationalSafeCurrency($row['promotion_currency'] ?? null),
                'first_term_only' => $operationalSafeInt($row['first_term_only'] ?? null),
                'consumed_at' => $operationalSafeUtc($row['consumed_at'] ?? null),
                'revoked_at' => $operationalSafeUtc($row['revoked_at'] ?? null),
                'reason_code' => $operationalSafeCodeOrNull($row['reason_code'] ?? null),
            );
        });

        $paymentEvidenceRowsRaw = array();
        $paymentEvidenceRead = true;
        if ($offerIds !== array() || $purchaseIds !== array() || $obligationIds !== array()) {
            $evidenceClauses = array();
            if ($offerIds !== array()) $evidenceClauses[] = 'offer_id IN (' . implode(',', array_map('intval', $offerIds)) . ')';
            if ($purchaseIds !== array()) $evidenceClauses[] = 'purchase_id IN (' . implode(',', array_map('intval', $purchaseIds)) . ')';
            if ($obligationIds !== array()) $evidenceClauses[] = 'obligation_id IN (' . implode(',', array_map('intval', $obligationIds)) . ')';
            list($paymentEvidenceRowsRaw, $paymentEvidenceRead) = $readOperationalRows(
                "SELECT id,reference_code,provider_key,evidence_kind,amount_minor,currency,processing_state,reason_code,offer_id,purchase_id,obligation_id,provider_occurred_at,ingested_at,provider_mode
                 FROM {$p}commercial_payment_evidence WHERE " . implode(' OR ', $evidenceClauses) . " ORDER BY id DESC LIMIT 100"
            );
        }
        $readStatus['payment_evidence'] = $paymentEvidenceRead ? 'ok' : 'read_failed';
        $paymentEvidence = $mapRows($paymentEvidenceRowsRaw, static function (array $row) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeCodeOrNull, $operationalSafeInt, $operationalSafeCurrency, $operationalSafeUtc): array {
            return array(
                'id' => (int) ($row['id'] ?? 0),
                'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                'provider_key' => $operationalSafeCode($row['provider_key'] ?? null),
                'evidence_kind' => $operationalSafeCode($row['evidence_kind'] ?? null),
                'amount_minor' => $operationalSafeInt($row['amount_minor'] ?? null),
                'currency' => $operationalSafeCurrency($row['currency'] ?? null),
                'processing_state' => $operationalSafeCode($row['processing_state'] ?? null),
                'reason_code' => $operationalSafeCodeOrNull($row['reason_code'] ?? null),
                'offer_id' => $operationalSafeInt($row['offer_id'] ?? null),
                'purchase_id' => $operationalSafeInt($row['purchase_id'] ?? null),
                'obligation_id' => $operationalSafeInt($row['obligation_id'] ?? null),
                'provider_occurred_at' => $operationalSafeUtc($row['provider_occurred_at'] ?? null),
                'ingested_at' => $operationalSafeUtc($row['ingested_at'] ?? null),
                'provider_mode' => $operationalSafeCode($row['provider_mode'] ?? null),
            );
        });

        list($checkoutRowsRaw, $checkoutRead) = $readOperationalRows(
            "SELECT id,offer_id,obligation_id,amount_minor,currency,state,provider_key,provider_mode,created_at,expires_at,closed_at,close_reason
             FROM {$p}checkout_sessions WHERE student_id=%d ORDER BY id DESC LIMIT 50",
            array($studentId)
        );
        $readStatus['checkout_sessions'] = $checkoutRead ? 'ok' : 'read_failed';
        $checkouts = $mapRows($checkoutRowsRaw, static function (array $row) use ($operationalSafeCode, $operationalSafeInt, $operationalSafeCurrency, $operationalSafeUtc): array {
            return array(
                'id' => (int) ($row['id'] ?? 0),
                'offer_id' => $operationalSafeInt($row['offer_id'] ?? null),
                'obligation_id' => $operationalSafeInt($row['obligation_id'] ?? null),
                'amount_minor' => $operationalSafeInt($row['amount_minor'] ?? null),
                'currency' => $operationalSafeCurrency($row['currency'] ?? null),
                'state' => $operationalSafeCode($row['state'] ?? null),
                'provider_key' => $operationalSafeCode($row['provider_key'] ?? null),
                'provider_mode' => $operationalSafeCode($row['provider_mode'] ?? null),
                'created_at' => $operationalSafeUtc($row['created_at'] ?? null),
                'expires_at' => $operationalSafeUtc($row['expires_at'] ?? null),
                'closed_at' => $operationalSafeUtc($row['closed_at'] ?? null),
                'close_reason' => $operationalSafeCode($row['close_reason'] ?? null),
            );
        });

        list($introRowsRaw, $introRead) = $readOperationalRows(
            "SELECT id,reference_code,booking_request_id,confirmation_id,teacher_id,course_id,currency,amount_minor,state,provider_key,paid_at,failed_at,refunded_at,failure_reason_code,created_at
             FROM {$p}intro_payment_obligations WHERE student_id=%d ORDER BY id DESC LIMIT 50",
            array($studentId)
        );
        $readStatus['intro_payment_obligations'] = $introRead ? 'ok' : 'read_failed';
        $introPayments = $mapRows($introRowsRaw, static function (array $row) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeCodeOrNull, $operationalSafeInt, $operationalSafeCurrency, $operationalSafeUtc): array {
            return array(
                'id' => (int) ($row['id'] ?? 0),
                'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                'booking_request_id' => $operationalSafeInt($row['booking_request_id'] ?? null),
                'confirmation_id' => $operationalSafeInt($row['confirmation_id'] ?? null),
                'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                'course_id' => $operationalSafeInt($row['course_id'] ?? null),
                'currency' => $operationalSafeCurrency($row['currency'] ?? null),
                'amount_minor' => $operationalSafeInt($row['amount_minor'] ?? null),
                'state' => $operationalSafeCode($row['state'] ?? null),
                'provider_key' => $operationalSafeCode($row['provider_key'] ?? null),
                'paid_at' => $operationalSafeUtc($row['paid_at'] ?? null),
                'failed_at' => $operationalSafeUtc($row['failed_at'] ?? null),
                'refunded_at' => $operationalSafeUtc($row['refunded_at'] ?? null),
                'failure_reason_code' => $operationalSafeCodeOrNull($row['failure_reason_code'] ?? null),
                'created_at' => $operationalSafeUtc($row['created_at'] ?? null),
            );
        });

        list($lessonRowsRaw, $lessonRead) = $readOperationalRows(
            "SELECT id,reference_code,term_id,enrolment_id,teacher_id,lesson_type,lifecycle_state,status,canonical_sequence,sequence_number,completed_at,cancelled_at,archived_at
             FROM {$p}lessons WHERE student_id=%d AND activity_type<>'test' AND archived_at IS NULL
             ORDER BY term_id,COALESCE(canonical_sequence,sequence_number),id LIMIT 200",
            array($studentId)
        );
        $readStatus['lessons'] = $lessonRead ? 'ok' : 'read_failed';
        $lessonStateCounts = array();
        $lessons = $mapRows($lessonRowsRaw, static function (array $row) use (&$lessonStateCounts, $operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeUtc): array {
            $lifecycle = $operationalSafeCode($row['lifecycle_state'] ?? null) ?? 'other';
            $type = $operationalSafeCode($row['lesson_type'] ?? null) ?? 'other';
            $bucket = $type . ':' . $lifecycle;
            $lessonStateCounts[$bucket] = ($lessonStateCounts[$bucket] ?? 0) + 1;
            return array(
                'id' => (int) ($row['id'] ?? 0),
                'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                'term_id' => $operationalSafeInt($row['term_id'] ?? null),
                'enrolment_id' => $operationalSafeInt($row['enrolment_id'] ?? null),
                'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                'lesson_type' => $type,
                'lifecycle_state' => $lifecycle,
                'status' => $operationalSafeCode($row['status'] ?? null),
                'canonical_sequence' => $operationalSafeInt($row['canonical_sequence'] ?? null),
                'sequence_number' => $operationalSafeInt($row['sequence_number'] ?? null),
                'completed_at' => $operationalSafeUtc($row['completed_at'] ?? null),
                'cancelled_at' => $operationalSafeUtc($row['cancelled_at'] ?? null),
                'archived_at' => $operationalSafeUtc($row['archived_at'] ?? null),
            );
        });
        ksort($lessonStateCounts);

        list($commercialExceptionRowsRaw, $commercialExceptionRead) = $readOperationalRows(
            "SELECT id,reference_code,reason_code,severity,state,offer_id,purchase_id,obligation_id,occurrence_count,detected_at,resolved_at
             FROM {$p}commercial_exceptions WHERE student_id=%d ORDER BY id DESC LIMIT 25",
            array($studentId)
        );
        $readStatus['commercial_exceptions'] = $commercialExceptionRead ? 'ok' : 'read_failed';
        $commercialExceptions = $mapRows($commercialExceptionRowsRaw, static function (array $row) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeUtc): array {
            return array(
                'id' => (int) ($row['id'] ?? 0),
                'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                'reason_code' => $operationalSafeCode($row['reason_code'] ?? null),
                'severity' => $operationalSafeCode($row['severity'] ?? null),
                'state' => $operationalSafeCode($row['state'] ?? null),
                'offer_id' => $operationalSafeInt($row['offer_id'] ?? null),
                'purchase_id' => $operationalSafeInt($row['purchase_id'] ?? null),
                'obligation_id' => $operationalSafeInt($row['obligation_id'] ?? null),
                'occurrence_count' => (int) ($row['occurrence_count'] ?? 0),
                'detected_at' => $operationalSafeUtc($row['detected_at'] ?? null),
                'resolved_at' => $operationalSafeUtc($row['resolved_at'] ?? null),
            );
        });

        list($paymentCommandRowsRaw, $paymentCommandRead) = $readOperationalRows(
            "SELECT c.id,c.provider_key,c.mode,c.amount_minor,c.currency,c.obligation_id,c.purchase_id,c.authorised_at,
                    r.result_state,r.reason_code result_reason_code,a.outcome_state,a.outcome_reason_code
             FROM {$p}payment_execution_commands c
             LEFT JOIN {$p}payment_execution_results r ON r.execution_command_id=c.id
             LEFT JOIN {$p}payment_execution_attempts a ON a.id=(SELECT MAX(a2.id) FROM {$p}payment_execution_attempts a2 WHERE a2.execution_command_id=c.id)
             WHERE c.student_id=%d ORDER BY c.id DESC LIMIT 25",
            array($studentId)
        );
        $readStatus['payment_execution_commands'] = $paymentCommandRead ? 'ok' : 'read_failed';
        $paymentCommands = $mapRows($paymentCommandRowsRaw, static function (array $row) use ($operationalSafeCode, $operationalSafeCodeOrNull, $operationalSafeInt, $operationalSafeCurrency, $operationalSafeUtc): array {
            return array(
                'id' => (int) ($row['id'] ?? 0),
                'provider_key' => $operationalSafeCode($row['provider_key'] ?? null),
                'mode' => $operationalSafeCode($row['mode'] ?? null),
                'amount_minor' => $operationalSafeInt($row['amount_minor'] ?? null),
                'currency' => $operationalSafeCurrency($row['currency'] ?? null),
                'obligation_id' => $operationalSafeInt($row['obligation_id'] ?? null),
                'purchase_id' => $operationalSafeInt($row['purchase_id'] ?? null),
                'authorised_at' => $operationalSafeUtc($row['authorised_at'] ?? null),
                'result_state' => $operationalSafeCode($row['result_state'] ?? null),
                'result_reason_code' => $operationalSafeCodeOrNull($row['result_reason_code'] ?? null),
                'attempt_outcome_state' => $operationalSafeCode($row['outcome_state'] ?? null),
                'attempt_outcome_reason_code' => $operationalSafeCodeOrNull($row['outcome_reason_code'] ?? null),
            );
        });

        $settlementModes = array();
        foreach ($obligations as $obligation) {
            if ($obligation['settlement_id'] === null) continue;
            $mode = (string) ($obligation['settlement_provider_mode'] ?? 'other');
            $settlementModes[$mode] = ($settlementModes[$mode] ?? 0) + 1;
        }
        ksort($settlementModes);
        $studentPaymentVerification['accepted_arrangements'] = $arrangements;
        $studentPaymentVerification['enrolments'] = $enrolments;
        $studentPaymentVerification['teacher_assignments'] = $assignmentRows;
        $studentPaymentVerification['terms'] = $terms;
        $studentPaymentVerification['commercial_offers'] = $offers;
        $studentPaymentVerification['commercial_obligations'] = $obligations;
        $studentPaymentVerification['commercial_purchases'] = $purchases;
        $studentPaymentVerification['commercial_entitlements'] = $entitlements;
        $studentPaymentVerification['funding_plans'] = $fundingPlans;
        $studentPaymentVerification['promotion_redemptions'] = $promotions;
        $studentPaymentVerification['payment_evidence'] = $paymentEvidence;
        $studentPaymentVerification['checkout_sessions'] = $checkouts;
        $studentPaymentVerification['intro_payment_obligations'] = $introPayments;
        $studentPaymentVerification['lessons'] = $lessons;
        $studentPaymentVerification['commercial_exceptions'] = $commercialExceptions;
        $studentPaymentVerification['payment_execution_commands'] = $paymentCommands;
        $studentPaymentVerification['summary'] = array(
            'accepted_arrangement_count' => count($arrangements),
            'enrolment_count' => count($enrolments),
            'current_or_authorised_enrolment_count' => count(array_filter($enrolments, static function (array $row): bool { return in_array($row['lifecycle_state'], array('current', 'authorised'), true) && $row['archived_at'] === null; })),
            'term_count' => count($terms),
            'offer_count' => count($offers),
            'offer_states' => array_count_values(array_map(static fn(array $row): string => (string) ($row['state'] ?? 'other'), $offers)),
            'obligation_count' => count($obligations),
            'settled_obligation_count' => count(array_filter($obligations, static fn(array $row): bool => $row['settlement_id'] !== null)),
            'settlement_provider_modes' => $settlementModes,
            'purchase_count' => count($purchases),
            'purchase_states' => array_count_values(array_map(static fn(array $row): string => (string) ($row['state'] ?? 'other'), $purchases)),
            'entitlement_count' => count($entitlements),
            'entitlement_states' => array_count_values(array_map(static fn(array $row): string => (string) ($row['state'] ?? 'other'), $entitlements)),
            'funding_plan_count' => count($fundingPlans),
            'lesson_state_counts' => $lessonStateCounts,
            'payment_evidence_count' => count($paymentEvidence),
            'payment_command_count' => count($paymentCommands),
            'commercial_exception_count' => count($commercialExceptions),
        );
    } elseif ($studentRead) {
        $readStatus['student'] = 'ok';
    }
    $studentPaymentVerification['read_status'] = $readStatus;
}

$operationalVerification = array(
    'read_only' => true,
    'finance_exception_verification' => $financeExceptionVerification,
    'finance_operator_authority' => $financeOperatorAuthority,
    'attendance_delivery_verification' => $attendanceDeliveryVerification,
    'direct_term_verification' => $directTermVerification,
    'student_payment_verification' => $studentPaymentVerification,
);

// Read-only backup/DR audit: UpdraftPlus plugin presence, sanitized schedule/retention/coverage,
// Google Drive selection, encryption presence, history counts and licence presence only. Never
// emits option values, credentials, folder names, paths, filenames, PII or raw history entries.
$backupStringOrNull = static function ($value, string $pattern): ?string {
    if (!is_string($value) && !is_int($value)) return null;
    $text = (string) $value;
    return preg_match($pattern, $text) === 1 ? $text : null;
};
$backupNonNegativeInt = static function ($value): ?int {
    if (is_int($value)) return $value >= 0 ? $value : null;
    if (is_string($value) && preg_match('/^[0-9]{1,12}$/D', $value) === 1) return (int) $value;
    return null;
};
$backupBoolOrNull = static function ($value): ?bool {
    if (is_bool($value)) return $value;
    if (is_int($value) && ($value === 0 || $value === 1)) return $value === 1;
    if (is_string($value)) {
        $normalized = strtolower(trim($value));
        if (in_array($normalized, array('1', 'true', 'yes', 'on'), true)) return true;
        if (in_array($normalized, array('0', 'false', 'no', 'off', ''), true)) return false;
    }
    return null;
};
$backupScheduleLabel = static function ($value): ?string {
    if (!is_string($value)) return null;
    $normalized = strtolower(trim($value));
    $allowed = array(
        'manual', 'hourly', 'every2hours', 'every4hours', 'every6hours', 'every8hours',
        'every12hours', 'twicedaily', 'daily', 'weekly', 'fortnightly', 'monthly',
    );
    return in_array($normalized, $allowed, true) ? $normalized : ($normalized === '' ? null : 'other');
};
$backupServiceLabels = static function ($value): array {
    $values = array();
    if (is_array($value)) {
        foreach ($value as $item) {
            if (is_string($item) || is_int($item)) $values[] = strtolower(trim((string) $item));
        }
    } elseif (is_string($value) || is_int($value)) {
        foreach (preg_split('/[\s,]+/', strtolower(trim((string) $value))) ?: array() as $item) {
            if ($item !== '') $values[] = $item;
        }
    }
    $allowed = array(
        'googledrive', 'google drive', 'dropbox', 's3', 'amazons3', 'onedrive', 'azure',
        'googlecloud', 'b2', 'backblaze', 'wasabi', 'sftp', 'ftp', 'webdav', 'email', 'none',
    );
    $labels = array();
    foreach ($values as $value) {
        if (in_array($value, $allowed, true)) {
            $labels[] = in_array($value, array('google drive'), true) ? 'googledrive' : $value;
        } elseif ($value !== '') {
            $labels[] = 'other';
        }
    }
    $labels = array_values(array_unique($labels));
    sort($labels);
    return $labels;
};
$backupSettingValue = static function (array $settings, array $keys) {
    foreach ($keys as $key) {
        if (array_key_exists($key, $settings)) return $settings[$key];
    }
    return null;
};
$backupCountList = static function ($value): int {
    if (is_array($value)) {
        $count = 0;
        foreach ($value as $item) {
            if (is_string($item)) $count += trim($item) === '' ? 0 : 1;
            elseif (!empty($item)) $count++;
        }
        return $count;
    }
    if (is_string($value)) return trim($value) === '' ? 0 : 1;
    return 0;
};
$backupDateUtcOrNull = static function ($value): ?string {
    if (is_int($value) && $value >= 946684800 && $value <= 4102444800) {
        return gmdate('Y-m-d H:i:s', $value);
    }
    if (is_string($value)) {
        $trimmed = trim($value);
        if (preg_match('/^[0-9]{9,12}$/D', $trimmed) === 1) {
            $timestamp = (int) $trimmed;
            return ($timestamp >= 946684800 && $timestamp <= 4102444800) ? gmdate('Y-m-d H:i:s', $timestamp) : null;
        }
        if ($trimmed !== '') {
            $timestamp = strtotime($trimmed . (str_contains($trimmed, 'Z') ? '' : ' UTC'));
            if ($timestamp !== false && $timestamp >= 946684800 && $timestamp <= 4102444800) {
                return gmdate('Y-m-d H:i:s', $timestamp);
            }
        }
    }
    return null;
};

$updraftPluginDir = '';
if (defined('WP_PLUGIN_DIR')) $updraftPluginDir = rtrim((string) WP_PLUGIN_DIR, '/\\');
if ($updraftPluginDir === '' && defined('ABSPATH')) $updraftPluginDir = rtrim((string) ABSPATH, '/\\') . '/wp-content/plugins';
$activePluginsRaw = get_option('active_plugins', array());
$activePluginsForBackup = is_array($activePluginsRaw) ? array_map('strval', $activePluginsRaw) : array();
$activeSitewideForBackup = array();
if (function_exists('get_site_option')) {
    $activeSitewideRaw = get_site_option('active_sitewide_plugins', array());
    if (is_array($activeSitewideRaw)) $activeSitewideForBackup = array_map('strval', array_keys($activeSitewideRaw));
}
$updraftComponents = array();
if ($updraftPluginDir !== '' && is_dir($updraftPluginDir)) {
    $updraftEntries = @scandir($updraftPluginDir);
    if (is_array($updraftEntries)) {
        foreach ($updraftEntries as $updraftEntry) {
            if ($updraftEntry === '.' || $updraftEntry === '..') continue;
            if (count($updraftComponents) >= 10) break;
            $updraftEntryPath = $updraftPluginDir . '/' . $updraftEntry;
            $updraftCandidates = array();
            if (is_dir($updraftEntryPath)) {
                if (stripos($updraftEntry, 'updraft') === false) continue;
                $updraftFiles = @scandir($updraftEntryPath);
                if (is_array($updraftFiles)) {
                    $candidateCount = 0;
                    foreach ($updraftFiles as $updraftFile) {
                        if ($updraftFile === '.' || $updraftFile === '..') continue;
                        if (strtolower(substr($updraftFile, -4)) !== '.php') continue;
                        if (!is_file($updraftEntryPath . '/' . $updraftFile)) continue;
                        $updraftCandidates[] = $updraftEntry . '/' . $updraftFile;
                        if (++$candidateCount >= 20) break;
                    }
                }
            } elseif (strtolower(substr($updraftEntry, -4)) === '.php'
                && stripos($updraftEntry, 'updraft') !== false
                && is_file($updraftEntryPath)) {
                $updraftCandidates[] = $updraftEntry;
            }
            foreach ($updraftCandidates as $updraftRelative) {
                if (count($updraftComponents) >= 10) break;
                $updraftHead = @file_get_contents($updraftPluginDir . '/' . $updraftRelative, false, null, 0, 16384);
                if (!is_string($updraftHead)) continue;
                if (preg_match('/^[ \t\/*#@]*Plugin Name:\s*(.+)$/mi', $updraftHead, $nameMatch) !== 1) continue;
                if (stripos($nameMatch[1], 'updraft') === false) continue;
                $version = null;
                if (preg_match('/^[ \t\/*#@]*Version:\s*([0-9A-Za-z._+-]{1,32})/mi', $updraftHead, $versionMatch) === 1) {
                    $version = $versionMatch[1];
                }
                $slug = strtolower($updraftEntry);
                if ($slug === 'updraftplus') $kind = 'free';
                elseif (str_contains($slug, 'premium')) $kind = 'premium';
                elseif (str_contains($slug, 'addon')) $kind = 'addon';
                else $kind = 'other';
                $updraftComponents[] = array(
                    'kind' => $kind,
                    'version' => $version,
                    'active' => in_array($updraftRelative, $activePluginsForBackup, true)
                        || in_array($updraftRelative, $activeSitewideForBackup, true),
                );
                break;
            }
        }
    }
}
$updraftInstalled = count($updraftComponents) > 0;
$updraftActive = false;
$updraftVersion = null;
$updraftPremiumInstalled = false;
$updraftPremiumActive = false;
foreach ($updraftComponents as $component) {
    if ($component['active']) $updraftActive = true;
    if ($component['kind'] === 'free' && $updraftVersion === null) $updraftVersion = $component['version'];
    if ($component['kind'] === 'premium') {
        $updraftPremiumInstalled = true;
        if ($component['active']) $updraftPremiumActive = true;
    }
}
if ($updraftVersion === null && $updraftInstalled) $updraftVersion = $updraftComponents[0]['version'];

$updraftSettingsRaw = get_option('updraftplus', null);
$updraftSettingsPresent = $updraftSettingsRaw !== null;
$updraftSettings = is_array($updraftSettingsRaw) ? $updraftSettingsRaw : array();
$updraftHistoryRaw = get_option('updraft_backup_history', null);
$updraftHistoryPresent = $updraftHistoryRaw !== null;
$updraftHistory = is_array($updraftHistoryRaw) ? $updraftHistoryRaw : array();
$updraftAddonsRaw = get_option('updraftplus-addons_options', null);
$updraftAddonsPresent = $updraftAddonsRaw !== null;
$updraftAddons = is_array($updraftAddonsRaw) ? $updraftAddonsRaw : array();

$updraftServiceRaw = $backupSettingValue($updraftSettings, array('updraft_service', 'updraft_services', 'service'));
$updraftServiceLabels = $backupServiceLabels($updraftServiceRaw);
$updraftGoogleDriveSelected = in_array('googledrive', $updraftServiceLabels, true);
$updraftFolderValue = $backupSettingValue($updraftSettings, array('updraft_gdrive_folder', 'updraft_googledrive_folder', 'updraft_gdrive_folder_id'));
$updraftFolderSet = (is_string($updraftFolderValue) && trim($updraftFolderValue) !== '') || (is_int($updraftFolderValue) && $updraftFolderValue > 0);
$updraftEncryptionValue = $updraftSettings['updraft_encryptionphrase'] ?? null;
$updraftEncryptionConfigured = is_string($updraftEncryptionValue) && trim($updraftEncryptionValue) !== '';
$updraftDriveAuthMaterial = false;
$updraftHasDriveCredential = static function ($value, int $depth = 0) use (&$updraftHasDriveCredential): bool {
    if (!is_array($value) || $depth > 5) return false;
    foreach ($value as $key => $item) {
        $keyLower = strtolower((string) $key);
        $isDriveKey = preg_match('/gdrive|googledrive|google_drive/', $keyLower) === 1;
        $isSecretKey = preg_match('/token|secret|client|auth|credential|refresh/', $keyLower) === 1;
        if ($isDriveKey && $isSecretKey && (is_string($item) || is_int($item)) && trim((string) $item) !== '') return true;
        if ($isDriveKey && is_array($item)) {
            foreach ($item as $subKey => $subValue) {
                $subLower = strtolower((string) $subKey);
                if (preg_match('/token|secret|client|auth|credential|refresh/', $subLower) === 1
                    && (is_string($subValue) || is_int($subValue)) && trim((string) $subValue) !== '') return true;
            }
        }
        if ($updraftHasDriveCredential($item, $depth + 1)) return true;
    }
    return false;
};
$updraftDriveAuthMaterial = $updraftHasDriveCredential($updraftSettings);

$updraftAddonsFlags = array('licence_key_present' => false, 'email_present' => false, 'password_present' => false);
$updraftLicenceStatus = null;
$updraftLicenceExpires = null;
$walkUpdraftAddons = static function ($node, int $depth = 0) use (&$walkUpdraftAddons, &$updraftAddonsFlags, &$updraftLicenceStatus, &$updraftLicenceExpires): void {
    if (!is_array($node) || $depth > 5) return;
    foreach ($node as $key => $value) {
        $keyLower = strtolower((string) $key);
        if (is_array($value)) {
            $walkUpdraftAddons($value, $depth + 1);
            continue;
        }
        if (!is_scalar($value) || trim((string) $value) === '') continue;
        if (str_contains($keyLower, 'licen')) {
            if (preg_match('/expir|valid_until|renew|date|time/', $keyLower) === 1) {
                $parsed = $backupDateUtcOrNull($value);
                if ($parsed !== null) $updraftLicenceExpires = $parsed;
            } elseif (preg_match('/status|state|valid|active/', $keyLower) === 1) {
                $candidate = strtolower(trim((string) $value));
                $allowedStatus = array('active', 'valid', 'expired', 'invalid', 'inactive', 'unlicensed', 'unknown');
                if (in_array($candidate, $allowedStatus, true)) $updraftLicenceStatus = $candidate;
            } else {
                $updraftAddonsFlags['licence_key_present'] = true;
            }
        } elseif (str_contains($keyLower, 'email')) {
            $updraftAddonsFlags['email_present'] = true;
        } elseif (str_contains($keyLower, 'password')) {
            $updraftAddonsFlags['password_present'] = true;
        }
    }
};
$walkUpdraftAddons($updraftAddons);
if ($updraftAddonsPresent) {
    foreach ($updraftAddons as $key => $value) {
        $keyLower = strtolower((string) $key);
        if ($updraftLicenceStatus === null
            && (str_contains($keyLower, 'status') || str_contains($keyLower, 'state'))
            && is_string($value)) {
            $candidate = strtolower(trim($value));
            $allowedStatus = array('active', 'valid', 'expired', 'invalid', 'inactive', 'unlicensed', 'unknown');
            if (in_array($candidate, $allowedStatus, true)) $updraftLicenceStatus = $candidate;
        }
        if ($updraftLicenceExpires === null
            && (str_contains($keyLower, 'expir') || str_contains($keyLower, 'valid_until') || str_contains($keyLower, 'renew'))
            && is_scalar($value)) {
            $parsed = $backupDateUtcOrNull($value);
            if ($parsed !== null) $updraftLicenceExpires = $parsed;
        }
    }
}

$updraftHistoryEntries = array();
$updraftHistoryMalformed = 0;
foreach ($updraftHistory as $historyKey => $historyEntry) {
    if (!is_array($historyEntry)) {
        $updraftHistoryMalformed++;
        continue;
    }
    $timestamp = null;
    if (is_int($historyKey) || (is_string($historyKey) && preg_match('/^[0-9]{9,12}$/D', $historyKey) === 1)) {
        $timestamp = (int) $historyKey;
    } elseif (isset($historyEntry['backup_time']) && (is_int($historyEntry['backup_time']) || (is_string($historyEntry['backup_time']) && preg_match('/^[0-9]{9,12}$/D', $historyEntry['backup_time']) === 1))) {
        $timestamp = (int) $historyEntry['backup_time'];
    } elseif (isset($historyEntry['time']) && (is_int($historyEntry['time']) || (is_string($historyEntry['time']) && preg_match('/^[0-9]{9,12}$/D', $historyEntry['time']) === 1))) {
        $timestamp = (int) $historyEntry['time'];
    }
    if ($timestamp === null || $timestamp < 946684800 || $timestamp > 4102444800) {
        $updraftHistoryMalformed++;
        continue;
    }
    $updraftHistoryEntries[$timestamp] = $historyEntry;
}
krsort($updraftHistoryEntries);
$updraftHistoryCount = count($updraftHistoryEntries);
$updraftLatestTimestamp = $updraftHistoryCount > 0 ? (int) array_key_first($updraftHistoryEntries) : null;
$updraftLatestEntry = $updraftLatestTimestamp !== null ? $updraftHistoryEntries[$updraftLatestTimestamp] : null;
$updraftLatestStatus = null;
$updraftLatestHasDatabase = null;
$updraftLatestHasFiles = null;
$updraftLatestServices = array();
$updraftLatestDbBytes = null;
$updraftLatestFilesBytes = null;
$updraftRemoteServiceBackupCount = 0;
foreach ($updraftHistoryEntries as $timestamp => $entry) {
    $services = $backupServiceLabels($entry['service'] ?? null);
    if (in_array('googledrive', $services, true)) $updraftRemoteServiceBackupCount++;
    if ($timestamp !== $updraftLatestTimestamp) continue;
    $rawStatus = $entry['status'] ?? null;
    if (is_string($rawStatus)) {
        $statusLower = strtolower(trim($rawStatus));
        $statusMap = array(
            'finished' => 'finished', 'complete' => 'finished', 'completed' => 'finished',
            'in_progress' => 'in_progress', 'in progress' => 'in_progress',
            'failed' => 'failed', 'error' => 'failed', 'unknown' => 'unknown',
        );
        $updraftLatestStatus = $statusMap[$statusLower] ?? 'other';
    }
    if (array_key_exists('db', $entry)) $updraftLatestHasDatabase = !empty($entry['db']);
    elseif (array_key_exists('database', $entry)) $updraftLatestHasDatabase = !empty($entry['database']);
    if (array_key_exists('files', $entry)) $updraftLatestHasFiles = !empty($entry['files']);
    elseif (array_key_exists('plugins', $entry) || array_key_exists('themes', $entry) || array_key_exists('uploads', $entry)) {
        $updraftLatestHasFiles = !empty($entry['plugins']) || !empty($entry['themes']) || !empty($entry['uploads']);
    }
    $updraftLatestServices = $services;
    $updraftLatestDbBytes = $backupNonNegativeInt($entry['db_size'] ?? $entry['database_size'] ?? null);
    $updraftLatestFilesBytes = $backupNonNegativeInt($entry['files_size'] ?? null);
}

$updraftCoverage = array(
    'core' => array_key_exists('updraft_include_wpcore', $updraftSettings) ? $backupBoolOrNull($updraftSettings['updraft_include_wpcore']) : null,
    'plugins' => array_key_exists('updraft_include_plugins', $updraftSettings) ? $backupBoolOrNull($updraftSettings['updraft_include_plugins']) : null,
    'themes' => array_key_exists('updraft_include_themes', $updraftSettings) ? $backupBoolOrNull($updraftSettings['updraft_include_themes']) : null,
    'uploads' => array_key_exists('updraft_include_uploads', $updraftSettings) ? $backupBoolOrNull($updraftSettings['updraft_include_uploads']) : null,
    'mu_plugins' => array_key_exists('updraft_include_muplugins', $updraftSettings) ? $backupBoolOrNull($updraftSettings['updraft_include_muplugins']) : null,
    'others' => array_key_exists('updraft_include_others', $updraftSettings) ? $backupBoolOrNull($updraftSettings['updraft_include_others']) : null,
    'wp_config' => array_key_exists('updraft_include_wpconfig', $updraftSettings) ? $backupBoolOrNull($updraftSettings['updraft_include_wpconfig']) : null,
    'additional_directories_count' => $backupCountList($backupSettingValue($updraftSettings, array('updraft_include_more_path', 'updraft_include_more_paths'))),
    'exclude_rule_count' => 0,
    'database_exclusion_setting_detected' => false,
);
$updraftExcludeKeys = array(
    'updraft_include_wpcore_exclude', 'updraft_include_uploads_exclude', 'updraft_include_others_exclude',
    'updraft_include_plugins_exclude', 'updraft_include_themes_exclude', 'updraft_exclude_entity',
    'updraft_exclude_files', 'updraft_exclude_dirs',
);
foreach ($updraftExcludeKeys as $excludeKey) {
    if (array_key_exists($excludeKey, $updraftSettings)) {
        $updraftCoverage['exclude_rule_count'] += $backupCountList($updraftSettings[$excludeKey]);
    }
}
foreach ($updraftSettings as $settingKey => $settingValue) {
    $settingKeyLower = strtolower((string) $settingKey);
    if (preg_match('/exclude.*(table|database|db)|(table|database|db).*exclude/', $settingKeyLower) === 1) {
        if (!empty($settingValue)) $updraftCoverage['database_exclusion_setting_detected'] = true;
    }
}
$updraftSchedule = array(
    'files_frequency' => $backupScheduleLabel($backupSettingValue($updraftSettings, array('updraft_interval', 'interval_files', 'updraft_files_interval'))),
    'database_frequency' => $backupScheduleLabel($backupSettingValue($updraftSettings, array('updraft_interval_database', 'interval_database', 'updraft_database_interval'))),
    'retain_files' => $backupNonNegativeInt($backupSettingValue($updraftSettings, array('updraft_retain', 'retain_files', 'updraft_files_retain'))),
    'retain_database' => $backupNonNegativeInt($backupSettingValue($updraftSettings, array('updraft_retain_db', 'retain_db', 'retain_database'))),
    'incremental' => array_key_exists('updraft_incremental', $updraftSettings) ? $backupBoolOrNull($updraftSettings['updraft_incremental']) : null,
);
$updraftAdditionalOptionPresence = array(
    'last_backup_option_present' => get_option('updraft_last_backup', null) !== null,
    'restore_in_progress_option_present' => get_option('updraftplus_restore_in_progress', null) !== null
        || get_option('updraft_restore_in_progress', null) !== null,
    'backup_in_progress_option_present' => get_option('updraftplus_backup_in_progress', null) !== null
        || get_option('updraft_backup_in_progress', null) !== null,
);
$updraftLatestAgeHours = null;
if ($updraftLatestTimestamp !== null) {
    $age = time() - $updraftLatestTimestamp;
    if (abs($age) <= 315360000) $updraftLatestAgeHours = (int) floor($age / 3600);
}

$backupRecovery = array(
    'read_only' => true,
    'updraftplus' => array(
        'installed' => $updraftInstalled,
        'active' => $updraftActive,
        'version' => $updraftVersion,
        'premium_installed' => $updraftPremiumInstalled,
        'premium_active' => $updraftPremiumActive,
        'component_count' => count($updraftComponents),
        'components' => $updraftComponents,
        'option_presence' => array(
            'main_settings' => $updraftSettingsPresent,
            'backup_history' => $updraftHistoryPresent,
            'addons_options' => $updraftAddonsPresent,
            'last_backup' => $updraftAdditionalOptionPresence['last_backup_option_present'],
            'restore_in_progress' => $updraftAdditionalOptionPresence['restore_in_progress_option_present'],
            'backup_in_progress' => $updraftAdditionalOptionPresence['backup_in_progress_option_present'],
        ),
        'schedule' => $updraftSchedule,
        'coverage' => $updraftCoverage,
        'remote' => array(
            'service_labels' => $updraftServiceLabels,
            'google_drive_selected' => $updraftGoogleDriveSelected,
            'google_drive_folder_set' => $updraftFolderSet,
            'google_drive_auth_material_present' => $updraftDriveAuthMaterial,
            'encryption_configured' => $updraftEncryptionConfigured,
            'remote_inventory_status' => 'not_queried_without_provider_token',
            'account_identity' => 'withheld_by_sanitization',
        ),
        'history' => array(
            'backup_set_count' => $updraftHistoryCount,
            'malformed_entry_count' => $updraftHistoryMalformed,
            'latest_backup_utc' => $updraftLatestTimestamp !== null ? gmdate('Y-m-d H:i:s', $updraftLatestTimestamp) : null,
            'latest_backup_age_hours' => $updraftLatestAgeHours,
            'latest_backup_status' => $updraftLatestStatus,
            'latest_backup_has_database' => $updraftLatestHasDatabase,
            'latest_backup_has_files' => $updraftLatestHasFiles,
            'latest_backup_services' => $updraftLatestServices,
            'latest_backup_db_bytes' => $updraftLatestDbBytes,
            'latest_backup_files_bytes' => $updraftLatestFilesBytes,
            'remote_service_backup_count' => $updraftRemoteServiceBackupCount,
        ),
        'licence' => array(
            'addons_option_present' => $updraftAddonsPresent,
            'licence_key_present' => $updraftAddonsFlags['licence_key_present'],
            'email_present' => $updraftAddonsFlags['email_present'],
            'password_present' => $updraftAddonsFlags['password_present'],
            'status' => $updraftLicenceStatus,
            'expires_utc' => $updraftLicenceExpires,
        ),
    ),
);

$teacherAvailabilityIntegrity = (static function () use ($wpdb, $p): array {
    $base = array(
        'read_only' => true,
        'read_status' => array('rules' => 'read_failed', 'profiles' => 'read_failed', 'instrument_states' => 'read_failed'),
        'rules_total' => null,
        'rules_by_status' => null,
        'rules_by_state' => null,
        'profiles_by_status' => null,
        'instrument_states_total' => null,
        'instrument_states_by_status' => null,
        'active_rules' => null,
        'active_rules_without_instrument' => null,
        'active_editor_loadable_rules' => null,
        'active_skipped_by_editor_rules' => null,
        'active_end_not_after_start_rules' => null,
        'active_unaligned_rules' => null,
        'active_weekday_invalid_rules' => null,
        'active_timezone_mismatch_rules' => null,
        'active_invalid_timezone_rules' => null,
        'active_rules_without_profile' => null,
        'active_overlap_pairs' => null,
        'active_adjacent_pairs' => null,
        'active_teacher_instrument_scopes' => null,
        'active_teachers' => null,
        'active_teachers_with_only_skipped_rules' => null,
        'inactive_editor_skipped_rules' => null,
    );
    $rulesRead = false;
    $wpdb->last_error = '';
    $rules = $wpdb->get_results("SELECT teacher_id,instrument_id,weekday,local_start_time,local_end_time,state,timezone,status FROM {$p}teacher_availability_rules ORDER BY teacher_id,instrument_id,weekday,local_start_time,id", ARRAY_A);
    if ($wpdb->last_error === '' && is_array($rules)) $rulesRead = true;
    $profilesRead = false;
    $profiles = array();
    $wpdb->last_error = '';
    $profileRows = $wpdb->get_results("SELECT teacher_id,timezone,status FROM {$p}teacher_availability_profiles", ARRAY_A);
    if ($wpdb->last_error === '' && is_array($profileRows)) {
        $profilesRead = true;
        foreach ($profileRows as $row) $profiles[(int) ($row['teacher_id'] ?? 0)] = array('timezone' => (string) ($row['timezone'] ?? ''), 'status' => (string) ($row['status'] ?? ''));
    }
    $statesRead = false;
    $wpdb->last_error = '';
    $stateRows = $wpdb->get_results("SELECT status FROM {$p}teacher_availability_instrument_states", ARRAY_A);
    if ($wpdb->last_error === '' && is_array($stateRows)) $statesRead = true;
    $out = $base;
    $out['read_status'] = array(
        'rules' => $rulesRead ? 'ok' : 'read_failed',
        'profiles' => $profilesRead ? 'ok' : 'read_failed',
        'instrument_states' => $statesRead ? 'ok' : 'read_failed',
    );
    $minuteOf = static function (string $value, bool $endOfDay = false): ?int {
        $value = trim($value);
        if ($value === '24:00' || $value === '24:00:00') return $endOfDay ? 1440 : null;
        if (preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D', $value) !== 1) return null;
        return ((int) substr($value, 0, 2)) * 60 + ((int) substr($value, 3, 2));
    };
    $validTimezone = static function (string $timezone): bool {
        if ($timezone === '') return false;
        try { new DateTimeZone($timezone); return true; } catch (Throwable $error) { return false; }
    };
    if ($rulesRead) {
        $out['rules_total'] = count($rules);
        $byStatus = array(); $byState = array();
        $activeRules = 0; $activeLoadable = 0; $activeSkipped = 0; $activeEndNotAfter = 0;
        $activeUnaligned = 0; $activeWeekdayInvalid = 0; $activeTimezoneMismatch = 0; $activeInvalidTimezone = 0; $activeNoProfile = 0;
        $activeNoInstrument = 0; $activeOverlapPairs = 0; $activeAdjacentPairs = 0; $inactiveSkipped = 0;
        $activeScopes = array(); $activeTeachers = array(); $teacherLoadable = array();
        $scoped = array();
        $ruleStatusAllowlist = array('active','inactive');
        $ruleStateAllowlist = array('preferred','requestable','blocked');
        foreach ($rules as $row) {
            $status = (string) ($row['status'] ?? '');
            $state = (string) ($row['state'] ?? '');
            $statusKey = in_array($status, $ruleStatusAllowlist, true) ? $status : 'other';
            $stateKey = in_array($state, $ruleStateAllowlist, true) ? $state : 'other';
            $byStatus[$statusKey] = ($byStatus[$statusKey] ?? 0) + 1;
            $byState[$stateKey] = ($byState[$stateKey] ?? 0) + 1;
            $weekday = (int) ($row['weekday'] ?? 0);
            $start = $minuteOf((string) ($row['local_start_time'] ?? ''), false);
            $end = $minuteOf((string) ($row['local_end_time'] ?? ''), true);
            $weekdayValid = $weekday >= 1 && $weekday <= 7;
            $shapeValid = $weekdayValid && $start !== null && $end !== null && $end > $start;
            if ($status !== 'active') {
                if (!$shapeValid) $inactiveSkipped++;
                continue;
            }
            $activeRules++;
            $teacher = (int) ($row['teacher_id'] ?? 0);
            $instrument = (int) ($row['instrument_id'] ?? 0);
            $activeTeachers[$teacher] = true;
            $activeScopes[$teacher . '|' . $instrument] = true;
            if ($instrument < 1) $activeNoInstrument++;
            if (!$weekdayValid) $activeWeekdayInvalid++;
            if ($start !== null && $end !== null && $end <= $start) $activeEndNotAfter++;
            if ($start !== null && $end !== null && ($start % 15 !== 0 || $end % 15 !== 0)) $activeUnaligned++;
            $timezone = trim((string) ($row['timezone'] ?? ''));
            if (!$validTimezone($timezone)) $activeInvalidTimezone++;
            if ($profilesRead) {
                if (!isset($profiles[$teacher])) $activeNoProfile++;
                elseif (trim((string) ($profiles[$teacher]['timezone'] ?? '')) !== $timezone) $activeTimezoneMismatch++;
            }
            if ($shapeValid) {
                $activeLoadable++;
                $teacherLoadable[$teacher] = true;
                $scoped[$teacher . '|' . $instrument . '|' . $weekday][] = array('start' => (int) $start, 'end' => (int) $end);
            } else {
                $activeSkipped++;
            }
        }
        foreach ($scoped as $intervals) {
            $count = count($intervals);
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $a = $intervals[$i]; $b = $intervals[$j];
                    if (max($a['start'], $b['start']) < min($a['end'], $b['end'])) $activeOverlapPairs++;
                    if ($a['end'] === $b['start'] || $b['end'] === $a['start']) $activeAdjacentPairs++;
                }
            }
        }
        $onlySkipped = 0;
        foreach (array_keys($activeTeachers) as $teacher) if (!isset($teacherLoadable[$teacher])) $onlySkipped++;
        ksort($byStatus); ksort($byState);
        $out['rules_by_status'] = $byStatus;
        $out['rules_by_state'] = $byState;
        $out['active_rules'] = $activeRules;
        $out['active_rules_without_instrument'] = $activeNoInstrument;
        $out['active_editor_loadable_rules'] = $activeLoadable;
        $out['active_skipped_by_editor_rules'] = $activeSkipped;
        $out['active_end_not_after_start_rules'] = $activeEndNotAfter;
        $out['active_unaligned_rules'] = $activeUnaligned;
        $out['active_weekday_invalid_rules'] = $activeWeekdayInvalid;
        $out['active_invalid_timezone_rules'] = $activeInvalidTimezone;
        if ($profilesRead) {
            $out['active_timezone_mismatch_rules'] = $activeTimezoneMismatch;
            $out['active_rules_without_profile'] = $activeNoProfile;
        }
        $out['active_overlap_pairs'] = $activeOverlapPairs;
        $out['active_adjacent_pairs'] = $activeAdjacentPairs;
        $out['active_teacher_instrument_scopes'] = count($activeScopes);
        $out['active_teachers'] = count($activeTeachers);
        $out['active_teachers_with_only_skipped_rules'] = $onlySkipped;
        $out['inactive_editor_skipped_rules'] = $inactiveSkipped;
    }
    if ($profilesRead) {
        $profileStatusCounts = array();
        foreach ($profiles as $profile) {
            $key = in_array((string) ($profile['status'] ?? ''), array('active','inactive','archived'), true) ? (string) $profile['status'] : 'other';
            $profileStatusCounts[$key] = ($profileStatusCounts[$key] ?? 0) + 1;
        }
        ksort($profileStatusCounts);
        $out['profiles_by_status'] = $profileStatusCounts;
    }
    if ($statesRead) {
        $stateStatusCounts = array();
        foreach ($stateRows as $row) {
            $key = in_array((string) ($row['status'] ?? ''), array('configured','inactive'), true) ? (string) $row['status'] : 'other';
            $stateStatusCounts[$key] = ($stateStatusCounts[$key] ?? 0) + 1;
        }
        ksort($stateStatusCounts);
        $out['instrument_states_total'] = count($stateRows);
        $out['instrument_states_by_status'] = $stateStatusCounts;
    }
    return $out;
})();

$attendanceReviewPresentation = (static function () use ($wpdb): array {
    $base = array(
        'read_only' => true,
        'read_status' => 'unavailable',
        'service_loaded' => false,
        'support_controller_available' => false,
        'support_shortcut_evaluation' => 'requires_authenticated_administrator',
        'support_html_present_count' => null,
        'timezone' => null,
        'queue_count' => null,
        'identity_reliable_count' => null,
        'identity_unreliable_count' => null,
        'identity_issue_counts' => null,
        'category_counts' => null,
        'class_type_counts' => null,
        'teacher_presence_status_counts' => null,
        'student_presence_status_counts' => null,
        'rule_summary_status_counts' => null,
        'absence_request_claims_count' => null,
        'cases' => null,
    );
    $class = 'Delnavazan\\Platform\\Core\\Application\\CanonicalAttendanceReviewQueueReadService';
    if (!class_exists($class)) return $base;
    $base['service_loaded'] = true;
    $base['support_controller_available'] = class_exists('Delnavazan\\Platform\\Admin\\Controller\\SupportViewController');
    $previousUserId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
    if (function_exists('wp_set_current_user')) wp_set_current_user(0);
    try {
        $service = new $class(null, null);
        $items = $service->queue(array(), 250, '');
        $queueReadStatus = method_exists($service, 'lastReadStatus') ? (string) $service->lastReadStatus() : 'unavailable';
        $issueCounts = array(); $categoryCounts = array(); $classTypeCounts = array();
        $teacherPresenceCounts = array(); $studentPresenceCounts = array(); $ruleStatusCounts = array();
        $reliable = 0; $absenceClaims = 0; $supportHtmlCount = 0; $cases = array();
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $identity = is_array($item['identity'] ?? null) ? $item['identity'] : array();
            $isReliable = !empty($identity['reliable']);
            if ($isReliable) $reliable++;
            foreach ((array) ($identity['issues'] ?? array()) as $issue) {
                $key = (string) $issue;
                if ($key !== '') $issueCounts[$key] = ($issueCounts[$key] ?? 0) + 1;
            }
            $category = (string) ($item['category'] ?? '');
            if ($category !== '') $categoryCounts[$category] = ($categoryCounts[$category] ?? 0) + 1;
            $classType = (string) ($item['class_type'] ?? '');
            if ($classType !== '') $classTypeCounts[$classType] = ($classTypeCounts[$classType] ?? 0) + 1;
            $teacherPresence = (string) ($item['teacher_presence']['status'] ?? '');
            if ($teacherPresence !== '') $teacherPresenceCounts[$teacherPresence] = ($teacherPresenceCounts[$teacherPresence] ?? 0) + 1;
            $studentPresence = (string) ($item['student_presence']['status'] ?? '');
            if ($studentPresence !== '') $studentPresenceCounts[$studentPresence] = ($studentPresenceCounts[$studentPresence] ?? 0) + 1;
            $ruleStatus = (string) ($item['rule_summary']['status'] ?? '');
            if ($ruleStatus !== '') $ruleStatusCounts[$ruleStatus] = ($ruleStatusCounts[$ruleStatus] ?? 0) + 1;
            $absenceCount = is_array($item['absence_requests'] ?? null) ? count($item['absence_requests']) : 0;
            $absenceClaims += $absenceCount;
            $supportHtmlPresent = (string) ($item['student']['support_html'] ?? '') !== '' || (string) ($item['teacher']['support_html'] ?? '') !== '';
            if ($supportHtmlPresent) $supportHtmlCount++;
            $technical = is_array($item['technical'] ?? null) ? $item['technical'] : array();
            $cases[] = array(
                'case_id' => (int) ($item['case_id'] ?? 0),
                'state' => (string) ($item['state'] ?? ''),
                'identity_reliable' => $isReliable,
                'identity_status' => (string) ($identity['status'] ?? ''),
                'identity_issues' => array_values(array_map('strval', (array) ($identity['issues'] ?? array()))),
                'class_type' => $classType,
                'category' => $category,
                'categories' => array_values(array_map('strval', (array) ($item['categories'] ?? array()))),
                'teacher_presence_status' => $teacherPresence,
                'student_presence_status' => $studentPresence,
                'rule_status' => $ruleStatus,
                'scheduled_time_available' => ($item['scheduled_date_time'] ?? null) !== null,
                'absence_request_count' => $absenceCount,
                'claim_count' => is_array($item['claims'] ?? null) ? count($item['claims']) : 0,
                'support_html_present' => $supportHtmlPresent,
                'technical_details_present' => (int) ($technical['lesson_id'] ?? 0) > 0 && (int) ($technical['schedule_version_id'] ?? 0) > 0,
            );
        }
        foreach (array(&$issueCounts, &$categoryCounts, &$classTypeCounts, &$teacherPresenceCounts, &$studentPresenceCounts, &$ruleStatusCounts) as &$counts) ksort($counts);
        unset($counts);
        $base['read_status'] = in_array($queueReadStatus, array('ok', 'degraded'), true) ? $queueReadStatus : ($queueReadStatus === 'unavailable' ? 'unavailable' : 'read_failed');
        $base['timezone'] = (string) $service->timezone();
        $base['queue_count'] = count($items);
        $base['identity_reliable_count'] = $reliable;
        $base['identity_unreliable_count'] = max(0, count($items) - $reliable);
        $base['identity_issue_counts'] = $issueCounts;
        $base['category_counts'] = $categoryCounts;
        $base['class_type_counts'] = $classTypeCounts;
        $base['teacher_presence_status_counts'] = $teacherPresenceCounts;
        $base['student_presence_status_counts'] = $studentPresenceCounts;
        $base['rule_summary_status_counts'] = $ruleStatusCounts;
        $base['absence_request_claims_count'] = $absenceClaims;
        $base['support_html_present_count'] = $supportHtmlCount;
        $base['cases'] = $cases;
    } catch (Throwable $error) {
        $base['read_status'] = 'read_failed';
    }
    if (function_exists('wp_set_current_user') && $previousUserId > 0) wp_set_current_user($previousUserId);
    $wpdb->last_error = '';
    return $base;
})();

$emergencyContinuity = (static function () use ($wpdb, $p, $diagnosticPluginDir, $readOperationalCount, $readOperationalRows, $readOperationalRow, $operationalSafeCode, $operationalSafeCodeOrNull, $operationalSafeRef, $operationalSafeInt, $operationalSafeUtc, $operationalSafeTimezone, $operationalSafeText, $operationalSafeCurrency, $notificationOperational, $financialOperational, $backupRecovery, $operationalVerification, $attendanceActorOperational): array {
    $now = gmdate('Y-m-d H:i:s');
    $end30 = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
    $policyClass = 'Delnavazan\\Platform\\Core\\Application\\EmergencySuspensionPolicy';
    $policyAvailable = class_exists($policyClass);
    $optionName = 'dzn_bcp_001_suspension';
    $optionReadStatus = 'ok';
    $rawOption = null;
    $optionPresent = false;
    try {
        if (function_exists('get_option')) {
            $rawOption = get_option($optionName, null);
            $optionPresent = $rawOption !== null;
        } else {
            $optionReadStatus = 'unavailable_get_option';
        }
    } catch (\Throwable $error) {
        $optionReadStatus = 'read_failed';
    }
    $state = null;
    $corrupt = null;
    if ($optionReadStatus === 'ok' && $policyAvailable) {
        $state = $policyClass::normaliseState($rawOption);
        $corrupt = $policyClass::isCorrupt($state);
    } elseif ($optionReadStatus === 'ok') {
        $optionReadStatus = 'unavailable_policy_class';
    }
    $activeSuspension = ($state !== null && $corrupt !== true) ? $policyClass::activeSuspension($state) : null;
    $active = $state !== null ? ($activeSuspension !== null || $corrupt === true) : null;
    $deadlinesDeferred = $state !== null ? $policyClass::deadlinesDeferred($state, $now) : null;
    $notificationsPaused = $state !== null ? $policyClass::notificationsPaused($state, $now) : null;
    $latestGraceUntil = $state !== null ? $policyClass::latestGraceUntil($state) : null;
    $actorIdentity = static function ($value) use ($operationalSafeInt, $operationalSafeCode): ?array {
        $userId = $operationalSafeInt($value);
        if ($userId === null || $userId < 1) return null;
        $user = function_exists('get_userdata') ? get_userdata($userId) : false;
        $roles = array();
        if (is_object($user)) {
            $rawRoles = isset($user->roles) && is_array($user->roles) ? $user->roles : array();
            foreach ($rawRoles as $role) {
                $code = $operationalSafeCode($role, 32);
                if ($code !== null) $roles[] = $code;
            }
            $roles = array_values(array_unique($roles));
            sort($roles);
        }
        $canManage = null;
        if (is_object($user) && function_exists('user_can')) {
            try { $canManage = (bool) user_can($user, 'manage_options'); }
            catch (\Throwable $error) { $canManage = null; }
        }
        return array(
            'user_id' => $userId,
            'user_exists' => is_object($user),
            'roles' => $roles,
            'can_manage_options' => $canManage,
        );
    };
    $mapNote = static function ($value) use ($operationalSafeText): array {
        if (!is_scalar($value) && $value !== null) return array('present' => false, 'length_bytes' => 0, 'safe_text' => null, 'digest' => null);
        $text = trim((string) ($value ?? ''));
        if ($text === '') return array('present' => false, 'length_bytes' => 0, 'safe_text' => null, 'digest' => null);
        return array(
            'present' => true,
            'length_bytes' => strlen($text),
            'safe_text' => $operationalSafeText($text, 190),
            'digest' => hash('sha256', $text),
        );
    };
    $mapExemptions = static function ($rawExemptions) use ($actorIdentity, $mapNote, $operationalSafeInt, $operationalSafeUtc): array {
        $out = array();
        if (!is_array($rawExemptions)) return $out;
        foreach ($rawExemptions as $key => $exemption) {
            if (!is_array($exemption)) continue;
            $teacherId = $operationalSafeInt($exemption['teacher_id'] ?? (is_numeric($key) ? $key : null));
            if ($teacherId === null || $teacherId < 1) continue;
            $out[] = array(
                'teacher_id' => $teacherId,
                'authorised_by' => $operationalSafeInt($exemption['authorised_by'] ?? null),
                'authorised_by_actor' => $actorIdentity($exemption['authorised_by'] ?? null),
                'authorised_at_utc' => $operationalSafeUtc($exemption['authorised_at_utc'] ?? null),
                'note' => $mapNote($exemption['note'] ?? null),
                'admin_path' => 'admin.php?page=dzn-teachers-menu&id=' . $teacherId,
            );
        }
        return $out;
    };
    $mapSuspension = static function (array $row) use ($actorIdentity, $mapExemptions, $mapNote, $operationalSafeRef, $operationalSafeInt, $operationalSafeUtc): array {
        $exemptions = $mapExemptions($row['exemptions'] ?? array());
        return array(
            'id' => $operationalSafeRef($row['id'] ?? null, 64),
            'started_at_utc' => $operationalSafeUtc($row['started_at_utc'] ?? null),
            'started_by' => $operationalSafeInt($row['started_by'] ?? null),
            'started_by_actor' => $actorIdentity($row['started_by'] ?? null),
            'start_note' => $mapNote($row['start_note'] ?? null),
            'reopened_at_utc' => $operationalSafeUtc($row['reopened_at_utc'] ?? null),
            'reopened_by' => $operationalSafeInt($row['reopened_by'] ?? null),
            'reopened_by_actor' => $actorIdentity($row['reopened_by'] ?? null),
            'reopen_note' => $mapNote($row['reopen_note'] ?? null),
            'grace_days' => $operationalSafeInt($row['grace_days'] ?? null),
            'grace_until_utc' => $operationalSafeUtc($row['grace_until_utc'] ?? null),
            'exemption_count' => count($exemptions),
            'exemptions' => $exemptions,
        );
    };
    $history = null;
    $historyTruncated = null;
    if ($state !== null) {
        $rows = $state['suspensions'];
        $historyTruncated = count($rows) > 20;
        if ($historyTruncated) $rows = array_slice($rows, -20);
        $history = array();
        foreach ($rows as $row) if (is_array($row)) $history[] = $mapSuspension($row);
    }
    $activeMapped = null;
    if ($activeSuspension !== null) $activeMapped = $mapSuspension($activeSuspension);
    $mapAuditDetail = static function ($raw) use ($operationalSafeRef, $operationalSafeInt, $operationalSafeUtc, $mapNote): ?array {
        if (!is_string($raw) || trim($raw) === '') return null;
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return array('parse_status' => 'unparseable', 'keys_withheld' => true);
        $out = array();
        $scalarOrNull = static fn($value) => is_scalar($value) ? $value : null;
        if (isset($decoded['suspension_id'])) $out['suspension_id'] = $operationalSafeRef($scalarOrNull($decoded['suspension_id']), 64);
        foreach (array('started_at_utc', 'reopened_at_utc', 'authorised_at_utc', 'grace_until_utc') as $key) {
            if (array_key_exists($key, $decoded)) $out[$key] = $operationalSafeUtc($scalarOrNull($decoded[$key]));
        }
        if (array_key_exists('teacher_id', $decoded)) $out['teacher_id'] = $operationalSafeInt($scalarOrNull($decoded['teacher_id']));
        if (array_key_exists('grace_days', $decoded)) $out['grace_days'] = $operationalSafeInt($scalarOrNull($decoded['grace_days']));
        if (array_key_exists('note', $decoded)) $out['note'] = $mapNote($decoded['note']);
        return $out;
    };
    [$auditCountRows, $auditCountsOk] = $readOperationalRows(
        "SELECT event_type,COUNT(*) total,MAX(occurred_at) newest_utc FROM {$p}platform_audit_events WHERE aggregate_type='bcp_suspension' GROUP BY event_type ORDER BY event_type"
    );
    $auditEventCounts = null;
    if ($auditCountsOk) {
        $auditEventCounts = array();
        foreach ($auditCountRows as $row) {
            if (!is_array($row)) continue;
            $eventType = (string) ($row['event_type'] ?? '');
            $auditEventCounts[] = array(
                'event_type' => str_starts_with($eventType, 'bcp_suspension.') ? ($operationalSafeCode($eventType, 64) ?? 'other') : 'other',
                'total' => (int) ($row['total'] ?? 0),
                'newest_utc' => $operationalSafeUtc($row['newest_utc'] ?? null),
            );
        }
    }
    [$auditEventRowsRaw, $auditEventsOk] = $readOperationalRows(
        "SELECT id,aggregate_id,event_type,actor_type,actor_id,reason_code,safe_detail,occurred_at FROM {$p}platform_audit_events WHERE aggregate_type='bcp_suspension' ORDER BY id DESC LIMIT 51"
    );
    $auditEvents = null;
    $auditEventsTruncated = null;
    if ($auditEventsOk) {
        $auditEventsTruncated = count($auditEventRowsRaw) > 50;
        $auditEvents = array();
        foreach (array_slice($auditEventRowsRaw, 0, 50) as $row) {
            if (!is_array($row)) continue;
            $eventType = (string) ($row['event_type'] ?? '');
            $auditEvents[] = array(
                'id' => $operationalSafeInt($row['id'] ?? null),
                'event_type' => str_starts_with($eventType, 'bcp_suspension.') ? ($operationalSafeCode($eventType, 64) ?? 'other') : 'other',
                'actor_type' => $operationalSafeCode($row['actor_type'] ?? null),
                'actor_id' => $operationalSafeInt($row['actor_id'] ?? null),
                'reason_code' => $operationalSafeCode($row['reason_code'] ?? null),
                'occurred_at' => $operationalSafeUtc($row['occurred_at'] ?? null),
                'detail' => $mapAuditDetail($row['safe_detail'] ?? null),
            );
        }
    }
    $classifyOccurrence = static function ($teacherIdValue, $startsValue, $endsValue) use ($state, $policyAvailable, $policyClass): array {
        $base = array('protected' => null, 'classification' => 'unknown', 'in_suspension_interval' => null, 'teacher_exempt' => null);
        if (!$policyAvailable || $state === null) return $base;
        $teacherId = is_numeric($teacherIdValue) ? (int) $teacherIdValue : 0;
        $starts = trim((string) ($startsValue ?? ''));
        $ends = trim((string) ($endsValue ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $starts) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $ends) !== 1 || $ends <= $starts) return $base;
        if ($policyClass::isCorrupt($state)) {
            return array('protected' => true, 'classification' => 'protected_fail_closed', 'in_suspension_interval' => true, 'teacher_exempt' => false);
        }
        $protected = $policyClass::occurrenceSuspended($state, $teacherId, $starts, $ends);
        $intersects = false;
        foreach ($state['suspensions'] as $suspension) {
            if ($ends <= (string) $suspension['started_at_utc']) continue;
            if ($suspension['reopened_at_utc'] !== null && $starts >= (string) $suspension['reopened_at_utc']) continue;
            $intersects = true;
            break;
        }
        return array(
            'protected' => $protected,
            'classification' => $protected ? 'protected' : ($intersects ? 'teacher_exempt' : 'outside_suspension'),
            'in_suspension_interval' => $intersects,
            'teacher_exempt' => $intersects && !$protected,
        );
    };
    $summariseOccurrences = static function (array $items, bool $truncated, bool $readOk): array {
        if (!$readOk) {
            return array('read_status' => 'read_failed', 'total' => null, 'truncated' => null, 'counts_complete' => false, 'counts' => null, 'items' => null);
        }
        $counts = array('protected' => 0, 'teacher_exempt' => 0, 'outside_suspension' => 0, 'protected_fail_closed' => 0, 'unknown' => 0);
        foreach ($items as $item) {
            $key = (string) ($item['classification'] ?? 'unknown');
            if (!isset($counts[$key])) $key = 'unknown';
            $counts[$key]++;
        }
        return array(
            'read_status' => 'ok',
            'total' => $truncated ? null : count($items),
            'truncated' => $truncated,
            'counts_complete' => !$truncated,
            'counts' => $counts,
            'items' => $items,
        );
    };
    $canonicalItems = array();
    [$canonicalRaw, $canonicalOk] = $readOperationalRows(
        "SELECT l.id lesson_id,l.reference_code lesson_reference,l.teacher_id,l.student_id,l.course_id,l.lesson_type,l.canonical_sequence,"
        . " t.reference_code teacher_reference,s.reference_code student_reference,c.reference_code course_reference,"
        . " v.starts_at_utc,v.ends_at_utc,v.schedule_timezone"
        . " FROM {$p}lessons l"
        . " INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL"
        . " LEFT JOIN {$p}teachers t ON t.id=l.teacher_id"
        . " LEFT JOIN {$p}students s ON s.id=l.student_id"
        . " LEFT JOIN {$p}courses c ON c.id=l.course_id"
        . " WHERE l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL AND l.lifecycle_state='authorised'"
        . " AND v.ends_at_utc>%s AND v.starts_at_utc<%s ORDER BY v.starts_at_utc ASC,l.id ASC LIMIT 501",
        array($now, $end30)
    );
    $canonicalTruncated = $canonicalOk && count($canonicalRaw) > 500;
    foreach (array_slice($canonicalRaw, 0, 500) as $row) {
        if (!is_array($row)) continue;
        $lessonId = (int) ($row['lesson_id'] ?? 0);
        $item = array(
            'lesson_id' => $lessonId,
            'lesson_reference' => $operationalSafeRef($row['lesson_reference'] ?? null),
            'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
            'teacher_reference' => $operationalSafeRef($row['teacher_reference'] ?? null),
            'student_id' => $operationalSafeInt($row['student_id'] ?? null),
            'student_reference' => $operationalSafeRef($row['student_reference'] ?? null),
            'course_id' => $operationalSafeInt($row['course_id'] ?? null),
            'course_reference' => $operationalSafeRef($row['course_reference'] ?? null),
            'lesson_type' => $operationalSafeCode($row['lesson_type'] ?? null),
            'canonical_sequence' => $operationalSafeInt($row['canonical_sequence'] ?? null),
            'starts_at_utc' => $operationalSafeUtc($row['starts_at_utc'] ?? null),
            'ends_at_utc' => $operationalSafeUtc($row['ends_at_utc'] ?? null),
            'schedule_timezone' => $operationalSafeTimezone($row['schedule_timezone'] ?? null),
            'admin_path' => 'admin.php?page=dzn-lesson&id=' . $lessonId,
        );
        $canonicalItems[] = $item + $classifyOccurrence($row['teacher_id'] ?? null, $row['starts_at_utc'] ?? null, $row['ends_at_utc'] ?? null);
    }
    $legacyItems = array();
    [$legacyRaw, $legacyOk] = $readOperationalRows(
        "SELECT l.id lesson_id,l.reference_code lesson_reference,l.teacher_id,l.student_id,l.course_id,l.lesson_type,"
        . " t.reference_code teacher_reference,s.reference_code student_reference,c.reference_code course_reference,"
        . " v.starts_at_utc,v.ends_at_utc,v.schedule_timezone"
        . " FROM {$p}lessons l"
        . " INNER JOIN {$p}lesson_schedule_versions v ON v.id=l.current_schedule_version_id AND v.lesson_id=l.id AND v.superseded_at IS NULL"
        . " LEFT JOIN {$p}teachers t ON t.id=l.teacher_id"
        . " LEFT JOIN {$p}students s ON s.id=l.student_id"
        . " LEFT JOIN {$p}courses c ON c.id=l.course_id"
        . " WHERE l.record_model='legacy_phase1' AND l.status='scheduled' AND l.archived_at IS NULL"
        . " AND v.ends_at_utc>%s AND v.starts_at_utc<%s ORDER BY v.starts_at_utc ASC,l.id ASC LIMIT 501",
        array($now, $end30)
    );
    $legacyTruncated = $legacyOk && count($legacyRaw) > 500;
    foreach (array_slice($legacyRaw, 0, 500) as $row) {
        if (!is_array($row)) continue;
        $lessonId = (int) ($row['lesson_id'] ?? 0);
        $item = array(
            'lesson_id' => $lessonId,
            'lesson_reference' => $operationalSafeRef($row['lesson_reference'] ?? null),
            'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
            'teacher_reference' => $operationalSafeRef($row['teacher_reference'] ?? null),
            'student_id' => $operationalSafeInt($row['student_id'] ?? null),
            'student_reference' => $operationalSafeRef($row['student_reference'] ?? null),
            'course_id' => $operationalSafeInt($row['course_id'] ?? null),
            'course_reference' => $operationalSafeRef($row['course_reference'] ?? null),
            'lesson_type' => $operationalSafeCode($row['lesson_type'] ?? null),
            'record_model' => 'legacy_phase1',
            'starts_at_utc' => $operationalSafeUtc($row['starts_at_utc'] ?? null),
            'ends_at_utc' => $operationalSafeUtc($row['ends_at_utc'] ?? null),
            'schedule_timezone' => $operationalSafeTimezone($row['schedule_timezone'] ?? null),
            'admin_path' => 'admin.php?page=dzn-lesson&id=' . $lessonId,
        );
        $legacyItems[] = $item + $classifyOccurrence($row['teacher_id'] ?? null, $row['starts_at_utc'] ?? null, $row['ends_at_utc'] ?? null);
    }
    $introItems = array();
    $activeIntroIn = "'confirmed','awaiting_payment','pending_projection','awaiting_conference','retryable'";
    [$introRaw, $introOk] = $readOperationalRows(
        "SELECT c.id confirmation_id,c.booking_request_id,br.reference_code request_reference,c.teacher_id,t.reference_code teacher_reference,"
        . " br.student_id,s.reference_code student_reference,c.state,c.starts_at_utc,c.ends_at_utc,c.schedule_timezone"
        . " FROM {$p}booking_request_confirmations c"
        . " INNER JOIN {$p}booking_requests br ON br.id=c.booking_request_id"
        . " LEFT JOIN {$p}teachers t ON t.id=c.teacher_id"
        . " LEFT JOIN {$p}students s ON s.id=br.student_id"
        . " WHERE c.state IN ({$activeIntroIn}) AND br.privacy_erased_at IS NULL"
        . " AND c.ends_at_utc>%s AND c.starts_at_utc<%s ORDER BY c.starts_at_utc ASC,c.id ASC LIMIT 501",
        array($now, $end30)
    );
    $introTruncated = $introOk && count($introRaw) > 500;
    foreach (array_slice($introRaw, 0, 500) as $row) {
        if (!is_array($row)) continue;
        $confirmationId = (int) ($row['confirmation_id'] ?? 0);
        $bookingRequestId = (int) ($row['booking_request_id'] ?? 0);
        $item = array(
            'confirmation_id' => $confirmationId,
            'booking_request_id' => $bookingRequestId,
            'request_reference' => $operationalSafeRef($row['request_reference'] ?? null),
            'state' => $operationalSafeCode($row['state'] ?? null),
            'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
            'teacher_reference' => $operationalSafeRef($row['teacher_reference'] ?? null),
            'student_id' => $operationalSafeInt($row['student_id'] ?? null),
            'student_reference' => $operationalSafeRef($row['student_reference'] ?? null),
            'starts_at_utc' => $operationalSafeUtc($row['starts_at_utc'] ?? null),
            'ends_at_utc' => $operationalSafeUtc($row['ends_at_utc'] ?? null),
            'schedule_timezone' => $operationalSafeTimezone($row['schedule_timezone'] ?? null),
            'admin_path' => 'admin.php?page=dzn-booking-requests&request_id=' . $bookingRequestId,
        );
        $introItems[] = $item + $classifyOccurrence($row['teacher_id'] ?? null, $row['starts_at_utc'] ?? null, $row['ends_at_utc'] ?? null);
    }
    $waitingByState = null;
    [$waitingCountRows, $waitingCountsOk] = $readOperationalRows(
        "SELECT state label,COUNT(*) total FROM {$p}booking_request_waiting_entries GROUP BY state ORDER BY state"
    );
    if ($waitingCountsOk) {
        $waitingByState = array();
        foreach ($waitingCountRows as $row) {
            if (!is_array($row)) continue;
            $waitingByState[] = array('state' => $operationalSafeCode($row['label'] ?? null) ?? 'other', 'total' => (int) ($row['total'] ?? 0));
        }
    }
    [$waitingRowsRaw, $waitingReadOk] = $readOperationalRows(
        "SELECT w.id,w.booking_request_id,br.reference_code request_reference,w.retired_reason_code,w.state,w.retired_at,w.reactivated_at,"
        . " w.original_local_date,w.original_local_start_time,w.original_timezone"
        . " FROM {$p}booking_request_waiting_entries w"
        . " LEFT JOIN {$p}booking_requests br ON br.id=w.booking_request_id"
        . " ORDER BY w.id DESC LIMIT 101"
    );
    $waitingItems = null;
    $waitingTruncated = null;
    if ($waitingReadOk) {
        $waitingTruncated = count($waitingRowsRaw) > 100;
        $waitingItems = array();
        foreach (array_slice($waitingRowsRaw, 0, 100) as $row) {
            if (!is_array($row)) continue;
            $requestId = (int) ($row['booking_request_id'] ?? 0);
            $waitingItems[] = array(
                'entry_id' => $operationalSafeInt($row['id'] ?? null),
                'booking_request_id' => $requestId,
                'request_reference' => $operationalSafeRef($row['request_reference'] ?? null),
                'retired_reason_code' => $operationalSafeCodeOrNull($row['retired_reason_code'] ?? null),
                'state' => $operationalSafeCode($row['state'] ?? null),
                'retired_at' => $operationalSafeUtc($row['retired_at'] ?? null),
                'reactivated_at' => $operationalSafeUtc($row['reactivated_at'] ?? null),
                'original_local_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) ($row['original_local_date'] ?? '')) === 1 ? (string) $row['original_local_date'] : null,
                'original_local_start_time' => preg_match('/^\d{2}:\d{2}:\d{2}$/D', (string) ($row['original_local_start_time'] ?? '')) === 1 ? (string) $row['original_local_start_time'] : null,
                'original_timezone' => $operationalSafeTimezone($row['original_timezone'] ?? null),
                'admin_path' => 'admin.php?page=dzn-booking-requests&request_id=' . $requestId,
            );
        }
    }
    $guardProbes = array(
        'emergency_suspension_policy' => array('Core/Application/EmergencySuspensionPolicy.php', 'dzn_bcp_001_suspension'),
        'emergency_suspension_service' => array('Core/Application/EmergencySuspensionService.php', 'EmergencySuspensionPolicy'),
        'lesson_completion_automation_worker' => array('Integrations/LessonCompletionAutomationWorker.php', 'EmergencySuspensionService'),
        'intro_completion_deadline_worker' => array('Integrations/IntroCompletionDeadlineWorker.php', 'EmergencySuspensionService'),
        'lesson_reminder_worker' => array('Integrations/LessonReminderWorker.php', 'EmergencySuspensionService'),
        'intro_reminder_worker' => array('Integrations/IntroReminderWorker.php', 'EmergencySuspensionService'),
        'renewal_reminder_worker' => array('Integrations/RenewalReminderWorker.php', 'EmergencySuspensionService'),
        'renewal_automation_worker' => array('Integrations/RenewalAutomationWorker.php', 'EmergencySuspensionService'),
        'attendance_escalation_worker' => array('Core/Application/AttendanceEscalationWorker.php', 'EmergencySuspensionService'),
        'canonical_attendance_intake_service' => array('Core/Application/CanonicalAttendanceIntakeService.php', 'EmergencySuspensionService'),
        'canonical_attendance_settlement_service' => array('Core/Application/CanonicalAttendanceSettlementService.php', 'EmergencySuspensionService'),
        'admin_attendance_confirmation_service' => array('Core/Application/AdminAttendanceConfirmationService.php', 'EmergencySuspensionService'),
        'teacher_delivery_confirmation_service' => array('Core/Application/TeacherDeliveryConfirmationService.php', 'EmergencySuspensionService'),
        'post_intro_preparation_service' => array('Core/Application/PostIntroPreparationService.php', 'EmergencySuspensionService'),
        'lesson_completion_policy' => array('Core/Application/CanonicalLessonCompletionPolicy.php', 'EmergencySuspensionService'),
        'booking_request_rest_controller' => array('Public/BookingRequestRestController.php', 'intakePaused'),
    );
    $guardResults = array();
    $checkedGuards = 0;
    $presentGuards = 0;
    $markerGuards = 0;
    $markerMissing = array();
    foreach ($guardProbes as $name => $probe) {
        $path = $diagnosticPluginDir !== '' ? $diagnosticPluginDir . '/src/' . $probe[0] : '';
        $present = $path !== '' && is_file($path) && is_readable($path);
        $marker = null;
        if ($path !== '' && $diagnosticPluginDir !== '') {
            $checkedGuards++;
            if ($present) $presentGuards++;
            $source = $present ? @file_get_contents($path) : false;
            if (is_string($source)) {
                $marker = str_contains($source, $probe[1]);
                if ($marker) $markerGuards++;
                else $markerMissing[] = $name;
            } else {
                $markerMissing[] = $name;
            }
        }
        $guardResults[$name] = array('present' => $diagnosticPluginDir !== '' ? $present : null, 'guard_marker_present' => $marker);
    }
    $unrelatedControls = array(
        'backup_recovery_section_read_only' => is_array($backupRecovery) && ($backupRecovery['read_only'] ?? false) === true,
        'financial_operational_section_read_only' => is_array($financialOperational) && ($financialOperational['read_only'] ?? false) === true,
        'operational_verification_section_read_only' => is_array($operationalVerification) && ($operationalVerification['read_only'] ?? false) === true,
        'notification_rule_cutover_enabled_count' => $notificationOperational['rule_engine']['cutover_enabled_count'] ?? null,
        'attendance_pending_settlements_count' => $attendanceActorOperational['pending_settlements_count'] ?? null,
        'attendance_provider_evidence_configured' => $attendanceActorOperational['provider_evidence_configured'] ?? null,
        'attendance_settlement_configured' => $attendanceActorOperational['settlement_configured'] ?? null,
    );
    $exposureStartRaw = trim((string) (getenv('DZN_DIAGNOSTIC_EXPOSURE_START_UTC') ?: ''));
    $exposureStart = null;
    $exposureStartValid = null;
    if ($exposureStartRaw !== '') {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $exposureStartRaw, new DateTimeZone('UTC'));
        $exposureStartValid = $parsed !== false && $parsed->format('Y-m-d\TH:i:s\Z') === $exposureStartRaw;
        if ($exposureStartValid) $exposureStart = $parsed->format('Y-m-d H:i:s');
    }
    $activationStart = $activeSuspension !== null ? $operationalSafeUtc($activeSuspension['started_at_utc'] ?? null) : null;
    $reconciliation = array(
        'read_only' => true,
        'window_status' => 'not_configured',
        'exposure_start_utc' => $exposureStart,
        'exposure_start_valid' => $exposureStartValid,
        'activation_started_at_utc' => $activationStart,
        'safe_corrective_actions' => array(
            'review_and_reorganize_intro_without_second_payment' => 'Re-organize/reschedule an automatically delivered intro through canonical intro authority; never charge a second intro fee.',
            'reassess_attendance_under_canonical_authority' => 'Reassess affected canonical attendance cases through the attendance review authority without treating the interruption as student absence or teacher fault.',
            'correct_legacy_completion_via_canonical_recovery' => 'Inspect legacy completed lessons and use the guarded canonical correction/recovery path; do not edit records directly.',
            'restore_schedule_via_reschedule_authority' => 'Use the canonical reschedule/replacement authority without creating duplicate obligations or consuming student replacement allowance.',
            'review_schedule_outcome_under_canonical_authority' => 'Review the recorded continuation reservation state under the canonical schedule authority; do not revive a released or conflicted hold.',
            'reopen_payment_window_via_resume_enrolment' => 'Use the enrolment resume/continuation authority to restore a protected payment window for an unpaid lapsed offer.',
            'review_payment_outcome_under_canonical_authority' => 'Review the recorded offer or payment outcome under the canonical commercial authority; do not reopen or alter a completed, withdrawn or superseded offer.',
            'preserve_teacher_remuneration' => 'Previously earned teacher remuneration and issued Finance snapshots remain payable; no reversal from the interruption alone.',
        ),
    );
    if ($state === null) {
        $reconciliation['window_status'] = 'state_unavailable';
    } elseif ($corrupt === true) {
        $reconciliation['window_status'] = 'state_corrupt_fail_closed';
    } elseif ($activeSuspension === null) {
        $reconciliation['window_status'] = 'suspension_not_active';
    } elseif ($exposureStart === null) {
        $reconciliation['window_status'] = 'exposure_start_not_configured';
    } elseif ($activationStart === null || $exposureStart >= $activationStart) {
        $reconciliation['window_status'] = 'invalid_window';
    } else {
        $reconciliation['window_status'] = 'ready';
        $windowArgs = array($exposureStart, $activationStart);
        $mapLessonWindowRow = static function (array $row, string $kind) use ($operationalSafeRef, $operationalSafeCode, $operationalSafeInt, $operationalSafeUtc): array {
            $lessonId = (int) ($row['lesson_id'] ?? 0);
            return array(
                'lesson_id' => $lessonId,
                'lesson_reference' => $operationalSafeRef($row['lesson_reference'] ?? null),
                'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                'teacher_reference' => $operationalSafeRef($row['teacher_reference'] ?? null),
                'student_id' => $operationalSafeInt($row['student_id'] ?? null),
                'student_reference' => $operationalSafeRef($row['student_reference'] ?? null),
                'course_id' => $operationalSafeInt($row['course_id'] ?? null),
                'course_reference' => $operationalSafeRef($row['course_reference'] ?? null),
                'lesson_type' => $operationalSafeCode($row['lesson_type'] ?? null),
                'starts_at_utc' => $operationalSafeUtc($row['starts_at_utc'] ?? null),
                'ends_at_utc' => $operationalSafeUtc($row['ends_at_utc'] ?? null),
                'completed_at' => $operationalSafeUtc($row['completed_at'] ?? null),
                'completion_reason' => $operationalSafeCode($row['completion_reason'] ?? null),
                'source_kind' => $kind,
                'recommended_safe_action' => $kind === 'canonical_presumed'
                    ? 'restore_schedule_via_reschedule_authority'
                    : ($kind === 'legacy_completed' ? 'correct_legacy_completion_via_canonical_recovery' : 'reassess_attendance_under_canonical_authority'),
                'admin_path' => 'admin.php?page=dzn-lesson&id=' . $lessonId,
                'student_admin_path' => 'admin.php?page=dzn-student&id=' . (int) ($row['student_id'] ?? 0),
                'teacher_admin_path' => 'admin.php?page=dzn-teachers-menu&id=' . (int) ($row['teacher_id'] ?? 0),
            );
        };
        [$presumedRowsRaw, $presumedOk] = $readOperationalRows(
            "SELECT l.id lesson_id,l.reference_code lesson_reference,l.teacher_id,t.reference_code teacher_reference,l.student_id,s.reference_code student_reference,"
            . " l.course_id,c.reference_code course_reference,l.lesson_type,l.completed_at,"
            . " v.starts_at_utc,v.ends_at_utc,ev.reason_code completion_reason,ev.occurred_at"
            . " FROM {$p}canonical_lesson_lifecycle_events ev"
            . " INNER JOIN {$p}lessons l ON l.id=ev.lesson_id"
            . " LEFT JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL"
            . " LEFT JOIN {$p}teachers t ON t.id=l.teacher_id"
            . " LEFT JOIN {$p}students s ON s.id=l.student_id"
            . " LEFT JOIN {$p}courses c ON c.id=l.course_id"
            . " WHERE ev.to_state='completed' AND ev.occurred_at>=%s AND ev.occurred_at<%s"
            . " AND l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL"
            . " AND ev.reason_code='canonical_lesson_presumed_completed'"
            . " ORDER BY ev.occurred_at DESC,ev.id DESC LIMIT 201",
            $windowArgs
        );
        $presumedItems = array();
        if ($presumedOk) foreach (array_slice($presumedRowsRaw, 0, 200) as $row) if (is_array($row)) $presumedItems[] = $mapLessonWindowRow($row, 'canonical_presumed');
        $presumedTotal = $readOperationalCount(
            "SELECT COUNT(DISTINCT ev.lesson_id) FROM {$p}canonical_lesson_lifecycle_events ev"
            . " INNER JOIN {$p}lessons l ON l.id=ev.lesson_id"
            . " WHERE ev.to_state='completed' AND ev.occurred_at>=%s AND ev.occurred_at<%s"
            . " AND l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL"
            . " AND ev.reason_code='canonical_lesson_presumed_completed'",
            $windowArgs
        );
        [$legacyCompletedRaw, $legacyCompletedOk] = $readOperationalRows(
            "SELECT l.id lesson_id,l.reference_code lesson_reference,l.teacher_id,t.reference_code teacher_reference,l.student_id,s.reference_code student_reference,"
            . " l.course_id,c.reference_code course_reference,l.lesson_type,l.completed_at,v.starts_at_utc,v.ends_at_utc"
            . " FROM {$p}lessons l"
            . " LEFT JOIN {$p}lesson_schedule_versions v ON v.id=l.current_schedule_version_id AND v.lesson_id=l.id AND v.superseded_at IS NULL"
            . " LEFT JOIN {$p}teachers t ON t.id=l.teacher_id"
            . " LEFT JOIN {$p}students s ON s.id=l.student_id"
            . " LEFT JOIN {$p}courses c ON c.id=l.course_id"
            . " WHERE l.record_model='legacy_phase1' AND l.status='completed' AND l.archived_at IS NULL"
            . " AND l.completed_at>=%s AND l.completed_at<%s ORDER BY l.completed_at DESC,l.id DESC LIMIT 201",
            $windowArgs
        );
        $legacyCompletedItems = array();
        if ($legacyCompletedOk) foreach (array_slice($legacyCompletedRaw, 0, 200) as $row) if (is_array($row)) $legacyCompletedItems[] = $mapLessonWindowRow($row, 'legacy_completed');
        $legacyCompletedTotal = $readOperationalCount(
            "SELECT COUNT(*) FROM {$p}lessons l WHERE l.record_model='legacy_phase1' AND l.status='completed' AND l.archived_at IS NULL AND l.completed_at>=%s AND l.completed_at<%s",
            $windowArgs
        );
        [$introOutcomeRowsRaw, $introOutcomesOk] = $readOperationalRows(
            "SELECT o.id outcome_id,o.booking_request_id,br.reference_code request_reference,o.confirmation_id,o.teacher_id,t.reference_code teacher_reference,o.student_id,s.reference_code student_reference,"
            . " o.outcome,o.source,o.occurred_at,o.recorded_at,c.starts_at_utc confirmation_starts_at_utc,c.ends_at_utc confirmation_ends_at_utc"
            . " FROM {$p}booking_request_intro_outcomes o"
            . " LEFT JOIN {$p}booking_requests br ON br.id=o.booking_request_id"
            . " LEFT JOIN {$p}booking_request_confirmations c ON c.id=o.confirmation_id"
            . " LEFT JOIN {$p}teachers t ON t.id=o.teacher_id"
            . " LEFT JOIN {$p}students s ON s.id=o.student_id"
            . " WHERE o.recorded_at>=%s AND o.recorded_at<%s ORDER BY o.recorded_at DESC,o.id DESC LIMIT 201",
            $windowArgs
        );
        $introOutcomeItems = array();
        if ($introOutcomesOk) {
            foreach (array_slice($introOutcomeRowsRaw, 0, 200) as $row) {
                if (!is_array($row)) continue;
                $requestId = (int) ($row['booking_request_id'] ?? 0);
                $outcome = $operationalSafeCode($row['outcome'] ?? null);
                $source = $operationalSafeCode($row['source'] ?? null);
                $introOutcomeItems[] = array(
                    'outcome_id' => $operationalSafeInt($row['outcome_id'] ?? null),
                    'booking_request_id' => $requestId,
                    'request_reference' => $operationalSafeRef($row['request_reference'] ?? null),
                    'confirmation_id' => $operationalSafeInt($row['confirmation_id'] ?? null),
                    'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                    'teacher_reference' => $operationalSafeRef($row['teacher_reference'] ?? null),
                    'student_id' => $operationalSafeInt($row['student_id'] ?? null),
                    'student_reference' => $operationalSafeRef($row['student_reference'] ?? null),
                    'outcome' => $outcome,
                    'source' => $source,
                    'occurred_at' => $operationalSafeUtc($row['occurred_at'] ?? null),
                    'recorded_at' => $operationalSafeUtc($row['recorded_at'] ?? null),
                    'confirmation_starts_at_utc' => $operationalSafeUtc($row['confirmation_starts_at_utc'] ?? null),
                    'confirmation_ends_at_utc' => $operationalSafeUtc($row['confirmation_ends_at_utc'] ?? null),
                    'recommended_safe_action' => $source === 'automatic_completion' ? 'review_and_reorganize_intro_without_second_payment' : 'reassess_attendance_under_canonical_authority',
                    'admin_path' => 'admin.php?page=dzn-booking-requests&request_id=' . $requestId,
                    'student_admin_path' => 'admin.php?page=dzn-student&id=' . (int) ($row['student_id'] ?? 0),
                    'teacher_admin_path' => 'admin.php?page=dzn-teachers-menu&id=' . (int) ($row['teacher_id'] ?? 0),
                );
            }
        }
        $introOutcomeTotal = $readOperationalCount("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE recorded_at>=%s AND recorded_at<%s", $windowArgs);
        $introOutcomeAutomaticTotal = $readOperationalCount("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE recorded_at>=%s AND recorded_at<%s AND source='automatic_completion'", $windowArgs);
        [$attendanceWindowRaw, $attendanceWindowOk] = $readOperationalRows(
            "SELECT c.id case_id,c.lesson_id,c.teacher_id,t.reference_code teacher_reference,c.state,c.occurrence_start_utc,c.occurrence_end_utc,c.updated_at"
            . " FROM {$p}canonical_attendance_cases c LEFT JOIN {$p}teachers t ON t.id=c.teacher_id"
            . " WHERE c.occurrence_end_utc>=%s AND c.occurrence_end_utc<%s ORDER BY c.occurrence_end_utc DESC,c.id DESC LIMIT 201",
            $windowArgs
        );
        $attendanceWindowItems = array();
        if ($attendanceWindowOk) {
            foreach (array_slice($attendanceWindowRaw, 0, 200) as $row) {
                if (!is_array($row)) continue;
                $attendanceWindowItems[] = array(
                    'case_id' => $operationalSafeInt($row['case_id'] ?? null),
                    'lesson_id' => $operationalSafeInt($row['lesson_id'] ?? null),
                    'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                    'teacher_reference' => $operationalSafeRef($row['teacher_reference'] ?? null),
                    'state' => $operationalSafeCode($row['state'] ?? null),
                    'occurrence_start_utc' => $operationalSafeUtc($row['occurrence_start_utc'] ?? null),
                    'occurrence_end_utc' => $operationalSafeUtc($row['occurrence_end_utc'] ?? null),
                    'updated_at' => $operationalSafeUtc($row['updated_at'] ?? null),
                    'recommended_safe_action' => 'reassess_attendance_under_canonical_authority',
                    'admin_path' => 'admin.php?page=dzn-attendance-review',
                );
            }
        }
        $attendanceWindowTotal = $readOperationalCount("SELECT COUNT(*) FROM {$p}canonical_attendance_cases WHERE occurrence_end_utc>=%s AND occurrence_end_utc<%s", $windowArgs);
        [$offerWindowRaw, $offerWindowOk] = $readOperationalRows(
            "SELECT o.id offer_id,o.reference_code,o.beneficiary_student_id student_id,s.reference_code student_reference,o.state,o.currency,o.amount_due_minor,o.expires_at"
            . " FROM {$p}commercial_offers o LEFT JOIN {$p}students s ON s.id=o.beneficiary_student_id"
            . " WHERE o.expires_at>=%s AND o.expires_at<%s ORDER BY o.expires_at DESC,o.id DESC LIMIT 101",
            $windowArgs
        );
        $offerWindowItems = array();
        if ($offerWindowOk) {
            foreach (array_slice($offerWindowRaw, 0, 100) as $row) {
                if (!is_array($row)) continue;
                $studentId = (int) ($row['student_id'] ?? 0);
                $offerState = $operationalSafeCode($row['state'] ?? null);
                $offerWindowItems[] = array(
                    'offer_id' => $operationalSafeInt($row['offer_id'] ?? null),
                    'reference_code' => $operationalSafeRef($row['reference_code'] ?? null),
                    'student_id' => $operationalSafeInt($row['student_id'] ?? null),
                    'student_reference' => $operationalSafeRef($row['student_reference'] ?? null),
                    'state' => $offerState,
                    'currency' => $operationalSafeCurrency($row['currency'] ?? null),
                    'amount_due_minor' => $operationalSafeInt($row['amount_due_minor'] ?? null),
                    'expires_at' => $operationalSafeUtc($row['expires_at'] ?? null),
                    'recommended_safe_action' => in_array($offerState, array('issued', 'expired'), true) ? 'reopen_payment_window_via_resume_enrolment' : 'review_payment_outcome_under_canonical_authority',
                    'student_admin_path' => 'admin.php?page=dzn-student&id=' . $studentId,
                    'admin_path' => 'admin.php?page=dzn-academy',
                );
            }
        }
        $offerWindowTotal = $readOperationalCount("SELECT COUNT(*) FROM {$p}commercial_offers WHERE expires_at>=%s AND expires_at<%s", $windowArgs);
        [$reservationWindowRaw, $reservationWindowOk] = $readOperationalRows(
            "SELECT r.id reservation_id,r.student_id,s.reference_code student_reference,r.teacher_id,t.reference_code teacher_reference,r.state,r.starts_at_utc,r.ends_at_utc,r.expires_at"
            . " FROM {$p}canonical_continuation_reservations r"
            . " LEFT JOIN {$p}students s ON s.id=r.student_id LEFT JOIN {$p}teachers t ON t.id=r.teacher_id"
            . " WHERE r.expires_at>=%s AND r.expires_at<%s ORDER BY r.expires_at DESC,r.id DESC LIMIT 101",
            $windowArgs
        );
        $reservationWindowItems = array();
        if ($reservationWindowOk) {
            foreach (array_slice($reservationWindowRaw, 0, 100) as $row) {
                if (!is_array($row)) continue;
                $studentId = (int) ($row['student_id'] ?? 0);
                $reservationState = $operationalSafeCode($row['state'] ?? null);
                $reservationWindowItems[] = array(
                    'reservation_id' => $operationalSafeInt($row['reservation_id'] ?? null),
                    'student_id' => $operationalSafeInt($row['student_id'] ?? null),
                    'student_reference' => $operationalSafeRef($row['student_reference'] ?? null),
                    'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                    'teacher_reference' => $operationalSafeRef($row['teacher_reference'] ?? null),
                    'state' => $reservationState,
                    'starts_at_utc' => $operationalSafeUtc($row['starts_at_utc'] ?? null),
                    'ends_at_utc' => $operationalSafeUtc($row['ends_at_utc'] ?? null),
                    'expires_at' => $operationalSafeUtc($row['expires_at'] ?? null),
                    'recommended_safe_action' => in_array($reservationState, array('active', 'expired'), true) ? 'restore_schedule_via_reschedule_authority' : 'review_schedule_outcome_under_canonical_authority',
                    'student_admin_path' => 'admin.php?page=dzn-student&id=' . $studentId,
                    'admin_path' => 'admin.php?page=dzn-academy',
                );
            }
        }
        $reservationWindowTotal = $readOperationalCount("SELECT COUNT(*) FROM {$p}canonical_continuation_reservations WHERE expires_at>=%s AND expires_at<%s", $windowArgs);
        [$snapshotWindowRaw, $snapshotWindowOk] = $readOperationalRows(
            "SELECT fs.id snapshot_id,fs.lesson_id,fs.teacher_id,fs.occurrence_starts_at_utc,fs.occurrence_ends_at_utc,fs.created_at,"
            . " fs.payability_disposition_at_capture,fs.reference_code snapshot_reference,l.reference_code lesson_reference,"
            . " l.student_id,s.reference_code student_reference"
            . " FROM {$p}finance_lesson_snapshots fs"
            . " LEFT JOIN {$p}lessons l ON l.id=fs.lesson_id"
            . " LEFT JOIN {$p}students s ON s.id=l.student_id"
            . " WHERE fs.created_at>=%s AND fs.created_at<%s ORDER BY fs.created_at DESC,fs.id DESC LIMIT 101",
            $windowArgs
        );
        $snapshotWindowItems = array();
        if ($snapshotWindowOk) {
            foreach (array_slice($snapshotWindowRaw, 0, 100) as $row) {
                if (!is_array($row)) continue;
                $lessonId = (int) ($row['lesson_id'] ?? 0);
                $snapshotWindowItems[] = array(
                    'snapshot_id' => $operationalSafeInt($row['snapshot_id'] ?? null),
                    'snapshot_reference' => $operationalSafeRef($row['snapshot_reference'] ?? null),
                    'lesson_id' => $operationalSafeInt($row['lesson_id'] ?? null),
                    'lesson_reference' => $operationalSafeRef($row['lesson_reference'] ?? null),
                    'teacher_id' => $operationalSafeInt($row['teacher_id'] ?? null),
                    'student_id' => $operationalSafeInt($row['student_id'] ?? null),
                    'student_reference' => $operationalSafeRef($row['student_reference'] ?? null),
                    'occurrence_starts_at_utc' => $operationalSafeUtc($row['occurrence_starts_at_utc'] ?? null),
                    'occurrence_ends_at_utc' => $operationalSafeUtc($row['occurrence_ends_at_utc'] ?? null),
                    'created_at' => $operationalSafeUtc($row['created_at'] ?? null),
                    'payability_disposition_at_capture' => $operationalSafeCode($row['payability_disposition_at_capture'] ?? null),
                    'recommended_safe_action' => 'preserve_teacher_remuneration',
                    'admin_path' => 'admin.php?page=dzn-lesson&id=' . $lessonId,
                );
            }
        }
        $snapshotWindowTotal = $readOperationalCount("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE created_at>=%s AND created_at<%s", $windowArgs);
        $reconciliation['facts'] = array(
            'canonical_presumed_completed_lessons' => array(
                'read_status' => $presumedOk ? 'ok' : 'read_failed',
                'total' => $presumedTotal,
                'truncated' => $presumedOk ? count($presumedRowsRaw) > 200 : null,
                'items' => $presumedOk ? $presumedItems : null,
                'recommended_safe_action' => 'restore_schedule_via_reschedule_authority',
            ),
            'legacy_completed_lessons' => array(
                'read_status' => $legacyCompletedOk ? 'ok' : 'read_failed',
                'total' => $legacyCompletedTotal,
                'truncated' => $legacyCompletedOk ? count($legacyCompletedRaw) > 200 : null,
                'items' => $legacyCompletedOk ? $legacyCompletedItems : null,
                'recommended_safe_action' => 'correct_legacy_completion_via_canonical_recovery',
            ),
            'intro_outcomes' => array(
                'read_status' => $introOutcomesOk ? 'ok' : 'read_failed',
                'total' => $introOutcomeTotal,
                'automatic_total' => $introOutcomeAutomaticTotal,
                'truncated' => $introOutcomesOk ? count($introOutcomeRowsRaw) > 200 : null,
                'items' => $introOutcomesOk ? $introOutcomeItems : null,
                'recommended_safe_action' => 'review_and_reorganize_intro_without_second_payment',
            ),
            'attendance_cases' => array(
                'read_status' => $attendanceWindowOk ? 'ok' : 'read_failed',
                'total' => $attendanceWindowTotal,
                'truncated' => $attendanceWindowOk ? count($attendanceWindowRaw) > 200 : null,
                'items' => $attendanceWindowOk ? $attendanceWindowItems : null,
                'recommended_safe_action' => 'reassess_attendance_under_canonical_authority',
            ),
            'commercial_offer_deadlines' => array(
                'read_status' => $offerWindowOk ? 'ok' : 'read_failed',
                'total' => $offerWindowTotal,
                'truncated' => $offerWindowOk ? count($offerWindowRaw) > 100 : null,
                'items' => $offerWindowOk ? $offerWindowItems : null,
                'recommended_safe_action' => 'reopen_payment_window_via_resume_enrolment',
            ),
            'continuation_reservation_deadlines' => array(
                'read_status' => $reservationWindowOk ? 'ok' : 'read_failed',
                'total' => $reservationWindowTotal,
                'truncated' => $reservationWindowOk ? count($reservationWindowRaw) > 100 : null,
                'items' => $reservationWindowOk ? $reservationWindowItems : null,
                'recommended_safe_action' => 'restore_schedule_via_reschedule_authority',
            ),
            'finance_snapshots' => array(
                'read_status' => $snapshotWindowOk ? 'ok' : 'read_failed',
                'total' => $snapshotWindowTotal,
                'truncated' => $snapshotWindowOk ? count($snapshotWindowRaw) > 100 : null,
                'items' => $snapshotWindowOk ? $snapshotWindowItems : null,
                'recommended_safe_action' => 'preserve_teacher_remuneration',
            ),
        );
    }
    return array(
        'read_only' => true,
        'generated_at_utc' => $now,
        'option' => $optionName,
        'option_present' => $optionPresent,
        'read_status' => $optionReadStatus,
        'policy_class_available' => $policyAvailable,
        'corrupt' => $corrupt,
        'fail_closed' => $corrupt === true,
        'version' => $state !== null ? (int) ($state['version'] ?? 0) : null,
        'suspension_count' => $state !== null ? count($state['suspensions']) : null,
        'active' => $active,
        'active_suspension_id' => $activeMapped['id'] ?? null,
        'suspension' => $activeMapped,
        'latest_grace_until_utc' => $operationalSafeUtc($latestGraceUntil),
        'deadlines_deferred' => $deadlinesDeferred,
        'notifications_paused' => $notificationsPaused,
        'intake_paused' => $active,
        'history' => $history,
        'history_truncated' => $historyTruncated,
        'audit' => array(
            'read_status' => ($auditCountsOk && $auditEventsOk) ? 'ok' : 'read_failed',
            'event_counts' => $auditEventCounts,
            'events_truncated' => $auditEventsTruncated,
            'events' => $auditEvents,
        ),
        'upcoming_protection' => array(
            'window_ends_at_utc' => $end30,
            'canonical_lessons' => $summariseOccurrences($canonicalItems, $canonicalTruncated, $canonicalOk),
            'legacy_lessons' => $summariseOccurrences($legacyItems, $legacyTruncated, $legacyOk),
            'intro_confirmations' => $summariseOccurrences($introItems, $introTruncated, $introOk),
        ),
        'waiting_list' => array(
            'read_status' => ($waitingCountsOk && $waitingReadOk) ? 'ok' : 'read_failed',
            'entries_by_state' => $waitingByState,
            'entries_total' => $readOperationalCount("SELECT COUNT(*) FROM {$p}booking_request_waiting_entries"),
            'requests_in_waiting_list_state' => $readOperationalCount("SELECT COUNT(*) FROM {$p}booking_requests WHERE resolution_state='waiting_list' AND privacy_erased_at IS NULL"),
            'truncated' => $waitingTruncated,
            'entries' => $waitingItems,
            'admin_path' => 'admin.php?page=dzn-academy',
        ),
        'automation_guards' => array(
            'checked' => $diagnosticPluginDir !== '',
            'files_checked' => $checkedGuards,
            'files_present' => $presentGuards,
            'guard_markers_present' => $markerGuards,
            'all_guard_markers_present' => $diagnosticPluginDir !== '' ? ($checkedGuards > 0 && $markerGuards === $checkedGuards) : null,
            'missing_marker_files' => $markerMissing,
            'files' => $guardResults,
        ),
        'unrelated_control_surfaces' => $unrelatedControls,
        'pre_activation_reconciliation' => $reconciliation,
    );
})();
$businessContinuityImpact = (static function () use ($p, $readOperationalCount, $readOperationalRows, $readOperationalRow, $operationalSafeCode, $operationalSafeTimezone, $operationalSafeCurrency): array {
    $now = gmdate('Y-m-d H:i:s');
    $nowTs = time();
    $end7 = gmdate('Y-m-d H:i:s', $nowTs + 7 * 86400);
    $end14 = gmdate('Y-m-d H:i:s', $nowTs + 14 * 86400);
    $end30 = gmdate('Y-m-d H:i:s', $nowTs + 30 * 86400);
    $activeIntroStates = array('confirmed', 'awaiting_payment', 'pending_projection', 'awaiting_conference', 'retryable');
    $activeIntroIn = "'confirmed','awaiting_payment','pending_projection','awaiting_conference','retryable'";
    $count = static function (string $sql, array $args = array()) use ($readOperationalCount): ?int {
        return $readOperationalCount($sql, $args);
    };
    $castRow = static function (array $row): array {
        $result = array();
        foreach ($row as $key => $value) {
            if (is_string($value) && preg_match('/^-?[0-9]+$/D', $value) === 1) $result[(string) $key] = (int) $value;
            else $result[(string) $key] = $value;
        }
        return $result;
    };
    $castRows = static function (array $rows) use ($castRow): array {
        $out = array();
        foreach ($rows as $row) if (is_array($row)) $out[] = $castRow($row);
        return $out;
    };
    $safeGroupRows = static function (string $sql, array $args = array()) use ($readOperationalRows, $castRows, $operationalSafeCode): ?array {
        [$rows, $ok] = $readOperationalRows($sql, $args);
        if (!$ok) return null;
        $out = array();
        foreach ($castRows($rows) as $row) {
            foreach (array('label', 'state', 'status', 'lifecycle_status', 'resolution_state') as $labelKey) {
                if (isset($row[$labelKey]) && is_string($row[$labelKey])) $row[$labelKey] = $operationalSafeCode($row[$labelKey], 32) ?? 'other';
            }
            $out[] = $row;
        }
        return $out;
    };
    $boundedRows = static function (string $sql, array $args, int $limit) use ($readOperationalRows, $castRows): array {
        [$rows, $ok] = $readOperationalRows($sql, $args);
        if (!$ok) return array(null, null);
        $truncated = count($rows) > $limit;
        return array($castRows(array_slice($rows, 0, $limit)), $truncated);
    };
    $labelRows = static function (string $sql, array $args, callable $normalise, int $limit = 25) use ($readOperationalRows): array {
        [$rows, $ok] = $readOperationalRows($sql, $args);
        if (!$ok) return array(null, null);
        $truncated = count($rows) > $limit;
        $out = array();
        foreach (array_slice($rows, 0, $limit) as $row) {
            if (!is_array($row)) continue;
            $out[] = array('label' => $normalise($row['label'] ?? null), 'total' => (int) ($row['total'] ?? 0));
        }
        return array($out, $truncated);
    };
    $rowCounts = static function (string $sql, array $args) use ($readOperationalRow): ?array {
        [$row, $ok] = $readOperationalRow($sql, $args);
        if (!$ok || !is_array($row)) return null;
        $result = array();
        foreach ($row as $key => $value) $result[(string) $key] = $value === null ? 0 : (int) $value;
        return $result;
    };
    $safeCountry = static fn($value): string => $operationalSafeCode($value, 16) ?? 'unknown';
    $safeTimezone = static fn($value): string => $operationalSafeTimezone($value) ?? 'unknown';
    $safeCurrency = static fn($value): string => $operationalSafeCurrency($value) ?? 'other';
    $studentActive = "s.status='active' AND s.archived_at IS NULL";
    $teacherActive = "t.status='active' AND t.archived_at IS NULL";
    $canonicalWindow = static function (string $end) use ($rowCounts, $p, $now): ?array {
        return $rowCounts(
            "SELECT COUNT(*) total,"
            . " COALESCE(SUM(CASE WHEN c.course_type='introductory' THEN 1 ELSE 0 END),0) introductory,"
            . " COALESCE(SUM(CASE WHEN c.course_type='standard' THEN 1 ELSE 0 END),0) standard,"
            . " COALESCE(SUM(CASE WHEN l.lesson_type='replacement' THEN 1 ELSE 0 END),0) replacement,"
            . " COALESCE(SUM(CASE WHEN l.canonical_sequence=1 THEN 1 ELSE 0 END),0) first_in_term"
            . " FROM {$p}lessons l"
            . " INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL"
            . " INNER JOIN {$p}courses c ON c.id=l.course_id"
            . " WHERE l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL AND l.lifecycle_state='authorised'"
            . " AND v.starts_at_utc>=%s AND v.starts_at_utc<%s",
            array($now, $end)
        );
    };
    $legacyWindow = static function (string $end) use ($rowCounts, $p, $now): ?array {
        return $rowCounts(
            "SELECT COUNT(*) total,"
            . " COALESCE(SUM(CASE WHEN c.course_type='introductory' THEN 1 ELSE 0 END),0) introductory,"
            . " COALESCE(SUM(CASE WHEN c.course_type='standard' THEN 1 ELSE 0 END),0) standard"
            . " FROM {$p}lessons l"
            . " INNER JOIN {$p}lesson_schedule_versions v ON v.id=l.current_schedule_version_id AND v.lesson_id=l.id AND v.superseded_at IS NULL"
            . " INNER JOIN {$p}courses c ON c.id=l.course_id"
            . " WHERE l.record_model='legacy_phase1' AND l.status='scheduled' AND l.archived_at IS NULL"
            . " AND v.starts_at_utc>=%s AND v.starts_at_utc<%s",
            array($now, $end)
        );
    };
    $confirmationWindow = static function (string $end) use ($rowCounts, $p, $now, $activeIntroIn): ?array {
        return $rowCounts(
            "SELECT COUNT(*) total,"
            . " COALESCE(SUM(CASE WHEN state='confirmed' THEN 1 ELSE 0 END),0) confirmed,"
            . " COALESCE(SUM(CASE WHEN state='awaiting_payment' THEN 1 ELSE 0 END),0) awaiting_payment,"
            . " COALESCE(SUM(CASE WHEN state='pending_projection' THEN 1 ELSE 0 END),0) pending_projection,"
            . " COALESCE(SUM(CASE WHEN state='awaiting_conference' THEN 1 ELSE 0 END),0) awaiting_conference,"
            . " COALESCE(SUM(CASE WHEN state='retryable' THEN 1 ELSE 0 END),0) retryable"
            . " FROM {$p}booking_request_confirmations"
            . " WHERE state IN ({$activeIntroIn}) AND starts_at_utc>=%s AND starts_at_utc<%s",
            array($now, $end)
        );
    };
    $offerExpiryCount = static function (string $end) use ($count, $p, $now): ?int {
        return $count("SELECT COUNT(*) FROM {$p}commercial_offers WHERE state='issued' AND expires_at IS NOT NULL AND expires_at>=%s AND expires_at<%s", array($now, $end));
    };
    $openRequestWhere = "lifecycle_status='submitted' AND resolution_state='unresolved' AND privacy_erased_at IS NULL";
    $retentionCount = static function (string $end) use ($count, $p, $now, $openRequestWhere): ?int {
        return $count("SELECT COUNT(*) FROM {$p}booking_requests WHERE {$openRequestWhere} AND retention_due_at>=%s AND retention_due_at<%s", array($now, $end));
    };
    $reservationExpiryCount = static function (string $end) use ($count, $p, $now): ?int {
        return $count("SELECT COUNT(*) FROM {$p}canonical_continuation_reservations WHERE state='active' AND expires_at>=%s AND expires_at<%s", array($now, $end));
    };
    $allocationOfferWindow = static function (string $end) use ($rowCounts, $p, $now): ?array {
        return $rowCounts(
            "SELECT COUNT(*) active_total,"
            . " COALESCE(SUM(CASE WHEN deadline_at<%s THEN 1 ELSE 0 END),0) due_or_overdue,"
            . " COALESCE(SUM(CASE WHEN deadline_at>=%s AND deadline_at<%s THEN 1 ELSE 0 END),0) due_30d"
            . " FROM {$p}booking_allocation_offers WHERE active_slot=1 AND state IN ('offered','pending','accepting')",
            array($now, $now, $end)
        );
    };
    $upcomingCanonicalStudentCount = static function (string $end) use ($count, $p, $studentActive, $now): ?int {
        return $count(
            "SELECT COUNT(DISTINCT s.id) FROM {$p}students s"
            . " INNER JOIN {$p}lessons l ON l.student_id=s.id AND l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL AND l.lifecycle_state='authorised'"
            . " INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL AND v.starts_at_utc>=%s AND v.starts_at_utc<%s"
            . " WHERE {$studentActive}",
            array($now, $end)
        );
    };
    $upcomingCanonicalTeacherCount = static function (string $end) use ($count, $p, $teacherActive, $now): ?int {
        return $count(
            "SELECT COUNT(DISTINCT t.id) FROM {$p}teachers t"
            . " INNER JOIN {$p}lessons l ON l.teacher_id=t.id AND l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL AND l.lifecycle_state='authorised'"
            . " INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL AND v.starts_at_utc>=%s AND v.starts_at_utc<%s"
            . " WHERE {$teacherActive}",
            array($now, $end)
        );
    };
    [$studentsByCountry, $studentsByCountryTruncated] = $labelRows(
        "SELECT COALESCE(NULLIF(TRIM(s.country_code),''),'unknown') label,COUNT(*) total FROM {$p}students s WHERE {$studentActive} GROUP BY label ORDER BY total DESC,label LIMIT 26",
        array(), $safeCountry, 25
    );
    [$studentsByTimezone, $studentsByTimezoneTruncated] = $labelRows(
        "SELECT COALESCE(NULLIF(TRIM(s.timezone),''),'unknown') label,COUNT(*) total FROM {$p}students s WHERE {$studentActive} GROUP BY label ORDER BY total DESC,label LIMIT 26",
        array(), $safeTimezone, 25
    );
    [$teacherAvailabilityTimezones, $teacherAvailabilityTimezonesTruncated] = $labelRows(
        "SELECT COALESCE(NULLIF(TRIM(p.timezone),''),'unknown') label,COUNT(*) total FROM {$p}teachers t INNER JOIN {$p}teacher_availability_profiles p ON p.teacher_id=t.id AND p.status='active' WHERE {$teacherActive} GROUP BY label ORDER BY total DESC,label LIMIT 26",
        array(), $safeTimezone, 25
    );
    [$canonicalByTeacher, $canonicalByTeacherTruncated] = $boundedRows(
        "SELECT t.id teacher_id,COALESCE(p.timezone,t.timezone,'unknown') availability_timezone,"
        . " COALESCE(SUM(CASE WHEN v.id IS NOT NULL AND v.starts_at_utc>=%s AND v.starts_at_utc<%s THEN 1 ELSE 0 END),0) upcoming_7d,"
        . " COALESCE(SUM(CASE WHEN v.id IS NOT NULL AND v.starts_at_utc>=%s AND v.starts_at_utc<%s THEN 1 ELSE 0 END),0) upcoming_14d,"
        . " COALESCE(SUM(CASE WHEN v.id IS NOT NULL AND v.starts_at_utc>=%s AND v.starts_at_utc<%s THEN 1 ELSE 0 END),0) upcoming_30d"
        . " FROM {$p}teachers t"
        . " LEFT JOIN {$p}teacher_availability_profiles p ON p.teacher_id=t.id AND p.status='active'"
        . " LEFT JOIN {$p}lessons l ON l.teacher_id=t.id AND l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL AND l.lifecycle_state='authorised'"
        . " LEFT JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL"
        . " WHERE {$teacherActive} GROUP BY t.id,p.timezone,t.timezone ORDER BY t.id LIMIT 201",
        array($now, $end7, $now, $end14, $now, $end30), 200
    );
    if ($canonicalByTeacher !== null) {
        foreach ($canonicalByTeacher as &$teacherRow) {
            $teacherRow['availability_timezone'] = $safeTimezone($teacherRow['availability_timezone'] ?? null);
        }
        unset($teacherRow);
    }
    [$legacyByTeacher, $legacyByTeacherTruncated] = $boundedRows(
        "SELECT t.id teacher_id,"
        . " COALESCE(SUM(CASE WHEN v.id IS NOT NULL AND v.starts_at_utc>=%s AND v.starts_at_utc<%s THEN 1 ELSE 0 END),0) upcoming_7d,"
        . " COALESCE(SUM(CASE WHEN v.id IS NOT NULL AND v.starts_at_utc>=%s AND v.starts_at_utc<%s THEN 1 ELSE 0 END),0) upcoming_14d,"
        . " COALESCE(SUM(CASE WHEN v.id IS NOT NULL AND v.starts_at_utc>=%s AND v.starts_at_utc<%s THEN 1 ELSE 0 END),0) upcoming_30d"
        . " FROM {$p}teachers t"
        . " LEFT JOIN {$p}lessons l ON l.teacher_id=t.id AND l.record_model='legacy_phase1' AND l.status='scheduled' AND l.archived_at IS NULL"
        . " LEFT JOIN {$p}lesson_schedule_versions v ON v.id=l.current_schedule_version_id AND v.lesson_id=l.id AND v.superseded_at IS NULL"
        . " WHERE {$teacherActive} GROUP BY t.id ORDER BY t.id LIMIT 201",
        array($now, $end7, $now, $end14, $now, $end30), 200
    );
    [$introByTeacher, $introByTeacherTruncated] = $boundedRows(
        "SELECT c.teacher_id,COUNT(*) total,"
        . " COALESCE(SUM(CASE WHEN c.starts_at_utc>=%s AND c.starts_at_utc<%s THEN 1 ELSE 0 END),0) upcoming_7d,"
        . " COALESCE(SUM(CASE WHEN c.starts_at_utc>=%s AND c.starts_at_utc<%s THEN 1 ELSE 0 END),0) upcoming_14d,"
        . " COALESCE(SUM(CASE WHEN c.starts_at_utc>=%s AND c.starts_at_utc<%s THEN 1 ELSE 0 END),0) upcoming_30d"
        . " FROM {$p}booking_request_confirmations c"
        . " WHERE c.state IN ({$activeIntroIn}) AND c.starts_at_utc>=%s"
        . " GROUP BY c.teacher_id ORDER BY c.teacher_id LIMIT 201",
        array($now, $end7, $now, $end14, $now, $end30, $now), 200
    );
    [$unsettledByCurrency, $unsettledReadOk] = $readOperationalRows(
        "SELECT o.currency,COUNT(*) total,"
        . " COALESCE(SUM(CASE WHEN o.due_at IS NOT NULL AND o.due_at<%s THEN 1 ELSE 0 END),0) overdue,"
        . " COALESCE(SUM(CASE WHEN o.due_at>=%s AND o.due_at<%s THEN 1 ELSE 0 END),0) due_7d,"
        . " COALESCE(SUM(CASE WHEN o.due_at>=%s AND o.due_at<%s THEN 1 ELSE 0 END),0) due_14d,"
        . " COALESCE(SUM(CASE WHEN o.due_at>=%s AND o.due_at<%s THEN 1 ELSE 0 END),0) due_30d,"
        . " COALESCE(SUM(o.amount_minor),0) amount_minor_total"
        . " FROM {$p}commercial_offer_obligations o"
        . " INNER JOIN {$p}commercial_offers f ON f.id=o.offer_id"
        . " LEFT JOIN {$p}commercial_obligation_settlements s ON s.obligation_id=o.id"
        . " WHERE s.id IS NULL AND f.state IN ('issued','accepted')"
        . " GROUP BY o.currency ORDER BY o.currency",
        array($now, $now, $end7, $now, $end14, $now, $end30)
    );
    $unsettledMapped = null;
    if ($unsettledReadOk) {
        $unsettledMapped = array();
        foreach ($unsettledByCurrency as $row) {
            if (!is_array($row)) continue;
            $unsettledMapped[] = array(
                'currency' => $safeCurrency($row['currency'] ?? null),
                'total' => (int) ($row['total'] ?? 0),
                'overdue' => (int) ($row['overdue'] ?? 0),
                'due_7d' => (int) ($row['due_7d'] ?? 0),
                'due_14d' => (int) ($row['due_14d'] ?? 0),
                'due_30d' => (int) ($row['due_30d'] ?? 0),
                'amount_minor_total' => (int) ($row['amount_minor_total'] ?? 0),
            );
        }
    }
    return array(
        'read_only' => true,
        'generated_at_utc' => $now,
        'windows' => array('now_utc' => $now, 'plus_7_days_utc' => $end7, 'plus_14_days_utc' => $end14, 'plus_30_days_utc' => $end30),
        'students' => array(
            'total_active' => $count("SELECT COUNT(*) FROM {$p}students s WHERE {$studentActive}"),
            'active_with_country_code_ir' => $count("SELECT COUNT(*) FROM {$p}students s WHERE {$studentActive} AND s.country_code='IR'"),
            'active_with_timezone_asia_tehran' => $count("SELECT COUNT(*) FROM {$p}students s WHERE {$studentActive} AND s.timezone='Asia/Tehran'"),
            'active_with_portal_principal' => $count("SELECT COUNT(*) FROM {$p}students s WHERE {$studentActive} AND EXISTS (SELECT 1 FROM {$p}student_principal_links l WHERE l.student_id=s.id AND l.status='active' AND l.active_slot=1 AND l.revoked_at IS NULL)"),
            'active_with_upcoming_canonical_lessons_7d' => $upcomingCanonicalStudentCount($end7),
            'active_with_upcoming_canonical_lessons_14d' => $upcomingCanonicalStudentCount($end14),
            'active_with_upcoming_canonical_lessons_30d' => $upcomingCanonicalStudentCount($end30),
            'active_by_country_code' => $studentsByCountry,
            'active_by_country_code_truncated' => $studentsByCountryTruncated,
            'active_by_timezone' => $studentsByTimezone,
            'active_by_timezone_truncated' => $studentsByTimezoneTruncated,
        ),
        'teachers' => array(
            'total_active' => $count("SELECT COUNT(*) FROM {$p}teachers t WHERE {$teacherActive}"),
            'active_with_availability_profile' => $count("SELECT COUNT(*) FROM {$p}teachers t WHERE {$teacherActive} AND EXISTS (SELECT 1 FROM {$p}teacher_availability_profiles p WHERE p.teacher_id=t.id AND p.status='active')"),
            'active_with_country_code_ir' => $count("SELECT COUNT(*) FROM {$p}teachers t WHERE {$teacherActive} AND t.country_code='IR'"),
            'active_with_timezone_asia_tehran' => $count("SELECT COUNT(*) FROM {$p}teachers t WHERE {$teacherActive} AND t.timezone='Asia/Tehran'"),
            'availability_timezone_counts' => $teacherAvailabilityTimezones,
            'availability_timezone_counts_truncated' => $teacherAvailabilityTimezonesTruncated,
            'active_with_upcoming_canonical_lessons_7d' => $upcomingCanonicalTeacherCount($end7),
            'active_with_upcoming_canonical_lessons_14d' => $upcomingCanonicalTeacherCount($end14),
            'active_with_upcoming_canonical_lessons_30d' => $upcomingCanonicalTeacherCount($end30),
            'upcoming_canonical_lessons_by_teacher' => $canonicalByTeacher,
            'upcoming_canonical_lessons_by_teacher_truncated' => $canonicalByTeacherTruncated,
            'upcoming_legacy_lessons_by_teacher' => $legacyByTeacher,
            'upcoming_legacy_lessons_by_teacher_truncated' => $legacyByTeacherTruncated,
            'upcoming_intro_confirmations_by_teacher' => $introByTeacher,
            'upcoming_intro_confirmations_by_teacher_truncated' => $introByTeacherTruncated,
        ),
        'scheduled_classes' => array(
            'canonical_7d' => $canonicalWindow($end7),
            'canonical_14d' => $canonicalWindow($end14),
            'canonical_30d' => $canonicalWindow($end30),
            'legacy_7d' => $legacyWindow($end7),
            'legacy_14d' => $legacyWindow($end14),
            'legacy_30d' => $legacyWindow($end30),
            'introductory_7d' => $confirmationWindow($end7),
            'introductory_14d' => $confirmationWindow($end14),
            'introductory_30d' => $confirmationWindow($end30),
            'active_intro_confirmation_states' => $activeIntroStates,
            'intro_booking_confirmation_states' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}booking_request_confirmations GROUP BY state ORDER BY state"),
            'intro_booking_request_states' => $safeGroupRows("SELECT lifecycle_status,resolution_state,COUNT(*) total FROM {$p}booking_requests GROUP BY lifecycle_status,resolution_state ORDER BY total DESC"),
            'open_intro_requests' => $count("SELECT COUNT(*) FROM {$p}booking_requests WHERE {$openRequestWhere}"),
        ),
        'expiry_and_deadline_processes' => array(
            'open_intro_requests_retention_due_7d' => $retentionCount($end7),
            'open_intro_requests_retention_due_14d' => $retentionCount($end14),
            'open_intro_requests_retention_due_30d' => $retentionCount($end30),
            'booking_allocation_offers' => $safeGroupRows("SELECT state,active_slot,COUNT(*) total FROM {$p}booking_allocation_offers GROUP BY state,active_slot ORDER BY state,active_slot"),
            'booking_allocation_offers_30d' => $allocationOfferWindow($end30),
            'commercial_offers_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}commercial_offers GROUP BY state ORDER BY state"),
            'commercial_offers_issued_expiring_7d' => $offerExpiryCount($end7),
            'commercial_offers_issued_expiring_14d' => $offerExpiryCount($end14),
            'commercial_offers_issued_expiring_30d' => $offerExpiryCount($end30),
            'commercial_offers_issued_past_expiry' => $count("SELECT COUNT(*) FROM {$p}commercial_offers WHERE state='issued' AND expires_at IS NOT NULL AND expires_at<=%s", array($now)),
            'continuation_reservations_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}canonical_continuation_reservations GROUP BY state ORDER BY state"),
            'active_continuation_reservations_expiring_7d' => $reservationExpiryCount($end7),
            'active_continuation_reservations_expiring_14d' => $reservationExpiryCount($end14),
            'active_continuation_reservations_expiring_30d' => $reservationExpiryCount($end30),
            'active_continuation_reservations_past_expiry' => $count("SELECT COUNT(*) FROM {$p}canonical_continuation_reservations WHERE state='active' AND expires_at<=%s", array($now)),
            'intro_payment_obligations_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}intro_payment_obligations GROUP BY state ORDER BY state"),
            'pending_intro_payment_obligations_past_due' => $count("SELECT COUNT(*) FROM {$p}intro_payment_obligations WHERE state='pending' AND payment_due_at IS NOT NULL AND payment_due_at<=%s", array($now)),
            'pending_intro_payment_obligations_due_7d' => $count("SELECT COUNT(*) FROM {$p}intro_payment_obligations WHERE state='pending' AND payment_due_at IS NOT NULL AND payment_due_at>=%s AND payment_due_at<%s", array($now, $end7)),
            'pending_intro_payment_obligations_due_14d' => $count("SELECT COUNT(*) FROM {$p}intro_payment_obligations WHERE state='pending' AND payment_due_at IS NOT NULL AND payment_due_at>=%s AND payment_due_at<%s", array($now, $end14)),
            'pending_intro_payment_obligations_due_30d' => $count("SELECT COUNT(*) FROM {$p}intro_payment_obligations WHERE state='pending' AND payment_due_at IS NOT NULL AND payment_due_at>=%s AND payment_due_at<%s", array($now, $end30)),
            'intro_checkout_sessions_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}intro_checkout_sessions GROUP BY state ORDER BY state"),
            'commercial_entitlements_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}commercial_entitlements GROUP BY state ORDER BY state"),
        ),
        'outstanding_payments_and_renewals' => array(
            'unsettled_obligations_by_currency' => $unsettledMapped,
            'recurring_enrolments_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}recurring_enrolments GROUP BY state ORDER BY state"),
            'renewal_cycles_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}renewal_cycles GROUP BY state ORDER BY state"),
            'active_renewal_cycles_charge_and_guarantee_windows' => $safeGroupRows(
                "SELECT state,COUNT(*) total,"
                . " COALESCE(SUM(CASE WHEN automatic_charge_at IS NOT NULL AND automatic_charge_at<%s THEN 1 ELSE 0 END),0) charge_due_or_overdue,"
                . " COALESCE(SUM(CASE WHEN automatic_charge_at>=%s AND automatic_charge_at<%s THEN 1 ELSE 0 END),0) charge_7d,"
                . " COALESCE(SUM(CASE WHEN guarantee_deadline_at IS NOT NULL AND guarantee_deadline_at<%s THEN 1 ELSE 0 END),0) guarantee_due_or_overdue,"
                . " COALESCE(SUM(CASE WHEN guarantee_deadline_at>=%s AND guarantee_deadline_at<%s THEN 1 ELSE 0 END),0) guarantee_7d"
                . " FROM {$p}renewal_cycles WHERE state NOT IN ('closed','lapsed','cancelled','term_bound') GROUP BY state ORDER BY state",
                array($now, $now, $end7, $now, $now, $end7)
            ),
        ),
        'notification_and_automation_queues' => array(
            'booking_request_student_notifications_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}booking_request_student_notifications GROUP BY state ORDER BY state"),
            'booking_allocation_notifications_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}booking_allocation_notifications GROUP BY state ORDER BY state"),
            'lesson_reschedule_notifications_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}lesson_reschedule_notifications GROUP BY state ORDER BY state"),
            'notification_rule_events_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}notification_rule_events GROUP BY state ORDER BY state"),
            'notification_rule_deliveries_by_state' => $safeGroupRows("SELECT state label,COUNT(*) total FROM {$p}notification_rule_deliveries GROUP BY state ORDER BY state"),
            'platform_outbox_by_status' => $safeGroupRows("SELECT status label,COUNT(*) total FROM {$p}platform_outbox GROUP BY status ORDER BY status"),
            'portal_notifications_total' => $count("SELECT COUNT(*) FROM {$p}portal_notifications"),
        ),
    );
})();
$out = array(
    'schema' => $schemaOptionValue,
    'schema_status' => $schemaOptionStatus,
    'build' => defined('DZN_PLATFORM_BUILD_ID') ? (string) DZN_PLATFORM_BUILD_ID : null,
    'platform_version' => defined('DZN_PLATFORM_VERSION') ? (string) DZN_PLATFORM_VERSION : null,
    'wordpress_version' => (string) get_bloginfo('version'),
    'php_version' => PHP_VERSION,
    'plugin_active' => in_array('delnavazan-platform/delnavazan-platform.php', (array) get_option('active_plugins', array()), true),
    'stylesheet' => (string) get_option('stylesheet'),
    'maintenance_mode' => (function (): string {
        if (!function_exists('wp_is_maintenance_mode')) return 'unknown';
        return wp_is_maintenance_mode() ? 'active' : 'inactive';
    })(),
    'notification_operational' => $notificationOperational,
    'runtime_compatibility' => $runtimeCompatibility,
    'backup_recovery' => $backupRecovery,
    'isolated_bootstrap' => array(
        'read_only' => true,
        'mode' => 'wp_cli_skip_plugins_themes_selective_class_definitions',
        'plugin_root_found' => $diagnosticPluginDir !== '',
        'plugin_bootstrap_file_read' => $diagnosticPluginBootstrapRead,
        'plugin_bootstrap_executed' => false,
        'runtime_hooks_observed' => false,
        'runtime_hooks_status' => 'unavailable_isolated_bootstrap',
        'wp_cron_execution_suppressed' => true,
    ),
    'migration_readiness' => $migrationReadiness,
    'teacher_role_integrity' => $teacherRoleIntegrity,
    'rollback_compatibility' => $rollbackCompatibility,
    'financial_operational' => $financialOperational,
    'operational_verification' => $operationalVerification,
    'emergency_continuity' => $emergencyContinuity,
    'business_continuity_impact' => $businessContinuityImpact,
    'admin_lesson_screen' => $adminLessonScreen,
    'replacement_actor' => $actorInfo($replacementActorId),
    'reschedule_actor' => $actorInfo($rescheduleActorId),
    'calendar_actor' => $actorInfo($calendarActorId),
    'projection_worker_ready' => $projectionWorkerReady,
    'google_oauth_configured' => $googleOAuthConfigured,
    'google_oauth_status' => $googleOAuthStatus,
    'replacement_workflow' => array(
        'proposals' => $group('lesson_reschedule_proposals', 'state'),
        'replacement_lessons' => $count('lessons', "record_model='canonical_term_lesson_v1' AND lesson_type='replacement' AND archived_at IS NULL"),
        'calendar_jobs' => $group('lesson_reschedule_calendar_jobs', 'state'),
        'failed_calendar_jobs' => $failedCalendarJobs,
        'stale_calendar_jobs' => $staleCalendarJobs,
        'notifications' => $group('lesson_reschedule_notifications', 'state'),
        'proposals_by_kind_state' => $proposalKindRows,
        'recent_calendar_projections' => array_map(static function (array $row): array {
            $row['event_reference_present'] = trim((string) ($row['event_digest'] ?? '')) !== '';
            $row['credential_expired'] = $row['credential_valid_until_utc'] !== null && strtotime((string) $row['credential_valid_until_utc'] . ' UTC') <= time() + 60;
            $row['join_reference_present'] = trim((string) ($row['join_secret_ciphertext'] ?? '')) !== '';
            $row['portal_join_ready'] = (string) ($row['projection_state'] ?? '') === 'verified' && $row['join_reference_present'];
            unset($row['event_digest'], $row['credential_valid_until_utc'], $row['join_secret_ciphertext']);
            return $row;
        }, $recentCalendarProjections),
        'recent_meeting_projections' => array_map(static function (array $row): array {
            $row['conference_reference_present'] = trim((string) ($row['conference_digest'] ?? '')) !== '';
            $row['join_reference_present'] = trim((string) ($row['join_uri_digest'] ?? '')) !== '';
            unset($row['conference_digest'], $row['join_uri_digest']);
            return $row;
        }, $recentMeetingProjections),
        'recent_calendar_jobs' => $recentCalendarJobs,
        'failed_calendar_detail' => array_map(static function (array $row) use ($wpdb, $p): array {
            $lessonId = (int) ($row['lesson_id'] ?? 0);
            $fromVersion = (int) ($row['from_schedule_version_id'] ?? 0);
            $toVersion = (int) ($row['to_schedule_version_id'] ?? 0);
            $row['to_applicable'] = (int) ($row['to_applicable'] ?? 0) === 1;
            $row['recoverable'] = (string) ($row['proposal_state'] ?? '') === 'accepted' && $row['to_applicable'] && $row['to_superseded'] === null;
            unset($row['to_superseded']);
            try {
                $applicable = \Delnavazan\Platform\Core\Application\ProviderIntegrationValidator::projectionApplicable($lessonId, $toVersion);
                $row['projection_applicable'] = !empty($applicable['applicable']);
                $row['projection_reason'] = $applicable['reason'] ?? null;
                $row['occurrence_aggregate_valid'] = \Delnavazan\Platform\Core\Application\ProviderIntegrationValidator::occurrenceAggregateValid($lessonId);
            } catch (\Throwable $e) {
                $row['projection_applicable'] = false;
                $row['projection_reason'] = 'projection_validation_exception';
                $row['occurrence_aggregate_valid'] = false;
            }
            $repository = new \Delnavazan\Platform\Core\Infrastructure\Repository\ProviderIntegrationRepository();
            $row['from_calendar_mapping_active'] = $repository->activeCalendarMapping($lessonId, $fromVersion) !== null;
            $toCalendar = $wpdb->get_row($wpdb->prepare("SELECT projection_state FROM {$p}provider_calendar_event_mappings WHERE lesson_id=%d AND schedule_version_id=%d ORDER BY id DESC LIMIT 1", $lessonId, $toVersion));
            $toMeeting = $wpdb->get_row($wpdb->prepare("SELECT projection_state FROM {$p}provider_meeting_mappings WHERE lesson_id=%d AND schedule_version_id=%d ORDER BY id DESC LIMIT 1", $lessonId, $toVersion));
            $teacherId = (int) $wpdb->get_var($wpdb->prepare("SELECT teacher_id FROM {$p}lessons WHERE id=%d", $lessonId));
            $connection = $wpdb->get_row($wpdb->prepare("SELECT id,connection_state,identity_state,active_slot FROM {$p}provider_connections WHERE provider_code='google_calendar' AND teacher_id=%d ORDER BY id DESC LIMIT 1", $teacherId));
            $credential = $connection ? $wpdb->get_row($wpdb->prepare("SELECT state,valid_until_utc FROM {$p}provider_credentials WHERE connection_id=%d ORDER BY id DESC LIMIT 1", (int) $connection->id)) : null;
            $row['to_calendar_mapping_state'] = $toCalendar === null ? null : (string) $toCalendar->projection_state;
            $row['to_meeting_mapping_state'] = $toMeeting === null ? null : (string) $toMeeting->projection_state;
            $row['teacher_connection_state'] = $connection === null ? null : (string) $connection->connection_state;
            $row['teacher_connection_identity_state'] = $connection === null ? null : (string) $connection->identity_state;
            $row['teacher_credential_state'] = $credential === null ? null : (string) $credential->state;
            $row['teacher_credential_expired'] = $credential !== null && $credential->valid_until_utc !== null && strtotime((string) $credential->valid_until_utc . ' UTC') <= time() + 60;
            return $row;
        }, $failedCalendarDetail),
    ),
    'meet_operational' => array(
        'read_only' => true,
        'flags' => $meetFlags,
        'worker' => array(
            'class_loaded' => class_exists($meetWorkerClass),
            'hook' => $meetHook,
            'hook_registered' => null,
            'hook_registration_status' => 'unavailable_isolated_bootstrap',
            'schedule_read_status' => $cronReadStatus,
            'scheduled' => $cronSupported ? ($meetOccurrences > 0) : null,
            'occurrences' => $cronSupported ? $meetOccurrences : null,
            'recurrence' => (!$cronSupported || $meetRecurrences === array()) ? null : implode(',', array_keys($meetRecurrences)),
            'next_run_utc' => (!$cronSupported || $meetNextRun === null) ? null : gmdate('Y-m-d H:i:s', (int) $meetNextRun),
            'cron_disabled' => defined('DISABLE_WP_CRON') ? (bool) DISABLE_WP_CRON : false,
            'health' => $meetWorkerHealth,
        ),
        'organizer_oauth' => $meetOrganizer,
        'attendance_actors' => $attendanceActorOperational,
        'code_probe' => $meetCodeProbe,
        'upcoming_probe' => $meetUpcomingProbe,
        'recording_configuration' => $meetRecordingConfiguration,
        'lessons' => $meetLessons,
        'booking_confirmation' => $meetBooking,
        'booking_recovery' => $bookingRecovery,
    ),
    'completed_052' => in_array('052_payment_plan_choice', (array) get_option('dzn_platform_completed_migrations', array()), true),
    'cron_disabled' => defined('DISABLE_WP_CRON') ? (bool) DISABLE_WP_CRON : false,
    'cron_read_status' => $cronReadStatus,
    'cron_recurrence_sanitized' => $cronSanitizedRecurrence,
    'cron_diagnostics' => $cronDiagnostics,
    'cron_hooks' => $hooks,
    'activation_jobs' => $group('post_intro_activation_jobs', 'state'),
    'failed_jobs' => $failedJobs,
    'latest_jobs' => $latestJobs,
    'preparation_states' => $group('post_intro_preparations', 'state'),
    'plan_choices' => $count('post_intro_plan_choices'),
    'attendance_cases' => $group('canonical_attendance_cases', 'state'),
    'attendance_conflicts' => $count('canonical_attendance_conflicts'),
    'teacher_availability_integrity' => $teacherAvailabilityIntegrity,
    'attendance_review_presentation' => $attendanceReviewPresentation,
    'payability' => array(
        'pending_total' => $count('finance_payability_evaluations', "disposition='pending' AND applicable_slot=1"),
        'presumed_completion_review' => $count('finance_payability_evaluations', "basis_code='presumed_completion_review' AND applicable_slot=1"),
    ),
    'canonical_lessons' => $canonicalLessons,
    'two_instalment_offers' => array(
        'total' => $count('commercial_offers', "plan_kind='two_instalments'"),
        'states' => $twoStates,
    ),
    'settlements' => $count('commercial_obligation_settlements'),
    'instalment_policy' => array(
        'present' => $policy !== null,
        'status' => $policy === null ? null : (string) $policy['status'],
        'policy_version' => $policy === null ? null : (int) $policy['policy_version'],
        'value_type' => $policy === null ? null : (string) $policy['value_type'],
        'configured' => $policy !== null && $policy['policy_value'] !== null,
        'effective_from' => $policy === null ? null : $policy['effective_from'],
    ),
    'stripe' => array(
        'account_id' => (int) ($stripe['account_id'] ?? 0),
        'execution_enabled' => !empty($stripe['execution_enabled']),
        'publishable_test_key' => $publishableTest,
        'secret_present' => !empty($stripe['secret']),
        'webhook_present' => !empty($stripe['webhook']),
        'test_environment_allowed' => $testEnvironmentAllowed,
        'test_activation_allowed' => $testActivationAllowed,
        'accounts' => $accounts,
    ),
);
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
