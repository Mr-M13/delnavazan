<?php
/**
 * Disposable production-path proof for ORP-CLS-001 standard-lesson Meet settlement handoff.
 *
 * Synthetic local data only. No provider, mail or external network is contacted: the Meet HTTP
 * client uses an injected transport and the Phase-J fixture supplies canonical Enrolments.
 *
 *   DZN_MEET_ATTENDANCE_SETTLEMENT_RUNTIME=authority wp eval-file .../meet-attendance-settlement-runtime.php
 */
if(getenv('DZN_MEET_ATTENDANCE_SETTLEMENT_RUNTIME')!=='authority'||!defined('WP_CLI')||!WP_CLI||!in_array(wp_get_environment_type(),array('local','development'),true)){fwrite(STDERR,"Meet attendance settlement runtime refused.\n");exit(1);}
use Delnavazan\Platform\Core\Application\{AttendanceEscalationWorker,CanonicalAttendanceIdempotency,CanonicalAttendanceIdentityService,CanonicalAttendanceIntakeService,CanonicalAttendanceReadService,CanonicalAttendanceRule,CanonicalAttendanceSettlementService,CanonicalAttendanceSettlementSystemActor,CanonicalEnrolmentLifecycleService,CanonicalLessonAuthorityService,CanonicalLessonDeliveryService,CanonicalLessonScheduleService,CanonicalTermAuthorityService,IntegrationSecretService,ProviderEvidenceSystemActor,TeacherAcceptingStateService,TeacherAssignmentService,TeacherAvailabilityService,TeacherService,TeachingEligibilityService};
use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalAttendanceRepository,CanonicalLessonAuthorityRepository};
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Integrations\GoogleWorkspace\{GoogleWorkspaceApiClient,GoogleWorkspaceClassroomRule,GoogleWorkspaceRepository,MeetAlertService,MeetAttendanceClaimService,MeetAttendanceService};
use Delnavazan\Platform\Integrations\LessonCompletionAutomationWorker;

global $wpdb;$p=$wpdb->prefix.'dzn_';
function dzn_mas_assert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException('Meet attendance settlement runtime failed: '.$message);}
function dzn_mas_key(string $label):string{return 'dzn-meet-settlement-'.$label.'-'.wp_generate_uuid4();}
function dzn_mas_evidence(string $reference):array{return array('evidence_channel'=>'staff_record','evidence_reference'=>$reference,'evidence_at'=>gmdate('Y-m-d H:i:s'));}
function dzn_mas_rejected(callable $call,string $expected,string $message):void{$caught=null;try{$call();}catch(Throwable$e){$caught=$e;}dzn_mas_assert($caught!==null,$message.' was accepted');dzn_mas_assert($caught->getMessage()===$expected,$message.' rejected with an unexpected error: '.$caught->getMessage());}

$fixture=get_option('dzn_phase_2a2j_fixture');
dzn_mas_assert(is_array($fixture)&&count($fixture['sources']??array())>=12,'Phase-J production fixture required');
add_filter('pre_wp_mail',static fn()=>true);
wp_set_current_user(1);
foreach(array('canonical_attendance_conflicts','canonical_attendance_case_anomalies','canonical_attendance_decisions','canonical_attendance_commands','canonical_attendance_evidence','canonical_attendance_cases','canonical_attendance_participant_mappings','canonical_attendance_cutover_policies')as$table)dzn_mas_assert($wpdb->query("DELETE FROM {$p}{$table}")!==false,'Failed to reset Phase-P storage: '.$table);

$lessons=new CanonicalLessonAuthorityService();$enrolments=new CanonicalEnrolmentLifecycleService();$terms=new CanonicalTermAuthorityService();
$assignments=new TeacherAssignmentService();$schedules=new CanonicalLessonScheduleService();$availability=new TeacherAvailabilityService();
$accepting=new TeacherAcceptingStateService();$intake=new CanonicalAttendanceIntakeService();$identity=new CanonicalAttendanceIdentityService();
$delivery=new CanonicalLessonDeliveryService();$attendance=new CanonicalAttendanceRepository();$read=new CanonicalAttendanceReadService();
$runSuffix=substr(str_replace('-','',wp_generate_uuid4()),0,10);

// The provider actor must stay ingest-only; the explicit settlement actor is provisioned separately.
$providerActorId=ProviderEvidenceSystemActor::provision();
$settlementActorId=CanonicalAttendanceSettlementSystemActor::provision();
dzn_mas_assert($providerActorId>0&&ProviderEvidenceSystemActor::isConfigured(),'provider evidence actor must be provisioned');
dzn_mas_assert($settlementActorId>0&&CanonicalAttendanceSettlementSystemActor::isConfigured(),'settlement actor must be provisioned');
dzn_mas_assert(!user_can($providerActorId,'dzn_manage_canonical_lesson_delivery')&&!user_can($providerActorId,'dzn_manage_canonical_lessons'),'the provider actor must not hold settlement capabilities');
$settlementUser=get_user_by('id',$settlementActorId);
dzn_mas_assert($settlementUser instanceof WP_User&&in_array(CanonicalAttendanceSettlementSystemActor::ROLE,(array)$settlementUser->roles,true),'the settlement actor must hold the dedicated role');
dzn_mas_assert(get_user_meta($settlementActorId,CanonicalAttendanceSettlementSystemActor::USER_MARKER,true)==='1','the settlement actor must carry the plugin marker');
dzn_mas_assert(CanonicalAttendanceSettlementSystemActor::provision()===$settlementActorId,'settlement actor provisioning must be idempotent');
$refreshSettlementUser=static function() use($settlementActorId):void{if(function_exists('clean_user_cache'))clean_user_cache($settlementActorId);};
update_user_meta($settlementActorId,CanonicalAttendanceSettlementSystemActor::USER_MARKER,'0');$refreshSettlementUser();
dzn_mas_assert(!CanonicalAttendanceSettlementSystemActor::isConfigured(),'missing settlement actor marker must fail closed');
dzn_mas_rejected(fn()=>CanonicalAttendanceSettlementSystemActor::run(fn()=>true),'attendance_settlement_system_actor_invalid','settlement run without the marker');
dzn_mas_assert(CanonicalAttendanceSettlementSystemActor::provision()===$settlementActorId&&CanonicalAttendanceSettlementSystemActor::isConfigured(),'provisioning must repair a missing marker');
$tamperedUser=get_user_by('id',$settlementActorId);$tamperedUser->add_cap('edit_posts');$refreshSettlementUser();
dzn_mas_assert(!CanonicalAttendanceSettlementSystemActor::isConfigured(),'an extra direct settlement grant must fail closed');
dzn_mas_rejected(fn()=>CanonicalAttendanceSettlementSystemActor::run(fn()=>true),'attendance_settlement_system_actor_invalid','settlement run with an extra direct grant');
dzn_mas_assert(CanonicalAttendanceSettlementSystemActor::provision()===$settlementActorId&&CanonicalAttendanceSettlementSystemActor::isConfigured(),'provisioning must remove an extra direct grant');
$tamperedUser=get_user_by('id',$settlementActorId);$tamperedUser->add_role('subscriber');$refreshSettlementUser();
dzn_mas_assert(!CanonicalAttendanceSettlementSystemActor::isConfigured(),'an extra settlement actor role must fail closed');
dzn_mas_rejected(fn()=>CanonicalAttendanceSettlementSystemActor::run(fn()=>true),'attendance_settlement_system_actor_invalid','settlement run with an extra role');
dzn_mas_assert(CanonicalAttendanceSettlementSystemActor::provision()===$settlementActorId&&CanonicalAttendanceSettlementSystemActor::isConfigured(),'provisioning must restore the single dedicated role');
$tamperedRole=get_role(CanonicalAttendanceSettlementSystemActor::ROLE);$tamperedRole->add_cap('edit_posts');$refreshSettlementUser();
dzn_mas_assert(!CanonicalAttendanceSettlementSystemActor::isConfigured(),'a widened settlement role must fail closed');
dzn_mas_rejected(fn()=>CanonicalAttendanceSettlementSystemActor::run(fn()=>true),'attendance_settlement_system_actor_invalid','settlement run with a widened role');
dzn_mas_assert(CanonicalAttendanceSettlementSystemActor::provision()===$settlementActorId&&CanonicalAttendanceSettlementSystemActor::isConfigured()&&!get_role(CanonicalAttendanceSettlementSystemActor::ROLE)->has_cap('edit_posts'),'provisioning must repair a widened role');

$allocate=static function() use($wpdb,$p):int{
    $id=(int)$wpdb->get_var("SELECT e.id FROM {$p}enrolments e WHERE e.lifecycle_state='authorised' AND NOT EXISTS(SELECT 1 FROM {$p}terms t WHERE t.enrolment_id=e.id AND t.record_model='canonical_enrolment_term_v1') ORDER BY e.id LIMIT 1");
    if($id<1)throw new RuntimeException('no_available_source');
    return $id;
};
$chain=function() use($allocate,$enrolments,$terms,$assignments,$availability,$accepting,$wpdb,$p):array{
    $id=$allocate();
    $enrolments->activate($id,'authorised',dzn_mas_evidence('activate'),dzn_mas_key('activate'));
    $term=$terms->create($id,null,null,dzn_mas_evidence('term'),dzn_mas_key('term'));
    $terms->activate((int)$term['term_id'],'authorised',dzn_mas_evidence('term-active'),dzn_mas_key('term-active'));
    $assignment=$assignments->assignInitial($id,dzn_mas_key('assignment'));
    $course=(int)$wpdb->get_var($wpdb->prepare("SELECT course_id FROM {$p}enrolments WHERE id=%d",$id));
    $teacher=(int)(new TeacherService())->create(array('display_name'=>'Synthetic Meet Settlement Teacher','email'=>'meet-settlement-'.wp_generate_uuid4().'@dzn.invalid'));
    $now=gmdate('Y-m-d H:i:s');
    dzn_mas_assert($wpdb->insert($p.'teacher_onboarding_states',array('teacher_id'=>$teacher,'state'=>'active','readiness_state'=>'ready','profile_state'=>'complete','availability_state'=>'complete','agreement_state'=>'not_required','activated_at'=>$now,'version'=>1,'created_at'=>$now,'updated_at'=>$now,'created_by'=>1,'updated_by'=>1))!==false,'Teacher onboarding fixture failed');
    $accepting->set(array('teacher_id'=>$teacher,'state'=>'accepting','reason_code'=>'synthetic_provision'));
    $availability->setProfile(array('teacher_id'=>$teacher,'timezone'=>'UTC','status'=>'active','reason_code'=>'synthetic_provision'));
    for($weekday=1;$weekday<=7;$weekday++)$availability->setRecurringRule(array('teacher_id'=>$teacher,'timezone'=>'UTC','weekday'=>$weekday,'local_start_time'=>'00:00:00','local_end_time'=>'23:59:59','state'=>'requestable','status'=>'active','reason_code'=>'synthetic_provision'));
    (new TeachingEligibilityService())->setEligibility(array('teacher_id'=>$teacher,'course_id'=>$course,'status'=>'active','reason_code'=>'synthetic_provision'));
    $moved=$assignments->replace($id,$teacher,array('expected_assignment_id'=>(int)$assignment['assignment_id'],'route'=>'staff_attestation','evidence_channel'=>'phone','evidence_reference'=>'meet-settlement-'.$teacher,'evidence_at'=>$now),dzn_mas_key('isolate'));
    $student=(int)$wpdb->get_var($wpdb->prepare("SELECT student_id FROM {$p}enrolments WHERE id=%d",$id));
    return array('enrolment_id'=>$id,'term_id'=>(int)$term['term_id'],'assignment_id'=>(int)$moved['assignment_id'],'student_id'=>$student,'teacher_id'=>$teacher);
};
/** Schedule in the future through the authority, then move this disposable occurrence to the recent past. */
$occurrence=function(array $chain,string $label,int $pastSeconds) use($lessons,$schedules,$wpdb,$p):array{
    $lessonId=(int)$lessons->createStandard((int)$chain['term_id'],(int)$chain['assignment_id'],dzn_mas_evidence($label),dzn_mas_key($label))['lesson_id'];
    // A fixed future instant satisfies scheduling deterministically; the occurrence is then moved
    // to the recent past while preserving the interval and wall-clock invariants.
    $future='2099-01-01 00:00:00';
    $scheduled=$schedules->schedule($lessonId,(int)$chain['assignment_id'],array('schedule_timezone'=>'UTC','local_wall_date'=>substr($future,0,10),'local_wall_time'=>substr($future,11),'duration_minutes'=>5,'reason_code'=>'synthetic_schedule')+dzn_mas_evidence('schedule-'.$label),dzn_mas_key('schedule-'.$label));
    $version=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_schedule_versions WHERE id=%d",(int)$scheduled['schedule_version_id']));
    dzn_mas_assert($version!==null,'canonical schedule version required');
    $startTs=time()-$pastSeconds;
    $start=gmdate('Y-m-d H:i:s',$startTs);
    $end=gmdate('Y-m-d H:i:s',$startTs+5*60);
    $occupied=gmdate('Y-m-d H:i:s',$startTs+(5+(int)$version->buffer_minutes)*60);
    $moved=$wpdb->update($p.'canonical_lesson_schedule_versions',array(
        'starts_at_utc'=>$start,'ends_at_utc'=>$end,'occupied_ends_at_utc'=>$occupied,
        'schedule_timezone'=>'UTC','local_wall_date'=>gmdate('Y-m-d',$startTs),'local_wall_time'=>gmdate('H:i:s',$startTs),
    ),array('id'=>(int)$version->id));
    dzn_mas_assert($moved===1,'the synthetic occurrence must move to the recent past');
    return array('lesson_id'=>$lessonId,'version_id'=>(int)$version->id,'start'=>$start,'end'=>$end,'student_id'=>(int)$chain['student_id'],'teacher_id'=>(int)$chain['teacher_id'],'assignment_id'=>(int)$chain['assignment_id']);
};
$caseFor=static function(int $lessonId,int $versionId) use($wpdb,$p):?object{return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d",$lessonId,$versionId));};
$lessonState=static function(int $lessonId) use($wpdb,$p):string{return(string)$wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d",$lessonId));};
$outcomeCount=static function(int $lessonId) use($wpdb,$p):int{return(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",$lessonId));};
$outcome=static function(int $lessonId) use($wpdb,$p){return$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d AND applicable_slot=1",$lessonId));};
$lifecycleEvents=static function(int $lessonId) use($wpdb,$p):int{return(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d",$lessonId));};
$evidenceCount=static function(int $caseId) use($wpdb,$p):int{return(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE case_id=%d",$caseId));};
$decisionCount=static function(int $caseId) use($wpdb,$p):int{return(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d",$caseId));};

$cutover=$wpdb->insert($p.'canonical_attendance_cutover_policies',array(
    'uid'=>Identifier::uid(),'policy_version'=>'canonical_attendance_cutover_v1',
    'cutover_utc'=>gmdate('Y-m-d H:i:s',time()-30*86400),
    'rule_version'=>CanonicalAttendanceRule::RULE_VERSION,
    'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
    'pre_grace_seconds'=>CanonicalAttendanceRule::PRE_GRACE_SECONDS,
    'post_grace_seconds'=>CanonicalAttendanceRule::POST_GRACE_SECONDS,
    'created_at'=>gmdate('Y-m-d H:i:s'),'created_by'=>1,
));
dzn_mas_assert($cutover!==false,'a synthetic prospective policy is required for past occurrences');
dzn_mas_assert($attendance->latestPolicy()!==null,'the cutover policy must be readable');

$mapAccount=function(int $participantId,string $role,string $account,string $label) use($identity):void{
    $identity->record(array(
        'provider_code'=>'google_meet','provider_account_key'=>$account,
        'participant_role'=>$role,'participant_id'=>$participantId,'state'=>'verified',
        'provenance_reference'=>'meet-settlement-runtime-'.$label,
        'evidence_reference'=>'meet-settlement-runtime-'.$label.'-'.$participantId,
    ),dzn_mas_key('map-'.$label));
};

// ---------------------------------------------------------------------------
// 1. Standard Meet provider reconciliation reaches delivered truth and completion.
// ---------------------------------------------------------------------------
$workspace=new GoogleWorkspaceRepository();
$now=gmdate('Y-m-d H:i:s');
$connection=$workspace->activeConnection();
if(!$connection){
    $connectionId=$workspace->insertConnection(array(
        'uid'=>Identifier::uid(),'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),
        'connection_state'=>'connected','connection_version'=>1,'active_slot'=>1,
        'scope_snapshot'=>GoogleWorkspaceClassroomRule::scopeSnapshot(),
        'consent_version'=>GoogleWorkspaceClassroomRule::CONSENT_VERSION,
        'identity_digest'=>hash('sha256','meet-settlement-runtime-organizer'),
        'identity_state'=>'verified','failure_reason_code'=>null,
        'authorized_at'=>$now,'connected_at'=>$now,'last_checked_at'=>$now,
        'disconnected_at'=>null,'revoked_at'=>null,
        'created_at'=>$now,'created_by'=>1,'updated_at'=>$now,'updated_by'=>1,
    ));
    $sealed=(new IntegrationSecretService())->seal($connectionId,'google_meet',(string)wp_json_encode(array('access_token'=>'synthetic-meet-access-token')));
    $workspace->insertCredential(array(
        'uid'=>Identifier::uid(),'connection_id'=>$connectionId,'state'=>'active',
        'key_version'=>$sealed['key_version'],'cipher_version'=>$sealed['cipher_version'],
        'nonce'=>$sealed['nonce'],'ciphertext'=>$sealed['ciphertext'],
        'valid_until_utc'=>gmdate('Y-m-d H:i:s',time()+3600),
        'quarantined_at'=>null,'quarantine_reason_code'=>null,'revoked_at'=>null,
        'created_at'=>$now,'created_by'=>1,
    ));
}
$meetChain=$chain();
$meetOccurrence=$occurrence($meetChain,'meet-end-to-end',7200);
$meetTeacherAccount='users/meet-today-teacher-'.$runSuffix;
$meetStudentAccount='users/meet-today-student-'.$runSuffix;
$mapAccount((int)$meetOccurrence['teacher_id'],'teacher',$meetTeacherAccount,'meet-teacher');
$mapAccount((int)$meetOccurrence['student_id'],'student',$meetStudentAccount,'meet-student');
$meetClassroom=$workspace->insertClassroom(array(
    'uid'=>Identifier::uid(),'lesson_id'=>(int)$meetOccurrence['lesson_id'],'schedule_version_id'=>(int)$meetOccurrence['version_id'],
    'booking_confirmation_id'=>null,'classroom_kind'=>'canonical_term_lesson',
    'teacher_id'=>(int)$meetOccurrence['teacher_id'],'student_id'=>(int)$meetOccurrence['student_id'],
    'teacher_email_digest'=>hash('sha256','meet-teacher-email-'.$runSuffix),
    'student_email_digest'=>hash('sha256','meet-student-email-'.$runSuffix),
    'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),'calendar_id'=>'primary',
    'classroom_state'=>'ready','active_slot'=>1,'recording_state'=>'disabled','cohost_state'=>'ready',
    'starts_at_utc'=>(string)$meetOccurrence['start'],'ends_at_utc'=>(string)$meetOccurrence['end'],
    'schedule_timezone'=>'UTC','version'=>1,
    'created_at'=>$now,'created_by'=>1,'updated_at'=>$now,'updated_by'=>1,
));
$recordName='conferenceRecords/meet-settlement-'.$runSuffix;
$workspace->insertConferenceRecord(array(
    'uid'=>Identifier::uid(),'classroom_id'=>$meetClassroom,'conference_record_name'=>$recordName,
    'space_name'=>null,'start_time'=>(string)$meetOccurrence['start'],'end_time'=>(string)$meetOccurrence['end'],
    'recording_expected'=>0,'confirmation_version'=>null,'discovered_at'=>$now,'created_at'=>$now,
));
$teacherParticipant=$recordName.'/participants/teacher-'.$runSuffix;
$studentParticipant=$recordName.'/participants/student-'.$runSuffix;
$startTs=strtotime((string)$meetOccurrence['start'].' UTC');
$joinRfc=gmdate('Y-m-d\TH:i:s\Z',$startTs);
$leaveRfc=gmdate('Y-m-d\TH:i:s\Z',$startTs+1300);
$participantsByRecord=array($recordName=>array(
    array('name'=>$teacherParticipant,'signedinUser'=>array('user'=>$meetTeacherAccount,'displayName'=>'Synthetic Meet Teacher')),
    array('name'=>$studentParticipant,'signedinUser'=>array('user'=>$meetStudentAccount,'displayName'=>'Synthetic Meet Student')),
));
$sessionsByParticipant=array(
    $teacherParticipant=>array(array('name'=>$teacherParticipant.'/participantSessions/teacher-'.$runSuffix,'startTime'=>$joinRfc,'endTime'=>$leaveRfc)),
    $studentParticipant=>array(array('name'=>$studentParticipant.'/participantSessions/student-'.$runSuffix,'startTime'=>$joinRfc,'endTime'=>$leaveRfc)),
);
$transport=static function(string $method,string $uri,array $headers,?string $body) use($participantsByRecord,$sessionsByParticipant):array{
    $path=(string)parse_url($uri,PHP_URL_PATH);
    if(str_ends_with($path,'/participants')){
        $record=substr($path,strlen('/v2/'),-strlen('/participants'));
        if(isset($participantsByRecord[$record]))return array('status'=>200,'body'=>array('participants'=>$participantsByRecord[$record]),'raw'=>'{}');
    }
    if(str_ends_with($path,'/participantSessions')){
        $participant=substr($path,strlen('/v2/'),-strlen('/participantSessions'));
        if(isset($sessionsByParticipant[$participant]))return array('status'=>200,'body'=>array('participantSessions'=>$sessionsByParticipant[$participant]),'raw'=>'{}');
    }
    return array('status'=>404,'body'=>array(),'raw'=>'');
};
$api=new GoogleWorkspaceApiClient($workspace,null,null,$transport);
$meetService=new MeetAttendanceService($workspace,$api);
wp_set_current_user(0);
$meetResult=$meetService->reconcileClassroom($meetClassroom);
wp_set_current_user(1);
dzn_mas_assert(($meetResult['reconciled']??false)===true,'Meet reconciliation must reconcile the classroom: '.wp_json_encode($meetResult));
dzn_mas_assert((int)($meetResult['canonical_ingested']??0)===2&&(int)($meetResult['deferred']??0)===0,'both participant sessions must be ingested and settled');
$meetCase=$caseFor((int)$meetOccurrence['lesson_id'],(int)$meetOccurrence['version_id']);
dzn_mas_assert($meetCase!==null&&(string)$meetCase->state==='settled','standard Meet attendance must reach a settled case');
$meetOutcome=$outcome((int)$meetOccurrence['lesson_id']);
dzn_mas_assert($meetOutcome!==null&&(string)$meetOutcome->outcome_code==='delivered','Meet attendance must record delivered canonical truth');
dzn_mas_assert($lessonState((int)$meetOccurrence['lesson_id'])==='completed','Meet attendance must complete the Lesson');
dzn_mas_assert($evidenceCount((int)$meetCase->id)===2&&$outcomeCount((int)$meetOccurrence['lesson_id'])===1&&$lifecycleEvents((int)$meetOccurrence['lesson_id'])===2,'Meet settlement must create one evidence set, one outcome and one completed lifecycle event');
$sessionStates=$wpdb->get_col($wpdb->prepare("SELECT mapping_state FROM {$p}meet_participant_sessions WHERE classroom_id=%d ORDER BY id",$meetClassroom));
dzn_mas_assert($sessionStates===array('verified_ingested','verified_ingested'),'settled participant sessions must be recorded as verified_ingested');
$alertsOpen=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code IN ('attendance_settlement_actor_unconfigured','attendance_settlement_failed','attendance_intake_failed')",$meetClassroom));
dzn_mas_assert($alertsOpen===0,'successful Meet settlement must leave no open attendance alert');
$repeat=$meetService->reconcileClassroom($meetClassroom);
dzn_mas_assert(($repeat['reconciled']??false)===true&&$evidenceCount((int)$meetCase->id)===2&&$outcomeCount((int)$meetOccurrence['lesson_id'])===1&&$lifecycleEvents((int)$meetOccurrence['lesson_id'])===2,'a repeated Meet reconciliation must be idempotent');

// ---------------------------------------------------------------------------
// 2. Provider-only ingestion/replay stays pending; visibility/escalation/presumption
//    behave honestly; an authorized administrator converges without duplicates.
// ---------------------------------------------------------------------------
$providerIngest=function(array $o,string $role,string $account,string $label,string $commandKey) use($intake,$runSuffix):array{
    $join=$o['start'];
    $leave=gmdate('Y-m-d H:i:s',strtotime($join.' UTC')+1300);
    return ProviderEvidenceSystemActor::run(function() use($intake,$o,$role,$account,$label,$commandKey,$runSuffix,$join,$leave):array{
        return $intake->ingestProviderEvidence((int)$o['lesson_id'],(int)$o['version_id'],array(
            'provider_code'=>'google_meet','participant_role'=>$role,
            'provider_account_key'=>$account,
            'provider_session_key'=>'participantSessions/'.$label.'-'.$runSuffix,
            'provider_event_key'=>'meet-provider-event-'.$label.'-'.$runSuffix,
            'provider_payload_key'=>'meet-provider-payload-'.$label.'-'.$runSuffix,
            'observed_at'=>$leave,'join_at_utc'=>$join,'leave_at_utc'=>$leave,
            'provenance_reference'=>'meet-provider-runtime-'.$label,
            'evidence_reference'=>'meet-provider-runtime-'.$label.'-'.$runSuffix,
        ),$commandKey);
    });
};
$pendingChain=$chain();
$pendingOccurrence=$occurrence($pendingChain,'meet-provider-pending',3*86400);
$pendingTeacherAccount='users/meet-pending-teacher-'.$runSuffix;
$pendingStudentAccount='users/meet-pending-student-'.$runSuffix;
$mapAccount((int)$pendingOccurrence['teacher_id'],'teacher',$pendingTeacherAccount,'pending-teacher');
$mapAccount((int)$pendingOccurrence['student_id'],'student',$pendingStudentAccount,'pending-student');
$providerIngest($pendingOccurrence,'teacher',$pendingTeacherAccount,'pending-teacher',dzn_mas_key('pending-teacher'));
$pendingCommand=dzn_mas_key('pending-student');
$pendingResult=$providerIngest($pendingOccurrence,'student',$pendingStudentAccount,'pending-student',$pendingCommand);
dzn_mas_assert(($pendingResult['settlement_pending']??false)===true&&($pendingResult['settlement']??null)===null,'provider-actor ingestion must leave settlement pending for the authorized handoff');
$pendingCase=$caseFor((int)$pendingOccurrence['lesson_id'],(int)$pendingOccurrence['version_id']);
dzn_mas_assert($pendingCase!==null&&(string)$pendingCase->state==='settlement_pending','provider-actor ingestion must commit a durable settlement_pending case');
$pendingEvidence=$evidenceCount((int)$pendingCase->id);
$pendingDecisions=$decisionCount((int)$pendingCase->id);
dzn_mas_assert($pendingEvidence===2&&$outcomeCount((int)$pendingOccurrence['lesson_id'])===0&&$lessonState((int)$pendingOccurrence['lesson_id'])==='authorised','pending settlement must not create canonical truth');
$replay=$providerIngest($pendingOccurrence,'student',$pendingStudentAccount,'pending-student',$pendingCommand);
dzn_mas_assert(($replay['settlement_pending']??false)===true&&($replay['state']??'')==='settlement_pending','same-actor provider replay must remain pending');
dzn_mas_assert($evidenceCount((int)$pendingCase->id)===$pendingEvidence&&$decisionCount((int)$pendingCase->id)===$pendingDecisions&&$outcomeCount((int)$pendingOccurrence['lesson_id'])===0,'same-actor replay must not duplicate evidence, decisions or outcomes');
$queue=$attendance->reviewQueue(100);
$visible=false;foreach($queue as$row)if((int)$row->id===(int)$pendingCase->id&&(string)$row->state==='settlement_pending')$visible=true;
dzn_mas_assert($visible,'a settlement_pending case must remain visible in the administrator review queue');
$review=$read->forOccurrence((int)$pendingOccurrence['lesson_id'],(int)$pendingOccurrence['version_id']);
dzn_mas_assert(($review['case']['state']??'')==='settlement_pending','the protected review read must expose the pending state');
(new AttendanceEscalationWorker())->run();
$escalations=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}platform_audit_events WHERE aggregate_type='canonical_attendance_case' AND aggregate_id=%d AND event_type LIKE 'attendance.escalation.%%'",(int)$pendingCase->id));
dzn_mas_assert($escalations===0,'a settlement_pending case must be excluded from scheduled escalation');
$presumption=LessonCompletionAutomationWorker::runLesson((int)$pendingOccurrence['lesson_id']);
dzn_mas_assert(($presumption['state']??'')==='skipped'&&($presumption['reason']??'')==='attendance_issue_unresolved','a settlement_pending case must block interim presumed completion');
dzn_mas_assert($lessonState((int)$pendingOccurrence['lesson_id'])==='authorised'&&$outcomeCount((int)$pendingOccurrence['lesson_id'])===0,'blocked presumption must not complete or settle');
dzn_mas_rejected(fn()=>ProviderEvidenceSystemActor::run(fn()=> $intake->settlePending((int)$pendingCase->id)),'Unauthorized','the provider actor settling a pending case directly');
dzn_mas_rejected(fn()=>ProviderEvidenceSystemActor::run(fn()=> $intake->reconcilePendingSettlements()),'Unauthorized','the provider actor running settlement recovery');
dzn_mas_rejected(fn()=>ProviderEvidenceSystemActor::run(fn()=> (new CanonicalAttendanceSettlementService())->settleDelivered((int)$pendingCase->id,false)),'Unauthorized','the provider actor performing direct settlement');
dzn_mas_assert($outcomeCount((int)$pendingOccurrence['lesson_id'])===0&&$lessonState((int)$pendingOccurrence['lesson_id'])==='authorised'&&(string)$caseFor((int)$pendingOccurrence['lesson_id'],(int)$pendingOccurrence['version_id'])->state==='settlement_pending','unauthorized settlement attempts must not mutate canonical truth');
wp_set_current_user(1);
$freshPending=$caseFor((int)$pendingOccurrence['lesson_id'],(int)$pendingOccurrence['version_id']);
$adminRecovery=$intake->reassess((int)$freshPending->id,array('expected_case_version'=>(int)$freshPending->case_version),dzn_mas_key('admin-reassess'));
dzn_mas_assert(!empty($adminRecovery['settlement'])&&(string)$caseFor((int)$pendingOccurrence['lesson_id'],(int)$pendingOccurrence['version_id'])->state==='settled','an administrator holding the required authorities must converge the pending case');
dzn_mas_assert($outcomeCount((int)$pendingOccurrence['lesson_id'])===1&&$lessonState((int)$pendingOccurrence['lesson_id'])==='completed','authorized recovery must record one delivered outcome and complete the Lesson');
dzn_mas_assert($evidenceCount((int)$pendingCase->id)===$pendingEvidence,'authorized recovery must not duplicate evidence');
$again=$intake->settlePending((int)$pendingCase->id);
dzn_mas_assert(!empty($again['already_settled'])&&$outcomeCount((int)$pendingOccurrence['lesson_id'])===1,'repeated settlement handoff on a settled case must be an idempotent no-op');

// ---------------------------------------------------------------------------
// 3. The provisioned settlement actor's reconciler converges another stale pending case.
// ---------------------------------------------------------------------------
$recoveryChain=$chain();
$recoveryOccurrence=$occurrence($recoveryChain,'meet-reconciler-pending',7200);
$recoveryTeacherAccount='users/meet-recovery-teacher-'.$runSuffix;
$recoveryStudentAccount='users/meet-recovery-student-'.$runSuffix;
$mapAccount((int)$recoveryOccurrence['teacher_id'],'teacher',$recoveryTeacherAccount,'recovery-teacher');
$mapAccount((int)$recoveryOccurrence['student_id'],'student',$recoveryStudentAccount,'recovery-student');
$providerIngest($recoveryOccurrence,'teacher',$recoveryTeacherAccount,'recovery-teacher',dzn_mas_key('recovery-teacher'));
$recoveryResult=$providerIngest($recoveryOccurrence,'student',$recoveryStudentAccount,'recovery-student',dzn_mas_key('recovery-student'));
dzn_mas_assert(($recoveryResult['settlement_pending']??false)===true,'reconciler fixture must begin settlement_pending');
$recoveryCase=$caseFor((int)$recoveryOccurrence['lesson_id'],(int)$recoveryOccurrence['version_id']);
dzn_mas_assert($recoveryCase!==null&&(string)$recoveryCase->state==='settlement_pending','reconciler fixture requires a pending case');
$recoveryEvidence=$evidenceCount((int)$recoveryCase->id);
wp_set_current_user(0);
$reconciled=CanonicalAttendanceSettlementSystemActor::run(fn()=> (new CanonicalAttendanceIntakeService())->reconcilePendingSettlements(25));
wp_set_current_user(1);
dzn_mas_assert((int)($reconciled['examined']??0)>=1&&(int)($reconciled['settled']??0)>=1&&(int)($reconciled['failed']??0)===0,'the settlement reconciler must converge stale pending cases');
dzn_mas_assert((string)$caseFor((int)$recoveryOccurrence['lesson_id'],(int)$recoveryOccurrence['version_id'])->state==='settled','reconciler must settle the durable pending phase');
dzn_mas_assert($outcomeCount((int)$recoveryOccurrence['lesson_id'])===1&&$lessonState((int)$recoveryOccurrence['lesson_id'])==='completed','reconciler must produce one delivered outcome and complete the Lesson');
dzn_mas_assert($evidenceCount((int)$recoveryCase->id)===$recoveryEvidence,'reconciler must not duplicate evidence');
$reconciledAgain=CanonicalAttendanceSettlementSystemActor::run(fn()=> (new CanonicalAttendanceIntakeService())->reconcilePendingSettlements(25));
dzn_mas_assert((int)($reconciledAgain['examined']??0)===0&&(int)($reconciledAgain['settled']??0)===0,'a repeated reconciler pass must find no duplicate work');

// The settlement principal is required; unconfiguring it fails closed and is restored for other suites.
update_option(CanonicalAttendanceSettlementSystemActor::USER_OPTION,0,false);
dzn_mas_assert(!CanonicalAttendanceSettlementSystemActor::isConfigured(),'an absent settlement actor must be reported unconfigured');
dzn_mas_rejected(fn()=>CanonicalAttendanceSettlementSystemActor::run(fn()=>true),'attendance_settlement_system_actor_unconfigured','settlement execution without a configured actor');
update_option(CanonicalAttendanceSettlementSystemActor::USER_OPTION,$settlementActorId,false);
dzn_mas_assert(CanonicalAttendanceSettlementSystemActor::isConfigured(),'restoring the provisioned settlement actor must restore readiness');

// ---------------------------------------------------------------------------
// 4. Repeated alert resolution cycles stay atomic across failure and concurrency.
// ---------------------------------------------------------------------------
$alertCode='runtime_alert_cycle_'.$runSuffix;
$alertService=new MeetAlertService($workspace);
$alertCount=static function(string $code,string $state) use($wpdb,$p,$meetClassroom):int{
    return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND alert_code=%s AND state=%s",$meetClassroom,$code,$state));
};
$alertService->raise($meetClassroom,$alertCode,'runtime_probe','first cycle');
dzn_mas_assert($alertCount($alertCode,'open')===1&&$alertCount($alertCode,'resolved')===0,'alert fixture must open exactly one alert');
$alertService->resolve($meetClassroom,$alertCode);
dzn_mas_assert($alertCount($alertCode,'open')===0&&$alertCount($alertCode,'resolved')===1,'first alert resolution must close the open row');
$alertService->raise($meetClassroom,$alertCode,'runtime_probe','second cycle');
dzn_mas_assert($alertCount($alertCode,'open')===1&&$alertCount($alertCode,'resolved')===1,'second failure cycle must open one alert without deleting the resolved row');
$alertService->resolve($meetClassroom,$alertCode);
dzn_mas_assert($alertCount($alertCode,'open')===0&&$alertCount($alertCode,'resolved')===1,'second alert resolution must close the open row despite the unique (classroom,code,state) key');

// Injected transition failure must roll back pruning of the previous resolved row and leave open state.
$alertFailCode='runtime_alert_fail_'.$runSuffix;
$failTrigger='dzn_alert_fail_'.substr($runSuffix,0,8);
$alertService->raise($meetClassroom,$alertFailCode,'runtime_probe','prior cycle');
$alertService->resolve($meetClassroom,$alertFailCode);
$alertService->raise($meetClassroom,$alertFailCode,'runtime_probe','open cycle');
$wpdb->query("DROP TRIGGER IF EXISTS `{$failTrigger}`");
$failTriggerCreated=$wpdb->query("CREATE TRIGGER `{$failTrigger}` BEFORE UPDATE ON `{$p}meet_recording_alerts` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated_alert_transition_failure'");
dzn_mas_assert($failTriggerCreated!==false,'alert failure trigger must be created');
$alertService->resolve($meetClassroom,$alertFailCode);
$wpdb->query("DROP TRIGGER IF EXISTS `{$failTrigger}`");
dzn_mas_assert($alertCount($alertFailCode,'open')===1&&$alertCount($alertFailCode,'resolved')===1,'failed alert transition must roll back pruning and keep both the open row and prior resolution');
$alertService->resolve($meetClassroom,$alertFailCode);
dzn_mas_assert($alertCount($alertFailCode,'open')===0&&$alertCount($alertFailCode,'resolved')===1,'after failure recovery the alert transition must converge once');

// Two independent DB connections resolve the same open alert concurrently; exactly one resolved row must remain.
dzn_mas_assert(function_exists('proc_open'),'alert concurrency proof requires proc_open');
$alertRaceCode='runtime_alert_race_'.$runSuffix;
$raceTrigger='dzn_alert_race_'.substr($runSuffix,0,8);
$alertService->raise($meetClassroom,$alertRaceCode,'runtime_probe','prior cycle');
$alertService->resolve($meetClassroom,$alertRaceCode);
$alertService->raise($meetClassroom,$alertRaceCode,'runtime_probe','racing cycle');
$wpdb->query("DROP TRIGGER IF EXISTS `{$raceTrigger}`");
$raceTriggerCreated=$wpdb->query("CREATE TRIGGER `{$raceTrigger}` BEFORE UPDATE ON `{$p}meet_recording_alerts` FOR EACH ROW SET @dzn_alert_sleep = SLEEP(2)");
dzn_mas_assert($raceTriggerCreated!==false,'alert race trigger must be created');
$raceDir=sys_get_temp_dir().'/dzn-alert-race-'.substr($runSuffix,0,8).'-'.getmypid();
@mkdir($raceDir,0700,true);
$raceBarrier=$raceDir.'/start';
$inheritedEnv=getenv();
$raceEnv=is_array($inheritedEnv)?$inheritedEnv:array();
$raceEnv['DZN_ALERT_RACE_ROLE']='worker';
$raceEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
$raceEnv['DZN_ALERT_RACE_CLASSROOM']=(string)$meetClassroom;
$raceEnv['DZN_ALERT_RACE_CODE']=$alertRaceCode;
$raceEnv['DZN_ALERT_RACE_START']=$raceBarrier;
$raceEnv['PATH']=(string)getenv('PATH');
$raceEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
$expectedRaceDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
$raceConnections=array();
$raceProcs=array();
for($i=0;$i<2;$i++){
    $pipes=array();
    $proc=proc_open(array(PHP_BINARY,__DIR__.'/meet-alert-resolution-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,$raceEnv);
    dzn_mas_assert(is_resource($proc),'alert race helper process must start');
    fclose($pipes[0]);
    $raceProcs[]=array($proc,$pipes);
}
file_put_contents($raceBarrier,'go');
$raceOk=0;
foreach($raceProcs as $entry){
    [$proc,$pipes]=$entry;
    $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    $code=proc_close($proc);
    $decoded=json_decode((string)$stdout,true);
    dzn_mas_assert($code===0&&is_array($decoded)&&($decoded['ok']??false)===true,'concurrent alert resolver must finish cleanly: '.$stdout.' '.$stderr);
    dzn_mas_assert(($decoded['database']??'')===$expectedRaceDatabase,'race worker must connect to the same disposable WordPress database');
    $raceConnections[]=(int)($decoded['connection_id']??0);
    $raceOk++;
}
$wpdb->query("DROP TRIGGER IF EXISTS `{$raceTrigger}`");
@unlink($raceBarrier);@rmdir($raceDir);
dzn_mas_assert($raceOk===2,'both concurrent resolvers must complete');
dzn_mas_assert(count(array_unique($raceConnections))===2&&!in_array(0,$raceConnections,true),'race workers must have two distinct live database connection ids');
dzn_mas_assert($alertCount($alertRaceCode,'open')===0&&$alertCount($alertRaceCode,'resolved')===1,'concurrent alert resolution must keep exactly one resolved row and never delete the new resolution');

// ---------------------------------------------------------------------------
// 5. Organizer attribution, claim ordering, legacy identity, frozen policy and
//    late role enrichment in Meet attendance reconciliation.
// ---------------------------------------------------------------------------
$meetFixture=function(array $chain,array $o,string $label,array $options=[]) use($workspace,$runSuffix):array{
    $now=gmdate('Y-m-d H:i:s');
    $includeStudent=(bool)($options['student']??true);
    $includeOrganizer=(bool)($options['organizer']??false);
    $teacherOffset=(int)($options['teacher_offset']??0);
    $studentOffset=(int)($options['student_offset']??60);
    $organizerOffset=(int)($options['organizer_offset']??0);
    $teacherAccount='users/meet-'.$label.'-teacher-'.$runSuffix;
    $studentAccount='users/meet-'.$label.'-student-'.$runSuffix;
    $organizerAccount='users/meet-'.$label.'-organizer-'.$runSuffix;
    $classroom=$workspace->insertClassroom(array(
        'uid'=>Identifier::uid(),'lesson_id'=>(int)$o['lesson_id'],'schedule_version_id'=>(int)$o['version_id'],
        'booking_confirmation_id'=>null,'classroom_kind'=>'canonical_term_lesson',
        'teacher_id'=>(int)$o['teacher_id'],'student_id'=>(int)$o['student_id'],
        'teacher_email_digest'=>hash('sha256','meet-'.$label.'-teacher-email-'.$runSuffix),
        'student_email_digest'=>hash('sha256','meet-'.$label.'-student-email-'.$runSuffix),
        'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),'calendar_id'=>'primary',
        'classroom_state'=>'ready','active_slot'=>1,'recording_state'=>'disabled','cohost_state'=>'verified',
        'starts_at_utc'=>(string)$o['start'],'ends_at_utc'=>(string)$o['end'],'schedule_timezone'=>'UTC','version'=>1,
        'created_at'=>$now,'created_by'=>1,'updated_at'=>$now,'updated_by'=>1,
    ));
    $recordName='conferenceRecords/meet-'.$label.'-'.$runSuffix;
    $workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>$classroom,'conference_record_name'=>$recordName,
        'space_name'=>null,'start_time'=>(string)$o['start'],'end_time'=>(string)$o['end'],
        'recording_expected'=>0,'confirmation_version'=>null,'discovered_at'=>$now,'created_at'=>$now,
    ));
    $startTs=strtotime((string)$o['start'].' UTC');
    $leaveTs=$startTs+1400;
    $teacherJoinTs=$startTs+$teacherOffset;
    $studentJoinTs=$startTs+$studentOffset;
    $organizerJoinTs=$startTs+$organizerOffset;
    $rfc=static fn(int $ts):string=>gmdate('Y-m-d\TH:i:s\Z',$ts);
    $teacherSession=$recordName.'/participantSessions/teacher-'.$runSuffix;
    $studentSession=$recordName.'/participantSessions/student-'.$runSuffix;
    $organizerSession=$recordName.'/participantSessions/organizer-'.$runSuffix;
    $teacherParticipant=$recordName.'/participants/teacher-'.$runSuffix;
    $studentParticipant=$recordName.'/participants/student-'.$runSuffix;
    $organizerParticipant=$recordName.'/participants/organizer-'.$runSuffix;
    $participants=array();
    $sessions=array();
    if($includeOrganizer){
        $participants[]=array('name'=>$organizerParticipant,'signedinUser'=>array('user'=>$organizerAccount,'displayName'=>'Synthetic Organizer Companion'));
        $sessions[$organizerParticipant]=array(array('name'=>$organizerSession,'startTime'=>$rfc($organizerJoinTs),'endTime'=>$rfc($leaveTs)));
    }
    $participants[]=array('name'=>$teacherParticipant,'signedinUser'=>array('user'=>$teacherAccount,'displayName'=>'Synthetic Meet Teacher'));
    $sessions[$teacherParticipant]=array(array('name'=>$teacherSession,'startTime'=>$rfc($teacherJoinTs),'endTime'=>$rfc($leaveTs)));
    if($includeStudent){
        $participants[]=array('name'=>$studentParticipant,'signedinUser'=>array('user'=>$studentAccount,'displayName'=>'Synthetic Meet Student'));
        $sessions[$studentParticipant]=array(array('name'=>$studentSession,'startTime'=>$rfc($studentJoinTs),'endTime'=>$rfc($leaveTs)));
    }
    if(isset($options['recorder_at'])&&$options['recorder_at']!==null){
        $workspace->insertEvent(array(
            'uid'=>Identifier::uid(),'classroom_id'=>$classroom,'operation'=>'recorder_join',
            'command_digest'=>hash('sha256','recorder-join:'.$classroom.':'.$runSuffix),
            'result_state'=>'joined','reason_code'=>'recorder_join',
            'provider_http_status'=>null,'provider_error_class'=>null,'provider_detail'=>null,
            'payload_digest'=>hash('sha256','recorder-join:'.$classroom),
            'created_at'=>gmdate('Y-m-d H:i:s',(int)$options['recorder_at']),'created_by'=>0,
        ));
    }
    $participantsByRecord=array($recordName=>$participants);
    $transport=static function(string $method,string $uri,array $headers,?string $body) use($participantsByRecord,$sessions):array{
        $path=(string)parse_url($uri,PHP_URL_PATH);
        if(str_ends_with($path,'/participants')){
            $record=substr($path,strlen('/v2/'),-strlen('/participants'));
            if(isset($participantsByRecord[$record]))return array('status'=>200,'body'=>array('participants'=>$participantsByRecord[$record]),'raw'=>'{}');
        }
        if(str_ends_with($path,'/participantSessions')){
            $participant=substr($path,strlen('/v2/'),-strlen('/participantSessions'));
            if(isset($sessions[$participant]))return array('status'=>200,'body'=>array('participantSessions'=>$sessions[$participant]),'raw'=>'{}');
        }
        return array('status'=>404,'body'=>array(),'raw'=>'');
    };
    $api=new GoogleWorkspaceApiClient($workspace,null,null,$transport);
    return array(
        'classroom'=>$classroom,'record'=>$recordName,
        'teacher_account'=>$teacherAccount,'student_account'=>$studentAccount,'organizer_account'=>$organizerAccount,
        'teacher_join_ts'=>$teacherJoinTs,'student_join_ts'=>$studentJoinTs,'organizer_join_ts'=>$organizerJoinTs,'leave_ts'=>$leaveTs,
        'teacher_join_db'=>GoogleWorkspaceClassroomRule::fromRfc3339($rfc($teacherJoinTs)),
        'leave_db'=>GoogleWorkspaceClassroomRule::fromRfc3339($rfc($leaveTs)),
        'teacher_session_name'=>$teacherSession,'student_session_name'=>$studentSession,'organizer_session_name'=>$organizerSession,
        'teacher_participant'=>$teacherParticipant,'student_participant'=>$studentParticipant,'organizer_participant'=>$organizerParticipant,
        'teacher_id'=>(int)$chain['teacher_id'],'student_id'=>(int)$chain['student_id'],
        'service'=>new MeetAttendanceService($workspace,$api),
    );
};
$mappingRoles=static function(array $fixture,array $accounts) use($wpdb,$p):array{
    $digests=array();
    foreach($accounts as $account)$digests[]=CanonicalAttendanceIdempotency::evidence($account);
    $placeholders=implode(',',array_fill(0,count($digests),'%s'));
    $sql=$wpdb->prepare("SELECT participant_role FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND provider_account_digest IN ($placeholders) ORDER BY participant_role",...$digests);
    $roles=$wpdb->get_col($sql);
    sort($roles);
    return $roles;
};
$sessionStatesFor=static function(int $classroomId) use($wpdb,$p):array{
    $states=$wpdb->get_col($wpdb->prepare("SELECT mapping_state FROM {$p}meet_participant_sessions WHERE classroom_id=%d ORDER BY id",$classroomId));
    sort($states);
    return $states;
};
$openIntakeAlerts=static function(int $classroomId) use($wpdb,$p):int{
    return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_intake_failed'",$classroomId));
};
$clearLiaisonMappings=static function() use($wpdb,$p):void{
    $wpdb->query("DELETE FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND participant_role='liaison'");
};
$allMappingRoles=static function(array $accounts) use($wpdb,$p):array{
    $digests=array();
    foreach($accounts as $account)$digests[]=CanonicalAttendanceIdempotency::evidence($account);
    $placeholders=implode(',',array_fill(0,count($digests),'%s'));
    $roles=$wpdb->get_col($wpdb->prepare("SELECT participant_role FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND provider_account_digest IN ($placeholders) ORDER BY participant_role",...$digests));
    sort($roles);
    return $roles;
};

// 5a. Distinct arrivals + claims: first-run recording maps both roles after upsert and settles.
$claimChain=$chain();
$claimOccurrence=$occurrence($claimChain,'meet-claim-order',7200);
$claimFixture=$meetFixture($claimChain,$claimOccurrence,'claim-order',array('student_offset'=>60));
$claimRecorder=new MeetAttendanceClaimService($workspace);
$claimRecorder->record((int)$claimFixture['classroom'],'teacher',(int)$claimFixture['teacher_id'],(int)$claimFixture['teacher_join_ts']);
$claimRecorder->record((int)$claimFixture['classroom'],'student',(int)$claimFixture['student_id'],(int)$claimFixture['student_join_ts']);
wp_set_current_user(0);
$claimResult=$claimFixture['service']->reconcileClassroom((int)$claimFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($claimResult['reconciled']??false)===true,'claim-order classroom must reconcile');
dzn_mas_assert((int)($claimResult['canonical_ingested']??0)===2&&(int)($claimResult['deferred']??0)===0,'first canonical reconciliation must ingest both claimed sessions without deferral');
dzn_mas_assert($mappingRoles($claimFixture,array($claimFixture['teacher_account'],$claimFixture['student_account']))===array('student','teacher'),'first reconciliation must bind both distinct portal claims to the correct canonical roles');
$claimCase=$caseFor((int)$claimOccurrence['lesson_id'],(int)$claimOccurrence['version_id']);
dzn_mas_assert($claimCase!==null&&(string)$claimCase->state==='settled','claim-order reconciliation must reach settled attendance');
$claimRoles=$wpdb->get_col($wpdb->prepare("SELECT participant_role FROM {$p}canonical_attendance_evidence WHERE case_id=%d ORDER BY id",(int)$claimCase->id));
sort($claimRoles);
dzn_mas_assert($claimRoles===array('student','teacher'),'first ingestion must store verified teacher and student evidence, not attendee fallbacks');
dzn_mas_assert($sessionStatesFor((int)$claimFixture['classroom'])===array('verified_ingested','verified_ingested'),'both claim-order sessions must end verified_ingested');
dzn_mas_assert($openIntakeAlerts((int)$claimFixture['classroom'])===0,'claim-order reconciliation must not raise an intake-failed alert');
$claimEvidence=$evidenceCount((int)$claimCase->id);$claimDecisions=$decisionCount((int)$claimCase->id);$claimOutcomes=$outcomeCount((int)$claimOccurrence['lesson_id']);
wp_set_current_user(0);
$claimRepeat=$claimFixture['service']->reconcileClassroom((int)$claimFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($claimRepeat['reconciled']??false)===true&&$evidenceCount((int)$claimCase->id)===$claimEvidence&&$decisionCount((int)$claimCase->id)===$claimDecisions&&$outcomeCount((int)$claimOccurrence['lesson_id'])===$claimOutcomes,'unchanged repeat poll must add no evidence, decisions or outcomes');

// 5b. Equal-distance arrivals/claims are ambiguous and must not bind either role.
$tieChain=$chain();
$tieOccurrence=$occurrence($tieChain,'meet-claim-tie',7200);
$tieFixture=$meetFixture($tieChain,$tieOccurrence,'claim-tie',array('student_offset'=>0));
$tieRecorder=new MeetAttendanceClaimService($workspace);
$tieRecorder->record((int)$tieFixture['classroom'],'teacher',(int)$tieFixture['teacher_id'],(int)$tieFixture['teacher_join_ts']);
$tieRecorder->record((int)$tieFixture['classroom'],'student',(int)$tieFixture['student_id'],(int)$tieFixture['student_join_ts']);
wp_set_current_user(0);
$tieResult=$tieFixture['service']->reconcileClassroom((int)$tieFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($tieResult['reconciled']??false)===true,'tie classroom must reconcile');
dzn_mas_assert($mappingRoles($tieFixture,array($tieFixture['teacher_account'],$tieFixture['student_account']))===array(),'equal-distance claim arrivals must remain unmapped rather than guessed');
$tieCase=$caseFor((int)$tieOccurrence['lesson_id'],(int)$tieOccurrence['version_id']);
dzn_mas_assert($tieCase!==null,'tie fixture must create a case for attendee presence evidence');
$tieRoles=$wpdb->get_col($wpdb->prepare("SELECT participant_role FROM {$p}canonical_attendance_evidence WHERE case_id=%d ORDER BY id",(int)$tieCase->id));
sort($tieRoles);
dzn_mas_assert($tieRoles===array('attendee','attendee'),'ambiguous tie must retain attendee evidence without verified roles');

// 5c. Late companion report: timing alone must not bind a real Teacher as liaison or count anyone.
$clearLiaisonMappings();
$lateReportChain=$chain();
$lateReportOccurrence=$occurrence($lateReportChain,'meet-late-recorder-report',7200);
$lateReportFixture=$meetFixture($lateReportChain,$lateReportOccurrence,'late-recorder-report',array(
    'organizer'=>true,'teacher_offset'=>0,'student_offset'=>120,'organizer_offset'=>60,
    'recorder_at'=>strtotime((string)$lateReportOccurrence['start'].' UTC'),
));
// Use teacher arrival as late companion report timestamp: old timing heuristic would bind Teacher as liaison.
$lateReportAnchor=strtotime((string)$lateReportOccurrence['start'].' UTC');
$wpdb->update($p.'meet_classroom_events',array('created_at'=>gmdate('Y-m-d H:i:s',$lateReportAnchor)),array('classroom_id'=>(int)$lateReportFixture['classroom'],'operation'=>'recorder_join','result_state'=>'joined'));
$lateReportRecorder=new MeetAttendanceClaimService($workspace);
$lateReportRecorder->record((int)$lateReportFixture['classroom'],'teacher',(int)$lateReportFixture['teacher_id'],(int)$lateReportFixture['teacher_join_ts']);
$lateReportRecorder->record((int)$lateReportFixture['classroom'],'student',(int)$lateReportFixture['student_id'],(int)$lateReportFixture['student_join_ts']);
wp_set_current_user(0);
$lateReportResult=$lateReportFixture['service']->reconcileClassroom((int)$lateReportFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($lateReportResult['reconciled']??false)===true,'late companion report classroom must reconcile safely without throwing');
dzn_mas_assert($allMappingRoles(array($lateReportFixture['teacher_account'],$lateReportFixture['student_account'],$lateReportFixture['organizer_account']))===array(),'timing-only companion report must not bind any liaison or portal claim');
dzn_mas_assert($caseFor((int)$lateReportOccurrence['lesson_id'],(int)$lateReportOccurrence['version_id'])===null,'late companion report must defer before creating a canonical case');
dzn_mas_assert($sessionStatesFor((int)$lateReportFixture['classroom'])===array('liaison_unresolved','liaison_unresolved','liaison_unresolved'),'late companion report must mark all sessions liaison_unresolved');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved'",(int)$lateReportFixture['classroom']))===1,'late companion report must surface one liaison-unresolved alert');
dzn_mas_assert($openIntakeAlerts((int)$lateReportFixture['classroom'])===0,'late companion report must not raise an intake-failed alert');

// 5d. Partial participant fetch with companion join: a single wrong candidate must not be persisted as liaison.
$clearLiaisonMappings();
$partialChain=$chain();
$partialOccurrence=$occurrence($partialChain,'meet-partial-fetch',7200);
$partialFixture=$meetFixture($partialChain,$partialOccurrence,'partial-fetch',array(
    'student'=>false,'organizer'=>false,'teacher_offset'=>0,
    'recorder_at'=>strtotime((string)$partialOccurrence['start'].' UTC'),
));
wp_set_current_user(0);
$partialResult=$partialFixture['service']->reconcileClassroom((int)$partialFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($partialResult['reconciled']??false)===true,'partial-fetch classroom must reconcile safely without throwing');
dzn_mas_assert($allMappingRoles(array($partialFixture['teacher_account']))===array(),'partial fetch must not persist the single available account as a verified liaison');
dzn_mas_assert($caseFor((int)$partialOccurrence['lesson_id'],(int)$partialOccurrence['version_id'])===null,'partial fetch with companion join must defer before creating a canonical case');
dzn_mas_assert($sessionStatesFor((int)$partialFixture['classroom'])===array('liaison_unresolved'),'partial fetch must mark the available session liaison_unresolved');

// 5d2. Ambiguous organizer attribution also defers without persisting any global liaison binding.
$clearLiaisonMappings();
$ambiguousOrgChain=$chain();
$ambiguousOrgOccurrence=$occurrence($ambiguousOrgChain,'meet-organizer-ambiguous',7200);
$ambiguousOrgFixture=$meetFixture($ambiguousOrgChain,$ambiguousOrgOccurrence,'organizer-ambiguous',array('organizer'=>true,'teacher_offset'=>0,'student_offset'=>120,'organizer_offset'=>0,'recorder_at'=>strtotime((string)$ambiguousOrgOccurrence['start'].' UTC')));
wp_set_current_user(0);
$ambiguousOrgResult=$ambiguousOrgFixture['service']->reconcileClassroom((int)$ambiguousOrgFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($ambiguousOrgResult['reconciled']??false)===true,'ambiguous organizer classroom must reconcile without throwing');
dzn_mas_assert($allMappingRoles(array($ambiguousOrgFixture['teacher_account'],$ambiguousOrgFixture['student_account'],$ambiguousOrgFixture['organizer_account']))===array(),'ambiguous organizer attribution must not bind any liaison or claim');
dzn_mas_assert($caseFor((int)$ambiguousOrgOccurrence['lesson_id'],(int)$ambiguousOrgOccurrence['version_id'])===null,'ambiguous organizer attribution must defer before creating a canonical case');
dzn_mas_assert($sessionStatesFor((int)$ambiguousOrgFixture['classroom'])===array('liaison_unresolved','liaison_unresolved','liaison_unresolved'),'ambiguous organizer attribution must mark sessions liaison_unresolved');

// 5e. Base (pre-upgrade unsuffixed) identity replays unchanged observations with no extra writes.
$legacyReplayChain=$chain();
$legacyReplayOccurrence=$occurrence($legacyReplayChain,'meet-legacy-replay',7200);
$legacyReplayFixture=$meetFixture($legacyReplayChain,$legacyReplayOccurrence,'legacy-replay',array());
wp_set_current_user(0);
$legacyReplayFirst=$legacyReplayFixture['service']->reconcileClassroom((int)$legacyReplayFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($legacyReplayFirst['reconciled']??false)===true&&(int)($legacyReplayFirst['canonical_ingested']??0)===2,'legacy replay fixture must ingest both attendee intervals');
$legacyReplayCase=$caseFor((int)$legacyReplayOccurrence['lesson_id'],(int)$legacyReplayOccurrence['version_id']);
dzn_mas_assert($legacyReplayCase!==null,'legacy replay fixture must create a case');
$legacyAccountDigest=CanonicalAttendanceIdempotency::evidence($legacyReplayFixture['teacher_account']);
$legacyPayloadKey=hash('sha256',(string)wp_json_encode(array($legacyAccountDigest,$legacyReplayFixture['teacher_join_db'],$legacyReplayFixture['leave_db']),JSON_UNESCAPED_SLASHES) ?: '');
$legacyExpectedKey=CanonicalAttendanceIdempotency::providerEventKey('meet-session:'.$legacyReplayFixture['teacher_session_name'].':'.substr($legacyPayloadKey,0,16));
$legacyStoredKeys=$wpdb->get_col($wpdb->prepare("SELECT provider_event_key_digest FROM {$p}canonical_attendance_evidence WHERE case_id=%d ORDER BY id",(int)$legacyReplayCase->id));
dzn_mas_assert(in_array($legacyExpectedKey,$legacyStoredKeys,true),'unchanged pre-upgrade observation must use the unsuffixed base event identity');
$legacyEvidence=$evidenceCount((int)$legacyReplayCase->id);$legacyDecisions=$decisionCount((int)$legacyReplayCase->id);$legacyOutcomes=$outcomeCount((int)$legacyReplayOccurrence['lesson_id']);
wp_set_current_user(0);
$legacyReplayRepeat=$legacyReplayFixture['service']->reconcileClassroom((int)$legacyReplayFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($legacyReplayRepeat['reconciled']??false)===true&&$evidenceCount((int)$legacyReplayCase->id)===$legacyEvidence&&$decisionCount((int)$legacyReplayCase->id)===$legacyDecisions&&$outcomeCount((int)$legacyReplayOccurrence['lesson_id'])===$legacyOutcomes,'legacy unsuffixed replay must add no evidence, decisions or outcomes');

// 5f. Late role discovery enriches a v3 case under a separate identity key; repeat polls add nothing.
$lateChain=$chain();
$lateOccurrence=$occurrence($lateChain,'meet-late-role',7200);
$lateTeacherOnly=$meetFixture($lateChain,$lateOccurrence,'late-role-teacher',array('student'=>false));
wp_set_current_user(0);
$lateFirst=$lateTeacherOnly['service']->reconcileClassroom((int)$lateTeacherOnly['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($lateFirst['reconciled']??false)===true&&(int)($lateFirst['canonical_ingested']??0)===1,'single-participant first observation must ingest one attendee row');
$lateCase=$caseFor((int)$lateOccurrence['lesson_id'],(int)$lateOccurrence['version_id']);
dzn_mas_assert($lateCase!==null&&(string)$lateCase->state==='ready_for_review','single-participant first observation must await more evidence');
$lateRecorder=new MeetAttendanceClaimService($workspace);
$lateRecorder->record((int)$lateTeacherOnly['classroom'],'teacher',(int)$lateTeacherOnly['teacher_id'],(int)$lateTeacherOnly['teacher_join_ts']);
$lateRecorder->record((int)$lateTeacherOnly['classroom'],'student',(int)$lateTeacherOnly['student_id'],(int)$lateTeacherOnly['student_join_ts']);
$record=$lateTeacherOnly['record'];
$teacherParticipant=$lateTeacherOnly['teacher_participant'];
$studentParticipant=$lateTeacherOnly['student_participant'];
$startTs=(int)$lateTeacherOnly['teacher_join_ts'];
$leaveRfc=gmdate('Y-m-d\TH:i:s\Z',(int)$lateTeacherOnly['leave_ts']);
$lateParticipants=array($record=>array(
    array('name'=>$teacherParticipant,'signedinUser'=>array('user'=>$lateTeacherOnly['teacher_account'],'displayName'=>'Synthetic Meet Teacher')),
    array('name'=>$studentParticipant,'signedinUser'=>array('user'=>$lateTeacherOnly['student_account'],'displayName'=>'Synthetic Meet Student')),
));
$lateSessions=array(
    $teacherParticipant=>array(array('name'=>$lateTeacherOnly['teacher_session_name'],'startTime'=>gmdate('Y-m-d\TH:i:s\Z',$startTs),'endTime'=>$leaveRfc)),
    $studentParticipant=>array(array('name'=>$lateTeacherOnly['student_session_name'],'startTime'=>gmdate('Y-m-d\TH:i:s\Z',(int)$lateTeacherOnly['student_join_ts']),'endTime'=>$leaveRfc)),
);
$lateTransport=static function(string $method,string $uri,array $headers,?string $body) use($lateParticipants,$lateSessions):array{
    $path=(string)parse_url($uri,PHP_URL_PATH);
    if(str_ends_with($path,'/participants')){
        $rec=substr($path,strlen('/v2/'),-strlen('/participants'));
        if(isset($lateParticipants[$rec]))return array('status'=>200,'body'=>array('participants'=>$lateParticipants[$rec]),'raw'=>'{}');
    }
    if(str_ends_with($path,'/participantSessions')){
        $participant=substr($path,strlen('/v2/'),-strlen('/participantSessions'));
        if(isset($lateSessions[$participant]))return array('status'=>200,'body'=>array('participantSessions'=>$lateSessions[$participant]),'raw'=>'{}');
    }
    return array('status'=>404,'body'=>array(),'raw'=>'');
};
$lateApi=new GoogleWorkspaceApiClient($workspace,null,null,$lateTransport);
$lateService=new MeetAttendanceService($workspace,$lateApi);
wp_set_current_user(0);
$lateSecond=$lateService->reconcileClassroom((int)$lateTeacherOnly['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($lateSecond['reconciled']??false)===true&&(int)($lateSecond['deferred']??0)===0,'late role discovery must not defer either participant');
dzn_mas_assert($mappingRoles($lateTeacherOnly,array($lateTeacherOnly['teacher_account'],$lateTeacherOnly['student_account']))===array('student','teacher'),'late claims must be correlated after upserting discovered sessions');
$lateCase=$caseFor((int)$lateOccurrence['lesson_id'],(int)$lateOccurrence['version_id']);
dzn_mas_assert($lateCase!==null&&(string)$lateCase->state==='settled','late role mapping must allow the class to settle');
$lateRoles=$wpdb->get_col($wpdb->prepare("SELECT participant_role FROM {$p}canonical_attendance_evidence WHERE case_id=%d ORDER BY id",(int)$lateCase->id));
sort($lateRoles);
dzn_mas_assert($lateRoles===array('attendee','student','teacher'),'late role mapping must append verified role evidence while retaining the append-only attendee evidence');
dzn_mas_assert($openIntakeAlerts((int)$lateTeacherOnly['classroom'])===0,'late role mapping must not raise an intake-failed alert');
dzn_mas_assert($sessionStatesFor((int)$lateTeacherOnly['classroom'])===array('verified_ingested','verified_ingested'),'both late-mapped sessions must end verified_ingested');
$lateEvidence=$evidenceCount((int)$lateCase->id);$lateDecisions=$decisionCount((int)$lateCase->id);$lateOutcomes=$outcomeCount((int)$lateOccurrence['lesson_id']);
wp_set_current_user(0);
$lateRepeat=$lateService->reconcileClassroom((int)$lateTeacherOnly['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($lateRepeat['reconciled']??false)===true&&$evidenceCount((int)$lateCase->id)===$lateEvidence&&$decisionCount((int)$lateCase->id)===$lateDecisions&&$outcomeCount((int)$lateOccurrence['lesson_id'])===$lateOutcomes,'repeated poll after late role enrichment must add no evidence, decisions or outcomes');

// 5g. Frozen legacy (v1/v2) case keeps its policy/evidence unchanged when a role is learned late.
$legacyPolicyInserted=$wpdb->insert($p.'canonical_attendance_cutover_policies',array(
    'uid'=>Identifier::uid(),'policy_version'=>'canonical_attendance_cutover_v1',
    'cutover_utc'=>gmdate('Y-m-d H:i:s',time()-8000),
    'rule_version'=>'canonical_attendance_overlap_v2',
    'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
    'pre_grace_seconds'=>3600,'post_grace_seconds'=>3600,
    'created_at'=>gmdate('Y-m-d H:i:s'),'created_by'=>1,
));
dzn_mas_assert($legacyPolicyInserted!==false,'legacy v2 cutover policy fixture must be inserted');
$frozenChain=$chain();
$frozenOccurrence=$occurrence($frozenChain,'meet-frozen-legacy',7200);
$frozenFixture=$meetFixture($frozenChain,$frozenOccurrence,'frozen-legacy',array());
wp_set_current_user(0);
$frozenFirst=$frozenFixture['service']->reconcileClassroom((int)$frozenFixture['classroom']);
wp_set_current_user(1);
$frozenCase=$caseFor((int)$frozenOccurrence['lesson_id'],(int)$frozenOccurrence['version_id']);
dzn_mas_assert($frozenCase!==null&&(string)$frozenCase->rule_version==='canonical_attendance_overlap_v2','frozen legacy fixture must be admitted under the v2 policy');
$frozenEvidence=$evidenceCount((int)$frozenCase->id);$frozenDecisions=$decisionCount((int)$frozenCase->id);$frozenOutcomes=$outcomeCount((int)$frozenOccurrence['lesson_id']);
$frozenRecorder=new MeetAttendanceClaimService($workspace);
$frozenRecorder->record((int)$frozenFixture['classroom'],'teacher',(int)$frozenFixture['teacher_id'],(int)$frozenFixture['teacher_join_ts']);
$frozenRecorder->record((int)$frozenFixture['classroom'],'student',(int)$frozenFixture['student_id'],(int)$frozenFixture['student_join_ts']);
wp_set_current_user(0);
$frozenSecond=$frozenFixture['service']->reconcileClassroom((int)$frozenFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($frozenSecond['reconciled']??false)===true,'frozen legacy classroom must still reconcile safely');
dzn_mas_assert($evidenceCount((int)$frozenCase->id)===$frozenEvidence&&$decisionCount((int)$frozenCase->id)===$frozenDecisions&&$outcomeCount((int)$frozenOccurrence['lesson_id'])===$frozenOutcomes,'frozen legacy case must not gain evidence, decisions or outcomes from late role enrichment');
dzn_mas_assert((string)$caseFor((int)$frozenOccurrence['lesson_id'],(int)$frozenOccurrence['version_id'])->state==='ready_for_review','frozen legacy case must remain in review rather than being silently rewritten');
dzn_mas_assert($sessionStatesFor((int)$frozenFixture['classroom'])===array('legacy_identity_frozen','legacy_identity_frozen'),'frozen legacy sessions must be visibly marked legacy_identity_frozen');
dzn_mas_assert($openIntakeAlerts((int)$frozenFixture['classroom'])===0,'frozen legacy handling must not raise an intake-failed alert');


// 5h. Role enrichment is refused across occurrences/schedules and fails closed on a failed policy read.
$crossChain=$chain();
$crossOccurrence=$occurrence($crossChain,'meet-cross-context',7200);
$crossFixture=$meetFixture($crossChain,$crossOccurrence,'cross-context-target',array('student'=>false));
wp_set_current_user(0);
$crossFirst=$crossFixture['service']->reconcileClassroom((int)$crossFixture['classroom']);
wp_set_current_user(1);
$crossCase=$caseFor((int)$crossOccurrence['lesson_id'],(int)$crossOccurrence['version_id']);
dzn_mas_assert($crossCase!==null&&(string)$crossCase->state==='ready_for_review','cross-context target fixture must create a review case');
$crossEvidenceBefore=$evidenceCount((int)$crossCase->id);$crossDecisionsBefore=$decisionCount((int)$crossCase->id);$crossOutcomeBefore=$outcomeCount((int)$crossOccurrence['lesson_id']);
$legacyRecordId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}meet_conference_records WHERE classroom_id=%d ORDER BY id DESC LIMIT 1",(int)$legacyReplayFixture['classroom']));
$crossInput=array(
    'provider_code'=>'google_meet','participant_role'=>'teacher',
    'provider_account_key'=>$legacyReplayFixture['teacher_account'],
    'provider_session_key'=>$legacyReplayFixture['teacher_session_name'],
    'provider_event_key'=>'meet-session:'.$legacyReplayFixture['teacher_session_name'].':'.substr($legacyPayloadKey,0,16),
    'provider_payload_key'=>$legacyPayloadKey,
    'observed_at'=>$legacyReplayFixture['leave_db'],
    'join_at_utc'=>$legacyReplayFixture['teacher_join_db'],
    'leave_at_utc'=>$legacyReplayFixture['leave_db'],
    'provenance_reference'=>'google-meet-conference:'.$legacyRecordId,
    'evidence_reference'=>'google-meet-session:'.$legacyReplayFixture['teacher_session_name'],
);
$crossConflict=false;
try{
    ProviderEvidenceSystemActor::run(function() use($intake,$crossOccurrence,$crossInput,$runSuffix){
        return $intake->ingestProviderEvidence((int)$crossOccurrence['lesson_id'],(int)$crossOccurrence['version_id'],$crossInput,'dzn-mas-cross-context-'.$runSuffix);
    });
}catch(Throwable $error){
    $crossConflict=trim($error->getMessage())==='Idempotency conflict';
}
dzn_mas_assert($crossConflict===true,'cross-occurrence base evidence must conflict instead of being admitted under an enrichment suffix');
dzn_mas_assert($evidenceCount((int)$crossCase->id)===$crossEvidenceBefore&&$decisionCount((int)$crossCase->id)===$crossDecisionsBefore&&$outcomeCount((int)$crossOccurrence['lesson_id'])===$crossOutcomeBefore,'cross-occurrence refusal must leave evidence, decisions and outcomes unchanged');

$contextReflection=new ReflectionClass(CanonicalAttendanceIntakeService::class);
$contextMethod=$contextReflection->getMethod('sameRoleNeutralEvidenceContext');$contextMethod->setAccessible(true);
$contextProbe=$contextReflection->newInstanceWithoutConstructor();
$probeExisting=(object)array(
    'case_id'=>10,'lesson_id'=>20,'schedule_version_id'=>30,'provider_code'=>'google_meet',
    'provider_account_digest'=>'acct','provider_session_digest'=>'session','provider_payload_digest'=>'payload',
    'provenance_digest'=>'prov','join_at_utc'=>'2026-01-01 00:00:00','leave_at_utc'=>'2026-01-01 00:20:00','observed_at'=>'2026-01-01 00:20:00',
);
$probeIntent=array(
    'provider_code'=>'google_meet','provider_account_digest'=>'acct','provider_session_digest'=>'session',
    'provider_payload_digest'=>'payload','provenance_digest'=>'prov','join_at_utc'=>'2026-01-01 00:00:00',
    'leave_at_utc'=>'2026-01-01 00:20:00','observed_at'=>'2026-01-01 00:20:00',
);
$probeCase=(object)array('id'=>10,'lesson_id'=>20,'schedule_version_id'=>30);
dzn_mas_assert($contextMethod->invoke($contextProbe,$probeExisting,$probeCase,$probeIntent)===true,'role-neutral context must match the same occurrence');
dzn_mas_assert($contextMethod->invoke($contextProbe,$probeExisting,(object)array('id'=>10,'lesson_id'=>20,'schedule_version_id'=>31),$probeIntent)===false,'cross-schedule role enrichment must be refused');
dzn_mas_assert($contextMethod->invoke($contextProbe,$probeExisting,(object)array('id'=>10,'lesson_id'=>21,'schedule_version_id'=>30),$probeIntent)===false,'cross-lesson role enrichment must be refused');
dzn_mas_assert($contextMethod->invoke($contextProbe,$probeExisting,(object)array('id'=>11,'lesson_id'=>20,'schedule_version_id'=>30),$probeIntent)===false,'cross-case role enrichment must be refused');

$policyFailureInserted=$wpdb->insert($p.'canonical_attendance_cutover_policies',array(
    'uid'=>Identifier::uid(),'policy_version'=>'canonical_attendance_cutover_v1',
    'cutover_utc'=>gmdate('Y-m-d H:i:s',time()-6000),
    'rule_version'=>CanonicalAttendanceRule::RULE_VERSION,
    'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
    'pre_grace_seconds'=>CanonicalAttendanceRule::PRE_GRACE_SECONDS,
    'post_grace_seconds'=>CanonicalAttendanceRule::POST_GRACE_SECONDS,
    'created_at'=>gmdate('Y-m-d H:i:s'),'created_by'=>1,
));
dzn_mas_assert($policyFailureInserted!==false,'dedicated v3 policy fixture must be inserted');
$policyChain=$chain();
$policyOccurrence=$occurrence($policyChain,'meet-policy-read-failure',5000);
$policyFixture=$meetFixture($policyChain,$policyOccurrence,'policy-read-failure',array('student'=>false));
wp_set_current_user(0);
$policyFirst=$policyFixture['service']->reconcileClassroom((int)$policyFixture['classroom']);
wp_set_current_user(1);
$policyCase=$caseFor((int)$policyOccurrence['lesson_id'],(int)$policyOccurrence['version_id']);
dzn_mas_assert($policyCase!==null&&(string)$policyCase->rule_version===CanonicalAttendanceRule::RULE_VERSION,'policy failure fixture must be admitted under v3');
$policyEvidence=$evidenceCount((int)$policyCase->id);$policyDecisions=$decisionCount((int)$policyCase->id);$policyOutcomes=$outcomeCount((int)$policyOccurrence['lesson_id']);
$policyRecorder=new MeetAttendanceClaimService($workspace);
$policyRecorder->record((int)$policyFixture['classroom'],'teacher',(int)$policyFixture['teacher_id'],(int)$policyFixture['teacher_join_ts']);
$wpdb->delete($p.'canonical_attendance_cutover_policies',array('id'=>(int)$policyCase->cutover_policy_id));
wp_set_current_user(0);
$policySecond=$policyFixture['service']->reconcileClassroom((int)$policyFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($policySecond['reconciled']??false)===true,'failed policy-read classroom must reconcile without throwing');
dzn_mas_assert($evidenceCount((int)$policyCase->id)===$policyEvidence&&$decisionCount((int)$policyCase->id)===$policyDecisions&&$outcomeCount((int)$policyOccurrence['lesson_id'])===$policyOutcomes,'failed policy read must roll back enrichment with no evidence, decisions or outcomes added');

echo "Meet attendance settlement runtime passed\n";
