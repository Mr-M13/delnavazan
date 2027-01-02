<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalContinuationRepository,CanonicalLessonScheduleRepository};
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Phase 2A.2-Q post-intro continuation and pre-payment slot reservation authority.
 *
 * This service owns exactly one narrow interval of the Student journey: the post-introductory
 * continuation decision and, for a continuing decision only, a bounded temporary hold on the single
 * expected first regular class slot with the same Teacher.
 *
 * It is NOT delivery/attendance truth (Phase O), NOT completion (Lesson authority), NOT a Lesson, a
 * Lesson schedule, Teacher Availability Assent, Teacher Assignment, Term, Enrolment conversion,
 * payment, entitlement or notification authority. Nothing here creates a paid Term, a standard or
 * replacement Lesson, an academy obligation, a payment object or an integration call. The
 * post-intro gate proves only that one exact authorised introductory occurrence exists and that its
 * scheduled window has ended — never that the introductory Lesson was delivered or attended.
 */
final class CanonicalContinuationService {
    private const CAPABILITY_ADMIN='dzn_manage_canonical_continuation';
    private const CAPABILITY_TEACHER='dzn_submit_own_continuation_match_exception';
    private const CHANNELS=array('authenticated_platform','staff_record','phone','message_reference','email');
    public function __construct(
        private ?CanonicalContinuationRepository $repository=null,
        private ?CanonicalLessonScheduleRepository $schedules=null,
        private ?CanonicalTeacherOccupancyReadService $occupancy=null
    ){
        $this->repository??=new CanonicalContinuationRepository();
        $this->schedules??=new CanonicalLessonScheduleRepository();
        $this->occupancy??=new CanonicalTeacherOccupancyReadService($this->schedules);
    }

    /** Student (or guardian) opts to continue with the same Teacher; holds the expected first slot. */
    public function continueWithTeacher(int $introLessonId,array $input,string $key):array{
        return $this->studentDecision($introLessonId,CanonicalContinuationRule::DECISION_CONTINUE,$input,$key);
    }
    /** Student (or guardian) asks for a different Teacher; administrator intervention is required. */
    public function requestDifferentTeacher(int $introLessonId,array $input,string $key):array{
        return $this->studentDecision($introLessonId,CanonicalContinuationRule::DECISION_DIFFERENT_TEACHER,$input,$key);
    }
    /** Student (or guardian) asks Delnavazan to make contact; administrator intervention is required. */
    public function requestContact(int $introLessonId,array $input,string $key):array{
        return $this->studentDecision($introLessonId,CanonicalContinuationRule::DECISION_CONTACT_ME,$input,$key);
    }
    /** Student (or guardian) chooses not to continue; closes the immediate continuation path. */
    public function stopContinuation(int $introLessonId,array $input,string $key):array{
        return $this->studentDecision($introLessonId,CanonicalContinuationRule::DECISION_NOT_CONTINUING,$input,$key);
    }

    /** Administrator-attested continuation when the Student did not record the decision. */
    public function continueAsAdministrator(int $introLessonId,array $input,string $key):array{
        $this->requireCapability(self::CAPABILITY_ADMIN);
        $actor=$this->actor();
        $evidence=$this->evidence($input);
        $lockStudentId=$this->lockIntroStudent($introLessonId);
        try{
        $digest=CanonicalContinuationIdempotency::key($key);
        $this->repository->begin();
        try{
            $context=$this->hydrateIntro($introLessonId,true);
            $slot=$this->repository->slotAuthorityForIntro((int)$context->lesson->id,true);
            $ongoingCourseId=isset($input['ongoing_course_id'])?Normalizer::id($input['ongoing_course_id'],false):($slot?(int)$slot->course_id:(int)$context->lesson->course_id);
            $this->assertOngoingCourse($context,$ongoingCourseId);
            $facts=array('domain'=>'canonical_continuation_v1','operation'=>'administrator_continuation',
                'intro_lesson_id'=>(int)$context->lesson->id,'intro_schedule_version_id'=>(int)$context->occurrence->id,
                'student_id'=>(int)$context->lesson->student_id,'teacher_id'=>(int)$context->lesson->teacher_id,
                'course_id'=>$ongoingCourseId,'decision'=>CanonicalContinuationRule::DECISION_CONTINUE,
                'actor_user_id'=>$actor,'evidence_reference_digest'=>$evidence['digest']);
            $payload=CanonicalContinuationIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){$result=$this->replay($winner,$payload,'administrator_continuation');$this->repository->commit();return $result;}
            $now=gmdate('Y-m-d H:i:s');
            $case=$this->existingCase((int)$context->lesson->id,true);
            if($case){
                $this->assertAggregate((int)$case->id,true);
                if((int)$case->course_id!==$ongoingCourseId)throw new \InvalidArgumentException('continuation_course_conflict');
                if((string)$case->current_decision===CanonicalContinuationRule::DECISION_NOT_CONTINUING)throw new \InvalidArgumentException('continuation_closed');
            }else{
                $case=$this->openCase($context,CanonicalContinuationRule::DECISION_CONTINUE,$now,$actor,$ongoingCourseId);
            }
            $decisionId=$this->recordDecision($case,CanonicalContinuationRule::DECISION_CONTINUE,'administrator',$evidence,'administrator',null,null,$now,$actor);
            $reservation=null;$interventionId=null;
            if($slot)$reservation=$this->holdFirstRegularSlot($case,$decisionId,$slot,$context,$now,$actor);
            else $interventionId=$this->recordIntervention($case,$decisionId,'first_regular_slot_authority_required',$now,$actor);
            $this->assertAggregate((int)$case->id,true);
            $this->writeCommand($this->commandRow($digest,$payload,'administrator_continuation',$facts,$case,$reservation===null?null:(int)$reservation['reservation_id'],$decisionId,$interventionId,'recorded',$now,$actor));
            $this->repository->commit();
            return array('case_id'=>(int)$case->id,'decision'=>CanonicalContinuationRule::DECISION_CONTINUE,'decision_id'=>$decisionId,'reservation'=>$reservation,'intervention_id'=>$interventionId,'feedback_reason'=>null);
        }catch(\Throwable $e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload,'administrator_continuation');
            throw $e;
        }
        }finally{if($lockStudentId>0)PostIntroBookingLock::release($lockStudentId);}
    }

    /** Administrator-attested decision that the Student is not continuing. */
    public function stopContinuationAsAdministrator(int $introLessonId,array $input,string $key):array{
        return $this->stopAsAdministrator($introLessonId,$input,$key,false);
    }

    /**
     * The same administrator decline inside a transaction owned by the caller (Academy atomic
     * rebook). The owner must roll back on failure; this method never commits or rolls back.
     */
    public function stopContinuationAsAdministratorWithinTransaction(int $introLessonId,array $input,string $key):array{
        return $this->stopAsAdministrator($introLessonId,$input,$key,true);
    }

    private function stopAsAdministrator(int $introLessonId,array $input,string $key,bool $withinTransaction):array{
        $this->requireCapability(self::CAPABILITY_ADMIN);
        $actor=$this->actor();
        $evidence=$this->evidence($input);
        $lockStudentId=$this->lockIntroStudent($introLessonId);
        try{
        $digest=CanonicalContinuationIdempotency::key($key);
        if(!$withinTransaction)$this->repository->begin();
        try{
            $context=$this->hydrateIntro($introLessonId,true);
            $case=$this->existingCase((int)$context->lesson->id,true);
            // The ongoing Course must match an existing case, otherwise the case keeps its own.
            $ongoingCourseId=isset($input['ongoing_course_id'])?Normalizer::id($input['ongoing_course_id'],false):($case?(int)$case->course_id:(int)$context->lesson->course_id);
            $this->assertOngoingCourse($context,$ongoingCourseId);
            $facts=array('domain'=>'canonical_continuation_v1','operation'=>'administrator_decline',
                'intro_lesson_id'=>(int)$context->lesson->id,'intro_schedule_version_id'=>(int)$context->occurrence->id,
                'student_id'=>(int)$context->lesson->student_id,'teacher_id'=>(int)$context->lesson->teacher_id,
                'course_id'=>$ongoingCourseId,'decision'=>CanonicalContinuationRule::DECISION_NOT_CONTINUING,
                'actor_user_id'=>$actor,'evidence_reference_digest'=>$evidence['digest']);
            $payload=CanonicalContinuationIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){$result=$this->replay($winner,$payload,'administrator_decline');if(!$withinTransaction)$this->repository->commit();return $result;}
            $now=gmdate('Y-m-d H:i:s');
            // An introduction whose Lesson has left the legacy model, or whose occurrence was
            // superseded, can never satisfy the aggregate validator again. Refusing the closure
            // would leave a dead case holding the Student's only path forward, while the
            // administrator's not-continuing decision is itself the authority that ends the case.
            // The inconsistency is recorded on its own audit row below instead of blocking it.
            $aggregateConflict=false;
            if($case){
                try{$this->guardAggregate((int)$case->id,true);}
                catch(\InvalidArgumentException $guard){
                    if(trim($guard->getMessage())!=='canonical_continuation_integrity_conflict')throw $guard;
                    $aggregateConflict=true;
                }
                if((int)$case->course_id!==$ongoingCourseId)throw new \InvalidArgumentException('continuation_course_conflict');
                if((string)$case->current_decision===CanonicalContinuationRule::DECISION_NOT_CONTINUING){
                    if(!$withinTransaction)$this->repository->commit();
                    return array('case_id'=>(int)$case->id,'decision'=>CanonicalContinuationRule::DECISION_NOT_CONTINUING,'decision_id'=>(int)$case->latest_decision_id,'reservation'=>null,'intervention_id'=>null,'already_closed'=>true);
                }
            }else{
                $case=$this->openCase($context,CanonicalContinuationRule::DECISION_NOT_CONTINUING,$now,$actor,$ongoingCourseId);
            }
            $decisionId=$this->recordDecision($case,CanonicalContinuationRule::DECISION_NOT_CONTINUING,'administrator',$evidence,'administrator',null,null,$now,$actor);
            $this->releaseReservation($case,$now,$actor);
            if($aggregateConflict)$this->recordAggregateOverride((int)$case->id,(int)$context->lesson->id,$actor,$now,$digest);
            try{$this->guardAggregate((int)$case->id,true);}
            catch(\InvalidArgumentException $guard){
                if(trim($guard->getMessage())!=='canonical_continuation_integrity_conflict')throw $guard;
                if(!$aggregateConflict)$this->recordAggregateOverride((int)$case->id,(int)$context->lesson->id,$actor,$now,$digest);
                $aggregateConflict=true;
            }
            $this->writeCommand($this->commandRow($digest,$payload,'administrator_decline',$facts,$case,null,$decisionId,null,'recorded',$now,$actor));
            if(!$withinTransaction)$this->repository->commit();
            return array('case_id'=>(int)$case->id,'decision'=>CanonicalContinuationRule::DECISION_NOT_CONTINUING,'decision_id'=>$decisionId,'reservation'=>null,'intervention_id'=>null,'already_closed'=>false,'aggregate_conflict'=>$aggregateConflict);
        }catch(\Throwable $e){
            if(!$withinTransaction){
                $this->repository->rollback();
                if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload,'administrator_decline');
            }
            throw $e;
        }
        }finally{if($lockStudentId>0)PostIntroBookingLock::release($lockStudentId);}
    }

    /**
     * Release the Phase-Q continuation hold when the owning introductory booking is cancelled.
     *
     * The booking-cancellation authority closes the booking aggregate; the continuation case and its
     * bounded pre-payment reservation are a different aggregate, so a cancelled introduction whose
     * scheduled window already ended could otherwise leave the Teacher's weekly slot blocked by an
     * active reservation. This seam records the same not-continuing decision and reservation release
     * the operator decline path records, attributed to the cancellation's own verified actor, and it
     * never requires an administrator session and never opens a case.
     *
     * It runs inside a transaction owned by the caller (the booking-cancellation authority): it never
     * begins, commits or rolls back, and every absence — no continuation case, no active reservation —
     * is a no-op return, so a future or unconverted introduction is always safe. A genuine integrity
     * conflict is tolerated exactly like the administrator decline (the inconsistent case must not
     * hold the Teacher's slot hostage and is audited), while any other failure propagates so the
     * cancellation rolls back fail-closed.
     *
     * @return array{released:bool,case_id:?int,reservation_id:?int,decision_id:?int,already_closed:bool,aggregate_conflict:bool,reason:string}
     */
    public function releaseHoldForCancelledBookingWithinTransaction(int $introLessonId,string $actorType,int $actorId,string $key):array{
        if($introLessonId<1)throw new \InvalidArgumentException('Introductory lesson required');
        if($actorId<1)throw new \RuntimeException('Continuation actor unavailable');
        $attribution=self::cancellationAttribution($actorType);
        $evidence=array('channel'=>$attribution['channel'],'at'=>gmdate('Y-m-d H:i:s'),'digest'=>CanonicalContinuationIdempotency::evidence('intro-booking-cancellation:'.$key));
        $digest=CanonicalContinuationIdempotency::key($key);
        $payload=null;
        try{
            $case=$this->existingCase($introLessonId,true);
            if(!$case)return array('released'=>false,'case_id'=>null,'reservation_id'=>null,'decision_id'=>null,'already_closed'=>false,'aggregate_conflict'=>false,'reason'=>'no_continuation_case');
            $reservation=$this->repository->reservationForCase((int)$case->id,true);
            // A cancelled introduction closes the continuation case even when the hold has already
            // lapsed or is conflicted: an already-closed case is a no-op, while a still-continuing
            // case records the terminal not-continuing decision and releases any remaining hold.
            if(!$reservation||(string)$reservation->state!=='active'){
                if((string)$case->current_decision===CanonicalContinuationRule::DECISION_NOT_CONTINUING){
                    return array('released'=>false,'case_id'=>(int)$case->id,'reservation_id'=>$reservation?(int)$reservation->id:null,'decision_id'=>null,'already_closed'=>true,'aggregate_conflict'=>false,'reason'=>'no_active_reservation');
                }
            }
            $released=$reservation!==null;
            $facts=array('domain'=>'canonical_continuation_v1','operation'=>'booking_cancellation_release',
                'intro_lesson_id'=>(int)$case->intro_lesson_id,'intro_schedule_version_id'=>(int)$case->intro_schedule_version_id,
                'student_id'=>(int)$case->student_id,'teacher_id'=>(int)$case->teacher_id,
                'course_id'=>(int)$case->course_id,'decision'=>CanonicalContinuationRule::DECISION_NOT_CONTINUING,
                'actor_user_id'=>$actorId,'actor_type'=>$actorType,'evidence_reference_digest'=>$evidence['digest']);
            $payload=CanonicalContinuationIdempotency::payload($facts);
            if($winner=$this->repository->command($digest))return $this->replayBookingCancellationRelease($winner,$payload);
            $now=gmdate('Y-m-d H:i:s');
            $aggregateConflict=false;
            try{$this->guardAggregate((int)$case->id,true);}
            catch(\InvalidArgumentException $guard){
                if(trim($guard->getMessage())!=='canonical_continuation_integrity_conflict')throw $guard;
                $aggregateConflict=true;
            }
            $decisionId=null;
            if((string)$case->current_decision!==CanonicalContinuationRule::DECISION_NOT_CONTINUING){
                $decisionId=$this->recordDecision($case,CanonicalContinuationRule::DECISION_NOT_CONTINUING,$attribution['source'],$evidence,$attribution['basis'],null,null,$now,$actorId);
            }
            $this->releaseReservation($case,$now,$actorId);
            if($aggregateConflict)$this->recordAggregateOverride((int)$case->id,(int)$case->intro_lesson_id,$actorId,$now,$digest);
            try{$this->guardAggregate((int)$case->id,true);}
            catch(\InvalidArgumentException $guard){
                if(trim($guard->getMessage())!=='canonical_continuation_integrity_conflict')throw $guard;
                if(!$aggregateConflict)$this->recordAggregateOverride((int)$case->id,(int)$case->intro_lesson_id,$actorId,$now,$digest);
                $aggregateConflict=true;
            }
            $this->writeCommand($this->commandRow($digest,$payload,'booking_cancellation_release',$facts,$case,$reservation?(int)$reservation->id:null,$decisionId,null,'recorded',$now,$actorId));
            return array('released'=>$released,'case_id'=>(int)$case->id,'reservation_id'=>$reservation?(int)$reservation->id:null,'decision_id'=>$decisionId,'already_closed'=>$decisionId===null,'aggregate_conflict'=>$aggregateConflict,'reason'=>$released?'released':'no_active_reservation');
        }catch(\Throwable $e){
            if($payload!==null&&$this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replayBookingCancellationRelease($winner,$payload);
            throw $e;
        }
    }

    /**
     * The verified cancellation actor's authority inside the continuation aggregate.
     *
     * The booking authority has already proven ownership (administrator capability, portal principal
     * or verified sender reply); this maps that attribution onto the continuation aggregate's
     * controlled vocabulary so the recorded decision validates. Unknown actor types fail closed.
     *
     * @return array{source:string,basis:string,channel:string}
     */
    public static function cancellationAttribution(string $actorType):array{
        switch($actorType){
            case 'administrator':return array('source'=>'administrator','basis'=>'administrator','channel'=>'staff_record');
            case 'teacher':return array('source'=>'teacher','basis'=>'teacher_principal','channel'=>'authenticated_platform');
            case 'student':return array('source'=>'student','basis'=>'adult_principal','channel'=>'authenticated_platform');
            case 'student_reply':return array('source'=>'student','basis'=>'adult_principal','channel'=>'message_reference');
        }
        throw new \InvalidArgumentException('Unsupported continuation cancellation actor');
    }

    /** Exact replay for the booking-cancellation release seam; the same digest discipline as every other command. */
    private function replayBookingCancellationRelease(object $command,string $payload):array{
        if(!hash_equals((string)$command->command_payload_digest,$payload))throw new \RuntimeException('Idempotency conflict');
        if((string)$command->command_domain!=='canonical_continuation_v1'||(string)$command->operation!=='booking_cancellation_release')throw new \RuntimeException('Contaminated continuation command');
        $released=(string)$command->result_state==='recorded'&&$command->result_reservation_id!==null;
        // A recorded command with a reservation id means the reservation was already released or
        // was released by this command; a null reservation id cannot report a release.
        return array(
            'released'=>$released,
            'case_id'=>$command->continuation_case_id===null?null:(int)$command->continuation_case_id,
            'reservation_id'=>$command->result_reservation_id===null?null:(int)$command->result_reservation_id,
            'decision_id'=>$command->result_decision_id===null?null:(int)$command->result_decision_id,
            'already_closed'=>$command->result_decision_id===null,
            'aggregate_conflict'=>false,
            'reason'=>$released?'released':'no_active_reservation',
        );
    }

    /** Teacher reports that this match requires administrator handling (Q-D8). */
    public function markMatchNeedsAdmin(int $introLessonId,array $input,string $key):array{
        $this->requireCapability(self::CAPABILITY_TEACHER);
        $actor=$this->actor();
        $evidence=$this->evidence($input);
        $lockStudentId=$this->lockIntroStudent($introLessonId);
        try{
        $digest=CanonicalContinuationIdempotency::key($key);
        $this->repository->begin();
        try{
            $context=$this->hydrateIntro($introLessonId,true);
            $principal=$this->repository->activeTeacherPrincipal((int)$context->lesson->teacher_id,$actor,true);
            if(!$principal)throw new \RuntimeException('Unauthorized');
            $case=$this->existingCase((int)$context->lesson->id,true);
            $slotAuthority=$case===null?$this->repository->slotAuthorityForIntro((int)$context->lesson->id,false):null;
            $ongoingCourseId=$case?(int)$case->course_id:($slotAuthority?(int)$slotAuthority->course_id:(int)$context->lesson->course_id);
            $this->assertOngoingCourse($context,$ongoingCourseId);
            $facts=array('domain'=>'canonical_continuation_v1','operation'=>'teacher_match_exception',
                'intro_lesson_id'=>(int)$context->lesson->id,'intro_schedule_version_id'=>(int)$context->occurrence->id,
                'student_id'=>(int)$context->lesson->student_id,'teacher_id'=>(int)$context->lesson->teacher_id,'course_id'=>$ongoingCourseId,
                'decision'=>CanonicalContinuationRule::DECISION_TEACHER_UNSUITABLE,'actor_user_id'=>$actor,
                'evidence_reference_digest'=>$evidence['digest']);
            $payload=CanonicalContinuationIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){$result=$this->replay($winner,$payload,'teacher_match_exception');$this->repository->commit();return $result;}
            $now=gmdate('Y-m-d H:i:s');
            if($case)$this->assertAggregate((int)$case->id,true);
            else $case=$this->openCase($context,CanonicalContinuationRule::DECISION_TEACHER_UNSUITABLE,$now,$actor,$ongoingCourseId);
            $current=(string)$case->current_decision;
            if($case->latest_decision_id!==null){
                if($current===CanonicalContinuationRule::DECISION_NOT_CONTINUING)throw new \InvalidArgumentException('continuation_closed');
                if($current===CanonicalContinuationRule::DECISION_TEACHER_UNSUITABLE)throw new \InvalidArgumentException('teacher_match_already_suppressed');
            }
            $decisionId=$this->recordDecision($case,CanonicalContinuationRule::DECISION_TEACHER_UNSUITABLE,'teacher',$evidence,'teacher_principal',null,null,$now,$actor);
            $this->releaseReservation($case,$now,$actor);
            $interventionId=$this->recordIntervention($case,$decisionId,'teacher_match_unsuitable',$now,$actor);
            $this->assertAggregate((int)$case->id,true);
            $this->writeCommand($this->commandRow($digest,$payload,'teacher_match_exception',$facts,$case,null,$decisionId,$interventionId,'recorded',$now,$actor));
            $this->repository->commit();
            return array('case_id'=>(int)$case->id,'decision'=>CanonicalContinuationRule::DECISION_TEACHER_UNSUITABLE,'decision_id'=>$decisionId,'reservation'=>null,'intervention_id'=>$interventionId);
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload,'teacher_match_exception');
            throw $e;
        }
        }finally{if($lockStudentId>0)PostIntroBookingLock::release($lockStudentId);}
    }

    /**
     * Record the EXPLICIT authoritative first regular class slot for one introductory occurrence.
     *
     * Phase Q never derives a future paid-class slot from the one-off introduction. The introduction
     * time is only an intent; capacity may be held only against a slot that has been explicitly
     * authorised here, with its exact timezone, wall clock, duration and provenance.
     */
    public function recordFirstRegularSlot(int $introLessonId,array $input,string $key):array{
        $this->requireCapability(self::CAPABILITY_ADMIN);
        $actor=$this->actor();
        $evidence=$this->evidence($input);
        $timezone=Normalizer::timezone($input['schedule_timezone']??null);
        $localDate=(string)($input['local_wall_date']??'');
        $localTime=(string)($input['local_wall_time']??'');
        if(!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$localDate))throw new \InvalidArgumentException('Valid local wall date required');
        if(!preg_match('/^[0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$localTime))throw new \InvalidArgumentException('Valid local wall time required');
        $basis=(string)($input['authority_basis']??'administrator_attestation');
        if(!in_array($basis,CanonicalContinuationRule::SLOT_AUTHORITY_BASES,true))throw new \InvalidArgumentException('Controlled slot authority basis required');
        $reason=(string)($input['reason_code']??'agreed_regular_slot');
        if(!in_array($reason,CanonicalContinuationRule::SLOT_REASON_CODES,true))throw new \InvalidArgumentException('Controlled slot reason required');
        $digest=CanonicalContinuationIdempotency::key($key);
        $this->repository->begin();
        try{
            $context=$this->hydrateIntro($introLessonId,true);
            $ongoingCourseId=isset($input['ongoing_course_id'])?Normalizer::id($input['ongoing_course_id'],false):(int)$context->lesson->course_id;
            $this->assertOngoingCourse($context,$ongoingCourseId);
            $ongoingCourse=$this->repository->course($ongoingCourseId);
            $duration=$input['duration_minutes']??null;
            $durationMinutes=$duration===null?(int)($ongoingCourseId===(int)$context->lesson->course_id?$context->course->default_duration_minutes:$ongoingCourse->default_duration_minutes):Normalizer::count($duration,5,480);
            $bufferInput=$input['buffer_minutes']??null;
            $bufferMinutes=$bufferInput===null?(int)($ongoingCourseId===(int)$context->lesson->course_id?$context->course->default_buffer_minutes:$ongoingCourse->default_buffer_minutes):Normalizer::count($bufferInput,0,240);
            $resolved=CanonicalContinuationRule::resolveWallClock($timezone,$localDate,$localTime,$durationMinutes,$bufferMinutes);
            if($resolved['starts_at_utc']<=(string)$context->occurrence->ends_at_utc)throw new \InvalidArgumentException('first_regular_slot_not_after_introduction');
            $facts=array('domain'=>'canonical_continuation_v1','operation'=>'record_first_regular_slot',
                'intro_lesson_id'=>(int)$context->lesson->id,'intro_schedule_version_id'=>(int)$context->occurrence->id,
                'student_id'=>(int)$context->lesson->student_id,'teacher_id'=>(int)$context->lesson->teacher_id,'course_id'=>$ongoingCourseId,
                'actor_user_id'=>$actor,'authority_basis'=>$basis,'reason_code'=>$reason,
                'schedule_timezone'=>$resolved['schedule_timezone'],'local_wall_date'=>$resolved['local_wall_date'],'local_wall_time'=>$resolved['local_wall_time'],
                'starts_at_utc'=>$resolved['starts_at_utc'],'ends_at_utc'=>$resolved['ends_at_utc'],'occupied_ends_at_utc'=>$resolved['occupied_ends_at_utc'],
                'rule_version'=>CanonicalContinuationRule::RULE_VERSION,
                'evidence_reference_digest'=>$evidence['digest']);
            $payload=CanonicalContinuationIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){$result=$this->replay($winner,$payload,'record_first_regular_slot');$this->repository->commit();return $result;}
            if($this->repository->slotAuthorityForIntro((int)$context->lesson->id,true))throw new \InvalidArgumentException('first_regular_slot_already_authorised');
            // The pre-existing aggregate must already be valid before the slot authority is written: the
            // intermediate (slot present, hold absent) state is never observable outside this transaction.
            $existingCase=$this->repository->caseForIntro((int)$context->lesson->id,true);
            if($existingCase&&!CanonicalContinuationValidator::validForCase((int)$existingCase->id,$this->repository,true))throw new \InvalidArgumentException('canonical_continuation_integrity_conflict');
            $now=gmdate('Y-m-d H:i:s');
            $id=$this->repository->insertSlotAuthority(array(
                'uid'=>Identifier::uid(),'intro_lesson_id'=>(int)$context->lesson->id,'intro_schedule_version_id'=>(int)$context->occurrence->id,
                'student_id'=>(int)$context->lesson->student_id,'teacher_id'=>(int)$context->lesson->teacher_id,'course_id'=>$ongoingCourseId,
                'schedule_timezone'=>$resolved['schedule_timezone'],'local_wall_date'=>$resolved['local_wall_date'],'local_wall_time'=>$resolved['local_wall_time'],
                'starts_at_utc'=>$resolved['starts_at_utc'],'ends_at_utc'=>$resolved['ends_at_utc'],'occupied_ends_at_utc'=>$resolved['occupied_ends_at_utc'],
                'duration_minutes'=>(int)$resolved['duration_minutes'],'buffer_minutes'=>(int)$resolved['buffer_minutes'],
                'authority_basis'=>$basis,'reason_code'=>$reason,
                'evidence_channel'=>$evidence['channel'],'evidence_reference_digest'=>$evidence['digest'],'evidence_at'=>$evidence['at'],
                'rule_version'=>CanonicalContinuationRule::RULE_VERSION,'recorded_at'=>$now,'recorded_by'=>$actor,
            ));
            do_action('dzn_phase_2a2q_after_slot_authority_insert',(int)$context->lesson->id,$id);
            // Q-R1-1: a Student may legitimately continue before the agreed slot is recorded. Recording
            // the authoritative slot then converges that EXISTING decision into the hold inside this one
            // transaction — no second Student decision is created and no consent is duplicated.
            $convergence=$this->convergeExistingCase($existingCase,CanonicalContinuationRule::DECISION_CONTINUE,(object)array(
                'id'=>$id,'intro_lesson_id'=>(int)$context->lesson->id,'intro_schedule_version_id'=>(int)$context->occurrence->id,'course_id'=>$ongoingCourseId,
                'starts_at_utc'=>$resolved['starts_at_utc'],'ends_at_utc'=>$resolved['ends_at_utc'],'occupied_ends_at_utc'=>$resolved['occupied_ends_at_utc'],
                'duration_minutes'=>(int)$resolved['duration_minutes'],'buffer_minutes'=>(int)$resolved['buffer_minutes'],
                'schedule_timezone'=>$resolved['schedule_timezone'],'local_wall_date'=>$resolved['local_wall_date'],'local_wall_time'=>$resolved['local_wall_time'],
            ),$context,$now,$actor);
            $this->writeCommand(array(
                'uid'=>Identifier::uid(),'command_domain'=>'canonical_continuation_v1','operation'=>'record_first_regular_slot',
                'command_key_digest'=>$digest,'command_payload_digest'=>$payload,
                'continuation_case_id'=>$convergence['case_id'],'intro_lesson_id'=>(int)$context->lesson->id,
                'student_id'=>(int)$context->lesson->student_id,'teacher_id'=>(int)$context->lesson->teacher_id,
                'result_decision_id'=>$convergence['decision_id'],'result_reservation_id'=>$convergence['reservation_id'],'result_intervention_id'=>null,
                'result_slot_authority_id'=>$id,'result_state'=>'recorded','created_at'=>$now,'created_by'=>$actor,
            ));
            $this->repository->commit();
            return array(
                'slot_authority_id'=>$id,'intro_lesson_id'=>(int)$context->lesson->id,
                'starts_at_utc'=>$resolved['starts_at_utc'],'ends_at_utc'=>$resolved['ends_at_utc'],
                'schedule_timezone'=>$resolved['schedule_timezone'],'authority_basis'=>$basis,
                'case_id'=>$convergence['case_id'],'reservation_id'=>$convergence['reservation_id'],
                'decision_id'=>$convergence['decision_id'],
                'converged'=>$convergence['converged'],'convergence_reason'=>$convergence['reason'],
            );
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload,'record_first_regular_slot');
            throw $e;
        }
    }

    /** Administrator records that an integrity/conflict condition needs human resolution (Q-D12). */
    public function flagIntegrityConflict(int $caseId,array $input,string $key):array{
        $this->requireCapability(self::CAPABILITY_ADMIN);
        $actor=$this->actor();
        $evidence=$this->evidence($input);
        $digest=CanonicalContinuationIdempotency::key($key);
        $this->repository->begin();
        try{
            $case=$this->repository->caseById($caseId,true);
            if(!$case)throw new \InvalidArgumentException('continuation_case_required');
            $this->assertAggregate($caseId,true);
            $facts=array('domain'=>'canonical_continuation_v1','operation'=>'flag_integrity_conflict','continuation_case_id'=>$caseId,
                'intro_lesson_id'=>(int)$case->intro_lesson_id,'actor_user_id'=>$actor,'evidence_reference_digest'=>$evidence['digest']);
            $payload=CanonicalContinuationIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){$result=$this->replay($winner,$payload,'flag_integrity_conflict');$this->repository->commit();return $result;}
            $now=gmdate('Y-m-d H:i:s');
            $interventionId=$this->recordIntervention($case,(int)$case->latest_decision_id,'integrity_conflict',$now,$actor);
            $this->assertAggregate($caseId,true);
            $this->writeCommand($this->commandRow($digest,$payload,'flag_integrity_conflict',$facts,$case,null,null,$interventionId,'recorded',$now,$actor));
            $this->repository->commit();
            return array('case_id'=>$caseId,'decision'=>(string)$case->current_decision,'intervention_id'=>$interventionId);
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload,'flag_integrity_conflict');
            throw $e;
        }
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /** One Student/guardian continuation command, opening the case on demand (Q-D2…Q-D10). */
    private function studentDecision(int $introLessonId,string $decision,array $input,string $key):array{
        if(!in_array($decision,CanonicalContinuationRule::STUDENT_DECISIONS,true))throw new \InvalidArgumentException('Controlled continuation decision required');
        $actor=$this->actor();
        $evidence=$this->evidence($input);
        $feedback=$this->feedbackReason($decision,$input);
        $lockStudentId=$this->lockIntroStudent($introLessonId);
        try{
        $digest=CanonicalContinuationIdempotency::key($key);
        $this->repository->begin();
        try{
            $context=$this->hydrateIntro($introLessonId,true);
            $studentId=(int)$context->lesson->student_id;
            $authority=$this->studentAuthority($studentId,$actor,true);
            $ongoingCourseId=isset($input['ongoing_course_id'])?Normalizer::id($input['ongoing_course_id'],false):(int)$context->lesson->course_id;
            $this->assertOngoingCourse($context,$ongoingCourseId);
            do_action('dzn_phase_2a2q_authority_held',$introLessonId,$authority['basis']);
            $facts=array('domain'=>'canonical_continuation_v1','operation'=>'student_continuation_decision',
                'intro_lesson_id'=>(int)$context->lesson->id,'intro_schedule_version_id'=>(int)$context->occurrence->id,
                'student_id'=>$studentId,'teacher_id'=>(int)$context->lesson->teacher_id,'course_id'=>$ongoingCourseId,
                'decision'=>$decision,'actor_user_id'=>$actor,'authority_basis'=>$authority['basis'],'feedback_reason'=>$feedback,
                'evidence_reference_digest'=>$evidence['digest']);
            $payload=CanonicalContinuationIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){$result=$this->replay($winner,$payload,'student_continuation_decision');$this->repository->commit();return $result;}
            $now=gmdate('Y-m-d H:i:s');
            $case=$this->existingCase((int)$context->lesson->id,true);
            if($case){
                $this->assertAggregate((int)$case->id,true);
                if((int)$case->course_id!==$ongoingCourseId)throw new \InvalidArgumentException('continuation_course_conflict');
                $current=(string)$case->current_decision;
                if($current===CanonicalContinuationRule::DECISION_NOT_CONTINUING)throw new \InvalidArgumentException('continuation_closed');
                if($current===CanonicalContinuationRule::DECISION_TEACHER_UNSUITABLE)throw new \InvalidArgumentException('teacher_match_suppressed');
            }else{
                $case=$this->openCase($context,$decision,$now,$actor,$ongoingCourseId);
            }
            $decisionId=$this->recordDecision($case,$decision,'student',$evidence,$authority['basis'],$authority['principal_id'],$authority['grant_id'],$now,$actor,$feedback);
            $reservation=null;$interventionId=null;
            if($decision===CanonicalContinuationRule::DECISION_CONTINUE){
                $slot=$this->repository->slotAuthorityForIntro((int)$case->intro_lesson_id,true);
                if($slot)$reservation=$this->holdFirstRegularSlot($case,$decisionId,$slot,$context,$now,$actor);
                else $interventionId=$this->recordIntervention($case,$decisionId,'first_regular_slot_authority_required',$now,$actor);
            }else{
                $this->releaseReservation($case,$now,$actor);
                $reason=match($decision){
                    CanonicalContinuationRule::DECISION_DIFFERENT_TEACHER=>'student_requested_different_teacher',
                    CanonicalContinuationRule::DECISION_CONTACT_ME=>'student_requested_contact',
                    default=>null,
                };
                if($reason!==null)$interventionId=$this->recordIntervention($case,$decisionId,$reason,$now,$actor);
            }
            $this->assertAggregate((int)$case->id,true);
            $this->writeCommand($this->commandRow($digest,$payload,'student_continuation_decision',$facts,$case,$reservation===null?null:(int)$reservation['reservation_id'],$decisionId,$interventionId,'recorded',$now,$actor));
            $this->repository->commit();
            return array('case_id'=>(int)$case->id,'decision'=>$decision,'decision_id'=>$decisionId,'reservation'=>$reservation,'intervention_id'=>$interventionId,'feedback_reason'=>$feedback);
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload,'student_continuation_decision');
            throw $e;
        }
        }finally{if($lockStudentId>0)PostIntroBookingLock::release($lockStudentId);}
    }

    /**
     * Hydrate the authoritative introductory source graph and enforce the post-intro decision gate.
     *
     * The gate proves ONLY that one exact authorised introductory occurrence exists and that its
     * scheduled window has ended, so "a post-intro decision may now be recorded". It never asserts
     * delivery, attendance or completion, and it never fabricates an attendance fact.
     */
    private function hydrateIntro(int $introLessonId,bool $lock):object{
        $lesson=$this->repository->introductoryLesson($introLessonId,$lock);
        if(!$lesson||(string)($lesson->lesson_type??'')!=='introductory'||(string)($lesson->record_model??'')!=='legacy_phase1')throw new \InvalidArgumentException('introductory_lesson_required');
        if($lesson->enrolment_id!==null||$lesson->term_id!==null)throw new \InvalidArgumentException('introductory_lesson_required');
        if((string)($lesson->student_status??'')!=='active'||$lesson->student_archived_at!==null)throw new \InvalidArgumentException('student_not_active');
        if((string)($lesson->teacher_status??'')!=='active'||$lesson->teacher_archived_at!==null)throw new \InvalidArgumentException('teacher_not_available');
        $bookingRequestId=(int)($lesson->booking_request_id??0);
        // A booking that is no longer `confirmed` is still the booking this Lesson was delivered
        // under: the scheduled window has already ended (proved below), so the operator decision and
        // the rebook path must not be refused because the confirmation moved to a terminal state.
        if($bookingRequestId>0&&!$this->repository->confirmedIntroBooking($bookingRequestId,(int)$lesson->student_id,(int)$lesson->teacher_id)
            &&!$this->repository->recordedIntroBooking($bookingRequestId,(int)$lesson->student_id,(int)$lesson->teacher_id))throw new \InvalidArgumentException('confirmed_intro_booking_required');
        if((string)($lesson->course_type??'')!=='introductory')throw new \InvalidArgumentException('introductory_course_required');
        if((string)($lesson->course_status??'')!=='active'||$lesson->course_archived_at!==null)throw new \InvalidArgumentException('introductory_course_required');
        $occurrence=$this->repository->introOccurrence((int)$lesson->id,$lock);
        if(!$occurrence)throw new \InvalidArgumentException('introductory_occurrence_required');
        if(!CanonicalContinuationValidator::utc($occurrence->starts_at_utc)||!CanonicalContinuationValidator::utc($occurrence->ends_at_utc))throw new \InvalidArgumentException('introductory_occurrence_required');
        if((string)$occurrence->ends_at_utc>gmdate('Y-m-d H:i:s'))throw new \InvalidArgumentException('introductory_occurrence_not_ended');
        $course=$this->repository->course((int)$lesson->course_id);
        if(!$course)throw new \InvalidArgumentException('introductory_course_required');
        return (object)array('lesson'=>$lesson,'occurrence'=>$occurrence,'course'=>$course);
    }

    private function existingCase(int $introLessonId,bool $lock):?object{
        return $this->repository->caseForIntro($introLessonId,$lock)?:null;
    }

    /** Acquire the Student booking lock before a decision/closure transaction touches rows. */
    private function lockIntroStudent(int $introLessonId):int{
        if($introLessonId<1)return 0;
        $lesson=$this->repository->introductoryLesson($introLessonId,false);
        $studentId=(int)($lesson->student_id??0);
        if($studentId>0)PostIntroBookingLock::acquire($studentId);
        return $studentId;
    }

    private function openCase(object $context,string $decision,string $now,int $actor,int $ongoingCourseId):object{
        $lesson=$context->lesson;$occurrence=$context->occurrence;
        $enrolmentId=null;$assignmentId=null;$arrangementId=null;
        $enrolment=$this->repository->canonicalEnrolment((int)$lesson->student_id,(int)$lesson->teacher_id,$ongoingCourseId);
        if($enrolment){
            $assignment=$this->repository->applicableAssignment((int)$enrolment->id);
            if($assignment){$enrolmentId=(int)$enrolment->id;$assignmentId=(int)$assignment->id;}
        }
        // Accepted-arrangement lineage is optional and must never be chosen by insertion id: exactly
        // one candidate for this Student/Teacher/Course is authoritative; several are ambiguous and
        // therefore fail closed. This introduction's own booking is the exact identity, and a
        // rebooked introduction legitimately owns a second arrangement for the same pair, so the
        // booking-scoped candidate is preferred before the pair-wide ambiguity is raised.
        $arrangements=$this->repository->acceptedArrangementsForBooking((int)($lesson->booking_request_id??0),$ongoingCourseId);
        if(!$arrangements)$arrangements=$this->repository->acceptedArrangements((int)$lesson->student_id,(int)$lesson->teacher_id,$ongoingCourseId);
        if(count($arrangements)>1)throw new \InvalidArgumentException('continuation_arrangement_ambiguous');
        if(count($arrangements)===1)$arrangementId=(int)$arrangements[0]->id;
        $id=$this->repository->insertCase(array(
            'uid'=>Identifier::uid(),'reference_code'=>null,
            'intro_lesson_id'=>(int)$lesson->id,'intro_schedule_version_id'=>(int)$occurrence->id,
            'intro_starts_at_utc'=>(string)$occurrence->starts_at_utc,'intro_ends_at_utc'=>(string)$occurrence->ends_at_utc,
            'intro_timezone'=>(string)$occurrence->schedule_timezone,'intro_local_wall_date'=>(string)$occurrence->local_wall_date,'intro_local_wall_time'=>(string)$occurrence->local_wall_time,
            'student_id'=>(int)$lesson->student_id,'teacher_id'=>(int)$lesson->teacher_id,'course_id'=>$ongoingCourseId,
            'enrolment_id'=>$enrolmentId,'teacher_assignment_id'=>$assignmentId,'accepted_service_arrangement_id'=>$arrangementId,
            'rule_version'=>CanonicalContinuationRule::RULE_VERSION,
            'current_decision'=>$decision,'decision_at'=>$now,'case_version'=>1,'latest_decision_id'=>null,
            'created_at'=>$now,'created_by'=>$actor,'updated_at'=>$now,'updated_by'=>$actor,
        ));
        do_action('dzn_phase_2a2q_after_case_insert',(int)$lesson->id,$id);
        $case=$this->repository->caseById($id,true);
        if(!$case)throw new \RuntimeException('Continuation case persistence failed');
        return $case;
    }

    /**
     * The next weekly occurrence of one case's agreed slot and the capacity proof that the Teacher
     * is still free at it. Read-only: the operator re-open extends the payment window and does not
     * create a second reservation — one continuation case owns exactly one reservation by contract,
     * and its frozen expiry is what the integrity validator recomputes.
     *
     * @return array{starts_at_utc:string,ends_at_utc:string,occupied_ends_at_utc:string}
     */
    public function reopenCapacity(int $caseId,string $now):array{
        $case=$this->repository->caseById($caseId,false);
        if(!$case||(string)$case->current_decision!==CanonicalContinuationRule::DECISION_CONTINUE)throw new \InvalidArgumentException('continuation_closed');
        $slot=$this->repository->slotAuthorityForIntro((int)$case->intro_lesson_id,false);
        if(!$slot)throw new \InvalidArgumentException('first_regular_slot_authority_required');
        if((int)$slot->course_id!==(int)$case->course_id||(int)$slot->intro_lesson_id!==(int)$case->intro_lesson_id)throw new \InvalidArgumentException('canonical_continuation_integrity_conflict');
        $pattern=(object)array(
            'schedule_timezone'=>(string)$slot->schedule_timezone,
            'anchor_local_wall_date'=>(string)$slot->local_wall_date,
            'local_wall_time'=>(string)$slot->local_wall_time,
            'duration_minutes'=>(int)$slot->duration_minutes,
            'buffer_minutes'=>(int)$slot->buffer_minutes,
        );
        $next=(new CommercialPatternService())->intervalsFor($pattern,1,$now);
        if(!$next)throw new \RuntimeException('commercial_pattern_conflict');
        $row=$next[0];
        $occupancy=$this->occupancy->overlapping((int)$case->teacher_id,(string)$row['starts_at_utc'],(string)$row['occupied_ends_at_utc']);
        if($occupancy)throw $this->slotConflict((int)$case->teacher_id,$row,$occupancy,array(),array());
        $reservations=array();
        foreach($this->repository->overlappingEffectiveReservations((int)$case->teacher_id,(string)$row['starts_at_utc'],(string)$row['occupied_ends_at_utc'],$now)as$hold){
            if((int)$hold->continuation_case_id!==$caseId)$reservations[]=$hold;
        }
        if($reservations)throw $this->slotConflict((int)$case->teacher_id,$row,array(),$reservations,array());
        $claims=CommercialCapacityAuthority::conflictingClaims((int)$case->teacher_id,(string)$row['starts_at_utc'],(string)$row['occupied_ends_at_utc']);
        if($claims)throw $this->slotConflict((int)$case->teacher_id,$row,array(),array(),$claims);
        return $row;
    }

    /**
     * Operator-attested re-open of a lapsed hold under a fresh bounded rule window.
     *
     * The case owns exactly one reservation (UNIQUE continuation_case_id), so this updates that row
     * in place and never inserts a second one. The authorised weekly slot interval, its wall-clock
     * provenance and its owning decision are preserved; only the payment window, its rule and the
     * row version move. The Teacher's next weekly occurrence is checked first, so a slot that is
     * now occupied is refused rather than sold twice. A released hold is never revived.
     *
     * @return array{reservation_id:int,previous_expires_at:string,expires_at:string,next_occurrence_utc:string,days:int}
     */
    public function reopenReservation(int $caseId,int $days,int $actor):array{
        if($days<3||$days>14)throw new \InvalidArgumentException('continuation_reopen_days_invalid');
        if($actor<1)throw new \RuntimeException('Continuation actor unavailable');
        $this->repository->begin();
        try{
            $case=$this->repository->caseById($caseId,true);
            if(!$case)throw new \InvalidArgumentException('continuation_reopen_not_eligible');
            if((string)$case->current_decision!==CanonicalContinuationRule::DECISION_CONTINUE)throw new \InvalidArgumentException('continuation_closed');
            $now=gmdate('Y-m-d H:i:s');
            // Serialize the capacity proof and the window update under the same per-Teacher root
            // lock as canonical scheduling, so two lapsed cases for the same weekly slot cannot
            // both pass the read-only check before either commits.
            $this->schedules->ensureAndLockTeacherRoot((int)$case->teacher_id,$now,$actor);
            $capacity=$this->reopenCapacity($caseId,$now);
            $reservation=$this->repository->reservationForCase($caseId,true);
            if(!$reservation||!in_array((string)$reservation->state,array('active','expired'),true))throw new \InvalidArgumentException('continuation_reopen_not_eligible');
            if((string)$reservation->state==='active'&&!EmergencySuspensionService::deadlinePassed((string)$reservation->expires_at,$now))throw new \InvalidArgumentException('continuation_reopen_not_lapsed');
            $previous=(string)$reservation->expires_at;
            $expires=CanonicalContinuationRule::reopenExpiresAt($now,$days);
            $this->repository->reopenReservation(
                (int)$reservation->id,(int)$reservation->reservation_version,$expires,
                CanonicalContinuationRule::REOPEN_RULE_VERSION,$now,$actor
            );
            $this->repository->commit();
            return array(
                'reservation_id'=>(int)$reservation->id,'previous_expires_at'=>$previous,'expires_at'=>$expires,
                'next_occurrence_utc'=>(string)$capacity['starts_at_utc'],'days'=>$days,
            );
        }catch(\Throwable$e){
            $this->repository->rollback();
            throw $e;
        }
    }

    /**
     * Freeze the explicitly authorised first regular slot and hold it as real Teacher capacity.
     *
     * The interval comes only from the authoritative slot record — never from the introduction time.
     */
    private function holdFirstRegularSlot(object $case,int $decisionId,object $slotAuthority,object $context,string $now,int $actor):array{
        if((int)$slotAuthority->intro_lesson_id!==(int)$case->intro_lesson_id||(int)$slotAuthority->intro_schedule_version_id!==(int)$case->intro_schedule_version_id||(int)$slotAuthority->course_id!==(int)$case->course_id)throw new \InvalidArgumentException('canonical_continuation_integrity_conflict');
        $slot=array(
            'starts_at_utc'=>(string)$slotAuthority->starts_at_utc,'ends_at_utc'=>(string)$slotAuthority->ends_at_utc,'occupied_ends_at_utc'=>(string)$slotAuthority->occupied_ends_at_utc,
            'duration_minutes'=>(int)$slotAuthority->duration_minutes,'buffer_minutes'=>(int)$slotAuthority->buffer_minutes,
            'schedule_timezone'=>(string)$slotAuthority->schedule_timezone,'local_wall_date'=>(string)$slotAuthority->local_wall_date,'local_wall_time'=>(string)$slotAuthority->local_wall_time,
        );
        $expires=CanonicalContinuationRule::expiresAt((string)$context->occurrence->ends_at_utc);
        $existing=$this->repository->reservationForCase((int)$case->id,true);
        if($existing){
            if((string)$existing->starts_at_utc!==$slot['starts_at_utc']||!CanonicalContinuationRule::acceptsFrozenExpiry((string)$existing->expires_at,(string)$context->occurrence->ends_at_utc,$slot['starts_at_utc']))throw new \InvalidArgumentException('continuation_reservation_conflict');
            return array('reservation_id'=>(int)$existing->id,'state'=>(string)$existing->state,'expires_at'=>(string)$existing->expires_at,'starts_at_utc'=>(string)$existing->starts_at_utc,'ends_at_utc'=>(string)$existing->ends_at_utc,'capacity_effective'=>EmergencySuspensionService::continuationCapacityEffective((string)$existing->state,(string)$existing->expires_at,$now),'reused'=>true);
        }
        // Same per-Teacher serialization device and lock order as canonical Lesson scheduling.
        $this->schedules->ensureAndLockTeacherRoot((int)$case->teacher_id,$now,$actor);
        do_action('dzn_phase_2a2q_teacher_root_held','hold_first_regular_slot',(int)$case->teacher_id);
        $occupancy=$this->occupancy->overlapping((int)$case->teacher_id,$slot['starts_at_utc'],$slot['occupied_ends_at_utc']);
        $reservations=$this->repository->overlappingEffectiveReservations((int)$case->teacher_id,$slot['starts_at_utc'],$slot['occupied_ends_at_utc'],$now);
        // An interval already protected by a paid commercial commitment is not available to a new hold.
        $claims=CommercialCapacityAuthority::conflictingClaims((int)$case->teacher_id,$slot['starts_at_utc'],$slot['occupied_ends_at_utc']);
        $conflictDetail=null;
        $state=EmergencySuspensionService::continuationCapacityEffective('active',$expires,$now)?'active':'expired';
        if($occupancy||$reservations||$claims){
            // A deliberately attested slot fails closed on a genuine occupant: the operator names a
            // specific slot now and must see the clash. Only the automatically-derived post-intro
            // recurrence holds the promised anchor in `conflicted` (no capacity) so the offer and
            // payment link can still proceed while the slot is surfaced for rescheduling.
            if((string)$slotAuthority->authority_basis==='confirmed_booking_recurrence'){
                $conflictDetail=$this->conflictDetail((int)$case->teacher_id,$slot,$occupancy,$reservations,$claims);
                $state='conflicted';
            }else{
                throw $this->slotConflict((int)$case->teacher_id,$slot,$occupancy,$reservations,$claims);
            }
        }
        $id=$this->repository->insertReservation(array(
            'uid'=>Identifier::uid(),'continuation_case_id'=>(int)$case->id,'decision_id'=>$decisionId,
            'slot_authority_id'=>(int)$slotAuthority->id,
            'teacher_id'=>(int)$case->teacher_id,'student_id'=>(int)$case->student_id,'course_id'=>(int)$case->course_id,
            'source_intro_lesson_id'=>(int)$case->intro_lesson_id,'source_intro_schedule_version_id'=>(int)$case->intro_schedule_version_id,
            'starts_at_utc'=>$slot['starts_at_utc'],'ends_at_utc'=>$slot['ends_at_utc'],'occupied_ends_at_utc'=>$slot['occupied_ends_at_utc'],
            'duration_minutes'=>(int)$slot['duration_minutes'],'buffer_minutes'=>(int)$slot['buffer_minutes'],
            'schedule_timezone'=>$slot['schedule_timezone'],'local_wall_date'=>$slot['local_wall_date'],'local_wall_time'=>$slot['local_wall_time'],
            'reserved_at'=>$now,'expires_at'=>$expires,'state'=>$state,'conflict_detail'=>$conflictDetail,'rule_version'=>CanonicalContinuationRule::RULE_VERSION,
            'reservation_version'=>1,'created_at'=>$now,'created_by'=>$actor,'updated_at'=>$now,'updated_by'=>$actor,
        ));
        do_action('dzn_phase_2a2q_after_reservation_insert',(int)$case->id,$id);
        return array('reservation_id'=>$id,'state'=>$state,'expires_at'=>$expires,'starts_at_utc'=>$slot['starts_at_utc'],'ends_at_utc'=>$slot['ends_at_utc'],'capacity_effective'=>EmergencySuspensionService::continuationCapacityEffective($state,$expires,$now),'reused'=>false);
    }

    /**
     * Resolve a `conflicted` reservation into `active` once its slot is genuinely free.
     *
     * Re-checks occupancy, effective reservations and paid claims under the same teacher root lock;
     * if any occupant remains the operator keeps the descriptive refusal rather than a silent no-op.
     * Returns `resolved=false` when the reservation is no longer conflicted (idempotent).
     */
    public function resolveConflictedReservation(int $caseId,string $now,int $actor):array{
        $reservation=$this->repository->reservationForCase($caseId,true);
        if(!$reservation)throw new \InvalidArgumentException('continuation_reservation_required');
        if((string)$reservation->state!=='conflicted')return array('resolved'=>false,'state'=>(string)$reservation->state);
        $this->schedules->ensureAndLockTeacherRoot((int)$reservation->teacher_id,$now,$actor);
        $occupancy=$this->occupancy->overlapping((int)$reservation->teacher_id,(string)$reservation->starts_at_utc,(string)$reservation->occupied_ends_at_utc);
        $reservations=$this->repository->overlappingEffectiveReservations((int)$reservation->teacher_id,(string)$reservation->starts_at_utc,(string)$reservation->occupied_ends_at_utc,$now);
        $claims=CommercialCapacityAuthority::conflictingClaims((int)$reservation->teacher_id,(string)$reservation->starts_at_utc,(string)$reservation->occupied_ends_at_utc);
        if($occupancy||$reservations||$claims){
            $slot=array(
                'starts_at_utc'=>(string)$reservation->starts_at_utc,'ends_at_utc'=>(string)$reservation->ends_at_utc,'occupied_ends_at_utc'=>(string)$reservation->occupied_ends_at_utc,
                'duration_minutes'=>(int)$reservation->duration_minutes,'buffer_minutes'=>(int)$reservation->buffer_minutes,
                'schedule_timezone'=>(string)$reservation->schedule_timezone,'local_wall_date'=>(string)$reservation->local_wall_date,'local_wall_time'=>(string)$reservation->local_wall_time,
            );
            throw $this->slotConflict((int)$reservation->teacher_id,$slot,$occupancy,$reservations,$claims);
        }
        $this->repository->resolveReservation((int)$reservation->id,(int)$reservation->reservation_version,$now,$actor);
        return array('resolved'=>true,'state'=>'active');
    }

    /**
     * Move the agreed first-regular-class weekly slot to a replacement time chosen by the
     * administrator.
     *
     * The introductory occurrence, its lesson schedule version and the confirmation row are
     * never touched: only the slot authority wall clock and the case's single reservation
     * interval move in place, under the same capacity policy as an initial hold. An occupant
     * keeps the hold in `conflicted` when the authority basis is the confirmed booking
     * recurrence; an administrator-attested authority fails closed with `teacher_slot_conflict`.
     *
     * @param array{schedule_timezone:string,local_wall_date:string,local_wall_time:string,evidence_channel?:string,evidence_reference?:string,evidence_at?:string} $input
     * @return array{reservation_id:int,state:string,starts_at_utc:string,ends_at_utc:string,occupied_ends_at_utc:string,schedule_timezone:string,local_wall_date:string,local_wall_time:string,conflict_detail:?string,idempotent:bool}
     */
    public function moveFirstRegularSlot(int $introLessonId,array $input,string $key):array{
        $this->requireCapability(self::CAPABILITY_ADMIN);
        $actor=$this->actor();
        $evidence=$this->evidence($input);
        $timezone=Normalizer::timezone((string)($input['schedule_timezone']??''));
        $date=(string)($input['local_wall_date']??'');
        $time=(string)($input['local_wall_time']??'');
        if(preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/',$date)!==1)throw new \InvalidArgumentException('continuation_slot_wall_date_required');
        if(preg_match('/^[0-9]{2}:[0-9]{2}:[0-9]{2}$/',$time)!==1)throw new \InvalidArgumentException('continuation_slot_wall_time_required');
        $digest=CanonicalContinuationIdempotency::key($key);
        $facts=array(
            'domain'=>'canonical_continuation_v1','operation'=>'move_first_regular_slot',
            'intro_lesson_id'=>$introLessonId,'schedule_timezone'=>$timezone,
            'local_wall_date'=>$date,'local_wall_time'=>$time,
            'rule_version'=>CanonicalContinuationRule::RULE_VERSION,
            'evidence_reference_digest'=>$evidence['reference_digest'],
        );
        $payload=CanonicalContinuationIdempotency::payload($facts);
        $this->repository->begin();
        try{
            $command=$this->repository->command($digest);
            if($command!==null)return $this->replay($command,$payload,'move_first_regular_slot');
            $intro=$this->hydrateIntro($introLessonId,true);
            $case=$this->existingCase($introLessonId,true);
            if(!$case)throw new \InvalidArgumentException('continuation_case_missing');
            if((string)$case->current_decision!==CanonicalContinuationRule::DECISION_CONTINUE)throw new \InvalidArgumentException('continuation_not_active');
            $slot=$this->repository->slotAuthorityForIntro($introLessonId,true);
            if(!$slot)throw new \InvalidArgumentException('first_regular_slot_authority_required');
            $reservation=$this->repository->reservationForCase((int)$case->id,true);
            if(!$reservation)throw new \InvalidArgumentException('continuation_reservation_required');
            if((string)$reservation->state==='released')throw new \InvalidArgumentException('continuation_reopen_not_eligible');
            $duration=(int)$slot->duration_minutes;
            $buffer=(int)$slot->buffer_minutes;
            $clock=CanonicalContinuationRule::resolveWallClock($timezone,$date,$time,$duration,$buffer);
            $now=gmdate('Y-m-d H:i:s');
            if($clock['starts_at_utc']<=(string)$intro->occurrence->ends_at_utc)throw new \InvalidArgumentException('first_regular_slot_not_after_introduction');
            if($clock['starts_at_utc']<=$now)throw new \InvalidArgumentException('first_regular_slot_not_future');
            $teacherId=(int)$case->teacher_id;
            $this->schedules->ensureAndLockTeacherRoot($teacherId,$now,$actor);
            do_action('dzn_phase_2a2q_teacher_root_held',$teacherId);
            $occupancy=$this->occupancy->overlapping($teacherId,$clock['starts_at_utc'],$clock['occupied_ends_at_utc']);
            $reservations=$this->repository->overlappingEffectiveReservations($teacherId,$clock['starts_at_utc'],$clock['occupied_ends_at_utc'],$now);
            $reservations=array_values(array_filter($reservations,static function(object $row)use($case):bool{return(int)$row->continuation_case_id!==(int)$case->id;}));
            $claims=CommercialCapacityAuthority::conflictingClaims($teacherId,$clock['starts_at_utc'],$clock['occupied_ends_at_utc']);
            $conflictDetail=null;
            $state=EmergencySuspensionService::continuationCapacityEffective((string)$reservation->state,(string)$reservation->expires_at,$now)?'active':'expired';
            if($occupancy||$reservations||$claims){
                if((string)$slot->authority_basis==='confirmed_booking_recurrence'){
                    $conflictDetail=$this->conflictDetail($teacherId,$clock,$occupancy,$reservations,$claims);
                    $state='conflicted';
                }else{
                    throw $this->slotConflict($teacherId,$clock,$occupancy,$reservations,$claims);
                }
            }
            $this->repository->moveReservation((int)$reservation->id,(int)$reservation->reservation_version,array(
                'starts_at_utc'=>$clock['starts_at_utc'],'ends_at_utc'=>$clock['ends_at_utc'],'occupied_ends_at_utc'=>$clock['occupied_ends_at_utc'],
                'schedule_timezone'=>$timezone,'local_wall_date'=>$date,'local_wall_time'=>$time,
                'state'=>$state,'conflict_detail'=>$conflictDetail,'rule_version'=>CanonicalContinuationRule::RULE_VERSION,
            ),$now,$actor);
            $this->repository->updateSlotAuthority((int)$slot->id,array(
                'schedule_timezone'=>$timezone,'local_wall_date'=>$date,'local_wall_time'=>$time,
                'starts_at_utc'=>$clock['starts_at_utc'],'ends_at_utc'=>$clock['ends_at_utc'],'occupied_ends_at_utc'=>$clock['occupied_ends_at_utc'],
                'reason_code'=>'rescheduled_agreement','rule_version'=>CanonicalContinuationRule::RULE_VERSION,
                'recorded_at'=>$now,'recorded_by'=>$actor,
            ));
            $this->writeCommand($this->commandRow($digest,$payload,'move_first_regular_slot',$facts,$case,(int)$reservation->id,(int)$reservation->decision_id,null,$state,$now,$actor));
            $this->repository->commit();
            return array(
                'reservation_id'=>(int)$reservation->id,'state'=>$state,
                'starts_at_utc'=>$clock['starts_at_utc'],'ends_at_utc'=>$clock['ends_at_utc'],'occupied_ends_at_utc'=>$clock['occupied_ends_at_utc'],
                'schedule_timezone'=>$timezone,'local_wall_date'=>$date,'local_wall_time'=>$time,
                'conflict_detail'=>$conflictDetail,'idempotent'=>false,
            );
        }catch(\Throwable $exception){
            $this->repository->rollback();
            if($this->repository->duplicate($exception)){
                $command=$this->repository->command($digest);
                if($command!==null)return $this->replay($command,$payload,'move_first_regular_slot');
            }
            throw$exception;
        }
    }

    /**
     * Q-R1-1 delayed convergence: turn an already-recorded continuing decision into the hold.
     *
     * The original Student decision is never rewritten or duplicated; the reservation references it.
     * A case that is no longer eligible simply keeps its correct history and the slot authority stands
     * alone (a legitimate standalone state). A capacity conflict throws, so the whole transaction —
     * including the slot authority — rolls back and no false success can be recorded.
     */
    private function convergeExistingCase(?object $case,string $requiredDecision,object $slotAuthority,object $context,string $now,int $actor):array{
        if(!$case)return array('converged'=>false,'reason'=>'no_continuation_case','case_id'=>null,'reservation_id'=>null,'decision_id'=>null);
        if((string)$case->current_decision!==$requiredDecision)return array('converged'=>false,'reason'=>'continuation_not_active','case_id'=>(int)$case->id,'reservation_id'=>null,'decision_id'=>null);
        if($this->repository->reservationForCase((int)$case->id,true))return array('converged'=>false,'reason'=>'reservation_already_exists','case_id'=>(int)$case->id,'reservation_id'=>null,'decision_id'=>null);
        $decisionId=(int)$case->latest_decision_id;
        if($decisionId<1)throw new \InvalidArgumentException('canonical_continuation_integrity_conflict');
        $reservation=$this->holdFirstRegularSlot($case,$decisionId,$slotAuthority,$context,$now,$actor);
        $this->resolveMissingSlotRequirement($case,$now,$actor);
        return array('converged'=>true,'reason'=>'converged','case_id'=>(int)$case->id,'reservation_id'=>(int)$reservation['reservation_id'],'decision_id'=>$decisionId);
    }

    /** Resolve the missing-slot administrator requirement append-preservingly; history is never deleted. */
    private function resolveMissingSlotRequirement(object $case,string $now,int $actor):void{
        foreach($this->repository->interventionsForCase((int)$case->id,true)as$intervention){
            if((string)$intervention->reason_code!=='first_regular_slot_authority_required')continue;
            if((string)$intervention->state!=='required')continue;
            $this->repository->resolveIntervention((int)$intervention->id,$now,$actor);
            do_action('dzn_phase_2a2q_after_intervention_resolve',(int)$case->id,(int)$intervention->id);
        }
    }

    /** A non-holding decision releases any active hold so capacity is never leaked to a non-continuing case. */
    private function releaseReservation(object $case,string $now,int $actor):void{
        $reservation=$this->repository->reservationForCase((int)$case->id,true);
        if(!$reservation||(string)$reservation->state==='released')return;
        // A non-continuing decision ends the hold for every state: an active hold releases
        // capacity, while a lapsed or conflicted hold becomes terminal so no later operator
        // recovery can revive a continuation the Student or booking closure already ended.
        $this->repository->setReservationState((int)$reservation->id,(int)$reservation->reservation_version,'released',$now,$actor);
    }

    private function recordDecision(object $case,string $decision,string $source,array $evidence,string $basis,?int $principalId,?int $grantId,string $now,int $actor,?string $feedback=null):int{
        $sequence=$this->repository->maxDecisionSequence((int)$case->id)+1;
        $id=$this->repository->insertDecision(array(
            'uid'=>Identifier::uid(),'continuation_case_id'=>(int)$case->id,'decision_sequence'=>$sequence,
            'decision'=>$decision,'source'=>$source,'actor_basis'=>$basis,'actor_user_id'=>$actor,
            'principal_link_id'=>$principalId,'guardian_grant_id'=>$grantId,'feedback_reason'=>$feedback,
            'evidence_channel'=>$evidence['channel'],'evidence_reference_digest'=>$evidence['digest'],
            'evidence_at'=>$evidence['at'],'occurred_at'=>$now,'recorded_at'=>$now,'created_at'=>$now,'created_by'=>$actor,
        ));
        do_action('dzn_phase_2a2q_after_decision_insert',(int)$case->id,$id);
        $this->repository->updateCaseDecision((int)$case->id,(int)$case->case_version,$decision,$id,$now,$actor);
        $case->case_version=(int)$case->case_version+1;
        $case->current_decision=$decision;
        $case->latest_decision_id=$id;
        $case->decision_at=$now;
        return $id;
    }

    private function recordIntervention(object $case,int $decisionId,string $reason,string $now,int $actor):int{
        if(!in_array($reason,CanonicalContinuationRule::INTERVENTION_REASONS,true))throw new \InvalidArgumentException('Controlled intervention reason required');
        $id=$this->repository->insertIntervention(array(
            'uid'=>Identifier::uid(),'continuation_case_id'=>(int)$case->id,'decision_id'=>$decisionId,
            'reason_code'=>$reason,'state'=>'required',
            'student_id'=>(int)$case->student_id,'teacher_id'=>(int)$case->teacher_id,'intro_lesson_id'=>(int)$case->intro_lesson_id,
            'raised_at'=>$now,'raised_by'=>$actor,
        ));
        do_action('dzn_phase_2a2q_after_intervention_insert',(int)$case->id,$id);
        return $id;
    }

    /**
     * Student/guardian authority reuses the Phase-F model (no second guardian system).
     *
     * The Student's current acceptance capacity classification decides which authority applies: an
     * adult acts through their own active principal link, a minor through an active guardian
     * representative grant. Authority is never inferred from email, display name or payload.
     */
    private function assertOngoingCourse(object $context,int $ongoingCourseId):void{
        $introCourse=$this->repository->course((int)$context->lesson->course_id);
        $ongoing=$this->repository->course($ongoingCourseId);
        if(!$introCourse||!$ongoing)throw new \InvalidArgumentException('ongoing_course_required');
        if((int)$ongoing->instrument_id!==(int)$introCourse->instrument_id)throw new \InvalidArgumentException('ongoing_course_instrument_conflict');
        if((string)$ongoing->status!=='active'||$ongoing->archived_at!==null)throw new \InvalidArgumentException('ongoing_course_required');
        if($ongoingCourseId===(int)$context->lesson->course_id){
            if((string)$ongoing->course_type!=='introductory')throw new \InvalidArgumentException('ongoing_course_required');
        }elseif((string)$ongoing->course_type!=='standard')throw new \InvalidArgumentException('ongoing_course_required');
    }

    private function studentAuthority(int $studentId,int $actor,bool $lock):array{
        $classification=$this->repository->studentCapacityClassification($studentId);
        $value=$classification?(string)($classification->classification??''):'';
        if(!in_array($value,array('adult','minor'),true))throw new \InvalidArgumentException('student_capacity_classification_required');
        if($value==='adult'){
            $link=$this->repository->activePrincipalLink($studentId,$actor,$lock);
            if(!$link)throw new \RuntimeException('Unauthorized');
            return array('basis'=>'adult_principal','principal_id'=>(int)$link->id,'grant_id'=>null);
        }
        $grant=$this->repository->activeGuardianGrant($studentId,$actor,gmdate('Y-m-d H:i:s'),CanonicalContinuationValidator::GUARDIAN_SCOPE,$lock);
        if(!$grant)throw new \RuntimeException('Unauthorized');
        return array('basis'=>'guardian_representative','principal_id'=>null,'grant_id'=>(int)$grant->id);
    }

    private function evidence(array $input):array{
        $channel=(string)($input['evidence_channel']??'');
        if(!in_array($channel,self::CHANNELS,true))throw new \InvalidArgumentException('Controlled evidence channel required');
        $at=(string)($input['evidence_at']??gmdate('Y-m-d H:i:s'));
        if(!CanonicalContinuationValidator::utc($at)||$at>gmdate('Y-m-d H:i:s'))throw new \InvalidArgumentException('Valid past-or-present UTC evidence time required');
        $reference=(string)($input['evidence_reference']??'');
        if(trim($reference)==='')throw new \InvalidArgumentException('Evidence reference required');
        return array('channel'=>$channel,'at'=>$at,'digest'=>CanonicalContinuationIdempotency::evidence($reference));
    }

    private function feedbackReason(string $decision,array $input):?string{
        $reason=$input['feedback_reason']??null;
        if($decision!==CanonicalContinuationRule::DECISION_NOT_CONTINUING){
            if($reason!==null&&$reason!=='')throw new \InvalidArgumentException('Feedback is only recorded when not continuing');
            return null;
        }
        if($reason===null||$reason==='')return null;
        $reason=(string)$reason;
        if(!in_array($reason,CanonicalContinuationRule::FEEDBACK_REASONS,true))throw new \InvalidArgumentException('Controlled feedback reason required');
        return $reason;
    }

    private function assertAggregate(int $caseId,bool $lock):void{
        if(!CanonicalContinuationValidator::validForCase($caseId,$this->repository,$lock))throw new \InvalidArgumentException('canonical_continuation_integrity_conflict');
    }

    /**
     * Name the specific fact that makes an aggregate invalid, so an operator can act on it.
     * The validator is a single boolean by design; this reads the same records without writing.
     */
    /**
     * Record that an administrator closed a continuation whose aggregate no longer validates.
     *
     * The validator proves structural coherence only. When the introduction has left the legacy
     * model that proof can never succeed again, so the closure is allowed and this audit row is the
     * evidence that an administrator ended an inconsistent case deliberately.
     */
    private function recordAggregateOverride(int $caseId,int $introLessonId,int $actor,string $now,string $digest):void{
        global $wpdb;
        $inserted=$wpdb->insert($wpdb->prefix.'dzn_platform_audit_events',array(
            'aggregate_type'=>'canonical_continuation','aggregate_id'=>$caseId,
            'event_type'=>'canonical_continuation.inconsistent_case_closed',
            'actor_type'=>'administrator','actor_id'=>$actor,
            'reason_code'=>'canonical_continuation_integrity_conflict',
            'safe_detail'=>function_exists('wp_json_encode')?wp_json_encode(array('case_id'=>$caseId,'intro_lesson_id'=>$introLessonId,'command_key_digest'=>$digest)):json_encode(array('case_id'=>$caseId,'intro_lesson_id'=>$introLessonId)),
            'idempotency_key'=>hash_hmac('sha256','canonical-continuation-override:'.$digest,wp_salt('dzn_platform_audit')),
            'occurred_at'=>$now,
        ));
        if($inserted===false)throw new \RuntimeException('continuation_override_audit_failed');
    }

    private function guardAggregate(int $caseId,bool $lock):void{
        if(CanonicalContinuationValidator::validForCase($caseId,$this->repository,$lock))return;
        $case=$this->repository->caseById($caseId,false);
        if(!$case)throw new \InvalidArgumentException('continuation_case_missing');
        $lesson=$this->repository->introductoryLesson((int)$case->intro_lesson_id,false);
        if(!$lesson)throw new \InvalidArgumentException('continuation_case_lesson_missing');
        if((int)$lesson->student_id!==(int)$case->student_id||(int)$lesson->teacher_id!==(int)$case->teacher_id)throw new \InvalidArgumentException('continuation_case_source_changed');
        if((int)$lesson->current_schedule_version_id!==(int)$case->intro_schedule_version_id)throw new \InvalidArgumentException('continuation_case_occurrence_changed');
        $decisions=$this->repository->decisionsForCase($caseId,false);
        if(!$decisions)throw new \InvalidArgumentException('continuation_case_decision_missing');
        $last=$decisions[count($decisions)-1];
        if((int)$case->latest_decision_id!==(int)$last->id||(string)$case->current_decision!==(string)$last->decision)throw new \InvalidArgumentException('continuation_case_decision_missing');
        if((string)$case->decision_at!==(string)$last->occurred_at)throw new \InvalidArgumentException('continuation_case_decision_missing');
        if($case->enrolment_id!==null||$case->teacher_assignment_id!==null){
            $enrolment=$case->enrolment_id===null?null:$this->repository->caseEnrolmentForValidation((int)$case->enrolment_id);
            $assignment=$case->teacher_assignment_id===null?null:$this->repository->assignmentByIdForValidation((int)$case->teacher_assignment_id);
            if(($case->enrolment_id!==null&&!$enrolment)||($case->teacher_assignment_id!==null&&!$assignment))throw new \InvalidArgumentException('continuation_case_lineage_changed');
            if($assignment&&$enrolment&&(int)$assignment->enrolment_id!==(int)$enrolment->id)throw new \InvalidArgumentException('continuation_case_lineage_changed');
        }
        throw new \InvalidArgumentException('canonical_continuation_integrity_conflict');
    }

    private function commandRow(string $digest,string $payload,string $operation,array $facts,object $case,?int $reservationId,?int $decisionId,?int $interventionId,string $state,string $now,int $actor):array{
        return array(
            'uid'=>Identifier::uid(),'command_domain'=>'canonical_continuation_v1','operation'=>$operation,
            'command_key_digest'=>$digest,'command_payload_digest'=>$payload,
            'continuation_case_id'=>(int)$case->id,'intro_lesson_id'=>(int)$case->intro_lesson_id,
            'student_id'=>(int)$case->student_id,'teacher_id'=>(int)$case->teacher_id,
            'result_decision_id'=>$decisionId,'result_reservation_id'=>$reservationId,'result_intervention_id'=>$interventionId,
            'result_slot_authority_id'=>null,
            'result_state'=>$state,'created_at'=>$now,'created_by'=>$actor,
        );
    }

    /** Durable digest-only command evidence; the deterministic boundary is injectable for failure tests. */
    private function writeCommand(array $row):int{
        do_action('dzn_phase_2a2q_after_command_insert',$row['operation']);
        return $this->repository->insertCommand($row);
    }

    /** Exact replay compares the complete expected command payload; there is no nullable-digest bypass. */
    private function replay(object $command,string $payload,string $operation):array{
        if(!hash_equals((string)$command->command_payload_digest,$payload))throw new \RuntimeException('Idempotency conflict');
        if((string)$command->command_domain!=='canonical_continuation_v1'||(string)$command->operation!==$operation)throw new \RuntimeException('Contaminated continuation command');
        return array(
            'case_id'=>$command->continuation_case_id===null?null:(int)$command->continuation_case_id,
            'operation'=>$operation,'idempotent'=>true,
            'decision_id'=>$command->result_decision_id===null?null:(int)$command->result_decision_id,
            'reservation_id'=>$command->result_reservation_id===null?null:(int)$command->result_reservation_id,
            'intervention_id'=>$command->result_intervention_id===null?null:(int)$command->result_intervention_id,
            'slot_authority_id'=>$command->result_slot_authority_id===null?null:(int)$command->result_slot_authority_id,
            'state'=>(string)$command->result_state,
        );
    }

    private function requireCapability(string $capability):void{if(!current_user_can($capability))throw new \RuntimeException('Unauthorized');}
    private function actor():int{$id=get_current_user_id();if($id<1)throw new \RuntimeException('Continuation actor unavailable');return$id;}

    /**
     * Build the structured `teacher_slot_conflict` explanation naming exactly what occupies the
     * weekly slot: a confirmed intro booking, a concrete Lesson, an active continuation reservation
     * from another case, or a protected paid commercial interval. The bare code stays in
     * `getMessage()` so every existing catch site is unaffected.
     *
     * @param list<array{lesson_id:int,starts_at_utc:string,occupied_ends_at_utc:string,kind?:string}> $occupancy
     * @param list<object> $reservations
     * @param list<object> $claims
     */
    private function slotConflict(int $teacherId,array $slot,array $occupancy,array $reservations,array $claims):ContinuationCapacityConflictException{
        return new ContinuationCapacityConflictException('teacher_slot_conflict',$this->conflictDetail($teacherId,$slot,$occupancy,$reservations,$claims));
    }

    /** Build the single-line operator detail naming each occupant of a conflicted weekly slot. */
    private function conflictDetail(int $teacherId,array $slot,array $occupancy,array $reservations,array $claims):string{
        $parts=array();
        foreach($occupancy as $row){
            $kind=(($row['kind']??'')==='booking_confirmation')?'confirmed intro booking #':'lesson #';
            $parts[]=$kind.(int)$row['lesson_id'].' ('.self::utcShort((string)$row['starts_at_utc']).'–'.self::utcShort((string)$row['occupied_ends_at_utc']).' UTC)';
        }
        foreach($reservations as $hold){
            $parts[]='continuation reservation #'.(int)$hold->id.' case #'.(int)$hold->continuation_case_id.' ('.self::utcShort((string)$hold->starts_at_utc).'–'.self::utcShort((string)$hold->occupied_ends_at_utc).' UTC)';
        }
        foreach($claims as $interval){
            $parts[]='paid claim #'.(int)$interval->claim_id.' interval #'.(int)$interval->id.' ('.self::utcShort((string)$interval->starts_at_utc).'–'.self::utcShort((string)$interval->occupied_ends_at_utc).' UTC)';
        }
        return 'Teacher #'.$teacherId.' '.$this->slotLabel($slot).' conflicts with: '.implode('; ',array_slice($parts,0,4));
    }

    /** Single-line weekly-slot label preferring the local wall clock, falling back to the UTC anchor. */
    private function slotLabel(array $slot):string{
        if(((string)($slot['local_wall_date']??''))!==''&&((string)($slot['local_wall_time']??''))!==''){
            $tz=((string)($slot['schedule_timezone']??''))!==''?' ('.(string)$slot['schedule_timezone'].')':'';
            return 'weekly slot '.(string)$slot['local_wall_date'].' '.(string)$slot['local_wall_time'].$tz;
        }
        return 'weekly slot '.self::utcShort((string)($slot['starts_at_utc']??'')).' UTC';
    }

    /** UTC DB timestamp to the minute (`Y-m-d H:i`), so the operator detail stays compact. */
    private static function utcShort(string $utc):string{return strlen($utc)>=16?substr($utc,0,16):$utc;}
}
