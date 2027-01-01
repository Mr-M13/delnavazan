<?php
/**
 * Missed-lesson replacement lifecycle contract.
 *
 * The repair must extend the existing canonical authority:
 *  - completed/past occurrences use a linked replacement Lesson, never a schedule rewrite;
 *  - the original Lesson, attendance evidence and completion records stay immutable;
 *  - the Student's accepted proposal is the only authorisation;
 *  - Teacher/Student portals expose one action and the administrator sees the full history.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$plugin = $read('delnavazan-platform.php');
$assert(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '66'"), 'The package must publish the current additive schema without removing the replacement repair');
$assert(str_contains($plugin, 'LessonRescheduleController::register') && str_contains($plugin, 'LessonRescheduleWorker::register'), 'The existing portal/worker wiring must remain active');

$service = $read('src/Core/Application/LessonRescheduleService.php');
$authority = $read('src/Core/Application/CanonicalLessonAuthorityService.php');
$validator = $read('src/Core/Application/CanonicalLessonAuthorityValidator.php');
$schedule = $read('src/Core/Application/CanonicalLessonScheduleService.php');
$repository = $read('src/Core/Infrastructure/Repository/LessonRescheduleRepository.php');
$authorityRepository = $read('src/Core/Infrastructure/Repository/CanonicalLessonAuthorityRepository.php');
$actor = $read('src/Core/Application/LessonReplacementSystemActor.php');
$absenceRead = $read('src/Core/Application/TeacherAbsenceAttentionReadService.php');
$rejectedRead = $read('src/Core/Application/TeacherRescheduleAttentionReadService.php');
$notification = $read('src/Integrations/Notifications/LessonRescheduleNotificationService.php');
$calendar = $read('src/Integrations/LessonRescheduleCalendarService.php');
$calendarTransport = $read('src/Integrations/GoogleCalendarProjectionTransport.php');
$googleProjection = $read('src/Integrations/GoogleCalendarProjectionService.php');
$credentialRefresher = $read('src/Integrations/ProviderCredentialRefresher.php');
$studentRead = $read('src/Portals/PortalAuthenticatedReadService.php');
$admin = $read('src/Admin/Controller/AcademyOperationsController.php');
$capacity = $read('src/Core/Application/CommercialCapacityAuthority.php');
$bridge = $read('../theme/inc/platform-bridge.php');
$teacherForm = $read('../theme/template-parts/teacher-portal/reschedule-form.php');
$studentTemplate = $read('../theme/template-parts/portal/reschedule.php');

$assert(str_contains($service, 'classifyRequest'), 'The backend must determine reschedule versus replacement');
$assert(str_contains($service, "if(\$state==='completed')return 'replacement';"), 'Completed occurrences must route to replacement');
$assert(str_contains($service, "if(\$start<=\$now&&\$now<\$end)throw new \\InvalidArgumentException('reschedule_lesson_in_progress')"), 'In-progress occurrences must be refused');
$assert(str_contains($service, 'assertReplacementEligible'), 'Replacement entitlement must be revalidated');
$assert(str_contains($service, "student_advance_absence"), 'A prior absence notice remains replacement evidence');
$assert(str_contains($service, "student_reports_missed_class"), 'A missed-class report is replacement evidence');
$assert(str_contains($service, "student_disputes_class"), 'A disputed report must remain a separate exception');
$assert(str_contains($service, 'replacement_entitlement_exhausted'), 'Exhausted allowance must be an explicit refusal');
$assert(str_contains($service, 'replacement_academy_owed'), 'Academy-owed non-delivery must not silently consume Student entitlement');
$assert(str_contains($service, 'replacement_not_owed_delivered'), 'A delivered occurrence must not be replaced');
$assert(str_contains($service, 'createReplacementWithinTransaction'), 'The workflow must call the canonical caller-owned issuance seam');
$assert(str_contains($service, 'replacementCommit'), 'The replacement issuance seam must be injectable and atomic');
$assert(str_contains($service, 'teacher_replacement_proposed'), 'Proposal kind must be durable workflow evidence');
$assert(str_contains($service, 'student_replacement_accepted'), 'Acceptance audit must distinguish replacement from reschedule');
$assert(str_contains($service, 'escalateAfterRejection'), 'Three rejections must become a durable escalation');
$assert(str_contains($service, 'reschedule_rejections_exhausted'), 'Escalation must carry a controlled reason code');
$assert(!str_contains($service, "if((string)\$context->lifecycle_state!=='authorised')throw new \\InvalidArgumentException('reschedule_lesson_not_eligible');"), 'The unconditional authorised-only gate must be removed');

$assert(str_contains($authority, 'createReplacementWithinTransaction'), 'Canonical Lesson authority must expose a caller-owned transaction seam');
$assert(str_contains($authority, '!$ownTransaction'), 'Caller-owned issuance must not start or commit its own transaction');
$assert(str_contains($authority, "!==\$termId||!\$this->eligible(\$origin)"), 'Replacement issuance must rely on the canonical eligibility gate, not a cancelled-only literal');
$assert(str_contains($validator, 'acceptedReplacementAuthorisation'), 'Replacement eligibility must verify the accepted Student proposal');
$assert(str_contains($validator, 'cancelled'), 'Cancelled origins remain supported');
$assert(str_contains($schedule, 'scheduleWithinTransaction'), 'Replacement scheduling must join the caller-owned transaction');
$assert(str_contains($actor, "dzn_manage_canonical_lessons") && str_contains($actor, "dzn_manage_canonical_lesson_schedules"), 'The replacement actor must be least-privilege and explicit');
$assert(str_contains($actor, "manage_options"), 'The replacement actor must not be a general administrator');
$assert(str_contains($authorityRepository, 'lesson_reschedule_events') && str_contains($authorityRepository, 'teacher_replacement_proposed'), 'Provenance must be the immutable accepted proposal event');

$assert(str_contains($repository, 'function replacementFacts'), 'The store must expose attendance and entitlement facts');
$assert(str_contains($repository, 'function proposalKind'), 'The store must derive proposal kind from immutable events');
$assert(str_contains($repository, 'function proposalRejectionCount'), 'The store must expose durable rejection count');

$assert(str_contains($absenceRead, 'v.id=c.schedule_version_id AND v.lesson_id=l.id AND v.applicable_slot=1'), 'Absence attention must read the exact current applicable schedule version');
$assert(str_contains($absenceRead, '$occurrenceKey=(int)$row->lesson_id.\':\'.(int)$row->origin_schedule_version_id') && !str_contains($absenceRead, '$row->schedule_version_id'), 'Absence attention must consistently use the projected occurrence schedule version');
$assert(str_contains($absenceRead, 'NOT EXISTS'), 'Absence attention must not duplicate an already-acted case');
$assert(str_contains($absenceRead, "'request_kind'"), 'Absence attention must tell the Teacher which lifecycle applies');
$assert(str_contains($rejectedRead, "r.state IN ('rejected','failed')"), 'Rejected and failed proposals must both be recoverable');
$assert(str_contains($rejectedRead, 'proposal_reason'), 'Rejected attention must preserve the original proposal kind');
$assert(str_contains($rejectedRead, 'function ownPending'), 'The Teacher must be able to see pending Student decisions');
$assert(str_contains($bridge, 'reschedule_pending'), 'The Teacher portal must display pending proposals without duplicating the action');

$assert(str_contains($notification, 'proposalKind') && str_contains($notification, 'جلسهٔ جبرانی'), 'Notifications must distinguish replacement from reschedule');
$assert(str_contains($calendar, 'PERMANENT_ERRORS') && str_contains($calendar, 'google_calendar_projection_refused'), 'Deterministic provider refusals must fail visibly instead of retrying forever');
$assert(str_contains($calendar, 'calendarJob($jobId)') && str_contains($calendar, "\$job->state,array('queued','retry'),true"), 'Calendar dispatch must re-check the exact job state before dispatch');
$assert(str_contains($calendar, 'reschedule-project-calendar:') && str_contains($calendar, 'reschedule-retract-meeting:'), 'Calendar dispatch must use deterministic provider command keys and retire any legacy meeting mapping');
$assert(str_contains($calendar, "'projection_reference'=>'reschedule-handoff:'"), 'Calendar dispatch must supply the provider projection reference');
$assert(str_contains($calendar, 'new ProviderIntegrationService(null,null,new GoogleOAuthTransport(),$adapter,$adapter)'), 'Calendar hand-off must construct the provider authority with its required adapter ports');
$dispatchStart=strpos($calendar,'public function dispatchJob');$dispatchBlock=$dispatchStart===false?'':substr($calendar,$dispatchStart,2400);
$assert($dispatchBlock!==''&&!str_contains($dispatchBlock,'$this->store->begin()')&&!str_contains($dispatchBlock,'$this->store->commit()'), 'Calendar dispatch must not nest a transaction around the provider authority');
$assert(str_contains($calendar, "reschedule-project-calendar:'.\$job['uid']"), 'Calendar retries must use deterministic provider command keys');
$assert(str_contains($calendarTransport, 'conferenceDataVersion') && str_contains($calendarTransport, 'google_meet_join_uri_untrusted'), 'The Calendar transport must request Meet conference data and validate the returned join URI');
$assert(str_contains($googleProjection, 'ProviderCredentialRefresher') && str_contains($googleProjection, 'google-calendar-refresh:') && str_contains($googleProjection, 'provider_credential_refresh_required'), 'Expired Google credentials must be refreshed before a projection is refused');
$assert(str_contains($googleProjection, 'DISPATCH_CAPABILITY'), 'The projection worker principal must be able to dispatch with the dispatch capability');
$assert(str_contains($credentialRefresher, 'refreshConnection') && str_contains($credentialRefresher, 'GoogleOAuthTransport'), 'The credential refresher must use the existing encrypted provider authority');
$assert(str_contains($studentRead, 'original_starts_at_utc') && str_contains($studentRead, 'teacher_replacement_proposed') && str_contains($studentRead, 'actionablePendingSqlCondition') && str_contains($studentRead, 'v.applicable_slot=1 AND v.superseded_at IS NULL'), 'Student proposals must include the original occurrence, kind, applicable version and effective expiry');
$absenceReadPort = $read('src/Core/Application/PortalOwnerReadPorts.php');
$absenceController = $read('src/Portals/StudentAbsenceController.php');
$dashboardRead = $read('src/Core/Application/AcademyDashboardReadService.php');
$termTimeline = $read('../theme/template-parts/portal/term-timeline.php');
$assert(str_contains($absenceReadPort, "'absence_reported'") && str_contains($absenceReadPort, "'replacement_lesson_uid'"), 'The portal must expose the persisted absence report and its replacement Lesson');
$assert(str_contains($absenceController, 'absence_recorded_no_replacement'), 'A Student must be told when the replacement allowance is exhausted');
/* Every Student claim reaches the administrator, including an excess claim that owns no
 * replacement slot; the retired post-class Teacher email is never resurrected by this path. */
$attendanceNotification = $read('src/Core/Application/CanonicalAttendanceNotificationService.php');
$absenceRecorder = $read('src/Core/Application/AttendanceAbsenceClaimRecorder.php');
$catalogue = $read('src/Integrations/Notifications/NotificationCatalogue.php');
$assert(str_contains($catalogue, "'attendance.absence_reported.admin'") && str_contains($catalogue, "'attendance_review_url'"), 'The administrator absence event must exist and carry a review destination');
$assert(! str_contains($catalogue, 'attendance.missed_class_claim.teacher'), 'The retired missed-class Teacher notice must not be resurrected');
$assert(str_contains($attendanceNotification, 'function notifyAdministrator('), 'The attendance notice must expose an administrator notice');
$assert(str_contains($attendanceNotification, 'PortalNotificationRecorder::admin(') && str_contains($attendanceNotification, "\$eventKey='attendance.absence_reported.admin'"), 'The administrator notice must record a durable admin inbox row');
$assert(str_contains($attendanceNotification, "apply_filters('dzn_absence_admin_recipient'"), 'The administrator recipient must stay overridable through the existing filter convention');
$assert(str_contains($attendanceNotification, "admin_url('admin.php?page=dzn-attendance-review')"), 'The administrator notice must link to the canonical review queue');
$adminNoticeStart = strpos($absenceRecorder, '$excess=');
$adminNoticeEnd = strpos($absenceRecorder, 'return array(');
$adminNoticeBlock = ($adminNoticeStart !== false && $adminNoticeEnd !== false && $adminNoticeEnd > $adminNoticeStart) ? substr($absenceRecorder, $adminNoticeStart, $adminNoticeEnd - $adminNoticeStart) : '';
$assert($adminNoticeBlock !== '' && str_contains($adminNoticeBlock, 'notifyAdministrator'), 'The administrator notice must run for an allocated and an excess claim alike');
$assert(str_contains($absenceController, 'AttendanceAbsenceClaimRecorder'), 'The portal claim must run through the shared absence consequence path');
/* The Student reminder carries a signed, single-use absence link only while the public-action owner
 * gate is enabled; every other event, and every failure on that path, keeps the plain portal link. */
$reminderService = $read('src/Core/Application/LessonLifecycleNotificationService.php');
$capabilityService = $read('src/Portals/PortalCapabilityService.php');
$publicAction = $read('src/Portals/PortalPublicActionService.php');
$assert(str_contains($catalogue, "'absence_url'"), 'The Student reminder must declare the one-tap absence variable');
$assert(str_contains($reminderService, '$eventKey===self::STUDENT_REMINDER_EVENT') && str_contains($reminderService, "\$variables['absence_url']"), 'Only the Student reminder may attach the one-tap absence link');
$assert(str_contains($reminderService, 'function absenceLink(') && str_contains($reminderService, "do_action('dzn_absence_link_unavailable'"), 'A missing link must degrade to the portal and stay observable');
$assert(str_contains($reminderService, '$expires=min($starts,time()+86400)') && str_contains($reminderService, '$starts<=time()+60'), 'The absence link must expire no later than the class start');
$assert(str_contains($capabilityService, 'public function mintAbsenceForReminder(') && str_contains($capabilityService, 'PUBLIC_ACTION_OPTION'), 'The reminder mint must stay behind the public-action owner gate');
$assert(str_contains($capabilityService, '$purpose=PortalRule::ABSENCE'), 'The trusted reminder mint may only produce an absence capability');
$assert(str_contains($publicAction, 'dir="rtl"') && str_contains($publicAction, 'name="confirmation"'), 'The public absence page must stay Persian and keep the signed confirmation field');
/* A Student may answer the reminder on WhatsApp. The reply is matched to the sender's own
 * occurrence, recorded as the same evidence the portal files, and never guessed or settled. */
$replyService = $read('src/Integrations/Notifications/WhatsAppAbsenceReplyService.php');
$replyHandler = $read('src/Integrations/Notifications/InboundWhatsAppReplyHandler.php');
$webhook = $read('src/Integrations/Notifications/MetaWhatsAppWebhookService.php');
$webhookEvent = $read('src/Integrations/Notifications/MetaWhatsAppWebhookEvent.php');
$replyActor = $read('src/Core/Application/AttendanceReplySystemActor.php');
$intake = $read('src/Core/Application/CanonicalAttendanceIntakeService.php');
$assert(str_contains($replyHandler, 'public function handle(string $phone,string $text,string $occurredAt,string $eventDigest):array'), 'Inbound replies must arrive through the narrow handler contract');
$assert(str_contains($webhook, 'private ?InboundWhatsAppReplyHandler $absence=null') && str_contains($webhook, '$this->inboundReply($event,$eventDigest)'), 'Only a verified non-STOP inbound message may reach the reply handler');
$assert(str_contains($webhookEvent, "'channel'=>'whatsapp'") && str_contains($webhook, 'MetaWhatsAppWebhookEvent::normalise'), 'The Meta webhook normalises every inbound message as WhatsApp and never reads another channel as an absence report');
$assert(str_contains($replyService, 'public static function isAbsenceReply(') && str_contains($replyService, "'نمیام'") && str_contains($replyService, "'cannot attend'"), 'The reviewed Persian and English absence phrases must stay recognised');
$assert(str_contains($replyService, 'AND l.student_id IN (') && str_contains($replyService, 'HORIZON_BEFORE_SECONDS') && str_contains($replyService, 'HORIZON_AFTER_SECONDS'), 'A reply must only bind to the sender own occurrence inside the reviewed horizon');
$assert(str_contains($replyService, '}portal_notifications') && str_contains($replyService, 'self::REMINDER_EVENT'), 'An unclear occurrence set must be narrowed by the reminder actually sent');
$assert(str_contains($replyService, "'whatsapp_absence_lesson_ambiguous'") && str_contains($replyService, "'whatsapp_absence_sender_unresolved'"), 'An unresolvable sender or occurrence must be refused instead of guessed');
$assert(str_contains($replyService, 'AttendanceReplySystemActor::run(') && str_contains($replyService, 'submitVerifiedReplyClaim(') && str_contains($replyService, 'AttendanceAbsenceClaimRecorder'), 'The reply must be recorded under the narrow reply principal and share the claim consequences');
$assert(str_contains($replyActor, "USER_OPTION='dzn_absence_reply_system_user_id'") && str_contains($replyActor, "'dzn_manage_canonical_attendance_review'"), 'The reply principal must stay owner-provisioned and refuse attendance authority');
$assert(str_contains($intake, 'public function submitVerifiedReplyClaim(') && str_contains($intake, "'verified_reply_binding_mismatch'") && str_contains($intake, "'verified_reply_window_closed'"), 'A verified reply claim must keep the occurrence, finality and window gates');
$assert(str_contains($intake, "\$intent['attribution']='verified_sender_reply'") && str_contains($intake, "'verified_reply_late_evidence'"), 'A message reply is attributed to the verified sender and still refuses late evidence');
$assert(str_contains($dashboardRead, "activeResolutionSqlCondition('rp'") && str_contains($dashboardRead, "actionablePendingSqlCondition('rp'") && str_contains($service, "state IN ('committing','accepted')") && str_contains($service, 'pv.id='), 'Admin counts must exclude only current-versions party-owned active replacements and return effectively expired or stale proposals');
$assert(str_contains($termTimeline, 'replacement_limit_message'), 'The Student dashboard must surface the exhausted replacement allowance');
$allocationRepository = $read('src/Core/Infrastructure/Repository/LessonRescheduleRepository.php');
$portalEnrolmentRead = $read('src/Core/Application/CanonicalStudentEnrolmentPortalReadPort.php');
$teacherAbsence = $read('src/Core/Application/TeacherAbsenceAttentionReadService.php');
$assert(str_contains($allocationRepository, 'termReplacementAllocation') && str_contains($allocationRepository, 'lessonAbsenceAllocation'), 'Term replacement allocation must be derived once per eligible absence occurrence');
$assert(str_contains($allocationRepository, 'SELECT replacement_allowance FROM') && ! str_contains($allocationRepository, 'replacement_allowance=2'), 'Allocation must use the configured Term allowance, not a hard-coded two');
$termAssessment = $read('src/Core/Application/TermApplicabilityAssessment.php');
$assert(! str_contains($termAssessment, 'replacement_allowance !== 2'), 'Term integrity must accept an audited allowance override rather than require exactly two');
$assert(str_contains($allocationRepository, 'COUNT(DISTINCT') || str_contains($allocationRepository, 'if(isset($eligible[$key]))continue;'), 'An absence occurrence must be counted once per Term');
$assert(str_contains($allocationRepository, 'consumedAbsenceOccurrences') && str_contains($allocationRepository, "l.lifecycle_state<>'cancelled'"), 'An accepted absence revision counts as used and a cancelled lesson releases the Student allowance');
$assert(str_contains($allocationRepository, "state==='superseded'"), 'A superseded absence occurrence must not remain pending after the class is moved');
$assert(str_contains($service, "absence_eligible") && str_contains($service, "absence_allocated"), 'A Teacher proposal must require an allocated absence before either lifecycle');
$assert(str_contains($absenceRecorder, 'lessonAbsenceAllocation') && str_contains($absenceRecorder, '$excess'), 'The absence claim recorder must allocate before notifying the Teacher');
$assert(str_contains($teacherAbsence, 'termReplacementAllocation') && str_contains($teacherAbsence, 'allocated_occurrence_keys'), 'Teacher absence cards must respect the Term allocation');
$assert(str_contains($portalEnrolmentRead, 'replacement_pending_allocated') && str_contains($portalEnrolmentRead, 'replacement_available'), 'The Student portal must expose used, pending and available replacement counts');
$assert(str_contains($absenceReadPort, 'absence_excess') && str_contains($absenceReadPort, 'absence_allocated'), 'The portal must distinguish an allocated absence from an excess report');
$assert(str_contains($bridge, 'replacement_pending_allocated') && str_contains($termTimeline, 'replacement_limit_message'), 'Themed portal must show pending allocation and the excess message');
$rescheduleAdmin = $read('src/Admin/Controller/RescheduleReviewController.php');
$assert(str_contains($admin, 'Review class resolutions') && ! str_contains($admin, 'dzn-academy-reschedule-history'), 'The Overview must not re-render a reschedule history; escalated time changes deep-link to the class resolutions queue');
$assert(str_contains($rescheduleAdmin, 'confirmAsAdministrator') && str_contains($rescheduleAdmin, 'cancelAsAdministrator') && str_contains($rescheduleAdmin, "'page'=>'dzn-enrolment-workspace'"), 'Administrator reschedule decisions must stay capability-guarded and return to the Enrolment class workspace');
$assert(str_contains($capacity, "lesson_type??'')==='replacement'") && substr_count($capacity, "==='replacement'") >= 3, 'Replacement issuance must not bind, satisfy or reopen a standard protected capacity interval');
$assert(str_contains($capacity, 'claimsWholeTerm&&!$isReplacement'), 'A replacement allowance must not be mistaken for a missing funded session');

$assert(str_contains($bridge, "'تغییر زمان / جلسهٔ جبرانی'"), 'The Teacher portal must present one clear action');
$assert(str_contains($bridge, "'request_kind'"), 'The Teacher portal must render the backend-determined lifecycle');
$assert(str_contains($teacherForm, 'ثبت جلسهٔ جبرانی'), 'The shared form must explain replacement mode');
$assert(str_contains($studentTemplate, 'زمان اصلی') && str_contains($studentTemplate, 'زمان پیشنهادی'), 'The Student portal must show original and proposed times');

/* ORP-ENR-010: Student decision visibility, failure/expiry recovery and no silent dead ends. */
$controller = $read('src/Portals/LessonRescheduleController.php');
$portal = $read('../theme/inc/portal.php');
$rescheduleNotice = $read('../theme/inc/reschedule-notice.php');
$shell = $read('../theme/template-parts/portal/shell.php');
$teacherView = $read('src/Admin/View/TeacherWorkspaceView.php');
$studentWorkspace = $read('src/Core/Application/StudentWorkspaceReadService.php');
$teacherWorkspace = $read('src/Core/Application/TeacherWorkspaceReadService.php');
$assert(str_contains($controller, 'reschedule_code') && str_contains($controller, 'student_code') && str_contains($controller, "replacement_accepted") && str_contains($controller, "reschedule_accepted") && str_contains($controller, 'STUDENT_FAILURE_CODES') && str_contains($controller, 'studentDecisionOutcome') && str_contains($controller, "array('reschedule_failed',true)"), 'Student decision redirects must carry a closed controlled vocabulary and derive outcomes from persisted state/kind');
$assert(!str_contains($controller, "'reschedule_notice'"), 'Student decision redirects must not carry free-text notices');
$assert(str_contains($portal, "require_once __DIR__ . '/reschedule-notice.php'") && str_contains($rescheduleNotice, 'dzn_theme_student_reschedule_status_messages') && str_contains($rescheduleNotice, 'dzn_theme_student_reschedule_status') && str_contains($rescheduleNotice, "'reschedule_proposal_already_decided'") && str_contains($rescheduleNotice, "'reschedule_proposal_expired'") && str_contains($rescheduleNotice, '$expected_tone'), 'The Theme must map controlled reschedule outcomes, enforce status/code pairing and provide a safe fallback');
$assert(str_contains($shell, 'dzn_theme_student_reschedule_status') && str_contains($shell, 'dzn-reschedule-alert') && str_contains($shell, 'dzn-student-reschedule'), 'The Student shell must render decision outcome and pending-proposal action alerts');
$assert(substr_count($bridge, '= dzn_theme_platform_student_reschedule_proposals(') === 1 && str_contains($bridge, "'reschedule_proposals' => \$reschedule_presented"), 'Pending proposals must be projected for every Student portal screen');
$assert(str_contains($studentTemplate, 'id="dzn-student-reschedule"') && !str_contains($studentTemplate, "\$_GET['reschedule_notice']"), 'The Student action section must be anchored and never echo raw notices');
$assert(str_contains($service, 'function proposalExpired') && str_contains($service, 'function pendingSqlCondition') && str_contains($service, 'function actionablePendingSqlCondition') && str_contains($service, 'function activeResolutionSqlCondition') && str_contains($service, 'function expiredSqlCondition') && str_contains($service, "min(gmdate('Y-m-d H:i:s'") && str_contains($service, "'stale_schedule_version'"), 'Reschedule expiry and stale-version terminal handling must be centralised on the effective rule (stored window, proposed start and applicable schedule version)');
$assert(str_contains($rejectedRead, "expiredSqlCondition('r')") && str_contains($rejectedRead, 'proposalExpired') && str_contains($rejectedRead, "'expires_at'") && str_contains($rejectedRead, "proposal_expired") && str_contains($rejectedRead, "actionablePendingSqlCondition('r'") && str_contains($rejectedRead, 'LEFT JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id'), 'Expired or past-start pending proposals must remain visible to the Teacher for a fresh time and not remain actionable, including when no current schedule remains');
$assert(str_contains($bridge, 'dzn_theme_platform_teacher_reschedule_attention_copy') && str_contains($bridge, 'failure_messages') && str_contains($bridge, "'teacher_unavailable'") && str_contains($bridge, "'stale_schedule_version'") && str_contains($bridge, "'term_not_current'") && str_contains($bridge, "'stale_teacher_assignment'") && str_contains($bridge, 'علت بسته‌شدن پیشنهاد اخیر'), 'Teacher attention must explain recorded terminal failures and supplement escalation without replacing the current reason');
$teacherController = $read('src/Admin/Controller/StudentWorkspaceController.php');
$assert(str_contains($teacherView, 'state_label') && str_contains($teacherView, 'failure_code') && str_contains($teacherView, 'esc_html($stateLabel)') && str_contains($teacherWorkspace, 'state_label') && str_contains($teacherWorkspace, 'expiredSqlCondition'), 'Administrator class workspace must show escaped expired/failed reschedule state and reason with effective expiry');
$assert(str_contains($studentWorkspace, 'rescheduleHistory') && str_contains($studentWorkspace, 'failure_code') && str_contains($studentWorkspace, "'rejected','failed'") && str_contains($studentWorkspace, 'proposalExpired') && str_contains($studentWorkspace, 'state_label') && str_contains($studentWorkspace, "expired ? 'expired'"), 'Administrator Student profile must show failed proposals, reasons and effective expiry instead of calling them pending');
$assert(str_contains($teacherController, '<h3>Reschedule proposals</h3>') && str_contains($teacherController, "esc_html(\$failureCode !== '' ? \$failureCode : '—')"), 'Administrator Student view must render the failure code escaped with a non-pending table heading');
$assert(str_contains($read('src/Core/Application/AcademyDashboardReadService.php'), "activeResolutionSqlCondition('rp'") && str_contains($read('src/Core/Application/AcademyDashboardReadService.php'), "actionablePendingSqlCondition('rp'") && str_contains($read('src/Core/Application/TeacherWorkspaceReadService.php'), 'expiredSqlCondition') && str_contains($read('src/Core/Application/TeacherWorkspaceReadService.php'), "actionablePendingSqlCondition('r'") && str_contains($read('src/Core/Application/StudentWorkspaceReadService.php'), "actionablePendingSqlCondition('rp'"), 'Administrator projections must use the shared effective-expiry and exact-version predicates');
$assert(str_contains($controller, 'proposalOutcome') && str_contains($controller, 'این درخواست پیش‌تر پذیرفته شده و زمان کلاس تغییر کرده است؛ نیازی به ارسال دوباره نیست.') && str_contains($controller, 'مهلت پاسخ هنرجو به این پیشنهاد به پایان رسیده است و دیگر در پرتال او نمایش داده نمی‌شود؛ برای این کلاس زمان تازه‌ای پیشنهاد دهید.') && str_contains($controller, 'این درخواست دیگر در انتظار پاسخ هنرجو نیست و در پرتال هنرجو نمایش داده نمی‌شود؛ برای این کلاس زمان تازه‌ای پیشنهاد دهید.'), 'Teacher proposal replay must use persisted state and effective expiry for its notice');
$teacherPortal=$read('../theme/inc/teacher-portal.php');
$assert(str_contains($teacherPortal, 'این درخواست پیش‌تر پذیرفته شده و زمان کلاس تغییر کرده است؛ نیازی به ارسال دوباره نیست.') && str_contains($teacherPortal, 'مهلت پاسخ هنرجو به این پیشنهاد به پایان رسیده است و دیگر در پرتال او نمایش داده نمی‌شود؛ برای این کلاس زمان تازه‌ای پیشنهاد دهید.') && str_contains($teacherPortal, 'این درخواست دیگر در انتظار پاسخ هنرجو نیست و در پرتال هنرجو نمایش داده نمی‌شود؛ برای این کلاس زمان تازه‌ای پیشنهاد دهید.'), 'Teacher proposal replay notices must be allowlisted by the Teacher portal');
$assert(str_contains($service, "'stale_schedule_version'") && str_contains($studentWorkspace, 'version_applicable') && str_contains($teacherWorkspace, 'stale_schedule_version'), 'Superseded schedule versions must be terminal and excluded from actionable Student/Teacher projections');
$assert(str_contains($service, 'function replayProposal') && substr_count($service, 'replayProposal($') >= 2 && str_contains($schedule, 'dzn_phase_2a2n_before_teacher_root_lock') && str_contains($service, 'dzn_reschedule_before_student_root_lock'), 'Teacher replay and canonical lock-acquisition proof boundaries must remain shared and explicit');

echo "Missed-lesson replacement contract passed\n";
