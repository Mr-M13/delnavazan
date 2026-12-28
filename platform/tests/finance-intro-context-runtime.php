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

// A refused no-snapshot base key must also not replay after the lesson facts are repaired and
// the exact operator exceptions were resolved independently of capture.
$baseReplayTeacher = $wpdb->insert($p . 'teachers', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'status' => 'active',
    'display_name' => 'Synthetic Finance Intro Base Replay Teacher',
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
));
dzn_intro_assert($baseReplayTeacher === 1, 'base replay teacher fixture insert failed: ' . $wpdb->last_error);
$baseReplayTeacherId = (int) $wpdb->insert_id;
list($baseReplayLessonId, $baseReplayVersionId) = $createLegacyIntro('completed', $baseReplayTeacherId);
$baseReplayFailure = (new LessonFinanceOrchestrationService())->retryCapture($baseReplayLessonId);
dzn_intro_assert(($baseReplayFailure['state'] ?? '') === 'finance_pending' && (int) ($baseReplayFailure['snapshot_id'] ?? 0) === 0 && $openDebt($baseReplayLessonId) === 1, 'base replay fixture refusal must leave one snapshot debt');
$baseReplayRate = $wpdb->insert($p . 'finance_teacher_rates', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'teacher_id' => $baseReplayTeacherId,
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'compensation_basis' => 'per_session',
    'amount_minor' => 4000, 'currency' => 'AUD',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 60), 'effective_until' => null,
    'status' => 'active', 'reason_code' => null, 'evidence_channel' => 'authenticated_platform',
    'evidence_reference_digest' => hash('sha256', 'finance-intro-runtime-base-replay-rate'),
    'evidence_at' => $now, 'rate_version' => 1, 'active_slot' => 1,
    'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now,
));
dzn_intro_assert($baseReplayRate === 1, 'base replay rate fixture insert failed: ' . $wpdb->last_error);
$baseReplayExceptions = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$p}finance_exceptions WHERE lesson_id=%d AND state='open' ORDER BY id", $baseReplayLessonId));
dzn_intro_assert(count($baseReplayExceptions) >= 1, 'base replay fixture must have open exact-Lesson exceptions to resolve');
foreach ($baseReplayExceptions as $baseReplayExceptionId) {
    (new FinanceReconciliationService())->resolveException((int) $baseReplayExceptionId, array('resolution_note' => 'Synthetic base replay exception resolved after rate repair'), 'runtime-base-replay-resolve-' . (int) $baseReplayExceptionId . '-' . bin2hex(random_bytes(4)));
}
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d AND state='open'", $baseReplayLessonId)) === 0, 'base replay exact-Lesson exceptions must be resolved before retry');
$baseReplayRefusedBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d AND result_state=%s", $baseReplayLessonId, \Delnavazan\Platform\Core\Application\Finance\FinanceRule::COMMAND_REFUSAL_STATE));
$baseReplayRecovered = (new LessonFinanceOrchestrationService())->retryCapture($baseReplayLessonId);
dzn_intro_assert($baseReplayRecovered['state'] === 'captured' && (int) ($baseReplayRecovered['snapshot_id'] ?? 0) > 0 && $baseReplayRecovered['payability'] === 'non_payable', 'a repaired no-rate Lesson must capture after its refused base key generation advanced: ' . json_encode($baseReplayRecovered));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d AND result_state=%s", $baseReplayLessonId, \Delnavazan\Platform\Core\Application\Finance\FinanceRule::COMMAND_REFUSAL_STATE)) === $baseReplayRefusedBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $baseReplayLessonId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d AND state='open'", $baseReplayLessonId)) === 0, 'base replay recovery must use a fresh generation key, create one snapshot and reopen no exception');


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
    $start = gmdate('Y-m-d H:i:s', time() + 1800);
    $end = gmdate('Y-m-d H:i:s', time() + 3600);
    $occupied = gmdate('Y-m-d H:i:s', time() + 4500);
    $requestedTimeInserted = $wpdb->insert($p . 'booking_request_requested_times', array(
        'booking_request_id' => $requestId, 'sequence_number' => 1,
        'local_date' => substr($start, 0, 10), 'local_start_time' => substr($start, 11),
        'timezone' => 'UTC', 'starts_at_utc' => $start, 'instructional_ends_at_utc' => $end,
        'occupied_ends_at_utc' => $occupied, 'instructional_duration_minutes' => 30,
        'buffer_minutes' => 15, 'version' => 1, 'created_at' => $now,
    ));
    dzn_intro_assert($requestedTimeInserted === 1, $label . ' requested-time fixture insert failed: ' . $wpdb->last_error);
    $requestedTimeId = (int) $wpdb->insert_id;
    $deliveryInserted = $wpdb->insert($p . 'booking_request_teacher_deliveries', array(
        'uid' => Identifier::uid(), 'booking_request_id' => $requestId, 'requested_time_id' => $requestedTimeId,
        'teacher_id' => $caseTeacherId, 'state' => 'confirmed', 'match_strength' => 'possible',
        'created_at' => $now, 'updated_at' => $now, 'responded_at' => $now,
    ));
    dzn_intro_assert($deliveryInserted === 1, $label . ' delivery fixture insert failed: ' . $wpdb->last_error);
    $deliveryId = (int) $wpdb->insert_id;
    $confirmationUid = Identifier::uid();
    $confirmationInserted = $wpdb->insert($p . 'booking_request_confirmations', array(
        'uid' => $confirmationUid, 'delivery_id' => $deliveryId, 'booking_request_id' => $requestId,
        'requested_time_id' => $requestedTimeId, 'teacher_id' => $caseTeacherId, 'connection_id' => 0,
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

// CM-01 fail-closed guard reads: a failed statement-line or snapshot lookup must roll back
// the correction and never be mistaken for proof that no Finance commitment exists.
$guardCase = $makeBookingCorrectionCase('guard-read-failure', $teacherId);
(new LessonService())->completeIntroductory($guardCase['lesson'], $guardCase['version']);
$guardSnapshotBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $guardCase['lesson']));
dzn_intro_assert($guardSnapshotBefore === 1, 'guard failure fixture must create one snapshot');
dzn_intro_assert($wpdb->query("RENAME TABLE {$p}finance_statement_lines TO {$p}cm01_lines_tmp") !== false, 'statement-line read failure fixture rename failed: ' . $wpdb->last_error);
$statementLinesFailure = null;
try {
    (new PostIntroPreparationService())->correctOutcome($guardCase['request'], 1, 'student_no_show', 'Synthetic CM-01 guard read failure');
} catch (\Throwable $error) {
    $statementLinesFailure = $error;
}
dzn_intro_assert($wpdb->query("RENAME TABLE {$p}cm01_lines_tmp TO {$p}finance_statement_lines") !== false, 'statement-line table restore failed: ' . $wpdb->last_error);
dzn_intro_assert($statementLinesFailure !== null && $statementLinesFailure->getMessage() === 'intro_correction_finance_evidence_failed', 'a failed statement-line read must fail closed with intro_correction_finance_evidence_failed');
$guardOutcome = $wpdb->get_row($wpdb->prepare("SELECT outcome FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", $guardCase['request']));
$guardLesson = $wpdb->get_row($wpdb->prepare("SELECT status,archived_at FROM {$p}lessons WHERE id=%d", $guardCase['lesson']));
dzn_intro_assert($guardOutcome !== null && (string) $guardOutcome->outcome === 'delivered' && $guardLesson !== null && (string) $guardLesson->status === 'completed' && $guardLesson->archived_at === null, 'failed Finance guard read must roll back the outcome and Lesson withdrawal');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_outcome_corrected'", $guardCase['request'])) === 0, 'failed Finance guard read must not record a correction audit');
dzn_intro_assert($wpdb->query("RENAME TABLE {$p}finance_lesson_snapshots TO {$p}cm01_snapshots_tmp") !== false, 'snapshot read failure fixture rename failed: ' . $wpdb->last_error);
$snapshotReadFailure = null;
try {
    (new PostIntroPreparationService())->correctOutcome($guardCase['request'], 1, 'student_no_show', 'Synthetic CM-01 snapshot read failure');
} catch (\Throwable $error) {
    $snapshotReadFailure = $error;
}
dzn_intro_assert($wpdb->query("RENAME TABLE {$p}cm01_snapshots_tmp TO {$p}finance_lesson_snapshots") !== false, 'snapshot table restore failed: ' . $wpdb->last_error);
dzn_intro_assert($snapshotReadFailure !== null && $snapshotReadFailure->getMessage() === 'intro_correction_finance_evidence_failed', 'a failed snapshot read must fail closed with intro_correction_finance_evidence_failed');
$guardOutcomeAgain = $wpdb->get_row($wpdb->prepare("SELECT outcome FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", $guardCase['request']));
dzn_intro_assert($guardOutcomeAgain !== null && (string) $guardOutcomeAgain->outcome === 'delivered', 'failed snapshot read must roll back the outcome');
$guardRecovered = (new PostIntroPreparationService())->correctOutcome($guardCase['request'], 1, 'student_no_show', 'Synthetic CM-01 guard recovered');
dzn_intro_assert(($guardRecovered['outcome'] ?? '') === 'student_no_show', 'after restoring Finance reads the eligible correction must succeed');

// CM-01/03 delayed capture/debt after withdrawal: a corrected/archived introductory Lesson is
// historical evidence, not newly capturable, and a pending-debt write must prove known absence
// under the shared Teacher root.
$delayedCase = $makeBookingCorrectionCase('delayed-capture', $teacherId);
dzn_intro_assert($wpdb->update($p . 'lessons', array('status' => 'completed', 'completed_at' => $now), array('id' => $delayedCase['lesson'])) === 1, 'delayed capture fixture completion update failed');
$delayedCorrection = (new PostIntroPreparationService())->correctOutcome($delayedCase['request'], 1, 'teacher_cancelled', 'Synthetic CM-01 delayed capture correction');
dzn_intro_assert(($delayedCorrection['outcome'] ?? '') === 'teacher_cancelled', 'a completed intro with no Finance capture must remain correctable');
$delayedCommandsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d", $delayedCase['lesson']));
$delayedExceptionsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $delayedCase['lesson']));
$delayedCapture = (new LessonFinanceOrchestrationService())->captureAfterCompletion($delayedCase['lesson'], 'legacy_intro_completion');
dzn_intro_assert(($delayedCapture['state'] ?? '') === 'finance_pending' && ($delayedCapture['reason'] ?? '') === 'snapshot_lesson_not_finalised' && (int) ($delayedCapture['snapshot_id'] ?? 0) === 0, 'a delayed capture for a withdrawn intro must be skipped without debt: ' . json_encode($delayedCapture));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $delayedCase['lesson'])) === 0, 'a withdrawn intro must not receive a new snapshot');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d AND state='open'", $delayedCase['lesson'])) === 0, 'a withdrawn intro must not receive new snapshot debt');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d", $delayedCase['lesson'])) === $delayedCommandsBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $delayedCase['lesson'])) === $delayedExceptionsBefore, 'a withdrawn intro must not record new capture command/refusal evidence');
$delayedRetry = null;
try {
    (new LessonFinanceOrchestrationService())->retryCapture($delayedCase['lesson']);
} catch (FinanceRefusalException $error) {
    $delayedRetry = $error;
}
dzn_intro_assert($delayedRetry !== null && $delayedRetry->getMessage() === 'snapshot_lesson_not_finalised', 'operator retryCapture on a withdrawn intro must refuse snapshot_lesson_not_finalised');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $delayedCase['lesson'])) === 0, 'refused retryCapture on a withdrawn intro must create no snapshot');
$existingWithdrawnCommands = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d", $successfulCaptureCase['lesson']));
$existingWithdrawnExceptions = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $successfulCaptureCase['lesson']));
$withdrawnExisting = (new LessonFinanceOrchestrationService())->captureAfterCompletion($successfulCaptureCase['lesson'], 'legacy_intro_completion');
dzn_intro_assert(($withdrawnExisting['state'] ?? '') === 'finance_pending' && ($withdrawnExisting['reason'] ?? '') === 'snapshot_lesson_not_finalised' && (int) ($withdrawnExisting['snapshot_id'] ?? 0) === (int) $successfulSnapshot->id, 'a delayed call on a withdrawn intro with historical snapshot must return the preserved snapshot id as pending: ' . json_encode($withdrawnExisting));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d", $successfulCaptureCase['lesson'])) === $existingWithdrawnCommands && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $successfulCaptureCase['lesson'])) === $existingWithdrawnExceptions, 'delayed call on a withdrawn intro must not append capture evidence or debt');
$preservedPayability = (new LessonPayabilityService())->effective($successfulCaptureCase['lesson']);
dzn_intro_assert($preservedPayability !== null && ($preservedPayability['disposition'] ?? '') === 'non_payable', 'historical payability on a withdrawn intro must remain readable');
$knownSnapshotDebt = (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceCaptureRecoveryService())->recordPending($convLessonId, 'legacy_intro_completion', 'snapshot_present', 1, 'dzn-cm-record-pending-existing-' . $convLessonId);
dzn_intro_assert($knownSnapshotDebt === 0 && $openDebt($convLessonId) === 0, 'recordPending must prove snapshot absence under the Teacher root and refuse false debt for an existing snapshot');
$knownWithdrawnDebt = (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceCaptureRecoveryService())->recordPending($delayedCase['lesson'], 'legacy_intro_completion', 'withdrawn', 1, 'dzn-cm-record-pending-withdrawn-' . $delayedCase['lesson']);
dzn_intro_assert($knownWithdrawnDebt === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $delayedCase['lesson'])) === $delayedExceptionsBefore, 'recordPending must refuse debt for a withdrawn intro');

// Two-connection race proofs for the corrected CM-01/02/03 boundaries.
dzn_intro_assert(function_exists('proc_open'), 'Finance CM race proofs require proc_open');
$raceDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-cm-race-' . bin2hex(random_bytes(6));
if (!mkdir($raceDir, 0700, true) && !is_dir($raceDir)) throw new RuntimeException('Finance CM race directory unavailable');
$spawnRace = static function (array $env) use ($raceDir): array {
    $baseEnv = getenv();
    if (!is_array($baseEnv)) $baseEnv = array();
    $env = array_merge($baseEnv, array('DZN_WP_ROOT' => ABSPATH), $env);
    $process = proc_open(array(PHP_BINARY, __DIR__ . '/finance-cm-remediation-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
    if (!is_resource($process)) throw new RuntimeException('Failed to start Finance CM race helper');
    return array($process, $pipes);
};
$finishRace = static function (array $child): array {
    list($process, $pipes) = $child;
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $decoded = json_decode(trim($stdout), true);
    if (!is_array($decoded)) throw new RuntimeException('Finance CM race helper returned invalid output: ' . $stdout . ' stderr=' . $stderr . ' exit=' . $exit);
    if ($exit !== 0 || empty($decoded['ok'])) throw new RuntimeException('Finance CM race helper failed: ' . json_encode($decoded) . ' stderr=' . $stderr);
    return $decoded;
};
$waitRaceFile = static function (string $path, string $message): void {
    $deadline = microtime(true) + 20.0;
    while (!is_file($path) && microtime(true) < $deadline) usleep(25000);
    dzn_intro_assert(is_file($path), $message);
};

// Override-before-initialization: child holds policy -> Teacher locks with an uncommitted first
// evaluation + authorised override; parent initializeIfMissing waits on the same lock and must
// return the committed effective override without appending a derived evaluation.
list($overrideRaceLessonId) = $createLegacyIntro('completed', $teacherId);
wp_set_current_user((int) $subscriberId);
$overrideRaceCapture = (new LessonFinanceOrchestrationService())->captureAfterCompletion($overrideRaceLessonId, 'legacy_intro_completion');
wp_set_current_user(1);
dzn_intro_assert((int) ($overrideRaceCapture['snapshot_id'] ?? 0) > 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $overrideRaceLessonId)) === 0, 'override race fixture must have snapshot and no payability evaluation');
$overrideLocked = $raceDir . '/override.locked';
$overrideParentStarted = $raceDir . '/override.parent-started';
$overrideChild = $spawnRace(array(
    'DZN_CM_RACE_ACTION' => 'override_holder',
    'DZN_CM_RACE_LESSON' => (string) $overrideRaceLessonId,
    'DZN_CM_RACE_LOCKED' => $overrideLocked,
    'DZN_CM_RACE_PARENT_STARTED' => $overrideParentStarted,
));
$waitRaceFile($overrideLocked, 'override race holder did not acquire the Teacher lock');
file_put_contents($overrideParentStarted, 'go');
$raceInitialized = (new LessonPayabilityService())->initializeIfMissing($overrideRaceLessonId, 'dzn-cm-race-init-' . $overrideRaceLessonId);
$overrideRaceResult = $finishRace($overrideChild);
dzn_intro_assert(($raceInitialized['disposition'] ?? '') === 'pending' && !empty($raceInitialized['existing']) && empty($raceInitialized['appended']), 'initializeIfMissing must return a concurrently committed override without appending: ' . json_encode($raceInitialized));
$raceEffective = (new LessonPayabilityService())->effective($overrideRaceLessonId);
dzn_intro_assert($raceEffective !== null && (int) $raceEffective['override_id'] === (int) $overrideRaceResult['override_id'] && ($raceEffective['disposition'] ?? '') === 'pending', 'the concurrent authorised override must remain the effective payability');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $overrideRaceLessonId)) === 2 && (int) $wpdb->get_var($wpdb->prepare("SELECT override_id FROM {$p}finance_payability_evaluations WHERE lesson_id=%d AND applicable_slot=1", $overrideRaceLessonId)) === (int) $overrideRaceResult['override_id'], 'initializeIfMissing must not append a third derived evaluation over the committed override');

// Correction-before-delayed-capture: a 3s BEFORE UPDATE trigger widens the correction transaction
// after it holds the Teacher root; the delayed capture child waits, then must skip withdrawn work.
$correctionRaceCase = $makeBookingCorrectionCase('race-correction', $teacherId);
dzn_intro_assert($wpdb->update($p . 'lessons', array('status' => 'completed', 'completed_at' => $now), array('id' => $correctionRaceCase['lesson'])) === 1, 'correction race fixture completion update failed');
$correctionTrigger = 'dzn_cm_corr_' . bin2hex(random_bytes(4));
$correctionTriggerSql = "CREATE TRIGGER `{$correctionTrigger}` BEFORE UPDATE ON `{$p}lessons` FOR EACH ROW SET @dzn_cm_sleep = IF(NEW.id = " . (int) $correctionRaceCase['lesson'] . ", SLEEP(3), 0)";
dzn_intro_assert($wpdb->query($correctionTriggerSql) !== false, 'correction race trigger creation failed: ' . $wpdb->last_error);
try {
    $correctionMarker = $raceDir . '/correction.ready';
    $correctionChild = $spawnRace(array(
        'DZN_CM_RACE_ACTION' => 'correct_outcome',
        'DZN_CM_RACE_REQUEST' => (string) $correctionRaceCase['request'],
        'DZN_CM_RACE_MARKER' => $correctionMarker,
    ));
    $waitRaceFile($correctionMarker, 'correction race child did not start');
    usleep(700000);
    $delayedRaceChild = $spawnRace(array(
        'DZN_CM_RACE_ACTION' => 'capture_after_completion',
        'DZN_CM_RACE_LESSON' => (string) $correctionRaceCase['lesson'],
    ));
    $delayedRaceResult = $finishRace($delayedRaceChild);
    $correctionRaceResult = $finishRace($correctionChild);
    dzn_intro_assert(($correctionRaceResult['outcome'] ?? '') === 'student_no_show', 'concurrent correction must complete: ' . json_encode($correctionRaceResult));
    $delayedRaceCapture = (array) ($delayedRaceResult['result'] ?? array());
    dzn_intro_assert(($delayedRaceCapture['state'] ?? '') === 'finance_pending' && ($delayedRaceCapture['reason'] ?? '') === 'snapshot_lesson_not_finalised' && (int) ($delayedRaceCapture['snapshot_id'] ?? 0) === 0, 'delayed capture waiting behind a correction must skip the withdrawn intro: ' . json_encode($delayedRaceCapture));
    dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $correctionRaceCase['lesson'])) === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d AND state='open'", $correctionRaceCase['lesson'])) === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d", $correctionRaceCase['lesson'])) === 0, 'delayed capture behind correction must create no snapshot, command or debt');
} finally {
    $wpdb->query("DROP TRIGGER IF EXISTS `{$correctionTrigger}`");
}

// Capture-before-debt-write: a 2s AFTER INSERT trigger holds the capture transaction open while
// recordPending waits on the same Teacher root; the committed snapshot must prove absence of debt.
list($debtRaceLessonId) = $createLegacyIntro('completed', $teacherId);
$debtTrigger = 'dzn_cm_debt_' . bin2hex(random_bytes(4));
$debtTriggerSql = "CREATE TRIGGER `{$debtTrigger}` AFTER INSERT ON `{$p}finance_lesson_snapshots` FOR EACH ROW SET @dzn_cm_sleep = IF(NEW.lesson_id = " . (int) $debtRaceLessonId . ", SLEEP(2), 0)";
dzn_intro_assert($wpdb->query($debtTriggerSql) !== false, 'debt race trigger creation failed: ' . $wpdb->last_error);
try {
    $debtCaptureMarker = $raceDir . '/debt-capture.ready';
    $debtCaptureChild = $spawnRace(array(
        'DZN_CM_RACE_ACTION' => 'capture_after_completion',
        'DZN_CM_RACE_LESSON' => (string) $debtRaceLessonId,
        'DZN_CM_RACE_MARKER' => $debtCaptureMarker,
    ));
    $waitRaceFile($debtCaptureMarker, 'debt race capture child did not start');
    usleep(500000);
    $raceDebtId = (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceCaptureRecoveryService())->recordPending($debtRaceLessonId, 'legacy_intro_completion', 'race_debt_write', 1, 'dzn-cm-race-debt-' . $debtRaceLessonId);
    $debtCaptureResult = $finishRace($debtCaptureChild);
    dzn_intro_assert($raceDebtId === 0 && $openDebt($debtRaceLessonId) === 0, 'recordPending waiting behind capture must prove snapshot absence and record no false debt');
    dzn_intro_assert(($debtCaptureResult['result']['state'] ?? '') === 'captured' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $debtRaceLessonId)) === 1, 'capture-before-debt-write race must converge on one captured snapshot');
} finally {
    $wpdb->query("DROP TRIGGER IF EXISTS `{$debtTrigger}`");
}

// CM-02 one-shot payability chain-read failure over an effective override must fail closed and
// must never treat a failed chain read as an absent evaluation that can be superseded.
$swapWpdb = static function (string $mode, int $staleTeacherId = 0) use ($wpdb): object {
    $swap = new class(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST) extends \wpdb {
        public string $swapMode = '';
        public int $swapStaleTeacherId = 0;
        public int $swapFailuresLeft = 0;
        public function __construct($user, $pass, $db, $host) { parent::__construct($user, $pass, $db, $host); }
        public function get_results($query = null, $output = OBJECT) {
            if ($this->swapMode === 'fail_payability_once' && $this->swapFailuresLeft > 0 && str_contains((string) $query, 'finance_payability_evaluations')) {
                $this->swapFailuresLeft--;
                $this->last_error = 'simulated_chain_read_failure';
                return false;
            }
            return parent::get_results($query, $output);
        }
        public function get_row($query = null, $output = OBJECT, $y = 0) {
            if ($this->swapMode === 'fail_correction_once' && $this->swapFailuresLeft > 0 && str_contains((string) $query, 'finance_snapshot_corrections')) {
                $this->swapFailuresLeft--;
                $this->last_error = 'simulated_correction_read_failure';
                return null;
            }
            if ($this->swapMode === 'fail_golden_once' && $this->swapFailuresLeft > 0 && str_contains((string) $query, 'finance_golden_hour_details')) {
                $this->swapFailuresLeft--;
                $this->last_error = 'simulated_golden_detail_read_failure';
                return null;
            }
            return parent::get_row($query, $output, $y);
        }
        public function get_var($query = null, $x = 0, $y = 0) {
            if ($this->swapMode === 'fail_teacher_hint' && $this->swapFailuresLeft > 0 && str_contains((string) $query, 'teacher_id FROM') && str_contains((string) $query, 'lessons')) {
                $this->swapFailuresLeft--;
                $this->last_error = 'simulated_teacher_hint_failure';
                return null;
            }
            if ($this->swapMode === 'stale_teacher_hint' && $this->swapFailuresLeft > 0 && str_contains((string) $query, 'teacher_id FROM') && str_contains((string) $query, 'lessons')) {
                $this->swapFailuresLeft--;
                return (string) $this->swapStaleTeacherId;
            }
            return parent::get_var($query, $x, $y);
        }
    };
    $swap->prefix = $wpdb->prefix;
    $swap->swapMode = $mode;
    $swap->swapStaleTeacherId = $staleTeacherId;
    $swap->swapFailuresLeft = 1;
    return $swap;
};
$chainFailureOverrideBefore = (new LessonPayabilityService())->effective($captureLessonId);
$chainEvaluationsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $captureLessonId));
$realWpdb = $wpdb;
$GLOBALS['wpdb'] = $swapWpdb('fail_payability_once');
$chainReadFailure = null;
try {
    (new LessonPayabilityService())->initializeIfMissing($captureLessonId, 'dzn-cm-payability-read-failure-' . bin2hex(random_bytes(4)));
} catch (\Throwable $error) {
    $chainReadFailure = $error;
} finally {
    $GLOBALS['wpdb'] = $realWpdb;
    $wpdb = $realWpdb;
}
dzn_intro_assert($chainReadFailure !== null, 'a failed payability chain read must fail closed');
$chainFailureOverrideAfter = (new LessonPayabilityService())->effective($captureLessonId);
dzn_intro_assert($chainFailureOverrideBefore !== null && $chainFailureOverrideAfter !== null && (int) $chainFailureOverrideAfter['override_id'] === (int) $chainFailureOverrideBefore['override_id'] && ($chainFailureOverrideAfter['disposition'] ?? '') === 'pending', 'a transient payability chain read failure must not supersede the effective override');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $captureLessonId)) === $chainEvaluationsBefore, 'a failed payability chain read must append no evaluation');

// CM-03 debt persistence must require a successful Teacher hint and the locked Lesson must agree;
// a failed or stale hint fails closed without creating debt (and never falls back to policy root).
list($hintTestLessonId) = $createLegacyIntro('completed', $teacherId);
$debtForLesson = static function (int $lessonId) use ($wpdb, $p): int {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code='snapshot_missing_for_lesson' AND lesson_id=%d", $lessonId));
};
$GLOBALS['wpdb'] = $swapWpdb('fail_teacher_hint');
$hintFailure = null;
try {
    (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceCaptureRecoveryService())->recordPending($hintTestLessonId, 'legacy_intro_completion', 'hint_failure', 1, 'dzn-cm-hint-failure-' . $hintTestLessonId);
} catch (\Throwable $error) {
    $hintFailure = $error;
} finally {
    $GLOBALS['wpdb'] = $realWpdb;
    $wpdb = $realWpdb;
}
dzn_intro_assert($hintFailure !== null && $hintFailure->getMessage() === 'finance_capture_debt_lesson_unavailable', 'a failed Teacher hint read must fail closed before debt persistence');
dzn_intro_assert($debtForLesson($hintTestLessonId) === 0, 'a failed Teacher hint must create no snapshot debt');
$GLOBALS['wpdb'] = $swapWpdb('stale_teacher_hint', $convTeacherId);
$staleHintFailure = null;
try {
    (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceCaptureRecoveryService())->recordPending($hintTestLessonId, 'legacy_intro_completion', 'stale_hint', 1, 'dzn-cm-stale-hint-' . $hintTestLessonId);
} catch (\Throwable $error) {
    $staleHintFailure = $error;
} finally {
    $GLOBALS['wpdb'] = $realWpdb;
    $wpdb = $realWpdb;
}
dzn_intro_assert($staleHintFailure !== null && $staleHintFailure->getMessage() === 'finance_capture_debt_teacher_mismatch', 'a stale Teacher hint must fail closed against the locked Lesson Teacher');
dzn_intro_assert($debtForLesson($hintTestLessonId) === 0, 'a stale Teacher hint must create no snapshot debt');

// CM-01/03 delayed replay must not reopen a resolved refused-base exception after withdrawal.
$refusedReplayCommandsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d", $refusedCaptureCase['lesson']));
$refusedReplayExceptionsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $refusedCaptureCase['lesson']));
$refusedReplay = (new LessonFinanceOrchestrationService())->captureAfterCompletion($refusedCaptureCase['lesson'], 'legacy_intro_completion');
dzn_intro_assert(($refusedReplay['state'] ?? '') === 'finance_pending' && ($refusedReplay['reason'] ?? '') === 'snapshot_lesson_not_finalised' && (int) ($refusedReplay['snapshot_id'] ?? 0) === 0, 'a delayed replay after refusal and withdrawal must skip withdrawn work: ' . json_encode($refusedReplay));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d", $refusedCaptureCase['lesson'])) === $refusedReplayCommandsBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $refusedCaptureCase['lesson'])) === $refusedReplayExceptionsBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d AND state='open'", $refusedCaptureCase['lesson'])) === 0, 'delayed replay after withdrawal must preserve resolved history and reopen no blocker');

// CM-01 correction commits between refusal rollback and refusal-evidence persistence: the guarded
// refusal transaction revalidates under Teacher root and suppresses the blocker without touching
// the original refusal history.
$guardRaceTeacher = $wpdb->insert($p . 'teachers', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'status' => 'active',
    'display_name' => 'Synthetic Finance Intro Refusal Guard Teacher',
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
));
dzn_intro_assert($guardRaceTeacher === 1, 'refusal guard race teacher insert failed: ' . $wpdb->last_error);
$guardRaceTeacherId = (int) $wpdb->insert_id;
$guardRaceCase = $makeBookingCorrectionCase('refusal-guard-race', $guardRaceTeacherId);
dzn_intro_assert($wpdb->update($p . 'lessons', array('status' => 'completed', 'completed_at' => $now), array('id' => $guardRaceCase['lesson'])) === 1, 'refusal guard race completion update failed');
$GLOBALS['dzn_cm_guard_fired'] = 0;
$guardHook = static function (string $table, array $row) use ($guardRaceCase): void {
    if ($GLOBALS['dzn_cm_guard_fired'] > 0) return;
    $GLOBALS['dzn_cm_guard_fired']++;
    (new PostIntroPreparationService())->correctOutcome($guardRaceCase['request'], 1, 'student_no_show', 'Synthetic refusal guard race correction');
};
add_action('dzn_finance_refusal_guard_pending', $guardHook, 10, 2);
try {
    $guardedCapture = (new LessonFinanceOrchestrationService())->captureAfterCompletion($guardRaceCase['lesson'], 'legacy_intro_completion');
} finally {
    remove_action('dzn_finance_refusal_guard_pending', $guardHook, 10);
}
dzn_intro_assert($GLOBALS['dzn_cm_guard_fired'] === 1, 'the refusal guard hook must have run once');
dzn_intro_assert(($guardedCapture['state'] ?? '') === 'finance_pending' && ($guardedCapture['reason'] ?? '') === 'snapshot_lesson_not_finalised' && (int) ($guardedCapture['snapshot_id'] ?? 0) === 0, 'a correction committed before refusal persistence must suppress the refusal: ' . json_encode($guardedCapture));
$guardedOutcome = $wpdb->get_row($wpdb->prepare("SELECT outcome FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d", $guardRaceCase['request']));
$guardedLesson = $wpdb->get_row($wpdb->prepare("SELECT status,archived_at FROM {$p}lessons WHERE id=%d", $guardRaceCase['lesson']));
dzn_intro_assert($guardedOutcome !== null && (string) $guardedOutcome->outcome === 'student_no_show' && $guardedLesson !== null && (string) $guardedLesson->status === 'cancelled' && $guardedLesson->archived_at !== null, 'the correction between rollback and refusal persistence must commit and archive the Lesson');
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $guardRaceCase['lesson'])) === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d", $guardRaceCase['lesson'])) === 0, 'a suppression after correction must persist no refusal command or exception for the withdrawn Lesson');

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
$insertBatch = static function (string $month, string $start, string $end, array $teachers, string $startedAt, string $completedAt, string $mode = 'draft_only', ?string $runKey = null, ?string $rawResult = null, string $state = 'completed') use ($wpdb, $p): int {
    $result = $rawResult ?? json_encode(array('period_start' => $start, 'period_end' => $end, 'calendar' => 'persian', 'timezone' => 'UTC', 'summary' => array('teachers' => count($teachers), 'drafted' => 0, 'issued' => 0, 'skipped' => 0, 'failed' => count($teachers)), 'teachers' => $teachers));
    $runKey = $runKey ?? ($mode === 'manual_drafts' ? 'manual_drafts:' : 'persian_month:') . $month . ':' . bin2hex(random_bytes(5));
    $inserted = $wpdb->insert($p . 'finance_statement_batch_runs', array(
        'uid' => Identifier::uid(), 'run_key' => $runKey,
        'period_month' => $month, 'mode' => $mode, 'state' => $state,
        'attempt_count' => 1, 'last_error_code' => null,
        'result_json' => $result,
        'started_at' => $startedAt, 'completed_at' => $completedAt, 'lease_expires_at' => null, 'run_version' => 1,
        'created_at' => $startedAt, 'updated_at' => $completedAt, 'created_by' => 1, 'updated_by' => 1,
    ));
    dzn_intro_assert($inserted === 1, 'lessonless extra batch run fixture insert failed: ' . $wpdb->last_error);
    return (int) $wpdb->insert_id;
};
$insertRefusalCommandForRun = static function (int $batchRunId, int $caseTeacherId, string $at) use ($wpdb, $p): object {
    $run = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_batch_runs WHERE id=%d", $batchRunId));
    dzn_intro_assert($run !== null, 'lessonless command fixture batch run missing');
    $period = FinanceReconciliationService::batchRunPeriod($run);
    dzn_intro_assert($period !== null, 'lessonless command fixture batch period missing');
    $mode = (string) $run->mode;
    $runKey = (string) $run->run_key;
    $rawKey = $mode === 'draft_only'
        ? 'scheduled-draft:' . $runKey . ':' . $batchRunId . ':draft:' . $caseTeacherId
        : 'manual-draft:' . $runKey . ':draft:' . $caseTeacherId;
    $keyDigest = FinanceSupport::key($rawKey);
    $payloadDigest = FinanceSupport::payload(array('teacher_id' => $caseTeacherId, 'start' => $period[0], 'end' => $period[1], 'operation' => 'draft'));
    $inserted = $wpdb->insert($p . 'finance_statement_commands', array(
        'command_domain' => \Delnavazan\Platform\Core\Application\Finance\FinanceRule::DOMAIN,
        'operation' => 'draft',
        'command_key_digest' => $keyDigest,
        'command_payload_digest' => $payloadDigest,
        'teacher_id' => $caseTeacherId, 'statement_id' => null,
        'result_state' => \Delnavazan\Platform\Core\Application\Finance\FinanceRule::COMMAND_REFUSAL_STATE,
        'result_statement_id' => null, 'reason_code' => 'snapshot_missing_for_lesson',
        'created_at' => $at, 'created_by' => 1,
    ));
    dzn_intro_assert($inserted === 1, 'lessonless refusal command fixture insert failed: ' . $wpdb->last_error);
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_commands WHERE id=%d", (int) $wpdb->insert_id));
};
$recordExceptionOccurrence = static function (int $expectedExceptionId, object $command, int $caseTeacherId, string $at) use ($wpdb, $p, $now): int {
    $exceptionId = FinanceSupport::exception('snapshot_missing_for_lesson', 'Synthetic legacy lessonless evidence exception', array('teacher_id' => $caseTeacherId), 1, $at, 'runtime-lessonless-evidence');
    if ($expectedExceptionId > 0) dzn_intro_assert($exceptionId === $expectedExceptionId, 'lessonless occurrence must attach to the expected exact exception');
    FinanceSupport::audit('finance_exceptions', $exceptionId, 'snapshot_missing_for_lesson', 1, (string) $command->command_key_digest, 'snapshot_missing_for_lesson', $at, null);
    return $exceptionId;
};
$originStarted = gmdate('Y-m-d H:i:s', time() - 1500);
$originCommandAt = gmdate('Y-m-d H:i:s', time() - 1495);
$originCompleted = gmdate('Y-m-d H:i:s', time() - 1490);
$batchRunId = $insertBatch('1405-09', $periodStart, $periodEnd, array(array('teacher_id' => $reconTeacherId, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)), $originStarted, $originCompleted, 'draft_only', 'persian_month:1405-09:runtime-main');
$originCommand = $insertRefusalCommandForRun($batchRunId, $reconTeacherId, $originCommandAt);
$lessonlessExceptionId = $recordExceptionOccurrence(0, $originCommand, $reconTeacherId, $originCommandAt);
$reconciliation = new FinanceReconciliationService();
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT occurrence_count FROM {$p}finance_exceptions WHERE id=%d", $lessonlessExceptionId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='snapshot_missing_for_lesson'", $lessonlessExceptionId)) === 1, 'the main lessonless fixture must carry exact command-derived audit linkage');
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

// Generic missing counts and unrelated same-timestamp/unrelated-period evidence cannot qualify.
$originResult = (string) $wpdb->get_var($wpdb->prepare("SELECT result_json FROM {$p}finance_statement_batch_runs WHERE id=%d", $batchRunId));
$genericOriginResult = json_decode($originResult, true);
$genericOriginResult['teachers'][0]['reason'] = '';
$wpdb->update($p . 'finance_statement_batch_runs', array('result_json' => json_encode($genericOriginResult)), array('id' => $batchRunId));
$genericRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Generic missing count', 'evidence_batch_run_id' => $batchRunId), 'runtime-lessonless-generic-missing-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $genericRefusal = $error;
}
dzn_intro_assert($genericRefusal !== null && $genericRefusal->getMessage() === 'finance_reconciliation_evidence_provenance_missing', 'a generic missing count without the snapshot-missing reason must not qualify as exact-exception provenance');
$wpdb->update($p . 'finance_statement_batch_runs', array('result_json' => $originResult), array('id' => $batchRunId));

// A valid later clean period run (with an active clean Lesson) is not exact-exception evidence.
$laterStart = gmdate('Y-m-d H:i:s', time() - 43200);
$laterEnd = gmdate('Y-m-d H:i:s', time() - 43200 + 1800);
$laterPeriodStart = gmdate('Y-m-d H:i:s', strtotime($laterStart . ' UTC') - 3600);
$laterPeriodEnd = gmdate('Y-m-d H:i:s', strtotime($laterStart . ' UTC') + 3600);
$laterLessonId = $createHistoricalLegacyIntro($reconTeacherId, $laterStart, $laterEnd);
$laterCapture = (new LessonFinanceOrchestrationService())->retryCapture($laterLessonId);
dzn_intro_assert($laterCapture['state'] === 'captured' && (int) ($laterCapture['snapshot_id'] ?? 0) > 0, 'later clean period fixture Lesson capture failed: ' . json_encode($laterCapture));
$laterRunStarted = gmdate('Y-m-d H:i:s', time() - 1200);
$laterRunEnd = gmdate('Y-m-d H:i:s', time() - 1190);
$unrelatedBatchId = $insertBatch('1405-10', $laterPeriodStart, $laterPeriodEnd, array(array('teacher_id' => $reconTeacherId, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)), $laterRunStarted, $laterRunEnd, 'draft_only', 'persian_month:1405-10:runtime-unrelated');
$unrelatedRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Unrelated clean later period', 'evidence_batch_run_id' => $unrelatedBatchId), 'runtime-lessonless-unrelated-period-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $unrelatedRefusal = $error;
}
dzn_intro_assert($unrelatedRefusal !== null && $unrelatedRefusal->getMessage() === 'finance_reconciliation_evidence_invalid', 'a valid clean later period that did not originate the exact exception must be refused for provenance, not accepted because its preview is clean');

// An unrelated same-Teacher refusal command at the same timestamp is never linked to the exact exception.
$sameTimeRunId = $insertBatch('1405-12', $laterPeriodStart, $laterPeriodEnd, array(array('teacher_id' => $reconTeacherId, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)), $originStarted, $originCompleted, 'draft_only', 'persian_month:1405-12:runtime-sametime');
$sameTimeCommand = $insertRefusalCommandForRun($sameTimeRunId, $reconTeacherId, $originCommandAt);
FinanceSupport::audit('finance_exceptions', 999999, 'snapshot_missing_for_lesson', 1, (string) $sameTimeCommand->command_key_digest, 'snapshot_missing_for_lesson', $originCommandAt, null);
$sameTimeRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Unrelated same-time command', 'evidence_batch_run_id' => $sameTimeRunId), 'runtime-lessonless-sametime-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $sameTimeRefusal = $error;
}
dzn_intro_assert($sameTimeRefusal !== null && $sameTimeRefusal->getMessage() === 'finance_reconciliation_evidence_invalid', 'an unrelated same-Teacher refusal at the same timestamp must not map to the exact exception or become selected evidence');
$wpdb->delete($p . 'finance_statement_batch_runs', array('id' => $sameTimeRunId));
$wpdb->delete($p . 'finance_statement_commands', array('id' => (int) $sameTimeCommand->id));
$wpdb->delete($p . 'platform_audit_events', array('aggregate_id' => 999999, 'aggregate_type' => 'finance_exceptions'));

// Missing or wrong-period originating command cannot be replaced by a later valid occurrence.
$wpdb->update($p . 'finance_statement_commands', array('command_key_digest' => hash('sha256', 'hidden-origin-command-' . bin2hex(random_bytes(6)))), array('id' => (int) $originCommand->id));
$missingCommandRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Missing origin command', 'evidence_batch_run_id' => $batchRunId), 'runtime-lessonless-missing-command-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $missingCommandRefusal = $error;
}
dzn_intro_assert($missingCommandRefusal !== null && $missingCommandRefusal->getMessage() === 'finance_reconciliation_evidence_provenance_missing', 'an exact exception whose originating refusal command is missing must fail provenance');
$wpdb->update($p . 'finance_statement_commands', array('command_key_digest' => (string) $originCommand->command_key_digest), array('id' => (int) $originCommand->id));
$wrongPeriodPayload = FinanceSupport::payload(array('teacher_id' => $reconTeacherId, 'start' => $laterPeriodStart, 'end' => $laterPeriodEnd, 'operation' => 'draft'));
$wpdb->update($p . 'finance_statement_commands', array('command_payload_digest' => $wrongPeriodPayload), array('id' => (int) $originCommand->id));
$wrongPeriodRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Wrong period command', 'evidence_batch_run_id' => $batchRunId), 'runtime-lessonless-wrong-period-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $wrongPeriodRefusal = $error;
}
dzn_intro_assert($wrongPeriodRefusal !== null && $wrongPeriodRefusal->getMessage() === 'finance_reconciliation_evidence_provenance_missing', 'a command whose canonical payload period differs from the originating batch period must fail provenance');
$wpdb->update($p . 'finance_statement_commands', array('command_payload_digest' => (string) $originCommand->command_payload_digest), array('id' => (int) $originCommand->id));

// Missing or malformed originating batch run cannot be replaced by a later valid run even when
// that valid run is selected as the evidence batch run.
$wpdb->update($p . 'finance_statement_batch_runs', array('state' => 'failed'), array('id' => $batchRunId));
$missingRunRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Missing origin run', 'evidence_batch_run_id' => $unrelatedBatchId), 'runtime-lessonless-missing-run-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $missingRunRefusal = $error;
}
dzn_intro_assert($missingRunRefusal !== null && $missingRunRefusal->getMessage() === 'finance_reconciliation_evidence_provenance_missing', 'an exact exception whose originating batch run is missing must fail provenance even when a later valid run is selected');
$wpdb->update($p . 'finance_statement_batch_runs', array('state' => 'completed'), array('id' => $batchRunId));
$wpdb->update($p . 'finance_statement_batch_runs', array('result_json' => '{malformed'), array('id' => $batchRunId));
$malformedRunRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Malformed origin run', 'evidence_batch_run_id' => $unrelatedBatchId), 'runtime-lessonless-malformed-run-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $malformedRunRefusal = $error;
}
dzn_intro_assert($malformedRunRefusal !== null && $malformedRunRefusal->getMessage() === 'finance_reconciliation_evidence_provenance_missing', 'an exact exception whose originating batch run result is malformed must fail provenance even when a later valid run is selected');
$wpdb->update($p . 'finance_statement_batch_runs', array('result_json' => $originResult), array('id' => $batchRunId));
$wpdb->delete($p . 'finance_statement_batch_runs', array('id' => $unrelatedBatchId));
$missingEvidenceException = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d", $lessonlessExceptionId));
dzn_intro_assert($missingEvidenceException !== null && (string) $missingEvidenceException->state === 'open', 'all provenance failures must leave the exact exception open');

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

// Multi-period provenance: this exact exception was observed by two additional strict snapshot-gap
// batch runs. Each occurrence has its exact command-derived audit row and durable batch identity;
// resolution must validate every originating period, not only the selected one.
$earlierStart = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
$earlierEnd = gmdate('Y-m-d H:i:s', time() - 2 * 86400 + 1800);
$earlierPeriodStart = gmdate('Y-m-d H:i:s', strtotime($earlierStart . ' UTC') - 3600);
$earlierPeriodEnd = gmdate('Y-m-d H:i:s', strtotime($earlierStart . ' UTC') + 3600);
$secondStarted = gmdate('Y-m-d H:i:s', time() - 1300);
$secondCommandAt = gmdate('Y-m-d H:i:s', time() - 1295);
$secondCompleted = gmdate('Y-m-d H:i:s', time() - 1290);
$earlierBatchId = $insertBatch('1405-08', $earlierPeriodStart, $earlierPeriodEnd, array(array('teacher_id' => $reconTeacherId, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)), $secondStarted, $secondCompleted, 'draft_only', 'persian_month:1405-08:runtime-earlier');
$secondCommand = $insertRefusalCommandForRun($earlierBatchId, $reconTeacherId, $secondCommandAt);
$recordExceptionOccurrence($lessonlessExceptionId, $secondCommand, $reconTeacherId, $secondCommandAt);
$thirdStart = gmdate('Y-m-d H:i:s', time() - 3 * 86400);
$thirdEnd = gmdate('Y-m-d H:i:s', time() - 3 * 86400 + 1800);
$thirdPeriodStart = gmdate('Y-m-d H:i:s', strtotime($thirdStart . ' UTC') - 3600);
$thirdPeriodEnd = gmdate('Y-m-d H:i:s', strtotime($thirdStart . ' UTC') + 3600);
$thirdStarted = gmdate('Y-m-d H:i:s', time() - 1100);
$thirdCommandAt = gmdate('Y-m-d H:i:s', time() - 1095);
$thirdCompleted = gmdate('Y-m-d H:i:s', time() - 1090);
$thirdBatchId = $insertBatch('1405-07', $thirdPeriodStart, $thirdPeriodEnd, array(array('teacher_id' => $reconTeacherId, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)), $thirdStarted, $thirdCompleted, 'draft_only', 'persian_month:1405-07:runtime-third');
$thirdCommand = $insertRefusalCommandForRun($thirdBatchId, $reconTeacherId, $thirdCommandAt);
$recordExceptionOccurrence($lessonlessExceptionId, $thirdCommand, $reconTeacherId, $thirdCommandAt);
$earlierLessonId = $createHistoricalLegacyIntro($reconTeacherId, $earlierStart, $earlierEnd);
$thirdLessonId = $createHistoricalLegacyIntro($reconTeacherId, $thirdStart, $thirdEnd);

// Missing non-first occurrence command/audit must not be silently omitted while other periods are clean.
$secondAuditKey = \Delnavazan\Platform\Core\Application\Finance\FinanceIdempotency::auditKey((string) $secondCommand->command_key_digest, 'finance_exceptions', $lessonlessExceptionId);
$secondAuditId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}platform_audit_events WHERE idempotency_key=%s", $secondAuditKey));
dzn_intro_assert($secondAuditId > 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT occurrence_count FROM {$p}finance_exceptions WHERE id=%d", $lessonlessExceptionId)) === 3, 'the three-period fixture must link three exact occurrences');
$wpdb->update($p . 'finance_statement_commands', array('command_key_digest' => hash('sha256', 'hidden-second-command-' . bin2hex(random_bytes(6)))), array('id' => (int) $secondCommand->id));
$missingNonFirstCommand = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Missing second command', 'evidence_batch_run_id' => $batchRunId), 'runtime-lessonless-missing-second-command-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $missingNonFirstCommand = $error;
}
dzn_intro_assert($missingNonFirstCommand !== null && $missingNonFirstCommand->getMessage() === 'finance_reconciliation_evidence_provenance_missing', 'a missing non-first occurrence command must fail complete occurrence provenance');
$wpdb->update($p . 'finance_statement_commands', array('command_key_digest' => (string) $secondCommand->command_key_digest), array('id' => (int) $secondCommand->id));
$wpdb->update($p . 'platform_audit_events', array('aggregate_id' => 888888), array('id' => $secondAuditId));
$missingNonFirstAudit = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Missing second audit', 'evidence_batch_run_id' => $batchRunId), 'runtime-lessonless-missing-second-audit-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $missingNonFirstAudit = $error;
}
dzn_intro_assert($missingNonFirstAudit !== null && $missingNonFirstAudit->getMessage() === 'finance_reconciliation_evidence_provenance_missing', 'a missing non-first occurrence audit link must fail complete occurrence provenance');
$wpdb->update($p . 'platform_audit_events', array('aggregate_id' => $lessonlessExceptionId), array('id' => $secondAuditId));

$multiPeriodRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Earlier affected period still missing', 'evidence_batch_run_id' => $batchRunId), 'runtime-lessonless-multiperiod-missing-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $multiPeriodRefusal = $error;
}
dzn_intro_assert($multiPeriodRefusal !== null && $multiPeriodRefusal->getMessage() === 'finance_reconciliation_evidence_missing', 'lessonless resolution must validate every affected period, not only the selected batch period');
$earlierCapture = (new LessonFinanceOrchestrationService())->retryCapture($earlierLessonId);
dzn_intro_assert($earlierCapture['state'] === 'captured' && (int) ($earlierCapture['snapshot_id'] ?? 0) > 0, 'the earlier affected period Lesson must be capturable: ' . json_encode($earlierCapture));
$thirdMissingRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Third affected period still missing', 'evidence_batch_run_id' => $batchRunId), 'runtime-lessonless-third-missing-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $thirdMissingRefusal = $error;
}
dzn_intro_assert($thirdMissingRefusal !== null && $thirdMissingRefusal->getMessage() === 'finance_reconciliation_evidence_missing', 'lessonless resolution must still validate the remaining affected period');
$thirdCapture = (new LessonFinanceOrchestrationService())->retryCapture($thirdLessonId);
dzn_intro_assert($thirdCapture['state'] === 'captured' && (int) ($thirdCapture['snapshot_id'] ?? 0) > 0, 'the third affected period Lesson must be capturable: ' . json_encode($thirdCapture));

// CM-05 P1: an unreadable effective snapshot correction must fail closed, not fall back to the
// intact base snapshot and accept a clean-looking preview.
$reconSnapshotRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $reconLessonId));
dzn_intro_assert($reconSnapshotRow !== null, 'effective-correction fixture snapshot missing');
$correctionValues = array(
    'snapshot_id' => (int) $reconSnapshotRow->id, 'lesson_id' => $reconLessonId,
    'corrected_rate_id' => (int) $reconSnapshotRow->rate_id, 'corrected_rate_version' => (int) $reconSnapshotRow->rate_version,
    'corrected_rate_amount_minor' => (int) $reconSnapshotRow->rate_amount_minor,
    'corrected_currency' => (string) $reconSnapshotRow->currency,
    'corrected_derived_amount_minor' => (int) $reconSnapshotRow->derived_amount_minor,
    'intro_policy_key' => $reconSnapshotRow->intro_policy_key === null ? null : (string) $reconSnapshotRow->intro_policy_key,
    'intro_policy_version' => $reconSnapshotRow->intro_policy_version === null ? null : (int) $reconSnapshotRow->intro_policy_version,
    'prior_snapshot_digest' => (string) $reconSnapshotRow->derivation_digest,
);
$correctionInserted = $wpdb->insert($p . 'finance_snapshot_corrections', array(
    'snapshot_id' => (int) $reconSnapshotRow->id, 'lesson_id' => $reconLessonId,
    'correction_sequence' => 1, 'applicable_slot' => 1,
    'corrected_rate_id' => $correctionValues['corrected_rate_id'], 'corrected_rate_version' => $correctionValues['corrected_rate_version'],
    'corrected_rate_amount_minor' => $correctionValues['corrected_rate_amount_minor'], 'corrected_currency' => $correctionValues['corrected_currency'],
    'corrected_derived_amount_minor' => $correctionValues['corrected_derived_amount_minor'],
    'intro_policy_key' => $correctionValues['intro_policy_key'], 'intro_policy_version' => $correctionValues['intro_policy_version'],
    'prior_snapshot_digest' => $correctionValues['prior_snapshot_digest'],
    'derivation_digest' => FinanceSupport::digest(\Delnavazan\Platform\Core\Application\Finance\FinanceRule::CORRECTION_DIGEST_FIELDS, $correctionValues),
    'reason_code' => 'operator_decision', 'note' => 'Synthetic valid applicable correction for read-failure proof',
    'evidence_channel' => 'staff_record', 'evidence_reference_digest' => hash('sha256', 'runtime-cm-effective-correction'),
    'evidence_at' => $now, 'superseded_at' => null, 'superseded_by_correction_id' => null,
    'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1,
));
dzn_intro_assert($correctionInserted === 1, 'valid applicable correction fixture insert failed: ' . $wpdb->last_error);
$correctionIdForFailure = (int) $wpdb->insert_id;
$lessonlessRealWpdb = $wpdb;
$GLOBALS['wpdb'] = $swapWpdb('fail_correction_once');
$correctionCliFailure = null;
try {
    $reconciliation->lessonlessEvidence($lessonlessExceptionId, $batchRunId, $now);
} catch (\InvalidArgumentException $error) {
    $correctionCliFailure = $error;
} finally {
    $GLOBALS['wpdb'] = $lessonlessRealWpdb;
    $wpdb = $lessonlessRealWpdb;
}
dzn_intro_assert($correctionCliFailure !== null && $correctionCliFailure->getMessage() === 'finance_reconciliation_evidence_unavailable', 'the read-only validator must refuse when the effective snapshot correction cannot be read: ' . ($correctionCliFailure?->getMessage() ?? 'no refusal'));
$GLOBALS['wpdb'] = $swapWpdb('fail_correction_once');
$correctionResolveFailure = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Correction read failure', 'evidence_batch_run_id' => $batchRunId), 'runtime-correction-read-failure-' . bin2hex(random_bytes(4)));
} catch (\Throwable $error) {
    $correctionResolveFailure = $error;
} finally {
    $GLOBALS['wpdb'] = $lessonlessRealWpdb;
    $wpdb = $lessonlessRealWpdb;
}
dzn_intro_assert($correctionResolveFailure !== null && $correctionResolveFailure->getMessage() === 'finance_reconciliation_evidence_unavailable', 'resolution must refuse when the effective snapshot correction cannot be read: ' . ($correctionResolveFailure?->getMessage() ?? 'no refusal'));
$correctionFailureException = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d", $lessonlessExceptionId));
dzn_intro_assert($correctionFailureException !== null && (string) $correctionFailureException->state === 'open' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='lessonless_resolution_evidence'", $lessonlessExceptionId)) === 0, 'a correction read failure must leave the exception open and write no resolution evidence');
$wpdb->delete($p . 'finance_snapshot_corrections', array('id' => $correctionIdForFailure));

// CM-05 P1: seed a separate real payable Lesson with a committed nonzero golden-hour bonus
// before capture, assert the healthy preview includes it, then fail the detail read and prove
// both report and resolution fail closed instead of falling back to base-only pay.
$goldenLessonStart = gmdate('Y-m-d H:i:s', strtotime($historicalStart . ' UTC') - 3000);
$goldenLessonEnd = gmdate('Y-m-d H:i:s', strtotime($goldenLessonStart . ' UTC') + 1800);
$goldenLessonId = $createHistoricalLegacyIntro($reconTeacherId, $goldenLessonStart, $goldenLessonEnd);
$goldenPolicy = (new \Delnavazan\Platform\Core\Application\Finance\GoldenHourPolicyService())->save(\Delnavazan\Platform\Core\Application\Finance\GoldenHourRule::GLOBAL_IRAN_KEY, array(
    'enabled' => '1', 'timezone' => 'Asia/Tehran', 'weekdays' => array(1, 2, 3, 4, 5, 6, 7),
    'periods' => array(array('start' => '00:00', 'end' => '23:59')), 'bonus_percentage' => '20',
    'effective_from' => gmdate('Y-m-d H:i:s', strtotime($historicalStart . ' UTC') - 86400),
    'effective_until' => '',
));
dzn_intro_assert(!empty($goldenPolicy['saved']) && (int) ($goldenPolicy['bonus_basis_points'] ?? 0) === 2000, 'real golden-hour policy fixture save failed');
$goldenCapture = (new LessonFinanceOrchestrationService())->retryCapture($goldenLessonId);
dzn_intro_assert(($goldenCapture['state'] ?? '') === 'captured' && (int) ($goldenCapture['snapshot_id'] ?? 0) > 0, 'real payable bonus Lesson capture failed: ' . json_encode($goldenCapture));
$goldenSnapshotRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $goldenLessonId));
$goldenDetail = $goldenSnapshotRow !== null ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_golden_hour_details WHERE snapshot_id=%d AND snapshot_correction_id=0", (int) $goldenSnapshotRow->id)) : null;
dzn_intro_assert($goldenSnapshotRow !== null && $goldenDetail !== null && (int) $goldenDetail->total_bonus_minor > 0 && (int) $goldenDetail->committed_total_minor === (int) $goldenSnapshotRow->derived_amount_minor + (int) $goldenDetail->total_bonus_minor, 'real capture must commit a nonzero golden-hour bonus detail');
$goldenOverride = (new LessonPayabilityService())->override($goldenLessonId, 'payable', 'operator_decision', array(
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-cm-golden-payable-' . $goldenLessonId, 'evidence_at' => $now,
), 'runtime-cm-golden-override-' . $goldenLessonId . '-' . bin2hex(random_bytes(4)));
dzn_intro_assert(($goldenOverride['disposition'] ?? '') === 'payable' && (int) ($goldenOverride['override_id'] ?? 0) > 0, 'payable override fixture for golden-hour read-failure proof failed');
$healthyPreview = (new \Delnavazan\Platform\Core\Application\Finance\TeacherStatementService())->previewPeriod($reconTeacherId, $periodStart, $periodEnd);
$healthyGoldenLine = null;
foreach ((array) $healthyPreview['lines'] as $previewLine) if ((int) ($previewLine['lesson_id'] ?? 0) === $goldenLessonId) $healthyGoldenLine = $previewLine;
dzn_intro_assert($healthyGoldenLine !== null && (int) ($healthyGoldenLine['bonus_minor'] ?? 0) > 0 && (int) ($healthyPreview['payable_lessons'] ?? 0) >= 1, 'healthy preview must include the committed nonzero bonus for the payable Lesson: ' . json_encode($healthyGoldenLine));
$GLOBALS['wpdb'] = $swapWpdb('fail_golden_once');
$goldenCliFailure = null;
try {
    $reconciliation->lessonlessEvidence($lessonlessExceptionId, $batchRunId, $now);
} catch (\InvalidArgumentException $error) {
    $goldenCliFailure = $error;
} finally {
    $GLOBALS['wpdb'] = $lessonlessRealWpdb;
    $wpdb = $lessonlessRealWpdb;
}
dzn_intro_assert($goldenCliFailure !== null && $goldenCliFailure->getMessage() === 'finance_reconciliation_evidence_unavailable', 'the read-only validator must refuse when a committed golden-hour bonus detail cannot be read: ' . ($goldenCliFailure?->getMessage() ?? 'no refusal'));
$GLOBALS['wpdb'] = $swapWpdb('fail_golden_once');
$goldenResolveFailure = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => 'Golden detail read failure', 'evidence_batch_run_id' => $batchRunId), 'runtime-golden-read-failure-' . bin2hex(random_bytes(4)));
} catch (\Throwable $error) {
    $goldenResolveFailure = $error;
} finally {
    $GLOBALS['wpdb'] = $lessonlessRealWpdb;
    $wpdb = $lessonlessRealWpdb;
}
dzn_intro_assert($goldenResolveFailure !== null && $goldenResolveFailure->getMessage() === 'finance_reconciliation_evidence_unavailable', 'resolution must refuse when a committed golden-hour bonus detail cannot be read: ' . ($goldenResolveFailure?->getMessage() ?? 'no refusal'));
$goldenFailureException = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d", $lessonlessExceptionId));
dzn_intro_assert($goldenFailureException !== null && (string) $goldenFailureException->state === 'open' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='lessonless_resolution_evidence'", $lessonlessExceptionId)) === 0, 'a golden-hour detail read failure must leave the exception open and write no resolution evidence');

// Orphan occurrence creation/refusal remains valid; run keyless report before any resolution so the
// exact main exception stays open for both missing-material refusal and provisioned-key validation.
$savedSecretKey = get_site_option('secret_key');
if (!is_string($savedSecretKey) || $savedSecretKey === '') {
    FinanceSupport::key('runtime-finance-key-material-ensure');
    $savedSecretKey = get_site_option('secret_key');
}
dzn_intro_assert(is_string($savedSecretKey) && $savedSecretKey !== '', 'Finance runtime must have provisioned custom-scheme key material before the keyless proof');
$saltOptionNames = "'secret_key','_wp_salt_finance_v1','auth_key','auth_salt','secure_auth_key','secure_auth_salt','logged_in_key','logged_in_salt','nonce_key','nonce_salt'";
$saltOptionMap = static function (array $rows): array {
    $map = array();
    foreach ($rows as $row) $map[(string) $row['option_name']] = (string) $row['option_value'];
    ksort($map, SORT_STRING);
    return $map;
};
$saltOptionsBefore = $wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN ({$saltOptionNames}) ORDER BY option_name", ARRAY_A);
$expectedOptionsWithoutSecret = $saltOptionMap((array) $saltOptionsBefore);
unset($expectedOptionsWithoutSecret['secret_key']);
$expectedOptionsWithoutSecret = $saltOptionMap(array_map(static fn(string $name, string $value): array => array('option_name' => $name, 'option_value' => $value), array_keys($expectedOptionsWithoutSecret), array_values($expectedOptionsWithoutSecret)));
delete_site_option('secret_key');
dzn_intro_assert(get_site_option('secret_key') === false, 'keyless fixture must remove the existing secret_key option');
$runKeylessHelper = static function (string $exceptionRef, string $batchRef) use ($raceDir): array {
    $baseEnv = getenv();
    if (!is_array($baseEnv)) $baseEnv = array();
    $env = array_merge($baseEnv, array(
        'DZN_WP_ROOT' => ABSPATH,
        'DZN_CM_KEYLESS_ACTION' => 'lessonless_report',
        'DZN_CM_KEYLESS_EXCEPTION' => $exceptionRef,
        'DZN_CM_KEYLESS_BATCH_RUN' => $batchRef,
    ));
    $process = proc_open(array(PHP_BINARY, __DIR__ . '/finance-cm-keyless-cli-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
    if (!is_resource($process)) throw new RuntimeException('Failed to start Finance CM keyless helper');
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $decoded = json_decode(trim($stdout), true);
    if (!is_array($decoded)) throw new RuntimeException('Finance CM keyless helper returned invalid output: ' . $stdout . ' stderr=' . $stderr . ' exit=' . $exit);
    if ($exit !== 0 || empty($decoded['ok'])) throw new RuntimeException('Finance CM keyless helper failed: ' . json_encode($decoded) . ' stderr=' . $stderr);
    return $decoded;
};
$keylessRefusal = $runKeylessHelper((string) $lessonlessExceptionId, (string) $batchRunId);
dzn_intro_assert(($keylessRefusal['result'] ?? '') === 'refused' && ($keylessRefusal['message'] ?? '') === 'finance_reconciliation_evidence_unavailable' && ($keylessRefusal['secret_key_present'] ?? true) === false, 'fresh-process read-only report with missing Finance key material must refuse cleanly: ' . json_encode($keylessRefusal));
$saltOptionsAfterRefusal = $wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN ({$saltOptionNames}) ORDER BY option_name", ARRAY_A);
dzn_intro_assert($saltOptionMap((array) $saltOptionsAfterRefusal) === $expectedOptionsWithoutSecret && get_site_option('secret_key') === false, 'keyless refusal must not initialize or persist fallback key material or alter salt options');
update_site_option('secret_key', '0');
$expectedOptionsUnusable = $expectedOptionsWithoutSecret; $expectedOptionsUnusable['secret_key'] = '0'; ksort($expectedOptionsUnusable, SORT_STRING);
$saltOptionsBeforeUnusable = $wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN ({$saltOptionNames}) ORDER BY option_name", ARRAY_A);
dzn_intro_assert($saltOptionMap((array) $saltOptionsBeforeUnusable) === $expectedOptionsUnusable, 'unusable key fixture must store the exact secret_key=0 option row');
$unusableRefusal = $runKeylessHelper((string) $lessonlessExceptionId, (string) $batchRunId);
dzn_intro_assert(($unusableRefusal['result'] ?? '') === 'refused' && ($unusableRefusal['message'] ?? '') === 'finance_reconciliation_evidence_unavailable' && ($unusableRefusal['secret_key_present'] ?? false) === true && ($unusableRefusal['secret_key_usable'] ?? true) === false, 'fresh-process report with unusable secret_key=0 must refuse cleanly: ' . json_encode($unusableRefusal));
$saltOptionsAfterUnusable = $wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN ({$saltOptionNames}) ORDER BY option_name", ARRAY_A);
dzn_intro_assert($saltOptionMap((array) $saltOptionsAfterUnusable) === $saltOptionMap((array) $saltOptionsBeforeUnusable) && get_site_option('secret_key') === '0', 'unusable key refusal must not replace or persist key material or alter salt options');
update_site_option('secret_key', $savedSecretKey);
$serviceEvidence = $reconciliation->lessonlessEvidence($lessonlessExceptionId, $batchRunId, $now);
$keylessAccepted = $runKeylessHelper((string) $lessonlessExceptionId, (string) $batchRunId);
dzn_intro_assert(($keylessAccepted['result'] ?? '') === 'accepted' && ($keylessAccepted['digest'] ?? '') === (string) $serviceEvidence['evidence_digest'] && ($keylessAccepted['secret_key_present'] ?? false) === true && ($keylessAccepted['secret_key_usable'] ?? false) === true, 'fresh-process report with provisioned key material must validate existing digests unchanged: ' . json_encode($keylessAccepted));
dzn_intro_assert(count((array) $serviceEvidence['affected_periods']) === 3 && strlen((string) $serviceEvidence['evidence_digest']) === 64, 'exact-exception evidence must cover all three affected periods with a full digest');
$evidenceCli = new \Delnavazan\Platform\Admin\Cli\FinanceRecoveryCommand();
$evidenceCli->lessonless_evidence(array((string) $lessonlessExceptionId, (string) $batchRunId), array());
$longPersianNote = str_repeat('یادداشت طولانی فارسی برای اثبات برش امن ', 20);
$lessonlessResolvedKey = 'runtime-lessonless-resolved-' . bin2hex(random_bytes(4));
$resolvedLessonless = $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => $longPersianNote, 'evidence_batch_run_id' => $batchRunId), $lessonlessResolvedKey);
dzn_intro_assert((string) ($resolvedLessonless['state'] ?? '') === 'resolved', 'a clean completed batch period preview across all affected periods must allow resolving the lessonless snapshot exception');
$replayedLessonless = $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => $longPersianNote, 'evidence_batch_run_id' => $batchRunId), $lessonlessResolvedKey);
dzn_intro_assert(($replayedLessonless['idempotent'] ?? false) === true && (int) ($replayedLessonless['exception_id'] ?? 0) === $lessonlessExceptionId, 'replaying the same lessonless resolution command must converge on its durable evidence');
$resolvedRow = $wpdb->get_row($wpdb->prepare("SELECT state,resolution_note,resolved_by FROM {$p}finance_exceptions WHERE id=%d", $lessonlessExceptionId));
$expectedEvidenceSuffix = '[batch_run=' . $batchRunId . ';periods=3;evidence=' . substr((string) $serviceEvidence['evidence_digest'], 0, 16) . ']';
dzn_intro_assert($resolvedRow !== null && (string) $resolvedRow->state === 'resolved' && mb_check_encoding((string) $resolvedRow->resolution_note, 'UTF-8') && mb_strlen((string) $resolvedRow->resolution_note) <= 190 && str_ends_with((string) $resolvedRow->resolution_note, $expectedEvidenceSuffix), 'the lessonless resolution note must keep the complete evidence suffix and valid UTF-8 for long Persian notes: ' . (string) ($resolvedRow->resolution_note ?? ''));
$resolvedAudit = $wpdb->get_row($wpdb->prepare("SELECT safe_detail FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='resolve_exception' ORDER BY id DESC LIMIT 1", $lessonlessExceptionId));
dzn_intro_assert($resolvedAudit !== null && str_contains((string) $resolvedAudit->safe_detail, 'batch_run=' . $batchRunId) && str_contains((string) $resolvedAudit->safe_detail, 'periods=3') && str_contains((string) $resolvedAudit->safe_detail, 'evidence_digest=' . (string) $serviceEvidence['evidence_digest']), 'the bounded audit sentence must carry the full evidence digest and complete count without truncation');
$durableEvidence = $wpdb->get_row($wpdb->prepare("SELECT id,safe_detail FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='lessonless_resolution_evidence' ORDER BY id DESC LIMIT 1", $lessonlessExceptionId));
$durableDecoded = $durableEvidence ? json_decode((string) $durableEvidence->safe_detail, true) : null;
dzn_intro_assert(is_array($durableDecoded) && (int) ($durableDecoded['exception_id'] ?? 0) === $lessonlessExceptionId && (int) ($durableDecoded['batch_run_id'] ?? 0) === $batchRunId && (string) ($durableDecoded['evidence_digest'] ?? '') === (string) $serviceEvidence['evidence_digest'] && count((array) ($durableDecoded['periods'] ?? array())) === 3, 'the durable evidence row must retain the full digest and complete period set independently of the bounded note and audit sentence');

// Replay integrity: tampering stored periods while leaving the digest string unchanged must refuse
// replay without writing another resolution command or durable evidence row.
$originalEvidenceJson = (string) $durableEvidence->safe_detail;
$tamperedEvidence = $durableDecoded;
array_pop($tamperedEvidence['periods']);
$wpdb->update($p . 'platform_audit_events', array('safe_detail' => json_encode($tamperedEvidence, JSON_UNESCAPED_SLASHES)), array('id' => (int) $durableEvidence->id));
$resolutionCommandsBeforeTamper = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_reconciliation_commands WHERE exception_id=%d", $lessonlessExceptionId));
$tamperRefusal = null;
try {
    $reconciliation->resolveException($lessonlessExceptionId, array('resolution_note' => $longPersianNote, 'evidence_batch_run_id' => $batchRunId), $lessonlessResolvedKey);
} catch (\Throwable $error) {
    $tamperRefusal = $error;
}
dzn_intro_assert($tamperRefusal !== null && trim($tamperRefusal->getMessage()) === 'command_replay_conflict', 'replay must refuse when stored period evidence no longer reproduces its digest: ' . ($tamperRefusal?->getMessage() ?? 'no refusal'));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='lessonless_resolution_evidence'", $lessonlessExceptionId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_reconciliation_commands WHERE exception_id=%d", $lessonlessExceptionId)) === $resolutionCommandsBeforeTamper, 'tampered replay refusal must not write another resolution command or durable evidence row');
$wpdb->update($p . 'platform_audit_events', array('safe_detail' => $originalEvidenceJson), array('id' => (int) $durableEvidence->id));

// Exercise the real manual-draft producer crossing a clock tick: the batch row is recorded after
// the commands execute, yet durable batch command identity and canonical period still bind them.
$tzPolicyCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}finance_policies WHERE policy_key='FINANCE_STATEMENT_TIMEZONE'");
if ($tzPolicyCount === 0) {
    (new \Delnavazan\Platform\Core\Application\Finance\FinancePolicyService())->record('FINANCE_STATEMENT_TIMEZONE', array(
        'policy_value' => 'UTC', 'value_type' => 'timezone',
        'effective_from' => gmdate('Y-m-d H:i:s', time() - 7200),
        'evidence_channel' => 'staff_record', 'evidence_reference' => 'runtime-cm-manual-tz',
        'evidence_at' => $now,
    ), 'runtime-cm-manual-tz-' . bin2hex(random_bytes(4)));
}
$manualTeacher = $wpdb->insert($p . 'teachers', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'status' => 'active',
    'display_name' => 'Synthetic Finance Manual Producer Teacher',
    'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
));
dzn_intro_assert($manualTeacher === 1, 'manual producer teacher fixture insert failed: ' . $wpdb->last_error);
$manualTeacherId = (int) $wpdb->insert_id;
$manualRate = $wpdb->insert($p . 'finance_teacher_rates', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'teacher_id' => $manualTeacherId,
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'compensation_basis' => 'per_session',
    'amount_minor' => 4000, 'currency' => 'AUD',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 5 * 86400), 'effective_until' => null,
    'status' => 'active', 'reason_code' => null, 'evidence_channel' => 'authenticated_platform',
    'evidence_reference_digest' => hash('sha256', 'finance-intro-runtime-manual-rate'),
    'evidence_at' => $now, 'rate_version' => 1, 'active_slot' => 1,
    'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1, 'updated_at' => $now,
));
dzn_intro_assert($manualRate === 1, 'manual producer rate fixture insert failed: ' . $wpdb->last_error);
$manualLessonStart = gmdate('Y-m-d H:i:s', time() - 4 * 86400);
$manualLessonEnd = gmdate('Y-m-d H:i:s', time() - 4 * 86400 + 1800);
$manualLessonId = $createHistoricalLegacyIntro($manualTeacherId, $manualLessonStart, $manualLessonEnd);
$manualPeriodStart = gmdate('Y-m-d H:i:s', strtotime($manualLessonStart . ' UTC') - 3600);
$manualPeriodEnd = gmdate('Y-m-d H:i:s', strtotime($manualLessonStart . ' UTC') + 3600);
$manualPeriod = array(
    'month' => substr($manualLessonStart, 0, 7), 'period_key' => 'manual-evidence:' . bin2hex(random_bytes(4)),
    'period_label' => 'Manual evidence period', 'calendar' => 'custom',
    'timezone' => 'UTC', 'statement_timezone' => 'UTC', 'timezone_policy_version' => 1,
    'period_start' => $manualPeriodStart, 'period_end' => $manualPeriodEnd,
);
$manualCommandKey = 'runtime-manual-producer-' . bin2hex(random_bytes(4));
$manualTrigger = 'dzn_cm_manual_' . bin2hex(random_bytes(4));
$manualTriggerSql = "CREATE TRIGGER `{$manualTrigger}` BEFORE INSERT ON `{$p}finance_statement_commands` FOR EACH ROW SET @dzn_cm_sleep = IF(NEW.teacher_id = " . (int) $manualTeacherId . " AND NEW.reason_code = 'snapshot_missing_for_lesson', SLEEP(2), 0)";
dzn_intro_assert($wpdb->query($manualTriggerSql) !== false, 'manual producer timing trigger creation failed: ' . $wpdb->last_error);
$manualFailTrigger = 'dzn_cm_fail_' . bin2hex(random_bytes(4));
$manualFailTriggerSql = "CREATE TRIGGER `{$manualFailTrigger}` BEFORE INSERT ON `{$p}finance_statement_batch_runs` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated_batch_result_interrupt'";
dzn_intro_assert($wpdb->query($manualFailTriggerSql) !== false, 'manual producer interrupt trigger creation failed: ' . $wpdb->last_error);
$manualInterrupted = null;
$wpdb->suppress_errors(true);
try {
    (new \Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementBatchWorkflowService())->generateDrafts($manualPeriod, array($manualTeacherId), $manualCommandKey);
} catch (\Throwable $error) {
    $manualInterrupted = $error;
} finally {
    $wpdb->suppress_errors(false);
    $wpdb->query("DROP TRIGGER IF EXISTS `{$manualFailTrigger}`");
}
dzn_intro_assert($manualInterrupted !== null, 'interrupted manual draft batch must fail when the batch result row cannot be persisted');
$manualScopedBeforeRetry = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_exceptions WHERE teacher_id=%d AND lesson_id=%d AND reason_code='snapshot_missing_for_lesson' AND state='open' ORDER BY id DESC LIMIT 1", $manualTeacherId, $manualLessonId));
dzn_intro_assert($manualScopedBeforeRetry !== null && (int) $manualScopedBeforeRetry->occurrence_count === 1, 'the interrupted real draft batch must persist one lesson-scoped refusal occurrence before its batch row');
$manualScopedAuditBeforeRetry = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='snapshot_missing_for_lesson'", (int) $manualScopedBeforeRetry->id));
dzn_intro_assert($manualScopedAuditBeforeRetry === 1, 'the interrupted real draft batch refusal must persist one attributable audit occurrence');
$manualSecondActorId = wp_insert_user(array(
    'user_login' => 'dzn-cm-second-actor-' . bin2hex(random_bytes(4)),
    'user_pass' => wp_generate_password(24, true, true),
    'user_email' => 'dzn-cm-second-actor-' . bin2hex(random_bytes(4)) . '@example.invalid',
    'role' => 'administrator',
));
dzn_intro_assert(!is_wp_error($manualSecondActorId) && (int) $manualSecondActorId > 1, 'second authorized actor fixture creation failed');
$manualSecondActorId = (int) $manualSecondActorId;
$manualUpdateFailTrigger = 'dzn_cm_upd_' . bin2hex(random_bytes(4));
$manualUpdateFailSql = "CREATE TRIGGER `{$manualUpdateFailTrigger}` BEFORE UPDATE ON `{$p}finance_exceptions` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated_occurrence_update_failure'";
dzn_intro_assert($wpdb->query($manualUpdateFailSql) !== false, 'occurrence-update failure trigger creation failed: ' . $wpdb->last_error);
$manualRunKey = substr('manual_drafts:' . $manualPeriod['period_key'] . ':' . hash('sha256', trim($manualCommandKey)), 0, 96);
$manualDraftRawKey = 'manual-draft:' . $manualRunKey . ':draft:' . $manualTeacherId;
wp_set_current_user($manualSecondActorId);
$manualUpdateFailure = null;
$manualLastSeenBeforeFault = (string) $manualScopedBeforeRetry->last_seen_at;
try {
    (new \Delnavazan\Platform\Core\Application\Finance\TeacherStatementService())->draft($manualTeacherId, $manualPeriodStart, $manualPeriodEnd, $manualDraftRawKey);
} catch (\Throwable $error) {
    $manualUpdateFailure = $error;
} finally {
    $wpdb->query("DROP TRIGGER IF EXISTS `{$manualUpdateFailTrigger}`");
}
dzn_intro_assert($manualUpdateFailure !== null && str_contains($manualUpdateFailure->getMessage(), 'Finance exception occurrence update failed'), 'a failed exception counter update must throw and roll back the refusal transaction: ' . ($manualUpdateFailure?->getMessage() ?? 'no failure'));
$manualScopedAfterFault = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_exceptions WHERE id=%d", (int) $manualScopedBeforeRetry->id));
$manualScopedAuditAfterFault = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='snapshot_missing_for_lesson'", (int) $manualScopedBeforeRetry->id));
dzn_intro_assert($manualScopedAfterFault !== null && (int) $manualScopedAfterFault->occurrence_count === 1 && (string) $manualScopedAfterFault->last_seen_at === $manualLastSeenBeforeFault && $manualScopedAuditAfterFault === 1, 'a failed occurrence counter update must commit neither counter/timestamp change nor replay audit');
$manualDraftResult = null;
try {
    $manualDraftResult = (new \Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementBatchWorkflowService())->generateDrafts($manualPeriod, array($manualTeacherId), $manualCommandKey);
} finally {
    $wpdb->query("DROP TRIGGER IF EXISTS `{$manualTrigger}`");
}
$manualRunId = (int) ($manualDraftResult['run_id'] ?? 0);
$manualRun = $manualRunId > 0 ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_batch_runs WHERE id=%d", $manualRunId)) : null;
dzn_intro_assert($manualRun !== null && (string) $manualRun->mode === 'manual_drafts' && (string) $manualRun->state === 'completed', 'retried real manual draft producer must create one completed manual_drafts batch run');
$manualCommand = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_commands WHERE teacher_id=%d AND reason_code='snapshot_missing_for_lesson' ORDER BY id DESC LIMIT 1", $manualTeacherId));
dzn_intro_assert($manualCommand !== null && (string) $manualRun->started_at > (string) $manualCommand->created_at, 'manual producer command must precede the later-recorded batch row across a clock tick: run=' . (string) $manualRun->started_at . ' command=' . (string) ($manualCommand->created_at ?? ''));
dzn_intro_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_statement_commands WHERE teacher_id=%d AND reason_code='snapshot_missing_for_lesson'", $manualTeacherId)) === 1, 'the interrupted and retried manual draft must reuse one refused command');
$manualScopedAfterRetry = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_exceptions WHERE id=%d", (int) $manualScopedBeforeRetry->id));
$manualScopedAuditAfterRetry = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='snapshot_missing_for_lesson'", (int) $manualScopedBeforeRetry->id));
$manualScopedActors = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT actor_id FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='snapshot_missing_for_lesson' ORDER BY occurred_at,id", (int) $manualScopedBeforeRetry->id)));
$expectedManualScopedActors = array(1, $manualSecondActorId); sort($expectedManualScopedActors);
dzn_intro_assert($manualScopedAfterRetry !== null && (int) $manualScopedAfterRetry->occurrence_count === 2 && $manualScopedAuditAfterRetry === 2 && $manualScopedActors === $expectedManualScopedActors, 'the interrupted manual batch retry under a second authorized actor must keep occurrence_count and attributable audit occurrences coherent with both actors: ' . json_encode($manualScopedActors));
$manualReplayAt = gmdate('Y-m-d H:i:s');
dzn_intro_assert($manualReplayAt > (string) $manualCommand->created_at, 'manual replay occurrence timestamp must be later than the original refused command');
$manualReplayRowTemplate = array(
    'command_domain' => \Delnavazan\Platform\Core\Application\Finance\FinanceRule::DOMAIN,
    'operation' => 'draft',
    'command_key_digest' => (string) $manualCommand->command_key_digest,
    'command_payload_digest' => (string) $manualCommand->command_payload_digest,
    'teacher_id' => $manualTeacherId, 'statement_id' => null,
    'result_state' => \Delnavazan\Platform\Core\Application\Finance\FinanceRule::COMMAND_REFUSAL_STATE,
    'result_statement_id' => null, 'reason_code' => 'snapshot_missing_for_lesson', 'created_by' => 1,
);
$manualLockFor = static function (int $lockActor) use ($manualTeacherId): callable {
    return static function () use ($manualTeacherId, $lockActor): void { FinanceSupport::lockPolicyRootThenTeacher($manualTeacherId, $lockActor); };
};
FinanceSupport::commitRefusal($manualLockFor(1), 'finance_statement_commands', $manualReplayRowTemplate + array('created_at' => (string) $manualCommand->created_at), 'snapshot_missing_for_lesson', 'Synthetic manual legacy lessonless', array('teacher_id' => $manualTeacherId), 1, null);
$manualLessonlessRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_exceptions WHERE teacher_id=%d AND lesson_id IS NULL AND reason_code='snapshot_missing_for_lesson' AND state='open' ORDER BY id DESC LIMIT 1", $manualTeacherId));
dzn_intro_assert($manualLessonlessRow !== null && (int) $manualLessonlessRow->occurrence_count === 1, 'the first attributable manual-producer replay occurrence must create one lessonless exception occurrence');
$manualLessonlessId = (int) $manualLessonlessRow->id;
FinanceSupport::commitRefusal($manualLockFor($manualSecondActorId), 'finance_statement_commands', $manualReplayRowTemplate + array('created_at' => $manualReplayAt, 'created_by' => $manualSecondActorId), 'snapshot_missing_for_lesson', 'Synthetic manual legacy lessonless replay', array('teacher_id' => $manualTeacherId), $manualSecondActorId, null);
$manualLessonlessAfterReplay = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_exceptions WHERE id=%d", $manualLessonlessId));
$manualLessonlessAudits = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='snapshot_missing_for_lesson'", $manualLessonlessId));
$manualLessonlessActors = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT actor_id FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='snapshot_missing_for_lesson' ORDER BY occurred_at,id", $manualLessonlessId)));
$expectedManualLessonlessActors = array(1, $manualSecondActorId); sort($expectedManualLessonlessActors);
dzn_intro_assert($manualLessonlessAfterReplay !== null && (int) $manualLessonlessAfterReplay->occurrence_count === 2 && $manualLessonlessAudits === 2 && $manualLessonlessActors === $expectedManualLessonlessActors, 'the replayed refusal occurrence must be separately attributable, retain both actors and keep occurrence_count/audit count coherent: ' . json_encode($manualLessonlessActors));
wp_set_current_user(1);
$manualCapture = (new LessonFinanceOrchestrationService())->retryCapture($manualLessonId);
dzn_intro_assert($manualCapture['state'] === 'captured' && (int) ($manualCapture['snapshot_id'] ?? 0) > 0, 'manual producer Lesson snapshot recovery failed: ' . json_encode($manualCapture));
$manualResolved = $reconciliation->resolveException($manualLessonlessId, array('resolution_note' => 'Real manual producer exact evidence', 'evidence_batch_run_id' => $manualRunId), 'runtime-manual-resolved-' . bin2hex(random_bytes(4)));
dzn_intro_assert((string) ($manualResolved['state'] ?? '') === 'resolved', 'a real manual-draft producer command recorded after a clock tick with a coherent replay occurrence must resolve through durable batch command identity and period evidence');

// Out-of-order refusal commits: the later-started command commits before the earlier-started one;
// occurrence chronology is defined at the serialized write, so complete history stays provable.
$orderRunA = $insertBatch('1405-13', $manualPeriodStart, $manualPeriodEnd, array(array('teacher_id' => $manualTeacherId, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)), gmdate('Y-m-d H:i:s', time() - 1000), gmdate('Y-m-d H:i:s', time() - 990), 'draft_only', 'persian_month:1405-13:runtime-order-a');
$orderRunB = $insertBatch('1405-14', $manualPeriodStart, $manualPeriodEnd, array(array('teacher_id' => $manualTeacherId, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)), gmdate('Y-m-d H:i:s', time() - 1100), gmdate('Y-m-d H:i:s', time() - 1090), 'draft_only', 'persian_month:1405-14:runtime-order-b');
$orderLaterStart = gmdate('Y-m-d H:i:s', time() - 100);
$orderEarlierStart = gmdate('Y-m-d H:i:s', time() - 3600);
$orderCommandA = $insertRefusalCommandForRun($orderRunA, $manualTeacherId, $orderLaterStart);
$orderCommandB = $insertRefusalCommandForRun($orderRunB, $manualTeacherId, $orderEarlierStart);
$orderRow = static function (object $command) use ($manualTeacherId): array {
    return array(
        'command_domain' => \Delnavazan\Platform\Core\Application\Finance\FinanceRule::DOMAIN,
        'operation' => 'draft',
        'command_key_digest' => (string) $command->command_key_digest,
        'command_payload_digest' => (string) $command->command_payload_digest,
        'teacher_id' => $manualTeacherId, 'statement_id' => null,
        'result_state' => \Delnavazan\Platform\Core\Application\Finance\FinanceRule::COMMAND_REFUSAL_STATE,
        'result_statement_id' => null, 'reason_code' => 'snapshot_missing_for_lesson',
        'created_at' => (string) $command->created_at, 'created_by' => 1,
    );
};
// A (later start) commits first; B (earlier start) commits after it.
FinanceSupport::commitRefusal($manualLockFor(1), 'finance_statement_commands', $orderRow($orderCommandA), 'snapshot_missing_for_lesson', 'Synthetic out-of-order occurrence A', array('teacher_id' => $manualTeacherId), 1, null);
FinanceSupport::commitRefusal($manualLockFor(1), 'finance_statement_commands', $orderRow($orderCommandB), 'snapshot_missing_for_lesson', 'Synthetic out-of-order occurrence B', array('teacher_id' => $manualTeacherId), 1, null);
$orderExceptionRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_exceptions WHERE teacher_id=%d AND lesson_id IS NULL AND reason_code='snapshot_missing_for_lesson' AND state='open' ORDER BY id DESC LIMIT 1", $manualTeacherId));
dzn_intro_assert($orderExceptionRow !== null && (int) $orderExceptionRow->occurrence_count === 2, 'out-of-order refusal commits must create one coherent two-occurrence lessonless exception');
$orderAuditTimes = $wpdb->get_col($wpdb->prepare("SELECT occurred_at FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='snapshot_missing_for_lesson' ORDER BY occurred_at,id", (int) $orderExceptionRow->id));
$orderResolved = $reconciliation->resolveException((int) $orderExceptionRow->id, array('resolution_note' => 'Out-of-order serialized chronology', 'evidence_batch_run_id' => $orderRunA), 'runtime-out-of-order-' . bin2hex(random_bytes(4)));
dzn_intro_assert((string) ($orderResolved['state'] ?? '') === 'resolved' && count($orderAuditTimes) === 2 && (string) $orderAuditTimes[0] === (string) $orderExceptionRow->detected_at && (string) $orderAuditTimes[1] === (string) $orderExceptionRow->last_seen_at, 'complete refusal history must remain provable when an earlier-started command commits later; chronology must match actual audit timestamps');

// A fresh exact exception with no originating command/audit cannot be closed by a valid clean later
// batch run (active Lesson present), proving provenance rejection not emptiness.
$orphanAt = gmdate('Y-m-d H:i:s', time() - 1000);
$orphanExceptionId = FinanceSupport::exception('snapshot_missing_for_lesson', 'Synthetic orphan lessonless evidence exception', array('teacher_id' => $reconTeacherId), 1, $orphanAt, 'runtime-lessonless-orphan');
$orphanRunStarted = gmdate('Y-m-d H:i:s', time() - 1400);
$orphanRunEnd = gmdate('Y-m-d H:i:s', time() - 1390);
$orphanRunId = $insertBatch('1405-11', $laterPeriodStart, $laterPeriodEnd, array(array('teacher_id' => $reconTeacherId, 'state' => 'failed', 'reason' => 'snapshot_missing_for_lesson', 'missing_count' => 1)), $orphanRunStarted, $orphanRunEnd, 'draft_only', 'persian_month:1405-11:runtime-orphan');
$orphanRefusal = null;
try {
    $reconciliation->resolveException($orphanExceptionId, array('resolution_note' => 'Orphan exact exception', 'evidence_batch_run_id' => $orphanRunId), 'runtime-lessonless-orphan-' . bin2hex(random_bytes(4)));
} catch (\InvalidArgumentException $error) {
    $orphanRefusal = $error;
}
dzn_intro_assert($orphanRefusal !== null && $orphanRefusal->getMessage() === 'finance_reconciliation_evidence_provenance_missing', 'an exact exception with no retained originating refusal command must fail provenance even when a valid clean later run exists');
$orphanCliRefusal = null;
try {
    $reconciliation->lessonlessEvidence($orphanExceptionId, $orphanRunId, $now);
} catch (\InvalidArgumentException $error) {
    $orphanCliRefusal = $error;
}
dzn_intro_assert($orphanCliRefusal !== null && $orphanCliRefusal->getMessage() === 'finance_reconciliation_evidence_provenance_missing', 'the read-only CLI validator must enforce the same exact-exception provenance as resolution');
$orphanStillOpen = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d", $orphanExceptionId));
dzn_intro_assert($orphanStillOpen !== null && (string) $orphanStillOpen->state === 'open', 'a provenance-refused orphan exception must remain open');

echo "finance-intro-context-runtime: OK\n";
