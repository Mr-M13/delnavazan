<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * The canonical standard-class creation sequence used by both the Enrolment
 * workspace and the Academy quick action.
 *
 * The Lesson and Schedule authorities remain the only writers. This service only
 * composes the two calls in the reviewed order and reports a schedule refusal as a
 * partial success: the canonical Lesson is durable and stays visible so the operator
 * can choose another time instead of creating a duplicate class.
 */
final class CanonicalStandardClassCreationService {
    private const CAPABILITIES = array(
        'dzn_manage_canonical_lessons',
        'dzn_manage_canonical_lesson_schedules',
    );

    /**
     * @param array<string,mixed> $scheduleInput
     * @return array{lesson_id:int,scheduled:bool,created:bool,schedule_error?:string,schedule_error_class?:string}
     */
    public function create(int $termId, int $assignmentId, array $scheduleInput, string $idempotencyKey, string $evidenceReference, ?string $evidenceAt = null): array {
        foreach (self::CAPABILITIES as $capability) {
            if (!current_user_can($capability)) throw new \RuntimeException('Unauthorized');
        }
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') throw new \InvalidArgumentException('The form expired. Reload the Enrolments tab and try again.');
        if ($termId < 1 || $assignmentId < 1) {
            throw new \InvalidArgumentException('Choose an active Enrolment with a current Term and assigned Teacher');
        }
        $evidenceReference = trim($evidenceReference);
        if ($evidenceReference === '') $evidenceReference = 'manual-standard-class';
        $evidenceAt = trim((string) $evidenceAt);
        if ($evidenceAt === '') $evidenceAt = gmdate('Y-m-d H:i:s');
        $scheduleInput['evidence_at'] = $evidenceAt;

        $created = (new CanonicalLessonAuthorityService())->createStandard($termId, $assignmentId, array(
            'evidence_channel' => 'staff_record',
            'evidence_reference' => $evidenceReference,
            'evidence_at' => $evidenceAt,
        ), $idempotencyKey);
        $lessonId = (int) ($created['lesson_id'] ?? 0);
        if ($lessonId < 1) throw new \RuntimeException('The standard class was not created.');

        try {
            (new CanonicalLessonScheduleService())->schedule($lessonId, $assignmentId, array_merge($scheduleInput, array(
                'reason_code' => 'manual_standard_creation',
                'evidence_channel' => 'staff_record',
            )), $idempotencyKey . '-schedule');
        } catch (\Throwable $error) {
            return array(
                'lesson_id' => $lessonId,
                'scheduled' => false,
                'created' => !empty($created['created']),
                'schedule_error' => $error->getMessage(),
                'schedule_error_class' => get_class($error),
            );
        }
        return array(
            'lesson_id' => $lessonId,
            'scheduled' => true,
            'created' => !empty($created['created']),
        );
    }

    /**
     * A schedule refusal is reported after the canonical Lesson is already durable, so
     * it must never use the "nothing was changed" generic sentence. Known domain codes
     * get a precise operator phrase; unknown driver detail is not echoed.
     */
    public static function scheduleRefusalSentence(string $code): string {
        $code = trim($code);
        if ($code === '') return 'the schedule authority refused the requested time.';
        if (str_contains($code, ' ')) {
            return str_contains($code, ':')
                ? 'the schedule authority refused the requested time.'
                : rtrim($code, '.') . '.';
        }
        return match ($code) {
            'teacher_slot_conflict' => 'the Teacher already has a class at that time.',
            'student_slot_conflict' => 'the Student already has an overlapping booking.',
            'teacher_unavailable', 'teacher_not_available' => 'the Teacher is not available at that time.',
            'schedule_start_not_future' => 'the requested time is not in the future.',
            'stale_teacher_assignment' => 'the Teacher assignment changed.',
            'schedule_already_exists' => 'the class already has a schedule.',
            'schedule_unchanged' => 'the requested time is unchanged.',
            'term_not_current', 'enrolment_not_current' => 'the Term or enrolment is not current.',
            'lesson_suspended_under_bcp_001' => 'the class is protected by the active emergency academy suspension; reopen the suspension or record an individually authorised Teacher exemption before scheduling.',
            default => 'the schedule authority refused the requested time.',
        };
    }
}
