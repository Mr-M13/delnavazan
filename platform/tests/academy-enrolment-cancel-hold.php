<?php
/**
 * Child-process helper for the Academy enrolment two-connection cancellation-first regression.
 *
 * This file is never a standalone test and never runs in production. The parent runtime starts it
 * with DZN_ACADEMY_CANCEL_HOLD=authority and DZN_WP_ROOT pointing at the disposable WordPress
 * install. It opens its own database connection through wp-load.php, holds the canonical
 * cancellation locks, and commits after the parent has started a competing staff confirmation.
 */
if (getenv('DZN_ACADEMY_CANCEL_HOLD') !== 'authority') {
    fwrite(STDERR, "Academy cancellation-hold helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if ($root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Academy cancellation-hold helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Academy cancellation-hold helper is disposable-runtime only.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\CanonicalLessonAuthorityService;
use Delnavazan\Platform\Core\Application\CanonicalLessonScheduleService;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonScheduleRepository;

$lessonId = (int) getenv('DZN_CHILD_LESSON');
$versionId = (int) getenv('DZN_CHILD_VERSION');
$lockedFile = (string) getenv('DZN_CHILD_LOCKED');
$startedFile = (string) getenv('DZN_CHILD_STARTED');
$errorFile = (string) getenv('DZN_CHILD_ERROR');
$key = (string) getenv('DZN_CHILD_KEY');
$reference = (string) getenv('DZN_CHILD_REFERENCE');
if ($lessonId < 1 || $versionId < 1 || $lockedFile === '' || $startedFile === '' || $errorFile === '' || $key === '' || $reference === '') {
    fwrite(STDERR, "Academy cancellation-hold helper received incomplete fixture context.\n");
    exit(1);
}

wp_set_current_user(1);
$repository = new CanonicalLessonScheduleRepository();
$repository->begin();
try {
    (new CanonicalLessonScheduleService())->releaseWithinTransaction($lessonId, array(
        'expected_schedule_version_id' => $versionId,
        'reason_code' => 'class_cancelled',
        'evidence_channel' => 'staff_record',
        'evidence_reference' => $reference,
        'evidence_at' => gmdate('Y-m-d H:i:s'),
    ), $key . ':release');
    (new CanonicalLessonAuthorityService())->cancelWithinTransaction($lessonId, 'authorised', array(
        'reason_code' => 'teacher_cancelled',
        'evidence_channel' => 'staff_record',
        'evidence_reference' => $reference,
        'evidence_at' => gmdate('Y-m-d H:i:s'),
    ), $key);

    // The locks are held and the cancellation writes are in the open transaction. The parent now
    // starts the competing staff confirmation; hold the locks long enough for it to block.
    file_put_contents($lockedFile, 'locked');
    $deadline = microtime(true) + 15.0;
    while (!is_file($startedFile) && microtime(true) < $deadline) usleep(20000);
    usleep(3000000);
    $repository->commit();
} catch (\Throwable $error) {
    $repository->rollback();
    file_put_contents($errorFile, get_class($error) . ': ' . $error->getMessage());
    exit(1);
}
exit(0);
