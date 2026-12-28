<?php
/**
 * WordPress-free behavioural proof for the introductory Lesson completion authority.
 *
 * A booking-linked introductory Lesson must continue through the post-intro workflow, while a
 * standalone introductory Lesson can be completed by the authorised Lesson command. Both paths
 * use the same atomic Lesson transition and neither may touch a canonical Term Lesson.
 */
namespace Delnavazan\Platform\Core\Application\Finance {
    final class LessonFinanceOrchestrationService {
        public static array $retryCalls = array();
        public static array $retryResult = array();
        public static ?\Throwable $retryThrow = null;
        public function captureAfterCompletion(int $lessonId, string $trigger = 'completion'): array {
            $GLOBALS['dzn_intro_outcome_capture'][] = array($lessonId, $trigger);
            if (!empty($GLOBALS['dzn_intro_outcome_capture_throw'])) throw new \RuntimeException('finance_snapshot_unavailable');
            return array('state' => 'captured');
        }
        public function retryCapture(int $lessonId): array {
            self::$retryCalls[] = $lessonId;
            if (self::$retryThrow !== null) throw self::$retryThrow;
            return self::$retryResult;
        }
    }
}

namespace {
    final class DznIntroOutcomeFakeWpdb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public ?object $row = null;
        public int $snapshotId = 0;
        public array $updates = array();
        public array $queries = array();
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        public function get_row(string $sql): ?object { return $this->row; }
        public function get_var(string $sql): string { return (string) $this->snapshotId; }
        public function update(string $table, array $data, array $where): int { $this->updates[] = array($table, $data, $where); return 1; }
        public function query(string $sql): bool { $this->queries[] = $sql; return true; }
    }
    final class DznFakeWpCliExit extends RuntimeException {}
    final class WP_CLI {
        public static array $logs = array();
        public static array $successes = array();
        public static array $commands = array();
        public static function add_command(string $name, mixed $callable): void { self::$commands[] = $name; }
        public static function log(string $message): void { self::$logs[] = $message; }
        public static function success(string $message): void { self::$successes[] = $message; }
        public static function error(string $message): void { throw new DznFakeWpCliExit($message); }
    }

    $GLOBALS['dzn_intro_outcome_can_manage'] = true;
    function current_user_can(string $capability): bool {
        if (isset($GLOBALS['dzn_intro_outcome_caps']) && is_array($GLOBALS['dzn_intro_outcome_caps'])) {
            return in_array($capability, $GLOBALS['dzn_intro_outcome_caps'], true);
        }
        return (bool) ($GLOBALS['dzn_intro_outcome_can_manage'] && $capability === 'dzn_manage_lessons');
    }
    function get_current_user_id(): int { return 7; }

    require_once dirname(__DIR__) . '/src/Core/Application/LessonService.php';
    require_once dirname(__DIR__) . '/src/Admin/Cli/FinanceRecoveryCommand.php';

    $assert = static function (bool $condition, string $message): void {
        if (!$condition) throw new RuntimeException($message);
    };
    $refresh = static function (array $overrides = array()): object {
        $row = (object) array_merge(array(
            'id' => 41,
            'record_model' => 'legacy_phase1',
            'lesson_type' => 'introductory',
            'booking_request_id' => null,
            'enrolment_id' => null,
            'term_id' => null,
            'archived_at' => null,
            'current_schedule_version_id' => 73,
            'status' => 'scheduled',
        ), $overrides);
        $GLOBALS['wpdb']->row = $row;
        return $row;
    };

    $GLOBALS['dzn_intro_outcome_capture'] = array();
    $GLOBALS['wpdb'] = new DznIntroOutcomeFakeWpdb();
    $service = new \Delnavazan\Platform\Core\Application\LessonService();

    // A standalone introductory Lesson completes atomically through Lesson authority and then asks
    // the Finance orchestration seam to capture its snapshot without coupling completion to success.
    $refresh();
    $service->completeScheduledIntroductory(41, 73);
    $assert(count($GLOBALS['wpdb']->updates) === 1, 'standalone completion must perform exactly one Lesson update');
    $update = $GLOBALS['wpdb']->updates[0];
    $assert($update[1]['status'] === 'completed', 'standalone completion must record completed status');
    $assert(isset($update[1]['completed_at']) && (int) $update[1]['updated_by'] === 7, 'completion must stamp the completion instant and actor');
    $assert($update[2] === array('id' => 41, 'current_schedule_version_id' => 73, 'status' => 'scheduled'), 'completion must be fenced by the expected occurrence and prior state');
    $assert($GLOBALS['dzn_intro_outcome_capture'] === array(array(41, 'legacy_intro_completion')), 'standalone completion must invoke Finance capture after commit with the legacy intro trigger');

    // Replaying an already-completed legacy introductory Lesson converges without another Lesson
    // update, while still offering the orchestration seam a chance to repair a missing snapshot.
    $refresh(array('status' => 'completed'));
    $service->completeScheduledIntroductory(41, 73);
    $assert(count($GLOBALS['wpdb']->updates) === 1, 'an already-completed Lesson must not be updated again');
    $assert(count($GLOBALS['dzn_intro_outcome_capture']) === 2, 'a completed replay must still invoke Finance capture convergence');

    // A booking-linked Lesson may not bypass the post-intro authority.
    $refresh(array('booking_request_id' => 91));
    $blocked = false;
    try { $service->completeScheduledIntroductory(41, 73); }
    catch (\InvalidArgumentException $error) { $blocked = $error->getMessage() === 'booking_linked_intro_requires_post_intro_outcome'; }
    $assert($blocked && count($GLOBALS['wpdb']->updates) === 1, 'a booking-linked introductory Lesson must not bypass the post-intro outcome workflow');

    // The confirmed-booking path still requires its booking provenance.
    $refresh();
    $blocked = false;
    try { $service->completeIntroductory(41, 73); }
    catch (\InvalidArgumentException $error) { $blocked = $error->getMessage() === 'confirmed_intro_lesson_required'; }
    $assert($blocked && count($GLOBALS['wpdb']->updates) === 1, 'the booking-confirmed completion path must refuse an unlinked introductory Lesson');

    // A canonical Term Lesson is never completed by this legacy command.
    $refresh(array('record_model' => 'canonical_term_lesson_v1'));
    $blocked = false;
    try { $service->completeScheduledIntroductory(41, 73); }
    catch (\InvalidArgumentException $error) { $blocked = $error->getMessage() === 'confirmed_intro_lesson_required'; }
    $assert($blocked && count($GLOBALS['wpdb']->updates) === 1, 'the legacy introductory command must not mutate a canonical Term Lesson');
    $assert(count($GLOBALS['dzn_intro_outcome_capture']) === 2, 'refused completion attempts must not invoke Finance capture');

    // Finance failure isolation: even when the orchestration seam throws, completion already
    // committed and the exception must not escape the Lesson authority.
    $GLOBALS['dzn_intro_outcome_capture_throw'] = true;
    $refresh();
    $service->completeScheduledIntroductory(41, 73);
    $assert(count($GLOBALS['wpdb']->updates) === 2 && count($GLOBALS['wpdb']->queries) > 0, 'completion must still commit when Finance capture throws after commit');
    $lastUpdate = $GLOBALS['wpdb']->updates[count($GLOBALS['wpdb']->updates) - 1];
    $assert($lastUpdate[1]['status'] === 'completed', 'Finance failure must not roll back or suppress the completion');
    $assert(count($GLOBALS['dzn_intro_outcome_capture']) === 3, 'the Finance seam must have been attempted after commit');
    $GLOBALS['dzn_intro_outcome_capture_throw'] = false;

    // Recovery CLI: report-first, capability-gated, exact confirm token, delegates to retryCapture,
    // truthful about existing snapshots/pending payability and sanitises exception text.
    $commandClass = \Delnavazan\Platform\Admin\Cli\FinanceRecoveryCommand::class;
    $commandClass::register();
    $assert(in_array('dzn-finance', WP_CLI::$commands, true), 'the Finance recovery CLI must register dzn-finance');
    $command = new $commandClass();
    $lessonRow = (object) array(
        'id' => 155, 'teacher_id' => 15, 'record_model' => 'legacy_phase1', 'lesson_type' => 'introductory',
        'status' => 'completed', 'lifecycle_state' => null, 'term_id' => null,
        'completed_at' => '2026-12-27 14:00:00', 'archived_at' => null,
    );
    $GLOBALS['wpdb']->row = $lessonRow;
    $GLOBALS['wpdb']->snapshotId = 0;
    $resetCli = static function (): void {
        WP_CLI::$logs = array();
        WP_CLI::$successes = array();
        \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryCalls = array();
        \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryResult = array();
        \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryThrow = null;
    };

    $resetCli();
    $GLOBALS['dzn_intro_outcome_caps'] = array('manage_options');
    $caught = null;
    try { $command->backfill_snapshot(array('155'), array()); } catch (DznFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && str_contains($caught->getMessage(), 'Administrator with Finance statement authority'), 'Finance recovery must refuse a caller without statement authority');
    $assert(\Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryCalls === array(), 'unauthorised recovery must not reach retryCapture');

    $GLOBALS['dzn_intro_outcome_caps'] = array('manage_options', 'dzn_manage_finance_statements');
    $resetCli();
    $updatesBefore = count($GLOBALS['wpdb']->updates);
    $command->backfill_snapshot(array('155'), array());
    $assert(count($GLOBALS['wpdb']->updates) === $updatesBefore, 'report mode must not update any row');
    $assert(\Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryCalls === array(), 'report mode must not invoke retryCapture');
    $assert(str_contains(implode("\n", WP_CLI::$logs), 'DRY_RUN lesson=155') && str_contains(implode("\n", WP_CLI::$logs), 'preflight=') && str_contains(implode("\n", WP_CLI::$logs), 'No change made.'), 'report mode must print sanitized Lesson facts, preflight facts and no-change guidance');

    $resetCli();
    $caught = null;
    try { $command->backfill_snapshot(array('155'), array('confirm' => 'WRONG')); } catch (DznFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && str_contains($caught->getMessage(), 'Invalid confirmation token'), 'a wrong confirm token must be refused');
    $assert(\Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryCalls === array(), 'a wrong confirm token must not reach retryCapture');

    $resetCli();
    \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryResult = array('state' => 'captured', 'snapshot_id' => 77, 'payability' => 'non_payable');
    $command->backfill_snapshot(array('155'), array('confirm' => 'BACKFILL_FINANCE_SNAPSHOT'));
    $assert(\Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryCalls === array(155), 'confirm mode must delegate to retryCapture for the Lesson');
    $assert(str_contains(implode("\n", WP_CLI::$successes), 'snapshot #77') && str_contains(implode("\n", WP_CLI::$successes), 'payability=non_payable'), 'confirmed recovery must report the snapshot and recorded payability disposition');

    $resetCli();
    $GLOBALS['wpdb']->snapshotId = 77;
    $command->backfill_snapshot(array('155'), array());
    $assert(\Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryCalls === array(), 'existing-snapshot report mode must make no change');
    $assert(str_contains(implode("\n", WP_CLI::$logs), 'already has immutable Finance snapshot #77'), 'existing-snapshot report mode must state the snapshot exists');
    $resetCli();
    \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryResult = array('state' => 'captured', 'snapshot_id' => 77, 'payability' => 'non_payable');
    $command->backfill_snapshot(array('155'), array('confirm' => 'BACKFILL_FINANCE_SNAPSHOT'));
    $assert(\Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryCalls === array(155), 'existing-snapshot confirm mode must converge payability through retryCapture');

    $resetCli();
    \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryResult = array('state' => 'finance_pending', 'reason' => 'payability_pending', 'snapshot_id' => 77);
    $caught = null;
    try { $command->backfill_snapshot(array('155'), array('confirm' => 'BACKFILL_FINANCE_SNAPSHOT')); } catch (DznFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && str_contains($caught->getMessage(), 'Immutable Finance snapshot #77 exists for Lesson 155') && !str_contains($caught->getMessage(), 'no snapshot was asserted'), 'pending payability with an existing snapshot must not claim no snapshot was asserted');

    $resetCli();
    \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryResult = array('state' => 'finance_pending', 'reason' => 'finance_policy_unset', 'snapshot_id' => null);
    $caught = null;
    try { $command->backfill_snapshot(array('155'), array('confirm' => 'BACKFILL_FINANCE_SNAPSHOT')); } catch (DznFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && str_contains($caught->getMessage(), 'no snapshot was asserted') && str_contains($caught->getMessage(), 'finance_policy_unset'), 'pending capture without a snapshot must report the pending reason and no snapshot');

    $resetCli();
    \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService::$retryThrow = new RuntimeException("secret-provider-detail\nraw");
    $caught = null;
    try { $command->backfill_snapshot(array('155'), array('confirm' => 'BACKFILL_FINANCE_SNAPSHOT')); } catch (DznFakeWpCliExit $error) { $caught = $error; }
    $assert($caught !== null && $caught->getMessage() === 'Finance snapshot backfill was refused.', 'exception text from retryCapture must be sanitised');
    $assert(!str_contains($caught->getMessage(), 'secret-provider-detail'), 'raw exception detail must not leak through the CLI');

    unset($GLOBALS['dzn_intro_outcome_caps']);
    echo "PASS introductory Lesson completion separates booking and standalone authority\n";
}
