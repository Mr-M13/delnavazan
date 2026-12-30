<?php
/**
 * Notification rule engine — unit harness.
 *
 * Exercises the pure decision classes (condition evaluator, scheduler, copy renderer, registry,
 * seed service) and the full engine lifecycle end-to-end against an in-memory SQLite database
 * behind the standard $wpdb API. Provider transports are stubbed at the WP boundary (wp_mail,
 * portal inbox, adapter configuration), so no network or WordPress runtime is involved.
 *
 * Acceptance scenarios covered (per the notification-engine brief):
 *  1. Intro completed with an unpaid enrolment triggers a delayed follow-up.
 *  2. Payment before scheduled delivery suppresses the follow-up.
 *  3. Lesson rescheduling recalculates pending reminders.
 *  4. Lesson cancellation invalidates pending reminders.
 *  5. Duplicate event publication does not produce duplicate delivery.
 *  6. Disabled notification rules do not dispatch.
 *  7. WhatsApp channels require an approved Meta template mapping.
 *  8. Failed delivery is retried safely.
 *  9. Configuration rollback restores the previous rule.
 * 10. Existing notifications retain behavioural parity after seeding.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

define('ARRAY_A', 'ARRAY_A');
define('ARRAY_N', 'ARRAY_N');
define('OBJECT', 'OBJECT');
define('OBJECT_K', 'OBJECT_K');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);

$GLOBALS['dzn_filters'] = array();
$GLOBALS['dzn_options'] = array('admin_email' => 'owner@academy.test');
$GLOBALS['dzn_wp_mail_calls'] = array();
$GLOBALS['dzn_wp_mail_result'] = true;
$GLOBALS['dzn_wp_mail_throws'] = false;
$GLOBALS['dzn_http_calls'] = array();
$GLOBALS['dzn_http_queue'] = array();

function add_filter(string $hook, $callback, int $priority = 10, int $accepted = 1): bool { $GLOBALS['dzn_filters'][$hook][] = $callback; return true; }
function apply_filters(string $hook, $value, ...$args) { foreach ((array) ($GLOBALS['dzn_filters'][$hook] ?? array()) as $cb) $value = $cb($value, ...$args); return $value; }
function add_action(string $hook, $callback, int $priority = 10, int $accepted = 1): bool { return true; }
function do_action(string $hook, ...$args): void {}
function get_option(string $option, $default = false) { return array_key_exists($option, $GLOBALS['dzn_options']) ? $GLOBALS['dzn_options'][$option] : $default; }
function update_option(string $option, $value, $autoload = null): bool { $GLOBALS['dzn_options'][$option] = $value; return true; }
function delete_option(string $option): bool { unset($GLOBALS['dzn_options'][$option]); return true; }
function get_current_user_id(): int { return 1; }
function current_user_can(...$caps): bool { return true; }
function wp_salt(string $scheme = 'auth'): string { return 'dzn-test-salt-' . $scheme; }
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
function home_url(string $path = ''): string { return 'https://academy.test' . $path; }
function admin_url(string $path = ''): string { return 'https://academy.test/wp-admin/' . $path; }
function wp_timezone_string(): string { return 'UTC'; }
function sanitize_text_field($v) { return trim((string) $v); }
function sanitize_key($v) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $v)); }
function sanitize_email($v) { return sanitize_text_field($v); }
function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function wp_unslash($v) { return $v; }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_url($v) { return $v; }
function wp_strip_all_tags($v) { return strip_tags((string) $v); }
function add_query_arg($key, $value, $url = null) { $base = $url ?? home_url('/student-portal/'); return $base . (strpos($base, '?') === false ? '?' : '&') . rawurlencode((string) $key) . '=' . rawurlencode((string) $value); }
function wp_next_scheduled(string $hook, $args = array()) { return false; }
function wp_schedule_event($timestamp, string $recurrence, string $hook, $args = array()): bool { return true; }
function wp_mail($to, string $subject, string $message, $headers = array()): bool {
    if (!empty($GLOBALS['dzn_wp_mail_throws'])) throw new \RuntimeException('mail transport exception after provider attempt');
    $GLOBALS['dzn_wp_mail_calls'][] = array('to' => $to, 'subject' => $subject, 'body' => $message, 'headers' => $headers);
    return (bool) $GLOBALS['dzn_wp_mail_result'];
}
function wp_remote_post($url, $args = array()) {
    $GLOBALS['dzn_http_calls'][] = array('url' => $url, 'args' => $args);
    if (($GLOBALS['dzn_http_queue'] ?? array()) !== array()) return array_shift($GLOBALS['dzn_http_queue']);
    return array('response' => array('code' => 200), 'body' => '{}');
}
function wp_remote_retrieve_response_code($response) { return (int) ($response['response']['code'] ?? 0); }
function wp_remote_retrieve_body($response) { return (string) ($response['body'] ?? ''); }
function wp_die($message = '', $title = '', $args = array()): void { throw new \RuntimeException('wp_die: ' . (is_string($message) ? $message : json_encode($message))); }
function is_wp_error($thing): bool { return false; }
function wp_parse_url($url) { return parse_url($url); }
function apply_filters_deprecated(...$a) { return null; }
function get_locale(): string { return 'fa-IR'; }
function get_userdata(int $id) { return null; }
function wp_kses($content, $allowed, $protocols = array()) { return $content; }
function wp_kses_post($content) { return $content; }
function sanitize_title($v) { return sanitize_key($v); }
function trailingslashit($v) { return rtrim((string) $v, '/') . '/'; }
function is_admin(): bool { return true; }

/**
 * In-memory SQLite backed $wpdb implementing the exact subset the rule engine and its
 * repositories use: prepare/query/get_row/get_var/get_results/insert/update/delete.
 */
final class SqliteWpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $rows_affected = 0;
    public $insert_id = 0;
    public ?string $failNextQueryContains = null;
    public ?string $failNextQueryEmptyError = null;
    public bool $wpdbLastResultMode = false;
    public array $last_result = array();
    public ?string $failNextInsertTable = null;
    public string $failNextInsertMessage = '';
    public bool $failNextAttemptUpdate = false;
    public bool $failNextAttemptHistoryRead = false;
    private $suppressedErrors = false;
    public function suppress_errors($suppress = true) { $this->suppressedErrors = (bool) $suppress; return $this->suppressedErrors; }
    private $pdo;
    private bool $inTransaction = false;
    public function __construct() { $this->pdo = new PDO('sqlite::memory:'); $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        if ($args === array()) return $query;
        $flat = array();
        foreach ($args as $a) {
            if (is_array($a)) $flat = array_merge($flat, array_values($a));
            else $flat[] = $a;
        }
        $i = 0;
        return preg_replace_callback('/%(s|d|f)/', function ($m) use (&$i, $flat) {
            $v = $flat[$i++] ?? '';
            if ($m[1] === 'd') return (string) (int) $v;
            if ($m[1] === 'f') return (string) (float) $v;
            return $this->pdo->quote((string) $v);
        }, $query);
    }
    public function query($sql) {
        $trim = trim((string) $sql);
        if ($this->failNextQueryEmptyError !== null && str_starts_with($trim, $this->failNextQueryEmptyError)) {
            $this->failNextQueryEmptyError = null;
            // Deliberately leave last_error empty to model wpdb query failure without diagnostics.
            return false;
        }
        if ($this->failNextQueryContains !== null && str_starts_with($trim, $this->failNextQueryContains)) {
            $this->failNextQueryContains = null;
            $this->last_error = 'injected_query_failure';
            return false;
        }
        if (preg_match('/^SET TRANSACTION/i', $trim)) return 1;
        if (preg_match('/^START TRANSACTION/i', $trim)) {
            if (!$this->inTransaction) { try { $this->pdo->exec('BEGIN'); $this->inTransaction = true; } catch (PDOException $e) { $this->last_error = $e->getMessage(); return false; } }
            return 1;
        }
        if (preg_match('/^COMMIT/i', $trim)) {
            if ($this->inTransaction) { try { $this->pdo->exec('COMMIT'); } catch (PDOException $e) { $this->last_error = $e->getMessage(); return false; } $this->inTransaction = false; }
            return 1;
        }
        if (preg_match('/^ROLLBACK/i', $trim)) {
            if ($this->inTransaction) { try { $this->pdo->exec('ROLLBACK'); } catch (PDOException $e) { $this->last_error = $e->getMessage(); return false; } $this->inTransaction = false; }
            return 1;
        }
        $sql = str_replace(' FOR UPDATE', '', $sql);
        try {
            if ($this->wpdbLastResultMode && str_contains($sql, 'wp_dzn_commercial_purchases') && preg_match('/^\s*SELECT\b/i', $sql)) {
                $stmt = $this->pdo->query($sql);
                $this->last_result = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $this->last_error = '';
                return count($this->last_result);
            }
            $stmt = $this->pdo->query($sql);
            $this->last_error = '';
            return preg_match('/^\s*(SELECT|WITH|PRAGMA|EXPLAIN)\b/i', $sql) ? $stmt : $stmt->rowCount();
        } catch (PDOException $e) {
            $this->last_error = $e->getMessage();
            if (!$this->suppressedErrors) throw new RuntimeException($e->getMessage());
            return false;
        }
    }
    public function get_row($sql = null, $output = 'OBJECT', $y = 0) {
        $stmt = $this->query($sql);
        if ($stmt === false) return null;
        if ($output === 'ARRAY_A') { $row = $stmt->fetch(PDO::FETCH_ASSOC); return $row === false ? null : $this->unwrapAll(array($row))[0]; }
        $row = $stmt->fetchObject();
        if ($row === false) return null;
        $arr = $this->unwrapAll(array(get_object_vars($row)))[0];
        return (object) $arr;
    }
    public function get_var($sql = null, $x = 0, $y = 0) {
        $stmt = $this->query($sql);
        if ($stmt === false) return null;
        $row = $stmt->fetch(PDO::FETCH_NUM);
        return $row === false ? null : $row[$x];
    }
    public function get_results($sql = null, $output = 'OBJECT') {
        if ($this->failNextAttemptHistoryRead && str_contains((string) $sql, 'wp_dzn_notification_rule_attempts') && str_contains((string) $sql, 'WHERE delivery_id=')) {
            $this->failNextAttemptHistoryRead = false;
            $this->last_error = 'injected_attempt_history_read_failure';
            return null;
        }
        $stmt = $this->query($sql);
        if ($stmt === false) return array();
        $rows = $stmt->fetchAll($output === 'ARRAY_A' ? PDO::FETCH_ASSOC : PDO::FETCH_ASSOC);
        $rows = $this->unwrapAll($rows);
        if ($output === 'ARRAY_A') return $rows;
        $objects = array();
        foreach ($rows as $row) $objects[] = (object) $row;
        return $objects;
    }
    private function bindAll(PDOStatement $stmt, array $params): void {
        foreach ($params as $i => $v) {
            if (is_string($v) && !mb_check_encoding($v, 'UTF-8')) {
                // PDO SQLite can fail to materialise raw binary blobs on fetch; wrap them transparently.
                $stmt->bindValue($i + 1, 'B64:' . base64_encode($v), PDO::PARAM_STR);
            } else {
                $stmt->bindValue($i + 1, $v, PDO::PARAM_STR);
            }
        }
    }
    private function unwrapAll(array $rows): array {
        foreach ($rows as &$row) {
            foreach ($row as $key => $value) {
                if (is_string($value) && str_starts_with($value, 'B64:')) $row[$key] = base64_decode(substr($value, 4), true);
            }
        }
        return $rows;
    }
    public function insert($table, $data, $format = null) {
        $this->last_error = '';
        if ($this->failNextInsertTable === $table) {
            $this->failNextInsertTable = null;
            $this->rows_affected = 0;
            $this->last_error = $this->failNextInsertMessage !== '' ? $this->failNextInsertMessage : "Duplicate entry 'x' for key 'idempotency_key'";
            return false;
        }
        $cols = array_keys($data);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        try {
            $stmt = $this->pdo->prepare($sql);
            $this->bindAll($stmt, array_values($data));
            $stmt->execute();
            $this->insert_id = (int) $this->pdo->lastInsertId();
            $this->rows_affected = $stmt->rowCount();
            return 1;
        } catch (PDOException $e) {
            $this->last_error = $e->getMessage();
            if (preg_match('/UNIQUE constraint failed: [^.]+\.([a-z_]+)/', $e->getMessage(), $m)) {
                throw new RuntimeException("Duplicate entry 'x' for key '" . $m[1] . "'");
            }
            throw new RuntimeException($e->getMessage());
        }
    }
    public function update($table, $data, $where, $format = null, $where_format = null) {
        $this->last_error = '';
        if ($this->failNextAttemptUpdate && str_ends_with((string) $table, 'notification_rule_attempts')) {
            $this->failNextAttemptUpdate = false;
            $this->rows_affected = 0;
            $this->last_error = 'injected_attempt_finalization_failure';
            return 0;
        }
        $sets = implode(', ', array_map(fn($c) => $c . ' = ?', array_keys($data)));
        $params = array_values($data);
        if (is_array($where)) {
            $whereSql = implode(' AND ', array_map(fn($c) => $c . ' = ?', array_keys($where)));
            $params = array_merge($params, array_values($where));
        } else {
            $whereSql = (string) $where;
        }
        $sql = 'UPDATE ' . $table . ' SET ' . $sets . ' WHERE ' . $whereSql;
        try {
            $stmt = $this->pdo->prepare($sql);
            $this->bindAll($stmt, $params);
            $stmt->execute();
            $this->rows_affected = $stmt->rowCount();
            return $this->rows_affected;
        } catch (PDOException $e) {
            $this->last_error = $e->getMessage();
            throw new RuntimeException($e->getMessage());
        }
    }
    public function delete($table, $where, $where_format = null) {
        if (is_array($where)) {
            $whereSql = implode(' AND ', array_map(fn($c) => $c . ' = ?', array_keys($where)));
            $params = array_values($where);
        } else {
            $whereSql = (string) $where;
            $params = array();
        }
        try { $stmt = $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE ' . $whereSql); $stmt->execute($params); $this->rows_affected = $stmt->rowCount(); return $this->rows_affected; }
        catch (PDOException $e) { $this->last_error = $e->getMessage(); throw new RuntimeException($e->getMessage()); }
    }
}

function dzn_sqlite(string $sql): void {
    global $wpdb;
    $sql = str_replace('ENGINE=InnoDB', '', $sql);
    $sql = str_replace('DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', '', $sql);
    $sql = preg_replace('/\sCOLLATE\s+[a-z0-9_]+/i', '', $sql);
    $wpdb->query($sql);
}

$GLOBALS['wpdb'] = new SqliteWpdb();
$GLOBALS['dzn_wpdb'] = $GLOBALS['wpdb'];

dzn_sqlite("CREATE TABLE wp_dzn_notification_rule_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,event_key varchar(191) NOT NULL,name varchar(191) NOT NULL,category varchar(32) NOT NULL,state varchar(16) NOT NULL,active_version_id integer NULL,rule_version integer NOT NULL DEFAULT 1,created_at datetime NOT NULL,created_by integer NULL,updated_at datetime NOT NULL,updated_by integer NULL)");
dzn_sqlite("CREATE UNIQUE INDEX definitions_uid ON wp_dzn_notification_rule_definitions(uid)");
dzn_sqlite("CREATE UNIQUE INDEX definitions_reference ON wp_dzn_notification_rule_definitions(reference_code)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_rule_versions (id INTEGER PRIMARY KEY AUTOINCREMENT,uid char(26) NOT NULL,rule_id integer NOT NULL,version_number integer NOT NULL,condition_tree text NULL,recipient_config text NULL,channel_config text NULL,schedule_config text NULL,copy_overrides text NULL,retry_policy text NULL,state varchar(16) NOT NULL,created_at datetime NOT NULL,created_by integer NULL)");
dzn_sqlite("CREATE UNIQUE INDEX versions_uid ON wp_dzn_notification_rule_versions(uid)");
dzn_sqlite("CREATE UNIQUE INDEX versions_rule_version ON wp_dzn_notification_rule_versions(rule_id,version_number)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_rule_events (id INTEGER PRIMARY KEY AUTOINCREMENT,uid char(26) NOT NULL,event_key varchar(191) NOT NULL,subject_kind varchar(32) NOT NULL,subject_id integer NOT NULL,payload text NULL,idempotency_key char(64) NOT NULL,state varchar(16) NOT NULL,observed_at datetime NOT NULL,processed_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL)");
dzn_sqlite("CREATE UNIQUE INDEX events_uid ON wp_dzn_notification_rule_events(uid)");
dzn_sqlite("CREATE UNIQUE INDEX events_idem ON wp_dzn_notification_rule_events(idempotency_key)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_rule_deliveries (id INTEGER PRIMARY KEY AUTOINCREMENT,uid char(26) NOT NULL,rule_id integer NOT NULL,version_id integer NOT NULL,event_id integer NOT NULL,event_key varchar(191) NOT NULL,recipient_kind varchar(16) NOT NULL,recipient_id integer NOT NULL,recipient_digest char(64) NOT NULL,contact_digest char(64) NOT NULL,contact_envelope blob NULL,contact_cipher_version varchar(32) NULL,contact_expires_at datetime NULL,locale varchar(16) NOT NULL,timezone varchar(64) NOT NULL,channels text NOT NULL,scheduled_for datetime NOT NULL,state varchar(16) NOT NULL,observed_at datetime NOT NULL,schedule_anchor_at datetime NULL,expires_at datetime NULL,facts_snapshot text NULL,idempotency_key char(64) NOT NULL,attempt_count integer NOT NULL DEFAULT 0,next_attempt_at datetime NULL,last_error_code varchar(64) NULL,delivery_version integer NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL)");
dzn_sqlite("CREATE UNIQUE INDEX deliveries_uid ON wp_dzn_notification_rule_deliveries(uid)");
dzn_sqlite("CREATE UNIQUE INDEX deliveries_idem ON wp_dzn_notification_rule_deliveries(idempotency_key)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_rule_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT,delivery_id integer NOT NULL,attempt_sequence integer NOT NULL,channel varchar(16) NOT NULL,state varchar(16) NOT NULL,outcome_code varchar(64) NULL,attempted_at datetime NOT NULL,finished_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL)");
dzn_sqlite("CREATE UNIQUE INDEX attempts_sequence ON wp_dzn_notification_rule_attempts(delivery_id,attempt_sequence,channel)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_rule_logs (id INTEGER PRIMARY KEY AUTOINCREMENT,delivery_id integer NULL,event_key varchar(191) NULL,rule_id integer NULL,level varchar(16) NOT NULL,code varchar(64) NOT NULL,detail text NULL,created_at datetime NOT NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_students (id INTEGER PRIMARY KEY AUTOINCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,display_name varchar(191) NULL,email varchar(191) NULL,phone varchar(32) NULL,whatsapp_phone varchar(32) NULL,timezone varchar(64) NULL,calendar_preference varchar(16) NULL,locale varchar(16) NULL,status varchar(16) NULL,wordpress_user_id integer NULL,archived_at datetime NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_booking_request_confirmations (id INTEGER PRIMARY KEY,delivery_id integer NOT NULL,booking_request_id integer NOT NULL,teacher_id integer NOT NULL,state varchar(24) NOT NULL,starts_at_utc datetime NOT NULL,ends_at_utc datetime NOT NULL,schedule_timezone varchar(64) NOT NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_booking_request_teacher_deliveries (id INTEGER PRIMARY KEY,booking_request_id integer NOT NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_booking_requests (id INTEGER PRIMARY KEY,student_id integer NULL,selected_intro_course_id integer NULL,requested_instrument_id integer NOT NULL,privacy_erased_at datetime NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_booking_request_contact_snapshots (booking_request_id integer NOT NULL,snapshot_sequence integer NOT NULL,full_name varchar(191) NULL,adult_self_attested tinyint NOT NULL DEFAULT 0)");
dzn_sqlite("CREATE TABLE wp_dzn_post_intro_preparations (id INTEGER PRIMARY KEY AUTOINCREMENT,booking_request_id integer NOT NULL,state varchar(32) NOT NULL,student_action_at datetime NULL,offer_id integer NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_commercial_purchases (id INTEGER PRIMARY KEY AUTOINCREMENT,offer_id integer NOT NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_booking_request_student_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT,uid char(26) NOT NULL,delivery_id integer NOT NULL,confirmation_id integer NULL,notification_kind varchar(24) NOT NULL,state varchar(16) NOT NULL,attempt_count integer NOT NULL DEFAULT 0,next_attempt_at datetime NULL,lease_token_digest char(64) NULL,lease_expires_at datetime NULL,last_error_code varchar(64) NULL,handed_off_at datetime NULL,created_at datetime NOT NULL,updated_at datetime NOT NULL,UNIQUE(delivery_id,notification_kind))");
dzn_sqlite("CREATE TABLE wp_dzn_instruments (id INTEGER PRIMARY KEY,name_fa varchar(191) NULL,name_en varchar(191) NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_courses (id INTEGER PRIMARY KEY,instrument_id integer NOT NULL,name_fa varchar(191) NULL,name_en varchar(191) NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_telnyx_messages (id INTEGER PRIMARY KEY AUTOINCREMENT,notification_id integer NOT NULL,attempt_id integer NOT NULL,channel varchar(16) NULL,correlation_scope varchar(64) NULL,message_reference_digest varchar(64) NULL,provider varchar(16) NULL,state varchar(16) NULL,correlation_kind varchar(32) NULL,provider_template_name varchar(191) NULL,provider_template_language varchar(16) NULL,created_at datetime NULL,updated_at datetime NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_teachers (id INTEGER PRIMARY KEY AUTOINCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,persian_name varchar(191) NULL,english_name varchar(191) NULL,display_name varchar(191) NULL,email varchar(191) NULL,phone varchar(32) NULL,whatsapp_phone varchar(32) NULL,country_code varchar(8) NULL,city varchar(64) NULL,timezone varchar(64) NULL,timezone_source varchar(32) NULL,locale varchar(16) NULL,calendar_preference varchar(32) NULL,wordpress_user_id integer NULL,status varchar(16) NULL,archived_at datetime NULL,archived_by integer NULL,created_at datetime NULL,updated_at datetime NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_student_route (student_id INTEGER PRIMARY KEY,channel varchar(16) NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_student_opted_in (student_id INTEGER PRIMARY KEY,opted_in tinyint NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_student_guardian_authority (student_id INTEGER PRIMARY KEY,authority varchar(64) NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_student_sms_opted_in (student_id INTEGER PRIMARY KEY,sms_opted_in tinyint NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_notification_suppressions (id INTEGER PRIMARY KEY AUTOINCREMENT,uid char(26) NOT NULL,reference_code varchar(32) NULL,subject_kind varchar(32) NOT NULL,subject_digest char(64) NOT NULL,purpose varchar(64) NOT NULL,reason_code varchar(64) NULL,state varchar(16) NOT NULL,effective_from datetime NOT NULL,expires_at datetime NULL,released_at datetime NULL,released_by integer NULL,suppression_version integer NOT NULL DEFAULT 1,created_at datetime NOT NULL,updated_at datetime NOT NULL)");
dzn_sqlite("CREATE TABLE wp_dzn_portal_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT,uid char(26) NOT NULL,event_key varchar(64) NOT NULL,category varchar(24) NOT NULL,audience varchar(16) NOT NULL,recipient_id integer NOT NULL,wp_user_id integer NULL,title varchar(191) NOT NULL,body text NOT NULL,link_url varchar(255) NULL,source_kind varchar(32) NOT NULL,source_id integer NOT NULL,dedupe_key char(64) NOT NULL,read_at datetime NULL,created_at datetime NOT NULL,expires_at datetime NULL)");
dzn_sqlite("CREATE UNIQUE INDEX portal_dedupe ON wp_dzn_portal_notifications(dedupe_key)");
dzn_sqlite("CREATE TABLE wp_dzn_platform_audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT,aggregate_type varchar(64) NOT NULL,aggregate_id varchar(64) NOT NULL,event_type varchar(96) NOT NULL,actor_type varchar(32) NOT NULL,actor_id integer NULL,reason_code varchar(64) NULL,safe_detail text NULL,idempotency_key char(64) NOT NULL,occurred_at datetime NOT NULL)");
dzn_sqlite("CREATE UNIQUE INDEX audit_idempotency ON wp_dzn_platform_audit_events(idempotency_key)");

$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_students (id,uid,display_name,email,phone,whatsapp_phone,timezone,calendar_preference,locale,status,archived_at) VALUES (7,'U07','Sara Testi','student7@example.com','09121234567','09121234567','Asia/Tehran','gregorian','fa-IR','active',NULL)");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_teachers (id,uid,display_name,email,timezone,locale,status,archived_at) VALUES (3,'T03','Reza Asadi','teacher3@example.com','Asia/Tehran','fa-IR','active',NULL)");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_instruments (id,name_fa,name_en) VALUES (1,'تار','Tar')");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_courses (id,instrument_id,name_fa,name_en) VALUES (1,1,'تار','Tar')");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_requests (id,student_id,selected_intro_course_id,requested_instrument_id) VALUES (101,7,1,1)");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_request_teacher_deliveries (id,booking_request_id) VALUES (51,101)");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_request_confirmations (id,delivery_id,booking_request_id,teacher_id,state,starts_at_utc,ends_at_utc,schedule_timezone) VALUES (62,51,101,3,'confirmed','2026-12-21 06:30:00','2026-12-21 07:00:00','Asia/Tehran')");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_request_contact_snapshots (booking_request_id,snapshot_sequence,full_name) VALUES (101,1,'Sara Snapshot')");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_requests (id,student_id,selected_intro_course_id,requested_instrument_id,privacy_erased_at) VALUES (201,7,1,1,NULL),(202,7,1,1,NULL),(203,7,1,1,NULL)");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_request_teacher_deliveries (id,booking_request_id) VALUES (201,201),(202,202),(203,203)");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_request_confirmations (id,delivery_id,booking_request_id,teacher_id,state,starts_at_utc,ends_at_utc,schedule_timezone) VALUES (201,201,201,3,'confirmed','2026-12-23 06:30:00','2026-12-23 07:00:00','Asia/Tehran'),(202,202,202,3,'confirmed','2026-12-23 07:30:00','2026-12-23 08:00:00','Asia/Tehran'),(203,203,203,3,'confirmed','2026-12-23 08:30:00','2026-12-23 09:00:00','Asia/Tehran')");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_post_intro_preparations (id,booking_request_id,state,student_action_at,offer_id) VALUES (201,201,'checkout_pending',NULL,NULL),(202,202,'checkout_pending',NULL,NULL),(203,203,'checkout_pending',NULL,NULL)");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_request_student_notifications (id,uid,delivery_id,confirmation_id,notification_kind,state,attempt_count,next_attempt_at,lease_token_digest,lease_expires_at,last_error_code,handed_off_at,created_at,updated_at) VALUES (201,'N201',201,201,'post_intro_invitation','failed',0,NULL,NULL,NULL,NULL,NULL,'2026-01-01 00:00:00','2026-01-01 00:00:00'),(202,'N202',202,202,'post_intro_invitation','failed',0,NULL,NULL,NULL,NULL,NULL,'2026-01-01 00:00:00','2026-01-01 00:00:00')");

// The shipped student read model only resolves when the route/consent filters resolve.
add_filter('dzn_notification_student_route', fn() => 'email');
add_filter('dzn_notification_student_opted_in', fn() => true);

require_once __DIR__ . '/../src/Core/Support/Identifier.php';
require_once __DIR__ . '/../src/Core/Support/CommunicationDesignTokens.php';
require_once __DIR__ . '/../src/Core/Support/BrandIdentity.php';
require_once __DIR__ . '/../src/Core/Support/CalendarPreference.php';
require_once __DIR__ . '/../src/Core/Application/NotificationSupport.php';
require_once __DIR__ . '/../src/Core/Application/NotificationRetry.php';
require_once __DIR__ . '/../src/Core/Application/NotificationRule.php';
require_once __DIR__ . '/../src/Core/Application/NotificationSuppressionGuard.php';
require_once __DIR__ . '/../src/Core/Application/NotificationSuppressionService.php';
require_once __DIR__ . '/../src/Core/Infrastructure/Repository/NotificationSuppressionRepository.php';
require_once __DIR__ . '/../src/Core/Application/IntegrationSettingsService.php';
require_once __DIR__ . '/../src/Core/Application/NotificationRecipientReadPort.php';
require_once __DIR__ . '/../src/Core/Application/NotificationBoundRecipientReadPort.php';
require_once __DIR__ . '/../src/Core/Application/PortalNotificationRecorder.php';
require_once __DIR__ . '/../src/Core/Infrastructure/ReadModel/StudentNotificationRecipientReadModel.php';
require_once __DIR__ . '/../src/Integrations/Notifications/DelnavazanEmailRenderer.php';
require_once __DIR__ . '/../src/Core/Infrastructure/Repository/NotificationProviderRepository.php';
require_once __DIR__ . '/../src/Core/Infrastructure/Repository/NotificationRepository.php';
require_once __DIR__ . '/../src/Core/Infrastructure/Repository/NotificationAttemptRepository.php';
require_once __DIR__ . '/../src/Core/Infrastructure/Repository/NotificationTemplateRepository.php';
require_once __DIR__ . '/../src/Core/Infrastructure/Repository/PostIntroRepository.php';
require_once __DIR__ . '/../src/Core/Application/PostIntroNotificationAdministrationService.php';
require_once __DIR__ . '/../src/Integrations/Notifications/MetaWhatsAppConfiguration.php';
require_once __DIR__ . '/../src/Integrations/Notifications/MetaWhatsAppTemplateAuthority.php';
require_once __DIR__ . '/../src/Integrations/Notifications/PhoneNumberNormalizer.php';
require_once __DIR__ . '/../src/Integrations/MetaWhatsAppAdapter.php';
require_once __DIR__ . '/../src/Integrations/SmsIrAdapter.php';
require_once __DIR__ . '/../src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once __DIR__ . '/../src/Integrations/Notifications/NotificationCatalogue.php';
require_once __DIR__ . '/../src/Integrations/Notifications/SmsIrTemplateRegistry.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationEventRegistry.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationConditionEvaluator.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleScheduler.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleCopyRenderer.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleRepository.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleDeliveryRepository.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleReconciliationService.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleCutoverService.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/TeacherNotificationContactReadModel.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleEngine.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleEventPublisher.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleSeedService.php';
require_once __DIR__ . '/../src/Integrations/Notifications/Rules/NotificationRuleBootstrap.php';

use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationEventRegistry;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationConditionEvaluator;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleScheduler;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCopyRenderer;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleRepository;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleDeliveryRepository;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleReconciliationService;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleEngine;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleEventPublisher;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleSeedService;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Core\Application\NotificationSupport;

$GLOBALS['dzn_failures'] = array();
$GLOBALS['dzn_checks'] = 0;
function check(string $label, bool $cond): void {
    $GLOBALS['dzn_checks']++;
    if (!$cond) {
        $GLOBALS['dzn_failures'][] = $label;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}
function engine(): NotificationRuleEngine {
    $rules = new NotificationRuleRepository();
    $deliveries = new NotificationRuleDeliveryRepository();
    return new NotificationRuleEngine(
        $rules,
        $deliveries,
        new NotificationRuleReconciliationService($deliveries, $rules),
        new NotificationRuleCutoverService()
    );
}

/* ============================== 1. Pure decision classes ============================== */

// 1.1 Condition evaluator
$fields = array(
    'payment_state' => array('type' => 'string', 'operators' => array('eq', 'neq', 'in', 'not_in', 'exists', 'not_exists')),
    'student_id' => array('type' => 'number', 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte')),
    'amount' => array('type' => 'number', 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between')),
    'start_at' => array('type' => 'instant', 'operators' => array('exists', 'not_exists', 'eq', 'neq')),
    'course' => array('type' => 'string', 'operators' => array('eq', 'neq', 'in', 'not_in')),
);
$tree = array('op' => 'all', 'groups' => array(
    array('op' => 'any', 'conditions' => array(
        array('field' => 'payment_state', 'operator' => 'eq', 'value' => 'unpaid'),
        array('field' => 'payment_state', 'operator' => 'not_exists'),
    )),
    array('op' => 'all', 'conditions' => array(
        array('field' => 'student_id', 'operator' => 'gte', 'value' => 1),
        array('field' => 'amount', 'operator' => 'between', 'value' => array(0, 1000000)),
        array('field' => 'course', 'operator' => 'in', 'value' => array('Tar', 'Setar')),
        array('field' => 'start_at', 'operator' => 'exists', 'value' => null),
    )),
));
check('evaluator: unpaid match', NotificationConditionEvaluator::evaluate($tree, $fields, array('student_id' => 7, 'amount' => 500, 'course' => 'Setar', 'start_at' => '2026-12-20 10:00:00')));
check('evaluator: paid breaks any-group', !NotificationConditionEvaluator::evaluate($tree, $fields, array('student_id' => 7, 'amount' => 500, 'course' => 'Setar', 'start_at' => '2026-12-20 10:00:00', 'payment_state' => 'paid')));
check('evaluator: unknown field fails closed', !NotificationConditionEvaluator::evaluate($tree, array(), array('whatever' => 1)));
check('evaluator: empty tree matches all', NotificationConditionEvaluator::evaluate(array(), $fields, array('student_id' => 7)));
$v = NotificationConditionEvaluator::validate(array('op' => 'all', 'conditions' => array(array('field' => 'nope', 'operator' => 'eq', 'value' => 1))), $fields);
check('evaluator: validate rejects unknown field', !$v['ok'] && count($v['errors']) > 0);
$v2 = NotificationConditionEvaluator::validate(array('op' => 'all', 'conditions' => array(array('field' => 'amount', 'operator' => 'between', 'value' => array(1, 2)))), $fields);
check('evaluator: validate accepts between pair', $v2['ok']);
$v3 = NotificationConditionEvaluator::validate(array('op' => 'all', 'conditions' => array(array('field' => 'course', 'operator' => 'in', 'value' => array()))), $fields);
check('evaluator: validate rejects empty in-list', !$v3['ok']);

// 1.2 Scheduler
$s = NotificationRuleScheduler::resolve(array('mode' => 'immediate'), array(), '2026-12-20 08:00:00', 'UTC');
check('scheduler: immediate', $s['ok'] && $s['scheduled_for'] === '2026-12-20 08:00:00');
$s = NotificationRuleScheduler::resolve(array('mode' => 'delayed', 'seconds' => 7200), array(), '2026-12-20 08:00:00', 'UTC');
check('scheduler: delayed', $s['ok'] && $s['scheduled_for'] === '2026-12-20 10:00:00');
$s = NotificationRuleScheduler::resolve(array('mode' => 'reference', 'reference_field' => 'start_at', 'offset_seconds' => -86400), array('start_at' => '2026-12-20 10:00:00'), '2026-12-01 08:00:00', 'UTC');
check('scheduler: reference T-24h', $s['ok'] && $s['scheduled_for'] === '2026-12-19 10:00:00' && $s['reference_field'] === 'start_at');
$s = NotificationRuleScheduler::resolve(array('mode' => 'reference', 'reference_field' => 'start_at'), array(), '2026-12-01 08:00:00', 'UTC');
check('scheduler: missing reference field', !$s['ok'] && $s['error'] === 'reference_field_missing');
$s = NotificationRuleScheduler::resolve(array('mode' => 'bogus'), array(), '2026-12-01 08:00:00', 'UTC');
check('scheduler: invalid mode', !$s['ok'] && $s['error'] === 'schedule_mode_invalid');
// Quiet hours: 22:00-08:00 Asia/Tehran; observed 2026-12-20 01:00 UTC = 04:30 local → defer to 08:00 local.
$s = NotificationRuleScheduler::resolve(array('mode' => 'immediate', 'quiet_hours' => array('enabled' => true, 'start' => '22:00', 'end' => '08:00')), array(), '2026-12-20 01:00:00', 'Asia/Tehran');
check('scheduler: quiet hours defer', $s['ok'] && $s['scheduled_for'] > '2026-12-20 01:00:00');
$local = NotificationSupport::utcToLocal('Asia/Tehran', $s['scheduled_for']);
check('scheduler: quiet hours defer to 08:00 local', $local !== null && $local['time'] === '08:00');

// 1.3 Registry shape
$events = NotificationEventRegistry::events();
check('registry: 41 events (29 catalogue + 12 lifecycle)', count($events) === 41);
$catalogueKeys = NotificationCatalogue::keys();
$lifecycle = 0;
foreach ($events as $key => $contract) {
    if (!NotificationEventRegistry::isCatalogue($key)) $lifecycle++;
    foreach (array('label', 'category', 'audience', 'channels', 'variables', 'condition_fields', 'reference_fields', 'recipients', 'has_copy', 'mandatory', 'purpose') as $member) {
        if (!array_key_exists($member, $contract)) { check('registry: contract ' . $key . ' missing ' . $member, false); break; }
    }
    foreach ($contract['reference_fields'] as $rf) {
        $type = $contract['condition_fields'][$rf]['type'] ?? null;
        if ($type !== 'instant') check('registry: reference field ' . $key . '.' . $rf . ' is instant-typed', false);
    }
    if (!in_array($contract['audience'], array('student', 'teacher', 'admin'), true)) check('registry: ' . $key . ' audience valid', false);
}
check('registry: 12 lifecycle events', $lifecycle === 12);
check('registry: has_copy matches catalogue membership', NotificationEventRegistry::hasCopy('booking.confirmed.student') && !NotificationEventRegistry::hasCopy('payment.completed'));
check('registry: catalogue parity', count(array_filter($catalogueKeys, fn($k) => NotificationEventRegistry::has($k))) === 29);

// 1.4 Copy renderer
$invitationVars = array('name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => 'شنبه ۱۰ آبان', 'portal_url' => 'https://academy.test/student-portal/');
$r = NotificationRuleCopyRenderer::render('booking.confirmed.student', 'email', 'fa-IR', array(), $invitationVars);
check('copy: catalogue render ok', $r['ok'] && $r['subject'] !== '' && strpos($r['body'], 'Sara') !== false);
$r = NotificationRuleCopyRenderer::render('booking.confirmed.student', 'email', 'fa-IR', array(), array('name' => 'Sara'));
check('copy: missing variable refused', !$r['ok']);
$r = NotificationRuleCopyRenderer::render('payment.completed', 'email', 'fa-IR', array(), array('name' => 'Sara', 'amount' => 5, 'course' => 'Tar', 'portal_url' => 'https://x'));
check('copy: lifecycle without overrides refused', !$r['ok'] && $r['error'] === 'copy_missing_for_lifecycle_event');
$overrides = array('email' => array('fa-IR' => array('subject' => 'Payee!', 'body' => 'Salam {{name}} — {{course}} paid.')));
$r = NotificationRuleCopyRenderer::render('payment.completed', 'email', 'fa-IR', $overrides, array('name' => 'Sara', 'amount' => 5, 'course' => 'Tar', 'portal_url' => 'https://x'));
check('copy: lifecycle override renders', $r['ok'] && strpos($r['body'], 'Sara') !== false);

/* ============================== 2. Engine end-to-end scenarios ============================== */

function publish(string $eventKey, array $facts, string $idKey): int {
    return NotificationRuleEventPublisher::dispatch($eventKey, 'test_subject', 7, $facts, $idKey, false);
}
function ruleInput(string $eventKey, array $over = array()): array {
    $contract = NotificationEventRegistry::contract($eventKey);
    return array_merge(array(
        'event_key' => $eventKey,
        'name' => 'Rule ' . $eventKey,
        'category' => (string) $contract['category'],
        'state' => 'active',
        'condition_tree' => array(),
        'recipients' => $contract['recipients'],
        'channels' => array('email'),
        'schedule' => array('mode' => 'immediate'),
        'copy_overrides' => array(),
        'retry_policy' => array(),
    ), $over);
}
function deliveriesFor(string $eventKey, ?int $ruleId = null): array {
    global $wpdb;
    $sql = "SELECT * FROM wp_dzn_notification_rule_deliveries WHERE event_key = '" . $eventKey . "'";
    if ($ruleId !== null) $sql .= " AND rule_id = " . (int) $ruleId;
    return $wpdb->get_results($sql);
}

// 2.1 Happy path: immediate email dispatch.
$eng = engine();
$rid = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'Confirmed follow-up')), 1);
check('engine: rule created', $rid > 0);
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
publish('booking.confirmed.student', array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'confirmed:1');
$processed = $eng->processPendingEvents(50);
check('engine: event processed', $processed === 1);
$rows = deliveriesFor('booking.confirmed.student', $rid);
check('engine: one delivery created', count($rows) === 1 && (string) $rows[0]->state === 'scheduled');
$GLOBALS['dzn_wp_mail_calls'] = array();
$handed = $eng->dispatchDue(25);
if ($handed !== 1) {
    fwrite(STDERR, "DEBUG handoff rows: " . json_encode($GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_deliveries")) . "\n");
    fwrite(STDERR, "DEBUG handoff logs: " . json_encode($GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_logs")) . "\n");
    fwrite(STDERR, "DEBUG attempts: " . json_encode($GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts")) . "\n");
}
check('engine: hand-off dispatched', $handed === 1);
$rows = deliveriesFor('booking.confirmed.student', $rid);
check('engine: delivery dispatched state', (string) $rows[0]->state === 'dispatched' && (int) $rows[0]->attempt_count === 1);
check('engine: email sent to student', count($GLOBALS['dzn_wp_mail_calls']) === 1 && $GLOBALS['dzn_wp_mail_calls'][0]['to'] === 'student7@example.com');

// 2.2 Disabled rule does not dispatch.
$eng = engine();
$rid = $eng->createRule(ruleInput('post_intro.invitation.student', array('state' => 'draft')), 1);
publish('post_intro.invitation.student', array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'portal_url' => home_url('/student-portal/')), 'invitation:draft:1');
$eng->processPendingEvents(50);
check('engine: draft rule created no delivery', count(deliveriesFor('post_intro.invitation.student', $rid)) === 0);
$eng->setState($rid, 'active', 1);
NotificationRuleCutoverService::set('post_intro.invitation.student', true, 1, 'test');
publish('post_intro.invitation.student', array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'portal_url' => home_url('/student-portal/')), 'invitation:active:1');
$eng->processPendingEvents(50);
check('engine: activated rule dispatches', count(deliveriesFor('post_intro.invitation.student', $rid)) === 1);

// 2.3 Acceptance 1+2: unpaid enrolment delayed follow-up, suppressed by payment.
$eng = engine();
$rid = $eng->createRule(ruleInput('post_intro.invitation.student', array(
    'name' => 'Unpaid follow-up',
    'condition_tree' => array('op' => 'all', 'groups' => array(array('op' => 'all', 'conditions' => array(array('field' => 'payment_state', 'operator' => 'not_exists'))))),
    'schedule' => array('mode' => 'delayed', 'seconds' => 3600),
)), 1);
NotificationRuleCutoverService::set('post_intro.invitation.student', true, 1, 'test');
publish('post_intro.invitation.student', array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'portal_url' => home_url('/student-portal/')), 'invitation:unpaid:1');
$eng->processPendingEvents(50);
$rows = deliveriesFor('post_intro.invitation.student', $rid);
check('accept 1: delayed follow-up created', count($rows) === 1 && (string) $rows[0]->state === 'scheduled');
check('accept 1: scheduled in the future', (string) $rows[0]->scheduled_for > gmdate('Y-m-d H:i:s'));
publish('payment.completed', array('student_id' => 7, 'amount' => 150000, 'purpose' => 'term'), 'payment:1');
$eng->processPendingEvents(50);
$rows = deliveriesFor('post_intro.invitation.student', $rid);
if (!(count($rows) === 1 && (string) $rows[0]->state === 'suppressed' && (string) $rows[0]->last_error_code === 'obsolete_after_payment.completed')) {
    fwrite(STDERR, "DEBUG accept2 rows: " . json_encode($rows) . "\n");
    fwrite(STDERR, "DEBUG accept2 all: " . json_encode($GLOBALS['wpdb']->get_results("SELECT id,rule_id,event_key,state,last_error_code FROM wp_dzn_notification_rule_deliveries")) . "\n");
    fwrite(STDERR, "DEBUG accept2 logs: " . json_encode($GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_logs")) . "\n");
}
check('accept 2: payment suppressed the follow-up', count($rows) === 1 && (string) $rows[0]->state === 'suppressed' && (string) $rows[0]->last_error_code === 'obsolete_after_payment.completed');

// 2.4 Acceptance 3: reschedule recalculates pending reminder.
$eng = engine();
$rid = $eng->createRule(ruleInput('lesson.reminder.student', array(
    'schedule' => array('mode' => 'reference', 'reference_field' => 'start_at', 'offset_seconds' => -86400),
)), 1);
NotificationRuleCutoverService::set('lesson.reminder.student', true, 1, 'test');
publish('lesson.reminder.student', array('student_id' => 7, 'lesson_id' => 42, 'start_at' => '2026-12-20 10:00:00', 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-20 10:00', 'portal_url' => home_url('/student-portal/'), 'absence_url' => home_url('/student-portal/')), 'reminder:42');
$eng->processPendingEvents(50);
$rows = deliveriesFor('lesson.reminder.student', $rid);
check('accept 3a: reference reminder T-24h', count($rows) === 1 && (string) $rows[0]->scheduled_for === '2026-12-19 10:00:00');
publish('lesson.rescheduled', array('student_id' => 7, 'lesson_id' => 42, 'start_at' => '2026-12-22 10:00:00', 'old_start_at' => '2026-12-20 10:00:00', 'course' => 'Tar'), 'rescheduled:42');
$eng->processPendingEvents(50);
$rows = deliveriesFor('lesson.reminder.student', $rid);
check('accept 3b: reminder recalculated to new T-24h', count($rows) === 1 && (string) $rows[0]->scheduled_for === '2026-12-21 10:00:00' && (string) $rows[0]->state === 'scheduled');

// 2.5 Acceptance 4: lesson cancellation invalidates pending reminders.
$eng = engine();
$rid = $eng->createRule(ruleInput('lesson.reminder.student', array(
    'schedule' => array('mode' => 'reference', 'reference_field' => 'start_at', 'offset_seconds' => -86400),
)), 1);
NotificationRuleCutoverService::set('lesson.reminder.student', true, 1, 'test');
publish('lesson.reminder.student', array('student_id' => 7, 'lesson_id' => 42, 'start_at' => '2026-12-20 10:00:00', 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-20 10:00', 'portal_url' => home_url('/student-portal/'), 'absence_url' => home_url('/student-portal/')), 'reminder:c:42');
$eng->processPendingEvents(50);
publish('lesson.cancelled.student', array('student_id' => 7, 'lesson_id' => 42, 'course' => 'Tar'), 'cancel:42');
$eng->processPendingEvents(50);
$rows = deliveriesFor('lesson.reminder.student', $rid);
check('accept 4: cancellation invalidated reminder', count($rows) === 1 && (string) $rows[0]->state === 'cancelled' && (string) $rows[0]->last_error_code === 'lesson_cancelled');

// 2.6 Acceptance 5: duplicate publication does not duplicate delivery.
$eng = engine();
$rid = $eng->createRule(ruleInput('booking.confirmed.student'), 1);
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$first = publish('booking.confirmed.student', array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'dup:1');
$second = publish('booking.confirmed.student', array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'dup:1');
check('accept 5a: duplicate publish is a no-op', $first > 0 && $second === 0);
$eng->processPendingEvents(50);
$eng->processPendingEvents(50);
check('accept 5b: exactly one delivery', count(deliveriesFor('booking.confirmed.student', $rid)) === 1);

// 2.7 Acceptance 7: WhatsApp channel requires approved Meta template mapping.
$bad = NotificationRuleEngine::validateRuleConfig('booking.cancelled.teacher', ruleInput('booking.cancelled.teacher', array('channels' => array('whatsapp'), 'recipients' => array('teacher'))));
check('accept 7a: non-mapped WhatsApp refused at validation', !$bad['ok'] && implode(' ', $bad['errors']) !== '' && strpos(implode(' ', $bad['errors']), 'Meta') !== false);
$ok = NotificationRuleEngine::validateRuleConfig('booking.confirmed.student', ruleInput('booking.confirmed.student', array('channels' => array('email', 'whatsapp'))));
check('accept 7b: allowlisted WhatsApp mapping validates', $ok['ok']);

// 2.8 Acceptance 8: confirmed refused delivery retried safely (provider ambiguity is terminal).
$GLOBALS['wpdb']->query("UPDATE wp_dzn_teachers SET phone='+989121234567' WHERE id=3");
$eng = engine();
$rid = $eng->createRule(ruleInput('lesson.cancelled.teacher', array('name' => 'Confirmed retry', 'channels' => array('sms'), 'recipients' => array('teacher'))), 1);
NotificationRuleCutoverService::set('lesson.cancelled.teacher', true, 1, 'test');
NotificationRuleEventPublisher::dispatch('lesson.cancelled.teacher', 'lesson', 3, array('teacher_id' => 3, 'teacher' => 'Reza Asadi', 'course' => 'Tar', 'student' => 'Sara', 'when' => '2026-12-21 10:00', 'teacher_portal_url' => home_url('/teacher-portal/')), 'retry:1');
$eng->processPendingEvents(50);
$GLOBALS['dzn_http_queue'] = array();
$eng->dispatchDue(25);
$rows = deliveriesFor('lesson.cancelled.teacher', $rid);
check('accept 8a: confirmed failed attempt re-armed with backoff', (string) $rows[0]->state === 'queued' && (int) $rows[0]->attempt_count === 1 && (string) $rows[0]->next_attempt_at > gmdate('Y-m-d H:i:s'));
check('accept 8b: retry scheduled in the future', (string) $rows[0]->scheduled_for > gmdate('Y-m-d H:i:s'));
// Force the backoff window closed, configure a successful provider response, then the retry succeeds.
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET scheduled_for = '2000-01-01 00:00:00' WHERE id = " . (int) $rows[0]->id);
$settings = new \Delnavazan\Platform\Core\Application\IntegrationSettingsService();
$settings->save('sms_ir', array('api_key' => 'test-key', 'sender_id' => '3000', 'template_teacher_class_cancelled_id' => '77'));
$GLOBALS['dzn_http_queue'] = array(array('response' => array('code' => 200), 'body' => '{"status":1}'));
$eng->dispatchDue(25);
$rows = deliveriesFor('lesson.cancelled.teacher', $rid);
check('accept 8c: retry succeeded', (string) $rows[0]->state === 'dispatched' && (int) $rows[0]->attempt_count === 2 && $rows[0]->last_error_code === null);
$settings->save('sms_ir', array('api_key' => '', 'sender_id' => '', 'template_teacher_class_cancelled_id' => ''));
$GLOBALS['dzn_wp_mail_result'] = true;

// 2.9 Acceptance 9: rollback restores the previous rule.
$eng = engine();
$rid = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'Original', 'schedule' => array('mode' => 'immediate'))), 1);
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$v2 = $eng->updateRule($rid, ruleInput('booking.confirmed.student', array('name' => 'Changed', 'schedule' => array('mode' => 'delayed', 'seconds' => 600))), 1);
$def = (new NotificationRuleRepository())->definition($rid);
$active = (new NotificationRuleRepository())->version((int) $def->active_version_id);
check('accept 9a: update created a new version', (int) $active->version_number === 2);
$v3 = $eng->rollbackToVersion($rid, (int) $active->id - 1, 1);
$def = (new NotificationRuleRepository())->definition($rid);
$active = (new NotificationRuleRepository())->version((int) $def->active_version_id);
$schedule = json_decode((string) $active->schedule_config, true);
check('accept 9b: rollback restored the previous configuration', (int) $active->version_number === 3 && ($schedule['mode'] ?? null) === 'immediate');
check('accept 9c: definition points at restored version', (int) $def->active_version_id === (int) $active->id);

// 2.10 Acceptance 10: parity seeding produces drafts matching legacy timing.
$seeded = (new NotificationRuleSeedService())->prepareParityRules(1);
check('accept 10a: 29 parity rules seeded', $seeded === 29);
$repo = new NotificationRuleRepository();
$defs = $repo->definitions();
$parityDefs = array_values(array_filter($defs, fn($d) => str_ends_with((string) $d->name, '— parity')));
check('accept 10b: seeds are drafts (inactive)', count($parityDefs) === 29 && count(array_filter($parityDefs, fn($d) => (string) $d->state === 'draft')) === 29);
$introReminder = $repo->definitionsForEvent('booking.intro_reminder.student');
$ver = $repo->version((int) $introReminder[0]->active_version_id);
$schedule = json_decode((string) $ver->schedule_config, true);
check('accept 10c: intro reminder keeps T-24h legacy timing', ($schedule['mode'] ?? null) === 'reference' && ($schedule['reference_field'] ?? null) === 'start_at' && (int) ($schedule['offset_seconds'] ?? 0) === -86400);
$secondSeed = (new NotificationRuleSeedService())->prepareParityRules(1);
check('accept 10d: seeding is idempotent', $secondSeed === 0);

// 2.11 Suppression guard at claim time.
$eng = engine();
$rid = $eng->createRule(ruleInput('lesson.reminder.student', array('schedule' => array('mode' => 'immediate'))), 1);
NotificationRuleCutoverService::set('lesson.reminder.student', true, 1, 'test');
publish('lesson.reminder.student', array('student_id' => 7, 'lesson_id' => 9, 'start_at' => gmdate('Y-m-d H:i:s'), 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => 'x', 'portal_url' => home_url('/student-portal/'), 'absence_url' => home_url('/student-portal/')), 'optout:1');
$eng->processPendingEvents(50);
$digest = hash_hmac('sha256', 'recipient:student:7', wp_salt('dzn_notification'));
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_suppressions (uid,subject_kind,subject_digest,purpose,state,effective_from,suppression_version,created_at,updated_at) VALUES ('S1','student','" . $digest . "','lesson.reminder.student','active','2000-01-01 00:00:00',1,'2026-12-01 00:00:00','2026-12-01 00:00:00')");
$eng->dispatchDue(25);
$rows = deliveriesFor('lesson.reminder.student', $rid);
check('engine: opted-out recipient suppressed at claim', count($rows) === 1 && (string) $rows[0]->state === 'suppressed' && (string) $rows[0]->last_error_code === 'recipient_opted_out');

// 2.12 Admin test delivery goes only to academy-owned contacts.
$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', false, 1, 'test');
$rid = $eng->createRule(ruleInput('booking.confirmed.student', array('state' => 'inactive')), 1);
$GLOBALS['dzn_wp_mail_calls'] = array();
$result = $eng->testDelivery($rid, 1);
$rows = $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE event_id = 0");
check('engine: test delivery ok', !empty($result['ok']));
check('engine: test delivery targets admin contact only', count($rows) === 1 && (string) $rows[0]->recipient_kind === 'admin' && (int) $rows[0]->recipient_id === 0);
check('engine: test email went to owner address', count($GLOBALS['dzn_wp_mail_calls']) > 0 && $GLOBALS['dzn_wp_mail_calls'][0]['to'] === 'owner@academy.test');

// 2.13 Cutover gate: engine does not process events it does not own.
$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', false, 1, 'test');
$rid = $eng->createRule(ruleInput('booking.confirmed.student'), 1);
publish('booking.confirmed.student', array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'cutover:1');
$eng->processPendingEvents(50);
check('engine: cutover-off event processed without delivery', count(deliveriesFor('booking.confirmed.student', $rid)) === 0);
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
publish('booking.confirmed.student', array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'cutover:2');
$eng->processPendingEvents(50);
check('engine: cutover-on event creates delivery', count(deliveriesFor('booking.confirmed.student', $rid)) === 1);

// 2.14 Deactivating a rule cancels its pending deliveries.
$eng = engine();
$rid = $eng->createRule(ruleInput('post_intro.invitation.student', array('schedule' => array('mode' => 'delayed', 'seconds' => 7200))), 1);
NotificationRuleCutoverService::set('post_intro.invitation.student', true, 1, 'test');
publish('post_intro.invitation.student', array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'portal_url' => home_url('/student-portal/')), 'deactivate:1');
$eng->processPendingEvents(50);
$eng->setState($rid, 'inactive', 1);
$rows = deliveriesFor('post_intro.invitation.student', $rid);
check('engine: deactivation cancels pending deliveries', count($rows) === 1 && (string) $rows[0]->state === 'cancelled' && (string) $rows[0]->last_error_code === 'rule_deactivated');

// 2.15 Dry run reports conditions and scheduling without writes.
$before = count($GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_deliveries"));
$dry = NotificationRuleEngine::dryRun('booking.confirmed.student', ruleInput('booking.confirmed.student', array(
    'condition_tree' => array('op' => 'all', 'groups' => array(array('op' => 'all', 'conditions' => array(array('field' => 'payment_state', 'operator' => 'not_exists'))))),
)), array('student_id' => 7));
check('engine: dry run matches conditions', $dry['ok'] && !empty($dry['conditions_match']));
check('engine: dry run writes nothing', count($GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_deliveries")) === $before);

/* ============================== 3. Booking confirmed bridge (ORP-NOT-002) ============================== */

$beforeEventId = (int) $GLOBALS['wpdb']->get_var("SELECT COALESCE(MAX(id),0) FROM wp_dzn_notification_rule_events");
\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleBootstrap::onBookingConfirmed(51, 62);
$confirmedEvent = $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_events WHERE id > " . $beforeEventId . " ORDER BY id ASC LIMIT 1");
check('ORP-NOT-002: hook emits one confirmed event with booking subject', is_object($confirmedEvent) && (string) $confirmedEvent->event_key === 'booking.confirmed.student' && (string) $confirmedEvent->subject_kind === 'booking' && (int) $confirmedEvent->subject_id === 62);
$confirmedPayload = is_object($confirmedEvent) ? json_decode((string) $confirmedEvent->payload, true) : array();
$confirmedFacts = (array) ($confirmedPayload['facts'] ?? array());
check('ORP-NOT-002: student_id comes from booking request not delivery id', (int) ($confirmedFacts['student_id'] ?? 0) === 7 && (int) ($confirmedFacts['student_id'] ?? 0) !== 51);
check('ORP-NOT-002: copy variables complete from authoritative rows', ($confirmedFacts['name'] ?? '') === 'Sara Testi' && ($confirmedFacts['teacher'] ?? '') === 'Reza Asadi' && ($confirmedFacts['course'] ?? '') === 'تار' && ($confirmedFacts['instrument'] ?? '') === 'تار' && trim((string) ($confirmedFacts['when'] ?? '')) !== '' && ($confirmedFacts['portal_url'] ?? '') === home_url('/student-portal/'));
check('ORP-NOT-002: start_at fact comes from confirmation', ($confirmedFacts['start_at'] ?? '') === '2026-12-21 06:30:00');
$beforeMismatch = (int) $GLOBALS['wpdb']->get_var("SELECT COALESCE(MAX(id),0) FROM wp_dzn_notification_rule_events");
\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleBootstrap::onBookingConfirmed(999, 62);
check('ORP-NOT-002: mismatched delivery/confirmation emits nothing', (int) $GLOBALS['wpdb']->get_var("SELECT COALESCE(MAX(id),0) FROM wp_dzn_notification_rule_events") === $beforeMismatch);
$emptyRender = NotificationRuleCopyRenderer::render('booking.confirmed.student', 'email', 'fa-IR', array(), array('name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '', 'portal_url' => 'https://academy.test/student-portal/'));
check('ORP-NOT-002: copy renderer refuses empty required variable', !$emptyRender['ok'] && str_starts_with((string) ($emptyRender['error'] ?? ''), 'required_variable_empty:'));
$emptyWebsite = NotificationRuleCopyRenderer::render('booking.confirmed.student', 'website', 'fa-IR', array(), array('name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '', 'portal_url' => 'https://academy.test/student-portal/'));
check('ORP-NOT-002: website copy refuses empty required variable', !$emptyWebsite['ok'] && str_starts_with((string) ($emptyWebsite['error'] ?? ''), 'required_variable_empty:'));
$emptySms = NotificationRuleCopyRenderer::render('lesson.reminder.student', 'sms', 'fa-IR', array(), array('name' => 'Sara', 'course' => 'Tar', 'teacher' => 'Reza', 'when' => '', 'portal_url' => 'https://academy.test/student-portal/'));
check('ORP-NOT-002: SMS copy refuses empty required variable', !$emptySms['ok'] && str_starts_with((string) ($emptySms['error'] ?? ''), 'required_variable_empty:'));
$waAdapter = new \Delnavazan\Platform\Integrations\MetaWhatsAppAdapter(new \Delnavazan\Platform\Core\Application\IntegrationSettingsService());
check('ORP-NOT-002: WhatsApp adapter constructs with settings authority', $waAdapter instanceof \Delnavazan\Platform\Integrations\MetaWhatsAppAdapter);

$eng = engine();
$ridBridge = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-002 confirmed bridge', 'channels' => array('email'))), 1);
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$eng->processPendingEvents(200);
$bridgeRows = deliveriesFor('booking.confirmed.student', $ridBridge);
check('ORP-NOT-002: engine creates one delivery for the actual student', count($bridgeRows) === 1 && (int) $bridgeRows[0]->recipient_id === 7 && (string) $bridgeRows[0]->recipient_kind === 'student');
$bridgeSnapshot = count($bridgeRows) === 1 ? json_decode((string) $bridgeRows[0]->facts_snapshot, true) : array();
check('ORP-NOT-002: delivery facts carry complete variables', is_array($bridgeSnapshot) && (int) ($bridgeSnapshot['student_id'] ?? 0) === 7 && trim((string) ($bridgeSnapshot['when'] ?? '')) !== '' && ($bridgeSnapshot['name'] ?? '') === 'Sara Testi');
$GLOBALS['dzn_wp_mail_calls'] = array();
$bridgeHanded = count($bridgeRows) === 1 ? $eng->handOffDelivery((int) $bridgeRows[0]->id) : false;
$bridgeRows = deliveriesFor('booking.confirmed.student', $ridBridge);
check('ORP-NOT-002: email handoff succeeds with complete copy', $bridgeHanded === true && count($bridgeRows) === 1 && (string) $bridgeRows[0]->state === 'dispatched' && count($GLOBALS['dzn_wp_mail_calls']) === 1 && $GLOBALS['dzn_wp_mail_calls'][0]['to'] === 'student7@example.com');
$bridgeBody = (string) ($GLOBALS['dzn_wp_mail_calls'][0]['body'] ?? '');
check('ORP-NOT-002: rendered email uses actual facts without empty placeholders', str_contains($bridgeBody, 'Sara Testi') && str_contains($bridgeBody, 'Reza Asadi') && str_contains($bridgeBody, 'تار') && !str_contains($bridgeBody, '{{'));

$ridIncomplete = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-002 incomplete refusal', 'channels' => array('email'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 777, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'تار', 'portal_url' => home_url('/student-portal/')), 'orp_not_002_incomplete:1');
$eng->processPendingEvents(200);
$incompleteRows = deliveriesFor('booking.confirmed.student', $ridIncomplete);
check('ORP-NOT-002: incomplete-fact event creates a delivery for refusal test', count($incompleteRows) === 1);
$GLOBALS['dzn_wp_mail_calls'] = array();
if (count($incompleteRows) === 1) $eng->handOffDelivery((int) $incompleteRows[0]->id);
$incompleteAttempt = count($incompleteRows) === 1
    ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id = " . (int) $incompleteRows[0]->id . " ORDER BY id DESC LIMIT 1")
    : null;
check('ORP-NOT-002: incomplete copy refused before email handoff', count($GLOBALS['dzn_wp_mail_calls']) === 0 && is_object($incompleteAttempt) && str_contains((string) $incompleteAttempt->outcome_code, 'required_variable_empty:when'));
$incompleteRows = deliveriesFor('booking.confirmed.student', $ridIncomplete);
check('ORP-NOT-002: incomplete copy delivery is not marked dispatched', count($incompleteRows) === 1 && (string) $incompleteRows[0]->state !== 'dispatched');

$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_request_confirmations (id,delivery_id,booking_request_id,teacher_id,state,starts_at_utc,ends_at_utc,schedule_timezone) VALUES (64,53,101,3,'confirmed','2026-12-22 06:30:00','2026-12-22 07:00:00','Asia/Tehran')");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_booking_request_teacher_deliveries (id,booking_request_id) VALUES (53,101)");
$ridWhatsApp = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-002 whatsapp settings', 'channels' => array('whatsapp'))), 1);
\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleBootstrap::onBookingConfirmed(53, 64);
$eng->processPendingEvents(200);
$waRows = deliveriesFor('booking.confirmed.student', $ridWhatsApp);
check('ORP-NOT-002: WhatsApp rule delivery created for actual student', count($waRows) === 1 && (int) $waRows[0]->recipient_id === 7);
if (count($waRows) === 1) $eng->handOffDelivery((int) $waRows[0]->id);
$waAttempt = count($waRows) === 1
    ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id = " . (int) $waRows[0]->id . " ORDER BY id DESC LIMIT 1")
    : null;
check('ORP-NOT-002: WhatsApp construction reaches configuration refusal without handoff_error', is_object($waAttempt) && str_contains((string) $waAttempt->outcome_code, 'send_refused') && !str_contains((string) $waAttempt->outcome_code, 'handoff_error'));

/* ============================== 4. Cutover coverage and preconditions (ORP-NOT-001) ============================== */

$registryKeys = NotificationEventRegistry::keys();
$publisherEvents = NotificationRuleCutoverService::publisherEvents();
$guardEvents = NotificationRuleCutoverService::legacyGuardEvents();
check('cutover: publisher coverage lists only registered events', count($publisherEvents) === 17 && array_diff($publisherEvents, $registryKeys) === array());
check('cutover: guard coverage lists only registered events', count($guardEvents) === 21 && array_diff($guardEvents, $registryKeys) === array());

// Source check: every declared publisher event has a publisher call site and every declared guard event has a legacyGuard call site.
$rootDir = dirname(__DIR__, 2);
$publisherSources = array();
$guardSources = array();
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rootDir . '/platform/src', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') continue;
    $source = (string) file_get_contents($file->getPathname());
    if (str_contains($source, 'NotificationRuleEventPublisher::dispatch')) $publisherSources[$file->getPathname()] = $source;
    if (str_contains($source, 'legacyGuard(')) $guardSources[$file->getPathname()] = $source;
}
$publisherMisses = array();
foreach ($publisherEvents as $eventKey) {
    $found = false;
    foreach ($publisherSources as $source) {
        if (str_contains($source, "'" . $eventKey . "'")) { $found = true; break; }
        if ($eventKey === 'renewal.guarantee_deadline_approaching.student' && str_contains($source, 'RENEWAL_GUARANTEE_DEADLINE_EVENT')) $found = true;
        if ($eventKey === 'renewal.manual_payment_required.student' && str_contains($source, 'RENEWAL_MANUAL_PAYMENT_REQUIRED_EVENT')) $found = true;
    }
    if (!$found) $publisherMisses[] = $eventKey;
}
check('cutover: publisher coverage matches source publisher call sites', $publisherMisses === array());
$guardMisses = array();
foreach ($guardEvents as $eventKey) {
    $found = false;
    foreach ($guardSources as $source) {
        if (str_contains($source, "'" . $eventKey . "'")) { $found = true; break; }
        if ($eventKey === 'booking.confirmed.student' && str_contains($source, 'legacyGuard(self::eventKeyFor(\$row))') && str_contains($source, "'booking.'.\$kind.'.student'")) { $found = true; break; }
    }
    if (!$found) $guardMisses[] = $eventKey;
}
check('cutover: guard coverage matches source legacyGuard call sites', $guardMisses === array());
$guardOnly = array_values(array_diff($guardEvents, $publisherEvents));
sort($guardOnly);
check('cutover: guard-only events are explicitly blocked from cutover', $guardOnly === array(
    'attendance.absence_reported.admin',
    'attendance.absence_reported.teacher',
    'booking.intro_reminder.student',
    'booking.new.teacher',
    'booking.submitted.admin',
    'post_intro.term_payment.teacher',
));

update_option('dzn_notification_rule_cutover', array());
$missingPublisherRefused = false;
try { NotificationRuleCutoverService::set('booking.new.teacher', true, 1, 'test'); }
catch (\RuntimeException $error) { $missingPublisherRefused = $error->getMessage() === 'notification_event_publisher_missing'; }
check('cutover: guard-only event without publisher cannot be enabled', $missingPublisherRefused && !NotificationRuleCutoverService::engineOwns('booking.new.teacher') && !isset(NotificationRuleCutoverService::map()['booking.new.teacher']));

$activeRuleRequired = false;
try { NotificationRuleCutoverService::set('booking.cancelled.teacher', true, 1, 'test'); }
catch (\RuntimeException $error) { $activeRuleRequired = $error->getMessage() === 'notification_rule_active_required'; }
check('cutover: publisher event without active rule cannot be enabled', $activeRuleRequired && !NotificationRuleCutoverService::engineOwns('booking.cancelled.teacher'));

$eng = engine();
$ridCancel = $eng->createRule(ruleInput('booking.cancelled.teacher', array('name' => 'ORP-NOT-001 cutover rule', 'channels' => array('email'), 'recipients' => array('teacher'))), 1);
NotificationRuleCutoverService::set('booking.cancelled.teacher', true, 1, 'test');
check('cutover: publisher event with active rule can be enabled', NotificationRuleCutoverService::engineOwns('booking.cancelled.teacher'));
$eng->setState($ridCancel, 'inactive', 1);
check('cutover: deactivated active rule disables effective engine ownership', !NotificationRuleCutoverService::engineOwns('booking.cancelled.teacher'));
$eng->setState($ridCancel, 'active', 1);
check('cutover: reactivated rule restores engine ownership', NotificationRuleCutoverService::engineOwns('booking.cancelled.teacher'));
NotificationRuleCutoverService::set('booking.cancelled.teacher', false, 1, 'rollback');
check('cutover: returning to legacy always allowed', !NotificationRuleCutoverService::engineOwns('booking.cancelled.teacher'));

update_option('dzn_notification_rule_cutover', array('booking.new.teacher' => true));
check('cutover: stale flag on guard-only event is ignored and legacy stays in control', !NotificationRuleCutoverService::engineOwns('booking.new.teacher'));
NotificationRuleCutoverService::set('booking.new.teacher', false, 1, 'clear stale');
check('cutover: stale flag on guard-only event can be cleared', !isset(NotificationRuleCutoverService::map()['booking.new.teacher']) || empty(NotificationRuleCutoverService::map()['booking.new.teacher']));

/* ============================== 5. Post-intro notification administration atomic commands (ORP-NOT-003) ============================== */

$GLOBALS['wpdb']->query("DELETE FROM wp_dzn_platform_audit_events");
$GLOBALS['wpdb']->query("DELETE FROM wp_dzn_booking_request_student_notifications WHERE notification_kind='post_intro_reminder' AND delivery_id IN (201,203)");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00',handed_off_at=NULL,next_attempt_at=NULL,lease_token_digest=NULL,lease_expires_at=NULL,last_error_code=NULL WHERE id IN (201,202)");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET state='checkout_pending',student_action_at=NULL,offer_id=NULL WHERE booking_request_id IN (201,202,203)");
$notificationRow = static function (int $deliveryId, string $kind) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM wp_dzn_booking_request_student_notifications WHERE delivery_id=%d AND notification_kind=%s LIMIT 1", $deliveryId, $kind));
};
$auditCount = static function (string $eventType): int {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM wp_dzn_platform_audit_events WHERE event_type=%s", $eventType));
};
$postIntroAdmin = new \Delnavazan\Platform\Core\Application\PostIntroNotificationAdministrationService();

// Resend: first call atomically requeues + audits; same-key replay is stable; conflict and policy refusals hold.
$resend = $postIntroAdmin->resendPaymentLink(201, 'orp-not-003-resend-1');
check('ORP-NOT-003: resend requeues and audits atomically', ($resend['state'] ?? '') === 'queued' && (int) ($resend['notification_id'] ?? 0) === 201 && empty($resend['replayed']) && $auditCount('post_intro.payment_link_resend') === 1);
$resendRow = $notificationRow(201, 'post_intro_invitation');
check('ORP-NOT-003: resend notification is queued', is_object($resendRow) && (string) $resendRow->state === 'queued');
$resendAudit = $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_platform_audit_events WHERE event_type='post_intro.payment_link_resend' LIMIT 1");
$resendDetail = is_object($resendAudit) ? json_decode((string) $resendAudit->safe_detail, true) : array();
check('ORP-NOT-003: resend audit carries result, prior state, actor and reason', is_array($resendDetail) && ($resendDetail['result_state'] ?? '') === 'queued' && ($resendDetail['prior_state'] ?? '') === 'failed' && (int) ($resendDetail['notification_id'] ?? 0) === 201 && is_object($resendAudit) && (string) $resendAudit->actor_type === 'administrator' && (int) $resendAudit->actor_id === 1 && (string) $resendAudit->reason_code === 'staff_delivery_action' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $resendAudit->occurred_at) === 1);
$resendUpdatedAt = (string) $resendRow->updated_at;
$resendReplay = $postIntroAdmin->resendPaymentLink(201, 'orp-not-003-resend-1');
$resendRowAfter = $notificationRow(201, 'post_intro_invitation');
check('ORP-NOT-003: same-key resend replay is stable and does not mutate', ($resendReplay['state'] ?? '') === 'queued' && ($resendReplay['replayed'] ?? false) === true && (string) ($resendReplay['message'] ?? '') === (string) $resend['message'] && (int) ($resendReplay['notification_id'] ?? 0) === 201 && $auditCount('post_intro.payment_link_resend') === 1 && (string) $resendRowAfter->updated_at === $resendUpdatedAt);

$resendConflict = false;
try { $postIntroAdmin->resendPaymentLink(202, 'orp-not-003-resend-1'); }
catch (\InvalidArgumentException $error) { $resendConflict = $error->getMessage() === 'notification_action_idempotency_conflict'; }
check('ORP-NOT-003: same key on another booking conflicts without mutation', $resendConflict && $auditCount('post_intro.payment_link_resend') === 1 && (string) $notificationRow(202, 'post_intro_invitation')->state === 'failed');

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='handed_off',handed_off_at='" . gmdate('Y-m-d H:i:s') . "',updated_at='" . gmdate('Y-m-d H:i:s') . "',last_error_code='handed_off_verified' WHERE id=202");
$recentResendRefused = false;
try { $postIntroAdmin->resendPaymentLink(202, 'orp-not-003-resend-recent'); }
catch (\InvalidArgumentException $error) { $recentResendRefused = str_contains($error->getMessage(), 'less than 24 hours'); }
check('ORP-NOT-003: recent handed_off resend is refused', $recentResendRefused && $auditCount('post_intro.payment_link_resend') === 1 && (string) $notificationRow(202, 'post_intro_invitation')->state === 'handed_off');

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET handed_off_at='2026-01-01 00:00:00',updated_at='2026-01-01 00:00:00' WHERE id=202");
$oldResend = $postIntroAdmin->resendPaymentLink(202, 'orp-not-003-resend-old');
check('ORP-NOT-003: old handed_off resend requeues and audits', ($oldResend['state'] ?? '') === 'queued' && $auditCount('post_intro.payment_link_resend') === 2 && (string) $notificationRow(202, 'post_intro_invitation')->state === 'queued');

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='queued',updated_at='2026-01-01 00:00:00' WHERE id=202");
$alreadyResend = $postIntroAdmin->resendPaymentLink(202, 'orp-not-003-resend-already');
check('ORP-NOT-003: queued resend returns already_queued and records the no-op command', ($alreadyResend['state'] ?? '') === 'already_queued' && $auditCount('post_intro.payment_link_resend') === 3 && (string) $notificationRow(202, 'post_intro_invitation')->state === 'queued');
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed' WHERE id=202");
$alreadyReplay = $postIntroAdmin->resendPaymentLink(202, 'orp-not-003-resend-already');
check('ORP-NOT-003: no-op resend replay stays stable after a later state change', ($alreadyReplay['state'] ?? '') === 'already_queued' && ($alreadyReplay['replayed'] ?? false) === true && (string) ($alreadyReplay['message'] ?? '') === (string) $alreadyResend['message'] && (string) $notificationRow(202, 'post_intro_invitation')->state === 'failed' && $auditCount('post_intro.payment_link_resend') === 3);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='sending',updated_at='2026-01-01 00:00:00' WHERE id=202");
$sendingResend = $postIntroAdmin->resendPaymentLink(202, 'orp-not-003-resend-sending');
check('ORP-NOT-003: sending resend returns already_queued and records the no-op command', ($sendingResend['state'] ?? '') === 'already_queued' && $auditCount('post_intro.payment_link_resend') === 4 && (string) $notificationRow(202, 'post_intro_invitation')->state === 'sending');

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='retryable',updated_at='2026-01-01 00:00:00' WHERE id=202");
$retryableResend = $postIntroAdmin->resendPaymentLink(202, 'orp-not-003-resend-retryable');
check('ORP-NOT-003: retryable resend requeues and audits', ($retryableResend['state'] ?? '') === 'queued' && $auditCount('post_intro.payment_link_resend') === 5 && (string) $notificationRow(202, 'post_intro_invitation')->state === 'queued');

$missingInvitationRefused = false;
try { $postIntroAdmin->resendPaymentLink(203, 'orp-not-003-resend-missing'); }
catch (\InvalidArgumentException $error) { $missingInvitationRefused = str_contains($error->getMessage(), 'No post-intro invitation notification exists'); }
check('ORP-NOT-003: missing invitation is refused without mutation', $missingInvitationRefused && $auditCount('post_intro.payment_link_resend') === 5);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET state='expired' WHERE booking_request_id=201");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00' WHERE id=201");
$eligibilityRefused = false;
try { $postIntroAdmin->resendPaymentLink(201, 'orp-not-003-resend-expired'); }
catch (\InvalidArgumentException $error) { $eligibilityRefused = str_contains($error->getMessage(), 'not in an open decision'); }
check('ORP-NOT-003: expiry eligibility refusal leaves queue unchanged', $eligibilityRefused && $auditCount('post_intro.payment_link_resend') === 5 && (string) $notificationRow(201, 'post_intro_invitation')->state === 'failed');
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET state='checkout_pending' WHERE booking_request_id=201");

$GLOBALS['wpdb']->failNextQueryContains = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
$beginFailed = false;
try { $postIntroAdmin->resendPaymentLink(201, 'orp-not-003-resend-begin-fail'); }
catch (\RuntimeException $error) { $beginFailed = $error->getMessage() === 'post_intro_transaction_start_failed'; }
check('ORP-NOT-003: transaction begin failure fails closed without mutation', $beginFailed && $auditCount('post_intro.payment_link_resend') === 5 && (string) $notificationRow(201, 'post_intro_invitation')->state === 'failed' && (string) $notificationRow(201, 'post_intro_invitation')->updated_at === '2026-01-01 00:00:00');

$GLOBALS['wpdb']->failNextQueryContains = 'COMMIT';
$commitFailed = false;
try { $postIntroAdmin->resendPaymentLink(201, 'orp-not-003-resend-commit-fail'); }
catch (\RuntimeException $error) { $commitFailed = $error->getMessage() === 'post_intro_transaction_commit_failed'; }
check('ORP-NOT-003: commit failure rolls back requeue/audit and does not report queued', $commitFailed && $auditCount('post_intro.payment_link_resend') === 5 && (string) $notificationRow(201, 'post_intro_invitation')->state === 'failed' && (string) $notificationRow(201, 'post_intro_invitation')->updated_at === '2026-01-01 00:00:00');

$GLOBALS['wpdb']->query("CREATE TRIGGER orp_not_003_fail_resend_audit BEFORE INSERT ON wp_dzn_platform_audit_events WHEN NEW.event_type='post_intro.payment_link_resend' BEGIN SELECT RAISE(ABORT,'injected_resend_audit_failure'); END");
$resendAuditFailed = false;
try { $postIntroAdmin->resendPaymentLink(201, 'orp-not-003-resend-audit-fail'); }
catch (\Throwable $error) { $resendAuditFailed = true; }
$GLOBALS['wpdb']->query("DROP TRIGGER orp_not_003_fail_resend_audit");
$resendAfterFailure = $notificationRow(201, 'post_intro_invitation');
check('ORP-NOT-003: audit failure rolls back resend requeue', $resendAuditFailed && is_object($resendAfterFailure) && (string) $resendAfterFailure->state === 'failed' && (string) $resendAfterFailure->updated_at === '2026-01-01 00:00:00' && $auditCount('post_intro.payment_link_resend') === 5);
/* ORP-NOT-004: a failed paid-offer lookup must fail closed in both resend and reminder commands. */
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET offer_id=999999,state='checkout_pending',student_action_at=NULL WHERE booking_request_id=201");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00' WHERE id=201");
$purchaseGuardFailures = 0;
foreach (array('error' => 'failNextQueryContains', 'empty_error' => 'failNextQueryEmptyError') as $faultMode => $property) {
    foreach (array('resend' => 'orp-not-004-resend-read-fail-'.$faultMode, 'reminder' => 'orp-not-004-reminder-read-fail-'.$faultMode) as $command => $key) {
        $GLOBALS['wpdb']->{$property} = 'SELECT * FROM wp_dzn_commercial_purchases';
        $readFailed = false;
        try {
            if ($command === 'resend') $postIntroAdmin->resendPaymentLink(201, $key);
            else $postIntroAdmin->sendReminder(201, $key);
        } catch (\RuntimeException $error) {
            $readFailed = $error->getMessage() === 'post_intro_purchase_lookup_failed';
        }
        $remaining = $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_booking_request_student_notifications WHERE id=201");
        if ($readFailed && is_object($remaining) && (string) $remaining->state === 'failed' && $auditCount('post_intro.payment_link_resend') === 5 && $auditCount('post_intro.payment_reminder') === 0) $purchaseGuardFailures++;
        $GLOBALS['wpdb']->{$property} = null;
    }
}
check('ORP-NOT-004: failed verified-payment lookup fails closed for resend and reminder with and without last_error, without queue or audit mutation', $purchaseGuardFailures === 4);
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET offer_id=NULL WHERE booking_request_id=201");


$resendRetry = $postIntroAdmin->resendPaymentLink(201, 'orp-not-003-resend-audit-fail');
check('ORP-NOT-003: retry after rolled-back audit succeeds once', ($resendRetry['state'] ?? '') === 'queued' && $auditCount('post_intro.payment_link_resend') === 6 && (string) $notificationRow(201, 'post_intro_invitation')->state === 'queued');

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00' WHERE id=202");
$GLOBALS['wpdb']->failNextInsertTable = 'wp_dzn_platform_audit_events';
$GLOBALS['wpdb']->failNextInsertMessage = "Duplicate entry 'x' for key 'idempotency_key'";
$duplicateBranchConflict = false;
try { $postIntroAdmin->resendPaymentLink(202, 'orp-not-003-resend-duplicate-branch'); }
catch (\InvalidArgumentException $error) { $duplicateBranchConflict = $error->getMessage() === 'notification_action_idempotency_conflict'; }
check('ORP-NOT-003: production duplicate-insert branch rolls back requeue without misleading queued state', $duplicateBranchConflict && $auditCount('post_intro.payment_link_resend') === 6 && (string) $notificationRow(202, 'post_intro_invitation')->state === 'failed' && (string) $notificationRow(202, 'post_intro_invitation')->updated_at === '2026-01-01 00:00:00');

$legacyDigest = hash_hmac('sha256', 'post_intro.payment_link_resend:orp-not-003-legacy', wp_salt('dzn_platform_audit'));
$GLOBALS['wpdb']->insert('wp_dzn_platform_audit_events', array(
    'aggregate_type' => 'booking_request', 'aggregate_id' => 201, 'event_type' => 'post_intro.payment_link_resend',
    'actor_type' => 'administrator', 'actor_id' => 1, 'reason_code' => 'staff_delivery_action',
    'safe_detail' => wp_json_encode(array('notification_id' => 201, 'prior_state' => 'failed')),
    'idempotency_key' => $legacyDigest, 'occurred_at' => '2026-01-01 00:00:00',
));
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00' WHERE id=201");
$legacyReplay = $postIntroAdmin->resendPaymentLink(201, 'orp-not-003-legacy');
check('ORP-NOT-003: legacy audit row without result_state replays neutrally without mutation', ($legacyReplay['state'] ?? '') === 'recorded' && ($legacyReplay['legacy'] ?? false) === true && ($legacyReplay['replayed'] ?? false) === true && (int) ($legacyReplay['notification_id'] ?? 0) === 201 && (string) $notificationRow(201, 'post_intro_invitation')->state === 'failed' && $auditCount('post_intro.payment_link_resend') === 7);

// Reminder: insert + audit atomic, same-key replay stable, state/24h/eligibility guards and audit-failure rollback.
$reminder = $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-1');
$reminderRow = $notificationRow(201, 'post_intro_reminder');
check('ORP-NOT-003: reminder insert and audit commit together', ($reminder['state'] ?? '') === 'queued' && is_object($reminderRow) && (string) $reminderRow->state === 'queued' && (int) $reminderRow->id === (int) ($reminder['notification_id'] ?? 0) && $auditCount('post_intro.payment_reminder') === 1);
$reminderUpdatedAt = (string) $reminderRow->updated_at;
$reminderReplay = $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-1');
check('ORP-NOT-003: same-key reminder replay is stable and does not insert/requeue', ($reminderReplay['state'] ?? '') === 'queued' && ($reminderReplay['replayed'] ?? false) === true && (string) ($reminderReplay['message'] ?? '') === (string) $reminder['message'] && (int) ($reminderReplay['notification_id'] ?? 0) === (int) $reminderRow->id && (string) $notificationRow(201, 'post_intro_reminder')->updated_at === $reminderUpdatedAt && $auditCount('post_intro.payment_reminder') === 1);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00' WHERE id=" . (int) $reminderRow->id);
$reminderReplayLater = $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-1');
check('ORP-NOT-003: replay after later state change does not requeue', ($reminderReplayLater['state'] ?? '') === 'queued' && ($reminderReplayLater['replayed'] ?? false) === true && (string) $notificationRow(201, 'post_intro_reminder')->state === 'failed' && $auditCount('post_intro.payment_reminder') === 1);

$expectedReminderAudit = 1;
foreach (array('queued', 'sending', 'retryable') as $existingState) {
    $GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='" . $existingState . "',updated_at='2026-01-01 00:00:00' WHERE id=" . (int) $reminderRow->id);
    $alreadyReminder = $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-' . $existingState);
    $expectedReminderAudit++;
    check('ORP-NOT-003: ' . $existingState . ' reminder returns already_queued and records the no-op command', ($alreadyReminder['state'] ?? '') === 'already_queued' && (string) $notificationRow(201, 'post_intro_reminder')->state === $existingState && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);
}
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00' WHERE id=" . (int) $reminderRow->id);
$reminderNoopReplay = $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-retryable');
check('ORP-NOT-003: no-op reminder replay stays stable after later state change', ($reminderNoopReplay['state'] ?? '') === 'already_queued' && ($reminderNoopReplay['replayed'] ?? false) === true && (string) $notificationRow(201, 'post_intro_reminder')->state === 'failed' && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='cancelled',updated_at='2026-01-01 00:00:00' WHERE id=" . (int) $reminderRow->id);
$cancelledReminderRefused = false;
try { $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-cancelled'); }
catch (\InvalidArgumentException $error) { $cancelledReminderRefused = str_contains($error->getMessage(), 'does not permit a resend'); }
check('ORP-NOT-003: cancelled reminder state is refused without audit', $cancelledReminderRefused && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00' WHERE id=" . (int) $reminderRow->id);
$GLOBALS['wpdb']->query("CREATE TRIGGER orp_not_003_fail_existing_reminder_audit BEFORE INSERT ON wp_dzn_platform_audit_events WHEN NEW.event_type='post_intro.payment_reminder' BEGIN SELECT RAISE(ABORT,'injected_existing_reminder_audit_failure'); END");
$existingReminderAuditFailed = false;
try { $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-existing-fail'); }
catch (\Throwable $error) { $existingReminderAuditFailed = true; }
$GLOBALS['wpdb']->query("DROP TRIGGER orp_not_003_fail_existing_reminder_audit");
check('ORP-NOT-003: audit failure rolls back existing reminder requeue', $existingReminderAuditFailed && (string) $notificationRow(201, 'post_intro_reminder')->state === 'failed' && (string) $notificationRow(201, 'post_intro_reminder')->updated_at === '2026-01-01 00:00:00' && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);
$existingReminderRetry = $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-existing-fail');
$expectedReminderAudit++;
check('ORP-NOT-003: retry after rolled-back existing reminder requeue succeeds once', ($existingReminderRetry['state'] ?? '') === 'queued' && (string) $notificationRow(201, 'post_intro_reminder')->state === 'queued' && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='handed_off',updated_at='2026-01-01 00:00:00',handed_off_at='2026-01-01 00:00:00',last_error_code='handed_off_verified' WHERE id=" . (int) $reminderRow->id);
$reminderHandoff = $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-handoff');
$expectedReminderAudit++;
check('ORP-NOT-003: old handed_off reminder requeues and audits', ($reminderHandoff['state'] ?? '') === 'queued' && (string) $notificationRow(201, 'post_intro_reminder')->state === 'queued' && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='handed_off',updated_at='" . gmdate('Y-m-d H:i:s') . "',last_error_code='handed_off_verified' WHERE id=" . (int) $reminderRow->id);
$recentReminderRefused = false;
try { $postIntroAdmin->sendReminder(201, 'orp-not-003-reminder-recent'); }
catch (\InvalidArgumentException $error) { $recentReminderRefused = str_contains($error->getMessage(), 'last 24 hours'); }
check('ORP-NOT-003: recent reminder policy is refused', $recentReminderRefused && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET student_action_at='" . gmdate('Y-m-d H:i:s') . "' WHERE booking_request_id=202");
$decisionReminderRefused = false;
try { $postIntroAdmin->sendReminder(202, 'orp-not-003-reminder-decision'); }
catch (\InvalidArgumentException $error) { $decisionReminderRefused = str_contains($error->getMessage(), 'already made a decision'); }
check('ORP-NOT-003: Student decision refuses reminder without mutation', $decisionReminderRefused && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit && $notificationRow(202, 'post_intro_reminder') === null);
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET student_action_at=NULL,offer_id=555 WHERE booking_request_id=202");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_commercial_purchases (offer_id) VALUES (555)");
$paymentReminderRefused = false;
try { $postIntroAdmin->sendReminder(202, 'orp-not-003-reminder-payment'); }
catch (\InvalidArgumentException $error) { $paymentReminderRefused = str_contains($error->getMessage(), 'Verified payment already exists'); }
check('ORP-NOT-003: verified payment refuses reminder without mutation', $paymentReminderRefused && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit && $notificationRow(202, 'post_intro_reminder') === null);
$GLOBALS['wpdb']->query("DELETE FROM wp_dzn_commercial_purchases WHERE offer_id=555");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET offer_id=NULL,state='expired' WHERE booking_request_id=202");
$expiredReminderRefused = false;
try { $postIntroAdmin->sendReminder(202, 'orp-not-003-reminder-expired'); }
catch (\InvalidArgumentException $error) { $expiredReminderRefused = str_contains($error->getMessage(), 'not in an open decision'); }
check('ORP-NOT-003: expired preparation refuses reminder without mutation', $expiredReminderRefused && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit && $notificationRow(202, 'post_intro_reminder') === null);
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET state='checkout_pending' WHERE booking_request_id=202");
$missingPreparationRefused = false;
try { $postIntroAdmin->sendReminder(999, 'orp-not-003-reminder-missing-prep'); }
catch (\InvalidArgumentException $error) { $missingPreparationRefused = str_contains($error->getMessage(), 'No post-intro preparation exists'); }
check('ORP-NOT-003: missing preparation refuses reminder without mutation', $missingPreparationRefused && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);

$GLOBALS['wpdb']->query("CREATE TRIGGER orp_not_003_fail_reminder_audit BEFORE INSERT ON wp_dzn_platform_audit_events WHEN NEW.event_type='post_intro.payment_reminder' BEGIN SELECT RAISE(ABORT,'injected_reminder_audit_failure'); END");
$reminderAuditFailed = false;
try { $postIntroAdmin->sendReminder(203, 'orp-not-003-reminder-insert-fail'); }
catch (\Throwable $error) { $reminderAuditFailed = true; }
$GLOBALS['wpdb']->query("DROP TRIGGER orp_not_003_fail_reminder_audit");
check('ORP-NOT-003: audit failure rolls back new reminder insert', $reminderAuditFailed && $notificationRow(203, 'post_intro_reminder') === null && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);
$reminderInsertRetry = $postIntroAdmin->sendReminder(203, 'orp-not-003-reminder-insert-fail');
$expectedReminderAudit++;
check('ORP-NOT-003: retry after rolled-back reminder insert succeeds once', ($reminderInsertRetry['state'] ?? '') === 'queued' && is_object($notificationRow(203, 'post_intro_reminder')) && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);
$insertAudit = $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_platform_audit_events WHERE event_type='post_intro.payment_reminder' ORDER BY id DESC LIMIT 1");
$insertDetail = is_object($insertAudit) ? json_decode((string) $insertAudit->safe_detail, true) : array();
check('ORP-NOT-003: new reminder audit records prior_state=missing', is_array($insertDetail) && ($insertDetail['prior_state'] ?? '') === 'missing' && ($insertDetail['result_state'] ?? '') === 'queued');

$emptyKeyRefused = false;
try { $postIntroAdmin->sendReminder(203, '   '); }
catch (\InvalidArgumentException $error) { $emptyKeyRefused = $error->getMessage() === 'notification_action_idempotency_key_required'; }
check('ORP-NOT-003: blank idempotency key is refused before mutation', $emptyKeyRefused && $auditCount('post_intro.payment_reminder') === $expectedReminderAudit);

/* ORP-NOT-004: production wpdb int-row-count + last_result branch, zero-row success and purchase-present refusal for both commands. */
$GLOBALS['wpdb']->wpdbLastResultMode = true;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET state='checkout_pending',student_action_at=NULL,offer_id=999999 WHERE booking_request_id IN (201,202)");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00',handed_off_at=NULL,last_error_code=NULL WHERE delivery_id=201 AND notification_kind IN ('post_intro_invitation','post_intro_reminder')");
$zeroRowResend = $postIntroAdmin->resendPaymentLink(201, 'orp-not-004-prod-zero-resend');
check('ORP-NOT-004: production last_result branch zero-row lookup permits resend once', ($zeroRowResend['state'] ?? '') === 'queued' && (string) $notificationRow(201, 'post_intro_invitation')->state === 'queued');
$zeroRowReminder = $postIntroAdmin->sendReminder(201, 'orp-not-004-prod-zero-reminder');
check('ORP-NOT-004: production last_result branch zero-row lookup permits reminder once', ($zeroRowReminder['state'] ?? '') === 'queued' && is_object($notificationRow(201, 'post_intro_reminder')) && (string) $notificationRow(201, 'post_intro_reminder')->state === 'queued');
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_commercial_purchases (offer_id) VALUES (999999)");
$resendPurchaseRefused = false;
try { $postIntroAdmin->resendPaymentLink(202, 'orp-not-004-prod-purchase-resend'); }
catch (\InvalidArgumentException $error) { $resendPurchaseRefused = str_contains($error->getMessage(), 'Verified payment already exists'); }
$reminderPurchaseRefused = false;
try { $postIntroAdmin->sendReminder(202, 'orp-not-004-prod-purchase-reminder'); }
catch (\InvalidArgumentException $error) { $reminderPurchaseRefused = str_contains($error->getMessage(), 'Verified payment already exists'); }
check('ORP-NOT-004: production last_result branch purchase-present refuses resend and reminder', $resendPurchaseRefused && $reminderPurchaseRefused);
$GLOBALS['wpdb']->query("DELETE FROM wp_dzn_commercial_purchases WHERE offer_id=999999");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET offer_id=NULL WHERE booking_request_id IN (201,202)");
$GLOBALS['wpdb']->wpdbLastResultMode = false;

/* ORP-NOT-005: ordinary resend/reminder must not clear an unknown/ambiguous hand-off block. */
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET state='checkout_pending',student_action_at=NULL,offer_id=NULL WHERE booking_request_id IN (201,202)");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00',handed_off_at=NULL,last_error_code=NULL WHERE delivery_id=201 AND notification_kind='post_intro_invitation'");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00',handed_off_at=NULL,last_error_code='mobile_provider_outcome_unknown' WHERE delivery_id=202 AND notification_kind='post_intro_invitation'");
$ambResendAuditBefore = $auditCount('post_intro.payment_link_resend');
$ambResendRefused = false;
try { $postIntroAdmin->resendPaymentLink(202, 'orp-not-005-amb-resend'); }
catch (\InvalidArgumentException $error) { $ambResendRefused = $error->getMessage() === 'notification_ambiguity_review_required'; }
check('ORP-NOT-005: resend refuses unknown hand-off invitation without requeue/audit', $ambResendRefused && $auditCount('post_intro.payment_link_resend') === $ambResendAuditBefore && (string) $notificationRow(202, 'post_intro_invitation')->state === 'failed');
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',updated_at='2026-01-01 00:00:00',handed_off_at=NULL,last_error_code='email_outcome_unknown_failed_parameter_validation_114' WHERE delivery_id=201 AND notification_kind='post_intro_reminder'");
$ambReminderAuditBefore = $auditCount('post_intro.payment_reminder');
$ambReminderRefused = false;
try { $postIntroAdmin->sendReminder(201, 'orp-not-005-amb-reminder'); }
catch (\InvalidArgumentException $error) { $ambReminderRefused = $error->getMessage() === 'notification_ambiguity_review_required'; }
check('ORP-NOT-005: reminder refuses unknown hand-off reminder without requeue/audit', $ambReminderRefused && $auditCount('post_intro.payment_reminder') === $ambReminderAuditBefore && (string) $notificationRow(201, 'post_intro_reminder')->state === 'failed');

/* ORP-NOT-005: pre-upgrade queued retries and attempt-finalization failures cannot replay or lose acceptance. */
$GLOBALS['wpdb']->query("UPDATE wp_dzn_teachers SET phone='+989121234567' WHERE id=3");
$lessonFacts = array('teacher_id' => 3, 'teacher' => 'Reza Asadi', 'course' => 'Tar', 'student' => 'Sara', 'when' => '2026-12-21 10:00', 'teacher_portal_url' => home_url('/teacher-portal/'));
$eng = engine();
NotificationRuleCutoverService::set('lesson.cancelled.teacher', true, 1, 'test');
$ridPriorAccepted = $eng->createRule(ruleInput('lesson.cancelled.teacher', array('name' => 'ORP-NOT-005 prior accepted sibling', 'channels' => array('email', 'sms'), 'recipients' => array('teacher'))), 1);
NotificationRuleEventPublisher::dispatch('lesson.cancelled.teacher', 'lesson', 3, $lessonFacts, 'orp_not_005_prior_accepted:1');
$eng->processPendingEvents(200);
$priorAcceptedRows = deliveriesFor('lesson.cancelled.teacher', $ridPriorAccepted);
$priorAcceptedId = count($priorAcceptedRows) === 1 ? (int) $priorAcceptedRows[0]->id : 0;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET state='queued', attempt_count=1, last_error_code='channel_failed', scheduled_for='2000-01-01 00:00:00' WHERE id=" . $priorAcceptedId);
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_rule_attempts (delivery_id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at,created_at,updated_at) VALUES (" . $priorAcceptedId . ",1,'email','acknowledged','acknowledged','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_rule_attempts (delivery_id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at,created_at,updated_at) VALUES (" . $priorAcceptedId . ",1,'sms','failed','send_refused','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
$priorMailBefore = count($GLOBALS['dzn_wp_mail_calls']);
$priorHttpBefore = count($GLOBALS['dzn_http_calls']);
$priorBlocked = $priorAcceptedId > 0 ? $eng->handOffDelivery($priorAcceptedId) : null;
$priorAcceptedRow = $priorAcceptedId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $priorAcceptedId) : null;
$priorAcceptedAttempts = $priorAcceptedId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $priorAcceptedId) : array();
$priorAcceptedLog = $priorAcceptedId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_logs WHERE delivery_id=" . $priorAcceptedId . " AND code='handoff_review_required' ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: pre-upgrade queued retry with accepted email sibling is blocked before transport', $priorBlocked === false && count($GLOBALS['dzn_wp_mail_calls']) === $priorMailBefore && count($GLOBALS['dzn_http_calls']) === $priorHttpBefore && is_object($priorAcceptedRow) && (string) $priorAcceptedRow->state === 'failed' && (string) $priorAcceptedRow->last_error_code === 'handoff_outcome_unknown');
check('ORP-NOT-005: blocked accepted-sibling retry preserves attempts and records review log', count($priorAcceptedAttempts) === 2 && (int) $priorAcceptedRow->attempt_count === 1 && is_object($priorAcceptedLog) && str_contains((string) $priorAcceptedLog->detail, 'prior_channel_acknowledged'));

$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$ridPriorMailFailed = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-005 prior wp_mail_failed', 'channels' => array('email'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 7, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'orp_not_005_prior_mail_failed:1');
$eng->processPendingEvents(200);
$priorMailRows = deliveriesFor('booking.confirmed.student', $ridPriorMailFailed);
$priorMailId = count($priorMailRows) === 1 ? (int) $priorMailRows[0]->id : 0;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET state='queued', attempt_count=1, last_error_code='channel_failed', scheduled_for='2000-01-01 00:00:00' WHERE id=" . $priorMailId);
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_rule_attempts (delivery_id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at,created_at,updated_at) VALUES (" . $priorMailId . ",1,'email','failed','wp_mail_failed','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
$GLOBALS['dzn_wp_mail_calls'] = array();
$priorMailBlocked = $priorMailId > 0 ? $eng->handOffDelivery($priorMailId) : null;
$priorMailRow = $priorMailId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $priorMailId) : null;
$priorMailAttempts = $priorMailId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $priorMailId) : array();
check('ORP-NOT-005: legacy wp_mail_failed queued retry is treated as potentially accepted and blocked', $priorMailBlocked === false && count($GLOBALS['dzn_wp_mail_calls']) === 0 && is_object($priorMailRow) && (string) $priorMailRow->state === 'failed' && (string) $priorMailRow->last_error_code === 'handoff_outcome_unknown' && count($priorMailAttempts) === 1);

$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$ridPriorConfirmed = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-005 confirmed pre-send retry control', 'channels' => array('email'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 7, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'orp_not_005_prior_confirmed:1');
$eng->processPendingEvents(200);
$priorConfirmedRows = deliveriesFor('booking.confirmed.student', $ridPriorConfirmed);
$priorConfirmedId = count($priorConfirmedRows) === 1 ? (int) $priorConfirmedRows[0]->id : 0;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET state='queued', attempt_count=1, last_error_code='channel_failed', scheduled_for='2000-01-01 00:00:00' WHERE id=" . $priorConfirmedId);
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_rule_attempts (delivery_id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at,created_at,updated_at) VALUES (" . $priorConfirmedId . ",1,'email','failed','required_variable_empty:when','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
$GLOBALS['dzn_wp_mail_calls'] = array();
$GLOBALS['dzn_wp_mail_result'] = true;
$priorConfirmedResult = $priorConfirmedId > 0 ? $eng->handOffDelivery($priorConfirmedId) : null;
$priorConfirmedRow = $priorConfirmedId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $priorConfirmedId) : null;
$priorConfirmedAttempts = $priorConfirmedId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $priorConfirmedId . " ORDER BY id") : array();
check('ORP-NOT-005: confirmed pre-send refusal remains a retryable control', $priorConfirmedResult === true && count($GLOBALS['dzn_wp_mail_calls']) === 1 && is_object($priorConfirmedRow) && (string) $priorConfirmedRow->state === 'dispatched' && (int) $priorConfirmedRow->attempt_count === 2 && count($priorConfirmedAttempts) === 2 && (string) $priorConfirmedAttempts[1]->state === 'acknowledged');

$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$ridFinalization = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-005 attempt finalization failure', 'channels' => array('email'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 7, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'orp_not_005_finalization:1');
$eng->processPendingEvents(200);
$finalizationRows = deliveriesFor('booking.confirmed.student', $ridFinalization);
$finalizationId = count($finalizationRows) === 1 ? (int) $finalizationRows[0]->id : 0;
$GLOBALS['dzn_wp_mail_calls'] = array();
$GLOBALS['dzn_wp_mail_result'] = true;
$GLOBALS['wpdb']->failNextAttemptUpdate = true;
$finalizationResult = $finalizationId > 0 ? $eng->handOffDelivery($finalizationId) : null;
$finalizationRow = $finalizationId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $finalizationId) : null;
$finalizationAttempts = $finalizationId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $finalizationId . " ORDER BY id") : array();
$finalizationLogs = $finalizationId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_logs WHERE delivery_id=" . $finalizationId . " ORDER BY id") : array();
$finalizationLogText = implode("\n", array_map(static fn($log): string => (string) $log->code . ':' . (string) $log->detail, $finalizationLogs));
check('ORP-NOT-005: attempt finalization failure keeps the provider send visible and terminal', $finalizationResult === true && count($GLOBALS['dzn_wp_mail_calls']) === 1 && is_object($finalizationRow) && (string) $finalizationRow->state === 'failed' && (string) $finalizationRow->last_error_code === 'attempt_finalization_failed');
check('ORP-NOT-005: finalization failure does not overwrite known acceptance with failed attempt evidence', count($finalizationAttempts) === 1 && (string) $finalizationAttempts[0]->state === 'handed_off' && $finalizationAttempts[0]->outcome_code === null && str_contains($finalizationLogText, 'attempt_finalization_failed:known_outcomes=email:acknowledged'));
$finalizationMailBefore = count($GLOBALS['dzn_wp_mail_calls']);
check('ORP-NOT-005: finalization-failed delivery cannot be replayed', $finalizationId > 0 && $eng->handOffDelivery($finalizationId) === false && count($GLOBALS['dzn_wp_mail_calls']) === $finalizationMailBefore);

/* ORP-NOT-005: attempt-history reads fail closed and legacy send_refused is not proof of non-acceptance. */
$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$ridHistoryFail = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-005 history read failure', 'channels' => array('email'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 7, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'orp_not_005_history_fail:1');
$eng->processPendingEvents(200);
$historyFailRows = deliveriesFor('booking.confirmed.student', $ridHistoryFail);
$historyFailId = count($historyFailRows) === 1 ? (int) $historyFailRows[0]->id : 0;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET state='queued', attempt_count=1, last_error_code='channel_failed', scheduled_for='2000-01-01 00:00:00' WHERE id=" . $historyFailId);
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_rule_attempts (delivery_id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at,created_at,updated_at) VALUES (" . $historyFailId . ",1,'email','failed','refused_required_variable_empty:when','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
$GLOBALS['dzn_wp_mail_calls'] = array();
$GLOBALS['wpdb']->failNextAttemptHistoryRead = true;
$historyFailResult = $historyFailId > 0 ? $eng->handOffDelivery($historyFailId) : null;
$historyFailRow = $historyFailId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $historyFailId) : null;
$historyFailAttempts = $historyFailId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $historyFailId) : array();
check('ORP-NOT-005: attempt-history read failure fails closed before any provider call', $historyFailResult === false && count($GLOBALS['dzn_wp_mail_calls']) === 0 && is_object($historyFailRow) && (string) $historyFailRow->state === 'queued' && count($historyFailAttempts) === 1);

$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$ridEmptyHistory = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-005 empty history', 'channels' => array('email'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 7, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'orp_not_005_empty_history:1');
$eng->processPendingEvents(200);
$emptyHistoryRows = deliveriesFor('booking.confirmed.student', $ridEmptyHistory);
$emptyHistoryId = count($emptyHistoryRows) === 1 ? (int) $emptyHistoryRows[0]->id : 0;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET state='queued', attempt_count=1, last_error_code='channel_failed', scheduled_for='2000-01-01 00:00:00' WHERE id=" . $emptyHistoryId);
$GLOBALS['dzn_wp_mail_calls'] = array();
$emptyHistoryResult = $emptyHistoryId > 0 ? $eng->handOffDelivery($emptyHistoryId) : null;
$emptyHistoryRow = $emptyHistoryId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $emptyHistoryId) : null;
$emptyHistoryAttempts = $emptyHistoryId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $emptyHistoryId) : array();
$emptyHistoryLog = $emptyHistoryId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_logs WHERE delivery_id=" . $emptyHistoryId . " AND code='handoff_review_required' ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: attempted delivery with empty history fails closed for review', $emptyHistoryResult === false && count($GLOBALS['dzn_wp_mail_calls']) === 0 && is_object($emptyHistoryRow) && (string) $emptyHistoryRow->state === 'failed' && (string) $emptyHistoryRow->last_error_code === 'handoff_outcome_unknown' && count($emptyHistoryAttempts) === 0 && is_object($emptyHistoryLog) && str_contains((string) $emptyHistoryLog->detail, 'attempt_history_missing'));

$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$ridIncompleteHistory = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-005 incomplete sequence', 'channels' => array('email'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 7, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'orp_not_005_incomplete_seq:1');
$eng->processPendingEvents(200);
$incompleteSeqRows = deliveriesFor('booking.confirmed.student', $ridIncompleteHistory);
$incompleteSeqId = count($incompleteSeqRows) === 1 ? (int) $incompleteSeqRows[0]->id : 0;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET state='queued', attempt_count=2, last_error_code='channel_failed', scheduled_for='2000-01-01 00:00:00' WHERE id=" . $incompleteSeqId);
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_rule_attempts (delivery_id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at,created_at,updated_at) VALUES (" . $incompleteSeqId . ",1,'email','failed','refused_required_variable_empty:when','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
$GLOBALS['dzn_wp_mail_calls'] = array();
$incompleteSeqResult = $incompleteSeqId > 0 ? $eng->handOffDelivery($incompleteSeqId) : null;
$incompleteSeqRow = $incompleteSeqId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $incompleteSeqId) : null;
$incompleteSeqAttempts = $incompleteSeqId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $incompleteSeqId) : array();
$incompleteSeqLog = $incompleteSeqId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_logs WHERE delivery_id=" . $incompleteSeqId . " AND code='handoff_review_required' ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: attempt history missing a recorded sequence fails closed for review', $incompleteSeqResult === false && count($GLOBALS['dzn_wp_mail_calls']) === 0 && is_object($incompleteSeqRow) && (string) $incompleteSeqRow->state === 'failed' && (string) $incompleteSeqRow->last_error_code === 'handoff_outcome_unknown' && count($incompleteSeqAttempts) === 1 && is_object($incompleteSeqLog) && str_contains((string) $incompleteSeqLog->detail, 'attempt_history_incomplete_or_mismatched'));

$eng = engine();
NotificationRuleCutoverService::set('lesson.cancelled.teacher', true, 1, 'test');
$ridIncompleteChannels = $eng->createRule(ruleInput('lesson.cancelled.teacher', array('name' => 'ORP-NOT-005 incomplete channels', 'channels' => array('email', 'sms'), 'recipients' => array('teacher'))), 1);
NotificationRuleEventPublisher::dispatch('lesson.cancelled.teacher', 'lesson', 3, $lessonFacts, 'orp_not_005_incomplete_chan:1');
$eng->processPendingEvents(200);
$incompleteChanRows = deliveriesFor('lesson.cancelled.teacher', $ridIncompleteChannels);
$incompleteChanId = count($incompleteChanRows) === 1 ? (int) $incompleteChanRows[0]->id : 0;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET state='queued', attempt_count=1, last_error_code='channel_failed', scheduled_for='2000-01-01 00:00:00' WHERE id=" . $incompleteChanId);
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_rule_attempts (delivery_id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at,created_at,updated_at) VALUES (" . $incompleteChanId . ",1,'email','failed','refused_required_variable_empty:when','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
$GLOBALS['dzn_wp_mail_calls'] = array();
$httpBeforeIncompleteChan = count($GLOBALS['dzn_http_calls']);
$incompleteChanResult = $incompleteChanId > 0 ? $eng->handOffDelivery($incompleteChanId) : null;
$incompleteChanRow = $incompleteChanId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $incompleteChanId) : null;
$incompleteChanAttempts = $incompleteChanId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $incompleteChanId) : array();
check('ORP-NOT-005: attempt history missing a frozen channel fails closed for review', $incompleteChanResult === false && count($GLOBALS['dzn_wp_mail_calls']) === 0 && count($GLOBALS['dzn_http_calls']) === $httpBeforeIncompleteChan && is_object($incompleteChanRow) && (string) $incompleteChanRow->state === 'failed' && (string) $incompleteChanRow->last_error_code === 'handoff_outcome_unknown' && count($incompleteChanAttempts) === 1);

$eng = engine();
NotificationRuleCutoverService::set('lesson.cancelled.teacher', true, 1, 'test');
$ridLegacySmsRefused = $eng->createRule(ruleInput('lesson.cancelled.teacher', array('name' => 'ORP-NOT-005 legacy sms send_refused', 'channels' => array('sms'), 'recipients' => array('teacher'))), 1);
NotificationRuleEventPublisher::dispatch('lesson.cancelled.teacher', 'lesson', 3, $lessonFacts, 'orp_not_005_legacy_sms_refused:1');
$eng->processPendingEvents(200);
$legacySmsRows = deliveriesFor('lesson.cancelled.teacher', $ridLegacySmsRefused);
$legacySmsId = count($legacySmsRows) === 1 ? (int) $legacySmsRows[0]->id : 0;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET state='queued', attempt_count=1, last_error_code='channel_failed', scheduled_for='2000-01-01 00:00:00' WHERE id=" . $legacySmsId);
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_rule_attempts (delivery_id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at,created_at,updated_at) VALUES (" . $legacySmsId . ",1,'sms','failed','send_refused','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
$httpBeforeLegacy = count($GLOBALS['dzn_http_calls']);
$legacySmsResult = $legacySmsId > 0 ? $eng->handOffDelivery($legacySmsId) : null;
$legacySmsRow = $legacySmsId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $legacySmsId) : null;
$legacySmsAttempts = $legacySmsId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $legacySmsId) : array();
$legacySmsLog = $legacySmsId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_logs WHERE delivery_id=" . $legacySmsId . " AND code='handoff_review_required' ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: legacy SMS send_refused is unverifiable and blocked from resend', $legacySmsResult === false && count($GLOBALS['dzn_http_calls']) === $httpBeforeLegacy && is_object($legacySmsRow) && (string) $legacySmsRow->state === 'failed' && (string) $legacySmsRow->last_error_code === 'handoff_outcome_unknown' && count($legacySmsAttempts) === 1 && is_object($legacySmsLog) && str_contains((string) $legacySmsLog->detail, 'prior_attempt_not_proven_non_accepted'));

$eng = engine();
NotificationRuleCutoverService::set('lesson.cancelled.teacher', true, 1, 'test');
$ridLegacySmsValidation = $eng->createRule(ruleInput('lesson.cancelled.teacher', array('name' => 'ORP-NOT-005 legacy sms parameter validation', 'channels' => array('sms'), 'recipients' => array('teacher'))), 1);
NotificationRuleEventPublisher::dispatch('lesson.cancelled.teacher', 'lesson', 3, $lessonFacts, 'orp_not_005_legacy_sms_validation:1');
$eng->processPendingEvents(200);
$legacyValidationRows = deliveriesFor('lesson.cancelled.teacher', $ridLegacySmsValidation);
$legacyValidationId = count($legacyValidationRows) === 1 ? (int) $legacyValidationRows[0]->id : 0;
$GLOBALS['wpdb']->query("UPDATE wp_dzn_notification_rule_deliveries SET state='queued', attempt_count=1, last_error_code='requeued_after_sms_114_fix', scheduled_for='2000-01-01 00:00:00' WHERE id=" . $legacyValidationId);
$GLOBALS['wpdb']->query("INSERT INTO wp_dzn_notification_rule_attempts (delivery_id,attempt_sequence,channel,state,outcome_code,attempted_at,finished_at,created_at,updated_at) VALUES (" . $legacyValidationId . ",1,'sms','failed','parameter_validation_114','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00','2026-01-01 00:00:00')");
$httpBeforeLegacyValidation = count($GLOBALS['dzn_http_calls']);
$legacyValidationResult = $legacyValidationId > 0 ? $eng->handOffDelivery($legacyValidationId) : null;
$legacyValidationRow = $legacyValidationId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_deliveries WHERE id=" . $legacyValidationId) : null;
$legacyValidationAttempts = $legacyValidationId > 0 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id=" . $legacyValidationId) : array();
$legacyValidationLog = $legacyValidationId > 0 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_logs WHERE delivery_id=" . $legacyValidationId . " AND code='handoff_review_required' ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: requeued legacy parameter_validation_114 attempt is unverifiable and blocked', $legacyValidationResult === false && count($GLOBALS['dzn_http_calls']) === $httpBeforeLegacyValidation && is_object($legacyValidationRow) && (string) $legacyValidationRow->state === 'failed' && (string) $legacyValidationRow->last_error_code === 'handoff_outcome_unknown' && count($legacyValidationAttempts) === 1 && (string) $legacyValidationAttempts[0]->outcome_code === 'parameter_validation_114' && is_object($legacyValidationLog) && str_contains((string) $legacyValidationLog->detail, 'prior_attempt_not_proven_non_accepted'));

/* ORP-NOT-005: ordinary Post-intro resend/reminder use the shared positive-evidence gate. */
$GLOBALS['wpdb']->query("UPDATE wp_dzn_post_intro_preparations SET state='checkout_pending',student_action_at=NULL,offer_id=NULL WHERE booking_request_id IN (201,202)");
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',attempt_count=1,next_attempt_at=NULL,lease_token_digest=NULL,lease_expires_at=NULL,last_error_code='mobile_no_enabled_mobile_channel',updated_at='2026-01-01 00:00:00' WHERE id=202");
$auditBeforeLegacyResend = $auditCount('post_intro.payment_link_resend');
$legacyResendRefused = false;
try { $postIntroAdmin->resendPaymentLink(202, 'orp-not-005-legacy-resend'); }
catch (\InvalidArgumentException $error) { $legacyResendRefused = $error->getMessage() === 'notification_ambiguity_review_required'; }
$legacyResendRow = $notificationRow(202, 'post_intro_invitation');
check('ORP-NOT-005: Post-intro resend refuses legacy row without proof of non-acceptance', $legacyResendRefused && $auditCount('post_intro.payment_link_resend') === $auditBeforeLegacyResend && is_object($legacyResendRow) && (string) $legacyResendRow->state === 'failed' && (string) $legacyResendRow->last_error_code === 'mobile_no_enabled_mobile_channel' && (int) $legacyResendRow->attempt_count === 1 && (string) $legacyResendRow->updated_at === '2026-01-01 00:00:00');

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',attempt_count=1,last_error_code='mobile_no_enabled_mobile_channel',updated_at='2026-01-01 00:00:00' WHERE id=201");
$auditBeforeLegacyReminder = $auditCount('post_intro.payment_reminder');
$legacyReminderRefused = false;
try { $postIntroAdmin->sendReminder(201, 'orp-not-005-legacy-reminder'); }
catch (\InvalidArgumentException $error) { $legacyReminderRefused = $error->getMessage() === 'notification_ambiguity_review_required'; }
$legacyInvitationRow = $notificationRow(201, 'post_intro_invitation');
check('ORP-NOT-005: Post-intro reminder refuses legacy invitation without proof of non-acceptance', $legacyReminderRefused && $auditCount('post_intro.payment_reminder') === $auditBeforeLegacyReminder && is_object($legacyInvitationRow) && (string) $legacyInvitationRow->state === 'failed' && (string) $legacyInvitationRow->last_error_code === 'mobile_no_enabled_mobile_channel' && (int) $legacyInvitationRow->attempt_count === 1);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',attempt_count=1,last_error_code='refused_mobile_failed_parameter_validation_114',updated_at='2026-01-01 00:00:00' WHERE id=202");
$auditBeforeVerifiedResend = $auditCount('post_intro.payment_link_resend');
$verifiedResend = $postIntroAdmin->resendPaymentLink(202, 'orp-not-005-verified-refusal-resend');
$verifiedResendRow = $notificationRow(202, 'post_intro_invitation');
check('ORP-NOT-005: Post-intro resend positive control accepts proven verified refusal evidence', ($verifiedResend['state'] ?? '') === 'queued' && $auditCount('post_intro.payment_link_resend') === $auditBeforeVerifiedResend + 1 && is_object($verifiedResendRow) && (string) $verifiedResendRow->state === 'queued');

/* ORP-NOT-005: aged legacy handed_off and multi-attempt contact failures require positive proof. */
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='handed_off',attempt_count=3,last_error_code=NULL,handed_off_at='2026-01-01 00:00:00',updated_at='2026-01-01 00:00:00' WHERE id=202");
$auditBeforeLegacyHandoff = $auditCount('post_intro.payment_link_resend');
$legacyHandoffRefused = false;
try { $postIntroAdmin->resendPaymentLink(202, 'orp-not-005-legacy-handoff-resend'); }
catch (\InvalidArgumentException $error) { $legacyHandoffRefused = $error->getMessage() === 'notification_ambiguity_review_required'; }
$legacyHandoffRow = $notificationRow(202, 'post_intro_invitation');
check('ORP-NOT-005: Post-intro resend refuses aged legacy handed_off without positive handoff evidence', $legacyHandoffRefused && $auditCount('post_intro.payment_link_resend') === $auditBeforeLegacyHandoff && is_object($legacyHandoffRow) && (string) $legacyHandoffRow->state === 'handed_off' && $legacyHandoffRow->last_error_code === null && (int) $legacyHandoffRow->attempt_count === 3 && (string) $legacyHandoffRow->updated_at === '2026-01-01 00:00:00');

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='handed_off',attempt_count=2,last_error_code=NULL,handed_off_at='2026-01-01 00:00:00',updated_at='2026-01-01 00:00:00' WHERE id=" . (int) $reminderRow->id);
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',attempt_count=0,last_error_code=NULL,updated_at='2026-01-01 00:00:00' WHERE id=201");
$auditBeforeLegacyHandoffReminder = $auditCount('post_intro.payment_reminder');
$legacyHandoffReminderRefused = false;
try { $postIntroAdmin->sendReminder(201, 'orp-not-005-legacy-handoff-reminder'); }
catch (\InvalidArgumentException $error) { $legacyHandoffReminderRefused = $error->getMessage() === 'notification_ambiguity_review_required'; }
$legacyHandoffReminderRow = $notificationRow(201, 'post_intro_reminder');
check('ORP-NOT-005: Post-intro reminder refuses aged legacy handed_off reminder without positive proof', $legacyHandoffReminderRefused && $auditCount('post_intro.payment_reminder') === $auditBeforeLegacyHandoffReminder && is_object($legacyHandoffReminderRow) && (string) $legacyHandoffReminderRow->state === 'handed_off' && $legacyHandoffReminderRow->last_error_code === null && (int) $legacyHandoffReminderRow->attempt_count === 2);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='handed_off',attempt_count=3,last_error_code='mobile_no_enabled_mobile_channel',handed_off_at='2026-01-01 00:00:00',updated_at='2026-01-01 00:00:00' WHERE id=202");
$auditBeforeLegacyHandoffDiag = $auditCount('post_intro.payment_link_resend');
$legacyHandoffDiagRefused = false;
try { $postIntroAdmin->resendPaymentLink(202, 'orp-not-005-legacy-handoff-diag-resend'); }
catch (\InvalidArgumentException $error) { $legacyHandoffDiagRefused = $error->getMessage() === 'notification_ambiguity_review_required'; }
$legacyHandoffDiagRow = $notificationRow(202, 'post_intro_invitation');
check('ORP-NOT-005: Post-intro resend refuses aged legacy handed_off with generic non-null diagnostic', $legacyHandoffDiagRefused && $auditCount('post_intro.payment_link_resend') === $auditBeforeLegacyHandoffDiag && is_object($legacyHandoffDiagRow) && (string) $legacyHandoffDiagRow->state === 'handed_off' && (string) $legacyHandoffDiagRow->last_error_code === 'mobile_no_enabled_mobile_channel' && (int) $legacyHandoffDiagRow->attempt_count === 3 && (string) $legacyHandoffDiagRow->updated_at === '2026-01-01 00:00:00');

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='handed_off',attempt_count=2,last_error_code='mobile_no_enabled_mobile_channel',handed_off_at='2026-01-01 00:00:00',updated_at='2026-01-01 00:00:00' WHERE id=" . (int) $reminderRow->id);
$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',attempt_count=0,last_error_code=NULL,updated_at='2026-01-01 00:00:00' WHERE id=201");
$auditBeforeLegacyHandoffDiagReminder = $auditCount('post_intro.payment_reminder');
$legacyHandoffDiagReminderRefused = false;
try { $postIntroAdmin->sendReminder(201, 'orp-not-005-legacy-handoff-diag-reminder'); }
catch (\InvalidArgumentException $error) { $legacyHandoffDiagReminderRefused = $error->getMessage() === 'notification_ambiguity_review_required'; }
$legacyHandoffDiagReminderRow = $notificationRow(201, 'post_intro_reminder');
check('ORP-NOT-005: Post-intro reminder refuses aged legacy handed_off reminder with generic non-null diagnostic', $legacyHandoffDiagReminderRefused && $auditCount('post_intro.payment_reminder') === $auditBeforeLegacyHandoffDiagReminder && is_object($legacyHandoffDiagReminderRow) && (string) $legacyHandoffDiagReminderRow->state === 'handed_off' && (string) $legacyHandoffDiagReminderRow->last_error_code === 'mobile_no_enabled_mobile_channel' && (int) $legacyHandoffDiagReminderRow->attempt_count === 2);

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',attempt_count=2,last_error_code='contact_unusable',updated_at='2026-01-01 00:00:00' WHERE id=202");
$auditBeforeLegacyContact = $auditCount('post_intro.payment_link_resend');
$legacyContactRefused = false;
try { $postIntroAdmin->resendPaymentLink(202, 'orp-not-005-legacy-contact-multi'); }
catch (\InvalidArgumentException $error) { $legacyContactRefused = $error->getMessage() === 'notification_ambiguity_review_required'; }
$legacyContactRow = $notificationRow(202, 'post_intro_invitation');
check('ORP-NOT-005: legacy contact_unusable with multiple attempts is not proof of pre-send safety', $legacyContactRefused && $auditCount('post_intro.payment_link_resend') === $auditBeforeLegacyContact && is_object($legacyContactRow) && (string) $legacyContactRow->state === 'failed' && (string) $legacyContactRow->last_error_code === 'contact_unusable' && (int) $legacyContactRow->attempt_count === 2 && (string) $legacyContactRow->updated_at === '2026-01-01 00:00:00');

$GLOBALS['wpdb']->query("UPDATE wp_dzn_booking_request_student_notifications SET state='failed',attempt_count=2,last_error_code='pre_send_retryable_contact_unusable',updated_at='2026-01-01 00:00:00' WHERE id=202");
$auditBeforePreSendContact = $auditCount('post_intro.payment_link_resend');
$preSendContactResend = $postIntroAdmin->resendPaymentLink(202, 'orp-not-005-presend-contact-positive');
$preSendContactRow = $notificationRow(202, 'post_intro_invitation');
check('ORP-NOT-005: explicit pre-send marker remains a positive ordinary resend control', ($preSendContactResend['state'] ?? '') === 'queued' && $auditCount('post_intro.payment_link_resend') === $auditBeforePreSendContact + 1 && is_object($preSendContactRow) && (string) $preSendContactRow->state === 'queued');

/* ORP-NOT-005: conflicting SMS.ir response is ambiguous, terminal and never retried. */
$GLOBALS['wpdb']->query("UPDATE wp_dzn_teachers SET phone='+989121234567' WHERE id=3");
$smsConflictSettings = new \Delnavazan\Platform\Core\Application\IntegrationSettingsService();
$smsConflictSettings->save('sms_ir', array('api_key' => 'test-key', 'sender_id' => '3000', 'template_teacher_class_cancelled_id' => '77'));
$eng = engine();
NotificationRuleCutoverService::set('lesson.cancelled.teacher', true, 1, 'test');
$ridSmsConflict = $eng->createRule(ruleInput('lesson.cancelled.teacher', array('name' => 'ORP-NOT-005 conflicting SMS response', 'channels' => array('sms'), 'recipients' => array('teacher'))), 1);
NotificationRuleEventPublisher::dispatch('lesson.cancelled.teacher', 'lesson', 3, $lessonFacts, 'orp_not_005_sms_conflict:1');
$eng->processPendingEvents(200);
$smsConflictRows = deliveriesFor('lesson.cancelled.teacher', $ridSmsConflict);
$GLOBALS['dzn_http_queue'] = array(array('response' => array('code' => 400), 'body' => '{"status":1}'));
$httpBeforeConflict = count($GLOBALS['dzn_http_calls']);
if (count($smsConflictRows) === 1) $eng->handOffDelivery((int) $smsConflictRows[0]->id);
$smsConflictRow = count($smsConflictRows) === 1 ? deliveriesFor('lesson.cancelled.teacher', $ridSmsConflict)[0] : null;
$smsConflictAttempt = count($smsConflictRows) === 1 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id = " . (int) $smsConflictRows[0]->id . " ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: conflicting non-2xx SMS success body fails closed without retry', is_object($smsConflictRow) && (string) $smsConflictRow->state === 'failed' && (string) $smsConflictRow->last_error_code === 'sms_outcome_unknown' && $smsConflictRow->next_attempt_at === null);
check('ORP-NOT-005: conflicting SMS evidence is preserved as ambiguous diagnostic', is_object($smsConflictAttempt) && (string) $smsConflictAttempt->outcome_code === 'sms_provider_response_conflicting');
$httpAfterConflict = count($GLOBALS['dzn_http_calls']);
check('ORP-NOT-005: conflicting SMS response cannot trigger a second provider call', count($smsConflictRows) === 1 && $eng->handOffDelivery((int) $smsConflictRows[0]->id) === false && count($GLOBALS['dzn_http_calls']) === $httpAfterConflict && $httpAfterConflict === $httpBeforeConflict + 1);
$smsConflictSettings->save('sms_ir', array('api_key' => '', 'sender_id' => '', 'template_teacher_class_cancelled_id' => ''));

/* ORP-NOT-005: missing SMS status and Meta rejection-with-id conflicts stay terminal ambiguous. */
$GLOBALS['wpdb']->query("UPDATE wp_dzn_teachers SET phone='+989121234567' WHERE id=3");
$smsMissingSettings = new \Delnavazan\Platform\Core\Application\IntegrationSettingsService();
$smsMissingSettings->save('sms_ir', array('api_key' => 'test-key', 'sender_id' => '3000', 'template_teacher_class_cancelled_id' => '77'));
$eng = engine();
NotificationRuleCutoverService::set('lesson.cancelled.teacher', true, 1, 'test');
$ridSmsMissing = $eng->createRule(ruleInput('lesson.cancelled.teacher', array('name' => 'ORP-NOT-005 missing SMS status', 'channels' => array('sms'), 'recipients' => array('teacher'))), 1);
NotificationRuleEventPublisher::dispatch('lesson.cancelled.teacher', 'lesson', 3, $lessonFacts, 'orp_not_005_sms_missing_status:1');
$eng->processPendingEvents(200);
$smsMissingRows = deliveriesFor('lesson.cancelled.teacher', $ridSmsMissing);
$GLOBALS['dzn_http_queue'] = array(array('body' => '{"errorCode":114}'));
$httpBeforeMissing = count($GLOBALS['dzn_http_calls']);
if (count($smsMissingRows) === 1) $eng->handOffDelivery((int) $smsMissingRows[0]->id);
$smsMissingRow = count($smsMissingRows) === 1 ? deliveriesFor('lesson.cancelled.teacher', $ridSmsMissing)[0] : null;
$smsMissingAttempt = count($smsMissingRows) === 1 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id = " . (int) $smsMissingRows[0]->id . " ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: missing SMS HTTP status fails closed without retry or verified 114', is_object($smsMissingRow) && (string) $smsMissingRow->state === 'failed' && (string) $smsMissingRow->last_error_code === 'sms_outcome_unknown' && $smsMissingRow->next_attempt_at === null && is_object($smsMissingAttempt) && (string) $smsMissingAttempt->outcome_code === 'sms_provider_status_unconfirmed');
$httpAfterMissing = count($GLOBALS['dzn_http_calls']);
check('ORP-NOT-005: missing SMS status cannot trigger a second provider call', count($smsMissingRows) === 1 && $eng->handOffDelivery((int) $smsMissingRows[0]->id) === false && count($GLOBALS['dzn_http_calls']) === $httpAfterMissing && $httpAfterMissing === $httpBeforeMissing + 1);
$smsMissingSettings->save('sms_ir', array('api_key' => '', 'sender_id' => '', 'template_teacher_class_cancelled_id' => ''));

$metaSettings = new \Delnavazan\Platform\Core\Application\IntegrationSettingsService();
$metaSettings->save('whatsapp', array('app_id' => '123456789', 'business_account_id' => '987654321', 'phone_number_id' => '1421107699354690', 'graph_api_version' => 'v23.0', 'access_token' => 'token', 'app_secret' => 'secret', 'verify_token' => 'verify'));
$metaDefinition = \Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry::definition('booking.confirmed.student');
$GLOBALS['dzn_options'][\Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority::OPTION] = array(
    \Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry::nameForEvent('booking.confirmed.student', 'fa-IR') . '|fa' => array(
        'status' => 'APPROVED', 'parameter_count' => count($metaDefinition['variable_order']), 'category' => $metaDefinition['category'], 'verified_at' => '2026-12-10 00:00:00',
    ),
);
$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$ridMetaConflict = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-005 Meta conflict', 'channels' => array('whatsapp'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 7, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'orp_not_005_meta_conflict:1');
$eng->processPendingEvents(200);
$metaConflictRows = deliveriesFor('booking.confirmed.student', $ridMetaConflict);
$GLOBALS['dzn_http_queue'] = array(array('response' => array('code' => 400), 'body' => '{"messages":[{"id":"wamid.conflict"}]}'));
$httpBeforeMetaConflict = count($GLOBALS['dzn_http_calls']);
if (count($metaConflictRows) === 1) $eng->handOffDelivery((int) $metaConflictRows[0]->id);
$metaConflictRow = count($metaConflictRows) === 1 ? deliveriesFor('booking.confirmed.student', $ridMetaConflict)[0] : null;
$metaConflictAttempt = count($metaConflictRows) === 1 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id = " . (int) $metaConflictRows[0]->id . " ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: Meta rejection with valid message id is conflicting terminal ambiguity', is_object($metaConflictRow) && (string) $metaConflictRow->state === 'failed' && (string) $metaConflictRow->last_error_code === 'whatsapp_outcome_unknown' && $metaConflictRow->next_attempt_at === null && is_object($metaConflictAttempt) && (string) $metaConflictAttempt->outcome_code === 'whatsapp_provider_response_conflicting');
$httpAfterMetaConflict = count($GLOBALS['dzn_http_calls']);
check('ORP-NOT-005: Meta conflict cannot trigger a second provider call', count($metaConflictRows) === 1 && $eng->handOffDelivery((int) $metaConflictRows[0]->id) === false && count($GLOBALS['dzn_http_calls']) === $httpAfterMetaConflict && $httpAfterMetaConflict === $httpBeforeMetaConflict + 1);
unset($GLOBALS['dzn_options'][\Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority::OPTION]);

$engineReflection = new \ReflectionClass(\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleEngine::class);
$engineProbe = $engineReflection->newInstanceWithoutConstructor();
$normaliseProbe = $engineReflection->getMethod('normaliseProviderResult');
$normaliseProbe->setAccessible(true);
$normalised114 = $normaliseProbe->invoke($engineProbe, array('acknowledged' => false, 'permanent_failure' => 'parameter_validation', 'provider_code' => 114, 'reason' => 'provider_parameter_validation'));
check('provider 114 normalises as terminal parameter validation with safe code', ($normalised114['terminal'] ?? false) === true && ($normalised114['provider_code'] ?? 0) === 114 && ($normalised114['reason'] ?? '') === 'parameter_validation');
$normalisedAmbiguous = $normaliseProbe->invoke($engineProbe, array('acknowledged' => false, 'ambiguous' => true, 'reason' => 'provider_status_ambiguous', 'failure' => 'transport'));
check('ORP-NOT-005: provider ambiguity normalises as ambiguous, never retryable', ($normalisedAmbiguous['acknowledged'] ?? true) === false && ($normalisedAmbiguous['ambiguous'] ?? false) === true);
$normalisedUnknown = $normaliseProbe->invoke($engineProbe, array('acknowledged' => false, 'reason' => 'unrecognised'));
check('ORP-NOT-005: an unclassified provider result normalises as ambiguous', ($normalisedUnknown['acknowledged'] ?? true) === false && ($normalisedUnknown['ambiguous'] ?? false) === true);

$eng = engine();
NotificationRuleCutoverService::set('booking.confirmed.student', true, 1, 'test');
$ridEmailUnknown = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-005 email unknown', 'channels' => array('email'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 7, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'orp_not_005_email_unknown:1');
$eng->processPendingEvents(200);
$emailUnknownRows = deliveriesFor('booking.confirmed.student', $ridEmailUnknown);
$GLOBALS['dzn_wp_mail_result'] = false;
$GLOBALS['dzn_wp_mail_calls'] = array();
if (count($emailUnknownRows) === 1) $eng->handOffDelivery((int) $emailUnknownRows[0]->id);
$emailUnknownRow = count($emailUnknownRows) === 1 ? deliveriesFor('booking.confirmed.student', $ridEmailUnknown)[0] : null;
$emailUnknownAttempt = count($emailUnknownRows) === 1 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id = " . (int) $emailUnknownRows[0]->id . " ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: false mail outcome fails closed as email_outcome_unknown', is_object($emailUnknownRow) && (string) $emailUnknownRow->state === 'failed' && (string) $emailUnknownRow->last_error_code === 'email_outcome_unknown' && $emailUnknownRow->next_attempt_at === null);
check('ORP-NOT-005: no scheduling retry for ambiguous email outcome', is_object($emailUnknownAttempt) && (string) $emailUnknownAttempt->outcome_code === 'email_outcome_unknown');
$emailMailBefore = count($GLOBALS['dzn_wp_mail_calls']);
check('ORP-NOT-005: ambiguous email delivery cannot be replayed', count($emailUnknownRows) === 1 && $eng->handOffDelivery((int) $emailUnknownRows[0]->id) === false && count($GLOBALS['dzn_wp_mail_calls']) === $emailMailBefore);
$GLOBALS['dzn_wp_mail_result'] = true;

$ridEmailThrow = $eng->createRule(ruleInput('booking.confirmed.student', array('name' => 'ORP-NOT-005 email throw', 'channels' => array('email'))), 1);
NotificationRuleEventPublisher::dispatch('booking.confirmed.student', 'booking', 7, array('student_id' => 7, 'name' => 'Sara', 'teacher' => 'Reza', 'course' => 'Tar', 'when' => '2026-12-21 10:00', 'portal_url' => home_url('/student-portal/')), 'orp_not_005_email_throw:1');
$eng->processPendingEvents(200);
$emailThrowRows = deliveriesFor('booking.confirmed.student', $ridEmailThrow);
$GLOBALS['dzn_wp_mail_throws'] = true;
$GLOBALS['dzn_wp_mail_calls'] = array();
if (count($emailThrowRows) === 1) $eng->handOffDelivery((int) $emailThrowRows[0]->id);
$emailThrowRow = count($emailThrowRows) === 1 ? deliveriesFor('booking.confirmed.student', $ridEmailThrow)[0] : null;
$emailThrowAttempt = count($emailThrowRows) === 1 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id = " . (int) $emailThrowRows[0]->id . " ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: thrown mail outcome fails closed as email_outcome_unknown', is_object($emailThrowRow) && (string) $emailThrowRow->state === 'failed' && (string) $emailThrowRow->last_error_code === 'email_outcome_unknown' && $emailThrowRow->next_attempt_at === null);
check('ORP-NOT-005: thrown mail attempt preserves safe evidence', is_object($emailThrowAttempt) && (string) $emailThrowAttempt->outcome_code === 'email_outcome_unknown');
$GLOBALS['dzn_wp_mail_throws'] = false;

// Ambiguous SMS and accepted sibling channel outcomes must never replay the whole rule delivery.
$GLOBALS['wpdb']->query("UPDATE wp_dzn_teachers SET phone='+989121234567' WHERE id=3");
$settings = new \Delnavazan\Platform\Core\Application\IntegrationSettingsService();
$settings->save('sms_ir', array('api_key' => 'test-key', 'sender_id' => '3000', 'template_teacher_class_cancelled_id' => '77'));
NotificationRuleCutoverService::set('lesson.cancelled.teacher', true, 1, 'test');
$lessonFacts = array('teacher_id' => 3, 'teacher' => 'Reza Asadi', 'course' => 'Tar', 'student' => 'Sara', 'when' => '2026-12-21 10:00', 'teacher_portal_url' => home_url('/teacher-portal/'));
$ridSmsAmbiguous = $eng->createRule(ruleInput('lesson.cancelled.teacher', array('name' => 'ORP-NOT-005 sms unknown', 'channels' => array('sms'), 'recipients' => array('teacher'))), 1);
NotificationRuleEventPublisher::dispatch('lesson.cancelled.teacher', 'lesson', 3, $lessonFacts, 'orp_not_005_sms_unknown:1');
$eng->processPendingEvents(200);
$smsRows = deliveriesFor('lesson.cancelled.teacher', $ridSmsAmbiguous);
$GLOBALS['dzn_http_queue'] = array(array('response' => array('code' => 503), 'body' => '{}'));
$httpBefore = count($GLOBALS['dzn_http_calls']);
if (count($smsRows) === 1) $eng->handOffDelivery((int) $smsRows[0]->id);
$smsRow = count($smsRows) === 1 ? deliveriesFor('lesson.cancelled.teacher', $ridSmsAmbiguous)[0] : null;
$smsAttempt = count($smsRows) === 1 ? $GLOBALS['wpdb']->get_row("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id = " . (int) $smsRows[0]->id . " ORDER BY id DESC LIMIT 1") : null;
check('ORP-NOT-005: ambiguous SMS provider status fails closed without retry', is_object($smsRow) && (string) $smsRow->state === 'failed' && (string) $smsRow->last_error_code === 'sms_outcome_unknown' && $smsRow->next_attempt_at === null);
check('ORP-NOT-005: ambiguous SMS attempt keeps provider diagnostic evidence', is_object($smsAttempt) && (string) $smsAttempt->outcome_code === 'sms_provider_status_ambiguous');
$httpAfter = count($GLOBALS['dzn_http_calls']);
check('ORP-NOT-005: ambiguous SMS delivery cannot call the provider again', count($smsRows) === 1 && $eng->handOffDelivery((int) $smsRows[0]->id) === false && count($GLOBALS['dzn_http_calls']) === $httpAfter && $httpAfter === $httpBefore + 1);

$settings->save('sms_ir', array('api_key' => '', 'sender_id' => '', 'template_teacher_class_cancelled_id' => ''));
$GLOBALS['dzn_http_queue'] = array();
$ridPartial = $eng->createRule(ruleInput('lesson.cancelled.teacher', array('name' => 'ORP-NOT-005 partial acceptance', 'channels' => array('email', 'website', 'sms'), 'recipients' => array('teacher'))), 1);
$GLOBALS['dzn_wp_mail_result'] = true;
$GLOBALS['dzn_wp_mail_calls'] = array();
NotificationRuleEventPublisher::dispatch('lesson.cancelled.teacher', 'lesson', 3, $lessonFacts, 'orp_not_005_partial:1');
$eng->processPendingEvents(200);
$partialRows = deliveriesFor('lesson.cancelled.teacher', $ridPartial);
if (count($partialRows) === 1) $eng->handOffDelivery((int) $partialRows[0]->id);
$partialRow = count($partialRows) === 1 ? deliveriesFor('lesson.cancelled.teacher', $ridPartial)[0] : null;
$partialAttempts = count($partialRows) === 1 ? $GLOBALS['wpdb']->get_results("SELECT * FROM wp_dzn_notification_rule_attempts WHERE delivery_id = " . (int) $partialRows[0]->id . " ORDER BY id") : array();
$partialStates = array();
foreach ($partialAttempts as $attempt) $partialStates[(string) $attempt->channel] = (string) $attempt->state;
check('ORP-NOT-005: partial accepted multi-channel delivery is terminal and never re-armed', is_object($partialRow) && (string) $partialRow->state === 'failed' && (string) $partialRow->last_error_code === 'channel_partial_acceptance' && $partialRow->next_attempt_at === null);
check('ORP-NOT-005: partial attempt history preserves accepted and refused channels', count($partialAttempts) === 3 && ($partialStates['email'] ?? '') === 'acknowledged' && ($partialStates['website'] ?? '') === 'failed' && ($partialStates['sms'] ?? '') === 'failed');
$partialMailBefore = count($GLOBALS['dzn_wp_mail_calls']);
check('ORP-NOT-005: partial delivery cannot replay accepted email or site channels', count($partialRows) === 1 && $eng->handOffDelivery((int) $partialRows[0]->id) === false && count($GLOBALS['dzn_wp_mail_calls']) === $partialMailBefore);


/* ============================== 6. Verdict ============================== */

fwrite(STDOUT, "checks={$GLOBALS['dzn_checks']} failures=" . count($GLOBALS['dzn_failures']) . "\n");
if ($GLOBALS['dzn_failures'] !== array()) {
    fwrite(STDERR, "FAILED: " . implode(' | ', $GLOBALS['dzn_failures']) . "\n");
    exit(1);
}
fwrite(STDOUT, "notification-rule-engine-unit: OK\n");
exit(0);
