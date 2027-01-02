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

    public static function canScheduleOwedReplacement(): bool {
        return CanonicalAcademyObligationReplacementService::canSchedule();
    }

    /**
     * Record that the Student did not attend the class through the unified canonical status path.
     *
     * This no longer writes a disconnected delivery outcome: it applies the canonical
     * `student_no_show` status (outcome + Lesson completion + Finance orchestration + audit)
     * through {@see applyAttendanceStatus()}. A caller must supply the evidence reference/note that
     * becomes the correction reason; no blank or synthesised reference is accepted.
     *
     * @return array<string,mixed>
     */
    public function markAbsent(int $lessonId, string $lessonState, string $note): array {
        if (!current_user_can(self::ABSENT_CAP)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1) throw new \InvalidArgumentException('Choose a class first.');
        $note = trim($note);
        if ($note === '') throw new \InvalidArgumentException('attendance_evidence_reference_required');
        $version = (new CanonicalLessonScheduleRepository())->applicableVersion($lessonId);
        if (!$version) throw new \InvalidArgumentException('canonical_occurrence_required');
        $result = $this->applyAttendanceStatus($lessonId, (int) $version->id, 'student_no_show', $note, $note);
        $result['message'] = 'The class was recorded as a Student no-show through the canonical attendance authority. Lesson completion and Finance follow the canonical rules; the replacement allowance is not consumed by this action.';
        return $result;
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
     * Apply one selected canonical attendance status through the existing attendance authority.
     *
     * The selector is not a second attendance authority: delivered uses the canonical staff claim +
     * settle_delivered path, other statuses use the canonical administrative adjudication/reassess
     * commands, and a missing case is opened through the canonical staff claim path. A correction
     * reason and evidence reference are mandatory and audited; the idempotency key covers the full
     * action so a retry replays instead of creating a duplicate case, settlement or obligation.
     */
    public function applyAttendanceStatus(int $lessonId, int $scheduleVersionId, string $status, string $reference, string $reason, string $cause = ''): array {
        if (!current_user_can(self::ATTENDANCE_CAP)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1 || $scheduleVersionId < 1) throw new \InvalidArgumentException('canonical_occurrence_required');
        $status = sanitize_key($status);
        if (!in_array($status, AdminAttendanceConfirmationService::STATUSES, true)) throw new \InvalidArgumentException('attendance_status_invalid');
        $cause = sanitize_key($cause);
        $reference = trim($reference);
        if ($reference === '') throw new \InvalidArgumentException('attendance_evidence_reference_required');
        $reason = trim($reason);
        if ($reason === '') throw new \InvalidArgumentException('attendance_correction_reason_required');
        $key = 'academy-class-attendance-status:' . $lessonId . ':' . $scheduleVersionId . ':' . (int) get_current_user_id()
            . ':' . hash('sha256', $status . '|' . $cause . '|' . $reference . '|' . $reason);
        return (new AdminAttendanceConfirmationService())->applyStatus($lessonId, $scheduleVersionId, array(
            'attendance_status' => $status,
            'cause_code' => $cause,
            'evidence_reference' => $reference,
            'correction_reason' => $reason,
            'evidence_channel' => 'staff_record',
        ), $key);
    }

    /** Read-only consequence preview using the same canonical derivation as applyAttendanceStatus(). */
    public function previewAttendanceStatus(int $lessonId, int $scheduleVersionId, string $status, string $cause = ''): array {
        if (!current_user_can(self::ATTENDANCE_CAP)) throw new \RuntimeException('Unauthorized');
        return (new AdminAttendanceConfirmationService())->previewStatus($lessonId, $scheduleVersionId, array(
            'attendance_status' => sanitize_key($status),
            'cause_code' => sanitize_key($cause),
        ));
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
        if (!in_array($reason, self::CANCEL_REASONS, true)) throw new \InvalidArgumentException('cancellation_reason_invalid');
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
