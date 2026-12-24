<?php
/**
 * Notification dispatch recovery: the worker's expired-lease scan remains the existing tolerant
 * repository read, while diagnostics use a separate strict read. An isolated scan failure must not
 * abort the worker before an independent claim attempt, must report no false recovery counts, and
 * must remain retryable on the next pass.
 */
final class DznWorkerRecoveryFakeWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $fail_patterns = array();
    public array $results = array();
    public array $rows = array();
    public array $queries = array();
    public array $writes = array();

    public function reset(): void {
        $this->fail_patterns = array();
        $this->results = array();
        $this->rows = array();
        $this->queries = array();
        $this->writes = array();
        $this->last_error = '';
    }
    public function failOn(string $pattern): void {
        $this->fail_patterns[] = $pattern;
    }
    public function clearFailures(): void {
        $this->fail_patterns = array();
    }
    public function setResults(string $pattern, array $rows): void {
        $this->results[$pattern] = $rows;
    }
    public function setRow(string $pattern, object $row): void {
        $this->rows[$pattern] = $row;
    }
    public function prepare(string $sql, ...$args): string {
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$i, $args): string {
            $value = $args[$i++] ?? '';
            return $m[0] === '%d' ? (string) (int) $value : "'" . str_replace("'", "\\'", (string) $value) . "'";
        }, $sql);
    }
    private function matches(string $sql): bool {
        foreach ($this->fail_patterns as $pattern) if ($pattern !== '' && str_contains($sql, $pattern)) return true;
        return false;
    }
    public function query(string $sql): bool {
        $this->queries[] = trim($sql);
        return true;
    }
    public function get_results(string $sql, $output = null) {
        $this->queries[] = $sql;
        $this->last_error = '';
        if ($this->matches($sql)) { $this->last_error = 'diagnostic_query_failed'; return array(); }
        foreach ($this->results as $pattern => $rows) if (str_contains($sql, $pattern)) return $rows;
        return array();
    }
    public function get_row(string $sql) {
        $this->queries[] = $sql;
        $this->last_error = '';
        if ($this->matches($sql)) { $this->last_error = 'diagnostic_query_failed'; return null; }
        foreach ($this->rows as $pattern => $row) if (str_contains($sql, $pattern)) return clone $row;
        return null;
    }
    public function update(string $table, array $data, array $where): int {
        $this->writes[] = 'update:' . $table;
        throw new RuntimeException('Unexpected write during worker recovery failure test: ' . $table);
    }
    public function insert(string $table, array $data): int {
        $this->writes[] = 'insert:' . $table;
        throw new RuntimeException('Unexpected write during worker recovery failure test: ' . $table);
    }
}
$GLOBALS['wpdb'] = new DznWorkerRecoveryFakeWpdb();

if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__, 2) . '/');
if (!class_exists('WP_User')) { class WP_User {} }
function is_user_logged_in(): bool { return true; }
function current_user_can(string $capability): bool { return true; }
function get_current_user_id(): int { return 1; }
function get_option(string $key, $default = false) {
    return $key === 'dzn_notification_dispatch_user_id' ? 1 : $default;
}
function get_user_by(string $field, $value) { return new WP_User(); }
function user_can($user, string $capability): bool { return true; }
function wp_set_current_user(int $id): int { return $id; }
function wp_salt(string $scheme = 'auth'): string { return str_repeat('s', 64); }
function wp_json_encode($value, int $flags = 0) { return json_encode($value, $flags); }

require_once dirname(__DIR__) . '/src/Core/Support/Identifier.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationRule.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationSupport.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationWorkflowRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationAttemptRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationOutboxRepository.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationDispatchService.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationSystemActor.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationDispatchWorker.php';

use Delnavazan\Platform\Core\Application\NotificationDispatchService;
use Delnavazan\Platform\Core\Application\NotificationDispatchWorker;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationAttemptRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationOutboxRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationWorkflowRepository;

$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$db = $GLOBALS['wpdb'];

/* The shared worker read stays tolerant; diagnostics get a strict read of the same authority. */
$db->reset();
$db->failOn("SELECT * FROM wp_dzn_notification_attempts WHERE state='leased'");
$attempts = new NotificationAttemptRepository();
$fail($attempts->expiredLeases(gmdate('Y-m-d H:i:s')) === array(), 'The worker expired-lease read must remain tolerant on a failed scan');
$strict = null;
try { $attempts->expiredLeasesForDiagnostics(gmdate('Y-m-d H:i:s')); }
catch (Throwable $error) { $strict = $error; }
$fail($strict instanceof RuntimeException && $strict->getMessage() === 'diagnostic_query_failed', 'The diagnostics expired-lease read must throw diagnostic_query_failed on a failed scan');

/* Build a real dispatch service without optional bindings; the claim path is deliberately driven to
   its lost-race branch after a claimable candidate is returned, so no write path is entered. */
$reflection = new ReflectionClass(NotificationDispatchService::class);
$dispatch = $reflection->newInstanceWithoutConstructor();
foreach (array(
    'repository' => new NotificationRepository(),
    'workflows' => new NotificationWorkflowRepository(),
    'outbox' => new NotificationOutboxRepository(),
    'attempts' => new NotificationAttemptRepository(),
) as $property => $value) {
    $prop = $reflection->getProperty($property);
    $prop->setAccessible(true);
    $prop->setValue($dispatch, $value);
}
$worker = new NotificationDispatchWorker($dispatch);
$db->reset();
$db->failOn("SELECT * FROM wp_dzn_notification_attempts WHERE state='leased'");
$db->setResults('o.available_at<=', array((object) array('id' => 77, 'notification_id' => 88)));
$db->setRow('FROM wp_dzn_notifications WHERE id=', (object) array('id' => 88, 'state' => 'queued', 'workflow_version_id' => 1));
$db->setRow('FROM wp_dzn_platform_outbox WHERE id=', (object) array(
    'id' => 77, 'notification_id' => 88, 'status' => 'queued', 'leased_at' => null,
    'expires_at' => '9999-12-31 23:59:59', 'scheduled_for' => '2026-01-01 00:00:00',
    'available_at' => '9999-12-31 23:59:59',
));

$first = $worker->runOnce();
$fail(($first['recovery'] ?? null) === array('recovered' => 0, 'closed' => 0), 'A failed expired-lease scan must report no false recovery counts');
$fail(($first['claim'] ?? null) === array('claimed' => false, 'reason' => 'lost_race'), 'The worker must still attempt the independent claim after a failed expired-lease scan');
$leaseQueries = array_values(array_filter($db->queries, static fn(string $q): bool => str_contains($q, "FROM wp_dzn_notification_attempts WHERE state='leased'")));
$claimQueries = array_values(array_filter($db->queries, static fn(string $q): bool => str_contains($q, 'o.available_at<=')));
$fail(count($leaseQueries) === 1, 'The worker must perform the tolerant expired-lease scan');
$fail(count($claimQueries) === 1, 'The worker must reach the claimable-notification read after the scan failure');
$fail(in_array('START TRANSACTION', $db->queries, true) && in_array('ROLLBACK', $db->queries, true), 'The claim path must open and roll back its transaction on the lost race');
$fail($db->writes === array(), 'A failed expired-lease scan followed by a lost-race claim must not write data');

/* Next pass: the database is readable again and the same worker safely retries both reads. */
$db->clearFailures();
$db->queries = array();
$second = $worker->runOnce();
$fail(($second['recovery'] ?? null) === array('recovered' => 0, 'closed' => 0), 'The next pass must recover cleanly with zero expired leases');
$fail(($second['claim'] ?? null) === array('claimed' => false, 'reason' => 'lost_race'), 'The next pass must retry the same independent claim path');
$leaseQueries = array_values(array_filter($db->queries, static fn(string $q): bool => str_contains($q, "FROM wp_dzn_notification_attempts WHERE state='leased'")));
$claimQueries = array_values(array_filter($db->queries, static fn(string $q): bool => str_contains($q, 'o.available_at<=')));
$fail(count($leaseQueries) === 1 && count($claimQueries) === 1, 'The next pass must execute both the lease scan and claim read again');

echo "Notification dispatch worker recovery unit passed\n";
