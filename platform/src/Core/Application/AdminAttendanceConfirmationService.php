<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;

/**
 * Administrator attendance confirmation and canonical status correction.
 *
 * This is a thin application boundary over Phase-P attendance authority and Phase-O delivery
 * authority. The administrator records explicit human evidence and a correction reason, then the
 * existing canonical authorities apply the selected status. LiveKit presence is never used as
 * evidence. The canonical commands, decisions and audit rows remain the only durable record.
 */
final class AdminAttendanceConfirmationService {
    public const CAPABILITY = 'dzn_manage_canonical_attendance_review';
    public const STATUSES = array('delivered','student_no_show','interruption','teacher_non_delivery','cancelled','review_required','record_no_change','reassess');
    public const CANCEL_CAUSES = array('student','teacher','mutual','academy_technical');
    public static function cancelCauses(): array {
        return array('mutual'=>'Mutual agreement','teacher'=>'Teacher unavailable','academy_technical'=>'Academy technical failure','student'=>'Student requested cancellation');
    }
    private const CHANNELS = array('staff_record','authenticated_platform','document_reference');
    private const DELIVERY_STATUSES = array('delivered','student_no_show','interruption');

    public function confirm(int $lessonId, int $scheduleVersionId, array $input, string $rawKey): array {
        if (!current_user_can(self::CAPABILITY)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1 || $scheduleVersionId < 1) throw new \InvalidArgumentException('canonical_occurrence_required');
        $reference = trim((string) ($input['evidence_reference'] ?? ''));
        if ($reference === '' || strlen($reference) > 191 || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
            throw new \InvalidArgumentException('attendance_evidence_reference_required');
        }
        $observedInput = trim((string) ($input['observed_at'] ?? ''));
        $channel = (string) ($input['evidence_channel'] ?? 'staff_record');
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new \InvalidArgumentException('attendance_evidence_channel_invalid');
        }
        $key = trim($rawKey);
        if ($key === '') throw new \InvalidArgumentException('attendance_command_key_required');

        // Resolve the exact occurrence identity this staff evidence names. The mutable state gate
        // (applicable, started, ended, not cancelled) is deliberately not read here: it is
        // revalidated inside the intake transaction under the canonical occurrence locks, before
        // any case or claim exists. A successful replay therefore converges even if the occurrence
        // changed after the original command committed.
        global $wpdb;
        $schedule = $wpdb->get_row($wpdb->prepare(
            "SELECT v.starts_at_utc,v.ends_at_utc,l.teacher_id,l.record_model AS lesson_model
               FROM {$wpdb->prefix}dzn_canonical_lesson_schedule_versions v
               INNER JOIN {$wpdb->prefix}dzn_lessons l ON l.id=v.lesson_id
              WHERE v.id=%d AND v.lesson_id=%d
              LIMIT 1",
            $scheduleVersionId,
            $lessonId
        ));
        if (!$schedule) throw new \InvalidArgumentException('canonical_occurrence_required');
        if ((string) ($schedule->lesson_model ?? '') !== 'canonical_term_lesson_v1') {
            throw new \InvalidArgumentException('canonical_occurrence_required');
        }
        $endsAt = trim((string) ($schedule->ends_at_utc ?? ''));
        if ($endsAt === '') throw new \InvalidArgumentException('canonical_occurrence_required');
        if (EmergencySuspensionService::occurrenceSuspended((int) ($schedule->teacher_id ?? 0), (string) ($schedule->starts_at_utc ?? ''), $endsAt)) {
            throw new \InvalidArgumentException('lesson_suspended_under_bcp_001');
        }

        // The default observation instant is the occurrence end, a stable canonical fact. A retry
        // after a lost response therefore sends the same canonical payload and replays the claim
        // instead of recording a second piece of evidence in a later second.
        $observedAt = $observedInput !== '' ? $observedInput : $endsAt;
        if (!CanonicalAttendanceValidator::utc($observedAt)) throw new \InvalidArgumentException('attendance_observed_at_invalid');

        $intake = new CanonicalAttendanceIntakeService();
        $claim = $intake->submitClaim($lessonId, $scheduleVersionId, array(
            'claim_kind' => 'attendance_claim',
            'observed_at' => $observedAt,
            'reason_code' => 'administrator_attendance_confirmation',
            'evidence_reference' => $reference,
        ), $key . ':claim', true);

        $repository = new CanonicalAttendanceRepository();
        $case = $repository->caseFor($lessonId, $scheduleVersionId, true);
        if (!$case) throw new \RuntimeException('canonical_attendance_case_required');
        $caseId = (int) $case->id;
        $state = (string) $case->state;
        if ($state === 'settled') {
            $this->audit($lessonId, $scheduleVersionId, $caseId, 'already_settled', $channel);
            return array('case_id' => $caseId, 'state' => 'settled', 'idempotent' => true, 'claim' => $claim);
        }
        if (!in_array($state, array('open', 'ready_for_review', 'settlement_pending'), true)) {
            throw new \RuntimeException('attendance_case_not_confirmable');
        }
        $decision = $intake->adjudicate($caseId, array(
            'expected_case_version' => (int) $case->case_version,
            'adjudication' => 'settle_delivered',
        ), $key . ':decision');
        $this->audit($lessonId, $scheduleVersionId, $caseId, 'settled', $channel);
        return array('case_id' => $caseId, 'state' => 'settled', 'idempotent' => false, 'claim' => $claim, 'decision' => $decision);
    }

    /**
     * Apply one selected canonical attendance status through the existing authorities.
     *
     * - delivered uses the staff claim + settle_delivered attendance path (Lesson completion and
     *   Finance orchestration included); a prior no-show or interruption is corrected through the
     *   delivery authority first, while an academy obligation remains protected.
     * - student_no_show and interruption use the canonical delivery outcome authority, complete the
     *   Lesson when needed and hand Finance to the existing orchestration; they never remove an
     *   academy obligation.
     * - teacher_non_delivery and review_required use the attendance case claim + adjudication path;
     *   they preserve academy obligations and completion reconciliation history.
     * - record_no_change closes an open attendance case without changing canonical truth.
     * - reassess re-runs the current evidence assessment and converges eligible settlement.
     *
     * Every action requires an evidence reference and a bounded correction reason; the append-only
     * administrator audit records a digest of the reference and the correction reason. Retries with
     * the same action key replay instead of creating duplicate evidence, decisions, outcomes,
     * completion events or Finance snapshots.
     */
    public function applyStatus(int $lessonId, int $scheduleVersionId, array $input, string $rawKey): array {
        if (!current_user_can(self::CAPABILITY)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1 || $scheduleVersionId < 1) throw new \InvalidArgumentException('canonical_occurrence_required');
        $status = (string) ($input['attendance_status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) throw new \InvalidArgumentException('attendance_status_invalid');
        $reference = trim((string) ($input['evidence_reference'] ?? ''));
        if ($reference === '' || strlen($reference) > 191 || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
            throw new \InvalidArgumentException('attendance_evidence_reference_required');
        }
        $reason = trim((string) ($input['correction_reason'] ?? ''));
        $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason) : strlen($reason);
        if ($reasonLength < 3 || $reasonLength > 500 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $reason) === 1) {
            throw new \InvalidArgumentException('attendance_correction_reason_required');
        }
        $channel = (string) ($input['evidence_channel'] ?? 'staff_record');
        if (!in_array($channel, self::CHANNELS, true)) throw new \InvalidArgumentException('attendance_evidence_channel_invalid');
        $cause = trim((string) ($input['cause_code'] ?? ''));
        if ($status === 'cancelled') {
            if ($cause === '' || !in_array($cause, self::CANCEL_CAUSES, true)) throw new \InvalidArgumentException('attendance_cause_code_invalid');
        } elseif ($cause !== '') {
            throw new \InvalidArgumentException('attendance_cause_code_invalid');
        }
        $key = trim($rawKey);
        if ($key === '') throw new \InvalidArgumentException('attendance_command_key_required');

        $this->assertStatusCapabilities($status);
        $occurrence = $this->canonicalOccurrence($lessonId, $scheduleVersionId);
        // DZN-BCP-001: no implicit administrator override; a protected occurrence cannot receive
        // an attendance/completion/Finance consequence. Individually authorised Teacher exemption
        // or reopening is required before the normal corrective path resumes.
        $this->assertOccurrenceNotSuspended($occurrence);
        $endsAt = trim((string) ($occurrence->ends_at_utc ?? ''));
        if ($endsAt === '') throw new \InvalidArgumentException('canonical_occurrence_required');
        $observedInput = trim((string) ($input['observed_at'] ?? ''));
        $observedAt = $observedInput !== '' ? $observedInput : $endsAt;
        if (!CanonicalAttendanceValidator::utc($observedAt)) throw new \InvalidArgumentException('attendance_observed_at_invalid');

        $effective = (new CanonicalLessonDeliveryGuard())->effective($lessonId);
        $effectiveCode = $effective === null ? '' : (string) $effective->outcome_code;

        if ($status === 'delivered') {
            return $this->applyDeliveredStatus($lessonId, $scheduleVersionId, $occurrence, $effective, $effectiveCode, $reference, $reason, $channel, $observedAt, $key);
        }
        if ($status === 'student_no_show' || $status === 'interruption') {
            return $this->applyNonBlockingOutcomeStatus($lessonId, $scheduleVersionId, $occurrence, $effective, $effectiveCode, $status, $reference, $reason, $channel, $observedAt, $key);
        }
        if ($status === 'cancelled') {
            return $this->applyCancelledStatus($lessonId, $scheduleVersionId, $occurrence, $effective, $effectiveCode, $cause, $reference, $reason, $channel, $observedAt, $key);
        }
        if ($status === 'teacher_non_delivery' || $status === 'review_required') {
            $result = $this->applyAdjudicatedStatus($lessonId, $scheduleVersionId, $occurrence, $effective, $effectiveCode, $status, $reference, $reason, $channel, $observedAt, $key);
            if ($status === 'teacher_non_delivery' && (string) ($occurrence->lifecycle_state ?? '') === 'completed') $this->captureFinance($lessonId);
            return $result;
        }
        return $this->applyCaseOnlyStatus($lessonId, $scheduleVersionId, $status, $reference, $reason, $channel, $key);
    }

    /** @return array<string,mixed> */
    private function applyDeliveredStatus(int $lessonId, int $scheduleVersionId, object $occurrence, ?object $effective, string $effectiveCode, string $reference, string $reason, string $channel, string $observedAt, string $key): array {
        if ($this->isAcademyObligationOutcome($effective)) throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
        $repository = new CanonicalAttendanceRepository();
        $existingCase = $repository->caseFor($lessonId, $scheduleVersionId, false);
        if ($effectiveCode === 'delivered' && (string) ($occurrence->lifecycle_state ?? '') === 'completed' && $existingCase && (string) $existingCase->state === 'settled') {
            $this->captureFinance($lessonId);
            $this->auditStatus($lessonId, $scheduleVersionId, (int) $existingCase->id, 'delivered', 'settled', $reason, $reference, $channel, $key);
            return array(
                'case_id' => (int) $existingCase->id,
                'state' => 'settled',
                'idempotent' => true,
                'attendance_status' => 'delivered',
                'message' => 'Attendance status confirmed: delivered. The canonical settlement, Lesson completion and Finance position were already recorded; no duplicate outcome, completion or snapshot was created.',
            );
        }
        if ($effective !== null && in_array($effectiveCode, array('student_no_show', 'interruption', 'cancelled'), true)) {
            // Establish the staff claim (and therefore the locked ended/applicable/cutover-policy
            // occurrence guard) BEFORE correcting the prior non-blocking outcome. A refused
            // occurrence can never leave a corrected delivery outcome without its attendance case.
            $intake = new CanonicalAttendanceIntakeService();
            $intake->submitClaim($lessonId, $scheduleVersionId, array(
                'claim_kind' => 'attendance_claim',
                'observed_at' => $observedAt,
                'reason_code' => 'administrator_attendance_confirmation',
                'evidence_reference' => $reference,
            ), $key . ':claim', true);
            (new CanonicalLessonDeliveryService())->correct($lessonId, (int) $effective->id, array(
                'outcome_code' => 'delivered',
                'reason_code' => 'administrator_attendance_status_correction',
                'evidence_channel' => $channel,
                'evidence_reference' => $reference,
                'evidence_at' => $observedAt,
            ), $key . ':delivery-correct');
            $case = $repository->caseFor($lessonId, $scheduleVersionId, false);
            if (!$case) throw new \RuntimeException('canonical_attendance_case_required');
            $caseId = (int) $case->id;
            $state = (string) $case->state;
            if ($state === 'settled') {
                $result = array('case_id' => $caseId, 'state' => 'settled', 'idempotent' => true);
            } else {
                if (!in_array($state, array('open', 'ready_for_review', 'settlement_pending'), true)) {
                    throw new \RuntimeException('attendance_case_not_confirmable');
                }
                $decision = $intake->adjudicate($caseId, array(
                    'expected_case_version' => (int) $case->case_version,
                    'adjudication' => 'settle_delivered',
                ), $key . ':decision');
                $this->audit($lessonId, $scheduleVersionId, $caseId, 'settled', $channel);
                $result = array('case_id' => $caseId, 'state' => 'settled', 'idempotent' => false, 'decision' => $decision);
            }
        } else {
            $result = $this->confirm($lessonId, $scheduleVersionId, array(
                'evidence_reference' => $reference,
                'evidence_channel' => $channel,
                'observed_at' => $observedAt,
            ), $key . ':delivered');
        }
        $this->auditStatus($lessonId, $scheduleVersionId, (int) ($result['case_id'] ?? 0), 'delivered', (string) ($result['state'] ?? ''), $reason, $reference, $channel, $key);
        $result['attendance_status'] = 'delivered';
        $result['message'] = !empty($result['idempotent'])
            ? 'Attendance status confirmed: delivered. The canonical settlement, Lesson completion and Finance position were already recorded; no duplicate outcome, completion or snapshot was created.'
            : 'Attendance status applied: delivered. The canonical attendance settlement and Lesson completion were recorded; Finance snapshot capture follows the canonical Finance orchestration.';
        return $result;
    }

    /** @return array<string,mixed> */
    private function applyNonBlockingOutcomeStatus(int $lessonId, int $scheduleVersionId, object $occurrence, ?object $effective, string $effectiveCode, string $status, string $reference, string $reason, string $channel, string $observedAt, string $key): array {
        if ($this->isAcademyObligationOutcome($effective)) throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
        $delivery = new CanonicalLessonDeliveryService();
        $input = array(
            'outcome_code' => $status,
            'reason_code' => 'administrator_attendance_status_correction',
            'evidence_channel' => $channel,
            'evidence_reference' => $reference,
            'evidence_at' => $observedAt,
        );
        $deliveryResult = null;
        if ($effective === null) {
            $state = (string) ($occurrence->lifecycle_state ?? '');
            if (!in_array($state, array('authorised', 'completed'), true)) throw new \InvalidArgumentException('canonical_lesson_cancelled');
            $deliveryResult = $delivery->record($lessonId, $state, $input, $key . ':delivery');
        } elseif ($effectiveCode !== $status) {
            $deliveryResult = $delivery->correct($lessonId, (int) $effective->id, $input, $key . ':delivery-correct');
        } else {
            $deliveryResult = array('lesson_id' => $lessonId, 'outcome_id' => (int) $effective->id, 'created' => false, 'idempotent' => true);
        }

        $completion = null;
        if ((string) ($occurrence->lifecycle_state ?? '') === 'authorised') {
            $completion = (new CanonicalLessonAuthorityService())->complete($lessonId, 'authorised', array(
                'evidence_channel' => $channel,
                'evidence_reference' => $reference,
                'evidence_at' => $observedAt,
            ), $key . ':complete');
        }
        $this->captureFinance($lessonId);

        $repository = new CanonicalAttendanceRepository();
        $case = $repository->caseFor($lessonId, $scheduleVersionId, false);
        $caseState = $case ? (string) $case->state : 'recorded';
        $caseClosePending = false;
        if ($case && in_array($caseState, array('open', 'ready_for_review', 'settlement_pending'), true)) {
            $closeKey = $key . ':case-close';
            $closeError = null;
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                try {
                    $existingClose = $repository->command(CanonicalAttendanceIdempotency::key($closeKey));
                    if ($existingClose === null) {
                        $closed = (new CanonicalAttendanceIntakeService())->adjudicate((int) $case->id, array(
                            'expected_case_version' => (int) $case->case_version,
                            'adjudication' => 'record_no_change',
                        ), $closeKey);
                        $caseState = (string) ($closed['state'] ?? 'closed_no_change');
                    } else {
                        $caseState = 'closed_no_change';
                    }
                    $freshCase = $repository->caseById((int) $case->id);
                    if ($freshCase) $caseState = (string) $freshCase->state;
                    $closeError = null;
                    break;
                } catch (\Throwable $error) {
                    $closeError = $error;
                    if ($error->getMessage() === 'stale_case_version' && $attempt === 1) {
                        $freshCase = $repository->caseFor($lessonId, $scheduleVersionId, false);
                        if ($freshCase) {
                            $case = $freshCase;
                            $caseState = (string) $freshCase->state;
                            if (!in_array($caseState, array('open', 'ready_for_review', 'settlement_pending'), true)) {
                                $closeError = null;
                                break;
                            }
                            continue;
                        }
                    }
                    break;
                }
            }
            if ($closeError !== null && $closeError->getMessage() === 'stale_case_version') {
                // The delivery, completion and Finance writes already committed; never surface a
                // misleading "nothing was changed" refusal for a concurrent case-version change.
                $freshCase = $repository->caseFor($lessonId, $scheduleVersionId, false);
                if ($freshCase) $caseState = (string) $freshCase->state;
                $caseClosePending = true;
                do_action('dzn_attendance_case_close_pending', $lessonId, $scheduleVersionId, $case ? (int) $case->id : 0);
            } elseif ($closeError !== null) {
                throw $closeError;
            }
        }
        $this->auditStatus($lessonId, $scheduleVersionId, $case ? (int) $case->id : 0, $status, $caseState, $reason, $reference, $channel, $key);
        $result = array(
            'lesson_id' => $lessonId,
            'outcome_id' => (int) ($deliveryResult['outcome_id'] ?? ($effective ? (int) $effective->id : 0)),
            'attendance_status' => $status,
            'state' => 'recorded',
            'idempotent' => $effectiveCode === $status && $completion === null && !$caseClosePending,
            'delivery' => $deliveryResult,
            'completion' => $completion,
            'message' => match ($status) {
                'student_no_show' => 'Attendance status applied: student no-show. The occurrence is consumed with no remedy; Lesson completion and Finance follow the canonical authorities, and an academy obligation is never removed here.',
                default => 'Attendance status applied: interrupted. The occurrence remains delivered; Lesson completion and Finance follow the canonical compensation policy.',
            },
        );
        if ($caseClosePending) {
            $result['case_close_pending'] = true;
            $result['message'] .= ' The attendance case changed concurrently and remains open for a fresh review/close; the delivery, completion and Finance facts above were recorded.';
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private function applyAdjudicatedStatus(int $lessonId, int $scheduleVersionId, object $occurrence, ?object $effective, string $effectiveCode, string $status, string $reference, string $reason, string $channel, string $observedAt, string $key): array {
        if ($status !== $effectiveCode && $this->isAcademyObligationOutcome($effective)) {
            throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
        }
        $repository = new CanonicalAttendanceRepository();
        if ($effectiveCode === $status) {
            $case = $repository->caseFor($lessonId, $scheduleVersionId, false);
            $effective = (new CanonicalLessonDeliveryGuard())->effective($lessonId);
            $caseId = $case ? (int) $case->id : 0;
            $state = $case ? (string) $case->state : '';
            if (!$case || $state !== 'adjudicated') {
                $intake = new CanonicalAttendanceIntakeService();
                if (!$case) {
                    $intake->submitClaim($lessonId, $scheduleVersionId, array(
                        'claim_kind' => 'attendance_claim',
                        'observed_at' => $observedAt,
                        'reason_code' => 'administrator_attendance_status_correction',
                        'evidence_reference' => $reference,
                    ), $key . ':claim', true);
                    $case = $repository->caseFor($lessonId, $scheduleVersionId, false);
                    if (!$case) throw new \RuntimeException('canonical_attendance_case_required');
                    $caseId = (int) $case->id;
                    $state = (string) $case->state;
                }
                if ($state !== 'adjudicated') {
                    $convergeKey = $key . ':converge:' . (int) $case->case_version;
                    $result = $intake->adjudicate($caseId, array(
                        'expected_case_version' => (int) $case->case_version,
                        'adjudication' => $status,
                    ), $convergeKey);
                    $freshCase = $repository->caseById($caseId);
                    $state = $freshCase ? (string) $freshCase->state : (string) ($result['state'] ?? $state);
                    $this->auditStatus($lessonId, $scheduleVersionId, $caseId, $status, $state, $reason, $reference, $channel, $key);
                    return array(
                        'lesson_id' => $lessonId,
                        'outcome_id' => $effective ? (int) $effective->id : 0,
                        'attendance_status' => $status,
                        'state' => $state,
                        'idempotent' => !empty($result['idempotent']),
                        'converged' => true,
                        'message' => 'Attendance status converged: ' . str_replace('_', ' ', $status) . ' was already the canonical effective outcome; the attendance case was finalized without a duplicate outcome, obligation, completion or snapshot.',
                    );
                }
            }
            $this->auditStatus($lessonId, $scheduleVersionId, $caseId, $status, $state, $reason, $reference, $channel, $key);
            return array(
                'lesson_id' => $lessonId,
                'outcome_id' => $effective ? (int) $effective->id : 0,
                'attendance_status' => $status,
                'state' => $state,
                'idempotent' => true,
                'message' => 'Attendance status confirmed: ' . str_replace('_', ' ', $status) . ' is already the canonical effective outcome. No duplicate outcome, obligation, completion or snapshot was created.',
            );
        }
        $intake = new CanonicalAttendanceIntakeService();
        $intake->submitClaim($lessonId, $scheduleVersionId, array(
            'claim_kind' => 'attendance_claim',
            'observed_at' => $observedAt,
            'reason_code' => 'administrator_attendance_status_correction',
            'evidence_reference' => $reference,
        ), $key . ':claim', true);
        $case = $repository->caseFor($lessonId, $scheduleVersionId, false);
        if (!$case) throw new \RuntimeException('canonical_attendance_case_required');
        $caseId = (int) $case->id;
        $state = (string) $case->state;
        $decisionCommand = $repository->command(CanonicalAttendanceIdempotency::key($key . ':decision'));
        if (in_array($state, array('settled', 'adjudicated', 'closed_no_change'), true) && $decisionCommand === null) {
            throw new \RuntimeException('attendance_case_not_confirmable');
        }
        $result = $intake->adjudicate($caseId, array(
            'expected_case_version' => (int) $case->case_version,
            'adjudication' => $status,
        ), $key . ':decision');
        $this->auditStatus($lessonId, $scheduleVersionId, $caseId, $status, (string) ($result['state'] ?? ''), $reason, $reference, $channel, $key);
        $result['attendance_status'] = $status;
        $result['message'] = $status === 'teacher_non_delivery'
            ? 'Attendance status applied: teacher or academy non-delivery. The canonical delivery/obligation rules now apply; Lesson completion remains blocked until the obligation is resolved under existing authority.'
            : 'Attendance status applied: review required. Lesson completion and payability are blocked until the reviewed attendance decision is resolved.';
        return $result;
    }

    /** @return array<string,mixed> */
    private function applyCaseOnlyStatus(int $lessonId, int $scheduleVersionId, string $status, string $reference, string $reason, string $channel, string $key): array {
        $repository = new CanonicalAttendanceRepository();
        $case = $repository->caseFor($lessonId, $scheduleVersionId, false);
        if (!$case) throw new \RuntimeException('canonical_attendance_case_required');
        $caseId = (int) $case->id;
        $state = (string) $case->state;
        if (in_array($state, array('settled', 'adjudicated', 'closed_no_change'), true)) {
            if ($status === 'record_no_change' && $state === 'closed_no_change') {
                $this->auditStatus($lessonId, $scheduleVersionId, $caseId, $status, $state, $reason, $reference, $channel, $key);
                return array(
                    'case_id' => $caseId,
                    'attendance_status' => $status,
                    'state' => $state,
                    'idempotent' => true,
                    'message' => 'Attendance status confirmed: the attendance case was already closed with no canonical attendance change.',
                );
            }
            throw new \RuntimeException('attendance_case_not_confirmable');
        }
        $intake = new CanonicalAttendanceIntakeService();
        if ($status === 'reassess') {
            $existingDecision = $repository->command(CanonicalAttendanceIdempotency::key($key . ':decision'));
            if ($existingDecision !== null) {
                if ((string) $existingDecision->operation !== 'reassess' || (int) ($existingDecision->case_id ?? 0) !== $caseId) {
                    throw new \RuntimeException('canonical_attendance_integrity_conflict');
                }
                $this->auditStatus($lessonId, $scheduleVersionId, $caseId, $status, $state, $reason, $reference, $channel, $key);
                return array(
                    'case_id' => $caseId,
                    'attendance_status' => $status,
                    'state' => $state,
                    'idempotent' => true,
                    'message' => 'Attendance evidence was already reassessed for this action; no duplicate assessment or command was recorded.',
                );
            }
            $result = $intake->reassess($caseId, array('expected_case_version' => (int) $case->case_version), $key . ':decision');
            $fresh = $repository->caseById($caseId);
            $after = $fresh ? (string) $fresh->state : (string) ($result['assessment']['state'] ?? $state);
            $this->auditStatus($lessonId, $scheduleVersionId, $caseId, $status, $after, $reason, $reference, $channel, $key);
            $result['attendance_status'] = $status;
            $result['message'] = 'Attendance evidence reassessed through the canonical attendance authority. Eligible delivered evidence settles; otherwise the case remains visible for review.';
            return $result;
        }
        $result = $intake->adjudicate($caseId, array(
            'expected_case_version' => (int) $case->case_version,
            'adjudication' => 'record_no_change',
        ), $key . ':decision');
        $this->auditStatus($lessonId, $scheduleVersionId, $caseId, $status, (string) ($result['state'] ?? ''), $reason, $reference, $channel, $key);
        $result['attendance_status'] = $status;
        $result['message'] = 'Attendance status applied: no attendance change. The attendance case closed without creating a Lesson completion, replacement, obligation or Finance outcome.';
        return $result;
    }

    private function assertStatusCapabilities(string $status): void {
        if ($status === 'record_no_change' || $status === 'reassess') return;
        if (!current_user_can('dzn_manage_canonical_lesson_delivery')) throw new \RuntimeException('Unauthorized');
        if (in_array($status, self::DELIVERY_STATUSES, true) && !current_user_can('dzn_manage_canonical_lessons')) {
            throw new \RuntimeException('Unauthorized');
        }
    }

    private function captureFinance(int $lessonId): void {
        // Finance is a separate orchestration seam: completion truth is never rolled back for a
        // Finance blocker; missing rate/policy facts become durable pending evidence.
        try {
            (new Finance\LessonFinanceOrchestrationService())->captureAfterCompletion($lessonId, 'attendance_settlement');
        } catch (\Throwable $error) {
            error_log('[Delnavazan finance] attendance status Finance capture failed: ' . get_class($error));
        }
    }

    private function canonicalOccurrence(int $lessonId, int $scheduleVersionId): object {
        global $wpdb;
        $schedule = $wpdb->get_row($wpdb->prepare(
            "SELECT v.starts_at_utc,v.ends_at_utc,l.teacher_id,l.record_model,l.lifecycle_state
               FROM {$wpdb->prefix}dzn_canonical_lesson_schedule_versions v
               INNER JOIN {$wpdb->prefix}dzn_lessons l ON l.id=v.lesson_id
              WHERE v.id=%d AND v.lesson_id=%d AND v.applicable_slot=1 AND v.superseded_at IS NULL AND l.archived_at IS NULL
              LIMIT 1",
            $scheduleVersionId,
            $lessonId
        ));
        if (!$schedule) throw new \InvalidArgumentException('canonical_occurrence_required');
        if ((string) ($schedule->record_model ?? '') !== 'canonical_term_lesson_v1') throw new \InvalidArgumentException('canonical_occurrence_required');
        if ((string) ($schedule->lifecycle_state ?? '') === 'cancelled') throw new \InvalidArgumentException('canonical_lesson_cancelled');
        if (!in_array((string) ($schedule->lifecycle_state ?? ''), array('authorised', 'completed'), true)) throw new \InvalidArgumentException('canonical_occurrence_required');
        if (trim((string) ($schedule->ends_at_utc ?? '')) === '') throw new \InvalidArgumentException('canonical_occurrence_required');
        return $schedule;
    }

    private function assertOccurrenceNotSuspended(object $occurrence): void {
        if (EmergencySuspensionService::occurrenceSuspended(
            (int) ($occurrence->teacher_id ?? 0),
            (string) ($occurrence->starts_at_utc ?? ''),
            (string) ($occurrence->ends_at_utc ?? '')
        )) {
            throw new \InvalidArgumentException('lesson_suspended_under_bcp_001');
        }
    }

    /** True when the effective outcome carries or requires an academy obligation. */
    private function isAcademyObligationOutcome(?object $effective): bool {
        if ($effective === null) return false;
        $profile = CanonicalLessonDeliveryValidator::profile((string) $effective->outcome_code, $effective->cause_code === null ? null : (string) $effective->cause_code);
        return $profile !== null && (string) $profile['remedy_class'] === 'academy_obligation';
    }

    /** @return array<string,mixed> */
    private function applyCancelledStatus(int $lessonId, int $scheduleVersionId, object $occurrence, ?object $effective, string $effectiveCode, string $cause, string $reference, string $reason, string $channel, string $observedAt, string $key): array {
        $state = (string) ($occurrence->lifecycle_state ?? '');
        if (!in_array($state, array('authorised', 'completed'), true)) throw new \InvalidArgumentException('canonical_lesson_cancelled');
        if ($effectiveCode === 'teacher_non_delivery') throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
        if ($effectiveCode === 'cancelled') {
            $effectiveCause = $effective && $effective->cause_code !== null ? (string) $effective->cause_code : '';
            if ($effectiveCause === $cause) {
                $closed = $this->closeOpenAttendanceCase($lessonId, $scheduleVersionId, $key);
                $this->auditStatus($lessonId, $scheduleVersionId, $closed[0], 'cancelled', $closed[1], $reason, $reference, $channel, $key, $cause);
                return array(
                    'lesson_id' => $lessonId,
                    'outcome_id' => (int) ($effective->id ?? 0),
                    'attendance_status' => 'cancelled',
                    'attendance_cause' => $cause,
                    'state' => 'recorded',
                    'idempotent' => true,
                    'attendance_case_id' => $closed[0],
                    'case_state' => $closed[1],
                    'message' => 'Attendance status confirmed: cancelled (' . $cause . ') is already the canonical effective outcome. No duplicate outcome, obligation, completion or snapshot was created.',
                );
            }
            $effectiveProfile = $effective ? CanonicalLessonDeliveryValidator::profile('cancelled', $effectiveCause) : null;
            if ($effectiveProfile && (string) $effectiveProfile['remedy_class'] === 'academy_obligation') {
                throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
            }
        }
        $input = array(
            'outcome_code' => 'cancelled',
            'cause_code' => $cause,
            'reason_code' => 'administrator_attendance_status_correction',
            'evidence_channel' => $channel,
            'evidence_reference' => $reference,
            'evidence_at' => $observedAt,
        );
        $delivery = new CanonicalLessonDeliveryService();
        if ($state === 'completed') {
            $deliveryResult = $delivery->reconcile($lessonId, $input, $key . ':delivery-reconcile');
        } elseif ($effective === null) {
            $deliveryResult = $delivery->record($lessonId, 'authorised', $input, $key . ':delivery');
        } else {
            $deliveryResult = $delivery->correct($lessonId, (int) $effective->id, $input, $key . ':delivery-correct');
        }
        [$caseId, $caseState, $caseClosePending] = $this->closeOpenAttendanceCase($lessonId, $scheduleVersionId, $key);
        if ($state === 'completed') $this->captureFinance($lessonId);
        $this->auditStatus($lessonId, $scheduleVersionId, $caseId, 'cancelled', $caseState, $reason, $reference, $channel, $key, $cause);
        $result = array(
            'lesson_id' => $lessonId,
            'outcome_id' => (int) ($deliveryResult['outcome_id'] ?? 0),
            'attendance_status' => 'cancelled',
            'attendance_cause' => $cause,
            'state' => 'recorded',
            'idempotent' => false,
            'attendance_case_id' => $caseId,
            'case_state' => $caseState,
            'delivery' => $deliveryResult,
            'message' => $cause === 'student'
                ? 'Attendance status applied: cancelled (Student requested). The occurrence is consumed with no academy obligation; Lesson completion and Finance follow the canonical authorities.'
                : 'Attendance status applied: cancelled (' . str_replace('_', ' ', $cause) . '). The academy obligation restores the Student entitlement without consuming the replacement allowance; the occurrence is non-payable and Finance propagation follows the canonical authorities.',
        );
        if ($caseClosePending) $result['case_close_pending'] = true;
        return $result;
    }

    /** Close an open attendance case after a direct canonical outcome correction. @return array{0:int,1:string,2:bool} */
    private function closeOpenAttendanceCase(int $lessonId, int $scheduleVersionId, string $key): array {
        $repository = new CanonicalAttendanceRepository();
        $case = $repository->caseFor($lessonId, $scheduleVersionId, false);
        if (!$case) return array(0, 'recorded', false);
        $caseId = (int) $case->id;
        $caseState = (string) $case->state;
        if (!in_array($caseState, array('open', 'ready_for_review', 'settlement_pending'), true)) return array($caseId, $caseState, false);
        $closeKey = $key . ':case-close';
        $closeError = null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $existingClose = $repository->command(CanonicalAttendanceIdempotency::key($closeKey));
                if ($existingClose === null) {
                    $closed = (new CanonicalAttendanceIntakeService())->adjudicate($caseId, array(
                        'expected_case_version' => (int) $case->case_version,
                        'adjudication' => 'record_no_change',
                    ), $closeKey);
                    $caseState = (string) ($closed['state'] ?? 'closed_no_change');
                } else {
                    $caseState = 'closed_no_change';
                }
                $freshCase = $repository->caseById($caseId);
                if ($freshCase) $caseState = (string) $freshCase->state;
                $closeError = null;
                break;
            } catch (\Throwable $error) {
                $closeError = $error;
                if ($error->getMessage() === 'stale_case_version' && $attempt === 1) {
                    $freshCase = $repository->caseFor($lessonId, $scheduleVersionId, false);
                    if ($freshCase) {
                        $case = $freshCase;
                        $caseState = (string) $freshCase->state;
                        if (!in_array($caseState, array('open', 'ready_for_review', 'settlement_pending'), true)) {
                            $closeError = null;
                            break;
                        }
                        continue;
                    }
                }
                break;
            }
        }
        if ($closeError !== null && $closeError->getMessage() === 'stale_case_version') {
            $freshCase = $repository->caseFor($lessonId, $scheduleVersionId, false);
            if ($freshCase) $caseState = (string) $freshCase->state;
            if (function_exists('do_action')) do_action('dzn_attendance_case_close_pending', $lessonId, $scheduleVersionId, $caseId);
            return array($caseId, $caseState, true);
        }
        if ($closeError !== null) throw $closeError;
        return array($caseId, $caseState, false);
    }

    /**
     * Read-only consequence preview for one canonical attendance correction.
     *
     * Uses the same capability, occurrence validation, obligation rules and Finance derivation
     * the execution path applies, and reports statement blockers separately because a committed
     * correction is durable before the operator performs the controlled statement lifecycle step.
     *
     * @return array<string,mixed>
     */
    public function previewStatus(int $lessonId, int $scheduleVersionId, array $input): array {
        if (!current_user_can(self::CAPABILITY)) throw new \RuntimeException('Unauthorized');
        if ($lessonId < 1 || $scheduleVersionId < 1) throw new \InvalidArgumentException('canonical_occurrence_required');
        $status = sanitize_key((string) ($input['attendance_status'] ?? ''));
        if (!in_array($status, self::STATUSES, true)) throw new \InvalidArgumentException('attendance_status_invalid');
        $cause = trim((string) ($input['cause_code'] ?? ''));
        $occurrence = $this->canonicalOccurrence($lessonId, $scheduleVersionId);
        $state = (string) ($occurrence->lifecycle_state ?? '');
        $effective = (new CanonicalLessonDeliveryGuard())->effective($lessonId);
        $effectiveCode = $effective ? (string) $effective->outcome_code : '';
        $effectiveCause = $effective && $effective->cause_code !== null ? (string) $effective->cause_code : '';
        $blockers = array();
        if (EmergencySuspensionService::occurrenceSuspended((int) ($occurrence->teacher_id ?? 0), (string) ($occurrence->starts_at_utc ?? ''), (string) ($occurrence->ends_at_utc ?? ''))) {
            $blockers[] = 'lesson_suspended_under_bcp_001';
        }
        $obligations = (new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAcademyObligationRepository());
        $obligationRows = $obligations->forLesson($lessonId);
        $existingObligation = $obligationRows !== array() ? $obligationRows[0] : null;
        $proposedProfile = null;
        $case = (new CanonicalAttendanceRepository())->caseFor($lessonId, $scheduleVersionId, false);
        if ($status !== 'cancelled' && $cause !== '') $blockers[] = 'attendance_cause_code_invalid';
        if ($status === 'cancelled') {
            if ($cause === '' || !in_array($cause, self::CANCEL_CAUSES, true)) $blockers[] = 'attendance_cause_code_invalid';
            else $proposedProfile = CanonicalLessonDeliveryValidator::profile('cancelled', $cause);
            if ($this->isAcademyObligationOutcome($effective) && !($effectiveCode === 'cancelled' && $effectiveCause === $cause)) $blockers[] = 'academy_obligation_cannot_be_removed';
            if (!in_array($state, array('authorised', 'completed'), true)) $blockers[] = 'canonical_lesson_cancelled';
        } elseif ($status === 'record_no_change' || $status === 'reassess') {
            if (!$case) $blockers[] = 'canonical_attendance_case_required';
            else {
                $caseState = (string) $case->state;
                if (in_array($caseState, array('settled', 'adjudicated', 'closed_no_change'), true)
                    && !($status === 'record_no_change' && $caseState === 'closed_no_change')) {
                    $blockers[] = 'attendance_case_not_confirmable';
                }
            }
        } else {
            $proposedProfile = CanonicalLessonDeliveryValidator::profile($status);
            if ($status !== $effectiveCode && $this->isAcademyObligationOutcome($effective)) $blockers[] = 'academy_obligation_cannot_be_removed';
        }
        $obligationRequired = $proposedProfile !== null && (string) $proposedProfile['remedy_class'] === 'academy_obligation';
        $createsObligation = $obligationRequired && $existingObligation === null;
        $willChange = in_array($status, array('delivered','student_no_show','interruption','teacher_non_delivery','review_required','cancelled'), true)
            && ($status === 'cancelled'
                ? !($effectiveCode === 'cancelled' && $effectiveCause === $cause)
                : $effectiveCode !== $status);
        $snapshot = (new \Delnavazan\Platform\Core\Infrastructure\Repository\FinanceSnapshotRepository())->byLessonChecked($lessonId);
        $disposition = null;
        $basisCode = null;
        $policyKey = null;
        $policyUnset = null;
        if ($proposedProfile !== null) {
            try {
                $facts = new Finance\FinanceFacts();
                $context = $snapshot !== null ? $facts->context($lessonId) : array(
                    'kind' => 'standard', 'state' => $state === 'completed' ? 'completed' : 'authorised',
                    'finalised' => $state === 'completed', 'completion_presumed' => false, 'archived' => false,
                    'obligation' => null, 'outcome' => null,
                );
                $syntheticOutcome = (object) array('outcome_code' => $status, 'cause_code' => $cause !== '' ? $cause : null);
                $context['outcome'] = $syntheticOutcome;
                $context['obligation'] = $obligationRequired ? ($existingObligation ?: (object) array('id' => 0)) : null;
                if ($snapshot !== null && isset($context['kind'])) {
                    $instant = (string) $snapshot->snapshot_instant_utc;
                } else {
                    $instant = (string) ($occurrence->starts_at_utc ?? '');
                    if ($instant === '') $instant = gmdate('Y-m-d H:i:s');
                }
                $policies = new Finance\FinancePolicyService();
                $resolved = array();
                foreach (array('INTRO_PAYABILITY_POLICY','STUDENT_NO_SHOW_COMPENSATION_POLICY','INTERRUPTION_COMPENSATION_POLICY') as $key) {
                    $resolved[$key] = $policies->resolve($key, $instant);
                }
                $derived = Finance\LessonPayabilityService::derive($context, $resolved);
                $disposition = $derived['disposition'];
                $basisCode = $derived['basis_code'];
                $policyKey = $derived['policy_key'];
                $policyUnset = $derived['unset_policy_key'];
            } catch (\Throwable $error) {
                $disposition = 'pending';
                $basisCode = 'delivery_review_required';
            }
        }
        $statementBlocker = null;
        $statementId = 0;
        foreach ((new \Delnavazan\Platform\Core\Infrastructure\Repository\FinanceStatementRepository())->statementsForLesson($lessonId) as $statement) {
            $statementState = (string) $statement->state;
            if ($statementState === 'issued') { $statementBlocker = 'statement_supersession_required'; $statementId = (int) $statement->id; break; }
            if ($statementState === 'paid') { $statementBlocker = 'statement_reversal_required'; $statementId = (int) $statement->id; break; }
        }
        $blockers = array_values(array_unique($blockers));
        $entitlementText = $obligationRequired || $existingObligation
            ? 'Restores an academy-owed occurrence for the Student (one obligation per source occurrence; never consumes the two-per-Term replacement allowance).'
            : ($status === 'cancelled'
                ? 'No academy obligation: a Student-requested cancellation consumes the occurrence without a Student remedy.'
                : 'No entitlement change: the Student replacement allowance is untouched.');
        $remunerationText = $proposedProfile === null
            ? 'No delivery outcome change; the recorded remuneration position is unchanged.'
            : (($disposition ?? 'pending') === 'payable'
                ? 'The Teacher remuneration becomes payable under ' . ($basisCode ?? 'the canonical derivation') . '.'
                : (($disposition ?? 'pending') === 'non_payable'
                    ? 'The occurrence becomes non-payable under ' . ($basisCode ?? 'the canonical derivation') . '; any snapshot is re-derived append-only.'
                    : 'Payability remains pending (' . ($basisCode ?? 'delivery_review_required') . ') until the outcome is resolved.'));
        if ($snapshot === null) $remunerationText .= ' No Finance snapshot exists yet; capture is required before statement inclusion.';
        $statementText = $statementBlocker === 'statement_supersession_required'
            ? 'An issued statement records this Lesson: the correction is recorded, then superseding that statement re-derives payability and builds a fresh draft.'
            : ($statementBlocker === 'statement_reversal_required'
                ? 'A paid statement records this Lesson: the correction is recorded and payment evidence is preserved; reverse the payment, re-derive payability and draft the corrected statement.'
                : 'No issued or paid statement currently blocks payability re-derivation.');
        return array(
            'lesson_id' => $lessonId,
            'schedule_version_id' => $scheduleVersionId,
            'current' => array(
                'outcome_code' => $effectiveCode !== '' ? $effectiveCode : 'none',
                'cause_code' => $effectiveCause !== '' ? $effectiveCause : null,
                'lifecycle_state' => $state,
                'delivery_state' => $effective ? (string) $effective->delivery_state : 'none',
                'attendance_state' => $effective ? (string) $effective->attendance_state : 'none',
                'remedy_class' => $effective ? (string) $effective->remedy_class : 'none',
            ),
            'proposed' => array(
                'status' => $status,
                'cause_code' => $status === 'cancelled' ? ($cause !== '' ? $cause : null) : null,
                'profile' => $proposedProfile,
                'changes_outcome' => $willChange,
            ),
            'entitlement' => array(
                'restores_entitlement' => $obligationRequired || $existingObligation !== null,
                'creates_academy_obligation' => $createsObligation,
                'existing_obligation_id' => $existingObligation ? (int) $existingObligation->id : null,
                'consumes_replacement_allowance' => false,
                'description' => $entitlementText,
            ),
            'remuneration' => array(
                'snapshot_exists' => $snapshot !== null,
                'requires_snapshot_capture' => $snapshot === null && $state === 'completed' && in_array($status, array('delivered','student_no_show','interruption','teacher_non_delivery','cancelled'), true),
                'requires_rederivation' => $snapshot !== null && $willChange,
                'disposition' => $disposition,
                'basis_code' => $basisCode,
                'policy_key' => $policyKey,
                'policy_unset_key' => $policyUnset,
                'description' => $remunerationText,
            ),
            'statement' => array(
                'blocker' => $statementBlocker,
                'statement_id' => $statementId > 0 ? $statementId : null,
                'requires_supersession' => $statementBlocker === 'statement_supersession_required',
                'requires_payment_reversal' => $statementBlocker === 'statement_reversal_required',
                'description' => $statementText,
            ),
            'blockers' => $blockers,
            'ready' => $blockers === array(),
            'message' => ($blockers === array() ? 'Ready to apply. ' : 'Cannot apply: ' . implode(', ', $blockers) . '. ')
                . $entitlementText . ' ' . $remunerationText . ' ' . $statementText,
        );
    }

    /** Append-only administrator audit of a canonical attendance status change. */
    private function auditStatus(int $lessonId, int $scheduleVersionId, int $caseId, string $status, string $state, string $reason, string $reference, string $channel, string $rawKey, string $cause = ''): void {
        global $wpdb;
        $actor = (int) get_current_user_id();
        $table = $wpdb->prefix . 'dzn_platform_audit_events';
        $key = hash('sha256', 'admin-attendance-status|' . $lessonId . '|' . $scheduleVersionId . '|' . $caseId . '|' . $rawKey . '|' . $status);
        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE idempotency_key=%s", $key)) > 0) return;
        $detail = wp_json_encode(array(
            'resource' => 'lesson', 'lesson_id' => $lessonId, 'schedule_version_id' => $scheduleVersionId,
            'attendance_case_id' => $caseId, 'attendance_status' => $status, 'case_state' => $state,
            'evidence_channel' => $channel, 'evidence_reference_digest' => CanonicalAttendanceIdempotency::evidence($reference),
            'correction_reason' => $reason,
            'cancellation_cause' => $cause !== '' ? $cause : null,
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $ok = $wpdb->insert($table, array(
            'aggregate_type' => 'lesson', 'aggregate_id' => $lessonId,
            'event_type' => 'admin_classroom.attendance_status_applied',
            'actor_type' => 'user', 'actor_id' => $actor,
            'reason_code' => 'administrator_attendance_status_correction',
            'safe_detail' => is_string($detail) ? $detail : null,
            'idempotency_key' => $key, 'occurred_at' => gmdate('Y-m-d H:i:s'),
        ));
        if ($ok === false) {
            do_action('dzn_admin_attendance_audit_failed', $lessonId, $caseId);
            throw new \RuntimeException('attendance_status_audit_failed');
        }
    }

    /** Best-effort administrator audit; canonical attendance commands remain authoritative. */
    private function audit(int $lessonId, int $scheduleVersionId, int $caseId, string $outcome, string $channel): void {
        global $wpdb;
        $actor = (int) get_current_user_id();
        $table = $wpdb->prefix . 'dzn_platform_audit_events';
        $key = hash('sha256', 'admin-attendance-confirm|' . $lessonId . '|' . $scheduleVersionId . '|' . $caseId . '|' . $actor . '|' . $outcome);
        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE idempotency_key=%s", $key)) > 0) return;
        $detail = wp_json_encode(array(
            'resource' => 'lesson',
            'lesson_id' => $lessonId,
            'schedule_version_id' => $scheduleVersionId,
            'attendance_case_id' => $caseId,
            'outcome' => $outcome,
            'evidence_channel' => $channel,
            'evidence' => 'explicit_administrator_confirmation',
        ), JSON_UNESCAPED_SLASHES);
        $ok = $wpdb->insert($table, array(
            'aggregate_type' => 'lesson',
            'aggregate_id' => $lessonId,
            'event_type' => 'admin_classroom.attendance_confirmed',
            'actor_type' => 'user',
            'actor_id' => $actor,
            'reason_code' => 'administrator_attendance_confirmation',
            'safe_detail' => is_string($detail) ? $detail : null,
            'idempotency_key' => $key,
            'occurred_at' => gmdate('Y-m-d H:i:s'),
        ));
        if ($ok === false) do_action('dzn_admin_attendance_audit_failed', $lessonId, $caseId);
    }
}
