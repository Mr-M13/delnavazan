<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Application\EmergencySuspensionService;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonScheduleRepository;

/**
 * Connects an already-completed payable Lesson to the existing Finance snapshot/payability
 * authorities.
 *
 * It calculates no money of its own and it never runs inside the completion transaction. A Finance
 * failure is recorded as a durable, operator-visible debt; it never reverses attendance or
 * completion. The canonical snapshot command remains idempotent, so repeated completion/capture/
 * drafting converges on one committed row.
 *
 * A human holding `dzn_manage_finance_statements` keeps the direct capability path. An automated
 * completion (Teacher delivery confirmation, attendance settlement or presumed completion) holds no
 * Finance capability and instead presents a {@see LessonFinanceCaptureContext} proving the exact
 * canonical completion the lifecycle already recorded. Neither path grants a Teacher a Finance
 * capability.
 */
final class LessonFinanceOrchestrationService {
    private const CAPABILITY='dzn_manage_finance_statements';

    public function __construct(
        private ?LessonFinanceSnapshotService $snapshots = null,
        private ?LessonPayabilityService $payability = null,
        private ?CanonicalLessonScheduleRepository $schedules = null,
        private ?FinanceFacts $facts = null,
        private ?LessonFinanceCaptureRecoveryService $recovery = null
    ) {
        $this->snapshots ??= new LessonFinanceSnapshotService();
        $this->payability ??= new LessonPayabilityService();
        $this->schedules ??= new CanonicalLessonScheduleRepository();
        $this->facts ??= new FinanceFacts();
        $this->recovery ??= new LessonFinanceCaptureRecoveryService();
    }

    /**
     * @return array{state:string,reason:?string,snapshot_id:?int,payability:?string,bonus_minor:int,total_minor:?int}
     */
    public function captureAfterCompletion(int $lessonId, string $trigger = 'completion'): array {
        $pending = array('state'=>'finance_pending','reason'=>null,'snapshot_id'=>null,'payability'=>null,'bonus_minor'=>0,'total_minor'=>null);
        $actor = (int) get_current_user_id();
        $rawKey = 'lesson-finance-capture-debt:' . $lessonId . ':' . $trigger;
        $existingSnapshot = null;
        try {
            $existingSnapshot = $this->snapshots->existingSnapshot($lessonId);
            if ($existingSnapshot !== null) {
                // An earlier refused convergence attempt must not replay forever: its refusal count is
                // part of the retry generation, while a successful convergence converges on the same
                // deterministic key for later replays. The immutable snapshot's own schedule anchor is
                // used when the canonical schedule pointer is no longer available.
                $refusedCaptureCount = $this->snapshots->refusedCaptureCount($lessonId);
                $rawKey = 'lesson-finance-capture-converged:' . $lessonId . ':' . (int) $existingSnapshot->schedule_version_id . ':' . (int) $existingSnapshot->id
                    . ($refusedCaptureCount > 0 ? ':retry:' . $refusedCaptureCount : '');
            } else {
                $version = $this->applicableVersion($lessonId);
                if (!$version) {
                    $pending['reason'] = 'occurrence_anchor_missing';
                    return $this->defer($lessonId, $trigger, $pending, $actor, $rawKey);
                }
                $baseKey = 'lesson-finance-capture:' . $lessonId . ':' . (int) $version->id;
                // A previously refused attempt must not replay its refusal forever: the retry key
                // carries both the refused-capture generation and, while a debt is open, the debt
                // token. Once capture succeeds it converges on the deterministic existing-snapshot
                // key above for every later call, even if the debt was resolved separately.
                $refusedCaptures = $this->snapshots->refusedCaptureCount($lessonId);
                $token = $this->recovery->pendingToken($lessonId);
                $rawKey = $baseKey;
                if ($refusedCaptures > 0) $rawKey .= ':retry:' . $refusedCaptures;
                if ($token !== null) $rawKey .= ':debt:' . $token;
            }
            if (current_user_can(self::CAPABILITY)) {
                $capture = $this->snapshots->capture($lessonId, $rawKey, $trigger);
                $teacherId = $this->teacherId($lessonId);
            } else {
                $proof = LessonFinanceCaptureContext::forCompletedLesson($lessonId, $trigger);
                $capture = $this->snapshots->captureForCompletion($lessonId, $rawKey, $proof);
                $teacherId = (int) $proof->teacherId;
            }
            if (!empty($capture['withdrawn'])) {
                $pending['reason'] = (string) ($capture['reason'] ?? 'snapshot_lesson_not_finalised');
                if ($existingSnapshot !== null) $pending['snapshot_id'] = (int) $existingSnapshot->id;
                return $pending;
            }
            $snapshotId = (int) ($capture['snapshot_id'] ?? 0);
            if ($snapshotId < 1) {
                $pending['reason'] = 'snapshot_missing_for_lesson';
                if ($existingSnapshot !== null || $this->snapshots->existingSnapshotId($lessonId) !== null) {
                    $pending['snapshot_id'] = $existingSnapshot !== null ? (int) $existingSnapshot->id : $this->snapshots->existingSnapshotId($lessonId);
                    return $pending;
                }
                return $this->defer($lessonId, $trigger, $pending, $actor, $rawKey);
            }
            // A successful capture clears the durable pending debt an earlier attempt created. A
            // failure to clear it is itself an operator-visible Finance exception row, not a second
            // snapshot attempt.
            try {
                $this->recovery->recover($lessonId, $teacherId, $trigger, FinanceSupport::key($rawKey), $actor);
            } catch (\Throwable $error) {
                error_log('[Delnavazan finance] snapshot capture debt recovery failed for lesson ' . $lessonId . ': ' . $error->getMessage());
            }
            $state = 'captured';
            $disposition = null;
            try {
                // Existing payability — including an authorised override recorded under any command
                // key — is authoritative and is never re-derived by snapshot convergence. Payability
                // is initialized only when no effective evaluation exists; a refused initialization
                // advances its retry key after the underlying facts are repaired.
                $currentPayability = $this->payability->effective($lessonId);
                if ($currentPayability !== null) {
                    $disposition = (string) ($currentPayability['disposition'] ?? 'pending');
                } else {
                    $refusedEvaluations = $this->payability->refusedEvaluationCount($lessonId);
                    $evaluateKey = 'lesson-payability-evaluate:' . $lessonId . ':' . $snapshotId
                        . ($refusedEvaluations > 0 ? ':retry:' . $refusedEvaluations : '');
                    // Initialize-only under policy -> Teacher lock: a concurrent authorised override
                    // committed first is returned as-is and is never superseded or re-derived.
                    $evaluation = $this->payability->initializeIfMissing($lessonId, $evaluateKey);
                    $disposition = (string) ($evaluation['disposition'] ?? '');
                    if (!empty($evaluation['skipped']) && empty($evaluation['evaluation_id'])) $disposition = 'pending';
                    if ($disposition === '') {
                        // A replay of the recorded evaluation returns its ids without restating the
                        // disposition; read the effective evaluation so reporting stays truthful.
                        $currentPayability = $this->payability->effective($lessonId);
                        $disposition = (string) ($currentPayability['disposition'] ?? 'pending');
                    }
                }
            } catch (\Throwable $error) {
                $state = 'finance_pending';
                $pending['reason'] = $this->safeReason($error);
            }
            do_action('dzn_lesson_finance_orchestration_completed', $lessonId, $trigger, $state, $snapshotId, $disposition);
            return array(
                'state' => $state,
                'reason' => $state === 'captured' ? null : $pending['reason'],
                'snapshot_id' => $snapshotId,
                'payability' => $disposition,
                'bonus_minor' => (int) ($capture['golden_hour_bonus_minor'] ?? 0),
                'total_minor' => isset($capture['total_amount_minor']) ? (int) $capture['total_amount_minor'] : null,
            );
        } catch (\Throwable $error) {
            $pending['reason'] = $this->safeReason($error);
            $snapshotNow = $existingSnapshot !== null ? (int) $existingSnapshot->id : null;
            if ($snapshotNow === null) {
                try {
                    $snapshotNow = $this->snapshots->existingSnapshotId($lessonId);
                } catch (\Throwable $ignored) {
                    $snapshotNow = null;
                }
            }
            if ($snapshotNow !== null) {
                // A snapshot already exists: a validation or convergence refusal is not a missing
                // snapshot debt. The next retry uses a fresh generation key after the facts are repaired.
                $pending['snapshot_id'] = $snapshotNow;
                do_action('dzn_lesson_finance_orchestration_failed', $lessonId, $trigger, $pending['reason'], get_class($error));
                return $pending;
            }
            if ($pending['reason'] === 'lesson_suspended_under_bcp_001') {
                // DZN-BCP-001: a protected occurrence is not a capture debt. Refuse silently as a
                // deferred consequence; reopening or a Teacher exemption resumes normal capture.
                do_action('dzn_lesson_finance_orchestration_failed', $lessonId, $trigger, $pending['reason'], get_class($error));
                return $pending;
            }
            return $this->defer($lessonId, $trigger, $pending, $actor, $rawKey, $error);
        }
    }

    /**
     * Explicit operator backfill of one pending Lesson snapshot.
     *
     * Requires the statement-management authority and a Lesson whose completion is already final, and
     * reuses the same deterministic capture command. A repeat converges on the one immutable snapshot
     * and never double-counts; an open capture debt is resolved by the successful capture. When the
     * snapshot already exists, any effective payability evaluation (including an override) is preserved
     * and only a genuinely missing evaluation is initialized.
     *
     * @return array{state:string,reason:?string,snapshot_id:?int,payability:?string,bonus_minor:int,total_minor:?int}
     */
    public function retryCapture(int $lessonId): array {
        FinanceSupport::requireCapability(self::CAPABILITY);
        $context = $this->facts->context($lessonId);
        if (EmergencySuspensionService::occurrenceSuspended((int) $context['teacher_id'], (string) $context['occurrence_starts_at_utc'], (string) $context['occurrence_ends_at_utc'])) {
            $snapshotId = $this->snapshots->existingSnapshotId($lessonId);
            if ($snapshotId === null || $this->payability->effective($lessonId) === null) {
                throw new \InvalidArgumentException('lesson_suspended_under_bcp_001');
            }
        }
        if (!$context['finalised']) {
            throw new FinanceRefusalException('snapshot_lesson_not_finalised', 'Only a finalised Lesson may be backfilled', array('teacher_id' => (int) $context['teacher_id'], 'lesson_id' => $lessonId));
        }
        if ((string) $context['kind'] === 'introductory' && (!empty($context['archived']) || in_array((string) $context['state'], array('cancelled', 'archived'), true))) {
            throw new FinanceRefusalException('snapshot_lesson_not_finalised', 'A withdrawn introductory Lesson is not newly capturable', array('teacher_id' => (int) $context['teacher_id'], 'lesson_id' => $lessonId));
        }
        return $this->captureAfterCompletion($lessonId, 'operator_backfill');
    }

    private function applicableVersion(int $lessonId): ?object {
        foreach ($this->schedules->versionsForLesson($lessonId) as $candidate) {
            if ((int) ($candidate->applicable_slot ?? 0) === 1) return $candidate;
        }
        // A legacy-classified introductory Lesson has no canonical schedule-version row; its
        // authoritative occurrence is the current, unsuperseded legacy schedule version that
        // FinanceFacts::introContext() already reads. Returning that exact anchor lets automatic
        // capture and the operator backfill seam use the same deterministic key and snapshot
        // schedule_version_id without fabricating a canonical schedule row.
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $legacy = $wpdb->get_row($wpdb->prepare(
            "SELECT version_row.* FROM {$p}lesson_schedule_versions version_row
             INNER JOIN {$p}lessons lesson ON lesson.id=version_row.lesson_id AND lesson.current_schedule_version_id=version_row.id
             WHERE version_row.lesson_id=%d AND version_row.superseded_at IS NULL
               AND lesson.record_model='legacy_phase1' AND lesson.lesson_type='introductory' AND lesson.term_id IS NULL
             LIMIT 1",
            $lessonId
        ));
        return is_object($legacy) ? $legacy : null;
    }

    private function teacherId(int $lessonId): int {
        $hint = $this->facts->lesson($lessonId);
        return $hint ? (int) $hint->teacher_id : 0;
    }

    /**
     * Record the durable debt and return the pending outcome. The completion caller never has to
     * distinguish an expected Finance blocker from a technical failure to keep its own truth.
     */
    private function defer(int $lessonId, string $trigger, array $pending, int $actor, string $rawKey, ?\Throwable $error = null): array {
        try {
            $this->recovery->recordPending($lessonId, $trigger, (string) ($pending['reason'] ?? 'finance_pending'), $actor, $rawKey);
        } catch (\Throwable $debtError) {
            error_log('[Delnavazan finance] snapshot capture debt persistence failed for lesson ' . $lessonId . ': ' . $debtError->getMessage());
            do_action('dzn_lesson_finance_capture_debt_failed', $lessonId, $trigger, get_class($debtError));
        }
        if ($error !== null) {
            do_action('dzn_lesson_finance_orchestration_failed', $lessonId, $trigger, $pending['reason'], get_class($error));
        }
        return $pending;
    }

    private function safeReason(\Throwable $error): string {
        $message = trim($error->getMessage());
        return preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'finance_pending';
    }
}
