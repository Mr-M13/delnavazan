<?php
/**
 * Source contract for migration 093 (teacher principal role backfill).
 *
 * It grants the read-only `dzn_teacher` role to every WP account the portal
 * would admit as an active teacher principal, so the portal's capability gate
 * (`dzn_view_own_portal_schedule`) can never drift from the authority gate
 * (`hasActiveTeacherAuthority`). The backfill is additive: it reads the exact
 * authority conditions, never over-grants, and fails closed when it cannot
 * verify the invariant.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': ' . $needle);
};

$plugin = $read('delnavazan-platform.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$authority = $read('src/Core/Infrastructure/Repository/PrincipalInvitationRepository.php');

// The backfill must not force a schema bump; the additive schema stays published.
$assert(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '66'"), 'The current additive schema must remain published');

// 093 is registered in the fast path (completed-migrations gate), the slow path
// (install block + completion marker) and the current-schema required ledger.
$assert(substr_count($migration, "'093_teacher_principal_role_backfill'") === 4, '093 must be registered in the fast path, slow path and required ledger exactly once each');
$assert(str_contains($migration, "in_array( '093_teacher_principal_role_backfill', \$completed, true )"), '093 must gate the maybe_upgrade fast path');
$assert(str_contains($migration, "if(!in_array('093_teacher_principal_role_backfill',\$done,true))"), '093 must have a slow-path install block');
$assert(str_contains($migration, "\$done[]='093_teacher_principal_role_backfill'"), '093 must be marked complete in the slow path');
$assert(str_contains($migration, "\$required[] = '093_teacher_principal_role_backfill';"), '093 must be required by current-schema verification');

// The backfill install and its fail-closed verification both exist.
$contains($migration, array('install_teacher_principal_role_backfill', 'verify_teacher_principal_role_backfill'), '093 install and verify methods must exist');

// The install must require the role (created first by ensure_capabilities) and
// fail closed on role-missing, read-failure and verification-failure paths.
$contains($migration, array(
    "if(!get_role('dzn_teacher'))throw",
    'Teacher principal role backfill requires the dzn_teacher role',
    'Teacher principal role backfill read failed',
    'Teacher principal role backfill verification read failed',
    'Teacher principal role backfill verification failed',
    'still lacks dzn_teacher',
), 'the backfill must fail closed with role-missing, read-failure and verification-failure guards');

// The backfill SELECT must mirror the portal authority gate, never over-grant.
$contains($migration, array(
    'SELECT DISTINCT l.wordpress_user_id',
    'teacher_principal_links',
    'teacher_onboarding_states',
    'teacher_availability_profiles',
    'teacher_availability_rules',
    "p.status='active' AND p.timezone=t.timezone",
    "r.status='active' AND r.timezone=p.timezone AND r.state IN ('preferred','requestable')",
    "l.wordpress_user_id IS NOT NULL AND l.status='active' AND l.revoked_at IS NULL",
    "o.state='active' AND o.readiness_state='ready'",
    "t.status='active' AND t.archived_at IS NULL",
), 'the backfill SELECT must mirror the active-teacher-authority conditions');

// The grant must be the WP-idiomatic, idempotent add_role guarded by a missing-role check.
$contains($migration, array(
    "get_user_by('id',(int)\$userId)",
    "add_role('dzn_teacher')",
    "in_array('dzn_teacher',(array)\$user->roles,true)",
), 'the backfill must grant dzn_teacher via add_role only when the role is missing');

// The authority gate in the repository must remain the source of truth (ratchet against drift).
$assert(str_contains($authority, 'function hasActiveTeacherAuthority'), 'the authority gate must remain the canonical readiness proof');
$contains($authority, array(
    "l.status='active' AND l.revoked_at IS NULL",
    "o.state='active' AND o.readiness_state='ready'",
    "t.status='active' AND t.archived_at IS NULL",
), 'the authority gate conditions must remain unchanged');

echo "Teacher principal role backfill contract passed\n";
