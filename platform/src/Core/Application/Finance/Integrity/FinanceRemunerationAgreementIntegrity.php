<?php
namespace Delnavazan\Platform\Core\Application\Finance\Integrity;

use Delnavazan\Platform\Core\Application\Finance\FinanceRule;

/**
 * Pure proof for an effective-dated Student+Teacher (+Course) remuneration agreement.
 *
 * A non-Student scope is never admissible: every row names a real Student and Teacher and only the
 * exact Student+Teacher or Student+Teacher+Course scope is legal. Base-rate and golden-hour
 * treatment are optional; history intervals are half-open and may not overlap.
 */
final class FinanceRemunerationAgreementIntegrity {
    /** Prove one stored row. Throws the exact refusal code of the defect. */
    public static function validate(object $agreement):void{
        $studentId=(int)($agreement->student_id??0);
        $teacherId=(int)($agreement->teacher_id??0);
        if($studentId<1||$teacherId<1)throw new \RuntimeException('finance_parent_not_live');
        $scope=(string)($agreement->scope_kind??'');
        $courseId=(int)($agreement->course_scope_id??0);
        if(!FinanceRule::remunerationScopeValid($scope,$courseId))throw new \RuntimeException('rate_scope_violation');
        $status=(string)($agreement->status??'');
        if(!FinanceRule::member($status,FinanceRule::REMUNERATION_AGREEMENT_STATES))throw new \RuntimeException('teacher_rate_state_not_resolvable');
        $slot=$agreement->active_slot===null?null:(int)$agreement->active_slot;
        if($slot!==null&&$slot!==1)throw new \RuntimeException('teacher_rate_state_not_resolvable');
        if($slot===1&&$status!=='active')throw new \RuntimeException('teacher_rate_state_not_resolvable');
        if($status==='withdrawn'&&$slot===1)throw new \RuntimeException('teacher_rate_state_not_resolvable');
        if($status==='withdrawn'&&$agreement->effective_until===null)throw new \RuntimeException('teacher_rate_state_not_resolvable');
        if((int)($agreement->agreement_version??0)<1)throw new \RuntimeException('teacher_rate_state_not_resolvable');
        if(!FinanceRule::utc((string)($agreement->effective_from??'')))throw new \RuntimeException('teacher_rate_state_not_resolvable');
        if($agreement->effective_until!==null){
            if(!FinanceRule::utc((string)$agreement->effective_until))throw new \RuntimeException('teacher_rate_state_not_resolvable');
            $end=(string)$agreement->effective_until;$start=(string)$agreement->effective_from;
            if($status==='withdrawn'){if($end<$start)throw new \RuntimeException('teacher_rate_timeline_overlap');}
            elseif($end<=$start)throw new \RuntimeException('teacher_rate_timeline_overlap');
        }
        $amount=$agreement->base_rate_amount_minor??null;
        $currency=$agreement->base_rate_currency??null;
        if(($amount===null)!==($currency===null))throw new \RuntimeException('finance_amount_not_exact');
        if($amount!==null){
            $amountOk=is_int($amount)||(is_string($amount)&&preg_match('/^\d{1,15}$/D',trim($amount))===1);
            if(!$amountOk||(int)$amount<1)throw new \RuntimeException('finance_amount_not_exact');
            if(preg_match('/^[A-Z]{3}$/D',(string)$currency)!==1)throw new \RuntimeException('finance_amount_not_exact');
        }
        $treatment=(string)($agreement->golden_hour_treatment??'');
        if(!FinanceRule::member($treatment,FinanceRule::GOLDEN_HOUR_TREATMENTS))throw new \RuntimeException('finance_vocabulary_member_not_allowed');
        $points=$agreement->golden_hour_basis_points??null;
        if($treatment==='override'){
            $pointsOk=is_int($points)||(is_string($points)&&preg_match('/^\d{1,5}$/D',trim($points))===1);
            if($points===null||!$pointsOk||(int)$points<0||(int)$points>10000)throw new \RuntimeException('finance_vocabulary_member_not_allowed');
        }elseif($points!==null){
            throw new \RuntimeException('finance_vocabulary_member_not_allowed');
        }
    }
    /** Prove one Student+Teacher scope timeline: half-open intervals never overlap and one live slot exists at most. */
    public static function timeline(array $agreements):void{
        $byScope=array();
        foreach($agreements as $agreement){
            self::validate($agreement);
            $scope=(int)$agreement->student_id.'|'.(int)$agreement->teacher_id.'|'.(string)$agreement->scope_kind.'|'.(int)$agreement->course_scope_id;
            $byScope[$scope][]=$agreement;
        }
        foreach($byScope as $rows){
            usort($rows,static fn($a,$b)=>strcmp((string)$a->effective_from,(string)$b->effective_from));
            $previous=null;$live=0;
            foreach($rows as $row){
                if((int)($row->active_slot??0)===1)$live++;
                $start=(string)$row->effective_from;
                $end=$row->effective_until===null?null:(string)$row->effective_until;
                if($end!==null&&$end===$start)continue; // withdrawn empty interval covers nothing.
                if($previous!==null){
                    $previousEnd=$previous->effective_until===null?null:(string)$previous->effective_until;
                    if($previousEnd===null||$previousEnd>$start)throw new \RuntimeException('teacher_rate_timeline_overlap');
                }
                $previous=$row;
            }
            if($live>1)throw new \RuntimeException('teacher_rate_state_not_resolvable');
        }
    }
    /** Half-open containment: effective_from <= instant < COALESCE(effective_until, open end). A withdrawn row covers no instant at or after its recorded withdrawal instant. */
    public static function covers(object $agreement,string $instantUtc,?string $withdrawnAt=null):bool{
        if((string)($agreement->status??'')==='withdrawn'&&$withdrawnAt!==null&&$instantUtc>=$withdrawnAt)return false;
        if((string)$agreement->effective_from>$instantUtc)return false;
        $end=$agreement->effective_until===null?'9999-12-31 23:59:59':(string)$agreement->effective_until;
        return $end>$instantUtc;
    }
}
