<?php
/**
 * ORP-NOT-005: exercise the real composite transport -> dispatch service -> dispatch worker ->
 * persisted attempt/outbox path in memory. No WordPress, database, network or provider is used.
 *
 * Proves: WhatsApp-only ambiguity closes non-retryable with no later provider call; accepted sibling
 * plus ambiguous leg stays dispatched with a durable bounded partial-outcome diagnostic and never
 * rearms; an explicit proven pre-send retry rearms and reaches the provider on the later pass.
 */
if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__, 2) . '/');
if (!class_exists('WP_User')) { class WP_User {} }
if (!function_exists('is_user_logged_in')) { function is_user_logged_in(): bool { return true; } }
if (!function_exists('current_user_can')) { function current_user_can(string $capability): bool { return true; } }
if (!function_exists('get_current_user_id')) { function get_current_user_id(): int { return 1; } }
if (!function_exists('wp_set_current_user')) { function wp_set_current_user(int $id): int { return $id; } }
if (!function_exists('get_option')) { function get_option(string $key, $default = false) { return $key === 'dzn_notification_dispatch_user_id' ? 1 : $default; } }
if (!function_exists('get_user_by')) { function get_user_by(string $field, $value) { return new WP_User(); } }
if (!function_exists('user_can')) { function user_can($user, string $capability): bool { return true; } }
if (!function_exists('wp_salt')) { function wp_salt(string $scheme = 'auth'): string { return hash('sha256', 'test-salt:' . $scheme); } }
if (!function_exists('wp_json_encode')) { function wp_json_encode($value, int $flags = 0) { return json_encode($value, $flags); } }
if (!function_exists('do_action')) { function do_action(...$args): void {} }

final class DznAmbiguityFakeWpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';
    public array $tables = array();
    public bool $failAttemptEventReads = false;
    public bool $failWorkflowRuleReads = false;
    public bool $failSubjectInstantReads = false;
    public bool $failSchemaProbeReads = false;
    public bool $schemaColumnPresent = true;
    private array $sequences = array();

    public function reset(): void {
        $this->tables = array();
        $this->sequences = array();
        $this->insert_id = 0;
        $this->last_error = '';
        $this->failAttemptEventReads = false;
        $this->failWorkflowRuleReads = false;
        $this->failSubjectInstantReads = false;
        $this->failSchemaProbeReads = false;
        $this->schemaColumnPresent = true;
    }
    public function suppress_errors($value = true) { return false; }
    public function prepare($sql, ...$args) {
        $i = 0;
        return preg_replace_callback('/%[ds]/', function ($m) use (&$i, $args) {
            $value = $args[$i++] ?? '';
            if ($m[0] === '%d') return (string) (int) $value;
            return "'" . str_replace("'", "''", (string) $value) . "'";
        }, $sql);
    }
    public function query($sql) {
        $sql = trim((string) $sql);
        if (preg_match('/^(START TRANSACTION|COMMIT|ROLLBACK|SET TRANSACTION)/i', $sql)) return true;
        if (preg_match('/^UPDATE\s+(\S+)\s+SET\s+(.*?)\s+WHERE\s+(.*)$/is', $sql, $m)) {
            $table = $this->table($m[1]);
            $set = $this->assignments($m[2]);
            $count = 0;
            foreach ($this->rows($table) as $index => $row) {
                if (!$this->matchesWhere($row, $m[3])) continue;
                foreach ($set as $column => $value) {
                    if ($value === '__INCREMENT__') $row[$column] = (int) ($row[$column] ?? 0) + 1;
                    else $row[$column] = $value;
                }
                $this->tables[$table][$index] = $row;
                $count++;
            }
            return $count;
        }
        return true;
    }
    public function get_var($sql) {
        $sql = (string) $sql;
        $this->last_error = '';
        if ($this->failSubjectInstantReads && str_contains($sql, 'dzn_renewal_cycles')) {
            $this->last_error = 'injected_subject_instant_read_failure';
            return null;
        }
        if (preg_match('/SELECT\s+([a-z_]+)\s+FROM\s+(\S+)\s+WHERE\s+id\s*=\s*(\d+)/i', $sql, $m)) {
            $table = $this->table($m[2]);
            foreach ($this->rows($table) as $row) if ((int) ($row['id'] ?? 0) === (int) $m[3]) return $row[$m[1]] ?? null;
            return null;
        }
        if (preg_match('/COALESCE\(MAX\(event_sequence\),0\)\s+FROM\s+(\S+)\s+WHERE\s+([a-z_]+)\s*=\s*(\d+)/i', $sql, $m)) {
            $max = 0;
            foreach ($this->rows($this->table($m[1])) as $row) {
                if ((int) ($row[$m[2]] ?? 0) === (int) $m[3]) $max = max($max, (int) ($row['event_sequence'] ?? 0));
            }
            return $max;
        }
        if (preg_match('/SELECT\s+attempt_count\s+FROM\s+(\S+)\s+WHERE\s+id\s*=\s*(\d+)/i', $sql, $m)) {
            foreach ($this->rows($this->table($m[1])) as $row) if ((int) $row['id'] === (int) $m[2]) return (int) $row['attempt_count'];
            return null;
        }
        return null;
    }
    public function get_row($sql) {
        $sql = preg_replace('/\s+FOR UPDATE\s*$/i', '', trim((string) $sql));
        $this->last_error = '';
        if (preg_match("/^SHOW COLUMNS FROM\s+(\S+)\s+LIKE\s+'([a-z_]+)'/i", $sql, $m)) {
            $table = $this->table($m[1]);
            if ($table === 'renewal_cycles' && in_array($m[2], array('automatic_charge_at', 'guarantee_deadline_at', 'boundary_derived_at'), true)) {
                if ($this->failSchemaProbeReads) { $this->last_error = 'injected_schema_probe_failure'; return null; }
                if (!$this->schemaColumnPresent) return null;
                return (object) array('Field' => $m[2]);
            }
            return null;
        }
        if (!preg_match('/FROM\s+(\S+)(?:\s+WHERE\s+(.*?))?(?:\s+ORDER BY\s+.*?)?(?:\s+LIMIT\s+\d+)?$/i', $sql, $m)) return null;
        $table = $this->table($m[1]);
        $where = isset($m[2]) ? trim($m[2]) : '';
        $rows = $this->rows($table);
        if ($table === 'renewal_cycle_events') {
            $eventType = preg_match("/event_type='([^']+)'/", $where, $em) ? $em[1] : '';
            $toState = preg_match("/to_state='([^']+)'/", $where, $tm) ? $tm[1] : '';
            $cycleId = preg_match('/([a-z_]*renewal_cycle_id)=(\d+)/i', $where, $cm) ? (int) $cm[2] : 0;
            foreach ($rows as $row) {
                if ($eventType !== '' && (string) ($row['event_type'] ?? '') !== $eventType) continue;
                if ($toState !== '' && (string) ($row['to_state'] ?? '') !== $toState) continue;
                if ($cycleId > 0 && (int) ($row['renewal_cycle_id'] ?? 0) !== $cycleId) continue;
                return (object) $row;
            }
            return null;
        }
        if ($rows === array()) return null;
        foreach ($rows as $row) if ($this->matchesWhere($row, $where)) return (object) $row;
        return null;
    }
    public function get_results($sql) {
        $sql = trim((string) $sql);
        $this->last_error = '';
        if ($this->failAttemptEventReads && str_contains($sql, 'notification_attempt_events')) {
            $this->last_error = 'injected_event_read_failure';
            return array();
        }
        if ($this->failWorkflowRuleReads && str_contains($sql, 'notification_workflow_rules')) {
            $this->last_error = 'injected_workflow_rule_read_failure';
            return array();
        }
        $now = gmdate('Y-m-d H:i:s');
        if (str_contains($sql, "state='leased'") && str_contains($sql, 'lease_expires_at<=')) {
            $rows = array();
            foreach ($this->rows('notification_attempts') as $row) {
                if ((string) $row['state'] === 'leased' && $row['finished_at'] === null && (string) $row['lease_expires_at'] <= $now) $rows[] = (object) $row;
            }
            return $rows;
        }
        if (str_contains($sql, "state='handed_off'") && str_contains($sql, 'finished_at IS NULL')) return array();
        if (str_contains($sql, 'JOIN wp_dzn_notifications n') && str_contains($sql, 'o.available_at<=')) {
            $expiresAt = preg_match("/o\\.expires_at>'([^']+)'/", $sql, $a) ? $a[1] : $now;
            $availableAt = preg_match("/o\\.available_at<='([^']+)'/", $sql, $b) ? $b[1] : $now;
            $out = array();
            foreach ($this->rows('platform_outbox') as $row) {
                if (($row['leased_at'] ?? null) !== null || (string) $row['status'] !== 'queued') continue;
                if ($row['scheduled_for'] === null || $row['expires_at'] === null) continue;
                if ((string) $row['expires_at'] <= $expiresAt || (string) $row['available_at'] > $availableAt) continue;
                $notification = null;
                foreach ($this->rows('notifications') as $n) if ((int) $n['id'] === (int) $row['notification_id']) $notification = $n;
                if (!$notification || (string) $notification['state'] !== 'queued') continue;
                $out[] = (object) $row;
            }
            return $out;
        }
        if (str_contains($sql, 'JOIN wp_dzn_notifications n') && str_contains($sql, 'o.expires_at<=')) {
            $limit = preg_match("/o\\.expires_at<='([^']+)'/", $sql, $a) ? $a[1] : $now;
            $out = array();
            foreach ($this->rows('platform_outbox') as $row) {
                if (($row['leased_at'] ?? null) !== null || (string) $row['status'] !== 'queued') continue;
                if ((string) $row['expires_at'] > $limit) continue;
                foreach ($this->rows('notifications') as $n) {
                    if ((int) $n['id'] === (int) $row['notification_id'] && (string) $n['state'] === 'queued') $out[] = (object) $row;
                }
            }
            return $out;
        }
        if (!preg_match('/FROM\s+(\S+)(?:\s+WHERE\s+(.*?))?(?:\s+ORDER BY\s+(.*?))?(?:\s+LIMIT\s+\d+)?$/i', $sql, $m)) return array();
        $table = $this->table($m[1]);
        $where = isset($m[2]) ? trim($m[2]) : '';
        $out = array();
        foreach ($this->rows($table) as $row) if ($this->matchesWhere($row, $where)) $out[] = (object) $row;
        $order = isset($m[3]) ? trim($m[3]) : '';
        if (str_starts_with($order, 'event_sequence')) usort($out, static fn($a, $b) => (int) $a->event_sequence <=> (int) $b->event_sequence);
        elseif (str_starts_with($order, 'attempt_sequence')) usort($out, static fn($a, $b) => (int) $a->attempt_sequence <=> (int) $b->attempt_sequence);
        elseif (str_starts_with($order, 'rule_kind')) usort($out, static fn($a, $b) => strcmp((string) $a->rule_kind, (string) $b->rule_kind) ?: strcmp((string) $a->rule_code, (string) $b->rule_code) ?: ((int) $a->ordinal <=> (int) $b->ordinal));
        return $out;
    }
    public function insert($table, array $data) {
        $table = $this->table($table);
        if (!isset($this->sequences[$table])) {
            $max = 0;
            foreach ($this->rows($table) as $row) $max = max($max, (int) ($row['id'] ?? 0));
            $this->sequences[$table] = $max;
        }
        $this->sequences[$table]++;
        if (!isset($data['id'])) $data['id'] = $this->sequences[$table];
        else $this->sequences[$table] = max($this->sequences[$table], (int) $data['id']);
        $this->tables[$table][] = $data;
        $this->insert_id = (int) $data['id'];
        return 1;
    }
    public function update($table, array $data, array $where) {
        $table = $this->table($table);
        $count = 0;
        foreach ($this->rows($table) as $index => $row) {
            foreach ($where as $column => $value) {
                if ($value === null) {
                    if (($row[$column] ?? null) !== null) continue 2;
                } elseif ((string) ($row[$column] ?? '') !== (string) $value) continue 2;
            }
            $changed = false;
            foreach ($data as $column => $value) if (($row[$column] ?? null) !== $value) { $row[$column] = $value; $changed = true; }
            $this->tables[$table][$index] = $row;
            if ($changed) $count++;
        }
        return $count;
    }
    public function rowsFor(string $table): array { return $this->rows($this->table($table)); }
    public function findRow(string $table, int $id): ?array {
        foreach ($this->rowsFor($table) as $row) if ((int) $row['id'] === $id) return $row;
        return null;
    }
    private function table(string $name): string {
        if (str_starts_with($name, $this->prefix . 'dzn_')) return substr($name, strlen($this->prefix . 'dzn_'));
        if (str_starts_with($name, $this->prefix)) return substr($name, strlen($this->prefix));
        return $name;
    }
    private function rows(string $table): array { return $this->tables[$table] ?? array(); }
    private function assignments(string $set): array {
        $out = array();
        foreach (explode(',', $set) as $part) {
            if (!preg_match('/^\s*([a-z_]+)\s*=\s*(.*?)\s*$/is', $part, $m)) continue;
            $column = strtolower($m[1]);
            $raw = trim($m[2]);
            if (preg_match('/^([a-z_]+)\s*\+\s*1$/i', $raw)) $out[$column] = '__INCREMENT__';
            elseif (strcasecmp($raw, 'NULL') === 0) $out[$column] = null;
            elseif (preg_match("/^'(.*)'$/s", $raw, $lit)) $out[$column] = str_replace("''", "'", $lit[1]);
            elseif (preg_match('/^-?\d+$/', $raw)) $out[$column] = (int) $raw;
            else $out[$column] = $raw;
        }
        return $out;
    }
    private function matchesWhere(array $row, string $where): bool {
        $where = trim($where);
        if ($where === '') return true;
        foreach (preg_split('/\s+AND\s+/i', $where) as $condition) {
            $condition = trim($condition);
            if ($condition === '') continue;
            if (preg_match('/^([a-z_]+)\s+IS\s+NULL$/i', $condition, $m)) {
                if (($row[strtolower($m[1])] ?? null) !== null) return false;
                continue;
            }
            if (preg_match('/^([a-z_]+)\s+IS\s+NOT\s+NULL$/i', $condition, $m)) {
                if (($row[strtolower($m[1])] ?? null) === null) return false;
                continue;
            }
            if (preg_match('/^([a-z_]+)\s*=\s*(.*)$/i', $condition, $m)) {
                $column = strtolower($m[1]);
                $raw = trim($m[2]);
                if (strcasecmp($raw, 'NULL') === 0) $expected = null;
                elseif (preg_match("/^'(.*)'$/s", $raw, $lit)) $expected = str_replace("''", "'", $lit[1]);
                elseif (preg_match('/^-?\d+$/', $raw)) $expected = (int) $raw;
                else $expected = $raw;
                $actual = $row[$column] ?? null;
                if ($expected === null) { if ($actual !== null) return false; }
                elseif ((string) $actual !== (string) $expected) return false;
                continue;
            }
            return false;
        }
        return true;
    }
}
$GLOBALS['wpdb'] = new DznAmbiguityFakeWpdb();

require_once dirname(__DIR__) . '/src/Core/Support/Identifier.php';
require_once dirname(__DIR__) . '/src/Core/Application/RecurringRule.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationRule.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationSupport.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationSchedule.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationRetry.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationRetry.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationEligibility.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationIntegrity.php';
require_once dirname(__DIR__) . '/src/Core/Application/StudentAccountClaimNotificationGuard.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationCopyPort.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationTransportPort.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationTransportRouter.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationRecipientReadPort.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationSubjectReadPort.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationWorkflowRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationOutboxRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationAttemptRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationSuppressionRepository.php';
require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/NotificationTemplateRepository.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationDispatchService.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationSystemActor.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationDispatchWorker.php';
require_once dirname(__DIR__) . '/src/Core/Application/NotificationReadService.php';
require_once dirname(__DIR__) . '/src/Integrations/Notifications/CompositeNotificationTransport.php';

use Delnavazan\Platform\Core\Application\NotificationCopyPort;
use Delnavazan\Platform\Core\Application\NotificationDispatchService;
use Delnavazan\Platform\Core\Application\NotificationDispatchWorker;
use Delnavazan\Platform\Core\Application\NotificationIntegrity;
use Delnavazan\Platform\Core\Application\NotificationRecipientReadPort;
use Delnavazan\Platform\Core\Application\NotificationRule;
use Delnavazan\Platform\Core\Application\NotificationRetry;
use Delnavazan\Platform\Core\Application\NotificationReadService;
use Delnavazan\Platform\Core\Application\NotificationSchedule;
use Delnavazan\Platform\Core\Application\NotificationSubjectReadPort;
use Delnavazan\Platform\Core\Application\NotificationSupport;
use Delnavazan\Platform\Core\Application\NotificationTransportPort;
use Delnavazan\Platform\Core\Application\NotificationTransportRouter;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationSuppressionRepository;
use Delnavazan\Platform\Integrations\Notifications\CompositeNotificationTransport;

final class DznAmbPort implements NotificationTransportPort {
    public int $calls = 0;
    public function __construct(public array $result) {}
    public function handoff(array $authorisedCommand): array { $this->calls++; return $this->result; }
}
final class DznAmbCopy implements NotificationCopyPort {
    public function render(int $templateVersionId, string $channel, string $locale, array $parameters): ?array {
        return array('subject' => 's', 'body' => $channel . ' body');
    }
}
final class DznAmbContacts implements NotificationRecipientReadPort {
    public function recipient(string $audience, string $recipientKind, int $subjectAggregateId): ?array {
        return array(
            'resolvable' => true, 'opted_in' => true, 'guardian_authority_present' => true,
            'recipient_digest' => str_repeat('c', 64), 'contact_digest' => str_repeat('e', 64),
            'timezone' => 'Australia/Brisbane', 'academy_timezone' => 'Australia/Brisbane', 'locale' => 'fa-IR',
            'route' => 'mobile',
        );
    }
}
final class DznAmbSubjects implements NotificationSubjectReadPort {
    public function __construct(public ?string $instant = null) {}
    public function subject(string $aggregate, int $aggregateId, ?string $instantColumn): ?array {
        return array('exists' => true, 'instant' => $this->instant, 'timezone' => 'Australia/Brisbane', 'subject_reference_digest' => str_repeat('d', 64));
    }
}

$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException('ORP-NOT-005 canonical ambiguity: ' . $message); };
$db = $GLOBALS['wpdb'];

function dzn_amb_seed(DznAmbiguityFakeWpdb $db): void {
    $db->reset();
    $now = gmdate('Y-m-d H:i:s');
    $observed = NotificationSupport::addSeconds($now, -60);
    if ($observed === null) throw new RuntimeException('fixture observed_at invalid');
    $rules = array();
    $add = static function (string $kind, string $code, int $ordinal = 1, ?string $a = null, ?string $b = null, ?int $c = null, ?int $d = null) use (&$rules, $now): void {
        $rules[] = array(
            'id' => count($rules) + 1, 'workflow_version_id' => 1, 'rule_kind' => $kind, 'rule_code' => $code,
            'ordinal' => $ordinal, 'parameter_a' => $a, 'parameter_b' => $b, 'parameter_c' => $c, 'parameter_d' => $d,
            'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1,
        );
    };
    $add('eligibility', 'subject_exists', 1, 'renewal_cycle');
    $add('eligibility', 'subject_state_is', 1, 'renewal_cycle', 'lapsed');
    $add('eligibility', 'recipient_resolvable');
    $add('eligibility', 'recipient_opted_in');
    $add('eligibility', 'guardian_authority_present');
    $add('eligibility', 'not_suppressed');
    $add('schedule', 'immediate');
    $add('schedule', 'expiry', 1, '1440');
    $add('retry', 'retry', 1, '3');
    $add('retry', 'retry', 2, '1');
    $add('retry', 'retry', 3, '10000');
    $add('retry', 'retry', 4, '1');
    $add('retry', 'retry', 5, '0');
    $scheduleRows = array_values(array_filter($rules, static fn(array $r): bool => $r['rule_kind'] === 'schedule'));
    $composition = NotificationSchedule::validateComposition($scheduleRows, 'P');
    $derived = NotificationSchedule::derive($composition, array('observed_at' => $observed, 'timezone' => '', 'deferral_count' => 0, 'subject_instant' => null));
    $digestRows = array_map(static fn(array $r): array => $r, $rules);
    $ruleSetDigest = NotificationIntegrity::ruleSetDigest($digestRows);
    $recipientDigest = str_repeat('c', 64);
    $keyDigest = NotificationSupport::notificationKeyDigest('renewal.term_lapsed', 1, 'TERM_LAPSED', 'student', $recipientDigest, 'renewal_cycle', 1, (string) $derived['coalesce_bucket']);
    $envelope = NotificationSupport::encryptEnvelope(array());
    if ($envelope === null) throw new RuntimeException('sodium envelope unavailable');
    $contract = NotificationSupport::variableContract(array());
    $db->tables['notification_workflows'] = array(array('id' => 1, 'workflow_key' => 'renewal.term_lapsed', 'purpose' => 'notification', 'state' => 'active', 'active_version_id' => 1, 'workflow_version' => 2));
    $db->tables['notification_workflow_versions'] = array(array(
        'id' => 1, 'workflow_id' => 1, 'version_number' => 1, 'intent_key' => 'TERM_LAPSED',
        'audience' => 'student', 'recipient_kind' => 'student', 'template_id' => 1, 'locale' => 'fa',
        'state' => 'active', 'active_slot' => 1, 'intent_active_slot' => 1,
        'rule_set_digest' => $ruleSetDigest, 'rule_frozen_at' => $now,
    ));
    $db->tables['notification_workflow_rules'] = $rules;
    $db->tables['notification_template_versions'] = array(array(
        'id' => 1, 'template_id' => 1, 'version_number' => 1, 'locale' => 'fa', 'state' => 'active',
        'variable_contract' => '', 'required_variable_count' => 0,
        'variable_contract_digest' => $contract['variable_contract_digest'],
    ));
    $db->tables['notification_rendered_snapshots'] = array(array(
        'id' => 1, 'notification_id' => 1, 'template_version_id' => 1, 'sequence' => 1,
        'variable_codes' => '', 'variable_count' => 0,
        'params_digest' => NotificationSupport::paramsDigest(array()),
        'rendered_params_envelope' => $envelope['envelope'], 'cipher_version' => $envelope['cipher_version'],
    ));
    $db->tables['renewal_cycle_events'] = array(array(
        'id' => 1, 'renewal_cycle_id' => 1, 'event_sequence' => 1, 'event_type' => 'lapsed',
        'from_state' => 'pending', 'to_state' => 'lapsed', 'occurred_at' => $observed, 'recorded_at' => $observed,
    ));
    $db->tables['notifications'] = array(array(
        'id' => 1, 'state' => 'queued', 'intent_key' => 'TERM_LAPSED', 'audience' => 'student', 'recipient_kind' => 'student',
        'workflow_id' => 1, 'workflow_version_id' => 1, 'recipient_contact_envelope' => null, 'template_version_id' => 1, 'rendered_snapshot_id' => 1, 'outbox_id' => 1,
        'subject_aggregate' => 'renewal_cycle', 'subject_aggregate_id' => 1,
        'subject_reference_digest' => str_repeat('d', 64), 'recipient_digest' => $recipientDigest,
        'notification_key_digest' => $keyDigest, 'reference_code' => null,
        'observed_at' => $observed, 'timezone' => '', 'deferral_count' => 0,
        'schedule_anchor_at' => $derived['schedule_anchor_at'], 'scheduled_for' => $derived['scheduled_for'], 'expires_at' => $derived['expires_at'],
        'failure_reason_code' => null, 'suppression_id' => null, 'notification_version' => 1, 'updated_by' => 1,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1,
    ));
    $db->tables['platform_outbox'] = array(array(
        'id' => 1, 'notification_id' => 1, 'status' => 'queued',
        'available_at' => $derived['scheduled_for'], 'scheduled_for' => $derived['scheduled_for'],
        'expires_at' => $derived['expires_at'], 'deferral_count' => 0,
        'leased_at' => null, 'lease_token_digest' => null, 'processed_at' => null,
        'attempt_count' => 0, 'failure_reason_code' => null, 'invitation_id' => null, 'generation_id' => null,
        'workflow_key' => 'renewal.term_lapsed', 'workflow_version' => 1, 'intent_key' => 'TERM_LAPSED', 'created_at' => $now,
    ));
    $db->tables['notification_attempts'] = array();
    $db->tables['notification_attempt_events'] = array();
    $db->tables['notification_events'] = array();
    $db->tables['notification_commands'] = array();
}
function dzn_amb_seed_legacy_retry(DznAmbiguityFakeWpdb $db, bool $includeHandedOffEvent = true): void {
    dzn_amb_seed($db);
    $now = gmdate('Y-m-d H:i:s');
    $finished = NotificationSupport::addSeconds($now, -10);
    $notification = $db->findRow('notifications', 1);
    $policy = array('retry_max_attempts' => 3, 'retry_initial_backoff_seconds' => 1, 'retry_backoff_multiplier_bp' => 10000, 'retry_max_backoff_seconds' => 1, 'retry_jitter_bp' => 0);
    $closure = NotificationRetry::closure($policy, array(
        'attempt_sequence' => 1, 'finished_at' => $finished,
        'expires_at' => $notification['expires_at'],
        'notification_key_digest' => $notification['notification_key_digest'], 'workflow_version' => 1,
    ));
    if ($closure['re_arm'] !== true) throw new RuntimeException('legacy retry fixture must derive a rearm schedule');
    $evidence = NotificationSupport::retryEvidenceDigest($notification['notification_key_digest'], 1, (int) $closure['applied_jitter_bp'], (int) $closure['backoff_seconds']);
    $db->tables['notification_attempts'] = array(array(
        'id' => 1, 'uid' => 'legacyattempt00000000000001', 'notification_id' => 1, 'outbox_id' => 1, 'attempt_sequence' => 1,
        'lease_token_digest' => str_repeat('a', 64), 'state' => 'failed', 'leased_at' => $finished, 'lease_expires_at' => $finished,
        'finished_at' => $finished, 'outcome_code' => 'retryable', 'failure_class' => 'retryable', 'duration_ms' => null,
        'applied_jitter_bp' => $closure['applied_jitter_bp'], 'base_backoff_seconds' => $closure['base_backoff_seconds'],
        'backoff_seconds' => $closure['backoff_seconds'], 'next_available_at' => $closure['next_available_at'],
        'attempt_version' => 2, 'created_at' => $finished, 'updated_at' => $finished, 'created_by' => 1, 'updated_by' => 1,
    ));
    $base = array('attempt_id' => 1, 'occurred_at' => $finished, 'recorded_at' => $finished, 'recorded_by' => 1, 'created_at' => $finished, 'created_by' => 1);
    $events = array(
        array('id' => 1, 'uid' => 'legacyev000000000000000001', 'event_sequence' => 1, 'event_type' => 'leased', 'from_state' => null, 'to_state' => 'leased', 'reason_code' => 'leased', 'evidence_reference_digest' => null) + $base,
    );
    if ($includeHandedOffEvent) {
        $events[] = array('id' => 2, 'uid' => 'legacyev000000000000000002', 'event_sequence' => 2, 'event_type' => 'handed_off', 'from_state' => 'leased', 'to_state' => 'handed_off', 'reason_code' => 'handed_off', 'evidence_reference_digest' => null) + $base;
        $events[] = array('id' => 3, 'uid' => 'legacyev000000000000000003', 'event_sequence' => 3, 'event_type' => 'failed', 'from_state' => 'handed_off', 'to_state' => 'failed', 'reason_code' => 'retryable', 'evidence_reference_digest' => null) + $base;
        $events[] = array('id' => 4, 'uid' => 'legacyev000000000000000004', 'event_sequence' => 4, 'event_type' => 'retry_scheduled', 'from_state' => 'failed', 'to_state' => 'failed', 'reason_code' => 'retryable', 'evidence_reference_digest' => $evidence) + $base;
    } else {
        $events[] = array('id' => 2, 'uid' => 'legacyev000000000000000002', 'event_sequence' => 2, 'event_type' => 'failed', 'from_state' => 'handed_off', 'to_state' => 'failed', 'reason_code' => 'retryable', 'evidence_reference_digest' => null) + $base;
        $events[] = array('id' => 3, 'uid' => 'legacyev000000000000000003', 'event_sequence' => 3, 'event_type' => 'retry_scheduled', 'from_state' => 'failed', 'to_state' => 'failed', 'reason_code' => 'retryable', 'evidence_reference_digest' => $evidence) + $base;
    }
    $db->tables['notification_attempt_events'] = $events;
    $db->tables['notification_events'] = array(
        array('id' => 1, 'uid' => 'legacynoticeev000000000001', 'notification_id' => 1, 'event_sequence' => 1, 'event_type' => 'queued', 'from_state' => 'dispatching', 'to_state' => 'queued', 'reason_code' => 'retryable', 'evidence_channel' => 'system', 'evidence_reference_digest' => str_repeat('f', 64), 'evidence_at' => $finished, 'occurred_at' => $finished, 'recorded_at' => $finished, 'recorded_by' => 1, 'created_at' => $finished, 'created_by' => 1),
        array('id' => 2, 'uid' => 'legacynoticeev000000000002', 'notification_id' => 1, 'event_sequence' => 2, 'event_type' => 'retry_scheduled', 'from_state' => 'queued', 'to_state' => 'queued', 'reason_code' => 'retryable', 'evidence_channel' => 'system', 'evidence_reference_digest' => $evidence, 'evidence_at' => $finished, 'occurred_at' => $finished, 'recorded_at' => $finished, 'recorded_by' => 1, 'created_at' => $finished, 'created_by' => 1),
    );
}
function dzn_amb_seed_tier_f(DznAmbiguityFakeWpdb $db, bool $instantPresent = true): array {
    dzn_amb_seed($db);
    $now = gmdate('Y-m-d H:i:s');
    $observed = NotificationSupport::addSeconds($now, -60);
    $subjectInstant = NotificationSupport::addSeconds($now, 3600);
    $rules = array();
    $add = static function (string $kind, string $code, int $ordinal = 1, ?string $a = null, ?string $b = null, ?int $c = null) use (&$rules, $now): void {
        $rules[] = array(
            'id' => count($rules) + 1, 'workflow_version_id' => 1, 'rule_kind' => $kind, 'rule_code' => $code,
            'ordinal' => $ordinal, 'parameter_a' => $a, 'parameter_b' => $b, 'parameter_c' => $c, 'parameter_d' => null,
            'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1,
        );
    };
    $add('eligibility', 'subject_exists', 1, 'renewal_cycle');
    $add('eligibility', 'subject_state_is', 1, 'renewal_cycle', 'pending');
    $add('eligibility', 'recipient_resolvable');
    $add('eligibility', 'recipient_opted_in');
    $add('eligibility', 'guardian_authority_present');
    $add('eligibility', 'not_suppressed');
    $add('eligibility', 'subject_instant_in_future');
    $add('eligibility', 'lead_time_at_least', 1, null, null, 60);
    $add('schedule', 'lead_time', 1, '120');
    $add('schedule', 'expiry', 1, '1440');
    $add('retry', 'retry', 1, '3');
    $add('retry', 'retry', 2, '1');
    $add('retry', 'retry', 3, '10000');
    $add('retry', 'retry', 4, '1');
    $add('retry', 'retry', 5, '0');
    $scheduleRows = array_values(array_filter($rules, static fn(array $r): bool => $r['rule_kind'] === 'schedule'));
    $composition = NotificationSchedule::validateComposition($scheduleRows, 'F');
    $derived = NotificationSchedule::derive($composition, array('observed_at' => $observed, 'subject_instant' => $subjectInstant, 'timezone' => '', 'deferral_count' => 0));
    $digest = NotificationIntegrity::ruleSetDigest($rules);
    $db->tables['notification_workflow_versions'][0]['intent_key'] = 'AUTOMATIC_RENEWAL_UPCOMING';
    $db->tables['notification_workflow_versions'][0]['rule_set_digest'] = $digest;
    $db->tables['notification_workflows'][0]['workflow_key'] = 'renewal.automatic_upcoming';
    $db->tables['notification_workflow_rules'] = $rules;
    $db->tables['renewal_cycle_events'] = array(array(
        'id' => 1, 'renewal_cycle_id' => 1, 'event_sequence' => 1, 'event_type' => 'opened',
        'from_state' => null, 'to_state' => 'pending', 'occurred_at' => $observed, 'recorded_at' => $observed,
    ));
    $db->tables['renewal_cycles'] = $instantPresent ? array(array('id' => 1, 'automatic_charge_at' => $subjectInstant)) : array();
    $notification = $db->findRow('notifications', 1);
    $notification['intent_key'] = 'AUTOMATIC_RENEWAL_UPCOMING';
    $notification['subject_aggregate_id'] = 1;
    $notification['observed_at'] = $observed;
    $notification['schedule_anchor_at'] = $derived['schedule_anchor_at'];
    $notification['scheduled_for'] = $derived['scheduled_for'];
    $notification['expires_at'] = $derived['expires_at'];
    $notification['notification_key_digest'] = NotificationSupport::notificationKeyDigest('renewal.automatic_upcoming', 1, 'AUTOMATIC_RENEWAL_UPCOMING', 'student', (string) $notification['recipient_digest'], 'renewal_cycle', 1, (string) $derived['coalesce_bucket']);
    $db->tables['notifications'] = array($notification);
    $outbox = $db->findRow('platform_outbox', 1);
    $outbox['workflow_key'] = 'renewal.automatic_upcoming';
    $outbox['intent_key'] = 'AUTOMATIC_RENEWAL_UPCOMING';
    $outbox['scheduled_for'] = $derived['scheduled_for'];
    $outbox['expires_at'] = $derived['expires_at'];
    $outbox['available_at'] = $derived['scheduled_for'];
    $db->tables['platform_outbox'] = array($outbox);
    return array('subject_instant' => $subjectInstant);
}
function dzn_amb_add_tier_f_second(DznAmbiguityFakeWpdb $db, string $subjectInstant, bool $instantPresent = true): void {
    $notification = $db->findRow('notifications', 1);
    $outbox = $db->findRow('platform_outbox', 1);
    $notification['id'] = 2;
    $notification['outbox_id'] = 2;
    $notification['subject_aggregate_id'] = 2;
    $notification['recipient_digest'] = str_repeat('e', 64);
    $notification['notification_key_digest'] = NotificationSupport::notificationKeyDigest('renewal.automatic_upcoming', 1, 'AUTOMATIC_RENEWAL_UPCOMING', 'student', str_repeat('e', 64), 'renewal_cycle', 2, '');
    $outbox['id'] = 2;
    $outbox['notification_id'] = 2;
    $outbox['leased_at'] = null;
    $outbox['lease_token_digest'] = null;
    $outbox['attempt_count'] = 0;
    $outbox['failure_reason_code'] = null;
    $db->tables['notifications'][] = $notification;
    $db->tables['platform_outbox'][] = $outbox;
    $event = $db->tables['renewal_cycle_events'][0];
    $event['id'] = 2;
    $event['renewal_cycle_id'] = 2;
    $db->tables['renewal_cycle_events'][] = $event;
    if ($instantPresent) $db->tables['renewal_cycles'][] = array('id' => 2, 'automatic_charge_at' => $subjectInstant);
}
function dzn_amb_add_healthy_notification(DznAmbiguityFakeWpdb $db): void {
    $notification = $db->findRow('notifications', 1);
    $outbox = $db->findRow('platform_outbox', 1);
    $notification['id'] = 2;
    $notification['outbox_id'] = 2;
    $notification['recipient_digest'] = str_repeat('e', 64);
    $notification['notification_key_digest'] = NotificationSupport::notificationKeyDigest('renewal.term_lapsed', 1, 'TERM_LAPSED', 'student', str_repeat('e', 64), 'renewal_cycle', 1, '');
    $outbox['id'] = 2;
    $outbox['notification_id'] = 2;
    $outbox['leased_at'] = null;
    $outbox['lease_token_digest'] = null;
    $outbox['attempt_count'] = 0;
    $outbox['failure_reason_code'] = null;
    $db->tables['notifications'][] = $notification;
    $db->tables['platform_outbox'][] = $outbox;
}
function dzn_amb_service(DznAmbiguityFakeWpdb $db, NotificationTransportPort $transport, array $channels = array('whatsapp'), ?string $subjectInstant = null): NotificationDispatchService {
    $bindings = array();
    $contact = array('route' => 'mobile', 'locale' => 'fa-IR', 'whatsapp' => '+61400123456', 'sms' => '+61400123456');
    foreach ($channels as $channel) {
        $bindings[] = array('channel' => $channel, 'configured' => true, 'port' => $transport);
        $contact[$channel . '_eligible'] = true;
    }
    $composite = new CompositeNotificationTransport(
        new NotificationTransportRouter($bindings),
        new DznAmbCopy(),
        static fn(array $command): array => $contact
    );
    return new NotificationDispatchService(
        null, null, null, null, $composite, new DznAmbSubjects($subjectInstant), new DznAmbContacts(), new NotificationSuppressionRepository()
    );
}
function dzn_amb_worker(DznAmbiguityFakeWpdb $db, NotificationTransportPort $transport, array $channels = array('whatsapp'), ?string $subjectInstant = null): NotificationDispatchWorker {
    return new NotificationDispatchWorker(dzn_amb_service($db, $transport, $channels, $subjectInstant));
}

/* 1. WhatsApp-only ambiguity never rearms and a later worker pass never calls the provider again. */
dzn_amb_seed($db);
$ambiguous = new DznAmbPort(array('acknowledged' => false, 'permanent_failure' => null, 'ambiguous' => true, 'provider_outcome' => 'provider_acknowledgement_unconfirmed'));
$worker = dzn_amb_worker($db, $ambiguous);
$first = $worker->runOnce();
$fail(($first['claim']['claimed'] ?? false) === true, 'the WhatsApp-only scenario must claim its lease: '.json_encode($first));
$fail(($first['handoff']['handed_off'] ?? false) === true, 'the WhatsApp-only scenario must hand off once');
$fail($ambiguous->calls === 1, 'the WhatsApp-only ambiguity must call the provider exactly once');
$notification = $db->findRow('notifications', 1);
$attempt = $db->findRow('notification_attempts', 1);
$outbox = $db->findRow('platform_outbox', 1);
$fail((string) $notification['state'] === 'failed' && (string) $notification['failure_reason_code'] === 'provider_outcome_unknown', 'ambiguous hand-off must close terminal provider_outcome_unknown');
$fail((string) $attempt['state'] === 'failed' && (string) $attempt['failure_class'] === 'terminal' && (string) $attempt['outcome_code'] === 'provider_outcome_unknown' && $attempt['finished_at'] !== null, 'ambiguous attempt must close terminal without retry schedule');
$fail($attempt['next_available_at'] === null && $attempt['applied_jitter_bp'] === null, 'ambiguous attempt must persist no retry schedule');
$fail((string) $outbox['status'] === 'failed' && $outbox['failure_reason_code'] === 'provider_outcome_unknown', 'ambiguous outbox row must close failed');
$later = $worker->runOnce();
$fail(($later['claim']['claimed'] ?? true) === false && $ambiguous->calls === 1, 'a later worker pass must not call the provider again for ambiguous closure');
$fail(count($db->rowsFor('notification_attempts')) === 1, 'a later worker pass must not create another attempt');

/* 2. Accepted sibling + ambiguous leg stays dispatched with durable bounded evidence and never rearms. */
dzn_amb_seed($db);
$ambiguousLeg = new DznAmbPort(array('acknowledged' => false, 'permanent_failure' => null, 'ambiguous' => true, 'provider_outcome' => 'provider_acknowledgement_unconfirmed'));
$acceptedLeg = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$mixedTransport = new class($ambiguousLeg, $acceptedLeg) implements NotificationTransportPort {
    public function __construct(private DznAmbPort $ambiguous, private DznAmbPort $accepted) {}
    public function handoff(array $authorisedCommand): array {
        return ($authorisedCommand['channel'] ?? '') === 'whatsapp' ? $this->ambiguous->handoff($authorisedCommand) : $this->accepted->handoff($authorisedCommand);
    }
};
$mixedComposite = new CompositeNotificationTransport(
    new NotificationTransportRouter(array(array('channel' => 'whatsapp', 'configured' => true, 'port' => $mixedTransport), array('channel' => 'sms', 'configured' => true, 'port' => $mixedTransport))),
    new DznAmbCopy(),
    static fn(array $command): array => array('route' => 'mobile', 'locale' => 'fa-IR', 'whatsapp_eligible' => true, 'sms_eligible' => true, 'whatsapp' => '+61400123456', 'sms' => '+61400123456')
);
$mixedWorker = new NotificationDispatchWorker(new NotificationDispatchService(null, null, null, null, $mixedComposite, new DznAmbSubjects(), new DznAmbContacts(), new NotificationSuppressionRepository()));
$mixedFirst = $mixedWorker->runOnce();
$fail(($mixedFirst['claim']['claimed'] ?? false) === true, 'the mixed scenario must claim its lease');
$fail($ambiguousLeg->calls === 1 && $acceptedLeg->calls === 1, 'accepted sibling and ambiguous leg must each reach their channel once');
$notification = $db->findRow('notifications', 1);
$attempt = $db->findRow('notification_attempts', 1);
$outbox = $db->findRow('platform_outbox', 1);
$fail((string) $notification['state'] === 'dispatched' && $notification['failure_reason_code'] === null, 'accepted sibling plus ambiguous leg must stay dispatched');
$fail((string) $attempt['state'] === 'acknowledged' && (string) $attempt['outcome_code'] === 'acknowledged' && $attempt['failure_class'] === null, 'accepted sibling must close the acknowledged attempt shape');
$attemptEvents = $db->rowsFor('notification_attempt_events');
$lastAttemptEvent = end($attemptEvents);
$dispatchedEvents = array_values(array_filter($db->rowsFor('notification_events'), static fn(array $r): bool => (string) $r['event_type'] === 'dispatched'));
$diagnostic = (string) ($lastAttemptEvent['reason_code'] ?? '');
$fail($diagnostic !== 'acknowledged' && str_contains($diagnostic, 'whatsapp=ambiguous') && str_contains($diagnostic, 'sms=acknowledged'), 'accepted-plus-ambiguous closure must retain bounded per-channel diagnostic, got ' . $diagnostic);
$fail(NotificationRule::acknowledgementDiagnostic($diagnostic), 'the persisted partial diagnostic must be in the closed safe vocabulary');
$fail(count($dispatchedEvents) === 1 && (string) $dispatchedEvents[0]['reason_code'] === $diagnostic, 'the notification dispatched event must carry the same partial diagnostic');
$fail((string) $outbox['status'] === 'dispatched' && $outbox['processed_at'] !== null, 'accepted sibling outbox row must close dispatched');
$mixedLater = $mixedWorker->runOnce();
$fail(($mixedLater['claim']['claimed'] ?? true) === false && $ambiguousLeg->calls === 1 && $acceptedLeg->calls === 1, 'a later worker pass must never replay accepted sibling or ambiguous leg');
$fail(count($db->rowsFor('notification_attempts')) === 1, 'accepted-plus-ambiguous closure must not create another attempt');

/* 3. An explicit proven pre-send retry rearms and reaches the provider on the later pass. */
dzn_amb_seed($db);
$retryPort = new DznAmbPort(array('acknowledged' => false, 'permanent_failure' => null, 'pre_send_retryable' => true));
$retryWorker = dzn_amb_worker($db, $retryPort);
$retryFirst = $retryWorker->runOnce();
$fail(($retryFirst['claim']['claimed'] ?? false) === true, 'the proven pre-send retry scenario must claim its lease');
$fail($retryPort->calls === 1, 'the pre-send retry scenario must call the provider once before rearming');
$notification = $db->findRow('notifications', 1);
$attempt = $db->findRow('notification_attempts', 1);
$outbox = $db->findRow('platform_outbox', 1);
$fail((string) $notification['state'] === 'queued', 'a proven pre-send retry must rearm the notification to queued');
$fail((string) $attempt['state'] === 'failed' && (string) $attempt['failure_class'] === 'retryable' && (string) $attempt['outcome_code'] === NotificationRule::PRE_SEND_RETRY_OUTCOME, 'the verified pre-send retry attempt must close with explicit non-acceptance proof');
$fail($attempt['next_available_at'] !== null && (string) $attempt['next_available_at'] > gmdate('Y-m-d H:i:s'), 'the rearmed retry must persist a future next_available_at');
$fail((string) $outbox['status'] === 'queued' && (string) $outbox['available_at'] === (string) $attempt['next_available_at'], 'the outbox rearm must move available_at to the persisted instant');
$fail($retryWorker->runOnce()['claim']['claimed'] === false && $retryPort->calls === 1, 'before the rearmed instant the worker must not call the provider again');
/* Wait for the persisted rearm instant to become due; no mirrored value is rewritten. */
$deadline = microtime(true) + 5.0;
while (gmdate('Y-m-d H:i:s') < (string) $attempt['next_available_at'] && microtime(true) < $deadline) usleep(100000);
$fail(gmdate('Y-m-d H:i:s') >= (string) $attempt['next_available_at'], 'the short retry policy must become due inside the test window');
$retryPort->result = array('acknowledged' => true, 'permanent_failure' => null);
$retrySecond = $retryWorker->runOnce();
$fail(($retrySecond['claim']['claimed'] ?? false) === true && ($retrySecond['claim']['attempt_sequence'] ?? 0) === 2, 'the due rearmed retry must claim attempt 2');
$fail($retryPort->calls === 2, 'the later due pass must call the provider exactly one more time');
$notification = $db->findRow('notifications', 1);
$attempts = $db->rowsFor('notification_attempts');
$fail(count($attempts) === 2 && (string) $notification['state'] === 'dispatched', 'the retried notification must close dispatched after attempt 2');
$fail((string) $attempts[1]['state'] === 'acknowledged' && (string) $attempts[1]['outcome_code'] === 'acknowledged', 'attempt 2 must close acknowledged');

/* 4. A due legacy generic retry that followed a hand-off is refused before leasing; no provider call,
      no new attempt and the original attempt/evidence history stays intact and readable for review. */
dzn_amb_seed_legacy_retry($db, true);
$legacyAttemptBefore = $db->findRow('notification_attempts', 1);
$legacyAttemptEventsBefore = $db->rowsFor('notification_attempt_events');
$legacyPort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$legacyWorker = dzn_amb_worker($db, $legacyPort);
$legacyFirst = $legacyWorker->runOnce();
$fail(($legacyFirst['claim']['claimed'] ?? true) === false && ($legacyFirst['claim']['reason'] ?? '') === 'provider_outcome_unknown', 'a due legacy hand-off retry must be refused before leasing: ' . json_encode($legacyFirst));
$fail($legacyPort->calls === 0, 'a refused legacy retry must make zero provider calls');
$fail(count($db->rowsFor('notification_attempts')) === 1 && $db->findRow('notification_attempts', 1) === $legacyAttemptBefore, 'the legacy attempt row must remain untouched for review');
$fail($db->rowsFor('notification_attempt_events') === $legacyAttemptEventsBefore, 'the legacy attempt event evidence must remain untouched for review');
$legacyNotificationAfter = $db->findRow('notifications', 1);
$fail((string) $legacyNotificationAfter['state'] === 'failed' && (string) $legacyNotificationAfter['failure_reason_code'] === 'provider_outcome_unknown', 'the unproven legacy retry must close terminal provider_outcome_unknown for review');
$legacyRead = (new NotificationReadService())->one(1);
$fail(($legacyRead['state'] ?? '') === 'failed' && (int) count($db->rowsFor('notification_attempts')) === 1, 'the refused legacy aggregate and its preserved attempt history must remain readable through the protected seam');
$legacyLater = $legacyWorker->runOnce();
$fail(($legacyLater['claim']['claimed'] ?? true) === false && $legacyPort->calls === 0, 'a later worker pass must never resend the refused legacy retry');

/* 4b. A failed attempt-event SELECT fails closed with zero leases, calls and preserved evidence. */
dzn_amb_seed_legacy_retry($db, true);
$db->failAttemptEventReads = true;
$failurePort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$failureWorker = dzn_amb_worker($db, $failurePort);
$failureError = null;
try { $failureWorker->runOnce(); } catch (Throwable $e) { $failureError = $e->getMessage(); }
$fail($failureError === 'diagnostic_query_failed', 'an unreadable attempt event history must fail closed as a storage failure: ' . var_export($failureError, true));
$fail($failurePort->calls === 0, 'an unreadable attempt event history must make zero provider calls');
$failureNotification = $db->findRow('notifications', 1);
$failureOutbox = $db->findRow('platform_outbox', 1);
$fail(count($db->rowsFor('notification_attempts')) === 1 && $db->findRow('notification_attempts', 1) === $legacyAttemptBefore, 'an unreadable event history must leave the attempt untouched');
$fail($db->rowsFor('notification_attempt_events') === $legacyAttemptEventsBefore, 'an unreadable event history must preserve the stored attempt events');
$fail((string) $failureNotification['state'] === 'queued' && (string) $failureOutbox['status'] === 'queued' && (int) $failureOutbox['attempt_count'] === 0, 'an unreadable event history must not acquire a lease or mutate queue state');
$db->failAttemptEventReads = false;
$failureLater = $failureWorker->runOnce();
$fail(($failureLater['claim']['claimed'] ?? true) === false && ($failureLater['claim']['reason'] ?? '') === 'provider_outcome_unknown' && $failurePort->calls === 0, 'after readability returns the same legacy retry must refuse terminally with zero provider calls');
$fail(count($db->rowsFor('notification_attempts')) === 1 && $db->findRow('notification_attempts', 1) === $legacyAttemptBefore && $db->rowsFor('notification_attempt_events') === $legacyAttemptEventsBefore, 'legacy refusal after recovery must preserve the original attempt evidence');

/* 4c. A partial history missing its handed_off event but retaining from_state=handed_off fails closed. */
dzn_amb_seed_legacy_retry($db, false);
$partialAttempt = $db->findRow('notification_attempts', 1);
$partialEvents = $db->rowsFor('notification_attempt_events');
$partialPort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$partialWorker = dzn_amb_worker($db, $partialPort);
$partialRun = $partialWorker->runOnce();
$fail(($partialRun['claim']['claimed'] ?? true) === false, 'a partial attempt history missing handed_off must fail closed without leasing');
$fail($partialPort->calls === 0, 'a partial attempt history must make zero provider calls');
$partialOutbox = $db->findRow('platform_outbox', 1);
$partialNotification = $db->findRow('notifications', 1);
$fail(count($db->rowsFor('notification_attempts')) === 1 && $db->findRow('notification_attempts', 1) === $partialAttempt && $db->rowsFor('notification_attempt_events') === $partialEvents, 'a partial attempt history must preserve all attempt evidence');
$fail((string) $partialOutbox['status'] === 'failed' && (string) $partialOutbox['failure_reason_code'] === 'provider_outcome_unknown' && (int) $partialOutbox['attempt_count'] === 0 && (string) $partialNotification['state'] === 'failed' && (string) $partialNotification['failure_reason_code'] === 'provider_outcome_unknown', 'a partial attempt history must be isolated for review with no lease acquired');

/* 4d. A malformed due item ahead of a healthy item is isolated, and the healthy item progresses in the same claim pass. */
dzn_amb_seed_legacy_retry($db, false);
$malformedAttempt = $db->findRow('notification_attempts', 1);
$malformedEvents = $db->rowsFor('notification_attempt_events');
dzn_amb_add_healthy_notification($db);
$healthyPort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$healthyWorker = dzn_amb_worker($db, $healthyPort);
$healthyRun = $healthyWorker->runOnce();
$fail(($healthyRun['claim']['claimed'] ?? false) === true && (int) ($healthyRun['claim']['notification_id'] ?? 0) === 2, 'a malformed first candidate must not stall the healthy queued notification: ' . json_encode($healthyRun));
$fail($healthyPort->calls === 1, 'only the healthy notification may reach the provider');
$malformedNotification = $db->findRow('notifications', 1);
$healthyNotification = $db->findRow('notifications', 2);
$healthyOutbox = $db->findRow('platform_outbox', 2);
$fail((string) $malformedNotification['state'] === 'failed' && (string) $malformedNotification['failure_reason_code'] === 'provider_outcome_unknown', 'the malformed item must be isolated into terminal review state');
$fail($db->findRow('notification_attempts', 1) === $malformedAttempt && array_values(array_filter($db->rowsFor('notification_attempt_events'), static fn(array $r): bool => (int) $r['attempt_id'] === 1)) === $malformedEvents, 'isolating the malformed item must preserve its attempt evidence');
$fail((string) $healthyNotification['state'] === 'dispatched' && (string) $healthyOutbox['status'] === 'dispatched', 'the healthy notification must complete normally');

/* 4e. A workflow-rule read failure is storage-wide: no lease, call, quarantine command or terminal
      transition, and the healthy item dispatches normally after the read recovers. */
dzn_amb_seed($db);
$ruleFailurePort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$ruleFailureWorker = dzn_amb_worker($db, $ruleFailurePort);
$db->failWorkflowRuleReads = true;
$ruleFailureError = null;
try { $ruleFailureWorker->runOnce(); } catch (Throwable $e) { $ruleFailureError = $e->getMessage(); }
$fail($ruleFailureError === 'diagnostic_query_failed', 'a workflow-rule read failure must be classified as storage-unavailable: ' . var_export($ruleFailureError, true));
$fail($ruleFailurePort->calls === 0, 'a workflow-rule read failure must make zero provider calls');
$ruleFailureNotification = $db->findRow('notifications', 1);
$ruleFailureOutbox = $db->findRow('platform_outbox', 1);
$fail((string) $ruleFailureNotification['state'] === 'queued' && $ruleFailureNotification['failure_reason_code'] === null, 'a workflow-rule read failure must not terminally transition the notification');
$fail((string) $ruleFailureOutbox['status'] === 'queued' && (int) $ruleFailureOutbox['attempt_count'] === 0, 'a workflow-rule read failure must not acquire a lease');
$fail($db->rowsFor('notification_attempts') === array(), 'a workflow-rule read failure must not create an attempt');
$fail($db->rowsFor('notification_commands') === array(), 'a workflow-rule read failure must not record a quarantine command');
$db->failWorkflowRuleReads = false;
$ruleRecovered = $ruleFailureWorker->runOnce();
$fail(($ruleRecovered['claim']['claimed'] ?? false) === true && $ruleFailurePort->calls === 1, 'the healthy notification must dispatch once the rule read recovers');
$ruleRecoveredNotification = $db->findRow('notifications', 1);
$ruleRecoveredOutbox = $db->findRow('platform_outbox', 1);
$ruleRecoveredAttempt = $db->findRow('notification_attempts', 1);
$fail((string) $ruleRecoveredNotification['state'] === 'dispatched' && (string) $ruleRecoveredOutbox['status'] === 'dispatched' && (string) $ruleRecoveredAttempt['state'] === 'acknowledged', 'recovered healthy work must complete normally');
$fail(!in_array('provider_outcome_unknown', array_column($db->rowsFor('notification_events'), 'reason_code'), true), 'healthy recovery must never carry a false provider ambiguity outcome');

/* 4f. A tier-F subject-instant SELECT failure is storage-wide: no lease/call/quarantine/terminal
      transition, and the item dispatches normally after the read recovers. */
$tierF = dzn_amb_seed_tier_f($db, true);
$instantFailurePort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$instantFailureWorker = dzn_amb_worker($db, $instantFailurePort, array('whatsapp'), $tierF['subject_instant']);
$db->failSubjectInstantReads = true;
$instantFailureError = null;
try { $instantFailureWorker->runOnce(); } catch (Throwable $e) { $instantFailureError = $e->getMessage(); }
$fail($instantFailureError === 'diagnostic_query_failed', 'a subject-instant read failure must be storage-unavailable: ' . var_export($instantFailureError, true));
$fail($instantFailurePort->calls === 0, 'a subject-instant read failure must make zero provider calls');
$instantFailureNotification = $db->findRow('notifications', 1);
$instantFailureOutbox = $db->findRow('platform_outbox', 1);
$fail((string) $instantFailureNotification['state'] === 'queued' && $instantFailureNotification['failure_reason_code'] === null, 'a subject-instant read failure must not terminally transition the notification');
$fail((string) $instantFailureOutbox['status'] === 'queued' && (int) $instantFailureOutbox['attempt_count'] === 0, 'a subject-instant read failure must not acquire a lease');
$fail($db->rowsFor('notification_attempts') === array() && $db->rowsFor('notification_commands') === array(), 'a subject-instant read failure must not create attempts or quarantine commands');
$db->failSubjectInstantReads = false;
$instantRecovered = $instantFailureWorker->runOnce();
$fail(($instantRecovered['claim']['claimed'] ?? false) === true && $instantFailurePort->calls === 1, 'the tier-F item must dispatch once the subject-instant read recovers');
$fail((string) $db->findRow('notifications', 1)['state'] === 'dispatched' && (string) $db->findRow('platform_outbox', 1)['status'] === 'dispatched', 'recovered tier-F work must complete normally');

/* 4g. A genuinely missing tier-F subject instant ahead of a healthy item is isolated with a
      schedule-source refusal (never provider ambiguity) and the healthy item dispatches. */
$tierFMissing = dzn_amb_seed_tier_f($db, false);
dzn_amb_add_tier_f_second($db, $tierFMissing['subject_instant'], true);
$tierFPort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$tierFWorker = dzn_amb_worker($db, $tierFPort, array('whatsapp'), $tierFMissing['subject_instant']);
$tierFRun = $tierFWorker->runOnce();
$fail(($tierFRun['claim']['claimed'] ?? false) === true && (int) ($tierFRun['claim']['notification_id'] ?? 0) === 2, 'a missing tier-F instant must not stall the healthy queued notification: ' . json_encode($tierFRun));
$fail($tierFPort->calls === 1, 'only the healthy tier-F notification may reach the provider');
$missingNotification = $db->findRow('notifications', 1);
$missingOutbox = $db->findRow('platform_outbox', 1);
$healthyTierFNotification = $db->findRow('notifications', 2);
$healthyTierFOutbox = $db->findRow('platform_outbox', 2);
$fail((string) $missingNotification['state'] === 'failed' && (string) $missingNotification['failure_reason_code'] === 'tier_f_instant_unavailable', 'a missing tier-F instant must isolate with the schedule-source refusal');
$fail((string) $missingOutbox['status'] === 'failed' && (string) $missingOutbox['failure_reason_code'] === 'tier_f_instant_unavailable' && (int) $missingOutbox['attempt_count'] === 0, 'the missing-instant outbox must close with the schedule-source refusal and no lease');
$fail(!in_array('provider_outcome_unknown', array_column(array_values(array_filter($db->rowsFor('notification_events'), static fn(array $r): bool => (int) $r['notification_id'] === 1)), 'reason_code'), true), 'a notification that never reached transport must not record provider ambiguity');
$fail($db->rowsFor('notification_attempts') === array() || !in_array(1, array_map(static fn(array $r): int => (int) $r['notification_id'], $db->rowsFor('notification_attempts')), true), 'the missing-instant notification must acquire no attempt');
$fail((string) $healthyTierFNotification['state'] === 'dispatched' && (string) $healthyTierFOutbox['status'] === 'dispatched', 'the healthy tier-F notification must complete normally');

/* 4h. A failed tier-F schema probe is shared storage unavailability: no lease/call/quarantine or
      terminal transition, and dispatch succeeds after the metadata read recovers. */
$tierFSchema = dzn_amb_seed_tier_f($db, true);
$schemaFailurePort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$schemaFailureWorker = dzn_amb_worker($db, $schemaFailurePort, array('whatsapp'), $tierFSchema['subject_instant']);
$db->failSchemaProbeReads = true;
$schemaFailureError = null;
try { $schemaFailureWorker->runOnce(); } catch (Throwable $e) { $schemaFailureError = $e->getMessage(); }
$fail($schemaFailureError === 'diagnostic_query_failed', 'a schema-probe read failure must be storage-unavailable: ' . var_export($schemaFailureError, true));
$fail($schemaFailurePort->calls === 0, 'a schema-probe read failure must make zero provider calls');
$schemaFailureNotification = $db->findRow('notifications', 1);
$schemaFailureOutbox = $db->findRow('platform_outbox', 1);
$fail((string) $schemaFailureNotification['state'] === 'queued' && $schemaFailureNotification['failure_reason_code'] === null, 'a schema-probe read failure must not terminally transition the notification');
$fail((string) $schemaFailureOutbox['status'] === 'queued' && (int) $schemaFailureOutbox['attempt_count'] === 0, 'a schema-probe read failure must not acquire a lease');
$fail($db->rowsFor('notification_attempts') === array() && $db->rowsFor('notification_commands') === array(), 'a schema-probe read failure must not create attempts or quarantine commands');
$db->failSchemaProbeReads = false;
$schemaRecovered = $schemaFailureWorker->runOnce();
$fail(($schemaRecovered['claim']['claimed'] ?? false) === true && $schemaFailurePort->calls === 1, 'the tier-F item must dispatch once the schema probe recovers');
$fail((string) $db->findRow('notifications', 1)['state'] === 'dispatched' && (string) $db->findRow('platform_outbox', 1)['status'] === 'dispatched', 'recovered tier-F schema work must complete normally');

/* 4i. A successful schema probe with no matching column is a shared dependency refusal, not an
      individual quarantine; the row stays queued and dispatches after the column is restored. */
$tierFColumn = dzn_amb_seed_tier_f($db, true);
$columnMissingPort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$columnMissingWorker = dzn_amb_worker($db, $columnMissingPort, array('whatsapp'), $tierFColumn['subject_instant']);
$db->schemaColumnPresent = false;
$columnMissingError = null;
try { $columnMissingWorker->runOnce(); } catch (Throwable $e) { $columnMissingError = $e->getMessage(); }
$fail($columnMissingError === 'tier_f_source_unavailable', 'a missing tier-F schema column must be a distinct shared refusal: ' . var_export($columnMissingError, true));
$fail($columnMissingPort->calls === 0, 'a missing tier-F schema column must make zero provider calls');
$columnMissingNotification = $db->findRow('notifications', 1);
$columnMissingOutbox = $db->findRow('platform_outbox', 1);
$fail((string) $columnMissingNotification['state'] === 'queued' && $columnMissingNotification['failure_reason_code'] === null, 'a missing schema column must not quarantine the individual notification');
$fail((string) $columnMissingOutbox['status'] === 'queued' && (int) $columnMissingOutbox['attempt_count'] === 0, 'a missing schema column must not acquire a lease');
$fail($db->rowsFor('notification_attempts') === array() && $db->rowsFor('notification_commands') === array(), 'a missing schema column must not create attempts or quarantine commands');
$db->schemaColumnPresent = true;
$columnRecovered = $columnMissingWorker->runOnce();
$fail(($columnRecovered['claim']['claimed'] ?? false) === true && $columnMissingPort->calls === 1, 'the tier-F item must dispatch once the schema column is present');
$fail((string) $db->findRow('notifications', 1)['state'] === 'dispatched' && (string) $db->findRow('platform_outbox', 1)['status'] === 'dispatched', 'restored tier-F schema work must complete normally');

/* 5. Release and abandonment never rearm an attempt that crossed the hand-off boundary; the same
      release before hand-off remains a positive control. */
dzn_amb_seed($db);
$handoffPort = new DznAmbPort(array('acknowledged' => false, 'permanent_failure' => null, 'ambiguous' => true));
$handoffService = dzn_amb_service($db, $handoffPort);
$handoffEvidence = array('evidence_channel' => 'system', 'evidence_reference' => 'test-handoff-claim', 'evidence_at' => gmdate('Y-m-d H:i:s'));
$handoffClaim = $handoffService->claimLease($handoffEvidence, 'test-handoff-claim');
$fail(($handoffClaim['claimed'] ?? false) === true, 'the hand-off release fixture must acquire its lease');
$handoffAttemptId = (int) $handoffClaim['attempt_id'];
$handoffResult = $handoffService->handOff($handoffAttemptId, array('evidence_channel' => 'system', 'evidence_reference' => 'test-handoff-send', 'evidence_at' => gmdate('Y-m-d H:i:s')), 'test-handoff-send');
$fail(($handoffResult['handed_off'] ?? false) === true && $handoffPort->calls === 1, 'the hand-off fixture must reserve and call the provider once');
$labelRefused = null;
try { $handoffService->recordOutcome($handoffAttemptId, array('evidence_channel' => 'system', 'evidence_reference' => 'test-unproven-label', 'evidence_at' => gmdate('Y-m-d H:i:s'), 'acknowledged' => false, 'failure_class' => 'retryable', 'reason_code' => NotificationRule::PRE_SEND_RETRY_OUTCOME), 'test-unproven-label'); }
catch (Throwable $e) { $labelRefused = $e->getMessage(); }
$fail($labelRefused === 'notification_attempt_state_conflict', 'a caller-supplied pre_send_retryable label without transport proof must be refused');
$afterLabel = $db->findRow('notification_attempts', $handoffAttemptId);
$afterLabelNotification = $db->findRow('notifications', 1);
$afterLabelOutbox = $db->findRow('platform_outbox', 1);
$fail((string) $afterLabel['state'] === 'handed_off' && $afterLabel['finished_at'] === null && (string) $afterLabelNotification['state'] === 'dispatching' && (string) $afterLabelOutbox['status'] === 'leased', 'an unproven label must not rearm or close the ambiguous handed-off attempt');
$releaseRefused = null;
try { $handoffService->releaseLease($handoffAttemptId, array('evidence_channel' => 'system', 'evidence_reference' => 'test-release', 'evidence_at' => gmdate('Y-m-d H:i:s')), 'test-release'); }
catch (Throwable $e) { $releaseRefused = $e->getMessage(); }
$fail($releaseRefused === 'notification_attempt_state_conflict', 'release after hand-off must be refused by the shared closure');
$abandonRefused = null;
try { $handoffService->abandonLease($handoffAttemptId, array('evidence_channel' => 'system', 'evidence_reference' => 'test-abandon', 'evidence_at' => gmdate('Y-m-d H:i:s')), 'test-abandon'); }
catch (Throwable $e) { $abandonRefused = $e->getMessage(); }
$fail($abandonRefused === 'notification_attempt_state_conflict', 'abandonment after hand-off must be refused by the shared closure');
$handoffAttempt = $db->findRow('notification_attempts', $handoffAttemptId);
$handoffNotification = $db->findRow('notifications', 1);
$handoffOutbox = $db->findRow('platform_outbox', 1);
$fail((string) $handoffAttempt['state'] === 'handed_off' && $handoffAttempt['finished_at'] === null, 'refused release/abandonment must leave the handed-off attempt open and unchanged');
$fail((string) $handoffNotification['state'] === 'dispatching' && (string) $handoffOutbox['status'] === 'leased', 'refused release/abandonment must not rearm the notification or outbox');
$handoffWorker = new NotificationDispatchWorker($handoffService);
$handoffLater = $handoffWorker->runOnce();
$fail(($handoffLater['claim']['claimed'] ?? true) === false && $handoffPort->calls === 1, 'a later worker pass must not send the unresolved handed-off attempt again');

dzn_amb_seed($db);
$releasePort = new DznAmbPort(array('acknowledged' => true, 'permanent_failure' => null));
$releaseService = dzn_amb_service($db, $releasePort);
$releaseClaim = $releaseService->claimLease(array('evidence_channel' => 'system', 'evidence_reference' => 'test-release-claim', 'evidence_at' => gmdate('Y-m-d H:i:s')), 'test-release-claim');
$fail(($releaseClaim['claimed'] ?? false) === true, 'the pre-handoff release fixture must acquire its lease');
$released = $releaseService->releaseLease((int) $releaseClaim['attempt_id'], array('evidence_channel' => 'system', 'evidence_reference' => 'test-release-before', 'evidence_at' => gmdate('Y-m-d H:i:s')), 'test-release-before');
$fail(($released['state'] ?? '') === 'queued' && ($released['re_arm'] ?? false) === true, 'release before hand-off must still rearm through the bounded closure');
$fail($releasePort->calls === 0, 'release before hand-off must never call the provider');
$releaseAttempt = $db->findRow('notification_attempts', (int) $releaseClaim['attempt_id']);
$releaseEvents = $db->rowsFor('notification_attempt_events');
$fail(!in_array('handed_off', array_column($releaseEvents, 'event_type'), true), 'release before hand-off must not fabricate a hand-off event');
$fail((string) $releaseAttempt['state'] === 'failed' && (string) $releaseAttempt['failure_class'] === 'retryable', 'release before hand-off closes the attempt retryable');

/* 6. A confirmed refusal plus a pre-send retry on another channel withholds proof; the worker closes
      terminally without exception or rearm, and a later pass never resends. */
dzn_amb_seed($db);
$refusalPort = new DznAmbPort(array('acknowledged' => false, 'permanent_failure' => 'send_refused'));
$retryLegPort = new DznAmbPort(array('acknowledged' => false, 'permanent_failure' => null, 'pre_send_retryable' => true));
$mixedLegs = new class($refusalPort, $retryLegPort) implements NotificationTransportPort {
    public function __construct(private DznAmbPort $refused, private DznAmbPort $retry) {}
    public function handoff(array $authorisedCommand): array {
        return ($authorisedCommand['channel'] ?? '') === 'whatsapp' ? $this->refused->handoff($authorisedCommand) : $this->retry->handoff($authorisedCommand);
    }
};
$mixedLegsComposite = new CompositeNotificationTransport(
    new NotificationTransportRouter(array(array('channel' => 'whatsapp', 'configured' => true, 'port' => $mixedLegs), array('channel' => 'sms', 'configured' => true, 'port' => $mixedLegs))),
    new DznAmbCopy(),
    static fn(array $command): array => array('route' => 'mobile', 'locale' => 'fa-IR', 'whatsapp_eligible' => true, 'sms_eligible' => true, 'whatsapp' => '+61400123456', 'sms' => '+61400123456')
);
$mixedLegsWorker = new NotificationDispatchWorker(new NotificationDispatchService(null, null, null, null, $mixedLegsComposite, new DznAmbSubjects(), new DznAmbContacts(), new NotificationSuppressionRepository()));
$mixedLegsRun = $mixedLegsWorker->runOnce();
$fail(($mixedLegsRun['claim']['claimed'] ?? false) === true && isset($mixedLegsRun['outcome']), 'mixed refusal plus retry must reach a controlled closure without throwing: ' . json_encode($mixedLegsRun));
$fail($refusalPort->calls === 1 && $retryLegPort->calls === 1, 'each mixed channel must be called exactly once');
$mixedNotification = $db->findRow('notifications', 1);
$mixedAttempt = $db->findRow('notification_attempts', 1);
$mixedOutbox = $db->findRow('platform_outbox', 1);
$fail((string) $mixedNotification['state'] === 'failed' && (string) $mixedNotification['failure_reason_code'] === 'provider_outcome_unknown', 'mixed refusal plus unproven retry must close terminal provider_outcome_unknown');
$fail((string) $mixedAttempt['state'] === 'failed' && (string) $mixedAttempt['failure_class'] === 'terminal' && (string) $mixedAttempt['outcome_code'] === 'provider_outcome_unknown' && $mixedAttempt['next_available_at'] === null, 'mixed outcome attempt must close terminal without rearm');
$fail((string) $mixedOutbox['status'] === 'failed' && (string) $mixedOutbox['failure_reason_code'] === 'provider_outcome_unknown', 'mixed outcome outbox must close failed');
$mixedLater = $mixedLegsWorker->runOnce();
$fail(($mixedLater['claim']['claimed'] ?? true) === false && $refusalPort->calls === 1 && $retryLegPort->calls === 1, 'mixed outcome closure must never resend');

echo "Notification canonical dispatch ambiguity unit passed\n";
