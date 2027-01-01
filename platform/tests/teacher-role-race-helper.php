<?php
/**
 * Child-process helper for the disposable Teacher role authority proofs.
 *
 * Never a standalone test and never runs in production. The parent runtime starts it with
 * DZN_WP_ROOT pointing at the disposable WordPress install. It either holds the exact MySQL
 * advisory lock used by TeacherRoleAuthority until a release file appears, or performs one
 * claim-start/finalization operation after a barrier so two connections can race on the same
 * generation/attempt rows.
 */
$lockHold = getenv('DZN_TEACHER_ROLE_LOCK_HOLD') === 'authority';
$claimRace = getenv('DZN_TEACHER_ROLE_CLAIM_RACE') === 'authority';
$expiryHold = getenv('DZN_TEACHER_ROLE_GENERATION_EXPIRY') === 'authority';
if (!$lockHold && !$claimRace && !$expiryHold) {
    fwrite(STDERR, "Teacher role race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Teacher role race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Teacher role race helper is disposable-runtime only.\n");
    exit(1);
}

if ($expiryHold) {
    $generationId = (int) getenv('DZN_RACE_GENERATION');
    $locked = (string) getenv('DZN_RACE_LOCKED');
    $release = (string) getenv('DZN_RACE_RELEASE');
    if ($generationId < 1 || $locked === '' || $release === '') {
        fwrite(STDERR, "Teacher role generation expiry helper received incomplete context.\n");
        exit(1);
    }
    global $wpdb;
    $table = $wpdb->prefix . 'dzn_teacher_invitation_generations';
    $wpdb->query('START TRANSACTION');
    $row = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE id=%d FOR UPDATE", $generationId));
    if (!$row) {
        $wpdb->query('ROLLBACK');
        echo json_encode(array('ok' => false, 'error' => 'generation_missing'));
        exit(0);
    }
    file_put_contents($locked, 'locked');
    $deadline = microtime(true) + 30.0;
    while (!is_file($release) && microtime(true) < $deadline) usleep(20000);
    $wpdb->query($wpdb->prepare("UPDATE {$table} SET expires_at=UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id=%d", $generationId));
    $wpdb->query('COMMIT');
    echo json_encode(array('ok' => true));
    exit(0);
}

if ($claimRace) {
    $actor = max(1, (int) getenv('DZN_RACE_ACTOR'));
    $action = (string) getenv('DZN_RACE_ACTION');
    $secret = (string) getenv('DZN_RACE_SECRET');
    $command = (string) getenv('DZN_RACE_COMMAND');
    $userId = (int) getenv('DZN_RACE_USER');
    $attemptId = (int) getenv('DZN_RACE_ATTEMPT');
    $teacherId = (int) getenv('DZN_RACE_TEACHER');
    $recipient = (string) getenv('DZN_RACE_RECIPIENT');
    $generationId = (int) getenv('DZN_RACE_GENERATION');
    $claimUrl = (string) getenv('DZN_RACE_CLAIM_URL');
    $ready = (string) getenv('DZN_RACE_READY');
    $barrier = (string) getenv('DZN_RACE_START');
    if (!in_array($action, array('begin_existing', 'finalize', 'revoke', 'reissue', 'issue_email', 'deliver'), true)) {
        fwrite(STDERR, "Teacher role claim race helper received unknown action.\n");
        exit(1);
    }
    if (in_array($action, array('begin_existing', 'finalize'), true) && ($secret === '' || $command === '' || $userId < 1)) {
        fwrite(STDERR, "Teacher role claim race helper received incomplete claim context.\n");
        exit(1);
    }
    if (in_array($action, array('revoke', 'reissue'), true) && $teacherId < 1) {
        fwrite(STDERR, "Teacher role claim race helper received incomplete invitation context.\n");
        exit(1);
    }
    if (in_array($action, array('reissue', 'issue_email'), true) && $recipient === '') {
        fwrite(STDERR, "Teacher role claim race helper received incomplete reissue context.\n");
        exit(1);
    }
    if ($action === 'deliver' && ($generationId < 1 || $claimUrl === '')) {
        fwrite(STDERR, "Teacher role claim race helper received incomplete delivery context.\n");
        exit(1);
    }
    wp_set_current_user($actor);
    $pauseOperation = (string) getenv('DZN_RACE_PAUSE_OPERATION');
    $pauseMarker = (string) getenv('DZN_RACE_PAUSE_MARKER');
    $pauseRelease = (string) getenv('DZN_RACE_PAUSE_RELEASE');
    if ($pauseOperation !== '' && $pauseMarker !== '' && $pauseRelease !== '') {
        add_action('dzn_teacher_invitation_teacher_lock_held', static function ($operation, $lockedTeacherId) use ($pauseOperation, $pauseMarker, $pauseRelease): void {
            if ((string) $operation !== $pauseOperation) return;
            file_put_contents($pauseMarker, 'paused');
            $deadline = microtime(true) + 20.0;
            while (!is_file($pauseRelease) && microtime(true) < $deadline) usleep(20000);
        }, 10, 2);
    }
    $pauseEmailMarker = (string) getenv('DZN_RACE_PAUSE_EMAIL_MARKER');
    $pauseEmailRelease = (string) getenv('DZN_RACE_PAUSE_EMAIL_RELEASE');
    if ($pauseEmailMarker !== '' && $pauseEmailRelease !== '') {
        add_action('dzn_teacher_invitation_recipient_lookup_completed', static function ($recipient, $matchedTeacherId) use ($pauseEmailMarker, $pauseEmailRelease): void {
            static $paused = false;
            if ($paused) return;
            $paused = true;
            file_put_contents($pauseEmailMarker, 'paused');
            $deadline = microtime(true) + 20.0;
            while (!is_file($pauseEmailRelease) && microtime(true) < $deadline) usleep(20000);
        }, 10, 2);
    }
    $waitLock = (string) getenv('DZN_RACE_WAIT_LOCK');
    $waitMarker = (string) getenv('DZN_RACE_WAIT_MARKER');
    if ($waitMarker !== '') {
        add_action('dzn_teacher_role_lock_waiting', static function ($name) use ($waitLock, $waitMarker): void {
            if ($waitLock !== '' && (string) $name !== $waitLock) return;
            file_put_contents($waitMarker, 'waiting');
        }, 10, 1);
    }
    $acquiredMarker = (string) getenv('DZN_RACE_ACQUIRED_MARKER');
    if ($acquiredMarker !== '') {
        add_action('dzn_teacher_role_lock_acquired', static function ($name) use ($waitLock, $acquiredMarker): void {
            if ($waitLock !== '' && (string) $name !== $waitLock) return;
            file_put_contents($acquiredMarker, 'acquired');
        }, 10, 1);
    }
    $deliveryMailAttempts = 0;
    if ($action === 'deliver') {
        add_filter('dzn_teacher_invitation_email_transport_configured', static fn($configured) => true, 10, 1);
        $pauseMailMarker = (string) getenv('DZN_RACE_PAUSE_MAIL_MARKER');
        $pauseMailRelease = (string) getenv('DZN_RACE_PAUSE_MAIL_RELEASE');
        add_filter('pre_wp_mail', static function ($shortCircuit, $atts) use (&$deliveryMailAttempts, $pauseMailMarker, $pauseMailRelease): bool {
            $deliveryMailAttempts++;
            if ($pauseMailMarker !== '' && $pauseMailRelease !== '') {
                static $paused = false;
                if (!$paused) {
                    $paused = true;
                    file_put_contents($pauseMailMarker, 'paused');
                    $deadline = microtime(true) + 20.0;
                    while (!is_file($pauseMailRelease) && microtime(true) < $deadline) usleep(20000);
                }
            }
            return true;
        }, 10, 2);
    }
    if ($ready !== '') file_put_contents($ready, 'ready');
    if ($barrier !== '') {
        $deadline = microtime(true) + 20.0;
        while (!is_file($barrier) && microtime(true) < $deadline) usleep(20000);
    }
    try {
        $service = new \Delnavazan\Platform\Core\Application\PrincipalInvitationService();
        if ($action === 'begin_existing') {
            $id = $service->beginExistingClaim($secret, $userId, $command);
            echo json_encode(array('ok' => true, 'attempt_id' => $id));
        } elseif ($action === 'finalize') {
            $service->finalizeClaim($command, $userId, $attemptId > 0 ? $attemptId : null);
            echo json_encode(array('ok' => true));
        } elseif ($action === 'revoke') {
            $service->revoke($teacherId, 'runtime_race_revoke');
            echo json_encode(array('ok' => true));
        } elseif ($action === 'issue_email') {
            $service->issueForEmail($recipient, 900, $command !== '' ? $command : null);
            echo json_encode(array('ok' => true));
        } elseif ($action === 'deliver') {
            $method = new \ReflectionMethod(\Delnavazan\Platform\Core\Application\TeacherInvitationDeliveryWorker::class, 'deliver');
            $method->setAccessible(true);
            $outcome = $method->invoke(null, $generationId, $claimUrl);
            echo json_encode(array('ok' => true, 'outcome' => $outcome, 'mail_attempts' => $deliveryMailAttempts));
        } else {
            $service->issue($teacherId, $recipient, 900, $command);
            echo json_encode(array('ok' => true));
        }
    } catch (\Throwable $error) {
        echo json_encode(array('ok' => false, 'error' => $error->getMessage()));
    }
    exit(0);
}

$userId = (int) getenv('DZN_RACE_USER');
$locked = (string) getenv('DZN_RACE_LOCKED');
$release = (string) getenv('DZN_RACE_RELEASE');
if ($userId < 1 || $locked === '' || $release === '') {
    fwrite(STDERR, "Teacher role lock helper received incomplete context.\n");
    exit(1);
}
global $wpdb;
$name = 'dzn_teacher_role_u_' . $userId;
$acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $name, 5));
if ((string) $acquired !== '1') {
    echo json_encode(array('ok' => false, 'error' => 'lock_not_acquired'));
    exit(0);
}
file_put_contents($locked, 'locked');
$deadline = microtime(true) + 30.0;
while (!is_file($release) && microtime(true) < $deadline) usleep(20000);
$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
echo json_encode(array('ok' => true));
exit(0);
