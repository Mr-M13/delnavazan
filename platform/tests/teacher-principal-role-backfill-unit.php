<?php
/** Isolated executable check for migration 093: teacher principal role backfill. */

final class BackfillUserMock {
    public array $roles = array();
    public int $adds = 0;
    public bool $failAdd = false;
    public function add_role(string $role): void {
        if ($this->failAdd) return;
        if (!in_array($role, $this->roles, true)) { $this->roles[] = $role; $this->adds++; }
    }
}

final class BackfillWpdbMock {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $userIds = array();
    public int $reads = 0;
    public function get_col(string $query): array { $this->reads++; return $this->userIds; }
}

$wpdb = new BackfillWpdbMock();
$fiUsers = array();
$fiHasTeacherRole = true;
function get_role(string $name): ?object {
    global $fiHasTeacherRole;
    return ($name === 'dzn_teacher' && $fiHasTeacherRole) ? new stdClass() : null;
}
function get_user_by(string $field, int $id): ?BackfillUserMock {
    global $fiUsers;
    return $fiUsers[$id] ?? null;
}

require dirname(__DIR__) . '/src/Core/Infrastructure/Migration/Migrator.php';
$method = new ReflectionMethod('Delnavazan\Platform\Core\Infrastructure\Migration\Migrator', 'install_teacher_principal_role_backfill');
$method->setAccessible(true);

// 1. A qualifying user without the role gains it exactly once; a user who already
//    has it is not re-granted.
$fiUsers = array(
    7 => (static function () { $u = new BackfillUserMock(); $u->roles = array('subscriber'); return $u; })(),
    9 => (static function () { $u = new BackfillUserMock(); $u->roles = array('dzn_teacher'); return $u; })(),
);
$wpdb->userIds = array('7', '9');
$wpdb->last_error = '';
$method->invoke(null);
if (!in_array('dzn_teacher', $fiUsers[7]->roles, true)) throw new RuntimeException('Backfill did not grant the Teacher role to a qualifying user');
if ($fiUsers[7]->adds !== 1) throw new RuntimeException('Backfill granted the role more than once');
if ($fiUsers[9]->adds !== 0) throw new RuntimeException('Backfill re-granted a role the user already had');

// 2. An empty result set is a harmless no-op (idempotent on a store with no principals).
$wpdb->userIds = array();
$wpdb->last_error = '';
$method->invoke(null);

// 3. A read failure throws (fail closed) rather than silently skipping.
$wpdb->userIds = array();
$wpdb->last_error = 'Lost connection to database';
try {
    $method->invoke(null);
    throw new RuntimeException('Backfill did not throw on a read failure');
} catch (RuntimeException $e) {
    if (strpos($e->getMessage(), 'read failed') === false) throw new RuntimeException('Unexpected read-failure message: ' . $e->getMessage());
}

// 4. A missing dzn_teacher role throws before any read.
$fiHasTeacherRole = false;
try {
    $method->invoke(null);
    throw new RuntimeException('Backfill did not throw when the dzn_teacher role was missing');
} catch (RuntimeException $e) {
    if (strpos($e->getMessage(), 'requires the dzn_teacher role') === false) throw new RuntimeException('Unexpected role-missing message: ' . $e->getMessage());
}
$fiHasTeacherRole = true;

// 5. The verification fails closed when add_role silently fails to persist.
$wpdb->last_error = '';
$fiUsers = array(5 => (static function () { $u = new BackfillUserMock(); $u->roles = array(); $u->failAdd = true; return $u; })());
$wpdb->userIds = array('5');
try {
    $method->invoke(null);
    throw new RuntimeException('Backfill did not throw when a user still lacked the role');
} catch (RuntimeException $e) {
    if (strpos($e->getMessage(), 'still lacks dzn_teacher') === false) throw new RuntimeException('Unexpected verification message: ' . $e->getMessage());
}

echo "Teacher principal role backfill unit passed\n";
