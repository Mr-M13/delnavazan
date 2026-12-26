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
