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
    public function settleDelivered(int $caseId,bool $adjudicated=false,?int $expectedPinDecisionId=null,?int $expectedAutomaticDecisionId=null):array{
        // P-2: only a durable, fully validated Phase-P case may reach canonical authority, and only
        // when a durable settlement intent is already recorded for it.
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        if($expectedPinDecisionId!==null&&$expectedAutomaticDecisionId!==null)throw new \InvalidArgumentException('attendance_settlement_review_required');
        $attemptedPin=null;
        if($expectedPinDecisionId!==null){
            if($expectedPinDecisionId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
            $pinRow=$this->repository->decision($expectedPinDecisionId);
            if(!$pinRow||(int)$pinRow->case_id!==$caseId
                ||(string)$pinRow->decision_kind!=='settlement_requested'
                ||(string)$pinRow->state_after!=='settlement_pending'
                ||(string)($pinRow->decision_basis??'')!=='administrative_settle_delivered'
                ||(int)($pinRow->result_outcome_id??0)<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
            $attemptedPin=$pinRow;
        }
        if($expectedAutomaticDecisionId!==null&&$expectedAutomaticDecisionId<0)throw new \InvalidArgumentException('attendance_settlement_review_required');
        $state=(string)$case->state;
        $enteredSettled=$state==='settled';
        if(!in_array($state,array('settlement_pending','settled'),true))throw new \InvalidArgumentException('attendance_settlement_not_pending');
        // DZN-BCP-001: an already-settled case may converge its recorded result, but a pending
        // settlement for a protected, non-exempt occurrence must never complete the Lesson,
        // create an attendance outcome or trigger Finance during the suspension.
        if($state==='settlement_pending'&&EmergencySuspensionService::occurrenceSuspended((int)($case->teacher_id??0),(string)($case->occurrence_start_utc??''),(string)($case->occurrence_end_utc??'')))throw new \InvalidArgumentException('lesson_suspended_under_bcp_001');
        if(!CanonicalAttendanceValidator::validForCase($caseId,$this->repository,$this->lessons,$this->schedules))throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
        $versions=$this->schedules->versionsForLesson((int)$case->lesson_id,true);
        $latest=$versions?$versions[count($versions)-1]:null;
        if(!$latest||(int)$latest->id!==(int)$case->schedule_version_id)throw new \InvalidArgumentException('schedule_version_conflict');
        $lessonId=(int)$case->lesson_id;
        $uid=(string)$case->uid;
        $latestDecision=$this->repository->latestDecision($caseId);
        $adminIntent=$attemptedPin!==null?true:$this->isAdministrativeSettlementIntent($latestDecision);
        if($expectedAutomaticDecisionId!==null&&$adminIntent){
            // An automatic attempt is bound to its own assessment authority and must never adopt
            // or converge a newer administrative intent/pin.
            throw new \InvalidArgumentException('attendance_settlement_review_required');
        }
        $pinnedAdminOutcomeId=$attemptedPin!==null?(int)$attemptedPin->result_outcome_id:($adminIntent?$this->administrativeSettlementIntentOutcome($latestDecision):0);
        $adminPinDecisionId=$attemptedPin!==null?(int)$attemptedPin->id:(($adminIntent&&$pinnedAdminOutcomeId>0&&(string)($latestDecision->decision_kind??'')==='settlement_requested')?(int)$latestDecision->id:0);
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
                $adminPinDecisionId=($adminIntent&&$pinnedAdminOutcomeId>0&&(string)($latestDecision->decision_kind??'')==='settlement_requested')?(int)$latestDecision->id:0;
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
            if($attemptedPin!==null){
                $settledOutcomeId=$pinnedAdminOutcomeId;
                if(!$this->isExactSettledConvergence($caseId,$settledOutcomeId,$adminPinDecisionId,false)){
                    throw new \InvalidArgumentException('attendance_settlement_review_required');
                }
                $settledConvergence=true;
            }elseif($expectedAutomaticDecisionId!==null){
                // Automatic convergence is convergence-only and bound to the exact attempted
                // automatic assessment plus its immediate recorded settlement_completed winner.
                $settledOutcomeId=$this->exactAutomaticSettlementOutcome($caseId,(int)$expectedAutomaticDecisionId,false);
                if($settledOutcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
                $settledConvergence=true;
            }else{
                $settledOutcomeId=$this->settledOutcomeId($caseId);
                if($settledOutcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
                if($adminIntent&&($pinnedAdminOutcomeId<1||$pinnedAdminOutcomeId!==$settledOutcomeId))throw new \InvalidArgumentException('attendance_settlement_review_required');
                if($adminIntent)$settledOutcomeId=$pinnedAdminOutcomeId;
                $settledConvergence=true;
            }
        }elseif($state==='settlement_pending'&&$adminIntent){
            // Administrative intent is durable and outcome-pinned before delegation. A pending
            // intent without an exact pinned outcome is unprovable and refused; a pinned intent is
            // convergence-only and may never correct or adopt whatever delivery truth is current.
            if($adminPinDecisionId>0&&((!$latestDecision)||(int)$latestDecision->id!==$adminPinDecisionId)){
                throw new \InvalidArgumentException('attendance_settlement_review_required');
            }
            if($pinnedAdminOutcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
            $settledOutcomeId=$pinnedAdminOutcomeId;
            $settledConvergence=true;
        }
        $observedDeliveredOutcomeId=null;
        $automaticDecisionId=0;
        $automaticPredecessorId=0;
        if(!$settledConvergence&&$state==='settlement_pending'&&!$adjudicated&&!$adminIntent){
            $automaticDecisionId=$expectedAutomaticDecisionId!==null?(int)$expectedAutomaticDecisionId:(int)($case->latest_decision_id??0);
            $gate=$this->automaticSettlementGate($case);
            if(empty($gate['allowed']))throw new \InvalidArgumentException('attendance_settlement_review_required');
            if(!empty($gate['delivered_outcome_id']))$observedDeliveredOutcomeId=(int)$gate['delivered_outcome_id'];
            $automaticPredecessorId=(int)($gate['predecessor_outcome_id']??0);
        }
        $adjudicated=$adjudicated||$adminIntent;
        $reason=$adjudicated?self::REASON_ADJUDICATED:self::REASON_AUTOMATIC;
        $evidenceReference='attendance-case-'.$uid;
        $guard=new CanonicalLessonDeliveryGuard();
        $lesson=$this->lessons->lesson($lessonId);
        if(!$lesson)throw new \InvalidArgumentException('canonical_lesson_required');
        if((string)$lesson->lifecycle_state==='cancelled')throw new \InvalidArgumentException('lesson_cancelled');
        $lessonWasCompleted=(string)$lesson->lifecycle_state==='completed';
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
                // Automatic settlement carries its assessment identity and exact delivery predecessor
                // into the canonical delivery transaction. It never rereads a newer administrative
                // review/delivery outcome and corrects or records against it.
                // Include the exact attempted automatic assessment decision in the deterministic
                // delivery key so a concurrent worker can prove whether the effective outcome was
                // produced for this exact assessment before converging or refusing.
                $deliveryKey=$automaticPredecessorId>0
                    ?'attendance-settlement-correct-'.$uid.'-'.$automaticPredecessorId.'-d'.$automaticDecisionId
                    :'attendance-settlement-outcome-'.$uid.'-d'.$automaticDecisionId;
                try{
                    $resolved=$this->delivery->resolveDeliveredOutcomeForIntent(
                        $lessonId,
                        $automaticPredecessorId,
                        array(
                            'reason_code'=>$reason,
                            'evidence_channel'=>'authenticated_platform',
                            'evidence_reference'=>$evidenceReference,
                            'evidence_at'=>gmdate('Y-m-d H:i:s'),
                        ),
                        $deliveryKey,
                        function(?object $effective,object $lesson) use($caseId,$automaticDecisionId):void{
                            $this->assertAutomaticAssessmentAuthoritative($caseId,$automaticDecisionId,true);
                        },
                        static function(int $outcomeId,?int $predecessorId,bool $created):void{},
                        function(?object $effective,object $lesson) use($caseId,$automaticDecisionId):void{
                            $this->assertAutomaticAssessmentPendingOrExactWinner($caseId,$automaticDecisionId,$effective,true);
                        }
                    );
                }catch(\InvalidArgumentException $error){
                    if($error->getMessage()==='stale_delivery_outcome'){
                        if($expectedAutomaticDecisionId!==null)throw new CanonicalAttendanceSettlementPredecessorConflictException('attendance_settlement_review_required');
                        throw new \InvalidArgumentException('attendance_settlement_review_required');
                    }
                    throw $error;
                }
                $deliveredOutcomeId=(int)($resolved['outcome_id']??0);
                if($deliveredOutcomeId<1)throw new \RuntimeException('attendance_settlement_incomplete');
                $deliveredOutcomeId=$this->delivery->assertEffectiveDeliveredOutcome($lessonId,$deliveredOutcomeId);
                do_action('dzn_phase_2a2p_after_delivery_truth',$caseId,$lessonId);
            }
        }

        // 2. Lesson completion (Lesson authority). Always complete against the exact pinned outcome,
        // and for an administrative pin revalidate that exact pending pin INSIDE the guarded
        // completion transaction before any lifecycle event/command is written.
        $completionGuard=null;
        if($adminPinDecisionId>0){
            $expectedPinnedOutcomeId=$deliveredOutcomeId;
            $completionGuard=function(int $guardLessonId,object $guardLesson,array $guardHistory) use($caseId,$adminPinDecisionId,$expectedPinnedOutcomeId):void{
                $this->assertAdministrativePinAuthoritative($caseId,$adminPinDecisionId,$expectedPinnedOutcomeId,true);
            };
        }elseif($automaticDecisionId>0){
            $completionGuard=function(int $guardLessonId,object $guardLesson,array $guardHistory) use($caseId,$automaticDecisionId):void{
                $this->assertAutomaticAssessmentAuthoritative($caseId,$automaticDecisionId,true);
            };
        }
        do_action('dzn_phase_2a2p_before_completion_check',$caseId,$deliveredOutcomeId);
        $lesson=$this->lessons->lesson($lessonId);
        $state=(string)($lesson->lifecycle_state??'');
        if($state!=='completed'){
            if($state!=='authorised')throw new \InvalidArgumentException('canonical_truth_conflict');
            do_action('dzn_phase_2a2p_before_lesson_completion',$caseId,$lessonId,$deliveredOutcomeId);
            $this->authority->completeDelivered($lessonId,'authorised',array(
                'evidence_channel'=>'authenticated_platform','evidence_reference'=>$evidenceReference,
                'evidence_at'=>$this->delivery->deliveredOutcomeEvidenceTime($lessonId,$deliveredOutcomeId),
            ),'attendance-settlement-complete-'.$uid,$deliveredOutcomeId,$completionGuard);
        }
        if($adminPinDecisionId>0){
            // A concurrent winner for the exact same pin may already have settled and acknowledged
            // this exact outcome; report convergence without re-running Finance. A displaced pin
            // or different outcome still refuses.
            if($this->isExactSettledConvergence($caseId,$deliveredOutcomeId,$adminPinDecisionId,false)){
                return $this->convergedSettlementResult($lessonId,$deliveredOutcomeId);
            }
            // Revalidate again before Finance orchestration so a displaced pin cannot trigger a
            // downstream capture from a no-longer-authoritative attendance intent.
            $this->assertAdministrativePinAuthoritative($caseId,$adminPinDecisionId,$deliveredOutcomeId,false);
        }elseif($automaticDecisionId>0){
            $exactAutomaticOutcome=$this->exactAutomaticSettlementOutcome($caseId,$automaticDecisionId,false);
            if($exactAutomaticOutcome>0){
                if($exactAutomaticOutcome!==$deliveredOutcomeId)throw new \InvalidArgumentException('attendance_settlement_review_required');
                return $this->convergedSettlementResult($lessonId,$deliveredOutcomeId);
            }
            $this->assertAutomaticAssessmentAuthoritative($caseId,$automaticDecisionId,false);
        }
        if($enteredSettled&&$lessonWasCompleted){
            return $this->convergedSettlementResult($lessonId,$deliveredOutcomeId);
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

    /** Report convergence on an exact outcome already settled by the concurrent winner. */
    private function convergedSettlementResult(int $lessonId,int $outcomeId):array{
        $verified=$this->delivery->assertEffectiveDeliveredOutcome($lessonId,$outcomeId);
        $lesson=$this->lessons->lesson($lessonId);
        if($verified!==$outcomeId||!$lesson||(string)$lesson->lifecycle_state!=='completed'){
            throw new \InvalidArgumentException('attendance_settlement_review_required');
        }
        return array('lesson_id'=>$lessonId,'outcome_id'=>$verified,'lesson_state'=>'completed','converged'=>true,'concurrent_winner'=>true);
    }

    /**
     * Validate a concurrent same-intent automatic winner: the locked case must still point at the
     * exact attempted automatic assessment (pending) or at its exact settled winner, and any
     * existing effective outcome must be that winner's recorded delivered outcome.
     */
    private function assertAutomaticAssessmentPendingOrExactWinner(int $caseId,int $decisionId,?object $effective,bool $lock=false):void{
        $case=$this->repository->caseById($caseId,$lock);
        if(!$case)throw new \InvalidArgumentException('attendance_settlement_review_required');
        $state=(string)$case->state;
        if($state==='settlement_pending'){
            $latest=$case->latest_decision_id===null?0:(int)$case->latest_decision_id;
            if($latest!==$decisionId)throw new \InvalidArgumentException('attendance_settlement_review_required');
            if($decisionId>0){
                $decision=$this->repository->decision($decisionId,$lock);
                if(!$decision||!in_array((string)($decision->decision_kind??''),array('assessment','anomaly_opened','late_evidence_review'),true)){
                    throw new \InvalidArgumentException('attendance_settlement_review_required');
                }
            }
            return;
        }
        if($state==='settled'&&$effective!==null&&(string)($effective->outcome_code??'')==='delivered'){
            $exact=$this->exactAutomaticSettlementOutcome($caseId,$decisionId,$lock);
            if($exact<1||$exact!==(int)$effective->id)throw new \InvalidArgumentException('attendance_settlement_review_required');
            return;
        }
        throw new \InvalidArgumentException('attendance_settlement_review_required');
    }

    /**
     * Exact delivered outcome recorded by the immediate settlement_completed winner for the
     * attempted automatic assessment, or 0 when that attempt is not the recorded winner.
     */
    private function exactAutomaticSettlementOutcome(int $caseId,int $automaticDecisionId,bool $lock=false):int{
        if($automaticDecisionId<1)return 0;
        $case=$this->repository->caseById($caseId,$lock);
        if(!$case||(string)$case->state!=='settled'||$case->latest_decision_id===null)return 0;
        $latest=$this->repository->decision((int)$case->latest_decision_id,$lock);
        if(!$latest||(int)$latest->case_id!==$caseId
            ||(string)($latest->decision_kind??'')!=='settlement_completed'
            ||(string)($latest->state_after??'')!=='settled'
            ||(string)($latest->decision_basis??'')!=='accepted')return 0;
        $outcomeId=(int)($latest->result_outcome_id??0);
        if($outcomeId<1)return 0;
        $attempt=$this->repository->decision($automaticDecisionId,$lock);
        if(!$attempt||(int)$attempt->case_id!==$caseId
            ||!in_array((string)($attempt->decision_kind??''),array('assessment','anomaly_opened','late_evidence_review'),true))return 0;
        if((int)$latest->decision_sequence!==(int)$attempt->decision_sequence+1)return 0;
        return $outcomeId;
    }

    /** True only when the case is settled with the exact outcome linked to the exact pin (when supplied). */
    private function isExactSettledConvergence(int $caseId,int $outcomeId,?int $pinDecisionId=null,bool $lock=false):bool{
        if($outcomeId<1)return false;
        $case=$this->repository->caseById($caseId,$lock);
        if(!$case||(string)$case->state!=='settled'||$case->latest_decision_id===null)return false;
        $latest=$this->repository->decision((int)$case->latest_decision_id,$lock);
        if(!$latest||(int)$latest->case_id!==$caseId||(string)$latest->state_after!=='settled')return false;
        if((int)($latest->result_outcome_id??0)!==$outcomeId)return false;
        $kind=(string)($latest->decision_kind??'');
        if($kind==='admin_adjudication'){
            if((string)($latest->decision_basis??'')!=='administrative_settle_delivered')return false;
        }elseif($kind!=='settlement_completed')return false;
        if($pinDecisionId!==null){
            $pin=$this->repository->decision($pinDecisionId,$lock);
            if(!$pin||(int)$pin->case_id!==$caseId
                ||(string)$pin->decision_kind!=='settlement_requested'
                ||(string)$pin->state_after!=='settlement_pending'
                ||(string)($pin->decision_basis??'')!=='administrative_settle_delivered'
                ||(int)($pin->result_outcome_id??0)!==$outcomeId
                ||(int)$latest->decision_sequence!==(int)$pin->decision_sequence+1)return false;
        }
        return true;
    }

    /** Prove the automatic assessment identity is still the authoritative pending attendance state. */
    private function assertAutomaticAssessmentAuthoritative(int $caseId,int $decisionId,bool $lock=false):void{
        $case=$this->repository->caseById($caseId,$lock);
        if(!$case||(string)$case->state!=='settlement_pending')throw new \InvalidArgumentException('attendance_settlement_review_required');
        $latest=$case->latest_decision_id===null?0:(int)$case->latest_decision_id;
        if($latest!==$decisionId)throw new \InvalidArgumentException('attendance_settlement_review_required');
        if($decisionId>0){
            $decision=$this->repository->decision($decisionId,$lock);
            if(!$decision||!in_array((string)$decision->decision_kind,array('assessment','anomaly_opened','late_evidence_review'),true)){
                throw new \InvalidArgumentException('attendance_settlement_review_required');
            }
        }
    }

    /** Prove the exact administrative settlement pin is still the authoritative pending attendance state. */
    private function assertAdministrativePinAuthoritative(int $caseId,int $pinDecisionId,int $pinnedOutcomeId,bool $lock=false):void{
        $case=$this->repository->caseById($caseId,$lock);
        if(!$case||(string)$case->state!=='settlement_pending'||(int)$case->latest_decision_id!==$pinDecisionId){
            throw new \InvalidArgumentException('attendance_settlement_not_pending');
        }
        $pin=$this->repository->decision($pinDecisionId,$lock);
        if(!$pin||(int)$pin->case_id!==$caseId
            ||(string)$pin->decision_kind!=='settlement_requested'
            ||(string)$pin->state_after!=='settlement_pending'
            ||(string)($pin->decision_basis??'')!=='administrative_settle_delivered'
            ||(int)($pin->result_outcome_id??0)!==$pinnedOutcomeId){
            throw new \InvalidArgumentException('attendance_settlement_review_required');
        }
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

    /**
     * Exact delivered outcome pinned by an administrative settlement intent, or 0 when unpinned.
     * Only the durable `settlement_requested` pin carries an authoritative pinned outcome; the
     * earlier `admin_adjudication` intent carries its expected predecessor for resolution only and
     * must never be treated as a settled outcome pin.
     */
    private function administrativeSettlementIntentOutcome(?object $decision):int{
        if(!$this->isAdministrativeSettlementIntent($decision))return 0;
        if((string)($decision->decision_kind??'')!=='settlement_requested')return 0;
        $linked=$decision->result_outcome_id===null?0:(int)$decision->result_outcome_id;
        return $linked>0?$linked:0;
    }

    /** An administrator adjudication pending settlement is only settled with its explicit authority. */
    private function isAdministrativeSettlementIntent(?object $decision):bool{
        return $decision!==null
            &&in_array((string)($decision->decision_kind??''),array('admin_adjudication','settlement_requested'),true)
            &&(string)($decision->state_after??'')==='settlement_pending'
            &&in_array((string)($decision->decision_basis??''),array('administrative_settle_delivered','administrative_review_required','administrative_teacher_non_delivery'),true);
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
        $predecessorId=$effective?(int)$effective->id:0;
        if($effective!==null&&(string)$effective->outcome_code==='delivered')return array('allowed'=>true,'delivered_outcome_id'=>(int)$effective->id,'predecessor_outcome_id'=>$predecessorId);
        if($this->termClosed((int)$case->term_id))return array('allowed'=>false,'delivered_outcome_id'=>null,'predecessor_outcome_id'=>$predecessorId);
        $evidence=$this->repository->evidenceForCase((int)$case->id);
        $corroboratedLegacyScopes=$this->legacyScopeVerifier()->corroboratedScopes($case,$evidence);
        $eligibility=CanonicalAttendanceRule::automaticEligibility($case,$evidence,$corroboratedLegacyScopes);
        return array('allowed'=>!empty($eligibility['eligible'])&&empty($eligibility['anomalies']),'delivered_outcome_id'=>null,'predecessor_outcome_id'=>$predecessorId);
    }

    private function termClosed(int $termId):bool{
        global $wpdb;
        $p=$wpdb->prefix.'dzn_';
        $state=(string)$wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}terms WHERE id=%d",$termId));
        return !in_array($state,array('current'),true);
    }
}
