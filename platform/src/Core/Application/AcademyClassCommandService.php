<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonScheduleRepository;

/**
 * The Academy ledger's commands for one scheduled class inside a running enrolment.
 *
 * Each command reuses the canonical lesson authority: attendance is the recorded delivery
 * outcome, cancellation is the lifecycle authority after the schedule release, a time change is
 * the canonical schedule revision, and an attendance change is the existing attendance-review
 * command. Nothing here invents a second attendance, cancellation or scheduling path, and nothing
 * here charges, refunds or deletes.
 */
final class AcademyClassCommandService {
    public const ABSENT_CAP = 'dzn_manage_canonical_lesson_delivery';
    public const CANCEL_CAP = 'dzn_manage_canonical_lessons';
    public const RESCHEDULE_CAP = 'dzn_manage_canonical_lesson_schedules';
    public const ATTENDANCE_CAP = AdminAttendanceConfirmationService::CAPABILITY;
    private const CANCEL_REASONS = array('academy_unavailable', 'student_cancelled', 'teacher_cancelled', 'attested_non_delivery');

    public static function canMarkAbsent(): bool {
        return current_user_can(self::ABSENT_CAP);
    }

    /**
     * Cancellation releases the applicable schedule version and then cancels the Lesson, so the
     * operator must hold both authorities. The UI and the command use this one predicate.
     */
    public static function canCancelClass(): bool {
        return current_user_can(self::CANCEL_CAP) && current_user_can(self::RESCHEDULE_CAP);
    }

    public static function canRescheduleClass(): bool {
        return current_user_can(self::RESCHEDULE_CAP);
    }

    public static function canChangeAttendance(): bool {
        return current_user_can(self::ATTENDANCE_CAP);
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
     * Change the recorded attendance through the existing attendance-review command.
     *
     * The Academy does not adjudicate attendance itself: it calls
     * AdminAttendanceConfirmationService::confirm(), which records explicit staff evidence and
     * applies the canonical settle_delivered decision. Only an operator holding the review
     * capability sees the button, and the command re-checks it.
     *
     * @return array<string,mixed>
     */
    public function changeAttendance(int $lessonId, int $scheduleVersionId, string $reference): array {
        if (!current_user_can(self::ATTENDANCE_CAP)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1 || $scheduleVersionId < 1) throw new \InvalidArgumentException('canonical_occurrence_required');
        $reference = trim($reference);
        if ($reference === '') throw new \InvalidArgumentException('attendance_evidence_reference_required');
        $key = 'academy-class-attendance:' . $lessonId . ':' . $scheduleVersionId . ':' . (int) get_current_user_id()
            . ':' . hash('sha256', $reference);
        // No observed_at is supplied: the authority uses the exact occurrence end, a stable
        // canonical fact, so a lost-response retry sends the same payload and replays.
        $result = (new AdminAttendanceConfirmationService())->confirm($lessonId, $scheduleVersionId, array(
            'evidence_reference' => $reference,
            'evidence_channel' => 'staff_record',
        ), $key);
        return $result + array(
            'message' => 'The class attendance was confirmed through the attendance-review authority. The attendance case, decision and audit evidence are preserved.',
        );
    }

    /**
     * Cancel one authorised class and release its occurrence as one durable fact.
     *
     * Both writes share one transaction: a failure in either half rolls back both, so a class is
     * never left released-but-authorised or cancelled with its capacity interval still open. A
     * retry with the same schedule version, reason, evidence reference and actor replays the
     * committed release and cancel commands, reusing the original evidence instant so a later
     * retry cannot conflict with the stored command payload. Changed inputs use a different key
     * and can never replay the first result.
     *
     * @return array<string,mixed>
     */
    public function cancelClass(int $lessonId, int $scheduleVersionId, string $reason, string $note): array {
        if (!current_user_can(self::CANCEL_CAP) || !current_user_can(self::RESCHEDULE_CAP)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1) throw new \InvalidArgumentException('Choose a class first.');
        if ($scheduleVersionId < 1) throw new \InvalidArgumentException('stale_schedule_version');
        $reason = in_array($reason, self::CANCEL_REASONS, true) ? $reason : 'academy_unavailable';
        $note = trim($note);
        $reference = $note !== '' ? $note : 'academy-class-cancel:' . $lessonId;
        $key = 'academy-class-cancel:' . $lessonId . ':' . $scheduleVersionId . ':' . $reason . ':' . hash('sha256', $reference) . ':' . (int) get_current_user_id();
        $releaseKey = $key . ':release';
        $releaseDigest = CanonicalLessonScheduleIdempotency::key($releaseKey);
        $repository = new CanonicalLessonScheduleRepository();
        $attempt = 0;
        while (true) {
            $attempt++;
            $repository->begin();
            try {
                $at = $this->cancellationEvidenceAt($repository, $releaseDigest);
                $release = array(
                    'expected_schedule_version_id' => $scheduleVersionId,
                    'reason_code' => 'class_cancelled',
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => $reference,
                    'evidence_at' => $at,
                );
                $evidence = array(
                    'reason_code' => $reason,
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => $reference,
                    'evidence_at' => $at,
                );
                (new CanonicalLessonScheduleService())->releaseWithinTransaction($lessonId, $release, $releaseKey);
                $result = (new CanonicalLessonAuthorityService())->cancelWithinTransaction($lessonId, 'authorised', $evidence, $key);
                $repository->commit();
                break;
            } catch (\Throwable $e) {
                $repository->rollback();
                if ($attempt === 1 && $e instanceof IdempotencyConflictException && $this->storedCancellationEvidenceAt($repository, $releaseDigest) !== null) continue;
                throw $e;
            }
        }
        return $result + array(
            'message' => 'The class was cancelled. The schedule release, the audit, the attendance evidence, the replacement eligibility and the financial history are preserved.',
        );
    }

    /** Reuse the durable evidence instant of a committed command so an identical retry stays replay-stable. */
    private function cancellationEvidenceAt(CanonicalLessonScheduleRepository $repository, string $releaseDigest): string {
        return $this->storedCancellationEvidenceAt($repository, $releaseDigest) ?? gmdate('Y-m-d H:i:s');
    }

    private function storedCancellationEvidenceAt(CanonicalLessonScheduleRepository $repository, string $releaseDigest): ?string {
        $command = $repository->command($releaseDigest);
        $at = is_object($command) ? (string) ($command->evidence_at ?? '') : '';
        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $at) === 1 ? $at : null;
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
