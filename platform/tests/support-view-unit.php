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
    $GLOBALS['dzn_transients'] = array();
    $GLOBALS['dzn_options'] = array();
    $GLOBALS['dzn_auth_cookies'] = array();
    $GLOBALS['dzn_destroyed_sessions'] = 0;
    $GLOBALS['dzn_cookies'] = array();

    function get_current_user_id() { return (int) $GLOBALS['dzn_user_id']; }
    function wp_set_current_user($userId) { $GLOBALS['dzn_user_id'] = (int) $userId; return true; }
    function wp_set_auth_cookie($userId, $remember = false, $secure = false) { $GLOBALS['dzn_auth_cookies'][] = (int) $userId; }
    function wp_destroy_current_session() { $GLOBALS['dzn_destroyed_sessions']++; }
    function current_user_can($capability) { return $capability === 'manage_options' ? (bool) $GLOBALS['dzn_can_manage'] : false; }
    function current_time($type, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
    function sanitize_key($key) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $key)); }
    function set_transient($key, $value, $expiration = 0) { $GLOBALS['dzn_transients'][$key] = $value; return true; }
    function get_transient($key) { return $GLOBALS['dzn_transients'][$key] ?? false; }
    function delete_transient($key) { unset($GLOBALS['dzn_transients'][$key]); return true; }
    function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
    function get_option($name, $default = false) { return $GLOBALS['dzn_options'][$name] ?? $default; }
    function update_option($name, $value, $autoload = true) { $GLOBALS['dzn_options'][$name] = $value; return true; }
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
    function wp_die($message = '', $title = '', $args = array()) { throw new RuntimeException('wp_die'); }

    final class FakeSupportViewWpdb {
        public string $prefix = 'wp_';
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
        public function insert($table, $data) { $this->inserts[] = array('table' => $table, 'data' => $data); return 1; }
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
        $GLOBALS['dzn_transients'] = array();
        $GLOBALS['dzn_options'] = array();
        $GLOBALS['dzn_auth_cookies'] = array();
        $GLOBALS['dzn_destroyed_sessions'] = 0;
        $GLOBALS['dzn_cookies'] = array();
        $_COOKIE = array();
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
    $assert(isset($GLOBALS['dzn_transients']['dzn_support_switch_' . $context['token']]), 'The session must be stored server-side under its token');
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
    $assert($GLOBALS['dzn_auth_cookies'] === array(42, 7), 'Ending must sign the operator back in');
    $assert($GLOBALS['dzn_destroyed_sessions'] === 1, 'Ending must destroy only the view’s own session token');
    $assert(get_current_user_id() === 7, 'The operator must be current again after Exit');
    $ended = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.ended'));
    $assert(count($ended) === 1, 'Ending must write one audit event');

    /* Expiry: no context, the browser is signed back in as the operator. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $GLOBALS['dzn_user_id'] = 42;
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $assert(SupportViewSessionService::context() === null, 'An expired session must not resolve');
    $assert(SupportViewSessionService::hasSwitchCookie(), 'The signed switch cookie must still be present after expiry');
    $assert(SupportViewSessionService::recover(), 'Recovery must handle the stale browser');
    $assert(get_current_user_id() === 7, 'Recovery must restore the operator');
    $assert(!SupportViewSessionService::hasSwitchCookie(), 'Recovery must clear the stale cookie');
    $expired = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.expired'));
    $assert(count($expired) === 1, 'Expiry must write one audit event');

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

    echo "Support view unit passed\n";
}
