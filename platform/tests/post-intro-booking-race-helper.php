<?php
/**
 * Child-process helper for the disposable post-intro booking closure race proofs.
 *
 * The parent runtime starts it with DZN_BOOKING_RACE=authority, DZN_WP_ROOT pointing at the
 * disposable WordPress install and one action:
 *   - activate: run one queued PostIntroActivationWorker job;
 *   - continue: run the Student portal PostIntroContinuationService::continue command;
 *   - admin_completion: record one administrative completion outcome.
 * It opens its own database connection through wp-load.php so it races the parent cancellation on
 * the shared connection-scoped booking lock.
 */
if (getenv('DZN_BOOKING_RACE') !== 'authority') {
    fwrite(STDERR, "Post-intro booking race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Post-intro booking race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Post-intro booking race helper is disposable-runtime only.\n");
    exit(1);
}
$action = (string) getenv('DZN_BOOKING_RACE_ACTION');
$started = (string) getenv('DZN_BOOKING_RACE_STARTED');
$wait = (string) getenv('DZN_BOOKING_RACE_WAIT');
$actor = max(1, (int) getenv('DZN_BOOKING_RACE_ACTOR'));
wp_set_current_user($actor);
if ($wait !== '') {
    $deadline = microtime(true) + 20.0;
    while (!is_file($wait) && microtime(true) < $deadline) usleep(10000);
    if (!is_file($wait)) throw new RuntimeException('booking_race_barrier_timeout');
}
if ($started !== '') file_put_contents($started, $action);
try {
    if ($action === 'activate') {
        $jobId = (int) getenv('DZN_BOOKING_RACE_JOB');
        if ($jobId < 1) throw new RuntimeException('post_intro_job_not_found');
        $result = \Delnavazan\Platform\Integrations\PostIntroActivationWorker::runJob($jobId);
        echo json_encode(array('ok' => true, 'result' => $result));
    } elseif ($action === 'activate_interrupt') {
        $jobId = (int) getenv('DZN_BOOKING_RACE_JOB');
        if ($jobId < 1) throw new RuntimeException('post_intro_job_not_found');
        $hook = trim((string) getenv('DZN_BOOKING_RACE_INTERRUPT_HOOK'));
        if (!in_array($hook, array(
            'dzn_post_intro_enrolment_activation_committed',
            'dzn_post_intro_capacity_handoff_committed',
            'dzn_post_intro_term_funding_bound',
        ), true)) throw new RuntimeException('booking_race_interrupt_hook_invalid');
        $hookMarker = (string) getenv('DZN_BOOKING_RACE_HOOK_MARKER');
        $release = (string) getenv('DZN_BOOKING_RACE_RELEASE');
        add_action($hook, static function () use ($hookMarker, $release): void {
            if ($hookMarker !== '') file_put_contents($hookMarker, 'reached');
            if ($release !== '') {
                $deadline = microtime(true) + 20.0;
                while (!is_file($release) && microtime(true) < $deadline) usleep(10000);
                if (!is_file($release)) exit(98);
            }
            // Abrupt worker death: exit skips finally so the request/DB connection closes,
            // releasing the MySQL GET_LOCK while the activation job stays running/leased.
            exit(99);
        }, 10, 4);
        $result = \Delnavazan\Platform\Integrations\PostIntroActivationWorker::runJob($jobId);
        echo json_encode(array('ok' => true, 'result' => $result));
    } elseif ($action === 'cancel') {
        $requestId = (int) getenv('DZN_BOOKING_RACE_REQUEST');
        if ($requestId < 1) throw new RuntimeException('intro_booking_not_found');
        $cancelKey = trim((string) getenv('DZN_BOOKING_RACE_CANCEL_KEY'));
        if ($cancelKey === '') throw new RuntimeException('intro_cancel_key_required');
        $reason = trim((string) getenv('DZN_BOOKING_RACE_CANCEL_REASON')) ?: 'operational_change';
        $result = (new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService())->cancel(
            $requestId,
            'admin',
            $reason,
            $cancelKey,
            (int) getenv('DZN_BOOKING_RACE_CONFIRMATION_ID'),
            (int) getenv('DZN_BOOKING_RACE_CONFIRMATION_VERSION')
        );
        echo json_encode(array('ok' => true, 'result' => $result));
    } elseif ($action === 'continue') {
        $uid = trim((string) getenv('DZN_BOOKING_RACE_PREPARATION'));
        $quote = trim((string) getenv('DZN_BOOKING_RACE_QUOTE'));
        if ($uid === '' || $quote === '') throw new RuntimeException('post_intro_invitation_not_found');
        $result = (new \Delnavazan\Platform\Core\Application\PostIntroContinuationService())
            ->continue($uid, true, 'full', $quote, false, null);
        echo json_encode(array('ok' => true, 'result' => $result));
    } elseif ($action === 'admin_completion') {
        $requestId = (int) getenv('DZN_BOOKING_RACE_REQUEST');
        if ($requestId < 1) throw new RuntimeException('intro_booking_not_found');
        $result = (new \Delnavazan\Platform\Core\Application\PostIntroPreparationService())
            ->recordAdministrativeCompletion($requestId, $actor, 'Race administrative completion');
        echo json_encode(array('ok' => true, 'result' => $result));
    } else {
        throw new RuntimeException('booking_race_action_invalid');
    }
} catch (Throwable $error) {
    echo json_encode(array('ok' => false, 'error' => trim($error->getMessage())));
}
exit(0);
