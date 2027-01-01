<?php
/**
 * Teacher role integrity contract.
 *
 * Covers the 2026-12-27 Masoud Fatolahi incident investigation baseline:
 * - WordPress password recovery must never mutate roles or capabilities.
 * - No platform/theme hook may alter roles on password reset/profile update.
 * - `dzn_teacher` role projection has one transactional-boundary authority:
 *   canonical claim/link/revoke transitions commit first, then reconcile under
 *   the self-same per-principal lock used by link and revoke.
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
$assert(preg_match('/add_filter\s*\(\s*[\'"]user_has_cap[\'"]/', $read($root . '/src/Core/Application/TeacherRoleAuthority.php')) !== 1, 'Teacher role authority must not install a global user_has_cap override.');

/* 3. Teacher-role removal has one allowlisted authority and every writer is audited. */
$allowedRemovers = array('platform/src/Core/Application/TeacherRoleAuthority.php');
$foundRemovers = array();
foreach ($platformFiles as $path) {
    $source = (string) file_get_contents($path);
    if (str_contains($source, '->remove_role(') || str_contains($source, 'remove_role(')) {
        $foundRemovers[] = str_replace($project . '/', '', $path);
    }
}
sort($foundRemovers);
$sortedAllowed = $allowedRemovers;
sort($sortedAllowed);
$assert($foundRemovers === $sortedAllowed, 'Teacher-role removal writers drifted from the single authority: ' . implode(', ', $foundRemovers));
foreach ($themeFiles as $path) {
    $source = (string) file_get_contents($path);
    $assert(!str_contains($source, 'remove_role') && !str_contains($source, 'add_role'), 'Theme code must never mutate the Teacher role: ' . basename($path));
}
$allowlistedGrants = array(
    'platform/src/Core/Application/TeacherRoleAuthority.php' => true,
    'platform/src/Core/Infrastructure/Migration/Migrator.php' => true,
);
$foundGrants = array();
foreach ($platformFiles as $path) {
    $source = (string) file_get_contents($path);
    if (str_contains($source, '->add_role(') || preg_match('/\badd_role\s*\(\s*[\'"]dzn_teacher[\'"]/', $source) === 1) {
        $foundGrants[] = str_replace($project . '/', '', $path);
    }
}
foreach ($foundGrants as $grantPath) {
    $assert(isset($allowlistedGrants[$grantPath]), 'Teacher-role grant writer is not allowlisted: ' . $grantPath);
}

$auditExpectations = array(
    'platform/src/Core/Application/TeacherRoleAuthority.php' => array(
        'reconcileLocked', 'teacher_role.granted', 'teacher_role.removed', 'teacher_role_integrity_drift',
        'canReadOwnSchedule', 'withLocks', 'GET_LOCK', 'RELEASE_LOCK', 'hasActiveTeacherAuthority',
        'clean_user_cache', 'wp_login', 'dzn_view_own_portal_schedule',
    ),
    'platform/src/Core/Application/TeacherOnboardingLifecycleService.php' => array(
        'teacher_onboarding.reset', 'teacher_onboarding.access_unlinked',
        'TeacherRoleAuthority::reconcileLocked', 'TeacherRoleAuthority::withLock',
        'Teacher dependency read failed',
    ),
    'platform/src/Core/Application/PrincipalInvitationService.php' => array(
        'teacher_principal.offboarded', 'teacher_principal.admin_linked', 'teacher_principal.claim_finalized',
        'TeacherRoleAuthority::reconcileLocked', 'TeacherRoleAuthority::withLocks', 'Claim principal conflicts with durable attempt',
    ),
    'platform/src/Core/Application/TeacherLifecycleService.php' => array(
        'teacher.archived', 'teacher.restored', 'TeacherRoleAuthority::reconcileLocked', 'TeacherRoleAuthority::withLock',
    ),
    'platform/src/Portals/TeacherInvitationController.php' => array(
        'finalizeClaim', 'TeacherRoleAuthority::reconcileForUser', 'beginExistingClaim',
    ),
);
foreach ($auditExpectations as $relative => $needles) {
    $source = $read($project . '/' . $relative);
    foreach ($needles as $needle) {
        $assert(str_contains($source, $needle), $relative . ' is missing expected role lifecycle evidence: ' . $needle);
    }
    $assert(!str_contains($source, 'set_role('), $relative . ' must not replace unrelated roles');
}
$controller = $read($project . '/platform/src/Portals/TeacherInvitationController.php');
$assert(!str_contains($controller, 'add_role') && !str_contains($controller, 'remove_role'), 'Invitation controller must not write Teacher roles outside the authority.');
foreach (array('PrincipalInvitationService.php', 'TeacherLifecycleService.php', 'TeacherOnboardingLifecycleService.php') as $file) {
    $source = $read($root . '/src/Core/Application/' . $file);
    $assert(!str_contains($source, '->add_role(') && !str_contains($source, '->remove_role('), $file . ' must delegate role projection to TeacherRoleAuthority.');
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

/* 7. Durable role authority: post-commit reconciliation under lock, guarded removal,
   owner-scoped schedule fallback, no authorization-time writes, drift alert. */
$plugin = $read($project . '/platform/delnavazan-platform.php');
$authority = $read($root . '/src/Core/Application/TeacherRoleAuthority.php');
foreach (array('TeacherRoleAuthority::register()') as $needle) {
    $assert(str_contains($plugin, $needle), 'Plugin bootstrap must register TeacherRoleAuthority: ' . $needle);
}
foreach (array(
    'withLocks', 'reconcileLocked', 'reconcileForUser', 'canReadOwnSchedule', 'recordDriftForUser',
    'teacher_role_integrity_drift', "teacher_principal_links WHERE wordpress_user_id=%d AND status='active' AND revoked_at IS NULL",
    'dzn_teacher_role_lock_waiting', 'dzn_teacher_role_lock_acquired', 'dzn_teacher_role_lock_timeout',
) as $needle) {
    $assert(str_contains($authority, $needle), 'TeacherRoleAuthority missing required control: ' . $needle);
}
$assert(!str_contains($authority, 'grantWithinTransaction') && preg_match('/add_filter\s*\(\s*[\'"]user_has_cap[\'"]/', $authority) !== 1, 'Role writes must not occur inside the canonical transaction or a capability-filter override.');
$claimService = $read($root . '/src/Core/Application/PrincipalInvitationService.php');
$finalizeStart = strpos($claimService, 'public function finalizeClaim');
$linkStart = strpos($claimService, 'public function linkExistingPrincipal');
$offboardStart = strpos($claimService, 'public function offboard');
$assert($finalizeStart !== false && $linkStart !== false && $offboardStart !== false, 'PrincipalInvitationService claim/link/offboard methods must exist');
$finalizeBlock = substr($claimService, $finalizeStart, $linkStart - $finalizeStart);
$linkBlock = substr($claimService, $linkStart, $offboardStart - $linkStart);
$assert(str_contains($finalizeBlock, 'TeacherRoleAuthority::reconcileLocked') && str_contains($finalizeBlock, 'TeacherRoleAuthority::withLocks') && !str_contains($finalizeBlock, 'add_role') && !str_contains($finalizeBlock, 'grantWithinTransaction'), 'Claim finalization must reconcile role after canonical commit under lock, never inside the transaction.');
$assert(str_contains($finalizeBlock, "if(\$attempt->state==='finalized'){\$this->repo->commit();return;}"), 'Finalized claim replay must be non-mutating.');
$assert(str_contains($linkBlock, 'TeacherRoleAuthority::reconcileLocked') && str_contains($linkBlock, 'TeacherRoleAuthority::withLocks') && !str_contains($linkBlock, '->add_role('), 'Administrator link must reconcile role after canonical commit under lock without a separate role write.');
$assert(str_contains($claimService, 'TeacherRoleAuthority::reconcileLocked($userId,\'offboard\'') && !str_contains($claimService, 'mayRemoveTeacherRole'), 'Offboarding must reconcile Teacher-role removal under the principal lock.');
$assert(str_contains($read($root . '/src/Core/Application/TeacherLifecycleService.php'), 'TeacherRoleAuthority::reconcileLocked') && !str_contains($read($root . '/src/Core/Application/TeacherLifecycleService.php'), 'mayRemoveTeacherRole'), 'Teacher archive must reconcile role removal under the principal lock');
$onboarding = $read($root . '/src/Core/Application/TeacherOnboardingLifecycleService.php');
$assert(str_contains($onboarding, 'TeacherRoleAuthority::reconcileLocked') && str_contains($onboarding, 'TeacherRoleAuthority::withLock') && !str_contains($onboarding, 'mayRemoveTeacherRole'), 'Onboarding reset must reconcile role removal under the principal lock');
$assert(str_contains($onboarding, "if ((string) (\$wpdb->last_error ?? '') !== '') throw new \\RuntimeException('Teacher dependency read failed"), 'Onboarding cleanup must fail closed on dependency read errors.');
$assert(!str_contains($onboarding, 'wp_delete_user') && !str_contains($onboarding, 'isExclusiveOnboardingAccount'), 'Onboarding reset must preserve the WordPress account and never delete it.');
$assert(str_contains($read($root . '/src/Core/Application/ExceptionService.php'), "'teacher_role_integrity_drift'"), 'Operational exception allowlist must include Teacher role drift');
$assert(str_contains($support, 'teacher_role.granted') && str_contains($support, 'teacher_role.removed') && str_contains($diagnostic, 'teacher_role.granted') && str_contains($diagnostic, 'teacher_role.removed'), 'Role integrity diagnostics must include the platform role grant and removal audit events');
$portalOwner = $read($root . '/src/Portals/PortalOwnerPorts.php');
$assert(str_contains($portalOwner, 'bool $ownerScheduleRead=false') && str_contains($portalOwner, '!$scheduleAllowed&&$ownerScheduleRead'), 'Owner-scoped schedule fallback must be opt-in at read call sites and off by default for Join/action policy.');
$upcomingRead = $read($root . '/src/Portals/TeacherUpcomingBookingReadService.php');
$provisioningRead = $read($root . '/src/Portals/TeacherBookingProvisioningReadService.php');
$briefingRead = $read($root . '/src/Core/Application/TeacherClassroomBriefingReadService.php');
$portalRead = $read($root . '/src/Portals/PortalAuthenticatedReadService.php');
foreach (array($upcomingRead, $provisioningRead, $briefingRead) as $source) {
    $assert(str_contains($source, 'TeacherRoleAuthority::canReadOwnSchedule'), 'Owner-scoped Teacher schedule read must use the canonical fallback helper.');
}
$assert(str_contains($portalRead, 'null,') && str_contains($portalRead, '$this->principals,') && str_contains($portalRead, '$kind === \'teacher\'') && str_contains($portalRead, '$this->principals, true'), 'Teacher schedule read proofs must opt into owner-scoped fallback; student/other proofs must not.');
foreach (array('platform/src/Integrations/TeacherClassJoinService.php', 'platform/src/Integrations/GoogleWorkspace/MeetClassroomJoinService.php') as $joinFile) {
    $joinSource = $read($project . '/' . $joinFile);
    $assert(str_contains($joinSource, 'PortalAccessPolicy::assertObject(') && !str_contains($joinSource, 'ownerScheduleRead') && !str_contains($joinSource, 'canReadOwnSchedule'), 'Join actions must retain the strict capability policy without the schedule-read fallback: ' . $joinFile);
}
$authoritySource = $read($root . '/src/Core/Application/TeacherRoleAuthority.php');
$controllerSource = $read($root . '/src/Portals/TeacherInvitationController.php');
$serviceSource = $read($root . '/src/Core/Application/PrincipalInvitationService.php');
$assert(str_contains($authoritySource, 'map_meta_cap') && str_contains($authoritySource, 'array_key_exists(self::SCHEDULE_CAPABILITY,$allcaps)') && str_contains($authoritySource, "apply_filters('user_has_cap'") && str_contains($authoritySource, 'array(self::SCHEDULE_CAPABILITY,$wordpressUserId)') && str_contains($authoritySource, '!is_array($filtered)') && !str_contains($authoritySource, '$allcaps[self::SCHEDULE_CAPABILITY]=true'), 'Owner-scoped fallback must honor stored denials, map_meta_cap and native user_has_cap arguments, fail closed on invalid filter output and never synthesize a grant.');
$assert(str_contains($serviceSource, "if(\$ownerId===\$user&&in_array(\$generationOwner->state,['authenticated_principal_pending','principal_ready','finalization_pending'],true))"), 'Legacy bound attempts must resume for the exact authenticated owner.');
$assert(str_contains($read($root . '/src/Core/Infrastructure/Repository/PrincipalInvitationRepository.php'), 'teacher_invitation_generations WHERE secret_digest=%s FOR UPDATE') && str_contains($read($root . '/src/Core/Infrastructure/Repository/PrincipalInvitationRepository.php'), 'teacher_invitations WHERE id=%d FOR UPDATE'), 'Claim start must lock generation then invitation explicitly.');
$assert(str_contains($serviceSource, 'generation -> invitation -> teacher -> attempt'), 'Claim finalization must document and use the shared row-lock order.');
$assert(str_contains($serviceSource, 'generationForUpdate($generationPk)') && str_contains($serviceSource, 'invitationForIdForUpdate($invitationPk)') && str_contains($serviceSource, 'attemptForIdForUpdate($attemptPk)'), 'Claim finalization must lock generation, invitation, teacher then attempt in one order.');
foreach (array('withInvitationTeacherLock', "'claim_start'", "'issue_for_email'", "'issue'", "'revoke'", "'prepare_delivery'", "'record_provisioning_result'", "'require_existing_account'", 'dzn_teacher_invitation_teacher_lock_held', 'dzn_teacher_invitation_recipient_lookup_completed', 'TeacherInvitationIssuanceRetry', 'issueForEmailTransaction') as $needle) {
    $assert(str_contains($serviceSource, $needle), 'Invitation service must serialize existing-Teacher invitation mutations under the per-Teacher lock: ' . $needle);
}
$emailIssueRetryPos = strpos($serviceSource, 'activeTeacherIdForEmailRead($recipient)');
$emailIssueLoopPos = strpos($serviceSource, 'TeacherInvitationIssuanceRetry');
$assert($emailIssueRetryPos !== false && $emailIssueLoopPos !== false && $emailIssueRetryPos < $emailIssueLoopPos, 'Email issuance must re-resolve and bind the Teacher under the per-Teacher lock when the unlocked lookup race changes the target.');
$repositorySource = $read($root . '/src/Core/Infrastructure/Repository/PrincipalInvitationRepository.php');
foreach (array('teacherIdForGenerationRead', 'teacherIdForSecretRead', 'activeTeacherIdForEmailRead', 'withInvitationTeacherLock', 'delivery_finish', 'delivery_fail_pending', 'Invitation generation lookup failed', 'Invitation delivery outbox lookup failed', 'Invitation lookup failed', 'Teacher lookup failed') as $needle) {
    $assert(str_contains($repositorySource, $needle), 'Invitation repository delivery/read helpers must participate in per-Teacher lock discovery and fail closed on locking-read errors: ' . $needle);
}
$lockPos = strpos($finalizeBlock, 'attemptForIdForUpdate($attemptPk)');
$nowPos = strpos($finalizeBlock, '$now=current_time(');
$expiredPos = strpos($finalizeBlock, 'expired((string)$generation->expires_at,$now)');
$assert($lockPos !== false && $nowPos !== false && $expiredPos !== false && $lockPos < $nowPos && $nowPos < $expiredPos, 'Finalization must refresh the clock after acquiring all row locks and before the expiry decision.');
$assert(str_contains($read($root . '/src/Core/Application/TeacherOnboardingLifecycleService.php'), "TeacherRoleAuthority::withLock('t', \$teacherId") && str_contains($read($root . '/src/Core/Application/TeacherLifecycleService.php'), "TeacherRoleAuthority::withLock('t',\$teacherId") && str_contains($serviceSource, "TeacherRoleAuthority::withLock('t',\$teacherId"), 'All invitation/teacher lifecycle mutations must use the per-Teacher lock before row locks.');
$assert(str_contains($serviceSource, 'claimCommandForSecret') && str_contains($controllerSource, 'claimCommandForSecret') && !str_contains($controllerSource, 'teacher-claim-'), 'Invitation browser retries must reuse the stable command for the same secret.');
foreach (array('already_pending', 'existing_account_required', 'recovery_required', 'authenticated_resume', 'new_provisioning', 'Established WordPress principal does not match invitation recipient') as $needle) {
    $assert(str_contains($serviceSource, $needle), 'Claim-start/result binding control is missing: ' . $needle);
}
$assert(str_contains($controllerSource, "'already_pending' === \$outcome") && str_contains($controllerSource, "'new_provisioning' !== \$outcome") && str_contains($controllerSource, "'' === \$recipient || ! is_email( \$recipient )") && str_contains($controllerSource, "'recovery_required' === \$outcome"), 'Invitation controller must reject pending/recovery outcomes and never create an account without a validated frozen recipient.');
$assert(str_contains($read($root . '/src/Core/Application/TeacherLifecycleService.php'), 'use ($teacherId,$lockUserId)') && str_contains($claimService, 'use ($teacherId,$reason,$lockUserId)'), 'Lifecycle callbacks must capture the locked principal ID.');
$onboardingSource = $read($root . '/src/Core/Application/TeacherOnboardingLifecycleService.php');
$assert(str_contains($onboardingSource, '$operationId') && str_contains($onboardingSource, "'teacher-reset-user:' . \$teacherId . ':' . \$userId . ':' . \$operationId"), 'Reset audit evidence must be tied to the reset operation rather than a wall-clock second.');
$assert(str_contains($onboardingSource, "'invitation-cleanup:' . \$teacherId . ':' . \$operationId") && str_contains($onboardingSource, "'teacher-remove:' . \$teacherId . ':' . \$operationId"), 'Invitation cleanup and removal audit evidence must be tied to the operation UUID rather than a wall-clock second.');
$scheduler = $read($project . '/platform/tests/post-intro-enrolment-automation-runtime.php');
$runtimeTest = $read($root . '/tests/teacher-role-integrity-runtime.php');
$assert(str_contains($scheduler, "require __DIR__ . '/teacher-role-integrity-runtime.php'") && str_contains($runtimeTest, 'teacher_id') && str_contains($runtimeTest, 'booking_classes'), 'The role runtime proof must be wired to the required runtime check with canonical and introductory class rows.');
foreach (array('already_pending', 'new_provisioning', 'recovery_required', 'booking_request_intro_outcomes', 'do_not_allow', 'stored per-user false', 'dzn_pia_booking_fixture', 'legacy principal_ready attempt must resume', 'legacy authenticated_principal_pending attempt must resume', 'mismatched authenticated user', 'dzn_tri_race_pair', 'args[1]', 'dzn_tri_race_against_paused', 'race-revoke', 'race-reissue', 'DZN_TEACHER_ROLE_GENERATION_EXPIRY', 'waiting past expiry', 'revocation-winning finalization', 'DZN_RACE_ACQUIRED_MARKER', 'issue_email', 'DZN_RACE_PAUSE_EMAIL_MARKER', 'runtime-email-race', 'Teacher already has a linked account', 'accepted_by_transport_outcome_unrecorded', 'delivery lock contention', 'two-dispatcher', 'tri-two-dispatch', 'DZN_RACE_PAUSE_MAIL_MARKER', 'competing dispatcher must treat the already-prepared generation as a no-op', 'two dispatchers must perform exactly one email attempt', 'dispatch_state_unverified', 'tri-read-failure', '__missing_generation_lock_probe', '__missing_outbox_lock_probe', 'unverified dispatch state must surface an explicit operator warning', 'tri-reissue-read-failure', 'committed reissue must leave the prior generation superseded', 'reissue warning must say issuance was saved while dispatch is unverified') as $needle) {
    $assert(str_contains($runtimeTest, $needle), 'Runtime fixture is missing required proof coverage: ' . $needle);
}
$helperSource = $read($root . '/tests/teacher-role-race-helper.php');
foreach (array("'issue_email'", "'deliver'", 'action === \'deliver\'', 'dzn_teacher_invitation_recipient_lookup_completed', 'DZN_RACE_PAUSE_EMAIL_MARKER', 'DZN_RACE_PAUSE_MAIL_MARKER', 'dzn_teacher_role_lock_waiting', 'dzn_teacher_role_lock_acquired', 'DZN_RACE_ACQUIRED_MARKER') as $needle) {
    $assert(str_contains($helperSource, $needle), 'Race helper is missing required deterministic coordination: ' . $needle);
}
$workerSource = $read($root . '/src/Core/Application/TeacherInvitationDeliveryWorker.php');
$prepFailPos = strpos($workerSource, 'delivery_preparation_failed');
$sendPos = strpos($workerSource, 'DelnavazanEmailRenderer::send');
$outcomePos = strpos($workerSource, 'recordKnownDeliveryOutcome');
$assert($prepFailPos !== false && $sendPos !== false && $outcomePos !== false && $prepFailPos < $sendPos && $sendPos < $outcomePos && str_contains($workerSource, 'accepted_by_transport_outcome_unrecorded') && str_contains($workerSource, "'mail_transport_exception':'mail_transport_rejected'") && str_contains($workerSource, "'not_prepared'") && str_contains($workerSource, 'dispatch_state_unverified') && !str_contains($workerSource, 'failPreparedDelivery'), 'Invitation delivery must close only still-pending rows before preparation, never terminalize another dispatcher prepared row, separate transport handoff, retry owned outcome persistence without resending, and report unresolved outcomes.');
require __DIR__ . '/teacher-role-integrity-unit.php';

echo "Teacher role integrity contract passed\n";
