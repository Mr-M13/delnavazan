<?php
/**
 * Child-process helper for the two-connection consent-worker stale-lease regression.
 *
 * Never a standalone test and never runs in production. The parent runtime starts it with
 * DZN_CONSENT_WORKER_RACE=authority and DZN_WP_ROOT pointing at the disposable WordPress install.
 * It claims the fixture job on its own database connection, waits for the parent to reclaim and
 * complete the expired lease as the new owner, then attempts the stale claimed attempt through the
 * worker's processClaimed path.
 */
if (getenv('DZN_CONSENT_WORKER_RACE') !== 'authority') {
    fwrite(STDERR, "Consent worker race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Consent worker race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Consent worker race helper is disposable-runtime only.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\ConsentLifecycleWorker;

$jobId = (int) getenv('DZN_CONSENT_JOB_ID');
$claimedFile = (string) getenv('DZN_CONSENT_CLAIMED_FILE');
$goFile = (string) getenv('DZN_CONSENT_GO_FILE');
$resultFile = (string) getenv('DZN_CONSENT_RESULT_FILE');
$errorFile = (string) getenv('DZN_CONSENT_ERROR_FILE');
if ($jobId < 1 || $claimedFile === '' || $goFile === '' || $resultFile === '' || $errorFile === '') {
    fwrite(STDERR, "Consent worker race helper received incomplete fixture context.\n");
    exit(1);
}

$worker = new ConsentLifecycleWorker();
$reflection = new ReflectionClass(ConsentLifecycleWorker::class);
$claim = $reflection->getMethod('claim');
$claim->setAccessible(true);
$process = $reflection->getMethod('processClaimed');
$process->setAccessible(true);
try {
    $claimed = $claim->invoke($worker);
    if (!is_array($claimed) || (int) $claimed['job']->id !== $jobId) {
        throw new RuntimeException('Consent worker race helper did not claim the fixture job.');
    }
    $payload = json_encode(array('job_id' => (int) $claimed['job']->id, 'token' => (string) $claimed['token']), JSON_THROW_ON_ERROR);
    if (file_put_contents($claimedFile, $payload) === false) {
        throw new RuntimeException('Consent worker race helper could not record its claim.');
    }
    $deadline = microtime(true) + 20.0;
    while (!is_file($goFile) && microtime(true) < $deadline) {
        usleep(20000);
    }
    if (!is_file($goFile)) {
        throw new RuntimeException('Consent worker race helper timed out waiting for the new owner.');
    }
    $outcome = $process->invoke($worker, $claimed['job'], $claimed['token']);
    file_put_contents($resultFile, json_encode(array('outcome' => (string) $outcome), JSON_THROW_ON_ERROR));
} catch (Throwable $error) {
    file_put_contents($errorFile, get_class($error) . ': ' . $error->getMessage());
    exit(1);
}
exit(0);
