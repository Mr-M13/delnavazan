<?php
/**
 * Disposable WordPress/MariaDB runtime proof for the Teacher role authority.
 *
 * Invoked from post-intro-enrolment-automation-runtime.php in the required
 * Post-intro runtime lifecycle job. Synthetic identities only; no provider call.
 *
 * Proves:
 * - finalized claim replay after offboard, archive and role-only onboarding reset
 *   is non-mutating and never restores the Teacher role;
 * - role-only reset preserves accounts, unrelated roles, direct grants, guardian
 *   authority and historical-link accounts (no WordPress account deletion path);
 * - existing-account and provisioned-account claims preserve unrelated roles,
 *   recover after lost role projection, and resume an interrupted pending claim
 *   under the same deterministic command after a real lock timeout;
 * - a failed canonical claim never publishes a role to another connection;
 * - authenticated Classes reads with real owned canonical and introductory rows
 *   survive role drift only for the exact active principal, explicit denials
 *   (role-present and roleless) are respected, Join remains strict and writes
 *   remain capability-gated;
 * - offboard, relink and role-only reset serialize on the same principal lock
 *   across two database connections.
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Teacher role integrity runtime refused.\n");
    exit(1);
}
use Delnavazan\Platform\Core\Application\PrincipalInvitationService;
use Delnavazan\Platform\Core\Application\TeacherLifecycleService;
use Delnavazan\Platform\Core\Application\TeacherOnboardingLifecycleService;
use Delnavazan\Platform\Core\Application\TeacherRoleAuthority;
use Delnavazan\Platform\Core\Application\TeacherClassNoteService;
use Delnavazan\Platform\Portals\PortalAccessPolicy;
use Delnavazan\Platform\Portals\PortalAuthenticatedReadService;
use Delnavazan\Platform\Portals\PortalPrincipalResolver;
use Delnavazan\Platform\Portals\TeacherUpcomingBookingReadService;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$adminId = 1;
wp_set_current_user($adminId);
if (!function_exists('wp_delete_user')) require_once ABSPATH . 'wp-admin/includes/user.php';

$GLOBALS['dzn_tri_admin'] = $adminId;
$GLOBALS['dzn_tri_p'] = $p;
$GLOBALS['dzn_tri_suffix'] = substr(hash('sha256', wp_generate_uuid4()), 0, 12);
$GLOBALS['dzn_tri_created_users'] = array();
$GLOBALS['dzn_tri_created_grants'] = array();
$suffix = (string) $GLOBALS['dzn_tri_suffix'];
$fixtureRestore = null;
$service = new PrincipalInvitationService();

function dzn_tri_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('Teacher role integrity runtime: ' . $message);
}
function dzn_tri_fresh_user(int $userId) {
    if (function_exists('clean_user_cache')) clean_user_cache($userId);
    if (function_exists('wp_cache_delete')) {
        wp_cache_delete($userId, 'users');
        wp_cache_delete($userId, 'user_meta');
    }
    return get_userdata($userId);
}
function dzn_tri_roles(int $userId): array {
    $user = dzn_tri_fresh_user($userId);
    return $user ? array_values(array_unique(array_map('strval', (array) $user->roles))) : array();
}
function dzn_tri_user_for_email(string $email, string $role): int {
    $login = 'tri-' . substr(hash('sha256', $email), 0, 24);
    $id = wp_insert_user(array(
        'user_login' => $login,
        'user_pass' => wp_generate_password(32, true, true),
        'user_email' => $email,
        'role' => $role,
    ));
    if (is_wp_error($id)) throw new RuntimeException('Teacher role runtime user creation failed: ' . $id->get_error_code());
    return (int) $id;
}
function dzn_tri_issue(PrincipalInvitationService $service, string $label): array {
    $adminId = (int) ($GLOBALS['dzn_tri_admin'] ?? 1);
    $suffix = (string) ($GLOBALS['dzn_tri_suffix'] ?? '');
    wp_set_current_user($adminId);
    $recipient = 'tri-' . $label . '-' . $suffix . '@teacher-role-runtime.invalid';
    $issued = $service->issueForEmail($recipient, 900, 'dzn-tri-issue-' . $label . '-' . $suffix);
    $teacherId = (int) ($issued['teacher_id'] ?? 0);
    $generationId = (int) ($issued['generation_id'] ?? 0);
    dzn_tri_assert($teacherId > 0 && $generationId > 0, $label . ': invitation issuance failed');
    $payload = $service->prepareDelivery($generationId);
    $secret = (string) ($payload['secret'] ?? '');
    dzn_tri_assert(strlen($secret) === 64, $label . ': invitation secret preparation failed');
    return array($teacherId, $recipient, $secret);
}
function dzn_tri_claim_existing(PrincipalInvitationService $service, string $label, string $role = 'subscriber'): array {
    $adminId = (int) ($GLOBALS['dzn_tri_admin'] ?? 1);
    wp_set_current_user($adminId);
    [$teacherId, $email, $secret] = dzn_tri_issue($service, $label);
    $userId = dzn_tri_user_for_email($email, $role);
    $GLOBALS['dzn_tri_created_users'][] = $userId;
    wp_set_current_user($userId);
    $command = PrincipalInvitationService::claimCommandForSecret($secret);
    $attemptId = $service->beginExistingClaim($secret, $userId, $command);
    $service->finalizeClaim($command, $userId, $attemptId);
    wp_set_current_user($adminId);
    return array('teacher_id' => $teacherId, 'user_id' => $userId, 'email' => $email, 'secret' => $secret, 'command' => $command, 'attempt_id' => $attemptId);
}
function dzn_tri_audit_count(string $event, int $teacherId): int {
    global $wpdb;
    $p = (string) ($GLOBALS['dzn_tri_p'] ?? ($wpdb->prefix . 'dzn_'));
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type=%s AND aggregate_type='teacher' AND aggregate_id=%d",
        $event, $teacherId
    ));
}
function dzn_tri_active_link(int $teacherId): ?object {
    global $wpdb;
    $p = (string) ($GLOBALS['dzn_tri_p'] ?? ($wpdb->prefix . 'dzn_'));
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$p}teacher_principal_links WHERE teacher_id=%d AND status='active' AND revoked_at IS NULL",
        $teacherId
    ));
}
function dzn_tri_attempt_state(int $attemptId): string {
    global $wpdb;
    $p = (string) ($GLOBALS['dzn_tri_p'] ?? ($wpdb->prefix . 'dzn_'));
    return (string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}account_claim_attempts WHERE id=%d", $attemptId));
}
/**
 * Run a parent lifecycle call while a second WordPress/database connection holds the
 * exact principal advisory lock. The releaser releases the lock after the requested delay.
 *
 * @return array{result:mixed,error:?\Throwable,elapsed:float}
 */
function dzn_tri_with_held_lock(int $userId, callable $parentCall, int $delayMicroseconds = 1200000): array {
    $base = rtrim(sys_get_temp_dir(), '/') . '/dzn-tri-lock-' . bin2hex(random_bytes(6));
    $locked = $base . '.locked';
    $release = $base . '.release';
    $env = getenv();
    if (!is_array($env)) $env = array();
    $env = array_merge($env, array(
        'DZN_TEACHER_ROLE_LOCK_HOLD' => 'authority',
        'DZN_WP_ROOT' => ABSPATH,
        'DZN_RACE_USER' => (string) $userId,
        'DZN_RACE_LOCKED' => $locked,
        'DZN_RACE_RELEASE' => $release,
    ));
    $holder = proc_open(array(PHP_BINARY, __DIR__ . '/teacher-role-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $holderPipes, null, $env);
    if (!is_resource($holder)) throw new RuntimeException('Teacher role lock holder could not start');
    $deadline = microtime(true) + 10.0;
    while (!is_file($locked) && microtime(true) < $deadline) usleep(20000);
    if (!is_file($locked)) {
        @unlink($locked); @unlink($release);
        throw new RuntimeException('Teacher role lock holder did not acquire the principal lock');
    }
    $releaser = proc_open(array(PHP_BINARY, '-r', 'usleep((int)$argv[1]); file_put_contents($argv[2], "go");', (string) $delayMicroseconds, $release), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $releasePipes, null, $env);
    if (!is_resource($releaser)) throw new RuntimeException('Teacher role lock releaser could not start');
    $started = microtime(true);
    $result = null;
    $error = null;
    try {
        $result = $parentCall();
    } catch (Throwable $caught) {
        $error = $caught;
    }
    $elapsed = microtime(true) - $started;
    $releaseOut = (string) stream_get_contents($releasePipes[1]);
    $releaseErr = (string) stream_get_contents($releasePipes[2]);
    fclose($releasePipes[1]);
    fclose($releasePipes[2]);
    $releaseExit = proc_close($releaser);
    $holderOut = (string) stream_get_contents($holderPipes[1]);
    $holderErr = (string) stream_get_contents($holderPipes[2]);
    fclose($holderPipes[1]);
    fclose($holderPipes[2]);
    $holderExit = proc_close($holder);
    @unlink($locked);
    @unlink($release);
    dzn_tri_assert($releaseExit === 0, 'lock releaser must exit successfully: ' . $releaseOut . $releaseErr);
    $holderResult = json_decode($holderOut, true);
    dzn_tri_assert($holderExit === 0 && is_array($holderResult) && !empty($holderResult['ok']), 'lock holder must release cleanly: ' . $holderOut . $holderErr);
    return array('result' => $result, 'error' => $error, 'elapsed' => $elapsed);
}

try {
    // 1. Existing-account claim grants additively; finalized replay is non-mutating;
    //    cleanup retry through login is durable.
    $a = dzn_tri_claim_existing($service, 'existing-a');
    $rolesA = dzn_tri_roles($a['user_id']);
    dzn_tri_assert(in_array('dzn_teacher', $rolesA, true) && in_array('subscriber', $rolesA, true), 'existing claim must grant dzn_teacher additively');
    $linkA = dzn_tri_active_link($a['teacher_id']);
    dzn_tri_assert($linkA !== null && (int) $linkA->wordpress_user_id === $a['user_id'], 'existing claim must establish the active canonical link');
    $grantsA = dzn_tri_audit_count('teacher_role.granted', $a['teacher_id']);
    dzn_tri_assert($grantsA >= 1, 'existing claim must write teacher_role.granted audit evidence');
    $service->finalizeClaim($a['command'], $a['user_id'], $a['attempt_id']);
    dzn_tri_assert(dzn_tri_audit_count('teacher_role.granted', $a['teacher_id']) === $grantsA && in_array('dzn_teacher', dzn_tri_roles($a['user_id']), true), 'finalized replay before revocation must be a no-op');

    wp_set_current_user($adminId);
    $service->offboard($a['teacher_id'], 'runtime_offboard_replay');
    $rolesA = dzn_tri_roles($a['user_id']);
    dzn_tri_assert(!in_array('dzn_teacher', $rolesA, true) && in_array('subscriber', $rolesA, true), 'offboard must remove only the Teacher role');
    dzn_tri_assert(dzn_tri_audit_count('teacher_role.removed', $a['teacher_id']) >= 1, 'offboard must write teacher_role.removed audit evidence');
    $service->finalizeClaim($a['command'], $a['user_id'], $a['attempt_id']);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($a['user_id']), true), 'finalized replay after offboard must never restore dzn_teacher');
    wp_set_current_user($a['user_id']);
    $resumeRejected = false;
    try { $service->beginExistingClaim($a['secret'], $a['user_id'], 'dzn-tri-run-resume-offboard-' . $suffix); }
    catch (Throwable $error) { $resumeRejected = true; }
    dzn_tri_assert($resumeRejected && !in_array('dzn_teacher', dzn_tri_roles($a['user_id']), true), 'revoked invitation secret must not restore Teacher role');

    wp_set_current_user($adminId);
    $stale = dzn_tri_fresh_user($a['user_id']);
    $stale->add_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($a['user_id']);
    $loginUser = dzn_tri_fresh_user($a['user_id']);
    do_action('wp_login', (string) $loginUser->user_login, $loginUser);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($a['user_id']), true), 'login reconciliation must retry and remove a stale Teacher role after revocation');

    // 2. Archive and role-only onboarding reset replay after revocation are non-mutating.
    $b = dzn_tri_claim_existing($service, 'archive-b');
    wp_set_current_user($adminId);
    (new TeacherLifecycleService())->archive($b['teacher_id']);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($b['user_id']), true), 'archive must remove dzn_teacher');
    $service->finalizeClaim($b['command'], $b['user_id'], $b['attempt_id']);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($b['user_id']), true), 'finalized replay after archive must never restore dzn_teacher');
    dzn_tri_assert(dzn_tri_active_link($b['teacher_id']) === null, 'archive must leave no active Teacher link');

    $c = dzn_tri_claim_existing($service, 'reset-c');
    wp_set_current_user($adminId);
    $resetResult = (new TeacherOnboardingLifecycleService())->resetOnboarding($c['teacher_id'], 'runtime_reset_replay');
    dzn_tri_assert(!empty($resetResult['linked_user_id']) && $resetResult['deleted_user'] === false, 'reset must preserve the WordPress account');
    $rolesC = dzn_tri_roles($c['user_id']);
    dzn_tri_assert(!in_array('dzn_teacher', $rolesC, true) && in_array('subscriber', $rolesC, true), 'reset must remove only the Teacher role');
    $service->finalizeClaim($c['command'], $c['user_id'], $c['attempt_id']);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($c['user_id']), true), 'finalized replay after reset must never restore dzn_teacher');

    // Role-only reset preserves a previously exclusive-looking account, direct grants,
    // guardian authority and historical-link accounts.
    $d = dzn_tri_claim_existing($service, 'reset-d', 'dzn_teacher');
    $dUser = dzn_tri_fresh_user($d['user_id']);
    $dUser->add_role('dzn_student');
    $dUser->add_cap('dzn_view_own_portal_schedule');
    if (function_exists('clean_user_cache')) clean_user_cache($d['user_id']);
    $fixtureData = get_option('dzn_phase_2a2j_fixture');
    $studentForGrant = (int) ($fixtureData['sources'][1]['student_id'] ?? 0);
    if ($studentForGrant > 0) {
        $now = gmdate('Y-m-d H:i:s');
        $grantInserted = $wpdb->insert($p . 'student_acceptance_authority_grants', array(
            'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(), 'student_id' => $studentForGrant,
            'acting_wordpress_user_id' => $d['user_id'], 'authority_type' => 'guardian_representative',
            'authority_scope' => 'service_acceptance', 'state' => 'active', 'active_slot' => 1,
            'effective_from' => $now, 'effective_until' => null, 'verification_basis' => 'synthetic_runtime_fixture',
            'evidence_channel' => 'runtime_fixture', 'evidence_reference' => 'teacher-role-runtime-' . $suffix, 'evidence_at' => $now,
            'version' => 1, 'granted_at' => $now, 'granted_by' => $adminId, 'created_at' => $now, 'updated_at' => $now,
            'created_by' => $adminId, 'updated_by' => $adminId,
        ));
        dzn_tri_assert($grantInserted === 1, 'guardian authority fixture must persist');
        $GLOBALS['dzn_tri_created_grants'][] = (int) $wpdb->insert_id;
    }
    wp_set_current_user($adminId);
    $resetD = (new TeacherOnboardingLifecycleService())->resetOnboarding($d['teacher_id'], 'runtime_reset_role_only');
    dzn_tri_assert($resetD['deleted_user'] === false && dzn_tri_fresh_user($d['user_id']) !== false, 'reset must never delete a WordPress account');
    $rolesD = dzn_tri_roles($d['user_id']);
    dzn_tri_assert(!in_array('dzn_teacher', $rolesD, true) && in_array('dzn_student', $rolesD, true), 'reset must remove only the Teacher role and preserve unrelated roles');
    dzn_tri_assert(user_can($d['user_id'], 'dzn_view_own_portal_schedule'), 'reset must preserve an unrelated direct capability grant');
    if ($studentForGrant > 0) {
        dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}student_acceptance_authority_grants WHERE acting_wordpress_user_id=%d AND state='active'", $d['user_id'])) === 1, 'reset must preserve guardian authority');
    }
    $resetD2 = (new TeacherOnboardingLifecycleService())->resetOnboarding($d['teacher_id'], 'runtime_reset_historical_link');
    dzn_tri_assert($resetD2['deleted_user'] === false && dzn_tri_fresh_user($d['user_id']) !== false, 'historical-link reset must preserve the account');
    $service->finalizeClaim($d['command'], $d['user_id'], $d['attempt_id']);
    dzn_tri_assert(dzn_tri_fresh_user($d['user_id']) !== false && !in_array('dzn_teacher', dzn_tri_roles($d['user_id']), true), 'finalized replay after role-only reset must not recreate role or account');

    // 3. Provisioned-account claim + login recovery after lost projection.
    wp_set_current_user($adminId);
    [$teacherE, $emailE, $secretE] = dzn_tri_issue($service, 'provision-e');
    $provisionCommand = PrincipalInvitationService::claimCommandForSecret($secretE);
    $claimE = $service->beginProvisioning($secretE, $provisionCommand);
    dzn_tri_assert((int) ($claimE['attempt_id'] ?? 0) > 0, 'provisioning claim must start');
    $userE = dzn_tri_user_for_email($emailE, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userE;
    $service->recordProvisioningResult($provisionCommand, $userE, true);
    $service->finalizeClaim($provisionCommand, $userE, (int) $claimE['attempt_id']);
    $rolesE = dzn_tri_roles($userE);
    dzn_tri_assert(in_array('dzn_teacher', $rolesE, true) && in_array('subscriber', $rolesE, true), 'provisioned claim must grant dzn_teacher additively');
    $uE = dzn_tri_fresh_user($userE);
    $uE->remove_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($userE);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($userE), true), 'simulated lost role projection must remove dzn_teacher');
    $loginE = dzn_tri_fresh_user($userE);
    do_action('wp_login', (string) $loginE->user_login, $loginE);
    dzn_tri_assert(in_array('dzn_teacher', dzn_tri_roles($userE), true), 'login reconciliation must recover the provisioned account role');
    $loginGrantAudit = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_role.granted' AND aggregate_id=%d AND safe_detail LIKE %s",
        $teacherE, '%source=login_reconciliation%'
    ));
    dzn_tri_assert($loginGrantAudit >= 1, 'login recovery must be durably audited');

    // Existing-account same-invitation retry after lost role projection.
    $f = dzn_tri_claim_existing($service, 'existing-f');
    $uF = dzn_tri_fresh_user($f['user_id']);
    $uF->remove_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($f['user_id']);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($f['user_id']), true), 'simulated existing-account lost projection must remove dzn_teacher');
    wp_set_current_user($f['user_id']);
    $resumeCommand = PrincipalInvitationService::claimCommandForSecret($f['secret']);
    $resumeAttempt = $service->beginExistingClaim($f['secret'], $f['user_id'], $resumeCommand);
    dzn_tri_assert($resumeAttempt === $f['attempt_id'], 'same invitation must resume the finalized attempt for the same authenticated principal');
    $service->finalizeClaim($resumeCommand, $f['user_id'], $resumeAttempt);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($f['user_id']), true), 'finalized resume replay itself must not mutate the role');
    TeacherRoleAuthority::reconcileForUser($f['user_id'], 'claim_complete', $f['user_id'], $f['command']);
    dzn_tri_assert(in_array('dzn_teacher', dzn_tri_roles($f['user_id']), true), 'claim completion reconciliation must recover the existing account role');

    // 4. A failed canonical claim never publishes a role to another connection;
    //    restoring the same deterministic command then retries the pending claim.
    wp_set_current_user($adminId);
    [$teacherH, $emailH, $secretH] = dzn_tri_issue($service, 'failed-h');
    $userH = dzn_tri_user_for_email($emailH, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userH;
    wp_set_current_user($userH);
    $failedCommand = PrincipalInvitationService::claimCommandForSecret($secretH);
    $failedAttempt = $service->beginExistingClaim($secretH, $userH, $failedCommand);
    $generationH = (int) $wpdb->get_var($wpdb->prepare("SELECT generation_id FROM {$p}account_claim_attempts WHERE id=%d", $failedAttempt));
    $originalExpiry = (string) $wpdb->get_var($wpdb->prepare("SELECT expires_at FROM {$p}teacher_invitation_generations WHERE id=%d", $generationH));
    $wpdb->update($p . 'teacher_invitation_generations', array('expires_at' => gmdate('Y-m-d H:i:s', time() - 60)), array('id' => $generationH));
    $claimFailed = false;
    try { $service->finalizeClaim($failedCommand, $userH, $failedAttempt); } catch (Throwable $error) { $claimFailed = true; }
    dzn_tri_assert($claimFailed && dzn_tri_attempt_state($failedAttempt) === 'authenticated_principal_pending', 'failed canonical claim must leave the pending attempt resumable');
    $second = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $capsH = (string) $second->get_var($second->prepare("SELECT meta_value FROM {$wpdb->prefix}usermeta WHERE user_id=%d AND meta_key=%s", $userH, $wpdb->prefix . 'capabilities'));
    dzn_tri_assert(!str_contains($capsH, 'dzn_teacher') && !in_array('dzn_teacher', dzn_tri_roles($userH), true), 'failed canonical claim must not publish a role to another connection');
    $wpdb->update($p . 'teacher_invitation_generations', array('expires_at' => $originalExpiry), array('id' => $generationH));
    $retryAttemptH = $service->beginExistingClaim($secretH, $userH, $failedCommand);
    dzn_tri_assert($retryAttemptH === $failedAttempt, 'same deterministic command must resume the pending existing-account attempt');
    $service->finalizeClaim($failedCommand, $userH, $retryAttemptH);
    dzn_tri_assert(dzn_tri_active_link($teacherH) !== null && in_array('dzn_teacher', dzn_tri_roles($userH), true), 'same-invitation retry must complete the pending existing-account claim');

    // 5. A real lock timeout leaves the attempt pending; the same invitation + stable
    //    command resumes and completes it for both claim modes.
    wp_set_current_user($adminId);
    [$teacherL, $emailL, $secretL] = dzn_tri_issue($service, 'locktimeout-existing-l');
    $userL = dzn_tri_user_for_email($emailL, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userL;
    wp_set_current_user($userL);
    $commandL = PrincipalInvitationService::claimCommandForSecret($secretL);
    $attemptL = $service->beginExistingClaim($secretL, $userL, $commandL);
    $lockL = dzn_tri_with_held_lock($userL, static function () use ($service, $commandL, $userL, $attemptL) {
        $service->finalizeClaim($commandL, $userL, $attemptL);
        return 'unexpected';
    }, 11200000);
    dzn_tri_assert($lockL['error'] instanceof Throwable && str_contains($lockL['error']->getMessage(), 'teacher_role_lock_unavailable'), 'lock timeout must fail closed before canonical commit');
    dzn_tri_assert($lockL['elapsed'] >= 1.0 && dzn_tri_attempt_state($attemptL) === 'authenticated_principal_pending', 'lock timeout must leave the pending claim intact and have waited on the contested lock');
    wp_set_current_user($userL);
    $retryL = $service->beginExistingClaim($secretL, $userL, $commandL);
    dzn_tri_assert($retryL === $attemptL, 'existing-account retry must resume the same pending attempt');
    $service->finalizeClaim($commandL, $userL, $retryL);
    dzn_tri_assert(dzn_tri_active_link($teacherL) !== null && in_array('dzn_teacher', dzn_tri_roles($userL), true), 'existing-account retry after lock timeout must complete');

    wp_set_current_user($adminId);
    [$teacherM, $emailM, $secretM] = dzn_tri_issue($service, 'locktimeout-provision-m');
    $commandM = PrincipalInvitationService::claimCommandForSecret($secretM);
    $claimM = $service->beginProvisioning($secretM, $commandM);
    $userM = dzn_tri_user_for_email($emailM, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userM;
    $service->recordProvisioningResult($commandM, $userM, true);
    $attemptM = (int) $claimM['attempt_id'];
    $lockM = dzn_tri_with_held_lock($userM, static function () use ($service, $commandM, $userM, $attemptM) {
        $service->finalizeClaim($commandM, $userM, $attemptM);
        return 'unexpected';
    }, 11200000);
    dzn_tri_assert($lockM['error'] instanceof Throwable && str_contains($lockM['error']->getMessage(), 'teacher_role_lock_unavailable'), 'provisioned lock timeout must fail closed before canonical commit');
    dzn_tri_assert($lockM['elapsed'] >= 1.0 && dzn_tri_attempt_state($attemptM) === 'principal_ready', 'provisioned lock timeout must leave the ready claim intact');
    wp_set_current_user($userM);
    $retryM = $service->beginExistingClaim($secretM, $userM, $commandM);
    dzn_tri_assert($retryM === $attemptM, 'provisioned-account retry must resume the same pending attempt');
    $service->finalizeClaim($commandM, $userM, $retryM);
    dzn_tri_assert(dzn_tri_active_link($teacherM) !== null && in_array('dzn_teacher', dzn_tri_roles($userM), true), 'provisioned-account retry after lock timeout must complete');

    // 6. Authenticated Classes model with real owned canonical and introductory rows
    //    survives role drift only for the exact active principal; explicit denial is
    //    respected with and without the role; Join stays strict; writes stay gated.
    $fixtureReal = get_option('dzn_phase_2a2j_fixture');
    dzn_tri_assert(is_array($fixtureReal) && !empty($fixtureReal['sources'][0]) && !empty($fixtureReal['teacherUsers'][0]), 'the post-intro fixture must supply a real Teacher with canonical classes');
    $teacherReal = (int) $fixtureReal['sources'][0]['teacher_id'];
    $userReal = (int) $fixtureReal['teacherUsers'][0];
    $originalRealRoles = dzn_tri_roles($userReal);
    $originalRealLink = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}teacher_principal_links WHERE teacher_id=%d", $teacherReal));
    $fixtureRestore = array('teacher_id' => $teacherReal, 'user_id' => $userReal, 'roles' => $originalRealRoles, 'link' => $originalRealLink);
    $canonicalLesson = $wpdb->get_row($wpdb->prepare(
        "SELECT l.id,l.uid lesson_uid,v.uid schedule_uid FROM {$p}lessons l INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 WHERE l.teacher_id=%d AND l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL AND v.starts_at_utc>=UTC_TIMESTAMP() ORDER BY v.starts_at_utc,l.id LIMIT 1",
        $teacherReal
    ));
    dzn_tri_assert($canonicalLesson !== null, 'a real owned canonical scheduled class row must exist for the Classes proof');
    $introRow = $wpdb->get_row($wpdb->prepare(
        "SELECT c.* FROM {$p}booking_request_confirmations c INNER JOIN {$p}booking_requests r ON r.id=c.booking_request_id INNER JOIN {$p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1 WHERE c.teacher_id=%d AND r.privacy_erased_at IS NULL AND TRIM(s.full_name)<>'' ORDER BY c.id DESC LIMIT 1",
        $teacherReal
    ));
    dzn_tri_assert($introRow !== null, 'a real introductory booking confirmation row must exist for the Classes proof');
    $introStart = gmdate('Y-m-d H:i:s', time() + 86400);
    $introEnd = gmdate('Y-m-d H:i:s', time() + 88200);
    $now = gmdate('Y-m-d H:i:s');
    $wpdb->update($p . 'booking_request_confirmations', array(
        'state' => 'confirmed', 'starts_at_utc' => $introStart, 'ends_at_utc' => $introEnd,
        'schedule_timezone' => 'UTC', 'local_wall_date' => substr($introStart, 0, 10), 'local_wall_time' => substr($introStart, 11),
        'provider_code' => 'google_calendar', 'provider_event_digest' => str_repeat('a', 64),
        'confirmed_at' => $now, 'updated_at' => $now, 'updated_by' => $adminId,
    ), array('id' => (int) $introRow->id));
    $wpdb->update($p . 'booking_request_teacher_deliveries', array('state' => 'confirmed', 'teacher_id' => $teacherReal, 'updated_at' => $now, 'responded_at' => $now), array('id' => (int) $introRow->delivery_id));
    $wpdb->update($p . 'booking_requests', array('lifecycle_status' => 'closed', 'resolution_state' => 'teacher_confirmed', 'privacy_erased_at' => null, 'updated_at' => $now, 'updated_by' => $adminId), array('id' => (int) $introRow->booking_request_id));
    $introUid = (string) $introRow->uid;

    wp_set_current_user($userReal);
    $uReal = dzn_tri_fresh_user($userReal);
    $uReal->remove_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($userReal);
    wp_set_current_user($userReal);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === true, 'role drift must retain owner-scoped schedule access for the exact active canonical principal');
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal + 100000) === false, 'role drift must not grant schedule access for another Teacher');
    $portalRead = (new PortalAuthenticatedReadService())->teacher();
    dzn_tri_assert(!empty($portalRead['lessons']) && !empty($portalRead['booking_classes']), 'authenticated Teacher read must include the real canonical and introductory class rows after role drift');
    $driftModel = dzn_theme_platform_teacher_model('classes');
    dzn_tri_assert(!empty($driftModel['available']) && ($driftModel['screen'] ?? '') === 'classes', 'authenticated Classes model must render after role drift');
    $modelClassUids = array_map(static fn(array $row): string => (string) ($row['lesson_uid'] ?? ''), (array) ($driftModel['classes'] ?? array()));
    $modelIntroUids = array_map(static fn(array $row): string => (string) ($row['confirmation_uid'] ?? ''), (array) ($driftModel['classes'] ?? array()));
    dzn_tri_assert(in_array((string) $canonicalLesson->lesson_uid, $modelClassUids, true), 'Classes model must include the seeded owned canonical lesson');
    dzn_tri_assert(in_array($introUid, $modelIntroUids, true), 'Classes model must include the seeded owned introductory class');

    // Join/action policy remains strict even while the owner-scoped schedule read works.
    $principalReal = (new PortalPrincipalResolver())->resolve('teacher');
    $joinDenied = false;
    try { PortalAccessPolicy::assertObject('teacher_portal', 'lesson', (int) $canonicalLesson->id, $principalReal); }
    catch (InvalidArgumentException $error) { $joinDenied = $error->getMessage() === 'portal_object_not_owned'; }
    dzn_tri_assert($joinDenied, 'Join/shared policy must not inherit owner-scoped schedule fallback');
    $joinServiceDenied = false;
    try { (new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetClassroomJoinService())->resolveForLesson((string) $canonicalLesson->lesson_uid, (string) $canonicalLesson->schedule_uid, 'teacher'); }
    catch (InvalidArgumentException $error) { $joinServiceDenied = $error->getMessage() === 'portal_object_not_owned'; }
    dzn_tri_assert($joinServiceDenied, 'actual Join action must refuse a roleless drifted teacher');

    // Explicit denial with the role present is respected.
    $uReal = dzn_tri_fresh_user($userReal);
    $uReal->add_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($userReal);
    wp_set_current_user($userReal);
    $deny = static function (array $allcaps, array $caps, array $args, object $user) use ($userReal): array {
        if ((int) ($user->ID ?? 0) === $userReal && in_array('dzn_view_own_portal_schedule', $caps, true)) $allcaps['dzn_view_own_portal_schedule'] = false;
        return $allcaps;
    };
    add_filter('user_has_cap', $deny, 999, 4);
    dzn_tri_assert(current_user_can('dzn_view_own_portal_schedule') === false && TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === false, 'explicit denial with role present must be respected');
    $deniedRead = false;
    try { (new TeacherUpcomingBookingReadService())->forTeacher($teacherReal); }
    catch (InvalidArgumentException $error) { $deniedRead = $error->getMessage() === 'portal_object_not_owned'; }
    dzn_tri_assert($deniedRead, 'explicit denial with role present must refuse owner-scoped read');
    $deniedModel = dzn_theme_platform_teacher_model('classes');
    dzn_tri_assert(empty($deniedModel['available']), 'explicit denial with role present must not render Classes');

    // Explicit denial without the role is also respected (roleless denial probe).
    $uReal = dzn_tri_fresh_user($userReal);
    $uReal->remove_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($userReal);
    wp_set_current_user($userReal);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === false, 'roleless explicit denial must be respected');
    $rolelessDenied = false;
    try { (new TeacherUpcomingBookingReadService())->forTeacher($teacherReal); }
    catch (InvalidArgumentException $error) { $rolelessDenied = $error->getMessage() === 'portal_object_not_owned'; }
    dzn_tri_assert($rolelessDenied, 'roleless explicit denial must refuse owner-scoped read');
    remove_filter('user_has_cap', $deny, 999);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === true, 'schedule fallback must resume after the denial filter is removed');

    // Role drift must not widen write permissions.
    $writeBlocked = false;
    try { (new TeacherClassNoteService())->saveForLesson((string) $canonicalLesson->lesson_uid, (string) $canonicalLesson->schedule_uid, 'runtime write permission probe'); }
    catch (InvalidArgumentException $error) { $writeBlocked = $error->getMessage() === 'portal_object_not_owned'; }
    dzn_tri_assert($writeBlocked, 'role drift must not widen Teacher write permissions');

    // Revoked canonical link removes owner-scoped schedule fallback.
    $wpdb->update($p . 'teacher_principal_links', array('status' => 'revoked', 'revoked_at' => $now, 'revoked_by' => $adminId, 'reason_code' => 'runtime_revoked'), array('teacher_id' => $teacherReal, 'status' => 'active'));
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === false, 'revoked canonical link must revoke owner-scoped schedule access');

    // 7. Two-connection principal lock serialization for offboard, relink and role-only reset.
    $j = dzn_tri_claim_existing($service, 'lock-offboard-j');
    wp_set_current_user($adminId);
    $offboardRace = dzn_tri_with_held_lock($j['user_id'], static function () use ($service, $j): string {
        $service->offboard($j['teacher_id'], 'runtime_lock_offboard');
        return 'offboarded';
    });
    dzn_tri_assert($offboardRace['error'] === null && $offboardRace['result'] === 'offboarded' && $offboardRace['elapsed'] >= 1.0, 'offboard must wait for the principal lock and then succeed');
    dzn_tri_assert(dzn_tri_active_link($j['teacher_id']) === null && !in_array('dzn_teacher', dzn_tri_roles($j['user_id']), true), 'offboard after lock wait must revoke link and role');
    wp_set_current_user($adminId);
    $relinkRace = dzn_tri_with_held_lock($j['user_id'], static function () use ($service, $j): string {
        $service->linkExistingPrincipal($j['teacher_id'], $j['user_id']);
        return 'relinked';
    });
    dzn_tri_assert($relinkRace['error'] === null && $relinkRace['result'] === 'relinked' && $relinkRace['elapsed'] >= 1.0, 'relink must wait for the same principal lock and then succeed');
    dzn_tri_assert(dzn_tri_active_link($j['teacher_id']) !== null && in_array('dzn_teacher', dzn_tri_roles($j['user_id']), true), 'relink after lock wait must restore link and Teacher role');

    $k = dzn_tri_claim_existing($service, 'lock-reset-k');
    wp_set_current_user($adminId);
    $resetRace = dzn_tri_with_held_lock($k['user_id'], static function () use ($k): array {
        return (new TeacherOnboardingLifecycleService())->resetOnboarding($k['teacher_id'], 'runtime_lock_reset');
    });
    dzn_tri_assert($resetRace['error'] === null && is_array($resetRace['result']) && $resetRace['result']['deleted_user'] === false && $resetRace['elapsed'] >= 1.0, 'role-only reset must wait for the same principal lock and succeed');
    dzn_tri_assert(dzn_tri_fresh_user($k['user_id']) !== false && dzn_tri_active_link($k['teacher_id']) === null && !in_array('dzn_teacher', dzn_tri_roles($k['user_id']), true), 'lock-serialized reset must preserve the account and remove only the Teacher role');

    echo "Teacher role integrity runtime passed\n";
} finally {
    wp_set_current_user($adminId);
    if (is_array($fixtureRestore)) {
        $teacherReal = (int) $fixtureRestore['teacher_id'];
        $userReal = (int) $fixtureRestore['user_id'];
        $link = $fixtureRestore['link'];
        if (is_object($link)) {
            $wpdb->update($p . 'teacher_principal_links', array(
                'status' => (string) $link->status, 'revoked_at' => $link->revoked_at,
                'revoked_by' => $link->revoked_by, 'reason_code' => $link->reason_code,
            ), array('id' => (int) $link->id));
        }
        $restoreUser = dzn_tri_fresh_user($userReal);
        if ($restoreUser) {
            $currentRoles = dzn_tri_roles($userReal);
            if (in_array('dzn_teacher', (array) $fixtureRestore['roles'], true) && !in_array('dzn_teacher', $currentRoles, true)) {
                $restoreUser->add_role('dzn_teacher');
                if (function_exists('clean_user_cache')) clean_user_cache($userReal);
            }
        }
    }
    foreach ((array) ($GLOBALS['dzn_tri_created_grants'] ?? array()) as $grantId) {
        $wpdb->delete($p . 'student_acceptance_authority_grants', array('id' => $grantId));
    }
    foreach ((array) ($GLOBALS['dzn_tri_created_users'] ?? array()) as $userId) {
        if (dzn_tri_fresh_user($userId)) {
            try { wp_delete_user($userId); } catch (Throwable $ignored) {}
        }
    }
}
