<?php
/**
 * Protected operator-only least-privilege provisioning/rebinding for the reschedule, replacement
 * and calendar system actors (ORP-SEC-013 / ORP-REM-055).
 *
 * Creates or reuses three dedicated subscriber service users with only the capabilities their
 * actor guards permit, then rebinds the three canonical actor options to those users. Existing
 * accounts (including administrator accounts formerly referenced by the options) are never
 * modified, demoted or deleted. The provisioning transaction is serialized with a database
 * advisory lock and is rollback-safe; only fully valid marked service users are ever reused.
 * Output is boolean/status JSON only; no user IDs, logins, emails or passwords are printed.
 */

function dzn_provision_reschedule_actors_run(): array {
    global $wpdb;

    $refused = static fn(string $reason): array => array('status' => 'refused', 'reason' => $reason);
    $safeReason = static function (\Throwable $error): string {
        $message = trim($error->getMessage());
        return preg_match('/^[a-z0-9_]{1,64}$/D', $message) === 1 ? $message : 'unexpected_provisioning_failure';
    };

    if (!function_exists('wp_roles') || !function_exists('wp_insert_user') || !function_exists('update_option') || !function_exists('get_user_meta') || !function_exists('wp_using_ext_object_cache')) {
        return $refused('wordpress_environment_unavailable');
    }
    if (wp_using_ext_object_cache()) return $refused('persistent_object_cache_unsupported');
    if (!is_object($wpdb) || !method_exists($wpdb, 'query') || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'get_results') || !method_exists($wpdb, 'prepare')) {
        return $refused('database_unavailable');
    }
    $guardClasses = array(
        'reschedule' => 'Delnavazan\\Platform\\Core\\Application\\LessonRescheduleSystemActor',
        'replacement' => 'Delnavazan\\Platform\\Core\\Application\\LessonReplacementSystemActor',
        'calendar' => 'Delnavazan\\Platform\\Integrations\\LessonRescheduleCalendarActor',
    );
    foreach ($guardClasses as $guardClass) {
        if (!class_exists($guardClass)) return $refused('actor_guard_unavailable');
    }

    $subscriberRole = wp_roles()->get_role('subscriber');
    if (!$subscriberRole) return $refused('subscriber_role_missing');
    // Fixed baseline: WordPress subscriber carries read + legacy level_0 plus the role-membership
    // key in allcaps. Never trust runtime role grants as the allowlist; reject role drift instead.
    $fixedBaselineCaps = array('read' => true, 'level_0' => true);
    $subscriberRoleCaps = array();
    foreach ((array) $subscriberRole->capabilities as $cap => $enabled) {
        if ($enabled) $subscriberRoleCaps[(string) $cap] = true;
    }
    if (!isset($subscriberRoleCaps['read'])) return $refused('subscriber_role_missing_read');
    foreach ($subscriberRoleCaps as $cap => $enabled) {
        if (!isset($fixedBaselineCaps[$cap])) return $refused('subscriber_role_capability_drift');
    }

    $actors = array(
        'reschedule' => array(
            'option' => 'dzn_reschedule_system_user_id',
            'login' => 'dzn-reschedule-actor',
            'email' => 'dzn-reschedule-actor@dzn.invalid',
            'display_name' => 'Delnavazan Reschedule Actor',
            'marker' => 'reschedule-v1',
            'capabilities' => array('dzn_manage_canonical_lesson_schedules'),
            'forbidden' => array('manage_options', 'dzn_manage_provider_integrations', 'dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_delivery'),
        ),
        'replacement' => array(
            'option' => 'dzn_replacement_system_user_id',
            'login' => 'dzn-replacement-actor',
            'email' => 'dzn-replacement-actor@dzn.invalid',
            'display_name' => 'Delnavazan Replacement Actor',
            'marker' => 'replacement-v1',
            'capabilities' => array('dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules'),
            'forbidden' => array('manage_options', 'dzn_manage_provider_integrations', 'dzn_manage_canonical_lesson_delivery'),
        ),
        'calendar' => array(
            'option' => 'dzn_reschedule_calendar_system_user_id',
            'login' => 'dzn-calendar-actor',
            'email' => 'dzn-calendar-actor@dzn.invalid',
            'display_name' => 'Delnavazan Calendar Actor',
            'marker' => 'calendar-v1',
            'capabilities' => array('dzn_manage_provider_integrations'),
            'forbidden' => array('manage_options', 'dzn_manage_canonical_lesson_schedules', 'dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_delivery'),
        ),
    );

    $freshUser = static function (int $id): ?WP_User {
        if ($id < 1) return null;
        if (function_exists('clean_user_cache')) clean_user_cache($id);
        $user = get_user_by('id', $id);
        if (!$user instanceof WP_User) return null;
        if (method_exists($user, 'get_role_caps')) $user->get_role_caps();
        return $user;
    };

    $validate = static function (?WP_User $user, array $actor) use ($fixedBaselineCaps): array {
        if (!$user instanceof WP_User) {
            return array('valid' => false, 'active' => false, 'subscriber_only' => false, 'missing' => true, 'forbidden' => false, 'extra' => false);
        }
        $roles = array_values(array_unique(array_map('strval', (array) ($user->roles ?? array()))));
        $active = (int) ($user->user_status ?? 0) === 0;
        $subscriberOnly = $roles === array('subscriber');
        $missing = false;
        foreach ($actor['capabilities'] as $cap) {
            if (!user_can($user, (string) $cap)) $missing = true;
        }
        $forbidden = false;
        foreach ($actor['forbidden'] as $cap) {
            if (user_can($user, (string) $cap)) $forbidden = true;
        }
        $allowed = $fixedBaselineCaps;
        foreach ($actor['capabilities'] as $cap) $allowed[(string) $cap] = true;
        $extra = false;
        foreach ((array) ($user->allcaps ?? array()) as $cap => $enabled) {
            if (!$enabled) continue;
            $cap = (string) $cap;
            // WordPress merges the role-membership key into allcaps; it is not a capability.
            if ($subscriberOnly && $cap === 'subscriber') continue;
            if (!isset($allowed[$cap])) { $extra = true; break; }
        }
        return array(
            'valid' => $active && $subscriberOnly && !$missing && !$forbidden && !$extra,
            'active' => $active,
            'subscriber_only' => $subscriberOnly,
            'missing' => $missing,
            'forbidden' => $forbidden,
            'extra' => $extra,
        );
    };

    $evaluate = static function (array $expectedIds) use ($actors, $freshUser, $validate): array {
        $bindings = array();
        $validBindings = array();
        $configuredByKey = array();
        foreach ($actors as $key => $actor) {
            $id = (int) get_option($actor['option'], 0);
            $user = $freshUser($id);
            $validation = $validate($user, $actor);
            $marker = $user instanceof WP_User ? (string) get_user_meta((int) $user->ID, 'dzn_service_actor', true) : '';
            $bindings[$key] = $id;
            $expected = (int) ($expectedIds[$key] ?? 0);
            $configuredByKey[$key] = $expected > 0 && $id === $expected;
            $validBindings[$key] = $validation['valid'] && $marker === $actor['marker'];
        }
        $configured = !in_array(false, $configuredByKey, true) && count($configuredByKey) === 3;
        $distinct = count($bindings) === 3 && count(array_unique(array_values($bindings))) === 3 && !in_array(0, array_values($bindings), true);
        $rescheduleUser = $freshUser((int) get_option($actors['reschedule']['option'], 0));
        $replacementUser = $freshUser((int) get_option($actors['replacement']['option'], 0));
        $calendarUser = $freshUser((int) get_option($actors['calendar']['option'], 0));
        $guardRules = $rescheduleUser instanceof WP_User && $replacementUser instanceof WP_User && $calendarUser instanceof WP_User
            && user_can($rescheduleUser, 'dzn_manage_canonical_lesson_schedules')
            && !user_can($rescheduleUser, 'manage_options')
            && !user_can($rescheduleUser, 'dzn_manage_provider_integrations')
            && user_can($replacementUser, 'dzn_manage_canonical_lessons')
            && user_can($replacementUser, 'dzn_manage_canonical_lesson_schedules')
            && !user_can($replacementUser, 'manage_options')
            && !user_can($replacementUser, 'dzn_manage_provider_integrations')
            && user_can($calendarUser, 'dzn_manage_provider_integrations')
            && !user_can($calendarUser, 'manage_options')
            && !user_can($calendarUser, 'dzn_manage_canonical_lesson_schedules');
        return array('configured' => $configured, 'configuredByKey' => $configuredByKey, 'validBindings' => $validBindings, 'distinct' => $distinct, 'guardRules' => $guardRules);
    };

    $makeResult = static function (array $state, bool $changed) use ($actors): array {
        $allValid = !empty($state['configured']) && !empty($state['distinct']) && !empty($state['guardRules'])
            && !empty($state['validBindings']['reschedule'])
            && !empty($state['validBindings']['replacement'])
            && !empty($state['validBindings']['calendar']);
        return array(
            'status' => $allValid ? ($changed ? 'provisioned' : 'already_provisioned') : 'verification_failed',
            'reschedule_configured' => !empty($state['configuredByKey']['reschedule']),
            'reschedule_valid' => !empty($state['validBindings']['reschedule']),
            'replacement_configured' => !empty($state['configuredByKey']['replacement']),
            'replacement_valid' => !empty($state['validBindings']['replacement']),
            'calendar_configured' => !empty($state['configuredByKey']['calendar']),
            'calendar_valid' => !empty($state['validBindings']['calendar']),
            'actors_distinct' => !empty($state['distinct']),
            'guard_rules_valid' => !empty($state['guardRules']),
            'changed' => $changed,
        );
    };

    $lockName = 'dzn_reschedule_actors_provisioning';
    $lockAcquired = false;
    $transactionActive = false;
    $userIds = array();
    $connectionId = '';
    $reconnectProperty = null;
    $priorReconnectRetries = null;
    $connectionCheck = static function () use ($wpdb, &$connectionId): bool {
        if ($connectionId === '' || !is_object($wpdb) || !method_exists($wpdb, 'get_var')) return false;
        $wpdb->last_error = '';
        $current = $wpdb->get_var('SELECT CONNECTION_ID()');
        return is_scalar($current) && (string) $current === $connectionId && empty($wpdb->last_error);
    };
    $rollbackTransaction = static function () use ($wpdb, &$transactionActive, &$userIds, $connectionCheck): bool {
        if (!$transactionActive) return true;
        if (!$connectionCheck()) {
            $transactionActive = false;
            if (function_exists('wp_cache_flush')) wp_cache_flush();
            return false;
        }
        $wpdb->last_error = '';
        $result = $wpdb->query('ROLLBACK');
        $ok = $result !== false && empty($wpdb->last_error) && $connectionCheck();
        $transactionActive = false;
        if (function_exists('wp_cache_flush')) wp_cache_flush();
        foreach ($userIds as $id) {
            if (function_exists('clean_user_cache')) clean_user_cache((int) $id);
        }
        return $ok;
    };
    try {
        $wpdb->last_error = '';
        $rawConnectionId = $wpdb->get_var('SELECT CONNECTION_ID()');
        if (!is_scalar($rawConnectionId) || !ctype_digit((string) $rawConnectionId) || !empty($wpdb->last_error)) {
            return $refused('database_connection_unavailable');
        }
        $connectionId = (string) $rawConnectionId;
        if (!property_exists($wpdb, 'reconnect_retries')) return $refused('database_reconnect_guard_unavailable');
        try {
            $reconnectProperty = new \ReflectionProperty($wpdb, 'reconnect_retries');
            $reconnectProperty->setAccessible(true);
            $priorReconnectRetries = $reconnectProperty->getValue($wpdb);
            $reconnectProperty->setValue($wpdb, 0);
        } catch (\Throwable $error) {
            $reconnectProperty = null;
            $priorReconnectRetries = null;
            return $refused('database_reconnect_guard_unavailable');
        }
        // All three mutated tables must be transactional; otherwise rollback would not be confirmed.
        $wpdb->last_error = '';
        $tableRows = $wpdb->get_results($wpdb->prepare(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s)',
            $wpdb->users,
            $wpdb->usermeta,
            $wpdb->options
        ), ARRAY_A);
        if (!empty($wpdb->last_error) || !is_array($tableRows) || count($tableRows) !== 3) {
            return $refused('transactional_storage_unavailable');
        }
        $transactionalTables = 0;
        foreach ($tableRows as $row) {
            if (isset($row['ENGINE']) && strcasecmp((string) $row['ENGINE'], 'InnoDB') === 0) $transactionalTables++;
        }
        if ($transactionalTables !== 3) return $refused('transactional_storage_unavailable');
        if (!$connectionCheck()) return $refused('database_connection_changed');
        $wpdb->last_error = '';
        if ((string) $wpdb->get_var("SELECT GET_LOCK('{$lockName}', 0)") !== '1') {
            return $refused('provisioning_lock_unavailable');
        }
        $lockAcquired = true;
        if (!$connectionCheck()) throw new RuntimeException('database_connection_changed');
        $wpdb->last_error = '';
        if ((string) $wpdb->get_var("SELECT IS_USED_LOCK('{$lockName}')") !== $connectionId || !empty($wpdb->last_error)) {
            return $refused('provisioning_lock_unavailable');
        }

        // Preflight every deterministic dedicated login before creating anything or rebinding options.
        $plans = array();
        $needsWrite = false;
        foreach ($actors as $key => $actor) {
            $existing = get_user_by('login', $actor['login']);
            if ($existing instanceof WP_User) {
                $validation = $validate($existing, $actor);
                $marker = (string) get_user_meta((int) $existing->ID, 'dzn_service_actor', true);
                if (!$validation['valid'] || $marker !== $actor['marker']) {
                    return $refused('dedicated_actor_user_unusable');
                }
                $userIds[$key] = (int) $existing->ID;
                $plans[$key] = array('create' => false);
            } else {
                if (get_user_by('email', $actor['email']) instanceof WP_User) {
                    return $refused('dedicated_actor_email_conflict');
                }
                $plans[$key] = array('create' => true);
                $needsWrite = true;
            }
        }
        if (count($plans) !== 3) return $refused('actor_plan_incomplete');
        foreach ($actors as $key => $actor) {
            if (!empty($plans[$key]['create'])) continue;
            if ((int) get_option($actor['option'], 0) !== (int) $userIds[$key]) $needsWrite = true;
        }
        if (count(array_unique(array_values(array_filter($userIds, static fn($id) => (int) $id > 0)))) !== count($userIds)) {
            return $refused('actor_users_not_distinct');
        }
        if (!$connectionCheck()) return $refused('database_connection_changed');
        if (!$needsWrite && count($userIds) === 3) {
            $state = $evaluate($userIds);
            return $makeResult($state, false);
        }

        $wpdb->last_error = '';
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException('transaction_start_failed');
        }
        $transactionActive = true;
        if (!$connectionCheck()) throw new RuntimeException('database_connection_changed');
        $wpdb->last_error = '';
        $created = false;
        foreach ($actors as $key => $actor) {
            if (empty($plans[$key]['create'])) continue;
            $userId = wp_insert_user(array(
                'user_login' => $actor['login'],
                'user_pass' => wp_generate_password(32, true, true),
                'user_email' => $actor['email'],
                'display_name' => $actor['display_name'],
                'role' => 'subscriber',
            ));
            if (is_wp_error($userId) || (int) $userId < 1) throw new RuntimeException('dedicated_actor_user_creation_failed');
            $user = $freshUser((int) $userId);
            if (!$user instanceof WP_User) throw new RuntimeException('dedicated_actor_user_missing');
            foreach ($actor['capabilities'] as $cap) $user->add_cap((string) $cap);
            $fresh = $freshUser((int) $userId);
            $validation = $validate($fresh, $actor);
            if (!$validation['valid']) throw new RuntimeException('dedicated_actor_user_verification_failed');
            if (!empty($wpdb->last_error)) throw new RuntimeException('database_write_failed');
            update_user_meta((int) $userId, 'dzn_service_actor', $actor['marker']);
            if ((string) get_user_meta((int) $userId, 'dzn_service_actor', true) !== $actor['marker']) {
                throw new RuntimeException('dedicated_actor_marker_failed');
            }
            if (!empty($wpdb->last_error)) throw new RuntimeException('database_write_failed');
            if (!$connectionCheck()) throw new RuntimeException('database_connection_changed');
            $userIds[$key] = (int) $userId;
            $created = true;
        }
        if (count($userIds) !== 3 || count(array_unique(array_values($userIds))) !== 3 || in_array(0, array_values($userIds), true)) {
            throw new RuntimeException('actor_users_not_distinct');
        }

        $changed = $created;
        foreach ($actors as $key => $actor) {
            $userId = (int) $userIds[$key];
            if ((int) get_option($actor['option'], 0) !== $userId) {
                update_option($actor['option'], $userId, false);
                if (!empty($wpdb->last_error)) throw new RuntimeException('database_write_failed');
                if ((int) get_option($actor['option'], 0) !== $userId) {
                    throw new RuntimeException('actor_option_bind_failed');
                }
                if (!$connectionCheck()) throw new RuntimeException('database_connection_changed');
                $changed = true;
            }
        }

        $previousUser = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        try {
            $guardRun = $guardClasses['reschedule']::run(static fn() => true);
            $guardRunReplacement = $guardClasses['replacement']::run(static fn() => true);
            $guardRunCalendar = $guardClasses['calendar']::run(static fn() => true);
            if ($guardRun !== true || $guardRunReplacement !== true || $guardRunCalendar !== true) {
                throw new RuntimeException('actor_guard_verification_failed');
            }
            if ((function_exists('get_current_user_id') ? (int) get_current_user_id() : 0) !== $previousUser) {
                throw new RuntimeException('actor_guard_verification_failed');
            }
        } catch (\Throwable $error) {
            throw new RuntimeException('actor_guard_verification_failed');
        }

        $state = $evaluate($userIds);
        $preCommit = $makeResult($state, $changed);
        if ($preCommit['status'] === 'verification_failed') {
            throw new RuntimeException('post_write_verification_failed');
        }
        if (!$connectionCheck()) throw new RuntimeException('database_connection_changed');
        if (!empty($wpdb->last_error)) throw new RuntimeException('database_write_failed');
        $wpdb->last_error = '';
        if ((string) $wpdb->get_var("SELECT IS_USED_LOCK('{$lockName}')") !== $connectionId || !empty($wpdb->last_error)) {
            throw new RuntimeException('provisioning_lock_lost');
        }
        $wpdb->last_error = '';
        $commit = $wpdb->query('COMMIT');
        if ($commit === false) {
            $wpdb->last_error = '';
            if (!$connectionCheck()) {
                $transactionActive = false;
                if (function_exists('wp_cache_flush')) wp_cache_flush();
                return $refused('commit_outcome_uncertain');
            }
            if (!$rollbackTransaction()) return $refused('rollback_outcome_uncertain');
            return $refused('transaction_commit_failed');
        }
        $transactionActive = false;
        if (function_exists('wp_cache_flush')) wp_cache_flush();

        $finalState = $evaluate($userIds);
        return $makeResult($finalState, $changed);
    } catch (\RuntimeException $error) {
        if ($transactionActive && !$rollbackTransaction()) return $refused('rollback_outcome_uncertain');
        return $refused($safeReason($error));
    } catch (\Throwable $error) {
        if ($transactionActive && !$rollbackTransaction()) return $refused('rollback_outcome_uncertain');
        return $refused('unexpected_provisioning_failure');
    } finally {
        if ($lockAcquired && $connectionCheck()) $wpdb->get_var("SELECT RELEASE_LOCK('{$lockName}')");
        if ($reconnectProperty !== null && $priorReconnectRetries !== null) {
            try { $reconnectProperty->setValue($wpdb, $priorReconnectRetries); } catch (\Throwable $error) {}
        }
    }
}

if (!defined('DZN_PROVISION_RESCHEDULE_ACTORS_LIBRARY')) {
    $result = dzn_provision_reschedule_actors_run();
    echo json_encode($result, JSON_UNESCAPED_SLASHES), "\n";
    if (!in_array($result['status'] ?? '', array('provisioned', 'already_provisioned'), true)) exit(1);
}
