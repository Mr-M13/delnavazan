<?php
/**
 * Worker health inventory unit coverage without WordPress database or cron runtime.
 * Options, hooks, schedules and pending aggregates are deterministic in-memory fakes.
 */
$GLOBALS['dzn_w_health_options'] = array();
$GLOBALS['dzn_w_health_actions'] = array();
$GLOBALS['dzn_w_health_scheduled'] = array();
$GLOBALS['dzn_w_health_shutdown'] = array();

final class DznWorkerHealthWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $counts = array();
    public array $oldest = array();
    public array $failTables = array();
    public function prepare(string $sql, ...$args): string { return $sql; }
    public function get_var(string $sql) {
        $this->last_error = '';
        $table = '';
        if (preg_match('/FROM\s+([A-Za-z0-9_]+)/', $sql, $match)) $table = $match[1];
        if (isset($this->failTables[$table])) {
            $this->last_error = 'query_failed';
            return null;
        }
        if (str_contains($sql, 'COUNT(*)')) return $this->counts[$table] ?? 0;
        return $this->oldest[$table] ?? null;
    }
}
$GLOBALS['wpdb'] = new DznWorkerHealthWpdb();

function get_option(string $key, $default = false) {
    return array_key_exists($key, $GLOBALS['dzn_w_health_options']) ? $GLOBALS['dzn_w_health_options'][$key] : $default;
}
function update_option(string $key, $value, $autoload = null): bool {
    $GLOBALS['dzn_w_health_options'][$key] = $value;
    return true;
}
function add_action(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): void {
    $GLOBALS['dzn_w_health_actions'][$hook][$priority][] = $callback;
}
function wp_next_scheduled(string $hook, array $args = array()) {
    return $GLOBALS['dzn_w_health_scheduled'][$hook] ?? false;
}
function current_user_can(string $capability): bool {
    return in_array($capability, array('dzn_view_diagnostics', 'manage_options'), true);
}
function get_users(array $args = array()): array { return array(); }
function user_can($user, string $capability): bool { return false; }
function get_current_user_id(): int { return 1; }

spl_autoload_register(static function (string $class): void {
    $prefix = 'Delnavazan\\Platform\\';
    if (!str_starts_with($class, $prefix)) return;
    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_readable($file)) require_once $file;
});

require_once dirname(__DIR__) . '/src/Core/Application/Diagnostics/WorkerHealthService.php';
require_once dirname(__DIR__) . '/src/Core/Application/Diagnostics/DiagnosticRegistry.php';

use Delnavazan\Platform\Core\Application\Diagnostics\DiagnosticRegistry;
use Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService;

$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$now = time();
$rowFor = static function (string $hook, ?int $at = null): array {
    $at = $at ?? time();
    foreach ((new WorkerHealthService())->inventory($at) as $row) if ($row['hook'] === $hook) return $row;
    throw new RuntimeException('worker row missing: ' . $hook);
};
$reset = static function (?int $installedAt = null) use ($now): void {
    foreach (array_keys($GLOBALS['dzn_w_health_options']) as $key) {
        if (str_starts_with($key, 'dzn_worker_health_')) unset($GLOBALS['dzn_w_health_options'][$key]);
    }
    if ($installedAt !== null) $GLOBALS['dzn_w_health_options'][WorkerHealthService::INSTALLED_OPTION] = $installedAt;
    $GLOBALS['dzn_w_health_scheduled'] = array();
    $GLOBALS['dzn_w_health_shutdown'] = array();
    $GLOBALS['wpdb']->counts = array();
    $GLOBALS['wpdb']->oldest = array();
    $GLOBALS['wpdb']->failTables = array();
};
$postHook = \Delnavazan\Platform\Integrations\PostIntroActivationWorker::HOOK;
$directHook = \Delnavazan\Platform\Integrations\DirectTermActivationWorker::HOOK;
$consentHook = \Delnavazan\Platform\Core\Application\ConsentLifecycleWorker::CRON_HOOK;

/* Registration instruments every recurring definition with start and completion wrappers. */
$GLOBALS['dzn_w_health_actions'] = array();
WorkerHealthService::register();
$definitions = WorkerHealthService::definitions();
$fail(count($definitions) >= 29, 'Expected every recurring worker in the inventory');
foreach ($definitions as $definition) {
    $hook = $definition['hook'];
    $fail(isset($GLOBALS['dzn_w_health_actions'][$hook][PHP_INT_MIN][0]), 'Missing start wrapper for ' . $hook);
    $fail(isset($GLOBALS['dzn_w_health_actions'][$hook][PHP_INT_MAX][0]), 'Missing completion wrapper for ' . $hook);
}
$fail((int) get_option(WorkerHealthService::INSTALLED_OPTION, 0) > 0, 'Registration must record the monitoring baseline');

/* Wrapper execution records a healthy completion with duration and per-hook isolation. */
$reset($now - 1000);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now + 120;
$GLOBALS['dzn_w_health_actions'][$postHook][PHP_INT_MIN][0]();
$running = $rowFor($postHook, time());
$fail($running['state'] === 'running', 'Started hook must be running, not healthy');
$GLOBALS['dzn_w_health_actions'][$postHook][PHP_INT_MAX][0]();
$healthy = $rowFor($postHook, time());
$fail($healthy['state'] === 'healthy', 'Completed hook must be healthy');
$fail($healthy['last_success_at'] !== null && $healthy['duration_ms'] !== null, 'Healthy row must expose last success and duration');
$fail(isset($GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $postHook]), 'Health evidence must live in the hook option');
$GLOBALS['dzn_w_health_scheduled'][$directHook] = $now + 120;
WorkerHealthService::begin($directHook, $now - 4);
WorkerHealthService::complete($directHook, $now);
$postAfter = $rowFor($postHook, $now);
$fail($postAfter['state'] === 'healthy' && $postAfter['last_success_at'] === $healthy['last_success_at'], 'One worker must not overwrite another worker record');

/* A shutdown before completion records an interrupted attempt, never a success. */
$reset($now - 1000);
$GLOBALS['dzn_w_health_scheduled'][$consentHook] = $now + 3600;
WorkerHealthService::begin($consentHook, $now - 2);
$token = (string) ($GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $consentHook]['running_token'] ?? '');
$fail($token !== '', 'Begin must issue a running token');
WorkerHealthService::interrupted($consentHook, $token, $now);
$interrupted = $rowFor($consentHook, $now);
$fail($interrupted['state'] === 'failed', 'Interrupted worker must be failed');
$fail($interrupted['last_error_code'] === 'worker_interrupted', 'Interrupted worker must identify the error code');
$fail($interrupted['consecutive_failures'] === 1, 'Interrupted worker must increment the failure streak');
$fail($interrupted['last_success_at'] === null, 'Interrupted worker must not claim a success');
WorkerHealthService::begin($consentHook, $now);
WorkerHealthService::complete($consentHook, $now + 1);
$recovered = $rowFor($consentHook, $now + 2);
$fail($recovered['state'] === 'healthy', 'A later completion must recover worker health');
$fail($recovered['last_error_code'] === '' && $recovered['consecutive_failures'] === 0, 'Recovery must clear the failure streak');
$fail($recovered['last_failure_at'] !== null, 'Recovery must retain the earlier failure evidence');
WorkerHealthService::interrupted($consentHook, $token, $now + 2);
$stillHealthy = $rowFor($consentHook, $now + 2);
$fail($stillHealthy['state'] === 'healthy', 'A stale shutdown callback must not fail a completed run');

/* Running past the bound is stalled; stale success and overdue schedule are distinct. */
$reset($now - 1000);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now + 120;
WorkerHealthService::begin($postHook, $now - 1000);
$fail($rowFor($postHook, $now)['state'] === 'stalled', 'Long-running worker must be stalled');
$reset($now - 10000);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now + 120;
WorkerHealthService::begin($postHook, $now - 5000);
WorkerHealthService::complete($postHook, $now - 4000);
$fail($rowFor($postHook, $now)['state'] === 'stale', 'Old success must be stale');
$reset($now - 10000);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now - 1000;
$fail($rowFor($postHook, $now)['state'] === 'overdue', 'Past-due scheduled run must be overdue');
$reset($now - 100);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now + 120;
$fail($rowFor($postHook, $now)['state'] === 'awaiting_first_run', 'Fresh scheduled worker must await its first run');
$fail($rowFor($postHook, $now)['next_scheduled_at'] === gmdate('Y-m-d H:i:s', $now + 120), 'Next schedule must be exposed in UTC');
$reset($now - 100000);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now + 120;
$fail($rowFor($postHook, $now)['state'] === 'overdue', 'A worker with no execution since monitoring baseline must be overdue');
$reset($now - 1000);
$fail($rowFor($postHook, $now)['state'] === 'not_scheduled', 'Unscheduled worker without evidence must be not_scheduled');
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now + 120;
WorkerHealthService::begin($postHook, $now - 10);
WorkerHealthService::complete($postHook, $now);
unset($GLOBALS['dzn_w_health_scheduled'][$postHook]);
$fail($rowFor($postHook, $now)['state'] === 'unscheduled', 'A previously running worker with no next schedule must be unscheduled');
$GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $postHook] = 'corrupt';
$corrupt = $rowFor($postHook, $now);
$fail($corrupt['state'] === 'unknown', 'Malformed health option must be unknown, never healthy');
$summary = (new WorkerHealthService())->summary($now);
$fail(in_array('post_intro.activation', $summary['attention_ids'], true), 'Corrupt worker must appear in attention identifiers');

/* Pending aggregates expose counts and oldest UTC work; unreadable queries are isolated. */
$reset($now - 1000);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now + 120;
WorkerHealthService::begin($postHook, $now - 10);
WorkerHealthService::complete($postHook, $now);
$oldest = gmdate('Y-m-d H:i:s', $now - 7200);
$GLOBALS['wpdb']->counts['wp_dzn_post_intro_activation_jobs'] = 3;
$GLOBALS['wpdb']->oldest['wp_dzn_post_intro_activation_jobs'] = $oldest;
$GLOBALS['wpdb']->counts['wp_dzn_direct_term_activation_jobs'] = 0;
$postRow = $rowFor($postHook, $now);
$fail($postRow['pending_count'] === 3 && $postRow['oldest_pending_at'] === $oldest, 'Pending count and oldest work must be reported');
$directRow = $rowFor($directHook, $now);
$fail($directRow['pending_count'] === 0 && $directRow['oldest_pending_at'] === null, 'Empty pending queue must report zero with no oldest');
$summary = (new WorkerHealthService())->summary($now);
$fail($summary['oldest_pending_at'] === $oldest && $summary['total_pending'] >= 3, 'Summary must aggregate pending work');
$GLOBALS['wpdb']->counts['wp_dzn_consent_processing_jobs'] = 9;
$GLOBALS['wpdb']->failTables['wp_dzn_consent_processing_jobs'] = true;
$consentRow = $rowFor($consentHook, $now);
$fail($consentRow['pending_readable'] === false && $consentRow['pending_count'] === null, 'Unreadable pending query must not become zero');
$failedSummary = (new WorkerHealthService())->summary($now);
$fail($failedSummary['pending_unreadable'] === 1 && in_array('consent.lifecycle', $failedSummary['pending_unreadable_ids'], true), 'Unreadable queue must be identified');
$GLOBALS['wpdb']->failTables = array();
$GLOBALS['wpdb']->counts = array();
$GLOBALS['wpdb']->oldest = array();

/* Diagnostic registry: healthy, degraded attention and stalled mapping. */
$reset($now - 1000);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now + 120;
WorkerHealthService::begin($postHook, $now - 10);
WorkerHealthService::complete($postHook, $now);
$registry = new DiagnosticRegistry();
$jobs = $registry->category('jobs');
$checkStates = array_column($jobs['checks'], 'state', 'id');
$fail(isset($checkStates['jobs.workers']), 'Diagnostics registry must expose jobs.workers');
$fail($checkStates['jobs.workers'] === 'healthy', 'Worker health check must be healthy with a healthy worker and no attention');
$GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $directHook] = 'corrupt';
$jobs = (new DiagnosticRegistry())->category('jobs');
$checkStates = array_column($jobs['checks'], 'state', 'id');
$fail($checkStates['jobs.workers'] === 'degraded', 'Unreadable worker evidence must degrade the diagnostic check');
$reset($now - 1000);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now + 120;
WorkerHealthService::begin($postHook, $now - 2000);
$jobs = (new DiagnosticRegistry())->category('jobs');
$checkStates = array_column($jobs['checks'], 'state', 'id');
$fail($checkStates['jobs.workers'] === 'failed', 'Stalled worker must fail the diagnostic check');

echo "Worker health unit passed\n";
