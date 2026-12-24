<?php
/**
 * Child-process helper for the two-connection consent-worker connection-drop fault regression.
 *
 * Never a standalone test and never runs in production. The parent runtime starts it with
 * DZN_CONSENT_WORKER_FAULT=authority and DZN_WP_ROOT pointing at the disposable WordPress install.
 * It runs one public worker pass on its own database connection while the parent blocks the
 * dataset-item write, then kills the worker connection after lease verification.
 */
if (getenv('DZN_CONSENT_WORKER_FAULT') !== 'authority') {
    fwrite(STDERR, "Consent worker fault helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Consent worker fault helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Consent worker fault helper is disposable-runtime only.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\ConsentLifecycleWorker;

$jobId = (int) getenv('DZN_CONSENT_JOB_ID');
$startedFile = (string) getenv('DZN_CONSENT_STARTED_FILE');
$resultFile = (string) getenv('DZN_CONSENT_RESULT_FILE');
$errorFile = (string) getenv('DZN_CONSENT_ERROR_FILE');
if ($jobId < 1 || $startedFile === '' || $resultFile === '' || $errorFile === '') {
    fwrite(STDERR, "Consent worker fault helper received incomplete fixture context.\n");
    exit(1);
}

file_put_contents($startedFile, 'started');
try {
    $outcome = (new ConsentLifecycleWorker())->run(1);
    file_put_contents($resultFile, json_encode(array('outcome' => $outcome), JSON_THROW_ON_ERROR));
} catch (Throwable $error) {
    file_put_contents($errorFile, get_class($error) . ': ' . $error->getMessage());
    exit(1);
}
exit(0);
