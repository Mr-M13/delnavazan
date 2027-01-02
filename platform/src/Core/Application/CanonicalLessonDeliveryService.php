<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalLessonAuthorityRepository,CanonicalLessonDeliveryRepository,CanonicalLessonScheduleRepository};
use Delnavazan\Platform\Core\Application\Finance\LessonPayabilityService;
use Delnavazan\Platform\Core\Application\Finance\DeliveryFinancePropagationService;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Explicit canonical Lesson delivery/attendance outcome authority (Phase 2A.2-O).
 *
 * Locked decisions implemented here:
 *   O-D1  `completed` means delivered; a known non-delivery or unresolved occurrence blocks it.
 *   O-D2  exception-based: ordinary delivery is the absence of an outcome row, so no manual record
 *         is required for a normal Lesson; only material/exceptional outcomes are recorded.
 *   O-D3  student no-show is a distinct fact, consumes the Lesson and creates no remedy.
 *   O-D4  teacher/academy non-delivery owes an academy-funded occurrence and never consumes the
 *         Student's two-per-Term replacement allowance.
 *   O-D5  cancellation stays a pre-occurrence scheduling/lifecycle fact; post-occurrence
 *         non-delivery is a delivery fact, and the two can never describe the same event.
 *   O-D6  corrections supersede append-only history and never reopen Lesson lifecycle.
 *   O-D7  authorised administrator recording is effective immediately and idempotent.
 *
 * The authority is provider-neutral: evidence is a controlled channel plus an opaque keyed digest,
 * so a later meeting-evidence source can be recorded without the domain acquiring provider
 * coupling. Recording an outcome never completes, cancels, schedules or releases anything.
 *
 * Lock order: Student–Course identity root → Enrolment → Term → canonical Lesson → Lesson
 * lifecycle evidence → schedule versions → schedule events → delivery outcomes (innermost).
 * The Teacher scheduling root is never acquired by this authority.
 */
final class CanonicalLessonDeliveryService {
    private const CAPABILITY='dzn_manage_canonical_lesson_delivery';
    private const DOMAIN='canonical_lesson_delivery_v1';
    private const CHANNELS=array('staff_record','authenticated_platform','document_reference');
    private const RECORDABLE_STATES=array('authorised','completed');
    private const CORRECTABLE_STATES=array('authorised','completed','cancelled');
    public function __construct(
        private ?CanonicalLessonDeliveryRepository $repository=null,
        private ?CanonicalLessonAuthorityRepository $lessons=null,
        private ?CanonicalLessonScheduleRepository $schedules=null,
        private ?LessonPayabilityService $payability=null,
        private ?DeliveryFinancePropagationService $propagation=null
    ){
        $this->repository??=new CanonicalLessonDeliveryRepository();
        $this->lessons??=new CanonicalLessonAuthorityRepository();
        $this->schedules??=new CanonicalLessonScheduleRepository();
        $this->propagation??=new DeliveryFinancePropagationService($this->payability);
    }

    /** Record the first material/exceptional outcome against a canonical Lesson occurrence. */
    public function record(int $lessonId,string $expectedState,array $input,string $rawKey,?callable $beforeMutation=null):array{
        $state=(string)$expectedState;
        if(!in_array($state,self::RECORDABLE_STATES,true))throw new \InvalidArgumentException('transition_not_allowed');
        return $this->apply('record_outcome',$lessonId,0,$this->intent($input)+array('expected_lesson_state'=>$state),$rawKey,null,$beforeMutation);
    }

    /** Supersede the applicable outcome with a corrected one; history is never rewritten. */
    public function correct(int $lessonId,int $expectedOutcomeId,array $input,string $rawKey,?callable $beforeMutation=null):array{
        if($expectedOutcomeId<1)throw new \InvalidArgumentException('Expected applicable delivery outcome required');
        return $this->apply('correct_outcome',$lessonId,$expectedOutcomeId,$this->intent($input)+array('expected_lesson_state'=>null),$rawKey,null,$beforeMutation);
    }

    /**
     * O-D8: explicit authorised append-only reconciliation of a historical completion.
     *
     * The immutable `completed` lifecycle event is never deleted, rewritten or mutated. This command
     * records the corrected effective canonical delivery truth (Teacher/academy non-delivery or an
     * explicitly caused cancellation), establishes the corresponding academy obligation when the
     * outcome profile requires one, and preserves complete provenance. It never reopens the Lesson,
     * never reschedules, never creates a remedial Lesson and never moves money.
     */
    public function reconcile(int $lessonId,array $input,string $rawKey,?callable $beforeMutation=null):array{
        $code=(string)($input['outcome_code']??'teacher_non_delivery');
        if(!in_array($code,array('teacher_non_delivery','cancelled'),true))throw new \InvalidArgumentException('Controlled delivery outcome code required');
        return $this->apply('reconcile_completion_non_delivery',$lessonId,0,$this->intent(array_merge($input,array('outcome_code'=>$code)))+array('expected_lesson_state'=>'completed'),$rawKey,null,$beforeMutation);
    }

    /**
     * Explicitly dispute a completed occurrence after a late report. The immutable completion event
     * is preserved; the new effective outcome is `review_required`, which blocks payability and
     * statement issuance until an administrator records delivered or non-delivery.
     */
    public function dispute(int $lessonId,array $input,string $rawKey,?callable $beforeMutation=null):array{
        return $this->apply('dispute_completion',$lessonId,0,$this->intent(array_merge($input,array('outcome_code'=>'review_required')))+array('expected_lesson_state'=>null),$rawKey,null,$beforeMutation);
    }

    /**
     * Revalidate the exact effective delivered outcome under the delivery authority's aggregate lock.
     * Used by completion-only recovery so it can neither publish nor correct delivery truth.
     */
    public function assertEffectiveDeliveredOutcome(int $lessonId,int $expectedOutcomeId):int{
        $this->capability();
        if($expectedOutcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
        $this->repository->begin();
        try{
            [, , , , $outcomes] = $this->lockAggregate($lessonId,'verify_delivered_outcome');
            $effective=CanonicalLessonDeliveryValidator::effective($outcomes);
            if(!$effective||(int)$effective->id!==$expectedOutcomeId||(string)$effective->outcome_code!=='delivered')throw new \InvalidArgumentException('attendance_settlement_review_required');
            $verifiedId=(int)$effective->id;
            $this->repository->commit();
            return $verifiedId;
        }catch(\Throwable$e){
            $this->repository->rollback();
            throw $e;
        }
    }

    /**
     * Return the durable UTC evidence time of the exact effective delivered outcome. Both
     * concurrent settlement workers derive completion evidence_at from this shared recorded fact
     * so the deterministic completion command payload never depends on a worker's wall clock.
     */
    public function deliveredOutcomeEvidenceTime(int $lessonId,int $expectedOutcomeId):string{
        $this->capability();
        if($expectedOutcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
        $this->repository->begin();
        try{
            [, , , , $outcomes] = $this->lockAggregate($lessonId,'delivery_outcome_evidence_time');
            $effective=CanonicalLessonDeliveryValidator::effective($outcomes);
            if(!$effective||(int)$effective->id!==$expectedOutcomeId||(string)$effective->outcome_code!=='delivered')throw new \InvalidArgumentException('attendance_settlement_review_required');
            $at=(string)($effective->recorded_at??'');
            if(!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$at))throw new \InvalidArgumentException('attendance_settlement_review_required');
            $this->repository->commit();
            return $at;
        }catch(\Throwable$e){
            $this->repository->rollback();
            throw $e;
        }
    }

    /**
     * Transaction-aware delivery verification seam.
     *
     * Locks the complete canonical delivery aggregate in the established authority order (identity
     * root -> Enrolment -> Term -> Lesson -> lifecycle evidence -> schedule versions/events ->
     * outcomes -> commands -> obligations -> assignment), verifies the exact effective delivered
     * outcome id, then runs the caller's acknowledgement work on the same connection while the
     * canonical lock is still held. This aggregate-first order matches provider intake
     * (root -> Lesson/schedule -> attendance case), so the caller locks the Phase-P case row after
     * this method acquires the aggregate; the order must never be inverted. The callback must not
     * begin, commit or roll back its own transaction. This closes the check-then-write gap between
     * final delivery verification and Phase-P settlement decision/command acknowledgement without
     * introducing an intake/acknowledgement deadlock.
     */
    public function withEffectiveDeliveredOutcome(int $lessonId,int $expectedOutcomeId,callable $work):mixed{
        $this->capability();
        if($lessonId<1||$expectedOutcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
        $this->repository->begin();
        try{
            [, , , , $outcomes] = $this->lockAggregate($lessonId,'verify_delivered_outcome');
            $effective=CanonicalLessonDeliveryValidator::effective($outcomes);
            if(!$effective||(int)$effective->id!==$expectedOutcomeId||(string)$effective->outcome_code!=='delivered')throw new \InvalidArgumentException('attendance_settlement_review_required');
            $result=$work($lessonId,$expectedOutcomeId);
            $this->repository->commit();
            return $result;
        }catch(\Throwable$e){
            $this->repository->rollback();
            throw $e;
        }
    }

    /**
     * Transaction-aware exact outcome verification for an administrative non-delivery/review
     * outcome. Locks the canonical delivery aggregate and verifies the exact effective outcome id
     * and outcome code before running the caller's attendance finalization callback.
     */
    public function withEffectiveOutcome(int $lessonId,int $expectedOutcomeId,string $expectedOutcomeCode,callable $work):mixed{
        $this->capability();
        if($lessonId<1||$expectedOutcomeId<1||!CanonicalLessonDeliveryValidator::profile($expectedOutcomeCode))throw new \InvalidArgumentException('attendance_settlement_review_required');
        $this->repository->begin();
        try{
            [, , , , $outcomes] = $this->lockAggregate($lessonId,'verify_effective_outcome');
            $effective=CanonicalLessonDeliveryValidator::effective($outcomes);
            if(!$effective||(int)$effective->id!==$expectedOutcomeId||(string)$effective->outcome_code!==$expectedOutcomeCode)throw new \InvalidArgumentException('attendance_settlement_review_required');
            $result=$work($lessonId,$expectedOutcomeId);
            $this->repository->commit();
            return $result;
        }catch(\Throwable$e){
            $this->repository->rollback();
            throw $e;
        }
    }

    /**
     * Resolve canonical delivered truth for a locked administrative attendance intent.
     *
     * Locks the complete canonical delivery aggregate first, validates the exact expected delivery
     * predecessor and the caller's attendance-intent lock callback BEFORE any delivery mutation,
     * then records/corrects/adopts delivered truth and runs the caller's pin callback in the SAME
     * transaction before commit. A predecessor mismatch never retries against newer delivery truth.
     *
     * @param int $expectedPredecessorId 0 when no effective outcome may exist; otherwise the exact
     *        effective outcome id that must still be current.
     * @param callable $validateIntent function(?object $effective,object $lesson):void (must lock
     *        and validate the attendance intent; runs before any mutation or command write).
     * @param callable $pinOutcome function(int $outcomeId,?int $predecessorId,bool $created):void
     *        (runs under the same aggregate transaction after the delivered outcome is resolved).
     * @param callable|null $validateSameIntentWinner function(?object $effective,object $lesson):void
     *        (when supplied, proves the exact effective delivered outcome was produced by this
     *        exact deterministic command key and that locked attendance authority is still the
     *        exact attempted assessment or its settle winner; no new mutation or pin occurs).
     * @return array{lesson_id:int,outcome_id:int,predecessor_id:?int,created:bool,operation:string}
     */
    public function resolveDeliveredOutcomeForIntent(int $lessonId,int $expectedPredecessorId,array $input,string $rawKey,callable $validateIntent,callable $pinOutcome,?callable $validateSameIntentWinner=null):array{
        $this->capability();
        if($lessonId<1)throw new \InvalidArgumentException('Canonical Lesson identity required');
        if($expectedPredecessorId<0)throw new \InvalidArgumentException('Expected delivery predecessor required');
        $actor=$this->actor();
        $intent=$this->intent(array_merge($input,array('outcome_code'=>'delivered')));
        $digest=CanonicalLessonDeliveryIdempotency::key($rawKey);
        $this->repository->begin();
        try{
            [$lesson,$enrolment,$term,$versions,$outcomes,$lifecycle,$assignment]=$this->lockAggregate($lessonId,'resolve_delivered_outcome_for_intent');
            $effective=CanonicalLessonDeliveryValidator::effective($outcomes);
            $effectiveId=$effective?(int)$effective->id:0;
            if($expectedPredecessorId>0){
                if((!$effective||$effectiveId!==$expectedPredecessorId)
                    &&$validateSameIntentWinner!==null&&$effective!==null
                    &&$this->sameIntentWinnerCommandMatches($effective,$outcomes,$lessonId,$expectedPredecessorId,$effectiveId,$intent,$digest)){
                    $validateSameIntentWinner($effective,$lesson);
                    $this->repository->commit();
                    return array('lesson_id'=>$lessonId,'outcome_id'=>$effectiveId,'predecessor_id'=>$effectiveId,'created'=>false,'operation'=>'converge_same_intent','converged'=>true);
                }
                if(!$effective||$effectiveId!==$expectedPredecessorId)throw new \InvalidArgumentException('stale_delivery_outcome');
            }elseif($effective!==null){
                // A concurrent worker for the exact same deterministic intent key may already have
                // published this effective delivered outcome. Adopt it only after proving the command
                // identity/outcome linkage and the locked attendance authority for this attempt.
                if($validateSameIntentWinner!==null
                    &&$this->sameIntentWinnerCommandMatches($effective,$outcomes,$lessonId,0,$effectiveId,$intent,$digest)){
                    $validateSameIntentWinner($effective,$lesson);
                    $this->repository->commit();
                    return array('lesson_id'=>$lessonId,'outcome_id'=>$effectiveId,'predecessor_id'=>$effectiveId,'created'=>false,'operation'=>'converge_same_intent','converged'=>true);
                }
                throw new \InvalidArgumentException('stale_delivery_outcome');
            }
            // Attendance case lock and exact intent/predecessor validation occur before any delivery
            // outcome or delivery command mutation in this transaction.
            $validateIntent($effective,$lesson);
            $state=(string)$lesson->lifecycle_state;
            if($state==='cancelled')throw new \InvalidArgumentException('lesson_cancelled');
            $now=gmdate('Y-m-d H:i:s');
            $created=false;$predecessorId=null;$operation='';
            if($effective===null){
                if(!in_array($state,self::RECORDABLE_STATES,true))throw new \InvalidArgumentException('lesson_not_delivery_recordable');
                if(!$versions)throw new \InvalidArgumentException('schedule_required_for_delivery_outcome');
                $version=$versions[count($versions)-1];
                $this->assertOccurrenceEnded($version,$now);
                $profile=CanonicalLessonDeliveryValidator::profile('delivered');
                if(!$profile)throw new \InvalidArgumentException('Controlled delivery outcome code required');
                $facts=$this->facts('record_outcome',$lesson,0,$intent+array('expected_lesson_state'=>$state));
                $payload=CanonicalLessonDeliveryIdempotency::payload($facts);
                if($this->repository->command($digest))throw new \InvalidArgumentException('stale_delivery_outcome');
                $outcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,null,$now,$actor);
                do_action('dzn_phase_2a2o_after_outcome_insert','record_outcome',$lessonId);
                $this->insertCommand($digest,$payload,'record_outcome',$facts,null,'recorded',$outcomeId,$now,$actor);
                do_action('dzn_phase_2a2o_after_command_insert','record_outcome',$lessonId);
                $created=true;$operation='record_outcome';
            }elseif((string)$effective->outcome_code==='delivered'){
                $outcomeId=$effectiveId;
                $predecessorId=$effectiveId;
                $operation='adopt_delivered';
            }elseif((string)$effective->outcome_code==='review_required'){
                if(!in_array($state,self::CORRECTABLE_STATES,true))throw new \InvalidArgumentException('lesson_not_delivery_recordable');
                $profile=CanonicalLessonDeliveryValidator::profile('delivered');
                if(!$profile)throw new \InvalidArgumentException('Controlled delivery outcome code required');
                $reconciled=$effective->reconciles_completion_event_id===null?null:(int)$effective->reconciles_completion_event_id;
                if($reconciled!==null&&!CanonicalLessonDeliveryValidator::blocksCompletion('delivered'))$reconciled=null;
                $version=$this->applicableVersionFor($effective,$versions);
                $this->assertOccurrenceEnded($version,$now);
                $facts=$this->facts('correct_outcome',$lesson,$effectiveId,$intent+array('expected_lesson_state'=>null));
                $payload=CanonicalLessonDeliveryIdempotency::payload($facts);
                if($this->repository->command($digest))throw new \InvalidArgumentException('stale_delivery_outcome');
                $this->repository->supersede($effectiveId,$now,null);
                do_action('dzn_phase_2a2o_after_outcome_supersede','correct_outcome',$lessonId);
                $outcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,$reconciled,$now,$actor);
                $this->repository->setSuccessor($effectiveId,$outcomeId);
                do_action('dzn_phase_2a2o_after_outcome_insert','correct_outcome',$lessonId);
                $this->insertCommand($digest,$payload,'correct_outcome',$facts,$effectiveId,'corrected',$outcomeId,$now,$actor);
                do_action('dzn_phase_2a2o_after_command_insert','correct_outcome',$lessonId);
                $created=true;$predecessorId=$effectiveId;$operation='correct_outcome';
            }else{
                throw new \InvalidArgumentException('canonical_truth_conflict');
            }
            $pinOutcome((int)$outcomeId,$predecessorId,$created);
            $this->repository->commit();
            $result=array('lesson_id'=>$lessonId,'outcome_id'=>(int)$outcomeId,'predecessor_id'=>$predecessorId,'created'=>$created,'operation'=>$operation);
        }catch(\Throwable$e){
            $this->repository->rollback();
            throw $e;
        }
        if($created)$this->rederivePayability($result);
        return $result;
    }

    /**
     * True only when the deterministic command for this exact attempted intent key produced the
     * effective delivered outcome, either by first publication (record_outcome) or by correcting
     * the exact expected predecessor (correct_outcome). Never matches unrelated successors.
     */
    private function sameIntentWinnerCommandMatches(object $effective,array $outcomes,int $lessonId,int $expectedPredecessorId,int $effectiveId,array $intent,string $digest):bool{
        if($effectiveId<1||(string)($effective->outcome_code??'')!=='delivered')return false;
        $winnerCommand=$this->repository->command($digest);
        if(!$winnerCommand
            ||(int)$winnerCommand->lesson_id!==$lessonId
            ||(int)($winnerCommand->result_outcome_id??0)!==$effectiveId
            ||(string)($winnerCommand->command_domain??'')!==self::DOMAIN
            ||(string)($winnerCommand->outcome_code??'')!=='delivered'
            ||(string)($winnerCommand->reason_code??'')!==(string)$intent['reason_code']
            ||(string)($winnerCommand->evidence_channel??'')!==(string)$intent['evidence_channel']
            ||!hash_equals((string)($winnerCommand->evidence_reference_digest??''),(string)$intent['evidence_reference_digest'])
            ||(string)($effective->reason_code??'')!==(string)$intent['reason_code']
            ||(string)($effective->evidence_channel??'')!==(string)$intent['evidence_channel']
            ||!hash_equals((string)($effective->evidence_reference_digest??''),(string)$intent['evidence_reference_digest']))return false;
        if($expectedPredecessorId===0){
            return (string)($winnerCommand->operation??'')==='record_outcome'
                &&(string)($winnerCommand->result_state??'')==='recorded'
                &&($winnerCommand->supersedes_outcome_id??null)===null;
        }
        if((string)($winnerCommand->operation??'')!=='correct_outcome'
            ||(string)($winnerCommand->result_state??'')!=='corrected'
            ||($winnerCommand->supersedes_outcome_id??null)===null
            ||(int)$winnerCommand->supersedes_outcome_id!==$expectedPredecessorId
            ||(int)($winnerCommand->expected_outcome_id??0)!==$expectedPredecessorId)return false;
        $predecessor=null;
        foreach($outcomes as$outcome)if((int)$outcome->id===$expectedPredecessorId){$predecessor=$outcome;break;}
        return $predecessor!==null
            &&($predecessor->applicable_slot??null)===null
            &&(int)($predecessor->superseded_by_outcome_id??0)===$effectiveId;
    }

    /**
     * Resolve a review_required or teacher_non_delivery administrative outcome for a locked intent.
     *
     * Locks the canonical delivery aggregate first, validates the exact expected delivery
     * predecessor and the caller's attendance-intent lock callback BEFORE any mutation, then
     * records/corrects/reconciles/disputes/adopts the exact outcome and runs the pin callback in
     * the SAME transaction before commit. A predecessor mismatch never retries newer truth.
     *
     * @return array{lesson_id:int,outcome_id:int,predecessor_id:?int,created:bool,operation:string}
     */
    public function resolveAdjudicatedOutcomeForIntent(int $lessonId,string $outcomeCode,int $expectedPredecessorId,array $input,string $rawKey,callable $validateIntent,callable $pinOutcome):array{
        $this->capability();
        if($lessonId<1)throw new \InvalidArgumentException('Canonical Lesson identity required');
        if(!in_array($outcomeCode,array('review_required','teacher_non_delivery'),true))throw new \InvalidArgumentException('Controlled delivery outcome code required');
        if($expectedPredecessorId<0)throw new \InvalidArgumentException('Expected delivery predecessor required');
        $actor=$this->actor();
        $intent=$this->intent(array_merge($input,array('outcome_code'=>$outcomeCode)));
        $profile=CanonicalLessonDeliveryValidator::profile($outcomeCode);
        if(!$profile)throw new \InvalidArgumentException('Controlled delivery outcome code required');
        $digest=CanonicalLessonDeliveryIdempotency::key($rawKey);
        $this->repository->begin();
        try{
            [$lesson,$enrolment,$term,$versions,$outcomes,$lifecycle,$assignment]=$this->lockAggregate($lessonId,'resolve_adjudicated_outcome_for_intent');
            $effective=CanonicalLessonDeliveryValidator::effective($outcomes);
            $effectiveId=$effective?(int)$effective->id:0;
            if($expectedPredecessorId>0){
                if(!$effective||$effectiveId!==$expectedPredecessorId)throw new \InvalidArgumentException('stale_delivery_outcome');
            }elseif($effective!==null){
                throw new \InvalidArgumentException('stale_delivery_outcome');
            }
            $validateIntent($effective,$lesson);
            $state=(string)$lesson->lifecycle_state;
            if(!in_array($state,array('authorised','completed'),true))throw new \InvalidArgumentException('lesson_not_delivery_recordable');
            if($effective!==null&&(string)$effective->outcome_code!==$outcomeCode){
                $effectiveProfile=CanonicalLessonDeliveryValidator::profile((string)$effective->outcome_code,$effective->cause_code===null?null:(string)$effective->cause_code);
                if($effectiveProfile&&(string)$effectiveProfile['remedy_class']==='academy_obligation')throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
            }
            $now=gmdate('Y-m-d H:i:s');
            $created=false;$predecessorId=null;$publishedOutcomeId=0;$operation='';
            if($effective!==null&&(string)$effective->outcome_code===$outcomeCode){
                $publishedOutcomeId=$effectiveId;
                $predecessorId=$effectiveId;
                $operation='adopt_adjudicated_outcome';
            }elseif($state==='completed'){
                if(!CanonicalLessonAuthorityValidator::valid($lesson,$lifecycle,$this->lessons))throw new \InvalidArgumentException('canonical_lesson_integrity_conflict');
                $terminalCompletion=$lifecycle?$lifecycle[count($lifecycle)-1]:null;
                if(!$terminalCompletion||(string)($terminalCompletion->to_state??'')!=='completed')throw new \InvalidArgumentException('completion_event_missing');
                $completionEventId=(int)$terminalCompletion->id;
                if($outcomeCode==='teacher_non_delivery'){
                    if($effective&&(string)$effective->outcome_code==='teacher_non_delivery')throw new \InvalidArgumentException('already_reconciled_non_delivery');
                    $version=$this->applicableVersionFor($effective,$versions);
                    $this->assertOccurrenceEnded($version,$now);
                    $facts=$this->facts('reconcile_completion_non_delivery',$lesson,0,$intent+array('expected_lesson_state'=>'completed'));
                    $payload=CanonicalLessonDeliveryIdempotency::payload($facts);
                    if($this->repository->command($digest))throw new \InvalidArgumentException('stale_delivery_outcome');
                    if($effective){
                        $this->repository->supersede($effectiveId,$now,null);
                        do_action('dzn_phase_2a2o_after_outcome_supersede','reconcile_completion_non_delivery',$lessonId);
                    }
                    $publishedOutcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,$completionEventId,$now,$actor);
                    if($effective)$this->repository->setSuccessor($effectiveId,$publishedOutcomeId);
                    do_action('dzn_phase_2a2o_after_outcome_insert','reconcile_completion_non_delivery',$lessonId);
                    $this->oweAcademyOccurrence($lessonId,$publishedOutcomeId,$completionEventId,$facts);
                    $this->insertCommand($digest,$payload,'reconcile_completion_non_delivery',$facts,$effective?$effectiveId:null,'reconciled',$publishedOutcomeId,$now,$actor);
                    do_action('dzn_phase_2a2o_after_command_insert','reconcile_completion_non_delivery',$lessonId);
                    $created=true;$predecessorId=$effective?$effectiveId:null;$operation='reconcile_completion_non_delivery';
                }else{
                    if($effective&&(string)$effective->outcome_code==='teacher_non_delivery')throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
                    if($effective&&(string)$effective->outcome_code==='review_required')throw new \InvalidArgumentException('already_disputed');
                    $version=$this->applicableVersionFor($effective,$versions);
                    $this->assertOccurrenceEnded($version,$now);
                    $facts=$this->facts('dispute_completion',$lesson,0,$intent+array('expected_lesson_state'=>null));
                    $payload=CanonicalLessonDeliveryIdempotency::payload($facts);
                    if($this->repository->command($digest))throw new \InvalidArgumentException('stale_delivery_outcome');
                    if($effective){
                        $this->repository->supersede($effectiveId,$now,null);
                        do_action('dzn_phase_2a2o_after_outcome_supersede','dispute_completion',$lessonId);
                    }
                    $publishedOutcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,$completionEventId,$now,$actor);
                    if($effective)$this->repository->setSuccessor($effectiveId,$publishedOutcomeId);
                    do_action('dzn_phase_2a2o_after_outcome_insert','dispute_completion',$lessonId);
                    $this->insertCommand($digest,$payload,'dispute_completion',$facts,$effective?$effectiveId:null,'disputed',$publishedOutcomeId,$now,$actor);
                    do_action('dzn_phase_2a2o_after_command_insert','dispute_completion',$lessonId);
                    $created=true;$predecessorId=$effective?$effectiveId:null;$operation='dispute_completion';
                }
            }else{
                // Authorised Lesson: record the first outcome or append-only correct the exact predecessor.
                if($effective!==null){
                    if(!in_array($state,self::CORRECTABLE_STATES,true))throw new \InvalidArgumentException('lesson_not_delivery_recordable');
                    $reconciled=$effective->reconciles_completion_event_id===null?null:(int)$effective->reconciles_completion_event_id;
                    $effectiveProfile=CanonicalLessonDeliveryValidator::profile((string)$effective->outcome_code,$effective->cause_code===null?null:(string)$effective->cause_code);
                    if(!$effectiveProfile)throw new \InvalidArgumentException('canonical_delivery_integrity_conflict');
                    if($reconciled!==null&&(string)$effective->outcome_code==='teacher_non_delivery'&&$profile['remedy_class']!=='academy_obligation')throw new \InvalidArgumentException('completion_reconciliation_cannot_be_undone');
                    if($reconciled!==null&&(string)$effective->outcome_code==='cancelled'&&$profile['remedy_class']!=='academy_obligation')throw new \InvalidArgumentException('completion_reconciliation_cannot_be_undone');
                    if((string)$effectiveProfile['remedy_class']==='academy_obligation')throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
                    if($reconciled!==null&&!CanonicalLessonDeliveryValidator::blocksCompletion((string)$intent['outcome_code']))$reconciled=null;
                    $version=$this->applicableVersionFor($effective,$versions);
                    $this->assertOccurrenceEnded($version,$now);
                    $facts=$this->facts('correct_outcome',$lesson,$effectiveId,$intent+array('expected_lesson_state'=>null));
                    $payload=CanonicalLessonDeliveryIdempotency::payload($facts);
                    if($this->repository->command($digest))throw new \InvalidArgumentException('stale_delivery_outcome');
                    $this->repository->supersede($effectiveId,$now,null);
                    do_action('dzn_phase_2a2o_after_outcome_supersede','correct_outcome',$lessonId);
                    $publishedOutcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,$reconciled,$now,$actor);
                    $this->repository->setSuccessor($effectiveId,$publishedOutcomeId);
                    do_action('dzn_phase_2a2o_after_outcome_insert','correct_outcome',$lessonId);
                    if($profile['remedy_class']==='academy_obligation')$this->oweAcademyOccurrence($lessonId,$publishedOutcomeId,$reconciled,$facts);
                    $this->insertCommand($digest,$payload,'correct_outcome',$facts,$effectiveId,'corrected',$publishedOutcomeId,$now,$actor);
                    do_action('dzn_phase_2a2o_after_command_insert','correct_outcome',$lessonId);
                    $created=true;$predecessorId=$effectiveId;$operation='correct_outcome';
                }else{
                    if(!in_array($state,self::RECORDABLE_STATES,true))throw new \InvalidArgumentException('lesson_not_delivery_recordable');
                    if(!$versions)throw new \InvalidArgumentException('schedule_required_for_delivery_outcome');
                    $version=$versions[count($versions)-1];
                    $this->assertOccurrenceEnded($version,$now);
                    if(CanonicalLessonDeliveryValidator::blocksCompletion((string)$intent['outcome_code'])&&$state==='completed')throw new \InvalidArgumentException('lesson_completed_reconciliation_required');
                    $facts=$this->facts('record_outcome',$lesson,0,$intent+array('expected_lesson_state'=>$state));
                    $payload=CanonicalLessonDeliveryIdempotency::payload($facts);
                    if($this->repository->command($digest))throw new \InvalidArgumentException('stale_delivery_outcome');
                    $publishedOutcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,null,$now,$actor);
                    do_action('dzn_phase_2a2o_after_outcome_insert','record_outcome',$lessonId);
                    if($profile['remedy_class']==='academy_obligation')$this->oweAcademyOccurrence($lessonId,$publishedOutcomeId,null,$facts);
                    $this->insertCommand($digest,$payload,'record_outcome',$facts,null,'recorded',$publishedOutcomeId,$now,$actor);
                    do_action('dzn_phase_2a2o_after_command_insert','record_outcome',$lessonId);
                    $created=true;$predecessorId=null;$operation='record_outcome';
                }
            }
            $pinOutcome((int)$publishedOutcomeId,$predecessorId,$created);
            $this->repository->commit();
            $result=array('lesson_id'=>$lessonId,'outcome_id'=>(int)$publishedOutcomeId,'predecessor_id'=>$predecessorId,'created'=>$created,'operation'=>$operation);
        }catch(\Throwable$e){
            $this->repository->rollback();
            throw $e;
        }
        if($created)$this->rederivePayability($result);
        return $result;
    }

    /**
     * Teacher-owned confirmation of an ended occurrence.
     *
     * This is a narrow authority path: the caller must hold the Teacher claim capability, the
     * authenticated principal must own the exact canonical Lesson, and the occurrence must already
     * have ended. It records the same controlled `delivered` fact and append-only evidence as the
     * administrator path; it does not create a second delivery authority.
     */
    public function recordTeacherConfirmedDelivery(int $lessonId,int $teacherId,array $input,string $rawKey):array{
        if(!current_user_can('dzn_submit_own_delivery_claim'))throw new \RuntimeException('Unauthorized');
        if($teacherId<1)throw new \InvalidArgumentException('Teacher identity required');
        return $this->apply('record_outcome',$lessonId,0,$this->intent(array_merge($input,array('outcome_code'=>'delivered')))+array('expected_lesson_state'=>(string)($input['expected_lesson_state']??'authorised')),$rawKey,$teacherId);
    }

    private function apply(string $operation,int $lessonId,int $expectedOutcomeId,array $intent,string $rawKey,?int $teacherId=null,?callable $beforeMutation=null):array{
        if(null===$teacherId)$this->capability();elseif(!current_user_can('dzn_submit_own_delivery_claim'))throw new \RuntimeException('Unauthorized');
        $actor=$this->actor();
        if($lessonId<1)throw new \InvalidArgumentException('Canonical Lesson identity required');
        return $this->execute($operation,$lessonId,$intent,$rawKey,function(string $digest,?array &$facts,?string &$payload)use($operation,$lessonId,$expectedOutcomeId,$intent,$actor,$teacherId,$beforeMutation):array{
            [$lesson,$enrolment,$term,$versions,$outcomes,$lifecycle,$assignment]=$this->lockAggregate($lessonId,$operation);
            if(null!==$teacherId&&(int)$lesson->teacher_id!==$teacherId)throw new \InvalidArgumentException('portal_object_not_owned');
            $facts=$this->facts($operation,$lesson,$expectedOutcomeId,$intent);
            $payload=CanonicalLessonDeliveryIdempotency::payload($facts);
            if($winner=$this->repository->command($digest))return $this->replay($winner,$payload,$operation,$lessonId,$facts,$intent);
            // An academy-owed replacement has no Student allowance path to re-issue its sole origin:
            // a Student-requested cancellation outcome would strand the restored entitlement.
            if((string)($lesson->lesson_type??'')===CanonicalOwedReplacementValidator::LESSON_TYPE&&(string)($intent['outcome_code']??'')==='cancelled'&&(string)($intent['cause_code']??'')==='student')throw new \InvalidArgumentException('owed_replacement_cancellation_requires_reobligation');
            if($beforeMutation!==null)$beforeMutation(CanonicalLessonDeliveryValidator::effective($outcomes),$lesson);
            $now=gmdate('Y-m-d H:i:s');
            $state=(string)$lesson->lifecycle_state;
            $profile=CanonicalLessonDeliveryValidator::profile((string)$intent['outcome_code'],$intent['cause_code']??null);
            if(!$profile)throw new \InvalidArgumentException('Controlled delivery outcome code required');

            if($operation==='record_outcome'){
                if(!in_array($state,self::RECORDABLE_STATES,true))throw new \InvalidArgumentException('lesson_not_delivery_recordable');
                if($state!==(string)$intent['expected_lesson_state'])throw new \InvalidArgumentException('stale_lesson_state');
                if(CanonicalLessonDeliveryValidator::effective($outcomes))throw new \InvalidArgumentException('delivery_outcome_exists');
                if(!$versions)throw new \InvalidArgumentException('schedule_required_for_delivery_outcome');
                $version=$versions[count($versions)-1];
                $this->assertOccurrenceEnded($version,$now);
                if(CanonicalLessonDeliveryValidator::blocksCompletion((string)$intent['outcome_code'])&&$state==='completed')throw new \InvalidArgumentException('lesson_completed_reconciliation_required');
                $outcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,null,$now,$actor);
                do_action('dzn_phase_2a2o_after_outcome_insert',$operation,$lessonId);
                if($profile['remedy_class']==='academy_obligation')$this->oweAcademyOccurrence($lessonId,$outcomeId,null,$facts);
                $this->insertCommand($digest,$payload,$operation,$facts,null,'recorded',$outcomeId,$now,$actor);
                do_action('dzn_phase_2a2o_after_command_insert',$operation,$lessonId);
                return array('lesson_id'=>(int)$lesson->id,'outcome_id'=>$outcomeId,'created'=>true,'operation'=>$operation);
            }

            if($operation==='reconcile_completion_non_delivery'){
                // O-D8: only an immutable historical completion can be reconciled, and only into
                // Teacher/academy non-delivery.
                if($state!=='completed')throw new \InvalidArgumentException('lesson_not_completed_for_reconciliation');
                if($state!==(string)$intent['expected_lesson_state'])throw new \InvalidArgumentException('stale_lesson_state');
                if((string)$profile['delivery_state']!=='not_delivered')throw new \InvalidArgumentException('Controlled delivery outcome code required');
                if(!in_array((string)$intent['outcome_code'],array('teacher_non_delivery','cancelled'),true))throw new \InvalidArgumentException('Controlled delivery outcome code required');
                // Canonical completion is established by Lesson authority, never re-derived here.
                if(!CanonicalLessonAuthorityValidator::valid($lesson,$lifecycle,$this->lessons))throw new \InvalidArgumentException('canonical_lesson_integrity_conflict');
                $terminalCompletion=$lifecycle[count($lifecycle)-1];
                if((string)($terminalCompletion->to_state??'')!=='completed')throw new \InvalidArgumentException('completion_event_missing');
                $completionEventId=(int)$terminalCompletion->id;
                $effective=CanonicalLessonDeliveryValidator::effective($outcomes);
                $effectiveProfile=$effective?CanonicalLessonDeliveryValidator::profile((string)$effective->outcome_code,$effective->cause_code===null?null:(string)$effective->cause_code):null;
                if($effective&&$effectiveProfile&&(string)$effectiveProfile['remedy_class']==='academy_obligation')throw new \InvalidArgumentException('already_reconciled_non_delivery');
                $version=$this->applicableVersionFor($effective,$versions);
                $this->assertOccurrenceEnded($version,$now);
                if($effective){
                    $this->repository->supersede((int)$effective->id,$now,null);
                    do_action('dzn_phase_2a2o_after_outcome_supersede',$operation,$lessonId);
                }
                $outcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,$completionEventId,$now,$actor);
                if($effective)$this->repository->setSuccessor((int)$effective->id,$outcomeId);
                do_action('dzn_phase_2a2o_after_outcome_insert',$operation,$lessonId);
                if($profile['remedy_class']==='academy_obligation')$this->oweAcademyOccurrence($lessonId,$outcomeId,$completionEventId,$facts);
                $this->insertCommand($digest,$payload,$operation,$facts,$effective?(int)$effective->id:null,'reconciled',$outcomeId,$now,$actor);
                do_action('dzn_phase_2a2o_after_command_insert',$operation,$lessonId);
                return array('lesson_id'=>(int)$lesson->id,'outcome_id'=>$outcomeId,'superseded_outcome_id'=>$effective?(int)$effective->id:null,'reconciled'=>true,'created'=>true,'operation'=>$operation);
            }

            if($operation==='dispute_completion'){
                if($state!=='completed')throw new \InvalidArgumentException('lesson_not_completed_for_reconciliation');
                if((string)$intent['outcome_code']!=='review_required')throw new \InvalidArgumentException('Controlled delivery outcome code required');
                if(!CanonicalLessonAuthorityValidator::valid($lesson,$lifecycle,$this->lessons))throw new \InvalidArgumentException('canonical_lesson_integrity_conflict');
                $terminalCompletion=$lifecycle[count($lifecycle)-1];
                if((string)($terminalCompletion->to_state??'')!=='completed')throw new \InvalidArgumentException('completion_event_missing');
                $completionEventId=(int)$terminalCompletion->id;
                $effective=CanonicalLessonDeliveryValidator::effective($outcomes);
                $effectiveProfile=$effective?CanonicalLessonDeliveryValidator::profile((string)$effective->outcome_code,$effective->cause_code===null?null:(string)$effective->cause_code):null;
                if($effective&&$effectiveProfile&&(string)$effectiveProfile['remedy_class']==='academy_obligation')throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
                if($effective&&(string)$effective->outcome_code==='review_required')throw new \InvalidArgumentException('already_disputed');
                $version=$this->applicableVersionFor($effective,$versions);
                $this->assertOccurrenceEnded($version,$now);
                if($effective){
                    $this->repository->supersede((int)$effective->id,$now,null);
                    do_action('dzn_phase_2a2o_after_outcome_supersede',$operation,$lessonId);
                }
                $outcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,$completionEventId,$now,$actor);
                if($effective)$this->repository->setSuccessor((int)$effective->id,$outcomeId);
                do_action('dzn_phase_2a2o_after_outcome_insert',$operation,$lessonId);
                $this->insertCommand($digest,$payload,$operation,$facts,$effective?(int)$effective->id:null,'disputed',$outcomeId,$now,$actor);
                do_action('dzn_phase_2a2o_after_command_insert',$operation,$lessonId);
                return array('lesson_id'=>(int)$lesson->id,'outcome_id'=>$outcomeId,'superseded_outcome_id'=>$effective?(int)$effective->id:null,'disputed'=>true,'created'=>true,'operation'=>$operation);
            }

            if(!in_array($state,self::CORRECTABLE_STATES,true))throw new \InvalidArgumentException('lesson_not_delivery_recordable');
            $effective=CanonicalLessonDeliveryValidator::effective($outcomes);
            if(!$effective||(int)$effective->id!==$expectedOutcomeId)throw new \InvalidArgumentException('stale_delivery_outcome');
            $reconciled=$effective->reconciles_completion_event_id===null?null:(int)$effective->reconciles_completion_event_id;
            if($state==='completed'&&CanonicalLessonDeliveryValidator::blocksCompletion((string)$intent['outcome_code'])&&$reconciled===null)throw new \InvalidArgumentException('lesson_completed_reconciliation_required');
            // Preserve the original O-D8 refusal for an academy non-delivery. Only a disputed
            // completion (review_required) may be resolved into verified delivery below.
            if($reconciled!==null&&(string)$effective->outcome_code==='teacher_non_delivery'&&$profile['remedy_class']!=='academy_obligation')throw new \InvalidArgumentException('completion_reconciliation_cannot_be_undone');
            if((string)CanonicalLessonDeliveryValidator::profile((string)$effective->outcome_code,$effective->cause_code===null?null:(string)$effective->cause_code)['remedy_class']==='academy_obligation'&&$profile['remedy_class']!=='academy_obligation')throw new \InvalidArgumentException('academy_obligation_cannot_be_removed');
            // A later verified delivery resolves a disputed completion; the historical review
            // outcome stays append-only, while the new fact no longer contradicts completion.
            // A reconciled academy non-delivery remains protected by the existing
            // completion_reconciliation_cannot_be_undone / academy_obligation_cannot_be_removed
            // rule, so it can never be converted into a payable verified delivery in place.
            if($reconciled!==null&&!CanonicalLessonDeliveryValidator::blocksCompletion((string)$intent['outcome_code']))$reconciled=null;
            $version=$this->applicableVersionFor($effective,$versions);
            $this->repository->supersede((int)$effective->id,$now,null);
            do_action('dzn_phase_2a2o_after_outcome_supersede',$operation,$lessonId);
            $outcomeId=$this->insertOutcome($lesson,$profile,$version,$facts,$reconciled,$now,$actor);
            $this->repository->setSuccessor((int)$effective->id,$outcomeId);
            do_action('dzn_phase_2a2o_after_outcome_insert',$operation,$lessonId);
            if($profile['remedy_class']==='academy_obligation')$this->oweAcademyOccurrence($lessonId,$outcomeId,$reconciled,$facts);
            $this->insertCommand($digest,$payload,$operation,$facts,(int)$effective->id,'corrected',$outcomeId,$now,$actor);
            do_action('dzn_phase_2a2o_after_command_insert',$operation,$lessonId);
            return array('lesson_id'=>(int)$lesson->id,'outcome_id'=>$outcomeId,'superseded_outcome_id'=>(int)$effective->id,'created'=>true,'operation'=>$operation);
        });
    }

    private function execute(string $operation,int $lessonId,array $intent,string $rawKey,callable $work):array{
        $digest=CanonicalLessonDeliveryIdempotency::key($rawKey);
        $facts=null;$payload=null;
        $this->repository->begin();
        try{
            $result=$work($digest,$facts,$payload);
            $this->repository->commit();
        }catch(\Throwable$e){
            $this->repository->rollback();
            if(is_array($facts)&&is_string($payload)&&$this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest))){
                $result=$this->replay($winner,$payload,$operation,$lessonId,$facts,$intent);
            }else{
                throw $e;
            }
        }
        // The delivery outcome is the fact; payability is derived from it. Each outcome change appends
        // its own evaluation through the existing append-only Finance command, after this authority's
        // own transaction has committed, so a Finance refusal can never reverse canonical delivery.
        $this->rederivePayability($result);
        return $result;
    }

    /** Post-commit re-derivation of payability; failures are recorded durably and never reverse delivery. */
    private function rederivePayability(array $result):void{
        $lessonId=(int)($result['lesson_id']??0);
        $outcomeId=(int)($result['outcome_id']??0);
        if($lessonId<1||$outcomeId<1)return;
        try{
            ($this->propagation??=new DeliveryFinancePropagationService($this->payability))->propagate($lessonId,$outcomeId,true);
        }catch(\Throwable$error){
            // Statement blockers persist their own Finance exception inside the refusing command;
            // every other failure is recorded by the propagation service. Canonical delivery truth
            // is never rolled back for a Finance blocker.
            error_log('[Delnavazan finance] payability re-derivation after a delivery change failed for lesson '.$lessonId.': '.$error->getMessage());
            if(function_exists('do_action'))do_action('dzn_canonical_delivery_payability_rederive_failed',$lessonId,$outcomeId,get_class($error));
        }
    }

    /** Caller intent; every value here is replay-stable and provider-neutral. */
    private function intent(array $input):array{
        $code=(string)($input['outcome_code']??'');
        $cause=$input['cause_code']??null;
        $cause=$cause===null||$cause===''?null:trim((string)$cause);
        if($code==='cancelled'){
            if($cause===null||!in_array($cause,CanonicalLessonDeliveryValidator::causes(),true))throw new \InvalidArgumentException('delivery_cause_code_invalid');
        }elseif($cause!==null){
            throw new \InvalidArgumentException('delivery_cause_code_invalid');
        }
        if(!CanonicalLessonDeliveryValidator::profile($code,$cause))throw new \InvalidArgumentException('Controlled delivery outcome code required');
        $reason=Normalizer::text($input['reason_code']??null,64,true);
        if(!preg_match('/^[a-z0-9_]+$/D',(string)$reason))throw new \InvalidArgumentException('Controlled reason code required');
        $channel=(string)($input['evidence_channel']??'');
        if(!in_array($channel,self::CHANNELS,true))throw new \InvalidArgumentException('Controlled evidence channel required');
        $at=(string)($input['evidence_at']??'');
        if(!CanonicalLessonDeliveryValidator::utc($at)||$at>gmdate('Y-m-d H:i:s'))throw new \InvalidArgumentException('Valid past-or-present UTC evidence time required');
        return array(
            'outcome_code'=>$code,
            'cause_code'=>$cause,
            'reason_code'=>$reason,
            'evidence_channel'=>$channel,
            'evidence_reference_digest'=>CanonicalLessonDeliveryIdempotency::evidence((string)($input['evidence_reference']??'')),
            'evidence_at'=>$at,
        );
    }

    /** Identity plus caller intent; resolved policy facts never enter the payload digest. */
    private function facts(string $operation,object $lesson,int $expectedOutcomeId,array $intent):array{
        return array(
            'domain'=>self::DOMAIN,
            'operation'=>$operation,
            'lesson_id'=>(int)$lesson->id,
            'enrolment_id'=>(int)$lesson->enrolment_id,
            'term_id'=>(int)$lesson->term_id,
            'teacher_id'=>(int)$lesson->teacher_id,
            'expected_lesson_state'=>$intent['expected_lesson_state'],
            'expected_outcome_id'=>$operation==='correct_outcome'?$expectedOutcomeId:null,
            'outcome_code'=>(string)$intent['outcome_code'],
            'cause_code'=>$intent['cause_code']===null?null:(string)$intent['cause_code'],
            'reason_code'=>(string)$intent['reason_code'],
            'evidence_channel'=>(string)$intent['evidence_channel'],
            'evidence_reference_digest'=>(string)$intent['evidence_reference_digest'],
            'evidence_at'=>(string)$intent['evidence_at'],
        );
    }

    /** @return array{0:object,1:?object,2:?object,3:array,4:array,5:array,6:?object} */
    private function lockAggregate(int $lessonId,string $operation):array{
        $hint=$this->lessons->lesson($lessonId);
        if(!$hint||(string)($hint->record_model??'')!=='canonical_term_lesson_v1')throw new \InvalidArgumentException('canonical_lesson_required');
        $enrolmentHint=$this->lessons->enrolment((int)$hint->enrolment_id);
        if(!$enrolmentHint)throw new \InvalidArgumentException('canonical_enrolment_required');
        $this->lessons->lockRoot($enrolmentHint);
        $enrolment=$this->lessons->enrolment((int)$hint->enrolment_id,true);
        $term=$this->lessons->term((int)$hint->term_id,true);
        $lesson=$this->lessons->lesson($lessonId,true);
        $lifecycle=$this->lessons->events($lessonId,true);
        $versions=$this->schedules->versionsForLesson($lessonId,true);
        $scheduleEvents=$this->schedules->eventsForLesson($lessonId,true);
        $outcomes=$this->repository->outcomesForLesson($lessonId,true);
        $commands=$this->repository->commandsForLesson($lessonId,true);
        $obligations=(new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAcademyObligationRepository())->forLesson($lessonId,true);
        do_action('dzn_phase_2a2o_delivery_locks_held',$operation,$lessonId);
        if(!$lesson||!CanonicalLessonAuthorityValidator::valid($lesson,$lifecycle,$this->lessons,true))throw new \InvalidArgumentException('canonical_lesson_integrity_conflict');
        $assignment=$this->lessons->assignmentById((int)$lesson->teacher_assignment_id,true);
        if(!CanonicalLessonScheduleValidator::valid($lesson,$versions,$scheduleEvents,$assignment))throw new \InvalidArgumentException('canonical_schedule_integrity_conflict');
        if(!CanonicalLessonDeliveryValidator::valid($lesson,$outcomes,$commands,$obligations,$versions,$lifecycle,$assignment))throw new \InvalidArgumentException('canonical_delivery_integrity_conflict');
        return array($lesson,$enrolment,$term,$versions,$outcomes,$lifecycle,$assignment);
    }

    /** The exact canonical schedule version that governs the occurrence being recorded. */
    private function applicableVersionFor(?object $effective,array $versions):object{
        if(!$versions)throw new \InvalidArgumentException('schedule_required_for_delivery_outcome');
        $latest=$versions[count($versions)-1];
        if($effective&&(int)$effective->schedule_version_id!==(int)$latest->id)throw new \InvalidArgumentException('canonical_delivery_integrity_conflict');
        return $latest;
    }

    /**
     * A final delivery/no-show fact may only become effective after the governing occurrence has
     * ended. The Teacher capacity buffer is deliberately NOT the waiting period.
     */
    private function assertOccurrenceEnded(object $version,string $now):void{
        if((string)$version->starts_at_utc>$now)throw new \InvalidArgumentException('occurrence_not_started');
        if((string)$version->ends_at_utc>$now)throw new \InvalidArgumentException('occurrence_not_ended');
    }

    /** Establish the academy-owed occurrence for an effective non-delivery fact (O-D4/O-D8). */
    private function oweAcademyOccurrence(int $lessonId,int $outcomeId,?int $sourceEventId,array $facts):void{
        $kind=(string)($facts['outcome_code']??'')==='cancelled'?'cancelled_outcome':'teacher_non_delivery';
        (new CanonicalAcademyObligationService())->owe($lessonId,$kind,$outcomeId,$sourceEventId,array(
            'reason_code'=>(string)$facts['reason_code'],
            'evidence_channel'=>(string)$facts['evidence_channel'],
            'evidence_reference_digest'=>(string)$facts['evidence_reference_digest'],
            'evidence_at'=>(string)$facts['evidence_at'],
        ));
        do_action('dzn_phase_2a2o_after_obligation_insert','academy_obligation',$lessonId);
    }

    private function insertOutcome(object $lesson,array $profile,object $version,array $facts,?int $reconcilesCompletionEventId,string $now,int $actor):int{
        return $this->repository->insertOutcome(array(
            'uid'=>Identifier::uid(),'lesson_id'=>(int)$lesson->id,
            'outcome_sequence'=>$this->repository->maxOutcomeSequence((int)$lesson->id)+1,'applicable_slot'=>1,
            'enrolment_id'=>(int)$lesson->enrolment_id,'term_id'=>(int)$lesson->term_id,
            'teacher_assignment_id'=>(int)$lesson->teacher_assignment_id,'teacher_id'=>(int)$lesson->teacher_id,
            'outcome_code'=>(string)$facts['outcome_code'],'cause_code'=>$facts['cause_code']===null?null:(string)$facts['cause_code'],
            'delivery_state'=>$profile['delivery_state'],
            'attendance_state'=>$profile['attendance_state'],'remedy_class'=>$profile['remedy_class'],
            'occurrence_attempted'=>(int)$profile['occurrence_attempted'],
            'schedule_version_id'=>(int)$version->id,
            'occurrence_starts_at_utc'=>(string)$version->starts_at_utc,'occurrence_ends_at_utc'=>(string)$version->ends_at_utc,
            'reconciles_completion_event_id'=>$reconcilesCompletionEventId,
            'reason_code'=>(string)$facts['reason_code'],'evidence_channel'=>(string)$facts['evidence_channel'],
            'evidence_reference_digest'=>(string)$facts['evidence_reference_digest'],'evidence_at'=>(string)$facts['evidence_at'],
            'superseded_at'=>null,'superseded_by_outcome_id'=>null,
            'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
        ));
    }

    private function insertCommand(string $digest,string $payload,string $operation,array $facts,?int $supersedes,string $state,int $outcomeId,string $now,int $actor):int{
        $outcome=$this->repository->outcome($outcomeId,true);
        if(!$outcome)throw new \RuntimeException('Canonical delivery outcome unavailable for command evidence');
        return $this->repository->insertCommand(array(
            'uid'=>Identifier::uid(),'command_domain'=>self::DOMAIN,'operation'=>$operation,
            'command_key_digest'=>$digest,'command_payload_digest'=>$payload,
            'lesson_id'=>(int)$facts['lesson_id'],'enrolment_id'=>(int)$facts['enrolment_id'],'term_id'=>(int)$facts['term_id'],'teacher_id'=>(int)$facts['teacher_id'],
            'expected_lesson_state'=>$facts['expected_lesson_state'],
            'expected_outcome_id'=>$facts['expected_outcome_id'],
            'schedule_version_id'=>(int)$outcome->schedule_version_id,
            'reconciles_completion_event_id'=>$outcome->reconciles_completion_event_id===null?null:(int)$outcome->reconciles_completion_event_id,
            'outcome_code'=>(string)$facts['outcome_code'],
            'cause_code'=>$facts['cause_code']===null?null:(string)$facts['cause_code'],
            'delivery_state'=>(string)CanonicalLessonDeliveryValidator::profile((string)$facts['outcome_code'],$facts['cause_code']??null)['delivery_state'],
            'attendance_state'=>(string)CanonicalLessonDeliveryValidator::profile((string)$facts['outcome_code'],$facts['cause_code']??null)['attendance_state'],
            'remedy_class'=>(string)CanonicalLessonDeliveryValidator::profile((string)$facts['outcome_code'],$facts['cause_code']??null)['remedy_class'],
            'reason_code'=>(string)$facts['reason_code'],'evidence_channel'=>(string)$facts['evidence_channel'],
            'evidence_reference_digest'=>(string)$facts['evidence_reference_digest'],'evidence_at'=>(string)$facts['evidence_at'],
            'supersedes_outcome_id'=>$supersedes,'result_outcome_id'=>$outcomeId,'result_state'=>$state,
            'created_at'=>$now,'created_by'=>$actor,
        ));
    }

    /** Replay revalidates the complete recorded intent, durable evidence and result aggregate. */
    private function replay(object $c,string $payload,string $op,int $lessonId,array $facts,array $intent):array{
        if(!hash_equals((string)$c->command_payload_digest,$payload))throw new IdempotencyConflictException('Idempotency conflict');
        if((string)$c->command_domain!==self::DOMAIN||(string)$c->operation!==$op||(int)$c->lesson_id!==$lessonId)throw new \RuntimeException('Contaminated canonical delivery command');
        if((int)$c->enrolment_id!==(int)$facts['enrolment_id']||(int)$c->term_id!==(int)$facts['term_id']||(int)$c->teacher_id!==(int)$facts['teacher_id'])throw new \RuntimeException('Contaminated canonical delivery command');
        if(self::nullableString($c->expected_lesson_state??null)!==self::nullableString($facts['expected_lesson_state']))throw new \RuntimeException('Contaminated canonical delivery command');
        if(self::nullableInt($c->expected_outcome_id??null)!==self::nullableInt($facts['expected_outcome_id']))throw new \RuntimeException('Contaminated canonical delivery command');
        foreach(array('outcome_code','cause_code','reason_code','evidence_channel','evidence_reference_digest','evidence_at')as$field){
            if(self::nullableString($c->{$field}??null)!==self::nullableString($facts[$field]??null))throw new \RuntimeException('Contaminated canonical delivery command');
        }
        $profile=CanonicalLessonDeliveryValidator::profile((string)$c->outcome_code,$facts['cause_code']??null);
        if(!$profile)throw new \RuntimeException('Contaminated canonical delivery command');
        if((string)$c->delivery_state!==$profile['delivery_state']||(string)$c->attendance_state!==$profile['attendance_state']||(string)$c->remedy_class!==$profile['remedy_class'])throw new \RuntimeException('Contaminated canonical delivery command');
        $outcomeId=$c->result_outcome_id===null?null:(int)$c->result_outcome_id;
        if(!$outcomeId)throw new \RuntimeException('Contaminated canonical delivery result');
        $outcome=$this->repository->outcome($outcomeId);
        if(!$outcome||(int)$outcome->lesson_id!==$lessonId)throw new \RuntimeException('Contaminated canonical delivery result');
        $expectedState=match($op){'correct_outcome'=>'corrected','reconcile_completion_non_delivery'=>'reconciled','dispute_completion'=>'disputed',default=>'recorded'};
        if((string)$c->result_state!==$expectedState)throw new \RuntimeException('Contaminated canonical delivery result');
        if((int)($c->schedule_version_id??0)!==(int)$outcome->schedule_version_id)throw new \RuntimeException('Contaminated canonical delivery result');
        if(self::nullableInt($c->reconciles_completion_event_id??null)!==self::nullableInt($outcome->reconciles_completion_event_id??null))throw new \RuntimeException('Contaminated canonical delivery result');
        if((string)$outcome->outcome_code!==(string)$c->outcome_code||self::nullableString($outcome->cause_code??null)!==self::nullableString($c->cause_code??null)||(string)$outcome->reason_code!==(string)$c->reason_code)throw new \RuntimeException('Contaminated canonical delivery result');
        if((string)$outcome->evidence_channel!==(string)$c->evidence_channel||!hash_equals((string)$outcome->evidence_reference_digest,(string)$c->evidence_reference_digest))throw new \RuntimeException('Contaminated canonical delivery result');
        if((string)$outcome->recorded_at!==(string)$c->created_at)throw new \RuntimeException('Contaminated canonical delivery result');
        if($op==='correct_outcome'){
            $prior=$c->supersedes_outcome_id===null?null:(int)$c->supersedes_outcome_id;
            if(!$prior)throw new \RuntimeException('Contaminated canonical delivery result');
            $superseded=$this->repository->outcome($prior);
            if(!$superseded||(int)($superseded->superseded_by_outcome_id??0)!==$outcomeId||(int)($superseded->applicable_slot??0)!==0)throw new \RuntimeException('Contaminated canonical delivery result');
        }elseif($op==='reconcile_completion_non_delivery'){
            $completionEventId=$outcome->reconciles_completion_event_id===null?null:(int)$outcome->reconciles_completion_event_id;
            if(!$completionEventId)throw new \RuntimeException('Contaminated canonical delivery result');
            $prior=$c->supersedes_outcome_id===null?null:(int)$c->supersedes_outcome_id;
            if($prior){
                $superseded=$this->repository->outcome($prior);
                if(!$superseded||(int)($superseded->superseded_by_outcome_id??0)!==$outcomeId||(int)($superseded->applicable_slot??0)!==0)throw new \RuntimeException('Contaminated canonical delivery result');
            }
            $matched=false;
            foreach($this->lessons->events($lessonId)as$event)if((int)$event->id===$completionEventId&&(string)$event->to_state==='completed')$matched=true;
            if(!$matched)throw new \RuntimeException('Contaminated canonical delivery result');
        }elseif($op==='dispute_completion'){
            $completionEventId=$outcome->reconciles_completion_event_id===null?null:(int)$outcome->reconciles_completion_event_id;
            if(!$completionEventId||(string)$outcome->outcome_code!=='review_required')throw new \RuntimeException('Contaminated canonical delivery result');
            $prior=$c->supersedes_outcome_id===null?null:(int)$c->supersedes_outcome_id;
            if($prior){
                $superseded=$this->repository->outcome($prior);
                if(!$superseded||(int)($superseded->superseded_by_outcome_id??0)!==$outcomeId||(int)($superseded->applicable_slot??0)!==0)throw new \RuntimeException('Contaminated canonical delivery result');
            }
            $matched=false;
            foreach($this->lessons->events($lessonId)as$event)if((int)$event->id===$completionEventId&&(string)$event->to_state==='completed')$matched=true;
            if(!$matched)throw new \RuntimeException('Contaminated canonical delivery result');
        }elseif(($c->supersedes_outcome_id??null)!==null)throw new \RuntimeException('Contaminated canonical delivery command');
        if(!CanonicalLessonDeliveryValidator::validForLesson($lessonId,$this->repository,$this->schedules,$this->lessons))throw new \RuntimeException('Contaminated canonical delivery result');
        return array('lesson_id'=>$lessonId,'outcome_id'=>$outcomeId,'superseded_outcome_id'=>($c->supersedes_outcome_id??null)===null?null:(int)$c->supersedes_outcome_id,'reconciled'=>$op==='reconcile_completion_non_delivery','disputed'=>$op==='dispute_completion','created'=>false,'idempotent'=>true,'operation'=>$op);
    }

    private static function nullableInt(mixed $value):?int{return $value===null?null:(int)$value;}
    private static function nullableString(mixed $value):?string{return $value===null?null:(string)$value;}
    private function capability():void{if(!current_user_can(self::CAPABILITY))throw new \RuntimeException('Unauthorized');}
    private function actor():int{$id=get_current_user_id();if($id<1)throw new \RuntimeException('Canonical delivery actor unavailable');return$id;}
}
