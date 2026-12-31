<?php
/**
 * Teacher role integrity contract.
 *
 * Covers the 2026-12-27 Masoud Fatolahi incident investigation baseline:
 * - WordPress password recovery must never mutate roles or capabilities.
 * - No platform/theme hook may alter roles on password reset/profile update.
 * - Every platform writer that removes `dzn_teacher` is allowlisted, audited by
 *   a lifecycle event, and never replaces unrelated roles (`set_role`).
 * - The release diagnostic and the Support View diagnostics expose aggregate
 *   Teacher-role drift and state their audit coverage limits honestly.
 */
$root = dirname(__DIR__);
$project = dirname($root);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$read = static fn(string $path): string => (string) file_get_contents($path);

/* 1. Branded password reset handler performs credential recovery only. */
$routes = $read($project . '/theme/inc/routes.php');
$resetStart = strpos($routes, 'function dzn_theme_handle_branded_password_reset()');
$assert($resetStart !== false, 'Branded password reset handler must exist');
$resetBody = substr($routes, $resetStart);
$nextFunction = strpos($resetBody, "\nfunction ", 20);
if ($nextFunction !== false) $resetBody = substr($resetBody, 0, $nextFunction);
foreach (array('retrieve_password( $identity )', 'check_password_reset_key( $key, $login )', 'reset_password( $user, $pass1 )') as $needle) {
    $assert(str_contains($resetBody, $needle), 'Branded password reset must retain WordPress credential recovery: ' . $needle);
}
foreach (array('add_role', 'remove_role', 'set_role', 'add_cap', 'remove_cap', 'wp_update_user', 'update_user_meta', 'delete_user_meta') as $forbidden) {
    $assert(!str_contains($resetBody, $forbidden), 'Password reset handler must not call ' . $forbidden);
}

/* 2. No active hook or source path mutates roles on password/profile events. */
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
$platformFiles = array();
foreach ($iterator as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') $platformFiles[] = $file->getPathname();
}
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project . '/theme/inc', FilesystemIterator::SKIP_DOTS));
$themeFiles = array();
foreach ($iterator as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') $themeFiles[] = $file->getPathname();
}
$forbiddenHookPattern = '/add_action\s*\(\s*[\'"](after_password_reset|profile_update|set_user_role|add_user_role|remove_user_role|password_reset)[\'"]/';
foreach (array_merge($platformFiles, $themeFiles) as $path) {
    $source = (string) file_get_contents($path);
    $assert(preg_match($forbiddenHookPattern, $source) !== 1, 'Role-mutating account hooks are not allowed: ' . basename($path));
}

/* 3. Teacher-role removal is allowlisted and every writer is audited. */
$allowedRemovers = array(
    'platform/src/Core/Application/TeacherOnboardingLifecycleService.php',
    'platform/src/Core/Application/PrincipalInvitationService.php',
    'platform/src/Core/Application/TeacherLifecycleService.php',
);
$foundRemovers = array();
foreach ($platformFiles as $path) {
    $source = (string) file_get_contents($path);
    if (str_contains($source, "remove_role('dzn_teacher')") || str_contains($source, 'remove_role("dzn_teacher")')) {
        $foundRemovers[] = str_replace($project . '/', '', $path);
    }
}
sort($foundRemovers);
$sortedAllowed = $allowedRemovers;
sort($sortedAllowed);
$assert($foundRemovers === $sortedAllowed, 'Teacher-role removal writers drifted from the audited allowlist: ' . implode(', ', $foundRemovers));
foreach ($themeFiles as $path) {
    $assert(!str_contains((string) file_get_contents($path), "remove_role('dzn_teacher')"), 'Theme code must never remove the Teacher role: ' . basename($path));
}

$auditExpectations = array(
    'platform/src/Core/Application/TeacherOnboardingLifecycleService.php' => array('teacher_onboarding.reset', 'teacher_onboarding.access_unlinked', 'teacher_onboarding.exclusive_user_deleted'),
    'platform/src/Core/Application/PrincipalInvitationService.php' => array('teacher_principal.offboarded', 'teacher_principal.admin_linked', 'teacher_principal.claim_finalized'),
    'platform/src/Core/Application/TeacherLifecycleService.php' => array('teacher.archived', 'teacher.restored'),
    'platform/src/Portals/TeacherInvitationController.php' => array("add_role( 'dzn_teacher' )"),
);
foreach ($auditExpectations as $relative => $needles) {
    $source = $read($project . '/' . $relative);
    foreach ($needles as $needle) {
        $assert(str_contains($source, $needle), $relative . ' is missing expected role lifecycle evidence: ' . $needle);
    }
    if (str_contains($relative, 'Teacher')) {
        $assert(!str_contains($source, 'set_role('), $relative . ' must add/remove dzn_teacher without replacing unrelated roles');
    }
}

/* 4. Migration 093 backfill verification remains fail-closed. */
$migrator = $read($root . '/src/Core/Infrastructure/Migration/Migrator.php');
foreach (array('install_teacher_principal_role_backfill', 'verify_teacher_principal_role_backfill', 'still lacks dzn_teacher') as $needle) {
    $assert(str_contains($migrator, $needle), 'Teacher principal role backfill verification must remain fail-closed: ' . $needle);
}

/* 5. Read-only production diagnostic exposes aggregate role drift and audit limits. */
$diagnostic = $read($project . '/deployment/qa/production-release-diagnostic.php');
$marker = strpos($diagnostic, '$activeTeacherPrincipalCol');
$assert($marker !== false, 'Production diagnostic must include the teacher role integrity section');
$outMarker = strpos($diagnostic, '$out = array(', $marker);
$roleSection = $outMarker === false ? substr($diagnostic, $marker) : substr($diagnostic, $marker, $outMarker - $marker);
foreach (array(
    'teacher_role_integrity', 'active_teacher_principal_count', 'teacher_role_present_count',
    'teacher_role_missing_count', 'role_state_counts', 'role_audit_event_counts',
    'platform_lifecycle_events_only_no_native_wordpress_role_edit_audit',
    'native_wordpress_role_edit_audit', 'missing_teacher_role_subscriber',
) as $needle) {
    $assert(str_contains($diagnostic, $needle), 'Production diagnostic is missing teacher role integrity field: ' . $needle);
}
foreach (array('INSERT ', 'UPDATE ', 'DELETE ', 'REPLACE ') as $writeVerb) {
    $assert(!str_contains($roleSection, $writeVerb), 'Production diagnostic teacher role section must stay read-only');
}

/* 6. Support View diagnostics surface aggregate Teacher-role drift with failure honesty. */
$support = $read($root . '/src/Core/Application/DiagnosticsReadService.php');
foreach (array(
    'teacherRoleRow', 'Teacher role integrity', 'teacher_role_missing', 'teacher_roles_consistent',
    'NOT EXISTS', 'dzn_teacher', 'Native WordPress role edits are not audited',
) as $needle) {
    $assert(str_contains($support, $needle), 'Support View diagnostics missing teacher role integrity evidence: ' . $needle);
}

/* 7. Durable role authority: transactional grants, guarded removal, canonical fallback and drift alert. */
$plugin = $read($project . '/platform/delnavazan-platform.php');
$authority = $read($root . '/src/Core/Application/TeacherRoleAuthority.php');
foreach (array('TeacherRoleAuthority::register()') as $needle) {
    $assert(str_contains($plugin, $needle), 'Plugin bootstrap must register TeacherRoleAuthority: ' . $needle);
}
foreach (array(
    'grantWithinTransaction', 'mayRemoveTeacherRole', 'allowCanonicalScheduleCapability', 'recordDriftForUser',
    'user_has_cap', 'wp_login', 'dzn_view_own_portal_schedule', 'teacher_role_integrity_drift',
    "teacher_principal_links WHERE wordpress_user_id=%d AND status='active' AND revoked_at IS NULL",
) as $needle) {
    $assert(str_contains($authority, $needle), 'TeacherRoleAuthority missing required control: ' . $needle);
}
$claimService = $read($root . '/src/Core/Application/PrincipalInvitationService.php');
$finalizeStart = strpos($claimService, 'public function finalizeClaim');
$linkStart = strpos($claimService, 'public function linkExistingPrincipal');
$offboardStart = strpos($claimService, 'public function offboard');
$assert($finalizeStart !== false && $linkStart !== false && $offboardStart !== false, 'PrincipalInvitationService claim/link/offboard methods must exist');
$finalizeBlock = substr($claimService, $finalizeStart, $linkStart - $finalizeStart);
$linkBlock = substr($claimService, $linkStart, $offboardStart - $linkStart);
$assert(str_contains($finalizeBlock, 'TeacherRoleAuthority::grantWithinTransaction') && str_contains($finalizeBlock, "teacher_role.granted") && str_contains($finalizeBlock, "clean_user_cache"), 'Claim finalization must grant the Teacher role inside the canonical transaction');
$assert(str_contains($linkBlock, 'TeacherRoleAuthority::grantWithinTransaction') && str_contains($linkBlock, "teacher_role.granted") && str_contains($linkBlock, "clean_user_cache") && !str_contains($linkBlock, '->add_role('), 'Administrator link must grant the Teacher role inside the canonical transaction without a post-commit gap');
$assert(str_contains($claimService, 'TeacherRoleAuthority::mayRemoveTeacherRole($userId)'), 'Offboarding must guard Teacher-role removal against another active principal link');
$assert(str_contains($read($root . '/src/Core/Application/TeacherLifecycleService.php'), 'TeacherRoleAuthority::mayRemoveTeacherRole($userId)'), 'Teacher archive must guard role removal against another active principal link');
$assert(str_contains($read($root . '/src/Core/Application/TeacherOnboardingLifecycleService.php'), 'TeacherRoleAuthority::mayRemoveTeacherRole($userId)'), 'Onboarding reset must guard role removal against another active principal link');
$assert(str_contains($read($root . '/src/Core/Application/ExceptionService.php'), "'teacher_role_integrity_drift'"), 'Operational exception allowlist must include Teacher role drift');
$assert(str_contains($support, 'teacher_role.granted') && str_contains($diagnostic, 'teacher_role.granted'), 'Role integrity diagnostics must include the platform role-grant audit event');
require __DIR__ . '/teacher-role-integrity-unit.php';

echo "Teacher role integrity contract passed\n";
