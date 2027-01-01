<?php
/**
 * Diagnostics failure honesty: real platform/notification/portal readers must preserve
 * failed reads as unavailable instead of healthy/empty/zero, while successful empty reads
 * remain genuinely healthy/zero. Individual upstream reads fail while their neighbours
 * succeed, and each consuming screen renders an explicit unavailable state.
 */
final class DznDiagReadFakeWpdb {
    public string $prefix = 'wp_';
    public string $usermeta = 'wp_usermeta';
    public string $last_error = '';
    public bool $fail_all = false;
    public bool $list_failure_as_false = false;
    public array $fail_patterns = array();
    public array $queries = array();
    public array $var_results = array();

    public function reset(): void {
        $this->fail_all = false;
        $this->list_failure_as_false = false;
        $this->fail_patterns = array();
        $this->queries = array();
        $this->var_results = array();
        $this->last_error = '';
    }

    public function failOn(string|array $patterns): void {
        $this->reset();
        $this->fail_patterns = is_array($patterns) ? array_values($patterns) : array($patterns);
    }

    public function prepare(string $sql, ...$args): string {
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$i, $args): string {
            $v = $args[$i++] ?? '';
            return $m[0] === '%d' ? (string) (int) $v : "'" . str_replace("'", "\\'", (string) $v) . "'";
        }, $sql);
    }

    private function matches(string $sql): bool {
        if ($this->fail_all) return true;
        foreach ($this->fail_patterns as $pattern) {
            if ($pattern !== '' && str_contains($sql, $pattern)) return true;
        }
        return false;
    }

    private function failList(): array|false {
        $this->last_error = 'diagnostic_query_failed';
        return $this->list_failure_as_false ? false : array();
    }

    public function get_results(string $sql, $output = null) {
        $this->queries[] = $sql;
        $this->last_error = '';
        if ($this->matches($sql)) return $this->failList();
        return array();
    }

    public function get_var(string $sql) {
        $this->queries[] = $sql;
        $this->last_error = '';
        if ($this->matches($sql)) { $this->last_error = 'diagnostic_query_failed'; return null; }
        if (str_contains($sql, 'SHOW TABLES LIKE') && preg_match("/SHOW TABLES LIKE '([^']+)'/", $sql, $m) === 1) return $m[1];
        foreach ($this->var_results as $pattern => $value) {
            if ($pattern !== '' && str_contains($sql, $pattern)) return $value;
        }
        return '0';
    }

    public function get_row(string $sql) {
        $this->queries[] = $sql;
        $this->last_error = '';
        if ($this->matches($sql)) { $this->last_error = 'diagnostic_query_failed'; return null; }
        return null;
    }

    public function get_col(string $sql) {
        $this->queries[] = $sql;
        $this->last_error = '';
        if ($this->matches($sql)) { $this->last_error = 'diagnostic_query_failed'; return false; }
        return array();
    }

    public function esc_like(string $text): string {
        return addcslashes($text, '_%\\');
    }
}
$GLOBALS['wpdb'] = new DznDiagReadFakeWpdb();
$GLOBALS['dzn_diag_schema_version'] = '67';

if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__, 2) . '/');
if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');
if (!defined('DZN_PLATFORM_SCHEMA_VERSION')) define('DZN_PLATFORM_SCHEMA_VERSION', '67');
if (!defined('DZN_PLATFORM_VERSION')) define('DZN_PLATFORM_VERSION', '0.1.0');
function current_user_can(string $capability): bool {
    $caps = $GLOBALS['dzn_diag_caps'] ?? null;
    if (!is_array($caps)) return true;
    return in_array($capability, $caps, true) || in_array('manage_options', $caps, true);
}
function is_user_logged_in(): bool { return true; }
function get_current_user_id(): int { return 1; }
function admin_url(string $path = ''): string { return 'https://example.test/wp-admin/' . ltrim($path, '/'); }
function add_query_arg(array $args, string $url): string {
    return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args);
}
function wp_timezone_string(): string { return 'Europe/London'; }
function get_option(string $key, $default = false) {
    if ($key === 'dzn_platform_schema_version') return $GLOBALS['dzn_diag_schema_version'] === null ? $default : $GLOBALS['dzn_diag_schema_version'];
    if ($key === 'dzn_platform_completed_migrations') return array('001_initial_core_schema');
    if ($key === 'dzn_booking_availability_policy') return array();
    return $default;
}
function get_transient(string $key) { return false; }
function set_transient(string $key, $value, int $ttl = 0): bool { return true; }
function delete_transient(string $key): bool { return true; }
function esc_html($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_url($value): string { return (string) $value; }
function wp_json_encode($value, int $flags = 0) { return json_encode($value, $flags); }
function sanitize_key($value): string { return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', (string) $value)); }
function wp_unslash($value) { return $value; }
function absint($value): int { return abs((int) $value); }
function selected($selected, $current = true, $echo = true): string {
    $result = (string) $selected === (string) $current ? ' selected="selected"' : '';
    if ($echo) echo $result;
    return $result;
}
function number_format_i18n($number, int $decimals = 0): string { return number_format((float) $number, $decimals); }
function wp_nonce_field($action = -1, $name = '_wpnonce', $referer = true, $echo = true): string { return ''; }
function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000000'; }
function wp_get_environment_type(): string { return 'testing'; }
function get_bloginfo(string $show = ''): string { return 'Delnavazan'; }
function home_url(string $path = ''): string { return 'https://example.test/' . ltrim($path, '/'); }
function site_url(string $path = ''): string { return 'https://example.test/' . ltrim($path, '/'); }
function wp_die($message = '', $title = '', $args = array()) { throw new RuntimeException('wp_die:' . (string) $message); }
function add_action(...$args): bool { return true; }

require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/CoreStatusRepository.php';
require_once dirname(__DIR__) . '/src/Core/Application/DiagnosticsService.php';
require_once dirname(__DIR__) . '/src/Portals/PortalRule.php';
require_once dirname(__DIR__) . '/src/Portals/PortalDiagnosticsService.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationRule.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationSupport.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationWorkflowRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationAttemptRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationOutboxRepository.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationDiagnosticsReadService.php';
require_once dirname(__DIR__) . '/src/Core/Application/SupportBundleService.php';
require_once dirname(__DIR__) . '/src/Core/Application/DiagnosticsReadService.php';
require_once dirname(__DIR__) . '/src/Core/Application/BookingAvailabilityPolicy.php';
require_once dirname(__DIR__) . '/src/Core/Application/AcademyClock.php';
require_once dirname(__DIR__) . '/src/Admin/Controller/AcademyOperationsController.php';
require_once dirname(__DIR__) . '/src/Admin/Controller/DiagnosticsController.php';
require_once dirname(__DIR__) . '/src/Admin/Controller/GeneralSettingsController.php';
require_once dirname(__DIR__) . '/src/Admin/Controller/PortalCapabilityController.php';
require_once dirname(__DIR__, 2) . '/theme/inc/operations.php';

use Delnavazan\Platform\Admin\Controller\AcademyOperationsController;
use Delnavazan\Platform\Admin\Controller\DiagnosticsController;
use Delnavazan\Platform\Admin\Controller\GeneralSettingsController;
use Delnavazan\Platform\Admin\Controller\PortalCapabilityController;
use Delnavazan\Platform\Core\Application\DiagnosticsReadService;
use Delnavazan\Platform\Core\Application\DiagnosticsService;
use Delnavazan\Platform\Core\Application\SupportBundleService;
use Delnavazan\Platform\Portals\PortalDiagnosticsService;

$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$indexRows = static function (array $report): array {
    $byKey = array();
    foreach ((array) $report['rows'] as $row) $byKey[($row['component'] ?? '') . '|' . ($row['label'] ?? '')] = $row;
    return $byKey;
};
$unavailable = static fn(array $rows, string $key): bool => ($rows[$key]['state'] ?? '') === 'unavailable' && ($rows[$key]['technical_code'] ?? '') === 'diagnostic_query_failed';
$render = static function (callable $call): string {
    ob_start();
    $call();
    return (string) ob_get_clean();
};

$wpdb = $GLOBALS['wpdb'];

/* 1. Every query fails: no real reader may collapse a failed read into healthy/empty/zero. */
$wpdb->reset();
$wpdb->fail_all = true;
$report = (new DiagnosticsReadService())->report('24h');
$byKey = $indexRows($report);
$fail($unavailable($byKey, 'Scheduled jobs|scheduled-jobs'), 'A failed outbox query must be unavailable, not healthy or zero');
$fail($unavailable($byKey, 'Exceptions|Recent operational exceptions'), 'A failed exception query must be unavailable, not clean');
$fail($unavailable($byKey, 'Notifications|notification-queues'), 'Failed notification diagnostics must not render as zero counts');
$fail($unavailable($byKey, 'Portal|Portal'), 'Failed portal diagnostics must be unavailable, not an empty healthy portal');
$fail($unavailable($byKey, 'Platform|site-build-schema'), 'Failed platform status must be unavailable, not attention-only');
$fail($unavailable($byKey, 'Providers|Google'), 'Failed Google projection read must be unavailable');
$fail($unavailable($byKey, 'Classroom|Classroom provisioning'), 'Failed classroom projection read must be unavailable');
$fail($unavailable($byKey, 'Teacher access|Teacher role integrity'), 'Failed teacher role read must be unavailable, not a consistent roster');
$fail(($report['errors_available'] ?? true) === false, 'Failed structured-error query must mark errors_available=false');
$fail(($report['errors'] ?? array()) === array(), 'Failed structured-error query must not fabricate rows');
$fail(array_key_exists('errors', (array) $report['summary']) && $report['summary']['errors'] === null, 'Failed structured-error count must be unknown/null, not zero');
$fail(($report['summary']['errors_available'] ?? true) === false, 'Summary must report structured-error availability');
$fail((int) ($report['summary']['unavailable'] ?? 0) >= 7, 'Failed reads must be counted as unavailable in the report summary');
$summaryText = (new DiagnosticsReadService())->supportSummary($report);
$fail(!str_contains($summaryText, 'No stuck scheduled job is visible'), 'Support summary must not claim no stuck job after a failed read');
$fail(str_contains($summaryText, 'Errors: unavailable'), 'Support summary must show the unknown error count as unavailable');
$fail(!str_contains((string) json_encode($report), 'exceptions_clear'), 'Failed exception summary must not use the clean technical code');
$bundle = (new SupportBundleService())->build($report);
$fail(array_key_exists('errors', $bundle['summary']) && $bundle['summary']['errors'] === null && ($bundle['summary']['errors_available'] ?? true) === false, 'Support bundle must preserve the unknown error count as null/unavailable');

/* 2. A successful empty read stays genuinely healthy/zero through every real reader. */
$wpdb->reset();
$okReport = (new DiagnosticsReadService())->report('24h');
$okByKey = $indexRows($okReport);
$fail(($okReport['errors_available'] ?? false) === true && ($okReport['errors'] ?? array()) === array(), 'Successful empty error read must stay available/empty');
$fail(($okReport['summary']['errors'] ?? 'x') === 0, 'Successful empty error read must report a genuine zero');
$fail(($okByKey['Exceptions|Recent operational exceptions']['state'] ?? '') === 'healthy', 'Successful empty exception read must remain healthy');
$fail(($okByKey['Portal|Portal']['state'] ?? '') === 'healthy', 'Successful empty portal read must remain healthy');
$fail(($okByKey['Notifications|notification-queues']['state'] ?? '') === 'healthy', 'Successful empty notification read must remain healthy');
$fail(($okByKey['Scheduled jobs|scheduled-jobs']['state'] ?? '') === 'healthy', 'Successful empty outbox read must remain healthy');
$fail(($okByKey['Platform|site-build-schema']['state'] ?? '') === 'healthy', 'Successful platform status read must remain healthy');
$fail(($okByKey['Teacher access|Teacher role integrity']['state'] ?? '') === 'healthy' && str_contains((string) ($okByKey['Teacher access|Teacher role integrity']['detail'] ?? ''), '0 missing the dzn_teacher role'), 'Successful empty teacher role read must remain healthy with genuine zero drift');
$fail(str_contains((new DiagnosticsReadService())->supportSummary($okReport), 'Errors: 0'), 'Support summary must show zero for a successful empty error read');
$okBundle = (new SupportBundleService())->build($okReport);
$fail(($okBundle['summary']['errors'] ?? 'x') === 0, 'Support bundle must keep zero for a successful empty error read');

/* 2b. Teacher role drift is surfaced as attention using aggregate counts only, and its failure is isolated. */
$wpdb->reset();
$wpdb->var_results = array(
    'NOT EXISTS' => '2',
    'FROM wp_dzn_teacher_principal_links l' => '3',
    'FROM wp_dzn_platform_audit_events WHERE occurred_at' => '7',
);
$roleReport = (new DiagnosticsReadService())->report('24h');
$roleByKey = $indexRows($roleReport);
$roleRow = $roleByKey['Teacher access|Teacher role integrity'] ?? array();
$fail(($roleRow['state'] ?? '') === 'attention' && ($roleRow['technical_code'] ?? '') === 'teacher_role_missing' && ($roleRow['severity'] ?? '') === 'warning', 'Teacher role drift must be surfaced as attention with teacher_role_missing');
$fail(str_contains((string) ($roleRow['detail'] ?? ''), '3 active teacher principal(s); 2 missing the dzn_teacher role; 7 role lifecycle audit event(s)') && str_contains((string) ($roleRow['detail'] ?? ''), 'Native WordPress role edits are not audited'), 'Teacher role detail must expose aggregate counts and audit limits only');
$roleSummary = (new DiagnosticsReadService())->supportSummary($roleReport);
$fail(str_contains($roleSummary, 'Teacher access | attention | 3 active teacher principal(s); 2 missing'), 'Support summary must include teacher role integrity state');
$wpdb->reset();
$wpdb->failOn('NOT EXISTS');
$isolatedRoleReport = (new DiagnosticsReadService())->report('24h');
$isolatedRoleRows = $indexRows($isolatedRoleReport);
$fail($unavailable($isolatedRoleRows, 'Teacher access|Teacher role integrity'), 'A failed teacher role query must be unavailable even while neighbouring reads succeed');
$fail(($isolatedRoleRows['Platform|site-build-schema']['state'] ?? '') === 'healthy', 'A failed teacher role query must not mask platform health');

/* 3. An isolated core-table count failure is unavailable and keeps the diagnostic reader fail-closed. */
$wpdb->failOn('COUNT(*) FROM wp_dzn_teachers');
$report = (new DiagnosticsReadService())->report('24h');
$byKey = $indexRows($report);
$fail($unavailable($byKey, 'Platform|site-build-schema'), 'A failed core table count must make platform diagnostics unavailable');
$fail(($byKey['Portal|Portal']['state'] ?? '') === 'healthy' && ($byKey['Notifications|notification-queues']['state'] ?? '') === 'healthy', 'Neighbouring reader success must remain proven when one core table count fails');
$fail(($report['errors_available'] ?? false) === true, 'Successful exception/error reads must stay available beside a failed core table count');
$thrown = null;
try { (new DiagnosticsService())->status(); } catch (Throwable $error) { $thrown = $error; }
$fail($thrown instanceof RuntimeException && $thrown->getMessage() === 'diagnostic_query_failed', 'DiagnosticsService must fail closed with diagnostic_query_failed when a core table count read fails');

/* 4. Notification reader failure paths are isolated after earlier reads in the same projection succeed. */
$notificationCases = array(
    'grouped state count' => array('fail' => 'FROM wp_dzn_notifications GROUP BY state', 'earlier' => ''),
    'workflow routing list' => array('fail' => 'FROM wp_dzn_notification_workflows ORDER BY id', 'earlier' => 'FROM wp_dzn_notifications GROUP BY state'),
    'active intent route lookup' => array('fail' => "notification_workflow_versions WHERE intent_key='", 'earlier' => 'FROM wp_dzn_notification_workflows ORDER BY id'),
    'later unregistered count' => array('fail' => 'COUNT(*) FROM wp_dzn_platform_outbox WHERE aggregate_type IN', 'earlier' => "notification_workflow_versions WHERE intent_key='"),
    'later scheduled backlog count' => array('fail' => 'scheduled_for<=', 'earlier' => 'COUNT(*) FROM wp_dzn_platform_outbox WHERE aggregate_type IN'),
    'expired lease list' => array('fail' => "SELECT * FROM wp_dzn_notification_attempts WHERE state='leased'", 'earlier' => 'scheduled_for<='),
);
foreach ($notificationCases as $label => $case) {
    $wpdb->failOn($case['fail']);
    $report = (new DiagnosticsReadService())->report('24h');
    $byKey = $indexRows($report);
    $fail($unavailable($byKey, 'Notifications|notification-queues'), 'Notification ' . $label . ' failure must render unavailable');
    $fail(($report['queues']['notifications'] ?? array()) === array(), 'Notification ' . $label . ' failure must not expose zero queue counts');
    $fail(($byKey['Platform|site-build-schema']['state'] ?? '') === 'healthy' && ($byKey['Portal|Portal']['state'] ?? '') === 'healthy', 'Notification ' . $label . ' failure must not mask neighbouring healthy reads');
    $failedIndex = null;
    foreach ($wpdb->queries as $index => $query) {
        if (str_contains($query, $case['fail'])) { $failedIndex = $index; break; }
    }
    $fail($failedIndex !== null, 'Notification ' . $label . ' failure did not execute the targeted query');
    if ($case['earlier'] !== '') {
        $beforeFailure = array_slice($wpdb->queries, 0, $failedIndex);
        $sawEarlier = false;
        foreach ($beforeFailure as $query) if (str_contains($query, $case['earlier'])) { $sawEarlier = true; break; }
        $fail($sawEarlier, 'Notification ' . $label . ' failure must follow the earlier successful read in the same projection');
    }
}
/* WordPress also returns false for some failed list reads: both shapes must fail closed. */
$wpdb->failOn('FROM wp_dzn_notifications GROUP BY state');
$wpdb->list_failure_as_false = true;
$report = (new DiagnosticsReadService())->report('24h');
$byKey = $indexRows($report);
$fail($unavailable($byKey, 'Notifications|notification-queues'), 'A false-returning notification count failure must also render unavailable');

/* 5. Portal summary fields fail independently and expose no synthetic placeholder values. */
$wpdb->failOn('FROM wp_dzn_portal_public_capabilities GROUP BY purpose,state');
$portal = (new PortalDiagnosticsService())->summary();
$fail(($portal['available'] ?? true) === false, 'A failed portal list read must mark the summary unavailable');
$fail(array_key_exists('capabilities_by_purpose_state', $portal) && $portal['capabilities_by_purpose_state'] === null, 'A failed portal list read must be null, not an empty success list');
$fail(($portal['expired_not_rotated'] ?? null) === 0, 'Later successful portal counts may remain their verified zero');
$report = (new DiagnosticsReadService())->report('24h');
$byKey = $indexRows($report);
$fail($unavailable($byKey, 'Portal|Portal'), 'A failed portal summary list must render the central portal row unavailable');
$fail(($byKey['Notifications|notification-queues']['state'] ?? '') === 'healthy', 'A failed portal summary list must not mask notifications');

$wpdb->failOn('SELECT COUNT(*) FROM wp_dzn_portal_access_denials');
$portal = (new PortalDiagnosticsService())->summary();
$fail(($portal['available'] ?? true) === false, 'A later failed portal count must mark the whole summary unavailable');
$fail(array_key_exists('access_denials', $portal) && $portal['access_denials'] === null, 'A failed portal count must be null, never a fabricated zero');
$fail(($portal['expired_not_rotated'] ?? null) === 0, 'Earlier successful portal counts must remain verified zeros');
$fail(in_array("SELECT COUNT(*) FROM wp_dzn_portal_access_denials", $wpdb->queries, true), 'The isolated portal count failure must be the query that failed');
$wpdb->failOn('FROM wp_dzn_portal_public_capabilities GROUP BY purpose,state');
$wpdb->list_failure_as_false = true;
$portal = (new PortalDiagnosticsService())->summary();
$fail(($portal['available'] ?? true) === false && $portal['capabilities_by_purpose_state'] === null, 'A false-returning portal list read must also be unavailable/null');

$wpdb->reset();
$portal = (new PortalDiagnosticsService())->summary();
$fail(($portal['available'] ?? false) === true, 'A successful empty portal summary must be available');
$fail($portal['capabilities_by_purpose_state'] === array() && $portal['expired_not_rotated'] === 0 && $portal['access_denials'] === 0, 'Successful empty portal reads must remain genuine empty/zero values');

/* 6. Consuming screens render the unavailable state instead of a false "not installed" or placeholder zero. */
$wpdb->failOn('COUNT(*) FROM wp_dzn_teachers');
$generalHtml = $render(static fn() => GeneralSettingsController::render());
$fail(str_contains($generalHtml, 'Unavailable — the recorded schema version matches this build'), 'General must report unavailable core table diagnostics when a count read fails');
$fail(str_contains($generalHtml, '<th scope="row">Schema version</th><td>67</td>'), 'General must keep the independently recorded schema version');
$fail(!str_contains($generalHtml, 'Not installed'), 'A failed core table read must never be reported as Not installed');
$wpdb->reset();
$healthyGeneral = $render(static fn() => GeneralSettingsController::render());
$fail(str_contains($healthyGeneral, 'Current — the platform schema and core tables are ready.'), 'A successful healthy status must still render Current');
$GLOBALS['dzn_diag_schema_version'] = null;
$wpdb->failOn('COUNT(*) FROM wp_dzn_teachers');
$missingGeneral = $render(static fn() => GeneralSettingsController::render());
$fail(!str_contains($missingGeneral, 'Not installed') && str_contains($missingGeneral, 'does not prove the database is not installed'), 'An absent schema option beside a failed read must be unavailable, not proven Not installed');
$GLOBALS['dzn_diag_schema_version'] = '67';

$wpdb->failOn('FROM wp_dzn_portal_public_capabilities c ORDER BY');
$portalHtml = $render(static fn() => PortalCapabilityController::render());
$fail(str_contains($portalHtml, 'Capability register unavailable.'), 'Portal Capabilities must report a failed register read as unavailable');
$fail(!str_contains($portalHtml, 'No capability rows are recorded.'), 'A failed register read must not render as a successful empty register');
$fail(str_contains($portalHtml, 'capabilities_by_purpose_state') && !str_contains($portalHtml, 'Portal diagnostics are unavailable.'), 'A failed register read must not hide a successful independent diagnostics summary');

$wpdb->failOn("WHERE state='active' AND expires_at<=UTC_TIMESTAMP()");
$portalHtml = $render(static fn() => PortalCapabilityController::render());
$fail(str_contains($portalHtml, 'Portal diagnostics are unavailable.'), 'Portal Capabilities must report a failed diagnostics summary as unavailable');
$fail(!str_contains($portalHtml, 'expired_not_rotated'), 'A failed diagnostics summary must not print placeholder counts');
$fail(str_contains($portalHtml, 'No capability rows are recorded.'), 'A failed diagnostics summary must keep the independently successful empty register honest');

$wpdb->reset();
$portalHtml = $render(static fn() => PortalCapabilityController::render());
$fail(str_contains($portalHtml, 'No capability rows are recorded.') && str_contains($portalHtml, 'capabilities_by_purpose_state'), 'Successful empty portal reads must show the genuine empty state and summary');
$fail(!str_contains($portalHtml, 'Capability register unavailable.') && !str_contains($portalHtml, 'Portal diagnostics are unavailable.'), 'Successful portal renders must not claim unavailable');

$wpdb->failOn("WHERE state='active' AND expires_at<=UTC_TIMESTAMP()");
$operations = dzn_theme_operations_diagnostics();
$fail(($operations['state'] ?? '') === 'unavailable' && ($operations['reason'] ?? '') === 'diagnostics_failed', 'The operations portal must not treat an unavailable summary as ok');
$wpdb->reset();
$operations = dzn_theme_operations_diagnostics();
$fail(($operations['state'] ?? '') === 'ok' && ($operations['summary']['available'] ?? false) === true, 'The operations portal must keep a successful available summary');

/* 7. The notification delivery register distinguishes a failed query from a successful empty result. */
$register = new ReflectionMethod(DiagnosticsController::class, 'renderNotificationRegister');
$register->setAccessible(true);
$wpdb->failOn('SELECT COUNT(*) FROM wp_dzn_notifications n WHERE');
$registerHtml = $render(static fn() => $register->invoke(null));
$fail(str_contains($registerHtml, 'The notification register is unavailable.'), 'A failed notification count must render the register unavailable');
$fail(!str_contains($registerHtml, 'No notification matches these filters.'), 'A failed notification count must not render an empty register');
$wpdb->failOn('SELECT n.id,n.intent_key');
$registerHtml = $render(static fn() => $register->invoke(null));
$fail(str_contains($registerHtml, 'The notification register is unavailable.'), 'A failed notification list after a successful count must render the register unavailable');
$fail(!str_contains($registerHtml, 'No notification matches these filters.'), 'A failed notification list must not render an empty register');
$wpdb->reset();
$registerHtml = $render(static fn() => $register->invoke(null));
$fail(str_contains($registerHtml, 'No notification matches these filters.') && !str_contains($registerHtml, 'The notification register is unavailable.'), 'A successful empty notification register must remain genuinely empty');

/* 8. Academy Overview and Diagnostics rendered failure/empty states stay honest. */
$overviewPending = new ReflectionMethod(AcademyOperationsController::class, 'pendingActions');
$overviewPending->setAccessible(true);
$overviewItems = new ReflectionMethod(AcademyOperationsController::class, 'pendingActionItems');
$overviewItems->setAccessible(true);
$pendingCache = new ReflectionProperty(AcademyOperationsController::class, 'pendingCache');
$pendingCache->setAccessible(true);
$introCache = new ReflectionProperty(AcademyOperationsController::class, 'introResponseCache');
$introCache->setAccessible(true);
$resetOverviewCaches = static function () use ($pendingCache, $introCache): void {
    $pendingCache->setValue(null, null);
    $introCache->setValue(null, null);
};
$GLOBALS['dzn_diag_caps'] = array('dzn_view_notification_authority');
$wpdb->failOn('FROM wp_dzn_notifications GROUP BY state');
$resetOverviewCaches();
$pendingItems = $overviewItems->invoke(null, array());
$notificationItem = null;
foreach ($pendingItems as $item) if (($item['label'] ?? '') === 'Notification delivery failures') $notificationItem = $item;
$fail(is_array($notificationItem) && ($notificationItem['available'] ?? true) === false && array_key_exists('count', $notificationItem) && $notificationItem['count'] === null, 'Overview notification item must carry available=false and an unknown null count on read failure');
$overviewFailure = $render(static function () use ($overviewPending): void {
    $overviewPending->invoke(null, array(), array('read_health' => array('status' => 'ok')));
});
$fail(str_contains($overviewFailure, 'Some attention sources could not be read'), 'Overview must render an unavailable notice when notification diagnostics fail');
$fail(str_contains($overviewFailure, 'Notification delivery failures') && str_contains($overviewFailure, 'Unavailable'), 'Overview must keep the failed notification card visible as unavailable');
$fail(!str_contains($overviewFailure, 'No administrator task is waiting in your work areas.'), 'A failed notification read must never render the Overview all-clear');
$wpdb->reset();
$resetOverviewCaches();
$overviewEmpty = $render(static function () use ($overviewPending): void {
    $overviewPending->invoke(null, array(), array('read_health' => array('status' => 'ok')));
});
$fail(str_contains($overviewEmpty, 'No administrator task is waiting in your work areas.'), 'A genuinely empty Overview must still render the all-clear');
$fail(!str_contains($overviewEmpty, 'Some attention sources could not be read') && !str_contains($overviewEmpty, 'Notification delivery failures'), 'A genuinely empty Overview must not show unavailable work');
$GLOBALS['dzn_diag_caps'] = null;

$notificationAttentionRenderer = new ReflectionMethod(DiagnosticsController::class, 'renderNotificationAttention');
$notificationAttentionRenderer->setAccessible(true);
$wpdb->failOn('FROM wp_dzn_notifications GROUP BY state');
$attentionFailure = $render(static fn() => $notificationAttentionRenderer->invoke(null));
$fail(str_contains($attentionFailure, 'Notification delivery diagnostics are unavailable.'), 'Notification attention must render an explicit unavailable message on read failure');
$fail(!str_contains($attentionFailure, 'retry_exhausted</code>'), 'Notification attention must not render failure classes as zero on read failure');
$wpdb->reset();
$attentionEmpty = $render(static fn() => $notificationAttentionRenderer->invoke(null));
$fail(str_contains($attentionEmpty, 'retry_exhausted') && str_contains($attentionEmpty, 'is-ok') && !str_contains($attentionEmpty, 'Notification delivery diagnostics are unavailable.'), 'Notification attention must render genuine zero counts on a successful empty read');

$errorsRenderer = new ReflectionMethod(DiagnosticsController::class, 'renderErrors');
$errorsRenderer->setAccessible(true);
$wpdb->failOn('FROM wp_dzn_operational_exceptions WHERE detected_at');
$errorsFailure = $render(static fn() => $errorsRenderer->invoke(null, '24h', '', 1));
$fail(str_contains($errorsFailure, 'Structured operational exceptions could not be read.'), 'Structured-error rendering must show an explicit unavailable message on read failure');
$fail(!str_contains($errorsFailure, 'No structured operational exception was recorded in this window.'), 'A failed structured-error read must not render an empty-window claim');
$wpdb->reset();
$errorsEmpty = $render(static fn() => $errorsRenderer->invoke(null, '24h', '', 1));
$fail(str_contains($errorsEmpty, 'No structured operational exception was recorded in this window.'), 'Genuine empty structured-error rendering must keep the empty-window message');
$fail(!str_contains($errorsEmpty, 'Structured operational exceptions could not be read.'), 'A genuine empty structured-error read must not claim unavailable');

echo "DiagnosticsReadService failure honesty unit passed\n";
