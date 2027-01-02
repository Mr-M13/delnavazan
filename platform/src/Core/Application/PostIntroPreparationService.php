<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;
use Delnavazan\Platform\Core\Application\Finance\IntroOutcomeFinanceEvidenceService;
use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Prepares the canonical, pre-payment continuation graph after a Teacher has recorded that the
 * introductory lesson was actually delivered.
 *
 * Every consequential write still belongs to the existing canonical authority named here. This
 * service only sequences those authorities for the already-confirmed booking path and records
 * durable workflow checkpoints so a safe retry never repeats a commercial commitment.
 */
final class PostIntroPreparationService {
    public const ELIGIBLE_FROM = '2026-10-21 00:00:00';
    public const OUTCOME_DELIVERED = 'delivered';
    public const OUTCOME_STUDENT_NO_SHOW = 'student_no_show';
    public const OUTCOME_TEACHER_CANCELLED = 'teacher_cancelled';
    public const OUTCOME_STUDENT_CANCELLED = 'student_cancelled';
    public const SOURCE_PROVIDER = 'provider_evidence';
    /**
     * Source of the owner-policy default: an ended introduction is treated as delivered once the
     * short assessment deadline passes, so the continuation payment link never waits on provider
     * evidence that may never arrive.
     */
    public const SOURCE_AUTOMATIC = 'automatic_completion';
    /** Source of an outcome corrected by an Administrator after it was recorded wrongly. */
    public const SOURCE_CORRECTION = 'admin_correction';
    /** How long after the scheduled end the automatic completion policy waits for evidence. */
    public const AUTOMATIC_COMPLETION_GRACE_SECONDS = 600;

    private PostIntroRepository $repository;

    public function __construct(?PostIntroRepository $repository = null) {
        $this->repository = $repository ?? new PostIntroRepository();
    }

    /** Record a Teacher-facing outcome exactly once, then prepare only a genuinely delivered intro. */
    public function recordTeacherOutcome(string $confirmationUid, int $teacherPrincipalId, string $outcome, string $note = ''): array {
        $confirmation = $this->repository->confirmationByUid($confirmationUid);
        if (!$confirmation) throw new \InvalidArgumentException('intro_booking_not_found');
        if ((int) $confirmation->teacher_id !== $teacherPrincipalId) throw new \RuntimeException('Unauthorized');
        // `teachers.id` and the WordPress user ID are different identity spaces. Keep the
        // canonical Teacher on the outcome's teacher_id column, but attribute the human audit
        // action to the authenticated WordPress principal.
        $recordedBy = (int) get_current_user_id();
        if ($recordedBy < 1) throw new \RuntimeException('Unauthorized');
        $this->assertConfirmationNotSuspended($confirmation);
        return $this->recordOutcome($confirmation, $outcome, $note, 'teacher_portal', $recordedBy);
    }

    /** Administrative recovery path for a Teacher who cannot use the portal. */
    public function recordAdministrativeOutcome(string $confirmationUid, int $adminUserId, string $outcome, string $note = ''): array {
        if (!current_user_can('dzn_manage_post_intro_automation')) throw new \RuntimeException('Unauthorized');
        $confirmation = $this->repository->confirmationByUid($confirmationUid);
        if (!$confirmation) throw new \InvalidArgumentException('intro_booking_not_found');
        // No implicit administrator override during DZN-BCP-001: a protected occurrence stays
        // deferred unless the Teacher is individually exempted by the audited continuity control.
        $this->assertConfirmationNotSuspended($confirmation);
        return $this->recordOutcome($confirmation, $outcome, $note, 'admin', $adminUserId);
    }

    /**
     * Administrator executes an offline agreement: the confirmed intro is recorded as
     * administratively completed so the normal post-intro payment/continuation workflow starts.
     *
     * This is deliberately a distinct source (`administrator_completion`), not provider or
     * Teacher attendance evidence. It is capability-gated, requires an explicit note, and never
     * replaces an existing provider/Teacher/admin outcome. The confirmation must already be
     * `confirmed`; a pending payment or classroom projection cannot be completed this way.
     *
     * @return array{outcome_id:int,created:bool,state:string}
     */
    public function recordAdministrativeCompletion(int $requestId, int $administratorUserId, string $note): array {
        if (!current_user_can('dzn_manage_post_intro_automation') || !current_user_can('dzn_manage_booking_request_coordination')) throw new \RuntimeException('Unauthorized');
        if ($requestId < 1 || $administratorUserId < 1) throw new \InvalidArgumentException('Booking request and administrator are required');
        $note = trim($note);
        if ($note === '' || strlen($note) > 500) throw new \InvalidArgumentException('Record the administrative completion note');
        $confirmation = $this->repository->confirmationByBooking($requestId);
        if (!$confirmation) throw new \InvalidArgumentException('intro_booking_not_found');
        if ((string) $confirmation->state !== 'confirmed') throw new \InvalidArgumentException('intro_booking_not_confirmed');
        if ($confirmation->privacy_erased_at !== null) throw new \InvalidArgumentException('intro_booking_unavailable');
        if ((int) ($confirmation->student_id ?? 0) < 1) throw new \InvalidArgumentException('student_identity_unresolved');
        $this->assertConfirmationNotSuspended($confirmation);

        $lockStudentId = (int) $confirmation->student_id;
        PostIntroBookingLock::acquire($lockStudentId);
        try {
            // Re-read under the booking lock: a cancellation that won the lock first must refuse
            // this completion before any outcome or preparation row exists.
            $fresh = $this->repository->confirmationById((int) $confirmation->id);
            if ($fresh) $confirmation = $fresh;
            if ($confirmation->privacy_erased_at !== null) throw new \InvalidArgumentException('intro_booking_unavailable');
            if ((string) $confirmation->state !== 'confirmed') throw new \InvalidArgumentException('intro_booking_not_confirmed');
            if ((int) ($confirmation->student_id ?? 0) < 1) throw new \InvalidArgumentException('student_identity_unresolved');
            $this->assertConfirmationNotSuspended($confirmation);

            $existing = $this->repository->outcomeByBooking($requestId);
            if ($existing) {
                if ((string) $existing->source !== 'administrator_completion') throw new \InvalidArgumentException('intro_outcome_already_recorded');
                $prepared = $this->prepare((int) $existing->id);
                return array('outcome_id' => (int) $existing->id, 'created' => false, 'state' => (string) $prepared['state']);
            }

            $now = gmdate('Y-m-d H:i:s');
            $noteText = 'Administrative completion: ' . $note;
            if (mb_strlen($noteText) > 500) $noteText = mb_substr($noteText, 0, 500);
            $created = true;
            try {
                $id = $this->repository->insertOutcome(array(
                    'uid' => Identifier::uid(),
                    'booking_request_id' => $requestId,
                    'confirmation_id' => (int) $confirmation->id,
                    'teacher_id' => (int) $confirmation->teacher_id,
                    'student_id' => (int) $confirmation->student_id,
                    'outcome' => self::OUTCOME_DELIVERED,
                    'note' => $noteText,
                    'occurred_at' => $now,
                    'source' => 'administrator_completion',
                    'recorded_by' => $administratorUserId,
                    'recorded_at' => $now,
                    'created_at' => $now,
                ));
            } catch (\Throwable $error) {
                $winner = $this->repository->outcomeByBooking($requestId);
                if (!$winner || (string) $winner->source !== 'administrator_completion') throw $error;
                $id = (int) $winner->id;
                $created = false;
            }
            $prepared = $this->prepare($id);
            return array('outcome_id' => (int) $id, 'created' => $created, 'state' => (string) $prepared['state']);
        } finally {
            PostIntroBookingLock::release($lockStudentId);
        }
    }

    /**
     * Correct an introductory outcome that was recorded wrongly.
     *
     * Only a `delivered` record can be corrected, and only while the preparation it started
     * has not advanced past its own checkpoint (no Enrolment, arrangement, proposal, offer,
     * hold or slot authority). The lesson the wrong outcome created is withdrawn, never
     * deleted: it stays as evidence with `status='cancelled'`. The corrected outcome and its
     * audit event are written in one transaction, so the history of what was believed and
     * what was corrected stays append-only and complete.
     *
     * @return array{outcome_id:int,previous_outcome:string,outcome:string,lesson_id:int,state:string}
     */
    public function correctOutcome(int $requestId, int $administratorUserId, string $outcome, string $note): array {
        if (!current_user_can('dzn_manage_post_intro_automation') || !current_user_can('dzn_manage_booking_request_coordination')) throw new \RuntimeException('Unauthorized');
        if ($requestId < 1 || $administratorUserId < 1) throw new \InvalidArgumentException('Booking request and administrator are required');
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) throw new \InvalidArgumentException('intro_correction_note_required');
        $outcome = sanitize_key($outcome);
        if (!in_array($outcome, array(self::OUTCOME_STUDENT_NO_SHOW, self::OUTCOME_TEACHER_CANCELLED, self::OUTCOME_STUDENT_CANCELLED), true)) throw new \InvalidArgumentException('intro_correction_outcome_invalid');

        $previewOutcome = $this->repository->outcomeByBooking($requestId);
        $lockStudentId = (int) ($previewOutcome->student_id ?? 0);
        if ($lockStudentId < 1 && $previewOutcome) {
            $hint = $this->repository->confirmationById((int) $previewOutcome->confirmation_id);
            $lockStudentId = (int) ($hint->student_id ?? 0);
        }
        if ($lockStudentId > 0) PostIntroBookingLock::acquire($lockStudentId);
        try {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $previousOutcome = '';
        $lessonId = 0;
        $residualSlotAuthorities = array();
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || $wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('intro_correction_transaction_failed');
        try {
            $existing = $this->repository->outcomeByBooking($requestId, true);
            if (!$existing) throw new \InvalidArgumentException('intro_outcome_not_recorded');
            $previousOutcome = (string) $existing->outcome;
            if ($previousOutcome === $outcome) throw new \InvalidArgumentException('intro_outcome_unchanged');
            if ($previousOutcome !== self::OUTCOME_DELIVERED) throw new \InvalidArgumentException('intro_correction_not_allowed');
            $confirmation = $this->repository->confirmationById((int) $existing->confirmation_id);
            if (!$confirmation) throw new \InvalidArgumentException('intro_booking_not_found');
            if ($confirmation->privacy_erased_at !== null) throw new \InvalidArgumentException('intro_booking_unavailable');

            $preparation = $this->repository->preparationByBooking($requestId, true);
            $this->assertCorrectionScope($preparation);
            if ($preparation) {
                $lessonId = (int) ($preparation->intro_lesson_id ?? 0);
                if ($lessonId > 0) {
                    $withdrawn = $this->withdrawIntroLesson($lessonId, $requestId, $administratorUserId, $now);
                    $residualSlotAuthorities = $withdrawn['residual_slot_authority_ids'];
                }
            }

            $this->repository->correctOutcome((int) $existing->id, self::OUTCOME_DELIVERED, $outcome, mb_substr('Correction: ' . $note, 0, 500), self::SOURCE_CORRECTION, $administratorUserId, $now);
            if ($preparation) {
                $this->repository->updatePreparation((int) $preparation->id, array(
                    'state' => 'preparing',
                    'intro_lesson_id' => null,
                    'exception_code' => null,
                    'exception_detail' => null,
                    'prepared_at' => null,
                    'student_action_at' => null,
                    'teacher_notified_at' => null,
                    'last_attempt_at' => $now,
                    'updated_at' => $now,
                ));
            }
            $this->repository->insertAuditEvent(array(
                'aggregate_type' => 'booking_request',
                'aggregate_id' => $requestId,
                'event_type' => 'booking_request.intro_outcome_corrected',
                'actor_type' => 'administrator',
                'actor_id' => $administratorUserId,
                'reason_code' => 'outcome_correction',
                'safe_detail' => wp_json_encode(array(
                    'outcome_id' => (int) $existing->id,
                    'confirmation_id' => (int) $existing->confirmation_id,
                    'previous_outcome' => $previousOutcome,
                    'previous_source' => (string) $existing->source,
                    'previous_recorded_by' => (int) $existing->recorded_by,
                    'previous_recorded_at' => (string) $existing->recorded_at,
                    'outcome' => $outcome,
                    'withdrawn_lesson_id' => $lessonId,
                    'residual_slot_authority_ids' => $residualSlotAuthorities,
                    'note' => $note,
                )),
                'idempotency_key' => hash_hmac('sha256', 'intro-correction:' . (int) $existing->id . ':' . $now, wp_salt('dzn_platform_audit')),
                'occurred_at' => $now,
            ));
            if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('intro_correction_commit_failed');
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }

        $prepared = $this->prepare((int) $existing->id);
        return array('outcome_id' => (int) $existing->id, 'previous_outcome' => $previousOutcome, 'outcome' => $outcome, 'lesson_id' => $lessonId, 'state' => (string) $prepared['state']);
        } finally {
            if ($lockStudentId > 0) PostIntroBookingLock::release($lockStudentId);
        }
    }

    /**
     * A correction is only safe while the preparation still owns nothing a Student or a
     * provider already acted on. Any committed downstream artefact makes the wrong outcome
     * an operator decision, not an automatic correction.
     */
    private function assertCorrectionScope(?object $preparation): void {
        if ($preparation === null) return;
        if (!in_array((string) $preparation->state, array('preparing', 'exception'), true)) throw new \InvalidArgumentException('intro_correction_outside_scope');
        foreach (array('enrolment_id', 'arrangement_id', 'continuation_case_id', 'proposal_family_id', 'proposal_option_id', 'proposal_version_id', 'offer_id', 'reservation_id', 'slot_authority_id', 'pattern_id', 'provisional_event_id', 'candidate_id', 'assent_id') as $column) {
            if ((int) ($preparation->{$column} ?? 0) > 0) throw new \InvalidArgumentException('intro_correction_outside_scope');
        }
    }

    /**
     * Withdraw the introductory lesson that a wrongly recorded outcome created.
     *
     * The row is retained as evidence: it is marked cancelled and archived rather than
     * deleted, and it is withdrawn only when nothing downstream references it. A
     * continuation slot authority recorded by the wrong outcome is returned so the audit
     * event can name it; it is immutable evidence of a claim that never became a
     * reservation and it does not hold Teacher availability, so it stays.
     *
     * @return array{lesson_id:int,residual_slot_authority_ids:list<int>}
     */
    private function withdrawIntroLesson(int $lessonId, int $requestId, int $actor, string $now): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        // Read the Teacher without a row lock first so the Finance Teacher root is acquired before the
        // Lesson row lock. Automatic Finance capture takes the root before its own Lesson lock; using
        // the same order here prevents a correction/capture deadlock.
        $hint = $wpdb->get_row($wpdb->prepare("SELECT id,teacher_id,lesson_type,booking_request_id FROM {$p}lessons WHERE id=%d", $lessonId));
        if (!$hint) throw new \InvalidArgumentException('intro_correction_lesson_missing');
        if ((string) $hint->lesson_type !== 'introductory' || (int) ($hint->booking_request_id ?? 0) !== $requestId) throw new \InvalidArgumentException('intro_correction_outside_scope');
        $teacherId = (int) ($hint->teacher_id ?? 0);
        if ($teacherId < 1) throw new \InvalidArgumentException('intro_correction_outside_scope');
        FinanceSupport::lockTeacherRoot($teacherId, $actor);
        $lesson = $wpdb->get_row($wpdb->prepare("SELECT id,teacher_id,lesson_type,booking_request_id,enrolment_id,term_id,status,archived_at FROM {$p}lessons WHERE id=%d FOR UPDATE", $lessonId));
        if (!$lesson) throw new \InvalidArgumentException('intro_correction_lesson_missing');
        if ((string) $lesson->lesson_type !== 'introductory' || (int) ($lesson->booking_request_id ?? 0) !== $requestId || (int) ($lesson->teacher_id ?? 0) !== $teacherId) throw new \InvalidArgumentException('intro_correction_outside_scope');
        if ((int) ($lesson->enrolment_id ?? 0) > 0 || (int) ($lesson->term_id ?? 0) > 0) throw new \InvalidArgumentException('intro_correction_outside_scope');
        $residualSlotAuthorities = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$p}canonical_continuation_slot_authorities WHERE intro_lesson_id=%d", $lessonId)) ?: array();
        if ($lesson->archived_at !== null) return array('lesson_id' => $lessonId, 'residual_slot_authority_ids' => array_map('intval', $residualSlotAuthorities));
        (new IntroOutcomeFinanceEvidenceService())->assertUncompensatedAndAuditUnderTeacherRoot($lessonId, $teacherId, $actor, 'intro-outcome-correction:' . $lessonId . ':' . $requestId, $now);
        $financeTables = array_map(static fn(string $name): string => $p . $name, IntroOutcomeFinanceEvidenceService::financeLessonReferenceTables());
        $wpdb->last_error = '';
        $tables = $wpdb->get_col("SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='lesson_id'");
        if ($wpdb->last_error !== '' || !is_array($tables)) throw new \RuntimeException('intro_correction_finance_evidence_failed');
        foreach ($tables as $table) {
            $table = (string) $table;
            if (strpos($table, $p) !== 0 || $table === $p . 'lessons' || $table === $p . 'lesson_schedule_versions') continue;
            if (in_array($table, $financeTables, true)) continue;
            $wpdb->last_error = '';
            $referenceCount = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE lesson_id=%d", $lessonId));
            if ($wpdb->last_error !== '' || $referenceCount === null || $referenceCount === false || preg_match('/^[0-9]+$/D', (string) $referenceCount) !== 1) throw new \RuntimeException('intro_correction_finance_evidence_failed');
            if ((int) $referenceCount > 0) throw new \InvalidArgumentException('intro_correction_outside_scope');
        }
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$p}lessons SET status='cancelled',lifecycle_state=CASE WHEN lifecycle_state='completed' THEN 'cancelled' ELSE lifecycle_state END,cancelled_at=%s,archived_at=%s,archived_by=%d,updated_at=%s,updated_by=%d WHERE id=%d",
            $now, $now, $actor, $now, $actor, $lessonId
        ));
        if ($changed !== 1) throw new \RuntimeException('intro_correction_lesson_changed');
        return array('lesson_id' => $lessonId, 'residual_slot_authority_ids' => array_map('intval', $residualSlotAuthorities));
    }

    /**
     * Record a delivered introductory outcome from a server-recomputed provider assessment.
     *
     * This path is deliberately narrow: it only accepts the exact occurrence, the locked rule and
     * threshold, both participant roles, and at least one durable session. The caller must hold the
     * provider-evidence capability; the Meet adapter re-reads and re-assesses the durable evidence
     * before calling here. An existing manual outcome is never replaced.
     *
     * @param array<string,mixed> $evidence
     * @return array{outcome_id:int,created:bool,state?:string,source:string,provider_code:string}
     */
    public function recordProviderDelivered(string $confirmationUid, array $evidence, string $key): array {
        if (!current_user_can('dzn_ingest_canonical_attendance_evidence')) throw new \RuntimeException('Unauthorized');
        if (!ProviderEvidenceSystemActor::isConfigured()) throw new \RuntimeException('provider_evidence_system_actor_unconfigured');
        if (trim($key) === '') throw new \InvalidArgumentException('intro_attendance_command_key_required');
        $confirmation = $this->repository->confirmationByUid($confirmationUid);
        if (!$confirmation) throw new \InvalidArgumentException('intro_booking_not_found');
        if (trim((string) ($evidence['provider_code'] ?? '')) !== 'google_meet') throw new \InvalidArgumentException('intro_attendance_provider_invalid');
        if ((string) ($evidence['rule_version'] ?? '') !== CanonicalAttendanceRule::RULE_VERSION) throw new \InvalidArgumentException('intro_attendance_rule_invalid');
        if ((int) ($evidence['threshold_seconds'] ?? 0) !== CanonicalAttendanceRule::THRESHOLD_SECONDS) throw new \InvalidArgumentException('intro_attendance_threshold_invalid');
        if ((int) ($evidence['qualifying_seconds'] ?? 0) < CanonicalAttendanceRule::THRESHOLD_SECONDS) throw new \InvalidArgumentException('intro_attendance_threshold_not_met');
        if ((string) ($evidence['occurrence_start_utc'] ?? '') !== (string) $confirmation->starts_at_utc || (string) ($evidence['occurrence_end_utc'] ?? '') !== (string) $confirmation->ends_at_utc) {
            throw new \InvalidArgumentException('intro_attendance_occurrence_mismatch');
        }
        $roles = (array) ($evidence['participant_roles'] ?? array());
        if (!in_array('teacher', $roles, true) || !in_array('student', $roles, true)) throw new \InvalidArgumentException('intro_attendance_participant_roles_required');
        if ((int) ($evidence['session_count'] ?? 0) < 1) throw new \InvalidArgumentException('intro_attendance_evidence_missing');
        $this->assertConfirmationNotSuspended($confirmation);
        $recorded = $this->recordOutcome($confirmation, self::OUTCOME_DELIVERED, '', self::SOURCE_PROVIDER, (int) get_current_user_id());
        return array_merge($recorded, array('source' => self::SOURCE_PROVIDER, 'provider_code' => 'google_meet'));
    }

    /**
     * Record the owner-policy default completion for an ended introductory class.
     *
     * An introduction that ended is delivered unless the Teacher or an Administrator recorded a
     * different outcome first, because the continuation payment link must never wait on provider
     * evidence that may not settle. The caller attempts the provider-evidence assessment first, so
     * this source appears only when no qualifying assessment existed at the deadline. A wrong
     * completion is recoverable without a second payment: the Administrator schedules a replacement
     * introduction, and `AdministratorIntroBookingService` never creates a payment obligation.
     *
     * It runs only under the dedicated post-intro automation principal — the same identity that
     * already advances the preparation and sends the invitation — so no capability is widened.
     *
     * @return array{outcome_id:int,created:bool,state?:string,source:string,provider_code:string}
     */
    public function recordAutomaticCompletion(string $confirmationUid, string $key): array {
        if (trim($key) === '') throw new \InvalidArgumentException('intro_attendance_command_key_required');
        if ((int) get_current_user_id() < 1 || (int) get_current_user_id() !== PostIntroSystemActor::ensure()) throw new \RuntimeException('Unauthorized');
        $confirmation = $this->repository->confirmationByUid($confirmationUid);
        if (!$confirmation) throw new \InvalidArgumentException('intro_booking_not_found');
        if (EmergencySuspensionService::occurrenceSuspended((int) ($confirmation->teacher_id ?? 0), (string) $confirmation->starts_at_utc, (string) $confirmation->ends_at_utc)) {
            throw new \InvalidArgumentException('intro_suspended_under_bcp_001');
        }
        $note = 'Automatically recorded as delivered: the class ended and no qualifying Google Meet participant evidence was available within the '
            . (self::AUTOMATIC_COMPLETION_GRACE_SECONDS / 60) . '-minute assessment deadline.';
        $recorded = $this->recordOutcome($confirmation, self::OUTCOME_DELIVERED, $note, self::SOURCE_AUTOMATIC, (int) get_current_user_id());
        return array_merge($recorded, array('source' => self::SOURCE_AUTOMATIC, 'provider_code' => 'google_meet'));
    }

    /** DZN-BCP-001 protected-occurrence gate shared by every manual/provider/admin entry point. */
    private function assertConfirmationNotSuspended(object $confirmation): void {
        if (EmergencySuspensionService::occurrenceSuspended(
            (int) ($confirmation->teacher_id ?? 0),
            (string) ($confirmation->starts_at_utc ?? ''),
            (string) ($confirmation->ends_at_utc ?? '')
        )) {
            throw new \InvalidArgumentException('intro_suspended_under_bcp_001');
        }
    }

    private function recordOutcome(object $confirmation, string $outcome, string $note, string $source, int $recordedBy): array {
        if (!in_array($outcome, array(self::OUTCOME_DELIVERED, self::OUTCOME_STUDENT_NO_SHOW, self::OUTCOME_TEACHER_CANCELLED, self::OUTCOME_STUDENT_CANCELLED), true)) {
            throw new \InvalidArgumentException('intro_outcome_invalid');
        }
        if ($confirmation->privacy_erased_at !== null) throw new \InvalidArgumentException('intro_booking_unavailable');
        if ($confirmation->state !== 'confirmed') throw new \InvalidArgumentException('intro_booking_not_confirmed');
        if ((string) $confirmation->ends_at_utc > gmdate('Y-m-d H:i:s')) throw new \InvalidArgumentException('intro_not_finished');
        if ((string) $confirmation->ends_at_utc < self::ELIGIBLE_FROM) throw new \InvalidArgumentException('intro_outcome_outside_window');
        if ($source === 'teacher_portal' && !ManualAttendanceWindowRule::open((string) $confirmation->ends_at_utc)) throw new \InvalidArgumentException('manual_attendance_window_expired');
        if ((int) ($confirmation->student_id ?? 0) < 1) throw new \InvalidArgumentException('student_identity_unresolved');
        $this->assertConfirmationNotSuspended($confirmation);

        $lockStudentId = (int) $confirmation->student_id;
        PostIntroBookingLock::acquire($lockStudentId);
        try {
            // Re-read the booking under the booking lock: a cancellation that won the lock first
            // must refuse outcome/preparation creation instead of leaving a live invitation.
            $freshConfirmation = $this->repository->confirmationById((int) $confirmation->id);
            if ($freshConfirmation) $confirmation = $freshConfirmation;
            if ($confirmation->privacy_erased_at !== null) throw new \InvalidArgumentException('intro_booking_unavailable');
            if ((string) $confirmation->state !== 'confirmed') throw new \InvalidArgumentException('intro_booking_not_confirmed');
            $this->assertConfirmationNotSuspended($confirmation);

            $existing = $this->repository->outcomeByBooking((int) $confirmation->booking_request_id);
            if ($existing) {
                if ((string) $existing->outcome !== $outcome) throw new \InvalidArgumentException('intro_outcome_already_recorded');
                // The outcome may have committed while preparation failed before its checkpoint was
                // saved. Replaying the Teacher command must resume preparation for the durable
                // outcome instead of returning success with no invitation path.
                $prepared = $this->prepare((int) $existing->id);
                return array('outcome_id' => (int) $existing->id, 'created' => false, 'state' => (string) $prepared['state']);
            }

            $now = gmdate('Y-m-d H:i:s');
            try {
                $id = $this->repository->insertOutcome(array(
                    'uid' => Identifier::uid(),
                    'booking_request_id' => (int) $confirmation->booking_request_id,
                    'confirmation_id' => (int) $confirmation->id,
                    'teacher_id' => (int) $confirmation->teacher_id,
                    'student_id' => (int) $confirmation->student_id,
                    'outcome' => $outcome,
                    'note' => $note === '' ? null : mb_substr($note, 0, 500),
                    'occurred_at' => (string) $confirmation->ends_at_utc,
                    'source' => $source,
                    'recorded_by' => $recordedBy,
                    'recorded_at' => $now,
                    'created_at' => $now,
                ));
            } catch (\Throwable $error) {
                $winner = $this->repository->outcomeByBooking((int) $confirmation->booking_request_id);
                if ($winner) {
                    if ((string) $winner->outcome !== $outcome) throw new \InvalidArgumentException('intro_outcome_already_recorded');
                    $prepared = $this->prepare((int) $winner->id);
                    return array('outcome_id' => (int) $winner->id, 'created' => false, 'state' => (string) $prepared['state']);
                }
                throw $error;
            }

            $this->prepare($id);
            return array('outcome_id' => $id, 'created' => true);
        } finally {
            PostIntroBookingLock::release($lockStudentId);
        }
    }

    /**
     * Run or resume preparation for one recorded outcome.
     *
     * @return array{preparation_id:int,state:string,created:bool}
     */
    public function prepare(int $outcomeId): array {
        $outcome = $this->outcome($outcomeId);
        $lockStudentId = (int) ($outcome->student_id ?? 0);
        if ($lockStudentId < 1) {
            $hint = $this->repository->confirmationById((int) $outcome->confirmation_id);
            $lockStudentId = (int) ($hint->student_id ?? 0);
        }
        if ($lockStudentId > 0) PostIntroBookingLock::acquire($lockStudentId);
        try {
            $confirmation = $this->repository->confirmationById((int) $outcome->confirmation_id);
            if (!$confirmation) throw new \RuntimeException('intro_booking_missing');
            // Serialize with booking cancellation and revalidate the confirmation under lock before
            // creating or completing any preparation artefact or invitation.
            if ((string) $confirmation->state !== 'confirmed') {
                $existing = $this->repository->preparationByBooking((int) $outcome->booking_request_id);
                if (!$existing) throw new \InvalidArgumentException('intro_booking_not_confirmed');
                $existingState = (string) $existing->state;
                $existingCode = (string) ($existing->exception_code ?? '');
                $closureReason = $this->bookingClosureReason((int) $outcome->booking_request_id, $existing);
                $preserveTerminal = in_array($existingState, array('expired', 'exception'), true)
                    && ($existingCode === $closureReason
                        || $existingCode === PostIntroCancellationService::REASON_NO_SHOW
                        || ($existingCode === 'intro_student_no_show' && $closureReason === PostIntroCancellationService::REASON_NO_SHOW));
                if (!$preserveTerminal && in_array($existingState, array('preparing', 'prepared', 'checkout_pending', 'expired', 'exception'), true)) {
                    $this->repository->updatePreparation((int) $existing->id, array(
                        'state' => 'expired',
                        'exception_code' => $closureReason,
                        'exception_detail' => $closureReason === PostIntroCancellationService::REASON_NO_SHOW
                            ? 'The introductory booking was recorded as a Student no-show before the continuation could be prepared.'
                            : 'The introductory booking was closed before the continuation could be prepared.',
                        'offer_id' => null,
                        'offer_uid' => null,
                        'last_attempt_at' => gmdate('Y-m-d H:i:s'),
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ));
                }
                $this->repository->cancelQueuedInvitation((int) $outcome->booking_request_id, $closureReason, gmdate('Y-m-d H:i:s'));
                $current = $this->repository->preparation((int) $existing->id);
                return array('preparation_id' => (int) $existing->id, 'state' => $current ? (string) $current->state : $existingState, 'created' => false);
            }
            $preparation = $this->preparationFor($outcome, $confirmation);
            if ($preparation === null) throw new \RuntimeException('post_intro_preparation_unavailable');

            if (in_array((string) $preparation->state, array('prepared', 'checkout_pending', 'payment_received', 'activated', 'expired'), true)) {
                return array('preparation_id' => (int) $preparation->id, 'state' => (string) $preparation->state, 'created' => false);
            }

            if ((string) $outcome->outcome !== self::OUTCOME_DELIVERED) {
                $code = (string) $outcome->outcome === self::OUTCOME_STUDENT_NO_SHOW ? 'intro_student_no_show' : 'intro_cancelled';
                $this->repository->updatePreparation((int) $preparation->id, array(
                    'state' => 'exception',
                    'exception_code' => $code,
                    'exception_detail' => 'The introductory lesson was not delivered; automatic continuation was not started.',
                    'last_attempt_at' => gmdate('Y-m-d H:i:s'),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ));
                return array('preparation_id' => (int) $preparation->id, 'state' => 'exception', 'created' => false);
            }

            global $wpdb;
            $lockName = 'dzn_post_intro_prepare_' . (int) $preparation->id;
            $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lockName));
            if ($locked === null || $locked === false) throw new \RuntimeException('post_intro_preparation_lock_unavailable');
            if ((string) $locked !== '1') {
                // Another attempt owns this preparation. Return its durable state; never poison it.
                $current = $this->repository->preparation((int) $preparation->id);
                return array('preparation_id' => (int) $preparation->id, 'state' => $current ? (string) $current->state : 'preparing', 'created' => false);
            }

            try {
                $this->repository->updatePreparation((int) $preparation->id, array(
                    'state' => 'preparing',
                    'exception_code' => null,
                    'exception_detail' => null,
                    'last_attempt_at' => gmdate('Y-m-d H:i:s'),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ));

                try {
                    // Re-read the confirmation under the preparation lock as the final guard before
                    // advance() creates slot, proposal, invitation or other durable artefacts.
                    $confirmation = $this->repository->confirmationById((int) $outcome->confirmation_id);
                    if (!$confirmation || (string) $confirmation->state !== 'confirmed') {
                        $currentPreparation = $this->repository->preparation((int) $preparation->id);
                        $closureReason = $this->bookingClosureReason((int) $outcome->booking_request_id, $currentPreparation);
                        $currentState = $currentPreparation ? (string) $currentPreparation->state : '';
                        $currentCode = $currentPreparation ? (string) ($currentPreparation->exception_code ?? '') : '';
                        if ($currentState !== 'expired' || $currentCode !== $closureReason || (int) ($currentPreparation->offer_id ?? 0) !== 0) {
                            $this->repository->updatePreparation((int) $preparation->id, array(
                                'state' => 'expired',
                                'exception_code' => $closureReason,
                                'exception_detail' => $closureReason === PostIntroCancellationService::REASON_NO_SHOW
                                    ? 'The introductory booking was recorded as a Student no-show while the continuation was preparing.'
                                    : 'The introductory booking was closed while the continuation was preparing.',
                                'offer_id' => null,
                                'offer_uid' => null,
                                'last_attempt_at' => gmdate('Y-m-d H:i:s'),
                                'updated_at' => gmdate('Y-m-d H:i:s'),
                            ));
                        }
                        $this->repository->cancelQueuedInvitation((int) $outcome->booking_request_id, $closureReason, gmdate('Y-m-d H:i:s'));
                        return array('preparation_id' => (int) $preparation->id, 'state' => 'expired', 'created' => false);
                    }
                    $administrativeCompletion = (string) $outcome->source === 'administrator_completion';
                    $preparation = PostIntroSystemActor::run(fn() => $this->advance($preparation, $confirmation, $administrativeCompletion));
                    return array('preparation_id' => (int) $preparation->id, 'state' => (string) $preparation->state, 'created' => false);
                } catch (\Throwable $error) {
                    $code = $this->controlledCode($error);
                    do_action('dzn_post_intro_preparation_failed', (int) $preparation->id, get_class($error));
                    // A concurrent replay may have completed while this attempt failed. Never overwrite
                    // a durable prepared/paid/activated state with a spurious exception.
                    $current = $this->repository->preparation((int) $preparation->id);
                    if ($current && in_array((string) $current->state, array('prepared', 'checkout_pending', 'payment_received', 'activated', 'expired'), true)) {
                        return array('preparation_id' => (int) $current->id, 'state' => (string) $current->state, 'created' => false);
                    }
                    $this->repository->updatePreparation((int) $preparation->id, array(
                        'state' => 'exception',
                        'exception_code' => $code,
                        'exception_detail' => $this->safeDetail($error),
                        'last_attempt_at' => gmdate('Y-m-d H:i:s'),
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ));
                    return array('preparation_id' => (int) $preparation->id, 'state' => 'exception', 'created' => false);
                }
            } finally {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
            }
        } finally {
            if ($lockStudentId > 0) PostIntroBookingLock::release($lockStudentId);
        }
    }

    /**
     * Resolve the recorded booking closure reason without downgrading a Student no-show.
     */
    private function bookingClosureReason(int $bookingRequestId, ?object $preparation = null): string {
        $existingCode = $preparation ? (string) ($preparation->exception_code ?? '') : '';
        if ($existingCode === PostIntroCancellationService::REASON_NO_SHOW || $existingCode === 'intro_student_no_show') {
            return PostIntroCancellationService::REASON_NO_SHOW;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'dzn_booking_request_cancellations';
        $recorded = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT reason_code FROM {$table} WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1",
            $bookingRequestId
        ));
        if ($recorded === IntroLessonLifecycleService::NO_SHOW_REASON) {
            return PostIntroCancellationService::REASON_NO_SHOW;
        }
        if ($recorded !== '') {
            return PostIntroCancellationService::REASON_CANCELLED;
        }
        if ($existingCode === PostIntroCancellationService::REASON_CANCELLED) {
            return PostIntroCancellationService::REASON_CANCELLED;
        }
        return PostIntroCancellationService::REASON_CANCELLED;
    }

    /** Retry only the preparation workflow; the recorded outcome is never replaced. */
    public function retry(int $preparationId): array {
        $preparation = $this->repository->preparation($preparationId);
        if (!$preparation) throw new \InvalidArgumentException('post_intro_preparation_not_found');
        if (in_array((string) $preparation->state, array('payment_received', 'activated'), true)) {
            return array('preparation_id' => $preparationId, 'state' => (string) $preparation->state, 'created' => false);
        }
        return $this->prepare((int) $preparation->outcome_id);
    }

    private function advance(object $preparation, object $confirmation, bool $administrative = false): object {
        $repository = $this->repository;
        $now = gmdate('Y-m-d H:i:s');
        $prepId = (int) $preparation->id;
        $studentId = (int) $preparation->student_id;
        $teacherId = (int) $preparation->teacher_id;
        $bookingId = (int) $preparation->booking_request_id;

        $student = $repository->student($studentId);
        $teacher = $repository->teacher($teacherId);
        if (!$student || $student->status !== 'active' || $student->archived_at !== null) throw new \RuntimeException('student_not_active');
        if (!$teacher || $teacher->status !== 'active' || $teacher->archived_at !== null) throw new \RuntimeException('teacher_not_available');
        if ($confirmation->privacy_erased_at !== null) throw new \InvalidArgumentException('intro_booking_unavailable');

        [$course, $product, $region] = $this->resolveCommercialContext($preparation, $confirmation, $teacherId);
        $preparation = $this->save($prepId, array(
            'standard_course_id' => (int) $course->id,
            'product_id' => (int) $product->id,
            'region_code' => $region,
            'updated_at' => $now,
        ));

        $introCourseId = (int) ($confirmation->selected_intro_course_id ?? 0);
        if ($introCourseId < 1) throw new \RuntimeException('intro_course_unresolved');
        $introCourse = $repository->course($introCourseId);
        if (!$introCourse || (string) $introCourse->course_type !== 'introductory' || (string) $introCourse->status !== 'active' || $introCourse->archived_at !== null) {
            throw new \RuntimeException('intro_course_unresolved');
        }
        $lesson = $repository->lessonForBooking($bookingId);
        if (!$lesson) {
            $lessonId = (new LessonService())->create(array(
                'student_id' => $studentId,
                'teacher_id' => $teacherId,
                'course_id' => $introCourseId,
                'lesson_type' => 'introductory',
                'status' => 'draft',
                'booking_request_id' => $bookingId,
            ));
            $lesson = $repository->lessonForBooking($bookingId);
            if (!$lesson || (int) $lesson->id !== $lessonId) throw new \RuntimeException('intro_lesson_persistence_failed');
        }
        if ((int) $lesson->student_id !== $studentId || (int) $lesson->teacher_id !== $teacherId || (int) $lesson->course_id !== $introCourseId || (string) $lesson->lesson_type !== 'introductory' || (int) ($lesson->booking_request_id ?? 0) !== $bookingId) {
            throw new \RuntimeException('intro_lesson_integrity_conflict');
        }
        $preparation = $this->save($prepId, array('intro_lesson_id' => (int) $lesson->id, 'updated_at' => $now));

        // Bind the delivery outcome and the completed lesson to the EXACT occurrence that took
        // place. The outcome row froze the delivered end time when it was recorded; if the
        // confirmation row was edited afterwards, a naive copy would silently repurpose the
        // introductory history (the request #56 seam). Recover the historical occurrence from
        // the attested or audited evidence, or refuse with the missing evidence named.
        $outcome = $repository->outcomeByBooking($bookingId);
        $occurrence = $this->historicalOccurrence($preparation, $confirmation, $outcome);
        $schedule = $repository->currentScheduleVersion((int) $lesson->id);
        if (!$schedule) {
            (new LessonScheduleService())->recordConfirmedBookingOccurrence((int) $lesson->id, array(
                'administrative_completion' => $administrative,
                'booking_request_id' => $bookingId,
                'starts_at_utc' => $occurrence['starts_at_utc'],
                'ends_at_utc' => $occurrence['ends_at_utc'],
                'schedule_timezone' => $occurrence['schedule_timezone'],
                'local_wall_date' => $occurrence['local_wall_date'],
                'local_wall_time' => $occurrence['local_wall_time'],
            ));
            $schedule = $repository->currentScheduleVersion((int) $lesson->id);
        }
        if (!$schedule) throw new \RuntimeException('intro_occurrence_unavailable');
        (new LessonService())->completeIntroductory((int) $lesson->id, (int) $schedule->id);

        $slot = $repository->slotAuthorityForIntro((int) $lesson->id);
        if (!$slot) {
            $next = $this->nextWeeklyWallClock($occurrence['local_wall_date'], $occurrence['local_wall_time'], $occurrence['schedule_timezone']);
            (new CanonicalContinuationService())->recordFirstRegularSlot((int) $lesson->id, array(
                'schedule_timezone' => $occurrence['schedule_timezone'],
                'local_wall_date' => $next['date'],
                'local_wall_time' => $next['time'],
                'authority_basis' => 'confirmed_booking_recurrence',
                'reason_code' => 'confirmed_booking_weekly_slot',
                'ongoing_course_id' => (int) $course->id,
                'duration_minutes' => (int) $course->default_duration_minutes,
                'buffer_minutes' => (int) $course->default_buffer_minutes,
                'evidence_channel' => 'authenticated_platform',
                'evidence_reference' => 'post-intro:' . (string) $preparation->uid,
                'evidence_at' => $now,
            ), 'post-intro-slot-' . (string) $preparation->uid);
            $slot = $repository->slotAuthorityForIntro((int) $lesson->id);
        }
        if (!$slot) throw new \RuntimeException('continuation_slot_unavailable');
        $override = $repository->recurringSlotOverrideForConfirmation((int) $confirmation->id);
        $authorisedTeacherOverride = $override && IntroRecurringSlotOverridePolicy::matches((array) $override, (array) $confirmation);
        if (! $authorisedTeacherOverride) {
            try {
                $this->assertSlotAvailable($teacherId, (string) $slot->starts_at_utc, (string) $slot->ends_at_utc, (int) $course->id, $slot);
            } catch (ContinuationCapacityConflictException $e) {
                if ($e->getMessage() !== 'teacher_unavailable') throw $e;
                (new IntroLessonLifecycleService())->recordSystemAvailabilityOverride(
                    (int) $confirmation->id,
                    (int) $confirmation->booking_request_id,
                    $teacherId,
                    (int) PostIntroSystemActor::ensure(),
                    $occurrence['starts_at_utc'],
                    $occurrence['ends_at_utc'],
                    $occurrence['schedule_timezone'],
                    $occurrence['local_wall_date'],
                    $occurrence['local_wall_time']
                );
            }
        }
        if (CanonicalContinuationRule::expiresAt($occurrence['ends_at_utc']) <= gmdate('Y-m-d H:i:s')) {
            throw new \RuntimeException('continuation_window_expired');
        }
        $preparation = $this->save($prepId, array('slot_authority_id' => (int) $slot->id, 'updated_at' => $now));

        $coordination = (new CoordinationCaseService())->open($bookingId, 'confirmed_booking');
        $caseId = (int) $coordination['case_id'];
        $candidate = (new CoordinationCaseService())->addCandidate($caseId, $teacherId, 'advisory_match', 'confirmed_booking');
        $candidateId = (int) $candidate['candidate_id'];
        $preparation = $this->save($prepId, array('coordination_case_id' => $caseId, 'candidate_id' => $candidateId, 'updated_at' => $now));

        $proposal = $repository->proposalVersionByCandidate($candidateId);
        if (!$proposal) {
            $assent = $repository->currentAssentForCandidate($candidateId);
            if (!$assent) {
                $assentResult = (new TeacherAvailabilityAssentService())->recordConfirmedBookingAcceptance(array(
                    'candidate_id' => $candidateId,
                    'candidate_version' => (int) $candidate['version'],
                    'teacher_id' => $teacherId,
                    'course_id' => (int) $course->id,
                    'delivery_mode' => 'online',
                    'location_scope' => 'not_applicable',
                    'frequency_per_week' => 1,
                    'expected_duration_minutes' => (int) $course->default_duration_minutes,
                    'commencement_window_start' => (string) $slot->starts_at_utc,
                    'commencement_window_end' => gmdate('Y-m-d H:i:s', strtotime((string) $slot->starts_at_utc . ' UTC +7 days')),
                    'timezone' => $occurrence['schedule_timezone'],
                    'conditions_code' => 'none',
                    'attribution_basis' => 'confirmed_booking_teacher_acceptance',
                    'evidence_channel' => 'authenticated_platform',
                    'evidence_reference' => 'post-intro:' . (string) $preparation->uid,
                    'booking_confirmation_uid' => (string) $confirmation->uid,
                    'evidence_at' => $now,
                    'valid_until' => gmdate('Y-m-d H:i:s', strtotime($now . ' UTC +14 days')),
                ), (int) ($confirmation->created_by ?? 0));
                $assentId = (int) $assentResult['assent_id'];
                $fingerprint = (string) $assentResult['fingerprint'];
            } else {
                $assentId = (int) $assent->id;
                $snapshot = $repository->currentAssentSnapshot((int) $assent->snapshot_id);
                if (!$snapshot) throw new \RuntimeException('teacher_assent_snapshot_missing');
                $fingerprint = (string) $snapshot->arrangement_fingerprint;
            }
            $preparation = $this->save($prepId, array('assent_id' => $assentId, 'updated_at' => $now));
            $issued = (new ProposalService())->issueInitial($candidateId, $fingerprint, 'post-intro-proposal-' . (string) $preparation->uid);
            $proposal = $repository->proposalVersion($issued['version_id']);
            if (!$proposal) throw new \RuntimeException('proposal_persistence_failed');
        }
        // A proposal captured for the introductory Course (or any other Course) must never be
        // reused for the standard continuation: the arrangement it produces could not fund a Term.
        PostIntroCourseContinuity::assertAligned((int) $course->id, array(
            'proposal_version' => (int) ($proposal->course_id ?? 0),
        ));
        $preparation = $this->save($prepId, array(
            'proposal_family_id' => (int) $proposal->proposal_family_id,
            'proposal_option_id' => (int) $proposal->proposal_option_id,
            'proposal_version_id' => (int) $proposal->id,
            'state' => 'prepared',
            'prepared_at' => $now,
            'updated_at' => $now,
        ));

        $repository->insertNotificationIfMissing((int) $confirmation->delivery_id, (int) $confirmation->id, 'post_intro_invitation', $now);
        self::publishInvitationEvent((int) $confirmation->id, (int) $confirmation->student_id, (int) $course->id);
        return $preparation;
    }

    /** Rule-engine publication for the invitation event; fail-soft so legacy delivery is never blocked. */
    private static function publishInvitationEvent(int $confirmationId, int $studentId, int $courseId): void {
        try {
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT s.display_name AS student_name, t.display_name AS teacher_name,
                        cr.name_fa AS course_name, cr.name_en AS course_name_en
                   FROM {$wpdb->prefix}dzn_booking_request_confirmations c
                   JOIN {$wpdb->prefix}dzn_booking_requests r ON r.id = c.booking_request_id
                   JOIN {$wpdb->prefix}dzn_students s ON s.id = r.student_id
                   JOIN {$wpdb->prefix}dzn_teachers t ON t.id = c.teacher_id
                   LEFT JOIN {$wpdb->prefix}dzn_courses cr ON cr.id = COALESCE(NULLIF(r.selected_intro_course_id, 0), %d)
                  WHERE c.id = %d LIMIT 1",
                $courseId, $confirmationId
            ));
            $facts = array(
                'student_id' => $studentId,
                'course' => !empty($row->course_name) ? (string) $row->course_name : (string) ($row->course_name_en ?? ''),
                'name' => (string) ($row->student_name ?? ''),
                'teacher' => (string) ($row->teacher_name ?? ''),
                'portal_url' => home_url('/student-portal/'),
            );
            \Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleEventPublisher::dispatch(
                'post_intro.invitation.student', 'post_intro_preparation', $confirmationId, $facts,
                'post_intro_invitation:' . $confirmationId
            );
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_notification_rule_publish_failed', 'post_intro.invitation.student', (string) $error->getMessage());
        }
    }

    private function preparationFor(object $outcome, object $confirmation): ?object {
        $repository = $this->repository;
        $preparation = $repository->preparationByBooking((int) $outcome->booking_request_id);
        if ($preparation) return $preparation;
        $now = gmdate('Y-m-d H:i:s');
        try {
            $id = $repository->insertPreparation(array(
                'uid' => Identifier::uid(),
                'booking_request_id' => (int) $outcome->booking_request_id,
                'outcome_id' => (int) $outcome->id,
                'student_id' => (int) $outcome->student_id,
                'teacher_id' => (int) $outcome->teacher_id,
                'state' => 'preparing',
                'last_attempt_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            return $repository->preparation($id);
        } catch (\Throwable $error) {
            $winner = $repository->preparationByBooking((int) $outcome->booking_request_id);
            if ($winner) return $winner;
            throw $error;
        }
    }

    private function outcome(int $outcomeId): object {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}dzn_booking_request_intro_outcomes WHERE id=%d", $outcomeId));
        if (!$row) throw new \InvalidArgumentException('intro_outcome_not_found');
        return $row;
    }

    private function resolveCommercialContext(object $preparation, object $confirmation, int $teacherId): array {
        $repository = $this->repository;
        $instrumentId = (int) ($confirmation->requested_instrument_id ?? 0);
        if ($instrumentId < 1) throw new \RuntimeException('standard_course_unresolved');
        $courses = $repository->standardCoursesForInstrument($instrumentId);
        if (count($courses) !== 1) throw new \RuntimeException('standard_course_unresolved');
        $course = $courses[0];
        if (!$repository->teacherEligibleForCourse($teacherId, (int) $course->id)) throw new \RuntimeException('teacher_not_eligible_for_standard_course');

        $products = $repository->productsForCourse((int) $course->id);
        if (count($products) !== 1) throw new \RuntimeException('commercial_product_unresolved');
        $product = $products[0];

        // Every country without a supported regional price settles in the USD default. This is
        // the same authority the public ledger and the introductory price use, so a Student can
        // always book and continue even when their country has no local currency.
        //
        // The booking's first contact snapshot can be empty (imported or manually created
        // introductions), which must not silently price a supported country in USD. The
        // Student's canonical profile country is the next authority before that default.
        $country = strtoupper(trim((string) ($confirmation->country ?? '')));
        if (!RegionalPricingRule::supportsCountry($country)) {
            $profileCountry = strtoupper(trim((string) ($repository->studentCountry((int) ($confirmation->student_id ?? 0)) ?? '')));
            if (RegionalPricingRule::supportsCountry($profileCountry)) $country = $profileCountry;
        }
        $region = RegionalPricingRule::regionForCountry($country);
        $price = $repository->priceForProductRegion((int) $product->id, $region);
        // A newly supported currency has no course price until the operator saves its regional
        // amount. The USD default answers in the meantime so a continuation never fails to price.
        if (!$price && $region !== RegionalPricingRule::DEFAULT_REGION) {
            $region = RegionalPricingRule::DEFAULT_REGION;
            $price = $repository->priceForProductRegion((int) $product->id, $region);
        }
        if (!$price) throw new \RuntimeException('commercial_price_unresolved');

        return array($course, $product, $region);
    }

    private function nextWeeklyWallClock(string $date, string $time, string $timezone): array {
        $zone = new \DateTimeZone($timezone);
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        if (!$day || $day->format('Y-m-d') !== $date) throw new \RuntimeException('continuation_slot_wall_clock_invalid');
        // The confirmed booking is the ongoing Teacher authority, but the weekly recurrence must
        // still anchor on a future occurrence. A late outcome must never create a past slot.
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $next = $day->modify('+7 days');
        $attempts = 0;
        while ($attempts < 520) {
            $targetDate = $next->format('Y-m-d');
            $candidate = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $targetDate . ' ' . $time, $zone);
            // Reject a wall clock that does not exist on the target date (a DST spring-forward
            // gap). PHP would otherwise silently normalise 02:30 to 03:30 and move the whole
            // recurring series by an hour.
            if (!$candidate || $candidate->format('Y-m-d H:i:s') !== $targetDate . ' ' . $time) {
                throw new \RuntimeException('continuation_slot_wall_clock_invalid');
            }
            if ($candidate->setTimezone(new \DateTimeZone('UTC')) > $now) break;
            $next = $next->modify('+7 days');
            $attempts++;
        }
        if ($attempts >= 520) throw new \RuntimeException('continuation_slot_wall_clock_invalid');
        return array('date' => $targetDate, 'time' => $time);
    }

    /**
     * The exact occurrence the delivery outcome was recorded for.
     *
     * The confirmation row is authoritative while it still matches the frozen outcome time. When
     * a later reschedule edited the confirmation, the original occurrence is recovered from the
     * administrator attestation or the reschedule audit trail; if neither exists, the refusal
     * names the missing evidence and the operator must attest the historical occurrence.
     *
     * @return array{starts_at_utc:string,ends_at_utc:string,schedule_timezone:string,local_wall_date:string,local_wall_time:string}
     */
    private function historicalOccurrence(object $preparation, object $confirmation, ?object $outcome): array {
        $timezone = (string) $confirmation->schedule_timezone;
        $confirmationFacts = array(
            'starts_at_utc' => (string) $confirmation->starts_at_utc,
            'ends_at_utc' => (string) $confirmation->ends_at_utc,
            'schedule_timezone' => $timezone,
            'local_wall_date' => (string) $confirmation->local_wall_date,
            'local_wall_time' => (string) $confirmation->local_wall_time,
        );
        if ($outcome === null || $outcome->occurred_at === $confirmation->ends_at_utc) return $confirmationFacts;
        $outcomeEnds = (string) $outcome->occurred_at;
        $missing = fn (string $piece) => new ContinuationCapacityConflictException('historical_occurrence_evidence_missing',
            'The recorded outcome ends at ' . $outcomeEnds . ' UTC but the confirmation was later edited to ' . (string) $confirmation->ends_at_utc . ' UTC. The original occurrence cannot be reconstructed: ' . $piece . '. Attest the historical occurrence from the Academy case to proceed.'
        );
        $attestation = $this->repository->occurrenceAttestationForRequest((int) $preparation->booking_request_id);
        if ($attestation) {
            return array(
                'starts_at_utc' => (string) $attestation->starts_at_utc,
                'ends_at_utc' => (string) $attestation->ends_at_utc,
                'schedule_timezone' => (string) $attestation->schedule_timezone,
                'local_wall_date' => (string) $attestation->local_wall_date,
                'local_wall_time' => (string) $attestation->local_wall_time,
            );
        }
        $audit = $this->repository->firstRescheduleAuditForRequest((int) $preparation->booking_request_id);
        if (!$audit) throw $missing('no intro reschedule audit record exists');
        $detail = json_decode((string) $audit->safe_detail, true);
        $previousStarts = (string) (is_array($detail) ? ($detail['previous_starts_at_utc'] ?? '') : '');
        if ($previousStarts === '' || strtotime($previousStarts . ' UTC') === false) throw $missing('the reschedule audit names no previous start');
        if (strtotime($previousStarts . ' UTC') >= strtotime($outcomeEnds . ' UTC')) throw $missing('the reschedule audit contradicts the recorded outcome');
        return $this->wallFactsFor($previousStarts, $outcomeEnds, $timezone);
    }

    /** @return array{starts_at_utc:string,ends_at_utc:string,schedule_timezone:string,local_wall_date:string,local_wall_time:string} */
    private function wallFactsFor(string $startsAtUtc, string $endsAtUtc, string $timezone): array {
        try {
            $start = new \DateTime($startsAtUtc . ' UTC');
            $start->setTimezone(new \DateTimeZone($timezone));
        } catch (\Throwable) {
            throw new ContinuationCapacityConflictException('historical_occurrence_evidence_missing',
                'The historical occurrence cannot be projected into the recorded timezone; attest the historical occurrence from the Academy case to proceed.'
            );
        }
        return array(
            'starts_at_utc' => $startsAtUtc,
            'ends_at_utc' => $endsAtUtc,
            'schedule_timezone' => $timezone,
            'local_wall_date' => $start->format('Y-m-d'),
            'local_wall_time' => $start->format('H:i:s'),
        );
    }

    /** The published Teacher availability must cover the committed weekly slot. */
    private function assertSlotAvailable(int $teacherId, string $startsAtUtc, string $endsAtUtc, ?int $courseId = null, ?object $slot = null): void {
        $label = $this->slotLabelFor($slot, $startsAtUtc);
        $unavailable = fn (string $uncovered) => new ContinuationCapacityConflictException('teacher_unavailable',
            'Teacher #' . $teacherId . ' ' . $label . ' is outside published availability (first uncovered from ' . self::utcShort($uncovered) . ' UTC). Record an availability override to accept it.'
        );
        try {
            $availability = new TeacherAvailabilityService(); $segments = $availability->effective($teacherId, $startsAtUtc, $endsAtUtc, $courseId ? $availability->instrumentIdForCourse($courseId) : null);
        } catch (\Throwable $error) {
            throw $unavailable($startsAtUtc);
        }
        $cursor = $startsAtUtc;
        foreach ($segments as $segment) {
            if ((string) ($segment['state'] ?? '') === 'blocked') continue;
            if ((string) $segment['starts_at_utc'] > $cursor) break;
            if ((string) $segment['ends_at_utc'] <= $cursor) continue;
            $cursor = (string) $segment['ends_at_utc'];
            if ($cursor >= $endsAtUtc) return;
        }
        throw $unavailable($cursor);
    }

    /** Single-line weekly-slot label preferring the local wall clock, falling back to the UTC anchor. */
    private function slotLabelFor(?object $slot, string $startsAtUtc): string {
        if ($slot && (string) $slot->local_wall_date !== '' && (string) $slot->local_wall_time !== '') {
            $tz = (string) $slot->schedule_timezone !== '' ? ' (' . (string) $slot->schedule_timezone . ')' : '';
            return 'weekly slot ' . (string) $slot->local_wall_date . ' ' . (string) $slot->local_wall_time . $tz;
        }
        return 'weekly slot ' . self::utcShort($startsAtUtc) . ' UTC';
    }

    /** UTC DB timestamp to the minute (`Y-m-d H:i`), so the operator detail stays compact. */
    private static function utcShort(string $utc): string { return strlen($utc) >= 16 ? substr($utc, 0, 16) : $utc; }

    private function save(int $id, array $changes): object {
        $this->repository->updatePreparation($id, $changes);
        $row = $this->repository->preparation($id);
        if (!$row) throw new \RuntimeException('post_intro_preparation_missing');
        return $row;
    }

    private function controlledCode(\Throwable $error): string {
        $message = trim($error->getMessage());
        if (preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1) return $message;
        return 'post_intro_preparation_failed';
    }

    private function safeDetail(\Throwable $error): string {
        if ($error instanceof ContinuationCapacityConflictException) return $error->detail();
        $message = trim($error->getMessage());
        if (preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1) return $message;
        // A non-code throw would otherwise be redacted into a generic sentence, which makes the
        // real failure undiagnosable. Surface the class + message (single line, bounded) so an
        // operator on the protected Post-intro automation page can see exactly what tripped.
        $detail = get_class($error) . ': ' . $message;
        $detail = preg_replace('/\s+/', ' ', $detail);
        return mb_substr($detail, 0, 480);
    }
}
