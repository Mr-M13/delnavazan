<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\RecordingDecisionAuthorityService;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Official Google Meet recording lifecycle and consent-controlled playback.
 *
 * Google Meet artifacts are written to the meeting organizer's Drive, which is the Delnavazan
 * organizer account. This service only reads the official artifacts:
 *   spaces.get → conferenceRecords.list → recordings.list → Drive files.get.
 * It never starts a second recorder, never injects into the Meet UI and never rewrites sharing.
 */
class MeetRecordingService {
    private const END_GRACE_SECONDS=1800;
    private const PROCESSING_GRACE_SECONDS=7200;
    /** A recording that ended this long before the last participant left was cut short. */
    private const TRUNCATION_GRACE_SECONDS=300;

    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?GoogleWorkspaceApiClient $api=null,
        private ?RecordingDecisionAuthorityService $recording=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->api??=new GoogleWorkspaceApiClient($this->repository);
        $this->recording??=new RecordingDecisionAuthorityService();
    }

    /** Reconcile one ended classroom: conference record, participant sessions and recordings. */
    public function reconcileClassroom(int $classroomId):array{
        $classroom=$this->repository->classroom($classroomId);
        if(!$classroom)throw new \InvalidArgumentException('meet_classroom_required');
        // Booking classrooms have no Lesson yet, but they do have their own sealed Calendar/Meet
        // reference. Reconciling them is what makes the official conference record (and therefore
        // participant attendance) available before the post-intro outcome creates the Lesson.
        if((int)$classroom->lesson_id<1&&(int)($classroom->booking_confirmation_id??0)<1)return array('reconciled'=>false,'reason'=>'classroom_without_lesson');
        $references=$this->references($classroom);
        if($references===null)return array('reconciled'=>false,'reason'=>'reference_unavailable');
        $code=GoogleWorkspaceClassroomRule::meetingCode((string)$references['join_uri_reference']);
        $records=$this->api->listConferenceRecords($code);
        if($records['status']<200||$records['status']>=300)return array('reconciled'=>false,'reason'=>'conference_records_unavailable','response'=>$records);
        $confirmationId=(int)($classroom->booking_confirmation_id??0);
        $selectionConfirmation=null;
        $selectionHistory=array('recorded'=>false,'complete'=>true,'starts'=>array());
        $selectionConfirmationVersion=0;
        if($confirmationId>0){
            $selectionConfirmation=$this->readConfirmation($confirmationId);
            if(!$selectionConfirmation)return array('reconciled'=>false,'reason'=>'occurrence_binding_unavailable');
            $selectionHistory=$this->repository->introRescheduleHistory((int)($selectionConfirmation->booking_request_id??0));
            if((bool)($selectionHistory['recorded']??false)&&!(bool)($selectionHistory['complete']??true)){
                return array('reconciled'=>false,'reason'=>'occurrence_binding_unavailable');
            }
            $selectionConfirmationVersion=(int)($selectionConfirmation->version??0);
        }
        $selected=$this->selectRecord((array)($records['body']['conferenceRecords']??array()),$classroom,$selectionConfirmation,$selectionHistory);
        if($selected===null)return $this->handleMissingRecord($classroom);
        $record=$this->upsertConferenceRecord($classroom,$selected,$selectionConfirmationVersion);
        if($record===null)return array('reconciled'=>false,'reason'=>'occurrence_binding_unavailable');
        $recordings=$this->api->listRecordings((string)$record->conference_record_name);
        $artifacts=array();
        if($recordings['status']>=200&&$recordings['status']<300){
            foreach((array)($recordings['body']['recordings']??array()) as $recording){
                if(is_array($recording))$artifacts[]=$this->upsertRecording($classroom,$record,$recording);
            }
        }
        $this->checkRecordingHealth($classroom,$record,$artifacts);
        return array('reconciled'=>true,'conference_record_id'=>(int)$record->id,'recordings'=>$artifacts);
    }

    /** Access token/file handle for the authenticated streaming controller. */
    public function streamHandleForFile(string $fileId):array{
        GoogleWorkspaceClassroomRule::driveFileId($fileId);
        return array('file_id'=>$fileId,'access_token'=>$this->api->accessToken());
    }

    // ---- Reconciliation --------------------------------------------------------------------
    public function selectRecord(array $records,object $classroom,?object $confirmation=null,?array $history=null):?array{
        $lessonStart=(int)strtotime((string)$classroom->starts_at_utc.' UTC');
        $confirmationId=(int)($classroom->booking_confirmation_id??0);
        if($confirmationId>0){
            if(!$confirmation){
                $confirmation=$this->readConfirmation($confirmationId);
                if(!$confirmation)return null;
                $history=null;
            }
            if($history===null)$history=$this->repository->introRescheduleHistory((int)($confirmation->booking_request_id??0));
        }else{
            $history??=array('recorded'=>false,'complete'=>true,'starts'=>array());
        }
        $confirmationVersion=$confirmation?(int)($confirmation->version??0):0;
        $recorded=(bool)($history['recorded']??false);
        $complete=(bool)($history['complete']??true);
        $previousStarts=(array)($history['starts']??array());
        // A recorded reschedule with unreadable history, or an unknown confirmation
        // version, cannot distinguish the current occurrence from an earlier one.
        if($recorded&&(!$complete||$confirmationVersion<1))return null;
        $best=null;$bestDistance=PHP_INT_MAX;
        foreach($records as $record){
            if(!is_array($record))continue;
            $start=GoogleWorkspaceClassroomRule::fromRfc3339((string)($record['startTime']??''));
            if($start===null)continue;
            $distance=abs((int)strtotime($start.' UTC')-$lessonStart);
            // A conference record more than 12 hours away cannot belong to this occurrence.
            if($distance>12*3600)continue;
            if($recorded){
                $name=GoogleWorkspaceClassroomRule::conferenceRecordName((string)($record['name']??''));
                $existing=$name!==''?$this->repository->conferenceRecordByName($name):null;
                if($existing){
                    // A stored record is eligible only when it was stamped for this occurrence.
                    if((int)($existing->confirmation_version??0)!==$confirmationVersion)continue;
                }elseif(IntroAttendanceEvidenceService::stampOccurrenceVersion($classroom,$start,$previousStarts,$confirmationVersion,true,$complete)<1){
                    continue;
                }
            }
            if($distance<$bestDistance){$best=$record;$bestDistance=$distance;}
        }
        return $best;
    }

    public function upsertConferenceRecord(object $classroom,array $record,int $expectedConfirmationVersion=0):?object{
        // Publication owns one transaction: it locks the classroom and the canonical booking
        // confirmation, validates them against the selection snapshot, and only then returns an
        // existing row or writes the new row plus the guarded classroom pointer.
        try{$this->beginPublication();}catch(\Throwable $error){return null;}
        try{
            $current=$this->repository->classroom((int)$classroom->id,true);
            if(!$current
                ||(int)$current->version!==(int)$classroom->version
                ||(string)$current->starts_at_utc!==(string)$classroom->starts_at_utc
                ||(string)$current->ends_at_utc!==(string)$classroom->ends_at_utc){
                $this->repository->rollback();
                return null;
            }
            $classroom=$current;
            $confirmationId=(int)($classroom->booking_confirmation_id??0);
            $confirmation=$confirmationId>0?$this->readConfirmation($confirmationId,true):null;
            if($confirmationId>0&&!$confirmation){$this->repository->rollback();return null;}
            $confirmationVersion=$confirmation?(int)($confirmation->version??0):0;
            if($expectedConfirmationVersion>0&&$confirmationVersion!==$expectedConfirmationVersion){
                $this->repository->rollback();
                return null;
            }
            $name=GoogleWorkspaceClassroomRule::conferenceRecordName((string)($record['name']??''));
            $history=$confirmation?$this->repository->introRescheduleHistory((int)($confirmation->booking_request_id??0)):array('recorded'=>false,'complete'=>true,'starts'=>array());
            $recorded=(bool)($history['recorded']??false);
            $complete=(bool)($history['complete']??true);
            // An unreadable binding check must defer publication before any row is written; a
            // retry after the audit store recovers can then bind the same conference correctly.
            if($recorded&&!$complete){$this->repository->rollback();return null;}
            $existing=$this->repository->conferenceRecordByName($name);
            if($existing){
                // After a reschedule an existing conference may be returned only when its durable
                // stamp belongs to the confirmation version locked for this publication.
                if($recorded&&(int)($existing->confirmation_version??0)!==$confirmationVersion){
                    $this->repository->rollback();
                    return null;
                }
                $this->repository->commit();
                return $existing;
            }
            $start=GoogleWorkspaceClassroomRule::fromRfc3339((string)($record['startTime']??''));
            $end=GoogleWorkspaceClassroomRule::fromRfc3339((string)($record['endTime']??''));
            $previousStarts=(array)($history['starts']??array());
            $occurrenceVersion=0;
            if($start!==null){
                $occurrenceVersion=IntroAttendanceEvidenceService::stampOccurrenceVersion($classroom,$start,$previousStarts,$confirmationVersion,$recorded,$complete);
            }
            $id=$this->repository->insertConferenceRecord(array(
                'uid'=>Identifier::uid(),'classroom_id'=>(int)$classroom->id,'conference_record_name'=>$name,
                'space_name'=>$record['space']??null,'start_time'=>$start,'end_time'=>$end,
                'recording_expected'=>(string)$classroom->recording_state==='configured'?1:0,
                'confirmation_version'=>$occurrenceVersion>0?$occurrenceVersion:null,
                'discovered_at'=>gmdate('Y-m-d H:i:s'),'created_at'=>gmdate('Y-m-d H:i:s'),
            ));
            $this->beforePointerUpdate($classroom);
            $updated=$this->repository->updateClassroom((int)$classroom->id,array('conference_record_name'=>$name,'updated_at'=>gmdate('Y-m-d H:i:s')),array('version'=>(int)$classroom->version));
            if($updated!==1){$this->repository->rollback();return null;}
            $this->repository->commit();
        }catch(\Throwable $error){
            $this->repository->rollback();
            throw $error;
        }
        return $this->repository->conferenceRecordByName($name)?:(object)array('id'=>$id,'conference_record_name'=>$name);
    }

    /** Test seam for an unreadable confirmation snapshot; production reads the repository. */
    protected function readConfirmation(int $confirmationId,bool $lock=false):?object{return $this->repository->bookingConfirmation($confirmationId,$lock);}

    /** Checked transaction start; a failed start throws before any publication write. */
    protected function beginPublication():void{$this->repository->begin();}

    /** Test seam for the interleaving between the conference insert and the classroom pointer update. */
    protected function beforePointerUpdate(object $classroom):void{}

    private function upsertRecording(object $classroom,object $record,array $recording):array{
        $name=GoogleWorkspaceClassroomRule::recordingName((string)($recording['name']??''));
        $state=(string)($recording['state']??'');
        if(!in_array($state,GoogleWorkspaceClassroomRule::RECORDING_STATES,true))$state='STATE_UNSPECIFIED';
        $fileId=null;
        $destination=$recording['driveDestination']??null;
        if(is_array($destination)&&trim((string)($destination['file']??''))!=='')$fileId=GoogleWorkspaceClassroomRule::driveFileId((string)$destination['file']);
        $existing=$this->repository->recording($name);
        $now=gmdate('Y-m-d H:i:s');
        if(!$existing){
            $id=$this->repository->insertRecording(array(
                'uid'=>Identifier::uid(),'classroom_id'=>(int)$classroom->id,'conference_record_id'=>(int)$record->id,
                'recording_name'=>$name,'state'=>$state,'drive_file_id'=>$fileId,
                'export_uri_digest'=>isset($destination['exportUri'])?hash('sha256','dzn-drive-export:'.(string)$destination['exportUri']):null,
                'start_time'=>GoogleWorkspaceClassroomRule::fromRfc3339((string)($recording['startTime']??'')),
                'end_time'=>GoogleWorkspaceClassroomRule::fromRfc3339((string)($recording['endTime']??'')),
                'file_verified_at'=>null,'playback_verified_at'=>null,'publicly_shared'=>0,
                'privacy_state'=>MeetRecordingPrivacyRule::UNVERIFIED,'privacy_checked_at'=>null,
                'privacy_error_code'=>null,'privacy_error_detail'=>null,
                'consent_snapshot_digest'=>$classroom->recording_consent_digest,
                'failure_reason_code'=>null,'created_at'=>$now,'updated_at'=>$now,
            ));
            $existing=$this->repository->recording($name);
        }else{
            $this->repository->updateRecording((int)$existing->id,array(
                'state'=>$state,'drive_file_id'=>$fileId?:$existing->drive_file_id,
                'end_time'=>GoogleWorkspaceClassroomRule::fromRfc3339((string)($recording['endTime']??''))?:$existing->end_time,
                'updated_at'=>$now,
            ),array('id'=>(int)$existing->id));
            $existing=$this->repository->recording($name);
        }
        $result=array('recording_name'=>$name,'state'=>$state,'drive_file_id'=>$fileId,'verified'=>false);
        if($fileId!==null&&in_array($state,array('ENDED','FILE_GENERATED'),true)){
            $verification=$this->verifyDriveFile((int)$classroom->id,(int)$existing->id,$fileId);
            $result=array_merge($result,$verification);
        }
        return $result;
    }

    /**
     * Verify metadata, explicit Drive permissions, and a readable MP4.
     *
     * Missing permissions, an API refusal or any non-organizer share is a verification failure;
     * playback is denied. Only an explicit organizer-only permission list becomes verified_private.
     */
    private function verifyDriveFile(int $classroomId,int $artifactId,string $fileId):array{
        $metadata=$this->api->driveFile($fileId);
        if($metadata['status']<200||$metadata['status']>=300){
            return $this->markPrivacyFailure($classroomId,$artifactId,'drive_metadata_unavailable',$metadata,'drive_metadata_unavailable');
        }
        $mime=(string)($metadata['body']['mimeType']??'');
        $size=(int)($metadata['body']['size']??0);
        if($mime!=='video/mp4'||$size<1){
            $this->repository->updateRecording($artifactId,array('failure_reason_code'=>'recording_not_playable','updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>$artifactId));
            return array('verified'=>false,'reason'=>'recording_not_playable','mime_type'=>$mime);
        }
        $permissions=$this->api->driveFilePermissions($fileId);
        if($permissions['status']<200||$permissions['status']>=300){
            return $this->markPrivacyFailure($classroomId,$artifactId,'drive_permissions_unavailable',$permissions,'drive_permissions_unavailable');
        }
        $list=$permissions['body']['permissions']??null;
        if(!is_array($list)){
            return $this->markPrivacyFailure($classroomId,$artifactId,'drive_permissions_missing',$permissions,'drive_permissions_missing');
        }
        try{$health=(new GoogleWorkspaceOAuthService($this->repository))->health();}catch(\Throwable){$health=array();}
        $organizer=(string)($health['organizer_email']??GoogleWorkspaceClassroomRule::organizerEmail());
        $privacy=MeetRecordingPrivacyRule::classify($list,$organizer);
        if(!MeetRecordingPrivacyRule::canPlayback($privacy['state'])){
            $this->repository->updateRecording($artifactId,array(
                'file_verified_at'=>gmdate('Y-m-d H:i:s'),'playback_verified_at'=>null,
                'publicly_shared'=>$privacy['state']===MeetRecordingPrivacyRule::PUBLIC_SHARED?1:0,
                'privacy_state'=>$privacy['state'],'privacy_checked_at'=>gmdate('Y-m-d H:i:s'),
                'privacy_error_code'=>$privacy['reason'],'privacy_error_detail'=>null,
                'failure_reason_code'=>'recording_privacy_not_private','updated_at'=>gmdate('Y-m-d H:i:s'),
            ),array('id'=>$artifactId));
            $alert=MeetRecordingPrivacyRule::alertCode($privacy['state']);
            if($alert!==null)$this->raiseAlert($classroomId,$alert,$privacy['reason'],null);
            return array('verified'=>false,'reason'=>'recording_privacy_not_private','privacy_state'=>$privacy['state'],'privacy_reason'=>$privacy['reason']);
        }
        $probe=$this->api->driveProbe($fileId);
        if(!in_array($probe['status'],array(200,206),true)){
            $this->repository->updateRecording($artifactId,array(
                'privacy_state'=>$privacy['state'],'privacy_checked_at'=>gmdate('Y-m-d H:i:s'),
                'file_verified_at'=>gmdate('Y-m-d H:i:s'),'playback_verified_at'=>null,
                'failure_reason_code'=>'recording_probe_failed','updated_at'=>gmdate('Y-m-d H:i:s'),
            ),array('id'=>$artifactId));
            $this->raiseAlert($classroomId,'recording_unplayable','recording_probe_failed',$this->providerDetail($probe));
            return array('verified'=>false,'reason'=>'recording_probe_failed','response_status'=>$probe['status']);
        }
        $now=gmdate('Y-m-d H:i:s');
        $this->repository->updateRecording($artifactId,array(
            'file_verified_at'=>$now,'playback_verified_at'=>$now,'publicly_shared'=>0,
            'privacy_state'=>$privacy['state'],'privacy_checked_at'=>$now,
            'privacy_error_code'=>null,'privacy_error_detail'=>null,
            'failure_reason_code'=>null,'updated_at'=>$now,
        ),array('id'=>$artifactId));
        $this->repository->updateClassroom($classroomId,array('recording_state'=>'recorded','updated_at'=>$now),array('id'=>$classroomId));
        return array('verified'=>true,'publicly_shared'=>false,'privacy_state'=>$privacy['state']);
    }

    private function markPrivacyFailure(int $classroomId,int $artifactId,string $reason,array $response,string $failureCode):array{
        $detail=$this->providerDetail($response);
        $this->repository->updateRecording($artifactId,array(
            'privacy_state'=>MeetRecordingPrivacyRule::VERIFICATION_FAILED,'privacy_checked_at'=>gmdate('Y-m-d H:i:s'),
            'privacy_error_code'=>$reason,'privacy_error_detail'=>$detail,
            'playback_verified_at'=>null,'failure_reason_code'=>$failureCode,'updated_at'=>gmdate('Y-m-d H:i:s'),
        ),array('id'=>$artifactId));
        $this->raiseAlert($classroomId,'recording_privacy_unverified',$reason,$detail);
        return array('verified'=>false,'reason'=>'recording_privacy_unverified','privacy_reason'=>$reason);
    }

    private function providerDetail(array $response):?string{
        $status=(int)($response['status']??0);
        $class=trim((string)($response['error_class']??''));
        $message=trim((string)($response['error_message']??''));
        $detail=trim(($status>0?'HTTP '.$status.' ':'HTTP 0 ').$class.($message!==''?' · '.$message:''));
        return $detail!==''?substr($detail,0,255):null;
    }

    private function checkRecordingHealth(object $classroom,object $record,array $artifacts):void{
        $now=time();
        $end=(int)strtotime((string)$classroom->ends_at_utc.' UTC');
        if((string)$classroom->recording_state==='configured'&&$end+self::PROCESSING_GRACE_SECONDS<$now&&$artifacts===array()){
            $this->raiseAlert((int)$classroom->id,'recording_missing','recording_expected_but_absent');
        }
        foreach($artifacts as $artifact){
            $state=(string)($artifact['state']??'');
            if(in_array($state,array('ENDED','FILE_GENERATED'),true)&&$now<$end&&(string)$classroom->recording_state==='configured'){
                $this->raiseAlert((int)$classroom->id,'recording_ended_early','recording_ended_unexpectedly');
            }
            if($state==='STARTED'&&$end+self::PROCESSING_GRACE_SECONDS<$now){
                $this->raiseAlert((int)$classroom->id,'recording_did_not_end','recording_ended_unexpectedly');
            }
            if(!in_array($state,array('ENDED','FILE_GENERATED'),true))continue;
            // Default-on recording is a product decision, but an artifact with no explicit Student or
            // guardian decision is an unresolved consent state and must reach an operator, not only a log.
            if((int)($classroom->student_id??0)>0&&!$this->recording->hasExplicitStudentRecordingDecision((int)$classroom->student_id)){
                $this->raiseAlert((int)$classroom->id,'recording_without_student_decision','recording_default_on_without_decision','A class was recorded with no explicit Student or guardian recording decision. Review the consent record before retaining or using the recording.');
            }
            if(empty($artifact['verified'])&&$end+self::PROCESSING_GRACE_SECONDS<$now){
                $this->raiseAlert((int)$classroom->id,'recording_unplayable','recording_processing_stalled');
            }
        }
        if($record->end_time!==null&&$end+self::PROCESSING_GRACE_SECONDS<$now&&$classroom->recording_state==='configured'&&$artifacts===array()){
            $this->raiseAlert((int)$classroom->id,'recording_ended_without_artifact','recording_ended_unexpectedly');
        }
        $this->checkTruncatedRecording($classroom,$record);
    }

    /**
     * Detect a recording that ended while participants demonstrably stayed in the call.
     *
     * Reconciliation runs after the lesson, so the in-lesson early-end check above can never see a
     * recording stop mid-class. The durable participant sessions are the post-hoc signal: when the
     * last participant left at least TRUNCATION_GRACE_SECONDS after the recording's end time, the
     * recording was cut short by the provider (for example an organizer Drive quota stop) rather
     * than the class simply ending early. The artifact keeps its verification but is marked so the
     * evidence trail shows it was truncated.
     */
    private function checkTruncatedRecording(object $classroom,object $record):void{
        // The classroom's recording_state flips to `recorded` as soon as a file is verified, so the
        // durable expectation flag on the conference record is the signal here.
        if((int)($record->recording_expected??0)!==1)return;
        $presence=$this->latestParticipantPresence((int)$classroom->id);
        if($presence===null)return;
        foreach($this->repository->recordingsForClassroom((int)$classroom->id) as $row){
            if((int)($row->conference_record_id??0)!==(int)($record->id??0))continue;
            $state=(string)($row->state??'');
            if(!in_array($state,array('ENDED','FILE_GENERATED'),true))continue;
            $artifactEnd=(string)($row->end_time??'');
            if($artifactEnd==='')continue;
            if(strtotime($artifactEnd.' UTC')+self::TRUNCATION_GRACE_SECONDS>=strtotime($presence.' UTC'))continue;
            $this->raiseAlert((int)$classroom->id,'recording_ended_early','recording_stopped_while_participants_remained');
            if((string)($row->failure_reason_code??'')===''){
                $this->repository->updateRecording((int)$row->id,array(
                    'failure_reason_code'=>'recording_ended_early','updated_at'=>gmdate('Y-m-d H:i:s'),
                ),array('id'=>(int)$row->id));
            }
        }
    }

    /** Latest durable participant presence for a classroom, or null while nothing is known. */
    private function latestParticipantPresence(int $classroomId):?string{
        $latest=null;
        foreach($this->repository->participantSessionsForClassroom($classroomId) as $session){
            $leave=(string)($session->leave_at_utc??'');
            $observed=(string)($session->observed_at??'');
            $candidate=$leave!==''?$leave:$observed;
            if($candidate==='')continue;
            if($latest===null||strtotime($candidate.' UTC')>strtotime($latest.' UTC'))$latest=$candidate;
        }
        return $latest;
    }

    private function handleMissingRecord(object $classroom):array{
        $end=(int)strtotime((string)$classroom->ends_at_utc.' UTC');
        if($end+self::PROCESSING_GRACE_SECONDS<time()&&(string)$classroom->recording_state==='configured'){
            $this->raiseAlert((int)$classroom->id,'recording_missing','conference_record_absent');
        }
        $this->repository->updateClassroom((int)$classroom->id,array('updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>(int)$classroom->id));
        return array('reconciled'=>false,'reason'=>'conference_record_absent');
    }

    private function raiseAlert(int $classroomId,string $code,string $detail,?string $detailText=null):void{
        // One shared channel: recording and attendance alerts dedupe, page and resolve alike.
        (new MeetAlertService($this->repository))->raise($classroomId,$code,$detail,$detailText);
    }

    private function references(object $classroom):?array{
        $row=$this->repository->reference((int)$classroom->id);
        if(!$row)return null;
        try{return (new \Delnavazan\Platform\Core\Application\ProviderReferenceVault())->open('meet_classroom',(int)$classroom->id,$row);}
        catch(\Throwable){return null;}
    }
}
