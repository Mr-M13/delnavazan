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
function dzn_tri_set_current_user(int $userId): void {
    if ($userId > 0 && function_exists('get_current_user_id') && get_current_user_id() === $userId) wp_set_current_user(0);
    wp_set_current_user($userId);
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
function dzn_tri_start_claim_child(string $action, string $secret, string $command, int $userId, int $attemptId, string $barrier, string $ready, array $extra = array()): array {
    $env = getenv();
    if (!is_array($env)) $env = array();
    $env = array_merge($env, array(
        'DZN_TEACHER_ROLE_CLAIM_RACE' => 'authority',
        'DZN_WP_ROOT' => ABSPATH,
        'DZN_RACE_ACTOR' => (string) $userId,
        'DZN_RACE_ACTION' => $action,
        'DZN_RACE_SECRET' => $secret,
        'DZN_RACE_COMMAND' => $command,
        'DZN_RACE_USER' => (string) $userId,
        'DZN_RACE_ATTEMPT' => (string) $attemptId,
        'DZN_RACE_READY' => $ready,
        'DZN_RACE_START' => $barrier,
    ), $extra);
    $proc = proc_open(array(PHP_BINARY, __DIR__ . '/teacher-role-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
    if (!is_resource($proc)) throw new RuntimeException('Teacher role claim race child could not start');
    return array('proc' => $proc, 'pipes' => $pipes);
}
function dzn_tri_finish_child(array $child): array {
    $stdout = (string) stream_get_contents($child['pipes'][1]);
    $stderr = (string) stream_get_contents($child['pipes'][2]);
    fclose($child['pipes'][1]);
    fclose($child['pipes'][2]);
    $exit = proc_close($child['proc']);
    $decoded = json_decode(trim($stdout), true);
    return array('exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'result' => is_array($decoded) ? $decoded : null);
}
function dzn_tri_wait_file(string $path, float $seconds = 15.0): bool {
    $deadline = microtime(true) + $seconds;
    while (!is_file($path) && microtime(true) < $deadline) usleep(20000);
    return is_file($path);
}
function dzn_tri_race_pair(string $secret, string $command, int $userId, int $attemptId): array {
    $base = rtrim(sys_get_temp_dir(), '/') . '/dzn-tri-claim-race-' . bin2hex(random_bytes(6));
    $barrier = $base . '.go';
    $readyBegin = $base . '.begin.ready';
    $readyFinal = $base . '.final.ready';
    $begin = dzn_tri_start_claim_child('begin_existing', $secret, $command, $userId, $attemptId, $barrier, $readyBegin);
    $final = dzn_tri_start_claim_child('finalize', $secret, $command, $userId, $attemptId, $barrier, $readyFinal);
    $deadline = microtime(true) + 15.0;
    while ((!is_file($readyBegin) || !is_file($readyFinal)) && microtime(true) < $deadline) usleep(20000);
    $ready = is_file($readyBegin) && is_file($readyFinal);
    if ($ready) file_put_contents($barrier, 'go');
    $beginResult = dzn_tri_finish_child($begin);
    $finalResult = dzn_tri_finish_child($final);
    @unlink($barrier);
    @unlink($readyBegin);
    @unlink($readyFinal);
    dzn_tri_assert($ready, 'both claim race children must reach the barrier before release');
    dzn_tri_assert($beginResult['exit'] === 0 && is_array($beginResult['result']) && !empty($beginResult['result']['ok']), 'concurrent claim start must complete without deadlock: ' . $beginResult['stdout'] . ' ' . $beginResult['stderr']);
    dzn_tri_assert($finalResult['exit'] === 0 && is_array($finalResult['result']) && !empty($finalResult['result']['ok']), 'concurrent claim finalization must complete without deadlock: ' . $finalResult['stdout'] . ' ' . $finalResult['stderr']);
    return array('begin' => $beginResult['result'], 'finalize' => $finalResult['result']);
}
/**
 * Race one claim operation against a paused revoke/reissue child that holds the per-Teacher lock.
 * The paused child writes the marker after acquiring the lock and before its transaction; the
 * competing claim child starts only after that marker and is released; then the paused operation
 * is released to win with revocation/supersession.
 */
function dzn_tri_race_against_paused(string $claimAction, string $pausedAction, int $teacherId, string $secret, string $command, int $userId, int $attemptId, array $pausedExtra = array()): array {
    $base = rtrim(sys_get_temp_dir(), '/') . '/dzn-tri-paused-race-' . bin2hex(random_bytes(6));
    $marker = $base . '.paused';
    $release = $base . '.release';
    $readyPaused = $base . '.paused.ready';
    $barrier = $base . '.claim.go';
    $readyClaim = $base . '.claim.ready';
    $waitMarker = $base . '.claim.waiting';
    $acquiredMarker = $base . '.claim.acquired';
    $pauseOperation = $pausedAction === 'revoke' ? 'revoke' : 'issue';
    $paused = dzn_tri_start_claim_child($pausedAction, '', $pausedExtra['DZN_RACE_COMMAND'] ?? $command, 1, 0, '', $readyPaused, array_merge(array(
        'DZN_RACE_ACTOR' => '1',
        'DZN_RACE_TEACHER' => (string) $teacherId,
        'DZN_RACE_PAUSE_OPERATION' => $pauseOperation,
        'DZN_RACE_PAUSE_MARKER' => $marker,
        'DZN_RACE_PAUSE_RELEASE' => $release,
    ), $pausedExtra));
    $deadline = microtime(true) + 15.0;
    while (!is_file($marker) && microtime(true) < $deadline) usleep(20000);
    $pausedHeld = is_file($marker);
    if (!$pausedHeld) {
        @unlink($release);
        file_put_contents($release, 'go');
    }
    $claim = dzn_tri_start_claim_child($claimAction, $secret, $command, $userId, $attemptId, $barrier, $readyClaim, array(
        'DZN_RACE_ACTOR' => (string) $userId,
        'DZN_RACE_TEACHER' => (string) $teacherId,
        'DZN_RACE_WAIT_LOCK' => 'dzn_teacher_role_t_' . $teacherId,
        'DZN_RACE_WAIT_MARKER' => $waitMarker,
        'DZN_RACE_ACQUIRED_MARKER' => $acquiredMarker,
    ));
    $deadline = microtime(true) + 15.0;
    while (!is_file($readyClaim) && microtime(true) < $deadline) usleep(20000);
    $claimReady = is_file($readyClaim);
    if ($claimReady) file_put_contents($barrier, 'go');
    $waitObserved = dzn_tri_wait_file($waitMarker);
    if ($waitObserved) usleep(250000);
    $acquiredBeforeRelease = is_file($acquiredMarker);
    $claimStatus = $waitObserved ? proc_get_status($claim['proc']) : array('running' => false);
    file_put_contents($release, 'go');
    $pausedResult = dzn_tri_finish_child($paused);
    $claimResult = dzn_tri_finish_child($claim);
    $acquiredAfterRelease = is_file($acquiredMarker);
    @unlink($marker); @unlink($release); @unlink($readyPaused); @unlink($barrier); @unlink($readyClaim); @unlink($waitMarker); @unlink($acquiredMarker);
    dzn_tri_assert($pausedHeld && $claimReady, 'paused invitation mutation and competing claim must both reach their barriers');
    dzn_tri_assert($waitObserved && !$acquiredBeforeRelease && !empty($claimStatus['running']) && $acquiredAfterRelease, 'competing claim must be observed waiting on the held per-Teacher lock before acquiring it after release');
    dzn_tri_assert($pausedResult['exit'] === 0 && is_array($pausedResult['result']) && !empty($pausedResult['result']['ok']), 'paused invitation mutation must complete after release: ' . $pausedResult['stdout'] . ' ' . $pausedResult['stderr']);
    dzn_tri_assert($claimResult['exit'] === 0 && is_array($claimResult['result']), 'competing claim must complete without deadlock: ' . $claimResult['stdout'] . ' ' . $claimResult['stderr']);
    return array('paused' => $pausedResult['result'], 'claim' => $claimResult['result']);
}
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
    $d = dzn_tri_claim_existing($service, 'reset-d', 'editor');
    $dUser = dzn_tri_fresh_user($d['user_id']);
    $dUser->add_cap('dzn_view_own_portal_schedule', false);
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
    dzn_tri_assert(!in_array('dzn_teacher', $rolesD, true) && in_array('editor', $rolesD, true), 'reset must remove only the Teacher role and preserve unrelated roles');
    $dCaps = (array) (get_user_meta($d['user_id'], $wpdb->prefix . 'capabilities', true));
    dzn_tri_assert(array_key_exists('dzn_view_own_portal_schedule', $dCaps) && $dCaps['dzn_view_own_portal_schedule'] === false, 'reset must preserve an unrelated stored direct capability decision');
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

    // 5b. Claim-start outcomes prevent blank/wrong/duplicate accounts and preserve
    //     authenticated recovery for same-command and legacy pending attempts.
    wp_set_current_user($adminId);
    $blankEmailBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email='' OR user_email IS NULL");
    [$teacherN, $emailN, $secretN] = dzn_tri_issue($service, 'claim-outcomes-n');
    $commandN = PrincipalInvitationService::claimCommandForSecret($secretN);
    $firstN = $service->beginProvisioning($secretN, $commandN);
    dzn_tri_assert(($firstN['outcome'] ?? '') === 'new_provisioning' && ($firstN['recipient'] ?? '') === $emailN && (int) $firstN['attempt_id'] > 0, 'fresh anonymous claim must return a new provisioning owner with frozen recipient');
    $secondN = $service->beginProvisioning($secretN, $commandN);
    dzn_tri_assert(($secondN['outcome'] ?? '') === 'already_pending' && ($secondN['recipient'] ?? null) === null && (int) $secondN['attempt_id'] === (int) $firstN['attempt_id'], 'repeated anonymous submission must not become a new provisioning owner');
    $differentCommandRejected = false;
    try { $service->beginProvisioning($secretN, 'other-claim-command-' . $suffix); } catch (Throwable $error) { $differentCommandRejected = true; }
    dzn_tri_assert($differentCommandRejected, 'a second anonymous command for an in-progress generation must be refused');
    dzn_tri_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email='' OR user_email IS NULL") === $blankEmailBefore, 'no blank-email WordPress user may be created');
    $wrongUserN = dzn_tri_user_for_email('tri-wrong-' . $suffix . '@teacher-role-runtime.invalid', 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $wrongUserN;
    $mismatchRejected = false;
    try { $service->recordProvisioningResult($commandN, $wrongUserN, true); } catch (Throwable $error) { $mismatchRejected = true; }
    dzn_tri_assert($mismatchRejected && dzn_tri_attempt_state((int) $firstN['attempt_id']) === 'provisioning_pending' && dzn_tri_active_link($teacherN) === null && !in_array('dzn_teacher', dzn_tri_roles($wrongUserN), true), 'provisioning result binding must reject a different recipient account');
    $userN = dzn_tri_user_for_email($emailN, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userN;
    $service->recordProvisioningResult($commandN, $userN, true);
    $service->finalizeClaim($commandN, $userN, (int) $firstN['attempt_id']);
    dzn_tri_assert(dzn_tri_active_link($teacherN) !== null && (int) dzn_tri_active_link($teacherN)->wordpress_user_id === $userN && in_array('dzn_teacher', dzn_tri_roles($userN), true), 'valid recipient provisioning must bind only the frozen-recipient account');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email=%s", $emailN)) === 1, 'provisioning must not create duplicate recipient accounts');

    wp_set_current_user($adminId);
    [$teacherO, $emailO, $secretO] = dzn_tri_issue($service, 'claim-existing-o');
    $commandO = PrincipalInvitationService::claimCommandForSecret($secretO);
    $claimO = $service->beginProvisioning($secretO, $commandO);
    $userO = dzn_tri_user_for_email($emailO, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userO;
    $service->recordExistingAccountRequired($commandO);
    $pendingO = $service->beginProvisioning($secretO, $commandO);
    dzn_tri_assert(($pendingO['outcome'] ?? '') === 'existing_account_required' && ($pendingO['recipient'] ?? null) === null, 'existing-account-required retry must not become a new provisioning owner');
    wp_set_current_user($userO);
    $adoptedO = $service->beginExistingClaim($secretO, $userO, $commandO);
    dzn_tri_assert($adoptedO === (int) $claimO['attempt_id'], 'authenticated retry must adopt the same-command existing-account attempt');
    $service->finalizeClaim($commandO, $userO, $adoptedO);
    dzn_tri_assert(dzn_tri_active_link($teacherO) !== null && in_array('dzn_teacher', dzn_tri_roles($userO), true), 'existing account appearing during provisioning must bind and receive the role');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email=%s", $emailO)) === 1, 'account-appeared handoff must not create a duplicate user');

    wp_set_current_user($adminId);
    [$teacherP, $emailP, $secretP] = dzn_tri_issue($service, 'claim-recovery-p');
    $legacyCommandP = 'legacy-claim-' . $suffix;
    $claimP = $service->beginProvisioning($secretP, $legacyCommandP);
    $service->recordProvisioningResult($legacyCommandP, null, false);
    dzn_tri_assert(dzn_tri_attempt_state((int) $claimP['attempt_id']) === 'recovery_required', 'uncertain provisioning must record recovery_required');
    $legacyAnonymousRejected = false;
    try { $service->beginProvisioning($secretP, PrincipalInvitationService::claimCommandForSecret($secretP)); } catch (Throwable $error) { $legacyAnonymousRejected = true; }
    dzn_tri_assert($legacyAnonymousRejected, 'anonymous retry must not create a new owner from a legacy recovery attempt');
    $userP = dzn_tri_user_for_email($emailP, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userP;
    wp_set_current_user($userP);
    $commandP = PrincipalInvitationService::claimCommandForSecret($secretP);
    $adoptedP = $service->beginExistingClaim($secretP, $userP, $commandP);
    dzn_tri_assert($adoptedP === (int) $claimP['attempt_id'], 'legacy pending recovery must be adoptable by the authenticated recipient');
    $service->finalizeClaim($commandP, $userP, $adoptedP);
    dzn_tri_assert(dzn_tri_active_link($teacherP) !== null && (int) dzn_tri_active_link($teacherP)->wordpress_user_id === $userP && in_array('dzn_teacher', dzn_tri_roles($userP), true), 'legacy recovery must bind the authenticated recipient');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email=%s", $emailP)) === 1, 'legacy recovery must not create a duplicate user');

    // 5c. Pre-rollout bound attempts resume for the exact stored principal and reject mismatches.
    wp_set_current_user($adminId);
    [$teacherQ, $emailQ, $secretQ] = dzn_tri_issue($service, 'legacy-bound-q');
    $legacyCommandQ = 'legacy-bound-q-' . $suffix;
    $claimQ = $service->beginProvisioning($secretQ, $legacyCommandQ);
    $userQ = dzn_tri_user_for_email($emailQ, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userQ;
    $service->recordProvisioningResult($legacyCommandQ, $userQ, true);
    dzn_tri_assert(dzn_tri_attempt_state((int) $claimQ['attempt_id']) === 'principal_ready', 'legacy bound fixture must be principal_ready');
    wp_set_current_user($userQ);
    $commandQ = PrincipalInvitationService::claimCommandForSecret($secretQ);
    $resumeQ = $service->beginExistingClaim($secretQ, $userQ, $commandQ);
    dzn_tri_assert($resumeQ === (int) $claimQ['attempt_id'], 'legacy principal_ready attempt must resume for its exact authenticated recipient');
    $service->finalizeClaim($commandQ, $userQ, $resumeQ);
    dzn_tri_assert(dzn_tri_active_link($teacherQ) !== null && (int) dzn_tri_active_link($teacherQ)->wordpress_user_id === $userQ && in_array('dzn_teacher', dzn_tri_roles($userQ), true), 'legacy principal_ready resume must finalize the same owner link and role');
    $generationQ = (int) $wpdb->get_var($wpdb->prepare("SELECT generation_id FROM {$p}account_claim_attempts WHERE id=%d", (int) $claimQ['attempt_id']));
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}account_claim_attempts WHERE generation_id=%d", $generationQ)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email=%s", $emailQ)) === 1, 'legacy principal_ready resume must keep one attempt and one account');

    wp_set_current_user($adminId);
    [$teacherR, $emailR, $secretR] = dzn_tri_issue($service, 'legacy-bound-r');
    $userR = dzn_tri_user_for_email($emailR, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userR;
    wp_set_current_user($userR);
    $legacyCommandR = 'legacy-bound-r-' . $suffix;
    $attemptR = $service->beginExistingClaim($secretR, $userR, $legacyCommandR);
    dzn_tri_assert(dzn_tri_attempt_state($attemptR) === 'authenticated_principal_pending', 'legacy authenticated pending fixture must be pending');
    $commandR = PrincipalInvitationService::claimCommandForSecret($secretR);
    $resumeR = $service->beginExistingClaim($secretR, $userR, $commandR);
    dzn_tri_assert($resumeR === $attemptR, 'legacy authenticated_principal_pending attempt must resume for its exact authenticated recipient');
    $service->finalizeClaim($commandR, $userR, $resumeR);
    dzn_tri_assert(dzn_tri_active_link($teacherR) !== null && (int) dzn_tri_active_link($teacherR)->wordpress_user_id === $userR && in_array('dzn_teacher', dzn_tri_roles($userR), true), 'legacy authenticated pending resume must finalize the same owner link and role');
    $generationR = (int) $wpdb->get_var($wpdb->prepare("SELECT generation_id FROM {$p}account_claim_attempts WHERE id=%d", $attemptR));
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}account_claim_attempts WHERE generation_id=%d", $generationR)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email=%s", $emailR)) === 1, 'legacy authenticated pending resume must keep one attempt and one account');

    wp_set_current_user($adminId);
    [$teacherS, $emailS, $secretS] = dzn_tri_issue($service, 'legacy-bound-s');
    $legacyCommandS = 'legacy-bound-s-' . $suffix;
    $claimS = $service->beginProvisioning($secretS, $legacyCommandS);
    $userS = dzn_tri_user_for_email($emailS, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userS;
    $service->recordProvisioningResult($legacyCommandS, $userS, true);
    $otherUserS = dzn_tri_user_for_email('tri-other-' . $suffix . '@teacher-role-runtime.invalid', 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $otherUserS;
    $wpdb->update($p . 'account_claim_attempts', array('wordpress_user_id' => $otherUserS), array('id' => (int) $claimS['attempt_id']));
    wp_set_current_user($userS);
    $commandS = PrincipalInvitationService::claimCommandForSecret($secretS);
    $mismatchS = false;
    try { $service->beginExistingClaim($secretS, $userS, $commandS); } catch (Throwable $error) { $mismatchS = true; }
    dzn_tri_assert($mismatchS && dzn_tri_active_link($teacherS) === null && !in_array('dzn_teacher', dzn_tri_roles($userS), true) && !in_array('dzn_teacher', dzn_tri_roles($otherUserS), true), 'legacy bound attempt must reject a mismatched authenticated user');

    // 5d. Barrier-controlled two-connection race between claim start and finalization.
    wp_set_current_user($adminId);
    [$teacherT, $emailT, $secretT] = dzn_tri_issue($service, 'claim-race-t');
    $userT = dzn_tri_user_for_email($emailT, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userT;
    wp_set_current_user($userT);
    $commandT = PrincipalInvitationService::claimCommandForSecret($secretT);
    $attemptT = $service->beginExistingClaim($secretT, $userT, $commandT);
    $raceT = dzn_tri_race_pair($secretT, $commandT, $userT, $attemptT);
    dzn_tri_assert(($raceT['begin']['attempt_id'] ?? 0) === $attemptT, 'concurrent existing-account claim start must return the one durable attempt');
    dzn_tri_assert(dzn_tri_attempt_state($attemptT) === 'finalized' && dzn_tri_active_link($teacherT) !== null && (int) dzn_tri_active_link($teacherT)->wordpress_user_id === $userT && in_array('dzn_teacher', dzn_tri_roles($userT), true), 'concurrent existing-account start/finalization must leave one finalized attempt, link and role');
    $generationT = (int) $wpdb->get_var($wpdb->prepare("SELECT generation_id FROM {$p}account_claim_attempts WHERE id=%d", $attemptT));
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}account_claim_attempts WHERE generation_id=%d", $generationT)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email=%s", $emailT)) === 1, 'concurrent existing-account race must keep one attempt and one account');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_principal.claim_finalized' AND aggregate_id=%d", $teacherT)) === 1, 'concurrent existing-account race must finalize exactly once');
    dzn_tri_assert(dzn_tri_audit_count('teacher_role.granted', $teacherT) >= 1, 'concurrent existing-account race must grant the Teacher role with audit evidence');

    wp_set_current_user($adminId);
    [$teacherU, $emailU, $secretU] = dzn_tri_issue($service, 'claim-race-u');
    $commandU = PrincipalInvitationService::claimCommandForSecret($secretU);
    $claimU = $service->beginProvisioning($secretU, $commandU);
    $userU = dzn_tri_user_for_email($emailU, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userU;
    $service->recordProvisioningResult($commandU, $userU, true);
    $raceU = dzn_tri_race_pair($secretU, $commandU, $userU, (int) $claimU['attempt_id']);
    dzn_tri_assert(dzn_tri_attempt_state((int) $claimU['attempt_id']) === 'finalized' && dzn_tri_active_link($teacherU) !== null && (int) dzn_tri_active_link($teacherU)->wordpress_user_id === $userU && in_array('dzn_teacher', dzn_tri_roles($userU), true), 'concurrent provisioned start/finalization must leave one finalized attempt, link and role');
    $generationU = (int) $wpdb->get_var($wpdb->prepare("SELECT generation_id FROM {$p}account_claim_attempts WHERE id=%d", (int) $claimU['attempt_id']));
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}account_claim_attempts WHERE generation_id=%d", $generationU)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_email=%s", $emailU)) === 1, 'concurrent provisioned race must keep one attempt and one account');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_principal.claim_finalized' AND aggregate_id=%d", $teacherU)) === 1 && dzn_tri_audit_count('teacher_role.granted', $teacherU) >= 1, 'concurrent provisioned race must finalize and audit exactly once');

    // 5e. Per-Teacher invitation locking: claim start/finalization versus revocation/reissue
    //     (paused after the Teacher lock so revocation/supersession deterministically wins).
    wp_set_current_user($adminId);
    [$teacherV, $emailV, $secretV] = dzn_tri_issue($service, 'race-revoke-v');
    $userV = dzn_tri_user_for_email($emailV, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userV;
    wp_set_current_user($userV);
    $commandV = PrincipalInvitationService::claimCommandForSecret($secretV);
    $attemptV = $service->beginExistingClaim($secretV, $userV, $commandV);
    $raceV = dzn_tri_race_against_paused('finalize', 'revoke', $teacherV, $secretV, $commandV, $userV, $attemptV);
    dzn_tri_assert(empty($raceV['claim']['ok']) && ($raceV['claim']['error'] ?? '') === 'Invitation generation is no longer claimable', 'revocation winning before finalization must refuse the claim with the domain refusal: ' . json_encode($raceV['claim']));
    dzn_tri_assert(dzn_tri_active_link($teacherV) === null && !in_array('dzn_teacher', dzn_tri_roles($userV), true) && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_principal.claim_finalized' AND aggregate_id=%d", $teacherV)) === 0, 'revocation-winning finalization must leave no link, role or finalized audit');

    wp_set_current_user($adminId);
    [$teacherW, $emailW, $secretW] = dzn_tri_issue($service, 'race-reissue-w');
    $userW = dzn_tri_user_for_email($emailW, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userW;
    wp_set_current_user($userW);
    $commandW = PrincipalInvitationService::claimCommandForSecret($secretW);
    $attemptW = $service->beginExistingClaim($secretW, $userW, $commandW);
    $raceW = dzn_tri_race_against_paused('finalize', 'reissue', $teacherW, $secretW, $commandW, $userW, $attemptW, array(
        'DZN_RACE_COMMAND' => 'runtime-race-reissue-' . $suffix,
        'DZN_RACE_RECIPIENT' => 'tri-race-reissue-' . $suffix . '@teacher-role-runtime.invalid',
    ));
    dzn_tri_assert(empty($raceW['claim']['ok']) && ($raceW['claim']['error'] ?? '') === 'Invitation generation is no longer claimable', 'reissue superseding the generation before finalization must refuse the claim with the domain refusal: ' . json_encode($raceW['claim']));
    dzn_tri_assert(dzn_tri_active_link($teacherW) === null && !in_array('dzn_teacher', dzn_tri_roles($userW), true) && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_principal.claim_finalized' AND aggregate_id=%d", $teacherW)) === 0, 'supersession-winning finalization must leave no link, role or finalized audit');

    wp_set_current_user($adminId);
    [$teacherX, $emailX, $secretX] = dzn_tri_issue($service, 'race-begin-x');
    $userX = dzn_tri_user_for_email($emailX, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userX;
    $commandX = PrincipalInvitationService::claimCommandForSecret($secretX);
    $raceX = dzn_tri_race_against_paused('begin_existing', 'revoke', $teacherX, $secretX, $commandX, $userX, 0);
    dzn_tri_assert(empty($raceX['claim']['ok']) && ($raceX['claim']['error'] ?? '') === 'Invitation is invalid or unavailable', 'revocation winning before claim start must refuse the claim with the domain refusal: ' . json_encode($raceX['claim']));
    dzn_tri_assert(dzn_tri_active_link($teacherX) === null && !in_array('dzn_teacher', dzn_tri_roles($userX), true), 'revocation-winning claim start must leave no link or role');

    // 5f. A finalization that waits on the generation row past expiry must re-read the
    //     clock after the row locks and leave no link, role or finalized audit.
    wp_set_current_user($adminId);
    [$teacherY, $emailY, $secretY] = dzn_tri_issue($service, 'expiry-y');
    $userY = dzn_tri_user_for_email($emailY, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userY;
    wp_set_current_user($userY);
    $commandY = PrincipalInvitationService::claimCommandForSecret($secretY);
    $attemptY = $service->beginExistingClaim($secretY, $userY, $commandY);
    $generationY = (int) $wpdb->get_var($wpdb->prepare("SELECT generation_id FROM {$p}account_claim_attempts WHERE id=%d", $attemptY));
    $baseY = rtrim(sys_get_temp_dir(), '/') . '/dzn-tri-expiry-' . bin2hex(random_bytes(6));
    $lockedY = $baseY . '.locked';
    $releaseY = $baseY . '.release';
    $expiryEnv = getenv();
    if (!is_array($expiryEnv)) $expiryEnv = array();
    $expiryEnv = array_merge($expiryEnv, array(
        'DZN_TEACHER_ROLE_GENERATION_EXPIRY' => 'authority',
        'DZN_WP_ROOT' => ABSPATH,
        'DZN_RACE_GENERATION' => (string) $generationY,
        'DZN_RACE_LOCKED' => $lockedY,
        'DZN_RACE_RELEASE' => $releaseY,
    ));
    $expiryHolder = proc_open(array(PHP_BINARY, __DIR__ . '/teacher-role-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $expiryPipes, null, $expiryEnv);
    dzn_tri_assert(is_resource($expiryHolder), 'generation expiry holder must start');
    $expiryChild = array('proc' => $expiryHolder, 'pipes' => $expiryPipes);
    $deadline = microtime(true) + 10.0;
    while (!is_file($lockedY) && microtime(true) < $deadline) usleep(20000);
    dzn_tri_assert(is_file($lockedY), 'generation expiry holder must acquire the generation row lock');
    $releaserY = proc_open(array(PHP_BINARY, '-r', 'usleep(3200000); file_put_contents($argv[1], "go");', $releaseY), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $relPipesY, null, $expiryEnv);
    dzn_tri_assert(is_resource($releaserY), 'generation expiry releaser must start');
    $releaserChildY = array('proc' => $releaserY, 'pipes' => $relPipesY);
    $expiryError = null;
    try { $service->finalizeClaim($commandY, $userY, $attemptY); } catch (Throwable $error) { $expiryError = $error; }
    $expiryHolderResult = dzn_tri_finish_child($expiryChild);
    $releaserResultY = dzn_tri_finish_child($releaserChildY);
    @unlink($lockedY); @unlink($releaseY);
    dzn_tri_assert($expiryHolderResult['exit'] === 0 && !empty($expiryHolderResult['result']['ok']) && $releaserResultY['exit'] === 0, 'generation expiry holder must update and release cleanly');
    dzn_tri_assert($expiryError instanceof InvalidArgumentException && str_contains($expiryError->getMessage(), 'no longer claimable'), 'finalization waiting past expiry must be refused: ' . ($expiryError ? $expiryError->getMessage() : 'no error'));
    dzn_tri_assert(dzn_tri_active_link($teacherY) === null && !in_array('dzn_teacher', dzn_tri_roles($userY), true) && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_principal.claim_finalized' AND aggregate_id=%d", $teacherY)) === 0 && dzn_tri_attempt_state($attemptY) === 'authenticated_principal_pending', 'expired finalization must leave no link, role, finalized audit or finalized attempt');

    // 5g. Email issuance must bind to the actual locked Teacher when a Teacher appears between
    //     the unlocked lookup and the transaction; concurrent claim finalization holds the same
    //     per-Teacher boundary, so the retried reissue waits and then revalidates.
    wp_set_current_user($adminId);
    $emailRace = 'tri-email-race-' . $suffix . '@teacher-role-runtime.invalid';
    $baseE = rtrim(sys_get_temp_dir(), '/') . '/dzn-tri-email-race-' . bin2hex(random_bytes(6));
    $lookupPausedE = $baseE . '.lookup.paused';
    $lookupReleaseE = $baseE . '.lookup.release';
    $readyEmailE = $baseE . '.email.ready';
    $waitEmailE = $baseE . '.email.waiting';
    $acquiredEmailE = $baseE . '.email.acquired';
    $emailChild = dzn_tri_start_claim_child('issue_email', '', 'runtime-email-race-child-' . $suffix, 1, 0, '', $readyEmailE, array(
        'DZN_RACE_ACTOR' => '1',
        'DZN_RACE_RECIPIENT' => $emailRace,
        'DZN_RACE_PAUSE_EMAIL_MARKER' => $lookupPausedE,
        'DZN_RACE_PAUSE_EMAIL_RELEASE' => $lookupReleaseE,
        'DZN_RACE_WAIT_MARKER' => $waitEmailE,
        'DZN_RACE_ACQUIRED_MARKER' => $acquiredEmailE,
    ));
    dzn_tri_assert(dzn_tri_wait_file($readyEmailE) && dzn_tri_wait_file($lookupPausedE), 'reissue child must pause after the initial unlocked email lookup');
    $parentEmailIssue = $service->issueForEmail($emailRace, 900, 'runtime-email-race-parent-' . $suffix);
    $teacherZ = (int) ($parentEmailIssue['teacher_id'] ?? 0);
    $generationZ = (int) ($parentEmailIssue['generation_id'] ?? 0);
    dzn_tri_assert($teacherZ > 0 && $generationZ > 0, 'parent must create the Teacher after the child email lookup');
    $payloadZ = $service->prepareDelivery($generationZ);
    $secretZ = (string) ($payloadZ['secret'] ?? '');
    dzn_tri_assert(strlen($secretZ) === 64, 'email-race invitation secret preparation failed');
    $userZ = dzn_tri_user_for_email($emailRace, 'subscriber');
    $GLOBALS['dzn_tri_created_users'][] = $userZ;
    wp_set_current_user($userZ);
    $commandZ = PrincipalInvitationService::claimCommandForSecret($secretZ);
    $attemptZ = $service->beginExistingClaim($secretZ, $userZ, $commandZ);
    $baseF = rtrim(sys_get_temp_dir(), '/') . '/dzn-tri-email-finalize-' . bin2hex(random_bytes(6));
    $finalPausedF = $baseF . '.paused';
    $finalReleaseF = $baseF . '.release';
    $readyFinalF = $baseF . '.final.ready';
    $finalizeZ = dzn_tri_start_claim_child('finalize', $secretZ, $commandZ, $userZ, $attemptZ, '', $readyFinalF, array(
        'DZN_RACE_ACTOR' => (string) $userZ,
        'DZN_RACE_TEACHER' => (string) $teacherZ,
        'DZN_RACE_PAUSE_OPERATION' => 'finalize_claim',
        'DZN_RACE_PAUSE_MARKER' => $finalPausedF,
        'DZN_RACE_PAUSE_RELEASE' => $finalReleaseF,
    ));
    dzn_tri_assert(dzn_tri_wait_file($readyFinalF) && dzn_tri_wait_file($finalPausedF), 'finalization child must hold the per-Teacher lock before the retried reissue');
    file_put_contents($lookupReleaseE, 'go');
    $emailWaitingObserved = dzn_tri_wait_file($waitEmailE);
    if ($emailWaitingObserved) usleep(250000);
    $emailAcquiredBeforeRelease = is_file($acquiredEmailE);
    $emailStatus = $emailWaitingObserved ? proc_get_status($emailChild['proc']) : array('running' => false);
    file_put_contents($finalReleaseF, 'go');
    $finalizeZResult = dzn_tri_finish_child($finalizeZ);
    $emailChildResult = dzn_tri_finish_child($emailChild);
    $emailAcquiredAfterRelease = is_file($acquiredEmailE);
    @unlink($lookupPausedE); @unlink($lookupReleaseE); @unlink($readyEmailE); @unlink($waitEmailE); @unlink($acquiredEmailE);
    @unlink($finalPausedF); @unlink($finalReleaseF); @unlink($readyFinalF);
    dzn_tri_assert($emailWaitingObserved && !$emailAcquiredBeforeRelease && !empty($emailStatus['running']) && $emailAcquiredAfterRelease, 'retried email issuance must wait on the Teacher lock held by finalization before acquiring it after release');
    dzn_tri_assert($finalizeZResult['exit'] === 0 && is_array($finalizeZResult['result']) && !empty($finalizeZResult['result']['ok']), 'claim finalization must complete while the retried reissue waits: ' . $finalizeZResult['stdout'] . ' ' . $finalizeZResult['stderr']);
    dzn_tri_assert($emailChildResult['exit'] === 0 && is_array($emailChildResult['result']) && empty($emailChildResult['result']['ok']) && ($emailChildResult['result']['error'] ?? '') === 'Teacher already has a linked account', 'retried email issuance must revalidate under the Teacher lock and refuse the now-linked Teacher: ' . $emailChildResult['stdout'] . ' ' . $emailChildResult['stderr']);
    dzn_tri_assert(dzn_tri_active_link($teacherZ) !== null && (int) dzn_tri_active_link($teacherZ)->wordpress_user_id === $userZ && in_array('dzn_teacher', dzn_tri_roles($userZ), true) && dzn_tri_attempt_state($attemptZ) === 'finalized', 'email lookup race must leave one finalized claim, link and role');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teachers WHERE email=%s AND archived_at IS NULL", $emailRace)) === 1, 'email lookup race must not create a duplicate Teacher');

    // 5h. A synthetic transport acceptance with Teacher-lock contention during outcome
    //     persistence must not resend or record a false transport failure.
    wp_set_current_user($adminId);
    $emailD = 'tri-delivery-race-' . $suffix . '@teacher-role-runtime.invalid';
    $issuedD = $service->issueForEmail($emailD, 900, 'runtime-delivery-race-' . $suffix);
    $teacherD = (int) ($issuedD['teacher_id'] ?? 0);
    $generationD = (int) ($issuedD['generation_id'] ?? 0);
    $invitationD = (int) ($issuedD['invitation_id'] ?? 0);
    dzn_tri_assert($teacherD > 0 && $generationD > 0 && $invitationD > 0, 'delivery race fixture must issue a queued invitation');
    $secondD = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $lockNameD = 'dzn_teacher_role_t_' . $teacherD;
    $mailAttemptsD = 0;
    $mailLockAcquiredD = false;
    $transportConfiguredD = static fn($configured) => true;
    $lockTimeoutD = static fn($timeout) => 1;
    $preMailD = static function ($shortCircuit, $atts) use (&$mailAttemptsD, &$mailLockAcquiredD, $secondD, $lockNameD): bool {
        $mailAttemptsD++;
        $got = $secondD->get_var($secondD->prepare('SELECT GET_LOCK(%s,%d)', $lockNameD, 5));
        if ((string) $got !== '1') throw new RuntimeException('delivery race could not acquire the Teacher lock for the transport window');
        $mailLockAcquiredD = true;
        return true;
    };
    add_filter('dzn_teacher_invitation_email_transport_configured', $transportConfiguredD, 10, 1);
    add_filter('dzn_teacher_role_lock_timeout', $lockTimeoutD, 10, 1);
    add_filter('pre_wp_mail', $preMailD, 10, 2);
    $workerDeliver = new ReflectionMethod(\Delnavazan\Platform\Core\Application\TeacherInvitationDeliveryWorker::class, 'deliver');
    $workerDeliver->setAccessible(true);
    $deliveryOutcomeD = null;
    $deliveryErrorD = null;
    $deliveryElapsedD = 0.0;
    $releaseD = '';
    try {
        $startedD = microtime(true);
        $deliveryOutcomeD = $workerDeliver->invoke(null, $generationD, 'https://teacher-role-runtime.invalid/teacher-invitation/');
        $deliveryElapsedD = microtime(true) - $startedD;
    } catch (Throwable $error) {
        $deliveryErrorD = $error;
    } finally {
        $releaseD = (string) $secondD->get_var($secondD->prepare('SELECT RELEASE_LOCK(%s)', $lockNameD));
        remove_filter('pre_wp_mail', $preMailD, 10);
        remove_filter('dzn_teacher_role_lock_timeout', $lockTimeoutD, 10);
        remove_filter('dzn_teacher_invitation_email_transport_configured', $transportConfiguredD, 10);
    }
    dzn_tri_assert($deliveryErrorD === null && $deliveryOutcomeD === 'accepted_by_transport_outcome_unrecorded', 'delivery lock contention after acceptance must report the unresolved recording outcome: ' . ($deliveryErrorD ? $deliveryErrorD->getMessage() : (string) $deliveryOutcomeD));
    dzn_tri_assert($mailAttemptsD === 1 && $mailLockAcquiredD && $releaseD === '1', 'delivery outcome persistence must not resend the accepted email and the contention lock must release cleanly');
    dzn_tri_assert($deliveryElapsedD >= 1.5, 'delivery outcome persistence must have waited on the contested Teacher lock before reporting unresolved');
    $outboxD = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}platform_outbox WHERE generation_id=%d AND event_type='teacher_invitation.delivery_requested' ORDER BY id DESC LIMIT 1", $generationD));
    dzn_tri_assert($outboxD !== null && (string) $outboxD->status === 'prepared' && $outboxD->failure_reason_code === null, 'delivery lock contention must leave the outbox prepared, not falsely failed');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_invitation.delivery_failed' AND aggregate_id=%d AND safe_detail=%s", $invitationD, 'mail_transport_exception')) === 0, 'delivery lock contention must never record a false mail transport failure');
    (new \Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository())->finishPreparedDelivery($generationD, 'delivered', null);
    $outboxD2 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}platform_outbox WHERE generation_id=%d AND event_type='teacher_invitation.delivery_requested' ORDER BY id DESC LIMIT 1", $generationD));
    dzn_tri_assert($outboxD2 !== null && (string) $outboxD2->status === 'delivered' && $mailAttemptsD === 1, 'known accepted outcome must be recordable after lock release without a resend');

    // 5i. Competing dispatchers: a second dispatcher must treat the already-prepared
    //     generation as a no-op and must never mark the first dispatcher's accepted mail failed.
    wp_set_current_user($adminId);
    $emailJ = 'tri-two-dispatch-' . $suffix . '@teacher-role-runtime.invalid';
    $issuedJ = $service->issueForEmail($emailJ, 900, 'runtime-two-dispatch-' . $suffix);
    $teacherJ = (int) ($issuedJ['teacher_id'] ?? 0);
    $generationJ = (int) ($issuedJ['generation_id'] ?? 0);
    $invitationJ = (int) ($issuedJ['invitation_id'] ?? 0);
    dzn_tri_assert($teacherJ > 0 && $generationJ > 0 && $invitationJ > 0, 'two-dispatcher fixture must issue a queued invitation');
    $baseJ = rtrim(sys_get_temp_dir(), '/') . '/dzn-tri-two-dispatch-' . bin2hex(random_bytes(6));
    $readyFirstJ = $baseJ . '.first.ready';
    $mailPausedJ = $baseJ . '.mail.paused';
    $mailReleaseJ = $baseJ . '.mail.release';
    $firstDispatcher = dzn_tri_start_claim_child('deliver', '', '', 1, 0, '', $readyFirstJ, array(
        'DZN_RACE_ACTOR' => '1',
        'DZN_RACE_GENERATION' => (string) $generationJ,
        'DZN_RACE_CLAIM_URL' => 'https://teacher-role-runtime.invalid/teacher-invitation/',
        'DZN_RACE_PAUSE_MAIL_MARKER' => $mailPausedJ,
        'DZN_RACE_PAUSE_MAIL_RELEASE' => $mailReleaseJ,
    ));
    dzn_tri_assert(dzn_tri_wait_file($readyFirstJ) && dzn_tri_wait_file($mailPausedJ), 'first dispatcher must pause after preparation and before synthetic mail acceptance');
    $secondMailAttemptsJ = 0;
    $transportConfiguredJ = static fn($configured) => true;
    $secondPreMailJ = static function ($shortCircuit, $atts) use (&$secondMailAttemptsJ): bool { $secondMailAttemptsJ++; return true; };
    add_filter('dzn_teacher_invitation_email_transport_configured', $transportConfiguredJ, 10, 1);
    add_filter('pre_wp_mail', $secondPreMailJ, 10, 2);
    $workerDeliverJ = new ReflectionMethod(\Delnavazan\Platform\Core\Application\TeacherInvitationDeliveryWorker::class, 'deliver');
    $workerDeliverJ->setAccessible(true);
    $secondOutcomeJ = null;
    $secondErrorJ = null;
    try {
        $secondOutcomeJ = $workerDeliverJ->invoke(null, $generationJ, 'https://teacher-role-runtime.invalid/teacher-invitation/');
    } catch (Throwable $error) {
        $secondErrorJ = $error;
    } finally {
        remove_filter('pre_wp_mail', $secondPreMailJ, 10);
        remove_filter('dzn_teacher_invitation_email_transport_configured', $transportConfiguredJ, 10);
    }
    dzn_tri_assert($secondErrorJ === null && $secondOutcomeJ === 'not_prepared', 'competing dispatcher must treat the already-prepared generation as a no-op: ' . ($secondErrorJ ? $secondErrorJ->getMessage() : (string) $secondOutcomeJ));
    dzn_tri_assert($secondMailAttemptsJ === 0, 'competing dispatcher must not attempt transport');
    $outboxJ = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}platform_outbox WHERE generation_id=%d AND event_type='teacher_invitation.delivery_requested' ORDER BY id DESC LIMIT 1", $generationJ));
    dzn_tri_assert($outboxJ !== null && (string) $outboxJ->status === 'prepared', 'competing dispatcher must leave the first dispatcher prepared outbox untouched');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT delivery_attempt_count FROM {$p}teacher_invitation_generations WHERE id=%d", $generationJ)) === 1, 'competing dispatcher must not prepare a second delivery attempt');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_invitation.delivery_failed' AND aggregate_id=%d", $invitationJ)) === 0, 'competing dispatcher must not write a failure audit');
    file_put_contents($mailReleaseJ, 'go');
    $firstDispatcherResult = dzn_tri_finish_child($firstDispatcher);
    @unlink($readyFirstJ); @unlink($mailPausedJ); @unlink($mailReleaseJ);
    dzn_tri_assert($firstDispatcherResult['exit'] === 0 && is_array($firstDispatcherResult['result']) && !empty($firstDispatcherResult['result']['ok']), 'first dispatcher must complete after release: ' . $firstDispatcherResult['stdout'] . ' ' . $firstDispatcherResult['stderr']);
    dzn_tri_assert(($firstDispatcherResult['result']['outcome'] ?? '') === 'accepted_by_transport' && (int) ($firstDispatcherResult['result']['mail_attempts'] ?? 0) === 1 && $secondMailAttemptsJ === 0, 'two dispatchers must perform exactly one email attempt in total');
    $outboxJ2 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}platform_outbox WHERE generation_id=%d AND event_type='teacher_invitation.delivery_requested' ORDER BY id DESC LIMIT 1", $generationJ));
    dzn_tri_assert($outboxJ2 !== null && (string) $outboxJ2->status === 'delivered' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_invitation.delivery_delivered' AND aggregate_id=%d", $invitationJ)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type='teacher_invitation.delivery_failed' AND aggregate_id=%d", $invitationJ)) === 0, 'two-dispatcher race must end delivered with one success audit and no failure audit');

    // 5j. Locking-read failures must not masquerade as verified no-ops or success:
    //     inject generation and outbox FOR UPDATE read errors; assert no mail, no audit,
    //     unchanged queued/pending state and the explicit operator warning.
    $screenNotice = new ReflectionMethod(\Delnavazan\Platform\Admin\Controller\ScreenController::class, 'failureNotice');
    $screenNotice->setAccessible(true);
    $unverifiedNotice = $screenNotice->invoke(null, 'invitation_dispatch_state_unverified');
    dzn_tri_assert(is_string($unverifiedNotice) && str_contains($unverifiedNotice, 'The invitation was saved, but immediate dispatch could not be verified.') && !str_contains($unverifiedNotice, 'no status was changed') && $unverifiedNotice !== 'Operation failed; no change was saved.', 'unverified dispatch state must surface an explicit operator warning without claiming no status changed');
    foreach (array('generation', 'outbox') as $failureMode) {
        wp_set_current_user($adminId);
        $emailK = 'tri-read-failure-' . $failureMode . '-' . $suffix . '@teacher-role-runtime.invalid';
        $issuedK = $service->issueForEmail($emailK, 900, 'runtime-read-failure-' . $failureMode . '-' . $suffix);
        $teacherK = (int) ($issuedK['teacher_id'] ?? 0);
        $generationK = (int) ($issuedK['generation_id'] ?? 0);
        $invitationK = (int) ($issuedK['invitation_id'] ?? 0);
        dzn_tri_assert($teacherK > 0 && $generationK > 0 && $invitationK > 0, 'read-failure fixture must issue a queued invitation');
        $mailAttemptsK = 0;
        $transportConfiguredK = static fn($configured) => true;
        $preMailK = static function ($shortCircuit, $atts) use (&$mailAttemptsK): bool { $mailAttemptsK++; return true; };
        $queryFailureFilter = static function ($query) use ($failureMode, $p): string {
            if ($failureMode === 'generation' && str_contains((string) $query, 'FROM ' . $p . 'teacher_invitation_generations') && str_contains((string) $query, 'FOR UPDATE')) {
                return 'SELECT id FROM ' . $p . '__missing_generation_lock_probe FOR UPDATE';
            }
            if ($failureMode === 'outbox' && str_contains((string) $query, 'FROM ' . $p . 'platform_outbox') && str_contains((string) $query, 'FOR UPDATE')) {
                return 'SELECT id FROM ' . $p . '__missing_outbox_lock_probe FOR UPDATE';
            }
            return (string) $query;
        };
        add_filter('dzn_teacher_invitation_email_transport_configured', $transportConfiguredK, 10, 1);
        add_filter('pre_wp_mail', $preMailK, 10, 2);
        add_filter('query', $queryFailureFilter, 10, 1);
        $outcomeK = null;
        $errorK = null;
        $oldSuppressionK = $wpdb->suppress_errors(true);
        try {
            $outcomeK = $workerDeliverJ->invoke(null, $generationK, 'https://teacher-role-runtime.invalid/teacher-invitation/');
        } catch (Throwable $error) {
            $errorK = $error;
        } finally {
            remove_filter('pre_wp_mail', $preMailK, 10);
            remove_filter('dzn_teacher_invitation_email_transport_configured', $transportConfiguredK, 10);
            remove_filter('query', $queryFailureFilter, 10);
            $wpdb->suppress_errors($oldSuppressionK);
        }
        dzn_tri_assert($errorK === null && $outcomeK === 'dispatch_state_unverified', 'locking-read failure must report dispatch_state_unverified: ' . ($errorK ? $errorK->getMessage() : (string) $outcomeK));
        dzn_tri_assert($mailAttemptsK === 0, 'locking-read failure must not attempt mail');
        $outboxK = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}platform_outbox WHERE generation_id=%d AND event_type='teacher_invitation.delivery_requested' ORDER BY id DESC LIMIT 1", $generationK));
        $generationRowK = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}teacher_invitation_generations WHERE id=%d", $generationK));
        dzn_tri_assert($outboxK !== null && (string) $outboxK->status === 'pending' && $outboxK->failure_reason_code === null && $generationRowK !== null && (string) $generationRowK->status === 'queued_for_delivery' && (int) $generationRowK->delivery_attempt_count === 0, 'locking-read failure must leave the queued delivery unchanged');
        dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type IN ('teacher_invitation.delivery_failed','teacher_invitation.delivery_delivered') AND aggregate_id=%d", $invitationK)) === 0, 'locking-read failure must not write a delivery outcome audit');
    }

    // 5k. A committed reissue followed by an injected dispatch read failure must keep
    //     the supersession/replacement facts honest and warn that issuance was saved
    //     while immediate dispatch remains unverified.
    wp_set_current_user($adminId);
    $emailL = 'tri-reissue-read-failure-' . $suffix . '@teacher-role-runtime.invalid';
    $firstIssueL = $service->issueForEmail($emailL, 900, 'runtime-reissue-read-failure-first-' . $suffix);
    $teacherL = (int) ($firstIssueL['teacher_id'] ?? 0);
    $generationFirstL = (int) ($firstIssueL['generation_id'] ?? 0);
    $invitationL = (int) ($firstIssueL['invitation_id'] ?? 0);
    dzn_tri_assert($teacherL > 0 && $generationFirstL > 0 && $invitationL > 0, 'reissue read-failure fixture must create the original invitation');
    $reissueL = $service->issueForEmail($emailL, 900, 'runtime-reissue-read-failure-second-' . $suffix);
    $generationReplacementL = (int) ($reissueL['generation_id'] ?? 0);
    dzn_tri_assert($generationReplacementL > 0 && $generationReplacementL !== $generationFirstL, 'committed reissue must create a replacement generation');
    $mailAttemptsL = 0;
    $transportConfiguredL = static fn($configured) => true;
    $preMailL = static function ($shortCircuit, $atts) use (&$mailAttemptsL): bool { $mailAttemptsL++; return true; };
    $reissueFailureFilter = static function ($query) use ($p): string {
        if (str_contains((string) $query, 'FROM ' . $p . 'teacher_invitation_generations') && str_contains((string) $query, 'FOR UPDATE')) {
            return 'SELECT id FROM ' . $p . '__missing_reissue_generation_lock_probe FOR UPDATE';
        }
        return (string) $query;
    };
    add_filter('dzn_teacher_invitation_email_transport_configured', $transportConfiguredL, 10, 1);
    add_filter('pre_wp_mail', $preMailL, 10, 2);
    add_filter('query', $reissueFailureFilter, 10, 1);
    $reissueOutcomeL = null;
    $reissueErrorL = null;
    $oldSuppressionL = $wpdb->suppress_errors(true);
    try {
        $reissueOutcomeL = $workerDeliverJ->invoke(null, $generationReplacementL, 'https://teacher-role-runtime.invalid/teacher-invitation/');
    } catch (Throwable $error) {
        $reissueErrorL = $error;
    } finally {
        remove_filter('pre_wp_mail', $preMailL, 10);
        remove_filter('dzn_teacher_invitation_email_transport_configured', $transportConfiguredL, 10);
        remove_filter('query', $reissueFailureFilter, 10);
        $wpdb->suppress_errors($oldSuppressionL);
    }
    dzn_tri_assert($reissueErrorL === null && $reissueOutcomeL === 'dispatch_state_unverified', 'reissue dispatch read failure must report dispatch_state_unverified: ' . ($reissueErrorL ? $reissueErrorL->getMessage() : (string) $reissueOutcomeL));
    dzn_tri_assert($mailAttemptsL === 0, 'reissue dispatch read failure must not attempt mail');
    $firstGenerationRowL = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}teacher_invitation_generations WHERE id=%d", $generationFirstL));
    $replacementGenerationRowL = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}teacher_invitation_generations WHERE id=%d", $generationReplacementL));
    $firstOutboxL = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}platform_outbox WHERE generation_id=%d AND event_type='teacher_invitation.delivery_requested' ORDER BY id DESC LIMIT 1", $generationFirstL));
    $replacementOutboxL = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}platform_outbox WHERE generation_id=%d AND event_type='teacher_invitation.delivery_requested' ORDER BY id DESC LIMIT 1", $generationReplacementL));
    dzn_tri_assert($firstGenerationRowL !== null && (string) $firstGenerationRowL->status === 'superseded', 'committed reissue must leave the prior generation superseded');
    dzn_tri_assert($firstOutboxL !== null && (string) $firstOutboxL->status === 'cancelled', 'committed reissue must cancel the prior pending delivery outbox');
    dzn_tri_assert($replacementGenerationRowL !== null && (string) $replacementGenerationRowL->status === 'queued_for_delivery' && (int) $replacementGenerationRowL->delivery_attempt_count === 0 && $replacementOutboxL !== null && (string) $replacementOutboxL->status === 'pending' && $replacementOutboxL->failure_reason_code === null, 'dispatch read failure must leave the replacement generation queued and pending');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type IN ('teacher_invitation.delivery_failed','teacher_invitation.delivery_delivered') AND aggregate_id=%d", $invitationL)) === 0, 'reissue dispatch read failure must not write a delivery outcome audit');
    $reissueWarningL = $screenNotice->invoke(null, 'invitation_dispatch_state_unverified');
    dzn_tri_assert(is_string($reissueWarningL) && str_contains($reissueWarningL, 'The invitation was saved, but immediate dispatch could not be verified.') && !str_contains($reissueWarningL, 'no status was changed'), 'reissue warning must say issuance was saved while dispatch is unverified');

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
    $bookingFixture = $GLOBALS['dzn_pia_booking_fixture'] ?? ($booking ?? null);
    dzn_tri_assert(is_callable($bookingFixture), 'the runtime booking fixture helper must create a dedicated outcome-free intro');
    $driftIntro = $bookingFixture('role-drift-intro', 0, '12:00:00');
    $introUid = (string) ($driftIntro['confirmation'] ?? '');
    dzn_tri_assert($introUid !== '', 'dedicated introductory booking fixture must return its confirmation UID');
    $introRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_confirmations WHERE uid=%s", $introUid));
    dzn_tri_assert($introRow !== null && (int) $introRow->teacher_id === $teacherReal, 'dedicated introductory booking row must belong to the fixture Teacher');
    dzn_tri_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", (int) $introRow->booking_request_id)) === 0, 'dedicated intro fixture must have no recorded outcome');
    $introStart = gmdate('Y-m-d H:i:s', time() + 86400);
    $introEnd = gmdate('Y-m-d H:i:s', time() + 88200);
    $now = gmdate('Y-m-d H:i:s');
    $wpdb->update($p . 'booking_request_confirmations', array(
        'starts_at_utc' => $introStart, 'ends_at_utc' => $introEnd,
        'schedule_timezone' => 'UTC', 'local_wall_date' => substr($introStart, 0, 10), 'local_wall_time' => substr($introStart, 11),
        'provider_code' => 'google_calendar', 'provider_event_digest' => str_repeat('a', 64),
        'confirmed_at' => $now, 'updated_at' => $now, 'updated_by' => $adminId,
    ), array('id' => (int) $introRow->id));
    $introUid = (string) $introRow->uid;

    dzn_tri_set_current_user($userReal);
    $uReal = dzn_tri_fresh_user($userReal);
    $uReal->remove_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($userReal);
    dzn_tri_set_current_user($userReal);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === true, 'role drift must retain owner-scoped schedule access for the exact active canonical principal');
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal + 100000) === false, 'role drift must not grant schedule access for another Teacher');
    $portalRead = (new PortalAuthenticatedReadService())->teacher();
    dzn_tri_assert(!empty($portalRead['lessons']) && !empty($portalRead['booking_classes']), 'authenticated Teacher read must include the real canonical and introductory class rows after role drift');
    $canonicalLesson = null;
    foreach ((array) ($portalRead['lessons'] ?? array()) as $portalLesson) {
        if (!is_array($portalLesson) || (int) ($portalLesson['lesson_id'] ?? 0) < 1) continue;
        if ((string) ($portalLesson['lifecycle_state'] ?? '') === 'cancelled') continue;
        if (strtotime((string) ($portalLesson['starts_at_utc'] ?? '') . ' UTC') < time()) continue;
        $owned = $wpdb->get_row($wpdb->prepare(
            "SELECT l.id,l.uid lesson_uid,v.uid schedule_uid FROM {$p}lessons l INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 WHERE l.id=%d AND l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL",
            (int) $portalLesson['lesson_id']
        ));
        if ($owned) { $canonicalLesson = $owned; break; }
    }
    dzn_tri_assert($canonicalLesson !== null, 'a real owned canonical scheduled class row must be visible in the portal read for the Classes proof');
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
    dzn_tri_set_current_user($userReal);
    $deny = static function (array $allcaps, array $caps, array $args, object $user) use ($userReal): array {
        if ((int) ($args[1] ?? 0) === $userReal && in_array('dzn_view_own_portal_schedule', $caps, true)) $allcaps['dzn_view_own_portal_schedule'] = false;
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
    dzn_tri_set_current_user($userReal);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === false, 'roleless explicit denial must be respected');
    $rolelessDenied = false;
    try { (new TeacherUpcomingBookingReadService())->forTeacher($teacherReal); }
    catch (InvalidArgumentException $error) { $rolelessDenied = $error->getMessage() === 'portal_object_not_owned'; }
    dzn_tri_assert($rolelessDenied, 'roleless explicit denial must refuse owner-scoped read');
    remove_filter('user_has_cap', $deny, 999);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === true, 'schedule fallback must resume after the denial filter is removed');

    // Stored negative capability and mapped do_not_allow denials are respected too.
    $uReal = dzn_tri_fresh_user($userReal);
    $uReal->add_cap('dzn_view_own_portal_schedule', false);
    if (function_exists('clean_user_cache')) clean_user_cache($userReal);
    dzn_tri_set_current_user($userReal);
    dzn_tri_assert(current_user_can('dzn_view_own_portal_schedule') === false && TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === false, 'stored per-user false capability denial must be respected');
    $uReal = dzn_tri_fresh_user($userReal);
    $uReal->remove_cap('dzn_view_own_portal_schedule');
    if (function_exists('clean_user_cache')) clean_user_cache($userReal);
    dzn_tri_set_current_user($userReal);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === true, 'fallback must resume after stored denial removal');
    $denyMap = static function (array $caps, string $cap, int $userId, array $args) use ($userReal): array {
        if ($userId === $userReal && $cap === 'dzn_view_own_portal_schedule') return array('do_not_allow');
        return $caps;
    };
    add_filter('map_meta_cap', $denyMap, 999, 4);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === false, 'mapped do_not_allow denial must be respected');
    remove_filter('map_meta_cap', $denyMap, 999);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userReal, $teacherReal) === true, 'fallback must resume after mapped denial removal');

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
