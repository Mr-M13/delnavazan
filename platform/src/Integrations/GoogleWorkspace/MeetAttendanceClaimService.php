<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Portal-claim attendance mapping.
 *
 * Meet exposes a signed-in participant only as an opaque `users/…` id, so an administrator cannot
 * type the account an hour later. What the platform does know is the moment each role pressed Join
 * in the portal, and Meet reports when each signed-in participant actually arrived. This service
 * records those claims at join time and, during reconciliation, binds a claim to exactly one
 * participant whose arrival matches it — so attendance can confirm without manual mapping.
 *
 * The correlation is deliberately conservative: one claim of one role, one matching participant,
 * inside a narrow tolerance, never overwriting an existing binding, and never claiming the
 * organizer's own session (it has no portal claim).
 */
final class MeetAttendanceClaimService {
    public const OPERATION='attendance_claim';
    private const CLAIM_BINDING_PATTERN='/^confirmation_version=([1-9][0-9]*);reference_id=([1-9][0-9]*)$/D';
    /** A claim and the matching participant arrival may differ by this many seconds. */
    public const TOLERANCE_SECONDS=180;
    /** The winning arrival must be at least this much closer than any other candidate. */
    public const DISTINCT_SECONDS=30;

    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?CanonicalAttendanceRepository $identities=null,
        private ?MeetOrganizerAuthority $organizer=null,
        private ?IntroAttendanceEvidenceService $evidence=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->identities??=new CanonicalAttendanceRepository();
        $this->organizer??=new MeetOrganizerAuthority($this->repository,$this->identities);
        $this->evidence??=new IntroAttendanceEvidenceService($this->repository,$this->identities);
    }

    private static function claimBindingDetail(int $confirmationVersion,int $referenceId):string{
        return 'confirmation_version='.$confirmationVersion.';reference_id='.$referenceId;
    }

    /** @return array{confirmation_version:int,reference_id:int}|null */
    private static function parseClaimBindingDetail(?string $providerDetail):?array{
        if(preg_match(self::CLAIM_BINDING_PATTERN,trim((string)$providerDetail),$matches)!==1)return null;
        return array('confirmation_version'=>(int)$matches[1],'reference_id'=>(int)$matches[2]);
    }

    /** Record one portal join claim. Best-effort: a claim never blocks or slows a join. */
    public function record(int $classroomId,string $role,int $userId,?int $at=null):void{
        if($classroomId<1||$userId<1||!in_array($role,array('teacher','student'),true))return;
        $timestamp=$at??time();
        $confirmationDetail=null;
        try{
            $classroom=$this->repository->classroom($classroomId);
            if($classroom&&(int)($classroom->lesson_id??0)<1&&(int)($classroom->booking_confirmation_id??0)>0){
                $version=(int)$this->repository->confirmationVersion((int)$classroom->booking_confirmation_id);
                $reference=$this->repository->reference($classroomId);
                if($version>0&&$reference&&(string)($reference->state??'')==='active'&&(int)($reference->id??0)>0){
                    $confirmationDetail=self::claimBindingDetail($version,(int)$reference->id);
                }
            }
        }catch(\Throwable){$confirmationDetail=null;}
        try{
            $this->repository->insertEvent(array(
                'uid'=>Identifier::uid(),'classroom_id'=>$classroomId,'operation'=>self::OPERATION,
                'command_digest'=>hash('sha256','attendance-claim:'.$classroomId.':'.$role.':'.$userId.':'.$timestamp),
                'result_state'=>$role,'reason_code'=>'portal_join',
                'provider_http_status'=>null,'provider_error_class'=>null,'provider_detail'=>$confirmationDetail,
                'payload_digest'=>hash('sha256',$classroomId.'|'.$role.'|'.$userId),
                'created_at'=>gmdate('Y-m-d H:i:s',$timestamp),'created_by'=>$userId,
            ));
        }catch(\Throwable){}
    }

    /** Claim from the canonical Lesson join action. */
    public static function forLessonUid(string $lessonUid,string $role):void{
        global $wpdb;
        $lessonUid=trim($lessonUid);
        if($lessonUid===''||!isset($wpdb)||!is_object($wpdb))return;
        $lessonId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_lessons WHERE uid=%s AND archived_at IS NULL LIMIT 1",$lessonUid));
        if($lessonId<1)return;
        $classroom=(new GoogleWorkspaceRepository())->activeClassroomForLesson($lessonId);
        if($classroom)(new self())->record((int)$classroom->id,$role,(int)get_current_user_id());
    }

    /**
     * Record a best-effort claim only for the exact classroom and confirmation version that
     * authorised the join. The version is carried from join resolution and never re-read here; if
     * the classroom/confirmation binding is stale at persistence time the claim is skipped.
     */
    public static function forAuthorizedBookingJoin(int $classroomId,int $confirmationId,int $confirmationVersion,int $referenceId,string $role):void{
        if($classroomId<1||$confirmationId<1||$confirmationVersion<1||$referenceId<1||!in_array($role,array('teacher','student'),true))return;
        $userId=(int)get_current_user_id();
        if($userId<1)return;
        (new self())->recordAuthorizedBooking($classroomId,$confirmationId,$confirmationVersion,$referenceId,$role,$userId);
    }

    /**
     * Persist one booking join claim stamped with the authorised confirmation version after
     * re-proving that the exact classroom/confirmation occurrence and sealed-reference projection
     * binding still match it. Best-effort: any stale binding or write failure skips the claim and
     * never blocks the join redirect.
     */
    public function recordAuthorizedBooking(int $classroomId,int $confirmationId,int $confirmationVersion,int $referenceId,string $role,int $userId,?int $at=null):bool{
        if($classroomId<1||$confirmationId<1||$confirmationVersion<1||$referenceId<1||$userId<1||!in_array($role,array('teacher','student'),true))return false;
        if(!$this->authorizedBookingBindingCurrent($classroomId,$confirmationId,$confirmationVersion,$referenceId))return false;
        $timestamp=$at??time();
        try{
            $this->repository->insertEvent(array(
                'uid'=>Identifier::uid(),'classroom_id'=>$classroomId,'operation'=>self::OPERATION,
                'command_digest'=>hash('sha256','attendance-claim:'.$classroomId.':'.$role.':'.$userId.':'.$timestamp),
                'result_state'=>$role,'reason_code'=>'portal_join',
                'provider_http_status'=>null,'provider_error_class'=>null,
                'provider_detail'=>self::claimBindingDetail($confirmationVersion,$referenceId),
                'payload_digest'=>hash('sha256',$classroomId.'|'.$role.'|'.$userId),
                'created_at'=>gmdate('Y-m-d H:i:s',$timestamp),'created_by'=>$userId,
            ));
            return true;
        }catch(\Throwable){
            return false;
        }
    }

    private function authorizedBookingBindingCurrent(int $classroomId,int $confirmationId,int $confirmationVersion,int $referenceId):bool{
        try{
            $classroom=$this->repository->classroom($classroomId);
            if(!$classroom||(int)($classroom->lesson_id??0)>0
                ||(int)($classroom->booking_confirmation_id??0)!==$confirmationId
                ||(int)($classroom->active_slot??0)!==1
                ||!in_array((string)($classroom->classroom_state??''),array('ready','rescheduled'),true))return false;
            $confirmation=$this->repository->bookingConfirmationRow($confirmationId);
            if(!$confirmation||(string)($confirmation->state??'')!=='confirmed'
                ||(int)($confirmation->version??0)!==$confirmationVersion)return false;
            if((string)($classroom->starts_at_utc??'')!==(string)($confirmation->starts_at_utc??'')
                ||(string)($classroom->ends_at_utc??'')!==(string)($confirmation->ends_at_utc??''))return false;
            $reference=$this->repository->reference($classroomId);
            if(!$reference||(string)($reference->state??'')!=='active'||(int)($reference->id??0)!==$referenceId)return false;
            return true;
        }catch(\Throwable){
            return false;
        }
    }

    /**
     * Bind claims to signed-in participants for one classroom.
     *
     * @return array{mapped:int,skipped:int,ambiguous:int,claims:int}
     */
    public function autoMap(object $classroom,?array $organizerState=null):array{
        $result=array('mapped'=>0,'skipped'=>0,'ambiguous'=>0,'claims'=>0);
        $classroomId=(int)($classroom->id??0);
        if($classroomId<1)return $result;
        $isBooking=(int)($classroom->lesson_id??0)<1&&(int)($classroom->booking_confirmation_id??0)>0;
        $teacherId=(int)($classroom->teacher_id??0);
        $studentId=(int)($classroom->student_id??0);
        if($teacherId<1&&$studentId<1)return $result;
        try{
            $sessions=$this->repository->participantSessionsForClassroom($classroomId);
        }catch(\Throwable){return $result;}
        if(!$sessions)return $result;
        // One occurrence-bound organizer decision governs claim binding. Any deferral (failed
        // read, unavailable/stale/conflicting/ambiguous authority, policy unavailable, or companion
        // join without an independently verified occurrence organizer) refuses every claim binding;
        // only the trusted occurrence-authority liaison digest is excluded when binding is safe.
        if($organizerState===null){
            $start=(string)($classroom->starts_at_utc??'');
            $end=(string)($classroom->ends_at_utc??'');
            $lessonId=(int)($classroom->lesson_id??0);
            $ruleVersion=CanonicalAttendanceRule::RULE_VERSION;
            if($lessonId>0){
                $resolved=$this->organizer->canonicalRuleVersion($lessonId,(int)($classroom->schedule_version_id??0),$start);
                $ruleVersion=$resolved??'__policy_unavailable__';
            }
            try{$spans=MeetOrganizerAuthority::conferenceSpans($this->repository->conferenceRecordsForClassroom($classroomId));}
            catch(\Throwable){$spans=array(array('start_utc'=>'','end_utc'=>'','record_id'=>0));}
            $organizerState=$this->organizer->forOccurrence($classroomId,$start,$end,$ruleVersion,$spans);
        }
        if(!empty($organizerState['defer'])){
            foreach(array('teacher','student') as $role){
                if(($role==='teacher'?$teacherId:$studentId)>0)$result['skipped']++;
            }
            return $result;
        }
        $windowStart=(string)($organizerState['window_start_utc']??'');
        $windowEnd=(string)($organizerState['window_end_utc']??'');
        $authorizedConferenceIds=array_values(array_unique(array_filter(array_map('intval',(array)($organizerState['conference_record_ids']??array())),static fn(int $id):bool=>$id>0)));
        $bookingConfirmationVersion=0;
        $bookingReferenceId=0;
        if($isBooking){
            // A booking classroom retains old conferences in the same space after a reschedule
            // or sealed-reference replacement. Organizer ownership of a conference is never proof
            // it belongs to the current confirmation version/reference; only occurrence-bound
            // records and claims recorded for that exact binding may contribute to a mapping.
            $occurrence=$this->evidence->occurrenceForClassroom($classroom);
            $bookingConfirmationVersion=(int)($occurrence['confirmation']->version??0);
            $reference=$this->repository->reference($classroomId);
            $bookingReferenceId=$reference&&(string)($reference->state??'')==='active'?(int)($reference->id??0):0;
            $boundIds=array();
            foreach((array)($occurrence['records']??array()) as$bound){
                $boundId=(int)($bound->id??0);
                if($boundId>0)$boundIds[$boundId]=true;
            }
            $authorizedConferenceIds=array_values(array_filter($authorizedConferenceIds,static fn(int $id):bool=>isset($boundIds[$id])));
        }
        if(!GoogleWorkspaceClassroomRule::utc($windowStart)||!GoogleWorkspaceClassroomRule::utc($windowEnd)||$windowEnd<=$windowStart||$authorizedConferenceIds===array()||($isBooking&&($bookingConfirmationVersion<1||$bookingReferenceId<1))){
            foreach(array('teacher','student') as $role){
                if(($role==='teacher'?$teacherId:$studentId)>0)$result['skipped']++;
            }
            return $result;
        }
        $sessions=array_values(array_filter($sessions,static fn(object $session):bool=>in_array((int)($session->conference_record_id??0),$authorizedConferenceIds,true)));
        if($sessions===array()){
            foreach(array('teacher','student') as $role){
                if(($role==='teacher'?$teacherId:$studentId)>0)$result['skipped']++;
            }
            return $result;
        }
        try{$claims=$this->claims($classroomId,$windowStart,$windowEnd,$isBooking?$bookingConfirmationVersion:null,$isBooking?$bookingReferenceId:null);}
        catch(\Throwable){return $result;}
        if(!$claims)return $result;
        $result['claims']=count($claims);
        $liaison=$this->organizer->liaisonMap($organizerState);
        $claimed=array();
        foreach(array('teacher','student') as $role){
            $target=$role==='teacher'?$teacherId:$studentId;
            if($target<1)continue;
            $matches=array();
            foreach($claims as $claim){
                if((string)($claim->result_state??'')!==$role)continue;
                foreach($sessions as $session){
                    if((string)($session->participant_type??'')!=='signedin')continue;
                    $digest=(string)($session->participant_account_digest??'');
                    if($digest===''||isset($liaison[$digest]))continue;
                    if(!$this->sessionOverlapsWindow($session,$windowStart,$windowEnd))continue;
                    $join=trim((string)($session->join_at_utc??''));
                    if($join==='')continue;
                    $distance=abs(strtotime($join.' UTC')-strtotime((string)$claim->created_at.' UTC'));
                    if($distance>self::TOLERANCE_SECONDS)continue;
                    $matches[$digest]=array('session'=>$session,'claim'=>$claim,'distance'=>$distance);
                }
            }
            if(!$matches){$result['skipped']++;continue;}
            // Nearest wins, but only when it is clearly nearer than the runner-up: two people who
            // press Join seconds apart must not be guessed at.
            usort($matches,static fn(array $a,array $b):int=>$a['distance']<=>$b['distance']);
            $nearest=$matches[0];
            if(isset($matches[1])&&($matches[1]['distance']-$nearest['distance'])<self::DISTINCT_SECONDS){$result['ambiguous']++;continue;}
            $match=$nearest;
            $digest=(string)$match['session']->participant_account_digest;
            if($digest===''){$result['skipped']++;continue;}
            try{
                if($this->bind($classroomId,$role,$target,$digest,(int)$match['claim']->id,$match['session']))$result['mapped']++;
                else $result['skipped']++;
            }catch(\Throwable){$result['skipped']++;}
            $claimed[$role]=true;
        }
        return $result;
    }

    /** Record one verified binding unless this account already belongs to someone else. */
    private function bind(int $classroomId,string $role,int $participantId,string $digest,int $claimId,?object $session=null):bool{
        $classroom=$this->repository->classroom($classroomId);
        if(!$classroom)return false;
        $isBooking=(int)($classroom->lesson_id??0)<1&&(int)($classroom->booking_confirmation_id??0)>0;
        if($isBooking)return $this->bindBooking($classroomId,$role,$participantId,$digest,$claimId,$session);
        $existing=$this->identities->mappingsForAccount('google_meet',$digest,$role);
        foreach($existing as $row){
            if((int)$row->participant_id===$participantId)return false;
            // One provider account may serve only one canonical participant per role.
            return false;
        }
        $this->persistMapping($classroomId,$role,$participantId,$digest,$claimId);
        return true;
    }

    private function persistMapping(int $classroomId,string $role,int $participantId,string $digest,int $claimId):void{
        $now=gmdate('Y-m-d H:i:s');
        $this->identities->insertMapping(array(
            'uid'=>Identifier::uid(),'provider_code'=>'google_meet','provider_account_digest'=>$digest,
            'participant_role'=>$role,'participant_id'=>$participantId,'state'=>'verified',
            'provenance_digest'=>CanonicalAttendanceIdempotency::evidence('portal-claim:'.$classroomId.':'.$claimId),
            'evidence_reference_digest'=>CanonicalAttendanceIdempotency::evidence('auto-correlation:'.$classroomId.':'.$role),
            'verified_at'=>$now,'revoked_at'=>null,'mapping_version'=>1,
            'recorded_at'=>$now,'recorded_by'=>0,'updated_at'=>$now,'updated_by'=>0,
        ));
        $this->repository->insertEvent(array(
            'uid'=>Identifier::uid(),'classroom_id'=>$classroomId,'operation'=>'attendance_mapping_auto',
            'command_digest'=>hash('sha256','attendance-map:'.$classroomId.':'.$role.':'.$participantId),
            'result_state'=>$role,'reason_code'=>'portal_claim_correlation',
            'provider_http_status'=>null,'provider_error_class'=>null,
            'provider_detail'=>substr($role.' mapping verified from claim '.$claimId,0,255),
            'payload_digest'=>hash('sha256',$classroomId.'|'.$role.'|'.$participantId),
            'created_at'=>$now,'created_by'=>0,
        ));
    }

    /**
     * Atomically revalidate the versioned booking claim, confirmation, bound conference record,
     * classroom, session and organizer authority under the existing booking lock order
     * (classroom -> booking request -> confirmation -> immutable claim/record/session), then write
     * the mapping and its audit event in the same transaction. Any concurrent reschedule,
     * cancellation or privacy erasure either commits first (and is observed here) or waits until
     * this transaction ends.
     */
    private function bindBooking(int $classroomId,string $role,int $participantId,string $digest,int $claimId,?object $session):bool{
        if($session===null)return false;
        do_action('dzn_meet_attendance_claim_before_transaction',$classroomId,$role,$claimId,$digest);
        $this->repository->begin();
        try{
            $classroom=$this->repository->classroom($classroomId,true);
            if(!$classroom||(int)($classroom->lesson_id??0)>0||(int)($classroom->booking_confirmation_id??0)<1||(int)($classroom->active_slot??0)!==1
                ||!in_array((string)($classroom->classroom_state??''),array('ready','rescheduled'),true))throw new \RuntimeException('booking binding revalidation failed');
            $confirmationId=(int)$classroom->booking_confirmation_id;
            $hint=$this->repository->bookingConfirmationRow($confirmationId);
            if(!$hint||(int)($hint->booking_request_id??0)<1)throw new \RuntimeException('booking binding revalidation failed');
            $bookingRequestId=(int)$hint->booking_request_id;
            $request=$this->repository->bookingRequest($bookingRequestId,true);
            if(!$request||($request->privacy_erased_at??null)!==null)throw new \RuntimeException('booking binding revalidation failed');
            $confirmation=$this->repository->bookingConfirmationRow($confirmationId,true);
            if(!$confirmation||(int)($confirmation->booking_request_id??0)!==$bookingRequestId)throw new \RuntimeException('booking binding revalidation failed');
            if((string)($confirmation->state??'')!=='confirmed'||(int)($confirmation->version??0)<1)throw new \RuntimeException('booking binding revalidation failed');
            if((string)($classroom->starts_at_utc??'')!==(string)($confirmation->starts_at_utc??'')
                ||(string)($classroom->ends_at_utc??'')!==(string)($confirmation->ends_at_utc??''))throw new \RuntimeException('booking binding revalidation failed');
            $reference=$this->repository->reference($classroomId,true);
            if(!$reference||(string)($reference->state??'')!=='active'||(int)($reference->id??0)<1)throw new \RuntimeException('booking binding revalidation failed');
            $claim=$this->repository->classroomEventById($claimId,true);
            if(!$claim||(string)($claim->operation??'')!==self::OPERATION||(int)($claim->classroom_id??0)!==$classroomId
                ||(string)($claim->result_state??'')!==$role)throw new \RuntimeException('booking binding revalidation failed');
            $claimBinding=self::parseClaimBindingDetail((string)($claim->provider_detail??''));
            if($claimBinding===null
                ||$claimBinding['confirmation_version']!==(int)$confirmation->version
                ||$claimBinding['reference_id']!==(int)$reference->id)throw new \RuntimeException('booking binding revalidation failed');
            $records=$this->evidence->recordsForOccurrence($classroom,$confirmation);
            if($records===array())throw new \RuntimeException('booking binding revalidation failed');
            $recordId=(int)($session->conference_record_id??0);
            $boundRecord=null;
            foreach($records as$candidate)if((int)($candidate->id??0)===$recordId){$boundRecord=$candidate;break;}
            if($boundRecord===null)throw new \RuntimeException('booking binding revalidation failed');
            $record=$this->repository->conferenceRecordById($recordId,true);
            if(!$record||(int)($record->classroom_id??0)!==$classroomId
                ||(string)($record->conference_record_name??'')!==(string)($boundRecord->conference_record_name??'')
                ||(string)($record->space_name??'')!==(string)($boundRecord->space_name??'')
                ||(string)($record->start_time??'')!==(string)($boundRecord->start_time??'')
                ||(string)($record->end_time??'')!==(string)($boundRecord->end_time??'')
                ||(int)($record->confirmation_version??0)!==(int)($boundRecord->confirmation_version??0))throw new \RuntimeException('booking binding revalidation failed');
            $fresh=$this->repository->participantSession((string)($session->participant_session_name??''),true);
            if(!$fresh||(int)($fresh->classroom_id??0)!==$classroomId||(int)($fresh->conference_record_id??0)!==$recordId)throw new \RuntimeException('booking binding revalidation failed');
            if((string)($fresh->participant_type??'')!=='signedin'||!hash_equals($digest,(string)($fresh->participant_account_digest??'')))throw new \RuntimeException('booking binding revalidation failed');
            $expected=(int)($role==='teacher'?($classroom->teacher_id??0):($classroom->student_id??0));
            if($expected<1||$expected!==$participantId)throw new \RuntimeException('booking binding revalidation failed');
            $state=$this->organizer->forOccurrence(
                $classroomId,
                (string)($classroom->starts_at_utc??''),
                (string)($classroom->ends_at_utc??''),
                CanonicalAttendanceRule::RULE_VERSION,
                MeetOrganizerAuthority::conferenceSpans($records)
            );
            if(!empty($state['defer']))throw new \RuntimeException('booking binding revalidation failed');
            $authorized=array_values(array_unique(array_filter(array_map('intval',(array)($state['conference_record_ids']??array())),static fn(int $id):bool=>$id>0)));
            if(!in_array($recordId,$authorized,true))throw new \RuntimeException('booking binding revalidation failed');
            if(!$this->sessionOverlapsWindow($fresh,(string)($state['window_start_utc']??''),(string)($state['window_end_utc']??'')))throw new \RuntimeException('booking binding revalidation failed');
            $liaison=$this->organizer->liaisonMap($state);
            if(isset($liaison[$digest]))throw new \RuntimeException('booking binding revalidation failed');
            $existing=$this->identities->mappingsForAccount('google_meet',$digest,$role);
            if($existing!==array())throw new \RuntimeException('booking binding revalidation failed');
            $this->persistMapping($classroomId,$role,$participantId,$digest,$claimId);
            $this->repository->commit();
            return true;
        }catch(\Throwable){
            $this->repository->rollback();
            return false;
        }
    }

    /** One durable session is a claim candidate only when it overlaps the verified qualifying window. */
    private function sessionOverlapsWindow(object $session,string $windowStartUtc,string $windowEndUtc):bool{
        $windowStart=strtotime($windowStartUtc.' UTC');
        $windowEnd=strtotime($windowEndUtc.' UTC');
        if($windowStart===false||$windowEnd===false||$windowEnd<=$windowStart)return false;
        $join=trim((string)($session->join_at_utc??''));
        if($join===''||!GoogleWorkspaceClassroomRule::utc($join))return false;
        $joinTs=strtotime($join.' UTC');
        if($joinTs===false||$joinTs>=$windowEnd)return false;
        $leave=$session->leave_at_utc??null;
        if($leave===null||trim((string)$leave)==='')return true;
        $leave=trim((string)$leave);
        if(!GoogleWorkspaceClassroomRule::utc($leave))return false;
        $leaveTs=strtotime($leave.' UTC');
        return $leaveTs!==false&&$leaveTs>$windowStart;
    }

    /** Claims for one classroom inside the verified occurrence window plus tolerance, oldest first. */
    private function claims(int $classroomId,string $windowStartUtc,string $windowEndUtc,?int $bookingConfirmationVersion=null,?int $bookingReferenceId=null):array{
        global $wpdb;
        if(!isset($wpdb)||!is_object($wpdb))return array();
        $start=(int)strtotime($windowStartUtc.' UTC')-self::TOLERANCE_SECONDS;
        $end=(int)strtotime($windowEndUtc.' UTC')+self::TOLERANCE_SECONDS;
        $sql="SELECT * FROM {$wpdb->prefix}dzn_meet_classroom_events WHERE classroom_id=%d AND operation=%s AND created_at BETWEEN %s AND %s";
        $args=array($classroomId,self::OPERATION,gmdate('Y-m-d H:i:s',$start),gmdate('Y-m-d H:i:s',$end));
        if($bookingConfirmationVersion!==null||$bookingReferenceId!==null){
            // Booking correlation requires a provable claim bound to both the exact current
            // confirmation version and the exact active sealed reference; legacy/unprovable
            // version-only or null claims stay out of automatic mapping.
            if($bookingConfirmationVersion===null||$bookingReferenceId===null||$bookingConfirmationVersion<1||$bookingReferenceId<1)return array();
            $sql.=' AND provider_detail=%s';
            $args[]=self::claimBindingDetail($bookingConfirmationVersion,$bookingReferenceId);
        }
        $sql.=' ORDER BY created_at ASC,id ASC';
        return (array)$wpdb->get_results($wpdb->prepare($sql,...$args));
    }
}
