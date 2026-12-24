<?php
/**
 * DiagnosticsReadService: failed reads must be explicitly unavailable, never healthy/empty.
 */
final class DznDiagReadFailureWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $fail = true;
    public function get_results(string $sql): array {
        $this->last_error = $this->fail ? 'diagnostic_query_failed' : '';
        return array();
    }
    public function get_var(string $sql) {
        $this->last_error = $this->fail ? 'diagnostic_query_failed' : '';
        return $this->fail ? null : '0';
    }
    public function prepare(string $sql, ...$args): string { return $sql; }
}
$GLOBALS['wpdb'] = new DznDiagReadFailureWpdb();

if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__, 2) . '/');
function current_user_can(string $capability): bool { return true; }
function admin_url(string $path = ''): string { return 'https://example.test/wp-admin/' . ltrim($path, '/'); }
function get_option(string $key, $default = false) { return $default; }
function get_transient(string $key) { return false; }
function set_transient(string $key, $value, int $ttl = 0): bool { return true; }
function delete_transient(string $key): bool { return true; }

require_once dirname(__DIR__) . '/src/Core/Application/DiagnosticsReadService.php';

use Delnavazan\Platform\Core\Application\DiagnosticsReadService;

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

/* A successful empty read still yields a genuine zero and the normal empty-state codes. */
$GLOBALS['wpdb']->fail = false;
$okReport = (new DiagnosticsReadService())->report('24h');
$okByKey = array();
foreach ((array) $okReport['rows'] as $row) $okByKey[($row['component'] ?? '') . '|' . ($row['label'] ?? '')] = $row;
$fail(($okReport['errors_available'] ?? false) === true && ($okReport['errors'] ?? array()) === array(), 'Successful empty error read must stay available/empty');
$fail(($okReport['summary']['errors'] ?? 'x') === 0, 'Successful empty error read must report a genuine zero');
$fail(($okByKey['Exceptions|Recent operational exceptions']['state'] ?? '') === 'healthy', 'Successful empty exception read must remain healthy');
$fail(str_contains((new DiagnosticsReadService())->supportSummary($okReport), 'Errors: 0'), 'Support summary must show zero for a successful empty error read');

echo "DiagnosticsReadService failure honesty unit passed\n";
