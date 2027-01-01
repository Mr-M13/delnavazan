<?php
/**
 * Isolated executable checks for the Teacher role authority.
 *
 * Verifies that role projection is reconciled outside the platform database
 * transaction under a per-principal lock, revalidates canonical authority before
 * any grant or removal, preserves unrelated roles, records durable audit/PII-free
 * failure evidence, and never performs writes from authorization checks.
 */
namespace Delnavazan\Platform\Core\Infrastructure\Repository {
    final class PrincipalInvitationRepository {
        public static bool $authority = true;
        public static int $authorityCalls = 0;
        public static array $audits = array();
        public function hasActiveTeacherAuthority(int $userId, int $teacherId): bool {
            self::$authorityCalls++;
            return self::$authority;
        }
        public function audit(string $aggregate, int $id, string $event, ?int $actor, string $key, ?string $detail = null): void {
            self::$audits[] = array('aggregate' => $aggregate, 'id' => $id, 'event' => $event, 'actor' => $actor, 'key' => $key, 'detail' => $detail);
        }
    }
}
namespace Delnavazan\Platform\Core\Application {
    final class ExceptionService {
        public static array $records = array();
        public function recordTrusted(array $input): int {
            self::$records[] = $input;
            return count(self::$records);
        }
    }
}
namespace {
    final class RoleAuthorityTestUser {
        public int $ID;
        public array $roles;
        public array $allcaps = array();
        public array $caps = array();
        public int $adds = 0;
        public int $removes = 0;
        public bool $failAdd = false;
        public bool $failRemove = false;
        public function __construct(int $id, array $roles = array(), bool $failAdd = false) {
            $this->ID = $id;
            $this->roles = $roles;
            $this->failAdd = $failAdd;
        }
        public function add_role(string $role): void {
            if ($this->failAdd) return;
            if (!in_array($role, $this->roles, true)) $this->roles[] = $role;
            $this->adds++;
        }
        public function remove_role(string $role): void {
            if ($this->failRemove) return;
            $this->roles = array_values(array_diff($this->roles, array($role)));
            $this->removes++;
        }
    }

    final class RoleAuthorityTestDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $activeLinks = array();
        public array $historyLinks = array();
        public bool $failActiveRead = false;
        public bool $failHistoryRead = false;
        public string $lockResult = '1';
        public array $locks = array();
        public array $unlocks = array();
        public int $reads = 0;
        public function prepare(string $sql, ...$args): string {
            foreach ($args as $arg) {
                $sql = preg_replace('/%d/', (string) (int) $arg, $sql, 1);
                $sql = preg_replace('/%s/', "'" . addslashes((string) $arg) . "'", $sql, 1);
            }
            return $sql;
        }
        public function get_var(string $sql) {
            if (str_contains($sql, 'GET_LOCK')) {
                $this->locks[] = $sql;
                return $this->lockResult;
            }
            if (str_contains($sql, 'RELEASE_LOCK')) {
                $this->unlocks[] = $sql;
                return 1;
            }
            return null;
        }
        public function get_results(string $sql, $output = null): array {
            $this->reads++;
            $isActive = str_contains($sql, "status='active'");
            if ($isActive) {
                if ($this->failActiveRead) { $this->last_error = 'read failed'; return array(); }
                $this->last_error = '';
                return $this->activeLinks;
            }
            if ($this->failHistoryRead) { $this->last_error = 'read failed'; return array(); }
            $this->last_error = '';
            return $this->historyLinks;
        }
    }

    $wpdb = new RoleAuthorityTestDb();
    $GLOBALS['role_authority_users'] = array();
    $GLOBALS['role_authority_role_exists'] = true;
    $GLOBALS['role_authority_hooks'] = array();
    $GLOBALS['role_authority_filters'] = array();
    $GLOBALS['role_authority_caps'] = array();
    $GLOBALS['role_authority_cache_clears'] = array();
    $GLOBALS['role_authority_filter_callbacks'] = array();
    $GLOBALS['role_authority_mapped_caps'] = array();
    function map_meta_cap(string $capability, int $userId, ...$args): array {
        if (isset($GLOBALS['role_authority_mapped_caps'][$userId][$capability])) return $GLOBALS['role_authority_mapped_caps'][$userId][$capability];
        return array($capability);
    }
    function get_role(string $role): ?object {
        return $role === 'dzn_teacher' && $GLOBALS['role_authority_role_exists'] ? (object) array('name' => $role) : null;
    }
    function get_userdata(int $id) {
        return $GLOBALS['role_authority_users'][$id] ?? false;
    }
    function user_can(int $id, string $capability): bool {
        return (bool) ($GLOBALS['role_authority_caps'][$id][$capability] ?? false);
    }
    function clean_user_cache(int $id): void { $GLOBALS['role_authority_cache_clears'][] = $id; }
    function do_action(string $hook, ...$args): void { $GLOBALS['role_authority_hooks'][] = array($hook, $args); }
    function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void {
        $GLOBALS['role_authority_filters'][] = $hook;
        $GLOBALS['role_authority_filter_callbacks'][$hook][$priority][] = array($callback, $acceptedArgs);
    }
    function remove_filter(string $hook, callable $callback, int $priority = 10): void {
        if (empty($GLOBALS['role_authority_filter_callbacks'][$hook][$priority])) return;
        $GLOBALS['role_authority_filter_callbacks'][$hook][$priority] = array_values(array_filter(
            $GLOBALS['role_authority_filter_callbacks'][$hook][$priority],
            static fn(array $entry): bool => $entry[0] !== $callback
        ));
    }
    function apply_filters(string $hook, mixed $value, ...$args): mixed {
        if (empty($GLOBALS['role_authority_filter_callbacks'][$hook])) return $value;
        ksort($GLOBALS['role_authority_filter_callbacks'][$hook]);
        foreach ($GLOBALS['role_authority_filter_callbacks'][$hook] as $callbacks) {
            foreach ($callbacks as $entry) {
                $all = array_merge(array($value), $args);
                $value = call_user_func_array($entry[0], array_slice($all, 0, max(1, (int) $entry[1])));
            }
        }
        return $value;
    }
    function add_action(string $hook, ...$args): void {}

    require_once dirname(__DIR__) . '/src/Core/Application/TeacherRoleAuthority.php';

    use Delnavazan\Platform\Core\Application\TeacherRoleAuthority;
    use Delnavazan\Platform\Core\Application\ExceptionService;
    use Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository;

    $fail = static function (string $name, bool $ok): void {
        if (!$ok) throw new RuntimeException('Teacher role integrity unit failed: ' . $name);
    };
    $reset = static function () use ($wpdb): void {
        $wpdb->last_error = '';
        $wpdb->activeLinks = array();
        $wpdb->historyLinks = array();
        $wpdb->failActiveRead = false;
        $wpdb->failHistoryRead = false;
        $wpdb->lockResult = '1';
        $wpdb->locks = array();
        $wpdb->unlocks = array();
        ExceptionService::$records = array();
        PrincipalInvitationRepository::$authority = true;
        PrincipalInvitationRepository::$authorityCalls = 0;
        PrincipalInvitationRepository::$audits = array();
        $GLOBALS['role_authority_role_exists'] = true;
        $GLOBALS['role_authority_hooks'] = array();
        $GLOBALS['role_authority_filters'] = array();
        $GLOBALS['role_authority_caps'] = array();
        $GLOBALS['role_authority_cache_clears'] = array();
        $GLOBALS['role_authority_filter_callbacks'] = array();
        $GLOBALS['role_authority_mapped_caps'] = array();
    };

    // 1. Grant is reconciled outside the transaction under the principal lock,
    //    preserves unrelated roles, audits once and is idempotent.
    $reset();
    $GLOBALS['role_authority_users'][7] = new RoleAuthorityTestUser(7, array('subscriber'));
    $wpdb->activeLinks = array((object) array('id' => 1, 'teacher_id' => 5));
    $wpdb->historyLinks = array((object) array('id' => 1, 'teacher_id' => 5, 'status' => 'active'));
    $fail('active canonical principal gains dzn_teacher without losing subscriber', TeacherRoleAuthority::reconcileForUser(7, 'unit_grant', 99, 'ctx-1') === 'granted' && in_array('dzn_teacher', $GLOBALS['role_authority_users'][7]->roles, true) && in_array('subscriber', $GLOBALS['role_authority_users'][7]->roles, true));
    $fail('grant takes and releases the per-user advisory lock', count($wpdb->locks) === 1 && str_contains($wpdb->locks[0], "'dzn_teacher_role_u_7'") && count($wpdb->unlocks) === 1 && str_contains($wpdb->unlocks[0], "'dzn_teacher_role_u_7'"));
    $fail('grant uses add_role and clears the WordPress user cache after persistence', $GLOBALS['role_authority_users'][7]->adds === 1 && in_array(7, $GLOBALS['role_authority_cache_clears'], true));
    $fail('grant writes durable teacher_role.granted audit evidence', count(PrincipalInvitationRepository::$audits) === 1 && PrincipalInvitationRepository::$audits[0]['event'] === 'teacher_role.granted' && PrincipalInvitationRepository::$audits[0]['id'] === 5 && str_contains((string) PrincipalInvitationRepository::$audits[0]['detail'], 'source=unit_grant'));
    $fail('repeat reconciliation is a no-op', TeacherRoleAuthority::reconcileForUser(7, 'unit_grant', 99, 'ctx-2') === 'present' && $GLOBALS['role_authority_users'][7]->adds === 1 && count(PrincipalInvitationRepository::$audits) === 1);

    // 2. Missing role object and failed persistence fail closed with durable PII-free evidence.
    $reset();
    $GLOBALS['role_authority_role_exists'] = false;
    $GLOBALS['role_authority_users'][7] = new RoleAuthorityTestUser(7, array('subscriber'));
    $wpdb->activeLinks = array((object) array('id' => 1, 'teacher_id' => 5));
    $wpdb->historyLinks = array((object) array('id' => 1, 'teacher_id' => 5, 'status' => 'active'));
    $fail('missing role object fails closed', TeacherRoleAuthority::reconcileForUser(7, 'unit_missing_role', 99, 'ctx-3') === 'failed' && !in_array('dzn_teacher', $GLOBALS['role_authority_users'][7]->roles, true));
    $fail('missing role object records durable drift exception', count(ExceptionService::$records) === 1 && ExceptionService::$records[0]['exception_type'] === 'teacher_role_integrity_drift' && ExceptionService::$records[0]['entity_id'] === 5 && ExceptionService::$records[0]['fingerprint_key'] === 'missing_dzn_teacher_role' && ExceptionService::$records[0]['error_code'] === 'teacher_role_missing');
    $fail('failure exception contains no personal data', !str_contains(json_encode(ExceptionService::$records[0]), '@'));

    $reset();
    $GLOBALS['role_authority_users'][8] = new RoleAuthorityTestUser(8, array('subscriber'), true);
    $wpdb->activeLinks = array((object) array('id' => 1, 'teacher_id' => 5));
    $wpdb->historyLinks = array((object) array('id' => 1, 'teacher_id' => 5, 'status' => 'active'));
    $fail('failed role persistence is recorded and does not mutate roles', TeacherRoleAuthority::reconcileForUser(8, 'unit_failed_add', 99, 'ctx-4') === 'failed' && ExceptionService::$records[0]['error_code'] === 'teacher_role_grant_failed' && !in_array('dzn_teacher', $GLOBALS['role_authority_users'][8]->roles, true));

    // 3. Removal is guarded by active link revalidation and only removes dzn_teacher.
    $reset();
    $GLOBALS['role_authority_users'][10] = new RoleAuthorityTestUser(10, array('dzn_teacher', 'editor'));
    $wpdb->activeLinks = array((object) array('id' => 2, 'teacher_id' => 6));
    $wpdb->historyLinks = array((object) array('id' => 2, 'teacher_id' => 6, 'status' => 'active'));
    $fail('active canonical link never loses dzn_teacher', TeacherRoleAuthority::reconcileForUser(10, 'unit_active', 99, 'ctx-5') === 'present' && in_array('dzn_teacher', $GLOBALS['role_authority_users'][10]->roles, true) && $GLOBALS['role_authority_users'][10]->removes === 0);

    $reset();
    $GLOBALS['role_authority_users'][10] = new RoleAuthorityTestUser(10, array('dzn_teacher', 'editor'));
    $wpdb->historyLinks = array((object) array('id' => 2, 'teacher_id' => 6, 'status' => 'revoked'));
    $fail('revoked history removes only dzn_teacher and preserves editor', TeacherRoleAuthority::reconcileForUser(10, 'unit_revoked', 99, 'ctx-6') === 'removed' && !in_array('dzn_teacher', $GLOBALS['role_authority_users'][10]->roles, true) && in_array('editor', $GLOBALS['role_authority_users'][10]->roles, true) && $GLOBALS['role_authority_users'][10]->removes === 1);
    $fail('removal writes durable teacher_role.removed audit evidence', count(PrincipalInvitationRepository::$audits) === 1 && PrincipalInvitationRepository::$audits[0]['event'] === 'teacher_role.removed' && PrincipalInvitationRepository::$audits[0]['id'] === 6);

    $reset();
    $GLOBALS['role_authority_users'][11] = new RoleAuthorityTestUser(11, array('dzn_teacher'));
    $fail('manually assigned role without Teacher link history is left untouched', TeacherRoleAuthority::reconcileForUser(11, 'unit_unrelated', 99, 'ctx-7') === 'not_applicable' && in_array('dzn_teacher', $GLOBALS['role_authority_users'][11]->roles, true) && $GLOBALS['role_authority_users'][11]->removes === 0);

    // 4. Read failures and lock failures fail closed without role mutation.
    $reset();
    $GLOBALS['role_authority_users'][12] = new RoleAuthorityTestUser(12, array('subscriber'));
    $wpdb->failActiveRead = true;
    $fail('active-link read failure fails closed', TeacherRoleAuthority::reconcileForUser(12, 'unit_read_fail', 99, 'ctx-8') === 'failed' && !in_array('dzn_teacher', $GLOBALS['role_authority_users'][12]->roles, true) && ExceptionService::$records[0]['error_code'] === 'teacher_role_authority_read_failed');

    $reset();
    $GLOBALS['role_authority_users'][12] = new RoleAuthorityTestUser(12, array('subscriber'));
    $wpdb->lockResult = '0';
    $wpdb->activeLinks = array((object) array('id' => 1, 'teacher_id' => 5));
    $wpdb->historyLinks = array((object) array('id' => 1, 'teacher_id' => 5, 'status' => 'active'));
    $fail('unavailable principal lock fails closed before reading or mutating', TeacherRoleAuthority::reconcileForUser(12, 'unit_lock_fail', 99, 'ctx-9') === 'failed' && $GLOBALS['role_authority_users'][12]->adds === 0 && count(PrincipalInvitationRepository::$audits) === 0 && ExceptionService::$records[0]['error_code'] === 'teacher_role_reconcile_failed');

    // 5. Canonical authority requires exactly one active link and active readiness.
    $reset();
    $wpdb->activeLinks = array((object) array('teacher_id' => 5));
    $fail('one active canonical principal has authority', TeacherRoleAuthority::hasActiveCanonicalAuthority(7) === true);
    $wpdb->activeLinks = array((object) array('teacher_id' => 5), (object) array('teacher_id' => 6));
    $fail('ambiguous Teacher principal links fail closed', TeacherRoleAuthority::hasActiveCanonicalAuthority(7) === false);
    $wpdb->activeLinks = array((object) array('teacher_id' => 5));
    PrincipalInvitationRepository::$authority = false;
    $fail('inactive readiness fails closed', TeacherRoleAuthority::hasActiveCanonicalAuthority(7) === false);

    // 6. Owner-scoped schedule read: login reconciles drift separately from authorization;
    //    authorization itself writes nothing and respects an explicit role-present denial.
    $reset();
    $driftUser = new RoleAuthorityTestUser(7, array('subscriber'));
    $GLOBALS['role_authority_users'][7] = $driftUser;
    $wpdb->activeLinks = array((object) array('id' => 1, 'teacher_id' => 5));
    $wpdb->historyLinks = array((object) array('id' => 1, 'teacher_id' => 5, 'status' => 'active'));
    TeacherRoleAuthority::register();
    $fail('registration does not install a global capability override', $GLOBALS['role_authority_filters'] === array());
    TeacherRoleAuthority::onLogin('teacher', $driftUser);
    $fail('login reconciles a missing Teacher role and audits it', in_array('dzn_teacher', $driftUser->roles, true) && count(PrincipalInvitationRepository::$audits) === 1 && str_contains((string) PrincipalInvitationRepository::$audits[0]['detail'], 'source=login_reconciliation'));
    ExceptionService::$records = array();
    $GLOBALS['role_authority_caps'][7]['dzn_view_own_portal_schedule'] = false;
    $rolePresentDenied = TeacherRoleAuthority::canReadOwnSchedule(7, 5);
    $fail('role present with capability absent/denied is not overridden', $rolePresentDenied === false && ExceptionService::$records === array());
    $rolePresentDeny = static function (array $allcaps, array $caps, array $args, object $user): array {
        if ((int) $user->ID === 7 && in_array('dzn_view_own_portal_schedule', $caps, true)) $allcaps['dzn_view_own_portal_schedule'] = false;
        return $allcaps;
    };
    add_filter('user_has_cap', $rolePresentDeny, 10, 4);
    $fail('explicit user_has_cap denial with role present is respected', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === false && ExceptionService::$records === array());
    remove_filter('user_has_cap', $rolePresentDeny, 10);
    $GLOBALS['role_authority_users'][7]->roles = array('subscriber');

    $reset();
    $GLOBALS['role_authority_caps'][7]['dzn_view_own_portal_schedule'] = true;
    $fail('normal capability path allows schedule read', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === true && PrincipalInvitationRepository::$authorityCalls === 0 && ExceptionService::$records === array());

    $reset();
    $GLOBALS['role_authority_users'][7] = new RoleAuthorityTestUser(7, array('subscriber'));
    $GLOBALS['role_authority_caps'][7]['dzn_view_own_portal_schedule'] = false;
    $wpdb->activeLinks = array((object) array('teacher_id' => 5));
    PrincipalInvitationRepository::$authority = true;
    $fail('role drift allows only the exact active canonical Teacher schedule read', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === true && TeacherRoleAuthority::canReadOwnSchedule(7, 6) === false && ExceptionService::$records === array() && $GLOBALS['role_authority_users'][7]->adds === 0);
    $rolelessDeny = static function (array $allcaps, array $caps, array $args, object $user): array {
        if ((int) ($args[1] ?? 0) === 7 && in_array('dzn_view_own_portal_schedule', $caps, true)) $allcaps['dzn_view_own_portal_schedule'] = false;
        return $allcaps;
    };
    add_filter('user_has_cap', $rolelessDeny, 10, 4);
    $fail('roleless explicit capability denial keyed on native hook user argument is respected', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === false && ExceptionService::$records === array() && $GLOBALS['role_authority_users'][7]->adds === 0);
    remove_filter('user_has_cap', $rolelessDeny, 10);
    $fail('schedule fallback resumes when the denial filter is removed', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === true);
    $invalidFilter = static fn() => 'not-an-array';
    add_filter('user_has_cap', $invalidFilter, 10, 4);
    $fail('invalid user_has_cap filter output fails closed', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === false);
    remove_filter('user_has_cap', $invalidFilter, 10);
    $GLOBALS['role_authority_users'][7]->allcaps = array('dzn_view_own_portal_schedule' => false);
    $GLOBALS['role_authority_users'][7]->caps = array('dzn_view_own_portal_schedule' => false);
    $fail('stored per-user false capability denial is respected', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === false);
    $GLOBALS['role_authority_users'][7]->allcaps = array();
    $GLOBALS['role_authority_users'][7]->caps = array();
    $GLOBALS['role_authority_mapped_caps'][7]['dzn_view_own_portal_schedule'] = array('do_not_allow');
    $fail('mapped do_not_allow denial is respected', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === false);
    $GLOBALS['role_authority_mapped_caps'][7]['dzn_view_own_portal_schedule'] = array('manage_options');
    $fail('mapped alternate capability requirement is not overridden', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === false);
    unset($GLOBALS['role_authority_mapped_caps'][7]['dzn_view_own_portal_schedule']);
    $fail('schedule fallback resumes with default mapping', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === true);
    PrincipalInvitationRepository::$authority = false;
    $fail('inactive canonical principal gets no schedule fallback', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === false);
    $GLOBALS['role_authority_caps'][7]['manage_options'] = false;
    $fail('schedule fallback grants no other capability', TeacherRoleAuthority::canReadOwnSchedule(7, 5) === false);

    // 7. Drift report remains PII-free and idempotent-compatible.
    $reset();
    $GLOBALS['role_authority_users'][13] = new RoleAuthorityTestUser(13, array('subscriber'));
    $wpdb->activeLinks = array((object) array('teacher_id' => 8));
    TeacherRoleAuthority::recordDriftForUser(13);
    $fail('drift reporting records durable exception with error code and no PII', count(ExceptionService::$records) === 1 && ExceptionService::$records[0]['entity_id'] === 8 && ExceptionService::$records[0]['error_code'] === 'teacher_role_missing' && !str_contains(json_encode(ExceptionService::$records[0]), '@') && count(array_filter($GLOBALS['role_authority_hooks'], static fn(array $hook): bool => $hook[0] === 'dzn_teacher_role_integrity_drift')) === 1);

    echo "Teacher role integrity unit passed\n";
}
