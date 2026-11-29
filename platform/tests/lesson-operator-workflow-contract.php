<?php
declare(strict_types=1);

$root=dirname(__DIR__);
$screen=file_get_contents($root.'/src/Admin/Controller/ScreenController.php');
$read=file_get_contents($root.'/src/Core/Application/CoreReadService.php');
$workflow=file_get_contents($root.'/src/Core/Application/LessonOperationsReadService.php');
$navigation=file_get_contents($root.'/src/Admin/Controller/Menu.php');
$expect=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};

$expect(str_contains($navigation,"['Classes', 'dzn_manage_lessons', 'dzn-lesson'")&&str_contains($navigation,'add_submenu_page(self::ROOT_SLUG, $label, $label, $capability, $slug, $callback)'),'Classes must remain a capability-gated Delnavazan application route.');
$expect(str_contains($screen,"if(\$entity==='lesson')")&&str_contains($screen,"classOperatorRows()")&&str_contains($screen,'<th>Student / course</th>')&&str_contains($screen,'<th>Class status</th>')&&str_contains($screen,'<th>Schedule</th>')&&str_contains($screen,'<th>Next step</th>'),'Class list must show a human workflow with its next operator step.');
$expect(str_contains($read,'public function lessonOperatorRows(): array')&&str_contains($read,'new LessonOperationsReadService())->recent()'),'Class rows must use the application read seam.');
$expect(str_contains($read,'public function classOperatorRows(): array')&&str_contains($read,'new ConfirmedIntroBookingReadService())->upcoming()'),'Class rows must merge confirmed introductory bookings without bypassing the Lesson read seam.');
$expect(str_contains($workflow,"current_user_can('dzn_manage_lessons')")&&str_contains($workflow,"current_user_can('dzn_manage_canonical_lessons')")&&str_contains($workflow,'CanonicalLessonAuthorityValidator::valid'),'Canonical class rows must stay behind their capability and validated lifecycle authority.');
$expect(str_contains($workflow,'CanonicalLessonScheduleReadService())->forLesson')&&str_contains($workflow,"current_user_can('dzn_manage_canonical_lesson_schedules')"),'Canonical schedule state must come from its protected, integrity-checked read authority.');
$expect(str_contains($screen,'lessonOperatorRecord($id)')&&str_contains($workflow,'public function operatorRecord(int $lessonId): ?object')&&str_contains($read,'public function canonicalLesson(int $lessonId): ?object'),'Canonical class detail must resolve through the application read seam.');
$expect(str_contains($screen,'forLessonCompletion')&&str_contains($screen,'forLessonDelivery')&&str_contains($screen,'CanonicalLessonScheduleReadService())->forLesson('),'Completion, delivery and schedule editing must use their capability-specific schedule read paths.');
$expect(str_contains($screen,'self::lessonOperationsSection($record,$canonicalLesson)')&&str_contains($screen,'Open this class in the Enrolment workspace')&&str_contains($screen,'admin.php?page=dzn-enrolment-workspace&class_id=')&&!str_contains($screen,'if($canonicalLesson){self::canonicalLessonCompletionForm($record)')&&str_contains($screen,"lifecycle_state!=='authorised'")&&str_contains($screen,'private static function canonicalLessonCompletionForm(object $lesson): void'),'The Classes record is read-only and signposts the Enrolment workspace, so the legacy and canonical write forms can no longer compete.');
$expect(str_contains($workflow,"'Ready to schedule'")&&str_contains($workflow,"'Schedule class'")&&str_contains($workflow,"'Review class'"),'Class states must lead operators to a readable next action.');
$expect(str_contains($workflow,'usort($rows')&&str_contains($workflow,"'Schedule needs review'"),'Schedule integrity issues and unscheduled classes must surface ahead of completed records.');
$expect(str_contains($workflow,"\$canonical->lifecycle_state==='authorised')\$row->class_status='Scheduled'")&&str_contains($workflow,"\$lesson->lifecycle_state==='authorised')\$lesson->class_status='Scheduled'"),'Canonical class status must reflect an applicable schedule without changing its lifecycle authority.');
$expect(str_contains($screen,"'standard'=>'Regular class'")&&str_contains($screen,"'replacement'=>'Replacement class'"),'Class type labels must read clearly on the operator detail screen.');
$expect(str_contains($screen,"array('version_number','local_wall_date','local_wall_time','schedule_timezone')")&&str_contains($screen,'schedulePointer!==(int)')&&str_contains($screen,'bool $readOnly=false')&&str_contains($screen,'if($readOnly)return;'),'Legacy schedule detail must be curated and read-only, and a stale pointer must still stop any remaining scheduling action.');

echo "PASS lesson operator workflow, canonical authority handoff, and schedule ownership\n";
