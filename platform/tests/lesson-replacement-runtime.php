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
function dzn_rr_wait_lock_marker(string $path, float $timeout = 10.0): array {
    $deadline = microtime(true) + $timeout;
    while (!is_file($path) && microtime(true) < $deadline) usleep(10000);
    if (!is_file($path)) throw new RuntimeException('replacement lock marker was not written');
    $raw = (string) file_get_contents($path);
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) throw new RuntimeException('replacement lock marker was invalid: ' . $raw);
    return $decoded;
}
function dzn_rr_start_releaser(string $releasePath, float $atEpoch): array {
    $delay = max(0.0, $atEpoch - microtime(true));
    $code = 'if ((float) $argv[2] > 0) usleep((int) round((float) $argv[2] * 1000000)); file_put_contents($argv[1], "go");';
    $proc = proc_open(array(PHP_BINARY, '-r', $code, $releasePath, sprintf('%.3f', $delay)), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, getenv() ?: array());
    if (!is_resource($proc)) throw new RuntimeException('replacement lock releaser could not start');
    return array('proc' => $proc, 'pipes' => $pipes);
}
function dzn_rr_finish_releaser(array $child): array {
    $stdout = (string) stream_get_contents($child['pipes'][1]);
    $stderr = (string) stream_get_contents($child['pipes'][2]);
    fclose($child['pipes'][1]);
    fclose($child['pipes'][2]);
    return array('exit' => proc_close($child['proc']), 'stdout' => $stdout, 'stderr' => $stderr);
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

// A proposal whose exact schedule version has been superseded must not remain actionable: use a
// real superseded version from the replacement Lesson's actual reschedule history, prove the
// Student/Teacher reads hide it, Teacher replay reports it terminal, rejection queues no notice,
// and acceptance commits no new authority or calendar job.
$staleSlot=null;
$staleBase=strtotime((string)$newSlot['start'].' UTC');
for($offset=1;$offset<10;$offset++){
    $timestamp=$staleBase+$offset*86400+3600;
    $start=gmdate('Y-m-d H:i:s',$timestamp);$end=gmdate('Y-m-d H:i:s',$timestamp+3600);
    if($conflicts->studentConflict((int)$newLesson->student_id,$start,$end,(int)$newLesson->id))continue;
    if($occupancy->overlapping((int)$newLesson->teacher_id,$start,$end,(int)$newLesson->id))continue;
    $staleSlot=array('start'=>$start,'date'=>gmdate('Y-m-d',$timestamp),'time'=>gmdate('H:i',$timestamp));break;
}
dzn_rr_assert(is_array($staleSlot),'a conflict-free replacement slot is required for the stale-version proof');
$realSupersededVersion=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_schedule_versions WHERE id=%d AND lesson_id=%d LIMIT 1",(int)$newVersion->id,(int)$newLesson->id));
dzn_rr_assert($realSupersededVersion instanceof stdClass&&$realSupersededVersion->superseded_at!==null&&(int)$realSupersededVersion->applicable_slot!==1,'the stale fixture must use a real superseded schedule version');
$staleVersionInput=array('timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$staleSlot['date'],'local_time'=>$staleSlot['time']);
$staleVersionKey='reschedule-runtime-stale-version-'.wp_generate_uuid4();
$staleVersionProposal=$service->proposeForTeacher((int)$newLesson->teacher_id,'UTC',(string)$newLesson->uid,(string)$movedVersion->uid,$staleVersionInput,$staleVersionKey);
dzn_rr_assert((string)$staleVersionProposal['state']==='pending'&&($staleVersionProposal['kind']??'')==='reschedule','the stale-version fixture proposal must start pending');
dzn_rr_assert($wpdb->update($p.'lesson_reschedule_proposals',array('schedule_version_id'=>(int)$realSupersededVersion->id),array('uid'=>(string)$staleVersionProposal['proposal_uid']))!==false,'the stale fixture must point at the real superseded version');
wp_set_current_user($studentUserId);
$hiddenStaleStudentRead=(new PortalAuthenticatedReadService())->student();
dzn_rr_assert(empty(array_filter($hiddenStaleStudentRead['reschedule_proposals'],static fn($row)=>(string)($row['proposal_uid']??'')===(string)$staleVersionProposal['proposal_uid'])),'a superseded-version proposal must leave the Student actionable list');
wp_set_current_user($teacherUserId);
$hiddenStalePending=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->ownPending();
dzn_rr_assert(empty(array_filter($hiddenStalePending,static fn($row)=>(string)($row['proposal_uid']??'')===(string)$staleVersionProposal['proposal_uid'])),'a superseded-version proposal must leave the Teacher actionable pending list');
$proposalOutcomeMethod=new ReflectionMethod(\Delnavazan\Platform\Portals\LessonRescheduleController::class,'proposalOutcome');
$proposalOutcomeMethod->setAccessible(true);
$staleProposalsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_proposals");
$staleEventsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_events");
$staleNotificationsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications");
$staleCalendarBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs");
$staleVersionReplay=$service->proposeForTeacher((int)$newLesson->teacher_id,'UTC',(string)$newLesson->uid,(string)$movedVersion->uid,$staleVersionInput,$staleVersionKey);
$staleVersionReplayNotice=$proposalOutcomeMethod->invoke(null,$staleVersionReplay);
dzn_rr_assert(($staleVersionReplay['idempotent']??false)===true&&(string)$staleVersionReplay['state']==='failed'&&(string)$staleVersionReplay['failure_code']==='stale_schedule_version'&&$staleVersionReplayNotice[1]===true&&str_contains((string)$staleVersionReplayNotice[0],'دیگر در انتظار پاسخ هنرجو نیست')&&!str_contains((string)$staleVersionReplayNotice[0],'پرتال هنرجو نمایش داده می‌شود'),'a stale Teacher replay must report the closed failed state, not Student visibility');
dzn_rr_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_proposals")===$staleProposalsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_events")===$staleEventsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications")===$staleNotificationsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs")===$staleCalendarBefore,'a stale Teacher replay must have no side effects');
wp_set_current_user($studentUserId);
$staleRejectError=null;
try{$service->decideForStudent((int)$newLesson->student_id,(string)$staleVersionProposal['proposal_uid'],'reject','reschedule-runtime-stale-reject-'.wp_generate_uuid4());}catch(Throwable $error){$staleRejectError=$error;}
$staleRejectRow=$wpdb->get_row($wpdb->prepare("SELECT id,state,failure_code FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$staleVersionProposal['proposal_uid']));
dzn_rr_assert($staleRejectError instanceof Throwable&&$staleRejectError->getMessage()==='stale_schedule_version','rejection of a superseded schedule version must refuse with stale_schedule_version');
dzn_rr_assert($staleRejectRow instanceof stdClass&&(string)$staleRejectRow->state==='failed'&&(string)$staleRejectRow->failure_code==='stale_schedule_version','the rejected stale proposal must close failed with stale_schedule_version');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications WHERE proposal_id=%d",(int)$staleRejectRow->id))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs WHERE proposal_id=%d",(int)$staleRejectRow->id))===0,'rejecting a stale proposal must queue no Teacher notice or calendar job');
$staleVersionError=null;
$secondStaleKey='reschedule-runtime-stale-accept-'.wp_generate_uuid4();
$secondStaleProposal=$service->proposeForTeacher((int)$newLesson->teacher_id,'UTC',(string)$newLesson->uid,(string)$movedVersion->uid,$staleVersionInput,$secondStaleKey);
dzn_rr_assert((string)$secondStaleProposal['state']==='pending','the stale-acceptance fixture proposal must start pending');
$wpdb->update($p.'lesson_reschedule_proposals',array('schedule_version_id'=>(int)$realSupersededVersion->id),array('uid'=>(string)$secondStaleProposal['proposal_uid']));
$staleVersionsBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d",(int)$newLesson->id));
$staleScheduleEventsBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_events WHERE lesson_id=%d",(int)$newLesson->id));
$staleScheduleCommandsBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id=%d",(int)$newLesson->id));
$staleReplacementsBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='replacement' AND archived_at IS NULL",(int)$newLesson->term_id));
wp_set_current_user($studentUserId);
try{$service->decideForStudent((int)$newLesson->student_id,(string)$secondStaleProposal['proposal_uid'],'accept','reschedule-runtime-stale-accept-decision-'.wp_generate_uuid4());}catch(Throwable $error){$staleVersionError=$error;}
dzn_rr_assert($staleVersionError instanceof Throwable&&$staleVersionError->getMessage()==='stale_schedule_version','acceptance of a superseded schedule version must refuse with stale_schedule_version');
$staleVersionState=$wpdb->get_row($wpdb->prepare("SELECT id,state,failure_code FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$secondStaleProposal['proposal_uid']));
dzn_rr_assert($staleVersionState instanceof stdClass&&(string)$staleVersionState->state==='failed'&&(string)$staleVersionState->failure_code==='stale_schedule_version','the confirmed stale-version proposal must close failed with stale_schedule_version');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d",(int)$newLesson->id))===$staleVersionsBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_events WHERE lesson_id=%d",(int)$newLesson->id))===$staleScheduleEventsBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id=%d",(int)$newLesson->id))===$staleScheduleCommandsBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='replacement' AND archived_at IS NULL",(int)$newLesson->term_id))===$staleReplacementsBefore,'stale acceptance must not commit any schedule version, event, command or replacement');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs WHERE proposal_id=%d",(int)$staleVersionState->id))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications WHERE proposal_id=%d",(int)$staleVersionState->id))===0,'stale acceptance must not enqueue any calendar job or notification');
wp_set_current_user($teacherUserId);
$staleVersionAttention=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->own();
$staleAttentionRow=null;
foreach($staleVersionAttention as $row){if((string)($row['proposal_uid']??'')===(string)$secondStaleProposal['proposal_uid'])$staleAttentionRow=$row;}
dzn_rr_assert(is_array($staleAttentionRow)&&(string)$staleAttentionRow['proposal_state']==='failed'&&(string)$staleAttentionRow['failure_code']==='stale_schedule_version','the Teacher attention must record stale_schedule_version for the closed proposal');

// Duplicate-key recovery must use the same validated replay path as the ordinary lookup: hide
// the winning command-key row from the initial lookup with a one-shot query filter so the
// insert reaches duplicate-key recovery, then prove stale and cross-Teacher winners are handled.
$dupFilterUsed=0;
$dupFilter=static function($query)use(&$dupFilterUsed,$p):string{
    $sql=(string)$query;
    if($dupFilterUsed===0&&str_contains($sql,'FROM '.$p.'lesson_reschedule_proposals WHERE command_key_digest=')&&!str_contains($sql,'FOR UPDATE')){
        $dupFilterUsed++;
        return 'SELECT * FROM '.$p.'lesson_reschedule_proposals WHERE 1=0 LIMIT 1';
    }
    return $sql;
};
$dupStaleKey='reschedule-runtime-duplicate-stale-'.wp_generate_uuid4();
$dupStaleWinner=$service->proposeForTeacher((int)$newLesson->teacher_id,'UTC',(string)$newLesson->uid,(string)$movedVersion->uid,$staleVersionInput,$dupStaleKey);
dzn_rr_assert((string)$dupStaleWinner['state']==='pending','the duplicate-key stale fixture must start pending');
$wpdb->update($p.'lesson_reschedule_proposals',array('schedule_version_id'=>(int)$realSupersededVersion->id,'created_at'=>gmdate('Y-m-d H:i:s',time()+2)),array('uid'=>(string)$dupStaleWinner['proposal_uid']));
$dupStaleId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$dupStaleWinner['proposal_uid']));
$dupProposalsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_proposals");
$dupEventsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_events");
$dupNotificationsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications");
$dupCalendarBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs");
add_filter('query',$dupFilter,10,1);
$dupStaleError=null;$dupStaleReplay=null;
try{$dupStaleReplay=$service->proposeForTeacher((int)$newLesson->teacher_id,'UTC',(string)$newLesson->uid,(string)$movedVersion->uid,$staleVersionInput,$dupStaleKey);}catch(Throwable $error){$dupStaleError=$error;}finally{remove_filter('query',$dupFilter,10);}
dzn_rr_assert($dupFilterUsed===1&&$dupStaleError===null&&is_array($dupStaleReplay)&&($dupStaleReplay['idempotent']??false)===true&&(string)$dupStaleReplay['state']==='failed'&&(string)$dupStaleReplay['failure_code']==='stale_schedule_version','duplicate-key recovery must normalize a stale pending winner as terminal failed');
$dupStaleWinnerRow=$wpdb->get_row($wpdb->prepare("SELECT state,failure_code FROM {$p}lesson_reschedule_proposals WHERE id=%d LIMIT 1",$dupStaleId));
dzn_rr_assert($dupStaleWinnerRow instanceof stdClass&&(string)$dupStaleWinnerRow->state==='pending'&&(string)$dupStaleWinnerRow->failure_code==='','duplicate-key recovery must not mutate the winning pending row');
dzn_rr_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_proposals")===$dupProposalsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_events")===$dupEventsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications")===$dupNotificationsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs")===$dupCalendarBefore,'duplicate-key recovery must leave no proposal, event, notice or calendar side effect');
$dupFutureInput=array('timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$futureSlot['date'],'local_time'=>$futureSlot['time']);
$dupFilterUsed=0;
add_filter('query',$dupFilter,10,1);
$dupOwnerError=null;
try{$service->proposeForTeacher((int)$futureLesson->teacher_id,'UTC',(string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$dupFutureInput,$staleVersionKey);}catch(Throwable $error){$dupOwnerError=$error;}finally{remove_filter('query',$dupFilter,10);}
dzn_rr_assert($dupFilterUsed===1&&$dupOwnerError instanceof Throwable&&$dupOwnerError->getMessage()==='portal_object_not_owned'&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_proposals")===$dupProposalsBefore,'duplicate-key recovery must reject another Teacher ownership without inserting a proposal');
wp_set_current_user($studentUserId);
try{$service->decideForStudent((int)$newLesson->student_id,(string)$dupStaleWinner['proposal_uid'],'reject','reschedule-runtime-duplicate-stale-close-'.wp_generate_uuid4());}catch(Throwable $error){}
$dupClosedWinner=$wpdb->get_row($wpdb->prepare("SELECT id,state,failure_code FROM {$p}lesson_reschedule_proposals WHERE id=%d LIMIT 1",$dupStaleId));
dzn_rr_assert($dupClosedWinner instanceof stdClass&&(string)$dupClosedWinner->state==='failed'&&(string)$dupClosedWinner->failure_code==='stale_schedule_version'&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications WHERE proposal_id=%d",(int)$dupClosedWinner->id))===0,'closing the duplicate-key stale winner must fail stale with no notices');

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
$failedReplay=$service->proposeForTeacher((int)$newLesson->teacher_id,'UTC',(string)$newLesson->uid,(string)$movedVersion->uid,$proposalInput,$staleVersionKey);
$failedNotice=$proposalOutcomeMethod->invoke(null,$failedReplay);
dzn_rr_assert($failedReplay['idempotent']===true&&(string)$failedReplay['state']==='failed'&&(string)$failedReplay['failure_code']==='stale_schedule_version'&&$failedNotice[1]===true&&str_contains((string)$failedNotice[0],'دیگر در انتظار پاسخ هنرجو نیست'),'a failed Teacher replay must report the closed state and reason');
$cancelledReplayKey='reschedule-runtime-cancelled-replay-'.wp_generate_uuid4();
$cancelledProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,$cancelledReplayKey);
$replacementProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,'reschedule-runtime-replaced-'.wp_generate_uuid4());
$cancelledReplay=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,$cancelledReplayKey);
$cancelledNotice=$proposalOutcomeMethod->invoke(null,$cancelledReplay);
dzn_rr_assert((string)$cancelledProposal['state']==='pending'&&(string)$replacementProposal['state']==='pending'&&$cancelledReplay['idempotent']===true&&(string)$cancelledReplay['state']==='cancelled'&&$cancelledNotice[1]===true&&str_contains((string)$cancelledNotice[0],'دیگر در انتظار پاسخ هنرجو نیست'),'a cancelled/superseded Teacher replay must report the closed state, not Student visibility');

// A Student decision that waits on the proposal row lock across the effective deadline must be
// refused before it can record a rejection or queue Teacher notices. The helper sets the expiry
// inside the same locked transaction and reports every transaction step; the parent proves the
// decision started before expiry and could only finish after the lock holder committed past it.
wp_set_current_user($futureTeacherUserId);
$lockProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,'reschedule-runtime-lock-proposal-'.wp_generate_uuid4());
$lockBase=rtrim(sys_get_temp_dir(),'/').'/dzn-rr-lock-'.bin2hex(random_bytes(6));
$lockMarker=$lockBase.'.locked';$lockRelease=$lockBase.'.release';
$lockHelper=dzn_rr_start_lock_helper(array(
    'DZN_RACE_LOCK_KIND'=>'proposal',
    'DZN_RACE_PROPOSAL_UID'=>(string)$lockProposal['proposal_uid'],
    'DZN_RACE_LOCKED'=>$lockMarker,'DZN_RACE_RELEASE'=>$lockRelease,
    'DZN_RACE_SET_EXPIRES_SECONDS'=>'3',
));
$lockMarkerData=dzn_rr_wait_lock_marker($lockMarker,10.0);
dzn_rr_assert(($lockMarkerData['started_ok']??false)===true&&($lockMarkerData['lock_ok']??false)===true&&($lockMarkerData['update_ok']??false)===true&&(string)($lockMarkerData['expires_at']??'')!=='','the proposal lock helper must acquire the row lock and record the expiry update');
$lockExpiryEpoch=strtotime((string)$lockMarkerData['expires_at'].' UTC');
dzn_rr_assert($lockExpiryEpoch!==false,'the proposal lock helper must report a parseable expiry');
$releaser=dzn_rr_start_releaser($lockRelease,$lockExpiryEpoch+1.0);
wp_set_current_user($futureStudentUserId);
$lockDecisionStartedAt=microtime(true);
dzn_rr_assert($lockDecisionStartedAt<$lockExpiryEpoch-0.25,'the proposal-lock decision must begin before the effective deadline');
$lockDecisionError=null;
try{$service->decideForStudent((int)$futureLesson->student_id,(string)$lockProposal['proposal_uid'],'reject','reschedule-runtime-lock-decision-'.wp_generate_uuid4());}catch(Throwable $error){$lockDecisionError=$error;}
$lockDecisionEndedAt=microtime(true);
$lockHelperResult=dzn_rr_finish_helper($lockHelper);
$lockReleaserResult=dzn_rr_finish_releaser($releaser);
@unlink($lockMarker);@unlink($lockRelease);
$lockHelperData=$lockHelperResult['result']??array();
$lockReleasedAt=(float)($lockHelperData['released_at']??0);
$lockCommitCompletedAt=(float)($lockHelperData['commit_completed_at']??0);
dzn_rr_assert($lockHelperResult['exit']===0&&($lockHelperData['ok']??false)===true&&($lockHelperData['started_ok']??false)===true&&($lockHelperData['lock_ok']??false)===true&&($lockHelperData['update_ok']??false)===true&&($lockHelperData['commit_ok']??false)===true&&($lockHelperData['timed_out']??true)===false&&$lockReleaserResult['exit']===0,'the proposal lock helper/releaser must finish cleanly: '.$lockHelperResult['stdout'].$lockHelperResult['stderr'].$lockReleaserResult['stdout'].$lockReleaserResult['stderr']);
dzn_rr_assert($lockCommitCompletedAt>$lockExpiryEpoch&&$lockReleasedAt===$lockCommitCompletedAt&&$lockDecisionEndedAt>$lockExpiryEpoch&&$lockDecisionEndedAt>=(float)($lockHelperData['commit_started_at']??PHP_FLOAT_MAX)&&$lockDecisionEndedAt>=$lockCommitCompletedAt-0.05,'the proposal-lock decision must actually wait until after the deadline and successful lock-holder commit');
dzn_rr_assert($lockDecisionError instanceof Throwable&&$lockDecisionError->getMessage()==='reschedule_proposal_expired','a decision waiting on the proposal lock past expiry must be refused');
$lockedState=$wpdb->get_row($wpdb->prepare("SELECT id,state,failure_code FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$lockProposal['proposal_uid']));
dzn_rr_assert($lockedState instanceof stdClass&&(string)$lockedState->state==='failed'&&(string)$lockedState->failure_code==='reschedule_proposal_expired','a decision waiting past expiry must close the proposal failed');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications WHERE proposal_id=%d",(int)$lockedState->id))===0,'a decision refused for expiry after lock wait must not enqueue Teacher notices');

// A Student acceptance that waits on the canonical Teacher scheduling root past expiry must
// roll back before any schedule revision, replacement, command or calendar job is committed.
wp_set_current_user($futureTeacherUserId);
$canonicalLockProposal=$service->propose((string)$futureLesson->lesson_uid,(string)$futureLesson->version_uid,$proposalInput,'reschedule-runtime-canonical-lock-'.wp_generate_uuid4());
dzn_rr_assert((string)$canonicalLockProposal['state']==='pending'&&($canonicalLockProposal['kind']??'')==='reschedule','the canonical-lock proposal must start pending');
$rootNow=gmdate('Y-m-d H:i:s');
$wpdb->query($wpdb->prepare("INSERT INTO {$p}teacher_schedule_roots(teacher_id,created_at,created_by) VALUES(%d,%s,%d) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",(int)$futureLesson->teacher_id,$rootNow,1));
$canonicalLockBase=rtrim(sys_get_temp_dir(),'/').'/dzn-rr-root-lock-'.bin2hex(random_bytes(6));
$canonicalLockMarker=$canonicalLockBase.'.locked';$canonicalLockRelease=$canonicalLockBase.'.release';
$canonicalLockHelper=dzn_rr_start_lock_helper(array(
    'DZN_RACE_LOCK_KIND'=>'teacher_root',
    'DZN_RACE_TEACHER_ID'=>(string)(int)$futureLesson->teacher_id,
    'DZN_RACE_LOCKED'=>$canonicalLockMarker,'DZN_RACE_RELEASE'=>$canonicalLockRelease,
));
$canonicalLockMarkerData=dzn_rr_wait_lock_marker($canonicalLockMarker,10.0);
dzn_rr_assert(($canonicalLockMarkerData['started_ok']??false)===true&&($canonicalLockMarkerData['lock_ok']??false)===true,'the Teacher-root helper must acquire the canonical scheduling root');
$canonicalExpiresAt=gmdate('Y-m-d H:i:s',time()+3);
dzn_rr_assert($wpdb->update($p.'lesson_reschedule_proposals',array('expires_at'=>$canonicalExpiresAt),array('uid'=>(string)$canonicalLockProposal['proposal_uid']))!==false,'the canonical-lock fixture must set a short effective deadline');
$canonicalExpiresRow=$wpdb->get_row($wpdb->prepare("SELECT id,expires_at FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$canonicalLockProposal['proposal_uid']));
$canonicalExpiryEpoch=strtotime((string)$canonicalExpiresRow->expires_at.' UTC');
$canonicalProposalId=(int)$canonicalExpiresRow->id;
$canonicalReleaser=dzn_rr_start_releaser($canonicalLockRelease,$canonicalExpiryEpoch+1.0);
$canonicalVersionsBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d",(int)$futureLesson->id));
$canonicalEventsBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_events WHERE lesson_id=%d",(int)$futureLesson->id));
$canonicalCommandsBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id=%d",(int)$futureLesson->id));
$canonicalReplacementsBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='replacement' AND archived_at IS NULL",(int)$futureLesson->term_id));
$canonicalCalendarBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs");
$canonicalNotificationsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications");
$canonicalHookLessonId=(int)$futureLesson->id;
$canonicalRootHookTimes=array('before'=>null,'held'=>null);
$canonicalBeforeRootHook=static function($operation,$lessonId,$teacherId)use(&$canonicalRootHookTimes,$canonicalHookLessonId):void{if((int)$lessonId===$canonicalHookLessonId&&$canonicalRootHookTimes['before']===null)$canonicalRootHookTimes['before']=microtime(true);};
$canonicalRootHeldHook=static function($operation,$lessonId,$teacherId)use(&$canonicalRootHookTimes,$canonicalHookLessonId):void{if((int)$lessonId===$canonicalHookLessonId&&$canonicalRootHookTimes['held']===null)$canonicalRootHookTimes['held']=microtime(true);};
add_action('dzn_phase_2a2n_before_teacher_root_lock',$canonicalBeforeRootHook,10,3);
add_action('dzn_phase_2a2n_teacher_root_held',$canonicalRootHeldHook,10,3);
wp_set_current_user($futureStudentUserId);
$canonicalDecisionStartedAt=microtime(true);
dzn_rr_assert($canonicalDecisionStartedAt<$canonicalExpiryEpoch-0.25,'the canonical-lock acceptance must begin before the effective deadline');
$canonicalDecisionError=null;
try{$service->decideForStudent((int)$futureLesson->student_id,(string)$canonicalLockProposal['proposal_uid'],'accept','reschedule-runtime-canonical-lock-decision-'.wp_generate_uuid4());}catch(Throwable $error){$canonicalDecisionError=$error;}finally{remove_action('dzn_phase_2a2n_before_teacher_root_lock',$canonicalBeforeRootHook,10);remove_action('dzn_phase_2a2n_teacher_root_held',$canonicalRootHeldHook,10);}
$canonicalDecisionEndedAt=microtime(true);
$canonicalHelperResult=dzn_rr_finish_helper($canonicalLockHelper);
$canonicalReleaserResult=dzn_rr_finish_releaser($canonicalReleaser);
@unlink($canonicalLockMarker);@unlink($canonicalLockRelease);
$canonicalHelperData=$canonicalHelperResult['result']??array();
$canonicalReleasedAt=(float)($canonicalHelperData['released_at']??0);
$canonicalCommitStartedAt=(float)($canonicalHelperData['commit_started_at']??0);
$canonicalCommitCompletedAt=(float)($canonicalHelperData['commit_completed_at']??0);
dzn_rr_assert($canonicalHelperResult['exit']===0&&($canonicalHelperData['ok']??false)===true&&($canonicalHelperData['started_ok']??false)===true&&($canonicalHelperData['lock_ok']??false)===true&&($canonicalHelperData['commit_ok']??false)===true&&($canonicalHelperData['timed_out']??true)===false&&$canonicalReleaserResult['exit']===0,'the Teacher-root helper/releaser must finish cleanly: '.$canonicalHelperResult['stdout'].$canonicalHelperResult['stderr'].$canonicalReleaserResult['stdout'].$canonicalReleaserResult['stderr']);
dzn_rr_assert($canonicalCommitStartedAt>0&&$canonicalCommitCompletedAt>$canonicalCommitStartedAt&&$canonicalCommitCompletedAt>$canonicalExpiryEpoch&&$canonicalReleasedAt===$canonicalCommitCompletedAt&&$canonicalDecisionEndedAt>$canonicalExpiryEpoch&&$canonicalDecisionEndedAt>=$canonicalCommitStartedAt&&$canonicalDecisionEndedAt>=$canonicalCommitCompletedAt-0.05,'the Teacher-root helper must record successful commit completion after the deadline before wait evidence is evaluated');
dzn_rr_assert($canonicalRootHookTimes['before']!==null&&$canonicalRootHookTimes['held']!==null&&$canonicalRootHookTimes['before']<$canonicalExpiryEpoch-0.05&&$canonicalRootHookTimes['held']>$canonicalExpiryEpoch&&$canonicalRootHookTimes['held']>$canonicalCommitStartedAt&&$canonicalRootHookTimes['held']>=$canonicalCommitCompletedAt-0.05&&$canonicalDecisionEndedAt>=$canonicalRootHookTimes['held'],'the decision must reach the actual Teacher-root lock acquisition before expiry and acquire it only after the holder committed past expiry');
dzn_rr_assert($canonicalDecisionError instanceof Throwable&&$canonicalDecisionError->getMessage()==='reschedule_proposal_expired','acceptance waiting on the canonical Teacher root past expiry must be refused');
$canonicalLockedState=$wpdb->get_row($wpdb->prepare("SELECT state,failure_code,pending_slot FROM {$p}lesson_reschedule_proposals WHERE id=%d LIMIT 1",$canonicalProposalId));
dzn_rr_assert($canonicalLockedState instanceof stdClass&&(string)$canonicalLockedState->state==='failed'&&(string)$canonicalLockedState->failure_code==='reschedule_proposal_expired'&&$canonicalLockedState->pending_slot===null,'acceptance waiting past expiry must close the proposal failed');
$canonicalCurrentVersion=$wpdb->get_row($wpdb->prepare("SELECT applicable_slot,superseded_at,starts_at_utc FROM {$p}canonical_lesson_schedule_versions WHERE id=%d LIMIT 1",(int)$futureLesson->version_id));
dzn_rr_assert($canonicalCurrentVersion instanceof stdClass&&(int)$canonicalCurrentVersion->applicable_slot===1&&$canonicalCurrentVersion->superseded_at===null&&(string)$canonicalCurrentVersion->starts_at_utc===gmdate('Y-m-d H:i:s',strtotime((string)$futureLesson->starts_at_utc.' UTC')),'the original schedule version must remain applicable and unchanged after rollback');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d",(int)$futureLesson->id))===$canonicalVersionsBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_events WHERE lesson_id=%d",(int)$futureLesson->id))===$canonicalEventsBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_commands WHERE lesson_id=%d",(int)$futureLesson->id))===$canonicalCommandsBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='replacement' AND archived_at IS NULL",(int)$futureLesson->term_id))===$canonicalReplacementsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs")===$canonicalCalendarBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications")===$canonicalNotificationsBefore,'acceptance crossing expiry at the canonical Teacher root must leave no revision, replacement, command, calendar job or notification');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs WHERE proposal_id=%d",$canonicalProposalId))===0,'the expired canonical-lock acceptance must queue no calendar job');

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

// Query positive controls on prefixed MariaDB tables: the two repository pending projections
// and the Administrator Teacher workspace tasks/bulkStats queries must return a real live
// pending proposal rather than silently returning an empty result from a bad table alias.
wp_set_current_user(1);
$adminUser=get_user_by('id',1);
if($adminUser instanceof WP_User){
    foreach(array('dzn_manage_teachers','dzn_manage_lessons','dzn_manage_canonical_lesson_schedules','dzn_manage_canonical_attendance_review')as$capability){
        if(!$adminUser->has_cap($capability))$adminUser->add_cap($capability);
    }
    wp_set_current_user(0);
    wp_set_current_user(1);
}
$futureCurrentVersion=$wpdb->get_row($wpdb->prepare("SELECT v.id,v.uid,v.starts_at_utc FROM {$p}canonical_lesson_schedule_versions v WHERE v.lesson_id=%d AND v.applicable_slot=1 AND v.superseded_at IS NULL LIMIT 1",(int)$futureLesson->id));
dzn_rr_assert($futureCurrentVersion instanceof stdClass,'the future lesson must still have a current applicable version for the positive controls');
$positiveSlot=null;
$positiveBase=strtotime((string)$futureCurrentVersion->starts_at_utc.' UTC');
for($offset=1;$offset<12;$offset++){
    $timestamp=$positiveBase+$offset*86400+3600;
    $start=gmdate('Y-m-d H:i:s',$timestamp);$end=gmdate('Y-m-d H:i:s',$timestamp+3600);
    if($start===(string)$futureCurrentVersion->starts_at_utc)continue;
    if($conflicts->studentConflict((int)$futureLesson->student_id,$start,$end,(int)$futureLesson->id))continue;
    if($occupancy->overlapping((int)$futureLesson->teacher_id,$start,$end,(int)$futureLesson->id))continue;
    $positiveSlot=array('start'=>$start,'date'=>gmdate('Y-m-d',$timestamp),'time'=>gmdate('H:i',$timestamp));break;
}
dzn_rr_assert(is_array($positiveSlot),'a conflict-free slot is required for the positive pending-proposal controls');
$positiveProposal=$service->proposeForTeacher((int)$futureLesson->teacher_id,'UTC',(string)$futureLesson->lesson_uid,(string)$futureCurrentVersion->uid,array(
    'timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$positiveSlot['date'],'local_time'=>$positiveSlot['time'],
),'reschedule-runtime-positive-pending-'.wp_generate_uuid4());
dzn_rr_assert((string)$positiveProposal['state']==='pending','the live pending positive-control proposal must start pending');
$positiveRepository=new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository();
$positiveStudentPending=$positiveRepository->pendingForStudent((int)$futureLesson->student_id);
$positiveTeacherPending=$positiveRepository->pendingForTeacher((int)$futureLesson->teacher_id);
dzn_rr_assert(!empty(array_filter($positiveStudentPending,static fn($row)=>(string)($row->uid??'')===(string)$positiveProposal['proposal_uid'])),'pendingForStudent must return the live proposal from prefixed tables');
dzn_rr_assert(!empty(array_filter($positiveTeacherPending,static fn($row)=>(string)($row->uid??'')===(string)$positiveProposal['proposal_uid'])),'pendingForTeacher must return the live proposal from prefixed tables');
$teacherWorkspaceService=new \Delnavazan\Platform\Core\Application\TeacherWorkspaceReadService();
$teacherDirectory=$teacherWorkspaceService->directory(false);
$positiveTeacherRecord=null;
foreach($teacherDirectory as$row)if((int)$row->id===(int)$futureLesson->teacher_id)$positiveTeacherRecord=$row;
dzn_rr_assert($positiveTeacherRecord instanceof stdClass&&(int)($positiveTeacherRecord->stats['pending_reschedules']??0)>=1,'TeacherWorkspaceReadService bulkStats must count the live pending proposal on prefixed tables');
$teacherTasksMethod=new ReflectionMethod($teacherWorkspaceService,'tasks');
$teacherTasksMethod->setAccessible(true);
$positiveTasks=$teacherTasksMethod->invoke($teacherWorkspaceService,$positiveTeacherRecord,null);
$positiveRescheduleTask=false;
foreach((array)$positiveTasks as$task){if(str_contains((string)($task['task']??''),'Replacement or reschedule lesson needs resolution'))$positiveRescheduleTask=true;}
dzn_rr_assert($positiveRescheduleTask,'TeacherWorkspaceReadService tasks must surface the live pending proposal from prefixed tables');

// A stale pending proposal must not suppress the attendance review queue, API count or Teacher
// absence attention. Use a synthetic Student evidence case on the new replacement Lesson's
// current applicable version and point the pending proposal at its real superseded version.
$dashboardService=new \Delnavazan\Platform\Core\Application\AcademyDashboardReadService();
$dashboardCountsMethod=new ReflectionMethod($dashboardService,'counts');
$dashboardCountsMethod->setAccessible(true);
wp_set_current_user(1);
$dashboardCountsBefore=$dashboardCountsMethod->invoke($dashboardService);
$syntheticCaseCreated=gmdate('Y-m-d H:i:s',time()-60);
$syntheticWindowEnd=gmdate('Y-m-d H:i:s',strtotime((string)$movedVersion->ends_at_utc.' UTC')+1800);
$syntheticCaseInsert=$wpdb->insert($p.'canonical_attendance_cases',array(
    'uid'=>\Delnavazan\Platform\Core\Support\Identifier::uid(),
    'lesson_id'=>(int)$newLesson->id,'schedule_version_id'=>(int)$movedVersion->id,
    'enrolment_id'=>(int)$newLesson->enrolment_id,'term_id'=>(int)$newLesson->term_id,
    'student_id'=>(int)$newLesson->student_id,'teacher_id'=>(int)$newLesson->teacher_id,
    'teacher_assignment_id'=>(int)$newLesson->teacher_assignment_id,
    'occurrence_start_utc'=>(string)$movedVersion->starts_at_utc,'occurrence_end_utc'=>(string)$movedVersion->ends_at_utc,
    'window_end_utc'=>$syntheticWindowEnd,'rule_version'=>(string)$caseBefore->rule_version,
    'cutover_policy_id'=>(int)$caseBefore->cutover_policy_id,'state'=>'ready_for_review','case_version'=>1,'latest_decision_id'=>null,
    'created_at'=>$syntheticCaseCreated,'created_by'=>1,'updated_at'=>$syntheticCaseCreated,'updated_by'=>1,
));
dzn_rr_assert($syntheticCaseInsert===1,'the stale-suppression fixture attendance case must insert');
$syntheticCaseId=(int)$wpdb->insert_id;
$syntheticEvidenceNow=gmdate('Y-m-d H:i:s');
$syntheticEvidenceInsert=$wpdb->insert($p.'canonical_attendance_evidence',array(
    'uid'=>\Delnavazan\Platform\Core\Support\Identifier::uid(),'case_id'=>$syntheticCaseId,
    'lesson_id'=>(int)$newLesson->id,'schedule_version_id'=>(int)$movedVersion->id,
    'source_kind'=>'student','evidence_kind'=>'attendance_claim','reason_code'=>'student_reports_missed_class',
    'observed_at'=>$syntheticEvidenceNow,'received_at'=>$syntheticEvidenceNow,
    'evidence_reference_digest'=>hash('sha256','runtime-stale-suppression:'.$syntheticCaseId),
    'created_at'=>$syntheticEvidenceNow,'created_by'=>1,
));
dzn_rr_assert($syntheticEvidenceInsert===1,'the stale-suppression fixture evidence must insert');
$suppressionKey='reschedule-runtime-stale-suppression-'.wp_generate_uuid4();
$suppressionProposal=$service->proposeForTeacher((int)$newLesson->teacher_id,'UTC',(string)$newLesson->uid,(string)$movedVersion->uid,$staleVersionInput,$suppressionKey);
dzn_rr_assert((string)$suppressionProposal['state']==='pending','the stale-suppression pending proposal must start pending');
$wpdb->update($p.'lesson_reschedule_proposals',array('schedule_version_id'=>(int)$realSupersededVersion->id,'created_at'=>gmdate('Y-m-d H:i:s',time()+2)),array('uid'=>(string)$suppressionProposal['proposal_uid']));
$attendanceRepository=new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository();
$reviewQueueAfterStale=$attendanceRepository->reviewQueue(250);
dzn_rr_assert(!empty(array_filter($reviewQueueAfterStale,static fn($row)=>(int)$row->id===$syntheticCaseId)),'a stale pending proposal must not suppress the canonical attendance review queue');
$reviewDetailedAfterStale=$attendanceRepository->reviewQueueDetailed(250,array('class_type'=>'replacement'));
dzn_rr_assert(!empty(array_filter($reviewDetailedAfterStale,static fn($row)=>(int)$row->id===$syntheticCaseId)),'a stale pending proposal must not suppress the detailed attendance review queue');
wp_set_current_user(1);
$dashboardCountsAfter=$dashboardCountsMethod->invoke($dashboardService);
dzn_rr_assert((int)($dashboardCountsAfter['attendance']??0)===(int)($dashboardCountsBefore['attendance']??0)+1,'the Administrator attendance count must include a case with only a stale pending proposal');
dzn_rr_assert((int)($dashboardCountsAfter['reschedules']??0)===(int)($dashboardCountsBefore['reschedules']??0),'the Administrator reschedule count must exclude the stale pending proposal');
$termAllowanceOriginal=(int)$wpdb->get_var($wpdb->prepare("SELECT replacement_allowance FROM {$p}terms WHERE id=%d LIMIT 1",(int)$newLesson->term_id));
$termReplacementLessons=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE term_id=%d AND lesson_type='replacement' AND archived_at IS NULL",(int)$newLesson->term_id));
$termAllowanceNeeded=$termReplacementLessons+1;
if($termAllowanceOriginal<$termAllowanceNeeded)$wpdb->update($p.'terms',array('replacement_allowance'=>$termAllowanceNeeded),array('id'=>(int)$newLesson->term_id));
wp_set_current_user($teacherUserId);
$teacherAbsenceRows=(new \Delnavazan\Platform\Core\Application\TeacherAbsenceAttentionReadService())->own();
$teacherAbsenceFound=false;
foreach($teacherAbsenceRows as$row){if((int)($row['case_id']??0)===$syntheticCaseId)$teacherAbsenceFound=true;}
dzn_rr_assert($teacherAbsenceFound,'Teacher absence attention must include a case whose only pending proposal is stale');
$wpdb->update($p.'lesson_reschedule_proposals',array('schedule_version_id'=>(int)$movedVersion->id),array('uid'=>(string)$suppressionProposal['proposal_uid']));
$reviewQueueActionable=$attendanceRepository->reviewQueue(250);
dzn_rr_assert(empty(array_filter($reviewQueueActionable,static fn($row)=>(int)$row->id===$syntheticCaseId)),'a genuinely actionable pending proposal must suppress the canonical attendance review queue');
$reviewDetailedActionable=$attendanceRepository->reviewQueueDetailed(250,array('class_type'=>'replacement'));
dzn_rr_assert(empty(array_filter($reviewDetailedActionable,static fn($row)=>(int)$row->id===$syntheticCaseId)),'a genuinely actionable pending proposal must suppress the detailed attendance review queue');
wp_set_current_user(1);
$dashboardCountsActionable=$dashboardCountsMethod->invoke($dashboardService);
dzn_rr_assert((int)($dashboardCountsActionable['attendance']??0)===(int)($dashboardCountsBefore['attendance']??0)&&(int)($dashboardCountsActionable['reschedules']??0)===(int)($dashboardCountsBefore['reschedules']??0)+1,'an actionable pending proposal must suppress the Administrator attendance count and add to the reschedule count');
wp_set_current_user($teacherUserId);
$teacherAbsenceRowsActionable=(new \Delnavazan\Platform\Core\Application\TeacherAbsenceAttentionReadService())->own();
$teacherAbsenceFoundActionable=false;
foreach($teacherAbsenceRowsActionable as$row){if((int)($row['case_id']??0)===$syntheticCaseId)$teacherAbsenceFoundActionable=true;}
dzn_rr_assert(!$teacherAbsenceFoundActionable,'Teacher absence attention must exclude a case suppressed by a genuinely actionable pending proposal');
if($termAllowanceOriginal<$termAllowanceNeeded)$wpdb->update($p.'terms',array('replacement_allowance'=>$termAllowanceOriginal),array('id'=>(int)$newLesson->term_id));
$wpdb->delete($p.'canonical_attendance_evidence',array('case_id'=>$syntheticCaseId));
$wpdb->delete($p.'canonical_attendance_cases',array('id'=>$syntheticCaseId));
$wpdb->update($p.'lesson_reschedule_proposals',array('schedule_version_id'=>(int)$realSupersededVersion->id),array('uid'=>(string)$suppressionProposal['proposal_uid']));
wp_set_current_user($studentUserId);
try{$service->decideForStudent((int)$newLesson->student_id,(string)$suppressionProposal['proposal_uid'],'reject','reschedule-runtime-stale-suppression-close-'.wp_generate_uuid4());}catch(Throwable $error){}
$suppressionClosed=$wpdb->get_row($wpdb->prepare("SELECT id,state,failure_code FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$suppressionProposal['proposal_uid']));
dzn_rr_assert($suppressionClosed instanceof stdClass&&(string)$suppressionClosed->state==='failed'&&(string)$suppressionClosed->failure_code==='stale_schedule_version','the stale suppression fixture must close failed with stale_schedule_version');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications WHERE proposal_id=%d",(int)$suppressionClosed->id))===0,'the stale suppression fixture must close without Teacher notices');

// Two-connection release-first rejection: the helper holds the Student scheduling root, waits
// until the Student rejection is blocked on that lock, performs a real canonical release in the
// same transaction and commits. Rejection must then revalidate the exact schedule version under
// the lock and close stale with no rejection event and no Teacher notices.
$releaseRejectLessonQuery=$wpdb->prepare(
    "SELECT l.id,l.uid lesson_uid,l.teacher_id,l.student_id,l.enrolment_id,l.term_id,l.teacher_assignment_id,
            v.id version_id,v.uid version_uid
     FROM {$p}lessons l
     INNER JOIN {$p}terms t ON t.id=l.term_id AND t.lifecycle_state='current' AND t.applicable_slot=1 AND t.archived_at IS NULL
     INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL
     WHERE l.record_model='canonical_term_lesson_v1' AND l.lesson_type='standard' AND l.lifecycle_state='authorised' AND l.archived_at IS NULL
       AND l.id NOT IN (%d,%d,%d)
       AND v.starts_at_utc>DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY)
       AND NOT EXISTS (SELECT 1 FROM {$p}commercial_offers o WHERE o.anchor_term_id=l.term_id AND o.source_kind='direct_term' AND o.state IN ('issued','accepted'))
       AND NOT EXISTS (SELECT 1 FROM {$p}lesson_reschedule_proposals r WHERE r.lesson_id=l.id AND r.state IN ('pending','committing','accepted'))
     ORDER BY l.id ASC LIMIT 1",
    (int)$originId,(int)$futureLessonId,(int)$newLessonId
);
$releaseRejectLesson=$wpdb->get_row($releaseRejectLessonQuery);
$releaseRejectQueryError=(string)$wpdb->last_error;
dzn_rr_assert($releaseRejectQueryError==='','the release-first candidate query must execute cleanly: '.$releaseRejectQueryError);
dzn_rr_assert($releaseRejectLesson instanceof stdClass,'a scheduled non-direct future canonical Lesson is required for the two-connection rejection proof');
$releaseRejectSlot=null;
$releaseRejectBase=strtotime((string)$newSlot['start'].' UTC');
for($offset=0;$offset<8;$offset++){
    $timestamp=$releaseRejectBase+$offset*86400+7200;
    $start=gmdate('Y-m-d H:i:s',$timestamp);$end=gmdate('Y-m-d H:i:s',$timestamp+3600);
    if($conflicts->studentConflict((int)$releaseRejectLesson->student_id,$start,$end,(int)$releaseRejectLesson->id))continue;
    if($occupancy->overlapping((int)$releaseRejectLesson->teacher_id,$start,$end,(int)$releaseRejectLesson->id))continue;
    $releaseRejectSlot=array('start'=>$start,'date'=>gmdate('Y-m-d',$timestamp),'time'=>gmdate('H:i',$timestamp));break;
}
dzn_rr_assert(is_array($releaseRejectSlot),'a conflict-free slot is required for the rejection serialization proof');
$releaseRejectInput=array('timezone'=>'UTC','calendar'=>'gregorian','local_date'=>$releaseRejectSlot['date'],'local_time'=>$releaseRejectSlot['time']);
$releaseRejectProposal=$service->proposeForTeacher((int)$releaseRejectLesson->teacher_id,'UTC',(string)$releaseRejectLesson->lesson_uid,(string)$releaseRejectLesson->version_uid,$releaseRejectInput,'reschedule-runtime-release-reject-'.wp_generate_uuid4());
dzn_rr_assert((string)$releaseRejectProposal['state']==='pending','the release-first rejection proposal must start pending');
$wpdb->query($wpdb->prepare("INSERT INTO {$p}student_schedule_roots(student_id,created_at,created_by) VALUES(%d,%s,%d) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",(int)$releaseRejectLesson->student_id,gmdate('Y-m-d H:i:s'),1));
$releaseRejectBasePath=rtrim(sys_get_temp_dir(),'/').'/dzn-rr-release-reject-'.bin2hex(random_bytes(6));
$releaseRejectMarker=$releaseRejectBasePath.'.locked';$releaseRejectRelease=$releaseRejectBasePath.'.release';$releaseRejectReachedMarker=$releaseRejectBasePath.'.reached';
$releaseRejectHelper=dzn_rr_start_lock_helper(array(
    'DZN_RACE_LOCK_KIND'=>'student_root_release',
    'DZN_RACE_STUDENT_ID'=>(string)(int)$releaseRejectLesson->student_id,
    'DZN_RACE_LESSON_ID'=>(string)(int)$releaseRejectLesson->id,
    'DZN_RACE_VERSION_ID'=>(string)(int)$releaseRejectLesson->version_id,
    'DZN_RACE_ACTOR_USER_ID'=>(string)(int)$systemUserId,
    'DZN_RACE_LOCKED'=>$releaseRejectMarker,'DZN_RACE_RELEASE'=>$releaseRejectRelease,
));
$releaseRejectMarkerData=dzn_rr_wait_lock_marker($releaseRejectMarker,10.0);
dzn_rr_assert(($releaseRejectMarkerData['started_ok']??false)===true&&($releaseRejectMarkerData['lock_ok']??false)===true,'the Student-root release helper must acquire the canonical scheduling root before rejection');
$releaseRejectProposalId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",(string)$releaseRejectProposal['proposal_uid']));
$releaseRejectNotificationsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications");
$releaseRejectCalendarBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs");
$releaseRejectStudentUserId=dzn_rr_principal((int)$releaseRejectLesson->student_id,'student');
$releaseRejectDecisionKey='reschedule-runtime-release-reject-decision-'.wp_generate_uuid4();
$releaseRejectRejectionHelper=dzn_rr_start_lock_helper(array(
    'DZN_RACE_LOCK_KIND'=>'student_rejection',
    'DZN_RACE_STUDENT_ID'=>(string)(int)$releaseRejectLesson->student_id,
    'DZN_RACE_ACTOR_USER_ID'=>(string)(int)$releaseRejectStudentUserId,
    'DZN_RACE_PROPOSAL_UID'=>(string)$releaseRejectProposal['proposal_uid'],
    'DZN_RACE_DECISION_KEY'=>$releaseRejectDecisionKey,
    'DZN_RACE_LOCKED'=>$releaseRejectReachedMarker,
));
$releaseRejectReachedData=dzn_rr_wait_lock_marker($releaseRejectReachedMarker,10.0);
dzn_rr_assert(($releaseRejectReachedData['kind']??'')==='student_rejection'&&($releaseRejectReachedData['hook']??'')==='dzn_reschedule_before_student_root_lock'&&($releaseRejectReachedData['reached_lock_boundary']??false)===true,'the rejection process must reach the actual Student-root lock boundary before the holder is released');
$releaseRejectReachedAt=(float)($releaseRejectReachedData['reached_at']??0);
dzn_rr_assert($releaseRejectReachedAt>=(float)($releaseRejectMarkerData['locked_at']??PHP_FLOAT_MAX),'the Student-root holder must still be holding the root when rejection reaches the lock boundary');
dzn_rr_assert($wpdb->query($wpdb->prepare("SELECT 1"))!==false,'the runtime database connection must remain available while rejection waits');
dzn_rr_assert(@file_put_contents($releaseRejectRelease,'go')!==false,'releasing the Student-root holder after the rejection lock-boundary handshake must succeed');
$releaseRejectHelperResult=dzn_rr_finish_helper($releaseRejectHelper);
$releaseRejectRejectionResult=dzn_rr_finish_helper($releaseRejectRejectionHelper);
@unlink($releaseRejectMarker);@unlink($releaseRejectRelease);@unlink($releaseRejectReachedMarker);
$releaseRejectHelperData=$releaseRejectHelperResult['result']??array();
$releaseRejectRejectionData=$releaseRejectRejectionResult['result']??array();
$releaseRejectCommitStartedAt=(float)($releaseRejectHelperData['commit_started_at']??0);
$releaseRejectCommitCompletedAt=(float)($releaseRejectHelperData['commit_completed_at']??0);
$releaseRejectDecisionStartedAt=(float)($releaseRejectRejectionData['started_at']??0);
$releaseRejectDecisionEndedAt=(float)($releaseRejectRejectionData['ended_at']??0);
dzn_rr_assert($releaseRejectHelperResult['exit']===0&&($releaseRejectHelperData['ok']??false)===true&&($releaseRejectHelperData['started_ok']??false)===true&&($releaseRejectHelperData['lock_ok']??false)===true&&($releaseRejectHelperData['action_ok']??false)===true&&($releaseRejectHelperData['commit_ok']??false)===true&&($releaseRejectHelperData['timed_out']??true)===false,'the release-first holder/helper must acquire the Student root, perform the canonical release and commit cleanly: '.$releaseRejectHelperResult['stdout'].$releaseRejectHelperResult['stderr']);
dzn_rr_assert($releaseRejectRejectionResult['exit']===0&&($releaseRejectRejectionData['ok']??false)===true&&($releaseRejectRejectionData['reached_lock_boundary']??false)===true,'the release-first rejection helper must reach the actual Student-root lock boundary: '.$releaseRejectRejectionResult['stdout'].$releaseRejectRejectionResult['stderr']);
dzn_rr_assert($releaseRejectDecisionStartedAt<$releaseRejectReachedAt&&$releaseRejectReachedAt<$releaseRejectCommitStartedAt&&$releaseRejectDecisionEndedAt>$releaseRejectCommitStartedAt&&$releaseRejectDecisionEndedAt>=$releaseRejectCommitCompletedAt-0.05,'the Student rejection must reach the lock boundary before release and finish only after the concurrent canonical release commits');
dzn_rr_assert($releaseRejectCommitCompletedAt>$releaseRejectCommitStartedAt,'the release-first helper must record successful commit completion after commit start');
dzn_rr_assert(($releaseRejectRejectionData['error']??'')==='stale_schedule_version','release-first rejection must refuse with stale_schedule_version after revalidating under the Student root');
$releaseRejectRow=$wpdb->get_row($wpdb->prepare("SELECT state,failure_code FROM {$p}lesson_reschedule_proposals WHERE id=%d LIMIT 1",$releaseRejectProposalId));
dzn_rr_assert($releaseRejectRow instanceof stdClass&&(string)$releaseRejectRow->state==='failed'&&(string)$releaseRejectRow->failure_code==='stale_schedule_version','release-first rejection must close the proposal failed with stale_schedule_version');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_events WHERE proposal_id=%d AND event_type='rejected'",$releaseRejectProposalId))===0,'release-first rejection must record no rejected event');
dzn_rr_assert((int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications")===$releaseRejectNotificationsBefore&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs")===$releaseRejectCalendarBefore,'release-first rejection must queue no Teacher notice or calendar job');
$releaseRejectVersion=$wpdb->get_row($wpdb->prepare("SELECT applicable_slot,superseded_at FROM {$p}canonical_lesson_schedule_versions WHERE id=%d LIMIT 1",(int)$releaseRejectLesson->version_id));
dzn_rr_assert($releaseRejectVersion instanceof stdClass&&$releaseRejectVersion->superseded_at!==null&&(int)$releaseRejectVersion->applicable_slot!==1&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d AND applicable_slot=1 AND superseded_at IS NULL",(int)$releaseRejectLesson->id))===0,'the concurrent canonical release must commit without a successor version');

// A real released-without-successor schedule from the disposable fixture must still retain
// Teacher failure evidence (LEFT JOIN, not an inner join that silently drops the row), leave
// pending lists, refuse Student decisions without notices, and report a closed replay notice.
$releasedCandidate=$wpdb->get_row(
    "SELECT l.id,l.uid lesson_uid,l.teacher_id,l.student_id,l.enrolment_id,l.term_id,l.teacher_assignment_id,
            v.id version_id,v.uid version_uid
     FROM {$p}lessons l
     INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.superseded_at IS NOT NULL AND v.applicable_slot IS NULL
     WHERE l.record_model='canonical_term_lesson_v1' AND l.lifecycle_state='authorised' AND l.archived_at IS NULL
       AND NOT EXISTS (SELECT 1 FROM {$p}canonical_lesson_schedule_versions av WHERE av.lesson_id=l.id AND av.applicable_slot=1)
       AND NOT EXISTS (SELECT 1 FROM {$p}lesson_reschedule_proposals r WHERE r.lesson_id=l.id AND r.state IN ('pending','committing','accepted'))
     ORDER BY l.id DESC,v.id DESC LIMIT 1"
);
dzn_rr_assert($releasedCandidate instanceof stdClass,'the disposable fixture released-without-successor canonical Lesson is required');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d AND applicable_slot=1 AND superseded_at IS NULL",(int)$releasedCandidate->id))===0,'the released fixture must have no successor applicable schedule version');
$releasedVersionRow=$wpdb->get_row($wpdb->prepare("SELECT applicable_slot,superseded_at FROM {$p}canonical_lesson_schedule_versions WHERE id=%d LIMIT 1",(int)$releasedCandidate->version_id));
dzn_rr_assert($releasedVersionRow instanceof stdClass&&$releasedVersionRow->superseded_at!==null&&(int)$releasedVersionRow->applicable_slot!==1,'the released schedule version must be superseded without a successor');
$releasedStartTs=strtotime((string)$movedVersion->starts_at_utc.' UTC')+86400;
$releasedStarts=gmdate('Y-m-d H:i:s',$releasedStartTs);
$releasedEnds=gmdate('Y-m-d H:i:s',$releasedStartTs+1800);
$releasedOccupied=gmdate('Y-m-d H:i:s',$releasedStartTs+2700);
$releasedNow=gmdate('Y-m-d H:i:s');
$releasedKey='reschedule-runtime-released-proposal-'.wp_generate_uuid4();
$releasedDigest=hash('sha256',$releasedKey);
$releasedUid=\Delnavazan\Platform\Core\Support\Identifier::uid();
$releasedProposalId=$positiveRepository->insertProposal(array(
    'uid'=>$releasedUid,'lesson_id'=>(int)$releasedCandidate->id,'schedule_version_id'=>(int)$releasedCandidate->version_id,
    'teacher_id'=>(int)$releasedCandidate->teacher_id,'student_id'=>(int)$releasedCandidate->student_id,
    'enrolment_id'=>(int)$releasedCandidate->enrolment_id,'term_id'=>(int)$releasedCandidate->term_id,
    'teacher_assignment_id'=>(int)$releasedCandidate->teacher_assignment_id,
    'proposed_starts_at_utc'=>$releasedStarts,'proposed_ends_at_utc'=>$releasedEnds,'proposed_occupied_ends_at_utc'=>$releasedOccupied,
    'duration_minutes'=>30,'buffer_minutes'=>15,'schedule_timezone'=>'UTC',
    'local_wall_date'=>gmdate('Y-m-d',$releasedStartTs),'local_wall_time'=>gmdate('H:i:s',$releasedStartTs),
    'state'=>'pending','pending_slot'=>1,'command_key_digest'=>$releasedDigest,'command_payload_digest'=>hash('sha256','released-runtime-payload:'.$releasedDigest),
    'decision_key_digest'=>null,'decided_at'=>null,'decided_by'=>null,'failure_code'=>null,'result_schedule_version_id'=>null,
    'expires_at'=>gmdate('Y-m-d H:i:s',time()+3600),'version'=>1,
    'created_at'=>$releasedNow,'created_by'=>1,'updated_at'=>$releasedNow,'updated_by'=>1,
));
dzn_rr_assert($releasedProposalId>0,'the released-schedule fixture proposal must insert');
$releasedProposal=array('proposal_uid'=>$releasedUid,'state'=>'pending');
$releasedTeacherUserId=dzn_rr_principal((int)$releasedCandidate->teacher_id,'teacher');
$wpdb->update($p.'teachers',array('timezone'=>'UTC'),array('id'=>(int)$releasedCandidate->teacher_id));
$releasedTeacher=get_user_by('id',$releasedTeacherUserId);
if($releasedTeacher instanceof WP_User)$releasedTeacher->add_cap('dzn_view_own_portal_schedule');
wp_set_current_user($releasedTeacherUserId);
$releasedAttention=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->own();
$releasedAttentionRow=null;
foreach($releasedAttention as$row){if((string)($row['proposal_uid']??'')===(string)$releasedUid)$releasedAttentionRow=$row;}
dzn_rr_assert(is_array($releasedAttentionRow)&&(string)$releasedAttentionRow['proposal_state']==='failed'&&(string)$releasedAttentionRow['failure_code']==='stale_schedule_version'&&(string)($releasedAttentionRow['schedule_version_uid']??'')==='','Teacher attention must retain the stale failure when no current schedule remains');
$releasedPending=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->ownPending();
dzn_rr_assert(empty(array_filter($releasedPending,static fn($row)=>(string)($row['proposal_uid']??'')===(string)$releasedUid)),'a released-schedule pending proposal must not remain actionable for the Teacher');
dzn_rr_assert(empty(array_filter($positiveRepository->pendingForTeacher((int)$releasedCandidate->teacher_id),static fn($row)=>(string)($row->uid??'')===(string)$releasedUid)),'released-schedule stale rows must leave the repository pending projection');
dzn_rr_assert(empty(array_filter($positiveRepository->pendingForStudent((int)$releasedCandidate->student_id),static fn($row)=>(string)($row->uid??'')===(string)$releasedUid)),'released-schedule stale rows must leave the Student repository pending projection');
$releasedReplay=$service->proposeForTeacher((int)$releasedCandidate->teacher_id,'UTC',(string)$releasedCandidate->lesson_uid,(string)$releasedCandidate->version_uid,array(
    'timezone'=>'UTC','calendar'=>'gregorian','local_date'=>gmdate('Y-m-d',$releasedStartTs),'local_time'=>gmdate('H:i',$releasedStartTs),
),$releasedKey);
$releasedNotice=$proposalOutcomeMethod->invoke(null,$releasedReplay);
dzn_rr_assert(($releasedReplay['idempotent']??false)===true&&(string)$releasedReplay['state']==='failed'&&(string)$releasedReplay['failure_code']==='stale_schedule_version'&&$releasedNotice[1]===true&&str_contains((string)$releasedNotice[0],'دیگر در انتظار پاسخ هنرجو نیست'),'a released-schedule Teacher replay must report the closed failed state, not Student visibility');
$releasedStudentUserId=dzn_rr_principal((int)$releasedCandidate->student_id,'student');
wp_set_current_user($releasedStudentUserId);
$releasedDecisionError=null;
try{$service->decideForStudent((int)$releasedCandidate->student_id,$releasedUid,'reject','reschedule-runtime-released-decision-'.wp_generate_uuid4());}catch(Throwable $error){$releasedDecisionError=$error;}
$releasedClosedRow=$wpdb->get_row($wpdb->prepare("SELECT id,state,failure_code FROM {$p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1",$releasedUid));
dzn_rr_assert($releasedDecisionError instanceof Throwable&&$releasedDecisionError->getMessage()==='stale_schedule_version'&&$releasedClosedRow instanceof stdClass&&(string)$releasedClosedRow->state==='failed'&&(string)$releasedClosedRow->failure_code==='stale_schedule_version','a released-schedule Student decision must close failed with stale_schedule_version');
dzn_rr_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_notifications WHERE proposal_id=%d",(int)$releasedClosedRow->id))===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lesson_reschedule_calendar_jobs WHERE proposal_id=%d",(int)$releasedClosedRow->id))===0,'a released-schedule refusal must queue no Teacher notice or calendar job');
wp_set_current_user($releasedTeacherUserId);
$releasedFailedAttention=(new \Delnavazan\Platform\Core\Application\TeacherRescheduleAttentionReadService())->own();
$releasedFailedRow=null;
foreach($releasedFailedAttention as$row){if((string)($row['proposal_uid']??'')===(string)$releasedUid)$releasedFailedRow=$row;}
dzn_rr_assert(is_array($releasedFailedRow)&&(string)$releasedFailedRow['proposal_state']==='failed'&&(string)$releasedFailedRow['failure_code']==='stale_schedule_version','Teacher attention must retain a failed closed proposal after its schedule is released');

echo "Lesson replacement runtime: PASS\n";
