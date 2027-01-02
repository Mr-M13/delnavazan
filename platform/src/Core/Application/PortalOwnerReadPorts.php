<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Portals\{AuthenticatedPortalReadSubject,PublicCapabilityReadSubject,TeacherAssignmentPortalReadPort,CanonicalLessonSchedulePortalReadPort,CanonicalLessonDeliveryPortalReadPort,CanonicalAttendancePortalReadPort,PortalReadQuery};
use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalLessonAuthorityRepository,CanonicalLessonScheduleRepository,CanonicalLessonDeliveryRepository,CanonicalAttendanceRepository,CanonicalTermAuthorityRepository,LessonRescheduleRepository,TeacherAssignmentRepository,EnrolmentRepository,TeacherRepository,StudentRepository,CourseRepository,InstrumentRepository,CommercialCapacityRepository};

/** Core-owned, read-only portal seams. They deliberately return projections, never repository rows. */
final class CanonicalTeacherAssignmentPortalReadPort implements TeacherAssignmentPortalReadPort {
    public function forSubject(AuthenticatedPortalReadSubject|PublicCapabilityReadSubject $subject,int $enrolmentId):array {
        if($enrolmentId<1)throw new \InvalidArgumentException('portal_object_not_found');
        $assignmentRepository=new TeacherAssignmentRepository();
        $enrolment=PortalReadQuery::guard(static fn()=>(new CanonicalLessonAuthorityRepository())->enrolment($enrolmentId));
        $history=$enrolment?PortalReadQuery::guard(static fn()=>(new EnrolmentRepository())->lifecycleHistory($enrolmentId)):array();
        if(!$enrolment||!CanonicalEnrolmentLifecycleValidator::valid($enrolment,$history)||!TeacherAssignmentAssessment::applicableEnrolment($enrolment))throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $assignments=PortalReadQuery::guard(static fn()=>$assignmentRepository->assignmentsForEnrolment($enrolmentId));
        if(!TeacherAssignmentAssessment::validHistory($assignmentRepository,$enrolmentId,$assignments)){
            // validHistory reads the source and event history itself; a failed read must not be
            // presented as a broken assignment history.
            PortalReadQuery::assertClean();
            throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        }
        $row=PortalReadQuery::guard(static fn()=>$assignmentRepository->currentForEnrolment($enrolmentId));
        if(!$row||(!$this->isTeacher($subject,$row)&&!$this->isStudentOrGuardian($subject,$enrolment)))throw new \InvalidArgumentException('portal_object_not_owned');
        return $this->projection($row,$enrolment,$assignmentRepository);
    }
    public function pageForSubject(AuthenticatedPortalReadSubject|PublicCapabilityReadSubject $subject,?string $cursor,int $limit):array {
        $teacher=$this->teacher($subject);
        $repository=new TeacherAssignmentRepository();
        $rows=PortalReadQuery::guard(static fn()=>$repository->currentForTeacher($teacher,max(0,(int)$cursor),$limit));
        $out=array();
        foreach($rows as $row)$out[]=$this->forSubject($subject,(int)$row->enrolment_id);
        return $out;
    }
    private function projection(object $row,object $enrolment,TeacherAssignmentRepository $repository):array {
        // A direct (no-intro) Term renewal has no accepted Service Arrangement, so its assignment
        // history is proved by TeacherAssignmentAssessment::validHistory from the direct_term
        // origin. It therefore has no initialSource arrangement: the enrolment's own creation time
        // and the direct recurring pattern supply the projection's scheduling summary.
        $direct=CanonicalEnrolmentLifecycleValidator::isDirect($enrolment);
        $source=$direct?null:PortalReadQuery::guard(static fn()=>$repository->initialSource((int)$enrolment->id));
        $termInspection=PortalReadQuery::guard(static fn()=>(new TermApplicabilityAssessment())->inspectForAuthority((int)$enrolment->id));
        $term=null;
        foreach((array)$termInspection['terms'] as $candidate)if((int)$candidate->applicable_slot===1)$term=$candidate;
        if((!$direct&&!$source)||$termInspection['classification']!==TermApplicabilityAssessment::CANONICAL_APPLICABLE||!$term)throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $course=PortalReadQuery::guard(static fn()=>(new CourseRepository())->find((int)$enrolment->course_id));
        $teacher=PortalReadQuery::guard(static fn()=>(new TeacherRepository())->find((int)$row->teacher_id));
        $student=PortalReadQuery::guard(static fn()=>(new StudentRepository())->find((int)$enrolment->student_id));
        if(!$course||!$teacher||!$student||$course->archived_at!==null||$teacher->archived_at!==null||$student->archived_at!==null||trim((string)$course->reference_code)===''||trim((string)$teacher->reference_code)===''||trim((string)$student->reference_code)===''||trim((string)$enrolment->reference_code)===''||trim((string)$term->reference_code)==='')throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $instrument=PortalReadQuery::guard(static fn()=>(new InstrumentRepository())->find((int)($course->instrument_id??0)));
        $instrumentName=$instrument?(trim((string)($instrument->name_fa??''))!==''?(string)$instrument->name_fa:(string)($instrument->name_en??'')):(trim((string)($course->name_fa??''))!==''?(string)$course->name_fa:(string)($course->name_en??''));
        $teacherName=trim((string)($teacher->display_name??''));
        if($teacherName==='')$teacherName=trim((string)($teacher->english_name??$teacher->persian_name??$teacher->reference_code));
        $studentName=trim((string)($student->display_name??''));
        if($studentName==='')$studentName=trim((string)$student->reference_code);
        $acceptedAt=$direct?(string)($enrolment->created_at??''):(string)$source['arrangement']->accepted_at;
        $frequency=$direct?0:(int)$source['arrangement']->frequency_per_week;
        $timezone=$direct?'':(string)$source['arrangement']->timezone;
        if($direct){
            $capacity=new CommercialCapacityRepository();
            $pattern=PortalReadQuery::guard(static fn()=>$capacity->patternForAnchorTerm((int)$term->id));
            if(!$pattern)$pattern=PortalReadQuery::guard(static fn()=>$capacity->activePatternFor((int)$enrolment->student_id,(int)$enrolment->course_id));
            if($pattern){
                $frequency=1;
                $timezone=trim((string)($pattern->schedule_timezone??''));
            }
        }
        return array('assignment_uid'=>(string)$row->uid,'enrolment_uid'=>(string)$enrolment->uid,'course_reference'=>(string)$course->reference_code,'course_name'=>trim((string)($course->name_fa??''))!==''?(string)$course->name_fa:(string)($course->name_en??''),'instrument_name'=>$instrumentName,'teacher_name'=>$teacherName,'student_name'=>$studentName,'term_reference'=>(string)$term->reference_code,'assignment_state'=>(string)$row->state,'accepted_at'=>$acceptedAt,'student_display_reference'=>(string)$student->reference_code,'enrolment_reference'=>(string)$enrolment->reference_code,'enrolment_lifecycle_state'=>(string)$enrolment->lifecycle_state,'assigned_teacher_display_reference'=>(string)$teacher->reference_code,'schedule_summary'=>array('frequency_per_week'=>$frequency,'timezone'=>$timezone));
    }
    private function isTeacher($subject,object $row):bool{return $subject instanceof AuthenticatedPortalReadSubject&&$subject->kind==='teacher'&&$this->teacher($subject)===(int)$row->teacher_id;}
    private function isStudentOrGuardian($subject,object $enrolment):bool{
        if(!($subject instanceof AuthenticatedPortalReadSubject)||(int)$subject->principalId!==(int)$enrolment->student_id)return false;
        if($subject->kind==='student')return $this->studentLink($subject->principalId,$subject->wordpressUserId);
        return $subject->kind==='guardian'&&$this->guardianGrant($subject,(int)$enrolment->student_id);
    }
    private function studentLink(int $student,int $user):bool{
        global $wpdb;
        return(bool)PortalReadQuery::guard(static fn()=>$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_student_principal_links WHERE student_id=%d AND wordpress_user_id=%d AND status='active' AND revoked_at IS NULL AND active_slot=1 LIMIT 1",$student,$user)));
    }
    private function guardianGrant(AuthenticatedPortalReadSubject $subject,int $student):bool{
        global $wpdb;
        return(bool)PortalReadQuery::guard(static fn()=>$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_student_acceptance_authority_grants WHERE id=%d AND student_id=%d AND acting_wordpress_user_id=%d AND authority_type='guardian_representative' AND authority_scope=%s AND state='active' AND active_slot=1 AND effective_from<=UTC_TIMESTAMP() AND (effective_until IS NULL OR effective_until>UTC_TIMESTAMP()) LIMIT 1",$subject->guardianGrantId,$student,$subject->wordpressUserId,$subject->guardianGrantScope)));
    }
    private function teacher($s):int{
        if($s instanceof PublicCapabilityReadSubject||!($s instanceof AuthenticatedPortalReadSubject)||$s->kind!=='teacher')throw new \InvalidArgumentException('portal_principal_kind_not_permitted');
        $repository=new TeacherAssignmentRepository();
        if(!PortalReadQuery::guard(static fn()=>$repository->teacherPrincipalHasAuthority($s->wordpressUserId,$s->principalId)))throw new \InvalidArgumentException('portal_object_not_owned');
        return$s->principalId;
    }
}

final class CanonicalLessonSchedulePortalReadPortImpl implements CanonicalLessonSchedulePortalReadPort {
    public function forSubject(AuthenticatedPortalReadSubject|PublicCapabilityReadSubject $subject,int $lessonId):array {
        $lesson=$this->lesson($subject,$lessonId);
        $authority=new CanonicalLessonAuthorityRepository();
        $events=PortalReadQuery::guard(static fn()=>$authority->events($lessonId));
        if(!CanonicalLessonAuthorityValidator::valid($lesson,$events,$authority))throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $schedule=new CanonicalLessonScheduleRepository();
        if(!CanonicalLessonScheduleValidator::validForLesson($lessonId,$schedule,$authority))throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $this->assertProjectionContext($lesson);
        $v=PortalReadQuery::guard(static fn()=>$schedule->applicableVersion($lessonId));
        if(!$v)throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        return $this->projection($lesson,$v);
    }
    public function pageForSubject(AuthenticatedPortalReadSubject|PublicCapabilityReadSubject $subject,?string $cursor,int $limit):array {
        $limit=max(1,min(50,$limit));
        return array_slice(array($this->forSubject($subject,(int)$cursor),),0,$limit);
    }
    private function lesson($s,int $id):object {
        $r=PortalReadQuery::guard(static fn()=>(new CanonicalLessonAuthorityRepository())->lesson($id));
        if(!$r||!in_array((string)$r->lifecycle_state,array('authorised','completed','cancelled'),true)||($s instanceof PublicCapabilityReadSubject&&(string)$r->lifecycle_state!=='authorised'))throw new \InvalidArgumentException('portal_object_not_portal_visible');
        global $wpdb;
        if($s instanceof PublicCapabilityReadSubject){
            $cap=PortalReadQuery::guard(static fn()=>$wpdb->get_row($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_portal_public_capabilities WHERE id=%d AND lesson_id=%d AND schedule_version_id=%d AND purpose=%s AND generation=%d AND (subject_student_id IS NULL OR subject_student_id=%d) AND state IN ('active','consumed') AND expires_at>UTC_TIMESTAMP() LIMIT 1",$s->capabilityId,$id,$s->scheduleVersionId,$s->purpose,$s->generation,$s->studentId)));
            if(!$cap||$s->lessonId!==$id||($s->studentId!==null&&(int)$r->student_id!==$s->studentId))throw new \InvalidArgumentException('portal_capability_binding_mismatch');
        }elseif(in_array($s->kind,array('student','guardian'),true)){
            if((int)$r->student_id!==$s->principalId||!$this->studentAuthority($s,(int)$r->student_id))throw new \InvalidArgumentException('portal_object_not_owned');
        }elseif($s->kind!=='teacher'||(int)$r->teacher_id!==$s->principalId||!PortalReadQuery::guard(static fn()=>$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_teacher_principal_links WHERE teacher_id=%d AND wordpress_user_id=%d AND status='active' AND revoked_at IS NULL LIMIT 1",$s->principalId,$s->wordpressUserId))))throw new \InvalidArgumentException('portal_object_not_owned');
        return $r;
    }
    private function studentAuthority(AuthenticatedPortalReadSubject $subject,int $student):bool{
        global $wpdb;
        if($subject->kind==='student')return(bool)PortalReadQuery::guard(static fn()=>$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_student_principal_links WHERE student_id=%d AND wordpress_user_id=%d AND status='active' AND revoked_at IS NULL AND active_slot=1 LIMIT 1",$student,$subject->wordpressUserId)));
        return $subject->kind==='guardian'&&(bool)PortalReadQuery::guard(static fn()=>$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_student_acceptance_authority_grants WHERE id=%d AND student_id=%d AND acting_wordpress_user_id=%d AND authority_type='guardian_representative' AND authority_scope=%s AND state='active' AND active_slot=1 AND effective_from<=UTC_TIMESTAMP() AND (effective_until IS NULL OR effective_until>UTC_TIMESTAMP()) LIMIT 1",$subject->guardianGrantId,$student,$subject->wordpressUserId,$subject->guardianGrantScope)));
    }
    /** Every field in the schedule projection is re-proved through its owning integrity gate. */
    private function assertProjectionContext(object $lesson):void {
        $enrolment=PortalReadQuery::guard(static fn()=>(new CanonicalLessonAuthorityRepository())->enrolment((int)$lesson->enrolment_id));
        $history=$enrolment?PortalReadQuery::guard(static fn()=>(new EnrolmentRepository())->lifecycleHistory((int)$lesson->enrolment_id)):array();
        if(!$enrolment||!CanonicalEnrolmentLifecycleValidator::valid($enrolment,$history))throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $inspection=PortalReadQuery::guard(static fn()=>(new TermApplicabilityAssessment())->inspectForAuthority((int)$lesson->enrolment_id));
        if(!in_array((string)$inspection['classification'],array(TermApplicabilityAssessment::CANONICAL_APPLICABLE,TermApplicabilityAssessment::CANONICAL_TERMINAL_HISTORY),true))throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        foreach((array)$inspection['terms'] as $term)if((int)$term->id===(int)$lesson->term_id)return;
        throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
    }
    private function projection($l,$v):array {
        $enrolment=PortalReadQuery::guard(static fn()=>(new CanonicalLessonAuthorityRepository())->enrolment((int)$l->enrolment_id));
        $terms=PortalReadQuery::guard(static fn()=>(new CanonicalTermAuthorityRepository())->termsForEnrolment((int)$l->enrolment_id));
        $term=null;foreach($terms as$candidate)if((int)$candidate->id===(int)$l->term_id)$term=$candidate;
        $course=$enrolment?PortalReadQuery::guard(static fn()=>(new CourseRepository())->find((int)$enrolment->course_id)):null;
        $instrument=$course?PortalReadQuery::guard(static fn()=>(new InstrumentRepository())->find((int)($course->instrument_id??0))):null;
        $student=PortalReadQuery::guard(static fn()=>(new StudentRepository())->find((int)$l->student_id));
        $teacher=PortalReadQuery::guard(static fn()=>(new TeacherRepository())->find((int)$l->teacher_id));
        if(!$enrolment||!$term||!$course||!$student||!$teacher||trim((string)$l->uid)===''||trim((string)$l->lesson_type)===''||trim((string)$enrolment->uid)===''||trim((string)$course->reference_code)===''||trim((string)$term->reference_code)===''||trim((string)$v->uid)===''||trim((string)$v->schedule_timezone)==='')throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $instrumentName=$instrument?(trim((string)($instrument->name_fa??''))!==''?(string)$instrument->name_fa:(string)($instrument->name_en??'')):(trim((string)($course->name_fa??''))!==''?(string)$course->name_fa:(string)($course->name_en??''));
        $studentName=trim((string)($student->display_name??''));if($studentName==='')$studentName=trim((string)$student->reference_code);
        $teacherName=trim((string)($teacher->display_name??''));if($teacherName==='')$teacherName=trim((string)($teacher->english_name??$teacher->persian_name??$teacher->reference_code));
        return array('lesson_uid'=>(string)$l->uid,'lesson_reference'=>(string)($l->reference_code??''),'lesson_kind'=>((string)$l->lesson_type==='owed_replacement'?'replacement':(string)$l->lesson_type),'lifecycle_state'=>(string)$l->lifecycle_state,'schedule_version_uid'=>(string)$v->uid,'lesson_id'=>(int)$l->id,'schedule_version_id'=>(int)$v->id,'enrolment_id'=>(int)$l->enrolment_id,'enrolment_uid'=>(string)$enrolment->uid,'course_reference'=>(string)$course->reference_code,'course_name'=>trim((string)($course->name_fa??''))!==''?(string)$course->name_fa:(string)($course->name_en??''),'instrument_name'=>$instrumentName,'student_name'=>$studentName,'teacher_name'=>$teacherName,'student_whatsapp'=>(string)($student->whatsapp_phone??$student->phone??''),'student_phone'=>(string)($student->phone??''),'term_id'=>(int)$l->term_id,'canonical_sequence'=>(int)($l->canonical_sequence??0),'term_reference'=>(string)$term->reference_code,'student_id'=>(int)$l->student_id,'teacher_id'=>(int)$l->teacher_id,'starts_at_utc'=>(string)$v->starts_at_utc,'ends_at_utc'=>(string)$v->ends_at_utc,'schedule_timezone'=>(string)$v->schedule_timezone,'schedule_revision_count'=>(int)($v->version_number??1));
    }
}

final class CanonicalLessonDeliveryPortalReadPortImpl implements CanonicalLessonDeliveryPortalReadPort {
    public function summaryForSubject(AuthenticatedPortalReadSubject|PublicCapabilityReadSubject $subject,int $lessonId):array {
        $schedule=new CanonicalLessonSchedulePortalReadPortImpl();
        $schedule->forSubject($subject,$lessonId);
        $repo=new CanonicalLessonDeliveryRepository();
        if(!CanonicalLessonDeliveryValidator::validForLesson($lessonId,$repo))throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $o=PortalReadQuery::guard(static fn()=>$repo->applicableOutcome($lessonId));
        $lesson=PortalReadQuery::guard(static fn()=>(new CanonicalLessonAuthorityRepository())->lesson($lessonId));
        $events=$lesson?PortalReadQuery::guard(static fn()=>(new CanonicalLessonAuthorityRepository())->events($lessonId)):array();
        $basis=CanonicalLessonCompletionPolicy::completionBasis($events);
        $summary=$o?(string)($o->outcome_code??$o->state??'recorded'):($basis==='presumed'?'presumed_completed':'not_recorded');
        return array('lesson_id'=>$lessonId,'delivery_state_summary'=>$summary,'completion_basis'=>$basis,'attendance_verified'=>$o!==null&&(string)$o->outcome_code==='delivered');
    }
}

final class CanonicalAttendancePortalReadPortImpl implements CanonicalAttendancePortalReadPort {
    public function assertCapabilityClaimAdmissible(PublicCapabilityReadSubject $subject):void { (new CanonicalAttendanceIntakeService())->assertCapabilityClaimAdmissible($subject); }
    public function summaryForSubject(AuthenticatedPortalReadSubject|PublicCapabilityReadSubject $subject,int $lessonId,int $scheduleVersionId):array {
        $schedule=(new CanonicalLessonSchedulePortalReadPortImpl())->forSubject($subject,$lessonId);
        if((int)$schedule['schedule_version_id']!==$scheduleVersionId)throw new \InvalidArgumentException('portal_capability_stale_schedule');
        $repository=new CanonicalAttendanceRepository();
        $case=PortalReadQuery::guard(static fn()=>$repository->caseFor($lessonId,$scheduleVersionId));
        if($case&&!CanonicalAttendanceValidator::validForCase((int)$case->id,$repository,new CanonicalLessonAuthorityRepository(),new CanonicalLessonScheduleRepository()))throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        // A Student report is durable evidence. The portal must distinguish "no report yet"
        // from "reported and waiting" so the same class is never presented as still actionable.
        $claim=null;
        if($case){
            $claim=PortalReadQuery::guard(static fn()=>$wpdb->get_row($wpdb->prepare(
                "SELECT reason_code,evidence_kind,observed_at FROM {$p}canonical_attendance_evidence WHERE case_id=%d AND source_kind='student' AND reason_code IN ('student_advance_absence','student_reports_missed_class','student_disputes_class') ORDER BY id DESC LIMIT 1",
                (int)$case->id
            )));
        }
        // An accepted replacement is the party-resolved outcome for the reported absence. It is a
        // separate canonical Lesson; the original occurrence and attendance evidence stay immutable.
        $replacement=PortalReadQuery::guard(static fn()=>$wpdb->get_row($wpdb->prepare(
            "SELECT r.uid,r.lifecycle_state,v.uid schedule_version_uid,v.starts_at_utc,v.ends_at_utc
             FROM {$p}lessons r
             LEFT JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=r.id AND v.applicable_slot=1
             WHERE r.canonical_replacement_origin_lesson_id=%d AND r.record_model='canonical_term_lesson_v1' AND r.lesson_type IN ('replacement','owed_replacement') AND r.archived_at IS NULL
             ORDER BY r.id ASC LIMIT 1",
            $lessonId
        )));
        $state=$case?(string)$case->state:'not_recorded';
        $resolved=$case&&in_array($state,array('settled','adjudicated','closed_no_change','superseded'),true);
        $reported=$claim!==null;
        $allocation=$case&&$reported?PortalReadQuery::guard(static fn()=>(new LessonRescheduleRepository())->lessonAbsenceAllocation($lessonId,$scheduleVersionId,(int)$case->term_id)):array('eligible'=>false,'allocated'=>false);
        return array(
            'lesson_id'=>$lessonId,
            'schedule_version_id'=>$scheduleVersionId,
            'attendance_state_summary'=>$state,
            'absence_available'=>!$reported&&!$resolved,
            'absence_reported'=>$reported,
            'absence_allocated'=>!empty($allocation['allocated']),
            'absence_excess'=>$reported&&!empty($allocation['eligible'])&&empty($allocation['allocated']),
            'absence_reason'=>$claim?(string)$claim->reason_code:null,
            'absence_observed_at'=>$claim?(string)$claim->observed_at:null,
            'absence_resolved'=>$resolved,
            'absence_final'=>$resolved,
            'replacement_lesson_uid'=>$replacement?(string)$replacement->uid:null,
            'replacement_lesson_state'=>$replacement?(string)$replacement->lifecycle_state:null,
            'replacement_schedule_version_uid'=>$replacement?(string)($replacement->schedule_version_uid??''):null,
            'replacement_starts_at_utc'=>$replacement?(string)($replacement->starts_at_utc??''):null,
            'replacement_ends_at_utc'=>$replacement?(string)($replacement->ends_at_utc??''):null,
        );
    }
    public function submitCapabilityClaim(PublicCapabilityReadSubject $subject,string $redemptionReference):array { if($subject->purpose!=='lesson_absence')throw new \InvalidArgumentException('portal_capability_purpose_mismatch'); if(trim($redemptionReference)==='')throw new \InvalidArgumentException('portal_confirmation_invalid'); return (new CanonicalAttendanceIntakeService())->submitCapabilityClaim($subject,$redemptionReference); }
}
