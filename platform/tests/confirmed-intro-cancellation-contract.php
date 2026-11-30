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
$expect(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '61'") && str_contains($plugin, 'BookingCancellationRetractionWorker::register()'), 'Schema/worker registration missing');
$expect(str_contains($service, 'public function cancel(') && str_contains($service, 'PortalPrincipalResolver') && str_contains($service, "\$role === 'admin'") && str_contains($service, "in_array(\$role, array('teacher', 'student')"), 'Cancellation authority is missing admin/Student/Teacher ownership checks');
$expect(str_contains($service, 'ensureAndLockStudentRoot') && str_contains($service, 'insertCancellation') && str_contains($service, 'insertRetractionJob') && str_contains($service, 'insertCommand') && str_contains($service, 'closeCoordinationCase') && str_contains($service, 'audit('), 'Cancellation transaction is missing Student lock, immutable evidence, outbox, command or audit');
$expect(str_contains($service, "'duplicate_request'") && str_contains($service, "'student_requested'") && str_contains($service, "'teacher_requested'"), 'Cancellation reason vocabulary is incomplete');
$expect(str_contains($repository, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED') && str_contains($repository, 'FOR UPDATE') && str_contains($repository, 'command_key_digest') && str_contains($repository, 'ON DUPLICATE KEY UPDATE id=id'), 'Cancellation persistence is not version-safe/idempotent');
$expect(str_contains($worker, 'MAX_ATTEMPTS') && str_contains($worker, 'lease_token_digest') && str_contains($worker, "'retry'") && str_contains($worker, "'failed'") && str_contains($worker, 'retireSecret') && str_contains($worker, '->cancel('), 'Retraction worker is missing bounded retry, lease, cancellation or secret retirement');
$expect(str_contains($transport, 'function cancel(') && str_contains($transport, "'DELETE'") && str_contains($transport, '404') && str_contains($transport, '410'), 'Google cancellation transport is missing idempotent DELETE handling');
$expect(str_contains($response, "state!=='pending_request'") && str_contains($response, "resolution_state!=='unresolved'"), 'Cancelled invitations must remain unacceptable because acceptance requires a pending delivery and unresolved request.');
$expect(str_contains($controller, "'intro_cancel'") && str_contains($view, 'introLifecycleForms') && str_contains($view, "'failed'") && str_contains($coordinationController, "'intro_cancel'") && str_contains($coordinationView, 'cancelConfirmedIntroForm'), 'Cancellation control is missing from the Booking Coordination dashboards or failed provisioning cases');
$expect(str_contains($readModel, "'cancelled' => 'Cancelled'") && str_contains($readModel, "'Intro cancelled'"), 'Cancelled state is missing from the workspace read model');
$expect(str_contains($notification, "notification_kind==='cancelled'") && str_contains($notification, "notification_kind==='cancelled_teacher'") && str_contains($catalogue, 'booking.cancelled.student') && str_contains($catalogue, 'booking.cancelled.teacher'), 'Student/Teacher cancellation notifications are not wired');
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
$noticeStart = strpos($service, 'if (!$noShow) {');
$noticeEnd = strpos($service, '$secret = $repository->projectionSecret(');
$noticeBlock = ($noticeStart !== false && $noticeEnd !== false && $noticeEnd > $noticeStart) ? substr($service, $noticeStart, $noticeEnd - $noticeStart) : '';
$expect($noticeBlock !== '' && substr_count($noticeBlock, '$this->queueNotification(') === 2 && str_contains($noticeBlock, "'cancelled',") && str_contains($noticeBlock, "'cancelled_teacher',") && str_contains($service, "'not_queued_no_show'"), 'A Student no-show must not queue a cancellation notice to either party');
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
echo "Confirmed introductory booking cancellation contract passed\n";
