<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\ProviderIntegrationRepository;
use Delnavazan\Platform\Integrations\GoogleCalendarMeetAdapter;
use Delnavazan\Platform\Integrations\GoogleCalendarProjectionService;
use Delnavazan\Platform\Integrations\GoogleOAuthTransport;

/**
 * Activates a verified post-intro purchase through the existing canonical authorities.
 *
 * The automation is deliberately replay-safe: every consequential command uses a deterministic
 * key derived from the preparation UID, so a retry after a provider or notification failure
 * re-enters the same authority and converges on the already committed result.
 */
final class PostIntroActivationService {
    public function __construct(private ?PostIntroRepository $repository = null) {
        $this->repository = $repository ?? new PostIntroRepository();
    }

    /** @return array{state:string,term_id:int,assignment_id:int,lessons:int,effective_sessions:int,new_lessons:int} */
    public function activate(int $jobId): array {
        $job = $this->repository->job($jobId);
        if (!$job) throw new \InvalidArgumentException('post_intro_job_not_found');
        if ((string) $job->state === 'completed') return array('state' => 'completed', 'term_id' => 0, 'assignment_id' => 0, 'lessons' => 0, 'effective_sessions' => 0, 'new_lessons' => 0);
        $preparationHint = $this->repository->preparation((int) $job->preparation_id);
        if (!$preparationHint) throw new \RuntimeException('post_intro_preparation_missing');
        $lockStudentId = (int) ($preparationHint->student_id ?? 0);
        if ($lockStudentId < 1) throw new \RuntimeException('student_identity_unresolved');
        // Serialize the guard and the canonical mutation window with booking cancellation, the
        // Student continuation action and preparation completion for this Student. Provider
        // projections run after the lock is released because they cannot alter academic truth.
        PostIntroBookingLock::acquire($lockStudentId);
        $core = null;
        try {
            $job = $this->repository->job($jobId);
            if (!$job) throw new \InvalidArgumentException('post_intro_job_not_found');
            if ((string) $job->state === 'completed') return array('state' => 'completed', 'term_id' => 0, 'assignment_id' => 0, 'lessons' => 0, 'effective_sessions' => 0, 'new_lessons' => 0);
            $preparation = $this->repository->preparation((int) $job->preparation_id);
            if (!$preparation) throw new \RuntimeException('post_intro_preparation_missing');
            // Refuse a closed continuation before any mismatch/state check so a cancellation that
            // expired and detached the preparation reports the honest closure reason.
            $caseId = (int) ($preparation->continuation_case_id ?? 0);
            if ($caseId < 1) throw new \RuntimeException('continuation_case_required');
            $case = $this->repository->continuationCase($caseId);
            if (PostIntroContinuationClosure::isClosed($case)) throw new \RuntimeException('continuation_closed');
            $purchase = $this->repository->purchase((int) $job->purchase_id);
            if (!$purchase) throw new \RuntimeException('commercial_purchase_required');
            if ((int) $purchase->offer_id !== (int) $preparation->offer_id) throw new \RuntimeException('post_intro_purchase_mismatch');
            $entitlement = $this->repository->entitlementForPurchase((int) $purchase->id);
            if (!$entitlement) throw new \RuntimeException('commercial_entitlement_required');
            $effectiveSessions = (new CommercialTermFundingService())->effectiveSessions((int) $purchase->offer_id);
            if ($effectiveSessions < 1) throw new \RuntimeException('commercial_funding_not_effective');

            // Refuse before any Enrolment, Term, Assignment or Lesson mutation when the hold is
            // not the capacity the funding depends on. A release is the normal post-handoff state
            // of a continuing case; it may converge only when the successor protected claim is
            // already durable. A previously partial activation must not leave the Student active
            // without a Term.
            $reservation = $this->repository->reservationForCase($caseId);
            if (!$reservation) throw new \RuntimeException('continuation_reservation_required');
            $reservationState = (string) $reservation->state;
            // A `conflicted` hold keeps its anchor but holds no capacity: payment may complete, but
            // the weekly classes materialise only once the slot is resolved. Deferring here keeps
            // the preparation in `payment_received` (and the job retryable) instead of failing it.
            if ($reservationState === 'conflicted') throw new \RuntimeException('post_intro_slot_unresolved');
            $postHandoff = false;
            if ($reservationState === 'released') {
                $claim = (new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository())->claimForEntitlement((int) $entitlement->id);
                if (!$claim || (string) $claim->state !== 'active') throw new \RuntimeException('continuation_closed');
                $postHandoff = true;
            } elseif ($reservationState !== 'active') {
                throw new \RuntimeException('continuation_reservation_expired');
            }
            if (!$postHandoff) {
                $authorizedAt = $this->repository->paymentOccurredAt((int) $purchase->id);
                if ($authorizedAt === null) throw new \RuntimeException('commercial_payment_time_required');
                if (EmergencySuspensionService::deadlinePassed((string) $reservation->expires_at, $authorizedAt, false)) throw new \RuntimeException('continuation_reservation_expired');
            }

            $core = PostIntroSystemActor::run(function () use ($job, $preparation, $purchase, $entitlement, $effectiveSessions): array {
                $repository = $this->repository;
                $now = gmdate('Y-m-d H:i:s');
                $uid = (string) $preparation->uid;
                // The purchase's immutable acceptance instant is the first verified settlement for
                // this commitment. It never moves when a later (or out-of-sequence) instalment
                // settles, so every convergence run reconstructs the same canonical command payload.
                $evidenceAt = $this->stableEvidenceAt($job, (string) ($purchase->accepted_at ?? ''));
                $evidence = array(
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => 'post-intro:' . $uid,
                    'evidence_at' => $evidenceAt,
                );

                $enrolment = $repository->enrolment((int) $preparation->enrolment_id);
                if (!$enrolment) throw new \RuntimeException('canonical_enrolment_required');
                // Refuse before the enrolment or Term is mutated when the committed records do not
                // name the Course the continuation was prepared for.
                $continuationOffer = $repository->offer((int) $preparation->offer_id);
                PostIntroCourseContinuity::assertAligned((int) $preparation->standard_course_id, array(
                    'enrolment' => (int) $enrolment->course_id,
                    'offer' => $continuationOffer ? (int) $continuationOffer->course_id : 0,
                ));
                if ((string) $enrolment->lifecycle_state === 'authorised') {
                    (new CanonicalEnrolmentLifecycleService())->activate(
                        (int) $enrolment->id,
                        'authorised',
                        $evidence,
                        'post-intro-enrolment-activate-' . $uid
                    );
                } elseif ((string) $enrolment->lifecycle_state !== 'current') {
                    throw new \RuntimeException('enrolment_not_activatable');
                }
                do_action('dzn_post_intro_enrolment_activation_committed', (int) $enrolment->id, $uid, (int) $job->id);

                (new CommercialCapacityService())->handoffFromEntitlement(
                    (int) $entitlement->id,
                    $evidence,
                    'post-intro-handoff-' . $uid
                );
                do_action('dzn_post_intro_capacity_handoff_committed', (int) $enrolment->id, (int) $entitlement->id, $uid, (int) $job->id);

                // A Term may already have been created by an authorised operator action while the
                // payment was unverified. Identify that exact applicable Term and fund it rather than
                // creating a second Term. If it is already funded by this purchase, reuse it.
                $termInspection = (new TermApplicabilityAssessment())->inspectForAuthority((int) $enrolment->id);
                $existingTerm = null;
                $expectedLatestTermId = null;
                $expectedLatestState = null;
                if ((string) ($termInspection['classification'] ?? '') === TermApplicabilityAssessment::CANONICAL_APPLICABLE) {
                    foreach ((array) ($termInspection['terms'] ?? array()) as $candidate) {
                        if ((int) ($candidate->applicable_slot ?? 0) === 1) {
                            $existingTerm = $candidate;
                            break;
                        }
                    }
                    if (!$existingTerm) throw new \RuntimeException('canonical_term_integrity_conflict');
                } elseif ((string) ($termInspection['classification'] ?? '') === TermApplicabilityAssessment::DATA_INTEGRITY_CONFLICT) {
                    throw new \RuntimeException('canonical_term_integrity_conflict');
                } elseif ((string) ($termInspection['classification'] ?? '') === TermApplicabilityAssessment::CANONICAL_TERMINAL_HISTORY) {
                    $terms = (array) ($termInspection['terms'] ?? array());
                    $latest = $terms ? end($terms) : null;
                    if (!$latest || !in_array((string) $latest->lifecycle_state, array('closed', 'cancelled'), true)) {
                        throw new \RuntimeException('canonical_term_integrity_conflict');
                    }
                    $expectedLatestTermId = (int) $latest->id;
                    $expectedLatestState = (string) $latest->lifecycle_state;
                }

                if ($existingTerm !== null) {
                    $funding = (new CommercialTermFundingService())->fundingPlanForTerm((int) $existingTerm->id);
                    if ($funding !== null) {
                        if ((int) ($funding['purchase_id'] ?? 0) !== (int) $purchase->id || (int) ($funding['entitlement_id'] ?? 0) !== (int) $entitlement->id) {
                            throw new \RuntimeException('term_funding_conflict');
                        }
                        $bound = $funding;
                    } else {
                        $bound = (new CommercialTermFundingService())->bindEntitlementToExistingTerm(
                            (int) $entitlement->id,
                            (int) $existingTerm->id,
                            $evidence,
                            'post-intro-term-bind-' . $uid
                        );
                    }
                } else {
                    $bindInput = $evidence;
                    if ($expectedLatestTermId !== null) {
                        $bindInput['expected_latest_term_id'] = $expectedLatestTermId;
                        $bindInput['expected_latest_state'] = $expectedLatestState;
                    }
                    $bound = (new CommercialTermFundingService())->bindEntitlementToTerm(
                        (int) $entitlement->id,
                        $bindInput,
                        'post-intro-term-bind-' . $uid
                    );
                }
                $termId = (int) $bound['term_id'];
                $term = $repository->term($termId);
                if (!$term) throw new \RuntimeException('canonical_term_required');
                do_action('dzn_post_intro_term_funding_bound', (int) $enrolment->id, $termId, $uid, (int) $job->id);
                if ((string) $term->lifecycle_state === 'authorised') {
                    (new CanonicalTermAuthorityService())->activate($termId, 'authorised', $evidence, 'post-intro-term-activate-' . $uid);
                } elseif ((string) $term->lifecycle_state !== 'current') {
                    throw new \RuntimeException('term_not_activatable');
                }

                $assignment = $repository->assignmentForEnrolment((int) $enrolment->id);
                if (!$assignment) {
                    $assigned = (new TeacherAssignmentService())->assignInitial((int) $enrolment->id, 'post-intro-assignment-' . $uid);
                    $assignmentId = (int) $assigned['assignment_id'];
                } elseif ((string) $assignment->state === 'assigned') {
                    $assignmentId = (int) $assignment->id;
                } else {
                    throw new \RuntimeException('teacher_assignment_unavailable');
                }

                $pattern = $repository->patternForSlotAuthority((int) $preparation->slot_authority_id);
                if (!$pattern) {
                    $any = $repository->activePatternForAnyTeacher((int) $preparation->student_id, (int) $preparation->standard_course_id);
                    if ($any) throw new \RuntimeException('commercial_pattern_teacher_conflict');
                    throw new \RuntimeException('commercial_pattern_required');
                }
                if ((int) $pattern->student_id !== (int) $preparation->student_id
                    || (int) $pattern->course_id !== (int) $preparation->standard_course_id
                    || (int) $pattern->source_slot_authority_id !== (int) $preparation->slot_authority_id) {
                    throw new \RuntimeException('commercial_pattern_conflict');
                }
                if ((int) $pattern->teacher_id !== (int) $preparation->teacher_id) throw new \RuntimeException('commercial_pattern_teacher_conflict');
                $count = min(52, $effectiveSessions);
                $intervals = (new CommercialPatternService())->intervalsFor($pattern, $count, $evidenceAt);

                $lessonIds = array();
                $projections = array();
                $newLessons = 0;
                foreach ($intervals as $index => $interval) {
                    $sequence = $index + 1;
                    $lesson = (new CanonicalLessonAuthorityService())->createStandard(
                        $termId,
                        $assignmentId,
                        $evidence,
                        'post-intro-lesson-' . $uid . '-' . $sequence,
                    $sequence
                );
                    $lessonId = (int) $lesson['lesson_id'];
                    if (!empty($lesson['created'])) $newLessons++;
                    $lessonIds[] = $lessonId;
                    $scheduled = (new CanonicalLessonScheduleService())->schedule(
                        $lessonId,
                        $assignmentId,
                        array(
                            'schedule_timezone' => (string) $interval['schedule_timezone'],
                            'local_wall_date' => (string) $interval['local_wall_date'],
                            'local_wall_time' => (string) $interval['local_wall_time'],
                            'reason_code' => 'confirmed_booking_recurrence',
                            'evidence_channel' => 'authenticated_platform',
                            'evidence_reference' => 'post-intro:' . $uid,
                            'evidence_at' => $evidenceAt,
                        ),
                        'post-intro-schedule-' . $uid . '-' . $sequence
                    );
                    $projections[] = array('lesson_id' => $lessonId, 'schedule_version_id' => (int) $scheduled['schedule_version_id'], 'sequence' => $sequence);
                }

                if ((string) $preparation->state !== 'activated') {
                    $repository->updatePreparation((int) $preparation->id, array(
                        'state' => 'activated',
                        'exception_code' => null,
                        'exception_detail' => null,
                        'updated_at' => $now,
                    ));
                }
                $this->queueTermPaymentNotice($repository, $preparation, $now);

                return array(
                    'result' => array('state' => 'activated', 'term_id' => $termId, 'assignment_id' => $assignmentId, 'lessons' => count($lessonIds), 'effective_sessions' => $effectiveSessions, 'new_lessons' => $newLessons),
                    'projections' => $projections,
                    'uid' => $uid,
                    'evidenceAt' => $evidenceAt,
                );
            });
        } finally {
            PostIntroBookingLock::release($lockStudentId);
        }

        // Provider projection is a projection only. All canonical Lessons and schedules are
        // already durable before this loop, so a missing Google connection or transient Google
        // failure is retryable without hiding or duplicating academic truth. The deterministic
        // projection reference makes a later convergence run replay, not duplicate, an event.
        PostIntroSystemActor::run(function () use ($core): void {
            foreach ((array) ($core['projections'] ?? array()) as $projection) {
                $this->projectCalendar(
                    (int) $projection['lesson_id'],
                    (int) $projection['schedule_version_id'],
                    (string) $core['uid'],
                    (int) $projection['sequence'],
                    (string) $core['evidenceAt']
                );
            }
        });
        return $core['result'];
    }

    /**
     * A durable timestamp for every canonical command in this activation.
     *
     * Canonical authorities include the evidence instant in their idempotency payload, so a
     * retry minutes later must rebuild exactly the same command. The verified provider payment
     * instant is the authoritative activation checkpoint; the job's immutable creation time is
     * the fallback for a settlement without a provider occurrence time.
     *
     * Preparation timestamps are deliberately not candidates. A preparation is created before
     * the Student action converts the Enrolment, so using it could stamp canonical activation
     * evidence before the Enrolment's own conversion event and fail the lifecycle history's
     * non-decreasing-time invariant.
     */
    private function stableEvidenceAt(object $job, ?string $purchaseAcceptedAt = null): string {
        $candidates = array();
        foreach (array((string) ($purchaseAcceptedAt ?? ''), (string) ($job->created_at ?? '')) as $candidate) {
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $candidate) === 1) $candidates[] = $candidate;
        }
        if (!$candidates) throw new \RuntimeException('post_intro_activation_evidence_time_unavailable');
        // Choose one durable instant once and forever: the earlier of the purchase acceptance
        // instant and the settlement job creation. Neither changes when a later instalment settles,
        // so a retry cannot switch to a different idempotency payload.
        sort($candidates, SORT_STRING);
        return $candidates[0];
    }

    private function queueTermPaymentNotice(PostIntroRepository $repository, object $preparation, string $now): void {
        $confirmation = $repository->confirmationByBooking((int) $preparation->booking_request_id);
        if (!$confirmation) return;
        $repository->insertNotificationIfMissing(
            (int) $confirmation->delivery_id,
            (int) $confirmation->id,
            'term_payment_teacher',
            $now
        );
    }

    private function projectCalendar(int $lessonId, int $scheduleVersionId, string $uid, int $sequence, string $evidenceAt): void {
        // Primary classroom: one Delnavazan-owned Google Meet space, with the Teacher as external
        // co-host. If the organizer is not configured, the preserved legacy projection remains the
        // fallback so a rollback needs no schema change.
        $centralOrganizerConfigured = class_exists('Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceClassroomService')
            && \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceOAuthService::configured();
        if ($centralOrganizerConfigured) {
            if (!\Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomService::enabled()) {
                throw new \RuntimeException('meet_classroom_paused');
            }
            if (!\Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomService::organizerConnected()) {
                throw new \RuntimeException('meet_organizer_not_connected');
            }
            (new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomService())->ensureForLesson($lessonId, $scheduleVersionId);
            return;
        }
        $projection = (new ProviderIntegrationService(
            null,
            null,
            new GoogleOAuthTransport(),
            new GoogleCalendarMeetAdapter(),
            new GoogleCalendarMeetAdapter()
        ))->projectCalendarEvent(array(
            'lesson_id' => $lessonId,
            'schedule_version_id' => $scheduleVersionId,
            'projection_reference' => 'post-intro:' . $uid . '-' . $sequence,
            'evidence_channel' => 'authenticated_platform',
            'evidence_reference' => 'post-intro:' . $uid,
            'evidence_at' => $evidenceAt,
        ), 'post-intro-calendar-' . $uid . '-' . $sequence);

        $mappingId = (int) ($projection['mapping_id'] ?? 0);
        if ($mappingId < 1) throw new \RuntimeException('provider_projection_mapping_required');
        $mapping = (new ProviderIntegrationRepository())->calendarMapping($mappingId);
        if (!$mapping) throw new \RuntimeException('provider_projection_mapping_required');
        if ((string) $mapping->projection_state !== 'pending') return;
        (new GoogleCalendarProjectionService())->dispatch(
            $mappingId,
            'post-intro-calendar-dispatch-' . $uid . '-' . $sequence
        );
    }
}
