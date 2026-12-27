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
    public const STATUSES = array('delivered','student_no_show','interruption','teacher_non_delivery','review_required','record_no_change','reassess');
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
            "SELECT v.ends_at_utc,l.record_model AS lesson_model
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
        $key = trim($rawKey);
        if ($key === '') throw new \InvalidArgumentException('attendance_command_key_required');

        $this->assertStatusCapabilities($status);
        $occurrence = $this->canonicalOccurrence($lessonId, $scheduleVersionId);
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
        if ($status === 'teacher_non_delivery' || $status === 'review_required') {
            return $this->applyAdjudicatedStatus($lessonId, $scheduleVersionId, $effectiveCode, $status, $reference, $reason, $channel, $observedAt, $key);
        }
        return $this->applyCaseOnlyStatus($lessonId, $scheduleVersionId, $status, $reference, $reason, $channel, $key);
    }

    /** @return array<string,mixed> */
    private function applyDeliveredStatus(int $lessonId, int $scheduleVersionId, object $occurrence, ?object $effective, string $effectiveCode, string $reference, string $reason, string $channel, string $observedAt, string $key): array {
        if ($effectiveCode === 'teacher_non_delivery') throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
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
        if ($effective !== null && in_array($effectiveCode, array('student_no_show', 'interruption'), true)) {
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
        if ($effectiveCode === 'teacher_non_delivery') throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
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
    private function applyAdjudicatedStatus(int $lessonId, int $scheduleVersionId, string $effectiveCode, string $status, string $reference, string $reason, string $channel, string $observedAt, string $key): array {
        if ($status === 'review_required' && $effectiveCode === 'teacher_non_delivery') {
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
            "SELECT v.ends_at_utc,l.record_model,l.lifecycle_state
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

    /** Append-only administrator audit of a canonical attendance status change. */
    private function auditStatus(int $lessonId, int $scheduleVersionId, int $caseId, string $status, string $state, string $reason, string $reference, string $channel, string $rawKey): void {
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
