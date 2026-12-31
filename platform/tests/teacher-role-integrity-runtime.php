<?php
/**
 * Disposable WordPress/MariaDB runtime proof for the Teacher role authority.
 *
 * Invoked from post-intro-enrolment-automation-runtime.php in the required
 * Post-intro runtime lifecycle job. Synthetic identities only; no provider call.
 *
 * Proves:
 * - finalized claim/link replay after offboard, archive and onboarding reset is
 *   non-mutating and never restores the Teacher role;
 * - existing-account and provisioned-account claims preserve unrelated roles,
 *   persist durable audit evidence, and recover after a lost role projection;
 * - cleanup retry through login removes a stale role after revocation;
 * - failed canonical claim work does not publish a role to another connection;
 * - owner-scoped schedule reads survive role drift only for the exact active
 *   canonical principal, respect an explicit denial, and leave writes blocked;
 * - two-connection offboard/reset against relink remain serialized by the
 *   principal lock with no role/link split brain.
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
use Delnavazan\Platform\Portals\TeacherUpcomingBookingReadService;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$adminId = 1;
wp_set_current_user($adminId);
require_once ABSPATH . 'wp-admin/includes/user.php';

$suffix = substr(hash('sha256', wp_generate_uuid4()), 0, 12);
$createdUsers = array();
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
function dzn_tri_user(int $userId, string $role): int {
    $suffix = $GLOBALS['suffix'];
    $email = 'tri-user-' . $userId . '-' . $suffix . '@teacher-role-runtime.invalid';
    $login = 'tri-' . $userId . '-' . substr(hash('sha256', $email), 0, 20);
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
    $suffix = $GLOBALS['suffix'];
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
    global $adminId, $createdUsers;
    wp_set_current_user($adminId);
    [$teacherId, $email, $secret] = dzn_tri_issue($service, $label);
    $userId = dzn_tri_user(count($createdUsers) + 1, $role);
    $createdUsers[] = $userId;
    wp_set_current_user($userId);
    $command = 'dzn-tri-' . $label . '-claim-' . $GLOBALS['suffix'];
    $attemptId = $service->beginExistingClaim($secret, $userId, $command);
    $service->finalizeClaim($command, $userId, $attemptId);
    return array('teacher_id' => $teacherId, 'user_id' => $userId, 'email' => $email, 'secret' => $secret, 'command' => $command, 'attempt_id' => $attemptId);
}
function dzn_tri_audit_count(string $event, int $teacherId): int {
    global $wpdb, $p;
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}platform_audit_events WHERE event_type=%s AND aggregate_type='teacher' AND aggregate_id=%d",
        $event, $teacherId
    ));
}
function dzn_tri_active_link(int $teacherId): ?object {
    global $wpdb, $p;
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$p}teacher_principal_links WHERE teacher_id=%d AND status='active' AND revoked_at IS NULL",
        $teacherId
    ));
}
function dzn_tri_race(string $action, int $teacherId, int $userId): array {
    $barrier = rtrim(sys_get_temp_dir(), '/') . '/dzn-tri-race-' . bin2hex(random_bytes(6));
    $env = getenv();
    if (!is_array($env)) $env = array();
    $env = array_merge($env, array(
        'DZN_TEACHER_ROLE_RACE' => 'authority',
        'DZN_WP_ROOT' => ABSPATH,
        'DZN_RACE_ACTOR' => (string) 1,
        'DZN_RACE_ACTION' => $action,
        'DZN_RACE_TEACHER' => (string) $teacherId,
        'DZN_RACE_USER' => (string) $userId,
        'DZN_RACE_START' => $barrier,
    ));
    $proc = proc_open(array(PHP_BINARY, __DIR__ . '/teacher-role-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
    if (!is_resource($proc)) throw new RuntimeException('Teacher role race child could not start');
    usleep(250000);
    file_put_contents($barrier, 'go');
    return array('proc' => $proc, 'pipes' => $pipes, 'barrier' => $barrier, 'started' => microtime(true));
}
function dzn_tri_race_finish(array $child, ?string $parentError, bool $parentOk): void {
    $stdout = (string) stream_get_contents($child['pipes'][1]);
    $stderr = (string) stream_get_contents($child['pipes'][2]);
    fclose($child['pipes'][1]);
    fclose($child['pipes'][2]);
    $exit = proc_close($child['proc']);
    @unlink($child['barrier']);
    $result = json_decode($stdout, true);
    dzn_tri_assert($exit === 0 && is_array($result) && !empty($result['ok']), 'race child must complete successfully: ' . $stdout . ' ' . $stderr);
    unset($parentError, $parentOk);
}

try {
    // 1. Existing-account claim grants additively; finalized replay before and
    //    after offboard is non-mutating; cleanup retry through login is durable.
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
    $savedAttempt = $a['attempt_id'];
    $savedUser = $a['user_id'];
    $savedCommand = $a['command'];
    $service->finalizeClaim($savedCommand, $savedUser, $savedAttempt);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($savedUser), true), 'finalized replay after offboard must never restore dzn_teacher');
    wp_set_current_user($savedUser);
    $resumeRejected = false;
    try { $service->beginExistingClaim($a['secret'], $savedUser, 'dzn-tri-run-resume-offboard-' . $suffix); }
    catch (Throwable $error) { $resumeRejected = true; }
    dzn_tri_assert($resumeRejected && !in_array('dzn_teacher', dzn_tri_roles($savedUser), true), 'revoked invitation secret must not restore Teacher role');

    // A stale role left by a failed cleanup is removed by the next login reconciliation.
    wp_set_current_user($adminId);
    $stale = dzn_tri_fresh_user($savedUser);
    $stale->add_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($savedUser);
    $loginUser = dzn_tri_fresh_user($savedUser);
    do_action('wp_login', (string) $loginUser->user_login, $loginUser);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($savedUser), true), 'login reconciliation must retry and remove a stale Teacher role after revocation');

    // 2. Archive and onboarding reset replay after revocation are non-mutating.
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
    dzn_tri_assert(!empty($resetResult['linked_user_id']) && $resetResult['deleted_user'] === false, 'reset must preserve a subscriber account');
    $rolesC = dzn_tri_roles($c['user_id']);
    dzn_tri_assert(!in_array('dzn_teacher', $rolesC, true) && in_array('subscriber', $rolesC, true), 'reset must remove only the Teacher role');
    $service->finalizeClaim($c['command'], $c['user_id'], $c['attempt_id']);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($c['user_id']), true), 'finalized replay after reset must never restore dzn_teacher');

    // Exclusive onboarding reset deletes the account only after the guarded commit; replay cannot recreate it.
    $d = dzn_tri_claim_existing($service, 'exclusive-d', 'dzn_teacher');
    wp_set_current_user($adminId);
    $exclusiveReset = (new TeacherOnboardingLifecycleService())->resetOnboarding($d['teacher_id'], 'runtime_reset_exclusive');
    dzn_tri_assert($exclusiveReset['deleted_user'] === true, 'exclusive onboarding reset must delete the account');
    $service->finalizeClaim($d['command'], $d['user_id'], $d['attempt_id']);
    dzn_tri_assert(dzn_tri_fresh_user($d['user_id']) === false, 'finalized replay after exclusive reset must not recreate or re-role the account');

    // 3. Provisioned-account claim + login recovery after lost projection.
    wp_set_current_user($adminId);
    [$teacherE, $emailE, $secretE] = dzn_tri_issue($service, 'provision-e');
    $provisionCommand = 'dzn-tri-provision-e-' . $suffix;
    $claimE = $service->beginProvisioning($secretE, $provisionCommand);
    dzn_tri_assert((int) ($claimE['attempt_id'] ?? 0) > 0, 'provisioning claim must start');
    $userE = dzn_tri_user(count($createdUsers) + 1, 'subscriber');
    $createdUsers[] = $userE;
    $service->recordProvisioningResult($provisionCommand, $userE, true);
    $service->finalizeClaim($provisionCommand, $userE);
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
    $resumeCommand = 'dzn-tri-existing-f-resume-' . $suffix;
    $resumeAttempt = $service->beginExistingClaim($f['secret'], $f['user_id'], $resumeCommand);
    dzn_tri_assert($resumeAttempt === $f['attempt_id'], 'same invitation must resume the finalized attempt for the same authenticated principal');
    $service->finalizeClaim($resumeCommand, $f['user_id'], $resumeAttempt);
    dzn_tri_assert(!in_array('dzn_teacher', dzn_tri_roles($f['user_id']), true), 'finalized resume replay itself must not mutate the role');
    TeacherRoleAuthority::reconcileForUser($f['user_id'], 'claim_complete', $f['user_id'], $f['command']);
    dzn_tri_assert(in_array('dzn_teacher', dzn_tri_roles($f['user_id']), true), 'claim completion reconciliation must recover the existing account role');

    // 4. A failed canonical claim never publishes a role to another connection.
    wp_set_current_user($adminId);
    $g = dzn_tri_claim_existing($service, 'failed-g');
    // Create a fresh pending claim whose generation is expired before finalization.
    [$teacherH, $emailH, $secretH] = dzn_tri_issue($service, 'failed-h');
    $userH = dzn_tri_user(count($createdUsers) + 1, 'subscriber');
    $createdUsers[] = $userH;
    wp_set_current_user($userH);
    $failedCommand = 'dzn-tri-failed-h-' . $suffix;
    $failedAttempt = $service->beginExistingClaim($secretH, $userH, $failedCommand);
    $wpdb->update($p . 'teacher_invitation_generations', array('expires_at' => gmdate('Y-m-d H:i:s', time() - 60)), array('id' => (int) $wpdb->get_var($wpdb->prepare("SELECT generation_id FROM {$p}account_claim_attempts WHERE id=%d", $failedAttempt))));
    $claimFailed = false;
    try { $service->finalizeClaim($failedCommand, $userH); } catch (Throwable $error) { $claimFailed = true; }
    dzn_tri_assert($claimFailed, 'expired invitation claim must fail');
    $second = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $capsH = (string) $second->get_var($second->prepare("SELECT meta_value FROM {$wpdb->prefix}usermeta WHERE user_id=%d AND meta_key=%s", $userH, $wpdb->prefix . 'capabilities'));
    dzn_tri_assert(!str_contains($capsH, 'dzn_teacher') && !in_array('dzn_teacher', dzn_tri_roles($userH), true), 'failed canonical claim must not publish a role to another connection');
    unset($g, $teacherH, $emailH);

    // 5. Owner-scoped schedule read survives role drift only for the exact active
    //    canonical principal; explicit denial is respected and writes stay gated.
    $i = dzn_tri_claim_existing($service, 'classes-i');
    $teacherI = $i['teacher_id'];
    $userI = $i['user_id'];
    $now = gmdate('Y-m-d H:i:s');
    $wpdb->update($p . 'teachers', array('timezone' => 'UTC', 'timezone_source' => 'admin_selected', 'status' => 'active', 'archived_at' => null, 'updated_at' => $now, 'updated_by' => $adminId), array('id' => $teacherI));
    $wpdb->update($p . 'teacher_onboarding_states', array('state' => 'active', 'readiness_state' => 'ready', 'profile_state' => 'complete', 'availability_state' => 'complete', 'updated_at' => $now, 'updated_by' => $adminId), array('teacher_id' => $teacherI));
    $wpdb->insert($p . 'teacher_availability_profiles', array('teacher_id' => $teacherI, 'timezone' => 'UTC', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $adminId, 'updated_by' => $adminId));
    $profileId = (int) $wpdb->insert_id;
    $wpdb->insert($p . 'teacher_availability_rules', array('profile_id' => $profileId, 'teacher_id' => $teacherI, 'weekday' => 1, 'local_start_time' => '09:00:00', 'local_end_time' => '10:00:00', 'state' => 'requestable', 'timezone' => 'UTC', 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $adminId, 'updated_by' => $adminId));
    wp_set_current_user($userI);
    $uI = dzn_tri_fresh_user($userI);
    $uI->remove_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($userI);
    wp_set_current_user($userI);
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userI, $teacherI) === true, 'role drift must retain owner-scoped schedule access for the exact active canonical principal');
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userI, $teacherI + 100000) === false, 'role drift must not grant schedule access for another Teacher');
    $upcoming = (new TeacherUpcomingBookingReadService())->forTeacher($teacherI);
    dzn_tri_assert(is_array($upcoming), 'confirmed-booking read must remain available after role drift');
    $driftModel = dzn_theme_platform_teacher_model('classes');
    dzn_tri_assert(!empty($driftModel['available']) && ($driftModel['screen'] ?? '') === 'classes', 'authenticated Classes model must render after role drift');

    // Explicit capability denial on a user still holding the role is respected.
    $uI = dzn_tri_fresh_user($userI);
    $uI->add_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($userI);
    wp_set_current_user($userI);
    $deny = static function ($allcaps, $caps, $args, $user) use ($userI) {
        if ((int) ($user->ID ?? 0) === $userI && in_array('dzn_view_own_portal_schedule', (array) $caps, true)) {
            $allcaps['dzn_view_own_portal_schedule'] = false;
        }
        return $allcaps;
    };
    add_filter('user_has_cap', $deny, 999, 4);
    dzn_tri_assert(current_user_can('dzn_view_own_portal_schedule') === false && TeacherRoleAuthority::canReadOwnSchedule($userI, $teacherI) === false, 'explicit capability denial must not be overridden');
    $deniedRead = false;
    try { (new TeacherUpcomingBookingReadService())->forTeacher($teacherI); }
    catch (InvalidArgumentException $error) { $deniedRead = $error->getMessage() === 'portal_object_not_owned'; }
    dzn_tri_assert($deniedRead, 'explicit denial must refuse owner-scoped schedule read');
    $deniedModel = dzn_theme_platform_teacher_model('classes');
    dzn_tri_assert(empty($deniedModel['available']), 'explicit denial must not render the Classes model as available');
    remove_filter('user_has_cap', $deny, 999);
    $writeBlocked = false;
    $uI = dzn_tri_fresh_user($userI);
    $uI->remove_role('dzn_teacher');
    if (function_exists('clean_user_cache')) clean_user_cache($userI);
    wp_set_current_user($userI);
    try { (new TeacherClassNoteService())->saveForLesson(str_repeat('A', 26), str_repeat('B', 26), 'runtime write permission probe'); }
    catch (InvalidArgumentException $error) { $writeBlocked = $error->getMessage() === 'portal_object_not_owned'; }
    dzn_tri_assert($writeBlocked, 'role drift must not widen write permissions');

    // Revoked link removes owner-scoped schedule fallback.
    $wpdb->update($p . 'teacher_principal_links', array('status' => 'revoked', 'revoked_at' => $now, 'revoked_by' => $adminId, 'reason_code' => 'runtime_revoked'), array('teacher_id' => $teacherI, 'status' => 'active'));
    dzn_tri_assert(TeacherRoleAuthority::canReadOwnSchedule($userI, $teacherI) === false, 'revoked canonical link must revoke owner-scoped schedule access');

    // 6. Two-connection offboard versus relink remains serialized by the principal lock.
    $j = dzn_tri_claim_existing($service, 'race-offboard-j');
    $childJ = dzn_tri_race('offboard', $j['teacher_id'], $j['user_id']);
    wp_set_current_user($adminId);
    $parentErrorJ = null; $parentOkJ = false;
    try { $service->linkExistingPrincipal($j['teacher_id'], $j['user_id']); $parentOkJ = true; }
    catch (Throwable $error) { $parentErrorJ = $error->getMessage(); }
    dzn_tri_race_finish($childJ, $parentErrorJ, $parentOkJ);
    $linkJ = dzn_tri_active_link($j['teacher_id']);
    $rolesJ = dzn_tri_roles($j['user_id']);
    if ($parentOkJ) {
        dzn_tri_assert($linkJ !== null && in_array('dzn_teacher', $rolesJ, true), 'winning relink must leave an active link with the Teacher role');
    } else {
        dzn_tri_assert($linkJ === null && !in_array('dzn_teacher', $rolesJ, true), 'losing relink after offboard must leave no active link and no Teacher role: ' . (string) $parentErrorJ);
    }

    // 7. Two-connection exclusive reset versus relink never leaves an orphan role or link.
    $k = dzn_tri_claim_existing($service, 'race-reset-k', 'dzn_teacher');
    $childK = dzn_tri_race('reset', $k['teacher_id'], $k['user_id']);
    wp_set_current_user($adminId);
    $parentErrorK = null; $parentOkK = false;
    try { $service->linkExistingPrincipal($k['teacher_id'], $k['user_id']); $parentOkK = true; }
    catch (Throwable $error) { $parentErrorK = $error->getMessage(); }
    dzn_tri_race_finish($childK, $parentErrorK, $parentOkK);
    dzn_tri_assert(dzn_tri_fresh_user($k['user_id']) === false, 'exclusive reset must delete the account even when raced with relink');
    dzn_tri_assert(dzn_tri_active_link($k['teacher_id']) === null, 'exclusive reset race must leave no active link to a deleted account');

    echo "Teacher role integrity runtime passed\n";
} finally {
    wp_set_current_user($adminId);
    foreach ($createdUsers as $userId) {
        if (dzn_tri_fresh_user($userId)) {
            try { wp_delete_user($userId); } catch (Throwable $ignored) {}
        }
    }
}
