<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonScheduleRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CommercialAuthorityRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository;

/**
 * Operator-driven canonical provisioning for a direct (no-intro) Term renewal.
 *
 * The paid-intro flow births a canonical enrolment → term → schedules → assignment → recurring
 * pattern through the booking → coordination → proposal → conversion → activation chain. The
 * direct-Term renewal has none of that, so this service walks the same canonical authorities in the
 * documented A4.3 order, converging idempotently on a deterministic seed derived from the enrolment
 * UID. The term-creation paths (historic import, enrolment workspace, screen controller) can thus
 * create a fully fundable Term without any booking request.
 *
 * Every authority below is idempotent on its own key; a retried provision re-reads existing facts
 * and returns the same aggregate instead of duplicating. Evidence time is pinned to the enrolment's
 * own creation timestamp so the term/lesson/schedule commands embed a stable fact across retries.
 *
 * @param array $input keys: student_id, course_id, teacher_id, schedule_timezone (IANA),
 *     first_local_wall_date (Y-m-d), first_local_wall_time (H:i:s); optional direct_source
 *     (default operator_term_renewal) and duration_minutes.
 * @param string $key caller idempotency key (>=24 chars; only used to converge the enrolment).
 * @return array{enrolment_id:int,term_id:int,assignment_id:int,pattern_id:int,lesson_ids:int[],session_count:int}
 */
final class DirectTermProvisioningService {

    public function provision(array $input, string $key): array {
        // 1. Converge the direct canonical enrolment (idempotent on student+course).
        $established = (new DirectEnrolmentService())->establish(
            array(
                'student_id' => (int) ($input['student_id'] ?? 0),
                'course_id' => (int) ($input['course_id'] ?? 0),
                'teacher_id' => (int) ($input['teacher_id'] ?? 0),
                'direct_source' => (string) ($input['direct_source'] ?? 'operator_term_renewal'),
            ),
            $key
        );
        $enrolmentId = (int) $established['enrolment_id'];

        $authority = new CommercialAuthorityRepository();
        $enrolment = $authority->enrolment($enrolmentId, false);
        if (!$enrolment || !CanonicalEnrolmentLifecycleValidator::isDirect($enrolment)) {
            throw new \InvalidArgumentException('direct_term_required');
        }
        if ((int) $enrolment->student_id !== (int) ($input['student_id'] ?? 0)
            || (int) $enrolment->course_id !== (int) ($input['course_id'] ?? 0)
            || (int) $enrolment->teacher_id !== (int) ($input['teacher_id'] ?? 0)) {
            throw new \InvalidArgumentException('direct_term_identity_conflict');
        }

        $studentId = (int) $enrolment->student_id;
        $courseId = (int) $enrolment->course_id;
        $teacherId = (int) $enrolment->teacher_id;
        // The seed embeds the stable 26-char enrolment UID, so every sub-key satisfies the 24-char
        // idempotency contracts (including TeacherAssignmentIdempotency) and converges on a retry.
        $seed = 'direct-term-' . (string) $enrolment->uid;
        $evidenceAt = (string) $enrolment->created_at;
        $evidence = array(
            'evidence_channel' => 'staff_record',
            'evidence_reference' => 'direct-term:' . (string) $enrolment->uid,
            'evidence_at' => $evidenceAt,
        );

        // 2. Resolve the canonical Term: reuse the applicable one, or create the first/successor.
        $assessment = (new TermApplicabilityAssessment())->inspectForAuthority($enrolmentId);
        $termService = new CanonicalTermAuthorityService();
        $termId = 0;
        switch ($assessment['classification']) {
            case TermApplicabilityAssessment::CANONICAL_APPLICABLE:
                foreach ($assessment['terms'] as $candidate) {
                    if (in_array((string) $candidate->lifecycle_state, array('authorised', 'current'), true)) {
                        $termId = (int) $candidate->id;
                        break;
                    }
                }
                break;
            case TermApplicabilityAssessment::NONE:
                $created = $termService->create($enrolmentId, null, null, $evidence, $seed . '-term');
                $termId = (int) $created['term_id'];
                break;
            case TermApplicabilityAssessment::CANONICAL_TERMINAL_HISTORY:
                $terms = $assessment['terms'];
                $latest = $terms[count($terms) - 1];
                // A successor Term carries different predecessor facts than the first Term, so it must
                // use a distinct idempotency key: reusing `$seed.'-term'` would collide with the first
                // Term's command under a different payload digest.
                $created = $termService->create(
                    $enrolmentId,
                    (int) $latest->id,
                    (string) $latest->lifecycle_state,
                    $evidence,
                    $seed . '-term-' . (int) $latest->id
                );
                $termId = (int) $created['term_id'];
                break;
            default:
                throw new \InvalidArgumentException('direct_term_integrity_conflict');
        }
        if ($termId < 1) {
            throw new \InvalidArgumentException('direct_term_integrity_conflict');
        }

        // Term-scoped idempotency seed. Activation, lesson creation and scheduling belong to THIS
        // Term, so a successor Term on the same Enrolment must not reuse the first Term's keys (those
        // commands embed a different Term identity in their payload and would collide). The Term UID
        // is the stable 26-char identity that keeps every sub-key >=24 chars and distinct per Term.
        $term = $authority->term($termId, false);
        if (!$term || (string) $term->uid === '') {
            throw new \InvalidArgumentException('direct_term_integrity_conflict');
        }
        $termSeed = 'direct-term-' . (string) $term->uid;

        // 3. Activate the enrolment (authorised → current). Not converging: skip when already current.
        $enrolment = $authority->enrolment($enrolmentId, false);
        if ((string) $enrolment->lifecycle_state === 'authorised') {
            (new CanonicalEnrolmentLifecycleService())->activate($enrolmentId, 'authorised', $evidence, $seed . '-enrolment-activate');
        } elseif ((string) $enrolment->lifecycle_state !== 'current') {
            throw new \InvalidArgumentException('direct_term_enrolment_not_activatable');
        }

        // 4. Activate the Term (authorised → current). Converges on a retry.
        if ((string) $term->lifecycle_state === 'authorised') {
            $termService->activate($termId, 'authorised', $evidence, $termSeed . '-activate');
        } elseif ((string) $term->lifecycle_state !== 'current') {
            throw new \InvalidArgumentException('direct_term_term_not_activatable');
        }

        // 5. Converge the direct teacher assignment.
        $assignment = (new TeacherAssignmentService())->assignDirect($enrolmentId, $teacherId, $seed . '-assign');
        $assignmentId = (int) $assignment['assignment_id'];

        // 6. First lesson + schedule at the input slot (this becomes the recurring pattern anchor).
        $lessonService = new CanonicalLessonAuthorityService();
        $scheduleService = new CanonicalLessonScheduleService();
        $first = $lessonService->createStandard($termId, $assignmentId, $evidence, $termSeed . '-lesson-1', 1);
        $firstLessonId = (int) $first['lesson_id'];
        $scheduleService->schedule(
            $firstLessonId,
            $assignmentId,
            $this->scheduleInput($evidence, $evidenceAt, (string) $input['schedule_timezone'], (string) $input['first_local_wall_date'], (string) $input['first_local_wall_time'], $input),
            $termSeed . '-schedule-1'
        );

        // 7. Establish or reuse the recurring pattern. A successor Term shares the same weekly
        // cadence, so it reuses the already-active pattern for the Student/Course instead of
        // establishing a second one (which establishDirect would reject as commercial_pattern_exists).
        $capacityRepository = new CommercialCapacityRepository();
        $patternRow = $capacityRepository->patternForAnchorTerm($termId);
        if (!$patternRow) {
            $patternRow = $capacityRepository->activePatternFor($studentId, $courseId, false);
        }
        if ($patternRow) {
            $patternId = (int) $patternRow->id;
        } else {
            $pattern = (new CommercialPatternService())->establishDirect(
                array(
                    'anchor_term_id' => $termId,
                    'course_id' => $courseId,
                    'evidence_channel' => $evidence['evidence_channel'],
                    'evidence_reference' => $evidence['evidence_reference'],
                    'evidence_at' => $evidenceAt,
                ),
                $termSeed . '-pattern'
            );
            $patternId = (int) $pattern['pattern_id'];
            $patternRow = $capacityRepository->pattern($patternId);
        }

        // 8. Remaining lessons 2..12 from the pattern's weekly cadence. A successor Term reuses the
        // pattern whose anchor is the FIRST Term's (now past) week, so bind the recurrence to THIS
        // Term's own first lesson instead of the stale anchor: pass the first lesson's UTC start as
        // the not-before bound so intervalsFor begins at the successor's week, not the first Term's.
        $schedules = new CanonicalLessonScheduleRepository();
        $notBeforeUtc = null;
        $firstVersion = $schedules->firstApplicableVersionForTerm($termId);
        if ($firstVersion && !empty($firstVersion->starts_at_utc)) {
            $notBeforeUtc = (string) $firstVersion->starts_at_utc;
        }
        $intervals = (new CommercialPatternService())->intervalsFor($patternRow, 12, $notBeforeUtc);
        $lessonIds = array($firstLessonId);
        foreach ($intervals as $index => $interval) {
            if ($index === 0) {
                continue;
            }
            $sequence = $index + 1;
            $lesson = $lessonService->createStandard($termId, $assignmentId, $evidence, $termSeed . '-lesson-' . $sequence, $sequence);
            $lessonId = (int) $lesson['lesson_id'];
            $scheduleService->schedule(
                $lessonId,
                $assignmentId,
                $this->scheduleInput($evidence, $evidenceAt, (string) $interval['schedule_timezone'], (string) $interval['local_wall_date'], (string) $interval['local_wall_time'], $input),
                $termSeed . '-schedule-' . $sequence
            );
            $lessonIds[] = $lessonId;
        }

        return array(
            'enrolment_id' => $enrolmentId,
            'term_id' => $termId,
            'assignment_id' => $assignmentId,
            'pattern_id' => $patternId,
            'lesson_ids' => $lessonIds,
            'session_count' => count($lessonIds),
        );
    }

    /**
     * @param array $input full provision input (for optional duration_minutes)
     */
    private function scheduleInput(array $evidence, string $evidenceAt, string $timezone, string $date, string $time, array $input): array {
        $payload = array(
            'reason_code' => 'direct_term_renewal_recurrence',
            'evidence_channel' => $evidence['evidence_channel'],
            'evidence_reference' => $evidence['evidence_reference'],
            'evidence_at' => $evidenceAt,
            'schedule_timezone' => $timezone,
            'local_wall_date' => $date,
            'local_wall_time' => $time,
        );
        if (isset($input['duration_minutes']) && (int) $input['duration_minutes'] > 0) {
            $payload['duration_minutes'] = (int) $input['duration_minutes'];
        }
        return $payload;
    }
}
