<?php
/** Source contract for the confirmed introductory booking cancellation authority. */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$service = $read('src/Core/Application/IntroLessonLifecycleService.php');
$repository = $read('src/Core/Infrastructure/Repository/ConfirmedIntroBookingCancellationRepository.php');
$worker = $read('src/Integrations/BookingCancellationRetractionWorker.php');
$response = $read('src/Core/Application/BookingTeacherResponseService.php');
$transport = $read('src/Integrations/GoogleCalendarProjectionTransport.php');
$controller = $read('src/Admin/Controller/EnrolmentWorkspaceController.php');
$view = $read('src/Admin/View/EnrolmentWorkspaceView.php');
$coordinationController = $read('src/Admin/Controller/CoordinationCaseController.php');
$coordinationView = $read('src/Admin/View/CoordinationWorkspaceView.php');
$readModel = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$notification = $read('src/Integrations/BookingStudentNotificationWorker.php');
$catalogue = $read('src/Integrations/Notifications/NotificationCatalogue.php');
$plugin = $read('delnavazan-platform.php');
$expect = static function(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

foreach (array('booking_request_cancellations', 'booking_request_cancellation_commands', 'booking_request_provider_retraction_jobs', '065_confirmed_intro_cancellation') as $needle) {
    $expect(str_contains($migration, $needle), 'Missing cancellation migration: ' . $needle);
}
$expect(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '63'") && str_contains($plugin, 'BookingCancellationRetractionWorker::register()'), 'Schema/worker registration missing');
$expect(str_contains($service, 'public function cancel(') && str_contains($service, 'PortalPrincipalResolver') && str_contains($service, "\$role === 'admin'") && str_contains($service, "in_array(\$role, array('teacher', 'student')"), 'Cancellation authority is missing admin/Student/Teacher ownership checks');
$expect(str_contains($service, 'ensureAndLockStudentRoot') && str_contains($service, 'insertCancellation') && str_contains($service, 'insertRetractionJob') && str_contains($service, 'insertCommand') && str_contains($service, 'closeCoordinationCase') && str_contains($service, 'audit('), 'Cancellation transaction is missing Student lock, immutable evidence, outbox, command or audit');
$expect(str_contains($service, "'duplicate_request'") && str_contains($service, "'student_requested'") && str_contains($service, "'teacher_requested'"), 'Cancellation reason vocabulary is incomplete');
// A WhatsApp absence reply reached the Academy from the Student's own number, so it may cancel the
// introduction without a portal session — but only against the exact Student that owns the booking,
// and only through the same reviewed closure.
$reply = $read('src/Integrations/Notifications/WhatsAppAbsenceReplyService.php');
$expect(str_contains($service, 'public function cancelFromVerifiedReply(') && str_contains($service, 'intro_reply_sender_required'), 'A verified reply needs its own entry point and a sender requirement');
$expect(str_contains($reply, 'function isIntroCancellationReply(') && str_contains($reply, "str_contains(\$normalised,'لغو کلاس')"), 'The reminder quick reply must be recognised as the introduction cancellation phrase');
$expect(str_contains($reply, 'if(!$cancellation&&!self::isAbsenceReply($text))') && str_contains($reply, "array('state'=>'unresolved')"), 'A cancellation phrase must go straight to the introduction branch, never the lesson absence path');
$expect(str_contains($service, "if (\$role === 'student' && \$verifiedStudentId !== null)") && str_contains($service, "\$verifiedStudentId !== (int) \$request->student_id") && str_contains($service, "'student_reply'"), 'A verified reply must bind to the booking Student and record the reply attribution');
$expect(str_contains($service, 'authorise($actorRole, $request, $confirmation, $verifiedStudentId)') && str_contains($service, '?int $verifiedStudentId = null'), 'The closure must carry the verified sender into its ownership check');
$expect(str_contains($reply, "c.state='confirmed'") && str_contains($reply, 'intro_reminder') && str_contains($reply, 'whatsapp_absence_intro_cancelled') && str_contains($reply, 'whatsapp_absence_intro_started') && str_contains($reply, 'whatsapp_absence_intro_ambiguous'), 'A reply without an enrolled lesson must resolve exactly one reminded introduction, or refuse');
$expect(str_contains($repository, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED') && str_contains($repository, 'FOR UPDATE') && str_contains($repository, 'command_key_digest') && str_contains($repository, 'ON DUPLICATE KEY UPDATE id=id'), 'Cancellation persistence is not version-safe/idempotent');
$expect(str_contains($worker, 'MAX_ATTEMPTS') && str_contains($worker, 'lease_token_digest') && str_contains($worker, "'retry'") && str_contains($worker, "'failed'") && str_contains($worker, 'retireSecret') && str_contains($worker, '->cancel('), 'Retraction worker is missing bounded retry, lease, cancellation or secret retirement');
$expect(str_contains($transport, 'function cancel(') && str_contains($transport, "'DELETE'") && str_contains($transport, '404') && str_contains($transport, '410'), 'Google cancellation transport is missing idempotent DELETE handling');
$expect(str_contains($response, "state!=='pending_request'") && str_contains($response, "resolution_state!=='unresolved'"), 'Cancelled invitations must remain unacceptable because acceptance requires a pending delivery and unresolved request.');
$expect(str_contains($controller, "'intro_cancel'") && str_contains($view, 'introLifecycleForms') && str_contains($view, "'failed'") && str_contains($coordinationController, "'intro_cancel'") && str_contains($coordinationView, 'cancelConfirmedIntroForm'), 'Cancellation control is missing from the Booking Coordination dashboards or failed provisioning cases');
$expect(str_contains($readModel, "'cancelled' => 'Cancelled'") && str_contains($readModel, "'Intro cancelled'"), 'Cancelled state is missing from the workspace read model');
$expect(str_contains($notification, "notification_kind==='cancelled_teacher'") && !str_contains($notification, "notification_kind==='cancelled'") && !str_contains($catalogue, 'booking.cancelled.student') && str_contains($catalogue, 'booking.cancelled.teacher'), 'Only the retained Teacher cancellation notification may be wired');
$expect(!str_contains($repository . $worker . $service, 'provider_object_reference=') && !str_contains($service . $worker, 'join_uri_reference'), 'Cancellation must not persist raw provider references or join URLs');

// Student no-show closure: an honest terminal state, not a cancellation.
$noShow = $read('src/Core/Application/IntroStudentNoShowService.php');
$outcomes = $read('src/Core/Application/PostIntroPreparationService.php');
$caseService = $read('src/Core/Application/CoordinationCaseService.php');
$workspaceRead = $read('src/Core/Application/CoordinationWorkspaceReadService.php');
$postIntroController = $read('src/Admin/Controller/PostIntroAdminController.php');
$journey = $read('src/Core/Application/BookingJourneyReadService.php');
$expect(str_contains($service, "NO_SHOW_REASON = 'student_no_show'") && str_contains($service, 'public function closeAsStudentNoShow(') && str_contains($service, 'private function close(') && str_contains($service, "return \$this->close(\$requestId, \$actorRole, \$this->reason(\$reason), 'cancelled'"), 'Student no-show closure must reuse the cancellation transaction behind one shared close() command');
$expect(str_contains($service, "'booking_request.intro_student_no_show'") && str_contains($service, 'reclassifyClosure') && str_contains($service, 'updateCancellationReason') && str_contains($service, 'reclassifyCoordinationCase') && str_contains($service, "'booking_request.intro_closure_reclassified'"), 'A no-show must record its own audit event and reclassify an existing closure in place');
$expect(str_contains($repository, 'function reclassifyClosure(') && str_contains($repository, 'function updateCancellationReason(') && str_contains($repository, 'function reclassifyCoordinationCase(') && str_contains($repository, "resolution_state=%s") && str_contains($repository, "state_reason_code=%s"), 'Closure reclassification must be guarded and version-safe in the repository');
$noticeStart = strrpos($service, 'if (!$noShow) {');
$noticeEnd = strpos($service, '$secret = $repository->projectionSecret(');
$noticeBlock = ($noticeStart !== false && $noticeEnd !== false && $noticeEnd > $noticeStart) ? substr($service, $noticeStart, $noticeEnd - $noticeStart) : '';
$expect($noticeBlock !== '' && substr_count($noticeBlock, '$this->queueNotification(') === 1 && !str_contains($noticeBlock, "'cancelled',") && str_contains($noticeBlock, "'cancelled_teacher',") && str_contains($service, "'not_queued_no_show'"), 'A cancellation must queue only the retained Teacher notice and a Student no-show must not queue a cancellation notice');
$expect(preg_match("/CASE_STATES\s*=\s*array\([^)]*'student_no_show'/s", $caseService) === 1 && preg_match("/CLOSED_CASE_STATES\s*=\s*array\([^)]*'student_no_show'/s", $caseService) === 1 && str_contains($workspaceRead, "'student_no_show' => 'Student no-show'"), 'Student no-show is missing from the coordination case vocabulary or workspace labels');
$expect(str_contains($noShow, "dzn_manage_booking_request_coordination") && str_contains($noShow, "dzn_manage_post_intro_automation") && str_contains($noShow, 'intro_no_show_note_required') && str_contains($noShow, 'intro_no_show_before_end') && str_contains($noShow, 'ELIGIBLE_FROM') && str_contains($noShow, 'recordAdministrativeOutcome') && str_contains($noShow, 'closeAsStudentNoShow') && str_contains($noShow, "'confirmed'") && str_contains($noShow, "'cancelled'"), 'Student no-show authority must require both capabilities, refuse a premature or out-of-window declaration and run the outcome before the closure');
$expect(str_contains($noShow, 'confirmationForRequest') && str_contains($noShow, 'privacy_erased_at') && str_contains($noShow, 'expectedConfirmationId'), 'Student no-show authority must read the canonical confirmation and refuse an erased or changed booking');
$expect(str_contains($coordinationController, "'intro_no_show'") && str_contains($coordinationView, 'studentNoShowForm') && str_contains($coordinationView, 'intro_no_show'), 'The close-as-no-show control is missing from the Booking Coordination dashboard');

// Correction of a wrongly recorded intro outcome.
$expect(str_contains($outcomes, "SOURCE_CORRECTION = 'admin_correction'") && str_contains($outcomes, 'public function correctOutcome(') && str_contains($outcomes, "'booking_request.intro_outcome_corrected'") && str_contains($outcomes, 'intro_correction_not_allowed') && str_contains($outcomes, 'intro_correction_outside_scope'), 'Intro outcome correction must be audited, limited to a delivered outcome and bounded by the preparation scope');
$expect(str_contains($outcomes, 'withdrawIntroLesson') && str_contains($outcomes, "COLUMN_NAME='lesson_id'") && str_contains($outcomes, "'introductory'") && str_contains($outcomes, "status='cancelled'") && str_contains($outcomes, 'archived_at'), 'Correction must withdraw only the introductory Lesson it created, after proving no other dzn table still references it');
$postIntroRepository = $read('src/Core/Infrastructure/Repository/PostIntroRepository.php');
$expect(str_contains($outcomes, 'START TRANSACTION') && str_contains($outcomes, 'ROLLBACK') && str_contains($outcomes, 'FOR UPDATE') && str_contains($postIntroRepository, 'intro_outcome_changed_concurrently'), 'Correction must be transactional and refuse a concurrent outcome change');
$expect(str_contains($postIntroController, 'correct_outcome') && str_contains($postIntroController, 'Recently recorded intro outcomes') && str_contains($postIntroController, 'recentRecordedOutcomes') && str_contains($postIntroController, "'outcome_corrected'"), 'The recorded-outcome correction control is missing from the post-intro admin surface');
$expect(str_contains($journey, "'cancellation'") && str_contains($journey, 'did not attend') && str_contains($journey, 'reason_code'), 'The booking journey must describe a Student no-show from the closure record rather than as a cancellation');

// Reversal of a no-show recorded by mistake: restore the states the closure replaced, never invent them.
$reversal = $read('src/Core/Application/IntroNoShowReversalService.php');
$refusalCopy = $read('src/Admin/OperatorRefusalCopy.php');
$expect(str_contains($reversal, 'public static function decision(array $state): string') && str_contains($reversal, 'public function reverse(int $requestId, string $idempotencyKey, string $note): array') && str_contains($reversal, 'public function assess(int $requestId): array'), 'The no-show reversal must expose one pure decision, one command and one read-only assessment');
$expect(str_contains($reversal, "dzn_manage_booking_request_coordination") && str_contains($reversal, "dzn_manage_post_intro_automation") && str_contains($reversal, 'intro_no_show_reversal_note_required'), 'The no-show reversal must require both outcomes of the closure authority and an operator note');
$expect(str_contains($reversal, "previous_confirmation_state !== 'confirmed'") && str_contains($reversal, "previous_request_resolution !== 'teacher_confirmed'") && str_contains($reversal, "previous_request_lifecycle !== 'closed'"), 'A reversal may restore only a closure that replaced a confirmed booking');
$expect(str_contains($reversal, "exception_code !== 'intro_student_no_show'") && str_contains($reversal, 'DOWNSTREAM') && str_contains($reversal, 'invitation_exists') && str_contains($reversal, 'intro_no_show_reversal_outside_scope'), 'A reversal must refuse a preparation that is no longer the no-show exception, or an issued invitation');
$expect(str_contains($reversal, 'transitionConfirmation(') && str_contains($reversal, 'transitionDelivery(') && str_contains($reversal, 'restoreRequest(') && str_contains($reversal, 'reopenCoordinationCase(') && str_contains($reversal, "'student_no_show', \$lifecycle, \$resolution"), 'A reversal must restore the confirmation, delivery and request from the closure evidence and reopen the coordination case');
$expect(strpos($reversal, 'transitionConfirmation(') < strpos($reversal, 'restoreRequest(') && strpos($reversal, 'restoreRequest(') < strpos($reversal, 'correctOutcome(') && strpos($reversal, 'correctOutcome(') < strpos($reversal, 'insertAuditEvent('), 'A reversal must write the restored records before the corrected outcome and the audit event');
$commitAt = strrpos($reversal, '->commit();');
$prepareAt = strrpos($reversal, 'prepare((int) $outcome->id)');
$expect($commitAt !== false && $prepareAt !== false && $commitAt < $prepareAt, 'Preparation must resume only after the reversal commits, so a scheduling failure cannot undo the corrected record');
$expect(str_contains($reversal, 'auditEventByKey(') && str_contains($reversal, 'EVENT_TYPE') && str_contains($reversal, "'booking_request.intro_no_show_reversed'") && str_contains($reversal, "'retraction_job_state'"), 'A reversal must be idempotent on one audit key and record the retraction job it left untouched');
$expect(!str_contains($reversal, 'BookingCalendarProjectionService') && !str_contains($reversal, 'DELETE FROM') && !str_contains($reversal, 'updateCancellationReason') && !str_contains($reversal, 'retireSecret'), 'A reversal must not re-project the provider, delete a row or rewrite the closure evidence');
$expect(str_contains($repository, "function restoreRequest(") && str_contains($repository, "lifecycle_status='closed' AND resolution_state=%s") && str_contains($repository, "function reopenCoordinationCase(") && str_contains($repository, "SET state='open',state_reason_code='confirmed_booking',closed_at=NULL") && str_contains($repository, "WHERE booking_request_id=%d AND state=%s"), 'The reversal must restore and reopen through guarded, version-safe repository statements');
$postIntroRepo = $read('src/Core/Infrastructure/Repository/PostIntroRepository.php');
$expect(str_contains($postIntroRepo, 'function auditEventByKey(') && str_contains($postIntroRepo, 'platform_audit_events'), 'The reversal needs its audit key lookup for an idempotent replay');
// Every scheduled introduction owns a lesson, so the introduction's own lesson is evidence of
// delivery, not a commercial relation. Only a lesson bound to an Enrolment or Term blocks the
// recorded-outcome reversal, and the lesson its own correction withdrew is restored with it.
$expect(str_contains($reversal, "!empty(\$state['commercial_lesson_exists'])") && str_contains($reversal, 'restoreWithdrawnLesson(') && str_contains($reversal, "'restored_lesson_id'"), 'A recorded-outcome reversal must block only a commercially bound lesson and restore the introduction its own correction withdrew');
$expect(str_contains($reversal, "!empty(\$state['lesson_exists']) || !empty(\$state['invitation_exists'])"), 'A closure reversal must still refuse any lesson or issued invitation');
$expect(str_contains($postIntroRepo, 'function commercialLessonForBooking(int $bookingRequestId): ?object') && str_contains($postIntroRepo, 'function withdrawnIntroLessonForBooking(int $bookingRequestId): ?object') && str_contains($postIntroRepo, 'function restoreWithdrawnIntroLesson(int $lessonId, int $actor, string $now): bool'), 'The reversal needs guarded repository reads and a guarded restore for the withdrawn introductory lesson');
$expect(str_contains($controller, "'intro_no_show_reversal'") && str_contains($controller, 'IntroNoShowReversalService') && str_contains($controller, 'continuation_window_expired') && str_contains($controller, "empty(\$post['acknowledge'])"), 'The admin command must exist, require acknowledgement and explain an expired continuation window honestly');
$expect(str_contains($view, 'noShowReversalForm') && str_contains($view, "'intro_no_show_reversal'") && str_contains($view, '->assess(') && str_contains($view, 'Reverse the recorded no-show'), 'The reversal control must render only from the read-only assessment of a reversible no-show');
// The same mistake has a second shape: the workspace records an outcome without closing the
// booking, so nothing was replaced and nothing may be restored. That shape must prove itself
// separately and must never borrow the closure evidence.
$expect(str_contains($reversal, 'public static function recordedDecision(array $state): string'), 'A no-show recorded without closing the booking needs its own pure decision');
$expect(str_contains($reversal, "if ((string) \$confirmation->state !== 'confirmed')") && str_contains($reversal, "!empty(\$state['cancellation'])") && str_contains($reversal, "resolution_state !== 'teacher_confirmed'"), 'A recorded-outcome reversal must require a still confirmed confirmation, no closure row and the confirmed-booking resolution');
$expect(str_contains($reversal, "\$closed = (string) \$confirmation->state === 'cancelled'") && str_contains($reversal, 'if ($closed)') && str_contains($reversal, '$this->restoreClosure('), 'Only a closure may restore records; a recorded outcome must skip every transition');
$expect(str_contains($reversal, "'reversal_basis'") && str_contains($reversal, "'closure_evidence'") && str_contains($reversal, "'recorded_outcome'") && str_contains($reversal, "(int) (\$cancellation->id ?? 0)"), 'The reversal audit must record which evidence shape it used and tolerate a reversal with no closure row');
$expect(str_contains($view, 'The confirmed booking is still in place, so only the recorded outcome is wrong'), 'The operator surface must explain the recorded-outcome shape without claiming a closure was reopened');
foreach (array('request_missing', 'request_unavailable', 'not_applicable', 'booking_missing', 'evidence_missing', 'not_a_no_show', 'not_a_confirmed_closure', 'previous_state_invalid', 'outcome_missing', 'outcome_mismatch', 'preparation_missing', 'outside_scope', 'note_required') as $suffix) {
    $expect(str_contains($refusalCopy, "'intro_no_show_reversal_" . $suffix . "'"), 'Missing operator sentence for intro_no_show_reversal_' . $suffix);
}
// Prove the lesson rule itself, not only the source text around it. The decision is pure, so it
// runs here without WordPress and without a database.
require_once $root . '/src/Core/Application/IntroNoShowReversalService.php';
$recordedDecision = static function (bool $commercialLesson, bool $invitation): string {
    return \Delnavazan\Platform\Core\Application\IntroNoShowReversalService::recordedDecision(array(
        'request' => (object) array('lifecycle_status' => 'closed', 'resolution_state' => 'teacher_confirmed', 'privacy_erased_at' => null),
        'confirmation' => (object) array('id' => 1, 'state' => 'confirmed'),
        'cancellation' => null,
        'outcome' => (object) array('confirmation_id' => 1, 'outcome' => 'student_no_show'),
        'preparation' => (object) array('state' => 'exception', 'exception_code' => 'intro_student_no_show'),
        'case' => null,
        'commercial_lesson_exists' => $commercialLesson,
        'invitation_exists' => $invitation,
    ));
};
$expect($recordedDecision(false, false) === '', 'The introduction\'s own lesson must not block the recorded-outcome reversal');
$expect($recordedDecision(true, false) === 'intro_no_show_reversal_outside_scope', 'A lesson bound to an Enrolment or Term must block the recorded-outcome reversal');
$expect($recordedDecision(false, true) === 'intro_no_show_reversal_outside_scope', 'An issued invitation must block the recorded-outcome reversal');
echo "Confirmed introductory booking cancellation contract passed\n";
