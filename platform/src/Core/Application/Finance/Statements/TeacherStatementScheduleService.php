<?php
namespace Delnavazan\Platform\Core\Application\Finance\Statements;

use Delnavazan\Platform\Core\Application\Finance\{FinancePolicyService,FinanceSupport};
use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceStatementRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\StatementBatchRunRepository;
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Core\Support\PersianCalendar;

/**
 * Recoverable draft-only statement scheduling on the Persian calendar.
 *
 * Default off. When enabled, a daily worker prepares drafts for the previous completed Persian
 * month, interpreted in the period's bound statement timezone (the timezone policy resolved once
 * when the period is constructed). It never issues or emails a statement: those remain explicit
 * administrator actions. One durable run row per Persian month makes the job idempotent and gives an
 * administrator a retryable history. A UTC calendar month is never relabelled as Persian.
 */
final class TeacherStatementScheduleService {
    public const HOOK = 'dzn_monthly_statement_draft';
    public const FAILED_ACTION = 'dzn_monthly_statement_draft_failed';
    public const SKIPPED_ACTION = 'dzn_monthly_statement_draft_skipped';
    public const COMPLETED_ACTION = 'dzn_monthly_statement_draft_completed';
    public const NOOP_ACTION = 'dzn_monthly_statement_draft_noop';
    public const OPTION_ENABLED = 'dzn_monthly_statement_draft_enabled';
    public const ACTOR_OPTION = 'dzn_monthly_statement_draft_actor';
    public const MANAGE_CAPABILITY = 'dzn_manage_finance_statements';
    public const VIEW_CAPABILITY = 'dzn_view_finance_authority';

    public function __construct(
        private ?TeacherStatementBatchService $batch = null,
        private ?StatementBatchRunRepository $runs = null,
        private ?FinanceStatementRepository $statements = null
    ) {
        $this->batch ??= new TeacherStatementBatchService();
        $this->runs ??= new StatementBatchRunRepository();
        $this->statements ??= new FinanceStatementRepository();
    }

    public static function register(): void {
        add_action(self::HOOK, array(__CLASS__, 'runDue'));
        add_action('init', array(__CLASS__, 'schedule'));
    }
    public static function schedule(): void {
        if (!function_exists('wp_next_scheduled') || !function_exists('wp_schedule_event')) return;
        if ((string) get_option(self::OPTION_ENABLED, '0') !== '1') return;
        if (!wp_next_scheduled(self::HOOK)) wp_schedule_event(time() + 300, 'daily', self::HOOK);
    }
    public static function runDue(): void {
        if ((string) get_option(self::OPTION_ENABLED, '0') !== '1') { do_action(self::SKIPPED_ACTION, 'disabled'); return; }
        $actor = (int) get_option(self::ACTOR_OPTION, 0);
        if ($actor < 1) { do_action(self::SKIPPED_ACTION, 'actor_unconfigured'); return; }
        $previous = (int) get_current_user_id();
        wp_set_current_user($actor);
        try {
            $service = new self();
            $readiness = $service->readiness($actor);
            if (empty($readiness['ready'])) {
                do_action(self::SKIPPED_ACTION, 'readiness_blocked');
                return;
            }
            $result = $service->runPreviousMonth(false);
            $state = (string) ($result['state'] ?? 'unknown');
            if ($state === 'failed') do_action(self::FAILED_ACTION, 'statement_batch_failed');
            elseif ($state === 'completed') do_action(self::COMPLETED_ACTION, $state);
            elseif (in_array($state, array('already_completed', 'already_running'), true)) do_action(self::NOOP_ACTION, $state);
            else do_action(self::SKIPPED_ACTION, $state !== '' ? $state : 'unknown');
        } catch (\Throwable $error) {
            /* the durable run row keeps the failure visible; health also receives the controlled failure */
            do_action(self::FAILED_ACTION, get_class($error));
        } finally {
            wp_set_current_user($previous > 0 ? $previous : 0);
        }
    }
    public function enabled(): bool { return (string) get_option(self::OPTION_ENABLED, '0') === '1'; }
    public function setEnabled(bool $enabled): void {
        FinanceSupport::requireCapability(self::MANAGE_CAPABILITY);
        if ($enabled) {
            $readiness = $this->readiness(max(0, (int) get_current_user_id()));
            if (empty($readiness['ready'])) throw new \RuntimeException('statement_schedule_readiness_blocked');
        }
        update_option(self::OPTION_ENABLED, $enabled ? '1' : '0', false);
        if ($enabled) update_option(self::ACTOR_OPTION, max(0, (int) get_current_user_id()), false);
    }

    /**
     * Read-only operational readiness gate for automatic Persian-month draft generation.
     *
     * Automatic drafts may only be enabled/run when the acting scheduler account is active and
     * holds both statement-management and finance-view authority, no blocking Finance exception is
     * open, and the previous completed Persian-month preview has no missing snapshots, pending
     * payability or Teacher failure. Nothing is repaired or written by this check.
     *
     * @return array{ready:bool,blockers:list<string>,actor_id:?int,period_month:?string,open_blocking_exceptions:?int,teachers_not_ready:?int,checked_at_utc:string}
     */
    public function readiness(?int $actorId = null): array {
        $actorId = $actorId ?? (int) get_option(self::ACTOR_OPTION, 0);
        $blockers = array();
        if ($actorId < 1) {
            $blockers[] = 'actor_unconfigured';
        } else {
            $user = function_exists('get_userdata') ? get_userdata($actorId) : false;
            if (!is_object($user) || (int) ($user->user_status ?? 0) !== 0) {
                $blockers[] = 'actor_missing_or_inactive';
            } else {
                $can = static function (string $capability) use ($actorId, $user): bool {
                    if (function_exists('user_can')) return user_can($actorId, $capability);
                    return method_exists($user, 'has_cap') && $user->has_cap($capability);
                };
                if (!$can(self::MANAGE_CAPABILITY)) $blockers[] = 'actor_manage_capability_missing';
                if (!$can(self::VIEW_CAPABILITY)) $blockers[] = 'actor_view_capability_missing';
            }
        }
        $openCount = null;
        try {
            $openCount = $this->statements->openBlockingExceptionCount();
            if ($openCount > 0) $blockers[] = 'open_blocking_finance_exceptions';
        } catch (\Throwable $error) {
            $blockers[] = 'readiness_read_failed';
        }
        $month = null;
        $notReady = null;
        $now = gmdate('Y-m-d H:i:s');
        try {
            $binding = StatementPeriod::resolve(new FinancePolicyService(), $now, true);
            $period = PersianCalendar::previousMonthForInstant($now, StatementPeriod::boundaryTimezone($binding['timezone']));
            $month = (string) ($period['key'] ?? '');
            $batch = $this->batch ??= new TeacherStatementBatchService();
            $preview = $batch->previewPeriod($batch->persianPeriod($month, $binding));
            $notReady = 0;
            $previewReadFailed = false;
            foreach ((array) ($preview['teachers'] ?? array()) as $teacher) {
                $reason = trim((string) ($teacher['reason'] ?? ''));
                if ((int) ($teacher['missing_count'] ?? 0) > 0
                    || count((array) ($teacher['missing'] ?? array())) > 0
                    || (int) ($teacher['pending_lessons'] ?? 0) > 0
                    || $reason !== '') {
                    $notReady++;
                }
                if ($reason === 'upstream_aggregate_invalid') $previewReadFailed = true;
            }
            if ($notReady > 0) $blockers[] = 'previous_period_not_ready';
            if ($previewReadFailed) $blockers[] = 'readiness_preview_failed';
        } catch (\Throwable $error) {
            $blockers[] = 'readiness_preview_failed';
        }
        $blockers = array_values(array_unique($blockers));
        return array(
            'ready' => $blockers === array(),
            'blockers' => $blockers,
            'actor_id' => $actorId > 0 ? $actorId : null,
            'period_month' => $month !== '' ? $month : null,
            'open_blocking_exceptions' => $openCount,
            'teachers_not_ready' => $notReady,
            'checked_at_utc' => $now,
        );
    }
    /** @return list<object> */
    public function history(int $limit = 20): array {
        FinanceSupport::requireCapability(self::VIEW_CAPABILITY);
        return $this->runs->recent($limit);
    }
    /** @return array<string,mixed> */
    public function runPreviousMonth(bool $requireEnabled = true): array {
        if ($requireEnabled && !$this->enabled()) return array('state' => 'disabled');
        // The same binding every statement entry point resolves: the zone of the period being built,
        // read once here so the month boundaries and the recorded timezone can never disagree.
        $binding = StatementPeriod::resolve(new FinancePolicyService(), gmdate('Y-m-d H:i:s'));
        $period = PersianCalendar::previousMonthForInstant(gmdate('Y-m-d H:i:s'), StatementPeriod::boundaryTimezone($binding['timezone']));
        return $this->runPersianMonth($period['key'], $binding);
    }
    /**
     * Legacy UTC month entry point retained for callers that explicitly want a UTC month.
     *
     * @return array<string,mixed>
     */
    public function runMonth(string $month): array {
        FinanceSupport::requireCapability(self::MANAGE_CAPABILITY);
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month) !== 1) throw new \InvalidArgumentException('statement_batch_month_invalid');
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', new \DateTimeZone('UTC'));
        if (!$start) throw new \InvalidArgumentException('statement_batch_month_invalid');
        $end = $start->modify('+1 month');
        if ($end->format('Y-m-d H:i:s') > gmdate('Y-m-d H:i:s')) throw new \InvalidArgumentException('statement_period_not_elapsed');
        $period = array(
            'month' => $month,
            'period_key' => 'utc_month:' . $month,
            'period_label' => 'UTC month ' . $month,
            'calendar' => 'gregorian_utc',
            'timezone' => 'UTC',
            'period_start' => $start->format('Y-m-d H:i:s'),
            'period_end' => $end->format('Y-m-d H:i:s'),
        );
        return $this->runPeriod($period, 'utc_month:' . $month);
    }

    /** @return array<string,mixed> */
    public function runPersianMonth(string $month, ?array $binding = null): array {
        FinanceSupport::requireCapability(self::MANAGE_CAPABILITY);
        $period = (new TeacherStatementBatchService())->persianPeriod($month, $binding);
        return $this->runPeriod($period, 'persian_month:' . $month);
    }

    /** @return array<string,mixed> */
    private function runPeriod(array $period, string $runKey): array {
        $month = (string) ($period['month'] ?? '');
        if ($month === '') throw new \InvalidArgumentException('statement_batch_month_invalid');
        $this->runs->begin();
        try {
            $run = $this->runs->byRunKey($runKey, true);
            if ($run && (string) $run->state === 'completed') { $this->runs->commit(); return array('state' => 'already_completed', 'run' => $run); }
            $now = gmdate('Y-m-d H:i:s');
            $actor = max(0, (int) get_current_user_id());
            if ($run && (string) $run->state === 'running' && $run->lease_expires_at !== null && (string) $run->lease_expires_at > $now) {
                $this->runs->commit();
                return array('state' => 'already_running', 'run' => $run);
            }
            if ($run) {
                $attempt = (int) $run->attempt_count + 1;
                $this->runs->update((int) $run->id, (int) $run->run_version, array(
                    'state' => 'running', 'attempt_count' => $attempt, 'last_error_code' => null,
                    'started_at' => $now, 'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'updated_at' => $now, 'updated_by' => $actor,
                ));
                $runId = (int) $run->id;
            } else {
                $runId = $this->runs->insert(array(
                    'uid' => Identifier::uid(), 'run_key' => $runKey, 'period_month' => $month, 'mode' => 'draft_only',
                    'state' => 'running', 'attempt_count' => 1, 'last_error_code' => null, 'result_json' => null,
                    'started_at' => $now, 'completed_at' => null, 'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + 3600),
                    'run_version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => $actor, 'updated_by' => $actor,
                ));
            }
            $this->runs->commit();
        } catch (\Throwable $error) {
            $this->runs->rollback();
            throw $error;
        }
        $result = array();
        try {
            $result = $this->batch->runPeriod($period, array('issue' => '', 'email' => ''), 'scheduled-draft:' . $runKey . ':' . $runId);
            $readFailure = false;
            foreach ((array) ($result['teachers'] ?? array()) as $teacher) {
                if ((string) ($teacher['reason'] ?? '') === 'upstream_aggregate_invalid') { $readFailure = true; break; }
            }
            $state = $readFailure ? 'failed' : 'completed';
            $errorCode = $readFailure ? 'upstream_aggregate_invalid' : null;
        } catch (\Throwable $error) {
            $state = 'failed'; $errorCode = preg_match('/^[a-z0-9_]{3,64}$/D', trim($error->getMessage())) === 1 ? trim($error->getMessage()) : 'statement_batch_failed';
        }
        $finished = gmdate('Y-m-d H:i:s');
        $this->runs->begin();
        try {
            $fresh = $this->runs->find($runId, true);
            if (!$fresh) throw new \RuntimeException('statement_batch_run_required');
            $this->runs->update($runId, (int) $fresh->run_version, array(
                'state' => $state, 'last_error_code' => $errorCode,
                'result_json' => $result === array() ? null : wp_json_encode($result),
                'completed_at' => $finished, 'lease_expires_at' => null, 'updated_at' => $finished, 'updated_by' => max(0, (int) get_current_user_id()),
            ));
            $this->runs->commit();
        } catch (\Throwable $error) {
            $this->runs->rollback();
            throw $error;
        }
        return array('state' => $state, 'run_id' => $runId, 'month' => $month, 'result' => $result);
    }
}
