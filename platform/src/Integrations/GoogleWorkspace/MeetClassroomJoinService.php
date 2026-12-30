<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\ProviderReferenceVault;
use Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherDeliveryRepository;
use Delnavazan\Platform\Portals\{ParticipantJoinWindow,PortalAccessPolicy,PortalPrincipalResolver};

/**
 * Server-side resolution of the centralized Meet link for an owning participant.
 *
 * The browser never receives a provider reference until this service re-proves ownership, the exact
 * canonical schedule version and the shared join window. Readiness is also exposed as a controlled
 * state so the portal can show a truthful, localized recovery message instead of silently hiding the
 * action.
 */
final class MeetClassroomJoinService {
    /** How long a proved space policy is trusted before Join checks it again. */
    private const SPACE_CHECK_SECONDS=900;

    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?ProviderReferenceVault $vault=null,
        private ?BookingTeacherDeliveryRepository $bookings=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->vault??=new ProviderReferenceVault();
        $this->bookings??=new BookingTeacherDeliveryRepository();
    }

    public function forLesson(string $lessonUid,string $scheduleUid,string $role):?string{
        $context=$this->authorisedLessonContext($lessonUid,$scheduleUid,$role);
        return $context===null?null:$this->openForLesson($context);
    }

    /**
     * Resolve the central link for a participant who is pressing Join right now.
     *
     * Returns null only when the central projection is not in use — the one case where the legacy
     * Calendar reference is still the only link that exists. Once the organizer is configured, an
     * unusable classroom is repaired inline, because the reschedule hook or the co-host assignment
     * may have failed out of band. If it is still unusable this throws instead of letting the
     * caller serve the Calendar space: that space is host-gated, so the participant would wait in a
     * lobby that only a human on the organizer account could open.
     *
     * @throws \InvalidArgumentException when the central classroom cannot be prepared
     */
    public function resolveForLesson(string $lessonUid,string $scheduleUid,string $role):?string{
        $context=$this->authorisedLessonContext($lessonUid,$scheduleUid,$role);
        if($context===null)return null;
        $uri=$this->openForLesson($context);
        if($uri!==null){$this->clearJoinAlerts($context);return $uri;}
        if(!GoogleWorkspaceClassroomService::configured())return null;
        $this->repairLessonClassroom($context);
        $uri=$this->openForLesson($context);
        if($uri!==null){$this->clearJoinAlerts($context);return $uri;}
        throw new \InvalidArgumentException('portal_capability_unknown');
    }

    /**
     * Re-prove identity, ownership, canonical state and the join window before any provider work.
     *
     * @return array{lesson:object,schedule:object}|null
     */
    private function authorisedLessonContext(string $lessonUid,string $scheduleUid,string $role):?array{
        if(!in_array($role,array('teacher','student'),true))return null;
        $lessonUid=trim($lessonUid);$scheduleUid=trim($scheduleUid);
        if($lessonUid===''||$scheduleUid==='')return null;
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $lesson=$wpdb->get_row($wpdb->prepare("SELECT id,record_model,lifecycle_state,teacher_id,student_id FROM {$p}lessons WHERE uid=%s AND archived_at IS NULL LIMIT 1",$lessonUid));
        $schedule=$wpdb->get_row($wpdb->prepare("SELECT id,lesson_id,starts_at_utc,ends_at_utc,applicable_slot FROM {$p}canonical_lesson_schedule_versions WHERE uid=%s LIMIT 1",$scheduleUid));
        if(!$lesson||!$schedule||(int)$schedule->lesson_id!==(int)$lesson->id||(int)$schedule->applicable_slot!==1)return null;
        if((string)$lesson->record_model!=='canonical_term_lesson_v1'||(string)$lesson->lifecycle_state!=='authorised')return null;
        $principal=(new PortalPrincipalResolver())->resolve($role);
        PortalAccessPolicy::assertObject($role==='teacher'?'teacher_portal':'student_portal','lesson',(int)$lesson->id,$principal);
        if((int)$principal['id']!==($role==='teacher'?(int)$lesson->teacher_id:(int)$lesson->student_id))return null;
        if(!$this->withinWindow((string)$schedule->starts_at_utc,(string)$schedule->ends_at_utc))return null;
        return array('lesson'=>$lesson,'schedule'=>$schedule);
    }

    private function openForLesson(array $context):?string{
        $classroom=$this->repository->activeClassroomForLesson((int)$context['lesson']->id);
        if(!$classroom||!MeetCoHostRule::isReady((string)$classroom->classroom_state,(string)($classroom->cohost_state??'')))return null;
        if((int)$classroom->schedule_version_id!==(int)$context['schedule']->id)return null;
        $references=$this->openReferences($classroom);
        if($references===null||!MeetCoHostRule::spaceMatches($classroom,$references)){
            // The row says ready, but its active reference opens a different space than the one
            // that was configured and co-hosted. That verdict describes another room, so serving
            // this link would hand the class a lobby with nobody behind the door.
            return null;
        }
        $policy=$this->convergeSpacePolicy((int)$classroom->id);
        // Ask for the organizer here, for both roles: it is the account that admits a gated space
        // and the one that starts the recording, so the request must not depend on which
        // participant happened to press Join first.
        $door=MeetRecorderQueue::requestForLessonId((int)$context['lesson']->id);
        if(!$policy['proved']||!$policy['gated']||$policy['door_held']||$door)return $this->openUri($classroom);
        // A gated space with no co-host behind the door and no organizer on the way cannot start:
        // the caller repairs or reports instead of serving the lobby.
        return null;
    }

    /**
     * Prove the door of the space this classroom will open.
     *
     * The policy read-back alone is not enough: a gated space whose Teacher is not a live CO-HOST
     * is the exact "everyone is waiting for the host" class, and `cohost_state` is a verdict from
     * an earlier provisioning run rather than today's member list. Both are proved here.
     *
     * An answered check is cached for {@see self::SPACE_CHECK_SECONDS}; an unanswered one only
     * briefly, so the next Join retries instead of trusting a lookup that never happened.
     *
     * @return array{proved:bool,gated:bool,door_held:bool,policy:array<string,string>}
     */
    private function convergeSpacePolicy(int $classroomId):array{
        $key='dzn_meet_space_check_'.$classroomId;
        try{
            if(function_exists('get_transient')){
                $cached=get_transient($key);
                if(is_array($cached))return $cached;
            }
            $result=(new GoogleWorkspaceClassroomService($this->repository))->proveDoor($classroomId);
            $state=array(
                'proved'=>!empty($result['proved']),
                'gated'=>!empty($result['gated']),
                'door_held'=>!empty($result['door_held']),
                'policy'=>(array)($result['policy']??array()),
            );
            if(function_exists('set_transient'))set_transient($key,$state,$state['proved']?self::SPACE_CHECK_SECONDS:60);
            $alerts=new MeetAlertService($this->repository);
            if($state['gated']){
                $alerts->raise($classroomId,'meet_space_gated_at_join','meet_space_policy_gated',$this->spacePolicyDetail($state['policy']));
                if($state['proved']&&!$state['door_held']){
                    $alerts->raise($classroomId,'meet_space_door_unheld','meet_space_gated_without_cohost',$this->spacePolicyDetail($state['policy']));
                }elseif($state['door_held']){
                    $alerts->resolve($classroomId,'meet_space_door_unheld');
                }
                return $state;
            }
            $alerts->resolve($classroomId,'meet_space_gated_at_join');
            $alerts->resolve($classroomId,'meet_space_door_unheld');
            return $state;
        }catch(\Throwable){
            // A provider hiccup must never stop a legitimate join; the worker retries the policy.
            return array('proved'=>false,'gated'=>false,'door_held'=>false,'policy'=>array());
        }
    }

    /** @param array<string,string> $policy */
    private function spacePolicyDetail(array $policy):string{
        $parts=array();
        foreach($policy as $name=>$value)$parts[]=$name.'='.$value;
        return $parts?implode(', ',$parts):'space_reported_gated';
    }

    /**
     * Idempotent repair at the moment of need: `ensureForLesson()` recreates a missing classroom,
     * re-points a classroom left on an older schedule version, and retries a pending co-host
     * assignment. Failures are recorded as one operator alert per classroom.
     */
    private function repairLessonClassroom(array $context):void{
        $lessonId=(int)$context['lesson']->id;
        $hadClassroom=$this->repository->activeClassroomForLesson($lessonId)!==null;
        try{
            // The failed proof must not be cached across the repair, or the retry would only
            // replay the pre-repair verdict.
            $existing=$this->repository->activeClassroomForLesson($lessonId);
            if($existing&&function_exists('delete_transient'))delete_transient('dzn_meet_space_check_'.(int)$existing->id);
            (new GoogleWorkspaceClassroomService($this->repository))->ensureForLesson($lessonId,(int)$context['schedule']->id);
        }catch(\Throwable $error){
            $this->raiseJoinAlert($lessonId,$hadClassroom,$error);
        }
    }

    private function raiseJoinAlert(int $lessonId,bool $hadClassroom,\Throwable $error):void{
        try{
            if(function_exists('do_action'))do_action('dzn_meet_join_provisioning_failed',$lessonId,get_class($error),$error->getMessage());
            $classroom=$this->repository->activeClassroomForLesson($lessonId);
            if(!$classroom)return;
            (new MeetAlertService($this->repository))->raise(
                (int)$classroom->id,
                $hadClassroom?'meet_classroom_not_ready_at_join':'meet_classroom_missing_at_join',
                get_class($error),
                $error->getMessage()
            );
        }catch(\Throwable){}
    }

    private function clearJoinAlerts(array $context):void{
        try{
            $classroom=$this->repository->activeClassroomForLesson((int)$context['lesson']->id);
            if(!$classroom)return;
            $alerts=new MeetAlertService($this->repository);
            $alerts->resolve((int)$classroom->id,'meet_classroom_not_ready_at_join');
            $alerts->resolve((int)$classroom->id,'meet_classroom_missing_at_join');
            $alerts->resolve((int)$classroom->id,'meet_space_door_unheld');
        }catch(\Throwable){}
    }

    public function forBooking(string $confirmationUid,string $role):?string{
        $authorised=$this->authorisedBookingJoin($confirmationUid,$role);
        return $authorised===null?null:(string)$authorised['target'];
    }

    /**
     * Resolve the central booking join target together with the exact classroom, confirmation
     * version and sealed-reference projection identity that authorised it. The target URI is
     * derived from the same opened reference that passed spaceMatches(), and the classroom's
     * occurrence must exactly match the authorised confirmation occurrence. The caller stamps a
     * booking claim with this binding rather than re-reading a newer occurrence after a reschedule.
     *
     * @return array{target:string,classroom_id:int,confirmation_id:int,confirmation_version:int,reference_id:int}|null
     */
    public function authorisedBookingJoin(string $confirmationUid,string $role):?array{
        if(!in_array($role,array('teacher','student'),true))return null;
        $confirmationUid=trim($confirmationUid);
        if(!preg_match('/^[0-9A-Z]{26}$/D',$confirmationUid))return null;
        $principal=(new PortalPrincipalResolver())->resolve($role);
        $row=$this->bookings->confirmedForParticipant($confirmationUid,$role,(int)$principal['id']);
        if(!$row||(string)($row->confirmation_state??'')!=='confirmed')return null;
        $confirmationVersion=(int)($row->confirmation_version??0);
        if($confirmationVersion<1)return null;
        if(!$this->withinWindow((string)$row->starts_at_utc,(string)$row->ends_at_utc))return null;
        $classroom=$this->repository->activeClassroomForBooking((int)$row->confirmation_id);
        if(!$classroom||(int)($classroom->booking_confirmation_id??0)!==(int)$row->confirmation_id
            ||!MeetCoHostRule::isReady((string)$classroom->classroom_state,(string)($classroom->cohost_state??'')))return null;
        // A newer confirmation occurrence paired with a stale classroom projection must never
        // authorise a redirect or a claim for the mixed binding.
        if((string)($classroom->starts_at_utc??'')!==(string)$row->starts_at_utc
            ||(string)($classroom->ends_at_utc??'')!==(string)$row->ends_at_utc)return null;
        do_action('dzn_meet_booking_join_before_reference_open',(int)$classroom->id,(int)$row->confirmation_id,$confirmationVersion);
        $opened=$this->openVerifiedClassroomReference($classroom);
        if($opened===null)return null;
        return array(
            'target'=>$opened['uri'],
            'classroom_id'=>(int)$classroom->id,
            'confirmation_id'=>(int)$row->confirmation_id,
            'confirmation_version'=>$confirmationVersion,
            'reference_id'=>$opened['reference_id'],
        );
    }

    /**
     * Open the active classroom reference once and derive the redirect URI from that same opened
     * reference after proving it matches the classroom space. A concurrent reference replacement
     * can therefore never pair a URI with a space check performed against a different reference.
     *
     * @return array{uri:string,reference_id:int}|null
     */
    private function openVerifiedClassroomReference(object $classroom):?array{
        $row=$this->repository->reference((int)$classroom->id);
        if(!$row||(string)($row->state??'')!=='active')return null;
        try{
            $references=$this->vault->open('meet_classroom',(int)$classroom->id,$row);
            if(!is_array($references)||!MeetCoHostRule::spaceMatches($classroom,$references))return null;
            return array(
                'uri'=>GoogleWorkspaceClassroomRule::meetUri($references['join_uri_reference']??''),
                'reference_id'=>(int)$row->id,
            );
        }catch(\Throwable){
            return null;
        }
    }

    /**
     * Secret-free readiness for a portal row.
     *
     * @return array{state:string,reason:string}
     */
    public function readinessForRow(array $row,bool $isBooking):array{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        if($isBooking){
            $uid=trim((string)($row['confirmation_uid']??''));
            if(!preg_match('/^[0-9A-Z]{26}$/D',$uid))return $this->readiness('invalid','booking_identity_invalid');
            $confirmation=$wpdb->get_row($wpdb->prepare(
                "SELECT id,state,starts_at_utc,ends_at_utc FROM {$p}booking_request_confirmations WHERE uid=%s LIMIT 1",
                $uid
            ));
            if(!$confirmation)return $this->readiness('missing','booking_not_found');
            if((string)$confirmation->state!=='confirmed')return $this->readiness('unavailable','booking_not_confirmed');
            $classroom=$this->repository->activeClassroomForBooking((int)$confirmation->id);
            if(!$classroom)$classroom=$this->repository->latestClassroomForBooking((int)$confirmation->id);
            if(!$classroom)return $this->readiness('missing','classroom_missing');
            return $this->classroomReadiness($classroom);
        }

        $lessonUid=trim((string)($row['lesson_uid']??''));
        $scheduleUid=trim((string)($row['schedule_version_uid']??''));
        if(!preg_match('/^[0-9A-Z]{26}$/D',$lessonUid)||!preg_match('/^[0-9A-Z]{26}$/D',$scheduleUid))return $this->readiness('invalid','schedule_identity_invalid');
        $lesson=$wpdb->get_row($wpdb->prepare(
            "SELECT id,record_model,lifecycle_state FROM {$p}lessons WHERE uid=%s AND archived_at IS NULL LIMIT 1",
            $lessonUid
        ));
        $schedule=$wpdb->get_row($wpdb->prepare(
            "SELECT id,lesson_id,applicable_slot FROM {$p}canonical_lesson_schedule_versions WHERE uid=%s LIMIT 1",
            $scheduleUid
        ));
        if(!$lesson||(string)$lesson->record_model!=='canonical_term_lesson_v1')return $this->readiness('missing','lesson_not_found');
        if((string)$lesson->lifecycle_state==='cancelled')return $this->readiness('cancelled','lesson_cancelled');
        if((string)$lesson->lifecycle_state==='completed')return $this->readiness('completed','lesson_completed');
        if((string)$lesson->lifecycle_state!=='authorised')return $this->readiness('unavailable','lesson_not_active');
        if(!$schedule||(int)$schedule->lesson_id!==(int)$lesson->id||(int)$schedule->applicable_slot!==1)return $this->readiness('invalid','schedule_not_current');
        $classroom=$this->repository->activeClassroomForLesson((int)$lesson->id);
        if(!$classroom)$classroom=$this->repository->latestClassroomForLesson((int)$lesson->id);
        if(!$classroom)return $this->readiness('missing','classroom_missing');
        if((int)$classroom->schedule_version_id!==(int)$schedule->id)return $this->readiness('provisioning','schedule_reschedule_pending');
        return $this->classroomReadiness($classroom);
    }

    /** Read-model availability check used by the theme; no provider reference is returned. */
    public function readyForRow(array $row,bool $isBooking):bool{
        $readiness=$this->readinessForRow($row,$isBooking);
        // A space mismatch is repaired inline the moment Join is pressed, so the action must stay
        // available: hiding it would make the mismatch unrecoverable from the portal itself.
        return $readiness['state']==='ready'
            ||($readiness['state']==='provisioning'&&$readiness['reason']==='classroom_space_mismatch');
    }

    /**
     * A central projection attempt exists even when it is blocked or has lost its active slot.
     * Legacy teacher-owned links must never bypass that central state.
     */
    public function hasActiveClassroomForLessonUid(string $lessonUid):bool{
        $lessonUid=trim($lessonUid);
        if(!preg_match('/^[0-9A-Z]{26}$/D',$lessonUid))return false;
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return (bool)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$p}meet_classrooms c INNER JOIN {$p}lessons l ON l.id=c.lesson_id
             WHERE l.uid=%s AND c.classroom_state<>'cancelled' LIMIT 1",
            $lessonUid
        ));
    }

    public function hasActiveClassroomForBookingUid(string $confirmationUid):bool{
        $confirmationUid=trim($confirmationUid);
        if(!preg_match('/^[0-9A-Z]{26}$/D',$confirmationUid))return false;
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return (bool)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$p}meet_classrooms c INNER JOIN {$p}booking_request_confirmations b ON b.id=c.booking_confirmation_id
             WHERE b.uid=%s AND c.classroom_state<>'cancelled' LIMIT 1",
            $confirmationUid
        ));
    }

    /** Whether a ready central classroom exists (used by the read models to label the card). */
    public function availableForLesson(int $lessonId,int $scheduleVersionId):bool{
        $classroom=$this->repository->activeClassroomForLesson($lessonId);
        return $classroom&&MeetCoHostRule::isReady((string)$classroom->classroom_state,(string)($classroom->cohost_state??''))&&(int)$classroom->schedule_version_id===$scheduleVersionId;
    }

    public function hasPlayableRecordingForLessonUid(string $lessonUid):bool{
        $lessonUid=trim($lessonUid);
        if(!preg_match('/^[0-9A-Z]{26}$/D',$lessonUid))return false;
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return (bool)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_recording_artifacts a INNER JOIN {$p}meet_classrooms c ON c.id=a.classroom_id INNER JOIN {$p}lessons l ON l.id=c.lesson_id WHERE l.uid=%s AND c.active_slot=1 AND a.drive_file_id IS NOT NULL AND a.playback_verified_at IS NOT NULL LIMIT 1",$lessonUid));
    }

    private function classroomReadiness(object $classroom):array{
        $state=(string)$classroom->classroom_state;
        $cohost=(string)($classroom->cohost_state??MeetCoHostRule::PENDING);
        if($state==='cancelled')return $this->readiness('cancelled','classroom_cancelled');
        if($state==='blocked'||$cohost===MeetCoHostRule::BLOCKED)return $this->readiness('blocked','cohost_or_access_blocked');
        if($state==='failed')return $this->readiness('failed','classroom_projection_failed');
        if($state==='provisioning'||in_array($cohost,array(MeetCoHostRule::PENDING,MeetCoHostRule::RETRYABLE),true))return $this->readiness('provisioning','classroom_provisioning');
        if(!MeetCoHostRule::isReady($state,$cohost))return $this->readiness('unavailable','classroom_not_ready');
        $reference=$this->repository->reference((int)$classroom->id);
        if(!$reference||(string)$reference->state!=='active')return $this->readiness('unavailable','reference_missing');
        $references=$this->openReferences($classroom);
        if($references===null||!MeetCoHostRule::spaceMatches($classroom,$references))return $this->readiness('provisioning','classroom_space_mismatch');
        return $this->readiness('ready','ready');
    }

    private function readiness(string $state,string $reason):array{
        return array('state'=>$state,'reason'=>$reason);
    }

    private function openUri(object $classroom):?string{
        $row=$this->repository->reference((int)$classroom->id);
        if(!$row||(string)$row->state!=='active')return null;
        try{
            $refs=$this->vault->open('meet_classroom',(int)$classroom->id,$row);
            $uri=GoogleWorkspaceClassroomRule::meetUri($refs['join_uri_reference']??'');
            return $uri;
        }catch(\Throwable){return null;}
    }

    /**
     * Open the sealed reference for one classroom.
     *
     * @return array<string,mixed>|null
     */
    private function openReferences(object $classroom):?array{
        $row=$this->repository->reference((int)$classroom->id);
        if(!$row||(string)$row->state!=='active')return null;
        try{
            $references=$this->vault->open('meet_classroom',(int)$classroom->id,$row);
            return is_array($references)?$references:null;
        }catch(\Throwable){return null;}
    }

    private function withinWindow(string $startsAtUtc,string $endsAtUtc):bool{
        $start=strtotime($startsAtUtc.' UTC');$end=strtotime($endsAtUtc.' UTC');
        return $start!==false&&$end!==false&&ParticipantJoinWindow::contains($start,$end,time());
    }
}
