<?php
/**
 * Support View unit: a real, signed-in, read-only session owned by one account.
 *
 * Pure harness: transients, options, cookies, the WordPress session calls, the
 * current user, the capability check, the clock and the database are stubbed, so
 * this proves the lifecycle, the owner claim, the signed switch cookie, the
 * restore, and the target resolution without WordPress or MariaDB.
 */

namespace {
    if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__, 2) . '/');

    $GLOBALS['dzn_now'] = 1_800_000_000;
    $GLOBALS['dzn_user_id'] = 7;
    $GLOBALS['dzn_can_manage'] = true;
    $GLOBALS['dzn_actor_can_manage'] = true;
    $GLOBALS['dzn_actor_id'] = 7;
    $GLOBALS['dzn_transients'] = array();
    $GLOBALS['dzn_transient_expiry'] = array();
    $GLOBALS['dzn_options'] = array();
    $GLOBALS['dzn_auth_cookies'] = array();
    $GLOBALS['dzn_auth_tokens'] = array();
    $GLOBALS['dzn_session_tokens'] = array();
    $GLOBALS['dzn_current_token'] = '';
    $GLOBALS['dzn_cleared_auth'] = 0;
    $GLOBALS['dzn_destroyed_sessions'] = 0;
    $GLOBALS['dzn_cookies'] = array();
    $GLOBALS['dzn_redirect'] = '';
    $GLOBALS['dzn_fail_durable_store'] = false;
    $GLOBALS['dzn_fail_target_marker'] = false;
    $GLOBALS['dzn_fail_audit_insert'] = false;
    $GLOBALS['dzn_fail_switch_store'] = false;
    $GLOBALS['dzn_fail_destroy_session'] = false;
    $GLOBALS['dzn_wp_die_args'] = array();
    if (!defined('AUTH_COOKIE')) define('AUTH_COOKIE', 'wordpress_auth_cookie');
    if (!defined('LOGGED_IN_COOKIE')) define('LOGGED_IN_COOKIE', 'wordpress_logged_in_cookie');

    function get_current_user_id() { return (int) $GLOBALS['dzn_user_id']; }
    function wp_set_current_user($userId) { $GLOBALS['dzn_user_id'] = (int) $userId; return true; }
    function wp_set_auth_cookie($userId, $remember = false, $secure = false, $token = '') {
        $userId = (int) $userId;
        $token = is_string($token) ? $token : '';
        $GLOBALS['dzn_auth_cookies'][] = $userId;
        $GLOBALS['dzn_auth_tokens'][] = $token;
        if ($userId > 0 && $token !== '') $GLOBALS['dzn_current_token'] = $token;
        if ($userId === 0) $GLOBALS['dzn_current_token'] = '';
    }
    function wp_clear_auth_cookie() { $GLOBALS['dzn_cleared_auth']++; $GLOBALS['dzn_current_token'] = ''; }
    function wp_get_session_token() { return (string) $GLOBALS['dzn_current_token']; }
    function wp_parse_auth_cookie($cookie = '', $scheme = '') {
        $cookie = trim((string) $cookie);
        if ($cookie === '') return false;
        $parts = explode('|', $cookie);
        if (count($parts) < 2 || $parts[0] === '') return false;
        return array('token' => $parts[0], 'scheme' => (string) $scheme);
    }
    function wp_destroy_current_session() { $GLOBALS['dzn_destroyed_sessions']++; }
    function current_user_can($capability) { return $capability === 'manage_options' ? (bool) $GLOBALS['dzn_can_manage'] : false; }
    function user_can($user, $capability) {
        $id = is_object($user) ? (int) ($user->ID ?? 0) : (int) $user;
        return $capability === 'manage_options' && $id === (int) $GLOBALS['dzn_actor_id'] && (bool) $GLOBALS['dzn_actor_can_manage'];
    }
    function wp_login_url() { return 'https://example.test/wp-login.php'; }
    function check_admin_referer($action = -1, $query_arg = '_wpnonce') { return true; }
    function wp_validate_redirect($url, $default = '') { return (string) $url; }
    function add_query_arg($args = array(), $url = '') { return (string) $url; }
    function absint($value) { return abs((int) $value); }
    function current_time($type, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
    function sanitize_key($key) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $key)); }
    function set_transient($key, $value, $expiration = 0) {
        if (!empty($GLOBALS['dzn_fail_target_marker']) && str_starts_with((string) $key, 'dzn_support_target_')) return false;
        if (!empty($GLOBALS['dzn_fail_switch_store']) && str_starts_with((string) $key, 'dzn_support_switch_')) return false;
        $GLOBALS['dzn_transients'][$key] = $value;
        if ((int) $expiration > 0) $GLOBALS['dzn_transient_expiry'][$key] = (int) $GLOBALS['dzn_now'] + (int) $expiration;
        else unset($GLOBALS['dzn_transient_expiry'][$key]);
        return true;
    }
    function get_transient($key) {
        if (!isset($GLOBALS['dzn_transients'][$key])) return false;
        if (isset($GLOBALS['dzn_transient_expiry'][$key]) && $GLOBALS['dzn_transient_expiry'][$key] <= (int) $GLOBALS['dzn_now']) {
            unset($GLOBALS['dzn_transients'][$key], $GLOBALS['dzn_transient_expiry'][$key]);
            return false;
        }
        return $GLOBALS['dzn_transients'][$key];
    }
    function delete_transient($key) { unset($GLOBALS['dzn_transients'][$key], $GLOBALS['dzn_transient_expiry'][$key]); return true; }
    function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
    function get_option($name, $default = false) { return $GLOBALS['dzn_options'][$name] ?? $default; }
    function update_option($name, $value, $autoload = true) { if (!empty($GLOBALS['dzn_fail_durable_store']) && str_starts_with((string) $name, 'dzn_support_view_durable_target_')) return false; $GLOBALS['dzn_options'][$name] = $value; return true; }
    function delete_option($name) { unset($GLOBALS['dzn_options'][$name]); return true; }
    function wp_salt($scheme = 'auth') { return 'unit-test-salt'; }
    function is_ssl() { return false; }
    function wp_unslash($value) { return $value; }
    function home_url($path = '') { return 'https://example.test' . $path; }
    function admin_url($path = '') { return 'https://example.test/wp-admin/' . ltrim((string) $path, '/'); }
    function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function esc_url($value) { return (string) $value; }
    function wp_nonce_field($action = '', $name = '_wpnonce', $referer = true, $display = true) { return ''; }
    function status_header($code) { $GLOBALS['dzn_status_header'] = (int) $code; }
    function nocache_headers() {}
    function wp_safe_redirect($url) { $GLOBALS['dzn_redirect'] = (string) $url; throw new RuntimeException('wp_safe_redirect'); }
    function wp_die($message = '', $title = '', $args = array()) { $GLOBALS['dzn_wp_die_args'] = array_merge(is_array($args) ? $args : array(), array('message' => (string) $message)); throw new RuntimeException('wp_die'); }

    /** Minimal server-side WP session store used to prove token creation/verification/revocation. */
    final class WP_Session_Tokens {
        private static array $instances = array();
        private int $userId;
        private function __construct(int $userId) { $this->userId = $userId; }
        public static function get_instance($userId) {
            $userId = (int) $userId;
            if (!isset(self::$instances[$userId])) self::$instances[$userId] = new self($userId);
            return self::$instances[$userId];
        }
        public function create($expiration) {
            $token = bin2hex(random_bytes(24));
            $GLOBALS['dzn_session_tokens'][$this->userId][$token] = (int) $expiration;
            return $token;
        }
        public function verify($token) {
            $token = (string) $token;
            if ($token === '' || !isset($GLOBALS['dzn_session_tokens'][$this->userId][$token])) return false;
            return (int) $GLOBALS['dzn_session_tokens'][$this->userId][$token] > (int) $GLOBALS['dzn_now'];
        }
        public function destroy($token) {
            if (!empty($GLOBALS['dzn_fail_destroy_session'])) throw new RuntimeException('session_store_unavailable');
            unset($GLOBALS['dzn_session_tokens'][$this->userId][(string) $token]);
        }
    }

    final class FakeSupportViewWpdb {
        public string $prefix = 'wp_';
        public string $options = 'wp_options';
        public array $rows = array();
        public array $results = array();
        public array $cols = array();
        public array $vars = array();
        public array $inserts = array();
        public array $lastArgs = array();

        public function prepare($sql, ...$args) { $this->lastArgs = $args; return $sql; }
        public function get_row($sql) {
            foreach ($this->rows as $needle => $row) if (str_contains($sql, $needle)) return (object) $row;
            return null;
        }
        public function get_results($sql) {
            foreach ($this->results as $needle => $rows) if (str_contains($sql, $needle)) return array_map(static fn(array $row) => (object) $row, $rows);
            return array();
        }
        public function get_col($sql) {
            foreach ($this->cols as $needle => $values) if (str_contains($sql, $needle)) return $values;
            return array();
        }
        public function get_var($sql) {
            if (str_contains($sql, 'dzn_platform_audit_events WHERE idempotency_key')) {
                $key = (string) ($this->lastArgs[0] ?? '');
                foreach ($this->inserts as $row) if (($row['data']['idempotency_key'] ?? '') === $key) return 1;
                return null;
            }
            foreach ($this->vars as $needle => $value) if (str_contains($sql, $needle)) return $value;
            return null;
        }
        public function insert($table, $data) { if (!empty($GLOBALS['dzn_fail_audit_insert']) && in_array((string) ($data['event_type'] ?? ''), array('support_view.write','support_view.full_access','support_view.read_only'), true)) return false; $this->inserts[] = array('table' => $table, 'data' => $data); return 1; }
    }

    $GLOBALS['wpdb'] = new FakeSupportViewWpdb();
    require_once dirname(__DIR__) . '/src/Admin/Controller/SupportViewController.php';
    require_once dirname(__DIR__) . '/src/Portals/SupportViewRequestGuard.php';
}

namespace Delnavazan\Platform\Portals {
    function time() { return (int) $GLOBALS['dzn_now']; }
    // The service calls setcookie() unqualified, so this namespaced stub wins
    // over the built-in without redeclaring it.
    function setcookie($name, $value, $options = array()) { $GLOBALS['dzn_cookies'][] = array('name' => $name, 'value' => $value); return true; }

    require_once dirname(__DIR__) . '/src/Portals/PortalRule.php';
    require_once dirname(__DIR__) . '/src/Portals/SupportViewSessionService.php';
    require_once dirname(__DIR__) . '/src/Portals/PortalPrincipalResolver.php';
    require_once dirname(__DIR__) . '/src/Portals/SupportViewPrincipalResolver.php';

    use FakeSupportViewWpdb;

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new \RuntimeException($message); };
    $throws = static function (callable $run, string $code) use ($assert): void {
        try { $run(); } catch (\InvalidArgumentException $e) { $assert($e->getMessage() === $code, 'Expected ' . $code . ', got ' . $e->getMessage()); return; }
        throw new \RuntimeException('Expected the refusal ' . $code . ' but nothing was thrown');
    };
    $reset = static function (): void {
        $GLOBALS['dzn_now'] = 1_800_000_000;
        $GLOBALS['dzn_user_id'] = 7;
        $GLOBALS['dzn_can_manage'] = true;
        $GLOBALS['dzn_actor_can_manage'] = true;
        $GLOBALS['dzn_actor_id'] = 7;
        $GLOBALS['dzn_transients'] = array();
        $GLOBALS['dzn_transient_expiry'] = array();
        $GLOBALS['dzn_options'] = array();
        $GLOBALS['dzn_auth_cookies'] = array();
        $GLOBALS['dzn_auth_tokens'] = array();
        $GLOBALS['dzn_session_tokens'] = array(7 => array('actor-session-7' => 1_800_000_000 + 7200));
        $GLOBALS['dzn_current_token'] = 'actor-session-7';
        $GLOBALS['dzn_cleared_auth'] = 0;
        $GLOBALS['dzn_destroyed_sessions'] = 0;
        $GLOBALS['dzn_cookies'] = array();
        $GLOBALS['dzn_redirect'] = '';
        $GLOBALS['dzn_fail_durable_store'] = false;
        $GLOBALS['dzn_fail_target_marker'] = false;
        $GLOBALS['dzn_fail_audit_insert'] = false;
        $GLOBALS['dzn_fail_switch_store'] = false;
        $GLOBALS['dzn_fail_destroy_session'] = false;
        $GLOBALS['dzn_wp_die_args'] = array();
        $_COOKIE = array();
        $_POST = array();
        $_REQUEST = array();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        $db = new FakeSupportViewWpdb();
        $db->rows['FROM wp_dzn_students WHERE id=%d'] = array('id' => 42, 'display_name' => 'Sara Example', 'uid' => 'DZN-STU-42', 'reference_code' => 'STU-42');
        $db->rows['FROM wp_dzn_students WHERE id='] = array('uid' => 'DZN-STU-42', 'reference_code' => 'STU-42');
        $db->cols['FROM wp_dzn_student_principal_links WHERE student_id=%d'] = array(42);
        $db->results['FROM wp_dzn_student_principal_links WHERE wordpress_user_id=%d'] = array(array('id' => 55));
        $db->vars['SELECT linked_at FROM wp_dzn_student_principal_links'] = '2026-01-01 00:00:00';
        $GLOBALS['wpdb'] = $db;
    };

    /* Starting claims the owner, signs this browser in as the target and stays bounded. */
    $reset();
    $context = SupportViewSessionService::start('student', 42, 'https://example.test/wp-admin/admin.php?page=dzn-student');
    $assert($context['actor_id'] === 7, 'The session must keep the acting administrator as the operator');
    $assert($context['target_user_id'] === 42, 'The session must bind the target WordPress user');
    $assert($context['principal_id'] === 42 && $context['kind'] === 'student', 'The session must bind the canonical principal');
    $assert($context['display_name'] === 'Sara Example', 'The session must keep the target display name');
    $assert(str_starts_with($context['reference'], 'DZNSUP-'), 'The session must carry an audit reference');
    $assert($context['expires_at'] - $context['started_at'] === SupportViewSessionService::TTL_SECONDS, 'The TTL must be 30 minutes');
    $assert(strlen((string) $context['token']) === 64, 'The switch record must be keyed by a random token');
    $storedContext = $GLOBALS['dzn_transients']['dzn_support_switch_' . $context['token']] ?? array();
    $assert(is_array($storedContext), 'The session must be stored server-side under its token');
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $assert($targetToken !== '' && $targetToken !== 'actor-session-7', 'Starting must create a fresh target session token');
    $assert(isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'The target session token must be stored server-side');
    $assert($GLOBALS['dzn_session_tokens'][42][$targetToken] === $context['expires_at'] + 300, 'The target session token expiry must align exactly with the switch cookie grace boundary');
    $rawCookie = (string) ($_COOKIE['dzn_support_view_session'] ?? '');
    $cookieParts = explode('.', $rawCookie);
    $assert((int) ($cookieParts[2] ?? 0) === $context['expires_at'] + 300, 'The signed switch cookie expiry must align exactly with the target session token');
    $assert(($storedContext['actor_session_token'] ?? '') === 'actor-session-7', 'The server-side context must record the operator session token');
    $assert(!array_key_exists('actor_session_token', $context), 'The public start result must not expose the raw operator session token');
    $assert(!array_key_exists('actor_session_token', SupportViewSessionService::context()), 'The public live context must not expose the raw operator session token');
    $assert(($context['target_session_hash'] ?? '') === hash('sha256', $targetToken), 'The context must bind the exact target session token');
    $marker = $GLOBALS['dzn_transients']['dzn_support_target_' . hash('sha256', $targetToken)] ?? null;
    $assert(is_array($marker) && ($marker['target_session_token'] ?? '') === $targetToken, 'The server-side target marker must hold the token needed for server-side revocation');
    $assert(($GLOBALS['dzn_auth_cookies'] ?? array()) === array(42), 'Starting must sign the browser in as the target person');
    $assert(get_current_user_id() === 42, 'The switched request must resolve the target person');
    $assert((int) get_option(SupportViewSessionService::OWNER_OPTION) === 7, 'The first administrator must claim the feature');
    $assert(SupportViewSessionService::context()['reference'] === $context['reference'], 'The live context must round-trip through the signed cookie');
    $assert(SupportViewSessionService::remainingSeconds($context) === 1800, 'Remaining time must start at the full TTL');
    $started = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.started'));
    $assert(count($started) === 1, 'Starting must write one durable audit event');
    $assert($started[0]['table'] === 'wp_dzn_platform_audit_events', 'The audit must use the shared durable table');
    $assert($started[0]['data']['aggregate_type'] === 'support_view' && $started[0]['data']['actor_id'] === 7, 'The audit must name the aggregate and the operator');
    $assert($started[0]['data']['reason_code'] === 'administrator_support_view', 'The audit must carry the reason code');

    /* The support resolver still names the target's real principal for every read port. */
    $principal = SupportViewSessionService::resolver($context)->resolve('student');
    $assert($principal === array('kind' => 'student', 'id' => 42, 'uid' => 'DZN-STU-42', 'display_reference' => 'STU-42', 'linked_at' => '2026-01-01 00:00:00'), 'The support resolver must return the target principal');
    $assert(SupportViewSessionService::resolver($context)->wordpressUserId() === 42, 'The support resolver must report the target user id');
    $throws(static fn() => SupportViewSessionService::resolver($context)->resolve('teacher'), 'portal_principal_kind_not_permitted');

    /* No identity guard is left on the ordinary resolver: a real session reads natively. */
    try {
        (new PortalPrincipalResolver())->resolve('student');
        $assert(true, 'The ordinary resolver must run normally inside the switched session');
    } catch (\InvalidArgumentException $e) {
        $assert($e->getMessage() !== 'portal_support_view_active', 'The old support-view guard must be gone');
        $assert(true, 'Any other refusal comes from the stub data, not the support view');
    }

    /* A view starts read-only and only an explicit owner action lifts it. */
    $assert(SupportViewSessionService::mode($context) === SupportViewSessionService::MODE_READ_ONLY, 'A view must start read-only');
    $assert(SupportViewSessionService::isFull($context) === false, 'A fresh view must not allow writes');
    $full = SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL);
    $assert(is_array($full) && $full['mode'] === SupportViewSessionService::MODE_FULL, 'The owner must be able to lift read-only');
    $assert(SupportViewSessionService::context()['mode'] === SupportViewSessionService::MODE_FULL, 'The lifted mode must survive in the server-side record');
    $assert(SupportViewSessionService::isFull(SupportViewSessionService::context()), 'The live context must report full access');
    $assert(SupportViewSessionService::setMode('nonsense')['mode'] === SupportViewSessionService::MODE_READ_ONLY, 'An unknown mode must fall back to read-only');
    $lifted = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.full_access'));
    $assert(count($lifted) === 1, 'Lifting read-only must be audited');
    SupportViewSessionService::recordWrite('action:checkout');
    SupportViewSessionService::recordWrite('action:checkout');
    $writes = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.write'));
    $assert(count($writes) === 2, 'Every allowed write must be audited, even a repeated one');

    /* Ending restores the operator, destroys the view's session token and audits it. */
    SupportViewSessionService::end();
    $assert(SupportViewSessionService::context() === null, 'An ended session must not survive');
    $assert(!isset($GLOBALS['dzn_transients']['dzn_support_switch_' . $context['token']]), 'Ending must delete the server-side record');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Ending must destroy the target session token server-side');
    $assert(!isset($GLOBALS['dzn_transients']['dzn_support_target_' . hash('sha256', $targetToken)]), 'Ending must delete the target session marker');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42, 7), 'Ending must sign the operator back in');
    $assert(($GLOBALS['dzn_auth_tokens'][1] ?? '') === 'actor-session-7', 'Ending must restore the operator on the verified original session token');
    $assert($GLOBALS['dzn_cleared_auth'] >= 1, 'Ending must clear the target auth cookies');
    $assert($GLOBALS['dzn_destroyed_sessions'] === 1, 'Ending must destroy only the view’s own session token');
    $assert(get_current_user_id() === 7, 'The operator must be current again after Exit');
    $ended = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.ended'));
    $assert(count($ended) === 1, 'Ending must write one audit event');

    /* Expiry: no context, the browser is signed back in as the operator when server evidence still verifies. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_user_id'] = 42;
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $assert(SupportViewSessionService::context() === null, 'An expired session must not resolve');
    $assert(SupportViewSessionService::hasSwitchCookie(), 'The signed switch cookie must still be present after expiry');
    $assert(SupportViewSessionService::recover(), 'Recovery with valid server evidence must restore the operator');
    $assert(get_current_user_id() === 7, 'Recovery must restore the operator');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Recovery must destroy the target session token');
    $assert(($GLOBALS['dzn_auth_tokens'][1] ?? '') === 'actor-session-7', 'Recovery must restore the original verified operator session token');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Recovery must clear the stale cookie');
    $expired = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.expired'));
    $assert(count($expired) === 1, 'Expiry must write one audit event');

    /* Signed cookie expiry is enforced server-side even if stored context/marker appear live. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $switchKey = 'dzn_support_switch_' . $context['token'];
    $markerKey = 'dzn_support_target_' . hash('sha256', $targetToken);
    $stored = $GLOBALS['dzn_transients'][$switchKey];
    $stored['expires_at'] = $GLOBALS['dzn_now'] + 99999;
    $GLOBALS['dzn_transients'][$switchKey] = $stored;
    $GLOBALS['dzn_transient_expiry'][$switchKey] = $GLOBALS['dzn_now'] + 99999;
    $GLOBALS['dzn_transient_expiry'][$markerKey] = $GLOBALS['dzn_now'] + 99999;
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 301;
    $assert(SupportViewSessionService::context() === null, 'A switch cookie past its signed server expiry must not resolve even if context expiry is later');
    $assert(SupportViewSessionService::recover() === false, 'An expired signed switch cookie must not restore admin even when context and target marker are still live');
    $assert(get_current_user_id() === 0, 'Expired cookie recovery refusal must clear the target user');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'Expired cookie recovery refusal must not sign the operator in');
    $assert($GLOBALS['dzn_cleared_auth'] >= 1, 'Expired cookie recovery refusal must clear target auth cookies');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Expired cookie recovery refusal must destroy the bound target token');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Expired cookie recovery refusal must clear the switch cookie');
    $assert(!SupportViewSessionService::hasTargetSessionMarker(), 'Expired cookie recovery refusal must delete the target marker');

    /* Past grace with expired transients: cookie-only cleanup is audited and cannot restore admin. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 301;
    $GLOBALS['dzn_current_token'] = '';
    $GLOBALS['dzn_user_id'] = 0;
    $assert(SupportViewSessionService::context() === null, 'A view past its grace window must not resolve');
    $assert(SupportViewSessionService::hasSwitchCookie(), 'The expired signed cookie is still recognised for cleanup');
    $assert(SupportViewSessionService::recover() === false, 'An expired signed switch cookie must not restore the operator');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'An expired cookie refusal must not sign the operator back in');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Recovery must clear the expired switch cookie');
    $assert(!SupportViewSessionService::hasTargetSessionMarker(), 'Recovery must remove an expired target session marker');
    $assert(!isset($GLOBALS['dzn_transients'][$switchKey = 'dzn_support_switch_' . $context['token']]), 'Expired context transient must be removed');
    $assert(!\WP_Session_Tokens::get_instance(42)->verify($targetToken), 'The aligned target session token must be expired past grace');
    $expired = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.expired'));
    $assert(count($expired) === 1, 'Cookie-only expiry cleanup must still write one expired audit event');

    /* Signed switch cookie without the bound target session: never restore admin (ORP-SEC-002 P1). */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_current_token'] = '';
    $GLOBALS['dzn_user_id'] = 0;
    $assert(SupportViewSessionService::context() === null, 'A switch cookie without the bound target session must not resolve');
    $assert(SupportViewSessionService::recover() === false, 'A signed switch cookie without the bound target session must not restore the operator');
    $assert(get_current_user_id() === 0, 'Cookie-only recovery refusal must leave no authenticated user');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'Cookie-only recovery refusal must not sign the operator in');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Cookie-only recovery refusal must revoke the bound target token server-side');
    $assert(!SupportViewSessionService::hasTargetSessionMarker(), 'Cookie-only recovery refusal must delete the target marker');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Cookie-only recovery refusal must clear the switch cookie');
    $expired = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.expired'));
    $assert(count($expired) === 1, 'Cookie-only recovery refusal must write one expired audit event');

    /* Unrelated logged-in user carrying a stale switch cookie is preserved and not used for admin restore. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_session_tokens'][99]['other-user-99'] = $GLOBALS['dzn_now'] + 7200;
    $GLOBALS['dzn_current_token'] = 'other-user-99';
    $GLOBALS['dzn_user_id'] = 99;
    $assert(SupportViewSessionService::recover() === false, 'A stale switch cookie must not restore admin on an unrelated user request');
    $assert(get_current_user_id() === 99, 'An unrelated logged-in user must remain current');
    $assert(isset($GLOBALS['dzn_session_tokens'][99]['other-user-99']), 'An unrelated user session token must remain intact');
    $assert($GLOBALS['dzn_current_token'] === 'other-user-99', 'An unrelated user auth token must remain current');
    $assert($GLOBALS['dzn_cleared_auth'] === 0, 'An unrelated user auth cookies must not be cleared');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'An unrelated user request must not receive an operator auth cookie');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'The bound target session token must still be destroyed server-side');
    $assert(!SupportViewSessionService::hasTargetSessionMarker(), 'The bound target marker must be deleted');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'The stale switch cookie must be cleared');

    /* Missing server-side context: a signed cookie alone never restores admin. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    unset($GLOBALS['dzn_transients']['dzn_support_switch_' . $context['token']]);
    $assert(SupportViewSessionService::context() === null, 'Missing server-side context must not resolve');
    $assert(SupportViewSessionService::recover() === false, 'A signed cookie alone must not restore the operator without server-side context');
    $assert(get_current_user_id() === 0, 'Missing context must clear target authentication');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'Missing context must not sign the operator in');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Missing context must destroy the target session token');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Missing context recovery must clear the switch cookie');
    $expired = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.expired'));
    $assert(count($expired) === 1, 'Missing-context cleanup must write one expired audit event from the target marker');

    /* True pre-deploy legacy context (no session evidence, no target hash, no marker) cleans up the target session. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $switchKey = 'dzn_support_switch_' . $context['token'];
    $markerKey = 'dzn_support_target_' . hash('sha256', $targetToken);
    $stored = $GLOBALS['dzn_transients'][$switchKey];
    unset($stored['actor_session_token'], $stored['target_session_hash']);
    $GLOBALS['dzn_transients'][$switchKey] = $stored;
    delete_transient($markerKey);
    delete_option('dzn_support_view_durable_target_' . hash('sha256', $targetToken));
    $assert(SupportViewSessionService::context() === null, 'A legacy context without session evidence/binding/marker must not resolve');
    $assert(!SupportViewSessionService::hasTargetSessionMarker(), 'The genuine legacy fixture must have no target marker');
    $assert(SupportViewSessionService::recover() === false, 'A legacy context must not restore admin');
    $assert(get_current_user_id() === 0, 'Legacy context cleanup must clear target authentication');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'Legacy context must not sign the operator in');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Legacy context cleanup must destroy the current legacy target session token');
    $assert($GLOBALS['dzn_cleared_auth'] >= 1, 'Legacy context cleanup must clear target auth cookies');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Legacy context cleanup must clear the switch cookie');
    $expired = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.expired'));
    $assert(count($expired) === 1, 'Legacy context cleanup must write one expired audit event');

    /* Markerless legacy context on an unrelated logged-in user preserves that user's auth. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $switchKey = 'dzn_support_switch_' . $context['token'];
    $stored = $GLOBALS['dzn_transients'][$switchKey];
    unset($stored['actor_session_token'], $stored['target_session_hash']);
    $GLOBALS['dzn_transients'][$switchKey] = $stored;
    delete_transient('dzn_support_target_' . hash('sha256', $targetToken));
    delete_option('dzn_support_view_durable_target_' . hash('sha256', $targetToken));
    $GLOBALS['dzn_session_tokens'][99]['other-user-99'] = $GLOBALS['dzn_now'] + 7200;
    $GLOBALS['dzn_current_token'] = 'other-user-99';
    $GLOBALS['dzn_user_id'] = 99;
    $assert(SupportViewSessionService::recover() === false, 'A markerless legacy switch cookie must not restore admin on an unrelated user');
    $assert(get_current_user_id() === 99, 'A markerless legacy cleanup must preserve an unrelated logged-in user');
    $assert($GLOBALS['dzn_current_token'] === 'other-user-99' && isset($GLOBALS['dzn_session_tokens'][99]['other-user-99']), 'A markerless legacy cleanup must preserve the unrelated user session token');
    $assert($GLOBALS['dzn_cleared_auth'] === 0, 'A markerless legacy cleanup must not clear unrelated auth cookies');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'A markerless legacy cleanup must not issue an operator auth cookie');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'A markerless legacy cleanup must clear the switch cookie');

    /* Markerless legacy context on the operator session preserves the operator's own auth. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $switchKey = 'dzn_support_switch_' . $context['token'];
    $stored = $GLOBALS['dzn_transients'][$switchKey];
    unset($stored['actor_session_token'], $stored['target_session_hash']);
    $GLOBALS['dzn_transients'][$switchKey] = $stored;
    delete_transient('dzn_support_target_' . hash('sha256', $targetToken));
    delete_option('dzn_support_view_durable_target_' . hash('sha256', $targetToken));
    $GLOBALS['dzn_current_token'] = 'actor-session-7';
    $GLOBALS['dzn_user_id'] = 7;
    $assert(SupportViewSessionService::recover() === false, 'A markerless legacy switch cookie must not restore admin from cookie data');
    $assert(get_current_user_id() === 7, 'An operator already signed in must remain current');
    $assert(isset($GLOBALS['dzn_session_tokens'][7]['actor-session-7']), 'The operator session token must remain intact');
    $assert($GLOBALS['dzn_cleared_auth'] === 0, 'The operator auth cookies must not be cleared by legacy cleanup');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'The legacy switch cookie must still be cleared');

    /* Legacy expired switch cookie with live legacy context destroys the target session and requires reauth. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $switchKey = 'dzn_support_switch_' . $context['token'];
    $stored = $GLOBALS['dzn_transients'][$switchKey];
    unset($stored['actor_session_token'], $stored['target_session_hash']);
    $GLOBALS['dzn_transients'][$switchKey] = $stored;
    delete_transient('dzn_support_target_' . hash('sha256', $targetToken));
    delete_option('dzn_support_view_durable_target_' . hash('sha256', $targetToken));
    $GLOBALS['dzn_transient_expiry'][$switchKey] = $GLOBALS['dzn_now'] + 99999;
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 301;
    $assert(SupportViewSessionService::recover() === false, 'An expired legacy switch cookie must not restore admin');
    $assert(get_current_user_id() === 0, 'Expired legacy cleanup must clear the target user');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Expired legacy cleanup must destroy the target session token');
    $assert($GLOBALS['dzn_cleared_auth'] >= 1, 'Expired legacy cleanup must clear target auth cookies');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Expired legacy cleanup must clear the switch cookie');

    /* Controller Exit on a markerless legacy expired context cleans up and requires reauth. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $switchKey = 'dzn_support_switch_' . $context['token'];
    $stored = $GLOBALS['dzn_transients'][$switchKey];
    unset($stored['actor_session_token'], $stored['target_session_hash']);
    $GLOBALS['dzn_transients'][$switchKey] = $stored;
    delete_transient('dzn_support_target_' . hash('sha256', $targetToken));
    delete_option('dzn_support_view_durable_target_' . hash('sha256', $targetToken));
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $redirected = false;
    try { \Delnavazan\Platform\Admin\Controller\SupportViewController::handleEnd(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected, 'Legacy controller Exit must redirect');
    $assert(get_current_user_id() === 0, 'Legacy controller Exit must clear target authentication');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Legacy controller Exit must destroy the target session token');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'Legacy controller Exit must not restore admin');

    /* A revoked operator session cannot be restored from the signed cookie alone. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    unset($GLOBALS['dzn_session_tokens'][7]['actor-session-7']);
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $assert(SupportViewSessionService::recover() === false, 'A revoked operator session must not be restored');
    $assert(get_current_user_id() === 0, 'A revoked operator session must clear target authentication');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'A revoked operator session must not re-establish admin');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'A revoked operator session refusal must still destroy the target session');

    /* The owner gate and operator capability are re-proven on recovery. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_options'][SupportViewSessionService::OWNER_OPTION] = 99;
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $assert(SupportViewSessionService::recover() === false, 'Recovery must require the current owner gate');
    $assert(get_current_user_id() === 0, 'Owner-gate refusal must not restore admin');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Owner-gate refusal must destroy the target session');

    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_actor_can_manage'] = false;
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $assert(SupportViewSessionService::recover() === false, 'Recovery must re-check the operator capability');
    $assert(get_current_user_id() === 0, 'Capability refusal must not restore admin');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Capability refusal must destroy the target session');

    /* A different target session token must not inherit/resolve/restore the view, and the bound token is revoked. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $otherToken = 'other-target-session';
    $GLOBALS['dzn_session_tokens'][42][$otherToken] = $GLOBALS['dzn_now'] + 7200;
    $GLOBALS['dzn_current_token'] = $otherToken;
    $assert(SupportViewSessionService::context() === null, 'A different target session token must not inherit the Support View');
    $assert(SupportViewSessionService::recover() === false, 'A mismatched target session token must not restore admin');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Mismatched request recovery must revoke the bound target session token');
    $assert(isset($GLOBALS['dzn_session_tokens'][42][$otherToken]), 'Mismatched request recovery must preserve the other current session token');
    $assert($GLOBALS['dzn_current_token'] === $otherToken, 'Mismatched request recovery must not clear the current session token');
    $assert($GLOBALS['dzn_cleared_auth'] === 0, 'Mismatched request recovery must not clear current auth cookies');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'Mismatched request recovery must not issue an operator auth cookie');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Mismatched request recovery must clear the switch cookie');

    /* Starting while a view is active ends the previous target session and creates a fresh bound one. */
    $reset();
    $first = SupportViewSessionService::start('student', 42);
    $firstToken = (string) $GLOBALS['dzn_current_token'];
    $second = SupportViewSessionService::start('student', 42);
    $secondToken = (string) $GLOBALS['dzn_current_token'];
    $assert($secondToken !== '' && $secondToken !== $firstToken, 'Starting a new view must create a fresh target session token');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$firstToken]), 'Starting a new view must destroy the previous target session token');
    $assert(!isset($GLOBALS['dzn_transients']['dzn_support_switch_' . $first['token']]), 'Starting a new view must clear the previous context transient');
    $assert(SupportViewSessionService::hasTargetSessionMarker(), 'The new view must keep its own target session marker');
    $assert(SupportViewSessionService::context()['reference'] === $second['reference'], 'The new view must be the live context');
    $ended = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.ended'));
    $started = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.started'));
    $assert(count($ended) === 1, 'Starting over an active view must audit ending the previous view');
    $assert(count($started) === 2, 'Starting over an active view must audit both starts');

    /* end(null) with an expired context destroys the target session and requires reauth. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    SupportViewSessionService::end(null);
    $assert(get_current_user_id() === 0, 'end(null) on expired context must not restore admin without an explicit recovery path');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'end(null) on expired context must not issue an operator auth cookie');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'end(null) on expired context must destroy the target session token');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'end(null) on expired context must clear the switch cookie');
    $expired = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.expired'));
    $assert(count($expired) === 1, 'end(null) on expired context must write one expired audit event');

    /* Only the claimed owner may open the view. */
    $reset();
    $GLOBALS['dzn_options'][SupportViewSessionService::OWNER_OPTION] = 99;
    $assert(!SupportViewSessionService::canStart(), 'A different administrator must not see the entry point');
    $throws(static fn() => SupportViewSessionService::start('student', 42), 'support_view_not_owner');

    $reset();
    $GLOBALS['dzn_options'][SupportViewSessionService::OWNER_OPTION] = 7;
    $assert(SupportViewSessionService::canStart(), 'The owner must keep the entry point');

    /* A cookie forged or re-signed for another actor is never trusted. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $raw = (string) $_COOKIE['dzn_support_view_session'];
    $parts = explode('.', $raw);
    $parts[1] = '99';
    $_COOKIE['dzn_support_view_session'] = implode('.', $parts);
    $assert(SupportViewSessionService::context() === null, 'A cookie re-signed for another actor must be rejected');

    $reset();
    $_COOKIE['dzn_support_view_session'] = str_repeat('a', 64) . '.7.1800000300.' . str_repeat('b', 64);
    $assert(SupportViewSessionService::context() === null, 'A forged signature must be rejected');

    /* Refusals: administrator only, real target, one active link, never yourself. */
    $reset();
    $GLOBALS['dzn_can_manage'] = false;
    $throws(static fn() => SupportViewSessionService::start('student', 42), 'support_view_not_permitted');

    $reset();
    $throws(static fn() => SupportViewSessionService::start('guardian', 42), 'support_view_target_invalid');

    $reset();
    $GLOBALS['wpdb']->rows = array();
    $throws(static fn() => SupportViewSessionService::start('student', 42), 'support_view_target_invalid');

    $reset();
    $GLOBALS['wpdb']->cols['FROM wp_dzn_student_principal_links WHERE student_id=%d'] = array();
    $throws(static fn() => SupportViewSessionService::start('student', 42), 'support_view_target_not_linked');

    $reset();
    $GLOBALS['wpdb']->cols['FROM wp_dzn_student_principal_links WHERE student_id=%d'] = array(11, 12);
    $throws(static fn() => SupportViewSessionService::start('student', 42), 'support_view_target_ambiguous');

    $reset();
    $GLOBALS['wpdb']->cols['FROM wp_dzn_student_principal_links WHERE student_id=%d'] = array(7);
    $throws(static fn() => SupportViewSessionService::start('student', 42), 'support_view_self');

    /* A Teacher target uses the teacher link table and the teacher principal. */
    $reset();
    $GLOBALS['wpdb']->rows['FROM wp_dzn_teachers WHERE id=%d'] = array('id' => 9, 'display_name' => 'Reza Example', 'uid' => 'DZN-TRM-9', 'reference_code' => 'TRM-9');
    $GLOBALS['wpdb']->cols['FROM wp_dzn_teacher_principal_links WHERE teacher_id=%d'] = array(31);
    $GLOBALS['wpdb']->vars['SELECT linked_at FROM wp_dzn_teacher_principal_links'] = '2026-02-01 00:00:00';
    $teacher = SupportViewSessionService::start('teacher', 9);
    $assert($teacher['kind'] === 'teacher' && $teacher['target_user_id'] === 31, 'A Teacher session must bind the teacher principal and user');
    $assert($GLOBALS['dzn_auth_cookies'] === array(31), 'A Teacher session must sign in as the teacher');
    $resolved = SupportViewSessionService::resolver($teacher)->resolve('teacher');
    $assert($resolved['display_reference'] === 'TRM-9', 'The Teacher support resolver must return the teacher principal');

    /* Screens and refused writes are recorded once each. */
    $GLOBALS['wpdb']->inserts = array();
    SupportViewSessionService::recordScreen('teacher:classes');
    SupportViewSessionService::recordScreen('teacher:classes');
    SupportViewSessionService::recordBlocked('action:dzn_reschedule');
    SupportViewSessionService::recordBlocked('action:dzn_reschedule');
    $screens = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.screen'));
    $blocked = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.blocked'));
    $assert(count($screens) === 1, 'One screen must be audited once per session');
    $assert(count($blocked) === 1, 'One refused write must be audited once per session');

    /* Guard action-command exemption is scoped to exact POST admin-post.php requests (ORP-SEC-001). */
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/student-portal/';
    $_POST = array('action' => \Delnavazan\Platform\Admin\Controller\SupportViewController::START);
    $_REQUEST = $_POST;
    $denied = false;
    try { SupportViewRequestGuard::enforce(); }
    catch (\RuntimeException $error) { $denied = $error->getMessage() === 'wp_die'; }
    $assert($denied, 'A Support View action name on another route/method must not bypass read-only refusal');

    $_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
    $_POST = array('action' => \Delnavazan\Platform\Admin\Controller\SupportViewController::START);
    $_REQUEST = $_POST;
    try { SupportViewRequestGuard::enforce(); }
    catch (\Throwable $error) { throw new \RuntimeException('Support admin-post POST command must remain reachable: ' . $error->getMessage()); }

    $_POST = array('action' => 'dzn_other_handler');
    $_REQUEST = $_POST;
    $denied = false;
    try { SupportViewRequestGuard::enforce(); }
    catch (\RuntimeException $error) { $denied = $error->getMessage() === 'wp_die'; }
    $assert($denied, 'An unrelated admin-post action must remain refused in read-only view');
    $_POST = array(); $_REQUEST = array();

    /* Independent switch-cookie deletion: the target session is contained and reauthentication required (ORP-SEC-002). */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    unset($_COOKIE['dzn_support_view_session']);
    $assert(SupportViewSessionService::context() === null, 'A deleted switch cookie must not resolve the view');
    $assert(SupportViewSessionService::hasTargetSessionMarker(), 'The server-side target marker must still identify the stale target session');
    $redirected = false;
    try { SupportViewRequestGuard::enforce(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-login.php', 'A stale target session without a switch cookie must be destroyed and sent to login');
    $assert(get_current_user_id() === 0, 'Stale target containment must clear the authenticated target user');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Stale target containment must destroy the target session token');
    $assert(!SupportViewSessionService::hasTargetSessionMarker(), 'Stale target containment must delete the target session marker');
    $assert($GLOBALS['dzn_cleared_auth'] >= 1, 'Stale target containment must clear auth cookies');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'Stale target containment must not restore the operator without cookie evidence');
    $expired = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.expired'));
    $assert(count($expired) === 1, 'Stale target containment must write one expired audit event');

    /* Expired signed switch cookie through the request guard: no operator restoration, target destroyed. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $switchKey = 'dzn_support_switch_' . $context['token'];
    $markerKey = 'dzn_support_target_' . hash('sha256', $targetToken);
    $stored = $GLOBALS['dzn_transients'][$switchKey];
    $stored['expires_at'] = $GLOBALS['dzn_now'] + 99999;
    $GLOBALS['dzn_transients'][$switchKey] = $stored;
    $GLOBALS['dzn_transient_expiry'][$switchKey] = $GLOBALS['dzn_now'] + 99999;
    $GLOBALS['dzn_transient_expiry'][$markerKey] = $GLOBALS['dzn_now'] + 99999;
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 301;
    $redirected = false;
    try { SupportViewRequestGuard::enforce(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-login.php', 'An expired switch cookie must redirect to login rather than restoring admin');
    $assert(get_current_user_id() === 0, 'Expired cookie guard refusal must leave no authenticated target user');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Expired cookie guard refusal must destroy the target session token');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'Expired cookie guard refusal must not sign the operator back in');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Expired cookie guard refusal must clear the switch cookie');

    /* Grace-window guard recovery uses the bound target session and restores the operator on the original token. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $redirected = false;
    try { SupportViewRequestGuard::enforce(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-admin/admin.php?page=dzn-student', 'Grace-window guard recovery must redirect to admin');
    $assert(get_current_user_id() === 7, 'Grace-window guard recovery must restore the operator');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Grace-window guard recovery must destroy the target session token');
    $assert(($GLOBALS['dzn_auth_tokens'][1] ?? '') === 'actor-session-7', 'Grace-window guard recovery must reuse the verified original operator token');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Grace-window guard recovery must clear the switch cookie');

    /* Controller Exit on a live view resolves the raw server context and restores the operator. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $redirected = false;
    try { \Delnavazan\Platform\Admin\Controller\SupportViewController::handleEnd(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-admin/admin.php?page=dzn-student', 'Live Exit must redirect back to admin');
    $assert(get_current_user_id() === 7, 'Live Exit must restore the operator');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Live Exit must destroy the target session token');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42, 7), 'Live Exit must sign the operator back in');
    $assert(($GLOBALS['dzn_auth_tokens'][1] ?? '') === 'actor-session-7', 'Live Exit must restore the original verified operator token');

    /* Controller Exit after expiry uses recover(): restores only with verified server evidence. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $redirected = false;
    try { \Delnavazan\Platform\Admin\Controller\SupportViewController::handleEnd(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-admin/admin.php?page=dzn-student', 'Exit after expiry must recover and redirect to admin');
    $assert(get_current_user_id() === 7, 'Exit after expiry with valid evidence must restore the operator');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Exit after expiry must destroy the target session token');
    $assert(($GLOBALS['dzn_auth_tokens'][1] ?? '') === 'actor-session-7', 'Exit after expiry must restore the verified original operator session token');

    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    unset($GLOBALS['dzn_session_tokens'][7]['actor-session-7']);
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $redirected = false;
    try { \Delnavazan\Platform\Admin\Controller\SupportViewController::handleEnd(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected, 'Exit with revoked operator evidence must still redirect rather than dead-end');
    $assert(get_current_user_id() === 0, 'Exit with revoked operator evidence must not restore admin');
    $assert($GLOBALS['dzn_auth_cookies'] === array(42), 'Exit with revoked operator evidence must not sign the operator back in');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Exit with revoked operator evidence must destroy the target session');

    /* Controller Start with a stale target marker but no switch cookie cleans up and requires reauth. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    unset($_COOKIE['dzn_support_view_session']);
    $redirected = false;
    try { \Delnavazan\Platform\Admin\Controller\SupportViewController::handleStart(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-admin/admin.php?page=dzn-student', 'Start with stale target artifacts must recover/clean up before opening a view');
    $assert(get_current_user_id() === 0, 'Start stale cleanup must not restore admin without evidence');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Start stale cleanup must destroy the target session token');
    $assert(!SupportViewSessionService::hasTargetSessionMarker(), 'Start stale cleanup must delete the target session marker');

    /* Controller mode command after expiry uses recover(): restores only with bound target evidence. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $redirected = false;
    try { \Delnavazan\Platform\Admin\Controller\SupportViewController::handleMode(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-admin/admin.php?page=dzn-student', 'Mode after expiry must recover and redirect to admin');
    $assert(get_current_user_id() === 7, 'Mode after expiry with valid bound evidence must restore the operator');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Mode after expiry recovery must destroy the target session token');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Mode after expiry recovery must clear the switch cookie');


    /* ORP-SEC-008: durable session binding survives transient marker loss. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $targetHash = hash('sha256', $targetToken);
    unset($GLOBALS['dzn_transients']['dzn_support_target_' . $targetHash]);
    $assert(is_array(SupportViewSessionService::context()), 'Support View context must survive loss of the target transient marker via the durable binding');
    $assert(SupportViewSessionService::hasTargetSessionMarker(), 'The durable target marker must still identify the target session');
    SupportViewSessionService::end();
    $assert(!isset($GLOBALS['dzn_options']['dzn_support_view_durable_target_' . $targetHash]), 'Ending the view must delete the durable target marker');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Ending after transient loss must still destroy the target session token');

    /* ORP-SEC-008: with transient marker, switch context and cookie all gone, a valid target session is contained. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $targetHash = hash('sha256', $targetToken);
    unset($GLOBALS['dzn_transients']['dzn_support_target_' . $targetHash], $GLOBALS['dzn_transients']['dzn_support_switch_' . $context['token']]);
    $_COOKIE = array();
    $GLOBALS['dzn_user_id'] = 42;
    $assert(SupportViewSessionService::context() === null, 'Without switch context/cookie the view context is unavailable');
    $assert(SupportViewSessionService::hasTargetSessionMarker(), 'The durable marker must identify a stale switched target session without transient context');
    $redirected = false;
    try { SupportViewRequestGuard::enforce(); }
    catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-login.php', 'A target session whose transient context vanished must be contained and require login, never treated as an ordinary login');
    $assert(get_current_user_id() === 0, 'Stale durable target containment must clear authentication');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Stale durable target containment must destroy the target session token');
    $assert(!isset($GLOBALS['dzn_options']['dzn_support_view_durable_target_' . $targetHash]), 'Stale durable target containment must delete the durable marker');
    $assert($GLOBALS['dzn_cleared_auth'] >= 1, 'Stale durable target containment must clear auth cookies');

    /* ORP-SEC-008: start must verify both transient and durable markers persisted; otherwise fail closed. */
    $reset();
    $GLOBALS['dzn_fail_durable_store'] = true;
    $failed = null;
    try { SupportViewSessionService::start('student', 42); } catch (\RuntimeException $error) { $failed = $error; }
    $assert($failed !== null && $failed->getMessage() === 'support_view_unavailable', 'Failed durable binding must refuse to start a Support View');
    $assert(get_current_user_id() === 7 && $GLOBALS['dzn_auth_cookies'] === array(), 'Failed durable binding must never sign the browser in as the target');
    $assert(empty($GLOBALS['dzn_session_tokens'][42] ?? array()), 'Failed durable binding must destroy the created target session token');
    $reset();
    $GLOBALS['dzn_fail_target_marker'] = true;
    $failed = null;
    try { SupportViewSessionService::start('student', 42); } catch (\RuntimeException $error) { $failed = $error; }
    $assert($failed !== null && $failed->getMessage() === 'support_view_unavailable', 'Failed target marker persistence must refuse to start a Support View');
    $assert(get_current_user_id() === 7 && $GLOBALS['dzn_auth_cookies'] === array(), 'Failed marker persistence must never sign the browser in as the target');
    $assert(empty($GLOBALS['dzn_session_tokens'][42] ?? array()), 'Failed marker persistence must destroy the created target session token');

    /* ORP-SEC-009: elevation and full-access writes fail closed when audit persistence fails. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $GLOBALS['dzn_fail_audit_insert'] = true;
    $assert(SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL) === null, 'Elevation must refuse when its audit row cannot be persisted');
    $assert(SupportViewSessionService::mode(SupportViewSessionService::context()) === SupportViewSessionService::MODE_READ_ONLY, 'Failed elevation must not persist full access');
    $fullAccessRows = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.full_access'));
    $assert(count($fullAccessRows) === 0, 'Failed elevation must not leave an audit row claiming full access');
    $GLOBALS['dzn_fail_audit_insert'] = false;
    $assert(SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL)['mode'] === SupportViewSessionService::MODE_FULL, 'Elevation must succeed when audit persistence works');
    $GLOBALS['dzn_fail_audit_insert'] = true;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/student-portal/';
    $_POST['action'] = 'checkout';
    $denied = false;
    try { SupportViewRequestGuard::enforce(); }
    catch (\RuntimeException $error) { $denied = $error->getMessage() === 'wp_die'; }
    $assert($denied && ($GLOBALS['dzn_status_header'] ?? 0) === 403, 'Full-access write must be refused when its audit row cannot be persisted');
    $assert(SupportViewSessionService::mode(SupportViewSessionService::context()) === SupportViewSessionService::MODE_FULL, 'The refused write must not change the live view mode');
    $GLOBALS['dzn_fail_audit_insert'] = false;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST['action'] = 'checkout';
    SupportViewRequestGuard::enforce();
    $writeRows = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.write'));
    $assert(count($writeRows) === 1, 'A full-access write with durable audit must be recorded once before proceeding');


    /* Duplicate write audits must have distinct occurrence keys (no wall-clock/worker collision). */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL);
    SupportViewSessionService::recordWrite('action:same');
    SupportViewSessionService::recordWrite('action:same');
    $writeKeys = array_map(static fn(array $row): string => (string) $row['data']['idempotency_key'], array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.write')));
    $assert(count($writeKeys) === 2 && $writeKeys[0] !== $writeKeys[1], 'Mandatory write audits must have distinct occurrence keys across calls/workers.');

    /* Audit gate covers admin-post even on GET and effective method overrides. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
    $_POST['action'] = 'dzn_portal_notification_read_all';
    SupportViewRequestGuard::enforce();
    $adminPostWrites = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.write'));
    $assert(count($adminPostWrites) === 1, 'A full-access admin-post GET state change must be audited before dispatch.');
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
    $_POST['action'] = 'dzn_portal_notification_read_all';
    $denied = false;
    try { SupportViewRequestGuard::enforce(); } catch (\RuntimeException $error) { $denied = $error->getMessage() === 'wp_die'; }
    $assert($denied && ($GLOBALS['dzn_status_header'] ?? 0) === 403, 'A read-only admin-post GET state change must be refused.');
    $assert(empty(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.write')), 'Refused read-only admin-post GET must not write a support write audit.');
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/wp-json/delnavazan-platform/v1/example';
    $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'DELETE';
    SupportViewRequestGuard::enforce();
    $assert(count(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.write')) === 1, 'An effective non-safe REST method override must be audited before dispatch.');
    unset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);

    /* Demotion must work during audit failure; failed demotion storage closes the view safely. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL);
    $GLOBALS['dzn_fail_audit_insert'] = true;
    $demoted = SupportViewSessionService::setMode(SupportViewSessionService::MODE_READ_ONLY);
    $assert(is_array($demoted) && SupportViewSessionService::mode($demoted) === SupportViewSessionService::MODE_READ_ONLY, 'A read-only downgrade must succeed even when audit persistence fails.');
    $assert(SupportViewSessionService::mode(SupportViewSessionService::context()) === SupportViewSessionService::MODE_READ_ONLY, 'Audit failure must not leave a downgraded view elevated.');
    $GLOBALS['dzn_fail_audit_insert'] = false;
    SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_fail_switch_store'] = true;
    $downgradeFailure = null;
    $failedDowngrade = SupportViewSessionService::setMode(SupportViewSessionService::MODE_READ_ONLY, null, $downgradeFailure);
    $assert($failedDowngrade === null && $downgradeFailure === 'storage_failed', 'A downgrade whose transient cannot be saved must fail closed.');
    $assert(SupportViewSessionService::context() === null, 'A downgrade storage failure must close the view instead of leaving full access live.');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'A downgrade storage failure must destroy the target session token.');
    $GLOBALS['dzn_fail_switch_store'] = false;

    /* Elevation audit success followed by persistence failure is disclosed, not reported as live full access. */
    $reset();
    SupportViewSessionService::start('student', 42);
    $GLOBALS['dzn_fail_switch_store'] = true;
    $elevationFailure = null;
    $failedElevation = SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL, null, $elevationFailure);
    $assert($failedElevation === null && $elevationFailure === 'storage_failed', 'Elevation storage failure must report storage_failed.');
    $assert(SupportViewSessionService::mode(SupportViewSessionService::context()) === SupportViewSessionService::MODE_READ_ONLY, 'Failed elevation storage must keep read-only mode.');
    $persistFailureRows = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.mode_persist_failed'));
    $assert(count($persistFailureRows) === 1, 'Failed elevation storage must append a mode_persist_failed audit event.');
    $GLOBALS['dzn_fail_switch_store'] = false;

    /* Real POST with a GET method override is still state-changing (no downgrade bypass). */
    $reset();
    SupportViewSessionService::start('student', 42);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/wp-json/delnavazan-platform/v1/portal/absence/confirm';
    $_REQUEST['_method'] = 'GET';
    $_POST['_method'] = 'GET';
    $denied = false;
    try { SupportViewRequestGuard::enforce(); } catch (\RuntimeException $error) { $denied = $error->getMessage() === 'wp_die'; }
    $assert($denied && ($GLOBALS['dzn_status_header'] ?? 0) === 403, 'Read-only POST with body _method=GET must be refused as state-changing.');
    $assert(!empty(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.blocked')), 'Refused override downgrade must be audited as blocked.');
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/wp-json/delnavazan-platform/v1/portal/absence/confirm';
    $_REQUEST['_method'] = 'GET';
    $_POST['_method'] = 'GET';
    SupportViewRequestGuard::enforce();
    $assert(count(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.write')) === 1, 'Full-access POST with body _method=GET must still be audited once as a write.');
    $reset();
    SupportViewSessionService::start('student', 42);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
    $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'GET';
    $denied = false;
    try { SupportViewRequestGuard::enforce(); } catch (\RuntimeException $error) { $denied = $error->getMessage() === 'wp_die'; }
    $assert($denied && ($GLOBALS['dzn_status_header'] ?? 0) === 403, 'Read-only POST with GET header override on admin-ajax must be refused.');
    unset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    SupportViewSessionService::setMode(SupportViewSessionService::MODE_FULL);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/student-portal/';
    $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'GET';
    SupportViewRequestGuard::enforce();
    $assert(count(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.write')) === 1, 'Full-access POST with GET header override on the portal must still be audited once.');
    unset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
    $reset();
    SupportViewSessionService::start('student', 42);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';
    $_REQUEST['_method'] = 'POST';
    $_POST['action'] = \Delnavazan\Platform\Admin\Controller\SupportViewController::START;
    $denied = false;
    try { SupportViewRequestGuard::enforce(); } catch (\RuntimeException $error) { $denied = $error->getMessage() === 'wp_die'; }
    $assert($denied && ($GLOBALS['dzn_status_header'] ?? 0) === 403, 'A GET request with a POST method override must not qualify for the POST-only view command exemption.');

    /* Failed elevation from the controller must be visible (503), not a silent redirect. */
    $reset();
    SupportViewSessionService::start('student', 42);
    $GLOBALS['dzn_fail_audit_insert'] = true;
    $_POST['mode'] = SupportViewSessionService::MODE_FULL;
    $died = false;
    try { \Delnavazan\Platform\Admin\Controller\SupportViewController::handleMode(); }
    catch (\RuntimeException $error) { $died = $error->getMessage() === 'wp_die'; }
    $assert($died && (int) ($GLOBALS['dzn_wp_die_args']['response'] ?? 0) === 503, 'Failed elevation must show a visible 503 failure instead of silently redirecting.');
    $GLOBALS['dzn_fail_audit_insert'] = false;

    /* Failed elevation storage must report the save failure rather than blaming audit. */
    $reset();
    SupportViewSessionService::start('student', 42);
    $GLOBALS['dzn_fail_switch_store'] = true;
    $_POST['mode'] = SupportViewSessionService::MODE_FULL;
    $died = false;
    try { \Delnavazan\Platform\Admin\Controller\SupportViewController::handleMode(); }
    catch (\RuntimeException $error) { $died = $error->getMessage() === 'wp_die'; }
    $assert($died && (int) ($GLOBALS['dzn_wp_die_args']['response'] ?? 0) === 503, 'Failed elevation storage must show a visible 503 failure.');
    $assert(str_contains((string) ($GLOBALS['dzn_wp_die_args']['message'] ?? ''), 'could not be persisted'), 'Failed elevation storage message must name the persistence failure.');
    $GLOBALS['dzn_fail_switch_store'] = false;

    /* When exact revocation cannot be proven, the durable deny barrier is preserved and the
     * still-valid target session cannot proceed as an ordinary login. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $targetHash = hash('sha256', $targetToken);
    unset($GLOBALS['dzn_transients']['dzn_support_switch_' . $context['token']], $GLOBALS['dzn_transients']['dzn_support_target_' . $targetHash]);
    $_COOKIE = array();
    $GLOBALS['dzn_session_tokens'][99]['other-user-99'] = $GLOBALS['dzn_now'] + 7200;
    $GLOBALS['dzn_current_token'] = 'other-user-99';
    $GLOBALS['dzn_user_id'] = 99;
    $assert(SupportViewSessionService::recover() === false, 'An unrelated browser cannot restore a Support View.');
    $assert(isset($GLOBALS['dzn_options']['dzn_support_view_durable_target_' . $targetHash]), 'Recovery that cannot revoke the target must preserve the durable deny marker.');
    $assert(isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'The unrelated browser must not destroy the bound target token.');
    $GLOBALS['dzn_fail_destroy_session'] = true;
    $GLOBALS['dzn_current_token'] = $targetToken;
    $GLOBALS['dzn_user_id'] = 42;
    $redirected = false;
    try { SupportViewRequestGuard::enforce(); } catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-login.php', 'A bound target session whose revocation could not be proven must be contained and sent to login, never ordinary access.');
    $assert(get_current_user_id() === 0 && $GLOBALS['dzn_cleared_auth'] >= 1, 'Unproven revocation containment must clear the target authentication.');
    $assert(isset($GLOBALS['dzn_options']['dzn_support_view_durable_target_' . $targetHash]), 'Unproven revocation must retain the durable deny barrier.');
    $GLOBALS['dzn_fail_destroy_session'] = false;
    $GLOBALS['dzn_current_token'] = $targetToken;
    $GLOBALS['dzn_user_id'] = 42;
    $redirected = false;
    try { SupportViewRequestGuard::enforce(); } catch (\RuntimeException $error) { $redirected = $error->getMessage() === 'wp_safe_redirect'; }
    $assert($redirected && $GLOBALS['dzn_redirect'] === 'https://example.test/wp-login.php', 'A later target request must remain contained until revocation succeeds.');
    $assert(!isset($GLOBALS['dzn_session_tokens'][42][$targetToken]), 'Later containment must destroy the bound target token once the session store works.');
    $assert(!isset($GLOBALS['dzn_options']['dzn_support_view_durable_target_' . $targetHash]), 'The durable deny marker must be removed after verified revocation.');

    /* Auth/logged-in cookie credential is used when it is the credential WordPress authenticated. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $targetToken = (string) $GLOBALS['dzn_current_token'];
    $GLOBALS['dzn_current_token'] = '';
    $_COOKIE[LOGGED_IN_COOKIE] = $targetToken . '|42|1800002000|unit';
    $GLOBALS['dzn_user_id'] = 42;
    $assert(SupportViewSessionService::context() !== null, 'The bound target session must resolve from the authenticated logged-in/auth cookie even when wp_get_session_token is empty.');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/student-portal/';
    SupportViewRequestGuard::enforce();
    $assert(true, 'An auth-cookie-authenticated bound target request passes the portal read guard.');

    /* Bounded cleanup removes abandoned durable markers after their target token expired. */
    $reset();
    SupportViewSessionService::start('student', 42);
    $expiredOption = 'dzn_support_view_durable_target_expired0000000000000000000000000000000000000000000';
    $expiredRecord = array('expires_at' => $GLOBALS['dzn_now'] - 1, 'reference' => 'DZNSUP-OLD', 'target_user_id' => 42);
    $GLOBALS['dzn_options'][$expiredOption] = $expiredRecord;
    $GLOBALS['wpdb']->results['WHERE option_name LIKE %s'] = array(array('option_name' => $expiredOption, 'option_value' => serialize($expiredRecord)));
    SupportViewSessionService::end();
    $assert(!isset($GLOBALS['dzn_options'][$expiredOption]), 'Bounded cleanup must delete an abandoned durable marker after its expiry.');

    echo "Support view unit passed\n";
}
