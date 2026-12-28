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

$createLegacyIntro = static function (string $status) use ($wpdb, $p, $teacherId, $courseId, $now): array {
    $start = gmdate('Y-m-d H:i:s', time() + 120);
    $end = gmdate('Y-m-d H:i:s', time() + 1920);
    $inserted = $wpdb->insert($p . 'lessons', array(
        'uid' => Identifier::uid(), 'reference_code' => null,
        'student_id' => 0, 'teacher_id' => $teacherId, 'course_id' => $courseId,
        'enrolment_id' => null, 'term_id' => null,
        'lesson_type' => 'introductory', 'record_model' => 'legacy_phase1', 'status' => $status,
        'sequence_number' => null, 'current_schedule_version_id' => null,
        'replacement_for_lesson_id' => null,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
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

echo "finance-intro-context-runtime: OK\n";
