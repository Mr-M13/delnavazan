<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAcademyObligationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonScheduleRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonDeliveryRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CheckoutSessionRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CommercialAuthorityRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CommercialPaymentRepository;
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Portals\PortalReadQuery;

/** Explicit canonical Lesson issuance and lifecycle; it has no schedule, attendance or provider authority. */
final class CanonicalLessonAuthorityService {
    private const CAPABILITY='dzn_manage_canonical_lessons';
    private const CHANNELS=array('staff_record','authenticated_platform','document_reference');
    public function __construct(private ?CanonicalLessonAuthorityRepository $repository=null){$this->repository??=new CanonicalLessonAuthorityRepository();}
    public function createStandard(int $termId,int $expectedAssignment,array $evidence,string $key,?int $canonicalSequence=null):array{return $this->create('standard',$termId,$expectedAssignment,null,$evidence,$key,true,$canonicalSequence);}
    public function createReplacement(int $termId,int $expectedAssignment,int $originId,array $evidence,string $key):array{return $this->create('replacement',$termId,$expectedAssignment,$originId,$evidence,$key);}
    /**
     * Issue a replacement Lesson inside a caller-owned transaction.
     *
     * The attendance-replacement acceptance workflow must create the replacement Lesson and its
     * first schedule version atomically: a crash may not leave an unscheduled replacement Lesson
     * that has already consumed the Student's allowance.
     */
    public function createReplacementWithinTransaction(int $termId,int $expectedAssignment,int $originId,array $evidence,string $key):array{return $this->create('replacement',$termId,$expectedAssignment,$originId,$evidence,$key,false);}
    /**
     * Issue the explicit academy-owed replacement Lesson inside a caller-owned transaction.
     *
     * This is a distinct provenance path from Phase-M Student replacement: it uses the
     * `owed_replacement` Lesson type and its own command operation, never the Student allowance,
     * and the caller binds it atomically to its first schedule version.
     */
    public function createOwedReplacementWithinTransaction(int $termId,int $expectedAssignment,int $originId,int $obligationId,array $evidence,string $key):array{return $this->create('owed_replacement',$termId,$expectedAssignment,$originId,$evidence,$key,false,null,$obligationId);}
    public function complete(int $lessonId,string $expectedState,array $evidence,string $key):array{return $this->transition('complete',$lessonId,$expectedState,$evidence,$key,'canonical_lesson_completed');}
    /**
     * Complete only while the exact already-recorded delivered outcome remains effective under lock
     * and, when supplied, the caller's attendance authority guard still proves the exact pin is
     * authoritative inside the same completion transaction before any lifecycle write.
     */
    public function completeDelivered(int $lessonId,string $expectedState,array $evidence,string $key,int $expectedOutcomeId,?callable $attendanceGuard=null):array{
        if($expectedOutcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
        return $this->transition('complete',$lessonId,$expectedState,$evidence,$key,'canonical_lesson_completed',static function(int $id,object $lesson,array $history)use($expectedOutcomeId,$attendanceGuard):void{
            $effective=(new CanonicalLessonDeliveryGuard())->effective($id,true);
            if(!$effective||(int)$effective->id!==$expectedOutcomeId||(string)$effective->outcome_code!=='delivered')throw new \InvalidArgumentException('attendance_settlement_review_required');
            if($attendanceGuard!==null)$attendanceGuard($id,$lesson,$history);
        });
    }
    /** Teacher-owned completion after an authenticated delivered-confirmation fact. */
    public function completeTeacherConfirmedDelivery(int $lessonId,int $teacherId,string $expectedState,array $evidence,string $key):array{
        if(!current_user_can('dzn_submit_own_delivery_claim'))throw new \RuntimeException('Unauthorized');
        return $this->transition('complete',$lessonId,$expectedState,$evidence,$key,'canonical_lesson_completed',null,$teacherId);
    }
    /**
     * Interim completion policy: complete an ended occurrence from silence only after the policy
     * guard has proved that no outcome, review, conflict or unresolved report exists.
     *
     * The lifecycle event carries the distinct `canonical_lesson_presumed_completed` reason so a
     * presumed completion is never mistaken for verified attendance or automatically paid.
     */
    public function presume(int $lessonId,string $expectedState,array $evidence,string $key):array{
        return $this->transition('complete',$lessonId,$expectedState,$evidence,$key,'canonical_lesson_presumed_completed',static function(int $id,object $lesson,array $history):void{
            (new CanonicalLessonCompletionPolicy())->assertPresumable($id,$lesson,$history);
        });
    }
    public function cancel(int $lessonId,string $expectedState,array $evidence,string $key):array{return $this->transition('cancel',$lessonId,$expectedState,$evidence,$key,null);}
    /**
     * Cancel one canonical Lesson inside a caller-owned transaction.
     *
     * The caller owns the transaction, commit and rollback; this method never begins one. The
     * Academy class cancellation command uses it so the schedule release and the lesson
     * cancellation are one durable fact.
     */
    public function cancelWithinTransaction(int $lessonId,string $expectedState,array $evidence,string $key):array{return $this->transition('cancel',$lessonId,$expectedState,$evidence,$key,null,null,null,false);}
    private function create(string $type,int $termId,int $expectedAssignment,?int $originId,array $evidence,string $rawKey,bool $ownTransaction=true,?int $canonicalSequence=null,?int $owedObligationId=null):array{
        $this->cap();$actor=$this->actor();if($termId<1||$expectedAssignment<1)throw new \InvalidArgumentException('Canonical Term and expected Teacher Assignment required');if(in_array($type,array('replacement','owed_replacement'),true)&&(!$originId||$originId<1))throw new \InvalidArgumentException('Replacement origin required');if($type==='standard'&&$originId!==null)throw new \InvalidArgumentException('Standard Lesson has no replacement origin');if($type==='owed_replacement'&&(!$owedObligationId||$owedObligationId<1))throw new \InvalidArgumentException('academy_obligation_required');$hint=$this->repository->term($termId);if(!$hint||$hint->record_model!=='canonical_enrolment_term_v1')throw new \InvalidArgumentException('canonical_term_required');$proofReason=$type==='replacement'?'canonical_replacement_issued':($type==='owed_replacement'?CanonicalOwedReplacementValidator::EVENT_REASON:'canonical_standard_issued');$proof=$this->evidence($proofReason,$evidence);$facts=array('term_id'=>$termId,'expected_teacher_assignment_id'=>$expectedAssignment,'classification'=>$type,'replacement_origin_lesson_id'=>$originId)+($type==='owed_replacement'?array('academy_obligation_id'=>$owedObligationId):array())+$proof;
        return $this->execute('create_'.$type,(int)$hint->enrolment_id,$termId,$facts,$rawKey,function($digest,$payload)use($type,$termId,$expectedAssignment,$originId,$proof,$actor,$facts,$canonicalSequence,$owedObligationId){$termHint=$this->repository->term($termId);if(!$termHint)throw new \InvalidArgumentException('canonical_term_required');$enrolmentId=(int)$termHint->enrolment_id;$enrolmentHint=$this->repository->enrolment($enrolmentId);if(!$enrolmentHint)throw new \InvalidArgumentException('canonical_enrolment_required');$this->repository->lockRoot($enrolmentHint);$e=$this->repository->enrolment($enrolmentId,true);$term=$this->repository->term($termId,true);$lessons=$this->repository->lessons($termId,true);$this->validLessons($lessons);do_action('dzn_phase_2a2m_lesson_locks_held','create_'.$type,$enrolmentId,$termId);if($winner=$this->repository->command($digest))return $this->replay($winner,$payload,'create_'.$type,$enrolmentId,$termId,$facts);$this->valid($e,$term);$assignmentHint=$this->repository->assignment($enrolmentId,false);if(!$assignmentHint||(int)$assignmentHint->id!==$expectedAssignment||(string)$assignmentHint->state!=='assigned')throw new \InvalidArgumentException('stale_teacher_assignment');$teacher=$this->repository->teacher((int)$assignmentHint->teacher_id);if(!$teacher||$teacher->archived_at!==null)throw new \InvalidArgumentException('teacher_not_available');$assignment=$this->repository->assignment($enrolmentId,true);if(!$assignment||(int)$assignment->id!==$expectedAssignment||(int)$assignment->teacher_id!==(int)$assignmentHint->teacher_id||(string)$assignment->state!=='assigned')throw new \InvalidArgumentException('stale_teacher_assignment');do_action('dzn_phase_2a2m_lesson_authority_locks_held','create_'.$type,$enrolmentId,$termId,(int)$assignment->id,(int)$assignment->teacher_id);$allocation=(int)$term->lesson_allocation;$funded=CommercialTermFundingService::standardAllowance((int)$term->id);$maximum=$funded===null?$allocation:min($allocation,$funded);if($type==='standard'&&count(array_filter($lessons,fn($l)=>$l->lesson_type==='standard'))>=$maximum)throw new \InvalidArgumentException(($funded!==null&&$funded<$allocation)?'standard_funding_exhausted':'standard_allocation_exhausted');if($type==='replacement'){$origin=$this->repository->lesson($originId,true);if(!$origin||$origin->record_model!=='canonical_term_lesson_v1'||$origin->lesson_type!=='standard'||(int)$origin->term_id!==$termId||!$this->eligible($origin))throw new \InvalidArgumentException('replacement_origin_not_eligible');foreach($lessons as$l)if((int)$l->canonical_replacement_origin_lesson_id===$originId)throw new \InvalidArgumentException('replacement_origin_already_claimed');if(count(array_filter($lessons,fn($l)=>$l->lesson_type==='replacement'))>=(int)$term->replacement_allowance)throw new \InvalidArgumentException('replacement_allocation_exhausted');}
            if($type==='owed_replacement'){$origin=$this->repository->lesson($originId,true);if(!$origin||$origin->record_model!=='canonical_term_lesson_v1'||!in_array((string)$origin->lesson_type,array('standard','replacement',CanonicalOwedReplacementValidator::LESSON_TYPE),true)||(int)$origin->term_id!==$termId)throw new \InvalidArgumentException('owed_replacement_origin_not_eligible');if($this->repository->replacementByOrigin($originId,true))throw new \InvalidArgumentException('owed_replacement_already_issued');$originEvents=$this->repository->events($originId,true);$originObligations=PortalReadQuery::guard(fn()=>(new CanonicalAcademyObligationRepository())->forLesson($originId,true));$originOutcomes=PortalReadQuery::guard(fn()=>(new CanonicalLessonDeliveryRepository())->outcomesForLesson($originId,true));if(!CanonicalAcademyObligationValidator::valid($origin,$originObligations,$originOutcomes,$originEvents,$this->repository))throw new \InvalidArgumentException('canonical_obligation_integrity_conflict');$matchedObligation=null;foreach($originObligations as$obligation)if((int)$obligation->id===$owedObligationId)$matchedObligation=$obligation;if(!$matchedObligation||(string)$matchedObligation->state!=='owed')throw new \InvalidArgumentException('academy_obligation_required');}
            $now=gmdate('Y-m-d H:i:s');$sequence=($canonicalSequence!==null&&$canonicalSequence>=1)?$canonicalSequence:count($lessons)+1;$id=$this->repository->insertLesson(array('uid'=>Identifier::uid(),'reference_code'=>null,'student_id'=>(int)$e->student_id,'teacher_id'=>(int)$teacher->id,'course_id'=>(int)$e->course_id,'enrolment_id'=>$enrolmentId,'term_id'=>$termId,'lesson_type'=>$type,'status'=>'canonical','sequence_number'=>null,'current_schedule_version_id'=>null,'replacement_for_lesson_id'=>null,'created_at'=>$now,'updated_at'=>$now,'created_by'=>$actor,'updated_by'=>$actor,'archived_at'=>null,'archived_by'=>null,'record_model'=>'canonical_term_lesson_v1','lifecycle_state'=>'authorised','canonical_sequence'=>$sequence,'teacher_assignment_id'=>(int)$assignment->id,'canonical_replacement_origin_lesson_id'=>$originId));do_action('dzn_phase_2a2m_after_lesson_insert',$type);$this->event($id,1,null,'authorised',$proof,$now,$actor);do_action('dzn_phase_2a2m_after_lifecycle_event_insert',$type);$this->command($digest,$payload,'create_'.$type,$enrolmentId,$termId,$expectedAssignment,null,null,$originId,$id,'authorised',$now,$actor);do_action('dzn_phase_2a2m_after_command_insert',$type);return array('lesson_id'=>$id,'created'=>true,'operation'=>'create_'.$type);},$ownTransaction);
    }
    private function transition(string $operation,int $lessonId,string $expected,array $evidence,string $key,?string $reasonOverride=null,?callable $guard=null,?int $teacherId=null,bool $ownTransaction=true):array{
        if(null===$teacherId)$this->cap();elseif(!current_user_can('dzn_submit_own_delivery_claim'))throw new \RuntimeException('Unauthorized');
        $actor=$this->actor();
        if($expected!=='authorised')throw new \InvalidArgumentException('transition_not_allowed');
        $hint=$this->repository->lesson($lessonId);
        if(!$hint||$hint->record_model!=='canonical_term_lesson_v1')throw new \InvalidArgumentException('canonical_lesson_required');
        if(null!==$teacherId&&(int)$hint->teacher_id!==$teacherId)throw new \InvalidArgumentException('portal_object_not_owned');
        $reason=$operation==='cancel'
            ?(($evidence['reason_code']??'')==='attested_non_delivery'?'canonical_lesson_cancelled_replacement_eligible':(($evidence['reason_code']??'')==='academy_unavailable'?'canonical_lesson_cancelled_academy_unavailable':'canonical_lesson_cancelled'))
            :($reasonOverride??'canonical_lesson_completed');
        $proof=$this->evidence($reason,$evidence);
        $facts=array('lesson_id'=>$lessonId,'expected_state'=>$expected,'target_state'=>$operation==='complete'?'completed':'cancelled')+$proof;
        return $this->execute($operation,(int)$hint->enrolment_id,(int)$hint->term_id,$facts,$key,function($digest,$payload)use($operation,$lessonId,$expected,$proof,$facts,$actor,$hint,$guard,$teacherId,$reason){
            $enrolmentHint=$this->repository->enrolment((int)$hint->enrolment_id);
            if(!$enrolmentHint)throw new \InvalidArgumentException('canonical_enrolment_required');
            // Cancelling a lesson shrinks the fundable count, so it must respect the same direct-Term
            // payment window a schedule release does. The guard holds the commercial account root
            // BEFORE the enrolment-chain lock (lock-order invariant).
            if($operation==='cancel')$this->assertDirectTermCancellationClosed((int)$hint->term_id,(int)$hint->enrolment_id,$actor);
            $this->repository->lockRoot($enrolmentHint);
            $e=$this->repository->enrolment((int)$hint->enrolment_id,true);
            $t=$this->repository->term((int)$hint->term_id,true);
            $l=$this->repository->lesson($lessonId,true);
            if(null!==$teacherId&&(!$l||(int)$l->teacher_id!==$teacherId))throw new \InvalidArgumentException('portal_object_not_owned');
            if($winner=$this->repository->command($digest))return $this->replay($winner,$payload,$operation,(int)$hint->enrolment_id,(int)$hint->term_id,$facts);
            // A fully validated committed replay returns above before any fresh-write guard runs.
            if($operation==='cancel'&&$l&&(string)($l->lesson_type??'')===CanonicalOwedReplacementValidator::LESSON_TYPE&&$reason!=='canonical_lesson_cancelled_academy_unavailable')throw new \InvalidArgumentException('owed_replacement_reschedule_required');
            if($operation==='complete')(new CanonicalLessonDeliveryGuard())->assertCompletable($lessonId);
            if($operation==='cancel'&&in_array($reason,array('canonical_lesson_cancelled_replacement_eligible','canonical_lesson_cancelled_academy_unavailable'),true))(new CanonicalLessonDeliveryGuard())->assertAdvanceCancellationAllowed($lessonId);
            $this->validTransitionContext($e,$t);
            if(!$l||(string)$l->lifecycle_state!==$expected)throw new \InvalidArgumentException('stale_lesson_state');
            $history=$this->repository->events($lessonId,true);
            if(!CanonicalLessonAuthorityValidator::valid($l,$history))throw new \InvalidArgumentException('canonical_lesson_integrity_conflict');
            // The presumption guard runs under the same enrolment-root and Lesson locks as the
            // transition, so a report or conflicting outcome cannot be inserted between proof and
            // completion.
            if($guard!==null)$guard($lessonId,$l,$history);
            // DZN-BCP-001: no administrator or direct authority completion may create a completion
            // or remuneration consequence for a protected occurrence while suspension is active.
            if($operation==='complete'&&$l){
                $applicable=null;
                foreach((new CanonicalLessonScheduleRepository())->versionsForLesson($lessonId,true)as$candidate)if((int)($candidate->applicable_slot??0)===1){$applicable=$candidate;break;}
                if($applicable&&EmergencySuspensionService::occurrenceSuspended((int)$l->teacher_id,(string)$applicable->starts_at_utc,(string)$applicable->ends_at_utc))throw new \InvalidArgumentException('lesson_suspended_under_bcp_001');
            }
            $now=gmdate('Y-m-d H:i:s');
            $to=$operation==='complete'?'completed':'cancelled';
            $this->repository->transition($l,$expected,$to,$now,$actor);
            do_action('dzn_phase_2a2m_after_lesson_transition',$operation,$lessonId);
            $this->event($lessonId,count($this->repository->events($lessonId,true))+1,$expected,$to,$proof,$now,$actor);
            do_action('dzn_phase_2a2m_after_lifecycle_event_insert',$operation);
            $this->command($digest,$payload,$operation,(int)$hint->enrolment_id,(int)$hint->term_id,null,$lessonId,$expected,null,$lessonId,$to,$now,$actor);
            do_action('dzn_phase_2a2m_after_command_insert',$operation);
            return array('lesson_id'=>$lessonId,'created'=>false,'operation'=>$operation);
        },$ownTransaction);
    }
    /**
     * A direct-Term offer funds a fixed 12-session schedule. While the Student can still collect
     * payment (an open or creating checkout session, a paid completion awaiting settlement, or a
     * settled-but-unfunded Term), a lesson may not be cancelled: dropping it would shrink the
     * fundable count to 11 and the activation worker would refuse the already-paid Term. The check
     * mirrors CanonicalLessonScheduleService::assertDirectTermCheckoutClosed under the same
     * commercial account root, so cancellation and checkout cannot race past each other.
     */
    private function assertDirectTermCancellationClosed(int $termId,int $enrolmentId,int $actor):void{
        $authority=new CommercialAuthorityRepository();
        $enrolment=$authority->enrolment($enrolmentId,false);
        if(!$enrolment||!CanonicalEnrolmentLifecycleValidator::isDirect($enrolment))return;
        $authority->lockAccountRoot((int)$enrolment->student_id,$actor);
        $offers=$authority->offersForTerm($termId);
        if(!$offers)return;
        $sessions=new CheckoutSessionRepository();
        $payments=new CommercialPaymentRepository();
        foreach($offers as $offer){
            if((string)$offer->source_kind!=='direct_term')continue;
            if(!in_array((string)$offer->state,array('issued','accepted'),true))continue;
            if((string)$offer->state==='accepted'&&$authority->fundingPlanForTerm($termId,false))continue;
            if((string)$offer->state==='accepted')throw new \InvalidArgumentException('direct_term_checkout_open');
            foreach($authority->obligationsForOffer((int)$offer->id) as $obligation){
                $latest=$sessions->latestForObligation((int)$obligation->id,false);
                if($latest&&in_array((string)$latest->state,array('creating','open'),true))throw new \InvalidArgumentException('direct_term_checkout_open');
                if($latest&&(string)$latest->state==='completed'&&!$payments->settlementForObligation((int)$obligation->id,false))throw new \InvalidArgumentException('direct_term_checkout_open');
            }
        }
    }
    private function execute(string $operation,int $enrolmentId,int $termId,array $facts,string $raw,callable $work,bool $ownTransaction=true):array{$digest=CanonicalLessonIdempotency::key($raw);$payload=CanonicalLessonIdempotency::payload(array('domain'=>'canonical_lesson_v1','operation'=>$operation,'enrolment_id'=>$enrolmentId,'term_id'=>$termId,'facts'=>$facts));if(!$ownTransaction)return $work($digest,$payload);$this->repository->begin();try{$r=$work($digest,$payload);$this->repository->commit();return$r;}catch(\Throwable$e){$this->repository->rollback();if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload,$operation,$enrolmentId,$termId,$facts);throw$e;}}
    /**
     * Replay revalidates the complete recorded intent, the durable result evidence and the
     * result aggregate itself. A corrupted command, result or history may never replay as success.
     */
    private function replay(object $c,string $payload,string $op,int $enrolment,int $term,array $facts):array{
        if(!hash_equals((string)$c->command_payload_digest,$payload))throw new IdempotencyConflictException('Idempotency conflict');
        if((string)$c->command_domain!=='canonical_lesson_v1'||(string)$c->operation!==$op||(int)$c->enrolment_id!==$enrolment||(int)$c->term_id!==$term)throw new \RuntimeException('Contaminated canonical Lesson command');
        $creating=in_array($op,array('create_standard','create_replacement','create_owed_replacement'),true);
        $target=$creating?'authorised':(string)($facts['target_state']??'');
        $expectedAssignment=$creating?(int)($facts['expected_teacher_assignment_id']??0):null;
        $expectedLesson=$creating?null:(int)($facts['lesson_id']??0);
        $expectedFrom=$creating?null:(string)($facts['expected_state']??'');
        $expectedOrigin=in_array($op,array('create_replacement','create_owed_replacement'),true)?(int)($facts['replacement_origin_lesson_id']??0):null;
        $expectedType=$op==='create_standard'?'standard':($op==='create_replacement'?'replacement':CanonicalOwedReplacementValidator::LESSON_TYPE);
        if($op==='create_owed_replacement'&&(int)($facts['academy_obligation_id']??0)<1)throw new \RuntimeException('Contaminated canonical Lesson command');
        if(!in_array($target,array('authorised','completed','cancelled'),true)||($expectedAssignment!==null&&$expectedAssignment<1)||($expectedLesson!==null&&$expectedLesson<1)||($expectedFrom!==null&&$expectedFrom!=='authorised')||($expectedOrigin!==null&&$expectedOrigin<1))throw new \RuntimeException('Contaminated canonical Lesson command');
        if(self::nullableInt($c->expected_teacher_assignment_id)!==$expectedAssignment||self::nullableInt($c->expected_lesson_id)!==$expectedLesson||self::nullableInt($c->replacement_origin_lesson_id)!==$expectedOrigin||self::nullableString($c->expected_from_state)!==$expectedFrom||(string)$c->result_state!==$target)throw new \RuntimeException('Contaminated canonical Lesson command');
        $resultId=self::nullableInt($c->result_lesson_id);
        if(!$resultId||$resultId<1)throw new \RuntimeException('Contaminated canonical Lesson result');
        $lesson=$this->repository->lesson($resultId);
        if(!$lesson||$lesson->record_model!=='canonical_term_lesson_v1')throw new \RuntimeException('Contaminated canonical Lesson result');
        $history=$this->repository->events($resultId);
        if(!CanonicalLessonAuthorityValidator::valid($lesson,$history,$this->repository))throw new \RuntimeException('Contaminated canonical Lesson result');
        if($creating){
            if((int)$lesson->id!==$resultId||(int)$lesson->term_id!==$term||(int)$lesson->enrolment_id!==$enrolment||(string)$lesson->lesson_type!==$expectedType||(int)$lesson->teacher_assignment_id!==$expectedAssignment)throw new \RuntimeException('Contaminated canonical Lesson result');
            if($expectedOrigin!==null&&(int)$lesson->canonical_replacement_origin_lesson_id!==$expectedOrigin)throw new \RuntimeException('Contaminated canonical Lesson result');
        }elseif($resultId!==$expectedLesson||(string)$lesson->lifecycle_state!==$target)throw new \RuntimeException('Contaminated canonical Lesson result');
        $edge=$creating?array(null,'authorised'):array($expectedFrom,$target);
        if(!self::replayEvidence($history,(string)($facts['reason']??''),(string)($facts['channel']??''),(string)($facts['digest']??''),(string)($c->created_at??''),$edge))throw new \RuntimeException('Contaminated canonical Lesson result');
        return array('lesson_id'=>$resultId,'created'=>false,'operation'=>$op,'idempotent'=>true);
    }

    /** A successful replay requires the durable lifecycle evidence the command recorded. */
    private static function replayEvidence(array $events,string $reason,string $channel,string $digest,string $recordedAt,array $edge):bool{
        if($reason===''||$channel===''||$digest===''||$recordedAt==='')return false;
        foreach($events as$event){
            if(self::nullableString($event->from_state??null)!==$edge[0])continue;
            if((string)($event->to_state??'')!==(string)$edge[1])continue;
            if((string)($event->reason_code??'')!==$reason)continue;
            if((string)($event->evidence_channel??'')!==$channel)continue;
            if((string)($event->recorded_at??'')!==$recordedAt)continue;
            if(!hash_equals((string)($event->evidence_reference_digest??''),$digest))continue;
            return true;
        }
        return false;
    }

    private static function nullableInt(mixed $value):?int{return $value===null?null:(int)$value;}
    private static function nullableString(mixed $value):?string{return $value===null?null:(string)$value;}
    private function valid(?object $e,?object $t):void{if(!$e||$e->record_model!=='canonical_student_course_v1'||$e->lifecycle_state!=='current'||(int)$e->applicable_slot!==1||$e->archived_at!==null)throw new \InvalidArgumentException('enrolment_not_current');if(!$t||$t->record_model!=='canonical_enrolment_term_v1'||$t->lifecycle_state!=='current'||(int)$t->applicable_slot!==1||$t->archived_at!==null||(int)$t->enrolment_id!==(int)$e->id)throw new \InvalidArgumentException('term_not_current');}
    private function validTransitionContext(?object $e,?object $t):void{if(!$e||$e->record_model!=='canonical_student_course_v1'||!in_array((string)$e->lifecycle_state,array('current','paused'),true)||(int)$e->applicable_slot!==1||$e->archived_at!==null)throw new \InvalidArgumentException('enrolment_not_lesson_terminalisable');if(!$t||$t->record_model!=='canonical_enrolment_term_v1'||$t->lifecycle_state!=='current'||(int)$t->applicable_slot!==1||$t->archived_at!==null||(int)$t->enrolment_id!==(int)$e->id)throw new \InvalidArgumentException('term_not_current');}
    private function validLessons(array $lessons):void{foreach($lessons as$lesson){$history=$this->repository->events((int)$lesson->id,true);if(!CanonicalLessonAuthorityValidator::valid($lesson,$history,$this->repository,true))throw new \InvalidArgumentException('canonical_lesson_integrity_conflict');}}
    /** The controlled replacement rule lives in the canonical aggregate validator only. */
    private function eligible(object $origin):bool{return CanonicalLessonAuthorityValidator::replacementEligible($origin,$this->repository->events((int)$origin->id,true),$this->repository);}
    private function evidence(string $reason,array $e):array{$channel=(string)($e['evidence_channel']??'');if(!in_array($channel,self::CHANNELS,true))throw new \InvalidArgumentException('Controlled evidence channel required');$at=(string)($e['evidence_at']??'');if(!preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/D',$at)||strtotime($at.' UTC')===false||$at>gmdate('Y-m-d H:i:s'))throw new \InvalidArgumentException('Valid past-or-present UTC evidence time required');return array('reason'=>$reason,'channel'=>$channel,'digest'=>CanonicalLessonIdempotency::evidence((string)($e['evidence_reference']??'')),'at'=>$at);}
    private function event(int $id,int $sequence,?string $from,string $to,array $p,string $now,int $actor):void{$this->repository->insertEvent(array('uid'=>Identifier::uid(),'lesson_id'=>$id,'event_sequence'=>$sequence,'from_state'=>$from,'to_state'=>$to,'reason_code'=>$p['reason'],'evidence_channel'=>$p['channel'],'evidence_reference_digest'=>$p['digest'],'occurred_at'=>$p['at'],'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor));}
    private function command(string $key,string $payload,string $op,int $enrolment,int $term,?int $assignment,?int $lesson,?string $from,?int $origin,int $result,string $state,string $now,int $actor):void{$this->repository->insertCommand(array('uid'=>Identifier::uid(),'command_domain'=>'canonical_lesson_v1','operation'=>$op,'command_key_digest'=>$key,'command_payload_digest'=>$payload,'enrolment_id'=>$enrolment,'term_id'=>$term,'expected_teacher_assignment_id'=>$assignment,'expected_lesson_id'=>$lesson,'expected_from_state'=>$from,'replacement_origin_lesson_id'=>$origin,'result_lesson_id'=>$result,'result_state'=>$state,'created_at'=>$now,'created_by'=>$actor));}
    private function cap():void{if(!current_user_can(self::CAPABILITY))throw new \RuntimeException('Unauthorized');}
    private function actor():int{$id=get_current_user_id();if($id<1)throw new \RuntimeException('Canonical Lesson actor unavailable');return$id;}
}
