<?php
/**
 * Disposable WordPress/MariaDB proof for ORP-SEC-013 least-privilege reschedule actor provisioning.
 *
 * Synthetic local data only. Runs the provisioning payload against real WordPress users,
 * capabilities, options, transactions, advisory locks and the three real actor guard classes.
 */
$mode = getenv('DZN_RESCHEDULE_ACTOR_PROVISIONING_RUNTIME');
if (!in_array($mode, array('authority', 'connection_loss_attempt', 'connection_loss_verify'), true)
    || !defined('WP_CLI') || !WP_CLI
    || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Reschedule actor provisioning runtime refused.\n");
    exit(1);
}

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/user.php';
if (!defined('DZN_PROVISION_RESCHEDULE_ACTORS_LIBRARY')) define('DZN_PROVISION_RESCHEDULE_ACTORS_LIBRARY', true);
$payload = dirname(__DIR__, 2) . '/deployment/qa/provision-production-reschedule-actors.php';
if (!is_file($payload)) {
    fwrite(STDERR, "Reschedule actor provisioning payload is unavailable.\n");
    exit(1);
}
require_once $payload;

use Delnavazan\Platform\Core\Application\LessonReplacementSystemActor;
use Delnavazan\Platform\Core\Application\LessonRescheduleSystemActor;
use Delnavazan\Platform\Integrations\LessonRescheduleCalendarActor;

function dzn_rap_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('Reschedule actor provisioning runtime failed: ' . $message);
}
function dzn_rap_expected(callable $call, string $expected, string $message): void {
    $caught = null;
    try { $call(); } catch (Throwable $error) { $caught = $error; }
    dzn_rap_assert($caught instanceof RuntimeException, $message . ' was accepted');
    dzn_rap_assert($caught->getMessage() === $expected, $message . ' failed with unexpected error: ' . $caught->getMessage());
}
function dzn_rap_db_connection(): mysqli {
    $host = defined('DB_HOST') ? (string) DB_HOST : (string) getenv('WORDPRESS_DB_HOST');
    $user = defined('DB_USER') ? (string) DB_USER : (string) getenv('WORDPRESS_DB_USER');
    $pass = defined('DB_PASSWORD') ? (string) DB_PASSWORD : (string) getenv('WORDPRESS_DB_PASSWORD');
    $name = defined('DB_NAME') ? (string) DB_NAME : (string) getenv('WORDPRESS_DB_NAME');
    $port = 3306;
    if (str_contains($host, ':')) {
        [$host, $portText] = explode(':', $host, 2);
        if (ctype_digit($portText)) $port = (int) $portText;
    }
    $conn = @new mysqli($host, $user, $pass, $name, $port);
    if ($conn->connect_errno) throw new RuntimeException('runtime database second connection failed');
    return $conn;
}

$options = array(
    'reschedule' => 'dzn_reschedule_system_user_id',
    'replacement' => 'dzn_replacement_system_user_id',
    'calendar' => 'dzn_reschedule_calendar_system_user_id',
);
$logins = array('dzn-reschedule-actor', 'dzn-replacement-actor', 'dzn-calendar-actor');
$expectedActors = array(
    'reschedule' => array('login' => 'dzn-reschedule-actor', 'marker' => 'reschedule-v1', 'caps' => array('dzn_manage_canonical_lesson_schedules')),
    'replacement' => array('login' => 'dzn-replacement-actor', 'marker' => 'replacement-v1', 'caps' => array('dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules')),
    'calendar' => array('login' => 'dzn-calendar-actor', 'marker' => 'calendar-v1', 'caps' => array('dzn_manage_provider_integrations')),
);

$adminState = static function () use ($wpdb): array {
    $admin = get_userdata(1);
    return array(
        'roles' => array_values((array) ($admin ? $admin->roles : array())),
        'caps' => get_user_meta(1, $wpdb->get_blog_prefix() . 'capabilities', true),
        'meta' => $wpdb->get_results("SELECT meta_key,meta_value FROM {$wpdb->usermeta} WHERE user_id=1 ORDER BY meta_key", ARRAY_A),
    );
};
$snapshot = static function () use ($wpdb, $options): array {
    $users = $wpdb->get_results("SELECT ID,user_login,user_email FROM {$wpdb->users} ORDER BY ID", ARRAY_A);
    $meta = $wpdb->get_results("SELECT user_id,meta_key,meta_value FROM {$wpdb->usermeta} ORDER BY user_id,meta_key", ARRAY_A);
    $actorOptions = array();
    foreach ($options as $option) {
        $actorOptions[$option] = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $option));
    }
    return array('users' => $users, 'meta' => $meta, 'options' => $actorOptions);
};
$reset = static function () use ($logins, $options): void {
    foreach ($logins as $login) {
        $user = get_user_by('login', $login);
        if ($user instanceof WP_User) wp_delete_user((int) $user->ID);
    }
    foreach ($options as $option) update_option($option, 1, false);
    $GLOBALS['wpdb']->last_error = '';
    wp_cache_flush();
};
$assertAdminUnchanged = static function (array $before) use ($adminState): void {
    dzn_rap_assert($adminState() === $before, 'existing administrator account state must remain unchanged');
};

if ($mode === 'connection_loss_attempt') {
    $injection = (string) (getenv('DZN_RESCHEDULE_ACTOR_CONNECTION_LOSS_INJECTION') ?: 'kill');
    if (!in_array($injection, array('kill', 'skip', 'fail', 'unreached'), true)) exit(2);
    $markerPath = '/var/www/html/.dzn-reschedule-connection-loss-marker.json';
    @unlink($markerPath);
    $reset();
    $provId = (int) $GLOBALS['wpdb']->get_var('SELECT CONNECTION_ID()');
    dzn_rap_assert($provId > 0, 'provisioning session id must be readable');
    $usersInserted = 0;
    $markersWritten = 0;
    $handled = false;
    $killed = false;
    $filter = static function ($query) use (&$usersInserted, &$markersWritten, &$handled, &$killed, $provId, $injection, $markerPath) {
        $query = (string) $query;
        if (preg_match('/^\s*INSERT\s+INTO\s+`?[^`\s]*users`?\s/i', $query)) $usersInserted++;
        if (preg_match('/^\s*(INSERT\s+INTO|UPDATE)\s+`?[^`\s]*usermeta`?/i', $query) && str_contains($query, 'dzn_service_actor')) $markersWritten++;
        if ($injection !== 'unreached' && !$handled && preg_match('/^\s*(INSERT\s+INTO|UPDATE)\s+`?[^`\s]*options`?/i', $query) && str_contains($query, 'dzn_reschedule_system_user_id')) {
            $handled = true;
            $marker = array(
                'stage' => 'injection_failed', 'kill_success' => false, 'target_query_matched' => true,
                'users_inserted' => $usersInserted, 'markers_written' => $markersWritten,
                'returned_after_injection' => false,
            );
            if ($injection === 'skip') {
                $marker['stage'] = 'skipped';
            } elseif ($injection === 'kill') {
                if ($usersInserted >= 3 && $markersWritten >= 3) {
                    try {
                        $adminConn = dzn_rap_db_connection();
                        $killResult = $adminConn->query('KILL ' . $provId);
                        $adminConn->close();
                        if ($killResult === true) {
                            $killed = true;
                            $marker['stage'] = 'killed';
                            $marker['kill_success'] = true;
                        }
                    } catch (Throwable $error) {
                        $marker['stage'] = 'injection_failed';
                    }
                } else {
                    $marker['stage'] = 'wrong_boundary';
                }
            }
            @file_put_contents($markerPath, json_encode($marker, JSON_UNESCAPED_SLASHES));
            return $query;
        }
        return $query;
    };
    add_filter('query', $filter, 1, 1);
    $result = dzn_provision_reschedule_actors_run();
    remove_filter('query', $filter, 1);
    $marker = json_decode((string) @file_get_contents($markerPath), true);
    if (!is_array($marker)) $marker = array('stage' => 'never_reached', 'kill_success' => false, 'target_query_matched' => false, 'users_inserted' => $usersInserted, 'markers_written' => $markersWritten);
    $marker['returned_after_injection'] = true;
    $marker['result_status'] = is_array($result) ? (string) ($result['status'] ?? 'unknown') : 'none';
    $marker['result_reason'] = is_array($result) && isset($result['reason']) ? (string) $result['reason'] : null;
    @file_put_contents($markerPath, json_encode($marker, JSON_UNESCAPED_SLASHES));
    exit(2);
}
if ($mode === 'connection_loss_verify') {
    foreach ($logins as $login) dzn_rap_assert(!(get_user_by('login', $login) instanceof WP_User), 'connection loss must not leave dedicated actor user: ' . $login);
    foreach ($options as $option) dzn_rap_assert((int) get_option($option, 0) === 1, 'connection loss must leave old option unchanged: ' . $option);
    $userCount = (int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->users}");
    dzn_rap_assert($userCount === 1, 'connection loss must roll back every provisional user');
    $markerCount = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->usermeta} WHERE meta_key=%s", 'dzn_service_actor'));
    dzn_rap_assert($markerCount === 0, 'connection loss must leave no ownership marker rows');
    $retry = dzn_provision_reschedule_actors_run();
    dzn_rap_assert(($retry['status'] ?? '') === 'provisioned' && ($retry['changed'] ?? false) === true, 'clean retry after connection loss must converge');
    echo "reschedule_actor_connection_loss_retry=provisioned\n";
    exit(0);
}
$assertBound = static function () use ($options, $expectedActors): void {
    $ids = array();
    foreach ($options as $key => $option) $ids[$key] = (int) get_option($option, 0);
    dzn_rap_assert(count(array_unique(array_values($ids))) === 3, 'all three actor options must bind distinct users');
    foreach ($ids as $id) dzn_rap_assert($id > 1, 'actor options must not remain bound to the administrator or zero');
    foreach ($expectedActors as $key => $actor) {
        $id = $ids[$key];
        $user = get_user_by('id', $id);
        dzn_rap_assert($user instanceof WP_User && (int) $user->user_status === 0, 'dedicated actor user must be active: ' . $key);
        $user->get_role_caps();
        dzn_rap_assert(array_values(array_unique(array_map('strval', (array) $user->roles))) === array('subscriber'), 'dedicated actor must be subscriber-only: ' . $key);
        dzn_rap_assert((string) get_user_meta($id, 'dzn_service_actor', true) === $actor['marker'], 'dedicated actor ownership marker must match: ' . $key);
        dzn_rap_assert(!empty($user->allcaps['subscriber']), 'real WordPress allcaps must contain subscriber membership key: ' . $key);
        foreach ($actor['caps'] as $cap) dzn_rap_assert(user_can($user, $cap), 'dedicated actor missing capability ' . $cap . ': ' . $key);
        foreach (array('manage_options', 'dzn_manage_provider_integrations', 'dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules') as $cap) {
            if (in_array($cap, $actor['caps'], true)) continue;
            dzn_rap_assert(!user_can($user, $cap), 'dedicated actor has forbidden capability ' . $cap . ': ' . $key);
        }
        $allowed = array('read' => true, 'level_0' => true);
        foreach ($actor['caps'] as $cap) $allowed[$cap] = true;
        foreach ((array) $user->allcaps as $cap => $granted) {
            if (!$granted) continue;
            $cap = (string) $cap;
            if ($cap === 'subscriber') continue;
            dzn_rap_assert(isset($allowed[$cap]), 'dedicated actor has an unexpected effective capability ' . $cap . ': ' . $key);
        }
    }
};
$writeQueries = static function (array $queries): array {
    return array_values(array_filter($queries, static fn($query) => preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE|RENAME)\b/i', (string) $query) === 1));
};
$exerciseGuards = static function () {
    wp_set_current_user(1);
    dzn_rap_assert(LessonRescheduleSystemActor::run(static fn() => true) === true, 'real reschedule actor guard must execute');
    dzn_rap_assert(LessonReplacementSystemActor::run(static fn() => true) === true, 'real replacement actor guard must execute');
    dzn_rap_assert(LessonRescheduleCalendarActor::run(static fn() => true) === true, 'real calendar actor guard must execute');
    dzn_rap_assert(get_current_user_id() === 1, 'actor guards must restore the previous user');
};

$freshAdmin = $adminState();
dzn_rap_assert((string) get_option('dzn_platform_schema_version') === (string) DZN_PLATFORM_SCHEMA_VERSION, 'fresh install must be at the current schema');
dzn_rap_assert(get_role('subscriber')->has_cap('read') && get_role('subscriber')->has_cap('level_0'), 'subscriber role must have the fixed baseline capabilities');
dzn_rap_assert(!wp_using_ext_object_cache(), 'disposable runtime must exercise the refused-persistent-cache precondition as false');

// Reproduce production state: all three actor options point at the overprivileged administrator.
$reset();
wp_set_current_user(1);
dzn_rap_expected(static fn() => LessonRescheduleSystemActor::run(static fn() => true), 'reschedule_system_actor_invalid', 'overprivileged reschedule actor');
dzn_rap_expected(static fn() => LessonReplacementSystemActor::run(static fn() => true), 'replacement_system_actor_invalid', 'overprivileged replacement actor');
dzn_rap_expected(static fn() => LessonRescheduleCalendarActor::run(static fn() => true), 'reschedule_calendar_actor_invalid', 'overprivileged calendar actor');

// A second connection holding the advisory lock must refuse provisioning without writes.
$lockConn = dzn_rap_db_connection();
$lockResult = $lockConn->query("SELECT GET_LOCK('dzn_reschedule_actors_provisioning', 0)");
$lockRow = $lockResult ? $lockResult->fetch_row() : null;
dzn_rap_assert(is_array($lockRow) && (int) $lockRow[0] === 1, 'second connection must hold the provisioning advisory lock for contention proof');
$lockBaseline = $snapshot();
$lockBlocked = dzn_provision_reschedule_actors_run();
$lockConn->query("SELECT RELEASE_LOCK('dzn_reschedule_actors_provisioning')");
$lockConn->close();
dzn_rap_assert(($lockBlocked['status'] ?? '') === 'refused' && ($lockBlocked['reason'] ?? '') === 'provisioning_lock_unavailable', 'second-session advisory lock must refuse provisioning');
dzn_rap_assert($snapshot() === $lockBaseline, 'held advisory lock refusal must not write');

// Fresh provisioning and all three real guards.
$fresh = dzn_provision_reschedule_actors_run();
dzn_rap_assert(($fresh['status'] ?? '') === 'provisioned' && ($fresh['changed'] ?? false) === true, 'fresh provisioning must report provisioned/changed');
dzn_rap_assert(($fresh['reschedule_valid'] ?? false) === true && ($fresh['replacement_valid'] ?? false) === true && ($fresh['calendar_valid'] ?? false) === true && ($fresh['actors_distinct'] ?? false) === true && ($fresh['guard_rules_valid'] ?? false) === true, 'fresh provisioning booleans must all be true');
$assertBound();
$assertAdminUnchanged($freshAdmin);
$exerciseGuards();
$assertAdminUnchanged($freshAdmin);

// Idempotent read-only replay: no transaction, no write query and identical state.
$beforeReplay = $snapshot();
$queries = array();
$logger = static function ($query) use (&$queries) { $queries[] = (string) $query; return $query; };
add_filter('query', $logger, 1, 1);
$replay = dzn_provision_reschedule_actors_run();
remove_filter('query', $logger, 1);
dzn_rap_assert(($replay['status'] ?? '') === 'already_provisioned' && ($replay['changed'] ?? false) === false, 'replay must report already_provisioned/changed=false');
dzn_rap_assert($snapshot() === $beforeReplay, 'read-only replay must not change users, usermeta or actor options');
dzn_rap_assert($writeQueries($queries) === array(), 'read-only replay must emit no write queries: ' . implode(' | ', $writeQueries($queries)));
dzn_rap_assert($writeQueries($queries) === array() && count(array_filter($queries, static fn($query) => stripos((string) $query, 'START TRANSACTION') !== false)) === 0, 'read-only replay must not start a transaction');
$assertAdminUnchanged($freshAdmin);

// Pre-existing unmarked reserved login is never adopted and writes nothing.
$reset();
$unmarkedId = wp_insert_user(array('user_login' => 'dzn-calendar-actor', 'user_pass' => wp_generate_password(32, true, true), 'user_email' => 'dzn-calendar-actor@dzn.invalid', 'display_name' => 'Unverified', 'role' => 'subscriber'));
dzn_rap_assert(!is_wp_error($unmarkedId), 'unmarked fixture user must be created');
$unmarked = get_user_by('id', (int) $unmarkedId);
$unmarked->add_cap('dzn_manage_provider_integrations');
wp_cache_flush();
$unmarkedBaseline = $snapshot();
$unmarkedResult = dzn_provision_reschedule_actors_run();
dzn_rap_assert(($unmarkedResult['status'] ?? '') === 'refused' && ($unmarkedResult['reason'] ?? '') === 'dedicated_actor_user_unusable', 'unmarked reserved login must be refused as unusable');
dzn_rap_assert($snapshot() === $unmarkedBaseline, 'unmarked reserved login refusal must not write');
$assertAdminUnchanged($freshAdmin);

// Failure injections: each must roll back and leave original state; the retry must converge.
$failures = array(
    'creation' => array(
        'install' => static function () {
            $filter = static fn($login) => $login === 'dzn-replacement-actor' ? '' : $login;
            add_filter('pre_user_login', $filter, 10, 1);
            return static function () use ($filter) { remove_filter('pre_user_login', $filter, 10); };
        },
        'reason' => 'dedicated_actor_user_creation_failed',
    ),
    'grant' => array(
        'install' => static function () {
            $filter = static function ($check, $objectId, $metaKey, $metaValue, $prevValue) {
                return $metaKey === $GLOBALS['wpdb']->get_blog_prefix() . 'capabilities' ? false : $check;
            };
            add_filter('update_user_metadata', $filter, 10, 5);
            return static function () use ($filter) { remove_filter('update_user_metadata', $filter, 10); };
        },
        'reason' => 'dedicated_actor_user_verification_failed',
    ),
    'marker' => array(
        'install' => static function () {
            $filter = static fn($check, $objectId, $metaKey, $metaValue, $prevValue) => $metaKey === 'dzn_service_actor' ? false : $check;
            add_filter('update_user_metadata', $filter, 10, 5);
            return static function () use ($filter) { remove_filter('update_user_metadata', $filter, 10); };
        },
        'reason' => 'dedicated_actor_marker_failed',
    ),
    'commit' => array(
        'install' => static function () {
            $GLOBALS['wpdb']->suppress_errors(true);
            $filter = static function ($query) {
                return trim((string) $query) === 'COMMIT' ? 'THIS IS NOT VALID SQL FOR THE PROVISIONING FIXTURE' : $query;
            };
            add_filter('query', $filter, 10, 1);
            return static function () use ($filter) {
                remove_filter('query', $filter, 10);
                $GLOBALS['wpdb']->suppress_errors(false);
                $GLOBALS['wpdb']->last_error = '';
            };
        },
        'reason' => 'transaction_commit_failed',
    ),
    'lock' => array(
        'install' => static function () {
            $filter = static fn($query) => str_contains((string) $query, 'GET_LOCK') ? 'SELECT 0' : $query;
            add_filter('query', $filter, 10, 1);
            return static function () use ($filter) { remove_filter('query', $filter, 10); };
        },
        'reason' => 'provisioning_lock_unavailable',
    ),
);
foreach ($options as $key => $option) {
    $failures['option_' . $key] = array(
        'install' => static function () use ($option) {
            $filter = static function ($value, $oldValue, $optionName) use ($option) {
                return $optionName === $option ? $oldValue : $value;
            };
            add_filter('pre_update_option_' . $option, $filter, 10, 3);
            return static function () use ($filter, $option) { remove_filter('pre_update_option_' . $option, $filter, 10); };
        },
        'reason' => 'actor_option_bind_failed',
    );
}
foreach ($failures as $name => $failure) {
    $reset();
    $baseline = $snapshot();
    $remove = ($failure['install'])();
    $failed = dzn_provision_reschedule_actors_run();
    $remove();
    dzn_rap_assert(($failed['status'] ?? '') === 'refused' && ($failed['reason'] ?? '') === $failure['reason'], $name . ' failure must return refusal reason ' . $failure['reason'] . ', got ' . json_encode($failed));
    dzn_rap_assert($snapshot() === $baseline, $name . ' failure must roll back all users, capabilities, markers and option bindings');
    dzn_rap_assert((int) get_option($options['reschedule'], 0) === 1 && (int) get_option($options['replacement'], 0) === 1 && (int) get_option($options['calendar'], 0) === 1, $name . ' failure must leave the old bindings untouched');
    $assertAdminUnchanged($freshAdmin);
    $retry = dzn_provision_reschedule_actors_run();
    dzn_rap_assert(($retry['status'] ?? '') === 'provisioned' && ($retry['changed'] ?? false) === true, $name . ' retry must converge to provisioned');
    $assertBound();
    $exerciseGuards();
    $assertAdminUnchanged($freshAdmin);
}

// Subscriber role drift (unexpected capability) is refused before writes; removing drift restores readiness.
$reset();
$subscriberRole = get_role('subscriber');
$subscriberRole->add_cap('edit_posts');
wp_cache_flush();
$driftBaseline = $snapshot();
$drift = dzn_provision_reschedule_actors_run();
dzn_rap_assert(($drift['status'] ?? '') === 'refused' && ($drift['reason'] ?? '') === 'subscriber_role_capability_drift', 'subscriber role drift must be refused');
dzn_rap_assert($snapshot() === $driftBaseline, 'subscriber role drift refusal must not write users or options');
$subscriberRole->remove_cap('edit_posts');
wp_cache_flush();
$afterDrift = dzn_provision_reschedule_actors_run();
dzn_rap_assert(($afterDrift['status'] ?? '') === 'provisioned', 'provisioning must succeed after subscriber role drift is removed');
$assertBound();
$assertAdminUnchanged($freshAdmin);

// Existing marked least-privilege user is reused without adopting an unmarked account.
$reset();
$reuseId = wp_insert_user(array('user_login' => 'dzn-reschedule-actor', 'user_pass' => wp_generate_password(32, true, true), 'user_email' => 'dzn-reschedule-actor@dzn.invalid', 'display_name' => 'Delnavazan Reschedule Actor', 'role' => 'subscriber'));
dzn_rap_assert(!is_wp_error($reuseId), 'reusable fixture user must be created');
$reuseUser = get_user_by('id', (int) $reuseId);
$reuseUser->add_cap('dzn_manage_canonical_lesson_schedules');
update_user_meta((int) $reuseId, 'dzn_service_actor', 'reschedule-v1');
wp_cache_flush();
$reuseResult = dzn_provision_reschedule_actors_run();
dzn_rap_assert(($reuseResult['status'] ?? '') === 'provisioned', 'marked valid existing service user must be reused');
dzn_rap_assert((int) get_option($options['reschedule'], 0) === (int) $reuseId, 'reused reschedule service user must retain its binding');
$assertBound();
$assertAdminUnchanged($freshAdmin);

echo "reschedule_actor_provisioning_runtime=pass\n";
