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
use Delnavazan\Platform\Core\Application\Finance\FinanceReconciliationService;
use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;
use Delnavazan\Platform\Core\Application\Finance\LessonFinanceCaptureContext;
use Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService;
use Delnavazan\Platform\Core\Application\Finance\LessonPayabilityService;
use Delnavazan\Platform\Core\Application\LessonService;
use Delnavazan\Platform\Core\Application\PostIntroPreparationService;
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


// CM-20261228-02: existing-snapshot convergence must preserve an authorised payability override
// recorded under a different command key and never append a derived evaluation over it.
wp_set_current_user(1);
$payability = new LessonPayabilityService();
$overrideKey = 'dzn-runtime-override-' . $captureLessonId . '-' . bin2hex(random_bytes(4));
$override = $payability->override($captureLessonId, 'pending', 'operator_decision', array(
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-override-' . $captureLessonId, 'evidence_at' => $now,
), $overrideKey);
dzn_intro_assert((int) ($override['override_id'] ?? 0) > 0 && ($override['disposition'] ?? '') === 'pending', 'a pre-existing payability override must be recorded under its own command key');
$overrideId = (int) $override['override_id'];
$evaluationsBeforeOverrideRecovery = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $captureLessonId));
$effectiveBeforeOverrideRecovery = $payability->effective($captureLessonId);
dzn_intro_assert($effectiveBeforeOverrideRecovery !== null && (int) $effectiveBeforeOverrideRecovery['override_id'] === $overrideId, 'the authorised override must be the effective payability before recovery');
$withOverrideRecovery = (new LessonFinanceOrchestrationService())->retryCapture($captureLessonId);
dzn_intro_assert(($withOverrideRecovery['state'] ?? '') === 'captured' && ($withOverrideRecovery['payability'] ?? '') === 'pending', 'existing-snapshot recovery must report the preserved override disposition: ' . json_encode($withOverrideRecovery));
$effectiveAfterOverrideRecovery = $payability->effective($captureLessonId);
dzn_intro_assert($effectiveAfterOverrideRecovery !== null && (int) $effectiveAfterOverrideRecovery['override_id'] === $overrideId && ($effectiveAfterOverrideRecovery['disposition'] ?? '') === 'pending', 'existing-snapshot recovery must not supersede or invalidate the authorised override');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $captureLessonId)) === $evaluationsBeforeOverrideRecovery, 'existing-snapshot recovery over an effective override must append no derived evaluation');
$recoveryCli = new \Delnavazan\Platform\Admin\Cli\FinanceRecoveryCommand();
$recoveryCli->backfill_snapshot(array((string) $captureLessonId), array('confirm' => 'BACKFILL_FINANCE_SNAPSHOT'));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $captureLessonId)) === $evaluationsBeforeOverrideRecovery && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_overrides WHERE lesson_id=%d", $captureLessonId)) === 1, 'CLI backfill confirm on an existing snapshot with an effective override must be a no-op');
$effectiveAfterCli = $payability->effective($captureLessonId);
dzn_intro_assert($effectiveAfterCli !== null && (int) $effectiveAfterCli['override_id'] === $overrideId, 'CLI existing-snapshot confirm must preserve the effective override');

// CM-20261228-03: an existing-snapshot convergence refusal must not record false snapshot debt,
// and after the live facts are repaired the next retry must converge on a fresh generation key.
$convTeacher = $wpdb->insert($p . 'teachers', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'status' => 'active',
    'display_name' => 'Synthetic Finance Intro Convergence Teacher',
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
));
dzn_intro_assert($convTeacher === 1, 'convergence teacher fixture insert failed: ' . $wpdb->last_error);
$convTeacherId = (int) $wpdb->insert_id;
$convRate = $wpdb->insert($p . 'finance_teacher_rates', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'teacher_id' => $convTeacherId,
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'compensation_basis' => 'per_session',
    'amount_minor' => 4000, 'currency' => 'AUD',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 60), 'effective_until' => null,
    'status' => 'active', 'reason_code' => null, 'evidence_channel' => 'authenticated_platform',
    'evidence_reference_digest' => hash('sha256', 'finance-intro-runtime-convergence-rate'),
    'evidence_at' => $now, 'rate_version' => 1, 'active_slot' => 1,
    'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now,
));
dzn_intro_assert($convRate === 1, 'convergence rate fixture insert failed: ' . $wpdb->last_error);
$convRateId = (int) $wpdb->insert_id;
list($convLessonId, $convVersionId) = $createLegacyIntro('completed', $convTeacherId);
$convFirst = (new LessonFinanceOrchestrationService())->retryCapture($convLessonId);
dzn_intro_assert($convFirst['state'] === 'captured' && (int) ($convFirst['snapshot_id'] ?? 0) > 0, 'convergence fixture capture failed: ' . json_encode($convFirst));
$convSnapshotId = (int) $convFirst['snapshot_id'];
dzn_intro_assert($openDebt($convLessonId) === 0, 'a clean capture must not leave snapshot-missing debt');
$convEvalBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $convLessonId));
$refusedCaptureBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d AND operation='capture' AND result_state='refused'", $convLessonId));
dzn_intro_assert($wpdb->update($p . 'finance_teacher_rates', array('amount_minor' => 5000), array('id' => $convRateId)) === 1, 'convergence fact-change fixture update failed');
$convRefused = (new LessonFinanceOrchestrationService())->retryCapture($convLessonId);
dzn_intro_assert(($convRefused['state'] ?? '') === 'finance_pending' && (int) ($convRefused['snapshot_id'] ?? 0) === $convSnapshotId && ($convRefused['reason'] ?? '') === 'command_replay_conflict', 'an existing-snapshot convergence refusal must report pending with the truthful snapshot id and reason: ' . json_encode($convRefused));
dzn_intro_assert($openDebt($convLessonId) === 0, 'an existing-snapshot convergence refusal must not record false snapshot_missing_for_lesson debt');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $convLessonId)) === 1, 'a convergence refusal must keep exactly one snapshot');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d AND operation='capture' AND result_state='refused'", $convLessonId)) === $refusedCaptureBefore + 1, 'a convergence refusal must be recorded as refusal evidence under its own generation key');
dzn_intro_assert($wpdb->update($p . 'finance_teacher_rates', array('amount_minor' => 4000), array('id' => $convRateId)) === 1, 'convergence fact-repair fixture update failed');
$convRepaired = (new LessonFinanceOrchestrationService())->retryCapture($convLessonId);
dzn_intro_assert(($convRepaired['state'] ?? '') === 'captured' && (int) ($convRepaired['snapshot_id'] ?? 0) === $convSnapshotId && ($convRepaired['payability'] ?? '') === 'non_payable', 'after repairing the facts a previously refused existing snapshot must converge instead of replaying the refusal: ' . json_encode($convRepaired));
$convRepairedAgain = (new LessonFinanceOrchestrationService())->retryCapture($convLessonId);
dzn_intro_assert(($convRepairedAgain['state'] ?? '') === 'captured' && (int) ($convRepairedAgain['snapshot_id'] ?? 0) === $convSnapshotId && $openDebt($convLessonId) === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $convLessonId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $convLessonId)) === $convEvalBefore, 'repaired convergence replay must be idempotent without duplicates or false debt');

// CM-20261228-01: an eligible introductory outcome correction must distinguish uncompensated
// automatic Finance evidence from genuine downstream commitments, preserving Finance history.
$makeBookingCorrectionCase = static function (string $label, int $caseTeacherId) use ($wpdb, $p, $now, $courseId): array {
    $requestUid = Identifier::uid();
    $requestInserted = $wpdb->insert($p . 'booking_requests', array(
        'uid' => $requestUid, 'reference_code' => null, 'student_id' => 0,
        'requested_instrument_id' => 0, 'selected_intro_course_id' => $courseId,
        'lifecycle_status' => 'closed', 'resolution_state' => 'teacher_confirmed',
        'retention_due_at' => gmdate('Y-m-d H:i:s', time() + 30 * 86400), 'version' => 1,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_intro_assert($requestInserted === 1, $label . ' booking request fixture insert failed: ' . $wpdb->last_error);
    $requestId = (int) $wpdb->insert_id;
    $deliveryInserted = $wpdb->insert($p . 'booking_request_teacher_deliveries', array(
        'uid' => Identifier::uid(), 'booking_request_id' => $requestId, 'requested_time_id' => 0,
        'teacher_id' => $caseTeacherId, 'state' => 'confirmed', 'match_strength' => 'possible',
        'created_at' => $now, 'updated_at' => $now, 'responded_at' => $now,
    ));
    dzn_intro_assert($deliveryInserted === 1, $label . ' delivery fixture insert failed: ' . $wpdb->last_error);
    $deliveryId = (int) $wpdb->insert_id;
    $start = gmdate('Y-m-d H:i:s', time() + 1800);
    $end = gmdate('Y-m-d H:i:s', time() + 3600);
    $confirmationUid = Identifier::uid();
    $confirmationInserted = $wpdb->insert($p . 'booking_request_confirmations', array(
        'uid' => $confirmationUid, 'delivery_id' => $deliveryId, 'booking_request_id' => $requestId,
        'requested_time_id' => 0, 'teacher_id' => $caseTeacherId, 'connection_id' => 0,
        'state' => 'confirmed', 'version' => 1, 'starts_at_utc' => $start, 'ends_at_utc' => $end,
        'schedule_timezone' => 'UTC', 'local_wall_date' => substr($start, 0, 10), 'local_wall_time' => substr($start, 11),
        'provider_code' => 'google_calendar', 'provider_event_digest' => null, 'failure_reason_code' => null,
        'attempt_count' => 0, 'next_attempt_at' => null, 'confirmed_at' => $now,
        'created_at' => $now, 'created_by' => 1, 'updated_at' => $now, 'updated_by' => 1,
    ));
    dzn_intro_assert($confirmationInserted === 1, $label . ' confirmation fixture insert failed: ' . $wpdb->last_error);
    $confirmationId = (int) $wpdb->insert_id;
    $lessonInserted = $wpdb->insert($p . 'lessons', array(
        'uid' => Identifier::uid(), 'reference_code' => null,
        'student_id' => 0, 'teacher_id' => $caseTeacherId, 'course_id' => $courseId,
        'enrolment_id' => null, 'term_id' => null,
        'lesson_type' => 'introductory', 'record_model' => 'legacy_phase1', 'status' => 'scheduled',
        'booking_request_id' => $requestId, 'sequence_number' => null, 'current_schedule_version_id' => null,
        'replacement_for_lesson_id' => null, 'created_at' => $now, 'updated_at' => $now,
        'created_by' => 1, 'updated_by' => 1, 'completed_at' => null, 'archived_at' => null, 'archived_by' => null,
    ));
    dzn_intro_assert($lessonInserted === 1, $label . ' lesson fixture insert failed: ' . $wpdb->last_error);
    $lessonId = (int) $wpdb->insert_id;
    $scheduleInserted = $wpdb->insert($p . 'lesson_schedule_versions', array(
        'lesson_id' => $lessonId, 'version_number' => 1, 'starts_at_utc' => $start, 'ends_at_utc' => $end,
        'schedule_timezone' => 'UTC', 'local_wall_date' => substr($start, 0, 10), 'local_wall_time' => substr($start, 11),
        'reason' => 'synthetic_intro_correction', 'changed_by' => 1, 'created_at' => $now, 'superseded_at' => null,
    ));
    dzn_intro_assert($scheduleInserted === 1, $label . ' schedule fixture insert failed: ' . $wpdb->last_error);
    $versionId = (int) $wpdb->insert_id;
    $wpdb->update($p . 'lessons', array('current_schedule_version_id' => $versionId), array('id' => $lessonId));
    $outcomeInserted = $wpdb->insert($p . 'booking_request_intro_outcomes', array(
        'uid' => Identifier::uid(), 'booking_request_id' => $requestId, 'confirmation_id' => $confirmationId,
        'teacher_id' => $caseTeacherId, 'student_id' => 0, 'outcome' => 'delivered',
        'note' => 'Synthetic delivered outcome', 'occurred_at' => $now, 'source' => 'teacher_confirmation',
        'recorded_by' => 1, 'recorded_at' => $now, 'created_at' => $now,
    ));
    dzn_intro_assert($outcomeInserted === 1, $label . ' outcome fixture insert failed: ' . $wpdb->last_error);
    $outcomeId = (int) $wpdb->insert_id;
    $prepInserted = $wpdb->insert($p . 'post_intro_preparations', array(
        'uid' => Identifier::uid(), 'booking_request_id' => $requestId, 'outcome_id' => $outcomeId,
        'student_id' => 0, 'teacher_id' => $caseTeacherId, 'intro_lesson_id' => $lessonId,
        'state' => 'preparing', 'created_at' => $now, 'updated_at' => $now,
    ));
    dzn_intro_assert($prepInserted === 1, $label . ' preparation fixture insert failed: ' . $wpdb->last_error);
    return array('request' => $requestId, 'lesson' => $lessonId, 'version' => $versionId, 'prep' => (int) $wpdb->insert_id);
};

wp_set_current_user(1);
// (a) Successful automatic capture followed by an eligible correction: the immutable snapshot and
// non-payable evaluation remain as history (audited), while the Lesson is withdrawn and archived.
$successfulCaptureCase = $makeBookingCorrectionCase('capture-success', $teacherId);
(new LessonService())->completeIntroductory($successfulCaptureCase['lesson'], $successfulCaptureCase['version']);
$successfulSnapshot = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $successfulCaptureCase['lesson']));
dzn_intro_assert($successfulSnapshot !== null, 'successful automatic capture fixture must create the immutable snapshot');
$successfulCorrection = (new PostIntroPreparationService())->correctOutcome($successfulCaptureCase['request'], 1, 'student_no_show', 'Synthetic CM-01 correction after capture');
dzn_intro_assert(($successfulCorrection['outcome'] ?? '') === 'student_no_show' && ($successfulCorrection['state'] ?? '') === 'exception', 'an eligible intro correction with only uncompensated Finance capture evidence must succeed: ' . json_encode($successfulCorrection));
$correctedLesson = $wpdb->get_row($wpdb->prepare("SELECT status,archived_at FROM {$p}lessons WHERE id=%d", $successfulCaptureCase['lesson']));
dzn_intro_assert($correctedLesson !== null && (string) $correctedLesson->status === 'cancelled' && $correctedLesson->archived_at !== null, 'the withdrawn intro Lesson must remain as cancelled/archived evidence');
$correctedPrep = $wpdb->get_row($wpdb->prepare("SELECT state,intro_lesson_id FROM {$p}post_intro_preparations WHERE id=%d", $successfulCaptureCase['prep']));
dzn_intro_assert($correctedPrep !== null && (string) $correctedPrep->state === 'exception' && (int) ($correctedPrep->intro_lesson_id ?? 0) === 0, 'the corrected preparation must clear intro_lesson_id and not start continuation');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $successfulCaptureCase['lesson'])) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d AND applicable_slot=1 AND disposition='non_payable'", $successfulCaptureCase['lesson'])) === 1, 'the immutable snapshot and non-payable evaluation must be preserved as historical Finance evidence');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_lesson_snapshots' AND aggregate_id=%d AND event_type='intro_outcome_correction'", (int) $successfulSnapshot->id)) === 1, 'the preserved snapshot must carry one audited intro_outcome_correction event');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_outcome_corrected'", $successfulCaptureCase['request'])) === 1, 'the intro correction audit trail must still be recorded');

// (b) Refused capture (no rate) followed by an eligible correction: the exact-Lesson capture debt
// is resolved through the audited Finance guard rather than blocking the correction.
$noRateCorrectionTeacher = $wpdb->insert($p . 'teachers', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'status' => 'active',
    'display_name' => 'Synthetic Finance Intro Correction No Rate',
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
));
dzn_intro_assert($noRateCorrectionTeacher === 1, 'correction no-rate teacher insert failed: ' . $wpdb->last_error);
$noRateCorrectionTeacherId = (int) $wpdb->insert_id;
$refusedCaptureCase = $makeBookingCorrectionCase('capture-refused', $noRateCorrectionTeacherId);
(new LessonService())->completeIntroductory($refusedCaptureCase['lesson'], $refusedCaptureCase['version']);
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $refusedCaptureCase['lesson'])) === 0, 'refused capture fixture must not have a snapshot');
$refusedDebt = $wpdb->get_row($wpdb->prepare("SELECT id,state FROM {$p}finance_exceptions WHERE reason_code='snapshot_missing_for_lesson' AND lesson_id=%d AND state='open'", $refusedCaptureCase['lesson']));
dzn_intro_assert($refusedDebt !== null, 'refused capture fixture must record exact-Lesson snapshot debt');
$refusedRateRefusal = $wpdb->get_row($wpdb->prepare("SELECT id,state FROM {$p}finance_exceptions WHERE reason_code='rate_missing_for_lesson' AND lesson_id=%d AND state='open'", $refusedCaptureCase['lesson']));
dzn_intro_assert($refusedRateRefusal !== null, 'refused capture fixture must also record its rate-missing refusal evidence');
$refusedCorrection = (new PostIntroPreparationService())->correctOutcome($refusedCaptureCase['request'], 1, 'teacher_cancelled', 'Synthetic CM-01 correction after refused capture');
dzn_intro_assert(($refusedCorrection['outcome'] ?? '') === 'teacher_cancelled', 'an eligible intro correction after refused capture must succeed');
foreach (array($refusedDebt, $refusedRateRefusal) as $refusedEvidenceRow) {
    $closedDebt = $wpdb->get_row($wpdb->prepare("SELECT state,resolved_by,resolution_note FROM {$p}finance_exceptions WHERE id=%d", (int) $refusedEvidenceRow->id));
    dzn_intro_assert($closedDebt !== null && (string) $closedDebt->state === 'resolved' && (int) $closedDebt->resolved_by === 1 && str_contains((string) $closedDebt->resolution_note, 'Intro outcome correction: withdrawn Lesson #' . $refusedCaptureCase['lesson']), 'the exact-Lesson capture evidence must be resolved with documented correction evidence');
    dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='intro_outcome_correction'", (int) $refusedEvidenceRow->id)) === 1, 'resolving the capture evidence must be audited');
}

// (c) A genuine payability override is a Finance boundary: the same correction must be refused and
// rolled back without closing the override or mutating the Lesson/outcome.
$overrideCase = $makeBookingCorrectionCase('commitment-override', $teacherId);
(new LessonService())->completeIntroductory($overrideCase['lesson'], $overrideCase['version']);
$commitmentOverride = (new LessonPayabilityService())->override($overrideCase['lesson'], 'pending', 'operator_decision', array(
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-cm01-override-' . $overrideCase['lesson'], 'evidence_at' => $now,
), 'dzn-runtime-cm01-override-' . $overrideCase['lesson'] . '-' . bin2hex(random_bytes(4)));
dzn_intro_assert((int) ($commitmentOverride['override_id'] ?? 0) > 0, 'commitment override fixture must be recorded');
$outsideScope = null;
try {
    (new PostIntroPreparationService())->correctOutcome($overrideCase['request'], 1, 'student_no_show', 'Synthetic CM-01 correction over override');
} catch (\InvalidArgumentException $error) {
    $outsideScope = $error;
}
dzn_intro_assert($outsideScope !== null && $outsideScope->getMessage() === 'intro_correction_outside_scope', 'an intro correction over an authorised Finance override must be refused outside scope');
$overrideOutcome = $wpdb->get_row($wpdb->prepare("SELECT outcome FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", $overrideCase['request']));
$overrideLesson = $wpdb->get_row($wpdb->prepare("SELECT status,archived_at FROM {$p}lessons WHERE id=%d", $overrideCase['lesson']));
dzn_intro_assert($overrideOutcome !== null && (string) $overrideOutcome->outcome === 'delivered' && $overrideLesson !== null && (string) $overrideLesson->status === 'completed' && $overrideLesson->archived_at === null, 'a refused correction over a Finance commitment must roll back the outcome and Lesson withdrawal');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_overrides WHERE lesson_id=%d", $overrideCase['lesson'])) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_outcome_corrected'", $overrideCase['request'])) === 0, 'a refused correction must preserve the override and record no correction audit');

// CM-20261228-05: resolving a legacy lessonless snapshot exception requires a completed statement
// batch run plus a fresh per-Teacher/per-period preview with zero missing/pending Finance facts.
$reconPolicyUpdated = $wpdb->query("UPDATE {$p}finance_policies SET effective_from='2020-01-01 00:00:00' WHERE policy_key='INTRO_PAYABILITY_POLICY' AND policy_version=1");
dzn_intro_assert($reconPolicyUpdated === 1, 'historical policy coverage fixture update failed: ' . $wpdb->last_error);
$reconTeacher = $wpdb->insert($p . 'teachers', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'status' => 'active',
    'display_name' => 'Synthetic Finance Lessonless Evidence Teacher',
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
));
dzn_intro_assert($reconTeacher === 1, 'lessonless evidence teacher fixture insert failed: ' . $wpdb->last_error);
$reconTeacherId = (int) $wpdb->insert_id;
$reconRate = $wpdb->insert($p . 'finance_teacher_rates', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'teacher_id' => $reconTeacherId,
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'compensation_basis' => 'per_session',
    'amount_minor' => 4000, 'currency' => 'AUD',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 3 * 86400), 'effective_until' => null,
    'status' => 'active', 'reason_code' => null, 'evidence_channel' => 'authenticated_platform',
    'evidence_reference_digest' => hash('sha256', 'finance-intro-runtime-lessonless-rate'),
    'evidence_at' => $now, 'rate_version' => 1, 'active_slot' => 1,
    'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now,
));
dzn_intro_assert($reconRate === 1, 'lessonless evidence rate fixture insert failed: ' . $wpdb->last_error);
$historicalStart = gmdate('Y-m-d H:i:s', time() - 86400);
$historicalEnd = gmdate('Y-m-d H:i:s', time() - 86400 + 1800);
$createHistoricalLegacyIntro = static function (int $caseTeacherId, string $start, string $end) use ($wpdb, $p, $now, $courseId): int {
    $inserted = $wpdb->insert($p . 'lessons', array(
        'uid' => Identifier::uid(), 'reference_code' => null,
        'student_id' => 0, 'teacher_id' => $caseTeacherId, 'course_id' => $courseId,
        'enrolment_id' => null, 'term_id' => null,
        'lesson_type' => 'introductory', 'record_model' => 'legacy_phase1', 'status' => 'completed',
        'sequence_number' => null, 'current_schedule_version_id' => null,
        'replacement_for_lesson_id' => null,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
        'completed_at' => $end, 'archived_at' => null, 'archived_by' => null,
    ));
    dzn_intro_assert($inserted === 1, 'historical legacy intro lesson insert failed: ' . $wpdb->last_error);
    $lessonId = (int) $wpdb->insert_id;
    $scheduleInserted = $wpdb->insert($p . 'lesson_schedule_versions', array(
        'lesson_id' => $lessonId, 'version_number' => 1,
        'starts_at_utc' => $start, 'ends_at_utc' => $end,
        'schedule_timezone' => 'UTC', 'local_wall_date' => substr($start, 0, 10), 'local_wall_time' => substr($start, 11),
        'reason' => 'synthetic_historical_intro_evidence', 'changed_by' => 1, 'created_at' => $now, 'superseded_at' => null,
    ));
    dzn_intro_assert($scheduleInserted === 1, 'historical legacy intro schedule insert failed: ' . $wpdb->last_error);
    $versionId = (int) $wpdb->insert_id;
    $wpdb->update($p . 'lessons', array('current_schedule_version_id' => $versionId), array('id' => $lessonId));
    return $lessonId;
};
$reconLessonId = $createHistoricalLegacyIntro($reconTeacherId, $historicalStart, $historicalEnd);
$reconCapture = (new LessonFinanceOrchestrationService())->retryCapture($reconLessonId);
dzn_intro_assert($reconCapture['state'] === 'captured' && (int) ($reconCapture['snapshot_id'] ?? 0) > 0, 'lessonless evidence clean historical Lesson capture failed: ' . json_encode($reconCapture));
$reconSnapshot = $wpdb->get_row($wpdb->prepare("SELECT schedule_version_id,snapshot_instant_utc FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $reconLessonId));
dzn_intro_assert($reconSnapshot !== null && (string) $reconSnapshot->snapshot_instant_utc === $historicalStart, 'the historical snapshot must bind to its exact occurrence instant');
$periodStart = gmdate('Y-m-d H:i:s', strtotime($historicalStart . ' UTC') - 3600);
$periodEnd = gmdate('Y-m-d H:i:s', strtotime($historicalStart . ' UTC') + 3600);
$batchRunInserted = $wpdb->insert($p . 'finance_statement_batch_runs', array(
    'uid' => Identifier::uid(), 'run_key' => 'runtime-lessonless-evidence-' . bin2hex(random_bytes(6)),
    'period_month' => '1405-09', 'mode' => 'manual_drafts', 'state' => 'completed',
    'attempt_count' => 1, 'last_error_code' => null,
    'result_json' => json_encode(array('period_start' => $periodStart, 'period_end' => $periodEnd, 'calendar' => 'persian', 'timezone' => 'UTC', 'summary' => array('teachers' => 1, 'drafted' => 0, 'issued' => 0, 'skipped' => 0, 'failed' => 1), 'teachers' => array(array('teacher_id' => $reconTeacherId, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)))),
    'started_at' => $now, 'completed_at' => $now, 'lease_expires_at' => null, 'run_version' => 1,
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
));
dzn_intro_assert($batchRunInserted === 1, 'lessonless evidence batch run fixture insert failed: ' . $wpdb->last_error);
$batchRunId = (int) $wpdb->insert_id;
$lessonlessExceptionId = FinanceSupport::exception('snapshot_missing_for_lesson', 'Synthetic legacy lessonless evidence exception', array('teacher_id' => $reconTeacherId), 1, $now, 'runtime-lessonless-evidence');
$reconciliation = new FinanceReconciliationService();
$missingEvidence = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Missing evidence'), 'runtime-lessonless-missing-evidence-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $missingEvidence = $error;
}
dzn_intro_assert($missingEvidence !== null && $missingEvidence->getMessage() === 'finance_reconciliation_evidence_required', 'resolving a lessonless snapshot exception without completed batch-run evidence must be refused');
$invalidEvidence = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Invalid evidence', 'evidence_batch_run_id' => 999999), 'runtime-lessonless-invalid-evidence-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $invalidEvidence = $error;
}
dzn_intro_assert($invalidEvidence !== null && $invalidEvidence->getMessage() === 'finance_reconciliation_evidence_invalid', 'resolving a lessonless snapshot exception with an unknown/non-completed batch run must be refused');
$exceptionStillOpen = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d", $lessonlessExceptionId));
dzn_intro_assert($exceptionStillOpen !== null && (string) $exceptionStillOpen->state === 'open', 'refused lessonless resolutions must leave the exception open');

// A missing Lesson inside the authoritative period must block resolution until it is recovered.
$missingPeriodLessonId = $createHistoricalLegacyIntro($reconTeacherId, $historicalStart, $historicalEnd);
$missingPreviewRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Missing Lesson still present', 'evidence_batch_run_id' => $batchRunId), 'runtime-lessonless-missing-lesson-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $missingPreviewRefusal = $error;
}
dzn_intro_assert($missingPreviewRefusal !== null && $missingPreviewRefusal->getMessage() === 'finance_reconciliation_evidence_missing', 'the per-Teacher/per-period preview must refuse lessonless resolution while a Lesson still lacks a snapshot');
$missingPeriodCapture = (new LessonFinanceOrchestrationService())->retryCapture($missingPeriodLessonId);
dzn_intro_assert($missingPeriodCapture['state'] === 'captured' && (int) ($missingPeriodCapture['snapshot_id'] ?? 0) > 0, 'the missing historical Lesson must be capturable before the evidence preview can pass: ' . json_encode($missingPeriodCapture));
$evidenceCli = new \Delnavazan\Platform\Admin\Cli\FinanceRecoveryCommand();
$evidenceCli->lessonless_evidence(array((string) $reconTeacherId, (string) $batchRunId), array());
$resolvedLessonless = $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Per-period preview clean', 'evidence_batch_run_id' => $batchRunId), 'runtime-lessonless-resolved-' . bin2hex(random_bytes(4)));
dzn_intro_assert((string) ($resolvedLessonless['state'] ?? '') === 'resolved', 'a clean completed batch period preview must allow resolving the lessonless snapshot exception');
$resolvedRow = $wpdb->get_row($wpdb->prepare("SELECT state,resolution_note,resolved_by FROM {$p}finance_exceptions WHERE id=%d", $lessonlessExceptionId));
dzn_intro_assert($resolvedRow !== null && (string) $resolvedRow->state === 'resolved' && str_contains((string) $resolvedRow->resolution_note, 'batch_run=' . $batchRunId) && str_contains((string) $resolvedRow->resolution_note, 'evidence='), 'the lessonless resolution must record its batch-run/period/evidence digest');
$resolvedAudit = $wpdb->get_row($wpdb->prepare("SELECT safe_detail FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='resolve_exception' ORDER BY id DESC LIMIT 1", $lessonlessExceptionId));
dzn_intro_assert($resolvedAudit !== null && str_contains((string) $resolvedAudit->safe_detail, 'batch_run=' . $batchRunId) && str_contains((string) $resolvedAudit->safe_detail, 'evidence_digest='), 'the lessonless resolution audit must carry the authoritative evidence reference and digest');

echo "finance-intro-context-runtime: OK\n";
