<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;

/**
 * Read-only attendance evidence for the Teacher who owns a class.
 *
 * The Teacher portal already states the recorded delivery outcome; this answers the question behind
 * it — "was attendance confirmed, and if not, why?" — from the same durable facts the settlement
 * uses: the reconciled Meet sessions, the Phase-P role mappings and the locked overlap rule. It
 * never writes and never exposes the Student's identity or account.
 */
final class MeetAttendanceSummaryService {
    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?CanonicalAttendanceRepository $identities=null,
        private ?IntroAttendanceEvidenceService $evidence=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->identities??=new CanonicalAttendanceRepository();
        $this->evidence??=new IntroAttendanceEvidenceService($this->repository,$this->identities);
    }

    /**
     * Attendance summary for one classroom, for its own Teacher (or an authorised administrator).
     *
     * @return array{state:string,minutes:int,threshold_minutes:int,reason:string,rule_version:string}
     */
    public function forClassroom(int $classroomId,int $viewerId,bool $administrator=false):array{
        $empty=array(
            'state'=>'not_available','minutes'=>0,
            'threshold_minutes'=>(int)(CanonicalAttendanceRule::THRESHOLD_SECONDS/60),
            'reason'=>'classroom_unavailable','rule_version'=>CanonicalAttendanceRule::RULE_VERSION,
        );
        try{$classroom=$this->repository->classroom($classroomId);}
        catch(\Throwable){return $empty;}
        if(!$classroom)return $empty;
        if(!$administrator&&(int)($classroom->teacher_id??0)!==$viewerId)return $empty;
        $start=(string)($classroom->starts_at_utc??'');
        $end=(string)($classroom->ends_at_utc??'');
        if($start===''||$end==='')return array_merge($empty,array('reason'=>'schedule_unavailable'));
        $teacherId=(int)($classroom->teacher_id??0);
        $studentId=(int)($classroom->student_id??0);
        try{$sessions=$this->repository->participantSessionsForClassroom($classroomId);}
        catch(\Throwable){return array_merge($empty,array('reason'=>'sessions_unavailable'));}
        if(!$sessions)return array_merge($empty,array('state'=>'pending','reason'=>'meet_evidence_missing'));
        $organizer=new MeetOrganizerAuthority($this->repository,$this->identities);
        $lessonId=(int)($classroom->lesson_id??0);
        $isBooking=$lessonId<1&&(int)($classroom->booking_confirmation_id??0)>0;
        $ruleVersion=CanonicalAttendanceRule::RULE_VERSION;
        if($lessonId>0){
            $resolved=$organizer->canonicalRuleVersion($lessonId,(int)($classroom->schedule_version_id??0),$start);
            $ruleVersion=$resolved??'__policy_unavailable__';
        }
        $ruleKnown=CanonicalAttendanceRule::policy($ruleVersion)!==null;
        $displayRule=$ruleKnown?$ruleVersion:CanonicalAttendanceRule::RULE_VERSION;
        $boundConferenceIds=null;
        if($isBooking){
            // Booking classrooms retain earlier conferences in the same space after a reschedule.
            // Summary presence must use only the conference records bound to the current confirmed
            // occurrence, never every retained record for the classroom.
            $occurrence=$this->evidence->occurrenceForClassroom($classroom);
            if($occurrence===null)return array_merge($empty,array('state'=>'pending','reason'=>'occurrence_binding_unavailable','rule_version'=>$displayRule));
            $boundRecords=(array)($occurrence['records']??array());
            if($boundRecords===array())return array_merge($empty,array('state'=>'pending','reason'=>'meet_evidence_missing','rule_version'=>$displayRule));
            $boundConferenceIds=array();
            foreach($boundRecords as$bound){
                $boundId=(int)($bound->id??0);
                if($boundId>0)$boundConferenceIds[$boundId]=true;
            }
            $spans=MeetOrganizerAuthority::conferenceSpans($boundRecords);
        }else{
            try{$spans=MeetOrganizerAuthority::conferenceSpans($this->repository->conferenceRecordsForClassroom($classroomId));}
            catch(\Throwable){$spans=array(array('start_utc'=>'','end_utc'=>'','record_id'=>0));}
        }
        $organizerState=$organizer->forOccurrence($classroomId,$start,$end,$ruleVersion,$spans);
        if(!empty($organizerState['defer'])){
            return array_merge($empty,array('state'=>'pending','reason'=>'organizer_state_unavailable','rule_version'=>$displayRule,'organizer_reason'=>(string)($organizerState['reason']??'organizer_state_unavailable')));
        }
        if($ruleKnown&&$lessonId>0){
            try{$case=$this->identities->caseForChecked($lessonId,(int)$classroom->schedule_version_id);}
            catch(\Throwable){return array_merge($empty,array('state'=>'pending','reason'=>'canonical_assessment_unavailable','rule_version'=>$ruleVersion));}
            if($case){
                if((string)($case->state??'')==='settled'){
                    $minutes=0;
                    try{$minutes=(int)floor(((int)$this->identities->maxAssessmentOverlap((int)$case->id))/60);}catch(\Throwable){$minutes=0;}
                    return array(
                        'state'=>'confirmed','minutes'=>$minutes,
                        'threshold_minutes'=>(int)(CanonicalAttendanceRule::THRESHOLD_SECONDS/60),
                        'reason'=>'canonical_assessment_confirmed','rule_version'=>$ruleVersion,
                    );
                }
                return array(
                    'state'=>'pending','minutes'=>0,
                    'threshold_minutes'=>(int)(CanonicalAttendanceRule::THRESHOLD_SECONDS/60),
                    'reason'=>CanonicalAttendanceRule::isLegacy($ruleVersion)?'canonical_assessment_required':'canonical_assessment_pending','rule_version'=>$ruleVersion,
                );
            }
            if(CanonicalAttendanceRule::isLegacy($ruleVersion)){
                return array(
                    'state'=>'pending','minutes'=>0,
                    'threshold_minutes'=>(int)(CanonicalAttendanceRule::THRESHOLD_SECONDS/60),
                    'reason'=>'canonical_assessment_required','rule_version'=>$ruleVersion,
                );
            }
        }
        $liaison=$organizer->liaisonMap($organizerState);
        $authorizedConferenceIds=array_values(array_unique(array_filter(array_map('intval',(array)($organizerState['conference_record_ids']??array())),static fn(int $id):bool=>$id>0)));
        if($boundConferenceIds!==null)$authorizedConferenceIds=array_values(array_filter($authorizedConferenceIds,static fn(int $id):bool=>isset($boundConferenceIds[$id])));
        $sessionsByConference=array();
        foreach($sessions as $session){
            $recordId=(int)($session->conference_record_id??0);
            if(!in_array($recordId,$authorizedConferenceIds,true))continue;
            $join=trim((string)($session->join_at_utc??''));
            if($join==='')continue;
            $digest=(string)($session->participant_account_digest??'');
            if($digest!==''&&isset($liaison[$digest]))continue;
            $sessionsByConference[$recordId][]=$session;
        }
        if($sessionsByConference===array())return array_merge($empty,array('state'=>'pending','reason'=>'meet_evidence_missing','rule_version'=>$displayRule));
        $assessment=IntroAttendanceEvidenceService::assessmentForSessionsByConference($sessionsByConference,$start,$end,$liaison);
        $minutes=(int)floor(((int)$assessment['seconds'])/60);
        if(!empty($assessment['eligible'])){
            return array(
                'state'=>'confirmed','minutes'=>$minutes,
                'threshold_minutes'=>(int)(CanonicalAttendanceRule::THRESHOLD_SECONDS/60),
                'reason'=>'presence_confirmed','rule_version'=>CanonicalAttendanceRule::RULE_VERSION,
            );
        }
        $reason=$assessment['participants']<CanonicalAttendanceRule::MIN_PARTICIPANTS?'participants_below_two':'presence_below_threshold';
        return array(
            'state'=>'pending','minutes'=>$minutes,
            'threshold_minutes'=>(int)(CanonicalAttendanceRule::THRESHOLD_SECONDS/60),
            'reason'=>$reason,'rule_version'=>CanonicalAttendanceRule::RULE_VERSION,
        );
    }

    /** Attendance summary for a canonical Lesson classroom, resolved from its active classroom. */
    public function forLesson(int $lessonId,int $viewerId,bool $administrator=false):array{
        if($lessonId<1)return array();
        try{$classroom=$this->repository->activeClassroomForLesson($lessonId);}
        catch(\Throwable){return array();}
        return $classroom?$this->forClassroom((int)$classroom->id,$viewerId,$administrator):array();
    }

    /** Attendance summary resolved from a canonical Lesson uid. */
    public function forLessonUid(string $lessonUid,int $viewerId,bool $administrator=false):array{
        global $wpdb;
        $lessonUid=trim($lessonUid);
        if($lessonUid===''||!isset($wpdb)||!is_object($wpdb))return array();
        $lessonId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_lessons WHERE uid=%s AND archived_at IS NULL LIMIT 1",$lessonUid));
        return $this->forLesson($lessonId,$viewerId,$administrator);
    }

    /** Attendance summary for an introductory booking classroom. */
    public function forBookingConfirmation(int $confirmationId,int $viewerId,bool $administrator=false):array{
        if($confirmationId<1)return array();
        try{$classroom=$this->repository->activeClassroomForBooking($confirmationId);}
        catch(\Throwable){return array();}
        return $classroom?$this->forClassroom((int)$classroom->id,$viewerId,$administrator):array();
    }

    /** Which canonical participant this provider account is bound to, if any. */
    private function roleFor(string $digest,int $teacherId,int $studentId):?string{
        foreach(array('teacher','student') as $role){
            try{$rows=$this->identities->mappingsForAccount('google_meet',$digest,$role);}
            catch(\Throwable){continue;}
            foreach($rows as $row){
                if((string)($row->state??'')!=='verified')continue;
                $participant=(int)($row->participant_id??0);
                if($role==='teacher'&&$teacherId>0&&$participant===$teacherId)return 'teacher';
                if($role==='student'&&$studentId>0&&$participant===$studentId)return 'student';
            }
        }
        return null;
    }
}
