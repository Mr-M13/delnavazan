<?php
/** Source contract for explicit academy-owed replacement scheduling and delivery. */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$fail = array();
$expect = static function (bool $ok, string $message) use (&$fail): void { if (!$ok) $fail[] = $message; };

$plugin = $read('delnavazan-platform.php');
$authorityValidator = $read('src/Core/Application/CanonicalLessonAuthorityValidator.php');
$authorityService = $read('src/Core/Application/CanonicalLessonAuthorityService.php');
$authorityRepo = $read('src/Core/Infrastructure/Repository/CanonicalLessonAuthorityRepository.php');
$owedValidator = $read('src/Core/Application/CanonicalOwedReplacementValidator.php');
$owedService = $read('src/Core/Application/CanonicalAcademyObligationReplacementService.php');
$deliveryService = $read('src/Core/Application/CanonicalLessonDeliveryService.php');
$adminAttendance = $read('src/Core/Application/AdminAttendanceConfirmationService.php');
$diagnostics = $read('src/Core/Application/Diagnostics/TermDiagnosticsAssessor.php');
$runtime = $read('tests/interim-attendance-completion-runtime.php');
$raceHelper = $read('tests/academy-obligation-replacement-race-helper.php');
$capacity = $read('src/Core/Application/CommercialCapacityAuthority.php');
$financeFacts = $read('src/Core/Application/Finance/FinanceFacts.php');
$rescheduleService = $read('src/Core/Application/LessonRescheduleService.php');
$rescheduleRepo = $read('src/Core/Infrastructure/Repository/LessonRescheduleRepository.php');
$enrolmentRead = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$enrolmentView = $read('src/Admin/View/EnrolmentWorkspaceView.php');
$enrolmentController = $read('src/Admin/Controller/EnrolmentWorkspaceController.php');
$academyRead = $read('src/Core/Application/AcademyTabReadService.php');
$academyView = $read('src/Admin/View/AcademyTabView.php');
$academyController = $read('src/Admin/Controller/AcademyTabController.php');
$academyJs = $read('src/Admin/Assets/academy-tab.js');
$refusalCopy = $read('src/Admin/OperatorRefusalCopy.php');
$attendanceReview = $read('src/Core/Application/CanonicalAttendanceReviewQueueReadService.php');
$refusalRead = $read('src/Core/Infrastructure/Repository/CanonicalAttendanceRepository.php');

// Schema 67 is canonically deployed and verified in production. The current unreleased baseline is
// Schema 69 (migration 105 for FIN-016 remuneration agreements); the owed replacement slice itself
// still adds no schema migration beyond that baseline.
$expect(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '69'"), 'The owed replacement slice must track the current Schema 69 baseline');
$expect(!str_contains($read('src/Core/Infrastructure/Migration/Migrator.php'), '107_'), 'The owed replacement slice must not introduce a migration beyond the Schema 69 baseline');

// Distinct Phase-O provenance: never the Phase-M Student allowance path.
$expect(str_contains($authorityValidator, "'owed_replacement'") && str_contains($authorityValidator, 'CanonicalOwedReplacementValidator::valid'), 'The canonical Lesson validator must own a distinct owed-replacement provenance branch');
$expect(!str_contains($authorityValidator, 'academyObligation') && !str_contains($authorityValidator, 'CanonicalLessonDelivery') && !str_contains($authorityValidator, 'applicable_slot'), 'Phase-M validation separation pins must remain intact');
$expect(str_contains($authorityValidator, "if(\$type!=='replacement')return false;") && str_contains($authorityValidator, 'replacementEligible'), 'The existing Student replacement validation path must stay distinct');
$expect(str_contains($authorityService, 'createOwedReplacementWithinTransaction') && str_contains($authorityService, 'create_owed_replacement') && str_contains($authorityService, "if(\$type==='replacement')") && str_contains($authorityService, "if(\$type==='owed_replacement')"), 'Lesson authority must issue owed replacements through their own operation without changing Student replacement issuance');
$expect(str_contains($authorityService, 'owed_replacement_already_issued') && str_contains($authorityService, 'academy_obligation_required'), 'Lesson authority must enforce one replacement per obligation and origin');
$expect(str_contains($authorityService, 'owed_replacement_reschedule_required'), 'Cancelling an owed replacement outside the academy-unavailable re-obligation path must be refused');
$expect(str_contains($owedValidator, "OPERATION='create_owed_replacement'") && str_contains($owedValidator, "EVENT_REASON='canonical_owed_replacement_issued'") && str_contains($owedValidator, 'CanonicalAcademyObligationValidator::valid') && str_contains($owedValidator, 'replacementCreationCommands'), 'The owed replacement validator must bind the exact command, lifecycle event and canonical source obligation');
$expect(str_contains($owedValidator, 'activeOrigins'), 'Owed replacement lineage must fail closed on corrupted cyclic origins');
$expect(str_contains($authorityRepo, 'replacementByOrigin') && str_contains($authorityRepo, 'replacementCreationCommands'), 'The canonical repository must expose exact replacement origin and creation-command provenance');

// One transaction, explicit scheduling, duplicate prevention, no allowance consumption.
$expect(str_contains($owedService, 'public function preview(') && str_contains($owedService, 'public function issue(') && str_contains($owedService, 'public function forLesson('), 'The owed replacement authority must expose validated read, preview and issuance');
$expect(str_contains($owedService, 'ensureAndLockStudentRoot') && str_contains($owedService, 'createOwedReplacementWithinTransaction') && str_contains($owedService, 'scheduleWithinTransaction'), 'Owed replacement issuance must create the Lesson and first schedule in one locked transaction');
$expect(str_contains($owedService, 'owed_replacement_schedule_required') && str_contains($owedService, 'owed_replacement_schedule_invalid') && str_contains($owedService, 'requires_explicit_schedule') && str_contains($owedService, "'selected_local_date'=>null") && str_contains($owedService, "'selected_local_time'=>null"), 'Owed replacement scheduling must require explicit local date/time and never select one');
$expect(!str_contains($owedService, 'gmdate(\'Y-m-d\', time()'), 'Owed replacement scheduling must never derive a default date from the clock');
$expect(str_contains($owedService, 'dzn_canonical_owed_replacement_after_student_root_lock') && str_contains($owedService, 'public function createOwedReplacement(') === false && !str_contains($authorityService, 'public function createOwedReplacement('), 'Owed issuance must keep only the atomic caller-transaction seam and expose the race hook');
$expect(str_contains($runtime, 'student_slot_conflict') && str_contains($runtime, 'owed replacement Lesson') && str_contains($runtime, 'academy-obligation-replacement-race-helper.php') && str_contains($runtime, 'proc_open') && str_contains($runtime, 'owed_replacement_cancellation_requires_reobligation') && str_contains($runtime, 'recursive owed') && is_file($root . '/tests/academy-obligation-replacement-race-helper.php') && str_contains($raceHelper, 'dzn_canonical_owed_replacement_after_student_root_lock'), 'Runtime proof must cover in-transaction rollback, two-connection concurrency, attendance cancellation refusal and recursive owed origin');
$expect(str_contains($owedService, 'owed_replacement_already_issued') && str_contains($owedService, 'replacementByOrigin'), 'Owed replacement issuance must refuse a second replacement for the same obligation/origin');
$expect(str_contains($owedService, 'canSchedule') && str_contains($owedService, 'dzn_manage_canonical_lessons') && str_contains($owedService, 'dzn_manage_canonical_lesson_schedules'), 'Owed replacement scheduling must reuse canonical lesson and schedule capabilities');
$expect(str_contains($capacity, "==='owed_replacement'") && substr_count($capacity, "==='replacement'") >= 3, 'An owed replacement must not bind, satisfy or reopen a protected standard capacity interval');
$expect(str_contains($financeFacts, "'owed_replacement'") && str_contains($financeFacts, "owed_replacement'?'replacement'"), 'Finance must treat a delivered owed replacement as a remunerable replacement-class occurrence');
$expect(str_contains($rescheduleService, "academy_obligation_id") && str_contains($rescheduleService, 'replacement_academy_owed'), 'The Student replacement path must surface an academy obligation as the distinct academy-owed refusal');
$scheduleService = $read('src/Core/Application/CanonicalLessonScheduleService.php');
$expect(str_contains($scheduleService, 'EmergencySuspensionService::occurrenceSuspended') && str_contains($scheduleService, "lesson_suspended_under_bcp_001"), 'New or moved canonical schedules (including owed replacements) must refuse protected suspension occurrences');
$expect(str_contains($owedService, 'EmergencySuspensionService::teacherSuspended') && str_contains($owedService, "academy_suspension_active"), 'Owed replacement preview must expose the active suspension blocker');
$financeSnapshot = $read('src/Core/Application/Finance/LessonFinanceSnapshotService.php');
$financePayability = $read('src/Core/Application/Finance/LessonPayabilityService.php');
$financeOrchestration = $read('src/Core/Application/Finance/LessonFinanceOrchestrationService.php');
$expect(str_contains($authorityService, 'EmergencySuspensionService::occurrenceSuspended') && str_contains($authorityService, "lesson_suspended_under_bcp_001"), 'Administrator or direct canonical completion must refuse a protected suspension occurrence');
$expect(str_contains($financeSnapshot, 'EmergencySuspensionService::occurrenceSuspended') && str_contains($financeSnapshot, "lesson_suspended_under_bcp_001") && str_contains($financePayability, 'EmergencySuspensionService::occurrenceSuspended') && str_contains($financePayability, "lesson_suspended_under_bcp_001") && str_contains($financeOrchestration, "lesson_suspended_under_bcp_001"), 'Finance snapshot capture and payability initialization must refuse protected suspension occurrences without creating capture debt');
$expect(str_contains($owedValidator, "'replacement',self::LESSON_TYPE") && str_contains($authorityValidator, "array('standard','replacement','owed_replacement')") && str_contains($authorityService, "'replacement',CanonicalOwedReplacementValidator::LESSON_TYPE") && str_contains($owedService, "'replacement',CanonicalOwedReplacementValidator::LESSON_TYPE"), 'A cancelled Student replacement is an eligible academy-owed replacement origin');
$expect(str_contains($rescheduleRepo, "l.lesson_type<>'owed_replacement'") && str_contains($rescheduleRepo, 'l.lesson_type,') && str_contains($rescheduleService, 'replacement_origin_not_eligible'), 'Student replacement allocation and proposals must exclude owed-replacement origins early');
$expect(str_contains($enrolmentController, "case 'create_owed_replacement':\n                self::requireCap('dzn_manage_canonical_lessons');\n                self::requireCap('dzn_manage_canonical_lesson_schedules');\n                self::requireCap('dzn_manage_canonical_lesson_delivery');"), 'The workspace controller must explicitly verify all three owed replacement capabilities');
$expect(str_contains($diagnostics, '$owedReplacementIdSet') && str_contains($diagnostics, "count(array_filter(\$scheduledIds"), 'Term diagnostics must count only owed_replacement scheduled versions as owed replacement usage');
$expect(str_contains($enrolmentView, 'EmergencySuspensionService::occurrenceSuspended') && str_contains($enrolmentView, 'Completion deferred'), 'The class admin view must hide completion and explain the suspension deferral for a protected occurrence');
$expect(str_contains($academyRead, 'EmergencySuspensionService::teacherSuspended') && str_contains($academyRead, 'COALESCE(ta.teacher_id,l.teacher_id) teacher_id') && str_contains($academyRead, 'LEFT JOIN {$p}teacher_assignments ta ON ta.enrolment_id=l.enrolment_id AND ta.applicable_slot=1') && str_contains($academyRead, "'teacher_id' => (int) (\$row->teacher_id ?? 0),"), 'The Enrolments tab must gate owed replacement scheduling using the row Teacher identity and expose it on the composed class row');
$expect(str_contains($runtime, 'susp-admin-complete') && str_contains($runtime, 'lesson_suspended_under_bcp_001') && str_contains($runtime, 'finance_payability_evaluations') && str_contains($runtime, 'phase-m-origin') && str_contains($runtime, 'phase-m-owed-successor') && str_contains($runtime, 'The Enrolments tab must expose owed replacement scheduling for an individually exempted Teacher') && str_contains($runtime, 'The Enrolments tab must hide owed replacement scheduling for a non-exempt Teacher during suspension'), 'Runtime proof must cover admin completion/Finance/schedule suspension refusals, Academy tab exemption gate, exemption/reopen, and cancelled Student-replacement origin issuance');
$expect(str_contains($refusalCopy, "'academy_suspension_active'"), 'Missing operator sentence for the active suspension owed-replacement blocker');
$expect(str_contains($refusalCopy, "'replacement_origin_not_eligible'"), 'Missing operator sentence for the non-standard Student replacement refusal');
$expect(str_contains($rescheduleRepo, "source_lesson_id=%d AND state='owed'"), 'Replacement eligibility facts must read the canonical open academy obligation');

// Consistent class interfaces, no preselected date, failure sentences, review identity.
$expect(str_contains($enrolmentRead, 'academy_obligations') && str_contains($enrolmentView, 'create_owed_replacement') && str_contains($enrolmentView, "self::input('local_wall_date', 'Local date', 'date', '', true"), 'The Enrolment class interface must expose the obligation and an explicitly empty date field');
$expect(str_contains($enrolmentView, "self::input('local_wall_time', 'Local start time', 'time', '', true") && str_contains($enrolmentView, 'No date is preselected'), 'The Enrolment class interface must not preselect a time or hide the explicit selection requirement');
$expect(str_contains($enrolmentView, "self::timezoneSelect('schedule_timezone', 'Local timezone', '')"), 'The Enrolment class owed form must not preselect a timezone');
$expect(str_contains($deliveryService, 'owed_replacement_cancellation_requires_reobligation'), 'The canonical delivery authority must refuse a Student-requested cancellation on an owed replacement');
$expect(str_contains($adminAttendance, 'owed_replacement_cancellation_requires_reobligation'), 'Attendance preview must expose the owed-replacement Student-cancellation blocker');
$expect(str_contains($diagnostics, "'owed_replacement'") && str_contains($diagnostics, "'owed_replacement' => count(\$owedReplacement)") && str_contains($diagnostics, "'owed_replacement_applicable_versions'"), 'Term diagnostics must report owed replacements separately from Student replacement usage');
$expect(str_contains($enrolmentController, "case 'create_owed_replacement':") && str_contains($enrolmentController, 'CanonicalAcademyObligationReplacementService'), 'The workspace controller must route the owed replacement action through the canonical service');
$expect(str_contains($academyRead, 'owed_obligation_id') && str_contains($academyRead, 'can_schedule_owed_replacement') && str_contains($academyRead, "!== 'owed_replacement'"), 'The Enrolments tab must expose the owed replacement action and hide cancel for an owed replacement');
$expect(str_contains($academyView, 'data-dzn-academy-open="class-owed-replacement"') && str_contains($academyView, '<input type="date" name="local_wall_date" required>') && str_contains($academyView, '<input type="time" name="local_wall_time" step="60" required>'), 'The Enrolments modal must require explicit empty date and time fields');
$expect(str_contains($academyController, "'class_owed_replacement'") && str_contains($academyController, 'CanonicalAcademyObligationReplacementService') && str_contains($academyController, 'OperatorRefusalCopy::sentence'), 'The Enrolments controller must route the modal action and map canonical refusals');
$expect(str_contains($academyJs, "operation === 'class-owed-replacement'") && str_contains($academyJs, "dateField.value = ''") && str_contains($academyJs, "timeField.value = ''") && str_contains($academyJs, "zoneField.value = ''"), 'The Enrolments modal must clear any date, time or timezone value on open');
foreach (array('academy_obligation_required', 'owed_replacement_origin_not_eligible', 'owed_replacement_already_issued', 'owed_replacement_schedule_required', 'owed_replacement_schedule_invalid', 'owed_replacement_evidence_reference_required', 'owed_replacement_evidence_time_invalid', 'owed_replacement_duration_invalid', 'owed_replacement_request_key_required', 'owed_replacement_creation_failed', 'owed_replacement_schedule_failed', 'owed_replacement_replay_conflict', 'owed_replacement_reschedule_required', 'owed_replacement_cancellation_requires_reobligation') as $code) {
    $expect(str_contains($refusalCopy, "'" . $code . "'"), 'Missing operator sentence for owed replacement refusal: ' . $code);
}
$expect(str_contains($attendanceReview, "type==='replacement'||\$type==='owed_replacement'") && str_contains($refusalRead, "l.lesson_type='replacement' OR l.lesson_type='owed_replacement'"), 'Attendance review must identify an owed replacement as a replacement class');
$expect(str_contains($read('src/Core/Application/PortalOwnerReadPorts.php'), "owed_replacement'?'replacement'"), 'Student and Teacher portal reads must present an owed replacement as a replacement class');

if ($fail) {
    fwrite(STDERR, "Academy obligation replacement contract failed:\n  " . implode("\n  ", $fail) . "\n");
    exit(1);
}
echo "academy-obligation-replacement-contract: OK\n";
