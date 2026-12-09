<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * The Academy ledger's commands for one scheduled class inside a running enrolment.
 *
 * Each command reuses the canonical lesson authority: attendance is the recorded delivery
 * outcome, cancellation is the lifecycle authority after the schedule release, and a time
 * change is the canonical schedule revision. Nothing here invents a second attendance,
 * cancellation or scheduling path, and nothing here charges, refunds or deletes.
 */
final class AcademyClassCommandService {
    public const ABSENT_CAP = 'dzn_manage_canonical_lesson_delivery';
    public const CANCEL_CAP = 'dzn_manage_canonical_lessons';
    public const RESCHEDULE_CAP = 'dzn_manage_canonical_lesson_schedules';
    private const CANCEL_REASONS = array('academy_unavailable', 'student_cancelled', 'teacher_cancelled', 'attested_non_delivery');

    public static function canMarkAbsent(): bool {
        return current_user_can(self::ABSENT_CAP);
    }

    public static function canCancelClass(): bool {
        return current_user_can(self::CANCEL_CAP);
    }

    public static function canRescheduleClass(): bool {
        return current_user_can(self::RESCHEDULE_CAP);
    }

    /**
     * Record that the Student did not attend the class.
     *
     * This writes the canonical delivery outcome `student_no_show`; it does not complete,
     * cancel or reschedule the lesson, and it never moves money.
     *
     * @return array<string,mixed>
     */
    public function markAbsent(int $lessonId, string $lessonState, string $note): array {
        if (!current_user_can(self::ABSENT_CAP)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1) throw new \InvalidArgumentException('Choose a class first.');
        $note = trim($note);
        $result = (new CanonicalLessonDeliveryService())->record(
            $lessonId,
            $lessonState !== '' ? $lessonState : 'authorised',
            array(
                'outcome_code' => 'student_no_show',
                'reason_code' => 'administrator_attendance_review',
                'evidence_channel' => 'staff_record',
                'evidence_reference' => $note !== '' ? $note : 'academy-absent:' . $lessonId,
                'evidence_at' => gmdate('Y-m-d H:i:s'),
            ),
            'academy-absent:' . $lessonId . ':' . (int) get_current_user_id()
        );
        return $result + array(
            'message' => 'The class was recorded as absent for the Student. The lesson state, the replacement allowance and the financial history were not changed.',
        );
    }

    /**
     * Cancel one authorised class, releasing its occurrence first so both facts are audited.
     *
     * @return array<string,mixed>
     */
    public function cancelClass(int $lessonId, int $scheduleVersionId, string $reason, string $note): array {
        if (!current_user_can(self::CANCEL_CAP)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1) throw new \InvalidArgumentException('Choose a class first.');
        $reason = in_array($reason, self::CANCEL_REASONS, true) ? $reason : 'academy_unavailable';
        $note = trim($note);
        $reference = $note !== '' ? $note : 'academy-class-cancel:' . $lessonId;
        $at = gmdate('Y-m-d H:i:s');
        $key = 'academy-class-cancel:' . $lessonId . ':' . (int) get_current_user_id();
        if ($scheduleVersionId > 0) {
            (new CanonicalLessonScheduleService())->release($lessonId, array(
                'expected_schedule_version_id' => $scheduleVersionId,
                'reason_code' => 'class_cancelled',
                'evidence_channel' => 'staff_record',
                'evidence_reference' => $reference,
                'evidence_at' => $at,
            ), $key . ':release');
        }
        $result = (new CanonicalLessonAuthorityService())->cancel($lessonId, 'authorised', array(
            'reason_code' => $reason,
            'evidence_channel' => 'staff_record',
            'evidence_reference' => $reference,
            'evidence_at' => $at,
        ), $key);
        return $result + array(
            'message' => 'The class was cancelled. The schedule release, the audit, the attendance evidence, the replacement eligibility and the financial history are preserved.',
        );
    }

    /**
     * Move one authorised class to a new local time in any timezone.
     *
     * @return array<string,mixed>
     */
    public function rescheduleClass(int $lessonId, int $scheduleVersionId, int $assignmentId, string $localDate, string $localTime, string $timezone, string $note): array {
        if (!current_user_can(self::RESCHEDULE_CAP)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1) throw new \InvalidArgumentException('Choose a class first.');
        if ($scheduleVersionId < 1) throw new \InvalidArgumentException('stale_schedule_version');
        $time = trim($localTime);
        if (preg_match('/^\d{2}:\d{2}$/D', $time)) $time .= ':00';
        $note = trim($note);
        $key = 'academy-class-reschedule:' . $lessonId . ':' . $scheduleVersionId . ':' . hash('sha256', $localDate . '|' . $time . '|' . $timezone);
        $result = (new CanonicalLessonScheduleService())->revise($lessonId, $assignmentId, array(
            'expected_schedule_version_id' => $scheduleVersionId,
            'schedule_timezone' => $timezone,
            'local_wall_date' => $localDate,
            'local_wall_time' => $time,
            'reason_code' => 'operator_reschedule',
            'evidence_channel' => 'staff_record',
            'evidence_reference' => $note !== '' ? $note : 'academy-class-reschedule:' . $lessonId,
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        ), $key);
        return $result + array(
            'message' => 'The class was moved to the new time. The previous schedule version, the capacity claim and the provider projection follow the normal scheduling path.',
        );
    }
}
