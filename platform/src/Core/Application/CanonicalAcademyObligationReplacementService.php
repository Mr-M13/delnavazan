<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalAcademyObligationRepository,CanonicalLessonAuthorityRepository,CanonicalLessonDeliveryRepository,CanonicalLessonScheduleRepository};
use Delnavazan\Platform\Portals\PortalReadQuery;

/**
 * Explicit academy-owed replacement scheduling and issuance for one canonical obligation.
 *
 * The service composes the canonical Lesson and Schedule authorities in one transaction. It never
 * selects a date or time: the operator chooses the exact local wall clock and timezone, and the
 * existing schedule authority validates availability, Student/Teacher occupancy and capacity. One
 * obligation can produce exactly one replacement Lesson, the Student replacement allowance is not
 * consumed, and a repeated request with the same key replays instead of creating a duplicate.
 */
final class CanonicalAcademyObligationReplacementService {
    public const READ_CAPABILITY='dzn_manage_canonical_lesson_delivery';
    public const ISSUE_CAPABILITIES=array(
        'dzn_manage_canonical_lessons',
        'dzn_manage_canonical_lesson_schedules',
        'dzn_manage_canonical_lesson_delivery',
    );
    private const CHANNELS=array('staff_record','authenticated_platform','document_reference');

    public function __construct(
        private ?CanonicalLessonAuthorityRepository $lessons=null,
        private ?CanonicalLessonScheduleRepository $schedules=null,
        private ?CanonicalAcademyObligationRepository $obligations=null,
        private ?TeacherAvailabilityService $availability=null
    ){
        $this->lessons??=new CanonicalLessonAuthorityRepository();
        $this->schedules??=new CanonicalLessonScheduleRepository();
        $this->obligations??=new CanonicalAcademyObligationRepository();
        $this->availability??=new TeacherAvailabilityService();
    }

    public static function canRead():bool{return current_user_can(self::READ_CAPABILITY);}
    public static function canSchedule():bool{
        foreach(self::ISSUE_CAPABILITIES as$capability)if(!current_user_can($capability))return false;
        return true;
    }

    /**
     * Validated obligation and replacement status for one canonical Lesson.
     *
     * @return array{available:bool,reason:string,rows:array<int,array<string,mixed>>}
     */
    public function forLesson(int $lessonId):array{
        if(!self::canRead())return array('available'=>false,'reason'=>'permission','rows'=>array());
        if($lessonId<1)return array('available'=>true,'reason'=>'','rows'=>array());
        try{
            $lesson=PortalReadQuery::guard(fn()=>$this->lessons->lesson($lessonId));
            if(!$lesson||(string)($lesson->record_model??'')!=='canonical_term_lesson_v1')return array('available'=>true,'reason'=>'','rows'=>array());
            $rows=PortalReadQuery::guard(fn()=>$this->obligations->forLesson($lessonId));
            if(!$rows)return array('available'=>true,'reason'=>'','rows'=>array());
            if(!CanonicalAcademyObligationValidator::validForLesson($lessonId,$this->obligations,$this->lessons,new CanonicalLessonDeliveryRepository()))return array('available'=>false,'reason'=>'integrity','rows'=>array());
            $result=array();
            foreach($rows as$obligation){
                if((string)($obligation->state??'')!=='owed')continue;
                $result[]=$this->status($obligation,$lesson);
            }
            return array('available'=>true,'reason'=>'','rows'=>$result);
        }catch(\Throwable){
            return array('available'=>false,'reason'=>'unavailable','rows'=>array());
        }
    }

    /** Read-only preview: blockers, existing replacement link and availability context; no date is chosen. */
    public function preview(int $obligationId):array{
        if(!self::canRead())throw new \RuntimeException('Unauthorized');
        if($obligationId<1)throw new \InvalidArgumentException('academy_obligation_required');
        $obligation=PortalReadQuery::guard(fn()=>$this->obligations->obligation($obligationId));
        if(!$obligation)throw new \InvalidArgumentException('academy_obligation_required');
        $lesson=PortalReadQuery::guard(fn()=>$this->lessons->lesson((int)$obligation->source_lesson_id));
        if(!$lesson||(string)($lesson->record_model??'')!=='canonical_term_lesson_v1')throw new \InvalidArgumentException('academy_obligation_required');
        if(!CanonicalAcademyObligationValidator::validForLesson((int)$lesson->id,$this->obligations,$this->lessons,new CanonicalLessonDeliveryRepository()))throw new \InvalidArgumentException('canonical_obligation_integrity_conflict');
        $rows=PortalReadQuery::guard(fn()=>$this->obligations->forLesson((int)$lesson->id));
        $matched=null;
        foreach($rows as$row)if((int)($row->id??0)===$obligationId)$matched=$row;
        if(!$matched||(string)($matched->state??'')!=='owed')throw new \InvalidArgumentException('academy_obligation_required');
        return $this->status($matched,$lesson);
    }

    /**
     * Create and schedule one academy-owed replacement Lesson atomically.
     *
     * @return array{obligation_id:int,lesson_id:int,schedule_version_id:int,created:bool,idempotent:bool}
     */
    public function issue(int $obligationId,array $input,string $rawKey):array{
        if(!self::canSchedule())throw new \RuntimeException('Unauthorized');
        if($obligationId<1)throw new \InvalidArgumentException('academy_obligation_required');
        $key=trim($rawKey);
        if($key===''||strlen($key)>191)throw new \InvalidArgumentException('owed_replacement_request_key_required');
        $prepared=$this->scheduleInput($input);
        $hint=PortalReadQuery::guard(fn()=>$this->obligations->obligation($obligationId));
        if(!$hint||(string)($hint->state??'')!=='owed')throw new \InvalidArgumentException('academy_obligation_required');
        $sourceHint=PortalReadQuery::guard(fn()=>$this->lessons->lesson((int)$hint->source_lesson_id));
        if(!$sourceHint||(string)($sourceHint->record_model??'')!=='canonical_term_lesson_v1')throw new \InvalidArgumentException('academy_obligation_required');
        $termId=(int)$sourceHint->term_id;$studentId=(int)$sourceHint->student_id;$enrolmentId=(int)$sourceHint->enrolment_id;
        $actor=(int)get_current_user_id();
        if($actor<1)throw new \RuntimeException('Canonical obligation replacement actor unavailable');
        $at=(string)$prepared['evidence_at'];
        $evidence=array('evidence_channel'=>(string)$prepared['evidence_channel'],'evidence_reference'=>(string)$prepared['evidence_reference'],'evidence_at'=>$at);
        $schedule=$prepared['schedule']+array(
            'reason_code'=>'academy_obligation_replacement',
            'evidence_channel'=>(string)$prepared['evidence_channel'],
            'evidence_reference'=>(string)$prepared['evidence_reference'],
            'evidence_at'=>$at,
        );
        $this->lessons->begin();
        try{
            // Global lock order: Student scheduling root -> identity root -> Enrolment/Term/Lesson
            // -> schedule versions -> Assignment -> Teacher lock -> Teacher scheduling root.
            $this->schedules->ensureAndLockStudentRoot($studentId,gmdate('Y-m-d H:i:s'),$actor);
            do_action('dzn_canonical_owed_replacement_after_student_root_lock',$obligationId,$studentId);
            $assignment=PortalReadQuery::guard(fn()=>$this->lessons->assignment($enrolmentId));
            if(!$assignment||(string)($assignment->state??'')!=='assigned')throw new \InvalidArgumentException('stale_teacher_assignment');
            $assignmentId=(int)$assignment->id;
            $created=(new CanonicalLessonAuthorityService($this->lessons))->createOwedReplacementWithinTransaction(
                $termId,$assignmentId,(int)$sourceHint->id,$obligationId,$evidence,$key.':lesson'
            );
            $lessonId=(int)($created['lesson_id']??0);
            if($lessonId<1)throw new \RuntimeException('owed_replacement_creation_failed');
            $scheduled=(new CanonicalLessonScheduleService())->scheduleWithinTransaction($lessonId,$assignmentId,$schedule,$key.':schedule');
            $versionId=(int)($scheduled['schedule_version_id']??0);
            if($versionId<1)throw new \RuntimeException('owed_replacement_schedule_failed');
            $lessonCreated=!empty($created['created']);
            $scheduleCreated=!empty($scheduled['created']);
            if($lessonCreated!==$scheduleCreated)throw new \RuntimeException('owed_replacement_replay_conflict');
            $this->lessons->commit();
            return array(
                'obligation_id'=>$obligationId,
                'lesson_id'=>$lessonId,
                'schedule_version_id'=>$versionId,
                'created'=>$lessonCreated,
                'idempotent'=>!$lessonCreated,
            );
        }catch(\Throwable $error){
            $this->lessons->rollback();
            if($this->lessons->duplicate($error)==='canonical_replacement_origin')throw new \InvalidArgumentException('owed_replacement_already_issued');
            throw $error;
        }
    }

    /** @return array<string,mixed> */
    private function status(object $obligation,object $lesson):array{
        $replacement=PortalReadQuery::guard(fn()=>$this->lessons->replacementByOrigin((int)$lesson->id));
        $replacementInfo=null;
        if($replacement){
            $commands=PortalReadQuery::guard(fn()=>$this->lessons->replacementCreationCommands((int)$replacement->id));
            $isOwed=false;
            foreach($commands as$command)if((string)($command->operation??'')===CanonicalOwedReplacementValidator::OPERATION&&(int)($command->result_lesson_id??0)===(int)$replacement->id)$isOwed=true;
            $version=PortalReadQuery::guard(fn()=>$this->schedules->applicableVersion((int)$replacement->id));
            $replacementInfo=array(
                'lesson_id'=>(int)$replacement->id,
                'reference'=>(string)($replacement->reference_code ?: 'Class '.(int)$replacement->id),
                'uid'=>(string)($replacement->uid??''),
                'lesson_type'=>(string)($replacement->lesson_type??''),
                'lifecycle_state'=>(string)($replacement->lifecycle_state??''),
                'archived'=>$replacement->archived_at!==null,
                'is_owed_replacement'=>$isOwed,
                'schedule'=>$version?array(
                    'version_id'=>(int)$version->id,
                    'starts_at_utc'=>(string)$version->starts_at_utc,
                    'ends_at_utc'=>(string)$version->ends_at_utc,
                    'schedule_timezone'=>(string)$version->schedule_timezone,
                    'local_wall_date'=>(string)$version->local_wall_date,
                    'local_wall_time'=>(string)$version->local_wall_time,
                ):null,
            );
        }
        $blockers=array();
        if($replacement)$blockers[]='owed_replacement_already_issued';
        if(!in_array((string)($lesson->lesson_type??''),array('standard',CanonicalOwedReplacementValidator::LESSON_TYPE),true))$blockers[]='owed_replacement_origin_not_eligible';
        $term=PortalReadQuery::guard(fn()=>$this->lessons->term((int)$lesson->term_id));
        if(!$term||(string)($term->record_model??'')!=='canonical_enrolment_term_v1'||(string)($term->lifecycle_state??'')!=='current'||(int)($term->applicable_slot??0)!==1||$term->archived_at!==null)$blockers[]='term_not_current';
        $enrolment=PortalReadQuery::guard(fn()=>$this->lessons->enrolment((int)$lesson->enrolment_id));
        if(!$enrolment||(string)($enrolment->record_model??'')!=='canonical_student_course_v1'||(string)($enrolment->lifecycle_state??'')!=='current'||(int)($enrolment->applicable_slot??0)!==1||$enrolment->archived_at!==null)$blockers[]='enrolment_not_current';
        $assignment=PortalReadQuery::guard(fn()=>$this->lessons->assignment((int)$lesson->enrolment_id));
        $expectedAssignment=0;$teacherId=0;
        if(!$assignment||(string)($assignment->state??'')!=='assigned'){
            $blockers[]='stale_teacher_assignment';
        }else{
            $expectedAssignment=(int)$assignment->id;$teacherId=(int)$assignment->teacher_id;
            $teacher=PortalReadQuery::guard(fn()=>$this->lessons->teacher($teacherId));
            if(!$teacher||$teacher->archived_at!==null)$blockers[]='teacher_not_available';
        }
        $availabilityTimezone=null;
        if($teacherId>0){
            try{$availabilityTimezone=$this->availability->profileTimezone($teacherId);}catch(\Throwable){$availabilityTimezone=null;}
            if(EmergencySuspensionService::occurrenceSuspended($teacherId,gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s',time()+86400)))$blockers[]='academy_suspension_active';
        }
        $blockers=array_values(array_unique($blockers));
        return array(
            'obligation_id'=>(int)$obligation->id,
            'source_lesson_id'=>(int)$lesson->id,
            'source_reference'=>(string)($lesson->reference_code ?: 'Class '.(int)$lesson->id),
            'source_kind'=>(string)($obligation->source_kind??''),
            'source_lesson_type'=>(string)($lesson->lesson_type??''),
            'source_state'=>(string)($lesson->lifecycle_state??''),
            'recorded_at'=>(string)($obligation->recorded_at??''),
            'term_id'=>(int)$lesson->term_id,
            'enrolment_id'=>(int)$lesson->enrolment_id,
            'course_id'=>(int)$lesson->course_id,
            'expected_assignment_id'=>$expectedAssignment,
            'teacher_id'=>$teacherId,
            'availability_timezone'=>$availabilityTimezone,
            'replacement'=>$replacementInfo,
            'replacement_already_exists'=>$replacement!==null,
            'can_issue'=>$replacement===null&&$blockers===array()&&self::canSchedule(),
            'blockers'=>$blockers,
            'requires_explicit_schedule'=>true,
            'selected_local_date'=>null,
            'selected_local_time'=>null,
        );
    }

    /** @return array{schedule:array<string,mixed>,evidence_channel:string,evidence_reference:string,evidence_at:string} */
    private function scheduleInput(array $input):array{
        $timezoneRaw=trim((string)($input['schedule_timezone']??''));
        $date=trim((string)($input['local_wall_date']??''));
        $time=trim((string)($input['local_wall_time']??''));
        if($timezoneRaw===''||$date===''||$time==='')throw new \InvalidArgumentException('owed_replacement_schedule_required');
        try{$timezone=Normalizer::timezone($timezoneRaw);}catch(\Throwable){$timezone=null;}
        if(!$timezone)throw new \InvalidArgumentException('owed_replacement_schedule_invalid');
        if(preg_match('/^\d{2}:\d{2}$/D',$time)===1)$time.=':00';
        try{$date=AvailabilityLocalTime::date($date);$time=Normalizer::time((string)$time);}catch(\Throwable){$date='';$time=null;}
        if($date===''||$time===null||$time==='')throw new \InvalidArgumentException('owed_replacement_schedule_invalid');
        $reference=trim((string)($input['evidence_reference']??''));
        if($reference===''||strlen($reference)>191||preg_match('/[\x00-\x1F\x7F]/',$reference)===1)throw new \InvalidArgumentException('owed_replacement_evidence_reference_required');
        $channel=trim((string)($input['evidence_channel']??'staff_record'));
        if($channel==='')$channel='staff_record';
        if(!in_array($channel,self::CHANNELS,true))throw new \InvalidArgumentException('owed_replacement_evidence_channel_invalid');
        $at=trim((string)($input['evidence_at']??''));
        if($at===''||!CanonicalLessonScheduleValidator::utc($at)||$at>gmdate('Y-m-d H:i:s'))throw new \InvalidArgumentException('owed_replacement_evidence_time_invalid');
        $schedule=array('schedule_timezone'=>$timezone,'local_wall_date'=>$date,'local_wall_time'=>$time);
        $duration=$input['duration_minutes']??null;
        if($duration!==null&&$duration!==''){
            if(!is_int($duration)&&!preg_match('/^\d+$/D',(string)$duration))throw new \InvalidArgumentException('owed_replacement_duration_invalid');
            $minutes=(int)$duration;
            if($minutes<1||$minutes>1440)throw new \InvalidArgumentException('owed_replacement_duration_invalid');
            $schedule['duration_minutes']=$minutes;
        }
        return array('schedule'=>$schedule,'evidence_channel'=>$channel,'evidence_reference'=>$reference,'evidence_at'=>$at);
    }
}
