<?php
/**
 * Isolated executable checks for the Teacher role authority.
 *
 * Verifies transactional role grants preserve unrelated roles, guarded removal
 * never strips the role while an active Teacher principal link remains, and the
 * read-only schedule capability fallback follows the canonical authority rather
 * than a WordPress role that may have drifted.
 */
namespace Delnavazan\Platform\Core\Infrastructure\Repository {
    final class PrincipalInvitationRepository {
        public static bool $authority = false;
        public static int $authorityCalls = 0;
        public function hasActiveTeacherAuthority(int $userId, int $teacherId): bool {
            self::$authorityCalls++;
            return self::$authority;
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
        public int $adds = 0;
        public int $removes = 0;
        public bool $failAdd = false;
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
            $this->roles = array_values(array_diff($this->roles, array($role)));
            $this->removes++;
        }
    }

    final class RoleAuthorityTestDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $activeLinks = array();
        public int $reads = 0;
        public function prepare(string $sql, ...$args): string {
            foreach ($args as $arg) {
                $sql = preg_replace('/%d/', (string) (int) $arg, $sql, 1);
                $sql = preg_replace('/%s/', "'" . addslashes((string) $arg) . "'", $sql, 1);
            }
            return $sql;
        }
        public function get_results(string $sql, $output = null): array {
            $this->reads++;
            if (str_contains($sql, 'FROM wp_dzn_teacher_principal_links')) return $this->activeLinks;
            return array();
        }
    }

    $wpdb = new RoleAuthorityTestDb();
    $GLOBALS['role_authority_users'] = array();
    $GLOBALS['role_authority_role_exists'] = true;
    $GLOBALS['role_authority_hooks'] = array();
    function get_role(string $role): ?object {
        return $role === 'dzn_teacher' && $GLOBALS['role_authority_role_exists'] ? (object) array('name' => $role) : null;
    }
    function get_userdata(int $id) {
        return $GLOBALS['role_authority_users'][$id] ?? false;
    }
    function clean_user_cache(int $id): void {}
    function do_action(string $hook, ...$args): void {
        $GLOBALS['role_authority_hooks'][] = array($hook, $args);
    }
    function add_filter(...$args): void {}
    function add_action(...$args): void {}

    require_once dirname(__DIR__) . '/src/Core/Application/TeacherRoleAuthority.php';

    use Delnavazan\Platform\Core\Application\TeacherRoleAuthority;
    use Delnavazan\Platform\Core\Application\ExceptionService;
    use Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository;

    $fail = static function (string $name, bool $ok): void {
        if (!$ok) throw new RuntimeException('Teacher role integrity unit failed: ' . $name);
    };

    // 1. Initial grant is additive and idempotent.
    $GLOBALS['role_authority_users'][7] = new RoleAuthorityTestUser(7, array('subscriber'));
    $fail('grant adds dzn_teacher without replacing subscriber', TeacherRoleAuthority::grantWithinTransaction(7) === true && in_array('dzn_teacher', $GLOBALS['role_authority_users'][7]->roles, true) && in_array('subscriber', $GLOBALS['role_authority_users'][7]->roles, true));
    $fail('repeated grant is a no-op', TeacherRoleAuthority::grantWithinTransaction(7) === false && $GLOBALS['role_authority_users'][7]->adds === 1);
    $GLOBALS['role_authority_users'][8] = new RoleAuthorityTestUser(8, array('subscriber'), true);
    $threw = false;
    try { TeacherRoleAuthority::grantWithinTransaction(8); } catch (Throwable $error) { $threw = $error->getMessage() === 'teacher_role_grant_failed'; }
    $fail('failed role persistence throws before commit', $threw);
    $GLOBALS['role_authority_role_exists'] = false;
    $threw = false;
    try { TeacherRoleAuthority::grantWithinTransaction(7); } catch (Throwable $error) { $threw = $error->getMessage() === 'teacher_role_missing'; }
    $GLOBALS['role_authority_role_exists'] = true;
    $fail('missing Teacher role object fails closed', $threw);

    // 2. Removal is refused while any active Teacher principal link remains.
    $wpdb->activeLinks = array((object) array('id' => 1, 'teacher_id' => 5));
    $wpdb->last_error = '';
    $fail('active Teacher principal link blocks role removal', TeacherRoleAuthority::mayRemoveTeacherRole(7) === false);
    $wpdb->activeLinks = array();
    $fail('revoked link permits role removal', TeacherRoleAuthority::mayRemoveTeacherRole(7) === true);
    $wpdb->last_error = 'read failed';
    $fail('role removal fails closed on a read failure', TeacherRoleAuthority::mayRemoveTeacherRole(7) === false);
    $wpdb->last_error = '';

    // 3. Canonical authority requires exactly one active link and active readiness.
    PrincipalInvitationRepository::$authority = true;
    PrincipalInvitationRepository::$authorityCalls = 0;
    $wpdb->activeLinks = array((object) array('teacher_id' => 5));
    $fail('one active canonical principal has authority', TeacherRoleAuthority::hasActiveCanonicalAuthority(7) === true);
    $wpdb->activeLinks = array((object) array('teacher_id' => 5), (object) array('teacher_id' => 6));
    $fail('ambiguous Teacher principal links fail closed', TeacherRoleAuthority::hasActiveCanonicalAuthority(7) === false);
    $wpdb->activeLinks = array((object) array('teacher_id' => 5));
    PrincipalInvitationRepository::$authority = false;
    $fail('inactive readiness fails closed', TeacherRoleAuthority::hasActiveCanonicalAuthority(7) === false);

    // 4. Missing WordPress role cannot remove read-only schedule access for an active principal.
    TeacherRoleAuthority::resetRequestCache();
    ExceptionService::$records = array();
    $wpdb->activeLinks = array((object) array('teacher_id' => 5));
    PrincipalInvitationRepository::$authority = true;
    $driftUser = $GLOBALS['role_authority_users'][8];
    $allcaps = array('read' => true);
    $filtered = TeacherRoleAuthority::allowCanonicalScheduleCapability($allcaps, array('dzn_view_own_portal_schedule'), array('dzn_view_own_portal_schedule'), $driftUser);
    $fail('active canonical principal retains schedule capability after role drift', !empty($filtered['dzn_view_own_portal_schedule']));
    $fail('drift activates one durable operational exception', count(ExceptionService::$records) === 1 && ExceptionService::$records[0]['exception_type'] === 'teacher_role_integrity_drift' && ExceptionService::$records[0]['entity_id'] === 5 && ExceptionService::$records[0]['fingerprint_key'] === 'missing_dzn_teacher_role');
    $fail('drift exception contains no personal data', !str_contains(json_encode(ExceptionService::$records[0]), '@') && !str_contains(json_encode(ExceptionService::$records[0]), 'subscriber@example.invalid'));
    $callsBefore = PrincipalInvitationRepository::$authorityCalls;
    $unchanged = TeacherRoleAuthority::allowCanonicalScheduleCapability(array('read' => true, 'dzn_view_own_portal_schedule' => true), array('dzn_view_own_portal_schedule'), array('dzn_view_own_portal_schedule'), $driftUser);
    $fail('already-granted capability is left untouched', $unchanged['dzn_view_own_portal_schedule'] === true && PrincipalInvitationRepository::$authorityCalls === $callsBefore);
    $other = TeacherRoleAuthority::allowCanonicalScheduleCapability(array('read' => true), array('manage_options'), array('manage_options'), $driftUser);
    $fail('fallback never grants any other capability', !isset($other['manage_options']));
    TeacherRoleAuthority::resetRequestCache();
    PrincipalInvitationRepository::$authority = false;
    $denied = TeacherRoleAuthority::allowCanonicalScheduleCapability(array('read' => true), array('dzn_view_own_portal_schedule'), array('dzn_view_own_portal_schedule'), $driftUser);
    $fail('inactive canonical principal gets no fallback capability', empty($denied['dzn_view_own_portal_schedule']));

    // 5. Login detection records drift once and stops after the role is restored.
    TeacherRoleAuthority::resetRequestCache();
    ExceptionService::$records = array();
    $GLOBALS['role_authority_hooks'] = array();
    PrincipalInvitationRepository::$authority = true;
    $wpdb->activeLinks = array((object) array('teacher_id' => 5));
    TeacherRoleAuthority::onLogin('teacher', $driftUser);
    $fail('login detects missing Teacher role for active canonical principal', count(ExceptionService::$records) === 1 && ExceptionService::$records[0]['error_code'] === 'teacher_role_missing');
    $fail('login drift activates the operational signal', count(array_filter($GLOBALS['role_authority_hooks'], static fn(array $hook): bool => $hook[0] === 'dzn_teacher_role_integrity_drift')) === 1);
    ExceptionService::$records = array();
    $driftUser->roles = array('dzn_teacher', 'subscriber');
    TeacherRoleAuthority::onLogin('teacher', $driftUser);
    $fail('login with present Teacher role records no drift', ExceptionService::$records === array());

    echo "Teacher role integrity unit passed\n";
}
