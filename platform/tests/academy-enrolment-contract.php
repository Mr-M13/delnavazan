<?php
/**
 * Source contract for the Phase 4 enrolment and class-management surface.
 *
 * It proves the confirmed double-row rendering bug is gone, the detail is current-Term-only while
 * legacy rows stay readable, both schedule truths are deduped by lesson, stray unscheduled lessons
 * are an integrity warning rather than a class, class cancellation is one atomic operation with
 * server-side version validation and both capabilities, and every class action is gated by the
 * capability that executes it.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$require = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$service = $read('src/Core/Application/AcademyTabReadService.php');
$progress = $read('src/Core/Application/AcademyTermProgress.php');
$detail = $read('src/Core/Application/AcademyClassDetailReadService.php');
$commands = $read('src/Core/Application/AcademyClassCommandService.php');
$schedule = $read('src/Core/Application/CanonicalLessonScheduleService.php');
$lessonAuthority = $read('src/Core/Application/CanonicalLessonAuthorityService.php');
$attendanceAuthority = $read('src/Core/Application/AdminAttendanceConfirmationService.php');
$intake = $read('src/Core/Application/CanonicalAttendanceIntakeService.php');
$settlement = $read('src/Core/Application/CanonicalAttendanceSettlementService.php');
$delivery = $read('src/Core/Application/CanonicalLessonDeliveryService.php');
$recordingService = $read('src/Core/Application/Recording/RecordingPlaybackGrantService.php');
$runtime = $read('tests/academy-enrolment-runtime.php');
$cancelHold = $read('tests/academy-enrolment-cancel-hold.php');
$controller = $read('src/Admin/Controller/AcademyTabController.php');
$view = $read('src/Admin/View/AcademyTabView.php');
$js = $read('src/Admin/Assets/academy-tab.js');
$css = $read('src/Admin/Assets/admin.css');

// ---------------------------------------------------------------------------
// 1. The confirmed double-<tr> rendering bug.
// ---------------------------------------------------------------------------
$require(preg_match('/private static function classRow\(.*?\n    \}/s', $view, $match) === 1, 'classRow must be a single method');
$classRow = $match[0];
$require(substr_count($classRow, "echo '<tr") === 1, 'classRow must emit exactly one <tr>');
$require(substr_count($classRow, 'dzn-academy-action-cell') === 1, 'classRow must emit exactly one action cell');
$require(substr_count($classRow, 'data-label="Action"') === 1, 'classRow must emit exactly one Action cell');
$require(substr_count($classRow, "echo '<td") === 5, 'classRow must emit the five cells of one authoritative session');
$require(str_contains($classRow, 'self::classEvidence('), 'The class evidence must live inside the one class row');
$require(str_contains($view, '<details class="dzn-academy-class-detail">'), 'The class evidence must be an in-row details disclosure, not a second populated row');
$require(str_contains($view, '<th scope="col">Evidence</th>'), 'The class table must expose an Evidence column');
$require(str_contains($view, 'One row per authoritative session') || str_contains($view, 'exactly one <tr>'), 'The view must document one row per authoritative session');

// Legitimate per-Term numbering is distinct from duplicate rendering: the label stays the
// canonical sequence and the list is current-Term-only, so two Terms cannot both read Class 1.
$require(str_contains($service, '$currentTerm > 0 && $termId !== $currentTerm'), 'The class detail must be current-Term-only');
$require(str_contains($service, '$currentTerm < 1 && $termId > 0'), 'A legacy enrolment without a current Term must keep its legacy rows readable');
$require(str_contains($service, "'legacy_phase1'") || str_contains($service, 'record_model'), 'Legacy record models must remain readable');

// Dedupe legacy/canonical schedule truth by lesson id with canonical preference.
$require(str_contains($service, '$seen[$enrolmentId][(int) $row->id]'), 'The class list must dedupe by lesson id');
$require(str_contains($service, "'canonical' source") && str_contains($service, "'legacy' source"), 'nextClasses must label both schedule truths');
$require(str_contains($service, '$rank = (string) $row->source === \'canonical\' ? 0 : 1;'), 'nextClasses must prefer the canonical schedule truth');
$require(str_contains($service, 'legacy_canonical_duplicates'), 'A duplicate schedule truth must be reported as an integrity fact');

// Stray unscheduled lessons are excluded and captioned, never deleted or shown as scheduled.
$require(str_contains($service, 'stray_unscheduled'), 'A lesson without a schedule must be an integrity warning');
$require(str_contains($service, '$starts === \'\'') && str_contains($service, '$integrity[$enrolmentId][\'stray_unscheduled\']++'), 'The stray lesson must be excluded from the class list');
$require(str_contains($view, 'dzn-academy-integrity') && str_contains($view, 'no schedule and are excluded'), 'The integrity warning must be visible');
$require(!preg_match('/\bDELETE\b/', $service), 'The Academy read service must never delete data');

// The Term #7 cause stays unverified: Phase 4 must not attribute it.
$require(!str_contains($service, 'Term #7') && !str_contains($view, 'Term #7'), 'Phase 4 must not encode an unverified Term #7 cause');

// ---------------------------------------------------------------------------
// 2. The 12-session authoritative progress composition.
// ---------------------------------------------------------------------------
$require(str_contains($progress, 'public const SESSIONS = 12;'), 'The progress visual must expose twelve sessions');
foreach (array('completed', 'awaiting', 'cancelled', 'absent', 'rescheduled', 'not_funded') as $status) {
    $require(str_contains($progress, "'" . $status . "' =>"), 'Missing authoritative progress status: ' . $status);
}
$require(str_contains($progress, "'attendance_verified'"), 'A completed session must distinguish verified attendance from completion by elapsed time');
$require(str_contains($progress, 'CommercialTermFundingService') === false, 'The progress composition must not invent funding; the read service passes the existing authority result');
$require(str_contains($service, 'CommercialTermFundingService::standardAllowance($termId)'), 'Funding must come from the existing commercial funding authority');
$require(str_contains($service, 'AcademyTermProgress::compose('), 'The row count and the visual must share one composition');
$require(str_contains($service, 'AcademyTermProgress::renewalCaption('), 'The renewal caption must come from the same composition');
$require(str_contains($service, "'term_progress' => \$progress") && str_contains($service, "'renewal_caption' =>"), 'The enrolment row must carry the composed progress and renewal caption');
$require(str_contains($view, 'dzn-academy-progress') && str_contains($view, 'role="img"') && str_contains($view, 'aria-label="' . "'"), 'Every session indicator must expose an accessible text status');
$require(str_contains($view, 'AcademyTermProgress::STATUS_LABELS'), 'The visible legend must use the same status vocabulary');
$require(str_contains($css, 'grid-template-columns: repeat(6, 1.4rem)'), 'The indicators must render two rows of six where practical');
foreach (array('completed', 'awaiting', 'cancelled', 'absent', 'rescheduled', 'not_funded') as $status) {
    $require(str_contains($css, '.dzn-academy-session--' . $status), 'Each status must have a distinct non-colour shape: ' . $status);
}
$require(str_contains($view, 'renewal_caption'), 'The enrolment row must render the renewal count/history caption');

// ---------------------------------------------------------------------------
// 3. Expandable class evidence and its permissions.
// ---------------------------------------------------------------------------
$require(str_contains($detail, 'CanonicalAttendanceReadService') && str_contains($detail, '->forOccurrence('), 'Attendance must compose the canonical attendance read');
$require(str_contains($detail, 'CanonicalLessonDeliveryReadService') && str_contains($detail, '->forLesson('), 'Delivery must compose the canonical delivery read');
$require(str_contains($detail, 'RecordingPlaybackGrantService') && str_contains($detail, '->descriptorForRecording('), 'Recording presentation must compose the read-only playback descriptor for the exact recording');
$require(!str_contains($detail, 'issueForRecording('), 'A class detail must never issue a playback grant');
$require(!str_contains($detail, 'insertAccessEvent('), 'A class detail must never write a playback access event');
$require(!str_contains($detail, 'AdminAttendanceConfirmationService'), 'The read service must not call a write command');
$require(!preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i', $detail), 'The class detail read must not write');
$require(str_contains($detail, "ATTENDANCE_CAP = 'dzn_view_canonical_attendance_review'"), 'Attendance evidence must require the attendance-review capability');
$require(str_contains($detail, "DELIVERY_CAP = 'dzn_manage_canonical_lesson_delivery'"), 'Delivery evidence must require the delivery capability');
$require(str_contains($detail, "'dzn_view_recording_operations'") && str_contains($detail, "'dzn_manage_recording_operations'") && str_contains($detail, "'dzn_manage_recording_legal_hold'"), 'Recording evidence must require a recording-operations capability');
$require(str_contains($detail, "'permission'"), 'A missing permission must be an explicit permission state, never an empty answer');
$require(str_contains($detail, 'unavailable'), 'A failed source must be explicit');
$require(str_contains($detail, 'join_at_utc') && str_contains($detail, 'leave_at_utc') && str_contains($detail, 'qualifying_seconds'), 'The detail must carry join/leave and the qualifying attendance measure');
$require(str_contains($detail, 'duration_ms'), 'The detail must carry the distinct recording duration');
$require(str_contains($detail, 'classroom_state') && str_contains($detail, 'projection_state') && str_contains($detail, 'meet_uri_digest'), 'The detail must carry the Meet projection and link-recorded state');
$require(str_contains($detail, 'NotificationDeliveryStatusReadService'), 'The detail must compose notification evidence');
$require(str_contains($view, 'Join / leave') && str_contains($view, 'Absence request') && str_contains($view, 'Recording') && str_contains($view, 'Notifications'), 'The class detail must render schedule, Meet, notification, absence, attendance and recording evidence');

// Do not assume scheduled = delivered.
$require(str_contains($view, "if (\$outcome === 'delivered')"), 'Delivered must be an explicit outcome, not the scheduled state');
$require(str_contains($view, 'Completed from elapsed time; attendance not verified'), 'A presumed completion must be labelled as unverified');
$require(str_contains($progress, "'Scheduled; attendance is not assumed.'"), 'A scheduled session must state that attendance is not assumed');

// ---------------------------------------------------------------------------
// 4. Class actions and atomic cancellation.
// ---------------------------------------------------------------------------
$require(str_contains($commands, "RESCHEDULE_CAP = 'dzn_manage_canonical_lesson_schedules'"), 'The schedule release capability must be explicit');
$require(str_contains($commands, 'current_user_can(self::CANCEL_CAP) && current_user_can(self::RESCHEDULE_CAP)'), 'Cancellation must require both capabilities up front');
$require(str_contains($service, 'self::classActions($authorised, $started, $scheduleVersionId)') && str_contains($service, "'can_cancel' => \$actions['cancel']"), 'The class action projection must be the single state source for the row');
$require(str_contains($commands, 'repository->begin()') && str_contains($commands, 'repository->commit()') && str_contains($commands, 'repository->rollback()'), 'Class cancellation must own one transaction');
$require(str_contains($commands, '->releaseWithinTransaction(') && str_contains($commands, '->cancelWithinTransaction('), 'Cancellation must compose the caller-owned release and cancellation');
$require(str_contains($schedule, 'public function releaseWithinTransaction('), 'The schedule authority must expose a caller-owned release');
$require(str_contains($lessonAuthority, 'public function cancelWithinTransaction('), 'The lesson authority must expose a caller-owned cancellation');
$require(str_contains($commands, 'if ($scheduleVersionId < 1) throw new \InvalidArgumentException(') && str_contains($commands, "'stale_schedule_version'"), 'A zero schedule version must be refused, never skipped');
$require(str_contains($commands, 'releaseWithinTransaction(') && strpos($commands, 'releaseWithinTransaction(') < strpos($commands, 'cancelWithinTransaction('), 'The occurrence must be released before the Lesson is cancelled');
$require(!str_contains($commands, 'if ($scheduleVersionId > 0) {'), 'The silent zero-version release skip must be gone');
$transitionSource = (string) substr($lessonAuthority, (int) strpos($lessonAuthority, 'private function transition('));
$replayCommandPos = strpos($transitionSource, 'if($winner=$this->repository->command($digest))return $this->replay(');
$advanceGuardPos = strpos($transitionSource, 'assertAdvanceCancellationAllowed($lessonId)');
$require($replayCommandPos !== false && $advanceGuardPos !== false && $replayCommandPos < $advanceGuardPos, 'A fully validated committed cancellation replay must return before the fresh-write advance guard');
$require(str_contains($runtime, "'academy_unavailable', 'boundary-academy-retry'") && str_contains($runtime, "'attested_non_delivery', 'boundary-attested-retry'"), 'The runtime must cover both guarded advance-cancellation reasons across the scheduled start boundary');
$require(substr_count($runtime, 'academy-enrolment-cancel-hold.php') >= 2 && str_contains($runtime, "'conflict-retry'"), 'The runtime must exercise the conflict retry with two connections before the first commits');
$require(str_contains($commands, '$key . \':release\''), 'The release must keep its own idempotency key for retry replay');
$require(str_contains($commands, "'academy-class-cancel:' . \$lessonId . ':' . \$scheduleVersionId . ':' . \$reason . ':' . hash('sha256', \$reference) . ':' . (int) get_current_user_id()"), 'Cancellation idempotency must include schedule version, reason, evidence reference digest and actor');
$require(str_contains($commands, 'storedCancellationEvidenceAt') && str_contains($commands, "->evidence_at"), 'A cancellation retry must reuse the stored evidence instant instead of regenerating conflicting evidence');
$require(str_contains($commands, 'IdempotencyConflictException') && str_contains($commands, 'continue;'), 'A concurrent identical cancellation conflict must re-resolve the stored evidence and replay');
$require(str_contains($lessonAuthority, '},$ownTransaction);'), 'The lesson transition must honour the caller-owned transaction');
$require(str_contains($commands, 'AdminAttendanceConfirmationService') && str_contains($commands, '->confirm('), 'Change attendance must reuse the attendance-review command');
$require(str_contains($commands, 'public function applyAttendanceStatus(') && str_contains($commands, "AdminAttendanceConfirmationService::STATUSES"), 'The Academy attendance selector must delegate status application to the attendance-review authority');
$require(str_contains($commands, '->applicableVersion(') && str_contains($commands, "applyAttendanceStatus(\$lessonId, (int) \$version->id, 'student_no_show'"), 'The legacy Absent command must delegate to the unified canonical status path, never write an isolated outcome');
$require(str_contains($intake, 'CanonicalLessonDeliveryGuard())->effective(') && str_contains($intake, 'resolveAdjudicatedOutcomeForIntent(') && str_contains($delivery, "'correct_outcome'") && str_contains($delivery, "'reconcile_completion_non_delivery'") && str_contains($delivery, "'dispute_completion'"), 'Attendance adjudication must correct an existing authorised outcome append-only instead of failing or duplicating it');
$require(str_contains($delivery, "if(\$effective!==null&&(string)\$effective->outcome_code===\$outcomeCode)") && str_contains($intake, "'-intent-'.\$intentDecisionId.'-e'.\$expectedPredecessorId") && str_contains($settlement, "'attendance-settlement-correct-'.\$uid.'-'.\$automaticPredecessorId"), 'Matching outcomes must converge idempotently and repeated correction cycles must use transition-unique delivery keys');
$require(str_contains($attendanceAuthority, 'CanonicalAttendanceIdempotency::evidence($reference)') && str_contains($attendanceAuthority, 'JSON_INVALID_UTF8_SUBSTITUTE') && str_contains($attendanceAuthority, "throw new \\RuntimeException('attendance_status_audit_failed')"), 'Administrator audit evidence must retain multibyte reasons verbatim and fail surfaced if audit persistence fails');
$require(str_contains($attendanceAuthority, "array('open', 'ready_for_review', 'settlement_pending')") && str_contains($attendanceAuthority, "':case-close'") && str_contains($attendanceAuthority, 'for ($attempt = 1; $attempt <= 2; $attempt++)') && str_contains($attendanceAuthority, 'dzn_attendance_case_close_pending'), 'Applying a non-blocking outcome must close an existing open attendance case with bounded stale-version retry and honest secondary-pending reporting');
$require(str_contains($attendanceAuthority, "(string) \$existingDecision->operation !== 'reassess' || (int) (\$existingDecision->case_id ?? 0) !== \$caseId") && !str_contains($attendanceAuthority, '$existingDecision->lesson_id !== $lessonId'), 'Reassess replay validation must use the persisted operation and case identity, never the NULL command lesson_id');
$require(str_contains($attendanceAuthority, "public const STATUSES = array('delivered','student_no_show','interruption','teacher_non_delivery','cancelled','review_required','record_no_change','reassess')"), 'The attendance authority must declare the controlled canonical statuses');
$require(str_contains($attendanceAuthority, "applyNonBlockingOutcomeStatus(") && str_contains($attendanceAuthority, "'student_no_show' || \$status === 'interruption'") && str_contains($attendanceAuthority, '->captureAfterCompletion($lessonId'), 'No-show and interruption statuses must use canonical delivery/completion/Finance authorities');
$require(str_contains($attendanceAuthority, "in_array(\$effectiveCode, array('student_no_show', 'interruption', 'cancelled'), true)") && str_contains($attendanceAuthority, 'academy_obligation_cannot_be_removed'), 'Delivered correction must handle prior non-blocking outcomes and preserve obligation checks');
$require(str_contains($attendanceAuthority, 'public function applyStatus(') && str_contains($attendanceAuthority, "'attendance_status_invalid'") && str_contains($attendanceAuthority, "'attendance_correction_reason_required'"), 'Status application must validate the selected status and require a correction reason');
$require(str_contains($attendanceAuthority, 'administrator_attendance_status_correction') && str_contains($attendanceAuthority, 'admin_classroom.attendance_status_applied') && str_contains($attendanceAuthority, 'evidence_reference_digest'), 'Attendance status corrections must write an append-only administrator audit event with digest-only reference and correction reason');
$require(str_contains($attendanceAuthority, 'CanonicalAttendanceIntakeService') && str_contains($attendanceAuthority, '->adjudicate(') && str_contains($attendanceAuthority, '->reassess(') && str_contains($attendanceAuthority, '->submitClaim('), 'Non-delivered attendance statuses must use the canonical attendance intake/adjudication/reassessment authority');
$require(str_contains($service, 'ac.id attendance_case_id') && str_contains($service, "'attendance_status_text' =>"), 'The Academy class read must expose the canonical attendance case identity and current status text');
$require(str_contains($view, 'name="attendance_status"') && str_contains($view, 'value="student_no_show"') && str_contains($view, 'value="interruption"') && str_contains($view, 'value="review_required"') && str_contains($view, 'value="teacher_non_delivery"') && str_contains($view, 'value="cancelled"') && str_contains($view, 'name="cause_code"') && str_contains($view, 'value="record_no_change"') && str_contains($view, 'value="reassess"') && str_contains($view, 'name="correction_reason"') && str_contains($view, 'data-dzn-academy-current-attendance'), 'The Classes tab dialog must display the current canonical attendance state and offer the authorised status/correction-reason selector');
$require(str_contains($controller, 'applyAttendanceStatus(') && str_contains($controller, "'attendance_status_invalid'") && str_contains($controller, "'attendance_correction_reason_required'"), 'The controller must route the attendance selector and map its validation refusals');
$require(str_contains($js, 'data-dzn-academy-current-attendance') && str_contains($js, 'data-attendance-status') && str_contains($js, 'data-default-attendance-status') && str_contains($js, "select.value = preset || fallback || 'delivered'"), 'The attendance dialog script must populate the current canonical status, reset the selector on every open and keep the Absent preset');
$require(str_contains($service, "in_array(\$state, array('authorised', 'completed'), true) && \$occurrenceEnded") && str_contains($service, "'status_label' => \$state === 'cancelled'") && str_contains($service, '? self::classStatusLabel($statusKey)'), 'The Classes tab selector must include completed ended Lessons, keep Cancelled label precedence and use the true canonical status label for review/non-delivery outcomes');
$enrolmentView = $read('src/Admin/View/EnrolmentWorkspaceView.php');
$enrolmentController = $read('src/Admin/Controller/EnrolmentWorkspaceController.php');
$enrolmentRead = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$require(str_contains($enrolmentView, 'Current canonical attendance state') && str_contains($enrolmentView, "formStart('class_attendance_status'") && str_contains($enrolmentView, 'name="correction_reason"') && str_contains($enrolmentView, "self::input('evidence_reference'") && !str_contains($enrolmentView, "formStart('class_delivery'"), 'The Active Enrolments class view must display the current canonical state and use one canonical status selector with reason/evidence instead of the split delivery form');
$require(str_contains($enrolmentView, 'value="student_no_show"') && str_contains($enrolmentView, 'value="interruption"') && str_contains($enrolmentView, 'value="teacher_non_delivery"') && str_contains($enrolmentView, 'value="cancelled"') && str_contains($enrolmentView, 'name="cause_code"') && str_contains($enrolmentView, 'value="review_required"') && str_contains($enrolmentView, 'value="record_no_change"') && str_contains($enrolmentView, 'value="reassess"') && str_contains($enrolmentView, 'Confirm attended'), 'The Active Enrolments selector must offer every canonical status and keep the Confirm attended wording');
$require(str_contains($enrolmentController, "case 'class_attendance_status':") && str_contains($enrolmentController, 'applyAttendanceStatusFromPost(') && str_contains($enrolmentController, 'AcademyClassCommandService') && str_contains($enrolmentController, "'attendance_status_invalid'"), 'The Active Enrolments controller must route every attendance status through the unified command and map refusals');
$require(str_contains($enrolmentRead, "'student_no_show' => array('no_show', 'Student no-show'") && str_contains($enrolmentRead, "'teacher_non_delivery'") && str_contains($enrolmentRead, "'closed_no_change'"), 'The Active Enrolments read must expose the current canonical attendance/delivery state labels');
$require(str_contains($commands, 'CanonicalLessonScheduleService') && str_contains($commands, '->revise('), 'Change time must reuse the canonical schedule revision');
$require(!preg_match('/\bDELETE\b/', $commands), 'Class commands must never delete a record');

// The controller routes the action and keeps its operator sentences.
$require(str_contains($controller, "'class_attendance'"), 'The controller must route the attendance change');
$require(str_contains($controller, 'AcademyClassCommandService::canChangeAttendance()'), 'The controller must gate the attendance action');
$require(str_contains($controller, "'canonical_occurrence_required'") && str_contains($controller, "'attendance_case_not_confirmable'"), 'Attendance refusals need operator sentences');
$require(str_contains($controller, 'check_admin_referer') && str_contains($controller, 'wp_safe_redirect'), 'The new class action must keep the nonce and safe redirect');
$require(!str_contains($controller, 'dzn-enrolment-workspace') && !str_contains($controller, "'open'"), 'The Academy tab must never hand off to another screen');
$require(str_contains($view, 'data-dzn-academy-open="class-attendance"') && str_contains($view, '<dialog id="dzn-academy-class-attendance"'), 'Change attendance must open an in-page dialog');
$require(str_contains($view, "!empty(\$actions['attendance']) && !empty(\$class['can_change_attendance'])"), 'The attendance button must require the action capability and the class state');
$require(str_contains($view, "!empty(\$actions['absent']) && !empty(\$class['can_absent'])"), 'The absence button must be capability- and state-gated');
$require(str_contains($view, "!empty(\$actions['cancel']) && !empty(\$class['can_cancel'])"), 'The cancel button must be capability- and state-gated');
$require(str_contains($js, "operation === 'class-attendance'"), 'The script must fill the attendance dialog from the row');
$require(!str_contains($js, 'window.open') && !str_contains($view, 'window.open'), 'Class actions must not open a new window');

// ---------------------------------------------------------------------------
// 5. Read-only boundary and gate registration.
// ---------------------------------------------------------------------------
$require(!preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i', $service), 'The Academy read service must not write');
$require(!str_contains($service, '->query('), 'The Academy read service must not issue raw write queries');
$require(str_contains($service, '$wpdb->prepare('), 'Identifiers and limits must be prepared');


// ---------------------------------------------------------------------------
// 6. Attendance confirmation: exact occurrence end, blank refusal and replay.
// ---------------------------------------------------------------------------
$require(str_contains($attendanceAuthority, 'v.id=%d AND v.lesson_id=%d') && str_contains($attendanceAuthority, 'canonical_occurrence_required'), 'Attendance confirmation must resolve the exact canonical occurrence identity before intake');
$require(!str_contains($attendanceAuthority, 'occurrence_not_ended') && str_contains($intake, 'occurrence_not_ended'), 'The occurrence start/end state gate must live in the locked intake guard, not in an unlocked pre-check');
$require(str_contains($intake, 'applicable_slot') && str_contains($intake, 'superseded_at') && str_contains($intake, 'canonical_lesson_cancelled'), 'The locked staff guard must revalidate applicability, supersession and cancellation');
$require(strpos($intake, 'if($occurrenceGuard!==null)$occurrenceGuard($lesson,$version);') < strpos($intake, '$case=$this->repository->caseFor($lessonId,$scheduleVersionId,true)'), 'The staff state guard must run under the locks before any attendance case is created');
$require(str_contains($attendanceAuthority, '$observedAt = $observedInput !== \'\' ? $observedInput : $endsAt;'), 'The observation default must be the stable occurrence end, so a later-second retry sends the same payload');
$require(str_contains($intake, "'occurrence_not_ended'"), 'The in-progress refusal must be an explicit domain code');
$require(str_contains($commands, "'attendance_evidence_reference_required'"), 'The Academy command must refuse a blank staff evidence reference');
$require(!str_contains($commands, "'academy-attendance:' . \$lessonId"), 'The Academy command must never synthesise a blank evidence reference');
$require(str_contains($commands, "hash('sha256', \$reference)"), 'The replay key must bind the staff evidence reference deterministically');

// ---------------------------------------------------------------------------
// 7. Class evidence: canonical-first next class and exact evidence binding.
// ---------------------------------------------------------------------------
$require(str_contains($service, 'NOT EXISTS (SELECT 1 FROM {$p}canonical_lesson_schedule_versions cv'), 'The next class must select the canonical schedule before the legacy fallback');
$require(str_contains($service, 'if ((string) $row->starts_at_utc < $now) continue;'), 'The future filter must run after the canonical-first choice, never inside the union');
$require(str_contains($service, "'evidence_schedule_version_id'") && str_contains($service, "'schedule_historical'"), 'Every class must carry the exact evidence version and its historical flag');
$require(str_contains($detail, "'exact' => null, 'historical' => null"), 'Attendance cases must be split into exact and historical versions');
$require(str_contains($detail, 'if ($versionId === (int) ($byLesson'), 'Recording and Meet evidence must bind to the exact class schedule version');
$require(str_contains($detail, "'historical' => \$historical") || str_contains($detail, "'historical' => !empty"), 'Historical evidence must be labelled explicitly');
$require(str_contains($detail, "'calendar' => "), 'Calendar evidence must be bound to the same schedule version');
$require(str_contains($detail, "source_kind='lesson_reschedule'"), 'Portal-only reschedule notices must be discovered');
$require(str_contains($detail, 'public static function claimLabel('), 'Absence claims and attendance confirmations must share one label rule');
$require(str_contains($detail, "'Absence request'") && str_contains($detail, "'Attendance confirmation'"), 'Absence and confirmation labels must be distinct');
$require(str_contains($view, "'Absence request'") && str_contains($view, "'Attendance evidence'") && str_contains($view, 'No attendance confirmation recorded.'), 'The view must separate absence requests from attendance confirmations');
$require(str_contains($view, "'Calendar'"), 'The class evidence must render the calendar projection');
$require(str_contains($view, 'dzn-academy-integrity--inline') && str_contains($view, 'No scheduled classes in the current Term.'), 'The all-unscheduled warning must be visible without opening a hidden panel');
$require(str_contains($css, '.dzn-academy-integrity--inline'), 'The visible integrity warning needs its own style');


// ---------------------------------------------------------------------------
// 8. Locked staff confirmation, end-gated actions and exact playback binding.
// ---------------------------------------------------------------------------
$require(str_contains($intake, 'bool $staffConfirmation=false'), 'Staff confirmation must be an explicit intake mode, leaving generic historical intake unchanged');
$require(str_contains($intake, 'assertStaffConfirmationOccurrence'), 'Staff confirmation must revalidate the exact occurrence under the intake locks');
$require(str_contains($intake, 'if($occurrenceGuard!==null)$occurrenceGuard($lesson,$version);'), 'The staff occurrence guard must run under the occurrence locks');
$require(strpos($intake, 'if($occurrenceGuard!==null)$occurrenceGuard') < strpos($intake, '$case=$this->repository->caseFor($lessonId,$scheduleVersionId,true)'), 'The guard must run before a case is created');
$require(str_contains($attendanceAuthority, "':claim', true"), 'The staff confirmation authority must request the locked staff guard');
$require(str_contains($intake, "throw new \InvalidArgumentException('stale_schedule_version')") && str_contains($intake, "throw new \InvalidArgumentException('occurrence_not_started')") && str_contains($intake, "throw new \InvalidArgumentException('occurrence_not_ended')"), 'The locked guard must refuse a released, future or in-progress occurrence');
$require(str_contains($intake, 'if($this->repository->command($digest)!==null)return;') && strpos($intake, 'if($this->repository->command($digest)!==null)return;') < strpos($intake, 'assertStaffConfirmationOccurrence'), 'A committed replay must be resolved under the occurrence locks before the staff state guard');
$require(!str_contains($intake, 'replayExists'), 'The replay exemption must live under the transaction, not in an unlocked pre-check');

$require(str_contains($runtime, 'proc_open') && str_contains($runtime, 'academy-enrolment-cancel-hold.php'), 'The runtime must include the two-connection cancellation-first regression');
$require(str_contains($runtime, 'raceElapsed') && str_contains($runtime, 'emptyAttendance'), 'The lost-race confirmation must prove the lock wait and leave no attendance rows');
$require(str_contains($cancelHold, 'releaseWithinTransaction') && str_contains($cancelHold, 'cancelWithinTransaction') && str_contains($cancelHold, 'file_put_contents($lockedFile'), 'The child must hold the real cancellation locks before the competing confirmation');
$require(str_contains($cancelHold, 'DZN_ACADEMY_CANCEL_HOLD') && str_contains($cancelHold, 'wp_get_environment_type()'), 'The child helper must be disposable-runtime only');

$require(str_contains($service, "'can_change_attendance' =>") && str_contains($service, '$occurrenceEnded'), 'Attendance confirmation must be gated on the occurrence end');
$require(str_contains($service, "'can_absent' =>") && str_contains($service, '$occurrenceEnded'), 'Mark as Absence must be gated on the occurrence end');
$require(str_contains($service, 'self::classActions($authorised, $started, $scheduleVersionId)'), 'Reschedule timing must stay start-based and separate');
$require(str_contains($service, "'in_progress' => 'In progress'") && str_contains($service, '$endsAtUtc <= $now'), 'The Awaiting outcome state must be end-based and an in-progress state must exist');
$require(str_contains($progress, "'in_progress' => 'In progress'") && str_contains($progress, '$starts <= $now && ($ends ==='), 'The term-progress indicator must not call an in-progress class awaiting');
$require(str_contains($css, '.dzn-academy-session--in_progress') && str_contains($css, '.dzn-academy-badge--in_progress'), 'The in-progress state needs its own styles');
$require(str_contains($view, "'in_progress' => '▶'") && str_contains($view, 'dzn-academy-session--' . "' . esc_attr(\$status)"), 'The in-progress session indicator needs a visible, distinct mark');

$require(str_contains($recordingService, 'public function descriptorForRecording(') && str_contains($recordingService, 'descriptorForRow('), 'Playback status must be resolvable for one exact recording');
$require(str_contains($detail, 'descriptorForRecording($recordingUid)') && str_contains($detail, "'uid' => \$recordingUid"), 'The class detail must bind playback to the displayed recording UID');
$require(str_contains($runtime, 'currentRecordingUid') && str_contains($runtime, 'descriptorForLesson($l5LessonUid)'), 'The two-recording regression must prove the badge follows the displayed recording, not the lesson latest');

echo "Academy enrolment contract passed\n";
