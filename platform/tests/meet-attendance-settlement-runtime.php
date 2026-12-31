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
use Delnavazan\Platform\Core\Application\{AdminAttendanceConfirmationService,AttendanceEscalationWorker,CanonicalAttendanceIdempotency,CanonicalAttendanceIdentityService,CanonicalAttendanceIntakeService,CanonicalAttendanceReadService,CanonicalAttendanceReviewQueueReadService,CanonicalAttendanceRule,CanonicalAttendanceSettlementService,CanonicalAttendanceSettlementSystemActor,CanonicalEnrolmentLifecycleService,CanonicalLessonAuthorityService,CanonicalLessonDeliveryService,CanonicalLessonScheduleService,CanonicalTermAuthorityService,IntegrationSecretService,ProviderEventIngestService,ProviderEvidenceSystemActor,ProviderIntegrationIdempotency,ProviderReferenceVault,TeacherAcceptingStateService,TeacherAssignmentService,TeacherAvailabilityService,TeacherService,TeachingEligibilityService};
use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalAttendanceRepository,CanonicalLessonAuthorityRepository};
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Integrations\ContractProviderAdapters;
use Delnavazan\Platform\Integrations\GoogleWorkspace\{GoogleWorkspaceApiClient,GoogleWorkspaceClassroomRule,GoogleWorkspaceClassroomService,GoogleWorkspaceRepository,MeetAlertService,MeetAttendanceClaimService,MeetAttendanceService,MeetAttendanceSummaryService,MeetIntroAttendanceService,MeetOrganizerAuthority};
use Delnavazan\Platform\Integrations\LessonCompletionAutomationWorker;

global $wpdb;$p=$wpdb->prefix.'dzn_';
function dzn_mas_assert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException('Meet attendance settlement runtime failed: '.$message);}
function dzn_mas_key(string $label):string{return 'dzn-meet-settlement-'.$label.'-'.wp_generate_uuid4();}
function dzn_mas_evidence(string $reference):array{return array('evidence_channel'=>'staff_record','evidence_reference'=>$reference,'evidence_at'=>gmdate('Y-m-d H:i:s'));}
function dzn_mas_rejected(callable $call,string $expected,string $message):void{$caught=null;try{$call();}catch(Throwable$e){$caught=$e;}dzn_mas_assert($caught!==null,$message.' was accepted');dzn_mas_assert($caught->getMessage()===$expected,$message.' rejected with an unexpected error: '.$caught->getMessage());}

$fixture=get_option('dzn_phase_2a2j_fixture');
dzn_mas_assert(is_array($fixture)&&count($fixture['sources']??array())>=26,'Phase-J production fixture with at least 26 canonical sources required');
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
$currentOrganizerBinding=function():array{
    $binding=(new MeetOrganizerAuthority(new GoogleWorkspaceRepository()))->currentBinding();
    dzn_mas_assert(!empty($binding['ok']),'current organizer authority binding must be ready for the runtime');
    return $binding;
};
$mapLiaison=function(string $account,string $label,array $binding,?string $evidence=null) use($identity):array{
    return $identity->record(array(
        'provider_code'=>'google_meet','participant_role'=>'liaison','participant_id'=>0,
        'provider_account_key'=>$account,'state'=>'verified',
        'provenance_reference'=>'operator-meet-liaison-verification:'.($evidence??('meet-settlement-runtime-'.$label)),
        'evidence_reference'=>(string)$binding['binding_reference'],
    ),dzn_mas_key('map-liaison-'.$label));
};

// ---------------------------------------------------------------------------
// 1. Standard Meet provider reconciliation reaches delivered truth and completion.
// ---------------------------------------------------------------------------
$workspace=new GoogleWorkspaceRepository();
$now=gmdate('Y-m-d H:i:s');
$connectionStart=gmdate('Y-m-d H:i:s',time()-30*86400);
$connection=$workspace->activeConnection();
if(!$connection){
    $connectionId=$workspace->insertConnection(array(
        'uid'=>Identifier::uid(),'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),
        'connection_state'=>'connected','connection_version'=>1,'active_slot'=>1,
        'scope_snapshot'=>GoogleWorkspaceClassroomRule::scopeSnapshot(),
        'consent_version'=>GoogleWorkspaceClassroomRule::CONSENT_VERSION,
        'identity_digest'=>hash('sha256','meet-settlement-runtime-organizer'),
        'identity_state'=>'verified','failure_reason_code'=>null,
        'authorized_at'=>$connectionStart,'connected_at'=>$connectionStart,'last_checked_at'=>$now,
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
}elseif((string)($connection->connected_at??'')>$connectionStart){
    $workspace->updateConnection((int)$connection->id,array('connected_at'=>$connectionStart),array('id'=>(int)$connection->id));
}
$bindSpaceReference=function(int $classroomId,string $spaceName,?string $organizerBindingReference=null,array $extraReferences=array()) use($workspace):void{
    if($organizerBindingReference===null){
        $binding=(new MeetOrganizerAuthority($workspace))->currentBinding();
        dzn_mas_assert(!empty($binding['ok']),'space reference binding requires current verified organizer authority');
        $organizerBindingReference=(string)$binding['binding_reference'];
    }
    $sealed=(new ProviderReferenceVault())->seal('meet_classroom',$classroomId,array_merge($extraReferences,array(
        'space_name'=>$spaceName,'space_origin'=>'app',
        'space_organizer'=>GoogleWorkspaceClassroomRule::organizerEmail(),
        'space_organizer_binding'=>$organizerBindingReference,
    )));
    $now=gmdate('Y-m-d H:i:s');
    $workspace->insertReference(array_merge($sealed,array(
        'uid'=>Identifier::uid(),'classroom_id'=>$classroomId,'state'=>'active','active_slot'=>1,
        'created_at'=>$now,'created_by'=>0,'retired_at'=>null,'retired_by'=>null,
    )));
};
$meetChain=$chain();
$meetOccurrence=$occurrence($meetChain,'meet-end-to-end',7200);
$meetTeacherAccount='users/meet-today-teacher-'.$runSuffix;
$meetStudentAccount='users/meet-today-student-'.$runSuffix;
$mapAccount((int)$meetOccurrence['teacher_id'],'teacher',$meetTeacherAccount,'meet-teacher');
$mapAccount((int)$meetOccurrence['student_id'],'student',$meetStudentAccount,'meet-student');
$mapLiaison('users/meet-runtime-organizer-'.$runSuffix,'runtime-organizer',$currentOrganizerBinding());
$meetSpaceName='spaces/meet-settlement-'.$runSuffix;
$meetClassroom=$workspace->insertClassroom(array(
    'uid'=>Identifier::uid(),'lesson_id'=>(int)$meetOccurrence['lesson_id'],'schedule_version_id'=>(int)$meetOccurrence['version_id'],
    'space_name'=>$meetSpaceName,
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
$bindSpaceReference((int)$meetClassroom,$meetSpaceName);
$recordName='conferenceRecords/meet-settlement-'.$runSuffix;
$workspace->insertConferenceRecord(array(
    'uid'=>Identifier::uid(),'classroom_id'=>$meetClassroom,'conference_record_name'=>$recordName,
    'space_name'=>$meetSpaceName,'start_time'=>(string)$meetOccurrence['start'],'end_time'=>(string)$meetOccurrence['end'],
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
        $scopeReference='google-meet-conference:'.$o['lesson_id'].':'.$o['version_id'];
        return $intake->ingestProviderEvidence((int)$o['lesson_id'],(int)$o['version_id'],array(
            'provider_code'=>'google_meet','participant_role'=>$role,
            'provider_account_key'=>$account,
            'provider_session_key'=>'participantSessions/'.$label.'-'.$runSuffix,
            'provider_event_key'=>'meet-provider-event-'.$label.'-'.$runSuffix,
            'provider_payload_key'=>'meet-provider-payload-'.$label.'-'.$runSuffix,
            'provider_scope_key'=>$scopeReference,'provider_scope_verified'=>true,
            'observed_at'=>$leave,'join_at_utc'=>$join,'leave_at_utc'=>$leave,
            'provenance_reference'=>$scopeReference,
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
$reviewRead=new CanonicalAttendanceReviewQueueReadService(null,'UTC');
$detailedCase=$attendance->reviewCaseDetailed((int)$pendingCase->id);
dzn_mas_assert($detailedCase!==null&&(int)$detailedCase->joined_lesson_id===(int)$pendingCase->lesson_id&&(int)$detailedCase->joined_version_id===(int)$pendingCase->schedule_version_id,'detailed review case read must join the exact lesson and schedule version');
dzn_mas_assert((int)$detailedCase->joined_student_id===(int)$pendingCase->student_id&&(int)$detailedCase->joined_teacher_id===(int)$pendingCase->teacher_id&&trim((string)$detailedCase->student_name)!==''&&trim((string)$detailedCase->teacher_name)!=='','detailed review case must join student and teacher identity');
dzn_mas_assert((int)$detailedCase->current_assignment_id===(int)$detailedCase->lesson_teacher_assignment_id&&(int)$detailedCase->current_assignment_teacher_id===(int)$detailedCase->lesson_teacher_id&&(int)$detailedCase->current_assignment_enrolment_id===(int)$detailedCase->lesson_enrolment_id&&(int)$detailedCase->enrolment_course_id===(int)$detailedCase->lesson_course_id,'detailed review must project the current Teacher Assignment and Enrolment Course');
$detailedQueue=$attendance->reviewQueueDetailed(250,array());
$detailFound=false;foreach($detailedQueue as$row)if((int)$row->id===(int)$pendingCase->id){$detailFound=true;break;}
dzn_mas_assert($detailFound,'detailed review queue must include the pending case');
$filteredQueue=$attendance->reviewQueueDetailed(250,array('class_type'=>'regular'));
foreach($filteredQueue as$row)dzn_mas_assert((string)$row->lesson_type==='standard'&&(string)$row->lesson_record_model==='canonical_term_lesson_v1','detailed review class-type filter must remain authoritative');
$presented=$reviewRead->presentRow($detailedCase,'');
dzn_mas_assert(!empty($presented['identity']['reliable'])&&$presented['student']['name']!==''&&$presented['teacher']['name']!==''&&$presented['class_type']==='regular'&&str_contains($presented['scheduled_label'],'UTC'),'detailed review presentation must resolve reliable class identity and Academy-time display');
dzn_mas_assert(str_contains($presented['rule_summary']['label'],'Required presence: at least 2 participants')&&str_contains($presented['rule_summary']['label'],'Rule-assessed simultaneous presence:'),'detailed review presentation must show the rule-consistent v3 presence basis');
dzn_mas_assert($presented['teacher_presence']['status']==='verified'&&$presented['student_presence']['status']==='verified'&&str_contains($presented['teacher_presence']['label'],'qualifying window'),'detailed review presence must be measured within the qualifying window');
dzn_mas_assert(!in_array('provider_anomaly',$presented['categories'],true),'an eligible settlement_pending case with no anomalies must not be labelled a provider anomaly');
dzn_mas_assert(trim((string)($presented['technical']['lesson_uid']??''))!==''&&trim((string)($presented['technical']['schedule_version_uid']??''))!=='','detailed review technical details must retain exact lesson and version identifiers');
$gated=$reviewRead->resolveForCommand((int)$pendingCase->id);
dzn_mas_assert(!empty($gated['identity']['reliable'])&&(int)$gated['case_id']===(int)$pendingCase->id,'server-side review command gate must allow an identity-verified case');
$nonDeliveryFiltered=$reviewRead->queue(array('reason'=>'teacher_non_delivery'),250);
foreach($nonDeliveryFiltered as$item)dzn_mas_assert((int)$item['case_id']!==(int)$pendingCase->id,'reason filter must exclude an eligible pending settlement case from teacher non-delivery');
$missingRejected=false;try{$reviewRead->resolveForCommand(2147483640);}catch(InvalidArgumentException$error){$missingRejected=$error->getMessage()==='canonical_attendance_case_required';}
dzn_mas_assert($missingRejected,'server-side review command gate must refuse a missing case');
// Missing or cross-linked current Teacher Assignment and Lesson/Enrolment Course
// mismatches must refuse before any command and leave all review facts untouched.
$pendingLesson=(int)$pendingOccurrence['lesson_id'];
$pendingLessonRow=$wpdb->get_row($wpdb->prepare("SELECT teacher_assignment_id,course_id FROM {$p}lessons WHERE id=%d",$pendingLesson));
$pendingEnrolmentId=(int)$pendingLessonRow->teacher_assignment_id>0?(int)$wpdb->get_var($wpdb->prepare("SELECT enrolment_id FROM {$p}teacher_assignments WHERE id=%d",(int)$pendingLessonRow->teacher_assignment_id)):0;
$originalAssignment=(int)$pendingLessonRow->teacher_assignment_id;
$originalCourse=(int)$pendingLessonRow->course_id;
$otherAssignmentId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}teacher_assignments WHERE id<>%d AND enrolment_id<>%d LIMIT 1",$originalAssignment,$pendingEnrolmentId));
$otherCourseId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}courses WHERE id<>%d LIMIT 1",$originalCourse));
dzn_mas_assert($originalAssignment>0&&$pendingEnrolmentId>0&&$otherAssignmentId>0&&$otherCourseId>0,'identity refusal fixture requires current/cross-linked Teacher Assignments and another known Course');
$refusalCounts=static function()use($wpdb,$p,$pendingCase,$pendingLesson):array{return array(
    'evidence'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE case_id=%d",(int)$pendingCase->id)),
    'decisions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d",(int)$pendingCase->id)),
    'commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d",(int)$pendingCase->id)),
    'outcomes'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",$pendingLesson)),
    'case_state'=>(string)$wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}canonical_attendance_cases WHERE id=%d",(int)$pendingCase->id)),
    'case_version'=>(int)$wpdb->get_var($wpdb->prepare("SELECT case_version FROM {$p}canonical_attendance_cases WHERE id=%d",(int)$pendingCase->id)),
);};
wp_set_current_user(1);
$beforeRefusal=$refusalCounts();
$assertMutationRefused=static function(string $tag)use($intake,$pendingCase,$runSuffix):void{
    $rejected=false;
    try{$intake->reassess((int)$pendingCase->id,array('expected_case_version'=>(int)$pendingCase->case_version),'identity-refusal-'.$tag.'-'.$runSuffix);}
    catch(InvalidArgumentException$error){$rejected=$error->getMessage()==='canonical_attendance_integrity_conflict';}
    dzn_mas_assert($rejected,'actual attendance reassess command must refuse '.$tag.' at the write authority');
};
dzn_mas_assert($wpdb->update($p.'lessons',array('teacher_assignment_id'=>0),array('id'=>$pendingLesson))===1,'missing assignment refusal fixture update failed');
$missingAssignmentRejected=false;try{$reviewRead->resolveForCommand((int)$pendingCase->id);}catch(InvalidArgumentException$error){$missingAssignmentRejected=$error->getMessage()==='attendance_identity_unverified';}
dzn_mas_assert($missingAssignmentRejected,'server-side review command gate must refuse a missing current Teacher Assignment');
$assertMutationRefused('missing-assignment');
dzn_mas_assert($wpdb->update($p.'lessons',array('teacher_assignment_id'=>$otherAssignmentId),array('id'=>$pendingLesson))===1,'cross-linked assignment refusal fixture update failed');
$crossAssignmentRejected=false;try{$reviewRead->resolveForCommand((int)$pendingCase->id);}catch(InvalidArgumentException$error){$crossAssignmentRejected=$error->getMessage()==='attendance_identity_unverified';}
dzn_mas_assert($crossAssignmentRejected,'server-side review command gate must refuse a cross-linked Teacher Assignment');
$assertMutationRefused('cross-linked-assignment');
dzn_mas_assert($wpdb->update($p.'lessons',array('teacher_assignment_id'=>$originalAssignment),array('id'=>$pendingLesson))===1,'assignment refusal fixture restore failed');
// Change only the Lesson's Course to another known Course so the Enrolment root
// remains valid and the request reaches the new Course-match validator itself.
dzn_mas_assert($wpdb->update($p.'lessons',array('course_id'=>$otherCourseId),array('id'=>$pendingLesson))===1,'course mismatch refusal fixture update failed');
$courseRejected=false;try{$reviewRead->resolveForCommand((int)$pendingCase->id);}catch(InvalidArgumentException$error){$courseRejected=$error->getMessage()==='attendance_identity_unverified';}
dzn_mas_assert($courseRejected,'server-side review command gate must refuse a Lesson/Enrolment Course mismatch');
$assertMutationRefused('course-mismatch');
dzn_mas_assert($wpdb->update($p.'lessons',array('course_id'=>$originalCourse),array('id'=>$pendingLesson))===1,'course refusal fixture restore failed');
$afterRefusal=$refusalCounts();
dzn_mas_assert($beforeRefusal===$afterRefusal,'identity refusals must not write evidence, decisions, commands, outcomes or case state');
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
$meetFixture=function(array $chain,array $o,string $label,array $options=[]) use($workspace,$runSuffix,$bindSpaceReference):array{
    $now=gmdate('Y-m-d H:i:s');
    $includeStudent=(bool)($options['student']??true);
    $includeOrganizer=(bool)($options['organizer']??false);
    $teacherOffset=(int)($options['teacher_offset']??0);
    $studentOffset=(int)($options['student_offset']??60);
    $organizerOffset=(int)($options['organizer_offset']??0);
    $teacherLeaveOffset=(int)($options['teacher_leave_offset']??1400);
    $studentLeaveOffset=(int)($options['student_leave_offset']??1400);
    $organizerLeaveOffset=(int)($options['organizer_leave_offset']??1400);
    $teacherAccount='users/meet-'.$label.'-teacher-'.$runSuffix;
    $studentAccount='users/meet-'.$label.'-student-'.$runSuffix;
    $organizerAccount='users/meet-'.$label.'-organizer-'.$runSuffix;
    $spaceName='spaces/meet-'.$label.'-'.$runSuffix;
    $classroom=$workspace->insertClassroom(array(
        'uid'=>Identifier::uid(),'lesson_id'=>(int)$o['lesson_id'],'schedule_version_id'=>(int)$o['version_id'],
        'space_name'=>$spaceName,
        'booking_confirmation_id'=>null,'classroom_kind'=>'canonical_term_lesson',
        'teacher_id'=>(int)$o['teacher_id'],'student_id'=>(int)$o['student_id'],
        'teacher_email_digest'=>hash('sha256','meet-'.$label.'-teacher-email-'.$runSuffix),
        'student_email_digest'=>hash('sha256','meet-'.$label.'-student-email-'.$runSuffix),
        'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),'calendar_id'=>'primary',
        'classroom_state'=>'ready','active_slot'=>1,'recording_state'=>'disabled','cohost_state'=>'verified',
        'starts_at_utc'=>(string)$o['start'],'ends_at_utc'=>(string)$o['end'],'schedule_timezone'=>'UTC','version'=>1,
        'created_at'=>$now,'created_by'=>1,'updated_at'=>$now,'updated_by'=>1,
    ));
    $bindSpaceReference((int)$classroom,$spaceName,($options['space_binding']??true)?null:'',$options['reference_extra']??array());
    $recordName='conferenceRecords/meet-'.$label.'-'.$runSuffix;
    $workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>$classroom,'conference_record_name'=>$recordName,
        'space_name'=>$spaceName,'start_time'=>(string)$o['start'],'end_time'=>(string)$o['end'],
        'recording_expected'=>0,'confirmation_version'=>null,'discovered_at'=>$now,'created_at'=>$now,
    ));
    $startTs=strtotime((string)$o['start'].' UTC');
    $leaveTs=$startTs+1400;
    $teacherJoinTs=$startTs+$teacherOffset;
    $studentJoinTs=$startTs+$studentOffset;
    $organizerJoinTs=$startTs+$organizerOffset;
    $teacherLeaveTs=$startTs+$teacherLeaveOffset;
    $studentLeaveTs=$startTs+$studentLeaveOffset;
    $organizerLeaveTs=$startTs+$organizerLeaveOffset;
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
        $sessions[$organizerParticipant]=array(array('name'=>$organizerSession,'startTime'=>$rfc($organizerJoinTs),'endTime'=>$rfc($organizerLeaveTs)));
    }
    $participants[]=array('name'=>$teacherParticipant,'signedinUser'=>array('user'=>$teacherAccount,'displayName'=>'Synthetic Meet Teacher'));
    $sessions[$teacherParticipant]=array(array('name'=>$teacherSession,'startTime'=>$rfc($teacherJoinTs),'endTime'=>$rfc($teacherLeaveTs)));
    if($includeStudent){
        $participants[]=array('name'=>$studentParticipant,'signedinUser'=>array('user'=>$studentAccount,'displayName'=>'Synthetic Meet Student'));
        $sessions[$studentParticipant]=array(array('name'=>$studentSession,'startTime'=>$rfc($studentJoinTs),'endTime'=>$rfc($studentLeaveTs)));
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
        'classroom'=>$classroom,'record'=>$recordName,'space_name'=>$spaceName,
        'teacher_account'=>$teacherAccount,'student_account'=>$studentAccount,'organizer_account'=>$organizerAccount,
        'teacher_join_ts'=>$teacherJoinTs,'student_join_ts'=>$studentJoinTs,'organizer_join_ts'=>$organizerJoinTs,'leave_ts'=>$teacherLeaveTs,
        'teacher_join_db'=>GoogleWorkspaceClassroomRule::fromRfc3339($rfc($teacherJoinTs)),
        'leave_db'=>GoogleWorkspaceClassroomRule::fromRfc3339($rfc($teacherLeaveTs)),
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

// 5c. Late companion report after the organizer joined but nearest the Teacher arrival: timing
// alone must not bind the real Teacher as liaison or count anyone.
$clearLiaisonMappings();
$lateReportChain=$chain();
$lateReportOccurrence=$occurrence($lateReportChain,'meet-late-recorder-report',7200);
$lateReportStartTs=strtotime((string)$lateReportOccurrence['start'].' UTC');
$lateReportFixture=$meetFixture($lateReportChain,$lateReportOccurrence,'late-recorder-report',array(
    'organizer'=>true,'teacher_offset'=>120,'student_offset'=>240,'organizer_offset'=>0,
    'recorder_at'=>$lateReportStartTs+130,
));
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
$clearLiaisonMappings();
$mapLiaison('users/meet-positive-organizer-5e-'.$runSuffix,'positive-organizer-5e',$currentOrganizerBinding());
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
$clearLiaisonMappings();
$mapLiaison('users/meet-positive-organizer-5f-'.$runSuffix,'positive-organizer-5f',$currentOrganizerBinding());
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
$clearLiaisonMappings();
$mapLiaison('users/meet-positive-organizer-5g-'.$runSuffix,'positive-organizer-5g',$currentOrganizerBinding());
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
$clearLiaisonMappings();
$mapLiaison('users/meet-positive-organizer-5h-'.$runSuffix,'positive-organizer-5h',$currentOrganizerBinding());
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
    'case_id'=>10,'lesson_id'=>20,'schedule_version_id'=>30,'provider_code'=>'google_meet','participant_role'=>'attendee',
    'participant_identity_state'=>'unknown','verification_state'=>'unverified',
    'provider_account_digest'=>'acct','provider_session_digest'=>'session','provider_payload_digest'=>'payload',
    'provenance_digest'=>'prov','evidence_reference_digest'=>'evref','join_at_utc'=>'2026-01-01 00:00:00','leave_at_utc'=>'2026-01-01 00:20:00','observed_at'=>'2026-01-01 00:20:00',
);
$probeIntent=array(
    'provider_code'=>'google_meet','participant_role'=>'teacher','provider_account_digest'=>'acct','provider_session_digest'=>'session',
    'provider_payload_digest'=>'payload','provenance_digest'=>'prov','evidence_reference_digest'=>'evref',
    'participant_identity_state'=>'resolved','verification_state'=>'verified','resolved_teacher_id'=>101,'resolved_student_id'=>null,
    'join_at_utc'=>'2026-01-01 00:00:00','leave_at_utc'=>'2026-01-01 00:20:00','observed_at'=>'2026-01-01 00:20:00',
);
$probeCase=(object)array('id'=>10,'lesson_id'=>20,'schedule_version_id'=>30,'teacher_id'=>101,'student_id'=>202);
dzn_mas_assert($contextMethod->invoke($contextProbe,$probeExisting,$probeCase,$probeIntent)===true,'role-neutral context must match the same occurrence');
dzn_mas_assert($contextMethod->invoke($contextProbe,$probeExisting,(object)array('id'=>10,'lesson_id'=>20,'schedule_version_id'=>31,'teacher_id'=>101,'student_id'=>202),$probeIntent)===false,'cross-schedule role enrichment must be refused');
dzn_mas_assert($contextMethod->invoke($contextProbe,$probeExisting,(object)array('id'=>10,'lesson_id'=>21,'schedule_version_id'=>30,'teacher_id'=>101,'student_id'=>202),$probeIntent)===false,'cross-lesson role enrichment must be refused');
dzn_mas_assert($contextMethod->invoke($contextProbe,$probeExisting,(object)array('id'=>11,'lesson_id'=>20,'schedule_version_id'=>30,'teacher_id'=>101,'student_id'=>202),$probeIntent)===false,'cross-case role enrichment must be refused');
$changedReference=$probeIntent;$changedReference['evidence_reference_digest']='evref-changed';
dzn_mas_assert($contextMethod->invoke($contextProbe,$probeExisting,$probeCase,$changedReference)===false,'changed evidence reference role enrichment must be refused');
$enrichmentMethod=$contextReflection->getMethod('isAuthorizedMeetRoleEnrichment');$enrichmentMethod->setAccessible(true);
dzn_mas_assert($enrichmentMethod->invoke($contextProbe,$probeExisting,$probeCase,$probeIntent)===true,'the exact Meet attendee-to-verified-Teacher transition must be authorized');
$nonMeet=$probeIntent;$nonMeet['provider_code']='zoom';
dzn_mas_assert($enrichmentMethod->invoke($contextProbe,$probeExisting,$probeCase,$nonMeet)===false,'non-Meet role changes must keep conflict behavior');
$unverified=$probeIntent;$unverified['verification_state']='unverified';
dzn_mas_assert($enrichmentMethod->invoke($contextProbe,$probeExisting,$probeCase,$unverified)===false,'unverified role changes must keep conflict behavior');
$toAttendee=$probeIntent;$toAttendee['participant_role']='attendee';
dzn_mas_assert($enrichmentMethod->invoke($contextProbe,$probeExisting,$probeCase,$toAttendee)===false,'role downgrade to attendee must keep conflict behavior');
$wrongParticipant=$probeIntent;$wrongParticipant['resolved_teacher_id']=999;
dzn_mas_assert($enrichmentMethod->invoke($contextProbe,$probeExisting,$probeCase,$wrongParticipant)===false,'a verified role for another participant must keep conflict behavior');
$existingNonAttendee=$probeExisting;$existingNonAttendee->participant_role='teacher';
dzn_mas_assert($enrichmentMethod->invoke($contextProbe,$existingNonAttendee,$probeCase,$probeIntent)===false,'only an attendee base row may be enriched');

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


// 5i. Independently verified organizer identity converges; legacy row retirement is exact and truthful.
$clearLiaisonMappings();
$verifiedOrgChain=$chain();
$verifiedOrgOccurrence=$occurrence($verifiedOrgChain,'meet-verified-organizer',7200);
$verifiedOrgStartTs=strtotime((string)$verifiedOrgOccurrence['start'].' UTC');
$verifiedOrgFixture=$meetFixture($verifiedOrgChain,$verifiedOrgOccurrence,'verified-organizer',array(
    'organizer'=>true,'teacher_offset'=>0,'student_offset'=>60,'organizer_offset'=>0,'recorder_at'=>$verifiedOrgStartTs+5,
));
$legacyNow=gmdate('Y-m-d H:i:s');
$organizerDigest=CanonicalAttendanceIdempotency::evidence($verifiedOrgFixture['organizer_account']);
$organizerLegacyInsert=$wpdb->insert($p.'canonical_attendance_participant_mappings',array(
    'uid'=>Identifier::uid(),'provider_code'=>'google_meet','provider_account_digest'=>$organizerDigest,
    'participant_role'=>'liaison','participant_id'=>0,'state'=>'verified',
    'provenance_digest'=>hash('sha256','legacy-timing-organizer-'.$runSuffix),
    'evidence_reference_digest'=>hash('sha256','legacy-timing-organizer-evidence-'.$runSuffix),
    'verified_at'=>$legacyNow,'revoked_at'=>null,'mapping_version'=>1,
    'recorded_at'=>$legacyNow,'recorded_by'=>0,'updated_at'=>$legacyNow,'updated_by'=>0,
));
dzn_mas_assert($organizerLegacyInsert!==false,'legacy organizer liaison fixture row must insert');
$organizerLegacyId=(int)$wpdb->insert_id;
$verifiedOrganizerBinding=$currentOrganizerBinding();
$identity->record(array(
    'provider_code'=>'google_meet','participant_role'=>'liaison','participant_id'=>0,
    'provider_account_key'=>$verifiedOrgFixture['organizer_account'],'state'=>'verified',
    'provenance_reference'=>'operator-meet-liaison-verification:meet-runtime-verified-organizer-'.$runSuffix,
    'evidence_reference'=>(string)$verifiedOrganizerBinding['binding_reference'],
),dzn_mas_key('verified-organizer-liaison'));
$organizerMapping=$wpdb->get_row($wpdb->prepare(
    "SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",
    $organizerLegacyId
));
dzn_mas_assert($organizerMapping!==null&&(int)$organizerMapping->participant_id===0&&(int)$organizerMapping->recorded_by>0&&(int)$organizerMapping->mapping_version===2,'explicit operator organizer verification must upgrade a legacy recorded_by=0 row to independent trust');
dzn_mas_assert(hash_equals((string)$organizerMapping->evidence_reference_digest,CanonicalAttendanceIdempotency::evidence((string)$verifiedOrganizerBinding['binding_reference'])),'organizer liaison mapping must be bound to the current organizer connection identity');
$legacyLiaisonAccount='users/meet-legacy-liaison-'.$runSuffix;
$legacyInsert=$wpdb->insert($p.'canonical_attendance_participant_mappings',array(
    'uid'=>Identifier::uid(),'provider_code'=>'google_meet',
    'provider_account_digest'=>CanonicalAttendanceIdempotency::evidence($legacyLiaisonAccount),
    'participant_role'=>'liaison','participant_id'=>0,'state'=>'verified',
    'provenance_digest'=>hash('sha256','legacy-timing-liaison-'.$runSuffix),
    'evidence_reference_digest'=>hash('sha256','legacy-timing-evidence-'.$runSuffix),
    'verified_at'=>$legacyNow,'revoked_at'=>null,'mapping_version'=>1,
    'recorded_at'=>$legacyNow,'recorded_by'=>0,'updated_at'=>$legacyNow,'updated_by'=>0,
));
dzn_mas_assert($legacyInsert!==false,'legacy liaison fixture row must insert');
$legacyLiaisonId=(int)$wpdb->insert_id;
$verifiedOrgRecorder=new MeetAttendanceClaimService($workspace);
$verifiedOrgRecorder->record((int)$verifiedOrgFixture['classroom'],'teacher',(int)$verifiedOrgFixture['teacher_id'],(int)$verifiedOrgFixture['teacher_join_ts']);
$verifiedOrgRecorder->record((int)$verifiedOrgFixture['classroom'],'student',(int)$verifiedOrgFixture['student_id'],(int)$verifiedOrgFixture['student_join_ts']);
wp_set_current_user(0);
$verifiedOrgResult=$verifiedOrgFixture['service']->reconcileClassroom((int)$verifiedOrgFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($verifiedOrgResult['reconciled']??false)===true&&(int)($verifiedOrgResult['canonical_ingested']??0)===2,'verified organizer identity must converge and ingest both participants');
$verifiedOrgCase=$caseFor((int)$verifiedOrgOccurrence['lesson_id'],(int)$verifiedOrgOccurrence['version_id']);
dzn_mas_assert($verifiedOrgCase!==null&&(string)$verifiedOrgCase->state==='settled','verified organizer convergence must settle the class');
dzn_mas_assert($mappingRoles($verifiedOrgFixture,array($verifiedOrgFixture['teacher_account'],$verifiedOrgFixture['student_account']))===array('student','teacher'),'claim correlation must map teacher/student when the organizer is independently verified');
dzn_mas_assert($allMappingRoles(array($verifiedOrgFixture['organizer_account']))===array('liaison'),'organizer account must remain an independently verified liaison mapping');
$organizerAfter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",(int)$organizerMapping->id));
dzn_mas_assert($organizerAfter!==null&&(string)$organizerAfter->state==='verified'&&$organizerAfter->revoked_at===null&&(int)$organizerAfter->mapping_version===2&&(int)$organizerAfter->recorded_by>0,'legacy retirement must preserve the independently verified organizer row untouched');
$legacyAfter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",$legacyLiaisonId));
dzn_mas_assert($legacyAfter!==null&&(string)$legacyAfter->state==='revoked'&&$legacyAfter->revoked_at!==null&&(int)$legacyAfter->mapping_version===2&&(int)$legacyAfter->recorded_by===0,'legacy timing-derived liaison row must be retired by exact id/version');
$legacyAudit=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_classroom_events WHERE operation='attendance_liaison_revoked' AND command_digest=%s",hash('sha256','legacy-liaison-retire:'.$legacyLiaisonId.':1')));
dzn_mas_assert($legacyAudit!==null&&(string)$legacyAudit->reason_code==='legacy_liaison_attribution_retired','legacy retirement must record a truthful reason code');
dzn_mas_assert(!str_contains((string)$legacyAudit->provider_detail,'canonical Teacher or Student'),'legacy retirement detail must not claim canonical participant proof');
$verifiedOrgSessionStates=$sessionStatesFor((int)$verifiedOrgFixture['classroom']);
dzn_mas_assert($verifiedOrgSessionStates===array('liaison','verified_ingested','verified_ingested'),'verified organizer session is excluded while participants ingest');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved'",(int)$verifiedOrgFixture['classroom']))===0,'verified organizer convergence must clear the liaison-unresolved alert');
$clearLiaisonMappings();

// 5j. Failed recorder/liaison reads defer instead of masquerading as absence.
$clearLiaisonMappings();
$recorderReadFailChain=$chain();
$recorderReadFailOccurrence=$occurrence($recorderReadFailChain,'meet-recorder-read-failure',7200);
$recorderReadFailStart=strtotime((string)$recorderReadFailOccurrence['start'].' UTC');
$recorderReadFailFixture=$meetFixture($recorderReadFailChain,$recorderReadFailOccurrence,'recorder-read-failure',array(
    'organizer'=>true,'teacher_offset'=>0,'student_offset'=>60,'organizer_offset'=>0,'recorder_at'=>$recorderReadFailStart+5,
));
$recorderReadFailClaims=new MeetAttendanceClaimService($workspace);
$recorderReadFailClaims->record((int)$recorderReadFailFixture['classroom'],'teacher',(int)$recorderReadFailFixture['teacher_id'],(int)$recorderReadFailFixture['teacher_join_ts']);
$recorderReadFailClaims->record((int)$recorderReadFailFixture['classroom'],'student',(int)$recorderReadFailFixture['student_id'],(int)$recorderReadFailFixture['student_join_ts']);
$recorderHidden=$wpdb->query("RENAME TABLE {$p}meet_classroom_events TO {$p}meet_classroom_events_fault");
dzn_mas_assert($recorderHidden!==false,'recorder history table rename must succeed for fault injection');
try{
    wp_set_current_user(0);
    $recorderReadFailResult=$recorderReadFailFixture['service']->reconcileClassroom((int)$recorderReadFailFixture['classroom']);
    wp_set_current_user(1);
}finally{
    $recorderRestored=$wpdb->query("RENAME TABLE {$p}meet_classroom_events_fault TO {$p}meet_classroom_events");
    dzn_mas_assert($recorderRestored!==false,'recorder history table must be restored after fault injection');
}
dzn_mas_assert(($recorderReadFailResult['reconciled']??false)===true,'recorder read failure must not crash reconciliation');
dzn_mas_assert($allMappingRoles(array($recorderReadFailFixture['teacher_account'],$recorderReadFailFixture['student_account'],$recorderReadFailFixture['organizer_account']))===array(),'recorder read failure must defer claim binding and intake');
dzn_mas_assert($caseFor((int)$recorderReadFailOccurrence['lesson_id'],(int)$recorderReadFailOccurrence['version_id'])===null,'recorder read failure must not create a canonical case');
dzn_mas_assert($sessionStatesFor((int)$recorderReadFailFixture['classroom'])===array('liaison_unresolved','liaison_unresolved','liaison_unresolved'),'recorder read failure must mark sessions liaison_unresolved');
$recorderFailAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$recorderReadFailFixture['classroom']));
dzn_mas_assert($recorderFailAlert!==null&&(string)$recorderFailAlert->detail_code==='recorder_state_unavailable','recorder read failure must surface organizer-state unavailability');
dzn_mas_assert($openIntakeAlerts((int)$recorderReadFailFixture['classroom'])===0,'recorder read failure must not raise an intake-failed alert');

$clearLiaisonMappings();
$liaisonReadFailChain=$chain();
$liaisonReadFailOccurrence=$occurrence($liaisonReadFailChain,'meet-liaison-read-failure',7200);
$liaisonReadFailFixture=$meetFixture($liaisonReadFailChain,$liaisonReadFailOccurrence,'liaison-read-failure',array());
$liaisonReadFailClaims=new MeetAttendanceClaimService($workspace);
$liaisonReadFailClaims->record((int)$liaisonReadFailFixture['classroom'],'teacher',(int)$liaisonReadFailFixture['teacher_id'],(int)$liaisonReadFailFixture['teacher_join_ts']);
$liaisonReadFailClaims->record((int)$liaisonReadFailFixture['classroom'],'student',(int)$liaisonReadFailFixture['student_id'],(int)$liaisonReadFailFixture['student_join_ts']);
$liaisonHidden=$wpdb->query("RENAME TABLE {$p}canonical_attendance_participant_mappings TO {$p}canonical_attendance_participant_mappings_fault");
dzn_mas_assert($liaisonHidden!==false,'liaison mapping table rename must succeed for fault injection');
try{
    wp_set_current_user(0);
    $liaisonReadFailResult=$liaisonReadFailFixture['service']->reconcileClassroom((int)$liaisonReadFailFixture['classroom']);
    wp_set_current_user(1);
}finally{
    $liaisonRestored=$wpdb->query("RENAME TABLE {$p}canonical_attendance_participant_mappings_fault TO {$p}canonical_attendance_participant_mappings");
    dzn_mas_assert($liaisonRestored!==false,'liaison mapping table must be restored after fault injection');
}
dzn_mas_assert(($liaisonReadFailResult['reconciled']??true)===false&&!empty($liaisonReadFailResult['blocked'])&&(string)($liaisonReadFailResult['reason']??'')==='liaison_registry_unavailable','liaison registry read failure must return the explicit blocking result before claim/evidence work');
dzn_mas_assert((int)($liaisonReadFailResult['sessions']??0)===2,'liaison registry read failure must report the observed sessions without writing them');
dzn_mas_assert($allMappingRoles(array($liaisonReadFailFixture['teacher_account'],$liaisonReadFailFixture['student_account']))===array(),'liaison registry read failure must not bind claims or create participant mappings');
dzn_mas_assert($caseFor((int)$liaisonReadFailOccurrence['lesson_id'],(int)$liaisonReadFailOccurrence['version_id'])===null,'liaison registry read failure must not create a canonical case or evidence');
dzn_mas_assert($sessionStatesFor((int)$liaisonReadFailFixture['classroom'])===array('unverified','unverified'),'liaison registry read failure must leave upserted session states unchanged');
$liaisonFailAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$liaisonReadFailFixture['classroom']));
dzn_mas_assert($liaisonFailAlert!==null&&(string)$liaisonFailAlert->detail_code==='liaison_registry_unavailable','liaison registry read failure must surface organizer-state unavailability');
dzn_mas_assert($openIntakeAlerts((int)$liaisonReadFailFixture['classroom'])===0,'liaison registry read failure must not raise an intake-failed alert');

// 5k. Non-Meet, unverified and wrong-participant role changes keep ordinary conflict behavior.
$nonMeetChain=$chain();
$nonMeetOccurrence=$occurrence($nonMeetChain,'meet-nonmeet-role-change',7200);
$nonMeetAccount='acct-nonmeet-'.$runSuffix;
$nonMeetBase=array(
    'provider_code'=>'zoom','participant_role'=>'attendee','provider_account_key'=>$nonMeetAccount,
    'provider_session_key'=>'zoom-session-'.$runSuffix,'provider_event_key'=>'zoom-event-'.$runSuffix,
    'provider_payload_key'=>'zoom-payload-'.$runSuffix,'observed_at'=>(string)$nonMeetOccurrence['end'],
    'join_at_utc'=>(string)$nonMeetOccurrence['start'],'leave_at_utc'=>(string)$nonMeetOccurrence['end'],
    'provenance_reference'=>'zoom-prov-'.$runSuffix,'evidence_reference'=>'zoom-evidence-'.$runSuffix,
);
ProviderEvidenceSystemActor::run(function() use($intake,$nonMeetOccurrence,$nonMeetBase,$runSuffix){
    return $intake->ingestProviderEvidence((int)$nonMeetOccurrence['lesson_id'],(int)$nonMeetOccurrence['version_id'],$nonMeetBase,'dzn-mas-nonmeet-base-'.$runSuffix);
});
$nonMeetCase=$caseFor((int)$nonMeetOccurrence['lesson_id'],(int)$nonMeetOccurrence['version_id']);
dzn_mas_assert($nonMeetCase!==null,'non-Meet attendee fixture must create a case');
$identity->record(array(
    'provider_code'=>'zoom','participant_role'=>'teacher','participant_id'=>(int)$nonMeetOccurrence['teacher_id'],
    'provider_account_key'=>$nonMeetAccount,'state'=>'verified',
    'provenance_reference'=>'zoom-map-'.$runSuffix,'evidence_reference'=>'zoom-map-evidence-'.$runSuffix,
),dzn_mas_key('nonmeet-teacher-map'));
$nonMeetRoleChange=$nonMeetBase;$nonMeetRoleChange['participant_role']='teacher';
$nonMeetCaught=null;
try{
    ProviderEvidenceSystemActor::run(function() use($intake,$nonMeetOccurrence,$nonMeetRoleChange,$runSuffix){
        return $intake->ingestProviderEvidence((int)$nonMeetOccurrence['lesson_id'],(int)$nonMeetOccurrence['version_id'],$nonMeetRoleChange,'dzn-mas-nonmeet-role-'.$runSuffix);
    });
}catch(Throwable $error){$nonMeetCaught=$error;}
dzn_mas_assert($nonMeetCaught instanceof Throwable&&trim($nonMeetCaught->getMessage())==='Idempotency conflict','non-Meet role change must retain ordinary conflict behavior');
dzn_mas_assert($evidenceCount((int)$nonMeetCase->id)===1,'non-Meet role change must not append role-enriched evidence');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_conflicts WHERE case_id=%d",(int)$nonMeetCase->id))>=1,'non-Meet role change must record a conflict receipt');

$unverifiedChain=$chain();
$unverifiedOccurrence=$occurrence($unverifiedChain,'meet-unverified-role-change',7200);
$unverifiedAccount='users/meet-unverified-role-'.$runSuffix;
$unverifiedBase=array(
    'provider_code'=>'google_meet','participant_role'=>'attendee','provider_account_key'=>$unverifiedAccount,
    'provider_session_key'=>'meet-unverified-session-'.$runSuffix,'provider_event_key'=>'meet-unverified-event-'.$runSuffix,
    'provider_payload_key'=>'meet-unverified-payload-'.$runSuffix,'observed_at'=>(string)$unverifiedOccurrence['end'],
    'join_at_utc'=>(string)$unverifiedOccurrence['start'],'leave_at_utc'=>(string)$unverifiedOccurrence['end'],
    'provenance_reference'=>'meet-unverified-prov-'.$runSuffix,'evidence_reference'=>'meet-unverified-evidence-'.$runSuffix,
);
ProviderEvidenceSystemActor::run(function() use($intake,$unverifiedOccurrence,$unverifiedBase,$runSuffix){
    return $intake->ingestProviderEvidence((int)$unverifiedOccurrence['lesson_id'],(int)$unverifiedOccurrence['version_id'],$unverifiedBase,'dzn-mas-unverified-base-'.$runSuffix);
});
$unverifiedCase=$caseFor((int)$unverifiedOccurrence['lesson_id'],(int)$unverifiedOccurrence['version_id']);
dzn_mas_assert($unverifiedCase!==null,'unverified Meet attendee fixture must create a case');
$unverifiedRoleChange=$unverifiedBase;$unverifiedRoleChange['participant_role']='teacher';
$unverifiedCaught=null;
try{
    ProviderEvidenceSystemActor::run(function() use($intake,$unverifiedOccurrence,$unverifiedRoleChange,$runSuffix){
        return $intake->ingestProviderEvidence((int)$unverifiedOccurrence['lesson_id'],(int)$unverifiedOccurrence['version_id'],$unverifiedRoleChange,'dzn-mas-unverified-role-'.$runSuffix);
    });
}catch(Throwable $error){$unverifiedCaught=$error;}
dzn_mas_assert($unverifiedCaught instanceof Throwable&&trim($unverifiedCaught->getMessage())==='Idempotency conflict','unverified Meet role change must retain conflict behavior');
dzn_mas_assert($evidenceCount((int)$unverifiedCase->id)===1,'unverified Meet role change must not append role-enriched evidence');

$wrongParticipantChain=$chain();
$wrongParticipantOccurrence=$occurrence($wrongParticipantChain,'meet-wrong-participant-role',7200);
$wrongParticipantAccount='users/meet-wrong-participant-'.$runSuffix;
$identity->record(array(
    'provider_code'=>'google_meet','participant_role'=>'teacher','participant_id'=>(int)$meetChain['teacher_id'],
    'provider_account_key'=>$wrongParticipantAccount,'state'=>'verified',
    'provenance_reference'=>'meet-wrong-participant-'.$runSuffix,'evidence_reference'=>'meet-wrong-participant-evidence-'.$runSuffix,
),dzn_mas_key('wrong-participant-map'));
$wrongParticipantBase=array(
    'provider_code'=>'google_meet','participant_role'=>'attendee','provider_account_key'=>$wrongParticipantAccount,
    'provider_session_key'=>'meet-wrong-participant-session-'.$runSuffix,'provider_event_key'=>'meet-wrong-participant-event-'.$runSuffix,
    'provider_payload_key'=>'meet-wrong-participant-payload-'.$runSuffix,'observed_at'=>(string)$wrongParticipantOccurrence['end'],
    'join_at_utc'=>(string)$wrongParticipantOccurrence['start'],'leave_at_utc'=>(string)$wrongParticipantOccurrence['end'],
    'provenance_reference'=>'meet-wrong-participant-prov-'.$runSuffix,'evidence_reference'=>'meet-wrong-participant-ev-'.$runSuffix,
);
ProviderEvidenceSystemActor::run(function() use($intake,$wrongParticipantOccurrence,$wrongParticipantBase,$runSuffix){
    return $intake->ingestProviderEvidence((int)$wrongParticipantOccurrence['lesson_id'],(int)$wrongParticipantOccurrence['version_id'],$wrongParticipantBase,'dzn-mas-wrong-base-'.$runSuffix);
});
$wrongParticipantCase=$caseFor((int)$wrongParticipantOccurrence['lesson_id'],(int)$wrongParticipantOccurrence['version_id']);
dzn_mas_assert($wrongParticipantCase!==null,'wrong-participant fixture must create a case');
$wrongParticipantRole=$wrongParticipantBase;$wrongParticipantRole['participant_role']='teacher';
$wrongParticipantCaught=null;
try{
    ProviderEvidenceSystemActor::run(function() use($intake,$wrongParticipantOccurrence,$wrongParticipantRole,$runSuffix){
        return $intake->ingestProviderEvidence((int)$wrongParticipantOccurrence['lesson_id'],(int)$wrongParticipantOccurrence['version_id'],$wrongParticipantRole,'dzn-mas-wrong-role-'.$runSuffix);
    });
}catch(Throwable $error){$wrongParticipantCaught=$error;}
dzn_mas_assert($wrongParticipantCaught instanceof Throwable&&trim($wrongParticipantCaught->getMessage())==='Idempotency conflict','a verified role for another teacher must retain conflict behavior');
dzn_mas_assert($evidenceCount((int)$wrongParticipantCase->id)===1,'wrong-participant role change must not append role-enriched evidence');


// 5l. Current-authority binding: stale organizer identity and participant conflict refuse the gate.
$clearLiaisonMappings();
$staleBinding=$currentOrganizerBinding();
$staleOrgChain=$chain();
$staleOrgOccurrence=$occurrence($staleOrgChain,'meet-stale-organizer-binding',7200);
$staleOrgStart=strtotime((string)$staleOrgOccurrence['start'].' UTC');
$staleOrgFixture=$meetFixture($staleOrgChain,$staleOrgOccurrence,'stale-organizer-binding',array(
    'organizer'=>true,'teacher_offset'=>0,'student_offset'=>60,'organizer_offset'=>0,'recorder_at'=>$staleOrgStart+5,
));
$identity->record(array(
    'provider_code'=>'google_meet','participant_role'=>'liaison','participant_id'=>0,
    'provider_account_key'=>$staleOrgFixture['organizer_account'],'state'=>'verified',
    'provenance_reference'=>'operator-meet-liaison-verification:stale-'.$runSuffix,
    'evidence_reference'=>(string)$staleBinding['binding_reference'],
),dzn_mas_key('stale-organizer-liaison'));
$staleClaims=new MeetAttendanceClaimService($workspace);
$staleClaims->record((int)$staleOrgFixture['classroom'],'teacher',(int)$staleOrgFixture['teacher_id'],(int)$staleOrgFixture['teacher_join_ts']);
$staleClaims->record((int)$staleOrgFixture['classroom'],'student',(int)$staleOrgFixture['student_id'],(int)$staleOrgFixture['student_join_ts']);
$originalConnection=$wpdb->get_row("SELECT * FROM {$p}meet_workspace_connections WHERE active_slot=1 AND connection_state IN ('connected','refresh_failed') ORDER BY id DESC LIMIT 1");
dzn_mas_assert($originalConnection!==null,'active organizer connection fixture required');
$staleReconcile=null;
try{
    $changed=$wpdb->update($p.'meet_workspace_connections',array(
        'uid'=>Identifier::uid(),
        'identity_digest'=>hash('sha256','meet-settlement-runtime-organizer-replaced-'.$runSuffix),
    ),array('id'=>(int)$originalConnection->id));
    dzn_mas_assert($changed===1,'organizer identity replacement fixture must update active connection');
    wp_set_current_user(0);
    $staleReconcile=$staleOrgFixture['service']->reconcileClassroom((int)$staleOrgFixture['classroom']);
    wp_set_current_user(1);
}finally{
    $restored=$wpdb->update($p.'meet_workspace_connections',array(
        'uid'=>(string)$originalConnection->uid,
        'identity_digest'=>(string)$originalConnection->identity_digest,
    ),array('id'=>(int)$originalConnection->id));
    dzn_mas_assert($restored===1,'active organizer connection fixture must be restored');
}
dzn_mas_assert(($staleReconcile['reconciled']??false)===true,'stale organizer binding reconciliation must exit cleanly deferred');
dzn_mas_assert($caseFor((int)$staleOrgOccurrence['lesson_id'],(int)$staleOrgOccurrence['version_id'])===null,'stale organizer binding must not create a canonical case');
dzn_mas_assert($mappingRoles($staleOrgFixture,array($staleOrgFixture['teacher_account'],$staleOrgFixture['student_account']))===array(),'stale organizer binding must defer portal claim binding');
dzn_mas_assert($sessionStatesFor((int)$staleOrgFixture['classroom'])===array('liaison_unresolved','liaison_unresolved','liaison_unresolved'),'stale organizer binding must mark every session liaison_unresolved');
$staleAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$staleOrgFixture['classroom']));
dzn_mas_assert($staleAlert!==null&&(string)$staleAlert->detail_code==='organizer_binding_stale','stale organizer binding must surface organizer_binding_stale');

$clearLiaisonMappings();
$conflictBinding=$currentOrganizerBinding();
$conflictOrgChain=$chain();
$conflictOrgOccurrence=$occurrence($conflictOrgChain,'meet-organizer-participant-conflict',7200);
$conflictOrgStart=strtotime((string)$conflictOrgOccurrence['start'].' UTC');
$conflictOrgFixture=$meetFixture($conflictOrgChain,$conflictOrgOccurrence,'organizer-participant-conflict',array(
    'organizer'=>true,'teacher_offset'=>0,'student_offset'=>60,'organizer_offset'=>0,'recorder_at'=>$conflictOrgStart+5,
));
$identity->record(array(
    'provider_code'=>'google_meet','participant_role'=>'liaison','participant_id'=>0,
    'provider_account_key'=>$conflictOrgFixture['organizer_account'],'state'=>'verified',
    'provenance_reference'=>'operator-meet-liaison-verification:conflict-'.$runSuffix,
    'evidence_reference'=>(string)$conflictBinding['binding_reference'],
),dzn_mas_key('conflict-organizer-liaison'));
$identity->record(array(
    'provider_code'=>'google_meet','participant_role'=>'teacher','participant_id'=>(int)$conflictOrgFixture['teacher_id'],
    'provider_account_key'=>$conflictOrgFixture['organizer_account'],'state'=>'verified',
    'provenance_reference'=>'meet-conflict-participant-'.$runSuffix,
    'evidence_reference'=>'meet-conflict-participant-evidence-'.$runSuffix,
),dzn_mas_key('conflict-organizer-teacher'));
$conflictClaims=new MeetAttendanceClaimService($workspace);
$conflictClaims->record((int)$conflictOrgFixture['classroom'],'teacher',(int)$conflictOrgFixture['teacher_id'],(int)$conflictOrgFixture['teacher_join_ts']);
$conflictClaims->record((int)$conflictOrgFixture['classroom'],'student',(int)$conflictOrgFixture['student_id'],(int)$conflictOrgFixture['student_join_ts']);
$conflictAuthority=(new MeetOrganizerAuthority($workspace))->resolveAuthority();
dzn_mas_assert(!empty($conflictAuthority['defer'])&&(string)$conflictAuthority['reason']==='organizer_liaison_participant_conflict','a liaison digest bound as Teacher/Student must fail organizer authority');
wp_set_current_user(0);
$conflictResult=$conflictOrgFixture['service']->reconcileClassroom((int)$conflictOrgFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($conflictResult['reconciled']??false)===true,'participant/liaison conflict reconciliation must exit cleanly deferred');
dzn_mas_assert($caseFor((int)$conflictOrgOccurrence['lesson_id'],(int)$conflictOrgOccurrence['version_id'])===null,'participant/liaison conflict must not create a canonical case');
dzn_mas_assert($mappingRoles($conflictOrgFixture,array($conflictOrgFixture['teacher_account'],$conflictOrgFixture['student_account']))===array(),'participant/liaison conflict must defer portal claim binding');
$conflictAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$conflictOrgFixture['classroom']));
dzn_mas_assert($conflictAlert!==null&&(string)$conflictAlert->detail_code==='organizer_liaison_participant_conflict','participant/liaison conflict must surface organizer_liaison_participant_conflict');

$clearLiaisonMappings();
$ambBinding=$currentOrganizerBinding();
$identity->record(array(
    'provider_code'=>'google_meet','participant_role'=>'liaison','participant_id'=>0,
    'provider_account_key'=>'users/meet-ambiguous-a-'.$runSuffix,'state'=>'verified',
    'provenance_reference'=>'operator-meet-liaison-verification:ambiguous-a-'.$runSuffix,
    'evidence_reference'=>(string)$ambBinding['binding_reference'],
),dzn_mas_key('ambiguous-a-liaison'));
$identity->record(array(
    'provider_code'=>'google_meet','participant_role'=>'liaison','participant_id'=>0,
    'provider_account_key'=>'users/meet-ambiguous-b-'.$runSuffix,'state'=>'verified',
    'provenance_reference'=>'operator-meet-liaison-verification:ambiguous-b-'.$runSuffix,
    'evidence_reference'=>(string)$ambBinding['binding_reference'],
),dzn_mas_key('ambiguous-b-liaison'));
$ambiguousAuthority=(new MeetOrganizerAuthority($workspace))->resolveAuthority();
dzn_mas_assert(!empty($ambiguousAuthority['defer'])&&(string)$ambiguousAuthority['reason']==='organizer_liaison_ambiguous','two current-authority liaison accounts must be refused as ambiguous');
$clearLiaisonMappings();

// 5m. Atomic legacy retirement: failed audit rolls back the revocation and blocks claims/evidence;
// retrying after the audit failure is removed commits the retirement with its audit.
$clearLiaisonMappings();
$retireFailChain=$chain();
$retireFailOccurrence=$occurrence($retireFailChain,'meet-legacy-retirement-failure',7200);
$retireFailStart=strtotime((string)$retireFailOccurrence['start'].' UTC');
$retireFailFixture=$meetFixture($retireFailChain,$retireFailOccurrence,'legacy-retirement-failure',array(
    'organizer'=>true,'teacher_offset'=>0,'student_offset'=>60,'organizer_offset'=>0,'recorder_at'=>$retireFailStart+5,
));
$retireFailClaims=new MeetAttendanceClaimService($workspace);
$retireFailClaims->record((int)$retireFailFixture['classroom'],'teacher',(int)$retireFailFixture['teacher_id'],(int)$retireFailFixture['teacher_join_ts']);
$retireFailClaims->record((int)$retireFailFixture['classroom'],'student',(int)$retireFailFixture['student_id'],(int)$retireFailFixture['student_join_ts']);
$retireFailLegacyAccount='users/meet-legacy-retire-fail-'.$runSuffix;
$retireFailNow=gmdate('Y-m-d H:i:s');
$retireFailInsert=$wpdb->insert($p.'canonical_attendance_participant_mappings',array(
    'uid'=>Identifier::uid(),'provider_code'=>'google_meet',
    'provider_account_digest'=>CanonicalAttendanceIdempotency::evidence($retireFailLegacyAccount),
    'participant_role'=>'liaison','participant_id'=>0,'state'=>'verified',
    'provenance_digest'=>hash('sha256','legacy-retire-fail-'.$runSuffix),
    'evidence_reference_digest'=>hash('sha256','legacy-retire-evidence-'.$runSuffix),
    'verified_at'=>$retireFailNow,'revoked_at'=>null,'mapping_version'=>1,
    'recorded_at'=>$retireFailNow,'recorded_by'=>0,'updated_at'=>$retireFailNow,'updated_by'=>0,
));
dzn_mas_assert($retireFailInsert!==false,'legacy retirement failure fixture must insert');
$retireFailLegacyId=(int)$wpdb->insert_id;
$retireFailTrigger='dzn_liaison_retire_fail_'.substr($runSuffix,0,8);
$wpdb->query("DROP TRIGGER IF EXISTS `{$retireFailTrigger}`");
$retireFailTriggerSql="CREATE TRIGGER `{$retireFailTrigger}` BEFORE INSERT ON {$p}meet_classroom_events FOR EACH ROW BEGIN IF NEW.operation='attendance_liaison_revoked' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated_liaison_audit_failure'; END IF; END";
dzn_mas_assert($wpdb->query($retireFailTriggerSql)!==false,'legacy retirement audit failure trigger must be created');
$retireFailResult=null;
try{
    wp_set_current_user(0);
    $retireFailResult=$retireFailFixture['service']->reconcileClassroom((int)$retireFailFixture['classroom']);
    wp_set_current_user(1);
}finally{
    $wpdb->query("DROP TRIGGER IF EXISTS `{$retireFailTrigger}`");
}
$retireFailRowAfter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",$retireFailLegacyId));
dzn_mas_assert(!empty($retireFailResult['blocked'])&&($retireFailResult['reconciled']??true)===false&&(string)($retireFailResult['reason']??'')==='legacy_liaison_retirement_failed','failed retirement audit must return an explicit blocking result');
dzn_mas_assert($retireFailRowAfter!==null&&(string)$retireFailRowAfter->state==='verified'&&(int)$retireFailRowAfter->mapping_version===1&&$retireFailRowAfter->revoked_at===null,'failed retirement audit must roll back the revocation update');
dzn_mas_assert($caseFor((int)$retireFailOccurrence['lesson_id'],(int)$retireFailOccurrence['version_id'])===null,'failed retirement audit must not create a canonical case');
dzn_mas_assert($mappingRoles($retireFailFixture,array($retireFailFixture['teacher_account'],$retireFailFixture['student_account']))===array(),'failed retirement audit must not bind portal claims');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_classroom_events WHERE operation='attendance_liaison_revoked' AND payload_digest=%s",hash('sha256',CanonicalAttendanceIdempotency::evidence($retireFailLegacyAccount))))===0,'failed retirement audit must not leave an audit event');
$retireFailAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$retireFailFixture['classroom']));
dzn_mas_assert($retireFailAlert!==null&&(string)$retireFailAlert->detail_code==='legacy_liaison_retirement_failed','failed retirement audit must surface the blocking alert');
$retireRetryResult=$retireFailFixture['service']->reconcileClassroom((int)$retireFailFixture['classroom']);
$retireRetryRow=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",$retireFailLegacyId));
$retireRetryAudit=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_classroom_events WHERE operation='attendance_liaison_revoked' AND command_digest=%s",hash('sha256','legacy-liaison-retire:'.$retireFailLegacyId.':1')));
dzn_mas_assert(($retireRetryResult['reconciled']??false)===true,'retried reconciliation after audit failure must proceed safely');
dzn_mas_assert($retireRetryRow!==null&&(string)$retireRetryRow->state==='revoked'&&(int)$retireRetryRow->mapping_version===2,'retried retirement must revoke the exact legacy row');
dzn_mas_assert($retireRetryAudit!==null&&(string)$retireRetryAudit->reason_code==='legacy_liaison_attribution_retired','retried retirement must commit its truthful audit event');
dzn_mas_assert($caseFor((int)$retireFailOccurrence['lesson_id'],(int)$retireFailOccurrence['version_id'])===null,'retried retirement without current organizer liaison must remain deferred');
$clearLiaisonMappings();

// 5n. Intro guard/assessment race: revocation after the single state decision must not allow the
// organizer to count as a participant.
$clearLiaisonMappings();
$raceBinding=$currentOrganizerBinding();
$raceChain=$chain();
$raceTeacherId=(int)$raceChain['teacher_id'];
$raceStudentId=(int)$raceChain['student_id'];
$raceNow=gmdate('Y-m-d H:i:s');
$raceCourseId=(int)($fixture['sources'][0]['course_id']??0);
$raceInstrumentId=(int)$wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d",$raceCourseId));
dzn_mas_assert($raceCourseId>0&&$raceInstrumentId>0,'booking race fixture course/instrument required');
$raceRequestUid=Identifier::uid();
$raceRequestInsert=$wpdb->insert($p.'booking_requests',array(
    'uid'=>$raceRequestUid,'reference_code'=>null,'student_id'=>$raceStudentId,'requested_instrument_id'=>$raceInstrumentId,
    'selected_intro_course_id'=>$raceCourseId,'lifecycle_status'=>'closed','resolution_state'=>'teacher_confirmed',
    'retention_due_at'=>gmdate('Y-m-d H:i:s',time()+86400),'version'=>1,'created_at'=>$raceNow,'updated_at'=>$raceNow,'created_by'=>1,'updated_by'=>1,
));
dzn_mas_assert($raceRequestInsert===1,'booking race request fixture must insert');
$raceRequestId=(int)$wpdb->insert_id;
$raceRequestedTimeId=(int)$wpdb->get_var("SELECT COALESCE(MAX(requested_time_id),0)+1 FROM {$p}booking_request_teacher_deliveries");
$raceDeliveryInsert=$wpdb->insert($p.'booking_request_teacher_deliveries',array(
    'uid'=>Identifier::uid(),'booking_request_id'=>$raceRequestId,'requested_time_id'=>$raceRequestedTimeId,
    'teacher_id'=>$raceTeacherId,'state'=>'confirmed','match_strength'=>'manual',
    'created_at'=>$raceNow,'updated_at'=>$raceNow,'responded_at'=>$raceNow,
));
dzn_mas_assert($raceDeliveryInsert===1,'booking race delivery fixture must insert');
$raceDeliveryId=(int)$wpdb->insert_id;
$raceStartTs=time()-7200;$raceEndTs=$raceStartTs+1800;
$raceStart=gmdate('Y-m-d H:i:s',$raceStartTs);$raceEnd=gmdate('Y-m-d H:i:s',$raceEndTs);
$raceConfirmationInsert=$wpdb->insert($p.'booking_request_confirmations',array(
    'uid'=>Identifier::uid(),'delivery_id'=>$raceDeliveryId,'booking_request_id'=>$raceRequestId,
    'requested_time_id'=>$raceRequestedTimeId,'teacher_id'=>$raceTeacherId,'connection_id'=>0,
    'state'=>'confirmed','version'=>1,'starts_at_utc'=>$raceStart,'ends_at_utc'=>$raceEnd,
    'schedule_timezone'=>'UTC','local_wall_date'=>gmdate('Y-m-d',$raceStartTs),'local_wall_time'=>gmdate('H:i:s',$raceStartTs),
    'provider_code'=>'google_calendar','provider_event_digest'=>null,'failure_reason_code'=>null,
    'attempt_count'=>0,'next_attempt_at'=>null,'confirmed_at'=>$raceNow,
    'created_at'=>$raceNow,'created_by'=>1,'updated_at'=>$raceNow,'updated_by'=>1,
));
dzn_mas_assert($raceConfirmationInsert===1,'booking race confirmation fixture must insert');
$raceConfirmationId=(int)$wpdb->insert_id;
$raceSpaceName='spaces/meet-intro-race-'.$runSuffix;
$raceClassroom=$workspace->insertClassroom(array(
    'uid'=>Identifier::uid(),'lesson_id'=>null,'schedule_version_id'=>null,'booking_confirmation_id'=>$raceConfirmationId,
    'space_name'=>$raceSpaceName,
    'classroom_kind'=>'booking_confirmation','teacher_id'=>$raceTeacherId,'student_id'=>$raceStudentId,
    'teacher_email_digest'=>hash('sha256','intro-race-teacher-'.$runSuffix),'student_email_digest'=>hash('sha256','intro-race-student-'.$runSuffix),
    'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),'calendar_id'=>'primary',
    'classroom_state'=>'ready','active_slot'=>1,'recording_state'=>'disabled','cohost_state'=>'ready',
    'starts_at_utc'=>$raceStart,'ends_at_utc'=>$raceEnd,'schedule_timezone'=>'UTC','version'=>1,
    'created_at'=>$raceNow,'created_by'=>1,'updated_at'=>$raceNow,'updated_by'=>1,
));
$bindSpaceReference((int)$raceClassroom,$raceSpaceName);
$raceRecord=$workspace->insertConferenceRecord(array(
    'uid'=>Identifier::uid(),'classroom_id'=>$raceClassroom,'conference_record_name'=>'conferenceRecords/meet-intro-race-'.$runSuffix,
    'space_name'=>$raceSpaceName,'start_time'=>$raceStart,'end_time'=>$raceEnd,'recording_expected'=>0,
    'confirmation_version'=>1,'discovered_at'=>$raceNow,'created_at'=>$raceNow,
));
$raceOrganizerAccount='users/meet-intro-race-organizer-'.$runSuffix;
$raceOrganizerDigest=CanonicalAttendanceIdempotency::evidence($raceOrganizerAccount);
$raceTeacherAccount='users/meet-intro-race-teacher-'.$runSuffix;
$raceSessions=$wpdb->insert($p.'meet_participant_sessions',array(
    'uid'=>Identifier::uid(),'classroom_id'=>$raceClassroom,'conference_record_id'=>$raceRecord,
    'participant_name'=>'participants/intro-race-organizer-'.$runSuffix,'participant_type'=>'signedin',
    'participant_account_digest'=>$raceOrganizerDigest,'participant_session_name'=>'sessions/intro-race-organizer-'.$runSuffix,
    'join_at_utc'=>$raceStart,'leave_at_utc'=>$raceEnd,'observed_at'=>$raceNow,
    'mapped_role'=>null,'mapped_participant_id'=>null,'mapping_state'=>'unverified','created_at'=>$raceNow,
));
dzn_mas_assert($raceSessions===1,'intro race organizer session fixture must insert');
$raceTeacherSession=$wpdb->insert($p.'meet_participant_sessions',array(
    'uid'=>Identifier::uid(),'classroom_id'=>$raceClassroom,'conference_record_id'=>$raceRecord,
    'participant_name'=>'participants/intro-race-teacher-'.$runSuffix,'participant_type'=>'signedin',
    'participant_account_digest'=>CanonicalAttendanceIdempotency::evidence($raceTeacherAccount),
    'participant_session_name'=>'sessions/intro-race-teacher-'.$runSuffix,
    'join_at_utc'=>$raceStart,'leave_at_utc'=>$raceEnd,'observed_at'=>$raceNow,
    'mapped_role'=>null,'mapped_participant_id'=>null,'mapping_state'=>'unverified','created_at'=>$raceNow,
));
dzn_mas_assert($raceTeacherSession===1,'intro race teacher session fixture must insert');
$mapLiaison($raceOrganizerAccount,'intro-race-organizer',$raceBinding);
$raceMappingId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND participant_role='liaison' AND provider_account_digest=%s AND recorded_by>0 ORDER BY id DESC LIMIT 1",$raceOrganizerDigest));
dzn_mas_assert($raceMappingId>0,'intro race organizer liaison mapping must exist');
$raceRevoked=false;
$raceHook=function(int $classroomId,array $state) use(&$raceRevoked,$raceClassroom,$raceMappingId,$identity,$runSuffix):void{
    if($classroomId!==(int)$raceClassroom||$raceRevoked)return;
    $raceRevoked=true;
    $identity->revokeLiaison($raceMappingId,'google_meet','intro-race-revocation-'.$runSuffix,dzn_mas_key('intro-race-revoke'));
};
add_action('dzn_meet_intro_organizer_state_resolved',$raceHook,10,2);
try{
    wp_set_current_user(1);
    $raceResult=(new MeetIntroAttendanceService())->settleClassroom($raceClassroom,gmdate('Y-m-d H:i:s'));
}finally{
    remove_action('dzn_meet_intro_organizer_state_resolved',$raceHook,10);
}
dzn_mas_assert($raceRevoked===true,'intro organizer race hook must revoke the liaison between guard and assessment');
dzn_mas_assert(($raceResult['state']??'')==='not_eligible'&&(int)($raceResult['assessment']['participants']??0)===1&&(int)($raceResult['assessment']['session_count']??0)===2,'revocation before assessment must keep using the captured organizer exclusion map');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d",$raceRequestId))===0,'revocation before assessment must not record a false delivered outcome');
$raceMappingAfter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",$raceMappingId));
dzn_mas_assert($raceMappingAfter!==null&&(string)$raceMappingAfter->state==='revoked','intro race revocation must persist');
$clearLiaisonMappings();

// 5o. Actual WP-CLI operator commands: strict target validation/no writes on invalid ids, explicit
// evidence audit on successful revocation, and organizer mapping bound to current authority.
$wpCli='/usr/local/bin/wp';
dzn_mas_assert(is_file($wpCli),'WP-CLI binary required for operator CLI proof');
$cliEnv=getenv();$cliEnv=is_array($cliEnv)?$cliEnv:array();
$cliEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
$runMeetCli=static function(array $arguments) use($wpCli,$cliEnv):array{
    $pipes=array();
    $command=array_merge(array(PHP_BINARY,$wpCli,'--path='.rtrim(ABSPATH,'/'),'--allow-root'),$arguments);
    $process=proc_open($command,array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,$cliEnv);
    if(!is_resource($process))throw new RuntimeException('Meet CLI subprocess failed to start');
    fclose($pipes[0]);
    $stdout=(string)stream_get_contents($pipes[1]);$stderr=(string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    return array('code'=>proc_close($process),'stdout'=>$stdout,'stderr'=>$stderr);
};
$clearLiaisonMappings();
$cliBinding=$currentOrganizerBinding();
$cliOrganizerAccount='users/meet-cli-organizer-'.$runSuffix;
$cliTeacherAccount='users/meet-cli-teacher-'.$runSuffix;
$cliStudentAccount='users/meet-cli-student-'.$runSuffix;
$cliOtherAccount='users/meet-cli-other-provider-'.$runSuffix;
$cliMapResult=$runMeetCli(array('dzn-meet','map_liaison','--account_key='.$cliOrganizerAccount,'--evidence_reference=cli-organizer-verification-'.$runSuffix,'--user=1'));
dzn_mas_assert((int)$cliMapResult['code']===0,'map_liaison CLI must record a verified current-authority liaison');
$cliOrganizerDigest=CanonicalAttendanceIdempotency::evidence($cliOrganizerAccount);
$cliOrganizerMapping=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND participant_role='liaison' AND provider_account_digest=%s AND recorded_by>0 ORDER BY id DESC LIMIT 1",$cliOrganizerDigest));
dzn_mas_assert($cliOrganizerMapping!==null&&(int)$cliOrganizerMapping->recorded_by===1&&hash_equals((string)$cliOrganizerMapping->evidence_reference_digest,CanonicalAttendanceIdempotency::evidence((string)$cliBinding['binding_reference'])),'map_liaison CLI must bind the mapping to the current organizer authority');
$cliOrganizerMappingId=(int)$cliOrganizerMapping->id;
$identity->record(array(
    'provider_code'=>'google_meet','participant_role'=>'teacher','participant_id'=>(int)$meetOccurrence['teacher_id'],
    'provider_account_key'=>$cliTeacherAccount,'state'=>'verified',
    'provenance_reference'=>'meet-cli-teacher-'.$runSuffix,'evidence_reference'=>'meet-cli-teacher-evidence-'.$runSuffix,
),dzn_mas_key('cli-teacher-map'));
$identity->record(array(
    'provider_code'=>'google_meet','participant_role'=>'student','participant_id'=>(int)$meetOccurrence['student_id'],
    'provider_account_key'=>$cliStudentAccount,'state'=>'verified',
    'provenance_reference'=>'meet-cli-student-'.$runSuffix,'evidence_reference'=>'meet-cli-student-evidence-'.$runSuffix,
),dzn_mas_key('cli-student-map'));
$identity->record(array(
    'provider_code'=>'zoom','participant_role'=>'liaison','participant_id'=>0,
    'provider_account_key'=>$cliOtherAccount,'state'=>'verified',
    'provenance_reference'=>'meet-cli-other-'.$runSuffix,'evidence_reference'=>'meet-cli-other-evidence-'.$runSuffix,
),dzn_mas_key('cli-other-map'));
$cliFindMapping=static function(string $provider,string $account,string $role) use($wpdb,$p):int{
    return (int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_attendance_participant_mappings WHERE provider_code=%s AND provider_account_digest=%s AND participant_role=%s ORDER BY id DESC LIMIT 1",$provider,CanonicalAttendanceIdempotency::evidence($account),$role));
};
$cliTeacherMappingId=$cliFindMapping('google_meet',$cliTeacherAccount,'teacher');
$cliStudentMappingId=$cliFindMapping('google_meet',$cliStudentAccount,'student');
$cliOtherMappingId=$cliFindMapping('zoom',$cliOtherAccount,'liaison');
dzn_mas_assert($cliTeacherMappingId>0&&$cliStudentMappingId>0&&$cliOtherMappingId>0,'CLI invalid-target fixture mappings required');
$cliCounts=static function() use($wpdb,$p):array{
    return array(
        'commands'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands"),
        'audits'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}platform_audit_events"),
    );
};
$cliMappingSnapshot=static function(int $id) use($wpdb,$p):array{
    $row=$wpdb->get_row($wpdb->prepare("SELECT state,mapping_version,revoked_at FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",$id));
    return $row?array((string)$row->state,(int)$row->mapping_version,(string)($row->revoked_at??'')):array();
};
$cliRejectedMap=$runMeetCli(array('dzn-meet','map_liaison','--account_key='.$cliTeacherAccount,'--evidence_reference=cli-participant-refusal-'.$runSuffix,'--user=1'));
dzn_mas_assert((int)$cliRejectedMap['code']!==0,'map_liaison CLI must refuse an account already verified as Teacher/Student');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND participant_role='liaison' AND provider_account_digest=%s",CanonicalAttendanceIdempotency::evidence($cliTeacherAccount)))===0,'refused map_liaison CLI must not create a liaison row');
foreach(array('12abc','0') as $badMappingId){
    $before=$cliCounts();
    $bad=$runMeetCli(array('dzn-meet','revoke_liaison','--mapping_id='.$badMappingId,'--evidence_reference=cli-bad-id-'.$runSuffix,'--user=1'));
    dzn_mas_assert((int)$bad['code']!==0,'revoke_liaison CLI must refuse malformed mapping id '.$badMappingId);
    dzn_mas_assert($cliCounts()===$before,'refused malformed revoke_liaison must not write command or audit rows');
}
foreach(array(
    'teacher'=>$cliTeacherMappingId,
    'student'=>$cliStudentMappingId,
    'other_provider'=>$cliOtherMappingId,
) as $label=>$targetId){
    $before=$cliCounts();$snapshot=$cliMappingSnapshot($targetId);
    $bad=$runMeetCli(array('dzn-meet','revoke_liaison','--mapping_id='.(string)$targetId,'--evidence_reference=cli-wrong-target-'.$label.'-'.$runSuffix,'--user=1'));
    dzn_mas_assert((int)$bad['code']!==0,'revoke_liaison CLI must refuse non-liaison/other-provider mapping id '.$label);
    dzn_mas_assert($cliCounts()===$before,'refused revoke_liaison for '.$label.' must not write command or audit rows');
    dzn_mas_assert($cliMappingSnapshot($targetId)===$snapshot,'refused revoke_liaison for '.$label.' must not modify the mapping row');
}
$cliBeforeRevoke=$cliCounts();
$cliRevokeEvidence='cli-verified-revocation-'.$runSuffix;
$cliRevoke=$runMeetCli(array('dzn-meet','revoke_liaison','--mapping_id='.(string)$cliOrganizerMappingId,'--evidence_reference='.$cliRevokeEvidence,'--user=1'));
dzn_mas_assert((int)$cliRevoke['code']===0,'revoke_liaison CLI must revoke an exact verified organiser liaison mapping');
$cliAfterRevoke=$cliCounts();
dzn_mas_assert($cliAfterRevoke['commands']===$cliBeforeRevoke['commands']+1&&$cliAfterRevoke['audits']===$cliBeforeRevoke['audits']+1,'successful revoke_liaison CLI must write exactly one command row and one audit event');
$cliMappingAfter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",$cliOrganizerMappingId));
dzn_mas_assert($cliMappingAfter!==null&&(string)$cliMappingAfter->state==='revoked'&&(int)$cliMappingAfter->mapping_version===2&&$cliMappingAfter->revoked_at!==null,'revoke_liaison CLI must revoke the exact mapping row once');
$cliCommand=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_commands WHERE operation='revoke_organizer_liaison_mapping' AND subject_id=%d ORDER BY id DESC LIMIT 1",$cliOrganizerMappingId));
dzn_mas_assert($cliCommand!==null&&(string)$cliCommand->result_state==='revoked'&&(int)$cliCommand->created_by===1,'revoke_liaison CLI must record the locked command row');
$cliAudit=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}platform_audit_events WHERE aggregate_type='canonical_attendance_mapping' AND aggregate_id=%d AND event_type='canonical_attendance.liaison_revoked' ORDER BY id DESC LIMIT 1",$cliOrganizerMappingId));
dzn_mas_assert($cliAudit!==null&&(string)$cliAudit->reason_code==='operator_liaison_revocation'&&(int)$cliAudit->actor_id===1&&str_contains((string)$cliAudit->safe_detail,$cliRevokeEvidence),'revoke_liaison CLI must preserve the operator evidence reference in platform audit');

// Reconnect with the same organizer account and the same verification reference: the CLI command
// identity is bound to the new verified connection and must update the persisted mapping rather
// than replay success for the old binding. An exact retry on that same new connection writes nothing.
$clearLiaisonMappings();
$cliReconnectAccount='users/meet-cli-reconnect-'.$runSuffix;
$cliReconnectEvidence='cli-reconnect-verification-'.$runSuffix;
$cliReconnectBeforeBinding=$currentOrganizerBinding();
$cliReconnectFirst=$runMeetCli(array('dzn-meet','map_liaison','--account_key='.$cliReconnectAccount,'--evidence_reference='.$cliReconnectEvidence,'--user=1'));
dzn_mas_assert((int)$cliReconnectFirst['code']===0,'reconnect fixture initial map_liaison CLI must succeed');
$cliReconnectDigest=CanonicalAttendanceIdempotency::evidence($cliReconnectAccount);
$cliReconnectMapping=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND participant_role='liaison' AND provider_account_digest=%s ORDER BY id DESC LIMIT 1",$cliReconnectDigest));
dzn_mas_assert($cliReconnectMapping!==null&&(string)$cliReconnectMapping->state==='verified'&&(int)$cliReconnectMapping->mapping_version===1&&hash_equals((string)$cliReconnectMapping->evidence_reference_digest,CanonicalAttendanceIdempotency::evidence((string)$cliReconnectBeforeBinding['binding_reference'])),'reconnect fixture mapping must bind the original organizer connection');
$cliReconnectMappingId=(int)$cliReconnectMapping->id;
$cliActiveConnection=$wpdb->get_row("SELECT * FROM {$p}meet_workspace_connections WHERE active_slot=1 AND connection_state='connected' ORDER BY id DESC LIMIT 1");
dzn_mas_assert($cliActiveConnection!==null,'reconnect fixture active connection required');
$cliReconnectUpdate=$wpdb->update($p.'meet_workspace_connections',array(
    'uid'=>Identifier::uid(),'connection_version'=>(int)$cliActiveConnection->connection_version+1,'updated_at'=>gmdate('Y-m-d H:i:s'),'updated_by'=>1,
),array('id'=>(int)$cliActiveConnection->id));
dzn_mas_assert($cliReconnectUpdate===1,'reconnect fixture must install a new verified connection identity');
$cliReconnectAfterBinding=$currentOrganizerBinding();
dzn_mas_assert((string)$cliReconnectAfterBinding['binding_reference']!==(string)$cliReconnectBeforeBinding['binding_reference'],'reconnect fixture must change the current organizer authority binding');
$cliBeforeReconnectMap=$cliCounts();
$cliReconnectMap=$runMeetCli(array('dzn-meet','map_liaison','--account_key='.$cliReconnectAccount,'--evidence_reference='.$cliReconnectEvidence,'--user=1'));
dzn_mas_assert((int)$cliReconnectMap['code']===0,'map_liaison CLI must succeed after organizer reconnect with the same account and evidence reference: '.$cliReconnectMap['stdout'].' '.$cliReconnectMap['stderr']);
$cliReconnectAfter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",$cliReconnectMappingId));
dzn_mas_assert($cliReconnectAfter!==null&&(string)$cliReconnectAfter->state==='verified'&&(int)$cliReconnectAfter->mapping_version===2&&hash_equals((string)$cliReconnectAfter->evidence_reference_digest,CanonicalAttendanceIdempotency::evidence((string)$cliReconnectAfterBinding['binding_reference'])),'map_liaison CLI after reconnect must rebind the existing mapping to the new connection');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND participant_role='liaison' AND provider_account_digest=%s",$cliReconnectDigest))===1,'reconnect re-verification must not duplicate the mapping row');
$cliAfterReconnectMap=$cliCounts();
dzn_mas_assert($cliAfterReconnectMap['commands']===$cliBeforeReconnectMap['commands']+1&&$cliAfterReconnectMap['audits']===$cliBeforeReconnectMap['audits'],'reconnect re-verification must write exactly one new command and no audit');
$cliReconnectRetry=$runMeetCli(array('dzn-meet','map_liaison','--account_key='.$cliReconnectAccount,'--evidence_reference='.$cliReconnectEvidence,'--user=1'));
dzn_mas_assert((int)$cliReconnectRetry['code']===0,'exact map_liaison retry on the new connection must succeed');
$cliReconnectAfterRetry=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",$cliReconnectMappingId));
dzn_mas_assert($cliReconnectAfterRetry!==null&&(int)$cliReconnectAfterRetry->mapping_version===2&&hash_equals((string)$cliReconnectAfterRetry->evidence_reference_digest,CanonicalAttendanceIdempotency::evidence((string)$cliReconnectAfterBinding['binding_reference'])),'exact retry must keep the mapping bound to the new connection');
dzn_mas_assert($cliCounts()===$cliAfterReconnectMap,'exact map_liaison retry on the new connection must not duplicate commands or audits');
$clearLiaisonMappings();

// 5p. A historical conference held under organizer A cannot use a newly verified organizer B's
// liaison to exclude B and count A as a participant. The occurrence overlaps only connection A;
// the sole verified liaison is bound to later connection B, so the old conference must defer.
$histChain=$chain();
$histOccurrence=$occurrence($histChain,'meet-historical-organizer-replacement',7200);
$histStart=strtotime((string)$histOccurrence['start'].' UTC');
$histFixture=$meetFixture($histChain,$histOccurrence,'historical-organizer-replacement',array(
    'student'=>false,'organizer'=>true,'teacher_offset'=>0,'student_offset'=>60,'organizer_offset'=>0,'recorder_at'=>$histStart+5,
));
$histConnectionA=$wpdb->get_row("SELECT * FROM {$p}meet_workspace_connections WHERE active_slot=1 AND connection_state='connected' ORDER BY id DESC LIMIT 1");
dzn_mas_assert($histConnectionA!==null,'historical organizer replacement fixture requires active connection A');
$histNow=gmdate('Y-m-d H:i:s');
$histDisconnect=$wpdb->update($p.'meet_workspace_connections',array(
    'connection_state'=>'disconnected','active_slot'=>null,
    'connection_version'=>(int)$histConnectionA->connection_version+1,
    'disconnected_at'=>$histNow,'updated_at'=>$histNow,'updated_by'=>1,
),array('id'=>(int)$histConnectionA->id));
dzn_mas_assert($histDisconnect===1,'historical organizer replacement fixture must retire connection A');
$histConnectionBId=$workspace->insertConnection(array(
    'uid'=>Identifier::uid(),'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),
    'connection_state'=>'connected','connection_version'=>1,'active_slot'=>1,
    'scope_snapshot'=>GoogleWorkspaceClassroomRule::scopeSnapshot(),
    'consent_version'=>GoogleWorkspaceClassroomRule::CONSENT_VERSION,
    'identity_digest'=>hash('sha256','meet-settlement-runtime-organizer-b-'.$runSuffix),
    'identity_state'=>'verified','failure_reason_code'=>null,
    'authorized_at'=>$histNow,'connected_at'=>$histNow,'last_checked_at'=>$histNow,
    'disconnected_at'=>null,'revoked_at'=>null,
    'created_at'=>$histNow,'created_by'=>1,'updated_at'=>$histNow,'updated_by'=>1,
));
dzn_mas_assert($histConnectionBId>0,'historical organizer replacement fixture must insert connection B');
$histBSealed=(new IntegrationSecretService())->seal($histConnectionBId,'google_meet',(string)wp_json_encode(array('access_token'=>'synthetic-meet-access-token-b')));
$workspace->insertCredential(array(
    'uid'=>Identifier::uid(),'connection_id'=>$histConnectionBId,'state'=>'active',
    'key_version'=>$histBSealed['key_version'],'cipher_version'=>$histBSealed['cipher_version'],
    'nonce'=>$histBSealed['nonce'],'ciphertext'=>$histBSealed['ciphertext'],
    'valid_until_utc'=>gmdate('Y-m-d H:i:s',time()+3600),
    'quarantined_at'=>null,'quarantine_reason_code'=>null,'revoked_at'=>null,
    'created_at'=>$histNow,'created_by'=>1,
));
$histBindingB=$currentOrganizerBinding();
dzn_mas_assert((string)$histBindingB['binding_reference']!==MeetOrganizerAuthority::bindingReference((string)$histConnectionA->uid,(string)$histConnectionA->identity_digest),'organizer B binding must differ from historical connection A');
$histOrganizerBAccount='users/meet-historical-organizer-b-'.$runSuffix;
$mapLiaison($histOrganizerBAccount,'historical-organizer-b',$histBindingB);
$histLiaisonB=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND participant_role='liaison' AND provider_account_digest=%s AND recorded_by>0 ORDER BY id DESC LIMIT 1",CanonicalAttendanceIdempotency::evidence($histOrganizerBAccount)));
dzn_mas_assert($histLiaisonB!==null&&(string)$histLiaisonB->state==='verified'&&hash_equals((string)$histLiaisonB->evidence_reference_digest,CanonicalAttendanceIdempotency::evidence((string)$histBindingB['binding_reference'])),'organizer B verification must be persisted before assessing the historical conference');
$histClaims=new MeetAttendanceClaimService($workspace);
$histClaims->record((int)$histFixture['classroom'],'teacher',(int)$histFixture['teacher_id'],(int)$histFixture['teacher_join_ts']);
$histClaims->record((int)$histFixture['classroom'],'student',(int)$histFixture['student_id'],(int)$histFixture['student_join_ts']);
wp_set_current_user(0);
$histResult=$histFixture['service']->reconcileClassroom((int)$histFixture['classroom']);
wp_set_current_user(1);
dzn_mas_assert(($histResult['reconciled']??false)===true,'historical organizer replacement reconciliation must exit cleanly deferred');
dzn_mas_assert($caseFor((int)$histOccurrence['lesson_id'],(int)$histOccurrence['version_id'])===null,'newly verified organizer B must not let a historical A conference create a case');
dzn_mas_assert($mappingRoles($histFixture,array($histFixture['organizer_account'],$histFixture['teacher_account']))===array(),'historical organizer A must not be mapped and claim binding must defer under B');
dzn_mas_assert($sessionStatesFor((int)$histFixture['classroom'])===array('liaison_unresolved','liaison_unresolved'),'historical A+one conference must be marked liaison_unresolved under new organizer B');
$histAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$histFixture['classroom']));
dzn_mas_assert($histAlert!==null&&(string)$histAlert->detail_code==='organizer_binding_stale','historical A conference must surface organizer_binding_stale under newly verified B');
$histEvidence=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence e INNER JOIN {$p}canonical_attendance_cases c ON c.id=e.case_id WHERE c.lesson_id=%d AND c.schedule_version_id=%d",(int)$histOccurrence['lesson_id'],(int)$histOccurrence['version_id']));
dzn_mas_assert($histEvidence===0,'historical A conference must not admit attendance evidence under newly verified organizer B');

// 5q. Organizer replacement inside the attendance pre-/post-grace window must never let the
// scheduled-interval exclusion count a historical organizer plus one genuine participant.
$createIntroGraceFixture=function(string $label,string $scheduledStart,string $scheduledEnd,string $join,string $leave,string $organizerAccount,string $genuineAccount,?string $organizerBindingReference=null) use($wpdb,$p,$fixture,$workspace,$runSuffix,$bindSpaceReference):array{
    $now=gmdate('Y-m-d H:i:s');
    $source=(array)($fixture['sources'][0]??array());
    $studentId=(int)($source['student_id']??0);
    $courseId=(int)($source['course_id']??0);
    $teacherId=(int)($fixture['teachers'][0]??0);
    $instrumentId=(int)$wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d",$courseId));
    dzn_mas_assert($studentId>0&&$courseId>0&&$teacherId>0&&$instrumentId>0,'intro grace fixture source identities required');
    $requestUid=Identifier::uid();
    $requestInsert=$wpdb->insert($p.'booking_requests',array(
        'uid'=>$requestUid,'reference_code'=>null,'student_id'=>$studentId,'requested_instrument_id'=>$instrumentId,
        'selected_intro_course_id'=>$courseId,'lifecycle_status'=>'closed','resolution_state'=>'teacher_confirmed',
        'retention_due_at'=>gmdate('Y-m-d H:i:s',time()+90*86400),'version'=>1,
        'created_at'=>$now,'updated_at'=>$now,'created_by'=>1,'updated_by'=>1,
    ));
    dzn_mas_assert($requestInsert===1,'intro grace request fixture must insert');
    $requestId=(int)$wpdb->insert_id;
    $requestedTimeId=(int)$wpdb->get_var("SELECT COALESCE(MAX(requested_time_id),0)+1 FROM {$p}booking_request_teacher_deliveries");
    $deliveryInsert=$wpdb->insert($p.'booking_request_teacher_deliveries',array(
        'uid'=>Identifier::uid(),'booking_request_id'=>$requestId,'requested_time_id'=>$requestedTimeId,
        'teacher_id'=>$teacherId,'state'=>'confirmed','match_strength'=>'manual',
        'created_at'=>$now,'updated_at'=>$now,'responded_at'=>$now,
    ));
    dzn_mas_assert($deliveryInsert===1,'intro grace delivery fixture must insert');
    $deliveryId=(int)$wpdb->insert_id;
    $startTs=strtotime($scheduledStart.' UTC');
    $confirmationInsert=$wpdb->insert($p.'booking_request_confirmations',array(
        'uid'=>Identifier::uid(),'delivery_id'=>$deliveryId,'booking_request_id'=>$requestId,
        'requested_time_id'=>$requestedTimeId,'teacher_id'=>$teacherId,'connection_id'=>0,
        'state'=>'confirmed','version'=>1,'starts_at_utc'=>$scheduledStart,'ends_at_utc'=>$scheduledEnd,
        'schedule_timezone'=>'UTC','local_wall_date'=>gmdate('Y-m-d',$startTs),'local_wall_time'=>gmdate('H:i:s',$startTs),
        'provider_code'=>'google_calendar','provider_event_digest'=>null,'failure_reason_code'=>null,
        'attempt_count'=>0,'next_attempt_at'=>null,'confirmed_at'=>$now,
        'created_at'=>$now,'created_by'=>1,'updated_at'=>$now,'updated_by'=>1,
    ));
    dzn_mas_assert($confirmationInsert===1,'intro grace confirmation fixture must insert');
    $confirmationId=(int)$wpdb->insert_id;
    $spaceName='spaces/intro-grace-'.$label.'-'.$runSuffix;
    $classroom=$workspace->insertClassroom(array(
        'uid'=>Identifier::uid(),'lesson_id'=>null,'schedule_version_id'=>null,'booking_confirmation_id'=>$confirmationId,
        'space_name'=>$spaceName,
        'classroom_kind'=>'booking_confirmation','teacher_id'=>$teacherId,'student_id'=>$studentId,
        'teacher_email_digest'=>hash('sha256','intro-grace-teacher-'.$label.'-'.$runSuffix),
        'student_email_digest'=>hash('sha256','intro-grace-student-'.$label.'-'.$runSuffix),
        'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),'calendar_id'=>'primary',
        'classroom_state'=>'ready','active_slot'=>1,'recording_state'=>'disabled','cohost_state'=>'ready',
        'starts_at_utc'=>$scheduledStart,'ends_at_utc'=>$scheduledEnd,'schedule_timezone'=>'UTC','version'=>1,
        'created_at'=>$now,'created_by'=>1,'updated_at'=>$now,'updated_by'=>1,
    ));
    $bindSpaceReference((int)$classroom,$spaceName,$organizerBindingReference);
    $record=$workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>$classroom,
        'conference_record_name'=>'conferenceRecords/meet-intro-grace-'.$label.'-'.$runSuffix,
        'space_name'=>$spaceName,'start_time'=>$join,'end_time'=>$leave,'recording_expected'=>0,
        'confirmation_version'=>1,'discovered_at'=>$now,'created_at'=>$now,
    ));
    foreach(array(array($organizerAccount,'organizer'),array($genuineAccount,'participant')) as $index=>$participant){
        $sessionInsert=$wpdb->insert($p.'meet_participant_sessions',array(
            'uid'=>Identifier::uid(),'classroom_id'=>$classroom,'conference_record_id'=>$record,
            'participant_name'=>'participants/intro-grace-'.$label.'-'.$participant[1].'-'.$runSuffix,
            'participant_type'=>'signedin',
            'participant_account_digest'=>CanonicalAttendanceIdempotency::evidence((string)$participant[0]),
            'participant_session_name'=>'sessions/intro-grace-'.$label.'-'.$participant[1].'-'.$runSuffix,
            'join_at_utc'=>$join,'leave_at_utc'=>$leave,'observed_at'=>$now,
            'mapped_role'=>null,'mapped_participant_id'=>null,'mapping_state'=>'unverified','created_at'=>$now,
        ));
        dzn_mas_assert($sessionInsert===1,'intro grace participant session fixture must insert: '.$participant[1]);
    }
    return array('classroom'=>$classroom,'request'=>$requestId,'organizer_account'=>$organizerAccount,'genuine_account'=>$genuineAccount);
};
$graceInsertHistory=function(string $label,string $connectedAt,string $disconnectedAt) use($workspace,$runSuffix):int{
    $id=$workspace->insertConnection(array(
        'uid'=>Identifier::uid(),'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),
        'connection_state'=>'disconnected','connection_version'=>1,'active_slot'=>null,
        'scope_snapshot'=>GoogleWorkspaceClassroomRule::scopeSnapshot(),
        'consent_version'=>GoogleWorkspaceClassroomRule::CONSENT_VERSION,
        'identity_digest'=>hash('sha256','meet-intro-grace-history-'.$label.'-'.$runSuffix),
        'identity_state'=>'verified','failure_reason_code'=>null,
        'authorized_at'=>$connectedAt,'connected_at'=>$connectedAt,'last_checked_at'=>$disconnectedAt,
        'disconnected_at'=>$disconnectedAt,'revoked_at'=>null,
        'created_at'=>$connectedAt,'created_by'=>1,'updated_at'=>$disconnectedAt,'updated_by'=>1,
    ));
    dzn_mas_assert($id>0,'intro grace historical organizer connection must insert');
    return $id;
};
$graceOriginalConnection=$wpdb->get_row("SELECT * FROM {$p}meet_workspace_connections WHERE active_slot=1 AND connection_state='connected' ORDER BY id DESC LIMIT 1");
dzn_mas_assert($graceOriginalConnection!==null,'intro grace fixture requires an active connection');
$graceOriginalConnectedAt=(string)$graceOriginalConnection->connected_at;
$graceOriginalDisconnectedAt=$graceOriginalConnection->disconnected_at;
$graceScheduledStart='2026-10-01 10:00:00';
$graceScheduledEnd='2026-10-01 10:30:00';
$gracePreOrganizerAccount='users/meet-intro-grace-current-'.$runSuffix;
$gracePreHistoryId=0;
try{
    $clearLiaisonMappings();
    $workspace->updateConnection((int)$graceOriginalConnection->id,array('connected_at'=>$graceScheduledStart,'disconnected_at'=>null),array('id'=>(int)$graceOriginalConnection->id));
    $mapLiaison($gracePreOrganizerAccount,'intro-grace-current',$currentOrganizerBinding());
    $gracePreHistoryId=$graceInsertHistory('pre',gmdate('Y-m-d H:i:s',strtotime($graceScheduledStart.' UTC')-29*60),gmdate('Y-m-d H:i:s',strtotime($graceScheduledStart.' UTC')-2*60));
    $gracePreFixture=$createIntroGraceFixture(
        'pre-grace',
        $graceScheduledStart,
        $graceScheduledEnd,
        '2026-10-01 09:35:00',
        '2026-10-01 09:55:00',
        'users/meet-intro-grace-organizer-a-'.$runSuffix,
        'users/meet-intro-grace-participant-a-'.$runSuffix
    );
    $gracePreNow=gmdate('Y-m-d H:i:s',strtotime($graceScheduledEnd.' UTC')+1800+60);
    $gracePreResult=(new MeetIntroAttendanceService())->settleClassroom((int)$gracePreFixture['classroom'],$gracePreNow);
    dzn_mas_assert(($gracePreResult['state']??'')==='liaison_unresolved'&&($gracePreResult['reason']??'')==='organizer_liaison_ambiguous','pre-grace organizer replacement must defer as ambiguous over the full qualifying window');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d",(int)$gracePreFixture['request']))===0,'pre-grace organizer-plus-one must never create a delivered outcome');
    $wpdb->delete($p.'meet_workspace_connections',array('id'=>$gracePreHistoryId));
    $gracePreHistoryId=0;

    $graceScheduledStart='2026-10-02 10:00:00';
    $graceScheduledEnd='2026-10-02 10:30:00';
    $workspace->updateConnection((int)$graceOriginalConnection->id,array(
        'connected_at'=>gmdate('Y-m-d H:i:s',strtotime($graceScheduledStart.' UTC')-15*60),
        'disconnected_at'=>$graceScheduledEnd,
    ),array('id'=>(int)$graceOriginalConnection->id));
    $gracePostHistoryId=$graceInsertHistory('post',gmdate('Y-m-d H:i:s',strtotime($graceScheduledEnd.' UTC')+60),gmdate('Y-m-d H:i:s',strtotime($graceScheduledEnd.' UTC')+25*60));
    $gracePostFixture=$createIntroGraceFixture(
        'post-grace',
        $graceScheduledStart,
        $graceScheduledEnd,
        '2026-10-02 10:31:40',
        '2026-10-02 10:51:40',
        'users/meet-intro-grace-organizer-b-'.$runSuffix,
        'users/meet-intro-grace-participant-b-'.$runSuffix
    );
    $gracePostNow=gmdate('Y-m-d H:i:s',strtotime($graceScheduledEnd.' UTC')+1800+60);
    $gracePostResult=(new MeetIntroAttendanceService())->settleClassroom((int)$gracePostFixture['classroom'],$gracePostNow);
    dzn_mas_assert(($gracePostResult['state']??'')==='liaison_unresolved'&&($gracePostResult['reason']??'')==='organizer_liaison_ambiguous','post-grace organizer replacement must defer as ambiguous over the full qualifying window');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d",(int)$gracePostFixture['request']))===0,'post-grace organizer-plus-one must never create a delivered outcome');
    $wpdb->delete($p.'meet_workspace_connections',array('id'=>$gracePostHistoryId));
}finally{
    if($gracePreHistoryId>0)$wpdb->delete($p.'meet_workspace_connections',array('id'=>$gracePreHistoryId));
    $workspace->updateConnection((int)$graceOriginalConnection->id,array(
        'connected_at'=>$graceOriginalConnectedAt,'disconnected_at'=>$graceOriginalDisconnectedAt,
    ),array('id'=>(int)$graceOriginalConnection->id));
    $clearLiaisonMappings();
}

// 5s. Frozen legacy v1/v2 canonical occurrence: organizer replacement outside v3 ±30 minutes but
// inside the frozen ±60 minute window, combined with an absent participant's portal claim and
// organizer-plus-one overlap, must defer before claim binding/evidence and never deliver.
$legacyOuterConnection=$wpdb->get_row("SELECT * FROM {$p}meet_workspace_connections WHERE active_slot IS NULL AND identity_state='verified' ORDER BY id DESC LIMIT 1");
$legacyActiveConnection=$wpdb->get_row("SELECT * FROM {$p}meet_workspace_connections WHERE active_slot=1 AND connection_state='connected' ORDER BY id DESC LIMIT 1");
dzn_mas_assert($legacyOuterConnection!==null&&$legacyActiveConnection!==null,'legacy claim-grace fixture requires historical and active organizer connections');
$legacyOuterConnectedAt=(string)$legacyOuterConnection->connected_at;
$legacyOuterDisconnectedAt=(string)$legacyOuterConnection->disconnected_at;
$legacyActiveConnectedAt=(string)$legacyActiveConnection->connected_at;
$legacyActiveDisconnectedAt=$legacyActiveConnection->disconnected_at;
try{
    $clearLiaisonMappings();
    $legacyOuterOccurrence=$occurrence($histChain,'legacy-claim-grace',7100);
    $legacyStartTs=strtotime((string)$legacyOuterOccurrence['start'].' UTC');
    $legacyOuterUpdate=$wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$legacyStartTs-3550),
        'disconnected_at'=>gmdate('Y-m-d H:i:s',$legacyStartTs-1850),
    ),array('id'=>(int)$legacyOuterConnection->id));
    dzn_mas_assert($legacyOuterUpdate===1,'legacy claim-grace must position historical organizer connection outside v3 but inside legacy grace');
    $legacyActiveUpdate=$wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$legacyStartTs-1000),
        'disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    dzn_mas_assert($legacyActiveUpdate===1,'legacy claim-grace must position active organizer connection inside the scheduled window');
    $legacyGraceFixture=$meetFixture($histChain,$legacyOuterOccurrence,'legacy-claim-grace',array(
        'organizer'=>true,'student'=>false,
        'organizer_offset'=>-3500,'organizer_leave_offset'=>-1950,
        'teacher_offset'=>-3440,'teacher_leave_offset'=>-1890,
        'recorder_at'=>$legacyStartTs-3500,
    ));
    $legacyGraceBAccount='users/meet-legacy-claim-grace-b-'.$runSuffix;
    $mapLiaison($legacyGraceBAccount,'legacy-claim-grace-b',$currentOrganizerBinding());
    $identity->record(array(
        'provider_code'=>'google_meet','participant_role'=>'teacher','participant_id'=>(int)$legacyOuterOccurrence['teacher_id'],
        'provider_account_key'=>$legacyGraceFixture['teacher_account'],'state'=>'verified',
        'provenance_reference'=>'meet-legacy-claim-teacher-'.$runSuffix,
        'evidence_reference'=>'meet-legacy-claim-teacher-evidence-'.$runSuffix,
    ),dzn_mas_key('legacy-claim-teacher'));
    $legacyGraceClaims=new MeetAttendanceClaimService($workspace);
    $legacyGraceClaims->record((int)$legacyGraceFixture['classroom'],'student',(int)$legacyOuterOccurrence['student_id'],(int)$legacyGraceFixture['organizer_join_ts']);
    wp_set_current_user(0);
    $legacyGraceResult=$legacyGraceFixture['service']->reconcileClassroom((int)$legacyGraceFixture['classroom']);
    wp_set_current_user(1);
    dzn_mas_assert(($legacyGraceResult['reconciled']??false)===true,'legacy claim-grace reconciliation must exit cleanly deferred');
    dzn_mas_assert($caseFor((int)$legacyOuterOccurrence['lesson_id'],(int)$legacyOuterOccurrence['version_id'])===null,'legacy grace organizer replacement must not admit a case or assessment');
    dzn_mas_assert($mappingRoles($legacyGraceFixture,array($legacyGraceFixture['organizer_account']))===array(),'legacy grace organizer A must not be claim-mapped as a canonical participant under organizer B');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",(int)$legacyOuterOccurrence['lesson_id']))===0,'legacy grace organizer-plus-one must not produce a delivered outcome');
    dzn_mas_assert($sessionStatesFor((int)$legacyGraceFixture['classroom'])===array('liaison_unresolved','liaison_unresolved'),'legacy grace organizer replacement must defer both sessions before ingestion');
    $legacyGraceAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$legacyGraceFixture['classroom']));
    dzn_mas_assert($legacyGraceAlert!==null&&(string)$legacyGraceAlert->detail_code==='organizer_liaison_ambiguous','legacy grace replacement must surface organizer_liaison_ambiguous across the frozen v2 window');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5t. v3 canonical occurrence: a session wholly outside the qualifying window cannot create a
// durable participant mapping from a nearby portal claim even when organizer authority is valid.
try{
    $clearLiaisonMappings();
    $v3PolicyInserted=$wpdb->insert($p.'canonical_attendance_cutover_policies',array(
        'uid'=>Identifier::uid(),'policy_version'=>'canonical_attendance_cutover_v1',
        'cutover_utc'=>gmdate('Y-m-d H:i:s',time()-5500),
        'rule_version'=>CanonicalAttendanceRule::RULE_VERSION,
        'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
        'pre_grace_seconds'=>CanonicalAttendanceRule::PRE_GRACE_SECONDS,
        'post_grace_seconds'=>CanonicalAttendanceRule::POST_GRACE_SECONDS,
        'created_at'=>gmdate('Y-m-d H:i:s'),'created_by'=>1,
    ));
    dzn_mas_assert($v3PolicyInserted!==false,'v3 out-of-window fixture must insert an applicable v3 policy');
    $v3MappingOccurrence=$occurrence($histChain,'v3-out-of-window-mapping',5000);
    $v3MappingStartTs=strtotime((string)$v3MappingOccurrence['start'].' UTC');
    $v3OuterUpdate=$wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-01-01 00:00:00','disconnected_at'=>'2026-02-01 00:00:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    dzn_mas_assert($v3OuterUpdate===1,'v3 out-of-window fixture must exclude the historical organizer connection');
    $v3ActiveUpdate=$wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$v3MappingStartTs-1000),'disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    dzn_mas_assert($v3ActiveUpdate===1,'v3 out-of-window fixture must align active organizer connection lifecycle');
    $v3MappingFixture=$meetFixture($histChain,$v3MappingOccurrence,'v3-out-of-window-mapping',array(
        'teacher_offset'=>0,'teacher_leave_offset'=>1400,
        'student_offset'=>-1900,'student_leave_offset'=>-1850,
    ));
    $v3MappingBAccount='users/meet-v3-out-of-window-b-'.$runSuffix;
    $mapLiaison($v3MappingBAccount,'v3-out-of-window-b',$currentOrganizerBinding());
    $v3MappingClaims=new MeetAttendanceClaimService($workspace);
    $v3MappingClaims->record((int)$v3MappingFixture['classroom'],'student',(int)$v3MappingOccurrence['student_id'],(int)$v3MappingFixture['student_join_ts']);
    wp_set_current_user(0);
    $v3MappingResult=$v3MappingFixture['service']->reconcileClassroom((int)$v3MappingFixture['classroom']);
    wp_set_current_user(1);
    dzn_mas_assert(($v3MappingResult['reconciled']??false)===true,'v3 out-of-window reconciliation must exit cleanly');
    dzn_mas_assert($mappingRoles($v3MappingFixture,array($v3MappingFixture['student_account']))===array(),'v3 out-of-window session must not create a durable participant mapping');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND provider_account_digest=%s",CanonicalAttendanceIdempotency::evidence((string)$v3MappingFixture['student_account'])))===0,'v3 out-of-window session must leave zero durable mapping rows');
    $v3MappingCase=$caseFor((int)$v3MappingOccurrence['lesson_id'],(int)$v3MappingOccurrence['version_id']);
    dzn_mas_assert($v3MappingCase===null||!in_array((string)$v3MappingCase->state,array('settlement_pending','settled'),true),'v3 out-of-window session must not create an eligible or settled assessment');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",(int)$v3MappingOccurrence['lesson_id']))===0,'v3 out-of-window session must not produce a delivered outcome');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5u. A conference that begins before the qualifying window and continues into it after organizer
// A's grant is disconnected (and organizer B is verified) must not be attributed solely from the
// window connection: the retained conference span overlaps connection A, so organizer ownership
// cannot be established and no provider-confirmed delivery or organizer mapping occurs.
try{
    $clearLiaisonMappings();
    $grantRetainedOuterUpdate=$wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-10-03 09:10:00','disconnected_at'=>'2026-10-03 09:25:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    dzn_mas_assert($grantRetainedOuterUpdate===1,'grant-retained fixture must place historical organizer connection before the qualifying window');
    $grantRetainedActiveUpdate=$wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-10-03 09:40:00','disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    dzn_mas_assert($grantRetainedActiveUpdate===1,'grant-retained fixture must place active organizer connection inside the qualifying window');
    $grantRetainedBAccount='users/meet-grant-retained-b-'.$runSuffix;
    $mapLiaison($grantRetainedBAccount,'grant-retained-b',$currentOrganizerBinding());
    $grantRetainedFixture=$createIntroGraceFixture(
        'grant-retained',
        '2026-10-03 10:00:00',
        '2026-10-03 10:30:00',
        '2026-10-03 09:20:00',
        '2026-10-03 10:20:00',
        'users/meet-grant-retained-organizer-a-'.$runSuffix,
        'users/meet-grant-retained-participant-a-'.$runSuffix
    );
    $grantRetainedNow='2026-10-03 11:01:00';
    $grantRetainedResult=(new MeetIntroAttendanceService())->settleClassroom((int)$grantRetainedFixture['classroom'],$grantRetainedNow);
    dzn_mas_assert(($grantRetainedResult['state']??'')==='liaison_unresolved'&&($grantRetainedResult['reason']??'')==='organizer_liaison_ambiguous','a retained conference spanning before the qualifying window must defer when A disconnected and B was later verified');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d",(int)$grantRetainedFixture['request']))===0,'a retained organizer A-plus-one conference must not produce a provider-confirmed delivered outcome under organizer B');
    dzn_mas_assert($mappingRoles($grantRetainedFixture,array($grantRetainedFixture['organizer_account'],$grantRetainedFixture['genuine_account']))===array(),'grant-retained organizer A conference must not create an organizer claim mapping');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5v. A failed frozen-case read must defer before claim/evidence writes even when the cutover policy
// table remains readable.
$caseReadFault='';
try{
    $clearLiaisonMappings();
    $caseFaultOccurrence=$occurrence($histChain,'case-query-failure',5000);
    $caseFaultStartTs=strtotime((string)$caseFaultOccurrence['start'].' UTC');
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-01-01 00:00:00','disconnected_at'=>'2026-02-01 00:00:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$caseFaultStartTs-1000),'disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    $readablePolicy=(new CanonicalAttendanceRepository())->applicablePolicy((string)$caseFaultOccurrence['start']);
    dzn_mas_assert($readablePolicy!==null&&(string)($readablePolicy->rule_version??'')===CanonicalAttendanceRule::RULE_VERSION,'case-query failure fixture requires a readable v3 cutover policy');
    $caseFaultFixture=$meetFixture($histChain,$caseFaultOccurrence,'case-query-failure',array(
        'teacher_offset'=>0,'student_offset'=>60,
    ));
    $caseFaultBAccount='users/meet-case-query-failure-b-'.$runSuffix;
    $mapLiaison($caseFaultBAccount,'case-query-failure-b',$currentOrganizerBinding());
    $caseFaultClaims=new MeetAttendanceClaimService($workspace);
    $caseFaultClaims->record((int)$caseFaultFixture['classroom'],'teacher',(int)$caseFaultOccurrence['teacher_id'],(int)$caseFaultFixture['teacher_join_ts']);
    $caseFaultClaims->record((int)$caseFaultFixture['classroom'],'student',(int)$caseFaultOccurrence['student_id'],(int)$caseFaultFixture['student_join_ts']);
    $caseReadFault=$p.'canonical_attendance_cases_fault_'.substr($runSuffix,0,6);
    $caseHidden=$wpdb->query("RENAME TABLE {$p}canonical_attendance_cases TO {$caseReadFault}");
    dzn_mas_assert($caseHidden!==false,'case-query failure fixture must rename the cases table');
    wp_set_current_user(0);
    $caseFaultResult=$caseFaultFixture['service']->reconcileClassroom((int)$caseFaultFixture['classroom']);
    wp_set_current_user(1);
    $wpdb->query("RENAME TABLE {$caseReadFault} TO {$p}canonical_attendance_cases");
    $caseReadFault='';
    dzn_mas_assert(($caseFaultResult['reconciled']??false)===true,'case-query failure reconciliation must exit cleanly deferred');
    dzn_mas_assert($mappingRoles($caseFaultFixture,array($caseFaultFixture['teacher_account'],$caseFaultFixture['student_account']))===array(),'case-query failure must not create durable participant mappings despite a readable policy');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE lesson_id=%d AND schedule_version_id=%d",(int)$caseFaultOccurrence['lesson_id'],(int)$caseFaultOccurrence['version_id']))===0,'case-query failure must not write evidence');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d",(int)$caseFaultOccurrence['lesson_id'],(int)$caseFaultOccurrence['version_id']))===0,'case-query failure must not create a case');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",(int)$caseFaultOccurrence['lesson_id']))===0,'case-query failure must not produce an outcome');
    $caseFaultAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$caseFaultFixture['classroom']));
    dzn_mas_assert($caseFaultAlert!==null&&(string)$caseFaultAlert->detail_code==='attendance_policy_unavailable','case-query failure must surface attendance_policy_unavailable');
}finally{
    if($caseReadFault!==''){
        $wpdb->query("RENAME TABLE {$caseReadFault} TO {$p}canonical_attendance_cases");
    }
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5w. A frozen v1/v2 Teacher summary must not recompute v3 presence as confirmed for two unmapped
// attendees; it reports the canonical legacy assessment requirement instead.
try{
    $clearLiaisonMappings();
    $mapLiaison('users/meet-positive-organizer-5w-'.$runSuffix,'positive-organizer-5w',$currentOrganizerBinding());
    $legacySummaryOccurrence=$occurrence($histChain,'legacy-summary-status',7100);
    $legacySummaryStartTs=strtotime((string)$legacySummaryOccurrence['start'].' UTC');
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-01-01 00:00:00','disconnected_at'=>'2026-02-01 00:00:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$legacySummaryStartTs-1000),'disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    $legacySummaryFixture=$meetFixture($histChain,$legacySummaryOccurrence,'legacy-summary-status',array(
        'teacher_offset'=>0,'student_offset'=>60,
    ));
    wp_set_current_user(0);
    $legacySummaryFirst=$legacySummaryFixture['service']->reconcileClassroom((int)$legacySummaryFixture['classroom']);
    wp_set_current_user(1);
    $legacySummaryCase=$caseFor((int)$legacySummaryOccurrence['lesson_id'],(int)$legacySummaryOccurrence['version_id']);
    dzn_mas_assert($legacySummaryCase!==null&&(string)$legacySummaryCase->rule_version==='canonical_attendance_overlap_v2','legacy summary fixture must create a frozen v2 case');
    dzn_mas_assert($mappingRoles($legacySummaryFixture,array($legacySummaryFixture['teacher_account'],$legacySummaryFixture['student_account']))===array(),'legacy summary fixture must keep both attendees unmapped');
    $legacySummary=(new MeetAttendanceSummaryService($workspace))->forClassroom((int)$legacySummaryFixture['classroom'],1,true);
    dzn_mas_assert(($legacySummary['state']??'')!=='confirmed','legacy v2 summary must not report two unmapped attendees as confirmed under v3 presence');
    dzn_mas_assert(($legacySummary['reason']??'')==='canonical_assessment_required'&&($legacySummary['rule_version']??'')==='canonical_attendance_overlap_v2','legacy v2 summary must report the canonical assessment requirement and legacy rule version');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5x. A space provisioned under organizer A and reused by a later new conference under verified
// organizer B must not be attributed to B: the sealed space reference is durably bound to A, so
// organizer A-plus-one cannot produce a provider-confirmed outcome.
$legacyOuterBindingReference=MeetOrganizerAuthority::bindingReference((string)$legacyOuterConnection->uid,(string)$legacyOuterConnection->identity_digest);
try{
    $clearLiaisonMappings();
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-10-04 08:00:00','disconnected_at'=>'2026-10-04 08:30:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-10-04 09:40:00','disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    $ownedSpaceBAccount='users/meet-owned-space-reused-b-'.$runSuffix;
    $mapLiaison($ownedSpaceBAccount,'owned-space-reused-b',$currentOrganizerBinding());
    $ownedSpaceFixture=$createIntroGraceFixture(
        'owned-space-reused',
        '2026-10-04 10:00:00',
        '2026-10-04 10:30:00',
        '2026-10-04 10:05:00',
        '2026-10-04 10:35:00',
        'users/meet-owned-space-organizer-a-'.$runSuffix,
        'users/meet-owned-space-participant-a-'.$runSuffix,
        $legacyOuterBindingReference
    );
    $ownedSpaceResult=(new MeetIntroAttendanceService())->settleClassroom((int)$ownedSpaceFixture['classroom'],'2026-10-04 11:01:00');
    dzn_mas_assert(($ownedSpaceResult['state']??'')==='liaison_unresolved'&&($ownedSpaceResult['reason']??'')==='organizer_binding_stale','a space durably owned by organizer A must defer under later verified organizer B');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d",(int)$ownedSpaceFixture['request']))===0,'reusing an A-owned space under B must not produce a provider-confirmed outcome');
    dzn_mas_assert($mappingRoles($ownedSpaceFixture,array($ownedSpaceFixture['organizer_account'],$ownedSpaceFixture['genuine_account']))===array(),'A-owned space reuse under B must not create an organizer claim mapping');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5y. A v3 Teacher summary must measure co-presence per retained conference: one attendee alone in
// each of two conferences at overlapping times is not confirmed attendance.
try{
    $clearLiaisonMappings();
    $mapLiaison('users/meet-positive-organizer-5y-'.$runSuffix,'positive-organizer-5y',$currentOrganizerBinding());
    $v3SummaryOccurrence=$occurrence($histChain,'v3-summary-separate-conferences',5000);
    $v3SummaryStartTs=strtotime((string)$v3SummaryOccurrence['start'].' UTC');
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-01-01 00:00:00','disconnected_at'=>'2026-02-01 00:00:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$v3SummaryStartTs-1000),'disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    $v3SummaryFixture=$meetFixture($histChain,$v3SummaryOccurrence,'v3-summary-separate',array(
        'student'=>false,'teacher_offset'=>0,'teacher_leave_offset'=>1400,
    ));
    $v3SummaryRecord=$workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>(int)$v3SummaryFixture['classroom'],
        'conference_record_name'=>'conferenceRecords/meet-v3-summary-separate-second-'.$runSuffix,
        'space_name'=>(string)$v3SummaryFixture['space_name'],'start_time'=>(string)$v3SummaryOccurrence['start'],'end_time'=>(string)$v3SummaryOccurrence['end'],
        'recording_expected'=>0,'confirmation_version'=>null,'discovered_at'=>gmdate('Y-m-d H:i:s'),'created_at'=>gmdate('Y-m-d H:i:s'),
    ));
    $v3SummarySecondAccount='users/meet-v3-summary-separate-student-'.$runSuffix;
    $v3SummarySecondInsert=$wpdb->insert($p.'meet_participant_sessions',array(
        'uid'=>Identifier::uid(),'classroom_id'=>(int)$v3SummaryFixture['classroom'],'conference_record_id'=>$v3SummaryRecord,
        'participant_name'=>'participants/meet-v3-summary-separate-student-'.$runSuffix,'participant_type'=>'signedin',
        'participant_account_digest'=>CanonicalAttendanceIdempotency::evidence($v3SummarySecondAccount),
        'participant_session_name'=>'sessions/meet-v3-summary-separate-student-'.$runSuffix,
        'join_at_utc'=>gmdate('Y-m-d H:i:s',$v3SummaryStartTs+60),'leave_at_utc'=>gmdate('Y-m-d H:i:s',$v3SummaryStartTs+1400),
        'observed_at'=>gmdate('Y-m-d H:i:s'),'mapped_role'=>null,'mapped_participant_id'=>null,
        'mapping_state'=>'unverified','created_at'=>gmdate('Y-m-d H:i:s'),
    ));
    dzn_mas_assert($v3SummarySecondInsert===1,'v3 summary second-conference session fixture must insert');
    $v3Summary=(new MeetAttendanceSummaryService($workspace))->forClassroom((int)$v3SummaryFixture['classroom'],1,true);
    dzn_mas_assert(($v3Summary['state']??'')!=='confirmed'&&($v3Summary['reason']??'')==='participants_below_two'&&($v3Summary['rule_version']??'')===CanonicalAttendanceRule::RULE_VERSION,'v3 summary must not combine solo attendees from separate conferences into confirmed presence');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5z. A B poll with a retained A conference must constrain claim correlation to the conference
// covered by the organizer decision; an older conference session cannot create a durable mapping.
try{
    $clearLiaisonMappings();
    $mapLiaison('users/meet-positive-organizer-5z-'.$runSuffix,'positive-organizer-5z',$currentOrganizerBinding());
    $retainedPollOccurrence=$occurrence($histChain,'b-poll-retained-a-conference',5000);
    $retainedPollStartTs=strtotime((string)$retainedPollOccurrence['start'].' UTC');
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-01-01 00:00:00','disconnected_at'=>'2026-02-01 00:00:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$retainedPollStartTs-1000),'disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    $retainedPollFixture=$meetFixture($histChain,$retainedPollOccurrence,'b-poll-retained',array(
        'student'=>false,'teacher_offset'=>300,'teacher_leave_offset'=>1400,
    ));
    $retainedRecord=$workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>(int)$retainedPollFixture['classroom'],
        'conference_record_name'=>'conferenceRecords/meet-retained-a-'.$runSuffix,
        'space_name'=>'spaces/meet-retained-a-'.$runSuffix,'start_time'=>(string)$retainedPollOccurrence['start'],'end_time'=>(string)$retainedPollOccurrence['end'],
        'recording_expected'=>0,'confirmation_version'=>null,'discovered_at'=>gmdate('Y-m-d H:i:s'),'created_at'=>gmdate('Y-m-d H:i:s'),
    ));
    $retainedSessionAccount='users/meet-retained-a-session-'.$runSuffix;
    $retainedSessionInsert=$wpdb->insert($p.'meet_participant_sessions',array(
        'uid'=>Identifier::uid(),'classroom_id'=>(int)$retainedPollFixture['classroom'],'conference_record_id'=>$retainedRecord,
        'participant_name'=>'participants/meet-retained-a-'.$runSuffix,'participant_type'=>'signedin',
        'participant_account_digest'=>CanonicalAttendanceIdempotency::evidence($retainedSessionAccount),
        'participant_session_name'=>'sessions/meet-retained-a-'.$runSuffix,
        'join_at_utc'=>gmdate('Y-m-d H:i:s',$retainedPollStartTs),'leave_at_utc'=>gmdate('Y-m-d H:i:s',$retainedPollStartTs+1400),
        'observed_at'=>gmdate('Y-m-d H:i:s'),'mapped_role'=>null,'mapped_participant_id'=>null,
        'mapping_state'=>'unverified','created_at'=>gmdate('Y-m-d H:i:s'),
    ));
    dzn_mas_assert($retainedSessionInsert===1,'retained A conference session fixture must insert');
    $retainedPollClaims=new MeetAttendanceClaimService($workspace);
    $retainedPollClaims->record((int)$retainedPollFixture['classroom'],'student',(int)$retainedPollOccurrence['student_id'],$retainedPollStartTs);
    wp_set_current_user(0);
    $retainedPollResult=$retainedPollFixture['service']->reconcileClassroom((int)$retainedPollFixture['classroom'],(string)$retainedPollFixture['record']);
    wp_set_current_user(1);
    dzn_mas_assert(($retainedPollResult['reconciled']??false)===true,'B poll with retained A conference must exit cleanly');
    dzn_mas_assert($mappingRoles($retainedPollFixture,array($retainedSessionAccount))===array(),'retained A conference session must not create a durable mapping during a B poll');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND provider_account_digest=%s",CanonicalAttendanceIdempotency::evidence($retainedSessionAccount)))===0,'retained A conference session must leave zero durable mapping rows after B poll');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5aa. Pre-change ready reference without durable organizer ownership preserves the active join
// link, is never backfilled from the current grant, and clearly routes attendance to manual review.
try{
    $clearLiaisonMappings();
    $legacyReadyOccurrence=$occurrence($histChain,'legacy-ready-unbound-space',7200);
    $legacyReadyJoin='https://meet.google.com/lea-cyyr-ead';
    $legacyReadyFixture=$meetFixture($histChain,$legacyReadyOccurrence,'legacy-ready-unbound',array(
        'space_binding'=>false,
        'reference_extra'=>array(
            'provider_object_reference'=>'event-legacy-ready-'.$runSuffix,
            'join_uri_reference'=>$legacyReadyJoin,
        ),
        'teacher_offset'=>0,'student_offset'=>60,
    ));
    $readyResult=(new GoogleWorkspaceClassroomService($workspace,new GoogleWorkspaceApiClient($workspace)))->ensureForLesson((int)$legacyReadyOccurrence['lesson_id'],(int)$legacyReadyOccurrence['version_id']);
    dzn_mas_assert(($readyResult['state']??'')==='ready'&&!empty($readyResult['idempotent']),'pre-change ready classroom must keep its active join path');
    dzn_mas_assert(($readyResult['join_uri_reference']??'')===$legacyReadyJoin,'pre-change ready reference must preserve its exact join URI');
    dzn_mas_assert(($readyResult['attendance_authority']??'')==='manual_review_required'&&($readyResult['attendance_reason']??'')===MeetOrganizerAuthority::REASON_SPACE,'pre-change unbound ready reference must route attendance to manual review without backfill');
    $legacyReadyRefRow=$workspace->reference((int)$legacyReadyFixture['classroom']);
    dzn_mas_assert($legacyReadyRefRow!==null,'pre-change ready reference row must remain active');
    $legacyReadyRefs=(new ProviderReferenceVault())->open('meet_classroom',(int)$legacyReadyFixture['classroom'],$legacyReadyRefRow);
    dzn_mas_assert(!isset($legacyReadyRefs['space_organizer_binding']),'pre-change ready reference must not be backfilled from the current grant');
    $legacyReadyAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$legacyReadyFixture['classroom']));
    dzn_mas_assert($legacyReadyAlert!==null&&(string)$legacyReadyAlert->detail_code===MeetOrganizerAuthority::REASON_SPACE&&str_contains((string)$legacyReadyAlert->detail_text,'Attendance review'),'pre-change ready alias must explicitly surface the manual attendance route');
    wp_set_current_user(0);
    $legacyReadyReconcile=$legacyReadyFixture['service']->reconcileClassroom((int)$legacyReadyFixture['classroom']);
    wp_set_current_user(1);
    dzn_mas_assert(($legacyReadyReconcile['reconciled']??false)===true,'pre-change unbound reconciliation must exit cleanly deferred');
    dzn_mas_assert($caseFor((int)$legacyReadyOccurrence['lesson_id'],(int)$legacyReadyOccurrence['version_id'])===null,'pre-change unbound reference must not admit automatic attendance evidence');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",(int)$legacyReadyOccurrence['lesson_id']))===0,'pre-change unbound reference must not produce an automatic delivered outcome');
    dzn_mas_assert($sessionStatesFor((int)$legacyReadyFixture['classroom'])===array('liaison_unresolved','liaison_unresolved'),'pre-change unbound sessions must stay liaison_unresolved');
    dzn_mas_assert(current_user_can(AdminAttendanceConfirmationService::CAPABILITY),'runtime administrator must hold the attendance review capability');
    $manualAttendance=(new AdminAttendanceConfirmationService())->confirm(
        (int)$legacyReadyOccurrence['lesson_id'],
        (int)$legacyReadyOccurrence['version_id'],
        array('evidence_channel'=>'staff_record','evidence_reference'=>'manual-review-'.$runSuffix,'observed_at'=>(string)$legacyReadyOccurrence['end']),
        dzn_mas_key('manual-attendance')
    );
    dzn_mas_assert(($manualAttendance['state']??'')==='settled','manual attendance confirmation must settle a pre-change unbound occurrence through the supported review route');
    dzn_mas_assert($outcomeCount((int)$legacyReadyOccurrence['lesson_id'])===1&&$lessonState((int)$legacyReadyOccurrence['lesson_id'])==='completed','manual review route must record delivered completion for the pre-change occurrence');
}finally{
    $clearLiaisonMappings();
}

// 5ab. A retained conference record hosted in an old A-owned space must not inherit the
// classroom's later B-owned space ownership when its timestamps overlap only organizer B.
try{
    $clearLiaisonMappings();
    $oldSpaceOccurrence=$occurrence($histChain,'retained-a-space-after-b-move',5000);
    $oldSpaceStartTs=strtotime((string)$oldSpaceOccurrence['start'].' UTC');
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-01-01 00:00:00','disconnected_at'=>'2026-02-01 00:00:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$oldSpaceStartTs-1000),'disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    $oldSpaceFixture=$meetFixture($histChain,$oldSpaceOccurrence,'retained-a-space-after-b',array(
        'student_offset'=>60,'teacher_offset'=>0,
    ));
    $oldSpaceName='spaces/meet-retired-a-'.$runSuffix;
    $oldSpaceBinding=MeetOrganizerAuthority::bindingReference((string)$legacyOuterConnection->uid,(string)$legacyOuterConnection->identity_digest);
    $oldSpaceSealed=(new ProviderReferenceVault())->seal('meet_classroom',(int)$oldSpaceFixture['classroom'],array(
        'space_name'=>$oldSpaceName,'space_origin'=>'app',
        'space_organizer'=>GoogleWorkspaceClassroomRule::organizerEmail(),
        'space_organizer_binding'=>$oldSpaceBinding,
    ));
    $oldSpaceRefInsert=$workspace->insertReference(array_merge($oldSpaceSealed,array(
        'uid'=>Identifier::uid(),'classroom_id'=>(int)$oldSpaceFixture['classroom'],'state'=>'retired','active_slot'=>null,
        'created_at'=>gmdate('Y-m-d H:i:s'),'created_by'=>0,'retired_at'=>gmdate('Y-m-d H:i:s'),'retired_by'=>0,
    )));
    dzn_mas_assert($oldSpaceRefInsert>0,'retained A-space historical reference fixture must insert');
    $oldSpaceRecordUpdate=$wpdb->update($p.'meet_conference_records',array('space_name'=>$oldSpaceName),array('classroom_id'=>(int)$oldSpaceFixture['classroom']));
    dzn_mas_assert($oldSpaceRecordUpdate===1,'retained A-space conference fixture must point at the history space');
    $oldSpaceClaims=new MeetAttendanceClaimService($workspace);
    $oldSpaceClaims->record((int)$oldSpaceFixture['classroom'],'teacher',(int)$oldSpaceOccurrence['teacher_id'],(int)$oldSpaceFixture['teacher_join_ts']);
    $oldSpaceClaims->record((int)$oldSpaceFixture['classroom'],'student',(int)$oldSpaceOccurrence['student_id'],(int)$oldSpaceFixture['student_join_ts']);
    wp_set_current_user(0);
    $oldSpaceResult=$oldSpaceFixture['service']->reconcileClassroom((int)$oldSpaceFixture['classroom']);
    wp_set_current_user(1);
    dzn_mas_assert(($oldSpaceResult['reconciled']??false)===true,'retained A-space conference must exit cleanly deferred');
    dzn_mas_assert($mappingRoles($oldSpaceFixture,array($oldSpaceFixture['teacher_account'],$oldSpaceFixture['student_account']))===array(),'retained A-space conference must not claim-map under B ownership');
    dzn_mas_assert($caseFor((int)$oldSpaceOccurrence['lesson_id'],(int)$oldSpaceOccurrence['version_id'])===null,'retained A-space conference must not create a canonical case under B');
    dzn_mas_assert($sessionStatesFor((int)$oldSpaceFixture['classroom'])===array('liaison_unresolved','liaison_unresolved'),'retained A-space sessions must be marked liaison_unresolved');
    $oldSpaceAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$oldSpaceFixture['classroom']));
    dzn_mas_assert($oldSpaceAlert!==null&&(string)$oldSpaceAlert->detail_code===MeetOrganizerAuthority::REASON_CONFERENCE,'retained A-space conference must surface organizer_conference_space_unverified');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",(int)$oldSpaceOccurrence['lesson_id']))===0,'retained A-space conference must not produce a provider-confirmed outcome');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5ac. Introductory occurrence binding must ignore a retained conference record hosted in a
// different (old) space than the classroom current sealed reference.
try{
    $clearLiaisonMappings();
    $oldIntroStart='2026-10-06 10:00:00';$oldIntroEnd='2026-10-06 10:30:00';
    $oldIntroFixture=$createIntroGraceFixture(
        'retained-old-space',
        $oldIntroStart,$oldIntroEnd,
        '2026-10-06 10:05:00','2026-10-06 10:35:00',
        'users/meet-intro-old-space-organizer-'.$runSuffix,
        'users/meet-intro-old-space-participant-'.$runSuffix
    );
    $oldIntroUpdate=$wpdb->update($p.'meet_conference_records',array('space_name'=>'spaces/meet-intro-retired-'.$runSuffix),array('classroom_id'=>(int)$oldIntroFixture['classroom']));
    dzn_mas_assert($oldIntroUpdate===1,'retained old intro conference fixture must update');
    $oldIntroResult=(new MeetIntroAttendanceService())->settleClassroom((int)$oldIntroFixture['classroom'],'2026-10-06 11:01:00');
    dzn_mas_assert(($oldIntroResult['state']??'')==='conference_record_required','intro occurrence binding must ignore a conference record in a different space');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d",(int)$oldIntroFixture['request']))===0,'old-space intro record must not produce a delivered outcome');
}finally{
    $clearLiaisonMappings();
}

// 5ad. Direct organizer join without a companion event must defer when organizer identity is not
// independently verified, both with no liaison mapping and after revoking the sole mapping.
try{
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-01-01 00:00:00','disconnected_at'=>'2026-02-01 00:00:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-10-07 09:40:00','disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
    $directNoLiaisonFixture=$createIntroGraceFixture(
        'direct-organizer-no-liaison',
        '2026-10-07 10:00:00','2026-10-07 10:30:00',
        '2026-10-07 10:00:00','2026-10-07 10:25:00',
        'users/meet-direct-organizer-no-liaison-'.$runSuffix,
        'users/meet-direct-genuine-no-liaison-'.$runSuffix
    );
    $directNoLiaisonResult=(new MeetIntroAttendanceService())->settleClassroom((int)$directNoLiaisonFixture['classroom'],'2026-10-07 11:01:00');
    dzn_mas_assert(($directNoLiaisonResult['state']??'')==='liaison_unresolved'&&($directNoLiaisonResult['reason']??'')===MeetOrganizerAuthority::REASON_LIAISON,'direct organizer join without a verified liaison must defer');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}booking_request_intro_outcomes WHERE booking_request_id=%d",(int)$directNoLiaisonFixture['request']))===0,'direct organizer join without a verified liaison must not produce a delivered outcome');
    dzn_mas_assert($mappingRoles($directNoLiaisonFixture,array($directNoLiaisonFixture['organizer_account'],$directNoLiaisonFixture['genuine_account']))===array(),'direct organizer join without a verified liaison must not map the organizer as a participant');

    $clearLiaisonMappings();
    $directOccurrence=$occurrence($histChain,'direct-organizer-revoked-liaison',7200);
    $directStartTs=strtotime((string)$directOccurrence['start'].' UTC');
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$directStartTs-1000),'disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    $directFixture=$meetFixture($histChain,$directOccurrence,'direct-organizer-revoked',array(
        'organizer'=>true,'student'=>false,'organizer_offset'=>0,'teacher_offset'=>60,'teacher_leave_offset'=>1400,
    ));
    $directLiaison=$mapLiaison('users/meet-direct-revoked-liaison-'.$runSuffix,'direct-revoked-liaison',$currentOrganizerBinding());
    $identity->revokeLiaison((int)$directLiaison['mapping_id'],'google_meet','direct-revoked-liaison-'.$runSuffix,dzn_mas_key('direct-revoked-liaison'));
    $directClaims=new MeetAttendanceClaimService($workspace);
    $directClaims->record((int)$directFixture['classroom'],'teacher',(int)$directFixture['teacher_id'],(int)$directFixture['teacher_join_ts']);
    wp_set_current_user(0);
    $directResult=$directFixture['service']->reconcileClassroom((int)$directFixture['classroom']);
    wp_set_current_user(1);
    dzn_mas_assert(($directResult['reconciled']??false)===true,'revoked-liaison direct organizer reconciliation must exit cleanly deferred');
    dzn_mas_assert($mappingRoles($directFixture,array($directFixture['organizer_account'],$directFixture['teacher_account']))===array(),'revoked-liaison direct organizer join must not map organizer or teacher');
    dzn_mas_assert($caseFor((int)$directOccurrence['lesson_id'],(int)$directOccurrence['version_id'])===null,'revoked-liaison direct organizer join must not create a canonical case');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",(int)$directOccurrence['lesson_id']))===0,'revoked-liaison direct organizer join must not produce a provider-confirmed outcome');
    dzn_mas_assert($sessionStatesFor((int)$directFixture['classroom'])===array('liaison_unresolved','liaison_unresolved'),'revoked-liaison direct organizer sessions must stay liaison_unresolved');
    $directAlert=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_recording_alerts WHERE classroom_id=%d AND state='open' AND alert_code='attendance_liaison_unresolved' ORDER BY id DESC LIMIT 1",(int)$directFixture['classroom']));
    dzn_mas_assert($directAlert!==null&&(string)$directAlert->detail_code===MeetOrganizerAuthority::REASON_LIAISON,'revoked-liaison direct organizer join must surface organizer_liaison_unverified');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

// 5ae. Canonical v3 assessment must measure co-presence within each conference: two authorized
// conferences for one occurrence with one overlapping solo attendee each must not become eligible,
// while genuine same-conference co-presence still settles.
try{
    $clearLiaisonMappings();
    $splitOccurrence=$occurrence($histChain,'canonical-split-conferences',5000);
    $splitStartTs=strtotime((string)$splitOccurrence['start'].' UTC');
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>'2026-01-01 00:00:00','disconnected_at'=>'2026-02-01 00:00:00',
    ),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array(
        'connected_at'=>gmdate('Y-m-d H:i:s',$splitStartTs-1000),'disconnected_at'=>null,
    ),array('id'=>(int)$legacyActiveConnection->id));
    $mapLiaison('users/meet-positive-organizer-5ae-'.$runSuffix,'positive-organizer-5ae',$currentOrganizerBinding());
    $splitFixture=$meetFixture($histChain,$splitOccurrence,'canonical-split-solo-a',array(
        'student'=>false,'teacher_offset'=>0,'teacher_leave_offset'=>1400,
    ));
    $splitSecondRecordName='conferenceRecords/meet-canonical-split-second-'.$runSuffix;
    $splitRecord=$workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>(int)$splitFixture['classroom'],
        'conference_record_name'=>$splitSecondRecordName,
        'space_name'=>(string)$splitFixture['space_name'],
        'start_time'=>(string)$splitOccurrence['start'],'end_time'=>(string)$splitOccurrence['end'],
        'recording_expected'=>0,'confirmation_version'=>null,'discovered_at'=>gmdate('Y-m-d H:i:s'),'created_at'=>gmdate('Y-m-d H:i:s'),
    ));
    wp_set_current_user(0);
    $splitFirst=$splitFixture['service']->reconcileClassroom((int)$splitFixture['classroom'],(string)$splitFixture['record']);
    wp_set_current_user(1);
    dzn_mas_assert(($splitFirst['reconciled']??false)===true,'first solo conference poll must reconcile');
    $splitSecondAccount='users/meet-canonical-split-solo-b-'.$runSuffix;
    $splitParticipant=$splitSecondRecordName.'/participants/solo-b-'.$runSuffix;
    $splitSession=$splitParticipant.'/participantSessions/solo-b-'.$runSuffix;
    $splitRfcStart=gmdate('Y-m-d\TH:i:s\Z',$splitStartTs);
    $splitRfcEnd=gmdate('Y-m-d\TH:i:s\Z',$splitStartTs+1400);
    $splitParticipants=array($splitSecondRecordName=>array(
        array('name'=>$splitParticipant,'signedinUser'=>array('user'=>$splitSecondAccount,'displayName'=>'Synthetic Split Solo B')),
    ));
    $splitSessions=array($splitParticipant=>array(array('name'=>$splitSession,'startTime'=>$splitRfcStart,'endTime'=>$splitRfcEnd)));
    $splitTransport=static function(string $method,string $uri,array $headers,?string $body) use($splitParticipants,$splitSessions):array{
        $path=(string)parse_url($uri,PHP_URL_PATH);
        if(str_ends_with($path,'/participants')){
            $rec=substr($path,strlen('/v2/'),-strlen('/participants'));
            if(isset($splitParticipants[$rec]))return array('status'=>200,'body'=>array('participants'=>$splitParticipants[$rec]),'raw'=>'{}');
        }
        if(str_ends_with($path,'/participantSessions')){
            $participant=substr($path,strlen('/v2/'),-strlen('/participantSessions'));
            if(isset($splitSessions[$participant]))return array('status'=>200,'body'=>array('participantSessions'=>$splitSessions[$participant]),'raw'=>'{}');
        }
        return array('status'=>404,'body'=>array(),'raw'=>'');
    };
    $splitApi=new GoogleWorkspaceApiClient($workspace,null,null,$splitTransport);
    $splitService=new MeetAttendanceService($workspace,$splitApi);
    wp_set_current_user(0);
    $splitSecond=$splitService->reconcileClassroom((int)$splitFixture['classroom'],$splitSecondRecordName);
    wp_set_current_user(1);
    dzn_mas_assert(($splitSecond['reconciled']??false)===true,'second solo conference poll must reconcile');
    $splitCase=$caseFor((int)$splitOccurrence['lesson_id'],(int)$splitOccurrence['version_id']);
    dzn_mas_assert($splitCase!==null&&!in_array((string)$splitCase->state,array('settlement_pending','settled'),true),'solo attendees in separate conferences must not become eligible or settle');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",(int)$splitOccurrence['lesson_id']))===0,'split-conference solo attendees must not produce a delivered outcome');
    $splitDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY id DESC LIMIT 1",(int)$splitCase->id));
    dzn_mas_assert($splitDecision!==null&&(int)$splitDecision->qualifying_overlap_seconds===0,'split-conference solo attendees must record zero qualifying co-presence');

    $coOccurrence=$occurrence($histChain,'canonical-same-conference-settle',5000);
    $coFixture=$meetFixture($histChain,$coOccurrence,'canonical-same-conference',array('teacher_offset'=>0,'student_offset'=>60));
    wp_set_current_user(0);
    $coResult=$coFixture['service']->reconcileClassroom((int)$coFixture['classroom']);
    wp_set_current_user(1);
    dzn_mas_assert(($coResult['reconciled']??false)===true,'same-conference co-presence poll must reconcile');
    $coCase=$caseFor((int)$coOccurrence['lesson_id'],(int)$coOccurrence['version_id']);
    dzn_mas_assert($coCase!==null&&(string)$coCase->state==='settled','same-conference co-presence must still settle after per-conference assessment');
    dzn_mas_assert($outcomeCount((int)$coOccurrence['lesson_id'])===1,'same-conference co-presence must record one delivered outcome');
}finally{
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyOuterConnectedAt,'disconnected_at'=>$legacyOuterDisconnectedAt),array('id'=>(int)$legacyOuterConnection->id));
    $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$legacyActiveConnectedAt,'disconnected_at'=>$legacyActiveDisconnectedAt),array('id'=>(int)$legacyActiveConnection->id));
    $clearLiaisonMappings();
}

$scopeChain=$chain();
$holdChain=$chain();

// 5af. Pre-upgrade pooled pending cases cannot settle on stale evidence; explicit adjudication and
// partially completed canonical truth remain distinct.
$directMapAccount=function(string $provider,string $role,int $participantId,string $account,string $label) use($identity):void{
    $identity->record(array(
        'provider_code'=>$provider,'participant_role'=>$role,'participant_id'=>$participantId,
        'provider_account_key'=>$account,'state'=>'verified',
        'provenance_reference'=>'direct-map-'.$label,'evidence_reference'=>'direct-map-'.$label.'-'.$participantId,
    ),dzn_mas_key('direct-map-'.$label));
};
$directProviderInput=function(array $o,string $provider,string $role,string $account,string $scope,string $label,string $observed):array{
    $startTs=strtotime((string)$o['start'].' UTC');
    return array(
        'provider_code'=>$provider,'participant_role'=>$role,'provider_account_key'=>$account,
        'provider_session_key'=>'direct-session-'.$label,
        'provider_event_key'=>'direct-event-'.$label,'provider_payload_key'=>'direct-payload-'.$label,
        'provider_scope_key'=>$scope,'provider_scope_verified'=>true,'observed_at'=>$observed,
        'join_at_utc'=>(string)$o['start'],'leave_at_utc'=>gmdate('Y-m-d H:i:s',$startTs+1400),
        'provenance_reference'=>$scope,'evidence_reference'=>'direct-evidence-'.$label,
    );
};
$directProviderIngest=function(array $o,array $input,string $commandKey) use($intake):array{
    return ProviderEvidenceSystemActor::run(fn()=> $intake->ingestProviderEvidence((int)$o['lesson_id'],(int)$o['version_id'],$input,$commandKey));
};
$directObserved=gmdate('Y-m-d H:i:s');

$pendingRecoveryOccurrence=$occurrence($scopeChain,'preupgrade-pending-split-recovery',5000);
$pendingRecoveryTeacher='acct-direct-pending-recovery-t-'.$runSuffix;
$pendingRecoveryStudent='acct-direct-pending-recovery-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$pendingRecoveryOccurrence['teacher_id'],$pendingRecoveryTeacher,'pending-recovery-t');
$directMapAccount('google_meet','student',(int)$pendingRecoveryOccurrence['student_id'],$pendingRecoveryStudent,'pending-recovery-s');
$directProviderIngest($pendingRecoveryOccurrence,$directProviderInput($pendingRecoveryOccurrence,'google_meet','teacher',$pendingRecoveryTeacher,'google-meet-conference:pending-recovery-a-'.$runSuffix,'pending-recovery-t',$directObserved),dzn_mas_key('direct-pending-recovery-t'));
$directProviderIngest($pendingRecoveryOccurrence,$directProviderInput($pendingRecoveryOccurrence,'google_meet','student',$pendingRecoveryStudent,'google-meet-conference:pending-recovery-b-'.$runSuffix,'pending-recovery-s',$directObserved),dzn_mas_key('direct-pending-recovery-s'));
$pendingRecoveryCase=$caseFor((int)$pendingRecoveryOccurrence['lesson_id'],(int)$pendingRecoveryOccurrence['version_id']);
dzn_mas_assert($pendingRecoveryCase!==null&&(string)$pendingRecoveryCase->state==='ready_for_review','split-conference evidence must begin in review under scoped assessment');
$pendingRecoveryCaseId=(int)$pendingRecoveryCase->id;
$pendingNow=gmdate('Y-m-d H:i:s');
$pendingStateUpdate=$wpdb->update($p.'canonical_attendance_cases',array('state'=>'settlement_pending','updated_at'=>$pendingNow),array('id'=>$pendingRecoveryCaseId));
dzn_mas_assert($pendingStateUpdate===1,'pre-upgrade pending fixture must simulate a stale settlement_pending state');
wp_set_current_user(0);
$pendingRecoveryPass=CanonicalAttendanceSettlementSystemActor::run(fn()=> (new CanonicalAttendanceIntakeService())->reconcilePendingSettlements(100));
wp_set_current_user(1);
dzn_mas_assert((int)($pendingRecoveryPass['examined']??0)>=1,'worker recovery must examine the stale pending case');
dzn_mas_assert((string)$caseFor((int)$pendingRecoveryOccurrence['lesson_id'],(int)$pendingRecoveryOccurrence['version_id'])->state==='ready_for_review','worker recovery must return pre-upgrade split-conference pending evidence to review');
dzn_mas_assert($outcomeCount((int)$pendingRecoveryOccurrence['lesson_id'])===0&&$lessonState((int)$pendingRecoveryOccurrence['lesson_id'])==='authorised','worker recovery must not false-deliver a stale pooled pending case');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_case_anomalies WHERE case_id=%d AND code='participants_below_two'",$pendingRecoveryCaseId))>=1,'worker recovery must record the current scoped anomaly on the returned case');
$pendingAdjudicateCase=$caseFor((int)$pendingRecoveryOccurrence['lesson_id'],(int)$pendingRecoveryOccurrence['version_id']);
$pendingAdjudicated=$intake->adjudicate($pendingRecoveryCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>(int)$pendingAdjudicateCase->case_version),dzn_mas_key('pending-recovery-adjudicate'));
dzn_mas_assert((string)$pendingAdjudicated['state']==='settled','explicit administrator adjudication must still settle a review case');
dzn_mas_assert((string)$caseFor((int)$pendingRecoveryOccurrence['lesson_id'],(int)$pendingRecoveryOccurrence['version_id'])->state==='settled'&&$outcomeCount((int)$pendingRecoveryOccurrence['lesson_id'])===1&&$lessonState((int)$pendingRecoveryOccurrence['lesson_id'])==='completed','administrator adjudication must record delivered truth and completion');

$pendingReplayOccurrence=$occurrence($scopeChain,'preupgrade-pending-split-replay',4800);
$pendingReplayTeacher='acct-direct-pending-replay-t-'.$runSuffix;
$pendingReplayStudent='acct-direct-pending-replay-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$pendingReplayOccurrence['teacher_id'],$pendingReplayTeacher,'pending-replay-t');
$directMapAccount('google_meet','student',(int)$pendingReplayOccurrence['student_id'],$pendingReplayStudent,'pending-replay-s');
$pendingReplayTeacherInput=$directProviderInput($pendingReplayOccurrence,'google_meet','teacher',$pendingReplayTeacher,'google-meet-conference:pending-replay-a-'.$runSuffix,'pending-replay-t',$directObserved);
$pendingReplayStudentInput=$directProviderInput($pendingReplayOccurrence,'google_meet','student',$pendingReplayStudent,'google-meet-conference:pending-replay-b-'.$runSuffix,'pending-replay-s',$directObserved);
$directProviderIngest($pendingReplayOccurrence,$pendingReplayTeacherInput,dzn_mas_key('direct-pending-replay-t'));
$pendingReplayStudentKey=dzn_mas_key('direct-pending-replay-s');
$directProviderIngest($pendingReplayOccurrence,$pendingReplayStudentInput,$pendingReplayStudentKey);
$pendingReplayCase=$caseFor((int)$pendingReplayOccurrence['lesson_id'],(int)$pendingReplayOccurrence['version_id']);
dzn_mas_assert($pendingReplayCase!==null&&(string)$pendingReplayCase->state==='ready_for_review','exact-replay fixture must begin in review under scoped assessment');
$pendingReplayStateUpdate=$wpdb->update($p.'canonical_attendance_cases',array('state'=>'settlement_pending','updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>(int)$pendingReplayCase->id));
dzn_mas_assert($pendingReplayStateUpdate===1,'pre-upgrade pending replay fixture must simulate stale pending state');
$pendingReplayResult=$intake->ingestProviderEvidence((int)$pendingReplayOccurrence['lesson_id'],(int)$pendingReplayOccurrence['version_id'],$pendingReplayStudentInput,$pendingReplayStudentKey);
dzn_mas_assert((string)($pendingReplayResult['state']??'')==='ready_for_review','exact ingest replay must not settle a stale pooled pending case');
dzn_mas_assert(empty($pendingReplayResult['settlement'])&&$outcomeCount((int)$pendingReplayOccurrence['lesson_id'])===0&&$lessonState((int)$pendingReplayOccurrence['lesson_id'])==='authorised','exact replay must not create delivered truth for stale pooled evidence');
dzn_mas_assert((string)$caseFor((int)$pendingReplayOccurrence['lesson_id'],(int)$pendingReplayOccurrence['version_id'])->state==='ready_for_review','exact replay must return the stale pending case to review');

$partialOccurrence=$occurrence($scopeChain,'preupgrade-pending-partial-truth',4600);
$partialTeacher='acct-direct-partial-t-'.$runSuffix;
$partialStudent='acct-direct-partial-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$partialOccurrence['teacher_id'],$partialTeacher,'partial-t');
$directMapAccount('google_meet','student',(int)$partialOccurrence['student_id'],$partialStudent,'partial-s');
$directProviderIngest($partialOccurrence,$directProviderInput($partialOccurrence,'google_meet','teacher',$partialTeacher,'google-meet-conference:partial-a-'.$runSuffix,'partial-t',$directObserved),dzn_mas_key('direct-partial-t'));
$directProviderIngest($partialOccurrence,$directProviderInput($partialOccurrence,'google_meet','student',$partialStudent,'google-meet-conference:partial-b-'.$runSuffix,'partial-s',$directObserved),dzn_mas_key('direct-partial-s'));
$partialCase=$caseFor((int)$partialOccurrence['lesson_id'],(int)$partialOccurrence['version_id']);
$partialStateUpdate=$wpdb->update($p.'canonical_attendance_cases',array('state'=>'settlement_pending','updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>(int)$partialCase->id));
dzn_mas_assert($partialStateUpdate===1,'partial-settlement fixture must simulate stale pending state');
$partialDelivery=$delivery->record((int)$partialOccurrence['lesson_id'],'authorised',array(
    'outcome_code'=>'delivered','reason_code'=>'synthetic_existing_partial_truth',
    'evidence_channel'=>'authenticated_platform','evidence_reference'=>'partial-existing-'.$runSuffix,
    'evidence_at'=>gmdate('Y-m-d H:i:s'),
),dzn_mas_key('partial-delivery'));
dzn_mas_assert($outcomeCount((int)$partialOccurrence['lesson_id'])===1&&$lessonState((int)$partialOccurrence['lesson_id'])==='authorised','partial fixture must have delivered truth without completion');
wp_set_current_user(0);
$partialRecovery=CanonicalAttendanceSettlementSystemActor::run(fn()=> (new CanonicalAttendanceIntakeService())->reconcilePendingSettlements(100));
wp_set_current_user(1);
dzn_mas_assert((int)($partialRecovery['settled']??0)>=1,'worker recovery must converge an existing delivered truth to completion');
dzn_mas_assert($outcomeCount((int)$partialOccurrence['lesson_id'])===1&&(string)$outcome((int)$partialOccurrence['lesson_id'])->outcome_code==='delivered','partial recovery must not duplicate or undo the existing canonical outcome');
dzn_mas_assert((string)$caseFor((int)$partialOccurrence['lesson_id'],(int)$partialOccurrence['version_id'])->state==='settled'&&$lessonState((int)$partialOccurrence['lesson_id'])==='completed','partial recovery must complete the Lesson once');

// 5ag. Frozen v1/v2 legacy cases stay scoped to verified conferences while keeping timing rules.
$legacyV1Insert=$wpdb->insert($p.'canonical_attendance_cutover_policies',array(
    'uid'=>Identifier::uid(),'policy_version'=>'canonical_attendance_cutover_v1',
    'cutover_utc'=>gmdate('Y-m-d H:i:s',time()-9000),
    'rule_version'=>'canonical_attendance_overlap_v1',
    'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
    'pre_grace_seconds'=>3600,'post_grace_seconds'=>3600,
    'created_at'=>gmdate('Y-m-d H:i:s'),'created_by'=>1,
));
dzn_mas_assert($legacyV1Insert!==false,'legacy v1 cutover policy fixture must insert');
$legacyScopeRun=function(string $label,int $pastSeconds,string $ruleVersion,bool $split) use($scopeChain,$occurrence,$directMapAccount,$directProviderInput,$directProviderIngest,$caseFor,$intake,$runSuffix,$directObserved,$wpdb,$p,$outcomeCount,$lessonState,$decisionCount,$evidenceCount):array{
    $o=$occurrence($scopeChain,$label,$pastSeconds);
    $teacher='acct-legacy-'.$label.'-t-'.$runSuffix;
    $student='acct-legacy-'.$label.'-s-'.$runSuffix;
    $directMapAccount('google_meet','teacher',(int)$o['teacher_id'],$teacher,$label.'-t');
    $directMapAccount('google_meet','student',(int)$o['student_id'],$student,$label.'-s');
    $teacherScope='google-meet-conference:'.$label.'-a-'.$runSuffix;
    $studentScope=$split?'google-meet-conference:'.$label.'-b-'.$runSuffix:$teacherScope;
    $directProviderIngest($o,$directProviderInput($o,'google_meet','teacher',$teacher,$teacherScope,$label.'-t',$directObserved),dzn_mas_key('legacy-'.$label.'-t'));
    $studentResult=$directProviderIngest($o,$directProviderInput($o,'google_meet','student',$student,$studentScope,$label.'-s',$directObserved),dzn_mas_key('legacy-'.$label.'-s'));
    $case=$caseFor((int)$o['lesson_id'],(int)$o['version_id']);
    dzn_mas_assert($case!==null&&(string)$case->rule_version===$ruleVersion,'legacy fixture must be admitted under the frozen rule '.$ruleVersion);
    if($split){
        dzn_mas_assert((string)$case->state==='ready_for_review','frozen '.$ruleVersion.' split-conference evidence must remain in review');
        dzn_mas_assert($outcomeCount((int)$o['lesson_id'])===0&&$lessonState((int)$o['lesson_id'])==='authorised','frozen '.$ruleVersion.' split-conference evidence must not settle');
        $assessmentDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY id DESC LIMIT 1",(int)$case->id));
        dzn_mas_assert($assessmentDecision!==null&&(int)$assessmentDecision->qualifying_overlap_seconds===0,'frozen '.$ruleVersion.' split-conference evidence must record zero qualifying overlap');
        dzn_mas_assert(in_array('overlap_below_threshold',$wpdb->get_col($wpdb->prepare("SELECT code FROM {$p}canonical_attendance_case_anomalies WHERE case_id=%d",(int)$case->id)),true),'frozen '.$ruleVersion.' split-conference evidence must record the below-threshold anomaly');
    }else{
        dzn_mas_assert(($studentResult['settlement_pending']??false)===true,'frozen '.$ruleVersion.' same-conference evidence must be eligible pending settlement');
        $settled=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending((int)$case->id));
        dzn_mas_assert((string)($settled['state']??'')==='settled','frozen '.$ruleVersion.' same-conference evidence must settle through the settlement actor');
        dzn_mas_assert($outcomeCount((int)$o['lesson_id'])===1&&$lessonState((int)$o['lesson_id'])==='completed','frozen '.$ruleVersion.' same-conference evidence must record delivered truth and completion');
    }
    return array($o,$case);
};
[$legacyV1SplitOccurrence,$legacyV1SplitCase]=$legacyScopeRun('legacy-v1-split',8500,'canonical_attendance_overlap_v1',true);
[$legacyV1SameOccurrence,$legacyV1SameCase]=$legacyScopeRun('legacy-v1-same',8300,'canonical_attendance_overlap_v1',false);
[$legacyV2SplitOccurrence,$legacyV2SplitCase]=$legacyScopeRun('legacy-v2-split',7000,'canonical_attendance_overlap_v2',true);
[$legacyV2SameOccurrence,$legacyV2SameCase]=$legacyScopeRun('legacy-v2-same',6900,'canonical_attendance_overlap_v2',false);

// 5ah. Canonical provider scope proof for LiveKit room instances in the active runtime gate.
$livekitMap=function(string $role,int $participantId,string $account,string $label) use($identity):void{
    $identity->record(array(
        'provider_code'=>'livekit','participant_role'=>$role,'participant_id'=>$participantId,
        'provider_account_key'=>$account,'state'=>'verified',
        'provenance_reference'=>'livekit-direct-map-'.$label,'evidence_reference'=>'livekit-direct-map-'.$label.'-'.$participantId,
    ),dzn_mas_key('livekit-direct-map-'.$label));
};
$livekitScope=function(string $label,string $instance) use($runSuffix):string{
    $roomSidDigest=hash('sha256','livekit-room-sid-'.$instance.'-'.$runSuffix);
    return 'livekit-room-instance:dzn-'.$label.'-'.$runSuffix.':'.$roomSidDigest;
};
$livekitOccurrence=$occurrence($scopeChain,'livekit-same-room-instance',4400);
$livekitTeacher='acct-livekit-same-t-'.$runSuffix;
$livekitStudent='acct-livekit-same-s-'.$runSuffix;
$livekitMap('teacher',(int)$livekitOccurrence['teacher_id'],$livekitTeacher,'same-t');
$livekitMap('student',(int)$livekitOccurrence['student_id'],$livekitStudent,'same-s');
$livekitSameScope=$livekitScope('room-same','room-instance-same');
$livekitTeacherResult=$directProviderIngest($livekitOccurrence,$directProviderInput($livekitOccurrence,'livekit','teacher',$livekitTeacher,$livekitSameScope,'livekit-same-t',$directObserved),dzn_mas_key('livekit-same-t'));
$livekitStudentResult=$directProviderIngest($livekitOccurrence,$directProviderInput($livekitOccurrence,'livekit','student',$livekitStudent,$livekitSameScope,'livekit-same-s',$directObserved),dzn_mas_key('livekit-same-s'));
$livekitSameCase=$caseFor((int)$livekitOccurrence['lesson_id'],(int)$livekitOccurrence['version_id']);
dzn_mas_assert($livekitSameCase!==null&&(string)$livekitSameCase->state==='settlement_pending','two distinct LiveKit connections in one verified room instance must become eligible pending settlement');
dzn_mas_assert(($livekitStudentResult['settlement_pending']??false)===true,'LiveKit same-room-instance eligibility must be handed to the settlement actor');
$livekitSettled=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending((int)$livekitSameCase->id));
dzn_mas_assert((string)($livekitSettled['state']??'')==='settled'&&$outcomeCount((int)$livekitOccurrence['lesson_id'])===1&&$lessonState((int)$livekitOccurrence['lesson_id'])==='completed','LiveKit same-room-instance eligibility must settle once');
$livekitSplitOccurrence=$occurrence($scopeChain,'livekit-separate-room-instances',4200);
$livekitSplitTeacher='acct-livekit-split-t-'.$runSuffix;
$livekitSplitStudent='acct-livekit-split-s-'.$runSuffix;
$livekitMap('teacher',(int)$livekitSplitOccurrence['teacher_id'],$livekitSplitTeacher,'split-t');
$livekitMap('student',(int)$livekitSplitOccurrence['student_id'],$livekitSplitStudent,'split-s');
$directProviderIngest($livekitSplitOccurrence,$directProviderInput($livekitSplitOccurrence,'livekit','teacher',$livekitSplitTeacher,$livekitScope('room-split-a','instance-a'),'livekit-split-t',$directObserved),dzn_mas_key('livekit-split-t'));
$naturalLivekitResult=$directProviderIngest($livekitSplitOccurrence,$directProviderInput($livekitSplitOccurrence,'livekit','student',$livekitSplitStudent,$livekitScope('room-split-b','instance-b'),'livekit-split-s',$directObserved),dzn_mas_key('livekit-split-s'));
$livekitSplitCase=$caseFor((int)$livekitSplitOccurrence['lesson_id'],(int)$livekitSplitOccurrence['version_id']);
dzn_mas_assert($livekitSplitCase!==null&&(string)$livekitSplitCase->state==='ready_for_review','solo LiveKit attendees in separate room instances must remain in review');
dzn_mas_assert(($naturalLivekitResult['settlement_pending']??true)===false&&$outcomeCount((int)$livekitSplitOccurrence['lesson_id'])===0,'separate LiveKit room instances must not settle');
$livekitSplitDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY id DESC LIMIT 1",(int)$livekitSplitCase->id));
dzn_mas_assert($livekitSplitDecision!==null&&(int)$livekitSplitDecision->qualifying_overlap_seconds===0,'separate LiveKit room instances must record zero co-presence');
dzn_mas_assert(in_array('participants_below_two',$wpdb->get_col($wpdb->prepare("SELECT code FROM {$p}canonical_attendance_case_anomalies WHERE case_id=%d",(int)$livekitSplitCase->id)),true),'separate LiveKit room instances must record participants_below_two');

// 5ai. Explicit verified Meet scopes are authoritative even when immutable provenance is shared.
wp_set_current_user(1);
$explicitScopeOccurrence=$occurrence($holdChain,'meet-explicit-scopes-shared-provenance',2800);
$explicitTeacher='acct-explicit-scope-t-'.$runSuffix;
$explicitStudent='acct-explicit-scope-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$explicitScopeOccurrence['teacher_id'],$explicitTeacher,'explicit-scope-t');
$directMapAccount('google_meet','student',(int)$explicitScopeOccurrence['student_id'],$explicitStudent,'explicit-scope-s');
$sharedProvenanceReference='google-meet-conference:shared-provenance-'.$runSuffix;
$explicitTeacherInput=$directProviderInput($explicitScopeOccurrence,'google_meet','teacher',$explicitTeacher,'google-meet-conference:explicit-scope-a-'.$runSuffix,'explicit-scope-t',$directObserved);
$explicitStudentInput=$directProviderInput($explicitScopeOccurrence,'google_meet','student',$explicitStudent,'google-meet-conference:explicit-scope-b-'.$runSuffix,'explicit-scope-s',$directObserved);
$explicitTeacherInput['provenance_reference']=$sharedProvenanceReference;
$explicitStudentInput['provenance_reference']=$sharedProvenanceReference;
$directProviderIngest($explicitScopeOccurrence,$explicitTeacherInput,dzn_mas_key('explicit-scope-t'));
$directProviderIngest($explicitScopeOccurrence,$explicitStudentInput,dzn_mas_key('explicit-scope-s'));
$explicitScopeCase=$caseFor((int)$explicitScopeOccurrence['lesson_id'],(int)$explicitScopeOccurrence['version_id']);
dzn_mas_assert($explicitScopeCase!==null&&(string)$explicitScopeCase->state==='ready_for_review','distinct explicit Meet scopes with shared provenance must not become eligible');
dzn_mas_assert($outcomeCount((int)$explicitScopeOccurrence['lesson_id'])===0,'distinct explicit Meet scopes with shared provenance must not settle');
$explicitScopeDigests=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT provider_session_digest FROM {$p}canonical_attendance_evidence WHERE case_id=%d AND evidence_kind='provider_interval' ORDER BY id",(int)$explicitScopeCase->id));
dzn_mas_assert(count($explicitScopeDigests)===2,'explicit Meet scope metadata must be stored separately per conference');
foreach($explicitScopeDigests as$digest)dzn_mas_assert(preg_match('/^s[a-f0-9]{63}$/D',(string)$digest)===1,'explicit Meet scope must carry its marked keyed scope digest');
$explicitDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY id DESC LIMIT 1",(int)$explicitScopeCase->id));
dzn_mas_assert($explicitDecision!==null&&(int)$explicitDecision->qualifying_overlap_seconds===0,'shared provenance must not override distinct explicit Meet scopes');
dzn_mas_assert(in_array('participants_below_two',$wpdb->get_col($wpdb->prepare("SELECT code FROM {$p}canonical_attendance_case_anomalies WHERE case_id=%d",(int)$explicitScopeCase->id)),true),'distinct explicit Meet scopes must record participants_below_two');

// 5aj. Genuine pre-upgrade decisions remain reviewable, completion-only recovery cannot publish
// or correct delivery under a concurrent correction, and historical omitted-provenance replay converges.
$setLastAssessmentOverlap=function(int $caseId,int $overlap) use($wpdb,$p):void{
    $id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY decision_sequence DESC,id DESC LIMIT 1",$caseId));
    dzn_mas_assert($id>0,'assessment decision fixture required');
    $wpdb->update($p.'canonical_attendance_decisions',array('qualifying_overlap_seconds'=>$overlap,'decision_basis'=>'automatically_eligible'),array('id'=>$id));
};
$convertMeetEvidenceToLegacy=function(int $caseId) use($wpdb,$p,$runSuffix):void{
    $rows=$wpdb->get_results($wpdb->prepare("SELECT id FROM {$p}canonical_attendance_evidence WHERE case_id=%d AND evidence_kind='provider_interval' ORDER BY id",$caseId))?:array();
    dzn_mas_assert(count($rows)>=2,'legacy Meet evidence fixture requires two provider rows');
    foreach($rows as$index=>$row){
        $legacy=hash('sha256','legacy-meet-session-'.$caseId.'-'.(int)$row->id.'-'.$index.'-'.$runSuffix);
        $updated=$wpdb->update($p.'canonical_attendance_evidence',array('provider_session_digest'=>$legacy),array('id'=>(int)$row->id));
        dzn_mas_assert($updated===1,'legacy Meet session digest fixture update must succeed');
    }
};
$historicalSettledOccurrence=$occurrence($holdChain,'historical-pooled-meet-settled',2600);
$historicalSettledTeacher='acct-hist-settled-t-'.$runSuffix;
$historicalSettledStudent='acct-hist-settled-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$historicalSettledOccurrence['teacher_id'],$historicalSettledTeacher,'hist-settled-t');
$directMapAccount('google_meet','student',(int)$historicalSettledOccurrence['student_id'],$historicalSettledStudent,'hist-settled-s');
$directProviderIngest($historicalSettledOccurrence,$directProviderInput($historicalSettledOccurrence,'google_meet','teacher',$historicalSettledTeacher,'google-meet-conference:hist-settled-a-'.$runSuffix,'hist-settled-t',$directObserved),dzn_mas_key('hist-settled-t'));
$directProviderIngest($historicalSettledOccurrence,$directProviderInput($historicalSettledOccurrence,'google_meet','student',$historicalSettledStudent,'google-meet-conference:hist-settled-b-'.$runSuffix,'hist-settled-s',$directObserved),dzn_mas_key('hist-settled-s'));
$historicalSettledCase=$caseFor((int)$historicalSettledOccurrence['lesson_id'],(int)$historicalSettledOccurrence['version_id']);
dzn_mas_assert($historicalSettledCase!==null,'historical settled fixture must create a case');
$convertMeetEvidenceToLegacy((int)$historicalSettledCase->id);
$setLastAssessmentOverlap((int)$historicalSettledCase->id,1400);
$historicalAdjudicated=$intake->adjudicate((int)$historicalSettledCase->id,array('adjudication'=>'settle_delivered','expected_case_version'=>(int)$historicalSettledCase->case_version),dzn_mas_key('historical-settled-adjudicate'));
dzn_mas_assert((string)$historicalAdjudicated['state']==='settled'&&$outcomeCount((int)$historicalSettledOccurrence['lesson_id'])===1,'historical settled fixture must hold genuine canonical delivered truth');
$historicalSettledRead=$read->forOccurrence((int)$historicalSettledOccurrence['lesson_id'],(int)$historicalSettledOccurrence['version_id']);
dzn_mas_assert((string)$historicalSettledRead['case']['state']==='settled'&&(string)$historicalSettledRead['canonical_truth']['effective_outcome']==='delivered','historical pooled settled case must remain readable with its canonical truth');
dzn_mas_assert((int)$historicalSettledRead['assessment']['recorded_overlap_seconds']===1400&&(int)$historicalSettledRead['assessment']['qualifying_overlap_seconds']===0,'historical settled read must present the stored decision overlap separately from current scoped reassessment');
dzn_mas_assert($historicalSettledRead['assessment']['historical_assessment_format']===true&&$historicalSettledRead['assessment']['legacy_scope_evidence']===true&&$historicalSettledRead['assessment']['reassessment_matches_recorded']===false,'historical settled read must identify the legacy assessment format and divergence');

$historicalReviewOccurrence=$occurrence($holdChain,'historical-pooled-meet-review',2400);
$historicalReviewTeacher='acct-hist-review-t-'.$runSuffix;
$historicalReviewStudent='acct-hist-review-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$historicalReviewOccurrence['teacher_id'],$historicalReviewTeacher,'hist-review-t');
$directMapAccount('google_meet','student',(int)$historicalReviewOccurrence['student_id'],$historicalReviewStudent,'hist-review-s');
$directProviderIngest($historicalReviewOccurrence,$directProviderInput($historicalReviewOccurrence,'google_meet','teacher',$historicalReviewTeacher,'google-meet-conference:hist-review-a-'.$runSuffix,'hist-review-t',$directObserved),dzn_mas_key('hist-review-t'));
$directProviderIngest($historicalReviewOccurrence,$directProviderInput($historicalReviewOccurrence,'google_meet','student',$historicalReviewStudent,'google-meet-conference:hist-review-b-'.$runSuffix,'hist-review-s',$directObserved),dzn_mas_key('hist-review-s'));
$historicalReviewCase=$caseFor((int)$historicalReviewOccurrence['lesson_id'],(int)$historicalReviewOccurrence['version_id']);
dzn_mas_assert($historicalReviewCase!==null,'historical review fixture must create a case');
$convertMeetEvidenceToLegacy((int)$historicalReviewCase->id);
$setLastAssessmentOverlap((int)$historicalReviewCase->id,1400);
$historicalReviewRead=$read->forOccurrence((int)$historicalReviewOccurrence['lesson_id'],(int)$historicalReviewOccurrence['version_id']);
dzn_mas_assert((string)$historicalReviewRead['case']['state']==='ready_for_review','historical pooled review case must remain readable');
dzn_mas_assert((int)$historicalReviewRead['assessment']['recorded_overlap_seconds']===1400&&(int)$historicalReviewRead['assessment']['qualifying_overlap_seconds']===0&&$historicalReviewRead['assessment']['historical_assessment_format']===true,'historical review read must expose the historical decision and current reassessment separately');
dzn_mas_assert($outcomeCount((int)$historicalReviewOccurrence['lesson_id'])===0,'historical review read must not create delivery truth');

$historicalLivekitOccurrence=$occurrence($holdChain,'historical-livekit-without-scope',2200);
$historicalLivekitTeacher='acct-hist-lk-t-'.$runSuffix;
$historicalLivekitStudent='acct-hist-lk-s-'.$runSuffix;
$livekitMap('teacher',(int)$historicalLivekitOccurrence['teacher_id'],$historicalLivekitTeacher,'hist-lk-t');
$livekitMap('student',(int)$historicalLivekitOccurrence['student_id'],$historicalLivekitStudent,'hist-lk-s');
$historicalLivekitScope=$livekitScope('hist-room','hist-instance');
$directProviderIngest($historicalLivekitOccurrence,$directProviderInput($historicalLivekitOccurrence,'livekit','teacher',$historicalLivekitTeacher,$historicalLivekitScope,'hist-lk-t',$directObserved),dzn_mas_key('hist-lk-t'));
$directProviderIngest($historicalLivekitOccurrence,$directProviderInput($historicalLivekitOccurrence,'livekit','student',$historicalLivekitStudent,$historicalLivekitScope,'hist-lk-s',$directObserved),dzn_mas_key('hist-lk-s'));
$historicalLivekitCase=$caseFor((int)$historicalLivekitOccurrence['lesson_id'],(int)$historicalLivekitOccurrence['version_id']);
dzn_mas_assert($historicalLivekitCase!==null&&(string)$historicalLivekitCase->state==='settlement_pending','historical LiveKit fixture must begin pending');
$livekitRowsCleared=$wpdb->query($wpdb->prepare("UPDATE {$p}canonical_attendance_evidence SET provider_session_digest=NULL WHERE case_id=%d AND evidence_kind='provider_interval'",(int)$historicalLivekitCase->id));
dzn_mas_assert($livekitRowsCleared!==false,'historical LiveKit scope-removal fixture update must succeed');
$setLastAssessmentOverlap((int)$historicalLivekitCase->id,1400);
$historicalLivekitRead=$read->forOccurrence((int)$historicalLivekitOccurrence['lesson_id'],(int)$historicalLivekitOccurrence['version_id']);
dzn_mas_assert((string)$historicalLivekitRead['case']['state']==='settlement_pending'&&(int)$historicalLivekitRead['assessment']['recorded_overlap_seconds']===1400&&(int)$historicalLivekitRead['assessment']['qualifying_overlap_seconds']===0,'historical LiveKit case lacking the new scope field must remain readable with separate historical and current assessment');
dzn_mas_assert($historicalLivekitRead['assessment']['historical_assessment_format']===true&&$historicalLivekitRead['assessment']['legacy_scope_evidence']===true,'historical LiveKit read must identify the legacy assessment format');
dzn_mas_assert($outcomeCount((int)$historicalLivekitOccurrence['lesson_id'])===0,'historical LiveKit read must not publish delivery');

$omittedOccurrence=$occurrence($holdChain,'preupgrade-omitted-provenance-replay',2000);
$omittedAccount='acct-preupgrade-omitted-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$omittedOccurrence['teacher_id'],$omittedAccount,'preupgrade-omitted');
$omittedEvent='preupgrade-omitted-event-'.$runSuffix;
$omittedPayload='preupgrade-omitted-payload-'.$runSuffix;
$omittedLeave=gmdate('Y-m-d H:i:s',strtotime((string)$omittedOccurrence['start'].' UTC')+1400);
$omittedInput=array(
    'provider_code'=>'google_meet','provider_account_key'=>$omittedAccount,'participant_role'=>'teacher',
    'provider_event_key'=>$omittedEvent,'provider_payload_key'=>$omittedPayload,
    'observed_at'=>$directObserved,'join_at_utc'=>(string)$omittedOccurrence['start'],'leave_at_utc'=>$omittedLeave,
    'evidence_reference'=>'preupgrade-omitted-evidence-'.$runSuffix,
);
$omittedKey=dzn_mas_key('preupgrade-omitted');
$omittedFirst=$intake->ingestProviderEvidence((int)$omittedOccurrence['lesson_id'],(int)$omittedOccurrence['version_id'],$omittedInput,$omittedKey);
$omittedCase=$caseFor((int)$omittedOccurrence['lesson_id'],(int)$omittedOccurrence['version_id']);
dzn_mas_assert($omittedCase!==null,'omitted-provenance fixture must create a case');
$omittedEventDigest=CanonicalAttendanceIdempotency::providerEventKey($omittedEvent);
$omittedEvidenceRow=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_evidence WHERE provider_event_key_digest=%s",$omittedEventDigest));
dzn_mas_assert($omittedEvidenceRow!==null&&$omittedEvidenceRow->provenance_digest===null,'new omitted-provenance evidence must not hash the per-event key as provenance');
$legacyOmittedProvenance=CanonicalAttendanceIdempotency::evidence($omittedEvent);
$wpdb->update($p.'canonical_attendance_evidence',array('provenance_digest'=>$legacyOmittedProvenance),array('id'=>(int)$omittedEvidenceRow->id));
$oldOmittedFacts=array(
    'domain'=>'canonical_attendance_v1','operation'=>'ingest_provider_evidence',
    'case_id'=>(int)$omittedCase->id,'lesson_id'=>(int)$omittedOccurrence['lesson_id'],'schedule_version_id'=>(int)$omittedOccurrence['version_id'],
    'provider_code'=>'google_meet','provider_account_digest'=>CanonicalAttendanceIdempotency::evidence($omittedAccount),
    'provider_event_key_digest'=>$omittedEventDigest,
    'provider_payload_digest'=>CanonicalAttendanceIdempotency::providerPayload($omittedPayload),
    'participant_role'=>'teacher','join_at_utc'=>(string)$omittedOccurrence['start'],'leave_at_utc'=>$omittedLeave,
    'observed_at'=>$directObserved,'provenance_digest'=>$legacyOmittedProvenance,
);
$oldOmittedPayloadDigest=CanonicalAttendanceIdempotency::payload($oldOmittedFacts);
$omittedCommandDigest=CanonicalAttendanceIdempotency::key($omittedKey);
$omittedCommandUpdated=$wpdb->update($p.'canonical_attendance_commands',array('command_payload_digest'=>$oldOmittedPayloadDigest),array('command_key_digest'=>$omittedCommandDigest));
dzn_mas_assert($omittedCommandUpdated===1,'pre-upgrade omitted-provenance command fixture must update');
$omittedEvidenceBefore=$evidenceCount((int)$omittedCase->id);
$omittedCommandsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands");
$omittedDecisionsBefore=$decisionCount((int)$omittedCase->id);
$omittedReplay=$intake->ingestProviderEvidence((int)$omittedOccurrence['lesson_id'],(int)$omittedOccurrence['version_id'],$omittedInput,$omittedKey);
dzn_mas_assert(!empty($omittedReplay['idempotent'])&&(int)($omittedReplay['evidence_id']??0)===(int)$omittedEvidenceRow->id,'pre-upgrade omitted-provenance exact replay must converge idempotently without conflict');
dzn_mas_assert($evidenceCount((int)$omittedCase->id)===$omittedEvidenceBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands")===$omittedCommandsBefore&&$decisionCount((int)$omittedCase->id)===$omittedDecisionsBefore,'pre-upgrade omitted-provenance replay must not duplicate evidence, commands or decisions');
$omittedEvidenceAfter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_evidence WHERE id=%d",(int)$omittedEvidenceRow->id));
dzn_mas_assert($omittedEvidenceAfter!==null&&hash_equals($legacyOmittedProvenance,(string)$omittedEvidenceAfter->provenance_digest),'pre-upgrade omitted-provenance replay must not rewrite stored evidence');

$recoveryRaceOccurrence=$occurrence($holdChain,'completion-only-recovery-race',1800);
$recoveryRaceTeacher='acct-recovery-race-t-'.$runSuffix;
$recoveryRaceStudent='acct-recovery-race-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$recoveryRaceOccurrence['teacher_id'],$recoveryRaceTeacher,'recovery-race-t');
$directMapAccount('google_meet','student',(int)$recoveryRaceOccurrence['student_id'],$recoveryRaceStudent,'recovery-race-s');
$directProviderIngest($recoveryRaceOccurrence,$directProviderInput($recoveryRaceOccurrence,'google_meet','teacher',$recoveryRaceTeacher,'google-meet-conference:recovery-race-a-'.$runSuffix,'recovery-race-t',$directObserved),dzn_mas_key('recovery-race-t'));
$directProviderIngest($recoveryRaceOccurrence,$directProviderInput($recoveryRaceOccurrence,'google_meet','student',$recoveryRaceStudent,'google-meet-conference:recovery-race-b-'.$runSuffix,'recovery-race-s',$directObserved),dzn_mas_key('recovery-race-s'));
$recoveryRaceCase=$caseFor((int)$recoveryRaceOccurrence['lesson_id'],(int)$recoveryRaceOccurrence['version_id']);
dzn_mas_assert($recoveryRaceCase!==null,'completion-only race fixture must create a case');
$recoveryRaceCaseId=(int)$recoveryRaceCase->id;
$wpdb->update($p.'canonical_attendance_cases',array('state'=>'settlement_pending','updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>$recoveryRaceCaseId));
$delivery->record((int)$recoveryRaceOccurrence['lesson_id'],'authorised',array(
    'outcome_code'=>'delivered','reason_code'=>'synthetic_completion_only_recovery_race',
    'evidence_channel'=>'authenticated_platform','evidence_reference'=>'recovery-race-delivered-'.$runSuffix,
    'evidence_at'=>gmdate('Y-m-d H:i:s'),
),dzn_mas_key('recovery-race-delivered'));
$raceDeliveredOutcome=$outcome((int)$recoveryRaceOccurrence['lesson_id']);
dzn_mas_assert($raceDeliveredOutcome!==null&&(string)$raceDeliveredOutcome->outcome_code==='delivered'&&$outcomeCount((int)$recoveryRaceOccurrence['lesson_id'])===1&&$lessonState((int)$recoveryRaceOccurrence['lesson_id'])==='authorised','completion-only race fixture must hold delivered truth without completion');
$raceDeliveredOutcomeId=(int)$raceDeliveredOutcome->id;
dzn_mas_assert(function_exists('proc_open'),'completion-only recovery race proof requires proc_open');
$raceEnv=getenv();
$raceEnv=is_array($raceEnv)?$raceEnv:array();
$raceEnv['DZN_DELIVERY_RECOVERY_RACE']='worker';
$raceEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
$raceEnv['DZN_DELIVERY_RACE_LESSON']=(string)$recoveryRaceOccurrence['lesson_id'];
$raceEnv['DZN_DELIVERY_RACE_OUTCOME']=(string)$raceDeliveredOutcomeId;
$raceEnv['DZN_DELIVERY_RACE_USER']='1';
$raceEnv['DZN_DELIVERY_RACE_LABEL']=$runSuffix;
$raceEnv['PATH']=(string)getenv('PATH');
$raceEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
$parentConnectionId=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
$expectedRaceDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
$raceHookFired=false;$raceChildResult=null;
$recoveryRaceHook=function(int $caseId,int $lessonId) use(&$raceHookFired,&$raceChildResult,$recoveryRaceCaseId,$recoveryRaceOccurrence,$raceEnv):void{
    if($caseId!==$recoveryRaceCaseId||$raceHookFired)return;
    $raceHookFired=true;
    $pipes=array();
    $process=proc_open(array(PHP_BINARY,__DIR__.'/meet-delivery-recovery-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,$raceEnv);
    if(!is_resource($process)){$raceChildResult=array('exit'=>-1,'decoded'=>null,'stderr'=>'helper_start_failed');return;}
    fclose($pipes[0]);
    $stdout=(string)stream_get_contents($pipes[1]);$stderr=(string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    $exit=proc_close($process);
    $raceChildResult=array('exit'=>$exit,'stdout'=>$stdout,'stderr'=>$stderr,'decoded'=>json_decode($stdout,true));
};
add_action('dzn_phase_2a2p_before_settlement_convergence',$recoveryRaceHook,10,2);
$recoveryRaceOutcome=null;$recoveryRaceError=null;
try{
    $recoveryRaceOutcome=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($recoveryRaceCaseId));
}catch(\Throwable $error){
    $recoveryRaceError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_settlement_convergence',$recoveryRaceHook,10);
}
dzn_mas_assert($raceHookFired===true&&$recoveryRaceError===null,'completion-only recovery must reach the pre-convergence boundary and finish without an uncaught error: '.($recoveryRaceError?$recoveryRaceError->getMessage():'no-hook'));
dzn_mas_assert(is_array($raceChildResult)&&(int)$raceChildResult['exit']===0&&is_array($raceChildResult['decoded'])&&($raceChildResult['decoded']['ok']??false)===true,'concurrent delivery correction helper must succeed: '.wp_json_encode($raceChildResult));
dzn_mas_assert((int)($raceChildResult['decoded']['connection_id']??0)>0&&(int)$raceChildResult['decoded']['connection_id']!==$parentConnectionId&&(string)($raceChildResult['decoded']['database']??'')===$expectedRaceDatabase,'completion-only race correction must run on a second database connection');
dzn_mas_assert(is_array($recoveryRaceOutcome)&&!empty($recoveryRaceOutcome['requires_review']),'completion-only recovery must return the raced case to review instead of settling');
$raceEffective=$outcome((int)$recoveryRaceOccurrence['lesson_id']);
dzn_mas_assert($raceEffective!==null&&(string)$raceEffective->outcome_code==='review_required'&&(int)$raceEffective->id===(int)$raceChildResult['decoded']['outcome_id']&&(int)$raceEffective->id!==$raceDeliveredOutcomeId,'completion-only recovery must not correct the concurrent review outcome back to delivered');
dzn_mas_assert($outcomeCount((int)$recoveryRaceOccurrence['lesson_id'])===2&&$lessonState((int)$recoveryRaceOccurrence['lesson_id'])==='authorised','completion-only race must preserve append-only outcome history and leave the Lesson incomplete');
$supersededDelivered=$wpdb->get_var($wpdb->prepare("SELECT applicable_slot FROM {$p}canonical_lesson_delivery_outcomes WHERE id=%d",$raceDeliveredOutcomeId));
dzn_mas_assert($supersededDelivered===null||$supersededDelivered===''||(int)$supersededDelivered===0,'completion-only race must not restore the superseded delivered outcome');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$recoveryRaceCaseId))===0,'completion-only race must not record a completed settlement');

// 5ak. Mixed legacy+marked Meet evidence for one authorized conference stays in one assessment group.
$mixedSameOccurrence=$occurrence($holdChain,'meet-mixed-legacy-marked-same',1600);
$mixedSameTeacher='acct-mixed-same-t-'.$runSuffix;
$mixedSameStudent='acct-mixed-same-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$mixedSameOccurrence['teacher_id'],$mixedSameTeacher,'mixed-same-t');
$directMapAccount('google_meet','student',(int)$mixedSameOccurrence['student_id'],$mixedSameStudent,'mixed-same-s');
$mixedSameConference='google-meet-conference:mixed-same-'.$runSuffix;
$mixedObserved=gmdate('Y-m-d H:i:s');
$directProviderIngest($mixedSameOccurrence,$directProviderInput($mixedSameOccurrence,'google_meet','teacher',$mixedSameTeacher,$mixedSameConference,'mixed-same-t',$mixedObserved),dzn_mas_key('mixed-same-t'));
$mixedSameCase=$caseFor((int)$mixedSameOccurrence['lesson_id'],(int)$mixedSameOccurrence['version_id']);
dzn_mas_assert($mixedSameCase!==null,'mixed conference fixture must create a case');
$mixedTeacherEvidence=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_evidence WHERE case_id=%d AND participant_role='teacher' ORDER BY id LIMIT 1",(int)$mixedSameCase->id));
dzn_mas_assert($mixedTeacherEvidence!==null,'mixed conference teacher evidence required');
$legacyMixedSession=hash('sha256','legacy-mixed-session-'.$runSuffix);
$wpdb->update($p.'canonical_attendance_evidence',array('provider_session_digest'=>$legacyMixedSession),array('id'=>(int)$mixedTeacherEvidence->id));
$mixedStudentResult=$directProviderIngest($mixedSameOccurrence,$directProviderInput($mixedSameOccurrence,'google_meet','student',$mixedSameStudent,$mixedSameConference,'mixed-same-s',$mixedObserved),dzn_mas_key('mixed-same-s'));
$mixedSameAfter=$caseFor((int)$mixedSameOccurrence['lesson_id'],(int)$mixedSameOccurrence['version_id']);
dzn_mas_assert($mixedSameAfter!==null&&(string)$mixedSameAfter->state==='ready_for_review','uncorroborated legacy Meet evidence must not qualify automatically alongside one marked attendee');
dzn_mas_assert(($mixedStudentResult['settlement_pending']??true)===false,'uncorroborated mixed legacy evidence must not be handed to the settlement actor');
dzn_mas_assert($outcomeCount((int)$mixedSameOccurrence['lesson_id'])===0&&$lessonState((int)$mixedSameOccurrence['lesson_id'])==='authorised','uncorroborated mixed legacy evidence must not produce delivered truth or completion');
dzn_mas_assert(in_array('provider_organizer_exclusion_unverified',$wpdb->get_col($wpdb->prepare("SELECT code FROM {$p}canonical_attendance_case_anomalies WHERE case_id=%d",(int)$mixedSameAfter->id)),true),'uncorroborated mixed legacy evidence must record the organizer-exclusion anomaly');
$mixedStoredDigests=$wpdb->get_col($wpdb->prepare("SELECT provider_session_digest FROM {$p}canonical_attendance_evidence WHERE case_id=%d AND evidence_kind='provider_interval' ORDER BY id",(int)$mixedSameAfter->id));
dzn_mas_assert(count($mixedStoredDigests)===2&&preg_match('/^[a-f0-9]{64}$/D',(string)$mixedStoredDigests[0])===1&&preg_match('/^s[a-f0-9]{63}$/D',(string)$mixedStoredDigests[1])===1,'mixed fixture must retain one legacy session digest and one marked scope digest');

$mixedSepOccurrence=$occurrence($holdChain,'meet-mixed-legacy-marked-separate',1500);
$mixedSepTeacher='acct-mixed-sep-t-'.$runSuffix;
$mixedSepStudent='acct-mixed-sep-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$mixedSepOccurrence['teacher_id'],$mixedSepTeacher,'mixed-sep-t');
$directMapAccount('google_meet','student',(int)$mixedSepOccurrence['student_id'],$mixedSepStudent,'mixed-sep-s');
$mixedSepObserved=gmdate('Y-m-d H:i:s');
$directProviderIngest($mixedSepOccurrence,$directProviderInput($mixedSepOccurrence,'google_meet','teacher',$mixedSepTeacher,'google-meet-conference:mixed-sep-a-'.$runSuffix,'mixed-sep-t',$mixedSepObserved),dzn_mas_key('mixed-sep-t'));
$mixedSepCase=$caseFor((int)$mixedSepOccurrence['lesson_id'],(int)$mixedSepOccurrence['version_id']);
$mixedSepTeacherEvidence=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_evidence WHERE case_id=%d AND participant_role='teacher' ORDER BY id LIMIT 1",(int)$mixedSepCase->id));
dzn_mas_assert($mixedSepTeacherEvidence!==null,'mixed separate conference teacher evidence required');
$wpdb->update($p.'canonical_attendance_evidence',array('provider_session_digest'=>hash('sha256','legacy-mixed-sep-'.$runSuffix)),array('id'=>(int)$mixedSepTeacherEvidence->id));
$directProviderIngest($mixedSepOccurrence,$directProviderInput($mixedSepOccurrence,'google_meet','student',$mixedSepStudent,'google-meet-conference:mixed-sep-b-'.$runSuffix,'mixed-sep-s',$mixedSepObserved),dzn_mas_key('mixed-sep-s'));
$mixedSepAfter=$caseFor((int)$mixedSepOccurrence['lesson_id'],(int)$mixedSepOccurrence['version_id']);
dzn_mas_assert($mixedSepAfter!==null&&(string)$mixedSepAfter->state==='ready_for_review'&&$outcomeCount((int)$mixedSepOccurrence['lesson_id'])===0,'legacy and marked attendees in separate Meet conferences must remain review-only');
$mixedSepDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY id DESC LIMIT 1",(int)$mixedSepAfter->id));
dzn_mas_assert($mixedSepDecision!==null&&(int)$mixedSepDecision->qualifying_overlap_seconds===0,'separate legacy/marked conference scopes must record zero overlap');

// A current scoped assessment containing an unscoped row must still fail closed on stored-overlap tampering.
$currentUnscopedOccurrence=$occurrence($holdChain,'meet-current-unscoped-overlap-tamper',1450);
$currentUnscopedAccount='acct-current-unscoped-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$currentUnscopedOccurrence['teacher_id'],$currentUnscopedAccount,'current-unscoped');
$currentUnscopedObserved=gmdate('Y-m-d H:i:s');
$currentUnscopedLeave=gmdate('Y-m-d H:i:s',strtotime((string)$currentUnscopedOccurrence['start'].' UTC')+1400);
$intake->ingestProviderEvidence((int)$currentUnscopedOccurrence['lesson_id'],(int)$currentUnscopedOccurrence['version_id'],array(
    'provider_code'=>'google_meet','provider_account_key'=>$currentUnscopedAccount,'participant_role'=>'teacher',
    'provider_event_key'=>'current-unscoped-event-'.$runSuffix,'provider_payload_key'=>'current-unscoped-payload-'.$runSuffix,
    'observed_at'=>$currentUnscopedObserved,'join_at_utc'=>(string)$currentUnscopedOccurrence['start'],'leave_at_utc'=>$currentUnscopedLeave,
    'evidence_reference'=>'current-unscoped-evidence-'.$runSuffix,
),dzn_mas_key('current-unscoped'));
$currentUnscopedCase=$caseFor((int)$currentUnscopedOccurrence['lesson_id'],(int)$currentUnscopedOccurrence['version_id']);
dzn_mas_assert($currentUnscopedCase!==null,'current unscoped fixture must create a case');
$currentUnscopedDecisionId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY decision_sequence DESC,id DESC LIMIT 1",(int)$currentUnscopedCase->id));
dzn_mas_assert($currentUnscopedDecisionId>0,'current unscoped assessment decision required');
$wpdb->update($p.'canonical_attendance_decisions',array('qualifying_overlap_seconds'=>1400),array('id'=>$currentUnscopedDecisionId));
$currentUnscopedReadError=null;
try{$read->forOccurrence((int)$currentUnscopedOccurrence['lesson_id'],(int)$currentUnscopedOccurrence['version_id']);}catch(Throwable$error){$currentUnscopedReadError=$error;}
dzn_mas_assert($currentUnscopedReadError instanceof InvalidArgumentException&&$currentUnscopedReadError->getMessage()==='canonical_attendance_integrity_conflict','a current scoped assessment must fail closed on inconsistent recorded overlap even with an unscoped evidence row');

// 5al. Generic provider-event gateway proof is review-only; receipt context binds scope; legacy
// receipts replay only from corroborated immutable evidence and unverifiable interrupted handoffs defer.
$providerDelivery=function(string $eventKey,string $account,int $lessonId,int $versionId,string $scope,string $label,string $observed,string $join,string $leave,string $provenance,string $evidenceReference,string $role='teacher'):array{
    $facts=array(
        'provider_code'=>'google_meet','provider_event_key'=>$eventKey,'provider_payload_key'=>'provider-payload-'.$label,
        'participant_role'=>$role,'provider_account_key'=>$account,'observed_at'=>$observed,
        'join_at_utc'=>$join,'leave_at_utc'=>$leave,'lesson_id'=>$lessonId,'schedule_version_id'=>$versionId,
        'provider_scope_key'=>$scope,'provenance_reference'=>$provenance,'evidence_reference'=>$evidenceReference,
    );
    $body=(string)wp_json_encode($facts);
    return array('provider_code'=>'google_meet','lesson_id'=>$lessonId,'schedule_version_id'=>$versionId,'transport'=>'deployment_gateway','authenticated'=>true,'authenticated_at'=>$observed,'raw_body'=>$body,'body_digest'=>hash('sha256',$body),'proof_reference'=>'proof-'.$label.'-00000000');
};
$providerIngestService=new ProviderEventIngestService(null,new ContractProviderAdapters(array()),null);
$providerReceipt=function(string $digest) use($wpdb,$p):?object{return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}provider_ingest_events WHERE provider_code='google_meet' AND provider_event_key_digest=%s",$digest));};
$providerCanonicalRows=function(string $digest) use($wpdb,$p):int{return(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE provider_event_key_digest=%s",$digest));};
$providerConflictCount=function(int $lessonId) use($wpdb,$p):int{return(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_event_conflicts WHERE lesson_id=%d",$lessonId));};

$providerScopeOccurrence=$occurrence($holdChain,'provider-receipt-scope-admitted',1425);
$providerEventKey='provider-scope-admitted-'.$runSuffix;
$providerAccount='acct-provider-scope-admitted-'.$runSuffix;
$providerStudentAccount='acct-provider-scope-student-'.$runSuffix;
$providerObserved=gmdate('Y-m-d H:i:s');
$providerLeave=gmdate('Y-m-d H:i:s',strtotime((string)$providerScopeOccurrence['start'].' UTC')+1400);
$providerScopeA='google-meet-conference:provider-scope-a-'.$runSuffix;
$providerScopeB='google-meet-conference:provider-scope-b-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$providerScopeOccurrence['teacher_id'],$providerAccount,'provider-scope-t');
$directMapAccount('google_meet','student',(int)$providerScopeOccurrence['student_id'],$providerStudentAccount,'provider-scope-s');
$providerAdmitted=$providerIngestService->ingest($providerDelivery($providerEventKey,$providerAccount,(int)$providerScopeOccurrence['lesson_id'],(int)$providerScopeOccurrence['version_id'],$providerScopeA,'provider-scope',$providerObserved,(string)$providerScopeOccurrence['start'],$providerLeave,$providerScopeA,'provider-scope-evidence-'.$runSuffix),dzn_mas_key('provider-scope-admit'));
dzn_mas_assert(($providerAdmitted['processing_state']??'')==='admitted'&&empty($providerAdmitted['conflict']),'generic provider gateway admission fixture must record admitted receipt');
$providerEventDigest=ProviderIntegrationIdempotency::providerEventKey($providerEventKey);
$providerCanonicalDigest=CanonicalAttendanceIdempotency::providerEventKey($providerEventKey);
$providerAdmittedReceipt=$providerReceipt($providerEventDigest);
dzn_mas_assert($providerAdmittedReceipt!==null&&$providerCanonicalRows($providerCanonicalDigest)===1,'generic provider gateway admission must create one receipt and one canonical evidence row');
$providerEvidence=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_evidence WHERE provider_event_key_digest=%s",$providerCanonicalDigest));
dzn_mas_assert($providerEvidence!==null&&trim((string)($providerEvidence->provider_session_digest??''))===''&&hash_equals(CanonicalAttendanceIdempotency::evidence($providerScopeA),(string)$providerEvidence->provenance_digest),'generic provider gateway must admit conference-claimed evidence review-only without marked scope');
dzn_mas_assert((string)$providerEvidence->participant_identity_state==='resolved'&&(int)$providerEvidence->resolved_teacher_id===(int)$providerScopeOccurrence['teacher_id'],'gateway review-only fixture must resolve the known teacher identity');
$providerStudentEvent='provider-scope-student-'.$runSuffix;
$providerStudentAdmitted=$providerIngestService->ingest($providerDelivery($providerStudentEvent,$providerStudentAccount,(int)$providerScopeOccurrence['lesson_id'],(int)$providerScopeOccurrence['version_id'],$providerScopeA,'provider-scope-student',$providerObserved,(string)$providerScopeOccurrence['start'],$providerLeave,$providerScopeA,'provider-scope-student-evidence-'.$runSuffix,'student'),dzn_mas_key('provider-scope-student'));
dzn_mas_assert(($providerStudentAdmitted['processing_state']??'')==='admitted'&&empty($providerStudentAdmitted['conflict']),'second generic gateway attendee must also record an admitted receipt');
$providerGatewayCase=$caseFor((int)$providerScopeOccurrence['lesson_id'],(int)$providerScopeOccurrence['version_id']);
dzn_mas_assert($providerGatewayCase!==null&&(string)$providerGatewayCase->state==='ready_for_review','two overlapping gateway intervals without verified organizer/conference authority must stay review-only');
dzn_mas_assert($outcomeCount((int)$providerScopeOccurrence['lesson_id'])===0&&$lessonState((int)$providerScopeOccurrence['lesson_id'])==='authorised','gateway review-only evidence must not produce an eligible assessment or delivered outcome');
$providerGatewayEvidence=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_evidence WHERE case_id=%d AND evidence_kind='provider_interval' ORDER BY id",(int)$providerGatewayCase->id))?:array();
dzn_mas_assert(count($providerGatewayEvidence)===2,'gateway fixture must retain both canonical evidence rows');
foreach($providerGatewayEvidence as$row)dzn_mas_assert(trim((string)($row->provider_session_digest??''))===''&&(string)$row->verification_state==='verified','gateway evidence must stay unscoped and review-only even when participant identities are verified');
dzn_mas_assert(in_array('provider_conference_unverified',$wpdb->get_col($wpdb->prepare("SELECT code FROM {$p}canonical_attendance_case_anomalies WHERE case_id=%d",(int)$providerGatewayCase->id)),true),'gateway evidence without verified scope must record provider_conference_unverified');
$providerGatewayDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY id DESC LIMIT 1",(int)$providerGatewayCase->id));
dzn_mas_assert($providerGatewayDecision!==null&&(int)$providerGatewayDecision->qualifying_overlap_seconds===0&&(string)$providerGatewayDecision->decision_basis==='scoped_review','gateway evidence must record zero qualifying overlap under current scoped review metadata');
$providerChangedScope=$providerIngestService->ingest($providerDelivery($providerEventKey,$providerAccount,(int)$providerScopeOccurrence['lesson_id'],(int)$providerScopeOccurrence['version_id'],$providerScopeB,'provider-scope',$providerObserved,(string)$providerScopeOccurrence['start'],$providerLeave,$providerScopeA,'provider-scope-evidence-'.$runSuffix),dzn_mas_key('provider-scope-admit-changed'));
dzn_mas_assert(!empty($providerChangedScope['conflict'])&&($providerChangedScope['processing_state']??'')==='conflicted','changed conference scope retry after admission must be a durable conflict, not an exact duplicate');
dzn_mas_assert($providerCanonicalRows($providerCanonicalDigest)===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_ingest_events WHERE provider_event_key_digest=%s",$providerEventDigest))===1,'changed scope retry must not create canonical evidence or a second receipt');
$providerEvidenceAfter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_evidence WHERE provider_event_key_digest=%s",$providerCanonicalDigest));
dzn_mas_assert($providerEvidenceAfter!==null&&trim((string)($providerEvidenceAfter->provider_session_digest??''))===''&&hash_equals(CanonicalAttendanceIdempotency::evidence($providerScopeA),(string)$providerEvidenceAfter->provenance_digest),'changed scope retry must not rewrite stored canonical evidence');

$providerInterruptOccurrence=$occurrence($holdChain,'provider-receipt-scope-interrupted',1410);
$providerInterruptEvent='provider-scope-interrupted-'.$runSuffix;
$providerInterruptAccount='acct-provider-scope-interrupted-'.$runSuffix;
$providerInterruptObserved=gmdate('Y-m-d H:i:s');
$providerInterruptLeave=gmdate('Y-m-d H:i:s',strtotime((string)$providerInterruptOccurrence['start'].' UTC')+1400);
$providerInterruptA=$providerDelivery($providerInterruptEvent,$providerInterruptAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],$providerScopeA,'provider-scope-int',$providerInterruptObserved,(string)$providerInterruptOccurrence['start'],$providerInterruptLeave,$providerScopeA,'provider-scope-int-evidence-'.$runSuffix);
$providerInterruptFired=false;
$providerInterruptHook=function() use(&$providerInterruptFired):void{
    if($providerInterruptFired)return;
    $providerInterruptFired=true;
    throw new RuntimeException('injected_provider_scope_interruption');
};
add_action('dzn_phase_2a2p_after_evidence_insert',$providerInterruptHook,1);
$providerInterruptCaught=null;
try{$providerIngestService->ingest($providerInterruptA,dzn_mas_key('provider-scope-int-first'));}catch(Throwable$error){$providerInterruptCaught=$error;}finally{remove_action('dzn_phase_2a2p_after_evidence_insert',$providerInterruptHook,1);}
dzn_mas_assert($providerInterruptFired===true&&$providerInterruptCaught!==null&&str_contains($providerInterruptCaught->getMessage(),'injected_provider_scope_interruption'),'interrupted provider handoff must surface the injected failure after receipt commit');
$providerInterruptDigest=ProviderIntegrationIdempotency::providerEventKey($providerInterruptEvent);
$providerInterruptCanonical=CanonicalAttendanceIdempotency::providerEventKey($providerInterruptEvent);
dzn_mas_assert($providerReceipt($providerInterruptDigest)!==null&&$providerCanonicalRows($providerInterruptCanonical)===0,'interrupted handoff must leave the receipt but no canonical evidence');
$providerInterruptRetry=$providerIngestService->ingest($providerDelivery($providerInterruptEvent,$providerInterruptAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],$providerScopeB,'provider-scope-int',$providerInterruptObserved,(string)$providerInterruptOccurrence['start'],$providerInterruptLeave,$providerScopeA,'provider-scope-int-evidence-'.$runSuffix),dzn_mas_key('provider-scope-int-retry'));
dzn_mas_assert(!empty($providerInterruptRetry['conflict'])&&($providerInterruptRetry['processing_state']??'')==='conflicted','changed scope retry after interruption must conflict and never admit evidence under the retry scope');
dzn_mas_assert($providerCanonicalRows($providerInterruptCanonical)===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_ingest_events WHERE provider_event_key_digest=%s",$providerInterruptDigest))===1,'changed scope retry after interruption must leave zero canonical evidence and one receipt');

$legacyProviderEvent='provider-legacy-receipt-'.$runSuffix;
$legacyProviderAccount='acct-provider-legacy-'.$runSuffix;
$legacyProviderObserved=gmdate('Y-m-d H:i:s');
$legacyProviderLeave=gmdate('Y-m-d H:i:s',strtotime((string)$providerInterruptOccurrence['start'].' UTC')+1400);
$legacyProviderDelivery=$providerDelivery($legacyProviderEvent,$legacyProviderAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],'','provider-legacy',$legacyProviderObserved,(string)$providerInterruptOccurrence['start'],$legacyProviderLeave,'provider-event-'.$legacyProviderEvent,'provider-event-ref-'.$legacyProviderEvent);
$legacyProviderAdmitted=$providerIngestService->ingest($legacyProviderDelivery,dzn_mas_key('provider-legacy-first'));
dzn_mas_assert(($legacyProviderAdmitted['processing_state']??'')==='admitted','legacy receipt fixture must admit once');
$legacyProviderDigest=ProviderIntegrationIdempotency::providerEventKey($legacyProviderEvent);
$legacyReceiptRow=$providerReceipt($legacyProviderDigest);
dzn_mas_assert($legacyReceiptRow!==null,'legacy receipt fixture must exist');
$legacyContext=array(
    'provider_code'=>'google_meet','lesson_id'=>(int)$providerInterruptOccurrence['lesson_id'],'schedule_version_id'=>(int)$providerInterruptOccurrence['version_id'],
    'participant_role'=>'teacher','provider_account_digest'=>ProviderIntegrationIdempotency::evidence($legacyProviderAccount),
    'provider_payload_digest'=>ProviderIntegrationIdempotency::providerPayload('provider-payload-provider-legacy'),
    'observed_at'=>$legacyProviderObserved,'join_at_utc'=>(string)$providerInterruptOccurrence['start'],'leave_at_utc'=>$legacyProviderLeave,
);
$legacyEventDigest=ProviderIntegrationIdempotency::payload($legacyContext);
$wpdb->update($p.'provider_ingest_events',array('event_fact_digest'=>$legacyEventDigest),array('id'=>(int)$legacyReceiptRow->id));
$legacyEvidenceBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE lesson_id=%d AND schedule_version_id=%d",(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id']));
$legacyConflictBefore=$providerConflictCount((int)$providerInterruptOccurrence['lesson_id']);
$legacyProviderReplay=$providerIngestService->ingest($legacyProviderDelivery,dzn_mas_key('provider-legacy-replay'));
dzn_mas_assert(($legacyProviderReplay['processing_state']??'')==='admitted'&&!empty($legacyProviderReplay['idempotent'])&&(int)($legacyProviderReplay['ingest_event_id']??0)===(int)$legacyReceiptRow->id,'pre-scope legacy receipt without a supplied scope must replay exactly from corroborated canonical evidence');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE lesson_id=%d AND schedule_version_id=%d",(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id']))===$legacyEvidenceBefore&&$providerConflictCount((int)$providerInterruptOccurrence['lesson_id'])===$legacyConflictBefore,'legacy receipt exact replay must not duplicate canonical evidence or record a conflict');
$legacyScopeAdded=$providerIngestService->ingest($providerDelivery($legacyProviderEvent,$legacyProviderAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],$providerScopeA,'provider-legacy',$legacyProviderObserved,(string)$providerInterruptOccurrence['start'],$legacyProviderLeave,$providerScopeA,'provider-event-ref-'.$legacyProviderEvent),dzn_mas_key('provider-legacy-scope-added'));
dzn_mas_assert(!empty($legacyScopeAdded['conflict'])&&($legacyScopeAdded['processing_state']??'')==='conflicted','a legacy receipt must never accept an added conference scope key');
$legacyProvenanceScopeAdded=$providerIngestService->ingest($providerDelivery($legacyProviderEvent,$legacyProviderAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],'','provider-legacy',$legacyProviderObserved,(string)$providerInterruptOccurrence['start'],$legacyProviderLeave,$providerScopeA,'provider-event-ref-'.$legacyProviderEvent),dzn_mas_key('provider-legacy-provenance-scope-added'));
dzn_mas_assert(!empty($legacyProvenanceScopeAdded['conflict'])&&($legacyProvenanceScopeAdded['processing_state']??'')==='conflicted','a legacy receipt must never accept a changed conference provenance');
dzn_mas_assert($providerCanonicalRows(CanonicalAttendanceIdempotency::providerEventKey($legacyProviderEvent))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE lesson_id=%d AND schedule_version_id=%d",(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id']))===$legacyEvidenceBefore,'legacy receipt scope/provenance changes must conflict without writing canonical evidence');

$legacyConferenceEvent='provider-legacy-conference-'.$runSuffix;
$legacyConferenceAccount='acct-provider-legacy-conference-'.$runSuffix;
$legacyConferenceObserved=gmdate('Y-m-d H:i:s');
$legacyConferenceLeave=gmdate('Y-m-d H:i:s',strtotime((string)$providerInterruptOccurrence['start'].' UTC')+1400);
$legacyConferenceProvenance=$providerScopeA;
$legacyConferenceEvidenceRef='provider-legacy-conference-evidence-'.$runSuffix;
$legacyConferenceDelivery=$providerDelivery($legacyConferenceEvent,$legacyConferenceAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],'','provider-legacy-conference',$legacyConferenceObserved,(string)$providerInterruptOccurrence['start'],$legacyConferenceLeave,$legacyConferenceProvenance,$legacyConferenceEvidenceRef);
$legacyConferenceAdmitted=$providerIngestService->ingest($legacyConferenceDelivery,dzn_mas_key('provider-legacy-conference-first'));
dzn_mas_assert(($legacyConferenceAdmitted['processing_state']??'')==='admitted','conference-provenance legacy fixture must admit once');
$legacyConferenceDigest=ProviderIntegrationIdempotency::providerEventKey($legacyConferenceEvent);
$legacyConferenceRow=$providerReceipt($legacyConferenceDigest);
dzn_mas_assert($legacyConferenceRow!==null,'conference-provenance legacy receipt fixture must exist');
$legacyConferenceContext=array(
    'provider_code'=>'google_meet','lesson_id'=>(int)$providerInterruptOccurrence['lesson_id'],'schedule_version_id'=>(int)$providerInterruptOccurrence['version_id'],
    'participant_role'=>'teacher','provider_account_digest'=>ProviderIntegrationIdempotency::evidence($legacyConferenceAccount),
    'provider_payload_digest'=>ProviderIntegrationIdempotency::providerPayload('provider-payload-provider-legacy-conference'),
    'observed_at'=>$legacyConferenceObserved,'join_at_utc'=>(string)$providerInterruptOccurrence['start'],'leave_at_utc'=>$legacyConferenceLeave,
);
$wpdb->update($p.'provider_ingest_events',array('event_fact_digest'=>ProviderIntegrationIdempotency::payload($legacyConferenceContext)),array('id'=>(int)$legacyConferenceRow->id));
$legacyConferenceEvidenceBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE lesson_id=%d AND schedule_version_id=%d",(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id']));
$legacyConferenceConflictsBefore=$providerConflictCount((int)$providerInterruptOccurrence['lesson_id']);
$legacyConferenceReplay=$providerIngestService->ingest($legacyConferenceDelivery,dzn_mas_key('provider-legacy-conference-replay'));
dzn_mas_assert(($legacyConferenceReplay['processing_state']??'')==='admitted'&&!empty($legacyConferenceReplay['idempotent'])&&(int)($legacyConferenceReplay['ingest_event_id']??0)===(int)$legacyConferenceRow->id,'unchanged original conference provenance on an admitted legacy receipt must replay exactly');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE lesson_id=%d AND schedule_version_id=%d",(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id']))===$legacyConferenceEvidenceBefore&&$providerConflictCount((int)$providerInterruptOccurrence['lesson_id'])===$legacyConferenceConflictsBefore,'conference-provenance legacy replay must add no evidence or conflict');
$legacyConferenceChanged=$providerIngestService->ingest($providerDelivery($legacyConferenceEvent,$legacyConferenceAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],'','provider-legacy-conference',$legacyConferenceObserved,(string)$providerInterruptOccurrence['start'],$legacyConferenceLeave,'google-meet-conference:changed-'.$runSuffix,$legacyConferenceEvidenceRef),dzn_mas_key('provider-legacy-conference-changed'));
dzn_mas_assert(!empty($legacyConferenceChanged['conflict'])&&($legacyConferenceChanged['processing_state']??'')==='conflicted','changed conference provenance on an admitted legacy receipt must be refused');
$legacyConferenceChangedPlain=$providerIngestService->ingest($providerDelivery($legacyConferenceEvent,$legacyConferenceAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],'','provider-legacy-conference',$legacyConferenceObserved,(string)$providerInterruptOccurrence['start'],$legacyConferenceLeave,'provider-event-changed-'.$runSuffix,$legacyConferenceEvidenceRef),dzn_mas_key('provider-legacy-conference-changed-plain'));
dzn_mas_assert(!empty($legacyConferenceChangedPlain['conflict'])&&($legacyConferenceChangedPlain['processing_state']??'')==='conflicted','any changed provenance on an admitted legacy receipt must be refused');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE lesson_id=%d AND schedule_version_id=%d",(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id']))===$legacyConferenceEvidenceBefore&&$providerCanonicalRows(CanonicalAttendanceIdempotency::providerEventKey($legacyConferenceEvent))===1,'changed legacy provenance must never write or rewrite canonical evidence');

$legacyInterruptEvent='provider-legacy-interrupted-'.$runSuffix;
$legacyInterruptAccount='acct-provider-legacy-interrupted-'.$runSuffix;
$legacyInterruptObserved=gmdate('Y-m-d H:i:s');
$legacyInterruptLeave=gmdate('Y-m-d H:i:s',strtotime((string)$providerInterruptOccurrence['start'].' UTC')+1400);
$legacyInterruptDelivery=$providerDelivery($legacyInterruptEvent,$legacyInterruptAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],'','provider-legacy-interrupted',$legacyInterruptObserved,(string)$providerInterruptOccurrence['start'],$legacyInterruptLeave,'provider-event-'.$legacyInterruptEvent,'provider-event-ref-'.$legacyInterruptEvent);
$legacyInterruptFired=false;
$legacyInterruptHook=function() use(&$legacyInterruptFired):void{
    if($legacyInterruptFired)return;
    $legacyInterruptFired=true;
    throw new RuntimeException('injected_legacy_provider_interruption');
};
add_action('dzn_phase_2a2p_after_evidence_insert',$legacyInterruptHook,1);
$legacyInterruptCaught=null;
try{$providerIngestService->ingest($legacyInterruptDelivery,dzn_mas_key('provider-legacy-int-first'));}catch(Throwable$error){$legacyInterruptCaught=$error;}finally{remove_action('dzn_phase_2a2p_after_evidence_insert',$legacyInterruptHook,1);}
dzn_mas_assert($legacyInterruptFired===true&&$legacyInterruptCaught!==null&&str_contains($legacyInterruptCaught->getMessage(),'injected_legacy_provider_interruption'),'legacy interrupted handoff must surface the injected failure after receipt commit');
$legacyInterruptReceiptDigest=ProviderIntegrationIdempotency::providerEventKey($legacyInterruptEvent);
$legacyInterruptCanonicalDigest=CanonicalAttendanceIdempotency::providerEventKey($legacyInterruptEvent);
$legacyInterruptReceipt=$providerReceipt($legacyInterruptReceiptDigest);
dzn_mas_assert($legacyInterruptReceipt!==null&&$providerCanonicalRows($legacyInterruptCanonicalDigest)===0,'legacy interrupted handoff must leave the receipt but no canonical evidence');
$legacyInterruptContext=array(
    'provider_code'=>'google_meet','lesson_id'=>(int)$providerInterruptOccurrence['lesson_id'],'schedule_version_id'=>(int)$providerInterruptOccurrence['version_id'],
    'participant_role'=>'teacher','provider_account_digest'=>ProviderIntegrationIdempotency::evidence($legacyInterruptAccount),
    'provider_payload_digest'=>ProviderIntegrationIdempotency::providerPayload('provider-payload-provider-legacy-interrupted'),
    'observed_at'=>$legacyInterruptObserved,'join_at_utc'=>(string)$providerInterruptOccurrence['start'],'leave_at_utc'=>$legacyInterruptLeave,
);
$wpdb->update($p.'provider_ingest_events',array('event_fact_digest'=>ProviderIntegrationIdempotency::payload($legacyInterruptContext)),array('id'=>(int)$legacyInterruptReceipt->id));
$legacyInterruptConflictsBefore=$providerConflictCount((int)$providerInterruptOccurrence['lesson_id']);
$legacyInterruptReplay=$providerIngestService->ingest($legacyInterruptDelivery,dzn_mas_key('provider-legacy-int-replay'));
dzn_mas_assert(($legacyInterruptReplay['processing_state']??'')==='deferred'&&!empty($legacyInterruptReplay['deferred'])&&empty($legacyInterruptReplay['conflict'])&&($legacyInterruptReplay['reason_code']??'')==='legacy_handoff_evidence_unverified','an interrupted legacy receipt without immutable evidence proof must defer explicitly, not conflict or admit');
dzn_mas_assert($providerCanonicalRows($legacyInterruptCanonicalDigest)===0&&$providerConflictCount((int)$providerInterruptOccurrence['lesson_id'])===$legacyInterruptConflictsBefore,'deferred interrupted legacy handoff must leave zero canonical evidence and no conflict receipt');
$legacyInterruptDeferredRows=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_ingest_outcomes WHERE provider_ingest_event_id=%d AND outcome='deferred' AND reason_code='legacy_handoff_evidence_unverified'",(int)$legacyInterruptReceipt->id));
$legacyInterruptAdmittedRows=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_ingest_outcomes WHERE provider_ingest_event_id=%d AND outcome='admitted'",(int)$legacyInterruptReceipt->id));
dzn_mas_assert($legacyInterruptDeferredRows===1&&$legacyInterruptAdmittedRows===0,'deferred interrupted legacy handoff must record one deferred outcome and no admission');
$legacyInterruptReplayAgain=$providerIngestService->ingest($legacyInterruptDelivery,dzn_mas_key('provider-legacy-int-replay-again'));
dzn_mas_assert(($legacyInterruptReplayAgain['processing_state']??'')==='deferred'&&!empty($legacyInterruptReplayAgain['idempotent']),'repeated unverifiable legacy handoff must stay deferred idempotently');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}provider_ingest_outcomes WHERE provider_ingest_event_id=%d AND outcome='deferred'",(int)$legacyInterruptReceipt->id))===1,'repeated deferred handoff must not append duplicate deferred outcomes');

$legacyConferenceInterruptEvent='provider-legacy-conference-interrupted-'.$runSuffix;
$legacyConferenceInterruptAccount='acct-provider-legacy-conference-int-'.$runSuffix;
$legacyConferenceInterruptObserved=gmdate('Y-m-d H:i:s');
$legacyConferenceInterruptLeave=gmdate('Y-m-d H:i:s',strtotime((string)$providerInterruptOccurrence['start'].' UTC')+1400);
$legacyConferenceInterruptDelivery=$providerDelivery($legacyConferenceInterruptEvent,$legacyConferenceInterruptAccount,(int)$providerInterruptOccurrence['lesson_id'],(int)$providerInterruptOccurrence['version_id'],'','provider-legacy-conference-int',$legacyConferenceInterruptObserved,(string)$providerInterruptOccurrence['start'],$legacyConferenceInterruptLeave,$legacyConferenceProvenance,'provider-legacy-conference-int-evidence-'.$runSuffix);
$legacyConferenceInterruptFired=false;
$legacyConferenceInterruptHook=function() use(&$legacyConferenceInterruptFired):void{
    if($legacyConferenceInterruptFired)return;
    $legacyConferenceInterruptFired=true;
    throw new RuntimeException('injected_legacy_conference_interruption');
};
add_action('dzn_phase_2a2p_after_evidence_insert',$legacyConferenceInterruptHook,1);
$legacyConferenceInterruptCaught=null;
try{$providerIngestService->ingest($legacyConferenceInterruptDelivery,dzn_mas_key('provider-legacy-conference-int-first'));}catch(Throwable$error){$legacyConferenceInterruptCaught=$error;}finally{remove_action('dzn_phase_2a2p_after_evidence_insert',$legacyConferenceInterruptHook,1);}
dzn_mas_assert($legacyConferenceInterruptFired===true&&$legacyConferenceInterruptCaught!==null,'interrupted conference-provenance legacy handoff must surface the injected failure');
$legacyConferenceInterruptDigest=ProviderIntegrationIdempotency::providerEventKey($legacyConferenceInterruptEvent);
$legacyConferenceInterruptCanonical=CanonicalAttendanceIdempotency::providerEventKey($legacyConferenceInterruptEvent);
$legacyConferenceInterruptReceipt=$providerReceipt($legacyConferenceInterruptDigest);
dzn_mas_assert($legacyConferenceInterruptReceipt!==null&&$providerCanonicalRows($legacyConferenceInterruptCanonical)===0,'interrupted conference-provenance legacy handoff must leave no canonical evidence');
$legacyConferenceInterruptContext=array(
    'provider_code'=>'google_meet','lesson_id'=>(int)$providerInterruptOccurrence['lesson_id'],'schedule_version_id'=>(int)$providerInterruptOccurrence['version_id'],
    'participant_role'=>'teacher','provider_account_digest'=>ProviderIntegrationIdempotency::evidence($legacyConferenceInterruptAccount),
    'provider_payload_digest'=>ProviderIntegrationIdempotency::providerPayload('provider-payload-provider-legacy-conference-int'),
    'observed_at'=>$legacyConferenceInterruptObserved,'join_at_utc'=>(string)$providerInterruptOccurrence['start'],'leave_at_utc'=>$legacyConferenceInterruptLeave,
);
$wpdb->update($p.'provider_ingest_events',array('event_fact_digest'=>ProviderIntegrationIdempotency::payload($legacyConferenceInterruptContext)),array('id'=>(int)$legacyConferenceInterruptReceipt->id));
$legacyConferenceInterruptConflictBefore=$providerConflictCount((int)$providerInterruptOccurrence['lesson_id']);
$legacyConferenceInterruptReplay=$providerIngestService->ingest($legacyConferenceInterruptDelivery,dzn_mas_key('provider-legacy-conference-int-replay'));
dzn_mas_assert(($legacyConferenceInterruptReplay['processing_state']??'')==='deferred'&&!empty($legacyConferenceInterruptReplay['deferred'])&&empty($legacyConferenceInterruptReplay['conflict'])&&($legacyConferenceInterruptReplay['reason_code']??'')==='legacy_handoff_evidence_unverified','interrupted conference-provenance legacy handoff without corroboration must defer explicitly');
dzn_mas_assert($providerCanonicalRows($legacyConferenceInterruptCanonical)===0&&$providerConflictCount((int)$providerInterruptOccurrence['lesson_id'])===$legacyConferenceInterruptConflictBefore,'interrupted conference-provenance legacy deferral must leave zero evidence and no conflict');

// 5r. Pre-upgrade Teacher/Student mapping receipts keep their original payload shape and replay
// exactly without writing or rewriting the stored mapping.
foreach(array(
    'teacher'=>array('participant_id'=>(int)$meetOccurrence['teacher_id'],'account'=>'users/meet-preupgrade-teacher-'.$runSuffix),
    'student'=>array('participant_id'=>(int)$meetOccurrence['student_id'],'account'=>'users/meet-preupgrade-student-'.$runSuffix),
) as $role=>$seed){
    $seedNow=gmdate('Y-m-d H:i:s');
    $seedDigest=CanonicalAttendanceIdempotency::evidence((string)$seed['account']);
    $seedProvenance=hash('sha256','preupgrade-provenance-'.$role.'-'.$runSuffix);
    $seedEvidence=hash('sha256','preupgrade-evidence-'.$role.'-'.$runSuffix);
    $seedMappingInsert=$wpdb->insert($p.'canonical_attendance_participant_mappings',array(
        'uid'=>Identifier::uid(),'provider_code'=>'google_meet','provider_account_digest'=>$seedDigest,
        'participant_role'=>$role,'participant_id'=>(int)$seed['participant_id'],'state'=>'verified',
        'provenance_digest'=>$seedProvenance,'evidence_reference_digest'=>$seedEvidence,
        'verified_at'=>$seedNow,'revoked_at'=>null,'mapping_version'=>1,
        'recorded_at'=>$seedNow,'recorded_by'=>1,'updated_at'=>$seedNow,'updated_by'=>1,
    ));
    dzn_mas_assert($seedMappingInsert===1,'pre-upgrade '.$role.' mapping fixture must insert');
    $seedMappingId=(int)$wpdb->insert_id;
    $legacyKey='preupgrade-'.$role.'-'.$runSuffix;
    $legacyFacts=array(
        'domain'=>'canonical_attendance_v1','operation'=>'record_participant_mapping',
        'provider_code'=>'google_meet','provider_account_digest'=>$seedDigest,
        'participant_role'=>$role,'participant_id'=>(int)$seed['participant_id'],'state'=>'verified',
    );
    $legacyPayload=CanonicalAttendanceIdempotency::payload($legacyFacts);
    $legacyCommandDigest=CanonicalAttendanceIdempotency::key($legacyKey);
    $legacyCommandInsert=$wpdb->insert($p.'canonical_attendance_commands',array(
        'uid'=>Identifier::uid(),'command_domain'=>'canonical_attendance_v1','operation'=>'record_participant_mapping',
        'command_key_digest'=>$legacyCommandDigest,'command_payload_digest'=>$legacyPayload,
        'subject_id'=>$seedMappingId,'result_state'=>'verified','created_at'=>$seedNow,'created_by'=>1,
    ));
    dzn_mas_assert($legacyCommandInsert===1,'pre-upgrade '.$role.' command fixture must insert');
    $beforeCommands=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands");
    $beforeMappings=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_participant_mappings");
    $replayResult=$identity->record(array(
        'provider_code'=>'google_meet','provider_account_key'=>(string)$seed['account'],
        'participant_role'=>$role,'participant_id'=>(int)$seed['participant_id'],'state'=>'verified',
        'provenance_reference'=>'post-upgrade-provenance-'.$role.'-'.$runSuffix,
        'evidence_reference'=>'post-upgrade-evidence-'.$role.'-'.$runSuffix,
    ),$legacyKey);
    dzn_mas_assert(!empty($replayResult['idempotent'])&&(int)($replayResult['mapping_id']??0)===$seedMappingId,'pre-upgrade '.$role.' mapping exact retry must replay its existing receipt');
    $seedAfter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_participant_mappings WHERE id=%d",$seedMappingId));
    dzn_mas_assert($seedAfter!==null&&(string)$seedAfter->state==='verified'&&(int)$seedAfter->mapping_version===1&&hash_equals($seedProvenance,(string)$seedAfter->provenance_digest)&&hash_equals($seedEvidence,(string)$seedAfter->evidence_reference_digest),'pre-upgrade '.$role.' exact retry must not rewrite the stored mapping');
    dzn_mas_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands")===$beforeCommands&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_participant_mappings")===$beforeMappings,'pre-upgrade '.$role.' exact retry must not write command or mapping rows');
}

// 5am. Uncorroborated historical Meet evidence (organized by digest shape alone) must never
// authorize new automatic delivery: organizer-plus-one legacy rows refuse both pending recovery and
// exact replay, while a legacy teacher/student pair in the exact authorized occurrence with a
// current organizer-space binding and independent liaison mapping is a corroborated positive control.
$legacyConnectionSnapshot=$wpdb->get_results("SELECT id,connected_at,disconnected_at FROM {$p}meet_workspace_connections ORDER BY id")?:array();
$legacyActiveConnection=$wpdb->get_row("SELECT * FROM {$p}meet_workspace_connections WHERE active_slot=1 AND connection_state IN ('connected','refresh_failed') ORDER BY id DESC LIMIT 1");
dzn_mas_assert($legacyActiveConnection!==null&&$legacyConnectionSnapshot!==array(),'legacy corroboration fixture requires an active organizer connection');
$legacySetConnections=static function(string $occurrenceStart) use($wpdb,$p,$legacyActiveConnection,$legacyConnectionSnapshot):void{
    $activeStart=gmdate('Y-m-d H:i:s',strtotime($occurrenceStart.' UTC')-2400);
    foreach($legacyConnectionSnapshot as$row){
        if((int)$row->id===(int)$legacyActiveConnection->id){
            $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$activeStart,'disconnected_at'=>null),array('id'=>(int)$row->id));
        }else{
            $wpdb->update($p.'meet_workspace_connections',array('connected_at'=>'2020-01-01 00:00:00','disconnected_at'=>'2020-02-01 00:00:00'),array('id'=>(int)$row->id));
        }
    }
};
$legacyRestoreConnections=static function() use($wpdb,$p,$legacyConnectionSnapshot):void{
    foreach($legacyConnectionSnapshot as$row)$wpdb->update($p.'meet_workspace_connections',array('connected_at'=>$row->connected_at,'disconnected_at'=>$row->disconnected_at),array('id'=>(int)$row->id));
};
$legacyMeetCase=function(string $label,int $pastSeconds,array $participants,?array $chainOverride=null) use($scopeChain,$occurrence,$workspace,$bindSpaceReference,$mapLiaison,$currentOrganizerBinding,$clearLiaisonMappings,$directMapAccount,$directProviderInput,$directProviderIngest,$wpdb,$p,$runSuffix,$directObserved,$caseFor,$outcomeCount,$lessonState,$legacySetConnections):array{
    $o=$occurrence($chainOverride??$scopeChain,$label,$pastSeconds);
    $legacySetConnections((string)$o['start']);
    $now=gmdate('Y-m-d H:i:s');
    $spaceName='spaces/'.$label.'-'.$runSuffix;
    $classroom=$workspace->insertClassroom(array(
        'uid'=>Identifier::uid(),'lesson_id'=>(int)$o['lesson_id'],'schedule_version_id'=>(int)$o['version_id'],
        'space_name'=>$spaceName,'booking_confirmation_id'=>null,'classroom_kind'=>'canonical_term_lesson',
        'teacher_id'=>(int)$o['teacher_id'],'student_id'=>(int)$o['student_id'],
        'teacher_email_digest'=>hash('sha256',$label.'-teacher-'.$runSuffix),'student_email_digest'=>hash('sha256',$label.'-student-'.$runSuffix),
        'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),'calendar_id'=>'primary',
        'classroom_state'=>'ready','active_slot'=>1,'recording_state'=>'disabled','cohost_state'=>'ready',
        'starts_at_utc'=>(string)$o['start'],'ends_at_utc'=>(string)$o['end'],'schedule_timezone'=>'UTC','version'=>1,
        'created_at'=>$now,'created_by'=>1,'updated_at'=>$now,'updated_by'=>1,
    ));
    dzn_mas_assert($classroom>0,'legacy corroboration classroom fixture must insert');
    $bindSpaceReference((int)$classroom,$spaceName);
    $recordId=$workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>$classroom,'conference_record_name'=>'conferenceRecords/'.$label.'-'.$runSuffix,
        'space_name'=>$spaceName,'start_time'=>(string)$o['start'],'end_time'=>(string)$o['end'],
        'recording_expected'=>0,'confirmation_version'=>null,'discovered_at'=>$now,'created_at'=>$now,
    ));
    dzn_mas_assert($recordId>0,'legacy corroboration conference record fixture must insert');
    $scope='google-meet-conference:'.$recordId;
    $clearLiaisonMappings();
    $organizerAccount='users/'.$label.'-organizer-'.$runSuffix;
    $mapLiaison($organizerAccount,$label.'-organizer',$currentOrganizerBinding());
    $inputs=array();
    foreach($participants as$index=>$spec){
        $role=(string)$spec['role'];
        $account=(string)$spec['account'];
        $rowLabel=$label.'-'.$index;
        if(!empty($spec['map'])){
            $participantId=$role==='teacher'?(int)$o['teacher_id']:($role==='student'?(int)$o['student_id']:0);
            dzn_mas_assert($participantId>0,'legacy corroborated participant mapping requires canonical participant');
            $directMapAccount('google_meet',$role,$participantId,$account,$rowLabel);
        }
        $input=$directProviderInput($o,'google_meet',$role,$account,$scope,$rowLabel,$directObserved);
        $key=dzn_mas_key('legacy-corroboration-'.$rowLabel);
        $directProviderIngest($o,$input,$key);
        $inputs[]=array('input'=>$input,'key'=>$key,'row_label'=>$rowLabel);
    }
    $case=$caseFor((int)$o['lesson_id'],(int)$o['version_id']);
    dzn_mas_assert($case!==null,'legacy corroboration fixture must create a canonical case');
    $evidenceRows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_evidence WHERE case_id=%d AND evidence_kind='provider_interval' ORDER BY id",(int)$case->id))?:array();
    dzn_mas_assert(count($evidenceRows)===count($inputs),'legacy corroboration fixture must persist one evidence row per participant');
    foreach($evidenceRows as$evidenceRow){
        $matchedInput=null;
        foreach($inputs as$entry){
            $accountDigest=CanonicalAttendanceIdempotency::evidence((string)$entry['input']['provider_account_key']);
            if(hash_equals($accountDigest,(string)$evidenceRow->provider_account_digest))$matchedInput=$entry;
        }
        dzn_mas_assert($matchedInput!==null,'legacy corroboration evidence must match its provider account');
        $legacySessionDigest=CanonicalAttendanceIdempotency::evidence((string)$matchedInput['input']['provider_session_key']);
        $updated=$wpdb->update($p.'canonical_attendance_evidence',array('provider_session_digest'=>$legacySessionDigest),array('id'=>(int)$evidenceRow->id));
        dzn_mas_assert($updated===1,'legacy corroboration evidence session digest update must succeed');
    }
    return array('occurrence'=>$o,'case'=>$case,'inputs'=>$inputs,'record_id'=>$recordId,'organizer_account'=>$organizerAccount);
};
try{
    $legacyPositive=$legacyMeetCase('legacy-corroborated-positive',1300,array(
        array('role'=>'teacher','account'=>'acct-legacy-positive-t-'.$runSuffix,'map'=>true),
        array('role'=>'student','account'=>'acct-legacy-positive-s-'.$runSuffix,'map'=>true),
    ));
    $legacySetConnections((string)$legacyPositive['occurrence']['start']);
    dzn_mas_assert((string)$caseFor((int)$legacyPositive['occurrence']['lesson_id'],(int)$legacyPositive['occurrence']['version_id'])->state==='settlement_pending','legacy corroborated positive fixture must begin pending');
    $legacyPositiveSettled=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending((int)$legacyPositive['case']->id));
    dzn_mas_assert((string)($legacyPositiveSettled['state']??'')==='settled','corroborated legacy teacher/student evidence must settle through the canonical authority');
    dzn_mas_assert($outcomeCount((int)$legacyPositive['occurrence']['lesson_id'])===1&&$lessonState((int)$legacyPositive['occurrence']['lesson_id'])==='completed','corroborated legacy evidence must record delivered truth and complete the Lesson');

    $legacyNegativeRecovery=$legacyMeetCase('legacy-uncorroborated-recovery',1200,array(
        array('role'=>'attendee','account'=>'users/legacy-uncorroborated-recovery-organizer-'.$runSuffix,'map'=>false),
        array('role'=>'attendee','account'=>'acct-legacy-recovery-genuine-'.$runSuffix,'map'=>false),
    ));
    $legacySetConnections((string)$legacyNegativeRecovery['occurrence']['start']);
    $legacyRecoveryState=$wpdb->update($p.'canonical_attendance_cases',array('state'=>'settlement_pending','updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>(int)$legacyNegativeRecovery['case']->id));
    dzn_mas_assert($legacyRecoveryState!==false&&(string)$caseFor((int)$legacyNegativeRecovery['occurrence']['lesson_id'],(int)$legacyNegativeRecovery['occurrence']['version_id'])->state==='settlement_pending','legacy organizer-plus-one recovery fixture must be pending');
    $legacyRecoveryResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending((int)$legacyNegativeRecovery['case']->id));
    dzn_mas_assert(!empty($legacyRecoveryResult['requires_review'])&&(string)($legacyRecoveryResult['state']??'')==='ready_for_review','legacy organizer-plus-one pending recovery must return to review');
    dzn_mas_assert($outcomeCount((int)$legacyNegativeRecovery['occurrence']['lesson_id'])===0&&$lessonState((int)$legacyNegativeRecovery['occurrence']['lesson_id'])==='authorised','legacy organizer-plus-one pending recovery must not deliver or complete');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",(int)$legacyNegativeRecovery['case']->id))===0,'legacy organizer-plus-one pending recovery must not record a settlement decision');
    dzn_mas_assert(in_array('provider_organizer_exclusion_unverified',$wpdb->get_col($wpdb->prepare("SELECT code FROM {$p}canonical_attendance_case_anomalies WHERE case_id=%d",(int)$legacyNegativeRecovery['case']->id)),true),'legacy organizer-plus-one recovery must record the organizer-exclusion anomaly');

    $legacyNegativeReplay=$legacyMeetCase('legacy-uncorroborated-replay',1100,array(
        array('role'=>'attendee','account'=>'users/legacy-uncorroborated-replay-organizer-'.$runSuffix,'map'=>false),
        array('role'=>'attendee','account'=>'acct-legacy-replay-genuine-'.$runSuffix,'map'=>false),
    ));
    $legacySetConnections((string)$legacyNegativeReplay['occurrence']['start']);
    $legacyReplayState=$wpdb->update($p.'canonical_attendance_cases',array('state'=>'settlement_pending','updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>(int)$legacyNegativeReplay['case']->id));
    dzn_mas_assert($legacyReplayState!==false&&(string)$caseFor((int)$legacyNegativeReplay['occurrence']['lesson_id'],(int)$legacyNegativeReplay['occurrence']['version_id'])->state==='settlement_pending','legacy organizer-plus-one replay fixture must be pending');
    $legacyReplayEntry=$legacyNegativeReplay['inputs'][1];
    $legacyReplayResult=$intake->ingestProviderEvidence((int)$legacyNegativeReplay['occurrence']['lesson_id'],(int)$legacyNegativeReplay['occurrence']['version_id'],$legacyReplayEntry['input'],$legacyReplayEntry['key']);
    dzn_mas_assert((string)($legacyReplayResult['state']??'')==='ready_for_review'&&empty($legacyReplayResult['settlement']),'legacy organizer-plus-one exact replay must return to review instead of settling');
    dzn_mas_assert($outcomeCount((int)$legacyNegativeReplay['occurrence']['lesson_id'])===0&&$lessonState((int)$legacyNegativeReplay['occurrence']['lesson_id'])==='authorised','legacy organizer-plus-one exact replay must not deliver or complete');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",(int)$legacyNegativeReplay['case']->id))===0,'legacy organizer-plus-one exact replay must not record a settlement decision');
}finally{
    $legacyRestoreConnections();
    $clearLiaisonMappings();
}

// 5an. A rescheduled booking retains old conference records in the same space. Organizer-space
// ownership of the old conference is not proof it belongs to the current confirmation version:
// old evidence must never create an identity mapping or a confirmed Teacher summary, while the
// current occurrence's bound conference and its own portal claims remain a positive control.
try{
    $clearLiaisonMappings();
    $bookingSource=(array)($fixture['sources'][0]??array());
    $bookingStudentId=(int)($bookingSource['student_id']??0);
    $bookingCourseId=(int)($bookingSource['course_id']??0);
    $bookingTeacherId=(int)($fixture['teachers'][0]??0);
    $bookingInstrumentId=(int)$wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d",$bookingCourseId));
    dzn_mas_assert($bookingStudentId>0&&$bookingTeacherId>0&&$bookingInstrumentId>0,'rescheduled booking fixture source identities required');
    $bookingNow=gmdate('Y-m-d H:i:s');
    $bookingStartTs=time()-7200;$bookingEndTs=$bookingStartTs+1800;
    $bookingStart=gmdate('Y-m-d H:i:s',$bookingStartTs);$bookingEnd=gmdate('Y-m-d H:i:s',$bookingEndTs);
    $bookingOldScheduled=gmdate('Y-m-d H:i:s',$bookingStartTs-86400);
    $bookingRequestInsert=$wpdb->insert($p.'booking_requests',array(
        'uid'=>Identifier::uid(),'reference_code'=>null,'student_id'=>$bookingStudentId,'requested_instrument_id'=>$bookingInstrumentId,
        'selected_intro_course_id'=>$bookingCourseId,'lifecycle_status'=>'closed','resolution_state'=>'teacher_confirmed',
        'retention_due_at'=>gmdate('Y-m-d H:i:s',time()+86400),'version'=>1,'created_at'=>$bookingNow,'updated_at'=>$bookingNow,'created_by'=>1,'updated_by'=>1,
    ));
    dzn_mas_assert($bookingRequestInsert===1,'rescheduled booking request fixture must insert');
    $bookingRequestId=(int)$wpdb->insert_id;
    $bookingRequestedTimeId=(int)$wpdb->get_var("SELECT COALESCE(MAX(requested_time_id),0)+1 FROM {$p}booking_request_teacher_deliveries");
    $bookingDeliveryInsert=$wpdb->insert($p.'booking_request_teacher_deliveries',array(
        'uid'=>Identifier::uid(),'booking_request_id'=>$bookingRequestId,'requested_time_id'=>$bookingRequestedTimeId,
        'teacher_id'=>$bookingTeacherId,'state'=>'confirmed','match_strength'=>'manual',
        'created_at'=>$bookingNow,'updated_at'=>$bookingNow,'responded_at'=>$bookingNow,
    ));
    dzn_mas_assert($bookingDeliveryInsert===1,'rescheduled booking delivery fixture must insert');
    $bookingDeliveryId=(int)$wpdb->insert_id;
    $bookingConfirmationInsert=$wpdb->insert($p.'booking_request_confirmations',array(
        'uid'=>Identifier::uid(),'delivery_id'=>$bookingDeliveryId,'booking_request_id'=>$bookingRequestId,
        'requested_time_id'=>$bookingRequestedTimeId,'teacher_id'=>$bookingTeacherId,'connection_id'=>0,
        'state'=>'confirmed','version'=>2,'starts_at_utc'=>$bookingStart,'ends_at_utc'=>$bookingEnd,
        'schedule_timezone'=>'UTC','local_wall_date'=>gmdate('Y-m-d',$bookingStartTs),'local_wall_time'=>gmdate('H:i:s',$bookingStartTs),
        'provider_code'=>'google_calendar','provider_event_digest'=>null,'failure_reason_code'=>null,
        'attempt_count'=>0,'next_attempt_at'=>null,'confirmed_at'=>$bookingNow,
        'created_at'=>$bookingNow,'created_by'=>1,'updated_at'=>$bookingNow,'updated_by'=>1,
    ));
    dzn_mas_assert($bookingConfirmationInsert===1,'rescheduled booking confirmation fixture must insert');
    $bookingConfirmationId=(int)$wpdb->insert_id;
    $bookingRescheduleAudit=$wpdb->insert($p.'platform_audit_events',array(
        'aggregate_type'=>'booking_request','aggregate_id'=>$bookingRequestId,'event_type'=>'booking_request.intro_rescheduled',
        'actor_type'=>'user','actor_id'=>1,'reason_code'=>'synthetic_reschedule',
        'safe_detail'=>(string)wp_json_encode(array('previous_starts_at_utc'=>$bookingOldScheduled)),
        'idempotency_key'=>hash('sha256','booking-reschedule-'.$runSuffix),'occurred_at'=>$bookingNow,
    ));
    dzn_mas_assert($bookingRescheduleAudit===1,'rescheduled booking audit fixture must insert');
    $bookingSpaceName='spaces/intro-rescheduled-'.$runSuffix;
    $bookingClassroom=$workspace->insertClassroom(array(
        'uid'=>Identifier::uid(),'lesson_id'=>null,'schedule_version_id'=>null,'booking_confirmation_id'=>$bookingConfirmationId,
        'space_name'=>$bookingSpaceName,'classroom_kind'=>'booking_confirmation','teacher_id'=>$bookingTeacherId,'student_id'=>$bookingStudentId,
        'teacher_email_digest'=>hash('sha256','booking-resched-teacher-'.$runSuffix),'student_email_digest'=>hash('sha256','booking-resched-student-'.$runSuffix),
        'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),'calendar_id'=>'primary',
        'classroom_state'=>'ready','active_slot'=>1,'recording_state'=>'disabled','cohost_state'=>'ready',
        'starts_at_utc'=>$bookingStart,'ends_at_utc'=>$bookingEnd,'schedule_timezone'=>'UTC','version'=>1,
        'created_at'=>$bookingNow,'created_by'=>1,'updated_at'=>$bookingNow,'updated_by'=>1,
    ));
    dzn_mas_assert($bookingClassroom>0,'rescheduled booking classroom fixture must insert');
    $bindSpaceReference((int)$bookingClassroom,$bookingSpaceName);
    $legacySetConnections($bookingStart);
    $bookingOrganizerAccount='users/booking-reschedule-organizer-'.$runSuffix;
    $mapLiaison($bookingOrganizerAccount,'booking-reschedule-organizer',$currentOrganizerBinding());
    $oldRecordName='conferenceRecords/booking-reschedule-old-'.$runSuffix;
    $oldRecordId=$workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>$bookingClassroom,'conference_record_name'=>$oldRecordName,
        'space_name'=>$bookingSpaceName,'start_time'=>gmdate('Y-m-d H:i:s',$bookingStartTs+300),'end_time'=>gmdate('Y-m-d H:i:s',$bookingStartTs+1500),
        'recording_expected'=>0,'confirmation_version'=>1,'discovered_at'=>$bookingNow,'created_at'=>$bookingNow,
    ));
    dzn_mas_assert($oldRecordId>0,'rescheduled booking old conference record must insert');
    $currentRecordName='conferenceRecords/booking-reschedule-current-'.$runSuffix;
    $currentRecordId=$workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>$bookingClassroom,'conference_record_name'=>$currentRecordName,
        'space_name'=>$bookingSpaceName,'start_time'=>$bookingStart,'end_time'=>$bookingEnd,
        'recording_expected'=>0,'confirmation_version'=>2,'discovered_at'=>$bookingNow,'created_at'=>$bookingNow,
    ));
    dzn_mas_assert($currentRecordId>0,'rescheduled booking current conference record must insert');
    $bookingOldAccountA='users/booking-old-a-'.$runSuffix;
    $bookingOldAccountB='users/booking-old-b-'.$runSuffix;
    $bookingCurrentAccountA='users/booking-current-a-'.$runSuffix;
    $bookingCurrentAccountB='users/booking-current-b-'.$runSuffix;
    $insertBookingSession=function(int $recordId,string $account,string $label,int $joinTs,int $leaveTs) use($wpdb,$p,$bookingClassroom,$runSuffix):void{
        $insert=$wpdb->insert($p.'meet_participant_sessions',array(
            'uid'=>Identifier::uid(),'classroom_id'=>$bookingClassroom,'conference_record_id'=>$recordId,
            'participant_name'=>'participants/'.$label.'-'.$runSuffix,'participant_type'=>'signedin',
            'participant_account_digest'=>CanonicalAttendanceIdempotency::evidence($account),
            'participant_session_name'=>'sessions/'.$label.'-'.$runSuffix,
            'join_at_utc'=>gmdate('Y-m-d H:i:s',$joinTs),'leave_at_utc'=>gmdate('Y-m-d H:i:s',$leaveTs),
            'observed_at'=>gmdate('Y-m-d H:i:s'),'mapped_role'=>null,'mapped_participant_id'=>null,
            'mapping_state'=>'unverified','created_at'=>gmdate('Y-m-d H:i:s'),
        ));
        dzn_mas_assert($insert===1,'booking occurrence session fixture must insert: '.$label);
    };
    $insertBookingSession($oldRecordId,$bookingOldAccountA,'booking-old-a',$bookingStartTs+300,$bookingStartTs+1500);
    $insertBookingSession($oldRecordId,$bookingOldAccountB,'booking-old-b',$bookingStartTs+300,$bookingStartTs+1500);
    $insertBookingSession($currentRecordId,$bookingCurrentAccountA,'booking-current-a',$bookingStartTs+600,$bookingStartTs+2000);
    $bookingOldClaims=new MeetAttendanceClaimService($workspace);
    $bookingOldClaims->record((int)$bookingClassroom,'teacher',$bookingTeacherId,$bookingStartTs+300);
    $bookingOldClaims->record((int)$bookingClassroom,'student',$bookingStudentId,$bookingStartTs+340);
    $bookingReconciledOld=(new MeetAttendanceService($workspace))->reconcileClassroom((int)$bookingClassroom,$oldRecordName);
    dzn_mas_assert(($bookingReconciledOld['reconciled']??true)===false&&(string)($bookingReconciledOld['reason']??'')==='conference_record_not_occurrence_bound','rescheduled booking attendance must refuse an unbound old conference record');
    $bookingOrganizerAuthority=new MeetOrganizerAuthority($workspace);
    $oldRecordRow=$workspace->conferenceRecordByName($oldRecordName);
    $currentRecordRow=$workspace->conferenceRecordByName($currentRecordName);
    dzn_mas_assert($oldRecordRow!==null&&$currentRecordRow!==null,'rescheduled booking conference rows must be loadable');
    $oldBookingOrganizerState=$bookingOrganizerAuthority->forOccurrence((int)$bookingClassroom,$bookingStart,$bookingEnd,CanonicalAttendanceRule::RULE_VERSION,MeetOrganizerAuthority::conferenceSpans(array($oldRecordRow)));
    dzn_mas_assert(empty($oldBookingOrganizerState['defer']),'old same-space conference must still pass organizer ownership in this fixture');
    $oldBookingAutoMap=(new MeetAttendanceClaimService($workspace))->autoMap((object)$workspace->classroom((int)$bookingClassroom),$oldBookingOrganizerState);
    dzn_mas_assert((int)($oldBookingAutoMap['mapped']??1)===0&&$allMappingRoles(array($bookingOldAccountA,$bookingOldAccountB))===array(),'old same-space conference evidence must not create a durable identity mapping');
    $bookingSummaryBefore=(new MeetAttendanceSummaryService($workspace))->forClassroom((int)$bookingClassroom,1,true);
    dzn_mas_assert(($bookingSummaryBefore['state']??'')!=='confirmed'&&($bookingSummaryBefore['reason']??'')==='participants_below_two','rescheduled booking summary must ignore confirmed old-conference presence');
    $insertBookingSession($currentRecordId,$bookingCurrentAccountB,'booking-current-b',$bookingStartTs+660,$bookingStartTs+2060);
    $bookingCurrentClaims=new MeetAttendanceClaimService($workspace);
    $bookingCurrentClaims->record((int)$bookingClassroom,'teacher',$bookingTeacherId,$bookingStartTs+600);
    $bookingCurrentClaims->record((int)$bookingClassroom,'student',$bookingStudentId,$bookingStartTs+660);
    $currentBookingOrganizerState=$bookingOrganizerAuthority->forOccurrence((int)$bookingClassroom,$bookingStart,$bookingEnd,CanonicalAttendanceRule::RULE_VERSION,MeetOrganizerAuthority::conferenceSpans(array($currentRecordRow)));
    dzn_mas_assert(empty($currentBookingOrganizerState['defer']),'current booking occurrence organizer authority must resolve for the positive control');
    $currentBookingAutoMap=(new MeetAttendanceClaimService($workspace))->autoMap((object)$workspace->classroom((int)$bookingClassroom),$currentBookingOrganizerState);
    dzn_mas_assert((int)($currentBookingAutoMap['mapped']??0)===2&&$allMappingRoles(array($bookingCurrentAccountA,$bookingCurrentAccountB))===array('student','teacher'),'current occurrence conference evidence must create its own verified identity mappings');
    $bookingSummaryAfter=(new MeetAttendanceSummaryService($workspace))->forClassroom((int)$bookingClassroom,1,true);
    dzn_mas_assert(($bookingSummaryAfter['state']??'')==='confirmed'&&($bookingSummaryAfter['reason']??'')==='presence_confirmed','current occurrence conference evidence must produce a confirmed Teacher summary');
}finally{
    $legacyRestoreConnections();
    $clearLiaisonMappings();
}

// 5ao. Completion-only recovery must pin the observed delivered outcome through completion and
// final verification. A concurrent second connection that completes the Lesson and replaces
// delivered outcome A with delivered outcome B must force review without acknowledging B.
$deliveredRaceOccurrence=$occurrence($holdChain,'completion-only-delivered-replacement-race',1000);
$deliveredRaceTeacher='acct-delivered-race-t-'.$runSuffix;
$deliveredRaceStudent='acct-delivered-race-s-'.$runSuffix;
$directMapAccount('google_meet','teacher',(int)$deliveredRaceOccurrence['teacher_id'],$deliveredRaceTeacher,'delivered-race-t');
$directMapAccount('google_meet','student',(int)$deliveredRaceOccurrence['student_id'],$deliveredRaceStudent,'delivered-race-s');
$directProviderIngest($deliveredRaceOccurrence,$directProviderInput($deliveredRaceOccurrence,'google_meet','teacher',$deliveredRaceTeacher,'google-meet-conference:delivered-race-a-'.$runSuffix,'delivered-race-t',$directObserved),dzn_mas_key('delivered-race-t'));
$directProviderIngest($deliveredRaceOccurrence,$directProviderInput($deliveredRaceOccurrence,'google_meet','student',$deliveredRaceStudent,'google-meet-conference:delivered-race-b-'.$runSuffix,'delivered-race-s',$directObserved),dzn_mas_key('delivered-race-s'));
$deliveredRaceCase=$caseFor((int)$deliveredRaceOccurrence['lesson_id'],(int)$deliveredRaceOccurrence['version_id']);
dzn_mas_assert($deliveredRaceCase!==null&&(string)$deliveredRaceCase->state==='ready_for_review','delivered replacement race fixture must begin in review');
$deliveredRaceCaseId=(int)$deliveredRaceCase->id;
$deliveredRacePatched=$wpdb->update($p.'canonical_attendance_cases',array('state'=>'settlement_pending','updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>$deliveredRaceCaseId));
dzn_mas_assert($deliveredRacePatched===1,'delivered replacement race fixture must simulate pending recovery');
$delivery->record((int)$deliveredRaceOccurrence['lesson_id'],'authorised',array(
    'outcome_code'=>'delivered','reason_code'=>'synthetic_delivered_replacement_race',
    'evidence_channel'=>'authenticated_platform','evidence_reference'=>'delivered-race-a-'.$runSuffix,
    'evidence_at'=>gmdate('Y-m-d H:i:s'),
),dzn_mas_key('delivered-race-outcome-a'));
$deliveredRaceOutcomeA=$outcome((int)$deliveredRaceOccurrence['lesson_id']);
dzn_mas_assert($deliveredRaceOutcomeA!==null&&(string)$deliveredRaceOutcomeA->outcome_code==='delivered'&&(int)$deliveredRaceOutcomeA->id>0&&$outcomeCount((int)$deliveredRaceOccurrence['lesson_id'])===1&&$lessonState((int)$deliveredRaceOccurrence['lesson_id'])==='authorised','delivered replacement race fixture must hold one delivered outcome on an authorised Lesson');
$deliveredRaceOutcomeAId=(int)$deliveredRaceOutcomeA->id;
$deliveredRaceEnv=getenv();
$deliveredRaceEnv=is_array($deliveredRaceEnv)?$deliveredRaceEnv:array();
$deliveredRaceEnv['DZN_DELIVERY_RECOVERY_RACE']='worker';
$deliveredRaceEnv['DZN_DELIVERY_RACE_MODE']='complete_replace_delivered';
$deliveredRaceEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
$deliveredRaceEnv['DZN_DELIVERY_RACE_LESSON']=(string)$deliveredRaceOccurrence['lesson_id'];
$deliveredRaceEnv['DZN_DELIVERY_RACE_OUTCOME']=(string)$deliveredRaceOutcomeAId;
$deliveredRaceEnv['DZN_DELIVERY_RACE_USER']='1';
$deliveredRaceEnv['DZN_DELIVERY_RACE_LABEL']=$runSuffix;
$deliveredRaceEnv['PATH']=(string)getenv('PATH');
$deliveredRaceEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
$deliveredRaceParentConnection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
$deliveredRaceDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
$deliveredRaceChild=null;$deliveredRaceHookFired=false;
$deliveredRaceHook=function(int $caseId,int $lessonId) use(&$deliveredRaceChild,&$deliveredRaceHookFired,$deliveredRaceCaseId,$deliveredRaceEnv):void{
    if($caseId!==$deliveredRaceCaseId||$deliveredRaceHookFired)return;
    $deliveredRaceHookFired=true;
    $pipes=array();
    $process=proc_open(array(PHP_BINARY,__DIR__.'/meet-delivery-recovery-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,$deliveredRaceEnv);
    if(!is_resource($process)){$deliveredRaceChild=array('exit'=>-1,'decoded'=>null,'stderr'=>'helper_start_failed');return;}
    fclose($pipes[0]);
    $stdout=(string)stream_get_contents($pipes[1]);$stderr=(string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    $exit=proc_close($process);
    $deliveredRaceChild=array('exit'=>$exit,'stdout'=>$stdout,'stderr'=>$stderr,'decoded'=>json_decode($stdout,true));
};
add_action('dzn_phase_2a2p_before_settlement_convergence',$deliveredRaceHook,10,2);
$deliveredRaceResult=null;$deliveredRaceError=null;
try{
    $deliveredRaceResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($deliveredRaceCaseId));
}catch(Throwable $error){
    $deliveredRaceError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_settlement_convergence',$deliveredRaceHook,10);
}
dzn_mas_assert($deliveredRaceHookFired===true&&$deliveredRaceError===null,'delivered replacement recovery must reach the pre-convergence boundary and fail closed without an uncaught error: '.($deliveredRaceError?$deliveredRaceError->getMessage():'no-hook'));
dzn_mas_assert(is_array($deliveredRaceChild)&&(int)$deliveredRaceChild['exit']===0&&is_array($deliveredRaceChild['decoded'])&&($deliveredRaceChild['decoded']['ok']??false)===true,'concurrent delivered replacement helper must succeed: '.wp_json_encode($deliveredRaceChild));
dzn_mas_assert((int)($deliveredRaceChild['decoded']['connection_id']??0)>0&&(int)$deliveredRaceChild['decoded']['connection_id']!==$deliveredRaceParentConnection&&(string)($deliveredRaceChild['decoded']['database']??'')===$deliveredRaceDatabase,'delivered replacement race must run on a second database connection');
dzn_mas_assert(is_array($deliveredRaceResult)&&!empty($deliveredRaceResult['requires_review'])&&(string)($deliveredRaceResult['state']??'')==='ready_for_review','delivered replacement recovery must return the case to review instead of settling');
$deliveredRaceOutcomeB=$outcome((int)$deliveredRaceOccurrence['lesson_id']);
dzn_mas_assert($deliveredRaceOutcomeB!==null&&(string)$deliveredRaceOutcomeB->outcome_code==='delivered'&&(int)$deliveredRaceOutcomeB->id===(int)($deliveredRaceChild['decoded']['outcome_id']??0)&&(int)$deliveredRaceOutcomeB->id!==$deliveredRaceOutcomeAId,'delivered replacement race must leave the child delivered successor effective');
dzn_mas_assert($outcomeCount((int)$deliveredRaceOccurrence['lesson_id'])===2&&$lessonState((int)$deliveredRaceOccurrence['lesson_id'])==='completed','delivered replacement race must preserve append-only outcomes and the concurrent completion');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$deliveredRaceCaseId))===0,'delivered replacement race must not record settlement against the successor outcome');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND result_outcome_id IS NOT NULL",$deliveredRaceCaseId))===0,'delivered replacement race must not acknowledge any delivered outcome ID');

// 5ap. Booking claim correlation binds both the claim and the conference to the exact current
// confirmation version; atomic mapping revalidation refuses an old claim and a two-connection
// confirmation change committed at the mapping boundary.
try{
    $clearLiaisonMappings();
    $claimSource=(array)($fixture['sources'][0]??array());
    $claimStudentId=(int)($claimSource['student_id']??0);
    $claimCourseId=(int)($claimSource['course_id']??0);
    $claimTeacherId=(int)($fixture['teachers'][0]??0);
    $claimInstrumentId=(int)$wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d",$claimCourseId));
    dzn_mas_assert($claimStudentId>0&&$claimTeacherId>0&&$claimInstrumentId>0,'booking claim version fixture identity required');
    $claimNow=gmdate('Y-m-d H:i:s');
    $claimStartTs=time()-7000;$claimEndTs=$claimStartTs+1800;
    $claimStart=gmdate('Y-m-d H:i:s',$claimStartTs);$claimEnd=gmdate('Y-m-d H:i:s',$claimEndTs);
    $claimRequestInsert=$wpdb->insert($p.'booking_requests',array(
        'uid'=>Identifier::uid(),'reference_code'=>null,'student_id'=>$claimStudentId,'requested_instrument_id'=>$claimInstrumentId,
        'selected_intro_course_id'=>$claimCourseId,'lifecycle_status'=>'closed','resolution_state'=>'teacher_confirmed',
        'retention_due_at'=>gmdate('Y-m-d H:i:s',time()+86400),'version'=>1,'created_at'=>$claimNow,'updated_at'=>$claimNow,'created_by'=>1,'updated_by'=>1,
    ));
    dzn_mas_assert($claimRequestInsert===1,'booking claim version request fixture must insert');
    $claimRequestId=(int)$wpdb->insert_id;
    $claimRequestedTimeId=(int)$wpdb->get_var("SELECT COALESCE(MAX(requested_time_id),0)+1 FROM {$p}booking_request_teacher_deliveries");
    $claimDeliveryInsert=$wpdb->insert($p.'booking_request_teacher_deliveries',array(
        'uid'=>Identifier::uid(),'booking_request_id'=>$claimRequestId,'requested_time_id'=>$claimRequestedTimeId,
        'teacher_id'=>$claimTeacherId,'state'=>'confirmed','match_strength'=>'manual',
        'created_at'=>$claimNow,'updated_at'=>$claimNow,'responded_at'=>$claimNow,
    ));
    dzn_mas_assert($claimDeliveryInsert===1,'booking claim version delivery fixture must insert');
    $claimDeliveryId=(int)$wpdb->insert_id;
    $claimConfirmationInsert=$wpdb->insert($p.'booking_request_confirmations',array(
        'uid'=>Identifier::uid(),'delivery_id'=>$claimDeliveryId,'booking_request_id'=>$claimRequestId,
        'requested_time_id'=>$claimRequestedTimeId,'teacher_id'=>$claimTeacherId,'connection_id'=>0,
        'state'=>'confirmed','version'=>1,'starts_at_utc'=>$claimStart,'ends_at_utc'=>$claimEnd,
        'schedule_timezone'=>'UTC','local_wall_date'=>gmdate('Y-m-d',$claimStartTs),'local_wall_time'=>gmdate('H:i:s',$claimStartTs),
        'provider_code'=>'google_calendar','provider_event_digest'=>null,'failure_reason_code'=>null,
        'attempt_count'=>0,'next_attempt_at'=>null,'confirmed_at'=>$claimNow,
        'created_at'=>$claimNow,'created_by'=>1,'updated_at'=>$claimNow,'updated_by'=>1,
    ));
    dzn_mas_assert($claimConfirmationInsert===1,'booking claim version confirmation fixture must insert');
    $claimConfirmationId=(int)$wpdb->insert_id;
    $claimSpaceName='spaces/booking-claim-version-'.$runSuffix;
    $claimClassroom=$workspace->insertClassroom(array(
        'uid'=>Identifier::uid(),'lesson_id'=>null,'schedule_version_id'=>null,'booking_confirmation_id'=>$claimConfirmationId,
        'space_name'=>$claimSpaceName,'classroom_kind'=>'booking_confirmation','teacher_id'=>$claimTeacherId,'student_id'=>$claimStudentId,
        'teacher_email_digest'=>hash('sha256','booking-claim-teacher-'.$runSuffix),'student_email_digest'=>hash('sha256','booking-claim-student-'.$runSuffix),
        'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),'calendar_id'=>'primary',
        'classroom_state'=>'ready','active_slot'=>1,'recording_state'=>'disabled','cohost_state'=>'ready',
        'starts_at_utc'=>$claimStart,'ends_at_utc'=>$claimEnd,'schedule_timezone'=>'UTC','version'=>1,
        'created_at'=>$claimNow,'created_by'=>1,'updated_at'=>$claimNow,'updated_by'=>1,
    ));
    dzn_mas_assert($claimClassroom>0,'booking claim version classroom fixture must insert');
    $bindSpaceReference((int)$claimClassroom,$claimSpaceName);
    $legacySetConnections($claimStart);
    $mapLiaison('users/booking-claim-organizer-'.$runSuffix,'booking-claim-organizer',$currentOrganizerBinding());
    $claimRecordName='conferenceRecords/booking-claim-version-'.$runSuffix;
    $claimRecordId=$workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>$claimClassroom,'conference_record_name'=>$claimRecordName,
        'space_name'=>$claimSpaceName,'start_time'=>$claimStart,'end_time'=>$claimEnd,
        'recording_expected'=>0,'confirmation_version'=>2,'discovered_at'=>$claimNow,'created_at'=>$claimNow,
    ));
    dzn_mas_assert($claimRecordId>0,'booking claim version conference record fixture must insert');
    $claimTeacherAccount='users/booking-claim-teacher-'.$runSuffix;
    $claimStudentAccount='users/booking-claim-student-'.$runSuffix;
    foreach(array(array($claimTeacherAccount,'claim-teacher',$claimStartTs+600),array($claimStudentAccount,'claim-student',$claimStartTs+660)) as$claimSessionSpec){
        $claimSessionInsert=$wpdb->insert($p.'meet_participant_sessions',array(
            'uid'=>Identifier::uid(),'classroom_id'=>$claimClassroom,'conference_record_id'=>$claimRecordId,
            'participant_name'=>'participants/'.$claimSessionSpec[1].'-'.$runSuffix,'participant_type'=>'signedin',
            'participant_account_digest'=>CanonicalAttendanceIdempotency::evidence($claimSessionSpec[0]),
            'participant_session_name'=>'sessions/'.$claimSessionSpec[1].'-'.$runSuffix,
            'join_at_utc'=>gmdate('Y-m-d H:i:s',$claimSessionSpec[2]),'leave_at_utc'=>gmdate('Y-m-d H:i:s',$claimSessionSpec[2]+1400),
            'observed_at'=>gmdate('Y-m-d H:i:s'),'mapped_role'=>null,'mapped_participant_id'=>null,
            'mapping_state'=>'unverified','created_at'=>gmdate('Y-m-d H:i:s'),
        ));
        dzn_mas_assert($claimSessionInsert===1,'booking claim version session fixture must insert');
    }
    $claimService=new MeetAttendanceClaimService($workspace);
    $claimService->record((int)$claimClassroom,'teacher',$claimTeacherId,$claimStartTs+600);
    $claimVersionBump=$wpdb->update($p.'booking_request_confirmations',array('version'=>2,'updated_at'=>$claimNow),array('id'=>$claimConfirmationId));
    dzn_mas_assert($claimVersionBump===1,'booking claim version fixture must advance confirmation to version 2');
    $claimAuthority=new MeetOrganizerAuthority($workspace);
    $claimRecordRow=$workspace->conferenceRecordByName($claimRecordName);
    dzn_mas_assert($claimRecordRow!==null,'booking claim version record row must load');
    $claimOrganizerState=$claimAuthority->forOccurrence((int)$claimClassroom,$claimStart,$claimEnd,CanonicalAttendanceRule::RULE_VERSION,MeetOrganizerAuthority::conferenceSpans(array($claimRecordRow)));
    dzn_mas_assert(empty($claimOrganizerState['defer']),'booking claim version organizer authority must resolve');
    $oldClaimMap=$claimService->autoMap($workspace->classroom((int)$claimClassroom),$claimOrganizerState);
    dzn_mas_assert((int)($oldClaimMap['mapped']??1)===0&&$allMappingRoles(array($claimTeacherAccount))===array(),'old confirmation-version claim inside timing tolerance must never map a current conference session');
    $claimService->record((int)$claimClassroom,'teacher',$claimTeacherId,$claimStartTs+602);
    $currentClaimMap=$claimService->autoMap($workspace->classroom((int)$claimClassroom),$claimOrganizerState);
    dzn_mas_assert((int)($currentClaimMap['mapped']??0)===1&&$allMappingRoles(array($claimTeacherAccount))===array('teacher'),'current confirmation-version claim must map the current conference session');
    $claimService->record((int)$claimClassroom,'student',$claimStudentId,$claimStartTs+660);
    $bookingRaceEnv=getenv();
    $bookingRaceEnv=is_array($bookingRaceEnv)?$bookingRaceEnv:array();
    $bookingRaceEnv['DZN_BOOKING_CLAIM_RACE']='worker';
    $bookingRaceEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
    $bookingRaceEnv['DZN_BOOKING_CLAIM_RACE_CONFIRMATION']=(string)$claimConfirmationId;
    $bookingRaceEnv['PATH']=(string)getenv('PATH');
    $bookingRaceEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
    $claimParentConnection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
    $claimDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
    $claimRaceChild=null;$claimRaceFired=false;
    $claimRaceHook=function(int $classroomId,string $role,int $claimId,string $digest) use(&$claimRaceChild,&$claimRaceFired,$claimClassroom,$bookingRaceEnv):void{
        if($classroomId!==(int)$claimClassroom||$role!=='student'||$claimRaceFired)return;
        $claimRaceFired=true;
        $pipes=array();
        $process=proc_open(array(PHP_BINARY,__DIR__.'/meet-booking-claim-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,$bookingRaceEnv);
        if(!is_resource($process)){$claimRaceChild=array('exit'=>-1,'decoded'=>null,'stderr'=>'helper_start_failed');return;}
        fclose($pipes[0]);
        $stdout=(string)stream_get_contents($pipes[1]);$stderr=(string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);
        $exit=proc_close($process);
        $claimRaceChild=array('exit'=>$exit,'stdout'=>$stdout,'stderr'=>$stderr,'decoded'=>json_decode($stdout,true));
    };
    add_action('dzn_meet_attendance_claim_before_transaction',$claimRaceHook,10,4);
    $boundaryClaimMap=null;$boundaryError=null;
    try{
        $boundaryClaimMap=$claimService->autoMap($workspace->classroom((int)$claimClassroom),$claimOrganizerState);
    }catch(Throwable $error){
        $boundaryError=$error;
    }finally{
        remove_action('dzn_meet_attendance_claim_before_transaction',$claimRaceHook,10);
    }
    dzn_mas_assert($claimRaceFired===true&&$boundaryError===null,'booking claim mapping boundary must reach the race hook and fail closed: '.($boundaryError?$boundaryError->getMessage():'no-hook'));
    dzn_mas_assert(is_array($claimRaceChild)&&(int)$claimRaceChild['exit']===0&&is_array($claimRaceChild['decoded'])&&($claimRaceChild['decoded']['ok']??false)===true,'booking claim race helper must succeed: '.wp_json_encode($claimRaceChild));
    dzn_mas_assert((int)($claimRaceChild['decoded']['connection_id']??0)>0&&(int)$claimRaceChild['decoded']['connection_id']!==$claimParentConnection&&(string)($claimRaceChild['decoded']['database']??'')===$claimDatabase,'booking claim race must use a second database connection');
    dzn_mas_assert((int)($claimRaceChild['decoded']['confirmation_version']??0)===3,'booking claim race must commit a confirmation version change');
    dzn_mas_assert((int)($boundaryClaimMap['mapped']??1)===0&&$allMappingRoles(array($claimStudentAccount))===array(),'booking change committed at the mapping boundary must produce no mapping');
    dzn_mas_assert($allMappingRoles(array($claimTeacherAccount,$claimStudentAccount))===array('teacher'),'booking boundary refusal must preserve existing teacher mapping only');
}finally{
    $legacyRestoreConnections();
    $clearLiaisonMappings();
}

// 5aq. Settlement acknowledgement boundary: after completion, a second connection replaces
// delivered outcome A before the settlement decision/command commits. The transaction-aware
// delivery verification must refuse and append no settlement decision or command.
$ackCaseId=(int)$legacyNegativeRecovery['case']->id;
$ackLessonId=(int)$legacyNegativeRecovery['occurrence']['lesson_id'];
$ackVersionId=(int)$legacyNegativeRecovery['occurrence']['version_id'];
dzn_mas_assert($lessonState($ackLessonId)==='authorised'&&$outcomeCount($ackLessonId)===0,'acknowledgement race fixture must begin authorised with no outcome');
$ackPendingPatch=$wpdb->update($p.'canonical_attendance_cases',array('state'=>'settlement_pending','updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>$ackCaseId));
dzn_mas_assert($ackPendingPatch!==false&&(string)$caseFor($ackLessonId,$ackVersionId)->state==='settlement_pending','acknowledgement race fixture case must be pending');
$delivery->record($ackLessonId,'authorised',array(
    'outcome_code'=>'delivered','reason_code'=>'synthetic_acknowledgement_race',
    'evidence_channel'=>'authenticated_platform','evidence_reference'=>'ack-race-a-'.$runSuffix,
    'evidence_at'=>gmdate('Y-m-d H:i:s'),
),dzn_mas_key('ack-race-a'));
$ackOutcomeA=$outcome($ackLessonId);
dzn_mas_assert($ackOutcomeA!==null&&(string)$ackOutcomeA->outcome_code==='delivered'&&(int)$ackOutcomeA->id>0&&$outcomeCount($ackLessonId)===1&&$lessonState($ackLessonId)==='authorised','acknowledgement race fixture must hold delivered outcome A on an authorised Lesson');
$ackOutcomeAId=(int)$ackOutcomeA->id;
$ackEnv=getenv();
$ackEnv=is_array($ackEnv)?$ackEnv:array();
$ackEnv['DZN_DELIVERY_RECOVERY_RACE']='worker';
$ackEnv['DZN_DELIVERY_RACE_MODE']='replace_delivered';
$ackEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
$ackEnv['DZN_DELIVERY_RACE_LESSON']=(string)$ackLessonId;
$ackEnv['DZN_DELIVERY_RACE_OUTCOME']=(string)$ackOutcomeAId;
$ackEnv['DZN_DELIVERY_RACE_USER']='1';
$ackEnv['DZN_DELIVERY_RACE_LABEL']=$runSuffix;
$ackEnv['PATH']=(string)getenv('PATH');
$ackEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
$ackParentConnection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
$ackDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
$ackChild=null;$ackHookFired=false;
$ackHook=function(int $caseId,int $outcomeId) use(&$ackChild,&$ackHookFired,$ackCaseId,$ackOutcomeAId,$ackEnv):void{
    if($caseId!==$ackCaseId||$outcomeId!==$ackOutcomeAId||$ackHookFired)return;
    $ackHookFired=true;
    $pipes=array();
    $process=proc_open(array(PHP_BINARY,__DIR__.'/meet-delivery-recovery-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,$ackEnv);
    if(!is_resource($process)){$ackChild=array('exit'=>-1,'decoded'=>null,'stderr'=>'helper_start_failed');return;}
    fclose($pipes[0]);
    $stdout=(string)stream_get_contents($pipes[1]);$stderr=(string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    $exit=proc_close($process);
    $ackChild=array('exit'=>$exit,'stdout'=>$stdout,'stderr'=>$stderr,'decoded'=>json_decode($stdout,true));
};
add_action('dzn_phase_2a2p_before_settlement_acknowledgement',$ackHook,10,2);
$ackResult=null;$ackError=null;
try{
    $ackResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($ackCaseId));
}catch(Throwable $error){
    $ackError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_settlement_acknowledgement',$ackHook,10);
}
dzn_mas_assert($ackHookFired===true&&$ackError===null,'settlement acknowledgement boundary must reach the race hook and fail closed: '.($ackError?$ackError->getMessage():'no-hook'));
dzn_mas_assert(is_array($ackChild)&&(int)$ackChild['exit']===0&&is_array($ackChild['decoded'])&&($ackChild['decoded']['ok']??false)===true,'acknowledgement race helper must succeed: '.wp_json_encode($ackChild));
dzn_mas_assert((int)($ackChild['decoded']['connection_id']??0)>0&&(int)$ackChild['decoded']['connection_id']!==$ackParentConnection&&(string)($ackChild['decoded']['database']??'')===$ackDatabase,'acknowledgement race must use a second database connection');
dzn_mas_assert(is_array($ackResult)&&!empty($ackResult['requires_review'])&&(string)($ackResult['state']??'')==='ready_for_review','acknowledgement race must return the case to review without settlement');
$ackOutcomeB=$outcome($ackLessonId);
dzn_mas_assert($ackOutcomeB!==null&&(string)$ackOutcomeB->outcome_code==='delivered'&&(int)$ackOutcomeB->id===(int)($ackChild['decoded']['outcome_id']??0)&&(int)$ackOutcomeB->id!==$ackOutcomeAId,'acknowledgement race must leave the child delivered successor effective');
dzn_mas_assert($outcomeCount($ackLessonId)===2&&$lessonState($ackLessonId)==='completed','acknowledgement race must preserve append-only outcomes and completion');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$ackCaseId))===0,'acknowledgement race must append no stale settlement decision');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$ackCaseId))===0,'acknowledgement race must append no stale settlement command');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND result_outcome_id IS NOT NULL",$ackCaseId))===0,'acknowledgement race must acknowledge no delivered outcome');

// 5ar. Valid legacy-backed scoped assessments remain readable when live corroboration changes
// (liaison revocation or corroboration read failure); stored-overlap tampering is still refused.
$readbackFaultTable='';$readbackDecisionId=0;$readbackRecordedOverlap=null;$readbackOriginalBasis=null;
try{
    $legacyReadback=$legacyMeetCase('legacy-readback-scoped',1300,array(
        array('role'=>'teacher','account'=>'acct-legacy-readback-t-'.$runSuffix,'map'=>true),
        array('role'=>'student','account'=>'acct-legacy-readback-s-'.$runSuffix,'map'=>true),
    ),$meetChain);
    $readLessonId=(int)$legacyReadback['occurrence']['lesson_id'];
    $readVersionId=(int)$legacyReadback['occurrence']['version_id'];
    $readCase=$caseFor($readLessonId,$readVersionId);
    $readLesson=(new CanonicalLessonAuthorityRepository())->lesson($readLessonId);
    dzn_mas_assert($readCase!==null&&$readLesson!==null&&(string)$readCase->state==='settlement_pending','legacy readback fixture must begin pending from a corroborated scoped assessment');
    $assessReflection=new ReflectionClass(CanonicalAttendanceIntakeService::class);
    $assessMethod=$assessReflection->getMethod('assessAndDecide');
    $assessMethod->setAccessible(true);
    $readbackAssessment=$assessMethod->invoke($intake,$readCase,$readLesson);
    dzn_mas_assert(!empty($readbackAssessment['eligible']),'legacy readback fixture must record a corroborated legacy scoped assessment');
    $readbackDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY decision_sequence DESC,id DESC LIMIT 1",(int)$readCase->id));
    dzn_mas_assert($readbackDecision!==null&&preg_match('/^scoped_automatically_eligible_l[a-f0-9]{16}$/D',(string)$readbackDecision->decision_basis)===1,'legacy readback fixture must persist a legacy corroboration mask marker in the assessment basis');
    $readbackDecisionId=(int)$readbackDecision->id;
    $readbackRecordedOverlap=(int)$readbackDecision->qualifying_overlap_seconds;
    $readbackOriginalBasis=(string)$readbackDecision->decision_basis;
    dzn_mas_assert($readbackRecordedOverlap===1400,'legacy readback fixture must record 1400 seconds overlap');
    $readbackCurrent=$read->forOccurrence($readLessonId,$readVersionId);
    dzn_mas_assert(($readbackCurrent['assessment']['recorded_overlap_seconds']??null)===$readbackRecordedOverlap&&($readbackCurrent['assessment']['qualifying_overlap_seconds']??null)===$readbackRecordedOverlap,'corroborated legacy readback must match its recorded assessment');
    dzn_mas_assert(($readbackCurrent['assessment']['legacy_meet_evidence']??false)===true&&($readbackCurrent['assessment']['legacy_corroboration_status']??'')==='current'&&($readbackCurrent['assessment']['legacy_corroboration_changed']??true)===false&&($readbackCurrent['assessment']['legacy_corroboration_decision_proven']??false)===true&&($readbackCurrent['assessment']['reassessment_matches_recorded']??false)===true,'corroborated legacy readback must report current proven corroboration');
    $readbackLiaisonId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND participant_role='liaison' AND provider_account_digest=%s AND state='verified' AND recorded_by>0 ORDER BY id DESC LIMIT 1",CanonicalAttendanceIdempotency::evidence((string)$legacyReadback['organizer_account'])));
    dzn_mas_assert($readbackLiaisonId>0,'legacy readback liaison mapping must exist');
    $identity->revokeLiaison($readbackLiaisonId,'google_meet','legacy-readback-revoked-'.$runSuffix,dzn_mas_key('legacy-readback-revoke'));
    $readbackRevoked=$read->forOccurrence($readLessonId,$readVersionId);
    dzn_mas_assert(($readbackRevoked['assessment']['recorded_overlap_seconds']??null)===$readbackRecordedOverlap&&($readbackRevoked['assessment']['qualifying_overlap_seconds']??null)===0,'revoked liaison must keep the saved legacy assessment readable while current assessment is zero');
    dzn_mas_assert(($readbackRevoked['assessment']['legacy_corroboration_status']??'')==='unavailable'&&($readbackRevoked['assessment']['legacy_corroboration_changed']??false)===true&&($readbackRevoked['assessment']['legacy_corroboration_decision_proven']??false)===true&&($readbackRevoked['assessment']['reassessment_matches_recorded']??true)===false,'revoked liaison must report lost legacy corroboration explicitly instead of integrity corruption');
    dzn_mas_assert(in_array('provider_organizer_exclusion_unverified',(array)($readbackRevoked['assessment']['reassessment_anomalies']??array()),true)&&($readbackRevoked['assessment']['automatic_success_eligible']??true)===false,'revoked liaison must report legacy organizer exclusion unverified');
    // Tampering the stored overlap to the exact live value (0 after revocation) must still be
    // refused because the marked decision is validated independently against decision-time inputs.
    foreach(array(0,$readbackRecordedOverlap+5000) as$tamperedOverlap){
        $tamperUpdate=$wpdb->update($p.'canonical_attendance_decisions',array('qualifying_overlap_seconds'=>$tamperedOverlap),array('id'=>$readbackDecisionId));
        dzn_mas_assert($tamperUpdate===1,'legacy readback tamper fixture must modify stored overlap');
        $tamperRejected=null;
        try{$read->forOccurrence($readLessonId,$readVersionId);}catch(Throwable $error){$tamperRejected=$error;}
        $wpdb->update($p.'canonical_attendance_decisions',array('qualifying_overlap_seconds'=>$readbackRecordedOverlap),array('id'=>$readbackDecisionId));
        dzn_mas_assert($tamperRejected instanceof InvalidArgumentException&&$tamperRejected->getMessage()==='canonical_attendance_integrity_conflict','stored-overlap tampering during changed corroboration must remain an integrity conflict: '.$tamperedOverlap);
    }
    $invalidMaskBasis='scoped_automatically_eligible_l0000000000000002';
    $invalidMaskUpdate=$wpdb->update($p.'canonical_attendance_decisions',array('decision_basis'=>$invalidMaskBasis),array('id'=>$readbackDecisionId));
    dzn_mas_assert($invalidMaskUpdate===1,'legacy readback invalid-marker fixture must write an out-of-range marker bit');
    $invalidMarkerRejected=null;
    try{$read->forOccurrence($readLessonId,$readVersionId);}catch(Throwable $error){$invalidMarkerRejected=$error;}
    $wpdb->update($p.'canonical_attendance_decisions',array('decision_basis'=>$readbackOriginalBasis),array('id'=>$readbackDecisionId));
    dzn_mas_assert($invalidMarkerRejected instanceof InvalidArgumentException&&$invalidMarkerRejected->getMessage()==='canonical_attendance_integrity_conflict','a legacy corroboration marker with bits beyond the known scope count must fail closed');
    // A malformed/truncated marker must be rejected as corrupt metadata even when the stored
    // overlap equals the current live overlap and would otherwise pass unmarked compatibility.
    $malformedBasis='scoped_automatically_eligible_l000000000000000';
    $malformedUpdate=$wpdb->update($p.'canonical_attendance_decisions',array('decision_basis'=>$malformedBasis,'qualifying_overlap_seconds'=>0),array('id'=>$readbackDecisionId));
    dzn_mas_assert($malformedUpdate===1,'legacy readback malformed-marker fixture must write a truncated marker with live-equal overlap');
    $malformedRejected=null;
    try{$read->forOccurrence($readLessonId,$readVersionId);}catch(Throwable $error){$malformedRejected=$error;}
    $wpdb->update($p.'canonical_attendance_decisions',array('decision_basis'=>$readbackOriginalBasis,'qualifying_overlap_seconds'=>$readbackRecordedOverlap),array('id'=>$readbackDecisionId));
    dzn_mas_assert($malformedRejected instanceof InvalidArgumentException&&$malformedRejected->getMessage()==='canonical_attendance_integrity_conflict','a malformed or truncated marked decision basis must fail closed even when stored overlap equals the live value');
    $unmarkedBasisUpdate=$wpdb->update($p.'canonical_attendance_decisions',array('decision_basis'=>'scoped_automatically_eligible'),array('id'=>$readbackDecisionId));
    dzn_mas_assert($unmarkedBasisUpdate===1,'legacy readback unmarked-decision fixture must strip the corroboration marker');
    $readbackFaultTable=$p.'meet_workspace_connections_fault_'.substr($runSuffix,0,6);
    $readbackRenamed=$wpdb->query("RENAME TABLE {$p}meet_workspace_connections TO {$readbackFaultTable}");
    dzn_mas_assert($readbackRenamed!==false,'legacy readback corroboration read-failure fixture must rename connections table');
    try{
        $readbackFault=$read->forOccurrence($readLessonId,$readVersionId);
    }finally{
        $wpdb->query("RENAME TABLE {$readbackFaultTable} TO {$p}meet_workspace_connections");
        $readbackFaultTable='';
    }
    dzn_mas_assert(($readbackFault['assessment']['recorded_overlap_seconds']??null)===$readbackRecordedOverlap&&($readbackFault['assessment']['qualifying_overlap_seconds']??null)===0&&($readbackFault['assessment']['legacy_corroboration_status']??'')==='unavailable'&&($readbackFault['assessment']['legacy_corroboration_decision_proven']??true)===false&&($readbackFault['assessment']['reassessment_matches_recorded']??true)===false,'corroboration read failure must keep an unmarked historical legacy assessment readable as read-only unproven evidence and report unavailable corroboration');
    $wpdb->update($p.'canonical_attendance_decisions',array('decision_basis'=>$readbackOriginalBasis),array('id'=>$readbackDecisionId));
}finally{
    if($readbackFaultTable!=='')$wpdb->query("RENAME TABLE {$readbackFaultTable} TO {$p}meet_workspace_connections");
    if($readbackDecisionId>0&&$readbackRecordedOverlap!==null)$wpdb->update($p.'canonical_attendance_decisions',array('qualifying_overlap_seconds'=>$readbackRecordedOverlap,'decision_basis'=>$readbackOriginalBasis),array('id'=>$readbackDecisionId));
    $legacyRestoreConnections();
    $clearLiaisonMappings();
}

// 5as. Concurrent provider intake and settlement acknowledgement share one lock order
// (identity root -> Lesson/schedule -> attendance case) and converge without a deadlock or
// duplicate decision/command while retaining successor refusal (5aq).
$intakeRaceDir='';
try{
    $intakeRaceOccurrence=$occurrence($meetChain,'settlement-intake-acknowledgement-race',900);
    $intakeRaceTeacher='acct-settlement-intake-t-'.$runSuffix;
    $intakeRaceStudent='acct-settlement-intake-s-'.$runSuffix;
    $directMapAccount('google_meet','teacher',(int)$intakeRaceOccurrence['teacher_id'],$intakeRaceTeacher,'settlement-intake-t');
    $directMapAccount('google_meet','student',(int)$intakeRaceOccurrence['student_id'],$intakeRaceStudent,'settlement-intake-s');
    $intakeRaceScope='google-meet-conference:settlement-intake-'.$runSuffix;
    $directProviderIngest($intakeRaceOccurrence,$directProviderInput($intakeRaceOccurrence,'google_meet','teacher',$intakeRaceTeacher,$intakeRaceScope,'settlement-intake-t',$directObserved),dzn_mas_key('settlement-intake-t'));
    $intakeRaceStudentKey=dzn_mas_key('settlement-intake-s');
    $intakeRaceStudentInput=$directProviderInput($intakeRaceOccurrence,'google_meet','student',$intakeRaceStudent,$intakeRaceScope,'settlement-intake-s',$directObserved);
    $intakeRaceStudentResult=$directProviderIngest($intakeRaceOccurrence,$intakeRaceStudentInput,$intakeRaceStudentKey);
    dzn_mas_assert(!empty($intakeRaceStudentResult['settlement_pending']),'intake/acknowledgement race fixture must begin settlement_pending');
    $intakeRaceCase=$caseFor((int)$intakeRaceOccurrence['lesson_id'],(int)$intakeRaceOccurrence['version_id']);
    dzn_mas_assert($intakeRaceCase!==null&&(string)$intakeRaceCase->state==='settlement_pending','intake/acknowledgement race fixture requires a pending case');
    $intakeRaceCaseId=(int)$intakeRaceCase->id;
    $intakeRaceEvidenceBefore=$evidenceCount($intakeRaceCaseId);
    $intakeRaceDir=sys_get_temp_dir().'/dzn-settlement-intake-race-'.substr($runSuffix,0,8).'-'.getmypid();
    @mkdir($intakeRaceDir,0700,true);
    $intakeRaceInputFile=$intakeRaceDir.'/input.json';
    file_put_contents($intakeRaceInputFile,(string)wp_json_encode($intakeRaceStudentInput));
    $intakeRaceBarrier=$intakeRaceDir.'/locked';
    $intakeRaceRelease=$intakeRaceDir.'/release';
    $intakeRaceEnv=getenv();
    $intakeRaceEnv=is_array($intakeRaceEnv)?$intakeRaceEnv:array();
    $intakeRaceEnv['DZN_SETTLEMENT_INTAKE_RACE']='worker';
    $intakeRaceEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
    $intakeRaceEnv['DZN_SETTLEMENT_INTAKE_LESSON']=(string)$intakeRaceOccurrence['lesson_id'];
    $intakeRaceEnv['DZN_SETTLEMENT_INTAKE_VERSION']=(string)$intakeRaceOccurrence['version_id'];
    $intakeRaceEnv['DZN_SETTLEMENT_INTAKE_INPUT']=$intakeRaceInputFile;
    $intakeRaceEnv['DZN_SETTLEMENT_INTAKE_KEY']=$intakeRaceStudentKey;
    $intakeRaceEnv['DZN_SETTLEMENT_INTAKE_BARRIER']=$intakeRaceBarrier;
    $intakeRaceEnv['DZN_SETTLEMENT_INTAKE_RELEASE']=$intakeRaceRelease;
    $intakeRaceEnv['PATH']=(string)getenv('PATH');
    $intakeRaceEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
    $intakeRaceParentConnection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
    $intakeRaceDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
    $intakeRaceChild=null;$intakeRaceChildPipes=array();
    $intakeRaceReleaser=null;$intakeRaceReleaserPipes=array();
    $intakeRaceHookFired=false;
    $intakeRaceHook=function(int $caseId,int $outcomeId) use(&$intakeRaceChild,&$intakeRaceChildPipes,&$intakeRaceReleaser,&$intakeRaceReleaserPipes,&$intakeRaceHookFired,$intakeRaceCaseId,$intakeRaceBarrier,$intakeRaceRelease,$intakeRaceEnv):void{
        if($caseId!==$intakeRaceCaseId||$intakeRaceHookFired)return;
        $intakeRaceHookFired=true;
        $intakeRaceChild=proc_open(array(PHP_BINARY,__DIR__.'/meet-settlement-intake-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$intakeRaceChildPipes,null,$intakeRaceEnv);
        if(is_resource($intakeRaceChild))fclose($intakeRaceChildPipes[0]);
        $deadline=microtime(true)+15.0;
        while(is_resource($intakeRaceChild)&&!is_file($intakeRaceBarrier)&&microtime(true)<$deadline)usleep(25000);
        $intakeRaceReleaser=proc_open(array(PHP_BINARY,'-r','usleep(1200000); file_put_contents($argv[1], "go");',$intakeRaceRelease),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$intakeRaceReleaserPipes,null,$intakeRaceEnv);
        if(is_resource($intakeRaceReleaser))fclose($intakeRaceReleaserPipes[0]);
    };
    add_action('dzn_phase_2a2p_before_settlement_acknowledgement',$intakeRaceHook,10,2);
    $intakeRaceResult=null;$intakeRaceError=null;
    try{
        $intakeRaceResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($intakeRaceCaseId));
    }catch(Throwable $error){
        $intakeRaceError=$error;
    }finally{
        remove_action('dzn_phase_2a2p_before_settlement_acknowledgement',$intakeRaceHook,10);
    }
    if(is_resource($intakeRaceReleaser)){foreach($intakeRaceReleaserPipes as$pipe)if(is_resource($pipe))fclose($pipe);proc_close($intakeRaceReleaser);}
    $intakeRaceOut='';$intakeRaceErr='';
    if(is_array($intakeRaceChildPipes)){
        if(isset($intakeRaceChildPipes[1])&&is_resource($intakeRaceChildPipes[1]))$intakeRaceOut=(string)stream_get_contents($intakeRaceChildPipes[1]);
        if(isset($intakeRaceChildPipes[2])&&is_resource($intakeRaceChildPipes[2]))$intakeRaceErr=(string)stream_get_contents($intakeRaceChildPipes[2]);
        foreach($intakeRaceChildPipes as$pipe)if(is_resource($pipe))fclose($pipe);
    }
    $intakeRaceChildExit=is_resource($intakeRaceChild)?proc_close($intakeRaceChild):-1;
    $intakeRaceDecoded=json_decode($intakeRaceOut,true);
    dzn_mas_assert($intakeRaceHookFired===true&&is_file($intakeRaceBarrier),'settlement acknowledgement boundary must reach the intake lock-order race hook');
    dzn_mas_assert($intakeRaceError===null,'concurrent provider intake and acknowledgement must not deadlock: '.($intakeRaceError?$intakeRaceError->getMessage():'no-error'));
    dzn_mas_assert(is_array($intakeRaceDecoded)&&$intakeRaceChildExit===0&&($intakeRaceDecoded['ok']??false)===true&&($intakeRaceDecoded['occurrence_locked']??false)===true&&($intakeRaceDecoded['idempotent']??false)===true,'provider intake helper must hold occurrence locks and complete its exact replay: '.wp_json_encode(array('exit'=>$intakeRaceChildExit,'stdout'=>$intakeRaceOut,'stderr'=>$intakeRaceErr)));
    dzn_mas_assert((int)($intakeRaceDecoded['connection_id']??0)>0&&(int)$intakeRaceDecoded['connection_id']!==$intakeRaceParentConnection&&(string)($intakeRaceDecoded['database']??'')===$intakeRaceDatabase,'concurrent provider intake must run on a second database connection');
    dzn_mas_assert(is_array($intakeRaceResult)&&(string)($intakeRaceResult['state']??'')==='settled','settlement acknowledgement must converge after concurrent provider intake');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$intakeRaceCaseId))===1,'concurrent intake and acknowledgement must append exactly one settlement decision');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$intakeRaceCaseId))===1,'concurrent intake and acknowledgement must append exactly one settlement command');
    dzn_mas_assert($evidenceCount($intakeRaceCaseId)===$intakeRaceEvidenceBefore,'concurrent intake replay must not duplicate evidence');
    dzn_mas_assert($outcomeCount((int)$intakeRaceOccurrence['lesson_id'])===1&&$lessonState((int)$intakeRaceOccurrence['lesson_id'])==='completed','concurrent intake and acknowledgement must preserve one delivered outcome and completion');
}finally{
    if($intakeRaceDir!==''&&is_dir($intakeRaceDir)){
        foreach((array)glob($intakeRaceDir.'/*') as$file)if(is_file($file))@unlink($file);
        @rmdir($intakeRaceDir);
    }
}

// 5at. A booking join claim is stamped with the exact classroom/confirmation version that
// authorised the join target; a confirmation-version change between join authorization and claim
// persistence skips the stale claim, while a fresh authorization at the new version records its
// own versioned claim.
try{
    $clearLiaisonMappings();
    $joinSource=(array)($fixture['sources'][0]??array());
    $joinStudentId=(int)($joinSource['student_id']??0);
    $joinCourseId=(int)($joinSource['course_id']??0);
    $joinTeacherId=(int)($fixture['teachers'][0]??0);
    $joinInstrumentId=(int)$wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d",$joinCourseId));
    $joinTeacherUser=(int)$wpdb->get_var($wpdb->prepare("SELECT wordpress_user_id FROM {$p}teacher_principal_links WHERE teacher_id=%d AND status='active' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",$joinTeacherId));
    dzn_mas_assert($joinStudentId>0&&$joinTeacherId>0&&$joinInstrumentId>0&&$joinTeacherUser>0,'booking join authorization fixture identity and Teacher principal required');
    $joinNowTs=time();$joinStartTs=$joinNowTs-300;$joinEndTs=$joinNowTs+1500;
    $joinNow=gmdate('Y-m-d H:i:s',$joinNowTs);$joinStart=gmdate('Y-m-d H:i:s',$joinStartTs);$joinEnd=gmdate('Y-m-d H:i:s',$joinEndTs);
    $joinRequestInsert=$wpdb->insert($p.'booking_requests',array(
        'uid'=>Identifier::uid(),'reference_code'=>null,'student_id'=>$joinStudentId,'requested_instrument_id'=>$joinInstrumentId,
        'selected_intro_course_id'=>$joinCourseId,'lifecycle_status'=>'closed','resolution_state'=>'teacher_confirmed',
        'retention_due_at'=>gmdate('Y-m-d H:i:s',time()+86400),'version'=>1,'created_at'=>$joinNow,'updated_at'=>$joinNow,'created_by'=>1,'updated_by'=>1,
    ));
    dzn_mas_assert($joinRequestInsert===1,'booking join authorization request fixture must insert');
    $joinRequestId=(int)$wpdb->insert_id;
    $joinRequestedTimeId=(int)$wpdb->get_var("SELECT COALESCE(MAX(requested_time_id),0)+1 FROM {$p}booking_request_teacher_deliveries");
    $joinDeliveryInsert=$wpdb->insert($p.'booking_request_teacher_deliveries',array(
        'uid'=>Identifier::uid(),'booking_request_id'=>$joinRequestId,'requested_time_id'=>$joinRequestedTimeId,
        'teacher_id'=>$joinTeacherId,'state'=>'confirmed','match_strength'=>'manual',
        'created_at'=>$joinNow,'updated_at'=>$joinNow,'responded_at'=>$joinNow,
    ));
    dzn_mas_assert($joinDeliveryInsert===1,'booking join authorization delivery fixture must insert');
    $joinDeliveryId=(int)$wpdb->insert_id;
    $joinConfirmationUid=Identifier::uid();
    $joinConfirmationInsert=$wpdb->insert($p.'booking_request_confirmations',array(
        'uid'=>$joinConfirmationUid,'delivery_id'=>$joinDeliveryId,'booking_request_id'=>$joinRequestId,
        'requested_time_id'=>$joinRequestedTimeId,'teacher_id'=>$joinTeacherId,'connection_id'=>0,
        'state'=>'confirmed','version'=>2,'starts_at_utc'=>$joinStart,'ends_at_utc'=>$joinEnd,
        'schedule_timezone'=>'UTC','local_wall_date'=>gmdate('Y-m-d',$joinStartTs),'local_wall_time'=>gmdate('H:i:s',$joinStartTs),
        'provider_code'=>'google_calendar','provider_event_digest'=>hash('sha256','join-authorization-'.$runSuffix),'failure_reason_code'=>null,
        'attempt_count'=>0,'next_attempt_at'=>null,'confirmed_at'=>$joinNow,
        'created_at'=>$joinNow,'created_by'=>1,'updated_at'=>$joinNow,'updated_by'=>1,
    ));
    dzn_mas_assert($joinConfirmationInsert===1,'booking join authorization confirmation fixture must insert');
    $joinConfirmationId=(int)$wpdb->insert_id;
    $joinSpaceName='spaces/join-authorization-'.$runSuffix;
    $joinClassroom=$workspace->insertClassroom(array(
        'uid'=>Identifier::uid(),'lesson_id'=>null,'schedule_version_id'=>null,'booking_confirmation_id'=>$joinConfirmationId,
        'space_name'=>$joinSpaceName,'classroom_kind'=>'booking_confirmation','teacher_id'=>$joinTeacherId,'student_id'=>$joinStudentId,
        'teacher_email_digest'=>hash('sha256','join-auth-teacher-'.$runSuffix),'student_email_digest'=>hash('sha256','join-auth-student-'.$runSuffix),
        'organizer_email'=>GoogleWorkspaceClassroomRule::organizerEmail(),'calendar_id'=>'primary',
        'classroom_state'=>'ready','active_slot'=>1,'recording_state'=>'disabled','cohost_state'=>'verified',
        'starts_at_utc'=>$joinStart,'ends_at_utc'=>$joinEnd,'schedule_timezone'=>'UTC','version'=>1,
        'created_at'=>$joinNow,'created_by'=>1,'updated_at'=>$joinNow,'updated_by'=>1,
    ));
    dzn_mas_assert($joinClassroom>0,'booking join authorization classroom fixture must insert');
    $bindSpaceReference((int)$joinClassroom,$joinSpaceName,null,array('join_uri_reference'=>'https://meet.google.com/abc-defg-hij'));
    $legacySetConnections($joinStart);
    $mapLiaison('users/join-authorization-organizer-'.$runSuffix,'join-authorization-organizer',$currentOrganizerBinding());
    wp_set_current_user($joinTeacherUser);
    $joinService=new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetClassroomJoinService();
    $joinReference1=$workspace->reference((int)$joinClassroom);
    dzn_mas_assert($joinReference1!==null&&(int)$joinReference1->id>0,'booking join fixture must have one active sealed reference');
    $authorisedJoin=$joinService->authorisedBookingJoin($joinConfirmationUid,'teacher');
    dzn_mas_assert(is_array($authorisedJoin)&&(string)($authorisedJoin['target']??'')==='https://meet.google.com/abc-defg-hij'
        &&(int)($authorisedJoin['classroom_id']??0)===(int)$joinClassroom
        &&(int)($authorisedJoin['confirmation_id']??0)===$joinConfirmationId
        &&(int)($authorisedJoin['confirmation_version']??0)===2
        &&(int)($authorisedJoin['reference_id']??0)===(int)$joinReference1->id,'booking join authorization must carry the exact classroom, confirmation version and sealed reference projection');
    $joinVersionBump=$wpdb->update($p.'booking_request_confirmations',array('version'=>3,'updated_at'=>$joinNow),array('id'=>$joinConfirmationId));
    dzn_mas_assert($joinVersionBump===1,'booking join fixture must advance confirmation to version 3 before claim persistence');
    $joinClaims=new MeetAttendanceClaimService($workspace);
    $joinClaimEventsBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_classroom_events WHERE classroom_id=%d AND operation='attendance_claim'",(int)$joinClassroom));
    $staleClaimRecorded=$joinClaims->recordAuthorizedBooking((int)$authorisedJoin['classroom_id'],(int)$authorisedJoin['confirmation_id'],(int)$authorisedJoin['confirmation_version'],(int)$authorisedJoin['reference_id'],'teacher',$joinTeacherUser);
    $joinClaimEventsAfter=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_classroom_events WHERE classroom_id=%d AND operation='attendance_claim'",(int)$joinClassroom));
    dzn_mas_assert($staleClaimRecorded===false&&$joinClaimEventsAfter===$joinClaimEventsBefore,'a booking change between join authorization and claim persistence must skip the stale claim');
    $joinBindingV3='confirmation_version=3;reference_id='.(int)$joinReference1->id;
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_classroom_events WHERE classroom_id=%d AND operation='attendance_claim' AND provider_detail=%s",(int)$joinClassroom,$joinBindingV3))===0,'a stale authorized join must never produce a claim usable for the new confirmation occurrence');
    // A current confirmation paired with a stale classroom occurrence projection must not authorize.
    $joinStaleStart=gmdate('Y-m-d H:i:s',$joinStartTs-7200);$joinStaleEnd=gmdate('Y-m-d H:i:s',$joinEndTs-7200);
    $wpdb->update($p.'meet_classrooms',array('starts_at_utc'=>$joinStaleStart,'ends_at_utc'=>$joinStaleEnd,'updated_at'=>$joinNow),array('id'=>(int)$joinClassroom));
    $staleProjectionJoin=$joinService->authorisedBookingJoin($joinConfirmationUid,'teacher');
    $wpdb->update($p.'meet_classrooms',array('starts_at_utc'=>$joinStart,'ends_at_utc'=>$joinEnd,'updated_at'=>$joinNow),array('id'=>(int)$joinClassroom));
    dzn_mas_assert($staleProjectionJoin===null,'a current confirmation paired with a stale classroom occurrence projection must not authorize a booking join');
    $authorisedCurrent=$joinService->authorisedBookingJoin($joinConfirmationUid,'teacher');
    dzn_mas_assert(is_array($authorisedCurrent)&&(int)($authorisedCurrent['confirmation_version']??0)===3&&(int)($authorisedCurrent['reference_id']??0)===(int)$joinReference1->id,'re-authorizing the changed booking must carry the new confirmation version and current reference');
    $currentClaimRecorded=$joinClaims->recordAuthorizedBooking((int)$authorisedCurrent['classroom_id'],(int)$authorisedCurrent['confirmation_id'],(int)$authorisedCurrent['confirmation_version'],(int)$authorisedCurrent['reference_id'],'teacher',$joinTeacherUser,$joinNowTs);
    $currentClaimEvent=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}meet_classroom_events WHERE classroom_id=%d AND operation='attendance_claim' ORDER BY id DESC LIMIT 1",(int)$joinClassroom));
    dzn_mas_assert($currentClaimRecorded===true&&$currentClaimEvent!==null&&(string)$currentClaimEvent->provider_detail===$joinBindingV3&&(string)$currentClaimEvent->result_state==='teacher','a fresh booking join authorization must record a claim bound to its exact confirmation version and sealed reference');
    $joinClaimEventsAfterCurrent=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_classroom_events WHERE classroom_id=%d AND operation='attendance_claim'",(int)$joinClassroom));
    // Reference replacement during join resolution: the old classroom snapshot no longer matches
    // the newly active sealed space, so join resolution must fail closed (never return the new
    // reference URI after checking only the old space).
    $joinReplacementSpace='spaces/join-authorization-replacement-'.$runSuffix;
    $joinReplacementUri='https://meet.google.com/xyz-abcd-efg';
    $joinRefReplacementFired=false;
    $joinRefReplacementHook=function(int $classroomId,int $confirmationId,int $version) use(&$joinRefReplacementFired,$joinClassroom,$joinConfirmationId,$joinReference1,$workspace,$bindSpaceReference,$wpdb,$p,$joinReplacementSpace,$joinReplacementUri):void{
        if($classroomId!==(int)$joinClassroom||$confirmationId!==$joinConfirmationId||$version!==3||$joinRefReplacementFired)return;
        $joinRefReplacementFired=true;
        $workspace->retireReference((int)$joinReference1->id,1,gmdate('Y-m-d H:i:s'));
        $wpdb->update($p.'meet_classrooms',array('space_name'=>$joinReplacementSpace,'updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>(int)$joinClassroom));
        $bindSpaceReference((int)$joinClassroom,$joinReplacementSpace,null,array('join_uri_reference'=>$joinReplacementUri));
    };
    add_action('dzn_meet_booking_join_before_reference_open',$joinRefReplacementHook,10,3);
    $replacementJoin=null;$replacementJoinError=null;
    try{
        $replacementJoin=$joinService->authorisedBookingJoin($joinConfirmationUid,'teacher');
    }catch(Throwable $error){
        $replacementJoinError=$error;
    }finally{
        remove_action('dzn_meet_booking_join_before_reference_open',$joinRefReplacementHook,10);
    }
    dzn_mas_assert($joinRefReplacementFired===true&&$replacementJoinError===null&&$replacementJoin===null,'a sealed reference replacement changing the projected space during join resolution must fail closed instead of returning a mismatched URI');
    $joinReference2=$workspace->reference((int)$joinClassroom);
    dzn_mas_assert($joinReference2!==null&&(int)$joinReference2->id!==(int)$joinReference1->id,'reference replacement fixture must install a new active sealed reference');
    $oldProjectionClaim=$joinClaims->recordAuthorizedBooking((int)$authorisedCurrent['classroom_id'],(int)$authorisedCurrent['confirmation_id'],3,(int)$joinReference1->id,'teacher',$joinTeacherUser,$joinNowTs+1);
    $joinClaimEventsAfterReplacement=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}meet_classroom_events WHERE classroom_id=%d AND operation='attendance_claim'",(int)$joinClassroom));
    dzn_mas_assert($oldProjectionClaim===false&&$joinClaimEventsAfterReplacement===$joinClaimEventsAfterCurrent,'a reference replacement between join authorization and claim persistence must skip a claim carrying the old projection identity');
    // An already-saved claim for reference A must never correlate with an eligible-looking
    // session in replacement reference B's space, even when confirmation version is unchanged.
    $joinBRecordId=$workspace->insertConferenceRecord(array(
        'uid'=>Identifier::uid(),'classroom_id'=>(int)$joinClassroom,
        'conference_record_name'=>'conferenceRecords/join-authorization-b-'.$runSuffix,
        'space_name'=>$joinReplacementSpace,'start_time'=>$joinStart,'end_time'=>$joinEnd,
        'recording_expected'=>0,'confirmation_version'=>3,'discovered_at'=>gmdate('Y-m-d H:i:s'),'created_at'=>gmdate('Y-m-d H:i:s'),
    ));
    dzn_mas_assert($joinBRecordId>0,'replacement reference B conference record fixture must insert');
    $joinBAccount='users/join-authorization-b-teacher-'.$runSuffix;
    $joinBSessionInsert=$wpdb->insert($p.'meet_participant_sessions',array(
        'uid'=>Identifier::uid(),'classroom_id'=>(int)$joinClassroom,'conference_record_id'=>$joinBRecordId,
        'participant_name'=>'participants/join-authorization-b-'.$runSuffix,'participant_type'=>'signedin',
        'participant_account_digest'=>CanonicalAttendanceIdempotency::evidence($joinBAccount),
        'participant_session_name'=>'sessions/join-authorization-b-'.$runSuffix,
        'join_at_utc'=>gmdate('Y-m-d H:i:s',$joinNowTs),'leave_at_utc'=>gmdate('Y-m-d H:i:s',$joinNowTs+1400),
        'observed_at'=>gmdate('Y-m-d H:i:s'),'mapped_role'=>null,'mapped_participant_id'=>null,
        'mapping_state'=>'unverified','created_at'=>gmdate('Y-m-d H:i:s'),
    ));
    dzn_mas_assert($joinBSessionInsert===1,'replacement reference B participant session fixture must insert');
    $staleReferenceAutoMap=$joinClaims->autoMap($workspace->classroom((int)$joinClassroom));
    dzn_mas_assert((int)($staleReferenceAutoMap['mapped']??1)===0&&$allMappingRoles(array($joinBAccount))===array(),'a claim already saved for reference A must not create a mapping from a replacement reference B session even at the same confirmation version');
    $authorisedReplacement=$joinService->authorisedBookingJoin($joinConfirmationUid,'teacher');
    dzn_mas_assert(is_array($authorisedReplacement)&&(string)($authorisedReplacement['target']??'')===$joinReplacementUri&&(int)($authorisedReplacement['reference_id']??0)===(int)$joinReference2->id,'fresh authorization after reference replacement must return the same newly verified reference URI and projection identity');
    $replacementClaimRecorded=$joinClaims->recordAuthorizedBooking((int)$authorisedReplacement['classroom_id'],(int)$authorisedReplacement['confirmation_id'],(int)$authorisedReplacement['confirmation_version'],(int)$authorisedReplacement['reference_id'],'teacher',$joinTeacherUser,$joinNowTs+2);
    dzn_mas_assert($replacementClaimRecorded===true,'a fresh authorization after reference replacement must record a claim bound to the new projection identity');
    $freshReferenceAutoMap=$joinClaims->autoMap($workspace->classroom((int)$joinClassroom));
    dzn_mas_assert((int)($freshReferenceAutoMap['mapped']??0)===1&&$allMappingRoles(array($joinBAccount))===array('teacher'),'a fresh claim authorized for replacement reference B must map the reference B session as the positive control');
}finally{
    wp_set_current_user(1);
    $legacyRestoreConnections();
    $clearLiaisonMappings();
}

// 5au. Settlement acknowledgement racing administrator reassessment shares the Phase-P
// root -> Lesson/schedule/assignment -> case lock order and refuses a stale automatic attempt
// after its assessment authority was superseded, without deadlock or duplicate settlement evidence.
$reviewRaceDir='';
try{
    $reviewRaceOccurrence=$occurrence($meetChain,'settlement-review-reassess-race',800);
    $reviewRaceTeacher='acct-settlement-review-t-'.$runSuffix;
    $reviewRaceStudent='acct-settlement-review-s-'.$runSuffix;
    $directMapAccount('google_meet','teacher',(int)$reviewRaceOccurrence['teacher_id'],$reviewRaceTeacher,'settlement-review-t');
    $directMapAccount('google_meet','student',(int)$reviewRaceOccurrence['student_id'],$reviewRaceStudent,'settlement-review-s');
    $reviewRaceScope='google-meet-conference:settlement-review-'.$runSuffix;
    $directProviderIngest($reviewRaceOccurrence,$directProviderInput($reviewRaceOccurrence,'google_meet','teacher',$reviewRaceTeacher,$reviewRaceScope,'settlement-review-t',$directObserved),dzn_mas_key('settlement-review-t'));
    $reviewRaceStudentResult=$directProviderIngest($reviewRaceOccurrence,$directProviderInput($reviewRaceOccurrence,'google_meet','student',$reviewRaceStudent,$reviewRaceScope,'settlement-review-s',$directObserved),dzn_mas_key('settlement-review-s'));
    dzn_mas_assert(!empty($reviewRaceStudentResult['settlement_pending']),'reassessment race fixture must begin settlement_pending');
    $reviewRaceCase=$caseFor((int)$reviewRaceOccurrence['lesson_id'],(int)$reviewRaceOccurrence['version_id']);
    dzn_mas_assert($reviewRaceCase!==null&&(string)$reviewRaceCase->state==='settlement_pending','reassessment race fixture requires a pending case');
    $reviewRaceCaseId=(int)$reviewRaceCase->id;
    $reviewRaceExpected=(int)$reviewRaceCase->case_version;
    $reviewRaceEvidenceBefore=$evidenceCount($reviewRaceCaseId);
    $reviewRaceUser=wp_insert_user(array('user_login'=>'dzn-att-review-'.$runSuffix,'user_pass'=>wp_generate_password(32,true,true),'user_email'=>'att-review-'.$runSuffix.'@phase-2a2j.invalid','role'=>'subscriber'));
    dzn_mas_assert(!is_wp_error($reviewRaceUser)&&(int)$reviewRaceUser>0,'reassessment race review-only user fixture must insert');
    $reviewRaceUserObj=new WP_User((int)$reviewRaceUser);
    $reviewRaceUserObj->add_cap('dzn_manage_canonical_attendance_review');
    $reviewRaceKey=dzn_mas_key('settlement-review-reassess');
    $reviewRaceDir=sys_get_temp_dir().'/dzn-settlement-review-race-'.substr($runSuffix,0,8).'-'.getmypid();
    @mkdir($reviewRaceDir,0700,true);
    $reviewRaceBarrier=$reviewRaceDir.'/locked';$reviewRaceRelease=$reviewRaceDir.'/release';
    $reviewRaceEnv=getenv();$reviewRaceEnv=is_array($reviewRaceEnv)?$reviewRaceEnv:array();
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_RACE']='worker';
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_MODE']='reassess';
    $reviewRaceEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_CASE']=(string)$reviewRaceCaseId;
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_LESSON']=(string)$reviewRaceOccurrence['lesson_id'];
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_VERSION']=(string)$reviewRaceOccurrence['version_id'];
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_EXPECTED']=(string)$reviewRaceExpected;
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_KEY']=$reviewRaceKey;
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_USER']=(string)$reviewRaceUser;
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_BARRIER']=$reviewRaceBarrier;
    $reviewRaceEnv['DZN_SETTLEMENT_REVIEW_RELEASE']=$reviewRaceRelease;
    $reviewRaceEnv['PATH']=(string)getenv('PATH');
    $reviewRaceEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
    $reviewRaceParentConnection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
    $reviewRaceDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
    $reviewRaceChild=null;$reviewRaceChildPipes=array();$reviewRaceReleaser=null;$reviewRaceReleaserPipes=array();
    $reviewRaceHookFired=false;
    $reviewRaceHook=function(int $caseId,int $outcomeId) use(&$reviewRaceChild,&$reviewRaceChildPipes,&$reviewRaceReleaser,&$reviewRaceReleaserPipes,&$reviewRaceHookFired,$reviewRaceCaseId,$reviewRaceBarrier,$reviewRaceRelease,$reviewRaceEnv):void{
        if($caseId!==$reviewRaceCaseId||$reviewRaceHookFired)return;
        $reviewRaceHookFired=true;
        $reviewRaceChild=proc_open(array(PHP_BINARY,__DIR__.'/meet-settlement-review-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$reviewRaceChildPipes,null,$reviewRaceEnv);
        if(is_resource($reviewRaceChild))fclose($reviewRaceChildPipes[0]);
        $deadline=microtime(true)+15.0;
        while(is_resource($reviewRaceChild)&&!is_file($reviewRaceBarrier)&&microtime(true)<$deadline)usleep(25000);
        $reviewRaceReleaser=proc_open(array(PHP_BINARY,'-r','usleep(1200000); file_put_contents($argv[1], "go");',$reviewRaceRelease),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$reviewRaceReleaserPipes,null,$reviewRaceEnv);
        if(is_resource($reviewRaceReleaser))fclose($reviewRaceReleaserPipes[0]);
    };
    add_action('dzn_phase_2a2p_before_settlement_acknowledgement',$reviewRaceHook,10,2);
    $reviewRaceResult=null;$reviewRaceError=null;
    try{
        $reviewRaceResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($reviewRaceCaseId));
    }catch(Throwable $error){
        $reviewRaceError=$error;
    }finally{
        remove_action('dzn_phase_2a2p_before_settlement_acknowledgement',$reviewRaceHook,10);
    }
    if(is_resource($reviewRaceReleaser)){foreach($reviewRaceReleaserPipes as$pipe)if(is_resource($pipe))fclose($pipe);proc_close($reviewRaceReleaser);}
    $reviewRaceOut='';$reviewRaceErr='';
    if(is_array($reviewRaceChildPipes)){
        if(isset($reviewRaceChildPipes[1])&&is_resource($reviewRaceChildPipes[1]))$reviewRaceOut=(string)stream_get_contents($reviewRaceChildPipes[1]);
        if(isset($reviewRaceChildPipes[2])&&is_resource($reviewRaceChildPipes[2]))$reviewRaceErr=(string)stream_get_contents($reviewRaceChildPipes[2]);
        foreach($reviewRaceChildPipes as$pipe)if(is_resource($pipe))fclose($pipe);
    }
    $reviewRaceChildExit=is_resource($reviewRaceChild)?proc_close($reviewRaceChild):-1;
    $reviewRaceDecoded=json_decode($reviewRaceOut,true);
    dzn_mas_assert($reviewRaceHookFired===true&&is_file($reviewRaceBarrier),'reassessment race must reach the acknowledgement hook and occurrence-locked barrier');
    dzn_mas_assert($reviewRaceError===null,'acknowledgement racing reassessment must not deadlock: '.($reviewRaceError?$reviewRaceError->getMessage():'no-error'));
    dzn_mas_assert(is_array($reviewRaceDecoded)&&$reviewRaceChildExit===0&&($reviewRaceDecoded['ok']??false)===true&&($reviewRaceDecoded['occurrence_locked']??false)===true&&($reviewRaceDecoded['mode']??'')==='reassess','reassessment helper must hold occurrence locks and complete through the shared order: '.wp_json_encode(array('exit'=>$reviewRaceChildExit,'stdout'=>$reviewRaceOut,'stderr'=>$reviewRaceErr)));
    dzn_mas_assert((int)($reviewRaceDecoded['connection_id']??0)>0&&(int)$reviewRaceDecoded['connection_id']!==$reviewRaceParentConnection&&(string)($reviewRaceDecoded['database']??'')===$reviewRaceDatabase,'reassessment race must run on a second database connection');
    dzn_mas_assert(is_array($reviewRaceResult)&&(string)($reviewRaceResult['state']??'')==='settlement_pending'&&!empty($reviewRaceResult['requires_review'])&&empty($reviewRaceResult['settlement']),'stale automatic acknowledgement must refuse after concurrent reassessment superseded its assessment authority');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='reassess'",$reviewRaceCaseId))===1,'concurrent reassessment must record exactly one reassess command');
    $reviewRaceLatest=(int)$wpdb->get_var($wpdb->prepare("SELECT latest_decision_id FROM {$p}canonical_attendance_cases WHERE id=%d",$reviewRaceCaseId));
    $reviewRaceReassessDecision=(int)$wpdb->get_var($wpdb->prepare("SELECT result_decision_id FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='reassess'",$reviewRaceCaseId));
    $reviewRaceCaseAfter=$caseFor((int)$reviewRaceOccurrence['lesson_id'],(int)$reviewRaceOccurrence['version_id']);
    dzn_mas_assert($reviewRaceCaseAfter!==null&&(string)$reviewRaceCaseAfter->state==='settlement_pending'&&$reviewRaceLatest>0&&$reviewRaceLatest===$reviewRaceReassessDecision,'reassessment race must leave the newer automatic assessment as the pending case authority');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$reviewRaceCaseId))===0,'stale automatic acknowledgement after reassessment must append no settlement decision');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$reviewRaceCaseId))===0,'stale automatic acknowledgement after reassessment must append no settlement command');
    dzn_mas_assert($evidenceCount($reviewRaceCaseId)===$reviewRaceEvidenceBefore&&$outcomeCount((int)$reviewRaceOccurrence['lesson_id'])===1&&$lessonState((int)$reviewRaceOccurrence['lesson_id'])==='completed','reassessment race must preserve evidence, one delivered outcome and completion');
}finally{
    wp_set_current_user(1);
    if($reviewRaceDir!==''&&is_dir($reviewRaceDir)){
        foreach((array)glob($reviewRaceDir.'/*') as$file)if(is_file($file))@unlink($file);
        @rmdir($reviewRaceDir);
    }
}

// 5av. Settlement acknowledgement racing administrator adjudication (settle_delivered) shares the
// same Phase-P lock order and refuses the stale automatic acknowledgement after administrative
// finalization won, without deadlock or duplicate settlement decisions/commands.
$adjudicationRaceDir='';
try{
    $adjudicationRaceOccurrence=$occurrence($meetChain,'settlement-review-adjudication-race',700);
    $adjudicationRaceTeacher='acct-settlement-adjudication-t-'.$runSuffix;
    $adjudicationRaceStudent='acct-settlement-adjudication-s-'.$runSuffix;
    $directMapAccount('google_meet','teacher',(int)$adjudicationRaceOccurrence['teacher_id'],$adjudicationRaceTeacher,'settlement-adjudication-t');
    $directMapAccount('google_meet','student',(int)$adjudicationRaceOccurrence['student_id'],$adjudicationRaceStudent,'settlement-adjudication-s');
    $adjudicationRaceScope='google-meet-conference:settlement-adjudication-'.$runSuffix;
    $directProviderIngest($adjudicationRaceOccurrence,$directProviderInput($adjudicationRaceOccurrence,'google_meet','teacher',$adjudicationRaceTeacher,$adjudicationRaceScope,'settlement-adjudication-t',$directObserved),dzn_mas_key('settlement-adjudication-t'));
    $adjudicationRaceStudentResult=$directProviderIngest($adjudicationRaceOccurrence,$directProviderInput($adjudicationRaceOccurrence,'google_meet','student',$adjudicationRaceStudent,$adjudicationRaceScope,'settlement-adjudication-s',$directObserved),dzn_mas_key('settlement-adjudication-s'));
    dzn_mas_assert(!empty($adjudicationRaceStudentResult['settlement_pending']),'adjudication race fixture must begin settlement_pending');
    $adjudicationRaceCase=$caseFor((int)$adjudicationRaceOccurrence['lesson_id'],(int)$adjudicationRaceOccurrence['version_id']);
    dzn_mas_assert($adjudicationRaceCase!==null&&(string)$adjudicationRaceCase->state==='settlement_pending','adjudication race fixture requires a pending case');
    $adjudicationRaceCaseId=(int)$adjudicationRaceCase->id;
    $adjudicationRaceExpected=(int)$adjudicationRaceCase->case_version;
    $adjudicationRaceEvidenceBefore=$evidenceCount($adjudicationRaceCaseId);
    $adjudicationRaceKey=dzn_mas_key('settlement-review-adjudicate');
    $adjudicationRaceDir=sys_get_temp_dir().'/dzn-settlement-adjudication-race-'.substr($runSuffix,0,8).'-'.getmypid();
    @mkdir($adjudicationRaceDir,0700,true);
    $adjudicationRaceBarrier=$adjudicationRaceDir.'/locked';$adjudicationRaceRelease=$adjudicationRaceDir.'/release';
    $adjudicationRaceEnv=getenv();$adjudicationRaceEnv=is_array($adjudicationRaceEnv)?$adjudicationRaceEnv:array();
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_RACE']='worker';
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_MODE']='adjudicate';
    $adjudicationRaceEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_CASE']=(string)$adjudicationRaceCaseId;
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_LESSON']=(string)$adjudicationRaceOccurrence['lesson_id'];
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_VERSION']=(string)$adjudicationRaceOccurrence['version_id'];
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_EXPECTED']=(string)$adjudicationRaceExpected;
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_KEY']=$adjudicationRaceKey;
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_USER']='1';
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_BARRIER']=$adjudicationRaceBarrier;
    $adjudicationRaceEnv['DZN_SETTLEMENT_REVIEW_RELEASE']=$adjudicationRaceRelease;
    $adjudicationRaceEnv['PATH']=(string)getenv('PATH');
    $adjudicationRaceEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
    $adjudicationRaceParentConnection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
    $adjudicationRaceDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
    $adjudicationRaceChild=null;$adjudicationRaceChildPipes=array();$adjudicationRaceReleaser=null;$adjudicationRaceReleaserPipes=array();
    $adjudicationRaceOut='';$adjudicationRaceErr='';$adjudicationRaceChildExit=-1;
    $adjudicationRaceHookFired=false;
    $adjudicationRaceHook=function(int $caseId,int $outcomeId) use(&$adjudicationRaceChild,&$adjudicationRaceChildPipes,&$adjudicationRaceReleaser,&$adjudicationRaceReleaserPipes,&$adjudicationRaceOut,&$adjudicationRaceErr,&$adjudicationRaceChildExit,&$adjudicationRaceHookFired,$adjudicationRaceCaseId,$adjudicationRaceBarrier,$adjudicationRaceRelease,$adjudicationRaceEnv):void{
        if($caseId!==$adjudicationRaceCaseId||$adjudicationRaceHookFired)return;
        $adjudicationRaceHookFired=true;
        $adjudicationRaceChild=proc_open(array(PHP_BINARY,__DIR__.'/meet-settlement-review-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$adjudicationRaceChildPipes,null,$adjudicationRaceEnv);
        if(is_resource($adjudicationRaceChild))fclose($adjudicationRaceChildPipes[0]);
        $deadline=microtime(true)+15.0;
        while(is_resource($adjudicationRaceChild)&&!is_file($adjudicationRaceBarrier)&&microtime(true)<$deadline)usleep(25000);
        $adjudicationRaceReleaser=proc_open(array(PHP_BINARY,'-r','usleep(1200000); file_put_contents($argv[1], "go");',$adjudicationRaceRelease),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$adjudicationRaceReleaserPipes,null,$adjudicationRaceEnv);
        if(is_resource($adjudicationRaceReleaser))fclose($adjudicationRaceReleaserPipes[0]);
        // Let the released administrator adjudication complete while the parent acknowledgement
        // is still paused before its write, so same-outcome convergence is deterministic.
        if(is_resource($adjudicationRaceChild)){
            $adjudicationRaceOut=isset($adjudicationRaceChildPipes[1])&&is_resource($adjudicationRaceChildPipes[1])?(string)stream_get_contents($adjudicationRaceChildPipes[1]):'';
            $adjudicationRaceErr=isset($adjudicationRaceChildPipes[2])&&is_resource($adjudicationRaceChildPipes[2])?(string)stream_get_contents($adjudicationRaceChildPipes[2]):'';
            foreach($adjudicationRaceChildPipes as$pipe)if(is_resource($pipe))fclose($pipe);
            $adjudicationRaceChildPipes=array();
            $adjudicationRaceChildExit=proc_close($adjudicationRaceChild);
            $adjudicationRaceChild=null;
        }
        if(is_resource($adjudicationRaceReleaser)){foreach($adjudicationRaceReleaserPipes as$pipe)if(is_resource($pipe))fclose($pipe);proc_close($adjudicationRaceReleaser);$adjudicationRaceReleaser=null;$adjudicationRaceReleaserPipes=array();}
    };
    add_action('dzn_phase_2a2p_before_settlement_acknowledgement',$adjudicationRaceHook,10,2);
    $adjudicationRaceResult=null;$adjudicationRaceError=null;
    try{
        $adjudicationRaceResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($adjudicationRaceCaseId));
    }catch(Throwable $error){
        $adjudicationRaceError=$error;
    }finally{
        remove_action('dzn_phase_2a2p_before_settlement_acknowledgement',$adjudicationRaceHook,10);
    }
    if(is_resource($adjudicationRaceReleaser)){foreach($adjudicationRaceReleaserPipes as$pipe)if(is_resource($pipe))fclose($pipe);proc_close($adjudicationRaceReleaser);}
    if(is_array($adjudicationRaceChildPipes)&&$adjudicationRaceChildPipes!==array()){
        if(isset($adjudicationRaceChildPipes[1])&&is_resource($adjudicationRaceChildPipes[1]))$adjudicationRaceOut=(string)stream_get_contents($adjudicationRaceChildPipes[1]);
        if(isset($adjudicationRaceChildPipes[2])&&is_resource($adjudicationRaceChildPipes[2]))$adjudicationRaceErr=(string)stream_get_contents($adjudicationRaceChildPipes[2]);
        foreach($adjudicationRaceChildPipes as$pipe)if(is_resource($pipe))fclose($pipe);
    }
    if(is_resource($adjudicationRaceChild))$adjudicationRaceChildExit=proc_close($adjudicationRaceChild);
    $adjudicationRaceDecoded=json_decode($adjudicationRaceOut,true);
    dzn_mas_assert($adjudicationRaceHookFired===true&&is_file($adjudicationRaceBarrier),'adjudication race must reach the acknowledgement hook and occurrence-locked barrier');
    dzn_mas_assert($adjudicationRaceError===null,'acknowledgement racing adjudication must not deadlock: '.($adjudicationRaceError?$adjudicationRaceError->getMessage():'no-error'));
    dzn_mas_assert(is_array($adjudicationRaceDecoded)&&$adjudicationRaceChildExit===0&&($adjudicationRaceDecoded['ok']??false)===true&&($adjudicationRaceDecoded['occurrence_locked']??false)===true&&($adjudicationRaceDecoded['mode']??'')==='adjudicate','adjudication helper must hold occurrence locks and complete through the shared order: '.wp_json_encode(array('exit'=>$adjudicationRaceChildExit,'stdout'=>$adjudicationRaceOut,'stderr'=>$adjudicationRaceErr)));
    dzn_mas_assert((int)($adjudicationRaceDecoded['connection_id']??0)>0&&(int)$adjudicationRaceDecoded['connection_id']!==$adjudicationRaceParentConnection&&(string)($adjudicationRaceDecoded['database']??'')===$adjudicationRaceDatabase,'adjudication race must run on a second database connection');
    dzn_mas_assert(is_array($adjudicationRaceResult)&&(string)($adjudicationRaceResult['state']??'')==='settled'&&!empty($adjudicationRaceResult['requires_review'])&&empty($adjudicationRaceResult['settlement'])&&empty($adjudicationRaceResult['already_settled']),'stale automatic acknowledgement must refuse after concurrent adjudication finalization won');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate'",$adjudicationRaceCaseId))===1,'concurrent adjudication must record exactly one adjudication command');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication'",$adjudicationRaceCaseId))===2,'concurrent adjudication must record its intent and final decisions');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$adjudicationRaceCaseId))===0,'stale automatic acknowledgement must append no settlement decision after administrative finalization');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$adjudicationRaceCaseId))===0,'stale automatic acknowledgement must append no settlement command after administrative finalization');
    $adjudicationRaceFinalCase=$caseFor((int)$adjudicationRaceOccurrence['lesson_id'],(int)$adjudicationRaceOccurrence['version_id']);
    dzn_mas_assert($adjudicationRaceFinalCase!==null&&(string)$adjudicationRaceFinalCase->state==='settled','adjudication race must leave the case settled');
    $adjudicationRaceLatestDecision=$adjudicationRaceFinalCase===null?null:$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE id=%d",(int)$adjudicationRaceFinalCase->latest_decision_id));
    dzn_mas_assert($adjudicationRaceLatestDecision!==null&&(string)$adjudicationRaceLatestDecision->decision_kind==='admin_adjudication'&&(string)$adjudicationRaceLatestDecision->state_after==='settled'&&(string)$adjudicationRaceLatestDecision->decision_basis==='administrative_settle_delivered','adjudication finalization must remain the latest settled authority after stale automatic refusal');
    dzn_mas_assert($evidenceCount($adjudicationRaceCaseId)===$adjudicationRaceEvidenceBefore&&$outcomeCount((int)$adjudicationRaceOccurrence['lesson_id'])===1&&$lessonState((int)$adjudicationRaceOccurrence['lesson_id'])==='completed','adjudication race must preserve evidence, one delivered outcome and completion');
}finally{
    wp_set_current_user(1);
    if($adjudicationRaceDir!==''&&is_dir($adjudicationRaceDir)){
        foreach((array)glob($adjudicationRaceDir.'/*') as$file)if(is_file($file))@unlink($file);
        @rmdir($adjudicationRaceDir);
    }
}

// 5aw/5ax. Settled-case reread is bound to the winning settlement decision's exact delivered
// outcome. A concurrent settlement followed by a superseding review_required (5aw) or delivered
// successor (5ax) must make the stale attempt fail rather than correct/acknowledge a successor.
$pendingSettlementRaceFixture=function(string $label,int $pastSeconds,?array $chainOverride=null) use($occurrence,$meetChain,$directMapAccount,$directProviderIngest,$directProviderInput,$directObserved,$runSuffix,$caseFor):array{
    $o=$occurrence($chainOverride??$meetChain,$label,$pastSeconds);
    $teacher='acct-'.$label.'-t-'.$runSuffix;
    $student='acct-'.$label.'-s-'.$runSuffix;
    $directMapAccount('google_meet','teacher',(int)$o['teacher_id'],$teacher,$label.'-t');
    $directMapAccount('google_meet','student',(int)$o['student_id'],$student,$label.'-s');
    $scope='google-meet-conference:'.$label.'-'.$runSuffix;
    $directProviderIngest($o,$directProviderInput($o,'google_meet','teacher',$teacher,$scope,$label.'-t',$directObserved),dzn_mas_key($label.'-t'));
    $result=$directProviderIngest($o,$directProviderInput($o,'google_meet','student',$student,$scope,$label.'-s',$directObserved),dzn_mas_key($label.'-s'));
    dzn_mas_assert(!empty($result['settlement_pending']),$label.' fixture must begin settlement_pending');
    $case=$caseFor((int)$o['lesson_id'],(int)$o['version_id']);
    dzn_mas_assert($case!==null&&(string)$case->state==='settlement_pending',$label.' fixture requires a pending case');
    return array($o,$case);
};
$runSettlementSupersedeChild=function(array $o,int $caseId,string $mode,string $key) use($runSuffix):array{
    $env=getenv();$env=is_array($env)?$env:array();
    $env['DZN_SETTLEMENT_SUPERSEDE']='worker';
    $env['DZN_SETTLEMENT_SUPERSEDE_MODE']=$mode;
    $env['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
    $env['DZN_SETTLEMENT_SUPERSEDE_CASE']=(string)$caseId;
    $env['DZN_SETTLEMENT_SUPERSEDE_LESSON']=(string)$o['lesson_id'];
    $env['DZN_SETTLEMENT_SUPERSEDE_KEY']=$key;
    $env['PATH']=(string)getenv('PATH');
    $env['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
    $pipes=array();
    $process=proc_open(array(PHP_BINARY,__DIR__.'/meet-settlement-supersede-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,null,$env);
    if(!is_resource($process))return array('exit'=>-1,'stdout'=>'','stderr'=>'helper_start_failed','decoded'=>null);
    fclose($pipes[0]);
    $stdout=(string)stream_get_contents($pipes[1]);$stderr=(string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    $exit=proc_close($process);
    return array('exit'=>$exit,'stdout'=>$stdout,'stderr'=>$stderr,'decoded'=>json_decode($stdout,true));
};
foreach(array('review'=>'review_required','delivered'=>'delivered') as$supersedeMode=>$expectedCode){
    [$supersedeOccurrence,$supersedeCase]=$pendingSettlementRaceFixture('settlement-supersede-reread-'.$supersedeMode,600);
    $supersedeCaseId=(int)$supersedeCase->id;
    $supersedeLessonId=(int)$supersedeOccurrence['lesson_id'];
    $supersedeChild=null;$supersedeHookFired=false;
    $supersedeHook=function(int $caseId,string $state) use(&$supersedeChild,&$supersedeHookFired,$supersedeCaseId,$supersedeOccurrence,$supersedeMode,$runSuffix,$runSettlementSupersedeChild):void{
        if($caseId!==$supersedeCaseId||$supersedeHookFired)return;
        $supersedeHookFired=true;
        $supersedeChild=$runSettlementSupersedeChild($supersedeOccurrence,$supersedeCaseId,$supersedeMode,'reread-'.$supersedeMode.'-'.$runSuffix);
    };
    add_action('dzn_phase_2a2p_before_settlement_state_recheck',$supersedeHook,10,2);
    $supersedeCaught=null;$supersedeResult=null;
    try{
        $supersedeResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> (new CanonicalAttendanceSettlementService())->settleDelivered($supersedeCaseId,true));
    }catch(Throwable $error){
        $supersedeCaught=$error;
    }finally{
        remove_action('dzn_phase_2a2p_before_settlement_state_recheck',$supersedeHook,10);
    }
    dzn_mas_assert($supersedeHookFired===true&&is_array($supersedeChild),'settled-case reread race ('.$supersedeMode.') must reach the state recheck boundary');
    dzn_mas_assert($supersedeChild['exit']===0&&is_array($supersedeChild['decoded'])&&($supersedeChild['decoded']['ok']??false)===true&&($supersedeChild['decoded']['mode']??'')===$supersedeMode,'settled-case reread supersede helper must settle and supersede: '.wp_json_encode($supersedeChild));
    $supersedeWinning=(int)($supersedeChild['decoded']['winning_outcome_id']??0);
    $supersedeSuccessor=(int)($supersedeChild['decoded']['successor_outcome_id']??0);
    dzn_mas_assert($supersedeWinning>0&&$supersedeSuccessor>0&&$supersedeSuccessor!==$supersedeWinning,'settled-case reread supersede fixture must produce distinct winning and successor outcomes');
    dzn_mas_assert($supersedeCaught instanceof InvalidArgumentException&&$supersedeCaught->getMessage()==='attendance_settlement_review_required','stale settled-case reread must refuse when winning outcome was superseded ('.$supersedeMode.'): '.($supersedeCaught?$supersedeCaught->getMessage():'accepted'));
    $supersedeEffective=$outcome($supersedeLessonId);
    dzn_mas_assert($supersedeEffective!==null&&(int)$supersedeEffective->id===$supersedeSuccessor&&(string)$supersedeEffective->outcome_code===$expectedCode,'settled-case reread must leave the superseding outcome effective without restoring delivered ('.$supersedeMode.')');
    dzn_mas_assert($outcomeCount($supersedeLessonId)===2,'settled-case reread must not append a stale correction outcome ('.$supersedeMode.')');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$supersedeCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$supersedeCaseId))===1,'settled-case reread must not append stale settlement decisions or commands ('.$supersedeMode.')');
    $supersedeFinalCase=$caseFor($supersedeLessonId,(int)$supersedeOccurrence['version_id']);
    dzn_mas_assert($supersedeFinalCase!==null&&(string)$supersedeFinalCase->state==='settled'&&(int)$supersedeFinalCase->case_version===(int)$supersedeCase->case_version+1,'settled-case reread refusal must leave the winning settled case unchanged ('.$supersedeMode.')');
}

// 5ay/5az. Administrative finalization verifies the exact adopted delivered outcome remains
// effective under the canonical lock; a superseding review_required or delivered outcome committed
// after settleDelivered returns must prevent any stale final adjudication decision or command.
foreach(array('review'=>'review_required','delivered'=>'delivered') as$finalMode=>$finalExpectedCode){
    [$finalOccurrence,$finalCase]=$pendingSettlementRaceFixture('settlement-supersede-final-'.$finalMode,500);
    $finalCaseId=(int)$finalCase->id;
    $finalLessonId=(int)$finalOccurrence['lesson_id'];
    $finalExpectedVersion=(int)$finalCase->case_version;
    $finalHookResult=null;$finalHookFired=false;
    $finalHook=function(int $caseId,int $outcomeId) use(&$finalHookResult,&$finalHookFired,$finalCaseId,$finalLessonId,$finalMode,$runSuffix):void{
        if($caseId!==$finalCaseId||$finalHookFired)return;
        $finalHookFired=true;
        wp_set_current_user(1);
        $delivery=new CanonicalLessonDeliveryService();
        if($finalMode==='review'){
            $superseded=$delivery->dispute($finalLessonId,array(
                'reason_code'=>'synthetic_finalization_superseding_review',
                'evidence_channel'=>'authenticated_platform',
                'evidence_reference'=>'finalization-supersede-review-'.$runSuffix,
                'evidence_at'=>gmdate('Y-m-d H:i:s'),
            ),'finalization-supersede-review-'.$runSuffix);
        }else{
            $superseded=$delivery->correct($finalLessonId,$outcomeId,array(
                'outcome_code'=>'delivered',
                'reason_code'=>'synthetic_finalization_superseding_delivered',
                'evidence_channel'=>'authenticated_platform',
                'evidence_reference'=>'finalization-supersede-delivered-'.$runSuffix,
                'evidence_at'=>gmdate('Y-m-d H:i:s'),
            ),'finalization-supersede-delivered-'.$runSuffix);
        }
        $finalHookResult=array('winning_outcome_id'=>$outcomeId,'successor_outcome_id'=>(int)($superseded['outcome_id']??0));
    };
    add_action('dzn_phase_2a2p_before_adjudication_finalization',$finalHook,10,2);
    wp_set_current_user(1);
    $finalCaught=null;$finalResult=null;
    $finalKey=dzn_mas_key('finalization-adjudicate-'.$finalMode);
    try{
        $finalResult=$intake->adjudicate($finalCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$finalExpectedVersion),$finalKey);
    }catch(Throwable $error){
        $finalCaught=$error;
    }finally{
        remove_action('dzn_phase_2a2p_before_adjudication_finalization',$finalHook,10);
        wp_set_current_user(1);
    }
    dzn_mas_assert($finalHookFired===true&&is_array($finalHookResult),'administrative finalization race ('.$finalMode.') must reach the finalization boundary');
    $finalWinning=(int)($finalHookResult['winning_outcome_id']??0);
    $finalSuccessor=(int)($finalHookResult['successor_outcome_id']??0);
    dzn_mas_assert($finalWinning>0&&$finalSuccessor>0&&$finalSuccessor!==$finalWinning,'administrative finalization supersede fixture must produce distinct winning and successor outcomes');
    dzn_mas_assert($finalCaught instanceof InvalidArgumentException&&$finalCaught->getMessage()==='attendance_settlement_review_required','stale administrative finalization must refuse when adopted outcome was superseded ('.$finalMode.'): '.($finalCaught?$finalCaught->getMessage():'accepted'));
    $finalEffective=$outcome($finalLessonId);
    dzn_mas_assert($finalEffective!==null&&(int)$finalEffective->id===$finalSuccessor&&(string)$finalEffective->outcome_code===$finalExpectedCode,'administrative finalization refusal must leave the superseding outcome effective ('.$finalMode.')');
    dzn_mas_assert($outcomeCount($finalLessonId)===2,'administrative finalization must not append a stale delivered correction ('.$finalMode.')');
    $finalFreshCase=$caseFor($finalLessonId,(int)$finalOccurrence['version_id']);
    dzn_mas_assert($finalFreshCase!==null&&(string)$finalFreshCase->state==='settlement_pending'&&(int)$finalFreshCase->case_version===$finalExpectedVersion+2,'administrative finalization refusal must leave only the durable intent and pinned-outcome decisions ('.$finalMode.')');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication'",$finalCaseId))===1,'administrative finalization refusal must not append the final adjudication decision ('.$finalMode.')');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND result_outcome_id=%d",$finalCaseId,$finalWinning))===1,'administrative finalization refusal must preserve the exact pinned-outcome intent decision ('.$finalMode.')');
    $finalIntentId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND decision_basis='administrative_settle_delivered' AND state_after='settlement_pending' LIMIT 1",$finalCaseId));
    $finalCommand=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate'",$finalCaseId));
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate'",$finalCaseId))===1&&$finalIntentId>0&&$finalCommand!==null&&(string)$finalCommand->result_state==='settlement_pending'&&(int)$finalCommand->result_decision_id===$finalIntentId,'administrative finalization refusal must retain only the durable original intent command and append no final adoption command ('.$finalMode.')');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$finalCaseId))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$finalCaseId))===0,'administrative finalization refusal must append no settlement acknowledgement ('.$finalMode.')');
    // Ordinary pending recovery and a stale direct caller that read the valid pinned intent must
    // both refuse without mutating the superseding outcome or the newer disposition.
    $finalDecisionsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions");
    $finalCommandsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands");
    $finalRecovery=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($finalCaseId));
    dzn_mas_assert(!empty($finalRecovery['requires_review'])&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions")===$finalDecisionsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands")===$finalCommandsBefore,'ordinary pending recovery after a superseded pinned intent must return review without appending decisions or commands ('.$finalMode.')');
    $finalRecoveryOutcome=$outcome($finalLessonId);
    dzn_mas_assert($finalRecoveryOutcome!==null&&(int)$finalRecoveryOutcome->id===$finalSuccessor&&(string)$finalRecoveryOutcome->outcome_code===$finalExpectedCode&&$outcomeCount($finalLessonId)===2,'ordinary pending recovery must preserve the superseding outcome ('.$finalMode.')');
    $finalStaleCaught=null;
    try{
        CanonicalAttendanceSettlementSystemActor::run(fn()=> (new CanonicalAttendanceSettlementService())->settleDelivered($finalCaseId,true));
    }catch(Throwable $error){
        $finalStaleCaught=$error;
    }
    dzn_mas_assert($finalStaleCaught instanceof InvalidArgumentException&&$finalStaleCaught->getMessage()==='attendance_settlement_review_required','a stale caller holding the superseded pinned intent must be refused ('.$finalMode.')');
    dzn_mas_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions")===$finalDecisionsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands")===$finalCommandsBefore&&$outcomeCount($finalLessonId)===2,'a stale pinned-intent caller must append no decision, command or outcome ('.$finalMode.')');
    $finalStaleOutcome=$outcome($finalLessonId);
    dzn_mas_assert($finalStaleOutcome!==null&&(int)$finalStaleOutcome->id===$finalSuccessor&&(string)$finalStaleOutcome->outcome_code===$finalExpectedCode,'a stale pinned-intent caller must not restore or replace the superseding outcome ('.$finalMode.')');
    $finalReplayCaught=null;
    try{
        $intake->adjudicate($finalCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$finalExpectedVersion),$finalKey);
    }catch(Throwable $error){
        $finalReplayCaught=$error;
    }
    dzn_mas_assert($finalReplayCaught instanceof InvalidArgumentException&&$finalReplayCaught->getMessage()==='attendance_settlement_review_required','exact replay after pin-commit interruption must refuse when its expected outcome was superseded ('.$finalMode.')');
    dzn_mas_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions")===$finalDecisionsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands")===$finalCommandsBefore&&$outcomeCount($finalLessonId)===2,'refused replay after supersession must append no decision, command or outcome ('.$finalMode.')');
}

// 5ba/5bb. A caller that has already read a valid pending pinned administrative intent then loses a
// race to a superseding review_required (5ba) or delivered successor (5bb) must refuse at the
// checked mutation boundary without correcting or adopting the successor.
foreach(array('review'=>'review_required','delivered'=>'delivered') as$inflightMode=>$inflightExpectedCode){
    [$inflightOccurrence,$inflightCase]=$pendingSettlementRaceFixture('settlement-inflight-intent-'.$inflightMode,600,$pendingChain);
    $inflightCaseId=(int)$inflightCase->id;
    $inflightLessonId=(int)$inflightOccurrence['lesson_id'];
    $inflightInterruptHook=function(int $caseId,int $outcomeId) use($inflightCaseId):void{
        if($caseId===$inflightCaseId)throw new RuntimeException('simulated_interruption_before_finalization');
    };
    add_action('dzn_phase_2a2p_before_adjudication_finalization',$inflightInterruptHook,10,2);
    $inflightInterruptCaught=null;
    try{
        $intake->adjudicate($inflightCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>(int)$inflightCase->case_version),dzn_mas_key('inflight-intent-interrupt-'.$inflightMode));
    }catch(Throwable $error){
        $inflightInterruptCaught=$error;
    }finally{
        remove_action('dzn_phase_2a2p_before_adjudication_finalization',$inflightInterruptHook,10);
    }
    dzn_mas_assert($inflightInterruptCaught instanceof RuntimeException&&$inflightInterruptCaught->getMessage()==='simulated_interruption_before_finalization','in-flight intent fixture must interrupt before finalization ('.$inflightMode.')');
    $inflightPinnedCase=$caseFor($inflightLessonId,(int)$inflightOccurrence['version_id']);
    $inflightPin=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' ORDER BY decision_sequence DESC,id DESC LIMIT 1",$inflightCaseId));
    $inflightOutcome=$outcome($inflightLessonId);
    dzn_mas_assert($inflightPinnedCase!==null&&(string)$inflightPinnedCase->state==='settlement_pending'&&$inflightPin!==null&&(int)$inflightPin->result_outcome_id>0&&$inflightOutcome!==null&&(string)$inflightOutcome->outcome_code==='delivered'&&(int)$inflightOutcome->id===(int)$inflightPin->result_outcome_id,'interrupted administrative intent must leave a pending pinned delivered outcome ('.$inflightMode.')');
    $inflightWinning=(int)$inflightPin->result_outcome_id;
    $inflightDecisionsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions");
    $inflightCommandsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands");
    $inflightSuccessor=0;$inflightHookFired=false;$inflightSettled=null;
    $inflightHook=function(int $caseId,string $state) use(&$inflightHookFired,&$inflightSuccessor,&$inflightSettled,$inflightCaseId,$inflightLessonId,$inflightWinning,$inflightMode,$runSuffix,$intake):void{
        if($caseId!==$inflightCaseId||$inflightHookFired)return;
        $inflightHookFired=true;
        // A concurrent settlement converges the pinned intent, then a newer review/delivered
        // outcome supersedes it before the stale caller resumes at its checked mutation boundary.
        $inflightSettled=$intake->settlePending($inflightCaseId);
        $delivery=new CanonicalLessonDeliveryService();
        if($inflightMode==='review'){
            $superseded=$delivery->dispute($inflightLessonId,array(
                'reason_code'=>'synthetic_inflight_superseding_review',
                'evidence_channel'=>'authenticated_platform',
                'evidence_reference'=>'inflight-supersede-review-'.$runSuffix,
                'evidence_at'=>gmdate('Y-m-d H:i:s'),
            ),'inflight-supersede-review-'.$runSuffix);
        }else{
            $superseded=$delivery->correct($inflightLessonId,$inflightWinning,array(
                'outcome_code'=>'delivered',
                'reason_code'=>'synthetic_inflight_superseding_delivered',
                'evidence_channel'=>'authenticated_platform',
                'evidence_reference'=>'inflight-supersede-delivered-'.$runSuffix,
                'evidence_at'=>gmdate('Y-m-d H:i:s'),
            ),'inflight-supersede-delivered-'.$runSuffix);
        }
        $inflightSuccessor=(int)($superseded['outcome_id']??0);
    };
    add_action('dzn_phase_2a2p_before_settlement_state_recheck',$inflightHook,10,2);
    $inflightCaught=null;
    try{
        CanonicalAttendanceSettlementSystemActor::run(fn()=> (new CanonicalAttendanceSettlementService())->settleDelivered($inflightCaseId,true));
    }catch(Throwable $error){
        $inflightCaught=$error;
    }finally{
        remove_action('dzn_phase_2a2p_before_settlement_state_recheck',$inflightHook,10);
    }
    dzn_mas_assert($inflightHookFired===true&&is_array($inflightSettled)&&(string)($inflightSettled['state']??'')==='settled'&&$inflightSuccessor>0&&$inflightSuccessor!==$inflightWinning,'in-flight intent race must converge the pinned intent, reach the state-recheck boundary and commit a successor outcome ('.$inflightMode.')');
    dzn_mas_assert($inflightCaught instanceof InvalidArgumentException&&$inflightCaught->getMessage()==='attendance_settlement_review_required','in-flight pinned administrative convergence must refuse a superseding outcome ('.$inflightMode.')');
    $inflightEffective=$outcome($inflightLessonId);
    dzn_mas_assert($inflightEffective!==null&&(int)$inflightEffective->id===$inflightSuccessor&&(string)$inflightEffective->outcome_code===$inflightExpectedCode&&$outcomeCount($inflightLessonId)===2,'in-flight pinned convergence must leave the superseding outcome effective and append no correction ('.$inflightMode.')');
    dzn_mas_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions")===$inflightDecisionsBefore+1&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands")===$inflightCommandsBefore+1,'in-flight pinned convergence must append only the concurrent settlement decision and command, never a stale acknowledgement ('.$inflightMode.')');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$inflightCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$inflightCaseId))===1,'in-flight pinned convergence must record exactly one concurrent settlement acknowledgement ('.$inflightMode.')');
}

// 5bc. Administrative finalization must verify its pinned intent is still authoritative: a second
// administrator recording record_no_change after delivery work but before the older finalization
// resumes must leave closed_no_change intact with no stale final decision or command.
[$recloseOccurrence,$recloseCase]=$pendingSettlementRaceFixture('settlement-final-record-no-change',500,$recoveryChain);
$recloseCaseId=(int)$recloseCase->id;
$recloseLessonId=(int)$recloseOccurrence['lesson_id'];
$recloseExpectedVersion=(int)$recloseCase->case_version;
$recloseSecond=null;$recloseHookFired=false;
$recloseHook=function(int $caseId,int $outcomeId) use(&$recloseSecond,&$recloseHookFired,$recloseCaseId,$intake,$runSuffix,$wpdb,$p):void{
    if($caseId!==$recloseCaseId||$recloseHookFired)return;
    $recloseHookFired=true;
    $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$recloseCaseId));
    dzn_mas_assert($current!==null,'record_no_change race fixture must read the current case version');
    $recloseSecond=$intake->adjudicate($recloseCaseId,array('adjudication'=>'record_no_change','expected_case_version'=>(int)$current->case_version),dzn_mas_key('reclose-record-no-change-'.$runSuffix));
};
add_action('dzn_phase_2a2p_before_adjudication_finalization',$recloseHook,10,2);
wp_set_current_user(1);
$recloseCaught=null;
$recloseKey=dzn_mas_key('reclose-settle-delivered-'.$runSuffix);
try{
    $intake->adjudicate($recloseCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$recloseExpectedVersion),$recloseKey);
}catch(Throwable $error){
    $recloseCaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_adjudication_finalization',$recloseHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($recloseHookFired===true&&is_array($recloseSecond)&&(string)($recloseSecond['state']??'')==='closed_no_change','record_no_change race must commit the newer closed_no_change disposition');
dzn_mas_assert($recloseCaught instanceof InvalidArgumentException&&$recloseCaught->getMessage()==='attendance_settlement_not_pending','older administrative finalization must refuse after record_no_change displaced its pinned intent: '.($recloseCaught?$recloseCaught->getMessage():'accepted'));
$recloseFinalCase=$caseFor($recloseLessonId,(int)$recloseOccurrence['version_id']);
$recloseEffective=$outcome($recloseLessonId);
$recloseLatest=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d ORDER BY decision_sequence DESC,id DESC LIMIT 1",$recloseCaseId));
dzn_mas_assert($recloseFinalCase!==null&&(string)$recloseFinalCase->state==='closed_no_change'&&$recloseLatest!==null&&(string)$recloseLatest->decision_basis==='administrative_no_change','newer closed_no_change disposition must remain intact after stale finalization refusal');
dzn_mas_assert($recloseEffective!==null&&(string)$recloseEffective->outcome_code==='delivered'&&$outcomeCount($recloseLessonId)===1,'record_no_change race must preserve the single delivered outcome without stale correction');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND decision_basis='administrative_settle_delivered' AND state_after='settled'",$recloseCaseId))===0,'stale finalization must not append a settled adjudication decision after record_no_change');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$recloseCaseId))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$recloseCaseId))===0,'stale finalization must append no settlement acknowledgement');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$recloseCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='closed_no_change'",$recloseCaseId))===1,'record_no_change race must retain the original pending intent command plus the newer closed_no_change command, with no stale final command');
$recloseReplayCaught=null;
try{
    $intake->adjudicate($recloseCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$recloseExpectedVersion),$recloseKey);
}catch(Throwable $error){
    $recloseReplayCaught=$error;
}
dzn_mas_assert($recloseReplayCaught instanceof InvalidArgumentException&&$recloseReplayCaught->getMessage()==='attendance_settlement_not_pending','interrupted pinned adjudication replay must refuse after record_no_change displaced it');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate'",$recloseCaseId))===2&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND decision_basis='administrative_settle_delivered' AND state_after='settled'",$recloseCaseId))===0&&$outcomeCount($recloseLessonId)===1,'refused record_no_change replay must append no stale final decision or outcome');

// 5bd. A legacy pending administrative settlement intent without an exact pinned delivered
// outcome must refuse ordinary recovery and stale direct settlement instead of rebasing to
// current delivery truth; a fresh explicit adjudication with the current case version may pin
// and settle.
[$unpinnedOccurrence,$unpinnedCase]=$pendingSettlementRaceFixture('settlement-unpinned-admin-intent',400,$claimChain);
$unpinnedCaseId=(int)$unpinnedCase->id;
$unpinnedLessonId=(int)$unpinnedOccurrence['lesson_id'];
$unpinnedLimits=CanonicalAttendanceRule::policy((string)$unpinnedCase->rule_version);
dzn_mas_assert(is_array($unpinnedLimits),'unpinned intent fixture requires a resolvable rule policy');
$unpinnedSequence=(int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(decision_sequence),0) FROM {$p}canonical_attendance_decisions WHERE case_id=%d",$unpinnedCaseId))+1;
$unpinnedNow=gmdate('Y-m-d H:i:s');
$unpinnedInsert=$wpdb->insert($p.'canonical_attendance_decisions',array(
    'uid'=>Identifier::uid(),'case_id'=>$unpinnedCaseId,'decision_sequence'=>$unpinnedSequence,
    'decision_kind'=>'admin_adjudication','state_after'=>'settlement_pending',
    'rule_version'=>(string)$unpinnedCase->rule_version,'threshold_seconds'=>(int)$unpinnedLimits['threshold_seconds'],
    'qualifying_overlap_seconds'=>null,'decision_basis'=>'administrative_settle_delivered',
    'result_outcome_id'=>null,'created_at'=>$unpinnedNow,'created_by'=>1,
));
dzn_mas_assert($unpinnedInsert!==false,'unpinned legacy intent fixture must insert');
$unpinnedDecisionId=(int)$wpdb->insert_id;
$unpinnedUpdate=$wpdb->update($p.'canonical_attendance_cases',array(
    'state'=>'settlement_pending','case_version'=>(int)$unpinnedCase->case_version+1,
    'latest_decision_id'=>$unpinnedDecisionId,'updated_at'=>$unpinnedNow,'updated_by'=>1,
),array('id'=>$unpinnedCaseId));
dzn_mas_assert($unpinnedUpdate===1,'unpinned legacy intent fixture must advance the case version and latest decision');
$unpinnedDecisionsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions");
$unpinnedCommandsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands");
$unpinnedRecovery=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($unpinnedCaseId));
dzn_mas_assert(!empty($unpinnedRecovery['requires_review'])&&(string)($unpinnedRecovery['state']??'')==='settlement_pending','an unpinned legacy administrative intent must refuse ordinary recovery');
$unpinnedStale=null;
try{
    CanonicalAttendanceSettlementSystemActor::run(fn()=> (new CanonicalAttendanceSettlementService())->settleDelivered($unpinnedCaseId,true));
}catch(Throwable $error){
    $unpinnedStale=$error;
}
dzn_mas_assert($unpinnedStale instanceof InvalidArgumentException&&$unpinnedStale->getMessage()==='attendance_settlement_review_required','an unpinned legacy administrative intent must refuse stale direct settlement');
dzn_mas_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions")===$unpinnedDecisionsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands")===$unpinnedCommandsBefore&&$outcomeCount($unpinnedLessonId)===0&&$lessonState($unpinnedLessonId)==='authorised','unpinned legacy intent refusal must append no decision, command or outcome');
$unpinnedFresh=$caseFor($unpinnedLessonId,(int)$unpinnedOccurrence['version_id']);
dzn_mas_assert($unpinnedFresh!==null,'unpinned fixture case must remain readable');
$unpinnedExplicit=$intake->adjudicate($unpinnedCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>(int)$unpinnedFresh->case_version),dzn_mas_key('unpinned-explicit-adjudicate'));
dzn_mas_assert((string)$unpinnedExplicit['state']==='settled'&&$outcomeCount($unpinnedLessonId)===1&&$lessonState($unpinnedLessonId)==='completed','a fresh explicit adjudication must pin and settle over a refused legacy intent');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND result_outcome_id>0 AND decision_basis='administrative_settle_delivered'",$unpinnedCaseId))===1,'fresh explicit adjudication must persist an exact pinned delivered outcome decision');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$unpinnedCaseId))===1,'fresh explicit adjudication must persist the original command with the initial intent');


// 5be. Interrupt immediately after the durable intent + original command commit; retrying with the
// same key and original payload resumes that exact intent and converges once without duplicates.
[$resumeIntentOccurrence,$resumeIntentCase]=$pendingSettlementRaceFixture('settlement-resume-intent-interrupt',550,$pendingChain);
$resumeIntentCaseId=(int)$resumeIntentCase->id;
$resumeIntentLessonId=(int)$resumeIntentOccurrence['lesson_id'];
$resumeIntentExpected=(int)$resumeIntentCase->case_version;
$resumeIntentKey=dzn_mas_key('settlement-resume-intent');
$resumeIntentHookFired=false;
$resumeIntentHook=function(int $caseId,int $intentDecision) use(&$resumeIntentHookFired,$resumeIntentCaseId):void{
    if($caseId===$resumeIntentCaseId){$resumeIntentHookFired=true;throw new RuntimeException('simulated_intent_commit_interrupt');}
};
add_action('dzn_phase_2a2p_after_adjudication_intent',$resumeIntentHook,10,2);
$resumeIntentCaught=null;
try{
    $intake->adjudicate($resumeIntentCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$resumeIntentExpected),$resumeIntentKey);
}catch(Throwable $error){
    $resumeIntentCaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_after_adjudication_intent',$resumeIntentHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($resumeIntentHookFired===true&&$resumeIntentCaught instanceof RuntimeException&&$resumeIntentCaught->getMessage()==='simulated_intent_commit_interrupt','intent-commit interruption fixture must stop immediately after intent commit');
$resumeIntentPausedCase=$caseFor($resumeIntentLessonId,(int)$resumeIntentOccurrence['version_id']);
$resumeIntentDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND decision_basis='administrative_settle_delivered' AND state_after='settlement_pending' LIMIT 1",$resumeIntentCaseId));
$resumeIntentCommand=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_commands WHERE command_key_digest=%s",CanonicalAttendanceIdempotency::key($resumeIntentKey)));
dzn_mas_assert($resumeIntentPausedCase!==null&&(string)$resumeIntentPausedCase->state==='settlement_pending'&&$resumeIntentDecision!==null&&$resumeIntentDecision->result_outcome_id===null&&(int)$resumeIntentPausedCase->latest_decision_id===(int)$resumeIntentDecision->id,'intent-commit interruption must leave the pending unpinned intent as latest');
dzn_mas_assert($resumeIntentCommand!==null&&(string)$resumeIntentCommand->operation==='adjudicate'&&(string)$resumeIntentCommand->result_state==='settlement_pending'&&(int)$resumeIntentCommand->result_decision_id===(int)$resumeIntentDecision->id&&(int)$resumeIntentCommand->expected_case_version===$resumeIntentExpected,'intent-commit interruption must persist the original command key/payload and intent decision identity');
dzn_mas_assert($outcomeCount($resumeIntentLessonId)===0&&$lessonState($resumeIntentLessonId)==='authorised'&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested'",$resumeIntentCaseId))===0,'intent-commit interruption must not create delivered truth, completion or a pin');
$resumeIntentDecisionsBefore=$decisionCount($resumeIntentCaseId);
$resumeIntentCommandsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands");
$resumeIntentResult=$intake->adjudicate($resumeIntentCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$resumeIntentExpected),$resumeIntentKey);
dzn_mas_assert((string)($resumeIntentResult['state']??'')==='settled'&&!empty($resumeIntentResult['idempotent'])&&$outcomeCount($resumeIntentLessonId)===1&&$lessonState($resumeIntentLessonId)==='completed','exact replay from an intent-commit interruption must resume and settle the original intent');
dzn_mas_assert($decisionCount($resumeIntentCaseId)===$resumeIntentDecisionsBefore+2&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands")===$resumeIntentCommandsBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$resumeIntentCaseId))===1,'exact replay from an intent-commit interruption must add only pin and final decisions and no duplicate command');
$resumeIntentFinalDecision=(int)($resumeIntentResult['decision_id']??0);
$resumeIntentDecisionsAfter=$decisionCount($resumeIntentCaseId);
$resumeIntentReplay=$intake->adjudicate($resumeIntentCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$resumeIntentExpected),$resumeIntentKey);
dzn_mas_assert((string)($resumeIntentReplay['state']??'')==='settled'&&!empty($resumeIntentReplay['idempotent'])&&(int)($resumeIntentReplay['decision_id']??0)===$resumeIntentFinalDecision&&$decisionCount($resumeIntentCaseId)===$resumeIntentDecisionsAfter&&$outcomeCount($resumeIntentLessonId)===1&&$lifecycleEvents($resumeIntentLessonId)===2,'a second exact replay must return the recorded result with no duplicate authority');

// 5bf. Interrupt after the pinned outcome commit and before finalization; exact replay resumes the
// pinned intent and records its final decision once without duplicating outcome, pin or command.
[$resumePinOccurrence,$resumePinCase]=$pendingSettlementRaceFixture('settlement-resume-pin-interrupt',525,$recoveryChain);
$resumePinCaseId=(int)$resumePinCase->id;
$resumePinLessonId=(int)$resumePinOccurrence['lesson_id'];
$resumePinExpected=(int)$resumePinCase->case_version;
$resumePinKey=dzn_mas_key('settlement-resume-pin');
$resumePinHookFired=false;
$resumePinHook=function(int $caseId,int $outcomeId) use(&$resumePinHookFired,$resumePinCaseId):void{
    if($caseId===$resumePinCaseId){$resumePinHookFired=true;throw new RuntimeException('simulated_pin_commit_interrupt');}
};
add_action('dzn_phase_2a2p_before_adjudication_finalization',$resumePinHook,10,2);
$resumePinCaught=null;
try{
    $intake->adjudicate($resumePinCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$resumePinExpected),$resumePinKey);
}catch(Throwable $error){
    $resumePinCaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_adjudication_finalization',$resumePinHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($resumePinHookFired===true&&$resumePinCaught instanceof RuntimeException&&$resumePinCaught->getMessage()==='simulated_pin_commit_interrupt','pin-commit interruption fixture must stop after pin commit before finalization');
$resumePinPausedCase=$caseFor($resumePinLessonId,(int)$resumePinOccurrence['version_id']);
$resumePinDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' LIMIT 1",$resumePinCaseId));
$resumePinOutcomeId=$resumePinDecision===null?0:(int)$resumePinDecision->result_outcome_id;
dzn_mas_assert($resumePinPausedCase!==null&&(string)$resumePinPausedCase->state==='settlement_pending'&&(int)$resumePinPausedCase->latest_decision_id===(int)$resumePinDecision->id&&$resumePinOutcomeId>0,'pin-commit interruption must leave the exact pinned outcome as latest pending decision');
dzn_mas_assert($outcomeCount($resumePinLessonId)===1&&$lessonState($resumePinLessonId)==='completed'&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='settled'",$resumePinCaseId))===0,'pin-commit interruption must leave pinned delivered truth and completion without final settled decision');
$resumePinDecisionsBefore=$decisionCount($resumePinCaseId);
$resumePinCommandsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands");
$resumePinResult=$intake->adjudicate($resumePinCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$resumePinExpected),$resumePinKey);
dzn_mas_assert((string)($resumePinResult['state']??'')==='settled'&&!empty($resumePinResult['idempotent'])&&$decisionCount($resumePinCaseId)===$resumePinDecisionsBefore+1&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}canonical_attendance_commands")===$resumePinCommandsBefore&&$outcomeCount($resumePinLessonId)===1&&$lifecycleEvents($resumePinLessonId)===2,'exact replay after a pin-commit interruption must add only the final decision and no duplicate outcome, pin or command');
$resumePinFinal=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='settled' AND decision_basis='administrative_settle_delivered' AND result_outcome_id=%d",$resumePinCaseId,$resumePinOutcomeId));
dzn_mas_assert($resumePinFinal===1,'exact replay after a pin-commit interruption must finalize the exact pinned outcome');

// 5bg. A stale record_no_change or successor delivery decision committed after the intent commit
// and before delivery mutation must prevent any stale outcome, pin, final decision or final command.
[$intentRaceRecloseOccurrence,$intentRaceRecloseCase]=$pendingSettlementRaceFixture('settlement-intent-race-reclose',500,$partialChain);
$intentRaceRecloseCaseId=(int)$intentRaceRecloseCase->id;
$intentRaceRecloseLessonId=(int)$intentRaceRecloseOccurrence['lesson_id'];
$intentRaceRecloseExpected=(int)$intentRaceRecloseCase->case_version;
$intentRaceRecloseKey=dzn_mas_key('settlement-intent-race-reclose');
$intentRaceRecloseSecond=null;$intentRaceRecloseHookFired=false;
$intentRaceRecloseHook=function(int $caseId,int $intentDecision) use(&$intentRaceRecloseSecond,&$intentRaceRecloseHookFired,$intentRaceRecloseCaseId,$intentRaceRecloseKey,$intake,$wpdb,$p):void{
    if($caseId!==$intentRaceRecloseCaseId||$intentRaceRecloseHookFired)return;
    $intentRaceRecloseHookFired=true;
    $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$intentRaceRecloseCaseId));
    dzn_mas_assert($current!==null,'intent race record_no_change fixture must read current case version');
    $intentRaceRecloseSecond=$intake->adjudicate($intentRaceRecloseCaseId,array('adjudication'=>'record_no_change','expected_case_version'=>(int)$current->case_version),$intentRaceRecloseKey.'-reclose');
};
add_action('dzn_phase_2a2p_before_delivery_intent_resolution',$intentRaceRecloseHook,10,2);
$intentRaceRecloseCaught=null;
try{
    $intake->adjudicate($intentRaceRecloseCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$intentRaceRecloseExpected),$intentRaceRecloseKey);
}catch(Throwable $error){
    $intentRaceRecloseCaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_delivery_intent_resolution',$intentRaceRecloseHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($intentRaceRecloseHookFired===true&&is_array($intentRaceRecloseSecond)&&(string)($intentRaceRecloseSecond['state']??'')==='closed_no_change','intent race record_no_change must commit closed_no_change before delivery resolution');
dzn_mas_assert($intentRaceRecloseCaught instanceof InvalidArgumentException&&$intentRaceRecloseCaught->getMessage()==='attendance_settlement_not_pending','stale delivery resolution must refuse after record_no_change displaced the intent');
$intentRaceRecloseCaseAfter=$caseFor($intentRaceRecloseLessonId,(int)$intentRaceRecloseOccurrence['version_id']);
dzn_mas_assert($intentRaceRecloseCaseAfter!==null&&(string)$intentRaceRecloseCaseAfter->state==='closed_no_change'&&$outcomeCount($intentRaceRecloseLessonId)===0&&$lessonState($intentRaceRecloseLessonId)==='authorised','stale delivery resolution after record_no_change must write no outcome or completion');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested'",$intentRaceRecloseCaseId))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND decision_basis='administrative_settle_delivered' AND state_after='settled'",$intentRaceRecloseCaseId))===0,'stale delivery resolution after record_no_change must write no pin or final settled decision');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$intentRaceRecloseCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='closed_no_change'",$intentRaceRecloseCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$intentRaceRecloseCaseId))===0,'stale delivery resolution after record_no_change must retain only original intent and newer close commands');
$intentRaceRecloseReplay=null;
try{$intentRaceRecloseReplay=$intake->adjudicate($intentRaceRecloseCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$intentRaceRecloseExpected),$intentRaceRecloseKey);}catch(Throwable $error){$intentRaceRecloseReplay=$error;}
dzn_mas_assert($intentRaceRecloseReplay instanceof InvalidArgumentException&&$intentRaceRecloseReplay->getMessage()==='attendance_settlement_not_pending'&&$outcomeCount($intentRaceRecloseLessonId)===0,'replaying the original intent after record_no_change must still refuse without mutation');

$intentRaceSuccessorFixtures=array('none'=>array($tieChain,'settlement-intent-race-successor-none'),'existing'=>array($lateReportChain,'settlement-intent-race-successor-existing'));
foreach($intentRaceSuccessorFixtures as$intentRaceMode=>$intentRaceConfig){
    [$intentRaceChain,$intentRaceLabel]=$intentRaceConfig;
    [$intentRaceOccurrence,$intentRaceCase]=$pendingSettlementRaceFixture($intentRaceLabel,500,$intentRaceChain);
    $intentRaceCaseId=(int)$intentRaceCase->id;
    $intentRaceLessonId=(int)$intentRaceOccurrence['lesson_id'];
    $intentRaceExpected=(int)$intentRaceCase->case_version;
    $intentRacePredecessorId=0;
    if($intentRaceMode==='existing'){
        $predecessor=(new CanonicalLessonDeliveryService())->record($intentRaceLessonId,'authorised',array(
            'outcome_code'=>'delivered','reason_code'=>'synthetic_intent_race_predecessor',
            'evidence_channel'=>'authenticated_platform','evidence_reference'=>'intent-race-predecessor-'.$runSuffix,
            'evidence_at'=>gmdate('Y-m-d H:i:s'),
        ),'intent-race-predecessor-'.$runSuffix);
        $intentRacePredecessorId=(int)($predecessor['outcome_id']??0);
        dzn_mas_assert($intentRacePredecessorId>0&&$outcomeCount($intentRaceLessonId)===1,'intent successor race existing predecessor fixture must record delivered outcome A');
    }
    $intentRaceKey=dzn_mas_key('settlement-intent-race-successor-'.$intentRaceMode);
    $intentRaceSuccessorOutcomeId=0;$intentRaceHookFired=false;
    $intentRaceHook=function(int $caseId,int $intentDecision) use(&$intentRaceSuccessorOutcomeId,&$intentRaceHookFired,$intentRaceCaseId,$intentRaceLessonId,$intentRaceMode,$intentRacePredecessorId,$runSuffix):void{
        if($caseId!==$intentRaceCaseId||$intentRaceHookFired)return;
        $intentRaceHookFired=true;
        $delivery=new CanonicalLessonDeliveryService();
        $input=array(
            'outcome_code'=>'delivered','reason_code'=>'synthetic_intent_race_successor',
            'evidence_channel'=>'authenticated_platform','evidence_reference'=>'intent-race-successor-'.$intentRaceMode.'-'.$runSuffix,
            'evidence_at'=>gmdate('Y-m-d H:i:s'),
        );
        if($intentRaceMode==='none'){
            $successor=$delivery->record($intentRaceLessonId,'authorised',$input,'intent-race-successor-'.$intentRaceMode.'-'.$runSuffix);
        }else{
            $successor=$delivery->correct($intentRaceLessonId,$intentRacePredecessorId,$input,'intent-race-successor-'.$intentRaceMode.'-'.$runSuffix);
        }
        $intentRaceSuccessorOutcomeId=(int)($successor['outcome_id']??0);
    };
    add_action('dzn_phase_2a2p_before_delivery_intent_resolution',$intentRaceHook,10,2);
    $intentRaceCaught=null;
    try{
        $intake->adjudicate($intentRaceCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$intentRaceExpected),$intentRaceKey);
    }catch(Throwable $error){
        $intentRaceCaught=$error;
    }finally{
        remove_action('dzn_phase_2a2p_before_delivery_intent_resolution',$intentRaceHook,10);
        wp_set_current_user(1);
    }
    dzn_mas_assert($intentRaceHookFired===true&&$intentRaceSuccessorOutcomeId>0,'intent successor race ('.$intentRaceMode.') must commit a newer delivered outcome before resolution');
    dzn_mas_assert($intentRaceCaught instanceof InvalidArgumentException&&$intentRaceCaught->getMessage()==='attendance_settlement_review_required','intent successor race ('.$intentRaceMode.') must refuse to adopt or correct newer delivery truth');
    $intentRaceEffective=$outcome($intentRaceLessonId);
    $intentRaceExpectedOutcomes=$intentRaceMode==='existing'?2:1;
    dzn_mas_assert($intentRaceEffective!==null&&(int)$intentRaceEffective->id===$intentRaceSuccessorOutcomeId&&(string)$intentRaceEffective->outcome_code==='delivered'&&$outcomeCount($intentRaceLessonId)===$intentRaceExpectedOutcomes&&$lessonState($intentRaceLessonId)==='authorised','intent successor race ('.$intentRaceMode.') must leave the newer delivered outcome effective without stale outcome or completion');
    $intentRaceCaseAfter=$caseFor($intentRaceLessonId,(int)$intentRaceOccurrence['version_id']);
    $intentRaceIntentDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND decision_basis='administrative_settle_delivered' AND state_after='settlement_pending' LIMIT 1",$intentRaceCaseId));
    dzn_mas_assert($intentRaceCaseAfter!==null&&(string)$intentRaceCaseAfter->state==='settlement_pending'&&$intentRaceIntentDecision!==null&&(int)$intentRaceCaseAfter->latest_decision_id===(int)$intentRaceIntentDecision->id&&(int)($intentRaceIntentDecision->result_outcome_id??0)===$intentRacePredecessorId,'intent successor race ('.$intentRaceMode.') must leave the original pending intent unpinned on its expected predecessor');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested'",$intentRaceCaseId))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND decision_basis='administrative_settle_delivered' AND state_after='settled'",$intentRaceCaseId))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$intentRaceCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$intentRaceCaseId))===0,'intent successor race ('.$intentRaceMode.') must write no stale pin, final decision, settlement acknowledgement or duplicate command');
    $intentRaceReplay=null;
    try{$intentRaceReplay=$intake->adjudicate($intentRaceCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$intentRaceExpected),$intentRaceKey);}catch(Throwable $error){$intentRaceReplay=$error;}
    dzn_mas_assert($intentRaceReplay instanceof InvalidArgumentException&&$intentRaceReplay->getMessage()==='attendance_settlement_review_required'&&$outcomeCount($intentRaceLessonId)===$intentRaceExpectedOutcomes&&$lessonState($intentRaceLessonId)==='authorised'&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested'",$intentRaceCaseId))===0,'replaying the original intent after a successor delivery must still refuse without adopting or correcting it ('.$intentRaceMode.')');
}


// 5bh. Review/non-delivery intents are bound to the exact delivery predecessor from the original
// intent: a replay after an independent predecessor change cannot publish a new outcome.
$predecessorFixtures=array(
    'review_required'=>array($claimChain,'settlement-predecessor-review'),
    'teacher_non_delivery'=>array($pendingChain,'settlement-predecessor-non-delivery'),
);
foreach($predecessorFixtures as$predecessorOutcome=>$predecessorConfig){
    [$predecessorChain,$predecessorLabel]=$predecessorConfig;
    [$predecessorOccurrence,$predecessorCase]=$pendingSettlementRaceFixture($predecessorLabel,500,$predecessorChain);
    $predecessorCaseId=(int)$predecessorCase->id;
    $predecessorLessonId=(int)$predecessorOccurrence['lesson_id'];
    $predecessorExpected=(int)$predecessorCase->case_version;
    $predecessorKey=dzn_mas_key('predecessor-'.$predecessorOutcome);
    $predecessorHookFired=false;
    $predecessorHook=function(int $caseId,int $intentDecision) use(&$predecessorHookFired,$predecessorCaseId):void{
        if($caseId===$predecessorCaseId){$predecessorHookFired=true;throw new RuntimeException('simulated_predecessor_intent_interrupt');}
    };
    add_action('dzn_phase_2a2p_after_adjudication_intent',$predecessorHook,10,2);
    $predecessorCaught=null;
    try{
        $intake->adjudicate($predecessorCaseId,array('adjudication'=>$predecessorOutcome,'expected_case_version'=>$predecessorExpected),$predecessorKey);
    }catch(Throwable $error){
        $predecessorCaught=$error;
    }finally{
        remove_action('dzn_phase_2a2p_after_adjudication_intent',$predecessorHook,10);
        wp_set_current_user(1);
    }
    dzn_mas_assert($predecessorHookFired===true&&$predecessorCaught instanceof RuntimeException&&$predecessorCaught->getMessage()==='simulated_predecessor_intent_interrupt','predecessor-change fixture must interrupt after the initial intent/command commit ('.$predecessorOutcome.')');
    $predecessorPausedCase=$caseFor($predecessorLessonId,(int)$predecessorOccurrence['version_id']);
    $predecessorIntent=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND decision_basis=%s AND state_after='settlement_pending' LIMIT 1",$predecessorCaseId,'administrative_'.$predecessorOutcome));
    dzn_mas_assert($predecessorPausedCase!==null&&(string)$predecessorPausedCase->state==='settlement_pending'&&$predecessorIntent!==null&&$predecessorIntent->result_outcome_id===null&&(int)$predecessorPausedCase->latest_decision_id===(int)$predecessorIntent->id,'predecessor-change fixture must leave the original unpinned intent with no expected outcome');
    dzn_mas_assert($outcomeCount($predecessorLessonId)===0&&$lessonState($predecessorLessonId)==='authorised'&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$predecessorCaseId))===1,'predecessor-change fixture must persist the original pending command with no outcome or pin');
    $predecessorDelivery=(new CanonicalLessonDeliveryService())->record($predecessorLessonId,'authorised',array(
        'outcome_code'=>'delivered','reason_code'=>'synthetic_predecessor_delivery_change',
        'evidence_channel'=>'authenticated_platform','evidence_reference'=>'predecessor-change-'.$predecessorOutcome.'-'.$runSuffix,
        'evidence_at'=>gmdate('Y-m-d H:i:s'),
    ),'predecessor-change-'.$predecessorOutcome.'-'.$runSuffix);
    $predecessorOutcomeId=(int)($predecessorDelivery['outcome_id']??0);
    dzn_mas_assert($predecessorOutcomeId>0&&$outcomeCount($predecessorLessonId)===1,'predecessor-change fixture must commit an independent delivered outcome');
    $predecessorDecisionsBefore=$decisionCount($predecessorCaseId);
    $predecessorReplayCaught=null;
    try{
        $intake->adjudicate($predecessorCaseId,array('adjudication'=>$predecessorOutcome,'expected_case_version'=>$predecessorExpected),$predecessorKey);
    }catch(Throwable $error){
        $predecessorReplayCaught=$error;
    }
    dzn_mas_assert($predecessorReplayCaught instanceof InvalidArgumentException&&$predecessorReplayCaught->getMessage()==='attendance_settlement_review_required','exact replay after a predecessor change must refuse to publish a new outcome ('.$predecessorOutcome.')');
    $predecessorEffective=$outcome($predecessorLessonId);
    dzn_mas_assert($predecessorEffective!==null&&(int)$predecessorEffective->id===$predecessorOutcomeId&&(string)$predecessorEffective->outcome_code==='delivered'&&$outcomeCount($predecessorLessonId)===1&&$lessonState($predecessorLessonId)==='authorised','predecessor-change replay must preserve the independent delivered outcome and append no outcome or completion ('.$predecessorOutcome.')');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested'",$predecessorCaseId))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='adjudicated'",$predecessorCaseId))===0&&$decisionCount($predecessorCaseId)===$predecessorDecisionsBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$predecessorCaseId))===1,'predecessor-change replay must append no pin, final decision or duplicate command ('.$predecessorOutcome.')');
    $predecessorReplayAgain=null;
    try{$intake->adjudicate($predecessorCaseId,array('adjudication'=>$predecessorOutcome,'expected_case_version'=>$predecessorExpected),$predecessorKey);}catch(Throwable $error){$predecessorReplayAgain=$error;}
    dzn_mas_assert($predecessorReplayAgain instanceof InvalidArgumentException&&$predecessorReplayAgain->getMessage()==='attendance_settlement_review_required'&&$outcomeCount($predecessorLessonId)===1&&$lessonState($predecessorLessonId)==='authorised'&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested'",$predecessorCaseId))===0,'a second exact replay after predecessor change must still refuse without mutation ('.$predecessorOutcome.')');
}

// 5bh-positive. Positive exact replay controls for review/non-delivery after an intent-commit
// interruption: the original key/payload resumes the same intent, links its exact published
// outcome and finalizes once without duplicates.
$nonDeliveryResumeFixtures=array(
    'review_required'=>array($recoveryChain,'settlement-resume-review-intent'),
    'teacher_non_delivery'=>array($claimChain,'settlement-resume-non-delivery-intent'),
);
foreach($nonDeliveryResumeFixtures as$resumeOutcome=>$resumeConfig){
    [$resumeChain,$resumeLabel]=$resumeConfig;
    [$resumeOccurrence,$resumeCase]=$pendingSettlementRaceFixture($resumeLabel,500,$resumeChain);
    $resumeCaseId=(int)$resumeCase->id;
    $resumeLessonId=(int)$resumeOccurrence['lesson_id'];
    $resumeExpected=(int)$resumeCase->case_version;
    $resumeKey=dzn_mas_key('resume-'.$resumeOutcome);
    $resumeHookFired=false;
    $resumeHook=function(int $caseId,int $intentDecision) use(&$resumeHookFired,$resumeCaseId):void{
        if($caseId===$resumeCaseId){$resumeHookFired=true;throw new RuntimeException('simulated_non_delivery_intent_interrupt');}
    };
    add_action('dzn_phase_2a2p_after_adjudication_intent',$resumeHook,10,2);
    $resumeCaught=null;
    try{$intake->adjudicate($resumeCaseId,array('adjudication'=>$resumeOutcome,'expected_case_version'=>$resumeExpected),$resumeKey);}catch(Throwable $error){$resumeCaught=$error;}
    finally{remove_action('dzn_phase_2a2p_after_adjudication_intent',$resumeHook,10);wp_set_current_user(1);}
    dzn_mas_assert($resumeHookFired===true&&$resumeCaught instanceof RuntimeException,'non-delivery resume fixture must interrupt after the intent/command commit ('.$resumeOutcome.')');
    $resumeDecisionsBefore=$decisionCount($resumeCaseId);
    $resumeResult=$intake->adjudicate($resumeCaseId,array('adjudication'=>$resumeOutcome,'expected_case_version'=>$resumeExpected),$resumeKey);
    dzn_mas_assert((string)($resumeResult['state']??'')==='adjudicated'&&!empty($resumeResult['idempotent'])&&$decisionCount($resumeCaseId)===$resumeDecisionsBefore+2,'exact non-delivery replay must resume and add only the outcome-linked pin and final decision ('.$resumeOutcome.')');
    $resumeOutcomeRow=$outcome($resumeLessonId);
    $resumeOutcomeId=$resumeOutcomeRow===null?0:(int)$resumeOutcomeRow->id;
    dzn_mas_assert($resumeOutcomeRow!==null&&(string)$resumeOutcomeRow->outcome_code===$resumeOutcome&&$outcomeCount($resumeLessonId)===1&&$lessonState($resumeLessonId)==='authorised','exact non-delivery replay must publish exactly the target outcome once ('.$resumeOutcome.')');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis=%s AND result_outcome_id=%d",$resumeCaseId,'administrative_'.$resumeOutcome,$resumeOutcomeId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='adjudicated' AND decision_basis=%s AND result_outcome_id=%d",$resumeCaseId,'administrative_'.$resumeOutcome,$resumeOutcomeId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$resumeCaseId))===1,'exact non-delivery replay must atomically link the published outcome through its pin and final decision with one pending command ('.$resumeOutcome.')');
    $resumeFinalDecision=(int)($resumeResult['decision_id']??0);
    $resumeDecisionsAfter=$decisionCount($resumeCaseId);
    $resumeReplay=$intake->adjudicate($resumeCaseId,array('adjudication'=>$resumeOutcome,'expected_case_version'=>$resumeExpected),$resumeKey);
    dzn_mas_assert((string)($resumeReplay['state']??'')==='adjudicated'&&!empty($resumeReplay['idempotent'])&&(int)($resumeReplay['decision_id']??0)===$resumeFinalDecision&&$decisionCount($resumeCaseId)===$resumeDecisionsAfter&&$outcomeCount($resumeLessonId)===1,'second exact non-delivery replay must return the recorded result with no duplicate authority ('.$resumeOutcome.')');
}

// 5bi. A review/non-delivery outcome published and pinned for an intent must be revalidated at
// finalization: a newer delivery correction or record_no_change after publication prevents stale
// acknowledgement and final decision.
[$publishedReviewOccurrence,$publishedReviewCase]=$pendingSettlementRaceFixture('settlement-published-review-supersede',500,$tieChain);
$publishedReviewCaseId=(int)$publishedReviewCase->id;
$publishedReviewLessonId=(int)$publishedReviewOccurrence['lesson_id'];
$publishedReviewExpected=(int)$publishedReviewCase->case_version;
$publishedReviewKey=dzn_mas_key('settlement-published-review-supersede');
$publishedReviewHookFired=false;$publishedReviewOutcomeId=0;$publishedReviewSuccessorId=0;
$publishedReviewHook=function(int $caseId,int $outcomeId) use(&$publishedReviewHookFired,&$publishedReviewOutcomeId,&$publishedReviewSuccessorId,$publishedReviewCaseId,$publishedReviewLessonId,$runSuffix):void{
    if($caseId!==$publishedReviewCaseId||$publishedReviewHookFired)return;
    $publishedReviewHookFired=true;
    $publishedReviewOutcomeId=(int)$outcomeId;
    $delivery=new CanonicalLessonDeliveryService();
    $successor=$delivery->correct($publishedReviewLessonId,$publishedReviewOutcomeId,array(
        'outcome_code'=>'delivered','reason_code'=>'synthetic_published_review_supersede',
        'evidence_channel'=>'authenticated_platform','evidence_reference'=>'published-review-supersede-'.$runSuffix,
        'evidence_at'=>gmdate('Y-m-d H:i:s'),
    ),'published-review-supersede-'.$runSuffix);
    $publishedReviewSuccessorId=(int)($successor['outcome_id']??0);
};
add_action('dzn_phase_2a2p_before_adjudication_finalization',$publishedReviewHook,10,2);
$publishedReviewCaught=null;
try{
    $intake->adjudicate($publishedReviewCaseId,array('adjudication'=>'review_required','expected_case_version'=>$publishedReviewExpected),$publishedReviewKey);
}catch(Throwable $error){
    $publishedReviewCaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_adjudication_finalization',$publishedReviewHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($publishedReviewHookFired===true&&$publishedReviewOutcomeId>0&&$publishedReviewSuccessorId>0&&$publishedReviewSuccessorId!==$publishedReviewOutcomeId,'published review fixture must publish then supersede its exact outcome before finalization');
dzn_mas_assert($publishedReviewCaught instanceof InvalidArgumentException&&$publishedReviewCaught->getMessage()==='attendance_settlement_review_required','stale review finalization must refuse after its exact published outcome was superseded');
$publishedReviewEffective=$outcome($publishedReviewLessonId);
dzn_mas_assert($publishedReviewEffective!==null&&(int)$publishedReviewEffective->id===$publishedReviewSuccessorId&&(string)$publishedReviewEffective->outcome_code==='delivered'&&$outcomeCount($publishedReviewLessonId)===2&&$lessonState($publishedReviewLessonId)==='authorised','superseded review publication must leave the newer delivered outcome effective without stale correction or completion');
$publishedReviewPin=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_review_required' AND result_outcome_id=%d",$publishedReviewCaseId,$publishedReviewOutcomeId));
$publishedReviewFinal=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='adjudicated'",$publishedReviewCaseId));
dzn_mas_assert($publishedReviewPin===1&&$publishedReviewFinal===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$publishedReviewCaseId))===1,'superseded review publication must retain one outcome-linked pin, no final decision and one pending command');
$publishedReviewDecisionsBefore=$decisionCount($publishedReviewCaseId);
$publishedReviewReplay=null;
try{$intake->adjudicate($publishedReviewCaseId,array('adjudication'=>'review_required','expected_case_version'=>$publishedReviewExpected),$publishedReviewKey);}catch(Throwable $error){$publishedReviewReplay=$error;}
dzn_mas_assert($publishedReviewReplay instanceof InvalidArgumentException&&$publishedReviewReplay->getMessage()==='attendance_settlement_review_required'&&$decisionCount($publishedReviewCaseId)===$publishedReviewDecisionsBefore&&$outcomeCount($publishedReviewLessonId)===2&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='adjudicated'",$publishedReviewCaseId))===0,'replaying the superseded review intent must refuse without stale acknowledgement or new writes');

[$publishedNdOccurrence,$publishedNdCase]=$pendingSettlementRaceFixture('settlement-published-non-delivery-close',500,$partialChain);
$publishedNdCaseId=(int)$publishedNdCase->id;
$publishedNdLessonId=(int)$publishedNdOccurrence['lesson_id'];
$publishedNdExpected=(int)$publishedNdCase->case_version;
$publishedNdKey=dzn_mas_key('settlement-published-non-delivery-close');
$publishedNdHookFired=false;$publishedNdClose=null;$publishedNdOutcomeId=0;
$publishedNdHook=function(int $caseId,int $outcomeId) use(&$publishedNdHookFired,&$publishedNdClose,&$publishedNdOutcomeId,$publishedNdCaseId,$publishedNdKey,$intake,$runSuffix,$wpdb,$p):void{
    if($caseId!==$publishedNdCaseId||$publishedNdHookFired)return;
    $publishedNdHookFired=true;
    $publishedNdOutcomeId=(int)$outcomeId;
    $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$publishedNdCaseId));
    dzn_mas_assert($current!==null,'published non-delivery race fixture must read current case version');
    $publishedNdClose=$intake->adjudicate($publishedNdCaseId,array('adjudication'=>'record_no_change','expected_case_version'=>(int)$current->case_version),$publishedNdKey.'-close');
};
add_action('dzn_phase_2a2p_before_adjudication_finalization',$publishedNdHook,10,2);
$publishedNdCaught=null;
try{
    $intake->adjudicate($publishedNdCaseId,array('adjudication'=>'teacher_non_delivery','expected_case_version'=>$publishedNdExpected),$publishedNdKey);
}catch(Throwable $error){
    $publishedNdCaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_adjudication_finalization',$publishedNdHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($publishedNdHookFired===true&&$publishedNdOutcomeId>0&&is_array($publishedNdClose)&&(string)($publishedNdClose['state']??'')==='closed_no_change','published non-delivery fixture must publish then commit record_no_change before finalization');
dzn_mas_assert($publishedNdCaught instanceof InvalidArgumentException&&$publishedNdCaught->getMessage()==='attendance_settlement_not_pending','stale non-delivery finalization must refuse after record_no_change displaced its pin');
$publishedNdCaseAfter=$caseFor($publishedNdLessonId,(int)$publishedNdOccurrence['version_id']);
$publishedNdEffective=$outcome($publishedNdLessonId);
dzn_mas_assert($publishedNdCaseAfter!==null&&(string)$publishedNdCaseAfter->state==='closed_no_change'&&$publishedNdEffective!==null&&(int)$publishedNdEffective->id===$publishedNdOutcomeId&&(string)$publishedNdEffective->outcome_code==='teacher_non_delivery'&&$lessonState($publishedNdLessonId)==='authorised','displaced non-delivery publication must preserve closed_no_change and its published outcome without completion');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_teacher_non_delivery' AND result_outcome_id=%d",$publishedNdCaseId,$publishedNdOutcomeId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='adjudicated'",$publishedNdCaseId))===0,'displaced non-delivery publication must retain one outcome-linked pin and no final adjudication decision');
$publishedNdDecisionsBefore=$decisionCount($publishedNdCaseId);
$publishedNdReplay=null;
try{$intake->adjudicate($publishedNdCaseId,array('adjudication'=>'teacher_non_delivery','expected_case_version'=>$publishedNdExpected),$publishedNdKey);}catch(Throwable $error){$publishedNdReplay=$error;}
dzn_mas_assert($publishedNdReplay instanceof InvalidArgumentException&&$publishedNdReplay->getMessage()==='attendance_settlement_not_pending'&&$decisionCount($publishedNdCaseId)===$publishedNdDecisionsBefore&&$lessonState($publishedNdLessonId)==='authorised'&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='adjudicated'",$publishedNdCaseId))===0,'replaying the displaced non-delivery intent must refuse without stale acknowledgement');

// 5bj. Revalidate the exact pending settlement pin INSIDE the authorised Lesson completion write
// boundary: record_no_change committed after the settlement caller read a valid pin but before
// completion must leave no completion event, completion command or Finance capture.
[$closeRaceOccurrence,$closeRaceCase]=$pendingSettlementRaceFixture('settlement-pin-close-before-completion',500,$lateReportChain);
$closeRaceCaseId=(int)$closeRaceCase->id;
$closeRaceLessonId=(int)$closeRaceOccurrence['lesson_id'];
$closeRaceExpected=(int)$closeRaceCase->case_version;
$closeRaceKey=dzn_mas_key('settlement-pin-close-before-completion');
$closeRaceHookFired=false;$closeRaceSecond=null;
$closeRaceHook=function(int $caseId,int $lessonId,int $outcomeId) use(&$closeRaceHookFired,&$closeRaceSecond,$closeRaceCaseId,$closeRaceKey,$intake,$runSuffix,$wpdb,$p):void{
    if($caseId!==$closeRaceCaseId||$closeRaceHookFired)return;
    $closeRaceHookFired=true;
    $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$closeRaceCaseId));
    dzn_mas_assert($current!==null,'pin close-before-completion fixture must read current case version');
    $closeRaceSecond=$intake->adjudicate($closeRaceCaseId,array('adjudication'=>'record_no_change','expected_case_version'=>(int)$current->case_version),$closeRaceKey.'-close');
};
add_action('dzn_phase_2a2p_before_lesson_completion',$closeRaceHook,10,3);
$closeRaceCaught=null;
try{
    $intake->adjudicate($closeRaceCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$closeRaceExpected),$closeRaceKey);
}catch(Throwable $error){
    $closeRaceCaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_lesson_completion',$closeRaceHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($closeRaceHookFired===true&&is_array($closeRaceSecond)&&(string)($closeRaceSecond['state']??'')==='closed_no_change','pin close-before-completion fixture must commit record_no_change after the settlement caller read its valid pin and before completion');
dzn_mas_assert($closeRaceCaught instanceof InvalidArgumentException&&$closeRaceCaught->getMessage()==='attendance_settlement_not_pending','displaced settlement pin must refuse inside the completion write boundary before lifecycle evidence');
$closeRaceCaseAfter=$caseFor($closeRaceLessonId,(int)$closeRaceOccurrence['version_id']);
$closeRaceEffective=$outcome($closeRaceLessonId);
$closeRacePinId=(int)$wpdb->get_var($wpdb->prepare("SELECT result_outcome_id FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' AND state_after='settlement_pending' LIMIT 1",$closeRaceCaseId));
$closeRaceCompletionCommands=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands WHERE result_lesson_id=%d AND operation='complete'",$closeRaceLessonId));
$closeRaceFinanceSnapshots=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d",$closeRaceLessonId));
$closeRaceFinanceCommands=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d",$closeRaceLessonId));
$closeRaceFinanceExceptions=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d AND state='open'",$closeRaceLessonId));
dzn_mas_assert($closeRaceCaseAfter!==null&&(string)$closeRaceCaseAfter->state==='closed_no_change'&&$closeRaceEffective!==null&&(string)$closeRaceEffective->outcome_code==='delivered'&&$closeRacePinId===(int)$closeRaceEffective->id&&(int)$closeRaceEffective->id>0,'displaced settlement pin must leave closed_no_change, the exact delivered outcome and its pin intact');
dzn_mas_assert($lessonState($closeRaceLessonId)==='authorised'&&$lifecycleEvents($closeRaceLessonId)===1&&$closeRaceCompletionCommands===0,'displaced settlement pin must write no Lesson completion transition, lifecycle event or completion command');
dzn_mas_assert($closeRaceFinanceSnapshots===0&&$closeRaceFinanceCommands===0&&$closeRaceFinanceExceptions===0,'displaced settlement pin must trigger no Finance capture, snapshot command or Finance exception');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='settled'",$closeRaceCaseId))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$closeRaceCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='closed_no_change'",$closeRaceCaseId))===1,'displaced settlement pin must retain only original pending intent and closed_no_change commands with no stale settled decision');
$closeRaceDecisionsBefore=$decisionCount($closeRaceCaseId);
$closeRaceReplay=null;
try{$intake->adjudicate($closeRaceCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$closeRaceExpected),$closeRaceKey);}catch(Throwable $error){$closeRaceReplay=$error;}
dzn_mas_assert($closeRaceReplay instanceof InvalidArgumentException&&$closeRaceReplay->getMessage()==='attendance_settlement_not_pending'&&$decisionCount($closeRaceCaseId)===$closeRaceDecisionsBefore&&$lessonState($closeRaceLessonId)==='authorised'&&$lifecycleEvents($closeRaceLessonId)===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d",$closeRaceLessonId))===0,'replaying the displaced settlement pin must still refuse without completion or Finance capture');


// 5bk. An in-flight automatic settlement must revalidate its assessment identity and exact
// delivery predecessor under the aggregate-before-case lock before mutating delivery truth. A
// concurrent administrative review published after the automatic gate must not be corrected,
// completed, acknowledged or captured by Finance.
[$autoRaceOccurrence,$autoRaceCase]=$pendingSettlementRaceFixture('automatic-stale-after-review',500,$claimChain);
$autoRaceCaseId=(int)$autoRaceCase->id;
$autoRaceLessonId=(int)$autoRaceOccurrence['lesson_id'];
$autoRaceHookFired=false;$autoRaceReview=null;
$autoRaceHook=function(int $caseId,int $lessonId) use(&$autoRaceHookFired,&$autoRaceReview,$autoRaceCaseId,$intake,$runSuffix,$wpdb,$p):void{
    if($caseId!==$autoRaceCaseId||$autoRaceHookFired)return;
    $autoRaceHookFired=true;
    $previousUser=get_current_user_id();
    wp_set_current_user(1);
    try{
        $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$autoRaceCaseId));
        dzn_mas_assert($current!==null,'automatic stale-settlement fixture must read current case version');
        $autoRaceReview=$intake->adjudicate($autoRaceCaseId,array('adjudication'=>'review_required','expected_case_version'=>(int)$current->case_version),dzn_mas_key('automatic-race-review-'.$runSuffix));
    }finally{
        wp_set_current_user($previousUser);
    }
};
add_action('dzn_phase_2a2p_before_settlement_convergence',$autoRaceHook,10,2);
$autoRaceResult=null;$autoRaceError=null;
try{
    $autoRaceResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($autoRaceCaseId));
}catch(Throwable $error){
    $autoRaceError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_settlement_convergence',$autoRaceHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($autoRaceHookFired===true&&is_array($autoRaceReview)&&(string)($autoRaceReview['state']??'')==='adjudicated','automatic stale-settlement race must pause after gate and publish administrative review_required');
dzn_mas_assert($autoRaceError===null&&is_array($autoRaceResult)&&!empty($autoRaceResult['requires_review'])&&(string)($autoRaceResult['state']??'')==='adjudicated','stale automatic settlement must return review without a fatal or stale settlement result');
$autoRaceCaseAfter=$caseFor($autoRaceLessonId,(int)$autoRaceOccurrence['version_id']);
$autoRaceEffective=$outcome($autoRaceLessonId);
$autoRaceReviewOutcomeId=$autoRaceEffective===null?0:(int)$autoRaceEffective->id;
$autoRaceCompletionCommands=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands WHERE result_lesson_id=%d AND operation='complete'",$autoRaceLessonId));
$autoRaceFinanceSnapshots=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d",$autoRaceLessonId));
$autoRaceFinanceCommands=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d",$autoRaceLessonId));
dzn_mas_assert($autoRaceCaseAfter!==null&&(string)$autoRaceCaseAfter->state==='adjudicated'&&$autoRaceEffective!==null&&(string)$autoRaceEffective->outcome_code==='review_required'&&$outcomeCount($autoRaceLessonId)===1,'stale automatic settlement must preserve the newer administrative review outcome without correction or duplication');
dzn_mas_assert($lessonState($autoRaceLessonId)==='authorised'&&$lifecycleEvents($autoRaceLessonId)===1&&$autoRaceCompletionCommands===0,'stale automatic settlement must not complete the Lesson or write completion evidence');
dzn_mas_assert($autoRaceFinanceSnapshots===0&&$autoRaceFinanceCommands===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d AND state='open'",$autoRaceLessonId))===0,'stale automatic settlement must write no Finance snapshot, command or exception');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='adjudicated' AND decision_basis='administrative_review_required' AND result_outcome_id=%d",$autoRaceCaseId,$autoRaceReviewOutcomeId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$autoRaceCaseId))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$autoRaceCaseId))===0,'stale automatic settlement must append no settlement acknowledgement against the newer review');

// 5bl. A concurrent winner that settles and acknowledges the exact same pin must be reported as
// convergence by the first worker (not requires_review), with no duplicate completion, settlement
// evidence, outcome, decision, command or Finance capture.
[$samePinOccurrence,$samePinCase]=$pendingSettlementRaceFixture('settlement-same-pin-concurrent-winner',500,$tieChain);
$samePinCaseId=(int)$samePinCase->id;
$samePinLessonId=(int)$samePinOccurrence['lesson_id'];
$samePinExpected=(int)$samePinCase->case_version;
$samePinKey=dzn_mas_key('settlement-same-pin');
$samePinInterrupt=function(int $caseId,int $lessonId,int $outcomeId) use($samePinCaseId):void{
    if($caseId===$samePinCaseId)throw new RuntimeException('simulated_pin_before_completion_interrupt');
};
add_action('dzn_phase_2a2p_before_lesson_completion',$samePinInterrupt,10,3);
$samePinInterruptCaught=null;
try{
    $intake->adjudicate($samePinCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$samePinExpected),$samePinKey);
}catch(Throwable $error){
    $samePinInterruptCaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_lesson_completion',$samePinInterrupt,10);
    wp_set_current_user(1);
}
dzn_mas_assert($samePinInterruptCaught instanceof RuntimeException&&$samePinInterruptCaught->getMessage()==='simulated_pin_before_completion_interrupt','same-pin concurrent-winner fixture must interrupt after pin commit before Lesson completion');
$samePinPaused=$caseFor($samePinLessonId,(int)$samePinOccurrence['version_id']);
$samePinDecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' LIMIT 1",$samePinCaseId));
$samePinOutcomeId=$samePinDecision===null?0:(int)$samePinDecision->result_outcome_id;
dzn_mas_assert($samePinPaused!==null&&(string)$samePinPaused->state==='settlement_pending'&&(int)$samePinPaused->latest_decision_id===(int)$samePinDecision->id&&$samePinOutcomeId>0&&$outcomeCount($samePinLessonId)===1&&$lessonState($samePinLessonId)==='authorised','same-pin fixture must hold a pending pinned delivered outcome with an authorised Lesson');
$samePinWinner=null;$samePinFirst=null;$samePinHookFired=false;$samePinFinanceCalls=0;$samePinFinanceAfterWinner=null;
$samePinFinanceHook=function(int $lessonId,string $trigger) use(&$samePinFinanceCalls,$samePinLessonId):void{
    if($lessonId===$samePinLessonId)$samePinFinanceCalls++;
};
add_action('dzn_lesson_finance_orchestration_completed',$samePinFinanceHook,10,2);
$samePinFinanceCounts=function() use($wpdb,$p,$samePinLessonId,&$samePinFinanceCalls):array{
    return array(
        'snapshots'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d",$samePinLessonId)),
        'commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d",$samePinLessonId)),
        'exceptions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d",$samePinLessonId)),
        'calls'=>$samePinFinanceCalls,
    );
};
$samePinSecondHook=function(int $caseId,int $outcomeId) use(&$samePinHookFired,&$samePinWinner,&$samePinFinanceAfterWinner,$samePinCaseId,$samePinOutcomeId,$intake,$samePinFinanceCounts):void{
    if($caseId!==$samePinCaseId||$outcomeId!==$samePinOutcomeId||$samePinHookFired)return;
    $samePinHookFired=true;
    $samePinWinner=$intake->settlePending($samePinCaseId);
    $samePinFinanceAfterWinner=$samePinFinanceCounts();
};
add_action('dzn_phase_2a2p_before_completion_check',$samePinSecondHook,10,2);
$samePinError=null;
try{
    $samePinFirst=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($samePinCaseId));
}catch(Throwable $error){
    $samePinError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_completion_check',$samePinSecondHook,10);
    remove_action('dzn_lesson_finance_orchestration_completed',$samePinFinanceHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($samePinHookFired===true&&is_array($samePinWinner)&&(string)($samePinWinner['state']??'')==='settled'&&empty($samePinWinner['requires_review']),'same-pin concurrent winner must settle the exact pinned outcome');
dzn_mas_assert($samePinError===null&&is_array($samePinFirst)&&(string)($samePinFirst['state']??'')==='settled'&&empty($samePinFirst['requires_review']),'first worker must report exact same-pin convergence, never requires_review');
$samePinCaseAfter=$caseFor($samePinLessonId,(int)$samePinOccurrence['version_id']);
$samePinEffective=$outcome($samePinLessonId);
dzn_mas_assert($samePinCaseAfter!==null&&(string)$samePinCaseAfter->state==='settled'&&$samePinEffective!==null&&(int)$samePinEffective->id===$samePinOutcomeId&&(string)$samePinEffective->outcome_code==='delivered'&&$outcomeCount($samePinLessonId)===1&&$lessonState($samePinLessonId)==='completed'&&$lifecycleEvents($samePinLessonId)===2,'same-pin concurrent convergence must preserve one delivered outcome and one completion');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$samePinCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$samePinCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='adjudicate' AND result_state='settlement_pending'",$samePinCaseId))===1,'same-pin concurrent convergence must append no duplicate settlement decision, settlement command or adjudication command');
dzn_mas_assert(is_array($samePinFinanceAfterWinner)&&$samePinFinanceCounts()===$samePinFinanceAfterWinner,'same-pin concurrent convergence must not run Finance capture again or append duplicate capture evidence');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands WHERE result_lesson_id=%d AND operation='complete'",$samePinLessonId))===1,'same-pin concurrent convergence must append no duplicate Lesson completion command');


// 5bm. A pending administrative pin published before finalization must not be displaced by a
// stale automatic recovery fallback; the original admin command remains finalizable.
[$fallbackRaceOccurrence,$fallbackRaceCase]=$pendingSettlementRaceFixture('automatic-fallback-preserves-admin-pin',500,$claimChain);
$fallbackRaceCaseId=(int)$fallbackRaceCase->id;
$fallbackRaceLessonId=(int)$fallbackRaceOccurrence['lesson_id'];
$fallbackAdminKey=dzn_mas_key('fallback-preserved-admin-pin');
$fallbackAutoHookFired=false;$fallbackAdminPaused=false;$fallbackAdminExpected=0;$fallbackAdminResult=null;$fallbackAfterPinDecisions=0;$fallbackAfterPinLatest=0;
$fallbackAdminInterrupt=function(int $caseId,int $outcomeId) use(&$fallbackAdminPaused,$fallbackRaceCaseId):void{
    if($caseId===$fallbackRaceCaseId){$fallbackAdminPaused=true;throw new RuntimeException('simulated_admin_pin_before_finalization');}
};
add_action('dzn_phase_2a2p_before_adjudication_finalization',$fallbackAdminInterrupt,10,2);
$fallbackAutoHook=function(int $caseId,int $lessonId) use(&$fallbackAutoHookFired,&$fallbackAdminExpected,&$fallbackAdminResult,&$fallbackAfterPinDecisions,&$fallbackAfterPinLatest,$fallbackRaceCaseId,$fallbackAdminKey,$intake,$wpdb,$p,$decisionCount):void{
    if($caseId!==$fallbackRaceCaseId||$fallbackAutoHookFired)return;
    $fallbackAutoHookFired=true;
    $previousUser=get_current_user_id();
    wp_set_current_user(1);
    try{
        $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$fallbackRaceCaseId));
        dzn_mas_assert($current!==null,'fallback pin race fixture must read current case version');
        $fallbackAdminExpected=(int)$current->case_version;
        try{
            $intake->adjudicate($fallbackRaceCaseId,array('adjudication'=>'review_required','expected_case_version'=>$fallbackAdminExpected),$fallbackAdminKey);
        }catch(Throwable $error){
            if(!($error instanceof RuntimeException&&$error->getMessage()==='simulated_admin_pin_before_finalization'))throw $error;
        }
        $fallbackAfterPinDecisions=$decisionCount($fallbackRaceCaseId);
        $fallbackAfterPinLatest=(int)$wpdb->get_var($wpdb->prepare("SELECT latest_decision_id FROM {$p}canonical_attendance_cases WHERE id=%d",$fallbackRaceCaseId));
    }finally{
        wp_set_current_user($previousUser);
    }
};
add_action('dzn_phase_2a2p_before_settlement_convergence',$fallbackAutoHook,10,2);
$fallbackAutoResult=null;$fallbackAutoError=null;
try{
    $fallbackAutoResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($fallbackRaceCaseId));
}catch(Throwable $error){
    $fallbackAutoError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_settlement_convergence',$fallbackAutoHook,10);
    remove_action('dzn_phase_2a2p_before_adjudication_finalization',$fallbackAdminInterrupt,10);
    wp_set_current_user(1);
}
dzn_mas_assert($fallbackAutoHookFired===true&&$fallbackAdminPaused===true,'fallback race must pause admin after pin publication before finalization while stale automatic recovery runs');
dzn_mas_assert($fallbackAutoError===null&&is_array($fallbackAutoResult)&&!empty($fallbackAutoResult['requires_review'])&&(string)($fallbackAutoResult['state']??'')==='settlement_pending','stale automatic recovery must return review while preserving the pending admin pin');
$fallbackPinnedCase=$caseFor($fallbackRaceLessonId,(int)$fallbackRaceOccurrence['version_id']);
$fallbackPinnedEffective=$outcome($fallbackRaceLessonId);
$fallbackPin=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_review_required' AND state_after='settlement_pending' LIMIT 1",$fallbackRaceCaseId));
$fallbackPinnedOutcomeId=$fallbackPin===null?0:(int)$fallbackPin->result_outcome_id;
dzn_mas_assert($fallbackPinnedCase!==null&&(string)$fallbackPinnedCase->state==='settlement_pending'&&$fallbackPin!==null&&(int)$fallbackPinnedCase->latest_decision_id===(int)$fallbackPin->id&&$fallbackPinnedEffective!==null&&(int)$fallbackPinnedEffective->id===$fallbackPinnedOutcomeId&&(string)$fallbackPinnedEffective->outcome_code==='review_required','stale automatic recovery must leave the published review outcome and exact admin pin as latest pending authority');
dzn_mas_assert($outcomeCount($fallbackRaceLessonId)===1&&$lessonState($fallbackRaceLessonId)==='authorised'&&$fallbackAfterPinLatest===(int)$fallbackPin->id&&$decisionCount($fallbackRaceCaseId)===$fallbackAfterPinDecisions&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='adjudicated'",$fallbackRaceCaseId))===0,'stale automatic recovery must not append an assessment, outcome, completion or final decision that displaces the pin');
$fallbackAdminResult=$intake->adjudicate($fallbackRaceCaseId,array('adjudication'=>'review_required','expected_case_version'=>$fallbackAdminExpected),$fallbackAdminKey);
dzn_mas_assert((string)($fallbackAdminResult['state']??'')==='adjudicated'&&!empty($fallbackAdminResult['idempotent'])&&$outcomeCount($fallbackRaceLessonId)===1&&(string)$outcome($fallbackRaceLessonId)->outcome_code==='review_required','the original admin review command must remain finalizable by exact replay after stale automatic recovery');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='admin_adjudication' AND state_after='adjudicated' AND decision_basis='administrative_review_required' AND result_outcome_id=%d",$fallbackRaceCaseId,$fallbackPinnedOutcomeId))===1,'resumed admin review finalization must link the exact original published outcome');

// 5bn. A different fresh pin B for the same delivered outcome must never be mistaken for the stale
// pin A caller's exact same-pin winner; the stale A caller appends no settlement evidence.
[$pinReuseOccurrence,$pinReuseCase]=$pendingSettlementRaceFixture('settlement-distinct-pin-same-outcome',500,$tieChain);
$pinReuseCaseId=(int)$pinReuseCase->id;
$pinReuseLessonId=(int)$pinReuseOccurrence['lesson_id'];
$pinReuseExpected=(int)$pinReuseCase->case_version;
$pinAKey=dzn_mas_key('settlement-pin-a');
$pinACaught=null;
$pinAInterrupt=function(int $caseId,int $lessonId,int $outcomeId) use($pinReuseCaseId):void{
    if($caseId===$pinReuseCaseId)throw new RuntimeException('simulated_pin_a_before_completion');
};
add_action('dzn_phase_2a2p_before_lesson_completion',$pinAInterrupt,10,3);
try{
    $intake->adjudicate($pinReuseCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$pinReuseExpected),$pinAKey);
}catch(Throwable $error){
    $pinACaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_lesson_completion',$pinAInterrupt,10);
    wp_set_current_user(1);
}
dzn_mas_assert($pinACaught instanceof RuntimeException&&$pinACaught->getMessage()==='simulated_pin_a_before_completion','distinct-pin fixture must interrupt pin A before completion');
$pinADecision=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' ORDER BY decision_sequence DESC,id DESC LIMIT 1",$pinReuseCaseId));
$pinAId=(int)($pinADecision->id??0);$pinAOutcomeId=(int)($pinADecision->result_outcome_id??0);
dzn_mas_assert($pinAId>0&&$pinAOutcomeId>0&&$lessonState($pinReuseLessonId)==='authorised','distinct-pin fixture must hold pending pin A with delivered outcome D and authorised Lesson');
$pinBResult=null;$pinBHookFired=false;$pinBSnapshot=null;
$pinBHook=function(int $caseId,int $outcomeId) use(&$pinBResult,&$pinBHookFired,&$pinBSnapshot,$pinReuseCaseId,$pinReuseLessonId,$pinAOutcomeId,$pinAKey,$intake,$wpdb,$p,$runSuffix,$outcomeCount):void{
    if($caseId!==$pinReuseCaseId||$pinBHookFired)return;
    $pinBHookFired=true;
    $previousUser=get_current_user_id();
    wp_set_current_user(1);
    try{
        $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$pinReuseCaseId));
        dzn_mas_assert($current!==null,'distinct-pin fixture must read current case version');
        $closed=$intake->adjudicate($pinReuseCaseId,array('adjudication'=>'record_no_change','expected_case_version'=>(int)$current->case_version),dzn_mas_key('pin-a-close-'.$runSuffix));
        dzn_mas_assert((string)($closed['state']??'')==='closed_no_change','distinct-pin fixture must close pin A disposition');
        $closedCurrent=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$pinReuseCaseId));
        dzn_mas_assert($closedCurrent!==null,'distinct-pin fixture must read closed case version');
        $pinBResult=$intake->adjudicate($pinReuseCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>(int)$closedCurrent->case_version),dzn_mas_key('settlement-pin-b-'.$runSuffix));
        dzn_mas_assert((string)($pinBResult['state']??'')==='settled','fresh pin B must settle the same delivered outcome');
        $pinBSnapshot=array(
            'case_version'=>(int)$wpdb->get_var($wpdb->prepare("SELECT case_version FROM {$p}canonical_attendance_cases WHERE id=%d",$pinReuseCaseId)),
            'decisions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d",$pinReuseCaseId)),
            'commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d",$pinReuseCaseId)),
            'settlement_decisions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$pinReuseCaseId)),
            'settlement_commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$pinReuseCaseId)),
            'finance_snapshots'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d",$pinReuseLessonId)),
            'finance_commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d",$pinReuseLessonId)),
            'outcomes'=>$outcomeCount($pinReuseLessonId),
        );
    }finally{
        wp_set_current_user($previousUser);
    }
};
add_action('dzn_phase_2a2p_before_completion_check',$pinBHook,10,2);
$pinAStaleResult=null;$pinAStaleError=null;
try{
    $pinAStaleResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($pinReuseCaseId));
}catch(Throwable $error){
    $pinAStaleError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_completion_check',$pinBHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($pinBHookFired===true&&is_array($pinBResult)&&is_array($pinBSnapshot)&&$pinBResult['state']==='settled','distinct-pin fixture must close pin A and settle fresh pin B for the same delivered outcome while stale A caller is paused');
dzn_mas_assert($pinAStaleError===null&&is_array($pinAStaleResult)&&(string)($pinAStaleResult['state']??'')==='settled'&&!empty($pinAStaleResult['requires_review'])&&empty($pinAStaleResult['already_settled']),'stale pin A caller must not report same-pin convergence after fresh pin B settled the same delivered outcome');
$pinAStaleAfter=array(
    'case_version'=>(int)$wpdb->get_var($wpdb->prepare("SELECT case_version FROM {$p}canonical_attendance_cases WHERE id=%d",$pinReuseCaseId)),
    'decisions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d",$pinReuseCaseId)),
    'commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d",$pinReuseCaseId)),
    'settlement_decisions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$pinReuseCaseId)),
    'settlement_commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$pinReuseCaseId)),
    'finance_snapshots'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d",$pinReuseLessonId)),
    'finance_commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_snapshot_commands WHERE lesson_id=%d",$pinReuseLessonId)),
    'outcomes'=>$outcomeCount($pinReuseLessonId),
);
dzn_mas_assert($pinAStaleAfter===$pinBSnapshot,'stale pin A caller must append no decision, command, settlement acknowledgement, Finance evidence or outcome after pin B settled');
$pinReuseLatest=(int)$wpdb->get_var($wpdb->prepare("SELECT latest_decision_id FROM {$p}canonical_attendance_cases WHERE id=%d",$pinReuseCaseId));
$pinReuseLatestRow=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE id=%d",$pinReuseLatest));
$pinReuseOutcomeId=$outcomeCount($pinReuseLessonId)===1&&$outcome($pinReuseLessonId)!==null?(int)$outcome($pinReuseLessonId)->id:0;
$pinReusePins=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' AND result_outcome_id=%d",$pinReuseCaseId,$pinAOutcomeId));
dzn_mas_assert($pinReuseLatestRow!==null&&(string)$pinReuseLatestRow->decision_kind==='admin_adjudication'&&(string)$pinReuseLatestRow->state_after==='settled'&&(int)$pinReuseLatestRow->result_outcome_id===$pinAOutcomeId,'fresh pin B final settlement must remain latest and linked to the exact delivered outcome');
dzn_mas_assert($pinReuseOutcomeId===$pinAOutcomeId&&$pinReusePins===2&&$pinAStaleAfter['settlement_decisions']===0&&$pinAStaleAfter['settlement_commands']===0,'distinct pins A and B share the exact delivered outcome but stale A must append no settlement evidence');


// 5bo. An automatic acknowledgement must bind to its attempted automatic assessment. If an
// administrator publishes a newer same-outcome pin before the acknowledgement lock, the stale
// automatic caller must refuse, append no settlement evidence, and leave the pin finalizable.
[$autoPinRaceOccurrence,$autoPinRaceCase]=$pendingSettlementRaceFixture('automatic-ack-new-admin-pin-same-outcome',500,$claimChain);
$autoPinRaceCaseId=(int)$autoPinRaceCase->id;
$autoPinRaceLessonId=(int)$autoPinRaceOccurrence['lesson_id'];
$autoPinRaceAdminKey=dzn_mas_key('auto-ack-admin-pin');
$autoPinRaceAdminExpected=0;
$autoPinRaceHookFired=false;$autoPinRacePinId=0;$autoPinRacePinOutcome=0;$autoPinRaceDecisionsAfterPin=0;$autoPinRaceCommandsAfterPin=0;
$autoPinRaceInterrupt=function(int $caseId,int $outcomeId) use($autoPinRaceCaseId):void{
    if($caseId===$autoPinRaceCaseId)throw new RuntimeException('simulated_admin_pin_before_auto_ack_finalization');
};
$autoPinRaceHook=function(int $caseId,int $outcomeId) use(&$autoPinRaceHookFired,&$autoPinRaceAdminExpected,&$autoPinRacePinId,&$autoPinRacePinOutcome,&$autoPinRaceDecisionsAfterPin,&$autoPinRaceCommandsAfterPin,$autoPinRaceCaseId,$autoPinRaceAdminKey,$autoPinRaceInterrupt,$intake,$wpdb,$p,$decisionCount):void{
    if($caseId!==$autoPinRaceCaseId||$autoPinRaceHookFired)return;
    $autoPinRaceHookFired=true;
    $previousUser=get_current_user_id();
    wp_set_current_user(1);
    try{
        $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$autoPinRaceCaseId));
        dzn_mas_assert($current!==null,'auto-ack pin race fixture must read current case version');
        $autoPinRaceAdminExpected=(int)$current->case_version;
        add_action('dzn_phase_2a2p_before_adjudication_finalization',$autoPinRaceInterrupt,10,2);
        try{
            $intake->adjudicate($autoPinRaceCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$autoPinRaceAdminExpected),$autoPinRaceAdminKey);
        }catch(Throwable $error){
            if(!($error instanceof RuntimeException&&$error->getMessage()==='simulated_admin_pin_before_auto_ack_finalization'))throw $error;
        }finally{
            remove_action('dzn_phase_2a2p_before_adjudication_finalization',$autoPinRaceInterrupt,10);
        }
        $pinRow=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' ORDER BY decision_sequence DESC,id DESC LIMIT 1",$autoPinRaceCaseId));
        dzn_mas_assert($pinRow!==null,'auto-ack pin race must publish an administrative settlement pin');
        $autoPinRacePinId=(int)$pinRow->id;
        $autoPinRacePinOutcome=(int)$pinRow->result_outcome_id;
        $autoPinRaceDecisionsAfterPin=$decisionCount($autoPinRaceCaseId);
        $autoPinRaceCommandsAfterPin=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d",$autoPinRaceCaseId));
    }finally{
        wp_set_current_user($previousUser);
    }
};
add_action('dzn_phase_2a2p_before_settlement_acknowledgement',$autoPinRaceHook,10,2);
$autoPinRaceResult=null;$autoPinRaceError=null;
try{
    $autoPinRaceResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($autoPinRaceCaseId));
}catch(Throwable $error){
    $autoPinRaceError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_settlement_acknowledgement',$autoPinRaceHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($autoPinRaceHookFired===true&&$autoPinRacePinId>0&&$autoPinRacePinOutcome>0&&$autoPinRaceDecisionsAfterPin>0,'auto-ack pin race must publish a newer same-outcome administrative pin while automatic acknowledgement is paused');
dzn_mas_assert($autoPinRaceError===null&&is_array($autoPinRaceResult)&&(string)($autoPinRaceResult['state']??'')==='settlement_pending'&&!empty($autoPinRaceResult['requires_review'])&&empty($autoPinRaceResult['already_settled'])&&empty($autoPinRaceResult['settlement']),'stale automatic acknowledgement must refuse and report review while preserving the newer administrative pin');
$autoPinRaceCaseAfter=$caseFor($autoPinRaceLessonId,(int)$autoPinRaceOccurrence['version_id']);
$autoPinRaceEffective=$outcome($autoPinRaceLessonId);
dzn_mas_assert($autoPinRaceCaseAfter!==null&&(string)$autoPinRaceCaseAfter->state==='settlement_pending'&&(int)$autoPinRaceCaseAfter->latest_decision_id===$autoPinRacePinId&&$autoPinRaceEffective!==null&&(int)$autoPinRaceEffective->id===$autoPinRacePinOutcome&&(string)$autoPinRaceEffective->outcome_code==='delivered','stale automatic acknowledgement must leave the exact administrative pin as latest pending authority');
dzn_mas_assert($decisionCount($autoPinRaceCaseId)===$autoPinRaceDecisionsAfterPin&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d",$autoPinRaceCaseId))===$autoPinRaceCommandsAfterPin&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$autoPinRaceCaseId))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$autoPinRaceCaseId))===0,'stale automatic acknowledgement must append no decision, command or settlement evidence against the newer pin');
$autoPinRaceAdminResult=$intake->adjudicate($autoPinRaceCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$autoPinRaceAdminExpected),$autoPinRaceAdminKey);
dzn_mas_assert((string)($autoPinRaceAdminResult['state']??'')==='settled'&&!empty($autoPinRaceAdminResult['idempotent'])&&(int)($autoPinRaceAdminResult['pin_decision_id']??0)===$autoPinRacePinId,'the original administrative pin command must remain finalizable by exact replay after stale automatic refusal');
$autoPinRaceFinalCase=$caseFor($autoPinRaceLessonId,(int)$autoPinRaceOccurrence['version_id']);
$autoPinRaceLatest=$autoPinRaceFinalCase===null?null:$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE id=%d",(int)$autoPinRaceFinalCase->latest_decision_id));
dzn_mas_assert($autoPinRaceFinalCase!==null&&(string)$autoPinRaceFinalCase->state==='settled'&&$autoPinRaceLatest!==null&&(string)$autoPinRaceLatest->decision_kind==='admin_adjudication'&&(string)$autoPinRaceLatest->state_after==='settled'&&(string)$autoPinRaceLatest->decision_basis==='administrative_settle_delivered'&&(int)$autoPinRaceLatest->result_outcome_id===$autoPinRacePinOutcome,'original administrative reconciliation must finalize its exact published outcome');
dzn_mas_assert($outcomeCount($autoPinRaceLessonId)===1&&$lessonState($autoPinRaceLessonId)==='completed'&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$autoPinRaceCaseId))===0,'administrative replay must preserve the single delivered outcome and completion without automatic settlement evidence');

// 5bp. Pin A that already completed the Lesson and paused before acknowledgement must not report
// convergence or append evidence after pin B replaces it, reuses the exact delivered outcome and
// commits its own settlement command; exact pin identity remains binding.
[$pinReplaceOccurrence,$pinReplaceCase]=$pendingSettlementRaceFixture('settlement-ack-pin-replaced-by-settled-pin-b',500,$tieChain);
$pinReplaceCaseId=(int)$pinReplaceCase->id;
$pinReplaceLessonId=(int)$pinReplaceOccurrence['lesson_id'];
$pinReplaceInitialExpected=(int)$pinReplaceCase->case_version;
$pinReplaceAKey=dzn_mas_key('pin-replace-a');
$pinReplaceAInterrupt=function(int $caseId,int $outcomeId) use($pinReplaceCaseId):void{
    if($caseId===$pinReplaceCaseId)throw new RuntimeException('simulated_pin_a_before_finalization');
};
add_action('dzn_phase_2a2p_before_adjudication_finalization',$pinReplaceAInterrupt,10,2);
$pinReplaceACaught=null;
try{
    $intake->adjudicate($pinReplaceCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$pinReplaceInitialExpected),$pinReplaceAKey);
}catch(Throwable $error){
    $pinReplaceACaught=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_adjudication_finalization',$pinReplaceAInterrupt,10);
    wp_set_current_user(1);
}
dzn_mas_assert($pinReplaceACaught instanceof RuntimeException&&$pinReplaceACaught->getMessage()==='simulated_pin_a_before_finalization','pin replacement fixture must pause pin A after completion before finalization');
$pinReplaceAPin=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' ORDER BY decision_sequence DESC,id DESC LIMIT 1",$pinReplaceCaseId));
$pinReplaceAPinId=(int)($pinReplaceAPin->id??0);
$pinReplaceOutcomeId=(int)($pinReplaceAPin->result_outcome_id??0);
dzn_mas_assert($pinReplaceAPinId>0&&$pinReplaceOutcomeId>0&&$lessonState($pinReplaceLessonId)==='completed'&&$outcomeCount($pinReplaceLessonId)===1,'pin A fixture must hold a pending administrative pin for one completed delivered outcome');
$pinReplaceHookFired=false;$pinReplaceBResult=null;$pinReplaceBSnapshot=null;$pinReplaceBExpected=0;
$pinReplaceBKey=dzn_mas_key('pin-replace-b');
$pinReplaceCloseKey=dzn_mas_key('pin-replace-close-a');
$pinReplaceBInterrupt=function(int $caseId,int $outcomeId) use($pinReplaceCaseId):void{
    if($caseId===$pinReplaceCaseId)throw new RuntimeException('simulated_pin_b_before_finalization');
};
$pinReplaceAckHook=function(int $caseId,int $outcomeId) use(&$pinReplaceHookFired,&$pinReplaceBResult,&$pinReplaceBSnapshot,&$pinReplaceBExpected,&$pinReplaceBInterrupt,$pinReplaceCaseId,$pinReplaceLessonId,$pinReplaceOutcomeId,$pinReplaceBKey,$pinReplaceCloseKey,$intake,$wpdb,$p):void{
    if($caseId!==$pinReplaceCaseId||$pinReplaceHookFired)return;
    $pinReplaceHookFired=true;
    $previousUser=get_current_user_id();
    wp_set_current_user(1);
    try{
        $current=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$pinReplaceCaseId));
        dzn_mas_assert($current!==null,'pin replacement fixture must read current case version');
        $closed=$intake->adjudicate($pinReplaceCaseId,array('adjudication'=>'record_no_change','expected_case_version'=>(int)$current->case_version),$pinReplaceCloseKey);
        dzn_mas_assert((string)($closed['state']??'')==='closed_no_change','pin replacement fixture must close pin A disposition');
        $closedRow=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",$pinReplaceCaseId));
        dzn_mas_assert($closedRow!==null,'pin replacement fixture must read closed case version');
        $pinReplaceBExpected=(int)$closedRow->case_version;
        add_action('dzn_phase_2a2p_before_adjudication_finalization',$pinReplaceBInterrupt,10,2);
        try{
            $intake->adjudicate($pinReplaceCaseId,array('adjudication'=>'settle_delivered','expected_case_version'=>$pinReplaceBExpected),$pinReplaceBKey);
        }catch(Throwable $error){
            if(!($error instanceof RuntimeException&&$error->getMessage()==='simulated_pin_b_before_finalization'))throw $error;
        }finally{
            remove_action('dzn_phase_2a2p_before_adjudication_finalization',$pinReplaceBInterrupt,10);
        }
        $pinB=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' ORDER BY decision_sequence DESC,id DESC LIMIT 1",$pinReplaceCaseId));
        dzn_mas_assert($pinB!==null&&(int)$pinB->result_outcome_id===$pinReplaceOutcomeId,'fresh pin B must reuse the exact delivered outcome');
        $pinReplaceBResult=$intake->settlePending($pinReplaceCaseId);
        dzn_mas_assert(is_array($pinReplaceBResult)&&(string)($pinReplaceBResult['state']??'')==='settled'&&empty($pinReplaceBResult['requires_review']),'fresh pin B must settle and commit its own settlement acknowledgement');
        $pinReplaceBSnapshot=array(
            'case_version'=>(int)$wpdb->get_var($wpdb->prepare("SELECT case_version FROM {$p}canonical_attendance_cases WHERE id=%d",$pinReplaceCaseId)),
            'decisions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d",$pinReplaceCaseId)),
            'commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d",$pinReplaceCaseId)),
            'settlement_decisions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$pinReplaceCaseId)),
            'settlement_commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$pinReplaceCaseId)),
            'outcomes'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",$pinReplaceLessonId)),
        );
    }finally{
        wp_set_current_user($previousUser);
    }
};
add_action('dzn_phase_2a2p_before_settlement_acknowledgement',$pinReplaceAckHook,10,2);
$pinReplaceStaleResult=null;$pinReplaceStaleError=null;
try{
    $pinReplaceStaleResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($pinReplaceCaseId));
}catch(Throwable $error){
    $pinReplaceStaleError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_settlement_acknowledgement',$pinReplaceAckHook,10);
    wp_set_current_user(1);
}
dzn_mas_assert($pinReplaceHookFired===true&&is_array($pinReplaceBResult)&&is_array($pinReplaceBSnapshot)&&$pinReplaceBSnapshot['settlement_decisions']===1&&$pinReplaceBSnapshot['settlement_commands']===1,'pin replacement fixture must settle fresh pin B for the same delivered outcome and commit its settlement command while stale pin A is paused');
dzn_mas_assert($pinReplaceStaleError===null&&is_array($pinReplaceStaleResult)&&(string)($pinReplaceStaleResult['state']??'')==='settled'&&!empty($pinReplaceStaleResult['requires_review'])&&empty($pinReplaceStaleResult['already_settled'])&&empty($pinReplaceStaleResult['settlement']),'stale pin A acknowledgement must refuse without reporting pin B convergence or settling');
$pinReplaceAfterA=array(
    'case_version'=>(int)$wpdb->get_var($wpdb->prepare("SELECT case_version FROM {$p}canonical_attendance_cases WHERE id=%d",$pinReplaceCaseId)),
    'decisions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d",$pinReplaceCaseId)),
    'commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d",$pinReplaceCaseId)),
    'settlement_decisions'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$pinReplaceCaseId)),
    'settlement_commands'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$pinReplaceCaseId)),
    'outcomes'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",$pinReplaceLessonId)),
);
dzn_mas_assert($pinReplaceAfterA===$pinReplaceBSnapshot,'stale pin A acknowledgement must append no decision, command, settlement evidence or outcome after pin B settled');
$pinReplaceFinalCase=$caseFor($pinReplaceLessonId,(int)$pinReplaceOccurrence['version_id']);
$pinReplaceLatest=$pinReplaceFinalCase===null?null:$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE id=%d",(int)$pinReplaceFinalCase->latest_decision_id));
$pinReplacePinB=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' ORDER BY decision_sequence DESC,id DESC LIMIT 1",$pinReplaceCaseId));
dzn_mas_assert($pinReplaceLatest!==null&&$pinReplacePinB!==null&&(string)$pinReplaceLatest->decision_kind==='settlement_completed'&&(string)$pinReplaceLatest->state_after==='settled'&&(int)$pinReplaceLatest->result_outcome_id===$pinReplaceOutcomeId&&(int)$pinReplaceLatest->decision_sequence===(int)$pinReplacePinB->decision_sequence+1,'fresh pin B settlement must remain the exact latest recorded winner for the reused delivered outcome');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_requested' AND decision_basis='administrative_settle_delivered' AND result_outcome_id=%d",$pinReplaceCaseId,$pinReplaceOutcomeId))===2&&$outcomeCount($pinReplaceLessonId)===1&&$lessonState($pinReplaceLessonId)==='completed','distinct pins A and B must share the exact delivered outcome without stale pin A convergence');


// 5bq/5br/5bs/5bt. Two automatic workers that both pass the gate before any delivery publication
// must converge on the exact attempted assessment: first publication (5bq/5br) and correction of an
// existing review_required predecessor (5bs/5bt), resuming the loser both after publication before
// completion and after acknowledgement. Each race must produce the expected outcomes, one completion
// and one acknowledgement with no replacement assessment.
foreach(array(
    'after_publish'=>array('chain'=>$meetChain,'release'=>'completion','predecessor'=>false),
    'after_ack'=>array('chain'=>$claimChain,'release'=>'ack','predecessor'=>false),
    'review_before_completion'=>array('chain'=>$tieChain,'release'=>'completion','predecessor'=>true),
    'review_after_ack'=>array('chain'=>$recoveryChain,'release'=>'ack','predecessor'=>true),
) as $autoRaceMode=>$autoRaceConfig){
    $autoRaceChain=$autoRaceConfig['chain'];$autoRaceHasPredecessor=$autoRaceConfig['predecessor'];$autoRaceReleaseAtCompletion=$autoRaceConfig['release']==='completion';
    [$autoRaceOccurrence,$autoRaceCase]=$pendingSettlementRaceFixture('automatic-same-assessment-race-'.$autoRaceMode,500,$autoRaceChain);
    $autoRaceCaseId=(int)$autoRaceCase->id;
    $autoRaceLessonId=(int)$autoRaceOccurrence['lesson_id'];
    $autoRaceVersionId=(int)$autoRaceOccurrence['version_id'];
    $autoRaceInitialDecisionId=(int)$autoRaceCase->latest_decision_id;
    $autoRaceAssessmentBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment'",$autoRaceCaseId));
    $autoRaceInitialRow=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE id=%d",$autoRaceInitialDecisionId));
    dzn_mas_assert($autoRaceInitialDecisionId>0&&$autoRaceAssessmentBefore>=1&&$autoRaceInitialRow!==null&&(string)$autoRaceInitialRow->decision_kind==='assessment'&&(string)$autoRaceInitialRow->state_after==='settlement_pending','automatic same-assessment race fixture must begin from an eligible pending assessment ('.$autoRaceMode.')');
    $autoRacePredecessorId=0;
    if($autoRaceHasPredecessor){
        $delivery->record($autoRaceLessonId,'authorised',array(
            'outcome_code'=>'review_required','reason_code'=>'synthetic_automatic_review_predecessor',
            'evidence_channel'=>'authenticated_platform','evidence_reference'=>'auto-race-review-predecessor-'.$autoRaceMode.'-'.$runSuffix,
            'evidence_at'=>gmdate('Y-m-d H:i:s'),
        ),dzn_mas_key('auto-race-predecessor-'.$autoRaceMode));
        $autoRacePredecessor=$outcome($autoRaceLessonId);
        dzn_mas_assert($autoRacePredecessor!==null&&(int)$autoRacePredecessor->id>0&&(string)$autoRacePredecessor->outcome_code==='review_required'&&$outcomeCount($autoRaceLessonId)===1&&$lessonState($autoRaceLessonId)==='authorised','automatic same-assessment correction fixture must hold one review_required predecessor on an authorised Lesson ('.$autoRaceMode.')');
        $autoRacePredecessorId=(int)$autoRacePredecessor->id;
    }
    $autoRaceDir=sys_get_temp_dir().'/dzn-settlement-automatic-race-'.substr($runSuffix,0,8).'-'.getmypid().'-'.$autoRaceMode;
    @mkdir($autoRaceDir,0700,true);
    $autoRaceBarrier=$autoRaceDir.'/barrier';$autoRaceRelease=$autoRaceDir.'/release';$autoRaceDone=$autoRaceDir.'/done';
    $autoRaceEnv=getenv();$autoRaceEnv=is_array($autoRaceEnv)?$autoRaceEnv:array();
    $autoRaceEnv['DZN_SETTLEMENT_AUTOMATIC_RACE']='worker';
    $autoRaceEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
    $autoRaceEnv['DZN_SETTLEMENT_AUTOMATIC_CASE']=(string)$autoRaceCaseId;
    $autoRaceEnv['DZN_SETTLEMENT_AUTOMATIC_BARRIER']=$autoRaceBarrier;
    $autoRaceEnv['DZN_SETTLEMENT_AUTOMATIC_RELEASE']=$autoRaceRelease;
    $autoRaceEnv['DZN_SETTLEMENT_AUTOMATIC_DONE']=$autoRaceDone;
    $autoRaceEnv['PATH']=(string)getenv('PATH');
    $autoRaceEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
    $autoRaceParentConnection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
    $autoRaceDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
    $autoRaceChild=null;$autoRaceChildPipes=array();$autoRaceChildOut='';$autoRaceChildErr='';$autoRaceChildExit=-1;
    $autoRaceParentHookFired=false;$autoRaceBarrierReached=false;$autoRaceReleaserFired=false;
    $autoRaceParentConvergenceHook=function(int $caseId,int $lessonId) use(&$autoRaceChild,&$autoRaceChildPipes,&$autoRaceParentHookFired,&$autoRaceBarrierReached,$autoRaceCaseId,$autoRaceEnv,$autoRaceBarrier):void{
        if($caseId!==$autoRaceCaseId||$autoRaceParentHookFired)return;
        $autoRaceParentHookFired=true;
        $autoRaceChild=proc_open(array(PHP_BINARY,__DIR__.'/meet-settlement-automatic-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$autoRaceChildPipes,null,$autoRaceEnv);
        if(is_resource($autoRaceChild))fclose($autoRaceChildPipes[0]);
        $deadline=microtime(true)+15.0;
        while(is_resource($autoRaceChild)&&!is_file($autoRaceBarrier)&&microtime(true)<$deadline)usleep(25000);
        $autoRaceBarrierReached=is_file($autoRaceBarrier);
    };
    add_action('dzn_phase_2a2p_before_settlement_convergence',$autoRaceParentConvergenceHook,10,2);
    $autoRaceCompletionHook=null;
    if($autoRaceReleaseAtCompletion){
        $autoRaceCompletionHook=function(int $caseId,int $outcomeId) use(&$autoRaceReleaserFired,$autoRaceCaseId,$autoRaceRelease,$autoRaceDone):void{
            if($caseId!==$autoRaceCaseId||$autoRaceReleaserFired)return;
            $autoRaceReleaserFired=true;
            file_put_contents($autoRaceRelease,'1');
            $deadline=microtime(true)+15.0;
            while(!is_file($autoRaceDone)&&microtime(true)<$deadline)usleep(25000);
        };
        add_action('dzn_phase_2a2p_before_completion_check',$autoRaceCompletionHook,10,2);
    }
    $autoRaceParentResult=null;$autoRaceParentError=null;
    try{
        $autoRaceParentResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($autoRaceCaseId));
    }catch(Throwable $error){
        $autoRaceParentError=$error;
    }finally{
        remove_action('dzn_phase_2a2p_before_settlement_convergence',$autoRaceParentConvergenceHook,10);
        if($autoRaceCompletionHook!==null)remove_action('dzn_phase_2a2p_before_completion_check',$autoRaceCompletionHook,10);
    }
    if(!$autoRaceReleaseAtCompletion){
        file_put_contents($autoRaceRelease,'1');
        $deadline=microtime(true)+15.0;
        while(!is_file($autoRaceDone)&&microtime(true)<$deadline)usleep(25000);
    }
    if(is_array($autoRaceChildPipes)){
        if(isset($autoRaceChildPipes[1])&&is_resource($autoRaceChildPipes[1]))$autoRaceChildOut=(string)stream_get_contents($autoRaceChildPipes[1]);
        if(isset($autoRaceChildPipes[2])&&is_resource($autoRaceChildPipes[2]))$autoRaceChildErr=(string)stream_get_contents($autoRaceChildPipes[2]);
        foreach($autoRaceChildPipes as$pipe)if(is_resource($pipe))fclose($pipe);
    }
    if(is_resource($autoRaceChild))$autoRaceChildExit=proc_close($autoRaceChild);
    $autoRaceDecoded=json_decode($autoRaceChildOut,true);
    dzn_mas_assert($autoRaceParentHookFired===true&&$autoRaceBarrierReached===true&&is_file($autoRaceRelease)&&is_file($autoRaceDone),'both automatic workers must pass the gate before publication and resume the loser ('.$autoRaceMode.')');
    dzn_mas_assert($autoRaceParentError===null&&is_array($autoRaceParentResult)&&(string)($autoRaceParentResult['state']??'')==='settled'&&empty($autoRaceParentResult['requires_review'])&&empty($autoRaceParentResult['already_settled']),'winner automatic settlement must complete without false review ('.$autoRaceMode.'): '.($autoRaceParentError?$autoRaceParentError->getMessage():'no-error'));
    dzn_mas_assert($autoRaceChildExit===0&&is_array($autoRaceDecoded)&&($autoRaceDecoded['ok']??false)===true&&($autoRaceDecoded['gate_passed']??false)===true&&($autoRaceDecoded['state']??'')==='settled'&&empty($autoRaceDecoded['requires_review'])&&empty($autoRaceDecoded['already_settled']),'loser automatic settlement must converge on the exact same-assessment winner without false review ('.$autoRaceMode.'): '.wp_json_encode(array('exit'=>$autoRaceChildExit,'stdout'=>$autoRaceChildOut,'stderr'=>$autoRaceChildErr)));
    dzn_mas_assert((int)($autoRaceDecoded['connection_id']??0)>0&&(int)$autoRaceDecoded['connection_id']!==$autoRaceParentConnection&&(string)($autoRaceDecoded['database']??'')===$autoRaceDatabase,'automatic same-assessment race must use a second database connection ('.$autoRaceMode.')');
    $autoRaceCaseAfter=$caseFor($autoRaceLessonId,$autoRaceVersionId);
    $autoRaceOutcome=$outcome($autoRaceLessonId);
    $autoRaceLatest=$autoRaceCaseAfter===null?null:$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE id=%d",(int)$autoRaceCaseAfter->latest_decision_id));
    $autoRaceExpectedOutcomes=$autoRaceHasPredecessor?2:1;
    dzn_mas_assert($autoRaceCaseAfter!==null&&(string)$autoRaceCaseAfter->state==='settled'&&$autoRaceOutcome!==null&&(string)$autoRaceOutcome->outcome_code==='delivered'&&$outcomeCount($autoRaceLessonId)===$autoRaceExpectedOutcomes&&$lessonState($autoRaceLessonId)==='completed','automatic same-assessment race must preserve the exact expected outcomes and completion ('.$autoRaceMode.')');
    if($autoRaceHasPredecessor){
        $autoRacePredecessorRow=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_delivery_outcomes WHERE id=%d",$autoRacePredecessorId));
        dzn_mas_assert($autoRacePredecessorRow!==null&&(string)$autoRacePredecessorRow->outcome_code==='review_required'&&($autoRacePredecessorRow->applicable_slot??null)===null&&(int)($autoRacePredecessorRow->superseded_by_outcome_id??0)===(int)$autoRaceOutcome->id,'automatic correction race must supersede only the exact review_required predecessor with the delivered winner ('.$autoRaceMode.')');
        dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_commands WHERE lesson_id=%d AND operation='correct_outcome' AND supersedes_outcome_id=%d AND result_outcome_id=%d",$autoRaceLessonId,$autoRacePredecessorId,(int)$autoRaceOutcome->id))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_commands WHERE lesson_id=%d AND operation='record_outcome' AND outcome_code='delivered'",$autoRaceLessonId))===0,'automatic correction race must record one exact correct_outcome winner command and no first-publication delivered command ('.$autoRaceMode.')');
    }else{
        dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_commands WHERE lesson_id=%d AND operation='record_outcome' AND outcome_code='delivered'",$autoRaceLessonId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_commands WHERE lesson_id=%d AND operation='correct_outcome'",$autoRaceLessonId))===0,'automatic same-assessment race must record one delivered outcome command ('.$autoRaceMode.')');
    }
    dzn_mas_assert($autoRaceLatest!==null&&(string)$autoRaceLatest->decision_kind==='settlement_completed'&&(string)$autoRaceLatest->state_after==='settled'&&(int)$autoRaceLatest->result_outcome_id===(int)$autoRaceOutcome->id&&(int)$autoRaceLatest->decision_sequence===(int)$autoRaceInitialRow->decision_sequence+1,'one exact settlement acknowledgement must immediately follow the attempted automatic assessment ('.$autoRaceMode.')');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment'",$autoRaceCaseId))===$autoRaceAssessmentBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$autoRaceCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$autoRaceCaseId))===1,'automatic same-assessment race must append no replacement assessment and exactly one settlement decision/command ('.$autoRaceMode.')');
    dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands WHERE result_lesson_id=%d AND operation='complete'",$autoRaceLessonId))===1&&$lifecycleEvents($autoRaceLessonId)===2,'automatic same-assessment race must append one completion command and lifecycle event ('.$autoRaceMode.')');
    dzn_mas_assert((int)($autoRaceParentResult['decision_id']??0)===(int)$autoRaceLatest->id&&(int)($autoRaceDecoded['decision_id']??0)===(int)$autoRaceLatest->id&&(int)($autoRaceDecoded['settlement_outcome_id']??0)===(int)$autoRaceOutcome->id,'both automatic workers must report the exact recorded settlement decision and outcome ('.$autoRaceMode.')');
    foreach((array)glob($autoRaceDir.'/*') as$file)if(is_file($file))@unlink($file);
    @rmdir($autoRaceDir);
}

// 5bu. Two automatic workers that both read an authorised Lesson before completion must converge
// through one exact completion command even when the loser submits after a UTC-second boundary.
[$boundaryOccurrence,$boundaryCase]=$pendingSettlementRaceFixture('automatic-completion-second-boundary',500,$lateReportChain);
$boundaryCaseId=(int)$boundaryCase->id;
$boundaryLessonId=(int)$boundaryOccurrence['lesson_id'];
$boundaryVersionId=(int)$boundaryOccurrence['version_id'];
$boundaryInitialDecisionId=(int)$boundaryCase->latest_decision_id;
$boundaryAssessmentBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment'",$boundaryCaseId));
$boundaryInitialRow=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE id=%d",$boundaryInitialDecisionId));
dzn_mas_assert($boundaryInitialDecisionId>0&&$boundaryAssessmentBefore>=1&&$boundaryInitialRow!==null&&(string)$boundaryInitialRow->decision_kind==='assessment'&&(string)$boundaryInitialRow->state_after==='settlement_pending','completion boundary race fixture must begin from an eligible pending assessment');
$boundaryDir=sys_get_temp_dir().'/dzn-settlement-automatic-boundary-'.substr($runSuffix,0,8).'-'.getmypid();
@mkdir($boundaryDir,0700,true);
$boundaryGateBarrier=$boundaryDir.'/gate';$boundaryGateRelease=$boundaryDir.'/gate-release';$boundaryDone=$boundaryDir.'/done';
$boundaryCompletionBarrier=$boundaryDir.'/completion';$boundaryCompletionRelease=$boundaryDir.'/completion-release';
$boundaryEnv=getenv();$boundaryEnv=is_array($boundaryEnv)?$boundaryEnv:array();
$boundaryEnv['DZN_SETTLEMENT_AUTOMATIC_RACE']='worker';
$boundaryEnv['DZN_SETTLEMENT_AUTOMATIC_MODE']='completion';
$boundaryEnv['DZN_WP_ROOT']=rtrim(ABSPATH,'/');
$boundaryEnv['DZN_SETTLEMENT_AUTOMATIC_CASE']=(string)$boundaryCaseId;
$boundaryEnv['DZN_SETTLEMENT_AUTOMATIC_BARRIER']=$boundaryGateBarrier;
$boundaryEnv['DZN_SETTLEMENT_AUTOMATIC_RELEASE']=$boundaryGateRelease;
$boundaryEnv['DZN_SETTLEMENT_AUTOMATIC_COMPLETION_BARRIER']=$boundaryCompletionBarrier;
$boundaryEnv['DZN_SETTLEMENT_AUTOMATIC_COMPLETION_RELEASE']=$boundaryCompletionRelease;
$boundaryEnv['DZN_SETTLEMENT_AUTOMATIC_DONE']=$boundaryDone;
$boundaryEnv['PATH']=(string)getenv('PATH');
$boundaryEnv['WP_ENVIRONMENT_TYPE']=getenv('WP_ENVIRONMENT_TYPE')!==false?(string)getenv('WP_ENVIRONMENT_TYPE'):'local';
$boundaryParentConnection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
$boundaryDatabase=(string)$wpdb->get_var('SELECT DATABASE()');
$boundaryChild=null;$boundaryChildPipes=array();$boundaryChildOut='';$boundaryChildErr='';$boundaryChildExit=-1;
$boundaryParentConvergenceFired=false;$boundaryGateReached=false;$boundaryGateReleased=false;$boundaryParentCompletionRead=false;$boundaryCompletionReached=false;$boundaryParentLessonHookFired=false;
$boundaryConvergenceHook=function(int $caseId,int $lessonId) use(&$boundaryChild,&$boundaryChildPipes,&$boundaryParentConvergenceFired,&$boundaryGateReached,$boundaryCaseId,$boundaryEnv,$boundaryGateBarrier):void{
    if($caseId!==$boundaryCaseId||$boundaryParentConvergenceFired)return;
    $boundaryParentConvergenceFired=true;
    $boundaryChild=proc_open(array(PHP_BINARY,__DIR__.'/meet-settlement-automatic-race-helper.php'),array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$boundaryChildPipes,null,$boundaryEnv);
    if(is_resource($boundaryChild))fclose($boundaryChildPipes[0]);
    $deadline=microtime(true)+15.0;
    while(is_resource($boundaryChild)&&!is_file($boundaryGateBarrier)&&microtime(true)<$deadline)usleep(25000);
    $boundaryGateReached=is_file($boundaryGateBarrier);
};
add_action('dzn_phase_2a2p_before_settlement_convergence',$boundaryConvergenceHook,10,2);
$boundaryCompletionCheckHook=function(int $caseId,int $outcomeId) use(&$boundaryGateReleased,$boundaryCaseId,$boundaryGateRelease):void{
    if($caseId!==$boundaryCaseId||$boundaryGateReleased)return;
    $boundaryGateReleased=true;
    file_put_contents($boundaryGateRelease,'1');
};
add_action('dzn_phase_2a2p_before_completion_check',$boundaryCompletionCheckHook,10,2);
$boundaryLessonHook=function(int $caseId,int $lessonId,int $outcomeId) use(&$boundaryParentLessonHookFired,&$boundaryCompletionReached,$boundaryCaseId,$boundaryCompletionBarrier):void{
    if($caseId!==$boundaryCaseId||$boundaryParentLessonHookFired)return;
    $boundaryParentLessonHookFired=true;
    $deadline=microtime(true)+15.0;
    while(!is_file($boundaryCompletionBarrier)&&microtime(true)<$deadline)usleep(25000);
    $boundaryCompletionReached=is_file($boundaryCompletionBarrier);
};
add_action('dzn_phase_2a2p_before_lesson_completion',$boundaryLessonHook,10,3);
$boundaryParentResult=null;$boundaryParentError=null;
try{
    $boundaryParentResult=CanonicalAttendanceSettlementSystemActor::run(fn()=> $intake->settlePending($boundaryCaseId));
}catch(Throwable $error){
    $boundaryParentError=$error;
}finally{
    remove_action('dzn_phase_2a2p_before_settlement_convergence',$boundaryConvergenceHook,10);
    remove_action('dzn_phase_2a2p_before_completion_check',$boundaryCompletionCheckHook,10);
    remove_action('dzn_phase_2a2p_before_lesson_completion',$boundaryLessonHook,10);
}
$boundaryCompletionEvent=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d AND to_state='completed' ORDER BY id DESC LIMIT 1",$boundaryLessonId));
$boundaryParentSettledAt=gmdate('Y-m-d H:i:s');
$boundaryBoundaryDeadline=microtime(true)+5.0;
while(gmdate('Y-m-d H:i:s')<=$boundaryParentSettledAt&&microtime(true)<$boundaryBoundaryDeadline)usleep(50000);
file_put_contents($boundaryCompletionRelease,'1');
$boundaryWaitDeadline=microtime(true)+15.0;
while(!is_file($boundaryDone)&&microtime(true)<$boundaryWaitDeadline)usleep(25000);
if(is_array($boundaryChildPipes)){
    if(isset($boundaryChildPipes[1])&&is_resource($boundaryChildPipes[1]))$boundaryChildOut=(string)stream_get_contents($boundaryChildPipes[1]);
    if(isset($boundaryChildPipes[2])&&is_resource($boundaryChildPipes[2]))$boundaryChildErr=(string)stream_get_contents($boundaryChildPipes[2]);
    foreach($boundaryChildPipes as$pipe)if(is_resource($pipe))fclose($pipe);
}
if(is_resource($boundaryChild))$boundaryChildExit=proc_close($boundaryChild);
$boundaryDecoded=json_decode($boundaryChildOut,true);
dzn_mas_assert($boundaryParentConvergenceFired===true&&$boundaryGateReached===true&&$boundaryGateReleased===true&&$boundaryParentLessonHookFired===true&&$boundaryCompletionReached===true&&is_file($boundaryCompletionRelease)&&is_file($boundaryDone),'completion boundary race must prove both workers passed the gate, both read authorised before completion, and the loser resumed after the boundary');
dzn_mas_assert($boundaryParentError===null&&is_array($boundaryParentResult)&&(string)($boundaryParentResult['state']??'')==='settled'&&empty($boundaryParentResult['requires_review'])&&empty($boundaryParentResult['already_settled']),'completion boundary winner must settle without false review: '.($boundaryParentError?$boundaryParentError->getMessage():'no-error'));
dzn_mas_assert($boundaryChildExit===0&&is_array($boundaryDecoded)&&($boundaryDecoded['ok']??false)===true&&($boundaryDecoded['gate_passed']??false)===true&&($boundaryDecoded['completion_paused']??false)===true&&($boundaryDecoded['state']??'')==='settled'&&empty($boundaryDecoded['requires_review'])&&empty($boundaryDecoded['already_settled']),'completion boundary loser must converge across the UTC-second boundary without false review: '.wp_json_encode(array('exit'=>$boundaryChildExit,'stdout'=>$boundaryChildOut,'stderr'=>$boundaryChildErr)));
dzn_mas_assert((int)($boundaryDecoded['connection_id']??0)>0&&(int)$boundaryDecoded['connection_id']!==$boundaryParentConnection&&(string)($boundaryDecoded['database']??'')===$boundaryDatabase,'completion boundary race must use a second database connection');
$boundaryCaseAfter=$caseFor($boundaryLessonId,$boundaryVersionId);
$boundaryOutcome=$outcome($boundaryLessonId);
$boundaryLatest=$boundaryCaseAfter===null?null:$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_decisions WHERE id=%d",(int)$boundaryCaseAfter->latest_decision_id));
dzn_mas_assert($boundaryCaseAfter!==null&&(string)$boundaryCaseAfter->state==='settled'&&$boundaryOutcome!==null&&(string)$boundaryOutcome->outcome_code==='delivered'&&$outcomeCount($boundaryLessonId)===1&&$lessonState($boundaryLessonId)==='completed','completion boundary race must preserve one delivered outcome and completion');
dzn_mas_assert($boundaryCompletionEvent!==null&&(string)$boundaryCompletionEvent->occurred_at===(string)$boundaryOutcome->recorded_at,'completion evidence time must derive from the durable shared delivered outcome recorded_at');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands WHERE result_lesson_id=%d AND operation='complete'",$boundaryLessonId))===1&&$lifecycleEvents($boundaryLessonId)===2,'completion boundary race must append exactly one completion command and lifecycle event');
dzn_mas_assert($boundaryLatest!==null&&(string)$boundaryLatest->decision_kind==='settlement_completed'&&(string)$boundaryLatest->state_after==='settled'&&(int)$boundaryLatest->result_outcome_id===(int)$boundaryOutcome->id&&(int)$boundaryLatest->decision_sequence===(int)$boundaryInitialRow->decision_sequence+1,'completion boundary race must record one exact settlement acknowledgement after the assessment');
dzn_mas_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment'",$boundaryCaseId))===$boundaryAssessmentBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='settlement_completed'",$boundaryCaseId))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_commands WHERE case_id=%d AND operation='settlement_completed'",$boundaryCaseId))===1,'completion boundary race must append no replacement assessment and exactly one settlement decision/command');
dzn_mas_assert((int)($boundaryParentResult['decision_id']??0)===(int)$boundaryLatest->id&&(int)($boundaryDecoded['decision_id']??0)===(int)$boundaryLatest->id&&(int)($boundaryDecoded['settlement_outcome_id']??0)===(int)$boundaryOutcome->id,'completion boundary race must return the exact recorded settlement decision and outcome to both workers');
foreach((array)glob($boundaryDir.'/*') as$file)if(is_file($file))@unlink($file);
@rmdir($boundaryDir);

echo "Meet attendance settlement runtime passed\n";
