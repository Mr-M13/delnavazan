<?php
/**
 * Support View unit: one operator-owned, expiring, read-only session.
 *
 * Pure harness: transients, the current user, the capability check, the clock
 * and the database are stubbed, so this proves the session lifecycle, the
 * target resolution and the write guard without WordPress or MariaDB.
 */

namespace {
    if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__, 2) . '/');

    $GLOBALS['dzn_now'] = 1_800_000_000;
    $GLOBALS['dzn_user_id'] = 7;
    $GLOBALS['dzn_can_manage'] = true;
    $GLOBALS['dzn_transients'] = array();

    function get_current_user_id() { return (int) $GLOBALS['dzn_user_id']; }
    function current_user_can($capability) { return $capability === 'manage_options' ? (bool) $GLOBALS['dzn_can_manage'] : false; }
    function current_time($type, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
    function sanitize_key($key) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $key)); }
    function set_transient($key, $value, $expiration = 0) { $GLOBALS['dzn_transients'][$key] = $value; return true; }
    function get_transient($key) { return $GLOBALS['dzn_transients'][$key] ?? false; }
    function delete_transient($key) { unset($GLOBALS['dzn_transients'][$key]); return true; }
    function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }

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
}

namespace Delnavazan\Platform\Portals {
    function time() { return (int) $GLOBALS['dzn_now']; }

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
        $db = new FakeSupportViewWpdb();
        $db->rows['FROM wp_dzn_students WHERE id=%d'] = array('id' => 42, 'display_name' => 'Sara Example', 'uid' => 'DZN-STU-42', 'reference_code' => 'STU-42');
        $db->rows['FROM wp_dzn_students WHERE id='] = array('uid' => 'DZN-STU-42', 'reference_code' => 'STU-42');
        $db->cols['FROM wp_dzn_student_principal_links WHERE student_id=%d'] = array(42);
        $db->results['FROM wp_dzn_student_principal_links WHERE wordpress_user_id=%d'] = array(array('id' => 55));
        $db->vars['SELECT linked_at FROM wp_dzn_student_principal_links'] = '2026-01-01 00:00:00';
        $GLOBALS['wpdb'] = $db;
    };

    /* Starting a session binds the target's canonical principal and a fixed TTL. */
    $reset();
    $context = SupportViewSessionService::start('student', 42, 'https://example.test/wp-admin/admin.php?page=dzn-student');
    $assert($context['actor_id'] === 7, 'The session must belong to the acting administrator');
    $assert($context['target_user_id'] === 42, 'The session must bind the target WordPress user');
    $assert($context['principal_id'] === 42 && $context['kind'] === 'student', 'The session must bind the canonical principal');
    $assert($context['display_name'] === 'Sara Example', 'The session must keep the target display name');
    $assert(str_starts_with($context['reference'], 'DZNSUP-'), 'The session must carry an audit reference');
    $assert($context['expires_at'] - $context['started_at'] === SupportViewSessionService::TTL_SECONDS, 'The TTL must be 30 minutes');
    $assert(isset($GLOBALS['dzn_transients']['dzn_support_view_7']), 'The session must be stored server-side for the actor only');
    $assert(SupportViewSessionService::context()['reference'] === $context['reference'], 'The live context must round-trip');
    $assert(SupportViewSessionService::remainingSeconds($context) === 1800, 'Remaining time must start at the full TTL');
    $started = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.started'));
    $assert(count($started) === 1, 'Starting must write one durable audit event');
    $assert($started[0]['table'] === 'wp_dzn_platform_audit_events', 'The audit must use the shared durable table');
    $assert($started[0]['data']['aggregate_type'] === 'support_view' && $started[0]['data']['actor_id'] === 7, 'The audit must name the aggregate and the actor');
    $assert($started[0]['data']['reason_code'] === 'administrator_support_view', 'The audit must carry the reason code');

    /* The target resolver reads the target's real principal, never the actor's. */
    $principal = SupportViewSessionService::resolver($context)->resolve('student');
    $assert($principal === array('kind' => 'student', 'id' => 42, 'uid' => 'DZN-STU-42', 'display_reference' => 'STU-42', 'linked_at' => '2026-01-01 00:00:00'), 'The support resolver must return the target principal');
    $assert(SupportViewSessionService::resolver($context)->wordpressUserId() === 42, 'The support resolver must report the target user id');
    $throws(static fn() => SupportViewSessionService::resolver($context)->resolve('teacher'), 'portal_principal_kind_not_permitted');

    /* Every ordinary (write-capable) resolve is refused while the session is live. */
    $throws(static fn() => (new PortalPrincipalResolver())->resolve('student'), 'portal_support_view_active');
    $throws(static fn() => (new PortalPrincipalResolver())->resolve('any'), 'portal_support_view_active');

    /* Ending the session removes it, audits it, and restores the operator's own resolve. */
    SupportViewSessionService::end();
    $assert(SupportViewSessionService::context() === null, 'An ended session must not survive');
    $assert(!isset($GLOBALS['dzn_transients']['dzn_support_view_7']), 'Ending must delete the transient');
    $ended = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.ended'));
    $assert(count($ended) === 1, 'Ending must write one audit event');
    $assert((new PortalPrincipalResolver())->resolve('student')['id'] === 55, 'Outside a support view the operator resolves their own principal');

    /* Expiry fails closed: no context, no guard, and an audit event. */
    $reset();
    $context = SupportViewSessionService::start('student', 42);
    $GLOBALS['dzn_now'] += SupportViewSessionService::TTL_SECONDS + 1;
    $assert(SupportViewSessionService::context() === null, 'An expired session must not resolve');
    $assert(!isset($GLOBALS['dzn_transients']['dzn_support_view_7']), 'Expiry must delete the transient');
    $expired = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.expired'));
    $assert(count($expired) === 1, 'Expiry must write one audit event');
    $assert(!SupportViewSessionService::isActiveForCurrentUser(), 'An expired session must never guard a write path');

    /* Losing the administrator capability revokes the session immediately. */
    $reset();
    SupportViewSessionService::start('student', 42);
    $GLOBALS['dzn_can_manage'] = false;
    $assert(SupportViewSessionService::context() === null, 'A removed capability must revoke the session');
    $revoked = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.revoked'));
    $assert(count($revoked) === 1, 'Revocation must write one audit event');

    /* A transient planted for another actor is never trusted. */
    $reset();
    $GLOBALS['dzn_transients']['dzn_support_view_7'] = array('actor_id' => 99, 'expires_at' => $GLOBALS['dzn_now'] + 60);
    $assert(SupportViewSessionService::context() === null, 'A foreign session must be rejected');
    $assert(!isset($GLOBALS['dzn_transients']['dzn_support_view_7']), 'A foreign session must be deleted');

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
    $resolved = SupportViewSessionService::resolver($teacher)->resolve('teacher');
    $assert($resolved['display_reference'] === 'TRM-9', 'The Teacher support resolver must return the teacher principal');

    /* Screens are recorded once per session. */
    $GLOBALS['wpdb']->inserts = array();
    SupportViewSessionService::recordScreen('teacher:classes');
    SupportViewSessionService::recordScreen('teacher:classes');
    $screens = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn(array $row): bool => $row['data']['event_type'] === 'support_view.screen'));
    $assert(count($screens) === 1, 'One screen must be audited once per session');

    echo "Support view unit passed\n";
}
