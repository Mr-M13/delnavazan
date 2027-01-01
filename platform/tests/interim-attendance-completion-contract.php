<?php
/**
 * Source contract for the interim attendance and completion policy.
 *
 * This is a bounded source-level guard. Behavioural proof lives in the disposable WordPress/MariaDB
 * runtime suite; this contract proves the policy cannot quietly regress into provider coupling, a
 * competing attendance table, an unverified payable completion or a non-idempotent report path.
 */
$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $file = $root . '/' . $relative;
    if (!is_file($file)) throw new RuntimeException('Missing required file: ' . $relative);
    return (string) file_get_contents($file);
};
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

$authority = $read('src/Core/Application/CanonicalLessonAuthorityService.php');
$policy = $read('src/Core/Application/CanonicalLessonCompletionPolicy.php');
$worker = $read('src/Integrations/LessonCompletionAutomationWorker.php');
$delivery = $read('src/Core/Application/CanonicalLessonDeliveryService.php');
$validator = $read('src/Core/Application/CanonicalLessonDeliveryValidator.php');
$intake = $read('src/Core/Application/CanonicalAttendanceIntakeService.php');
$student = $read('src/Portals/StudentAbsenceController.php');
$teacher = $read('src/Portals/TeacherDeliveryClaimController.php');
$screen = $read('src/Admin/Controller/ScreenController.php');
$financeRule = $read('src/Core/Application/Finance/FinanceRule.php');
$financeFacts = $read('src/Core/Application/Finance/FinanceFacts.php');
$payability = $read('src/Core/Application/Finance/LessonPayabilityService.php');
$payabilityController = $read('src/Admin/Controller/FinancePayabilityController.php');
$statementService = $read('src/Core/Application/Finance/TeacherStatementService.php');
$bootstrap = $read('delnavazan-platform.php');

// The presumed completion is a distinct lifecycle reason, not a Phase-O delivered outcome.
$assert(str_contains($authority, "canonical_lesson_presumed_completed"), 'The presumed completion reason must be explicit');
$assert(str_contains($authority, 'function presume('), 'Canonical Lesson authority must own presumption');
$assert(str_contains($authority, 'CanonicalLessonCompletionPolicy'), 'Presumption must run the canonical completion guard');
$assert(str_contains($policy, "REASON_PRESUMED='canonical_lesson_presumed_completed'"), 'The policy must lock the presumed reason');
$assert(str_contains($policy, "UNRESOLVED_CASE_STATES=array('settlement_pending')"), 'Only an in-flight settlement may block presumption');
// Owner policy (2026-12-02): an unresolved-but-non-contradictory attendance case is an absence of
// proof, not a contradiction of delivery, so it must not stop the ended occurrence from being
// presumed completed. The Teacher fallback and administrator review remain the correction paths.
$assert(!str_contains($policy, "array('open','ready_for_review','settlement_pending')"), 'Missing automatic evidence must not block the default completion');
$assert(str_contains($policy, "array('settled','closed_no_change','adjudicated')"), 'A conflicting report must still block presumption until it is resolved');
$assert(str_contains($policy, 'delivery_outcome_exists'), 'An existing outcome must block presumption');
$assert(str_contains($policy, 'attendance_conflict_unresolved'), 'A conflicting report must block presumption');
$assert(str_contains($policy, 'occurrence_not_ended') && str_contains($policy, 'occurrence_not_started'), 'A future or running occurrence must never be presumed complete');

// The worker is scheduled, bounded, canonical, UTC-only and idempotent.
$assert(str_contains($bootstrap, 'LessonCompletionAutomationWorker::register()'), 'The completion worker must be registered');
$assert(str_contains($worker, "HOOK='dzn_lesson_completion_automation_dispatch'"), 'The completion worker must use its own cron hook');
$assert(str_contains($worker, 'endedAuthorisedLessonIds'), 'The worker must evaluate ended authorised Lessons only');
$assert(str_contains($worker, "'evidence_at'=>(string)\$version->ends_at_utc"), 'The evidence instant must be the canonical UTC occurrence end');
$assert(str_contains($worker, "'lesson-completion-presumption:'.\$lesson->uid.':'.\$version->id"), 'The command key must be deterministic per Lesson and schedule version');
$assert(!str_contains($worker, 'google') && !str_contains($worker, 'meet'), 'Completion automation must not depend on Google Meet');
$assert(str_contains($worker, 'PostIntroSystemActor::run'), 'Automation must use the existing provisioned system-identity seam');
$assert(str_contains($worker, 'CanonicalLessonAuthorityService') && !str_contains($worker, '$wpdb->update'), 'The worker must delegate to canonical authority, never write lifecycle or attendance itself');
$assert(str_contains($worker, "'lesson_not_delivered'") && str_contains($worker, "'lesson_delivery_review_required'"), 'Blocking delivery outcomes must be classified as skips, not recurring worker errors');
$repository = $read('src/Core/Infrastructure/Repository/CanonicalLessonAuthorityRepository.php');
$assert(str_contains($repository, 'canonical_lesson_delivery_outcomes d WHERE d.lesson_id=l.id'), 'Candidate selection must exclude Lessons that already have an outcome');
$assert(str_contains($repository, 'v.applicable_slot=1 AND v.superseded_at IS NULL'), 'Candidate selection must exclude released or superseded schedule versions');
$assert(str_contains($policy, 'occurrence_not_scheduled'), 'The guard must refuse a released occurrence');
$assert(str_contains($repository, "c.state='settlement_pending'"), 'Candidate selection must skip an occurrence whose settlement is in flight, so a bounded batch cannot presume it mid-write');

// Late reports become append-only corrections, never deleted history.
$assert(str_contains($delivery, 'function dispute('), 'A completed occurrence must support an explicit dispute correction');
$assert(str_contains($delivery, "'dispute_completion'"), 'The dispute operation must be a distinct append-only command');
$assert(str_contains($delivery, "'disputed'"), 'A dispute must record its own command result state');
$assert(str_contains($delivery, 'function reconcile('), 'Non-delivery correction must reuse O-D8 reconciliation');
$assert(str_contains($validator, "in_array(\$effective,array('teacher_non_delivery','review_required'),true)"), 'A disputed completion must validate against its immutable completion event');
$assert(str_contains($delivery, 'reconcile_completion_non_delivery') && str_contains($delivery, 'dispute_completion') && str_contains($intake, 'resolveAdjudicatedOutcomeForIntent'), 'Administrative adjudication of a completed occurrence must correct append-only');

// Reports are principal-scoped Phase-P evidence and repeated submissions converge.
$assert(str_contains($student, "ACTION_ISSUE='dzn_student_report_lesson_issue'"), 'Students must be able to report a missed/disputed class');
$assert(str_contains($student, "'student_reports_missed_class'") && str_contains($student, "'student_disputes_class'"), 'Student issue reports must use controlled reason codes');
$assert(str_contains($student, "'student-claim:'.get_current_user_id()"), 'Student report key must be deterministic');
$assert(str_contains($teacher, "ACTION_DELIVERED='dzn_teacher_report_delivery'"), 'Teachers must be able to report a delivered class');
$assert(str_contains($teacher, "'dzn_teacher_report_delivery'"), 'The delivered report must verify the Theme-issued nonce action');
$assert(str_contains($teacher, 'TeacherDeliveryConfirmationService'), 'Delivered confirmation must use the canonical teacher-confirmation seam');
$assert(str_contains($teacher, "'teacher-confirmation:'"), 'Teacher confirmation key must be deterministic');
$assert(str_contains($read('src/Core/Application/TeacherDeliveryConfirmationService.php'), "'teacher-confirm-delivery:'"), 'Teacher delivery key must be deterministic and replay-stable');
$financeOrchestration = $read('src/Core/Application/Finance/LessonFinanceOrchestrationService.php');
$assert(str_contains($financeOrchestration, 'LessonFinanceCaptureContext::forCompletedLesson') && str_contains($financeOrchestration, 'captureForCompletion'), 'Presumed completion must capture Finance through the canonical completion proof, not a Finance capability');
$assert(str_contains($read('src/Core/Application/Finance/LessonFinanceCaptureRecoveryService.php'), "DEBT_REASON='snapshot_missing_for_lesson'") && str_contains($financeOrchestration, 'recordPending'), 'A Finance capture blocker must leave a durable, retryable operator debt');
$attendanceRepository = $read('src/Core/Infrastructure/Repository/CanonicalAttendanceRepository.php');
$reviewController = $read('src/Admin/Controller/AttendanceReviewController.php');
$reviewRead = $read('src/Core/Application/CanonicalAttendanceReviewQueueReadService.php');
$assert(str_contains($attendanceRepository, 'public function currentAnomaliesForCase(') && str_contains($reviewRead, 'currentAnomaliesForCase'), 'The review queue must show only the anomalies raised by the latest assessment');
$assert(!str_contains($reviewController, 'anomaliesForCase(') && !str_contains($reviewRead, 'anomaliesForCase('), 'The review screen must not present append-only anomaly history as current');
$assert(str_contains($reviewController, 'wp_generate_uuid4()') && str_contains($reviewController, 'type="hidden" name="operator_key"') && !str_contains($reviewController, 'minlength="24"'), 'The review form must generate its idempotency key instead of asking the operator to type one');
$assert(str_contains($reviewController, 'attendance_reason') && str_contains($reviewController, "'stale_case_version'") && str_contains($reviewController, 'error_log('), 'A refused review command must log the cause and show a controlled operator reason');
$assert(str_contains($reviewController, 'Reassess evidence first') && str_contains($reviewController, 'Settle delivered') && str_contains($reviewController, 'without changing the Lesson outcome'), 'The review screen must explain reassessment and each outcome in plain language');
$assert(str_contains($intake, 'authoriseOwnership') && str_contains($intake, 'hasTeacherPrincipal') && str_contains($intake, 'hasStudentPrincipal'), 'Report authority must stay bound to the owning principal');
$assert(str_contains($screen, 'record_canonical_delivery') && str_contains($screen, 'reconcile_canonical_delivery') && str_contains($screen, 'dispute_canonical_delivery'), 'Administrators must have completed/not-delivered/disputed correction actions');
$assert(str_contains($screen, 'dzn_manage_canonical_lesson_delivery'), 'Administrative corrections must stay capability-protected');
$bridge = $read('../theme/inc/platform-bridge.php');
$teacherPortal = $read('../theme/inc/teacher-portal.php');
$assert(str_contains($bridge, "'ended'") && str_contains($teacherPortal, "'ended'"), 'The Teacher Portal must expose recently ended classes for the report window');

// Presumed completion is never automatically payable or statement-releasable.
$assert(str_contains($financeFacts, "'completion_presumed'"), 'Finance facts must carry the completion basis');
$assert(str_contains($financeRule, "'presumed_completion_review'") && str_contains($financeRule, "'delivery_review_required'"), 'The Finance basis vocabulary must admit presumed completion review');
$assert(str_contains($read('src/Core/Application/CanonicalLessonDeliveryReadService.php'), "(string)\$effective->outcome_code==='delivered'"), 'Only an explicit delivered outcome may be reported as verified attendance');
$assert(str_contains($payability, "case 'presumed_completion':"), 'Payability must explicitly evaluate presumed completion');
$assert(str_contains($financeRule, "array('row'=>6,'fact'=>'presumed_completion','disposition'=>'pending','basis_code'=>'presumed_completion_review'"), 'Presumed completion must remain pending, not payable');

// Payability is re-derived whenever a canonical delivery outcome changes, and the audited operator
// control resolves a pending review without editing the append-only chain or the statement guards.
$propagation = $read('src/Core/Application/Finance/DeliveryFinancePropagationService.php');
$assert(str_contains($delivery, 'DeliveryFinancePropagationService') && str_contains($delivery, '->propagate(') && str_contains($delivery, 'dzn_canonical_delivery_payability_rederive_failed'), 'A delivery outcome change must re-derive payability after its own commit, without reversing delivery');
$assert(str_contains($propagation, 'rederiveAfterDeliveryChange') && str_contains($propagation, 'delivery_correction_propagation_failed') && str_contains($propagation, 'FinanceSupport::exception') && str_contains($propagation, 'public function retry(') && str_contains($propagation, 'assertRecovered'), 'Propagation failures must record durable Finance evidence and expose an authorised retry');
$assert(str_contains($payability, 'public function rederiveAfterDeliveryChange(') && str_contains($payability, "'lesson-payability-rederive:'") && str_contains($payability, 'fromCommittedDeliveryAuthority') && str_contains($payability, 'byLessonChecked'), 'The re-derivation must be append-only, keyed to the exact delivery outcome and fail closed on checked snapshot reads');
$assert(str_contains($read('src/Core/Application/Finance/FinanceReconciliationService.php'), 'assertRecovered'), 'Resolving a propagation exception must prove payability convergence');
$assert(str_contains($payability, 'public function evaluateByOperator(') && str_contains($payability, 'public function override('), 'The operator control must reuse the existing evaluate/override commands');
$assert(str_contains($payability, 'FinanceSupport::operatorReason($input)') && str_contains($payability, 'FinanceSupport::evidence($input)'), 'An operator re-derivation must validate its reason and evidence through FinanceSupport');
$assert(str_contains($payability, 'statementsForLesson($lessonId)') && str_contains($payability, 'statement_supersession_required') && str_contains($payability, 'statement_reversal_required') && str_contains($payability, 'assertStatementGuard'), 'A payability append must keep the issued/paid/reversed statement guard');
$assert(!str_contains($payability, '->update(') && !str_contains($payability, 'DELETE FROM'), 'Payability must never edit or delete a recorded evaluation');
$assert(str_contains($payability, 'in_array($field,$integerFields,true)') && str_contains($payability, 'FinancePayabilityIntegrity::digest($values)'), 'A replay must rebuild the derivation digest in the recorded types before proving it');
$assert(str_contains($payabilityController, "const MANAGE_CAPABILITY='dzn_manage_lesson_payability'") && str_contains($payabilityController, 'check_admin_referer(') && str_contains($payabilityController, 'admin_post_dzn_finance_payability'), 'The payability action must be capability- and nonce-gated');
$assert(str_contains($payabilityController, 'evaluateByOperator') && str_contains($payabilityController, '->override('), 'The operator screen must call the audited evaluate and override commands');
$assert(str_contains($payabilityController, 'name="reason_code"') && str_contains($payabilityController, 'name="evidence_reference"') && str_contains($payabilityController, 'name="evidence_at"'), 'The operator action must require a controlled reason and a recorded evidence triple');
$assert(str_contains($payabilityController, 'Snapshotted classes with no payability evaluation'), 'The operator screen must also resolve a snapshotted Lesson that has no evaluation yet');
$assert(str_contains($statementService, 'pending_line_count>0') && str_contains($statementService, 'statement_state_transition_conflict'), 'The statement authority must keep refusing a pending line and any non-draft issue');

// Provider independence and no competing attendance storage.
$assert(!str_contains($policy, 'google') && !str_contains($policy, 'meet'), 'The completion policy must be provider-independent');
foreach (array('delivery', 'policy', 'worker') as $name) {
    $source = ${$name};
    $assert(!str_contains($source, 'canonical_lesson_attendance_'), 'No competing attendance table may be introduced');
}
$assert(str_contains($policy, 'CanonicalAttendanceRepository') && str_contains($policy, 'CanonicalLessonDeliveryRepository'), 'The guard must read existing canonical intake and delivery authority');

// Owner decision (4), 2026-11-25: remind the Teacher after 24 hours and refer the case to the
// administrator after 48 hours. The worker nudges only; it never records a delivery outcome.
$escalation = $read('src/Core/Application/AttendanceEscalationWorker.php');
$assert(str_contains($escalation, 'TEACHER_AFTER_HOURS = 24') && str_contains($escalation, 'ADMIN_AFTER_HOURS = 48'), 'Escalation must remind the Teacher at 24 hours and refer to the administrator at 48');
$assert(str_contains($escalation, "'dzn_attendance_escalation'") && str_contains($escalation, "'hourly'"), 'The escalation must run on an hourly cron');
$assert(str_contains($escalation, "c.state IN ('open','ready_for_review')"), 'Only an unresolved attendance case may be escalated');
$assert(str_contains($escalation, 'attendance.escalation.') && str_contains($escalation, 'alreadySent('), 'Each escalation stage must be written once per case');
$assert(!str_contains($escalation, 'CanonicalLessonDeliveryService') && !str_contains($escalation, 'record_outcome'), 'Escalation must never record delivery');
$plugin = $read('delnavazan-platform.php');
$assert(str_contains($plugin, 'AttendanceEscalationWorker::register()'), 'The escalation worker must be registered');

echo "Interim attendance and completion source contract: PASS\n";
