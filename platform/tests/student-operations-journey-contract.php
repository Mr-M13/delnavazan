<?php
// Source contract for the operator journey: read-only queue, ordered authorities, and bounded teacher search.
$root=dirname(__DIR__);
$queue=file_get_contents($root.'/src/Core/Application/AcademyJourneyReadService.php');
$dashboard=file_get_contents($root.'/src/Admin/Controller/AcademyOperationsController.php');
$core=file_get_contents($root.'/src/Admin/Controller/CoreDatasetReadinessController.php');
$assignment=file_get_contents($root.'/src/Core/Application/TeacherAssignmentService.php');
$identity=file_get_contents($root.'/src/Admin/Controller/StudentIdentityAuthorityController.php');
$acceptance=file_get_contents($root.'/src/Admin/Controller/CoordinationCaseController.php');
foreach(array($queue,$dashboard,$core,$assignment,$identity,$acceptance)as$source)if($source===false)throw new RuntimeException('Student operations source missing');
foreach(array("current_user_can('dzn_view_booking_requests')",'booking_request_contact_snapshots','LIMIT %d OFFSET %d','needs_action','privacy_erased_at IS NULL','esc_like($term)')as$fragment)if(!str_contains($queue,$fragment))throw new RuntimeException('Searchable, bounded, privacy-aware operations queue contract missing: '.$fragment);
foreach(array('classAttentionRows()','Open intro bookings','dzn-post-intro-attention','dzn-enrolment-workspace')as$fragment)if(!str_contains($dashboard,$fragment))throw new RuntimeException('Overview attention inbox contract missing: '.$fragment);
if(str_contains($dashboard,'journeyDetail(')||str_contains($dashboard,'detail_request_id'))throw new RuntimeException('The Overview must not re-render the ordered journey detail; the coordination case owns it');
$blocker=file_get_contents($root.'/src/Core/Application/CoordinationBlockerAssessment.php');
$workspace=file_get_contents($root.'/src/Admin/View/CoordinationWorkspaceView.php');
foreach(array('Initial Teacher assignment is missing','Student account is not connected','Assign accepted Teacher','Issue account invitation','#enrolment',"'available' =>","'capability' =>")as$fragment)if(!str_contains($blocker,$fragment))throw new RuntimeException('Contextual stage blocker contract missing: '.$fragment);
foreach(array('Action required','dzn-blocker','What to do','Once resolved')as$fragment)if(!str_contains($workspace,$fragment))throw new RuntimeException('Coordination stage view contract missing: '.$fragment);
foreach(array('check_admin_referer( \'dzn_core_dataset_\' . $action )','current_user_can( self::ACTIONS[ $action ] )','new TeacherAssignmentService()','replacementTeacherSelect','teacher_course_eligibilities','current_load','TeacherAssignmentService')as$fragment)if(!str_contains($core,$fragment))throw new RuntimeException('Core command or bounded eligible-teacher UX contract missing: '.$fragment);
if(!str_contains($assignment,'$source[\'arrangement\']->teacher_id')||!str_contains($assignment,'authorizeReplacementEvidence')||!str_contains($assignment,'active_future_schedule_exists'))throw new RuntimeException('Assignment authority must bind initial assignment to accepted arrangement and preserve replacement guards');
if(str_contains($dashboard,'INSERT INTO')||str_contains($dashboard,'UPDATE ')||str_contains($core,'UPDATE {$p}teacher_assignments')||str_contains($core,'INSERT INTO {$p}teacher_assignments'))throw new RuntimeException('Admin journey must not bypass canonical write authority');
if(!str_contains($identity,'name===\'booking_request_id\'?$requestId:\'\''))throw new RuntimeException('Identity authority must retain contextual booking prefill');
foreach(array('studentSearch()','studentSelector()','LIMIT 25','esc_like($query)')as$fragment)if(!str_contains($identity,$fragment))throw new RuntimeException('Identity review must find Students by human context with bounded search');
foreach(array('SELECT s.id,s.display_name','name="student_id" value="\'.(int)$studentId','acceptancePrincipalOptions','Accepting Student/Guardian account','principal_q','dzn_final_acceptance')as$fragment)if(!str_contains($acceptance,$fragment))throw new RuntimeException('Acceptance must carry resolved identity and search known authority accounts');
echo "Student operations journey contract passed\n";
