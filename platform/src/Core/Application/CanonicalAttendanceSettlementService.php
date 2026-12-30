<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalAttendanceRepository,CanonicalLessonAuthorityRepository,CanonicalLessonScheduleRepository};

/**
 * Staged convergence of a Phase-P assessment into existing canonical authority.
 *
 * Phase P never writes Phase-O, lifecycle, obligation or replacement storage directly: it delegates
 * to the established application services (`CanonicalLessonDeliveryService` for canonical delivered
 * truth, `CanonicalLessonAuthorityService` for completion). Those services each own their own
 * transaction, so this class deliberately does NOT attempt a nested transaction. Instead it uses
 * durable staged convergence:
 *
 *   1. this service hydrates the DURABLE case by ID and re-validates the complete intake aggregate,
 *      the exact schedule version and the prospective cutover-policy binding before touching
 *      canonical authority; a caller can never supply a case object for canonical consequences;
 *   2. it records canonical delivered truth through Phase O using a deterministic idempotency key
 *      derived from the case UID;
 *   3. it then completes the Lesson through Lesson authority using a second deterministic key;
 *   4. it re-reads both canonical facts and only then reports success, so a partial failure can never
 *      be acknowledged as settlement and a retry converges on the exact intended result without
 *      duplicating authority.
 */
final class CanonicalAttendanceSettlementService {
    private const REASON_AUTOMATIC='attendance_automatic_provider_settlement';
    private const REASON_ADJUDICATED='attendance_adjudicated_settlement';
    public function __construct(
        private ?CanonicalLessonAuthorityRepository $lessons=null,
        private ?CanonicalLessonScheduleRepository $schedules=null,
        private ?CanonicalAttendanceRepository $repository=null,
        private ?CanonicalLessonDeliveryService $delivery=null,
        private ?CanonicalLessonAuthorityService $authority=null,
        private ?CanonicalAttendanceLegacyScopeVerifier $legacyScopes=null
    ){
        $this->lessons??=new CanonicalLessonAuthorityRepository();
        $this->schedules??=new CanonicalLessonScheduleRepository();
        $this->repository??=new CanonicalAttendanceRepository();
        $this->delivery??=new CanonicalLessonDeliveryService();
        $this->authority??=new CanonicalLessonAuthorityService();
    }

    private function legacyScopeVerifier(): CanonicalAttendanceLegacyScopeVerifier{
        return $this->legacyScopes??=new CanonicalAttendanceLegacyScopeVerifier();
    }

    /**
     * Settle ordinary delivery for one occurrence: canonical `delivered` truth plus Lesson completion.
     *
     * @return array{lesson_id:int,outcome_id:int,lesson_state:string,converged:bool}
     */
    public function settleDelivered(int $caseId,bool $adjudicated=false):array{
        // P-2: only a durable, fully validated Phase-P case may reach canonical authority, and only
        // when a durable settlement intent is already recorded for it.
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        $state=(string)$case->state;
        if(!in_array($state,array('settlement_pending','settled'),true))throw new \InvalidArgumentException('attendance_settlement_not_pending');
        if(!CanonicalAttendanceValidator::validForCase($caseId,$this->repository,$this->lessons,$this->schedules))throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
        $versions=$this->schedules->versionsForLesson((int)$case->lesson_id,true);
        $latest=$versions?$versions[count($versions)-1]:null;
        if(!$latest||(int)$latest->id!==(int)$case->schedule_version_id)throw new \InvalidArgumentException('schedule_version_conflict');
        $lessonId=(int)$case->lesson_id;
        $uid=(string)$case->uid;
        $latestDecision=$this->repository->latestDecision($caseId);
        $adminIntent=$this->isAdministrativeSettlementIntent($latestDecision);
        $pinnedAdminOutcomeId=$adminIntent?$this->administrativeSettlementIntentOutcome($latestDecision):0;
        do_action('dzn_phase_2a2p_before_settlement_state_recheck',$caseId,$state);
        if($state==='settlement_pending'&&$adjudicated&&!$adminIntent){
            // The case and latest decision are separate reads; a concurrent settlement or
            // adjudication may have committed between them. Re-read both together before refusing
            // so an exact concurrent convergence is never misreported as not-pending.
            $fresh=$this->repository->caseById($caseId);
            $freshLatest=$this->repository->latestDecision($caseId);
            $freshAdminIntent=$this->isAdministrativeSettlementIntent($freshLatest);
            if($fresh&&((string)$fresh->state==='settled'||$freshAdminIntent)){
                $case=$fresh;$state=(string)$fresh->state;$latestDecision=$freshLatest;$adminIntent=$freshAdminIntent;
                $pinnedAdminOutcomeId=$adminIntent?$this->administrativeSettlementIntentOutcome($latestDecision):0;
            }else{
                throw new \InvalidArgumentException('attendance_settlement_not_pending');
            }
        }
        if($state==='settlement_pending'&&$latestDecision!==null&&(string)($latestDecision->decision_kind??'')==='settlement_completed'){
            $freshCase=$this->repository->caseById($caseId);
            if($freshCase&&(string)$freshCase->state==='settled'){$case=$freshCase;$state='settled';}
        }
        $settledConvergence=false;
        $settledOutcomeId=0;
        if($state==='settled'){
            // An already-settled case is convergence-only and bound to the exact delivered outcome
            // recorded by the winning settlement decision. A later superseding review/delivered
            // outcome must never be overwritten or corrected back by a stale settlement attempt.
            $settledOutcomeId=$this->settledOutcomeId($caseId);
            if($settledOutcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
            if($adminIntent&&($pinnedAdminOutcomeId<1||$pinnedAdminOutcomeId!==$settledOutcomeId))throw new \InvalidArgumentException('attendance_settlement_review_required');
            if($adminIntent)$settledOutcomeId=$pinnedAdminOutcomeId;
            $settledConvergence=true;
        }elseif($state==='settlement_pending'&&$adminIntent){
            // Administrative intent is durable and outcome-pinned before delegation. A pending
            // intent without an exact pinned outcome is unprovable and refused; a pinned intent is
            // convergence-only and may never correct or adopt whatever delivery truth is current.
            if($pinnedAdminOutcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
            $settledOutcomeId=$pinnedAdminOutcomeId;
            $settledConvergence=true;
        }
        $observedDeliveredOutcomeId=null;
        if(!$settledConvergence&&$state==='settlement_pending'&&!$adjudicated&&!$adminIntent){
            $gate=$this->automaticSettlementGate($case);
            if(empty($gate['allowed']))throw new \InvalidArgumentException('attendance_settlement_review_required');
            if(!empty($gate['delivered_outcome_id']))$observedDeliveredOutcomeId=(int)$gate['delivered_outcome_id'];
        }
        $adjudicated=$adjudicated||$adminIntent;
        $reason=$adjudicated?self::REASON_ADJUDICATED:self::REASON_AUTOMATIC;
        $evidenceReference='attendance-case-'.$uid;
        $guard=new CanonicalLessonDeliveryGuard();
        $lesson=$this->lessons->lesson($lessonId);
        if(!$lesson)throw new \InvalidArgumentException('canonical_lesson_required');
        if((string)$lesson->lifecycle_state==='cancelled')throw new \InvalidArgumentException('lesson_cancelled');
        do_action('dzn_phase_2a2p_before_settlement_convergence',$caseId,$lessonId);

        // 1. Canonical delivered truth (Phase O authority). Completion-only recovery never
        // publishes or corrects delivery: it only converges the exact already-recorded delivered
        // outcome, revalidated under the delivery authority's lock. Pin the exact delivered outcome
        // for the entire convergence so a concurrent replacement can never be substituted.
        if($settledConvergence){
            $deliveredOutcomeId=$this->delivery->assertEffectiveDeliveredOutcome($lessonId,$settledOutcomeId);
        }else{
            $deliveredOutcomeId=$observedDeliveredOutcomeId;
            if($deliveredOutcomeId!==null){
                // Revalidate under the delivery lock even when the Lesson was authorised at the first
                // read: a concurrent completion may have changed the effective outcome since then.
                $deliveredOutcomeId=$this->delivery->assertEffectiveDeliveredOutcome($lessonId,$deliveredOutcomeId);
            }else{
                $effective=$guard->effective($lessonId);
                if($effective===null){
                    $recorded=$this->delivery->record($lessonId,(string)$lesson->lifecycle_state==='completed'?'completed':'authorised',array(
                        'outcome_code'=>'delivered','reason_code'=>$reason,
                        'evidence_channel'=>'authenticated_platform','evidence_reference'=>$evidenceReference,
                        'evidence_at'=>gmdate('Y-m-d H:i:s'),
                    ),'attendance-settlement-outcome-'.$uid);
                    $deliveredOutcomeId=(int)($recorded['outcome_id']??0);
                }elseif((string)$effective->outcome_code!=='delivered'){
                    if((string)$effective->outcome_code!=='review_required')throw new \InvalidArgumentException('canonical_truth_conflict');
                    // A late report may have disputed an already completed occurrence. Resolve it to
                    // verified delivery append-only instead of dead-ending the review queue. The key binds
                    // the prior outcome so a later dispute/correction cycle cannot collide with an earlier
                    // correction command (which had the same case UID but a different prior outcome).
                    $corrected=$this->delivery->correct($lessonId,(int)$effective->id,array(
                        'outcome_code'=>'delivered','reason_code'=>$reason,
                        'evidence_channel'=>'authenticated_platform','evidence_reference'=>$evidenceReference,
                        'evidence_at'=>gmdate('Y-m-d H:i:s'),
                    ),'attendance-settlement-correct-'.$uid.'-'.$effective->id);
                    $deliveredOutcomeId=(int)($corrected['outcome_id']??0);
                }else{
                    $deliveredOutcomeId=(int)$effective->id;
                }
                if($deliveredOutcomeId<1)throw new \RuntimeException('attendance_settlement_incomplete');
                $deliveredOutcomeId=$this->delivery->assertEffectiveDeliveredOutcome($lessonId,$deliveredOutcomeId);
                do_action('dzn_phase_2a2p_after_delivery_truth',$caseId,$lessonId);
            }
        }

        // 2. Lesson completion (Lesson authority). Always complete against the exact pinned outcome.
        $lesson=$this->lessons->lesson($lessonId);
        $state=(string)($lesson->lifecycle_state??'');
        if($state!=='completed'){
            if($state!=='authorised')throw new \InvalidArgumentException('canonical_truth_conflict');
            $this->authority->completeDelivered($lessonId,'authorised',array(
                'evidence_channel'=>'authenticated_platform','evidence_reference'=>$evidenceReference,
                'evidence_at'=>gmdate('Y-m-d H:i:s'),
            ),'attendance-settlement-complete-'.$uid,$deliveredOutcomeId);
        }
        do_action('dzn_phase_2a2p_after_lesson_completion',$caseId,$lessonId);
        // Finance is a separate orchestration seam: the seam proves the accepted completion, captures
        // without a Finance capability, and records durable pending evidence. A missing rate, service
        // area or other Finance blocker never reverses delivered attendance.
        try { (new Finance\LessonFinanceOrchestrationService())->captureAfterCompletion($lessonId,'attendance_settlement'); }
        catch (\Throwable $error) { error_log('[Delnavazan finance] attendance settlement snapshot capture failed: '.$error->getMessage()); }

        // 3. Verify canonical truth before reporting success. The exact pinned outcome must still be
        // effective under the canonical delivery lock; a successor outcome is never acknowledged.
        $verifiedOutcomeId=$this->delivery->assertEffectiveDeliveredOutcome($lessonId,$deliveredOutcomeId);
        $lesson=$this->lessons->lesson($lessonId);
        if($verifiedOutcomeId!==$deliveredOutcomeId)throw new \RuntimeException('attendance_settlement_incomplete');
        if(!$lesson||(string)$lesson->lifecycle_state!=='completed')throw new \RuntimeException('attendance_settlement_incomplete');
        return array('lesson_id'=>$lessonId,'outcome_id'=>$verifiedOutcomeId,'lesson_state'=>'completed','converged'=>true);
    }

    /**
     * Adopt an existing canonical delivered outcome or produce the delivered outcome for a new
     * administrative settlement intent before that intent is pinned and delegated. This only
     * establishes/returns canonical delivery truth; lesson completion and attendance finalization
     * remain governed by settleDelivered() and adjudicate().
     */
    public function resolveAdministrativeDeliveredOutcome(int $caseId,int $intentDecisionId,string $keyBase):int{
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        if((string)$case->state!=='settlement_pending')throw new \InvalidArgumentException('attendance_settlement_not_pending');
        $latest=$this->repository->latestDecision($caseId);
        if(!$latest||(int)$latest->id!==$intentDecisionId||(string)($latest->decision_kind??'')!=='admin_adjudication'
            ||(string)($latest->state_after??'')!=='settlement_pending'
            ||(string)($latest->decision_basis??'')!=='administrative_settle_delivered'){
            throw new \InvalidArgumentException('attendance_settlement_not_pending');
        }
        if(!CanonicalAttendanceValidator::validForCase($caseId,$this->repository,$this->lessons,$this->schedules))throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
        $lessonId=(int)$case->lesson_id;
        $lesson=$this->lessons->lesson($lessonId);
        if(!$lesson)throw new \InvalidArgumentException('canonical_lesson_required');
        if((string)($lesson->lifecycle_state??'')==='cancelled')throw new \InvalidArgumentException('lesson_cancelled');
        $lessonState=(string)($lesson->lifecycle_state??'');
        if(!in_array($lessonState,array('authorised','completed'),true))throw new \InvalidArgumentException('canonical_truth_conflict');
        $input=array(
            'outcome_code'=>'delivered','reason_code'=>self::REASON_ADJUDICATED,
            'evidence_channel'=>'authenticated_platform','evidence_reference'=>'attendance-case-'.$case->uid,
            'evidence_at'=>gmdate('Y-m-d H:i:s'),
        );
        $guard=new CanonicalLessonDeliveryGuard();
        for($attempt=0;$attempt<2;$attempt++){
            $effective=$guard->effective($lessonId);
            if($effective!==null&&(string)$effective->outcome_code==='delivered')return (int)$effective->id;
            if($effective!==null&&$guard->completionBlocker($lessonId)!=='lesson_delivery_review_required')throw new \InvalidArgumentException('canonical_truth_conflict');
            $key=trim($keyBase).'-e'.($effective===null?0:(int)$effective->id);
            try{
                if($effective===null){
                    $recorded=$this->delivery->record($lessonId,$lessonState,$input,$key);
                    $outcomeId=(int)($recorded['outcome_id']??0);
                }else{
                    $corrected=$this->delivery->correct($lessonId,(int)$effective->id,$input,$key);
                    $outcomeId=(int)($corrected['outcome_id']??0);
                }
                if($outcomeId<1)throw new \RuntimeException('attendance_settlement_incomplete');
                return $outcomeId;
            }catch(\InvalidArgumentException $error){
                if($attempt===0&&in_array($error->getMessage(),array('delivery_outcome_exists','stale_delivery_outcome'),true))continue;
                throw $error;
            }
        }
        throw new \InvalidArgumentException('attendance_settlement_review_required');
    }

    /** Exact delivered outcome recorded by the latest settled attendance decision, or 0 when absent. */
    private function settledOutcomeId(int $caseId):int{
        $outcomeId=0;
        foreach($this->repository->decisionsForCase($caseId) as$decision){
            if(!in_array((string)($decision->decision_kind??''),array('settlement_completed','admin_adjudication'),true))continue;
            if((string)($decision->state_after??'')!=='settled')continue;
            $linked=$decision->result_outcome_id===null?null:(int)$decision->result_outcome_id;
            if($linked!==null&&$linked>0)$outcomeId=$linked;
        }
        return $outcomeId;
    }

    /** Exact delivered outcome pinned by an administrative settlement intent, or 0 when unpinned. */
    private function administrativeSettlementIntentOutcome(?object $decision):int{
        if(!$this->isAdministrativeSettlementIntent($decision))return 0;
        $linked=$decision->result_outcome_id===null?0:(int)$decision->result_outcome_id;
        return $linked>0?$linked:0;
    }

    /** An administrator adjudication pending settlement is only settled with its explicit authority. */
    private function isAdministrativeSettlementIntent(?object $decision):bool{
        return $decision!==null
            &&in_array((string)($decision->decision_kind??''),array('admin_adjudication','settlement_requested'),true)
            &&(string)($decision->state_after??'')==='settlement_pending'
            &&(string)($decision->decision_basis??'')==='administrative_settle_delivered';
    }

    /**
     * Gate automatic recovery on current scoped evidence. Already-recorded delivered truth may
     * converge completion only for that exact outcome id; every new delivery requires scoped
     * eligibility.
     *
     * @return array{allowed:bool,delivered_outcome_id:?int}
     */
    private function automaticSettlementGate(object $case):array{
        $lessonId=(int)$case->lesson_id;
        $effective=(new CanonicalLessonDeliveryGuard())->effective($lessonId);
        if($effective!==null&&(string)$effective->outcome_code==='delivered')return array('allowed'=>true,'delivered_outcome_id'=>(int)$effective->id);
        if($this->termClosed((int)$case->term_id))return array('allowed'=>false,'delivered_outcome_id'=>null);
        $evidence=$this->repository->evidenceForCase((int)$case->id);
        $corroboratedLegacyScopes=$this->legacyScopeVerifier()->corroboratedScopes($case,$evidence);
        $eligibility=CanonicalAttendanceRule::automaticEligibility($case,$evidence,$corroboratedLegacyScopes);
        return array('allowed'=>!empty($eligibility['eligible'])&&empty($eligibility['anomalies']),'delivered_outcome_id'=>null);
    }

    private function termClosed(int $termId):bool{
        global $wpdb;
        $p=$wpdb->prefix.'dzn_';
        $state=(string)$wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}terms WHERE id=%d",$termId));
        return !in_array($state,array('current'),true);
    }
}
