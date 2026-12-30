<?php
/** Source contract for existing-lesson recovery, booking retry and truthful join readiness. */
$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $path = $root . '/' . $relative;
    if (!is_file($path)) throw new RuntimeException('Missing source file: ' . $relative);
    return (string) file_get_contents($path);
};
$check = static function (string $label, bool $condition): void {
    if (!$condition) throw new RuntimeException('Google Meet reconciliation contract failed: ' . $label);
};

$repository = $read('src/Integrations/GoogleWorkspace/GoogleWorkspaceRepository.php');
$reconciler = $read('src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomReconciler.php');
$planClass = $read('src/Integrations/GoogleWorkspace/MeetReconciliationPlan.php');
$retryRule = $read('src/Integrations/GoogleWorkspace/MeetClassroomRetryRule.php');
$cli = $read('src/Admin/Cli/MeetMigrationCommand.php');
$cliPolicy = $read('src/Admin/Cli/MeetCommandPolicy.php');
$postIntro = $read('src/Core/Application/PostIntroActivationService.php');
$rescheduleCalendar = $read('src/Integrations/LessonRescheduleCalendarService.php');
$runbook = $read('docs/GOOGLE-MEET-RECONCILIATION-2026-11-04.md');
$worker = $read('src/Integrations/GoogleWorkspace/GoogleWorkspaceWorker.php');
$flags = $read('src/Integrations/GoogleWorkspace/GoogleWorkspaceFeatureFlags.php');
$classrooms = $read('src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomService.php');
$rule = $read('src/Integrations/GoogleWorkspace/MeetProvisioningRule.php');
$join = $read('src/Integrations/GoogleWorkspace/MeetClassroomJoinService.php');
$bookingWorker = $read('src/Integrations/BookingCalendarProjectionWorker.php');
$oauth = $read('src/Integrations/GoogleWorkspace/GoogleWorkspaceOAuthService.php');
$booking = $read('src/Integrations/BookingCalendarProjectionService.php');
$teacherJoin = $read('src/Integrations/TeacherClassJoinService.php');
$studentJoin = $read('src/Integrations/StudentClassJoinService.php');
$bookingJoin = $read('src/Integrations/BookingClassJoinService.php');
$introLifecycle = $read('src/Core/Application/IntroLessonLifecycleService.php');
$postIntroWorker = $read('src/Integrations/PostIntroActivationWorker.php');
$retraction = $read('src/Integrations/BookingCancellationRetractionWorker.php');
$controller = $read('src/Portals/TeacherBookingResponseController.php');
$bridge = (string) file_get_contents(dirname($root) . '/theme/inc/platform-bridge.php');

$check('future missing lessons are discoverable', str_contains($repository, 'missingLessonClassrooms') && str_contains($repository, "l.lifecycle_state='authorised'") && str_contains($repository, 'v.starts_at_utc>=%s') && str_contains($repository, 'c.id IS NULL'));
$check('confirmed missing bookings are discoverable', str_contains($repository, 'missingBookingClassrooms') && str_contains($repository, "c.state='confirmed'") && str_contains($repository, 'm.id IS NULL'));
$check('stale schedule projections are discoverable', str_contains($repository, 'staleLessonClassrooms') && str_contains($repository, 'c.schedule_version_id<>v.id'));
$check('stale booking instants are discoverable', str_contains($repository, 'staleBookingClassrooms') && str_contains($repository, 'm.starts_at_utc<>c.starts_at_utc'));
$check('teacher replacement is discoverable', str_contains($repository, 'teacherMismatchClassrooms') && str_contains($repository, 'c.teacher_id<>l.teacher_id'));
$check('accepted but unconfirmed bookings are discoverable', str_contains($repository, 'unconfirmedBookingProjections') && str_contains($repository, "c.state IN ('pending_projection','retryable','awaiting_conference')"));
$check('failed bookings are visible for administrator recovery', str_contains($repository, 'failedBookingProjections') && str_contains($repository, "c.state='failed'"));

$check('preview and apply share one planner', str_contains($reconciler, 'public function plan(') && str_contains($reconciler, '$plan=$this->plan($limit,$discover)') && substr_count($reconciler, '->plan(') >= 2);
$check('preview performs no provider call', str_contains($reconciler, "if(\$dryRun){") && strpos($reconciler, 'if($dryRun){') < strpos($reconciler, '$this->execute($operation)'));
$check('plan deduplicates, orders and applies one total limit', str_contains($reconciler, 'MeetReconciliationPlan::normalise') && str_contains($planClass, 'array_slice($operations,0,$limit)') && str_contains($planClass, "strcmp((string)(\$a['starts_at_utc']"));
$check('plan digest binds the exact operation set', str_contains($planClass, 'function digest(') && str_contains($planClass, "'fingerprint'") && str_contains($planClass, 'function assertApproved('));
$check('apply checks the approved digest', str_contains($reconciler, 'MeetReconciliationPlan::assertApproved') && str_contains($cliPolicy, 'plan_required') && str_contains($cli, 'MeetCommandPolicy::repair'));
$check('apply revalidates every operation immediately before mutation', str_contains($reconciler, 'function isCurrent(') && str_contains($reconciler, '$current=$this->isCurrent($operation)') && str_contains($reconciler, "reason_code']='stale_plan'"));
$check('reconciler provisions lesson rows', str_contains($reconciler, 'ensureForLesson((int)$c'));
$check('reconciler provisions booking rows', str_contains($reconciler, 'ensureForBooking((int)$c'));
$check('reconciler patches stale schedules', str_contains($reconciler, 'rescheduleLesson((int)$c'));
$check('reconciler patches stale booking instants', str_contains($reconciler, 'rescheduleForBooking('));
$check('reconciler repairs teacher mismatch', str_contains($reconciler, 'replaceTeacher((int)$c'));
$check('reconciler retries accepted bookings', str_contains($reconciler, 'BookingCalendarProjectionService') && str_contains($reconciler, 'dispatch((int)$c'));
$check('automatic discovery is opt-in', str_contains($flags, 'DZN_MEET_AUTO_RECONCILE') && str_contains($flags, "AUTO_RECONCILE_OPTION='dzn_meet_auto_reconcile'") && str_contains($flags, 'get_option($option, null)') && str_contains($flags, "'effective'=>\$default"));
$check('discovery flag gates missing rows but not existing-row repair', (bool)preg_match('/if\(\$discover\)\{.*?missingLessonClassrooms.*?missingBookingClassrooms.*?\}.*?staleLessonClassrooms/s', $reconciler));
$check('worker invokes reconciliation and a single-run lock', str_contains($worker, 'GoogleWorkspaceClassroomReconciler') && str_contains($worker, 'GET_LOCK') && str_contains($worker, 'automaticEnabled()'));
$check('worker honours the emergency provisioning flag', str_contains($worker, 'GoogleWorkspaceClassroomService::enabled()'));
$check('direct provisioning is blocked at the emergency pause', (bool)preg_match('/function ensureForLesson.*?if\(!self::enabled\(\)\)/s', $classrooms) && (bool)preg_match('/function ensureForBooking.*?if\(!self::enabled\(\)\)/s', $classrooms));
$check('recording and attendance reconciliation continue while provisioning is paused', str_contains($worker, "dzn_meet_provisioning_paused") && str_contains($worker, 'dueReconciliation(10)') && str_contains($worker, 'MeetRecordingService'));
$check('worker converges Calendar reminder suppression for upcoming classrooms', str_contains($worker, 'suppressEventReminders') && str_contains($worker, 'upcoming(25)') && str_contains($repository, 'classroomEventExists'));
$check('worker capture convergence covers a wider bounded upcoming set', str_contains($worker, 'upcoming(100)'));
$check('worker converges participants to the Teacher only so the Meet link stays out of the Student calendar', str_contains($worker, 'detachCalendarAttendees') && str_contains($classrooms, 'calendar_attendees_teacher_only'));
$check('reminder suppression audit is one-shot per classroom', str_contains($repository, 'result_state IN') && str_contains($repository, 'meet_classroom_events'));
$check('worker cron is registered and lock released in finally', str_contains($worker, 'add_action(self::HOOK') && str_contains($worker, 'wp_schedule_event') && str_contains($worker, 'finally') && str_contains($worker, 'self::releaseLock()'));
$check('manual worker discovery cannot apply without repair', str_contains($cli, 'MeetCommandPolicy::worker') && str_contains($cliPolicy, 'discovery_requires_repair') && str_contains($cli, '$decision[\'mode\']===\'rejected\''));
$check('manual worker apply passes the approved digest', str_contains($cli, 'run($limit,false,false,(string)$decision[\'plan\'])'));
$check('mutating manual commands require an administrator', substr_count($cli, 'self::requireOperator()') >= 8 && str_contains($cliPolicy, 'function operatorAllowed('));
$check('post-intro provisioning does not fall back while paused', str_contains($postIntro, 'meet_classroom_paused') && str_contains($postIntro, 'meet_organizer_not_connected'));
$check('reschedule handoff does not fall back while paused', str_contains($rescheduleCalendar, 'meet_classroom_paused') && str_contains($rescheduleCalendar, 'meet_organizer_not_connected'));
$check('booking worker cron is registered and lock released in finally', str_contains($bookingWorker, 'add_action(self::HOOK') && str_contains($bookingWorker, 'wp_schedule_event') && str_contains($bookingWorker, 'if($central){$work();return;}') && str_contains($bookingWorker, 'ProviderProjectionWorkerContext'));
$check('booking worker honours the emergency provisioning flag', str_contains($bookingWorker, 'GoogleWorkspaceClassroomService::enabled()'));
$check('worker no longer skips booking rows by lesson_id', !str_contains($worker, '(int)$classroom->lesson_id<1||(int)$classroom->schedule_version_id<1'));

$check('retry-classroom validates before mutating', str_contains($classrooms, 'function retryClassroom(') && str_contains($classrooms, 'MeetClassroomRetryRule::lessonEligibility') && str_contains($classrooms, 'MeetClassroomRetryRule::classroomSelection'));
$check('retry-classroom is locked and version checked', str_contains($classrooms, 'dzn_meet_retry_lesson_') && str_contains($classrooms, "'version'=>(int)\$active->version") && str_contains($classrooms, "'meet_classroom_retry_conflict'"));
$check('retry-classroom CLI has no direct classroom mutation', !str_contains($cli, '$wpdb->update($p.\'meet_classrooms\''));
$check('retry-classroom never revives cancelled history', str_contains($retryRule, "reject_history") && str_contains($retryRule, "array('cancelled','retired')"));
$check('retry-classroom rejects a stale provider schedule', str_contains($classrooms, "'meet_classroom_schedule_stale'"));
$check('retry-classroom requires a documented administrator reason', str_contains($retryRule, 'reasonRequired') && str_contains($cli, 'an audited --reason (12+ chars)'));
$check('retry-classroom preserves provider identifiers', !preg_match('/retryClassroom.*?(event_id_digest|meet_uri_digest)\s*=/s', $classrooms));
$check('blocked booking recovery reuses the latest classroom row', str_contains($classrooms, 'bookingSelection') && str_contains($classrooms, 'resetBookingClassroomForRetry') && str_contains($classrooms, 'latestClassroomForBooking'));
$check('blocked term-lesson retry reuses the latest provider row', str_contains($classrooms, 'RESET_LATEST&&$latest!==null') && str_contains($classrooms, 'latestClassroomForLesson') && str_contains($classrooms, 'hasProviderEvidence'));
$check('missing lesson reference fails before provider creation', str_contains($classrooms, 'blockMissingClassroomReference') && str_contains($classrooms, "'meet_classroom_reference_missing'"));
$check('booking recovery never duplicates a blocked historical row', str_contains($retryRule, 'function bookingSelection') && str_contains($retryRule, 'RESET_LATEST'));
$check('in-flight booking retries preserve the bounded attempt count', str_contains($retryRule, 'RETRY_EXISTING') && str_contains($classrooms, 'MeetClassroomRetryRule::RETRY_EXISTING'));
$check('ended or cancelled booking history is not revived', str_contains($classrooms, 'meet_booking_ended') && str_contains($classrooms, 'meet_classroom_history_not_retryable') && str_contains($rule, 'meet_booking_ended') && str_contains($rule, 'meet_classroom_history_not_retryable'));
$check('space lookup failures persist and throw the same bounded code', str_contains($classrooms, "spaceFor(array \$references,?object \$classroom=null)") && str_contains($classrooms, "\$failure=\$this->recordProviderFailure(\$classroom,\$response,'space_lookup'") && str_contains($classrooms, 'throw new \\RuntimeException($failure)'));
$check('rollback guidance separates pause and full rollback', str_contains($runbook, 'Pause automatic recovery') && str_contains($runbook, 'Pause new provisioning') && str_contains($runbook, 'Full organizer rollback'));

$check('permanent co-host block is never auto-retried', str_contains($classrooms, 'assertNotPermanentlyBlocked') && str_contains($classrooms, 'meet_cohost_assignment_blocked'));
$check('co-host retries are bounded', str_contains($classrooms, 'cohostAttemptExhausted') && str_contains($rule, 'GoogleWorkspaceClassroomRule::MAX_ATTEMPTS'));
$check('provider failures are persisted with HTTP evidence', str_contains($classrooms, 'recordProviderFailure') && str_contains($classrooms, 'last_provider_response_code'));
$check('transient and permanent provider failures are separated', str_contains($rule, 'classifyResponse') && str_contains($rule, 'meet_calendar_projection_refused') && str_contains($rule, 'meet_calendar_projection_retryable'));
$check('calendar event failures block permanently on refusal', str_contains($classrooms, "failureCode(\n                'calendar_projection'") || str_contains($classrooms, "'calendar_projection'"));
$check('co-host membership is verified before and after ambiguous failures', str_contains($classrooms, 'verifyCoHostMember') && substr_count($classrooms, 'verifyCoHostMember($space,$email)') >= 2);
$check('central booking reschedule reuses the event', str_contains($classrooms, 'rescheduleForBooking') && str_contains($classrooms, 'updateCalendarEvent'));
$check('teacher replacement keeps attendees gated by the calendar policy', str_contains($classrooms, 'dzn_schedule_version_id') && str_contains($classrooms, 'GoogleWorkspaceFeatureFlags::calendarAttendees()') && str_contains($classrooms, 'detachCalendarAttendees'));

$check('central booking retries do not require the legacy principal', str_contains($bookingWorker, '$central') && str_contains($bookingWorker, 'if($central){$work();return;}') && str_contains($bookingWorker, 'ProviderProjectionWorkerContext'));
$check('transient OAuth refresh failure keeps the organizer active', str_contains($oauth, "'connection_state'=>'connected','active_slot'=>1") && str_contains($oauth, "'failure_reason_code'=>'credential_refresh_failed'"));
$check('booking dispatch is serialised', str_contains($booking, 'GET_LOCK') && str_contains($booking, 'booking_projection_busy'));
$check('terminal booking failure has explicit recovery', str_contains($booking, 'function retryFailed') && str_contains($booking, "'state'=>'retryable'"));
$check('central booking reschedule is selected before legacy vault', str_contains($booking, 'rescheduleForBooking') && str_contains($booking, 'GoogleWorkspaceClassroomService::organizerConnected()'));
$check('central booking path never falls back after installation', str_contains($booking, '$centralInstalled') && str_contains($booking, 'meet_organizer_not_connected') && str_contains($booking, "'meet_classroom_paused'"));
$check('central booking cancellation is selected before legacy vault', str_contains($booking, 'cancelForBooking') && str_contains($booking, 'GoogleWorkspaceClassroomService::organizerConnected()'));
$check('post-intro activation uses the shared Meet retry vocabulary', str_contains($postIntroWorker, 'MeetProvisioningRule::isRetryableBookingFailure'));
$check('intro cancellation queues central retraction', str_contains($introLifecycle, 'centralClassroom') && str_contains($introLifecycle, 'needsProviderRetraction'));
$check('retraction worker cancels the central classroom', str_contains($retraction, 'cancelForBooking'));
$check('retraction is not acknowledged while the organizer is unavailable', str_contains($retraction, 'latestClassroomForBooking') && str_contains($retraction, 'meet_organizer_not_connected'));

$check('join window is the shared 30/30 policy', str_contains($join, 'ParticipantJoinWindow::contains') && !str_contains($join, 'EARLY_SECONDS=3600') && !str_contains($join, 'LATE_SECONDS=7200'));
$check('readiness has a controlled state and reason', str_contains($join, 'function readinessForRow') && str_contains($join, "'classroom_provisioning'") && str_contains($join, "'reference_missing'"));
$check('lesson joins cannot fall through to a legacy link when the central row is unusable', str_contains($teacherJoin, 'resolveForLesson') && str_contains($studentJoin, 'resolveForLesson') && str_contains($join, "throw new \\InvalidArgumentException('portal_capability_unknown')") && str_contains($join, 'repairLessonClassroom'));
$check('booking joins still refuse a legacy link on top of a central row', str_contains($bookingJoin, 'hasActiveClassroomForBookingUid') && str_contains($join, "classroom_state<>'cancelled'"));

// Recording companion: every authenticated portal join requests exactly one organizer web join.
$recorderQueue = $read('src/Integrations/GoogleWorkspace/MeetRecorderQueue.php');
$recorderController = $read('src/Integrations/GoogleWorkspace/MeetRecorderController.php');
$teacherJoinController = $read('src/Integrations/TeacherClassJoinController.php');
$studentJoinController = $read('src/Integrations/StudentClassJoinController.php');
$bookingJoinController = $read('src/Integrations/BookingClassJoinController.php');
$adminJoinController = $read('src/Integrations/GoogleWorkspace/MeetAdministratorJoinController.php');
$godModeController = $read('src/Admin/Controller/GodModeController.php');
$godModeTeacherController = $read('src/Admin/Controller/GodModeTeacherController.php');
$platformPlugin = $read('delnavazan-platform.php');
$repoRoot = dirname($root);
$readRepo = static function (string $relative) use ($repoRoot): string {
    $path = $repoRoot . '/' . $relative;
    if (!is_file($path)) throw new RuntimeException('Missing repository file: ' . $relative);
    return (string) file_get_contents($path);
};
$recorderAgent = $readRepo('tools/pi/meet-recorder/meet-recorder-agent.py');
$recorderService = $readRepo('tools/pi/meet-recorder/dzn-meet-recorder.service');
$recorderEnv = $readRepo('tools/pi/meet-recorder/dzn-meet-recorder.env.example');
$recorderRunbook = $readRepo('tools/pi/meet-recorder/README.md');
$check('every teacher join requests one recorder companion join', str_contains($teacherJoinController, 'MeetRecorderQueue::enqueueForLessonUid') && str_contains($bookingJoinController, "=== 'teacher'") && str_contains($bookingJoinController, 'MeetRecorderQueue::enqueueForBookingUid') && !str_contains($studentJoinController, 'MeetRecorderQueue::'));
$check('administrator and God Mode joins request the companion', str_contains($adminJoinController, 'enqueueForBookingUid') && str_contains($adminJoinController, 'enqueueForLessonId') && str_contains($godModeController, 'enqueueForTestSession') && str_contains($godModeTeacherController, 'enqueueForTestSession'));
$check('recorder endpoints are registered and token protected', str_contains($platformPlugin, 'MeetRecorderController::register') && str_contains($recorderController, 'hash_equals') && str_contains($recorderController, '/meet/recorder/next') && str_contains($recorderController, '/meet/recorder/result') && str_contains($recorderController, "'status'=>503"));
$recorderPlan = $read('src/Integrations/GoogleWorkspace/MeetRecorderPlan.php');
$check('the recorder queue is locked, coalesced, door-keeping and expires', str_contains($recorderQueue, 'GET_LOCK') && !str_contains($recorderQueue, 'recording_state') && str_contains($recorderQueue, 'classroom_state===\'cancelled\'') && str_contains($recorderQueue, 'join_uri_reference') && str_contains($recorderQueue, 'MeetRecorderPlan::prune') && str_contains($recorderPlan, 'const TTL') && str_contains($recorderPlan, 'const CLAIM_TTL') && str_contains($recorderQueue, 'DZN_MEET_RECORDER_TOKEN'));
$check('the companion agent claims the job, joins over CDP and reports the result', str_contains($recorderAgent, '/meet/recorder/next') && str_contains($recorderAgent, '/meet/recorder/result') && str_contains($recorderAgent, 'Target.createTarget') && str_contains($recorderAgent, 'Join') && str_contains($recorderService, 'dzn-meet-recorder.env'));
// A steady poller must never lock itself out: the limiter window advances on its own clock.
$check('the recorder rate limiter uses a fixed window that traffic cannot extend', str_contains($recorderController, '(int)floor(time()/60)') && str_contains($recorderController, 'set_transient($key,$count+1,120)'));
// A job that never reached the in-call UI used to report one reason for three different failures.
$check('the companion distinguishes a signed-out organizer from a door and a missing call', str_contains($recorderAgent, 'PAGE_STATE_JS') && str_contains($recorderAgent, 'recorder_organizer_signed_out') && str_contains($recorderAgent, 'recorder_door_held') && str_contains($recorderAgent, 'DZN_DOOR_WAIT", "20"') && str_contains($recorderEnv, 'DZN_DOOR_WAIT=20'));
// A tab that never leaves about:blank means the join URL was never requested, which is a browser
// fault and must not be reported as a slow meeting.
$check('the companion navigates the classroom tab itself and reports a page that never loaded', str_contains($recorderAgent, 'Page.navigate') && str_contains($recorderAgent, 'recorder_page_not_loaded') && str_contains($recorderAgent, 'def send('));
$check('the companion tolerates a slow Meet boot and retries a swallowed click', str_contains($recorderAgent, 'RETRY_CLICK_AFTER') && str_contains($recorderAgent, 'DZN_JOIN_TIMEOUT", "75"') && str_contains($recorderAgent, 'DISMISS_JS') && str_contains($recorderEnv, 'DZN_JOIN_TIMEOUT=75'));
// The organizer must leave the moment recording is confirmed: a third participant makes Meet tile
// the call, so the Teacher and Student see each other in a smaller frame while the companion stays.
$check('the companion leaves as soon as the recording indicator appears', str_contains($recorderAgent, 'RECORDING_JS') && str_contains($recorderAgent, 'DZN_LEAVE_GRACE", "8"') && str_contains($recorderAgent, 'DZN_RECORDING_CONFIRM_TIMEOUT') && str_contains($recorderAgent, 'recorder_left_call_after_recording_confirmed') && str_contains($recorderAgent, 'recorder_left_call_recording_unconfirmed') && str_contains($recorderEnv, 'DZN_LEAVE_GRACE=8'));
// A space that gates entry admits nobody without the organizer: the classroom #110 incident had a
// healthy, schedule-matched classroom, four portal links and zero participant sessions.
$check('the companion holds the door open when a space gates entry', str_contains($recorderAgent, 'PARTICIPANTS_JS') && str_contains($recorderAgent, 'ADMIT_JS') && str_contains($recorderAgent, 'DZN_ADMIT_HOLD_SECONDS') && str_contains($recorderAgent, 'recorder_left_call_after_participants_joined') && str_contains($recorderEnv, 'DZN_ADMIT_HOLD_SECONDS=150') && str_contains($recorderAgent, 'holding the door until the room is filled'));
// Joining, leaving and failing are all auditable, and no stale tab survives a job.
$check('the companion reports leaving and clears stale tabs before each job', str_contains($recorderAgent, 'recorder_left_call') && substr_count($recorderAgent, 'close_stale_meet_tabs()') >= 2 && str_contains($recorderQueue, "'joined','left','failed'") && str_contains($recorderController, "'joined','left','failed'"));
$check('the companion runbook documents the token and the class-never-blocks rule', str_contains($recorderEnv, 'DZN_RECORDER_TOKEN') && str_contains($recorderRunbook, 'dzn_meet_recorder_token') && str_contains($recorderRunbook, 'never depends on it'));

// Attendance auto-mapping: the portal claim is the only thing that binds an opaque Meet account.
$claimService = $read('src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php');
$attendanceService = $read('src/Integrations/GoogleWorkspace/MeetAttendanceService.php');
$attendanceRepository = $read('src/Core/Infrastructure/Repository/CanonicalAttendanceRepository.php');
$attendanceRule = $read('src/Core/Application/CanonicalAttendanceRule.php');
$check('every portal join records an attendance claim', str_contains($teacherJoinController, 'MeetAttendanceClaimService::forLessonUid') && str_contains($studentJoinController, "forLessonUid((string)(\$_POST['lesson_uid']??''),'student')") && str_contains($bookingJoinController, 'MeetAttendanceClaimService::forAuthorizedBookingJoin') && str_contains($bookingJoinController, 'resolveTarget(') && str_contains($bookingJoin, 'public function resolveTarget') && str_contains($bookingJoin, 'authorisedBookingJoin') && str_contains($join, 'public function authorisedBookingJoin'));
$check('claims bind only on a unique, clearly nearest participant arrival', str_contains($claimService, 'TOLERANCE_SECONDS=180') && str_contains($claimService, 'DISTINCT_SECONDS=30') && str_contains($claimService, "'signedin'"));
$check('an account bound to another participant is never rebound', str_contains($claimService, 'participant_id===$participantId)return false;') && str_contains($claimService, "'provider_code'=>'google_meet'"));
$check('the organizer has no portal claim and uses one frozen-policy occurrence-authority decision before window-scoped claim binding', str_contains($claimService, "array('teacher','student')") && str_contains($claimService, 'canonicalRuleVersion') && str_contains($claimService, 'forOccurrence(') && str_contains($claimService, 'liaisonMap($organizerState)') && str_contains($claimService, 'sessionOverlapsWindow') && str_contains($claimService, 'conference_record_ids') && str_contains($claimService, 'refuses every claim binding'));
$check('auto-mapping runs before attendance is assessed, after learnLiaison and session upsert', str_contains($attendanceService, 'autoMap($classroom,$organizerState)') && strpos($attendanceService, '$row=$this->upsertSession') < strpos($attendanceService, '$this->learnLiaison($classroom)') && strpos($attendanceService, '$this->learnLiaison($classroom)') < strpos($attendanceService, '->autoMap($classroom,$organizerState)'));
$check('the attendance window allows early and late classes', str_contains($attendanceRule, "RULE_VERSION='canonical_attendance_presence_v3'") && str_contains($attendanceRule, 'PRE_GRACE_SECONDS=1800') && str_contains($attendanceRule, 'POST_GRACE_SECONDS=1800') && str_contains($attendanceRule, 'THRESHOLD_SECONDS=1200'));
// A class is observed many times; the last complete observation must be admissible evidence and a
// recording artifact failure must never suppress participant reconciliation.
$workspaceWorker = $read('src/Integrations/GoogleWorkspace/GoogleWorkspaceWorker.php');
$check('recording reconciliation cannot gate attendance reconciliation', str_contains($workspaceWorker, 'dzn_meet_attendance_reconciliation_failed') && !str_contains($workspaceWorker, 'if($record!==null)'));
$check('a later, complete observation appends evidence instead of conflicting', str_contains($attendanceService, 'substr($payloadKey,0,16)') && str_contains($attendanceService, "'observed_at'=>\$row->leave_at_utc"));
$check('organizer liaison retirement is exact-row, atomic and truthful while independently verified mappings are preserved', str_contains($attendanceService, 'revokeLegacyLiaisonMapping') && str_contains($attendanceService, 'legacy_liaison_attribution_retired') && str_contains($attendanceService, 'attendance_liaison_revoked') && str_contains($attendanceService, 'legacy_liaison_retirement_failed') && str_contains($attendanceService, 'MeetOrganizerAuthority') && str_contains($attendanceService, '$this->identities->begin()') && str_contains($attendanceService, '$this->identities->rollback()') && str_contains($repository, 'meet_recorder_status_read_failed') && str_contains($repository, 'meet_organizer_connection_read_failed') && str_contains($repository, 'organizerConnectionsForOccurrence') && str_contains($attendanceRepository, 'canonical_attendance_liaison_read_failed'));
$check('organizer liaison verification uses current-authority binding and strict revocation target validation', str_contains($read('src/Core/Application/CanonicalAttendanceIdentityService.php'), 'MAPPING_ROLES') && str_contains($read('src/Core/Application/CanonicalAttendanceIdentityService.php'), 'function revokeLiaison') && str_contains($read('src/Core/Application/CanonicalAttendanceIdentityService.php'), 'organizer_liaison_mapping_required') && str_contains($cli, 'map_liaison') && str_contains($cli, 'liaison_status') && str_contains($cli, 'revoke_liaison') && str_contains($cli, 'Organizer OAuth connection identity is unavailable or unverified'));
$introAttendance = $read('src/Integrations/GoogleWorkspace/MeetIntroAttendanceService.php');
$check('an attendance stall is surfaced to the operator instead of staying silent', str_contains($attendanceService, 'attendance_actor_unconfigured') && str_contains($attendanceService, 'attendance_liaison_unresolved') && str_contains($attendanceService, 'attendance_intake_failed'));
$check('introductory settlement surfaces the same advisories', str_contains($introAttendance, "'attendance_actor_unconfigured'") && str_contains($introAttendance, "'attendance_liaison_unresolved'"));
$check('recording and attendance share one alert channel', str_contains($read('src/Integrations/GoogleWorkspace/MeetRecordingService.php'), 'new MeetAlertService(') && is_file($root . '/src/Integrations/GoogleWorkspace/MeetAlertService.php'));

// The queue's decisions are pure, so they are also proven as behaviour, not only as source shape.
require_once $root . '/src/Integrations/GoogleWorkspace/MeetRecorderPlan.php';
$planClass = 'Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\MeetRecorderPlan';
$now = 1_700_000_000;
$first = $planClass::request(array(), 41, 'lesson', 'portal_join', $now - 30, 'job-a');
$check('a new classroom creates exactly one pending request', count($first['jobs']) === 1 && ($first['jobs'][41]['state'] ?? '') === 'pending' && ($first['job']['uid'] ?? '') === 'job-a');
$repeat = $planClass::request($first['jobs'], 41, 'lesson', 'portal_join', $now, 'job-b');
$check('a repeated join refreshes the same request instead of adding one', count($repeat['jobs']) === 1 && ($repeat['jobs'][41]['uid'] ?? '') === 'job-a' && (int) ($repeat['jobs'][41]['requested_at'] ?? 0) === $now);
$second = $planClass::request($repeat['jobs'], 42, 'booking', 'portal_join', $now + 5, 'job-c');
$check('a second classroom is queued independently', count($second['jobs']) === 2);
$check('the oldest pending request is claimed first', $planClass::next($second['jobs']) === 41);
$claimed = $planClass::claim($second['jobs'], 41, $now);
$check('a claim is recorded and skipped while it is fresh', ($claimed[41]['state'] ?? '') === 'claimed' && $planClass::next($claimed) === 42);
$check('an expired request is dropped', !isset($planClass::prune($second['jobs'], $now + 5 + $planClass::TTL + 1)[42]));
$check('a fresh claim is held', ($planClass::prune($claimed, $now + $planClass::CLAIM_TTL - 1)[41]['state'] ?? '') === 'claimed');
$reclaimed = $planClass::prune($claimed, $now + $planClass::CLAIM_TTL);
$check('a vanished companion is reclaimed as pending', ($reclaimed[41]['state'] ?? '') === 'pending' && $reclaimed[41]['claimed_at'] === null && $planClass::next($reclaimed) === 41);
$check('a completed request leaves the queue', count($planClass::clear($reclaimed, 41)) === 1 && !isset($planClass::clear($reclaimed, 41)[41]));
$check('portal shows localized recovery copy', str_contains($bridge, 'dzn_theme_platform_meet_readiness_message') && str_contains($bridge, 'دسترسی هم‌میزبان') && str_contains($bridge, 'کلاس Google Meet هنوز ساخته نشده است'));
$check('teacher acceptance reports retryable provisioning honestly', str_contains($controller, 'در صف تلاش مجدد') && str_contains($controller, 'بدون پذیرش دوباره قابل بازیابی است'));

$combined = $repository . $reconciler . $classrooms . $booking . $join;
$check('no raw Meet URL, token or client secret is persisted by repair code', !str_contains($combined, 'client_secret') && !str_contains($combined, 'refresh_token') && !str_contains($combined, "'join_uri_reference'=>\$uri"));

echo "Google Meet reconciliation contract passed\n";
