<?php
namespace Delnavazan\Platform\Core\Application\Finance\Integrity;

use Delnavazan\Platform\Core\Application\Finance\{FinanceRule,FinanceSupport};

/**
 * Pure, non-mutating proof of a reconciliation run and its findings (§11.2).
 *
 * A run is append-only evidence: its finding sequence is gap-free, every finding code is a member of the
 * single finding vocabulary, every severity is declared, and every compared value is an exact integer or
 * an explicit digest. A malformed run is refused rather than returned as a diagnostic.
 */
final class FinanceReconciliationIntegrity {
    public static function assertRun(object $run,array $findings):void{
        if(!in_array((string)$run->state,FinanceRule::RECONCILIATION_RUN_STATES,true))throw new \RuntimeException('upstream_aggregate_invalid');
        if(!FinanceRule::utc((string)$run->period_start_utc)||!FinanceRule::utc((string)$run->period_end_utc)||(string)$run->period_end_utc<=(string)$run->period_start_utc)throw new \RuntimeException('upstream_aggregate_invalid');
        if((string)$run->state==='failed'&&($run->failure_reason_code===null||!FinanceRule::exceptionReason((string)$run->failure_reason_code)))throw new \RuntimeException('upstream_aggregate_invalid');
        if((string)$run->state!=='failed'&&$run->failure_reason_code!==null)throw new \RuntimeException('upstream_aggregate_invalid');
        $previous=0;
        foreach($findings as $finding){
            if((int)$finding->finding_sequence!==$previous+1)throw new \RuntimeException('upstream_aggregate_invalid');
            $previous=(int)$finding->finding_sequence;
            if(!FinanceRule::findingCode((string)$finding->finding_code))throw new \RuntimeException('finance_vocabulary_member_not_allowed');
            if(!FinanceRule::member((string)$finding->severity,FinanceRule::SEVERITIES))throw new \RuntimeException('finance_vocabulary_member_not_allowed');
            if($finding->expected_digest!==null&&!preg_match('/^[a-f0-9]{64}$/D',(string)$finding->expected_digest))throw new \RuntimeException('upstream_aggregate_invalid');
            if($finding->observed_digest!==null&&!preg_match('/^[a-f0-9]{64}$/D',(string)$finding->observed_digest))throw new \RuntimeException('upstream_aggregate_invalid');
        }
        if((int)$run->mismatch_count!==count($findings))throw new \RuntimeException('upstream_aggregate_invalid');
    }
    /**
     * §11.2: the declared counters of one completed run, each in its own unit.
     *
     * `line_count` and `matched_count` both count Teacher-periods — the one unit a run compares — so
     * `matched_count` is the number of compared Teacher-periods that produced *no* finding, never the
     * number of Teachers minus the number of findings. `mismatch_count` counts the findings those
     * Teacher-periods produced and `unresolved_count` counts the blocking findings among them, which is
     * what `assertRun()` and the operator surface already expect.
     *
     * @param array<int,int>                      $scope the compared Teacher ids
     * @param array<int,array<string,mixed>>      $findings the run's findings, in sequence
     * @return array{line_count:int,matched_count:int,mismatch_count:int,unresolved_count:int}
     */
    public static function counters(array $scope,array $findings):array{
        $compared=array();
        foreach($scope as $teacherId)$compared[(int)$teacherId]=true;
        $withFindings=array();$unresolved=0;
        foreach($findings as $finding){
            $teacherId=isset($finding['teacher_id'])?(int)$finding['teacher_id']:0;
            if(isset($compared[$teacherId]))$withFindings[$teacherId]=true;
            if((string)($finding['severity']??'')==='blocking')$unresolved++;
        }
        return array(
            'line_count'=>count($compared),
            'matched_count'=>count($compared)-count($withFindings),
            'mismatch_count'=>count($findings),
            'unresolved_count'=>$unresolved,
        );
    }
    /** §11.2: the run's findings digest over the declared, ordered finding facts. */
    public static function findingsDigest(array $findings):string{
        $ordered=array();
        foreach($findings as $finding)$ordered[]=array(
            'finding_code'=>(string)$finding['finding_code'],'severity'=>(string)$finding['severity'],
            'lesson_id'=>$finding['lesson_id']??null,'expected_amount_minor'=>$finding['expected_amount_minor']??null,
            'observed_amount_minor'=>$finding['observed_amount_minor']??null,
            'expected_digest'=>$finding['expected_digest']??null,'observed_digest'=>$finding['observed_digest']??null,
        );
        return FinanceSupport::digest(array('findings'),array('findings'=>$ordered));
    }
}
