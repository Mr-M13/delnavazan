<?php
/**
 * DiagnosticsReadService: real platform/notification/portal readers must preserve
 * failed reads as unavailable instead of healthy/empty/zero, while successful empty
 * reads remain genuinely healthy/zero.
 */
final class DznDiagReadFakeWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $fail = true;
    public function prepare(string $sql, ...$args): string {
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$i, $args): string {
            $v = $args[$i++] ?? '';
            return $m[0] === '%d' ? (string) (int) $v : "'" . str_replace("'", "\\'", (string) $v) . "'";
        }, $sql);
    }
    public function get_results(string $sql) {
        if ($this->fail) { $this->last_error = 'diagnostic_query_failed'; return false; }
        $this->last_error = '';
        return array();
    }
    public function get_var(string $sql) {
        if ($this->fail) { $this->last_error = 'diagnostic_query_failed'; return null; }
        $this->last_error = '';
        if (str_contains($sql, 'SHOW TABLES LIKE') && preg_match("/SHOW TABLES LIKE '([^']+)'/", $sql, $m) === 1) return $m[1];
        return '0';
    }
    public function get_row(string $sql) {
        if ($this->fail) { $this->last_error = 'diagnostic_query_failed'; return null; }
        $this->last_error = '';
        return null;
    }
    public function get_col(string $sql) {
        if ($this->fail) { $this->last_error = 'diagnostic_query_failed'; return false; }
        $this->last_error = '';
        return array();
    }
}
$GLOBALS['wpdb'] = new DznDiagReadFakeWpdb();

if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__, 2) . '/');
if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');
if (!defined('DZN_PLATFORM_SCHEMA_VERSION')) define('DZN_PLATFORM_SCHEMA_VERSION', '66');
if (!defined('DZN_PLATFORM_VERSION')) define('DZN_PLATFORM_VERSION', '0.1.0');
function current_user_can(string $capability): bool { return true; }
function is_user_logged_in(): bool { return true; }
function admin_url(string $path = ''): string { return 'https://example.test/wp-admin/' . ltrim($path, '/'); }
function get_option(string $key, $default = false) {
    if ($key === 'dzn_platform_schema_version') return DZN_PLATFORM_SCHEMA_VERSION;
    if ($key === 'dzn_platform_completed_migrations') return array('001_initial_core_schema');
    return $default;
}
function get_transient(string $key) { return false; }
function set_transient(string $key, $value, int $ttl = 0): bool { return true; }
function delete_transient(string $key): bool { return true; }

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

use Delnavazan\Platform\Core\Application\DiagnosticsReadService;
use Delnavazan\Platform\Core\Application\SupportBundleService;

$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$report = (new DiagnosticsReadService())->report('24h');
$byKey = array();
foreach ((array) $report['rows'] as $row) $byKey[($row['component'] ?? '') . '|' . ($row['label'] ?? '')] = $row;
$unavailable = static fn(string $key): bool => ($byKey[$key]['state'] ?? '') === 'unavailable' && ($byKey[$key]['technical_code'] ?? '') === 'diagnostic_query_failed';
$fail($unavailable('Scheduled jobs|scheduled-jobs'), 'A failed outbox query must be unavailable, not healthy or zero');
$fail($unavailable('Exceptions|Recent operational exceptions'), 'A failed exception query must be unavailable, not clean');
$fail($unavailable('Notifications|notification-queues'), 'Failed notification diagnostics must not render as zero counts');
$fail($unavailable('Portal|Portal'), 'Failed portal diagnostics must be unavailable, not an empty healthy portal');
$fail($unavailable('Platform|site-build-schema'), 'Failed platform status must be unavailable, not attention-only');
$fail($unavailable('Providers|Google'), 'Failed Google projection read must be unavailable');
$fail($unavailable('Classroom|Classroom provisioning'), 'Failed classroom projection read must be unavailable');
$fail(($report['errors_available'] ?? true) === false, 'Failed structured-error query must mark errors_available=false');
$fail(($report['errors'] ?? array()) === array(), 'Failed structured-error query must not fabricate rows');
$fail(array_key_exists('errors', (array) $report['summary']) && $report['summary']['errors'] === null, 'Failed structured-error count must be unknown/null, not zero');
$fail(($report['summary']['errors_available'] ?? true) === false, 'Summary must report structured-error availability');
$fail((int) ($report['summary']['unavailable'] ?? 0) >= 7, 'Failed reads must be counted as unavailable in the report summary');
$summaryText = (new DiagnosticsReadService())->supportSummary($report);
$fail(!str_contains($summaryText, 'No stuck scheduled job is visible'), 'Support summary must not claim no stuck job after a failed read');
$fail(str_contains($summaryText, 'Errors: unavailable'), 'Support summary must show the unknown error count as unavailable');
$fail(!str_contains(json_encode($report), 'exceptions_clear'), 'Failed exception summary must not use the clean technical code');
$bundle = (new SupportBundleService())->build($report);
$fail(array_key_exists('errors', $bundle['summary']) && $bundle['summary']['errors'] === null && ($bundle['summary']['errors_available'] ?? true) === false, 'Support bundle must preserve the unknown error count as null/unavailable');

/* A successful empty read still yields genuine healthy/zero results from the real readers. */
$GLOBALS['wpdb']->fail = false;
$okReport = (new DiagnosticsReadService())->report('24h');
$okByKey = array();
foreach ((array) $okReport['rows'] as $row) $okByKey[($row['component'] ?? '') . '|' . ($row['label'] ?? '')] = $row;
$fail(($okReport['errors_available'] ?? false) === true && ($okReport['errors'] ?? array()) === array(), 'Successful empty error read must stay available/empty');
$fail(($okReport['summary']['errors'] ?? 'x') === 0, 'Successful empty error read must report a genuine zero');
$fail(($okByKey['Exceptions|Recent operational exceptions']['state'] ?? '') === 'healthy', 'Successful empty exception read must remain healthy');
$fail(($okByKey['Portal|Portal']['state'] ?? '') === 'healthy', 'Successful empty portal read must remain healthy');
$fail(($okByKey['Notifications|notification-queues']['state'] ?? '') === 'healthy', 'Successful empty notification read must remain healthy');
$fail(($okByKey['Scheduled jobs|scheduled-jobs']['state'] ?? '') === 'healthy', 'Successful empty outbox read must remain healthy');
$fail(($okByKey['Platform|site-build-schema']['state'] ?? '') === 'healthy', 'Successful platform status read must remain healthy');
$fail(str_contains((new DiagnosticsReadService())->supportSummary($okReport), 'Errors: 0'), 'Support summary must show zero for a successful empty error read');
$okBundle = (new SupportBundleService())->build($okReport);
$fail(($okBundle['summary']['errors'] ?? 'x') === 0, 'Support bundle must keep zero for a successful empty error read');

echo "DiagnosticsReadService failure honesty unit passed\n";
