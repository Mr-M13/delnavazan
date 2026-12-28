<?php
namespace Delnavazan\Platform\Admin\Cli;

use Delnavazan\Platform\Core\Application\Finance\FinanceFacts;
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
        $lessonId = isset($args[0]) ? (int) $args[0] : 0;
        if ($lessonId < 1) \WP_CLI::error('A positive Lesson id is required: wp dzn-finance backfill-snapshot <lesson-id> --user=<administrator_id>');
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
                \WP_CLI::log('Lesson ' . $lessonId . ' already has immutable Finance snapshot #' . $snapshotId . '; no change made. Re-run with --confirm=' . self::CONFIRM . ' to converge payability through the canonical Finance retry seam.');
                \WP_CLI::log(self::preflight($lessonId));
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
            $payabilityState = $payability === null ? 'pending' : preg_replace('/[^a-z0-9_]/', '', (string) ($payability['disposition'] ?? 'pending'));
            return 'preflight=ok intro_policy=' . $introPolicy
                . ' rate=' . $rateState
                . ' payability=' . ($payabilityState !== '' ? $payabilityState : 'pending')
                . ' finalised=' . (!empty($facts['finalised']) ? 'true' : 'false');
        } catch (\Throwable $error) {
            return 'preflight=unavailable';
        }
    }
}
