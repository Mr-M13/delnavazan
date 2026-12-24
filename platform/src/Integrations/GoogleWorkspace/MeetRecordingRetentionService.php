<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\Recording\RecordingFeatureFlags;
use Delnavazan\Platform\Core\Application\RecordingDecisionAuthorityService;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Background retention processor for Google Meet recordings.
 *
 * Short recordings are removed from Drive only after a fresh private-visibility check and a
 * safe-policy decision. Longer recordings are renamed to Instrument – Term – Lesson, enriched
 * with the official Google Meet transcript and metadata, copied to Mbox under the instrument
 * folder, verified byte-for-byte and by SHA-256, and only then removed from Drive.
 *
 * Every step is idempotent and leaves the Drive original in place on any uncertainty.
 */
final class MeetRecordingRetentionService {
    private ?GoogleWorkspaceRepository $repository;
    private ?GoogleWorkspaceApiClient $api;
    private RecordingDecisionAuthorityService $decisions;
    private ?MeetRecordingMboxArchive $archive;
    /** @var callable */
    private $clock;

    public function __construct(
        ?GoogleWorkspaceRepository $repository=null,
        ?GoogleWorkspaceApiClient $api=null,
        ?RecordingDecisionAuthorityService $decisions=null,
        ?MeetRecordingMboxArchive $archive=null,
        ?callable $clock=null
    ){
        $this->repository=$repository??new GoogleWorkspaceRepository();
        $this->api=$api;
        $this->decisions=$decisions??new RecordingDecisionAuthorityService();
        $this->archive=$archive??new MeetRecordingMboxArchive();
        $this->clock=$clock??static fn():int=>time();
    }

    /**
     * Process a bounded batch of verified private artifacts.
     *
     * @return array{processed:int,deleted_short:int,archived:int,retry:int,needs_review:int,failed:int}
     */
    public function processDue(int $limit=10):array{
        $result=array('processed'=>0,'deleted_short'=>0,'archived'=>0,'retry'=>0,'needs_review'=>0,'failed'=>0);
        foreach($this->repository->dueRecordingRetentionArtifacts($limit) as $artifact){
            try{
                $outcome=$this->processArtifact($artifact);
                $result['processed']++;
                $state=(string)($outcome['state']??'');
                if($state==='deleted_short')$result['deleted_short']++;
                elseif($state==='completed')$result['archived']++;
                elseif($state==='retry'||$state==='pending')$result['retry']++;
                elseif($state==='needs_review')$result['needs_review']++;
                elseif($state==='failed')$result['failed']++;
            }catch(\Throwable $error){
                $result['processed']++;
                $result['failed']++;
                if(function_exists('do_action'))do_action('dzn_meet_recording_retention_artifact_failed',(int)($artifact->id??0),get_class($error));
            }
        }
        return $result;
    }

    /**
     * @param object|int|string $artifactOrId
     * @return array{state:string,reason?:string}
     */
    public function processArtifact(object|int|string $artifactOrId,bool $force=false):array{
        $artifact=is_object($artifactOrId)
            ?$artifactOrId
            :$this->repository->recordingArtifact((int)$artifactOrId);
        if(!$artifact)return array('state'=>'skipped','reason'=>'artifact_not_found');
        if(!in_array((string)($artifact->state??''),array('ENDED','FILE_GENERATED'),true))return array('state'=>'skipped','reason'=>'recording_not_ended');
        if(trim((string)($artifact->drive_file_id??''))==='')return array('state'=>'skipped','reason'=>'drive_file_missing');
        if((string)($artifact->privacy_state??'')!==MeetRecordingPrivacyRule::VERIFIED_PRIVATE)return array('state'=>'skipped','reason'=>'privacy_not_verified');
        if(empty($artifact->file_verified_at))return array('state'=>'skipped','reason'=>'recording_not_verified');

        $processing=$this->repository->recordingProcessing((int)$artifact->id);
        if($processing&&!$force&&in_array((string)$processing->state,array('completed','deleted_short','needs_review','failed'),true)){
            return array('state'=>'skipped','reason'=>'processing_terminal');
        }
        if(!$processing){
            $now=$this->nowSql();
            $lessonId=(int)($artifact->lesson_id??0);
            $this->repository->insertRecordingProcessing(array(
                'uid'=>Identifier::uid(),
                'artifact_id'=>(int)$artifact->id,
                'classroom_id'=>(int)$artifact->classroom_id,
                'lesson_id'=>$lessonId>0?$lessonId:null,
                'state'=>'pending',
                'created_at'=>$now,
                'updated_at'=>$now,
            ));
            $processing=$this->repository->recordingProcessing((int)$artifact->id);
            if(!$processing)throw new \RuntimeException('meet_processing_create_failed');
        }
        $attempt=(int)($processing->attempt_count??0)+1;
        $processing=$this->touch($processing,array(
            'state'=>'processing',
            'attempt_count'=>$attempt,
            'next_attempt_at'=>null,
            'failure_reason_code'=>null,
            'failure_detail'=>null,
        ));

        $fileId=(string)$artifact->drive_file_id;
        $organizer=trim((string)($artifact->organizer_email??''));
        if($organizer==='')$organizer=GoogleWorkspaceClassroomRule::organizerEmail();

        // Re-verify visibility against Google on every run before rename, upload or deletion.
        $driveResponse=$this->api->driveFile($fileId);
        if(!$this->ok($driveResponse))return $this->retry($artifact,$processing,'drive_metadata_failed',(string)($driveResponse['error_class']??'drive_metadata_failed'),'recording_retention_failed');
        $drive=is_array($driveResponse['body']??null)?$driveResponse['body']:array();
        $mime=strtolower(trim((string)($drive['mimeType']??'')));
        $size=(int)($drive['size']??0);
        if($mime!=='video/mp4'||$size<1)return $this->review($artifact,$processing,'recording_not_playable','drive_metadata_invalid');
        $permissionResponse=$this->api->driveFilePermissions($fileId);
        if(!$this->ok($permissionResponse))return $this->retry($artifact,$processing,'drive_permissions_failed',(string)($permissionResponse['error_class']??'drive_permissions_failed'),'recording_retention_failed');
        $permissions=$permissionResponse['body']['permissions']??array();
        if(!is_array($permissions))$permissions=array();
        $privacy=MeetRecordingPrivacyRule::classify($permissions,$organizer);
        if(($privacy['state']??'')!==MeetRecordingPrivacyRule::VERIFIED_PRIVATE){
            $alert=MeetRecordingPrivacyRule::alertCode((string)$privacy['state'])??'recording_privacy_unverified';
            $this->alert($artifact,$alert,'recording_privacy_recheck_failed',(string)($privacy['reason']??''));
            $this->repository->updateRecording((int)$artifact->id,array(
                'privacy_state'=>(string)$privacy['state'],
                'privacy_checked_at'=>$this->nowSql(),
                'privacy_error_code'=>(string)($privacy['reason']??'privacy_not_verified'),
                'privacy_error_detail'=>null,
                'publicly_shared'=>in_array((string)$privacy['state'],array(MeetRecordingPrivacyRule::PUBLIC_SHARED,MeetRecordingPrivacyRule::DOMAIN_SHARED,MeetRecordingPrivacyRule::SHARED_WITH_OTHERS),true)?1:0,
                'playback_verified_at'=>null,
                'updated_at'=>$this->nowSql(),
            ),array());
            return $this->review($artifact,$processing,'privacy_not_verified',(string)($privacy['reason']??''),'recording_retention_privacy');
        }
        $processing=$this->touch($processing,array('privacy_verified_at'=>$this->nowSql()));

        $lessonId=(int)($artifact->lesson_id??0);
        $legalHold=false;
        if($lessonId>0&&function_exists('get_option'))$legalHold=(bool)get_option(RecordingFeatureFlags::LEGAL_HOLD_OPTION_PREFIX.$lessonId,false);
        $consentEligible=false;
        $consentReason='recording_consent_unverified';
        $consentDigest=trim((string)($artifact->consent_snapshot_digest??''));
        $researchAllowed=false;
        if($lessonId>0){
            $eligibility=$this->decisions->lessonRecordingEligibility($lessonId);
            $consentEligible=!empty($eligibility['eligible']);
            $consentReason=trim((string)($eligibility['reason']??''));
            $researchAllowed=!empty($eligibility['research_allowed']);
        }elseif((int)($artifact->student_id??0)>0&&method_exists($this->decisions,'researchUseAllowed')){
            // Introductory/booked recordings have no canonical Lesson to prove affirmative consent.
            $researchAllowed=(bool)$this->decisions->researchUseAllowed((int)$artifact->student_id);
            $consentReason='intro_recording_consent_unverified';
        }
        $processing=$this->touch($processing,array(
            'consent_eligible'=>$consentEligible?1:0,
            'consent_reason_code'=>$consentReason!==''?$consentReason:null,
            'consent_snapshot_digest'=>$consentDigest!==''?$consentDigest:null,
            'research_allowed'=>$researchAllowed?1:0,
            'legal_hold_state'=>$legalHold?'hold':'clear',
        ));
        if($legalHold){
            $this->alert($artifact,'recording_retention_legal_hold','legal_hold_active');
            return $this->review($artifact,$processing,'legal_hold_active',null,'recording_retention_legal_hold');
        }
        if(!$consentEligible){
            $this->alert($artifact,'recording_retention_consent','consent_unavailable',$consentReason);
            return $this->review($artifact,$processing,'consent_unavailable',$consentReason,'recording_retention_consent');
        }

        $durationMs=MeetRecordingRetentionRule::durationMs(
            isset($artifact->start_time)?(string)$artifact->start_time:null,
            isset($artifact->end_time)?(string)$artifact->end_time:null,
            $drive
        );
        if($durationMs===null||$durationMs<=0){
            return $this->retry($artifact,$processing,'recording_duration_unknown','duration_unavailable','recording_retention_failed');
        }
        $short=MeetRecordingRetentionRule::isShort($durationMs);
        $processing=$this->touch($processing,array('duration_ms'=>$durationMs,'short_recording'=>$short?1:0));

        if($short)return $this->processShort($artifact,$processing,$drive,$organizer,$legalHold);
        return $this->processLong($artifact,$processing,$drive,$lessonId);
    }

    /** Remove a verified-private short recording under the safe short-retention policy. */
    private function processShort(object $artifact,object $processing,array $drive,string $organizer,bool $legalHold):array{
        $decision=MeetRecordingRetentionRule::shortDeletionDecision(array(
            'state'=>(string)$artifact->state,
            'duration_ms'=>(int)$processing->duration_ms,
            'privacy_state'=>MeetRecordingPrivacyRule::VERIFIED_PRIVATE,
            'legal_hold'=>$legalHold,
            'drive_file_id'=>(string)$artifact->drive_file_id,
            'mime_type'=>(string)($drive['mimeType']??''),
            'size'=>$drive['size']??null,
            'capabilities'=>is_array($drive['capabilities']??null)?$drive['capabilities']:array(),
            'owners'=>$drive['owners']??null,
            'organizer_email'=>$organizer,
        ));
        if(empty($decision['allowed'])){
            $code=(string)($decision['reason']??'short_policy_denied');
            if($code==='recording_not_ended')return $this->retry($artifact,$processing,$code,null,'recording_retention_failed');
            return $this->review($artifact,$processing,$code,null,'recording_retention_needs_review');
        }
        $processing=$this->touch($processing,array('state'=>'short_delete_pending','deletion_state'=>'pending','deletion_reason_code'=>'short_recording_policy','naming_state'=>'skipped_short'));
        $this->event($artifact,$processing,'short_recording_delete_intent','short_delete_pending','short_recording_policy');
        $response=$this->api->deleteDriveFile((string)$artifact->drive_file_id);
        if(!$this->deleteOk($response)){
            return $this->retry($artifact,$processing,'short_recording_delete_failed',(string)($response['error_class']??'delete_failed'),'recording_retention_failed');
        }
        $now=$this->nowSql();
        $processing=$this->touch($processing,array(
            'state'=>'deleted_short',
            'deletion_state'=>'deleted',
            'deletion_reason_code'=>'short_recording_policy',
            'source_deleted_at'=>$now,
        ));
        $this->event($artifact,$processing,'short_recording_deleted','deleted_short','short_recording_policy');
        $this->repository->updateRecording((int)$artifact->id,array(
            'failure_reason_code'=>'short_recording_removed',
            'playback_verified_at'=>null,
            'updated_at'=>$now,
        ),array());
        return array('state'=>'deleted_short','reason'=>'short_recording_policy');
    }

    /** Rename, transcribe, index, archive and only then remove a substantive recording. */
    private function processLong(object $artifact,object $processing,array $drive,int $lessonId):array{
        if($lessonId<1){
            $this->alert($artifact,'recording_retention_needs_review','recording_lesson_context_missing');
            return $this->review($artifact,$processing,'recording_lesson_context_missing',null,'recording_retention_needs_review');
        }
        $context=$this->repository->recordingNamingContext($lessonId);
        if(!$context)return $this->review($artifact,$processing,'recording_naming_context_missing',null,'recording_retention_needs_review');
        $instrumentName=trim((string)($context->instrument_name_fa??''));
        if($instrumentName==='')$instrumentName=trim((string)($context->instrument_name_en??''));
        $termNumber=(int)($context->term_sequence_number??0);
        $lessonNumber=(int)($context->lesson_sequence_number??0);
        try{
            $title=MeetRecordingNamingRule::title($instrumentName,$termNumber,$lessonNumber);
            $fileName=MeetRecordingNamingRule::fileName($instrumentName,$termNumber,$lessonNumber);
        }catch(\InvalidArgumentException $error){
            $this->alert($artifact,'recording_retention_needs_review','recording_naming_context_incomplete',$error->getMessage());
            return $this->review($artifact,$processing,'recording_naming_context_incomplete',$error->getMessage(),'recording_retention_needs_review');
        }
        $folderSource=trim((string)($context->instrument_slug??''));
        if($folderSource==='')$folderSource=$instrumentName;
        $instrumentFolder=MeetRecordingNamingRule::slug($folderSource);
        $consentDigest=trim((string)($artifact->consent_snapshot_digest??''));
        $processing=$this->touch($processing,array(
            'naming_state'=>'resolved',
            'instrument_id'=>(int)($context->instrument_id??0),
            'instrument_uid'=>trim((string)($context->instrument_uid??''))?:null,
            'instrument_name'=>$instrumentName,
            'instrument_folder'=>$instrumentFolder,
            'term_number'=>$termNumber,
            'lesson_number'=>$lessonNumber,
            'lesson_uid'=>trim((string)($context->uid??''))?:null,
            'course_uid'=>trim((string)($context->course_uid??''))?:null,
            'lesson_type'=>trim((string)($context->lesson_type??''))?:null,
            'canonical_title'=>$title,
            'file_name'=>$fileName,
        ));

        // Rename in Drive (idempotent; renames again only if the current name differs).
        $currentName=trim((string)($drive['name']??''));
        if((string)$processing->rename_state!=='done'||$currentName!==$fileName){
            $rename=$this->api->renameDriveFile((string)$artifact->drive_file_id,$fileName);
            if(!$this->ok($rename))return $this->retry($artifact,$processing,'drive_rename_failed',(string)($rename['error_class']??'rename_failed'),'recording_retention_failed');
            $processing=$this->touch($processing,array('rename_state'=>'done','renamed_at'=>$this->nowSql()));
            $this->event($artifact,$processing,'recording_renamed','renamed','recording_named',$title);
            $drive['name']=$fileName;
        }

        $transcript=$this->resolveTranscript($artifact,$processing);
        if(($transcript['state']??'')==='retry')return $transcript;
        $processing=$transcript['processing'];
        $transcriptMeta=$transcript['meta'];

        // Build metadata, tags and a searchable index.
        $transcriptDocument=null;
        if(!empty($processing->transcript_json)){
            $decoded=json_decode((string)$processing->transcript_json,true);
            if(is_array($decoded))$transcriptDocument=$decoded;
        }
        $meta=MeetRecordingMetadataBuilder::build(array(
            'instrument_name'=>$instrumentName,
            'instrument_folder'=>$instrumentFolder,
            'instrument_id'=>(int)($context->instrument_id??0),
            'instrument_uid'=>trim((string)($context->instrument_uid??'')),
            'term_number'=>$termNumber,
            'lesson_number'=>$lessonNumber,
            'title'=>$title,
            'file_name'=>$fileName,
            'duration_ms'=>(int)$processing->duration_ms,
            'recording_uid'=>(string)$artifact->uid,
            'lesson_uid'=>trim((string)($context->uid??'')),
            'course_uid'=>trim((string)($context->course_uid??'')),
            'lesson_type'=>trim((string)($context->lesson_type??'')),
            'start_time'=>(string)($artifact->start_time??''),
            'end_time'=>(string)($artifact->end_time??''),
            'privacy_state'=>MeetRecordingPrivacyRule::VERIFIED_PRIVATE,
            'consent_model'=>$lessonId>0?'lesson_affirmative_consent_research_opt_in':'intro_consent_unverified',
            'consent_eligible'=>!empty($processing->consent_eligible),
            'research_allowed'=>!empty($processing->research_allowed),
            'consent_snapshot_digest'=>$consentDigest,
        ),$transcriptMeta,($this->clock)());
        $processing=$this->touch($processing,array(
            'metadata_json'=>$meta['metadata_json'],
            'metadata_sha256'=>$meta['metadata_sha256'],
            'tags_json'=>MeetRecordingMetadataBuilder::json($meta['tags']),
            'search_index'=>$meta['search_index'],
        ));
        $this->event($artifact,$processing,'metadata_generated','metadata_ready',MeetRecordingMetadataBuilder::METADATA_SCHEMA);

        // Download once, hash and verify the source before any upload or deletion.
        $tmp=tempnam(sys_get_temp_dir(),'dzn-meet-recording-');
        if($tmp===false)return $this->retry($artifact,$processing,'temp_download_unavailable',null,'recording_retention_failed');
        try{
            $download=$this->api->downloadDriveFile((string)$artifact->drive_file_id,$tmp);
            if(!$this->ok($download))return $this->retry($artifact,$processing,'drive_download_failed',(string)($download['error_class']??'download_failed'),'recording_retention_failed');
            clearstatcache(true,$tmp);
            $sourceBytes=(int)@filesize($tmp);
            $sourceSha=@hash_file('sha256',$tmp);
            if($sourceBytes<1||!is_string($sourceSha)||!preg_match('/^[a-f0-9]{64}$/D',$sourceSha)){
                return $this->retry($artifact,$processing,'download_integrity_failed','source_hash_unavailable','recording_retention_failed');
            }
            $expectedBytes=(int)($drive['size']??0);
            if($expectedBytes>0&&$sourceBytes!==$expectedBytes){
                return $this->review($artifact,$processing,'source_integrity_mismatch','drive_size_mismatch','recording_retention_integrity');
            }
            $driveSha=strtolower(trim((string)($drive['sha256Checksum']??'')));
            if(preg_match('/^[a-f0-9]{64}$/D',$driveSha)&&!hash_equals($driveSha,$sourceSha)){
                return $this->review($artifact,$processing,'source_integrity_mismatch','drive_sha256_mismatch','recording_retention_integrity');
            }
            $processing=$this->touch($processing,array('source_bytes'=>$sourceBytes,'source_sha256'=>$sourceSha));
            $this->event($artifact,$processing,'source_verified','source_verified','source_sha256_verified',null,array('source_bytes'=>$sourceBytes,'source_sha256'=>$sourceSha));

            $availability=$this->archive->availability();
            if(empty($availability['available'])){
                return $this->retry($artifact,$processing,'mbox_archive_unavailable',(string)($availability['reason']??'unavailable'),'recording_archive_failed');
            }
            $videoKey=$this->archive->objectKey($instrumentFolder,$termNumber,$lessonNumber,(string)$artifact->uid,$fileName);
            $metadataKey=$this->archive->sidecarKey($videoKey,'metadata');
            $transcriptKey=null;
            $sidecars=array(
                'metadata'=>$meta['metadata_json'],
                'index'=>MeetRecordingMetadataBuilder::json(array('schema_version'=>'meet_recording_index_v1','search_index'=>$meta['search_index'],'tags'=>$meta['tags'])),
            );
            if(is_array($transcriptDocument)&&!empty($transcriptDocument['json'])){
                $transcriptKey=$this->archive->sidecarKey($videoKey,'transcript');
                $sidecars['transcript']=(string)$transcriptDocument['json'];
            }
            $stored=$this->archive->store($videoKey,$tmp,$sourceSha,$sourceBytes,$sidecars,array(
                'recording_uid'=>(string)$artifact->uid,
                'lesson_uid'=>trim((string)($context->uid??'')),
                'instrument_folder'=>$instrumentFolder,
                'term_number'=>$termNumber,
                'lesson_number'=>$lessonNumber,
                'source_drive_file_digest'=>hash('sha256',(string)$artifact->drive_file_id),
            ));
            if(empty($stored['verified'])
                ||(string)($stored['sha256']??'')!==$sourceSha
                ||(int)($stored['bytes']??0)!==$sourceBytes
                ||!$this->archive->verifyObject($videoKey,$sourceBytes,$sourceSha)){
                return $this->retry($artifact,$processing,'archive_verification_failed','destination_verification_failed','recording_archive_failed');
            }
            $processing=$this->touch($processing,array(
                'state'=>'archive_verified',
                'archive_object_key'=>$videoKey,
                'archive_manifest_key'=>$this->archive->sidecarKey($videoKey,'manifest'),
                'archive_node_identity'=>$stored['node_identity']??($availability['node_identity']??null),
                'metadata_object_key'=>$metadataKey,
                'transcript_object_key'=>$transcriptKey,
                'destination_bytes'=>(int)$stored['bytes'],
                'destination_sha256'=>(string)$stored['sha256'],
                'upload_verified_at'=>$this->nowSql(),
                'deletion_state'=>'pending',
                'failure_reason_code'=>null,
                'failure_detail'=>null,
            ));
            $confirmation=$this->repository->recordingArchiveConfirmation((int)$processing->id);
            if(!$confirmation){
                $this->repository->insertRecordingArchiveConfirmation(array(
                    'uid'=>Identifier::uid(),
                    'processing_id'=>(int)$processing->id,
                    'artifact_id'=>(int)$artifact->id,
                    'classroom_id'=>(int)$artifact->classroom_id,
                    'object_key'=>$videoKey,
                    'manifest_key'=>$this->archive->sidecarKey($videoKey,'manifest'),
                    'manifest_sha256'=>(string)($stored['manifest_sha256']??''),
                    'source_bytes'=>$sourceBytes,
                    'source_sha256'=>$sourceSha,
                    'destination_bytes'=>(int)$stored['bytes'],
                    'destination_sha256'=>(string)$stored['sha256'],
                    'archive_node_identity'=>(string)($processing->archive_node_identity??'unknown'),
                    'verified_at'=>$processing->upload_verified_at,
                    'created_at'=>$this->nowSql(),
                ));
                $confirmation=$this->repository->recordingArchiveConfirmation((int)$processing->id);
            }
            $this->event($artifact,$processing,'archive_verified','archive_verified','mbox_integrity_verified',null,array(
                'source_bytes'=>$sourceBytes,
                'source_sha256'=>$sourceSha,
                'destination_bytes'=>(int)$stored['bytes'],
                'destination_sha256'=>(string)$stored['sha256'],
            ));
            if(!$confirmation)return $this->retry($artifact,$processing,'archive_confirmation_missing',null,'recording_archive_failed');

            return $this->deleteArchivedOriginal($artifact,$processing,$confirmation,$videoKey,$legalHoldFromProcessing=((string)($processing->legal_hold_state??'clear')==='hold'));
        }finally{
            if(is_string($tmp)&&is_file($tmp))@unlink($tmp);
        }
    }

    /**
     * Resolve the official Meet transcript (retrieve entries or defer within the grace period).
     *
     * @return array{state:string,processing:object,meta:array}|array{state:string,reason?:string}
     */
    private function resolveTranscript(object $artifact,object $processing):array{
        $existingState=(string)($processing->transcript_state??'pending');
        if($existingState==='retrieved'&&!empty($processing->transcript_json)){
            $decoded=json_decode((string)$processing->transcript_json,true);
            if(is_array($decoded)){
                $decoded['state']='retrieved';
                $decoded['name']=(string)($decoded['name']??$decoded['transcript_name']??$processing->transcript_name??'');
                return array('state'=>'ready','processing'=>$processing,'meta'=>$decoded);
            }
        }
        if($existingState==='unavailable'){
            return array('state'=>'ready','processing'=>$processing,'meta'=>array('state'=>'unavailable'));
        }
        $record=trim((string)($artifact->conference_record_name??''));
        if($record===''){
            return array('state'=>'ready','processing'=>$this->markTranscriptUnavailable($artifact,$processing,'conference_record_missing'),'meta'=>array('state'=>'unavailable'));
        }
        $list=$this->api->listTranscripts($record);
        if(!$this->ok($list)){
            if((int)($list['status']??0)!==404){
                $processing=$this->touch($processing,array('state'=>'retry','transcript_state'=>'pending','failure_reason_code'=>'transcripts_list_failed','failure_detail'=>$this->shortDetail((string)($list['error_class']??'')),'next_attempt_at'=>$this->nextAttempt($processing)));
                $this->event($artifact,$processing,'transcript_retry','retry','transcripts_list_failed');
                return array('state'=>'retry','reason'=>'transcripts_list_failed');
            }
            return array('state'=>'ready','processing'=>$this->markTranscriptUnavailable($artifact,$processing,'transcripts_not_available'),'meta'=>array('state'=>'unavailable'));
        }
        $transcripts=$list['body']['transcripts']??array();
        if(!is_array($transcripts))$transcripts=array();
        $chosen=null;
        foreach($transcripts as $candidate){
            if(!is_array($candidate))continue;
            $name=trim((string)($candidate['name']??''));
            if($name==='')continue;
            $state=strtoupper(trim((string)($candidate['state']??'')));
            if($state==='FILE_GENERATED'){$chosen=$candidate;break;}
            if($chosen===null)$chosen=$candidate;
        }
        if($chosen===null){
            $ended=$this->artifactEndTs($artifact);
            if($ended!==null&&($this->nowTs()-$ended)<MeetRecordingRetentionRule::TRANSCRIPT_GRACE_SECONDS){
                $processing=$this->touch($processing,array('state'=>'retry','transcript_state'=>'pending','failure_reason_code'=>'transcript_pending','failure_detail'=>null,'next_attempt_at'=>$this->nextAttempt($processing)));
                $this->event($artifact,$processing,'transcript_pending','retry','transcript_pending');
                return array('state'=>'retry','reason'=>'transcript_pending');
            }
            return array('state'=>'ready','processing'=>$this->markTranscriptUnavailable($artifact,$processing,'transcript_not_generated'),'meta'=>array('state'=>'unavailable'));
        }
        $transcriptName=trim((string)$chosen['name']);
        $state=strtoupper(trim((string)($chosen['state']??'')));
        if($state!=='FILE_GENERATED'){
            $ended=$this->artifactEndTs($artifact);
            if($ended!==null&&($this->nowTs()-$ended)<MeetRecordingRetentionRule::TRANSCRIPT_GRACE_SECONDS){
                $processing=$this->touch($processing,array('state'=>'retry','transcript_state'=>'pending','transcript_name'=>$transcriptName,'failure_reason_code'=>'transcript_pending','next_attempt_at'=>$this->nextAttempt($processing)));
                $this->event($artifact,$processing,'transcript_pending','retry','transcript_not_ready');
                return array('state'=>'retry','reason'=>'transcript_pending');
            }
            return array('state'=>'ready','processing'=>$this->markTranscriptUnavailable($artifact,$processing,'transcript_not_generated'),'meta'=>array('state'=>'unavailable'));
        }
        $entries=array();
        $token='';
        $pages=0;
        do{
            $page=$this->api->listTranscriptEntries($transcriptName,$token);
            if(!$this->ok($page)){
                $processing=$this->touch($processing,array('state'=>'retry','transcript_state'=>'pending','failure_reason_code'=>'transcript_entries_failed','failure_detail'=>$this->shortDetail((string)($page['error_class']??'')),'next_attempt_at'=>$this->nextAttempt($processing)));
                $this->event($artifact,$processing,'transcript_retry','retry','transcript_entries_failed');
                return array('state'=>'retry','reason'=>'transcript_entries_failed');
            }
            $batch=$page['body']['transcriptEntries']??array();
            if(is_array($batch))$entries=array_merge($entries,$batch);
            $token=trim((string)($page['body']['nextPageToken']??''));
            $pages++;
        }while($token!==''&&$pages<50);
        $document=MeetRecordingMetadataBuilder::transcriptDocument($transcriptName,$entries,'FILE_GENERATED');
        $languages=is_array($document['languages']??null)?$document['languages']:array();
        $languageString=implode(',',array_slice(array_map('strval',$languages),0,16));
        if(strlen($languageString)>255)$languageString=substr($languageString,0,255);
        $processing=$this->touch($processing,array(
            'transcript_state'=>'retrieved',
            'transcript_name'=>$transcriptName,
            'transcript_json'=>(string)$document['json'],
            'transcript_sha256'=>(string)$document['sha256'],
            'transcript_languages'=>$languageString!==''?$languageString:null,
        ));
        $this->event($artifact,$processing,'transcript_retrieved','transcript_retrieved','meet_transcript_entries_retrieved');
        $meta=$document;
        $meta['state']='retrieved';
        $meta['name']=$transcriptName;
        return array('state'=>'ready','processing'=>$processing,'meta'=>$meta);
    }

    private function markTranscriptUnavailable(object $artifact,object $processing,string $reason):object{
        $processing=$this->touch($processing,array('transcript_state'=>'unavailable','failure_reason_code'=>null,'failure_detail'=>null));
        $this->event($artifact,$processing,'transcript_unavailable','transcript_unavailable',$reason);
        $this->alert($artifact,'recording_transcript_unavailable',$reason);
        return $processing;
    }

    private function deleteArchivedOriginal(object $artifact,object $processing,object $confirmation,string $videoKey,bool $legalHold):array{
        $processing=$this->touch($processing,array('state'=>'original_delete_pending','deletion_state'=>'pending','deletion_reason_code'=>'verified_archive'));
        $destinationVerified=$this->archive->verifyObject(
            (string)$confirmation->object_key,
            (int)$confirmation->destination_bytes,
            (string)$confirmation->destination_sha256
        );
        $fresh=$this->repository->recordingArtifact((int)$artifact->id);
        $decision=MeetRecordingRetentionRule::archivedDeletionDecision(array(
            'privacy_state'=>(string)($fresh->privacy_state??''),
            'legal_hold'=>$legalHold,
            'drive_file_id'=>(string)$artifact->drive_file_id,
            'source_sha256'=>(string)($processing->source_sha256??''),
            'source_bytes'=>(int)($processing->source_bytes??0),
            'confirmation'=>array(
                'object_key'=>(string)$confirmation->object_key,
                'source_sha256'=>(string)$confirmation->source_sha256,
                'destination_sha256'=>(string)$confirmation->destination_sha256,
                'source_bytes'=>(int)$confirmation->source_bytes,
                'destination_bytes'=>(int)$confirmation->destination_bytes,
                'verified_at'=>(string)$confirmation->verified_at,
            ),
            'destination_verified'=>$destinationVerified,
        ));
        if(empty($decision['allowed'])){
            $code=(string)($decision['reason']??'archive_integrity_mismatch');
            if(in_array($code,array('privacy_not_verified','legal_hold_active'),true)){
                return $this->review($artifact,$processing,$code,null,'recording_retention_needs_review');
            }
            return $this->retry($artifact,$processing,$code,'deletion_gate_denied','recording_archive_failed');
        }
        $this->event($artifact,$processing,'original_delete_intent','original_delete_pending','archive_integrity_verified');
        $response=$this->api->deleteDriveFile((string)$artifact->drive_file_id);
        if(!$this->deleteOk($response)){
            return $this->retry($artifact,$processing,'original_delete_failed',(string)($response['error_class']??'delete_failed'),'recording_retention_failed');
        }
        $now=$this->nowSql();
        $processing=$this->touch($processing,array(
            'state'=>'completed',
            'deletion_state'=>'deleted',
            'deletion_reason_code'=>'verified_archive',
            'source_deleted_at'=>$now,
        ));
        $this->event($artifact,$processing,'original_deleted','completed','verified_archive_integrity_confirmed');
        return array('state'=>'completed','reason'=>'verified_archive');
    }

    private function retry(object $artifact,object $processing,string $code,?string $detail,?string $alertCode=null):array{
        $attempt=(int)($processing->attempt_count??1);
        if(!MeetRecordingRetentionRule::retryable($attempt)){
            return $this->failTerminal($artifact,$processing,$code,$detail,$alertCode??'recording_retention_failed');
        }
        $next=gmdate('Y-m-d H:i:s',MeetRecordingRetentionRule::nextAttemptAt($attempt,$this->nowTs()));
        $processing=$this->touch($processing,array(
            'state'=>'retry',
            'failure_reason_code'=>$code,
            'failure_detail'=>$detail!==null?$this->shortDetail($detail):null,
            'next_attempt_at'=>$next,
        ));
        $this->event($artifact,$processing,'processing_retry','retry',$code,$detail);
        if($alertCode!==null)$this->alert($artifact,$alertCode,$code,$detail);
        return array('state'=>'retry','reason'=>$code);
    }

    private function review(object $artifact,object $processing,string $code,?string $detail=null,string $alertCode='recording_retention_needs_review'):array{
        $processing=$this->touch($processing,array(
            'state'=>'needs_review',
            'failure_reason_code'=>$code,
            'failure_detail'=>$detail!==null?$this->shortDetail($detail):null,
            'next_attempt_at'=>null,
        ));
        $this->event($artifact,$processing,'processing_needs_review','needs_review',$code,$detail);
        $this->alert($artifact,$alertCode,$code,$detail);
        return array('state'=>'needs_review','reason'=>$code);
    }

    private function failTerminal(object $artifact,object $processing,string $code,?string $detail,string $alertCode):array{
        $processing=$this->touch($processing,array(
            'state'=>'failed',
            'failure_reason_code'=>$code,
            'failure_detail'=>$detail!==null?$this->shortDetail($detail):null,
            'next_attempt_at'=>null,
        ));
        $this->event($artifact,$processing,'processing_failed','failed',$code,$detail);
        $this->alert($artifact,$alertCode,$code,$detail);
        return array('state'=>'failed','reason'=>$code);
    }

    private function touch(object $processing,array $data):object{
        $data['updated_at']=$this->nowSql();
        $this->repository->updateRecordingProcessing((int)$processing->id,$data);
        foreach($data as $key=>$value)$processing->{$key}=$value;
        return $processing;
    }

    private function event(object $artifact,?object $processing,string $code,string $state,?string $detail=null,?string $detailText=null,array $extra=array()):void{
        $now=$this->nowSql();
        $data=array_merge(array(
            'uid'=>Identifier::uid(),
            'artifact_id'=>(int)$artifact->id,
            'processing_id'=>$processing?(int)$processing->id:null,
            'event_code'=>$code,
            'state'=>$state,
            'detail_code'=>$detail!==null&&$detail!==''?$this->shortDetail($detail,64):null,
            'detail_text'=>$detailText!==null&&$detailText!==''?$this->shortDetail($detailText):null,
            'occurred_at'=>$now,
            'created_at'=>$now,
        ),$extra);
        $this->repository->insertRecordingProcessingEvent($data);
    }

    private function alert(object $artifact,string $code,string $detail,?string $detailText=null):void{
        try{(new MeetAlertService($this->repository))->raise((int)$artifact->classroom_id,$code,$detail,$detailText);}catch(\Throwable $error){}
    }

    private function nextAttempt(object $processing):string{
        $attempt=max(1,(int)($processing->attempt_count??1));
        return gmdate('Y-m-d H:i:s',MeetRecordingRetentionRule::nextAttemptAt($attempt,$this->nowTs()));
    }

    private function artifactEndTs(object $artifact):?int{
        $end=trim((string)($artifact->end_time??''));
        if($end==='')return null;
        $ts=strtotime($end.' UTC');
        return $ts===false?null:$ts;
    }

    private function nowTs():int{
        return (int)($this->clock)();
    }

    private function nowSql():string{
        return gmdate('Y-m-d H:i:s',$this->nowTs());
    }

    private function shortDetail(string $value,int $limit=255):string{
        $value=trim(preg_replace('/[\x00-\x1F\x7F]+/u',' ',$value)??'');
        if(function_exists('mb_substr'))return mb_substr($value,0,$limit,'UTF-8');
        return substr($value,0,$limit);
    }

    private function ok(array $response):bool{
        $status=(int)($response['status']??0);
        return $status>=200&&$status<300;
    }

    private function deleteOk(array $response):bool{
        $status=(int)($response['status']??0);
        return ($status>=200&&$status<300)||$status===404;
    }
}
