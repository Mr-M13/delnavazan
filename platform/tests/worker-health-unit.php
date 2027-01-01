<?php
/**
 * Worker health inventory unit coverage without WordPress runtime.
 * Options, locks, hooks, schedules and seeded queue rows are deterministic in-memory fakes.
 */
if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');
if (!defined('OBJECT')) define('OBJECT', 'OBJECT');
$GLOBALS['dzn_w_health_options'] = array();
$GLOBALS['dzn_w_health_actions'] = array();
$GLOBALS['dzn_w_health_scheduled'] = array();
$GLOBALS['dzn_w_health_stale_notoptions'] = array();

function dzn_wh_split_top(string $expr, string $operator): array {
    $parts = array();
    $depth = 0;
    $quote = '';
    $start = 0;
    $length = strlen($expr);
    $opLength = strlen($operator);
    for ($i = 0; $i < $length; $i++) {
        $char = $expr[$i];
        if ($quote !== '') {
            if ($char === $quote) $quote = '';
            continue;
        }
        if ($char === "'" || $char === '"') { $quote = $char; continue; }
        if ($char === '(') { $depth++; continue; }
        if ($char === ')') { $depth--; continue; }
        if ($depth === 0 && substr($expr, $i, $opLength) === $operator) {
            $before = $i === 0 ? '' : $expr[$i - 1];
            $after = $i + $opLength >= $length ? '' : $expr[$i + $opLength];
            if (($before === ' ' || $before === ')') && ($after === ' ' || $after === '(')) {
                $parts[] = trim(substr($expr, $start, $i - $start));
                $i += $opLength - 1;
                $start = $i + 1;
            }
        }
    }
    $parts[] = trim(substr($expr, $start));
    return $parts;
}

function dzn_wh_outer_wraps(string $expr): bool {
    if ($expr === '' || $expr[0] !== '(' || substr($expr, -1) !== ')') return false;
    $depth = 0; $quote = '';
    for ($i = 0, $length = strlen($expr); $i < $length; $i++) {
        $char = $expr[$i];
        if ($quote !== '') { if ($char === $quote) $quote = ''; continue; }
        if ($char === "'" || $char === '"') { $quote = $char; continue; }
        if ($char === '(') $depth++;
        elseif ($char === ')') {
            $depth--;
            if ($depth === 0 && $i < $length - 1) return false;
        }
    }
    return $depth === 0;
}

function dzn_wh_matches(string $expr, array $row, string $nowUtc): bool {
    $expr = trim($expr);
    while (dzn_wh_outer_wraps($expr)) $expr = trim(substr($expr, 1, -1));
    $or = dzn_wh_split_top($expr, 'OR');
    if (count($or) > 1) { foreach ($or as $part) if (dzn_wh_matches($part, $row, $nowUtc)) return true; return false; }
    $and = dzn_wh_split_top($expr, 'AND');
    if (count($and) > 1) { foreach ($and as $part) if (!dzn_wh_matches($part, $row, $nowUtc)) return false; return true; }
    if (preg_match('/^([a-z0-9_]+)\s+IN\s*\((.*)\)$/is', $expr, $match)) {
        preg_match_all("/'([^']*)'/", $match[2], $quoted);
        return in_array((string) ($row[$match[1]] ?? ''), $quoted[1], true);
    }
    if (preg_match("/^([a-z0-9_]+)\s*=\s*'([^']*)'$/i", $expr, $match)) {
        return (string) ($row[$match[1]] ?? '') === $match[2];
    }
    if (preg_match('/^([a-z0-9_]+)\s+IS\s+NOT\s+NULL$/i', $expr, $match)) {
        return isset($row[$match[1]]) && $row[$match[1]] !== null && $row[$match[1]] !== '';
    }
    if (preg_match('/^([a-z0-9_]+)\s*<=\s*UTC_TIMESTAMP\(\)$/i', $expr, $match)) {
        $value = $row[$match[1]] ?? null;
        return $value !== null && $value !== '' && strcmp((string) $value, $nowUtc) <= 0;
    }
    if (preg_match("/^([a-z0-9_]+)\s*(<=|>=|<|>|=)\s*'([^']*)'$/i", $expr, $match)) {
        $value = (string) ($row[$match[1]] ?? '');
        return match ($match[2]) {
            '<=' => strcmp($value, $match[3]) <= 0,
            '>=' => strcmp($value, $match[3]) >= 0,
            '<' => strcmp($value, $match[3]) < 0,
            '>' => strcmp($value, $match[3]) > 0,
            default => $value === $match[3],
        };
    }
    return false;
}

final class DznWorkerHealthWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $tables = array();
    public array $failTables = array();
    public array $throwTables = array();
    public array $lockLog = array();
    public bool $lockAvailable = true;
    public array $waitingRows = array();
    public bool $waitingQueryFail = false;
    public bool $markerUpdateFail = false;
    public array $updates = array();
    public array $requestRows = array();
    public bool $requestLookupFail = false;
    public function prepare(string $sql, ...$args): string {
        foreach ($args as $arg) {
            $replacement = is_int($arg) ? (string) $arg : "'" . str_replace("'", "''", (string) $arg) . "'";
            $sql = preg_replace('/%[sd]/', $replacement, $sql, 1) ?? $sql;
        }
        return $sql;
    }
    private function tableName(string $sql): string {
        if (preg_match('/FROM\s+([A-Za-z0-9_]+)/i', $sql, $match)) return $match[1];
        return '';
    }
    private function failIfRequested(string $table): bool {
        if (isset($this->failTables[$table]) || isset($this->failTables['*'])) {
            $this->last_error = 'query_failed';
            return true;
        }
        return false;
    }
    public function query(string $sql) {
        $this->last_error = '';
        return true;
    }
    public function get_var(string $sql) {
        $this->last_error = '';
        if (str_contains($sql, 'GET_LOCK')) {
            $this->lockLog[] = 'acquire';
            return $this->lockAvailable ? '1' : null;
        }
        if (str_contains($sql, 'RELEASE_LOCK')) {
            $this->lockLog[] = 'release';
            return '1';
        }
        $table = $this->tableName($sql);
        if ($table === '') return null;
        if ($this->failIfRequested($table)) return null;
        $rows = $this->tables[$table] ?? array();
        $where = '';
        if (preg_match('/WHERE\s+(.+?)(?:\s+ORDER\s+BY|\s+GROUP\s+BY|\s+LIMIT|$)/is', $sql, $match)) $where = $match[1];
        $now = gmdate('Y-m-d H:i:s');
        $filtered = $where === '' ? $rows : array_values(array_filter($rows, static fn(array $row): bool => dzn_wh_matches($where, $row, $now)));
        if (str_contains(strtoupper($sql), 'COUNT(*)')) return count($filtered);
        if (str_contains(strtoupper($sql), 'MIN(CREATED_AT)')) {
            $oldest = null;
            foreach ($filtered as $row) {
                $created = (string) ($row['created_at'] ?? '');
                if ($created !== '' && ($oldest === null || strcmp($created, $oldest) < 0)) $oldest = $created;
            }
            return $oldest;
        }
        return null;
    }
    public function get_results(string $sql): array {
        $this->last_error = '';
        $table = $this->tableName($sql);
        if ($table === 'wp_dzn_lessons') {
            if (isset($this->throwTables[$table])) throw new RuntimeException('simulated read failure for ' . $table);
            if ($this->failIfRequested($table)) return array();
            return array();
        }
        if ($table === 'wp_dzn_booking_request_waiting_entries') {
            if ($this->waitingQueryFail) {
                $this->last_error = 'query_failed';
                return array();
            }
            return array_map(static function (array $row): object {
                return (object) array(
                    'id' => (string) ($row['id'] ?? ''),
                    'booking_request_id' => (string) ($row['booking_request_id'] ?? ''),
                    'retired_reason_code' => (string) ($row['retired_reason_code'] ?? ''),
                    'no_match_notify_at' => (string) ($row['no_match_notify_at'] ?? ''),
                );
            }, $this->waitingRows);
        }
        if ($table !== '' && isset($this->throwTables[$table])) throw new RuntimeException('simulated read failure for ' . $table);
        if (!preg_match('/SELECT\s+(.+?)\s+FROM\s+([A-Za-z0-9_]+)(?:\s+FORCE\s+INDEX\s*\([^)]+\))?\s+WHERE\s+(.+?)\s+ORDER\s+BY\s+.+?\s+LIMIT\s+(\d+)\s*$/is', $sql, $match)) {
            $this->last_error = 'query_failed';
            return array();
        }
        $columns = array_map('trim', explode(',', $match[1]));
        $table = $match[2];
        if ($this->failIfRequested($table)) return array();
        $predicate = $match[3];
        $limit = (int) $match[4];
        $now = gmdate('Y-m-d H:i:s');
        $rows = array_values(array_filter($this->tables[$table] ?? array(), static fn(array $row): bool => dzn_wh_matches($predicate, $row, $now)));
        $rows = array_slice($rows, 0, $limit);
        return array_map(static function (array $row) use ($columns): object {
            $projected = array();
            foreach ($columns as $column) $projected[$column] = (string) ($row[$column] ?? '');
            return (object) $projected;
        }, $rows);
    }
    public function get_row(string $sql, string $output = OBJECT) {
        $this->last_error = '';
        $table = $this->tableName($sql);
        if ($table !== '' && isset($this->throwTables[$table])) throw new RuntimeException('simulated read failure for ' . $table);
        if ($table === 'wp_dzn_finance_policies' || $table === 'wp_dzn_finance_statement_batch_runs') return null;
        if (!str_contains($sql, 'FROM wp_dzn_booking_requests r')) {
            $this->last_error = 'unexpected_get_row';
            return null;
        }
        if ($this->requestLookupFail) {
            $this->last_error = 'lookup_failed';
            return null;
        }
        if (preg_match('/WHERE\s+r\.id=(\d+)/', $sql, $match)) {
            $id = (int) $match[1];
            return $this->requestRows[$id] ?? null;
        }
        return null;
    }
    public function update(string $table, array $data, array $where): int|false {
        $this->last_error = '';
        $this->updates[] = array('table' => $table, 'data' => $data, 'where' => $where);
        if ($table !== 'wp_dzn_booking_request_waiting_entries') {
            $this->last_error = 'unexpected_update';
            return false;
        }
        if ($this->markerUpdateFail) {
            $this->last_error = 'marker_write_failed';
            return false;
        }
        $changed = 0;
        foreach ($this->waitingRows as $index => $row) {
            $matches = true;
            foreach ($where as $column => $value) {
                if ($value === null) {
                    if (array_key_exists($column, $row) && $row[$column] !== null && $row[$column] !== '') { $matches = false; break; }
                    if (!array_key_exists($column, $row)) continue;
                } elseif ((string) ($row[$column] ?? '') !== (string) $value) {
                    $matches = false;
                    break;
                }
            }
            if (!$matches) continue;
            foreach ($data as $column => $value) $this->waitingRows[$index][$column] = $value;
            $changed++;
        }
        return $changed;
    }
}
$GLOBALS['wpdb'] = new DznWorkerHealthWpdb();

function get_option(string $key, $default = false) {
    if (!empty($GLOBALS['dzn_w_health_stale_notoptions'][$key])) return $default;
    return array_key_exists($key, $GLOBALS['dzn_w_health_options']) ? $GLOBALS['dzn_w_health_options'][$key] : $default;
}
function update_option(string $key, $value, $autoload = null): bool {
    if (($GLOBALS['dzn_w_health_fail_update_option'] ?? '') !== '' && $key === $GLOBALS['dzn_w_health_fail_update_option']) return false;
    $GLOBALS['dzn_w_health_options'][$key] = $value;
    unset($GLOBALS['dzn_w_health_stale_notoptions'][$key]);
    return true;
}
function wp_cache_delete(string $key, string $group = 'options'): bool {
    if ($group === 'options' && $key === 'notoptions') $GLOBALS['dzn_w_health_stale_notoptions'] = array();
    return true;
}
function add_action(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): void {
    $GLOBALS['dzn_w_health_actions'][$hook][$priority][] = $callback;
}
function do_action(string $hook, ...$args): void {
    $entries = $GLOBALS['dzn_w_health_actions'][$hook] ?? array();
    ksort($entries);
    $callArgs = $args === array() ? array('') : $args;
    foreach ($entries as $callbacks) {
        foreach ($callbacks as $callback) call_user_func_array($callback, $callArgs);
    }
}
function wp_salt(string $scheme = ''): string { return 'dzn-worker-health-unit-salt-value'; }
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function wp_next_scheduled(string $hook, array $args = array()) {
    return $GLOBALS['dzn_w_health_scheduled'][$hook] ?? false;
}
function wp_get_environment_type(): string { return (string) ($GLOBALS['dzn_w_health_environment'] ?? 'local'); }
function apply_filters(string $hook, $value, ...$args) {
    if (array_key_exists($hook, $GLOBALS['dzn_w_health_filters'] ?? array())) return $GLOBALS['dzn_w_health_filters'][$hook];
    return $value;
}
function current_user_can(string $capability): bool {
    if (in_array($capability, array('dzn_view_finance_authority', 'dzn_manage_finance_statements'), true)) {
        return get_current_user_id() === 2;
    }
    return in_array($capability, array('dzn_view_diagnostics', 'manage_options'), true);
}
function get_users(array $args = array()): array { return array(); }
function user_can($user, string $capability): bool {
    $id = is_object($user) ? (int) ($user->ID ?? 0) : (int) $user;
    return $id === 2 && in_array($capability, array('dzn_view_finance_authority', 'dzn_manage_finance_statements'), true);
}
function get_userdata($userId) {
    if ((int) $userId === 2) return (object) array('ID' => 2, 'user_status' => 0);
    return false;
}
function get_current_user_id(): int { return (int) ($GLOBALS['dzn_w_health_current_user_id'] ?? 1); }
function wp_set_current_user(int $userId): int { $GLOBALS['dzn_w_health_current_user_id'] = $userId; return $userId; }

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
    foreach (array('dzn_monthly_statement_draft_enabled', 'dzn_monthly_statement_draft_actor') as $key) unset($GLOBALS['dzn_w_health_options'][$key]);
    if ($installedAt !== null) $GLOBALS['dzn_w_health_options'][WorkerHealthService::INSTALLED_OPTION] = $installedAt;
    $GLOBALS['dzn_w_health_scheduled'] = array();
    $GLOBALS['dzn_w_health_stale_notoptions'] = array();
    $GLOBALS['dzn_w_health_environment'] = 'local';
    $GLOBALS['dzn_w_health_filters'] = array();
    $GLOBALS['dzn_w_health_fail_update_option'] = '';
    $GLOBALS['dzn_w_health_current_user_id'] = 1;
    $GLOBALS['wpdb']->tables = array();
    $GLOBALS['wpdb']->failTables = array();
    $GLOBALS['wpdb']->throwTables = array();
    $GLOBALS['wpdb']->lockLog = array();
    $GLOBALS['wpdb']->lockAvailable = true;
    $GLOBALS['wpdb']->waitingRows = array();
    $GLOBALS['wpdb']->waitingQueryFail = false;
    $GLOBALS['wpdb']->markerUpdateFail = false;
    $GLOBALS['wpdb']->updates = array();
    $GLOBALS['wpdb']->requestRows = array();
    $GLOBALS['wpdb']->requestLookupFail = false;
};
$scheduleRequired = static function (int $at) use ($now): void {
    foreach (WorkerHealthService::definitions() as $definition) {
        if (!empty($definition['optional'])) continue;
        $GLOBALS['dzn_w_health_scheduled'][$definition['hook']] = $now + 60;
    }
};
$postHook = \Delnavazan\Platform\Integrations\PostIntroActivationWorker::HOOK;
$directHook = \Delnavazan\Platform\Integrations\DirectTermActivationWorker::HOOK;
$consentHook = \Delnavazan\Platform\Core\Application\ConsentLifecycleWorker::CRON_HOOK;
$lessonHook = \Delnavazan\Platform\Integrations\LessonRescheduleWorker::HOOK;
$stmtHook = \Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::HOOK;

/* Registration instruments every recurring definition, failure signal and optional worker. */
$GLOBALS['dzn_w_health_actions'] = array();
WorkerHealthService::register();
$definitions = WorkerHealthService::definitions();
$fail(count($definitions) === 32, 'Expected all 32 recurring plugin worker hooks in the inventory');
$hooks = array_column($definitions, 'hook');
$fail(in_array(\Delnavazan\Platform\Core\Application\PortalNotificationRecorder::RETENTION_HOOK, $hooks, true), 'Portal notification retention hook must be covered');
foreach ($definitions as $definition) {
    $hook = $definition['hook'];
    $fail(isset($GLOBALS['dzn_w_health_actions'][$hook][PHP_INT_MIN][0]), 'Missing start wrapper for ' . $hook);
    $fail(isset($GLOBALS['dzn_w_health_actions'][$hook][PHP_INT_MAX][0]), 'Missing completion wrapper for ' . $hook);
}
foreach (array('dzn_lesson_reschedule_notification_failed', 'dzn_lesson_reschedule_calendar_failed') as $failureAction) {
    $fail(isset($GLOBALS['dzn_w_health_actions'][$failureAction][10][0]), 'Missing failure signal listener: ' . $failureAction);
}
$definitionById = static function (string $id) use ($definitions): array {
    foreach ($definitions as $definitionId => $definition) if ((string) $definitionId === $id) return $definition;
    throw new RuntimeException('worker definition missing: ' . $id);
};
$fail(in_array('dzn_payment_event_retention_failed', $definitionById('finance.outbox_intent')['failure_actions'], true), 'Finance outbox health must subscribe payment-event retention failures');
$googleCalendarDefinition = $definitionById('google.calendar_projection');
$fail(!empty($googleCalendarDefinition['optional']) && !empty($googleCalendarDefinition['require_outcome']) && is_callable($googleCalendarDefinition['enabled'] ?? null), 'Google calendar projection must be optional, explicitly outcome-checked and gated by its enablement predicate');
$fail(in_array('dzn_google_calendar_projection_skipped', $googleCalendarDefinition['skipped_actions'], true) && in_array('dzn_google_calendar_projection_completed', $googleCalendarDefinition['success_actions'], true), 'Google calendar projection must map skip and completion actions');
$googleWorkspaceDefinition = $definitionById('google.workspace');
$fail(!empty($googleWorkspaceDefinition['optional']) && !empty($googleWorkspaceDefinition['require_outcome']) && is_callable($googleWorkspaceDefinition['enabled'] ?? null), 'Google Workspace must be optional, explicitly outcome-checked and gated by its enablement predicate');
$fail(in_array('dzn_meet_recording_retention_failed', $googleWorkspaceDefinition['failure_actions'], true) && in_array('dzn_meet_workspace_skipped', $googleWorkspaceDefinition['skipped_actions'], true) && in_array('dzn_meet_workspace_completed', $googleWorkspaceDefinition['success_actions'], true), 'Google Workspace must map retention failure, skip and completion actions');
$renewalDefinition = $definitionById('renewal.reminder');
$fail(!empty($renewalDefinition['optional']) && !empty($renewalDefinition['require_outcome']) && is_callable($renewalDefinition['enabled'] ?? null), 'Renewal reminders must be optional, explicitly outcome-checked and gated by scheduling enablement');
$fail(in_array('dzn_renewal_reminder_email_failed', $renewalDefinition['failure_actions'], true) && in_array('dzn_renewal_reminder_whatsapp_failed', $renewalDefinition['failure_actions'], true) && in_array('dzn_renewal_reminder_completed', $renewalDefinition['success_actions'], true), 'Renewal reminders must map channel failures and completion');
foreach (array('dzn_payment_event_retention_failed', 'dzn_meet_recording_retention_failed', 'dzn_meet_workspace_skipped', 'dzn_meet_workspace_completed', 'dzn_google_calendar_projection_skipped', 'dzn_google_calendar_projection_completed', 'dzn_renewal_reminder_email_failed', 'dzn_renewal_reminder_whatsapp_failed', 'dzn_renewal_reminder_completed') as $signalAction) {
    $fail(isset($GLOBALS['dzn_w_health_actions'][$signalAction][10][0]), 'Missing outcome signal listener: ' . $signalAction);
}
$fail((int) get_option(WorkerHealthService::INSTALLED_OPTION, 0) > 0, 'Registration must record the monitoring baseline');

/* Wrapper execution records healthy completion, duration, callback evidence and per-hook isolation. */
$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_actions'][$postHook][PHP_INT_MIN][0]();
$running = $rowFor($postHook, time());
$fail($running['state'] === 'running', 'Started hook must be running, not healthy');
$GLOBALS['dzn_w_health_actions'][$postHook][PHP_INT_MAX][0]();
$healthy = $rowFor($postHook, time());
$fail($healthy['state'] === 'healthy', 'Completed hook must be healthy');
$fail($healthy['last_success_at'] !== null && $healthy['last_callback_completed_at'] !== null && $healthy['duration_ms'] !== null, 'Healthy row must expose last success, callback completion and duration');
$fail($healthy['last_worker_outcome'] === 'success' && $healthy['last_error_code'] === '', 'Clean callback must have success worker outcome');
$tokenA = WorkerHealthService::begin($directHook, $now - 4);
WorkerHealthService::complete($directHook, $tokenA, $now);
$postAfter = $rowFor($postHook, $now);
$fail($postAfter['state'] === 'healthy' && $postAfter['last_success_at'] === $healthy['last_success_at'], 'One worker must not overwrite another worker record');
$fail(count($GLOBALS['wpdb']->lockLog) >= 8 && count(array_filter($GLOBALS['wpdb']->lockLog, static fn(string $entry): bool => $entry === 'release')) >= 4, 'Evidence writes must acquire and release the hook lock');

/* Two-request first creation: stale notoptions cache must not hide the first request's token. */
$reset($now - 100);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 5);
$optionKey = 'dzn_worker_health_' . $postHook;
$GLOBALS['dzn_w_health_stale_notoptions'][$optionKey] = true;
$tokenB = WorkerHealthService::begin($postHook, $now);
$storedBoth = $GLOBALS['dzn_w_health_options'][$optionKey] ?? array();
$fail(isset($storedBoth['active_runs'][$tokenA], $storedBoth['active_runs'][$tokenB]) && count($storedBoth['active_runs']) === 2, 'Locked read must clear notoptions cache and preserve both first-creation tokens');

/* A shutdown before completion records an interrupted attempt, never a success. */
$reset($now - 1000);
$scheduleRequired($now);
$token = WorkerHealthService::begin($consentHook, $now - 2);
WorkerHealthService::interrupted($consentHook, $token, $now);
$interrupted = $rowFor($consentHook, $now);
$fail($interrupted['state'] === 'failed', 'Interrupted worker must be failed');
$fail($interrupted['last_error_code'] === 'worker_interrupted', 'Interrupted worker must identify the error code');
$fail($interrupted['consecutive_failures'] === 1, 'Interrupted worker must increment the failure streak');
$fail($interrupted['last_success_at'] === null, 'Interrupted worker must not claim a success');
$token = WorkerHealthService::begin($consentHook, $now);
WorkerHealthService::complete($consentHook, $token, $now + 1);
$recovered = $rowFor($consentHook, $now + 2);
$fail($recovered['state'] === 'healthy', 'A later completion must recover worker health');
$fail($recovered['last_error_code'] === '' && $recovered['consecutive_failures'] === 0, 'Recovery must clear the active failure streak');
$fail($recovered['last_failure_at'] !== null, 'Recovery must retain the earlier failure evidence');
WorkerHealthService::interrupted($consentHook, $token, $now + 2);
$stillHealthy = $rowFor($consentHook, $now + 2);
$fail($stillHealthy['state'] === 'healthy', 'A stale shutdown callback must not fail a completed run');

/* Overlap: A starts, B starts, A completes, B is interrupted: failure stays visible and duration is A's. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 100);
$tokenB = WorkerHealthService::begin($postHook, $now - 50);
$overlap = $rowFor($postHook, $now - 40);
$fail($overlap['active_run_count'] === 2 && $overlap['state'] === 'running', 'Two overlapping invocations must remain separately active');
WorkerHealthService::complete($postHook, $tokenA, $now - 10);
$afterA = $rowFor($postHook, $now - 10);
$fail($afterA['state'] === 'running' && $afterA['active_run_count'] === 1, 'Completing A must leave B active instead of reporting healthy');
$fail($afterA['duration_ms'] === 90000, 'A duration must be measured from A start');
WorkerHealthService::interrupted($postHook, $tokenB, $now - 45);
$afterB = $rowFor($postHook, $now - 45);
$fail($afterB['state'] === 'failed', 'Interruption of B must not be erased by A completion');
$fail($afterB['last_failure_at'] !== null && $afterB['last_error_code'] === 'worker_interrupted', 'B interruption must record failure timestamp and code');
$fail($afterB['duration_ms'] === 90000, 'B interruption must not rewrite A duration');
$fail($afterB['last_success_at'] !== null, 'A historical success must remain visible with the B failure');
$fail($afterB['active_run_count'] === 0 && $afterB['consecutive_failures'] === 1, 'All overlapping runs must finalize cleanly');

/* Overlap completion order 1: B (newer) completes first, then A (older) finishes late. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 100);
$tokenB = WorkerHealthService::begin($postHook, $now - 50);
WorkerHealthService::complete($postHook, $tokenB, $now - 20);
$afterB = $rowFor($postHook, $now - 20);
$fail($afterB['state'] === 'running' && $afterB['active_run_count'] === 1 && $afterB['duration_ms'] === 30000, 'B completion must keep A active with B duration');
WorkerHealthService::complete($postHook, $tokenA, $now);
$afterBoth = $rowFor($postHook, $now);
$fail($afterBoth['state'] === 'healthy' && $afterBoth['active_run_count'] === 0, 'After both completions the worker must be healthy');
$fail($afterBoth['duration_ms'] === 30000 && $afterBoth['last_success_at'] === gmdate('Y-m-d H:i:s', $now - 20), 'Newer invocation B must remain current health and duration');
$fail($afterBoth['late_completions'] === 1 && $afterBoth['last_late_completion_outcome'] === 'success' && $afterBoth['last_late_completion_duration_ms'] === 100000, 'Older late completion must be retained separately as late evidence');

/* Overlap completion order 2: A completes first, then B; final duration belongs to B. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 100);
$tokenB = WorkerHealthService::begin($postHook, $now - 50);
WorkerHealthService::complete($postHook, $tokenA, $now - 10);
$afterA = $rowFor($postHook, $now - 10);
$fail($afterA['state'] === 'running' && $afterA['duration_ms'] === 90000, 'A completion must keep B active with A duration');
WorkerHealthService::complete($postHook, $tokenB, $now);
$afterBoth = $rowFor($postHook, $now);
$fail($afterBoth['state'] === 'healthy' && $afterBoth['duration_ms'] === 50000 && $afterBoth['last_success_at'] === gmdate('Y-m-d H:i:s', $now), 'B completion must leave healthy state with B duration');

/* Overlap interruption by newer B determines current health; older A success is late evidence only. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 100);
$tokenB = WorkerHealthService::begin($postHook, $now - 50);
WorkerHealthService::interrupted($postHook, $tokenB, $now - 30);
$whileRunning = $rowFor($postHook, $now - 30);
$fail($whileRunning['state'] === 'running' && $whileRunning['active_run_count'] === 1 && $whileRunning['last_failure_at'] !== null, 'Interrupting one overlapping run must keep the other running with failure retained');
WorkerHealthService::complete($postHook, $tokenA, $now);
$afterRecovery = $rowFor($postHook, $now);
$fail($afterRecovery['state'] === 'failed' && $afterRecovery['last_failure_error_code'] === 'worker_interrupted' && $afterRecovery['last_error_code'] === 'worker_interrupted', 'Newer interrupted invocation must remain current health');
$fail($afterRecovery['last_success_at'] === null && $afterRecovery['consecutive_failures'] === 1 && $afterRecovery['late_completions'] === 1 && $afterRecovery['last_late_completion_outcome'] === 'success', 'Older success must be retained as late evidence without clearing newer failure');

/* A starts, B starts and fails, then A succeeds before timeout: newer B failure remains current. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 100);
add_action($postHook, static function (): void { do_action('dzn_post_intro_activation_failed', 'RuntimeException'); }, 10, 0);
do_action($postHook);
unset($GLOBALS['dzn_w_health_actions'][$postHook][10]);
WorkerHealthService::complete($postHook, $tokenA, $now + 5);
$beforeTimeout = $rowFor($postHook, $now + 5);
$fail($beforeTimeout['state'] === 'failed' && $beforeTimeout['consecutive_failures'] === 1 && $beforeTimeout['last_error_code'] === 'dzn_post_intro_activation_failed' && $beforeTimeout['last_success_at'] === null, 'Older success before timeout must not clear newer failure or reset the streak');
$fail($beforeTimeout['late_completions'] === 1 && $beforeTimeout['last_late_completion_outcome'] === 'success' && $beforeTimeout['last_late_completion_at'] === gmdate('Y-m-d H:i:s', $now + 5) && $beforeTimeout['last_late_completion_duration_ms'] > 0, 'Older pre-timeout success must be preserved separately as late completion evidence');

/* A times out, B succeeds, then A shutdown callback runs: newer B success remains current. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 1000);
do_action($postHook);
$afterB = $rowFor($postHook, $now + 1);
$fail($afterB['state'] === 'healthy' && $afterB['active_run_count'] === 0 && $afterB['timed_out_run_count'] === 1 && $afterB['last_failure_error_code'] === 'worker_abandoned', 'Newer successful run must recover health while retaining timed-out evidence');
WorkerHealthService::interrupted($postHook, $tokenA, $now + 5);
$afterOlderShutdown = $rowFor($postHook, $now + 5);
$fail($afterOlderShutdown['state'] === 'healthy' && $afterOlderShutdown['last_success_at'] === $afterB['last_success_at'] && $afterOlderShutdown['consecutive_failures'] === 0 && $afterOlderShutdown['last_error_code'] === '', 'Older shutdown callback must not flip newer recovered worker to failed');
$fail($afterOlderShutdown['timed_out_run_count'] === 0 && $afterOlderShutdown['late_interruptions'] === 1 && $afterOlderShutdown['last_late_interruption_at'] === gmdate('Y-m-d H:i:s', $now + 5) && $afterOlderShutdown['last_late_interruption_error_code'] === 'worker_interrupted', 'Older interruption must be preserved separately as late interruption evidence');

/* A starts, B starts and succeeds, then A crosses timeout: older timeout remains historical evidence. */
$reset($now - 1000);
$scheduleRequired($now);
$aStart = $now - 901;
$bStart = $now - 881;
$bComplete = $now - 880;
$tokenA = WorkerHealthService::begin($postHook, $aStart);
$tokenB = WorkerHealthService::begin($postHook, $bStart);
WorkerHealthService::complete($postHook, $tokenB, $bComplete);
$bCurrent = $rowFor($postHook, $bComplete);
$fail($bCurrent['state'] === 'running' && $bCurrent['last_success_at'] === gmdate('Y-m-d H:i:s', $bComplete), 'B success must be recorded while older A is still active');
$afterTimeout = $rowFor($postHook, $now);
$fail($afterTimeout['state'] === 'healthy' && $afterTimeout['last_success_at'] === gmdate('Y-m-d H:i:s', $bComplete) && $afterTimeout['consecutive_failures'] === 0 && $afterTimeout['last_error_code'] === '' && $afterTimeout['last_failure_at'] === null, 'Older timeout must not overwrite newer success or increment failure streak');
$fail($afterTimeout['timed_out_run_count'] === 1 && $afterTimeout['late_failures'] === 1 && $afterTimeout['last_late_failure_at'] === gmdate('Y-m-d H:i:s', $aStart + WorkerHealthService::STALL_AFTER_SECONDS) && $afterTimeout['last_late_failure_error_code'] === 'worker_abandoned', 'Older timeout must be preserved as historical late failure evidence');

/* Active-run eviction must also respect invocation order and preserve older failures historically. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 10);
$tokenB = WorkerHealthService::begin($postHook, $now - 5);
WorkerHealthService::complete($postHook, $tokenB, $now - 4);
$optionKeyEvict = 'dzn_worker_health_' . $postHook;
$seeded = $GLOBALS['dzn_w_health_options'][$optionKeyEvict];
for ($i = 0; $i < WorkerHealthService::MAX_ACTIVE_RUNS - 1; $i++) {
    $seeded['active_runs'][sprintf('%024x', 5000 + $i)] = array('started_at' => $now - 10, 'order' => 0, 'failure_code' => '', 'failure_at' => 0, 'skip_code' => '', 'noop_code' => '', 'success_seen' => false);
}
$GLOBALS['dzn_w_health_options'][$optionKeyEvict] = $seeded;
WorkerHealthService::begin($postHook, $now);
$evictedStored = $GLOBALS['dzn_w_health_options'][$optionKeyEvict];
$fail(count($evictedStored['active_runs'] ?? array()) === WorkerHealthService::MAX_ACTIVE_RUNS && ($evictedStored['last_outcome'] ?? '') === 'success' && (int) ($evictedStored['consecutive_failures'] ?? 0) === 0 && (int) ($evictedStored['late_failures'] ?? 0) === 1 && ($evictedStored['last_late_failure_error_code'] ?? '') === 'worker_active_run_bound', 'Older active-run eviction must not overwrite newer success and must retain historical failure evidence');

/* Same-second invocations receive stable per-hook order; older completion cannot clear newer interruption. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now);
$tokenB = WorkerHealthService::begin($postHook, $now);
$storedSameSecond = $GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $postHook];
$orders = array_values(array_map(static fn(array $run): int => (int) ($run['order'] ?? 0), $storedSameSecond['active_runs'] ?? array()));
$fail(count($orders) === 2 && count(array_unique($orders)) === 2, 'Same-second invocations must receive distinct stable order values under the hook lock');
WorkerHealthService::interrupted($postHook, $tokenB, $now);
WorkerHealthService::complete($postHook, $tokenA, $now + 1);
$sameSecond = $rowFor($postHook, $now + 1);
$fail($sameSecond['state'] === 'failed' && $sameSecond['consecutive_failures'] === 1 && $sameSecond['last_error_code'] === 'worker_interrupted' && $sameSecond['last_success_at'] === null, 'Same-second older completion must not clear newer interruption');
$fail($sameSecond['late_completions'] === 1 && $sameSecond['last_late_completion_outcome'] === 'success' && $sameSecond['last_late_completion_at'] === gmdate('Y-m-d H:i:s', $now + 1) && $sameSecond['last_late_completion_duration_ms'] === 1000, 'Same-second older completion must be preserved as late evidence');

/* Controlled failure signals: the real LessonRescheduleWorker catches both dispatch failures and returns normally. */
$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['wpdb']->throwTables['wp_dzn_lesson_reschedule_notifications'] = true;
$GLOBALS['wpdb']->throwTables['wp_dzn_lesson_reschedule_calendar_jobs'] = true;
add_action($lessonHook, array(\Delnavazan\Platform\Integrations\LessonRescheduleWorker::class, 'run'), 10, 0);
do_action($lessonHook);
unset($GLOBALS['dzn_w_health_actions'][$lessonHook][10]);
$failedLesson = $rowFor($lessonHook, time());
$fail($failedLesson['state'] === 'failed', 'Both real LessonRescheduleWorker dispatch failures must fail the worker even when hook returns');
$fail($failedLesson['last_callback_completed_at'] !== null, 'Returned callback must still record callback completion separately');
$fail($failedLesson['last_worker_outcome'] === 'failed' && $failedLesson['last_success_at'] === null, 'Failed worker outcome must not claim success');
$fail($failedLesson['last_error_code'] === 'dzn_lesson_reschedule_notification_failed', 'Failure signal code must be retained');
$fail(str_contains($failedLesson['detail'], 'callback returned'), 'Failure evidence must distinguish callback return from worker outcome');
$GLOBALS['wpdb']->throwTables = array();
$cleanToken = WorkerHealthService::begin($lessonHook, time());
WorkerHealthService::complete($lessonHook, $cleanToken, time() + 1);
$recoveredLesson = $rowFor($lessonHook, time() + 2);
$fail($recoveredLesson['state'] === 'healthy' && $recoveredLesson['last_failure_at'] !== null, 'A clean later run must recover while retaining failure history');

/* Real no-match WhatsApp worker: exercise its actual zero-argument WordPress hook registration. */
$noMatchHook = \Delnavazan\Platform\Integrations\BookingNoMatchWhatsAppWorker::HOOK;
update_option('dzn_notification_event_channels', array('booking.no_match.student' => array('whatsapp' => true)), false);
(new \Delnavazan\Platform\Core\Application\IntegrationSettingsService())->save('whatsapp', array(
    'app_id' => 'unit-app',
    'business_account_id' => 'unit-waba',
    'phone_number_id' => 'unit-phone',
    'access_token' => 'unit-access-token',
    'app_secret' => 'unit-app-secret',
    'verify_token' => 'unit-verify-token',
));
unset($GLOBALS['dzn_w_health_actions'][$noMatchHook][10]);
\Delnavazan\Platform\Integrations\BookingNoMatchWhatsAppWorker::register();
$fail(isset($GLOBALS['dzn_w_health_actions'][$noMatchHook][10][0]) && is_callable($GLOBALS['dzn_w_health_actions'][$noMatchHook][10][0]), 'No-match worker must register through the actual hook');

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['wpdb']->waitingRows = array();
$noMatchFailures = array();
add_action('dzn_booking_no_match_failed', static function (...$args) use (&$noMatchFailures): void { $noMatchFailures[] = $args; }, 20, 2);
do_action($noMatchHook);
unset($GLOBALS['dzn_w_health_actions']['dzn_booking_no_match_failed'][20]);
$noMatchEmpty = $rowFor($noMatchHook, time());
$fail($noMatchFailures === array(), 'Empty no-match queue must emit no failure signal');
$fail($noMatchEmpty['state'] === 'healthy' && $noMatchEmpty['last_worker_outcome'] === 'success' && $noMatchEmpty['last_error_code'] === '', 'Actual no-argument hook registration must execute an empty no-match queue without TypeError and stay healthy');
$noMatchEmptyResult = \Delnavazan\Platform\Integrations\BookingNoMatchWhatsAppWorker::run();
$fail(is_array($noMatchEmptyResult) && $noMatchEmptyResult['errors'] === 0 && $noMatchEmptyResult['examined'] === 0, 'Empty no-match queue must return clean counts');

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['wpdb']->waitingQueryFail = true;
$noMatchFailures = array();
add_action('dzn_booking_no_match_failed', static function (...$args) use (&$noMatchFailures): void { $noMatchFailures[] = $args; }, 20, 2);
do_action($noMatchHook);
unset($GLOBALS['dzn_w_health_actions']['dzn_booking_no_match_failed'][20]);
$noMatchQueryFailed = $rowFor($noMatchHook, time());
$fail($noMatchFailures === array(array(0, 'waiting_query_failed')), 'Failed waiting query must emit its failure signal');
$fail($noMatchQueryFailed['state'] === 'failed' && $noMatchQueryFailed['last_worker_outcome'] === 'failed' && $noMatchQueryFailed['last_error_code'] === 'dzn_booking_no_match_failed' && $noMatchQueryFailed['last_success_at'] === null, 'Failed no-match waiting query through the registered hook must fail the worker instead of reporting green');
$noMatchQueryResult = \Delnavazan\Platform\Integrations\BookingNoMatchWhatsAppWorker::run();
$fail(is_array($noMatchQueryResult) && $noMatchQueryResult['errors'] === 1 && $noMatchQueryResult['examined'] === 0, 'Failed no-match waiting query must increment errors and examine nothing');

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['wpdb']->waitingRows = array(array('id' => 901, 'booking_request_id' => 9201, 'retired_reason_code' => 'terminal_offer_window_closed', 'state' => 'waiting', 'no_match_notify_at' => gmdate('Y-m-d H:i:s', $now - 100), 'no_match_notified_at' => null));
$GLOBALS['wpdb']->requestLookupFail = true;
$noMatchFailures = array();
add_action('dzn_booking_no_match_failed', static function (...$args) use (&$noMatchFailures): void { $noMatchFailures[] = $args; }, 20, 2);
do_action($noMatchHook);
unset($GLOBALS['dzn_w_health_actions']['dzn_booking_no_match_failed'][20]);
$noMatchLookupFailed = $rowFor($noMatchHook, time());
$fail($noMatchFailures === array(array(9201, 'request_lookup_failed')), 'Failed request lookup must emit the lookup failure signal');
$fail($GLOBALS['wpdb']->updates === array(), 'Failed request lookup must leave the waiting-entry marker unset');
$fail(empty($GLOBALS['wpdb']->waitingRows[0]['no_match_notified_at']), 'Failed request lookup must not suppress the notice by marking it sent');
$fail($noMatchLookupFailed['state'] === 'failed' && $noMatchLookupFailed['last_worker_outcome'] === 'failed' && $noMatchLookupFailed['last_error_code'] === 'dzn_booking_no_match_failed' && $noMatchLookupFailed['last_success_at'] === null, 'Failed request lookup through the registered hook must fail the worker, never green');
$noMatchLookupResult = \Delnavazan\Platform\Integrations\BookingNoMatchWhatsAppWorker::run();
$fail(is_array($noMatchLookupResult) && $noMatchLookupResult['errors'] === 1 && $noMatchLookupResult['examined'] === 1 && $noMatchLookupResult['sent'] === 0 && $noMatchLookupResult['skipped'] === 0, 'Failed request lookup must count as an error and leave the notice retryable');
$fail($GLOBALS['wpdb']->updates === array() && empty($GLOBALS['wpdb']->waitingRows[0]['no_match_notified_at']), 'Failed request lookup must keep the marker unset for retry');

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['wpdb']->waitingRows = array(array('id' => 902, 'booking_request_id' => 9202, 'retired_reason_code' => 'terminal_offer_window_closed', 'state' => 'waiting', 'no_match_notify_at' => gmdate('Y-m-d H:i:s', $now - 100), 'no_match_notified_at' => null));
$GLOBALS['wpdb']->requestRows = array();
$noMatchFailures = array();
add_action('dzn_booking_no_match_failed', static function (...$args) use (&$noMatchFailures): void { $noMatchFailures[] = $args; }, 20, 2);
do_action($noMatchHook);
unset($GLOBALS['dzn_w_health_actions']['dzn_booking_no_match_failed'][20]);
$noMatchMissing = $rowFor($noMatchHook, time());
$fail($noMatchFailures === array(), 'Genuinely absent request must remain a clean retired skip');
$fail(count($GLOBALS['wpdb']->updates) === 1 && !empty($GLOBALS['wpdb']->waitingRows[0]['no_match_notified_at']), 'Genuinely absent request must still mark the notice unavailable');
$fail($noMatchMissing['state'] === 'healthy' && $noMatchMissing['last_worker_outcome'] === 'success' && $noMatchMissing['last_error_code'] === '', 'Genuinely absent request must not fail the worker');

$reset($now - 1000);
$scheduleRequired($now);
unset($GLOBALS['dzn_w_health_actions'][$noMatchHook][10]);
$GLOBALS['wpdb']->waitingRows = array(array('id' => 903, 'booking_request_id' => 9203, 'retired_reason_code' => 'terminal_offer_window_closed', 'state' => 'waiting', 'no_match_notify_at' => gmdate('Y-m-d H:i:s', $now - 100)));
$GLOBALS['wpdb']->markerUpdateFail = true;
$noMatchResult = null;
$noMatchSender = static function (int $requestId): array { return array('mark' => true, 'state' => 'sent'); };
add_action($noMatchHook, static function () use (&$noMatchResult, $noMatchSender): void {
    $noMatchResult = \Delnavazan\Platform\Integrations\BookingNoMatchWhatsAppWorker::run($noMatchSender);
}, 10, 0);
do_action($noMatchHook);
unset($GLOBALS['dzn_w_health_actions'][$noMatchHook][10]);
$noMatchMarkerFailed = $rowFor($noMatchHook, time());
$fail(is_array($noMatchResult) && $noMatchResult['errors'] === 1 && $noMatchResult['examined'] === 1 && $noMatchResult['sent'] === 0, 'Failed no-match marker write must count as an error and not a send');
$fail(count($GLOBALS['wpdb']->updates) === 1, 'No-match marker failure regression must exercise the marker update');
$fail($noMatchMarkerFailed['state'] === 'failed' && $noMatchMarkerFailed['last_worker_outcome'] === 'failed' && $noMatchMarkerFailed['last_error_code'] === 'dzn_booking_no_match_failed' && $noMatchMarkerFailed['last_success_at'] === null, 'Failed no-match marker write must leave the worker failed, never green');

/* Missing schedule is attention for required workers; optional disabled workers are neutral. */
$reset($now - 1000);
$scheduleRequired($now);
$healthyToken = WorkerHealthService::begin($postHook, $now - 10);
WorkerHealthService::complete($postHook, $healthyToken, $now);
unset($GLOBALS['dzn_w_health_scheduled'][$postHook]);
$missing = $rowFor($postHook, $now);
$fail($missing['state'] === 'missing_schedule', 'Required hook with no schedule must be missing_schedule, not healthy/not_scheduled');
$disabledRow = $rowFor(\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::HOOK, $now);
$fail($disabledRow['state'] === 'disabled', 'Optional statement scheduler disabled by option must be disabled');
$notificationDisabled = $rowFor(\Delnavazan\Platform\Integrations\Notifications\NotificationWorkerBootstrap::HOOK, $now);
$fail($notificationDisabled['state'] === 'disabled', 'Notification dispatch outside configured staging/production must be disabled');
$googleWorkspaceDisabled = $rowFor(\Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceWorker::HOOK, $now);
$fail($googleWorkspaceDisabled['state'] === 'disabled', 'Unconfigured Google Workspace worker must be disabled, not healthy');
$googleCalendarDisabled = $rowFor(\Delnavazan\Platform\Integrations\GoogleCalendarProjectionWorker::HOOK, $now);
$fail($googleCalendarDisabled['state'] === 'disabled', 'Unconfigured Google Calendar projection worker must be disabled, not healthy');
$renewalDisabled = $rowFor(\Delnavazan\Platform\Integrations\RenewalReminderWorker::HOOK, $now);
$fail($renewalDisabled['state'] === 'disabled', 'Environment-gated renewal reminder worker must be disabled outside staging/production');
$GLOBALS['dzn_w_health_options'][\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::OPTION_ENABLED] = '1';
$enabledMissing = $rowFor(\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::HOOK, $now);
$fail($enabledMissing['state'] === 'missing_schedule', 'An enabled optional worker without schedule must be missing_schedule');
unset($GLOBALS['dzn_w_health_options'][\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::OPTION_ENABLED]);
$summary = (new WorkerHealthService())->summary($now);
$fail(in_array('post_intro.activation', $summary['attention_ids'], true), 'Missing required schedule must appear in attention identifiers');
$fail(!in_array('teacher_statement.schedule', $summary['attention_ids'], true), 'Disabled optional worker must not appear in attention identifiers');

/* Disabled monthly statement worker with retained schedule, caught failure, unknown outcome and explicit success. */
$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_scheduled'][$stmtHook] = $now + 60;
add_action($stmtHook, array(\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::class, 'runDue'), 10, 0);
do_action($stmtHook);
unset($GLOBALS['dzn_w_health_actions'][$stmtHook][10]);
$disabledScheduled = $rowFor($stmtHook, time());
$fail($disabledScheduled['state'] === 'disabled', 'Disabled optional worker must be disabled even when its recurring event remains scheduled');
$fail(str_contains($disabledScheduled['detail'], 'Recurring event remains scheduled'), 'Disabled scheduled detail must explain the retained event');
$fail($disabledScheduled['last_outcome'] === 'skipped' && $disabledScheduled['last_worker_outcome'] === 'skipped' && $disabledScheduled['last_success_at'] === null && $disabledScheduled['active_run_count'] === 0, 'Disabled/skipped callback must not record worker success');

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_scheduled'][$stmtHook] = $now + 60;
$GLOBALS['dzn_w_health_options'][\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::OPTION_ENABLED] = '1';
$GLOBALS['dzn_w_health_options'][\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::ACTOR_OPTION] = '2';
$GLOBALS['wpdb']->throwTables['wp_dzn_finance_statement_batch_runs'] = true;
add_action($stmtHook, array(\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::class, 'runDue'), 10, 0);
do_action($stmtHook);
unset($GLOBALS['dzn_w_health_actions'][$stmtHook][10]);
$GLOBALS['wpdb']->throwTables = array();
$caughtFailure = $rowFor($stmtHook, time());
$fail($caughtFailure['state'] === 'failed' && $caughtFailure['last_worker_outcome'] === 'failed', 'Caught monthly statement failure must not become worker success');
$fail($caughtFailure['last_error_code'] === 'dzn_monthly_statement_draft_failed' && $caughtFailure['last_callback_completed_at'] !== null && $caughtFailure['last_success_at'] === null, 'Caught failure must retain failure signal and callback completion separately');

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_scheduled'][$stmtHook] = $now + 60;
$GLOBALS['dzn_w_health_options'][\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::OPTION_ENABLED] = '1';
do_action($stmtHook);
$unknownOutcome = $rowFor($stmtHook, time());
$fail($unknownOutcome['state'] === 'unknown_outcome' && $unknownOutcome['last_worker_outcome'] === 'unknown' && $unknownOutcome['last_success_at'] === null, 'Plain return without explicit outcome for an outcome-required worker must be unknown_outcome');
add_action($stmtHook, static function (): void { do_action(\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::COMPLETED_ACTION, 'completed'); }, 10, 0);
do_action($stmtHook);
unset($GLOBALS['dzn_w_health_actions'][$stmtHook][10]);
$completedWorker = $rowFor($stmtHook, time());
$fail($completedWorker['state'] === 'healthy' && $completedWorker['last_worker_outcome'] === 'success', 'Explicit completed outcome must establish worker success');
$summaryStmt = (new WorkerHealthService())->summary($now);
$fail(!in_array('teacher_statement.schedule', $summaryStmt['attention_ids'], true), 'Healthy explicit-outcome worker must leave attention');

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_scheduled'][$stmtHook] = $now + 60;
$GLOBALS['dzn_w_health_options'][\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::OPTION_ENABLED] = '1';
add_action($stmtHook, static function (): void { do_action(\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::NOOP_ACTION, 'already_completed'); }, 10, 0);
do_action($stmtHook);
unset($GLOBALS['dzn_w_health_actions'][$stmtHook][10]);
$noopWorker = $rowFor($stmtHook, time());
$fail($noopWorker['state'] === 'noop' && $noopWorker['last_worker_outcome'] === 'noop' && $noopWorker['last_error_code'] === 'already_completed' && $noopWorker['last_success_at'] === null, 'Verified already-completed no-op must be recorded separately from actionable skips');
$noopSummary = (new WorkerHealthService())->summary($now);
$fail(!in_array('teacher_statement.schedule', $noopSummary['attention_ids'], true), 'Verified no-op must not raise attention');

unset($GLOBALS['dzn_w_health_scheduled'][$stmtHook]);
$noopMissing = $rowFor($stmtHook, time());
$fail($noopMissing['state'] === 'missing_schedule' && $noopMissing['last_worker_outcome'] === 'noop' && $noopMissing['last_error_code'] === 'already_completed', 'Verified no-op evidence must stay visible while a missing schedule raises attention');
$noopMissingSummary = (new WorkerHealthService())->summary(time());
$fail(in_array('teacher_statement.schedule', $noopMissingSummary['attention_ids'], true), 'No-op with missing required schedule must appear in attention');
$GLOBALS['dzn_w_health_scheduled'][$stmtHook] = time() - 10000;
$noopOverdue = $rowFor($stmtHook, time());
$fail($noopOverdue['state'] === 'overdue' && $noopOverdue['last_worker_outcome'] === 'noop' && $noopOverdue['last_error_code'] === 'already_completed', 'Verified no-op evidence must stay visible while an overdue schedule raises attention');
$noopOverdueSummary = (new WorkerHealthService())->summary(time());
$fail(in_array('teacher_statement.schedule', $noopOverdueSummary['attention_ids'], true), 'No-op with overdue required schedule must appear in attention');

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_scheduled'][$stmtHook] = $now + 60;
$GLOBALS['dzn_w_health_options'][\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::OPTION_ENABLED] = '1';
add_action($stmtHook, array(\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::class, 'runDue'), 10, 0);
do_action($stmtHook);
unset($GLOBALS['dzn_w_health_actions'][$stmtHook][10]);
$skippedWorker = $rowFor($stmtHook, time());
$fail($skippedWorker['state'] === 'skipped' && $skippedWorker['last_error_code'] === 'actor_unconfigured', 'Actionable monthly skip must remain distinct and visible');
$skippedSummary = (new WorkerHealthService())->summary($now);
$fail(in_array('teacher_statement.schedule', $skippedSummary['attention_ids'], true), 'Actionable skip must raise attention');

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_scheduled'][$stmtHook] = $now + 60;
$GLOBALS['dzn_w_health_options'][\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::OPTION_ENABLED] = '1';
$GLOBALS['dzn_w_health_options'][\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::ACTOR_OPTION] = '2';
$GLOBALS['wpdb']->failTables['wp_dzn_finance_exceptions'] = true;
add_action($stmtHook, array(\Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::class, 'runDue'), 10, 0);
do_action($stmtHook);
unset($GLOBALS['dzn_w_health_actions'][$stmtHook][10]);
$GLOBALS['wpdb']->failTables = array();
$readinessBlockedWorker = $rowFor($stmtHook, time());
$fail($readinessBlockedWorker['state'] === 'skipped' && $readinessBlockedWorker['last_error_code'] === 'readiness_blocked', 'Readiness-blocked monthly statement run must emit the actionable skip outcome through the real callback');

/* Payment retention failure maps into the Finance maintenance hook outcome. */
$reset($now - 1000);
$scheduleRequired($now);
$financeHook = \Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService::HOOK;
add_action($financeHook, static function (): void { do_action('dzn_payment_event_retention_failed', 'retention_probe_failed'); }, 10, 0);
do_action($financeHook);
unset($GLOBALS['dzn_w_health_actions'][$financeHook][10]);
$financeFailureRow = $rowFor($financeHook, time());
$fail($financeFailureRow['state'] === 'failed' && $financeFailureRow['last_worker_outcome'] === 'failed' && $financeFailureRow['last_error_code'] === 'dzn_payment_event_retention_failed', 'Payment-event retention failure must fail finance.outbox_intent health evidence');
$GLOBALS['wpdb']->throwTables = array();

/* Renewal reminder scheduling enablement and channel failure mapping. */
$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_environment'] = 'production';
$renewalHook = \Delnavazan\Platform\Integrations\RenewalReminderWorker::HOOK;
$GLOBALS['dzn_w_health_scheduled'][$renewalHook] = $now + 60;
$renewalEnabledRow = $rowFor($renewalHook, $now);
$fail($renewalEnabledRow['state'] === 'awaiting_first_run', 'Renewal worker must be enabled in production when no disable filter is set');
add_action($renewalHook, static function (): void {
    do_action('dzn_renewal_reminder_email_failed', 1, 'RuntimeException');
    do_action('dzn_renewal_reminder_completed', array('examined' => 1));
}, 10, 0);
do_action($renewalHook);
unset($GLOBALS['dzn_w_health_actions'][$renewalHook][10]);
$renewalFailureRow = $rowFor($renewalHook, time());
$fail($renewalFailureRow['state'] === 'failed' && $renewalFailureRow['last_error_code'] === 'dzn_renewal_reminder_email_failed', 'Renewal email failure must fail the worker even when completion also fires');
$GLOBALS['dzn_w_health_filters']['dzn_renewal_reminder_scheduling_enabled'] = false;
$renewalFilteredRow = $rowFor($renewalHook, time());
$fail($renewalFilteredRow['state'] === 'disabled', 'Renewal scheduling filter false must produce disabled, not missing_schedule');

/* Real Google workers must not record healthy success on unconfigured early return. */
$reset($now - 1000);
$scheduleRequired($now);
$calendarWorkerHook = \Delnavazan\Platform\Integrations\GoogleCalendarProjectionWorker::HOOK;
add_action($calendarWorkerHook, array(\Delnavazan\Platform\Integrations\GoogleCalendarProjectionWorker::class, 'run'), 10, 0);
do_action($calendarWorkerHook);
unset($GLOBALS['dzn_w_health_actions'][$calendarWorkerHook][10]);
$calendarEarlyRow = $rowFor($calendarWorkerHook, time());
$fail($calendarEarlyRow['last_outcome'] === 'skipped' && $calendarEarlyRow['last_error_code'] === 'oauth_not_configured' && $calendarEarlyRow['last_success_at'] === null, 'Unconfigured Calendar projection early return must record a skip, never success');
$reset($now - 1000);
$scheduleRequired($now);
$workspaceWorkerHook = \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceWorker::HOOK;
add_action($workspaceWorkerHook, array(\Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceWorker::class, 'run'), 10, 0);
do_action($workspaceWorkerHook);
unset($GLOBALS['dzn_w_health_actions'][$workspaceWorkerHook][10]);
$workspaceEarlyRow = $rowFor($workspaceWorkerHook, time());
$fail($workspaceEarlyRow['last_outcome'] === 'skipped' && $workspaceEarlyRow['last_error_code'] === 'oauth_not_configured' && $workspaceEarlyRow['last_success_at'] === null, 'Unconfigured Google Workspace early return must record a skip, never success');

/* In-run heartbeat extends a live run, and absence past the stall threshold still abandons it. */
$reset($now - 1000);
$scheduleRequired($now);
$heartbeatToken = WorkerHealthService::begin($postHook, $now - 2000);
$fail(WorkerHealthService::heartbeat($postHook, $heartbeatToken, $now - 100), 'Heartbeat must persist for an active run');
$heartbeatRow = $rowFor($postHook, $now);
$fail($heartbeatRow['state'] === 'running' && $heartbeatRow['active_run_count'] === 1, 'Fresh heartbeat must keep an older run live instead of stalled');
$fail($heartbeatRow['heartbeat_count'] === 1 && $heartbeatRow['last_heartbeat_at'] === gmdate('Y-m-d H:i:s', $now - 100), 'Heartbeat evidence must expose its count and timestamp');
$heartbeatExpired = $rowFor($postHook, $now + 1000);
$fail($heartbeatExpired['state'] === 'failed' && $heartbeatExpired['active_run_count'] === 0 && $heartbeatExpired['timed_out_run_count'] === 1 && $heartbeatExpired['last_failure_error_code'] === 'worker_abandoned', 'Run without heartbeat past the stall threshold must be abandoned, not healthy');

/* Lock and write failures must become visible unknown evidence until a later successful write. */
$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['wpdb']->lockAvailable = false;
WorkerHealthService::begin($postHook, $now);
$GLOBALS['wpdb']->lockAvailable = true;
$lockFailed = $rowFor($postHook, $now);
$fail($lockFailed['state'] === 'unknown' && $lockFailed['last_internal_failure_code'] === 'worker_health_lock_unavailable' && $lockFailed['last_internal_failure_at'] !== null, 'Lock failure must surface as unknown internal-failure evidence, never silent success');
$recoveryToken = WorkerHealthService::begin($postHook, $now);
$lockRecovered = $rowFor($postHook, $now);
$fail($lockRecovered['state'] === 'running' && $lockRecovered['last_internal_failure_code'] === '', 'Successful evidence write must clear the stale lock-failure marker');
WorkerHealthService::complete($postHook, $recoveryToken, $now + 1);

$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_fail_update_option'] = 'dzn_worker_health_' . $postHook;
WorkerHealthService::begin($postHook, $now);
$GLOBALS['dzn_w_health_fail_update_option'] = '';
$writeFailed = $rowFor($postHook, $now);
$fail($writeFailed['state'] === 'unknown' && $writeFailed['last_internal_failure_code'] === 'worker_health_write_failed', 'Record write failure must surface as unknown, not silently remain healthy');
$writeRecoveryToken = WorkerHealthService::begin($postHook, $now);
WorkerHealthService::complete($postHook, $writeRecoveryToken, $now + 1);
$writeRecovered = $rowFor($postHook, $now + 1);
$fail($writeRecovered['state'] === 'healthy' && $writeRecovered['last_internal_failure_code'] === '', 'Later successful evidence write must recover from the write-failure marker');

/* Timeout evidence stays visible while an overlapping live run can still complete late. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 1000);
$tokenB = WorkerHealthService::begin($postHook, $now);
$timeoutStart = $rowFor($postHook, $now);
$fail($timeoutStart['state'] === 'running' && $timeoutStart['active_run_count'] === 1 && $timeoutStart['timed_out_run_count'] === 1 && $timeoutStart['last_failure_error_code'] === 'worker_abandoned', 'Second invocation must retain timeout evidence while the live run remains active');
WorkerHealthService::complete($postHook, $tokenA, $now + 1);
$lateCompletion = $rowFor($postHook, $now + 1);
$fail($lateCompletion['state'] === 'running' && $lateCompletion['active_run_count'] === 1 && $lateCompletion['timed_out_run_count'] === 0, 'Late completion must reconcile its own timed-out token while the second invocation remains active');
$fail($lateCompletion['last_callback_completed_at'] === gmdate('Y-m-d H:i:s', $now + 1) && $lateCompletion['last_success_at'] === gmdate('Y-m-d H:i:s', $now + 1), 'Late completion must retain callback completion and success evidence');
$fail($lateCompletion['duration_ms'] === 1001000, 'Late completion duration must use its own start time');
$fail($lateCompletion['last_failure_error_code'] === 'worker_abandoned' && $lateCompletion['last_failure_at'] !== null, 'Late completion must keep the timeout failure evidence visible');
WorkerHealthService::complete($postHook, $tokenB, $now + 2);
$afterOverlapLate = $rowFor($postHook, $now + 2);
$fail($afterOverlapLate['state'] === 'healthy' && $afterOverlapLate['active_run_count'] === 0 && $lateCompletion['last_failure_error_code'] === 'worker_abandoned', 'Second completion must leave healthy with timeout history retained');

/* Older late success must not clear a newer run's failure or reset its streak. */
$reset($now - 1000);
$scheduleRequired($now);
$tokenA = WorkerHealthService::begin($postHook, $now - 1000);
add_action($postHook, static function (): void { do_action('dzn_post_intro_activation_failed', 'RuntimeException'); }, 10, 0);
do_action($postHook);
unset($GLOBALS['dzn_w_health_actions'][$postHook][10]);
$afterBFailure = $rowFor($postHook, time());
$fail($afterBFailure['state'] === 'failed' && $afterBFailure['consecutive_failures'] === 2 && $afterBFailure['last_error_code'] === 'dzn_post_intro_activation_failed' && $afterBFailure['last_success_at'] === null, 'Newer failure must remain current after timeout failure');
$newerCallbackAt = $afterBFailure['last_callback_completed_at'];
$lateAt = $now + 5;
WorkerHealthService::complete($postHook, $tokenA, $lateAt);
$afterOlderLate = $rowFor($postHook, $lateAt + 1);
$fail($afterOlderLate['state'] === 'failed' && $afterOlderLate['consecutive_failures'] === 2 && $afterOlderLate['last_error_code'] === 'dzn_post_intro_activation_failed' && $afterOlderLate['last_success_at'] === null, 'Older late success must not clear the newer run failure or reset the streak');
$fail($afterOlderLate['late_completions'] === 1 && $afterOlderLate['last_late_completion_outcome'] === 'success' && $afterOlderLate['last_late_completion_at'] === gmdate('Y-m-d H:i:s', $lateAt) && $afterOlderLate['last_late_completion_duration_ms'] === 1005000, 'Older late completion must be preserved as late completion evidence');
$fail($afterOlderLate['last_callback_completed_at'] === $newerCallbackAt, 'Older late completion must not overwrite the newer run callback timestamp');

/* Hard-stop abandoned tokens reconcile into durable failure evidence; later success recovers. */
$reset($now - 1000);
$scheduleRequired($now);
$stallToken = WorkerHealthService::begin($postHook, $now - 1000);
$derivedAbandoned = $rowFor($postHook, $now);
$fail($derivedAbandoned['state'] === 'failed' && $derivedAbandoned['active_run_count'] === 0 && $derivedAbandoned['last_failure_error_code'] === 'worker_abandoned', 'A stale active token must appear as abandoned failure evidence, never stalled/healthy forever');
$reset($now - 1000);
$scheduleRequired($now);
$stallToken = WorkerHealthService::begin($postHook, $now - 1000);
$freshToken = WorkerHealthService::begin($postHook, $now);
WorkerHealthService::complete($postHook, $freshToken, $now + 1);
$recoveredAfterStop = $rowFor($postHook, $now + 1);
$fail($recoveredAfterStop['state'] === 'healthy' && $recoveredAfterStop['active_run_count'] === 0 && $recoveredAfterStop['last_success_at'] === gmdate('Y-m-d H:i:s', $now + 1), 'A later successful run must clear a hard-stopped active token and become healthy');
$fail($recoveredAfterStop['last_failure_at'] === gmdate('Y-m-d H:i:s', $now - 100) && $recoveredAfterStop['last_failure_error_code'] === 'worker_abandoned', 'Hard-stopped token must reconcile into durable worker_abandoned evidence');
$storedAfterStop = $GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $postHook];
$fail(($storedAfterStop['active_runs'] ?? array()) === array() && ($storedAfterStop['last_failure_error_code'] ?? '') === 'worker_abandoned', 'Reconciliation must persist empty active runs and failure evidence');
$reset($now - 1000);
$scheduleRequired($now);
$boundTokens = array();
for ($i = 0; $i < WorkerHealthService::MAX_ACTIVE_RUNS + 5; $i++) $boundTokens[] = WorkerHealthService::begin($postHook, $now - 100 + $i);
$boundRow = $rowFor($postHook, $now - 50);
$fail($boundRow['active_run_count'] === WorkerHealthService::MAX_ACTIVE_RUNS, 'Retained active invocation records must be bounded');
$storedBound = $GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $postHook];
$fail(count($storedBound['active_runs'] ?? array()) === WorkerHealthService::MAX_ACTIVE_RUNS && ($storedBound['last_failure_error_code'] ?? '') === 'worker_active_run_bound', 'Bounded eviction must leave durable failure evidence');
$reset($now - 1000);
$scheduleRequired($now);
$seededActive = array();
for ($i = 0; $i < WorkerHealthService::MAX_TIMED_OUT_RUNS + 6; $i++) {
    $seededActive[sprintf('%024x', $i + 1)] = array('started_at' => $now - 2000, 'failure_code' => '', 'failure_at' => 0, 'skip_code' => '', 'noop_code' => '', 'success_seen' => false);
}
$GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $postHook] = array('active_runs' => $seededActive);
WorkerHealthService::begin($postHook, $now);
$storedTimedOut = $GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $postHook];
$fail(count($storedTimedOut['timed_out_runs'] ?? array()) === WorkerHealthService::MAX_TIMED_OUT_RUNS && count($storedTimedOut['active_runs'] ?? array()) === 1, 'Retained timed-out invocation records must be bounded');
$reset($now - 10000);
$scheduleRequired($now);
$staleToken = WorkerHealthService::begin($postHook, $now - 5000);
WorkerHealthService::complete($postHook, $staleToken, $now - 4000);
$fail($rowFor($postHook, $now)['state'] === 'stale', 'Old success must be stale');
$reset($now - 10000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_scheduled'][$postHook] = $now - 1000;
$fail($rowFor($postHook, $now)['state'] === 'overdue', 'Past-due scheduled run must be overdue');
$reset($now - 100);
$scheduleRequired($now);
$fail($rowFor($postHook, $now)['state'] === 'awaiting_first_run', 'Fresh scheduled worker must await its first run');
$fail($rowFor($postHook, $now)['next_scheduled_at'] === gmdate('Y-m-d H:i:s', $now + 60), 'Next schedule must be exposed in UTC');
$reset($now - 100000);
$scheduleRequired($now);
$fail($rowFor($postHook, $now)['state'] === 'overdue', 'A worker with no execution since monitoring baseline must be overdue');
$GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $postHook] = 'corrupt';
$fail($rowFor($postHook, $now)['state'] === 'unknown', 'Malformed health option must be unknown, never healthy');

/* Pending probes follow repository lifecycles and bounded index-ordered rows. */
$reset($now - 1000);
$scheduleRequired($now);
$past = gmdate('Y-m-d H:i:s', $now - 3600);
$mid = gmdate('Y-m-d H:i:s', $now - 1800);
$recent = gmdate('Y-m-d H:i:s', $now - 600);
$future = gmdate('Y-m-d H:i:s', $now + 3600);
$GLOBALS['wpdb']->tables['wp_dzn_post_intro_activation_jobs'] = array(
    array('id' => 1, 'state' => 'queued', 'created_at' => $past, 'lease_expires_at' => null),
    array('id' => 2, 'state' => 'retryable', 'created_at' => $mid, 'lease_expires_at' => null),
    array('id' => 3, 'state' => 'running', 'created_at' => $recent, 'lease_expires_at' => $mid),
    array('id' => 4, 'state' => 'running', 'created_at' => $recent, 'lease_expires_at' => $future),
    array('id' => 5, 'state' => 'pending', 'created_at' => $recent, 'lease_expires_at' => null),
    array('id' => 6, 'state' => 'scheduled', 'created_at' => $recent, 'lease_expires_at' => null),
    array('id' => 7, 'state' => 'retry', 'created_at' => $recent, 'lease_expires_at' => null),
    array('id' => 8, 'state' => 'completed', 'created_at' => $recent, 'lease_expires_at' => null),
    array('id' => 9, 'state' => 'failed', 'created_at' => $recent, 'lease_expires_at' => null),
);
$probe = WorkerHealthService::pendingPostIntroJobs();
$fail($probe === array(3, $past, false), 'Post-intro probe must count queued, retryable and expired running rows only');
$GLOBALS['wpdb']->tables['wp_dzn_direct_term_activation_jobs'] = array(
    array('id' => 1, 'state' => 'queued', 'created_at' => $past, 'lease_expires_at' => null),
    array('id' => 2, 'state' => 'retryable', 'created_at' => $mid, 'lease_expires_at' => null),
    array('id' => 3, 'state' => 'running', 'created_at' => $recent, 'lease_expires_at' => $past),
    array('id' => 4, 'state' => 'running', 'created_at' => $recent, 'lease_expires_at' => $future),
    array('id' => 5, 'state' => 'pending', 'created_at' => $past, 'lease_expires_at' => null),
);
$directProbe = WorkerHealthService::pendingDirectTermJobs();
$fail($directProbe === array(3, $past, false), 'Direct-term probe must align with repository claim lifecycle');
$GLOBALS['wpdb']->tables['wp_dzn_consent_processing_jobs'] = array(
    array('id' => 1, 'state' => 'pending', 'created_at' => $past),
    array('id' => 2, 'state' => 'running', 'created_at' => $recent, 'lease_expires_at' => $mid),
    array('id' => 3, 'state' => 'running', 'created_at' => $recent, 'lease_expires_at' => $future),
    array('id' => 4, 'state' => 'failed', 'created_at' => $recent),
    array('id' => 5, 'state' => 'completed', 'created_at' => $recent),
);
$fail(WorkerHealthService::pendingConsentJobs() === array(2, $past, false), 'Consent probe must count pending and expired running jobs');
$GLOBALS['wpdb']->tables['wp_dzn_lesson_reschedule_notifications'] = array(
    array('id' => 1, 'state' => 'queued', 'created_at' => $past),
    array('id' => 2, 'state' => 'retry', 'created_at' => $mid),
    array('id' => 3, 'state' => 'sent', 'created_at' => $recent),
    array('id' => 4, 'state' => 'failed', 'created_at' => $recent),
);
$fail(WorkerHealthService::pendingLessonReschedule() === array(2, $past, false), 'Lesson reschedule probe must count queued and retry only');
$GLOBALS['wpdb']->tables['wp_dzn_booking_request_student_notifications'] = array(
    array('id' => 1, 'state' => 'queued', 'created_at' => $past, 'lease_expires_at' => null),
    array('id' => 2, 'state' => 'retryable', 'created_at' => $mid, 'lease_expires_at' => null),
    array('id' => 3, 'state' => 'sending', 'created_at' => $recent, 'lease_expires_at' => $mid),
    array('id' => 4, 'state' => 'sending', 'created_at' => $recent, 'lease_expires_at' => $future),
    array('id' => 5, 'state' => 'cancelled', 'created_at' => $past, 'lease_expires_at' => null),
);
$fail(WorkerHealthService::pendingStudentNotifications() === array(3, $past, false), 'Student notification probe must include queued, retryable and expired sending');
$GLOBALS['wpdb']->tables['wp_dzn_booking_allocation_notifications'] = array(
    array('id' => 1, 'state' => 'queued', 'created_at' => $past, 'lease_expires_at' => null),
    array('id' => 2, 'state' => 'retryable', 'created_at' => $mid, 'lease_expires_at' => null),
    array('id' => 3, 'state' => 'sending', 'created_at' => $recent, 'lease_expires_at' => $mid),
    array('id' => 4, 'state' => 'handed_off', 'created_at' => $past, 'lease_expires_at' => null),
);
$fail(WorkerHealthService::pendingAllocationNotifications() === array(3, $past, false), 'Allocation notification probe must align with dispatch states');
$GLOBALS['wpdb']->tables['wp_dzn_notifications'] = array(
    array('id' => 1, 'state' => 'scheduled', 'created_at' => $past),
    array('id' => 2, 'state' => 'queued', 'created_at' => $mid),
    array('id' => 3, 'state' => 'retryable', 'created_at' => $recent),
    array('id' => 4, 'state' => 'sent', 'created_at' => $past),
);
$fail(WorkerHealthService::pendingNotifications() === array(3, $past, false), 'Notification probe must count scheduled, queued and retryable rows');
$GLOBALS['wpdb']->tables['wp_dzn_platform_outbox'] = array(
    array('id' => 1, 'event_type' => 'teacher_invitation.delivery_requested', 'status' => 'pending', 'created_at' => $past),
    array('id' => 2, 'event_type' => 'teacher_invitation.delivery_requested', 'status' => 'delivered', 'created_at' => $past),
    array('id' => 3, 'event_type' => 'TEACHER_STATEMENT_ISSUED', 'status' => 'pending', 'created_at' => $mid),
    array('id' => 4, 'event_type' => 'OTHER_EVENT', 'status' => 'pending', 'created_at' => $past),
);
$fail(WorkerHealthService::pendingTeacherInvitations() === array(1, $past, false), 'Teacher invitation probe must filter event type and pending status');
$fail(WorkerHealthService::pendingOutbox() === array(1, $mid, false), 'Finance outbox probe must filter declared finance intents only');
$postRow = $rowFor($postHook, $now);
$directRow = $rowFor($directHook, $now);
$fail($postRow['pending_count'] === 3 && $postRow['oldest_pending_at'] === $past && $directRow['pending_count'] === 3, 'Inventory rows must expose aligned pending counts and oldest timestamp');

/* Mixed-state sample: 500 newer queued rows must not hide one older retryable row. */
$many = array();
for ($i = 0; $i < WorkerHealthService::PENDING_ROW_LIMIT; $i++) {
    $many[] = array('id' => $i + 1, 'state' => 'queued', 'created_at' => gmdate('Y-m-d H:i:s', $now - 500 + $i), 'lease_expires_at' => null);
}
$olderRetryable = gmdate('Y-m-d H:i:s', $now - 9999);
$many[] = array('id' => 9999, 'state' => 'retryable', 'created_at' => $olderRetryable, 'lease_expires_at' => null);
$GLOBALS['wpdb']->tables['wp_dzn_post_intro_activation_jobs'] = $many;
$mixedProbe = WorkerHealthService::pendingPostIntroJobs();
$fail($mixedProbe === array(WorkerHealthService::PENDING_ROW_LIMIT + 1, $olderRetryable, false), 'Per-state bounded probe must find an older retryable row behind 500 newer queued rows');

/* Bounded per-state sample: one more queued row truncates and age is labeled sample-only. */
$many[] = array('id' => 10000, 'state' => 'queued', 'created_at' => gmdate('Y-m-d H:i:s', $now - 100), 'lease_expires_at' => null);
$GLOBALS['wpdb']->tables['wp_dzn_post_intro_activation_jobs'] = $many;
$truncatedProbe = WorkerHealthService::pendingPostIntroJobs();
$fail($truncatedProbe[0] === WorkerHealthService::PENDING_ROW_LIMIT + 1 && $truncatedProbe[2] === true, 'Per-state sample must mark truncation while retaining matching retryable sample row');
$truncatedSummary = (new WorkerHealthService())->summary($now);
$fail($truncatedSummary['pending_truncated'] === 1 && in_array('post_intro.activation', $truncatedSummary['pending_truncated_ids'], true), 'Truncated pending queue must appear in summary attention evidence');
$jobsTruncated = (new DiagnosticRegistry())->category('jobs');
$jobChecksTruncated = array_column($jobsTruncated['checks'], null, 'id');
$fail(str_contains((string) ($jobChecksTruncated['jobs.post_intro']['detail'] ?? ''), 'sample-only oldest') && str_contains((string) ($jobChecksTruncated['jobs.post_intro']['detail'] ?? ''), $olderRetryable), 'jobs.post_intro must label truncated age as sample-only rather than oldest');

/* Pending read failure is isolated as unreadable, never zero. */
$GLOBALS['wpdb']->tables['wp_dzn_post_intro_activation_jobs'] = array();
$GLOBALS['wpdb']->failTables['wp_dzn_consent_processing_jobs'] = true;
$consentRow = $rowFor($consentHook, $now);
$fail($consentRow['pending_readable'] === false && $consentRow['pending_count'] === null, 'Unreadable pending query must not become zero');
$failedSummary = (new WorkerHealthService())->summary($now);
$fail($failedSummary['pending_unreadable'] === 1 && in_array('consent.lifecycle', $failedSummary['pending_unreadable_ids'], true), 'Unreadable queue must be identified');
$GLOBALS['wpdb']->failTables = array();
$GLOBALS['wpdb']->tables = array();

/* Diagnostic registry: healthy, degraded attention and stalled mapping. */
$reset($now - 100);
$scheduleRequired($now);
$healthyToken = WorkerHealthService::begin($postHook, $now - 10);
WorkerHealthService::complete($postHook, $healthyToken, $now);
$registry = new DiagnosticRegistry();
$jobs = $registry->category('jobs');
$checkStates = array_column($jobs['checks'], 'state', 'id');
$fail(isset($checkStates['jobs.workers']), 'Diagnostics registry must expose jobs.workers');
$fail($checkStates['jobs.workers'] === 'healthy', 'Worker health check must be healthy with a healthy worker and no attention');
unset($GLOBALS['dzn_w_health_scheduled'][$postHook]);
$jobs = (new DiagnosticRegistry())->category('jobs');
$checkStates = array_column($jobs['checks'], 'state', 'id');
$fail($checkStates['jobs.workers'] === 'degraded', 'Missing required schedule must degrade the diagnostic check');
$reset($now - 1000);
$scheduleRequired($now);
$GLOBALS['dzn_w_health_options']['dzn_worker_health_' . $directHook] = 'corrupt';
$jobs = (new DiagnosticRegistry())->category('jobs');
$checkStates = array_column($jobs['checks'], 'state', 'id');
$fail($checkStates['jobs.workers'] === 'degraded', 'Unreadable worker evidence must degrade the diagnostic check');
$reset($now - 1000);
$scheduleRequired($now);
$stallToken = WorkerHealthService::begin($postHook, $now - 2000);
$jobs = (new DiagnosticRegistry())->category('jobs');
$checkStates = array_column($jobs['checks'], 'state', 'id');
$fail($checkStates['jobs.workers'] === 'degraded', 'Abandoned worker evidence must degrade the diagnostic check, never report healthy');
WorkerHealthService::interrupted($postHook, $stallToken, $now);

echo "Worker health unit passed\n";
