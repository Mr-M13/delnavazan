<?php
/**
 * Disposable production-path proof for the interim attendance and completion policy.
 *
 * Synthetic local data only. Run inside the offline WordPress/MariaDB harness:
 *   DZN_INTERIM_ATTENDANCE_RUNTIME=authority wp eval-file .../interim-attendance-completion-runtime.php
 */
if(getenv('DZN_INTERIM_ATTENDANCE_RUNTIME')!=='authority'||!defined('WP_CLI')||!WP_CLI||!in_array(wp_get_environment_type(),array('local','development'),true)){fwrite(STDERR,"Interim attendance runtime refused.\n");exit(1);}
use Delnavazan\Platform\Core\Application\{AdminAttendanceConfirmationService,CanonicalAcademyObligationService,CanonicalAttendanceIntakeService,CanonicalEnrolmentLifecycleService,CanonicalLessonAuthorityService,CanonicalLessonCompletionPolicy,CanonicalLessonDeliveryReadService,CanonicalLessonDeliveryService,CanonicalLessonDeliveryValidator,CanonicalLessonScheduleService,CanonicalTermAuthorityService,Finance\LessonPayabilityService,TeacherAcceptingStateService,TeacherAssignmentService,TeacherAvailabilityService,TeacherService,TeachingEligibilityService};
use Delnavazan\Platform\Integrations\LessonCompletionAutomationWorker;

global $wpdb;$p=$wpdb->prefix.'dzn_';
function dzn_ic_assert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function dzn_ic_key(string $label):string{return 'dzn-interim-'.$label.'-'.wp_generate_uuid4();}
function dzn_ic_evidence(string $reference):array{return array('evidence_channel'=>'staff_record','evidence_reference'=>$reference,'evidence_at'=>gmdate('Y-m-d H:i:s'));}
function dzn_ic_rejected(callable $call,string $expected,string $message):void{$caught=null;try{$call();}catch(Throwable$e){$caught=$e;}dzn_ic_assert($caught!==null,$message.' was accepted');dzn_ic_assert($caught->getMessage()===$expected,$message.' rejected with an unexpected error: '.$caught->getMessage());}
$fixture=get_option('dzn_phase_2a2j_fixture');
dzn_ic_assert(is_array($fixture)&&count($fixture['sources']??array())>=8,'Phase-J production fixture required');
wp_set_current_user(1);
foreach(array('canonical_attendance_conflicts','canonical_attendance_case_anomalies','canonical_attendance_decisions','canonical_attendance_commands','canonical_attendance_evidence','canonical_attendance_cases','canonical_attendance_cutover_policies')as$table)dzn_ic_assert($wpdb->query("DELETE FROM {$p}{$table}")!==false,'Failed to reset disposable attendance storage: '.$table);

$lessons=new CanonicalLessonAuthorityService();$enrolments=new CanonicalEnrolmentLifecycleService();$terms=new CanonicalTermAuthorityService();
$assignments=new TeacherAssignmentService();$schedules=new CanonicalLessonScheduleService();$availability=new TeacherAvailabilityService();
$accepting=new TeacherAcceptingStateService();$intake=new CanonicalAttendanceIntakeService();$delivery=new CanonicalLessonDeliveryService();
$deliveryRead=new CanonicalLessonDeliveryReadService();

$allocate=static function() use($wpdb,$p):int{
    $id=(int)$wpdb->get_var("SELECT e.id FROM {$p}enrolments e WHERE e.lifecycle_state='authorised' AND NOT EXISTS(SELECT 1 FROM {$p}terms t WHERE t.enrolment_id=e.id AND t.record_model='canonical_enrolment_term_v1') ORDER BY e.id LIMIT 1");
    if($id<1)throw new RuntimeException('no_available_source');
    return $id;
};
$chain=function() use($allocate,$enrolments,$terms,$assignments,$availability,$accepting,$wpdb,$p):array{
    $id=$allocate();
    $enrolments->activate($id,'authorised',dzn_ic_evidence('activate'),dzn_ic_key('activate'));
    $term=$terms->create($id,null,null,dzn_ic_evidence('term'),dzn_ic_key('term'));
    $terms->activate((int)$term['term_id'],'authorised',dzn_ic_evidence('term-active'),dzn_ic_key('term-active'));
    $assignment=$assignments->assignInitial($id,dzn_ic_key('assignment'));
    $course=(int)$wpdb->get_var($wpdb->prepare("SELECT course_id FROM {$p}enrolments WHERE id=%d",$id));
    $teacher=(int)(new TeacherService())->create(array('display_name'=>'Synthetic Interim Teacher','email'=>'interim-'.wp_generate_uuid4().'@dzn.invalid'));
    $now=gmdate('Y-m-d H:i:s');
    dzn_ic_assert($wpdb->insert($p.'teacher_onboarding_states',array('teacher_id'=>$teacher,'state'=>'active','readiness_state'=>'ready','profile_state'=>'complete','availability_state'=>'complete','agreement_state'=>'not_required','activated_at'=>$now,'version'=>1,'created_at'=>$now,'updated_at'=>$now,'created_by'=>1,'updated_by'=>1))!==false,'Teacher onboarding fixture failed');
    $accepting->set(array('teacher_id'=>$teacher,'state'=>'accepting','reason_code'=>'synthetic_provision'));
    $availability->setProfile(array('teacher_id'=>$teacher,'timezone'=>'UTC','status'=>'active','reason_code'=>'synthetic_provision'));
    for($weekday=1;$weekday<=7;$weekday++)$availability->setRecurringRule(array('teacher_id'=>$teacher,'timezone'=>'UTC','weekday'=>$weekday,'local_start_time'=>'00:00:00','local_end_time'=>'23:59:59','state'=>'requestable','status'=>'active','reason_code'=>'synthetic_provision'));
    (new TeachingEligibilityService())->setEligibility(array('teacher_id'=>$teacher,'course_id'=>$course,'status'=>'active','reason_code'=>'synthetic_provision'));
    $moved=$assignments->replace($id,$teacher,array('expected_assignment_id'=>(int)$assignment['assignment_id'],'route'=>'staff_attestation','evidence_channel'=>'phone','evidence_reference'=>'interim-'.$teacher,'evidence_at'=>gmdate('Y-m-d H:i:s')),dzn_ic_key('isolate'));
    $student=(int)$wpdb->get_var($wpdb->prepare("SELECT student_id FROM {$p}enrolments WHERE id=%d",$id));
    return array('enrolment_id'=>$id,'term_id'=>(int)$term['term_id'],'assignment_id'=>(int)$moved['assignment_id'],'student_id'=>$student,'teacher_id'=>$teacher);
};
$occurrence=function(array $chain,string $label,int $durationMinutes,?string $wall=null,string $timezone='UTC') use($lessons,$schedules,$wpdb,$p):array{
    $lessonId=(int)$lessons->createStandard((int)$chain['term_id'],(int)$chain['assignment_id'],dzn_ic_evidence($label),dzn_ic_key($label))['lesson_id'];
    $wall??=gmdate('Y-m-d H:i:s',strtotime('+6 seconds'));
    $scheduled=$schedules->schedule($lessonId,(int)$chain['assignment_id'],array('schedule_timezone'=>$timezone,'local_wall_date'=>substr($wall,0,10),'local_wall_time'=>substr($wall,11),'duration_minutes'=>$durationMinutes,'reason_code'=>'synthetic_schedule')+dzn_ic_evidence('schedule-'.$label),dzn_ic_key('schedule-'.$label));
    $version=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_schedule_versions WHERE id=%d",(int)$scheduled['schedule_version_id']));
    return array('lesson_id'=>$lessonId,'version_id'=>(int)$version->id,'start'=>(string)$version->starts_at_utc,'end'=>(string)$version->ends_at_utc);
};
$lessonState=static function(int $lessonId) use($wpdb,$p):string{return(string)$wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d",$lessonId));};
$events=static function(int $lessonId) use($wpdb,$p):array{return$wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d ORDER BY event_sequence,id",$lessonId))?:array();};
$outcome=static function(int $lessonId) use($wpdb,$p){return$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d AND applicable_slot=1",$lessonId));};
$caseFor=static function(int $lessonId,int $versionId) use($wpdb,$p):?object{return$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d",$lessonId,$versionId));};
$user=static function(string $login,string $email,string $role='subscriber'):int{
    $id=wp_insert_user(array('user_login'=>$login,'user_pass'=>wp_generate_password(32,true,true),'user_email'=>$email,'role'=>$role));
    if(is_wp_error($id))throw new RuntimeException('Synthetic principal user creation failed');
    return (int)$id;
};
$principalLinks=static function(array $chain,int $studentUser,int $teacherUser) use($wpdb,$p):array{
    $now=gmdate('Y-m-d H:i:s');
    $existingTeacher=(int)$wpdb->get_var($wpdb->prepare("SELECT wordpress_user_id FROM {$p}teacher_principal_links WHERE teacher_id=%d AND status='active' AND revoked_at IS NULL LIMIT 1",(int)$chain['teacher_id']));
    if($existingTeacher>0)$teacherUser=$existingTeacher;
    elseif($wpdb->insert($p.'teacher_principal_links',array('teacher_id'=>(int)$chain['teacher_id'],'wordpress_user_id'=>$teacherUser,'status'=>'active','linked_at'=>$now,'linked_by'=>1))===false)throw new RuntimeException('Teacher principal link fixture failed');
    $existingStudent=(int)$wpdb->get_var($wpdb->prepare("SELECT wordpress_user_id FROM {$p}student_principal_links WHERE student_id=%d AND status='active' AND revoked_at IS NULL AND active_slot=1 LIMIT 1",(int)$chain['student_id']));
    if($existingStudent>0)$studentUser=$existingStudent;
    elseif($wpdb->insert($p.'student_principal_links',array('student_id'=>(int)$chain['student_id'],'wordpress_user_id'=>$studentUser,'status'=>'active','link_sequence'=>1,'active_slot'=>1,'version'=>1,'verification_basis'=>'runtime_fixture','evidence_channel'=>'authenticated_platform','evidence_reference'=>'interim-runtime-'.$studentUser,'evidence_at'=>$now,'linked_at'=>$now,'linked_by'=>1,'updated_at'=>$now,'updated_by'=>1))===false)throw new RuntimeException('Student principal link fixture failed');
    return array('student'=>$studentUser,'teacher'=>$teacherUser);
};

// One prospective cutover admits every claim below; occurrences start after it.
$intake->recordCutoverPolicy(gmdate('Y-m-d H:i:s',strtotime('+2 seconds')),dzn_ic_key('cutover'));
$chains=array();foreach(array('presumed','future','outcome','claim','reconcile','dispute','dst','released')as$label)$chains[$label]=$chain();
$startWall=gmdate('Y-m-d H:i:s',strtotime('+6 seconds'));
$futureWall=gmdate('Y-m-d H:i:s',strtotime('+1 hour'));
$occurrences=array();
foreach(array('presumed','outcome','claim','reconcile','dispute')as$label)$occurrences[$label]=$occurrence($chains[$label],$label,1,$startWall);
$occurrences['future']=$occurrence($chains['future'],'future',1,$futureWall);
$occurrences['released']=$occurrence($chains['released'],'released',1,$startWall);
$schedules->release((int)$occurrences['released']['lesson_id'],array('expected_schedule_version_id'=>(int)$occurrences['released']['version_id'],'reason_code'=>'synthetic_release')+dzn_ic_evidence('release-released'),dzn_ic_key('release-released'));
// Exercise both sides of a future New York fall-back boundary. Scheduling
// deliberately rejects past starts, so a fixed calendar date eventually expires.
$dstYear=(int)gmdate('Y')+1;
$dstDate=(new DateTimeImmutable('first sunday of november '.$dstYear,new DateTimeZone('America/New_York')))->format('Y-m-d');
$occurrences['dst_before']=$occurrence($chains['dst'],'dst-before',30,$dstDate.' 00:30:00','America/New_York');
$occurrences['dst_after']=$occurrence($chains['dst'],'dst-after',30,$dstDate.' 12:00:00','America/New_York');
dzn_ic_assert($occurrences['dst_before']['start']===$dstDate.' 04:30:00','A local time before the fall-back must store its daylight-saving UTC instant');
dzn_ic_assert($occurrences['dst_after']['start']===$dstDate.' 17:00:00','A local time after the fall-back must store its standard-time UTC instant');

// A future occurrence must be refused even when the worker is asked directly.
dzn_ic_rejected(fn()=>LessonCompletionAutomationWorker::runLesson((int)$occurrences['future']['lesson_id']),'occurrence_not_ended','a future occurrence');

// Wait for every one-minute synthetic occurrence to end.
$latest=0;foreach(array('presumed','outcome','claim','reconcile','dispute','released')as$label)$latest=max($latest,strtotime($occurrences[$label]['end'].' UTC'));
while(time()<$latest+3)sleep(1);

// A recorded outcome exists before the automation pass, so it can never be presumed away.
$outcomeOccurrence=$occurrences['outcome'];
$delivered=$delivery->record((int)$outcomeOccurrence['lesson_id'],'authorised',array('outcome_code'=>'delivered','reason_code'=>'administrator_verified_outcome')+dzn_ic_evidence('verified-outcome'),dzn_ic_key('verified-outcome'));
dzn_ic_assert((int)$delivered['outcome_id']>0,'the verified outcome fixture must be recorded');

// 1. Silence becomes presumed completion exactly once, with no Phase-O delivered attendance.
$first=LessonCompletionAutomationWorker::run();
dzn_ic_assert($first['presumed']>=4,'the worker must presume at least the four silence-only ended occurrences');
$presumed=$occurrences['presumed'];
dzn_ic_assert($lessonState((int)$presumed['lesson_id'])==='completed','an ended silence-only occurrence must become completed');
$presumedEvents=$events((int)$presumed['lesson_id']);
dzn_ic_assert(count($presumedEvents)===2&&(string)$presumedEvents[1]->reason_code===CanonicalLessonCompletionPolicy::REASON_PRESUMED,'presumed completion must append exactly one distinct lifecycle event');
dzn_ic_assert($outcome((int)$presumed['lesson_id'])===null,'presumed completion must not create a Phase-O delivered outcome');
$presumedRead=$deliveryRead->forLesson((int)$presumed['lesson_id']);
dzn_ic_assert($presumedRead['completion_basis']==='presumed'&&$presumedRead['attendance_verified']===false,'presumed completion must be reported as unverified attendance');

// Repeated worker runs must not duplicate lifecycle evidence.
$second=LessonCompletionAutomationWorker::run();
dzn_ic_assert($second['presumed']===0,'a repeated worker run must presume nothing');
dzn_ic_assert(count($events((int)$presumed['lesson_id']))===2,'a repeated worker run must not duplicate lifecycle events');
$exactReplay=LessonCompletionAutomationWorker::runLesson((int)$presumed['lesson_id']);
dzn_ic_assert(($exactReplay['state']??'')==='presumed'&&!empty($exactReplay['result']['idempotent']),'an exact worker replay must converge on the recorded presumption');
dzn_ic_assert(count($events((int)$presumed['lesson_id']))===2,'an exact worker replay must not append another lifecycle event');

// 1b. A released occurrence is not a scheduled occurrence and must never be presumed.
$releasedOccurrence=$occurrences['released'];
$releasedResult=LessonCompletionAutomationWorker::runLesson((int)$releasedOccurrence['lesson_id']);
dzn_ic_assert(($releasedResult['state']??'')==='skipped'&&($releasedResult['reason']??'')==='occurrence_not_scheduled','a released occurrence must be skipped, not presumed');
dzn_ic_assert($lessonState((int)$releasedOccurrence['lesson_id'])==='authorised','a released occurrence must remain authorised');

// 2. A delivered outcome prevents presumption.
$replayed=LessonCompletionAutomationWorker::runLesson((int)$outcomeOccurrence['lesson_id']);
dzn_ic_assert(($replayed['state']??'')==='skipped'&&($replayed['reason']??'')==='delivery_outcome_exists','a recorded outcome must block presumption');
dzn_ic_assert($lessonState((int)$outcomeOccurrence['lesson_id'])==='authorised','the worker must not complete a Lesson with a recorded outcome');

// 3. Presumed completion is pending in Finance, never automatically payable.
$presumedContext=array('outcome'=>null,'obligation'=>null,'finalised'=>true,'kind'=>'standard','state'=>'completed','completion_presumed'=>true);
$presumedDerivation=LessonPayabilityService::derive($presumedContext,array());
dzn_ic_assert($presumedDerivation['disposition']==='pending'&&$presumedDerivation['basis_code']==='presumed_completion_review','presumed completion must remain pending and statement-blocking');
$verifiedContext=$presumedContext;$verifiedContext['completion_presumed']=false;
$verifiedDerivation=LessonPayabilityService::derive($verifiedContext,array());
dzn_ic_assert($verifiedDerivation['disposition']==='payable','ordinary completed-without-outcome behaviour must remain intact');

// 4. An administrator can later confirm verified delivery without deleting history.
$confirmed=$delivery->record((int)$presumed['lesson_id'],'completed',array('outcome_code'=>'delivered','reason_code'=>'administrator_verified_outcome')+dzn_ic_evidence('late-delivery-confirmation'),dzn_ic_key('late-delivery-confirmation'));
$afterConfirmation=$deliveryRead->forLesson((int)$presumed['lesson_id']);
dzn_ic_assert($afterConfirmation['effective']&&(string)$afterConfirmation['effective']->outcome_code==='delivered','late verified delivery must become the effective outcome');
dzn_ic_assert($afterConfirmation['completion_basis']==='presumed','the historical presumed completion event must remain visible');
dzn_ic_assert($afterConfirmation['attendance_verified']===true,'verified delivery must become visible attendance');
dzn_ic_assert(count($events((int)$presumed['lesson_id']))===2,'confirmed delivery must not rewrite lifecycle history');

// 5. A late non-delivery correction preserves completion history and establishes academy debt.
$reconcileOccurrence=$occurrences['reconcile'];
$reconciled=$delivery->reconcile((int)$reconcileOccurrence['lesson_id'],array('outcome_code'=>'teacher_non_delivery','reason_code'=>'administrator_non_delivery')+dzn_ic_evidence('late-non-delivery'),dzn_ic_key('late-non-delivery'));
$reconciledOutcome=$outcome((int)$reconcileOccurrence['lesson_id']);
dzn_ic_assert($reconciledOutcome&&(string)$reconciledOutcome->outcome_code==='teacher_non_delivery','the late correction must become effective non-delivery');
dzn_ic_assert((int)$reconciledOutcome->reconciles_completion_event_id>0,'the correction must name the immutable completion event');
dzn_ic_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_academy_obligations WHERE source_lesson_id=%d AND state='owed'",(int)$reconcileOccurrence['lesson_id']))===1,'non-delivery must establish exactly one academy obligation');
dzn_ic_assert(count($events((int)$reconcileOccurrence['lesson_id']))===2,'non-delivery correction must not delete the completion event');

// 6. A disputed completion is pending, then resolves to verified delivery append-only.
$disputeOccurrence=$occurrences['dispute'];
$disputed=$delivery->dispute((int)$disputeOccurrence['lesson_id'],array('outcome_code'=>'review_required','reason_code'=>'late_report_dispute')+dzn_ic_evidence('late-dispute'),dzn_ic_key('late-dispute'));
$disputedOutcome=$outcome((int)$disputeOccurrence['lesson_id']);
dzn_ic_assert($disputedOutcome&&(string)$disputedOutcome->outcome_code==='review_required'&&(int)$disputedOutcome->reconciles_completion_event_id>0,'a dispute must contradict completion through append-only lineage');
$disputeDerivation=LessonPayabilityService::derive(array('outcome'=>$disputedOutcome,'obligation'=>null,'finalised'=>true,'kind'=>'standard','state'=>'completed','completion_presumed'=>true),array());
dzn_ic_assert($disputeDerivation['disposition']==='pending','a disputed completion must block payability');
$resolved=$delivery->correct((int)$disputeOccurrence['lesson_id'],(int)$disputedOutcome->id,array('outcome_code'=>'delivered','reason_code'=>'administrator_resolved_dispute')+dzn_ic_evidence('dispute-resolution'),dzn_ic_key('dispute-resolution'));
$resolvedOutcome=$outcome((int)$disputeOccurrence['lesson_id']);
dzn_ic_assert((string)$resolvedOutcome->outcome_code==='delivered'&&$resolvedOutcome->reconciles_completion_event_id===null,'resolving a dispute to delivered must clear the contradiction without deleting history');
dzn_ic_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",(int)$disputeOccurrence['lesson_id']))===2,'dispute resolution must append, never rewrite');

// 7. Teacher and Student reports are idempotent and principal-scoped.
$studentUser=$user('interim-student-'.substr(wp_generate_uuid4(),0,8),'student-'.wp_generate_uuid4().'@dzn.invalid');
$teacherUser=$user('interim-teacher-'.substr(wp_generate_uuid4(),0,8),'teacher-'.wp_generate_uuid4().'@dzn.invalid');
$links=$principalLinks($chains['claim'],$studentUser,$teacherUser);$studentUser=(int)$links['student'];$teacherUser=(int)$links['teacher'];
$claimOccurrence=$occurrences['claim'];
wp_set_current_user($studentUser);
$studentInput=array('claim_kind'=>'attendance_claim','reason_code'=>'student_disputes_class','observed_at'=>$claimOccurrence['end'],'evidence_reference'=>'student-claim-fixture');
$studentFirst=$intake->submitClaim((int)$claimOccurrence['lesson_id'],(int)$claimOccurrence['version_id'],$studentInput,'student-claim-fixture');
$studentAgain=$intake->submitClaim((int)$claimOccurrence['lesson_id'],(int)$claimOccurrence['version_id'],$studentInput,'student-claim-fixture');
dzn_ic_assert(!empty($studentAgain['idempotent'])&&(int)$studentAgain['evidence_id']===(int)$studentFirst['evidence_id'],'a repeated Student report must converge on the first evidence');
$claimCase=$caseFor((int)$claimOccurrence['lesson_id'],(int)$claimOccurrence['version_id']);
dzn_ic_assert($claimCase&&(string)$claimCase->state==='ready_for_review','an unresolved Student report must stay visible to administrators');
wp_set_current_user($teacherUser);
$teacherInput=array('claim_kind'=>'delivery_claim','reason_code'=>'teacher_reports_delivered','observed_at'=>$claimOccurrence['start'],'evidence_reference'=>'teacher-claim-fixture');
$teacherFirst=$intake->submitClaim((int)$claimOccurrence['lesson_id'],(int)$claimOccurrence['version_id'],$teacherInput,'teacher-claim-fixture');
$teacherAgain=$intake->submitClaim((int)$claimOccurrence['lesson_id'],(int)$claimOccurrence['version_id'],$teacherInput,'teacher-claim-fixture');
dzn_ic_assert(!empty($teacherAgain['idempotent'])&&(int)$teacherAgain['evidence_id']===(int)$teacherFirst['evidence_id'],'a repeated Teacher report must converge on the first evidence');
$otherUser=$user('interim-other-'.substr(wp_generate_uuid4(),0,8),'other-'.wp_generate_uuid4().'@dzn.invalid');
wp_set_current_user($otherUser);
dzn_ic_rejected(fn()=>$intake->submitClaim((int)$claimOccurrence['lesson_id'],(int)$claimOccurrence['version_id'],$studentInput,'cross-user-claim'),'Unauthorized','a non-owning principal report');

// 8. A delayed report on a presumed completion is adjudicated into an append-only correction.
wp_set_current_user(1);
$lateCase=$caseFor((int)$claimOccurrence['lesson_id'],(int)$claimOccurrence['version_id']);
dzn_ic_assert($lateCase!==null,'the delayed report must leave a durable review case');
$lateCase=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_attendance_cases WHERE id=%d",(int)$lateCase->id));
$adjudicated=$intake->adjudicate((int)$lateCase->id,array('expected_case_version'=>(int)$lateCase->case_version,'adjudication'=>'teacher_non_delivery'),dzn_ic_key('late-adjudication'));
$lateOutcome=$outcome((int)$claimOccurrence['lesson_id']);
dzn_ic_assert($lateOutcome&&(string)$lateOutcome->outcome_code==='teacher_non_delivery','a delayed report must be able to correct a presumed completion');
dzn_ic_assert((int)$lateOutcome->reconciles_completion_event_id>0,'the late correction must preserve completion-event lineage');
dzn_ic_assert(count($events((int)$claimOccurrence['lesson_id']))===2,'the late correction must not delete the completion event');
dzn_ic_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_academy_obligations WHERE source_lesson_id=%d AND state='owed'",(int)$claimOccurrence['lesson_id']))===1,'a late non-delivery adjudication must establish academy debt');

// 9. DST: the canonical end is honoured and the guard is provider-independent at the boundary.
$dstBefore=$occurrences['dst_before'];$dstAfter=$occurrences['dst_after'];
foreach(array($dstBefore,$dstAfter)as$dstOccurrence){
    $dstLesson=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lessons WHERE id=%d",(int)$dstOccurrence['lesson_id']));
    $dstHistory=$events((int)$dstOccurrence['lesson_id']);
    (new CanonicalLessonCompletionPolicy())->assertPresumable((int)$dstOccurrence['lesson_id'],$dstLesson,$dstHistory,$dstDate.' 18:00:00');
    dzn_ic_rejected(fn()=>LessonCompletionAutomationWorker::runLesson((int)$dstOccurrence['lesson_id']),'occurrence_not_ended','a future DST-boundary occurrence');
}

// 10. ORP-CLS-008 explicit cancellation correction: preview equals execution, entitlement is
// restored once and repeated/concurrent-intent corrections never duplicate obligation or outcome.
$cancelLesson = (int) $outcomeOccurrence['lesson_id'];
$cancelVersion = (int) $outcomeOccurrence['version_id'];
$cancelStatus = new AdminAttendanceConfirmationService();
$preview = $cancelStatus->previewStatus($cancelLesson, $cancelVersion, array('attendance_status' => 'cancelled', 'cause_code' => 'mutual'));
dzn_ic_assert(!empty($preview['ready']) && !empty($preview['entitlement']['creates_academy_obligation']) && empty($preview['entitlement']['consumes_replacement_allowance']), 'The cancellation preview must report the restored entitlement without consuming the replacement allowance');
dzn_ic_assert(($preview['remuneration']['disposition'] ?? '') === 'non_payable' && ($preview['remuneration']['basis_code'] ?? '') === 'academy_obligation', 'The cancellation preview must derive non-payable academy obligation remuneration');
$previewStudent = CanonicalLessonDeliveryValidator::profile('cancelled', 'student');
dzn_ic_assert($previewStudent !== null && (string) $previewStudent['remedy_class'] === 'none' && (string) $previewStudent['attendance_state'] === 'cancelled', 'Student-requested cancellation must stay remedy-free');
$studentDerivation = LessonPayabilityService::derive(array('outcome' => (object) array('outcome_code' => 'cancelled', 'cause_code' => 'student'), 'obligation' => null, 'finalised' => true, 'kind' => 'standard', 'state' => 'authorised', 'completion_presumed' => false), array());
dzn_ic_assert(($studentDerivation['disposition'] ?? '') === 'non_payable' && ($studentDerivation['basis_code'] ?? '') === 'occurrence_not_attempted', 'A Student-requested cancellation without an academy obligation must derive non-payable occurrence_not_attempted');
dzn_ic_rejected(fn() => $cancelStatus->applyStatus($cancelLesson, $cancelVersion, array('attendance_status' => 'cancelled', 'correction_reason' => 'Missing cause fixture', 'evidence_reference' => 'interim-cancel-missing-cause', 'evidence_channel' => 'staff_record'), dzn_ic_key('cancel-missing-cause')), 'attendance_cause_code_invalid', 'cancelled without a controlled cause');
dzn_ic_rejected(fn() => $cancelStatus->applyStatus($cancelLesson, $cancelVersion, array('attendance_status' => 'delivered', 'cause_code' => 'mutual', 'correction_reason' => 'Cause on non-cancel fixture', 'evidence_reference' => 'interim-cause-non-cancel', 'evidence_channel' => 'staff_record'), dzn_ic_key('cause-non-cancel')), 'attendance_cause_code_invalid', 'a cause supplied for a non-cancellation status');
$cancelKey = dzn_ic_key('cancel-mutual');
$cancelInput = array('attendance_status' => 'cancelled', 'cause_code' => 'mutual', 'correction_reason' => 'Synthetic mutual cancellation correction', 'evidence_reference' => 'interim-cancel-mutual', 'evidence_channel' => 'staff_record');
$cancelled = $cancelStatus->applyStatus($cancelLesson, $cancelVersion, $cancelInput, $cancelKey);
dzn_ic_assert(($cancelled['attendance_status'] ?? '') === 'cancelled' && ($cancelled['attendance_cause'] ?? '') === 'mutual' && empty($cancelled['idempotent']), 'Mutual cancellation correction must record the explicit cancelled outcome and cause');
$cancelOutcomes = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d ORDER BY outcome_sequence,id", $cancelLesson)) ?: array();
dzn_ic_assert(count($cancelOutcomes) === 2, 'Delivered-to-cancelled must append exactly one superseding outcome');
dzn_ic_assert((string) $cancelOutcomes[0]->outcome_code === 'delivered' && $cancelOutcomes[0]->applicable_slot === null && (int) $cancelOutcomes[0]->superseded_by_outcome_id === (int) $cancelOutcomes[1]->id, 'The prior delivered outcome must stay immutable with supersession lineage');
$latestCancel = $cancelOutcomes[1];
dzn_ic_assert((string) $latestCancel->outcome_code === 'cancelled' && (string) $latestCancel->cause_code === 'mutual' && (string) $latestCancel->delivery_state === 'not_delivered' && (string) $latestCancel->attendance_state === 'cancelled' && (string) $latestCancel->remedy_class === 'academy_obligation' && (int) $latestCancel->occurrence_attempted === 0, 'The cancelled outcome must carry the derived cause profile');
$cancelObligations = (new CanonicalAcademyObligationService())->forLesson($cancelLesson);
dzn_ic_assert(count($cancelObligations) === 1 && (string) $cancelObligations[0]->source_kind === 'cancelled_outcome' && (string) $cancelObligations[0]->state === 'owed' && (int) $cancelObligations[0]->source_outcome_id === (int) $latestCancel->id, 'Mutual cancellation must restore exactly one academy-owed occurrence bound to the cancelled outcome');
dzn_ic_assert($lessonState($cancelLesson) === 'authorised', 'Correction must never rewrite the Lesson lifecycle');
$cancelReplay = $cancelStatus->applyStatus($cancelLesson, $cancelVersion, $cancelInput, $cancelKey);
dzn_ic_assert(!empty($cancelReplay['idempotent']), 'Exact cancellation replay must converge idempotently');
$cancelRepeat = $cancelStatus->applyStatus($cancelLesson, $cancelVersion, $cancelInput, dzn_ic_key('cancel-mutual-repeat'));
dzn_ic_assert(!empty($cancelRepeat['idempotent']), 'Repeated cancellation with a fresh key must converge on the recorded outcome');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d", $cancelLesson)) === 2, 'Repeated cancellation must not append another outcome');
dzn_ic_assert(count((new CanonicalAcademyObligationService())->forLesson($cancelLesson)) === 1, 'Repeated cancellation must not duplicate the academy obligation');
$blockedPreview = $cancelStatus->previewStatus($cancelLesson, $cancelVersion, array('attendance_status' => 'cancelled', 'cause_code' => 'teacher'));
dzn_ic_assert(empty($blockedPreview['ready']) && in_array('academy_obligation_cannot_be_removed', $blockedPreview['blockers'], true), 'Changing a cancelled outcome with an academy obligation must preview as blocked');
dzn_ic_rejected(fn() => $cancelStatus->applyStatus($cancelLesson, $cancelVersion, array('attendance_status' => 'cancelled', 'cause_code' => 'teacher', 'correction_reason' => 'Conflicting cause fixture', 'evidence_reference' => 'interim-cancel-conflict', 'evidence_channel' => 'staff_record'), dzn_ic_key('cancel-conflict')), 'academy_obligation_cannot_be_removed', 'changing an academy-obligation cancellation cause');
dzn_ic_assert(count((new CanonicalAcademyObligationService())->forLesson($cancelLesson)) === 1, 'A refused conflict must not duplicate the academy obligation');


// 11. ORP-CLS-008 academy-owed replacement: explicit schedule only, one replacement, no Student
// allowance consumption, canonical delivery and Teacher remuneration through Finance.
$owedService = new \Delnavazan\Platform\Core\Application\CanonicalAcademyObligationReplacementService();
$owedMidnight = strtotime('tomorrow UTC');
// The cancelled-outcome obligation from section 10 must also preview as issuable without a slot.
$cancelledOutcomePreview = $owedService->preview((int) $cancelObligations[0]->id);
dzn_ic_assert(!empty($cancelledOutcomePreview['can_issue']) && $cancelledOutcomePreview['selected_local_date'] === null && $cancelledOutcomePreview['selected_local_time'] === null && !array_key_exists('suggested_date', $cancelledOutcomePreview) && !array_key_exists('suggested_time', $cancelledOutcomePreview), 'A cancelled-outcome obligation must preview as issuable without selecting a date or time');
// A fresh chain owns the academy-unavailable cancellation source, so its released schedule
// leaves no past buffered occupancy for the replacement slot.
$owedChain = $chain();
$owedTermId = (int) $owedChain['term_id'];
$owedAssignmentId = (int) $owedChain['assignment_id'];
$owedTeacherId = (int) $owedChain['teacher_id'];
$owedSourceOccurrence = $occurrence($owedChain, 'owed-source', 1, gmdate('Y-m-d H:i:s', $owedMidnight + 12 * 3600));
$sourceLessonId = (int) $owedSourceOccurrence['lesson_id'];
(new \Delnavazan\Platform\Core\Application\AcademyClassCommandService())->cancelClass($sourceLessonId, (int) $owedSourceOccurrence['version_id'], 'academy_unavailable', 'Synthetic owed replacement source');
$owedObligation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_academy_obligations WHERE source_lesson_id=%d AND state='owed' LIMIT 1", $sourceLessonId));
dzn_ic_assert($owedObligation && (string) $owedObligation->source_kind === 'academy_cancellation', 'The replacement source must own one academy obligation');
$owedObligationId = (int) $owedObligation->id;
$owedPreview = $owedService->preview($owedObligationId);
dzn_ic_assert(!empty($owedPreview['can_issue']) && empty($owedPreview['blockers']) && $owedPreview['replacement'] === null, 'An unfulfilled academy obligation must preview as issuable without blockers');
dzn_ic_assert($owedPreview['selected_local_date'] === null && $owedPreview['selected_local_time'] === null && !empty($owedPreview['requires_explicit_schedule']) && !array_key_exists('suggested_date', $owedPreview) && !array_key_exists('suggested_time', $owedPreview), 'The owed replacement preview must never select or suggest a date or time');
dzn_ic_assert((string) ($owedPreview['availability_timezone'] ?? '') === 'UTC', 'The owed replacement preview must expose the Teacher availability timezone without selecting a slot');
$owedDetail = (new \Delnavazan\Platform\Core\Application\EnrolmentWorkspaceReadService())->classDetail($sourceLessonId);
$owedDetailRows = $owedDetail['academy_obligations']['rows'] ?? array();
dzn_ic_assert(!empty($owedDetail['academy_obligations']['available']) && count($owedDetailRows) === 1 && !empty($owedDetailRows[0]['can_issue']) && $owedDetailRows[0]['replacement'] === null, 'The class interface must expose the owed obligation and schedule action');
dzn_ic_rejected(fn() => $owedService->issue($owedObligationId, array('schedule_timezone' => 'UTC', 'local_wall_date' => '', 'local_wall_time' => '', 'evidence_reference' => 'interim-owed-missing-slot', 'evidence_at' => gmdate('Y-m-d H:i:s')), dzn_ic_key('owed-missing-slot')), 'owed_replacement_schedule_required', 'an owed replacement without an explicit date and time');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d", $sourceLessonId)) === 0, 'A refused missing-slot request must not create a replacement Lesson');
// A real rate is recorded before delivery so the replacement remuneration snapshot can be captured.
(new \Delnavazan\Platform\Core\Application\Finance\TeacherRateService())->record($owedTeacherId, array(
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => 12000, 'currency' => 'AUD',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 3600), 'compensation_basis' => 'per_session',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'interim-owed-replacement-rate',
    'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_ic_key('owed-replacement-rate'));
$owedStart = time() + 30;
if ($owedStart + 90 >= $owedMidnight) $owedStart = $owedMidnight + 60;
$owedDate = gmdate('Y-m-d', $owedStart);
$owedTime = gmdate('H:i:s', $owedStart);
$owedInput = array(
    'schedule_timezone' => 'UTC', 'local_wall_date' => $owedDate, 'local_wall_time' => $owedTime,
    'duration_minutes' => 1, 'evidence_reference' => 'interim-owed-replacement',
    'evidence_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'staff_record',
);
$owedKey = dzn_ic_key('owed-replacement');
// Rollback proof: create a conflicting standard Lesson at the requested slot so the schedule
// authority refuses AFTER the owed Lesson/event/command were inserted in the transaction.
$blockerLessonId = (int) (new CanonicalLessonAuthorityService())->createStandard($owedTermId, $owedAssignmentId, dzn_ic_evidence('owed-slot-blocker'), dzn_ic_key('owed-slot-blocker'))['lesson_id'];
$blockerScheduled = (new CanonicalLessonScheduleService())->schedule($blockerLessonId, $owedAssignmentId, array(
    'schedule_timezone' => 'UTC', 'local_wall_date' => $owedDate, 'local_wall_time' => $owedTime,
    'duration_minutes' => 1, 'reason_code' => 'synthetic_schedule',
) + dzn_ic_evidence('owed-slot-blocker-schedule'), dzn_ic_key('owed-slot-blocker-schedule'));
$blockerVersionId = (int) $blockerScheduled['schedule_version_id'];
$owedRollbackEventBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events ev INNER JOIN {$p}lessons l ON l.id=ev.lesson_id WHERE l.term_id=%d", $owedTermId));
$owedRollbackCommandBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands c INNER JOIN {$p}lessons l ON l.id=c.result_lesson_id WHERE l.term_id=%d", $owedTermId));
$owedRollbackVersionBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d", $owedTermId));
dzn_ic_rejected(fn() => $owedService->issue($owedObligationId, $owedInput, dzn_ic_key('owed-rollback-slot')), 'student_slot_conflict', 'an in-transaction schedule refusal after owed Lesson insertion');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d AND lesson_type='owed_replacement'", $sourceLessonId)) === 0, 'A refused schedule must roll back the owed replacement Lesson');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events ev INNER JOIN {$p}lessons l ON l.id=ev.lesson_id WHERE l.term_id=%d", $owedTermId)) === $owedRollbackEventBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands c INNER JOIN {$p}lessons l ON l.id=c.result_lesson_id WHERE l.term_id=%d", $owedTermId)) === $owedRollbackCommandBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d", $owedTermId)) === $owedRollbackVersionBefore, 'A refused schedule must leave no orphan lifecycle event, command or schedule version');
$owedPreviewAfterRollback = $owedService->preview($owedObligationId);
dzn_ic_assert(!empty($owedPreviewAfterRollback['can_issue']) && $owedPreviewAfterRollback['replacement'] === null, 'A rolled-back owed issue must leave the obligation issuable');
// Release the conflicting standard Lesson through the Academy cancellation authority.
$blockerCancelled = (new \Delnavazan\Platform\Core\Application\AcademyClassCommandService())->cancelClass($blockerLessonId, $blockerVersionId, 'student_cancelled', 'free owed rollback slot');
$blockerRowAfter = $wpdb->get_row($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d", $blockerLessonId));
dzn_ic_assert($blockerRowAfter && (string) $blockerRowAfter->lifecycle_state === 'cancelled', 'The rollback blocker slot must be released through the canonical cancel authority');
// Active emergency suspension protects the source occurrence and blocks issuing/scheduling an
// academy-owed replacement for a non-exempt Teacher; nothing may be created before reopening.
// Schedule protected fixtures while suspension is still inactive so they intersect the window.
$protectedScheduled = array();
foreach (array('protected' => 3600, 'revise' => 7200) as $label => $offset) {
    $lessonId = (int) (new CanonicalLessonAuthorityService())->createStandard($owedTermId, $owedAssignmentId, dzn_ic_evidence('suspension-' . $label), dzn_ic_key('suspension-' . $label))['lesson_id'];
    $epoch = $owedStart + $offset;
    $scheduled = (new CanonicalLessonScheduleService())->schedule($lessonId, $owedAssignmentId, array(
        'schedule_timezone' => 'UTC', 'local_wall_date' => gmdate('Y-m-d', $epoch), 'local_wall_time' => gmdate('H:i:s', $epoch),
        'duration_minutes' => 1, 'reason_code' => 'synthetic_schedule',
    ) + dzn_ic_evidence('suspension-' . $label . '-schedule'), dzn_ic_key('suspension-' . $label . '-schedule'));
    $protectedScheduled[$label] = array('lesson_id' => $lessonId, 'version_id' => (int) $scheduled['schedule_version_id']);
}
$reopenLessonId = (int) (new CanonicalLessonAuthorityService())->createStandard($owedTermId, $owedAssignmentId, dzn_ic_evidence('suspension-reopen'), dzn_ic_key('suspension-reopen'))['lesson_id'];
\Delnavazan\Platform\Core\Application\EmergencySuspensionService::start(1, 'Synthetic owed replacement suspension guard');
try {
    $suspendedOwedPreview = $owedService->preview($owedObligationId);
    dzn_ic_assert(empty($suspendedOwedPreview['can_issue']) && in_array('academy_suspension_active', $suspendedOwedPreview['blockers'], true), 'The owed replacement preview must expose the active suspension blocker');
    $suspendedEventsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events ev INNER JOIN {$p}lessons l ON l.id=ev.lesson_id WHERE l.term_id=%d", $owedTermId));
    $suspendedCommandsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands c INNER JOIN {$p}lessons l ON l.id=c.result_lesson_id WHERE l.term_id=%d", $owedTermId));
    $suspendedVersionsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d", $owedTermId));
    dzn_ic_rejected(fn() => $owedService->issue($owedObligationId, $owedInput, dzn_ic_key('owed-suspended-slot')), 'lesson_suspended_under_bcp_001', 'issuing an owed replacement during active suspension');
    dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d AND lesson_type='owed_replacement'", $sourceLessonId)) === 0, 'A suspended owed replacement refusal must leave no Lesson');
    dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_lifecycle_events ev INNER JOIN {$p}lessons l ON l.id=ev.lesson_id WHERE l.term_id=%d", $owedTermId)) === $suspendedEventsBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_commands c INNER JOIN {$p}lessons l ON l.id=c.result_lesson_id WHERE l.term_id=%d", $owedTermId)) === $suspendedCommandsBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v INNER JOIN {$p}lessons l ON l.id=v.lesson_id WHERE l.term_id=%d", $owedTermId)) === $suspendedVersionsBefore, 'A suspended owed replacement refusal must leave no lifecycle event, command or schedule version');

    // P1: administrator completion, direct/backfill Finance capture and payability initialization
    // cannot bypass active suspension for a protected occurrence.
    $protectedLessonId = (int) $protectedScheduled['protected']['lesson_id'];
    $protectedEventsBefore = count($events($protectedLessonId));
    dzn_ic_rejected(fn() => (new CanonicalLessonAuthorityService())->complete($protectedLessonId, 'authorised', dzn_ic_evidence('susp-admin-complete'), dzn_ic_key('susp-admin-complete')), 'lesson_suspended_under_bcp_001', 'administrator class completion during active suspension');
    dzn_ic_assert($lessonState($protectedLessonId) === 'authorised' && count($events($protectedLessonId)) === $protectedEventsBefore, 'Refused administrator completion must leave no lifecycle transition or evidence');
    $snapshotCountBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $protectedLessonId));
    $evaluationCountBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $protectedLessonId));
    $financeExceptionBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $protectedLessonId));
    dzn_ic_rejected(fn() => (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceSnapshotService())->capture($protectedLessonId, 'susp-snapshot-capture', 'suspension_probe'), 'lesson_suspended_under_bcp_001', 'direct Finance snapshot capture during active suspension');
    dzn_ic_rejected(fn() => (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService())->retryCapture($protectedLessonId), 'lesson_suspended_under_bcp_001', 'operator Finance backfill during active suspension');
    $deferredSuspensionCapture = (new \Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService())->captureAfterCompletion($protectedLessonId, 'suspension_probe');
    dzn_ic_assert(($deferredSuspensionCapture['state'] ?? '') === 'finance_pending' && ($deferredSuspensionCapture['reason'] ?? '') === 'lesson_suspended_under_bcp_001', 'Automatic Finance capture must defer a suspended protected occurrence with the explicit refusal reason');
    dzn_ic_rejected(fn() => (new LessonPayabilityService())->initializeIfMissing($protectedLessonId, 'suspension-payability-probe'), 'lesson_suspended_under_bcp_001', 'Finance payability initialization during active suspension');
    dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $protectedLessonId)) === $snapshotCountBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $protectedLessonId)) === $evaluationCountBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE lesson_id=%d", $protectedLessonId)) === $financeExceptionBefore, 'Suspended completion/Finance refusals must create no snapshot, payability evaluation or capture-debt exception');

    // P1: schedule revision and new initial schedules cannot move/enter a protected window.
    $reviseLessonId = (int) $protectedScheduled['revise']['lesson_id'];
    $reviseVersionBefore = (int) $protectedScheduled['revise']['version_id'];
    $reviseTarget = $owedStart + 5400;
    $reviseInput = array(
        'expected_schedule_version_id' => $reviseVersionBefore, 'schedule_timezone' => 'UTC',
        'local_wall_date' => gmdate('Y-m-d', $reviseTarget), 'local_wall_time' => gmdate('H:i:s', $reviseTarget),
        'reason_code' => 'operator_reschedule',
    ) + dzn_ic_evidence('suspension-revise');
    dzn_ic_rejected(fn() => $schedules->revise($reviseLessonId, $owedAssignmentId, $reviseInput, dzn_ic_key('suspension-revise')), 'lesson_suspended_under_bcp_001', 'canonical schedule revision during active suspension');
    dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d", $reviseLessonId)) === 1, 'A suspended schedule revision must not append a schedule version');

    // Individually exempted Teacher is allowed to schedule; removing the exemption blocks again.
    \Delnavazan\Platform\Core\Application\EmergencySuspensionService::exemptTeacher(1, $owedTeacherId, 'Synthetic runtime exemption');
    $exemptPreview = $owedService->preview($owedObligationId);
    dzn_ic_assert(!empty($exemptPreview['can_issue']) && !in_array('academy_suspension_active', $exemptPreview['blockers'], true), 'An exempt Teacher must preview the owed replacement as issuable during suspension');
    $tabRead = new \Delnavazan\Platform\Core\Application\AcademyTabReadService();
    $tabClass = static function (int $enrolmentId, int $lessonId) use ($tabRead): array {
        foreach ($tabRead->enrolments(300) as $enrolmentRow) {
            if ((int) ($enrolmentRow['enrolment_id'] ?? 0) !== $enrolmentId) continue;
            foreach ((array) ($enrolmentRow['classes'] ?? array()) as $classRow) {
                if ((int) ($classRow['lesson_id'] ?? 0) === $lessonId) return $classRow;
            }
        }
        throw new RuntimeException('Academy tab row required for the suspension gate proof');
    };
    $exemptTabClass = $tabClass((int) $owedChain['enrolment_id'], $sourceLessonId);
    dzn_ic_assert((int) ($exemptTabClass['teacher_id'] ?? 0) === $owedTeacherId && !empty($exemptTabClass['can_schedule_owed_replacement']), 'The Enrolments tab must expose owed replacement scheduling for an individually exempted Teacher');
    $revisedExempt = $schedules->revise($reviseLessonId, $owedAssignmentId, $reviseInput, dzn_ic_key('suspension-revise-exempt'));
    dzn_ic_assert((int) ($revisedExempt['schedule_version_id'] ?? 0) > 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d", $reviseLessonId)) === 2, 'An individually exempted Teacher must be able to revise a protected schedule');
    \Delnavazan\Platform\Core\Application\EmergencySuspensionService::removeExemption(1, $owedTeacherId, 'Synthetic runtime exemption removal');
    $blockedAgainPreview = $owedService->preview($owedObligationId);
    dzn_ic_assert(empty($blockedAgainPreview['can_issue']) && in_array('academy_suspension_active', $blockedAgainPreview['blockers'], true), 'Removing the Teacher exemption must restore the suspension blocker');
    $blockedTabClass = $tabClass((int) $owedChain['enrolment_id'], $sourceLessonId);
    dzn_ic_assert((int) ($blockedTabClass['teacher_id'] ?? 0) === $owedTeacherId && empty($blockedTabClass['can_schedule_owed_replacement']), 'The Enrolments tab must hide owed replacement scheduling for a non-exempt Teacher during suspension');

    // An actually reopened suspension allows new scheduling again.
    \Delnavazan\Platform\Core\Application\EmergencySuspensionService::reopen(1, 'Synthetic runtime suspension reopen', 7);
    dzn_ic_assert(!\Delnavazan\Platform\Core\Application\EmergencySuspensionService::isActive(), 'Reopening must end the active suspension');
    $reopenedPreview = $owedService->preview($owedObligationId);
    dzn_ic_assert(!empty($reopenedPreview['can_issue']) && !in_array('academy_suspension_active', $reopenedPreview['blockers'], true), 'A reopened suspension must allow owed replacement scheduling again');
    $reopenTarget = $owedStart + 10800;
    $reopenedSchedule = $schedules->schedule($reopenLessonId, $owedAssignmentId, array(
        'schedule_timezone' => 'UTC', 'local_wall_date' => gmdate('Y-m-d', $reopenTarget), 'local_wall_time' => gmdate('H:i:s', $reopenTarget),
        'duration_minutes' => 1, 'reason_code' => 'synthetic_schedule',
    ) + dzn_ic_evidence('suspension-reopen-schedule'), dzn_ic_key('suspension-reopen-schedule'));
    dzn_ic_assert((int) ($reopenedSchedule['schedule_version_id'] ?? 0) > 0, 'A reopened suspension must allow a new canonical schedule');
} finally {
    delete_option(\Delnavazan\Platform\Core\Application\EmergencySuspensionPolicy::OPTION);
}
$owedIssued = $owedService->issue($owedObligationId, $owedInput, $owedKey);
dzn_ic_assert(!empty($owedIssued['created']) && empty($owedIssued['idempotent']) && (int) $owedIssued['lesson_id'] > 0 && (int) $owedIssued['schedule_version_id'] > 0, 'The academy-owed replacement must be created and scheduled atomically');
$owedReplacementId = (int) $owedIssued['lesson_id'];
$owedReplacement = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lessons WHERE id=%d", $owedReplacementId));
dzn_ic_assert($owedReplacement && (string) $owedReplacement->lesson_type === 'owed_replacement' && (int) $owedReplacement->canonical_replacement_origin_lesson_id === $sourceLessonId && (string) $owedReplacement->lifecycle_state === 'authorised', 'The owed replacement must be a distinct authorised canonical Lesson linked to its source occurrence');
$owedCommand = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_commands WHERE result_lesson_id=%d AND operation='create_owed_replacement' LIMIT 1", $owedReplacementId));
dzn_ic_assert($owedCommand && (string) $owedCommand->result_state === 'authorised' && (int) $owedCommand->replacement_origin_lesson_id === $sourceLessonId, 'The owed replacement must carry its own immutable creation command');
$owedVersion = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_schedule_versions WHERE id=%d", (int) $owedIssued['schedule_version_id']));
dzn_ic_assert($owedVersion && (int) $owedVersion->lesson_id === $owedReplacementId && (string) $owedVersion->starts_at_utc === gmdate('Y-m-d H:i:s', $owedStart) && (int) $owedVersion->duration_minutes === 1, 'The owed replacement schedule must record the explicitly chosen local slot');
$owedObligationsAfter = (new CanonicalAcademyObligationService())->forLesson($sourceLessonId);
dzn_ic_assert(count($owedObligationsAfter) === 1 && (string) $owedObligationsAfter[0]->state === 'owed' && (int) $owedObligationsAfter[0]->id === $owedObligationId, 'Issuing the replacement must preserve the immutable source obligation');
$owedAllocation = (new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository())->termReplacementAllocation($owedTermId);
dzn_ic_assert((int) $owedAllocation['used'] === 0, 'The academy-owed replacement must not consume the Student replacement allowance');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d AND lesson_type='replacement'", $sourceLessonId)) === 0, 'No Student replacement-class Lesson may be created for an academy-owed occurrence');
$owedReplay = $owedService->issue($owedObligationId, $owedInput, $owedKey);
dzn_ic_assert(!empty($owedReplay['idempotent']) && (int) $owedReplay['lesson_id'] === $owedReplacementId && (int) $owedReplay['schedule_version_id'] === (int) $owedIssued['schedule_version_id'], 'An exact owed replacement replay must converge on the same Lesson and schedule');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d", $sourceLessonId)) === 1, 'An exact replay must not create a second replacement Lesson');
$owedDuplicateInput = $owedInput;
$owedDuplicateInput['evidence_at'] = gmdate('Y-m-d H:i:s');
dzn_ic_rejected(fn() => $owedService->issue($owedObligationId, $owedDuplicateInput, dzn_ic_key('owed-replacement-duplicate')), 'owed_replacement_already_issued', 'a second replacement for one academy obligation');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d", $owedReplacementId)) === 1, 'A duplicate request must not add another schedule version');
$owedPreviewAfter = $owedService->preview($owedObligationId);
dzn_ic_assert(empty($owedPreviewAfter['can_issue']) && in_array('owed_replacement_already_issued', $owedPreviewAfter['blockers'], true) && is_array($owedPreviewAfter['replacement']) && (int) $owedPreviewAfter['replacement']['lesson_id'] === $owedReplacementId && !empty($owedPreviewAfter['replacement']['is_owed_replacement']), 'The preview after issuance must link the single owed replacement and refuse a duplicate');
$owedDetailAfter = (new \Delnavazan\Platform\Core\Application\EnrolmentWorkspaceReadService())->classDetail($sourceLessonId);
$owedDetailAfterRow = $owedDetailAfter['academy_obligations']['rows'][0] ?? null;
dzn_ic_assert(is_array($owedDetailAfterRow) && !empty($owedDetailAfterRow['replacement']) && (int) $owedDetailAfterRow['replacement']['lesson_id'] === $owedReplacementId && empty($owedDetailAfterRow['can_issue']), 'The class interface must show the linked replacement and remove the duplicate schedule action');
dzn_ic_rejected(fn() => (new CanonicalLessonAuthorityService())->createReplacement($owedTermId, $owedAssignmentId, $sourceLessonId, dzn_ic_evidence('owed-student-replacement-denied'), dzn_ic_key('owed-student-replacement-denied')), 'replacement_origin_not_eligible', 'the Student replacement path on an academy-owed occurrence');
$owedFacts = (new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository())->replacementFacts($sourceLessonId, $owedTermId);
dzn_ic_assert((int) ($owedFacts['academy_obligation_id'] ?? 0) === $owedObligationId, 'The Student replacement eligibility facts must expose the academy obligation for the distinct academy-owed refusal');
dzn_ic_rejected(fn() => (new CanonicalLessonAuthorityService())->cancel($owedReplacementId, 'authorised', dzn_ic_evidence('owed-cancel-guard') + array('reason_code' => 'student_cancelled'), dzn_ic_key('owed-cancel-guard')), 'owed_replacement_reschedule_required', 'cancelling an academy-owed replacement instead of rescheduling it');
$owedReplacementAfterGuard = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lessons WHERE id=%d", $owedReplacementId));
dzn_ic_assert($owedReplacementAfterGuard && (string) $owedReplacementAfterGuard->lifecycle_state === 'authorised', 'The refused cancellation must leave the owed replacement authorised');
// The delivery/attendance cancellation path must enforce the same entitlement invariant.
$owedStudentCancelPreview = $cancelStatus->previewStatus($owedReplacementId, (int) $owedVersion->id, array('attendance_status' => 'cancelled', 'cause_code' => 'student'));
dzn_ic_assert(empty($owedStudentCancelPreview['ready']) && in_array('owed_replacement_cancellation_requires_reobligation', $owedStudentCancelPreview['blockers'], true), 'The attendance preview must refuse a Student cancellation of an owed replacement');
dzn_ic_rejected(fn() => $cancelStatus->applyStatus($owedReplacementId, (int) $owedVersion->id, array(
    'attendance_status' => 'cancelled', 'cause_code' => 'student',
    'correction_reason' => 'Synthetic refused Student cancellation of owed replacement',
    'evidence_reference' => 'interim-owed-student-cancel', 'evidence_channel' => 'staff_record',
    'observed_at' => gmdate('Y-m-d H:i:s'),
), dzn_ic_key('owed-student-cancel')), 'owed_replacement_cancellation_requires_reobligation', 'a Student cancellation outcome on an owed replacement');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d", $owedReplacementId)) === 0 && $lessonState($owedReplacementId) === 'authorised', 'The refused attendance cancellation must leave no outcome or lifecycle change');

// P2: an academy-unavailable cancellation of a Student replacement Lesson yields an obligation
// whose academy-owed replacement is issuable from the replacement origin; owed-replacement
// origins remain excluded from Student replacement allocation and proposals.
$phaseMOriginEpoch = $owedMidnight + 6 * 86400 + 5 * 3600;
$phaseMOriginLessonId = (int) (new CanonicalLessonAuthorityService())->createStandard($owedTermId, $owedAssignmentId, dzn_ic_evidence('phase-m-origin'), dzn_ic_key('phase-m-origin'))['lesson_id'];
$phaseMOriginSchedule = (new CanonicalLessonScheduleService())->schedule($phaseMOriginLessonId, $owedAssignmentId, array(
    'schedule_timezone' => 'UTC', 'local_wall_date' => gmdate('Y-m-d', $phaseMOriginEpoch), 'local_wall_time' => gmdate('H:i:s', $phaseMOriginEpoch),
    'duration_minutes' => 1, 'reason_code' => 'synthetic_schedule',
) + dzn_ic_evidence('phase-m-origin-schedule'), dzn_ic_key('phase-m-origin-schedule'));
(new \Delnavazan\Platform\Core\Application\AcademyClassCommandService())->cancelClass($phaseMOriginLessonId, (int) $phaseMOriginSchedule['schedule_version_id'], 'attested_non_delivery', 'Synthetic Student replacement origin');
$phaseMReplacement = (new CanonicalLessonAuthorityService())->createReplacement($owedTermId, $owedAssignmentId, $phaseMOriginLessonId, dzn_ic_evidence('phase-m-replacement'), dzn_ic_key('phase-m-replacement'));
$phaseMReplacementId = (int) $phaseMReplacement['lesson_id'];
(new CanonicalLessonAuthorityService())->cancel($phaseMReplacementId, 'authorised', dzn_ic_evidence('phase-m-replacement-academy-cancel') + array('reason_code' => 'academy_unavailable'), dzn_ic_key('phase-m-replacement-academy-cancel'));
$phaseMObligation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_academy_obligations WHERE source_lesson_id=%d AND state='owed' LIMIT 1", $phaseMReplacementId));
dzn_ic_assert($phaseMObligation && (string) $phaseMObligation->source_kind === 'academy_cancellation', 'Cancelling a Student replacement as academy-unavailable must create one academy obligation');
$phaseMPreview = $owedService->preview((int) $phaseMObligation->id);
dzn_ic_assert((string) ($phaseMPreview['source_lesson_type'] ?? '') === 'replacement' && !empty($phaseMPreview['can_issue']) && empty($phaseMPreview['blockers']), 'An obligation on a cancelled Student replacement must preview as issuable');
$phaseMSlot = $owedMidnight + 7 * 86400 + 5 * 3600;
$phaseMIssued = $owedService->issue((int) $phaseMObligation->id, array(
    'schedule_timezone' => 'UTC', 'local_wall_date' => gmdate('Y-m-d', $phaseMSlot), 'local_wall_time' => gmdate('H:i:s', $phaseMSlot),
    'duration_minutes' => 1, 'evidence_reference' => 'phase-m-owed-successor', 'evidence_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'staff_record',
), dzn_ic_key('phase-m-owed-successor'));
$phaseMLesson = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lessons WHERE id=%d", (int) $phaseMIssued['lesson_id']));
dzn_ic_assert($phaseMLesson && (string) $phaseMLesson->lesson_type === 'owed_replacement' && (int) $phaseMLesson->canonical_replacement_origin_lesson_id === $phaseMReplacementId, 'The academy-owed replacement must link to the cancelled Student replacement origin');
$phaseMContext = (new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository())->lessonContext($owedReplacementId);
dzn_ic_assert($phaseMContext && (string) ($phaseMContext->lesson_type ?? '') === 'owed_replacement', 'The reschedule store must expose the Lesson type for early non-standard refusal');
$phaseMAllocation = (new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository())->termReplacementAllocation($owedTermId);
dzn_ic_assert((int) $phaseMAllocation['used'] === 0, 'Academy-owed and cancelled Student replacement Lessons must not consume or allocate the Student replacement allowance');

// Two-connection concurrency + recursive owed origin proofs.
$owedRaceRoot = rtrim(sys_get_temp_dir(), '/') . '/dzn-owed-race-' . bin2hex(random_bytes(6));
@mkdir($owedRaceRoot, 0700, true);
$owedRaceEnv = array_merge(getenv() ?: array(), array(
    'DZN_OWED_REPLACEMENT_RACE' => 'authority', 'DZN_WP_ROOT' => ABSPATH, 'DZN_RACE_ACTOR_USER_ID' => '1',
));
$owedStartWorker = static function(array $extra) use($owedRaceEnv): array {
    $env = array_merge($owedRaceEnv, $extra);
    $proc = proc_open(array(PHP_BINARY, '-d', 'memory_limit=512M', __DIR__ . '/academy-obligation-replacement-race-helper.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
    if (!is_resource($proc)) throw new RuntimeException('owed replacement race helper could not start');
    return array('proc' => $proc, 'pipes' => $pipes);
};
$owedFinishWorker = static function(array $child): array {
    $stdout = (string) stream_get_contents($child['pipes'][1]);
    $stderr = (string) stream_get_contents($child['pipes'][2]);
    fclose($child['pipes'][1]); fclose($child['pipes'][2]);
    $exit = proc_close($child['proc']);
    $decoded = json_decode(trim($stdout), true);
    return array('exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'result' => is_array($decoded) ? $decoded : null);
};
$owedWaitMarker = static function(string $path, float $timeout = 30.0): array {
    $deadline = microtime(true) + $timeout;
    while (!is_file($path) && microtime(true) < $deadline) usleep(10000);
    if (!is_file($path)) throw new RuntimeException('owed replacement race marker missing: ' . basename($path));
    $decoded = json_decode((string) file_get_contents($path), true);
    return is_array($decoded) ? $decoded : array();
};
$owedMakeRaceSource = static function(string $label, int $epoch) use($owedTermId, $owedAssignmentId, $wpdb, $p): array {
    $lessonId = (int) (new CanonicalLessonAuthorityService())->createStandard($owedTermId, $owedAssignmentId, dzn_ic_evidence('owed-race-source-' . $label), dzn_ic_key('owed-race-source-' . $label))['lesson_id'];
    $scheduled = (new CanonicalLessonScheduleService())->schedule($lessonId, $owedAssignmentId, array(
        'schedule_timezone' => 'UTC', 'local_wall_date' => gmdate('Y-m-d', $epoch), 'local_wall_time' => gmdate('H:i:s', $epoch),
        'duration_minutes' => 1, 'reason_code' => 'synthetic_schedule',
    ) + dzn_ic_evidence('owed-race-source-schedule-' . $label), dzn_ic_key('owed-race-source-schedule-' . $label));
    (new \Delnavazan\Platform\Core\Application\AcademyClassCommandService())->cancelClass($lessonId, (int) $scheduled['schedule_version_id'], 'academy_unavailable', 'Synthetic race source ' . $label);
    $obligation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_academy_obligations WHERE source_lesson_id=%d AND state='owed' LIMIT 1", $lessonId));
    dzn_ic_assert($obligation && (string) $obligation->source_kind === 'academy_cancellation', 'The concurrent race source must own one academy obligation');
    return array('lesson_id' => $lessonId, 'obligation_id' => (int) $obligation->id);
};
$owedWorkerEnv = static function(int $obligationId, string $key, int $slotEpoch, string $label, string $worker, string $gate, string $evidenceAt): array {
    return array(
        'DZN_OWED_OBLIGATION_ID' => (string) $obligationId,
        'DZN_OWED_IDEMPOTENCY_KEY' => $key,
        'DZN_OWED_SCHEDULE_TIMEZONE' => 'UTC',
        'DZN_OWED_LOCAL_WALL_DATE' => gmdate('Y-m-d', $slotEpoch),
        'DZN_OWED_LOCAL_WALL_TIME' => gmdate('H:i:s', $slotEpoch),
        'DZN_OWED_DURATION_MINUTES' => '1',
        'DZN_OWED_EVIDENCE_REFERENCE' => 'interim-owed-race-' . $label,
        'DZN_OWED_EVIDENCE_AT' => $evidenceAt,
        'DZN_OWED_REPLACEMENT_WORKER' => $worker,
        'DZN_OWED_REPLACEMENT_GATE' => $gate,
    );
};
// Same-key race: one canonical creation; both connections converge on the same Lesson/schedule.
$raceSourceSame = $owedMakeRaceSource('same', $owedMidnight + 2 * 86400 + 3 * 3600);
$raceSlotSame = $owedMidnight + 2 * 86400 + 5 * 3600;
$raceKeySame = dzn_ic_key('owed-race-same');
$raceEvidenceSame = gmdate('Y-m-d H:i:s');
$raceGateSame = $owedRaceRoot . '/same'; @mkdir($raceGateSame, 0700, true);
$raceW1 = $owedStartWorker($owedWorkerEnv($raceSourceSame['obligation_id'], $raceKeySame, $raceSlotSame, 'same', 'w1', $raceGateSame, $raceEvidenceSame));
$owedWaitMarker($raceGateSame . '/w1.locked');
$raceW2 = $owedStartWorker($owedWorkerEnv($raceSourceSame['obligation_id'], $raceKeySame, $raceSlotSame, 'same', 'w2', $raceGateSame, $raceEvidenceSame));
$owedWaitMarker($raceGateSame . '/w2.started');
usleep(250000);
$owedRaceReleasedAt = microtime(true);
file_put_contents($raceGateSame . '/release', 'go');
$raceSame1 = $owedFinishWorker($raceW1); $raceSame2 = $owedFinishWorker($raceW2);
$raceSame1Data = $raceSame1['result'] ?? array(); $raceSame2Data = $raceSame2['result'] ?? array();
dzn_ic_assert($raceSame1['exit'] === 0 && $raceSame2['exit'] === 0 && !empty($raceSame1Data['ok']) && !empty($raceSame2Data['ok']), 'Same-key concurrent owed issuance must converge without helper errors: ' . $raceSame1['stdout'] . $raceSame1['stderr'] . $raceSame2['stdout'] . $raceSame2['stderr']);
dzn_ic_assert(!empty($raceSame1Data['result']['created']) && !empty($raceSame2Data['result']['idempotent']) && (int) $raceSame1Data['result']['lesson_id'] === (int) $raceSame2Data['result']['lesson_id'] && (int) $raceSame1Data['result']['schedule_version_id'] === (int) $raceSame2Data['result']['schedule_version_id'], 'Same-key concurrent issuance must produce one Lesson/schedule and one idempotent replay');
dzn_ic_assert((float) $raceSame2Data['started_at'] < $owedRaceReleasedAt && (float) $raceSame2Data['ended_at'] > $owedRaceReleasedAt, 'The second same-key connection must have started before release and completed after the first committed');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d AND lesson_type='owed_replacement'", $raceSourceSame['lesson_id'])) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d", (int) $raceSame1Data['result']['lesson_id'])) === 1, 'Same-key race must commit exactly one owed Lesson and schedule');
// Different-key race: exactly one connection wins; the loser is refused as already issued.
$raceSourceDiff = $owedMakeRaceSource('diff', $owedMidnight + 3 * 86400 + 3 * 3600);
$raceSlotDiff = $owedMidnight + 3 * 86400 + 5 * 3600;
$raceKeyA = dzn_ic_key('owed-race-diff-a'); $raceKeyB = dzn_ic_key('owed-race-diff-b');
$raceEvidenceDiff = gmdate('Y-m-d H:i:s');
$raceGateDiff = $owedRaceRoot . '/diff'; @mkdir($raceGateDiff, 0700, true);
$raceDiffW1 = $owedStartWorker($owedWorkerEnv($raceSourceDiff['obligation_id'], $raceKeyA, $raceSlotDiff, 'diff-a', 'w1', $raceGateDiff, $raceEvidenceDiff));
$owedWaitMarker($raceGateDiff . '/w1.locked');
$raceDiffW2 = $owedStartWorker($owedWorkerEnv($raceSourceDiff['obligation_id'], $raceKeyB, $raceSlotDiff, 'diff-b', 'w2', $raceGateDiff, $raceEvidenceDiff));
$owedWaitMarker($raceGateDiff . '/w2.started');
usleep(250000);
$owedRaceDiffReleasedAt = microtime(true);
file_put_contents($raceGateDiff . '/release', 'go');
$raceDiff1 = $owedFinishWorker($raceDiffW1); $raceDiff2 = $owedFinishWorker($raceDiffW2);
$raceDiff1Data = $raceDiff1['result'] ?? array(); $raceDiff2Data = $raceDiff2['result'] ?? array();
dzn_ic_assert($raceDiff1['exit'] === 0 && $raceDiff2['exit'] === 0 && !empty($raceDiff1Data['ok']) && !empty($raceDiff1Data['result']['created']), 'The first different-key writer must create the single owed replacement');
dzn_ic_assert(empty($raceDiff2Data['ok']) && (string) ($raceDiff2Data['error']['message'] ?? '') === 'owed_replacement_already_issued' && (float) $raceDiff2Data['started_at'] < $owedRaceDiffReleasedAt && (float) $raceDiff2Data['ended_at'] > $owedRaceDiffReleasedAt, 'The losing different-key connection must be blocked and refused as already issued');
$raceWinnerLessonId = (int) $raceDiff1Data['result']['lesson_id']; $raceWinnerVersionId = (int) $raceDiff1Data['result']['schedule_version_id'];
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}lessons WHERE canonical_replacement_origin_lesson_id=%d AND lesson_type='owed_replacement'", $raceSourceDiff['lesson_id'])) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions WHERE lesson_id=%d", $raceWinnerLessonId)) === 1, 'Different-key race must commit exactly one owed Lesson and schedule');
// Recursive owed origin: cancel the owed replacement with academy_unavailable, creating a new
// obligation on the owed Lesson; its successor is issued from the owed Lesson origin.
$recursiveCancel = (new \Delnavazan\Platform\Core\Application\AcademyClassCommandService())->cancelClass($raceWinnerLessonId, $raceWinnerVersionId, 'academy_unavailable', 'Synthetic recursive owed cancellation');
$recursiveObRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_academy_obligations WHERE source_lesson_id=%d AND state='owed' LIMIT 1", $raceWinnerLessonId));
dzn_ic_assert($recursiveObRow && (string) $recursiveObRow->source_kind === 'academy_cancellation', 'Cancelling an owed replacement as academy-unavailable must establish a recursive academy obligation');
$recursiveSlot = $owedMidnight + 4 * 86400 + 5 * 3600;
$recursiveInput = array(
    'schedule_timezone' => 'UTC', 'local_wall_date' => gmdate('Y-m-d', $recursiveSlot), 'local_wall_time' => gmdate('H:i:s', $recursiveSlot),
    'duration_minutes' => 1, 'evidence_reference' => 'interim-owed-recursive-successor',
    'evidence_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'staff_record',
);
$recursiveIssued = $owedService->issue((int) $recursiveObRow->id, $recursiveInput, dzn_ic_key('owed-recursive-successor'));
$recursiveLesson = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}lessons WHERE id=%d", (int) $recursiveIssued['lesson_id']));
$recursiveEvents = $events((int) $recursiveIssued['lesson_id']);
dzn_ic_assert($recursiveLesson && (string) $recursiveLesson->lesson_type === 'owed_replacement' && (int) $recursiveLesson->canonical_replacement_origin_lesson_id === $raceWinnerLessonId && (int) $recursiveLesson->canonical_sequence > 0, 'The recursive owed replacement must be linked to the cancelled owed origin');
dzn_ic_assert(\Delnavazan\Platform\Core\Application\CanonicalLessonAuthorityValidator::valid($recursiveLesson, $recursiveEvents), 'The recursive owed replacement aggregate must pass the canonical Lesson validator');
dzn_ic_assert(count((new CanonicalAcademyObligationService())->forLesson($raceWinnerLessonId)) === 1 && count((new CanonicalAcademyObligationService())->forLesson($raceSourceDiff['lesson_id'])) === 1, 'Recursive issuance must preserve both source obligations');
while (time() < strtotime((string) $owedVersion->ends_at_utc . ' UTC') + 2) sleep(1);
wp_set_current_user(1);
$owedDelivered = $cancelStatus->applyStatus($owedReplacementId, (int) $owedVersion->id, array(
    'attendance_status' => 'delivered', 'correction_reason' => 'Synthetic delivered owed replacement',
    'evidence_reference' => 'interim-owed-delivered', 'evidence_channel' => 'staff_record',
), dzn_ic_key('owed-delivered'));
dzn_ic_assert(($owedDelivered['attendance_status'] ?? '') === 'delivered' && $lessonState($owedReplacementId) === 'completed', 'Delivering the owed replacement must complete the Lesson through the canonical attendance authority');
$owedEffective = $outcome($owedReplacementId);
dzn_ic_assert($owedEffective && (string) $owedEffective->outcome_code === 'delivered', 'Delivering the owed replacement must record the canonical delivered outcome');
$owedSnapshot = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $owedReplacementId));
dzn_ic_assert($owedSnapshot && (string) $owedSnapshot->lesson_kind === 'replacement' && (int) $owedSnapshot->derived_amount_minor === 12000, 'The delivered owed replacement must capture its remuneration snapshot as a replacement occurrence');
$owedEvaluation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_payability_evaluations WHERE lesson_id=%d AND applicable_slot=1", $owedReplacementId));
dzn_ic_assert($owedEvaluation && (string) $owedEvaluation->disposition === 'payable' && (string) $owedEvaluation->basis_code === 'delivered_occurrence' && (string) $owedEvaluation->lesson_kind === 'replacement', 'The delivered owed replacement must derive Teacher payability from delivered_occurrence');
$owedDeliveredReplay = $cancelStatus->applyStatus($owedReplacementId, (int) $owedVersion->id, array(
    'attendance_status' => 'delivered', 'correction_reason' => 'Synthetic delivered owed replacement',
    'evidence_reference' => 'interim-owed-delivered', 'evidence_channel' => 'staff_record',
), 'interim-owed-delivered-replay');
dzn_ic_assert(!empty($owedDeliveredReplay['idempotent']), 'A repeated delivered confirmation must converge without duplicate settlement or remuneration');
dzn_ic_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $owedReplacementId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $owedReplacementId)) === 1, 'Repeated delivery must not duplicate the snapshot or append another payability evaluation');
dzn_ic_assert(count((new CanonicalAcademyObligationService())->forLesson($sourceLessonId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_academy_obligations WHERE source_lesson_id=%d", $owedReplacementId)) === 0, 'Delivering the replacement must not create a duplicate obligation or alter the source obligation');

echo "Interim attendance and completion runtime passed\n";
