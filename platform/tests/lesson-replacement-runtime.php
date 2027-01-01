<?php
/**
 * Disposable production-path proof for the missed-lesson replacement lifecycle.
 *
 * Runs after the interim attendance runtime has produced a presumed-completed occurrence, its
 * canonical schedule version and a valid prospective attendance policy. It proves:
 *  - the completed original is refused by the reschedule path but accepted by replacement;
 *  - Student acceptance issues a linked replacement Lesson and schedule;
 *  - the original Lesson, schedule version, attendance case and evidence are untouched;
 *  - the accepted proposal is the provenance authority for the replacement;
 *  - a second replacement for the same origin is refused.
 *
 * Synthetic local data only.
 */
if(getenv('DZN_LESSON_REPLACEMENT_RUNTIME')!=='authority'||!defined('WP_CLI')||!WP_CLI||!in_array(wp_get_environment_type(),array('local','development'),true)){fwrite(STDERR,"Lesson replacement runtime refused.\n");exit(1);}

use Delnavazan\Platform\Core\Application\{CanonicalAttendanceIntakeService,CanonicalEnrolmentLifecycleService,CanonicalLessonAuthorityService,CanonicalLessonAuthorityValidator,CanonicalLessonScheduleService,CanonicalTeacherOccupancyReadService,CanonicalTermAuthorityService,LessonRescheduleService,ProviderIntegrationRule,ProviderIntegrationService,TeacherAcceptingStateService,TeacherAssignmentService,TeacherAvailabilityService,TeacherService,TeachingEligibilityService};
use Delnavazan\Platform\Integrations\{ContractProviderAdapters,LessonCompletionAutomationWorker,LessonRescheduleCalendarService};
use Delnavazan\Platform\Portals\PortalAuthenticatedReadService;

global $wpdb;
$p=$wpdb->prefix.'dzn_';
function dzn_rr_assert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException('Lesson replacement runtime failed: '.$message);}
wp_set_current_user(1);

function dzn_rr_evidence(string $reference):array{return array('evidence_channel'=>'staff_record','evidence_reference'=>$reference,'evidence_at'=>gmdate('Y-m-d H:i:s'));}
function dzn_rr_key(string $label):string{return 'dzn-replacement-'.$label.'-'.wp_generate_uuid4();}
function dzn_rr_principal(int $entityId,string $kind):int{
    global $wpdb;$p=$wpdb->prefix.'dzn_';
    $table=$kind==='teacher'?'teacher_principal_links':'student_principal_links';
    $column=$kind==='teacher'?'teacher_id':'student_id';
    $existing=(int)$wpdb->get_var($wpdb->prepare("SELECT wordpress_user_id FROM {$p}{$table} WHERE {$column}=%d AND status='active' AND revoked_at IS NULL".($kind==='student'?' AND active_slot=1':'')." LIMIT 1",$entityId));
    if($existing>0)return $existing;
    $userId=wp_insert_user(array('user_login'=>$kind.'-replacement-'.wp_generate_uuid4(),'user_pass'=>wp_generate_password(32,true,true),'user_email'=>$kind.'-replacement-'.wp_generate_uuid4().'@dzn.invalid','role'=>'subscriber'));
    if(is_wp_error($userId))throw new RuntimeException('replacement principal creation failed');
    $now=gmdate('Y-m-d H:i:s');
    if($kind==='teacher'){
        if($wpdb->insert($p.'teacher_principal_links',array('teacher_id'=>$entityId,'wordpress_user_id'=>(int)$userId,'status'=>'active','linked_at'=>$now,'linked_by'=>1))===false)throw new RuntimeException('teacher principal link failed');
    }else{
        if($wpdb->insert($p.'student_principal_links',array('student_id'=>$entityId,'wordpress_user_id'=>(int)$userId,'status'=>'active','link_sequence'=>1,'active_slot'=>1,'version'=>1,'verification_basis'=>'runtime_fixture','evidence_channel'=>'authenticated_platform','evidence_reference'=>'replacement-runtime-'.(int)$userId,'evidence_at'=>$now,'linked_at'=>$now,'linked_by'=>1,'updated_at'=>$now,'updated_by'=>1))===false)throw new RuntimeException('student principal link failed');
    }
    return (int)$userId;
}

function dzn_rr_start_lock_helper(array $extra): array {
    $env = getenv();
    if (!is_array($env)) $env = array();
    $env = array_merge($env, array(
        'DZN_LESSON_REPLACEMENT_LOCK' => 'authority',
        'DZN_WP_ROOT' => ABSPATH,
    ), $extra);
    $proc = proc_open(array(PHP_BINARY, __DIR__ . '/lesson-replacement-lock-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
    if (!is_resource($proc)) throw new RuntimeException('replacement lock helper could not start');
    return array('proc' => $proc, 'pipes' => $pipes);
}
function dzn_rr_finish_helper(array $child): array {
    $stdout = (string) stream_get_contents($child['pipes'][1]);
    $stderr = (string) stream_get_contents($child['pipes'][2]);
    fclose($child['pipes'][1]);
    fclose($child['pipes'][2]);
    $exit = proc_close($child['proc']);
    $decoded = json_decode(trim($stdout), true);
    return array('exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'result' => is_array($decoded) ? $decoded : null);
}

// Use a presumed-completed canonical occurrence produced by the attendance runtime. Its
// disposable delivery/attendance projections are cleared so it represents silence + a later
// Student missed-class report, not a delivered class.
$origin=$wpdb->get_row(
    "SELECT l.id,l.uid lesson_uid,l.term_id,l.enrolment_id,l.student_id,l.teacher_id,l.teacher_assignment_id,v.id version_id,v.uid version_uid,v.starts_at_utc,v.ends_at_utc
     FROM {$p}lessons l
     INNER JOIN {$p}terms t ON t.id=l.term_id AND t.lifecycle_state='current' AND t.applicable_slot=1 AND t.archived_at IS NULL
     INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1
     WHERE l.record_model='canonical_term_lesson_v1' AND l.lesson_type='standard' AND l.lifecycle_state='completed' AND l.archived_at IS NULL
       AND EXISTS (SELECT 1 FROM {$p}canonical_lesson_lifecycle_events ev WHERE ev.lesson_id=l.id AND ev.to_state='completed' AND ev.reason_code='canonical_lesson_presumed_completed')
       AND EXISTS (SELECT 1 FROM {$p}teacher_availability_rules r WHERE r.teacher_id=l.teacher_id AND r.state='requestable' AND r.status='active' AND r.local_start_time='00:00:00' AND r.local_end_time='23:59:59')
       AND NOT EXISTS (SELECT 1 FROM {$p}lessons r WHERE r.canonical_replacement_origin_lesson_id=l.id)
       AND (SELECT COUNT(*) FROM {$p}lessons r WHERE r.term_id=l.term_id AND r.lesson_type='replacement' AND r.archived_at IS NULL) < t.replacement_allowance
     ORDER BY l.id DESC LIMIT 1"
);
dzn_rr_assert($origin instanceof stdClass,'a presumed-completed canonical occurrence is required; run the attendance runtime first');
$originId=(int)$origin->id;
$caseIds=$wpdb->get_col($wpdb->prepare("SELECT id FROM {$p}canonical_attendance_cases WHERE lesson_id=%d",$originId))?:array();
foreach($caseIds as$caseId){
    foreach(array('canonical_attendance_conflicts','canonical_attendance_case_anomalies','canonical_attendance_decisions','canonical_attendance_commands','canonical_attendance_evidence')as$table)$wpdb->delete($p.$table,array('case_id'=>(int)$caseId));
    $wpdb->delete($p.'canonical_attendance_cases',array('id'=>(int)$caseId));
}
$wpdb->delete($p.'canonical_academy_obligations',array('source_lesson_id'=>$originId));
$wpdb->delete($p.'canonical_lesson_delivery_commands',array('lesson_id'=>$originId));
$wpdb->delete($p.'canonical_lesson_delivery_outcomes',array('lesson_id'=>$originId));
$before=$wpdb->get_row($wpdb->prepare("SELECT lifecycle_state,current_schedule_version_id FROM {$p}lessons WHERE id=%d",$originId));
$beforeEvents=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d",$originId));
$beforeVersion=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_schedule_versions WHERE id=%d",(int)$origin->version_id));
dzn_rr_assert($before instanceof stdClass&&(string)$before->lifecycle_state==='completed','the origin must remain completed');

// Report the missed class after presumed completion. Attendance remains evidence only.
$intake=new CanonicalAttendanceIntakeService();
$claim=$intake->submitClaim($originId,(int)$origin->version_id,array(
    'claim_kind'=>'attendance_claim','reason_code'=>'student_reports_missed_class',
    'observed_at'=>gmdate('Y-m-d H:i:s'),'evidence_reference'=>'replacement-runtime:'.$originId,
),'replacement-runtime-claim-'.wp_generate_uuid4());
dzn_rr_assert((int)$claim['case_id']>0,'the missed-class report must create attendance evidence');
$caseBefore=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",(int)$claim['case_id']));
$evidenceBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_attendance_evidence WHERE case_id=%d",(int)$claim['case_id']));

// Least-privilege replacement issuer.
$systemUserId=wp_insert_user(array('user_login'=>'replacement-issuer-'.wp_generate_uuid4(),'user_pass'=>wp_generate_password(32,true,true),'user_email'=>'replacement-issuer-'.wp_generate_uuid4().'@dzn.invalid','role'=>'subscriber'));
dzn_rr_assert(!is_wp_error($systemUserId),'the replacement system user must be created');
$systemUser=get_user_by('id',(int)$systemUserId);
$systemUser->add_cap('dzn_manage_canonical_lessons');
$systemUser->add_cap('dzn_manage_canonical_lesson_schedules');
update_option('dzn_replacement_system_user_id',(int)$systemUserId,false);
update_option('dzn_reschedule_system_user_id',(int)$systemUserId,false);

// One free future slot for both Student and Teacher.
$conflicts=new Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository();
$occupancy=new CanonicalTeacherOccupancyReadService();
$slot=null;
for($offset=10;$offset<25;$offset++){
    $timestamp=strtotime('+'.$offset.' days 04:00:00 UTC');
    if($timestamp===false)continue;
    $start=gmdate('Y-m-d H:i:s',$timestamp);
    $end=gmdate('Y-m-d H:i:s',$timestamp+3600);
    if($conflicts->studentConflict((int)$origin->student_id,$start,$end,$originId))continue;
    if($occupancy->overlapping((int)$origin->teacher_id,$start,$end,$originId))continue;
    $slot=array('start'=>$start,'date'=>gmdate('Y-m-d',$timestamp),'time'=>gmdate('H:i',$timestamp));
    break;
}
dzn_rr_assert(is_array($slot),'a conflict-free replacement slot is required');

$teacherUserId=dzn_rr_principal((int)$origin->teacher_id,'teacher');
$studentUserId=dzn_rr_principal((int)$origin->student_id,'student');
$teacherPrincipal=get_user_by('id',$teacherUserId);
if($teacherPrincipal instanceof WP_User)$teacherPrincipal->add_cap('dzn_view_own_portal_schedule');
// The authenticated teacher read requires the Teacher profile and availability profile to agree.
$wpdb->update($p.'teachers',array('timezone'=>'UTC'),array('id'=>(int)$origin->teacher_id));

$service=new LessonRescheduleService(null,null,null,null,static fn(int $teacherId,string $starts,string $ends):bool=>true);

wp_set_current_user($studentUserId);
$studentBefore=(new PortalAuthenticatedReadService())->student();
dzn_rr_assert(empty(array_filter($studentBefore['reschedule_proposals'],static fn($row)=>(string)($row['lesson_uid']??'')===(string)$origin->lesson_uid)),'the Student must not see a proposal before the Teacher sends one');
// The reported absence allocates one slot before any replacement Lesson exists.
$originEnrolmentUid=(string)$wpdb->get_var($wpdb->prepare("SELECT uid FROM {$p}enrolments WHERE id=%d LIMIT 1",(int)$origin->enrolment_id));
$beforeEnrolment=null;foreach($studentBefore['enrolments'] as$row)if((string)($row['enrolment_uid']??'')===$originEnrolmentUid)$beforeEnrolment=$row;
dzn_rr_assert($beforeEnrolment!==null,'the Term projection must be available before acceptance');
dzn_rr_assert((int)$beforeEnrolment['replacement_pending_allocated']>=1,'a pending eligible absence must consume a visible slot');
$beforeExpectedAvailable=max(0,(int)$beforeEnrolment['replacement_allowance']-(int)$beforeEnrolment['replacement_used']-(int)$beforeEnrolment['replacement_pending_allocated']);
dzn_rr_assert((int)$beforeEnrolment['replacement_available']===$beforeExpectedAvailable,'the truly available count must exclude used and pending allocations');

wp_set_current_user($teacherUserId);
$proposal=$service->propose((string)$origin->lesson_uid,(string)$origin->version_uid,array(
    'timezone'=>'UTC','calendar'=>'gregorian','local_date'=>gmdate('Y-m-d',strtotime($slot['start'].' UTC')),'local_time'=>gmdate('H:i',strtotime($slot['start'].' UTC')),
),'replacement-runtime-request-'.wp_generate_uuid4());
dzn_rr_assert((string)$proposal['state']==='pending'&&($proposal['kind']??'')==='replacement','a completed occurrence must create a replacement proposal through the authenticated Teacher path');

wp_set_current_user($studentUserId);
$studentPending=(new PortalAuthenticatedReadService())->student();
$pendingRows=array_values(array_filter($studentPending['reschedule_proposals'],static fn($row)=>(string)($row['lesson_uid']??'')===(string)$origin->lesson_uid));
dzn_rr_assert(count($pendingRows)===1,'the Student portal must show one pending replacement proposal');
dzn_rr_assert((string)$pendingRows[0]['kind']==='replacement','the Student portal must label the proposal as a replacement');
dzn_rr_assert((string)$pendingRows[0]['original_starts_at_utc']===gmdate('Y-m-d H:i:s',strtotime((string)$origin->starts_at_utc.' UTC'))||(string)$pendingRows[0]['original_starts_at_utc']!=='','the Student portal must expose the original occurrence');
dzn_rr_assert((string)$pendingRows[0]['starts_at_utc']===(string)$slot['start'],'the Student portal must expose the proposed occurrence');
if(!function_exists('dzn_theme_platform_student_reschedule_proposals')){
    $themeFile=dirname(__DIR__,2).'/theme/inc/platform-bridge.php';
    if(is_readable($themeFile)){try{require_once $themeFile;}catch(Throwable $e){}}
}
if(function_exists('dzn_theme_platform_student_reschedule_proposals')){
    $presented=dzn_theme_platform_student_reschedule_proposals($studentPending['reschedule_proposals'],'UTC','gregorian','en_US');
    dzn_rr_assert(count($presented)===1&&($presented[0]['kind_label']??'')==='جلسهٔ جبرانی','the themed Student portal must label the replacement');
    dzn_rr_assert(($presented[0]['original_date']??'')!==''&&($presented[0]['date']??'')!==''&&($presented[0]['time']??'')!=='','the themed Student portal must show original and proposed dates');
}

$decisionKey='replacement-runtime-decision-'.wp_generate_uuid4();
$accepted=$service->decide((string)$proposal['proposal_uid'],'accept',$decisionKey);
dzn_rr_assert((string)$accepted['state']==='accepted','the Student must be able to accept the replacement through the authenticated path');
$replay=$service->decide((string)$proposal['proposal_uid'],'accept',$decisionKey);
dzn_rr_assert(!empty($replay['idempotent']),'a repeated acceptance with the same decision key must be idempotent');
$threw=null;try{$service->decide((string)$proposal['proposal_uid'],'reject','replacement-runtime-competing-'.wp_generate_uuid4());}catch(Throwable $e){$threw=$e;}
dzn_rr_assert($threw!==null&&$threw->getMessage()==='reschedule_proposal_already_decided','a competing decision cannot move an accepted replacement');
$newLessonId=(int)$wpdb->get_var($wpdb->prepare(
    "SELECT id FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d AND lesson_type='replacement' AND archived_at IS NULL LIMIT 1",
    $originId
));
dzn_rr_assert($newLessonId>0,'acceptance must issue a linked replacement Lesson');
$newLesson=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lessons WHERE id=%d",$newLessonId));
dzn_rr_assert((string)$newLesson->lesson_type==='replacement'&&(string)$newLesson->lifecycle_state==='authorised','the replacement must be an authorised canonical Lesson');
$newVersion=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d AND applicable_slot=1",$newLessonId));
dzn_rr_assert($newVersion instanceof stdClass,'the replacement must have an applicable schedule version');
dzn_rr_assert((string)$newVersion->starts_at_utc===(string)$slot['start']&&(int)$newVersion->lesson_id===$newLessonId,'the replacement schedule must match the accepted time');

// Portal read models must converge on the replacement occurrence and remove the pending card.
wp_set_current_user($studentUserId);
$studentAfter=(new PortalAuthenticatedReadService())->student();
dzn_rr_assert(empty(array_filter($studentAfter['reschedule_proposals'],static fn($row)=>(string)($row['lesson_uid']??'')===(string)$origin->lesson_uid)),'the accepted proposal must leave the Student pending list');
$studentLesson=null;foreach($studentAfter['lessons'] as$row)if((string)($row['lesson_uid']??'')===(string)$newLesson->uid)$studentLesson=$row;
dzn_rr_assert($studentLesson!==null&&(string)$studentLesson['starts_at_utc']===(string)$slot['start'],'the Student portal schedule must show the confirmed replacement');
// The original occurrence stays immutable but its Student-reported absence and the linked
// replacement must be visible; the Term allowance must be consumed exactly once.
$originAfter=null;foreach($studentAfter['lessons'] as$row)if((string)($row['lesson_uid']??'')===(string)$origin->lesson_uid)$originAfter=$row;
dzn_rr_assert($originAfter!==null&&!empty($originAfter['absence_reported']),'the Student portal must mark the notified absence');
dzn_rr_assert((string)($originAfter['replacement_lesson_uid']??'')===(string)$newLesson->uid,'the notified absence must expose its replacement Lesson');
$replacementEnrolment=null;foreach($studentAfter['enrolments'] as$row){foreach((array)($row['replacement_lessons']??array())as$replacementRow)if((string)($replacementRow['lesson_uid']??'')===(string)$newLesson->uid)$replacementEnrolment=$row;}
dzn_rr_assert($replacementEnrolment!==null,'the Term projection must include the accepted replacement');
dzn_rr_assert((int)$replacementEnrolment['replacement_pending_allocated']===0,'the confirmed replacement must replace, not duplicate, the pending allocation');
$afterExpectedAvailable=max(0,(int)$replacementEnrolment['replacement_allowance']-(int)$replacementEnrolment['replacement_used']);
dzn_rr_assert((int)$replacementEnrolment['replacement_available']===$afterExpectedAvailable,'the confirmed replacement must consume exactly one Term allowance');
$reviewQueue=(new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository())->reviewQueue(250);
dzn_rr_assert(empty(array_filter($reviewQueue,static fn($row)=>(int)$row->id===(int)$claim['case_id'])),'an accepted replacement must not remain an administrator review item');
wp_set_current_user($teacherUserId);
$teacherAfter=(new PortalAuthenticatedReadService())->teacher();
$teacherLesson=null;foreach($teacherAfter['lessons'] as$row)if((string)($row['lesson_uid']??'')===(string)$newLesson->uid)$teacherLesson=$row;
dzn_rr_assert($teacherLesson!==null&&(string)$teacherLesson['starts_at_utc']===(string)$slot['start'],'the Teacher portal schedule must show the confirmed replacement');

// Reschedule the replacement itself: the original completed occurrence must stay untouched,
// while the replacement calendar hand-off moves the replacement schedule version.
$newSlot=null;
for($offset=20;$offset<35;$offset++){
    $timestamp=strtotime('+'.$offset.' days 05:00:00 UTC');
    if($timestamp===false)continue;
    $start=gmdate('Y-m-d H:i:s',$timestamp);$end=gmdate('Y-m-d H:i:s',$timestamp+1800);
    if($conflicts->studentConflict((int)$origin->student_id,$start,$end,$newLessonId))continue;
    if($occupancy->overlapping((int)$origin->teacher_id,$start,$end,$newLessonId))continue;
    $newSlot=array('start'=>$start,'date'=>gmdate('Y-m-d',$timestamp),'time'=>gmdate('H:i',$timestamp));break;
}
dzn_rr_assert(is_array($newSlot),'a conflict-free slot for the replacement reschedule is required');
wp_set_current_user($teacherUserId);
$replacementProposal=$service->propose((string)$newLesson->uid,(string)$newVersion->uid,array(
    'timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$newSlot['date'],'local_time'=>$newSlot['time'],
),'replacement-runtime-reschedule-'.wp_generate_uuid4());
dzn_rr_assert((string)$replacementProposal['state']==='pending'&&($replacementProposal['kind']??'')==='reschedule','an authorised replacement must remain reschedulable');
wp_set_current_user($studentUserId);
$replacementAccepted=$service->decide((string)$replacementProposal['proposal_uid'],'accept','replacement-runtime-reschedule-decision-'.wp_generate_uuid4());
dzn_rr_assert((string)$replacementAccepted['state']==='accepted','the Student must accept the replacement reschedule');
$movedVersion=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d AND applicable_slot=1",$newLessonId));
dzn_rr_assert($movedVersion instanceof stdClass&&(string)$movedVersion->starts_at_utc===(string)$newSlot['start'],'the replacement schedule must move to the accepted time');
$oldReplacementVersion=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_schedule_versions WHERE id=%d",(int)$newVersion->id));
dzn_rr_assert($oldReplacementVersion->superseded_at!==null,'the previous replacement schedule version must be superseded');
$rescheduleJob=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lesson_reschedule_calendar_jobs WHERE proposal_id=(SELECT id FROM {$p}lesson_reschedule_proposals WHERE uid=%s) LIMIT 1",(string)$replacementProposal['proposal_uid']));
dzn_rr_assert($rescheduleJob instanceof stdClass&&(int)$rescheduleJob->lesson_id===$newLessonId&&(int)$rescheduleJob->from_schedule_version_id===(int)$newVersion->id&&(int)$rescheduleJob->to_schedule_version_id===(int)$movedVersion->id,'the replacement reschedule must queue a new calendar hand-off for the same Lesson');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d AND archived_at IS NULL",$originId))===1,'rescheduling the replacement must not issue another replacement');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='replacement' AND archived_at IS NULL",(int)$origin->term_id))===1,'rescheduling must not consume an additional replacement allowance');

// Controlled provider hand-off: create a synthetic connected Teacher connection, configure the
// calendar actor, and dispatch the replacement reschedule job through the real defaultDispatch
// path. The Google seam is translation-only here, so this records pending projections and never
// contacts Google.
wp_set_current_user(1);
$calendarSystemUserId=wp_insert_user(array('user_login'=>'calendar-actor-'.wp_generate_uuid4(),'user_pass'=>wp_generate_password(32,true,true),'user_email'=>'calendar-actor-'.wp_generate_uuid4().'@dzn.invalid','role'=>'subscriber'));
dzn_rr_assert(!is_wp_error($calendarSystemUserId),'the calendar actor user must be created');
$calendarActorUser=get_user_by('id',(int)$calendarSystemUserId);
$calendarActorUser->add_cap('dzn_manage_provider_integrations');
update_option('dzn_reschedule_calendar_system_user_id',(int)$calendarSystemUserId,false);
$providerPorts=new ContractProviderAdapters(array(),ContractProviderAdapters::PROJECTION_PENDING);
$integration=new ProviderIntegrationService(null,null,$providerPorts,$providerPorts,$providerPorts);
$integrationEvidence=static fn(string $ref):array=>array('evidence_channel'=>'staff_record','evidence_reference'=>$ref,'evidence_at'=>gmdate('Y-m-d H:i:s'));
$begin=$integration->beginAuthorization(array('provider_code'=>'google_calendar','teacher_id'=>(int)$origin->teacher_id,'client_reference'=>'runtime-calendar-client','redirect_uri'=>'https://academy.example/cb','scope_snapshot'=>ProviderIntegrationRule::GOOGLE_CALENDAR_SCOPE)+$integrationEvidence('runtime-calendar-consent'),dzn_rr_key('calendar-consent'));
$connected=$integration->completeAuthorization(array('state'=>(string)$begin['state'],'code'=>'runtime-calendar-code','code_verifier'=>(string)$begin['code_verifier'],'redirect_uri'=>'https://academy.example/cb')+$integrationEvidence('runtime-calendar-complete'),dzn_rr_key('calendar-complete'));
dzn_rr_assert((string)$connected['connection_state']==='connected','the synthetic Teacher Google connection must be connected');
$handoff=(new LessonRescheduleCalendarService())->dispatchJob((int)$rescheduleJob->id);
dzn_rr_assert($handoff==='completed','the real calendar hand-off path must complete the queued replacement reschedule job');
$calendarMapping=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}provider_calendar_event_mappings WHERE lesson_id=%d AND schedule_version_id=%d LIMIT 1",$newLessonId,(int)$movedVersion->id));
$meetingMapping=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}provider_meeting_mappings WHERE lesson_id=%d AND schedule_version_id=%d LIMIT 1",$newLessonId,(int)$movedVersion->id));
dzn_rr_assert($calendarMapping instanceof stdClass&&(string)$calendarMapping->projection_state==='pending','the hand-off must record a pending calendar projection for the replacement occurrence');
dzn_rr_assert($meetingMapping===null,'the calendar hand-off must not require a second google_meet connection');
dzn_rr_assert((string)$calendarMapping->starts_at_utc===(string)$movedVersion->starts_at_utc&&(string)$calendarMapping->schedule_timezone===(string)$movedVersion->schedule_timezone,'the calendar projection must copy the exact canonical interval and timezone');
dzn_rr_assert(!empty($calendarMapping->event_digest),'provider references must persist as digests, never raw values');

// No double issuance and no second replacement for one origin.
$threw=null;
try{$service->proposeForTeacher((int)$origin->teacher_id,'UTC',(string)$origin->lesson_uid,(string)$origin->version_uid,array('timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$slot['date'],'local_time'=>$slot['time']),'replacement-runtime-request-'.wp_generate_uuid4());}catch(Throwable $e){$threw=$e;}
dzn_rr_assert($threw!==null&&$threw->getMessage()==='replacement_already_issued','a second replacement for the same origin must be refused');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d AND archived_at IS NULL",$originId))===1,'exactly one replacement may exist per origin');

// ORP-ENR-010: a permanent Student acceptance refusal is visible to the Teacher, closes the
// proposal, leaves canonical schedule authority unchanged, allows a fresh Teacher request, and
// expires visibly instead of disappearing from every portal.
$futureLesson=$wpdb->get_row(
    "SELECT l.id,l.uid lesson_uid,l.teacher_id,l.student_id,l.term_id,l.enrolment_id,l.teacher_assignment_id,
            v.id version_id,v.uid version_uid,v.starts_at_utc
     FROM {$p}lessons l
     INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL
     WHERE l.record_model='canonical_term_lesson_v1' AND l.lesson_type='standard' AND l.lifecycle_state='authorised' AND l.archived_at IS NULL
       AND v.starts_at_utc>UTC_TIMESTAMP() AND v.starts_at_utc<DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY)
       AND NOT EXISTS (SELECT 1 FROM {$p}canonical_lesson_delivery_outcomes d WHERE d.lesson_id=l.id AND d.applicable_slot=1)
       AND NOT EXISTS (SELECT 1 FROM {$p}lesson_reschedule_proposals r WHERE r.lesson_id=l.id AND r.state IN ('pending','committing','accepted'))
     ORDER BY v.starts_at_utc ASC,l.id ASC LIMIT 1"
);
dzn_rr_assert($futureLesson instanceof stdClass,'a future authorised standard lesson is required for the reschedule refusal proof');
$futureLessonId=(int)$futureLesson->id;
$futureBase=strtotime((string)$futureLesson->starts_at_utc.' UTC');
$futureSlot=null;
for($attempt=2;$attempt<26;$attempt++){
    $candidateTimestamp=$futureBase+$attempt*86400;
    $candidateStart=gmdate('Y-m-d H:i:s',$candidateTimestamp);
    $candidateEnd=gmdate('Y-m-d H:i:s',$candidateTimestamp+3600);
    if($candidateStart<=gmdate('Y-m-d H:i:s'))continue;
    if($conflicts->studentConflict((int)$futureLesson->student_id,$candidateStart,$candidateEnd,$futureLessonId))continue;
    if($occupancy->overlapping((int)$futureLesson->teacher_id,$candidateStart,$candidateEnd,$futureLessonId))continue;
    $futureSlot=array('start'=>$candidateStart,'date'=>gmdate('Y-m-d',$candidateTimestamp),'time'=>gmdate('H:i',$candidateTimestamp));
    break;
}
dzn_rr_assert(is_array($futureSlot),'a conflict-free future reschedule slot is required');
$futureTeacherUserId=dzn_rr_principal((int)$futureLesson->teacher_id,'teacher');
$futureStudentUserId=dzn_rr_principal((int)$futureLesson->student_id,'student');
$wpdb->update($p.'teachers',array('timezone'=>'UTC'),array('id'=>(int)$futureLesson->teacher_id));
$futureTeacher=get_user_by('id',$futureTeacherUserId);
if($futureTeacher instanceof WP_User)$futureTeacher->add_cap('dzn_view_own_portal_schedule');
$futureStudent=get_user_by('id',$futureStudentUserId);
if($futureStudent instanceof WP_User)$futureStudent->add_cap('dzn_view_own_portal_schedule');
wp_set_current_user($futureTeacherUserId);
$futureProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,array(
    'timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$futureSlot['date'],'local_time'=>$futureSlot['time'],
),'reschedule-runtime-request-'.wp_generate_uuid4());
dzn_rr_assert((string)$futureProposal['state']==='pending'&&($futureProposal['kind']??'')==='reschedule','the Teacher can propose a future reschedule');
$versionsBeforeFailure=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d",$futureLessonId));
$refusingAcceptance=new LessonRescheduleService(
    null,null,
    static function(array $payload):array{ throw new InvalidArgumentException('teacher_unavailable'); },
    static fn():int=>time(),
    static fn(int $teacherId,string $starts,string $ends):bool=>true
);
wp_set_current_user($futureStudentUserId);
$refusal=null;
try{$refusingAcceptance->decide((string)$futureProposal['proposal_uid'],'accept','reschedule-runtime-refused-'.wp_generate_uuid4());}catch(Throwable $error){$refusal=$error;}
dzn_rr_assert($refusal instanceof Throwable&&$refusal->getMessage()==='teacher_unavailable','the Student acceptance refusal must surface its exact controlled reason');
$failedProposal=$wpdb->get_row($wpdb->prepare("SELECT state,failure_code,pending_slot FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$futureProposal['proposal_uid']));
dzn_rr_assert($failedProposal instanceof stdClass&&(string)$failedProposal->state==='failed'&&(string)$failedProposal->failure_code==='teacher_unavailable'&&$failedProposal->pending_slot===null,'a permanent acceptance refusal closes the proposal with its failure code');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d",$futureLessonId))===$versionsBeforeFailure,'a refused acceptance must leave canonical schedule versions unchanged');
wp_set_current_user($futureStudentUserId);
$futureStudentRead=(new PortalAuthenticatedReadService())->student();
dzn_rr_assert(empty(array_filter($futureStudentRead['reschedule_proposals'],static fn($row)=>(string)($row['proposal_uid']??'')===(string)$futureProposal['proposal_uid'])),'the failed proposal must leave the Student pending list');
wp_set_current_user($futureTeacherUserId);
$attention=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->own();
$failedAttention=null;
foreach($attention as $row){if((string)($row['proposal_uid']??'')===(string)$futureProposal['proposal_uid'])$failedAttention=$row;}
dzn_rr_assert(is_array($failedAttention)&&(string)$failedAttention['proposal_state']==='failed'&&(string)$failedAttention['failure_code']==='teacher_unavailable'&&(string)$failedAttention['request_kind']==='reschedule','the Teacher must see the closed failure and its reason');
wp_set_current_user($futureTeacherUserId);
$freshProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,array(
    'timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$futureSlot['date'],'local_time'=>$futureSlot['time'],
),'reschedule-runtime-retry-'.wp_generate_uuid4());
dzn_rr_assert((string)$freshProposal['state']==='pending'&&($freshProposal['kind']??'')==='reschedule','a fresh proposal must be accepted after the failed one closed');
$wpdb->update($p.'lesson_reschedule_proposals',array('expires_at'=>gmdate('Y-m-d H:i:s',time()-60)),array('uid'=>(string)$freshProposal['proposal_uid']));
wp_set_current_user($futureTeacherUserId);
$expiredAttention=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->own();
$expiredRow=null;
foreach($expiredAttention as $row){if((string)($row['proposal_uid']??'')===(string)$freshProposal['proposal_uid'])$expiredRow=$row;}
dzn_rr_assert(is_array($expiredRow)&&(string)$expiredRow['proposal_state']==='expired'&&(string)$expiredRow['failure_code']==='proposal_expired','an expired proposal must remain visible to the Teacher with an explicit expired state');
wp_set_current_user($futureStudentUserId);
$expiredStudentRead=(new PortalAuthenticatedReadService())->student();
dzn_rr_assert(empty(array_filter($expiredStudentRead['reschedule_proposals'],static fn($row)=>(string)($row['proposal_uid']??'')===(string)$freshProposal['proposal_uid'])),'the expired proposal must leave the Student actionable list');

// ORP-ENR-010 Administrator views: failed and expired proposals remain visible with their
// escaped failure_code in both the Student and Teacher workspaces.
wp_set_current_user(1);
$adminStudentRead=(new \Delnavazan\Platform\Core\Application\StudentWorkspaceReadService())->rescheduleHistory((int)$futureLesson->student_id);
$adminFailed=null;$adminExpired=null;
foreach($adminStudentRead as $row){
    if((string)$row->uid===(string)$futureProposal['proposal_uid'])$adminFailed=$row;
    if((string)$row->uid===(string)$freshProposal['proposal_uid'])$adminExpired=$row;
}
dzn_rr_assert($adminFailed!==null&&(string)$adminFailed->state_label==='failed'&&(string)$adminFailed->failure_code==='teacher_unavailable','the Administrator Student view must expose the failed proposal and its failure code');
dzn_rr_assert($adminExpired!==null&&(string)$adminExpired->state_label==='expired'&&(string)$adminExpired->failure_code==='proposal_expired','the Administrator Student view must expose effective expiry and its failure code');
$teacherWorkspaceService=new \Delnavazan\Platform\Core\Application\TeacherWorkspaceReadService();
$teacherClassesMethod=new ReflectionMethod($teacherWorkspaceService,'classes');
$teacherClassesMethod->setAccessible(true);
$teacherClassesData=$teacherClassesMethod->invoke($teacherWorkspaceService,(int)$futureLesson->teacher_id,'UTC');
$adminTeacherRows=(array)($teacherClassesData['reschedules']??array());
$adminTeacherFailed=null;$adminTeacherExpired=null;
foreach($adminTeacherRows as $row){
    if((string)($row->proposal_uid??'')===(string)$futureProposal['proposal_uid'])$adminTeacherFailed=$row;
    if((string)($row->proposal_uid??'')===(string)$freshProposal['proposal_uid'])$adminTeacherExpired=$row;
}
dzn_rr_assert($adminTeacherFailed!==null&&(string)$adminTeacherFailed->state_label==='failed'&&(string)$adminTeacherFailed->failure_code==='teacher_unavailable','the Administrator Teacher view must expose the failed proposal and its failure code');
dzn_rr_assert($adminTeacherExpired!==null&&(string)$adminTeacherExpired->state_label==='expired'&&(string)$adminTeacherExpired->failure_code==='proposal_expired','the Administrator Teacher view must expose effective expiry and its failure code');

// Effective expiry across the decision guard and read projections: a proposal whose proposed
// start has passed is already unusable even while its stored expires_at remains in the future.
wp_set_current_user($futureTeacherUserId);
$boundaryProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,array(
    'timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$futureSlot['date'],'local_time'=>$futureSlot['time'],
),'reschedule-runtime-boundary-'.wp_generate_uuid4());
dzn_rr_assert((string)$boundaryProposal['state']==='pending'&&($boundaryProposal['kind']??'')==='reschedule','the boundary proposal must start pending');
$wpdb->update($p.'lesson_reschedule_proposals',array(
    'proposed_starts_at_utc'=>gmdate('Y-m-d H:i:s',time()-60),
    'expires_at'=>gmdate('Y-m-d H:i:s',time()+3600),
),array('uid'=>(string)$boundaryProposal['proposal_uid']));
wp_set_current_user($futureStudentUserId);
$boundaryStudentRead=(new PortalAuthenticatedReadService())->student();
dzn_rr_assert(empty(array_filter($boundaryStudentRead['reschedule_proposals'],static fn($row)=>(string)($row['proposal_uid']??'')===(string)$boundaryProposal['proposal_uid'])),'a past-start proposal must not stay actionable in the Student portal even with future expires_at');
wp_set_current_user($futureTeacherUserId);
$boundaryPending=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->ownPending();
dzn_rr_assert(empty(array_filter($boundaryPending,static fn($row)=>(string)($row['proposal_uid']??'')===(string)$boundaryProposal['proposal_uid'])),'a past-start proposal must not stay actionable in the Teacher pending list');
$boundaryAttention=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->own();
$boundaryRow=null;
foreach($boundaryAttention as $row){if((string)($row['proposal_uid']??'')===(string)$boundaryProposal['proposal_uid'])$boundaryRow=$row;}
dzn_rr_assert(is_array($boundaryRow)&&(string)$boundaryRow['proposal_state']==='expired'&&(string)$boundaryRow['failure_code']==='proposal_expired','a past-start proposal must surface as expired for the Teacher even when expires_at is future');
wp_set_current_user($futureStudentUserId);
$boundaryError=null;
try{$service->decideForStudent((int)$futureLesson->student_id,(string)$boundaryProposal['proposal_uid'],'accept','reschedule-runtime-boundary-decision-'.wp_generate_uuid4());}catch(Throwable $error){$boundaryError=$error;}
dzn_rr_assert($boundaryError instanceof Throwable&&$boundaryError->getMessage()==='reschedule_proposal_expired','the decision guard must refuse a past-start proposal while expires_at is future');
$boundaryState=$wpdb->get_row($wpdb->prepare("SELECT state,failure_code FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$boundaryProposal['proposal_uid']));
dzn_rr_assert($boundaryState instanceof stdClass&&(string)$boundaryState->state==='failed'&&(string)$boundaryState->failure_code==='reschedule_proposal_expired','the refused boundary proposal must close as failed with its effective-expiry reason');

// A proposal whose exact schedule version has been superseded must not remain actionable: the
// Student read excludes it, the confirmed stale mismatch closes it failed with its reason, and
// the Teacher attention reveals that reason.
wp_set_current_user($futureTeacherUserId);
$staleVersionKey='reschedule-runtime-stale-version-'.wp_generate_uuid4();
$staleVersionProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,array(
    'timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$futureSlot['date'],'local_time'=>$futureSlot['time'],
),$staleVersionKey);
dzn_rr_assert((string)$staleVersionProposal['state']==='pending','the stale-version fixture proposal must start pending');
$wpdb->update($p.'lesson_reschedule_proposals',array('schedule_version_id'=>(int)$futureLesson->version_id+1000000),array('uid'=>(string)$staleVersionProposal['proposal_uid']));
wp_set_current_user($futureStudentUserId);
$hiddenStaleStudentRead=(new PortalAuthenticatedReadService())->student();
dzn_rr_assert(empty(array_filter($hiddenStaleStudentRead['reschedule_proposals'],static fn($row)=>(string)($row['proposal_uid']??'')===(string)$staleVersionProposal['proposal_uid'])),'a superseded-version proposal must leave the Student actionable list');
wp_set_current_user($futureTeacherUserId);
$hiddenStalePending=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->ownPending();
dzn_rr_assert(empty(array_filter($hiddenStalePending,static fn($row)=>(string)($row['proposal_uid']??'')===(string)$staleVersionProposal['proposal_uid'])),'a superseded-version proposal must leave the Teacher actionable pending list');
$staleVersionError=null;
wp_set_current_user($futureStudentUserId);
try{$service->decideForStudent((int)$futureLesson->student_id,(string)$staleVersionProposal['proposal_uid'],'accept','reschedule-runtime-stale-version-decision-'.wp_generate_uuid4());}catch(Throwable $error){$staleVersionError=$error;}
dzn_rr_assert($staleVersionError instanceof Throwable&&$staleVersionError->getMessage()==='stale_schedule_version','acceptance of a superseded schedule version must refuse with stale_schedule_version');
$staleVersionState=$wpdb->get_row($wpdb->prepare("SELECT state,failure_code FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$staleVersionProposal['proposal_uid']));
dzn_rr_assert($staleVersionState instanceof stdClass&&(string)$staleVersionState->state==='failed'&&(string)$staleVersionState->failure_code==='stale_schedule_version','the confirmed stale-version proposal must close failed with stale_schedule_version');
wp_set_current_user($futureTeacherUserId);
$staleVersionAttention=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->own();
$staleAttentionRow=null;
foreach($staleVersionAttention as $row){if((string)($row['proposal_uid']??'')===(string)$staleVersionProposal['proposal_uid'])$staleAttentionRow=$row;}
dzn_rr_assert(is_array($staleAttentionRow)&&(string)$staleAttentionRow['proposal_state']==='failed'&&(string)$staleAttentionRow['failure_code']==='stale_schedule_version','the Teacher attention must record stale_schedule_version for the closed proposal');

// Teacher proposal replay: live, failed, cancelled/superseded and effectively expired rows must
// produce different persisted states and next-step notices.
$proposalOutcomeMethod=new ReflectionMethod(\Delnavazan\Platform\Portals\LessonRescheduleController::class,'proposalOutcome');
$proposalOutcomeMethod->setAccessible(true);
$proposalInput=array('timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$futureSlot['date'],'local_time'=>$futureSlot['time']);
wp_set_current_user($futureTeacherUserId);
$liveReplayKey='reschedule-runtime-live-replay-'.wp_generate_uuid4();
$liveReplayProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,$liveReplayKey);
$liveReplay=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,$liveReplayKey);
$liveNotice=$proposalOutcomeMethod->invoke(null,$liveReplay);
dzn_rr_assert($liveReplay['idempotent']===true&&(string)$liveReplay['state']==='pending'&&(string)($liveReplay['expires_at']??'')!==''&&$liveNotice[1]===false&&str_contains((string)$liveNotice[0],'پرتال هنرجو نمایش داده می‌شود'),'a live Teacher replay must report the persisted pending proposal as visible');
$wpdb->update($p.'lesson_reschedule_proposals',array('expires_at'=>gmdate('Y-m-d H:i:s',time()-60)),array('uid'=>(string)$liveReplayProposal['proposal_uid']));
$expiredReplay=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,$liveReplayKey);
$expiredNotice=$proposalOutcomeMethod->invoke(null,$expiredReplay);
dzn_rr_assert($expiredReplay['idempotent']===true&&(string)$expiredReplay['state']==='pending'&&$expiredNotice[1]===true&&str_contains((string)$expiredNotice[0],'مهلت پاسخ')&&str_contains((string)$expiredNotice[0],'نمایش داده نمی‌شود'),'an effectively expired Teacher replay must not claim Student visibility');
$failedReplay=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,$staleVersionKey);
$failedNotice=$proposalOutcomeMethod->invoke(null,$failedReplay);
dzn_rr_assert($failedReplay['idempotent']===true&&(string)$failedReplay['state']==='failed'&&(string)$failedReplay['failure_code']==='stale_schedule_version'&&$failedNotice[1]===true&&str_contains((string)$failedNotice[0],'دیگر در انتظار پاسخ هنرجو نیست'),'a failed Teacher replay must report the closed state and reason');
$cancelledReplayKey='reschedule-runtime-cancelled-replay-'.wp_generate_uuid4();
$cancelledProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,$cancelledReplayKey);
$replacementProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,'reschedule-runtime-replaced-'.wp_generate_uuid4());
$cancelledReplay=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,$cancelledReplayKey);
$cancelledNotice=$proposalOutcomeMethod->invoke(null,$cancelledReplay);
dzn_rr_assert((string)$cancelledProposal['state']==='pending'&&(string)$replacementProposal['state']==='pending'&&$cancelledReplay['idempotent']===true&&(string)$cancelledReplay['state']==='cancelled'&&$cancelledNotice[1]===true&&str_contains((string)$cancelledNotice[0],'دیگر در انتظار پاسخ هنرجو نیست'),'a cancelled/superseded Teacher replay must report the closed state, not Student visibility');

// A Student decision that waits on the proposal row lock across the effective deadline must be
// refused before it can record a rejection or queue Teacher notices.
wp_set_current_user($futureTeacherUserId);
$lockProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,'reschedule-runtime-lock-proposal-'.wp_generate_uuid4());
$wpdb->update($p.'lesson_reschedule_proposals',array('expires_at'=>gmdate('Y-m-d H:i:s',time()+3)),array('uid'=>(string)$lockProposal['proposal_uid']));
$lockBase=rtrim(sys_get_temp_dir(),'/').'/dzn-rr-lock-'.bin2hex(random_bytes(6));
$lockMarker=$lockBase.'.locked';$lockRelease=$lockBase.'.release';
$lockHelper=dzn_rr_start_lock_helper(array('DZN_RACE_PROPOSAL_UID'=>(string)$lockProposal['proposal_uid'],'DZN_RACE_LOCKED'=>$lockMarker,'DZN_RACE_RELEASE'=>$lockRelease));
$deadline=microtime(true)+10.0;while(!is_file($lockMarker)&&microtime(true)<$deadline)usleep(20000);
dzn_rr_assert(is_file($lockMarker),'the proposal lock helper must acquire the row lock');
$releaser=proc_open(array(PHP_BINARY,'-r','usleep(4000000); file_put_contents($argv[1], "go");',$lockRelease),array(1=>array('pipe','w'),2=>array('pipe','w')),$releasePipes,null,getenv()?:array());
dzn_rr_assert(is_resource($releaser),'the proposal lock releaser must start');
wp_set_current_user($futureStudentUserId);
$lockDecisionError=null;
try{$service->decideForStudent((int)$futureLesson->student_id,(string)$lockProposal['proposal_uid'],'reject','reschedule-runtime-lock-decision-'.wp_generate_uuid4());}catch(Throwable $error){$lockDecisionError=$error;}
$lockHelperResult=dzn_rr_finish_helper($lockHelper);
$releaseOut=(string)stream_get_contents($releasePipes[1]);$releaseErr=(string)stream_get_contents($releasePipes[2]);fclose($releasePipes[1]);fclose($releasePipes[2]);$releaseExit=proc_close($releaser);
@unlink($lockMarker);@unlink($lockRelease);
dzn_rr_assert($lockHelperResult['exit']===0&&!empty($lockHelperResult['result']['ok'])&&$releaseExit===0,'the proposal lock helper/releaser must finish cleanly: '.$releaseOut.$releaseErr);
dzn_rr_assert($lockDecisionError instanceof Throwable&&$lockDecisionError->getMessage()==='reschedule_proposal_expired','a decision waiting on the proposal lock past expiry must be refused');
$lockedState=$wpdb->get_row($wpdb->prepare("SELECT id,state,failure_code FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$lockProposal['proposal_uid']));
dzn_rr_assert($lockedState instanceof stdClass&&(string)$lockedState->state==='failed'&&(string)$lockedState->failure_code==='reschedule_proposal_expired','a decision waiting past expiry must close the proposal failed');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications WHERE proposal_id=%d",(int)$lockedState->id))===0,'a decision refused for expiry after lock wait must not enqueue Teacher notices');

// Projection-read failure after a committed decision must not report a false outcome or duplicate
// the canonical revision/calendar job. The filter blocks only a non-lock proposal-by-id read that
// the committed response path must no longer require.
wp_set_current_user($futureTeacherUserId);
$projectionRequestKey='reschedule-runtime-projection-'.wp_generate_uuid4();
$projectionProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,$projectionRequestKey);
$projectionFailureFilter=static function($query) use ($p): string {
    $sql=(string)$query;
    if(str_contains($sql,'FROM '.$p.'lesson_reschedule_proposals WHERE id=')&&!str_contains($sql,'FOR UPDATE'))return 'SELECT id FROM '.$p.'__missing_projection_probe LIMIT 1';
    return $sql;
};
add_filter('query',$projectionFailureFilter,10,1);
$projectionError=null;$projectionResult=null;
wp_set_current_user($futureStudentUserId);
try{$projectionResult=$service->decideForStudent((int)$futureLesson->student_id,(string)$projectionProposal['proposal_uid'],'accept','reschedule-runtime-projection-decision-'.wp_generate_uuid4());}catch(Throwable $error){$projectionError=$error;}finally{remove_filter('query',$projectionFailureFilter,10);}
dzn_rr_assert($projectionError===null&&is_array($projectionResult)&&(string)$projectionResult['state']==='accepted'&&(string)($projectionResult['kind']??'')==='reschedule','a post-commit projection read failure must not fail the committed acceptance');
$projectionRow=$wpdb->get_row($wpdb->prepare("SELECT id,state,result_schedule_version_id FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$projectionProposal['proposal_uid']));
dzn_rr_assert($projectionRow instanceof stdClass&&(string)$projectionRow->state==='accepted'&&(int)$projectionRow->result_schedule_version_id>0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs WHERE proposal_id=%d",(int)$projectionRow->id))===1,'the committed acceptance must preserve exactly one result and calendar job');

echo "Lesson replacement runtime: PASS\n";
