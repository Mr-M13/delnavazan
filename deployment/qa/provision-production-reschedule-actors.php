<?php
/**
 * Protected operator-only least-privilege provisioning/rebinding for the reschedule, replacement
 * and calendar system actors (ORP-SEC-013 / ORP-REM-055).
 *
 * Creates or reuses three dedicated subscriber service users with only the capabilities their
 * actor guards permit, then rebinds the three canonical actor options to those users. Existing
 * accounts (including administrator accounts formerly referenced by the options) are never
 * modified, demoted or deleted. Output is boolean/status JSON only; no user IDs, logins, emails or
 * passwords are printed.
 */
$refuse = static function (string $reason): void {
    echo json_encode(array('status' => 'refused', 'reason' => $reason), JSON_UNESCAPED_SLASHES), "\n";
    exit(1);
};

if (!function_exists('wp_roles') || !function_exists('wp_insert_user') || !function_exists('update_option')) {
    $refuse('wordpress_environment_unavailable');
}
$subscriberRole = wp_roles()->get_role('subscriber');
if (!$subscriberRole) $refuse('subscriber_role_missing');
$baselineCaps = array();
foreach ((array) $subscriberRole->capabilities as $cap => $enabled) {
    if ($enabled) $baselineCaps[(string) $cap] = true;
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
$validate = static function (?WP_User $user, array $actor) use ($baselineCaps): array {
    if (!$user instanceof WP_User) {
        return array('valid' => false, 'active' => false, 'subscriber_only' => false, 'missing' => true, 'forbidden' => false, 'extra' => false);
    }
    $roles = array_values(array_filter((array) $user->roles, 'is_string'));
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
    $allowed = $baselineCaps;
    foreach ($actor['capabilities'] as $cap) $allowed[(string) $cap] = true;
    $extra = false;
    foreach ((array) ($user->allcaps ?? array()) as $cap => $enabled) {
        if ($enabled && !isset($allowed[(string) $cap])) { $extra = true; break; }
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

// Preflight every deterministic dedicated login before creating anything or rebinding options.
$plans = array();
$userIds = array();
$changed = false;
foreach ($actors as $key => $actor) {
    $existing = get_user_by('login', $actor['login']);
    if ($existing instanceof WP_User) {
        $validation = $validate($existing, $actor);
        $marker = (string) get_user_meta((int) $existing->ID, 'dzn_service_actor', true);
        if (!$validation['valid'] || $marker !== $actor['marker']) {
            $refuse('dedicated_actor_user_unusable');
        }
        $userIds[$key] = (int) $existing->ID;
        $plans[$key] = array('create' => false);
    } else {
        if (get_user_by('email', $actor['email']) instanceof WP_User) {
            $refuse('dedicated_actor_email_conflict');
        }
        $plans[$key] = array('create' => true);
    }
}
if (count($plans) !== 3) $refuse('actor_plan_incomplete');

foreach ($actors as $key => $actor) {
    if (empty($plans[$key]['create'])) continue;
    $userId = wp_insert_user(array(
        'user_login' => $actor['login'],
        'user_pass' => wp_generate_password(32, true, true),
        'user_email' => $actor['email'],
        'display_name' => $actor['display_name'],
        'role' => 'subscriber',
    ));
    if (is_wp_error($userId) || (int) $userId < 1) $refuse('dedicated_actor_user_creation_failed');
    $user = $freshUser((int) $userId);
    if (!$user instanceof WP_User) $refuse('dedicated_actor_user_missing');
    foreach ($actor['capabilities'] as $cap) $user->add_cap((string) $cap);
    $fresh = $freshUser((int) $userId);
    $validation = $validate($fresh, $actor);
    if (!$validation['valid']) $refuse('dedicated_actor_user_verification_failed');
    update_user_meta((int) $userId, 'dzn_service_actor', $actor['marker']);
    if ((string) get_user_meta((int) $userId, 'dzn_service_actor', true) !== $actor['marker']) {
        $refuse('dedicated_actor_marker_failed');
    }
    $userIds[$key] = (int) $userId;
    $changed = true;
}
if (count($userIds) !== 3 || count(array_unique(array_values($userIds))) !== 3 || in_array(0, array_values($userIds), true)) {
    $refuse('actor_users_not_distinct');
}

foreach ($actors as $key => $actor) {
    $userId = (int) $userIds[$key];
    $current = (int) get_option($actor['option'], 0);
    if ($current !== $userId) {
        update_option($actor['option'], $userId, false);
        $changed = true;
    }
    if ((int) get_option($actor['option'], 0) !== $userId) {
        $refuse('actor_option_bind_failed');
    }
}

$bindings = array();
$validBindings = array();
foreach ($actors as $key => $actor) {
    $userId = (int) get_option($actor['option'], 0);
    $user = $freshUser($userId);
    $validation = $validate($user, $actor);
    $marker = $user instanceof WP_User ? (string) get_user_meta((int) $user->ID, 'dzn_service_actor', true) : '';
    $bindings[$key] = $userId;
    $validBindings[$key] = $validation['valid'] && $marker === $actor['marker'];
}
$configured = true;
foreach ($actors as $key => $actor) {
    if ((int) get_option($actor['option'], 0) !== (int) ($bindings[$key] ?? 0) || (int) ($bindings[$key] ?? 0) < 1 || (int) ($bindings[$key] ?? 0) !== (int) ($userIds[$key] ?? 0)) {
        $configured = false;
    }
}
$distinct = count(array_unique(array_values($bindings))) === 3 && !in_array(0, array_values($bindings), true);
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
$allValid = $configured && $distinct && $guardRules
    && !empty($validBindings['reschedule']) && !empty($validBindings['replacement']) && !empty($validBindings['calendar']);
$result = array(
    'status' => $allValid ? ($changed ? 'provisioned' : 'already_provisioned') : 'verification_failed',
    'reschedule_configured' => (int) get_option($actors['reschedule']['option'], 0) === (int) ($userIds['reschedule'] ?? 0),
    'reschedule_valid' => !empty($validBindings['reschedule']),
    'replacement_configured' => (int) get_option($actors['replacement']['option'], 0) === (int) ($userIds['replacement'] ?? 0),
    'replacement_valid' => !empty($validBindings['replacement']),
    'calendar_configured' => (int) get_option($actors['calendar']['option'], 0) === (int) ($userIds['calendar'] ?? 0),
    'calendar_valid' => !empty($validBindings['calendar']),
    'actors_distinct' => $distinct,
    'guard_rules_valid' => $guardRules,
    'changed' => $changed,
);
echo json_encode($result, JSON_UNESCAPED_SLASHES), "\n";
if ($result['status'] === 'verification_failed') exit(1);
