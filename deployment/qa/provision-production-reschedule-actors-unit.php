<?php
/**
 * Offline behavioral unit for the reschedule/replacement/calendar actor provisioning payload.
 *
 * Runs the payload in isolated PHP child processes with minimal WordPress stubs. No WordPress,
 * database, network or production access is used. Scenarios cover fresh provisioning, idempotent
 * re-run, unverified deterministic-login conflict, email conflict and an over-privileged existing
 * dedicated user; every scenario verifies existing accounts stay untouched and refusals write
 * nothing.
 */
$scenario = getenv('DZN_RESCHEDULE_ACTORS_UNIT_CHILD');
$payloadPath = __DIR__ . '/provision-production-reschedule-actors.php';

if ($scenario !== false) {
    $GLOBALS['wp_users'] = array();
    $GLOBALS['wp_options'] = array(
        'dzn_reschedule_system_user_id' => 1,
        'dzn_replacement_system_user_id' => 1,
        'dzn_reschedule_calendar_system_user_id' => 1,
    );
    $GLOBALS['wp_usermeta'] = array();
    $GLOBALS['next_user_id'] = 2;
    $GLOBALS['wp_users'][1] = array('ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.test', 'role' => 'administrator', 'user_status' => 0, 'caps' => array());
    if ($scenario === 'conflict_login') {
        $GLOBALS['wp_users'][9] = array('ID' => 9, 'user_login' => 'dzn-calendar-actor', 'user_email' => 'other@example.test', 'role' => 'subscriber', 'user_status' => 0, 'caps' => array('dzn_manage_provider_integrations' => true));
    } elseif ($scenario === 'conflict_email') {
        $GLOBALS['wp_users'][9] = array('ID' => 9, 'user_login' => 'other-user', 'user_email' => 'dzn-replacement-actor@dzn.invalid', 'role' => 'subscriber', 'user_status' => 0, 'caps' => array());
    } elseif ($scenario === 'overprivileged_login') {
        $GLOBALS['wp_users'][9] = array('ID' => 9, 'user_login' => 'dzn-reschedule-actor', 'user_email' => 'dzn-reschedule-actor@dzn.invalid', 'role' => 'subscriber', 'user_status' => 0, 'caps' => array('dzn_manage_canonical_lesson_schedules' => true, 'manage_options' => true));
        $GLOBALS['wp_usermeta'][9] = array('dzn_service_actor' => 'reschedule-v1');
    }

    function is_wp_error($value) { return false; }
    function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('x', (int) $length); }
    function clean_user_cache($id) {}
    function wp_roles() {
        return new class {
            public function get_role($role) {
                return $role === 'subscriber' ? (object) array('capabilities' => array('read' => true)) : null;
            }
        };
    }
    class WP_User {
        public $ID = 0;
        public $roles = array();
        public $allcaps = array();
        public $caps = array();
        public $user_status = 0;
        public function __construct($id = 0) {
            $this->ID = (int) $id;
            if ($id && isset($GLOBALS['wp_users'][$id])) {
                $user = $GLOBALS['wp_users'][$id];
                $this->user_status = (int) $user['user_status'];
                $this->roles = $user['role'] === 'administrator' ? array('administrator') : array($user['role']);
            }
        }
        public function get_role_caps() {
            $user = $GLOBALS['wp_users'][$this->ID] ?? null;
            $caps = array();
            if ($user) {
                $role = $user['role'];
                $roleCaps = $role === 'subscriber' ? array('read' => true) : ($role === 'administrator' ? array('read' => true, 'manage_options' => true) : array());
                $caps = $roleCaps;
                foreach ($user['caps'] as $cap => $grant) $caps[$cap] = $grant;
            }
            $this->allcaps = $caps;
            $this->caps = $caps;
        }
        public function add_cap($cap, $grant = true) {
            if (isset($GLOBALS['wp_users'][$this->ID])) $GLOBALS['wp_users'][$this->ID]['caps'][$cap] = $grant;
        }
    }
    function get_user_by($field, $value) {
        if ($field === 'id') return isset($GLOBALS['wp_users'][(int) $value]) ? new WP_User((int) $value) : false;
        if ($field === 'login') {
            foreach ($GLOBALS['wp_users'] as $id => $user) if ($user['user_login'] === $value) return new WP_User($id);
            return false;
        }
        if ($field === 'email') {
            foreach ($GLOBALS['wp_users'] as $id => $user) if ($user['user_email'] === $value) return new WP_User($id);
            return false;
        }
        return false;
    }
    function wp_insert_user($data) {
        $id = $GLOBALS['next_user_id']++;
        $GLOBALS['wp_users'][$id] = array('ID' => $id, 'user_login' => $data['user_login'], 'user_email' => $data['user_email'], 'role' => $data['role'], 'user_status' => 0, 'caps' => array());
        return $id;
    }
    function user_can($user, $cap) {
        if (!$user instanceof WP_User) return false;
        $user->get_role_caps();
        return !empty($user->allcaps[$cap]);
    }
    function get_user_meta($id, $key, $single = false) { return $GLOBALS['wp_usermeta'][(int) $id][$key] ?? ''; }
    function update_user_meta($id, $key, $value) { $GLOBALS['wp_usermeta'][(int) $id][$key] = $value; return true; }
    function get_option($key, $default = false) { return $GLOBALS['wp_options'][$key] ?? $default; }
    function update_option($key, $value, $autoload = null) { $GLOBALS['wp_options'][$key] = $value; return true; }

    register_shutdown_function(static function () use ($scenario) {
        $users = array();
        foreach ($GLOBALS['wp_users'] as $id => $user) {
            $users[] = array('id' => (int) $id, 'role' => $user['role'], 'caps' => array_keys(array_filter($user['caps'])), 'user_login' => $user['user_login'], 'user_email' => $user['user_email']);
        }
        echo '#STATE#' . json_encode(array('scenario' => $scenario, 'options' => $GLOBALS['wp_options'], 'users' => $users, 'usermeta' => $GLOBALS['wp_usermeta']), JSON_UNESCAPED_SLASHES), "\n";
    });

    $code = (string) file_get_contents($payloadPath);
    if ($scenario === 'rerun') {
        eval('?>' . $code);
        unset($refuse, $actors, $plans, $userIds, $changed, $freshUser, $validate, $bindings, $validBindings, $configured, $distinct, $rescheduleUser, $replacementUser, $calendarUser, $guardRules, $allValid, $result);
        eval('?>' . $code);
    } else {
        eval('?>' . $code);
    }

    if ($scenario === 'fresh' || $scenario === 'rerun') {
        $admin = $GLOBALS['wp_users'][1] ?? null;
        if (!$admin || $admin['role'] !== 'administrator' || !empty($admin['caps'])) {
            fwrite(STDERR, "existing administrator account was modified\n");
            exit(2);
        }
        $rescheduleId = (int) get_option('dzn_reschedule_system_user_id', 0);
        $replacementId = (int) get_option('dzn_replacement_system_user_id', 0);
        $calendarId = (int) get_option('dzn_reschedule_calendar_system_user_id', 0);
        $ids = array($rescheduleId, $replacementId, $calendarId);
        if (count(array_unique($ids)) !== 3 || in_array(1, $ids, true) || in_array(0, $ids, true)) {
            fwrite(STDERR, "actor options were not bound to three distinct new service users\n");
            exit(2);
        }
        $expected = array(
            $rescheduleId => array('login' => 'dzn-reschedule-actor', 'caps' => array('dzn_manage_canonical_lesson_schedules'), 'marker' => 'reschedule-v1'),
            $replacementId => array('login' => 'dzn-replacement-actor', 'caps' => array('dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules'), 'marker' => 'replacement-v1'),
            $calendarId => array('login' => 'dzn-calendar-actor', 'caps' => array('dzn_manage_provider_integrations'), 'marker' => 'calendar-v1'),
        );
        foreach ($expected as $id => $spec) {
            $user = $GLOBALS['wp_users'][$id] ?? null;
            $caps = $user ? array_keys(array_filter($user['caps'])) : array();
            sort($caps);
            $wanted = $spec['caps'];
            sort($wanted);
            if (!$user || $user['role'] !== 'subscriber' || $user['user_login'] !== $spec['login'] || $caps !== $wanted || (($GLOBALS['wp_usermeta'][$id]['dzn_service_actor'] ?? '') !== $spec['marker'])) {
                fwrite(STDERR, "dedicated service user failed least-privilege verification\n");
                exit(2);
            }
        }
    }
    exit(0);
}

$fail = static function (string $message, bool $ok): void { if (!$ok) throw new RuntimeException('reschedule actor provisioning unit failed: ' . $message); };
$run = static function (string $childScenario) use ($fail): array {
    $output = array();
    $exitCode = 0;
    exec('DZN_RESCHEDULE_ACTORS_UNIT_CHILD=' . escapeshellarg($childScenario) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1', $output, $exitCode);
    $text = implode("\n", $output);
    $json = array();
    $state = null;
    foreach ($output as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (str_starts_with($line, '#STATE#')) {
            $state = json_decode(substr($line, 7), true);
        } elseif (str_starts_with($line, '{')) {
            $json[] = json_decode($line, true);
        } else {
            $fail($childScenario . ' emitted unexpected output: ' . $line);
        }
    }
    if (!is_array($state)) $fail($childScenario . ' did not report final state: ' . $text);
    return array('exit' => $exitCode, 'json' => $json, 'state' => $state, 'text' => $text);
};

$fresh = $run('fresh');
$fail('fresh provisioning exits successfully', $fresh['exit'] === 0 && count($fresh['json']) === 1);
$fail('fresh provisioning reports provisioned booleans', $fresh['json'][0]['status'] === 'provisioned' && $fresh['json'][0]['reschedule_valid'] === true && $fresh['json'][0]['replacement_valid'] === true && $fresh['json'][0]['calendar_valid'] === true && $fresh['json'][0]['actors_distinct'] === true && $fresh['json'][0]['guard_rules_valid'] === true && $fresh['json'][0]['changed'] === true);
$fail('fresh provisioning leaves existing accounts untouched and adds exactly three users', count($fresh['state']['users']) === 4 && $fresh['state']['users'][0]['id'] === 1 && $fresh['state']['users'][0]['role'] === 'administrator' && $fresh['state']['users'][0]['caps'] === array());

$rerun = $run('rerun');
$fail('idempotent re-run exits successfully', $rerun['exit'] === 0 && count($rerun['json']) === 2);
$fail('idempotent re-run reports provisioned then already_provisioned without changing state', $rerun['json'][0]['status'] === 'provisioned' && $rerun['json'][0]['changed'] === true && $rerun['json'][1]['status'] === 'already_provisioned' && $rerun['json'][1]['changed'] === false && count($rerun['state']['users']) === 4);

$conflicts = array(
    'conflict_login' => 'dedicated_actor_user_unusable',
    'conflict_email' => 'dedicated_actor_email_conflict',
    'overprivileged_login' => 'dedicated_actor_user_unusable',
);
foreach ($conflicts as $name => $reason) {
    $result = $run($name);
    $fail($name . ' exits non-zero', $result['exit'] !== 0 && count($result['json']) === 1);
    $fail($name . ' returns the expected refusal reason', $result['json'][0]['status'] === 'refused' && $result['json'][0]['reason'] === $reason);
    $fail($name . ' writes no user or option before refusing', count($result['state']['users']) === 2 && $result['state']['options'] === array('dzn_reschedule_system_user_id' => 1, 'dzn_replacement_system_user_id' => 1, 'dzn_reschedule_calendar_system_user_id' => 1));
}

echo "reschedule actor provisioning unit passed\n";
