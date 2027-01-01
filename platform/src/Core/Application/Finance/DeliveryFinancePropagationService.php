<?php
namespace Delnavazan\Platform\Core\Application\Finance;


/**
 * Observable Finance propagation for committed canonical attendance/delivery corrections.
 *
 * A delivery correction is authoritative once its canonical transaction commits. Its Finance
 * payability consequence is derived afterwards; a Finance refusal must never roll that fact back,
 * but it also must never disappear into a log line. Statement blockers already persist their own
 * Finance exception through the refusing command; every other failure records one blocking
 * `delivery_correction_propagation_failed` exception scoped to the exact Lesson so an operator can
 * see it and retry the derivation after repairing the underlying Finance condition.
 */
final class DeliveryFinancePropagationService {
    public const FAILURE_REASON='delivery_correction_propagation_failed';
    public const STATEMENT_BLOCKERS=array('statement_supersession_required','statement_reversal_required');

    public function __construct(
        private ?LessonPayabilityService $payability=null,
        private ?FinanceFacts $facts=null,
        private ?\Delnavazan\Platform\Core\Infrastructure\Repository\FinanceReconciliationRepository $reconciliation=null
    ){
        $this->payability??=new LessonPayabilityService();
        $this->facts??=new FinanceFacts();
        $this->reconciliation??=new \Delnavazan\Platform\Core\Infrastructure\Repository\FinanceReconciliationRepository();
    }

    /**
     * Re-derive payability after a committed delivery outcome change and record any failure durably.
     * The original exception is rethrown so the caller can emit its existing controlled hook.
     */
    public function propagate(int $lessonId,int $outcomeId,bool $fromCommittedDeliveryAuthority=true):?array{
        try{
            return $this->payability->rederiveAfterDeliveryChange($lessonId,$outcomeId,$fromCommittedDeliveryAuthority);
        }catch(\Throwable $error){
            $this->recordFailure($lessonId,$outcomeId,$error);
            throw $error;
        }
    }

    /**
     * Record a durable operator-visible exception for a propagation failure not already recorded by
     * the refusing Finance command. Returns the exception id, or null when an existing durable
     * refusal already represents this failure.
     */
    public function recordFailure(int $lessonId,int $outcomeId,\Throwable $error):?int{
        if($lessonId<1)return null;
        $code=trim((string)$error->getMessage());
        if($error instanceof FinanceRefusalException&&FinanceRule::exceptionReason($code)){
            // Command-boundary refusals persist their own exception row; prove that row exists
            // before skipping so a pre-command refusal (for example finance_parent_not_live) can
            // never disappear into a log line.
            try{
                if($this->reconciliation->openExceptionForLesson($code,$lessonId)!==null)return null;
            }catch(\Throwable){
                // Fall through to durable fallback recording; a failed lookup never proves persistence.
            }
        }
        $safe=preg_match('/^[a-z0-9_]{3,64}$/D',$code)===1?$code:'propagation_error';
        try{
            $lesson=$this->facts->lesson($lessonId);
            $scope=array('lesson_id'=>$lessonId);
            if($lesson&&(int)$lesson->teacher_id>0)$scope['teacher_id']=(int)$lesson->teacher_id;
            $actor=function_exists('get_current_user_id')?max(0,(int)get_current_user_id()):0;
            $now=FinanceSupport::now();
            $id=FinanceSupport::exception(self::FAILURE_REASON,'Finance payability re-derivation failed after a committed attendance/delivery correction',$scope,$actor,$now,$safe);
            $digest=hash('sha256','delivery-finance-propagation|'.$lessonId.'|'.$outcomeId.'|'.$safe);
            FinanceSupport::audit('finance_exceptions',$id,'record_exception',$actor,$digest,self::FAILURE_REASON,$now,$safe);
            return $id;
        }catch(\Throwable $recordError){
            error_log('[Delnavazan finance] failed to record delivery propagation failure for lesson '.$lessonId.': '.get_class($recordError));
            if(function_exists('do_action'))do_action('dzn_canonical_delivery_propagation_failure_record_failed',$lessonId,$outcomeId,$safe);
            return null;
        }
    }

    /**
     * Prove the effective payability now names the current effective canonical delivery outcome.
     * Used before an operator may resolve a recorded generic propagation exception.
     */
    public function assertRecovered(int $lessonId):void{
        if($lessonId<1)throw new FinanceRefusalException(self::FAILURE_REASON,'Finance propagation has not converged on a canonical delivery outcome',array('lesson_id'=>$lessonId));
        $context=$this->facts->context($lessonId);
        $outcome=$context['outcome']??null;
        $outcomeId=$outcome?(int)$outcome->id:0;
        if($outcomeId<1||$this->payability->effectiveDeliveryOutcomeId($lessonId)!==$outcomeId)throw new FinanceRefusalException(self::FAILURE_REASON,'Finance payability has not converged on the current canonical delivery outcome. Retry propagation or repair the Finance blocker before resolving this exception.',array('lesson_id'=>$lessonId));
    }

    /**
     * Prove a statement-blocker exception is repaired: its statement guard no longer refuses the
     * Lesson and the effective payability names the current canonical delivery outcome.
     */
    public function assertStatementBlockerRepaired(int $lessonId,string $reasonCode):void{
        if(!in_array($reasonCode,self::STATEMENT_BLOCKERS,true))throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A statement-blocker reason is required',array('lesson_id'=>$lessonId));
        $guard=$this->payability->statementGuardState($lessonId);
        if($guard!==null)throw new FinanceRefusalException($reasonCode,'The recorded statement blocker still prevents the corrected payability from being derived',array('lesson_id'=>$lessonId));
        $context=$this->facts->context($lessonId);
        $outcome=$context['outcome']??null;
        if($outcome){
            if($this->payability->effectiveDeliveryOutcomeId($lessonId)!==(int)$outcome->id)throw new FinanceRefusalException(self::FAILURE_REASON,'Finance payability has not converged on the current canonical delivery outcome. Retry propagation or repair the Finance blocker before resolving this exception.',array('lesson_id'=>$lessonId));
            return;
        }
        // Ordinary canonical and legacy introductory Lessons legitimately have no delivery
        // outcome row (O-D2). Once the statement guard is clear, prove a valid effective
        // payability evaluation still exists rather than requiring an outcome that cannot exist.
        if($this->payability->effective($lessonId)===null)throw new FinanceRefusalException(self::FAILURE_REASON,'No effective Finance payability evaluation exists for this outcome-less Lesson. Re-derive payability before resolving this exception.',array('lesson_id'=>$lessonId));
    }

    /** Read-only predicate used by the reconciliation surface to show Resolve only after repair. */
    public function statementBlockerRepaired(int $lessonId,string $reasonCode):bool{
        if($lessonId<1||!in_array($reasonCode,self::STATEMENT_BLOCKERS,true))return false;
        try{
            $this->assertStatementBlockerRepaired($lessonId,$reasonCode);
            return true;
        }catch(\Throwable){
            return false;
        }
    }

    /**
     * Operator recovery for a recorded generic propagation failure: re-derive from the current
     * effective canonical delivery outcome and prove the effective payability now names it.
     *
     * @return array{lesson_id:int,outcome_id:int,state:string,evaluation:?array}
     */
    public function retry(int $lessonId):array{
        FinanceSupport::requireCapability('dzn_manage_finance_statements');
        if($lessonId<1)throw new \InvalidArgumentException('finance_propagation_lesson_required');
        $context=$this->facts->context($lessonId);
        $outcome=$context['outcome']??null;
        $outcomeId=$outcome?(int)$outcome->id:0;
        if($outcomeId<1)throw new \InvalidArgumentException('finance_propagation_outcome_missing');
        $result=$this->payability->rederiveAfterDeliveryChange($lessonId,$outcomeId,true);
        $effective=$this->payability->effectiveDeliveryOutcomeId($lessonId);
        if($effective!==$outcomeId)throw new \RuntimeException('finance_propagation_not_converged');
        return array('lesson_id'=>$lessonId,'outcome_id'=>$outcomeId,'state'=>'propagated','evaluation'=>$result);
    }
}
