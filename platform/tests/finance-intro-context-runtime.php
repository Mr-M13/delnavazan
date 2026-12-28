<?php
/**
 * Disposable WordPress/MariaDB regression proof for a legacy introductory Lesson's Finance context.
 *
 * `FinanceFacts::context()` must hydrate a `legacy_phase1` introductory Lesson without a PHP error.
 * A historical typo (`$self::INTRO_MODEL`) raised "Class name must be a valid object or a string" for
 * every introductory Lesson, which made statement previews and drafts fail.
 *
 * Run with: DZN_FINANCE_INTRO_RUNTIME_TEST=authority wp eval-file ... --user=1
 */
if (getenv('DZN_FINANCE_INTRO_RUNTIME_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Finance introductory Lesson context runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\Finance\FinanceFacts;
use Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException;
use Delnavazan\Platform\Core\Application\Finance\LessonFinanceCaptureContext;
use Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService;
use Delnavazan\Platform\Core\Application\LessonService;
use Delnavazan\Platform\Core\Support\Identifier;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$now = gmdate('Y-m-d H:i:s');

function dzn_intro_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

// A minimal legacy introductory Lesson with one current schedule version.
$inserted = $wpdb->insert($p . 'lessons', array(
    'uid' => Identifier::uid(), 'reference_code' => null,
    'student_id' => 0, 'teacher_id' => 0, 'course_id' => 0,
    'enrolment_id' => null, 'term_id' => null,
    'lesson_type' => 'introductory', 'record_model' => 'legacy_phase1', 'status' => 'completed',
    'sequence_number' => null, 'current_schedule_version_id' => null,
    'replacement_for_lesson_id' => null,
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    'archived_at' => null, 'archived_by' => null,
));
dzn_intro_assert($inserted === 1, 'legacy introductory Lesson insert failed: ' . $wpdb->last_error);
$lessonId = (int) $wpdb->insert_id;
dzn_intro_assert($lessonId > 0, 'legacy introductory Lesson id required');

$start = gmdate('Y-m-d H:i:s', time() - 3600);
$end = gmdate('Y-m-d H:i:s', time() - 1800);
$schedule = $wpdb->insert($p . 'lesson_schedule_versions', array(
    'lesson_id' => $lessonId, 'version_number' => 1,
    'starts_at_utc' => $start, 'ends_at_utc' => $end,
    'schedule_timezone' => 'UTC',
    'local_wall_date' => substr($start, 0, 10), 'local_wall_time' => substr($start, 11),
    'reason' => 'synthetic_intro', 'changed_by' => 1, 'created_at' => $now, 'superseded_at' => null,
));
dzn_intro_assert($schedule === 1, 'legacy schedule version insert failed: ' . $wpdb->last_error);
$versionId = (int) $wpdb->insert_id;
$wpdb->update($p . 'lessons', array('current_schedule_version_id' => $versionId), array('id' => $lessonId));

try {
    // Regression: this must not raise "Class name must be a valid object or a string".
    $context = (new FinanceFacts())->context($lessonId);
    dzn_intro_assert((string) ($context['kind'] ?? '') === 'introductory', 'an introductory Lesson must hydrate as introductory');
    dzn_intro_assert(!empty($context['finalised']), 'a completed introductory Lesson must be finalised');
    dzn_intro_assert((string) ($context['occurrence_starts_at_utc'] ?? '') === $start, 'the occurrence start must come from the current schedule version');
    dzn_intro_assert((string) ($context['occurrence_ends_at_utc'] ?? '') === $end, 'the occurrence end must come from the current schedule version');
    dzn_intro_assert((int) ($context['duration_minutes'] ?? 0) === 30, 'a 30-minute occurrence must hydrate a 30-minute duration');
} finally {
    $wpdb->delete($p . 'lesson_schedule_versions', array('lesson_id' => $lessonId));
    $wpdb->delete($p . 'lessons', array('id' => $lessonId));
}

// A finalised legacy introductory Lesson must be capturable through the canonical orchestration
// seam even though it has only a legacy schedule version, and a new legacy completion must trigger
// that same seam automatically without coupling completion to Finance success.
wp_set_current_user(1);
$teacher = $wpdb->insert($p . 'teachers', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'status' => 'active',
    'display_name' => 'Synthetic Finance Intro Teacher',
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
));
dzn_intro_assert($teacher === 1, 'teacher fixture insert failed: ' . $wpdb->last_error);
$teacherId = (int) $wpdb->insert_id;
$course = $wpdb->insert($p . 'courses', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'instrument_id' => 0,
    'name_fa' => 'دوره آزمایشی', 'name_en' => 'Synthetic Intro Course', 'course_type' => 'introductory',
    'status' => 'active', 'default_duration_minutes' => 30, 'default_buffer_minutes' => 0,
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    'archived_at' => null, 'archived_by' => null,
));
dzn_intro_assert($course === 1, 'course fixture insert failed: ' . $wpdb->last_error);
$courseId = (int) $wpdb->insert_id;
$rate = $wpdb->insert($p . 'finance_teacher_rates', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'teacher_id' => $teacherId,
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'compensation_basis' => 'per_session',
    'amount_minor' => 4000, 'currency' => 'AUD',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 60), 'effective_until' => null,
    'status' => 'active', 'reason_code' => null, 'evidence_channel' => 'authenticated_platform',
    'evidence_reference_digest' => hash('sha256', 'finance-intro-context-runtime-rate'),
    'evidence_at' => $now, 'rate_version' => 1, 'active_slot' => 1,
    'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now,
));
dzn_intro_assert($rate === 1, 'rate fixture insert failed: ' . $wpdb->last_error);

$createLegacyIntro = static function (string $status, ?int $overrideTeacherId = null) use ($wpdb, $p, $teacherId, $courseId, $now): array {
    $start = gmdate('Y-m-d H:i:s', time() + 120);
    $end = gmdate('Y-m-d H:i:s', time() + 1920);
    $inserted = $wpdb->insert($p . 'lessons', array(
        'uid' => Identifier::uid(), 'reference_code' => null,
        'student_id' => 0, 'teacher_id' => $overrideTeacherId ?? $teacherId, 'course_id' => $courseId,
        'enrolment_id' => null, 'term_id' => null,
        'lesson_type' => 'introductory', 'record_model' => 'legacy_phase1', 'status' => $status,
        'sequence_number' => null, 'current_schedule_version_id' => null,
        'replacement_for_lesson_id' => null,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
        'completed_at' => $status === 'completed' ? $now : null,
        'archived_at' => null, 'archived_by' => null,
    ));
    dzn_intro_assert($inserted === 1, 'legacy capture Lesson insert failed: ' . $wpdb->last_error);
    $lessonId = (int) $wpdb->insert_id;
    $schedule = $wpdb->insert($p . 'lesson_schedule_versions', array(
        'lesson_id' => $lessonId, 'version_number' => 1,
        'starts_at_utc' => $start, 'ends_at_utc' => $end,
        'schedule_timezone' => 'UTC',
        'local_wall_date' => substr($start, 0, 10), 'local_wall_time' => substr($start, 11),
        'reason' => 'synthetic_intro_capture', 'changed_by' => 1, 'created_at' => $now, 'superseded_at' => null,
    ));
    dzn_intro_assert($schedule === 1, 'legacy capture schedule insert failed: ' . $wpdb->last_error);
    $versionId = (int) $wpdb->insert_id;
    $wpdb->update($p . 'lessons', array('current_schedule_version_id' => $versionId), array('id' => $lessonId));
    return array($lessonId, $versionId);
};
list($captureLessonId, $captureVersionId) = $createLegacyIntro('completed');
$first = (new LessonFinanceOrchestrationService())->retryCapture($captureLessonId);
dzn_intro_assert($first['state'] === 'captured' && (int) $first['snapshot_id'] > 0, 'legacy introductory retryCapture must capture the immutable snapshot: ' . json_encode($first));
$snapshot = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $captureLessonId));
dzn_intro_assert($snapshot !== null && (int) $snapshot->schedule_version_id === $captureVersionId && (string) $snapshot->lesson_kind === 'introductory', 'the legacy snapshot must bind to the current legacy schedule version');
$again = (new LessonFinanceOrchestrationService())->retryCapture($captureLessonId);
dzn_intro_assert((int) $again['snapshot_id'] === (int) $first['snapshot_id'], 'legacy retryCapture must be idempotent');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $captureLessonId)) === 1, 'legacy retryCapture must not duplicate snapshots');

list($autoLessonId, $autoVersionId) = $createLegacyIntro('scheduled');
(new LessonService())->completeScheduledIntroductory($autoLessonId, $autoVersionId);
dzn_intro_assert((string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$p}lessons WHERE id=%d", $autoLessonId)) === 'completed', 'legacy completion must still commit');
$autoSnapshot = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $autoLessonId));
dzn_intro_assert($autoSnapshot !== null && (int) $autoSnapshot->schedule_version_id === $autoVersionId, 'legacy completion must automatically capture the snapshot against the legacy schedule anchor');

// Proof boundaries: the legacy trigger accepts a durable completed legacy introductory Lesson;
// canonical triggers reject legacy Lessons and the legacy trigger rejects an unfinalised Lesson.
$proof = LessonFinanceCaptureContext::forCompletedLesson($captureLessonId, 'legacy_intro_completion');
dzn_intro_assert($proof->completionReason === 'legacy_intro_completed' && $proof->teacherId === $teacherId, 'the durable legacy completion proof must bind to the exact Lesson and Teacher');
$proofRefused = static function (callable $call, string $expected): void {
    try { $call(); }
    catch (FinanceRefusalException $error) { dzn_intro_assert($error->getMessage() === $expected, 'unexpected legacy proof refusal: ' . $error->getMessage()); return; }
    throw new RuntimeException('legacy proof should have refused with ' . $expected);
};
$proofRefused(static fn() => LessonFinanceCaptureContext::forCompletedLesson($captureLessonId, 'teacher_confirmation'), 'finance_parent_not_live');
$proofRefused(static fn() => LessonFinanceCaptureContext::forCompletedLesson(999999, 'legacy_intro_completion'), 'finance_parent_not_live');
list($scheduledProofId, $scheduledProofVersion) = $createLegacyIntro('scheduled');
$proofRefused(static fn() => LessonFinanceCaptureContext::forCompletedLesson($scheduledProofId, 'legacy_intro_completion'), 'snapshot_lesson_not_finalised');

// Non-Finance actor path: the proof captures the immutable snapshot but cannot evaluate payability;
// the admin retry converges payability without a duplicate snapshot/evaluation and reports the real
// disposition on replay.
add_filter('pre_wp_mail', static fn() => true);
$subscriberId = wp_insert_user(array(
    'user_login' => 'dzn-intro-proof-' . bin2hex(random_bytes(4)),
    'user_pass' => wp_generate_password(24, true, true),
    'user_email' => 'dzn-intro-proof-' . bin2hex(random_bytes(4)) . '@example.invalid',
    'role' => 'subscriber',
));
dzn_intro_assert(!is_wp_error($subscriberId) && (int) $subscriberId > 0, 'synthetic non-Finance reviewer actor creation failed');
list($proofLessonId, $proofVersionId) = $createLegacyIntro('completed');
wp_set_current_user((int) $subscriberId);
$nonFinanceCapture = (new LessonFinanceOrchestrationService())->captureAfterCompletion($proofLessonId, 'legacy_intro_completion');
dzn_intro_assert((int) ($nonFinanceCapture['snapshot_id'] ?? 0) > 0 && ($nonFinanceCapture['state'] ?? '') === 'finance_pending', 'a non-Finance actor must capture through the legacy proof and leave payability pending: ' . json_encode($nonFinanceCapture));
$nonFinanceSnapshotId = (int) $nonFinanceCapture['snapshot_id'];
$nonFinanceSnapshot = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $proofLessonId));
dzn_intro_assert($nonFinanceSnapshot !== null && (int) $nonFinanceSnapshot->schedule_version_id === $proofVersionId, 'the proof-path snapshot must bind to the legacy schedule anchor');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d AND applicable_slot=1", $proofLessonId)) === 0, 'a non-Finance actor must not evaluate payability');

wp_set_current_user(1);
$proofConverged = (new LessonFinanceOrchestrationService())->retryCapture($proofLessonId);
dzn_intro_assert($proofConverged['state'] === 'captured' && (int) $proofConverged['snapshot_id'] === $nonFinanceSnapshotId && $proofConverged['payability'] === 'non_payable', 'admin retry must converge payability on an existing proof-path snapshot: ' . json_encode($proofConverged));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $proofLessonId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d AND applicable_slot=1", $proofLessonId)) === 1, 'payability convergence must not duplicate the snapshot or evaluation');
$proofConvergedAgain = (new LessonFinanceOrchestrationService())->retryCapture($proofLessonId);
dzn_intro_assert($proofConvergedAgain['state'] === 'captured' && (int) $proofConvergedAgain['snapshot_id'] === $nonFinanceSnapshotId && $proofConvergedAgain['payability'] === 'non_payable', 'replaying an existing snapshot must report its recorded payability disposition: ' . json_encode($proofConvergedAgain));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $proofLessonId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d AND applicable_slot=1", $proofLessonId)) === 1, 'replayed convergence must not append rows');

// Failure -> fix -> retry -> repeat: a refused capture leaves durable debt; after the rate is
// recorded, retry succeeds and every later call converges without replaying the refused base key or
// reopening a snapshot-missing debt.
$noRateTeacher = $wpdb->insert($p . 'teachers', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'status' => 'active',
    'display_name' => 'Synthetic Finance Intro Teacher No Rate',
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
));
dzn_intro_assert($noRateTeacher === 1, 'no-rate teacher fixture insert failed: ' . $wpdb->last_error);
$noRateTeacherId = (int) $wpdb->insert_id;
list($retryLessonId, $retryVersionId) = $createLegacyIntro('completed', $noRateTeacherId);
$firstFailure = (new LessonFinanceOrchestrationService())->retryCapture($retryLessonId);
dzn_intro_assert(($firstFailure['state'] ?? '') === 'finance_pending' && (int) ($firstFailure['snapshot_id'] ?? 0) === 0, 'a missing rate must leave capture pending without a snapshot: ' . json_encode($firstFailure));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $retryLessonId)) === 0, 'a refused capture must not insert a snapshot');
$openDebt = static function (int $lessonId) use ($wpdb, $p): int {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code='snapshot_missing_for_lesson' AND state='open' AND lesson_id=%d", $lessonId));
};
dzn_intro_assert($openDebt($retryLessonId) === 1, 'a refused capture must leave one durable snapshot-missing debt');
$noRate = $wpdb->insert($p . 'finance_teacher_rates', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'teacher_id' => $noRateTeacherId,
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'compensation_basis' => 'per_session',
    'amount_minor' => 4000, 'currency' => 'AUD',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 60), 'effective_until' => null,
    'status' => 'active', 'reason_code' => null, 'evidence_channel' => 'authenticated_platform',
    'evidence_reference_digest' => hash('sha256', 'finance-intro-context-runtime-rate-retry'),
    'evidence_at' => $now, 'rate_version' => 1, 'active_slot' => 1,
    'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now,
));
dzn_intro_assert($noRate === 1, 'retry rate fixture insert failed: ' . $wpdb->last_error);
$retryRecovered = (new LessonFinanceOrchestrationService())->retryCapture($retryLessonId);
dzn_intro_assert($retryRecovered['state'] === 'captured' && (int) $retryRecovered['snapshot_id'] > 0 && $retryRecovered['payability'] === 'non_payable', 'retry after fixing the rate must capture the snapshot and payability: ' . json_encode($retryRecovered));
$retrySnapshot = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $retryLessonId));
dzn_intro_assert($retrySnapshot !== null && (int) $retrySnapshot->schedule_version_id === $retryVersionId, 'the recovered snapshot must bind to the legacy schedule anchor');
dzn_intro_assert($openDebt($retryLessonId) === 0, 'successful retry must resolve the open snapshot-missing debt');
$retryRepeated = (new LessonFinanceOrchestrationService())->retryCapture($retryLessonId);
dzn_intro_assert($retryRepeated['state'] === 'captured' && (int) $retryRepeated['snapshot_id'] === (int) $retryRecovered['snapshot_id'] && $retryRepeated['payability'] === 'non_payable', 'post-recovery retry must converge on the existing snapshot without replaying the refused base key: ' . json_encode($retryRepeated));
dzn_intro_assert($openDebt($retryLessonId) === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $retryLessonId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d AND applicable_slot=1", $retryLessonId)) === 1, 'repeated convergence must not duplicate rows or reopen debt');

echo "finance-intro-context-runtime: OK\n";
