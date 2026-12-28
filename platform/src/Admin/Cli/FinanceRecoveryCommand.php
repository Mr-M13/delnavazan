<?php
namespace Delnavazan\Platform\Admin\Cli;

use Delnavazan\Platform\Core\Application\Finance\FinanceFacts;
use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Application\Finance\FinanceReconciliationService;
use Delnavazan\Platform\Core\Application\Finance\FinancePolicyService;
use Delnavazan\Platform\Core\Application\Finance\LessonPayabilityService;
use Delnavazan\Platform\Core\Application\Finance\TeacherRateService;

/**
 * Narrow operator recovery command for a finalised Lesson that lacks its immutable Finance snapshot.
 *
 * This is a report-first wrapper around the existing Finance orchestration authority. It never writes
 * a snapshot row itself: `LessonFinanceOrchestrationService::retryCapture()` applies its own capability,
 * finalisation, rate/policy, replay and audit checks. A legacy introductory Lesson is supported through
 * the same durable completion proof and legacy schedule anchor used by automatic capture.
 */
final class FinanceRecoveryCommand {
    public const CONFIRM = 'BACKFILL_FINANCE_SNAPSHOT';

    public static function register(): void {
        if (class_exists('\WP_CLI')) \WP_CLI::add_command('dzn-finance', __CLASS__);
    }

    /** Strict canonical positive identifier argument; rejects signs, leading zeros, text and overflow. */
    private static function positiveIdArgument(mixed $raw, string $message): int {
        $value = is_string($raw) ? $raw : '';
        if ($value === '' || preg_match('/^[1-9][0-9]{0,18}$/D', $value) !== 1) \WP_CLI::error($message);
        $id = filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if (!is_int($id) || (string) $id !== $value) \WP_CLI::error($message);
        return $id;
    }

    /** Every mutating manual command must run as a real administrator with statement authority. */
    private static function requireOperator(): int {
        $id = (int) get_current_user_id();
        if (!function_exists('current_user_can') || !current_user_can('manage_options') || !current_user_can('dzn_manage_finance_statements')) {
            \WP_CLI::error('Administrator with Finance statement authority is required. Run with --user=<administrator_id>.');
        }
        return $id;
    }

    /**
     * Report or backfill one finalised Lesson's missing immutable Finance snapshot.
     *
     * Default mode prints sanitized Lesson/snapshot facts and changes nothing. Re-run with
     * `--confirm=BACKFILL_FINANCE_SNAPSHOT` to invoke the canonical retry seam.
     *
     * ## OPTIONS
     *
     * <lesson-id>
     * : Positive Lesson id.
     *
     * [--confirm=<token>]
     * : Required to execute; must equal BACKFILL_FINANCE_SNAPSHOT.
     *
     * ## EXAMPLES
     *     wp dzn-finance backfill-snapshot 155 --user=1
     *     wp dzn-finance backfill-snapshot 155 --user=1 --confirm=BACKFILL_FINANCE_SNAPSHOT
     */
    public function backfill_snapshot(array $args, array $assoc): void {
        self::requireOperator();
        $lessonId = self::positiveIdArgument($args[0] ?? null, 'A positive Lesson id is required: wp dzn-finance backfill-snapshot <lesson-id> --user=<administrator_id>');
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $lesson = $wpdb->get_row($wpdb->prepare(
            "SELECT id,teacher_id,record_model,lesson_type,status,lifecycle_state,term_id,completed_at,archived_at
             FROM {$p}lessons WHERE id=%d",
            $lessonId
        ));
        if (!$lesson) \WP_CLI::error('Lesson ' . $lessonId . ' does not exist.');
        $snapshotId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d LIMIT 1", $lessonId));
        $model = (string) ($lesson->record_model ?? '');
        $state = (string) ($lesson->lifecycle_state ?? $lesson->status ?? '');
        $confirm = isset($assoc['confirm']) ? (string) $assoc['confirm'] : '';
        if ($confirm !== self::CONFIRM && $confirm !== '') {
            \WP_CLI::error('Invalid confirmation token for Finance snapshot backfill. No change was made.');
            return;
        }
        if ($confirm !== self::CONFIRM) {
            if ($snapshotId > 0) {
                $payabilityFact = self::effectivePayability($lessonId);
                \WP_CLI::log('Lesson ' . $lessonId . ' already has immutable Finance snapshot #' . $snapshotId . '. No missing-snapshot recovery is offered or performed for an existing snapshot; the immutable snapshot and any effective payability evaluation (including an authorised override) are never overwritten.');
                \WP_CLI::log('Existing snapshot payability=' . $payabilityFact['state']
                    . ($payabilityFact['disposition'] !== null ? ' (' . $payabilityFact['disposition'] . ')' : '')
                    . ' open_capture_debt=' . (self::openCaptureDebtCount($lessonId) > 0 ? 'yes' : 'no') . '.');
                \WP_CLI::log(self::preflight($lessonId));
                if ($payabilityFact['state'] === 'present' && self::openCaptureDebtCount($lessonId) === 0) {
                    \WP_CLI::log('No change made and no confirmation is needed: the snapshot and effective payability already exist. Do not re-run with --confirm on this Lesson.');
                } elseif ($payabilityFact['state'] === 'missing') {
                    \WP_CLI::log('No change made. Effective payability is genuinely missing; --confirm=' . self::CONFIRM . ' only verifies the existing snapshot and initializes payability through the canonical Finance retry seam.');
                } elseif ($payabilityFact['state'] === 'present') {
                    \WP_CLI::log('No change made. An open capture debt exists for this existing snapshot; --confirm=' . self::CONFIRM . ' verifies the snapshot and clears that debt without re-evaluating the effective payability.');
                } else {
                    \WP_CLI::log('No change made. Effective payability could not be read; resolve the read failure before any confirmation.');
                }
                return;
            }
            \WP_CLI::log('DRY_RUN lesson=' . $lessonId
                . ' teacher=' . (int) ($lesson->teacher_id ?? 0)
                . ' record_model=' . preg_replace('/[^a-z0-9_]/', '', $model)
                . ' lesson_type=' . preg_replace('/[^a-z0-9_]/', '', (string) ($lesson->lesson_type ?? ''))
                . ' state=' . preg_replace('/[^a-z0-9_]/', '', $state)
                . ' term=' . ($lesson->term_id === null ? 'none' : (string) ((int) $lesson->term_id))
                . ' completed_at=' . ($lesson->completed_at === null ? 'null' : (string) $lesson->completed_at)
                . ' archived_at=' . ($lesson->archived_at === null ? 'null' : (string) $lesson->archived_at));
            \WP_CLI::log(self::preflight($lessonId));
            \WP_CLI::log('No change made. Re-run with --confirm=' . self::CONFIRM . ' to capture the immutable snapshot through the canonical Finance retry seam.');
            return;
        }
        if ($snapshotId > 0) {
            $payabilityFact = self::effectivePayability($lessonId);
            if ($payabilityFact['state'] === 'present' && self::openCaptureDebtCount($lessonId) === 0) {
                \WP_CLI::success('Immutable Finance snapshot #' . $snapshotId . ' and effective payability (' . $payabilityFact['disposition'] . ') already exist for Lesson ' . $lessonId . '; no change made. No snapshot, evaluation or override was written.');
                return;
            }
            if ($payabilityFact['state'] === 'unavailable') {
                \WP_CLI::error('Effective payability could not be read for Lesson ' . $lessonId . '; no change was made.');
                return;
            }
        }
        $result = array();
        try {
            $result = (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService())->retryCapture($lessonId);
        } catch (\Throwable $error) {
            $message = trim($error->getMessage());
            $code = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'Finance snapshot backfill was refused.';
            \WP_CLI::error($code);
            return;
        }
        if ((string) ($result['state'] ?? '') !== 'captured') {
            $reason = preg_replace('/[^a-z0-9_]/', '', (string) ($result['reason'] ?? 'finance_pending')) ?: 'finance_pending';
            $capturedSnapshotId = (int) ($result['snapshot_id'] ?? 0);
            if ($capturedSnapshotId > 0) {
                \WP_CLI::error('Immutable Finance snapshot #' . $capturedSnapshotId . ' exists for Lesson ' . $lessonId . ', but payability remains pending (' . $reason . '). No duplicate snapshot was created.');
            }
            \WP_CLI::error('Finance snapshot backfill remains pending (' . $reason . '); no snapshot was asserted.');
        }
        \WP_CLI::success('Immutable Finance snapshot #' . (int) ($result['snapshot_id'] ?? 0)
            . ' captured for Lesson ' . $lessonId
            . ' (payability=' . preg_replace('/[^a-z0-9_]/', '', (string) ($result['payability'] ?? 'unknown')) . ').');
    }

    /**
     * Report authoritative per-Teacher/per-period reconciliation evidence for resolving a lessonless
     * snapshot exception. Read-only: it never creates a run, resolves an exception or changes a Finance fact.
     *
     * ## OPTIONS
     *
     * <teacher-id>
     * : Positive Teacher id.
     *
     * <batch-run-id>
     * : Completed statement batch run id whose period is the evidence period.
     *
     * ## EXAMPLE
     *     wp dzn-finance lessonless-evidence 15 11 --user=1
     */
    public function lessonless_evidence(array $args, array $assoc): void {
        self::requireOperator();
        $teacherId = self::positiveIdArgument($args[0] ?? null, 'A positive Teacher id is required: wp dzn-finance lessonless-evidence <teacher-id> <batch-run-id> --user=<administrator_id>');
        $batchRunId = self::positiveIdArgument($args[1] ?? null, 'A positive completed statement batch run id is required: wp dzn-finance lessonless-evidence <teacher-id> <batch-run-id> --user=<administrator_id>');
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $teacher = $wpdb->get_row($wpdb->prepare("SELECT id,status,archived_at FROM {$p}teachers WHERE id=%d", $teacherId));
        if (!$teacher || $teacher->archived_at !== null || (string) $teacher->status === 'archived') \WP_CLI::error('A live Teacher is required for lessonless resolution evidence.');
        $batch = $wpdb->get_row($wpdb->prepare("SELECT id,result_json,state,completed_at FROM {$p}finance_statement_batch_runs WHERE id=%d", $batchRunId));
        $period = FinanceReconciliationService::batchRunPeriod($batch);
        if (!$batch || (string) $batch->state !== 'completed' || $period === null) \WP_CLI::error('A completed statement batch run with a recorded period is required.');
        if (!FinanceReconciliationService::batchRunRecordedSnapshotGap($batch, $teacherId)) \WP_CLI::error('The selected completed batch run does not record a snapshot-missing gap for this Teacher; choose the batch run that reported the missing snapshots.');
        [$start, $end] = $period;
        $now = gmdate('Y-m-d H:i:s');
        if (!FinanceRule::utc($start) || !FinanceRule::utc($end) || $end <= $start || $end > $now) \WP_CLI::error('finance_reconciliation_evidence_period_invalid');
        try {
            $preview = (new \Delnavazan\Platform\Core\Application\Finance\TeacherStatementService())->previewPeriod($teacherId, $start, $end);
        } catch (\Throwable $error) {
            \WP_CLI::error('finance_reconciliation_evidence_unavailable');
            return;
        }
        $missing = array_keys((array) ($preview['missing'] ?? array()));
        sort($missing, SORT_NUMERIC);
        if (count($missing) > 0 || (int) ($preview['pending_lessons'] ?? 0) > 0) \WP_CLI::error('finance_reconciliation_evidence_missing:lesson_ids=' . implode(',', array_map('intval', $missing)));
        if ((int) ($preview['active_lessons'] ?? 0) < 1) \WP_CLI::error('finance_reconciliation_evidence_empty');
        $digest = FinanceReconciliationService::lessonlessEvidenceDigest($teacherId, $batchRunId, $start, $end, $preview);
        \WP_CLI::success('Lessonless resolution evidence: teacher=' . $teacherId
            . ' batch_run=' . $batchRunId
            . ' period=' . $start . '..' . $end
            . ' active_lessons=' . (int) $preview['active_lessons']
            . ' archived_lessons=' . (int) $preview['archived_lessons']
            . ' payable_lessons=' . (int) $preview['payable_lessons']
            . ' non_payable_lessons=' . (int) $preview['non_payable_lessons']
            . ' pending_lessons=' . (int) $preview['pending_lessons']
            . ' missing=0 evidence_digest=' . $digest . '.');
    }

    /** Separate snapshot/payability evidence for an existing snapshot; read-only. */
    private static function effectivePayability(int $lessonId): array {
        try {
            $payability = (new LessonPayabilityService())->effective($lessonId);
            if ($payability === null) return array('state' => 'missing', 'disposition' => null);
            $disposition = preg_replace('/[^a-z0-9_]/', '', (string) ($payability['disposition'] ?? ''));
            return array('state' => 'present', 'disposition' => $disposition === '' ? 'unknown' : $disposition);
        } catch (\Throwable $error) {
            return array('state' => 'unavailable', 'disposition' => null);
        }
    }

    /** Number of open exact-Lesson snapshot capture debts; read-only. */
    private static function openCaptureDebtCount(int $lessonId): int {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code='snapshot_missing_for_lesson' AND lesson_id=%d AND state='open'",
            $lessonId
        ));
    }

    /** Read-only capture-readiness facts for report mode; never writes or exposes amounts/rates. */
    private static function preflight(int $lessonId): string {
        try {
            $facts = (new FinanceFacts())->context($lessonId);
            $instant = (string) ($facts['occurrence_starts_at_utc'] ?? '');
            $introPolicy = 'not_required';
            if ((string) ($facts['kind'] ?? '') === 'introductory') {
                $resolvedPolicy = (new FinancePolicyService())->resolve('INTRO_PAYABILITY_POLICY', $instant);
                $introPolicy = !empty($resolvedPolicy['set']) ? 'ok' : 'unset';
            }
            $rate = (new TeacherRateService())->resolveFor((int) $facts['teacher_id'], (int) $facts['course_id'], $instant);
            $rateState = !empty($rate['resolved']) ? 'ok' : 'gap';
            $payability = (new LessonPayabilityService())->effective($lessonId);
            $payabilityState = $payability === null ? 'not_evaluated' : preg_replace('/[^a-z0-9_]/', '', (string) ($payability['disposition'] ?? 'pending'));
            return 'preflight=ok intro_policy=' . $introPolicy
                . ' rate=' . $rateState
                . ' payability=' . ($payabilityState !== '' ? $payabilityState : 'pending')
                . ' finalised=' . (!empty($facts['finalised']) ? 'true' : 'false');
        } catch (\Throwable $error) {
            return 'preflight=unavailable';
        }
    }
}
