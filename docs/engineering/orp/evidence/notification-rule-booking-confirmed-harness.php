<?php
/**
 * Sanitized isolated harness for the notification rule-engine booking-confirmed bridge.
 *
 * Environment: native PHP 8.3, no WordPress bootstrap, no database, no network, no production data.
 * It registers NotificationRuleBootstrap with stubbed hook APIs, invokes the dzn_booking_confirmed
 * listener with the arguments emitted by BookingCalendarProjectionService::confirm()
 * (delivery id 7, confirmation id 9), and prints the outbox row payload captured by the fake $wpdb.
 * It verifies only the isolated listener/outbox boundary; it does not execute NotificationRuleEngine
 * expansion, recipient lookup, copy rendering or any downstream channel handoff.
 */

error_reporting(E_ALL);
$root = dirname(__DIR__, 4);

$GLOBALS['harness_actions'] = array();
function add_action(string $hook, $callback, int $priority = 10, int $accepted = 1): bool {
    $GLOBALS['harness_actions'][$hook][] = $callback;
    return true;
}
function add_filter(string $hook, $callback, int $priority = 10, int $accepted = 1): bool {
    return true;
}
function wp_salt(string $scheme = 'auth'): string { return 'dzn-harness-salt-' . $scheme; }
function wp_json_encode($value, int $flags = 0): string { return (string) json_encode($value, $flags); }
function home_url(string $path = ''): string { return 'https://academy.test' . $path; }
function add_query_arg($key, $value, string $url = ''): string { return $url; }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $value)); }
function apply_filters(string $hook, $value, ...$args) { return $value; }
function is_wp_error($thing): bool { return false; }
function wp_kses($content, $allowed, $protocols = array()) { return $content; }
function wp_strip_all_tags($value) { return strip_tags((string) $value); }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_url($value) { return (string) $value; }
function get_option($key, $default = false) { return $default; }
function update_option($key, $value, $autoload = null): bool { return true; }
function delete_option($key): bool { return true; }
function get_current_user_id(): int { return 0; }
function current_user_can(...$caps): bool { return false; }
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
function wp_timezone_string(): string { return 'UTC'; }
function get_locale(): string { return 'fa-IR'; }
function wp_date($format, $timestamp = null, $timezone = null) { return gmdate($format, $timestamp ?: time()); }
function wp_strip_all_tags_2($value) { return strip_tags((string) $value); }
function absint($value): int { return abs((int) $value); }
function wp_unslash($value) { return $value; }
function is_admin(): bool { return false; }

class HarnessWpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';
    public array $rows = array();
    public function suppress_errors(bool $suppress = true): bool { return false; }
    public function insert(string $table, array $data) { $this->rows[] = array('table' => $table, 'data' => $data); $this->insert_id = count($this->rows); return 1; }
}
$GLOBALS['wpdb'] = new HarnessWpdb();

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Delnavazan\\Platform\\';
    if (!str_starts_with($class, $prefix)) return;
    $path = $root . '/platform/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) require_once $path;
});

require_once $root . '/platform/src/Integrations/Notifications/Rules/NotificationRuleBootstrap.php';
Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleBootstrap::register();

$callbacks = $GLOBALS['harness_actions']['dzn_booking_confirmed'] ?? array();
if (!is_array($callbacks) || !isset($callbacks[0]) || !is_callable($callbacks[0])) {
    fwrite(STDERR, "FAILED: dzn_booking_confirmed callback not registered\n");
    exit(2);
}
// BookingCalendarProjectionService::confirm() emits (delivery_id, confirmation_id).
$callbacks[0](7, 9);

$row = $GLOBALS['wpdb']->rows[0] ?? null;
if (!is_array($row) || ($row['table'] ?? '') !== 'wp_dzn_notification_rule_events') {
    fwrite(STDERR, "FAILED: outbox row not captured\n");
    exit(2);
}
$payload = json_decode((string) ($row['data']['payload'] ?? ''), true);
echo "EMITTED_ARGS: delivery_id=7 confirmation_id=9\n";
echo 'EVENT_KEY: ' . (string) ($row['data']['event_key'] ?? '') . "\n";
echo 'SUBJECT_KIND: ' . (string) ($row['data']['subject_kind'] ?? '') . "\n";
echo 'SUBJECT_ID: ' . (int) ($row['data']['subject_id'] ?? 0) . "\n";
echo 'FACTS_PAYLOAD: ' . json_encode($payload['facts'] ?? null) . "\n";
