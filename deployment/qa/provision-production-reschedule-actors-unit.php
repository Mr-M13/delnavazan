<?php
/**
 * Offline behavioral unit for the reschedule/replacement/calendar actor provisioning payload.
 *
 * Uses minimal WordPress stubs that mirror real WordPress role-membership allcaps, fixed
 * subscriber role capabilities, transactions, advisory locks, object cache flushing and failure
 * points. No WordPress, database, network or production access is used. The three real actor
 * guard classes are loaded and executed against the provisioned/marked identities.
 */

$GLOBALS['wp_users'] = array();
$GLOBALS['wp_options'] = array();
$GLOBALS['wp_usermeta'] = array();
$GLOBALS['wp_role_caps'] = array('read' => true, 'level_0' => true);
$GLOBALS['wp_cache_flushes'] = 0;
$GLOBALS['wp_current_user'] = 0;
if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');
if (!defined('OBJECT')) define('OBJECT', 'OBJECT');
$GLOBALS['wp_unit_fail'] = array('create_login' => null, 'cap_calls' => null, 'marker' => false, 'option' => null, 'commit' => false, 'lock' => false, 'lock_owner' => false, 'engine' => 'InnoDB', 'commit_connection_change' => false, 'ext_cache' => false);
$GLOBALS['wp_cap_call_count'] = 0;

class WP_Error {
    public function __construct(public string $code = '', public string $message = '') {}
    public function get_error_message(): string { return $this->message; }
}
class WP_User {
    public int $ID = 0;
    public array $roles = array();
    public array $allcaps = array();
    public array $caps = array();
    public int $user_status = 0;
    public function __construct(int $id = 0) {
        $this->ID = $id;
        $user = $GLOBALS['wp_users'][$id] ?? null;
        if ($user) {
            $this->user_status = (int) $user['user_status'];
            $this->roles = array($user['role']);
        }
    }
    public function get_role_caps(): void {
        $user = $GLOBALS['wp_users'][$this->ID] ?? null;
        if (!$user) { $this->allcaps = array(); $this->caps = array(); return; }
        $role = $user['role'];
        $roleCaps = $role === 'subscriber' ? $GLOBALS['wp_role_caps'] : ($role === 'administrator' ? array('read' => true, 'level_0' => true, 'manage_options' => true) : array());
        $caps = $roleCaps;
        foreach ($user['caps'] as $cap => $granted) $caps[$cap] = $granted;
        // WordPress merges the role-membership key into allcaps for real users.
        $caps[$role] = true;
        $this->allcaps = $caps;
        $this->caps = $caps;
    }
    public function add_cap(string $cap, bool $grant = true): void {
        $GLOBALS['wp_cap_call_count']++;
        if ($GLOBALS['wp_unit_fail']['cap_calls'] !== null && $GLOBALS['wp_cap_call_count'] === (int) $GLOBALS['wp_unit_fail']['cap_calls']) {
            return;
        }
        if (isset($GLOBALS['wp_users'][$this->ID])) $GLOBALS['wp_users'][$this->ID]['caps'][$cap] = $grant;
    }
}
class DznUnitWpdb {
    protected int $reconnect_retries = 5;
    public string $last_error = '';
    public bool $suppress = false;
    public int $transaction_starts = 0;
    public int $commits = 0;
    public int $rollbacks = 0;
    public bool $lock_held = false;
    public string $connection_id = '101';
    public int $observed_reconnect_retries = -1;
    public string $users = 'wp_users';
    public string $usermeta = 'wp_usermeta';
    public string $options = 'wp_options';
    private ?array $snapshot = null;
    public function prepare(string $query, ...$args): string {
        foreach ($args as $arg) $query = preg_replace('/%s/', "'" . addslashes((string) $arg) . "'", $query, 1);
        return $query;
    }
    public function get_results(string $sql, $output = ARRAY_A): array {
        if (str_contains($sql, 'information_schema.TABLES')) {
            $engine = (string) ($GLOBALS['wp_unit_fail']['engine'] ?? 'InnoDB');
            return array(
                array('TABLE_NAME' => 'wp_users', 'ENGINE' => $engine),
                array('TABLE_NAME' => 'wp_usermeta', 'ENGINE' => $engine),
                array('TABLE_NAME' => 'wp_options', 'ENGINE' => $engine),
            );
        }
        return array();
    }
    public function query(string $sql): int|bool {
        $sql = trim($sql);
        if ($sql === 'START TRANSACTION') {
            $this->transaction_starts++;
            $this->observed_reconnect_retries = $this->reconnect_retries;
            $this->snapshot = array('users' => $GLOBALS['wp_users'], 'options' => $GLOBALS['wp_options'], 'usermeta' => $GLOBALS['wp_usermeta']);
            return true;
        }
        if ($sql === 'COMMIT') {
            if ($GLOBALS['wp_unit_fail']['commit']) {
                $this->last_error = 'simulated commit failure';
                if (!empty($GLOBALS['wp_unit_fail']['commit_connection_change'])) { $this->connection_id = '202'; $this->lock_held = false; }
                return false;
            }
            $this->commits++;
            $this->snapshot = null;
            return true;
        }
        if ($sql === 'ROLLBACK') {
            $this->rollbacks++;
            if ($this->snapshot !== null) {
                $GLOBALS['wp_users'] = $this->snapshot['users'];
                $GLOBALS['wp_options'] = $this->snapshot['options'];
                $GLOBALS['wp_usermeta'] = $this->snapshot['usermeta'];
                $this->snapshot = null;
            }
            return true;
        }
        return true;
    }
    public function get_var(string $sql): ?string {
        if (str_contains($sql, 'CONNECTION_ID')) return $this->connection_id;
        if (str_contains($sql, 'GET_LOCK')) {
            if ($GLOBALS['wp_unit_fail']['lock']) return '0';
            $this->lock_held = true;
            return '1';
        }
        if (str_contains($sql, 'IS_USED_LOCK')) {
            if ($GLOBALS['wp_unit_fail']['lock_owner'] || !$this->lock_held) return '0';
            return $this->connection_id;
        }
        if (str_contains($sql, 'RELEASE_LOCK')) {
            $this->lock_held = false;
            return '1';
        }
        return null;
    }
}
function dzn_unit_reset(): void {
    $GLOBALS['wp_users'] = array(1 => array('ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.test', 'role' => 'administrator', 'user_status' => 0, 'caps' => array()));
    $GLOBALS['wp_options'] = array(
        'dzn_reschedule_system_user_id' => 1,
        'dzn_replacement_system_user_id' => 1,
        'dzn_reschedule_calendar_system_user_id' => 1,
    );
    $GLOBALS['wp_usermeta'] = array();
    $GLOBALS['wp_role_caps'] = array('read' => true, 'level_0' => true);
    $GLOBALS['wp_cache_flushes'] = 0;
    $GLOBALS['wp_current_user'] = 0;
    $GLOBALS['wp_unit_fail'] = array('create_login' => null, 'cap_calls' => null, 'marker' => false, 'option' => null, 'commit' => false, 'lock' => false, 'lock_owner' => false, 'engine' => 'InnoDB', 'commit_connection_change' => false, 'ext_cache' => false);
    $GLOBALS['wp_cap_call_count'] = 0;
    $GLOBALS['wpdb'] = new DznUnitWpdb();
    $GLOBALS['next_user_id'] = 2;
}
function dzn_unit_state(): array {
    return array(
        'users' => $GLOBALS['wp_users'],
        'options' => $GLOBALS['wp_options'],
        'usermeta' => $GLOBALS['wp_usermeta'],
    );
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return str_repeat('x', $length); }
function clean_user_cache($id): void {}
function wp_cache_flush(): void { $GLOBALS['wp_cache_flushes']++; }
function wp_roles(): object {
    return new class {
        public function get_role(string $role): ?object {
            return $role === 'subscriber' ? (object) array('capabilities' => $GLOBALS['wp_role_caps']) : null;
        }
    };
}
function get_user_by(string $field, $value) {
    if ($field === 'id') return isset($GLOBALS['wp_users'][(int) $value]) ? new WP_User((int) $value) : false;
    if ($field === 'login') {
        foreach ($GLOBALS['wp_users'] as $id => $user) if ($user['user_login'] === $value) return new WP_User((int) $id);
        return false;
    }
    if ($field === 'email') {
        foreach ($GLOBALS['wp_users'] as $id => $user) if ($user['user_email'] === $value) return new WP_User((int) $id);
        return false;
    }
    return false;
}
function wp_insert_user(array $data) {
    if ($GLOBALS['wp_unit_fail']['create_login'] !== null && $data['user_login'] === $GLOBALS['wp_unit_fail']['create_login']) {
        return new WP_Error('empty_user_login', 'simulated user creation failure');
    }
    $id = $GLOBALS['next_user_id']++;
    $GLOBALS['wp_users'][$id] = array('ID' => $id, 'user_login' => $data['user_login'], 'user_email' => $data['user_email'], 'role' => $data['role'], 'user_status' => 0, 'caps' => array());
    return $id;
}
function user_can($user, string $cap): bool {
    if (!$user instanceof WP_User) return false;
    $user->get_role_caps();
    return !empty($user->allcaps[$cap]);
}
function get_user_meta(int $id, string $key, bool $single = false) {
    return $GLOBALS['wp_usermeta'][$id][$key] ?? '';
}
function update_user_meta(int $id, string $key, $value): bool {
    if ($key === 'dzn_service_actor' && $GLOBALS['wp_unit_fail']['marker']) return false;
    $GLOBALS['wp_usermeta'][$id][$key] = $value;
    return true;
}
function wp_using_ext_object_cache(): bool { return !empty($GLOBALS['wp_unit_fail']['ext_cache']); }
function get_option(string $key, $default = false) {
    return $GLOBALS['wp_options'][$key] ?? $default;
}
function update_option(string $key, $value, $autoload = null): bool {
    if ($GLOBALS['wp_unit_fail']['option'] !== null && $key === $GLOBALS['wp_unit_fail']['option']) return false;
    $GLOBALS['wp_options'][$key] = $value;
    return true;
}
function wp_set_current_user(int $id): void { $GLOBALS['wp_current_user'] = $id; }
function get_current_user_id(): int { return $GLOBALS['wp_current_user']; }

if (!defined('DZN_PROVISION_RESCHEDULE_ACTORS_LIBRARY')) define('DZN_PROVISION_RESCHEDULE_ACTORS_LIBRARY', true);
require_once __DIR__ . '/provision-production-reschedule-actors.php';

if (!class_exists('Delnavazan\\Platform\\Core\\Application\\ProviderIntegrationService')) {
    eval('namespace Delnavazan\\Platform\\Core\\Application; final class ProviderIntegrationService { public const MANAGE_CAPABILITY="dzn_manage_provider_integrations"; }');
}
$repo = dirname(__DIR__, 2);
require_once $repo . '/platform/src/Core/Application/LessonRescheduleSystemActor.php';
require_once $repo . '/platform/src/Core/Application/LessonReplacementSystemActor.php';
require_once $repo . '/platform/src/Integrations/LessonRescheduleCalendarActor.php';

use Delnavazan\Platform\Core\Application\LessonReplacementSystemActor;
use Delnavazan\Platform\Core\Application\LessonRescheduleSystemActor;
use Delnavazan\Platform\Integrations\LessonRescheduleCalendarActor;

$fail = static function (string $message, bool $ok): void {
    if (!$ok) throw new RuntimeException('reschedule actor provisioning unit failed: ' . $message);
};
$options = array(
    'reschedule' => 'dzn_reschedule_system_user_id',
    'replacement' => 'dzn_replacement_system_user_id',
    'calendar' => 'dzn_reschedule_calendar_system_user_id',
);
$expected = array(
    'reschedule' => array('login' => 'dzn-reschedule-actor', 'marker' => 'reschedule-v1', 'caps' => array('dzn_manage_canonical_lesson_schedules')),
    'replacement' => array('login' => 'dzn-replacement-actor', 'marker' => 'replacement-v1', 'caps' => array('dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules')),
    'calendar' => array('login' => 'dzn-calendar-actor', 'marker' => 'calendar-v1', 'caps' => array('dzn_manage_provider_integrations')),
);
$assertBound = static function () use ($fail, $options, $expected): void {
    $ids = array();
    foreach ($options as $key => $option) $ids[$key] = (int) get_option($option, 0);
    $fail('actor options bind three distinct non-admin users', count(array_unique(array_values($ids))) === 3 && !in_array(0, $ids, true) && !in_array(1, $ids, true));
    foreach ($expected as $key => $actor) {
        $user = get_user_by('id', $ids[$key]);
        $fail('actor user exists: ' . $key, $user instanceof WP_User);
        $fail('actor is subscriber only: ' . $key, $user->roles === array('subscriber'));
        $user->get_role_caps();
        $fail('allcaps includes subscriber membership key: ' . $key, !empty($user->allcaps['subscriber']));
        $fail('marker matches: ' . $key, get_user_meta($ids[$key], 'dzn_service_actor', true) === $actor['marker']);
        foreach ($actor['caps'] as $cap) $fail('actor capability present ' . $cap . ': ' . $key, user_can($user, $cap));
        foreach (array('manage_options', 'dzn_manage_provider_integrations', 'dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules') as $cap) {
            if (in_array($cap, $actor['caps'], true)) continue;
            $fail('forbidden capability absent ' . $cap . ': ' . $key, !user_can($user, $cap));
        }
    }
};
$exerciseGuards = static function () use ($fail): void {
    wp_set_current_user(1);
    $fail('real reschedule guard runs', LessonRescheduleSystemActor::run(static fn() => true) === true);
    $fail('real replacement guard runs', LessonReplacementSystemActor::run(static fn() => true) === true);
    $fail('real calendar guard runs', LessonRescheduleCalendarActor::run(static fn() => true) === true);
    $fail('real guards restore current user', get_current_user_id() === 1);
};
$expectGuardError = static function (callable $call, string $code) use ($fail): void {
    $caught = null;
    try { $call(); } catch (Throwable $error) { $caught = $error; }
    $fail('guard refused with ' . $code, $caught instanceof RuntimeException && $caught->getMessage() === $code);
};
$assertRollbackClean = static function (string $name, array $baseline) use ($fail, $options): void {
    $fail($name . ' rolled back all state', dzn_unit_state() === $baseline);
    $fail($name . ' left old options', (int) get_option($options['reschedule'], 0) === 1 && (int) get_option($options['replacement'], 0) === 1 && (int) get_option($options['calendar'], 0) === 1);
    $fail($name . ' released advisory lock', $GLOBALS['wpdb']->lock_held === false);
};

// 1. Real guard classes reject the overprivileged production-like administrator.
dzn_unit_reset();
wp_set_current_user(1);
$expectGuardError(static fn() => LessonRescheduleSystemActor::run(static fn() => true), 'reschedule_system_actor_invalid');
$expectGuardError(static fn() => LessonReplacementSystemActor::run(static fn() => true), 'replacement_system_actor_invalid');
$expectGuardError(static fn() => LessonRescheduleCalendarActor::run(static fn() => true), 'reschedule_calendar_actor_invalid');

// 2. Fresh provisioning, exact bound state and all three real guards; existing admin untouched.
$adminBefore = $GLOBALS['wp_users'][1];
$fresh = dzn_provision_reschedule_actors_run();
$fail('fresh provisioning status', ($fresh['status'] ?? '') === 'provisioned' && ($fresh['changed'] ?? false) === true);
$fail('fresh provisioning booleans', ($fresh['reschedule_valid'] ?? false) === true && ($fresh['replacement_valid'] ?? false) === true && ($fresh['calendar_valid'] ?? false) === true && ($fresh['actors_distinct'] ?? false) === true && ($fresh['guard_rules_valid'] ?? false) === true);
$assertBound();
$fail('old admin account unchanged', $GLOBALS['wp_users'][1] === $adminBefore);
$fail('cache flushed after commit', $GLOBALS['wp_cache_flushes'] > 0);
$fail('auto reconnect disabled during transaction and restored afterwards', $GLOBALS['wpdb']->observed_reconnect_retries === 0);
$reconnectProp = new ReflectionProperty($GLOBALS['wpdb'], 'reconnect_retries');
$reconnectProp->setAccessible(true);
$fail('wpdb reconnect_retries restored after provisioning', $reconnectProp->getValue($GLOBALS['wpdb']) === 5);
$exerciseGuards();
$fail('old admin account unchanged after guards', $GLOBALS['wp_users'][1] === $adminBefore);

// 3. Idempotent replay performs no write/transaction and preserves state.
$before = dzn_unit_state();
$startsBefore = $GLOBALS['wpdb']->transaction_starts;
$replay = dzn_provision_reschedule_actors_run();
$fail('replay status already_provisioned', ($replay['status'] ?? '') === 'already_provisioned' && ($replay['changed'] ?? false) === false);
$fail('replay state unchanged', dzn_unit_state() === $before);
$fail('replay starts no transaction', $GLOBALS['wpdb']->transaction_starts === $startsBefore);
$fail('replay releases advisory lock', $GLOBALS['wpdb']->lock_held === false);

// 4. Failure injections at each write boundary roll back and retry converges.
$scenarios = array(
    'creation' => array('set' => array('create_login' => 'dzn-replacement-actor'), 'reason' => 'dedicated_actor_user_creation_failed'),
    'grant' => array('set' => array('cap_calls' => 1), 'reason' => 'dedicated_actor_user_verification_failed'),
    'marker' => array('set' => array('marker' => true), 'reason' => 'dedicated_actor_marker_failed'),
    'commit' => array('set' => array('commit' => true), 'reason' => 'transaction_commit_failed'),
    'lock' => array('set' => array('lock' => true), 'reason' => 'provisioning_lock_unavailable'),
    'lock_owner' => array('set' => array('lock_owner' => true), 'reason' => 'provisioning_lock_unavailable'),
    'storage' => array('set' => array('engine' => 'MyISAM'), 'reason' => 'transactional_storage_unavailable'),
    'persistent_cache' => array('set' => array('ext_cache' => true), 'reason' => 'persistent_object_cache_unsupported'),
);
foreach ($options as $key => $option) {
    $scenarios['option_' . $key] = array('set' => array('option' => $option), 'reason' => 'actor_option_bind_failed');
}
foreach ($scenarios as $name => $scenario) {
    dzn_unit_reset();
    $baseline = dzn_unit_state();
    foreach ($scenario['set'] as $flag => $value) $GLOBALS['wp_unit_fail'][$flag] = $value;
    $failed = dzn_provision_reschedule_actors_run();
    $fail($name . ' returns expected refusal reason', ($failed['status'] ?? '') === 'refused' && ($failed['reason'] ?? '') === $scenario['reason']);
    $assertRollbackClean($name, $baseline);
    $fail($name . ' preserves admin account', $GLOBALS['wp_users'][1] === $baseline['users'][1]);
    dzn_unit_reset();
    $retry = dzn_provision_reschedule_actors_run();
    $fail($name . ' retry converges', ($retry['status'] ?? '') === 'provisioned' && ($retry['changed'] ?? false) === true);
    $assertBound();
    $exerciseGuards();
}

// 4b. Uncertain commit outcome is distinguished from confirmed rollback.
dzn_unit_reset();
$GLOBALS['wp_unit_fail']['commit'] = true;
$GLOBALS['wp_unit_fail']['commit_connection_change'] = true;
$uncertain = dzn_provision_reschedule_actors_run();
$fail('uncertain commit outcome reported distinctly', ($uncertain['status'] ?? '') === 'refused' && ($uncertain['reason'] ?? '') === 'commit_outcome_uncertain');
$fail('uncertain commit releases advisory lock', $GLOBALS['wpdb']->lock_held === false);
$reconnectProp = new ReflectionProperty($GLOBALS['wpdb'], 'reconnect_retries');
$reconnectProp->setAccessible(true);
$fail('reconnect_retries restored after uncertain commit', $reconnectProp->getValue($GLOBALS['wpdb']) === 5);
dzn_unit_reset();
$retryAfterUncertain = dzn_provision_reschedule_actors_run();
$fail('fresh retry after uncertain commit converges', ($retryAfterUncertain['status'] ?? '') === 'provisioned');
$assertBound();
$exerciseGuards();

// 5. Subscriber role drift and extra capabilities are refused without writes.
dzn_unit_reset();
$GLOBALS['wp_role_caps']['edit_posts'] = true;
$baseline = dzn_unit_state();
$drift = dzn_provision_reschedule_actors_run();
$fail('subscriber role drift refused', ($drift['status'] ?? '') === 'refused' && ($drift['reason'] ?? '') === 'subscriber_role_capability_drift');
$assertRollbackClean('role drift', $baseline);
dzn_unit_reset();
$GLOBALS['wp_users'][9] = array('ID' => 9, 'user_login' => 'dzn-reschedule-actor', 'user_email' => 'dzn-reschedule-actor@dzn.invalid', 'role' => 'subscriber', 'user_status' => 0, 'caps' => array('dzn_manage_canonical_lesson_schedules' => true, 'edit_posts' => true));
$GLOBALS['wp_usermeta'][9] = array('dzn_service_actor' => 'reschedule-v1');
$baseline = dzn_unit_state();
$extra = dzn_provision_reschedule_actors_run();
$fail('extra existing capability refused', ($extra['status'] ?? '') === 'refused' && ($extra['reason'] ?? '') === 'dedicated_actor_user_unusable');
$assertRollbackClean('extra capability', $baseline);

// 6. Unmarked reserved login is not adopted; marked valid login is reused; email conflict refused.
dzn_unit_reset();
$GLOBALS['wp_users'][9] = array('ID' => 9, 'user_login' => 'dzn-calendar-actor', 'user_email' => 'other@example.test', 'role' => 'subscriber', 'user_status' => 0, 'caps' => array('dzn_manage_provider_integrations' => true));
$baseline = dzn_unit_state();
$unmarked = dzn_provision_reschedule_actors_run();
$fail('unmarked reserved login refused', ($unmarked['status'] ?? '') === 'refused' && ($unmarked['reason'] ?? '') === 'dedicated_actor_user_unusable');
$assertRollbackClean('unmarked login', $baseline);

dzn_unit_reset();
$GLOBALS['wp_users'][2] = array('ID' => 2, 'user_login' => 'dzn-reschedule-actor', 'user_email' => 'dzn-reschedule-actor@dzn.invalid', 'role' => 'subscriber', 'user_status' => 0, 'caps' => array('dzn_manage_canonical_lesson_schedules' => true));
$GLOBALS['wp_usermeta'][2] = array('dzn_service_actor' => 'reschedule-v1');
$GLOBALS['next_user_id'] = 3;
$reuse = dzn_provision_reschedule_actors_run();
$fail('marked reschedule user reused', ($reuse['status'] ?? '') === 'provisioned' && (int) get_option($options['reschedule'], 0) === 2);
$assertBound();
$exerciseGuards();

dzn_unit_reset();
$GLOBALS['wp_users'][9] = array('ID' => 9, 'user_login' => 'other-user', 'user_email' => 'dzn-replacement-actor@dzn.invalid', 'role' => 'subscriber', 'user_status' => 0, 'caps' => array());
$baseline = dzn_unit_state();
$emailConflict = dzn_provision_reschedule_actors_run();
$fail('email conflict refused', ($emailConflict['status'] ?? '') === 'refused' && ($emailConflict['reason'] ?? '') === 'dedicated_actor_email_conflict');
$assertRollbackClean('email conflict', $baseline);

// 7. Evidence validation keeps only closed schema/validated fields/fixed codes.
$evidenceScript = __DIR__ . '/provision-production-reschedule-actors-evidence.sh';
$runEvidence = static function (string $raw, int $status) use ($evidenceScript): array {
    $tmp = tempnam(sys_get_temp_dir(), 'dzn-evidence-');
    file_put_contents($tmp, $raw);
    $lines = array();
    $code = 0;
    exec('bash ' . escapeshellarg($evidenceScript) . ' ' . $status . ' < ' . escapeshellarg($tmp) . ' 2>&1', $lines, $code);
    unlink($tmp);
    return array('code' => $code, 'text' => implode("\n", $lines));
};
$successOutcome = '{"status":"provisioned","reschedule_configured":true,"reschedule_valid":true,"replacement_configured":true,"replacement_valid":true,"calendar_configured":true,"calendar_valid":true,"actors_distinct":true,"guard_rules_valid":true,"changed":true}';
$backup = 'MUTATION_BACKUP ok file=pre-x.sql.gz sha256=' . str_repeat('a', 64) . ' bytes=70000';
$success = $runEvidence("RESCHEDULE_ACTORS_PROVISION={$successOutcome}\n{$backup}\nSECRET_TOKEN=do-not-upload\n", 0);
$fail('success evidence validated', $success['code'] === 0 && str_contains($success['text'], 'PROVISION_EXIT_STATUS=0') && str_contains($success['text'], 'RESCHEDULE_ACTORS_PROVISION=') && str_contains($success['text'], 'MUTATION_BACKUP ok sha256=' . str_repeat('a', 64) . ' bytes=70000'));
$fail('success evidence drops raw/unlisted fields', !str_contains($success['text'], 'SECRET_TOKEN') && !str_contains($success['text'], 'do-not-upload') && !str_contains($success['text'], 'pre-x.sql.gz'));
$fail('success evidence has no errors', !str_contains($success['text'], 'EVIDENCE_ERROR='));
$missingOutcome = $runEvidence($backup . "\n", 0);
$fail('missing success outcome invalid', $missingOutcome['code'] !== 0 && str_contains($missingOutcome['text'], 'EVIDENCE_ERROR=missing_outcome'));
$duplicate = $runEvidence("RESCHEDULE_ACTORS_PROVISION={$successOutcome}\nRESCHEDULE_ACTORS_PROVISION={$successOutcome}\n{$backup}\n", 0);
$fail('duplicate outcome invalid', $duplicate['code'] !== 0 && str_contains($duplicate['text'], 'EVIDENCE_ERROR=duplicate_outcome'));
$missingBackup = $runEvidence("RESCHEDULE_ACTORS_PROVISION={$successOutcome}\n", 0);
$fail('missing backup proof invalid', $missingBackup['code'] !== 0 && str_contains($missingBackup['text'], 'EVIDENCE_ERROR=missing_backup_proof'));
$badOutcome = $runEvidence("RESCHEDULE_ACTORS_PROVISION={$successOutcome}EXTRA-SECRET\n{$backup}\n", 0);
$fail('unexpected outcome suffix rejected', $badOutcome['code'] !== 0 && str_contains($badOutcome['text'], 'EVIDENCE_ERROR=invalid_outcome') && !str_contains($badOutcome['text'], 'EXTRA-SECRET'));
$badBackup = $runEvidence("RESCHEDULE_ACTORS_PROVISION={$successOutcome}\n{$backup} EXTRA-SECRET\n", 0);
$fail('unexpected backup suffix ignored and success refused', $badBackup['code'] !== 0 && str_contains($badBackup['text'], 'EVIDENCE_ERROR=missing_backup_proof') && !str_contains($badBackup['text'], 'EXTRA-SECRET'));
$refusal = $runEvidence('RESCHEDULE_ACTORS_PROVISION={"status":"refused","reason":"provisioning_lock_unavailable"}' . "\n", 1);
$fail('refusal evidence validated', $refusal['code'] === 0 && str_contains($refusal['text'], 'PROVISION_EXIT_STATUS=1') && str_contains($refusal['text'], '"reason":"provisioning_lock_unavailable"'));
$unknownReason = $runEvidence('RESCHEDULE_ACTORS_PROVISION={"status":"refused","reason":"SECRET-REASON"}' . "\n", 1);
$fail('unknown refusal reason rejected/sanitized', $unknownReason['code'] !== 0 && !str_contains($unknownReason['text'], 'SECRET-REASON') && str_contains($unknownReason['text'], 'EVIDENCE_ERROR=invalid_outcome'));
$guardFailure = $runEvidence("FAIL  malicious do-not-upload\n", 1);
$fail('guard failure mapped to fixed code', $guardFailure['code'] === 0 && str_contains($guardFailure['text'], 'GUARD_REFUSAL=other_failure') && !str_contains($guardFailure['text'], 'do-not-upload'));
$emptyFailure = $runEvidence("untrusted ssh text do-not-upload\n", 1);
$fail('missing failure evidence invalid/sanitized', $emptyFailure['code'] !== 0 && str_contains($emptyFailure['text'], 'EVIDENCE_ERROR=missing_failure_evidence') && !str_contains($emptyFailure['text'], 'do-not-upload'));
$preConnect = $runEvidence("ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out\n", 255);
$fail('confirmed pre-connect transport classified without raw text', $preConnect['code'] === 0 && str_contains($preConnect['text'], 'PROVISION_EXIT_STATUS=255') && str_contains($preConnect['text'], 'TRANSPORT_FAILURE=confirmed_pre_connect') && !str_contains($preConnect['text'], 'EVIDENCE_ERROR=') && !str_contains($preConnect['text'], 'Connection timed out'));
$ambiguousTransport = $runEvidence("kex_exchange_identification: read: Connection reset by peer\n", 255);
$fail('ambiguous transport failure classified but invalid/sanitized', $ambiguousTransport['code'] !== 0 && str_contains($ambiguousTransport['text'], 'TRANSPORT_FAILURE=ambiguous_transport_failure') && str_contains($ambiguousTransport['text'], 'EVIDENCE_ERROR=missing_failure_evidence') && !str_contains($ambiguousTransport['text'], 'Connection reset'));
$mixedTransport = $runEvidence("ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out\nremote-secret do-not-upload\n", 255);
$fail('confirmed pre-connect plus unexpected output must stay ambiguous', $mixedTransport['code'] !== 0 && str_contains($mixedTransport['text'], 'TRANSPORT_FAILURE=ambiguous_transport_failure') && !str_contains($mixedTransport['text'], 'confirmed_pre_connect') && !str_contains($mixedTransport['text'], 'do-not-upload'));
$remoteBackupThenTimeout = $runEvidence("{$backup}\nssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out\n", 255);
$fail('a backup proof prevents pre-connect classification', $remoteBackupThenTimeout['code'] !== 0 && !str_contains($remoteBackupThenTimeout['text'], 'TRANSPORT_FAILURE='));
$successWithGuard = $runEvidence("RESCHEDULE_ACTORS_PROVISION={$successOutcome}\n{$backup}\nFAIL  protected mutation attestation token is invalid\n", 0);
$fail('guard failure cannot pass success evidence', $successWithGuard['code'] !== 0 && str_contains($successWithGuard['text'], 'EVIDENCE_ERROR=unexpected_guard_failure'));

echo "reschedule actor provisioning unit passed\n";
